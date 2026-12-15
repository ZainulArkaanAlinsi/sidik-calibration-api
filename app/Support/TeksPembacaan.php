<?php

namespace App\Support;

/**
 * Teks pembacaan persis seperti yang dikonfirmasi/diketik teknisi ("25,50", bukan 25.5).
 *
 * Aplikasi mengirim `measurements[].pembacaan_teks` (dan `measurements[].sensor_grid[].pembacaan_teks`) sejajar
 * dengan `pembacaan`: string atau null per pengulangan. Aturan (keputusan 15 Des 2026):
 *  - opsional dan additive; bentuk yang tak dikenal diabaikan, request tidak pernah ditolak karenanya;
 *  - hanya dipakai bila teksnya ANGKA MURNI (digit, tanda, satu koma/titik) yang bernilai sama dengan pembacaan
 *    pada indeks itu; selain itu teks itu diabaikan (nilai angka tetap yang berlaku);
 *  - disimpan di `raw_measurements.pembacaan_teks`, TERPISAH dari `ocr_raw_text` (tebakan mesin; tidak ditimpa);
 *  - hanya untuk ditampilkan ulang: perhitungan tetap memakai angka `pembacaan`, tanpa pembulatan.
 *
 * Dicocokkan ke baris mentah lewat (pembacaan_ke, nilai, titik_ukur[, sensor_ke]) setelah baris disusun, jadi jalur
 * susun tiap alat tidak perlu tahu. Yang belum terkirim oleh app (deret per peran `*_ocr`) tetap tanpa teks.
 */
final class TeksPembacaan
{
    private const POLA = '/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/';

    /**
     * @param  list<array<string, mixed>>  $mentah  baris hasil susun (sebelum disimpan)
     * @param  array<int|string, mixed>  $measurements  `measurements` dari request
     * @return list<array<string, mixed>>
     */
    public static function tempel(array $mentah, array $measurements): array
    {
        foreach (array_values($measurements) as $titik) {
            if (! is_array($titik)) {
                continue;
            }
            $titikUkur = is_numeric($titik['titik_ukur'] ?? null) ? (float) $titik['titik_ukur'] : null;
            self::deret($mentah, $titik['pembacaan'] ?? null, $titik['pembacaan_teks'] ?? null, $titikUkur, null);
            foreach (is_array($titik['sensor_grid'] ?? null) ? array_values($titik['sensor_grid']) : [] as $sensor) {
                if (is_array($sensor) && is_numeric($sensor['no'] ?? null)) {
                    self::deret($mentah, $sensor['pembacaan'] ?? null, $sensor['pembacaan_teks'] ?? null, $titikUkur, (int) $sensor['no']);
                }
            }
        }

        return $mentah;
    }

    /** Teks angka murni yang bernilai sama dengan `$nilai`, atau null. Teks tidak pernah diubah selain trim. */
    public static function sah(mixed $teks, mixed $nilai): ?string
    {
        if (! is_string($teks) || ! is_numeric($nilai)) {
            return null;
        }
        $teks = trim($teks);
        if (strlen($teks) > 64 || preg_match(self::POLA, $teks) !== 1) {
            return null;
        }

        return abs((float) str_replace(',', '.', $teks) - (float) $nilai) < 1e-7 ? $teks : null;
    }

    /**
     * @param  list<array<string, mixed>>  $mentah
     */
    private static function deret(array &$mentah, mixed $nilai, mixed $teks, ?float $titikUkur, ?int $sensorKe): void
    {
        if (! is_array($nilai) || ! is_array($teks)) {
            return;
        }
        $nilai = array_values($nilai);
        $teks = array_values($teks);
        foreach ($nilai as $i => $n) {
            $sah = self::sah($teks[$i] ?? null, $n);
            if ($sah === null) {
                continue;
            }
            foreach ($mentah as $k => $baris) {
                if (($baris['pembacaan_teks'] ?? null) !== null
                    || (int) ($baris['pembacaan_ke'] ?? 0) !== $i + 1
                    || ($baris['sensor_ke'] ?? null) !== $sensorKe
                    || ! is_numeric($baris['pembacaan'] ?? null)
                    || abs((float) $baris['pembacaan'] - (float) $n) >= 1e-7
                    || ($titikUkur !== null && is_numeric($baris['titik_ukur'] ?? null) && abs((float) $baris['titik_ukur'] - $titikUkur) >= 1e-9)) {
                    continue;
                }
                $mentah[$k]['pembacaan_teks'] = $sah;

                break;
            }
        }
    }
}
