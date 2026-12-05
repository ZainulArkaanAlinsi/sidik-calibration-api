<?php

namespace App\Services;

use App\Exceptions\Pelanggan\AksiPelangganDitolak;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use App\Notifications\AkunBaruMenunggu;
use App\Services\Pelanggan\Keanggotaan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Akun mandiri yang menunggu persetujuan — keputusan pemilik 5 Des 2026
 * (menggantikan "Akun Lahir dari Undangan" 18 Sep 2026).
 *
 * Dua pintu melahirkan akun `pending`: `POST /api/daftar` (karyawan lab,
 * `role=teknisi`) dan `POST /api/pelanggan/v1/masuk/google` (pelanggan, tanpa
 * keanggotaan perusahaan). Satu kelas ini yang mencatat kelahirannya
 * (`audit_logs` + kabar ke admin/super admin) dan yang memutuskannya
 * (`/api/akun-menunggu/{user}/setujui|tolak`), supaya dua pintu tidak bisa
 * berbeda diam-diam.
 *
 * Akun `pending` TIDAK melihat data apa pun: lab ditolak `POST /login`
 * (403 `akun_menunggu_persetujuan`) dan `EnsureUserHasRole`; pelanggan tidak
 * menerima token dari Google (202), dan rute data pelanggan menuntut
 * `pelanggan.aktif` + keanggotaan aktif (`perusahaan`).
 */
class AkunMenunggu
{
    public const JALUR_DAFTAR_LAB = 'daftar_lab';

    public const JALUR_GOOGLE_PELANGGAN = 'google_pelanggan';

    public function __construct(private readonly Keanggotaan $keanggotaan) {}

    /**
     * Catat akun baru + kabari admin & super admin. Gagal mengabari (push, broadcast,
     * antrean) TIDAK menggagalkan pendaftaran — akunnya sudah tersimpan.
     */
    public function catatPendaftaran(User $akun, string $jalur): void
    {
        AuditLog::create([
            'organization_id' => $akun->organization_id,
            'entity_type' => $akun->getTable(),
            'entity_id' => $akun->getKey(),
            'action' => AuditLog::ACTION_AKUN_DIDAFTARKAN,
            'old_data' => null,
            'new_data' => ['jalur' => $jalur, 'role' => $akun->role, 'status' => $akun->status],
            'changed_by' => null,
            'note' => 'Akun baru mendaftar sendiri, menunggu persetujuan admin',
        ]);

        $notifikasi = AkunBaruMenunggu::dari($akun);

        foreach ($this->penyetuju((int) $akun->organization_id) as $admin) {
            try {
                $admin->notify($notifikasi);
            } catch (\Throwable $e) {
                Log::warning('Kabar akun baru menunggu gagal dikirim.', [
                    'user_id' => $admin->getKey(),
                    'galat' => $e::class,
                ]);
            }
        }
    }

    /**
     * Admin + super admin AKTIF organisasi itu.
     *
     * @return Collection<int, User>
     */
    public function penyetuju(int $organizationId): Collection
    {
        return User::query()
            ->where('organization_id', $organizationId)
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])
            ->where('status', User::STATUS_AKTIF)
            ->get();
    }

    /**
     * Setujui. Pelanggan: wajib `$perusahaan` (organisasi sama) → jadi anggota aktif.
     * Lab: wajib `$role` dari `User::rolesAkunBaru()` (divalidasi pemanggil).
     */
    public function setujui(User $akun, User $oleh, ?Customer $perusahaan, ?string $role): User
    {
        return DB::transaction(function () use ($akun, $oleh, $perusahaan, $role): User {
            $pelanggan = $akun->role === User::ROLE_PELANGGAN;
            $roleBaru = $pelanggan ? User::ROLE_PELANGGAN : (string) $role;

            $this->kunciTransisi($akun, ['status' => User::STATUS_AKTIF, 'role' => $roleBaru]);

            if ($pelanggan && $perusahaan !== null) {
                $this->keanggotaan->daftarkan($perusahaan, $akun->refresh(), oleh: $oleh);
            }

            AuditLog::create([
                'organization_id' => $akun->organization_id,
                'entity_type' => $akun->getTable(),
                'entity_id' => $akun->getKey(),
                'action' => AuditLog::ACTION_AKUN_DISETUJUI,
                'old_data' => ['status' => User::STATUS_PENDING, 'role' => $akun->getOriginal('role')],
                'new_data' => array_filter([
                    'status' => User::STATUS_AKTIF,
                    'role' => $roleBaru,
                    'customer_id' => $perusahaan?->getKey(),
                    'peran_pelaku' => $oleh->role,
                ], fn ($v) => $v !== null),
                'changed_by' => $oleh->getKey(),
                'note' => AuditLog::catatan('Akun disetujui oleh '.$oleh->role.' lab'
                    .($perusahaan !== null ? ' dan dihubungkan ke perusahaan #'.$perusahaan->getKey() : '')),
            ]);

            return $akun->refresh();
        });
    }

    public function tolak(User $akun, User $oleh, ?string $alasan): User
    {
        return DB::transaction(function () use ($akun, $oleh, $alasan): User {
            $this->kunciTransisi($akun, ['status' => User::STATUS_NONAKTIF]);

            // Token yang mungkin sudah terpegang dicabut, supaya penolakan langsung berlaku.
            $akun->tokens()->delete();

            AuditLog::create([
                'organization_id' => $akun->organization_id,
                'entity_type' => $akun->getTable(),
                'entity_id' => $akun->getKey(),
                'action' => AuditLog::ACTION_AKUN_DITOLAK,
                'old_data' => ['status' => User::STATUS_PENDING],
                'new_data' => array_filter([
                    'status' => User::STATUS_NONAKTIF,
                    'alasan' => $alasan,
                    'peran_pelaku' => $oleh->role,
                ], fn ($v) => $v !== null),
                'changed_by' => $oleh->getKey(),
                'note' => AuditLog::catatan('Akun ditolak oleh '.$oleh->role.' lab'
                    .($alasan !== null ? '. Alasan: '.$alasan : '')),
            ]);

            return $akun->refresh();
        });
    }

    /**
     * Transisi menang HANYA bila barisnya masih `pending` — satu `UPDATE ... WHERE
     * status = 'pending'`, dihitung dari baris terpengaruh. Dua admin yang menekan
     * bersamaan: yang kedua dapat 409, bukan keanggotaan ganda.
     *
     * @param  array<string, string>  $kolom
     */
    private function kunciTransisi(User $akun, array $kolom): void
    {
        $kena = User::query()
            ->whereKey($akun->getKey())
            ->where('status', User::STATUS_PENDING)
            ->update($kolom + ['updated_at' => now()]);

        if ($kena !== 1) {
            throw new AksiPelangganDitolak(
                'sudah_diputus',
                'Akun ini sudah tidak menunggu persetujuan (mungkin sudah diputus admin lain).',
                409,
            );
        }
    }
}
