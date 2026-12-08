<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationSession;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\FaktorCakupanSuhu;
use App\Services\Calibration\Profiles\TitsProfile;
use App\Services\Calibration\TabelKalibratorSuhu;
use App\Services\Calibration\TitsCalculator;
use App\Services\GumCalculator;
use App\Services\StudentTDistribution;
use App\Support\TataLetakSertifikat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS TITS (Temperature Indicator, tanpa sensor; dua workbook master): aplikasi lawan workbook lab, per titik
 * ukur. Fixture `tests/Fixtures/paritas/tits.json`, dibangun `docs/skrip/gen-fixture-paritas-tits.py` dari
 * nilai-cache workbook; rantai (rata-rata, STDEV, index tabel, koreksi kalibrator, nilai terkoreksi, tiap baris budget,
 * uc, v_eff, k, U, lantai CMC, sel tercetak `SERTIFIKAT`) direkonstruksi dari sel dasar oleh generator dan cocok
 * dengan cache workbook.
 *
 *  - `measure`: kalibrator dalam fungsi Measure (UUT = sumber), Yokogawa Type N, 9 titik, 5 baris budget.
 *  - `source`: kalibrator dalam fungsi Source (UUT = pengukur), Yokogawa Type S, 8 titik, 6 baris budget.
 *
 * Titik panggil: `TitsCalculator::hitungSesi()` (dipakai `TitsProfile::hitungPerGrup()`, jalur preview, simpan,
 * `CalibrationValidator`, dan `HitungUlangSesi`) serta `TitsProfile::formatKolomSertifikat()` untuk angka cetak.
 *
 * Yang dikunci menunggu TM (nomor di `docs/paritas-tits.md`; semuanya grup `menunggu-keputusan-tm`):
 *  TITS-1 SELISIH: AC Pick Up, master ÷√(√3), aplikasi ÷√3 (lab §1). Pada sampel U95 tercetak sama (Measure `0.85`, Source CMC `1.2`), angka antaranya tidak.
 *  TITS-2 SELISIH: Source, baris Drift bernilai mati `Y8` = 0,38 (ci 2) ada di master, tidak di aplikasi (lab §3).
 *  TITS-3 SELISIH: k master polinomial, aplikasi kuantil eksak; angka cetak (`0`) sama (lab §2).
 *  TITS-4 HIPOTETIS: Source mengindeks tabel kalibrator dari RATA-RATA PEMBACAAN (`J`), aplikasi dari setpoint; aturan
 *   seri Measure (Excel pertama, aplikasi tertinggi). Tidak terbukti di sampel, jadi tes memakai angka rekaan.
 */
#[Group('paritas')]
class ParitasTitsTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function w(string $kode): array
    {
        return self::fixtureParitas('tits')['sampel'][$kode];
    }

    /** @return array<string, array{string, int}> */
    public static function titik(): array
    {
        $data = [];

        foreach (['measure' => 9, 'source' => 8] as $kode => $jumlah) {
            for ($i = 0; $i < $jumlah; $i++) {
                $data["{$kode}-titik".($i + 1)] = [$kode, $i];
            }
        }

        return $data;
    }

    /** @return array<string, array{string}> */
    public static function sesi(): array
    {
        return ['measure' => ['measure'], 'source' => ['source']];
    }

    /** @return array<string, mixed> hasil `hitungSesi` aplikasi atas pembacaan fixture */
    private function hitung(string $kode): array
    {
        $w = self::w($kode);
        $titik = [];

        foreach ($w['titik'] as $t) {
            $titik[] = [
                'titik_ke' => $t['titik_ke'],
                'titik_ukur' => self::nilai($t['setpoint']),
                'pembacaan' => array_map('floatval', $t['pembacaan']['nilai']),
            ];
        }

        return (new TitsCalculator)->hitungSesi($titik, [
            'mode' => $w['mode'],
            'merk_kalibrator' => strtolower($w['merk']['nilai']),
            'tipe_sensor' => $w['tipe_sensor']['nilai'],
            'resolusi' => self::nilai($w['resolusi']),
            'cmc' => self::nilai($w['budget']['cmc']),
        ]);
    }

    private function sesiCetak(string $kode): CalibrationSession
    {
        $w = self::w($kode);
        $sesi = new CalibrationSession;
        $sesi->mode_kalibrasi = $w['mode'];
        $sesi->tipe_sensor = $w['tipe_sensor']['nilai'];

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
     * Agregasi independen atas budget aplikasi (JCGM 100:2008 8.3 dan G.4); `u` boleh diganti dan baris boleh ditambah.
     *
     * @param  array<string, float>  $ganti  sumber => u pengganti
     * @param  list<array{u: float, ci: float, vi: float|int}>  $tambah
     * @return array{ketidakpastian_gabungan: float, derajat_kebebasan_efektif: float|null}
     */
    private static function agregasi(array $r, array $ganti = [], array $tambah = []): array
    {
        $komponen = [];

        foreach ($r['budget'] as $b) {
            if ($b['disertakan']) {
                $komponen[] = ['u' => $ganti[$b['sumber']] ?? $b['u'], 'ci' => $b['ci'], 'vi' => $b['vi']];
            }
        }

        return (new GumCalculator)->agregasiBudget([...$komponen, ...$tambah]);
    }

    /** Baris Drift bernilai mati master Source sebagai komponen GUM (`ui`, `ci`, `vi` dari sel workbook). */
    private static function komponenMati(array $w): array
    {
        $m = self::budgetMaster($w)['drift_referensi_mati'];

        return ['u' => self::nilai($m['ui']), 'ci' => self::nilai($m['ci']), 'vi' => self::nilai($m['vi'])];
    }

    /** Polinomial k master (`PERHITUNGAN U95%!AC27` Measure, `AC28` Source). */
    private static function kMaster(float $v): float
    {
        return 1.95996 + 2.37356 / $v + 2.818745 / $v ** 2 + 2.546662 / $v ** 3 + 1.761829 / $v ** 4
            + 0.245458 / $v ** 5 + 1.000764 / $v ** 6;
    }

    /** Pencocokan Excel `INDEX(r, MATCH(MIN(ABS(r-x)), ABS(r-x), 0))`: yang PERTAMA pada jarak terkecil. */
    private static function terdekatPertamaExcel(array $titikTabel, float $x): float
    {
        $terbaik = null;

        foreach ($titikTabel as $t) {
            if ($terbaik === null || abs($t - $x) < abs($terbaik - $x)) {
                $terbaik = $t;
            }
        }

        return (float) $terbaik;
    }

    /**
     * Seluruh kolom titik tabel kalibrator di workbook, TERMASUK baris yang koreksinya kosong: `MATCH` Excel berjalan
     * atas kolom utuh, sedangkan aplikasi membuang baris kosong (`TabelKalibratorSuhu::baris`).
     *
     * @return list<float>
     */
    private static function titikTabelMaster(array $w): array
    {
        return array_map(static fn (array $b): float => self::nilai($b['titik']), $w['tabel']['baris']);
    }

    // ------------------------------------------------------------------ fixture

    #[DataProvider('sesi')]
    public function test_fixture_utuh_dan_rekonstruksi_cocok_cache_workbook(string $kode): void
    {
        $w = self::w($kode);
        $jumlah = $kode === 'measure' ? 9 : 8;

        $this->assertSame($kode, $w['mode']);
        $this->assertSame('Yokogawa', $w['merk']['nilai']);
        $this->assertCount($jumlah, $w['titik']);
        $this->assertCount($kode === 'measure' ? 5 : 6, $w['budget']['baris']);
        $this->assertCount(18, $w['tabel']['baris']);
        $this->assertCount($jumlah + 1, [...$w['cetak']['titik'], $w['cetak']['u95']]);

        foreach ($w['titik'] as $t) {
            $this->assertCount(6, $t['pembacaan']['nilai'], 'UP 3 + DOWN 3');
        }

        $this->assertLessThanOrEqual(1e-11, $w['rekonstruksi']['selisih_relatif_maks_terhadap_cache']);
        $this->assertLessThanOrEqual(1e-9, $w['rekonstruksi']['selisih_relatif_k_u_terhadap_cache']);
        $this->assertSame('PERHITUNGAN U95%!', substr($w['budget']['uc']['sel'], 0, 17));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $w['berkas_sha256_12']);
    }

    // ------------------------------------------------------------------ SAMA

    #[DataProvider('titik')]
    public function test_statistik_indeks_dan_koreksi_kalibrator_tiap_titik_sama_excel(string $kode, int $i): void
    {
        $w = self::w($kode);
        $t = $w['titik'][$i];
        $a = $this->hitung($kode)['titik'][$i];
        $ke = "{$kode} titik ".($i + 1);

        $this->assertSame($i + 1, $a['titik_ke']);
        $this->assertSamaExcel($t['setpoint'], $a['setpoint'], "{$ke} setpoint");
        $this->assertSamaExcel($t['rata_rata'], $a['rata_rata_pembacaan'], "{$ke} rata-rata pembacaan");
        $this->assertSamaExcel($t['stdev'], $a['standar_deviasi'], "{$ke} STDEV sampel");
        $this->assertSame(6, $a['jumlah_pengulangan']);

        // Index tabel: pada sampel aplikasi (dari setpoint) dan master (Measure dari setpoint, Source dari rata-rata
        // pembacaan) mendarat di titik yang sama. Aturannya TIDAK sama; lihat TITS-4.
        $this->assertSamaExcel($t['index'], $a['titik_tabel_standar'], "{$ke} index tabel");
        $this->assertSamaExcel($t['koreksi_kalibrator'], $a['koreksi_standar'], "{$ke} koreksi kalibrator");

        // Nilai terkoreksi: Measure R = setpoint + koreksi; Source N = rata-rata + koreksi.
        $this->assertSamaExcel($t['standar_terkoreksi'], $a['titik_ukur'], "{$ke} standard terkoreksi");
    }

    #[DataProvider('titik')]
    public function test_standar_uut_dan_koreksi_sertifikat_sama_excel(string $kode, int $i): void
    {
        $w = self::w($kode);
        $c = $w['cetak']['titik'][$i];
        $a = $this->hitung($kode)['titik'][$i];
        $ke = "{$kode} titik ".($i + 1);

        $this->assertSamaExcel($c['standar'], $a['titik_ukur'], "{$ke} Standard {$c['standar']['sel']}");
        $this->assertSamaExcel($c['uut'], $a['rata_rata'], "{$ke} UUT {$c['uut']['sel']}");
        $this->assertSamaExcel($c['koreksi'], $a['koreksi'], "{$ke} Correction {$c['koreksi']['sel']}", rel: 1e-11, mutlak: 1e-10);

        // Koreksi = standar - UUT di kedua mode; error = kebalikannya.
        $this->assertSamaHitungUlang($a['titik_ukur'] - $a['rata_rata'], $a['koreksi'], "{$ke} koreksi = standar - UUT");
        $this->assertSamaHitungUlang(-$a['koreksi'], $a['error'], "{$ke} error = -koreksi");
    }

    /**
     * Teks cetak lewat jalur produksi (`TataLetakSertifikat::formatAngka` dengan format dari profil). Selisih yang
     * di Excel tercetak `-0.0` (negatif yang membulat ke nol) dibanding TANPA tanda: aplikasi sengaja tidak mencetak
     * minus (`TitsProfile::tandaNolDicetak`, PDF master 173!L20:L28); jumlahnya dikunci di
     * [test_baris_nol_bertanda_minus_dicatat].
     */
    #[DataProvider('titik')]
    public function test_angka_cetak_tabel_hasil_sama_sertifikat_excel(string $kode, int $i): void
    {
        $w = self::w($kode);
        $c = $w['cetak']['titik'][$i];
        $a = $this->hitung($kode)['titik'][$i];
        $profil = new TitsProfile;
        $format = $profil->formatKolomSertifikat($this->sesiCetak($kode), $a['titik_ukur']);
        $ke = "{$kode} titik ".($i + 1);

        $this->assertFalse($profil->tandaNolDicetak());

        foreach (['standar' => 'titik_ukur', 'uut' => 'rata_rata', 'koreksi' => 'koreksi'] as $kolom => $kunci) {
            $this->assertSame($c[$kolom]['format'], $format[$kolom] ?? null, "{$ke} {$kolom}: format sel {$c[$kolom]['sel']}");

            $teksExcel = $c[$kolom]['nol_bertanda_minus'] ? ltrim($c[$kolom]['teks'], '-') : $c[$kolom]['teks'];
            $teksApp = self::keTitik(TataLetakSertifikat::formatAngka($a[$kunci], $format[$kolom], $profil->tandaNolDicetak()));

            $this->assertSame($teksExcel, $teksApp, "{$ke} {$kolom}: teks cetak vs {$c[$kolom]['sel']} ({$c[$kolom]['nilai']})");
        }
    }

    #[DataProvider('sesi')]
    public function test_stdev_terbesar_dan_index_tertinggi_sama_excel(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);

        $this->assertSamaExcel($w['stdev_maks'], $r['standar_deviasi_maks'], "{$kode} STDEV terbesar {$w['stdev_maks']['sel']}");
        $this->assertSame(3, $r['jumlah_pengulangan'], 'pengulangan PER ARAH, Q = 3 di master');

        $indexTertinggi = max(array_column($r['titik'], 'titik_tabel_standar'));
        $this->assertSamaExcel($w['index_maks'], $indexTertinggi, "{$kode} index tertinggi {$w['index_maks']['sel']}");
    }

    #[DataProvider('sesi')]
    public function test_baris_budget_selain_ac_pick_up_dan_drift_mati_sama_excel(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $master = self::budgetMaster($w);
        $app = self::budgetApp($r);

        foreach (['ketidakpastian_standar', 'drift_standar', 'resolusi_alat', 'pengulangan_pembacaan'] as $kunci) {
            $b = $master[$kunci];

            $this->assertTrue($app[$kunci]['disertakan'], "{$kode} {$kunci} disertakan");
            $this->assertSamaExcel($b['ui'], $app[$kunci]['u'], "{$kode} {$kunci} ui {$b['ui']['sel']}");
            $this->assertSamaExcel($b['ci'], $app[$kunci]['ci'], "{$kode} {$kunci} ci {$b['ci']['sel']}");
            $this->assertSamaExcel($b['vi'], (float) $app[$kunci]['vi'], "{$kode} {$kunci} vi {$b['vi']['sel']}");
        }

        // Komponen yang SAMA di kedua sisi: ci dan derajat bebas AC Pick Up juga (hanya `u`-nya yang beda, TITS-1).
        $this->assertSamaExcel($master['ac_pick_up']['ci'], $app['ac_pick_up']['ci'], "{$kode} ac_pick_up ci");
        $this->assertSamaExcel($master['ac_pick_up']['vi'], (float) $app['ac_pick_up']['vi'], "{$kode} ac_pick_up vi");

        // Type A: STDEV terbesar ÷ akar jumlah pembacaan PER ARAH (3), derajat bebas 2 (`S = Q - 1`).
        $this->assertSamaExcel($master['pengulangan_pembacaan']['nilai'], $r['standar_deviasi_maks'], "{$kode} N Type A = M23");
        $this->assertSamaExcel($master['pengulangan_pembacaan']['pembagi'], (float) $r['jumlah_pengulangan'], "{$kode} Q Type A");
    }

    /** Jumlah kuadrat `(ui·ci)²` tanpa dua baris yang selisih: aplikasi = master (AC24/AC25 dikurangi baris itu). */
    #[DataProvider('sesi')]
    public function test_jumlah_kuadrat_tanpa_komponen_selisih_sama_excel(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $master = self::budgetMaster($w);

        $app = 0.0;

        foreach ($r['budget'] as $b) {
            if ($b['disertakan'] && $b['sumber'] !== 'ac_pick_up') {
                $app += ($b['u'] * $b['ci']) ** 2;
            }
        }

        $acuan = self::nilai($w['budget']['jumlah_kuadrat']) - self::nilai($master['ac_pick_up']['kuadrat']);

        if ($kode === 'source') {
            $acuan -= self::nilai($master['drift_referensi_mati']['kuadrat']);
        }

        $this->assertSamaHitungUlang($acuan, $app, "{$kode} jumlah kuadrat tanpa AC Pick Up".($kode === 'source' ? ' dan Drift mati' : ''));
    }

    #[DataProvider('sesi')]
    public function test_tabel_kalibrator_aplikasi_sama_sel_workbook(string $kode): void
    {
        $w = self::w($kode);
        $tabel = new TabelKalibratorSuhu;
        $mode = $w['mode'];
        $merk = strtolower($w['merk']['nilai']);
        $tipe = $w['tipe_sensor']['nilai'];
        $terisi = 0;
        $kosong = [];

        foreach ($w['tabel']['baris'] as $b) {
            $titik = self::nilai($b['titik']);
            $koreksi = $tabel->koreksi($mode, $merk, $tipe, $titik);
            $u95 = $tabel->u95($mode, $merk, $tipe, $titik);

            if ($b['koreksi']['nilai'] === null) {
                // Sel kosong atau `#REF!` di master: aplikasi membuang barisnya, jadi yang menang titik TETANGGA.
                $kosong[] = $titik;
                $this->assertNotSame($titik, $koreksi['titik'], "{$kode} titik {$titik}: baris kosong tidak ada di tabel aplikasi");

                continue;
            }

            $terisi++;
            $this->assertSame($titik, $koreksi['titik'], "{$kode} titik {$titik} ada di tabel aplikasi");
            $this->assertSamaExcel($b['koreksi'], $koreksi['nilai'], "{$kode} koreksi {$b['koreksi']['sel']}");
            $this->assertSame($titik, $u95['titik']);
            $this->assertSamaExcel($b['u95'], $u95['nilai'], "{$kode} U95 {$b['u95']['sel']}");
        }

        $this->assertSame($kode === 'measure' ? 16 : 14, $terisi);
        $this->assertSame($kode === 'measure' ? [1400.0, 1700.0] : [-100.0, -20.0, 1400.0, 1700.0], $kosong);

        // Drift per tipe sensor (Measure `AA8`, Source `AA12`) dan U95 yang dipakai budget (`O19`).
        $this->assertSamaExcel(self::budgetMaster($w)['drift_standar']['drift_tabel'], $tabel->drift($mode, $merk, $tipe), "{$kode} drift tabel");

        $o19 = self::budgetMaster($w)['ketidakpastian_standar']['nilai'];

        if ($kode === 'measure') {
            $this->assertSamaExcel($o19, $tabel->u95Maksimum($mode, $merk, $tipe), 'measure O19 = MAX kolom U95');
        } else {
            $this->assertSamaExcel($o19, $tabel->u95($mode, $merk, $tipe, self::nilai($w['index_maks']))['nilai'], 'source O19 = U95 di index tertinggi');
        }
    }

    #[DataProvider('sesi')]
    public function test_cmc_tipe_sensor_aplikasi_sama_sel_workbook(string $kode): void
    {
        $w = self::w($kode);
        $cmc = TitsProfile::CMC_TIPE_SENSOR[$w['tipe_sensor']['nilai']]['cmc'];

        $this->assertSamaExcel($w['budget']['cmc'], $cmc, "{$kode} CMC {$w['budget']['cmc']['sel']}");
    }

    #[DataProvider('sesi')]
    public function test_k_tercetak_sama_excel_karena_nol_desimal(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $profil = new TitsProfile;
        $format = $profil->formatKolomSertifikat($this->sesiCetak($kode), 0.0);

        $this->assertSame($w['cetak']['k']['format'], $format['k'], "format sel {$w['cetak']['k']['sel']}");
        $this->assertSame(
            $w['cetak']['k']['teks'],
            self::keTitik(TataLetakSertifikat::formatAngka($r['faktor_cakupan_k'], $format['k'], $profil->tandaNolDicetak())),
            "k tercetak vs {$w['cetak']['k']['sel']}",
        );
    }

    /**
     * Source: U95 hitung master (1,1377) di bawah CMC 1,2, jadi master mencetak CMC; aplikasi, yang uc-nya LEBIH KECIL
     * (TITS-1, TITS-2), juga di bawah CMC. Angka tercetak sama karena lantai CMC, BUKAN karena rantainya sama.
     */
    public function test_u95_source_tercetak_sama_excel_karena_lantai_cmc(): void
    {
        $w = self::w('source');
        $r = $this->hitung('source');
        $profil = new TitsProfile;
        $format = $profil->formatKolomSertifikat($this->sesiCetak('source'), 0.0);

        $this->assertLessThan(self::nilai($w['budget']['cmc']), self::nilai($w['budget']['u']), 'master: U hitung di bawah CMC');
        $this->assertSamaExcel($w['budget']['dilaporkan'], self::nilai($w['budget']['cmc']), 'master mencetak CMC');
        $this->assertLessThan($r['cmc'], $r['ketidakpastian_diperluas']);
        $this->assertSame('cmc', $r['sumber_u95']);
        $this->assertSamaExcel($w['budget']['dilaporkan'], $r['u95_sertifikat'], 'U95 dilaporkan source');

        $this->assertSame($w['cetak']['u95']['format'], $format['u95'], "format sel {$w['cetak']['u95']['sel']}");
        $this->assertSame(
            $w['cetak']['u95']['teks'],
            self::keTitik(TataLetakSertifikat::formatAngka($r['u95_sertifikat'], $format['u95'], false)),
            "U95 tercetak vs {$w['cetak']['u95']['sel']}",
        );
    }

    // ------------------------------------------------------------------ SELISIH (menunggu keputusan TM)

    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sesi')]
    public function test_tits1_ac_pick_up_master_akar_akar_3_aplikasi_akar_3(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $m = self::budgetMaster($w)['ac_pick_up'];
        $app = self::budgetApp($r)['ac_pick_up'];

        // Sisi master: ui = N / SQRT(Q), Q = SQRT(3) (`U22 = N22/SQRT(Q22)` Measure, `U23` Source): akar DUA kali.
        $dasar = self::nilai($m['nilai']);
        $q = self::nilai($m['pembagi']);
        $this->assertEqualsWithDelta(0.2, $dasar, 1e-12);
        $this->assertEqualsWithDelta(sqrt(3.0), $q, 1e-12);
        $this->assertSamaExcel($m['ui'], $dasar / sqrt($q), "{$kode} ui master = N/√Q");
        $this->assertEqualsWithDelta(TitsCalculator::PEMBAGI_AC_PICKUP_MASTER, sqrt($q), 1e-12);

        // Sisi aplikasi: N / √3 (butir A-1, GUM 4.3.7); selisih nyata 3^(1/4) = 1,316 kali.
        $this->assertSamaHitungUlang($dasar / sqrt(3.0), $app['u'], "{$kode} ui aplikasi = N/√3");
        $this->assertEqualsWithDelta(3.0 ** 0.25, self::nilai($m['ui']) / $app['u'], 1e-12);

        // Ganti SATU baris itu dengan nilai master: uc dan v_eff aplikasi = master (Source: dengan baris Drift mati, TITS-2).
        $tambah = $kode === 'source' ? [self::komponenMati($w)] : [];
        $ganti = self::agregasi($r, ['ac_pick_up' => self::nilai($m['ui'])], $tambah);
        $this->assertSamaExcel($w['budget']['uc'], $ganti['ketidakpastian_gabungan'], "{$kode} uc setelah baris diganti");
        $this->assertSamaExcel($w['budget']['veff'], $ganti['derajat_kebebasan_efektif'], "{$kode} v_eff setelah baris diganti");
        $this->assertLessThan(self::nilai($w['budget']['uc']), $r['ketidakpastian_gabungan'], "{$kode} uc aplikasi lebih kecil dari master");
    }

    /**
     * Dampak TITS-1 pada Measure, angka nyata: uc aplikasi 0,3413 lawan master 0,3553, v_eff 5,54 lawan 6,51, k 2,497
     * lawan 2,402, U 0,8521 lawan 0,8534. Dua pengaruh yang berlawanan (uc lebih kecil, k lebih besar karena v_eff
     * lebih kecil) hampir saling meniadakan, dan kedua U di atas CMC 0,83, jadi angka CETAK sama (`0.85`) pada sampel
     * ini. Itu kebetulan sampel, bukan bukti rantainya sama: lihat test sebelumnya untuk selisih per baris.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_tits1_dampak_measure_angka_cetak_sama_kebetulan_u_numerik_beda(): void
    {
        $w = self::w('measure');
        $r = $this->hitung('measure');
        $profil = new TitsProfile;
        $format = $profil->formatKolomSertifikat($this->sesiCetak('measure'), 0.0)['u95'];
        $cetak = static fn (float $u): string => self::keTitik(TataLetakSertifikat::formatAngka($u, $format, false));

        $this->assertSame($w['cetak']['u95']['format'], $format);
        $this->assertSame('0.85', $w['cetak']['u95']['teks']);
        $this->assertGreaterThan(self::nilai($w['budget']['cmc']), self::nilai($w['budget']['u']), 'master: U hitung di atas CMC');

        // Aplikasi: U hitung juga di atas CMC (lantai CMC tidak aktif), dan tercetak sama.
        $this->assertGreaterThan($r['cmc'], $r['ketidakpastian_diperluas']);
        $this->assertSame('hitung', $r['sumber_u95']);
        $this->assertSame($w['cetak']['u95']['teks'], $cetak($r['u95_sertifikat']), 'angka cetak U95 Measure sama pada sampel');

        // Angka antaranya BEDA: uc dan v_eff lebih kecil, k lebih besar.
        $this->assertLessThan(self::nilai($w['budget']['uc']), $r['ketidakpastian_gabungan']);
        $this->assertLessThan(self::nilai($w['budget']['veff']), $r['derajat_kebebasan_efektif']);
        $this->assertGreaterThan(self::nilai($w['budget']['k']), $r['faktor_cakupan_k']);
        $this->assertGreaterThan(1e-4, abs($r['ketidakpastian_diperluas'] - self::nilai($w['budget']['u'])));

        // Satu baris diganti (AC master): U aplikasi dengan k eksak = U master pada 1e-3 relatif (sisanya TITS-3).
        $m = self::budgetMaster($w)['ac_pick_up'];
        $ganti = self::agregasi($r, ['ac_pick_up' => self::nilai($m['ui'])]);
        $k = (new StudentTDistribution)->quantile(0.975, max(1.0, $ganti['derajat_kebebasan_efektif']));

        $this->assertSamaHitungUlang(self::nilai($w['budget']['u']), $ganti['ketidakpastian_gabungan'] * $k, 'U setelah AC master (selisih = TITS-3)', rel: 1e-3);
    }

    #[Group('menunggu-keputusan-tm')]
    public function test_tits2_source_drift_bernilai_mati_ada_di_master_tidak_di_aplikasi(): void
    {
        $w = self::w('source');
        $r = $this->hitung('source');
        $m = self::budgetMaster($w)['drift_referensi_mati'];
        $app = self::budgetApp($r);

        // Sisi master: `N22 = 'STANDAR KALIBRATOR'!Y8` (0,38; sel mati ke drift Constant Type N), ÷√3, ci 2, vi 1000001.
        $this->assertSamaExcel($m['sumber_nilai'], self::nilai($m['nilai']), 'N = Y8');
        $this->assertEqualsWithDelta((new TabelKalibratorSuhu)->konstanta('source', 'drift_mati'), self::nilai($m['nilai']), 1e-12);
        $this->assertEqualsWithDelta(TitsCalculator::CI_DRIFT_MATI, self::nilai($m['ci']), 1e-12);
        $this->assertEqualsWithDelta((float) TitsCalculator::VI_DRIFT_MATI, self::nilai($m['vi']), 1e-9);
        $this->assertSamaExcel($m['ui'], self::nilai($m['nilai']) / sqrt(3.0), 'ui master = 0,38/√3');

        // Sisi aplikasi: baris itu tidak ada (konstanta SERTAKAN_DRIFT_MATI = false).
        $this->assertFalse(TitsCalculator::SERTAKAN_DRIFT_MATI);
        $this->assertArrayNotHasKey('drift_referensi_mati', $app);
        $this->assertCount(5, $r['budget']);

        // Besarnya: baris itu lebih dari separuh jumlah kuadrat `(ui·ci)²` master (0,1925 dari 0,3319).
        $kuadrat = self::nilai($m['kuadrat']);
        $this->assertGreaterThan(0.5, $kuadrat / self::nilai($w['budget']['jumlah_kuadrat']));

        // Tambahkan SATU baris itu ke aplikasi dan ganti AC (TITS-1): uc dan v_eff = master. Tanpa baris itu uc lebih kecil.
        $mAc = self::budgetMaster($w)['ac_pick_up'];
        $tanpa = self::agregasi($r, ['ac_pick_up' => self::nilai($mAc['ui'])]);
        $dengan = self::agregasi($r, ['ac_pick_up' => self::nilai($mAc['ui'])], [self::komponenMati($w)]);

        $this->assertLessThan(self::nilai($w['budget']['uc']), $tanpa['ketidakpastian_gabungan']);
        $this->assertSamaExcel($w['budget']['uc'], $dengan['ketidakpastian_gabungan'], 'uc dengan baris Drift mati');
        $this->assertSamaExcel($w['budget']['veff'], $dengan['derajat_kebebasan_efektif'], 'v_eff dengan baris Drift mati');

        // Dampak cetak NOL pada sampel ini: U95 hitung master di bawah CMC, jadi master dan aplikasi sama-sama mencetak CMC.
        $this->assertLessThan(self::nilai($w['budget']['cmc']), self::nilai($w['budget']['u']));
        $this->assertSame('cmc', $r['sumber_u95']);
    }

    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sesi')]
    public function test_tits3_k_master_polinomial_aplikasi_kuantil_eksak_cetak_sama(string $kode): void
    {
        $w = self::w($kode);
        $r = $this->hitung($kode);
        $veffMaster = self::nilai($w['budget']['veff']);
        $kuantil = (new StudentTDistribution)->quantile(0.975, max(1.0, $veffMaster));

        // Sisi master: polinomial atas v_eff (tidak dipotong); cache = polinomial itu.
        $this->assertSamaExcel($w['budget']['k'], self::kMaster($veffMaster), "{$kode} k master = polinomial(v_eff)", rel: 1e-9, mutlak: 1e-9);
        $this->assertUSamaExcel($w['budget']['u'], self::nilai($w['budget']['k']) * self::nilai($w['budget']['uc']), "{$kode} U master = k x uc");

        // Sisi aplikasi: kuantil t-Student eksak, v_eff tidak dipotong ([TitsCalculator::FLOOR_V_EFF] = false).
        $this->assertFalse(TitsCalculator::FLOOR_V_EFF);
        $this->assertSamaHitungUlang((new StudentTDistribution)->quantile(0.975, max(1.0, $r['derajat_kebebasan_efektif'])), $r['faktor_cakupan_k'], "{$kode} k aplikasi = kuantil eksak");
        $this->assertSamaHitungUlang($r['faktor_cakupan_k'] * $r['ketidakpastian_gabungan'], $r['ketidakpastian_diperluas'], "{$kode} U aplikasi = k x uc");

        // Selisihnya sendiri pada v_eff master: Measure (v_eff 6,5) 1,3e-4; Source (v_eff 162) 3,8e-6; di atas toleransi TINV 1e-9.
        $gap = abs(self::kMaster($veffMaster) - $kuantil);
        $this->assertGreaterThan(1e-6, $gap, "{$kode}: selisih k nyata");
        $this->assertLessThan(1e-3, $gap, "{$kode}: selisih k terbatas");

        // Dampak cetak: k tercetak `0` desimal (`2`) sama di kedua sisi.
        $this->assertSame('2', self::keTitik(TataLetakSertifikat::formatAngka($r['faktor_cakupan_k'], '0', false)));
        $this->assertSame($w['cetak']['k']['teks'], '2');
    }

    // ------------------------------------------------------------------ saklar parameter_metode (8 Des 2026)

    /**
     * Pilihan master TITS-1 + TITS-2 (Source) + TITS-3 (k polinomial): uc, v_eff, k, U = sel master di kedua
     * workbook. Bawaan produksi tidak berubah (tes SELISIH di atas berjalan tanpa penetapan).
     */
    #[DataProvider('sesi')]
    public function test_saklar_master_tits_1_2_3_sama_excel_penuh(string $kode): void
    {
        $w = self::w($kode);
        $pilihan = [
            TitsCalculator::PARAMETER_PEMBAGI_AC_PICKUP => 'akar_ganda_master',
            FaktorCakupanSuhu::PARAMETER => 'polinomial_master',
        ];

        if ($kode === 'source') {
            $pilihan[TitsCalculator::PARAMETER_DRIFT_MATI] = 'disertakan_master';
        }

        $this->pakaiPenetapanBanyak($pilihan);
        $r = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => $this->hitung($kode));

        $this->assertSamaExcel($w['budget']['uc'], $r['ketidakpastian_gabungan'], "{$kode} uc saklar master");
        $this->assertSamaExcel($w['budget']['veff'], $r['derajat_kebebasan_efektif'], "{$kode} v_eff saklar master");
        $this->assertKSamaExcel($w['budget']['k'], $r['faktor_cakupan_k'], "{$kode} k saklar master (polinomial)");
        $this->assertUSamaExcel($w['budget']['u'], $r['ketidakpastian_diperluas'], "{$kode} U saklar master");
        $this->assertNotContains('pembagi_ac_pick_up', array_column($r['catatan_audit'], 'kode'));
    }

    // ------------------------------------------------------------------ HIPOTETIS (angka rekaan, aturan master vs aplikasi)

    /**
     * TITS-4a. Source mengindeks tabel kalibrator dari RATA-RATA PEMBACAAN (`P23 = INDEX(..., MATCH(MIN(ABS(r-J23)), ..., 0))`),
     * aplikasi dari SETPOINT. Di sampel keduanya mendarat di 1200 untuk titik 7, tetapi BUKAN karena seri: rata-rata
     * pembacaan 1103,85 lebih dekat ke 1200 (96,15) daripada ke 1000 (103,85). Penjelasan "seri 1100" di
     * `TabelKalibratorSuhu::terdekat` dan lab §6 keliru. Dengan rata-rata 1096 pada setpoint yang sama (1100), master
     * memilih 1000 dan aplikasi 1200: koreksi -0,15 lawan -0,20.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_tits4a_source_index_dari_rata_rata_pembacaan_bukan_setpoint_hipotetis(): void
    {
        $w = self::w('source');
        $titik7 = $w['titik'][6];
        $terisi = self::titikTabelMaster($w);
        $j = self::nilai($titik7['rata_rata']);

        // Sampel: P35 = 1200 dari rata-rata 1103,85, bukan dari seri.
        $this->assertEqualsWithDelta(1100.0, self::nilai($titik7['setpoint']), 1e-12);
        $this->assertEqualsWithDelta(1200.0, self::nilai($titik7['index']), 1e-12);
        $this->assertNotEqualsWithDelta(abs(1000.0 - $j), abs(1200.0 - $j), 1.0, 'jaraknya TIDAK seri');
        $this->assertSame(1200.0, self::terdekatPertamaExcel($terisi, $j));
        $this->assertSame($j > 1100.0, true);

        // Hipotetis: setpoint 1100, enam pembacaan 1096,0.
        $hitung = new TitsCalculator;
        $a = $hitung->hitungTitik(7, 1100.0, array_fill(0, 6, 1096.0), 'source', 'yokogawa', 'Type S');
        $indexMaster = self::terdekatPertamaExcel($terisi, 1096.0);
        $koreksiMaster = null;

        foreach ($w['tabel']['baris'] as $b) {
            if (self::nilai($b['titik']) === $indexMaster) {
                $koreksiMaster = self::nilai($b['koreksi']);
            }
        }

        $this->assertSame(1000.0, $indexMaster, 'master: 1096 paling dekat ke 1000');
        $this->assertSame(1200.0, (float) $a['titik_tabel_standar'], 'aplikasi: setpoint 1100 seri, titik tertinggi menang');
        $this->assertEqualsWithDelta(-0.15, $koreksiMaster, 1e-12);
        $this->assertEqualsWithDelta(-0.2, $a['koreksi_standar'], 1e-12);
        $this->assertEqualsWithDelta(0.05, 1096.0 + $koreksiMaster - $a['titik_ukur'], 1e-9, 'standard master - aplikasi');
    }

    /**
     * TITS-4b. Aturan seri Measure: setpoint tepat di tengah dua titik tabel (650 di antara 600 dan 700). `MATCH(…, 0)`
     * Excel mengembalikan yang PERTAMA ketemu (600, koreksi -0,09); aplikasi memilih yang LEBIH TINGGI (700, -0,115).
     * Tidak ada seri di sampel mana pun, jadi aturan master BELUM terbukti dari sel workbook; yang dipakai di sini
     * semantik `MATCH` dokumentasi Excel.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_tits4b_measure_seri_excel_pertama_aplikasi_tertinggi_hipotetis(): void
    {
        $w = self::w('measure');
        $terisi = self::titikTabelMaster($w);
        $koreksi = [];

        foreach ($w['tabel']['baris'] as $b) {
            if ($b['koreksi']['nilai'] !== null) {
                $koreksi[(string) self::nilai($b['titik'])] = self::nilai($b['koreksi']);
            }
        }

        $a = (new TitsCalculator)->hitungTitik(1, 650.0, array_fill(0, 6, 650.0), 'measure', 'yokogawa', 'Type N');
        $master = self::terdekatPertamaExcel($terisi, 650.0);

        $this->assertSame(600.0, $master, 'master (MATCH pertama): 600');
        $this->assertSame(700.0, (float) $a['titik_tabel_standar'], 'aplikasi: seri, titik tertinggi menang');
        $this->assertEqualsWithDelta(-0.09, $koreksi['600'], 1e-12);
        $this->assertEqualsWithDelta(-0.115, $koreksi['700'], 1e-12);
        $this->assertEqualsWithDelta($koreksi['700'], $a['koreksi_standar'], 1e-12);

        // Standard terkoreksi: master 650 + (-0,09), aplikasi 650 + (-0,115); selisih 0,025.
        $this->assertEqualsWithDelta(0.025, (650.0 + $koreksi['600']) - $a['titik_ukur'], 1e-9);
    }

    // ------------------------------------------------------------------ CATATAN (perilaku master yang ditiru atau dicatat)

    /** Drift kalibrator: Measure ÷2 (`N20 = ... /2`), Source tidak. Dua workbook, dua perlakuan; aplikasi meniru. */
    #[DataProvider('sesi')]
    public function test_drift_kalibrator_dibagi_dua_hanya_di_measure(string $kode): void
    {
        $w = self::w($kode);
        $m = self::budgetMaster($w)['drift_standar'];
        $drift = self::nilai($m['drift_tabel']);

        $this->assertSamaExcel($m['nilai'], $kode === 'measure' ? $drift / 2.0 : $drift, "{$kode} N drift");
    }

    /** `P39 = MAX(P23:P36)` Source berhenti di baris 36; titik ke-8 (baris 37) di luar rentang. Tanpa efek di sampel. */
    public function test_source_index_tertinggi_master_mengabaikan_titik_terakhir_tanpa_efek_di_sampel(): void
    {
        $w = self::w('source');
        $luar = $w['rentang_index_maks']['index_di_luar_rentang'];

        $this->assertSame([23, 36], $w['rentang_index_maks']['baris_fc']);
        $this->assertCount(1, $luar);
        $this->assertSame(37, $luar[0]['baris_fc']);
        $this->assertEqualsWithDelta(1200.0, $luar[0]['index'], 1e-12);
        $this->assertEqualsWithDelta(1200.0, self::nilai($w['index_maks']), 1e-12, 'P35 (titik 7) sudah 1200, jadi tanpa efek');
    }

    /** Kunci jumlah baris yang di Excel tercetak `-0.0` dan dibanding tanpa tanda: berubah = perbarui `docs/paritas-tits.md`. */
    public function test_baris_nol_bertanda_minus_dicatat(): void
    {
        $hitung = static function (string $kode): array {
            return array_values(array_map(
                static fn (array $c): int => $c['titik_ke'],
                array_filter(
                    self::fixtureParitas('tits')['sampel'][$kode]['cetak']['titik'],
                    static fn (array $c): bool => $c['koreksi']['nol_bertanda_minus'],
                ),
            ));
        };

        $this->assertSame([6], $hitung('measure'), 'Measure titik 6 (400): koreksi -0,013 tercetak -0.0');
        $this->assertSame([], $hitung('source'));
    }
}
