<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Pelanggan\IkatanGoogle;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /api/pelanggan-akun/{user}/ikatan-google` — admin & super admin lab
 * melepas ikatan "Masuk dengan Google" sebuah akun pelanggan, supaya pemiliknya
 * bisa mengikat akun Google lain (balasan 409 `akun_google_bentrok` menyuruh
 * pelanggan meminta ini ke admin). Alasan wajib; tercatat di `audit_logs`.
 *
 * Akun lab lain organisasi dan akun yang bukan pelanggan dijawab 404.
 */
class PelangganIkatanGoogleController extends Controller
{
    public function __invoke(Request $request, User $user, IkatanGoogle $ikatan): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $user);
        abort_unless($user->role === User::ROLE_PELANGGAN, 404);

        $alasan = (string) AlasanAksi::baca($request);

        /** @var User $pelaku */
        $pelaku = $request->user();
        $dilepas = $ikatan->lepas($user, $pelaku, $alasan);

        return response()->json([
            'message' => $dilepas
                ? 'Ikatan Google dilepas. Pelanggan bisa masuk dengan Google lagi memakai akun Google yang emailnya sama.'
                : 'Akun ini memang tidak terikat ke akun Google.',
            'data' => ['user_id' => $user->getKey(), 'dilepas' => $dilepas],
        ]);
    }
}
