<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\WorkbookMaster;
use App\Services\Studio\AkunStudio;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Kerja bareng di satu workbook (15 Des 2026). Semua orang menulis ke SATU draf;
 * master aktif tidak tersentuh sampai super admin mengesahkan lewat jalur impor
 * yang sudah ada. Klien memanggil `sinkron` berkala (belum ada realtime di produksi).
 */
class StudioBarengController extends Controller
{
    private const TABEL = 'studio_sel_draf';

    /** Detik sebelum orang yang berhenti menyinkron dianggap pergi. */
    private const HADIR_DETIK = 15;

    public function sinkron(Request $request, WorkbookMaster $workbook): JsonResponse
    {
        WorkbookController::pastikanDiStudio($request, $workbook);

        $data = $request->validate([
            'sejak' => ['sometimes', 'integer', 'min:0'],
            'aktif' => ['sometimes', 'nullable', 'array'],
            'aktif.lembar' => ['required_with:aktif', 'string', 'max:100'],
            'aktif.sel' => ['required_with:aktif', 'string', 'regex:/^[A-Z]{1,3}[0-9]{1,7}$/'],
            'ubah' => ['sometimes', 'array', 'max:200'],
            'ubah.*.lembar' => ['required', 'string', 'max:100'],
            'ubah.*.sel' => ['required', 'string', 'regex:/^[A-Z]{1,3}[0-9]{1,7}$/'],
            'ubah.*.isi' => ['present', 'nullable', 'string', 'max:2000'],
            // Revisi terakhir sel itu yang dilihat klien sebelum mengubahnya (0 = belum ada).
            'ubah.*.dasar' => ['required', 'integer', 'min:0'],
        ]);

        // Versi yang sudah diganti tidak dibaca lagi: tulisan ke situ akan hilang diam-diam.
        if (($data['ubah'] ?? []) !== [] && $workbook->digantikan_oleh_id !== null) {
            return $this->versiBaru();
        }

        $user = $request->user();
        $bentrok = [];

        if (($data['ubah'] ?? []) !== []) {
            // Kunci baris workbook: dua orang di sel yang sama tidak bisa sama-sama lolos.
            DB::transaction(function () use ($data, $workbook, $user, &$bentrok): void {
                $kini = WorkbookMaster::query()->whereKey($workbook->id)->lockForUpdate()->first();
                abort_if($kini?->digantikan_oleh_id !== null, $this->versiBaru());

                foreach ($data['ubah'] as $u) {
                    $terakhir = $this->draf($workbook)
                        ->join('users', 'users.id', '=', self::TABEL.'.user_id')
                        ->where('lembar', $u['lembar'])->where('sel', $u['sel'])
                        ->orderByDesc(self::TABEL.'.id')
                        ->first([self::TABEL.'.id', 'user_id', 'isi', 'users.name']);

                    if ($terakhir !== null && $terakhir->id > $u['dasar'] && (int) $terakhir->user_id !== $user->id) {
                        // Nilai yang menang ikut dikirim: klien bisa sudah melewati revisinya.
                        $bentrok[] = [
                            'lembar' => $u['lembar'], 'sel' => $u['sel'], 'rev' => (int) $terakhir->id, 'isi' => $terakhir->isi,
                            'oleh' => ['id' => (int) $terakhir->user_id, 'nama' => $terakhir->name],
                        ];

                        continue;
                    }

                    DB::table(self::TABEL)->insert([
                        'organization_id' => $workbook->organization_id,
                        'workbook_master_id' => $workbook->id,
                        'user_id' => $user->id,
                        'lembar' => $u['lembar'],
                        'sel' => $u['sel'],
                        'isi' => $u['isi'],
                        'dibuat_pada' => now(),
                    ]);
                }
            });
        }

        $baris = $this->draf($workbook)
            ->join('users', 'users.id', '=', self::TABEL.'.user_id')
            ->where(self::TABEL.'.id', '>', $data['sejak'] ?? 0)
            ->orderBy(self::TABEL.'.id')
            ->limit(2000)
            ->get([self::TABEL.'.id', 'lembar', 'sel', 'isi', 'user_id', 'users.name']);

        return response()->json(['data' => [
            'rev' => (int) ($baris->last()->id ?? $data['sejak'] ?? 0),
            'sel' => $baris->map(fn ($b) => [
                'rev' => (int) $b->id,
                'lembar' => $b->lembar,
                'sel' => $b->sel,
                'isi' => $b->isi,
                'oleh' => ['id' => (int) $b->user_id, 'nama' => $b->name],
            ])->values(),
            'bentrok' => $bentrok,
            'saya' => (int) $user->id,
            'hadir' => $this->hadir($workbook->id, $user->id, $user->name, $data['aktif'] ?? null),
        ]]);
    }

    /** Super admin menutup draf sampai `sampai` (sesudah disahkan, atau dibuang). */
    public function selesai(Request $request, WorkbookMaster $workbook): JsonResponse
    {
        WorkbookController::pastikanDiStudio($request, $workbook);
        abort_unless(AkunStudio::cocok($request->user()), 403, 'Hanya super admin yang menutup draf.');

        $data = $request->validate([
            'sampai' => ['required', 'integer', 'min:0'],
            // Versi baru hasil pengesahan: perubahan sesudah `sampai` dipindahkan ke sana.
            'ke' => ['sometimes', 'nullable', 'integer'],
        ]);

        $baru = isset($data['ke']) ? WorkbookMaster::query()->whereKey($data['ke'])
            ->where('organization_id', $workbook->organization_id)
            ->where('kunci_jenis', $workbook->kunci_jenis)
            ->whereNull('digantikan_oleh_id')
            ->first() : null;
        abort_if(isset($data['ke']) && ($baru === null || $baru->id === $workbook->id), 422, 'Versi tujuan tidak sah.');

        [$jumlah, $dipindah] = DB::transaction(function () use ($data, $request, $workbook, $baru): array {
            WorkbookMaster::query()->whereKey($workbook->id)->lockForUpdate()->first();

            $jumlah = $this->draf($workbook)->where('id', '<=', $data['sampai'])->update([
                'selesai_pada' => now(),
                'selesai_oleh' => $request->user()->id,
            ]);

            return [$jumlah, $baru === null ? 0 : $this->draf($workbook)->update(['workbook_master_id' => $baru->id])];
        });

        return response()->json(['data' => ['ditutup' => $jumlah, 'dipindah' => $dipindah]]);
    }

    private function versiBaru(): JsonResponse
    {
        return response()->json([
            'kode' => 'versi_baru',
            'message' => 'Sudah ada versi baru. Tutup berkas ini lalu buka lagi.',
        ], 409);
    }

    private function draf(WorkbookMaster $workbook): Builder
    {
        return DB::table(self::TABEL)
            ->where(self::TABEL.'.organization_id', $workbook->organization_id)
            ->where('workbook_master_id', $workbook->id)
            ->whereNull('selesai_pada');
    }

    /**
     * Siapa sedang di workbook ini. Disimpan di cache: balapan paling buruk
     * menghilangkan satu nama sampai sinkron berikutnya.
     *
     * @param  array{lembar: string, sel: string}|null  $aktif
     * @return list<array{id: int, nama: string, lembar: ?string, sel: ?string}>
     */
    private function hadir(int $workbook, int $userId, string $nama, ?array $aktif): array
    {
        $kunci = "studio:hadir:{$workbook}";
        $batas = now()->getTimestamp() - self::HADIR_DETIK;

        $daftar = array_filter((array) Cache::get($kunci, []), fn (array $o) => $o['pada'] > $batas);
        $daftar[$userId] = [
            'id' => $userId,
            'nama' => $nama,
            'lembar' => $aktif['lembar'] ?? null,
            'sel' => $aktif['sel'] ?? null,
            'pada' => now()->getTimestamp(),
        ];
        Cache::put($kunci, $daftar, self::HADIR_DETIK * 2);

        return array_values(array_map(fn (array $o) => array_diff_key($o, ['pada' => true]), $daftar));
    }
}
