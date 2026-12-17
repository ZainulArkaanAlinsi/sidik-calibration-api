<?php

namespace App\Services\Visual;

/**
 * Validasi BUKTI satu nilai hasil baca foto, di server (bukan hanya di prompt).
 *
 * Bukti = teks persis yang terlihat (`raw_text`), kotak letaknya di foto (`bbox`), status, dan
 * keyakinan. Aturan keras:
 *
 *  - nilai angka hanya lahir dari `raw_text` yang SELURUHNYA berupa angka (digit, tanda +/-, satu
 *    pemisah desimal koma atau titik). Tidak ada penggantian huruf ke digit, spasi, ribuan, atau satuan;
 *  - `terbaca` / `dicoret_diganti` tanpa `raw_text` atau tanpa `bbox` yang sah = `tak_terbaca`, tanpa nilai;
 *  - `kosong` tidak pernah punya nilai. `kosong` yang membawa teks adalah bukti yang saling bertentangan:
 *    jadi `tak_terbaca` (bukan diam-diam dianggap kosong, bukan diisi);
 *  - teks tidak pernah dibulatkan atau diubah; `nilai` hanya hasil urai teks itu.
 *
 * Kotak dari model: `[ymin, xmin, ymax, xmax]` bilangan bulat 0..1000 (konvensi kotak Gemini),
 * disimpan ternormalisasi 0..1 sebagai `{x0, y0, x1, y1}`.
 */
class BuktiNilai
{
    public const TERBACA = 'terbaca';

    public const KOSONG = 'kosong';

    public const DICORET = 'dicoret_diganti';

    public const TAK_TERBACA = 'tak_terbaca';

    public const STATUS = [self::TERBACA, self::KOSONG, self::DICORET, self::TAK_TERBACA];

    /** Keyakinan di bawah ini = ragu (dapat disetel lewat `services.gemini.pindai_ambang_yakin`). */
    public const AMBANG_YAKIN_BAWAAN = 0.6;

    private const POLA_ANGKA = '/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/';

    /**
     * @param  array<string, mixed>  $mentah  {raw, st, cf, bb}
     * @param  string  $tipe  tipe field skema: angka | teks | tanggal | teks_panjang | pilihan
     * @param  list<array{nilai: string, label: string}>|null  $opsi  daftar opsi tipe `pilihan`: jawaban HARUS sama persis
     *                                                                dengan salah satu label/nilai opsi, selain itu kosong + ragu (`bukan_opsi`); teks asli tetap disimpan.
     * @param  string|null  $satuan  satuan field: HANYA bila tepat satu token satuan yang sama menempel di belakang angka,
     *                               token itu diabaikan saat mengurai; angkanya sendiri tidak diubah.
     * @param  bool  $wajibBbox  false = nilai terbaca tanpa kotak sah TETAP dipakai (mode daftar field: kotak hanya
     *                           untuk baca ulang, bukan bukti keterbacaan). Teks aslinya tidak berubah.
     * @return array{raw_text: string|null, nilai: float|string|null, status: string, confidence: float|null, bbox: array{x0: float, y0: float, x1: float, y1: float}|null, ragu: bool, alasan: list<string>}
     */
    public static function periksa(array $mentah, string $tipe, bool $wajibBbox = true, ?array $opsi = null, ?string $satuan = null): array
    {
        $status = is_string($mentah['st'] ?? null) && in_array($mentah['st'], self::STATUS, true) ? $mentah['st'] : self::TAK_TERBACA;
        $raw = is_string($mentah['raw'] ?? null) ? trim($mentah['raw']) : '';
        $raw = $raw === '' ? null : $raw;
        $cf = is_int($mentah['cf'] ?? null) || is_float($mentah['cf'] ?? null) ? max(0.0, min(1.0, (float) $mentah['cf'])) : null;
        $bbox = self::bbox($mentah['bb'] ?? null);
        $alasan = [];

        if ($status === self::KOSONG) {
            if ($raw !== null) {
                return self::tidakTerbaca($raw, $cf, $bbox, ['kosong_tapi_ada_teks']);
            }

            return ['raw_text' => null, 'nilai' => null, 'status' => self::KOSONG, 'confidence' => $cf, 'bbox' => $bbox, 'ragu' => false, 'alasan' => []];
        }

        if ($status === self::TAK_TERBACA) {
            return self::tidakTerbaca($raw, $cf, $bbox, ['tak_terbaca']);
        }

        if ($raw === null) {
            return self::tidakTerbaca(null, $cf, $bbox, ['tanpa_raw_text']);
        }
        if ($bbox === null && $wajibBbox) {
            return self::tidakTerbaca($raw, $cf, null, ['tanpa_bbox']);
        }

        $nilai = $raw;
        if ($tipe === 'angka') {
            $nilai = self::uraiAngkaBerunit($raw, $satuan);
            if ($nilai === null) {
                return self::tidakTerbaca($raw, $cf, $bbox, ['bukan_angka']);
            }
        } elseif ($tipe === 'pilihan') {
            $cocok = null;
            foreach ((array) $opsi as $o) {
                if (is_array($o) && ($raw === (string) ($o['label'] ?? '') || $raw === (string) ($o['nilai'] ?? ''))) {
                    // Kode opsi (`nilai`) yang dikirim: dropdown HP memakai kode sebagai value; teks tercetak tetap di `raw_text`.
                    $cocok = (string) ($o['nilai'] ?? $o['label']);
                    break;
                }
            }
            if ($cocok === null) {
                return self::tidakTerbaca($raw, $cf, $bbox, ['bukan_opsi']);
            }
            $nilai = $cocok;
        }

        $ambang = (float) config('services.gemini.pindai_ambang_yakin', self::AMBANG_YAKIN_BAWAAN);
        if ($cf === null || $cf < $ambang) {
            $alasan[] = 'keyakinan_rendah';
        }
        if ($status === self::DICORET) {
            // Nilai pengganti dari coretan: dipakai, tetapi selalu ditandai supaya manusia melihatnya.
            $alasan[] = 'dicoret_diganti';
        }

        // Coretan / tulis ulang / koreksi terlihat di sel (kunci `cr` dari model): SELALU ragu, apa pun statusnya.
        if (($mentah['cr'] ?? false) === true && ! in_array('dicoret_diganti', $alasan, true)) {
            $alasan[] = 'coretan';
        }

        // Teks yang dicoret tetap disimpan sebagai bukti (tidak pernah jadi nilai); hanya bila model menyebutnya.
        $dicoret = is_string($mentah['sv'] ?? null) && trim($mentah['sv']) !== '' && $status === self::DICORET ? ['dicoret_teks' => mb_substr(trim($mentah['sv']), 0, 60)] : [];

        return ['raw_text' => $raw, 'nilai' => $nilai, 'status' => $status, 'confidence' => $cf, 'bbox' => $bbox, 'ragu' => $alasan !== [], 'alasan' => $alasan] + $dicoret;
    }

    /** Teks angka murni -> float, atau null. Teks asli tidak diubah oleh pemanggil. */
    public static function uraiAngka(string $raw): ?float
    {
        if (preg_match(self::POLA_ANGKA, $raw) !== 1) {
            return null;
        }

        return (float) str_replace(',', '.', $raw);
    }

    /**
     * Sama seperti [uraiAngka], tetapi boleh memotong SATU token satuan di belakang angka bila token itu satuan field
     * (atau penulisan lain satuan yang sama: °C/ºC/oC/C/℃, %/%RH/RH). Digit angka tidak pernah disentuh; satuan lain = null.
     */
    public static function uraiAngkaBerunit(string $raw, ?string $satuan): ?float
    {
        $murni = self::uraiAngka($raw);
        if ($murni !== null || $satuan === null || trim($satuan) === '') {
            return $murni;
        }
        if (preg_match('/^([+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+))[ \t]*(\S+)$/u', $raw, $m) !== 1) {
            return null;
        }
        $varian = [['°c', 'ºc', 'oc', 'c', '℃'], ['%', '%rh', 'rh']];
        $token = mb_strtolower($m[2]);
        $target = mb_strtolower(trim($satuan));
        $sama = $m[2] === trim($satuan);
        foreach ($varian as $grup) {
            if (in_array($target, $grup, true) && in_array($token, $grup, true)) {
                $sama = true;
            }
        }

        return $sama ? self::uraiAngka($m[1]) : null;
    }

    /** Jumlah digit di belakang pemisah desimal pada teks angka murni (0 bila tidak ada). */
    public static function desimal(string $raw): int
    {
        return preg_match('/[.,](\d+)$/', $raw, $m) === 1 ? strlen($m[1]) : 0;
    }

    /** Dua teks angka dianggap sama bila angka dan jumlah digit desimalnya sama (koma = titik). */
    public static function samaTeks(string $a, string $b): bool
    {
        $a = str_replace(',', '.', trim($a));
        $b = str_replace(',', '.', trim($b));

        return $a === $b;
    }

    /**
     * @return array{x0: float, y0: float, x1: float, y1: float}|null
     */
    public static function bbox(mixed $bb): ?array
    {
        if (! is_array($bb) || ! array_is_list($bb) || count($bb) !== 4) {
            return null;
        }
        foreach ($bb as $v) {
            if ((! is_int($v) && ! is_float($v)) || $v < 0 || $v > 1000) {
                return null;
            }
        }
        [$y0, $x0, $y1, $x1] = array_map('floatval', $bb);
        if ($y1 <= $y0 || $x1 <= $x0) {
            return null;
        }

        return ['x0' => $x0 / 1000, 'y0' => $y0 / 1000, 'x1' => $x1 / 1000, 'y1' => $y1 / 1000];
    }

    /**
     * @param  array{x0: float, y0: float, x1: float, y1: float}|null  $bbox
     * @param  list<string>  $alasan
     * @return array{raw_text: string|null, nilai: null, status: string, confidence: float|null, bbox: array{x0: float, y0: float, x1: float, y1: float}|null, ragu: bool, alasan: list<string>}
     */
    private static function tidakTerbaca(?string $raw, ?float $cf, ?array $bbox, array $alasan): array
    {
        return ['raw_text' => $raw, 'nilai' => null, 'status' => self::TAK_TERBACA, 'confidence' => $cf, 'bbox' => $bbox, 'ragu' => true, 'alasan' => $alasan];
    }
}
