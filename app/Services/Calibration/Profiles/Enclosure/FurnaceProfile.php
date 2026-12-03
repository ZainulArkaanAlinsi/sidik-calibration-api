<?php

namespace App\Services\Calibration\Profiles\Enclosure;

/**
 * Profil kalibrasi enclosure jenis Furnace. Seluruh logika di
 * [EnclosureProfileBase]; anak ini cuma nyuplai identitasnya — kode stabil &
 * ejaan `nama_alat_kemampuan` yang PERSIS cocok dengan baris CMC
 * `database/data/kemampuan-kalibrasi.json`.
 */
class FurnaceProfile extends EnclosureProfileBase
{
    public function kode(): string
    {
        return 'furnace';
    }

    public function namaAlatKemampuan(): string
    {
        return 'Furnace';
    }

    /**
     * Set point di atas batas ini ditahan (keputusan pemilik 3 Des 2026):
     * paritas batch 10 hanya mengadu Furnace pada 15-100 °C, dan perilaku
     * master di 600-1000 °C (tabel sensor Type K berhenti di 500/400 °C)
     * belum dihitung dengan Excel.
     */
    public const BATAS_ATAS_C = 500.0;

    protected function alasanSetpointDitahan(float $setpoint): ?string
    {
        if ($setpoint <= self::BATAS_ATAS_C) {
            return null;
        }

        return sprintf(
            'Set point %.12g °C di atas %.12g °C: Furnace di rentang ini ditahan (keputusan pemilik 3 Des 2026) '
            .'sampai satu set point nyata diadu dengan workbook master.',
            $setpoint, self::BATAS_ATAS_C,
        );
    }
}
