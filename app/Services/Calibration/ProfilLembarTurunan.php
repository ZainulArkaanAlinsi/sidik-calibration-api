<?php

namespace App\Services\Calibration;

/**
 * Penanda profil generik yang tetap punya lembar kerja turunan (dilayani
 * `GET /calibrations/lembar-kerja` dengan 200, bukan 422 "pakai form generik").
 */
interface ProfilLembarTurunan {}
