<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\Profiles\TimerStopwatchProfile;
use App\Services\Calibration\TabelStandarWaktu;
use App\Services\Calibration\WaktuCalculator;
use App\Support\TataLetakSertifikat;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Timer/Stopwatch: aplikasi lawan `Master Olda_Timer dan Stopwatch.xlsm`, lembar `PERHITUNGAN`,
 * `PERHITUNGAN U95%`, dan `SERTIFIKAT`. Fixture `tests/Fixtures/paritas/timer-stopwatch.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-batch11.py` dari nilai-cache workbook (hash di fixture; salinan `.xlsm1` di folder
 * yang sama hash-nya lain tetapi sel cetaknya sama, dicatat di fixture).
 *
 * Titik panggil: `WaktuCalculator::hitungTitik()` (yang dipanggil `TimerStopwatchProfile::hitungPerGrup`, jadi jalur
 * pratinjau, simpan, validator, dan hitung ulang yang sama) dan hook cetak profil (`tataLetakSertifikat`,
 * `formatKolomSertifikat`) lewat `TataLetakSertifikat::teksPecah`. Tanpa database.
 *
 * SAMA: kolom Standard/UUT/Correction kelima titik berisi (nilai dan teks pecahan H|M|S|S(0,001)), koreksi standar,
 * budget Set Point 1 bila tabel versi master dipakai, U95 tercetak `0.8` (lantai CMC 0,81 menang di kedua sisi).
 *
 * SELISIH (nomor B11-T-n, `docs/paritas-batch11.md`):
 *  - B11-T1 tabel produksi (drift 13 sertifikat, uHRTB empat operator) menaikkan uc dan U; k ikut bergeser. U95
 *           tercetak tetap `0.8` karena CMC menang.
 *  - B11-T2 lima titik hantu (baris 24-28): master mencetak Correction `30` ms dari sel kosong, aplikasi menolak.
 *
 *  - B11-T4 `stdev` operator di `tabel-standar-waktu.json` dibulatkan 10 desimal: uHRTSD beda relatif ~1e-9 dari
 *           master (`U13`). Tidak menggeser angka cetak.
 *
 * MENUNGGU:
 *  - W-3 teks `k`: sel `V29` berformat `General` (tampilan bergantung lebar kolom, tidak bisa diemulasi dari berkas);
 *        aplikasi mencetak `0.000`. Nilai `k` diadu, teksnya tidak.
 *  - B11-T3 Set Point 2..10 di lembar U95 `#REF!` (21 sel kolom AC): master hanya punya satu budget; aplikasi
 *        menghitung budget tiap titik. Tidak ada angka master untuk diadu.
 */
#[Group('paritas')]
class ParitasTimerStopwatchTest extends TestCase
{
    use PenetapanParameterUji;

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    use MenegakkanParitas;

    /** @return array<string, mixed> */
    private static function wb(): array
    {
        return self::fixtureParitas('timer-stopwatch')['workbook'];
    }

    /** @return list<array<string, mixed>> */
    private static function titikBerisi(): array
    {
        return array_values(array_filter(self::wb()['titik'], static fn (array $t): bool => ! $t['titik_hantu']));
    }

    private static function cmc(): float
    {
        return self::nilai(self::wb()['budget_set_point_1']['cmc']);
    }

    /** @return array<string, mixed> */
    private static function hitung(array $t, ?TabelStandarWaktu $tabel = null): array
    {
        return app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => (new WaktuCalculator($tabel ?? new TabelStandarWaktu))->hitungTitik(
            [
                'titik_ke' => $t['titik_ke'],
                'titik_ukur' => self::nilai($t['set_point_menit']) * 60,
                'standar' => $t['standar_ms'],
                'uut' => $t['uut_ms'],
            ],
            ['resolusi_uut_detik' => self::nilai(self::wb()['budget_set_point_1']['resolusi_uut_detik']), 'cmc' => self::cmc()],
        ));
    }

    private static function sesi(): CalibrationSession
    {
        $sesi = new CalibrationSession;
        $sesi->setRelation('equipment', (new Equipment)->forceFill(['satuan' => 's']));

        return $sesi;
    }

    /** Spek kolom pecahan dari profil (`tataLetakSertifikat`). */
    private static function spek(string $kolom): array
    {
        $tl = (new TimerStopwatchProfile)->tataLetakSertifikat(self::sesi());

        foreach ($tl['kolom_hasil'] as $k) {
            if ($k['kolom'] === $kolom) {
                return $k;
            }
        }

        throw new \LogicException("kolom {$kolom} tidak ada");
    }

    public function test_pita_cmc_lampiran_sama_dengan_ac19_workbook(): void
    {
        $lampiran = json_decode((string) file_get_contents(database_path('data/kemampuan-kalibrasi.json')), true, flags: JSON_THROW_ON_ERROR);
        $pita = [];
        foreach ($lampiran['kelompok_pengukuran'] as $kel) {
            foreach ($kel['alat'] as $a) {
                if ($a['nama_alat'] === (new TimerStopwatchProfile)->namaAlatKemampuan()) {
                    $pita = $a['rentang'];
                }
            }
        }

        $this->assertCount(1, $pita);
        $this->assertSamaExcel(self::wb()['budget_set_point_1']['cmc'], (float) $pita[0]['ketidakpastian'], 'CMC lampiran = AC19');
    }

    public function test_koreksi_standar_nominal_dan_koreksi_titik_berisi_sama(): void
    {
        $this->assertCount(5, self::titikBerisi());

        foreach (self::titikBerisi() as $t) {
            $h = self::hitung($t)['hasil'];
            $ke = $t['titik_ke'];

            $this->assertNotNull($h, "titik {$ke}");
            $this->assertSamaExcel($t['nominal_standar_detik'], (float) $h['nominal_standar'], "titik {$ke} nominal standar");
            $this->assertSamaExcel($t['koreksi_standar_ms'], (float) $h['koreksi_standar_ms'], "titik {$ke} koreksi standar");
            // Koreksi ms dari total milidetik (~1e6): toleransi mutlak 1e-9 ms (ulp penjumlahan 1e6 ~ 2e-10).
            $this->assertSamaExcel($t['koreksi_ms'], $h['koreksi'] * 1000, "titik {$ke} koreksi ms", mutlak: 1e-9);
            $this->assertSamaExcel($t['stdev_maks_ms'], $h['standar_deviasi'] * 1000, "titik {$ke} stdev maks ms", mutlak: 1e-9);
        }
    }

    /**
     * Angka cetak kolom Standard, UUT, Correction (pecahan H|M|S|S(0,001)): nilai dan teks per sel SERTIFIKAT baris
     * 19-23. Standard = rata-rata UUT + koreksi (`nilaiStandarDariKoreksi`), sama dengan `CertificateSnapshotBuilder`.
     */
    public function test_kolom_cetak_standar_uut_koreksi_sama_nilai_dan_teks(): void
    {
        $this->assertTrue((new TimerStopwatchProfile)->nilaiStandarDariKoreksi());
        $snapshot = ['tata_letak' => ['pemisah_desimal' => '.']];

        foreach (self::titikBerisi() as $t) {
            $h = self::hitung($t)['hasil'];
            $baris = ['standard_value' => $h['rata_rata'] + $h['koreksi'], 'unit_under_test' => $h['rata_rata']];

            foreach (['standar' => 'standar', 'uut' => 'uut', 'koreksi' => 'koreksi'] as $kolom => $kunci) {
                $teks = TataLetakSertifikat::teksPecah($baris, self::spek($kolom), $snapshot);
                foreach ($t['sertifikat'][$kunci] as $i => $sel) {
                    $this->assertSame($sel['teks'], self::keTitik($teks[$i]), "titik {$t['titik_ke']} {$sel['sel']}");
                }
            }

            // Nilai: detik total master = J/M/S + kolom ms/1000.
            $ex = $t['sertifikat']['standar'];
            $std = self::nilai($ex[0]) * 3600 + self::nilai($ex[1]) * 60 + self::nilai($ex[2]) + self::nilai($ex[3]) / 1000;
            $this->assertSamaHitungUlang($std, $h['rata_rata'] + $h['koreksi'], "titik {$t['titik_ke']} Standard detik", mutlak: 1e-12);
        }
    }

    /** U95 tercetak `X19` = `0.8`: lantai CMC menang di master (AC20) dan di setiap titik aplikasi. */
    public function test_u95_tercetak_sama_cmc_menang(): void
    {
        $x19 = self::wb()['sertifikat']['u95'];
        $format = (new TimerStopwatchProfile)->formatKolomSertifikat(self::sesi(), 60.0)['u95'];

        $this->assertSame($x19['format'], $format, 'format U95 = format sel X19');
        $this->assertSame([], self::wb()['sertifikat']['u95_baris_lain_berumus'], 'X20:X28 tanpa rumus: satu kotak U95');

        foreach (self::titikBerisi() as $t) {
            $h = self::hitung($t)['hasil'];
            $this->assertSamaExcel($x19, (float) $h['u95_sertifikat'], "titik {$t['titik_ke']} U95");
            $this->assertSame($x19['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['u95_sertifikat'], $format)));
        }
    }

    /**
     * Budget Set Point 1 dengan tabel versi master (drift 4 baris, uHRTB dua operator): lima komponen sama persis.
     * Komponen keenam (uHRTSD) dan turunannya (uc, k, U) diadu dengan batas B11-T4, lihat test di bawahnya.
     */
    public function test_budget_set_point_1_tabel_versi_master_sama(): void
    {
        $b = self::wb()['budget_set_point_1'];
        $r = self::hitung(self::wb()['titik'][0], new TabelStandarWaktuVersiMasterB11);
        $kunci = ['sertifikat', 'resolusi', 'drift', 'pengulangan', 'hrtb'];

        foreach ($kunci as $i => $k) {
            $this->assertSamaExcel($b['ui'][$k], (float) $r['budget'][$i]['u'], "ui {$k}");
        }
        // B11-T4: batas relatif 1e-9 (bukan 1e-11) karena uHRTSD dari tabel lapis 1 yang dibulatkan 10 desimal.
        $this->assertSamaExcel($b['ui']['hrtsd'], (float) $r['budget'][5]['u'], 'ui hrtsd (B11-T4)', rel: 2e-9);
        $this->assertSamaExcel($b['uc'], (float) $r['hasil']['ketidakpastian_gabungan'], 'uc AC15 (B11-T4)', rel: 1e-9);
        $this->assertKSamaExcel($b['k'], (float) $r['hasil']['faktor_cakupan_k'], 'k AC17');
        $this->assertUSamaExcel($b['U'], (float) $r['hasil']['ketidakpastian_diperluas'], 'U AC18');
        $this->assertSamaExcel($b['u95_sertifikat'], (float) $r['hasil']['u95_sertifikat'], 'U95 AC20');
    }

    /**
     * Saklar `timer_stopwatch.tabel_drift_reaksi` (B11-T1, sapu 8 Des 2026): `master` pada TABEL PRODUKSI
     * memberi drift 4 baris dan uHRTB dua operator, jadi budget Set Point 1 = Excel (batas B11-T4 untuk uHRTSD);
     * bawaan `lengkap` tetap lebih besar dari Excel.
     */
    public function test_saklar_tabel_drift_reaksi_master_memulihkan_budget_excel_pada_tabel_produksi(): void
    {
        $b = self::wb()['budget_set_point_1'];
        $bawaan = self::hitung(self::wb()['titik'][0]);
        $this->assertGreaterThan(self::nilai($b['uc']), (float) $bawaan['hasil']['ketidakpastian_gabungan'], 'bawaan: uc > Excel (B11-T1)');

        $this->pakaiPenetapan(WaktuCalculator::PARAMETER_TABEL_DRIFT_REAKSI, 'master', '2000-01-01');
        $r = self::hitung(self::wb()['titik'][0]);

        foreach (['sertifikat', 'resolusi', 'drift', 'pengulangan', 'hrtb'] as $i => $k) {
            $this->assertSamaExcel($b['ui'][$k], (float) $r['budget'][$i]['u'], "ui {$k}");
        }

        $this->assertSamaExcel($b['ui']['hrtsd'], (float) $r['budget'][5]['u'], 'ui hrtsd (B11-T4)', rel: 2e-9);
        $this->assertSamaExcel($b['uc'], (float) $r['hasil']['ketidakpastian_gabungan'], 'uc AC15 (B11-T4)', rel: 1e-9);
        $this->assertKSamaExcel($b['k'], (float) $r['hasil']['faktor_cakupan_k'], 'k AC17');
        $this->assertUSamaExcel($b['U'], (float) $r['hasil']['ketidakpastian_diperluas'], 'U AC18');
        $this->assertSamaExcel($b['u95_sertifikat'], (float) $r['hasil']['u95_sertifikat'], 'U95 AC20');
    }

    /**
     * B11-T4 SELISIH (lapis 1, tanpa dampak cetak): `tabel-standar-waktu.json` menyimpan `stdev` operator dibulatkan
     * 10 desimal (0,0385009379), master menghitung `STDEV` langsung dari sepuluh selisih. Bukti penyebab: STDEV sampel
     * dari deret `beda` di berkas yang sama, dibagi akar 3, sama dengan `U13` master pada batas 1e-11.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b11_t4_stdev_operator_tabel_dibulatkan_10_desimal(): void
    {
        $tabel = json_decode((string) file_get_contents(database_path('data/tabel-standar-waktu.json')), true, flags: JSON_THROW_ON_ERROR);
        $stdev = [];
        foreach ($tabel['human_reaction']['operator'] as $o) {
            $n = count($o['beda']);
            $rata = array_sum($o['beda']) / $n;
            $stdev[] = sqrt(array_sum(array_map(static fn (float $x): float => ($x - $rata) ** 2, $o['beda'])) / ($n - 1));
        }
        $u13 = self::wb()['budget_set_point_1']['ui']['hrtsd'];

        $this->assertSamaExcel($u13, max($stdev) / sqrt(3), 'U13 dari STDEV deret beda');
        $tersimpan = (new TabelStandarWaktu)->uHumanReactionStdev() / sqrt(3);
        $this->assertGreaterThan(1e-12, abs(self::nilai($u13) - $tersimpan), 'nilai tersimpan dibulatkan');
        $this->assertLessThan(2e-9, abs(self::nilai($u13) - $tersimpan) / self::nilai($u13), 'beda relatif ~1,03e-9');
    }

    /** B11-T1: tabel produksi menaikkan uc dan U (arah aman); U95 tercetak tidak bergeser. */
    #[Group('menunggu-keputusan-tm')]
    public function test_b11_t1_tabel_produksi_menaikkan_u_tapi_u95_cetak_tetap(): void
    {
        $b = self::wb()['budget_set_point_1'];
        $r = self::hitung(self::wb()['titik'][0])['hasil'];

        $this->assertGreaterThan(self::nilai($b['uc']), (float) $r['ketidakpastian_gabungan']);
        $this->assertGreaterThan(self::nilai($b['U']), (float) $r['ketidakpastian_diperluas']);
        $this->assertLessThan(self::nilai($b['cmc']), (float) $r['ketidakpastian_diperluas'], 'U tetap di bawah CMC');
        $this->assertGreaterThan(1e-6, abs(self::nilai($b['k']) - (float) $r['faktor_cakupan_k']), 'k bergeser: selisih nyata');
    }

    /** B11-T2: lima titik hantu. Master mencetak Correction 30 ms; aplikasi tidak melahirkan baris. */
    #[Group('menunggu-keputusan-tm')]
    public function test_b11_t2_titik_hantu_master_mencetak_30_ms_aplikasi_menolak(): void
    {
        $hantu = array_filter(self::wb()['titik'], static fn (array $t): bool => $t['titik_hantu']);
        $this->assertCount(5, $hantu);

        foreach ($hantu as $t) {
            $this->assertSame('30', $t['sertifikat']['koreksi'][3]['teks'], "titik {$t['titik_ke']} master W");
            $r = self::hitung($t);
            $this->assertNull($r['hasil']);
            $this->assertNotSame('', trim((string) $r['alasan']));
        }
    }

    /** W-3 MENUNGGU: teks k `V29` General tidak diemulasi; nilainya diadu lewat budget versi master. */
    #[Group('menunggu-keputusan-tm')]
    public function test_w3_k_general_tidak_diadu_teksnya(): void
    {
        $k = self::wb()['sertifikat']['k'];

        $this->assertSame('General', $k['format']);
        $this->assertNull($k['teks']);
        $this->assertSame('0.000', (new TimerStopwatchProfile)->formatKolomSertifikat(self::sesi(), 60.0)['k']);
        $this->assertSame("='PERHITUNGAN U95%'!AC17", self::wb()['sertifikat']['rumus_k']);
    }

    /** B11-T3 MENUNGGU: Set Point 2..10 `#REF!` di master; hanya satu budget yang bisa diadu. */
    #[Group('menunggu-keputusan-tm')]
    public function test_b11_t3_set_point_lain_ref_di_master(): void
    {
        $galat = self::wb()['galat_kolom_ac_lembar_u95'];

        $this->assertCount(21, $galat);
        foreach ($galat as $g) {
            $this->assertSame('#REF!', $g['galat'], $g['sel']);
        }
    }
}

/** Tabel waktu versi master: drift 4 baris berrumus dan uHRTB dua operator (`N23 = MAX(N21:N22)`). */
class TabelStandarWaktuVersiMasterB11 extends TabelStandarWaktu
{
    public function driftMs(bool $lengkap = true): float
    {
        return parent::driftMs(lengkap: false);
    }

    public function uHumanReactionRata(bool $lengkap = true): float
    {
        return parent::uHumanReactionRata(lengkap: false);
    }
}
