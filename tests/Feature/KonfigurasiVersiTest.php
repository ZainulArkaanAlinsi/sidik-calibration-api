<?php

namespace Tests\Feature;

use App\Models\CalibrationCapability;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * `konfigurasi_versi` di GET /me/permissions: stabil bila tidak ada perubahan,
 * berubah bila konfigurasi organisasi pengguna berubah, dan buta terhadap
 * organisasi lain.
 */
class KonfigurasiVersiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->admin = User::factory()->create([
            'organization_id' => $this->org->id,
            'role' => User::ROLE_ADMIN,
        ]);
    }

    private function versi(?User $user = null): string
    {
        Sanctum::actingAs($user ?? $this->admin->fresh(), ['internal']);
        $r = $this->getJson('/api/me/permissions')->assertOk();
        $v = $r->json('data.konfigurasi_versi');
        $this->assertIsString($v);
        $this->assertLessThanOrEqual(64, strlen($v));

        return $v;
    }

    private function maju(): void
    {
        $this->travel(5)->seconds();
    }

    public function test_stabil_tanpa_perubahan_dan_bentuk_lain_tetap(): void
    {
        $a = $this->versi();
        $this->assertSame($a, $this->versi());
        $this->getJson('/api/me/permissions')->assertJsonStructure(['data' => ['fitur_nonaktif']]);
    }

    public function test_berubah_saat_settings_organisasi_diubah(): void
    {
        $a = $this->versi();
        $this->maju();
        $this->org->update(['settings' => ['fitur_nonaktif' => ['ocr_cloud']]]);
        $this->assertNotSame($a, $this->versi());
    }

    public function test_berubah_saat_standar_dibuat_diubah_dihapus(): void
    {
        $a = $this->versi();
        $this->maju();
        $s = Standard::factory()->create(['organization_id' => $this->org->id]);
        $b = $this->versi();
        $this->assertNotSame($a, $b);
        $this->maju();
        $s->update(['nama' => 'Nama baru']);
        $c = $this->versi();
        $this->assertNotSame($b, $c);
        $this->maju();
        $s->delete();
        $this->assertNotSame($c, $this->versi());
    }

    public function test_berubah_saat_alat_pelanggan_dan_kategori_berubah(): void
    {
        $a = $this->versi();
        $this->maju();
        $alat = Equipment::factory()->create(['organization_id' => $this->org->id]);
        $b = $this->versi();
        $this->assertNotSame($a, $b);

        $this->maju();
        $alat->update(['merk' => 'Merk lain']);
        $c = $this->versi();
        $this->assertNotSame($b, $c);

        $this->maju();
        $pel = Customer::factory()->create(['organization_id' => $this->org->id]);
        $d = $this->versi();
        $this->assertNotSame($c, $d);
        $this->maju();
        $pel->update(['nama' => 'PT Baru']);
        $e = $this->versi();
        $this->assertNotSame($d, $e);

        $this->maju();
        $kat = EquipmentCategory::query()->where('organization_id', $this->org->id)->first()
            ?? EquipmentCategory::factory()->create(['organization_id' => $this->org->id]);
        $f = $this->versi();
        $this->maju();
        $kat->update(['nama' => 'Kategori ganti']);
        $this->assertNotSame($f, $this->versi());
    }

    public function test_berubah_saat_cmc_diubah(): void
    {
        $kat = EquipmentCategory::factory()->create(['organization_id' => $this->org->id]);
        $this->maju();
        $a = $this->versi();
        $this->maju();
        $id = DB::table('calibration_capabilities')->insertGetId($this->barisKemampuan($kat));
        $b = $this->versi();
        $this->assertNotSame($a, $b);
        $this->maju();
        DB::table('calibration_capabilities')->where('id', $id)->update(['updated_at' => now()]);
        $this->assertNotSame($b, $this->versi());
    }

    public function test_berubah_saat_parameter_metode_disetujui_bukan_saat_menunggu(): void
    {
        $a = $this->versi();
        $this->maju();
        $id = DB::table('parameter_metode_penetapan')->insertGetId([
            'kunci' => 'uji.kunci', 'nomor' => 1, 'nilai' => 'x',
            'berlaku_mulai' => now()->addDay()->toDateString(), 'dicatat_pada' => now(),
            'status' => 'menunggu_tm', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame($a, $this->versi(), 'menunggu_tm tidak memengaruhi angka');
        $this->maju();
        DB::table('parameter_metode_penetapan')->where('id', $id)
            ->update(['status' => 'disetujui', 'updated_at' => now()]);
        $this->assertNotSame($a, $this->versi());
    }

    public function test_berubah_saat_role_pengguna_diubah(): void
    {
        $a = $this->versi();
        $this->maju();
        $this->admin->forceFill(['role' => User::ROLE_VIEWER])->save();
        $this->assertNotSame($a, $this->versi());
    }

    public function test_perubahan_organisasi_lain_tidak_mengubah_versi_dan_tidak_bocor(): void
    {
        $lain = Organization::factory()->create();
        $a = $this->versi();
        $this->maju();
        $lain->update(['settings' => ['fitur_nonaktif' => ['ocr_cloud']]]);
        Standard::factory()->create(['organization_id' => $lain->id]);
        // Factory alat mengambil kategori/pelanggan org pertama bila tak diberi.
        $pelLain = Customer::factory()->create(['organization_id' => $lain->id]);
        $katLain = EquipmentCategory::factory()->create(['organization_id' => $lain->id]);
        Equipment::factory()->create([
            'organization_id' => $lain->id,
            'customer_id' => $pelLain->id,
            'equipment_category_id' => $katLain->id,
        ]);
        $this->assertSame($a, $this->versi());

        $r = $this->getJson('/api/me/permissions')->assertOk();
        $this->assertStringNotContainsString((string) $lain->nama, $r->getContent());
    }

    /** @return array<string, mixed> */
    private function barisKemampuan(EquipmentCategory $kat): array
    {
        $k = CalibrationCapability::factory()->make([
            'organization_id' => $this->org->id,
            'equipment_category_id' => $kat->id,
        ]);

        return $k->getAttributes() + ['created_at' => now(), 'updated_at' => now()];
    }
}
