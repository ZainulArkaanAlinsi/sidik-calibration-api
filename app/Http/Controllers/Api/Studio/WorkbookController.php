<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Http\Resources\Studio\WorkbookMasterResource;
use App\Models\AuditLog;
use App\Models\WorkbookMaster;
use App\Models\WorkbookMasterLembar;
use App\Services\PenjagaOrganisasi;
use App\Services\Studio\Hitung\GagalHitung;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\GagalBacaWorkbook;
use App\Services\Studio\Workbook\ImporWorkbook;
use App\Services\Studio\Workbook\PembacaXlsmWorkbook;
use App\Services\Studio\Workbook\UtamaWorkbook;
use App\Support\AlasanAksi;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Sidik Studio — "Workbook Alat", mode Asli Excel, BACA-SAJA (S1b,
 * `docs/permintaan-user-7.md` §49 K-49-08..11, `docs/kontrak-api.md`
 * §Studio Workbook).
 *
 * Izin `workbook.lihat`: admin, teknisi, viewer lewat grup rute; super admin
 * lewat jalan baca `lolosBacaSuperAdmin` (lab sendiri saja — API belum lintas
 * organisasi, AGENTS.md §Keadaan nyata super_admin). Pelanggan ditolak gerbang
 * `aplikasi:internal` + `role:`.
 *
 *  - Workbook lab lain → 404 (`PenjagaOrganisasi`, tercatat di lab pemanggil).
 *  - Lembar yang bukan milik workbook di URL → 404.
 *  - K-49-12: isi DATABASE / SERTIFIKAT dikirim apa adanya (bertanda
 *    `tautan_tabel`), terkurung organisasi oleh dua aturan di atas. Lembar
 *    lama ber-`dikecualikan` (format 1-2) tetap `sel: []`.
 *
 * Tahap C: `gambar()` menyajikan byte gambar lembar (PNG/JPEG). Tetap tidak
 * ada endpoint tulis maupun unduh berkas asli. Angka sel
 * dikirim apa adanya dari ekstraksi — tidak dibulatkan, tidak dihitung ulang.
 *
 * K-49-13 (15 Okt 2026): daftar hanya memuat master AKTIF (satu per jenis);
 * versi lama (riwayat) dibuka lewat `riwayat()` dan tetap bisa dibaca/dihitung
 * lewat id-nya. Workbook yang diarsipkan (dikeluarkan dari Studio) → 404 di
 * semua rute Studio (`pastikanDiStudio`).
 */
class WorkbookController extends Controller
{
    /** Batas baris per halaman sel. */
    public const MAKS_BARIS_HALAMAN = 500;

    /** Panjang halaman bila `baris_sampai` tidak dikirim: `baris_dari .. baris_dari + 199`. */
    public const BARIS_HALAMAN_BAWAAN = 200;

    public function index(Request $request): JsonResponse|Response
    {
        $data = $request->validate([
            'kode_profil' => ['sometimes', 'nullable', 'string', 'max:64'],
            'cari' => ['sometimes', 'nullable', 'string', 'max:100'],
        ], [
            'kode_profil.max' => 'Kode profil maksimal 64 karakter.',
            'cari.max' => 'Kata cari maksimal 100 karakter.',
        ]);

        // K-49-13: hanya master aktif; riwayat lewat GET …/{workbook}/riwayat.
        $query = WorkbookMaster::query()
            ->where('organization_id', $request->user()->organization_id)
            ->where('aktif', true)
            ->whereNull('diarsipkan_pada');

        if (($data['kode_profil'] ?? null) !== null && $data['kode_profil'] !== '') {
            $query->where('kode_profil', $data['kode_profil']);
        }

        if (($data['cari'] ?? null) !== null && trim($data['cari']) !== '') {
            $query->where('nama', 'like', '%'.trim($data['cari']).'%');
        }

        // xlsm dulu (versi asli, tata letak lengkap), lalu nama. Baris csv
        // yang punya versi xlsm membawa `versi_xlsm_id` (tahap A).
        $workbook = $query
            ->orderByRaw('case when sumber = ? then 0 else 1 end', [WorkbookMaster::SUMBER_XLSM])
            ->orderBy('nama')
            ->orderBy('id')
            ->get();

        $daftar = WorkbookMasterResource::daftar($workbook, (int) $request->user()->organization_id, $request);

        return $this->jsonDenganEtag($request, [
            'data' => $daftar,
            // 11 Des 2026: satu baris per jenis alat — yang utama + "versi lain".
            'kelompok' => self::kelompok($daftar),
        ]);
    }

    /**
     * Jadikan `$workbook` utama jenis alatnya. Utama lama jadi "versi lain"
     * (tidak dihapus); `alasan` wajib, perubahan tercatat di `audit_logs`.
     */
    public function jadikanUtama(Request $request, WorkbookMaster $workbook, UtamaWorkbook $utama): JsonResponse
    {
        self::pastikanDiStudio($request, $workbook);
        $alasan = AlasanAksi::baca($request);

        try {
            $baru = $utama->jadikanUtama($workbook, (string) $alasan);
        } catch (\RuntimeException $e) {
            return $this->json(['message' => $e->getMessage(), 'kode' => 'tidak_bisa_jadi_utama'], 422);
        }

        return $this->json(['data' => WorkbookMasterResource::detail($baru, $request)]);
    }

    /**
     * @param  list<array<string, mixed>>  $daftar
     * @return list<array{grup: string, utama_id: int|null, lain_ids: list<int>}>
     */
    private static function kelompok(array $daftar): array
    {
        $hasil = [];

        foreach ($daftar as $w) {
            $g = (string) $w['grup'];
            $hasil[$g] ??= ['grup' => $g, 'utama_id' => null, 'lain_ids' => []];

            if ($w['utama']) {
                $hasil[$g]['utama_id'] = (int) $w['id'];
            } else {
                $hasil[$g]['lain_ids'][] = (int) $w['id'];
            }
        }

        ksort($hasil);

        return array_values($hasil);
    }

    public function show(Request $request, WorkbookMaster $workbook): JsonResponse|Response
    {
        self::pastikanDiStudio($request, $workbook);

        return $this->jsonDenganEtag($request, ['data' => WorkbookMasterResource::detail($workbook, $request)]);
    }

    /**
     * Semua versi di jenis yang sama dengan `$workbook` (master aktif + riwayat,
     * tanpa arsip): master aktif dulu, lalu riwayat dengan versi terbesar dulu.
     * Baca saja; `$workbook` boleh versi mana pun di jenis itu.
     */
    public function riwayat(Request $request, WorkbookMaster $workbook): JsonResponse
    {
        self::pastikanDiStudio($request, $workbook);

        // Tinjau C-3 #3: master AKTIF dulu, lalu versi terbesar. `versi` = urutan
        // impor dan tidak pernah dinomori ulang — admin bisa mengaktifkan versi
        // lama, jadi "terbesar dulu" saja menaruh yang aktif di tengah daftar.
        // `aktif` bernilai true|NULL (lihat model), jadi NULL = riwayat.
        $versi = WorkbookMaster::query()
            ->where('organization_id', $workbook->organization_id)
            ->where('kunci_jenis', $workbook->kunci_jenis)
            ->whereNull('diarsipkan_pada')
            ->orderByRaw('case when aktif is null then 1 else 0 end')
            ->orderByDesc('versi')
            ->orderByDesc('id')
            ->get();

        return $this->json([
            'data' => WorkbookMasterResource::daftar($versi, (int) $workbook->organization_id, $request),
            'kunci_jenis' => $workbook->kunci_jenis,
        ]);
    }

    /**
     * Lab lain → 404 (`PenjagaOrganisasi`, tercatat); diarsipkan → 404 juga:
     * workbook itu sudah dikeluarkan dari Studio (K-49-13), barisnya tetap ada.
     */
    public static function pastikanDiStudio(Request $request, WorkbookMaster $workbook): void
    {
        PenjagaOrganisasi::pastikanSatu($request, $workbook);
        abort_if($workbook->diarsipkan_pada !== null, 404);
    }

    /**
     * Sel satu lembar dalam rentang baris `[baris_dari, baris_sampai]`
     * (inklusif, 1-basis). `baris_sampai` tidak dikirim → 200 baris mulai
     * `baris_dari` (halaman berikutnya cukup menggeser `baris_dari`). Rentang
     * > 500 baris dipangkas ke 500 dan `baris_sampai` di jawaban menyebut
     * batas yang benar-benar dipakai.
     */
    public function lembar(Request $request, WorkbookMaster $workbook, WorkbookMasterLembar $lembarWorkbook): JsonResponse|Response
    {
        // Organisasi dulu, baru validasi: lembar lab lain dijawab 404 apa pun query-nya.
        self::pastikanDiStudio($request, $workbook);
        abort_if((int) $lembarWorkbook->workbook_master_id !== (int) $workbook->id, 404);

        $data = $request->validate([
            'baris_dari' => ['sometimes', 'integer', 'min:1'],
            'baris_sampai' => ['sometimes', 'integer', 'min:1'],
        ], [
            'baris_dari.integer' => 'baris_dari harus bilangan bulat ≥ 1.',
            'baris_dari.min' => 'baris_dari harus bilangan bulat ≥ 1.',
            'baris_sampai.integer' => 'baris_sampai harus bilangan bulat ≥ 1.',
            'baris_sampai.min' => 'baris_sampai harus bilangan bulat ≥ 1.',
        ]);

        $dari = (int) ($data['baris_dari'] ?? 1);
        $sampai = isset($data['baris_sampai'])
            ? (int) $data['baris_sampai']
            : $dari + self::BARIS_HALAMAN_BAWAAN - 1;

        if ($sampai < $dari) {
            return $this->json([
                'message' => 'baris_sampai tidak boleh lebih kecil dari baris_dari.',
                'errors' => ['baris_sampai' => ['baris_sampai tidak boleh lebih kecil dari baris_dari.']],
            ], 422);
        }

        $sampai = min($sampai, $dari + self::MAKS_BARIS_HALAMAN - 1);

        // ETag dari isi mentah `sel` + rentang + penanda lembar: dihitung SEBELUM json_decode &
        // saring (yang mahal di CPU 0,15), jadi permintaan ulang yang sama dijawab 304 murah.
        $etag = self::buatEtag([
            $workbook->id, $workbook->sha256, $lembarWorkbook->id, $lembarWorkbook->updated_at?->getTimestamp(),
            $lembarWorkbook->dikecualikan, $lembarWorkbook->jumlah_baris, $dari, $sampai,
            md5((string) $lembarWorkbook->getAttribute('sel')),
        ]);

        if (self::cocokEtag($request, $etag)) {
            return self::jawab304($etag);
        }

        $sel = array_values(array_filter(
            $lembarWorkbook->daftarSel(),
            static fn (array $s): bool => $s['b'] >= $dari && $s['b'] <= $sampai,
        ));

        return $this->json(['data' => [
            'sel' => $sel,
            'baris_dari' => $dari,
            'baris_sampai' => $sampai,
            'jumlah_baris' => $lembarWorkbook->jumlah_baris,
        ]])->withHeaders(self::headerEtag($etag));
    }

    /**
     * Byte satu gambar lembar (tahap C). Id = 32 hex sha256 gambar, dari
     * `tata_letak.gambar` lembar mana pun di workbook ini — id yang tidak
     * terdaftar di workbook ini → 404 (tidak bisa menebak gambar workbook
     * lain). PNG/JPEG dikirim apa adanya; jenis lain (EMF/WMF…) 415 + jenisnya.
     * Izin = baca workbook.
     */
    public function gambar(Request $request, WorkbookMaster $workbook, string $gambar): Response|JsonResponse
    {
        self::pastikanDiStudio($request, $workbook);
        abort_unless(preg_match('/^[0-9a-f]{32}$/', $gambar) === 1, 404);

        $entri = null;

        foreach ($workbook->lembar()->select(['id', 'tata_letak'])->orderBy('urutan')->get() as $l) {
            foreach ((array) (($l->tata_letak ?? [])['gambar'] ?? []) as $g) {
                if (is_array($g) && ($g['id'] ?? null) === $gambar) {
                    $entri = $g;
                    break 2;
                }
            }
        }

        abort_if($entri === null, 404);

        if (! in_array($entri['jenis'] ?? null, ['png', 'jpeg'], true)) {
            return $this->json([
                'message' => 'Jenis gambar ini tidak didukung Studio (hanya PNG/JPEG).',
                'kode' => 'jenis_gambar_tidak_didukung',
                'jenis' => (string) ($entri['ekstensi'] ?? $entri['jenis'] ?? 'tidak-dikenal'),
            ], 415);
        }

        $jalur = ImporWorkbook::jalurGambar((int) $workbook->organization_id, (string) $workbook->sha256, $gambar);
        $disk = Storage::disk((string) ($workbook->berkas_disk ?? ImporWorkbook::diskBerkas()));
        abort_unless($disk->exists($jalur), 404);

        try {
            $byte = Crypt::decryptString((string) $disk->get($jalur));
        } catch (DecryptException) {
            abort(404);
        }

        return response($byte, 200, [
            'Content-Type' => $entri['jenis'] === 'png' ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Berkas Excel ASLI master (byte-persis) untuk penambal sel di klien
     * (`tambalXlsx`: hanya sel yang berubah ditulis ulang, nama terdefinisi,
     * validasi, format bersyarat, dan makro utuh).
     *
     * `.enc` (kunci aplikasi) dibuka seperti `SumberModelHitung`; berkas yang
     * sumbernya bersandi pemilik (paket OLE) dikirim apa adanya + header
     * `X-Sidik-Perlu-Sandi: 1` (klien lalu memakai `POST …/berkas`). Master CSV →
     * 409 `berkas_asli_tidak_ada`. Lab lain/diarsipkan → 404 (sama dengan `show`).
     * Tiap unduhan diaudit (siapa, workbook mana, sha256 + ukuran; tanpa isi).
     */
    public function berkas(Request $request, WorkbookMaster $workbook): Response|JsonResponse
    {
        return $this->kirimBerkas($request, $workbook, null);
    }

    /**
     * Sama dengan [berkas], tapi berkas bersandi pemilik DIDEKRIPSI di server
     * (`PembacaXlsmWorkbook::denganZipPolos`, temp privat dihapus) dan paket POLOS
     * yang dikirim. Sandi lewat badan POST (bukan URL), tidak pernah masuk
     * galat/log/audit. Sandi salah → 422 `sandi_workbook_salah`; sandi kosong
     * untuk berkas bersandi → 422 `sandi_diperlukan`.
     */
    public function berkasDekripsi(Request $request, WorkbookMaster $workbook, PembacaXlsmWorkbook $pembaca): Response|JsonResponse
    {
        // Organisasi dulu (404), baru validasi: lab lain tidak bisa membedakan 404 dan 422.
        self::pastikanDiStudio($request, $workbook);
        $data = $request->validate([
            'sandi' => ['sometimes', 'nullable', 'string', 'max:256'],
        ]);

        return $this->kirimBerkas($request, $workbook, [$pembaca, (string) ($data['sandi'] ?? '')]);
    }

    /**
     * @param  array{0: PembacaXlsmWorkbook, 1: string}|null  $dekripsi
     */
    private function kirimBerkas(Request $request, WorkbookMaster $workbook, #[SensitiveParameter] ?array $dekripsi): Response|JsonResponse
    {
        self::pastikanDiStudio($request, $workbook);

        if ($workbook->sumber !== WorkbookMaster::SUMBER_XLSM || ! $workbook->berkasAsliTersimpan()) {
            return $this->berkasTidakAda();
        }

        $jalur = (string) $workbook->berkas_path;
        $disk = Storage::disk((string) $workbook->berkas_disk);

        if (! $disk->exists($jalur)) {
            return $this->berkasTidakAda();
        }

        $dienkripsiAplikasi = str_ends_with($jalur, ImporWorkbook::AKHIRAN_TERENKRIPSI_APLIKASI);
        $dasar = $dienkripsiAplikasi ? substr($jalur, 0, -strlen(ImporWorkbook::AKHIRAN_TERENKRIPSI_APLIKASI)) : $jalur;
        $ekstensi = strtolower(pathinfo($dasar, PATHINFO_EXTENSION)) === 'xlsx' ? 'xlsx' : 'xlsm';
        $bersandi = false;
        $didekripsi = false;

        if ($dienkripsiAplikasi) {
            try {
                $byte = Crypt::decryptString((string) $disk->get($jalur));
            } catch (DecryptException) {
                abort(404);
            }
        } else {
            $bersandi = SumberModelHitung::berkasBersandi($workbook);
            $byte = (string) $disk->get($jalur);

            if ($bersandi && $dekripsi !== null) {
                if ($dekripsi[1] === '') {
                    return response()->json(['kode' => 'sandi_diperlukan', 'message' => 'Workbook ini bersandi. Isi sandi workbook-nya.'], 422);
                }

                try {
                    $byte = $this->dekripsiBytes($dekripsi[0], $byte, $dekripsi[1]);
                } catch (GagalBacaWorkbook $e) {
                    return response()->json(['kode' => $e->kode, 'message' => $e->getMessage()], 422);
                }

                $bersandi = false;
                $didekripsi = true;
            }
        }

        $nama = trim((string) $workbook->nama);
        $nama = $nama === '' ? 'workbook.'.$ekstensi : $nama;

        if (strtolower(pathinfo($nama, PATHINFO_EXTENSION)) !== $ekstensi) {
            $nama .= '.'.$ekstensi;
        }

        AuditLog::create([
            'organization_id' => $workbook->organization_id,
            'entity_type' => $workbook->getTable(),
            'entity_id' => $workbook->id,
            'action' => AuditLog::ACTION_BERKAS_DIUNDUH,
            'old_data' => null,
            'new_data' => ['sha256' => $workbook->sha256, 'ukuran' => strlen($byte), 'perlu_sandi' => $bersandi]
                + ($didekripsi ? ['didekripsi' => true] : []),
            'changed_by' => $request->user()->id,
            'note' => AuditLog::catatan('Unduh berkas asli workbook "'.$nama.'" (Studio).'.($didekripsi ? ' Didekripsi di server.' : '')),
        ]);

        // Pengganti ASCII untuk `filename=` (nama asli tetap lewat `filename*`).
        $fallback = preg_replace('#[^\x20-\x7e]|[%"\\/]#', '_', $nama);
        $fallback = is_string($fallback) && $fallback !== '' ? $fallback : 'workbook.'.$ekstensi;

        return response($byte, 200, array_filter([
            'Content-Type' => $ekstensi === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'application/vnd.ms-excel.sheet.macroEnabled.12',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, str_replace(['/', '\\'], '_', $nama), $fallback),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Sidik-Perlu-Sandi' => $bersandi ? '1' : null,
        ]));
    }

    private function berkasTidakAda(): JsonResponse
    {
        $e = GagalHitung::berkasAsliTidakAda();

        return $this->json(['message' => $e->getMessage(), 'kode' => $e->kode], $e->status);
    }

    /**
     * Paket OLE bersandi → byte paket ZIP polos. Pola `SumberModelHitung`: salin ke
     * temp privat, dekripsi lewat `denganZipPolos`, baca, hapus (di `finally` pembaca).
     *
     * @throws GagalBacaWorkbook
     */
    private function dekripsiBytes(PembacaXlsmWorkbook $pembaca, string $ole, #[SensitiveParameter] string $sandi): string
    {
        return $pembaca->denganTempPrivat(function (string $dir) use ($pembaca, $ole, $sandi): string {
            $lokal = $dir.DIRECTORY_SEPARATOR.'asli.bin';

            if (file_put_contents($lokal, $ole) === false) {
                throw new GagalBacaWorkbook(GagalBacaWorkbook::GAGAL_MUAT, 'Temp berkas asli tidak bisa ditulis.');
            }

            return $pembaca->denganZipPolos($lokal, $sandi, static function (string $zip): string {
                $isi = file_get_contents($zip);

                if ($isi === false) {
                    throw new GagalBacaWorkbook(GagalBacaWorkbook::GAGAL_MUAT, 'Paket hasil dekripsi tidak bisa dibaca.');
                }

                return $isi;
            });
        });
    }

    /**
     * Angka dikirim dengan tipenya: `60.0` tetap `60.0` (float), `60` tetap
     * `60` — pola `DataAcuanController`. Tanpa flag ini sel angka bulat
     * kehilangan pecahannya di kabel dan klien tidak bisa membedakan `n`
     * float dari hitungan bulat.
     *
     * @param  array<string, mixed>  $data
     */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * JSON + `ETag` (md5 isi) + `Cache-Control: private, no-cache` (selalu divalidasi ulang)
     * + 304 bila `If-None-Match` cocok. Untuk GET Studio yang besar dan jarang berubah.
     *
     * @param  array<string, mixed>  $data
     */
    private function jsonDenganEtag(Request $request, array $data): JsonResponse|Response
    {
        $jawaban = $this->json($data);
        $etag = '"'.md5((string) $jawaban->getContent()).'"';

        if (self::cocokEtag($request, $etag)) {
            return self::jawab304($etag);
        }

        return $jawaban->withHeaders(self::headerEtag($etag));
    }

    /** @param  list<mixed>  $bagian */
    private static function buatEtag(array $bagian): string
    {
        return '"'.md5(json_encode($bagian, JSON_PARTIAL_OUTPUT_ON_ERROR)).'"';
    }

    /** @return array<string, string> */
    private static function headerEtag(string $etag): array
    {
        return ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];
    }

    private static function jawab304(string $etag): Response
    {
        return response('', 304, self::headerEtag($etag));
    }

    private static function cocokEtag(Request $request, string $etag): bool
    {
        $kirim = trim((string) $request->header('If-None-Match'));

        if ($kirim === '') {
            return false;
        }

        foreach (explode(',', $kirim) as $kandidat) {
            $kandidat = trim($kandidat);

            if ($kandidat === '*' || preg_replace('/^W\//', '', $kandidat) === $etag) {
                return true;
            }
        }

        return false;
    }
}
