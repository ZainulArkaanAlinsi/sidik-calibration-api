<?php

namespace Tests\Feature\Pelanggan;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RuteTerdaftar;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\JalurPelanggan;
use Tests\TestCase;

/**
 * Pintu pendaftaran mandiri — dijaga sesuai keputusan pemilik 5 Des 2026.
 *
 * ## Keputusan pemilik 5 Des 2026
 *
 * "Akun Lahir dari Undangan" (18 Sep 2026) diganti: karyawan lab boleh mendaftar
 * sendiri (`POST /api/daftar`), dan "Masuk dengan Google" pelanggan membuat akun
 * untuk email yang belum terdaftar. Dua-duanya lahir `pending` dan TIDAK melihat
 * data apa pun sampai admin/super admin menyetujui (lab) atau menghubungkannya ke
 * perusahaan (pelanggan) — ISO/IEC 17025 4.2.
 *
 * Yang dijaga berkas ini (nama berkas dipertahankan supaya riwayat & pembagian
 * shard CI tidak putus):
 *
 * 1. Pintu lama yang TETAP tertutup: `POST /api/register`, `POST /pelanggan/v1/auth/daftar`,
 *    `/verifikasi-email`, `/kirim-ulang-otp` → 404.
 * 2. Rute pendaftaran (`…/register|daftar`) yang ada hanya yang sudah diputuskan
 *    (`api/daftar`). Rute baru bernama serupa memerahkan suite.
 * 3. INTI: akun `pending` dan akun aktif TANPA keanggotaan perusahaan ditolak di
 *    SETIAP rute data pelanggan — dibaca dari router, jadi rute data baru ikut tersapu.
 * 4. Arah kedua: jalan masuk yang sah tetap terbuka.
 */
class PintuDaftarMandiriTertutupTest extends TestCase
{
    use JalurPelanggan, RefreshDatabase;

    private const PREFIX = 'api/pelanggan/v1/';

    /** Rute pendaftaran yang SUDAH diputuskan pemilik. Menambah = keputusan baru. */
    private const RUTE_DAFTAR_SAH = ['api/daftar'];

    /**
     * Rute pelanggan ber-token yang SENGAJA terbuka untuk akun yang menunggu: hanya data
     * milik akun itu sendiri (profil, sandi, perangkat, kotak masuk), tidak ada data
     * perusahaan. Rute lain di balik `auth:sanctum` WAJIB `pelanggan.aktif` + `perusahaan`.
     */
    private const RUTE_TOKEN_SAJA = [
        'POST api/pelanggan/v1/auth/keluar',
        'POST api/pelanggan/v1/auth/keluar-semua',
        'GET api/pelanggan/v1/saya',
        'PATCH api/pelanggan/v1/saya',
        'DELETE api/pelanggan/v1/saya',
        'POST api/pelanggan/v1/saya/ganti-sandi',
        'POST api/pelanggan/v1/perangkat',
        'DELETE api/pelanggan/v1/perangkat',
        'GET api/pelanggan/v1/notifikasi',
        'GET api/pelanggan/v1/notifikasi/jumlah',
        'POST api/pelanggan/v1/notifikasi/dibaca-semua',
        'POST api/pelanggan/v1/notifikasi/{notifikasi}/dibaca',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanJalurPelanggan();
        Mail::fake();
    }

    /** @return array<int, array{0: string}> */
    public static function rutePelangganYangDicabut(): array
    {
        return [
            ['/api/pelanggan/v1/auth/daftar'],
            ['/api/pelanggan/v1/auth/verifikasi-email'],
            ['/api/pelanggan/v1/auth/kirim-ulang-otp'],
        ];
    }

    #[DataProvider('rutePelangganYangDicabut')]
    public function test_rute_pendaftaran_pelanggan_lama_tetap_404(string $uri): void
    {
        $this->postJson($uri, [
            'nama' => 'Budi Pendaftar',
            'email' => 'budi@contoh.test',
            'sandi' => $this->sandiBenar,
            'otp' => '123456',
            'setuju_syarat' => true,
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'budi@contoh.test']);
    }

    public function test_register_internal_lama_tetap_404(): void
    {
        $this->postJson('/api/register', [
            'nama' => 'Calon Teknisi',
            'employee_id' => 'SDK-9911',
            'email' => 'calon@contoh.test',
            'password' => 'sandi-uji-yang-panjang',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'calon@contoh.test']);
    }

    /** Rute pendaftaran baru hanya lewat keputusan pemilik (daftar di [RUTE_DAFTAR_SAH]). */
    public function test_rute_pendaftaran_hanya_yang_sudah_diputuskan(): void
    {
        $ada = [];

        foreach (Route::getRoutes() as $rute) {
            $uri = $rute->uri();

            if (str_starts_with($uri, 'api/')
                && preg_match('/(^|\/)(register|daftar)$/', $uri) === 1
                && in_array('POST', $rute->methods(), true)) {
                $ada[] = $uri;
            }
        }

        sort($ada);
        $this->assertSame(self::RUTE_DAFTAR_SAH, $ada, 'Rute pendaftaran baru butuh keputusan pemilik (AGENTS.md §Akun Mandiri).');

        $daftar = Route::getRoutes()->match(request()->create('/api/daftar', 'POST'));
        $this->assertContains('throttle:daftar-lab', $daftar->gatherMiddleware(), '`POST /daftar` publik wajib ber-throttle.');
    }

    /**
     * Struktur: tiap rute pelanggan di balik `auth:sanctum`, selain [RUTE_TOKEN_SAJA],
     * memakai `pelanggan.aktif` DAN `perusahaan`. Rute data baru yang didaftarkan di grup
     * "cukup token" memerahkan test ini.
     */
    public function test_tiap_rute_data_pelanggan_menuntut_akun_aktif_dan_perusahaan(): void
    {
        $bolong = [];

        foreach ($this->ruteBerToken() as $kunci => $rute) {
            if (in_array($kunci, self::RUTE_TOKEN_SAJA, true)) {
                continue;
            }

            $mw = $rute->gatherMiddleware();

            if (! in_array('pelanggan.aktif', $mw, true) || ! in_array('perusahaan', $mw, true)) {
                $bolong[] = $kunci;
            }
        }

        $this->assertSame([], $bolong, "Rute data pelanggan tanpa `pelanggan.aktif` + `perusahaan`:\n  - ".implode("\n  - ", $bolong));
        $this->assertContains('GET api/pelanggan/v1/lacak', array_keys($this->ruteBerToken()));
    }

    /** @return array<string, array{0: string}> */
    public static function akunTanpaAksesData(): array
    {
        return [
            'pending (token menunggu)' => ['pending_menunggu'],
            'pending (token ability penuh)' => ['pending_penuh'],
            'aktif tanpa perusahaan' => ['tanpa_perusahaan'],
        ];
    }

    /**
     * INTI — lewat HTTP: akun pending atau tanpa perusahaan tidak pernah menerima 2xx
     * dari rute data pelanggan mana pun, apa pun tokennya.
     */
    #[DataProvider('akunTanpaAksesData')]
    public function test_akun_pending_atau_tanpa_perusahaan_ditolak_di_setiap_rute_data(string $jenis): void
    {
        $akun = $jenis === 'tanpa_perusahaan'
            ? $this->pelanggan(User::STATUS_AKTIF)
            : $this->pelanggan(User::STATUS_PENDING);
        $ability = match ($jenis) {
            'pending_penuh', 'tanpa_perusahaan' => 'pelanggan',
            default => 'pelanggan:menunggu',
        };

        $bocor = [];
        $diuji = 0;

        foreach ($this->ruteBerToken() as $kunci => $rute) {
            if (in_array($kunci, self::RUTE_TOKEN_SAJA, true)) {
                continue;
            }

            $diuji++;
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $rute->uri());
            $metode = explode(' ', $kunci)[0];

            $this->permintaanBaru();
            $balasan = $this->withHeaders($this->bearer($akun, $ability))
                ->json($metode, $uri.($metode === 'GET' ? '?q=1' : ''), []);

            if (! in_array($balasan->status(), [401, 403, 404], true)) {
                $bocor[] = $kunci.' → '.$balasan->status();
            }
        }

        // Bukan hijau kosong: daftar rute data memang terbaca (anggota, alat, lacak, sertifikat, ...).
        $this->assertGreaterThanOrEqual(15, $diuji);
        $this->assertSame([], $bocor, "Akun {$jenis} lolos ke rute data:\n  - ".implode("\n  - ", $bocor));
    }

    /**
     * ARAH KEDUA — jalan masuk yang sah tetap terbuka: admin membuat akun lab langsung
     * (panel), dan akun itu bisa masuk.
     */
    public function test_admin_tetap_bisa_membuat_akun_orang_lab(): void
    {
        $akun = User::factory()->create([
            'organization_id' => $this->organisasi()->id,
            'employee_id' => 'SDK-7788',
            'email' => 'teknisi-baru@ptsidik.com',
            'password' => Hash::make($this->sandiBenar),
            'role' => User::ROLE_TEKNISI,
            'status' => User::STATUS_AKTIF,
        ]);

        $this->assertSame(User::STATUS_AKTIF, $akun->status);

        $this->postJson('/api/login', [
            'identifier' => 'SDK-7788',
            'password' => $this->sandiBenar,
        ])->assertOk()->assertJsonStructure(['data' => ['token']]);
    }

    /** @return array<string, RuteTerdaftar> kunci "METODE uri" */
    private function ruteBerToken(): array
    {
        $hasil = [];

        foreach (Route::getRoutes() as $rute) {
            if (! str_starts_with($rute->uri(), self::PREFIX)
                || ! in_array('auth:sanctum', $rute->gatherMiddleware(), true)) {
                continue;
            }

            foreach (array_diff($rute->methods(), ['HEAD']) as $metode) {
                $hasil[$metode.' '.$rute->uri()] = $rute;
            }
        }

        ksort($hasil);

        return $hasil;
    }
}
