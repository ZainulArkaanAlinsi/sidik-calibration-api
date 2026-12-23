<?php

namespace App\Services\Visual;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Support\PengamanCitra;
use App\Support\SetelanStudio;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Membaca foto lembar kerja TULISAN TANGAN lewat Gemini API (generateContent +
 * structured output) dan mengembalikan isi lembar sebagai struktur tetap:
 * identitas, tabel, sel dengan tanda kosong / dicoret / ragu.
 *
 * Keputusan pemilik 4 Des 2026: ML Kit di HP gagal membaca tulisan tangan, jadi
 * aplikasi Lab boleh mengirim foto ke server, dan server yang memanggil Gemini.
 * Kunci API hanya di env server (`GEMINI_API_KEY`), tidak pernah di aplikasi.
 *
 * ## Hemat biaya (permintaan pemilik 4 Des 2026)
 *
 * Token keluaran adalah biaya terbesar, jadi Gemini diminta menjawab dalam bentuk
 * RINGKAS (kunci satu huruf, sel = string pendek bertanda, identitas = pasangan
 * posisional); bentuk kontrak publik (`teks/kosong/dicoret/ragu`) disusun di PHP
 * ([rapikan]). Kode sel:
 *
 *   ""        sel kosong                      -> teks null, kosong
 *   "4,01"    terbaca jelas                   -> teks "4,01"
 *   "~4,01"   ada karakter yang tidak yakin   -> teks "4,01", ragu
 *   "~"       ada tulisan, tidak terbaca      -> teks null, ragu
 *   "x>4,02"  dicoret lalu diganti            -> teks "4,02", dicoret
 *   "x>"      dicoret tanpa pengganti         -> teks null, dicoret
 *   "~x>4,02" dicoret, pengganti tidak yakin  -> teks "4,02", dicoret, ragu
 *
 * Berpikir disetel `minimal` (token berpikir ditagih sebagai keluaran) dan batas token
 * keluaran sendiri (`services.gemini.pindai_maks_token`), terpisah dari jalur Gemini lain.
 * Kuota seluruh server: `services.gemini.kuota_bulanan` (utama) dan `kuota_harian` (penjaga lonjakan) ([ambilJatah]).
 *
 * ## Aturan yang dijaga di PHP, BUKAN hanya di prompt
 *
 *  - Teks sel tidak diubah (tidak ada penggantian huruf ke digit, koma/titik apa
 *    adanya). Hanya spasi di ujung yang dibuang.
 *  - Sel `kosong` selalu `teks: null`.
 *  - Sel yang ada tulisannya tetapi tidak terbaca (bukan kosong, bukan coretan tanpa
 *    pengganti) selalu `ragu: true`. Sel yang bentuknya tidak dikenal (bukan string)
 *    juga diperlakukan begitu, tidak pernah sebagai kosong.
 *
 * Hasilnya USULAN. Yang memutuskan nilai tetap teknisi di aplikasi.
 *
 * Privasi: kelas ini tidak menulis ke disk dan tidak mencatat isi gambar, isi hasil
 * baca, atau kunci API. Kunci dikirim lewat header `x-goog-api-key`, bukan query
 * string, supaya tidak ikut ke pesan exception yang memuat URL.
 *
 * Kenapa `generateContent` (v1beta), bukan Interactions API: Interactions menyimpan
 * interaksi secara bawaan (`store: true`, 55 hari di tier berbayar), sedangkan jalur ini
 * mensyaratkan foto tidak disimpan; `generateContent` tanpa status dan sudah terbukti di
 * repo ini (`WorksheetVisionExtractor`).
 */
class PembacaLembarGemini
{
    /** Status HTTP Gemini yang layak dicoba ulang sekali (beban / kuota sesaat). */
    private const STATUS_COBA_ULANG = [429, 500, 502, 503, 504];

    /** Detik. Dua percobaan + jeda 1 s harus tetap di bawah batas klien mobile 75 s. */
    private const BATAS_WAKTU_MAKS = 30;

    /** Foto yang sama dalam jendela ini tidak dibayar dua kali. */
    private const MENIT_CACHE_HASIL = 30;

    /** Detik. Batas waktu panggilan baca ulang (tanpa coba ulang). */
    private const BATAS_BACA_ULANG = 15;

    /** Baca ulang dilewati bila pembacaan utama sudah memakan lebih dari ini (ms): sisa waktu klien (75 s) dijaga. */
    private const MS_MAKS_SEBELUM_BACA_ULANG = 60_000;

    public function aktif(): bool
    {
        return trim((string) config('services.gemini.api_key')) !== '';
    }

    public function model(): string
    {
        // Dari env `GEMINI_PINDAI_MODEL` (BUKAN `GEMINI_MODEL` jalur vision lain); bawaannya hanya
        // hidup di `config/services.php`.
        return (string) config('services.gemini.pindai_model');
    }

    /**
     * Ambil satu jatah dari kuota harian SELURUH server (bukan per akun). Dihitung di cache
     * per tanggal (zona waktu aplikasi) dan diambil SEBELUM Gemini dipanggil, jadi panggilan
     * yang gagal tetap memakan jatah: arahnya aman untuk tagihan.
     *
     * GAGAL TERTUTUP: kuota 0 (bawaan, env tidak disetel/kosong) = semua ditolak, dan cache yang
     * gagal menambah hitungan (`increment` false) dianggap kuota habis, bukan dianggap lolos.
     */
    public function ambilJatahHarian(): bool
    {
        return $this->ambilJatah(1, ['utama' => 1]);
    }

    /**
     * Ambil `$n` jatah SEKALIGUS: kuota dihitung per PANGGILAN HTTP ke Gemini (bukan per foto), jadi baca
     * utama, panggilan semantik, dan baca ulang masing-masing memakan jatah. `$rincian` (jenis => jumlah)
     * hanya untuk hitungan harian per jenis ([hitunganHarian]). Lewat batas = jatah dikembalikan dan false.
     * Percobaan ulang HTTP 429/5xx di dalam satu panggilan tidak dihitung terpisah.
     *
     * Dua hitungan: `kuota_bulanan` (kolam per Y-m, TTL 40 hari) dan `kuota_harian`. Bila kuota_bulanan > 0,
     * kolam bulanan adalah batas utama dan kuota_harian hanya penjaga lonjakan OPSIONAL (0 = tanpa batas harian).
     * Bila kuota_bulanan 0/tidak disetel: harian saja, gagal tertutup (harian 0 = semua ditolak). Salah satu
     * menolak = kedua hitungan dikembalikan.
     *
     * @param  array<string, int>  $rincian
     */
    public function ambilJatah(int $n, array $rincian): bool
    {
        $harian = SetelanStudio::kuotaHarian();
        $bulanan = $this->kuotaBulanan();
        if ($n < 1 || ($bulanan === 0 && $harian === 0)) {
            return false;
        }

        $hari = now()->format('Y-m-d');
        // [kunci, batas (0 = tanpa batas, hanya dihitung), TTL]. Kolam bulanan hanya ikut bila kuota_bulanan > 0;
        // tanpa itu perilaku lama persis: harian saja, gagal tertutup.
        $hitungan = [['pindai-lembar-gemini:kuota:'.$hari, $harian, now()->addDays(2)]];
        if ($bulanan > 0) {
            $hitungan[] = [$this->kunciBulan(), $bulanan, now()->addDays(40)];
        }

        $diambil = [];
        foreach ($hitungan as [$kunci, $batas, $ttl]) {
            Cache::add($kunci, 0, $ttl);
            $terpakai = Cache::increment($kunci, $n);
            if (! is_int($terpakai) || $terpakai < 1) {
                $this->kembalikan($diambil, $n);

                return false;
            }
            $diambil[] = $kunci;
            if ($batas > 0 && $terpakai > $batas) {
                // Ditolak: yang tidak jadi dipanggil tidak boleh menghabiskan jatah orang lain (kedua hitungan dikembalikan).
                $this->kembalikan($diambil, $n);

                return false;
            }
        }

        foreach ($rincian as $jenis => $jumlah) {
            $perJenis = 'pindai-lembar-gemini:kuota:'.$hari.':'.$jenis;
            Cache::add($perJenis, 0, now()->addDays(2));
            Cache::increment($perJenis, $jumlah);
        }

        return true;
    }

    /** @param  list<string>  $kunci */
    private function kembalikan(array $kunci, int $n): void
    {
        foreach ($kunci as $k) {
            Cache::decrement($k, $n);
        }
    }

    private function kuotaBulanan(): int
    {
        return SetelanStudio::kuotaBulanan();
    }

    private function kunciBulan(): string
    {
        return 'pindai-lembar-gemini:kuota-bulan:'.now()->format('Y-m');
    }

    /**
     * Rencana panggilan utama untuk satu foto: dengan lapisan semantik, panggilan semantik MENGGANTIKAN
     * baca ganda penuh kedua (dua panggilan foto penuh, sama seperti baca ganda). Jatah kurang untuk
     * rencana itu = turun ke perilaku lama (tanpa semantik, baca ganda bila hidup). null = kuota habis.
     *
     * @return array{semantik: bool}|null
     */
    public function reservasiUtama(bool $inginSemantik): ?array
    {
        $this->paksaTunggal = false;
        if ($inginSemantik && $this->semantikAktif() && $this->satuPass()) {
            // 1-pass: satu panggilan = satu jatah.
            return $this->ambilJatah(1, ['utama' => 1]) ? ['semantik' => true] : null;
        }
        if ($inginSemantik && $this->semantikAktif() && $this->ambilJatah(2, ['utama' => 1, 'semantik' => 1])) {
            return ['semantik' => true];
        }
        $ganda = $this->bacaGanda() ? 2 : 1;
        if ($this->ambilJatah($ganda, ['utama' => $ganda])) {
            return ['semantik' => false];
        }
        // Kolam bulanan hampir habis (sisa 1): baca tunggal lebih baik daripada gagal. Hanya bila kuota
        // bulanan disetel; mode harian saja tetap perilaku lama.
        if ($ganda === 2 && $this->kuotaBulanan() > 0 && $this->ambilJatah(1, ['utama' => 1])) {
            $this->paksaTunggal = true;

            return ['semantik' => false];
        }

        return null;
    }

    /**
     * Hitungan hari ini (hanya angka, tanpa isi): panggilan Gemini per jenis, total, dan batas.
     *
     * @return array{panggilan_hari: int, panggilan_utama_hari: int, panggilan_semantik_hari: int, panggilan_baca_ulang_hari: int, kuota_harian: int, panggilan_bulan: int, kuota_bulanan: int}
     */
    public function hitunganHarian(): array
    {
        $dasar = 'pindai-lembar-gemini:kuota:'.now()->format('Y-m-d');
        $ambil = fn (string $k): int => (int) Cache::get($k, 0);

        return [
            'panggilan_hari' => $ambil($dasar),
            'panggilan_utama_hari' => $ambil($dasar.':utama'),
            'panggilan_semantik_hari' => $ambil($dasar.':semantik'),
            'panggilan_baca_ulang_hari' => $ambil($dasar.':baca_ulang'),
            'kuota_harian' => SetelanStudio::kuotaHarian(),
            'panggilan_bulan' => $ambil($this->kunciBulan()),
            'kuota_bulanan' => $this->kuotaBulanan(),
        ];
    }

    /** Model untuk SATU panggilan (eskalasi ke model standar); null = `model()`. Hanya dipakai selama badan permintaan dibangun. */
    private ?string $modelOverride = null;

    /** Permintaan Gemini yang dikirim untuk foto yang sedang diproses (tanpa coba ulang HTTP); dicatat di log. */
    private int $hitungPanggilan = 0;

    /** Diset [reservasiUtama] bila jatah hanya cukup satu panggilan: [baca] memakai baca tunggal. */
    private bool $paksaTunggal = false;

    /**
     * MODE 1-PASS (keputusan pemilik 15 Des 2026): SATU panggilan Gemini per foto membaca semua nilai tertulis dan
     * memetakannya ke daftar field. Tanpa panggilan semantik terpisah, tanpa baca ulang, tanpa baca ganda. Bawaan
     * hidup dan MENANG atas flag lama (`GEMINI_PINDAI_SEMANTIK`/`_BACA_ULANG`/`GEMINI_BACA_GANDA`, termasuk override
     * Studio), jadi nilai lama di dashboard tidak diam-diam membuat tiga panggilan. Mati hanya lewat
     * `GEMINI_PINDAI_SATU_PASS=false/0/off/no`.
     */
    public function satuPass(): bool
    {
        return (bool) config('services.gemini.pindai_satu_pass', true);
    }

    private function bacaGanda(): bool
    {
        if ($this->paksaTunggal || $this->satuPass()) {
            return false;
        }

        return SetelanStudio::geminiNyala('baca_ganda');
    }

    /**
     * Satu slot panggilan Gemini bersamaan (`services.gemini.maks_paralel`, bawaan 2) untuk seluruh
     * server, lewat `Cache::lock` per nomor slot. Tidak menunggu: null = semua slot penuh.
     *
     * TTL lock = dua percobaan + jeda + koneksi + cadangan, jadi slot yang ditinggal proses yang
     * mati tetap kembali sendiri; jalur normal melepasnya di `finally` pemanggil.
     */
    public function ambilSlot(): ?Lock
    {
        $jumlah = max(1, (int) config('services.gemini.maks_paralel', 2));
        foreach (range(0, $jumlah - 1) as $nomor) {
            $lock = Cache::lock('pindai-lembar-gemini:slot:'.$nomor, $this->ttlSlot());
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** Detik. >= batas waktu + 5 sesuai syarat; dihitung untuk kasus terburuk dengan satu coba ulang. */
    public function ttlSlot(): int
    {
        return $this->batasWaktuSemantik() + $this->batasWaktu() + 1 + 2 * 10 + 5 + ($this->bacaUlangAktif() ? self::BATAS_BACA_ULANG : 0);
    }

    /**
     * Kunci cache hasil: sha256 isi foto + model + petunjuk (petunjuk mengubah prompt). Kunci ini
     * hanya dipakai sebagai nama baris cache, tidak pernah ditulis ke log.
     */
    public function kunciHasil(string $isiGambar, ?string $petunjukAlat, ?string $kodeProfil = null): string
    {
        // Kode profil + mode semantik mengubah isi jawaban (kunci `semantik`), jadi ikut kunci cache. `p4` (16 Des 2026):
        // hasil p3 yang miskin (tanpa semantik karena jalan buntu 1-pass) tidak boleh dipakai ulang setelah deploy.
        // `p5` (17 Des 2026): prompt memuat sebutan tabel + kolom nominal tercetak; hasil p4 yang tanpa itu tidak dipakai ulang.
        $mode = $kodeProfil !== null && $this->semantikAktif()
            ? "\0".$kodeProfil."\0".($this->bacaUlangAktif() ? '1' : '0')."\0p5".($this->satuPass() ? 's' : 'm')
            : '';

        return 'pindai-lembar-gemini:hasil:'.hash('sha256', $this->model()."\0".trim((string) $petunjukAlat).$mode."\0".$isiGambar);
    }

    /** Lapisan semantik (pemetaan kolom menurut makna + bukti per nilai). Bawaan hidup; `GEMINI_PINDAI_SEMANTIK=false` mematikannya. */
    public function semantikAktif(): bool
    {
        return SetelanStudio::geminiNyala('pindai_semantik');
    }

    /** Baca ulang potongan nilai (verifikasi). Menambah satu panggilan murah; bawaan hidup. */
    public function bacaUlangAktif(): bool
    {
        return $this->semantikAktif()
            && ! $this->satuPass()
            && SetelanStudio::geminiNyala('pindai_baca_ulang');
    }

    /** @return array{data: array<string, mixed>, model: string}|null */
    public function hasilTersimpan(string $kunci): ?array
    {
        $nilai = Cache::get($kunci);

        return is_array($nilai) && is_array($nilai['data'] ?? null) && is_string($nilai['model'] ?? null) ? $nilai : null;
    }

    /**
     * Simpan JSON hasil (bukan foto) 30 menit. Gagal menyimpan tidak boleh menggagalkan jawaban.
     *
     * @param  array<string, mixed>  $data
     */
    public function simpanHasil(string $kunci, array $data, string $model): void
    {
        try {
            Cache::put($kunci, ['data' => $data, 'model' => $model], now()->addMinutes(self::MENIT_CACHE_HASIL));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Detik. Panggilan semantik menjawab lebih panjang: batas sendiri (bawaan 85, tertutup maks 100 di kode). */
    private function batasWaktuSemantik(): int
    {
        return min(100, max($this->batasWaktu(), (int) config('services.gemini.pindai_timeout_semantik', 85)));
    }

    /** Batas semantik, dipotong ke sisa tenggat bila request deteksi-dari-foto sedang berjalan (min 5 s). */
    private function batasSemantikEfektif(): int
    {
        $batas = $this->batasWaktuSemantik();
        if ($this->tenggatNs === null) {
            return $batas;
        }
        $sisa = (int) floor(($this->tenggatNs - hrtime(true)) / 1_000_000_000);

        return max(5, min($batas, $sisa));
    }

    private function batasWaktu(): int
    {
        return min(self::BATAS_WAKTU_MAKS, max(5, (int) config('services.gemini.pindai_timeout', 30)));
    }

    /**
     * Baca satu foto. Bawaan BACA GANDA (`services.gemini.baca_ganda`, keputusan pemilik 4 Des 2026,
     * setelah satu run foto UV-Vis asli membaca "0.0" sebagai "6.0" tanpa ragu): dua panggilan
     * PARALEL dengan prompt dan skema yang sama, lalu digabung per posisi ([gabung]). Beda = ragu,
     * tidak pernah dipilih "yang lebih masuk akal". Satu panggilan gagal = pakai yang sukses dan SEMUA
     * sel berisi ditandai ragu (tidak terverifikasi). Dua-duanya gagal = [PembacaAwanGagal].
     * Token dijumlah dari semua panggilan yang memulangkan `usageMetadata`. Biaya sekitar 2x.
     *
     * @return array{
     *     data: array<string, mixed>,
     *     model: string,
     *     durasi_ms: int,
     *     input_tokens: int|null,
     *     output_tokens: int|null,
     *     sebab: string|null,
     *     sebab_semantik: string|null,
     * }
     *
     * @throws PembacaAwanGagal bila tidak ada panggilan yang sukses
     * @throws RuntimeException bila kunci API kosong (pemanggil wajib cek [aktif] dulu)
     */
    public function baca(string $isiGambar, string $mimeType, ?string $petunjukAlat = null, ?array $skema = null, ?CalibrationProfile $profil = null, bool $deteksiDariFoto = false): array
    {
        $apiKey = trim((string) config('services.gemini.api_key'));
        if ($apiKey === '') {
            throw new RuntimeException('GEMINI_API_KEY belum diisi di server.');
        }

        $model = $this->model();
        $this->hitungPanggilan = 0;
        $jumlahGanda = $this->bacaGanda() ? 2 : 1;
        $url = '/v1beta/models/'.rawurlencode($model).':generateContent';
        $bangunBadanUtama = fn (): array => [
            'system_instruction' => ['parts' => [['text' => $this->instruksiSistem()]]],
            'contents' => [[
                'role' => 'user',
                'parts' => [
                    ['inline_data' => ['mime_type' => $mimeType, 'data' => base64_encode($isiGambar)]],
                    ['text' => $this->instruksiPengguna($petunjukAlat)],
                ],
            ]],
            'generationConfig' => $this->konfigurasiGenerasi(),
        ];
        $badan = $bangunBadanUtama();
        // Deteksi dari foto: HP tidak tahu profilnya. Pass utama jalan DULU (serial), profil dikenali dari isinya,
        // baru langkah semantik. Jatah panggilan sama dengan kasus profil diketahui (utama + semantik = 2).
        $deteksi = null;
        $semGagal = null;
        $tokenTambah = [0, 0];
        $autoDeteksi = $deteksiDariFoto && $skema === null && $this->semantikAktif();
        $jumlahDiminta = $jumlahGanda;

        // Lapisan semantik: panggilan KETIGA (paralel) memetakan kolom foto ke kunci skema profil.
        $semantik = $skema !== null && $this->semantikAktif();
        $badanSemantik = $semantik ? $this->badanSemantik($isiGambar, $mimeType, $petunjukAlat, $skema) : null;
        // Panggilan semantik adalah bacaan penuh KEDUA yang independen: ia menggantikan run kedua baca ganda.
        $jumlah = $semantik ? 1 : $jumlahGanda;
        $mulai = hrtime(true);

        if ($semantik && $this->satuPass()) {
            return $this->bacaSatuPass(
                fn (): array => $this->badanSemantik($isiGambar, $mimeType, $petunjukAlat, $skema),
                $skema, $profil, $apiKey, $model, $mulai,
            );
        }

        // Paralel lewat pool (juga untuk satu panggilan, supaya jalurnya satu): total tetap
        // ~30 + 1 + 30 s seperti satu panggilan, di bawah batas klien mobile 75 s.
        // Hanya NAIKKAN batas bila ada batasnya (FPM/web). CLI (queue, PHPUnit) tanpa batas (0): memanggil
        // set_time_limit(180) di sana memasang batas 180 s untuk SELURUH proses, dan satu shard tes yang
        // sempat memanggil pembaca mati "Maximum execution time of 180 seconds exceeded".
        $batasPhp = (int) ini_get('max_execution_time');
        if ($batasPhp !== 0 && $batasPhp < 180) {
            @set_time_limit(180);
        }
        $cadanganUtama = null;
        if ($autoDeteksi) {
            $respons = $this->kirimPool(['run1' => $badan], $apiKey, $url);
            $utama = $this->olahSatu($respons['run1'] ?? null);
            if ($utama['data'] === null && preg_match('/^http_(429|5\d\d)$/', $utama['sebab']) === 1) {
                // Model pindai (lite) gagal 429/5xx: model standar dicoba SATU kali bila waktu dan jatah ada
                // (cadangan, bukan hanya eskalasi mutu), daripada 502 tanpa satu sel pun.
                $standar = trim((string) config('services.gemini.pindai_model_standar', 'gemini-3.8-flash'));
                if ((bool) config('services.gemini.pindai_eskalasi', true) && $standar !== '' && $standar !== $model
                    && $this->durasi($mulai) <= self::MS_MAKS_SEBELUM_ESKALASI
                    && self::TOTAL_DETIK_AUTO - $this->durasi($mulai) / 1000 >= self::DETIK_MIN_ESKALASI
                    && $this->ambilJatah(1, ['utama' => 1])) {
                    $this->modelOverride = $standar;
                    try {
                        $badanStandar = $bangunBadanUtama();
                    } finally {
                        $this->modelOverride = null;
                    }
                    $sisa = (int) floor(self::TOTAL_DETIK_AUTO - $this->durasi($mulai) / 1000);
                    $cadangan = $this->olahSatu($this->kirimPool(['sem' => $badanStandar], $apiKey, '/v1beta/models/'.rawurlencode($standar).':generateContent', max(5, $sisa - self::MARGIN_DETIK_LANJUTAN))['sem'] ?? null);
                    if ($cadangan['data'] !== null) {
                        // Jejak biaya: transkripsi di model standar karena model pindai gagal (kode pendek, tanpa isi).
                        $cadanganUtama = 'cadangan_standar:'.$utama['sebab'];
                        $utama = $cadangan;
                    }
                }
            }
            if ($utama['data'] === null) {
                if (self::jawabanRusak([$utama['sebab']])) {
                    return $this->jawabanKosong('jawaban_tak_terbaca', $model, $this->durasi($mulai), $utama['input_tokens'], $utama['output_tokens'], $utama['sebab']);
                }

                throw new PembacaAwanGagal($utama['sebab'], $model, $this->durasi($mulai));
            }
            // Identifikasi generik dari kepala halaman: satu kandidat jelas = dipakai; nol / lebih dari satu = tidak menebak,
            // daftar kandidat ikut ke aplikasi (`kandidat_profil`, `profil_ragu`).
            $identifikasi = app(IdentifikasiLembar::class)->identifikasi($utama['data']['nama_alat'] ?? null, $utama['data']['judul'] ?? null, [], $this->organisasiPemanggil());
            $deteksi = ['kode' => $identifikasi['kode'], 'sumber' => $identifikasi['sumber']];
            $profil = $deteksi['kode'] !== null ? app(CalibrationProfileRegistry::class)->untukKode($deteksi['kode'], $this->organisasiPemanggil()) : null;
            if ($profil === null) {
                $deteksi = ['kode' => null, 'sumber' => null];
            }
            $deteksi['ragu'] = $identifikasi['status'] === IdentifikasiLembar::RAGU;
            $deteksi['kandidat'] = $deteksi['ragu'] ? $identifikasi['kandidat'] : [];
            $deteksi['jejak'] = $identifikasi['alasan'];
            if ($profil !== null && $this->satuPass()) {
                // 1-pass: HP tidak pernah mengirim ulang dengan `kode_profil`, jadi pemetaan field dijalankan DI SINI,
                // dalam request yang sama, lewat jalur 1-pass (hybrid lite -> standar). Transkripsi pertama menjadi
                // cadangan: bila langkah ini gagal / tak ada jatah / waktu habis, sel transkripsi tetap dikembalikan.
                $skema = app(SkemaLembarPindai::class)->dariProfil($profil, $this->organisasiPemanggil());
                $semantik = true;
                $jumlah = 1;
                if ($skema === null) {
                    $semGagal = 'skema_kosong';
                } elseif ($this->sisaDetik($mulai) < self::DETIK_MIN_SEMANTIK) {
                    $semGagal = 'waktu_habis';
                } elseif (! $this->ambilJatah(1, ['semantik' => 1])) {
                    $semGagal = 'jatah_semantik_habis';
                } else {
                    $this->tenggatNs = (int) $mulai + self::TOTAL_DETIK_AUTO * 1_000_000_000;
                    $hasil1 = null;
                    try {
                        $hasil1 = $this->bacaSatuPass(
                            fn (): array => $this->badanSemantik($isiGambar, $mimeType, $petunjukAlat, $skema),
                            $skema, $profil, $apiKey, $model, $mulai,
                        );
                    } catch (PembacaAwanGagal $e) {
                        $semGagal = $e->sebab;
                    } finally {
                        $this->tenggatNs = null;
                    }
                    if ($hasil1 !== null && is_array($hasil1['data']['semantik'] ?? null)) {
                        $hasil1['data']['kode_profil_terdeteksi'] = $deteksi['kode'];
                        $hasil1['data']['sumber_deteksi'] = $deteksi['sumber'];
                        $hasil1['data'] = self::tambahKandidat($hasil1['data'], $deteksi);
                        $hasil1['cadangan_utama'] = $cadanganUtama;
                        // Token panggilan transkripsi ikut dicatat, bukan hanya panggilan pemetaan.
                        $hasil1['input_tokens'] = (int) ($hasil1['input_tokens'] ?? 0) + (int) $utama['input_tokens'];
                        $hasil1['output_tokens'] = (int) ($hasil1['output_tokens'] ?? 0) + (int) $utama['output_tokens'];

                        return $hasil1;
                    }
                    if ($hasil1 !== null) {
                        $semGagal ??= (string) ($hasil1['data']['alasan_kosong'] ?? 'jawaban_tak_terbaca');
                        $tokenTambah = [(int) $hasil1['input_tokens'], (int) $hasil1['output_tokens']];
                    }
                }
            } elseif ($profil !== null) {
                // Panggilan kedua (semantik), serial, foto yang sama.
                $skema = app(SkemaLembarPindai::class)->dariProfil($profil, $this->organisasiPemanggil());
                $semantik = true;
                $jumlah = 1;
                $respons += $this->kirimPool(['sem' => $this->badanSemantik($isiGambar, $mimeType, $petunjukAlat, $skema)], $apiKey, $url);
            } elseif ($jumlahDiminta === 2) {
                // Tidak dikenali: jatah kedua dipakai sebagai bacaan ganda biasa (transkripsi mentah), bukan semantik.
                $respons += $this->kirimPool(['run2' => $badan], $apiKey, $url);
                $jumlah = 2;
            } else {
                $jumlah = 1;
            }
        } else {
            $antrean = [];
            for ($i = 0; $i < $jumlah; $i++) {
                $antrean['run'.($i + 1)] = $badan;
            }
            if ($badanSemantik !== null) {
                $antrean['sem'] = $badanSemantik;
            }
            $respons = $this->kirimPool($antrean, $apiKey, $url);
        }

        $durasi = $this->durasi($mulai);
        $sukses = [];
        $sebab = [];
        $tokenMasuk = null;
        $tokenKeluar = null;
        for ($i = 1; $i <= $jumlah; $i++) {
            $hasil = $this->olahSatu($respons['run'.$i] ?? null);
            if ($hasil['input_tokens'] !== null) {
                $tokenMasuk = (int) $tokenMasuk + $hasil['input_tokens'];
            }
            if ($hasil['output_tokens'] !== null) {
                $tokenKeluar = (int) $tokenKeluar + $hasil['output_tokens'];
            }
            if ($hasil['data'] !== null) {
                $sukses[] = $hasil['data'];
            } else {
                $sebab[] = $hasil['sebab'];
            }
        }

        $hasilSem = ['data' => null, 'input_tokens' => null, 'output_tokens' => null, 'sebab' => null];
        if ($semantik && $semGagal !== null) {
            // Langkah semantik 1-pass (deteksi dari foto) gagal: transkripsi pertama tetap dikembalikan, tanpa `semantik`.
            $hasilSem['sebab'] = $semGagal;
            $tokenMasuk = (int) $tokenMasuk + $tokenTambah[0];
            $tokenKeluar = (int) $tokenKeluar + $tokenTambah[1];
        } elseif ($semantik) {
            $hasilSem = $this->olahSemantik($respons['sem'] ?? null, $skema, $profil);
            $tokenMasuk = $hasilSem['input_tokens'] === null ? $tokenMasuk : (int) $tokenMasuk + $hasilSem['input_tokens'];
            $tokenKeluar = $hasilSem['output_tokens'] === null ? $tokenKeluar : (int) $tokenKeluar + $hasilSem['output_tokens'];
        }

        $alasanKosong = null;
        if ($sukses === []) {
            if ($hasilSem['data'] !== null) {
                // Bacaan tabel lama gagal tetapi peta semantik jadi: yang valid dikembalikan, bacaan lama kosong.
                $sukses[] = self::rapikan([]);
                $alasanKosong = 'bacaan_tabel_gagal';
            } else {
                $semuaSebab = [...$sebab, ...($semantik ? [(string) $hasilSem['sebab']] : [])];
                if (! self::jawabanRusak($semuaSebab)) {
                    throw new PembacaAwanGagal($sebab[0] ?? 'tidak_diketahui', $model, $durasi);
                }

                // Gemini menjawab tetapi isinya rusak / terpotong / bukan skema: 200 kosong dengan alasan, bukan galat.
                return $this->jawabanKosong('jawaban_tak_terbaca', $model, $durasi, $tokenMasuk, $tokenKeluar, $sebab[0] ?? null);
            }
        }
        $bukanLembar = ($hasilSem['data']['bukan_lembar'] ?? false) === true
            || array_filter($sukses, fn (array $d): bool => ($d['bukan_lembar'] ?? false) === true) !== [];
        foreach ($sukses as $i => $d) {
            unset($sukses[$i]['bukan_lembar']);
        }
        $sukses = array_values($sukses);

        $data = match (true) {
            count($sukses) === 2 => self::gabung($sukses[0], $sukses[1]),
            // Semantik berhasil = bacaan kedua ada: dibandingkan di bawah, bukan ditandai ragu semua.
            $semantik && $hasilSem['data'] !== null => $sukses[0],
            // Baca ganda hidup tetapi bacaan kedua (semantik) gagal: tak ada pembanding, semua ragu
            // (tanpa panggilan tambahan: biaya tidak naik).
            $jumlahGanda === 2 => self::tandaiRaguSemua($sukses[0]),
            default => $sukses[0],
        };

        if ($bukanLembar) {
            // Foto bukan lembar kerja: tidak ada sel (tabel lama dikosongkan: isinya karangan model), tanpa baca ulang.
            $data = self::rapikan([]);
            $data['bukan_lembar'] = true;
            $data['alasan_kosong'] = 'bukan_lembar_kerja';
            if ($hasilSem['data'] !== null) {
                $hasilSem['data'] = ['bidang' => [], 'tabel' => [], 'tak_terpetakan' => []] + $hasilSem['data'];
            }
        } elseif ($alasanKosong !== null) {
            $data['alasan_kosong'] = $alasanKosong;
        }

        if ($semantik && ! $bukanLembar) {
            if ($hasilSem['data'] !== null) {
                // Dua bacaan penuh (mode banyak panggilan, `GEMINI_PINDAI_SATU_PASS=false`): nilai yang tidak disepakati
                // keduanya ditandai (dan dibaca ulang di bawah). Mode 1-pass tidak lewat sini (satu bacaan saja).
                $hasilSem['data'] = PembacaSemantik::silangkan($hasilSem['data'], self::barisTeks($data), self::teksIdentitas($data));
                $data = self::tandaiLegacyTakSepakat($data, $hasilSem['data']);
            }
            if ($hasilSem['data'] !== null && $this->bacaUlangAktif()) {
                $ulang = $this->bacaUlang($hasilSem['data'], $isiGambar, $apiKey, $mulai);
                $hasilSem['data'] = $ulang['data'];
                $tokenMasuk = $ulang['input_tokens'] === null ? $tokenMasuk : (int) $tokenMasuk + $ulang['input_tokens'];
                $tokenKeluar = $ulang['output_tokens'] === null ? $tokenKeluar : (int) $tokenKeluar + $ulang['output_tokens'];
            }
            // Kunci TAMBAHAN. Gagal = null; kunci lama tidak terpengaruh.
            $data['semantik'] = $hasilSem['data'];
            $durasi = $this->durasi($mulai);
            if ($deteksi === null && $hasilSem['data'] !== null) {
                $data = $this->tandaiProfilBeda($data, $hasilSem['data'], $skema);
            }
        } elseif ($semantik) {
            $data['semantik'] = $hasilSem['data'];
        }
        if ($deteksi !== null) {
            // Kunci TAMBAHAN: profil yang dikenali server dari isi foto (null = transkripsi mentah saja).
            $data['kode_profil_terdeteksi'] = $deteksi['kode'];
            $data['sumber_deteksi'] = $deteksi['sumber'];
            $data = self::tambahKandidat($data, $deteksi);
        }

        return [
            'data' => $data,
            'model' => $model,
            'durasi_ms' => $durasi,
            'input_tokens' => $tokenMasuk,
            'output_tokens' => $tokenKeluar,
            // Untuk jejak: satu dari dua run gagal (kode pendek tanpa isi).
            'sebab' => $sebab === [] ? null : 'satu_run_gagal:'.$sebab[0],
            // Kode pendek kenapa lapisan semantik kosong padahal diminta (null = berhasil / tidak diminta).
            'sebab_semantik' => $semantik ? $hasilSem['sebab'] : null,
            'jumlah_panggilan' => $this->hitungPanggilan,
            'cadangan_utama' => $cadanganUtama,
        ];
    }

    /** Eskalasi dilewati bila panggilan pertama sudah memakan lebih dari ini (ms): batas klien mobile (130 s) dijaga. */
    private const MS_MAKS_SEBELUM_ESKALASI = 45_000;

    /**
     * Seluruh jalur 1-pass; deteksi dari foto = DUA panggilan berurutan (transkripsi, lalu peta field) dan mungkin eskalasi. Batas klien
     * mobile 75 s, jadi seluruh request dijaga <= 68 s: batas waktu tiap panggilan semantik dipotong ke sisa tenggat
     * ([kirimPool]), langkah semantik dilewati bila sisa < 15 s, dan eskalasi dilewati bila sisa < 30 s.
     */
    private const TOTAL_DETIK_AUTO = 68;

    private const DETIK_MIN_SEMANTIK = 15;

    private const DETIK_MIN_ESKALASI = 30;

    /** Panggilan eskalasi/cadangan selesai paling lambat sekian detik sebelum tenggat, supaya jawaban sempat dirakit. */
    private const MARGIN_DETIK_LANJUTAN = 3;

    /** Tenggat mutlak (hrtime ns) yang memotong batas waktu panggilan semantik; null = tanpa pemotongan. */
    private ?int $tenggatNs = null;

    /** Organisasi pengguna request ini (untuk perubahan lembar dari Studio); null di konsol/tanpa login. */
    private function organisasiPemanggil(): ?int
    {
        $id = request()->user()?->organization_id;

        return $id === null ? null : (int) $id;
    }

    private function sisaDetik(int|float $mulai): float
    {
        return self::TOTAL_DETIK_AUTO - (hrtime(true) - $mulai) / 1_000_000_000;
    }

    /**
     * MODE 1-PASS: satu panggilan membaca semua nilai tertulis dan memetakannya ke daftar field. Kontrak lama
     * (`nama_alat`, `judul`, `identitas`, `tabel`) DISUSUN dari jawaban yang sama.
     *
     * HYBRID (15 Des 2026): panggilan pertama ke model pindai (lite). Mutu jawabannya diukur dari jawabannya sendiri
     * ([alasanEskalasi]: rasio nilai tertulis yang menemukan field, rasio ragu, jawaban rusak), BUKAN dari daftar jenis
     * lembar; bila buruk, SATU panggilan lagi ke model standar dengan prompt yang sama dan hasilnya yang dipakai.
     * Jenis yang di-override (`GEMINI_PINDAI_LANGSUNG_STANDAR`) atau tereskalasi 2x berturut-turut langsung ke model standar.
     *
     * @param  \Closure(): array<string, mixed>  $bangunBadan  membangun badan permintaan (bergantung model aktif: thinking)
     * @param  array<string, mixed>  $skema
     * @return array<string, mixed>
     */
    private function bacaSatuPass(\Closure $bangunBadan, array $skema, ?CalibrationProfile $profil, string $apiKey, string $model, int|float $mulai): array
    {
        // Seluruh jalur 1-pass (juga profil dari HP) dijaga di bawah batas klien 75 s: tiap panggilan dipotong ke sisa
        // tenggat dan eskalasi dilewati bila sisa < DETIK_MIN_ESKALASI. Tenggat milik pemanggil (deteksi dari foto) dipakai apa adanya.
        $punyaPemanggil = $this->tenggatNs !== null;
        if (! $punyaPemanggil) {
            $this->tenggatNs = (int) $mulai + self::TOTAL_DETIK_AUTO * 1_000_000_000;
        }
        try {
            return $this->bacaSatuPassInti($bangunBadan, $skema, $profil, $apiKey, $model, $mulai);
        } finally {
            if (! $punyaPemanggil) {
                $this->tenggatNs = null;
            }
        }
    }

    /**
     * @param  \Closure(): array<string, mixed>  $bangunBadan
     * @param  array<string, mixed>  $skema
     * @return array<string, mixed>
     */
    private function bacaSatuPassInti(\Closure $bangunBadan, array $skema, ?CalibrationProfile $profil, string $apiKey, string $model, int|float $mulai): array
    {
        $batasPhp = (int) ini_get('max_execution_time');
        if ($batasPhp !== 0 && $batasPhp < 180) {
            @set_time_limit(180);
        }
        $jenis = (string) ($skema['kunci_cache'] ?? $skema['profil'] ?? '');
        $standar = trim((string) config('services.gemini.pindai_model_standar', 'gemini-3.8-flash'));
        $bisaEskalasi = (bool) config('services.gemini.pindai_eskalasi', true) && $standar !== '' && $standar !== $model;
        $langsung = $bisaEskalasi && $this->jenisLangsungStandar($jenis);

        $rincian = [];
        $awal = $langsung ? $standar : $model;
        $a = $this->panggilSatuPass($awal, $bangunBadan, $apiKey, $skema, $profil);
        $rincian[] = $this->rincianPanggilan($awal, $a);
        $pakai = ['model' => $awal, 'hasil' => $a];
        $alasan = $langsung ? 'jenis_langsung_standar' : null;
        $eskalasi = $langsung;
        $dibatalkan = null;

        if ($langsung && $a['data'] === null && $model !== $awal) {
            // Model standar gagal sebagai panggilan PERTAMA (jenis yang diingat langsung ke standar): model pindai (lite)
            // jadi cadangan satu kali bila waktu dan jatah ada, daripada 502 tanpa satu sel pun.
            $dibatalkan = $this->alasanTakBolehPanggilLagi($mulai);
            if ($dibatalkan === null) {
                $c = $this->panggilSatuPass($model, $bangunBadan, $apiKey, $skema, $profil, $this->batasPanggilanLanjutan($mulai));
                $rincian[] = $this->rincianPanggilan($model, $c);
                if ($c['data'] !== null) {
                    $pakai = ['model' => $model, 'hasil' => $c];
                    $alasan = 'cadangan_lite:'.($a['sebab'] ?? 'tidak_diketahui');
                }
            }
        }

        if (! $langsung && $bisaEskalasi) {
            $alasan = $this->alasanEskalasi($a);
            if ($alasan !== null) {
                $dibatalkan = $this->alasanTakBolehPanggilLagi($mulai);
                if ($dibatalkan === null) {
                    $eskalasi = true;
                    // Dipotong supaya selesai sebelum tenggat. Gagal / waktu habis / jawaban rusak = hasil lite yang sudah
                    // terbaca TETAP dipakai (bukan 502); lite yang sendiri gagal (429/5xx) dicoba di model standar.
                    $b = $this->panggilSatuPass($standar, $bangunBadan, $apiKey, $skema, $profil, $this->batasPanggilanLanjutan($mulai));
                    $rincian[] = $this->rincianPanggilan($standar, $b);
                    if ($b['data'] !== null || $a['data'] === null) {
                        $pakai = ['model' => $standar, 'hasil' => $b];
                    }
                }
            }
            $this->catatRiwayatEskalasi($jenis, $eskalasi);
        }

        $durasi = $this->durasi($mulai);
        $masuk = array_sum(array_map(fn (array $r): int => (int) $r['token_masuk'], $rincian));
        $keluar = array_sum(array_map(fn (array $r): int => (int) $r['token_keluar'], $rincian));
        $tambahan = [
            'model_awal' => $awal,
            'eskalasi' => $eskalasi,
            'alasan_eskalasi' => $alasan,
            'eskalasi_dibatalkan' => $dibatalkan,
            'panggilan_rinci' => $rincian,
            'jumlah_panggilan' => $this->hitungPanggilan,
        ];
        $hasilSem = $pakai['hasil'];
        $modelPakai = $pakai['model'];

        if ($hasilSem['data'] === null) {
            if (self::jawabanRusak(array_map(fn (array $r): string => (string) $r['sebab'], $rincian))) {
                return $this->jawabanKosong('jawaban_tak_terbaca', $modelPakai, $durasi, $masuk, $keluar, $hasilSem['sebab']) + $tambahan;
            }

            throw new PembacaAwanGagal((string) ($hasilSem['sebab'] ?? 'tidak_diketahui'), $modelPakai, $durasi);
        }

        $semantik = $hasilSem['data'];
        unset($semantik['statistik']);
        if (($semantik['bukan_lembar'] ?? false) === true) {
            $data = self::rapikan([]);
            $data['bukan_lembar'] = true;
            $data['alasan_kosong'] = 'bukan_lembar_kerja';
            $semantik = ['bidang' => [], 'tabel' => [], 'tak_terpetakan' => []] + $semantik;
        } else {
            $data = self::dataLamaDariSemantik($semantik, $skema);
        }
        $data['semantik'] = $semantik;
        if (($semantik['bukan_lembar'] ?? false) !== true) {
            $data = $this->tandaiProfilBeda($data, $semantik, $skema);
        }

        return [
            'data' => $data,
            'model' => $modelPakai,
            'durasi_ms' => $durasi,
            'input_tokens' => $masuk,
            'output_tokens' => $keluar,
            'sebab' => null,
            'sebab_semantik' => null,
        ] + $tambahan;
    }

    /**
     * Satu panggilan 1-pass ke model tertentu (badan dibangun ulang per model: tingkat berpikir berbeda).
     *
     * @param  \Closure(): array<string, mixed>  $bangunBadan
     * @param  array<string, mixed>  $skema
     * @return array{data: array<string, mixed>|null, input_tokens: int|null, output_tokens: int|null, sebab: string|null}
     */
    private function panggilSatuPass(string $modelPakai, \Closure $bangunBadan, string $apiKey, array $skema, ?CalibrationProfile $profil, ?int $batasDetik = null): array
    {
        $this->modelOverride = $modelPakai;
        try {
            $badan = $bangunBadan();
        } finally {
            $this->modelOverride = null;
        }
        $respons = $this->kirimPool(['sem' => $badan], $apiKey, '/v1beta/models/'.rawurlencode($modelPakai).':generateContent', $batasDetik);

        return $this->olahSemantik($respons['sem'] ?? null, $skema, $profil);
    }

    /**
     * @param  array{data: array<string, mixed>|null, input_tokens: int|null, output_tokens: int|null, sebab: string|null}  $hasil
     * @return array{model: string, token_masuk: int|null, token_keluar: int|null, sebab: string|null}
     */
    private function rincianPanggilan(string $modelPakai, array $hasil): array
    {
        return ['model' => $modelPakai, 'token_masuk' => $hasil['input_tokens'], 'token_keluar' => $hasil['output_tokens'], 'sebab' => $hasil['sebab']];
    }

    /**
     * Boleh melakukan panggilan LANJUTAN (eskalasi / cadangan)? null = boleh dan satu jatah sudah diambil; selain itu
     * kode pendek kenapa tidak (`waktu` | `kuota`).
     */
    private function alasanTakBolehPanggilLagi(int|float $mulai): ?string
    {
        if ($this->durasi($mulai) > self::MS_MAKS_SEBELUM_ESKALASI
            || ($this->tenggatNs !== null && $this->sisaDetik($mulai) < self::DETIK_MIN_ESKALASI)) {
            return 'waktu';
        }

        return $this->ambilJatah(1, ['utama' => 1]) ? null : 'kuota';
    }

    /** Batas waktu (detik) panggilan lanjutan: sisa tenggat dikurangi margin perakitan jawaban (min 5 s). */
    private function batasPanggilanLanjutan(int|float $mulai): int
    {
        return max(5, (int) floor($this->sisaDetik($mulai)) - self::MARGIN_DETIK_LANJUTAN);
    }

    /**
     * Kenapa hasil lite perlu diulang di model standar (kode pendek tanpa isi), atau null bila cukup baik.
     * Hanya memakai informasi di jawaban lite: jumlah nilai tertulis vs yang menemukan field, dan rasio ragu.
     * Waktu habis (`koneksi`) TIDAK dieskalasi: sisa waktu klien tidak cukup untuk panggilan kedua.
     *
     * @param  array{data: array<string, mixed>|null, sebab: string|null}  $hasil
     */
    private function alasanEskalasi(array $hasil): ?string
    {
        if ($hasil['data'] === null) {
            return $hasil['sebab'] === 'koneksi' ? null : 'jawaban_rusak:'.$hasil['sebab'];
        }
        $d = $hasil['data'];
        if (($d['bukan_lembar'] ?? false) === true) {
            return null;
        }
        $st = $d['statistik'] ?? ['ditulis' => 0, 'terpetakan' => 0, 'ragu' => 0];
        if ($st['ditulis'] === 0) {
            $identitas = $d['identitas_lembar'] ?? [];

            return ($identitas['nama_alat'] ?? null) === null && ($identitas['judul'] ?? null) === null ? 'tanpa_nilai_terbaca' : null;
        }
        if ((float) config('services.gemini.pindai_eskalasi_min_terpetakan', 0.8) > $st['terpetakan'] / $st['ditulis']) {
            return 'terpetakan_rendah';
        }
        if ($st['terpetakan'] > 0 && (float) config('services.gemini.pindai_eskalasi_maks_ragu', 0.2) < $st['ragu'] / $st['terpetakan']) {
            return 'ragu_tinggi';
        }

        return null;
    }

    private function jenisLangsungStandar(string $jenis): bool
    {
        if ($jenis === '') {
            return false;
        }
        if (in_array($jenis, (array) config('services.gemini.pindai_langsung_standar', []), true)) {
            return true;
        }
        try {
            return Cache::has('pindai-lembar-gemini:langsung-standar:'.hash('sha256', $jenis));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Ingat jenis yang tereskalasi 2x berturut-turut (cache, tanpa kolom DB): foto berikutnya (12 jam) langsung ke
     * model standar. Satu lite yang cukup baik mereset hitungannya.
     */
    private function catatRiwayatEskalasi(string $jenis, bool $tereskalasi): void
    {
        if ($jenis === '') {
            return;
        }
        try {
            $kunci = 'pindai-lembar-gemini:eskalasi-berturut:'.hash('sha256', $jenis);
            if (! $tereskalasi) {
                Cache::forget($kunci);

                return;
            }
            $n = (int) Cache::get($kunci, 0) + 1;
            if ($n >= 2) {
                Cache::put('pindai-lembar-gemini:langsung-standar:'.hash('sha256', $jenis), 1, now()->addHours(12));
                Cache::forget($kunci);
            } else {
                Cache::put($kunci, $n, now()->addHours(24));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Kontrak lama dari jawaban semantik: identitas = bidang bertulisan; tabel = satu per tabel skema, baris = titik,
     * kolom = (kolom skema, pengulangan) menurut urutan kemunculan; kolom pertama = label baris. Teks apa adanya
     * (`teks_mentah`), sel tanpa tulisan = kosong, `ragu` ikut `ragu` semantik. Tidak ada nilai yang dikarang.
     *
     * @param  array<string, mixed>  $semantik
     * @param  array<string, mixed>  $skema
     * @return array<string, mixed>
     */
    private static function dataLamaDariSemantik(array $semantik, array $skema): array
    {
        $label = [];
        foreach ($skema['field'] as $f) {
            $label[$f['key']] = $f['label'];
        }
        $identitas = [];
        foreach ($semantik['bidang'] as $k => $b) {
            $identitas[] = ['label' => $label[$k] ?? (string) $k, 'nilai' => $b['teks_mentah'] ?? $b['raw_text'] ?? null, 'ragu' => (bool) $b['ragu']];
        }

        $kolomLabel = [];
        $tabel = [];
        foreach ($semantik['tabel'] as $t) {
            foreach ($skema['tabel'] as $st) {
                if ($st['key'] === $t['key']) {
                    foreach ($st['kolom'] as $k) {
                        $kolomLabel[$t['key']][$k['key']] = $k['label'];
                    }
                }
            }
            $kolom = [];
            $baris = [];
            foreach ($t['sel'] as $s) {
                $kk = $s['kolom'].'|'.$s['pengulangan'];
                $kolom[$kk] ??= ($kolomLabel[$t['key']][$s['kolom']] ?? $s['kolom']).($s['pengulangan'] > 0 ? ' '.$s['pengulangan'] : '');
                $kb = $s['titik_ukur'] !== null ? 'T'.$s['titik_ukur'] : (isset($s['baris_ke']) ? 'B'.$s['baris_ke'] : 'L'.($s['titik_teks'] ?? ''));
                $selLama = ['teks' => $s['teks_mentah'] ?? $s['raw_text'], 'kosong' => $s['status'] === 'kosong', 'dicoret' => $s['status'] === 'dicoret_diganti', 'ragu' => (bool) $s['ragu']];
                // Dua sel semantik jatuh ke baris+kolom yang sama (kunci baris tak unik: titik kembar, label kembar): jangan
                // saling timpa diam-diam. Nilai kedua pindah ke baris sendiri, keduanya ditandai ragu; tak ada yang hilang/yakin.
                while (isset($baris[$kb]['sel'][$kk]) && ! ($baris[$kb]['sel'][$kk]['kosong'] ?? false) && ! $selLama['kosong']) {
                    $baris[$kb]['sel'][$kk]['ragu'] = true;
                    $selLama['ragu'] = true;
                    $kb .= '+';
                }
                $baris[$kb]['label'] ??= $s['titik_teks'] ?? ($s['titik_ukur'] !== null ? (string) $s['titik_ukur'] : '');
                if (! $selLama['kosong'] || ! isset($baris[$kb]['sel'][$kk])) {
                    $baris[$kb]['sel'][$kk] = $selLama;
                }
            }
            $kosong = ['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => false];
            $barisKontrak = [];
            foreach ($baris as $b) {
                $row = [['teks' => $b['label'] === '' ? null : $b['label'], 'kosong' => $b['label'] === '', 'dicoret' => false, 'ragu' => false]];
                foreach (array_keys($kolom) as $kk) {
                    $row[] = $b['sel'][$kk] ?? $kosong;
                }
                $barisKontrak[] = $row;
            }
            $tabel[] = ['judul' => $t['judul'] !== '' ? $t['judul'] : null, 'kolom' => ['Titik', ...array_values($kolom)], 'baris' => $barisKontrak];
        }

        return [
            'nama_alat' => $semantik['identitas_lembar']['nama_alat'] ?? null,
            'judul' => $semantik['identitas_lembar']['judul'] ?? null,
            'identitas' => $identitas,
            'tabel' => $tabel,
        ];
    }

    /** Semua sebab = Gemini menjawab tetapi isinya tak terpakai (bukan galat jaringan / HTTP). */
    private static function jawabanRusak(array $sebab): bool
    {
        $sebab = array_values(array_filter($sebab, fn ($s): bool => $s !== null && $s !== ''));

        return $sebab !== [] && array_filter($sebab, fn ($s): bool => preg_match('/^(jawaban_bukan_skema|selesai_|max_tokens|olah_galat)/', (string) $s) !== 1) === [];
    }

    /**
     * Jawaban 200 tanpa sel dengan alasan terbaca (foto bukan lembar, jawaban model rusak). Bentuk kontrak tetap utuh.
     *
     * @return array<string, mixed>
     */
    /**
     * Kunci TAMBAHAN hasil identifikasi: `profil_ragu` + `kandidat_profil` hanya bila ragu; `jejak_deteksi` alasan singkat.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $deteksi
     * @return array<string, mixed>
     */
    private static function tambahKandidat(array $data, array $deteksi): array
    {
        if (($deteksi['ragu'] ?? false) === true) {
            $data['profil_ragu'] = true;
            $data['kandidat_profil'] = $deteksi['kandidat'];
        }
        if (($deteksi['jejak'] ?? []) !== []) {
            $data['jejak_deteksi'] = $deteksi['jejak'];
        }

        return $data;
    }

    private function jawabanKosong(string $alasan, string $model, int $durasi, ?int $tokenMasuk, ?int $tokenKeluar, ?string $sebab): array
    {
        return [
            'data' => self::rapikan([]) + ['alasan_kosong' => $alasan],
            'model' => $model,
            'durasi_ms' => $durasi,
            'input_tokens' => $tokenMasuk,
            'output_tokens' => $tokenKeluar,
            'sebab' => $sebab,
            'sebab_semantik' => null,
            'jumlah_panggilan' => $this->hitungPanggilan,
        ];
    }

    /**
     * Lembar di foto ternyata jenis lain dari profil yang diminta: `kode_profil_terdeteksi` + `profil_beda` +
     * `daftar_field_terdeteksi` (kunci/label/satuan lembar yang terdeteksi). Pemetaan ke field yang DIMINTA (menurut
     * makna) tetap ada di `semantik`. Galat apa pun di sini tidak menjatuhkan jawaban.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $semantik
     * @param  array<string, mixed>|null  $skema
     * @return array<string, mixed>
     */
    private function tandaiProfilBeda(array $data, array $semantik, ?array $skema): array
    {
        try {
            $nama = $semantik['identitas_lembar']['nama_alat'] ?? null;
            $judul = $semantik['identitas_lembar']['judul'] ?? null;
            if (($nama === null || $nama === '') && ($judul === null || $judul === '')) {
                return $data;
            }
            $hasil = app(DeteksiProfilDariBacaan::class)->deteksi($nama, $judul);
            $diminta = $skema['profil'] ?? null;
            if ($hasil['kode'] === null || $hasil['kode'] === $diminta) {
                return $data;
            }
            $data['kode_profil_terdeteksi'] = $hasil['kode'];
            $data['sumber_deteksi'] = $hasil['sumber'];
            if ($diminta !== null && $diminta !== 'daftar_field' && ! str_contains((string) $diminta, '+df:')) {
                $data['profil_beda'] = true;
                $profilDeteksi = app(CalibrationProfileRegistry::class)->untukKode($hasil['kode']);
                $skemaDeteksi = $profilDeteksi !== null ? app(SkemaLembarPindai::class)->dariProfil($profilDeteksi, $this->organisasiPemanggil()) : null;
                if ($skemaDeteksi !== null) {
                    $data['daftar_field_terdeteksi'] = SkemaLembarPindai::ringkas($skemaDeteksi);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $data;
    }

    /**
     * Kirim sekumpulan badan permintaan Gemini paralel lewat pool. Kunci antrean = nama respons
     * (`run1`, `run2`, `sem`); `sem` memakai batas waktu semantik dan TANPA coba ulang. `$batasSem` (detik) memotong
     * batas waktu `sem` lebih ketat dari sisa tenggat (panggilan eskalasi/cadangan harus selesai sebelum tenggat).
     *
     * @param  array<string, array<string, mixed>>  $antrean
     * @return array<string, mixed>
     */
    private function kirimPool(array $antrean, string $apiKey, string $url, ?int $batasSem = null): array
    {
        $this->hitungPanggilan += count($antrean);

        return Http::pool(function (Pool $pool) use ($antrean, $apiKey, $url, $batasSem): array {
            $permintaan = [];
            foreach ($antrean as $nama => $isiBadan) {
                $permintaan[] = $pool->as($nama)
                    ->baseUrl((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'))
                    ->withHeaders(['x-goog-api-key' => $apiKey])
                    ->acceptJson()
                    ->asJson()
                    ->timeout($nama === 'sem' ? ($batasSem !== null ? max(5, min($batasSem, $this->batasSemantikEfektif())) : $this->batasSemantikEfektif()) : $this->batasWaktu())
                    ->connectTimeout(10)
                    // Satu kali coba ulang, HANYA untuk 429/5xx (beban/kuota sesaat di sisi Google). Waktu
                    // habis (`ConnectionException`) TIDAK diulang: HP punya jalur cadangan.
                    // Jeda 1,5 s: run yang kena 429 dicoba ulang sendiri sebelum dianggap gagal (yang membuat
                    // SEMUA sel ragu di baca ganda). Terburuk 30 + 1,5 + 30 s, masih di bawah 75 s klien.
                    ->when($nama !== 'sem', fn ($p) => $p->retry(2, 1500, fn (Throwable $e): bool => $e instanceof RequestException
                        && in_array($e->response->status(), self::STATUS_COBA_ULANG, true), throw: false))
                    // Semantik TANPA coba ulang: terburuk tetap satu batas waktu (85 s), di bawah 130 s klien,
                    // dan tidak ditagih dua kali.
                    ->post($url, $isiBadan);
            }

            return $permintaan;
        });
    }

    /**
     * Satu respons pool -> data kontrak atau sebab gagal, plus token bila ada.
     *
     * @return array{data: array<string, mixed>|null, sebab: string, input_tokens: int|null, output_tokens: int|null}
     */
    private function olahSatu(mixed $resp): array
    {
        $gagal = fn (string $sebab, array $json = []): array => ['data' => null, 'sebab' => $sebab, ...self::token($json)];

        if ($resp instanceof ConnectionException) {
            return $gagal('koneksi');
        }
        if (! $resp instanceof Response) {
            return $gagal('tidak_diketahui');
        }
        if ($resp->failed()) {
            return $gagal('http_'.$resp->status());
        }

        $json = (array) $resp->json();
        $alasan = (string) ($json['candidates'][0]['finishReason'] ?? '');
        // `MAX_TOKENS` = JSON terpotong; lebih baik gagal daripada mengisi sel dari JSON separuh.
        if ($alasan !== '' && $alasan !== 'STOP') {
            return $gagal('selesai_'.strtolower($alasan), $json);
        }

        $data = $this->uraiJawaban($resp);
        if ($data === null) {
            return $gagal('jawaban_bukan_skema', $json);
        }

        $rapi = self::tandaiBentukAneh(self::rapikan($data));
        if (($data['bk'] ?? false) === true) {
            // Penanda sementara (dibaca [baca], tidak ikut ke jawaban lewat jalur gabung).
            $rapi['bukan_lembar'] = true;
        }

        return ['data' => $rapi, 'sebab' => '', ...self::token($json)];
    }

    /**
     * Gabung dua bacaan per POSISI (tabel ke-i, baris ke-j, kolom ke-k; identitas per label dan
     * urutan kemunculannya). Kerangka selalu dari run 1; tidak ada sel yang diambil atau dikarang
     * dari run 2 di luar kerangka itu. Sel tanpa pasangan posisi (struktur beda) = ragu.
     *
     * @param  array<string, mixed>  $a  run 1 (bentuk kontrak)
     * @param  array<string, mixed>  $b  run 2 (bentuk kontrak)
     * @return array<string, mixed>
     */
    public static function gabung(array $a, array $b): array
    {
        $identitasB = [];
        foreach ($b['identitas'] as $baris) {
            $identitasB[$baris['label']][] = $baris;
        }
        $terpakai = [];
        $identitas = [];
        foreach ($a['identitas'] as $baris) {
            $ke = $terpakai[$baris['label']] = ($terpakai[$baris['label']] ?? -1) + 1;
            $pasangan = $identitasB[$baris['label']][$ke] ?? null;
            if ($pasangan === null) {
                $identitas[] = ['label' => $baris['label'], 'nilai' => $baris['nilai'], 'ragu' => true];

                continue;
            }
            $sama = $baris['nilai'] === $pasangan['nilai'];
            $identitas[] = [
                'label' => $baris['label'],
                // Satu kosong, satu berisi = tidak tahu mana yang benar: null.
                'nilai' => ! $sama && ($baris['nilai'] === null || $pasangan['nilai'] === null) ? null : $baris['nilai'],
                'ragu' => ! $sama || $baris['ragu'] || $pasangan['ragu'],
            ];
        }

        // Tabel dipasangkan per ISI, bukan per indeks: dua run sering memecah tabel berbeda (3 vs 4
        // tabel, baris judul/sub-judul bergeser). Kedua run diratakan jadi satu daftar baris
        // berurutan lintas tabel, lalu baris disejajarkan ([sejajarkanBaris]). Kerangka tetap run 1.
        $barisB = [];
        foreach ($b['tabel'] as $t) {
            foreach ($t['baris'] as $sel) {
                $barisB[] = $sel;
            }
        }
        $barisA = [];
        foreach ($a['tabel'] as $t) {
            foreach ($t['baris'] as $sel) {
                $barisA[] = $sel;
            }
        }
        $pasangan = self::sejajarkanBaris($barisA, $barisB);

        $tabel = [];
        $n = 0;
        foreach ($a['tabel'] as $t) {
            $baris = [];
            foreach ($t['baris'] as $sel) {
                $baris[] = isset($pasangan[$n])
                    ? self::gabungBaris($sel, $barisB[$pasangan[$n]])
                    : array_map(fn (array $s): array => self::gabungSel($s, null), $sel);
                $n++;
            }
            $tabel[] = ['judul' => $t['judul'], 'kolom' => $t['kolom'], 'baris' => $baris];
        }

        $hasil = [
            'nama_alat' => $a['nama_alat'],
            'judul' => $a['judul'],
            'identitas' => $identitas,
            'tabel' => $tabel,
        ];
        // Kotak centang: dua bacaan harus sepakat per label; beda = tidak jelas (tidak pernah dicentang).
        if (isset($a['centang'])) {
            $lain = [];
            foreach ($b['centang'] ?? [] as $c) {
                $lain[mb_strtolower($c['label'])] = $c['dicentang'];
            }
            $hasil['centang'] = array_map(function (array $c) use ($lain): array {
                $kunci = mb_strtolower($c['label']);
                $sepakat = array_key_exists($kunci, $lain) && $lain[$kunci] === $c['dicentang'];

                return $sepakat ? $c : ['label' => $c['label'], 'dicentang' => null, 'ragu' => true];
            }, $a['centang']);
        }

        return $hasil;
    }

    /** Ambang kemiripan baris (rasio sel berisi yang sama, sejajar dari kanan). */
    private const AMBANG_BARIS_SAMA = 0.5;

    /**
     * Sejajarkan baris run 1 dan run 2 (LCS berbobot, Needleman-Wunsch tanpa penalti celah):
     * dua baris hanya boleh berpasangan bila [kemiripanBaris] >= ambang; urutan dijaga. Pasangan
     * diutamakan dari celah (skor 1 + kemiripan), jadi baris sub-judul/judul tambahan di salah
     * satu run menjadi celah tanpa menggeser pasangan sesudahnya.
     *
     * @param  list<list<array<string, mixed>>>  $a
     * @param  list<list<array<string, mixed>>>  $b
     * @return array<int, int> indeks baris run 1 => indeks baris run 2
     */
    private static function sejajarkanBaris(array $a, array $b): array
    {
        $na = count($a);
        $nb = count($b);
        $skor = array_fill(0, $na + 1, array_fill(0, $nb + 1, 0.0));
        $mirip = [];
        for ($i = 1; $i <= $na; $i++) {
            for ($j = 1; $j <= $nb; $j++) {
                $terbaik = max($skor[$i - 1][$j], $skor[$i][$j - 1]);
                $m = self::kemiripanBaris($a[$i - 1], $b[$j - 1]);
                if ($m !== null) {
                    $mirip[$i][$j] = $m;
                    $terbaik = max($terbaik, $skor[$i - 1][$j - 1] + 1 + $m);
                }
                $skor[$i][$j] = $terbaik;
            }
        }

        $pasangan = [];
        for ($i = $na, $j = $nb; $i > 0 && $j > 0;) {
            if (isset($mirip[$i][$j]) && abs($skor[$i][$j] - ($skor[$i - 1][$j - 1] + 1 + $mirip[$i][$j])) < 1e-9) {
                $pasangan[$i - 1] = $j - 1;
                $i--;
                $j--;
            } elseif ($skor[$i - 1][$j] >= $skor[$i][$j - 1]) {
                $i--;
            } else {
                $j--;
            }
        }

        // Isi celah: di antara dua jangkar (dan di ujung), celah yang jumlah barisnya SAMA di kedua
        // run dipasangkan per posisi. Tanpa ini baris yang isinya beda (mis. "0.0" lawan "6.0")
        // gagal ambang dan jadi tanpa pasangan, sehingga sel kosong-lawan-berisi di baris itu tidak
        // pernah ditandai: itu salah diam. Dipasangkan, perbedaannya justru ditandai ragu.
        ksort($pasangan);
        $hasil = $pasangan;
        $sebelumA = -1;
        $sebelumB = -1;
        // `+`, bukan spread: spread menomori ulang kunci integer.
        foreach ($pasangan + [$na => $nb] as $i => $j) {
            $celah = $i - $sebelumA - 1;
            if ($celah > 0 && $celah === $j - $sebelumB - 1) {
                for ($t = 1; $t <= $celah; $t++) {
                    $hasil[$sebelumA + $t] = $sebelumB + $t;
                }
            }
            $sebelumA = $i;
            $sebelumB = $j;
        }
        ksort($hasil);

        return $hasil;
    }

    /**
     * Kemiripan dua baris, atau null bila tidak boleh dipasangkan. Sel dibandingkan sejajar dari
     * KANAN (kolom nilai di kanan; kolom nomor/label di kiri sering hilang di salah satu run).
     * Rasio = sel berisi yang teksnya sama / sel berisi terbanyak di salah satu baris. Boleh
     * dipasangkan bila rasio >= ambang, atau sel berisi pertama (label) identik. Dua baris yang
     * sama-sama kosong boleh dipasangkan dengan kemiripan 0.
     *
     * @param  list<array<string, mixed>>  $a
     * @param  list<array<string, mixed>>  $b
     */
    private static function kemiripanBaris(array $a, array $b): ?float
    {
        $isiA = array_values(array_filter($a, fn (array $s): bool => ! $s['kosong']));
        $isiB = array_values(array_filter($b, fn (array $s): bool => ! $s['kosong']));
        if ($isiA === [] && $isiB === []) {
            return 0.0;
        }
        if ($isiA === [] || $isiB === []) {
            return null;
        }

        $sama = 0;
        $na = count($a);
        $nb = count($b);
        for ($k = 1; $k <= min($na, $nb); $k++) {
            $x = $a[$na - $k];
            $y = $b[$nb - $k];
            if (! $x['kosong'] && ! $y['kosong'] && $x['teks'] !== null && $x['teks'] === $y['teks']) {
                $sama++;
            }
        }
        $rasio = $sama / max(count($isiA), count($isiB));

        $labelSama = $isiA[0]['teks'] !== null && $isiA[0]['teks'] === $isiB[0]['teks'];

        return $rasio >= self::AMBANG_BARIS_SAMA || $labelSama ? $rasio : null;
    }

    /**
     * Sel dua baris yang berpasangan. Jumlah kolom sama: per posisi. Beda: sel berisi yang teksnya
     * sama dipasangkan lewat LCS (urutan dijaga), sisanya dibandingkan sejajar dari kanan bila
     * lawannya juga belum terpakai; yang tetap tanpa pasangan = ragu bila berisi.
     *
     * @param  list<array<string, mixed>>  $a
     * @param  list<array<string, mixed>>  $b
     * @return list<array<string, mixed>>
     */
    private static function gabungBaris(array $a, array $b): array
    {
        $na = count($a);
        $nb = count($b);
        if ($na === $nb) {
            return array_map(fn (array $x, array $y): array => self::gabungSel($x, $y), $a, $b);
        }

        $kunci = fn (array $s): ?string => $s['kosong'] || $s['teks'] === null ? null : $s['teks'];
        $l = array_fill(0, $na + 1, array_fill(0, $nb + 1, 0));
        for ($i = $na - 1; $i >= 0; $i--) {
            for ($j = $nb - 1; $j >= 0; $j--) {
                $l[$i][$j] = $kunci($a[$i]) !== null && $kunci($a[$i]) === $kunci($b[$j])
                    ? $l[$i + 1][$j + 1] + 1
                    : max($l[$i + 1][$j], $l[$i][$j + 1]);
            }
        }
        $cocok = [];
        for ($i = 0, $j = 0; $i < $na && $j < $nb;) {
            if ($kunci($a[$i]) !== null && $kunci($a[$i]) === $kunci($b[$j])) {
                $cocok[$i] = $j;
                $i++;
                $j++;
            } elseif ($l[$i + 1][$j] >= $l[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        $terpakai = array_flip($cocok);
        // Run 1 lebih lebar dan SEMUA sel yang cocok konsisten dengan sejajar-kanan (geser = selisih
        // lebar): run 2 hanya tidak membaca kolom di KIRI (nomor/label; kolom nilai di kanan). Sel yang
        // menjorok kiri itu dibiarkan apa adanya; sel kanan tetap dibandingkan satu per satu, jadi
        // nilai yang beda tetap ragu. Selain kasus ini, sel tanpa pasangan yang berisi = ragu.
        $geser = $na - $nb;
        $kiriTerverifikasi = $geser > 0 && $cocok !== []
            && array_filter($cocok, fn (int $j, int $i): bool => $i - $j !== $geser, ARRAY_FILTER_USE_BOTH) === [];
        $hasil = [];
        foreach ($a as $i => $sel) {
            if (isset($cocok[$i])) {
                $hasil[] = self::gabungSel($sel, $b[$cocok[$i]]);

                continue;
            }
            if ($kiriTerverifikasi && $i < $na - $nb) {
                $hasil[] = $sel;

                continue;
            }
            $kanan = $i - ($na - $nb);
            $lawan = $kanan >= 0 && $kanan < $nb && ! isset($terpakai[$kanan]) ? $b[$kanan] : null;
            $hasil[] = self::gabungSel($sel, $lawan);
        }

        return $hasil;
    }

    /**
     * @param  array{teks: string|null, kosong: bool, dicoret: bool, ragu: bool}  $a
     * @param  array{teks: string|null, kosong: bool, dicoret: bool, ragu: bool}|null  $b
     * @return array{teks: string|null, kosong: bool, dicoret: bool, ragu: bool}
     */
    private static function gabungSel(array $a, ?array $b): array
    {
        if ($b === null) {
            // Tanpa pasangan: sel berisi tidak terverifikasi; sel kosong tetap kosong apa adanya.
            return $a['kosong'] ? $a : array_replace($a, ['ragu' => true]);
        }
        if ($a['kosong'] && $b['kosong']) {
            return ['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => $a['ragu'] || $b['ragu']];
        }
        if ($a['kosong'] !== $b['kosong']) {
            // Satu run melihat kosong, yang lain berisi: tidak terverifikasi.
            return ['teks' => null, 'kosong' => false, 'dicoret' => $a['dicoret'] || $b['dicoret'], 'ragu' => true];
        }

        return [
            'teks' => $a['teks'],
            'kosong' => false,
            'dicoret' => $a['dicoret'] || $b['dicoret'],
            'ragu' => $a['teks'] !== $b['teks'] || $a['dicoret'] !== $b['dicoret'] || $a['ragu'] || $b['ragu'],
        ];
    }

    /**
     * Hanya satu bacaan yang berhasil: tidak ada pembanding, jadi semua sel dan nilai identitas
     * yang berisi ditandai ragu. Sel kosong tetap kosong.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function tandaiRaguSemua(array $data): array
    {
        foreach ($data['identitas'] as $n => $baris) {
            if ($baris['nilai'] !== null) {
                $data['identitas'][$n]['ragu'] = true;
            }
        }
        foreach ($data['centang'] ?? [] as $n => $c) {
            if ($c['dicentang'] === true) {
                $data['centang'][$n]['ragu'] = true;
            }
        }
        foreach ($data['tabel'] as $i => $t) {
            foreach ($t['baris'] as $j => $sel) {
                foreach ($sel as $k => $s) {
                    if (! $s['kosong']) {
                        $data['tabel'][$i]['baris'][$j][$k]['ragu'] = true;
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Badan permintaan panggilan semantik (skema sasaran + bukti per nilai). Token keluar lebih besar
     * daripada jalur ringkas karena tiap sel membawa kotak dan keyakinan: batasnya digandakan.
     *
     * @param  array<string, mixed>  $skema
     * @return array<string, mixed>
     */
    private function badanSemantik(string $isiGambar, string $mimeType, ?string $petunjukAlat, array $skema): array
    {
        return [
            'system_instruction' => ['parts' => [['text' => PembacaSemantik::instruksiSistem($skema)]]],
            'contents' => [[
                'role' => 'user',
                'parts' => [
                    ['inline_data' => ['mime_type' => $mimeType, 'data' => base64_encode($isiGambar)]],
                    ['text' => PembacaSemantik::instruksiPengguna($petunjukAlat)],
                ],
            ]],
            'generationConfig' => $this->konfigurasiGenerasi(
                PembacaSemantik::skemaJawaban(),
                $this->anggaranTokenSemantik($skema),
                true,
            ),
        ];
    }

    /**
     * Anggaran token keluaran semantik: dasar 2x batas pindai, naik menurut jumlah sel yang mungkin
     * (~100 token/sel + sisa untuk berpikir), dibatasi `pindai_maks_token_semantik_batas` (bawaan 65536 = batas keluaran model).
     *
     * @param  array<string, mixed>  $skema
     */
    private function anggaranTokenSemantik(array $skema): int
    {
        $dasar = max(512, 2 * (int) config('services.gemini.pindai_maks_token', 8192));
        $batas = max($dasar, (int) config('services.gemini.pindai_maks_token_semantik_batas', 65536));

        return min($batas, max($dasar, 100 * PembacaSemantik::perkiraanSel($skema) + 4096));
    }

    /**
     * Evaluasi lokal saja: salin teks jawaban model apa adanya ke `GEMINI_PINDAI_DUMP_JAWABAN_DIR` (mati bila kosong).
     * Tidak pernah mengganggu pembacaan: galat tulis ditelan.
     */
    private function dumpJawabanMentah(Response $resp): void
    {
        $dir = trim((string) config('services.gemini.pindai_dump_jawaban_dir', ''));
        // Jawaban mentah memuat tulisan lembar kerja (nama pelanggan): TIDAK PERNAH ditulis di produksi, apa pun env-nya.
        if ($dir === '' || app()->isProduction()) {
            return;
        }
        try {
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            // Batas jumlah berkas (bawaan 500) dan total ukuran (bawaan 20 MB): lewat batas = berhenti menulis.
            $maksBerkas = max(1, (int) config('services.gemini.pindai_dump_jawaban_maks_berkas', 500));
            $maksByte = max(1024, (int) config('services.gemini.pindai_dump_jawaban_maks_byte', 20 * 1024 * 1024));
            $ada = glob(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'*.json') ?: [];
            if (count($ada) >= $maksBerkas || array_sum(array_map(static fn (string $b): int => (int) @filesize($b), $ada)) >= $maksByte) {
                return;
            }
            $teks = '';
            foreach ((array) $resp->json('candidates.0.content.parts', []) as $bagian) {
                if (is_array($bagian) && ($bagian['thought'] ?? false) !== true) {
                    $teks .= (string) ($bagian['text'] ?? '');
                }
            }
            file_put_contents(
                rtrim($dir, '/\\').DIRECTORY_SEPARATOR.date('Ymd-His').'-'.str_replace('.', '', sprintf('%.6f', microtime(true) - floor(microtime(true)))).'-'.bin2hex(random_bytes(4)).'-'.preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($this->modelOverride ?? $this->model())).'.json',
                json_encode(['model' => $this->modelOverride ?? $this->model(), 'jawaban_mentah' => $teks], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            );
        } catch (Throwable) {
            // diam: alat evaluasi tidak boleh merusak jalur produksi
        }
    }

    /**
     * Respons panggilan semantik -> struktur `semantik` tervalidasi, atau null (galat apa pun menjatuhkan
     * HANYA lapisan ini; jawaban lama tetap utuh). `sebab` = kode pendek kenapa null (tanpa isi apa pun dari
     * foto atau jawaban): koneksi, tidak_ada_respons, http_<status>, selesai_<alasan>, jawaban_bukan_skema,
     * olah_galat. null bila berhasil.
     *
     * @param  array<string, mixed>  $skema
     * @return array{data: array<string, mixed>|null, input_tokens: int|null, output_tokens: int|null, sebab: string|null}
     */
    private function olahSemantik(mixed $resp, array $skema, ?CalibrationProfile $profil): array
    {
        if ($resp instanceof ConnectionException) {
            return ['data' => null, 'input_tokens' => null, 'output_tokens' => null, 'sebab' => 'koneksi'];
        }
        if (! $resp instanceof Response) {
            return ['data' => null, 'input_tokens' => null, 'output_tokens' => null, 'sebab' => 'tidak_ada_respons'];
        }
        if ($resp->failed()) {
            return ['data' => null, 'input_tokens' => null, 'output_tokens' => null, 'sebab' => 'http_'.$resp->status()];
        }
        $this->dumpJawabanMentah($resp);
        $json = (array) $resp->json();
        $token = self::token($json);
        $alasan = (string) ($json['candidates'][0]['finishReason'] ?? '');
        if ($alasan !== '' && $alasan !== 'STOP') {
            // `MAX_TOKENS` = JSON terpotong (lembar padat): tanpa semantik, bacaan utama tetap dipakai (tidak ada JSON separuh).
            return ['data' => null, 'sebab' => $alasan === 'MAX_TOKENS' ? 'max_tokens' : 'selesai_'.strtolower(preg_replace('/[^A-Za-z_]/', '', $alasan) ?? '')] + $token;
        }
        $jawaban = $this->uraiJawaban($resp);
        if ($jawaban === null || ! array_key_exists('f', $jawaban)) {
            return ['data' => null, 'sebab' => 'jawaban_bukan_skema'] + $token;
        }

        try {
            $data = PembacaSemantik::olah($jawaban, $skema, $profil);
            // Alat evaluasi: teks respons model apa adanya (sebelum diolah), supaya "model tak mengisi" bisa dibedakan dari
            // "sel dibuang saat parsing". Hanya muncul di respons bila env GEMINI_PINDAI_SERTAKAN_JAWABAN_MENTAH=true (bawaan mati);
            // tidak disimpan di server dan tidak mengubah hasil pembacaan.
            if (config('services.gemini.pindai_sertakan_jawaban_mentah', false) === true) {
                $data['jawaban_mentah'] = $this->teksJawaban($resp);
            }

            return ['data' => $data, 'sebab' => null] + $token;
        } catch (Throwable $e) {
            report($e);

            return ['data' => null, 'sebab' => 'olah_galat'] + $token;
        }
    }

    /**
     * Baca ulang tiap nilai berisi dari potongan fotonya (satu panggilan). Gagal / dilewati = tak satu pun
     * nilai terverifikasi, jadi semuanya ragu (bukan dianggap benar).
     *
     * @param  array<string, mixed>  $semantik
     * @return array{data: array<string, mixed>, input_tokens: int|null, output_tokens: int|null}
     */
    private function bacaUlang(array $semantik, string $isiGambar, string $apiKey, int $mulai): array
    {
        // Dengan GEMINI_PINDAI_BACA_ULANG_SEMUA=true: tiap nilai berangka dibaca ulang dari POTONGAN sel (bukan hanya yang ragu): dua bacaan foto penuh
        // bisa sama-sama salah (mis. nilai dicoret terbaca sebagai nilai akhir) dan tidak ada yang menandainya.
        $daftar = BacaUlangNilai::daftar($semantik, filter_var(config('services.gemini.pindai_baca_ulang_semua', false), FILTER_VALIDATE_BOOLEAN));
        if ($daftar === []) {
            // Tidak ada nilai yang perlu diverifikasi: TANPA panggilan.
            return ['data' => BacaUlangNilai::gabung($semantik, [], []), 'input_tokens' => null, 'output_tokens' => null];
        }
        $tanpaToken = ['input_tokens' => null, 'output_tokens' => null];
        if (! $this->ambilJatah(1, ['baca_ulang' => 1])) {
            // Kuota habis: turun mulus, nilai yang perlu dibaca ulang tetap ragu (tidak terverifikasi).
            return ['data' => BacaUlangNilai::gabung($semantik, $daftar, [], true)] + $tanpaToken;
        }
        if ($this->durasi($mulai) > self::MS_MAKS_SEBELUM_BACA_ULANG) {
            return ['data' => BacaUlangNilai::gabung($semantik, $daftar, [], true)] + $tanpaToken;
        }

        $bagian = [];
        $citra = PengamanCitra::dekode($isiGambar);
        foreach ($citra === null ? [] : array_slice($daftar, 0, BacaUlangNilai::MAKS_POTONGAN) as $butir) {
            $potongan = BacaUlangNilai::potong($citra, $butir['bbox']);
            if ($potongan !== null) {
                $bagian[] = ['text' => 'Crop '.$butir['id']];
                $bagian[] = ['inline_data' => ['mime_type' => 'image/jpeg', 'data' => $potongan]];
            }
        }
        if ($bagian === []) {
            return ['data' => BacaUlangNilai::gabung($semantik, $daftar, [], true)] + $tanpaToken;
        }
        $bagian[] = ['text' => 'Return t for each crop.'];

        try {
            $this->hitungPanggilan++;
            $resp = Http::baseUrl((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'))
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->asJson()
                ->timeout(self::BATAS_BACA_ULANG)
                ->connectTimeout(10)
                ->post('/v1beta/models/'.rawurlencode($this->model()).':generateContent', [
                    'system_instruction' => ['parts' => [['text' => BacaUlangNilai::instruksi()]]],
                    'contents' => [['role' => 'user', 'parts' => $bagian]],
                    'generationConfig' => $this->konfigurasiGenerasi(
                        BacaUlangNilai::skemaJawaban(),
                        max(512, 24 * count($daftar) + 256),
                        true,
                    ),
                ]);
        } catch (Throwable) {
            return ['data' => BacaUlangNilai::gabung($semantik, $daftar, [], true)] + $tanpaToken;
        }

        $json = $resp->failed() ? [] : (array) $resp->json();
        $token = self::token($json);
        $alasan = (string) ($json['candidates'][0]['finishReason'] ?? '');
        $jawaban = $json !== [] && ($alasan === '' || $alasan === 'STOP') ? $this->uraiJawabanBebas($resp) : null;
        if (! is_array($jawaban) || ! is_array($jawaban['r'] ?? null)) {
            return ['data' => BacaUlangNilai::gabung($semantik, $daftar, [], true)] + $token;
        }

        $bacaan = [];
        foreach ($jawaban['r'] as $r) {
            if (is_array($r) && is_int($r['i'] ?? null) && is_string($r['t'] ?? null)) {
                $bacaan[$r['i']] ??= $r['t'];
            }
        }

        return ['data' => BacaUlangNilai::gabung($semantik, $daftar, $bacaan)] + $token;
    }

    /**
     * Teks sel per BARIS di tabel kontrak lama (untuk dibandingkan ke bacaan semantik). Posisi dipertahankan:
     * sel kosong/bukan teks = null, supaya sel pertama baris tetap dikenali sebagai label barisnya.
     *
     * @param  array<string, mixed>  $data
     * @return list<list<string|null>>
     */
    private static function barisTeks(array $data): array
    {
        $hasil = [];
        foreach ($data['tabel'] ?? [] as $t) {
            foreach ($t['baris'] ?? [] as $baris) {
                $hasil[] = array_values(array_map(fn (mixed $sel): ?string => is_array($sel) && is_string($sel['teks'] ?? null) ? $sel['teks'] : null, (array) $baris));
            }
        }

        return $hasil;
    }

    /**
     * Nilai identitas (di luar tabel) dari bacaan penuh pertama. Tanpa ini nilai `bidang` semantik tidak punya
     * pembanding sama sekali dan SEMUANYA ditandai tak-sepakat.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function teksIdentitas(array $data): array
    {
        $hasil = [];
        foreach ($data['identitas'] ?? [] as $i) {
            if (is_array($i) && is_string($i['nilai'] ?? null) && trim($i['nilai']) !== '') {
                $hasil[] = $i['nilai'];
            }
        }

        return $hasil;
    }

    /**
     * Sel tabel lama yang tampak ANGKA tetapi tidak ditemukan di bacaan semantik (nilai atau titik tercetak)
     * ditandai `ragu` (nomor baris bulat di sel pertama dilewati: itu label cetak). Ini menjaga manfaat baca ganda untuk kunci lama tanpa panggilan penuh kedua.
     * Hanya menandai; teks tidak diubah.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $semantik
     * @return array<string, mixed>
     */
    private static function tandaiLegacyTakSepakat(array $data, array $semantik): array
    {
        $ada = [];
        $catat = function (mixed $t) use (&$ada): void {
            if (is_string($t) && $t !== '') {
                $ada[str_replace(',', '.', trim($t))] = true;
            }
        };
        foreach ($semantik['bidang'] as $b) {
            $catat($b['raw_text'] ?? null);
        }
        foreach ($semantik['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                $catat($s['raw_text'] ?? null);
                $catat($s['titik_teks'] ?? null);
            }
        }
        foreach ($data['tabel'] as $i => $t) {
            foreach ($t['baris'] as $j => $baris) {
                $pertama = array_key_first($baris);
                foreach ($baris as $k => $sel) {
                    $teks = $sel['teks'] ?? null;
                    // Nomor baris/pengulangan tercetak di sel pertama (1, 2, 3 ...) adalah label, bukan nilai yang dibaca.
                    if ($k === $pertama && is_string($teks) && preg_match('/^\d{1,3}$/', trim($teks)) === 1) {
                        continue;
                    }
                    if (is_string($teks) && BuktiNilai::uraiAngka($teks) !== null && ! isset($ada[str_replace(',', '.', $teks)])) {
                        $data['tabel'][$i]['baris'][$j][$k]['ragu'] = true;
                    }
                }
            }
        }

        return $data;
    }

    /** Teks respons model (bagian bukan-pikiran) apa adanya. */
    private function teksJawaban(Response $resp): string
    {
        $teks = '';
        foreach ((array) $resp->json('candidates.0.content.parts', []) as $bagian) {
            if (is_array($bagian) && ($bagian['thought'] ?? false) !== true) {
                $teks .= (string) ($bagian['text'] ?? '');
            }
        }

        return $teks;
    }

    /** @return array<string, mixed>|null JSON jawaban apa adanya (tanpa syarat kunci `tb`). */
    private function uraiJawabanBebas(Response $resp): ?array
    {
        $teks = '';
        foreach ((array) $resp->json('candidates.0.content.parts', []) as $bagian) {
            if (is_array($bagian) && ($bagian['thought'] ?? false) !== true) {
                $teks .= (string) ($bagian['text'] ?? '');
            }
        }
        $data = json_decode($teks, true);

        return is_array($data) && ! array_is_list($data) ? $data : null;
    }

    /**
     * `thinkingLevel` efektif. gemini-3.8-flash mendukung low|medium|high dan MENOLAK `minimal` (400, docs
     * ai.google.dev/gemini-api/docs/models/gemini-3.8-flash, dicek 15 Des 2026). Env lama `GEMINI_PINDAI_THINKING=minimal`
     * yang masih hidup di dashboard dinaikkan ke `low` untuk model yang menolaknya, supaya tidak 400 diam-diam.
     */
    private function tingkatBerpikir(): string
    {
        $tingkat = strtolower(trim((string) config('services.gemini.pindai_thinking', 'minimal')));
        if ($tingkat === 'minimal' && preg_match('/^gemini-(?:3\.(?:[89]|\d{2,})|[4-9])/', $this->modelOverride ?? $this->model()) === 1) {
            return 'low';
        }

        return $tingkat;
    }

    /** @return array<string, mixed> */
    private function konfigurasiGenerasi(?array $skemaJawaban = null, ?int $maksToken = null, bool $suhuNol = false): array
    {
        $konfig = [
            'responseMimeType' => 'application/json',
            'responseJsonSchema' => $skemaJawaban ?? self::skema(),
            // Batas sendiri, bukan `GEMINI_MAX_TOKENS` jalur lain. Termasuk token berpikir.
            'maxOutputTokens' => $maksToken ?? max(256, (int) config('services.gemini.pindai_maks_token', 8192)),
        ];

        // Jalur semantik / baca ulang: pembacaan angka tulisan tangan tidak boleh acak. Jalur ringkas lama
        // sengaja tanpa `temperature` (kontrak permintaannya dijaga test).
        if ($suhuNol) {
            $konfig['temperature'] = 0;
        }

        // `minimal` didukung gemini-3.6-flash, 3.5-flash-lite, 3.1-flash-lite; TIDAK oleh
        // gemini-3.8-flash / Gemini 4 (400). Env kosong = pakai bawaan model.
        $tingkat = $this->tingkatBerpikir();
        if ($tingkat !== '') {
            $konfig['thinkingConfig'] = ['thinkingLevel' => $tingkat];
        }

        return $konfig;
    }

    /**
     * Jumlah token dari `usageMetadata` untuk mengukur biaya per foto. Token berpikir
     * (`thoughtsTokenCount`) ditagih sebagai keluaran, jadi dijumlahkan ke `output_tokens`.
     *
     * @param  array<string, mixed>  $json
     * @return array{input_tokens: int|null, output_tokens: int|null}
     */
    private static function token(array $json): array
    {
        $u = is_array($json['usageMetadata'] ?? null) ? $json['usageMetadata'] : [];
        $angka = static fn (string $k): ?int => is_int($u[$k] ?? null) ? $u[$k] : null;

        $kandidat = $angka('candidatesTokenCount');
        $pikir = $angka('thoughtsTokenCount');

        return [
            'input_tokens' => $angka('promptTokenCount'),
            'output_tokens' => $kandidat === null && $pikir === null ? null : (int) $kandidat + (int) $pikir,
        ];
    }

    /**
     * JSON Schema RINGKAS untuk `generationConfig.responseJsonSchema` (subset yang didukung
     * Gemini: type, properties, required, items). Semua properti `required` dan tanpa null
     * supaya grammar-nya sempit; "tidak ada" ditulis string kosong.
     *
     * @return array<string, mixed>
     */
    public static function skema(): array
    {
        $teks = ['type' => 'string'];

        return [
            'type' => 'object',
            'properties' => [
                'bk' => ['type' => 'boolean', 'description' => 'true ONLY if the photo is clearly not a calibration worksheet at all'],
                'a' => $teks + ['description' => 'instrument name as written, "" if none'],
                't' => $teks + ['description' => 'sheet title / form code as printed, "" if none'],
                'i' => [
                    'type' => 'array',
                    'description' => 'identity fields outside tables: [label, value-code]',
                    'items' => ['type' => 'array', 'items' => $teks],
                ],
                'c' => [
                    'type' => 'array',
                    'description' => 'every printed check box AND every printed choice option (baik/tidak, ya/tidak, Inlab/Insitu, TH-n): [printed label, mark]; mark "v" ticked/crossed/circled, "" not selected, "~" unclear',
                    'items' => ['type' => 'array', 'items' => $teks],
                ],
                'tb' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'j' => $teks + ['description' => 'table title, "" if none'],
                            'k' => ['type' => 'array', 'items' => $teks, 'description' => 'column headers'],
                            'b' => [
                                'type' => 'array',
                                'description' => 'rows; each row = list of cell codes, one per column',
                                'items' => ['type' => 'array', 'items' => $teks],
                            ],
                        ],
                        'required' => ['j', 'k', 'b'],
                    ],
                ],
            ],
            'required' => ['a', 't', 'i', 'c', 'tb'],
        ];
    }

    /**
     * Ragu DETERMINISTIK tanpa panggilan tambahan (biaya nol). Model tidak pernah menulis "~" untuk
     * angka yang meragukan (produksi 11 Des 2026: 216 sel dari dua foto, nol ragu), jadi PHP menandai
     * bentuk yang hampir pasti salah baca di kolom angka:
     *  - sel berisi huruf dan angka bercampur ("5O.1", "l0", "4S") di kolom yang mayoritas angka.
     * Jumlah desimal TIDAK pernah jadi alasan ragu (keputusan pemilik 15 Des 2026: angka berapa pun
     * diterima apa adanya).
     * Hanya MENANDAI; teks tidak diubah dan tidak ada nilai dikarang.
     *
     * @param  array<string, mixed>  $data  bentuk kontrak (hasil [rapikan])
     * @return array<string, mixed>
     */
    public static function tandaiBentukAneh(array $data): array
    {
        $angka = '/^[+-]?\d+(?:[.,](\d+))?$/';
        // Notasi ilmiah (1.5E-3) sah: angka, tidak pernah dinilai anehnya.
        $ilmiah = '/^[+-]?\d+(?:[.,]\d+)?[eE][+-]?\d+$/';
        foreach ($data['tabel'] ?? [] as $i => $t) {
            $lebar = 0;
            foreach ($t['baris'] ?? [] as $b) {
                $lebar = max($lebar, count($b));
            }
            for ($k = 0; $k < $lebar; $k++) {
                $desimal = [];
                $berisi = 0;
                $ilmiahN = 0;
                $lain = 0;
                foreach ($t['baris'] as $b) {
                    $sel = $b[$k] ?? null;
                    if ($sel === null || $sel['kosong'] || $sel['teks'] === null) {
                        continue;
                    }
                    $berisi++;
                    if (preg_match($angka, $sel['teks'], $m) === 1) {
                        $desimal[] = strlen($m[1] ?? '');
                    } elseif (preg_match($ilmiah, $sel['teks']) === 1) {
                        $ilmiahN++;
                    } elseif (! self::campurAngkaHuruf($sel['teks'])) {
                        $lain++;
                    }
                }
                // Kolom angka: sedikitnya 5 sel berisi dan >= 70% berbentuk angka murni (ilmiah ikut angka).
                if ($berisi < 5 || count($desimal) + $ilmiahN < 0.7 * $berisi || $desimal === []) {
                    continue;
                }
                foreach ($t['baris'] as $j => $b) {
                    $sel = $b[$k] ?? null;
                    if ($sel === null || $sel['kosong'] || $sel['teks'] === null || $sel['ragu']) {
                        continue;
                    }
                    $murni = preg_match($angka, $sel['teks'], $m) === 1;
                    // Huruf menempel pada angka ("5O.1", "50.1C") hanya aneh di kolom yang HANYA berisi angka;
                    // kolom yang juga memuat teks lain (label, "n/a") tidak dinilai.
                    $campur = ! $murni && preg_match($ilmiah, $sel['teks']) !== 1 && $lain === 0
                        && self::campurAngkaHuruf($sel['teks']);
                    if ($campur) {
                        $data['tabel'][$i]['baris'][$j][$k]['ragu'] = true;
                    }
                }
            }
        }

        return $data;
    }

    private static function campurAngkaHuruf(string $teks): bool
    {
        return preg_match('/\d/', $teks) === 1 && preg_match('/[A-Za-z]/', $teks) === 1
            && preg_match('/[A-Za-z]{3,}/', $teks) !== 1;
    }

    /**
     * Ekspansi jawaban ringkas model ke kontrak `POST /api/v1/pindai-lembar`. Tidak mengarang
     * isi: field yang hilang atau bertipe salah menjadi null / daftar kosong, dan sel yang
     * bentuknya tidak dikenal menjadi "tidak terbaca" (ragu), tidak pernah kosong.
     *
     * @param  array<string, mixed>  $data
     * @return array{nama_alat: string|null, judul: string|null, identitas: list<array<string, mixed>>, tabel: list<array<string, mixed>>}
     */
    public static function rapikan(array $data): array
    {
        $identitas = [];
        foreach (self::daftar($data['i'] ?? null) as $pasangan) {
            $pasangan = self::daftar($pasangan);
            $label = self::teks($pasangan[0] ?? null);
            if ($label === null) {
                continue;
            }
            [$nilai, $ragu] = self::nilaiBertanda($pasangan[1] ?? '');
            $identitas[] = ['label' => $label, 'nilai' => $nilai, 'ragu' => $ragu];
        }

        $tabel = [];
        foreach (self::daftar($data['tb'] ?? null) as $t) {
            if (! is_array($t)) {
                continue;
            }
            $kolom = [];
            foreach (self::daftar($t['k'] ?? null) as $k) {
                $kolom[] = self::teks($k) ?? '';
            }
            $baris = [];
            foreach (self::daftar($t['b'] ?? null) as $b) {
                $sel = [];
                foreach (self::daftar($b) as $kode) {
                    $sel[] = self::sel($kode);
                }
                $baris[] = $sel;
            }
            $tabel[] = ['judul' => self::teks($t['j'] ?? null), 'kolom' => $kolom, 'baris' => $baris];
        }

        $hasil = [
            'nama_alat' => self::teks($data['a'] ?? null),
            'judul' => self::teks($data['t'] ?? null),
            'identitas' => $identitas,
            'tabel' => $tabel,
        ];

        // Kotak centang (standar yang dipakai): kunci TAMBAHAN, hanya bila model melaporkan kotak. Tanda
        // "v" = tercentang, "" = kotak kosong, "~" = tidak jelas (ragu). Tanda lain tidak pernah dianggap centang.
        $centang = [];
        foreach (self::daftar($data['c'] ?? null) as $pasangan) {
            $pasangan = self::daftar($pasangan);
            $label = self::teks($pasangan[0] ?? null);
            if ($label === null) {
                continue;
            }
            $tanda = strtolower(trim((string) ($pasangan[1] ?? '')));
            // Tanda tick/silang/lingkar dalam bentuk lain tetap berarti tercentang (model tidak selalu menulis "v").
            $tanda = in_array($tanda, ['✓', '✔', '☑', '✅'], true) ? 'v' : $tanda;
            $centang[] = [
                'label' => $label,
                'dicentang' => $tanda === 'v' ? true : ($tanda === '' ? false : null),
                'ragu' => $tanda !== 'v' && $tanda !== '',
            ];
        }
        if ($centang !== []) {
            $hasil['centang'] = $centang;
        }

        return $hasil;
    }

    /**
     * Satu kode sel -> bentuk kontrak. Lihat tabel kode di docblock kelas.
     *
     * @return array{teks: string|null, kosong: bool, dicoret: bool, ragu: bool}
     */
    public static function sel(mixed $kode): array
    {
        if (! is_string($kode)) {
            // null, angka JSON (bentuk tulisannya sudah hilang, mis. "1,50"), objek: tidak terbaca.
            return ['teks' => null, 'kosong' => false, 'dicoret' => false, 'ragu' => true];
        }

        $sisa = trim($kode);
        if ($sisa === '') {
            return ['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => false];
        }

        [$teks, $dicoret, $ragu] = self::uraiPenanda($sisa);
        if ($teks === null && ! $dicoret) {
            // "~" saja: ada tulisan tetapi tidak terbaca. Wajib ragu, bukan kosong.
            $ragu = true;
        }

        return ['teks' => $teks, 'kosong' => false, 'dicoret' => $dicoret, 'ragu' => $ragu];
    }

    /**
     * Nilai identitas bertanda, kode yang sama dengan sel. Kontrak identitas tidak punya
     * `dicoret`, jadi nilai yang dicoret (diganti atau tidak) ditandai `ragu` supaya dicek
     * manusia; nilainya = pengganti, atau null bila tanpa pengganti.
     *
     * @return array{0: string|null, 1: bool}
     */
    private static function nilaiBertanda(mixed $kode): array
    {
        if (! is_string($kode)) {
            return [null, true];
        }
        $sisa = trim($kode);
        if ($sisa === '') {
            return [null, false];
        }
        [$teks, $dicoret, $ragu] = self::uraiPenanda($sisa);

        return [$teks, $ragu || $dicoret || $teks === null];
    }

    /**
     * Penanda di DEPAN boleh berurutan apa pun dan berulang (`~x>`, `x>~`, `~~`). Penanda yang
     * masih tersisa di tengah/akhir teks berarti model tidak mengikuti format: teks itu tidak bisa
     * dipercaya utuh, jadi `ragu` dan penandanya dibuang dari teks (diulang sampai tidak ada,
     * supaya `x~>` tidak menyisakan `x>`). Karakter lain tidak diubah.
     *
     * @return array{0: string|null, 1: bool, 2: bool} [teks, dicoret, ragu]
     */
    private static function uraiPenanda(string $sisa): array
    {
        $ragu = false;
        $dicoret = false;
        while (true) {
            $sisa = ltrim($sisa);
            if (str_starts_with($sisa, '~')) {
                $ragu = true;
                $sisa = substr($sisa, 1);
            } elseif (str_starts_with($sisa, 'x>')) {
                $dicoret = true;
                $sisa = substr($sisa, 2);
            } else {
                break;
            }
        }

        while (str_contains($sisa, '~') || str_contains($sisa, 'x>')) {
            $ragu = true;
            $sisa = str_replace(['~', 'x>'], '', $sisa);
        }

        return [self::teks($sisa), $dicoret, $ragu];
    }

    /** Hanya buang spasi di ujung; isi tidak diubah. String kosong / bukan string = null. */
    private static function teks(mixed $nilai): ?string
    {
        if (! is_string($nilai)) {
            return null;
        }
        $nilai = trim($nilai);

        return $nilai === '' ? null : $nilai;
    }

    /** @return list<mixed> */
    private static function daftar(mixed $nilai): array
    {
        return is_array($nilai) && array_is_list($nilai) ? $nilai : [];
    }

    /** @return array<string, mixed>|null */
    private function uraiJawaban(Response $resp): ?array
    {
        $teks = '';
        foreach ((array) $resp->json('candidates.0.content.parts', []) as $bagian) {
            // Bagian "thought" (bila ada) bukan jawaban.
            if (is_array($bagian) && ($bagian['thought'] ?? false) !== true) {
                $teks .= (string) ($bagian['text'] ?? '');
            }
        }

        try {
            $data = json_decode($teks, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($data) && ! array_is_list($data) && array_key_exists('tb', $data) ? $data : null;
    }

    private function durasi(int $mulai): int
    {
        return (int) round((hrtime(true) - $mulai) / 1_000_000);
    }

    private function instruksiSistem(): string
    {
        return <<<'TXT'
You transcribe photographed, HANDWRITTEN calibration worksheets for an accredited calibration laboratory.
The transcription becomes evidence on official certificates, so a wrong number is far worse than a missing one.

Rules (all mandatory):
1. Transcribe EXACTLY what is written. Never infer, compute, complete, round, or "correct" any value.
2. Keep every character as written: decimal comma vs decimal point, leading/trailing zeros, signs, units,
   spaces inside numbers. Never convert letters to digits or digits to letters.
3. Every cell and every identity value is written as a CODE string:
   ""        the cell has no writing at all
   "4,01"    clearly legible value, exactly as written
   "~4,01"   prefix "~" when ANY character is not certain
   "~"       something is written but it cannot be read. Do NOT guess a plausible number.
   "x>4,02"  a value was struck out and replaced; write only the replacement after "x>"
   "x>"      a value was struck out with no replacement
   "~x>4,02" struck out and the replacement is uncertain
4. Printed text (labels, column headers, titles) is transcribed as printed, without codes.
5. "tb": one entry per printed table. "k" = column headers left to right. "b" = rows; each row has exactly one
   cell code per column, in order, including blank cells (""). Do not drop or merge rows or columns.
6. "i": [label, value-code] pairs for EVERY printed field outside tables (equipment name, range, resolution,
   type/model, serial number, manufacturer, owner name, owner address, location, dates, temperature, humidity...),
   in reading order, including fields whose value is empty (""). A section heading such as "OWNER" is not a field.
   Keep the printed numbering/label exactly ("1. Name" twice is fine: first the equipment, then the owner). When a
   value has several parts (range "190" and "1100 nm"), keep them together in ONE value as written.
   Signatures, stamps and initials are not values: use "".
6b. "c": one [printed label, mark] pair for EVERY printed check box (standards used, thermohygro used, ...):
   "v" when a tick, cross or fill is drawn in the box, "" when the box is empty, "~" when it cannot be told.
   Never put check boxes in "i".
6c. Check boxes and choices: besides tick boxes, report every printed choice group written on the sheet
   (good/bad "baik/tidak baik", yes/no "ya/tidak", pass/fail, Inlab/Insitu, TH-1..n, used/not used): ONE pair per
   option, [group label + option as printed, mark], "v" for the option that is ticked, crossed, circled or filled,
   "" for options that are clearly not selected, "~" if you cannot tell. Never leave a printed option out.
6d. ENVIRONMENT block: the small boxed table "Environment Condition" (also "Env. Condition", "Kondisi
   Lingkungan", "Suhu/Kelembaban"; columns Temperature °C and Humidity %RH, rows First/awal and End/akhir, or one
   line "Suhu ... awal/akhir"). It is not a data table: never put it in "tb". Always report it in "i" as EXACTLY
   four pairs, in this order, with exactly these labels: ["Temperature First", v], ["Temperature End", v],
   ["Humidity First", v], ["Humidity End", v]. v = only the handwritten number as written ("24.8"): never the unit
   (°C, %RH) and never a printed word (Time, First, End). "" when the cell is blank, "~" when something is written
   but unreadable. Never label a pair only "First" or "End".
6e. Equipment identity and customer data are SMALL handwriting on closely spaced lines. The ink may sit a little
   above, below or past the end of its printed line. Read every line of both blocks to the end: use "~" (not "")
   whenever ink is present but unreadable, and "" only when that line is clearly blank.
7. "a" = instrument name as written on the sheet, "t" = sheet title or form code; "" when absent.
8. Rows: transcribe EVERY row that has any handwriting, even when the sheet has more rows than the printed
   template and even when the numbering goes beyond what you expect. Keep rows that are printed but empty as
   rows of "" cells.
9. Doubt is expected, not exceptional. Handwritten digits are routinely ambiguous (1/7, 4/9, 0/6, 5/6, 3/8,
   2/7), as are a decimal point versus a speck, and overwritten or cramped digits. Use "~" for EVERY cell where
   you would hesitate even slightly; a flagged cell is cheap, a confident wrong digit is not. A column of
   readings that all look alike is not evidence that a cell is certain.
10. Output only the compact JSON that matches the schema. No extra text.
11. "bk" = true ONLY when the photo clearly is NOT a calibration worksheet / form / table at all (a landscape, a person,
   a receipt, a blank wall, a screen, an unrelated document). A blurry, dark, cropped, rotated or partly visible worksheet
   is NOT "bk": transcribe what you can. When "bk" is true, leave "a" and "t" empty and "i", "c", "tb" empty arrays.
TXT;
    }

    private function instruksiPengguna(?string $petunjukAlat): string
    {
        $teks = 'Transcribe this worksheet photo following the rules.';
        $petunjukAlat = $petunjukAlat === null ? '' : trim($petunjukAlat);
        if ($petunjukAlat !== '') {
            // Petunjuk dari HP hanya konteks; "a" tetap harus dari kertasnya.
            $teks .= "\nContext from the phone (may be wrong; do not copy it into \"a\" unless the sheet says so): "
                .'the instrument is probably "'.str_replace('"', "'", mb_substr($petunjukAlat, 0, 120)).'".';
        }

        return $teks;
    }
}
