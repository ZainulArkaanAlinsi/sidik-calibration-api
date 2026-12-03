<?php

namespace Tests\Feature\Paritas;

use App\Services\Calibration\Profiles\FlowmeterTotalizerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenegakkanParitasFlowmeter;
use Tests\TestCase;

/**
 * PARITAS Flowmeter Ultrasonic Totalizer (`Master Olah Data Flowmeter_Ultrasonic Totalizer (1000-1900L)`, 2 titik):
 * aplikasi lawan workbook lab, tahap demi tahap. Fixture `tests/Fixtures/paritas/flowmeter-totalizer.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-batch9b.py` dari nilai-cache workbook. Semua tes bersama ada di
 * `MenegakkanParitasFlowmeter`; berkas ini hanya menyatakan alatnya dan tes yang khas Totalizer.
 *
 * Nomor selisih (rincian di `docs/paritas-batch9b.md`):
 *  B9B-1 SELISIH: Ut-water menunjuk sel kosong di master (pertanyaan lab Flowmeter bagian 12). Dikunci di trait.
 *  B9B-2 SELISIH: rentang densitas `PERHITUNGAN FC!H64` mencaplok kolom titik 3 (`K59`) di titik 2, jadi rasio
 *        densitas master bukan 1 (selisih 8,78e-6). Aplikasi memakai rasio 1. Dikunci di berkas ini. Butir BARU, belum ada
 *        di `docs/pertanyaan-lab-flowmeter.md`.
 *  B9B-3 SELISIH: lantai CMC (bagian 2). Dikunci di trait; di workbook ini lantai tidak pernah dipakai.
 *  M-kode-metode MENUNGGU: Rev.6 (master) lawan Rev.4 (aplikasi). Dikunci di trait.
 */
#[Group('paritas')]
class ParitasFlowmeterTotalizerTest extends TestCase
{
    use MenegakkanParitas;
    use MenegakkanParitasFlowmeter;
    use RefreshDatabase;

    protected static function namaFixture(): string
    {
        return 'flowmeter-totalizer';
    }

    protected static function kelasProfil(): string
    {
        return FlowmeterTotalizerProfile::class;
    }

    /** Titik 2 (indeks 1): standar dan koreksi tercetak beda dari master karena B9B-2. */
    protected static function cetakSelisih(): array
    {
        return [1 => ['standar', 'koreksi']];
    }

    /**
     * SELISIH B9B-2 (butir baru, usulan masuk `docs/pertanyaan-lab-flowmeter.md`). Di titik yang rentang
     * densitasnya mencaplok sel titik lain (`PERHITUNGAN FC!H64 = AVERAGE(H59:K59)`, sedangkan densitas bersih
     * `H65 = AVERAGE(H59:J59)`), rasio `H65/H64` master bukan 1 dan standar terkoreksi (`H66 = H65/H64*H33 + H35`)
     * ikut bergeser. Aplikasi memakai rasio 1 (`std_terkoreksi` = `std_terkoreksi_simpel`), jadi standar dan koreksi
     * tercetak berbeda (1883,88 lawan 1883,86; koreksi -18,89 lawan -18,91). Dikunci kedua sisinya:
     *  - master direkonstruksi dari sel dasarnya (rasio benar-benar dari rentang yang mencaplok);
     *  - aplikasi = rantai `hitung_ulang` (rasio 1) dan berbeda dari master;
     *  - efeknya merembet ke `ci` suhu_fluida (koefisien memakai standar terkoreksi) dan ke angka simpan.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b9b2_rentang_densitas_mencaplok_kolom_titik_lain(): void
    {
        $titikB9b2 = self::titikDenganB9b2();

        $this->assertNotSame([], $titikB9b2, 'workbook ini punya titik dengan rentang densitas yang mencaplok');
        $this->assertNotContains(0, $titikB9b2, 'titik 1 tidak terdampak');

        $hasil = $this->hitungSesiApp();
        $hitungan = $this->hitungProduksiFlowmeter();

        foreach ($titikB9b2 as $i) {
            $n = 'titik '.($i + 1);
            $t = self::wb()['titik'][$i];
            $h = $t['hulu'];
            $p = $hasil['titik'][$i];
            $acuan = self::wb()['hitung_ulang']['titik'][$i];

            // Sisi master: rumus rho_ref memuat sel tambahan, rho_bersih tidak.
            foreach ($h['rho_tambahan'] as $sel) {
                $alamat = substr($sel['sel'], (int) strpos($sel['sel'], '!') + 1);

                $this->assertStringContainsString($alamat, $h['rumus_rho_ref'], "{$n}: rentang rho_ref memuat {$alamat}");
                $this->assertStringNotContainsString($alamat, $h['rumus_rho_bersih'], "{$n}: rentang rho_bersih tidak memuat {$alamat}");
            }

            $rasio = self::nilai($h['rho_bersih']) / self::nilai($h['rho_ref']);
            $this->assertGreaterThan(1e-6, abs($rasio - 1.0), "{$n}: rasio densitas master bukan 1");
            $this->assertSamaExcel(
                $h['std_terkoreksi'],
                $rasio * self::nilai($h['std_rata']) + self::nilai($h['koreksi']),
                "{$n}: master std_terkoreksi = rasio x std_rata + koreksi",
            );

            // Sisi aplikasi: rasio 1, sama dengan rantai hitung ulang, beda dari master.
            $this->assertSamaExcel($h['std_terkoreksi_simpel'], $p['std_terkoreksi'], "{$n}: aplikasi std_terkoreksi = std_rata + koreksi (rasio 1)");
            $this->assertSamaHitungUlang((float) $acuan['std_terkoreksi'], (float) $p['std_terkoreksi'], "{$n}: std_terkoreksi aplikasi");
            $this->assertSamaHitungUlang((float) $acuan['deviasi'], (float) $p['deviasi'], "{$n}: deviasi aplikasi");
            $this->assertSamaHitungUlang((float) $p['std_terkoreksi'] - (float) $p['uut_rata'], (float) $p['deviasi'], "{$n}: deviasi = standar terkoreksi - UUT");

            $this->assertGreaterThan(1e-3, abs($p['std_terkoreksi'] - self::nilai($h['std_terkoreksi'])), "{$n}: std_terkoreksi aplikasi beda dari master {$h['std_terkoreksi']['sel']}");
            $this->assertGreaterThan(1e-3, abs($p['deviasi'] - self::nilai($h['deviasi'])), "{$n}: deviasi aplikasi beda dari master {$h['deviasi']['sel']}");

            // Merembet ke koefisien sensitivitas suhu_fluida.
            $ciApp = self::perSumber($p['budget'])['suhu_fluida']['ci'];
            $ciMaster = self::nilai(self::perSumber($t['budget'])['suhu_fluida']['I']);
            $this->assertSamaHitungUlang((float) self::perSumber($acuan['budget'])['suhu_fluida']['ci'], (float) $ciApp, "{$n}: ci suhu_fluida aplikasi");
            $this->assertGreaterThan(1e-6, abs($ciApp - $ciMaster) / abs($ciMaster), "{$n}: ci suhu_fluida aplikasi beda dari master");

            // Angka yang disimpan jalur produksi mengikuti aplikasi.
            $this->assertSame($p['std_terkoreksi'], $hitungan[$i]['titik_ukur'], "{$n}: titik_ukur tersimpan");
            $this->assertSame($p['deviasi'], $hitungan[$i]['koreksi'], "{$n}: koreksi tersimpan");
        }
    }
}
