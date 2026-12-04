<?php

namespace App\Http\Middleware;

use App\Support\JejakPindaiLembar;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Middleware GLOBAL yang hanya bekerja untuk `api/v1/pindai-lembar` (persis, bukan `/jejak`). Di
 * `terminate()` menulis satu baris info ke channel `pindai` (stderr, tidak ikut `LOG_LEVEL`) dan
 * menambah counter status HTTP harian. Global, bukan di rute, supaya penolakan yang terjadi SEBELUM
 * controller (401 token, 403 peran, 413 body terlalu besar, 422, 429 throttle) juga terlihat.
 *
 * Isi baris: status HTTP, durasi, `Content-Length`, dan apakah ada user terautentikasi (bool). Tanpa
 * isi, tanpa identitas. `terminate()` tidak pernah melempar.
 */
class CatatPindaiLembar
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! $request->is(JejakPindaiLembar::PATH)) {
            return;
        }

        try {
            $mulai = (float) ($request->server('REQUEST_TIME_FLOAT') ?? (defined('LARAVEL_START') ? LARAVEL_START : microtime(true)));
            $status = $response->getStatusCode();
            JejakPindaiLembar::catatHttp($status);

            Log::channel('pindai')->info('pindai-lembar-http', [
                'metode' => $request->method(),
                'status_http' => $status,
                'durasi_ms' => (int) round((microtime(true) - $mulai) * 1000),
                'content_length' => is_numeric($request->header('Content-Length')) ? (int) $request->header('Content-Length') : null,
                // `hasUser` tidak memicu autentikasi baru: hanya user yang sudah diselesaikan `auth:sanctum`.
                'terautentikasi' => Auth::guard('sanctum')->hasUser(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
