<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\VolumetricGlasswareProfile;
use App\Services\PenahananProfil;
use App\Support\SiapHitungSesi;
use App\Support\VolumetricGlasswareMentah as M;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Picnometer sesudah lepas tahan TM-7 (keputusan pemilik 4 Des 2026). B11-PC2: `Index_picno` master Fixed
 * Volumetric 2026 (`DATABASE!AB5:AB16`) hanya berisi 25, 50, 100; sel kosong dibaca 0. Hitung ulang Excel 16
 * (sidik-dokumentasi/2026-12-04/olah-data/PARITAS-PR328.md §1): 1 dan 10 mL `#N/A` (`J49`/`J50`/`SERTIFIKAT!Q22`),
 * 25/37,5 mL = 0,018; 50/75 mL = 0,019; 100/150 mL = 0,022.
 *
 * Kapasitas `#N/A` = `belum_dihitung` per titik dan sesi lama ditahan B10-2 (bukan pita 25 mL diam-diam); kapasitas
 * lain memakai pita yang sama dengan master. Sesi contoh Picnometer seeder, kapasitas diganti di memori, lewat
 * `SiapHitungSesi` + `hitungPerGrup()` (jalur `kalibrasi:hitung-ulang`).
 */
class PicnometerLuarJangkauanTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{float, ?float}> kapasitas, CMC master (null = #N/A) */
    public static function kapasitas(): array
    {
        return [
            '1 mL (#N/A)' => [1.0, null],
            '10 mL (#N/A)' => [10.0, null],
            '12,49 mL (#N/A)' => [12.49, null],
            '12,5 mL (seri, pita 25)' => [12.5, 0.018],
            '25 mL' => [25.0, 0.018],
            '37,5 mL (seri, pita 25)' => [37.5, 0.018],
            '50 mL' => [50.0, 0.019],
            '75 mL (seri, pita 50)' => [75.0, 0.019],
            '100 mL' => [100.0, 0.022],
            '150 mL' => [150.0, 0.022],
        ];
    }

    #[DataProvider('kapasitas')]
    public function test_kapasitas_na_master_belum_dihitung_lainnya_pita_master(float $kapasitas, ?float $cmc): void
    {
        $this->seed(DatabaseSeeder::class);
        $registry = app(CalibrationProfileRegistry::class);
        $profil = $registry->untukKode('picnometer');

        $sesi = CalibrationSession::query()->with(['equipment', 'rawMeasurements.standard', 'uncertaintyCalculations'])
            ->whereHas('equipment', fn ($q) => $q->where('nama_alat_kemampuan', $profil->namaAlatKemampuan()))
            ->firstOrFail();
        $spek = $sesi->spesifikasi_alat;
        $spek[M::KUNCI_SESI]['kapasitas_ml'] = $kapasitas;
        $sesi->spesifikasi_alat = $spek;

        $hasil = $profil->hitungPerGrup(SiapHitungSesi::dari($sesi), $sesi->equipment);
        $this->assertNotNull($hasil);

        if ($cmc === null) {
            $this->assertSame([], $hasil['hitungan'], "{$kapasitas} mL: tidak ada baris hitungan");
            $this->assertNotSame([], $hasil['belum_dihitung']);
            foreach ($hasil['belum_dihitung'] as $b) {
                $this->assertStringContainsString('#N/A', $b['alasan']);
                $this->assertStringContainsString('SERTIFIKAT!Q22', $b['alasan']);
            }

            $vonis = app(PenahananProfil::class)->periksa($sesi);
            $this->assertNotNull($vonis, 'sesi lama dengan kapasitas #N/A ditahan B10-2');
            $this->assertSame([VolumetricGlasswareProfile::KODE_LUAR_JANGKAUAN], array_column($vonis['penahan'], 'penyimpangan'));

            return;
        }

        $this->assertSame([], $hasil['belum_dihitung'], "{$kapasitas} mL: dihitung");
        $this->assertNotSame([], $hasil['hitungan']);
        foreach ($hasil['hitungan'] as $h) {
            $baris = collect($h['type_b_components'])->firstWhere('sumber', 'perbandingan_cmc');
            $this->assertSame($cmc, (float) $baris['nilai'], "{$kapasitas} mL: pita CMC = master");
            $this->assertGreaterThanOrEqual($cmc, (float) $h['ketidakpastian_diperluas']);
        }

        $this->assertNull(app(PenahananProfil::class)->periksa($sesi), 'Picnometer tidak lagi ditahan (TM-7 dilepas)');
    }
}
