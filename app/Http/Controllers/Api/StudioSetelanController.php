<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\AlasanAksi;
use App\Support\SetelanStudio;
use App\Support\TeksNotifikasi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengaturan yang bisa diubah dari Sidik Studio (11 Des 2026): kuota Gemini/OCR,
 * versi minimum aplikasi, dan teks notifikasi. Hanya `super_admin` + token `studio`
 * (grup rute). Tiap perubahan menulis `audit_logs` (`setelan_diubah`) dengan alasan
 * dan nilai sebelum/sesudah. Penyimpanan & urutan nilai: lihat `SetelanStudio`
 * dan `TeksNotifikasi`.
 */
class StudioSetelanController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $pengguna */
        $pengguna = $request->user();

        return response()->json(['data' => [
            'gemini' => $this->bentukGemini(),
            'versi' => [
                'lab' => SetelanStudio::versiAplikasi('lab'),
                'studio' => SetelanStudio::versiAplikasi(VersiAplikasiController::APLIKASI_STUDIO),
            ],
            'notifikasi' => $this->bentukNotifikasi($pengguna->organization),
        ]]);
    }

    /** `null` pada sebuah kunci = hapus override (kembali ke env). */
    public function gemini(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kuota_bulanan' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.SetelanStudio::GEMINI_BULANAN_MAKS],
            'kuota_harian' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.SetelanStudio::GEMINI_BULANAN_MAKS],
            'baca_ganda' => ['sometimes', 'nullable', 'boolean'],
            'pindai_semantik' => ['sometimes', 'nullable', 'boolean'],
            'pindai_baca_ulang' => ['sometimes', 'nullable', 'boolean'],
        ], [
            'kuota_bulanan.max' => 'Kuota bulanan Gemini maksimal '.SetelanStudio::GEMINI_BULANAN_MAKS.' (batas biaya).',
            'kuota_harian.max' => 'Kuota harian Gemini maksimal '.SetelanStudio::GEMINI_BULANAN_MAKS.' (batas biaya).',
        ]);
        $alasan = AlasanAksi::baca($request);

        $this->ubahPangkal($request, 'gemini', $alasan, function (array $setelan) use ($data): array {
            $g = is_array($setelan['gemini'] ?? null) ? $setelan['gemini'] : [];
            foreach ($data as $kunci => $nilai) {
                if ($nilai === null) {
                    unset($g[$kunci]);
                } elseif (in_array($kunci, SetelanStudio::GEMINI_ANGKA, true)) {
                    $g[$kunci] = (int) $nilai;
                } else {
                    $g[$kunci] = (bool) $nilai;
                }
            }
            $setelan['gemini'] = $g;

            // Harian saja (tanpa kolam bulanan) tidak punya batas bulanan = biaya tak terbatas.
            // Tolak keadaan itu: kuota harian > 0 wajib berpasangan dengan bulanan > 0.
            $harian = $g['kuota_harian'] ?? (int) config('services.gemini.kuota_harian', 0);
            $bulanan = $g['kuota_bulanan'] ?? (int) config('services.gemini.kuota_bulanan', 0);
            if ((int) $harian > 0 && (int) $bulanan <= 0) {
                throw ValidationException::withMessages([
                    'kuota_bulanan' => 'Isi kuota bulanan (maks '.SetelanStudio::GEMINI_BULANAN_MAKS.') bila kuota harian dipakai.',
                ]);
            }

            return $setelan;
        });

        return response()->json(['message' => 'Setelan Gemini disimpan.', 'data' => $this->bentukGemini()]);
    }

    public function versi(Request $request): JsonResponse
    {
        $data = $request->validate([
            'aplikasi' => ['required', 'in:lab,'.VersiAplikasiController::APLIKASI_STUDIO],
            'versi_minimum' => ['present', 'nullable', 'string', 'max:20', 'regex:/^\d+(\.\d+){0,3}$/'],
            'wajib_update' => ['required', 'boolean'],
        ], [
            'versi_minimum.regex' => 'Versi minimum harus berbentuk angka bertitik, mis. 1.0.600.',
        ]);
        $alasan = AlasanAksi::baca($request);

        $this->ubahPangkal($request, 'versi.'.$data['aplikasi'], $alasan, function (array $setelan) use ($data): array {
            $min = filled($data['versi_minimum'] ?? null) ? (string) $data['versi_minimum'] : null;
            $baru = ['versi_minimum' => $min, 'wajib_update' => (bool) $data['wajib_update']];

            if ($min === null && ! $baru['wajib_update']) {
                unset($setelan['versi'][$data['aplikasi']]);
                if (($setelan['versi'] ?? null) === []) {
                    unset($setelan['versi']);
                }
            } else {
                $setelan['versi'][$data['aplikasi']] = $baru;
            }

            return $setelan;
        });

        return response()->json([
            'message' => 'Setelan versi aplikasi disimpan.',
            'data' => [
                'lab' => SetelanStudio::versiAplikasi('lab'),
                'studio' => SetelanStudio::versiAplikasi(VersiAplikasiController::APLIKASI_STUDIO),
            ],
        ]);
    }

    /** Teks notifikasi satu kategori untuk lab pemanggil. Kosong/null = kembali ke teks bawaan. */
    public function notifikasi(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kategori' => ['required', 'string', 'in:'.implode(',', array_keys(TeksNotifikasi::KATALOG))],
            'judul' => ['present', 'nullable', 'string', 'max:'.TeksNotifikasi::MAKS_JUDUL],
            'isi' => ['present', 'nullable', 'string', 'max:'.TeksNotifikasi::MAKS_ISI],
        ]);
        $alasan = AlasanAksi::baca($request);

        /** @var User $pelaku */
        $pelaku = $request->user();

        DB::transaction(function () use ($pelaku, $data, $alasan): void {
            $org = Organization::whereKey($pelaku->organization_id)->lockForUpdate()->firstOrFail();
            $settings = $org->settings ?? [];
            $semua = is_array($settings[TeksNotifikasi::KUNCI] ?? null) ? $settings[TeksNotifikasi::KUNCI] : [];
            $lama = $semua[$data['kategori']] ?? null;

            $baru = array_filter([
                'judul' => filled($data['judul']) ? trim((string) $data['judul']) : null,
                'isi' => filled($data['isi']) ? trim((string) $data['isi']) : null,
            ], fn ($v) => $v !== null);

            if ($baru === []) {
                unset($semua[$data['kategori']]);
            } else {
                $semua[$data['kategori']] = $baru;
            }

            if ($semua === []) {
                unset($settings[TeksNotifikasi::KUNCI]);
            } else {
                $settings[TeksNotifikasi::KUNCI] = $semua;
            }

            if ($lama === ($baru === [] ? null : $baru)) {
                return;
            }

            Organization::tanpaAudit(fn () => $org->update(['settings' => $settings]));
            $this->catat($pelaku, $org, 'notifikasi.'.$data['kategori'], $lama, $baru === [] ? null : $baru, $alasan);
        });

        return response()->json([
            'message' => 'Teks notifikasi disimpan.',
            'data' => $this->bentukNotifikasi($pelaku->fresh()->organization),
        ]);
    }

    /**
     * Ubah `settings['setelan_studio']` organisasi pangkal. `$ubah` menerima isi lama dan
     * mengembalikan isi baru (boleh melempar ValidationException).
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $ubah
     */
    private function ubahPangkal(Request $request, string $bagian, string $alasan, callable $ubah): void
    {
        /** @var User $pelaku */
        $pelaku = $request->user();

        DB::transaction(function () use ($pelaku, $bagian, $alasan, $ubah): void {
            $pangkalId = SetelanStudio::pangkal()?->getKey() ?? $pelaku->organization_id;
            $pangkal = Organization::whereKey($pangkalId)->lockForUpdate()->firstOrFail();

            $settings = $pangkal->settings ?? [];
            $lama = is_array($settings[SetelanStudio::KUNCI] ?? null) ? $settings[SetelanStudio::KUNCI] : [];
            $baru = $ubah($lama);

            if ($baru === $lama) {
                return;
            }

            if ($baru === []) {
                unset($settings[SetelanStudio::KUNCI]);
            } else {
                $settings[SetelanStudio::KUNCI] = $baru;
            }

            Organization::tanpaAudit(fn () => $pangkal->update(['settings' => $settings]));
            $this->catat($pelaku, $pelaku->organization ?? $pangkal, $bagian, $lama, $baru, $alasan);
        });
    }

    /** @param  array<string, mixed>|null  $lama @param  array<string, mixed>|null  $baru */
    private function catat(User $pelaku, Organization $org, string $bagian, ?array $lama, ?array $baru, string $alasan): void
    {
        AuditLog::create([
            'organization_id' => $pelaku->organization_id,
            'entity_type' => $org->getTable(),
            'entity_id' => $org->getKey(),
            'action' => AuditLog::ACTION_SETELAN_DIUBAH,
            'old_data' => ['bagian' => $bagian, 'nilai' => $lama],
            'new_data' => ['bagian' => $bagian, 'nilai' => $baru, 'peran_pelaku' => $pelaku->role, 'alasan' => $alasan],
            'changed_by' => $pelaku->getKey(),
            'note' => AuditLog::catatan(sprintf('Setelan Studio %s diubah oleh %s. Alasan: %s', $bagian, $pelaku->role, $alasan)),
        ]);
    }

    /** @return array<string, mixed> */
    private function bentukGemini(): array
    {
        $baris = [];
        foreach (SetelanStudio::GEMINI_ENV as $kunci => $env) {
            $override = SetelanStudio::overrideGemini($kunci);
            $baris[$kunci] = [
                'env' => $env,
                'override' => $override,
                'nilai' => match ($kunci) {
                    'kuota_bulanan' => SetelanStudio::kuotaBulanan(),
                    'kuota_harian' => SetelanStudio::kuotaHarian(),
                    default => SetelanStudio::geminiNyala($kunci),
                },
                'sumber' => $override === null ? 'env' : 'studio',
            ];
        }

        return ['batas_bulanan_maks' => SetelanStudio::GEMINI_BULANAN_MAKS, 'setelan' => $baris];
    }

    /** @return list<array<string, mixed>> */
    private function bentukNotifikasi(?Organization $org): array
    {
        $override = TeksNotifikasi::overrideDari($org);

        return array_map(fn (string $kategori): array => [
            'kategori' => $kategori,
            'variabel' => TeksNotifikasi::variabel($kategori),
            'judul' => $override[$kategori]['judul'] ?? null,
            'isi' => $override[$kategori]['isi'] ?? null,
        ], array_keys(TeksNotifikasi::KATALOG));
    }
}
