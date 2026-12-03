<?php

namespace App\Services\Calibration\Profiles\Enclosure;

/**
 * Profil kalibrasi enclosure jenis Refrigerator. Seluruh logika di
 * [EnclosureProfileBase]; anak ini cuma nyuplai identitasnya — kode stabil &
 * ejaan `nama_alat_kemampuan` yang PERSIS cocok dengan baris CMC
 * `database/data/kemampuan-kalibrasi.json`.
 */
class RefrigeratorProfile extends EnclosureProfileBase
{
    public function kode(): string
    {
        return 'refrigerator';
    }

    public function namaAlatKemampuan(): string
    {
        return 'Refrigerator';
    }

    /**
     * Set point di bawah batas ini ditahan (keputusan pemilik 3 Des 2026):
     * paritas batch 10 hanya mengadu Refrigerator pada 15-100 °C, tabel sensor
     * Recorder mulai 0 °C, dan perilaku master di bawah 0 °C belum dihitung
     * dengan Excel.
     */
    public const BATAS_BAWAH_C = 0.0;

    protected function alasanSetpointDitahan(float $setpoint): ?string
    {
        if ($setpoint >= self::BATAS_BAWAH_C) {
            return null;
        }

        return sprintf(
            'Set point %.12g °C di bawah %.12g °C: Refrigerator di rentang ini ditahan (keputusan pemilik 3 Des 2026) '
            .'sampai satu set point nyata diadu dengan workbook master.',
            $setpoint, self::BATAS_BAWAH_C,
        );
    }
}
