<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\CalibrationSession;
use App\Services\LembarHitung\BayanganLembar;
use App\Services\PenjagaOrganisasi;
use App\Services\Studio\Hitung\PagarMemori;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/studio/bayangan-lembar/{calibration}` — laporan adu Lembar Hitung
 * (bayangan) lawan profil PHP untuk satu sesi. Baca saja; sesi lab lain → 404.
 */
class BayanganLembarController extends Controller
{
    public function __invoke(Request $request, CalibrationSession $calibration, BayanganLembar $bayangan): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $calibration);
        $calibration->load(['equipment', 'rawMeasurements.standard']);
        abort_unless($bayangan->cocok($calibration, 'micrometer'), 404, 'Lembar Hitung bayangan baru tersedia untuk sesi Micrometer.');

        if (! app()->runningInConsole()) {
            $ingin = (string) config('studio.hitung.memori', '384M');

            if (PagarMemori::byte((string) ini_get('memory_limit')) !== PagarMemori::byte($ingin)) {
                ini_set('memory_limit', $ingin);
            }

            @set_time_limit((int) ceil((float) config('studio.hitung.batas_detik', 20)) + 40);
        }

        $laporan = $bayangan->laporan($calibration, (float) config('studio.hitung.batas_detik', 20));

        return response()->json(['data' => $laporan], 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
