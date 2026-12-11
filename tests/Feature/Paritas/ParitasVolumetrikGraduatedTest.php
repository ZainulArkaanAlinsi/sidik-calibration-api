<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\GelasUkurProfile;
use App\Services\Calibration\TabelStandarVolumetric;
use App\Services\Calibration\VolumetricGlasswareCalculator as V;
use App\Services\GumCalculator;
use App\Services\KondisiLingkungan;
use App\Support\Angka;
use App\Support\TataLetakSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Volumetric Graduated (Gelas Ukur): aplikasi lawan workbook lab `Graduated Volumetric Glassware 2026`
 * (satu Gelas Ukur 100 mL, kelas B, tiga titik 10/50/100 mL, neraca Precisa), tahap demi tahap. Fixture
 * `tests/Fixtures/paritas/volumetrik-graduated.json`, dibangun `docs/skrip/gen-fixture-paritas-volumetrik-graduated.py`
 * dari nilai-cache workbook (rantai direkonstruksi dari sel dasar; k dan U ikut toleransi TINV Excel, 1e-9).
 *
 * Titik panggil: `VolumetricGlasswareProfile::hitungPerGrup()` (jalur preview, simpan, `CalibrationValidator`, dan
 * `HitungUlangSesi`) untuk angka akhir dan CMC dari `calibration_capabilities` hasil seeder produksi;
 * `VolumetricGlasswareCalculator::hitungSesi()` dengan `parameterBawaan()` untuk tiap tahap antara.
 *
 * Selisih yang dikunci (nomor di `docs/paritas-volumetrik-graduated.md`):
 *  GR-1 keterulangan budget: master `H55 = STDEV(IFERROR(H54:Q54,""))` ikut membaca lima sel kosong sebagai nol,
 *       aplikasi memakai simpangan baku tiga titik nyata. uc, v_eff, dan U bergeser ~1e-3 relatif; angka cetak
 *       (U95 = CMC 0,34; k = 2) sama.
 */
#[Group('paritas')]
class ParitasVolumetrikGraduatedTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const SAMPEL = ['GU-100'];

    private const LUTRON = 'Thermobarometer Lutron';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanAnalitik([], thermohygro: true);
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function s(string $kunci): array
    {
        return self::fixtureParitas('volumetrik-graduated')['sampel'][$kunci];
    }

    /** @return array<string, array{string}> */
    public static function sampel(): array
    {
        return array_combine(self::SAMPEL, array_map(static fn (string $k): array => [$k], self::SAMPEL));
    }

    private function alat(array $s): Equipment
    {
        $kategori = EquipmentCategory::where('organization_id', 1)->where('kode', 'volume')->firstOrFail();
        $jenis = $s['alat']['jenis']['nilai'];

        return Equipment::factory()->create([
            'organization_id' => 1,
            'equipment_category_id' => $kategori->id,
            'nama_alat' => $jenis,
            'nama_alat_kemampuan' => $jenis,
            'satuan' => 'mL',
        ]);
    }

    /**
     * Blok sesi seperti `VolumetricGlasswareMentah::blokSesi()` membentuknya dari `spesifikasi_alat.volumetric`,
     * ditambah lingkungan MENTAH (rata-rata awal/akhir, sebelum koreksi thermohygro).
     *
     * @return array<string, mixed>
     */
    private function blokSesi(array $s): array
    {
        $a = $s['alat'];
        $m = $s['masukan_diketik'];

        return [
            'kelas' => $a['kelas']['nilai'],
            'toleransi_ml' => self::nilai($a['toleransi_ml']),
            'resolusi_ml' => self::nilai($a['resolusi_ml']),
            'kapasitas_ml' => self::nilai($a['kapasitas_ml']),
            'neraca' => $a['neraca']['nilai'],
            'suhu_awal' => $m['suhu_ruang_awal_akhir_c']['nilai'][0],
            'suhu_akhir' => $m['suhu_ruang_awal_akhir_c']['nilai'][1],
            'kelembaban_awal' => $m['kelembaban_awal_akhir_pct']['nilai'][0],
            'kelembaban_akhir' => $m['kelembaban_awal_akhir_pct']['nilai'][1],
            'tekanan_awal' => $m['tekanan_awal_akhir_hpa']['nilai'][0],
            'tekanan_akhir' => $m['tekanan_awal_akhir_hpa']['nilai'][1],
        ];
    }

    /** @return list<array<string, mixed>> masukan titik `hitungSesi()`, tiga titik terisi */
    private function masukanTitik(array $s): array
    {
        return array_map(static fn (array $t): array => [
            'titik_ke' => $t['titik_ke'],
            'nominal' => self::nilai($t['masukan_diketik']['nominal_ml']),
            'kosong' => $t['masukan_diketik']['kosong_g']['nilai'],
            'isi' => $t['masukan_diketik']['isi_g']['nilai'],
            'suhu' => $t['masukan_diketik']['suhu_air_c']['nilai'],
        ], $s['titik']);
    }

    /**
     * Satu sampel lewat `hitungSesi()` dengan parameter bawaan profil Graduated (tahap antara).
     *
     * @return array{praolah: array<string, mixed>, titik: list<array<string, mixed>>}
     */
    private function hitungSesi(string $kunci): array
    {
        $s = self::s($kunci);
        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => (new V)->hitungSesi('graduated', $this->masukanTitik($s), $this->blokSesi($s), null, V::parameterBawaan()));

        $this->assertTrue($hasil['boleh_terbit'], "{$kunci}: sesi harus bisa terbit");
        $this->assertSame([], $hasil['ditolak'], "{$kunci}: tidak ada titik ditolak");
        $this->assertCount(count($s['titik']), $hasil['titik'], "{$kunci}: tiga titik");

        return ['praolah' => $hasil['praolah'], 'titik' => $hasil['titik']];
    }

    /**
     * Satu sampel lewat jalur produksi: profil dari registry (`GelasUkurProfile`), `hitungPerGrup()`,
     * CMC dari `calibration_capabilities`.
     *
     * @return list<array<string, mixed>> baris `hitungan`, satu per titik
     */
    private function hitungProduksi(string $kunci): array
    {
        $s = self::s($kunci);
        $alat = $this->alat($s);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);
        $blok = $this->blokSesi($s);

        $titik = array_map(static fn (array $t): array => [
            'titik_ke' => $t['titik_ke'],
            'titik_ukur' => self::nilai($t['masukan_diketik']['nominal_ml']),
            'pembacaan' => [],
            'standard' => null,
            'konteks' => [
                'spesifikasi_alat' => ['volumetric' => [
                    'kelas' => $blok['kelas'],
                    'toleransi_ml' => $blok['toleransi_ml'],
                    'resolusi_ml' => $blok['resolusi_ml'],
                    'kapasitas_ml' => $blok['kapasitas_ml'],
                    'neraca' => $blok['neraca'],
                ]],
                'suhu_awal' => $blok['suhu_awal'], 'suhu_akhir' => $blok['suhu_akhir'],
                'kelembaban_awal' => $blok['kelembaban_awal'], 'kelembaban_akhir' => $blok['kelembaban_akhir'],
                'tekanan_awal' => $blok['tekanan_awal'], 'tekanan_akhir' => $blok['tekanan_akhir'],
                'vol_kosong' => $t['masukan_diketik']['kosong_g']['nilai'],
                'vol_isi' => $t['masukan_diketik']['isi_g']['nilai'],
                'vol_suhu' => $t['masukan_diketik']['suhu_air_c']['nilai'],
            ],
        ], $s['titik']);

        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): ?array => $profil->hitungPerGrup($titik, $alat));

        $this->assertNotNull($hasil, "{$kunci}: profil harus menghitung");
        $this->assertSame([], $hasil['belum_dihitung'], "{$kunci}: tidak ada titik ditahan");
        $this->assertCount(count($s['titik']), $hasil['hitungan'], "{$kunci}: satu baris hitungan per titik");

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

    /** @param list<float> $x STDEV Excel (pembagi n-1) */
    private static function stdevSampel(array $x): float
    {
        $n = count($x);
        $rata = array_sum($x) / $n;

        return sqrt(array_sum(array_map(static fn (float $v): float => ($v - $rata) ** 2, $x)) / ($n - 1));
    }

    // ------------------------------------------------------------------ konstanta

    /**
     * Konstanta aplikasi = sel workbook: neraca Precisa (`DATABASE!AB20`/`AD20` lewat `PERHITUNGAN U95%!C13`/`C17`),
     * U95 termometer dan sensor (`H13`/`H17`), meniskus dari resolusi (`B28`), densitas air 5e-8 yang diketik (`D38`),
     * γ kelas B (`H88`), ρAT (`H87`), indeks nominal dan CMC tabel (`B49`/`J49`), dan baris CMC di
     * `calibration_capabilities` (seeder produksi).
     */
    #[DataProvider('sampel')]
    public function test_konstanta_aplikasi_sama_dengan_workbook(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $tabel = new TabelStandarVolumetric;
        $jenis = $s['alat']['jenis']['nilai'];
        $kapasitas = self::nilai($s['alat']['kapasitas_ml']);

        $neraca = $tabel->neraca('graduated', $s['alat']['neraca']['nilai']);
        $this->assertNotNull($neraca, "{$kunci}: neraca ada di tabel Graduated");
        $this->assertSamaExcel($b['neraca']['u95_neraca_g'], (float) $neraca['u95_g'], "{$kunci}: U95 neraca (C13)");
        $this->assertSamaExcel($b['neraca']['stdev_neraca_g'], (float) $neraca['stdev_g'], "{$kunci}: stdev neraca (C17)");

        $u95 = $tabel->u95Suhu();
        $this->assertSamaExcel($b['suhu']['u95_termometer'], $u95['termometer_c'], "{$kunci}: U95 termometer (H13)");
        $this->assertSamaExcel($b['suhu']['u95_sensor'], $u95['sensor_c'], "{$kunci}: U95 sensor (H17)");

        $this->assertSamaExcel($b['meniskus']['resolusi_ml'], self::nilai($s['alat']['resolusi_ml']), "{$kunci}: resolusi meniskus (B27) = resolusi alat");
        $this->assertSamaExcel($b['meniskus']['u_ml'], V::meniskusGraduated(self::nilai($s['alat']['resolusi_ml'])), "{$kunci}: u meniskus (B28)");
        $this->assertSamaExcel($b['baris'][2]['u_diperluas'], V::U_DENSITAS_AIR['graduated'], "{$kunci}: U densitas air yang diketik (D38)");
        $this->assertSame('konstanta', $b['baris'][2]['jenis_d'], "{$kunci}: D38 angka diketik, bukan rumus");

        $this->assertSamaExcel($s['hitung']['gamma'], (float) V::gammaDariKelas($s['alat']['kelas']['nilai']), "{$kunci}: γ kelas B (H88)");
        $this->assertSamaExcel($s['hitung']['rho_anak_timbangan'], (float) V::parameterBawaan()['rho_anak_timbangan'], "{$kunci}: ρAT (H87)");

        $this->assertSamaExcel($b['nominal_terindeks'], (float) $tabel->nominalTerindeks($jenis, $kapasitas), "{$kunci}: nominal terindeks (B49)");
        $this->assertSamaExcel($b['cmc'], (float) $tabel->cmc($jenis, $kapasitas), "{$kunci}: CMC tabel (J49)");

        $kategori = EquipmentCategory::where('organization_id', 1)->where('kode', 'volume')->firstOrFail();
        $baris = CalibrationCapability::where('equipment_category_id', $kategori->id)
            ->where('nama_alat', $jenis)
            ->where('range_max', self::nilai($b['nominal_terindeks']))
            ->firstOrFail();
        $this->assertSamaExcel($b['cmc'], (float) $baris->ketidakpastian_terbaik, "{$kunci}: CMC di calibration_capabilities (seeder produksi)");
    }

    public function test_profil_terpilih_untuk_gelas_ukur(): void
    {
        $registry = app(CalibrationProfileRegistry::class);

        foreach (self::SAMPEL as $kunci) {
            $profil = $registry->untukAlat($this->alat(self::s($kunci)));

            $this->assertInstanceOf(GelasUkurProfile::class, $profil, "{$kunci}: profil menurut jenis alat");
            $this->assertSame(V::KELUARGA_GRADUATED, $profil->keluarga(), "{$kunci}: keluarga Graduated");
        }
    }

    // ------------------------------------------------------------------ tahap antara

    /**
     * Per titik: massa isi tiap ulangan (`H35:H37`) dan rata-ratanya (`H38`), suhu terkoreksi (kalibrator + sensor PRT,
     * `Z32:Z40`), suhu rata-rata (`H43`), densitas air tiap ulangan (`H45:H47`) dan rata-ratanya (`H48`), V20 tiap
     * ulangan (`H50:H52`), V20 (`H53`), STDEV-nya (`H54`), deviasi (`H90`); densitas udara (`H86`).
     */
    #[DataProvider('sampel')]
    public function test_massa_suhu_densitas_dan_v20_per_titik_sama(string $kunci): void
    {
        $s = self::s($kunci);
        ['praolah' => $praolah, 'titik' => $titik] = $this->hitungSesi($kunci);

        $this->assertSamaExcel($s['hitung']['rho_udara'], $praolah['rho_udara'], "{$kunci}: densitas udara (H86)");
        $this->assertSamaExcel($s['hitung']['gamma'], $praolah['gamma'], "{$kunci}: koefisien muai (H88)");

        foreach ($s['titik'] as $i => $excel) {
            $t = $titik[$i];
            $h = $excel['hitung'];
            $nama = "{$kunci} titik {$excel['titik_ke']}";

            $this->assertSame($excel['titik_ke'], $t['titik_ke'], "{$nama}: urutan titik");
            $this->assertSamaExcel($h['nominal'], $t['nominal'], "{$nama}: nominal");
            $this->assertDeretSama($h['massa_ulangan_g'], $t['massa_per_ulangan'], "{$nama}: massa per ulangan");
            $this->assertSamaExcel($h['massa_rata_rata_g'], $t['massa_rata_rata'], "{$nama}: massa rata-rata (H38)");
            $this->assertDeretSama($h['suhu_air_terkoreksi_c'], $t['suhu_terkoreksi_per_ulangan'], "{$nama}: suhu terkoreksi");
            $this->assertSamaExcel($h['suhu_rata_rata_c'], $t['suhu_rata_rata'], "{$nama}: suhu rata-rata (H43)");
            $this->assertDeretSama($h['rho_air_ulangan'], $t['rho_air_per_ulangan'], "{$nama}: densitas air per ulangan");
            $this->assertSamaExcel($h['rho_air_rata_rata'], $t['rho_air_rata_rata'], "{$nama}: densitas air rata-rata (H48)");
            $this->assertDeretSama($h['v20_ulangan'], $t['v20_per_ulangan'], "{$nama}: V20 per ulangan");
            $this->assertSamaExcel($h['v20'], $t['v20'], "{$nama}: V20 (H53)");
            $this->assertSamaExcel($h['stdev_v20'], $t['stdev_v20'], "{$nama}: STDEV V20 (H54)");
            $this->assertSamaExcel($h['deviasi'], $t['deviasi'], "{$nama}: V20 - nominal (H90)");
        }
    }

    /**
     * Masukan budget lintas titik (satu budget untuk semua titik): massa MAX (`R38`), densitas air MAX (`R85`), suhu
     * air rata-rata semua ulangan (`Z49`), rentang suhu `Z47 - Z48` (`H21`). Ketiga sel MAX/rata-rata itu rumus
     * array di master; generator mengenalinya sebagai rumus array.
     */
    #[DataProvider('sampel')]
    public function test_masukan_budget_lintas_titik_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $h = $s['hitung'];
        ['titik' => $titik] = $this->hitungSesi($kunci);
        $m = $titik[0]['masukan_budget'];

        $semuaSuhu = array_merge(...array_column($titik, 'suhu_terkoreksi_per_ulangan'));

        $this->assertSamaExcel($h['massa_maks_r38_g'], $m['massa'], "{$kunci}: massa MAX (R38)");
        $this->assertSamaExcel($h['rho_air_maks_r85'], $m['rho_air'], "{$kunci}: densitas air MAX (R85)");
        $this->assertSamaExcel($h['suhu_maks_z47_c'], max($semuaSuhu), "{$kunci}: suhu MAX (Z47)");
        $this->assertSamaExcel($h['suhu_min_z48_c'], min($semuaSuhu), "{$kunci}: suhu MIN (Z48)");
        $this->assertSamaExcel($h['suhu_rata_rata_z49_c'], $m['suhu_air'], "{$kunci}: suhu rata-rata semua ulangan (Z49)");
        $this->assertSamaExcel($s['budget']['suhu']['rentang_c'], $titik[0]['rentang_suhu'], "{$kunci}: rentang suhu (H21)");

        foreach ($titik as $t) {
            $this->assertSame($m, $t['masukan_budget'], "{$kunci}: satu budget untuk semua titik");
        }

        foreach (['rumus_r38', 'rumus_r85', 'rumus_z47'] as $kunciRumus) {
            $this->assertStringStartsWith('=MAX(', $h[$kunciRumus], "{$kunci}: {$kunciRumus} = MAX di master");
        }

        $this->assertContains('PERHITUNGAN!Z47', $s['audit_sel']['sel_rumus_array'], "{$kunci}: Z47 dikenali sebagai rumus array");
    }

    /**
     * Delapan baris budget (`PERHITUNGAN U95%!A36:K43`). Baris 1-7 sama di semua kolom: U, pembagi, vi, ui, ci, ui*ci,
     * kuadrat, pangkat empat per vi, plus tiga masukan antara (u massa `C20`, u suhu `H25`, u meniskus `B28`). Baris
     * 8 (keterulangan): nama, pembagi, vi, dan ci sama; ANGKA u-nya GR-1 (lihat test selisih).
     */
    #[DataProvider('sampel')]
    public function test_delapan_komponen_budget_sama_kecuali_angka_keterulangan(string $kunci): void
    {
        $b = self::s($kunci)['budget'];
        ['titik' => $titik] = $this->hitungSesi($kunci);
        $t = $titik[0];
        $komponen = $t['komponen_budget'];

        $this->assertCount(8, $komponen, "{$kunci}: delapan komponen (dengan baris keterulangan)");

        $this->assertSamaExcel($b['neraca']['u_massa_g'], $t['masukan_budget']['u_massa'], "{$kunci}: u massa (C20)");
        $this->assertSamaExcel($b['suhu']['u_suhu_c'], $t['masukan_budget']['u_suhu'], "{$kunci}: u suhu (H25)");
        $this->assertSamaExcel($b['meniskus']['u_ml'], $t['masukan_budget']['u_meniskus'], "{$kunci}: u meniskus (B28)");

        foreach ($b['baris'] as $i => $baris) {
            $k = $komponen[$i];
            $nama = "{$kunci}: baris ".($i + 1);

            $this->assertSame($baris['nama']['nilai'], $k['nama'], "{$nama}: nama");
            $this->assertSamaExcel($baris['pembagi'], $k['pembagi'], "{$nama}: pembagi (E)");
            $this->assertSamaExcel($baris['vi'], (float) $k['vi'], "{$nama}: vi (F)");
            $this->assertSamaExcel($baris['ci'], $k['ci'], "{$nama}: ci (H)");

            if ($i === 7) {
                continue; // GR-1: u, ui, ui*ci, dan turunannya baris keterulangan
            }

            $this->assertSamaExcel($baris['u_diperluas'], $k['u_diperluas'], "{$nama}: U (D)");
            $this->assertSamaExcel($baris['ui'], $k['u'], "{$nama}: ui (G)");
            $this->assertSamaExcel($baris['uici'], $k['u'] * $k['ci'], "{$nama}: ui*ci (I)");
            $this->assertSamaExcel($baris['uici_kuadrat'], ($k['u'] * $k['ci']) ** 2, "{$nama}: (ui*ci)^2 (J)");
            $this->assertSamaExcel($baris['uici_pangkat4_per_vi'], ($k['u'] * $k['ci']) ** 4 / $k['vi'], "{$nama}: (ui*ci)^4/vi (K)");
        }
    }

    /**
     * `uc`, `veff`, `k` (TINV), U: agregasi aplikasi (`GumCalculator::agregasiBudget`) atas delapan baris yang SAMA
     * dengan master, yaitu baris keterulangan diganti angka master (`H55` dengan lima nol, ÷ √3). Membuktikan agregasi
     * dan tujuh baris lain setara; satu-satunya yang berbeda di aplikasi adalah angka keterulangan itu (GR-1).
     * `pembanding_master` aplikasi harus memuat angka master tersebut.
     */
    #[DataProvider('sampel')]
    public function test_agregasi_dengan_keterulangan_master_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        ['titik' => $titik] = $this->hitungSesi($kunci);
        $t = $titik[0];

        $h55 = self::nilai(['sel' => 'PERHITUNGAN!H55', 'nilai' => $s['hitung']['rata_rata_stdev_h55']['nilai']]);
        $komponen = V::komponenBudget(['u_keterulangan' => $h55 / sqrt(V::PENGULANGAN)] + $t['masukan_budget']);
        $agregat = app(GumCalculator::class)->agregasiBudget($komponen);

        $this->assertSamaExcel($b['baris'][7]['u_diperluas'], $komponen[7]['u_diperluas'], "{$kunci}: u keterulangan master (D43 = H55 / √3)");
        $this->assertSamaExcel($b['baris'][7]['uici'], $komponen[7]['u'] * $komponen[7]['ci'], "{$kunci}: ui*ci keterulangan master (I43)");

        $this->assertSamaExcel($b['jumlah_uici'], array_sum(array_map(static fn (array $k): float => $k['u'] * $k['ci'], $komponen)), "{$kunci}: jumlah ui*ci (I44)");
        $this->assertSamaExcel($b['jumlah_uici_kuadrat'], array_sum(array_map(static fn (array $k): float => ($k['u'] * $k['ci']) ** 2, $komponen)), "{$kunci}: jumlah (ui*ci)^2 (J44)");
        $this->assertSamaExcel($b['jumlah_k'], array_sum(array_map(static fn (array $k): float => ($k['u'] * $k['ci']) ** 4 / $k['vi'], $komponen)), "{$kunci}: jumlah K (K44)");
        $this->assertSamaExcel($b['uc'], $agregat['ketidakpastian_gabungan'], "{$kunci}: uc (I45)");
        $this->assertSamaExcel($b['veff'], (float) $agregat['derajat_kebebasan_efektif'], "{$kunci}: veff (I46)");
        $this->assertKSamaExcel($b['k'], (float) $agregat['faktor_cakupan_k'], "{$kunci}: k (I47)");
        $this->assertUSamaExcel($b['u'], (float) $agregat['ketidakpastian_diperluas'], "{$kunci}: U (I48)");

        // Angka master yang disimpan aplikasi di jejak sebagai pembanding.
        $p = $t['pembanding_master'];
        $this->assertSamaExcel($s['hitung']['rata_rata_stdev_h55'], $p['stdev_keterulangan_nol_hantu'], "{$kunci}: H55 master di pembanding");
        $this->assertUSamaExcel($b['u'], $p['u95_nol_hantu'], "{$kunci}: U master (I48) di pembanding");
        $this->assertSame(V::NOL_HANTU_MASTER, $s['hitung']['nol_hantu'], "{$kunci}: lima nol hantu");
        $this->assertSame('array', $s['hitung']['jenis_sel_h55'], "{$kunci}: H55 rumus array");
        $this->assertContains('PERHITUNGAN!H55', $s['audit_sel']['sel_rumus_array'], "{$kunci}: H55 tercatat rumus array");
    }

    // ------------------------------------------------------------------ jalur produksi

    /**
     * Satu jalur: `hitungPerGrup()` (dipakai preview, simpan, validator, hitung ulang) memberi V20, error, koreksi,
     * dan uc yang SAMA persis (`assertSame`) dengan `hitungSesi()`; V20 sama dengan master; lalu CMC dari
     * `calibration_capabilities` menjadi lantai: U cetak = MAX(U, CMC) (`J50`). U hitung aplikasi sedikit di bawah
     * master (GR-1) tetapi keduanya di bawah CMC, jadi U cetak dan k (v_eff dipotong ke 51 di kedua sisi) sama.
     */
    #[DataProvider('sampel')]
    public function test_jalur_produksi_v20_u_dan_cmc_sama_dengan_workbook(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $hitungan = $this->hitungProduksi($kunci);
        ['titik' => $titik] = $this->hitungSesi($kunci);

        foreach ($hitungan as $i => $h) {
            $t = $titik[$i];
            $excel = $s['titik'][$i];
            $nama = "{$kunci} titik {$excel['titik_ke']}";

            $this->assertSame($t['v20'], $h['rata_rata'], "{$nama}: V20 jalur produksi = hitungSesi");
            $this->assertSame($t['deviasi'], $h['error'], "{$nama}: error = deviasi");
            $this->assertSame(-$t['deviasi'], $h['koreksi'], "{$nama}: koreksi tersimpan = nominal - V20");
            $this->assertSame($t['agregat']['ketidakpastian_gabungan'], $h['ketidakpastian_gabungan'], "{$nama}: uc");
            $this->assertSame($t['masukan_budget']['u_keterulangan'], $h['type_a'], "{$nama}: type A = keterulangan budget");

            $this->assertSamaExcel($excel['hitung']['v20'], $h['rata_rata'], "{$nama}: V20 tersimpan (H53)");
            $this->assertSamaExcel($excel['hitung']['stdev_v20'], $h['standar_deviasi'], "{$nama}: STDEV V20 tersimpan (H54)");

            $cmc = collect($h['type_b_components'])->firstWhere('sumber', 'perbandingan_cmc');
            $this->assertNotNull($cmc, "{$nama}: baris perbandingan CMC ada di jejak");
            $this->assertSamaExcel($b['cmc'], (float) $cmc['nilai'], "{$nama}: CMC yang dipakai aplikasi (J49)");
            $this->assertSame(
                max((float) $t['agregat']['ketidakpastian_diperluas'], (float) $cmc['nilai']),
                (float) $h['ketidakpastian_diperluas'],
                "{$nama}: U cetak = MAX(U hitung, CMC)",
            );
            $this->assertUSamaExcel($b['u_cetak'], (float) $h['ketidakpastian_diperluas'], "{$nama}: U cetak tersimpan (J50)");

            $this->assertSame((int) floor(self::nilai($b['veff'])), (int) floor((float) $h['derajat_kebebasan_efektif']), "{$nama}: veff dipotong ke bawah sama (51)");
            $this->assertKSamaExcel($b['k'], (float) $h['faktor_cakupan_k'], "{$nama}: k tersimpan (I47)");
        }

        foreach (['ketidakpastian_gabungan', 'derajat_kebebasan_efektif', 'faktor_cakupan_k', 'ketidakpastian_diperluas', 'type_a'] as $kolom) {
            $this->assertSame([$hitungan[0][$kolom]], array_values(array_unique(array_column($hitungan, $kolom))), "{$kunci}: {$kolom} sama di semua titik (satu budget)");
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
     * Blok KONDISI LINGKUNGAN Thermobarometer Lutron: rata-rata, titik koreksi, koreksi, delta, U95 standar, dan U95
     * sertifikat (`SERTIFIKAT!U11:U13`, `X11:X13`). Data thermohygro dari seeder produksi.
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

        foreach (['suhu', 'kelembaban', 'tekanan'] as $parameter) {
            $excel = $s['lingkungan'][$parameter];
            $this->assertNotNull($app[$parameter], "{$kunci}: {$parameter} dihitung");

            foreach ([
                'average' => 'average',
                'indexed_value' => 'indexed_value',
                'koreksi' => 'correction',
                'delta' => 'delta',
                'u95_std_th' => 'u95_std_th',
                'u95_sertifikat' => 'u95_sertifikat',
            ] as $kolomExcel => $kolomApp) {
                $this->assertSamaExcel($excel[$kolomExcel], (float) $app[$parameter][$kolomApp], "{$kunci}: {$parameter} {$kolomExcel}");
            }
        }
    }

    /**
     * Angka lingkungan yang TERCETAK di sertifikat: suhu dan kelembaban = rata-rata + koreksi, tekanan = rata-rata
     * pembacaan awal/akhir; format `0.0`, `0`, `0`; ketidakpastian satu desimal. Dibangun lewat pintu yang sama
     * dengan `CertificateSnapshotBuilder` (`desimalSuhuEnv()`, `tekananEnvSertifikat()`, `Angka::id`).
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
        $p = $this->kondisiTekanan(...$m['tekanan_awal_akhir_hpa']['nilai']);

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
        $this->assertSame($sert['u95_tekanan']['teks'], self::keTitik(Angka::id($p['u95_sertifikat'], 1)), "{$kunci}: teks U95 tekanan");
    }

    // ------------------------------------------------------------------ angka cetak

    /**
     * Baris tabel hasil seperti `CertificateSnapshotBuilder` mengisinya untuk profil ini: standar = nominal, UUT = V20,
     * koreksi dengan tanda cetak profil, U95; format sel dari profil, kecuali `$formatMaster` menimpanya.
     *
     * @param  array<string, string>|null  $formatMaster
     * @return array<string, string> teks per kolom (titik desimal)
     */
    private function teksCetak(string $kunci, int $indeksTitik, ?array $formatMaster = null): array
    {
        $s = self::s($kunci);
        $h = $this->hitungProduksi($kunci)[$indeksTitik];
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));
        $nominal = self::nilai($s['titik'][$indeksTitik]['masukan_diketik']['nominal_ml']);

        $format = $formatMaster ?? TataLetakSertifikat::normalisasiFormat($profil->formatKolomSertifikat(new CalibrationSession, $nominal, 'mL'));
        $baris = [
            'standard_value' => $nominal,
            'unit_under_test' => $h['rata_rata'],
            'correction' => $profil->tandaKoreksiSertifikat() * $h['koreksi'],
            'u95' => $h['ketidakpastian_diperluas'],
            'desimal' => $profil->desimalSertifikat(),
            'desimal_u95' => $profil->desimalU95(),
            'tanda_nol' => $profil->tandaNolDicetak(),
            'standar_ringkas' => $profil->nolBelakangStandarDibuang(),
            'format' => $format,
        ];

        $teks = [];
        foreach (['standar', 'uut', 'koreksi', 'u95'] as $kolom) {
            $teks[$kolom] = self::keTitik(TataLetakSertifikat::teksSel($baris, $kolom, [], $profil->desimalSertifikat()));
        }
        $teks['k'] = self::keTitik(TataLetakSertifikat::teksK($baris, (float) $h['faktor_cakupan_k']));
        $teks['koreksi_nilai'] = (string) $baris['correction'];

        return $teks;
    }

    /** @return array<string, string> format sel master per kolom cetak (`SERTIFIKAT!E21:S23`, `Q26`, `V27`) */
    private static function formatMaster(array $s, int $indeksTitik): array
    {
        $titik = $s['titik'][$indeksTitik]['sertifikat'];

        return [
            'standar' => $titik['nominal']['format'],
            'uut' => $titik['v20']['format'],
            'koreksi' => $titik['koreksi']['format'],
            'u95' => $s['sertifikat']['u95']['format'],
            'k' => $s['sertifikat']['k']['format'],
        ];
    }

    /**
     * Angka tercetak per titik: Standard Value, Actual Volume, Correction, U95, k. Dicetak dengan FORMAT SEL MASTER
     * dan dengan format bawaan aplikasi; keduanya sama dengan teks master (format Graduated aplikasi = master, K-50-15).
     */
    #[DataProvider('sampel')]
    public function test_angka_cetak_sama_dengan_master_dengan_format_master_dan_format_aplikasi(string $kunci): void
    {
        $s = self::s($kunci);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));

        foreach ($s['titik'] as $i => $excel) {
            $c = $excel['sertifikat'];
            $nama = "{$kunci} titik {$excel['titik_ke']}";
            $nominal = self::nilai($excel['masukan_diketik']['nominal_ml']);

            $this->assertSame(
                self::formatMaster($s, $i),
                $profil->formatKolomSertifikat(new CalibrationSession, $nominal, 'mL'),
                "{$nama}: format sel aplikasi = format sel master",
            );

            foreach ([
                'format master' => $this->teksCetak($kunci, $i, self::formatMaster($s, $i)),
                'format aplikasi' => $this->teksCetak($kunci, $i),
            ] as $jalur => $teks) {
                $this->assertSame($c['nominal']['teks'], $teks['standar'], "{$nama} ({$jalur}): Standard Value");
                $this->assertSame($c['v20']['teks'], $teks['uut'], "{$nama} ({$jalur}): Actual Volume");
                $this->assertSame($c['koreksi']['teks'], $teks['koreksi'], "{$nama} ({$jalur}): Correction");
                $this->assertSame($s['sertifikat']['u95']['teks'], $teks['u95'], "{$nama} ({$jalur}): U95");
                $this->assertSame($s['sertifikat']['k']['teks'], $teks['k'], "{$nama} ({$jalur}): k");
            }

            // Tanda koreksi cetak: master `S21 = N21 - E21` = V20 - nominal; aplikasi mencetak tanda * koreksi tersimpan.
            $this->assertSamaExcel($c['koreksi'], (float) $this->teksCetak($kunci, $i)['koreksi_nilai'], "{$nama}: nilai koreksi cetak (S)");
        }
    }

    // ------------------------------------------------------------------ selisih (menunggu keputusan TM)

    /**
     * SELISIH GR-1 — keterulangan budget. Master `PERHITUNGAN!H55 = STDEV(IFERROR(H54:Q54,""))` menyapu kelima kolom
     * titik; kolom titik 1, 2, 3 (`H54`, `J54`, `L54`) berisi STDEV V20, tetapi `I54`, `K54`, `M54`, `O54`, `Q54` kosong
     * dan dibaca nol oleh `IFERROR(...,"")` dalam rumus array (`N54`/`P54` galat jadi teks dan tidak ikut). Jadi master
     * mengambil STDEV dari 3 nilai nyata ditambah 5 nol. Aplikasi mengikuti aturan repo ("sel kosong dibaca nol: jangan
     * pernah ditiru") dan memakai STDEV tiga nilai nyata; angka master disimpan di jejak (`pembanding_master`).
     * Pengaruhnya pada sampel ini: u keterulangan 0,0204 vs 0,0193; uc, v_eff, dan U bergeser ~1e-3 relatif, keduanya
     * di bawah CMC 0,34, jadi angka cetak (U95 0,34; k 2) sama. Pada sampel dengan U hitung di atas CMC, selisih ini
     * tampil di sertifikat. TM yang memutuskan: tetap hitung nyata (aplikasi sekarang) atau tiru master.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('sampel')]
    public function test_selisih_gr1_keterulangan_master_dengan_lima_nol_aplikasi_tiga_titik_nyata(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        ['titik' => $titik] = $this->hitungSesi($kunci);
        $t = $titik[0];
        $hitungan = $this->hitungProduksi($kunci);

        $stdevTitik = array_map(static fn (array $x): float => self::nilai($x['hitung']['stdev_v20']), $s['titik']);
        $this->assertCount(3, $stdevTitik, "{$kunci}: tiga STDEV titik nyata");

        // Sisi master: lima nol hantu ikut STDEV, lalu ÷ √3 (D43).
        $h55 = self::stdevSampel(array_merge($stdevTitik, array_fill(0, 5, 0.0)));
        $this->assertSamaHitungUlang($h55, self::nilai($s['hitung']['rata_rata_stdev_h55']), "{$kunci}: H55 master = STDEV(3 nyata + 5 nol)");
        $this->assertSamaHitungUlang($h55 / sqrt(3), self::nilai($b['baris'][7]['u_diperluas']), "{$kunci}: D43 master = H55 / √3");

        // Sisi aplikasi: STDEV tiga nilai nyata, ÷ √3.
        $nyata = self::stdevSampel($stdevTitik);
        $this->assertSamaHitungUlang($nyata, $t['pembanding_master']['stdev_keterulangan_benar'], "{$kunci}: STDEV nyata di pembanding");
        $this->assertSamaHitungUlang($nyata / sqrt(3), $t['masukan_budget']['u_keterulangan'], "{$kunci}: u keterulangan aplikasi");
        $this->assertSame(3, $t['pembanding_master']['jumlah_titik_budget'], "{$kunci}: tiga titik di budget");

        $relUlang = abs($t['masukan_budget']['u_keterulangan'] - self::nilai($b['baris'][7]['u_diperluas'])) / self::nilai($b['baris'][7]['u_diperluas']);
        $this->assertGreaterThan(0.01, $relUlang, "{$kunci}: u keterulangan aplikasi menyimpang dari master (GR-1)");

        $relUc = abs($t['agregat']['ketidakpastian_gabungan'] - self::nilai($b['uc'])) / self::nilai($b['uc']);
        $relU = abs($t['agregat']['ketidakpastian_diperluas'] - self::nilai($b['u'])) / self::nilai($b['u']);
        $this->assertGreaterThan(1e-4, $relUc, "{$kunci}: uc aplikasi menyimpang dari master (GR-1)");
        $this->assertLessThan(1e-2, $relUc, "{$kunci}: uc menyimpang kecil (~1e-3)");
        $this->assertGreaterThan(1e-4, $relU, "{$kunci}: U hitung aplikasi menyimpang dari master (GR-1)");
        $this->assertLessThan(1e-2, $relU, "{$kunci}: U menyimpang kecil (~1e-3)");

        // Angka cetak tidak terpengaruh di sampel ini: kedua U di bawah lantai CMC, k dari v_eff yang sama dipotong.
        $cmc = self::nilai($b['cmc']);
        $this->assertLessThan($cmc, $t['agregat']['ketidakpastian_diperluas'], "{$kunci}: U aplikasi di bawah CMC");
        $this->assertLessThan($cmc, self::nilai($b['u']), "{$kunci}: U master di bawah CMC");
        $this->assertUSamaExcel($s['sertifikat']['u95'], (float) $hitungan[0]['ketidakpastian_diperluas'], "{$kunci}: U95 tercetak sama (= CMC)");
        $this->assertSame(
            (int) floor(self::nilai($b['veff'])),
            (int) floor($t['agregat']['derajat_kebebasan_efektif']),
            "{$kunci}: v_eff dipotong sama, maka k sama",
        );

        // Catatan audit di jejak sesi memuat kedua sisi (AGENTS.md olah data butir 4).
        $catatan = collect($hitungan[0]['type_b_components'])->firstWhere('sumber', 'volumetric_keterulangan_tanpa_nol_hantu');
        $this->assertNotNull($catatan, "{$kunci}: catatan audit GR-1 ada di jejak sesi");
        $this->assertStringContainsString('H55', $catatan['keterangan'], "{$kunci}: catatan menyebut sel master");
        $this->assertSamaExcel($s['hitung']['rata_rata_stdev_h55'], (float) $catatan['nilai'], "{$kunci}: nilai master di catatan");
    }

    /**
     * GR-1 dengan saklar `volumetrik_graduated.keterulangan_sel_kosong` = `ikut_master_nol` (keputusan pemilik 8 Des
     * 2026): H55 master (lima nol), u keterulangan = D43, uc = I45, U = I48 master.
     */
    #[DataProvider('sampel')]
    public function test_gr1_saklar_ikut_master_nol_sama_master(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $this->pakaiPenetapan(V::PARAMETER_KETERULANGAN_SEL_KOSONG, V::PILIHAN_IKUT_MASTER_NOL, '2000-01-01');
        ['titik' => $titik] = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => $this->hitungSesi($kunci));
        $t = $titik[0];

        $this->assertSamaExcel($s['hitung']['rata_rata_stdev_h55'], $t['pembanding_master']['stdev_keterulangan_nol_hantu'], "{$kunci}: H55 master");
        $this->assertSamaExcel(['sel' => 'PERHITUNGAN U95%!D43', 'nilai' => self::nilai($b['baris'][7]['u_diperluas'])], $t['masukan_budget']['u_keterulangan'], "{$kunci}: D43");
        $this->assertSamaExcel(['sel' => 'PERHITUNGAN U95%!I45', 'nilai' => self::nilai($b['uc'])], $t['agregat']['ketidakpastian_gabungan'], "{$kunci}: uc (I45)");
        $this->assertUSamaExcel(['sel' => 'PERHITUNGAN U95%!I48', 'nilai' => self::nilai($b['u'])], $t['agregat']['ketidakpastian_diperluas'], "{$kunci}: U (I48)");
        $this->assertSame('ikut_master_nol', $t['pembanding_master']['pilihan_keterulangan']);
    }

    // ------------------------------------------------------------------ catatan master (tanpa selisih angka)

    /**
     * Pertanyaan lab no. 11: label master `Correction = Equipment Nominal - V20` (`PERHITUNGAN U95%!D6`), tetapi sel
     * cetak `S21 = N21 - E21` = V20 - nominal. Aplikasi mencetak V20 - nominal (`tandaKoreksiSertifikat() = -1` atas
     * koreksi tersimpan nominal - V20), sama dengan sel cetak. Angkanya sama; yang janggal labelnya.
     */
    #[DataProvider('sampel')]
    public function test_label_koreksi_master_berlawanan_dengan_sel_cetak_aplikasi_mengikuti_sel_cetak(string $kunci): void
    {
        $s = self::s($kunci);

        $this->assertSame('Equipment Nominal - V20', $s['budget']['label_koreksi_rumus']['nilai'], "{$kunci}: label D6");

        foreach ($s['titik'] as $excel) {
            $c = $excel['sertifikat'];
            $this->assertSamaHitungUlang(
                self::nilai($c['v20']) - self::nilai($c['nominal']),
                self::nilai($c['koreksi']),
                "titik {$excel['titik_ke']}: S = N - E (V20 - nominal)",
            );
        }

        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));
        $this->assertSame(-1, $profil->tandaKoreksiSertifikat(), "{$kunci}: aplikasi mencetak V20 - nominal");
    }

    /**
     * Pertanyaan lab no. 5: tanda ci muai. Master Graduated `H41` negatif (`-(J3*(J6-J4))/...`), master Fixed positif;
     * aplikasi meniru masing-masing (`TANDA_CI_MUAI`). Baris 6 budget sama dengan master (test budget), di sini
     * tandanya dikunci sebagai catatan.
     */
    #[DataProvider('sampel')]
    public function test_tanda_ci_muai_graduated_negatif_ditiru(string $kunci): void
    {
        $s = self::s($kunci);
        ['titik' => $titik] = $this->hitungSesi($kunci);

        $this->assertLessThan(0.0, self::nilai($s['budget']['baris'][5]['ci']), "{$kunci}: ci muai master negatif (H41)");
        $this->assertLessThan(0.0, $titik[0]['komponen_budget'][5]['ci'], "{$kunci}: ci muai aplikasi negatif");
        $this->assertSame(-1, V::TANDA_CI_MUAI['graduated']);
        $this->assertSame(1, V::TANDA_CI_MUAI['fixed']);
    }

    /**
     * Pertanyaan lab no. 4: sel satuan dan ± kolom Tekanan Udara di SERTIFIKAT (`V13`, `W13`, `Y13`) berisi `#REF!`
     * (rujukan putus). Titik 4 dan 5 (`PERHITUNGAN!N53`, `P53`) galat `#VALUE!` karena tidak diisi; aplikasi tidak
     * punya padanannya dan hanya menghitung titik yang diisi.
     */
    #[DataProvider('sampel')]
    public function test_sel_master_putus_dan_titik_kosong_tercatat(string $kunci): void
    {
        $s = self::s($kunci);

        foreach (['V13', 'W13', 'Y13'] as $sel) {
            $this->assertSame('#REF!', $s['sertifikat']['sel_rujukan_putus'][$sel]['galat'], "{$kunci}: SERTIFIKAT!{$sel} #REF!");
            $this->assertNull($s['sertifikat']['sel_rujukan_putus'][$sel]['nilai']);
        }

        foreach (['v20_titik_4', 'v20_titik_5'] as $kunciTitik) {
            $this->assertSame('#VALUE!', $s['titik_kosong'][$kunciTitik]['galat'], "{$kunci}: {$kunciTitik} galat di master");
        }

        $this->assertCount(3, $this->hitungProduksi($kunci), "{$kunci}: aplikasi hanya menghitung tiga titik terisi");
    }

    /**
     * Pertanyaan lab no. 12: alat berskala butuh minimal dua titik. STDEV satu angka tidak terdefinisi; master
     * menyembunyikannya dengan nol hantu (`IFERROR(...,"")`). Aplikasi menolak satu titik dengan alasan terbaca,
     * dan satu titik yang ditolak menahan titik lain (satu budget untuk semua titik).
     */
    #[DataProvider('sampel')]
    public function test_satu_titik_ditolak_minimal_dua(string $kunci): void
    {
        $s = self::s($kunci);
        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => (new V)->hitungSesi('graduated', [$this->masukanTitik($s)[0]], $this->blokSesi($s), null, V::parameterBawaan()));

        $this->assertFalse($hasil['boleh_terbit'], "{$kunci}: satu titik tidak boleh terbit");
        $this->assertCount(1, $hasil['ditolak']);
        $this->assertStringContainsString('minimal dua', $hasil['ditolak'][0]['alasan'], "{$kunci}: alasan menyebut minimal dua titik");
        $this->assertSame([], $hasil['titik'], "{$kunci}: tidak ada baris hitungan");
    }

    /**
     * Saklar `volumetrik.rumus_v20` (paritas 48 profil, 10 Des 2026) juga memegang keluarga Graduated (Gelas Ukur,
     * Buret, Pipet Ukur): bawaan `master_h60` = V20 per ulangan Excel (`H50:H52`); `iso_4787` = rumus ISO per ulangan,
     * V20 titik = rata-ratanya. Suhu air sampel > 20 C, jadi ISO lebih kecil dari master di setiap titik.
     */
    public function test_saklar_rumus_v20_graduated_bawaan_sama_excel_dan_iso_per_ulangan(): void
    {
        $s = self::s('GU-100');
        ['praolah' => $praolah, 'titik' => $bawaan] = $this->hitungSesi('GU-100');
        $this->pakaiPenetapan(V::PARAMETER_RUMUS_V20, 'iso_4787', '2000-01-01');
        ['titik' => $iso] = $this->hitungSesi('GU-100');

        foreach ($s['titik'] as $i => $excel) {
            $nama = "GU-100 titik {$excel['titik_ke']}";
            $this->assertSamaExcel($excel['hitung']['v20'], $bawaan[$i]['v20'], "{$nama}: bawaan = H53");

            $harap = [];
            foreach ($bawaan[$i]['massa_per_ulangan'] as $k => $massa) {
                $harap[] = V::v20(
                    $massa, $bawaan[$i]['rho_air_per_ulangan'][$k], $praolah['rho_udara'], $praolah['gamma'],
                    $bawaan[$i]['suhu_terkoreksi_per_ulangan'][$k], self::nilai($s['hitung']['rho_anak_timbangan']), V::RUMUS_V20_ISO,
                );
            }

            $this->assertEqualsWithDelta(array_sum($harap) / count($harap), $iso[$i]['v20'], 1e-9, "{$nama}: ISO = rata-rata V20 ISO per ulangan");
            $this->assertNotSame($bawaan[$i]['v20'], $iso[$i]['v20'], "{$nama}: ISO beda dari master");
        }
    }
}
