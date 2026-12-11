<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\LabuUkurProfile;
use App\Services\Calibration\Profiles\PipetVolumeProfile;
use App\Services\Calibration\TabelStandarVolumetric;
use App\Services\Calibration\VolumetricGlasswareCalculator as V;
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
 * PARITAS Volumetric Fixed (Labu Ukur dan Pipet Volume), metode Rev.7: aplikasi lawan tujuh workbook lab
 * (`Labu Ukur LU-200-1`, `LU-250-1`, `LU-500-1`, `Pipet Ukur PV 0.5`, `PV 2`, `PV 3`, `PV 4`), tahap demi tahap.
 * Fixture `tests/Fixtures/paritas/volumetrik-fixed.json`, dibangun `docs/skrip/gen-fixture-paritas-volumetrik-fixed.py`
 * dari nilai-cache workbook (rantai direkonstruksi dari sel dasar; k dan U ikut toleransi TINV Excel, 1e-9).
 *
 * Titik panggil: `VolumetricGlasswareProfile::hitungPerGrup()` (jalur preview, simpan, `CalibrationValidator`, dan
 * `HitungUlangSesi`) untuk angka akhir dan CMC dari `calibration_capabilities` hasil seeder produksi;
 * `VolumetricGlasswareCalculator::hitungSesi()` dengan `parameterRev7()` untuk tiap tahap antara.
 *
 * Selisih yang dikunci (nomor di `docs/paritas-volumetrik.md`):
 *  VF-1 format sel cetak: master Rev.7 memformat per alat (LU `0.00`, PV `0.000`/`0.0000`), aplikasi satu format
 *       tetap `0.0`/`0.0000` (K-50-15, master 2026 menang). Nilainya sama; yang berbeda jumlah desimal tercetak.
 */
#[Group('paritas')]
class ParitasVolumetrikFixedTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const SAMPEL = ['LU-200-1', 'LU-250-1', 'LU-500-1', 'PV-0.5', 'PV-2', 'PV-3', 'PV-4'];

    private const LUTRON = 'Thermobarometer Lutron';

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanAnalitik([], thermohygro: true);
    }

    /** @return array<string, mixed> */
    private static function s(string $kunci): array
    {
        return self::fixtureParitas('volumetrik-fixed')['sampel'][$kunci];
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
            'resolusi_ml' => null,
            'kapasitas_ml' => self::nilai($a['nominal']),
            'neraca' => $a['neraca']['nilai'],
            'suhu_awal' => $m['suhu_ruang_awal_akhir_c']['nilai'][0],
            'suhu_akhir' => $m['suhu_ruang_awal_akhir_c']['nilai'][1],
            'kelembaban_awal' => $m['kelembaban_awal_akhir_pct']['nilai'][0],
            'kelembaban_akhir' => $m['kelembaban_awal_akhir_pct']['nilai'][1],
            'tekanan_awal' => $m['tekanan_awal_akhir_hpa']['nilai'][0],
            'tekanan_akhir' => $m['tekanan_awal_akhir_hpa']['nilai'][1],
        ];
    }

    /** @return list<array<string, mixed>> masukan titik `hitungSesi()` */
    private function masukanTitik(array $s): array
    {
        $m = $s['masukan_diketik'];

        return [[
            'titik_ke' => 1,
            'nominal' => self::nilai($s['alat']['titik_ukur']),
            'kosong' => $m['kosong_g']['nilai'],
            'isi' => $m['isi_g']['nilai'],
            'suhu' => $m['suhu_air_awal_akhir_c']['nilai'],
        ]];
    }

    /**
     * Satu sampel lewat `hitungSesi()` dengan parameter Rev.7 profil Fixed (tahap antara).
     *
     * @return array{praolah: array<string, mixed>, titik: array<string, mixed>}
     */
    private function hitungSesi(string $kunci): array
    {
        $s = self::s($kunci);
        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => (new V)->hitungSesi('fixed', $this->masukanTitik($s), $this->blokSesi($s), null, V::parameterRev7()));

        $this->assertTrue($hasil['boleh_terbit'], "{$kunci}: sesi harus bisa terbit");
        $this->assertSame([], $hasil['ditolak'], "{$kunci}: tidak ada titik ditolak");
        $this->assertCount(1, $hasil['titik'], "{$kunci}: satu titik");

        return ['praolah' => $hasil['praolah'], 'titik' => $hasil['titik'][0]];
    }

    /**
     * Satu sampel lewat jalur produksi: profil dari registry (`LabuUkurProfile`/`PipetVolumeProfile`),
     * `hitungPerGrup()`, CMC dari `calibration_capabilities`.
     *
     * @return array<string, mixed> baris `hitungan` pertama
     */
    private function hitungProduksi(string $kunci): array
    {
        $s = self::s($kunci);
        $m = $s['masukan_diketik'];
        $alat = $this->alat($s);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);

        $blok = $this->blokSesi($s);
        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): ?array => $profil->hitungPerGrup([[
            'titik_ke' => 1,
            'titik_ukur' => self::nilai($s['alat']['titik_ukur']),
            'pembacaan' => [],
            'standard' => null,
            'konteks' => [
                'spesifikasi_alat' => ['volumetric' => [
                    'kelas' => $blok['kelas'],
                    'toleransi_ml' => $blok['toleransi_ml'],
                    'kapasitas_ml' => $blok['kapasitas_ml'],
                    'neraca' => $blok['neraca'],
                ]],
                'suhu_awal' => $blok['suhu_awal'], 'suhu_akhir' => $blok['suhu_akhir'],
                'kelembaban_awal' => $blok['kelembaban_awal'], 'kelembaban_akhir' => $blok['kelembaban_akhir'],
                'tekanan_awal' => $blok['tekanan_awal'], 'tekanan_akhir' => $blok['tekanan_akhir'],
                'vol_kosong' => $m['kosong_g']['nilai'],
                'vol_isi' => $m['isi_g']['nilai'],
                'vol_suhu' => $m['suhu_air_awal_akhir_c']['nilai'],
            ],
        ]], $alat));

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
     * Konstanta aplikasi = sel workbook: neraca (`DATABASE!AD19:AE21` lewat `PERHITUNGAN U95%!C13`/`C17`),
     * U95 termometer dan sensor (`H13`/`H17`), diameter meniskus (`B29`, tabel `Tabel_Diameter`), indeks nominal
     * dan CMC tabel (`B48`/`J48`), dan baris CMC di `calibration_capabilities` (seeder produksi).
     */
    #[DataProvider('sampel')]
    public function test_konstanta_aplikasi_sama_dengan_workbook(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $tabel = new TabelStandarVolumetric;
        $jenis = $s['alat']['jenis']['nilai'];

        $neraca = $tabel->neraca('fixed', $s['alat']['neraca']['nilai']);
        $this->assertNotNull($neraca, "{$kunci}: neraca ada di tabel Fixed");
        $this->assertSamaExcel($b['neraca']['resolusi_g'], (float) $neraca['resolusi_g'], "{$kunci}: resolusi neraca (C13)");
        $this->assertSamaExcel($b['neraca']['stdev_neraca_g'], (float) $neraca['stdev_g'], "{$kunci}: stdev neraca (C17)");

        $u95 = $tabel->u95Suhu();
        $this->assertSamaExcel($b['suhu']['u95_termometer'], $u95['termometer_c'], "{$kunci}: U95 termometer (H13)");
        $this->assertSamaExcel($b['suhu']['u95_sensor'], $u95['sensor_c'], "{$kunci}: U95 sensor (H17)");

        $this->assertSamaExcel($b['meniskus']['diameter_mm'], (float) $tabel->diameterMaksimum(self::nilai($s['alat']['toleransi_ml'])), "{$kunci}: diameter (B29)");
        $this->assertSamaExcel($b['nominal_terindeks'], (float) $tabel->nominalTerindeks($jenis, self::nilai($s['alat']['nominal'])), "{$kunci}: nominal terindeks (B48)");
        $this->assertSamaExcel($b['cmc'], (float) $tabel->cmc($jenis, self::nilai($s['alat']['nominal'])), "{$kunci}: CMC tabel (J48)");

        $kategori = EquipmentCategory::where('organization_id', 1)->where('kode', 'volume')->firstOrFail();
        $baris = CalibrationCapability::where('equipment_category_id', $kategori->id)
            ->where('nama_alat', $jenis)
            ->where('range_max', self::nilai($b['nominal_terindeks']))
            ->firstOrFail();
        $this->assertSamaExcel($b['cmc'], (float) $baris->ketidakpastian_terbaik, "{$kunci}: CMC di calibration_capabilities (seeder produksi)");
    }

    public function test_profil_terpilih_untuk_labu_ukur_dan_pipet_volume(): void
    {
        $registry = app(CalibrationProfileRegistry::class);

        foreach (self::SAMPEL as $kunci) {
            $s = self::s($kunci);
            $this->assertInstanceOf(
                str_starts_with($kunci, 'LU') ? LabuUkurProfile::class : PipetVolumeProfile::class,
                $registry->untukAlat($this->alat($s)),
                "{$kunci}: profil menurut jenis alat",
            );
        }
    }

    // ------------------------------------------------------------------ tahap antara

    /**
     * Massa isi, suhu terkoreksi (kalibrator + sensor PRT), rata-ratanya, rentang suhu `O35 - P35`, densitas udara
     * (`H57`), densitas air tiap ulangan (`N43:N45`, ulangan 1 dan 2 dari 25,5 yang diketik, ulangan 3 dari suhu),
     * V20 (`H60`) dan deviasi, semuanya dari nilai mentah yang sama dengan sel master.
     */
    #[DataProvider('sampel')]
    public function test_massa_suhu_densitas_dan_v20_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $h = $s['hitung'];
        ['praolah' => $praolah, 'titik' => $t] = $this->hitungSesi($kunci);

        $this->assertDeretSama($h['massa_ulangan_g'], $t['massa_per_ulangan'], "{$kunci}: massa per ulangan");
        $this->assertSamaExcel($h['massa_rata_rata_g'], $t['massa_rata_rata'], "{$kunci}: massa rata-rata (N29)");

        $this->assertDeretSama($h['suhu_air_terkoreksi_c'], $t['suhu_terkoreksi_per_bacaan'], "{$kunci}: suhu terkoreksi per bacaan (H39:M39)");
        $this->assertSamaExcel($h['suhu_rata_rata_c'], $t['suhu_rata_rata'], "{$kunci}: suhu rata-rata (N35)");

        $this->assertSamaExcel($h['suhu_maks_o35_c'], max(array_slice($t['suhu_terkoreksi_per_bacaan'], 0, 5)), "{$kunci}: O35 = MAX(H39:L39)");
        $this->assertSamaExcel($h['suhu_min_p35_c'], min($t['suhu_terkoreksi_per_bacaan']), "{$kunci}: P35 = MIN(H39:M39)");
        $this->assertSamaHitungUlang(
            self::nilai($h['suhu_maks_o35_c']) - self::nilai($h['suhu_min_p35_c']),
            $t['rentang_suhu'],
            "{$kunci}: rentang suhu (U95!H21)",
        );

        $this->assertSamaExcel($h['rho_udara'], $praolah['rho_udara'], "{$kunci}: densitas udara (H57)");
        $this->assertSamaExcel($h['gamma'], $praolah['gamma'], "{$kunci}: koefisien muai (H59)");
        $this->assertSamaExcel($h['rho_anak_timbangan'], $t['masukan_budget']['rho_anak_timbangan'], "{$kunci}: densitas anak timbangan (H58)");

        $this->assertDeretSama($h['rho_air_ulangan'], $t['rho_air_per_ulangan'], "{$kunci}: densitas air per ulangan");
        $this->assertSamaExcel($h['rho_air_rata_rata'], $t['rho_air_rata_rata'], "{$kunci}: densitas air rata-rata (N45)");

        $this->assertSamaExcel($h['v20'], $t['v20'], "{$kunci}: V20 (H60)");
        $this->assertSamaExcel($h['deviasi'], $t['deviasi'], "{$kunci}: V20 - nominal");
    }

    /**
     * Tujuh baris budget Rev.7 (`PERHITUNGAN U95%!A36:K42`): U, pembagi, vi, ui, ci, ui*ci, kuadrat, pangkat
     * empat per vi, dan tiga masukan antaranya (u massa `C20`, u suhu `H25`, u meniskus `B32`).
     */
    #[DataProvider('sampel')]
    public function test_tujuh_komponen_budget_sama(string $kunci): void
    {
        $b = self::s($kunci)['budget'];
        ['titik' => $t] = $this->hitungSesi($kunci);
        $komponen = $t['komponen_budget'];

        $this->assertCount(7, $komponen, "{$kunci}: tujuh komponen (Rev.7 tanpa baris keterulangan)");
        $this->assertNull($t['masukan_budget']['u_keterulangan'], "{$kunci}: keterulangan tidak masuk budget Rev.7");

        $this->assertSamaExcel($b['neraca']['u_massa_g'], $t['masukan_budget']['u_massa'], "{$kunci}: u massa (C20)");
        $this->assertSamaExcel($b['suhu']['u_suhu_c'], $t['masukan_budget']['u_suhu'], "{$kunci}: u suhu (H25)");
        $this->assertSamaExcel($b['meniskus']['u_ml'], $t['masukan_budget']['u_meniskus'], "{$kunci}: u meniskus (B32)");

        foreach ($b['baris'] as $i => $baris) {
            $k = $komponen[$i];
            $nama = "{$kunci}: baris ".($i + 1);

            $this->assertSame($baris['nama']['nilai'], $k['nama'], "{$nama}: nama");
            $this->assertSamaExcel($baris['u_diperluas'], $k['u_diperluas'], "{$nama}: U (D)");
            $this->assertSamaExcel($baris['pembagi'], $k['pembagi'], "{$nama}: pembagi (E)");
            $this->assertSamaExcel($baris['vi'], (float) $k['vi'], "{$nama}: vi (F)");
            $this->assertSamaExcel($baris['ui'], $k['u'], "{$nama}: ui (G)");
            $this->assertSamaExcel($baris['ci'], $k['ci'], "{$nama}: ci (H)");
            $this->assertSamaExcel($baris['uici'], $k['u'] * $k['ci'], "{$nama}: ui*ci (I)");
            $this->assertSamaExcel($baris['uici_kuadrat'], ($k['u'] * $k['ci']) ** 2, "{$nama}: (ui*ci)^2 (J)");
            $this->assertSamaExcel($baris['uici_pangkat4_per_vi'], ($k['u'] * $k['ci']) ** 4 / $k['vi'], "{$nama}: (ui*ci)^4/vi (K)");
        }
    }

    /** `uc`, `veff`, `k` (TINV), U, dari agregasi yang sama dengan jalur produksi. */
    #[DataProvider('sampel')]
    public function test_uc_veff_k_dan_u_sama(string $kunci): void
    {
        $b = self::s($kunci)['budget'];
        ['titik' => $t] = $this->hitungSesi($kunci);
        $agregat = $t['agregat'];

        $jumlahKuadrat = array_sum(array_map(static fn (array $k): float => ($k['u'] * $k['ci']) ** 2, $t['komponen_budget']));
        $jumlahK = array_sum(array_map(static fn (array $k): float => ($k['u'] * $k['ci']) ** 4 / $k['vi'], $t['komponen_budget']));

        $this->assertSamaExcel($b['jumlah_uici_kuadrat'], $jumlahKuadrat, "{$kunci}: jumlah (ui*ci)^2 (J43)");
        $this->assertSamaExcel($b['jumlah_k'], $jumlahK, "{$kunci}: jumlah K (K43)");
        $this->assertSamaExcel($b['uc'], $agregat['ketidakpastian_gabungan'], "{$kunci}: uc (I44)");
        $this->assertSamaExcel($b['veff'], (float) $agregat['derajat_kebebasan_efektif'], "{$kunci}: veff (I45)");
        $this->assertKSamaExcel($b['k'], (float) $agregat['faktor_cakupan_k'], "{$kunci}: k (I46)");
        $this->assertUSamaExcel($b['u'], (float) $agregat['ketidakpastian_diperluas'], "{$kunci}: U (I47)");
    }

    // ------------------------------------------------------------------ jalur produksi

    /**
     * Satu jalur: `hitungPerGrup()` (dipakai preview, simpan, validator, hitung ulang) memberi V20, error, koreksi,
     * uc, veff, k, dan U yang SAMA persis (`assertSame`) dengan `hitungSesi()` di atas, lalu CMC dari
     * `calibration_capabilities` menjadi lantai: U cetak = MAX(U, CMC) (`J49`).
     */
    #[DataProvider('sampel')]
    public function test_jalur_produksi_v20_u_dan_cmc_sama_dengan_workbook(string $kunci): void
    {
        $s = self::s($kunci);
        $b = $s['budget'];
        $h = $this->hitungProduksi($kunci);
        ['titik' => $t] = $this->hitungSesi($kunci);

        $this->assertSame($t['v20'], $h['rata_rata'], "{$kunci}: V20 jalur produksi = hitungSesi");
        $this->assertSame($t['deviasi'], $h['error'], "{$kunci}: error = deviasi");
        $this->assertSame(-$t['deviasi'], $h['koreksi'], "{$kunci}: koreksi tersimpan = nominal - V20");
        $this->assertSame($t['agregat']['ketidakpastian_gabungan'], $h['ketidakpastian_gabungan'], "{$kunci}: uc");

        $this->assertSamaExcel($s['hitung']['v20'], $h['rata_rata'], "{$kunci}: V20 tersimpan (H60)");
        $this->assertSamaExcel($b['uc'], $h['ketidakpastian_gabungan'], "{$kunci}: uc tersimpan (I44)");
        $this->assertSamaExcel($b['veff'], (float) $h['derajat_kebebasan_efektif'], "{$kunci}: veff tersimpan (I45)");
        $this->assertKSamaExcel($b['k'], (float) $h['faktor_cakupan_k'], "{$kunci}: k tersimpan (I46)");
        $this->assertUSamaExcel($b['u_cetak'], (float) $h['ketidakpastian_diperluas'], "{$kunci}: U cetak tersimpan (J49)");

        $cmc = collect($h['type_b_components'])->firstWhere('sumber', 'perbandingan_cmc');
        $this->assertNotNull($cmc, "{$kunci}: baris perbandingan CMC ada di jejak");
        $this->assertSamaExcel($b['cmc'], (float) $cmc['nilai'], "{$kunci}: CMC yang dipakai aplikasi (J48)");
        $this->assertSame(
            max((float) $t['agregat']['ketidakpastian_diperluas'], (float) $cmc['nilai']),
            (float) $h['ketidakpastian_diperluas'],
            "{$kunci}: U cetak = MAX(U hitung, CMC)",
        );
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
     * sertifikat (`SERTIFIKAT!U11:U13`, `W11:W13`). Data thermohygro dari seeder produksi.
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
    private function teksCetak(string $kunci, ?array $formatMaster = null): array
    {
        $s = self::s($kunci);
        $h = $this->hitungProduksi($kunci);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));
        $nominal = self::nilai($s['alat']['titik_ukur']);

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

        return $teks;
    }

    /** @return array<string, string> format sel master per kolom cetak (`SERTIFIKAT!E17:K17` dst.) */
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

    /**
     * Nilai yang dihitung aplikasi, dicetak dengan FORMAT SEL MASTER per alat, = teks yang dicetak master
     * (`SERTIFIKAT`: Standard Value, UUT, Correction, U95, k). Membuktikan angkanya sama sampai digit cetak;
     * yang berbeda hanya format bawaan aplikasi (VF-1 di bawah).
     */
    #[DataProvider('sampel')]
    public function test_angka_cetak_dengan_format_sel_master_sama(string $kunci): void
    {
        $s = self::s($kunci);
        $c = $s['sertifikat'];

        $teks = $this->teksCetak($kunci, self::formatMaster($s));

        $this->assertSame($c['nominal']['teks'], $teks['standar'], "{$kunci}: Standard Value");
        $this->assertSame($c['v20']['teks'], $teks['uut'], "{$kunci}: UUT (V20)");
        $this->assertSame($c['koreksi']['teks'], $teks['koreksi'], "{$kunci}: Correction");
        $this->assertSame($c['u95']['teks'], $teks['u95'], "{$kunci}: U95");
        $this->assertSame($c['k']['teks'], $teks['k'], "{$kunci}: k");
    }

    // ------------------------------------------------------------------ selisih (menunggu keputusan TM)

    /**
     * SELISIH VF-1 — format sel cetak. Master Rev.7 memformat tabel hasil PER ALAT (sel `SERTIFIKAT!E21`, `N21`,
     * `S21`, `Q22`, `V23`): Labu Ukur `0.00`/`0.00`/`0.00`/`0.000`, Pipet Volume 0,5 mL dan 3 mL `0.000`/`0.000`/
     * `0.000`/`0.0000`, 2 mL `0.00`/`0.00`/`0.00`/`0.0000`, 4 mL `0.0000` di keempat kolom. Aplikasi mencetak satu
     * format tetap `0.0`/`0.0000`/`0.0000`/`0.0000`/`0` (`FixedVolumetricGlasswareProfile::formatKolomSertifikat()`,
     * K-50-15 "master 2026 menang"). Nilainya sama (`test_angka_cetak_dengan_format_sel_master_sama`); yang berbeda
     * jumlah desimal yang tercetak. K-50-15 berasal dari master 2026, bukan salinan Rev.7 ini: TM yang memutuskan
     * apakah sertifikat Fixed mengikuti format per alat Rev.7. Tabel ini mengunci kedua sisi supaya perubahan salah
     * satunya terlihat.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_vf1_format_cetak_master_per_alat_aplikasi_satu_format_tetap(): void
    {
        $tetap = ['standar' => '0.0', 'uut' => '0.0000', 'koreksi' => '0.0000', 'u95' => '0.0000', 'k' => '0'];

        // sampel => [format master, teks master, teks aplikasi]; urutan standar, uut, koreksi, u95, k.
        $tabel = [
            'LU-200-1' => [['0.00', '0.00', '0.00', '0.000', '0'], ['200.00', '199.85', '-0.15', '0.044', '2'], ['200.0', '199.8513', '-0.1487', '0.0440', '2']],
            'LU-250-1' => [['0.00', '0.00', '0.00', '0.000', '0'], ['250.00', '249.86', '-0.14', '0.044', '2'], ['250.0', '249.8583', '-0.1417', '0.0440', '2']],
            'LU-500-1' => [['0.00', '0.00', '0.00', '0.000', '0'], ['500.00', '500.24', '0.24', '0.077', '2'], ['500.0', '500.2447', '0.2447', '0.0770', '2']],
            'PV-0.5' => [['0.000', '0.000', '0.000', '0.0000', '0'], ['0.500', '0.495', '-0.005', '0.0020', '2'], ['0.5', '0.4951', '-0.0049', '0.0020', '2']],
            'PV-2' => [['0.00', '0.00', '0.00', '0.0000', '0'], ['2.00', '1.99', '-0.01', '0.0034', '2'], ['2.0', '1.9901', '-0.0099', '0.0034', '2']],
            'PV-3' => [['0.000', '0.000', '0.000', '0.0000', '0'], ['3.000', '2.986', '-0.014', '0.0034', '2'], ['3.0', '2.9859', '-0.0141', '0.0034', '2']],
            'PV-4' => [['0.0000', '0.0000', '0.0000', '0.0000', '0'], ['4.0000', '3.9850', '-0.0150', '0.0039', '2'], ['4.0', '3.9850', '-0.0150', '0.0039', '2']],
        ];
        $kolom = ['nominal', 'v20', 'koreksi', 'u95', 'k'];

        foreach ($tabel as $kunci => [$formatMaster, $teksMaster, $teksAplikasi]) {
            $s = self::s($kunci);
            $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));

            $this->assertSame($formatMaster, array_map(static fn (string $k): string => $s['sertifikat'][$k]['format'], $kolom), "{$kunci}: format sel master");
            $this->assertSame($teksMaster, array_map(static fn (string $k): string => $s['sertifikat'][$k]['teks'], $kolom), "{$kunci}: teks cetak master");

            $this->assertSame(
                $tetap,
                $profil->formatKolomSertifikat(new CalibrationSession, self::nilai($s['alat']['titik_ukur']), 'mL'),
                "{$kunci}: aplikasi memakai satu format tetap",
            );
            $this->assertSame($teksAplikasi, array_values($this->teksCetak($kunci)), "{$kunci}: teks cetak aplikasi");

            $this->assertNotSame($teksMaster, $teksAplikasi, "{$kunci}: teks cetak aplikasi berbeda dari master (SELISIH VF-1)");
        }
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /**
     * VF-1 saklar `volumetrik_fixed.format_cetak` (kelas b): bawaan `tetap_143` tidak berubah; pilihan
     * `per_alat_rev7` = format sel master tiap sampel (`SERTIFIKAT!E21/N21/S21/Q22/V23`) dan teks cetak = master.
     */
    public function test_saklar_vf1_bawaan_tak_berubah_dan_pilihan_rev7_sama_dengan_excel(): void
    {
        $tetap = ['standar' => '0.0', 'uut' => '0.0000', 'koreksi' => '0.0000', 'u95' => '0.0000', 'k' => '0'];
        $sesi = (new CalibrationSession)->forceFill(['tanggal_kalibrasi' => '2026-12-09']);
        $kunciSampel = ['LU-200-1', 'LU-250-1', 'LU-500-1', 'PV-0.5', 'PV-2', 'PV-3', 'PV-4'];

        foreach ($kunciSampel as $kunci) {
            $s = self::s($kunci);
            $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));
            $this->assertSame($tetap, $profil->formatKolomSertifikat($sesi, self::nilai($s['alat']['titik_ukur']), 'mL'), "{$kunci}: bawaan");
        }

        $this->pakaiPenetapan('volumetrik_fixed.format_cetak', 'per_alat_rev7', '2000-01-01');

        foreach ($kunciSampel as $kunci) {
            $s = self::s($kunci);
            $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($s));
            $format = $profil->formatKolomSertifikat($sesi, self::nilai($s['alat']['titik_ukur']), 'mL');

            $this->assertSame(self::formatMaster($s), $format, "{$kunci}: format = sel master Rev.7");
            $this->assertSame(
                [$s['sertifikat']['nominal']['teks'], $s['sertifikat']['v20']['teks'], $s['sertifikat']['koreksi']['teks'], $s['sertifikat']['u95']['teks'], $s['sertifikat']['k']['teks']],
                array_values($this->teksCetak($kunci, $format)),
                "{$kunci}: teks cetak = Excel",
            );
        }
    }

    // ------------------------------------------------------------------ catatan master (tanpa selisih angka)

    /**
     * `PERHITUNGAN U95%!C17` (stdev neraca) di master menunjuk baris yang sama dengan neraca Excellent
     * (`DATABASE!AE20`) untuk Fujitsu, bukan baris Fujitsu (`AE21`): rujukan meleset (`AGENTS.md`: hitung benar,
     * tulis selisih). Tanpa efek angka, karena stdev tiga neraca = 0; aplikasi memakai stdev neraca terpilih.
     */
    public function test_c17_fujitsu_menunjuk_baris_excellent_tanpa_efek_angka(): void
    {
        $tabel = new TabelStandarVolumetric;

        foreach (['LU-200-1', 'LU-250-1', 'LU-500-1'] as $kunci) {
            $s = self::s($kunci);
            $this->assertSame('Electronic Balance Fujitsu', $s['alat']['neraca']['nilai']);
            $this->assertStringContainsString('AE20', (string) $s['hitung']['rumus_c17_u95'], "{$kunci}: rumus C17 memuat AE20 untuk Fujitsu");
            $this->assertSamaExcel($s['budget']['neraca']['stdev_neraca_g'], (float) $tabel->neraca('fixed', 'Electronic Balance Fujitsu')['stdev_g'], "{$kunci}: nilai C17 = stdev Fujitsu");
            $this->assertSame(0.0, self::nilai($s['budget']['neraca']['stdev_neraca_g']));
        }
    }

    /**
     * `O35 = MAX(H39:L39)` berhenti sebelum `M39` (akhir ulangan 3), `P35 = MIN(H39:M39)` menyapu keenamnya
     * (pertanyaan lab volumetric no. 15). Aplikasi meniru master (rentang dari `O35 - P35`); tahap ini membuktikan
     * rumus master dan perhitungan aplikasi memakai rentang yang sama pada ketujuh sampel.
     */
    #[DataProvider('sampel')]
    public function test_o35_master_berhenti_di_l39_ditiru_aplikasi(string $kunci): void
    {
        $s = self::s($kunci);
        ['titik' => $t] = $this->hitungSesi($kunci);

        $this->assertSame('=MAX(H39:L39)', $s['hitung']['rumus_o35'], "{$kunci}: rumus O35 master");
        $this->assertSamaExcel($s['budget']['suhu']['rentang_c'], $t['rentang_suhu'], "{$kunci}: rentang suhu master (H21) = aplikasi");
    }

    // ------------------------------------------------------------------ saklar rumus V20 (paritas 48 profil, 10 Des 2026)

    /**
     * Saklar `volumetrik.rumus_v20`. Bawaan `master_h60` = `PERHITUNGAN!H60` (suku muai kaca bersarang di suku daya apung).
     * `iso_4787` = suku muai kaca sebagai pengali terpisah. Audit 10 Des: Labu 200 mL (LU-200-1, 25,56 C) bedanya
     * 0,0111 mL (199,85125 lawan 199,84014), bukan "~0,0001 mL" seperti docblock lama.
     */
    public function test_saklar_rumus_v20_master_h60_bawaan_dan_iso_4787_labu_200ml(): void
    {
        $h = self::s('LU-200-1')['hitung'];
        $m = self::nilai($h['massa_rata_rata_g']);
        $rhoAir = self::nilai($h['rho_air_rata_rata']);
        $rhoUdara = self::nilai($h['rho_udara']);
        $gamma = self::nilai($h['gamma']);
        $suhu = self::nilai($h['suhu_rata_rata_c']);
        $rhoAt = self::nilai($h['rho_anak_timbangan']);

        // Bawaan = sel H60 master.
        $master = V::v20($m, $rhoAir, $rhoUdara, $gamma, $suhu, $rhoAt);
        $this->assertSamaExcel($h['v20'], $master, 'V20 bawaan = H60');
        $this->assertSame($master, V::v20($m, $rhoAir, $rhoUdara, $gamma, $suhu, $rhoAt, V::RUMUS_V20_MASTER));

        // ISO 4787 dihitung ulang mandiri: m/(rho_w - rho_a) x (1 - rho_a/rho_b) x [1 - gamma (t - 20)].
        $iso = V::v20($m, $rhoAir, $rhoUdara, $gamma, $suhu, $rhoAt, V::RUMUS_V20_ISO);
        $mandiri = $m / ($rhoAir - $rhoUdara) * (1 - $rhoUdara / $rhoAt) * (1 - $gamma * ($suhu - 20.0));
        $this->assertEqualsWithDelta($mandiri, $iso, 1e-12);

        $this->assertEqualsWithDelta(199.85125, $master, 5e-6);
        $this->assertEqualsWithDelta(199.84014, $iso, 5e-6);
        $this->assertEqualsWithDelta(0.0111, $master - $iso, 5e-5, 'selisih master - ISO pada Labu 200 mL');
        $this->assertGreaterThan(0.01, $master - $iso);
    }

    public function test_rumus_v20_tidak_dikenal_gagal_keras(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        V::v20(199.0, 0.9969, 0.0012, 1e-5, 25.5, 8.0, 'ngarang');
    }

    /** Lewat jalur hitungSesi: bawaan tak berubah (= Excel H60), saklar `iso_4787` menggeser V20 persis rumus ISO. */
    public function test_saklar_rumus_v20_lewat_hitung_sesi_bawaan_sama_excel_dan_iso_berbeda(): void
    {
        $s = self::s('LU-200-1');
        ['titik' => $bawaan] = $this->hitungSesi('LU-200-1');
        $this->assertSamaExcel($s['hitung']['v20'], $bawaan['v20'], 'V20 bawaan lewat hitungSesi = H60');

        $this->pakaiPenetapan(V::PARAMETER_RUMUS_V20, 'iso_4787', '2000-01-01');
        ['titik' => $iso] = $this->hitungSesi('LU-200-1');

        $harap = V::v20($bawaan['massa_rata_rata'], $bawaan['rho_air_rata_rata'], self::nilai($s['hitung']['rho_udara']), self::nilai($s['hitung']['gamma']), $bawaan['suhu_rata_rata'], self::nilai($s['hitung']['rho_anak_timbangan']), V::RUMUS_V20_ISO);
        $this->assertEqualsWithDelta($harap, $iso['v20'], 1e-9, 'V20 iso lewat hitungSesi = rumus ISO');
        $this->assertEqualsWithDelta(0.0111, $bawaan['v20'] - $iso['v20'], 5e-5);
    }
}
