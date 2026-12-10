<?php

namespace Tests\Feature\Paritas;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\PistonVolumeCalculator as K;
use App\Services\Calibration\Profiles\DispensettProfile;
use App\Services\Calibration\TabelStandarPistonVolume as Tabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Dispensett: aplikasi lawan dua master Piston Volume (`Master Olah Data_Fixed Piston Volume.xlsm` dan
 * `Master Olah Data_Graduated Piston Volume.xlsm`), cabang `INPUT DATA!E5 = 2` ("Dispenset"). Fixture
 * `tests/Fixtures/paritas/dispensett.json`, dibangun `docs/skrip/gen-fixture-paritas-batch9a.py`.
 *
 * ## Batas bukti (B9A-11, MENUNGGU)
 *
 * Dispensett TIDAK punya workbook sendiri dan tidak ada sampel Dispensett yang tersimpan di kedua master
 * (Fixed menyimpan Piston pipette, Graduated menyimpan Buret Digital). Karena itu tidak ada nilai-cache untuk
 * rantai hitung Dispensett (V20, koreksi, budget, U95, vonis), dan tes ini TIDAK mengarang satu pun. Yang bisa
 * diadu ke workbook hanya yang ada di sana sebagai data atau teks rumus:
 *  - tabel MPE `Tabel MPE!B31:D47` (kolom Single-Stroke dan Multi-Stroke);
 *  - tiga pita CMC `DATABASE!Z6:AA8`;
 *  - teks rumus pemilih CMC (`PERHITUNGAN U95%!J48`), pemilih baris MPE (`SERTIFIKAT!AI9`, `AE10`), dan pemilih
 *    jenis (`INPUT DATA!Y15`).
 * Rantai hitung Dispensett memakai kode Piston Volume yang sama dengan Buret Digital dan Piston Pipette; parit
 * aslinya diuji di `ParitasPistonVolumeFixedTest` dan `ParitasPistonVolumeGraduatedTest`.
 *
 * Konflik yang dikunci di sini (nomor di `docs/paritas-batch9a.md`, grup `menunggu-keputusan-tm`):
 *  B9A-8  baris MPE: master mencari nominal TERDEKAT (`INDEX/MATCH/MIN(ABS())`), aplikasi menuntut nominal PERSIS;
 *  B9A-9  pita CMC: master memakai batas bilangan bulat dengan celah (10-11, 50-51, di atas 100) yang berakhir
 *         "cek range" (= U tanpa lantai CMC), aplikasi memakai pita kontinu dan memblokir di atas 100 ml;
 *  B9A-10 blok MPE titik 2 dan 3 Graduated membaca sel indeks Piston Pipette (`$AE$17`, `$AE$23`) sehingga
 *         `#N/A` untuk Dispenset (G-4/V-6); aplikasi tidak menerbitkan vonis;
 *  B9A-11 tidak ada sampel Dispensett di kedua master.
 */
#[Group('paritas')]
class ParitasDispensettTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const MASTER = ['fixed', 'graduated'];

    /** @return array<string, mixed> */
    private static function w(string $master): array
    {
        return self::fixtureParitas('dispensett')['workbook'][$master];
    }

    /** @return array<string, array{string}> */
    public static function master(): array
    {
        return array_combine(self::MASTER, array_map(static fn (string $m): array => [$m], self::MASTER));
    }

    /** @return list<array<string, mixed>> */
    private static function tabelMpe(string $master): array
    {
        return self::w($master)['mpe_dispenset'];
    }

    /** Sel tabel MPE ("-" = tidak ada MPE) sebagai angka, atau null. */
    private static function mpeAtauNull(array $sel): ?float
    {
        return $sel['nilai'] === null ? null : (float) $sel['nilai'];
    }

    /** @return array<string, float> alamat sel `DATABASE!AA6` => CMC (ml) */
    private static function cmcPerSel(string $master): array
    {
        $hasil = [];

        foreach (self::w($master)['pita_cmc_dispenset'] as $p) {
            $hasil[$p['cmc_ml']['sel']] = self::nilai($p['cmc_ml']);
        }

        return $hasil;
    }

    /**
     * Cabang `Dispenset` dari teks rumus `PERHITUNGAN U95%!J48`: [satuan, batas bawah|null, batas atas, sel CMC,
     * pengali]. Diurai dari TEKS rumus di fixture, bukan diketik ulang.
     *
     * @return list<array{satuan: string, bawah: ?float, atas: float, sel: string, kali: float}>
     */
    private static function cabangCmcMaster(string $master): array
    {
        $rumus = self::w($master)['rumus']['cmc_J48']['rumus'];

        preg_match_all(
            '/AND\(C4="Dispenset",\'INPUT DATA\'!G15="(ml|µl)"(?:,C33>=(\d+),\'INPUT DATA\'!G15="(?:ml|µl)")?,C33<=(\d+)\),DATABASE!(AA\d)(\*1000)?/u',
            $rumus,
            $cocok,
            PREG_SET_ORDER,
        );

        return array_map(static fn (array $m): array => [
            'satuan' => $m[1],
            'bawah' => $m[2] === '' ? null : (float) $m[2],
            'atas' => (float) $m[3],
            'sel' => 'DATABASE!'.$m[4],
            'kali' => isset($m[5]) ? 1000.0 : 1.0,
        ], $cocok);
    }

    /**
     * CMC master (`J48`) untuk kapasitas pada satu satuan, atau null = sel berisi teks "cek range".
     * Rumus IF bersarang: cabang pertama yang cocok menang.
     */
    private static function cmcMaster(string $master, string $satuan, float $kapasitas): ?float
    {
        $cmc = self::cmcPerSel($master);

        foreach (self::cabangCmcMaster($master) as $c) {
            if ($c['satuan'] === $satuan && ($c['bawah'] === null || $kapasitas >= $c['bawah']) && $kapasitas <= $c['atas']) {
                return $cmc[$c['sel']] * $c['kali'];
            }
        }

        return null;
    }

    /**
     * Baris MPE yang dipilih master untuk nominal (ml):
     * `INDEX(Index_dispenset, MATCH(MIN(ABS(Index_dispenset-x)), ABS(Index_dispenset-x), 0))` lalu `VLOOKUP` pada
     * baris itu. `MATCH(..., 0)` mengambil kecocokan PERTAMA.
     *
     * @return array{nominal: float, single: ?float, multi: ?float}
     */
    private static function barisMpeMaster(string $master, float $nominalMl): array
    {
        $tabel = self::tabelMpe($master);
        $selisih = array_map(static fn (array $b): float => abs(self::nilai($b['nominal_ml']) - $nominalMl), $tabel);
        $b = $tabel[array_search(min($selisih), $selisih, true)];

        return [
            'nominal' => self::nilai($b['nominal_ml']),
            'single' => self::mpeAtauNull($b['single_stroke_ul']),
            'multi' => self::mpeAtauNull($b['multi_stroke_ul']),
        ];
    }

    // ------------------------------------------------------------------------------------------ SAMA

    /** Profil: kode, jenis, sub-jenis, dan pemilih jenis master (`INPUT DATA!Y15`: E5 = 2 -> "Dispenset"). */
    #[DataProvider('master')]
    public function test_profil_dan_pemilih_jenis(string $master): void
    {
        $w = self::w($master);

        $this->assertStringContainsString('IF(E5=2,"Dispenset"', $w['rumus']['jenis_Y15']['rumus'], "{$master}: E5=2 -> Dispenset (Y15)");

        $registry = app(CalibrationProfileRegistry::class);
        $profil = $registry->untukKode('dispensett');

        $this->assertInstanceOf(DispensettProfile::class, $profil);
        $this->assertSame(Tabel::DISPENSETT, $profil->jenis());
        $this->assertSame('dispensett', $registry->untukNamaAlat('Dispenset')->kode(), 'Nama jenis master "Dispenset" harus mencocokkan profil.');
        $this->assertSame('dispensett', $registry->untukNamaAlat('Dispensett')->kode());

        // Sub-jenis master (`Tabel MPE!G3:H6`): kode 1 = Single Stroke, kode 2 = Multi Stroke; dua lainnya milik Buret.
        $nama = array_map(static fn (array $r): string => $r['nama']['nilai'], $w['tabel_sub_jenis']);
        $this->assertSame(['Single Stroke', 'Multi Stroke', 'Motor Driven', 'Hand Driven'], $nama);

        $pilihan = array_column($profil->pilihanSubJenis(), 'nilai');
        $this->assertSame([Tabel::SINGLE_STROKE, Tabel::MULTI_STROKE], $pilihan);
    }

    /** Tabel MPE `B31:D47` identik di kedua master dan aplikasi memakai nilai yang sama pada nominal PERSIS. */
    public function test_tabel_mpe_kedua_master_identik(): void
    {
        $fixed = self::tabelMpe('fixed');
        $graduated = self::tabelMpe('graduated');

        $this->assertCount(17, $fixed);
        $this->assertCount(17, $graduated);

        foreach ($fixed as $i => $b) {
            $g = $graduated[$i];
            $this->assertSame(self::nilai($b['nominal_ml']), self::nilai($g['nominal_ml']), "baris {$i}: nominal");
            $this->assertSame(self::mpeAtauNull($b['single_stroke_ul']), self::mpeAtauNull($g['single_stroke_ul']), "baris {$i}: single");
            $this->assertSame(self::mpeAtauNull($b['multi_stroke_ul']), self::mpeAtauNull($g['multi_stroke_ul']), "baris {$i}: multi");
        }
    }

    #[DataProvider('master')]
    public function test_mpe_tabel_sama_pada_nominal_persis(string $master): void
    {
        $diKertas = 0;

        foreach (self::tabelMpe($master) as $b) {
            $nominal = self::nilai($b['nominal_ml']);
            $label = "{$master} {$b['nominal_ml']['sel']} ({$nominal} ml)";

            $this->assertSame(self::mpeAtauNull($b['single_stroke_ul']), Tabel::mpe(Tabel::DISPENSETT, Tabel::SINGLE_STROKE, $nominal), "{$label}: single stroke ({$b['single_stroke_ul']['sel']})");
            $this->assertSame(self::mpeAtauNull($b['multi_stroke_ul']), Tabel::mpe(Tabel::DISPENSETT, Tabel::MULTI_STROKE, $nominal), "{$label}: multi stroke ({$b['multi_stroke_ul']['sel']})");

            if ($b['single_stroke_ul']['teks'] === '-') {
                $diKertas++;
                $this->assertNull(Tabel::mpe(Tabel::DISPENSETT, Tabel::SINGLE_STROKE, $nominal), "{$label}: master \"-\" = tidak ada MPE");
            }
        }

        $this->assertSame(3, $diKertas, 'Master menandai "-" pada tiga nominal terkecil kolom Single Stroke (C31:C33).');
    }

    /** Tabel aplikasi tidak punya nominal di luar master dan tidak kehilangan satu pun. */
    public function test_nominal_tabel_aplikasi_sama_dengan_master(): void
    {
        $app = json_decode((string) file_get_contents(database_path('data/tabel-standar-piston-volume.json')), true, flags: JSON_THROW_ON_ERROR);
        $nominalApp = array_map(static fn (array $b): float => (float) $b['nominal_ml'], $app['mpe']['dispensett']);
        $nominalMaster = array_map(static fn (array $b): float => self::nilai($b['nominal_ml']), self::tabelMpe('graduated'));

        $this->assertSame($nominalMaster, $nominalApp);
    }

    /** Sub-jenis buret (Hand/Motor Driven) dan tanpa sub-jenis: master "cek ulang" (teks), aplikasi null; keduanya tanpa angka MPE. */
    #[DataProvider('master')]
    public function test_sub_jenis_lain_tidak_punya_mpe_dispenset(string $master): void
    {
        $this->assertStringEndsWith('"cek ulang")))))', self::w($master)['rumus']['mpe_AE10']['rumus'], "{$master}: AE10 jatuh ke \"cek ulang\" untuk kombinasi lain");

        foreach ([Tabel::HAND_DRIVEN, Tabel::MOTOR_DRIVEN, null, 'tidak_dikenal'] as $sub) {
            $this->assertNull(Tabel::mpe(Tabel::DISPENSETT, $sub, 10.0), 'Sub-jenis '.var_export($sub, true));
        }
    }

    /** Pemilih kolom MPE master: Single Stroke = kolom 2, Multi Stroke = kolom 3 (`VLOOKUP(..., MPE_dispenset, n, 0)`). */
    #[DataProvider('master')]
    public function test_pemilih_kolom_mpe_master(string $master): void
    {
        $rumus = self::w($master)['rumus']['mpe_AE10']['rumus'];

        $this->assertStringContainsString('$AE$7="Single Stroke"),VLOOKUP($AI$9,MPE_dispenset,2,0)', $rumus);
        $this->assertStringContainsString('$AE$7="Multi Stroke"),VLOOKUP($AI$9,MPE_dispenset,3,0)', $rumus);
        $this->assertSame("'Tabel MPE'!\$B\$31:\$D\$47", self::w($master)['nama_rentang']['MPE_dispenset']);

        // Kolom kedua = single (C), ketiga = multi (D): sel tabel di fixture mengikuti urutan itu.
        $b = self::tabelMpe($master)[3];
        $this->assertSame('Tabel MPE!C34', $b['single_stroke_ul']['sel']);
        $this->assertSame('Tabel MPE!D34', $b['multi_stroke_ul']['sel']);
        $this->assertSame(0.2, Tabel::mpe(Tabel::DISPENSETT, Tabel::SINGLE_STROKE, 0.01));
        $this->assertSame(0.2, Tabel::mpe(Tabel::DISPENSETT, Tabel::MULTI_STROKE, 0.01));
        $this->assertSame(60.0, Tabel::mpe(Tabel::DISPENSETT, Tabel::SINGLE_STROKE, 10.0));
        $this->assertSame(50.0, Tabel::mpe(Tabel::DISPENSETT, Tabel::MULTI_STROKE, 10.0));
    }

    /** Tiga nilai pita CMC (`DATABASE!AA6:AA8`) dan batas pita pada kapasitas BULAT. */
    #[DataProvider('master')]
    public function test_cmc_pita_sama_pada_kapasitas_bulat(string $master): void
    {
        $pita = self::w($master)['pita_cmc_dispenset'];

        $this->assertSame(['1 - 10', '10 - 50', '50 - 100'], array_map(static fn (array $p): string => $p['rentang']['nilai'], $pita));
        $this->assertSame(100.0, Tabel::kapasitasMaksCmc(Tabel::DISPENSETT));

        // Dalam ml: 1 ml dan di bawahnya jatuh ke pita pertama di kedua sisi (`C33<=10`, tanpa batas bawah).
        foreach ([0.5, 1.0, 5.0, 10.0, 11.0, 25.0, 50.0, 51.0, 75.0, 100.0] as $kapasitas) {
            $master_ = self::cmcMaster($master, 'ml', $kapasitas);

            $this->assertNotNull($master_, "{$master}: master punya CMC untuk {$kapasitas} ml");
            $this->assertEqualsWithDelta($master_, (float) Tabel::cmc(Tabel::DISPENSETT, $kapasitas), 1e-15, "{$master}: CMC {$kapasitas} ml (PERHITUNGAN U95%!J48)");
        }

        // Dalam µl master memakai AA x 1000 dan batas x 1000; aplikasi mengubah kapasitas ke ml lebih dulu.
        foreach ([1000.0, 10000.0, 11000.0, 50000.0, 51000.0, 100000.0] as $kapasitasUl) {
            $master_ = self::cmcMaster($master, 'µl', $kapasitasUl);

            $this->assertNotNull($master_, "{$master}: master punya CMC untuk {$kapasitasUl} µl");
            $this->assertEqualsWithDelta($master_, (float) Tabel::cmc(Tabel::DISPENSETT, $kapasitasUl / 1000) * 1000, 1e-9, "{$master}: CMC {$kapasitasUl} µl");
        }

        // Nilai langsung dari sel
        $cmc = self::cmcPerSel($master);
        $this->assertSame(0.0082, $cmc['DATABASE!AA6']);
        $this->assertSame(0.042, $cmc['DATABASE!AA7']);
        $this->assertSame(0.083, $cmc['DATABASE!AA8']);
    }

    // -------------------------------------------------------------------------- SELISIH / MENUNGGU

    /**
     * B9A-8 (SELISIH): master memilih baris MPE dengan nominal TERDEKAT; aplikasi hanya menerima nominal PERSIS
     * dan mengembalikan null (vonis tidak terbit). Tes mengunci perilaku aplikasi sekarang.
     *
     * @return array<string, array{float, float, ?float, ?float}> nominal titik, nominal baris master, single, multi (µl)
     */
    public static function titikTanpaBarisPersis(): array
    {
        return [
            '0,004 ml -> baris 0,003 ml (single "-")' => [0.004, 0.003, null, 0.075],
            '0,3 ml -> baris 0,2 ml' => [0.3, 0.2, 2.0, 2.0],
            '3 ml -> baris 2 ml' => [3.0, 2.0, 12.0, 16.0],
            '7 ml -> baris 5 ml' => [7.0, 5.0, 30.0, 30.0],
            '15 ml -> baris 10 ml' => [15.0, 10.0, 60.0, 50.0],
        ];
    }

    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('titikTanpaBarisPersis')]
    public function test_b9a_8_master_memakai_nominal_terdekat_aplikasi_menuntut_persis(float $nominal, float $nominalMaster, ?float $single, ?float $multi): void
    {
        foreach (self::MASTER as $m) {
            $this->assertStringContainsString('MATCH(MIN(ABS(Index_dispenset-$AE$8)),ABS(Index_dispenset-$AE$8),0)', self::w($m)['rumus']['indeks_AI9']['rumus'], "{$m}: AI9 = nominal terdekat");
            $this->assertSame($nominalMaster, self::barisMpeMaster($m, $nominal)['nominal'], "{$m}: baris master untuk {$nominal} ml");
            $this->assertSame($single, self::barisMpeMaster($m, $nominal)['single'], "{$m}: MPE single master");
            $this->assertSame($multi, self::barisMpeMaster($m, $nominal)['multi'], "{$m}: MPE multi master");
        }

        // Aplikasi: tidak ada angka MPE sama sekali untuk titik di luar tabel (bukan MPE baris tetangga).
        $this->assertNull(Tabel::mpe(Tabel::DISPENSETT, Tabel::SINGLE_STROKE, $nominal), "{$nominal} ml single");
        $this->assertNull(Tabel::mpe(Tabel::DISPENSETT, Tabel::MULTI_STROKE, $nominal), "{$nominal} ml multi");
    }

    /**
     * B9A-9 (SELISIH): celah pita CMC. Master memakai batas bilangan bulat; kapasitas di celah (10-11, 50-51)
     * dan di atas 100 ml menjawab "cek range" lalu `MAX(U, "cek range")` = U tanpa lantai CMC (G-7). Aplikasi
     * memakai pita kontinu (10,50] dan (50,100], dan di atas 100 ml tidak ada CMC (sesi diblokir, errata E-5).
     *
     * @return array<string, array{float, ?float}> kapasitas (ml), CMC aplikasi (ml)
     */
    public static function kapasitasDiCelah(): array
    {
        return [
            '10,5 ml' => [10.5, 0.042],
            '50,5 ml' => [50.5, 0.083],
            '100,5 ml' => [100.5, null],
            '150 ml' => [150.0, null],
            '200 ml' => [200.0, null],
        ];
    }

    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('kapasitasDiCelah')]
    public function test_b9a_9_celah_pita_cmc_master_cek_range_aplikasi_pita_kontinu(float $kapasitas, ?float $cmcAplikasi): void
    {
        foreach (self::MASTER as $m) {
            $this->assertNull(self::cmcMaster($m, 'ml', $kapasitas), "{$m}: master \"cek range\" untuk {$kapasitas} ml (J48)");
            $this->assertMatchesRegularExpression('/,\n"cek range"\)+$/', self::w($m)['rumus']['cmc_J48']['rumus'], "{$m}: cabang terakhir J48 = \"cek range\"");
        }

        $app = Tabel::cmc(Tabel::DISPENSETT, $kapasitas);

        $cmcAplikasi === null
            ? $this->assertNull($app, "{$kapasitas} ml di luar pita aplikasi")
            : $this->assertEqualsWithDelta($cmcAplikasi, $app, 1e-15, "{$kapasitas} ml pita kontinu aplikasi");
    }

    /**
     * B9A-10 (MENUNGGU, G-4/V-6): di master Graduated, blok MPE titik 2 dan 3 (`AE18`, `AE24`) mencari kunci di
     * `$AE$17` dan `$AE$23`, sel indeks PISTON PIPETTE yang kosong ("") untuk Dispenset, bukan `$AI$17`/`$AI$23`
     * (indeks Dispenset). VLOOKUP("") = `#N/A`. Titik pertama (`AE10`) memakai `$AI$9` yang benar. Tidak ada nilai
     * cache untuk Dispenset; pola yang sama sudah terbukti `#N/A` pada Buret Digital di
     * `ParitasPistonVolumeGraduatedTest::test_blok_mpe_tersembunyi_master_dan_aplikasi_tanpa_vonis`.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b9a_10_blok_mpe_titik_2_dan_3_membaca_indeks_piston_pipette(): void
    {
        $r = self::w('graduated')['rumus'];

        $this->assertStringContainsString('VLOOKUP($AI$9,MPE_dispenset,2,0)', $r['mpe_AE10']['rumus'], 'Titik 1 memakai indeks Dispenset (AI9).');

        // blok => [sel indeks Piston Pipette yang dibaca, rujukan mutlaknya, sel indeks Dispenset, rujukan mutlaknya]
        $blok = [
            'AE18' => ['AE17', '$AE$17', 'AI17', '$AI$17'],
            'AE24' => ['AE23', '$AE$23', 'AI23', '$AI$23'],
        ];

        foreach ($blok as $sel => [$salah, $mutlakSalah, $benar, $mutlakBenar]) {
            $this->assertStringContainsString("VLOOKUP({$mutlakSalah},MPE_dispenset", $r["mpe_{$sel}"]['rumus'], "{$sel} mencari kunci di {$mutlakSalah}");
            $this->assertStringNotContainsString($mutlakBenar, $r["mpe_{$sel}"]['rumus'], "{$sel} tidak memakai {$mutlakBenar}");

            $this->assertStringStartsWith('=IF($AE$6="Piston Pipette",INDEX(Index_pistonpipette,', $r["mpe_{$salah}"]['rumus'], "{$salah} hanya terisi untuk Piston Pipette");
            $this->assertStringEndsWith(',"")', $r["mpe_{$salah}"]['rumus'], "{$salah} kosong untuk jenis lain");
            $this->assertStringStartsWith('=IF($AE$6="Dispenset",INDEX(Index_dispenset,', $r["mpe_{$benar}"]['rumus'], "{$benar} = indeks Dispenset");
        }

        // Aplikasi: nominal persis di tabel memberi MPE (master #N/A); vonis tidak diterbitkan (V-6) di jejak sesi.
        $this->assertSame(12.0, Tabel::mpe(Tabel::DISPENSETT, Tabel::SINGLE_STROKE, 2.0));
    }

    /**
     * B9A-11 (MENUNGGU): kedua master tidak menyimpan sampel Dispensett. Kalau suatu hari fixture dibangun ulang dari
     * workbook yang MEMUAT sampel Dispensett (`INPUT DATA!E5 = 2`), tes ini gagal dan menandai bahwa rantai hitung
     * Dispensett sekarang bisa diadu sel demi sel.
     */
    #[Group('menunggu-keputusan-tm')]
    #[DataProvider('master')]
    public function test_b9a_11_tidak_ada_sampel_dispensett_tersimpan(string $master): void
    {
        $s = self::w($master)['sampel_tersimpan'];

        $this->assertNotSame(2.0, self::nilai($s['kode_jenis']), "{$master}: sampel tersimpan = {$s['jenis']['nilai']}, bukan Dispenset.");
        $this->assertNotSame('Dispenset', $s['jenis']['nilai']);
        $this->assertSame('INPUT DATA!E5', $s['kode_jenis']['sel']);
    }

    // ------------------------------------------------------------------ saklar parameter_metode (9 Des 2026)

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** MPE (µl) yang dipakai profil Dispensett untuk satu titik, lewat `PistonVolumeProfile::mpeTitik()` (jalur hitung sesi). */
    private function mpeProfil(string $subJenis, float $nominalMl, ?string $tanggal): ?float
    {
        $profil = app(CalibrationProfileRegistry::class)->untukKode('dispensett');
        $metode = new \ReflectionMethod($profil, 'mpeTitik');
        $blok = ['keluarga' => K::GRADUATED, 'sub_jenis' => $subJenis];
        $app = app(ParameterKeputusanMetode::class);
        $hitung = static fn (): ?float => $metode->invoke($profil, $blok, $nominalMl, 1000.0);

        // `kaliSatuan` 1000 = alat dalam µl, jadi MPE kembali dalam µl sama dengan tabel.
        return $tanggal === null ? $hitung() : $app->untukTanggal($tanggal, $hitung);
    }

    /**
     * B9A-8 saklar `dispensett.mpe_nominal`. Bawaan `persis` = perilaku produksi (nominal di luar tabel tanpa MPE);
     * pilihan `terdekat_master` = baris `AI9` workbook (kedua master) untuk lima titik yang dikunci, termasuk "-" single
     * pada 0,004 ml. Nominal yang ada persis di tabel sama di kedua pilihan.
     */
    #[DataProvider('titikTanpaBarisPersis')]
    public function test_saklar_b9a_8_bawaan_persis_pilihan_master_terdekat(float $nominal, float $nominalMaster, ?float $single, ?float $multi): void
    {
        foreach ([Tabel::SINGLE_STROKE, Tabel::MULTI_STROKE] as $sub) {
            $this->assertNull($this->mpeProfil($sub, $nominal, '2026-12-09'), "bawaan {$sub} {$nominal} ml tanpa MPE");
        }

        $this->pakaiPenetapanBanyak(['dispensett.mpe_nominal' => 'terdekat_master']);

        foreach (self::MASTER as $m) {
            $this->assertSame($single, $this->mpeProfil(Tabel::SINGLE_STROKE, $nominal, '2026-12-09'), "{$m}: single {$nominal} ml = master");
            $this->assertSame($multi, $this->mpeProfil(Tabel::MULTI_STROKE, $nominal, '2026-12-09'), "{$m}: multi {$nominal} ml = master");
            $this->assertSame($single, self::barisMpeMaster($m, $nominal)['single']);
            $this->assertSame($multi, self::barisMpeMaster($m, $nominal)['multi']);
        }

        // Titik yang ada persis di tabel: sama untuk kedua pilihan. Tanpa tanggal sesi pilihan tidak berlaku (bawaan).
        $this->assertSame(12.0, $this->mpeProfil(Tabel::SINGLE_STROKE, 2.0, '2026-12-09'));
        $this->assertNull($this->mpeProfil(Tabel::SINGLE_STROKE, $nominal, '1999-01-01'), 'sesi sebelum penetapan = bawaan (tanpa tanggal = hari ini, bukan bawaan)');
    }

    /**
     * B9A-9 sudah punya saklar: `dispensett.versi_metode` (bawaan `terbesar`, pilihan `master`). Di celah pita CMC master
     * (10 sampai 11 ml) `J48` = "cek range" jadi U95 master tanpa lantai CMC; versi benar memakai pita kontinu 0,042 ml.
     * Bukti pada masukan sesi master (Graduated) yang kapasitasnya diganti Dispensett 10,5 ml: dua mode hitung memberi
     * CMC null lawan 0,042, dan G-7 terpicu. Bawaan `terbesar` memilih versi dengan U95 lebih besar (lantai CMC);
     * pilihan `master` mencetak U tanpa lantai (LEBIH KECIL bila U hitung di bawah 0,042 ml).
     */
    public function test_b9a_9_celah_pita_cmc_ditangani_saklar_versi_metode_yang_sudah_ada(): void
    {
        $m = json_decode((string) file_get_contents(database_path('data/sesi-master-piston-volume.json')), true)['sesi']['graduated']['masukan'];
        $m['jenis'] = Tabel::DISPENSETT;
        $m['sub_jenis'] = Tabel::MULTI_STROKE;
        $m['kapasitas'] = 10.5;

        $kalk = new K;
        $master = $kalk->hitungSesi($m, K::MODE_MASTER);
        $benar = $kalk->hitungSesi($m, K::MODE_BENAR);

        $this->assertNull($master['cmc'], 'master: celah 10-11 ml = "cek range"');
        $this->assertEqualsWithDelta(0.042, $benar['cmc'], 1e-15, 'benar: pita kontinu');
        $this->assertContains('G-7', $kalk->penyimpanganTerpicu($m));
        $this->assertEqualsWithDelta($master['U'], $master['u95_ml'], 1e-15, 'master: U95 = U tanpa lantai');
        $this->assertEqualsWithDelta(max($benar['U'], 0.042), $benar['u95_ml'], 1e-15, 'benar: U95 = max(U, CMC)');
        $this->assertGreaterThanOrEqual($master['u95_ml'], $benar['u95_ml']);
        $this->assertSame('terbesar', app(ParameterKeputusanMetode::class)->nilai('dispensett.versi_metode'));
    }
}
