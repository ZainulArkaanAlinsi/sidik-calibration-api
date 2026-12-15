<?php

namespace App\Services\Studio\Workbook;

/**
 * Turunan KASAR bentuk lembar kerja dari sel kanonik sheet INPUT sebuah
 * workbook master yang jenisnya belum punya profil kode (owner 14 Des 2026:
 * alat baru cukup dengan menjatuhkan master Excel-nya ke Studio).
 *
 * Ini HEURISTIK, bukan pembacaan struktur yang diketahui — tiap master
 * menaruh tabelnya di tempat berbeda. Karena itu hasilnya selalu ditandai
 * `perlu_dicek` oleh pemanggil, dan tidak pernah dipakai menghitung apa pun:
 * ia hanya menentukan titik ukur dan jumlah kolom pengulangan di lembar.
 *
 * Aturan:
 *  - Hanya sel angka KONSTAN (`t = n`, tanpa rumus) yang dihitung — sel
 *    berumus itu hasil, bukan masukan.
 *  - Tabel = deret baris BERURUTAN (min. 3) yang tiap barisnya punya >= 2
 *    sel angka konstan; yang terpanjang menang (blok identitas jarang selebar
 *    itu). Kolom ikut bila terisi di >= separuh baris deret itu.
 *  - Kolom angka terkiri = titik ukur, kecuali isinya nomor urut 1..N
 *    (lalu kolom berikutnya). Kolom angka sisanya = pengulangan 1..m.
 *  - Judul kolom dari teks di <= 3 baris di atas deret. Satuan hanya bila
 *    judul kolom titik memuat "(satuan)".
 *
 * Tidak menemukan tabel = `null` (template tanpa sel, bukan galat).
 */
final class TemplatDariInput
{
    public const MIN_BARIS = 3;

    public const MAKS_BARIS = 60;

    public const MAKS_PENGULANGAN = 10;

    private function __construct() {}

    /** Nama sheet INPUT: "INPUT DATA", "INPUT_DATA", "Input" … */
    public static function cocokNamaLembar(string $nama): bool
    {
        $norma = strtoupper(trim((string) preg_replace('/[\s_\-]+/', ' ', $nama)));

        return $norma === 'INPUT' || str_starts_with($norma, 'INPUT ');
    }

    /**
     * @param  list<array<string, mixed>>  $sel  sel kanonik satu lembar (`KanonikWorkbook`)
     * @return array{
     *     baris_awal: int, baris_akhir: int, kolom_titik: string, kolom_pembacaan: list<string>,
     *     titik: list<float>, baris_titik: list<int>, label_kolom: array<string, string>, satuan: ?string, dipotong: bool
     * }|null
     */
    public static function turunkan(array $sel): ?array
    {
        $angka = [];
        $teks = [];

        foreach ($sel as $c) {
            $b = (int) ($c['b'] ?? 0);
            $k = (int) ($c['k'] ?? 0);

            if ($b < 1 || $k < 1) {
                continue;
            }

            $tipe = $c['t'] ?? null;

            if ($tipe === 'n' && ($c['r'] ?? null) === null && is_numeric($c['n'] ?? null)) {
                $angka[$b][$k] = (float) $c['n'];
            } elseif ($tipe === 's' && ($c['r'] ?? null) === null && trim((string) ($c['s'] ?? '')) !== '') {
                $teks[$b][$k] = trim((string) $c['s']);
            }
        }

        $deret = self::deretTerpanjang($angka);

        if ($deret === null) {
            return null;
        }

        [$awal, $akhir] = $deret;
        $baris = range($awal, $akhir);
        $hitung = [];

        foreach ($baris as $b) {
            foreach (array_keys($angka[$b] ?? []) as $k) {
                $hitung[$k] = ($hitung[$k] ?? 0) + 1;
            }
        }

        $ambang = (int) ceil(count($baris) / 2);
        $kolom = array_keys(array_filter($hitung, static fn (int $n): bool => $n >= $ambang));
        sort($kolom);

        // Nomor urut 1..N di kolom terkiri bukan titik ukur.
        if (count($kolom) >= 2 && self::nomorUrut($angka, $baris, $kolom[0])) {
            array_shift($kolom);
        }

        if (count($kolom) < 2) {
            return null;
        }

        $kolomTitik = $kolom[0];
        $pembacaan = array_slice(array_slice($kolom, 1), 0, self::MAKS_PENGULANGAN);
        $dipotong = count($kolom) - 1 > self::MAKS_PENGULANGAN;

        $titik = [];
        $barisTitik = [];

        foreach ($baris as $b) {
            if (isset($angka[$b][$kolomTitik])) {
                $titik[] = $angka[$b][$kolomTitik];
                $barisTitik[] = $b;
            }
        }

        if (count($titik) > self::MAKS_BARIS) {
            $titik = array_slice($titik, 0, self::MAKS_BARIS);
            $barisTitik = array_slice($barisTitik, 0, self::MAKS_BARIS);
            $dipotong = true;
        }

        if ($titik === []) {
            return null;
        }

        $label = self::judulKolom($teks, $awal, [$kolomTitik, ...$pembacaan]);
        $satuan = null;

        if (isset($label[$kolomTitik]) && preg_match('/\(([^()]{1,12})\)\s*$/u', $label[$kolomTitik], $m) === 1) {
            $satuan = trim($m[1]);
        }

        $huruf = static fn (int $k): string => self::huruf($k);

        return [
            'baris_awal' => $awal,
            'baris_akhir' => $akhir,
            'kolom_titik' => $huruf($kolomTitik),
            'kolom_pembacaan' => array_map($huruf, $pembacaan),
            'titik' => $titik,
            // Nomor baris sheet tiap titik (sejajar `titik`): jalur hitung resmi
            // menulis masukan sesi ke baris ini.
            'baris_titik' => $barisTitik,
            'label_kolom' => array_combine(
                array_map($huruf, array_keys($label)),
                array_values($label),
            ),
            'satuan' => $satuan,
            'dipotong' => $dipotong,
        ];
    }

    /**
     * @param  array<int, array<int, float>>  $angka
     * @return array{0: int, 1: int}|null
     */
    private static function deretTerpanjang(array $angka): ?array
    {
        $baris = array_keys($angka);
        sort($baris);

        $terbaik = null;
        $awal = null;
        $sebelum = null;

        foreach ([...$baris, PHP_INT_MAX] as $b) {
            $cukup = $b !== PHP_INT_MAX && count($angka[$b]) >= 2;

            if ($cukup && $sebelum !== null && $b === $sebelum + 1) {
                $sebelum = $b;

                continue;
            }

            if ($awal !== null && $sebelum !== null) {
                $panjang = $sebelum - $awal + 1;

                if ($panjang >= self::MIN_BARIS && ($terbaik === null || $panjang > $terbaik[1] - $terbaik[0] + 1)) {
                    $terbaik = [$awal, $sebelum];
                }
            }

            $awal = $cukup ? $b : null;
            $sebelum = $cukup ? $b : null;
        }

        return $terbaik;
    }

    /**
     * @param  array<int, array<int, float>>  $angka
     * @param  list<int>  $baris
     */
    private static function nomorUrut(array $angka, array $baris, int $kolom): bool
    {
        $nilai = [];

        foreach ($baris as $b) {
            if (isset($angka[$b][$kolom])) {
                $nilai[] = $angka[$b][$kolom];
            }
        }

        if (count($nilai) < 2) {
            return false;
        }

        foreach ($nilai as $i => $v) {
            if (abs($v - ($i + 1)) > 1e-9) {
                return false;
            }
        }

        return true;
    }

    /**
     * Judul kolom: baris teks (<= 3 di atas deret) yang paling banyak mengisi kolom-kolom itu.
     *
     * @param  array<int, array<int, string>>  $teks
     * @param  list<int>  $kolom
     * @return array<int, string> kolom => judul
     */
    private static function judulKolom(array $teks, int $awal, array $kolom): array
    {
        $terbaik = [];

        for ($b = $awal - 1; $b >= max(1, $awal - 3); $b--) {
            $isi = [];

            foreach ($kolom as $k) {
                if (isset($teks[$b][$k])) {
                    $isi[$k] = mb_substr($teks[$b][$k], 0, 60);
                }
            }

            if (count($isi) > count($terbaik)) {
                $terbaik = $isi;
            }
        }

        return $terbaik;
    }

    private static function huruf(int $k): string
    {
        $s = '';

        while ($k > 0) {
            $k--;
            $s = chr(65 + $k % 26).$s;
            $k = intdiv($k, 26);
        }

        return $s;
    }
}
