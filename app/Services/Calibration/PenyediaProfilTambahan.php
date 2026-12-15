<?php

namespace App\Services\Calibration;

use App\Services\Calibration\Profiles\CalibrationProfile;

/**
 * Sumber profil tambahan per organisasi (di luar `daftarProfil()`), mis. jenis
 * alat yang lahir dari impor Studio. Registry hanya mengenal kontrak ini, jadi
 * lapisan hitung tidak bergantung pada kode Studio.
 */
interface PenyediaProfilTambahan
{
    /** @return array<string, CalibrationProfile> kode => profil */
    public function untukOrganisasi(?int $organisasiId): array;

    public function untukKode(?int $organisasiId, string $kode): ?CalibrationProfile;

    public function untukNama(?int $organisasiId, string $nama): ?CalibrationProfile;
}
