<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\Hitung\PagarMemori;
use App\Services\Studio\Workbook\GagalBacaWorkbook;
use App\Services\Studio\Workbook\PembacaXlsmWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/**
 * `POST /api/studio/excel/buka-terkunci` (multipart `berkas`, `sandi_berkas`) — membuka .xlsx/.xlsm
 * bersandi untuk browser (keputusan pemilik 16 Des 2026).
 *
 * Berkas didekripsi di server dengan `sandi_berkas` lalu byte POLOS dikembalikan
 * (`Cache-Control: no-store`). Tidak ada yang disimpan: berkas unggahan dan hasil dekripsi hidup
 * di temp privat yang dihapus di `finally`. Sandi dipakai sekali; tidak dilog, tidak disimpan,
 * tidak dikembalikan, tidak muncul di pesan galat. Batas ukuran = `studio.impor.maks_kb`.
 *
 * Berkas yang tidak bersandi dikembalikan apa adanya. Galat 422: `sandi_berkas_wajib`,
 * `sandi_berkas_salah`, `berkas_bukan_ooxml`, `berkas_rusak`, `profil_enkripsi_ditolak`.
 */
class BukaExcelTerkunciController extends Controller
{
    public function __invoke(Request $request, PembacaXlsmWorkbook $pembaca): Response|JsonResponse
    {
        $maks = (int) config('studio.impor.maks_kb', 30720);
        $data = $request->validate([
            'berkas' => ['required', 'file', "max:{$maks}"],
            'sandi_berkas' => ['sometimes', 'nullable', 'string', 'max:256'],
        ], [
            'berkas.required' => 'Berkas Excel wajib diunggah.',
            'berkas.file' => 'Berkas gagal diunggah (rusak atau melebihi batas server).',
            'berkas.max' => 'Berkas maksimal '.intdiv($maks, 1024).' MB.',
        ]);

        /** @var UploadedFile $berkas */
        $berkas = $request->file('berkas');
        $sandi = (string) ($data['sandi_berkas'] ?? '');

        $memoriAsal = (string) ini_get('memory_limit');

        try {
            $this->pagarProses((string) config('studio.impor.memori', '448M'), (int) config('studio.impor.batas_detik', 120));

            $byte = $pembaca->denganTempPrivat(function (string $dir) use ($pembaca, $berkas, $sandi): string|JsonResponse {
                $jalur = $dir.DIRECTORY_SEPARATOR.'masuk.bin';
                $berkas->move($dir, 'masuk.bin');

                if ($sandi === '' && PembacaXlsmWorkbook::bersandi($jalur)) {
                    return $this->galat('sandi_berkas_wajib', 'Berkas ini bersandi. Isi sandi berkasnya.');
                }

                return $pembaca->denganZipPolos($jalur, $sandi, static function (string $zip): string {
                    $isi = file_get_contents($zip);

                    if ($isi === false) {
                        throw new GagalBacaWorkbook(GagalBacaWorkbook::GAGAL_MUAT, 'Berkas hasil dekripsi tidak bisa dibaca.');
                    }

                    return $isi;
                });
            });
        } catch (GagalBacaWorkbook $e) {
            return $e->kode === GagalBacaWorkbook::SANDI_SALAH
                ? $this->galat('sandi_berkas_salah', 'Sandi berkas salah.')
                : $this->galat($e->kode, $e->getMessage());
        } finally {
            if (! app()->runningInConsole()) {
                @ini_set('memory_limit', $memoriAsal);
            }
        }

        if ($byte instanceof JsonResponse) {
            return $byte;
        }

        return response($byte, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            // Nama tetap ASCII: nama berkas dari klien tidak pernah digemakan ke header.
            'Content-Disposition' => 'attachment; filename="berkas-terbuka.xlsx"',
        ]);
    }

    private function galat(string $kode, string $pesan): JsonResponse
    {
        return response()->json(['kode' => $kode, 'message' => $pesan], 422);
    }

    /** Pagar keras request web (di konsol/test tidak berlaku). Pola `ImporWorkbookController`. */
    private function pagarProses(string $memori, int $detik): void
    {
        if (app()->runningInConsole()) {
            return;
        }

        $ingin = PagarMemori::byte($memori);

        if ($ingin > 0 && PagarMemori::byte((string) ini_get('memory_limit')) !== $ingin) {
            ini_set('memory_limit', $memori);
        }

        @set_time_limit($detik);
    }
}
