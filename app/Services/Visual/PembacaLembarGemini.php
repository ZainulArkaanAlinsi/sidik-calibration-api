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

    /** Diset [reservasiUtama] bila jatah hanya cukup satu panggilan: [baca] memakai baca tunggal. */
    private bool $paksaTunggal = false;

    private function bacaGanda(): bool
    {
        if ($this->paksaTunggal) {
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
        // Kode profil + mode semantik mengubah isi jawaban (kunci `semantik`), jadi ikut kunci cache.
        $mode = $kodeProfil !== null && $this->semantikAktif()
            ? "\0".$kodeProfil."\0".($this->bacaUlangAktif() ? '1' : '0')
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
        $jumlahGanda = $this->bacaGanda() ? 2 : 1;
        $url = '/v1beta/models/'.rawurlencode($model).':generateContent';
        $badan = [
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
        // Deteksi dari foto: HP tidak tahu profilnya. Pass utama jalan DULU (serial), profil dikenali dari isinya,
        // baru langkah semantik. Jatah panggilan sama dengan kasus profil diketahui (utama + semantik = 2).
        $deteksi = null;
        $autoDeteksi = $deteksiDariFoto && $skema === null && $this->semantikAktif();
        $jumlahDiminta = $jumlahGanda;

        // Lapisan semantik: panggilan KETIGA (paralel) memetakan kolom foto ke kunci skema profil.
        $semantik = $skema !== null && $this->semantikAktif();
        $badanSemantik = $semantik ? $this->badanSemantik($isiGambar, $mimeType, $petunjukAlat, $skema) : null;
        // Panggilan semantik adalah bacaan penuh KEDUA yang independen: ia menggantikan run kedua baca ganda.
        $jumlah = $semantik ? 1 : $jumlahGanda;
        $mulai = hrtime(true);

        // Paralel lewat pool (juga untuk satu panggilan, supaya jalurnya satu): total tetap
        // ~30 + 1 + 30 s seperti satu panggilan, di bawah batas klien mobile 75 s.
        // Hanya NAIKKAN batas bila ada batasnya (FPM/web). CLI (queue, PHPUnit) tanpa batas (0): memanggil
        // set_time_limit(180) di sana memasang batas 180 s untuk SELURUH proses, dan satu shard tes yang
        // sempat memanggil pembaca mati "Maximum execution time of 180 seconds exceeded".
        $batasPhp = (int) ini_get('max_execution_time');
        if ($batasPhp !== 0 && $batasPhp < 180) {
            @set_time_limit(180);
        }
        if ($autoDeteksi) {
            $respons = $this->kirimPool(['run1' => $badan], $apiKey, $url);
            $utama = $this->olahSatu($respons['run1'] ?? null);
            if ($utama['data'] === null) {
                throw new PembacaAwanGagal($utama['sebab'], $model, $this->durasi($mulai));
            }
            $deteksi = app(DeteksiProfilDariBacaan::class)->deteksi($utama['data']['nama_alat'] ?? null, $utama['data']['judul'] ?? null);
            $profil = $deteksi['kode'] !== null ? app(CalibrationProfileRegistry::class)->untukKode($deteksi['kode']) : null;
            if ($profil === null) {
                $deteksi = ['kode' => null, 'sumber' => null];
            }
            if ($profil !== null) {
                // Panggilan kedua (semantik), serial, foto yang sama.
                $skema = app(SkemaLembarPindai::class)->dariProfil($profil);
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

        if ($sukses === []) {
            throw new PembacaAwanGagal($sebab[0] ?? 'tidak_diketahui', $model, $durasi);
        }

        $hasilSem = ['data' => null, 'input_tokens' => null, 'output_tokens' => null, 'sebab' => null];
        if ($semantik) {
            $hasilSem = $this->olahSemantik($respons['sem'] ?? null, $skema, $profil);
            $tokenMasuk = $hasilSem['input_tokens'] === null ? $tokenMasuk : (int) $tokenMasuk + $hasilSem['input_tokens'];
            $tokenKeluar = $hasilSem['output_tokens'] === null ? $tokenKeluar : (int) $tokenKeluar + $hasilSem['output_tokens'];
        }

        $data = match (true) {
            count($sukses) === 2 => self::gabung($sukses[0], $sukses[1]),
            // Semantik berhasil = bacaan kedua ada: dibandingkan di bawah, bukan ditandai ragu semua.
            $semantik && $hasilSem['data'] !== null => $sukses[0],
            // Baca ganda hidup tetapi bacaan kedua (semantik) gagal: tak ada pembanding, semua ragu
            // (tanpa panggilan tambahan: biaya tidak naik).
            $jumlahGanda === 2 => self::tandaiRaguSemua($sukses[0]),
            default => $sukses[0],
        };

        if ($semantik) {
            if ($hasilSem['data'] !== null) {
                // Dua bacaan penuh: nilai yang tidak disepakati keduanya ditandai (dan dibaca ulang di bawah).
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
        }
        if ($deteksi !== null) {
            // Kunci TAMBAHAN: profil yang dikenali server dari isi foto (null = transkripsi mentah saja).
            $data['kode_profil_terdeteksi'] = $deteksi['kode'];
            $data['sumber_deteksi'] = $deteksi['sumber'];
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
        ];
    }

    /**
     * Kirim sekumpulan badan permintaan Gemini paralel lewat pool. Kunci antrean = nama respons
     * (`run1`, `run2`, `sem`); `sem` memakai batas waktu semantik dan TANPA coba ulang.
     *
     * @param  array<string, array<string, mixed>>  $antrean
     * @return array<string, mixed>
     */
    private function kirimPool(array $antrean, string $apiKey, string $url): array
    {
        return Http::pool(function (Pool $pool) use ($antrean, $apiKey, $url): array {
            $permintaan = [];
            foreach ($antrean as $nama => $isiBadan) {
                $permintaan[] = $pool->as($nama)
                    ->baseUrl((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'))
                    ->withHeaders(['x-goog-api-key' => $apiKey])
                    ->acceptJson()
                    ->asJson()
                    ->timeout($nama === 'sem' ? $this->batasWaktuSemantik() : $this->batasWaktu())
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

        return ['data' => self::tandaiBentukAneh(self::rapikan($data)), 'sebab' => '', ...self::token($json)];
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
            return ['data' => PembacaSemantik::olah($jawaban, $skema, $profil), 'sebab' => null] + $token;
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
        $tingkat = trim((string) config('services.gemini.pindai_thinking', 'minimal'));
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
     *  - sel berisi huruf dan angka bercampur ("5O.1", "l0", "4S") di kolom yang mayoritas angka;
     *  - jumlah desimal berbeda dari kebanyakan sel kolom itu ("50.1" di antara "50.12"): satu digit
     *    hilang atau titik terbaca sebagai koma/digit.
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
                $hitung = array_count_values($desimal);
                arsort($hitung);
                $modus = (int) array_key_first($hitung);
                $mayoritas = $hitung[$modus] >= 0.7 * count($desimal);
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
                    $beda = $murni && $mayoritas && strlen($m[1] ?? '') !== $modus;
                    if ($campur || $beda) {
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
