<?php

namespace App\Http\Middleware;

use App\Support\Simulasi;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pintu `/api/simulasi/*`. MATI bawaan.
 *
 * - `SIMULASI_TOKEN` kosong → 404 (rutenya seolah tidak ada).
 * - Header `X-Simulasi-Token` tidak cocok (`hash_equals`) → 404 juga, dan
 *   tebakan salah dihitung per IP: 10 salah dalam 10 menit = tetap 404 walau
 *   tebakan berikutnya benar. Jawabannya selalu 404, bukan 401/403/429, supaya
 *   pintu ini tidak mengaku ada.
 */
class PintuSimulasi
{
    private const MAKS_SALAH = 10;

    private const JENDELA_DETIK = 600;

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('simulasi.token', '');

        if ($token === '') {
            abort(404);
        }

        $kunci = 'simulasi-salah|'.$request->ip();

        if (RateLimiter::tooManyAttempts($kunci, self::MAKS_SALAH)) {
            abort(404);
        }

        $diberikan = (string) $request->header('X-Simulasi-Token', '');

        if ($diberikan === '' || ! hash_equals($token, $diberikan)) {
            RateLimiter::hit($kunci, self::JENDELA_DETIK);
            abort(404);
        }

        Simulasi::lupakan();

        return $next($request);
    }
}
