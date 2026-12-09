<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\StudioKemampuanTambahRequest;
use App\Models\AuditLog;
use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\EquipmentCategory;
use App\Models\User;
use App\Services\Pencarian\PolaLike;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use App\Support\PerHalaman;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Studio mengelola KEMAMPUAN KALIBRASI (CMC) — `/api/studio/kemampuan` (6 Des 2026).
 *
 * Dulu angka CMC (`ketidakpastian_terbaik`, `faktor_cakupan`, rentang, satuan,
 * metode) hanya bisa disunting di panel Filament. Ini jalur API-nya, khusus
 * super admin akun Studio (gerbang di routes: `studio` + `role:super_admin`).
 *
 * Ini data LAPIS 1 (AGENTS.md §Olah data butir 1): parameter, bukan struktur
 * perhitungan. Yang dijaga di sini:
 *
 *  - Organisasi: baris lab lain → 404 (tercatat `akses_lintas_lab`), bukan 403.
 *  - Validasi angka: ketidakpastian > 0, rentang min < max, k 1–10, dan k = 2
 *    untuk baris lampiran akreditasi (LK-285-IDN memakai k = 2).
 *  - Baris `akreditasi` hanya berubah dengan `konfirmasi_lampiran: true`
 *    (padanan sakelar "Buka kunci angka CMC" di panel): angkanya salinan dokumen
 *    KAN, bukan milik aplikasi.
 *  - Alasan WAJIB. Jejak `audit_logs`: nilai lama + baru, pelaku, peran pelaku
 *    (`super_admin`), alasan. SATU baris per aksi: audit otomatis model
 *    (`Diaudit`) dimatikan di sini supaya tidak ada baris ganda tanpa alasan.
 *  - Issued certificates keep stored numbers; pending sessions and
 *    `kalibrasi:hitung-ulang` use the new CMC. Mengubah CMC tidak menulis
 *    `uncertainty_calculations` mana pun dan tidak menghitung ulang apa pun;
 *    sesi yang belum disetujui membaca CMC baru saat dihitung/disetujui, dan
 *    `kalibrasi:hitung-ulang` pada sesi yang SUDAH terbit akan menimpa angka
 *    tersimpannya dengan CMC baru (perintah itu memang jalur koreksi; ia kini
 *    memberi PERINGATAN bila sesinya sudah punya sertifikat). Respons PUT memuat
 *    `dampak` (hitungan saja) supaya Studio bisa menampilkannya sebelum/sesudah simpan.
 *  - Hapus = hapus-lunak, dan 409 `kemampuan_dipakai_riwayat` bila alat yang
 *    memakai nama kemampuan ini sudah punya sesi kalibrasi (riwayat bisa patah).
 *
 * Nama alat, kategori, `sumber`, dan organisasi sengaja TIDAK bisa diubah di sini.
 *
 * Tambah (`store`, 9 Des 2026): aturan nama alat/kategori diwarisi dari
 * `KemampuanKalibrasiRequest` (satu pintu dengan rute lab); `sumber` selalu `admin`
 * dan organisasi dari akun, bukan dari body. Audit: SATU baris `dibikin` dengan alasan.
 */
class StudioKemampuanController extends Controller
{
    /** Kolom yang boleh diubah, dan satu-satunya yang dibaca dari payload. */
    private const KOLOM = [
        'range_min', 'range_max', 'range_note', 'satuan', 'ketidakpastian_terbaik',
        'satuan_ketidakpastian', 'faktor_cakupan', 'metode', 'keterangan',
    ];

    /** Kolom angka/satuan yang menyalin lampiran akreditasi — butuh konfirmasi. */
    private const KOLOM_LAMPIRAN = [
        'range_min', 'range_max', 'satuan', 'ketidakpastian_terbaik', 'satuan_ketidakpastian', 'faktor_cakupan',
    ];

    public function index(Request $request): JsonResponse
    {
        $filter = $request->validate([
            'kategori' => ['sometimes', 'nullable', 'string', 'max:100'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $halaman = CalibrationCapability::query()
            ->milikOrganisasi($request->user()->organization_id)
            ->with('category:id,kode,nama')
            ->when(filled($filter['kategori'] ?? null), fn ($q) => $q->whereIn(
                'equipment_category_id',
                EquipmentCategory::query()
                    ->where('organization_id', $request->user()->organization_id)
                    ->where('kode', $filter['kategori'])
                    ->select('id'),
            ))
            ->when(filled($filter['q'] ?? null), function ($q) use ($filter): void {
                $tata = $q->getQuery()->getGrammar();
                $q->whereRaw(PolaLike::sql($tata->wrap('nama_alat')), [PolaLike::mengandung((string) $filter['q'])]);
            })
            ->orderBy('equipment_category_id')
            ->orderBy('nama_alat')
            ->orderBy('id')
            ->paginate(PerHalaman::dari($request))
            ->withQueryString();

        return response()->json([
            'data' => collect($halaman->items())->map(fn (CalibrationCapability $k) => $this->bentuk($k))->values(),
            'meta' => [
                'total' => $halaman->total(),
                'per_page' => $halaman->perPage(),
                'current_page' => $halaman->currentPage(),
                'last_page' => $halaman->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, CalibrationCapability $capability): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $capability);

        return response()->json(['data' => $this->bentuk($capability)]);
    }

    public function store(StudioKemampuanTambahRequest $request): JsonResponse
    {
        /** @var User $pelaku */
        $pelaku = $request->user();
        $data = $request->validated();

        $kategori = EquipmentCategory::query()
            ->where('organization_id', $pelaku->organization_id)
            ->where('kode', $data['kategori_kode'])
            ->first();

        if ($kategori === null) {
            throw ValidationException::withMessages(['kategori_kode' => ['Kategori tidak ditemukan.']]);
        }

        if (! $kategori->aktif()) {
            return response()->json([
                'message' => 'Kategori ini sedang nonaktif, jadi kemampuan baru tidak bisa ditambahkan ke sana.',
                'kode' => 'kategori_nonaktif',
            ], 422);
        }

        // `faktor_cakupan` kosong = biarkan bawaan kolom (2), jangan paksa NULL.
        $isi = array_filter(
            array_intersect_key($data, array_flip([...self::KOLOM, 'nama_alat', 'parameter'])),
            fn ($nilai, $kolom): bool => $kolom !== 'faktor_cakupan' || $nilai !== null,
            ARRAY_FILTER_USE_BOTH,
        );

        $kemampuan = new CalibrationCapability;
        $kemampuan->fill($isi);
        $kemampuan->organization_id = $pelaku->organization_id;
        $kemampuan->equipment_category_id = $kategori->id;
        $kemampuan->dibuat_oleh_user_id = $pelaku->id;
        $kemampuan->sumber = CalibrationCapability::SUMBER_ADMIN;

        $alasan = trim($data['alasan']);

        DB::transaction(function () use ($kemampuan, $pelaku, $alasan): void {
            CalibrationCapability::tanpaAudit(fn () => $kemampuan->save());

            $this->catat($kemampuan, $pelaku, AuditLog::ACTION_DIBIKIN, null,
                $kemampuan->only(['nama_alat', 'parameter', 'sumber', ...self::KOLOM]) + [
                    'kategori_kode' => $kemampuan->category?->kode ?? null,
                    'peran_pelaku' => $pelaku->role,
                    'klien' => 'sidik-studio',
                    'alasan' => $alasan,
                ], $alasan);
        });

        return response()->json([
            'message' => 'Kemampuan ditambahkan.',
            'data' => $this->bentuk($kemampuan->fresh()),
        ], 201);
    }

    public function update(Request $request, CalibrationCapability $capability): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $capability);

        $data = $request->validate([
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
            'konfirmasi_lampiran' => ['sometimes', 'boolean'],
            'ketidakpastian_terbaik' => ['sometimes', 'required', 'numeric', 'max:999999999999'],
            'faktor_cakupan' => ['sometimes', 'required', 'numeric', 'min:1', 'max:10'],
            'satuan_ketidakpastian' => ['sometimes', 'required', 'string', 'max:50'],
            'satuan' => ['sometimes', 'nullable', 'string', 'max:50'],
            'range_min' => ['sometimes', 'nullable', 'numeric', 'min:-999999999999', 'max:999999999999'],
            'range_max' => ['sometimes', 'nullable', 'numeric', 'min:-999999999999', 'max:999999999999'],
            'range_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'metode' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'keterangan' => ['sometimes', 'nullable', 'string', 'max:255'],
        ], [
            'alasan.required' => 'Alasan wajib diisi.',
            'alasan.min' => 'Alasan minimal 3 karakter.',
        ]);

        $capability->fill(array_intersect_key($data, array_flip(self::KOLOM)));
        $berubah = array_keys($capability->getDirty());

        if ($berubah === []) {
            return response()->json([
                'message' => 'Tidak ada perubahan.',
                'data' => $this->bentuk($capability),
            ]);
        }

        $this->periksaIsi($capability, $berubah);

        if ($capability->dariAkreditasi()
            && array_intersect($berubah, self::KOLOM_LAMPIRAN) !== []
            && ! $request->boolean('konfirmasi_lampiran')) {
            return response()->json([
                'message' => 'Baris ini salinan lampiran akreditasi (LK-285-IDN). Mengubah angkanya hanya sah kalau '
                    .'lampirannya direvisi. Kirim konfirmasi_lampiran=true bila memang itu yang terjadi.',
                'kode' => 'konfirmasi_lampiran_wajib',
            ], 422);
        }

        /** @var User $pelaku */
        $pelaku = $request->user();
        $lama = [];
        $baru = [];

        foreach ($berubah as $kolom) {
            $lama[$kolom] = $capability->getOriginal($kolom);
            $baru[$kolom] = $capability->getAttribute($kolom);
        }

        DB::transaction(function () use ($capability, $pelaku, $lama, $baru, $data): void {
            CalibrationCapability::tanpaAudit(fn () => $capability->save());

            $this->catat($capability, $pelaku, AuditLog::ACTION_DIUBAH, $lama, $baru + [
                'peran_pelaku' => $pelaku->role,
                'klien' => 'sidik-studio',
                'alasan' => trim($data['alasan']),
                'konfirmasi_lampiran' => $capability->dariAkreditasi() ? true : null,
            ], trim($data['alasan']));
        });

        return response()->json([
            'message' => 'Kemampuan diperbarui.',
            'data' => $this->bentuk($capability->fresh()),
            'dampak' => $this->dampak($capability),
        ]);
    }

    public function destroy(Request $request, CalibrationCapability $capability): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $capability);

        $data = $request->validate([
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
            'konfirmasi_lampiran' => ['sometimes', 'boolean'],
        ], [
            'alasan.required' => 'Alasan wajib diisi.',
            'alasan.min' => 'Alasan minimal 3 karakter.',
        ]);

        $sesi = $this->sesiRiwayat($capability);
        $jumlahSesi = (clone $sesi)->count();

        if ($jumlahSesi > 0) {
            return response()->json([
                'message' => 'Kemampuan ini tidak bisa dihapus: alat yang memakai nama "'.$capability->nama_alat
                    .'" sudah punya riwayat kalibrasi, dan menghapusnya mencabut lantai CMC dari perhitungan '
                    .'berikutnya tanpa error. Ubah angkanya (dengan alasan) bila datanya memang berubah.',
                'kode' => 'kemampuan_dipakai_riwayat',
                'jumlah_sesi' => $jumlahSesi,
                'jumlah_sertifikat' => (clone $sesi)->has('certificate')->count(),
            ], 409);
        }

        if ($capability->dariAkreditasi() && ! $request->boolean('konfirmasi_lampiran')) {
            return response()->json([
                'message' => 'Baris ini salinan lampiran akreditasi (LK-285-IDN). Menghapusnya hanya sah kalau '
                    .'lampirannya direvisi. Kirim konfirmasi_lampiran=true bila memang itu yang terjadi.',
                'kode' => 'konfirmasi_lampiran_wajib',
            ], 422);
        }

        /** @var User $pelaku */
        $pelaku = $request->user();
        $lama = $capability->only(['nama_alat', 'parameter', 'sumber', ...self::KOLOM]);

        DB::transaction(function () use ($capability, $pelaku, $lama, $data): void {
            CalibrationCapability::tanpaAudit(fn () => $capability->delete());

            $this->catat($capability, $pelaku, AuditLog::ACTION_DIHAPUS, $lama, [
                'peran_pelaku' => $pelaku->role,
                'klien' => 'sidik-studio',
                'alasan' => trim($data['alasan']),
            ], trim($data['alasan']));
        });

        return response()->json(['message' => 'Kemampuan dihapus.']);
    }

    /**
     * Aturan isi yang butuh nilai SESUDAH digabung dengan baris yang ada.
     *
     * @param  list<string>  $berubah
     */
    private function periksaIsi(CalibrationCapability $k, array $berubah): void
    {
        $galat = [];

        // `0` di baris lama = "lab tak mengklaim CMC" (ViscometerCapabilitySeeder); itu tidak
        // boleh DIBUAT lewat sini. Mengirim ulang nilai yang sama tidak dianggap perubahan.
        if (in_array('ketidakpastian_terbaik', $berubah, true) && (float) $k->ketidakpastian_terbaik <= 0.0) {
            $galat['ketidakpastian_terbaik'] = ['Ketidakpastian terbaik harus lebih besar dari 0.'];
        }

        if (in_array('faktor_cakupan', $berubah, true) && $k->dariAkreditasi() && (float) $k->faktor_cakupan !== 2.0) {
            $galat['faktor_cakupan'] = ['Baris lampiran akreditasi memakai faktor cakupan k = 2.'];
        }

        if (array_intersect(['range_min', 'range_max'], $berubah) !== []) {
            $min = $k->range_min;
            $maks = $k->range_max;

            if ($min !== null && $maks === null) {
                $galat['range_max'] = ['Batas atas wajib diisi bila batas bawah diisi.'];
            } elseif ($min !== null && $maks !== null && $min >= $maks) {
                $galat['range_max'] = ['Batas atas harus lebih besar dari batas bawah.'];
            }
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }
    }

    /**
     * Sesi lab ini yang akan MEMBACA CMC baru: belum disetujui, pada alat yang
     * bernama kemampuan sama. Hitungan saja (tanpa id/nama).
     *
     * @return array{sesi_belum_disetujui: int, per_status: array<string, int>}
     */
    private function dampak(CalibrationCapability $k): array
    {
        $perStatus = $this->sesiRiwayat($k)
            ->withoutTrashed()
            ->whereIn('status', [
                CalibrationSession::STATUS_DRAFT,
                CalibrationSession::STATUS_MENUNGGU_APPROVAL,
                CalibrationSession::STATUS_MENUNGGU_PENGESAHAN,
                CalibrationSession::STATUS_PERLU_REVISI,
            ])
            ->selectRaw('status, count(*) as jumlah')
            ->groupBy('status')
            ->pluck('jumlah', 'status')
            ->map(fn ($n): int => (int) $n)
            ->all();

        return ['sesi_belum_disetujui' => array_sum($perStatus), 'per_status' => $perStatus];
    }

    /** Sesi (termasuk draf terarsip) pada alat lab ini yang bernama kemampuan sama. */
    private function sesiRiwayat(CalibrationCapability $k)
    {
        return CalibrationSession::withTrashed()
            ->where('organization_id', $k->organization_id)
            ->whereHas('equipment', fn ($q) => $q->withTrashed()
                ->where('organization_id', $k->organization_id)
                ->where('nama_alat_kemampuan', $k->nama_alat));
    }

    /**
     * @param  array<string, mixed>|null  $lama
     * @param  array<string, mixed>  $baru
     */
    private function catat(CalibrationCapability $k, User $pelaku, string $aksi, ?array $lama, array $baru, string $alasan): void
    {
        AuditLog::create([
            'organization_id' => $k->organization_id,
            'entity_type' => $k->getTable(),
            'entity_id' => $k->getKey(),
            'action' => $aksi,
            'old_data' => $lama,
            'new_data' => $baru,
            'changed_by' => $pelaku->getKey(),
            'note' => AuditLog::catatan('Oleh '.$pelaku->role.' (Studio). Alasan: '.$alasan),
        ]);
    }

    /** @return array<string, mixed> */
    private function bentuk(CalibrationCapability $k): array
    {
        $k->loadMissing('category:id,kode,nama');

        return [
            'id' => $k->id,
            'kategori_kode' => $k->category?->kode,
            'kategori_nama' => $k->category?->nama,
            'nama_alat' => $k->nama_alat,
            'parameter' => $k->parameter,
            'range_min' => $k->range_min,
            'range_max' => $k->range_max,
            'range_note' => $k->range_note,
            'satuan' => $k->satuan,
            'ketidakpastian_terbaik' => $k->ketidakpastian_terbaik,
            'satuan_ketidakpastian' => $k->satuan_ketidakpastian,
            'faktor_cakupan' => $k->faktor_cakupan,
            'metode' => $k->metode,
            'keterangan' => $k->keterangan,
            'sumber' => $k->sumber,
            'tanpa_cmc' => $k->tanpaCmc(),
            'dari_akreditasi' => $k->dariAkreditasi(),
        ];
    }
}
