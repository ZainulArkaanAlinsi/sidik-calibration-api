<?php

namespace Tests\Feature\Standar;

use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Services\Standar\PenyediaStandarMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Standar/thermohygro menurut nama tidak boleh menahan lembar kerja (arahan pemilik 11 Des 2026):
 * persis → normalisasi → nilai master → buat otomatis (`perlu_dilengkapi`). Tanpa nilai master → null.
 */
class PenyediaStandarMasterTest extends TestCase
{
    use MasukSebagaiAkunStudio;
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

    private function penyedia(): PenyediaStandarMaster
    {
        return app(PenyediaStandarMaster::class);
    }

    private function bufferMaster(): Standard
    {
        return Standard::factory()->create([
            'organization_id' => $this->master->id,
            'nama' => 'pH Buffer Solution 7',
            'merk' => 'Supelco/Merck',
            'serial_number' => 'HC46341939',
            'no_sertifikat' => 'HC46341939',
            'tertelusur_ke' => 'Merck KGaA',
            'berlaku_sampai' => '2027-12-17',
            'ketidakpastian' => 0.02,
            'satuan_ketidakpastian' => 'pH',
            'faktor_cakupan' => 2,
            'koefisien_suhu' => ['a' => 8e-05, 'b' => -0.0076, 'c' => 7.1182],
        ]);
    }

    public function test_nama_persis_tidak_berubah_dan_tidak_membuat_baris(): void
    {
        $ada = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'pH Buffer Solution 7']);
        $this->bufferMaster();

        $hasil = $this->penyedia()->cari($this->lab->id, 'pH Buffer Solution 7');

        $this->assertSame($ada->id, $hasil->id);
        $this->assertFalse($hasil->perlu_dilengkapi);
        $this->assertSame(1, Standard::query()->where('organization_id', $this->lab->id)->count());
    }

    public function test_normalisasi_huruf_spasi_tanda_baca_dan_serial(): void
    {
        $ada = Standard::factory()->create([
            'organization_id' => $this->lab->id, 'nama' => 'PH  buffer-solution 7', 'serial_number' => 'HC 4634-1939',
        ]);

        $this->assertSame($ada->id, $this->penyedia()->cari($this->lab->id, 'pH Buffer Solution 7')->id);
        $this->assertSame($ada->id, $this->penyedia()->cari($this->lab->id, 'hc46341939')->id);
        $this->assertSame(1, Standard::query()->where('organization_id', $this->lab->id)->count());
    }

    public function test_dibuat_dari_master_dengan_nilai_sama_dan_ditandai(): void
    {
        $m = $this->bufferMaster();

        $hasil = $this->penyedia()->cari($this->lab->id, 'ph buffer solution 7');

        $this->assertNotSame($m->id, $hasil->id);
        $this->assertSame($this->lab->id, $hasil->organization_id);
        $this->assertTrue($hasil->perlu_dilengkapi);
        $this->assertSame('master', $hasil->sumber);

        foreach (['nama', 'merk', 'serial_number', 'no_sertifikat', 'tertelusur_ke', 'ketidakpastian', 'satuan_ketidakpastian', 'faktor_cakupan', 'koefisien_suhu'] as $k) {
            $this->assertEquals($m->{$k}, $hasil->{$k}, $k);
        }
        $this->assertSame('2027-12-17', $hasil->berlaku_sampai->toDateString());
        // Baris master sendiri tidak disentuh.
        $this->assertFalse($m->fresh()->perlu_dilengkapi);
    }

    public function test_thermohygro_dari_berkas_master_bila_organisasi_master_kosong(): void
    {
        $hasil = $this->penyedia()->cari($this->lab->id, 'TH-3');

        $this->assertNotNull($hasil);
        $this->assertTrue($hasil->perlu_dilengkapi);
        $this->assertSame('TH-3', $hasil->serial_number);
        $this->assertNotEmpty($hasil->parameter_kondisi['suhu']['titik'] ?? null);
        $this->assertNotNull($hasil->parameter_kondisi['kelembaban']['u95'] ?? null);
    }

    public function test_idempoten_satu_baris_per_nama_dan_organisasi(): void
    {
        $this->bufferMaster();

        $a = $this->penyedia()->cari($this->lab->id, 'pH Buffer Solution 7');
        $b = $this->penyedia()->cari($this->lab->id, 'pH Buffer Solution 7');
        $c = $this->penyedia()->cari($this->lab->id, 'ph-buffer solution7');

        $this->assertSame($a->id, $b->id);
        $this->assertSame($a->id, $c->id);
        $this->assertSame(1, Standard::query()->where('organization_id', $this->lab->id)->count());
    }

    public function test_tanpa_nilai_master_hasilnya_null_dan_tidak_ada_baris(): void
    {
        $this->assertNull($this->penyedia()->cari($this->lab->id, 'Standar Tidak Dikenal XYZ'));
        $this->assertSame(0, Standard::query()->where('organization_id', $this->lab->id)->count());
    }

    public function test_daftar_menampilkan_tanda_dan_suntingan_membersihkannya(): void
    {
        $this->bufferMaster();
        $baris = $this->penyedia()->cari($this->lab->id, 'pH Buffer Solution 7');
        $sa = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa-std@lab.test');

        $daftar = $this->studio($sa, 'GET', '/api/studio/standards')->assertOk();
        $item = collect($daftar->json('data'))->firstWhere('id', $baris->id);
        $this->assertTrue($item['perlu_dilengkapi']);
        $this->assertSame('master', $item['sumber']);

        $this->studio($sa, 'PUT', "/api/studio/standards/{$baris->id}", ['no_sertifikat' => 'LK-999-IDN'])->assertOk()
            ->assertJsonPath('data.perlu_dilengkapi', false);

        $this->assertFalse($baris->fresh()->perlu_dilengkapi);
        $this->assertSame('LK-999-IDN', $baris->fresh()->no_sertifikat);
    }
}
