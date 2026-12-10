<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Simulasi\AlurUji;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Uji alur penuh per profil alat di lab PEMANGGIL (keputusan pemilik 10 Des 2026): satu sesi
 * per profil di bawah PT "DATA UJI", dari lembar kerja sampai PDF sertifikat bernomor
 * `UJI/<profil>/001` (nomor manual §50; urutan nomor asli tidak tersentuh).
 *
 * Gerbang: grup `studio` (super admin aktif, token `studio`). Hanya organisasi pemanggil —
 * organisasi tidak diterima dari request. Pengisi = pemanggil; penyetuju = admin/super admin
 * aktif LAIN di organisasi itu (pemisahan wewenang); tanpa orang kedua, langkah `setujui`
 * dilaporkan menunggu akun kedua — tidak dipalsukan. Logika & audit: `AlurUji`.
 */
class StudioUjiAlurController extends Controller
{
    public function jalankan(Request $request, AlurUji $alur, CalibrationProfileRegistry $registry): JsonResponse
    {
        $data = $request->validate([
            'potongan' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'profil' => ['sometimes', 'nullable', 'string', Rule::in(array_map(fn ($p) => $p->kode(), $registry->semua()))],
            'ulangi_gagal' => ['sometimes', 'boolean'],
        ]);

        /** @var User $pemanggil */
        $pemanggil = $request->user();
        $org = $pemanggil->organization;

        if ($org === null) {
            return response()->json(['message' => 'Akun ini tidak punya organisasi.'], 409);
        }

        $penyetuju = User::query()
            ->where('organization_id', $org->id)
            ->whereKeyNot($pemanggil->id)
            ->where('status', User::STATUS_AKTIF)
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])
            ->orderByRaw('case when role = ? then 0 else 1 end', [User::ROLE_ADMIN])
            ->orderBy('id')
            ->first();

        try {
            $hasil = $alur->jalankan($org, $pemanggil, $penyetuju, [
                'potongan' => (int) ($data['potongan'] ?? config('simulasi.potongan.alur', 1)),
                'awalan_nomor' => 'UJI',
                'profil' => $data['profil'] ?? null,
                'ulangi_gagal' => (bool) ($data['ulangi_gagal'] ?? false),
            ], $pemanggil);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => Str::limit($e->getMessage(), 400),
                'kode' => 'uji_alur_galat',
            ], 500);
        }

        return response()->json(['data' => $hasil]);
    }

    public function laporan(Request $request, AlurUji $alur): JsonResponse
    {
        $org = $request->user()->organization;

        if ($org === null) {
            return response()->json(['message' => 'Akun ini tidak punya organisasi.'], 409);
        }

        return response()->json(['data' => $alur->laporanTerakhir($org)]);
    }
}
