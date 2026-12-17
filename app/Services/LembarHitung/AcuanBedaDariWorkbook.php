<?php

namespace App\Services\LembarHitung;

use RuntimeException;

/**
 * Data standar workbook master berbeda dari versi data acuan sesi ini
 * (`DATA_ACUAN_SUMBER=db`). Bukan kegagalan: pemanggil memakai profil PHP,
 * yang mengikuti versi DB, dan mencatat selisihnya di jejak sesi.
 */
final class AcuanBedaDariWorkbook extends RuntimeException
{
    /** @param  list<string>  $selisih */
    public function __construct(public readonly array $selisih)
    {
        parent::__construct(self::ringkas($selisih));
    }

    /** @param  list<string>  $selisih */
    public static function ringkas(array $selisih): string
    {
        return 'Data standar workbook master berbeda dari versi data acuan; sesi ini dihitung profil PHP (mengikuti versi data acuan). '
            .count($selisih).' selisih: '.implode('; ', array_slice($selisih, 0, 3)).(count($selisih) > 3 ? '; ...' : '');
    }
}
