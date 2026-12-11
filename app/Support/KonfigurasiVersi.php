<?php

namespace App\Support;

use App\Models\ParameterMetodePenetapan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stempel buram "konfigurasi lab ini berubah" untuk klien (`konfigurasi_versi`).
 *
 * Klien membandingkan dengan nilai terakhir yang dilihatnya; beda berarti ambil
 * ulang standar, kategori/CMC, alat, pelanggan, dan izin. Nilainya hash, bukan
 * data: tidak membocorkan isi, dan tidak bisa dibandingkan lintas organisasi.
 *
 * Per tabel satu query agregat (COUNT + MAX(updated_at) + MAX(deleted_at)) pada
 * baris organisasi pengguna, TERMASUK yang soft-delete (query builder tidak
 * menerapkan SoftDeletes), jadi menghapus juga mengubah versi. Parameter metode
 * bersifat global (tanpa organization_id): hanya yang `disetujui` yang dibaca
 * perhitungan, jadi hanya itu yang dihitung.
 */
final class KonfigurasiVersi
{
    /** Tabel ber-`organization_id`; kolom tambahan = saringan opsional. */
    private const TABEL_ORGANISASI = [
        'standards' => null,
        'equipments' => null,
        'equipment_categories' => null,
        'calibration_capabilities' => null,
        'customers' => null,
        'rooms' => null,
        'calibration_methods' => null,
        'paket_acuan_versi' => ['status', 'aktif'],
    ];

    public static function untuk(User $user): string
    {
        $organisasi = $user->organization;
        $bagian = [
            'u' => [$user->id, $user->role, $user->status, self::waktu($user->updated_at)],
            'o' => [
                $user->organization_id,
                self::waktu($organisasi?->updated_at),
                // `settings` dihash utuh: memuat fitur_nonaktif dkk.
                md5(json_encode($organisasi?->settings ?? [])),
            ],
        ];

        foreach (self::TABEL_ORGANISASI as $tabel => $saring) {
            $q = DB::table($tabel)->where('organization_id', $user->organization_id);
            if ($saring !== null) {
                $q->where($saring[0], $saring[1]);
            }
            $bagian[$tabel] = self::ringkas($q, $tabel !== 'paket_acuan_versi');
        }

        // Tautan standar ↔ alat (`standar_profil`, Studio "Standar per alat" + "Ganti standar"):
        // tanpa ini PUT daftar standar sebuah alat tidak mengubah versi dan HP/Windows baru
        // menyusul di tarikan berkala. Tabelnya tanpa soft-delete (baris dibuang sungguhan saat
        // daftar diganti), jadi MAX(id) ikut dibaca: baris yang dibuat ulang selalu ber-id baru.
        $bagian['standar_profil'] = self::ringkas(
            DB::table('standar_profil')->where('organization_id', $user->organization_id),
            false,
            true,
        );

        $bagian['parameter_metode'] = self::ringkas(
            DB::table('parameter_metode_penetapan')
                ->where('status', ParameterMetodePenetapan::STATUS_DISETUJUI),
            false,
        );

        return substr(hash('sha256', json_encode($bagian)), 0, 24);
    }

    /** @return array{0: int, 1: ?string, 2: ?string}|array{0: int, 1: ?string, 2: ?string, 3: ?int} */
    private static function ringkas($query, bool $softDelete, bool $denganId = false): array
    {
        $r = $query->selectRaw('count(*) as n, max(updated_at) as u'.($softDelete ? ', max(deleted_at) as d' : '').($denganId ? ', max(id) as i' : ''))->first();

        return $denganId
            ? [(int) $r->n, $r->u, $r->d ?? null, $r->i === null ? null : (int) $r->i]
            : [(int) $r->n, $r->u, $r->d ?? null];
    }

    private static function waktu($t): ?string
    {
        return $t?->format('Y-m-d H:i:s.u');
    }
}
