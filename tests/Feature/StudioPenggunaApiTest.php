<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio P1 pengelolaan — pengguna & akun menunggu (`/api/studio/users`,
 * `/api/studio/akun-menunggu`). Kontrak: `docs/perintah-frontend-studio-pengguna.md`.
 *
 * Pembungkus memakai ulang `UserController` / `AkunMenungguController` lab; yang
 * diuji di sini pintunya (studio + super_admin), isolasi lab, jejak audit, dan
 * bahwa rute lab tetap tertutup untuk token `studio`.
 */
class StudioPenggunaApiTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
    }

    public function test_daftar_pengguna_hanya_lab_sendiri_dan_akun_internal(): void
    {
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');
        $asing = $this->akunLab($this->labLain, User::ROLE_TEKNISI, 'asing@sidik.test');
        $pelanggan = $this->akunLab($this->lab, User::ROLE_PELANGGAN, 'pelanggan@sidik.test');

        $id = collect($this->studio($this->pemilik, 'GET', '/api/studio/users')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'nama', 'email', 'role', 'status']], 'meta'])
            ->json('data'))->pluck('id')->all();

        $this->assertContains($teknisi->id, $id);
        $this->assertNotContains($asing->id, $id);
        $this->assertNotContains($pelanggan->id, $id);
        $this->assertNotContains($this->pemilik->id, $id);
    }

    public function test_daftar_pengguna_bisa_dicari_dengan_q_atau_search(): void
    {
        $this->akunLab($this->lab, User::ROLE_TEKNISI, 'budi@sidik.test', ['name' => 'Budi Uji']);
        $this->akunLab($this->lab, User::ROLE_TEKNISI, 'sari@sidik.test', ['name' => 'Sari Uji']);

        $this->studio($this->pemilik, 'GET', '/api/studio/users?q=budi')->assertOk()->assertJsonPath('meta.total', 1);
        $this->studio($this->pemilik, 'GET', '/api/studio/users?search=sari')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_ubah_buat_nonaktifkan_aktifkan_dan_reset_sandi(): void
    {
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');

        $this->studio($this->pemilik, 'PUT', "/api/studio/users/{$teknisi->id}", ['nama' => 'Nama Baru'])
            ->assertOk()
            ->assertJsonPath('data.nama', 'Nama Baru');

        $this->studio($this->pemilik, 'POST', '/api/studio/users', [
            'role' => 'admin', 'nama' => 'Admin Baru', 'email' => 'admin.baru@sidik.test',
            'employee_id' => 'EMP-900', 'password' => 'sandi-panjang-1',
        ])->assertCreated()->assertJsonPath('data.role', 'admin');

        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$teknisi->id}/nonaktifkan", ['alasan' => 'Keluar dari lab'])
            ->assertOk();
        $this->assertSame(User::STATUS_NONAKTIF, $teknisi->fresh()->status);

        // Jejak dengan alasan + peran pelaku `super_admin` (aksi Studio tidak menyamar).
        $jejak = AuditLog::query()->where('action', AuditLog::ACTION_AKUN_DINONAKTIFKAN)
            ->where('entity_id', $teknisi->id)->firstOrFail();
        $this->assertSame($this->pemilik->id, $jejak->changed_by);
        $this->assertSame('super_admin', $jejak->new_data['peran_pelaku']);
        $this->assertSame('Keluar dari lab', $jejak->new_data['alasan']);

        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$teknisi->id}/aktifkan")->assertOk();
        $this->assertSame(User::STATUS_AKTIF, $teknisi->fresh()->status);

        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$teknisi->id}/reset-password", ['password' => 'sandi-baru-123'])
            ->assertOk();
    }

    public function test_approve_dan_reject_akun_pending(): void
    {
        $a = User::factory()->pending()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI]);
        $b = User::factory()->pending()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI]);

        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$a->id}/approve", ['role' => 'teknisi'])->assertOk();
        $this->assertSame(User::STATUS_AKTIF, $a->fresh()->status);

        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$b->id}/reject")->assertOk();
        $this->assertSame(User::STATUS_NONAKTIF, $b->fresh()->status);
    }

    public function test_pengguna_lab_lain_dijawab_404_dan_tidak_berubah(): void
    {
        $asing = $this->akunLab($this->labLain, User::ROLE_TEKNISI, 'asing@sidik.test', ['name' => 'Asli']);

        $this->studio($this->pemilik, 'PUT', "/api/studio/users/{$asing->id}", ['nama' => 'Dibajak'])->assertNotFound();
        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$asing->id}/nonaktifkan", ['alasan' => 'uji'])->assertNotFound();
        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$asing->id}/reset-password", ['password' => 'sandi-baru-123'])->assertNotFound();
        $this->studio($this->pemilik, 'POST', "/api/studio/users/{$asing->id}/aktifkan")->assertNotFound();

        $this->assertSame('Asli', $asing->fresh()->name);
        $this->assertSame(User::STATUS_AKTIF, $asing->fresh()->status);
    }

    public function test_akun_menunggu_daftar_setujui_tolak_dan_isolasi_lab(): void
    {
        $lab = User::factory()->pending()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI]);
        $tolak = User::factory()->pending()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI]);
        $asing = User::factory()->pending()->create(['organization_id' => $this->labLain->id, 'role' => User::ROLE_TEKNISI]);

        $id = collect($this->studio($this->pemilik, 'GET', '/api/studio/akun-menunggu')
            ->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$lab->id, $tolak->id], $id);

        $this->studio($this->pemilik, 'POST', "/api/studio/akun-menunggu/{$lab->id}/setujui", ['role' => 'teknisi'])
            ->assertOk()->assertJsonPath('data.status', User::STATUS_AKTIF);
        $this->studio($this->pemilik, 'POST', "/api/studio/akun-menunggu/{$tolak->id}/tolak", ['alasan' => 'Bukan karyawan'])
            ->assertOk();
        $this->assertSame(User::STATUS_NONAKTIF, $tolak->fresh()->status);

        $this->studio($this->pemilik, 'POST', "/api/studio/akun-menunggu/{$asing->id}/setujui", ['role' => 'teknisi'])
            ->assertNotFound();
        $this->assertSame(User::STATUS_PENDING, $asing->fresh()->status);
    }

    public function test_peran_selain_super_admin_dijawab_403_seragam_walau_token_studio_sah(): void
    {
        $pending = User::factory()->pending()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI]);

        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $pengguna = $this->akunLab($this->lab, $peran, "{$peran}@sidik.test");

            foreach ([$pending->id, 99999999] as $id) {
                $this->studio($pengguna, 'PUT', "/api/studio/users/{$id}", ['nama' => 'X'])->assertForbidden();
                $this->studio($pengguna, 'POST', "/api/studio/users/{$id}/approve", ['role' => 'teknisi'])->assertForbidden();
                $this->studio($pengguna, 'POST', "/api/studio/akun-menunggu/{$id}/setujui", ['role' => 'teknisi'])->assertForbidden();
            }

            $this->studio($pengguna, 'GET', '/api/studio/users')->assertForbidden();
            $this->studio($pengguna, 'GET', '/api/studio/akun-menunggu')->assertForbidden();
            $this->studio($pengguna, 'POST', '/api/studio/users', [])->assertForbidden();
        }

        $this->assertSame(User::STATUS_PENDING, $pending->fresh()->status);
    }

    public function test_token_lab_ditolak_di_rute_studio_dan_token_studio_tetap_403_di_rute_lab(): void
    {
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');

        // Token lab (ability internal) milik super admin yang SAMA dengan akun Studio.
        config(['studio.akun' => 'pemilik@sidik.test']);
        $tokenLab = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenLab)->getJson('/api/studio/users')
            ->assertForbidden()->assertJsonPath('kode', 'bukan_token_studio');
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenLab)->putJson("/api/studio/users/{$teknisi->id}", ['nama' => 'X'])->assertForbidden();

        // Sebaliknya: rute lab yang TIDAK dibungkus tetap menolak token studio.
        foreach ([
            ['GET', '/api/users'],
            ['PUT', "/api/users/{$teknisi->id}"],
            ['POST', '/api/users'],
            ['GET', '/api/customers'],
            ['GET', '/api/admin/pengajuan-akun'],
        ] as [$metode, $uri]) {
            $this->studio($this->pemilik, $metode, $uri)
                ->assertForbidden()
                ->assertJsonPath('kode', 'bukan_aplikasi_ini');
        }

        $this->assertSame('teknisi@sidik.test', $teknisi->fresh()->email);
    }

    public function test_studio_buat_akun_admin_dan_teknisi_tolak_viewer_super_admin_pelanggan(): void
    {
        foreach (User::rolesAkunBaru() as $i => $peran) {
            $this->studio($this->pemilik, 'POST', '/api/studio/users', [
                'role' => $peran, 'nama' => "Baru {$peran}", 'email' => "baru.{$peran}@sidik.test",
                'employee_id' => "EMP-80{$i}", 'password' => 'sandi-panjang-1',
            ])->assertCreated()->assertJsonPath('data.role', $peran);

            $akun = User::where('email', "baru.{$peran}@sidik.test")->firstOrFail();
            $this->assertSame($peran, $akun->role);
            $this->assertSame(User::STATUS_AKTIF, $akun->status);
            $this->assertSame($this->pemilik->organization_id, $akun->organization_id);
        }

        foreach ([User::ROLE_VIEWER, User::ROLE_SUPER_ADMIN, User::ROLE_PELANGGAN, 'ngawur'] as $i => $peran) {
            $this->studio($this->pemilik, 'POST', '/api/studio/users', [
                'role' => $peran, 'nama' => 'Tolak', 'email' => "tolak{$i}@sidik.test",
                'employee_id' => "EMP-70{$i}", 'password' => 'sandi-panjang-1',
            ])->assertStatus(422)->assertJsonValidationErrors('role');
            $this->assertDatabaseMissing('users', ['email' => "tolak{$i}@sidik.test"]);
        }
    }

    public function test_tanpa_token_dijawab_401(): void
    {
        $this->getJson('/api/studio/users')->assertUnauthorized();
        $this->getJson('/api/studio/akun-menunggu')->assertUnauthorized();
        $this->postJson('/api/studio/users', [])->assertUnauthorized();
    }

    public function test_rute_pembungkus_bergerbang_studio_super_admin_dan_throttle(): void
    {
        $ditemukan = 0;

        foreach (Route::getRoutes()->getRoutes() as $rute) {
            $uri = $rute->uri();

            if (! str_starts_with($uri, 'api/studio/users') && ! str_starts_with($uri, 'api/studio/akun-menunggu')) {
                continue;
            }

            $ditemukan++;
            $mw = $rute->gatherMiddleware();
            $this->assertContains('studio', $mw, "{$uri}: gerbang studio hilang");
            $this->assertContains('role:super_admin', $mw, "{$uri}: role:super_admin hilang");
            $this->assertNotContains('aplikasi:internal', $mw, "{$uri}: tidak boleh ikut gerbang lab");
            $this->assertNotEmpty(
                array_filter($mw, fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:')),
                "{$uri}: throttle hilang",
            );
        }

        // users: GET, POST, PUT, 5 aksi POST; akun-menunggu: GET + 2 POST.
        $this->assertSame(11, $ditemukan);
    }

    public function test_tulis_pengguna_dibatasi_laju_per_menit(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->studio($this->pemilik, 'POST', '/api/studio/users', [])->assertStatus(422);
        }

        $this->studio($this->pemilik, 'POST', '/api/studio/users', [])->assertStatus(429);
    }
}
