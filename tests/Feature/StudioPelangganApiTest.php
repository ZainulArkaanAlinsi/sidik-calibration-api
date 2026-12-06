<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\PengajuanAkunPelanggan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio P1 pengelolaan — pelanggan (`/api/studio/customers`) dan pengajuan akun
 * pelanggan (`/api/studio/admin/pengajuan-akun`). Kontrak:
 * `docs/perintah-frontend-studio-pengguna.md`.
 */
class StudioPelangganApiTest extends TestCase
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

    public function test_crud_pelanggan_hapus_lunak_dan_pulihkan(): void
    {
        $dibuat = $this->studio($this->pemilik, 'POST', '/api/studio/customers', [
            'nama' => 'PT Uji Studio', 'alamat' => 'Jalan Uji 1',
        ])->assertCreated();
        $id = $dibuat->json('data.id');

        $this->assertSame($this->lab->id, Customer::findOrFail($id)->organization_id);

        $this->studio($this->pemilik, 'PUT', "/api/studio/customers/{$id}", ['nama' => 'PT Uji Studio 2'])
            ->assertOk();
        $this->studio($this->pemilik, 'GET', "/api/studio/customers/{$id}")->assertOk();
        $this->studio($this->pemilik, 'GET', '/api/studio/customers?search=Studio 2')
            ->assertOk()->assertJsonPath('meta.total', 1);

        $this->studio($this->pemilik, 'DELETE', "/api/studio/customers/{$id}")->assertOk();
        $this->assertSoftDeleted('customers', ['id' => $id]);

        $this->studio($this->pemilik, 'POST', "/api/studio/customers/{$id}/pulihkan")->assertOk();
        $this->assertNull(Customer::findOrFail($id)->deleted_at);
    }

    public function test_hapus_pelanggan_yang_masih_punya_alat_ditolak_422(): void
    {
        $pt = Customer::factory()->create(['organization_id' => $this->lab->id]);
        $kat = EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'panjang', 'nama' => 'Panjang']);
        Equipment::factory()->create(['organization_id' => $this->lab->id, 'customer_id' => $pt->id, 'equipment_category_id' => $kat->id]);

        $this->studio($this->pemilik, 'DELETE', "/api/studio/customers/{$pt->id}")->assertStatus(422);
        $this->assertNull($pt->fresh()->deleted_at);
    }

    public function test_isolasi_lab_daftar_dan_404_lintas_lab(): void
    {
        $milik = Customer::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'PT Milik']);
        $asing = Customer::factory()->create(['organization_id' => $this->labLain->id, 'nama' => 'PT Asing']);

        $id = collect($this->studio($this->pemilik, 'GET', '/api/studio/customers')->assertOk()->json('data'))
            ->pluck('id')->all();
        $this->assertContains($milik->id, $id);
        $this->assertNotContains($asing->id, $id);

        $this->studio($this->pemilik, 'GET', "/api/studio/customers/{$asing->id}")->assertNotFound();
        $this->studio($this->pemilik, 'PUT', "/api/studio/customers/{$asing->id}", ['nama' => 'Dibajak'])->assertNotFound();
        $this->studio($this->pemilik, 'DELETE', "/api/studio/customers/{$asing->id}")->assertNotFound();

        $asing->delete();
        $this->studio($this->pemilik, 'POST', "/api/studio/customers/{$asing->id}/pulihkan")->assertNotFound();

        $this->assertSame('PT Asing', Customer::withTrashed()->findOrFail($asing->id)->nama);
        $this->assertNotNull(Customer::withTrashed()->findOrFail($asing->id)->deleted_at);
    }

    public function test_pengajuan_akun_daftar_setujui_tolak_dan_isolasi(): void
    {
        $pemohon = User::factory()->create([
            'organization_id' => $this->lab->id, 'role' => User::ROLE_PELANGGAN, 'status' => 'pending_verifikasi',
        ]);
        $pengajuan = PengajuanAkunPelanggan::factory()->create([
            'organization_id' => $this->lab->id, 'user_id' => $pemohon->id,
        ]);
        $asing = PengajuanAkunPelanggan::factory()->create(['organization_id' => $this->labLain->id]);

        $id = collect($this->studio($this->pemilik, 'GET', '/api/studio/admin/pengajuan-akun')->assertOk()->json('data'))
            ->pluck('id')->all();
        $this->assertContains($pengajuan->id, $id);
        $this->assertNotContains($asing->id, $id);

        $this->studio($this->pemilik, 'POST', "/api/studio/admin/pengajuan-akun/{$asing->id}/tolak", ['alasan' => 'Data perusahaan tidak bisa diverifikasi.'])
            ->assertNotFound();
        $this->studio($this->pemilik, 'POST', "/api/studio/admin/pengajuan-akun/{$asing->id}/setujui", ['pelanggan_baru' => ['nama' => 'PT Baru Uji']])
            ->assertNotFound();

        $this->studio($this->pemilik, 'POST', "/api/studio/admin/pengajuan-akun/{$pengajuan->id}/tolak", [
            'alasan' => 'Data perusahaan tidak bisa diverifikasi.',
        ])->assertSuccessful();
        $this->assertSame(PengajuanAkunPelanggan::STATUS_DITOLAK, $pengajuan->fresh()->status);
    }

    public function test_peran_selain_super_admin_403_dan_token_lab_ditolak(): void
    {
        $pt = Customer::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'PT Milik']);

        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $pengguna = $this->akunLab($this->lab, $peran, "{$peran}@sidik.test");

            foreach ([$pt->id, 99999999] as $id) {
                $this->studio($pengguna, 'GET', "/api/studio/customers/{$id}")->assertForbidden();
                $this->studio($pengguna, 'PUT', "/api/studio/customers/{$id}", ['nama' => 'X'])->assertForbidden();
                $this->studio($pengguna, 'DELETE', "/api/studio/customers/{$id}")->assertForbidden();
                $this->studio($pengguna, 'POST', "/api/studio/customers/{$id}/pulihkan")->assertForbidden();
            }

            $this->studio($pengguna, 'GET', '/api/studio/customers')->assertForbidden();
            $this->studio($pengguna, 'POST', '/api/studio/customers', ['nama' => 'PT Baru'])->assertForbidden();
            $this->studio($pengguna, 'GET', '/api/studio/admin/pengajuan-akun')->assertForbidden();
        }

        $this->assertSame('PT Milik', $pt->fresh()->nama);
        $this->assertSame(1, Customer::withTrashed()->count());

        // Token lab (ability internal), akun yang sama dengan akun Studio.
        config(['studio.akun' => 'pemilik@sidik.test']);
        $tokenLab = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenLab)->getJson('/api/studio/customers')->assertForbidden();
    }

    public function test_token_studio_tetap_403_di_rute_lab_pelanggan(): void
    {
        $pt = Customer::factory()->create(['organization_id' => $this->lab->id]);

        foreach ([
            ['GET', '/api/customers'],
            ['POST', '/api/customers'],
            ['PUT', "/api/customers/{$pt->id}"],
            ['DELETE', "/api/customers/{$pt->id}"],
            ['POST', "/api/customers/{$pt->id}/pulihkan"],
            ['GET', '/api/admin/pengajuan-akun'],
        ] as [$metode, $uri]) {
            $this->studio($this->pemilik, $metode, $uri)
                ->assertForbidden()
                ->assertJsonPath('kode', 'bukan_aplikasi_ini');
        }

        $this->assertNull($pt->fresh()->deleted_at);
    }

    public function test_rute_pembungkus_bergerbang_studio_super_admin_dan_throttle(): void
    {
        $ditemukan = 0;

        foreach (Route::getRoutes()->getRoutes() as $rute) {
            $uri = $rute->uri();

            if (! str_starts_with($uri, 'api/studio/customers') && ! str_starts_with($uri, 'api/studio/admin/pengajuan-akun')) {
                continue;
            }

            $ditemukan++;
            $mw = $rute->gatherMiddleware();
            $this->assertContains('studio', $mw, "{$uri}: gerbang studio hilang");
            $this->assertContains('role:super_admin', $mw, "{$uri}: role:super_admin hilang");
            $this->assertNotContains('aplikasi:internal', $mw);
            $this->assertNotEmpty(
                array_filter($mw, fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:')),
                "{$uri}: throttle hilang",
            );
        }

        // customers: GET, POST, GET{id}, PUT, DELETE, pulihkan; pengajuan: GET + 2 POST.
        $this->assertSame(9, $ditemukan);
    }
}
