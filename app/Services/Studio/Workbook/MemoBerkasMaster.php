<?php

namespace App\Services\Studio\Workbook;

/**
 * Memo murah untuk penerbitan sertifikat workbook: sha256/updated_at berkas
 * master per id dan workbook terpilih per sesi, supaya tidak satu query per
 * titik. Didaftarkan `scoped` (AppServiceProvider): container melepasnya tiap
 * request dan tiap job queue, jadi master yang diganti lewat Studio terbaca
 * pada pekerjaan berikutnya (profil sendiri bisa hidup lama di worker).
 */
final class MemoBerkasMaster
{
    /** @var array<int, array{string, string}> */
    public array $berkas = [];

    /** @var array<string, int> */
    public array $workbookSesi = [];
}
