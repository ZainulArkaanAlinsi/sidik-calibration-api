<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Studio\RingkasanStudioController;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/** `GET /api/studio/ringkasan`: angka lencana Beranda dalam satu request, cache 30 detik per organisasi. */
class StudioRingkasanTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
    }

    public function test_menghitung_angka_yang_sama_dengan_daftar_masing_masing(): void
    {
        $this->akunLab($this->lab, User::ROLE_TEKNISI, 'tek@sidik.test');
        $this->akunLab($this->lab, User::ROLE_TEKNISI, 'tunggu@sidik.test', ['status' => User::STATUS_PENDING]);
        Customer::factory()->count(2)->create(['organization_id' => $this->lab->id]);

        $r = $this->studio($this->pemilik, 'GET', '/api/studio/ringkasan')->assertOk();

        $this->assertSame(
            ['akun_menunggu', 'pengajuan_akun', 'penetapan_menunggu', 'pengguna', 'pelanggan', 'alat', 'kemampuan', 'sesi_disetujui', 'sesi_menunggu_approval'],
            array_keys($r->json('data')),
        );

        $d = $r->json('data');
        $this->assertSame(1, $d['akun_menunggu']);
        $this->assertSame(2, $d['pelanggan']);

        // Sama dengan total daftar yang selama ini dipanggil beranda (per_page=1).
        $this->assertSame($this->studio($this->pemilik, 'GET', '/api/studio/akun-menunggu?per_page=1')->json('meta.total'), $d['akun_menunggu']);
        $this->assertSame($this->studio($this->pemilik, 'GET', '/api/studio/users?per_page=1')->json('meta.total'), $d['pengguna']);
        $this->assertSame($this->studio($this->pemilik, 'GET', '/api/studio/customers?per_page=1')->json('meta.total'), $d['pelanggan']);
        $this->assertSame($this->studio($this->pemilik, 'GET', '/api/studio/equipments?per_page=1')->json('meta.total'), $d['alat']);
        $this->assertSame($this->studio($this->pemilik, 'GET', '/api/studio/kemampuan?per_page=1')->json('meta.total'), $d['kemampuan']);
        $this->assertSame($this->studio($this->pemilik, 'GET', '/api/studio/sesi?status=disetujui&per_page=1')->json('meta.total'), $d['sesi_disetujui']);
        $this->assertSame($this->studio($this->pemilik, 'GET', '/api/studio/sesi?status=menunggu_approval&per_page=1')->json('meta.total'), $d['sesi_menunggu_approval']);
    }

    public function test_tidak_mencampur_organisasi_dan_cache_terpisah_per_organisasi(): void
    {
        $pemilikLain = $this->akunLab($this->labLain, User::ROLE_SUPER_ADMIN, 'lain@sidik.test');
        Customer::factory()->count(3)->create(['organization_id' => $this->labLain->id]);

        $this->assertSame(0, $this->studio($this->pemilik, 'GET', '/api/studio/ringkasan')->assertOk()->json('data.pelanggan'));
        $this->assertSame(3, $this->studio($pemilikLain, 'GET', '/api/studio/ringkasan')->assertOk()->json('data.pelanggan'));

        $this->assertTrue(Cache::has(RingkasanStudioController::kunciCache($this->lab->id)));
        $this->assertTrue(Cache::has(RingkasanStudioController::kunciCache($this->labLain->id)));
        $this->assertNotSame(
            RingkasanStudioController::kunciCache($this->lab->id),
            RingkasanStudioController::kunciCache($this->labLain->id),
        );
    }

    public function test_hasil_dicache_30_detik_lalu_dihitung_ulang(): void
    {
        $this->assertSame(0, $this->studio($this->pemilik, 'GET', '/api/studio/ringkasan')->json('data.pelanggan'));

        Customer::factory()->create(['organization_id' => $this->lab->id]);
        $this->assertSame(0, $this->studio($this->pemilik, 'GET', '/api/studio/ringkasan')->json('data.pelanggan'), 'masih dari cache');

        $this->travel(31)->seconds();
        $this->assertSame(1, $this->studio($this->pemilik, 'GET', '/api/studio/ringkasan')->json('data.pelanggan'));
    }

    public function test_hanya_super_admin_dan_tanpa_token_401(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $i => $peran) {
            $u = $this->akunLab($this->lab, $peran, "peran{$i}@sidik.test");
            $this->studio($u, 'GET', '/api/studio/ringkasan')->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->getJson('/api/studio/ringkasan')->assertUnauthorized();
    }
}
