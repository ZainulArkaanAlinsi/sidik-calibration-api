<?php

namespace Tests\Feature;

use App\Models\CalibrationCapability;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/** Studio Kemampuan CMC memberi tahu dari mana lantai CMC dibaca (`sumber_cmc`) dan memperingatkan sunting yang tak berlaku. */
class StudioKemampuanSumberCmcTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private User $pemilik;

    private EquipmentCategory $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $lab = Organization::factory()->create();
        $this->pemilik = $this->akunLab($lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
        $this->kategori = EquipmentCategory::factory()->create([
            'organization_id' => $lab->id, 'kode' => 'umum', 'nama' => 'Umum',
        ]);
    }

    private function baris(string $kodeProfil): CalibrationCapability
    {
        $nama = app(CalibrationProfileRegistry::class)->untukKode($kodeProfil)->namaAlatKemampuan();
        $k = CalibrationCapability::factory()->create([
            'organization_id' => $this->kategori->organization_id,
            'equipment_category_id' => $this->kategori->id,
            'nama_alat' => $nama, 'range_min' => 0, 'range_max' => 100,
            'ketidakpastian_terbaik' => 0.05, 'satuan_ketidakpastian' => 'mm', 'faktor_cakupan' => 2,
        ]);
        $k->sumber = CalibrationCapability::SUMBER_ADMIN;
        CalibrationCapability::tanpaAudit(fn () => $k->save());

        return $k->fresh();
    }

    public function test_daftar_dan_detail_memuat_sumber_cmc_per_baris(): void
    {
        $acuan = $this->baris('micrometer');
        $db = $this->baris('hydrometer');
        $tanpa = $this->baris('height_gauge');

        $daftar = collect($this->studio($this->pemilik, 'GET', '/api/studio/kemampuan')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('acuan', $daftar[$acuan->id]['sumber_cmc']);
        $this->assertSame('micrometer', $daftar[$acuan->id]['paket_acuan']);
        $this->assertSame('kemampuan', $daftar[$db->id]['sumber_cmc']);
        $this->assertNull($daftar[$db->id]['paket_acuan']);
        $this->assertSame('tidak_ada', $daftar[$tanpa->id]['sumber_cmc']);

        $this->studio($this->pemilik, 'GET', "/api/studio/kemampuan/{$acuan->id}")
            ->assertOk()->assertJsonPath('data.sumber_cmc', 'acuan');
    }

    public function test_ubah_baris_acuan_tersimpan_dan_memberi_peringatan(): void
    {
        $k = $this->baris('timbangan');

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'ketidakpastian_terbaik' => 0.09, 'alasan' => 'Uji peringatan',
        ])->assertOk()
            ->assertJsonPath('data.ketidakpastian_terbaik', 0.09)
            ->assertJsonPath('data.sumber_cmc', 'acuan')
            ->assertJsonPath('peringatan', fn ($p) => is_string($p) && str_contains($p, 'Data Acuan') && str_contains($p, 'agar berlaku'));

        $this->assertEquals(0.09, $k->fresh()->ketidakpastian_terbaik);
    }

    public function test_ubah_baris_kemampuan_tanpa_peringatan(): void
    {
        $k = $this->baris('hydrometer');

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'ketidakpastian_terbaik' => 0.09, 'alasan' => 'Uji tanpa peringatan',
        ])->assertOk()->assertJsonPath('peringatan', null);
    }

    public function test_tambah_baris_acuan_tersimpan_dan_memberi_peringatan(): void
    {
        $nama = app(CalibrationProfileRegistry::class)->untukKode('micrometer')->namaAlatKemampuan();

        $this->studio($this->pemilik, 'POST', '/api/studio/kemampuan', [
            'kategori_kode' => 'umum', 'nama_alat' => $nama, 'parameter' => 'Panjang',
            'ketidakpastian_terbaik' => 0.002, 'satuan_ketidakpastian' => 'mm', 'alasan' => 'Uji tambah',
        ])->assertCreated()
            ->assertJsonPath('data.sumber_cmc', 'acuan')
            ->assertJsonPath('peringatan', fn ($p) => is_string($p) && str_contains($p, 'Data Acuan'));
    }
}
