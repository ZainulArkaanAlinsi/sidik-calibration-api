<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\FiturSaklar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio — saklar fitur lab (`/api/studio/fitur`), controller lab dipakai ulang.
 * Kontrak: `docs/perintah-frontend-studio-fitur.md`.
 */
class StudioFiturApiTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const ALASAN = 'OCR salah baca terus sejak kemarin';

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

    public function test_baca_daftar_fitur_dan_status(): void
    {
        $res = $this->studio($this->pemilik, 'GET', '/api/studio/fitur')->assertOk();

        $this->assertSame(FiturSaklar::kode(), collect($res->json('data.fitur'))->pluck('kode')->all());
        $this->assertSame([], $res->json('data.fitur_nonaktif'));
        $res->assertJsonStructure(['data' => ['fitur' => [['kode', 'label', 'deskripsi', 'aktif']], 'fitur_nonaktif']]);
        $this->assertNotContains(false, collect($res->json('data.fitur'))->pluck('aktif')->all());
    }

    public function test_ubah_saklar_tercatat_audit_dan_terbaca_rute_lab(): void
    {
        $kode = FiturSaklar::kode()[0];

        $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', ['fitur_nonaktif' => [$kode], 'alasan' => self::ALASAN])
            ->assertOk()
            ->assertJsonPath('perubahan.dimatikan', [$kode]);

        $this->assertSame([$kode], FiturSaklar::nonaktif($this->lab->fresh()));
        $this->studio($this->pemilik, 'GET', '/api/studio/fitur')->assertJsonPath('data.fitur_nonaktif', [$kode]);

        $audit = AuditLog::query()->where('action', AuditLog::ACTION_FITUR_DIMATIKAN)->latest('id')->firstOrFail();
        $this->assertSame($this->lab->id, $audit->organization_id);
        $this->assertSame($this->pemilik->id, $audit->changed_by);
        $this->assertSame(self::ALASAN, $audit->new_data['alasan']);
        $this->assertSame([], $audit->old_data['fitur_nonaktif']);

        // Rute lab membaca keadaan yang sama (token lab, ability internal).
        $this->app['auth']->forgetGuards();
        $tokenLab = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;
        $this->withToken($tokenLab)->getJson('/api/organization/fitur')
            ->assertOk()->assertJsonPath('data.fitur_nonaktif', [$kode]);

        // Nyalakan lagi.
        $this->app['auth']->forgetGuards();
        $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', ['fitur_nonaktif' => [], 'alasan' => self::ALASAN])
            ->assertOk()->assertJsonPath('perubahan.dinyalakan', [$kode]);
        $this->assertSame([], FiturSaklar::nonaktif($this->lab->fresh()));
        $this->assertSame(1, AuditLog::query()->where('action', AuditLog::ACTION_FITUR_DINYALAKAN)->count());
    }

    public function test_beberapa_saklar_sekaligus(): void
    {
        $semua = FiturSaklar::kode();
        $this->assertGreaterThanOrEqual(2, count($semua));
        $dua = array_slice($semua, 0, 2);

        $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', ['fitur_nonaktif' => $dua, 'alasan' => self::ALASAN])
            ->assertOk()->assertJsonPath('perubahan.dimatikan', $dua);
        $this->assertSame($dua, FiturSaklar::nonaktif($this->lab->fresh()));
    }

    public function test_nilai_tak_dikenal_dan_fitur_inti_ditolak_422(): void
    {
        $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', ['fitur_nonaktif' => ['tidak_ada'], 'alasan' => self::ALASAN])
            ->assertStatus(422)->assertJsonValidationErrors('fitur_nonaktif.0');

        foreach (FiturSaklar::INTI as $inti) {
            $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', ['fitur_nonaktif' => [$inti], 'alasan' => self::ALASAN])
                ->assertStatus(422)->assertJsonValidationErrors('fitur_nonaktif.0');
        }

        $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', ['fitur_nonaktif' => []])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');
        $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', ['alasan' => self::ALASAN])
            ->assertStatus(422)->assertJsonValidationErrors('fitur_nonaktif');

        $this->assertSame([], FiturSaklar::nonaktif($this->lab->fresh()));
        $this->assertSame(0, AuditLog::query()->where('action', AuditLog::ACTION_FITUR_DIMATIKAN)->count());
    }

    public function test_lab_lain_tidak_terpengaruh_dan_organization_id_di_body_diabaikan(): void
    {
        $kode = FiturSaklar::kode()[0];
        $auditLabLain = AuditLog::query()->where('organization_id', $this->labLain->id)->count();

        $this->studio($this->pemilik, 'PUT', '/api/studio/fitur', [
            'fitur_nonaktif' => [$kode], 'alasan' => self::ALASAN, 'organization_id' => $this->labLain->id,
        ])->assertOk();

        $this->assertSame([$kode], FiturSaklar::nonaktif($this->lab->fresh()));
        $this->assertSame([], FiturSaklar::nonaktif($this->labLain->fresh()));
        $this->assertSame($auditLabLain, AuditLog::query()->where('organization_id', $this->labLain->id)->count());
    }

    public function test_peran_selain_super_admin_403_dan_token_lab_ditolak(): void
    {
        $kode = FiturSaklar::kode()[0];

        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $pengguna = $this->akunLab($this->lab, $peran, "{$peran}@sidik.test");

            $this->studio($pengguna, 'GET', '/api/studio/fitur')->assertForbidden();
            $this->studio($pengguna, 'PUT', '/api/studio/fitur', ['fitur_nonaktif' => [$kode], 'alasan' => self::ALASAN])
                ->assertForbidden();
        }

        $this->assertSame([], FiturSaklar::nonaktif($this->lab->fresh()));

        config(['studio.akun' => 'pemilik@sidik.test']);
        $tokenLab = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenLab)->getJson('/api/studio/fitur')->assertForbidden();
        $this->withToken($tokenLab)->putJson('/api/studio/fitur', ['fitur_nonaktif' => [], 'alasan' => self::ALASAN])->assertForbidden();
    }

    public function test_token_studio_tetap_403_di_rute_lab_fitur(): void
    {
        $this->studio($this->pemilik, 'GET', '/api/organization/fitur')
            ->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');
        $this->studio($this->pemilik, 'PUT', '/api/organization/fitur', ['fitur_nonaktif' => [], 'alasan' => self::ALASAN])
            ->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');
    }

    public function test_tanpa_token_401(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/studio/fitur')->assertUnauthorized();
    }

    public function test_rute_pembungkus_bergerbang_studio_super_admin_dan_throttle(): void
    {
        $ditemukan = 0;

        foreach (Route::getRoutes()->getRoutes() as $rute) {
            if (! str_starts_with($rute->uri(), 'api/studio/fitur')) {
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

        $this->assertSame(2, $ditemukan);
    }
}
