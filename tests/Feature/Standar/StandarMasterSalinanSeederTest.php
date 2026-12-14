<?php

namespace Tests\Feature\Standar;

use App\Models\Organization;
use App\Models\Standard;
use App\Services\Standar\PenyediaStandarMaster;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `database/data/standar-master.json`: sumber nilai master terakhir `PenyediaStandarMaster` saat lab pemanggil
 * ADALAH organisasi master dan baris standar seeder tidak tertanam di sana (produksi, 14 Des 2026: Uji alur
 * hanya lulus untuk alat yang standarnya sudah diketik lab). Berkasnya dibuat `docs/skrip/gen-standar-master.php`
 * dari seeder; tes kedua mengunci supaya tidak basi diam-diam.
 */
class StandarMasterSalinanSeederTest extends TestCase
{
    use RefreshDatabase;

    private const KOLOM = [
        'nama', 'merk', 'model', 'serial_number', 'no_sertifikat', 'tertelusur_ke', 'berlaku_sampai',
        'ketidakpastian', 'satuan_ketidakpastian', 'faktor_cakupan', 'drift', 'koefisien_suhu', 'parameter_kondisi',
    ];

    /** @return list<array<string, mixed>> */
    private function salinan(): array
    {
        $isi = json_decode((string) file_get_contents(database_path('data/standar-master.json')), true, flags: JSON_THROW_ON_ERROR);

        return $isi['standards'];
    }

    public function test_lab_yang_adalah_organisasi_master_dibuatkan_standar_dari_salinan_seeder(): void
    {
        $lab = Organization::factory()->create();
        config(['kalibrasi.organisasi_master_id' => $lab->id]);
        $this->assertSame(0, Standard::query()->where('organization_id', $lab->id)->count());

        $baris = app(PenyediaStandarMaster::class)->cari($lab->id, 'turbidity standard 1 ntu');

        $this->assertNotNull($baris, 'standar seeder harus bisa dibuat walau lab = organisasi master');
        $this->assertSame($lab->id, $baris->organization_id);
        $this->assertTrue($baris->perlu_dilengkapi);
        $this->assertSame('master', $baris->sumber);
        $this->assertSame('Turbidity Standard 1 NTU', $baris->nama);
        $this->assertSame('LRAD7304', $baris->serial_number);
        $this->assertEquals(0.04, $baris->ketidakpastian);
        $this->assertSame('2025-12-04', $baris->berlaku_sampai->toDateString());
        $this->assertSame(1, Standard::query()->where('organization_id', $lab->id)->count());
    }

    public function test_nama_yang_tidak_ada_di_salinan_tetap_null(): void
    {
        $lab = Organization::factory()->create();
        config(['kalibrasi.organisasi_master_id' => $lab->id]);

        $this->assertNull(app(PenyediaStandarMaster::class)->cari($lab->id, 'Standar Tidak Dikenal XYZ'));
        $this->assertSame(0, Standard::query()->where('organization_id', $lab->id)->count());
    }

    public function test_salinan_sama_dengan_baris_standar_seeder(): void
    {
        // Jam beku seperti generatornya: tanggal sertifikat asli tertahan, perpanjangan demo seeder
        // (`MemanjangkanMasaBerlaku`) jatuh ke 2025-01-01 dan di salinan dikosongkan.
        Carbon::setTestNow(Carbon::parse('2024-01-01'));

        try {
            $this->seed(DatabaseSeeder::class);
        } finally {
            Carbon::setTestNow();
        }

        $seeder = [];

        foreach (Standard::query()->where('organization_id', 1)->orderBy('id')->get() as $s) {
            $seeder[$s->nama] = $s->only(self::KOLOM);
        }

        $salinan = [];

        foreach ($this->salinan() as $s) {
            $salinan[$s['nama']] = $s;
        }

        $this->assertSame([], array_values(array_diff(array_keys($seeder), array_keys($salinan))), 'standar seeder belum ada di salinan: jalankan php docs/skrip/gen-standar-master.php');
        $this->assertSame([], array_values(array_diff(array_keys($salinan), array_keys($seeder))), 'salinan memuat standar yang sudah tidak ada di seeder: jalankan php docs/skrip/gen-standar-master.php');

        foreach ($seeder as $nama => $baris) {
            $tanggal = $baris['berlaku_sampai']?->toDateString();
            $baris['berlaku_sampai'] = $tanggal === '2025-01-01' ? null : $tanggal;

            foreach (self::KOLOM as $k) {
                $this->assertEquals($baris[$k], $salinan[$nama][$k] ?? null, "{$nama}: kolom {$k} basi, jalankan php docs/skrip/gen-standar-master.php");
            }
        }
    }
}
