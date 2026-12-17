<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Services\LembarHitung\AktivasiLembar;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/studio/aktifkan-lembar` — gerbang paritas + aktivasi Lembar Hitung dari Studio
 * (logika sama dengan `studio:aktifkan-lembar`). Super admin, hanya lab pemanggil.
 * Bawaan dry-run (tidak menulis); `jalankan: true` menulis versi rumus.
 */
class AktifkanLembarController extends Controller
{
    public function __invoke(Request $request, AktivasiLembar $aktivasi): JsonResponse
    {
        $data = $request->validate([
            'kode_profil' => ['sometimes', 'string', 'max:120'],
            'mulai' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'matikan' => ['sometimes', 'boolean'],
            'jalankan' => ['sometimes', 'boolean'],
        ]);
        $pengguna = $request->user();

        if (! app()->runningInConsole()) {
            @set_time_limit(600);
        }

        $jalankan = (bool) ($data['jalankan'] ?? false);
        $hasil = $aktivasi->jalankan(
            (string) ($data['kode_profil'] ?? 'micrometer'),
            (int) $pengguna->organization_id,
            $pengguna,
            Carbon::parse($data['mulai'] ?? now()),
            (bool) ($data['matikan'] ?? false),
            $jalankan,
        );
        $kode = match (true) {
            $hasil['status'] !== 'ditolak' => 200,
            // Cek paritas yang gagal tetap 200: laporannya adalah jawabannya. Menulis yang gagal = 422.
            $hasil['kode'] === 'paritas_gagal' && ! $jalankan => 200,
            $hasil['kode'] === 'sudah_aktif' => 409,
            default => 422,
        };

        return response()->json([
            // `message`/`kode` di atas `data` supaya klien Studio memakai pola galat yang sama.
            'message' => $hasil['status'] === 'ditolak' ? $hasil['pesan'] : null,
            'kode' => $hasil['kode'],
            'data' => [
                'dry_run' => $hasil['status'] === 'dry_run',
                'ditulis' => $hasil['status'] === 'ditulis',
                'lolos' => $hasil['lolos'],
                'kode' => $hasil['kode'],
                'pesan' => $hasil['pesan'],
                'varian' => $hasil['varian'],
                'sesi' => $hasil['sesi'],
                'versi' => $hasil['versi'],
                'sesi_diadu' => $hasil['diadu'],
                'sesi_memakai_php' => $hasil['dilewati'],
                'log' => $hasil['baris'],
            ],
        ], $kode, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
