<?php

namespace Tests\Feature;

use App\Jobs\GenerateCertificate;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `GET /api/studio/sertifikat/{id}/unduh` — pintu PDF untuk layar "Uji alur" Studio.
 * Controller-nya sama dengan `/api/certificates/{id}/download`, yang tetap menolak
 * token Studio.
 */
class StudioUnduhSertifikatTest extends TestCase
{
    use RefreshDatabase;

    private const STUDIO = ['X-Klien' => 'sidik-studio', 'X-Versi-Klien' => '1.0.0'];

    private User $pemilik;

    private User $admin;

    private Certificate $sertifikat;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        Organization::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->pemilik = User::factory()->create([
            'role' => User::ROLE_SUPER_ADMIN,
            'status' => User::STATUS_AKTIF,
            'password' => Hash::make('sandi-akun-studio-1'),
        ]);
        config(['studio.akun' => strtolower((string) $this->pemilik->email)]);

        $teknisi = User::factory()->create();
        $alat = Equipment::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => EquipmentCategory::factory()->create(['kode' => 'panjang'])->id,
            'satuan' => 'mm', 'resolusi' => 0.01, 'toleransi' => 0.05,
        ]);
        $standar = Standard::factory()->create();

        $this->actingAs($teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => [50.02, 50.01, 50.03]]],
        ])->assertCreated();

        $sesi = CalibrationSession::latest('id')->firstOrFail();
        $sesi->update(['status' => CalibrationSession::STATUS_DISETUJUI]);
        (new GenerateCertificate($sesi->id, $this->admin->id))->handle();
        $this->sertifikat = $sesi->certificate()->firstOrFail();

        $this->app['auth']->forgetGuards();
    }

    /** @return array<string, string> */
    private function bearer(User $user, array $ability): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('uji', $ability)->plainTextToken];
    }

    public function test_token_studio_super_admin_dapat_pdf(): void
    {
        $respons = $this->withHeaders($this->bearer($this->pemilik, ['studio']) + self::STUDIO)
            ->get("/api/studio/sertifikat/{$this->sertifikat->id}/unduh")
            ->assertOk();

        $this->assertStringContainsString('application/pdf', (string) $respons->headers->get('content-type'));
        $respons->assertDownload('Sertifikat-'.str_replace('/', '-', $this->sertifikat->nomor).'.pdf');
    }

    public function test_token_lab_ditolak_403_di_rute_studio(): void
    {
        $this->withHeaders($this->bearer($this->admin, ['internal']))
            ->getJson("/api/studio/sertifikat/{$this->sertifikat->id}/unduh")
            ->assertForbidden();
    }

    public function test_tanpa_token_401(): void
    {
        $this->getJson("/api/studio/sertifikat/{$this->sertifikat->id}/unduh")->assertUnauthorized();
    }

    public function test_rute_unduh_lab_tetap_menolak_token_studio(): void
    {
        $this->withHeaders($this->bearer($this->pemilik, ['studio']) + self::STUDIO)
            ->getJson("/api/certificates/{$this->sertifikat->id}/download")
            ->assertForbidden()
            ->assertJsonPath('kode', 'bukan_aplikasi_ini');
    }
}
