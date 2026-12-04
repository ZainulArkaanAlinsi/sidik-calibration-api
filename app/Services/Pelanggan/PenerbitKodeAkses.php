<?php

namespace App\Services\Pelanggan;

use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\KodeAksesAlat;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Terbit & cabut kode akses lacak SATU alat (keputusan pemilik 4 Des 2026).
 *
 * Satu-satunya jalur yang menulis `kode_akses_alat`: API admin
 * (`KodeAksesAlatController`) dan aksi panel (`EditEquipment`) sama-sama lewat sini, jadi aturan
 * "satu kode aktif per alat" dan jejak auditnya tidak bisa beda antar pintu.
 *
 * ## Kode
 *
 * 10 simbol dari abjad tanpa `0/O/1/I/L` (31 simbol, sama dengan `KodeUndangan`), ≈ 49,5 bit,
 * diambil dengan `random_int` (CSPRNG). Ditampilkan `XXXXX-XXXXX`. Masukan dinormalisasi
 * ([normalisasi]): huruf besar, spasi & tanda minus dibuang. Yang disimpan cuma HMAC-SHA256 dari
 * bentuk normal + 4 simbol terakhir. Kode polos dipulangkan SEKALI, dari [terbitkan].
 *
 * ## Audit
 *
 * Entitasnya `equipments` (riwayat alat menampilkan "kode dibuat/dicabut"), `changed_by` = akun
 * lab yang menekan. Hash dan kode polos TIDAK pernah masuk `audit_logs`; cukup `akhiran`.
 */
class PenerbitKodeAkses
{
    public const ABJAD = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const PANJANG = 10;

    /** 17 karakter — muat di `audit_logs.action` (`string(20)`). */
    public const AKSI_DIBUAT = 'kode_akses_dibuat';

    /** 18 karakter. */
    public const AKSI_DICABUT = 'kode_akses_dicabut';

    /**
     * Buat kode baru untuk alat; kode aktif lama (kalau ada) dicabut di transaksi yang sama.
     *
     * @return array{kode: string, baris: KodeAksesAlat}
     */
    public function terbitkan(Equipment $alat, User $oleh): array
    {
        return DB::transaction(function () use ($alat, $oleh): array {
            // Kunci baris alat: dua admin yang menekan bersamaan tidak boleh menghasilkan dua kode aktif.
            Equipment::query()->whereKey($alat->getKey())->lockForUpdate()->first();

            $dicabut = $this->cabutAktif($alat);

            do {
                $kode = $this->acak();
                $hash = self::hash($kode);
            } while (KodeAksesAlat::query()->where('kode_hash', $hash)->exists());

            $baris = new KodeAksesAlat;
            $baris->organization_id = $alat->organization_id;
            $baris->equipment_id = $alat->getKey();
            $baris->kode_hash = $hash;
            $baris->akhiran = substr($kode, -4);
            $baris->dibuat_oleh = $oleh->getKey();
            $baris->save();

            $this->catat($alat, $oleh, self::AKSI_DIBUAT, [
                'akhiran' => $baris->akhiran,
                'menggantikan_akhiran' => $dicabut?->akhiran,
                'peran_pelaku' => $oleh->role,
            ], 'Kode akses lacak alat dibuat');

            return ['kode' => self::tampilan($kode), 'baris' => $baris];
        });
    }

    /** Cabut kode aktif alat. `false` kalau memang tidak ada yang aktif. */
    public function cabut(Equipment $alat, User $oleh): bool
    {
        return DB::transaction(function () use ($alat, $oleh): bool {
            Equipment::query()->whereKey($alat->getKey())->lockForUpdate()->first();

            $dicabut = $this->cabutAktif($alat);

            if ($dicabut === null) {
                return false;
            }

            $this->catat($alat, $oleh, self::AKSI_DICABUT, [
                'akhiran' => $dicabut->akhiran,
                'peran_pelaku' => $oleh->role,
            ], 'Kode akses lacak alat dicabut');

            return true;
        });
    }

    /** Kode yang masih aktif untuk alat, atau null. */
    public function aktif(Equipment $alat): ?KodeAksesAlat
    {
        return KodeAksesAlat::query()
            ->where('equipment_id', $alat->getKey())
            ->aktif()
            ->latest('id')
            ->first();
    }

    /** Huruf besar, spasi (termasuk tab/baris baru) dan tanda minus dibuang. */
    public static function normalisasi(string $masukan): string
    {
        return strtoupper((string) preg_replace('/[\s\-]+/u', '', $masukan));
    }

    /**
     * HMAC-SHA256 bentuk normal dengan `APP_KEY` -- SATU-SATUNYA tempat hash kode dihitung
     * (penerbitan dan lacak sama-sama lewat sini).
     *
     * HMAC, bukan sha256 polos: kode ~49,5 bit; kalau isi tabel bocor tanpa `APP_KEY`, hash
     * polos bisa ditebak balik secara luring, HMAC tidak.
     *
     * PERHATIAN: memutar `APP_KEY` MEMBATALKAN SEMUA KODE AKSES (hash lama tidak cocok lagi);
     * admin harus membuat kode baru untuk tiap alat. Tidak ada jalur migrasi karena kode polos
     * tidak pernah disimpan.
     */
    public static function hash(string $kode): string
    {
        return hash_hmac('sha256', self::normalisasi($kode), (string) config('app.key'));
    }

    /** `ABCDE23456` → `ABCDE-23456`. */
    public static function tampilan(string $kode): string
    {
        $normal = self::normalisasi($kode);

        return substr($normal, 0, 5).'-'.substr($normal, 5);
    }

    private function cabutAktif(Equipment $alat): ?KodeAksesAlat
    {
        $lama = $this->aktif($alat);

        KodeAksesAlat::query()
            ->where('equipment_id', $alat->getKey())
            ->aktif()
            ->update(['dicabut_pada' => now()]);

        return $lama;
    }

    /** @param  array<string, mixed>  $data */
    private function catat(Equipment $alat, User $oleh, string $aksi, array $data, string $catatan): void
    {
        AuditLog::create([
            'organization_id' => $alat->organization_id,
            'entity_type' => $alat->getTable(),
            'entity_id' => $alat->getKey(),
            'action' => $aksi,
            'old_data' => null,
            'new_data' => $data,
            'changed_by' => $oleh->getKey(),
            'note' => $catatan,
        ]);
    }

    private function acak(): string
    {
        $kode = '';
        $batas = strlen(self::ABJAD) - 1;

        for ($i = 0; $i < self::PANJANG; $i++) {
            $kode .= self::ABJAD[random_int(0, $batas)];
        }

        return $kode;
    }
}
