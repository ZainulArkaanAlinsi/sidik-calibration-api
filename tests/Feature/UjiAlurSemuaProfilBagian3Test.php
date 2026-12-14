<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UjiAlurSatuProfil;
use Tests\TestCase;

/**
 * Uji alur penuh (lembar kerja sampai PDF sertifikat) untuk bagian 3 dari 3 bahan uji `database/uji-alur/*.json`
 * di lab produksi BARU. Bahan bersama dan alasan pembagian tiga berkas: `Tests\Concerns\UjiAlurSatuProfil`.
 */
class UjiAlurSemuaProfilBagian3Test extends TestCase
{
    use RefreshDatabase;
    use UjiAlurSatuProfil;

    /** @return array<string, array{0: string}> */
    public static function bahanUji(): array
    {
        return self::bahanUjiBagian(2, 3);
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
}
