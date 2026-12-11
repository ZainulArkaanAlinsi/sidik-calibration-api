<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio P1 pengelolaan — standar acuan lab (`/api/studio/standards`).
 * Kontrak: `docs/perintah-frontend-studio-pengguna.md`.
 */
class StudioStandarApiTest extends TestCase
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

    public function test_crud_standar_hapus_lunak_dan_pulihkan(): void
    {
        $dibuat = $this->studio($this->pemilik, 'POST', '/api/studio/standards', [
            'nama' => 'Gauge Block Uji', 'serial_number' => 'GB-001', 'ketidakpastian' => 0.0004,
            'satuan_ketidakpastian' => 'mm', 'faktor_cakupan' => 2,
        ])->assertCreated();
        $id = $dibuat->json('data.id');

        $this->assertSame($this->lab->id, Standard::findOrFail($id)->organization_id);

        $this->studio($this->pemilik, 'PUT', "/api/studio/standards/{$id}", ['nama' => 'Gauge Block Uji 2'])->assertOk();
        $this->studio($this->pemilik, 'GET', "/api/studio/standards/{$id}")->assertOk()->assertJsonPath('data.nama', 'Gauge Block Uji 2');
        $this->assertContains($id, collect($this->studio($this->pemilik, 'GET', '/api/studio/standards')->assertOk()->json('data'))->pluck('id')->all());

        $this->studio($this->pemilik, 'DELETE', "/api/studio/standards/{$id}")->assertOk();
        $this->assertSoftDeleted('standards', ['id' => $id]);

        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$id}/pulihkan")->assertOk();
        $this->assertNull(Standard::findOrFail($id)->deleted_at);
    }

    public function test_validasi_lab_berlaku_serial_kembar_dan_faktor_cakupan(): void
    {
        $this->studio($this->pemilik, 'POST', '/api/studio/standards', ['nama' => 'A', 'serial_number' => 'S-1'])->assertCreated();
        $this->studio($this->pemilik, 'POST', '/api/studio/standards', ['nama' => 'B', 'serial_number' => 'S-1'])
            ->assertStatus(422)->assertJsonValidationErrors('serial_number');
        $this->studio($this->pemilik, 'POST', '/api/studio/standards', ['nama' => 'C', 'faktor_cakupan' => 0.5])
            ->assertStatus(422)->assertJsonValidationErrors('faktor_cakupan');
        $this->studio($this->pemilik, 'POST', '/api/studio/standards', ['nama' => 'D', 'ketidakpastian' => '1e400'])
            ->assertStatus(422);

        $this->assertSame(1, Standard::query()->where('organization_id', $this->lab->id)->count());
    }

    public function test_isolasi_lab_daftar_dan_404_lintas_lab(): void
    {
        $milik = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Milik']);
        $asing = Standard::factory()->create(['organization_id' => $this->labLain->id, 'nama' => 'Asing']);

        $id = collect($this->studio($this->pemilik, 'GET', '/api/studio/standards')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($milik->id, $id);
        $this->assertNotContains($asing->id, $id);

        $this->studio($this->pemilik, 'GET', "/api/studio/standards/{$asing->id}")->assertNotFound();
        $this->studio($this->pemilik, 'PUT', "/api/studio/standards/{$asing->id}", ['nama' => 'Dibajak'])->assertNotFound();
        $this->studio($this->pemilik, 'DELETE', "/api/studio/standards/{$asing->id}")->assertNotFound();

        $asing->delete();
        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$asing->id}/pulihkan")->assertNotFound();

        $this->assertSame('Asing', Standard::withTrashed()->findOrFail($asing->id)->nama);
        $this->assertNotNull(Standard::withTrashed()->findOrFail($asing->id)->deleted_at);
    }

    public function test_peran_selain_super_admin_403_dan_token_lab_ditolak(): void
    {
        $milik = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Milik']);

        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $pengguna = $this->akunLab($this->lab, $peran, "{$peran}@sidik.test");

            foreach ([$milik->id, 99999999] as $id) {
                $this->studio($pengguna, 'GET', "/api/studio/standards/{$id}")->assertForbidden();
                $this->studio($pengguna, 'PUT', "/api/studio/standards/{$id}", ['nama' => 'X'])->assertForbidden();
                $this->studio($pengguna, 'DELETE', "/api/studio/standards/{$id}")->assertForbidden();
                $this->studio($pengguna, 'POST', "/api/studio/standards/{$id}/pulihkan")->assertForbidden();
            }

            $this->studio($pengguna, 'GET', '/api/studio/standards')->assertForbidden();
            $this->studio($pengguna, 'POST', '/api/studio/standards', ['nama' => 'Baru'])->assertForbidden();
        }

        $this->assertSame('Milik', $milik->fresh()->nama);
        $this->assertSame(1, Standard::withTrashed()->count());

        // Token lab (ability internal), akun yang sama dengan akun Studio.
        config(['studio.akun' => 'pemilik@sidik.test']);
        $tokenLab = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenLab)->getJson('/api/studio/standards')->assertForbidden();
    }

    public function test_token_studio_tetap_403_di_rute_lab_standar(): void
    {
        $milik = Standard::factory()->create(['organization_id' => $this->lab->id]);

        foreach ([
            ['GET', '/api/standards'],
            ['POST', '/api/standards'],
            ['PUT', "/api/standards/{$milik->id}"],
            ['DELETE', "/api/standards/{$milik->id}"],
            ['POST', "/api/standards/{$milik->id}/pulihkan"],
        ] as [$metode, $uri]) {
            $this->studio($this->pemilik, $metode, $uri)
                ->assertForbidden()
                ->assertJsonPath('kode', 'bukan_aplikasi_ini');
        }

        $this->assertNull($milik->fresh()->deleted_at);
    }

    public function test_rute_pembungkus_bergerbang_studio_super_admin_dan_throttle(): void
    {
        $ditemukan = 0;

        foreach (Route::getRoutes()->getRoutes() as $rute) {
            if (! str_starts_with($rute->uri(), 'api/studio/standards')) {
                continue;
            }

            $ditemukan++;
            $mw = $rute->gatherMiddleware();
            $this->assertContains('studio', $mw, $rute->uri().': gerbang studio hilang');
            $this->assertContains('role:super_admin', $mw, $rute->uri().': role:super_admin hilang');
            $this->assertNotContains('aplikasi:internal', $mw);
            $this->assertNotEmpty(
                array_filter($mw, fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:')),
                $rute->uri().': throttle hilang',
            );
        }

        // GET, POST, GET{id}, PUT, DELETE, ganti, pulihkan.
        $this->assertSame(7, $ditemukan);
    }
}
