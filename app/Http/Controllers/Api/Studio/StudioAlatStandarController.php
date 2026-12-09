<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Models\Standard;
use App\Models\StandarProfil;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\StandarProfilTertaut;
use App\Support\AlasanAksi;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio: standar acuan PER ALAT sebagai data — `/api/studio/alat-standar/*`
 * (keputusan pemilik 9 Des 2026). Satu standar fisik boleh tertaut ke banyak
 * profil alat (N:N). Berlaku langsung untuk lembar kerja BARU; sesi yang sudah
 * tersimpan dan sertifikat terbit tidak berubah. Aturannya di `StandarProfilTertaut`.
 *
 * Gerbang: `studio` + `role:super_admin` (di routes). Standar lab lain → 404.
 */
class StudioAlatStandarController extends Controller
{
    public function __construct(
        private readonly CalibrationProfileRegistry $registry,
        private readonly StandarProfilTertaut $tertaut,
    ) {}

    /** `GET alat-standar` — profil alat + jumlah standar tertaut + kode paket acuan. */
    public function index(Request $request): JsonResponse
    {
        $org = (int) $request->user()->organization_id;
        $baris = StandarProfil::query()->where('organization_id', $org)->selectRaw('kode_profil, count(*) as n')->groupBy('kode_profil')->pluck('n', 'kode_profil');

        $data = collect($this->registry->semua())->map(function (CalibrationProfile $p) use ($org, $baris): array {
            $tabel = (int) ($baris[$p->kode()] ?? 0);

            return [
                'kode' => $p->kode(),
                'nama' => $p->namaAlatKemampuan(),
                'kode_paket_acuan' => $p->skemaAcuan() === null ? null : $p->kodePaketAcuan(),
                'sumber' => $tabel > 0 ? 'tabel' : 'bawaan',
                'jumlah_standar' => $tabel > 0 ? $tabel : count($this->tertaut->lihat($p, $org)['standar']),
            ];
        })->values()->all();

        return $this->json(['data' => $data]);
    }

    /** `GET alat-standar/{kode}` — identitas lengkap standar tertaut + versi aktif paket acuannya. */
    public function show(Request $request, string $kode): JsonResponse
    {
        return $this->json(['data' => $this->bentuk($request, $this->profil($kode))]);
    }

    /** `PUT alat-standar/{kode}/standar` — tetapkan daftar tertaut (menggantikan seluruhnya; kosong = bawaan profil). */
    public function tetapkan(Request $request, string $kode): JsonResponse
    {
        $profil = $this->profil($kode);
        $org = (int) $request->user()->organization_id;

        $data = $request->validate([
            'standar' => ['present', 'array', 'max:50'],
            'standar.*.standard_id' => ['required', 'integer', 'distinct'],
            'standar.*.label_cetak' => ['nullable', 'string', 'max:255'],
            'standar.*.urutan' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'standar.*.hanya_cetak' => ['sometimes', 'boolean'],
            'alasan' => ['required', 'string', 'min:10', 'max:'.AlasanAksi::MAKS],
        ], ['alasan.min' => 'Alasan minimal 10 karakter.']);

        $ids = array_map(static fn (array $d): int => (int) $d['standard_id'], $data['standar']);
        $ada = Standard::query()->where('organization_id', $org)->whereIn('id', $ids)->get(['id', 'parameter_kondisi'])->keyBy('id');

        // Standar lab lain / terhapus tidak diakui ada (404, bukan 422).
        abort_if(count($ada) !== count($ids), 404, 'Standar tidak ditemukan.');

        foreach ($ada as $s) {
            if ($s->parameter_kondisi !== null) {
                return $this->json([
                    'message' => 'Thermohygro (standar kondisi lingkungan) punya bagiannya sendiri di lembar; bukan standar acuan alat.',
                    'kode' => 'standar_bukan_acuan',
                    'rincian' => ['standard_id' => $s->id],
                ], 422);
            }
        }

        try {
            $this->tertaut->tetapkan($request->user(), $profil, $data['standar'], $data['alasan']);
        } catch (UniqueConstraintViolationException) {
            return $this->json([
                'message' => 'Daftar standar alat ini baru saja diubah di tempat lain; muat ulang lalu simpan lagi.',
                'kode' => 'bentrok_simpan',
            ], 409);
        }

        return $this->json(['data' => $this->bentuk($request, $profil)]);
    }

    private function profil(string $kode): CalibrationProfile
    {
        $profil = $this->registry->untukKode($kode);
        abort_if($profil === null, 404, 'Profil alat tidak ditemukan.');

        return $profil;
    }

    /** @return array<string, mixed> */
    private function bentuk(Request $request, CalibrationProfile $profil): array
    {
        $org = (int) $request->user()->organization_id;
        $paket = $profil->skemaAcuan() === null ? null : PaketAcuan::query()
            ->where('organization_id', $org)
            ->where('kode_profil', $profil->kodePaketAcuan())
            ->first();
        $aktif = $paket === null ? null : PaketAcuanVersi::query()
            ->where('paket_acuan_id', $paket->id)
            ->where('jenis', PaketAcuanVersi::JENIS_DATA)
            ->where('status', PaketAcuanVersi::STATUS_AKTIF)
            ->orderByDesc('berlaku_mulai')
            ->orderByDesc('nomor_versi')
            ->first();

        return [
            'kode' => $profil->kode(),
            'nama' => $profil->namaAlatKemampuan(),
            'kode_paket_acuan' => $profil->skemaAcuan() === null ? null : $profil->kodePaketAcuan(),
            'paket_acuan' => $paket === null ? null : [
                'id' => $paket->id,
                'versi_aktif_id' => $aktif?->id,
                'nomor_versi_aktif' => $aktif?->nomor_versi,
            ],
            ...$this->tertaut->lihat($profil, $org),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
