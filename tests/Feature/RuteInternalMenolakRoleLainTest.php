<?php

namespace Tests\Feature;

use App\Models\CalibrationMethod;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\CustomerMember;
use App\Models\DokumenBacaan;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Folder;
use App\Models\FolderFile;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Models\PengajuanAkunPelanggan;
use App\Models\Penugasan;
use App\Models\Room;
use App\Models\Standard;
use App\Models\UndanganPelanggan;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Models\WorkbookMasterLembar;
use App\Models\WorksheetScan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RuteLaravel;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tiap rute internal menolak role yang bukan orang lab — deny by default.
 *
 * ## Celah yang ditutup
 *
 * Sebelum M0-06, sebagian besar rute GET di grup `auth:sanctum` cuma disaring
 * `organization_id` di controller. Itu cukup selama semua pemegang akun memang
 * orang lab. Begitu role `pelanggan` lahir dan akunnya duduk di organisasi PT
 * Sidik, `organization_id`-nya COCOK — dan PT A bisa membaca alat & sertifikat
 * PT B lewat rute internal. Kerahasiaan antar pelanggan, ISO/IEC 17025 §4.2
 * (06-Risk-Register R-D01, level kritis).
 *
 * ## Kenapa daftarnya dibaca dari router, bukan ditulis tangan
 *
 * Daftar tulis tangan basi diam-diam. Rute baru yang lupa dipagari nggak bikin
 * apa pun merah — dia cuma nggak ada di daftar. Di sini daftarnya diambil dari
 * `Router::getRoutes()`, jadi rute yang lahir besok ikut diuji tanpa ada yang
 * perlu mengingat.
 *
 * Konsekuensinya: rute publik BARU harus didaftarkan di [PUBLIK] dengan sadar.
 * Itu disengaja — membuka rute ke orang luar memang keputusan yang pantas
 * ditulis, bukan efek samping.
 *
 * ## Kenapa usernya nggak disimpan
 *
 * `users.role` itu enum(`admin`,`teknisi`,`viewer`) di MySQL, jadi baris
 * ber-role `pelanggan` nggak bisa disimpan sebelum migrasi Fase 3. Yang dipakai
 * user yang dibikin di memori (`make()`) + `Sanctum::actingAs`. Aman, karena
 * `role:` menolak jauh sebelum controller menyentuh database.
 *
 * ## Kenapa parameternya diisi ID yang beneran ada
 *
 * Prioritas middleware Laravel menjalankan `SubstituteBindings` SEBELUM `role:`.
 * ID karangan bikin rute membalas 404 duluan — dan 404 itu nggak membuktikan
 * apa-apa soal gerbangnya. Yang membuktikan cuma 403 atas ID yang sah.
 */
class RuteInternalMenolakRoleLainTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rute yang memang buat orang luar, tanpa token.
     *
     * Ditulis lengkap dengan URI-nya, bukan prefix, supaya `api/login` yang
     * dibuka nggak diam-diam ikut membuka `api/login-sebagai-siapa-saja`.
     */
    private const PUBLIK = [
        'api/health',
        'api/login',
        'api/forgot-password',
        'api/reset-password',
        // Pendaftaran mandiri karyawan lab (keputusan pemilik 5 Des 2026): akun lahir
        // `pending`, throttle `daftar-lab`; dijaga AkunMandiriTest.
        'api/daftar',
        'api/app/versi-terbaru',
        'api/verify/{qr_token}',
    ];

    /**
     * Modul pelanggan punya gerbangnya sendiri (`aplikasi:pelanggan` +
     * `role:pelanggan`, Fase 3-4), jadi dia bukan urusan test ini.
     *
     * Sudah didaftarkan dari sekarang walau rutenya belum ada: begitu
     * `routes/api_pelanggan.php` lahir, test ini nggak ikut memerahkannya.
     */
    private const PREFIX_DILEWAT = [
        'api/pelanggan/',
        // Pintu simulasi produksi (5 Des 2026): bukan untuk pengguna mana pun,
        // dijaga token `SIMULASI_TOKEN` + header `X-Simulasi-Token` dan 404 bila
        // mati/salah. Gerbangnya diuji `SimulasiProduksiTest`.
        'api/simulasi/',
    ];

    private User $pelanggan;

    /** @var array<string, string> nama parameter → nilai yang dipakai di URL */
    private array $isiParameter = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('arsip');

        $org = Organization::factory()->create(['nama' => 'PT Contoh Satu']);

        $admin = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN]);
        $teknisi = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_TEKNISI]);

        // Role yang belum ada di enum `users.role`. Sengaja nggak disimpan.
        $this->pelanggan = User::factory()->make([
            'organization_id' => $org->id,
            'role' => 'pelanggan',
            'status' => User::STATUS_AKTIF,
        ]);
        $this->pelanggan->id = 999_999;

        $pelangganPt = Customer::factory()->create([
            'organization_id' => $org->id,
            'nama' => 'PT Contoh Dua',
        ]);
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $org->id]);
        $alat = Equipment::factory()->create([
            'organization_id' => $org->id,
            'customer_id' => $pelangganPt->id,
            'equipment_category_id' => $kategori->id,
            'nama_alat' => 'Timbangan Contoh',
        ]);
        $sesi = CalibrationSession::factory()->create([
            'organization_id' => $org->id,
            'equipment_id' => $alat->id,
            'teknisi_id' => $teknisi->id,
        ]);
        $sertifikat = Certificate::factory()->create([
            'organization_id' => $org->id,
            'calibration_session_id' => $sesi->id,
        ]);
        $folder = Folder::factory()->create(['organization_id' => $org->id]);
        $berkas = FolderFile::factory()->create([
            'organization_id' => $org->id,
            'folder_id' => $folder->id,
        ]);
        $rumus = Formula::factory()->create(['organization_id' => $org->id]);
        $versiRumus = FormulaVersion::factory()->create(['formula_id' => $rumus->id]);
        $order = Order::factory()->create([
            'organization_id' => $org->id,
            'customer_id' => $pelangganPt->id,
        ]);
        $ruang = Room::factory()->create(['organization_id' => $org->id]);
        $standar = Standard::factory()->create(['organization_id' => $org->id]);
        $pindai = WorksheetScan::factory()->create([
            'organization_id' => $org->id,
            'user_id' => $teknisi->id,
        ]);

        // Satu-satunya model tanpa factory di antara yang dipakai rute.
        $bacaan = DokumenBacaan::create([
            'organization_id' => $org->id,
            'user_id' => $teknisi->id,
            'judul' => 'Lembar Contoh',
            'status' => DokumenBacaan::STATUS_OK,
        ]);

        // Modul pelanggan sisi lab (M1-05). `pengajuan` & `undangan` menggantung
        // ke `customer` yang sudah dibikin di atas, jadi dua-duanya seorganisasi
        // — kalau tidak, controllernya membalas 404 dan gerbang role-nya tidak
        // pernah keuji.
        $pemohonPelanggan = User::factory()->create([
            'organization_id' => $org->id,
            'role' => User::ROLE_PELANGGAN,
            'status' => User::STATUS_PENDING_VERIFIKASI,
        ]);

        $pengajuan = PengajuanAkunPelanggan::create([
            'organization_id' => $org->id,
            'user_id' => $pemohonPelanggan->id,
            'nama_perusahaan' => 'PT Contoh Pengajuan',
            'status' => PengajuanAkunPelanggan::STATUS_MENUNGGU,
        ]);

        $undangan = UndanganPelanggan::factory()->create([
            'organization_id' => $org->id,
            'customer_id' => $pelangganPt->id,
        ]);

        // Anggota perusahaan yang sama (rute cabut anggota sisi lab, 18 Nov 2026).
        $anggotaPelanggan = CustomerMember::factory()->create([
            'organization_id' => $org->id,
            'customer_id' => $pelangganPt->id,
        ]);

        // Fitur 26 Sep (pelacakan & penugasan). Dibuat lewat Eloquent biasa
        // supaya route model binding ketemu barisnya — kalau tidak, rutenya
        // menjawab 404 dan gerbang role-nya tidak pernah keuji.
        $barisPaket = OrderItem::factory()->create([
            'order_id' => $order->id,
            'equipment_id' => $alat->id,
        ]);
        $penugasan = Penugasan::create([
            'organization_id' => $org->id,
            'judul' => 'Penugasan contoh',
            'tipe' => Penugasan::TIPE_PERSONAL,
            'status' => Penugasan::STATUS_AKTIF,
            'dibuat_oleh' => $admin->id,
        ]);
        $barisPenugasan = $penugasan->item()->create(['jenis_alat' => 'Autoklaf', 'jumlah' => 1]);
        // Studio Data Acuan (CR-48 P1, 8 Okt) — seorganisasi, alasan sama.
        $versiAcuan = PaketAcuanVersi::create([
            'paket_acuan_id' => PaketAcuan::create([
                'organization_id' => $org->id,
                'kode_profil' => 'micrometer',
                'nama' => 'Micrometer',
                'skema_versi' => 1,
            ])->id,
            'organization_id' => $org->id,
            'jenis' => PaketAcuanVersi::JENIS_DATA,
            'nomor_versi' => 1,
            'status' => PaketAcuanVersi::STATUS_AKTIF,
            'isi' => '{}',
            'skema_versi' => 1,
            'berlaku_mulai' => '2024-01-01',
        ]);

        // Sidik Studio S1b (13 Okt) — workbook + lembarnya, seorganisasi,
        // alasan sama: id yang tidak ada → 404 sebelum gerbang role keuji.
        $workbook = WorkbookMaster::create([
            'organization_id' => $org->id,
            'nama' => 'Workbook Contoh',
            'sumber' => WorkbookMaster::SUMBER_CSV,
            'sha256' => str_repeat('a', 64),
            'ukuran' => 1,
            'jumlah_lembar' => 1,
        ]);
        $lembarWorkbook = WorkbookMasterLembar::create([
            'workbook_master_id' => $workbook->id,
            'urutan' => 1,
            'nama' => 'INPUT DATA',
            'tata_letak' => [],
            'sel' => '[]',
        ]);

        $this->isiParameter = [
            'workbook' => (string) $workbook->id,
            'lembarWorkbook' => (string) $lembarWorkbook->id,
            // Studio tahap C: id gambar = 32 hex sha256; gerbang role jalan
            // sebelum controller mencarinya.
            'gambar' => str_repeat('a', 32),
            'versi' => (string) $versiAcuan->id,
            'pembanding' => (string) $versiAcuan->id,
            'lembar' => 'balok_ukur',
            'kolom' => 'nilai_terkoreksi_mm',
            'orderItem' => (string) $barisPaket->id,
            // Studio Tahap 1 (25 Nov 2026): `POST /studio/parameter-metode/penetapan/{penetapan}/setujui|tarik`.
            // Rutenya `[0-9]+` dan gerbang `studio` jalan sebelum binding model, jadi
            // id yang tidak ada tetap menguji gerbangnya (403), bukan 404.
            'penetapan' => '1',
            // Studio P1 (6 Des 2026): `/studio/kemampuan/{capability}`; gerbang jalan
            // sebelum binding, jadi id yang tidak ada tetap menguji gerbangnya (403).
            'capability' => '1',
            // Editor data generik Studio (11 Des 2026): gerbang jalan sebelum controller.
            'tabelData' => 'rooms',
            'barisData' => '1',
            'penugasan' => (string) $penugasan->id,
            'penugasanItem' => (string) $barisPenugasan->id,
            'calibration' => (string) $sesi->id,
            'pengajuan' => (string) $pengajuan->id,
            'undangan' => (string) $undangan->id,
            'anggota' => (string) $anggotaPelanggan->id,
            'calibrationMethod' => (string) CalibrationMethod::factory()->create(['organization_id' => $org->id])->id,
            'certificate' => (string) $sertifikat->id,
            'customer' => (string) $pelangganPt->id,
            'dokumenBacaan' => (string) $bacaan->id,
            'equipment' => (string) $alat->id,
            // Kode akses lacak alat (4 Des 2026).
            'alat' => (string) $alat->id,
            'folder' => (string) $folder->id,
            'folderFile' => (string) $berkas->id,
            'formula' => (string) $rumus->id,
            'formulaVersion' => (string) $versiRumus->id,
            'order' => (string) $order->id,
            'room' => (string) $ruang->id,
            'standard' => (string) $standar->id,
            'technician' => (string) $teknisi->id,
            'user' => (string) $admin->id,
            'worksheetScan' => (string) $pindai->id,

            // `POST /{rooms|calibration-methods|standards|equipments|customers}/{id}/pulihkan`
            // (BUG-5/7, 18 Nov 2026). `{id}` bukan model binding — controller
            // mencari baris TERHAPUS sendiri — dan rutenya `whereNumber('id')`,
            // jadi harus angka. Id ruangan yang sah dipakai supaya yang diuji
            // gerbang `role:`-nya (403), bukan 404 dari id karangan.
            'id' => (string) $ruang->id,

            // Bukan model binding — string biasa, jadi nilainya bebas.
            'kode' => $kategori->kode ?? 'CONTOH',
            // Studio Formulir (11 Des 2026): gerbang `role:` jalan sebelum pencarian, jadi nilai bebas.
            'dasar' => 'ph_meter-0509',
            // Studio Lembar kerja alat (16 Des 2026): kode profil, string biasa yang lolos pola rute.
            'profil' => 'ph_meter',
            'versiFormulir' => (string) $versiAcuan->id,
            'kunci' => 'A1',
            'notification' => '00000000-0000-4000-8000-000000000000',
        ];
    }

    /**
     * INTI-nya: 134-an rute internal, satu pun nggak boleh menjawab selain 403.
     *
     * Yang dikumpulkan daftar pelanggarnya, bukan gagal di rute pertama —
     * kalau sepuluh rute bocor, yang berguna melihat kesepuluhnya sekaligus.
     */
    public function test_semua_rute_internal_menolak_role_tak_dikenal(): void
    {
        Sanctum::actingAs($this->pelanggan);

        $pelanggar = [];
        $diuji = 0;

        foreach ($this->ruteInternal() as [$method, $uri]) {
            $status = $this->json($method, '/'.$this->isiUri($uri))->status();
            $diuji++;

            if ($status !== 403) {
                $pelanggar[] = "{$method} {$uri} → {$status}";
            }
        }

        $this->assertGreaterThan(
            100,
            $diuji,
            "Cuma {$diuji} rute yang keuji — daftar rutenya kemungkinan nggak kebaca, ".
            'dan test ini jadi hijau tanpa memeriksa apa pun.'
        );

        $this->assertSame([], $pelanggar, sprintf(
            "%d dari %d rute internal nggak menjawab 403 buat role tak dikenal.\n".
            'Yang bukan 403 berarti gerbangnya nggak kena — 404 pun nggak cukup, '.
            "karena dia cuma bilang datanya nggak ketemu, bukan aksesnya ditolak.\n\n  %s",
            count($pelanggar),
            $diuji,
            implode("\n  ", $pelanggar),
        ));
    }

    /** Rute publik tetap kebuka tanpa token — memastikan saya nggak kebablasan menutup. */
    public function test_rute_publik_tetap_bisa_diakses_tanpa_token(): void
    {
        $this->getJson('/api/health')->assertOk();
        $this->getJson('/api/app/versi-terbaru')->assertOk();

        // Kredensial salah dijawab 401 ("siapa kamu nggak ketahuan"), BUKAN 403
        // ("kamu ketahuan tapi nggak boleh"). 403 di sini artinya layar login
        // ikut kepagar gerbang role dan nggak bisa dipakai siapa pun — termasuk
        // teknisi yang tokennya kadung kedaluwarsa.
        $this->postJson('/api/login', ['identifier' => 'bukan-siapa-siapa', 'password' => 'salah'])
            ->assertUnauthorized();
    }

    /**
     * Penjaga daftar pengecualian.
     *
     * Kalau suatu hari ada yang menaruh rute baru di luar grup `auth:sanctum`
     * tanpa mendaftarkannya di [PUBLIK], test ini yang menyebut namanya —
     * bukan test di atas, yang bakal melaporkannya sebagai "menjawab 401".
     */
    public function test_tidak_ada_rute_publik_yang_tidak_terdaftar(): void
    {
        $tanpaGerbang = [];

        foreach (Router::getRoutes() as $rute) {
            $uri = $rute->uri();

            if (! str_starts_with($uri, 'api/') || $this->dilewat($uri)) {
                continue;
            }

            $punyaGerbang = false;

            foreach ($rute->gatherMiddleware() as $middleware) {
                // `studio` (K-50-12) dan `studio:bersama` (§64): gerbang akun Studio -- lebih sempit dari `role:`.
                if (is_string($middleware) && (str_starts_with($middleware, 'role:') || $middleware === 'studio' || $middleware === 'studio:bersama')) {
                    $punyaGerbang = true;
                    break;
                }
            }

            if (! $punyaGerbang) {
                $tanpaGerbang[] = implode('|', $this->methodDipakai($rute))." {$uri}";
            }
        }

        $this->assertSame([], $tanpaGerbang, sprintf(
            "Rute `api/` ini nggak punya gerbang `role:` dan nggak terdaftar sebagai publik:\n  %s\n\n".
            'Kalau memang buat orang luar, daftarkan di RuteInternalMenolakRoleLainTest::PUBLIK '.
            'dengan sadar. Kalau nggak, taruh di dalam grup `auth:sanctum`.',
            implode("\n  ", $tanpaGerbang),
        ));
    }

    /**
     * Daftar rute internal yang diuji: `[method, uri]`.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function ruteInternal(): array
    {
        $daftar = [];

        foreach (Router::getRoutes() as $rute) {
            $uri = $rute->uri();

            if (! str_starts_with($uri, 'api/') || $this->dilewat($uri)) {
                continue;
            }

            foreach ($this->methodDipakai($rute) as $method) {
                $daftar[] = [$method, $uri];
            }
        }

        return $daftar;
    }

    /**
     * Method yang benar-benar dipanggil klien.
     *
     * `HEAD` dibuang karena dia cuma bayangan `GET`, dan `OPTIONS` karena dia
     * preflight CORS yang memang nggak lewat gerbang role.
     *
     * @return list<string>
     */
    private function methodDipakai(RuteLaravel $rute): array
    {
        return array_values(array_diff($rute->methods(), ['HEAD', 'OPTIONS']));
    }

    private function dilewat(string $uri): bool
    {
        if (in_array($uri, self::PUBLIK, true)) {
            return true;
        }

        foreach (self::PREFIX_DILEWAT as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** Ganti tiap `{param}` dengan nilai yang beneran ada. */
    private function isiUri(string $uri): string
    {
        return preg_replace_callback('/\{(\w+)\??\}/', function (array $cocok): string {
            $nama = $cocok[1];

            $this->assertArrayHasKey(
                $nama,
                $this->isiParameter,
                "Parameter rute `{{$nama}}` belum punya nilai di RuteInternalMenolakRoleLainTest::setUp(). ".
                'Rute baru dengan jenis parameter baru wajib dikasih fixture, kalau nggak dia bakal '.
                'membalas 404 dan gerbangnya nggak pernah keuji.'
            );

            return $this->isiParameter[$nama];
        }, $uri);
    }
}
