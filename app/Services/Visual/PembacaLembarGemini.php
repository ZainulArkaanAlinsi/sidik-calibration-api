<?php

namespace App\Services\Visual;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\ConnectionException;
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
 * Kuota harian seluruh server: `services.gemini.kuota_harian` ([ambilJatahHarian]).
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

    public function aktif(): bool
    {
        return trim((string) config('services.gemini.api_key')) !== '';
    }

    public function model(): string
    {
        // Dari env `GEMINI_MODEL`; default-nya hanya hidup di `config/services.php`.
        return (string) config('services.gemini.model');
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
        $kuota = max(0, (int) config('services.gemini.kuota_harian', 0));
        if ($kuota === 0) {
            return false;
        }

        $kunci = 'pindai-lembar-gemini:kuota:'.now()->format('Y-m-d');
        Cache::add($kunci, 0, now()->addDays(2));

        $terpakai = Cache::increment($kunci);
        if (! is_int($terpakai) || $terpakai < 1) {
            return false;
        }

        return $terpakai <= $kuota;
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
        return 2 * $this->batasWaktu() + 1 + 2 * 10 + 5;
    }

    /**
     * Kunci cache hasil: sha256 isi foto + model + petunjuk (petunjuk mengubah prompt). Kunci ini
     * hanya dipakai sebagai nama baris cache, tidak pernah ditulis ke log.
     */
    public function kunciHasil(string $isiGambar, ?string $petunjukAlat): string
    {
        return 'pindai-lembar-gemini:hasil:'.hash('sha256', $this->model()."\0".trim((string) $petunjukAlat)."\0".$isiGambar);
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

    private function batasWaktu(): int
    {
        return min(self::BATAS_WAKTU_MAKS, max(5, (int) config('services.gemini.pindai_timeout', 30)));
    }

    /**
     * @return array{
     *     data: array<string, mixed>,
     *     model: string,
     *     durasi_ms: int,
     *     input_tokens: int|null,
     *     output_tokens: int|null,
     * }
     *
     * @throws PembacaAwanGagal bila Gemini tidak bisa dihubungi, menolak, atau jawabannya bukan JSON sesuai skema
     * @throws RuntimeException bila kunci API kosong (pemanggil wajib cek [aktif] dulu)
     */
    public function baca(string $isiGambar, string $mimeType, ?string $petunjukAlat = null): array
    {
        $apiKey = trim((string) config('services.gemini.api_key'));
        if ($apiKey === '') {
            throw new RuntimeException('GEMINI_API_KEY belum diisi di server.');
        }

        $model = $this->model();
        $mulai = hrtime(true);

        try {
            $resp = Http::baseUrl((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'))
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->asJson()
                // Paling lama 30 + 1 + 30 s (~65 s dengan koneksi), di bawah batas klien mobile 75 s.
                ->timeout($this->batasWaktu())
                ->connectTimeout(10)
                // Satu kali coba ulang, HANYA untuk 429/5xx (beban/kuota sesaat di sisi Google). Waktu habis
                // (`ConnectionException`) TIDAK diulang: teknisi sudah menunggu selama `timeout`, dan HP punya
                // jalur cadangan.
                ->retry(2, 1000, fn (Throwable $e): bool => $e instanceof RequestException
                    && in_array($e->response->status(), self::STATUS_COBA_ULANG, true), throw: false)
                ->post('/v1beta/models/'.rawurlencode($model).':generateContent', [
                    'system_instruction' => ['parts' => [['text' => $this->instruksiSistem()]]],
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [
                            ['inline_data' => ['mime_type' => $mimeType, 'data' => base64_encode($isiGambar)]],
                            ['text' => $this->instruksiPengguna($petunjukAlat)],
                        ],
                    ]],
                    'generationConfig' => $this->konfigurasiGenerasi(),
                ]);
        } catch (ConnectionException) {
            throw new PembacaAwanGagal('koneksi', $model, $this->durasi($mulai));
        }

        $durasi = $this->durasi($mulai);

        if ($resp->failed()) {
            throw new PembacaAwanGagal('http_'.$resp->status(), $model, $durasi);
        }

        $json = (array) $resp->json();
        $alasan = (string) ($json['candidates'][0]['finishReason'] ?? '');
        // `MAX_TOKENS` = JSON terpotong; lebih baik gagal daripada mengisi sel dari JSON separuh.
        if ($alasan !== '' && $alasan !== 'STOP') {
            throw new PembacaAwanGagal('selesai_'.strtolower($alasan), $model, $durasi);
        }

        $data = $this->uraiJawaban($resp);
        if ($data === null) {
            throw new PembacaAwanGagal('jawaban_bukan_skema', $model, $durasi);
        }

        return [
            'data' => self::rapikan($data),
            'model' => $model,
            'durasi_ms' => $durasi,
            ...self::token($json),
        ];
    }

    /** @return array<string, mixed> */
    private function konfigurasiGenerasi(): array
    {
        $konfig = [
            'responseMimeType' => 'application/json',
            'responseJsonSchema' => self::skema(),
            // Batas sendiri, bukan `GEMINI_MAX_TOKENS` jalur lain. Termasuk token berpikir.
            'maxOutputTokens' => max(256, (int) config('services.gemini.pindai_maks_token', 8192)),
        ];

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
            'required' => ['a', 't', 'i', 'tb'],
        ];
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

        return [
            'nama_alat' => self::teks($data['a'] ?? null),
            'judul' => self::teks($data['t'] ?? null),
            'identitas' => $identitas,
            'tabel' => $tabel,
        ];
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
6. "i": [label, value-code] pairs for fields outside tables (customer, serial number, date, technician...),
   in reading order. Signatures, stamps and initials are not values: use "".
7. "a" = instrument name as written on the sheet, "t" = sheet title or form code; "" when absent.
8. Output only the compact JSON that matches the schema. No extra text.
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
