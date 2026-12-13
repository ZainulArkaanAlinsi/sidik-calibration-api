<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanSuntingan;
use App\Models\PaketAcuanVersi;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\AlurVersiAcuanDitolak;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Acuan\SuntingSelAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use App\Support\JsonKanonik;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Studio menyunting SEL Data Acuan — `/api/studio/data-acuan/*` (7 Des 2026).
 *
 * Hanya dua hal yang ditulis di sini: membuat DRAF dari versi berlaku sebuah
 * paket, dan mengubah satu sel draf itu. Mengajukan, mensimulasikan, menolak,
 * dan mengaktifkan tetap di rute `aplikasi:internal` (token Studio ditolak:
 * pengesahan butuh orang kedua, BR-08); suntingan tercatat dengan `user_id`
 * supaya `PemisahanWewenang` bisa menolak penyunting yang mengesahkan.
 *
 * Gerbang di routes: `studio` + `role:super_admin`, jalan SEBELUM binding.
 * Versi/paket lab lain → 404 (`PenjagaOrganisasi`). Urutan kunci basis data:
 * paket dulu, baru versi — sama dengan `AlurVersiAcuan` (tanpa deadlock).
 */
class StudioAcuanSuntingController extends Controller
{
    /** Penanda `rincian.jalur` pada log `dibuat` versi hasil pemulihan. */
    public const JALUR_PULIHKAN = 'pulihkan';

    public function __construct(
        private readonly CalibrationProfileRegistry $registry,
        private readonly PenentuVersiAcuan $penentu,
        private readonly SuntingSelAcuan $sunting,
    ) {}

    /** `POST paket/{kode}/draf` — draf `data` dari versi berlaku paket ini. */
    public function buatDraf(Request $request, string $kode): JsonResponse
    {
        $organisasi = (int) $request->user()->organization_id;
        $paket = PaketAcuan::query()->where('organization_id', $organisasi)->where('kode_profil', $kode)->first();
        abort_if($paket === null, 404, 'Paket data acuan tidak ditemukan.');

        $data = $request->validate([
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
        ], ['alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 3 karakter.']);

        $skema = $this->registry->untukPaketAcuan($paket->kode_profil)?->skemaAcuan();

        if ($skema === null) {
            return $this->tolak('skema_tidak_ada', 'Profil paket ini tidak punya skema data acuan di kode.');
        }

        try {
            return DB::transaction(function () use ($request, $paket, $organisasi, $data, $skema): JsonResponse {
                // Kunci paket dulu (urutan yang sama dengan AlurVersiAcuan).
                PaketAcuan::query()->whereKey($paket->id)->lockForUpdate()->first();

                $ada = PaketAcuanVersi::query()
                    ->where('paket_acuan_id', $paket->id)
                    ->where('jenis', PaketAcuanVersi::JENIS_DATA)
                    ->where('status', PaketAcuanVersi::STATUS_DRAF)
                    ->orderBy('id')
                    ->first();

                if ($ada !== null) {
                    return $this->json([
                        'message' => "Paket ini sudah punya draf v{$ada->nomor_versi}; sunting draf itu atau buang dulu.",
                        'kode' => 'draf_sudah_ada',
                        'versi_id' => $ada->id,
                        'nomor' => $ada->nomor_versi,
                    ], 409);
                }

                $dasar = $this->penentu->untukProfil($organisasi, $paket->kode_profil, now());

                if ($dasar === null) {
                    return $this->tolak('tidak_ada_versi_berlaku', 'Paket ini belum punya versi berlaku untuk dijadikan dasar draf.');
                }

                if ((int) $dasar->skema_versi !== (int) $skema['skema_versi']) {
                    return $this->tolak('skema_versi_beda', "Versi berlaku memakai skema v{$dasar->skema_versi}, kode sekarang v{$skema['skema_versi']}; draf tidak dibuat.");
                }

                $nomor = 1 + (int) $paket->versi()->where('jenis', PaketAcuanVersi::JENIS_DATA)->lockForUpdate()->max('nomor_versi');
                $shaDasar = PenentuVersiAcuan::sha256($dasar);

                // Salinan byte kanonik dasar; `isi_sha256` baru dikunci saat diajukan. Kunci tingkat atas yang
                // baru masuk ke berkas seed SESUDAH dasar disahkan (mis. `gravimetri` paket flowmeter) tidak ada
                // di dasar, jadi lembarnya tidak bisa disunting: dilengkapi dari berkas seed, nilainya = nilai
                // cadangan yang sudah dipakai hitungan versi dasar, jadi angka sesi tidak bergeser.
                [$isiDraf, $dilengkapi] = $this->lengkapiKunciBaru((string) $dasar->isi, (string) $skema['sumber_json']);

                $versi = PaketAcuanVersi::create([
                    'paket_acuan_id' => $paket->id,
                    'organization_id' => $paket->organization_id,
                    'jenis' => PaketAcuanVersi::JENIS_DATA,
                    'nomor_versi' => $nomor,
                    'status' => PaketAcuanVersi::STATUS_DRAF,
                    'isi' => $isiDraf,
                    'skema_versi' => $paket->skema_versi,
                    'dasar_versi_id' => $dasar->id,
                    'alasan' => $data['alasan'],
                    'rujukan' => [
                        ['jenis' => 'dasar', 'nilai' => PenentuVersiAcuan::label($dasar), 'catatan' => 'isi disalin dari versi berlaku (sha256 '.$shaDasar.')'
                            .($dilengkapi === [] ? '' : '; dilengkapi dari berkas seed: '.implode(', ', $dilengkapi))],
                    ],
                    'dibuat_oleh' => $request->user()->id,
                ]);

                AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_DRAF, $request->user()->id,
                    $data['alasan'],
                    sumber: ['asal' => 'studio_sunting_sel', 'dasar_versi_id' => $dasar->id, 'dasar_nomor' => $dasar->nomor_versi, 'isi_sha256' => $shaDasar],
                );

                return $this->json(['data' => $this->bentukVersi($versi, $paket)], 201);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->json([
                'message' => 'Nomor versi bentrok dengan permintaan lain yang bersamaan; coba lagi.',
                'kode' => 'nomor_versi_bentrok',
            ], 409);
        }
    }

    /**
     * Lengkapi isi dasar dengan kunci tingkat atas (bukan `_`) yang ada di berkas seed tapi belum di dasar.
     *
     * @return array{string, list<string>} [isi kanonik, kunci yang ditambahkan]
     */
    private function lengkapiKunciBaru(string $isiDasar, string $sumberJson): array
    {
        $berkas = database_path('data/'.$sumberJson);
        $dasar = json_decode($isiDasar, true);
        $seed = is_file($berkas) ? json_decode((string) file_get_contents($berkas), true) : null;

        if (! is_array($dasar) || ! is_array($seed)) {
            return [$isiDasar, []];
        }

        $baru = array_values(array_filter(
            array_keys(array_diff_key($seed, $dasar)),
            static fn (int|string $k): bool => ! str_starts_with((string) $k, '_'),
        ));

        if ($baru === []) {
            return [$isiDasar, []];
        }

        foreach (array_keys(array_diff_key($seed, $dasar)) as $k) {
            $dasar[$k] = $seed[$k];
        }

        return [JsonKanonik::serialisasi($dasar), array_map('strval', $baru)];
    }

    /** `PUT versi/{versi}/sel` — ubah SATU sel draf. */
    public function sunting(Request $request, PaketAcuanVersi $versi): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $versi);

        $data = $request->validate([
            'lembar' => ['required', 'string', 'max:64'],
            'kunci_baris' => ['present', 'nullable', 'string', 'max:128'],
            'kolom' => ['required', 'string', 'max:64'],
            'nilai' => ['present'],
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
            'base_isi_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'konfirmasi_kolom' => ['sometimes', 'boolean'],
        ], [
            'alasan.required' => 'Alasan wajib diisi.',
            'alasan.min' => 'Alasan minimal 3 karakter.',
            'base_isi_sha256.regex' => 'base_isi_sha256 harus 64 heksadesimal huruf kecil.',
        ]);

        try {
            return DB::transaction(function () use ($request, $versi, $data): JsonResponse {
                $v = $this->kunci($versi);

                if ($v->jenis !== PaketAcuanVersi::JENIS_DATA) {
                    return $this->tolak('jenis_tidak_didukung', 'Hanya versi data (lapis 1) yang bisa disunting di sini.');
                }

                if ($v->status !== PaketAcuanVersi::STATUS_DRAF) {
                    return $this->json([
                        'message' => "Hanya draf yang bisa disunting. Status sekarang: {$v->status}.",
                        'kode' => 'bukan_draf',
                        'rincian' => ['status' => $v->status],
                    ], 409);
                }

                $shaSekarang = JsonKanonik::sha256((string) $v->isi);

                if (! hash_equals($shaSekarang, $data['base_isi_sha256'])) {
                    return $this->json([
                        'message' => 'Draf sudah berubah sejak kamu memuatnya. Muat ulang isinya, lalu ulangi suntingan.',
                        'kode' => 'draf_berubah',
                        'hash_terbaru' => $shaSekarang,
                    ], 409);
                }

                $skema = $this->registry->untukPaketAcuan((string) $v->paketAcuan?->kode_profil)?->skemaAcuan();

                if ($skema === null) {
                    return $this->tolak('skema_tidak_ada', 'Profil paket ini tidak punya skema data acuan di kode.');
                }

                if ((int) $v->skema_versi !== (int) $skema['skema_versi']) {
                    return $this->tolak('skema_versi_beda', "Draf memakai skema v{$v->skema_versi}, kode sekarang v{$skema['skema_versi']}; tidak disunting.");
                }

                $hasil = $this->sunting->terapkan(
                    (string) $v->isi,
                    $skema,
                    $data['lembar'],
                    $data['kunci_baris'] ?? null,
                    $data['kolom'],
                    $request->json('nilai'),
                    $this->literalNilai($request),
                    (bool) ($data['konfirmasi_kolom'] ?? false),
                );

                $v->forceFill(['isi' => $hasil['isi'], 'lock_versi' => (int) $v->lock_versi + 1])->save();

                $lama = SuntingSelAcuan::teksNilai($hasil['lama']);
                $baru = SuntingSelAcuan::teksNilai($hasil['baru']);

                PaketAcuanSuntingan::create([
                    'paket_acuan_versi_id' => $v->id,
                    'lembar' => $data['lembar'],
                    'kunci_baris' => $hasil['kunci'],
                    'kolom' => $data['kolom'],
                    'nilai_lama' => $lama,
                    'nilai_baru' => $baru,
                    'sumber' => PaketAcuanSuntingan::SUMBER_KETIK,
                    'alasan' => $data['alasan'],
                    'user_id' => $request->user()->id,
                ]);

                $shaBaru = JsonKanonik::sha256($hasil['isi']);

                AlurVersiAcuan::catat($v, PaketAcuanLog::AKSI_SUNTING, PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DRAF,
                    $request->user()->id, $data['alasan'], rincian: [
                        'lembar' => $data['lembar'],
                        'kunci_baris' => $hasil['kunci'],
                        'kolom' => $data['kolom'],
                        'nilai_lama' => $lama,
                        'nilai_baru' => $baru,
                        'isi_sha256_sebelum' => $shaSekarang,
                        'isi_sha256_sesudah' => $shaBaru,
                    ]);

                return $this->json(['data' => [
                    'versi_id' => $v->id,
                    'isi_sha256' => $shaBaru,
                    'sel' => [
                        'lembar' => $data['lembar'],
                        'kunci_baris' => $hasil['kunci'],
                        'kolom' => $data['kolom'],
                        'nilai_lama' => $hasil['lama'],
                        'nilai_baru' => $hasil['baru'],
                    ],
                ]]);
            });
        } catch (AlurVersiAcuanDitolak $e) {
            return $this->json([
                'message' => $e->getMessage(),
                'kode' => $e->kode,
                ...($e->rincian === [] ? [] : ['rincian' => $e->rincian]),
            ], $e->status);
        }
    }

    /** `DELETE versi/{versi}` — membuang DRAF lewat `AlurVersiAcuan::tolak` (draf → dibuang; baris tetap ada). */
    public function buang(Request $request, PaketAcuanVersi $versi, AlurVersiAcuan $alur): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $versi);

        $data = $request->validate([
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
        ], ['alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 3 karakter.']);

        try {
            return DB::transaction(function () use ($request, $versi, $alur, $data): JsonResponse {
                // Kunci + periksa status di transaksi yang SAMA: `tolak()` pada versi
                // `diajukan` berarti menolak pengajuan, itu bukan urusan rute ini.
                $v = $this->kunci($versi);

                if ($v->status !== PaketAcuanVersi::STATUS_DRAF) {
                    return $this->json([
                        'message' => "Hanya draf yang bisa dibuang. Status sekarang: {$v->status}.",
                        'kode' => 'bukan_draf',
                        'rincian' => ['status' => $v->status],
                    ], 409);
                }

                $hasil = $alur->tolak($v, $request->user(), $data['alasan']);

                return $this->json(['data' => ['versi_id' => $hasil->id, 'status' => $hasil->status]]);
            });
        } catch (AlurVersiAcuanDitolak $e) {
            return $this->json(['message' => $e->getMessage(), 'kode' => $e->kode], $e->status);
        }
    }

    /**
     * `POST versi/{versi}/simpan-langsung` — keputusan pemilik 9 Des 2026:
     * simpan = berlaku SEKARANG untuk sesi baru, oleh satu orang, setelah
     * dampaknya ditinjau (`simulasi_id` yang ditampilkan dikirim balik).
     * Seluruh aturan ada di `AlurVersiAcuan::simpanLangsung`.
     */
    public function simpanLangsung(Request $request, PaketAcuanVersi $versi, AlurVersiAcuan $alur): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $versi);

        $data = $request->validate([
            'simulasi_id' => ['required', 'integer', 'min:1'],
            'alasan' => ['required', 'string', 'min:10', 'max:'.AlasanAksi::MAKS],
            'pengakuan' => ['sometimes', 'array'],
            'pengakuan.*' => ['nullable', 'string', 'max:2000'],
        ], ['alasan.min' => 'Alasan minimal 10 karakter.']);

        try {
            $hasil = $alur->simpanLangsung(
                $versi,
                $request->user(),
                (int) $data['simulasi_id'],
                $data['alasan'],
                array_map('strval', array_filter($data['pengakuan'] ?? [], 'is_string')),
            );
        } catch (AlurVersiAcuanDitolak $e) {
            return $this->json(['message' => $e->getMessage(), 'kode' => $e->kode, ...($e->rincian === [] ? [] : ['rincian' => $e->rincian])], $e->status);
        }

        return $this->json([
            'message' => "Versi v{$hasil->nomor_versi} aktif, berlaku mulai {$hasil->berlaku_mulai?->toDateString()} untuk sesi baru.",
            'data' => [
                'versi_id' => $hasil->id,
                'paket' => $hasil->paketAcuan?->kode_profil,
                'nomor' => $hasil->nomor_versi,
                'status' => $hasil->status,
                'berlaku_mulai' => $hasil->berlaku_mulai?->toDateString(),
                'simulasi_id' => (int) $data['simulasi_id'],
                'jalur' => AlurVersiAcuan::JALUR_SATU_ORANG,
            ],
        ]);
    }

    /**
     * `POST paket/{kode}/pulihkan` — "Kembalikan ke setelan awal" (13 Des 2026).
     *
     * `target` = `awal` (isi versi 1 paket ini) atau id versi `aktif`/`pensiun` paket yang sama.
     * Lahir DRAF baru berisi salinan byte isi target, lalu simulasi, lalu `simpanLangsung` —
     * jalur resmi yang sama dengan simpan biasa, jadi log, sha256, stempel, dan pensiun versi
     * lama konsisten. Versi lama TIDAK diubah/dihapus; sesi yang sudah dihitung tetap
     * memegang versi stempelnya. Log `dibuat` mencatat `jalur: pulihkan` + versi sumber, dan
     * alasan log ajukan/sahkan diawali "Pulihkan ke …". Bila langkah sesudah draf gagal,
     * draf dibuang supaya tidak menghalangi draf berikutnya.
     */
    public function pulihkan(Request $request, string $kode, AlurVersiAcuan $alur): JsonResponse
    {
        $organisasi = (int) $request->user()->organization_id;
        $paket = PaketAcuan::query()->where('organization_id', $organisasi)->where('kode_profil', $kode)->first();
        abort_if($paket === null, 404, 'Paket data acuan tidak ditemukan.');

        $data = $request->validate([
            'target' => ['required', fn (string $a, mixed $v, \Closure $gagal) => ($v === 'awal' || (ctype_digit((string) $v) && (int) $v > 0))
                ? null : $gagal('target harus "awal" atau id versi (angka).')],
            'alasan' => ['required', 'string', 'min:10', 'max:'.AlasanAksi::MAKS],
            'pengakuan' => ['sometimes', 'array'],
            'pengakuan.*' => ['nullable', 'string', 'max:2000'],
        ], ['alasan.required' => 'Alasan wajib diisi.', 'alasan.min' => 'Alasan minimal 10 karakter.']);

        $skema = $this->registry->untukPaketAcuan($paket->kode_profil)?->skemaAcuan();

        if ($skema === null) {
            return $this->tolak('skema_tidak_ada', 'Profil paket ini tidak punya skema data acuan di kode.');
        }

        $sumber = PaketAcuanVersi::query()
            ->where('paket_acuan_id', $paket->id)
            ->where('organization_id', $organisasi)
            ->where('jenis', PaketAcuanVersi::JENIS_DATA)
            ->with('paketAcuan');

        $sumber = $data['target'] === 'awal'
            ? $sumber->where('nomor_versi', 1)->first()
            : $sumber->whereKey($data['target'])->first();

        abort_if($sumber === null, 404, 'Versi target tidak ditemukan di paket ini.');

        if (! in_array($sumber->status, [PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_PENSIUN], true)) {
            return $this->tolak('target_belum_berlaku', "Versi target berstatus {$sumber->status}; hanya versi yang pernah berlaku yang bisa dipulihkan.");
        }

        if ((int) $sumber->skema_versi !== (int) $skema['skema_versi']) {
            return $this->tolak('skema_versi_beda', "Versi target memakai skema v{$sumber->skema_versi}, kode sekarang v{$skema['skema_versi']}; tidak dipulihkan.");
        }

        // Simulasi menghitung ulang semua sesi profil dalam request ini; batas web 30 s bisa
        // memotongnya di tengah dan meninggalkan draf yatim. Hanya request web (lihat
        // HitungWorkbookController): di konsol set_time_limit berlaku seproses.
        if (! app()->runningInConsole()) {
            @set_time_limit(180);
        }

        $label = PenentuVersiAcuan::label($sumber);
        $shaTarget = JsonKanonik::sha256((string) $sumber->isi);
        $alasanLog = "Pulihkan ke {$label}: {$data['alasan']}";

        try {
            $draf = DB::transaction(function () use ($request, $paket, $organisasi, $sumber, $label, $shaTarget, $data): PaketAcuanVersi|JsonResponse {
                PaketAcuan::query()->whereKey($paket->id)->lockForUpdate()->first();

                $ada = PaketAcuanVersi::query()
                    ->where('paket_acuan_id', $paket->id)
                    ->where('jenis', PaketAcuanVersi::JENIS_DATA)
                    ->where('status', PaketAcuanVersi::STATUS_DRAF)
                    ->first();

                if ($ada !== null) {
                    return $this->json([
                        'message' => "Paket ini sudah punya draf v{$ada->nomor_versi}; simpan atau buang dulu sebelum memulihkan.",
                        'kode' => 'draf_sudah_ada',
                        'versi_id' => $ada->id,
                        'nomor' => $ada->nomor_versi,
                    ], 409);
                }

                $dasar = $this->penentu->untukProfil($organisasi, $paket->kode_profil, now());

                if ($dasar === null) {
                    return $this->tolak('tidak_ada_versi_berlaku', 'Paket ini belum punya versi berlaku.');
                }

                $shaDasar = PenentuVersiAcuan::sha256($dasar);

                if (hash_equals($shaDasar, $shaTarget)) {
                    return $this->tolak('sudah_sama', 'Isi versi berlaku sudah sama dengan target; tidak ada yang dipulihkan.');
                }

                $nomor = 1 + (int) $paket->versi()->where('jenis', PaketAcuanVersi::JENIS_DATA)->lockForUpdate()->max('nomor_versi');

                $versi = PaketAcuanVersi::create([
                    'paket_acuan_id' => $paket->id,
                    'organization_id' => $paket->organization_id,
                    'jenis' => PaketAcuanVersi::JENIS_DATA,
                    'nomor_versi' => $nomor,
                    'status' => PaketAcuanVersi::STATUS_DRAF,
                    'isi' => (string) $sumber->isi,
                    'skema_versi' => $paket->skema_versi,
                    'dasar_versi_id' => $dasar->id,
                    'alasan' => $data['alasan'],
                    'rujukan' => [
                        ['jenis' => 'pulihkan', 'nilai' => $label, 'catatan' => 'isi disalin dari versi #'.$sumber->id.' (sha256 '.$shaTarget.')'],
                    ],
                    'dibuat_oleh' => $request->user()->id,
                ]);

                AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_DRAF, $request->user()->id,
                    "Pulihkan ke {$label}: {$data['alasan']}",
                    sumber: ['asal' => 'studio_pulihkan', 'sumber_versi_id' => $sumber->id, 'sumber_nomor' => $sumber->nomor_versi, 'isi_sha256' => $shaTarget],
                    rincian: [
                        'jalur' => self::JALUR_PULIHKAN,
                        'target' => $data['target'],
                        'sumber_versi_id' => $sumber->id,
                        'sumber_nomor' => $sumber->nomor_versi,
                        'dasar_versi_id' => $dasar->id,
                        'isi_sha256_sebelum' => $shaDasar,
                        'isi_sha256_sesudah' => $shaTarget,
                    ],
                );

                return $versi;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->json(['message' => 'Nomor versi bentrok dengan permintaan lain yang bersamaan; coba lagi.', 'kode' => 'nomor_versi_bentrok'], 409);
        }

        if ($draf instanceof JsonResponse) {
            return $draf;
        }

        try {
            $sim = $alur->simulasikan($draf, $request->user());
            $pengakuan = array_map('strval', array_filter($data['pengakuan'] ?? [], 'is_string'));

            // Butir "bersama" (paket/varian lain ikut terbaca) diakui otomatis dengan alasan
            // pemulihan. Butir yang menyentuh sertifikat terbit atau sesi gagal hitung TIDAK:
            // klien wajib melihat ringkasannya lalu mengirim `pengakuan` sendiri.
            $belumDiakui = [];

            foreach (AlurVersiAcuan::butirWajibDiakui($sim) as $butir) {
                if (mb_strlen(trim($pengakuan[$butir] ?? '')) >= 10) {
                    continue;
                }

                if (in_array($butir, [AlurVersiAcuan::AKUI_TERBIT, AlurVersiAcuan::AKUI_SESI_GAGAL], true)) {
                    $belumDiakui[] = $butir;
                } else {
                    $pengakuan[$butir] = $alasanLog;
                }
            }

            if ($belumDiakui !== []) {
                throw new AlurVersiAcuanDitolak(
                    'pengakuan_wajib',
                    'Pemulihan mengubah sertifikat terbit atau ada sesi gagal dihitung. Baca ringkasan simulasi, lalu kirim ulang dengan `pengakuan` per butir (min. 10 karakter).',
                    ['butir' => $belumDiakui, 'ringkasan' => $sim->ringkasan ?? []],
                );
            }

            $hasil = $alur->simpanLangsung($draf, $request->user(), (int) $sim->id, $alasanLog, $pengakuan);
        } catch (\Throwable $e) {
            // Draf yatim menghalangi draf berikutnya; buang (baris tetap ada, tercatat di log).
            try {
                $alur->tolak($draf->fresh() ?? $draf, $request->user(), 'Pemulihan gagal: '.mb_substr($e->getMessage(), 0, 200));
            } catch (\Throwable) {
                // draf sudah berubah status; biarkan galat asli yang dilaporkan
            }

            if ($e instanceof AlurVersiAcuanDitolak) {
                return $this->json(['message' => $e->getMessage(), 'kode' => $e->kode, ...($e->rincian === [] ? [] : ['rincian' => $e->rincian])], $e->status);
            }

            throw $e;
        }

        return $this->json([
            'message' => "Dipulihkan ke {$label}: versi v{$hasil->nomor_versi} aktif, berlaku mulai {$hasil->berlaku_mulai?->toDateString()} untuk sesi baru.",
            'data' => [
                'versi_id' => $hasil->id,
                'paket' => $paket->kode_profil,
                'nomor' => $hasil->nomor_versi,
                'status' => $hasil->status,
                'berlaku_mulai' => $hasil->berlaku_mulai?->toDateString(),
                'isi_sha256' => JsonKanonik::sha256((string) $hasil->isi),
                'sumber_versi_id' => $sumber->id,
                'simulasi_id' => (int) $sim->id,
                'jalur' => self::JALUR_PULIHKAN,
            ],
        ]);
    }

    /**
     * `GET versi/{versi}/hash` — hash isi SEKARANG (basis `base_isi_sha256`).
     * Rute baca `/data-acuan/versi/{v}` mengisi `isi_sha256` hanya sesudah
     * diajukan, jadi klien yang memuat ulang sebuah draf butuh jalan ini.
     */
    public function hash(Request $request, PaketAcuanVersi $versi): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $versi);

        return $this->json(['data' => [
            'versi_id' => $versi->id,
            'status' => $versi->status,
            'isi_sha256' => JsonKanonik::sha256((string) $versi->isi),
        ]]);
    }

    // ─────────────────────────────────────────────────────────────────────────

    /** Paket lalu versi, dikunci (urutan sama dengan AlurVersiAcuan::kunci). */
    private function kunci(PaketAcuanVersi $versi): PaketAcuanVersi
    {
        $paketId = PaketAcuanVersi::query()->whereKey($versi->id)->value('paket_acuan_id');

        PaketAcuan::withTrashed()->whereKey($paketId)->lockForUpdate()->first();

        return PaketAcuanVersi::query()->with('paketAcuan')->lockForUpdate()->findOrFail($versi->id);
    }

    /** @return array<string, mixed> */
    private function bentukVersi(PaketAcuanVersi $v, PaketAcuan $paket): array
    {
        return [
            'versi_id' => $v->id,
            'paket' => $paket->kode_profil,
            'nomor' => $v->nomor_versi,
            'status' => $v->status,
            'dasar_versi_id' => $v->dasar_versi_id,
            'isi_sha256' => JsonKanonik::sha256((string) $v->isi),
        ];
    }

    /**
     * Teks literal `nilai` dari badan JSON apa adanya (tingkat atas), supaya
     * angka yang kehilangan digit saat jadi float bisa ditolak. Null bila
     * `nilai` bukan literal angka atau badan bukan JSON objek.
     */
    private function literalNilai(Request $request): ?string
    {
        $mentah = $request->getContent();
        $n = strlen($mentah);
        $i = 0;
        $ws = static function () use (&$i, $mentah, $n): void {
            while ($i < $n && strpbrk($mentah[$i], " \t\r\n") !== false) {
                $i++;
            }
        };
        $lewatiString = static function () use (&$i, $mentah, $n): string {
            $awal = $i;
            $i++;

            while ($i < $n && $mentah[$i] !== '"') {
                $i += $mentah[$i] === '\\' ? 2 : 1;
            }

            $i++;

            return substr($mentah, $awal, $i - $awal);
        };

        $ws();

        if ($i >= $n || $mentah[$i] !== '{') {
            return null;
        }

        $i++;
        $hasil = null;

        while ($i < $n) {
            $ws();

            if ($i >= $n || $mentah[$i] === '}') {
                break;
            }

            if ($mentah[$i] === ',') {
                $i++;

                continue;
            }

            if ($mentah[$i] !== '"') {
                return null;
            }

            try {
                $kunci = json_decode($lewatiString(), true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }

            $ws();

            if ($i >= $n || $mentah[$i] !== ':') {
                return null;
            }

            $i++;
            $ws();
            $awal = $i;

            if ($i < $n && $mentah[$i] === '"') {
                $lewatiString();
                $literal = null;
            } elseif ($i < $n && ($mentah[$i] === '{' || $mentah[$i] === '[')) {
                $dalam = 0;

                while ($i < $n) {
                    $c = $mentah[$i];

                    if ($c === '"') {
                        $lewatiString();

                        continue;
                    }

                    $dalam += ($c === '{' || $c === '[') ? 1 : (($c === '}' || $c === ']') ? -1 : 0);
                    $i++;

                    if ($dalam === 0) {
                        break;
                    }
                }

                $literal = null;
            } else {
                while ($i < $n && strpbrk($mentah[$i], ",}] \t\r\n") === false) {
                    $i++;
                }

                $literal = substr($mentah, $awal, $i - $awal);
                $literal = preg_match('/^-?\d+(\.\d+)?([eE][+-]?\d+)?$/', $literal) === 1 ? $literal : null;
            }

            if ($kunci === 'nilai') {
                $hasil = $literal; // kunci ganda: yang terakhir menang, seperti json_decode
            }
        }

        return $hasil;
    }

    private function tolak(string $kode, string $pesan, int $status = 422): JsonResponse
    {
        return $this->json(['message' => $pesan, 'kode' => $kode], $status);
    }

    /** @param  array<string, mixed>  $data */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
