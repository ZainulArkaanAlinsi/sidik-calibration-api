<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationSession;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\FaktorCakupanSuhu;
use App\Services\Calibration\Profiles\TidsProfile;
use App\Services\Calibration\TabelStandarTids;
use App\Services\Calibration\TidsCalculator;
use App\Services\GumCalculator;
use App\Services\StudentTDistribution;
use App\Support\TataLetakSertifikat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS TIDS (Temperature Indicator with Sensor; dua workbook master): aplikasi lawan workbook lab, per titik ukur.
 * Fixture `tests/Fixtures/paritas/tids.json`, dibangun `docs/skrip/gen-fixture-paritas-tids.py` dari nilai-cache
 * workbook; rantai (rata-rata, STDEV, index tabel, koreksi meter dan sensor, nilai terkoreksi, tiap baris budget,
 * uc, v_eff, k, U, pita CMC, sel tercetak `SERTIFIKAT`) direkonstruksi dari sel dasar oleh generator dan cocok dengan
 * cache workbook (selisih relatif <= 2e-16).
 *
 *  - `recorder`: workbook Recorder Graptech, standar Temperature Recorder, Type K, dryblock A, 4 titik, 12 baris budget
 *    yang semuanya dijumlah (`SUM(AC24:AD35)`).
 *  - `yokogawa`: workbook Yokogawa K,N, standar Yokogawa, PRT PT100 No. 17, dryblock A, 2 titik, 12 baris budget
 *    yang HANYA 9 dijumlah master (`SUM(AC24:AD32)`).
 *
 * Titik panggil: `TidsCalculator::hitungSesi()` (dipakai `TidsProfile::hitungPerGrup()`, jalur preview, simpan,
 * `CalibrationValidator`, dan `HitungUlangSesi`) serta `TidsProfile::formatKolomSertifikat()` untuk angka cetak.
 *
 * Penyimpangan yang SENGAJA (nomor di `docs/paritas-tids.md`, nama D1..D4 dari `docs/pertanyaan-lab-tids-workbook.md`):
 *  D1 ditiru, menunggu TM (grup `menunggu-keputusan-tm`): U95 meter recorder dari sel tetap `T30` = 0,83; tabelnya 0,67.
 *  D2 SELISIH, diputuskan lab 16 Sep 2026: U95 sensor recorder, master literal 0,14, aplikasi tabel termokopel 0,44.
 *  D3 SELISIH, diputuskan lab 16 Sep 2026: drift meter recorder, master `AM9` = -0,2, aplikasi `Tabel_Drift_Recorder` 0,5.
 *  D4 SELISIH, diputuskan lab 16 Sep 2026: Yokogawa dijumlah 12 baris, master 9 baris.
 *  TIDS-K SELISIH, menunggu TM (grup `menunggu-keputusan-tm`): k master polinomial, aplikasi kuantil eksak.
 *
 * Tiap SELISIH dikunci dengan rekonstruksi mandiri: ganti HANYA baris yang diputuskan dengan nilai master, dan uc,
 * v_eff aplikasi sama dengan master. Jadi selisihnya terbukti berasal dari baris itu, bukan dari rantai lain.
 */
#[Group('paritas')]
class ParitasTidsTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array<string, mixed> hasil `hitung` dengan penetapan uji berlaku (tanggal sesudah `berlaku_mulai`). */
    private function hitungDenganSaklar(string $kode, array $pilihan): array
    {
        $this->pakaiPenetapanBanyak($pilihan);

        return app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => $this->hitung($kode));
    }

    /** Baris budget yang dijumlah `AC36 = SUM(AC24:AD32)` workbook Yokogawa (baris 24..32). */
    private const SEMBILAN_BARIS = [
        'ketidakpastian_standar', 'ketidakpastian_sensor', 'inhomogenitas_termokopel', 'drift_standar', 'drift_sensor',
        'daya_baca_uut', 'keterulangan_pembacaan', 'stabilitas_media', 'keseragaman_media',
    ];

    private const TIGA_TERAKHIR = ['self_heating_rtd', 'interpolasi', 'drift_uut'];

    /** Dua baris recorder yang aplikasi sengaja bedakan dari master (D2 dan D3). */
    private const BARIS_SELISIH_RECORDER = ['ketidakpastian_sensor', 'drift_standar'];

    /** @return array<string, mixed> */
    private static function w(string $kode): array
    {
        return self::fixtureParitas('tids')['sampel'][$kode];
    }

    /** @return array<string, array{string, int}> */
    public static function titik(): array
    {
        $data = [];

        foreach (['recorder' => 4, 'yokogawa' => 2] as $kode => $jumlah) {
            for ($i = 0; $i < $jumlah; $i++) {
                $data["{$kode}-titik".($i + 1)] = [$kode, $i];
            }
        }

        return $data;
    }

    /** @return array<string, array{string}> */
    public static function sesi(): array
    {
        return ['recorder' => ['recorder'], 'yokogawa' => ['yokogawa']];
    }

    /** Ejaan repo (`RTD`, `Type K`) dari ejaan master di fixture (`PRT PT100`, `Thermocouple Type K`). */
    private static function tipeApp(array $w): string
    {
        $tipe = array_search($w['tipe_sensor']['nilai'], TabelStandarTids::EJAAN_MASTER, true);
        self::assertIsString($tipe, 'ejaan tipe sensor master dikenal aplikasi');

        return $tipe;
    }

    /**
     * @param  list<array<string, mixed>>|null  $titikGanti  menggantikan titik fixture (kasus hipotetis)
     * @return array<string, mixed> hasil `hitungSesi` aplikasi atas pembacaan fixture
     */
    private function hitung(string $kode, ?array $titikGanti = null): array
    {
        $w = self::w($kode);
        $titik = $titikGanti;

        if ($titik === null) {
            $titik = [];

            foreach ($w['titik'] as $t) {
                $titik[] = [
                    'titik_ke' => $t['titik_ke'],
                    'titik_ukur' => self::nilai($t['titik_ukur']),
                    'no_sensor' => (int) self::nilai($t['no_sensor']),
                    'standar' => array_map('floatval', $t['pembacaan_standar']['nilai']),
                    'uut' => array_map('floatval', $t['pembacaan_uut']['nilai']),
                ];
            }
        }

        return (new TidsCalculator)->hitungSesi($titik, [
            'keluarga_standar' => $w['keluarga'],
            'tipe_sensor' => self::tipeApp($w),
            'dryblock' => $w['dryblock']['nilai'],
            'resolusi' => self::nilai($w['resolusi']),
            'cmc' => self::nilai($w['budget']['cmc']),
            'titik_es' => [self::nilai($w['titik_es']['awal']), self::nilai($w['titik_es']['akhir'])],
        ]);
    }

    /** Sesi dengan standar ber-serial sertifikat keluarganya, supaya `TidsProfile` mengenali keluarga format cetak. */
    private function sesiCetak(string $kode): CalibrationSession
    {
        $w = self::w($kode);
        $standar = new Standard;
        $standar->serial_number = TabelStandarTids::KELUARGA_SERTIFIKAT[$w['keluarga']]['serial'];

        $sesi = new CalibrationSession;
        $sesi->setRelation('standard', $standar);

        return $sesi;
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
    private static function budgetMaster(array $w): array
    {
        $peta = [];

        foreach ($w['budget']['baris'] as $b) {
            $peta[$b['kunci']] = $b;
        }

        return $peta;
    }

    /**
     * Agregasi independen atas budget aplikasi (JCGM 100:2008 8.3 dan G.4), v_eff TIDAK dipotong seperti master.
     * `u` boleh diganti dan baris boleh dikeluarkan.
     *
     * @param  array<string, float>  $ganti  sumber => u pengganti
     * @param  list<string>  $kecuali  sumber yang tidak ikut dijumlah
     * @return array{ketidakpastian_gabungan: float, derajat_kebebasan_efektif: float|null}
     */
    private static function agregasi(array $r, array $ganti = [], array $kecuali = []): array
    {
        $komponen = [];

        foreach ($r['budget'] as $b) {
            if ($b['disertakan'] && ! in_array($b['sumber'], $kecuali, true)) {
                $komponen[] = ['u' => $ganti[$b['sumber']] ?? $b['u'], 'ci' => $b['ci'], 'vi' => $b['vi']];
            }
        }

        return (new GumCalculator)->agregasiBudget($komponen);
    }

    /** Polinomial k master (`PERHITUNGAN U95%!AC39`, kedua workbook). */
    private static function kMaster(float $v): float
    {
        return 1.95996 + 2.37356 / $v + 2.818745 / $v ** 2 + 2.546662 / $v ** 3 + 1.761829 / $v ** 4
            + 0.245458 / $v ** 5 + 1.000764 / $v ** 6;
    }

    /** Jumlah desimal dari kode format sel Excel (`0.00` = 2, `0` = 0). */
    private static function desimal(string $format): int
    {
        return str_contains($format, '.') ? strlen(explode('.', $format)[1]) : 0;
    }

    /** Teks cetak U95 atau k lewat jalur produksi: jumlah desimal dari hook profil. */
    private static function cetakDesimal(float $nilai, int $desimal): string
    {
        return self::keTitik(TataLetakSertifikat::formatAngka($nilai, $desimal === 0 ? '0' : '0.'.str_repeat('0', $desimal), true));
    }

    // ------------------------------------------------------------------ fixture

    #[DataProvider('sesi')]
    public function test_fixture_utuh_dan_rekonstruksi_cocok_cache_workbook(string $kode): void
    {
        $w = self::w($kode);
        $jumlah = $kode === 'recorder' ? 4 : 2;

        $this->assertSame($kode, $w['keluarga']);
        $this->assertCount($jumlah, $w['titik']);
        $this->assertCount($kode === 'recorder' ? 4 : 1, $w['tabel']['kanal'], 'recorder: satu kanal per termokopel; Yokogawa: satu PRT');
        $this->assertCount(12, $w['budget']['baris']);
        $this->assertCount($jumlah, $w['cetak']['titik']);
        $this->assertSame($kode === 'recorder' ? [24, 35] : [24, 32], $w['budget']['baris_dijumlah'], 'rentang SUM master');

        foreach ($w['titik'] as $t) {
            $this->assertCount(5, $t['pembacaan_standar']['nilai'], 'lima ulangan standar');
            $this->assertCount(5, $t['pembacaan_uut']['nilai'], 'lima ulangan UUT');
        }

        $this->assertLessThanOrEqual(1e-11, $w['rekonstruksi']['selisih_relatif_maks_terhadap_cache']);
        $this->assertLessThanOrEqual(1e-9, $w['rekonstruksi']['selisih_relatif_k_u_terhadap_cache']);
        $this->assertSame('PERHITUNGAN U95%!', substr($w['budget']['uc']['sel'], 0, 17));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $w['berkas_sha256_12']);
    }

    // ------------------------------------------------------------------ SAMA

    #[DataProvider('titik')]
    public function test_statistik_indeks_dan_koreksi_tiap_titik_sama_excel(string $kode, int $i): void
    {
        $w = self::w($kode);
        $t = $w['titik'][$i];
        $a = $this->hitung($kode)['titik'][$i];
        $ke = "{$kode} titik ".($i + 1);

        $this->assertSame($i + 1, $a['titik_ke']);
        $this->assertSame((int) self::nilai($t['no_sensor']), $a['no_sensor']);
        $this->assertSamaExcel($t['titik_ukur'], $a['titik_ukur'], "{$ke} set point UUT");
        $this->assertSamaExcel($t['rata_rata_standar'], $a['rata_rata_standar'], "{$ke} rata-rata standar");
        $this->assertSamaExcel($t['stdev_standar'], $a['standar_deviasi_standar'], "{$ke} STDEV standar");
        $this->assertSamaExcel($t['rata_rata_uut'], $a['rata_rata_uut'], "{$ke} rata-rata UUT");
        $this->assertSamaExcel($t['stdev_uut'], $a['standar_deviasi_uut'], "{$ke} STDEV UUT");

        // Index tabel dicocokkan ke RATA-RATA pembacaan standar, bukan ke set point (`P23` master).
        $this->assertSamaExcel($t['index'], $a['index_standar'], "{$ke} index tabel {$t['index']['sel']}");
        $this->assertSamaExcel($t['koreksi_meter'], $a['koreksi_meter_standar'], "{$ke} koreksi meter {$t['koreksi_meter']['sel']}", mutlak: 1e-12);
        $this->assertSamaExcel($t['koreksi_sensor'], $a['koreksi_sensor_standar'], "{$ke} koreksi sensor {$t['koreksi_sensor']['sel']}");
        $this->assertSamaExcel($t['standar_terkoreksi'], $a['standar_terkoreksi'], "{$ke} standar terkoreksi {$t['standar_terkoreksi']['sel']}");

        // Sisi UUT tidak dikoreksi apa pun (`SERTIFIKAT!J20 = 'PERHITUNGAN FC'!J42`); koreksi = standar - UUT.
        $this->assertSamaExcel($t['rata_rata_uut'], $a['uut_terkoreksi'], "{$ke} UUT tanpa koreksi");
        $this->assertSamaHitungUlang($a['standar_terkoreksi'] - $a['rata_rata_uut'], $a['koreksi'], "{$ke} koreksi = standar - UUT");

        if ($kode === 'recorder') {
            // Type K: kolom VLOOKUP meter = 22 + No. Termokopel, jadi kanal CH = No. Termokopel.
            $this->assertSame((int) self::nilai($t['no_sensor']), $a['kanal']);
            $this->assertSame($a['kanal'] + 22, $t['kolom_tabel_meter']);
        } else {
            $this->assertNull($a['kanal']);
        }
    }

    #[DataProvider('titik')]
    public function test_standar_uut_dan_koreksi_sertifikat_sama_excel(string $kode, int $i): void
    {
        $w = self::w($kode);
        $c = $w['cetak']['titik'][$i];
        $t = $w['titik'][$i];
        $a = $this->hitung($kode)['titik'][$i];
        $ke = "{$kode} titik ".($i + 1);

        // `SERTIFIKAT!E` = `'PERHITUNGAN FC'!S`, `J` = `J42`, `L` = `E - J`.
        $this->assertSamaExcel($c['standar'], $a['standar_terkoreksi'], "{$ke} Standard {$c['standar']['sel']}");
        $this->assertSamaExcel($c['uut'], $a['uut_terkoreksi'], "{$ke} UUT {$c['uut']['sel']}");
        $this->assertSamaExcel($c['koreksi'], $a['koreksi'], "{$ke} Correction {$c['koreksi']['sel']}", rel: 1e-11, mutlak: 1e-10);
        $this->assertSamaExcel($t['standar_terkoreksi'], $a['standar_terkoreksi'], "{$ke} S = E");
    }

    /**
     * Teks cetak lewat jalur produksi (`TataLetakSertifikat::formatAngka` dengan format dari `TidsProfile`). Excel
     * `-0.0` (negatif yang membulat ke nol) dibanding tanpa tanda bila fixture menandainya `nol_bertanda_minus`;
     * `TidsProfile::tandaNolDicetak()` bawaan true, jadi pada sampel ini dibandingkan apa adanya.
     */
    #[DataProvider('titik')]
    public function test_angka_cetak_tabel_hasil_sama_sertifikat_excel(string $kode, int $i): void
    {
        $w = self::w($kode);
        $c = $w['cetak']['titik'][$i];
        $a = $this->hitung($kode)['titik'][$i];
        $profil = new TidsProfile;
        $format = $profil->formatKolomSertifikat($this->sesiCetak($kode), $a['titik_ukur']);
        $ke = "{$kode} titik ".($i + 1);

        $this->assertTrue($profil->tandaNolDicetak());

        foreach (['standar' => 'standar_terkoreksi', 'uut' => 'uut_terkoreksi', 'koreksi' => 'koreksi'] as $kolom => $kunci) {
            $this->assertSame($c[$kolom]['format'], $format[$kolom] ?? null, "{$ke} {$kolom}: format sel {$c[$kolom]['sel']}");
            $this->assertFalse($c[$kolom]['nol_bertanda_minus'], "{$ke} {$kolom}: tanpa selisih tanda nol pada sampel");

            $teksApp = self::keTitik(TataLetakSertifikat::formatAngka($a[$kunci], $format[$kolom], $profil->tandaNolDicetak()));

            $this->assertSame($c[$kolom]['teks'], $teksApp, "{$ke} {$kolom}: teks cetak vs {$c[$kolom]['sel']} ({$c[$kolom]['nilai']})");
        }
    }

    #[DataProvider('sesi')]
    public function test_stdev_terbesar_index_tertinggi_dan_set_point_tertinggi_sama_excel(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);

        $this->assertSamaExcel($w['stdev_maks'], $r['standar_deviasi_maks'], "{$kode} STDEV standar terbesar {$w['stdev_maks']['sel']}");
        $this->assertSamaExcel($w['index_maks'], $r['index_maks'], "{$kode} index tertinggi {$w['index_maks']['sel']}");
        $this->assertSamaExcel($w['set_point_maks'], $r['set_point_maks'], "{$kode} set point tertinggi {$w['set_point_maks']['sel']}");
        $this->assertSamaExcel($w['titik_es']['selisih'], $r['rentang_titik_es'], "{$kode} rentang titik es {$w['titik_es']['selisih']['sel']}");

        // Baris STDEV terbesar: STDEV UUT (`K42`..) dihitung tetapi tidak dipakai budget.
        $stdevUut = max(array_map(static fn (array $t): float => self::nilai($t['stdev_uut']), $w['titik']));
        $this->assertSamaHitungUlang($stdevUut, $r['standar_deviasi_maks_uut'], "{$kode} STDEV UUT terbesar (tidak dipakai)");

        $baris = null;

        foreach ($w['titik'] as $t) {
            if (abs(self::nilai($t['stdev_standar']) - self::nilai($w['stdev_maks'])) < 1e-12) {
                $baris = (int) self::nilai($t['no_sensor']);
                break;
            }
        }

        $this->assertSame($w['no_sensor_baris_stdev_maks'], $baris, "{$kode} baris STDEV terbesar milik sensor No. {$baris}");
    }

    /** Baris yang aplikasi dan master SAMA: ui, ci, vi (keduanya tidak dibulatkan). */
    #[DataProvider('sesi')]
    public function test_baris_budget_yang_sama_dengan_master(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $master = self::budgetMaster($w);
        $app = self::budgetApp($r);
        $kecuali = $kode === 'recorder' ? self::BARIS_SELISIH_RECORDER : [];
        $dibandingkan = 0;

        $this->assertSame(array_keys($master), array_keys($app), "{$kode} urutan dan nama 12 baris budget");

        foreach ($master as $kunci => $m) {
            if (in_array($kunci, $kecuali, true)) {
                continue;
            }

            $dibandingkan++;
            $this->assertTrue($app[$kunci]['disertakan'], "{$kode} {$kunci} disertakan");
            $this->assertSamaExcel($m['ui'], $app[$kunci]['u'], "{$kode} {$kunci} ui {$m['ui']['sel']}");
            $this->assertSamaExcel($m['ci'], $app[$kunci]['ci'], "{$kode} {$kunci} ci {$m['ci']['sel']}");
            $this->assertSamaExcel($m['vi'], (float) $app[$kunci]['vi'], "{$kode} {$kunci} vi {$m['vi']['sel']}");
        }

        $this->assertSame($kode === 'recorder' ? 10 : 12, $dibandingkan);

        // Type A: STDEV standar terbesar ÷ akar jumlah ulangan (5), derajat bebas 4 (`S30 = Q30 - 1`).
        $this->assertSamaExcel($master['keterulangan_pembacaan']['nilai'], $r['standar_deviasi_maks'], "{$kode} N30 = M23");
        $this->assertSamaExcel($master['keterulangan_pembacaan']['pembagi'], 5.0, "{$kode} Q30");
    }

    /**
     * Rantai agregasi: ganti HANYA baris yang sengaja berbeda dengan nilai master (dan keluarkan baris yang master tidak
     * jumlahkan), maka uc dan v_eff aplikasi = master, dan k master = polinomial atas v_eff itu.
     */
    #[DataProvider('sesi')]
    public function test_agregasi_aplikasi_dengan_baris_master_sama_uc_veff_dan_k_master(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $master = self::budgetMaster($w);
        $b = $w['budget'];

        if ($kode === 'recorder') {
            $ganti = array_map(static fn (string $k): float => self::nilai($master[$k]['ui']), self::BARIS_SELISIH_RECORDER);
            $agg = self::agregasi($r, array_combine(self::BARIS_SELISIH_RECORDER, $ganti));
        } else {
            $agg = self::agregasi($r, [], self::TIGA_TERAKHIR);
        }

        $this->assertSamaExcel($b['uc'], $agg['ketidakpastian_gabungan'], "{$kode} uc {$b['uc']['sel']}");
        $this->assertSamaExcel($b['veff'], $agg['derajat_kebebasan_efektif'], "{$kode} v_eff {$b['veff']['sel']}");

        // Sisi master sendiri: jumlah kuadrat, polinomial k, U = k x uc, dan lantai CMC.
        $this->assertSamaExcel($b['uc'], sqrt(self::nilai($b['jumlah_kuadrat'])), "{$kode} uc = akar jumlah kuadrat");
        $this->assertSamaExcel($b['k'], self::kMaster(self::nilai($b['veff'])), "{$kode} k master = polinomial(v_eff)", rel: 1e-9, mutlak: 1e-9);
        $this->assertUSamaExcel($b['u'], self::nilai($b['k']) * self::nilai($b['uc']), "{$kode} U master = k x uc");
        $this->assertSamaExcel($b['dilaporkan'], max(self::nilai($b['u']), self::nilai($b['cmc'])), "{$kode} U dilaporkan = MAX(U, CMC)");
    }

    #[DataProvider('sesi')]
    public function test_tabel_standar_aplikasi_sama_sel_workbook(string $kode): void
    {
        $w = self::w($kode);
        $tabel = new TabelStandarTids;
        $keluarga = $w['keluarga'];
        $tipe = self::tipeApp($w);
        $terisi = ['meter_koreksi' => 0, 'meter_u95' => 0, 'sensor_koreksi' => 0, 'sensor_u95' => 0];
        $kosong = ['meter_koreksi' => [], 'meter_u95' => [], 'sensor_koreksi' => [], 'sensor_u95' => []];

        foreach ($w['tabel']['kanal'] as $k) {
            $no = $k['no_sensor'];
            $kanal = $keluarga === 'recorder' ? $tabel->kanalRecorder($tipe, $no) : null;

            if ($keluarga === 'recorder') {
                $this->assertNotNull($kanal, "No. {$no} menunjuk kanal recorder");
            }

            $baca = [
                'meter_koreksi' => static fn (float $x): ?float => $tabel->koreksiMeter($keluarga, $tipe, $x, $kanal),
                'meter_u95' => static fn (float $x): ?float => $tabel->u95Meter($keluarga, $tipe, $x, $kanal),
                'sensor_koreksi' => static fn (float $x): ?float => $tabel->koreksiSensor($keluarga, $tipe, $no, $x),
                'sensor_u95' => static fn (float $x): ?float => $tabel->u95Sensor($keluarga, $tipe, $no, $x),
            ];

            foreach ($baca as $bagian => $fungsi) {
                foreach ($k[$bagian]['baris'] as $b) {
                    $titik = self::nilai($b['titik']);
                    $app = $fungsi($titik);
                    $ke = "{$kode} No. {$no} {$bagian} titik {$titik}";

                    if ($b['nilai']['nilai'] === null) {
                        // Sel kosong atau `#REF!` di master: aplikasi tidak punya nilainya, jadi titiknya ditahan.
                        $kosong[$bagian][] = $titik;
                        $this->assertNull($app, "{$ke}: sel {$b['nilai']['sel']} kosong/galat di master");

                        continue;
                    }

                    $terisi[$bagian]++;
                    $this->assertNotNull($app, "{$ke}: aplikasi punya {$b['nilai']['sel']}");
                    $this->assertSamaExcel($b['nilai'], $app, "{$ke} {$b['nilai']['sel']}");
                }
            }
        }

        if ($kode === 'recorder') {
            // 4 kanal; meter 16 titik terisi (1200 kosong di master dan tidak ada di daftar index), sensor 8 titik (0..400).
            $this->assertSame(['meter_koreksi' => 64, 'meter_u95' => 64, 'sensor_koreksi' => 32, 'sensor_u95' => 32], $terisi);
            $this->assertSame([1200.0], array_unique($kosong['meter_koreksi']));
        } else {
            // 1 kanal; meter 13 titik (-100..800), sensor 7 titik (-20..200); 300 dan 400 `#REF!` di master.
            $this->assertSame(['meter_koreksi' => 13, 'meter_u95' => 13, 'sensor_koreksi' => 7, 'sensor_u95' => 7], $terisi);
            $this->assertSame([300.0, 400.0, 500.0, 600.0, 700.0, 800.0, 900.0, 1000.0], $kosong['sensor_koreksi']);
        }
    }

    #[DataProvider('sesi')]
    public function test_drift_meter_dan_sensor_di_tabel_aplikasi_sama_sel_workbook(string $kode): void
    {
        $w = self::w($kode);
        $tabel = new TabelStandarTids;
        $tipe = self::tipeApp($w);

        $this->assertSamaExcel($w['tabel']['drift_meter_tabel'], $tabel->driftMeter($w['keluarga'], $tipe), "{$kode} drift meter {$w['tabel']['drift_meter_tabel']['sel']}");
        $this->assertSamaExcel($w['tabel']['drift_sensor_tabel'], $tabel->driftSensor($w['keluarga'], $tipe), "{$kode} drift sensor {$w['tabel']['drift_sensor_tabel']['sel']}");

        // Drift SENSOR di budget SAMA di kedua workbook; drift METER hanya di Yokogawa (D3 untuk recorder).
        $m = self::budgetMaster($w);
        $app = self::budgetApp($this->hitung($kode));

        $this->assertSamaExcel($m['drift_sensor']['sumber_nilai'], $tabel->driftSensor($w['keluarga'], $tipe), "{$kode} N28 dari sel drift sensor");
        $this->assertSamaExcel($m['drift_sensor']['ui'], $app['drift_sensor']['u'], "{$kode} drift sensor ui");

        if ($kode === 'yokogawa') {
            $this->assertSamaExcel($m['drift_standar']['sumber_nilai'], $tabel->driftMeter($w['keluarga'], $tipe), 'yokogawa N27 dari sel drift meter');
        }
    }

    #[DataProvider('sesi')]
    public function test_dryblock_aplikasi_sama_sel_workbook(string $kode): void
    {
        $w = self::w($kode);
        $m = self::budgetMaster($w);
        $blok = (new TabelStandarTids)->dryblock($w['dryblock']['nilai']);

        $this->assertNotNull($blok);
        $this->assertSamaExcel($m['stabilitas_media']['sumber_nilai'], $blok['stabilitas'], "{$kode} stabilitas {$m['stabilitas_media']['sumber_nilai']['sel']}");
        $this->assertSamaExcel($m['keseragaman_media']['sumber_nilai'], $blok['keseragaman'], "{$kode} keseragaman {$m['keseragaman_media']['sumber_nilai']['sel']}");
    }

    /** Pita CMC yang tercetak di kedua master (`DATABASE!S5:S7`), dan pita yang dipilih set point tertinggi. */
    #[DataProvider('sesi')]
    public function test_pita_cmc_master_sama_tabel_aplikasi_dan_pita_terpilih_sama(string $kode): void
    {
        $w = self::w($kode);
        $pita = (new TabelStandarTids)->cmcMaster();
        $sel = $w['budget']['pita_cmc_sel'];

        $this->assertCount(3, $pita);

        foreach (['rendah' => 0, 'tengah' => 1, 'tinggi' => 2] as $nama => $urut) {
            $this->assertSamaExcel($sel[$nama], $pita[$urut]['u95'], "{$kode} pita {$nama} {$sel[$nama]['sel']}");
        }

        // Pita pertama yang batas atasnya >= set point tertinggi (aturan aplikasi; master: <=150, 151<..<=400, 401<..<=600).
        $setPoint = self::nilai($w['set_point_maks']);
        $terpilih = null;

        foreach ($pita as $urut => $p) {
            if ($setPoint <= $p['maks']) {
                $terpilih = array_keys(['rendah' => 0, 'tengah' => 1, 'tinggi' => 2])[$urut];
                break;
            }
        }

        $this->assertSame($w['budget']['pita_cmc'], $terpilih, "{$kode} pita CMC untuk set point {$setPoint}");
        $this->assertSamaExcel($w['budget']['cmc'], $sel[$terpilih]['nilai'], "{$kode} AC41 = {$sel[$terpilih]['sel']}");
    }

    #[DataProvider('sesi')]
    public function test_k_tercetak_sama_excel_karena_nol_desimal(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $profil = new TidsProfile;

        $this->assertSame(self::desimal($w['cetak']['k']['format']), $profil->desimalFaktorCakupan(), "format sel {$w['cetak']['k']['sel']}");
        $this->assertSame(
            $w['cetak']['k']['teks'],
            self::cetakDesimal($r['faktor_cakupan_k'], $profil->desimalFaktorCakupan()),
            "k tercetak vs {$w['cetak']['k']['sel']}",
        );
    }

    #[DataProvider('sesi')]
    public function test_format_u95_tercetak_sama_sel_workbook(string $kode): void
    {
        $w = self::w($kode);

        $this->assertSame(self::desimal($w['cetak']['u95']['format']), (new TidsProfile)->desimalU95(), "format sel {$w['cetak']['u95']['sel']}");
        $this->assertSame(
            $w['cetak']['u95']['teks'],
            self::cetakDesimal(self::nilai($w['cetak']['u95']), (new TidsProfile)->desimalU95()),
            'teks master = format satu desimal atas nilai master',
        );
    }

    // ------------------------------------------------------------------ SELISIH diputuskan lab 16 Sep 2026 (D2, D3, D4)

    /**
     * D2. Master Recorder `O25` = literal 0,14; tabel U95 termokopel di workbook yang SAMA berbunyi 0,44 (Type K). Lab
     * memutuskan 16 Sep 2026: dari tabel. Arahnya menaikkan U.
     */
    public function test_d2_recorder_u95_sensor_master_literal_aplikasi_tabel(): void
    {
        $w = self::w('recorder');
        $r = $this->hitung('recorder');
        $m = self::budgetMaster($w)['ketidakpastian_sensor'];
        $app = self::budgetApp($r)['ketidakpastian_sensor'];
        $tabel = new TabelStandarTids;

        // Master: literal (tanpa sel sumber), 0,14 / 2.
        $this->assertNull($m['sumber_nilai'], 'O25 literal, bukan rujukan sel');
        $this->assertEqualsWithDelta(TidsCalculator::U95_SENSOR_RECORDER_TETAP, self::nilai($m['nilai']), 1e-12);
        $this->assertSamaExcel($m['ui'], self::nilai($m['nilai']) / 2.0, 'ui master = 0,14 / 2');

        // Tabel di workbook yang sama, sensor yang dipakai (No. 3), index tertinggi: 0,44 (bukan 0,14).
        $no = $w['no_sensor_baris_stdev_maks'];
        $sel = null;

        foreach ($w['tabel']['kanal'] as $k) {
            if ($k['no_sensor'] === $no) {
                foreach ($k['sensor_u95']['baris'] as $b) {
                    if (abs(self::nilai($b['titik']) - self::nilai($w['index_maks'])) < 1e-9) {
                        $sel = $b['nilai'];
                    }
                }
            }
        }

        $this->assertNotNull($sel);
        $this->assertEqualsWithDelta(0.44, self::nilai($sel), 1e-12);

        // Aplikasi: dari tabel itu, ÷2.
        $this->assertSamaExcel($sel, $app['u'] * 2.0, "u95 sensor aplikasi = {$sel['sel']}");
        $this->assertSamaHitungUlang($tabel->u95Sensor('recorder', 'Type K', $no, self::nilai($w['index_maks'])) / 2.0, $app['u'], 'ui aplikasi = tabel / 2');
        $this->assertGreaterThan(self::nilai($m['ui']), $app['u'], 'aplikasi lebih besar dari master');
    }

    /**
     * D3. Master Recorder `N27` = `Standar_Recorder!AM9` = -0,2 (sel di tabel KOREKSI; setengah-lebar negatif);
     * `Tabel_Drift_Recorder` berbunyi 0,5 (Type K). Lab memutuskan 16 Sep 2026: dari `Tabel_Drift_Recorder`.
     */
    public function test_d3_recorder_drift_meter_master_sel_koreksi_aplikasi_tabel_drift(): void
    {
        $w = self::w('recorder');
        $r = $this->hitung('recorder');
        $m = self::budgetMaster($w)['drift_standar'];
        $app = self::budgetApp($r)['drift_standar'];

        $this->assertSame('Standar_Recorder!AM9', $m['sumber_nilai']['sel']);
        $this->assertEqualsWithDelta(TidsCalculator::DRIFT_METER_RECORDER_TETAP, self::nilai($m['sumber_nilai']), 1e-12);
        $this->assertLessThan(0.0, self::nilai($m['ui']), 'master: ketidakpastian negatif');
        $this->assertSamaExcel($m['ui'], self::nilai($m['nilai']) / sqrt(3.0), 'ui master = -0,2 / √3');

        // Tabel drift di workbook yang sama (`AU9`, Type K) = 0,5; aplikasi memakainya.
        $this->assertEqualsWithDelta(0.5, self::nilai($w['tabel']['drift_meter_tabel']), 1e-12);
        $this->assertSamaHitungUlang(self::nilai($w['tabel']['drift_meter_tabel']) / sqrt(3.0), $app['u'], 'ui aplikasi = Tabel_Drift_Recorder / √3');
        $this->assertGreaterThan(0.0, $app['u']);
    }

    /**
     * D2 + D3 bersama pada sampel Recorder: dengan KEDUA baris diganti nilai master, uc dan v_eff aplikasi = master
     * (test agregasi). Dengan nilai aplikasi, U lebih besar dan angka CETAK berubah (1,6 master, 1,7 aplikasi).
     */
    public function test_d2_d3_dampak_recorder_u95_aplikasi_lebih_besar_dan_angka_cetak_berubah(): void
    {
        $w = self::w('recorder');
        $r = $this->hitung('recorder');
        $master = self::budgetMaster($w);
        $profil = new TidsProfile;
        $desimal = $profil->desimalU95();

        $this->assertSame('1.6', $w['cetak']['u95']['teks']);
        $this->assertSame('hitung', $r['sumber_u95'], 'U hitung di atas CMC, lantai CMC tidak aktif');

        // Selisih nyata, bukan galat pembulatan.
        $this->assertGreaterThan(self::nilai($w['budget']['u']) + 0.05, $r['ketidakpastian_diperluas']);
        $this->assertGreaterThan(self::nilai($w['budget']['uc']), $r['ketidakpastian_gabungan']);

        // Penyebabnya SEPENUHNYA D2 dan D3: ganti keduanya, uc aplikasi = master.
        $ganti = self::agregasi($r, [
            'ketidakpastian_sensor' => self::nilai($master['ketidakpastian_sensor']['ui']),
            'drift_standar' => self::nilai($master['drift_standar']['ui']),
        ]);
        $this->assertSamaExcel($w['budget']['uc'], $ganti['ketidakpastian_gabungan'], 'uc dengan D2 dan D3 diganti master');

        // Angka cetak aplikasi sesuai U-nya sendiri, dan berbeda dari yang tercetak di master.
        $cetakApp = self::cetakDesimal($r['u95_sertifikat'], $desimal);
        $this->assertSame(self::cetakDesimal($r['ketidakpastian_diperluas'], $desimal), $cetakApp);
        $this->assertNotSame($w['cetak']['u95']['teks'], $cetakApp, 'angka cetak U95 recorder berbeda dari master');
        $this->assertSame('1.7', $cetakApp);
        $this->assertEqualsWithDelta(1.7494, $r['ketidakpastian_diperluas'], 5e-5);

        // Catatan audit sesi mencatat penyimpangan master (AGENTS.md, Olah data butir 4).
        $kode = array_column($r['catatan_audit'], 'kode');
        $this->assertContains('tids_recorder_sel_tetap', $kode);
        $this->assertContains('tids_recorder_standard_used_bergeser', $kode);
    }

    /**
     * D4. Master Yokogawa `AC36 = SUM(AC24:AD32)`: 9 dari 12 baris (Self Heating, Interpolasi, Drift UUT dihitung dan
     * ditampilkan tetapi tidak dijumlah); workbook Recorder untuk alat yang sama menjumlah ke-12. Lab memutuskan
     * 16 Sep 2026: dua belas dijumlah.
     */
    public function test_d4_yokogawa_master_sembilan_baris_aplikasi_dua_belas(): void
    {
        $w = self::w('yokogawa');
        $r = $this->hitung('yokogawa');
        $master = self::budgetMaster($w);
        $app = self::budgetApp($r);

        foreach (self::TIGA_TERAKHIR as $kunci) {
            $this->assertFalse($master[$kunci]['masuk_jumlah_master'], "master: {$kunci} tidak dijumlah");
            $this->assertTrue($app[$kunci]['disertakan'], "aplikasi: {$kunci} dijumlah");
        }

        foreach (self::SEMBILAN_BARIS as $kunci) {
            $this->assertTrue($master[$kunci]['masuk_jumlah_master'], "master: {$kunci} dijumlah");
        }

        // Jumlah kuadrat: aplikasi = master + tiga baris, dihitung dari sel master.
        $tiga = 0.0;

        foreach (self::TIGA_TERAKHIR as $kunci) {
            $tiga += self::nilai($master[$kunci]['kuadrat']);
        }

        $aplikasi = 0.0;

        foreach ($r['budget'] as $b) {
            $aplikasi += ($b['u'] * $b['ci']) ** 2;
        }

        $this->assertGreaterThan(0.0, $tiga);
        $this->assertSamaHitungUlang(self::nilai($w['budget']['jumlah_kuadrat']) + $tiga, $aplikasi, 'jumlah kuadrat aplikasi = master + 3 baris');

        // Tanpa ketiga baris itu uc dan v_eff aplikasi = master; dengan ketiganya uc lebih besar.
        $tanpa = self::agregasi($r, [], self::TIGA_TERAKHIR);
        $this->assertSamaExcel($w['budget']['uc'], $tanpa['ketidakpastian_gabungan'], 'uc tanpa 3 baris');
        $this->assertGreaterThan(self::nilai($w['budget']['uc']), $r['ketidakpastian_gabungan']);
        $this->assertGreaterThan(self::nilai($w['budget']['u']), $r['ketidakpastian_diperluas']);

        // Dampak cetak pada sampel: nol (master 1,0674 dan aplikasi sama-sama tercetak `1.1`).
        $profil = new TidsProfile;
        $this->assertSame('1.1', $w['cetak']['u95']['teks']);
        $this->assertSame('hitung', $r['sumber_u95']);
        $this->assertSame($w['cetak']['u95']['teks'], self::cetakDesimal($r['u95_sertifikat'], $profil->desimalU95()), 'U95 tercetak sama pada sampel');

        $this->assertContains('tids_tiga_komponen_dijumlah', array_column($r['catatan_audit'], 'kode'));
    }

    // ------------------------------------------------------------------ menunggu TM (D1, k)

    /**
     * D1. Master Recorder `O24 = Standar_Recorder!T30` (0,83: Type N CH17, 0 °C), dipakai untuk SEMUA tipe sensor dan
     * kanal; tabel U95 recorder Type K di workbook yang sama berbunyi 0,67. Aplikasi MENIRU (sel tetap); membetulkannya
     * MENURUNKAN U, jadi menurut aturan proyek menunggu tanda tangan Manajer Teknis (`docs/permintaan-user-7.md`, bagian "SENGAJA belum dikerjakan").
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_d1_recorder_u95_meter_ditiru_sel_tetap_tabel_type_k_berbeda(): void
    {
        $w = self::w('recorder');
        $r = $this->hitung('recorder');
        $m = self::budgetMaster($w)['ketidakpastian_standar'];
        $app = self::budgetApp($r)['ketidakpastian_standar'];
        $tabel = new TabelStandarTids;

        $this->assertSame('Standar_Recorder!T30', $m['sumber_nilai']['sel']);
        $this->assertSamaExcel($m['sumber_nilai'], $tabel->budgetTetap('recorder/u95_meter'), 'T30 = data acuan aplikasi');
        $this->assertSamaExcel($m['ui'], $app['u'], 'ui meter = master (ditiru)');
        $this->assertSamaExcel($m['ui'], 0.83 / 2.0, 'ui = 0,83 / 2');

        // Tabelnya sendiri 0,67 di tiap kanal Type K, jadi sel tetap itu BUKAN bacaan tabel.
        foreach ($w['tabel']['kanal'] as $k) {
            foreach ($k['meter_u95']['baris'] as $b) {
                $this->assertEqualsWithDelta(0.67, self::nilai($b['nilai']), 1e-12, "No. {$k['no_sensor']} {$b['nilai']['sel']}");
            }

            $this->assertEqualsWithDelta(0.67, $tabel->u95Meter('recorder', 'Type K', 200.0, $k['no_sensor']), 1e-12);
        }

        // Dampak: dengan 0,67 komponen ini turun dari 0,415 ke 0,335 (ui).
        $this->assertGreaterThan(0.67 / 2.0, $app['u']);
    }

    /**
     * k master = polinomial atas v_eff pecahan (`AC39`), aplikasi = kuantil t-Student eksak atas v_eff yang sama
     * ([TidsCalculator::FLOOR_V_EFF] = false). Selisih pada v_eff master di atas toleransi TINV (1e-9) tetapi jauh di
     * bawah presisi cetak: k tercetak `0` desimal (`2`) sama.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sesi')]
    public function test_k_master_polinomial_aplikasi_kuantil_eksak_cetak_sama(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $veffMaster = self::nilai($w['budget']['veff']);
        $kuantil = (new StudentTDistribution)->quantile(0.975, max(1.0, $veffMaster));

        $this->assertFalse(TidsCalculator::FLOOR_V_EFF);
        $this->assertSamaHitungUlang(
            (new StudentTDistribution)->quantile(0.975, max(1.0, $r['derajat_kebebasan_efektif'])),
            $r['faktor_cakupan_k'],
            "{$kode} k aplikasi = kuantil eksak",
        );
        $this->assertSamaHitungUlang($r['faktor_cakupan_k'] * $r['ketidakpastian_gabungan'], $r['ketidakpastian_diperluas'], "{$kode} U aplikasi = k x uc");

        $gap = abs(self::kMaster($veffMaster) - $kuantil);
        $this->assertGreaterThan(1e-9, $gap, "{$kode}: selisih k nyata, di atas toleransi TINV");
        $this->assertLessThan(1e-3, $gap, "{$kode}: selisih k terbatas");

        $this->assertSame('2', $w['cetak']['k']['teks']);
        $this->assertSame('2', self::cetakDesimal($r['faktor_cakupan_k'], (new TidsProfile)->desimalFaktorCakupan()));
    }

    // ------------------------------------------------------------------ saklar parameter_metode (8 Des 2026)

    /**
     * Pilihan master D2 + D3 + k polinomial: uc, v_eff, k, dan U Recorder = sel master (bawaan produksi tidak berubah;
     * dijaga seluruh tes di atas yang berjalan tanpa penetapan).
     */
    public function test_saklar_master_recorder_d2_d3_dan_k_polinomial_sama_excel_penuh(): void
    {
        $w = self::w('recorder');
        $r = $this->hitungDenganSaklar('recorder', [
            TidsCalculator::PARAMETER_U95_SENSOR_RECORDER => 'literal_master',
            TidsCalculator::PARAMETER_DRIFT_METER_RECORDER => 'sel_koreksi_master',
            FaktorCakupanSuhu::PARAMETER => 'polinomial_master',
        ]);

        $this->assertSamaExcel($w['budget']['uc'], $r['ketidakpastian_gabungan'], 'uc recorder saklar master');
        $this->assertSamaExcel($w['budget']['veff'], $r['derajat_kebebasan_efektif'], 'v_eff recorder saklar master');
        $this->assertKSamaExcel($w['budget']['k'], $r['faktor_cakupan_k'], 'k recorder saklar master (polinomial)');
        $this->assertUSamaExcel($w['budget']['u'], $r['ketidakpastian_diperluas'], 'U recorder saklar master');
        $this->assertSame($w['cetak']['u95']['teks'], self::cetakDesimal($r['u95_sertifikat'], (new TidsProfile)->desimalU95()), 'U95 tercetak = master (1.6)');
        $this->assertNotContains('tids_recorder_sel_tetap', array_column($r['catatan_audit'], 'kode'), 'catatan sel tetap tidak diterbitkan bila master dipilih');
    }

    /** Pilihan master D4 + k polinomial: uc, v_eff, k, dan U Yokogawa (sembilan baris) = sel master. */
    public function test_saklar_master_yokogawa_d4_dan_k_polinomial_sama_excel_penuh(): void
    {
        $w = self::w('yokogawa');
        $r = $this->hitungDenganSaklar('yokogawa', [
            TidsCalculator::PARAMETER_TIGA_KOMPONEN => 'tidak_dijumlah_master',
            FaktorCakupanSuhu::PARAMETER => 'polinomial_master',
        ]);

        $this->assertSamaExcel($w['budget']['uc'], $r['ketidakpastian_gabungan'], 'uc yokogawa saklar master');
        $this->assertSamaExcel($w['budget']['veff'], $r['derajat_kebebasan_efektif'], 'v_eff yokogawa saklar master');
        $this->assertKSamaExcel($w['budget']['k'], $r['faktor_cakupan_k'], 'k yokogawa saklar master (polinomial)');
        $this->assertUSamaExcel($w['budget']['u'], $r['ketidakpastian_diperluas'], 'U yokogawa saklar master');
        $this->assertNotContains('tids_tiga_komponen_dijumlah', array_column($r['catatan_audit'], 'kode'));
    }

    /** D1 pilihan non-master `tabel_per_tipe`: ui meter = tabel U95 recorder Type K (0,67) / 2, bukan sel tetap 0,83 / 2. */
    public function test_saklar_d1_tabel_per_tipe_memakai_tabel_u95_recorder(): void
    {
        $r = $this->hitungDenganSaklar('recorder', [TidsCalculator::PARAMETER_U95_METER_RECORDER => 'tabel_per_tipe']);

        $this->assertEqualsWithDelta(0.67 / 2.0, self::budgetApp($r)['ketidakpastian_standar']['u'], 1e-12);
    }

    // ------------------------------------------------------------------ CATATAN (perilaku master, bukti dari sel atau angka rekaan)

    /**
     * Lantai CMC: U dilaporkan = MAX(U, CMC). Pada kedua sampel U hitung di atas CMC, jadi lantai tidak aktif. Dengan
     * CMC rekaan di atas U, aplikasi melaporkan CMC dan menandai `sumber_u95` (aturan master `AC42 = MAX(AC40:AI41)`).
     */
    #[DataProvider('sesi')]
    public function test_lantai_cmc_tidak_aktif_pada_sampel_dan_aktif_untuk_cmc_rekaan(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);

        $this->assertGreaterThan(self::nilai($w['budget']['cmc']), self::nilai($w['budget']['u']), "{$kode} master: U di atas CMC");
        $this->assertSame('hitung', $r['sumber_u95']);
        $this->assertSamaHitungUlang($r['ketidakpastian_diperluas'], $r['u95_sertifikat'], "{$kode} U95 = U hitung");

        // CMC rekaan 10 °C (HIPOTETIS).
        $titik = [];

        foreach ($w['titik'] as $t) {
            $titik[] = [
                'titik_ke' => $t['titik_ke'],
                'titik_ukur' => self::nilai($t['titik_ukur']),
                'no_sensor' => (int) self::nilai($t['no_sensor']),
                'standar' => array_map('floatval', $t['pembacaan_standar']['nilai']),
                'uut' => array_map('floatval', $t['pembacaan_uut']['nilai']),
            ];
        }

        $spek = [
            'keluarga_standar' => $w['keluarga'],
            'tipe_sensor' => self::tipeApp($w),
            'dryblock' => $w['dryblock']['nilai'],
            'resolusi' => self::nilai($w['resolusi']),
            'cmc' => 10.0,
            'titik_es' => [self::nilai($w['titik_es']['awal']), self::nilai($w['titik_es']['akhir'])],
        ];
        $tinggi = (new TidsCalculator)->hitungSesi($titik, $spek);

        $this->assertSame('cmc', $tinggi['sumber_u95']);
        $this->assertSamaHitungUlang(10.0, $tinggi['u95_sertifikat'], 'U95 = CMC rekaan');
        $this->assertContains('lantai_cmc', array_column($tinggi['catatan_audit'], 'kode'));
    }

    /**
     * Inhomogenitas Yokogawa: master `0,25% x MAX('INPUT DATA'!L33:L34) / 2`, dua sel set point pertama saja; aplikasi
     * memakai set point tertinggi seluruh sesi. Pada sampel (dua titik) keduanya 35 °C. HIPOTETIS: titik ketiga 100 °C:
     * master tetap 35, aplikasi 100, jadi komponen aplikasi lebih besar (arah konservatif, lab T2).
     */
    public function test_yokogawa_inhomogenitas_master_dua_set_point_pertama_aplikasi_tertinggi_hipotetis(): void
    {
        $w = self::w('yokogawa');
        $master = self::budgetMaster($w)['inhomogenitas_termokopel'];
        $l = $w['inhomogenitas_kalibrator'];

        $this->assertSame(['INPUT DATA!L33', 'INPUT DATA!L34'], $l['sel_titik']);
        $this->assertSame([0.0, 35.0], $l['nilai_titik']);
        $this->assertSamaExcel($master['nilai'], 0.0025 * max($l['nilai_titik']) / 2.0, 'N26 = 0,25% x MAX(L33:L34) / 2');

        // Sampel: sama.
        $this->assertSamaExcel($master['ui'], self::budgetApp($this->hitung('yokogawa'))['inhomogenitas_termokopel']['u'], 'ui sampel sama');

        // Hipotetis: titik ketiga 100 °C (sensor No. 17, pembacaan rekaan di dekat 100).
        $titik = $this->titikFixture('yokogawa');
        $titik[] = [
            'titik_ke' => 3,
            'titik_ukur' => 100.0,
            'no_sensor' => 17,
            'standar' => [99.9, 100.0, 100.1, 100.0, 99.9],
            'uut' => [100.0, 100.0, 100.0, 100.0, 100.0],
        ];
        $r = $this->hitung('yokogawa', $titik);

        $this->assertCount(3, $r['titik'], 'titik rekaan dihitung');
        $this->assertSamaHitungUlang(100.0, $r['set_point_maks'], 'set point tertinggi 100');

        $aplikasi = self::budgetApp($r)['inhomogenitas_termokopel']['u'];
        $masterUi = self::nilai($master['ui']);

        $this->assertSamaHitungUlang(0.0025 * 100.0 / 2.0 / sqrt(3.0), $aplikasi, 'aplikasi: 100 °C');
        $this->assertSamaHitungUlang(0.0025 * 35.0 / 2.0 / sqrt(3.0), $masterUi, 'master: 35 °C');
        $this->assertGreaterThan($masterUi, $aplikasi);
    }

    /**
     * `#REF!` di sel master: tabel koreksi dan U95 sensor PRT No. 17 pada 300 dan 400 °C. Master memulangkan galat ke
     * seluruh rantai; aplikasi tidak punya nilainya dan MENAHAN titiknya dengan alasan yang terbaca (tidak dianggap nol).
     */
    public function test_yokogawa_titik_300_dan_400_ref_galat_di_master_ditahan_aplikasi(): void
    {
        $w = self::w('yokogawa');
        $galat = [];

        foreach ($w['tabel']['kanal'][0]['sensor_koreksi']['baris'] as $b) {
            if ($b['nilai']['galat'] !== null) {
                $galat[self::nilai($b['titik'])] = $b['nilai']['galat'];
            }
        }

        $this->assertSame([300.0 => '#REF!', 400.0 => '#REF!'], $galat);

        foreach ([300.0, 400.0] as $x) {
            $r = $this->hitung('yokogawa', [[
                'titik_ke' => 1,
                'titik_ukur' => $x,
                'no_sensor' => 17,
                'standar' => [$x, $x, $x, $x, $x],
                'uut' => [$x, $x, $x, $x, $x],
            ]]);

            $this->assertSame([], $r['titik'], "{$x} °C: tidak ada titik terhitung");
            $this->assertCount(1, $r['belum_dihitung']);
            $this->assertSame(1, $r['belum_dihitung'][0]['titik_ke']);
            $this->assertStringContainsString('ditahan', $r['belum_dihitung'][0]['alasan']);
        }
    }

    /**
     * VLOOKUP U95 sensor Yokogawa tanpa argumen keempat (terdekat ke bawah); aplikasi mencocokkan TEPAT. Pada sampel
     * titik yang terpilih master sama dengan index (25), jadi hasilnya sama.
     */
    public function test_yokogawa_u95_sensor_vlookup_terdekat_ke_bawah_sama_dengan_pencocokan_tepat_pada_sampel(): void
    {
        $w = self::w('yokogawa');
        $m = self::budgetMaster($w)['ketidakpastian_sensor'];

        $this->assertSame('STANDAR KALIBRATOR!C87', $m['sumber_nilai']);
        $this->assertEqualsWithDelta(self::nilai($w['index_maks']), $m['titik_tabel_terpilih'], 1e-12);
        $this->assertSamaExcel($m['nilai'], (new TabelStandarTids)->u95Sensor('yokogawa', 'RTD', 17, self::nilai($w['index_maks'])), 'C87 = tabel aplikasi');
    }

    /** Daya baca UUT = resolusi / 2 / √3; drift UUT = ½ x selisih uji titik es / √3 (tidak ikut dijumlah master Yokogawa). */
    #[DataProvider('sesi')]
    public function test_daya_baca_dan_drift_uut_dari_resolusi_dan_titik_es(string $kode): void
    {
        $w = self::w($kode);
        $m = self::budgetMaster($w);
        $app = self::budgetApp($this->hitung($kode));

        $this->assertSamaExcel($m['daya_baca_uut']['nilai'], self::nilai($w['resolusi']) / 2.0, "{$kode} N29 = resolusi / 2");
        $this->assertSamaExcel($m['drift_uut']['nilai'], 0.5 * self::nilai($w['titik_es']['selisih']), "{$kode} O35 = selisih titik es / 2");
        $this->assertSamaExcel($m['drift_uut']['ui'], $app['drift_uut']['u'], "{$kode} ui drift UUT");
    }

    /** Interpolasi: tautan luar `[n]Sheet2!$B$7` yang tidak ikut dikirim; nilai cache konstan di kedua workbook (lab T1). */
    #[DataProvider('sesi')]
    public function test_interpolasi_konstanta_dari_cache_tautan_luar_sama_di_kedua_workbook(string $kode): void
    {
        $m = self::budgetMaster(self::w($kode))['interpolasi'];

        $this->assertSamaExcel($m['nilai'], (new TabelStandarTids)->budgetTetap('interpolasi'), "{$kode} O34");
        $this->assertSamaExcel($m['pembagi'], 1.0, "{$kode} Q34 divisor 1");
        $this->assertSame(
            self::nilai(self::budgetMaster(self::w('recorder'))['interpolasi']['nilai']),
            self::nilai(self::budgetMaster(self::w('yokogawa'))['interpolasi']['nilai']),
            'konstan lintas workbook',
        );
    }

    /** @return list<array<string, mixed>> */
    private function titikFixture(string $kode): array
    {
        $titik = [];

        foreach (self::w($kode)['titik'] as $t) {
            $titik[] = [
                'titik_ke' => $t['titik_ke'],
                'titik_ukur' => self::nilai($t['titik_ukur']),
                'no_sensor' => (int) self::nilai($t['no_sensor']),
                'standar' => array_map('floatval', $t['pembacaan_standar']['nilai']),
                'uut' => array_map('floatval', $t['pembacaan_uut']['nilai']),
            ];
        }

        return $titik;
    }
}
