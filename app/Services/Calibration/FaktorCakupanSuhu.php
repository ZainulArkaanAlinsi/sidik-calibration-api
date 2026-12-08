<?php

namespace App\Services\Calibration;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\StudentTDistribution;

/**
 * Faktor cakupan k untuk kalkulator suhu yang TIDAK memotong `v_eff`
 * (Termometer Gelas, Thermocouple, TIDS, TITS, Enclosure).
 *
 * Satu tempat, satu saklar `suhu.algoritma_k`, supaya pilihan metode berlaku ke SEMUA alat itu
 * sekaligus (aturan pemilik "ubah sekali berlaku semua alat"):
 *
 *  - `kuantil_eksak` (bawaan, perilaku produksi sebelum saklar): kuantil t-Student 0,975 eksak.
 *  - `polinomial_master`: polinomial workbook master, mis. TIDS `PERHITUNGAN U95%!AC39`,
 *    TITS `AC27`, Enclosure `AC37`, Thermocouple `AC32`, Termometer Gelas `AC34`:
 *    `=1.95996+2.37356/v+2.818745/v^2+2.546662/v^3+1.761829/v^4+0.245458/v^5+1.000764/v^6`.
 *
 * Thermohygro BUKAN pemakai: master-nya TINV (memotong), saklarnya `thermohygro.k_v_eff`.
 */
final class FaktorCakupanSuhu
{
    public const PARAMETER = 'suhu.algoritma_k';

    public const KUANTIL_EKSAK = 'kuantil_eksak';

    public const POLINOMIAL_MASTER = 'polinomial_master';

    /** Polinomial master atas v_eff apa adanya (tidak dipotong). */
    public static function polinomialMaster(float $v): float
    {
        return 1.95996
            + 2.37356 / $v
            + 2.818745 / $v ** 2
            + 2.546662 / $v ** 3
            + 1.761829 / $v ** 4
            + 0.245458 / $v ** 5
            + 1.000764 / $v ** 6;
    }

    public static function untuk(float $vEff, StudentTDistribution $t): float
    {
        if ($vEff > 0.0
            && app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER) === self::POLINOMIAL_MASTER) {
            return self::polinomialMaster($vEff);
        }

        return $t->quantile(0.975, max(1.0, $vEff));
    }
}
