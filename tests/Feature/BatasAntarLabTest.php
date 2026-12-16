<?php

namespace Tests\Feature;

use App\Models\CalibrationMethod;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\DokumenBacaan;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Folder;
use App\Models\FolderFile;
use App\Models\Formula;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Models\Penugasan;
use App\Models\Room;
use App\Models\Standard;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Models\WorkbookMasterLembar;
use App\Models\WorksheetScan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Batas antar lab, disapu ke SELURUH endpoint `show`, bukan satu per satu.
 *
 * ## Kenapa berkas ini ada
 *
 * `ScopeOrganisasiKemampuanTest` menjaga satu model — `CalibrationCapability`,
 * satu-satunya tempat bug ini pernah beneran kejadian. Yang nggak ada sampai
 * sekarang: sesuatu yang menangkap endpoint BARU yang lupa menyaring.
 *
 * Penyaringan organisasi di proyek ini ditegakkan TANGAN, per query. Nggak ada
 * global scope di model — 18 dari 19 model ber-`organization_id` nggak punya
 * penjaga di lapisan model sama sekali. Jadi endpoint ke-18 yang ditulis besok
 * aman cuma kalau yang menulisnya ingat. Berkas ini yang bikin "lupa" jadi
 * merah, bukan jadi bocor.
 *
 * Harganya tertulis di docblock `ScopeOrganisasiKemampuanTest`, dan itu bukan
 * kebocoran "lihat data" biasa: **angka CMC lab A jadi lantai ketidakpastian di
 * sertifikat lab B** — sertifikatnya terbit normal, PASS/FAIL-nya wajar, dan
 * yang salah cuma angka di dokumen yang menyatakan dirinya terakreditasi.
 *
 * ## Kenapa 404 yang ditegakkan, bukan 403
 *
 * Seluruh 20 endpoint di sini SUDAH memulangkan 404 buat akses lintas lab —
 * diukur, bukan dikira. Nol bocor.
 *
 * Dan 404 memang jawaban yang lebih rapat daripada 403. 403 bilang "barangnya
 * ADA, kamu saja yang nggak boleh" — itu oracle keberadaan: penyerang yang
 * menyisir id belajar id mana yang nyata, dan dari situ dia tahu lab sebelah
 * punya berapa pelanggan dan berapa sertifikat. 404 nggak membocorkan apa pun.
 *
 * Yang dijaga di sini sebenarnya SATU: jangan pernah 200. Kode persisnya
 * dikunci di [STATUS_TOLAK] supaya kalau suatu hari diputuskan pindah ke 403,
 * yang berubah satu baris — bukan dua puluh test.
 */
class BatasAntarLabTest extends TestCase
{
    use RefreshDatabase;

    /** Jawaban yang WAJIB keluar buat akses lintas lab. Lihat docblock kelas. */
    private const STATUS_TOLAK = 404;

    /**
     * Route berparam yang SENGAJA nggak ikut disapu, berikut alasannya.
     *
     * Ditulis satu-satu supaya nggak ada yang lolos diam-diam: route baru yang
     * nggak masuk daftar kasus DAN nggak masuk daftar ini bikin
     * [test_tiap_route_berparam_kesapu_atau_punya_alasan] merah.
     *
     * @var array<string, string>
     */
    private const DIKECUALIKAN = [
        // Verifikasi QR di sertifikat cetak. Memang publik dan memang lintas
        // organisasi — pelanggan & asesor membukanya tanpa login, dan tokennya
        // yang jadi otorisasi. Menyaring organisasi di sini justru merusak.
        'api/verify/{qr_token}' => 'verifikasi publik, token yang jadi otorisasi',

        // Dicari pakai KODE katalog (`ph_meter`, `oven`), bukan id milik lab.
        // Bentuk lembar kerja sama buat semua lab — itu turunan profil, bukan
        // data pelanggan.
        'api/categories/{kode}' => 'katalog by kode, bukan data milik lab',
        'api/worksheet-templates/{kode}' => 'katalog by kode, bukan data milik lab',

        // ---- Nggak bisa DIBUKTIKAN di sini, tapi sudah DIBACA kodenya. ----
        //
        // Keduanya memulangkan 404 buat pemiliknya sendiri, karena yang
        // ditagih bukan cuma baris DB tapi BERKAS atau SEL yang beneran ada.
        // Kontrol pemilik di [test_admin_lab_a_nggak_bisa_baca_punya_lab_b]
        // sengaja meledak buat kasus begitu: 404 yang keluar soal berkas, bukan
        // soal lab, jadi memasukkannya ke sapuan berarti menanam kasus yang
        // hijau selamanya tanpa pernah menguji apa pun.
        //
        // Karena nggak bisa dibuktikan, penjaganya dibaca langsung:
        //
        //  - `CertificateController::download` dan `::exportExcel` sama-sama
        //    memanggil `pastikanBolehLihat()` di baris PERTAMA, dan di dalamnya
        //    `pastikanSatuOrganisasi()` membanding `organization_id` — jauh
        //    sebelum `Storage::exists()` disentuh. Jadi urutannya benar: yang
        //    beda lab ditolak duluan, bukan sesudah ketahuan berkasnya ada.
        //  - Kalau suatu hari factory sertifikat sanggup membangkitkan PDF &
        //    Excel beneran, dua baris ini dipindah balik ke `endpointShow()`.
        'api/certificates/{certificate}/download' => 'butuh PDF nyata; penjaga dibaca manual — pastikanBolehLihat() di baris pertama',
        'api/studio/sertifikat/{certificate}/unduh' => 'butuh PDF nyata; controller sama dengan certificates/download — pastikanBolehLihat() di baris pertama; lab lain 404 diuji StudioUnduhSertifikatTest',
        'api/certificates/{certificate}/excel' => 'butuh Excel nyata; penjaga dibaca manual — pastikanBolehLihat() di baris pertama',

        // Butuh satu baris `worksheet_scan_cells` + citra crop-nya. Tanpa itu
        // 404-nya soal sel, bukan soal lab.
        'api/worksheet-scans/{worksheetScan}/sel/{kunci}/crop' => 'butuh sel & citra crop nyata',

        // Studio tahap C (14 Okt): id gambar = 32 hex sha256 gambar + byte
        // terenkripsi di disk — sapuan mengisi parameter dengan id angka, jadi
        // pemiliknya pun 404. `PenjagaOrganisasi::pastikanSatu()` di baris
        // pertama; lab lain → 404 diuji dengan gambar nyata di
        // `StudioGambarWorkbookTest::test_izin_gambar_sama_dengan_baca_workbook`.
        'api/studio/workbook/{workbook}/berkas' => 'master CSV dijawab 409 (bukan 404) buat pemiliknya dan sapuan memakai id yang sama — isolasi diuji StudioBerkasAsliTest::test_lab_lain_404',
        'api/studio/workbook/{workbook}/gambar/{gambar}' => 'butuh gambar nyata (id sha256); isolasi diuji StudioGambarWorkbookTest',

        // Studio kelola alat (26 Nov 2026): gerbangnya `role:super_admin`, sedangkan
        // sapuan ini bertindak sebagai admin lab (403 sebelum organisasi ditanya),
        // jadi hijau karena alasan yang salah. Alat lab lain → 404 untuk super admin
        // diuji `StudioAlatApiTest` dengan data nyata di dua lab.
        'api/studio/bayangan-lembar/{calibration}' => 'hanya sesi Micrometer (selain itu 404, juga buat pemiliknya) dan butuh super_admin — isolasi diuji BayanganLembarMicrometerTest::test_rute_hanya_super_admin_lab_pemilik_sesi',
        'api/studio/equipments/{equipment}' => 'butuh peran super_admin (admin 403) — isolasi diuji StudioAlatApiTest',

        // Studio P1 pengelolaan (6 Des 2026): sama — gerbang `role:super_admin`, sapuan ini
        // bertindak sebagai admin. Lab lain → 404 diuji dengan data nyata di dua lab.
        'api/studio/customers/{customer}' => 'butuh peran super_admin (admin 403) — isolasi diuji StudioPelangganApiTest',
        'api/studio/data/{tabelData}' => 'daftar tabel putih, SELALU lab pemilik token dan super_admin saja (admin 403) — isolasi diuji StudioDataGenerikTest',
        'api/studio/data/{tabelData}/{barisData}' => 'butuh peran super_admin (admin 403) — isolasi diuji StudioDataGenerikTest::test_lab_lain_404_dan_kode_ganda_422_dan_relasi_lintas_lab_ditolak',
        'api/studio/kemampuan/{capability}' => 'butuh peran super_admin (admin 403) — isolasi diuji StudioKemampuanApiTest',
        'api/studio/standards/{standard}' => 'butuh peran super_admin (admin 403) — isolasi diuji StudioStandarApiTest',
        'api/studio/lembar-kerja/{profil}' => 'param = kode profil alat (bukan id milik lab); bentuk & versi selalu lab pemilik token, super_admin saja — isolasi diuji StudioLembarKerjaTest::test_isolasi_organisasi',
        'api/studio/lembar-kerja/{profil}/riwayat' => 'param = kode profil alat (bukan id milik lab); riwayat selalu lab pemilik token, super_admin saja — isolasi diuji StudioLembarKerjaTest::test_isolasi_organisasi',
        'api/studio/alat-standar/{kode}' => 'param = kode profil alat (bukan id milik lab); daftar selalu lab pemilik token, super_admin saja — isolasi diuji StandarProfilTertautTest::test_isolasi_lab_lain_dan_peran',
        'api/studio/data-acuan/versi/{versi}/hash' => 'butuh peran super_admin (admin 403) — isolasi diuji StudioAcuanSuntingApiTest::test_lab_lain_dijawab_404_untuk_semua_rute',

        // Rute APLIKASI PELANGGAN (slice F). Batasnya PERUSAHAAN, bukan lab:
        // token internal (admin lab mana pun) sudah ditolak `aplikasi:pelanggan`
        // sebelum organisasi sempat ditanya, jadi sapuan di sini hijau karena
        // alasan yang salah. Isolasinya disapu `Pelanggan\IsolasiPerusahaanTest`
        // (ID milik perusahaan lain → 404), dan saringan lab-nya ada di satu
        // tempat: `App\Support\Pelanggan\LingkupData` (customer_id + organization_id).
        'api/pelanggan/v1/alat/{alat}' => 'rute pelanggan — disapu IsolasiPerusahaanTest',
        'api/pelanggan/v1/sertifikat/{sertifikat}' => 'rute pelanggan — disapu IsolasiPerusahaanTest',
        'api/pelanggan/v1/sertifikat/{sertifikat}/unduh' => 'rute pelanggan — disapu IsolasiPerusahaanTest',
        'api/pelanggan/v1/paket/{paket}' => 'rute pelanggan — disapu IsolasiPerusahaanTest',
        // Permintaan kalibrasi (30 Sep) — batasnya perusahaan, bukan lab.
        'api/pelanggan/v1/permintaan/{permintaan}' => 'rute pelanggan — disapu IsolasiPerusahaanTest',
        'api/pelanggan/v1/permintaan/{permintaan}/pesan' => 'rute pelanggan — disapu IsolasiPerusahaanTest',
        // Koreksi & foto pelat nama (1 Okt, §42) — batasnya perusahaan, bukan lab.
        'api/pelanggan/v1/koreksi/{koreksi}' => 'rute pelanggan — disapu IsolasiPerusahaanTest',
        'api/pelanggan/v1/foto/{foto}' => 'rute pelanggan — disapu IsolasiPerusahaanTest',

        // Studio Data Acuan (8 Okt). Sapuan ini mengisi SEMUA `{param}` dengan
        // id yang sama, jadi `{lembar}/{kunci}/{kolom}` ikut jadi angka dan
        // pemiliknya sendiri dapat 404 (lembar di luar skema). Isolasinya
        // disapu `IzinDataAcuanTest` dengan lembar/kolom yang nyata.
        'api/data-acuan/versi/{versi}/sel/{lembar}/{kunci}/{kolom}/riwayat' => 'butuh lembar/kolom skema nyata — disapu IzinDataAcuanTest',
    ];

    /**
     * Tiap kasus: label => [uri route asli, kunci sumber daya milik lab B].
     *
     * @return array<string, array{string, string}>
     */
    public static function endpointShow(): array
    {
        return [
            'customer' => ['api/customers/{customer}', 'pelanggan'],
            // Aplikasi lab, 18 Nov 2026: tab Anggota & Alat di detail Pelanggan, riwayat sertifikat per alat.
            'customer anggota' => ['api/customers/{customer}/anggota', 'pelanggan'],
            'customer alat' => ['api/customers/{customer}/alat', 'pelanggan'],
            'equipment sertifikat' => ['api/equipments/{equipment}/sertifikat', 'alat'],
            'equipment' => ['api/equipments/{equipment}', 'alat'],
            // Kode akses lacak alat (4 Des 2026): status kode milik alat lab.
            'alat kode-akses' => ['api/alat-pelanggan/{alat}/kode-akses', 'alat'],
            'standard' => ['api/standards/{standard}', 'standar'],
            'room' => ['api/rooms/{room}', 'ruang'],
            'calibration-method' => ['api/calibration-methods/{calibrationMethod}', 'metode'],
            'formula versions' => ['api/formulas/{formula}/versions', 'rumus'],
            'formula versi-berlaku' => ['api/formulas/{formula}/versi-berlaku', 'rumus'],
            'studio rumus versi' => ['api/studio/rumus/{formula}/versi', 'rumus'],
            'folder' => ['api/arsip/folders/{folder}', 'folder'],
            'arsip folder' => ['api/arsip/folders/{folder}', 'folder'],
            'arsip perusahaan' => ['api/arsip/perusahaan/{customer}/folder', 'pelanggan'],
            'order' => ['api/orders/{order}', 'order'],
            'calibration' => ['api/calibrations/{calibration}', 'sesi'],
            'calibration perhitungan' => ['api/calibrations/{calibration}/perhitungan', 'sesi'],
            'calibration validasi' => ['api/calibrations/{calibration}/validasi', 'sesi'],
            // Riwayat persetujuan (6 Okt) — alasan tolak termasuk isi lembar kerja lab.
            'calibration bandingkan' => ['api/calibrations/{calibration}/bandingkan', 'sesi'],
            'calibration riwayat-persetujuan' => ['api/calibrations/{calibration}/riwayat-persetujuan', 'sesi'],
            // Studio sesi & sertifikat (11 Des 2026): controller Lab yang sama, gerbang `studio` + super_admin.
            'studio sesi' => ['api/studio/sesi/{calibration}', 'sesi'],
            'studio sesi validasi' => ['api/studio/sesi/{calibration}/validasi', 'sesi'],
            'studio sesi bandingkan' => ['api/studio/sesi/{calibration}/bandingkan', 'sesi'],
            'studio sesi riwayat-persetujuan' => ['api/studio/sesi/{calibration}/riwayat-persetujuan', 'sesi'],
            'studio sesi perhitungan' => ['api/studio/sesi/{calibration}/perhitungan', 'sesi'],
            'studio sesi payload' => ['api/studio/sesi/{calibration}/payload', 'sesi'],
            'studio sertifikat' => ['api/studio/sertifikat/{certificate}', 'sertifikat'],
            // Edit sertifikat satu klik (12 Des 2026) — form baca field sertifikat lab.
            'studio sertifikat edit' => ['api/studio/sertifikat/{certificate}/edit', 'sertifikat'],
            'certificate' => ['api/certificates/{certificate}', 'sertifikat'],
            'certificate riwayat-email' => ['api/certificates/{certificate}/riwayat-email', 'sertifikat'],
            'certificate qr' => ['api/certificates/{certificate}/qr', 'sertifikat'],
            'technician' => ['api/technicians/{technician}', 'teknisiB'],
            'worksheet-scan' => ['api/worksheet-scans/{worksheetScan}', 'pindaian'],
            'dokumen bacaan' => ['api/dokumen/bacaan/{dokumenBacaan}', 'bacaanDokumen'],
            'arsip berkas unduh' => ['api/arsip/berkas/{folderFile}/unduh', 'berkasFolder'],
            // Keputusan 26 Sep — pelacakan paket & penugasan membaca milik lab.
            'pelacakan paket' => ['api/pelacakan/{order}', 'order'],
            'penugasan' => ['api/penugasan/{penugasan}', 'penugasan'],
            // Studio Data Acuan (8 Okt) — paket dicari per lab + kode profil,
            // versi lewat id. `berlaku` tanpa `tanggal` → 422 buat pemiliknya
            // (bukan 404), jadi kontrol pemiliknya tetap bermakna.
            'data-acuan paket' => ['api/data-acuan/paket/{kode}', 'kodeAcuan'],
            'data-acuan berlaku' => ['api/data-acuan/paket/{kode}/berlaku', 'kodeAcuan'],
            'data-acuan garis waktu' => ['api/data-acuan/paket/{kode}/versi', 'kodeAcuan'],
            'data-acuan versi' => ['api/data-acuan/versi/{versi}', 'versiAcuan'],
            'data-acuan banding' => ['api/data-acuan/versi/{versi}/banding/{pembanding}', 'versiAcuan'],
            // Alur versi (T2.3, 22 Okt) — baca daftar alur & simulasi.
            'data-acuan alur' => ['api/data-acuan/paket/{kode}/alur', 'kodeAcuan'],
            'data-acuan simulasi' => ['api/data-acuan/versi/{versi}/simulasi', 'versiAcuan'],
            // Sidik Studio S1b (13 Okt) — Workbook Alat. Sapuan mengisi SEMUA
            // parameter dengan id yang sama, jadi lembarnya ditanam dengan id
            // = id workbook (lihat `punyaLabB`) supaya kontrol pemiliknya 200.
            'studio workbook' => ['api/studio/workbook/{workbook}', 'workbookStudio'],
            'studio workbook riwayat' => ['api/studio/workbook/{workbook}/riwayat', 'workbookStudio'],
            'studio workbook lembar' => ['api/studio/workbook/{workbook}/lembar/{lembarWorkbook}', 'workbookStudio'],
            // Studio Formulir (11 Des 2026) — formulir khas lab B (tanpa berkas repo) + versinya.
            'studio formulir' => ['api/studio/formulir/{dasar}', 'dasarFormulir'],
            'studio formulir versi' => ['api/studio/formulir/versi/{versiFormulir}', 'versiFormulirLabB'],
            'studio formulir riwayat' => ['api/studio/formulir/versi/{versiFormulir}/riwayat', 'versiFormulirLabB'],
        ];
    }

    #[DataProvider('endpointShow')]
    public function test_admin_lab_a_nggak_bisa_baca_punya_lab_b(string $uri, string $kunci): void
    {
        $labB = Organization::factory()->create(['nama' => 'Lab B']);
        $labA = Organization::factory()->create(['nama' => 'Lab A']);

        // Admin, BUKAN teknisi. Kalau perannya kurang, penolakan yang keluar
        // soal PERAN dan test ini jadi hijau tanpa pernah menguji organisasi —
        // hijau karena alasan yang salah, bentuk kegagalan paling mahal di
        // seluruh berkas ini.
        // Rute Studio hanya meloloskan super admin aktif (9 Des 2026), jadi di sana
        // penyerang dan pemilik super admin lab masing-masing; kontrol organisasinya sama.
        $peran = str_starts_with($uri, 'api/studio/') ? 'super_admin' : 'admin';

        $penyerang = User::factory()->create([
            'organization_id' => $labA->id,
            'role' => $peran,
            'status' => 'aktif',
        ]);

        $milikB = $this->punyaLabB($labB);
        $id = $milikB[$kunci];

        $jalan = preg_replace('/\{[a-zA-Z_]+\}/', (string) $id, $uri);
        $this->assertIsString($jalan);

        // KONTROL PEMILIK — dan ini bukan basa-basi.
        //
        // Tanpa baris ini, 404 buat penyerang bisa berarti "bukan lab kamu"
        // ATAU "barangnya memang nggak ada" — id salah, route salah ketik,
        // parameter kedua yang nggak keisi benar. Dua-duanya menghasilkan test
        // HIJAU, dan yang kedua hijau tanpa pernah menguji apa pun.
        //
        // Jadi pemiliknya sendiri ditembak duluan ke URL yang sama persis.
        // Kalau dia juga 404, kasus ini nggak membuktikan apa-apa dan harus
        // meledak di sini — bukan lolos diam-diam bareng yang lain.
        $pemilik = User::factory()->create([
            'organization_id' => $labB->id,
            'role' => $peran,
            'status' => 'aktif',
        ]);

        // Rute Studio (K-50-12) hanya menerima token `studio`: pemilik dan
        // penyerang masing-masing dijadikan akun Studio lab-nya, supaya yang
        // diuji batas LAB, bukan gerbang akunnya (403).
        $sebagai = fn (User $u) => str_starts_with($uri, 'api/studio/') ? $this->sebagaiStudio($u) : $this->actingAs($u);

        $this->assertNotSame(
            self::STATUS_TOLAK,
            $sebagai($pemilik)->getJson($jalan)->getStatusCode(),
            'Pemiliknya sendiri dapat '.self::STATUS_TOLAK." di `{$jalan}`. Berarti kasus ini "
            .'nggak menguji batas antar-lab sama sekali — 404 buat penyerang bakal keluar '
            .'walau penjaganya dicabut. Betulkan cara sumber dayanya dibikin, bukan '
            .'assertion-nya.',
        );

        $respons = $sebagai($penyerang)->getJson($jalan);

        $this->assertSame(
            self::STATUS_TOLAK,
            $respons->getStatusCode(),
            "`{$uri}` memulangkan {$respons->getStatusCode()} buat sumber daya lab lain. "
            .'200 berarti bocor; kode tolak yang beda berarti endpoint ini nggak sepakat '
            .'dengan yang lain soal cara menolak.',
        );
    }

    /**
     * Yang paling penting di berkas ini, dan bukan test-nya yang di atas.
     *
     * Menembaki 20 endpoint cuma menjaga 20 endpoint. Yang beneran menahan bug
     * berikutnya adalah ini: tiap route berparam WAJIB ada di daftar kasus atau
     * di daftar pengecualian berikut alasannya. Route ke-21 yang ditambah besok
     * nggak bisa lahir tanpa pemiliknya memutuskan dia masuk yang mana.
     */
    public function test_tiap_route_berparam_kesapu_atau_punya_alasan(): void
    {
        $disapu = array_map(
            static fn (array $k): string => $k[0],
            array_values(self::endpointShow()),
        );

        $telanjang = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/') || ! str_contains($uri, '{')) {
                continue;
            }

            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            if (in_array($uri, $disapu, true) || isset(self::DIKECUALIKAN[$uri])) {
                continue;
            }

            $telanjang[] = $uri;
        }

        sort($telanjang);

        $this->assertSame(
            [],
            $telanjang,
            "Route GET berparam ini nggak disapu batas antar-lab dan nggak punya alasan tertulis:\n  "
            .implode("\n  ", $telanjang)
            ."\n\nTambahin ke `endpointShow()` kalau dia baca data milik lab, atau ke "
            .'`DIKECUALIKAN` berikut alasannya kalau memang bukan.',
        );
    }

    /**
     * Berkas folder milik lab B, LENGKAP dengan berkasnya di disk.
     *
     * Endpoint unduhan nagih DUA hal: barisnya ada di DB, dan berkasnya ada di
     * disk `arsip`. Yang kedua gampang bohong, dan bohongnya nggak kelihatan:
     * 404 "berkas raib" buat pemiliknya berbentuk persis sama dengan 404 "bukan
     * lab kamu", jadi kasus ini bisa hijau tanpa pernah menguji batas apa pun.
     *
     * Dua hal yang dulu bikin bohongnya mungkin, dua-duanya ditutup di sini:
     *
     * 1. Nilai balik `put()` dibuang. Disk `arsip` disetel `throw => false`
     *    (config/filesystems.php), dan `Storage::fake()` MEWARISI setelan itu
     *    lewat `buildDiskConfiguration()` — dia nyalin `throw` dari config
     *    aslinya. Jadi tulis yang gagal balik `false` tanpa exception, tanpa
     *    apa-apa, dan fixture-nya jalan terus seolah berkasnya jadi. Sekarang
     *    nilai baliknya ditagih, dan berkasnya dibaca balik lewat disk yang
     *    sama persis dengan yang bakal dipakai controller.
     *
     * 2. `Storage::fake('arsip')` dipanggil DI SINI, padahal
     *    `TestCase::setUp()` sudah memalsukannya buat SETIAP test. Panggilan
     *    kedua itu bukan bikin folder sementara baru — dia `cleanDirectory()`
     *    folder yang SAMA dan dipakai bareng seluruh proses
     *    (`storage/framework/testing/disks/arsip`), di tengah test, SESUDAH
     *    sumber daya lain di [punyaLabB] terlanjur jadi. Hari ini nggak ada
     *    yang kehapus cuma karena kebetulan belum ada fixture lain yang nulis
     *    ke disk; begitu ada (PDF sertifikat, citra pindaian), yang hilang
     *    bakal muncul sebagai 404 di endpoint yang sama sekali lain dan nggak
     *    ada yang bakal nyangka penyebabnya ada di sini.
     *
     * Yang HILANG kalau dua-duanya kelewat: bukan test yang merah, tapi test
     * yang hijau padahal penjaganya sudah dicabut.
     */
    private function berkasFolderLabB(Organization $labB): int
    {
        $berkas = FolderFile::factory()->create([
            'organization_id' => $labB->id,
            'folder_id' => Folder::factory()->create(['organization_id' => $labB->id])->id,
        ]);

        $arsip = Storage::disk('arsip');

        $this->assertTrue(
            $arsip->put($berkas->path, 'isi berkas contoh'),
            "Nulis berkas contoh ke disk `arsip` di `{$berkas->path}` GAGAL. "
            .'Dibiarkan lewat, pemiliknya bakal dapat 404 "berkas raib" dan kasus '
            .'`folder-file download` jadi hijau tanpa nguji batas antar-lab.',
        );

        $this->assertTrue(
            $arsip->exists($berkas->path),
            "Berkas contoh nggak kebaca balik di `{$berkas->path}` padahal tulisnya "
            .'ngaku sukses. Disk `arsip` lagi diubah pihak lain di tengah test.',
        );

        return $berkas->id;
    }

    /**
     * Bikin satu sumber daya per jenis, semuanya milik lab B.
     *
     * @return array<string, int|string>
     */
    private function punyaLabB(Organization $labB): array
    {
        $pelanggan = Customer::factory()->create(['organization_id' => $labB->id]);
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $labB->id]);

        $alat = Equipment::factory()->create([
            'customer_id' => $pelanggan->id,
            'equipment_category_id' => $kategori->id,
        ]);

        $standar = Standard::factory()->create(['organization_id' => $labB->id]);

        $sesi = CalibrationSession::factory()->create([
            'organization_id' => $labB->id,
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
        ]);

        return [
            'pelanggan' => $pelanggan->id,
            'alat' => $alat->id,
            'standar' => $standar->id,
            'ruang' => Room::factory()->create(['organization_id' => $labB->id])->id,
            'metode' => CalibrationMethod::factory()->create(['organization_id' => $labB->id])->id,
            'rumus' => Formula::factory()->create(['organization_id' => $labB->id])->id,
            'folder' => Folder::factory()->create(['organization_id' => $labB->id])->id,
            'order' => Order::factory()->create([
                'organization_id' => $labB->id,
                'customer_id' => $pelanggan->id,
            ])->id,
            'sesi' => $sesi->id,
            'sertifikat' => Certificate::factory()->create([
                'organization_id' => $labB->id,
                'calibration_session_id' => $sesi->id,
            ])->id,
            'teknisiB' => User::factory()->create([
                'organization_id' => $labB->id,
                'role' => 'teknisi',
                'status' => 'aktif',
            ])->id,
            'pindaian' => WorksheetScan::factory()->create([
                'organization_id' => $labB->id,
                'calibration_session_id' => $sesi->id,
            ])->id,
            'bacaanDokumen' => DokumenBacaan::create([
                'organization_id' => $labB->id,
                'calibration_session_id' => $sesi->id,
                'status' => DokumenBacaan::STATUS_PERLU_REVIEW,
                'skema' => ['bagian' => []],
            ])->id,
            'berkasFolder' => $this->berkasFolderLabB($labB),
            'penugasan' => Penugasan::create([
                'organization_id' => $labB->id,
                'judul' => 'Penugasan lab B',
                'tipe' => Penugasan::TIPE_PERSONAL,
                'status' => Penugasan::STATUS_AKTIF,
            ])->id,
            // Paket micrometer lab B + satu versi aktif. Lab A tidak punya
            // paket, jadi `paket/micrometer` yang bocor akan memulangkan
            // milik lab B.
            'versiAcuan' => PaketAcuanVersi::create([
                'paket_acuan_id' => PaketAcuan::create([
                    'organization_id' => $labB->id,
                    'kode_profil' => 'micrometer',
                    'nama' => 'Micrometer',
                    'skema_versi' => 1,
                ])->id,
                'organization_id' => $labB->id,
                'jenis' => PaketAcuanVersi::JENIS_DATA,
                'nomor_versi' => 1,
                'status' => PaketAcuanVersi::STATUS_AKTIF,
                'isi' => '{}',
                'skema_versi' => 1,
                'berlaku_mulai' => '2024-01-01',
            ])->id,
            'kodeAcuan' => 'micrometer',
            'dasarFormulir' => 'zz-khas-labb',
            'versiFormulirLabB' => PaketAcuanVersi::create([
                'paket_acuan_id' => PaketAcuan::create([
                    'organization_id' => $labB->id,
                    'kode_profil' => 'formulir.zz-khas-labb',
                    'nama' => 'Formulir khas lab B',
                    'skema_versi' => 1,
                ])->id,
                'organization_id' => $labB->id,
                'jenis' => PaketAcuanVersi::JENIS_BENTUK,
                'nomor_versi' => 1,
                'status' => PaketAcuanVersi::STATUS_AKTIF,
                'isi' => json_encode(['peta' => ['template_id' => 'zz_khas', 'kode_dokumen' => 'FORMULIR-LAB-B', 'sel' => []], 'draf' => ['sel' => []]]),
                'skema_versi' => 1,
                'berlaku_mulai' => '2024-01-01',
            ])->id,
            'workbookStudio' => $this->workbookLabB($labB),
        ];
    }

    /**
     * Workbook Studio milik lab B + satu lembar ber-id SAMA dengan workbook-nya
     * (sapuan mengisi `{workbook}` dan `{lembarWorkbook}` dengan id yang sama).
     * Tabel lembar kosong di awal tiap test (RefreshDatabase), jadi id itu
     * belum terpakai — di SQLite maupun MySQL.
     */
    private function workbookLabB(Organization $labB): int
    {
        $workbook = WorkbookMaster::create([
            'organization_id' => $labB->id,
            'nama' => 'Workbook lab B',
            'sumber' => WorkbookMaster::SUMBER_CSV,
            'sha256' => str_repeat('c', 64),
            'ukuran' => 1,
            'jumlah_lembar' => 1,
        ]);

        (new WorkbookMasterLembar)->forceFill([
            'id' => $workbook->id,
            'workbook_master_id' => $workbook->id,
            'urutan' => 1,
            'nama' => 'INPUT DATA',
            'tata_letak' => [],
            'sel' => '[]',
        ])->save();

        return $workbook->id;
    }
}
