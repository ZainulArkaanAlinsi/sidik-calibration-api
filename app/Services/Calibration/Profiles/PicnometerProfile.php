<?php

namespace App\Services\Calibration\Profiles;

/**
 * **Picnometer** — lampiran LK-285-IDN no. 21, keluarga Fixed.
 *
 * Keluarganya DUGAAN pengembang: piknometer bertanda satu seperti labu ukur,
 * tapi tidak satu pun workbook menyebutnya. Pertanyaan lab no. 6.
 */
class PicnometerProfile extends FixedVolumetricGlasswareProfile
{
    public function kode(): string
    {
        return 'picnometer';
    }

    /** PERSIS nama lampiran no. 21. */
    public function namaAlatKemampuan(): string
    {
        return 'Picnometer';
    }

    public function aliasNama(): array
    {
        return ['Piknometer', 'Pycnometer'];
    }

    /**
     * `Index_picno` (`DATABASE!AB5:AB16`, master Fixed Volumetric 2026) hanya
     * berisi 25, 50, dan 100; `AB8:AB16` kosong. Picnometer < 12,5 mL: master
     * `#N/A` di `PERHITUNGAN U95%!J49`, `J50`, dan `SERTIFIKAT!Q22` (B10-2,
     * dikonfirmasi hitung ulang Excel 16 di matriks PR #328). Ditahan, bukan
     * diberi pita 25 mL diam-diam.
     */
    protected function indeksCmcMasterBerselKosong(): bool
    {
        return true;
    }
}
