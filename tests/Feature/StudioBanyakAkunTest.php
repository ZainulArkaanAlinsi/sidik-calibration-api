<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WorkbookMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * Keputusan pemilik 9 Des 2026 (menggantikan K-50-12 "satu akun"): Sidik Studio dipakai
 * SEMUA super admin AKTIF sebuah lab. `STUDIO_AKUN` tidak lagi menentukan akses.
 *
 * Dikunci di sini: dua super admin sama-sama dapat token `studio`; admin/teknisi/viewer/
 * pelanggan dan super admin nonaktif/pending ditolak; lab lain terisolasi; token lab ke
 * rute Studio -> 403; token studio ke rute lab -> 403; aplikasi lapangan tidak berubah;
 * token mati begitu peran dicabut atau akun dinonaktifkan.
 */
class StudioBanyakAkunTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private const SANDI = 'sandi-akun-studio-1';

    private const STUDIO = ['X-Klien' => 'sidik-studio', 'X-Versi-Klien' => '1.0.0'];

    private Organization $lab;

    private User $pemilik;

    private WorkbookMaster $wb;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->siapkanFolderUji();

        $this->lab = Organization::factory()->create();
        $this->pemilik = $this->akun(User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');

        $this->artisan('studio:impor-workbook', ['--csv' => true, '--akar' => $this->buatAkarCsv(), '--organisasi' => (string) $this->lab->id, '--oleh' => $this->olehLab($this->lab)])->assertSuccessful();
        $this->wb = WorkbookMaster::query()->where('nama', 'Master_Olah_Data_Micrometer_0-25mm')->sole();
        // Perintah artisan memasang user di guard `web` (Auth::setUser); Sanctum membacanya
        // sebagai sesi dan mengabaikan Bearer token. Bersihkan sebelum menguji token.
        $this->app['auth']->forgetGuards();
    }

    protected function tearDown(): void
    {
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    public function test_akun_studio_login_dari_klien_studio_dapat_token_studio_saja(): void
    {
        $respons = $this->postJson('/api/login', ['identifier' => 'pemilik@sidik.test', 'password' => self::SANDI], self::STUDIO)
            ->assertOk()
            ->assertJsonPath('data.user.email', 'pemilik@sidik.test');

        $token = PersonalAccessToken::findToken((string) $respons->json('data.token'));
        $this->assertSame(['studio'], $token->abilities);
        $this->assertSame('studio', $token->name);

        $this->app['auth']->forgetGuards();
        $this->withToken((string) $respons->json('data.token'))
            ->getJson('/api/studio/workbook', self::STUDIO)
            ->assertOk();
    }

    public function test_dua_super_admin_sama_sama_dapat_token_studio_dan_studio_akun_diabaikan(): void
    {
        $kedua = $this->akun(User::ROLE_SUPER_ADMIN, 'kedua@sidik.test');

        foreach (['', 'orang.lain@sidik.test'] as $env) {
            config(['studio.akun' => $env]);

            foreach (['pemilik@sidik.test', 'kedua@sidik.test'] as $email) {
                $r = $this->postJson('/api/login', ['identifier' => $email, 'password' => self::SANDI], self::STUDIO)
                    ->assertOk()->assertJsonPath('data.user.email', $email);
                $this->assertSame(['studio'], PersonalAccessToken::findToken((string) $r->json('data.token'))->abilities);

                $this->app['auth']->forgetGuards();
                $this->withToken((string) $r->json('data.token'))->getJson('/api/studio/workbook', self::STUDIO)->assertOk();
                $this->app['auth']->forgetGuards();
            }
        }

        $this->assertSame(2, $kedua->tokens()->count());
    }

    public function test_peran_selain_super_admin_ditolak_403_dan_tidak_dapat_token(): void
    {
        // Admin & teknisi boleh sejak 15 Des 2026 (StudioBarengTest).
        foreach ([User::ROLE_VIEWER, User::ROLE_PELANGGAN] as $role) {
            $lain = $this->akun($role, "{$role}.lain@sidik.test");

            $this->postJson('/api/login', ['identifier' => $lain->email, 'password' => self::SANDI], self::STUDIO)
                ->assertForbidden()
                ->assertJsonMissingPath('data.token');

            $this->assertSame(0, $lain->tokens()->count(), $role);
        }

        // Sandi salah tetap 401 (tidak membocorkan siapa akun Studio).
        $this->postJson('/api/login', ['identifier' => 'pemilik@sidik.test', 'password' => 'salah'], self::STUDIO)->assertUnauthorized();
    }

    public function test_super_admin_tidak_aktif_tidak_dapat_token_studio(): void
    {
        foreach ([User::STATUS_NONAKTIF, User::STATUS_PENDING] as $status) {
            $sa = $this->akun(User::ROLE_SUPER_ADMIN, "sa.{$status}@sidik.test");
            $sa->forceFill(['status' => $status])->save();

            $r = $this->postJson('/api/login', ['identifier' => $sa->email, 'password' => self::SANDI], self::STUDIO);
            $this->assertNotSame(200, $r->status(), $status);
            $r->assertJsonMissingPath('data.token');
            $this->assertSame(0, $sa->tokens()->count(), $status);
        }
    }

    public function test_super_admin_lab_lain_dapat_token_tapi_hanya_melihat_labnya(): void
    {
        $labLain = Organization::factory()->create();
        $asing = User::factory()->create([
            'organization_id' => $labLain->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF,
            'email' => 'asing@lab-lain.test', 'password' => Hash::make(self::SANDI),
        ]);
        $token = $asing->createToken('studio', ['studio'])->plainTextToken;

        $this->withToken($token)->getJson('/api/studio/workbook', self::STUDIO)->assertOk()
            ->assertJsonMissing(['nama' => 'Master_Olah_Data_Micrometer_0-25mm']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson("/api/studio/workbook/{$this->wb->id}", self::STUDIO)->assertNotFound();
    }

    public function test_token_studio_mati_begitu_peran_super_admin_dicabut(): void
    {
        $token = $this->pemilik->createToken('studio', ['studio'])->plainTextToken;
        $this->pemilik->forceFill(['role' => User::ROLE_VIEWER])->save();

        $this->withToken($token)->getJson('/api/studio/workbook')
            ->assertForbidden()
            ->assertJsonPath('kode', 'bukan_akun_studio');
    }

    public function test_aplikasi_lapangan_tidak_berubah_walau_akunnya_akun_studio(): void
    {
        // Tanpa X-Klien: token `internal` seperti biasa, dan hanya itu.
        $respons = $this->postJson('/api/login', ['identifier' => 'pemilik@sidik.test', 'password' => self::SANDI])->assertOk();
        $token = PersonalAccessToken::findToken((string) $respons->json('data.token'));
        $this->assertSame(['internal'], $token->abilities);

        $this->app['auth']->forgetGuards();
        $this->withToken((string) $respons->json('data.token'))->getJson('/api/me')->assertOk();

        // ...dan token lab itu TIDAK membuka Studio, walau akunnya akun Studio.
        $this->app['auth']->forgetGuards();
        $this->withToken((string) $respons->json('data.token'))->getJson('/api/studio/workbook')
            ->assertForbidden()
            ->assertJsonPath('kode', 'bukan_token_studio');
    }

    public function test_token_lab_dan_sesi_apa_pun_ditolak_di_rute_studio(): void
    {
        $uri = '/api/studio/workbook';
        $lain = [User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER, User::ROLE_SUPER_ADMIN];

        foreach ($lain as $role) {
            $user = $this->akun($role, $role.'@lab.test');

            // Token lab baru (`internal`) dan lama (wildcard).
            foreach ([['internal'], ['*']] as $abilities) {
                Sanctum::actingAs($user, $abilities);
                $this->getJson($uri)->assertForbidden();
                $this->postJson($uri.'/impor', [])->assertForbidden();
                $this->postJson($uri."/{$this->wb->id}/hitung", ['edit' => []])->assertForbidden();
                $this->app['auth']->forgetGuards();
            }

            // Sesi web/panel (TransientToken) juga tidak.
            $this->actingAs($user)->getJson($uri)->assertForbidden();
            $this->app['auth']->forgetGuards();
        }

        // Akun Studio sendiri dengan token/sesi LAB tetap tertolak di Studio.
        Sanctum::actingAs($this->pemilik, ['*']);
        $this->getJson($uri)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->pemilik)->getJson($uri)->assertForbidden();
        $this->app['auth']->forgetGuards();

        // Token studio milik akun yang BUKAN super admin (mis. dicetak tangan).
        Sanctum::actingAs($this->akun(User::ROLE_VIEWER, 'bukan-super@lab.test'), ['studio']);
        $this->getJson($uri)->assertForbidden()->assertJsonPath('kode', 'bukan_akun_studio');
        $this->app['auth']->forgetGuards();

        $this->getJson($uri)->assertUnauthorized();
    }

    public function test_token_studio_ditolak_di_rute_lab(): void
    {
        $token = $this->pemilik->createToken('studio', ['studio'])->plainTextToken;

        foreach (['/api/me', '/api/me/permissions', '/api/equipments', '/api/calibrations', '/api/certificates'] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson($uri)
                ->assertForbidden()
                ->assertJsonPath('kode', 'bukan_aplikasi_ini');
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/logout')->assertForbidden();
    }

    public function test_token_studio_boleh_membaca_data_acuan_tapi_hanya_super_admin(): void
    {
        $token = $this->pemilik->createToken('studio', ['studio'])->plainTextToken;

        foreach (['/api/data-acuan/paket', '/api/data-acuan/paket/tidak-ada', '/api/data-acuan/versi/999999'] as $uri) {
            $this->app['auth']->forgetGuards();
            $status = $this->withToken($token)->getJson($uri)->status();
            $this->assertContains($status, [200, 404], "{$uri} -> {$status}");
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/data-acuan/paket')->assertOk();

        // Token berability studio milik akun lain: ditolak walau abilitynya benar.
        $lain = $this->akun(User::ROLE_ADMIN, 'lain@lab.test')->createToken('studio', ['studio'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($lain)->getJson('/api/data-acuan/paket')
            ->assertForbidden()->assertJsonPath('kode', 'bukan_akun_studio');

        // Peran dicabut: token lama mati juga di rute baca lab ini.
        $this->pemilik->forceFill(['role' => User::ROLE_ADMIN])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/data-acuan/paket')->assertForbidden();
    }

    public function test_token_studio_tetap_ditolak_di_rute_lab_non_data_acuan_dan_semua_rute_tulis_lab(): void
    {
        $token = $this->pemilik->createToken('studio', ['studio'])->plainTextToken;

        foreach (['/api/standards', '/api/rooms', '/api/customers/lookup', '/api/laporan/kalibrasi'] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson($uri)->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/standards', [])->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');
    }

    public function test_akun_studio_nonaktif_401_dan_semua_tokennya_dicabut(): void
    {
        $token = $this->pemilik->createToken('studio', ['studio'])->plainTextToken;
        $this->pemilik->forceFill(['status' => User::STATUS_NONAKTIF])->save();

        $this->withToken($token)->getJson('/api/studio/workbook')
            ->assertUnauthorized()
            ->assertJsonPath('kode', 'akun_nonaktif');

        $this->assertSame(0, $this->pemilik->tokens()->count());
    }

    public function test_studio_me_memuat_izin_penuh_dan_keluar_mencabut_token(): void
    {
        $token = $this->pemilik->createToken('studio', ['studio'])->plainTextToken;

        $me = $this->withToken($token)->getJson('/api/studio/me')->assertOk();
        $me->assertJsonPath('data.user.email', 'pemilik@sidik.test')->assertJsonPath('data.izin.role', 'studio');
        $this->assertEqualsCanonicalizing(
            ['workbook.lihat', 'workbook.hitung', 'workbook.impor', 'workbook.sel-terkunci.sunting', 'data-acuan.lihat'],
            $me->json('data.izin.boleh'),
        );

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/studio/logout')->assertOk();
        $this->assertSame(0, $this->pemilik->tokens()->count());
    }

    public function test_izin_workbook_tidak_bocor_ke_matriks_izin_lab(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER, User::ROLE_SUPER_ADMIN] as $role) {
            $boleh = $this->actingAs($this->akun($role, "izin.{$role}@lab.test"))->getJson('/api/me/permissions')->assertOk()->json('data.boleh');
            $this->assertSame([], array_values(array_filter($boleh, static fn (string $i): bool => str_starts_with($i, 'workbook.'))), $role);
            $this->app['auth']->forgetGuards();
        }
    }

    private function akun(string $role, string $email): User
    {
        return User::factory()->create([
            'organization_id' => $this->lab->id,
            'role' => $role,
            'status' => User::STATUS_AKTIF,
            'email' => $email,
            'password' => Hash::make(self::SANDI),
        ]);
    }
}
