<?php

namespace App\Services\LembarHitung;

use App\Services\Acuan\SumberAcuan;
use App\Services\Studio\Hitung\HitungWorkbook;
use App\Services\Studio\Hitung\ModelHitung;

/**
 * Apakah data standar yang dipakai workbook master SAMA dengan versi data acuan
 * yang dipakai profil PHP untuk sesi yang sama?
 *
 * Hanya bermakna saat `DATA_ACUAN_SUMBER=db` dan sebuah versi sedang dalam
 * lingkup `SumberAcuan` (jalur simpan, hitung ulang, validator, bayangan, dan
 * gerbang aktivasi semuanya membukanya). Di luar itu tidak ada yang dibandingkan.
 *
 * Lembar memakai tabel balok dari workbook, bukan dari versi data acuan, jadi
 * keduanya bisa menyimpang diam-diam begitu data acuan disunting di Studio.
 * Kelas ini membuat penyimpangan itu terbaca:
 *
 *  - tabel balok ukur dibaca LANGSUNG dari `Standar_GB!Q:R` workbook (nilai
 *    konstan, atau nilai cache Excel bila selnya rumus) dan diadu ke versi DB;
 *  - tanggal sertifikat standar dibaca dari `DATABASE!W13`;
 *  - bagian yang di workbook hanya hidup sebagai angka di dalam rumus (tangga
 *    u balok, konstanta budget, pita CMC) tidak bisa dibaca sebagai tabel, jadi
 *    diadu ke berkas JSON yang menjadi sumber paritas workbook itu.
 *
 * Selisih apa pun = lembar TIDAK dipakai untuk sesi itu (dipakai profil PHP,
 * yang mengikuti versi DB), dan alasannya masuk jejak sesi.
 */
final class SelarasAcuanLembar
{
    private const KODE_PROFIL = 'micrometer';

    private const TOLERANSI = 1e-9;

    public function __construct(private readonly SumberAcuan $sumber) {}

    /**
     * @param  array<string, array<int, mixed>>  $sel  `Judul!A1` => [tipe, nilai, nilaiCache, ...]
     * @return list<string> selisih terbaca; kosong = selaras (atau tidak ada yang dibandingkan)
     */
    public function periksa(array $sel): array
    {
        if (config('acuan.sumber') !== 'db') {
            return [];
        }

        // Tanpa versi dalam lingkup tidak ada yang bisa diadu; JANGAN dianggap selaras (profil PHP yang menghitung).
        if ($this->sumber->versiDalamLingkup(self::KODE_PROFIL) === null) {
            return ['tidak ada versi data acuan Micrometer yang berlaku untuk sesi ini, jadi tabel standar workbook tidak bisa diadu'];
        }

        $berkas = database_path('data/tabel-standar-micrometer.json');
        $db = $this->sumber->isi(self::KODE_PROFIL, $berkas);
        $dasar = json_decode((string) file_get_contents($berkas), true, 512, JSON_THROW_ON_ERROR);
        $selisih = [...$this->balok($sel, (array) ($db['balok_ukur'] ?? [])), ...$this->tanggalStandar($sel, $db)];

        foreach (['ketidakpastian_balok_um', 'konstanta'] as $bagian) {
            if (! self::sama($db[$bagian] ?? null, $dasar[$bagian] ?? null)) {
                $selisih[] = "{$bagian} versi data acuan berbeda dari yang dibakukan di workbook master";
            }
        }

        foreach (['kapasitas_maks_mm', 'u95_um', 'balok_pra_evaluasi_mm'] as $kolom) {
            $a = array_column((array) ($db['cmc'] ?? []), $kolom);
            $b = array_column((array) ($dasar['cmc'] ?? []), $kolom);

            if (! self::sama($a, $b)) {
                $selisih[] = "cmc.{$kolom} versi data acuan berbeda dari yang dibakukan di workbook master";
            }
        }

        return $selisih;
    }

    /**
     * @param  array<string, array<int, mixed>>  $sel
     * @param  array<array-key, mixed>  $db
     * @return list<string>
     */
    private function balok(array $sel, array $db): array
    {
        $nominal = [];
        $nilai = [];

        foreach ($sel as $kunci => $s) {
            [$judul, $alamat] = ModelHitung::urai((string) $kunci);

            if ($judul !== 'Standar_GB' || preg_match('/^([QR])(\d+)$/', $alamat, $m) !== 1) {
                continue;
            }

            $v = self::angka($s);

            if ($v === null) {
                continue;
            }

            if ($m[1] === 'Q') {
                $nominal[(int) $m[2]] = $v;
            } else {
                $nilai[(int) $m[2]] = $v;
            }
        }

        $workbook = [];

        foreach ($nominal as $baris => $n) {
            // Baris tanpa nominal terbaca 0 di master (artefak, bukan keping).
            if ($n > 0.0 && isset($nilai[$baris])) {
                $workbook[] = [$n, $nilai[$baris]];
            }
        }

        if ($workbook === []) {
            return ['tabel balok ukur tidak terbaca dari Standar_GB!Q:R workbook, jadi tidak bisa diadu ke versi data acuan'];
        }

        $selisih = [];
        $dipakai = [];

        foreach ($workbook as [$n, $v]) {
            $cocok = null;

            foreach ($db as $kunci => $x) {
                if (abs((float) $kunci - $n) < self::TOLERANSI) {
                    $cocok = (string) $kunci;

                    break;
                }
            }

            if ($cocok === null) {
                $selisih[] = "balok {$n} mm ada di workbook, tidak ada di versi data acuan";
            } else {
                $dipakai[$cocok] = true;

                if (abs((float) $db[$cocok] - $v) >= self::TOLERANSI) {
                    $selisih[] = "balok {$n} mm: workbook {$v}, versi data acuan {$db[$cocok]}";
                }
            }
        }

        foreach (array_diff_key($db, $dipakai) as $kunci => $x) {
            $selisih[] = "balok {$kunci} mm ada di versi data acuan, tidak ada di workbook";
        }

        return $selisih;
    }

    /**
     * @param  array<string, array<int, mixed>>  $sel
     * @param  array<array-key, mixed>  $db
     * @return list<string>
     */
    private function tanggalStandar(array $sel, array $db): array
    {
        $serial = self::angka($sel[ModelHitung::kunci('DATABASE', 'W13')] ?? []);
        $tanggal = $db['standar']['tanggal_kalibrasi'] ?? null;

        if ($serial === null || $tanggal === null) {
            return [];
        }

        return abs($serial - HitungWorkbook::serialWaktu((string) $tanggal)) < 1e-6
            ? []
            : ["tanggal sertifikat standar: workbook (DATABASE!W13) {$serial}, versi data acuan {$tanggal}"];
    }

    /** @param  array<int, mixed>  $s */
    private static function angka(array $s): ?float
    {
        $v = ($s[0] ?? null) === 'f' ? ($s[2] ?? null) : ($s[1] ?? null);

        return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? (float) $v : null;
    }

    private static function sama(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (! self::kunciSama($a, $b)) {
                return false;
            }

            foreach ($a as $k => $v) {
                if (! array_key_exists($k, $b) || ! self::sama($v, $b[$k])) {
                    return false;
                }
            }

            return true;
        }

        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 1e-12 * max(1.0, abs((float) $a));
        }

        return $a === $b;
    }

    /** @param  array<array-key, mixed>  $a @param  array<array-key, mixed>  $b */
    private static function kunciSama(array $a, array $b): bool
    {
        $x = array_map('strval', array_keys($a));
        $y = array_map('strval', array_keys($b));
        sort($x);
        sort($y);

        return $x === $y;
    }
}
