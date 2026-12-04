<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Drift kalibrator dari rekaman sertifikat antartahun — aturan lembar `Drift Rec TC Type K/N` master Recorder
 * 12 Nov 2026.
 *
 * Per pasangan baris titik nominal yang sama (sertifikat lama dan baru, semua kanal):
 * `W = ABS(MIN(lama, baru) - MAX(lama, baru))` (mis. `'Drift Rec TC Type K'!W41..W49`), lalu
 * `drift = MAX(W) / 2` (`W50`, dirujuk `Standar_Kalibrator!AU9` = `Tabel_Drift_Recorder`). Pasangan barisnya
 * diambil persis dari rumus master (`rekaman-drift-recorder-enclosure-2026.json`), bukan disusun ulang di sini.
 */
final class DriftRekamanKalibrator
{
    /**
     * Selisih satu pasangan baris: rentang seluruh nilai koreksi kedua sertifikat.
     *
     * @param  list<float|int>  $lama
     * @param  list<float|int>  $baru
     */
    public static function selisih(array $lama, array $baru): float
    {
        $semua = array_map('floatval', [...$lama, ...$baru]);

        if ($lama === [] || $baru === []) {
            throw new InvalidArgumentException('Pasangan rekaman drift wajib punya nilai sertifikat lama dan baru.');
        }

        return abs(min($semua) - max($semua));
    }

    /**
     * @param  list<array{lama: list<float|int>, baru: list<float|int>}>  $pasangan
     */
    public static function drift(array $pasangan): float
    {
        if ($pasangan === []) {
            throw new InvalidArgumentException('Rekaman drift tanpa pasangan baris.');
        }

        return max(array_map(static fn (array $p): float => self::selisih($p['lama'], $p['baru']), $pasangan)) / 2;
    }
}
