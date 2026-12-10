<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\PicnometerProfile;
use App\Services\Calibration\Profiles\VolumetricGlasswareProfile;
use App\Services\Calibration\TabelStandarVolumetric;
use App\Services\Calibration\VolumetricGlasswareCalculator as V;
use App\Services\PenahananProfil;
use App\Support\TataLetakSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Picnometer (TM-7): profil TURUNAN tanpa workbook atau sampel sendiri. Satu-satunya master yang memuatnya
 * adalah `(NEW) Master Olah Data_Fixed Volumetric Glassware_2026.xlsm`, pilihan jenis `INPUT DATA!E6` = 4 (tabel
 * `Type_Alat`, `Index_picno`, `CMC_picno`); sampelnya Pipet Volume 1 mL. Fixture `tests/Fixtures/paritas/
 * batch11-picnometer.json` (`docs/skrip/gen-fixture-paritas-batch11.py`), pola batch 10:
 *
 *  1. rantai Fixed 2026 sampel (massa, suhu, densitas, V20, delapan komponen, uc, veff, k, U) dari nilai-cache
 *     yang direkonstruksi;
 *  2. tutupan ketergantungan `E6`/`E15`: ganti jenis hanya menyentuh label, `B49`, `J49`, `J50`, `Q22` (dibuktikan
 *     graf preseden; V20, budget, uc, U tidak ada di tutupan);
 *  3. skenario jenis Picnometer: EMULASI rumus `B49`/`J49`/`J50` atas nilai-cache, bukan hitung ulang Excel.
 *
 * Titik panggil: `PicnometerProfile::hitungPerGrup()` (registry, CMC dari `calibration_capabilities` seeder produksi)
 * dan `VolumetricGlasswareCalculator::hitungSesi('fixed', ..., parameterBawaan)` untuk tahap antara.
 *
 * Default berbasis bukti (keputusan pemilik 3 Des: TM tidak ditunggu): Picnometer = keluarga Fixed, template 2026
 * (`parameterBawaan`: suhu terukur, 7,95, γ B 15e-6, keterulangan di budget), U95 termometer `H13` = 0,72. Ini
 * perilaku kode sekarang; empat pertanyaan PK-3 tetap MENUNGGU dan nilainya bisa diubah lewat Studio.
 *
 * SAMA: rantai V20 (nilai dan teks `N21`, `S21`), delapan komponen, uc, U; CMC skenario 25/50/100 mL = lampiran.
 * SELISIH: B11-PC1 = K4 veff (master `I45^4/K43` baris terakhir, aplikasi jumlah); k bergeser, teks `k` tetap `2`.
 * SAMA (diperbaiki): B11-PC2 kapasitas 1 dan 10 mL (di bawah `Index_picno`): master `#N/A`, aplikasi menahan (B10-2).
 * MENUNGGU: PK-3 (angka mati 25,5 °C, U95 termometer 0,058 atau 0,72, Rev.7 atau 2026, Fixed atau Graduated).
 */
#[Group('paritas')]
class ParitasPicnometerTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanAnalitik([], thermohygro: true);
    }

    /** @return array<string, mixed> */
    private static function wb(): array
    {
        return self::fixtureParitas('batch11-picnometer')['workbook'];
    }

    private function alat(): Equipment
    {
        $kategori = EquipmentCategory::where('organization_id', 1)->where('kode', 'volume')->firstOrFail();

        return Equipment::factory()->create([
            'organization_id' => 1, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Picnometer',
            'nama_alat_kemampuan' => 'Picnometer', 'satuan' => 'mL',
        ]);
    }

    /** @return array<string, mixed> */
    private static function blok(float $kapasitas): array
    {
        $a = self::wb()['alat'];
        $m = self::wb()['masukan'];

        return [
            'kelas' => $a['kelas_I16']['nilai'], 'toleransi_ml' => self::nilai($a['toleransi_I17']), 'resolusi_ml' => null,
            'kapasitas_ml' => $kapasitas, 'neraca' => $a['neraca_Y19']['nilai'],
            'suhu_awal' => $m['suhu_ruang']['nilai'][0], 'suhu_akhir' => $m['suhu_ruang']['nilai'][1],
            'kelembaban_awal' => $m['kelembaban']['nilai'][0], 'kelembaban_akhir' => $m['kelembaban']['nilai'][1],
            'tekanan_awal' => $m['tekanan']['nilai'][0], 'tekanan_akhir' => $m['tekanan']['nilai'][1],
        ];
    }

    /** @return array<string, mixed> titik `hitungSesi` parameter bawaan (template 2026) */
    private static function tahap(): array
    {
        $m = self::wb()['masukan'];
        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => (new V)->hitungSesi('fixed', [[
            'titik_ke' => 1, 'nominal' => self::nilai(self::wb()['alat']['kapasitas_E15']),
            'kosong' => $m['kosong_g']['nilai'], 'isi' => $m['isi_g']['nilai'], 'suhu' => $m['suhu_air_c']['nilai'],
        ]], self::blok(self::nilai(self::wb()['alat']['kapasitas_E15'])), null, V::parameterBawaan()));

        return $hasil['titik'][0];
    }

    /** @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array<string, mixed>>} */
    private function produksi(float $kapasitas): array
    {
        $alat = $this->alat();
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);
        $this->assertInstanceOf(PicnometerProfile::class, $profil);
        $m = self::wb()['masukan'];
        $b = self::blok($kapasitas);

        return app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): ?array => $profil->hitungPerGrup([[
            'titik_ke' => 1, 'titik_ukur' => self::nilai(self::wb()['alat']['kapasitas_E15']), 'pembacaan' => [], 'standard' => null,
            'konteks' => [
                'spesifikasi_alat' => ['volumetric' => [
                    'kelas' => $b['kelas'], 'toleransi_ml' => $b['toleransi_ml'], 'kapasitas_ml' => $kapasitas, 'neraca' => $b['neraca'],
                ]],
                'suhu_awal' => $b['suhu_awal'], 'suhu_akhir' => $b['suhu_akhir'],
                'kelembaban_awal' => $b['kelembaban_awal'], 'kelembaban_akhir' => $b['kelembaban_akhir'],
                'tekanan_awal' => $b['tekanan_awal'], 'tekanan_akhir' => $b['tekanan_akhir'],
                'vol_kosong' => $m['kosong_g']['nilai'], 'vol_isi' => $m['isi_g']['nilai'], 'vol_suhu' => $m['suhu_air_c']['nilai'],
            ],
        ]], $alat));
    }

    public function test_tutupan_jenis_hanya_label_dan_cmc(): void
    {
        $g = self::wb()['graf'];
        $jenis = array_column($g['tutupan']['jenis'], 'sel');

        $this->assertEqualsCanonicalizing(
            ['INPUT DATA!Y15', 'PERHITUNGAN U95%!B49', 'PERHITUNGAN U95%!F33', 'PERHITUNGAN U95%!J49', 'PERHITUNGAN U95%!J50', 'SERTIFIKAT!Q22'],
            $jenis,
        );
        $this->assertSame(4, collect(self::wb()['type_alat'])->firstWhere('nama', 'Picnometer')['no']);
    }

    public function test_konstanta_template_2026_sama(): void
    {
        $b = self::wb()['budget'];
        $tabel = new TabelStandarVolumetric;
        $neraca = $tabel->neraca('fixed', self::wb()['alat']['neraca_Y19']['nilai']);

        $this->assertSamaExcel($b['resolusi_neraca_C13'], (float) $neraca['resolusi_g'], 'C13');
        $this->assertSamaExcel($b['stdev_neraca_C17'], (float) $neraca['stdev_g'], 'C17');
        $this->assertSamaExcel($b['u95_termometer_H13'], (float) $tabel->u95Suhu()['termometer_c'], 'H13 U95 termometer (PK-3: 0,72 dipakai)');
        $this->assertSamaExcel($b['u95_sensor_H17'], (float) $tabel->u95Suhu()['sensor_c'], 'H17');
        $this->assertSamaExcel($b['diameter_B29'], (float) $tabel->diameterMaksimum(self::nilai(self::wb()['alat']['toleransi_I17'])), 'B29');
        $this->assertSamaExcel(self::wb()['hitung']['rho_at_H58'], V::DENSITAS_ANAK_TIMBANGAN, 'H58');
        $this->assertSame('=H39', self::wb()['hitung']['rumus_H40'], 'densitas air dari suhu terukur (template 2026)');
    }

    public function test_rantai_v20_dan_delapan_komponen_sama(): void
    {
        $h = self::wb()['hitung'];
        $b = self::wb()['budget'];
        $t = self::tahap();

        $this->assertSamaExcel($h['massa_rata_N29'], $t['massa_rata_rata'], 'N29');
        $this->assertSamaExcel($h['suhu_rata_N35'], $t['suhu_rata_rata'], 'N35');
        $this->assertSamaExcel($h['rho_air_N45'], $t['rho_air_rata_rata'], 'N45');
        $this->assertSamaExcel($h['v20_H60'], $t['v20'], 'V20 H60');
        $this->assertSamaExcel($h['deviasi_H61'], $t['deviasi'], 'deviasi H61');
        $this->assertSamaExcel($b['u_massa_C20'], $t['masukan_budget']['u_massa'], 'C20');
        $this->assertSamaExcel($b['u_suhu_H25'], $t['masukan_budget']['u_suhu'], 'H25');
        $this->assertSamaExcel($b['u_meniskus_B32'], $t['masukan_budget']['u_meniskus'], 'B32');

        $this->assertCount(8, $t['komponen_budget']);
        foreach ($b['baris'] as $i => $baris) {
            $k = $t['komponen_budget'][$i];
            $this->assertSamaExcel($baris['I_uici'], $k['u'] * $k['ci'], "{$baris['nama']} ui*ci");
            $this->assertSamaExcel($baris['F_vi'], (float) $k['vi'], "{$baris['nama']} vi");
        }
        $this->assertSamaExcel($b['uc_I45'], $t['agregat']['ketidakpastian_gabungan'], 'uc I45');
    }

    /** B11-PC1 = K4: veff master dibagi baris terakhir (K43); aplikasi jumlah (K44). */
    #[Group('menunggu-keputusan-tm')]
    public function test_b11_pc1_veff_k4_selisih_teks_k_tetap(): void
    {
        $b = self::wb()['budget'];
        $t = self::tahap();
        $uc = (float) $t['agregat']['ketidakpastian_gabungan'];

        $this->assertSame('=(I45^4)/K43', $b['rumus_I46']);
        $this->assertSamaHitungUlang($uc ** 4 / self::nilai($b['K44_jumlah']), (float) $t['agregat']['derajat_kebebasan_efektif'], 'aplikasi veff = uc^4 / K44', rel: 1e-9);
        $this->assertGreaterThan(1.0, abs(self::nilai($b['veff_I46']) - (float) $t['agregat']['derajat_kebebasan_efektif']));
        $this->assertSame(self::wb()['sertifikat']['k_V23']['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $t['agregat']['faktor_cakupan_k'], '0')));
    }

    /**
     * Saklar `volumetrik.veff_penyebut` (B11-PC1/K4, sapu 8 Des 2026): `baris_akhir_master` = Excel `I46`
     * (`I45^4/K43`): veff, k (`I47`), dan U (`I48`) sama dengan sel master; bawaan `jumlah` tetap beda (tes di atas).
     */
    public function test_saklar_veff_baris_akhir_master_sama_dengan_i46_i47_i48(): void
    {
        $b = self::wb()['budget'];
        $this->pakaiPenetapan(V::PARAMETER_VEFF_PENYEBUT, 'baris_akhir_master', '2000-01-01');
        $t = self::tahap();

        $this->assertSamaExcel($b['uc_I45'], $t['agregat']['ketidakpastian_gabungan'], 'uc I45');
        $this->assertSamaHitungUlang(self::nilai($b['veff_I46']), (float) $t['agregat']['derajat_kebebasan_efektif'], 'veff I46', rel: 1e-9);
        $this->assertSamaHitungUlang(self::nilai($b['k_I47']), (float) $t['agregat']['faktor_cakupan_k'], 'k I47', rel: 1e-9);
        $this->assertSamaHitungUlang(self::nilai($b['U_I48']), (float) $t['agregat']['ketidakpastian_diperluas'], 'U I48', rel: 1e-9);
    }

    /** Skenario kapasitas di dalam pita (25/37,5/50/75/100/150 mL): CMC aplikasi = emulasi `J49`. */
    public function test_cmc_skenario_picnometer_sama_dengan_emulasi_master(): void
    {
        $diadu = [];
        foreach (self::wb()['skenario'] as $sk) {
            if ($sk['j49']['nilai'] === null) {
                continue;
            }
            $diadu[] = (float) $sk['kapasitas_ml'];

            $hasil = $this->produksi((float) $sk['kapasitas_ml']);
            $this->assertSame([], $hasil['belum_dihitung'], "kapasitas {$sk['kapasitas_ml']}");
            $h = $hasil['hitungan'][0];
            $cmc = collect($h['type_b_components'])->firstWhere('sumber', 'perbandingan_cmc');

            $this->assertNotNull($cmc);
            $this->assertSamaHitungUlang((float) $sk['j49']['nilai'], (float) $cmc['nilai'], "CMC kapasitas {$sk['kapasitas_ml']}");
            $this->assertSamaHitungUlang((float) $sk['j50']['nilai'], (float) $h['ketidakpastian_diperluas'], "U95 kapasitas {$sk['kapasitas_ml']}");
            $this->assertSame($sk['q22']['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['ketidakpastian_diperluas'], '0.0000')));
        }

        $this->assertSame([25.0, 37.5, 50.0, 75.0, 100.0, 150.0], $diadu);
    }

    /** Teks cetak V20 (`N21`) dan koreksi (`S21`) sampel = aplikasi, format Fixed. */
    public function test_teks_v20_dan_koreksi_sama(): void
    {
        $h = $this->produksi(25.0)['hitungan'][0];
        $f = (new PicnometerProfile)->formatKolomSertifikat(new CalibrationSession, 1.0);
        $s = self::wb()['sertifikat'];

        $this->assertSamaExcel($s['v20_N21'], (float) $h['rata_rata'], 'N21 V20');
        $this->assertSame($s['v20_N21']['format'], $f['uut']);
        $this->assertSame($s['v20_N21']['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['rata_rata'], $f['uut'])));
        $this->assertSamaExcel($s['koreksi_S21'], (float) $h['error'], 'S21 = V20 - nominal');
        $this->assertSame($s['koreksi_S21']['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['error'], $f['koreksi'])));
    }

    /**
     * B11-PC2 (diperbaiki putaran tinjauan PR #328, pola B10-2 #326): kapasitas 1 dan 10 mL di bawah `Index_picno`
     * (25 / 2 = 12,5 mL). Master `#N/A` (B49 memilih sel kosong `AB8`, dikonfirmasi hitung ulang Excel 16); aplikasi
     * tidak melahirkan baris hitungan: semua titik `belum_dihitung` dengan rujukan `J49` #N/A. Tepat 12,5 mL (seri,
     * MATCH memilih 25) tetap dihitung.
     */
    public function test_b11_pc2_kapasitas_di_bawah_index_master_na_aplikasi_menahan(): void
    {
        foreach ([1.0, 10.0] as $kapasitas) {
            $sk = collect(self::wb()['skenario'])->firstWhere('kapasitas_ml', $kapasitas);

            $this->assertTrue($sk['b49']['kosong'], "{$kapasitas} mL: B49 memilih sel kosong");
            $this->assertSame('#N/A', $sk['q22']['teks']);

            $hasil = $this->produksi($kapasitas);
            $this->assertSame([], $hasil['hitungan'], "{$kapasitas} mL: tidak ada baris hitungan");
            $this->assertSame([1], array_column($hasil['belum_dihitung'], 'titik_ke'));
            $this->assertStringContainsString('PERHITUNGAN U95%!J49', $hasil['belum_dihitung'][0]['alasan']);
            $this->assertStringContainsString('#N/A', $hasil['belum_dihitung'][0]['alasan']);
        }

        $seri = $this->produksi(12.5);
        $this->assertSame([], $seri['belum_dihitung'], '12,5 mL (seri) tetap pita 25');
        $this->assertSamaHitungUlang(0.018, (float) $seri['hitungan'][0]['ketidakpastian_diperluas'], '12,5 mL CMC 0,018');
    }

    /**
     * Penahanan keras B10-2 tidak bergantung pada TM-7: entri `picnometer` dicabut dari `profil_ditahan`, sesi lama
     * 1 dan 10 mL tetap ditahan `PenahananProfil` (approve API, panel, job); 12,5 dan 25 mL lolos.
     */
    public function test_b11_pc2_tetap_ditahan_tanpa_entri_tm7(): void
    {
        $daftar = config('sertifikat.profil_ditahan');
        unset($daftar['picnometer']);
        config(['sertifikat.profil_ditahan' => $daftar]);
        $alat = $this->alat();

        foreach ([[1.0, true], [10.0, true], [12.5, false], [25.0, false]] as [$kapasitas, $ditahan]) {
            $sesi = new CalibrationSession(['spesifikasi_alat' => ['volumetric' => self::blok($kapasitas)]]);
            $sesi->setRelation('equipment', $alat);
            $sesi->setRelation('uncertaintyCalculations', collect());

            $vonis = app(PenahananProfil::class)->periksa($sesi);

            if (! $ditahan) {
                $this->assertNull($vonis, "{$kapasitas} mL");

                continue;
            }

            $this->assertNotNull($vonis, "{$kapasitas} mL");
            $this->assertSame([VolumetricGlasswareProfile::KODE_LUAR_JANGKAUAN], array_column($vonis['penahan'], 'penyimpangan'));
            $this->assertStringContainsString('#N/A', $vonis['penahan'][0]['pesan']);
        }
    }
}
