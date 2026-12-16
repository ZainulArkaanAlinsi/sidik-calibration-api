<?php

namespace Tests\Unit;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\BuktiNilai;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Angka berunit (hanya satuan field yang sama yang dipotong) dan field `pilihan` (cocok persis atau kosong + ragu). */
class BuktiNilaiBerunitTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string|null, 2: float|null}> */
    public static function angka(): array
    {
        return [
            'derajat C dengan spasi' => ['23,5 °C', '°C', 23.5],
            'C tanpa spasi' => ['23,5C', '°C', 23.5],
            'oC' => ['23.5 oC', '°C', 23.5],
            'persen RH untuk %' => ['55 %RH', '%', 55.0],
            'RH untuk %' => ['55 RH', '%', 55.0],
            'gram sama persis' => ['100 g', 'g', 100.0],
            'satuan beda ditolak' => ['100 kg', 'g', null],
            'satuan suhu di field gram ditolak' => ['23,5 °C', 'g', null],
            'tanpa satuan field ditolak' => ['100 g', null, null],
            'dua token ditolak' => ['100 g g', 'g', null],
            'huruf di dalam angka ditolak' => ['1O0 g', 'g', null],
            'angka murni tetap' => ['25,50', 'g', 25.5],
            'spasi di dalam angka ditolak' => ['2 3,5 °C', '°C', null],
        ];
    }

    #[DataProvider('angka')]
    public function test_angka_berunit(string $raw, ?string $satuan, ?float $diharapkan): void
    {
        $b = BuktiNilai::periksa(['raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95], 'angka', false, null, $satuan);

        $this->assertSame($diharapkan, $b['nilai']);
        $this->assertSame($raw, $b['raw_text'], 'teks asli tidak diubah');
        $this->assertSame($diharapkan === null, $b['ragu']);
    }

    public function test_pilihan_cocok_persis_diterima_selain_itu_kosong_dan_ragu(): void
    {
        $opsi = [['nilai' => 'lab', 'label' => 'Inlab'], ['nilai' => 'onsite', 'label' => 'Insitu']];
        $ok = BuktiNilai::periksa(['raw' => 'Insitu', 'st' => 'terbaca', 'cf' => 0.95], 'pilihan', false, $opsi);
        $this->assertSame('onsite', $ok['nilai'], 'label tercetak dipetakan ke kode opsi');
        $this->assertSame('Insitu', $ok['raw_text']);
        $this->assertFalse($ok['ragu']);

        foreach (['insitu', 'Insitu.', 'On site', 'lab '] as $raw) {
            $b = BuktiNilai::periksa(['raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95], 'pilihan', false, $opsi);
            if ($raw === 'lab ') {
                $this->assertSame('lab', $b['nilai'], 'kode opsi persis (setelah trim) diterima');

                continue;
            }
            $this->assertNull($b['nilai'], $raw);
            $this->assertTrue($b['ragu']);
            $this->assertSame(['bukan_opsi'], $b['alasan']);
            $this->assertSame($raw === 'Insitu.' ? 'Insitu.' : $raw, $b['raw_text']);
        }
        $kosong = BuktiNilai::periksa(['raw' => null, 'st' => 'kosong'], 'pilihan', false, $opsi);
        $this->assertNull($kosong['nilai']);
        $this->assertFalse($kosong['ragu']);
    }

    public function test_skema_profil_memuat_teks_panjang_dan_pilihan_beropsi_dan_prompt_menyebut_opsi(): void
    {
        $profil = app(CalibrationProfileRegistry::class)->untukKode('anak_timbangan');
        $this->assertNotNull($profil);
        $skema = app(SkemaLembarPindai::class)->dariProfil($profil);
        $tipe = array_column($skema['field'], 'tipe', 'key');

        $this->assertSame('pilihan', $tipe['lokasi'] ?? null);
        $lokasi = collect($skema['field'])->firstWhere('key', 'lokasi');
        $this->assertSame(['Inlab', 'Insitu'], array_column($lokasi['opsi'], 'label'));
        $this->assertContains('teks_panjang', array_values($tipe));
        $this->assertArrayNotHasKey('equipment_id', $tipe, 'field master (sumber) tetap tidak dibaca dari foto');
        $this->assertStringContainsString('"Inlab" | "Insitu"', PembacaSemantik::instruksiSistem($skema));
    }
}
