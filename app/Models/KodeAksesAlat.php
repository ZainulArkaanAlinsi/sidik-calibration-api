<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Kode akses lacak satu alat (4 Des 2026). Lihat migrasi `2026_12_04_120000_create_kode_akses_alat_table`.
 *
 * Tidak memakai `#[Fillable]`: semua kolom disetel satu per satu oleh
 * `App\Services\Pelanggan\PenerbitKodeAkses`, satu-satunya jalur yang sekaligus membuat kodenya,
 * supaya tidak ada controller yang bisa kebetulan menyimpan isi request ke `kode_hash`.
 *
 * Tidak memakai trait `Diaudit`: trait itu menyalin nilai kolom ke `audit_logs`, dan `kode_hash`
 * dari kode 10 simbol bisa ditebak balik secara luring. Pembuatan & pencabutan dicatat eksplisit
 * oleh penerbitnya (entitas `equipments`, tanpa hash).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $equipment_id
 * @property string $kode_hash
 * @property string $akhiran
 * @property int|null $dibuat_oleh
 * @property Carbon|null $dicabut_pada
 * @property Carbon|null $created_at
 */
class KodeAksesAlat extends Model
{
    protected $table = 'kode_akses_alat';

    /** @var list<string> */
    protected $hidden = ['kode_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['dicabut_pada' => 'datetime'];
    }

    /** @return BelongsTo<Equipment, $this> */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /** @param  Builder<KodeAksesAlat>  $query */
    public function scopeAktif(Builder $query): void
    {
        $query->whereNull('dicabut_pada');
    }
}
