<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\Profiles\ViscometerProfile;
use App\Services\GumCalculator;
use App\Support\Angka;
use Database\Seeders\ViscometerCapabilitySeeder;
use Database\Seeders\ViscometerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Viscometer: aplikasi lawan `5. Viscometer ... terbaru .xlsm` (tiga titik berpembacaan: 100,
 * 1000, 3000 cP; dua blok tanpa pembacaan: 60000 dan 100000 cP), tahap demi tahap. Fixture
 * `tests/Fixtures/paritas/viscometer.json`, dibangun `docs/skrip/gen-fixture-paritas-viscometer.py`
 * dari nilai-cache workbook (rantai direkonstruksi dari sel dasar, selisih relatif <= 7e-16).
 *
 * Titik panggil terkecil tanpa HTTP: `GumCalculator::hitungTitik()` (jalur preview, simpan, dan hitung
 * ulang). Konstanta aplikasi dibaca dari SEEDER produksi (`ViscometerCapabilitySeeder`, `ViscometerSeeder`).
 *
 * Selisih yang dikunci di sini (nomor di `docs/paritas-viscometer.md`):
 *  V-1 resolusi blok 1000 cP: master membaca `INPUT DATA!E16` = 1, aplikasi 0,1 (resolusi alat);
 *  V-2 kolom ketidakpastian larutan 100 cP: master terbaru 0,13 %, aplikasi 0,17 %;
 *  V-3 faktor cakupan blok 3000 cP: master pendekatan t (1,9724), aplikasi dan sertifikat k = 2;
 *  V-4 nilai acuan 3000 cP: sel `T33`/`T34` master DIKETIK (3437/1398), tabel larutan di aplikasi 3987/1613;
 *  V-5 titik 3000 cP tanpa spindle/RPM: tanpa MPE di kedua sisi, tanpa CMC, tanpa vonis di aplikasi;
 *  V-6 blok tanpa pembacaan: master `ci` suhu = 0 (rujukan `AE28`/`AE47` kosong), aplikasi (UTemp/400) x nominal;
 *  V-7 kondisi lingkungan: titik koreksi thermohygro, master = Standard Indication terdekat ke pembacaan AKHIR,
 *      aplikasi = Instrument Indication terdekat ke RATA-RATA.
 */
#[Group('paritas')]
class ParitasViscometerTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const STANDAR = [
        '100 cP' => 'Viscosity Standard Solution 100 cP',
        '1000 cP' => 'Viscosity Standard Solution 1000 cP',
        '3000 cP' => 'Viscosity Standard Solution 3000 cP',
        '60000 cP' => 'Viscosity Standard Solution 60000 cP',
        '100000 cP' => 'Viscosity Standard Solution 100000 cP',
    ];

    private const PARAMETER_CMC = [
        '100 cP' => 'viskositas (cP)-Std 100 cP',
        '1000 cP' => 'viskositas (cP)-Std 1000 cP',
        '60000 cP' => 'viskositas (cP)-Std 60000 cP',
        '100000 cP' => 'viskositas (cP)-Std 100000 cP (di luar lingkup KAN)',
    ];

    private const KOMPONEN = ['ketidakpastian_standar', 'resolusi_alat', 'ketidakpastian_temperature', 'pengulangan_pembacaan'];

    /**
     * Batas simpan uc dan U di skenario selisih V-1..V-3, khusus Viscometer.
     *
     * MySQL membulatkan `u_temperature` (decimal(20,8)) 0,36124783736 menjadi 0,36124784: relatif δ = 7,3e-9;
     * SQLite menyimpan float penuh. `TOL_SIMPAN_UC` milik trait (1e-10) dihitung untuk alat yang komponen
     * suhunya hanya 4e-5..3e-4 dari jumlah kuadrat. Di sini 0,022 (3000 cP) sampai 0,059 (100 cP),
     * dan uici sebanding dengan UTemperature kuadrat (ui dan ci keduanya sebanding):
     * pergeseran uc = 2 x bagian x δ <= 2 x 0,059 x 7,3e-9 = 8,6e-10. Batas 3e-9 = 3,5x. U = 2 x uc, sama.
     */
    private const TOL_SIMPAN_UC_VISCOMETER = 3e-9;

    /**
     * Batas simpan v_eff, sumber sama dengan [TOL_SIMPAN_UC_VISCOMETER]. v_eff = uc^4 / Σ(uici^4 / vi), dan
     * komponen suhu (vi = 50) berbobot 0,002..0,014 di penyebut: pergeseran = 8 x δ x (bagian - bobot)
     * <= 8 x 7,3e-9 x 0,059 = 3,4e-9. Batas 1e-8 = 2,9x.
     */
    private const TOL_SIMPAN_VEFF_VISCOMETER = 1e-8;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanAnalitik([ViscometerCapabilitySeeder::class, ViscometerSeeder::class], thermohygro: true);
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function w(): array
    {
        return self::fixtureParitas('viscometer')['workbook'];
    }

    private function alat(): Equipment
    {
        // Resolusi alat = `PERHITUNGAN U95%!K5` (blok 100 cP, 60000 cP, 100000 cP; blok 1000 cP: lihat V-1).
        $alat = $this->alatAnalitik('Viscometer', 'cP', self::nilai(self::w()['konstanta']['resolusi_baca_blok_100']));

        // Viscometer tidak punya kolom toleransi alat: batasnya MPE per titik (`toleransiDariKolomAlat()` false).
        // Pabrik alat mengisi 1,0 agar alat lain tidak berhenti; di sini dikosongkan seperti alat sungguhan,
        // supaya titik tanpa spindle/RPM tidak jatuh ke angka karangan.
        $alat->forceFill(['toleransi' => null])->save();

        return $alat;
    }

    /**
     * Konteks MPE per titik, dibentuk dari isian master: TK dari kode model badan (`INPUT DATA!AA57`),
     * spindle = kode layar (`AA58`) + nomor spindle (`H42`/`J42`/`L42`), RPM (`G43`/`I43`/`K43`).
     *
     * @return array<string, mixed>
     */
    private function konteks(int $indeks): array
    {
        $masukan = self::w()['masukan'];
        $titik = self::w()['titik'][$indeks]['masukan'];

        if ($titik['spindle_entri']['nilai'] === null || $titik['rpm']['nilai'] === null) {
            return [];
        }

        return [
            'tk' => $masukan['model_kode_badan']['nilai'],
            'spindle' => $masukan['model_kode_layar']['nilai'].(int) $titik['spindle_entri']['nilai'],
            'rpm' => (float) $titik['rpm']['nilai'],
        ];
    }

    /** @return array<string, mixed> */
    private function hitung(int $indeks): array
    {
        $t = self::w()['titik'][$indeks];

        return $this->hitungTitikAnalitik($indeks + 1, $t, $this->alat(), $this->standarSeeder(self::STANDAR[$t['nama']]), null, $this->konteks($indeks));
    }

    /** @return Collection<string, array<string, mixed>> */
    private function komponen(array $hasil)
    {
        return collect($hasil['type_b_components'])->keyBy('sumber');
    }

    private function kemampuan(string $nama): CalibrationCapability
    {
        return CalibrationCapability::where('equipment_category_id', $this->kategoriAnalitik->id)
            ->where('nama_alat', 'Viscometer')
            ->where('parameter', self::PARAMETER_CMC[$nama])
            ->firstOrFail();
    }

    // ------------------------------------------------------------------ konstanta

    /**
     * Konstanta aplikasi (seeder produksi) = sel workbook: CMC (`DATABASE!S5:S7`), UTemperature
     * (`PERHITUNGAN U95%!AE9` dari `DATABASE!V18/V19`), U95 larutan 1000/3000/60000/100000 cP
     * (`PERHITUNGAN U95%!N35/N54/N73/N92`), resolusi blok 100 cP (`K5`) dan k larutan (`Q35` dst. = 2).
     * U95 larutan 100 cP berbeda (V-2) dan dikunci di tes tersendiri.
     */
    public function test_konstanta_aplikasi_sama_dengan_workbook(): void
    {
        $w = self::w();

        foreach (['100 cP' => 0, '1000 cP' => 1] as $nama => $i) {
            $this->assertSamaExcel($w['titik'][$i]['cmc_database'], (float) $this->kemampuan($nama)->ketidakpastian_terbaik, "{$nama}: CMC");
        }

        $this->assertSamaExcel($w['konstanta']['cmc']['60000'], (float) $this->kemampuan('60000 cP')->ketidakpastian_terbaik, '60000 cP: CMC');

        foreach (['100 cP', '1000 cP', '60000 cP', '100000 cP'] as $nama) {
            $this->assertSamaExcel($w['konstanta']['u_temperature'], (float) $this->kemampuan($nama)->u_temperature, "{$nama}: UTemperature", rel: 1e-7);
        }

        $this->assertSamaExcel($w['konstanta']['u_temperature'], sqrt((self::nilai($w['konstanta']['u95_termometer_c']) / self::nilai($w['konstanta']['pembagi_termometer_sensor'])) ** 2 + (self::nilai($w['konstanta']['u95_sensor_c']) / self::nilai($w['konstanta']['pembagi_termometer_sensor'])) ** 2), 'AE9 = sqrt((V18/2)^2 + (V19/2)^2)');
        $this->assertSamaExcel($w['konstanta']['resolusi_baca_blok_100'], (float) $this->alat()->resolusi, 'resolusi alat (K5)');

        // U95 larutan (kolom ketidakpastian absolut, cP) dan k larutan = 2.
        foreach ([1 => '1000 cP', 2 => '3000 cP'] as $i => $nama) {
            $std = $this->standarSeeder(self::STANDAR[$nama]);
            $this->assertSamaExcel($w['titik'][$i]['komponen']['ketidakpastian_standar']['u_mentah'], (float) $std->ketidakpastian, "{$nama}: U95 larutan");
            $this->assertSame(2.0, (float) $std->faktor_cakupan, "{$nama}: k larutan = 2 (pembagi Q35/Q54)");
        }

        foreach (['60000 cP' => 0, '100000 cP' => 1] as $nama => $i) {
            $std = $this->standarSeeder(self::STANDAR[$nama]);
            $this->assertSamaExcel($w['titik_tanpa_pembacaan'][$i]['komponen']['ketidakpastian_standar']['u_mentah'], (float) $std->ketidakpastian, "{$nama}: U95 larutan");
        }

        $this->assertSame(2.0, (new ViscometerProfile)->faktorCakupanTetap(), 'k tetap profil = 2 (sel k blok 100 dan 1000 cP diketik 2)');
    }

    // ------------------------------------------------------------------ tahap titik

    /**
     * Nilai standar (interpolasi tabel larutan pada suhu larutan), rata-rata UUT, STDEV sampel dan
     * koreksi (cetak: Std - UUT = `SERTIFIKAT!O23:O24`; lembar: UUT - Std = `PERHITUNGAN!G43/I43`)
     * untuk titik 100 dan 1000 cP. Titik 3000 cP: V-4.
     */
    public function test_nilai_standar_rata_rata_stdev_dan_koreksi_cocok_excel_untuk_100_dan_1000_cp(): void
    {
        foreach ([0, 1] as $i) {
            $t = self::w()['titik'][$i];
            $h = $this->hitung($i);
            $s = $t['standar'];
            $ke = $t['nama'];

            $this->assertSamaExcel($s['nilai_standar'], $h['titik_ukur'], "{$ke}: nilai standar pada suhu larutan");
            $this->assertSamaExcel($s['rata_rata_uut'], $h['rata_rata'], "{$ke}: rata-rata UUT");
            $this->assertSamaExcel($s['stdev_sampel'], $h['standar_deviasi'], "{$ke}: STDEV sampel");
            $this->assertSamaExcel($s['koreksi_cetak_standar_minus_uut'], $h['koreksi'], "{$ke}: koreksi cetak (Std - UUT)");
            $this->assertSamaExcel($s['koreksi_lembar_uut_minus_standar'], -$h['koreksi'], "{$ke}: koreksi lembar (UUT - Std) = -koreksi aplikasi");
        }
    }

    /** Rata-rata UUT dan STDEV titik 3000 cP SAMA; nilai standar dan koreksinya V-4. */
    public function test_rata_rata_dan_stdev_titik_3000_cp_cocok_excel(): void
    {
        $t = self::w()['titik'][2];
        $h = $this->hitung(2);

        $this->assertSamaExcel($t['standar']['rata_rata_uut'], $h['rata_rata'], '3000 cP: rata-rata UUT');
        $this->assertSamaExcel($t['standar']['stdev_sampel'], $h['standar_deviasi'], '3000 cP: STDEV sampel');
    }

    // ------------------------------------------------------------------ tahap budget

    /**
     * Komponen budget sel demi sel (vi, ui, ci, ui*ci) pada yang SAMA: titik 100 cP (tanpa
     * ketidakpastian larutan: V-2), 1000 cP (tanpa resolusi: V-1), 3000 cP (keempatnya: ketidakpastian
     * larutan dan suhu memakai nominal 25 degC sel `K34` = tabel resmi 3987, sama dengan seeder).
     */
    public function test_komponen_budget_yang_sama_cocok_excel(): void
    {
        $dikecualikan = [0 => ['ketidakpastian_standar'], 1 => ['resolusi_alat'], 2 => []];

        foreach (self::w()['titik'] as $i => $t) {
            $komp = $this->komponen($this->hitung($i));

            foreach (self::KOMPONEN as $nama) {
                if (in_array($nama, $dikecualikan[$i], true)) {
                    continue;
                }

                $x = $t['komponen'][$nama];
                $b = $komp[$nama];
                $ke = "{$t['nama']} {$nama}";
                $rel = $nama === 'ketidakpastian_temperature' ? self::TOL_SIMPAN_KOMPONEN : self::TOL_REL;

                $this->assertSamaExcel($x['vi'], (float) $b['vi'], "{$ke}: vi");
                $this->assertSamaExcel($x['ui'], (float) $b['u_baku'], "{$ke}: ui", rel: $rel);
                $this->assertSamaExcel($x['ci'], (float) $b['ci'], "{$ke}: ci", rel: $rel);
                $this->assertSamaExcel($x['uici'], (float) $b['nilai'], "{$ke}: ui*ci", rel: $rel);
            }
        }
    }

    /**
     * Agregator aplikasi (`GumCalculator::agregasiBudget`, dipakai `hitungTitik` lewat `hitungDariBudget`)
     * diberi ui, ci, vi MASTER persis: uc, v_eff dan U = 2 x uc SAMA dengan sel master di titik 100 dan
     * 1000 cP (k master = 2 diketik). Titik 3000 cP: uc dan v_eff SAMA, k V-3.
     */
    public function test_agregator_aplikasi_dengan_ui_master_sama_dengan_uc_veff_dan_u(): void
    {
        foreach (self::w()['titik'] as $i => $t) {
            $komponen = [];

            foreach (self::KOMPONEN as $nama) {
                $x = $t['komponen'][$nama];
                $komponen[] = ['u' => self::nilai($x['ui']), 'ci' => self::nilai($x['ci']), 'vi' => self::nilai($x['vi'])];
            }

            $agg = (new GumCalculator)->agregasiBudget($komponen, (new ViscometerProfile)->faktorCakupanTetap());
            $a = $t['agregat'];

            $this->assertSamaExcel($a['jumlah_uici_kuadrat'], $agg['ketidakpastian_gabungan'] ** 2, "{$t['nama']}: jumlah (ui*ci)^2");
            $this->assertSamaExcel($a['uc'], $agg['ketidakpastian_gabungan'], "{$t['nama']}: uc");
            $this->assertSamaExcel($a['veff'], (float) $agg['derajat_kebebasan_efektif'], "{$t['nama']}: v_eff");

            if ($a['mode_k'] === 'tetap_2') {
                $this->assertSamaExcel($a['k'], $agg['faktor_cakupan_k'], "{$t['nama']}: k diketik 2");
                $this->assertUSamaExcel($a['u_hitung'], $agg['ketidakpastian_diperluas'], "{$t['nama']}: U = k*uc");
            }
        }
    }

    /**
     * Rantai penuh lewat `hitungTitik` (jalur simpan): uc/v_eff/k/U cetak titik 100 cP dan 1000 cP lewat
     * lantai CMC. Titik 100 cP: uc berbeda (V-2) tetapi U cetak SAMA karena lantai CMC 0,2 menang di
     * kedua sisi. Titik 1000 cP: U hitung berbeda (V-1) dan U cetak berbeda (di atas CMC 2,1), jadi
     * hanya lantai 100 cP yang dibandingkan di sini.
     */
    public function test_u_cetak_100_cp_sama_karena_lantai_cmc_menang(): void
    {
        $t = self::w()['titik'][0];
        $h = $this->hitung(0);

        $this->assertSamaExcel($t['agregat']['cmc'], (float) $h['ketidakpastian_diperluas'], '100 cP: U sesudah lantai CMC (AC25)');
        $this->assertSamaExcel($t['agregat']['u_cetak'], (float) $h['ketidakpastian_diperluas'], '100 cP: U cetak (AC26)');
        $this->assertLessThan($t['agregat']['cmc']['nilai'], (float) $h['ketidakpastian_gabungan'] * $h['faktor_cakupan_k'], '100 cP: U hitung aplikasi di bawah CMC (lantai menang)');
        $this->assertLessThan($t['agregat']['cmc']['nilai'], self::nilai($t['agregat']['u_hitung']), '100 cP: U hitung master di bawah CMC (lantai menang)');
    }

    // ------------------------------------------------------------------ MPE

    /**
     * MPE = 1 % x Fullscale + 1 % x |UUT| (`SERTIFIKAT!AD21`, `AD38`); Fullscale = TK x SMC x 10000 / RPM
     * (`AD20`, `AD27`) dengan TK kode model `AC18`/`AC25` dan SMC spindle `AC19`/`AC26`. Titik 100 dan
     * 1000 cP. Titik 3000 cP tanpa spindle/RPM: V-5.
     */
    public function test_tk_smc_fullscale_dan_mpe_cocok_excel(): void
    {
        $profil = new ViscometerProfile;

        foreach ([0, 1] as $i) {
            $t = self::w()['titik'][$i];
            $k = $this->konteks($i);
            $ke = $t['nama'];

            $this->assertSamaExcel($t['mpe']['tk'], $profil->tkModel($k['tk']), "{$ke}: TK model");
            $this->assertSamaExcel($t['mpe']['smc'], $profil->smcSpindle($k['spindle']), "{$ke}: SMC spindle");
            $this->assertSamaExcel($t['mpe']['fullscale'], $profil->fullscale($k['tk'], $k['spindle'], $k['rpm']), "{$ke}: Fullscale");

            $h = $this->hitung($i);
            $this->assertSamaExcel($t['mpe']['mpe'], (float) $h['toleransi'], "{$ke}: MPE (batas keberterimaan)");
        }
    }

    // ------------------------------------------------------------------ angka cetak

    /**
     * Angka CETAK per titik, teks sama persis dengan `SERTIFIKAT!C23:R25` lewat pemformat produksi
     * `Angka`; desimal per baris = `ViscometerProfile::desimalSertifikatTitik()` (2/1/0) = format sel
     * Excel. Standar dicetak penuh (`nolBelakangStandarDibuang()` false: `79.90`, bukan `79.9`).
     * Kolom U95 titik 3000 cP: ketidakpastian cetak SAMA walau uc berbeda (V-3 mengubah k, 10 = 9,9 lawan
     * 10,1 membulat ke 10).
     */
    public function test_angka_cetak_sama_dengan_sertifikat_excel(): void
    {
        $profil = new ViscometerProfile;

        foreach (self::w()['titik'] as $i => $t) {
            $h = $this->hitung($i);
            $c = $t['cetak'];
            $ke = $t['nama'];
            $desimal = $profil->desimalSertifikatTitik($t['masukan']['titik_ukur']['nilai']);

            foreach (['standar', 'uut', 'koreksi', 'u95'] as $kolom) {
                $formatMaster = $c[$kolom]['format'];
                $desimalMaster = str_contains($formatMaster, '.') ? strlen(substr(strrchr($formatMaster, '.'), 1)) : 0;
                $this->assertSame($desimalMaster, $desimal, "{$ke}: desimal profil = format sel {$c[$kolom]['sel']} ({$formatMaster})");
            }

            $this->assertFalse($profil->nolBelakangStandarDibuang(), 'standar dicetak penuh (format tetap Excel)');
            $this->assertSame($c['uut']['teks'], self::keTitik(Angka::hasil($h['rata_rata'], $desimal)), "{$ke}: UUT vs {$c['uut']['sel']}");
            $this->assertSame($c['u95']['teks'], self::keTitik(Angka::hasil($h['ketidakpastian_diperluas'], $desimal)), "{$ke}: U95 vs {$c['u95']['sel']}");

            if ($i < 2) {
                $this->assertSame($c['standar']['teks'], self::keTitik(Angka::hasil($h['titik_ukur'], $desimal)), "{$ke}: Standard Value vs {$c['standar']['sel']}");
                $this->assertSame($c['koreksi']['teks'], self::keTitik(Angka::hasil($h['koreksi'], $desimal, tandaNol: $profil->tandaNolDicetak())), "{$ke}: Correction vs {$c['koreksi']['sel']}");
            }
        }
    }

    // ------------------------------------------------------------------ kondisi lingkungan

    /**
     * Blok KONDISI LINGKUNGAN (`PERHITUNGAN!G14:Q15`, thermohygro TH-3, suhu ruang 25,2 / 25,3 dan RH
     * 57 / 58): bagian yang SAMA, yaitu rata-rata, delta, U95 thermohygro, dan U95 sertifikat. Pemilihan titik
     * tabel (indexed value, koreksi, nilai tercetak) berbeda dan dikunci di `test_selisih_v7_*`. Catatan:
     * U95 thermohygro sama karena setiap titik TH-3 yang terpilih di kedua sisi bernilai U95 yang sama
     * (suhu 1,7 semua titik; RH 4,8), bukan karena pemilihan titiknya sama.
     */
    public function test_kondisi_lingkungan_th3_rata_rata_delta_dan_u95_sama(): void
    {
        $k = self::w()['kondisi_lingkungan'];
        $this->assertSame('TH-3', $k['th']['nilai']);

        foreach (['suhu', 'kelembaban'] as $parameter) {
            $x = $k[$parameter];
            $app = $this->kondisiLingkungan($k['th']['nilai'], $parameter, self::nilai($x['masukan_diketik']['awal']), self::nilai($x['masukan_diketik']['akhir']));

            $this->assertSamaExcel($x['average'], $app['average'], "{$parameter}: rata-rata");
            $this->assertSamaExcel($x['delta'], $app['delta'], "{$parameter}: delta");
            $this->assertSamaExcel($x['u95_std_th'], $app['u95_std_th'], "{$parameter}: U95 thermohygro");
            $this->assertSamaExcel($x['u95_sertifikat'], $app['u95_sertifikat'], "{$parameter}: U95 sertifikat");
        }
    }

    /**
     * V-7 saklar `viscometer.titik_koreksi_thermohygro` (kelas b): bawaan tak berubah (dikunci
     * `test_selisih_v7_*`); pilihan `master` = Excel `PERHITUNGAN!H14/H15`: titik, koreksi, nilai tercetak.
     */
    public function test_saklar_v7_pilihan_master_sama_dengan_excel(): void
    {
        $k = self::w()['kondisi_lingkungan'];
        $this->pakaiPenetapan('viscometer.titik_koreksi_thermohygro', 'master', '2000-01-01');

        foreach (['suhu', 'kelembaban'] as $parameter) {
            $x = $k[$parameter];
            $app = $this->kondisiLingkunganAlat('Viscometer', $k['th']['nilai'], $parameter, self::nilai($x['masukan_diketik']['awal']), self::nilai($x['masukan_diketik']['akhir']));

            $this->assertSamaExcel($x['indexed_value'], $app['indexed_value'], "{$parameter}: titik terpilih");
            $this->assertSamaExcel($x['koreksi'], $app['correction'], "{$parameter}: koreksi");
            $this->assertSamaExcel($x['nilai_cetak'], $app['nilai_terkoreksi'], "{$parameter}: nilai tercetak");
            $this->assertSamaExcel($x['u95_sertifikat'], $app['u95_sertifikat'], "{$parameter}: U95 sertifikat tidak berubah");
        }
    }

    /**
     * V-1 saklar `viscometer.resolusi_blok_1000` (kelas b): bawaan tak berubah (dikunci `test_selisih_v1_*`);
     * pilihan `diketik_1` = Excel `N36 = E16/2`: ui resolusi, uc, v_eff dan U blok 1000 cP = sel master.
     */
    public function test_saklar_v1_pilihan_diketik_sama_dengan_excel(): void
    {
        $t = self::w()['titik'][1];
        $this->pakaiPenetapan('viscometer.resolusi_blok_1000', 'diketik_1', '2026-12-01');
        $lingkup = fn (callable $f): mixed => app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-10', $f);

        $h = $lingkup(fn (): array => $this->hitung(1));

        $this->assertSamaExcel($t['komponen']['resolusi_alat']['ui'], (float) $this->komponen($h)['resolusi_alat']['u_baku'], 'ui resolusi = U36', rel: self::TOL_REL);
        $this->assertSamaExcel($t['agregat']['uc'], $h['ketidakpastian_gabungan'], 'uc = AC40', rel: self::TOL_SIMPAN_UC_VISCOMETER);
        $this->assertSamaExcel($t['agregat']['veff'], (float) $h['derajat_kebebasan_efektif'], 'v_eff', rel: self::TOL_SIMPAN_VEFF_VISCOMETER);
        $this->assertUSamaExcel($t['agregat']['u_hitung'], $h['ketidakpastian_diperluas'], 'U blok 1000 cP');
    }

    /**
     * V-6 saklar `viscometer.ci_suhu_blok_tinggi` (kelas b): bawaan tak berubah (dikunci `test_selisih_v6_*`);
     * pilihan `nol_master` = Excel `X75`/`X94`: ci suhu 0.
     */
    public function test_saklar_v6_pilihan_nol_master_sama_dengan_excel(): void
    {
        $profil = new ViscometerProfile;
        $this->pakaiPenetapan('viscometer.ci_suhu_blok_tinggi', 'nol_master', '2026-12-01');
        $lingkup = fn (callable $f): mixed => app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-10', $f);

        foreach (['60000 cP' => 0, '100000 cP' => 1] as $nama => $i) {
            $t = self::w()['titik_tanpa_pembacaan'][$i];
            $std = $this->standarSeeder(self::STANDAR[$nama]);
            $hitung = fn (): array => collect($profil->komponenBudget($this->kemampuan($nama), $this->alat(), $std, self::nilai($t['nominal']), 0.0, 5))->keyBy('sumber')->all();

            $this->assertGreaterThan(10.0, (float) app(ParameterKeputusanMetode::class)->untukTanggal('2026-11-30', $hitung)['ketidakpastian_temperature']['ci'], "{$nama}: bawaan ci suhu nominal");
            $this->assertSamaExcel($t['komponen']['ketidakpastian_temperature']['ci'], (float) $lingkup($hitung)['ketidakpastian_temperature']['ci'], "{$nama}: pilihan master ci suhu = {$t['rumus_ci_suhu']['sel']}");
        }
    }

    // ------------------------------------------------------------------ selisih (menunggu keputusan TM)

    /**
     * SELISIH V-1 — resolusi blok 1000 cP. Master: `PERHITUNGAN U95%!N36 = INPUT DATA!E16` = 1 (diketik)
     * hanya di blok ini; empat blok lain memakai `K5` = 0,1. Aplikasi memakai resolusi alat 0,1 di semua
     * titik. Akibatnya ui resolusi master 0,2887 lawan aplikasi 0,0289 dan uc 1,2209 lawan 1,1867;
     * U cetak 2,4 sama (2,4418 lawan 2,3733 membulat ke 2,4). Bukti penyebab: skenario fixture
     * (master dihitung ulang dengan resolusi 0,1) = aplikasi.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_v1_resolusi_blok_1000_cp_master_1_aplikasi_0_1(): void
    {
        $t = self::w()['titik'][1];
        $h = $this->hitung(1);
        $res = $this->komponen($h)['resolusi_alat'];
        $sk = $t['dengan_resolusi_aplikasi'];

        $this->assertSamaExcel(self::w()['masukan']['resolusi_diketik_blok_1000'], 1.0, 'INPUT DATA!E16 diketik 1');
        $this->assertSamaExcel($t['komponen']['resolusi_alat']['u_mentah'], 0.5, 'N36 = E16/2 = 0,5');
        $this->assertSamaExcel($t['komponen']['resolusi_alat']['ui'], 0.5 / sqrt(3), 'U36 master = 0,2887');
        $this->assertSamaHitungUlang(0.1 / 2 / sqrt(3), (float) $res['u_baku'], 'aplikasi: ui resolusi = 0,1/2/akar 3');
        $this->assertGreaterThan(5.0, self::nilai($t['komponen']['resolusi_alat']['ui']) / (float) $res['u_baku'], 'ui resolusi master 10x aplikasi (SELISIH V-1)');

        $this->assertNotEqualsWithDelta(self::nilai($t['agregat']['uc']), $h['ketidakpastian_gabungan'], 1e-3, 'uc aplikasi berbeda dari AC40 (SELISIH V-1)');
        $this->assertSamaHitungUlang($sk['uc'], $h['ketidakpastian_gabungan'], 'skenario: uc master dengan resolusi 0,1 = aplikasi', rel: self::TOL_SIMPAN_UC_VISCOMETER);
        $this->assertSamaHitungUlang($sk['veff'], (float) $h['derajat_kebebasan_efektif'], 'skenario: v_eff', rel: self::TOL_SIMPAN_VEFF_VISCOMETER);
        $this->assertSamaHitungUlang($sk['u_cetak'], $h['ketidakpastian_diperluas'], 'skenario: U hitung = aplikasi', rel: self::TOL_SIMPAN_UC_VISCOMETER);

        $profil = new ViscometerProfile;
        $d = $profil->desimalSertifikatTitik($t['masukan']['titik_ukur']['nilai']);
        $this->assertSame($t['cetak']['u95']['teks'], self::keTitik(Angka::hasil($h['ketidakpastian_diperluas'], $d)), 'angka cetak U95 tetap sama dengan master (2.4)');
    }

    /**
     * SELISIH V-2 — kolom ketidakpastian larutan 100 cP. Master terbaru: `N16 = VLOOKUP(...,3,0)% x B14`
     * = 0,13 % x 99,65 = 0,129545 cP; seeder aplikasi 0,17 % = 0,169405 cP (master lama CSV; alasan di
     * `ViscometerSeeder` dan `docs/pertanyaan-lab-viscometer.md` butir 10). uc 0,0773 lawan 0,0947. U
     * cetak 0,20 sama karena lantai CMC 0,2 menang di kedua sisi.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_v2_ketidakpastian_larutan_100_cp_master_0_13_persen_aplikasi_0_17_persen(): void
    {
        $t = self::w()['titik'][0];
        $h = $this->hitung(0);
        $std = $this->standarSeeder(self::STANDAR['100 cP']);
        $sk = $t['dengan_u_persen_aplikasi'];

        $this->assertSamaExcel($t['komponen']['ketidakpastian_standar']['u_mentah'], 0.0013 * 99.65, 'N16 master = 0,13 % x 99,65');
        $this->assertSamaHitungUlang(0.0017 * 99.65, (float) $std->ketidakpastian, 'seeder aplikasi = 0,17 % x 99,65');
        $this->assertNotEqualsWithDelta(self::nilai($t['komponen']['ketidakpastian_standar']['u_mentah']), (float) $std->ketidakpastian, 1e-2, 'U95 larutan 100 cP berbeda (SELISIH V-2)');

        $this->assertNotEqualsWithDelta(self::nilai($t['agregat']['uc']), $h['ketidakpastian_gabungan'], 1e-3, 'uc aplikasi berbeda dari AC21 (SELISIH V-2)');
        $this->assertSamaHitungUlang($sk['uc'], $h['ketidakpastian_gabungan'], 'skenario: uc master dengan 0,17 % = aplikasi', rel: self::TOL_SIMPAN_UC_VISCOMETER);
        $this->assertSamaHitungUlang($sk['veff'], (float) $h['derajat_kebebasan_efektif'], 'skenario: v_eff', rel: self::TOL_SIMPAN_VEFF_VISCOMETER);
        $this->assertSamaExcel($t['agregat']['u_cetak'], $h['ketidakpastian_diperluas'], 'U cetak sama: lantai CMC 0,2 menang di kedua sisi');
    }

    /**
     * SELISIH V-3 — faktor cakupan titik 3000 cP. Master: `AC61 = ((2.35746*1.099)+(AC60*1.9599999))/AC60`
     * (pendekatan t, 1,9724 pada v_eff 209,4); `SERTIFIKAT!U38` mencetak `2` ("Coverage Factor ( k ) = 2")
     * dan judul kolom "U95%, k=2", jadi master mencetak k=2 tetapi U titik ini memakai 1,9724. Aplikasi
     * mengunci k = 2 (`faktorCakupanTetap()`): U 10,088 lawan 9,949 (1,4 % lebih besar, arah aman).
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_v3_faktor_cakupan_3000_cp_master_pendekatan_t_aplikasi_2(): void
    {
        $t = self::w()['titik'][2];
        $h = $this->hitung(2);
        $a = $t['agregat'];
        $sk = $t['dengan_k_dua'];

        $this->assertSame('pendekatan_t', $a['mode_k']);
        $this->assertSamaExcel($t['komponen']['ketidakpastian_standar']['u_mentah'], (float) $this->standarSeeder(self::STANDAR['3000 cP'])->ketidakpastian, 'U95 larutan 3000 cP sama');

        $this->assertSamaExcel($a['uc'], $h['ketidakpastian_gabungan'], '3000 cP: uc SAMA', rel: self::TOL_SIMPAN_UC_VISCOMETER);
        $this->assertSamaExcel($a['veff'], (float) $h['derajat_kebebasan_efektif'], '3000 cP: v_eff SAMA', rel: self::TOL_SIMPAN_VEFF_VISCOMETER);

        $this->assertSame(2.0, $h['faktor_cakupan_k'], 'aplikasi: k = 2');
        // Rumus k master `AC61` ditulis ulang pada v_eff aplikasi: sama dengan nilai cache master (1,9724).
        $veff = (float) $h['derajat_kebebasan_efektif'];
        $this->assertSamaHitungUlang(self::nilai($a['k']), ((2.35746 * 1.099) + ($veff * 1.9599999)) / $veff, 'master: k = pendekatan pada v_eff aplikasi', rel: 1e-9);
        $this->assertGreaterThan(0.02, 2.0 - self::nilai($a['k']), 'k master 1,9724 < 2 (SELISIH V-3)');
        $this->assertSamaHitungUlang($sk['u_cetak'], $h['ketidakpastian_diperluas'], 'skenario: master dengan k = 2 = aplikasi', rel: self::TOL_SIMPAN_UC_VISCOMETER);
        $this->assertGreaterThan(self::nilai($a['u_cetak']), $h['ketidakpastian_diperluas'], 'U aplikasi lebih besar dari AC64 (arah aman)');

        $profil = new ViscometerProfile;
        $d = $profil->desimalSertifikatTitik($t['masukan']['titik_ukur']['nilai']);
        $this->assertSame($t['cetak']['u95']['teks'], self::keTitik(Angka::hasil($h['ketidakpastian_diperluas'], $d)), 'angka cetak U95 3000 cP tetap sama dengan master (10)');
        $this->assertSame(2.0, self::nilai(self::w()['konstanta']['k_cetak']), 'SERTIFIKAT!U38 mencetak k = 2');
    }

    /**
     * V-3 saklar `viscometer.k_pendekatan_t` (kelas b): bawaan `tetap_2` tak berubah (dikunci `test_selisih_v3_*`);
     * pilihan `pendekatan_t_master` = Excel `AC61`/`AC62`/`AC64`: k, U hitung, U cetak blok 3000 cP. Titik 100 dan
     * 1000 cP tetap k = 2 (sel k diketik 2). PERINGATAN: pilihan master MENURUNKAN U (9,9488 lawan 10,0881).
     */
    public function test_saklar_v3_pilihan_pendekatan_t_master_sama_dengan_excel(): void
    {
        $t = self::w()['titik'][2];
        $this->pakaiPenetapan('viscometer.k_pendekatan_t', 'pendekatan_t_master', '2026-12-01');
        $lingkup = fn (callable $f): mixed => app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-10', $f);

        $h = $lingkup(fn (): array => $this->hitung(2));

        $this->assertSamaExcel($t['agregat']['uc'], $h['ketidakpastian_gabungan'], 'uc = AC59 tidak berubah', rel: self::TOL_SIMPAN_UC_VISCOMETER);
        $this->assertSamaExcel($t['agregat']['k'], $h['faktor_cakupan_k'], 'k = AC61', rel: 1e-9);
        $this->assertUSamaExcel($t['agregat']['u_hitung'], $h['ketidakpastian_diperluas'], 'U hitung = AC62');
        $this->assertUSamaExcel($t['agregat']['u_cetak'], $h['ketidakpastian_diperluas'], 'U cetak = AC64');
        $this->assertLessThan($t['dengan_k_dua']['u_hitung'], $h['ketidakpastian_diperluas'], 'pilihan master menurunkan U dibanding k = 2');

        $d = (new ViscometerProfile)->desimalSertifikatTitik($t['masukan']['titik_ukur']['nilai']);
        $this->assertSame($t['cetak']['u95']['teks'], self::keTitik(Angka::hasil($h['ketidakpastian_diperluas'], $d)), 'angka cetak U95 tetap 10');

        foreach ([0, 1] as $i) {
            $this->assertSame(2.0, $lingkup(fn (): array => $this->hitung($i))['faktor_cakupan_k'], "titik {$i}: k tetap 2 (sel diketik 2)");
        }
    }

    /** V-3: hook per titik hanya aktif pada pilihan master dan hanya di blok 3000/60000/100000 cP. */
    public function test_hook_pendekatan_t_hanya_blok_master_dan_hanya_bila_dipilih(): void
    {
        $profil = new ViscometerProfile;
        $blok = ['100 cP' => 99.65, '1000 cP' => 1018.0, '3000 cP' => 3987.0, '60000 cP' => 59003.0, '100000 cP' => 99613.0];
        $lingkup = fn (callable $f): mixed => app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-10', $f);

        foreach ($blok as $nama => $nominal) {
            $this->assertNull($profil->konstantaPendekatanTFaktorCakupan($nominal, $this->standarSeeder(self::STANDAR[$nama])), "{$nama}: bawaan tanpa pendekatan");
        }

        $this->pakaiPenetapan('viscometer.k_pendekatan_t', 'pendekatan_t_master', '2026-12-01');

        foreach ($blok as $nama => $nominal) {
            $c = $lingkup(fn (): ?float => $profil->konstantaPendekatanTFaktorCakupan($nominal, $this->standarSeeder(self::STANDAR[$nama])));

            if (in_array($nama, ['100 cP', '1000 cP'], true)) {
                $this->assertNull($c, "{$nama}: tetap k = 2");
            } else {
                $this->assertEqualsWithDelta(2.35746 * 1.099, $c, 1e-12, "{$nama}: pembilang AC61");
            }
        }
    }

    /**
     * SELISIH V-4 — nilai acuan titik 3000 cP. Master: `PERHITUNGAN!T33`/`T34` (3437 dan 1398 cP pada 25
     * dan 37,78 degC) DIKETIK, bukan rumus; nilai standar 2495,68 cP, koreksi -214,12. Tabel larutan yang
     * dipegang aplikasi (`Tabel Pengaruh Temperature!B91:B92`, 3987 dan 1613) memberi 2891,02 dan koreksi
     * +181,22: koreksi berbalik tanda. Bukti penyebab: skenario FORECAST dengan tabel resmi = aplikasi.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_v4_nilai_acuan_3000_cp_master_ketikan_t33_t34_aplikasi_tabel_resmi(): void
    {
        $t = self::w()['titik'][2];
        $h = $this->hitung(2);
        $sk = $t['dengan_tabel_resmi'];

        $this->assertSame(['T33', 'T34'], $t['standar']['tabel_interpolasi']['sel_diketik_bukan_rumus'], 'dua sel tabel master diketik, bukan rumus');
        $this->assertSamaHitungUlang(2495.6776212832556, self::nilai($t['standar']['nilai_standar']), 'sanity: nilai cache G35/K35');

        $this->assertSamaHitungUlang($sk['nilai_standar'], $h['titik_ukur'], 'skenario FORECAST dengan tabel resmi = nilai standar aplikasi');
        $this->assertSamaHitungUlang($sk['koreksi_standar_minus_uut'], $h['koreksi'], 'skenario: koreksi (Std - UUT) = aplikasi');
        $this->assertNotEqualsWithDelta(self::nilai($t['standar']['nilai_standar']), $h['titik_ukur'], 100.0, 'nilai standar berbeda dari K35 (SELISIH V-4)');
        $this->assertGreaterThan(0.0, $h['koreksi'], 'aplikasi: koreksi positif');
        $this->assertLessThan(0.0, self::nilai($t['cetak']['koreksi']), 'master: koreksi negatif (O25)');

        $profil = new ViscometerProfile;
        $d = $profil->desimalSertifikatTitik($t['masukan']['titik_ukur']['nilai']);
        $this->assertNotSame($t['cetak']['standar']['teks'], self::keTitik(Angka::hasil($h['titik_ukur'], $d)), 'Standard Value tercetak berbeda dari C25 (SELISIH V-4)');
        $this->assertNotSame($t['cetak']['koreksi']['teks'], self::keTitik(Angka::hasil($h['koreksi'], $d)), 'Correction tercetak berbeda dari O25 (SELISIH V-4)');
    }

    /**
     * V-4 dan V-2 sebagai DATA Studio: baris yang disiapkan di `docs/paritas-viscometer.md` ("Baris untuk Studio")
     * diterapkan pada larutan seeder (yang dilakukan Super Admin lewat Studio, bukan kode), lalu aplikasi wajib sama
     * dengan master. Membuktikan daftar baris itu tepat; seeder dan produksi TIDAK diubah oleh PR ini.
     *
     *  - 3000 cP, S/N 2241502068: suhu 25,0 nilai 3987 -> 3437 (`PERHITUNGAN!T33`), suhu 37,78 nilai 1613 -> 1398 (`T34`)
     *    => Standard Value `K35` 2495,6776 dan koreksi `SERTIFIKAT!O25` -214,12.
     *  - 100 cP, S/N 1241202088: U95 larutan 0,13 % x 99,65 = 0,129545 (`PERHITUNGAN U95%!N16`)
     *    => uc `AC21` 0,07733775.
     */
    public function test_baris_studio_v4_dan_v2_membuat_aplikasi_sama_dengan_master(): void
    {
        $std3000 = $this->standarSeeder(self::STANDAR['3000 cP']);
        $tabel = $std3000->koefisien_suhu['tabel'];
        $ubah = [];

        foreach ($tabel as $baris) {
            if (abs($baris['suhu'] - 25.0) < 1e-9) {
                $this->assertEqualsWithDelta(3987.0, $baris['nilai'], 1e-9, 'sebelum: 3987 @ 25 C');
                $baris['nilai'] = 3437.0;
            } elseif (abs($baris['suhu'] - 37.78) < 1e-9) {
                $this->assertEqualsWithDelta(1613.0, $baris['nilai'], 1e-9, 'sebelum: 1613 @ 37,78 C');
                $baris['nilai'] = 1398.0;
            }
            $ubah[] = $baris;
        }

        $std3000->koefisien_suhu = ['tabel' => $ubah];

        $t = self::w()['titik'][2];
        $h = $this->hitungTitikAnalitik(3, $t, $this->alat(), $std3000, null, $this->konteks(2));

        $this->assertSamaExcel($t['standar']['nilai_standar'], (float) $h['titik_ukur'], 'Standard Value K35 dengan baris Studio');
        $this->assertSamaExcel($t['cetak']['koreksi'], (float) $h['koreksi'], 'Correction SERTIFIKAT!O25 dengan baris Studio');

        $std100 = $this->standarSeeder(self::STANDAR['100 cP']);
        $this->assertEqualsWithDelta(0.169405, (float) $std100->ketidakpastian, 1e-9, 'sebelum: 0,17 % x 99,65');
        $std100->ketidakpastian = 0.0013 * 99.65;

        $t100 = self::w()['titik'][0];
        $h100 = $this->hitungTitikAnalitik(1, $t100, $this->alat(), $std100, null, $this->konteks(0));

        $this->assertSamaHitungUlang(self::nilai($t100['agregat']['uc']), (float) $h100['ketidakpastian_gabungan'], 'uc AC21 dengan baris Studio', rel: self::TOL_SIMPAN_UC_VISCOMETER);
        $this->assertSamaExcel($t100['agregat']['u_cetak'], (float) $h100['ketidakpastian_diperluas'], 'U cetak tetap lantai CMC 0,2');
    }

    /**
     * V-5 — titik 3000 cP tanpa spindle/RPM. Excel: `SERTIFIKAT!AD44`/`AD45` = `#DIV/0!` (RPM kosong),
     * tanpa vonis; sel CMC titik ini kosong (`PERHITUNGAN U95%!AC63`), jadi U tidak ada lantai. Aplikasi: toleransi
     * null, keputusan null (bukan PASS diam-diam), CMC titik ini 0 (tanpa klaim). Setara, bukan selisih
     * angka; dikunci agar perilakunya terlihat.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_v5_titik_3000_cp_tanpa_spindle_rpm_tanpa_mpe_vonis_dan_cmc(): void
    {
        $t = self::w()['titik'][2];
        $h = $this->hitung(2);

        $this->assertNull($t['masukan']['spindle_entri']['nilai'], 'L42 kosong');
        $this->assertNull($t['masukan']['rpm']['nilai'], 'K43 kosong');
        $this->assertNull($t['mpe']['fullscale']['nilai'], 'AD44 galat');
        $this->assertSame('#DIV/0!', $t['mpe']['fullscale']['galat']);
        $this->assertSame('#DIV/0!', $t['mpe']['mpe']['galat']);
        $this->assertNull($t['agregat']['cmc']['nilai'], 'AC63 kosong: tanpa lantai CMC');

        $this->assertNull($h['toleransi'], 'aplikasi: tanpa MPE (kolom toleransi alat kosong, bukan angka karangan)');
        $this->assertNull($h['keputusan'], 'aplikasi: tanpa vonis');
        $this->assertSamaHitungUlang($h['faktor_cakupan_k'] * $h['ketidakpastian_gabungan'], $h['ketidakpastian_diperluas'], 'aplikasi: U = k x uc, tanpa lantai CMC pada titik ini');
    }

    /**
     * SELISIH V-6 — blok 60000 dan 100000 cP (tanpa pembacaan di sampel). Master: `X75 = AE28/400*B71` dan
     * `X94 = AE47/400*B90`; `AE28`/`AE47` kosong, jadi ci suhu = 0 dan komponen suhu hilang dari uc.
     * Aplikasi: ci = (UTemperature/400) x nominal 25 degC (53,29 dan 89,96 pada 59003 / 99613). Komponen
     * lain (U95 larutan, resolusi, vi, ui suhu) SAMA. Dibandingkan lewat `komponenBudget()` langsung.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_v6_ci_suhu_blok_60000_dan_100000_cp_master_nol_aplikasi_nominal(): void
    {
        $profil = new ViscometerProfile;

        foreach (['60000 cP' => 0, '100000 cP' => 1] as $nama => $i) {
            $t = self::w()['titik_tanpa_pembacaan'][$i];
            $std = $this->standarSeeder(self::STANDAR[$nama]);
            $budget = collect($profil->komponenBudget($this->kemampuan($nama), $this->alat(), $std, self::nilai($t['nominal']), 0.0, 5))->keyBy('sumber');

            $this->assertSamaExcel($t['komponen']['ketidakpastian_standar']['ui'], (float) $budget['ketidakpastian_standar']['u'], "{$nama}: ui larutan");
            $this->assertSamaExcel($t['komponen']['ketidakpastian_standar']['vi'], (float) $budget['ketidakpastian_standar']['vi'], "{$nama}: vi larutan");
            $this->assertSamaExcel($t['komponen']['resolusi_alat']['ui'], (float) $budget['resolusi_alat']['u'] / 1.0, "{$nama}: ui resolusi", rel: 1e-9);
            $this->assertSamaExcel($t['komponen']['ketidakpastian_temperature']['vi'], (float) $budget['ketidakpastian_temperature']['vi'], "{$nama}: vi suhu");

            $this->assertSame(0.0, self::nilai($t['komponen']['ketidakpastian_temperature']['ci']), "{$nama}: ci suhu master 0 ({$t['rumus_ci_suhu']['sel']})");
            $this->assertSamaHitungUlang(self::nilai($t['komponen']['ketidakpastian_temperature']['u_mentah']) / 400.0 * self::nilai($t['nominal']), (float) $budget['ketidakpastian_temperature']['ci'], "{$nama}: ci suhu aplikasi = (UTemp/400) x nominal", rel: self::TOL_SIMPAN_KOMPONEN);
            $this->assertGreaterThan(10.0, (float) $budget['ketidakpastian_temperature']['ci'], "{$nama}: ci suhu aplikasi jauh dari 0 (SELISIH V-6)");
        }
    }

    /**
     * SELISIH V-7 — titik koreksi thermohygro TH-3. Master (`PERHITUNGAN!H14`/`H15`): titik tabel dipilih
     * yang kolom STANDARD INDICATION-nya (`DATABASE!C41:C45`, `G41:G45`) terdekat ke pembacaan AKHIR (`F14`/`F15`).
     * Aplikasi (`Standard::parameterKondisi`): kolom INSTRUMENT INDICATION terdekat ke RATA-RATA awal-akhir.
     * Suhu 25,2/25,3: master 29,87 (koreksi -0,59, tercetak 24,66), aplikasi 19,83 (-0,43; 24,82); format sel
     * `0.0` membuat 24,7 lawan 24,8. RH 57/58: master 67,94 (-2,06; 55,44), aplikasi 47,05 (-2,55; 54,95);
     * format `0` sama-sama 55, jadi selisihnya belum sampai ke kertas. Bukti penyebab: aturan master dijalankan
     * pada tabel yang dipegang aplikasi menghasilkan angka master (HIPOTETIS, bukan perilaku produksi).
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_v7_titik_koreksi_thermohygro_master_standard_indication_akhir_aplikasi_instrument_rata_rata(): void
    {
        $k = self::w()['kondisi_lingkungan'];
        $th = $this->standarSeeder($k['th']['nilai']);
        $format = ['suhu' => '%.1f', 'kelembaban' => '%.0f'];
        $cetakBeda = ['suhu' => true, 'kelembaban' => false];

        foreach (['suhu', 'kelembaban'] as $parameter) {
            $x = $k[$parameter];
            $awal = self::nilai($x['masukan_diketik']['awal']);
            $akhir = self::nilai($x['masukan_diketik']['akhir']);
            $app = $this->kondisiLingkungan($k['th']['nilai'], $parameter, $awal, $akhir);

            $this->assertNotEqualsWithDelta(self::nilai($x['indexed_value']), $app['indexed_value'], 1.0, "{$parameter}: titik tabel aplikasi berbeda dari master (SELISIH V-7)");
            $this->assertNotEqualsWithDelta(self::nilai($x['koreksi']), $app['correction'], 0.1, "{$parameter}: koreksi berbeda (SELISIH V-7)");
            $this->assertNotEqualsWithDelta(self::nilai($x['nilai_cetak']), $app['nilai_terkoreksi'], 0.1, "{$parameter}: nilai terkoreksi berbeda (SELISIH V-7)");
            $this->assertSame($cetakBeda[$parameter], sprintf($format[$parameter], self::nilai($x['nilai_cetak'])) !== sprintf($format[$parameter], $app['nilai_terkoreksi']), "{$parameter}: selisih ".($cetakBeda[$parameter] ? 'sampai' : 'belum sampai').' ke angka cetak');

            // Hipotesis: aturan master (kolom Standard Indication, pembacaan akhir) pada tabel aplikasi = angka master.
            $titik = $th->parameter_kondisi[$parameter]['titik'];
            usort($titik, fn (array $a, array $b): int => abs($akhir - $a['indexed_value']) <=> abs($akhir - $b['indexed_value']));

            $this->assertSamaHitungUlang(self::nilai($x['indexed_value']), (float) $titik[0]['indexed_value'], "{$parameter}: aturan master pada tabel aplikasi: titik tabel (HIPOTETIS)");
            $this->assertSamaHitungUlang(self::nilai($x['koreksi']), (float) $titik[0]['correction'], "{$parameter}: aturan master pada tabel aplikasi: koreksi (HIPOTETIS)");
            $this->assertSamaHitungUlang(self::nilai($x['nilai_cetak']), $app['average'] + (float) $titik[0]['correction'], "{$parameter}: aturan master pada tabel aplikasi: nilai tercetak (HIPOTETIS)");
        }
    }

    /**
     * Baris CMC blok tanpa pembacaan. 60000 cP: `DATABASE!S7` = 140 SAMA dengan seeder. 100000 cP:
     * master tanpa baris CMC (sel kosong), aplikasi baris `cmc = 0` (tanpa klaim): setara.
     */
    public function test_cmc_blok_60000_sama_dan_100000_tanpa_klaim_di_kedua_sisi(): void
    {
        $t = self::w()['titik_tanpa_pembacaan'];

        $this->assertSamaExcel($t[0]['cmc_database'], (float) $this->kemampuan('60000 cP')->ketidakpastian_terbaik, '60000 cP: CMC');
        $this->assertNull($t[1]['cmc_database']['nilai'], '100000 cP: master tanpa CMC');
        $this->assertSame(0.0, (float) $this->kemampuan('100000 cP')->ketidakpastian_terbaik, '100000 cP: aplikasi tanpa klaim CMC');
    }
}
