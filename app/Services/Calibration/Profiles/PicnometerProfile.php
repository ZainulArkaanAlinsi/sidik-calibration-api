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
     * `Index_picno` master Fixed Volumetric 2026 (`DATABASE!AB5:AB16`) hanya berisi
     * 25, 50, 100; `AB8` dst. kosong dan dibaca 0. Kapasitas di bawah 12,5 mL (1 dan
     * 10 mL) memilih sel kosong itu: `B49` = 0, `PERHITUNGAN U95%!J49`/`J50` dan
     * `SERTIFIKAT!Q22` `#N/A` (hitung ulang Excel 16, PARITAS-PR328 §1, B11-PC2).
     * Titiknya jadi `belum_dihitung`, tidak memakai pita 25 mL diam-diam (keputusan
     * pemilik 3 Des 2026 B10-2, diterapkan ke Picnometer saat lepas tahan TM-7).
     */
    protected function indeksCmcMasterBerselKosong(): bool
    {
        return true;
    }

    protected function selU95SertifikatMaster(): string
    {
        return 'Q22';
    }
}
