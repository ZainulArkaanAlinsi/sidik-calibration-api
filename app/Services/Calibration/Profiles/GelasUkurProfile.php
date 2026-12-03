<?php

namespace App\Services\Calibration\Profiles;

/** **Gelas Ukur** — lampiran LK-285-IDN no. 17, keluarga Graduated. */
class GelasUkurProfile extends GraduatedVolumetricGlasswareProfile
{
    public function kode(): string
    {
        return 'gelas_ukur';
    }

    /** PERSIS nama lampiran no. 17. */
    public function namaAlatKemampuan(): string
    {
        return 'Gelas Ukur';
    }

    public function aliasNama(): array
    {
        return ['Measuring Cylinder', 'Graduated Cylinder'];
    }

    /**
     * Indeks Gelas Ukur di workbook Graduated punya 3 sel kosong (`V13:V15`)
     * di bawah delapan nominal (10 sampai 2000 mL). Gelas Ukur < 5 mL: master
     * `#N/A` (B10-2; 3 mL terbukti hitung ulang Excel 16).
     */
    protected function indeksCmcMasterBerselKosong(): bool
    {
        return true;
    }
}
