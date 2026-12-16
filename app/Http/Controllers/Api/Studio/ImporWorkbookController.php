<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Studio\Hitung\PagarMemori;
use App\Services\Studio\Workbook\AktifkanAcuanImpor;
use App\Services\Studio\Workbook\GagalBacaWorkbook;
use App\Services\Studio\Workbook\ImporWorkbook;
use App\Services\Studio\Workbook\KunciJenisWorkbook;
use App\Services\Studio\Workbook\PembacaXlsmWorkbook;
use App\Services\Studio\Workbook\PenyapuTempWorkbook;
use App\Services\Studio\Workbook\PetaProfilWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SensitiveParameter;

/**
 * `POST /api/studio/workbook/impor` — unggah master ke Sidik Studio lewat API
 * (K-50-12; Render tanpa shell, jadi `studio:impor-workbook` tidak terjangkau).
 *
 * Semantiknya SAMA dengan perintah artisan karena memakai `ImporWorkbook` yang
 * sama: satu master AKTIF per jenis; impor di jenis yang sudah punya master
 * aktif MENGGANTINYA dan yang lama jadi riwayat (tidak dihapus); isi (sha256)
 * yang sudah ada di lab tidak diimpor dua kali (`status: sudah_ada`, 200).
 * Pelaku audit = pemilik token (`Auth::id()`), `diimpor_oleh` ikut dia, dan
 * `alasan` (wajib) tercatat di `catatan` baris baru → baris audit `dibikin`.
 *
 * Berkas asli disimpan di disk awet (`studio.disk_berkas`, bawaan `arsip` = R2
 * di produksi) supaya `/hitung` tetap jalan sesudah deploy.
 *
 * `sandi` (opsional, hanya untuk .xlsm bersandi) dipakai DI DALAM proses ini
 * lalu dibuang: tidak dilog, tidak disimpan, tidak dikembalikan, dan tidak
 * muncul di pesan galat (`#[SensitiveParameter]` + `GagalBacaWorkbook` tanpa
 * sandi). Berkas tanpa sandi tidak memintanya.
 *
 * `sandi_berkas` (opsional, 16 Des 2026): sandi berkas dari dialog Studio. Dikirim -> menggantikan `sandi`
 * dan galatnya memakai kode `sandi_berkas_wajib` / `sandi_berkas_salah`. Tidak dikirim -> perilaku lama.
 *
 * `enkripsi_ulang` (opsional, boolean): berkas polos dienkripsi Agile dengan `sandi` sebelum
 * disimpan; tanpa `sandi` → 422 `sandi_diperlukan`. Berkas yang sudah bersandi tidak disentuh.
 *
 * Pagar: ukuran <= `studio.impor.maks_kb`; memori & waktu request web dipatok
 * (`studio.impor`); SATU impor sekali jalan (kunci cache) di atas throttle
 * `studio-impor`; temp privat dihapus di `finally`.
 *
 * Galat 422 (kode stabil): `sandi_diperlukan`, `sandi_workbook_salah`,
 * `berkas_bukan_ooxml`, `berkas_rusak`, `profil_enkripsi_ditolak`, `gagal_muat`,
 * `jenis_tidak_dikenal` (gantikan/kunci_jenis tidak sah), `format_tidak_didukung`.
 */
class ImporWorkbookController extends Controller
{
    private const EKSTENSI = ['xlsm', 'xlsx', 'csv'];

    public function __invoke(Request $request, ImporWorkbook $impor, PenyapuTempWorkbook $penyapu, PembacaXlsmWorkbook $pembaca): JsonResponse
    {
        $maks = (int) config('studio.impor.maks_kb', 30720);
        $data = $request->validate([
            'berkas' => ['required', 'file', "max:{$maks}"],
            'sandi' => ['sometimes', 'nullable', 'string', 'max:256'],
            'sandi_berkas' => ['sometimes', 'nullable', 'string', 'max:256'],
            'enkripsi_ulang' => ['sometimes', 'nullable', 'boolean'],
            'gantikan' => ['sometimes', 'nullable', 'integer', 'min:1'],
            // Alias lama; `gantikan` yang dipakai klien Studio.
            'gantikan_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'kunci_jenis' => ['sometimes', 'nullable', 'string', 'max:'.KunciJenisWorkbook::PANJANG_MAKS],
            'alasan' => ['required', 'string', 'min:5', 'max:2000'],
        ], [
            'berkas.required' => 'Berkas master wajib diunggah.',
            'berkas.file' => 'Berkas gagal diunggah (rusak atau melebihi batas server).',
            'berkas.max' => 'Berkas maksimal '.intdiv($maks, 1024).' MB.',
            'alasan.required' => 'Alasan impor wajib diisi (tercatat di jejak audit).',
            'alasan.min' => 'Alasan impor minimal 5 huruf.',
        ]);

        // `sandi_berkas` (16 Des 2026): sandi berkas dari dialog Studio. Bila kolomnya dikirim (walau
        // kosong), galat sandi memakai kode `sandi_berkas_*`; bila tidak, perilaku lama (`sandi`) utuh.
        $modeSandiBerkas = $request->has('sandi_berkas');
        $sandiBerkas = (string) ($data['sandi_berkas'] ?? '');
        $data['sandi'] = $modeSandiBerkas && $sandiBerkas !== '' ? $sandiBerkas : ($data['sandi'] ?? null);
        $enkripsiUlang = filter_var($data['enkripsi_ulang'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($enkripsiUlang && (string) ($data['sandi'] ?? '') === '') {
            return response()->json([
                'kode' => 'sandi_diperlukan',
                'message' => 'enkripsi_ulang butuh sandi workbook untuk mengenkripsi berkas.',
                'errors' => ['sandi' => ['Sandi wajib diisi bila enkripsi_ulang = true.']],
            ], 422);
        }

        /** @var UploadedFile $berkas */
        $berkas = $request->file('berkas');
        $organisasi = Organization::query()->findOrFail($request->user()->organization_id);
        $kunci = $this->kunciJenis($organisasi, $data['gantikan'] ?? $data['gantikan_id'] ?? null, $data['kunci_jenis'] ?? null);

        if ($kunci instanceof JsonResponse) {
            return $kunci;
        }

        // Satu langkah: klien tidak memilih jenis. Master yang namanya tidak
        // dikenali peta profil DITOLAK, tidak ditebak jadi jenis baru.
        if ($kunci === null) {
            $tolak = $this->jenisTakTerdeteksi((string) $berkas->getClientOriginalName());

            if ($tolak !== null) {
                return $tolak;
            }
        }

        $batas = (int) config('studio.impor.batas_detik', 120);
        $kunciCache = Cache::lock('studio-impor', $batas + 60);

        if (! $kunciCache->get()) {
            return response()->json([
                'kode' => 'impor_berjalan',
                'message' => 'Masih ada impor lain yang berjalan. Tunggu selesai, lalu coba lagi.',
            ], 429, ['Retry-After' => '30']);
        }

        $memoriAsal = (string) ini_get('memory_limit');

        try {
            $this->pagarProses((string) config('studio.impor.memori', '448M'), $batas);
            $penyapu->sapu();

            return $this->jalankan($impor, $pembaca, $organisasi, $berkas, (string) ($data['sandi'] ?? ''), $request->user(), $kunci, (string) $data['alasan'], $enkripsiUlang, $modeSandiBerkas);
        } catch (GagalBacaWorkbook $e) {
            return response()->json([
                'kode' => $modeSandiBerkas && $e->kode === GagalBacaWorkbook::SANDI_SALAH ? 'sandi_berkas_salah' : $e->kode,
                'message' => $e->getMessage(),
            ], 422);
        } finally {
            $kunciCache->release();

            if (! app()->runningInConsole()) {
                @ini_set('memory_limit', $memoriAsal);
            }
        }
    }

    private function jalankan(ImporWorkbook $impor, PembacaXlsmWorkbook $pembaca, Organization $organisasi, UploadedFile $berkas, #[SensitiveParameter] string $sandi, User $pelaku, ?string $kunci, string $alasan, bool $enkripsiUlang = false, bool $modeSandiBerkas = false): JsonResponse
    {
        $asli = (string) $berkas->getClientOriginalName();
        $ekstensi = strtolower(pathinfo($asli, PATHINFO_EXTENSION));
        $stem = $this->namaAman(pathinfo($asli, PATHINFO_FILENAME));

        if ($stem === '' || ! in_array($ekstensi, self::EKSTENSI, true)) {
            return response()->json([
                'kode' => 'format_tidak_didukung',
                'message' => 'Nama atau jenis berkas tidak didukung. Pakai .xlsm, .xlsx, atau .csv.',
            ], 422);
        }

        // Temp privat (di luar web root, dihapus di `finally`): berkas unggahan
        // diberi NAMA ASLI-nya karena nama workbook diturunkan dari nama berkas,
        // persis seperti impor lewat perintah.
        return $pembaca->denganTempPrivat(function (string $dir) use ($impor, $pembaca, $organisasi, $berkas, $sandi, $pelaku, $kunci, $alasan, $stem, $ekstensi, $enkripsiUlang, $modeSandiBerkas): JsonResponse {
            if ($ekstensi === 'csv') {
                $folder = $dir.DIRECTORY_SEPARATOR.'csv';
                mkdir($folder, 0700);
                $berkas->move($folder, $stem.'.csv');

                try {
                    $ringkasan = $impor->imporCsv($folder, $stem, $stem.'.csv', $organisasi, (int) $pelaku->id, false, false, $kunci, $alasan);
                } catch (RuntimeException $e) {
                    if ($e instanceof GagalBacaWorkbook) {
                        throw $e;
                    }

                    return response()->json([
                        'kode' => GagalBacaWorkbook::BERKAS_RUSAK,
                        'message' => 'CSV tidak bisa dibaca: '.mb_substr($e->getMessage(), 0, 160),
                    ], 422);
                }

                return $this->jawab($ringkasan, $pelaku, $alasan);
            }

            $nama = $stem.'.'.$ekstensi;
            $jalur = $dir.DIRECTORY_SEPARATOR.$nama;
            $berkas->move($dir, $nama);

            if ($sandi === '' && PembacaXlsmWorkbook::bersandi($jalur)) {
                return response()->json([
                    'kode' => $modeSandiBerkas ? 'sandi_berkas_wajib' : 'sandi_diperlukan',
                    'message' => 'Workbook ini bersandi. Isi sandi workbook-nya.',
                ], 422);
            }

            // Paket polos + `enkripsi_ulang`: dienkripsi dengan sandi yang sama SEBELUM
            // disimpan, jadi versi baru tetap terenkripsi di penyimpanan seperti versi
            // lama dan jalur baca sama dengan unggahan bersandi.
            if ($enkripsiUlang && ! PembacaXlsmWorkbook::bersandi($jalur)) {
                $pembaca->enkripsiUlang($jalur, $sandi);
            }

            return $this->jawab($impor->imporXlsm($jalur, $sandi, $organisasi, (int) $pelaku->id, false, false, $kunci, $alasan), $pelaku, $alasan);
        });
    }

    /**
     * Ringkasan satu langkah: `alat`, `versi_baru`, `diperbarui` (hitungan).
     * Draf data acuan yang lahir dari impor langsung diaktifkan (simpan langsung,
     * `AktifkanAcuanImpor`); `standar_profil` (tautan standar fisik ke alat)
     * bukan turunan sel master, jadi tidak disentuh (`standar` = 0).
     *
     * @param  array<string, mixed>  $ringkasan
     */
    private function jawab(array $ringkasan, User $pelaku, string $alasan): JsonResponse
    {
        if ($ringkasan['status'] !== 'sudah_ada' && is_array($ringkasan['acuan'] ?? null)) {
            $ringkasan['acuan'] = app(AktifkanAcuanImpor::class)->jalankan($ringkasan['acuan'], $pelaku, $alasan);
        }

        $acuan = is_array($ringkasan['acuan'] ?? null) ? $ringkasan['acuan'] : null;
        $ringkasan['alat'] = [
            'kode_profil' => $ringkasan['kode_profil'],
            'keluarga' => $ringkasan['keluarga'],
            'kunci_jenis' => $ringkasan['kunci_jenis'],
            'nama' => $ringkasan['nama'],
            'jenis_baru' => $ringkasan['status'] === 'baru' && ($ringkasan['menggantikan'] ?? null) === null,
        ];
        $ringkasan['versi_baru'] = $ringkasan['status'] === 'sudah_ada' ? null : $ringkasan['versi'];
        $ringkasan['diperbarui'] = [
            'master' => $ringkasan['status'] === 'sudah_ada' ? 0 : 1,
            'master_menjadi_riwayat' => $ringkasan['menggantikan'] !== null ? 1 : 0,
            'acuan_sel' => (int) ($acuan['sel_berubah'] ?? 0),
            'acuan_versi_aktif' => ($acuan['aktivasi']['status'] ?? null) === 'aktif' ? 1 : 0,
            'standar' => 0,
        ];

        return response()->json(
            ['data' => $ringkasan],
            $ringkasan['status'] === 'sudah_ada' ? 200 : 201,
            [],
            JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /** 422 `jenis_tidak_dikenal` bila nama berkas tidak cocok profil/keluarga mana pun. */
    private function jenisTakTerdeteksi(string $namaAsli): ?JsonResponse
    {
        // Ekstensi tak didukung dijawab `format_tidak_didukung` oleh jalur impor.
        if (! in_array(strtolower(pathinfo($namaAsli, PATHINFO_EXTENSION)), self::EKSTENSI, true)) {
            return null;
        }

        $stem = $this->namaAman(pathinfo($namaAsli, PATHINFO_FILENAME));
        $cocok = app(PetaProfilWorkbook::class)->cocokkan($stem);

        if ($cocok['kode_profil'] !== null || $cocok['keluarga'] !== null) {
            return null;
        }

        return $this->jenisTidakSah("Alat tidak dikenali dari master \"{$stem}\" (nama tidak cocok profil mana pun). Tidak ditebak; kirim kunci_jenis (jenis baru) atau gantikan (id workbook yang diganti).");
    }

    /**
     * `gantikan_id` / `kunci_jenis` -> kunci jenis (aturan sama dengan
     * `--gantikan` / `--kunci-jenis` di perintah artisan).
     */
    private function kunciJenis(Organization $organisasi, mixed $gantikan, mixed $ketik): string|JsonResponse|null
    {
        $kunci = null;

        if (is_string($ketik) && trim($ketik) !== '') {
            $kunci = KunciJenisWorkbook::normalkan($ketik);

            if ($kunci === null) {
                return $this->jenisTidakSah('kunci_jenis tidak sah (huruf kecil, angka, ":", "_", ".", "-").');
            }
        }

        if ($gantikan !== null && $gantikan !== '') {
            $lama = WorkbookMaster::query()
                ->where('organization_id', $organisasi->id)
                ->whereKey((int) $gantikan)
                ->first();

            if ($lama === null || $lama->diarsipkan_pada !== null) {
                return $this->jenisTidakSah("gantikan {$gantikan} bukan workbook di Studio lab ini.");
            }

            if ($kunci !== null && $kunci !== $lama->kunci_jenis) {
                return $this->jenisTidakSah("kunci_jenis bertentangan dengan jenis workbook #{$lama->id} ({$lama->kunci_jenis}).");
            }

            $kunci = (string) $lama->kunci_jenis;
        }

        return $kunci;
    }

    private function jenisTidakSah(string $pesan): JsonResponse
    {
        return response()->json(['kode' => 'jenis_tidak_dikenal', 'message' => $pesan], 422);
    }

    /** Stem nama berkas yang aman dipakai sebagai nama workbook & nama berkas temp. */
    private function namaAman(string $stem): string
    {
        $stem = trim((string) preg_replace('/[^\p{L}\p{N} ._()+\-]/u', '', basename(str_replace('\\', '/', $stem))));
        $stem = ltrim($stem, '.');

        return mb_substr($stem, 0, 120);
    }

    /**
     * Pagar keras request web (bukan konsol: di test/artisan `memory_limit` &
     * waktu berlaku seproses). Pola `HitungWorkbookController::aturMemori`.
     */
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
