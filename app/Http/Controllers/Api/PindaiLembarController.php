<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WorksheetExtractionLog;
use App\Services\Visual\PembacaAwanGagal;
use App\Services\Visual\PembacaLembarGemini;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `POST /api/v1/pindai-lembar` — foto lembar kerja tulisan tangan dibaca Gemini lewat server
 * (keputusan pemilik 4 Des 2026; ML Kit di HP gagal membaca tulisan tangan).
 *
 * Kontrak klien: `docs/perintah-frontend-pindai-lembar-gemini.md`.
 *
 *  - 503 `pembaca_awan_tidak_aktif` bila `GEMINI_API_KEY` kosong (HP kembali ke ML Kit);
 *  - 502 `pembaca_awan_gagal` untuk waktu habis / galat Gemini / jawaban tidak sesuai skema;
 *  - 422 validasi berkas (MIME dibaca dari ISI berkas, bukan nama atau header).
 *
 * Privasi: foto tidak disimpan ke disk permanen atau DB. Berkas sementara unggahan dihapus
 * begitu isinya terbaca. Log server dan `worksheet_extraction_logs` hanya memuat model,
 * status, durasi, ukuran, dan jumlah token; tidak ada gambar, isi hasil baca, atau kunci.
 * Hasilnya USULAN: teknisi tetap mengonfirmasi di aplikasi.
 */
class PindaiLembarController extends Controller
{
    public function baca(Request $request, PembacaLembarGemini $pembaca): JsonResponse
    {
        $data = $request->validate([
            // `mimetypes` memakai finfo atas ISI berkas; `mimes` mencocokkan ekstensi tebakan dari isi.
            'foto' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'petunjuk_alat' => ['sometimes', 'nullable', 'string', 'max:120'],
        ], [
            'foto.required' => 'Fotonya wajib ada.',
            'foto.mimetypes' => 'Foto harus JPEG, PNG, atau WebP.',
            'foto.mimes' => 'Foto harus JPEG, PNG, atau WebP.',
            'foto.max' => 'Foto maksimal 8 MB.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('foto');
        $ukuran = (int) $file->getSize();
        $user = $request->user();

        if (! $pembaca->aktif()) {
            $this->hapusSementara($file);
            $this->catat($user->id, $pembaca->model(), 'dimatikan', null, $ukuran, null, null);

            return response()->json([
                'message' => 'Pembaca awan belum aktif di server. Foto dibaca di HP.',
                'kode' => 'pembaca_awan_tidak_aktif',
            ], 503);
        }

        $mime = (string) $file->getMimeType();
        $isi = (string) file_get_contents($file->getRealPath());
        $this->hapusSementara($file);
        $petunjuk = $data['petunjuk_alat'] ?? null;
        $mulai = hrtime(true);

        // Foto yang SAMA (isi + model + petunjuk) dalam 30 menit tidak dibayar dua kali: tidak
        // memotong kuota, tidak memakai slot, tidak memanggil Gemini. Yang tersimpan hanya JSON hasil.
        $kunciHasil = $pembaca->kunciHasil($isi, $petunjuk);
        $tersimpan = $pembaca->hasilTersimpan($kunciHasil);
        if ($tersimpan !== null) {
            $durasi = (int) round((hrtime(true) - $mulai) / 1_000_000);
            $this->catat($user->id, $tersimpan['model'], 'cache', null, $ukuran, $durasi, null);

            return $this->jawab($tersimpan['data'], $tersimpan['model'], $durasi, 0, 0);
        }

        // Batas panggilan Gemini BERSAMAAN untuk seluruh server: satu panggilan bisa memegang thread
        // PHP sampai ~65 s, dan container hanya punya sedikit thread. Penuh = langsung 503 (tanpa
        // menunggu) supaya HP jatuh ke ML Kit dan thread lain tetap untuk request biasa.
        $slot = $pembaca->ambilSlot();
        if ($slot === null) {
            $this->catat($user->id, $pembaca->model(), 'slot_penuh', null, $ukuran, null, null);

            return response()->json([
                'message' => 'Pembaca awan sedang sibuk. Foto dibaca di HP.',
                'kode' => 'pembaca_awan_tidak_aktif',
            ], 503);
        }

        try {
            if (! $pembaca->ambilJatahHarian()) {
                // Kuota harian server (`GEMINI_KUOTA_HARIAN`) habis: jawaban SAMA dengan kunci kosong,
                // supaya HP jatuh ke ML Kit tanpa perlu kenal kode baru.
                $this->catat($user->id, $pembaca->model(), 'kuota_habis', null, $ukuran, null, null);

                return response()->json([
                    'message' => 'Jatah pembacaan awan hari ini sudah habis. Foto dibaca di HP.',
                    'kode' => 'pembaca_awan_tidak_aktif',
                ], 503);
            }

            try {
                $hasil = $pembaca->baca($isi, $mime, $petunjuk);
            } catch (PembacaAwanGagal $e) {
                $this->catat($user->id, $e->model, 'gagal', $e->sebab, $ukuran, $e->durasiMs, null);

                return response()->json([
                    'message' => 'Pembaca awan sedang tidak bisa dipakai. Foto dibaca di HP atau isi manual.',
                    'kode' => 'pembaca_awan_gagal',
                ], 502);
            }
        } finally {
            // Dilepas apa pun yang terjadi; bila proses mati di tengah jalan, TTL lock yang melepasnya.
            $slot->release();
        }

        $pembaca->simpanHasil($kunciHasil, $hasil['data'], $hasil['model']);
        $this->catat($user->id, $hasil['model'], 'sukses', $hasil['sebab'] ?? null, $ukuran, $hasil['durasi_ms'], $hasil);

        return $this->jawab($hasil['data'], $hasil['model'], $hasil['durasi_ms'], $hasil['input_tokens'], $hasil['output_tokens']);
    }

    /**
     * `token_masuk`/`token_keluar` untuk mengukur biaya per foto (jumlah saja, tanpa isi).
     * Hasil dari cache tidak ditagih: keduanya 0.
     *
     * @param  array<string, mixed>  $data
     */
    private function jawab(array $data, string $model, int $durasi, ?int $tokenMasuk, ?int $tokenKeluar): JsonResponse
    {
        return response()->json(['data' => $data + [
            'model' => $model,
            'durasi_ms' => $durasi,
            'token_masuk' => $tokenMasuk,
            'token_keluar' => $tokenKeluar,
        ]]);
    }

    /**
     * Berkas sementara unggahan dihapus segera (PHP juga menghapusnya di akhir request, tetapi
     * worker yang berumur panjang atau galat di tengah jalan tidak boleh meninggalkan foto).
     */
    private function hapusSementara(UploadedFile $file): void
    {
        $jalur = $file->getRealPath();
        if (is_string($jalur) && $jalur !== '' && is_file($jalur)) {
            @unlink($jalur);
        }
    }

    /**
     * Jejak tanpa isi. Gagal menulis jejak tidak boleh mengubah jawaban ke teknisi.
     *
     * @param  array<string, mixed>|null  $hasil
     */
    private function catat(int $userId, string $model, string $status, ?string $sebab, int $ukuran, ?int $durasi, ?array $hasil): void
    {
        try {
            WorksheetExtractionLog::create([
                'calibration_session_id' => null,
                'user_id' => $userId,
                'model' => $model,
                'status' => $status,
                'error' => $sebab,
                'ukuran_gambar_byte' => $ukuran,
                'durasi_ms' => $durasi,
                'input_tokens' => $hasil['input_tokens'] ?? null,
                'output_tokens' => $hasil['output_tokens'] ?? null,
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        Log::info('pindai-lembar-gemini', [
            'model' => $model,
            'status' => $status,
            'sebab' => $sebab,
            'durasi_ms' => $durasi,
            'token_masuk' => $hasil['input_tokens'] ?? null,
            'token_keluar' => $hasil['output_tokens'] ?? null,
        ]);
    }
}
