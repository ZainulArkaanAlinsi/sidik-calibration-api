<?php

namespace Tests\Feature\Standar;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Services\Calibration\CalibrationProfileRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CMC yang belum ada di lab disalin dari organisasi master (profil suhu/spektro) dan ditandai `master`
 * supaya tidak menahan `hitung` (arahan pemilik 11 Des 2026).
 */
class PenyediaKemampuanMasterTest extends TestCase
{
    use RefreshDatabase;

    private Organization $master;

    private Organization $lab;

    protected function setUp(): void
    {
        parent::setUp();

        $this->master = Organization::factory()->create();
        $this->lab = Organization::factory()->create();
        config(['kalibrasi.organisasi_master_id' => $this->master->id]);
    }

    private function kategori(Organization $org): EquipmentCategory
    {
        return EquipmentCategory::query()->firstOrCreate(['organization_id' => $org->id, 'kode' => 'suhu-uji'], ['nama' => 'Suhu uji']);
    }

    /** @return array<int, CalibrationCapability> */
    private function barisMaster(string $nama, array $parameter): array
    {
        $kat = $this->kategori($this->master);
        $hasil = [];

        foreach ($parameter as $i => $p) {
            $hasil[] = CalibrationCapability::factory()->create([
                'organization_id' => $this->master->id, 'equipment_category_id' => $kat->id, 'nama_alat' => $nama,
                'parameter' => $p, 'range_min' => 10 * $i, 'range_max' => 10 * $i + 50, 'ketidakpastian_terbaik' => 0.3 + $i,
            ]);
        }

        return $hasil;
    }

    private function alat(string $nama): Equipment
    {
        $kat = $this->kategori($this->lab);

        return Equipment::factory()->create([
            'organization_id' => $this->lab->id, 'equipment_category_id' => $kat->id, 'nama_alat' => $nama, 'nama_alat_kemampuan' => $nama,
        ]);
    }

    private function jumlahLab(string $nama): int
    {
        return CalibrationCapability::query()->milikOrganisasi($this->lab->id)->where('nama_alat', $nama)->count();
    }

    public function test_disalin_dari_master_dengan_nilai_sama_ditandai_dan_idempoten(): void
    {
        $master = $this->barisMaster('Thermohygrometer', ['Suhu', 'Kelembaban']);
        $alat = $this->alat('Thermohygrometer');
        $registry = app(CalibrationProfileRegistry::class);

        $registry->untukAlat($alat);
        $registry->untukAlat($alat);
        app()->forgetScopedInstances();
        $registry->untukAlat($alat);

        $this->assertSame(2, $this->jumlahLab('Thermohygrometer'));
        $salinan = CalibrationCapability::query()->milikOrganisasi($this->lab->id)->where('parameter', 'Kelembaban')->firstOrFail();
        $this->assertSame('master', $salinan->sumber);
        $this->assertSame($alat->equipment_category_id, $salinan->equipment_category_id);
        $this->assertEquals($master[1]->ketidakpastian_terbaik, $salinan->ketidakpastian_terbaik);
        $this->assertEquals($master[1]->range_max, $salinan->range_max);
        $this->assertSame('akreditasi', $master[1]->fresh()->sumber);
    }

    public function test_baris_milik_lab_sendiri_tidak_ditimpa(): void
    {
        $this->barisMaster('Thermohygrometer', ['Suhu']);
        $alat = $this->alat('Thermohygrometer');
        $punya = CalibrationCapability::factory()->create([
            'organization_id' => $this->lab->id, 'equipment_category_id' => $alat->equipment_category_id, 'nama_alat' => 'Thermohygrometer',
            'parameter' => 'Suhu', 'range_min' => 0, 'range_max' => 50, 'ketidakpastian_terbaik' => 9.9,
        ]);

        app(CalibrationProfileRegistry::class)->untukAlat($alat);

        $this->assertSame(1, $this->jumlahLab('Thermohygrometer'));
        $this->assertEquals(9.9, $punya->fresh()->ketidakpastian_terbaik);
        $this->assertSame('akreditasi', $punya->fresh()->sumber);
    }

    public function test_lab_yang_sebagian_terisi_tidak_ditambal(): void
    {
        $this->barisMaster('Thermohygrometer', ['Suhu', 'Kelembaban']);
        $alat = $this->alat('Thermohygrometer');
        CalibrationCapability::factory()->create([
            'organization_id' => $this->lab->id, 'equipment_category_id' => $alat->equipment_category_id, 'nama_alat' => 'Thermohygrometer',
            'parameter' => 'Suhu', 'range_min' => 0, 'range_max' => 50,
        ]);

        app(CalibrationProfileRegistry::class)->untukAlat($alat);

        $this->assertSame(1, $this->jumlahLab('Thermohygrometer'));
    }

    public function test_profil_di_luar_daftar_dan_master_kosong_tidak_menulis_apa_pun(): void
    {
        $this->barisMaster('pH Meter', [null]);
        $this->barisMaster('Thermohygrometer', ['Suhu']);
        $registry = app(CalibrationProfileRegistry::class);

        $registry->untukAlat($this->alat('pH Meter'));
        $this->assertSame(0, $this->jumlahLab('pH Meter'));

        CalibrationCapability::query()->where('nama_alat', 'Thermohygrometer')->forceDelete();
        $registry->untukAlat($this->alat('Thermohygrometer'));
        $this->assertSame(0, $this->jumlahLab('Thermohygrometer'));
    }

    public function test_suntingan_membersihkan_tanda_master(): void
    {
        $this->barisMaster('Thermohygrometer', ['Suhu']);
        app(CalibrationProfileRegistry::class)->untukAlat($this->alat('Thermohygrometer'));

        $baris = CalibrationCapability::query()->milikOrganisasi($this->lab->id)->firstOrFail();
        $baris->update(['ketidakpastian_terbaik' => 0.9]);

        $this->assertSame('admin', $baris->fresh()->sumber);
    }
}
