<?php

namespace App\Services\Visual;

use RuntimeException;

/**
 * Gemini tidak bisa dihubungi, menolak, atau jawabannya tidak sesuai skema.
 * `sebab` adalah kode pendek tanpa isi (mis. `koneksi`, `http_503`, `selesai_max_tokens`,
 * `jawaban_bukan_skema`) yang aman dicatat di log; tidak memuat pesan Google, isi
 * gambar, isi hasil baca, atau kunci API.
 */
class PembacaAwanGagal extends RuntimeException
{
    public function __construct(
        public readonly string $sebab,
        public readonly string $model,
        public readonly int $durasiMs,
    ) {
        parent::__construct('Pembaca awan gagal: '.$sebab);
    }
}
