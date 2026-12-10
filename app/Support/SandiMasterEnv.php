<?php

namespace App\Support;

/**
 * Sandi workbook master dari env `SIDIK_MASTER_SANDI` (jalur non-interaktif
 * perintah `studio:*`). Dibaca di proses saja: tidak dicetak, tidak dilog,
 * tidak ditulis ke berkas, tidak dilewatkan sebagai argumen CLI. Kosong/tidak
 * ada → null, lalu perintah jatuh ke prompt tersembunyi.
 */
final class SandiMasterEnv
{
    public const NAMA = 'SIDIK_MASTER_SANDI';

    private function __construct() {}

    public static function baca(): ?string
    {
        $nilai = getenv(self::NAMA);

        return is_string($nilai) && $nilai !== '' ? $nilai : null;
    }
}
