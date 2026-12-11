<?php

namespace App\Services\Calibration;

use App\Services\Calibration\Profiles\CalibrationProfile;
use LogicException;

/**
 * Dari mana LANTAI CMC sebuah profil dibaca. SATU peta, satu tempat.
 *
 *  - `kemampuan`: baris `calibration_capabilities` (Studio > Kemampuan CMC). Sunting
 *    di sana langsung menggeser sesi baru.
 *  - `acuan`: tabel Data Acuan (`Tabel*` / JSON). Sunting di Kemampuan TIDAK berpengaruh;
 *    harus lewat Data Acuan.
 *  - `tidak_ada`: alat di luar lampiran akreditasi; hitungannya tanpa lantai CMC dan baris
 *    kemampuannya (CMC nol) tidak dibaca sebagai lantai.
 *
 * Peta dijaga `SumberCmcProfilTest`: tiap profil registry wajib terklasifikasi, dan isinya
 * dicocokkan ke kode profil (membaca `ketidakpastian_terbaik` atau tidak), jadi profil baru
 * tanpa klasifikasi atau klasifikasi yang menyimpang dari kodenya membuat CI merah.
 */
final class SumberCmc
{
    public const KEMAMPUAN = 'kemampuan';

    public const ACUAN = 'acuan';

    public const TIDAK_ADA = 'tidak_ada';

    /** @var array<string, string> kode profil => sumber */
    public const PETA = [
        // Jalur CMC generik `GumCalculator` + profil yang membaca baris kemampuan.
        'ph_meter' => self::KEMAMPUAN,
        'turbidimeter' => self::KEMAMPUAN,
        'chlorine_meter' => self::KEMAMPUAN,
        'refractometer' => self::KEMAMPUAN,
        'conductivity_meter' => self::KEMAMPUAN,
        'viscometer' => self::KEMAMPUAN,
        'do_meter' => self::KEMAMPUAN,
        'gas_detector' => self::KEMAMPUAN,
        'spectrophotometer' => self::KEMAMPUAN,
        'tits' => self::KEMAMPUAN,
        'tids' => self::KEMAMPUAN,
        'oven' => self::KEMAMPUAN,
        'furnace' => self::KEMAMPUAN,
        'bath' => self::KEMAMPUAN,
        'inkubator' => self::KEMAMPUAN,
        'refrigerator' => self::KEMAMPUAN,
        'thermocouple' => self::KEMAMPUAN,
        'thermometer_glass' => self::KEMAMPUAN,
        'thermohygro' => self::KEMAMPUAN,
        'timer_stopwatch' => self::KEMAMPUAN,
        'centrifuge' => self::KEMAMPUAN,
        'tachometer' => self::KEMAMPUAN,
        'hydrometer' => self::KEMAMPUAN,
        'labu_ukur' => self::KEMAMPUAN,
        'pipet_volume' => self::KEMAMPUAN,
        'picnometer' => self::KEMAMPUAN,
        'buret' => self::KEMAMPUAN,
        'gelas_ukur' => self::KEMAMPUAN,
        'pipet_ukur' => self::KEMAMPUAN,
        'utm' => self::KEMAMPUAN,
        'load_cell' => self::KEMAMPUAN,
        'proving_ring' => self::KEMAMPUAN,
        'pressure_gauge' => self::KEMAMPUAN,
        'vacuum_gauge' => self::KEMAMPUAN,
        'differential_pressure' => self::KEMAMPUAN,
        'generik' => self::KEMAMPUAN,

        // Lantai CMC dari tabel Data Acuan.
        'autoclave' => self::ACUAN,
        'timbangan' => self::ACUAN,
        'micrometer' => self::ACUAN,
        'flowmeter_totalizer' => self::ACUAN,
        'flowmeter_flowrate' => self::ACUAN,
        'dial_indicator' => self::ACUAN,
        'jangka_sorong' => self::ACUAN,
        'sieve' => self::ACUAN,
        'piston_pipette' => self::ACUAN,
        'dispensett' => self::ACUAN,
        'buret_digital' => self::ACUAN,

        // Di luar lampiran akreditasi: tanpa lantai CMC.
        'height_gauge' => self::TIDAK_ADA,
        'anak_timbangan' => self::TIDAK_ADA,
    ];

    /** @return list<string> */
    public static function nilaiSah(): array
    {
        return [self::KEMAMPUAN, self::ACUAN, self::TIDAK_ADA];
    }

    /** Sumber lantai CMC profil ini; error keras bila profilnya belum terklasifikasi. */
    public static function untuk(CalibrationProfile $profil): string
    {
        return self::PETA[$profil->kode()]
            ?? throw new LogicException(
                'Profil "'.$profil->kode().'" belum punya klasifikasi sumber CMC di SumberCmc::PETA.',
            );
    }

    /** Peringatan untuk Studio saat baris kemampuan disimpan; null bila sunting itu berlaku. */
    public static function peringatan(string $sumber, ?string $paketAcuan): ?string
    {
        return match ($sumber) {
            self::ACUAN => 'CMC alat ini dihitung dari Data Acuan'
                .($paketAcuan !== null ? ' (paket "'.$paketAcuan.'")' : '')
                .'; ubah di Data Acuan agar berlaku. Perubahan di sini tidak mengubah hitungan.',
            self::TIDAK_ADA => 'Alat ini di luar lampiran akreditasi dan hitungannya tidak memakai lantai CMC, '
                .'jadi perubahan di sini tidak mengubah hitungan.',
            default => null,
        };
    }
}
