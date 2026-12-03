<?php

namespace Tests\Feature\Paritas;

use App\Services\Calibration\Profiles\FlowmeterFlowrateProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenegakkanParitasFlowmeter;
use Tests\TestCase;

/**
 * PARITAS Flowmeter Ultrasonic Flowrate (`Master olda Ultrasonic Flowrate (100-300 lpm)`, 2 titik): aplikasi lawan
 * workbook lab, tahap demi tahap. Fixture `tests/Fixtures/paritas/flowmeter-flowrate.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-batch9b.py` dari nilai-cache workbook. Semua tes bersama ada di
 * `MenegakkanParitasFlowmeter`; berkas ini hanya menyatakan alatnya dan tes yang khas Flowrate.
 *
 * Nomor selisih (rincian di `docs/paritas-batch9b.md`):
 *  B9B-1 SELISIH: Ut-water menunjuk sel kosong di master (pertanyaan lab Flowmeter bagian 12). Dikunci di trait.
 *  B9B-3 SELISIH: lantai CMC (bagian 2). Titik 2 (UUT sekitar 310,6 Lpm): U 3,25 di bawah lantai 1,2% x UUT = 3,73,
 *        jadi U95 aplikasi = lantai dan U95 relatif tercetak 1,2 (master 1,0). Dikunci di trait.
 *  M-kode-metode MENUNGGU: Rev.6 (master) lawan Rev.4 (aplikasi). Dikunci di trait.
 *  M-pembagi MENUNGGU: pembagi `cross_sectional_area` 1,73 di master ini, 2 di master Totalizer. Dikunci di sini.
 *  B9B-2 tidak berlaku: rentang densitas master Flowrate tidak mencaplok sel titik lain.
 */
#[Group('paritas')]
class ParitasFlowmeterFlowrateTest extends TestCase
{
    use MenegakkanParitas;
    use MenegakkanParitasFlowmeter;
    use RefreshDatabase;

    protected static function namaFixture(): string
    {
        return 'flowmeter-flowrate';
    }

    protected static function kelasProfil(): string
    {
        return FlowmeterFlowrateProfile::class;
    }

    /** Titik 2 (indeks 1): U95 relatif tercetak beda dari master karena lantai CMC (B9B-3). */
    protected static function cetakSelisih(): array
    {
        return [1 => ['u95_relatif']];
    }

    /** Flowrate tidak punya titik dengan rentang densitas yang mencaplok: B9B-2 hanya Totalizer. */
    public function test_tidak_ada_selisih_b9b2_di_flowrate(): void
    {
        $this->assertSame([], self::titikDenganB9b2(), 'tidak ada titik dengan rentang densitas yang mencaplok');
    }

    /**
     * MENUNGGU TM (pertanyaan lab Flowmeter, divergensi antar-master). Pembagi `cross_sectional_area` di master
     * Flowrate 1,73 (`PERHITUNGAN U95%!F52`), di master Totalizer 2 (`F52`). Tiap profil SAMA dengan masternya
     * sendiri (tes budget di trait: pembagi F dibanding komponen aplikasi), tetapi dua master yang memakai metode
     * yang sama tidak sepakat. Mana yang benar menunggu keputusan manajer teknis; tes mengunci sisi master
     * keduanya dan sisi aplikasi Flowrate, supaya tidak ada yang menyeragamkan diam-diam.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_menunggu_pembagi_cross_sectional_flowrate_lawan_totalizer(): void
    {
        $totalizer = self::fixtureParitas('flowmeter-totalizer')['workbook'];
        $hasilFlowrate = $this->hitungSesiApp();

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $flowrate = self::perSumber($t['budget'])['cross_sectional_area'];
            $app = self::perSumber($hasilFlowrate['titik'][$i]['budget'])['cross_sectional_area'];

            $this->assertSame(1.73, self::nilai($flowrate['F']), "{$n}: master Flowrate {$flowrate['F']['sel']}");
            $this->assertSame(1.73, (float) $app['pembagi'], "{$n}: aplikasi Flowrate mengikuti master Flowrate");
        }

        foreach ($totalizer['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $master = self::perSumber($t['budget'])['cross_sectional_area'];

            $this->assertSame(2.0, self::nilai($master['F']), "{$n}: master Totalizer {$master['F']['sel']}");
        }
    }
}
