<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FormulaVersionResource;
use App\Models\AuditLog;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Rumus kalibrasi berversi untuk Sidik Studio (11 Des 2026). MEMAKAI ULANG
 * `FormulaController` lab (daftar, riwayat, buat versi, ubah status) — tidak ada
 * kode hitung yang disentuh. Yang ditambahkan khusus Studio:
 *
 *  - versi baru lahir `draft` kecuali klien mengirim `langsung_aktif: true` (15 Des 2026,
 *    keputusan pemilik: satu orang menyimpan = berlaku; `setujui` lama tetap berfungsi);
 *  - `simulasi`: uji-kering aktivasi (bentrok rentang, versi yang akan ditutup, berapa
 *    hasil hitung memakai versi berlaku). Tidak menulis apa pun;
 *  - `setujui`: aktifkan draf + tutup rentang versi berlaku sebelumnya (satu transaksi,
 *    pola yang sama dengan `FormulaController::storeVersion`);
 *  - `pulihkan` (rollback): salin versi lama jadi DRAF baru. Versi aktif/lama tidak
 *    pernah disunting;
 *  - tiap perubahan menulis `audit_logs` `rumus_diubah` dengan alasan.
 */
class StudioRumusController extends Controller
{
    public function __construct(private readonly FormulaController $lab) {}

    public function index(Request $request): JsonResponse
    {
        return $this->lab->index($request);
    }

    public function versions(Request $request, Formula $formula): JsonResponse
    {
        return $this->lab->versions($request, $formula);
    }

    public function store(Request $request, Formula $formula): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $formula);
        $alasan = AlasanAksi::baca($request);
        $langsung = $request->boolean('langsung_aktif');
        $request->merge(['langsung_aktif' => $langsung]);

        $res = $this->lab->storeVersion($request, $formula);

        if ($res->getStatusCode() === 201) {
            $versi = FormulaVersion::findOrFail($res->getData(true)['data']['id']);
            $this->catat($request, $versi, $langsung ? 'buat_aktif' : 'buat_draf', null, $this->ringkas($versi), $alasan);
        }

        return $res;
    }

    /** Ubah catatan atau arsipkan (versi yang sudah dipakai ditolak oleh controller lab). */
    public function update(Request $request, FormulaVersion $formulaVersion): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $formulaVersion);
        $alasan = AlasanAksi::baca($request);

        // Aktivasi hanya lewat `setujui`: jalur lab menolak rentang bentrok tanpa menutup versi lama.
        if ($request->input('status') === FormulaVersion::STATUS_AKTIF) {
            return response()->json([
                'message' => 'Aktifkan versi lewat "setujui" (setelah simulasi), bukan lewat ubah status.',
            ], 422);
        }

        $lama = $this->ringkas($formulaVersion);
        $res = $this->lab->updateVersion($request, $formulaVersion);

        if ($res->getStatusCode() === 200) {
            $this->catat($request, $formulaVersion->fresh(), 'ubah', $lama, $this->ringkas($formulaVersion->fresh()), $alasan);
        }

        return $res;
    }

    /** Uji-kering aktivasi draf. Tidak menulis apa pun. */
    public function simulasi(Request $request, FormulaVersion $formulaVersion): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $formulaVersion);

        $berlaku = $this->versiBerlaku($formulaVersion);
        $bayangan = $formulaVersion->replicate();
        $bayangan->status = FormulaVersion::STATUS_AKTIF;
        $dapatDiaktifkan = $formulaVersion->status === FormulaVersion::STATUS_DRAFT;
        $pesan = $dapatDiaktifkan ? null : 'Hanya versi berstatus draft yang bisa disetujui.';

        // Versi berlaku yang akan ditutup tidak dihitung bentrok.
        $akanDitutup = $berlaku !== null
            && $formulaVersion->effective_from !== null
            && $berlaku->effective_from < $formulaVersion->effective_from;
        if ($dapatDiaktifkan && ! $akanDitutup) {
            $pesan = $bayangan->pesanBentrok();
        }

        return response()->json(['data' => [
            'dapat_disetujui' => $dapatDiaktifkan && $pesan === null,
            'pesan' => $pesan,
            'versi_berlaku_sekarang' => $berlaku ? new FormulaVersionResource($berlaku) : null,
            'rentang_berlaku_ditutup_pada' => $akanDitutup
                ? $formulaVersion->effective_from->copy()->subDay()->toDateString() : null,
            'hasil_hitung_memakai_versi_berlaku' => $berlaku?->jumlahHasilHitung() ?? 0,
            'catatan' => 'Rumus tetap dihitung program (sumber "kode"); versi ini hanya mencatat parameter. '
                .'Simulasi ini memeriksa garis waktu versi, bukan menghitung ulang sesi.',
        ]]);
    }

    public function setujui(Request $request, FormulaVersion $formulaVersion): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $formulaVersion);
        $alasan = AlasanAksi::baca($request);

        if ($formulaVersion->status !== FormulaVersion::STATUS_DRAFT) {
            return response()->json(['message' => 'Hanya versi berstatus draft yang bisa disetujui.'], 422);
        }

        $lama = $this->ringkas($formulaVersion);

        try {
            DB::transaction(function () use ($formulaVersion): void {
                $sebelumnya = $formulaVersion->formula->versions()
                    ->where('status', FormulaVersion::STATUS_AKTIF)
                    ->whereNull('effective_until')
                    ->whereKeyNot($formulaVersion->getKey())
                    ->orderByDesc('effective_from')
                    ->lockForUpdate()
                    ->first();

                if ($sebelumnya !== null && $sebelumnya->effective_from < $formulaVersion->effective_from) {
                    $sebelumnya->update([
                        'effective_until' => $formulaVersion->effective_from->copy()->subDay()->toDateString(),
                    ]);
                }

                $formulaVersion->status = FormulaVersion::STATUS_AKTIF;
                if (($pesan = $formulaVersion->pesanBentrok()) !== null) {
                    // Melempar = transaksi dibatalkan (versi lama yang ditutup ikut kembali).
                    throw new \DomainException($pesan);
                }
                $formulaVersion->save();
            });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $baru = $formulaVersion->fresh();
        $this->catat($request, $baru, 'setujui', $lama, $this->ringkas($baru), $alasan);

        return response()->json(['data' => new FormulaVersionResource($baru->load('pembuat'))]);
    }

    /** Rollback: salin versi lama jadi draf baru (tidak ada yang disunting). */
    public function pulihkan(Request $request, FormulaVersion $formulaVersion): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $formulaVersion);
        $request->validate(['berlaku_dari' => ['required', 'date']]);
        $alasan = AlasanAksi::baca($request);

        $request->merge([
            'sumber' => $formulaVersion->sumber,
            'parameter' => $formulaVersion->parameter,
            'ekspresi' => $formulaVersion->ekspresi,
            'catatan' => mb_substr('Pulihkan dari versi '.$formulaVersion->nomor_versi
                .($formulaVersion->catatan ? ': '.$formulaVersion->catatan : ''), 0, 2000),
            'langsung_aktif' => $request->boolean('langsung_aktif'),
        ]);

        $res = $this->lab->storeVersion($request, $formulaVersion->formula);

        if ($res->getStatusCode() === 201) {
            $baru = FormulaVersion::findOrFail($res->getData(true)['data']['id']);
            $this->catat($request, $baru, 'pulihkan', ['dari_versi' => $formulaVersion->nomor_versi], $this->ringkas($baru), $alasan);
        }

        return $res;
    }

    private function versiBerlaku(FormulaVersion $versi): ?FormulaVersion
    {
        return $versi->formula->versions()
            ->where('status', FormulaVersion::STATUS_AKTIF)
            ->whereNull('effective_until')
            ->whereKeyNot($versi->getKey())
            ->orderByDesc('effective_from')
            ->first();
    }

    /** @return array<string, mixed> */
    private function ringkas(FormulaVersion $v): array
    {
        return [
            'nomor_versi' => $v->nomor_versi,
            'status' => $v->status,
            'berlaku_dari' => $v->effective_from?->toDateString(),
            'berlaku_sampai' => $v->effective_until?->toDateString(),
        ];
    }

    /** @param  array<string, mixed>|null  $lama @param  array<string, mixed>  $baru */
    private function catat(Request $request, FormulaVersion $versi, string $aksi, ?array $lama, array $baru, string $alasan): void
    {
        /** @var User $pelaku */
        $pelaku = $request->user();

        AuditLog::create([
            'organization_id' => $versi->organization_id,
            'entity_type' => $versi->getTable(),
            'entity_id' => $versi->getKey(),
            'action' => AuditLog::ACTION_RUMUS_DIUBAH,
            'old_data' => $lama,
            'new_data' => $baru + ['aksi' => $aksi, 'peran_pelaku' => $pelaku->role, 'alasan' => $alasan],
            'changed_by' => $pelaku->getKey(),
            'note' => AuditLog::catatan(sprintf('Rumus versi %d: %s oleh %s. Alasan: %s', $versi->nomor_versi, $aksi, $pelaku->role, $alasan)),
        ]);
    }
}
