<?php

namespace App\Models\Concerns;

use App\Models\Builders\AppendOnlyBuilder;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Penjaga append-only di tingkat APLIKASI, padanan trigger DB. Wajib karena
 * TiDB (produksi) tidak punya trigger; di MySQL trigger tetap dipasang sebagai
 * pertahanan berlapis.
 *
 * Dua lapis: (1) model memakai `updating`/`deleting` yang melempar (ditulis di
 * `booted()` tiap model, per-instance); (2) trait ini memasang
 * `AppendOnlyBuilder` sehingga update/delete MASSAL lewat Eloquent juga
 * ditolak. Model yang mengizinkan sebagian kolom (mis. penetapan metode)
 * menimpa `tolakUbahMassal()`; bawaannya menolak semua.
 *
 * Tidak terjaga: `DB::table()`, `toBase()`, SQL mentah, FK berantai.
 */
trait AppendOnly
{
    /** @param \Illuminate\Database\Query\Builder $query */
    public function newEloquentBuilder($query): Builder
    {
        return new AppendOnlyBuilder($query);
    }

    /**
     * @param  array<string, mixed>  $nilai  kolom => nilai baru (null bila builder tidak tahu nilainya)
     *
     * @throws LogicException
     */
    public function tolakUbahMassal(array $nilai, Builder $builder): void
    {
        throw new LogicException(static::class.' append-only: update massal ditolak; catat baris baru.');
    }

    /** @throws LogicException */
    public function tolakHapusMassal(): void
    {
        throw new LogicException(static::class.' append-only: delete massal ditolak.');
    }
}
