<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Models\WorksheetExtractionLog;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Visual\PembacaAwanGagal;
use App\Services\Visual\PembacaLembarGemini;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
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
    private const PENANDA_OTOMATIS = '*otomatis';

    public function baca(Request $request, PembacaLembarGemini $pembaca): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            // `mimetypes` memakai finfo atas ISI berkas; `mimes` mencocokkan ekstensi tebakan dari isi.
            'foto' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'petunjuk_alat' => ['sometimes', 'nullable', 'string', 'max:120'],
            // Kode profil (mis. `ph_meter`), bila HP sudah tahu lembar mana yang aktif: skema sasaran pemetaan.
            'kode_profil' => ['sometimes', 'nullable', 'string', 'max:60'],
            // Daftar field lengkap dari aplikasi (additive): array, atau string JSON bila dikirim lewat multipart.
            // Butir tak sah dibuang diam-diam (hanya petunjuk, bukan 422); lihat SkemaLembarPindai::bersihkanDaftarField.
            'daftar_field' => ['sometimes', 'nullable'],
            // Alat yang sedang dikalibrasi (additive): bentuk lembar sebagian profil bergantung pada alat (Timbangan: tangga titik dari
            // rentang ukur). Hanya alat organisasi pemanggil yang dipakai; id asing / tak ada dibuang diam-diam (sama dengan tanpa id).
            'equipment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ], [
            'foto.required' => 'Fotonya wajib ada.',
            'foto.mimetypes' => 'Foto harus JPEG, PNG, atau WebP.',
            'foto.mimes' => 'Foto harus JPEG, PNG, atau WebP.',
            'foto.max' => 'Foto maksimal 8 MB.',
        ]);
        if ($validator->fails()) {
            // 422 dicatat dengan SEBABNYA (aturan yang gagal, mis. `foto.mimetypes`/`foto.max`), tanpa nilai
            // apa pun: foto 8 MB+ atau berkas bukan gambar dari APK harus terlihat di log, bukan hanya di HP.
            self::catatValidasiGagal($request, $validator->failed());
            throw new ValidationException($validator);
        }
        $data = $validator->validated();

        /** @var UploadedFile $file */
        $file = $request->file('foto');
        $ukuran = (int) $file->getSize();
        $user = $request->user();

        // Foto raksasa (bom dekompresi / biaya token) ditolak sebelum Gemini disentuh. Hanya dimensi yang
        // dibaca dari header berkas; berkas yang dimensinya tak terbaca lolos ke jalur lama (Gemini menolaknya).
        $maksPiksel = (int) config('services.gemini.pindai_maks_piksel', 50_000_000);
        $dimensi = @getimagesize((string) $file->getRealPath());
        if (is_array($dimensi) && ($dimensi[0] * $dimensi[1]) > $maksPiksel) {
            self::catatValidasiGagal($request, ['foto' => ['PiksiMaks' => []]]);
            $this->hapusSementara($file);
            throw ValidationException::withMessages([
                'foto' => 'Resolusi foto terlalu besar (maksimal '.number_format($maksPiksel / 1_000_000, 0, ',', '.').' megapiksel). Kecilkan resolusi kamera lalu foto ulang.',
            ]);
        }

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
        $rawDaftar = $request->input('daftar_field');
        $daftarField = is_string($rawDaftar) && strlen($rawDaftar) > 400_000 ? [] : SkemaLembarPindai::bersihkanDaftarField($rawDaftar);
        [$profil, $skema, $deteksiDariFoto] = $this->skemaSasaran($data['kode_profil'] ?? null, $petunjuk, $pembaca, $daftarField, isset($data['equipment_id']) ? (int) $data['equipment_id'] : null);
        // Kode pendek untuk jejak (tanpa isi): kenapa lapisan semantik kosong padahal profilnya dikenal.
        $sebabSemantik = $profil !== null && $skema === null ? 'skema_kosong' : null;
        $mulai = hrtime(true);

        // Foto yang SAMA (isi + model + petunjuk) dalam 30 menit tidak dibayar dua kali: tidak
        // memotong kuota, tidak memakai slot, tidak memanggil Gemini. Yang tersimpan hanya JSON hasil.
        // Deteksi dari foto: profil belum diketahui sebelum Gemini menjawab, jadi kunci cache memakai penanda
        // `*otomatis`; kode yang TERDETEKSI tersimpan di dalam hasilnya (`kode_profil_terdeteksi`).
        // Hasil hanya dipakai ulang oleh ORGANISASI YANG SAMA (ISO/IEC 17025 4.2): kunci hasil hanya dari isi foto,
        // jadi tiap organisasi punya penanda sendiri (`kunciOrganisasi`); tanpa penanda = tidak ada hit.
        // Pemanggil tanpa organisasi: cache hasil dilewati sepenuhnya (tidak dibaca, tidak ditulis).
        $organisasi = $user->organization_id !== null ? (int) $user->organization_id : null;
        $kunciHasil = $pembaca->kunciHasil($isi, $petunjuk, $deteksiDariFoto ? self::PENANDA_OTOMATIS : ($skema['kunci_cache'] ?? $skema['profil'] ?? null));
        $tersimpan = $organisasi !== null && Cache::has(self::kunciOrganisasi($kunciHasil, $organisasi)) ? $pembaca->hasilTersimpan($kunciHasil) : null;
        if ($tersimpan !== null) {
            $durasi = (int) round((hrtime(true) - $mulai) / 1_000_000);
            $this->catat($user->id, $tersimpan['model'], 'cache', null, $ukuran, $durasi, null, $tersimpan['data']);

            return $this->jawab($tersimpan['data'], $tersimpan['model'], $durasi, 0, 0, $profil);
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
            // Kuota dihitung per PANGGILAN Gemini (utama + semantik). Jatah kurang untuk semantik = turun ke
            // perilaku lama (tanpa semantik); habis sama sekali = 503 seperti sebelumnya.
            $rencana = $pembaca->reservasiUtama($skema !== null || $deteksiDariFoto);
            if ($rencana === null) {
                // Kuota harian server (`GEMINI_KUOTA_HARIAN`) habis: jawaban SAMA dengan kunci kosong,
                // supaya HP jatuh ke ML Kit tanpa perlu kenal kode baru.
                $this->catat($user->id, $pembaca->model(), 'kuota_habis', null, $ukuran, null, null);

                return response()->json([
                    'message' => 'Jatah pembacaan awan hari ini sudah habis. Foto dibaca di HP.',
                    'kode' => 'pembaca_awan_tidak_aktif',
                ], 503);
            }

            if (! $rencana['semantik'] && ($skema !== null || $deteksiDariFoto)) {
                $skema = null;
                $profil = null;
                $deteksiDariFoto = false;
                $sebabSemantik = 'jatah_semantik_habis';
                // Hasil tanpa semantik disimpan di kunci tanpa semantik, bukan di kunci semantik.
                $kunciHasil = $pembaca->kunciHasil($isi, $petunjuk);
            }

            try {
                $hasil = $pembaca->baca($isi, $mime, $petunjuk, $skema, $profil, $deteksiDariFoto);
            } catch (PembacaAwanGagal $e) {
                $this->catat($user->id, $e->model, 'gagal', $e->sebab, $ukuran, $e->durasiMs, null);

                return response()->json([
                    'message' => 'Pembaca awan sedang tidak bisa dipakai. Foto dibaca di HP atau isi manual.',
                    'kode' => 'pembaca_awan_gagal',
                ], 502);
            } catch (Throwable $e) {
                // Galat tak terduga di pengolah jawaban: tidak pernah 500 mentah ke HP; HP jatuh ke ML Kit seperti galat Gemini.
                report($e);
                $this->catat($user->id, $pembaca->model(), 'gagal', 'galat_olah', $ukuran, null, null);

                // Same kode (the app falls back to on-device reading on it), but an honest message:
                // this is our server failing, not the cloud model being unavailable.
                return response()->json([
                    'message' => 'Server gagal mengolah hasil baca foto (sudah dicatat). Foto dibaca di HP atau isi manual.',
                    'kode' => 'pembaca_awan_gagal',
                    'sebab' => 'galat_internal',
                ], 502);
            }
        } finally {
            // Dilepas apa pun yang terjadi; bila proses mati di tengah jalan, TTL lock yang melepasnya.
            $slot->release();
        }

        // Semantik diminta tapi kosong (waktu habis / gagal): JANGAN simpan. Kalau disimpan 30 menit,
        // foto ulang yang SAMA tidak pernah mencoba langkah semantik lagi.
        // Deteksi dari foto: semantik hanya diminta bila profilnya ketemu; tidak ketemu = transkripsi saja (sah, disimpan).
        // Deteksi dari foto (juga 1-pass): pembaca memetakan field di request yang sama begitu profil dikenali.
        $semantikDiminta = $skema !== null || ($deteksiDariFoto && ($hasil['data']['kode_profil_terdeteksi'] ?? null) !== null);
        // Profil dikenali tetapi peta field kosong = hasil miskin: tidak pernah disimpan (foto ulang mencoba lagi).
        $semantikGagal = ($semantikDiminta || ($hasil['data']['kode_profil_terdeteksi'] ?? null) !== null)
            && ! is_array($hasil['data']['semantik'] ?? null);
        $sebabSemantik = $hasil['sebab_semantik'] ?? ($deteksiDariFoto && ! $semantikDiminta
            ? 'profil_tak_terdeteksi'
            : $sebabSemantik);
        if (! $semantikGagal && $organisasi !== null) {
            $pembaca->simpanHasil($kunciHasil, $hasil['data'], $hasil['model']);
            try {
                Cache::put(self::kunciOrganisasi($kunciHasil, $organisasi), 1, now()->addMinutes(30));
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->catat($user->id, $hasil['model'], 'sukses', $hasil['sebab'] ?? null, $ukuran, $hasil['durasi_ms'], $hasil, $hasil['data'], $sebabSemantik);

        return $this->jawab($hasil['data'], $hasil['model'], $hasil['durasi_ms'], $hasil['input_tokens'], $hasil['output_tokens'], $profil);
    }

    /** Penanda "organisasi ini pernah membaca foto ini": hanya kunci berisi hash, tanpa isi dan tidak dicatat di log. */
    private static function kunciOrganisasi(string $kunciHasil, int $organisasi): string
    {
        return $kunciHasil.':org:'.$organisasi;
    }

    /**
     * Profil + skema sasaran pemetaan: dari `kode_profil` yang dikirim HP, atau (cadangan) dari nama alat
     * di `petunjuk_alat` lewat aturan pencocokan registry yang SAMA dengan penghitung. Nama tidak dikenal
     * = tanpa skema = perilaku lama (tanpa kunci `semantik`); tidak ada profil yang ditebak.
     *
     * Elemen ketiga = DETEKSI DARI FOTO: `kode_profil` dan `petunjuk_alat` sama-sama kosong, jadi profil
     * dikenali server dari isi foto sendiri (lihat `PembacaLembarGemini::baca`). Petunjuk yang tak dikenal
     * tetap perilaku lama (bukan deteksi).
     *
     * `$daftarField` (dari aplikasi, sudah dibersihkan): bila profil dikenal, ditambahkan ke skema profil; bila TIDAK
     * ada profil (jenis/workbook baru), daftar itu sendiri jadi skema sasaran (`semantik.bidang[kunci]`).
     *
     * `$idAlat`: alat dari HP; dimuat HANYA di organisasi pemanggil (bukan miliknya / tak ada / pemanggil tanpa organisasi = null,
     * perilaku sama dengan tanpa id, tanpa 403/404 supaya tak jadi petunjuk keberadaan alat).
     *
     * @param  list<array<string, mixed>>  $daftarField
     * @return array{0: CalibrationProfile|null, 1: array<string, mixed>|null, 2: bool}
     */
    private function skemaSasaran(?string $kodeProfil, ?string $petunjuk, PembacaLembarGemini $pembaca, array $daftarField = [], ?int $idAlat = null): array
    {
        if (! $pembaca->semantikAktif()) {
            return [null, null, false];
        }
        $registry = app(CalibrationProfileRegistry::class);
        $organisasiId = request()->user()?->organization_id;
        $kodeKosong = $kodeProfil === null || trim($kodeProfil) === '';
        $kode = ! $kodeKosong ? trim($kodeProfil) : $registry->kodeProfilDariNama((string) $petunjuk, $organisasiId);
        $profil = $kode !== null ? $registry->untukKode($kode, $organisasiId) : null;
        $pembangun = app(SkemaLembarPindai::class);
        if ($profil === null) {
            if ($daftarField !== []) {
                return [null, $pembangun->dariDaftarField($daftarField), false];
            }

            return [null, null, $kodeKosong && trim((string) $petunjuk) === ''];
        }
        $alat = $idAlat !== null && $organisasiId !== null
            ? Equipment::query()->where('organization_id', (int) $organisasiId)->find($idAlat)
            : null;
        // Alat dipakai HANYA bila jenisnya menjawab profil yang sama dengan profil lembar yang difoto (Timbangan yang memotret
        // form termometer tidak boleh membentuk lembar termometer dari rentang timbangan). Beda = diabaikan diam-diam.
        // `untukNamaAlat` (bukan `untukAlat`): yang terakhir juga menyalin CMC master, yaitu menulis DB.
        if ($alat !== null && $registry->untukNamaAlat((string) ($alat->nama_alat_kemampuan ?? $alat->nama_alat ?? ''), (int) $organisasiId)->kode() !== $profil->kode()) {
            $alat = null;
        }
        $skema = $pembangun->dariProfil($profil, $organisasiId === null ? null : (int) $organisasiId, $alat);
        if ($daftarField !== []) {
            $skema = $skema !== null ? $pembangun->tambahDaftarField($skema, $daftarField) : $pembangun->dariDaftarField($daftarField);
        }

        return [$profil, $skema, false];
    }

    /**
     * `token_masuk`/`token_keluar` untuk mengukur biaya per foto (jumlah saja, tanpa isi).
     * Hasil dari cache tidak ditagih: keduanya 0.
     *
     * @param  array<string, mixed>  $data
     */
    private function jawab(array $data, string $model, int $durasi, ?int $tokenMasuk, ?int $tokenKeluar, ?CalibrationProfile $profilDiketahui = null): JsonResponse
    {
        // Profil dari HP (`kode_profil`/`petunjuk_alat`) dilaporkan apa adanya; hasil deteksi dari foto sudah memuat kuncinya.
        $deteksi = ['kode_profil_terdeteksi' => $profilDiketahui?->kode(), 'sumber_deteksi' => $profilDiketahui !== null ? 'petunjuk' : null];

        return response()->json(['data' => $data + $deteksi + [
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
     * @param  array<string, mixed>|null  $data  bentuk kontrak; hanya DIHITUNG (jumlah sel, sel ragu), isinya tidak dicatat
     * @param  string|null  $sebabSemantik  kode pendek (skema_kosong, http_400, selesai_max_tokens, ...), bukan isi
     */
    private function catat(int $userId, string $model, string $status, ?string $sebab, int $ukuran, ?int $durasi, ?array $hasil, ?array $data = null, ?string $sebabSemantik = null): void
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

        // Status log dibakukan untuk pemilik yang membaca log Render; status DB tetap seperti semula.
        $statusLog = match (true) {
            $status === 'sukses' && $sebab !== null => 'satu_run_gagal',
            $status === 'sukses' => 'gemini_ok',
            $status === 'dimatikan' => 'nonaktif',
            default => $status,
        };

        try {
            Log::channel('pindai')->info('pindai-lembar-gemini', [
                'status' => $statusLog,
                'model' => $model,
                'sebab' => $sebab,
                'sebab_semantik' => $sebabSemantik,
                'durasi_ms' => $durasi,
                'token_masuk' => $hasil['input_tokens'] ?? null,
                'token_keluar' => $hasil['output_tokens'] ?? null,
                'jumlah_panggilan' => $hasil['jumlah_panggilan'] ?? null,
                'satu_pass' => app(PembacaLembarGemini::class)->satuPass(),
                // Hybrid: model awal, apakah tereskalasi + alasannya (kode pendek), token per panggilan (tanpa isi).
                ...(isset($hasil['eskalasi']) ? [
                    'model_awal' => $hasil['model_awal'] ?? null,
                    'eskalasi' => $hasil['eskalasi'],
                    'alasan_eskalasi' => $hasil['alasan_eskalasi'] ?? null,
                    'eskalasi_dibatalkan' => $hasil['eskalasi_dibatalkan'] ?? null,
                    'panggilan_rinci' => $hasil['panggilan_rinci'] ?? [],
                ] : []),
                ...(isset($hasil['cadangan_utama']) ? ['cadangan_utama' => $hasil['cadangan_utama']] : []),
                ...self::hitungSel($data),
                ...self::hitungSelSemantik($data),
                ...self::hitunganHarian(),
                'user_id' => $userId,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * `GET /api/v1/pindai-lembar/jejak` (super_admin): 30 percobaan terakhir jalur ini di organisasinya,
     * tanpa isi. Baris jalur ini dikenali dari bentuk jejaknya, karena `worksheet_extraction_logs` dipakai
     * bersama: tanpa sesi kerja, `ukuran_gambar_byte` terisi (jalur LLM lama tidak mengisinya), dan model
     * bukan Google Vision (`google-vision:*`, yang juga mengisi ukuran).
     */
    public function jejak(Request $request): JsonResponse
    {
        $baris = WorksheetExtractionLog::query()
            ->whereNull('calibration_session_id')
            ->whereNotNull('ukuran_gambar_byte')
            ->where('model', 'not like', 'google-vision%')
            ->whereHas('user', fn ($q) => $q->where('organization_id', $request->user()->organization_id))
            ->latest('id')
            ->limit(30)
            ->get(['id', 'created_at', 'status', 'error', 'model', 'durasi_ms', 'input_tokens', 'output_tokens']);

        return response()->json(['data' => $baris->map(fn (WorksheetExtractionLog $l): array => [
            'waktu' => $l->created_at?->toIso8601String(),
            'status' => $l->status,
            'sebab' => $l->error,
            'model' => $l->model,
            'durasi_ms' => $l->durasi_ms,
            'token_masuk' => $l->input_tokens,
            'token_keluar' => $l->output_tokens,
        ])->values()]);
    }

    /**
     * Hitungan panggilan Gemini hari ini per jenis (angka saja). Gagal membaca tidak mengubah jawaban.
     *
     * @return array<string, int>
     */
    private static function hitunganHarian(): array
    {
        try {
            return app(PembacaLembarGemini::class)->hitunganHarian();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Hitungan sel lapisan semantik (grid termokopel dll). Kunci hanya ada bila hasil memuat `semantik`,
     * supaya bentuk log lama tidak berubah.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, int>
     */
    private static function hitungSelSemantik(?array $data): array
    {
        if (! is_array($data['semantik']['tabel'] ?? null)) {
            return [];
        }
        $sel = 0;
        $ragu = 0;
        foreach ($data['semantik']['tabel'] as $t) {
            foreach ($t['sel'] ?? [] as $s) {
                $sel++;
                $ragu += ($s['ragu'] ?? false) ? 1 : 0;
            }
        }

        return ['jumlah_sel_semantik' => $sel, 'jumlah_sel_ragu_semantik' => $ragu];
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array{jumlah_sel: int|null, jumlah_sel_ragu: int|null}
     */
    private static function hitungSel(?array $data): array
    {
        if ($data === null) {
            return ['jumlah_sel' => null, 'jumlah_sel_ragu' => null];
        }
        $sel = 0;
        $ragu = 0;
        foreach ($data['tabel'] ?? [] as $t) {
            foreach ($t['baris'] ?? [] as $b) {
                foreach ($b as $s) {
                    $sel++;
                    $ragu += ($s['ragu'] ?? false) ? 1 : 0;
                }
            }
        }

        return ['jumlah_sel' => $sel, 'jumlah_sel_ragu' => $ragu];
    }

    /**
     * @param  array<string, array<string, mixed>>  $gagal  `Validator::failed()`: field => [Aturan => parameter]
     */
    private static function catatValidasiGagal(Request $request, array $gagal): void
    {
        try {
            $sebab = [];
            foreach ($gagal as $field => $aturan) {
                foreach (array_keys($aturan) as $nama) {
                    $sebab[] = $field.'.'.strtolower((string) $nama);
                }
            }
            $foto = $request->file('foto');
            Log::channel('pindai')->info('pindai-lembar-gemini', [
                'status' => 'validasi_gagal',
                'sebab' => implode(',', $sebab),
                'ukuran_byte' => $foto instanceof UploadedFile ? (int) $foto->getSize() : null,
                'user_id' => $request->user()?->id,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
