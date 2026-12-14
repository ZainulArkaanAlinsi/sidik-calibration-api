<?php

namespace App\Services\LembarHitung;

use RuntimeException;

/** Lembar Hitung tidak bisa dipakai untuk sesi ini; pesannya alasan yang dibaca manusia. */
final class GagalLembar extends RuntimeException
{
    public function __construct(public readonly string $kode, string $pesan)
    {
        parent::__construct($pesan);
    }
}
