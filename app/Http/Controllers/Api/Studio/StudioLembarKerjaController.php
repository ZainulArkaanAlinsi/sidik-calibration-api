<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Studio\LembarKerja\LembarKerjaStudio;
use App\Support\AlasanAksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Studio "Lembar kerja alat" — `/api/studio/lembar-kerja/*` (16 Des 2026). Gerbang di routes: `studio` +
 * `role:super_admin` (jalan SEBELUM binding). Profil diambil dari kode di URL, bukan route-model-binding:
 * kode tak dikenal = 404 seragam. Logika di `LembarKerjaStudio`; kontrak: docs/kontrak-api.md.
 */
class StudioLembarKerjaController extends Controller
{
    public const POLA_PROFIL = '[A-Za-z0-9_.\-]+';

    public function __construct(private readonly LembarKerjaStudio $studio) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->studio->daftar((int) $request->user()->organization_id)]);
    }

    public function show(Request $request, string $profil): JsonResponse
    {
        return response()->json(['data' => $this->studio->detail($request->user(), $this->cari($request, $profil))]);
    }

    public function simpan(Request $request, string $profil): JsonResponse
    {
        $p = $this->cari($request, $profil);
        $data = $request->validate([
            'perubahan' => ['present', 'array'],
            'catatan' => ['nullable', 'string', 'max:'.AlasanAksi::MAKS],
        ], ['perubahan.present' => 'Perubahan wajib dikirim (boleh kosong).', 'perubahan.array' => 'Perubahan harus berupa objek.']);

        // `perubahan` dibaca mentah dari body: kunci field memuat titik (`equipment.nama_alat`),
        // yang akan dibaca validator Laravel sebagai jalur bersarang.
        return response()->json(['data' => $this->studio->simpan($request->user(), $p, (array) $request->input('perubahan'), $data['catatan'] ?? null)]);
    }

    public function riwayat(Request $request, string $profil): JsonResponse
    {
        $p = $this->cari($request, $profil);

        return response()->json(['data' => $this->studio->riwayat((int) $request->user()->organization_id, $p)]);
    }

    public function kembalikan(Request $request, string $profil): JsonResponse
    {
        $p = $this->cari($request, $profil);

        if (! $request->has('versi')) {
            throw ValidationException::withMessages(['versi' => 'Versi wajib dikirim (null = kembali ke asli).']);
        }

        $data = $request->validate(['versi' => ['nullable', 'integer', 'min:1']]);

        return response()->json(['data' => $this->studio->kembalikan($request->user(), $p, isset($data['versi']) ? (int) $data['versi'] : null)]);
    }

    private function cari(Request $request, string $kode): CalibrationProfile
    {
        $profil = $this->studio->profil((int) $request->user()->organization_id, $kode);

        abort_if($profil === null, 404, 'Lembar kerja tidak ditemukan.');

        return $profil;
    }
}
