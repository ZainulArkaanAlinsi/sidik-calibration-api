<?php

namespace App\Support;

use App\Models\Builders\AppendOnlyBuilder;
use App\Models\Concerns\AppendOnly;
use App\Models\PaketAcuanLog;
use App\Models\ParameterMetodePenetapan;
use App\Models\ParameterMetodePenetapanJejak;
use App\Models\SimulasiAcuan;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Penjaga append-only di tingkat APLIKASI (padanan trigger DB, wajib di TiDB
 * yang tidak punya trigger). Kelas ini hanya mendaftar model yang dijaga dan
 * menjawab `/api/health` → `append_only_app`: true hanya bila SEMUA model
 * terdaftar benar-benar memakai trait `AppendOnly` dan builder penjaganya
 * terpasang (bukan konstanta).
 *
 * Tabel: paket_acuan_log, simulasi_acuan, parameter_metode_penetapan (hanya
 * status/keputusan_oleh/tanggal_keputusan/updated_at yang boleh berubah),
 * parameter_metode_penetapan_jejak.
 */
final class PenjagaAppendOnlyApp
{
    /** @var list<class-string<Model>> */
    public const MODEL = [
        PaketAcuanLog::class,
        SimulasiAcuan::class,
        ParameterMetodePenetapan::class,
        ParameterMetodePenetapanJejak::class,
    ];

    public static function aktif(): bool
    {
        try {
            foreach (self::MODEL as $kelas) {
                if (! in_array(AppendOnly::class, class_uses_recursive($kelas), true)
                    || ! ((new $kelas)->newQuery() instanceof AppendOnlyBuilder)) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
