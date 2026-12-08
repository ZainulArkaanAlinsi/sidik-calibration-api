<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\PistonVolumeCalculator as K;
use App\Services\Calibration\Profiles\PistonPipetteProfile;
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
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Piston Volume Fixed (Piston Pipette, `Master Olah Data_Fixed Piston Volume`, 10 mL): aplikasi lawan
 * workbook lab, tahap demi tahap. Fixture `tests/Fixtures/paritas/piston-volume-fixed.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-piston-volume-fixed.py` dari nilai-cache workbook (rantai direkonstruksi dari
 * sel dasar; k dan U ikut toleransi TINV Excel, 1e-9).
 *
 * Titik panggil: `PistonVolumeProfile::hitungPerGrup()` (jalur preview, simpan, `CalibrationValidator`, dan
 * `HitungUlangSesi`) untuk angka akhir; `PistonVolumeCalculator::hitungSesi()` untuk tiap tahap antara.
 *
 * Yang dikunci menunggu TM (nomor di `docs/paritas-piston-volume-fixed.md`):
 *  PVF-1 SELISIH: U95 tekanan di blok lingkungan. Master `PERHITUNGAN!N18` membaca `DATABASE!J32` (kolom kelembaban, 3),
 *        aplikasi memakai kolom tekanan `DATABASE!N32` (2).
 *  PVF-2 MENUNGGU: koefisien sensitivitas `H38`, `H40`, `H41` bukan turunan V20 (pertanyaan lab V-19); aplikasi menyalin master.
 */
#[Group('paritas')]
class ParitasPistonVolumeFixedTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const SAMPEL = ['PF-10'];

    private const LUTRON = 'Thermobarometer Lutron';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanAnalitik([], thermohygro: true);
    }

    /** @return array<string, mixed> */
    private static function s(string $kunci): array
    {
        return self::fixtureParitas('piston-volume-fixed')['sampel'][$kunci];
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
            'keluarga' => K::FIXED,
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
            'jenis' => Tabel::PISTON_PIPETTE,
            'sub_jenis' => null,
            'satuan' => $blok['satuan'],
            'kapasitas' => $blok['kapasitas'],
            'timbangan' => $blok['timbangan'],
            'suhu_ruang' => $m['suhu_ruang_awal_akhir_c']['nilai'],
            'kelembaban' => $m['kelembaban_awal_akhir_pct']['nilai'],
            'tekanan_udara' => $m['tekanan_awal_akhir_hpa']['nilai'],
            'titik' => [[
                'label' => 'TUNGGAL',
                'nominal' => self::nilai($s['titik']['nominal']),
                'kumulatif' => $m['massa_kumulatif_g']['nilai'],
                'suhu_air' => $m['suhu_air_awal_akhir_c']['nilai'],
                'penguapan' => 0.0,
            ]],
        ];
    }

    /** @return array<string, mixed> hasil penuh `hitungSesi()`; titiknya di `per_titik[0]` */
    private function hitungSesi(string $kunci, string $mode = K::MODE_BENAR): array
    {
        return (new K)->hitungSesi($this->masukan(self::s($kunci)), $mode);
    }

    /**
     * Satu sampel lewat jalur produksi: profil dari registry, `hitungPerGrup()`.
     *
     * @return array<string, mixed> baris `hitungan` satu-satunya
     */
    private function hitungProduksi(string $kunci): array
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];
        $alat = $this->alat($s);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);

        $hasil = $profil->hitungPerGrup([[
            'titik_ke' => 1,
            'titik_ukur' => self::nilai($s['titik']['nominal']),
            'konteks' => [
                'spesifikasi_alat' => [M::KUNCI_SESI => $this->blokPiston($s)],
                'suhu_awal' => $m['suhu_ruang_awal_akhir_c']['nilai'][0], 'suhu_akhir' => $m['suhu_ruang_awal_akhir_c']['nilai'][1],
                'kelembaban_awal' => $m['kelembaban_awal_akhir_pct']['nilai'][0], 'kelembaban_akhir' => $m['kelembaban_awal_akhir_pct']['nilai'][1],
                'tekanan_awal' => $m['tekanan_awal_akhir_hpa']['nilai'][0], 'tekanan_akhir' => $m['tekanan_awal_akhir_hpa']['nilai'][1],
                M::KONTEKS_KUMULATIF => $m['massa_kumulatif_g']['nilai'],
                M::KONTEKS_SUHU_AIR => $m['suhu_air_awal_akhir_c']['nilai'],
            ],
        ]], $alat);

        $this->assertNotNull($hasil, "{$kunci}: profil harus menghitung");
        $this->assertSame([], $hasil['belum_dihitung'], "{$kunci}: tidak ada titik ditahan");
        $this->assertCount(1, $hasil['hitungan'], "{$kunci}: satu baris hitungan");

        return $hasil['hitungan'][0];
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
     * Konstanta aplikasi = sel workbook: neraca (`DATABASE!AD13`, `AB13`), U95 termometer dan sensor (`H13`, `H17`),
     * densitas anak timbangan dan koefisien muai (`PERHITUNGAN!H61`, `H62`), CMC tabel (`J48`) dan MPE tabel
     * (`SERTIFIKAT!AE10`).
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
        $this->assertSamaExcel($b['neraca']['resolusi_g'], (float) $neraca['resolusi'], "{$kunci}: resolusi neraca (AD13)");
        $this->assertSamaExcel($b['neraca']['u95_neraca_g'], (float) $neraca['u95'], "{$kunci}: U95 neraca (AB13)");

        $this->assertSamaExcel($b['suhu']['u95_termometer'], Tabel::u95Termometer(), "{$kunci}: U95 termometer (H13)");
        $this->assertSamaExcel($b['suhu']['u95_sensor'], Tabel::u95Sensor(), "{$kunci}: U95 sensor (H17)");

        $this->assertSamaExcel($s['hitung']['rho_anak_timbangan'], (float) $konstanta['densitas_anak_timbangan'], "{$kunci}: densitas anak timbangan (H61)");
        $this->assertSamaExcel($s['hitung']['gamma'], (float) $konstanta['koefisien_muai'], "{$kunci}: koefisien muai (H62)");

        $this->assertSamaExcel($b['cmc'], (float) Tabel::cmc(Tabel::PISTON_PIPETTE, $kapasitas), "{$kunci}: CMC tabel (J48)");
        $this->assertSamaExcel($s['mpe_tersembunyi']['mpe_ul'], (float) Tabel::mpe(Tabel::PISTON_PIPETTE, null, $kapasitas), "{$kunci}: MPE tabel (AE10)");
    }

    public function test_profil_terpilih_untuk_piston_pipette(): void
    {
        $registry = app(CalibrationProfileRegistry::class);

        foreach (self::SAMPEL as $kunci) {
            $this->assertInstanceOf(PistonPipetteProfile::class, $registry->untukAlat($this->alat(self::s($kunci))), "{$kunci}: profil menurut jenis alat");
        }
    }

    // ------------------------------------------------------------------ tahap antara

    /**
     * Massa per pemindahan (selisih kumulatif `H28:H37`), rata-rata dan STDEV (`H39`, `H40`), suhu air terkoreksi
     * (indeks tabel, koreksi meter dan sensor, `H48:H54`), densitas udara (`H60`), densitas air Tanaka (`L46:L48`),
     * V20 (`H63`) dan deviasinya (`SERTIFIKAT!S21`), dari nilai mentah yang sama dengan sel master.
     */
    #[DataProvider('sampel')]
    public function test_massa_suhu_densitas_dan_v20_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $t = $s['titik'];
        $hasil = $this->hitungSesi($kunci);
        $p = $hasil['per_titik'][0];

        $this->assertDeretSama($t['massa_pemindahan_g'], $p['m'], "{$kunci}: massa per pemindahan");
        $this->assertSamaExcel($t['massa_rata_rata_g'], $p['m_rata'], "{$kunci}: massa rata-rata (H39)");
        $this->assertSamaExcel($t['stdev_massa_g'], $p['stdev'], "{$kunci}: STDEV massa (H40)");

        $this->assertSamaExcel($t['suhu_air_baca_rata_rata_c'], $p['suhu_rata_baca'], "{$kunci}: suhu air terbaca rata-rata (H48)");
        $this->assertSamaExcel($t['suhu_indeks_c'], (float) $p['indeks_suhu'], "{$kunci}: titik indeks suhu (H49)");
        $this->assertSamaExcel($t['koreksi_meter_c'], $p['koreksi_meter'], "{$kunci}: koreksi meter (H50)");
        $this->assertSamaExcel($t['koreksi_sensor_c'], $p['koreksi_sensor'], "{$kunci}: koreksi sensor (H51)");
        $this->assertDeretSama($t['suhu_air_terkoreksi_c'], $p['t_terkoreksi'], "{$kunci}: suhu air terkoreksi (H52:H53)");
        $this->assertSamaExcel($t['suhu_rata_rata_c'], $p['t_rata'], "{$kunci}: suhu air rata-rata (H54)");

        $this->assertSamaExcel($s['hitung']['rho_udara'], $hasil['rho_udara'], "{$kunci}: densitas udara (H60)");
        $this->assertDeretSama($t['rho_air_ulangan'], $p['rho_air_titik'], "{$kunci}: densitas air per bacaan (L46:L47)");
        $this->assertSamaExcel($t['rho_air_rata_rata'], $p['rho_air'], "{$kunci}: densitas air rata-rata (L48)");

        $this->assertSamaExcel($t['v20'], $p['V20'], "{$kunci}: V20 (H63)");
        $this->assertSamaExcel($t['deviasi'], $p['deviasi'], "{$kunci}: V20 - nominal (SERTIFIKAT!S21)");
    }

    /**
     * Tujuh baris budget (`PERHITUNGAN U95%!A36:K42`): U, pembagi, vi, ui, ci, ui*ci, kuadrat, pangkat empat per vi,
     * dan masukan antaranya (u massa `F30`, u suhu `H25`, rentang suhu `H21`, densitas air `Q59`, `L40`, acuan `J3:J8`).
     */
    #[DataProvider('sampel')]
    public function test_tujuh_komponen_budget_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $hasil = $this->hitungSesi($kunci);
        $komponen = $hasil['komponen'];

        $this->assertCount(7, $komponen, "{$kunci}: tujuh komponen");

        $this->assertSamaExcel($b['neraca']['u_stdev_g'], $hasil['maks_stdev'] / 2, "{$kunci}: u STDEV massa (F28)");
        $this->assertSamaExcel($b['neraca']['u_massa_g'], $hasil['U_massa'], "{$kunci}: U massa (F30)");
        $this->assertSamaExcel($b['suhu']['rentang_c'], $hasil['delta_suhu'], "{$kunci}: rentang suhu (H21)");
        $this->assertSamaExcel($b['suhu']['u_suhu_c'], $hasil['U_suhu'], "{$kunci}: U suhu (H25)");
        $this->assertSamaExcel($s['hitung']['delta_rho_air'], $hasil['delta_rho'], "{$kunci}: selisih densitas air (L40)");
        $this->assertSamaExcel($s['hitung']['u_rho_air_q59'], $hasil['U_rho'], "{$kunci}: U densitas air (Q59)");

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

    /** `uc`, `veff`, `k` (TINV), U, dan lantai CMC (`J49 = MAX(I47, J48)`). */
    #[DataProvider('sampel')]
    public function test_uc_veff_k_u_dan_lantai_cmc_sama(string $kunci): void
    {
        $b = self::s($kunci)['budget'];
        $hasil = $this->hitungSesi($kunci);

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
    }

    /** Fixed tidak punya cabang master yang cacat (G-2, G-8, G-9): kedua mode harus memberi angka yang sama. */
    #[DataProvider('sampel')]
    public function test_mode_master_dan_benar_sama_untuk_fixed(string $kunci): void
    {
        $benar = $this->hitungSesi($kunci);
        $master = $this->hitungSesi($kunci, K::MODE_MASTER);

        $this->assertSame($benar['per_titik'][0]['V20'], $master['per_titik'][0]['V20'], "{$kunci}: V20");
        $this->assertSame($benar['uc'], $master['uc'], "{$kunci}: uc");
        $this->assertSame($benar['U'], $master['U'], "{$kunci}: U");
        $this->assertSame($benar['u95'], $master['u95'], "{$kunci}: U95 cetak");
    }

    // ------------------------------------------------------------------ jalur produksi

    /**
     * Satu jalur: `hitungPerGrup()` (dipakai preview, simpan, validator, hitung ulang) memberi V20, error, koreksi,
     * uc, veff, k, dan U yang SAMA persis (`assertSame`) dengan `hitungSesi()` di atas, dan angka akhirnya sama
     * dengan sel master. Jejaknya tanpa temuan sesi dan tanpa penyimpangan master yang terpicu.
     */
    #[DataProvider('sampel')]
    public function test_jalur_produksi_v20_u_dan_k_sama_dengan_workbook(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $h = $this->hitungProduksi($kunci);
        $hasil = $this->hitungSesi($kunci);
        $p = $hasil['per_titik'][0];
        $jejak = $h['type_b_components'];

        $this->assertSame($p['V20'], $h['rata_rata'], "{$kunci}: V20 jalur produksi = hitungSesi");
        $this->assertSame($p['deviasi'], $h['error'], "{$kunci}: error = deviasi");
        $this->assertSame(-$p['deviasi'], $h['koreksi'], "{$kunci}: koreksi tersimpan = nominal - V20");
        $this->assertSame($hasil['uc'], $h['ketidakpastian_gabungan'], "{$kunci}: uc");
        $this->assertSame($hasil['k'], $h['faktor_cakupan_k'], "{$kunci}: k");
        $this->assertSame($hasil['u95'], $h['ketidakpastian_diperluas'], "{$kunci}: U cetak");

        $this->assertSamaExcel($s['titik']['v20'], $h['rata_rata'], "{$kunci}: V20 tersimpan (H63)");
        $this->assertSamaExcel($s['titik']['deviasi'], $h['error'], "{$kunci}: error tersimpan (SERTIFIKAT!S21)");
        $this->assertSamaExcel($b['uc'], $h['ketidakpastian_gabungan'], "{$kunci}: uc tersimpan (I44)");
        $this->assertSamaExcel($b['veff'], (float) $h['derajat_kebebasan_efektif'], "{$kunci}: veff tersimpan (I45)");
        $this->assertKSamaExcel($b['k'], (float) $h['faktor_cakupan_k'], "{$kunci}: k tersimpan (I46)");
        $this->assertUSamaExcel($b['u_cetak'], (float) $h['ketidakpastian_diperluas'], "{$kunci}: U cetak tersimpan (J49)");

        $this->assertSame([], $jejak['temuan_sesi'], "{$kunci}: tidak ada temuan sesi");
        $this->assertSame([], $jejak['penyimpangan_terpicu'], "{$kunci}: tidak ada penyimpangan master terpicu");
        $this->assertFalse($jejak['piston_budget']['di_luar_lampiran'], "{$kunci}: kapasitas ada di pita CMC");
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
     * Blok KONDISI LINGKUNGAN Thermobarometer Lutron (`PERHITUNGAN!G15:P18`): rata-rata, titik koreksi, koreksi,
     * delta, U95 standar, dan U95 sertifikat. Data thermohygro dari seeder produksi. U95 TEKANAN dikecualikan:
     * `N18` membaca kolom yang salah (SELISIH PVF-1 di bawah).
     */
    #[DataProvider('sampel')]
    public function test_kondisi_lingkungan_lutron_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];

        $app = [
            'suhu' => $this->kondisiLingkungan(self::LUTRON, 'suhu', ...$m['suhu_ruang_awal_akhir_c']['nilai']),
            'kelembaban' => $this->kondisiLingkungan(self::LUTRON, 'kelembaban', ...$m['kelembaban_awal_akhir_pct']['nilai']),
            'tekanan' => $this->kondisiTekanan(...$m['tekanan_awal_akhir_hpa']['nilai']),
        ];

        $kolom = ['average' => 'average', 'indexed_value' => 'indexed_value', 'koreksi' => 'correction', 'delta' => 'delta'];

        foreach (['suhu', 'kelembaban', 'tekanan'] as $parameter) {
            $excel = $s['lingkungan'][$parameter];
            $this->assertNotNull($app[$parameter], "{$kunci}: {$parameter} dihitung");

            $dibandingkan = $parameter === 'tekanan'
                ? $kolom
                : [...$kolom, 'u95_std_th' => 'u95_std_th', 'u95_sertifikat' => 'u95_sertifikat'];

            foreach ($dibandingkan as $kolomExcel => $kolomApp) {
                $this->assertSamaExcel($excel[$kolomExcel], (float) $app[$parameter][$kolomApp], "{$kunci}: {$parameter} {$kolomExcel}");
            }
        }
    }

    /**
     * Angka lingkungan yang TERCETAK di sertifikat (`SERTIFIKAT!U11:X13`): suhu dan kelembaban = rata-rata + koreksi,
     * tekanan = rata-rata pembacaan awal/akhir, ketidakpastian satu desimal. Dibangun lewat pintu yang sama dengan
     * `CertificateSnapshotBuilder`. U95 tekanan dikecualikan (SELISIH PVF-1).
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
    }

    // ------------------------------------------------------------------ angka cetak

    /** @return array<string, string> format sel master per kolom cetak (`SERTIFIKAT!E21`, `N21`, `S21`, `Q22`, `V23`) */
    private static function formatMaster(array $s): array
    {
        $c = $s['sertifikat'];

        return [
            'standar' => $c['nominal']['format'],
            'uut' => $c['v20']['format'],
            'koreksi' => $c['koreksi']['format'],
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
     * @return array<string, string> teks per kolom (titik desimal)
     */
    private function teksCetak(string $kunci): array
    {
        $s = self::s($kunci);
        $h = $this->hitungProduksi($kunci);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));
        $nominal = self::nilai($s['titik']['nominal']);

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

        $teks = [];
        foreach (['standar', 'uut', 'koreksi', 'u95'] as $kolom) {
            $teks[$kolom] = self::keTitik(TataLetakSertifikat::teksSel($baris, $kolom, [], $profil->desimalSertifikat()));
        }
        $teks['k'] = self::keTitik(TataLetakSertifikat::teksK($baris, (float) $h['faktor_cakupan_k']));

        return $teks;
    }

    /**
     * Format sel tabel hasil aplikasi = format sel master (`E21` `0`, `N21` dan `S21` `0.0000`, `Q22` `0.000`,
     * `V23` `0`), dan angka yang dicetaknya = teks yang dicetak master (Standard Value, Actual Volume, Correction,
     * U95, k), sampai digit cetak.
     */
    #[DataProvider('sampel')]
    public function test_format_dan_angka_cetak_sama_dengan_master(string $kunci): void
    {
        $s = self::s($kunci);
        $c = $s['sertifikat'];
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));

        $this->assertSame(
            self::formatMaster($s),
            $profil->formatKolomSertifikat($this->sesiPiston($s), self::nilai($s['titik']['nominal']), $s['alat']['satuan']['nilai']),
            "{$kunci}: format sel tabel hasil",
        );

        $teks = $this->teksCetak($kunci);

        $this->assertSame($c['nominal']['teks'], $teks['standar'], "{$kunci}: Standard Value");
        $this->assertSame($c['v20']['teks'], $teks['uut'], "{$kunci}: Actual Volume (V20)");
        $this->assertSame($c['koreksi']['teks'], $teks['koreksi'], "{$kunci}: Correction");
        $this->assertSame($c['u95']['teks'], $teks['u95'], "{$kunci}: U95");
        $this->assertSame($c['k']['teks'], $teks['k'], "{$kunci}: k");
    }

    // ------------------------------------------------------------------ selisih (menunggu keputusan TM)

    /**
     * SELISIH PVF-1 — U95 tekanan di blok lingkungan. Master `PERHITUNGAN!N18` = `DATABASE!J32` (kolom U95
     * KELEMBABAN Thermobarometer Lutron, 3), padahal baris tekanannya membaca kolom tekanan `DATABASE!N32` (2):
     * rujukan salin-tempel dari baris kelembaban `N16`. Efeknya hanya pada `SERTIFIKAT!X13` (cetak "3.0"); tidak
     * masuk budget. Aplikasi membaca kolom tekanan tabel thermohygro (sama dengan `DATABASE!N32`) dan mencetak "2.0".
     * Dihitung benar, selisih ditulis (`AGENTS.md`); pertanyaan lab V-20. Tabel ini mengunci kedua sisi.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sampel')]
    public function test_selisih_pvf1_u95_tekanan_master_membaca_kolom_kelembaban(string $kunci): void
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];
        $master = $s['lingkungan']['tekanan'];
        $rh = $s['lingkungan']['kelembaban'];
        $n32 = $s['lingkungan']['u95_tekanan_database_n32'];

        $this->assertSame('=DATABASE!J32', $master['rumus_u95_std_th'], "{$kunci}: master N18 menunjuk J32");
        $this->assertSame($rh['rumus_u95_std_th'], $master['rumus_u95_std_th'], "{$kunci}: sama dengan rujukan baris kelembaban (N16)");
        $this->assertSamaExcel($rh['u95_std_th'], self::nilai($master['u95_std_th']), "{$kunci}: N18 = U95 kelembaban");
        $this->assertGreaterThan(0.5, abs(self::nilai($master['u95_std_th']) - self::nilai($n32)), "{$kunci}: N18 berbeda dari kolom tekanan DATABASE!N32");

        $app = $this->kondisiTekanan(...$m['tekanan_awal_akhir_hpa']['nilai']);

        $this->assertSamaExcel($n32, (float) $app['u95_std_th'], "{$kunci}: aplikasi = kolom tekanan DATABASE!N32");
        $this->assertSamaHitungUlang(sqrt(self::nilai($n32) ** 2 + (float) $app['delta'] ** 2), (float) $app['u95_sertifikat'], "{$kunci}: U95 sertifikat tekanan aplikasi");

        $teksMaster = $s['sertifikat']['u95_tekanan']['teks'];
        $teksApp = self::keTitik(Angka::id($app['u95_sertifikat'], 1));

        $this->assertSame('3.0', $teksMaster, "{$kunci}: master mencetak 3.0 (X13)");
        $this->assertSame('2.0', $teksApp, "{$kunci}: aplikasi mencetak 2.0");
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /**
     * PVF-1 saklar `piston_pipette.u95_tekanan_env` (kelas b): bawaan tetap kolom tekanan (cetak 2.0);
     * pilihan `kolom_kelembaban` = Excel `N18 = DATABASE!J32`: U95 std TH 3,0 dan cetak `SERTIFIKAT!X13` "3.0".
     */
    #[DataProvider('sampel')]
    public function test_saklar_pvf1_pilihan_master_sama_dengan_excel_bawaan_tak_berubah(string $kunci): void
    {
        $s = self::s($kunci);
        $master = $s['lingkungan']['tekanan'];
        [$awal, $akhir] = $s['masukan_diketik']['tekanan_awal_akhir_hpa']['nilai'];

        $bawaan = $this->kondisiLingkunganAlat('Piston Pipette', self::LUTRON, 'tekanan', $awal, $akhir);
        $this->assertSame('2.0', self::keTitik(Angka::id($bawaan['u95_sertifikat'], 1)), "{$kunci}: bawaan 2.0");

        $this->pakaiPenetapan('piston_pipette.u95_tekanan_env', 'kolom_kelembaban', '2000-01-01');
        $pilihan = $this->kondisiLingkunganAlat('Piston Pipette', self::LUTRON, 'tekanan', $awal, $akhir);

        $this->assertSamaExcel($master['u95_std_th'], (float) $pilihan['u95_std_th'], "{$kunci}: U95 std TH = N18");
        $this->assertSamaExcel($master['u95_sertifikat'], (float) $pilihan['u95_sertifikat'], "{$kunci}: U95 sertifikat tekanan");
        $this->assertSame($s['sertifikat']['u95_tekanan']['teks'], self::keTitik(Angka::id($pilihan['u95_sertifikat'], 1)), "{$kunci}: cetak SERTIFIKAT!X13");
    }

    /**
     * MENUNGGU PVF-2 — koefisien sensitivitas `H38` (densitas air), `H40` (suhu air), `H41` (koefisien muai) bukan
     * turunan V20, padahal tiga lainnya (`H36`, `H37`, `H39`) memang turunannya. Turunan dihitung beda hingga dari
     * rumus V20 `H63`. `H40` membawa faktor `(T - 20)` yang milik turunan terhadap γ, dan `H41` tidak membawanya.
     * Aplikasi menyalin master (`test_tujuh_komponen_budget_sama`), jadi paritas berlaku; yang menunggu TM adalah
     * apakah masternya dibetulkan (pertanyaan lab V-19). Dengan turunan sebenarnya U turun dan angka cetak
     * bergeser dari "0.019" ke "0.017".
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sampel')]
    public function test_selisih_pvf2_ci_master_h38_h40_h41_bukan_turunan_v20(string $kunci): void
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

        $this->assertSamaHitungUlang(self::nilai($s['titik']['v20']), $v20($x), "{$kunci}: rumus V20 di test = H63");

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

        $this->assertSamaExcel($b['u'], (float) $disalin['ketidakpastian_diperluas'], "{$kunci}: U dengan ci master = I47");
        $this->assertLessThan(20.0, (float) $sebenarnya['derajat_kebebasan_efektif'], "{$kunci}: veff dengan turunan sebenarnya");
        $this->assertSame('0.019', $s['sertifikat']['u95']['teks'], "{$kunci}: U cetak master");
        $this->assertSame('0.017', number_format((float) $sebenarnya['ketidakpastian_diperluas'], 3, '.', ''), "{$kunci}: U cetak dengan turunan sebenarnya");
    }

    // ------------------------------------------------------------------ catatan master (tanpa selisih angka)

    /**
     * Blok MPE tersembunyi master (`SERTIFIKAT!AC6:AF12`, di luar area cetak): `AE10` = MPE 10 mL dari tabel
     * (60 µL), `AE11` = |V20 - nominal| dalam µL, `AD12` = "PASS" (acceptance sederhana). Aplikasi menghitung
     * kedua angkanya sama, tetapi untuk Fixed tidak menerbitkan vonis (G-5, pertanyaan lab V-5 dan V-21).
     */
    #[DataProvider('sampel')]
    public function test_blok_mpe_tersembunyi_master_dan_aplikasi_tanpa_vonis(string $kunci): void
    {
        $mpe = self::s($kunci)['mpe_tersembunyi'];
        $h = $this->hitungProduksi($kunci);
        $jejak = $h['type_b_components'];

        $this->assertSamaExcel($mpe['koreksi_mutlak_ul'], abs($jejak['piston_rantai']['deviasi_ul']), "{$kunci}: |V20 - nominal| dalam µL (AE11)");
        $this->assertLessThanOrEqual(self::nilai($mpe['mpe_ul']), self::nilai($mpe['koreksi_mutlak_ul']), "{$kunci}: AE11 di dalam AE10");
        $this->assertSame('PASS', $mpe['status']['nilai'], "{$kunci}: master AD12");

        $this->assertNull($h['keputusan'], "{$kunci}: aplikasi tidak memvonis");
        $this->assertNull($h['toleransi'], "{$kunci}: tanpa toleransi");
        $this->assertNull($jejak['kesesuaian']['mpe'], "{$kunci}: tanpa MPE di jejak");
        $this->assertFalse($jejak['kesesuaian']['diterbitkan'], "{$kunci}: vonis tidak diterbitkan");
        $this->assertStringContainsString('G-5', (string) $jejak['kesesuaian']['alasan_tanpa_vonis'], "{$kunci}: alasan tertulis di jejak");
    }
}
