<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\PistonVolumeCalculator as K;
use App\Services\Calibration\Profiles\BuretDigitalProfile;
use App\Services\Calibration\TabelStandarPistonVolume as Tabel;
use App\Services\GumCalculator;
use App\Services\KondisiLingkungan;
use App\Support\Angka;
use App\Support\PistonVolumeMentah as M;
use App\Support\TataLetakSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\TestCase;

/**
 * PARITAS Piston Volume Graduated (Buret Digital Hand Driven 50 mL, `Master Olah Data_Graduated Piston Volume`, tiga
 * titik 2/4/10 mL): aplikasi lawan workbook lab, tahap demi tahap. Fixture `tests/Fixtures/paritas/piston-volume-graduated.json`,
 * dibangun `docs/skrip/gen-fixture-paritas-piston-volume-graduated.py` dari nilai-cache workbook (rantai direkonstruksi
 * dari sel dasar; k dan U ikut toleransi TINV Excel, 1e-9).
 *
 * Titik panggil: `PistonVolumeProfile::hitungPerGrup()` (jalur preview, simpan, `CalibrationValidator`, dan
 * `HitungUlangSesi`) untuk angka akhir; `PistonVolumeCalculator::hitungSesi()` untuk tiap tahap antara. Budget master
 * diadu dengan MODE_MASTER (meniru `P87`), angka yang diterbitkan memakai MODE_BENAR (pertanyaan lab V-9, G-9).
 *
 * Yang dikunci menunggu TM (nomor di `docs/paritas-piston-volume-graduated.md`):
 *  PVG-1 CATATAN/HIPOTETIS: indeks dan koreksi tekanan `PERHITUNGAN!H19` mencocokkan kelembaban (`G17`), bukan tekanan (`G19`);
 *        sampel ini kebetulan sama (pertanyaan lab V-22).
 *  PVG-2 MENUNGGU: koefisien sensitivitas `H38`, `H40`, `H41` bukan turunan V20 (V-19); aplikasi menyalin master.
 *  PVG-3 SELISIH: `P87` master salah kurung (V-9, G-9); uc dan veff aplikasi bergeser 1,3e-4 relatif, angka cetak tidak.
 */
#[Group('paritas')]
class ParitasPistonVolumeGraduatedTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use RefreshDatabase;

    private const SAMPEL = ['PG-50'];

    private const LUTRON = 'Thermobarometer Lutron';

    private const SUB_JENIS = ['Hand Driven' => Tabel::HAND_DRIVEN, 'Motor Driven' => Tabel::MOTOR_DRIVEN];

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanAnalitik([], thermohygro: true);
    }

    /** @return array<string, mixed> */
    private static function s(string $kunci): array
    {
        return self::fixtureParitas('piston-volume-graduated')['sampel'][$kunci];
    }

    /** @return array<string, array{string}> */
    public static function sampel(): array
    {
        return array_combine(self::SAMPEL, array_map(static fn (string $k): array => [$k], self::SAMPEL));
    }

    private function alat(array $s): Equipment
    {
        $jenis = $s['alat']['jenis']['nilai'];

        return Equipment::factory()->create([
            'organization_id' => 1,
            'equipment_category_id' => $this->kategoriAnalitik->id,
            'nama_alat' => $jenis,
            'nama_alat_kemampuan' => $jenis,
            'satuan' => $s['alat']['satuan']['nilai'],
        ]);
    }

    /**
     * Blok `spesifikasi_alat.piston` seperti lembar kerja mengisinya.
     *
     * @return array<string, mixed>
     */
    private function blokPiston(array $s): array
    {
        $a = $s['alat'];

        return [
            'keluarga' => K::GRADUATED,
            'sub_jenis' => self::SUB_JENIS[$a['pemindahan']['nilai']],
            'satuan' => $a['satuan']['nilai'],
            'kapasitas' => self::nilai($a['kapasitas_ml']),
            'timbangan' => $a['neraca']['nilai'],
        ];
    }

    /** @return array<string, mixed> masukan `PistonVolumeCalculator::hitungSesi()` */
    private function masukan(array $s): array
    {
        $m = $s['masukan_diketik'];
        $blok = $this->blokPiston($s);

        return [
            'keluarga' => $blok['keluarga'],
            'jenis' => Tabel::BURET_DIGITAL,
            'sub_jenis' => $blok['sub_jenis'],
            'satuan' => $blok['satuan'],
            'kapasitas' => $blok['kapasitas'],
            'timbangan' => $blok['timbangan'],
            'suhu_ruang' => $m['suhu_ruang_awal_akhir_c']['nilai'],
            'kelembaban' => $m['kelembaban_awal_akhir_pct']['nilai'],
            'tekanan_udara' => $m['tekanan_awal_akhir_hpa']['nilai'],
            'titik' => array_map(static fn (array $t): array => [
                'label' => $t['label']['nilai'],
                'nominal' => self::nilai($t['nominal']),
                'kumulatif' => $t['massa_kumulatif_g']['nilai'],
                'suhu_air' => $t['suhu_air_baca_c']['nilai'],
                'penguapan' => 0.0,
            ], $s['titik']),
        ];
    }

    /** @return array<string, mixed> hasil penuh `hitungSesi()`; titiknya di `per_titik[0..2]` (MIN, MID, MAX) */
    private function hitungSesi(string $kunci, string $mode): array
    {
        return (new K)->hitungSesi($this->masukan(self::s($kunci)), $mode);
    }

    /**
     * Satu sampel lewat jalur produksi: profil dari registry, `hitungPerGrup()`, tiga grup titik.
     *
     * @return list<array<string, mixed>> baris `hitungan` per titik (MIN, MID, MAX)
     */
    private function hitungProduksi(string $kunci): array
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];
        $alat = $this->alat($s);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);

        $grup = array_map(fn (array $t, int $i): array => [
            'titik_ke' => $i + 1,
            'titik_ukur' => self::nilai($t['nominal']),
            'konteks' => [
                'spesifikasi_alat' => [M::KUNCI_SESI => $this->blokPiston($s)],
                'suhu_awal' => $m['suhu_ruang_awal_akhir_c']['nilai'][0], 'suhu_akhir' => $m['suhu_ruang_awal_akhir_c']['nilai'][1],
                'kelembaban_awal' => $m['kelembaban_awal_akhir_pct']['nilai'][0], 'kelembaban_akhir' => $m['kelembaban_awal_akhir_pct']['nilai'][1],
                'tekanan_awal' => $m['tekanan_awal_akhir_hpa']['nilai'][0], 'tekanan_akhir' => $m['tekanan_awal_akhir_hpa']['nilai'][1],
                M::KONTEKS_KUMULATIF => $t['massa_kumulatif_g']['nilai'],
                M::KONTEKS_SUHU_AIR => $t['suhu_air_baca_c']['nilai'],
            ],
        ], $s['titik'], array_keys($s['titik']));

        $hasil = $profil->hitungPerGrup($grup, $alat);

        $this->assertNotNull($hasil, "{$kunci}: profil harus menghitung");
        $this->assertSame([], $hasil['belum_dihitung'], "{$kunci}: tidak ada titik ditahan");
        $this->assertCount(3, $hasil['hitungan'], "{$kunci}: tiga baris hitungan");

        return $hasil['hitungan'];
    }

    /** @param array{sel: list<string>, nilai: list<float|int>} $excel */
    private function assertDeretSama(array $excel, array $aplikasi, string $tahap): void
    {
        $this->assertCount(count($excel['nilai']), $aplikasi, "{$tahap}: jumlah anggota");

        foreach (array_values($excel['nilai']) as $i => $nilai) {
            $this->assertSamaExcel(['sel' => $excel['sel'][$i], 'nilai' => $nilai], (float) array_values($aplikasi)[$i], "{$tahap}[{$i}]");
        }
    }

    // ------------------------------------------------------------------ konstanta

    /**
     * Konstanta aplikasi = sel workbook: neraca (`DATABASE!AD15`, `AB15`), U95 termometer dan sensor (`PERHITUNGAN U95%!H13`,
     * `H17`), densitas anak timbangan dan koefisien muai (`PERHITUNGAN!H100`, `H101`), dan CMC tabel (`J48`).
     */
    #[DataProvider('sampel')]
    public function test_konstanta_aplikasi_sama_dengan_workbook(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $neraca = Tabel::timbangan($s['alat']['neraca']['nilai']);
        $konstanta = Tabel::konstanta();
        $kapasitas = self::nilai($s['alat']['kapasitas_ml']);

        $this->assertNotNull($neraca, "{$kunci}: neraca ada di tabel standar");
        $this->assertSamaExcel($b['neraca']['resolusi_g'], (float) $neraca['resolusi'], "{$kunci}: resolusi neraca (AD15)");
        $this->assertSamaExcel($b['neraca']['u95_neraca_g'], (float) $neraca['u95'], "{$kunci}: U95 neraca (AB15)");

        $this->assertSamaExcel($b['suhu']['u95_termometer'], Tabel::u95Termometer(), "{$kunci}: U95 termometer (H13)");
        $this->assertSamaExcel($b['suhu']['u95_sensor'], Tabel::u95Sensor(), "{$kunci}: U95 sensor (H17)");

        $this->assertSamaExcel($s['hitung']['rho_anak_timbangan'], (float) $konstanta['densitas_anak_timbangan'], "{$kunci}: densitas anak timbangan (H100)");
        $this->assertSamaExcel($s['hitung']['gamma'], (float) $konstanta['koefisien_muai'], "{$kunci}: koefisien muai (H101)");

        $this->assertSamaExcel($b['cmc'], (float) Tabel::cmc(Tabel::BURET_DIGITAL, $kapasitas), "{$kunci}: CMC tabel (J48)");
    }

    public function test_profil_terpilih_untuk_buret_digital(): void
    {
        $registry = app(CalibrationProfileRegistry::class);

        foreach (self::SAMPEL as $kunci) {
            $this->assertInstanceOf(BuretDigitalProfile::class, $registry->untukAlat($this->alat(self::s($kunci))), "{$kunci}: profil menurut jenis alat");
        }
    }

    // ------------------------------------------------------------------ tahap antara

    /**
     * Per titik: massa per pemindahan (selisih kumulatif), rata-rata dan STDEV (`H53`, `H54`), suhu air terkoreksi
     * (indeks tabel, koreksi meter dan sensor, `H61:H67`), densitas air Tanaka (`H85`), V20 (`H102`) dan deviasinya
     * (`H103`, `H104`); sekali per sesi densitas udara (`H99`), dari nilai mentah yang sama dengan sel master.
     */
    #[DataProvider('sampel')]
    public function test_massa_suhu_densitas_dan_v20_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $hasil = $this->hitungSesi($kunci, K::MODE_BENAR);

        $this->assertCount(3, $hasil['per_titik'], "{$kunci}: tiga titik");
        $this->assertSamaExcel($s['hitung']['rho_udara'], $hasil['rho_udara'], "{$kunci}: densitas udara (H99)");

        foreach ($s['titik'] as $i => $t) {
            $p = $hasil['per_titik'][$i];
            $nama = "{$kunci} {$t['label']['nilai']}";

            $this->assertSame($t['label']['nilai'], $p['label'], "{$nama}: label titik");
            $this->assertDeretSama($t['massa_pemindahan_g'], $p['m'], "{$nama}: massa per pemindahan");
            $this->assertSamaExcel($t['massa_rata_rata_g'], $p['m_rata'], "{$nama}: massa rata-rata (H53)");
            $this->assertSamaExcel($t['stdev_massa_g'], $p['stdev'], "{$nama}: STDEV massa (H54)");

            $this->assertSamaExcel($t['suhu_air_baca_rata_rata_c'], $p['suhu_rata_baca'], "{$nama}: suhu air terbaca rata-rata (H61)");
            $this->assertSamaExcel($t['suhu_indeks_c'], (float) $p['indeks_suhu'], "{$nama}: titik indeks suhu (H62)");
            $this->assertSamaExcel($t['koreksi_meter_c'], $p['koreksi_meter'], "{$nama}: koreksi meter (H63)");
            $this->assertSamaExcel($t['koreksi_sensor_c'], $p['koreksi_sensor'], "{$nama}: koreksi sensor (H64)");
            $this->assertDeretSama($t['suhu_air_terkoreksi_c'], $p['t_terkoreksi'], "{$nama}: suhu air terkoreksi");
            $this->assertSamaExcel($t['suhu_rata_rata_c'], $p['t_rata'], "{$nama}: suhu air rata-rata (H67)");

            $this->assertDeretSama($t['rho_air_ulangan'], $p['rho_air_titik'], "{$nama}: densitas air per bacaan");
            $this->assertSamaExcel($t['rho_air_rata_rata'], $p['rho_air'], "{$nama}: densitas air rata-rata (H85)");

            $this->assertSamaExcel($t['v20'], $p['V20'], "{$nama}: V20 (H102)");
            $this->assertSamaExcel($t['deviasi_ml'], $p['deviasi'], "{$nama}: V20 - nominal dalam mL (H103)");
            $this->assertSamaExcel($t['deviasi_ul'], $p['deviasi_ul'], "{$nama}: V20 - nominal dalam µL (H104)");
        }
    }

    /**
     * Tujuh baris budget (`PERHITUNGAN U95%!A36:K42`): U, pembagi, vi, ui, ci, ui*ci, kuadrat, pangkat empat per vi,
     * dan masukan antaranya (u massa `F30`, u suhu `H25`, rentang suhu `H21`, selisih densitas air `H86`, `P87`,
     * acuan `J3:J8`). MODE_MASTER, karena `P87` master salah kurung (PVG-3); mode benar diadu di tes PVG-3.
     */
    #[DataProvider('sampel')]
    public function test_tujuh_komponen_budget_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $hasil = $this->hitungSesi($kunci, K::MODE_MASTER);
        $komponen = $hasil['komponen'];

        $this->assertCount(7, $komponen, "{$kunci}: tujuh komponen");

        $this->assertSamaExcel($b['neraca']['u_stdev_g'], $hasil['maks_stdev'] / 2, "{$kunci}: u STDEV massa (F28)");
        $this->assertSamaExcel($b['neraca']['u_massa_g'], $hasil['U_massa'], "{$kunci}: U massa (F30)");
        $this->assertSamaExcel($b['suhu']['rentang_c'], $hasil['delta_suhu'], "{$kunci}: rentang suhu (H21)");
        $this->assertSamaExcel($b['suhu']['u_suhu_c'], $hasil['U_suhu'], "{$kunci}: U suhu (H25)");
        $this->assertSamaExcel($s['hitung']['delta_rho_air'], $hasil['delta_rho'], "{$kunci}: selisih densitas air (H86)");
        $this->assertSamaExcel($s['hitung']['u_rho_air_p87'], $hasil['U_rho'], "{$kunci}: U densitas air (P87)");

        foreach (['J3' => 'massa_j3', 'J4' => 'rho_udara_j4', 'J5' => 'rho_air_j5', 'J6' => 'rho_anak_timbangan_j6', 'J7' => 'suhu_air_j7', 'J8' => 'gamma_j8'] as $acuan => $kolom) {
            $this->assertSamaExcel($b['masukan'][$kolom], $hasil['acuan'][$acuan], "{$kunci}: acuan {$acuan}");
        }

        foreach ($b['baris'] as $i => $baris) {
            $k = $komponen[$i];
            $nama = "{$kunci}: baris ".($i + 1);

            $this->assertSame($baris['nama']['nilai'], $k['keterangan'], "{$nama}: nama");
            $this->assertSame(['Normal' => 'normal', 'Rectangular' => 'persegi'][$baris['distribusi']['nilai']], $k['distribusi'], "{$nama}: distribusi (C)");
            $this->assertSamaExcel($baris['u_diperluas'], $k['U'], "{$nama}: U (D)");
            $this->assertSamaExcel($baris['pembagi'], $k['pembagi'], "{$nama}: pembagi (E)");
            $this->assertSamaExcel($baris['vi'], (float) $k['vi'], "{$nama}: vi (F)");
            $this->assertSamaExcel($baris['ui'], $k['u'], "{$nama}: ui (G)");
            $this->assertSamaExcel($baris['ci'], $k['ci'], "{$nama}: ci (H)");
            $this->assertSamaExcel($baris['uici'], $k['uici'], "{$nama}: ui*ci (I)");
            $this->assertSamaExcel($baris['uici_kuadrat'], $k['uici'] ** 2, "{$nama}: (ui*ci)^2 (J)");
            $this->assertSamaExcel($baris['uici_pangkat4_per_vi'], $k['uici'] ** 4 / $k['vi'], "{$nama}: (ui*ci)^4/vi (K)");
        }
    }

    /** `uc`, `veff`, `k` (TINV), U, dan lantai CMC (`J49 = MAX(I47, J48)`), MODE_MASTER. */
    #[DataProvider('sampel')]
    public function test_uc_veff_k_u_dan_lantai_cmc_sama(string $kunci): void
    {
        $b = self::s($kunci)['budget'];
        $hasil = $this->hitungSesi($kunci, K::MODE_MASTER);

        $jumlahKuadrat = array_sum(array_map(static fn (array $k): float => $k['uici'] ** 2, $hasil['komponen']));
        $jumlahK = array_sum(array_map(static fn (array $k): float => $k['uici'] ** 4 / $k['vi'], $hasil['komponen']));

        $this->assertSamaExcel($b['jumlah_uici_kuadrat'], $jumlahKuadrat, "{$kunci}: jumlah (ui*ci)^2 (J43)");
        $this->assertSamaExcel($b['jumlah_k'], $jumlahK, "{$kunci}: jumlah K (K43)");
        $this->assertSamaExcel($b['uc'], $hasil['uc'], "{$kunci}: uc (I44)");
        $this->assertSamaExcel($b['veff'], (float) $hasil['veff'], "{$kunci}: veff (I45)");
        $this->assertKSamaExcel($b['k'], $hasil['k'], "{$kunci}: k (I46)");
        $this->assertUSamaExcel($b['u'], $hasil['U'], "{$kunci}: U (I47)");
        $this->assertSamaExcel($b['cmc'], (float) $hasil['cmc'], "{$kunci}: CMC (J48)");
        $this->assertUSamaExcel($b['u_cetak'], $hasil['u95'], "{$kunci}: U cetak = MAX(U, CMC) (J49)");
        $this->assertGreaterThan($hasil['U'], (float) $hasil['cmc'], "{$kunci}: lantai CMC yang menang");
    }

    // ------------------------------------------------------------------ jalur produksi

    /**
     * Satu jalur: `hitungPerGrup()` (dipakai preview, simpan, validator, hitung ulang) memberi V20, error, koreksi,
     * uc, veff, k, dan U yang SAMA persis (`assertSame`) dengan `hitungSesi()` MODE_BENAR, dan V20, error, k, serta
     * U cetaknya sama dengan sel master. uc dan veff sengaja tidak diadu ke `I44` dan `I45`: master salah kurung
     * (PVG-3). Jejak `versi_master` membawa angka yang meniru master, dan angka itu harus sama dengan sel master.
     */
    #[DataProvider('sampel')]
    public function test_jalur_produksi_v20_u_dan_k_sama_dengan_workbook(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $baris = $this->hitungProduksi($kunci);
        $benar = $this->hitungSesi($kunci, K::MODE_BENAR);

        foreach ($baris as $i => $h) {
            $t = $s['titik'][$i];
            $p = $benar['per_titik'][$i];
            $jejak = $h['type_b_components'];
            $versiMaster = $jejak['versi_master'];
            $nama = "{$kunci} {$t['label']['nilai']}";

            $this->assertSame($i + 1, $h['titik_ke'], "{$nama}: urutan titik");
            $this->assertSame($p['V20'], $h['rata_rata'], "{$nama}: V20 jalur produksi = hitungSesi");
            $this->assertSame($p['deviasi'], $h['error'], "{$nama}: error = deviasi");
            $this->assertSame(-$p['deviasi'], $h['koreksi'], "{$nama}: koreksi tersimpan = nominal - V20");
            $this->assertSame($benar['uc'], $h['ketidakpastian_gabungan'], "{$nama}: uc");
            $this->assertSame($benar['veff'], $h['derajat_kebebasan_efektif'], "{$nama}: veff");
            $this->assertSame($benar['k'], $h['faktor_cakupan_k'], "{$nama}: k");
            $this->assertSame($benar['u95'], $h['ketidakpastian_diperluas'], "{$nama}: U cetak");

            $this->assertSamaExcel($t['v20'], $h['rata_rata'], "{$nama}: V20 tersimpan (H102)");
            $this->assertSamaExcel($t['deviasi_ml'], $h['error'], "{$nama}: error tersimpan (H103)");
            $this->assertKSamaExcel($b['k'], (float) $h['faktor_cakupan_k'], "{$nama}: k tersimpan (I46)");
            $this->assertUSamaExcel($b['u_cetak'], (float) $h['ketidakpastian_diperluas'], "{$nama}: U cetak tersimpan (J49)");

            $this->assertUSamaExcel($b['u'], $versiMaster['u_hitung_ml'], "{$nama}: versi_master U (I47)");
            $this->assertUSamaExcel($b['u_cetak'], $versiMaster['u95'], "{$nama}: versi_master U cetak (J49)");
            $this->assertSamaExcel($b['cmc'], (float) $versiMaster['cmc_ml'], "{$nama}: versi_master CMC (J48)");
            $this->assertSamaExcel($s['hitung']['u_rho_air_p87'], $versiMaster['U_densitas_air'], "{$nama}: versi_master U densitas air (P87)");
            $this->assertSamaExcel($t['v20'], $versiMaster['V20_ml_titik_ini'], "{$nama}: versi_master V20 (H102)");

            $this->assertSame([], $jejak['temuan_sesi'], "{$nama}: tidak ada temuan sesi");
            $this->assertSame([], $jejak['penyimpangan_terpicu'], "{$nama}: tidak ada penyimpangan master terpicu");
            $this->assertFalse($jejak['piston_budget']['di_luar_lampiran'], "{$nama}: kapasitas ada di pita CMC");
            $this->assertTrue($jejak['piston_budget']['lantai_cmc_menang'], "{$nama}: lantai CMC menang");
            $this->assertArrayHasKey('g9_densitas_air', $jejak['penyimpangan_master'], "{$nama}: G-9 tercatat di jejak");
        }
    }

    // ------------------------------------------------------------------ kondisi lingkungan

    /** @return array<string, mixed>|null tekanan lewat `KondisiLingkungan::hitung()` yang sama dengan suhu dan kelembaban */
    private function kondisiTekanan(float $awal, float $akhir): ?array
    {
        $sesi = new CalibrationSession;
        $sesi->forceFill(['tekanan_awal' => $awal, 'tekanan_akhir' => $akhir]);
        $sesi->setRelation('thermohygro', $this->standarSeeder(self::LUTRON));

        return app(KondisiLingkungan::class)->hitung($sesi, 'tekanan');
    }

    /**
     * Blok KONDISI LINGKUNGAN Thermobarometer Lutron (`PERHITUNGAN!G16:P19`): rata-rata, titik koreksi, koreksi,
     * delta, U95 standar, dan U95 sertifikat untuk suhu, kelembaban, dan tekanan. Data thermohygro dari seeder
     * produksi. Berbeda dari Fixed, `N19` membaca kolom tekanan yang benar (`DATABASE!N32`).
     */
    #[DataProvider('sampel')]
    public function test_kondisi_lingkungan_lutron_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];

        $this->assertSame(self::LUTRON, $m['termohigrometer']['nilai'], "{$kunci}: alat baca lingkungan di master");

        $app = [
            'suhu' => $this->kondisiLingkungan(self::LUTRON, 'suhu', ...$m['suhu_ruang_awal_akhir_c']['nilai']),
            'kelembaban' => $this->kondisiLingkungan(self::LUTRON, 'kelembaban', ...$m['kelembaban_awal_akhir_pct']['nilai']),
            'tekanan' => $this->kondisiTekanan(...$m['tekanan_awal_akhir_hpa']['nilai']),
        ];

        $kolom = [
            'average' => 'average', 'indexed_value' => 'indexed_value', 'koreksi' => 'correction', 'delta' => 'delta',
            'u95_std_th' => 'u95_std_th', 'u95_sertifikat' => 'u95_sertifikat',
        ];

        foreach ($app as $parameter => $hitung) {
            $this->assertNotNull($hitung, "{$kunci}: {$parameter} dihitung");

            foreach ($kolom as $kolomExcel => $kolomApp) {
                $this->assertSamaExcel($s['lingkungan'][$parameter][$kolomExcel], (float) $hitung[$kolomApp], "{$kunci}: {$parameter} {$kolomExcel}");
            }
        }
    }

    /**
     * Angka lingkungan yang TERCETAK di sertifikat (`SERTIFIKAT!U11:X13`): suhu dan kelembaban = rata-rata + koreksi,
     * tekanan = rata-rata pembacaan awal/akhir, ketidakpastian satu desimal. Dibangun lewat pintu yang sama dengan
     * `CertificateSnapshotBuilder`.
     */
    #[DataProvider('sampel')]
    public function test_angka_lingkungan_tercetak_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];
        $sert = $s['sertifikat'];
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));

        $suhu = $this->kondisiLingkungan(self::LUTRON, 'suhu', ...$m['suhu_ruang_awal_akhir_c']['nilai']);
        $rh = $this->kondisiLingkungan(self::LUTRON, 'kelembaban', ...$m['kelembaban_awal_akhir_pct']['nilai']);
        $th = $this->kondisiTekanan(...$m['tekanan_awal_akhir_hpa']['nilai']);

        $sesi = new CalibrationSession;
        $sesi->forceFill(['tekanan_awal' => $m['tekanan_awal_akhir_hpa']['nilai'][0], 'tekanan_akhir' => $m['tekanan_awal_akhir_hpa']['nilai'][1]]);
        $tekanan = $profil->tekananEnvSertifikat($sesi);

        $this->assertSamaExcel($sert['suhu_ruang'], $suhu['nilai_terkoreksi'], "{$kunci}: suhu ruang tercetak (nilai)");
        $this->assertSamaExcel($sert['kelembaban'], $rh['nilai_terkoreksi'], "{$kunci}: kelembaban tercetak (nilai)");
        $this->assertSamaExcel($sert['tekanan'], (float) $tekanan, "{$kunci}: tekanan tercetak (nilai)");

        $this->assertSame($sert['suhu_ruang']['teks'], self::keTitik(Angka::id($suhu['nilai_terkoreksi'], (int) $profil->desimalSuhuEnv())), "{$kunci}: teks suhu ruang");
        $this->assertSame($sert['kelembaban']['teks'], self::keTitik(Angka::id($rh['nilai_terkoreksi'], (int) $profil->desimalKelembabanEnv())), "{$kunci}: teks kelembaban");
        $this->assertSame($sert['tekanan']['teks'], self::keTitik(Angka::hasil($tekanan, 0)), "{$kunci}: teks tekanan");

        $this->assertSame($sert['u95_suhu_ruang']['teks'], self::keTitik(Angka::id($suhu['u95_sertifikat'], 1)), "{$kunci}: teks U95 suhu");
        $this->assertSame($sert['u95_kelembaban']['teks'], self::keTitik(Angka::id($rh['u95_sertifikat'], 1)), "{$kunci}: teks U95 kelembaban");
        $this->assertSame($sert['u95_tekanan']['teks'], self::keTitik(Angka::id($th['u95_sertifikat'], 1)), "{$kunci}: teks U95 tekanan");
    }

    // ------------------------------------------------------------------ angka cetak

    /** @return array<string, string> format sel master per kolom cetak (`SERTIFIKAT!E21`, `N21`, `S21`, `Q24`, `V25`) */
    private static function formatMaster(array $s): array
    {
        $c = $s['sertifikat'];

        return [
            'standar' => $c['nominal'][0]['format'],
            'uut' => $c['v20'][0]['format'],
            'koreksi' => $c['koreksi'][0]['format'],
            'u95' => $c['u95']['format'],
            'k' => $c['k']['format'],
        ];
    }

    private function sesiPiston(array $s): CalibrationSession
    {
        $sesi = new CalibrationSession;
        $sesi->forceFill(['spesifikasi_alat' => [M::KUNCI_SESI => $this->blokPiston($s)]]);

        return $sesi;
    }

    /**
     * Baris tabel hasil seperti `CertificateSnapshotBuilder` mengisinya untuk profil ini: standar = nominal, UUT = V20,
     * koreksi dengan tanda cetak profil, U95; format sel dari profil.
     *
     * @return list<array<string, string>> teks per kolom (titik desimal), per titik
     */
    private function teksCetak(string $kunci): array
    {
        $s = self::s($kunci);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));
        $teks = [];

        foreach ($this->hitungProduksi($kunci) as $i => $h) {
            $nominal = self::nilai($s['titik'][$i]['nominal']);

            $baris = [
                'standard_value' => $nominal,
                'unit_under_test' => $h['rata_rata'],
                'correction' => $profil->tandaKoreksiSertifikat() * $h['koreksi'],
                'u95' => $h['ketidakpastian_diperluas'],
                'desimal' => $profil->desimalSertifikat(),
                'desimal_u95' => $profil->desimalU95(),
                'tanda_nol' => $profil->tandaNolDicetak(),
                'standar_ringkas' => $profil->nolBelakangStandarDibuang(),
                'format' => TataLetakSertifikat::normalisasiFormat($profil->formatKolomSertifikat($this->sesiPiston($s), $nominal, $s['alat']['satuan']['nilai'])),
            ];

            foreach (['standar', 'uut', 'koreksi', 'u95'] as $kolom) {
                $teks[$i][$kolom] = self::keTitik(TataLetakSertifikat::teksSel($baris, $kolom, [], $profil->desimalSertifikat()));
            }
            $teks[$i]['k'] = self::keTitik(TataLetakSertifikat::teksK($baris, (float) $h['faktor_cakupan_k']));
        }

        return $teks;
    }

    /**
     * Format sel tabel hasil aplikasi = format sel master (`E21`, `N21`, `S21`, `Q24` `0.00`; `V25` `0`), dan angka
     * yang dicetaknya = teks yang dicetak master pada ketiga baris titik (Standard Value, Actual Volume, Correction,
     * U95, k), sampai digit cetak.
     */
    #[DataProvider('sampel')]
    public function test_format_dan_angka_cetak_sama_dengan_master(string $kunci): void
    {
        $s = self::s($kunci);
        $c = $s['sertifikat'];
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));

        foreach (['nominal', 'v20', 'koreksi'] as $kolom) {
            $this->assertCount(3, $c[$kolom], "{$kunci}: tiga baris cetak {$kolom}");
            $this->assertCount(1, array_unique(array_column($c[$kolom], 'format')), "{$kunci}: format {$kolom} sama di tiga baris");
        }

        $this->assertSame(
            self::formatMaster($s),
            $profil->formatKolomSertifikat($this->sesiPiston($s), self::nilai($s['titik'][0]['nominal']), $s['alat']['satuan']['nilai']),
            "{$kunci}: format sel tabel hasil",
        );

        foreach ($this->teksCetak($kunci) as $i => $teks) {
            $nama = "{$kunci} {$s['titik'][$i]['label']['nilai']}";

            $this->assertSame($c['nominal'][$i]['teks'], $teks['standar'], "{$nama}: Standard Value");
            $this->assertSame($c['v20'][$i]['teks'], $teks['uut'], "{$nama}: Actual Volume (V20)");
            $this->assertSame($c['koreksi'][$i]['teks'], $teks['koreksi'], "{$nama}: Correction");
            $this->assertSame($c['u95']['teks'], $teks['u95'], "{$nama}: U95");
            $this->assertSame($c['k']['teks'], $teks['k'], "{$nama}: k");
        }
    }

    // ------------------------------------------------------------------ selisih (menunggu keputusan TM)

    /**
     * CATATAN PVG-1 (HIPOTETIS) — indeks dan koreksi tekanan master (`PERHITUNGAN!H19`, `I19`) mencari baris tabel
     * `DATABASE!K32:K40` yang paling dekat dengan `G17` (rata-rata KELEMBABAN), bukan `G19` (rata-rata tekanan):
     * rujukan salin-tempel dari baris kelembaban. Semua nilai K32:K40 di atas 900 hPa, jadi master selalu memilih
     * baris pertama (931 hPa, koreksi 1,0). Sampel (933,15 hPa) dekat baris itu, jadi aplikasi (yang mencocokkan
     * tekanan) sama dengan master. Di sekitar 945 hPa master tetap 931/1,0 sedangkan baris terdekat 941,1/1,1.
     * `I19` dan `M19` tidak masuk budget maupun angka cetak. Pertanyaan lab V-22.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sampel')]
    public function test_catatan_pvg1_indeks_tekanan_master_mencocokkan_kelembaban(string $kunci): void
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];
        $l = $s['lingkungan'];
        $tekanan = $l['tekanan'];
        $indeks = $l['tabel_tekanan_indeks_hpa']['nilai'];
        $koreksi = $l['tabel_tekanan_koreksi_hpa']['nilai'];

        $terdekat = static function (float $acuan) use ($indeks): int {
            $selisih = array_map(static fn (float $k): float => abs($k - $acuan), $indeks);

            return (int) array_search(min($selisih), $selisih, true);
        };

        $this->assertStringContainsString('-G17)', $tekanan['rumus_indeks'], "{$kunci}: master H19 mencocokkan G17");
        $this->assertStringNotContainsString('G19', $tekanan['rumus_indeks'], "{$kunci}: master H19 tidak menyebut G19");
        $this->assertSame('=DATABASE!N32', $tekanan['rumus_u95_std_th'], "{$kunci}: N19 membaca kolom tekanan");

        $masterG17 = $terdekat(self::nilai($l['kelembaban']['average']));

        $this->assertSamaExcel($tekanan['indexed_value'], $indeks[$masterG17], "{$kunci}: tiruan rumus master = H19");
        $this->assertSamaExcel($tekanan['koreksi'], $koreksi[$masterG17], "{$kunci}: tiruan rumus master = I19");

        $sampel = $this->kondisiTekanan(...$m['tekanan_awal_akhir_hpa']['nilai']);
        $this->assertSamaExcel($tekanan['indexed_value'], (float) $sampel['indexed_value'], "{$kunci}: sampel, aplikasi = master (titik indeks)");
        $this->assertSamaExcel($tekanan['koreksi'], (float) $sampel['correction'], "{$kunci}: sampel, aplikasi = master (koreksi)");

        $hipotesis = $this->kondisiTekanan(945.0, 945.0);
        $benar = $terdekat(945.0);

        $this->assertSame(931.0, (float) $indeks[$masterG17], 'hipotesis 945 hPa: master tetap di baris pertama');
        $this->assertSame(941.1, (float) $indeks[$benar], 'hipotesis 945 hPa: baris tekanan terdekat');
        $this->assertSamaHitungUlang((float) $indeks[$benar], (float) $hipotesis['indexed_value'], "{$kunci}: hipotesis 945 hPa, aplikasi memilih baris terdekat");
        $this->assertSamaHitungUlang((float) $koreksi[$benar], (float) $hipotesis['correction'], "{$kunci}: hipotesis 945 hPa, koreksi aplikasi");
        $this->assertGreaterThan(0.05, abs((float) $koreksi[$benar] - (float) $koreksi[$masterG17]), "{$kunci}: hipotesis 945 hPa, koreksi master berbeda");
    }

    /**
     * MENUNGGU PVG-2 — koefisien sensitivitas `H38` (densitas air), `H40` (suhu air), `H41` (koefisien muai) bukan
     * turunan V20, padahal tiga lainnya (`H36`, `H37`, `H39`) memang turunannya. Turunan dihitung beda hingga dari
     * rumus V20 pada `J3:J8`, yang sama dengan V20 titik MAX (`H102`). Aplikasi menyalin master
     * (`test_tujuh_komponen_budget_sama`), jadi paritas berlaku; yang menunggu TM adalah apakah masternya dibetulkan
     * (pertanyaan lab V-19). Dengan turunan sebenarnya U turun, tetapi tetap di bawah lantai CMC 0,023, jadi angka
     * cetak U95 ("0.02") tidak berubah.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sampel')]
    public function test_selisih_pvg2_ci_master_h38_h40_h41_bukan_turunan_v20(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $x = array_map(static fn (array $sel): float => self::nilai($sel), $b['masukan']);
        $v20 = static fn (array $a): float => $a['massa_j3'] / ($a['rho_air_j5'] - $a['rho_udara_j4'])
            * (1 - $a['rho_udara_j4'] / $a['rho_anak_timbangan_j6'])
            * (1 - $a['gamma_j8'] * ($a['suhu_air_j7'] - 20));
        $turunan = static function (string $peubah) use ($x, $v20): float {
            $h = abs($x[$peubah]) * 1e-5;

            return ($v20([...$x, $peubah => $x[$peubah] + $h]) - $v20([...$x, $peubah => $x[$peubah] - $h])) / (2 * $h);
        };

        $this->assertSamaHitungUlang(self::nilai($s['titik'][2]['v20']), $v20($x), "{$kunci}: rumus V20 di test = V20 titik MAX (H102)");

        $peubah = ['massa_j3', 'rho_udara_j4', 'rho_air_j5', 'rho_anak_timbangan_j6', 'suhu_air_j7', 'gamma_j8'];
        $benar = array_map($turunan, array_combine($peubah, $peubah));
        $ciMaster = array_map(static fn (array $baris): float => self::nilai($baris['ci']), $b['baris']);

        foreach ([0 => 'massa_j3', 1 => 'rho_udara_j4', 3 => 'rho_anak_timbangan_j6'] as $i => $p) {
            $this->assertEqualsWithDelta($benar[$p], $ciMaster[$i], abs($benar[$p]) * 1e-5, "{$kunci}: ci baris ".($i + 1).' memang turunan V20');
        }

        foreach ([2 => 'rho_air_j5', 4 => 'suhu_air_j7', 5 => 'gamma_j8'] as $i => $p) {
            $this->assertGreaterThan(0.05, abs($ciMaster[$i] / $benar[$p] - 1), "{$kunci}: ci baris ".($i + 1).' (H'.(36 + $i).') bukan turunan V20');
        }

        $baris = $b['baris'];
        $komponen = static fn (array $ci): array => array_map(static fn (array $r, float $c): array => [
            'u' => self::nilai($r['ui']), 'ci' => $c, 'vi' => self::nilai($r['vi']),
        ], $baris, $ci);

        $ciBenar = [$ciMaster[0], $ciMaster[1], $benar['rho_air_j5'], $ciMaster[3], $benar['suhu_air_j7'], $benar['gamma_j8'], $ciMaster[6]];
        $sebenarnya = (new GumCalculator)->agregasiBudget($komponen($ciBenar));
        $disalin = (new GumCalculator)->agregasiBudget($komponen($ciMaster));
        $cmc = self::nilai($b['cmc']);

        $this->assertUSamaExcel($b['u'], (float) $disalin['ketidakpastian_diperluas'], "{$kunci}: U dengan ci master = I47");
        $this->assertLessThan(25.0, (float) $sebenarnya['derajat_kebebasan_efektif'], "{$kunci}: veff dengan turunan sebenarnya");
        $this->assertLessThan((float) $disalin['ketidakpastian_diperluas'], (float) $sebenarnya['ketidakpastian_diperluas'], "{$kunci}: U dengan turunan sebenarnya lebih kecil");
        $this->assertLessThan($cmc, (float) $disalin['ketidakpastian_diperluas'], "{$kunci}: U master di bawah lantai CMC");
        $this->assertLessThan($cmc, (float) $sebenarnya['ketidakpastian_diperluas'], "{$kunci}: U sebenarnya di bawah lantai CMC");
        $this->assertSame('0.02', $s['sertifikat']['u95']['teks'], "{$kunci}: U cetak master");
        $this->assertSame('0.02', number_format(max((float) $sebenarnya['ketidakpastian_diperluas'], $cmc), 2, '.', ''), "{$kunci}: U cetak dengan turunan sebenarnya");
    }

    /**
     * SELISIH PVG-3 — `PERHITUNGAN!P87 = (SQRT(P86^2)+(H87^2))` salah kurung: yang dihitung master `|P86| + H87²`
     * (1,0002e-6), bukan `√(P86² + H87²)` (1,5069e-5). MODE_MASTER meniru master dan sama dengan sel; MODE_BENAR
     * (yang diterbitkan, V-9) menghitungnya benar. Akibatnya uc aplikasi 1,3e-4 relatif di atas `I44` dan veff
     * 42,774 lawan 42,752, tetapi `floor(veff)` sama (k sama) dan U masih di bawah lantai CMC, jadi U95 cetak
     * sama dengan master. V20, error, dan koreksi sama persis di kedua mode.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sampel')]
    public function test_selisih_pvg3_p87_master_salah_kurung_menggeser_uc_dan_veff(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $h = $s['hitung'];
        $p86 = self::nilai($h['u_tanaka_p86']);
        $h87 = self::nilai($h['u_rho_air_h87']);
        $master = $this->hitungSesi($kunci, K::MODE_MASTER);
        $benar = $this->hitungSesi($kunci, K::MODE_BENAR);

        $this->assertSame('=(SQRT(P86^2)+(H87^2))', $h['rumus_p87'], "{$kunci}: rumus master P87");
        $this->assertSamaHitungUlang(sqrt($p86 ** 2) + $h87 ** 2, self::nilai($h['u_rho_air_p87']), "{$kunci}: P87 = |P86| + H87^2");
        $this->assertSamaExcel($h['u_rho_air_p87'], $master['U_rho'], "{$kunci}: MODE_MASTER meniru P87");
        $this->assertSamaHitungUlang(sqrt($p86 ** 2 + $h87 ** 2), $benar['U_rho'], "{$kunci}: MODE_BENAR = akar jumlah kuadrat");

        foreach ($master['per_titik'] as $i => $p) {
            $this->assertSame($p['V20'], $benar['per_titik'][$i]['V20'], "{$kunci}: V20 titik {$p['label']} sama di kedua mode");
        }

        $selisihUc = abs($benar['uc'] / self::nilai($b['uc']) - 1);

        $this->assertGreaterThan(1e-5, $selisihUc, "{$kunci}: uc aplikasi berbeda dari I44");
        $this->assertLessThan(1e-3, $selisihUc, "{$kunci}: selisih uc kecil (terukur 1,3e-4)");
        $this->assertNotSame(self::nilai($b['veff']), (float) $benar['veff'], "{$kunci}: veff aplikasi berbeda dari I45");
        $this->assertSame(floor((float) $master['veff']), floor((float) $benar['veff']), "{$kunci}: derajat bebas tabel-t sama");
        $this->assertKSamaExcel($b['k'], $benar['k'], "{$kunci}: k sama");

        $this->assertLessThan((float) $benar['cmc'], (float) $benar['U'], "{$kunci}: U mode benar di bawah lantai CMC");
        $this->assertUSamaExcel($b['u_cetak'], $benar['u95'], "{$kunci}: U cetak sama dengan J49");
    }

    // ------------------------------------------------------------------ catatan master (tanpa selisih angka cetak)

    /**
     * Blok MPE tersembunyi master (`SERTIFIKAT!AC6:AF26`, di luar area cetak): kunci pencarian MPE `$AI$9`, `$AE$17`,
     * `$AE$23` menunjuk sel kosong (indeks sebenarnya di `AM9`, `AM17`, `AM23`), jadi MPE `AE10` dan status `AD12` di
     * tiga blok bernilai `#N/A` (G-4, pertanyaan lab V-6). `AE11` (|koreksi| µL) tetap terhitung dan harus sama dengan
     * |V20 - nominal| aplikasi. Aplikasi mencari MPE dari nominal titik di tabel sub-jenisnya (hanya nominal yang
     * ada di tabel), dan untuk Graduated menyimpan vonis usulan di jejak tanpa menerbitkannya.
     */
    #[DataProvider('sampel')]
    public function test_blok_mpe_tersembunyi_master_dan_aplikasi_tanpa_vonis(string $kunci): void
    {
        $s = self::s($kunci);
        $baris = $this->hitungProduksi($kunci);
        $subJenis = self::SUB_JENIS[$s['alat']['pemindahan']['nilai']];

        $mpeApp = [10.0, null, 30.0];
        $simple = ['NOT PASS', null, 'PASS'];
        $guarded = ['FAIL', null, 'FAIL'];
        $indeksMaster = [2.0, 5.0, 10.0];

        foreach ($baris as $i => $h) {
            $t = $s['titik'][$i];
            $mpe = $t['mpe_tersembunyi'];
            $jejak = $h['type_b_components'];
            $kes = $jejak['kesesuaian'];
            $nama = "{$kunci} {$t['label']['nilai']}";
            $nominal = self::nilai($mpe['nominal_ml']);

            $this->assertSame('#N/A', $mpe['mpe_ul']['galat'], "{$nama}: master MPE (AE10) #N/A");
            $this->assertSame('#N/A', $mpe['status']['galat'], "{$nama}: master status (AD12) #N/A");
            $this->assertSame($indeksMaster[$i], self::nilai($mpe['indeks']), "{$nama}: indeks sebenarnya di master (AM)");
            $this->assertSamaExcel($mpe['koreksi_mutlak_ul'], abs($jejak['piston_rantai']['deviasi_ul']), "{$nama}: |V20 - nominal| dalam µL (AE11)");

            $this->assertSame($mpeApp[$i], Tabel::mpe(Tabel::BURET_DIGITAL, $subJenis, $nominal), "{$nama}: MPE tabel aplikasi (µL)");
            $this->assertSame($simple[$i], $kes['vonis_usulan_simple'], "{$nama}: vonis usulan simple di jejak");
            $this->assertSame($guarded[$i], $kes['vonis_usulan_guarded'], "{$nama}: vonis usulan guarded di jejak");

            $this->assertNull($h['keputusan'], "{$nama}: aplikasi tidak memvonis");
            $this->assertNull($h['toleransi'], "{$nama}: tanpa toleransi");
            $this->assertFalse($kes['diterbitkan'], "{$nama}: vonis tidak diterbitkan");
        }

        $this->assertEqualsWithDelta(0.010, $baris[0]['type_b_components']['kesesuaian']['mpe'], 1e-15, "{$kunci}: MPE 2 mL dalam mL");
        $this->assertEqualsWithDelta(0.030, $baris[2]['type_b_components']['kesesuaian']['mpe'], 1e-15, "{$kunci}: MPE 10 mL dalam mL");
        $this->assertNull($baris[1]['type_b_components']['kesesuaian']['mpe'], "{$kunci}: 4 mL tidak ada di tabel MPE");
        $this->assertStringContainsString('MPE tidak tersedia', (string) $baris[1]['type_b_components']['kesesuaian']['alasan_tanpa_vonis'], "{$kunci}: alasan tertulis di jejak");
        $this->assertNull($baris[0]['type_b_components']['kesesuaian']['alasan_tanpa_vonis'], "{$kunci}: titik ber-MPE tanpa alasan penahan MPE");
    }

    /**
     * Cabang tara-ulang master (G-2, G-8: `PERHITUNGAN!H45:L48`) hanya hidup bila total pemindahan `M10` melewati
     * ambang (m4: 200 g; m7: 20 g titik MIN, 200 g titik MID dan MAX). Total sampel: 19,67 / 39,74 / 99,67 g, jadi
     * tidak ada cabang yang terpicu dan aplikasi tidak menahan titik mana pun. Tes mengunci teks rumus master dan
     * ambangnya; perilaku cabang yang terpicu HIPOTETIS dan tidak punya sampel master (pertanyaan lab V-11, V-12).
     */
    #[DataProvider('sampel')]
    public function test_cabang_tara_ulang_master_tidak_terpicu_di_sampel(string $kunci): void
    {
        $s = self::s($kunci);
        $rumus = $s['hitung'];
        $ambangM7 = ['MIN' => 20.0, 'MID' => 200.0, 'MAX' => 200.0];

        foreach ($s['titik'] as $t) {
            $label = $t['label']['nilai'];
            $total = (float) end($t['massa_kumulatif_g']['nilai']);

            $this->assertLessThanOrEqual(200.0, $total, "{$kunci} {$label}: M10 di bawah ambang m4 (200 g)");
            $this->assertLessThanOrEqual($ambangM7[$label], $total, "{$kunci} {$label}: M10 di bawah ambang m7");
        }

        $this->assertStringContainsString('H38>200', $rumus['rumus_m4']['MIN'], "{$kunci}: m4 MIN ambang 200 g");
        $this->assertStringContainsString('H38>20),', $rumus['rumus_m7']['MIN'], "{$kunci}: m7 MIN ambang 20 g (G-2)");
        $this->assertStringContainsString('PERHITUNGAN!J32', $rumus['rumus_m7']['MID'], "{$kunci}: cabang m7 MID mengambil M4 (G-8)");
        $this->assertStringContainsString('L32,L35-L34', $rumus['rumus_m7']['MAX'], "{$kunci}: cabang m7 MAX mengambil M4 (G-8)");

        $this->assertSame([], (new K)->penyimpanganTerpicu($this->masukan($s)), "{$kunci}: tidak ada penyimpangan master terpicu");
    }
}
