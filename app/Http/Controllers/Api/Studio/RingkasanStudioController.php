<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\PengajuanAkunPelanggan;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * `GET /api/studio/ringkasan` — semua angka lencana Beranda Studio dalam SATU request
 * (menggantikan 9 GET paralel `per_page=1`; tiap request di Render free = satu bootstrap Laravel
 * di 0,15 CPU). Hitungan memakai penyaring dasar yang SAMA dengan daftar masing-masing
 * (organisasi pemanggil, tanpa saringan lain), dan rute ada di grup `role:super_admin` seperti
 * daftar-daftar itu. Cache 30 detik per organisasi (store cache bawaan = `database` di produksi).
 * Satu hitungan gagal -> `null` untuk angka itu saja dan hasilnya TIDAK di-cache.
 */
class RingkasanStudioController extends Controller
{
    public const TTL_DETIK = 30;

    public static function kunciCache(int $organisasiId): string
    {
        return "studio.ringkasan.org.{$organisasiId}";
    }

    public function __invoke(Request $request, ParameterMetodeController $parameter): JsonResponse
    {
        $org = (int) $request->user()->organization_id;
        $kunci = self::kunciCache($org);

        $ada = Cache::get($kunci);

        if (is_array($ada)) {
            return $this->jawab($ada);
        }

        $gagal = false;
        $hitung = function (string $nama, Closure $ambil) use (&$gagal): ?int {
            try {
                return (int) $ambil();
            } catch (\Throwable $e) {
                $gagal = true;
                Log::warning('Ringkasan Studio: satu hitungan gagal.', ['hitungan' => $nama, 'galat' => $e->getMessage()]);

                return null;
            }
        };

        $data = [
            'akun_menunggu' => $hitung('akun_menunggu', fn () => User::query()
                ->where('organization_id', $org)
                ->where('status', User::STATUS_PENDING)
                ->where('role', '!=', User::ROLE_SUPER_ADMIN)
                ->count()),
            'pengajuan_akun' => $hitung('pengajuan_akun', fn () => PengajuanAkunPelanggan::query()
                ->where('organization_id', $org)
                ->siapDitinjau()
                ->count()),
            'penetapan_menunggu' => $hitung('penetapan_menunggu', fn () => $this->penetapanMenunggu($parameter)),
            'pengguna' => $hitung('pengguna', fn () => User::query()
                ->where('organization_id', $org)
                ->whereIn('role', User::roles())
                ->count()),
            'pelanggan' => $hitung('pelanggan', fn () => Customer::query()->where('organization_id', $org)->count()),
            'alat' => $hitung('alat', fn () => Equipment::query()->where('organization_id', $org)->count()),
            'kemampuan' => $hitung('kemampuan', fn () => CalibrationCapability::query()->milikOrganisasi($org)->count()),
            'sesi_disetujui' => $hitung('sesi_disetujui', fn () => CalibrationSession::query()
                ->where('organization_id', $org)->where('status', CalibrationSession::STATUS_DISETUJUI)->count()),
            'sesi_menunggu_approval' => $hitung('sesi_menunggu_approval', fn () => CalibrationSession::query()
                ->where('organization_id', $org)->where('status', CalibrationSession::STATUS_MENUNGGU_APPROVAL)->count()),
        ];

        if (! $gagal) {
            Cache::put($kunci, $data, self::TTL_DETIK);
        }

        return $this->jawab($data);
    }

    /** @param  array<string, int|null>  $data */
    private function jawab(array $data): JsonResponse
    {
        return response()->json(['data' => $data, 'meta' => ['cache_detik' => self::TTL_DETIK]]);
    }

    /** Sama dengan klien: jumlah penetapan berstatus `menunggu_tm` di daftar parameter metode. */
    private function penetapanMenunggu(ParameterMetodeController $parameter): int
    {
        $daftar = json_decode((string) $parameter->index()->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'] ?? [];
        $n = 0;

        foreach ($daftar as $p) {
            foreach ((array) ($p['penetapan'] ?? []) as $pen) {
                if (($pen['status'] ?? null) === 'menunggu_tm') {
                    $n++;
                }
            }
        }

        return $n;
    }
}
