<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\StandardRequest;
use App\Http\Resources\StandardResource;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Standard;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\StandarProfilTertaut;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Studio: GANTI standar (11 Des 2026) — `POST /api/studio/standards/{standard}/ganti`.
 *
 * Standar lama dikalibrasi ulang / diganti unit fisiknya: baris BARU dibuat dari
 * isian baru (kolom yang tidak dikirim disalin dari yang lama), semua alat yang
 * menautkan standar lama (tabel `standar_profil` maupun daftar bawaan profil)
 * dipindah ke yang baru dengan label, urutan, dan `hanya_cetak` yang sama, lalu
 * yang lama dipensiunkan (hapus-lunak, bisa dipulihkan).
 *
 * Riwayat TIDAK berubah: sesi dan sertifikat lama menunjuk `standard_id` yang
 * lama (relasinya `withTrashed`), angka ketidakpastian beku di sesi, dan snapshot
 * sertifikat terbit tidak dibangun ulang. Hanya lembar kerja & sesi BARU yang
 * memakai standar baru. Tidak menyentuh rumus.
 *
 * Gerbang: `studio` + `role:super_admin` (di routes). Standar lab lain → 404.
 */
class StudioStandarGantiController extends Controller
{
    public function __construct(
        private readonly CalibrationProfileRegistry $registry,
        private readonly StandarProfilTertaut $tertaut,
    ) {}

    public function ganti(StandardRequest $request, Standard $standard): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $standard);

        $meta = $request->validate([
            'alasan' => ['required', 'string', 'min:10', 'max:'.AlasanAksi::MAKS],
            'pensiunkan_lama' => ['sometimes', 'boolean'],
        ], ['alasan.min' => 'Alasan minimal 10 karakter.']);

        $pensiun = (bool) ($meta['pensiunkan_lama'] ?? true);
        $user = $request->user();
        $org = (int) $user->organization_id;
        $alasan = $meta['alasan'];

        $baru = DB::transaction(function () use ($request, $standard, $pensiun, $user, $org, $alasan) {
            // Serialkan dengan PUT alat-standar bersamaan (kunci yang sama dengan `tetapkan`).
            Organization::query()->whereKey($org)->lockForUpdate()->first();

            $isi = $standard->replicate();
            $isi->fill($request->validated());
            $thermohygroBaru = $isi->parameter_kondisi !== null;

            // Yang lama tetap aktif: serial yang sama (termasuk yang disalin dari yang lama)
            // akan membuat dua standar aktif ber-serial sama. Yang dipensiunkan tidak bentrok.
            if (! $pensiun && $isi->serial_number !== null && Standard::query()
                ->where('organization_id', $org)
                ->where('serial_number', $isi->serial_number)
                ->exists()) {
                abort(response()->json([
                    'message' => 'Nomor seri sudah dipakai standar aktif lain; ganti nomor seri atau pensiunkan standar lama.',
                    'kode' => 'serial_bentrok',
                ], 422));
            }

            // Profil yang memuat standar lama, dihitung SEBELUM yang lama dipensiunkan.
            $profil = [];
            foreach ($this->registry->semua() as $p) {
                $lihat = $this->tertaut->lihat($p, $org);

                if (collect($lihat['standar'])->contains(fn (array $s): bool => $s['standard_id'] === $standard->id)) {
                    $profil[] = [$p, $lihat['standar']];
                }
            }

            if ($thermohygroBaru && $profil !== []) {
                abort(response()->json([
                    'message' => 'Standar ini tertaut ke alat; thermohygro (parameter kondisi) bukan standar acuan alat.',
                    'kode' => 'standar_bukan_acuan',
                ], 422));
            }

            if ($pensiun) {
                $standard->delete();
            }

            $isi->save();

            foreach ($profil as [$p, $daftar]) {
                $this->tertaut->tetapkan($user, $p, array_map(static fn (array $s): array => [
                    'standard_id' => $s['standard_id'] === $standard->id ? $isi->id : $s['standard_id'],
                    'label_cetak' => $s['label_cetak'],
                    'urutan' => $s['urutan'],
                    'hanya_cetak' => (bool) $s['hanya_cetak'],
                ], $daftar), 'Ganti standar #'.$standard->id.' dengan #'.$isi->id.': '.$alasan);
            }

            AuditLog::create([
                'organization_id' => $org,
                'entity_type' => 'standards',
                'entity_id' => $standard->id,
                'action' => AuditLog::ACTION_DIUBAH,
                'old_data' => ['standard_id' => $standard->id, 'nama' => $standard->nama, 'no_sertifikat' => $standard->no_sertifikat, 'berlaku_sampai' => $standard->berlaku_sampai?->toDateString()],
                'new_data' => ['diganti_oleh' => $isi->id, 'dipensiunkan' => $pensiun, 'profil_dipindah' => array_map(static fn (array $x): string => $x[0]->kode(), $profil)],
                'changed_by' => $user->id,
                'note' => $alasan,
            ]);

            return [$isi, array_map(static fn (array $x): string => $x[0]->kode(), $profil)];
        });

        return response()->json([
            'data' => [
                'baru' => new StandardResource($baru[0]->fresh()),
                'lama_id' => $standard->id,
                'lama_dipensiunkan' => $pensiun,
                'profil_dipindah' => $baru[1],
            ],
        ], 201);
    }
}
