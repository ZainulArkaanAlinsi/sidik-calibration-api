<?php

namespace Tests\Feature\Paritas;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\EnclosureCalculator;
use App\Services\Calibration\FaktorCakupanSuhu;
use App\Services\GumCalculator;
use App\Services\StudentTDistribution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Enclosure (Temperature Enclosure, dua workbook master: Constant Yokogawa 4 set point x 9 sensor, dan
 * Recorder 3 set point x 9 sensor): aplikasi lawan workbook lab, per titik ukur. Fixture
 * `tests/Fixtures/paritas/enclosure.json`, dibangun `docs/skrip/gen-fixture-paritas-enclosure.py` dari nilai-cache
 * workbook; seluruh rantai (rata-rata, koreksi, maks/min/spread, R41-R43, tiap baris budget, uc, v_eff, k, U, lantai
 * CMC) direkonstruksi dari sel dasar oleh generator dan cocok dengan cache workbook.
 *
 * Titik panggil: `EnclosureCalculator::hitungSetpoint()` (jalur preview, simpan, `CalibrationValidator`, dan
 * `HitungUlangSesi`). Jalur A = pembacaan yang dipetakan master ke `PERHITUNGAN FC` (kolom D,F,H,H,I); jalur B = grid
 * `INPUT DATA` penuh (D,F,H,I,K), yang memicu catatan `peta_kolom_master_rusak`.
 *
 * Yang dikunci menunggu TM (nomor di `docs/paritas-enclosure.md`; semuanya grup `menunggu-keputusan-tm`):
 *  ENC-1 SELISIH: pengulangan standar Recorder, master ÷√(√3), aplikasi ÷√3 (lab #3).
 *  ENC-2 SELISIH: Yokogawa SP3, sel U95 kalibrator master membaca tabel DRIFT (lab #5a).
 *  ENC-3 SELISIH: Recorder SP3, koreksi sensor 1-4 master 0 (aplikasi -0,08), R43 dan v_eff ikut (lab #5b).
 *  ENC-4 SELISIH: k master polinomial, aplikasi kuantil eksak; beda ~3e-6, angka cetak sama (lab #6).
 */
#[Group('paritas')]
class ParitasEnclosureTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** Titik yang aplikasinya SAMA di uc dan v_eff (tanpa ENC-1, ENC-2, ENC-3). */
    private const TITIK_UC_SAMA = ['yokogawa-sp1', 'yokogawa-sp2', 'yokogawa-sp4'];

    /** Selisih jalur B (grid penuh) lawan master yang terukur; lab #4. Kunci: R41 kestabilan, R42 keseragaman, R43 variasi. */
    private const BEDA_JALUR_B = [
        'yokogawa-sp1' => ['keseragaman', 'variasi_keseluruhan'],
        'yokogawa-sp2' => ['kestabilan'],
        'yokogawa-sp3' => ['variasi_keseluruhan'],
        'yokogawa-sp4' => [],
        'recorder-sp1' => ['kestabilan', 'variasi_keseluruhan'],
        'recorder-sp2' => ['kestabilan', 'variasi_keseluruhan'],
        'recorder-sp3' => ['kestabilan', 'variasi_keseluruhan'],
    ];

    /** @return array<string, mixed> */
    private static function w(string $kode): array
    {
        return self::fixtureParitas('enclosure')['sampel'][$kode];
    }

    /** @return array<string, array{string, int}> */
    public static function titik(): array
    {
        return [
            'yokogawa-sp1' => ['yokogawa', 0],
            'yokogawa-sp2' => ['yokogawa', 1],
            'yokogawa-sp3' => ['yokogawa', 2],
            'yokogawa-sp4' => ['yokogawa', 3],
            'recorder-sp1' => ['recorder', 0],
            'recorder-sp2' => ['recorder', 1],
            'recorder-sp3' => ['recorder', 2],
        ];
    }

    /** @return array<string, array{string, int}> */
    public static function titikUcSama(): array
    {
        return array_intersect_key(self::titik(), array_flip(self::TITIK_UC_SAMA));
    }

    /** @return array<string, array{string, int}> */
    public static function titikRecorder(): array
    {
        return array_filter(self::titik(), static fn (array $t): bool => $t[0] === 'recorder');
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>} [hasil aplikasi, titik fixture, workbook fixture]
     */
    private function hitung(string $kode, int $i, bool $grid = false): array
    {
        $w = self::w($kode);
        $t = $w['titik'][$i];

        $sensors = [];
        foreach ($t['sensor'] as $s) {
            $e = ['no' => (int) self::nilai($s['no']), 'pembacaan' => $grid ? $s['masukan']['nilai'] : $s['pembacaan_fc']['nilai']];
            if (isset($s['kanal_input'])) {
                $e['channel'] = (int) self::nilai($s['kanal_input']);
            }
            $sensors[] = $e;
        }

        $resolusiAlat = null;
        foreach ($t['budget'] as $b) {
            if ($b['komponen'] === 'resolusi_alat') {
                $resolusiAlat = 2 * self::nilai($b['nilai_n']);
            }
        }

        $spek = [
            'merk' => $w['merk_standar'],
            'tipe_sensor' => $w['tipe_sensor'],
            'cmc' => self::nilai($t['cmc']),
            'resolusi_alat' => $resolusiAlat,
        ];

        $r = (new EnclosureCalculator)->hitungSetpoint(
            $sensors,
            $t['indikator']['pembacaan']['nilai'],
            self::nilai($t['setpoint']),
            $spek,
            $i + 1,
        );

        return [$r, $t, $w];
    }

    /** @return array<string, array<string, mixed>> */
    private static function budgetApp(array $r): array
    {
        $peta = [];
        foreach ($r['budget'] as $b) {
            $peta[$b['sumber']] = $b;
        }

        return $peta;
    }

    /** @return array<string, array<string, mixed>> */
    private static function budgetMaster(array $t): array
    {
        $peta = [];
        foreach ($t['budget'] as $b) {
            $peta[$b['komponen']] = $b;
        }

        return $peta;
    }

    /**
     * Agregasi independen atas budget aplikasi (JCGM 100:2008 8.3 dan G.4), `u` komponen boleh diganti.
     *
     * @param  array<string, float>  $ganti  sumber => u pengganti
     * @return array{ketidakpastian_gabungan: float, derajat_kebebasan_efektif: float|null}
     */
    private static function agregasi(array $r, array $ganti = []): array
    {
        $komponen = [];
        foreach ($r['budget'] as $b) {
            if ($b['disertakan']) {
                $komponen[] = ['u' => $ganti[$b['sumber']] ?? $b['u'], 'ci' => $b['ci'], 'vi' => $b['vi']];
            }
        }

        return (new GumCalculator)->agregasiBudget($komponen);
    }

    /** Polinomial k master (`PERHITUNGAN U95%!AC37` Yokogawa, `AC36` Recorder), dikunci oleh `rumus_k` di fixture. */
    private static function kMaster(float $v): float
    {
        return 1.95996 + 2.37356 / $v + 2.818745 / $v ** 2 + 2.546662 / $v ** 3 + 1.761829 / $v ** 4
            + 0.245458 / $v ** 5 + 1.000764 / $v ** 6;
    }

    private static function sensorEnc3(string $kode, int $i, int $no): bool
    {
        return $kode === 'recorder' && $i === 2 && $no >= 1 && $no <= 4;
    }

    // ------------------------------------------------------------------ fixture

    #[DataProvider('titik')]
    public function test_fixture_utuh_dan_rekonstruksi_cocok_cache_workbook(string $kode, int $i): void
    {
        $w = self::w($kode);
        $t = $w['titik'][$i];

        $this->assertCount($kode === 'yokogawa' ? 4 : 3, $w['titik']);
        $this->assertCount(9, $t['sensor']);
        $this->assertCount($kode === 'yokogawa' ? 11 : 10, $t['budget']);
        $this->assertLessThanOrEqual(1e-11, $w['rekonstruksi']['selisih_relatif_maks_terhadap_cache']);
        $this->assertLessThanOrEqual(1e-9, $w['rekonstruksi']['selisih_relatif_k_u_terhadap_cache']);
        $this->assertSame('PERHITUNGAN U95%!', substr($t['u']['sel'], 0, 17));
    }

    // ------------------------------------------------------------------ SAMA

    #[DataProvider('titik')]
    public function test_indeks_dan_rata_rata_terkoreksi_tiap_sensor_sama_excel(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i);

        $this->assertCount(9, $r['sensor']);
        $this->assertSame([], $r['koreksi_hilang']);
        $this->assertSame([], $r['pembacaan_kurang']);

        foreach ($t['sensor'] as $j => $s) {
            $no = (int) self::nilai($s['no']);
            $this->assertSame($no, $r['sensor'][$j]['no']);
            $this->assertSamaExcel($s['index'], (float) $r['sensor'][$j]['index'], "{$kode} SP".($i + 1)." sensor {$no} index");

            if (self::sensorEnc3($kode, $i, $no)) {
                continue; // ENC-3, dikunci di test_enc3
            }
            $this->assertSamaExcel($s['rata_rata_terkoreksi'], $r['sensor'][$j]['rata_rata_terkoreksi'], "{$kode} SP".($i + 1)." sensor {$no} rata-rata terkoreksi");
        }
    }

    #[DataProvider('titik')]
    public function test_statistik_kestabilan_keseragaman_variasi_sama_excel(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i);
        $tahap = "{$kode} SP".($i + 1);
        $st = $t['statistik'];

        $this->assertSamaExcel($st['rata_rata_indikator'], $r['indikator_enclosure'], "{$tahap} R40 rata-rata indikator");
        $this->assertSamaExcel($st['kestabilan_r41'], $r['kestabilan'], "{$tahap} R41 kestabilan");
        $this->assertSamaExcel($st['keseragaman_r42'], $r['keseragaman'], "{$tahap} R42 keseragaman");

        if ($kode === 'recorder' && $i === 2) {
            return; // R43 = ENC-3
        }
        $this->assertSamaExcel($st['variasi_keseluruhan_r43'], $r['variasi_keseluruhan'], "{$tahap} R43 variasi keseluruhan");
    }

    #[DataProvider('titik')]
    public function test_tiap_baris_budget_sama_excel_kecuali_enc1_dan_enc2(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i);
        $tahap = "{$kode} SP".($i + 1);
        $app = self::budgetApp($r);
        $master = self::budgetMaster($t);

        $this->assertEqualsCanonicalizing(array_keys($master), array_keys($app), "{$tahap}: himpunan komponen budget");
        $this->assertSame(count($master), count(array_filter($r['budget'], static fn (array $b): bool => $b['disertakan'])));

        foreach ($master as $nama => $b) {
            $this->assertSamaExcel($b['ci'], (float) $app[$nama]['ci'], "{$tahap} {$nama} ci");
            $this->assertSamaExcel($b['vi'], (float) $app[$nama]['vi'], "{$tahap} {$nama} vi");

            $enc1 = $kode === 'recorder' && $nama === 'pengulangan_standar';
            $enc2 = $kode === 'yokogawa' && $i === 2 && $nama === 'ketidakpastian_kalibrator';
            if ($enc1 || $enc2) {
                continue;
            }
            $this->assertSamaExcel($b['ui'], $app[$nama]['u'], "{$tahap} {$nama} ui");
        }
    }

    #[DataProvider('titikUcSama')]
    public function test_uc_dan_v_eff_sama_excel_pada_titik_tanpa_selisih_komponen(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i);
        $tahap = "{$kode} SP".($i + 1);

        $this->assertSamaExcel($t['uc'], $r['ketidakpastian_gabungan'], "{$tahap} uc");
        $this->assertSamaExcel($t['veff'], $r['derajat_kebebasan_efektif'], "{$tahap} v_eff");
        $this->assertSame([], $t['baris_ag_kosong']);
    }

    #[DataProvider('titik')]
    public function test_u95_sertifikat_sama_excel_karena_lantai_cmc(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i);
        $tahap = "{$kode} SP".($i + 1);

        $this->assertSamaExcel($t['cmc'], $r['cmc'], "{$tahap} CMC");
        $this->assertSamaExcel($t['dilaporkan'], $r['u95_sertifikat'], "{$tahap} U95 dilaporkan = MAX(U; CMC)");

        // Selisih ENC-1..ENC-4 ada di bawah lantai CMC: U master dan U aplikasi sama-sama lebih kecil dari CMC,
        // jadi angka cetak sama.
        $this->assertLessThan(self::nilai($t['cmc']), self::nilai($t['u']), "{$tahap}: U master di bawah CMC");
        $this->assertLessThan($r['cmc'], $r['ketidakpastian_diperluas'], "{$tahap}: U aplikasi di bawah CMC");
    }

    #[DataProvider('titik')]
    public function test_catatan_audit_menyebut_penyimpangan_master_yang_ditiru(string $kode, int $i): void
    {
        [$r] = $this->hitung($kode, $i);
        $kodeCatatan = array_column($r['catatan_audit'], 'kode');

        foreach (['pembagi_drift_173', 'v_eff_tidak_dipotong', 'sensor_acuan', 'lantai_cmc'] as $wajib) {
            $this->assertContains($wajib, $kodeCatatan, "{$kode} SP".($i + 1).": catatan {$wajib}");
        }
        $this->assertSame($kode === 'recorder', in_array('pembagi_pengulangan_sqrtsqrt3', $kodeCatatan, true));
        $this->assertSame($kode === 'yokogawa' && $i === 2, in_array('master_sp3_sel_kalibrator', $kodeCatatan, true));
    }

    // ------------------------------------------------------------------ jalur B (lab #4, CATATAN)

    #[DataProvider('titik')]
    public function test_grid_penuh_versi_master_menirukan_sel_master_dan_versi_sistem_dihitung_ulang(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i, grid: true);
        $tahap = "{$kode} SP".($i + 1);

        $catatan = null;
        foreach ($r['catatan_audit'] as $c) {
            if ($c['kode'] === 'peta_kolom_master_rusak') {
                $catatan = $c;
            }
        }
        $this->assertNotNull($catatan, "{$tahap}: peta_kolom_master_rusak tampil selama data lengkap");
        $master = $catatan['rincian']['versi_master'];
        $sistem = $catatan['rincian']['versi_sistem'];
        $st = $t['statistik'];

        // versi_master = membaca kolom seperti sel master. SAMA, kecuali Recorder SP3 sensor 1-4 dan R43 (ENC-3).
        foreach ($t['sensor'] as $j => $s) {
            if (self::sensorEnc3($kode, $i, (int) self::nilai($s['no']))) {
                continue;
            }
            $this->assertSamaExcel($s['rata_rata_terkoreksi'], $master['terukur'][$j], "{$tahap} versi_master terukur sensor ".($j + 1));
        }
        $this->assertSamaExcel($st['kestabilan_r41'], $master['kestabilan'], "{$tahap} versi_master R41");
        $this->assertSamaExcel($st['keseragaman_r42'], $master['keseragaman'], "{$tahap} versi_master R42");
        if (! ($kode === 'recorder' && $i === 2)) {
            $this->assertSamaExcel($st['variasi_keseluruhan_r43'], $master['variasi_keseluruhan'], "{$tahap} versi_master R43");
        }

        // versi_sistem = membaca kelima kolom INPUT DATA. Dihitung ulang di sini dari fixture: rata-rata kelima kolom +
        // koreksi meter + koreksi sensor master (ENC-3: -0,08 untuk Recorder SP3 sensor 1-4), R43 = maks seluruh bacaan
        // terkoreksi - min seluruh bacaan terkoreksi. Hanya untuk sensor yang index tabelnya TIDAK bergeser oleh rata-rata
        // lima kolom (koreksi master dibaca per index); sensor yang index-nya bergeser tidak punya sel master pembanding.
        $semuaIndeksSama = true;
        $maks = [];
        $min = [];
        foreach ($t['sensor'] as $j => $s) {
            $no = (int) self::nilai($s['no']);
            $koreksi = self::nilai($s['koreksi_meter']) + self::nilai($s['koreksi_sensor']) + (self::sensorEnc3($kode, $i, $no) ? -0.08 : 0.0);
            $maks[] = max($s['masukan']['nilai']) + $koreksi;
            $min[] = min($s['masukan']['nilai']) + $koreksi;

            if (abs($r['sensor'][$j]['index'] - self::nilai($s['index'])) > 1e-12) {
                $semuaIndeksSama = false;

                continue;
            }
            $rata = array_sum($s['masukan']['nilai']) / count($s['masukan']['nilai']);
            $this->assertSamaHitungUlang($rata + $koreksi, $sistem['terukur'][$j], "{$tahap} versi_sistem terukur sensor {$no}");
        }
        if ($semuaIndeksSama) {
            $this->assertSamaHitungUlang(max($maks) - min($min), $sistem['variasi_keseluruhan'], "{$tahap} versi_sistem R43 = maks - min seluruh bacaan");
        }

        // Kunci perilaku: statistik mana yang bergeser dari master bila kelima kolom dibaca.
        $peta = ['kestabilan' => 'kestabilan_r41', 'keseragaman' => 'keseragaman_r42', 'variasi_keseluruhan' => 'variasi_keseluruhan_r43'];
        foreach ($peta as $kunci => $sel) {
            $beda = abs($sistem[$kunci] - self::nilai($st[$sel])) > max(1e-9, 1e-9 * abs(self::nilai($st[$sel])));
            $this->assertSame(in_array($kunci, self::BEDA_JALUR_B[$kode.'-sp'.($i + 1)], true), $beda, "{$tahap}: versi_sistem {$kunci} bergeser dari master");
        }
    }

    // ------------------------------------------------------------------ SELISIH (menunggu keputusan TM)

    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('titikRecorder')]
    public function test_enc1_pengulangan_standar_recorder_master_akar_sqrt3_aplikasi_sqrt3(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i);
        $tahap = "ENC-1 {$kode} SP".($i + 1);
        $b = self::budgetMaster($t)['pengulangan_standar'];
        $app = self::budgetApp($r)['pengulangan_standar'];

        // Sisi master: U71 = N71 / SQRT(Q71), Q71 = SQRT(3), N71 = selisih R41 (STDEV standar). Rumus terkunci di fixture.
        $this->assertMatchesRegularExpression('/^=N\d+\/SQRT\(Q\d+\)$/', $b['rumus']['U']);
        $this->assertSame('dasar_per_akar_q', $b['bentuk_ui']);
        $dasar = self::nilai($b['nilai_n']);
        $q = self::nilai($b['pembagi_q']);
        $this->assertSamaExcel($b['ui'], $dasar / sqrt($q), "{$tahap} ui master = N/√Q");

        // Sisi aplikasi: N / √3 (ditandai catatan `pembagi_pengulangan_sqrtsqrt3`).
        $this->assertSamaHitungUlang($dasar / sqrt(3.0), $app['u'], "{$tahap} ui aplikasi = N/√3");
        $this->assertGreaterThan(0.2, abs(self::nilai($b['ui']) - $app['u']) / self::nilai($b['ui']), "{$tahap}: selisih nyata (~24%)");

        // Ganti SATU baris itu dengan nilai master: uc aplikasi = uc master, dan v_eff = rekonstruksi master (semua baris).
        $ganti = self::agregasi($r, ['pengulangan_standar' => self::nilai($b['ui'])]);
        $this->assertSamaExcel($t['uc'], $ganti['ketidakpastian_gabungan'], "{$tahap} uc setelah baris diganti");
        $this->assertSamaHitungUlang($t['veff_semua_baris_hitung_ulang'], $ganti['derajat_kebebasan_efektif'], "{$tahap} v_eff setelah baris diganti");

        // Dan selisihnya sendiri terukur: uc aplikasi lebih kecil dari master.
        $this->assertLessThan(self::nilai($t['uc']), $r['ketidakpastian_gabungan']);
    }

    #[Group('menunggu-keputusan-tm')]
    public function test_enc2_yokogawa_sp3_sel_u95_kalibrator_master_membaca_tabel_drift(): void
    {
        [$r, $t] = $this->hitung('yokogawa', 2);
        $sp1 = self::w('yokogawa')['titik'][0];
        $b = self::budgetMaster($t)['ketidakpastian_kalibrator'];
        $b1 = self::budgetMaster($sp1)['ketidakpastian_kalibrator'];
        $app = self::budgetApp($r)['ketidakpastian_kalibrator'];

        // Sisi master: SP1/SP2/SP4 membaca tabel U95 (`U95_*`); SP3 (`O75`) membaca tabel DRIFT.
        $this->assertStringContainsString('U95_Yokogawa', $b1['rumus']['O']);
        $this->assertStringContainsString('Tabel_Drift_Yokogawa', $b['rumus']['O']);
        $this->assertStringNotContainsString('U95_', $b['rumus']['O']);
        $this->assertSamaExcel($b['ui'], self::nilai($b['u95_langsung_o']) / self::nilai($b['pembagi_q']), 'ENC-2 ui master = O75/Q75');
        $this->assertEqualsWithDelta(0.0175, self::nilai($b['ui']), 1e-12);

        // Sisi aplikasi: U95 kalibrator (0,24 pada index 75) dibagi 2 = 0,12, sama dengan SP1 master (index 25, 0,24 / 2).
        $this->assertEqualsWithDelta(0.12, $app['u'], 1e-12);
        $this->assertSamaExcel($sp1['budget'][0]['ui'], $app['u'], 'ENC-2 ui aplikasi = ui SP1 master');

        // Ganti SATU baris itu dengan nilai master: uc dan v_eff aplikasi = master.
        $ganti = self::agregasi($r, ['ketidakpastian_kalibrator' => self::nilai($b['ui'])]);
        $this->assertSamaExcel($t['uc'], $ganti['ketidakpastian_gabungan'], 'ENC-2 uc setelah baris diganti');
        $this->assertSamaExcel($t['veff'], $ganti['derajat_kebebasan_efektif'], 'ENC-2 v_eff setelah baris diganti');
        $this->assertGreaterThan(self::nilai($t['uc']), $r['ketidakpastian_gabungan']);

        // Catatan audit aplikasi menyebut kedua sisi.
        $catatan = null;
        foreach ($r['catatan_audit'] as $c) {
            if ($c['kode'] === 'master_sp3_sel_kalibrator') {
                $catatan = $c;
            }
        }
        $this->assertNotNull($catatan);
        $this->assertSamaExcel($t['uc'], $catatan['rincian']['u_c_master'], 'ENC-2 catatan u_c_master');
        $this->assertSamaHitungUlang($r['ketidakpastian_gabungan'], $catatan['rincian']['u_c_sistem'], 'ENC-2 catatan u_c_sistem');
    }

    #[Group('menunggu-keputusan-tm')]
    public function test_enc3_recorder_sp3_koreksi_sensor_1_sampai_4_master_nol_aplikasi_min_0_08(): void
    {
        [$r, $t, $w] = $this->hitung('recorder', 2);
        $sp1 = $w['titik'][0];

        // Sisi master: SP3 membaca koreksi sensor 0 untuk sensor 1-4, -0,08 untuk 5-9; SP1 -0,08 untuk semua.
        foreach ($t['sensor'] as $j => $s) {
            $no = (int) self::nilai($s['no']);
            $this->assertEqualsWithDelta($no <= 4 ? 0.0 : -0.08, self::nilai($s['koreksi_sensor']), 1e-12, "master SP3 koreksi sensor {$no}");
            $this->assertEqualsWithDelta(-0.08, self::nilai($sp1['sensor'][$j]['koreksi_sensor']), 1e-12, "master SP1 koreksi sensor {$no}");
            $this->assertSame($sp1['sensor'][$j]['masukan']['nilai'], $s['masukan']['nilai'], "SP1 dan SP3 memakai pembacaan yang sama (sensor {$no})");

            // Sisi aplikasi: koreksi sensor yang sama di SP1 dan SP3 (-0,08), jadi sensor 1-4 lebih rendah tepat 0,08.
            $selisih = self::nilai($s['rata_rata_terkoreksi']) - $r['sensor'][$j]['rata_rata_terkoreksi'];
            $this->assertEqualsWithDelta($no <= 4 ? 0.08 : 0.0, $selisih, 1e-9, "SP3 sensor {$no}: master - aplikasi");
        }

        // R43 ikut: aplikasi = R43 master SP1 (pembacaan sama, koreksi -0,08 semua), master SP3 lebih besar 0,08.
        $this->assertSamaExcel($sp1['statistik']['variasi_keseluruhan_r43'], $r['variasi_keseluruhan'], 'ENC-3 R43 aplikasi = R43 master SP1');
        $this->assertEqualsWithDelta(0.08, self::nilai($t['statistik']['variasi_keseluruhan_r43']) - $r['variasi_keseluruhan'], 1e-9, 'ENC-3 R43 master - aplikasi');

        // v_eff: master SP3 menjumlahkan penyebut Welch-Satterthwaite TANPA tiga baris ber-AG kosong
        // (resolusi standar, drift kalibrator, drift sensor), jadi 1620 lawan 298 bila semua baris dihitung.
        $this->assertSame(['resolusi_standar', 'drift_kalibrator', 'drift_sensor'], $t['baris_ag_kosong']);
        $this->assertSame([], $sp1['baris_ag_kosong']);
        $this->assertEqualsWithDelta(1620.0900235477575, self::nilai($t['veff']), 1e-9);
        $penyebut = 0.0;
        foreach ($t['budget'] as $b) {
            if ($b['pangkat4_per_vi']['nilai'] !== null) {
                $penyebut += self::nilai($b['pangkat4_per_vi']);
            }
        }
        $this->assertSamaExcel($t['veff'], self::nilai($t['uc']) ** 4 / $penyebut, 'ENC-3 v_eff master = uc^4 / jumlah AG berisi');
        $this->assertSamaHitungUlang(self::nilai($sp1['veff']), $t['veff_semua_baris_hitung_ulang'], 'ENC-3 v_eff semua baris = v_eff master SP1');
        $this->assertGreaterThan(0.8, abs(self::nilai($t['veff']) - $r['derajat_kebebasan_efektif']) / self::nilai($t['veff']), 'ENC-3 v_eff aplikasi jauh dari master');
    }

    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('titik')]
    public function test_enc4_k_master_polinomial_aplikasi_kuantil_eksak_beda_3e_7_sampai_3e_6_cetak_sama(string $kode, int $i): void
    {
        [$r, $t] = $this->hitung($kode, $i);
        $tahap = "ENC-4 {$kode} SP".($i + 1);

        // Sisi master: rumus k di fixture adalah polinomial atas v_eff (tidak dipotong); nilai cache = polinomial itu.
        $ref = substr($t['veff']['sel'], (int) strrpos($t['veff']['sel'], '!') + 1);
        $this->assertSame(
            sprintf('=1.95996+2.37356/%1$s+2.818745/%1$s^2+2.546662/%1$s^3+1.761829/%1$s^4+0.245458/%1$s^5+1.000764/%1$s^6', $ref),
            $t['rumus_k'],
        );
        $this->assertSamaExcel($t['k'], self::kMaster(self::nilai($t['veff'])), "{$tahap} k master = polinomial(v_eff master)");
        $this->assertUSamaExcel($t['u'], self::nilai($t['k']) * self::nilai($t['uc']), "{$tahap} U master = k x uc");

        // Sisi aplikasi: kuantil t-Student eksak pada v_eff yang sama tidak dipotong.
        $veff = $r['derajat_kebebasan_efektif'];
        $this->assertSamaHitungUlang((new StudentTDistribution)->quantile(0.975, max(1.0, $veff)), $r['faktor_cakupan_k'], "{$tahap} k aplikasi = kuantil eksak");
        $this->assertSamaHitungUlang($r['faktor_cakupan_k'] * $r['ketidakpastian_gabungan'], $r['ketidakpastian_diperluas'], "{$tahap} U aplikasi = k x uc");

        // Selisihnya sendiri: polinomial master pada v_eff aplikasi lawan k aplikasi, 3e-7 (v_eff 298) sampai 3e-6
        // (v_eff 1400-1600) mutlak, di atas toleransi TINV 1e-9.
        $gap = abs(self::kMaster($veff) - $r['faktor_cakupan_k']);
        $this->assertGreaterThan(1e-7, $gap, "{$tahap}: selisih k nyata");
        $this->assertLessThan(1e-5, $gap, "{$tahap}: selisih k terbatas");

        // Dampak cetak nol: U95 sertifikat = CMC di kedua sisi (test_u95_sertifikat_sama_excel_karena_lantai_cmc).
        $this->assertSame($r['cmc'], $r['u95_sertifikat']);
    }

    // ------------------------------------------------------------------ saklar parameter_metode (8 Des 2026)

    /**
     * Pilihan master ENC-1 (Recorder), ENC-2 (Yokogawa SP3), dan ENC-4 (k polinomial): uc, v_eff, k, U = sel master.
     * Recorder SP3 (ENC-3, sel rusak sampel) sengaja tidak dibuat saklar.
     *
     * @return array<string, array{string, int, array<string, string>}>
     */
    public static function titikSaklarMaster(): array
    {
        $k = [FaktorCakupanSuhu::PARAMETER => 'polinomial_master'];

        return [
            'recorder-sp1 (ENC-1, ENC-4)' => ['recorder', 0, [EnclosureCalculator::PARAMETER_PEMBAGI_PENGULANGAN_RECORDER => 'akar_ganda_master', ...$k]],
            'recorder-sp2 (ENC-1, ENC-4)' => ['recorder', 1, [EnclosureCalculator::PARAMETER_PEMBAGI_PENGULANGAN_RECORDER => 'akar_ganda_master', ...$k]],
            'yokogawa-sp1 (ENC-4)' => ['yokogawa', 0, $k],
            'yokogawa-sp3 (ENC-2, ENC-4)' => ['yokogawa', 2, [EnclosureCalculator::PARAMETER_U95_KALIBRATOR_SP3 => 'drift_master', ...$k]],
            'yokogawa-sp4 (ENC-4)' => ['yokogawa', 3, $k],
        ];
    }

    /** @param  array<string, string>  $pilihan */
    #[DataProvider('titikSaklarMaster')]
    public function test_saklar_master_enc_sama_excel_penuh(string $kode, int $i, array $pilihan): void
    {
        $this->pakaiPenetapanBanyak($pilihan);
        [$r, $t] = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => $this->hitung($kode, $i));
        $tahap = "{$kode} sp".($i + 1).' saklar master';

        $this->assertSamaExcel($t['uc'], $r['ketidakpastian_gabungan'], "{$tahap} uc");
        $this->assertSamaExcel($t['veff'], $r['derajat_kebebasan_efektif'], "{$tahap} v_eff");
        $this->assertKSamaExcel($t['k'], $r['faktor_cakupan_k'], "{$tahap} k (polinomial)");
        $this->assertUSamaExcel($t['u'], $r['ketidakpastian_diperluas'], "{$tahap} U hitung");
        $this->assertNotContains('pembagi_pengulangan_sqrtsqrt3', array_column($r['catatan_audit'], 'kode'));
        $this->assertNotContains('master_sp3_sel_kalibrator', array_column($r['catatan_audit'], 'kode'));
    }
}
