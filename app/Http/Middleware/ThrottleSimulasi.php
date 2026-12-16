<?php

namespace App\Http\Middleware;

use App\Support\Simulasi;
use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * `throttle:` yang melewatkan limiter untuk uji beban SIMULASI, dan HANYA untuk itu.
 *
 * Uji beban berjalan dari satu IP, jadi limiter per-IP akan menjawab 429 dan
 * hasilnya mengukur limiter, bukan server. Limiter dilewati hanya bila DUA
 * syarat terpenuhi sekaligus:
 *
 * 1. header `X-Simulasi-Token` sah (sama dengan `PintuSimulasi`: token server
 *    >= 32 karakter, `hash_equals`), dan
 * 2. pemanggil sudah login sebagai akun organisasi SIMULASI.
 *
 * Lalu lintas asli tidak berubah: tanpa token, atau dengan token tetapi akun
 * asli, limiternya berjalan seperti biasa. Limiter masuk/OTP/sandi
 * (`TETAP_DIJAGA`) tidak pernah dilewati; 429-nya ikut dilaporkan uji beban.
 * Rute tanpa login (masuk, OTP) memang tidak punya pengguna, jadi syarat 2
 * sudah menutupnya; daftar ini lapis kedua.
 */
class ThrottleSimulasi extends ThrottleRequests
{
    public const TETAP_DIJAGA = [
        'login', 'pelanggan-masuk', 'pelanggan-otp-periksa', 'pelanggan-otp-kirim',
        'pelanggan-undangan-tukar', 'pelanggan-sandi', 'password-reset', 'ganti-sandi-lab', 'daftar-lab', 'simulasi',
        'studio-kunci-master', 'studio-buka-terkunci',
    ];

    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = ''): Response
    {
        if (is_string($maxAttempts)
            && ! in_array($maxAttempts, self::TETAP_DIJAGA, true)
            && PintuSimulasi::tokenSah($request)
            && Simulasi::adalahPengguna($request->user())) {
            return $next($request);
        }

        // Teruskan argumen APA ADANYA: induknya memakai `func_num_args() === 3`
        // untuk mengenali limiter bernama (`throttle:nama`).
        return parent::handle(...func_get_args());
    }
}
