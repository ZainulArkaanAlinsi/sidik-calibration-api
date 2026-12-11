<?php

namespace App\Services\Studio\Hitung;

/**
 * Pintu bernama per fungsi untuk `FungsiExcel::RAMBAT_GALAT` (tabel fungsi PhpSpreadsheet
 * hanya menerima callable larik/string berbentuk metode nyata — refleksi tanda tangan).
 * Semuanya meneruskan ke `FungsiExcel::rambatGalat`: galat pertama di argumen → galat itu,
 * selain itu fungsi asli PhpSpreadsheet.
 */
final class RambatGalatExcel
{
    /** Fungsi Excel → metode di kelas ini. */
    public const PETA = [
        'AVERAGE' => 'average',
        'MEDIAN' => 'median',
        'LARGE' => 'large',
        'SMALL' => 'small',
        'SUMPRODUCT' => 'sumproduct',
        'SLOPE' => 'slope',
        'INTERCEPT' => 'intercept',
        'CORREL' => 'correl',
        'RSQ' => 'rsq',
        'STEYX' => 'steyx',
        'MODE' => 'mode',
        'PERCENTILE' => 'percentile',
        'QUARTILE' => 'quartile',
        'VAR' => 'var',
        'VARP' => 'varp',
        'VAR.S' => 'var_s',
        'VAR.P' => 'var_p',
        'STDEVP' => 'stdevp',
        'STDEV.P' => 'stdev_p',
        'DEVSQ' => 'devsq',
        'GEOMEAN' => 'geomean',
        'HARMEAN' => 'harmean',
        'LINEST' => 'linest',
        'TREND' => 'trend',
        'SUMX2MY2' => 'sumx2my2',
        'SUMX2PY2' => 'sumx2py2',
        'SUMXMY2' => 'sumxmy2',
        'COVAR' => 'covar',
        'PEARSON' => 'pearson',
    ];

    private function __construct() {}

    public static function average(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('AVERAGE', $args);
    }

    public static function median(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('MEDIAN', $args);
    }

    public static function large(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('LARGE', $args);
    }

    public static function small(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('SMALL', $args);
    }

    public static function sumproduct(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('SUMPRODUCT', $args);
    }

    public static function slope(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('SLOPE', $args);
    }

    public static function intercept(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('INTERCEPT', $args);
    }

    public static function correl(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('CORREL', $args);
    }

    public static function rsq(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('RSQ', $args);
    }

    public static function steyx(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('STEYX', $args);
    }

    public static function mode(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('MODE', $args);
    }

    public static function percentile(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('PERCENTILE', $args);
    }

    public static function quartile(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('QUARTILE', $args);
    }

    public static function var(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('VAR', $args);
    }

    public static function varp(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('VARP', $args);
    }

    public static function var_s(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('VAR.S', $args);
    }

    public static function var_p(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('VAR.P', $args);
    }

    public static function stdevp(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('STDEVP', $args);
    }

    public static function stdev_p(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('STDEV.P', $args);
    }

    public static function devsq(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('DEVSQ', $args);
    }

    public static function geomean(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('GEOMEAN', $args);
    }

    public static function harmean(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('HARMEAN', $args);
    }

    public static function linest(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('LINEST', $args);
    }

    public static function trend(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('TREND', $args);
    }

    public static function sumx2my2(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('SUMX2MY2', $args);
    }

    public static function sumx2py2(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('SUMX2PY2', $args);
    }

    public static function sumxmy2(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('SUMXMY2', $args);
    }

    public static function covar(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('COVAR', $args);
    }

    public static function pearson(mixed ...$args): mixed
    {
        return FungsiExcel::rambatGalat('PEARSON', $args);
    }
}
