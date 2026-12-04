<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Services\Pelanggan\PenerbitKodeAkses;
use App\Services\PenjagaOrganisasi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Kode akses lacak satu alat, sisi LAB (keputusan pemilik 4 Des 2026).
 *
 * Admin & super admin saja (grup `role:admin,super_admin` di routes/api.php). Alat lab lain → 404
 * lewat `PenjagaOrganisasi` (tercatat). Kontrak: docs/perintah-frontend-lacak-alat.md.
 */
class KodeAksesAlatController extends Controller
{
    public function __construct(private readonly PenerbitKodeAkses $penerbit) {}

    public function show(Request $request, Equipment $alat): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $alat);

        $aktif = $this->penerbit->aktif($alat);

        return response()->json([
            'data' => $aktif === null ? null : [
                'aktif' => true,
                'akhiran' => $aktif->akhiran,
                'dibuat_pada' => $aktif->created_at?->toIso8601String(),
            ],
        ]);
    }

    /** Kode polos dipulangkan HANYA di sini, sekali. Kode lama dicabut otomatis. */
    public function store(Request $request, Equipment $alat): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $alat);

        if ($alat->customer_id === null) {
            return response()->json([
                'kode' => 'alat_tanpa_pelanggan',
                'message' => 'Alat ini belum ditautkan ke perusahaan pelanggan, jadi belum bisa diberi kode akses.',
            ], 422);
        }

        $hasil = $this->penerbit->terbitkan($alat, $request->user());

        return response()->json([
            'data' => [
                'kode' => $hasil['kode'],
                'akhiran' => $hasil['baris']->akhiran,
                'dibuat_pada' => $hasil['baris']->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    /** Idempoten: tanpa kode aktif tetap 204 (yang diminta — "tidak ada kode aktif" — sudah benar). */
    public function destroy(Request $request, Equipment $alat): Response
    {
        PenjagaOrganisasi::pastikanSatu($request, $alat);

        $this->penerbit->cabut($alat, $request->user());

        return response()->noContent();
    }
}
