<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanSuntingan;
use App\Models\PaketAcuanVersi;
use App\Services\Acuan\AlurVersiAcuanDitolak;
use App\Services\Ocr\Formulir\AlurVersiFormulir;
use App\Services\Ocr\Formulir\SumberFormulir;
use App\Services\Ocr\Formulir\ValidatorFormulir;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use App\Support\JsonKanonik;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio Formulir — `/api/studio/formulir/*` (11 Des 2026): kelola revisi lembar kerja (peta + draf) tanpa
 * update aplikasi. Gerbang di routes: `studio` + `role:super_admin` (jalan SEBELUM binding), throttle
 * ember data-acuan. Semua versi/paket dibatasi organisasi pemanggil (lab lain → 404).
 *
 * Alurnya di `AlurVersiFormulir`; kontrak: docs/perintah-frontend-studio-formulir.md.
 */
class StudioFormulirController extends Controller
{
    private const DASAR = '[A-Za-z0-9_.\-]+';

    public function __construct(
        private readonly AlurVersiFormulir $alur,
        private readonly SumberFormulir $sumber,
        private readonly ValidatorFormulir $validator,
    ) {}

    public static function polaDasar(): string
    {
        return self::DASAR;
    }

    /** `GET /studio/formulir` — daftar formulir (berkas repo ∪ paket DB) dengan versi berlakunya. */
    public function index(Request $request): JsonResponse
    {
        $org = (int) $request->user()->organization_id;
        $pakets = PaketAcuan::query()->where('organization_id', $org)
            ->where('kode_profil', 'like', SumberFormulir::AWALAN.'%')->get();
        $perDasar = [];

        foreach ($pakets as $p) {
            $perDasar[(string) SumberFormulir::dasarDariKode($p->kode_profil)] = $p;
        }

        $antrean = $this->hitungAntrean($pakets->pluck('id')->all());
        $semua = array_values(array_unique([...$this->sumber->dasarBerkas(), ...array_keys($perDasar)]));
        sort($semua, SORT_NATURAL);
        $data = [];

        foreach ($semua as $dasar) {
            $paket = $perDasar[$dasar] ?? null;
            $berlaku = $paket === null ? null : $this->sumber->versiBerlaku($org, $paket->kode_profil);
            $isi = $berlaku !== null ? $berlaku->isiTerurai() : null;
            $peta = $isi['peta'] ?? $this->sumber->petaBerkas($dasar) ?? [];
            $draf = $isi['draf'] ?? null;

            $data[] = [
                'dasar' => $dasar,
                'template_id' => $peta['template_id'] ?? null,
                'kode_dokumen' => $peta['kode_dokumen'] ?? null,
                'revisi' => $draf['revisi_tercetak'] ?? null,
                'terverifikasi' => (bool) ($peta['terverifikasi'] ?? false),
                'ada_berkas' => is_file(SumberFormulir::folderAsli().'/'.$dasar.'.peta.json'),
                'sumber_dibaca' => $berlaku !== null ? 'db' : 'berkas',
                'versi_berlaku' => $berlaku === null ? null : $this->ringkasVersi($berlaku),
                'jumlah_draf' => $antrean[$paket?->id][PaketAcuanVersi::STATUS_DRAF] ?? 0,
                'jumlah_diajukan' => $antrean[$paket?->id][PaketAcuanVersi::STATUS_DIAJUKAN] ?? 0,
            ];
        }

        return $this->json(['data' => $data]);
    }

    /** `GET /studio/formulir/{dasar}` — satu formulir dan daftar versinya (tanpa isi). */
    public function show(Request $request, string $dasar): JsonResponse
    {
        $org = (int) $request->user()->organization_id;
        $paket = SumberFormulir::paket($org, $dasar);
        $peta = $this->sumber->petaBerkas($dasar);

        abort_if($paket === null && $peta === null, 404, 'Formulir tidak ditemukan.');

        $versiFormulir = $paket === null ? collect() : PaketAcuanVersi::query()
            ->where('paket_acuan_id', $paket->id)->where('jenis', PaketAcuanVersi::JENIS_BENTUK)
            ->orderByDesc('nomor_versi')->get(['id', 'paket_acuan_id', 'organization_id', 'jenis', 'nomor_versi', 'status', 'isi_sha256',
                'berlaku_mulai', 'berlaku_sampai', 'alasan', 'dibuat_oleh', 'diajukan_oleh', 'disahkan_oleh', 'disahkan_pada', 'dasar_versi_id', 'simulasi_terakhir_id']);

        return $this->json(['data' => [
            'dasar' => $dasar,
            'kode_paket' => SumberFormulir::kodePaket($dasar),
            'ada_berkas' => $peta !== null,
            'sudah_disemai' => $paket !== null,
            'versi_berlaku_id' => $paket === null ? null : $this->sumber->versiBerlaku($org, $paket->kode_profil)?->id,
            'versi' => $versiFormulir->map(fn (PaketAcuanVersi $v): array => $this->ringkasVersi($v))->all(),
        ]]);
    }

    /** `POST /studio/formulir/{dasar}/draf` — draf baru dari versi berlaku (menyemai dari berkas bila perlu). */
    public function buatDraf(Request $request, string $dasar): JsonResponse
    {
        $alasan = AlasanAksi::baca($request);

        return $this->jalankan(fn (): JsonResponse => $this->json(['data' => $this->bentukVersi(
            $this->alur->buatDraf((int) $request->user()->organization_id, $dasar, $request->user(), (string) $alasan),
        )], 201));
    }

    /** `POST /studio/formulir/revisi-baru` — revisi kertas dengan kode_dokumen baru (formulir lama tetap terpilih). */
    public function revisiBaru(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dari' => ['required', 'string', 'max:64', 'regex:/^'.self::DASAR.'$/'],
            'kode_dokumen' => ['required', 'string', 'max:40'],
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
        ], ['alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 3 karakter.', 'dari.required' => 'Formulir asal wajib diisi.', 'kode_dokumen.required' => 'Kode dokumen baru wajib diisi.']);

        return $this->jalankan(fn (): JsonResponse => $this->json(['data' => $this->bentukVersi(
            $this->alur->revisiBaru((int) $request->user()->organization_id, $data['dari'], $data['kode_dokumen'], $request->user(), $data['alasan']),
        )], 201));
    }

    /** `GET /studio/formulir/versi/{versi}` — satu versi lengkap dengan isinya. */
    public function versi(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);

        return $this->json(['data' => $this->bentukVersi($versiFormulir, true)]);
    }

    /** `POST /studio/formulir/versi/{versi}/validasi` — periksa tanpa menyimpan (isi opsional = isi tersimpan). */
    public function validasi(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);
        $isi = $request->has('isi') ? $request->json('isi') : $versiFormulir->isiTerurai();
        $galat = is_array($isi) ? $this->validator->periksa($isi) : ['isi: harus berupa objek {peta, draf}.'];

        return $this->json(['sah' => $galat === [], 'galat' => $galat]);
    }

    /** `PUT /studio/formulir/versi/{versi}/isi` — ganti SELURUH isi draf. */
    public function ganti(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);
        $data = $request->validate([
            'isi' => ['required', 'array'],
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
            'base_isi_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
        ], ['alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 3 karakter.']);

        return $this->jalankan(fn (): JsonResponse => $this->json(['data' => $this->bentukVersi(
            $this->alur->gantiIsi($versiFormulir, $request->user(), $request->json('isi'), $data['base_isi_sha256'], $data['alasan']),
            true,
        )]));
    }

    /**
     * `PUT /studio/formulir/versi/{versi}/jalur` — satu perubahan per jalur ("peta/sel/3/x").
     * `aksi`: ubah (bawaan) | tambah (tambah elemen ke daftar di jalur) | hapus.
     */
    public function jalur(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);
        $data = $request->validate([
            'jalur' => ['required', 'string', 'max:200'],
            'aksi' => ['sometimes', 'string', 'in:ubah,tambah,hapus'],
            'nilai' => ['present'],
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
            'base_isi_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
        ], ['alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 3 karakter.']);
        $aksi = $data['aksi'] ?? 'ubah';

        return $this->jalankan(function () use ($request, $versiFormulir, $data, $aksi): JsonResponse {
            [$isiBaru, $lama] = AlurVersiFormulir::terapkanJalur($versiFormulir->isiTerurai(), $data['jalur'], $aksi, $request->json('nilai'));

            return $this->json(['data' => $this->bentukVersi(
                $this->alur->gantiIsi($versiFormulir, $request->user(), $isiBaru, $data['base_isi_sha256'], $data['alasan'], ['jalur' => $data['jalur'], 'aksi' => $aksi], $lama, $request->json('nilai')),
                true,
            )]);
        });
    }

    public function ajukan(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);
        $alasan = AlasanAksi::baca($request);

        return $this->jalankan(fn (): JsonResponse => $this->json(['data' => $this->bentukVersi($this->alur->ajukan($versiFormulir, $request->user(), (string) $alasan))]));
    }

    public function simulasi(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);

        return $this->jalankan(function () use ($request, $versiFormulir): JsonResponse {
            $sim = $this->alur->simulasikan($versiFormulir, $request->user());

            return $this->json(['data' => [
                'id' => $sim->id,
                'isi_sha256' => $sim->isi_sha256_saat_jalan,
                'ringkasan' => $sim->ringkasan,
                'wajib_diakui' => AlurVersiFormulir::butirWajibDiakui($sim),
                'laporan' => $sim->laporanTerurai(),
            ]], 201);
        });
    }

    /** `POST .../aktifkan` — `berlaku_mulai` (YYYY-MM-DD, >= hari ini), `alasan`, `simulasi_id` + `pengakuan{butir:alasan}` (opsional, info; 15 Des 2026). */
    public function aktifkan(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);
        $data = $request->validate([
            'berlaku_mulai' => ['required', 'date_format:Y-m-d'],
            'simulasi_id' => ['nullable', 'integer'],
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
            'pengakuan' => ['sometimes', 'array'],
            'pengakuan.*' => ['string', 'max:'.AlasanAksi::MAKS],
        ], ['alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 3 karakter.', 'berlaku_mulai.date_format' => 'Tanggal berlaku harus berformat YYYY-MM-DD.']);

        return $this->jalankan(fn (): JsonResponse => $this->json(['data' => $this->bentukVersi(
            $this->alur->aktifkan($versiFormulir, $request->user(), $data['berlaku_mulai'], isset($data['simulasi_id']) ? (int) $data['simulasi_id'] : null, $data['alasan'], $data['pengakuan'] ?? []),
        )]));
    }

    public function tolak(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);
        $alasan = AlasanAksi::baca($request);

        return $this->jalankan(fn (): JsonResponse => $this->json(['data' => $this->bentukVersi($this->alur->tolak($versiFormulir, $request->user(), (string) $alasan))]));
    }

    public function tarik(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);
        $alasan = AlasanAksi::baca($request);

        return $this->jalankan(fn (): JsonResponse => $this->json(['data' => $this->bentukVersi($this->alur->tarik($versiFormulir, $request->user(), (string) $alasan))]));
    }

    /** `GET /studio/formulir/versi/{versi}/riwayat` — log alur + suntingan, terbaru dulu. */
    public function riwayat(Request $request, PaketAcuanVersi $versiFormulir): JsonResponse
    {
        $this->pastikan($request, $versiFormulir);

        return $this->json(['data' => [
            'log' => PaketAcuanLog::query()->where('paket_acuan_versi_id', $versiFormulir->id)->orderByDesc('id')->get()
                ->map(fn (PaketAcuanLog $l): array => [
                    'id' => $l->id, 'aksi' => $l->aksi, 'dari' => $l->status_dari, 'ke' => $l->status_ke, 'user_id' => $l->user_id,
                    'alasan' => $l->alasan, 'rincian' => $l->rincian, 'waktu' => $l->created_at?->toIso8601String(),
                ])->all(),
            'suntingan' => PaketAcuanSuntingan::query()->where('paket_acuan_versi_id', $versiFormulir->id)->orderByDesc('id')->get()
                ->map(fn (PaketAcuanSuntingan $s): array => [
                    'id' => $s->id, 'jalur' => trim($s->lembar.'/'.($s->kunci_baris ? $s->kunci_baris.'/' : '').$s->kolom, '/'),
                    'lama' => $s->nilai_lama, 'baru' => $s->nilai_baru, 'alasan' => $s->alasan, 'user_id' => $s->user_id,
                    'waktu' => $s->created_at?->toIso8601String(),
                ])->all(),
        ]]);
    }

    // ─── penunjang ──────────────────────────────────────────────────────────

    private function pastikan(Request $request, PaketAcuanVersi $versiFormulir): void
    {
        PenjagaOrganisasi::pastikanSatu($request, $versiFormulir);
        abort_if($versiFormulir->jenis !== PaketAcuanVersi::JENIS_BENTUK, 404);
    }

    private function jalankan(callable $aksi): JsonResponse
    {
        try {
            return $aksi();
        } catch (AlurVersiAcuanDitolak $e) {
            return $this->json(['message' => $e->getMessage(), 'kode' => $e->kode, 'rincian' => $e->rincian], $e->status);
        }
    }

    /**
     * @param  list<int>  $paketIds
     * @return array<int, array<string, int>>
     */
    private function hitungAntrean(array $paketIds): array
    {
        $hasil = [];

        if ($paketIds === []) {
            return $hasil;
        }

        $baris = PaketAcuanVersi::query()->whereIn('paket_acuan_id', $paketIds)->where('jenis', PaketAcuanVersi::JENIS_BENTUK)
            ->whereIn('status', [PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN])
            ->selectRaw('paket_acuan_id, status, count(*) as n')->groupBy('paket_acuan_id', 'status')->get();

        foreach ($baris as $b) {
            $hasil[(int) $b->paket_acuan_id][(string) $b->status] = (int) $b->n;
        }

        return $hasil;
    }

    /** @return array<string, mixed> */
    private function ringkasVersi(PaketAcuanVersi $v): array
    {
        return [
            'id' => $v->id,
            'nomor' => $v->nomor_versi,
            'status' => $v->status,
            'isi_sha256' => $v->isi_sha256,
            'berlaku_mulai' => $v->berlaku_mulai?->toDateString(),
            'berlaku_sampai' => $v->berlaku_sampai?->toDateString(),
            'alasan' => $v->alasan,
            'dasar_versi_id' => $v->dasar_versi_id,
            'dibuat_oleh' => $v->dibuat_oleh,
            'disahkan_oleh' => $v->disahkan_oleh,
            'disahkan_pada' => $v->disahkan_pada?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function bentukVersi(PaketAcuanVersi $v, bool $denganIsi = false): array
    {
        $v = $v->fresh(['paketAcuan']) ?? $v;
        $sha = JsonKanonik::sha256((string) $v->isi);
        $status = AlurVersiFormulir::statusSimulasi($v);

        $data = [
            ...$this->ringkasVersi($v),
            'dasar' => SumberFormulir::dasarDariKode((string) $v->paketAcuan?->kode_profil),
            'isi_sha256_sekarang' => $sha,
            'simulasi' => [
                'status' => $status['status'],
                'id' => $status['simulasi']?->id,
                'ringkasan' => $status['simulasi']?->ringkasan,
                'wajib_diakui' => $status['simulasi'] === null ? [] : AlurVersiFormulir::butirWajibDiakui($status['simulasi']),
            ],
        ];

        if ($denganIsi) {
            $isi = $v->isiTerurai();
            $data['isi'] = $isi;
            $data['galat_validasi'] = $this->validator->periksa($isi);
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
