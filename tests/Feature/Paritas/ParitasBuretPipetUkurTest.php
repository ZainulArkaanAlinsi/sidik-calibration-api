<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\BuretProfile;
use App\Services\Calibration\Profiles\GelasUkurProfile;
use App\Services\Calibration\Profiles\PipetUkurProfile;
use App\Services\Calibration\Profiles\VolumetricGlasswareProfile;
use App\Services\Calibration\TabelStandarVolumetric;
use App\Services\Calibration\VolumetricGlasswareCalculator as V;
use App\Services\PenahananProfil;
use App\Support\TataLetakSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS batch 10: Buret dan Pipet Ukur (`BuretProfile`, `PipetUkurProfile`, turunan Graduated) lawan workbook lab
 * `Graduated Volumetric Glassware 2026`. Tidak ada workbook atau sampel master sendiri untuk kedua alat; workbook
 * Graduated memilihnya lewat `INPUT DATA!E6` (indeks `Type_Alat`) dan kapasitas `INPUT DATA!E15`.
 *
 * Fixture `tests/Fixtures/paritas/batch10-graduated-turunan.json`, dibangun `docs/skrip/gen-fixture-paritas-batch10.py`:
 *  - tutupan ketergantungan statis kedua sel pilihan (bukti bahwa ganti jenis/kapasitas hanya menyentuh `B49`, `J49`,
 *    `J50`, `Q26`, dan label; rantai V20, budget, uc, k, U tidak bergantung pada jenis),
 *  - tabel `CMC_buret`, `CMC_pipetukur`, `CMC_gelasukur`, `Index_*`, `Type_Alat` dengan alamat sel,
 *  - skenario: nilai `B49`/`J49`/`J50`/`Q26` bila jenis dan kapasitas diganti, dihitung dengan EMULASI rumus master
 *    (teksnya dikunci di fixture) atas nilai-cache. Bukan hitung ulang Excel; skenario kendali sama dengan cache.
 *
 * Masukan titik: sampel GU-100 (`tests/Fixtures/paritas/volumetrik-graduated.json`, workbook yang sama, sha256 sama),
 * jadi nilai antara aplikasi sudah diadu di `ParitasVolumetrikGraduatedTest`. Data GU-100 dipakai sebagai Buret/Pipet
 * Ukur adalah SKENARIO, bukan sesi nyata.
 *
 * Titik panggil: `VolumetricGlasswareProfile::hitungPerGrup()` (preview, simpan, `CalibrationValidator`,
 * `HitungUlangSesi`), CMC dari `calibration_capabilities` hasil seeder produksi.
 *
 * Nomor butir di `docs/paritas-batch10.md`: B10-1 (SELISIH, GR-1 sampai ke U95), B10-2 (MENUNGGU, kapasitas di bawah
 * pita terkecil).
 */
#[Group('paritas')]
class ParitasBuretPipetUkurTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    /** U hitung aplikasi sampel GU-100 (tiga titik nyata), diukur 3 Des 2026; master `J50 = I48` = 0,3373059190207. */
    private const U_APLIKASI_B10_1 = 0.337034289377864;

    private const PROFIL = ['Buret' => BuretProfile::class, 'Pipet Ukur' => PipetUkurProfile::class];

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
    private static function f(): array
    {
        return self::fixtureParitas('batch10-graduated-turunan');
    }

    /** @return array<string, mixed> sampel GU-100 */
    private static function gu(): array
    {
        return self::fixtureParitas('volumetrik-graduated')['sampel']['GU-100'];
    }

    /** @return array<string, array{string}> */
    public static function jenis(): array
    {
        return ['Buret' => ['Buret'], 'Pipet Ukur' => ['Pipet Ukur']];
    }

    /** @return array<string, array{int}> skenario yang master-nya berangka */
    public static function skenarioBerangka(): array
    {
        // Penyedia data jalan sebelum aplikasi hidup (tanpa `base_path()`), jadi berkas dibaca lewat jalur relatif.
        $f = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/paritas/batch10-graduated-turunan.json'), true, flags: JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($f['skenario'] as $i => $s) {
            if ($s['j49']['galat'] === null) {
                $out["{$s['jenis']} {$s['kapasitas_ml']} mL"] = [$i];
            }
        }

        return $out;
    }

    private function alat(string $jenis): Equipment
    {
        $kategori = EquipmentCategory::where('organization_id', 1)->where('kode', 'volume')->firstOrFail();

        return Equipment::factory()->create([
            'organization_id' => 1,
            'equipment_category_id' => $kategori->id,
            'nama_alat' => $jenis,
            'nama_alat_kemampuan' => $jenis,
            'satuan' => 'mL',
        ]);
    }

    /**
     * Sampel GU-100 lewat jalur produksi profil jenis `$jenis`, kapasitas diganti.
     *
     * @return list<array<string, mixed>>
     */
    private function hitungProduksi(string $jenis, float $kapasitas): array
    {
        $s = self::gu();
        $hasil = $this->hasilProduksi($jenis, $kapasitas);

        $this->assertNotNull($hasil, "{$jenis}: profil harus menghitung");
        $this->assertSame([], $hasil['belum_dihitung'], "{$jenis}: tidak ada titik ditahan");
        $this->assertCount(count($s['titik']), $hasil['hitungan']);

        return $hasil['hitungan'];
    }

    /**
     * Keluaran utuh `hitungPerGrup()` (hitungan + belum_dihitung) sampel GU-100 lewat profil `$jenis`, kapasitas diganti.
     *
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}|null
     */
    private function hasilProduksi(string $jenis, float $kapasitas): ?array
    {
        $s = self::gu();
        $a = $s['alat'];
        $m = $s['masukan_diketik'];
        $alat = $this->alat($jenis);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);

        $titik = array_map(static fn (array $t): array => [
            'titik_ke' => $t['titik_ke'],
            'titik_ukur' => self::nilai($t['masukan_diketik']['nominal_ml']),
            'pembacaan' => [],
            'standard' => null,
            'konteks' => [
                'spesifikasi_alat' => ['volumetric' => [
                    'kelas' => $a['kelas']['nilai'],
                    'toleransi_ml' => self::nilai($a['toleransi_ml']),
                    'resolusi_ml' => self::nilai($a['resolusi_ml']),
                    'kapasitas_ml' => $kapasitas,
                    'neraca' => $a['neraca']['nilai'],
                ]],
                'suhu_awal' => $m['suhu_ruang_awal_akhir_c']['nilai'][0], 'suhu_akhir' => $m['suhu_ruang_awal_akhir_c']['nilai'][1],
                'kelembaban_awal' => $m['kelembaban_awal_akhir_pct']['nilai'][0], 'kelembaban_akhir' => $m['kelembaban_awal_akhir_pct']['nilai'][1],
                'tekanan_awal' => $m['tekanan_awal_akhir_hpa']['nilai'][0], 'tekanan_akhir' => $m['tekanan_awal_akhir_hpa']['nilai'][1],
                'vol_kosong' => $t['masukan_diketik']['kosong_g']['nilai'],
                'vol_isi' => $t['masukan_diketik']['isi_g']['nilai'],
                'vol_suhu' => $t['masukan_diketik']['suhu_air_c']['nilai'],
            ],
        ], $s['titik']);

        return app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): ?array => $profil->hitungPerGrup($titik, $alat));
    }

    /** @return array{cmc: float, u_hitung: float} dari baris `perbandingan_cmc` jejak */
    private static function cmcJejak(array $h): array
    {
        $baris = collect($h['type_b_components'])->firstWhere('sumber', 'perbandingan_cmc');

        return ['cmc' => (float) $baris['nilai'], 'baris' => $baris];
    }

    /** Teks U95 tercetak aplikasi untuk titik `$h`, format sel master (`$format`) atau format profil. */
    private function teksU95(string $jenis, array $h, ?string $format = null): string
    {
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($jenis));
        $formatProfil = TataLetakSertifikat::normalisasiFormat($profil->formatKolomSertifikat(new CalibrationSession, (float) $h['titik_ukur'], 'mL'));
        $baris = [
            'standard_value' => $h['titik_ukur'],
            'unit_under_test' => $h['rata_rata'],
            'correction' => $profil->tandaKoreksiSertifikat() * $h['koreksi'],
            'u95' => $h['ketidakpastian_diperluas'],
            'desimal' => $profil->desimalSertifikat(),
            'desimal_u95' => $profil->desimalU95(),
            'tanda_nol' => $profil->tandaNolDicetak(),
            'standar_ringkas' => $profil->nolBelakangStandarDibuang(),
            'format' => $format === null ? $formatProfil : ['u95' => $format] + $formatProfil,
        ];

        return self::keTitik(TataLetakSertifikat::teksSel($baris, 'u95', [], $profil->desimalSertifikat()));
    }

    // ------------------------------------------------------------------ bukti tutupan

    /**
     * Workbook fixture batch 10 = workbook sampel GU-100 (sha256 12 awal sama). Tutupan sel pilihan jenis (`E6`) dan
     * kapasitas (`E15`) persis seperti di bawah, dan sel rantai hitung (U master `I48`, uc `I45`, V20 `H53`) di luar
     * tutupan; pelacak dari sel massa (`H38`) sampai ke `I48`, `J50`, `Q26` (pengurai mengikuti rantai). Tidak ada
     * OFFSET/INDIRECT atau rujukan kolom utuh di workbook ini.
     */
    public function test_ganti_jenis_dan_kapasitas_hanya_menyentuh_cmc_u95_dilaporkan_dan_label(): void
    {
        $f = self::f();

        $this->assertSame(self::gu()['berkas_sha256_12'], substr($f['workbook']['sha256'], 0, 12), 'workbook sama dengan sampel GU-100');
        $this->assertSame([], $f['rumus_dinamis_per_lembar'], 'tanpa OFFSET/INDIRECT');
        $this->assertSame([], $f['referensi_kolom_utuh'], 'tanpa rujukan kolom utuh');

        $this->assertSame(
            ['INPUT DATA!Y15', 'PERHITUNGAN U95%!B49', 'PERHITUNGAN U95%!F33', 'PERHITUNGAN U95%!J49', 'PERHITUNGAN U95%!J50', 'SERTIFIKAT!Q26'],
            array_column($f['tutupan']['jenis'], 'sel'),
            'tutupan pilihan jenis (INPUT DATA!E6)',
        );
        $this->assertSame(
            ['PERHITUNGAN!E8', 'PERHITUNGAN U95%!B49', 'PERHITUNGAN U95%!C33', 'PERHITUNGAN U95%!J49', 'PERHITUNGAN U95%!J50', 'SERTIFIKAT!F11', 'SERTIFIKAT!Q26'],
            array_column($f['tutupan']['kapasitas'], 'sel'),
            'tutupan kapasitas (INPUT DATA!E15)',
        );

        $semua = array_merge(array_column($f['tutupan']['jenis'], 'sel'), array_column($f['tutupan']['kapasitas'], 'sel'));
        foreach (['PERHITUNGAN U95%!I48', 'PERHITUNGAN U95%!I45', 'PERHITUNGAN U95%!I46', 'PERHITUNGAN U95%!I47', 'PERHITUNGAN!H53', 'PERHITUNGAN!H55'] as $sel) {
            $this->assertNotContains($sel, $semua, "{$sel} tidak bergantung pada jenis/kapasitas");
        }
        $this->assertSame(['PERHITUNGAN U95%!I48', 'PERHITUNGAN U95%!J50', 'SERTIFIKAT!Q26'], $f['pelacak']['memuat']);
        $this->assertGreaterThan(20, $f['pelacak']['jumlah_dependen'], 'pelacak massa menjangkau rantai');

        $this->assertSame('=MAX(I48,J49)', $f['rumus']['J50']);
        $this->assertSame("='PERHITUNGAN U95%'!J50", $f['rumus']['Q26']);
        $this->assertSame('=VLOOKUP(E6,Type_Alat,2,0)', $f['rumus']['Y15']);
        foreach (['Buret' => 'Index_buret', 'Pipet Ukur' => 'Index_pipetukur'] as $jenis => $index) {
            $this->assertStringContainsString("F33=\"{$jenis}\",INDEX({$index},MATCH(MIN(ABS({$index}-C33)),ABS({$index}-C33),0))", $f['rumus']['B49']);
        }
        $this->assertStringContainsString('F33="Buret",VLOOKUP(B49,CMC_buret,2,0)', $f['rumus']['J49']);
        $this->assertStringContainsString('F33="Pipet Ukur",VLOOKUP(B49,CMC_pipetukur,2,0)', $f['rumus']['J49']);

        // Cache sampel dan kendali emulasi.
        $c = $f['cache'];
        $this->assertSame('Gelas Ukur', $c['jenis']['nilai']);
        $this->assertSamaExcel($c['i48'], self::nilai(self::gu()['budget']['u']), 'I48 batch 10 = I48 fixture GU-100');
    }

    public function test_profil_terpilih_dari_registry(): void
    {
        $registry = app(CalibrationProfileRegistry::class);

        foreach (self::PROFIL as $jenis => $kelas) {
            $profil = $registry->untukAlat($this->alat($jenis));
            $this->assertInstanceOf($kelas, $profil, $jenis);
            $this->assertSame(V::KELUARGA_GRADUATED, $profil->keluarga(), "{$jenis}: keluarga Graduated");
            $this->assertSame($jenis, $profil->namaAlatKemampuan(), "{$jenis}: nama lampiran");
        }

        $this->assertNotInstanceOf(BuretProfile::class, $registry->untukAlat($this->alat('Buret Digital')), 'Buret Digital bukan lembar gravimetri buret kaca');
    }

    /** `Type_Alat` master (`DATABASE!U35:V40`) = urutan jenis aplikasi (`TabelStandarVolumetric::URUTAN_JENIS`). */
    public function test_type_alat_master_sama_dengan_urutan_jenis_aplikasi(): void
    {
        $this->assertSame(
            array_column(self::f()['type_alat'], 'nama'),
            (new TabelStandarVolumetric)->jenisAlat(),
        );
    }

    /**
     * Tabel CMC master per jenis (`CMC_buret` `DATABASE!Z5:AA15`, `CMC_pipetukur` `AF5:AG15`, `CMC_gelasukur`
     * `V5:W15`) = tabel aplikasi (`TabelStandarVolumetric::cmc()`/`nominalTerindeks()`) = baris
     * `calibration_capabilities` seeder produksi (nama, `range_max`, `ketidakpastian_terbaik`), baris demi baris.
     */
    #[DataProvider('jenis')]
    public function test_tabel_cmc_master_sama_dengan_tabel_aplikasi_dan_seeder(string $jenis): void
    {
        $t = self::f()['tabel'][$jenis];
        $tabel = new TabelStandarVolumetric;
        $baris = array_values(array_filter($t['cmc'], static fn (array $r): bool => $r['nominal'] !== null));

        $this->assertNotEmpty($baris);
        foreach ($baris as $r) {
            $this->assertSame((float) $r['nominal'], $tabel->nominalTerindeks($jenis, (float) $r['nominal']), "{$jenis} {$r['sel_nominal']}");
            $this->assertSamaExcel(['sel' => $r['sel_cmc'], 'nilai' => $r['cmc']], (float) $tabel->cmc($jenis, (float) $r['nominal']), "{$jenis} CMC tabel aplikasi");
        }

        $kategori = EquipmentCategory::where('organization_id', 1)->where('kode', 'volume')->firstOrFail();
        $seeder = CalibrationCapability::where('equipment_category_id', $kategori->id)->where('nama_alat', $jenis)
            ->orderBy('range_max')->get()
            ->map(static fn (CalibrationCapability $c): array => [(float) $c->range_max, (float) $c->ketidakpastian_terbaik])->all();
        $this->assertSame(
            array_map(static fn (array $r): array => [(float) $r['nominal'], (float) $r['cmc']], $baris),
            $seeder,
            "{$jenis}: pita calibration_capabilities = tabel master",
        );
    }

    /**
     * Rantai hitung tidak bergantung pada jenis (tutupan di atas), dan aplikasi juga tidak: GU-100 lewat
     * `BuretProfile`/`PipetUkurProfile` memberi V20, error, koreksi, STDEV, type A, uc, v_eff, dan k yang IDENTIK
     * (`assertSame`) dengan `GelasUkurProfile`, dan V20 sama dengan master `H53`.
     */
    #[DataProvider('jenis')]
    public function test_rantai_hitung_turunan_identik_dengan_gelas_ukur_dan_master(string $jenis): void
    {
        $kapasitas = self::nilai(self::gu()['alat']['kapasitas_ml']);
        $gelas = $this->hitungProduksi('Gelas Ukur', $kapasitas);
        $turunan = $this->hitungProduksi($jenis, $kapasitas);

        $this->assertInstanceOf(GelasUkurProfile::class, app(CalibrationProfileRegistry::class)->untukAlat($this->alat('Gelas Ukur')));

        foreach ($turunan as $i => $h) {
            foreach (['titik_ke', 'titik_ukur', 'rata_rata', 'error', 'koreksi', 'standar_deviasi', 'type_a', 'type_b', 'ketidakpastian_gabungan', 'derajat_kebebasan_efektif', 'faktor_cakupan_k', 'metode'] as $kolom) {
                $this->assertSame($gelas[$i][$kolom], $h[$kolom], "{$jenis} titik ".($i + 1).": {$kolom} = Gelas Ukur");
            }
            $excel = self::gu()['titik'][$i]['hitung'];
            $this->assertSamaExcel($excel['v20'], $h['rata_rata'], "{$jenis} titik ".($i + 1).': V20 (H53)');
        }
    }

    /**
     * Per skenario berangka: CMC yang dipakai aplikasi (baris `perbandingan_cmc`, pita `calibration_capabilities`
     * terdekat ke kapasitas) = `J49` master, dan nominal pita terpilih = `B49` (dicatat di `jejak_titik`). Seri
     * (Buret 37,5 mL) memilih baris pertama di kedua sisi. U95 tercetak sama dengan `Q26` master pada format sel master
     * (`0.00`) dan format profil. Angka U95 penuhnya: B10-1.
     */
    #[DataProvider('skenarioBerangka')]
    public function test_skenario_cmc_terpilih_dan_u95_tercetak_sama_master(int $i): void
    {
        $s = self::f()['skenario'][$i];
        $nama = "{$s['jenis']} {$s['kapasitas_ml']} mL";
        $hitungan = $this->hitungProduksi($s['jenis'], (float) $s['kapasitas_ml']);

        foreach ($hitungan as $h) {
            $cmc = self::cmcJejak($h)['cmc'];
            $this->assertSamaExcel(['sel' => $s['j49']['sel_tabel'], 'nilai' => $s['j49']['nilai']], $cmc, "{$nama}: CMC (J49)");

            $jejak = collect($h['type_b_components'])->firstWhere('sumber', 'jejak_titik')['keterangan'];
            $this->assertStringContainsString(sprintf('(baris %.12g mL)', $s['b49']['nilai']), $jejak, "{$nama}: nominal pita (B49) di jejak");

            $this->assertSame(max($cmc, $this->uHitung($h)), (float) $h['ketidakpastian_diperluas'], "{$nama}: U95 = MAX(U, CMC)");
            $this->assertSame($s['q26']['teks'], $this->teksU95($s['jenis'], $h, self::f()['cache']['q26']['format']), "{$nama}: U95 tercetak, format master");
            $this->assertSame($s['q26']['teks'], $this->teksU95($s['jenis'], $h), "{$nama}: U95 tercetak, format profil");
        }
    }

    /**
     * U hitung aplikasi sebelum lantai CMC = k x uc tersimpan (`GumCalculator::agregasiBudget()` menghitung
     * `ketidakpastian_diperluas = k * gabungan` dengan perkalian yang sama).
     */
    private function uHitung(array $h): float
    {
        return (float) $h['faktor_cakupan_k'] * (float) $h['ketidakpastian_gabungan'];
    }

    // ------------------------------------------------------------------ selisih dan menunggu

    /**
     * SELISIH B10-1 — GR-1 sampai ke U95. Pita CMC Buret (0,019 / 0,035 mL) dan Pipet Ukur (0,0033 sampai 0,034 mL)
     * jauh di bawah U hitung sampel (0,337 mL), jadi lantai CMC tidak menutupi GR-1 seperti pada Gelas Ukur 100 mL
     * (CMC 0,34): master `J50 = I48` (keterulangan dengan lima nol hantu), aplikasi `U95 = U hitung` (keterulangan tiga
     * titik nyata). Selisih relatif 1e-4 sampai 1e-2; angka cetak `0.34` sama di kedua sisi pada sampel ini.
     * Sampel GU-100 sebagai Buret/Pipet Ukur adalah skenario; besarnya selisih pada sesi Buret nyata belum terukur.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('skenarioBerangka')]
    public function test_selisih_b10_1_gr1_sampai_ke_u95_karena_cmc_di_bawah_u(int $i): void
    {
        $f = self::f();
        $s = $f['skenario'][$i];
        $nama = "{$s['jenis']} {$s['kapasitas_ml']} mL";
        $hitungan = $this->hitungProduksi($s['jenis'], (float) $s['kapasitas_ml']);

        // Sisi master: U hitung menang, J50 = I48.
        $this->assertSame('I48', $s['j50']['pemenang'], "{$nama}: U master di atas CMC");
        $this->assertSame($f['cache']['i48']['nilai'], $s['j50']['nilai'], "{$nama}: J50 = I48");

        foreach ($hitungan as $h) {
            $u = $this->uHitung($h);
            // Sisi aplikasi: U hitung juga menang, dan itulah U95 tersimpan.
            $this->assertGreaterThan(self::cmcJejak($h)['cmc'], $u, "{$nama}: U aplikasi di atas CMC");
            $this->assertSame($u, (float) $h['ketidakpastian_diperluas'], "{$nama}: U95 aplikasi = U hitung");

            // Sisi aplikasi dikunci ke nilai persis (batas presisi float), bukan hanya pita.
            $this->assertSamaHitungUlang(self::U_APLIKASI_B10_1, $u, "{$nama}: U95 aplikasi persis", rel: 1e-12, mutlak: 0.0);
            $rel = abs($u - $s['j50']['nilai']) / $s['j50']['nilai'];
            $this->assertGreaterThan(1e-4, $rel, "{$nama}: U95 aplikasi menyimpang dari J50 master (GR-1)");
            $this->assertLessThan(1e-2, $rel, "{$nama}: selisih kecil");

            // Sumbernya GR-1: catatan audit menyimpan H55 master.
            $catatan = collect($h['type_b_components'])->firstWhere('sumber', 'volumetric_keterulangan_tanpa_nol_hantu');
            $this->assertNotNull($catatan, "{$nama}: catatan GR-1 di jejak");
            $this->assertSamaExcel(self::gu()['hitung']['rata_rata_stdev_h55'], (float) $catatan['nilai'], "{$nama}: H55 master di catatan");
        }
    }

    /**
     * Saklar `volumetrik_graduated.keterulangan_sel_kosong` = `ikut_master_nol` (keputusan pemilik 8 Des 2026):
     * keterulangan master dengan lima nol hantu, jadi U95 aplikasi = `J50 = I48` master (0,3373059190207). Bawaan
     * (`titik_nyata`) dikunci test di atas dan tidak berubah.
     */
    #[DataProvider('skenarioBerangka')]
    public function test_b10_1_saklar_ikut_master_nol_u95_sama_j50_master(int $i): void
    {
        $f = self::f();
        $s = $f['skenario'][$i];
        $nama = "{$s['jenis']} {$s['kapasitas_ml']} mL";
        $this->pakaiPenetapan(V::PARAMETER_KETERULANGAN_SEL_KOSONG, V::PILIHAN_IKUT_MASTER_NOL, '2000-01-01');

        $hitungan = app(ParameterKeputusanMetode::class)->untukTanggal(
            '2026-12-08',
            fn (): array => $this->hitungProduksi($s['jenis'], (float) $s['kapasitas_ml']),
        );

        foreach ($hitungan as $h) {
            $this->assertSamaHitungUlang((float) $s['j50']['nilai'], (float) $h['ketidakpastian_diperluas'], "{$nama}: U95 = J50 master (saklar)");
            $this->assertSamaHitungUlang((float) $f['cache']['i48']['nilai'], $this->uHitung($h), "{$nama}: U hitung = I48 master (saklar)");

            $catatan = collect($h['type_b_components'])->firstWhere('sumber', 'volumetric_keterulangan_ikut_master_nol');
            $this->assertNotNull($catatan, "{$nama}: catatan saklar di jejak");
            $this->assertSamaExcel(self::gu()['hitung']['rata_rata_stdev_h55'], (float) $catatan['nilai'], "{$nama}: H55 master (saklar)");
        }
    }

    /**
     * B10-2 (diperbaiki 3 Des 2026, izin pemilik) — kapasitas di bawah separuh nominal terkecil. Buret 10 mL:
     * `Index_buret` (`DATABASE!Z5:Z15`) hanya berisi 25 dan 50; sel kosong `Z7:Z15` dibaca 0 oleh
     * `ABS(Index_buret - C33)`, jadi `B49` memilih sel kosong bila `C33 < 25/2` dan `J49` `#N/A`; dikonfirmasi hitung
     * ulang Excel 16 (`sidik-dokumentasi/2026-12-03/olah-data/PARITAS-PR324.md` §2). Dulu aplikasi memakai pita 25 mL
     * (CMC 0,019) dan menerbitkan U95. Sekarang SEMUA titik masuk `belum_dihitung` dengan rujukan `J49` #N/A, dan
     * tidak ada satu pun baris hitungan (yang menahan sertifikat: `titik_kosong` di `CalibrationValidator`).
     */
    public function test_b10_2_buret_di_bawah_separuh_nominal_terkecil_master_na_aplikasi_menahan(): void
    {
        $s = collect(self::f()['skenario'])->first(static fn (array $s): bool => $s['jenis'] === 'Buret' && $s['kapasitas_ml'] === 10.0);

        $this->assertTrue($s['b49']['kosong'], 'master: B49 memilih sel kosong');
        $this->assertSame('DATABASE!Z7', $s['b49']['sel_terpilih']);
        $this->assertSame('#N/A', $s['j49']['galat']);
        $this->assertSame('#N/A', $s['q26']['teks'], 'master: U95 tercetak #N/A');

        $this->assertDitahanNaMaster('Buret', 10.0, 25.0);
    }

    /**
     * Batas B10-2 per jenis. Syarat #N/A master: kapasitas < nominal terkecil / 2 (seri di tepat separuh → MATCH memilih
     * baris terisi yang lebih dulu). Buret: terkecil 25 → 12,5 dan 15 mL tetap pita 25 (CMC 0,019), 10 mL ditahan.
     * Gelas Ukur: terkecil 10 (`Index` punya 3 sel kosong `V13:V15`) → 5 mL tetap pita 10 (CMC 0,067), 4 mL ditahan.
     * Pipet Ukur tidak punya sel kosong di `Index_pipetukur` (`AF5:AF9`): 0,4 mL TIDAK ditahan, pita 1 mL.
     *
     * @return array<string, array{string, float, ?float, float}> jenis, kapasitas, CMC terpilih (null = ditahan), nominal terkecil
     */
    public static function batasB102(): array
    {
        return [
            'Buret 12,5 mL (seri, pita 25)' => ['Buret', 12.5, 0.019, 25.0],
            'Buret 15 mL (pita 25)' => ['Buret', 15.0, 0.019, 25.0],
            'Buret 12,49 mL (ditahan)' => ['Buret', 12.49, null, 25.0],
            'Buret 10 mL (ditahan)' => ['Buret', 10.0, null, 25.0],
            'Gelas Ukur 5 mL (seri, pita 10)' => ['Gelas Ukur', 5.0, 0.067, 10.0],
            'Gelas Ukur 4 mL (ditahan)' => ['Gelas Ukur', 4.0, null, 10.0],
            'Pipet Ukur 0,4 mL (tanpa sel kosong, pita 1)' => ['Pipet Ukur', 0.4, 0.0033, 1.0],
        ];
    }

    #[DataProvider('batasB102')]
    public function test_batas_b10_2_separuh_nominal_terkecil(string $jenis, float $kapasitas, ?float $cmc, float $terkecil): void
    {
        if ($cmc === null) {
            $this->assertDitahanNaMaster($jenis, $kapasitas, $terkecil);

            return;
        }

        $hitungan = $this->hitungProduksi($jenis, $kapasitas);
        foreach ($hitungan as $h) {
            $this->assertSame($cmc, self::cmcJejak($h)['cmc'], "{$jenis} {$kapasitas} mL: pita terdekat dipakai seperti master");
            $this->assertSame(max($cmc, $this->uHitung($h)), (float) $h['ketidakpastian_diperluas']);
        }
    }

    /**
     * Kapasitas di luar nominal lampiran yang master tetap hitung (Buret 15 mL, Pipet Ukur 0,4 mL, Buret 100 mL): angka
     * tetap, hanya PERINGATAN `volumetric_kapasitas_di_luar_lampiran`. Kapasitas di dalam lampiran tanpa peringatan itu.
     */
    public function test_kapasitas_di_luar_nominal_lampiran_diberi_peringatan_tanpa_mengubah_angka(): void
    {
        $kode = 'volumetric_kapasitas_di_luar_lampiran';

        foreach ([['Buret', 15.0, true], ['Buret', 100.0, true], ['Pipet Ukur', 0.4, true], ['Buret', 25.0, false], ['Buret', 37.5, false], ['Gelas Ukur', 100.0, false]] as [$jenis, $kapasitas, $peringatan]) {
            $alat = $this->alat($jenis);
            $sesi = new CalibrationSession([
                'spesifikasi_alat' => ['volumetric' => ['kelas' => 'B', 'toleransi_ml' => 0.5, 'resolusi_ml' => 1.0, 'kapasitas_ml' => $kapasitas, 'neraca' => 'x']],
                'tekanan_awal' => 1000, 'tekanan_akhir' => 1000,
            ]);
            $sesi->setRelation('equipment', $alat);
            $sesi->setRelation('uncertaintyCalculations', collect());
            $sesi->setRelation('rawMeasurements', collect());

            $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);
            $kodeMuncul = array_column($profil->peringatanSesi($sesi), 'kode');
            $this->assertSame($peringatan, in_array($kode, $kodeMuncul, true), "{$jenis} {$kapasitas} mL");
        }
    }

    /**
     * Sesi LAMA dengan kapasitas B10-2 (tersimpan sebelum 3 Des 2026, masih punya baris pita terdekat) ditahan
     * keras lewat `penahanTerbit()` — hook yang dibaca approve API, panel, dan job lewat `PenahananProfil::periksa()`.
     * Syaratnya sama dengan [hitungPerGrup]: tepat separuh nominal terkecil (12,5 mL Buret) tidak ditahan.
     */
    public function test_sesi_lama_kapasitas_b10_2_ditahan_keras_di_gerbang_terbit(): void
    {
        foreach ([['Buret', 10.0, true], ['Buret', 12.4999, true], ['Buret', 12.5, false], ['Buret', 25.0, false], ['Pipet Ukur', 0.4, false]] as [$jenis, $kapasitas, $ditahan]) {
            $alat = $this->alat($jenis);
            $sesi = new CalibrationSession([
                'spesifikasi_alat' => ['volumetric' => ['kelas' => 'B', 'toleransi_ml' => 0.5, 'resolusi_ml' => 1.0, 'kapasitas_ml' => $kapasitas, 'neraca' => 'x']],
            ]);
            $sesi->setRelation('equipment', $alat);
            $sesi->setRelation('uncertaintyCalculations', collect());

            $vonis = app(PenahananProfil::class)->periksa($sesi);
            $label = "{$jenis} {$kapasitas} mL";

            if (! $ditahan) {
                $this->assertNull($vonis, $label);

                continue;
            }

            $this->assertNotNull($vonis, $label);
            $this->assertSame(PenahananProfil::KODE, $vonis['kode']);
            $this->assertSame([VolumetricGlasswareProfile::KODE_LUAR_JANGKAUAN], array_column($vonis['penahan'], 'penyimpangan'), $label);
            $this->assertStringContainsString('#N/A', $vonis['penahan'][0]['pesan']);
        }
    }

    private function assertDitahanNaMaster(string $jenis, float $kapasitas, float $terkecil): void
    {
        $hasil = $this->hasilProduksi($jenis, $kapasitas);

        $this->assertNotNull($hasil);
        $this->assertSame([], $hasil['hitungan'], "{$jenis} {$kapasitas} mL: tidak ada satu pun baris hitungan");
        $this->assertSame(array_column(self::gu()['titik'], 'titik_ke'), array_column($hasil['belum_dihitung'], 'titik_ke'), 'semua titik ditahan');
        foreach ($hasil['belum_dihitung'] as $b) {
            $this->assertStringContainsString('PERHITUNGAN U95%!J49', $b['alasan']);
            $this->assertStringContainsString('#N/A', $b['alasan']);
            $this->assertStringContainsString(sprintf('%.12g mL', $terkecil), $b['alasan']);
        }
    }
}
