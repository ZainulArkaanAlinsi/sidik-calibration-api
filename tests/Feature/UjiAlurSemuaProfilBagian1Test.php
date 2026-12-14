<?php

namespace Tests\Feature;

use App\Services\Calibration\CalibrationProfileRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UjiAlurSatuProfil;
use Tests\TestCase;

/**
 * Uji alur penuh (lembar kerja sampai PDF sertifikat) untuk bagian 1 dari 3 bahan uji `database/uji-alur/*.json`
 * di lab produksi BARU. Bahan bersama dan alasan pembagian tiga berkas: `Tests\Concerns\UjiAlurSatuProfil`.
 */
class UjiAlurSemuaProfilBagian1Test extends TestCase
{
    use RefreshDatabase;
    use UjiAlurSatuProfil;

    /** @return array<string, array{0: string}> */
    public static function bahanUji(): array
    {
        return self::bahanUjiBagian(0, 3);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanLabProduksiBaru();
    }

    #[DataProvider('bahanUji')]
    public function test_profil_terbit_sampai_pdf(string $kode): void
    {
        $this->ujiAlurSatuProfil($kode);
    }

    public function test_setiap_profil_terdaftar_punya_bahan_uji_dan_sebaliknya(): void
    {
        $terdaftar = array_map(fn ($p) => $p->kode(), app(CalibrationProfileRegistry::class)->semua());
        $bahan = array_merge(...array_map(fn (int $i) => array_keys(self::bahanUjiBagian($i, 3)), [0, 1, 2]));

        sort($terdaftar);
        sort($bahan);

        $this->assertSame([], array_values(array_diff($terdaftar, $bahan)), 'profil terdaftar tanpa bahan uji');
        $this->assertSame([], array_values(array_diff($bahan, $terdaftar)), 'bahan uji tanpa profil terdaftar');
    }
}
