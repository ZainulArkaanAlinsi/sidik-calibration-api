<?php

namespace Tests\Feature\Paritas;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\AutoclaveCalculator;
use App\Services\Calibration\AutoclaveInputBuilder;
use App\Services\Calibration\TabelStandarAutoclave;
use App\Support\Angka;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Autoclave (`Master Olah Data_Autoclave.xlsm`, sesi contoh): aplikasi lawan workbook lab, tahap demi
 * tahap. Fixture `tests/Fixtures/paritas/autoclave.json`, dibangun `docs/skrip/gen-fixture-paritas-batch9a.py`
 * dari nilai-cache workbook (119 tahap direkonstruksi dari sel dasar, selisih terbesar 1,2e-16).
 *
 * Titik panggil = jalur produksi yang sama untuk preview (`AutoclaveController`) dan simpan
 * (`CalibrationController`): `AutoclaveInputBuilder::dari()` lalu `AutoclaveCalculator::hitung()`. Angka cetak
 * memakai pemformat blade sertifikat (`Angka::id` per kolom: suhu 2, tekanan 3, U95 tekanan 4, k 0).
 *
 * Yang dikunci menunggu TM (nomor di `docs/paritas-batch9a.md`):
 *  B9A-1 SELISIH: master menarik disk `D,F,H,H,I` (K dibuang, H dobel), aplikasi merata-rata kelima titik. Rata-rata disk
 *        1 dan 2, angka cetak sensor 1 dan 2, koreksinya, dan Keseragaman (0,47 master, 0,46 aplikasi) berbeda.
 *  B9A-2 SELISIH: set point 1,12 bar di bawah titik terendah tabel (1,5 bar); aplikasi menambah komponen ekstrapolasi
 *        ke-6 (uc dan v_eff beda), master tidak. U95 cetak tetap sama (CMC menang).
 *  B9A-3 MENUNGGU: master memilih titik thermohygro TH-6 dari rentang yang bergeser satu baris dan dengan aturan
 *        pilih yang beda dari aplikasi; sama pada sesi contoh, beda pada pembacaan lain.
 */
#[Group('paritas')]
class ParitasAutoclaveTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanAnalitik([], thermohygro: true);
    }

    /** @return array<string, mixed> */
    private static function w(): array
    {
        return self::fixtureParitas('autoclave')['workbook'];
    }

    /** @return array<string, mixed> masukan seperti formulir mengirimnya ke `AutoclaveInputBuilder::dari()` */
    private function data(): array
    {
        $m = self::w()['masukan'];
        $t = $m['tekanan'];

        return [
            'set_point' => self::nilai($m['set_point_c']),
            'suhu' => [
                'disk' => array_map(static fn (array $d): array => $d['bacaan_c']['nilai'], $m['disk']),
                'indikator' => $m['indikator_c']['nilai'],
                'suhu_ruang' => $m['suhu_ruang_c']['nilai'],
                'resolusi_alat' => self::nilai($m['resolusi_alat_suhu_c']),
            ],
            'tekanan' => [
                'uut_setting' => self::nilai($t['uut_setting']),
                'satuan' => $t['satuan']['nilai'],
                'display' => $t['tampilan']['nilai'],
                'resolusi_alat' => self::nilai($t['resolusi_alat']),
                'pembacaan_standar' => $t['pembacaan_standar']['nilai'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function hasil(?string $tanggal = null): array
    {
        return (new AutoclaveCalculator)->hitung((new AutoclaveInputBuilder)->dari($this->data()), $tanggal);
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** Teks cetak blade: `Angka::id` pada `$desimal`, lalu titik desimal seperti master. */
    private static function cetak(float $nilai, int $desimal): string
    {
        return self::keTitik(Angka::id($nilai, $desimal));
    }

    /** @param  array{teks: string, sel: string}  $excel */
    private function assertCetakSama(array $excel, float $aplikasi, int $desimal, string $apa): void
    {
        $this->assertSame($excel['teks'], self::cetak($aplikasi, $desimal), "Cetak {$apa} vs {$excel['sel']}");
    }

    /** Rata-rata aritmetika kelima titik waktu satu disk, seperti aplikasi. */
    private function rataAplikasi(int $disk): float
    {
        $b = self::w()['masukan']['disk'][$disk]['bacaan_c']['nilai'];

        return array_sum($b) / count($b);
    }

    /** @return list<array<string, mixed>> baris budget fixture dalam urutan komponen aplikasi */
    private static function komponen(array $budget): array
    {
        return array_values($budget['komponen']);
    }

    /** SAMA: acuan lapis 1 (CMC dan tiga tabel Temperature Calibrator, tabel Pressure Disk) = sel workbook. */
    public function test_tabel_acuan_aplikasi_sama_workbook(): void
    {
        $a = self::w()['acuan'];

        $cmc = TabelStandarAutoclave::cmc();
        $this->assertSamaExcel($a['cmc_suhu'], (float) $cmc['suhu'], 'CMC suhu');
        $this->assertSamaExcel($a['cmc_tekanan_bar'], (float) $cmc['tekanan'], 'CMC tekanan (bar)');

        $suhu = TabelStandarAutoclave::suhu();
        $this->assertCount(3, $suhu);
        foreach ($a['suhu_kalibrator'] as $i => $kal) {
            $this->assertSamaExcel($kal['resolusi'], (float) $suhu[$i]['resolusi'], "resolusi kalibrator suhu {$i}");
            $this->assertCount(count($kal['set']['nilai']), $suhu[$i]['tabel']);
            foreach ($suhu[$i]['tabel'] as $j => $baris) {
                $this->assertEqualsWithDelta($kal['set']['nilai'][$j], $baris['set'], 1e-12, "set kalibrator {$i} baris {$j} ({$kal['set']['sel'][$j]})");
                $this->assertEqualsWithDelta($kal['koreksi']['nilai'][$j], $baris['koreksi'], 1e-12, "koreksi kalibrator {$i} baris {$j} ({$kal['koreksi']['sel'][$j]})");
                $this->assertEqualsWithDelta($kal['u95']['nilai'][$j], $baris['u95'], 1e-12, "U95 kalibrator {$i} baris {$j} ({$kal['u95']['sel'][$j]})");
            }
        }

        $tek = TabelStandarAutoclave::tekanan();
        $d = $a['tekanan_disk'];
        $this->assertSamaExcel($d['resolusi'], (float) $tek['resolusi'], 'resolusi Pressure Disk');
        $this->assertCount(count($d['set']['nilai']), $tek['tabel']);
        foreach ($tek['tabel'] as $j => $baris) {
            $this->assertEqualsWithDelta($d['set']['nilai'][$j], $baris['set'], 1e-12, "set tekanan baris {$j} ({$d['set']['sel'][$j]})");
            $this->assertEqualsWithDelta($d['koreksi_up']['nilai'][$j], $baris['koreksi_up'], 1e-12, "koreksi UP baris {$j} ({$d['koreksi_up']['sel'][$j]})");
            $this->assertEqualsWithDelta($d['u95']['nilai'][$j], $baris['u95'], 1e-12, "U95 tekanan baris {$j} ({$d['u95']['sel'][$j]})");
        }
    }

    /** SAMA: indikator, STDEV, Kestabilan dan Variasi tidak bergantung pada pemetaan titik waktu disk. */
    public function test_kinerja_suhu_yang_tidak_terpengaruh_pemetaan_disk_sama_excel(): void
    {
        $k = self::w()['suhu']['kinerja'];
        $suhu = $this->hasil()['suhu'];

        $this->assertSamaExcel($k['rata_indikator'], $suhu['indikator_rata'], 'indikator rata-rata');
        $this->assertSamaExcel($k['rata_indikator_D31'], $suhu['indikator_rata'], 'indikator rata-rata (D31)');
        $this->assertSamaExcel($k['stdev_indikator'], $suhu['stdev_indikator'], 'STDEV indikator');
        $this->assertSamaExcel($k['kestabilan'], $suhu['kestabilan'], 'Kestabilan');
        $this->assertSamaExcel($k['variasi'], $suhu['variasi'], 'Variasi');
    }

    /** SAMA: disk 3 (K37 = H37, jadi pemetaan master dan aplikasi memuat himpunan nilai yang sama) tahap demi tahap. */
    public function test_disk_ketiga_sama_excel_karena_himpunan_bacaan_sama(): void
    {
        $d = self::w()['suhu']['disk'][2];
        $s = $this->hasil()['suhu']['sensor'][2];

        $this->assertSame(3, $s['no']);
        $this->assertSamaExcel($d['rata'], $s['rata'], 'disk 3 rata-rata');
        $this->assertSamaExcel($d['koreksi_standar'], $s['koreksi_standar'], 'disk 3 koreksi standar');
        $this->assertSamaExcel($d['terkoreksi'], $s['standar_terkoreksi'], 'disk 3 standar terkoreksi');
        $this->assertSamaExcel($d['t_max'], $s['maks'], 'disk 3 Tmax');
        $this->assertSamaExcel($d['t_min'], $s['min'], 'disk 3 Tmin');
        $this->assertSamaExcel($d['delta_t'], $s['delta_t'], 'disk 3 delta T');
        $this->assertSamaExcel($d['deviasi_terhadap_indikator'], $s['koreksi'], 'disk 3 deviasi terhadap indikator');
    }

    /** SAMA: disk 2 hanya beda pada rata-rata; Tmax, Tmin, delta T, dan koreksi standar sama. */
    public function test_disk_kedua_extrem_dan_koreksi_standar_sama_excel(): void
    {
        $d = self::w()['suhu']['disk'][1];
        $s = $this->hasil()['suhu']['sensor'][1];

        $this->assertSamaExcel($d['koreksi_standar'], $s['koreksi_standar'], 'disk 2 koreksi standar');
        $this->assertSamaExcel($d['t_max'], $s['maks'], 'disk 2 Tmax');
        $this->assertSamaExcel($d['t_min'], $s['min'], 'disk 2 Tmin');
        $this->assertSamaExcel($d['delta_t'], $s['delta_t'], 'disk 2 delta T');
    }

    /** SAMA: keenam komponen budget suhu, uc, v_eff, k (polinomial), U, CMC dan U95. */
    public function test_budget_suhu_enam_komponen_dan_agregat_sama_excel(): void
    {
        $b = self::w()['suhu']['budget'];
        $app = $this->hasil()['suhu'];
        $excel = self::komponen($b);

        $this->assertCount(6, $app['budget']);
        foreach ($excel as $i => $x) {
            $a = $app['budget'][$i];
            $n = $i + 1;
            $this->assertSamaExcel($x['U'], (float) $a['u'], "komponen suhu {$n} U");
            $this->assertSamaExcel($x['vi'], (float) $a['vi'], "komponen suhu {$n} vi");
            $this->assertSamaExcel($x['ci'], (float) $a['ci'], "komponen suhu {$n} ci");
            $this->assertSamaExcel($x['ui'], (float) $a['ui'], "komponen suhu {$n} ui");
            $this->assertSamaExcel($x['uici'], (float) $a['uici'], "komponen suhu {$n} ui*ci");
            if ($i < 4) {
                // Komponen 5 dan 6 dibagi akar-akar-3 (rumus `N/SQRT(Q)`), sel pembaginya sendiri `Q` = akar 3.
                $this->assertSamaExcel($x['pembagi'], (float) $a['pembagi'], "komponen suhu {$n} pembagi");
            }
        }

        $this->assertSamaExcel($b['uc'], $app['uc'], 'uc suhu');
        $this->assertSamaExcel($b['v_eff'], $app['v_eff'], 'v_eff suhu');
        $this->assertKSamaExcel($b['k'], $app['k'], 'k suhu (polinomial AC18)');
        $this->assertUSamaExcel($b['U'], $app['u_bentangan'], 'U suhu k*uc');
        $this->assertSamaExcel($b['cmc'], $app['cmc'], 'CMC suhu');
        $this->assertUSamaExcel($b['U_cetak'], $app['u95'], 'U95 suhu (maks U, CMC)');
    }

    /** SAMA: tahap tekanan sampai standar terkoreksi, koreksi, kelima komponen master dan CMC. */
    public function test_tekanan_tahap_dan_lima_komponen_pertama_sama_excel(): void
    {
        $t = self::w()['tekanan'];
        $app = $this->hasil()['tekanan'];

        $this->assertSamaExcel($t['uut_bar'], $app['uut_setting_bar'], 'UUT setting (bar)');
        $this->assertSamaExcel($t['rata_standar_bar'], $app['standar_rata_bar'], 'rata-rata standar (bar)');
        $this->assertSamaExcel($t['stdev'], $app['stdev_bar'], 'STDEV pembacaan standar');
        $this->assertSamaExcel($t['indeks_bar'], (float) $app['index_bar'], 'indeks tabel (bar)');
        $this->assertSamaExcel($t['koreksi_standar_up'], $app['koreksi_standar_bar'], 'koreksi standar UP (bar)');
        $this->assertSamaExcel($t['standar_terkoreksi_bar'], $app['standar_terkoreksi_bar'], 'standar terkoreksi (bar)');
        $this->assertSamaExcel(
            ['sel' => $t['sertifikat']['standar']['sel'], 'nilai' => $t['sertifikat']['standar']['nilai']],
            $app['standar_terkoreksi'],
            'standar terkoreksi (MPa)',
        );
        $this->assertSamaExcel($t['sertifikat']['koreksi'], $app['koreksi'], 'koreksi (MPa)');

        foreach (self::komponen($t['budget']) as $i => $x) {
            $a = $app['budget'][$i];
            $n = $i + 1;
            $this->assertSamaExcel($x['U'], (float) $a['u'], "komponen tekanan {$n} U");
            $this->assertSamaExcel($x['pembagi'], (float) $a['pembagi'], "komponen tekanan {$n} pembagi");
            $this->assertSamaExcel($x['vi'], (float) $a['vi'], "komponen tekanan {$n} vi");
            $this->assertSamaExcel($x['ci'], (float) $a['ci'], "komponen tekanan {$n} ci");
            $this->assertSamaExcel($x['ui'], (float) $a['ui'], "komponen tekanan {$n} ui");
            $this->assertSamaExcel($x['uici'], (float) $a['uici'], "komponen tekanan {$n} ui*ci");
        }

        $this->assertSamaExcel($t['budget']['cmc'], $app['cmc_bar'], 'CMC tekanan (bar)');
        $this->assertUSamaExcel($t['budget']['U_cetak_bar'], $app['u95_bar'], 'U95 tekanan (bar, CMC menang)');
        $this->assertUSamaExcel($t['sertifikat']['u95'], $app['u95'], 'U95 tekanan (MPa)');
    }

    /**
     * SAMA: angka yang tercetak di sertifikat, teks persis (format sel master = desimal blade). Yang dikecualikan
     * (sensor 1 dan 2, Keseragaman) ada di test B9A-1; Kestabilan dan k dicek di sini.
     */
    public function test_angka_cetak_yang_sama_dengan_master(): void
    {
        $w = self::w();
        $app = $this->hasil();
        $suhu = $app['suhu'];
        $tek = $app['tekanan'];
        $kin = $w['suhu']['kinerja']['sertifikat'];

        $this->assertCetakSama($kin['set_point'], $app['set_point'], 2, 'set point');
        $this->assertCetakSama($kin['indikator'], $suhu['indikator_rata'], 2, 'indikator');
        $this->assertCetakSama($kin['kestabilan'], $suhu['kestabilan'], 2, 'Kestabilan');
        $this->assertCetakSama($kin['variasi'], $suhu['variasi'], 2, 'Variasi');
        $this->assertCetakSama($w['suhu']['disk'][2]['sertifikat']['terukur'], $suhu['sensor'][2]['standar_terkoreksi'], 2, 'sensor 3 terukur');
        $this->assertCetakSama($w['suhu']['disk'][2]['sertifikat']['koreksi'], $suhu['sensor'][2]['koreksi'], 2, 'sensor 3 koreksi');
        $this->assertCetakSama($w['suhu']['budget']['sertifikat']['U'], $suhu['u95'], 2, 'U95 suhu');
        $this->assertCetakSama($w['suhu']['budget']['sertifikat']['k'], $suhu['k'], 0, 'k suhu');

        $s = $w['tekanan']['sertifikat'];
        $this->assertCetakSama($s['uut'], $tek['uut_setting'], 3, 'UUT setting');
        $this->assertCetakSama($s['standar'], $tek['standar_terkoreksi'], 3, 'standar terkoreksi');
        $this->assertCetakSama($s['koreksi'], $tek['koreksi'], 3, 'koreksi tekanan');
        $this->assertCetakSama($s['u95'], $tek['u95'], 4, 'U95 tekanan');
        $this->assertCetakSama($s['k'], $tek['k'], 0, 'k tekanan');
    }

    /** SAMA: kondisi lingkungan lewat thermohygro TH-6 (nilai acuan, koreksi, delta, U95) untuk suhu dan kelembaban. */
    public function test_kondisi_lingkungan_th6_sama_excel(): void
    {
        $w = self::w();
        $this->assertSame('TH-6', $w['lingkungan']['thermohygro']['nilai']);
        $this->assertSame('TH-6', $w['masukan']['lingkungan']['thermohygro']['nilai']);

        foreach (['suhu' => 'suhu', 'kelembaban' => 'kelembaban'] as $blok => $param) {
            $e = $w['lingkungan'][$blok];
            $awal = self::nilai($e['awal']);
            $akhir = self::nilai($e['akhir']);
            $a = $this->kondisiLingkungan('TH-6', $param, $awal, $akhir);

            $this->assertNotNull($a, "kondisi lingkungan {$param}");
            $this->assertSamaExcel($e['average'], $a['average'], "{$param} rata-rata");
            $this->assertSamaExcel($e['indexed_value'], $a['indexed_value'], "{$param} titik acuan thermohygro");
            $this->assertSamaExcel($e['koreksi'], $a['correction'], "{$param} koreksi thermohygro");
            $this->assertSamaExcel($e['delta'], $a['delta'], "{$param} delta awal-akhir");
            $this->assertSamaExcel($e['u95_std_th'], $a['u95_std_th'], "{$param} U95 thermohygro");
            $this->assertSamaExcel($e['u95_sertifikat'], $a['u95_sertifikat'], "{$param} U95 tercetak");
            $this->assertSamaExcel($e['sertifikat']['nilai'], $a['nilai_terkoreksi'], "{$param} nilai terkoreksi tercetak");
        }
    }

    /**
     * Tabel pembaca Excel yang tidak dipakai sebagai acuan (NOW(), `#REF!`) memang tidak masuk fixture, dan tak satu
     * pun sel acuan menunjuk ke sana.
     */
    public function test_sel_bergantung_tanggal_dan_ref_tidak_dipakai_sebagai_acuan(): void
    {
        $sel = [];
        $kumpulkan = static function (mixed $node) use (&$kumpulkan, &$sel): void {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $kunci => $isi) {
                if ($kunci === 'sel') {
                    array_push($sel, ...array_map('strval', (array) $isi));
                } else {
                    $kumpulkan($isi);
                }
            }
        };
        $kumpulkan(self::w());
        $this->assertGreaterThan(100, count($sel), 'alamat sel fixture terkumpul (skalar dan deret)');

        $tidakDipakai = self::w()['tidak_dipakai'];
        $this->assertArrayHasKey('status_kedaluwarsa_standar', $tidakDipakai);
        $this->assertArrayHasKey('baris_rusak_sertifikat', $tidakDipakai);

        foreach ($sel as $alamat) {
            $this->assertDoesNotMatchRegularExpression('/^INPUT DATA!S2[3-6]$/', $alamat, 'status kedaluwarsa memakai NOW()');
            $this->assertDoesNotMatchRegularExpression('/^DATABASE!Z1[3-6]$/', $alamat, 'status kedaluwarsa memakai NOW()');
            $this->assertDoesNotMatchRegularExpression('/^SERTIFIKAT![A-Z]+4[01]$/', $alamat, 'baris #REF! di sertifikat master');
        }
    }

    /**
     * B9A-1 SELISIH. Master `PERHITUNGAN FC!D23:I25` menarik `INPUT DATA` kolom D,F,H,H,I per disk (K dibuang, H dobel);
     * aplikasi merata-rata kelima titik waktu (D,F,H,I,K). Disk 3 tidak terpengaruh karena K37 = H37.
     * Tes mengunci perilaku aplikasi sekarang (keputusan pemilik: Keseragaman 0,464 tetap) dan membuktikan bahwa
     * master (cache) memang beda; bila aplikasi diubah menyamai master, tes ini merah dan memberi tahu.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b9a_1_pemetaan_titik_waktu_disk_master_dan_aplikasi_beda(): void
    {
        $w = self::w();
        $suhu = $this->hasil()['suhu'];
        $rataIndikator = self::nilai($w['suhu']['kinerja']['rata_indikator']);

        // Bukti: tarikan master bukan K. Disk 1: D,F,H,H,I = 121,27 121,26 121,26 121,26 121,26 (K35 = 121,28 dibuang).
        $masukan = $w['masukan']['disk'][0]['bacaan_c']['nilai'];
        $this->assertEqualsWithDelta(
            [$masukan[0], $masukan[1], $masukan[2], $masukan[2], $masukan[3]],
            $w['suhu']['disk'][0]['bacaan_master_tarikan']['nilai'],
            1e-12,
            'tarikan master disk 1',
        );
        $this->assertNotEqualsWithDelta($masukan[4], $w['suhu']['disk'][0]['bacaan_master_tarikan']['nilai'][4], 1e-9, 'K35 tidak ikut');

        $rataExcel = [];
        foreach ([0, 1] as $i) {
            $d = $w['suhu']['disk'][$i];
            $rataApp = $this->rataAplikasi($i);
            $n = $i + 1;

            // Aplikasi = hitung ulang mandiri (rata-rata lima titik) dan BEDA dari cache master.
            $this->assertSamaHitungUlang($rataApp, $suhu['sensor'][$i]['rata'], "disk {$n} rata-rata aplikasi");
            $this->assertGreaterThan(1e-3, abs(self::nilai($d['rata']) - $suhu['sensor'][$i]['rata']), "disk {$n}: master {$d['rata']['sel']} harus beda dari aplikasi");
            $rataExcel[$i] = self::nilai($d['rata']);

            $terukurApp = $rataApp + self::nilai($d['koreksi_standar']);
            $this->assertSamaHitungUlang($terukurApp, $suhu['sensor'][$i]['standar_terkoreksi'], "disk {$n} terkoreksi aplikasi");
            $this->assertSamaHitungUlang($terukurApp - $rataIndikator, $suhu['sensor'][$i]['koreksi'], "disk {$n} koreksi aplikasi");
        }

        // Disk 1: Tmax dan delta T juga beda (K35 = 121,28 ikut di aplikasi); disk 2 tidak.
        $this->assertEqualsWithDelta(121.28, $suhu['sensor'][0]['maks'], 1e-12, 'Tmax disk 1 aplikasi');
        $this->assertSamaExcel(['sel' => $w['suhu']['disk'][0]['t_max']['sel'], 'nilai' => 121.27], self::nilai($w['suhu']['disk'][0]['t_max']), 'Tmax disk 1 master (cache)');
        $this->assertEqualsWithDelta(0.02, $suhu['sensor'][0]['delta_t'], 1e-9, 'delta T disk 1 aplikasi');
        $this->assertEqualsWithDelta(0.01, self::nilai($w['suhu']['disk'][0]['delta_t']), 1e-9, 'delta T disk 1 master (cache)');

        // Keseragaman: master 0,466 (cache), aplikasi 0,464 = maks(rata lima titik + koreksi - indikator).
        $kes = $w['suhu']['kinerja']['keseragaman'];
        $diharapkanApp = max(array_map(
            fn (int $i): float => $this->rataAplikasi($i) + self::nilai($w['suhu']['disk'][$i]['koreksi_standar']) - $rataIndikator,
            [0, 1, 2],
        ));
        $this->assertSamaHitungUlang($diharapkanApp, $suhu['keseragaman'], 'Keseragaman aplikasi');
        $this->assertEqualsWithDelta(0.464, $suhu['keseragaman'], 1e-9, 'Keseragaman aplikasi (nilai terkunci 0,464)');
        $this->assertEqualsWithDelta(0.466, self::nilai($kes), 1e-9, "Keseragaman master {$kes['sel']} (cache)");

        // Angka CETAK yang ikut berbeda (teks Excel dari format sel; teks aplikasi dari blade). Teks aplikasi terkunci.
        $kunci = [
            [0, 'terukur', $suhu['sensor'][0]['standar_terkoreksi'], '121.40', '121.39'],
            [1, 'terukur', $suhu['sensor'][1]['standar_terkoreksi'], '121.46', '121.47'],
            [0, 'koreksi', $suhu['sensor'][0]['koreksi'], '0.40', '0.39'],
            [1, 'koreksi', $suhu['sensor'][1]['koreksi'], '0.46', '0.47'],
        ];
        foreach ($kunci as [$i, $kolom, $nilaiApp, $teksApp, $teksExcel]) {
            $sel = $w['suhu']['disk'][$i]['sertifikat'][$kolom];
            $this->assertSame($teksExcel, $sel['teks'], "teks Excel {$sel['sel']}");
            $this->assertSame($teksApp, self::cetak($nilaiApp, 2), 'teks aplikasi sensor '.($i + 1)." {$kolom}");
            $this->assertNotSame($sel['teks'], self::cetak($nilaiApp, 2), "cetak {$sel['sel']} beda dari aplikasi");
        }
        $ks = $w['suhu']['kinerja']['sertifikat']['keseragaman'];
        $this->assertSame('0.47', $ks['teks'], "teks Excel {$ks['sel']}");
        $this->assertSame('0.46', self::cetak($suhu['keseragaman'], 2), 'teks aplikasi Keseragaman');
    }

    /**
     * B9A-2 SELISIH. Set point 1,12 bar < titik terendah tabel Pressure Disk (1,5 bar): aplikasi menambah komponen
     * ekstrapolasi ke-6 (keputusan 17 Sep 2026, `AutoclaveCalculatorTest`); master tidak punya komponen itu.
     * Yang SAMA: lima komponen pertama, k (floor v_eff sama), U95 cetak (CMC 0,059 bar menang).
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b9a_2_komponen_ekstrapolasi_tekanan_hanya_di_aplikasi(): void
    {
        $t = self::w()['tekanan'];
        $app = $this->hasil()['tekanan'];

        $this->assertCount(6, $app['budget'], 'aplikasi: 5 komponen master + ekstrapolasi');
        $this->assertCount(5, self::komponen($t['budget']), 'master: 5 komponen (AC31:AC35)');
        $this->assertNotNull($app['ekstrapolasi_tekanan']);
        $this->assertGreaterThan(self::nilai($t['uut_bar']), 1.5, 'set point berada di bawah titik terendah tabel 1,5 bar');

        $enam = $app['budget'][5];
        $this->assertStringContainsString('Ekstrapolasi', $enam['komponen']);
        $this->assertEqualsWithDelta(1_000_000, $enam['vi'], 0.0, 'vi komponen ekstrapolasi');

        // Identitas: uc aplikasi^2 = uc master^2 + (ui*ci)^2 komponen ke-6 (tak ada pengaruh lain).
        $ucMaster = self::nilai($t['budget']['uc']);
        $this->assertSamaHitungUlang(sqrt($ucMaster ** 2 + $enam['uici'] ** 2), $app['uc'], 'uc aplikasi = master + komponen ke-6');
        $this->assertGreaterThan($ucMaster, $app['uc'], "uc aplikasi > master {$t['budget']['uc']['sel']}");
        $this->assertEqualsWithDelta(0.004441906497590119, $app['uc'], 1e-9, 'uc aplikasi terkunci');
        $this->assertEqualsWithDelta(0.004428378183187759, $ucMaster, 1e-12, 'uc master terkunci (cache)');

        // v_eff ikut berubah (uc naik, penyebut Welch-Satterthwaite nyaris sama), tetapi floor sama jadi k sama.
        $veffMaster = self::nilai($t['budget']['v_eff']);
        $this->assertGreaterThan($veffMaster, $app['v_eff'], "v_eff aplikasi > master {$t['budget']['v_eff']['sel']}");
        $this->assertSame((int) floor($veffMaster), (int) floor($app['v_eff']), 'floor(v_eff) sama, jadi k sama');
        $this->assertKSamaExcel($t['budget']['k'], $app['k'], 'k tekanan (TINV di floor v_eff)');

        // U bentangan beda, tapi keduanya kalah dari CMC: U95 cetak sama.
        $this->assertGreaterThan(self::nilai($t['budget']['U']), $app['u_bentangan_bar']);
        $this->assertLessThan($app['cmc_bar'], $app['u_bentangan_bar']);
        $this->assertUSamaExcel($t['budget']['U_cetak_bar'], $app['u95_bar'], 'U95 tekanan (bar)');
    }

    /**
     * B9A-3 MENUNGGU TM (cacat master laten). `PERHITUNGAN FC!H15` (indeks suhu thermohygro) memakai rentang kolom C
     * yang bergeser satu baris, dan memilih titik dari kolom indeks (standar) dengan pembacaan AKHIR; `H16` (RH) memakai
     * rentang yang benar dan pembacaan RATA-RATA. Aplikasi mencocokkan rata-rata ke kolom INSTRUMEN. Pada sesi contoh
     * ketiganya memilih 19,33; di dekat batas atau di 15 °C hasilnya beda. Dua probe terakhir BUKAN sel Excel: aturan
     * rumus master dihitung ulang di tes dari sel DATABASE yang ada di fixture.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b9a_3_rentang_dan_aturan_pilih_titik_thermohygro_master_bergeser(): void
    {
        $l = self::w()['lingkungan'];
        $db = $l['database_th6'];

        // Fakta rumus: cabang TH-6 suhu membaca C57:C61 (TH-6 sebenarnya baris 56..60); RH membaca G56:G60.
        $this->assertSame('TH-6', $db['label_th6']['nilai']);
        $this->assertSame('TH-7', $db['label_th7']['nilai']);
        $this->assertSame('DATABASE!B56', $db['label_th6']['sel']);
        $this->assertSame('DATABASE!B61', $db['label_th7']['sel']);
        $this->assertStringContainsString('$E$17="TH-6",(INDEX(DATABASE!C57:C61,MATCH(MIN(ABS(DATABASE!C57:C61-F15))', $l['suhu']['rumus_indeks']['rumus']);
        $this->assertStringContainsString('$E$17="TH-6",(INDEX(DATABASE!G56:G60,MATCH(MIN(ABS(DATABASE!G56:G60-G16))', $l['kelembaban']['rumus_indeks']['rumus']);

        // Titik suhu TH-6 di aplikasi (Standard TH-6) = DATABASE!C56:C60; rentang master = C57:C61 (14,64 keluar, 15,32 milik TH-7 masuk).
        $titikApp = array_map(
            static fn (array $t): float => (float) $t['indexed_value'],
            $this->standarSeeder('TH-6')->parameter_kondisi['suhu']['titik'],
        );
        $c = $db['suhu_indexed_C56_C61']['nilai'];
        $this->assertEqualsWithDelta(array_slice($c, 0, 5), $titikApp, 1e-12, 'titik TH-6 aplikasi = DATABASE!C56:C60');
        $rentangMaster = array_slice($c, 1, 5);
        $this->assertNotContains(14.64, $rentangMaster, 'titik TH-6 pertama keluar dari rentang master');
        $this->assertContains(15.32, $rentangMaster, 'titik pertama TH-7 masuk ke rentang master');

        // Sesi contoh: master dan aplikasi sama-sama memilih 19,33 (suhu dan RH).
        $suhu = $this->kondisiLingkungan('TH-6', 'suhu', 24.4, 24.5);
        $this->assertSamaExcel($l['suhu']['indexed_value'], $suhu['indexed_value'], 'suhu sesi contoh: titik terpilih');
        $this->assertEqualsWithDelta(19.33, $suhu['indexed_value'], 1e-12);

        // Probe 1 (hitung ulang aturan master): akhir 24,52. Master -> titik indeks terdekat di C57:C61; aplikasi -> instrumen terdekat dari rata-rata.
        $pilihMaster = static function (array $titik, float $pembacaan): float {
            $terpilih = $titik[0];
            foreach ($titik as $x) {
                if (abs($x - $pembacaan) < abs($terpilih - $pembacaan)) {
                    $terpilih = $x;
                }
            }

            return $terpilih;
        };
        $this->assertEqualsWithDelta(19.33, $pilihMaster($rentangMaster, 24.52), 1e-12, 'aturan master pada 24,52');
        $this->assertEqualsWithDelta(29.75, $this->kondisiLingkungan('TH-6', 'suhu', 24.52, 24.52)['indexed_value'], 1e-12, 'aturan aplikasi pada 24,52');

        // Probe 2 (hitung ulang aturan master): akhir 15,0. Master memilih 15,32 (milik TH-7!); aplikasi memilih 14,64 (titik TH-6 sendiri).
        $this->assertEqualsWithDelta(15.32, $pilihMaster($rentangMaster, 15.0), 1e-12, 'aturan master pada 15,0');
        $this->assertEqualsWithDelta(14.64, $this->kondisiLingkungan('TH-6', 'suhu', 15.0, 15.0)['indexed_value'], 1e-12, 'aturan aplikasi pada 15,0');
    }

    // ------------------------------------------------------------------ saklar parameter_metode (9 Des 2026)

    /**
     * Bawaan saklar B9A-1 dan B9A-2 = perilaku produksi sekarang, juga bila tanggal sesi diberikan: kelima titik
     * waktu (Keseragaman 0,464, cetak 0,46) dan komponen ekstrapolasi ke-6 pada tekanan.
     */
    public function test_saklar_autoclave_bawaan_tetap_perilaku_produksi(): void
    {
        $hasil = $this->hasil('2026-12-09');

        $this->assertEqualsWithDelta(0.464, $hasil['suhu']['keseragaman'], 1e-9);
        $this->assertSame('0.46', self::cetak($hasil['suhu']['keseragaman'], 2));
        $this->assertSamaHitungUlang($this->rataAplikasi(0), $hasil['suhu']['sensor'][0]['rata'], 'rata disk 1 bawaan');
        $this->assertCount(6, $hasil['tekanan']['budget']);
        $this->assertEqualsWithDelta(0.004441906497590119, $hasil['tekanan']['uc'], 1e-9);
        $this->assertEquals($this->hasil(), $hasil, 'tanggal sesi tanpa penetapan tidak mengubah satu angka pun');
    }

    /**
     * B9A-1 pilihan `dfhhi_master`: tarikan D,F,H,H,I tiap disk -> rata-rata, Tmax, Tmin, delta T, terkoreksi, simpangan,
     * Keseragaman, Kestabilan, Variasi, dan teks cetak SERTIFIKAT sama dengan sel cache workbook; U95 suhu tetap sama.
     */
    public function test_saklar_b9a_1_dfhhi_master_sama_excel(): void
    {
        $this->pakaiPenetapanBanyak([AutoclaveCalculator::PARAMETER_PEMETAAN_DISK => 'dfhhi_master']);

        $w = self::w();
        $suhu = $this->hasil('2026-12-09')['suhu'];

        foreach ([0, 1, 2] as $i) {
            $d = $w['suhu']['disk'][$i];
            $n = $i + 1;
            $s = $suhu['sensor'][$i];

            $this->assertSamaExcel($d['rata'], $s['rata'], "disk {$n} rata-rata");
            $this->assertSamaExcel($d['t_max'], $s['maks'], "disk {$n} Tmax");
            $this->assertSamaExcel($d['t_min'], $s['min'], "disk {$n} Tmin");
            $this->assertSamaExcel($d['delta_t'], $s['delta_t'], "disk {$n} delta T");
            $this->assertSamaExcel($d['terkoreksi'], $s['standar_terkoreksi'], "disk {$n} terkoreksi");
            $this->assertSamaExcel($d['deviasi_terhadap_indikator'], $s['koreksi'], "disk {$n} simpangan");
            $this->assertCetakSama($d['sertifikat']['terukur'], $s['standar_terkoreksi'], 2, "disk {$n} terukur");
            $this->assertCetakSama($d['sertifikat']['koreksi'], $s['koreksi'], 2, "disk {$n} koreksi");
        }

        $k = $w['suhu']['kinerja'];
        $this->assertSamaExcel($k['keseragaman'], $suhu['keseragaman'], 'Keseragaman');
        $this->assertSamaExcel($k['kestabilan'], $suhu['kestabilan'], 'Kestabilan');
        $this->assertSamaExcel($k['variasi'], $suhu['variasi'], 'Variasi');
        $this->assertCetakSama($k['sertifikat']['keseragaman'], $suhu['keseragaman'], 2, 'Keseragaman');
        $this->assertEqualsWithDelta(0.466, $suhu['keseragaman'], 1e-9);
        $this->assertUSamaExcel($w['suhu']['budget']['U_cetak'] ?? $w['suhu']['budget']['U'], $suhu['u95'], 'U95 suhu tetap');
    }

    /**
     * B9A-2 pilihan `lima_komponen_master`: lima komponen, uc, v_eff, k, U bentangan, dan U95 cetak = sel `PERHITUNGAN U95%`
     * workbook. Tanpa penetapan komponen ke-6 tetap ada (tes SELISIH B9A-2 di atas).
     */
    public function test_saklar_b9a_2_lima_komponen_master_sama_excel(): void
    {
        $this->pakaiPenetapanBanyak([AutoclaveCalculator::PARAMETER_EKSTRAPOLASI_TEKANAN => 'lima_komponen_master']);

        $t = self::w()['tekanan'];
        $app = $this->hasil('2026-12-09')['tekanan'];

        $this->assertCount(5, $app['budget']);
        $this->assertNotNull($app['ekstrapolasi_tekanan'], 'informasi ekstrapolasi tetap dilaporkan');
        $this->assertSamaExcel($t['budget']['uc'], $app['uc'], 'uc tekanan');
        $this->assertSamaExcel($t['budget']['v_eff'], $app['v_eff'], 'v_eff tekanan');
        $this->assertKSamaExcel($t['budget']['k'], $app['k'], 'k tekanan');
        $this->assertUSamaExcel($t['budget']['U'], $app['u_bentangan_bar'], 'U bentangan tekanan');
        $this->assertUSamaExcel($t['budget']['U_cetak_bar'], $app['u95_bar'], 'U95 tekanan (bar)');
    }
}
