<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tautan standar ↔ profil alat (N:N) — keputusan pemilik 9 Des 2026.
 *
 * Tidak memakai `Diaudit` per baris: satu simpan = satu baris `audit_logs`
 * berisi daftar sebelum & sesudah (`StandarProfilTertaut::tetapkan`).
 */
#[Fillable(['organization_id', 'standard_id', 'kode_profil', 'label_cetak', 'urutan', 'hanya_cetak'])]
class StandarProfil extends Model
{
    protected $table = 'standar_profil';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['hanya_cetak' => 'boolean'];
    }

    /** @return BelongsTo<Standard, $this> */
    public function standar(): BelongsTo
    {
        return $this->belongsTo(Standard::class, 'standard_id')->withTrashed();
    }
}
