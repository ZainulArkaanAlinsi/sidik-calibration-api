<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Services\Simulasi\PembersihSimulasi;
use App\Services\Simulasi\PenyiapSimulasi;
use App\Services\Simulasi\SimulasiSibuk;
use App\Support\Simulasi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Simulasi produksi (keputusan pemilik 5 Des 2026). Rutenya hanya hidup bila
 * `SIMULASI_TOKEN` terisi dan header `X-Simulasi-Token` cocok — lihat
 * `App\Http\Middleware\PintuSimulasi`.
 */
class SimulasiController extends Controller
{
    public function siapkan(Request $request, PenyiapSimulasi $penyiap): JsonResponse
    {
        $bawaan = (array) config('simulasi.bawaan');

        $data = $request->validate([
            'tahap' => ['required', 'string', Rule::in(PenyiapSimulasi::TAHAP)],
            'potongan' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'atur_ulang_sandi' => ['sometimes', 'boolean'],
            'super_admin' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'admin' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'teknisi' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'pelanggan' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'alat' => ['sometimes', 'integer', 'min:1', 'max:20000'],
            'sesi' => ['sometimes', 'integer', 'min:0', 'max:5000'],
            // Tahap alur: paksa jalankan ulang profil yang sudah pernah gagal (selain
            // yang belum pernah dicoba), dan/atau batasi ke satu kode profil. Tanpa ini
            // profil yang pernah gagal selalu di-skip (pernahGagal dari audit append-only).
            'ulangi_gagal' => ['sometimes', 'boolean'],
            // Tanpa filter, `ulangi_gagal` selalu mengambil profil gagal pertama lagi dan antreannya
            // tidak pernah maju (13 Des 2026: 200 panggilan, profil yang sama). Ulangi per profil.
            'profil' => ['required_if_accepted:ulangi_gagal', 'nullable', 'string', 'max:64'],
        ]);

        $jumlah = [];

        foreach (array_keys($bawaan) as $kunci) {
            $jumlah[$kunci] = (int) ($data[$kunci] ?? $bawaan[$kunci]);
        }

        $tahap = $data['tahap'];
        $potongan = (int) ($data['potongan'] ?? config("simulasi.potongan.{$tahap}", 100));

        try {
            $hasil = $penyiap->jalankan(
                $tahap,
                $jumlah,
                $potongan,
                (bool) ($data['atur_ulang_sandi'] ?? false),
                (bool) ($data['ulangi_gagal'] ?? false),
                $data['profil'] ?? null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (Throwable $e) {
            // Rute ini hanya hidup untuk pemanggil ber-token simulasi (PintuSimulasi), jadi galat
            // aslinya boleh dikembalikan: produksi menyembunyikannya di balik "Server Error".
            report($e);

            return response()->json([
                'message' => Str::limit($e->getMessage(), 600),
                'kode' => 'simulasi_galat',
                'tahap' => $tahap,
                'jenis' => $e::class,
                'lokasi' => basename($e->getFile()).':'.$e->getLine(),
            ], 500);
        }

        return response()->json(['data' => $hasil]);
    }

    public function bersihkan(Request $request, PembersihSimulasi $pembersih): JsonResponse
    {
        try {
            return response()->json(['data' => $pembersih->jalankan($request->boolean('kosongan'))]);
        } catch (SimulasiSibuk $e) {
            return response()->json(['message' => $e->getMessage(), 'kode' => 'simulasi_sibuk'], 409);
        }
    }

    public function status(PenyiapSimulasi $penyiap): JsonResponse
    {
        $org = Simulasi::organisasi();

        if ($org === null) {
            return response()->json(['data' => ['organisasi' => null]]);
        }

        $id = (int) $org->getKey();

        return response()->json(['data' => [
            'organisasi' => $id,
            'akun_aktif' => $penyiap->ringkasanAkun($id),
            'pelanggan' => DB::table('customers')->where('organization_id', $id)->count(),
            'alat' => DB::table('equipments')->where('organization_id', $id)->count(),
            'sesi' => CalibrationSession::withTrashed()->where('organization_id', $id)
                ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n),
            'sertifikat' => Certificate::query()->where('organization_id', $id)
                ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n),
            // Laporan alur per profil (keadaan + pesan percobaan terakhir). Baca saja.
            'alur' => $penyiap->laporanAlur($org),
        ]]);
    }
}
