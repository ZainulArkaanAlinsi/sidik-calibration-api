<?php

namespace Tests\Feature\Paritas;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\TimbanganCalculator;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Timbangan gram REVISI 29 Mei 2026 (B11-TB2): `(New) Master Olda Timbangan gram.xlsm2.xlsm`
 * (sha256 12 awal `7b288cdbede9`) lawan gram lama (`ce1a3936a59d`). Fixture
 * `tests/Fixtures/paritas/timbangan-gram-revisi-29mei.json` (`docs/skrip/gen-fixture-timbangan-gram-revisi-29mei.py`):
 * nilai-cache sel antara (Sr, Sres, ui, uc, veff, k, U hitung, U95) tiap titik, STDEV keterulangan, dan LOP.
 *
 * Saklar `timbangan.revisi_gram_29mei` (penetapan pemilik 11 Des 2026, `berlaku_mulai` 2026-12-11): sesi bertanggal
 * sebelumnya tetap memakai gram lama, jadi sertifikat terbit tidak bergeser.
 *
 * Perubahan revisi (`FORM VALIDASI!E67`): (1) STDEV keterulangan atas deviasi bernilai nol (`FC!E99:E109`);
 * (2) Sr budget koreksi dari STDEV keterulangan Middle/Maximum (`Correction!N8`, `N34` ... `N242`), "cek" jatuh ke
 * Sres (`J19`); (3) pembulatan resolusi / 3,4641 (`Correction!J20`, `K20`); (4) difference LP terhadap Center
 * (`FC!D133:D137`, range tidak berubah).
 */
#[Group('paritas')]
class ParitasTimbanganGramRevisiTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;

    private const SEBELUM = '2026-12-10';

    private const SESUDAH = '2026-12-11';

    /**
     * Titik 9: master gram masih memuat T6 (`Correction!B214 = 'PERHITUNGAN FC'!B76` membaca baris keping 20 g, bukan
     * 45 g, sehingga drift 5,53e-6 menggantikan drift keping yang benar). Revisi 29 Mei tidak memperbaikinya.
     * Aplikasi menghitung benar, jadi tidak lebih kecil dari master.
     */
    private const RUSAK = 9;

    protected function setUp(): void
    {
        parent::setUp();
        ParameterKeputusanMetode::lupakan();
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function fx(string $tag): array
    {
        return self::fixtureParitas('timbangan-gram-revisi-29mei')[$tag];
    }

    /** @return array<string, mixed> */
    private static function hitung(string $tanggal): array
    {
        static $sesi = null;
        $sesi ??= json_decode((string) file_get_contents(database_path('data/sesi-master-timbangan.json')), true);
        $m = $sesi['gram'];
        unset($m['_harap'], $m['_budget'], $m['_sesi']);

        return app(ParameterKeputusanMetode::class)->untukTanggal($tanggal, fn (): array => (new TimbanganCalculator)->hitung($m));
    }

    public function test_saklar_berlaku_mulai_11_des_sesi_lama_tidak_bergeser(): void
    {
        $gerbang = app(ParameterKeputusanMetode::class);

        $this->assertSame('lama', $gerbang->nilai(TimbanganCalculator::PARAMETER_REVISI_GRAM_29MEI, '2026-12-10'));
        $this->assertSame('revisi_29mei', $gerbang->nilai(TimbanganCalculator::PARAMETER_REVISI_GRAM_29MEI, '2026-12-11'));
    }

    public function test_sesi_sebelum_berlaku_mulai_sama_dengan_gram_lama(): void
    {
        $h = self::hitung(self::SEBELUM);

        foreach (self::fx('lama')['titik'] as $i => $ex) {
            $t = $h['titik'][$i];
            $ke = $i + 1;
            if ($ke === self::RUSAK) {
                $this->assertGreaterThanOrEqual((float) $ex['koreksi']['u_hitung']['nilai'], (float) $t['u95_koreksi_hitung'] + 1e-15, 'lama t9: T6');

                continue;
            }

            $this->assertUSamaExcel($ex['koreksi']['u95'], (float) $t['u95_koreksi'], "lama t{$ke} U95 koreksi");
            $this->assertUSamaExcel($ex['koreksi']['u_hitung'], (float) $t['u95_koreksi_hitung'], "lama t{$ke} U hitung koreksi");
        }

        $this->assertSamaExcel(self::fx('lama')['lop']['lop'], (float) $h['lop'], 'lama LOP');
    }

    public function test_stdev_keterulangan_dan_lop_sama_dengan_revisi(): void
    {
        $h = self::hitung(self::SESUDAH);
        $ex = self::fx('revisi_29mei');

        $this->assertSamaExcel($ex['keterulangan']['stdev_middle'], (float) $h['keterulangan']['stdev_mid'], 'FC!E109');
        $this->assertSamaExcel($ex['keterulangan']['stdev_maximum'], (float) $h['keterulangan']['stdev_maks'], 'FC!H109');
        $this->assertSamaExcel($ex['keterulangan']['stdev_terbesar'], (float) $h['keterulangan']['stdev_terbesar'], 'FC!H111');
        $this->assertSamaExcel($ex['lop']['lop'], (float) $h['lop'], 'SERTIFIKAT!M46 LOP');
    }

    public function test_budget_koreksi_tiap_titik_sama_dengan_revisi(): void
    {
        $h = self::hitung(self::SESUDAH);
        $this->assertCount(10, $h['titik']);

        foreach (self::fx('revisi_29mei')['titik'] as $i => $ex) {
            $t = $h['titik'][$i];
            $ke = $i + 1;
            $k = $ex['koreksi'];
            $komp = collect($t['budget_koreksi'])->keyBy('sumber');

            if ($ke === self::RUSAK) {
                $this->assertGreaterThanOrEqual((float) $k['uc']['nilai'], (float) $t['uc_koreksi'] + 1e-15, 't9: T6, aplikasi tidak lebih kecil');
                $this->assertGreaterThanOrEqual((float) $k['u_hitung']['nilai'], (float) $t['u95_koreksi_hitung'] + 1e-15, 't9: T6');
                $this->assertSamaExcel($k['u95'], (float) $t['u95_koreksi'], 't9 U95 sertifikat koreksi (lantai CMC menang)');

                continue;
            }

            $this->assertSamaExcel($k['titik_ukur'], (float) $t['titik_ukur'], "t{$ke} titik ukur");
            $this->assertSamaExcel($k['u_keterulangan'], (float) $komp['repeatability']['u'], "t{$ke} Correction!O19 keterulangan");
            $this->assertSamaExcel($k['vi_keterulangan'], (float) $komp['repeatability']['vi'], "t{$ke} Correction!M19 vi");
            $this->assertSamaExcel($k['u_pembulatan'], (float) $komp['rounding']['u'], "t{$ke} Correction!O20 pembulatan");
            $this->assertSamaExcel($k['uc'], (float) $t['uc_koreksi'], "t{$ke} uc koreksi");
            $this->assertSamaExcel($k['veff'], (float) $t['veff_koreksi'], "t{$ke} veff koreksi", rel: 1e-9);
            $this->assertKSamaExcel($k['k'], (float) $t['k_koreksi'], "t{$ke} k koreksi");
            $this->assertUSamaExcel($k['u_hitung'], (float) $t['u95_koreksi_hitung'], "t{$ke} U hitung koreksi");
            $this->assertUSamaExcel($k['u95'], (float) $t['u95_koreksi'], "t{$ke} U95 sertifikat koreksi");
        }
    }

    public function test_budget_penimbangan_tiap_titik_sama_dengan_revisi(): void
    {
        $h = self::hitung(self::SESUDAH);

        foreach (self::fx('revisi_29mei')['titik'] as $i => $ex) {
            $t = $h['titik'][$i];
            $ke = $i + 1;
            $p = $ex['penimbangan'];

            if ($ke === self::RUSAK) {
                $this->assertGreaterThanOrEqual((float) $p['uc']['nilai'], (float) $t['uc_penimbangan'] + 1e-15, 't9: T6, aplikasi tidak lebih kecil');
                $this->assertSamaExcel($p['u95'], (float) $t['u95_penimbangan'], 't9 U95 sertifikat penimbangan (lantai CMC menang)');

                continue;
            }

            $this->assertSamaExcel($p['uc'], (float) $t['uc_penimbangan'], "t{$ke} uc penimbangan");
            $this->assertSamaExcel($p['veff'], (float) $t['veff_penimbangan'], "t{$ke} veff penimbangan", rel: 1e-9);
            $this->assertKSamaExcel($p['k'], (float) $t['k_penimbangan'], "t{$ke} k penimbangan");
            $this->assertUSamaExcel($p['u_hitung'], (float) $t['u95_penimbangan_hitung'], "t{$ke} U hitung penimbangan");
            $this->assertUSamaExcel($p['u95'], (float) $t['u95_penimbangan'], "t{$ke} U95 sertifikat penimbangan");
        }
    }

    /** Sebelum dan sesudah untuk satu titik (titik 1): U hitung koreksi 0,000573 -> 0,0000994 g; U95 cetak 0,00057 g. */
    public function test_titik_1_sebelum_sesudah_u_hitung_koreksi(): void
    {
        $sebelum = self::hitung(self::SEBELUM)['titik'][0];
        $sesudah = self::hitung(self::SESUDAH)['titik'][0];

        $this->assertEqualsWithDelta(0.0005729798211108653, (float) $sebelum['u95_koreksi_hitung'], 1e-12);
        $this->assertEqualsWithDelta(9.937798363002878e-05, (float) $sesudah['u95_koreksi_hitung'], 1e-14);
        $this->assertEqualsWithDelta(0.00057, (float) $sesudah['u95_koreksi'], 1e-12);
    }
}
