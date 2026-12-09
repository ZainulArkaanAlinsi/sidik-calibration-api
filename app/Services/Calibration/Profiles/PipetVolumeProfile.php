<?php

namespace App\Services\Calibration\Profiles;

/**
 * **Pipet Volume** — lampiran LK-285-IDN no. 20, keluarga Fixed.
 *
 * Mengikuti workbook lab **Rev.7** (berkas "Pipet Ukur PV 0,5/2/3/4" yang
 * sebenarnya Pipet Volume: `INPUT DATA!E6 = 5`, CMC `CMC_pipetvolume`) —
 * keputusan pemilik 8 Okt 2026, diadu di `tests/Unit/VolumetrikRev7WorkbookTest.php`.
 */
class PipetVolumeProfile extends FixedVolumetricGlasswareRev7Profile
{
    public function kode(): string
    {
        return 'pipet_volume';
    }

    /** PERSIS nama lampiran no. 20. */
    public function namaAlatKemampuan(): string
    {
        return 'Pipet Volume';
    }

    public function aliasNama(): array
    {
        return ['Volumetric Pipette', 'Pipet Gondok'];
    }

    // Desimal cetak (HP, sertifikat, peringatan "angka cetak bergeser") ikut
    // master Fixed Studio 143 (K-50-15, pemilik 21 Okt 2026: master menang):
    // `N21`/`S21` & `Q22` `0.0000` = bawaan keluarga (4 / 4), untuk SEMUA
    // nominal. Format per nominal salinan workbook PV 0,5/2/3/4 (3/2/3/4)
    // tidak dipakai lagi.

    /**
     * VF-1 pilihan `per_alat_rev7`: format sel salinan Rev.7 per nominal sampel (0,5 dan 3 mL
     * `0.000`/`0.0000`; 2 mL `0.00`/`0.0000`; 4 mL `0.0000` di empat kolom). Nominal lain: null.
     */
    protected function formatPerAlatRev7(float $titikUkur): ?array
    {
        $desimal = null;

        foreach ([[0.5, 3], [2.0, 2], [3.0, 3], [4.0, 4]] as [$nominal, $d]) {
            if (abs($titikUkur - $nominal) < 1e-9) {
                $desimal = $d;
            }
        }

        if ($desimal === null) {
            return null;
        }

        $f = '0.'.str_repeat('0', $desimal);

        return ['standar' => $f, 'uut' => $f, 'koreksi' => $f, 'u95' => '0.0000', 'k' => '0'];
    }
}
