<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorksheetScanRequest;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\User;
use App\Models\WorksheetScan;
use App\Models\WorksheetScanCell;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Ocr\FormulirAsli;
use App\Services\Ocr\PemrosesScanLembarKerja;
use App\Services\Ocr\TemplateLembarKerja;
use App\Services\Ocr\ValidasiSel;
use App\Support\PengamanCitra;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * OCR TEMPLATE LOKAL — pindai lembar kerja tanpa layanan AI pihak ketiga.
 *
 * Bedanya sama `WorksheetExtractionController` (jalur AI Vision) bukan cuma
 * penyedia:
 *
 *  - Fotonya NGGAK pernah keluar dari infrastruktur lab. OCR-nya jalan di HP;
 *    yang nyampe ke server teks per sel + koordinat + skor mutu foto.
 *  - Nggak ada biaya per pindai.
 *  - Pemetaan angka ke sel pakai KUNCI EKSPLISIT dari template, bukan tebakan
 *    bentuk tabel. Kalau ada satu penjagaan yang gagal, seluruh lembar ditolak —
 *    bukan diisi sebagian.
 *
 * Yang NGGAK berubah: hasil pindai tetap usulan. `raw_measurements` lahir dari
 * `POST/PUT /calibrations` seperti biasa, sesudah teknisi mbetulin sel merah &
 * ngecek sel kuning. Kamera mempercepat input, bukan jadi syaratnya — kalau
 * pindai gagal, teknisi tetap bisa ngetik manual.
 */
class WorksheetScanController extends Controller
{
    /**
     * Selisih rasio sisi citra warp formulir asli terhadap halaman acuan yang
     * masih diterima `crop` (2 %). Ini penjaga TAMPILAN potongan, bukan ambang
     * vonis angka — vonisnya sudah diambil saat pindai diterima.
     */
    private const TOLERANSI_RASIO_HALAMAN = 0.02;

    public function __construct(
        private readonly TemplateLembarKerja $template,
        private readonly PemrosesScanLembarKerja $pemroses,
        private readonly FormulirAsli $formulirAsli,
    ) {}

    /**
     * Daftar template yang dikenal + mana yang geometrinya udah siap dipindai.
     *
     * Dipakai HP buat mutusin tombol kamera nyala atau nggak — jangan hardcode
     * daftarnya di aplikasi, soalnya alat baru nambah terus.
     *
     * Tiap entri membawa kunci `asli` (ADDITIVE, 14 Nov 2026): kesiapan formulir
     * ASLI lab untuk kode itu, jawaban yang sama dengan
     * `GET /worksheet-templates/{kode}?kertas=asli` tanpa alat — lihat
     * `FormulirAsli::ringkasanUntukDaftar()`. Beranda mobile memakainya supaya
     * tidak perlu satu panggilan `?kertas=asli` per kode.
     */
    public function templates(Request $request): JsonResponse
    {
        // Alat semu pembawa `organization_id`, sama seperti `template()` di
        // bawah. Tanpa ini `daftar()` membangun kedua puluh empat lembar tanpa
        // konteks, dan saringan organisasi di profil mati untuk semuanya
        // sekaligus — lihat [konteksOrganisasi] & `daftar()`.
        //
        // Konteks yang SAMA dipakai untuk `asli`: `?kertas=asli` tanpa
        // `equipment_id` memakainya juga, dan `$template` yang diteruskan sudah
        // dibangun dengan konteks itu — tidak ada pembangunan kedua.
        $konteks = $this->konteksOrganisasi($request);

        return response()->json([
            'data' => $this->template->daftar(
                $konteks,
                fn (CalibrationProfile $profil, array $template): array => [
                    'asli' => $this->formulirAsli->ringkasanUntukDaftar($profil, $konteks, $template),
                    // ADDITIVE (14 Des 2026): jalur AI (`POST /v1/pindai-lembar`) tidak butuh peta
                    // formulir — semua jenis yang punya lembar boleh dipindai lewatnya.
                    'boleh_ai' => $template['sel'] !== [],
                ],
            ),
        ]);
    }

    /**
     * Definisi lengkap satu template: kunci sel, aturan angka, dan geometri
     * (koordinat sel di lembar cetak).
     */
    public function template(Request $request, string $kode): JsonResponse
    {
        $data = $request->validate([
            'equipment_id' => ['sometimes', 'nullable', 'integer'],
            'jumlah_pengulangan' => ['sometimes', 'nullable', 'integer', 'between:2,10'],
            // `cetak` (bawaan) = lembar cetak bermarker+QR, kontrak lama.
            // `asli` = formulir SIDIK-FM-CAL asli lab, lihat [FormulirAsli].
            'kertas' => ['sometimes', 'nullable', 'string', 'in:cetak,asli'],
            // Formulir asli yang DIMINTA — kode FM yang dibaca HP dari kaki
            // kertas. Pemilih varian per sesi (piston 0528/0529, flowmeter
            // UFM/gravimetri); kosong = formulir bawaan alat. Jalur cetak
            // mengabaikannya.
            'kode_dokumen' => ['sometimes', 'nullable', 'string', 'max:40'],
            // Baca revisi formulir PERSIS versi ini (stempel pindai/sesi lama), bukan yang berlaku sekarang.
            'formulir_versi_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $alat = $this->alat($request, $data['equipment_id'] ?? null)
            ?? $this->konteksOrganisasi($request);

        if (($data['kertas'] ?? 'cetak') === 'asli') {
            $template = $this->formulirAsli->cari(
                $kode,
                $alat,
                $data['jumlah_pengulangan'] ?? null,
                $data['kode_dokumen'] ?? null,
                isset($data['formulir_versi_id']) ? (int) $data['formulir_versi_id'] : null,
            );

            // Alat ini punya peta, tapi tidak ada yang bisa dipilih untuknya
            // (varian lain, alat belum dikenal, peta kembar) — pesannya dari
            // `FormulirAsli::pilihPeta()`.
            if (is_string($template)) {
                abort(404, $template);
            }

            abort_if(
                $template === null,
                404,
                in_array($kode, $this->template->kodeTersedia(), true)
                    ? 'Formulir asli lab buat alat ini belum dipetakan. Pakai lembar cetak atau isi manual dulu.'
                    : 'Template lembar kerja nggak dikenal.',
            );

            return response()->json(['data' => $template]);
        }

        $template = $this->template->untukKode($kode, $alat, $data['jumlah_pengulangan'] ?? null);

        abort_if($template === null, 404, 'Template lembar kerja nggak dikenal.');

        return response()->json(['data' => $template]);
    }

    /**
     * Terima hasil pindai dari HP → vonis per sel.
     */
    public function store(WorksheetScanRequest $request): JsonResponse
    {
        $user = $request->user();
        $sesi = $this->sesiTervalidasi($request->input('calibration_session_id'), $user);
        // Urutannya sengaja: alat yang ditunjuk, lalu alat sesinya, baru
        // konteks organisasi. Yang terakhir cuma memasok saringan lab — dia
        // TIDAK boleh mendahului alat sungguhan, karena varian satuan per titik
        // dibaca dari alat itu.
        $alat = $this->alat($request, $request->input('equipment_id'))
            ?? $sesi?->equipment
            ?? $this->konteksOrganisasi($request);

        // Formulir ASLI lab memakai template dari `FormulirAsli` (konteks alat &
        // jumlah pengulangan sama dengan `template()`); sisanya jalur cetak.
        $versiId = $request->filled('formulir_versi_id') ? $request->integer('formulir_versi_id') : null;
        $template = $request->kertasAsli()
            ? $this->formulirAsli->untukKode(
                $request->string('template_id')->toString(),
                $alat,
                $request->input('jumlah_pengulangan'),
                null,
                $versiId,
            )
            : $this->template->untukKode(
                $request->string('template_id')->toString(),
                $alat,
                $request->input('jumlah_pengulangan'),
            );

        // Revisi formulir lain yang dipetakan (kode_dokumen baru dari Studio Formulir): bawaan alat tidak
        // menunjuknya, jadi coba kode yang terbaca di kertas. HANYA bila jalur bawaan tidak menemukan apa pun.
        if ($template === null && $request->kertasAsli() && $request->filled('kode_dokumen_terbaca')) {
            $template = $this->formulirAsli->untukKode(
                $request->string('template_id')->toString(),
                $alat,
                $request->input('jumlah_pengulangan'),
                $request->string('kode_dokumen_terbaca')->toString(),
            );
        }

        $hasil = $template === null
            ? [
                'ok' => false,
                'status' => PemrosesScanLembarKerja::TEMPLATE_TIDAK_DIKENALI,
                'alasan_gagal' => PemrosesScanLembarKerja::TEMPLATE_TIDAK_DIKENALI,
                'pesan' => $request->kertasAsli()
                    ? 'Formulir asli lab buat `'.$request->string('template_id')->toString().'` belum dikenal sistem.'
                    : 'Template lembar kerja `'.$request->string('template_id')->toString().'` nggak dikenal sistem.',
                'sel' => [],
                'tabel' => [],
                'ringkasan' => ['total_sel' => 0, 'hijau' => 0, 'kuning' => 0, 'merah' => 0, 'kosong' => 0],
            ]
            : $this->pemroses->proses($request->payload(), $template);

        // Citra ditulis SEBELUM transaksi dan dibuang lagi kalau transaksinya
        // batal — termasuk batal waktu commit. Disk tidak ikut di-rollback:
        // dulu `store()`-nya duduk di dalam transaksi, jadi pindai yang gagal
        // disimpan meninggalkan citra lembar kerja pelanggan tanpa satu baris
        // pun yang menunjuknya, dan `ocr:bersihkan-citra` cuma menyapu berkas
        // yang PUNYA baris. Dijaga
        // `WorksheetScanTest::test_citra_tidak_yatim_kalau_penyimpanan_pindai_batal_di_tengah`.
        $disk = (string) config('ocr.penyimpanan.disk', 'local');
        $folder = (string) config('ocr.penyimpanan.folder', 'worksheet-scans').'/'.now()->format('Y/m');
        $citra = [
            'citra_path' => $request->file('citra')?->store($folder, $disk) ?: null,
            'citra_warp_path' => $request->file('citra_warp')?->store($folder, $disk) ?: null,
        ];

        try {
            $scan = DB::transaction(fn (): WorksheetScan => $this->simpan($request, $user, $sesi, $template, $hasil, $citra));
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete(array_values(array_filter($citra)));

            throw $e;
        }

        // Semua kegagalan dicatat terstruktur — ini bahan buat nyetel ambang &
        // nyari tau kenapa teknisi di satu lokasi selalu gagal mindai.
        if (! $hasil['ok']) {
            Log::warning('ocr.scan_ditolak', [
                'scan_id' => $scan->id,
                'template_id' => $request->string('template_id')->toString(),
                'alasan' => $hasil['alasan_gagal'],
                'kualitas' => $request->input('kualitas'),
                'geometri' => $request->input('geometri'),
                'user_id' => $user->id,
            ]);

            return response()->json([
                'scan_id' => $scan->id,
                'status' => $hasil['status'],
                'message' => $hasil['pesan'],
                // Teknisi nggak boleh kejebak: gagal pindai = balik ke jalur
                // ngetik, bukan buntu.
                'fallback_manual' => true,
            ], 422);
        }

        // Scan yang LOLOS tapi banyak merahnya juga dicatat. Kalau cuma yang
        // ditolak yang kelihatan di log, pindai yang "berhasil" dengan separuh
        // sel merah bakal lewat tanpa jejak — padahal itu bentuk kegagalan yang
        // paling sering bikin teknisi diam-diam balik ngetik manual.
        if ($hasil['ringkasan']['merah'] > 0) {
            Log::info('ocr.scan_banyak_merah', [
                'scan_id' => $scan->id,
                'template_id' => $scan->template_id,
                'ringkasan' => $hasil['ringkasan'],
                'kualitas' => $request->input('kualitas'),
                'perangkat' => $request->input('perangkat'),
            ]);
        }

        return response()->json($this->bentukHasil($scan, $hasil), 201);
    }

    /**
     * Hasil pindai yang udah kesimpen — buat layar review yang dibuka lagi.
     */
    public function show(Request $request, WorksheetScan $worksheetScan): JsonResponse
    {
        $this->pastikanBolehLihat($request, $worksheetScan);

        return response()->json($this->bentukHasil($worksheetScan, [
            'status' => $worksheetScan->status,
            'tabel' => $worksheetScan->hasil['tabel'] ?? [],
            'ringkasan' => $worksheetScan->hasil['ringkasan'] ?? [],
        ]));
    }

    /**
     * Potongan gambar sel aslinya.
     *
     * Ini yang bikin layar review kepakai: teknisi nggak perlu percaya angka
     * hasil baca mesin, dia bandingin sama coretan aslinya di layar yang sama.
     * Tanpa ini, "cek sel kuning" artinya buka lembar kertasnya lagi — dan kalau
     * harus buka kertasnya, mending ngetik dari awal.
     */
    public function crop(Request $request, WorksheetScan $worksheetScan, string $kunci): Response
    {
        $this->pastikanBolehLihat($request, $worksheetScan);

        /** @var WorksheetScanCell|null $sel */
        $sel = $worksheetScan->cells()->where('kunci', $kunci)->first();

        abort_if($sel === null, 404, 'Sel nggak ketemu di hasil pindai ini.');

        $disk = Storage::disk((string) config('ocr.penyimpanan.disk', 'local'));
        $path = $worksheetScan->citra_warp_path;

        abort_if($path === null || ! $disk->exists($path), 404, 'Citra hasil pindai nggak tersimpan.');
        abort_if(! extension_loaded('gd'), 503, 'Server belum bisa motong citra (ekstensi GD nggak ada).');

        $kotak = $sel->kotak ?? [];
        // Lewat `PengamanCitra`: citra yang pikselnya melewati batas memori tidak didekode (fatal =
        // 500 polos), dan jatuh ke jawaban 422 yang sama dengan citra rusak.
        $gambar = PengamanCitra::dekode((string) $disk->get($path));

        abort_if($gambar === null, 422, 'Citra hasil pindai rusak.');

        if (($worksheetScan->hasil['kertas'] ?? null) === 'asli') {
            $kotak = $this->kotakPikselFormulirAsli($worksheetScan, $kotak, imagesx($gambar), imagesy($gambar));
        }

        // Margin biar teknisi lihat sedikit di luar kotak selnya — angka yang
        // ketulis mepet garis jadi nggak kepotong pas dibandingin.
        $margin = 6;
        $potong = @imagecrop($gambar, [
            'x' => max(0, (int) ($kotak['x'] ?? 0) - $margin),
            'y' => max(0, (int) ($kotak['y'] ?? 0) - $margin),
            'width' => max(1, (int) ($kotak['w'] ?? 1) + $margin * 2),
            'height' => max(1, (int) ($kotak['h'] ?? 1) + $margin * 2),
        ]);

        abort_if($potong === false, 422, 'Kotak sel di luar batas citra.');

        ob_start();
        imagejpeg($potong, null, 85);
        $isi = (string) ob_get_clean();

        imagedestroy($gambar);
        imagedestroy($potong);

        return response($isi, 200, [
            'Content-Type' => 'image/jpeg',
            // Citra data pelanggan — jangan disimpen proxy/CDN mana pun.
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * Kotak formulir asli disimpan TERNORMAL 0..1 terhadap halaman (geometri
     * PDF), bukan piksel. Citra warp formulir asli = halaman UTUH yang sudah
     * diratakan, resolusinya bebas — jadi potongannya kotak × ukuran citra.
     *
     * Penjaganya rasio sisi: citra yang cuma separuh lembar atau orientasinya
     * lain akan terpotong di tempat yang salah tanpa gejala, dan potongan yang
     * salah di layar review lebih buruk daripada tidak ada potongan.
     *
     * @param  array<string, mixed>  $kotak
     * @return array{x: float, y: float, w: float, h: float}
     */
    private function kotakPikselFormulirAsli(WorksheetScan $scan, array $kotak, int $lebar, int $tinggi): array
    {
        abort_if(
            ! isset($kotak['x'], $kotak['y'], $kotak['w'], $kotak['h']),
            422,
            'Butir ini nggak punya kotak di geometri formulir asli.',
        );

        $acuan = $scan->hasil['ukuran_referensi'] ?? null;
        $rasioAcuan = is_array($acuan) && (float) ($acuan['h'] ?? 0) > 0
            ? (float) ($acuan['w'] ?? 0) / (float) $acuan['h']
            : null;

        abort_if(
            $rasioAcuan === null || $rasioAcuan <= 0 || $tinggi <= 0
                || abs(($lebar / $tinggi) / $rasioAcuan - 1) > self::TOLERANSI_RASIO_HALAMAN,
            422,
            'Citra hasil pindai bukan halaman formulir utuh yang sudah diratakan — potongannya nggak bisa dipercaya.',
        );

        return [
            'x' => (float) $kotak['x'] * $lebar,
            'y' => (float) $kotak['y'] * $tinggi,
            'w' => (float) $kotak['w'] * $lebar,
            'h' => (float) $kotak['h'] * $tinggi,
        ];
    }

    /**
     * Angka yang AKHIRNYA dipakai teknisi → ground truth.
     *
     * Ini jantung feedback loop-nya, dan sengaja dipisah dari submit lembar
     * kerja: yang masuk sini cuma angka yang udah lewat mata orang. Ngumpulin
     * dataset dari tebakan mentah cuma bikin mesin belajar dari kesalahannya
     * sendiri.
     */
    public function koreksi(Request $request, WorksheetScan $worksheetScan): JsonResponse
    {
        $this->pastikanBolehLihat($request, $worksheetScan);

        $data = $request->validate([
            'koreksi' => ['required', 'array', 'min:1', 'max:600'],
            'koreksi.*.kunci' => ['required', 'string', 'max:120'],
            'koreksi.*.nilai_final' => ['sometimes', 'nullable', 'numeric'],
        ]);

        $sel = $worksheetScan->cells()->get()->keyBy('kunci');

        // Kotak centang formulir asli: ground truth-nya cuma 1 (dicentang) atau
        // 0 (kosong). Angka lain bukan koreksi tapi salah kirim, dan yang masuk
        // sini jadi dataset penyetel ambang centang.
        abort_if(
            ($worksheetScan->hasil['kertas'] ?? null) === 'asli'
                && collect($data['koreksi'])->contains(
                    static fn (array $k): bool => $sel->get($k['kunci'])?->tabel_id === 'centang'
                        && isset($k['nilai_final'])
                        && ! in_array((float) $k['nilai_final'], [0.0, 1.0], true),
                ),
            422,
            'Koreksi kotak centang cuma boleh 1 (dicentang) atau 0 (kosong).',
        );

        $tidakDikenal = [];
        $cocok = 0;
        $meleset = 0;

        DB::transaction(function () use ($data, $sel, $request, &$tidakDikenal, &$cocok, &$meleset): void {
            foreach ($data['koreksi'] as $k) {
                /** @var WorksheetScanCell|null $baris */
                $baris = $sel->get($k['kunci']);

                if ($baris === null) {
                    $tidakDikenal[] = $k['kunci'];

                    continue;
                }

                $final = array_key_exists('nilai_final', $k) && $k['nilai_final'] !== null
                    ? (float) $k['nilai_final']
                    : null;

                // "Cocok" dibandingin di angka, bukan di teks: "4,10" & "4.1"
                // itu bacaan yang sama benarnya.
                $sama = $baris->nilai !== null && $final !== null
                    && abs((float) $baris->nilai - $final) < 1e-9;

                if ($final !== null) {
                    $sama ? $cocok++ : $meleset++;
                }

                $baris->forceFill([
                    'nilai_final' => $final,
                    'cocok' => $final === null && $baris->nilai === null ? true : $sama,
                    'dikoreksi_oleh' => $request->user()->id,
                    'dikoreksi_pada' => now(),
                ])->save();
            }
        });

        return response()->json([
            'data' => [
                'scan_id' => $worksheetScan->id,
                'tercatat' => count($data['koreksi']) - count($tidakDikenal),
                'kunci_tidak_dikenal' => $tidakDikenal,
                // Angka mentah buat dashboard akurasi. Yang dipantau ketat:
                // sel HIJAU yang ternyata dikoreksi (false green) — lihat
                // docs/SPEC-ocr-template-lokal.md §7.
                'cocok' => $cocok,
                'meleset' => $meleset,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $template
     * @param  array<string, mixed>  $hasil
     * @param  array{citra_path: string|null, citra_warp_path: string|null}  $citra
     */
    private function simpan(
        WorksheetScanRequest $request,
        User $user,
        ?CalibrationSession $sesi,
        ?array $template,
        array $hasil,
        array $citra,
    ): WorksheetScan {
        $scan = WorksheetScan::create([
            'organization_id' => $user->organization_id,
            'calibration_session_id' => $sesi?->id,
            'user_id' => $user->id,
            'template_id' => $request->string('template_id')->toString(),
            'template_versi' => $request->integer('template_versi'),
            // Stempel revisi formulir Studio yang membaca pindai ini (null = berkas repo / jalur cetak).
            'formulir_versi_id' => $template['formulir_versi_id'] ?? null,
            'formulir_sha256' => $template['formulir_sha256'] ?? null,
            'pipeline_versi' => (string) config('ocr.pipeline_versi'),
            // Formulir asli punya ambang sendiri (jangkar teks, centang) di
            // atas ambang sel lama — versinya gabungan, sama dengan yang
            // diumumkan template ke HP.
            'aturan_versi' => $request->kertasAsli()
                ? FormulirAsli::aturanVersi()
                : (string) config('ocr.aturan_versi'),
            'status' => $hasil['status'],
            'alasan_gagal' => $hasil['alasan_gagal'],
            'pesan' => $hasil['pesan'],
            'total_sel' => $hasil['ringkasan']['total_sel'],
            'sel_hijau' => $hasil['ringkasan']['hijau'],
            'sel_kuning' => $hasil['ringkasan']['kuning'],
            'sel_merah' => $hasil['ringkasan']['merah'],
            'sel_kosong' => $hasil['ringkasan']['kosong'],
            'kualitas' => $request->input('kualitas'),
            'geometri' => $request->input('geometri'),
            'perangkat' => $request->input('perangkat'),
            // Kiriman mentah disimpen APA ADANYA, termasuk buat scan yang
            // ditolak. Justru yang ditolak yang paling berguna waktu ambangnya
            // mau disetel ulang — tanpa itu, satu-satunya bukti yang tersisa
            // adalah teknisi yang bilang "kameranya nggak jalan".
            'payload' => $request->payload(),
            'hasil' => $request->kertasAsli()
                ? $this->hasilFormulirAsli($template, $hasil)
                : [
                    'tabel' => $hasil['tabel'],
                    'ringkasan' => $hasil['ringkasan'],
                    'template_versi' => $template['versi'] ?? null,
                    'kode_dokumen' => $template['kode_dokumen'] ?? null,
                ],
            ...$citra,
            'diambil_pada' => $request->input('diambil_pada'),
        ]);

        // Formulir asli: isian Env. & centang ikut jadi baris sel — satu baris
        // per butir yang divonis, jadi koreksi, crop, dan `ocr:akurasi`
        // berlaku sama untuknya. Jalur cetak tidak punya keduanya.
        foreach ([...$hasil['sel'], ...($hasil['isian'] ?? []), ...($hasil['centang'] ?? [])] as $s) {
            $scan->cells()->create([
                'kunci' => $s['kunci'],
                'tabel_id' => $s['tabel_id'],
                // Centang TH-n tidak punya baris; kolomnya wajib terisi.
                'baris_ke' => $s['baris_ke'] ?? 0,
                'repeat_no' => $s['repeat_no'],
                'field_id' => $s['field_id'],
                'titik_ukur' => $s['titik_ukur'],
                'standard_id' => $s['standard_id'],
                'teks_mentah' => $s['teks_mentah'],
                'teks_normal' => $s['teks_normal'],
                'nilai' => $s['nilai'],
                'confidence_ocr' => $s['confidence_ocr'],
                'confidence_akhir' => $s['confidence_akhir'],
                'status' => $s['status'],
                'alasan' => $s['alasan'],
                'normalisasi' => $s['normalisasi'],
                'kotak' => $s['kotak'],
            ]);
        }

        return $scan;
    }

    /**
     * Isi `worksheet_scans.hasil` untuk formulir asli — di kolom JSON yang
     * sudah ada, tanpa kolom baru. `kertas` di sini yang memisahkan pindai asli
     * dari lembar cetak di `crop`, `koreksi`, `show`, dan `ocr:akurasi`.
     *
     * @param  array<string, mixed>|null  $template
     * @param  array<string, mixed>  $hasil
     * @return array<string, mixed>
     */
    private function hasilFormulirAsli(?array $template, array $hasil): array
    {
        return [
            'tabel' => $hasil['tabel'],
            'ringkasan' => $hasil['ringkasan'],
            'template_versi' => isset($template['revisi']) && is_numeric($template['revisi']) ? (int) $template['revisi'] : null,
            'kode_dokumen' => $template['kode_dokumen'] ?? null,
            'kertas' => 'asli',
            'revisi' => $template['revisi'] ?? null,
            'sumber_sha256' => $template['sumber_sha256'] ?? null,
            'mode_uji' => (bool) ($hasil['mode_uji'] ?? false),
            'isian' => $hasil['isian'] ?? [],
            'centang' => $hasil['centang'] ?? [],
            'geometri' => $hasil['geometri'] ?? null,
            // Kotak formulir asli ternormal 0..1 terhadap halaman ini — `crop`
            // butuh rasio sisinya untuk memastikan citra warp-nya halaman utuh.
            'ukuran_referensi' => $template['geometri']['ukuran_referensi'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $hasil
     * @return array<string, mixed>
     */
    private function bentukHasil(WorksheetScan $scan, array $hasil): array
    {
        $bentuk = $this->bentukHasilCetak($scan, $hasil);

        if (($scan->hasil['kertas'] ?? null) !== 'asli') {
            return $bentuk;
        }

        $modeUji = (bool) ($scan->hasil['mode_uji'] ?? false);

        return [
            ...$bentuk,
            'kertas' => 'asli',
            'mode_uji' => $modeUji,
            // Mode uji: tidak ada pindai formulir asli yang lolos tanpa mata
            // teknisi, termasuk yang semua butirnya kosong.
            'wajib_dicek' => $bentuk['wajib_dicek'] || $modeUji,
            'isian' => $scan->hasil['isian'] ?? [],
            'centang' => $scan->hasil['centang'] ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $hasil
     * @return array<string, mixed>
     */
    private function bentukHasilCetak(WorksheetScan $scan, array $hasil): array
    {
        return [
            'scan_id' => $scan->id,
            'status' => $hasil['status'],
            'template' => [
                'id' => $scan->template_id,
                'versi' => $scan->template_versi,
                'kode_dokumen' => $scan->hasil['kode_dokumen'] ?? null,
            ],
            'pipeline_versi' => $scan->pipeline_versi,
            'aturan_versi' => $scan->aturan_versi,
            'ringkasan' => $hasil['ringkasan'],
            'tabel' => $hasil['tabel'],
            // Ditegasin ke layar: sel merah nahan tombol simpan, sel kuning
            // nggak. Dihitung di server biar aturannya nggak beda-beda antar
            // versi APK.
            'boleh_auto_isi' => ($hasil['ringkasan']['merah'] ?? 0) === 0,
            'wajib_dicek' => ($hasil['ringkasan']['kuning'] ?? 0) > 0,
            'status_sel' => [
                ValidasiSel::HIJAU => 'valid, keyakinan tinggi — keisi otomatis',
                ValidasiSel::KUNING => 'keisi, wajib dicek teknisi',
                ValidasiSel::MERAH => 'nggak kebaca / nggak valid — isi manual',
                ValidasiSel::KOSONG => 'sel kosong di lembarnya',
            ],
        ];
    }

    /**
     * Alat buat template yang bentuknya ikut alat pelanggan. Dibatasi ke
     * organisasi pemakainya — id alat lab lain nggak boleh bisa dipakai buat
     * nengok bentuk lembar kerjanya.
     */
    private function alat(Request $request, mixed $equipmentId): ?Equipment
    {
        if ($equipmentId === null) {
            return null;
        }

        return Equipment::query()
            ->where('organization_id', $request->user()->organization_id)
            ->find((int) $equipmentId);
    }

    /**
     * Alat SEMU yang cuma membawa `organization_id` pemanggil.
     *
     * ## Kenapa null tidak boleh diteruskan
     *
     * `CalibrationProfile::masterStandarTertaut()` menyaring master standar
     * dengan `when($equipment?->organization_id !== null, ...)`. `when(false,
     * ...)` TIDAK memasang `where` apa pun, jadi `$alat` null berarti profilnya
     * memilih baris `standards` milik SEMUA lab — dan baris tabel template
     * membawa `standard_id` hasil pilihan itu. Teknisi lab A yang memanggil
     * `GET /api/worksheet-templates/{kode}` tanpa `equipment_id` menerima
     * template yang barisnya menunjuk kalibrator lab B, dan HP memakai id itu
     * apa adanya waktu mengirim hasil pindainya.
     *
     * Bentuk kebocoran yang SAMA sudah ditutup di
     * `CalibrationController::lembarKerja()` (lihat `LembarKerjaTidakBocorLintasLabTest`).
     * Ini pintu keduanya — lolos karena saringannya ada di profil, bukan di
     * controller, jadi tiap pemanggil baru harus mengingatnya sendiri.
     *
     * Sengaja TIDAK disimpan: dia cuma konteks saringan, bukan alat.
     */
    private function konteksOrganisasi(Request $request): Equipment
    {
        return new Equipment([
            'organization_id' => $request->user()->organization_id,
        ]);
    }

    /**
     * Sama aturannya kayak jalur AI Vision: sesi harus seorganisasi, dan teknisi
     * cuma boleh mindai lembar pekerjaannya sendiri.
     */
    private function sesiTervalidasi(mixed $sesiId, User $user): ?CalibrationSession
    {
        if ($sesiId === null) {
            return null;
        }

        $sesi = CalibrationSession::query()
            ->where('organization_id', $user->organization_id)
            ->findOrFail((int) $sesiId);

        abort_if(
            $user->role === User::ROLE_TEKNISI && $sesi->teknisi_id !== $user->id,
            403,
            'Cuma teknisi yang ngerjain sesi ini yang boleh mindai lembarnya.',
        );

        return $sesi;
    }

    private function pastikanBolehLihat(Request $request, WorksheetScan $scan): void
    {
        $user = $request->user();

        // TANPA pesan khusus: hasil pindai lab lain harus menjawab persis seperti ID yang
        // tidak ada (kalimat generik dari render 404 di bootstrap/app.php).
        abort_if($scan->organization_id !== $user->organization_id, 404);

        abort_if(
            $user->role === User::ROLE_TEKNISI && $scan->user_id !== $user->id,
            403,
            'Hasil pindai ini punya teknisi lain.',
        );
    }
}
