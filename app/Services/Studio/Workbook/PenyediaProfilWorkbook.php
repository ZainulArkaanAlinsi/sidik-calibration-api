<?php

namespace App\Services\Studio\Workbook;

use App\Models\WorkbookMaster;
use App\Services\Calibration\PenyediaProfilTambahan;

/**
 * Jenis alat berbasis workbook per organisasi — satu query per organisasi per
 * siklus hidup instance ini (didaftarkan `scoped` di `AppServiceProvider`, jadi
 * reset per request/job/test).
 *
 * Hanya workbook AKTIF, tidak diarsipkan, yang `kode_profil` DAN `keluarga`-nya
 * null: yang punya profil kode atau keluarga profil sudah dilayani profil
 * terdaftar. Selalu disaring `organization_id` — organisasi lain tidak
 * pernah terlihat, dan organisasi null (tanpa konteks) tidak mendapat apa pun.
 */
class PenyediaProfilWorkbook implements PenyediaProfilTambahan
{
    /** @var array<int, array<string, ProfilWorkbook>> */
    private array $cache = [];

    /** @return array<string, ProfilWorkbook> kunci_jenis => profil */
    public function untukOrganisasi(?int $organisasiId): array
    {
        if ($organisasiId === null) {
            return [];
        }

        return $this->cache[$organisasiId] ??= $this->muat($organisasiId);
    }

    public function untukKode(?int $organisasiId, string $kode): ?ProfilWorkbook
    {
        return $this->untukOrganisasi($organisasiId)[$kode] ?? null;
    }

    /** Cocok PERSIS (huruf kecil, spasi dirapikan) dengan nama berkas atau varian kuncinya. */
    public function untukNama(?int $organisasiId, string $nama): ?ProfilWorkbook
    {
        $cari = self::rapikan($nama);

        if ($cari === '') {
            return null;
        }

        foreach ($this->untukOrganisasi($organisasiId) as $profil) {
            $varian = (string) substr((string) strstr($profil->kode(), ':'), 1);

            if ($cari === self::rapikan($profil->namaAlatKemampuan())
                || $cari === self::rapikan($profil->kode())
                || ($varian !== '' && in_array($cari, [self::rapikan($varian), self::rapikan(str_replace('-', ' ', $varian))], true))) {
                return $profil;
            }
        }

        return null;
    }

    /** @return array<string, ProfilWorkbook> */
    private function muat(int $organisasiId): array
    {
        $hasil = [];

        $baris = WorkbookMaster::query()
            ->where('organization_id', $organisasiId)
            ->where('aktif', true)
            ->whereNull('diarsipkan_pada')
            ->whereNull('kode_profil')
            ->whereNull('keluarga')
            ->orderBy('kunci_jenis')
            ->orderByDesc('versi')
            ->get(['id', 'organization_id', 'kunci_jenis', 'nama', 'versi', 'aktif']);

        foreach ($baris as $w) {
            $hasil[(string) $w->kunci_jenis] ??= ProfilWorkbook::dari($w);
        }

        return $hasil;
    }

    private static function rapikan(string $nama): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($nama)));
    }
}
