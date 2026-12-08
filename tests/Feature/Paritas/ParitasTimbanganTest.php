<?php

namespace Tests\Feature\Paritas;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\Profiles\TimbanganProfile;
use App\Services\Calibration\TimbanganCalculator;
use App\Services\Calibration\VarianMasterTimbangan;
use App\Support\Angka;
use App\Support\TataLetakSertifikat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Timbangan, lembar SERTIFIKAT ketiga master (`(New) Master Olda Timbangan kg`, `... gram`,
 * `(TERBARU) ... Subtitusi 291025`) plus revisi gram 29 Mei 2026 (`... gram.xlsm2.xlsm`). Fixture
 * `tests/Fixtures/paritas/timbangan.json` (`docs/skrip/gen-fixture-paritas-batch11.py`, nilai-cache + format sel +
 * teks emulasi). Masukan sesi: `database/data/sesi-master-timbangan.json` (berkas yang sama dengan seeder dan
 * `TimbanganMasterTest`); jembatannya: standar `C28:C37` workbook = `total_cn` aplikasi dari masukan itu.
 *
 * Titik panggil: `TimbanganCalculator::hitung()` (dipanggil `TimbanganProfile::hitungPerGrup`) dan format cetak profil
 * (`formatCetakMaster` + `jagaFormatKetidakpastian` + `teksAngkaCetak`).
 *
 * SAMA: standar & koreksi bagian akurasi (nilai dan teks, termasuk B11-TB3 minus nol), U95 koreksi dan U95 penimbangan gram & substitusi, LOP,
 * k penimbangan gram (nilai) dan teks k.
 *
 * SELISIH (B11-TB-n, `docs/paritas-batch11.md`):
 *  - B11-TB1 = M-1 (TM-1): kg, U95 bagian Weighing. Master `ui = U` mentah (0,043-0,053 kg), aplikasi bawaan `bagi_k`
 *            (lebih kecil). Default lembar keputusan: A (ikut master) lewat parameter `timbangan.sumber_ui_koreksi_kg
 *            = master`. Sejak lepas tahan TM-1 (keputusan pemilik 4 Des 2026) itu bawaan registri, jadi bawaan SAMA;
 *            `bagi_k` tinggal pilihan.
 *  - B11-TB2 = M-2: gram revisi 29 Mei 2026 (default A, revisi tertinggi menang). Aplikasi mengikuti gram LAMA;
 *            24 sel cetak lama lawan revisi berbeda nilainya, 12 di antaranya berbeda teksnya.
 *  - B11-TB4: substitusi `U / √3` di budget Weighing (master) lawan `U / k`; k beda, cetak sama (lantai CMC).
 *  - T6/T7 (dicatat `TimbanganMasterTest`): gram titik 9 dan substitusi titik 9 dihitung benar, master rusak.
 */
#[Group('paritas')]
class ParitasTimbanganTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;

    /** Desimal resolusi neraca sampel (format sel `M12`): kg 0.00, gram 0.0000, substitusi 0.0. */
    private const D = ['kg' => 2, 'gram' => 4, 'sub' => 1];

    private const VARIAN = ['kg' => VarianMasterTimbangan::KG, 'gram' => VarianMasterTimbangan::GRAM, 'sub' => VarianMasterTimbangan::SUBSTITUSI];

    /** Titik yang master-nya rusak salin-tempel (T6, T7): dihitung benar, tidak diadu ke U master. */
    private const RUSAK = ['gram' => [9], 'sub' => [9]];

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

    /** @return array<string, array{string}> */
    public static function varian(): array
    {
        return ['kg' => ['kg'], 'gram' => ['gram'], 'substitusi' => ['sub']];
    }

    /** @return array<string, mixed> */
    private static function wb(string $tag): array
    {
        return self::fixtureParitas('timbangan')['workbook'][$tag];
    }

    /** @return array<string, mixed> */
    private static function hitung(string $tag, ?string $tanggal = null): array
    {
        static $sesi = null;
        $sesi ??= json_decode((string) file_get_contents(database_path('data/sesi-master-timbangan.json')), true);
        $m = $sesi[$tag];
        unset($m['_harap'], $m['_budget'], $m['_sesi']);

        return $tanggal === null
            ? (new TimbanganCalculator)->hitung($m)
            : app(ParameterKeputusanMetode::class)->untukTanggal($tanggal, fn (): array => (new TimbanganCalculator)->hitung($m));
    }

    /** @return array<string, string> */
    private static function format(string $tag, array $h): array
    {
        $f = TimbanganProfile::formatCetakMaster(self::VARIAN[$tag], self::D[$tag]);

        return TimbanganProfile::jagaFormatKetidakpastian(
            $f,
            $h['lop'] === null ? null : (float) $h['lop'],
            array_map(static fn (array $t): float => (float) $t['u95_koreksi'], $h['titik']),
            array_map(static fn (array $t): float => (float) $t['u95_penimbangan'], $h['titik']),
        );
    }

    private static function teks(float $v, string $kode): string
    {
        return Angka::keTitik(TimbanganProfile::teksAngkaCetak($v, 0, $kode));
    }

    /**
     * Teks cetak aplikasi lawan teks sel master, lewat jalur PDF bertitik desimal (`TataLetakSertifikat::angka` =
     * `Angka::keTitik`, yang juga membuang pemisah ribuan).
     */
    private function assertTeksSama(array $sel, float $v, string $kode, string $label): void
    {
        $this->assertSame($sel['teks'], self::teks($v, $kode), "{$label} ({$sel['sel']})");
    }

    #[DataProvider('varian')]
    public function test_akurasi_standar_dan_koreksi_sama_nilai_dan_teks(string $tag): void
    {
        $h = self::hitung($tag);
        $f = self::format($tag, $h);
        $this->assertCount(10, $h['titik']);

        foreach ($h['titik'] as $i => $t) {
            $ex = self::wb($tag)['akurasi'][$i];
            $koreksi = (float) ($t['koreksi_kumulatif'] ?? $t['koreksi']);

            $this->assertSamaExcel($ex['standar'], (float) $t['titik_ukur'], "{$tag} t".($i + 1).' standar');
            $this->assertSamaExcel($ex['koreksi'], $koreksi, "{$tag} t".($i + 1).' koreksi');
            $this->assertSame($ex['standar']['format'], $f['nominal'], "{$tag}: format standar");
            $this->assertSame($ex['koreksi']['format'], $f['koreksi'], "{$tag}: format koreksi");
            $this->assertTeksSama($ex['standar'], (float) $t['titik_ukur'], $f['nominal'], "{$tag} t".($i + 1).' teks standar');
            $this->assertTeksSama($ex['koreksi'], $koreksi, $f['koreksi'], "{$tag} t".($i + 1).' teks koreksi');
        }
    }

    /**
     * B11-TB3 SAMA (dikoreksi putaran tinjauan PR #328): koreksi negatif yang membulat ke nol. Hitung ulang Excel 16
     * (`Range.Text`) menampilkan `0.00` / `0.0000` tanpa minus di `L29`, `L30` (kg) dan `L33` (gram); aplikasi
     * (`Angka::id`) juga. Fixture versi pertama memuat `-0.00` dari emulasi, bukan dari Excel.
     */
    public function test_b11_tb3_koreksi_negatif_membulat_nol_tanpa_minus_sama(): void
    {
        $sel = [];
        foreach (['kg', 'gram', 'sub'] as $tag) {
            $h = self::hitung($tag);
            $f = self::format($tag, $h);
            foreach ($h['titik'] as $i => $t) {
                $ex = self::wb($tag)['akurasi'][$i]['koreksi'];
                if (! $ex['nol_bertanda_minus']) {
                    continue;
                }
                $sel[] = "{$tag} {$ex['sel']}";
                $this->assertLessThan(0.0, (float) ($t['koreksi_kumulatif'] ?? $t['koreksi']));
                $this->assertStringStartsNotWith('-', $ex['teks']);
                $this->assertTeksSama($ex, (float) ($t['koreksi_kumulatif'] ?? $t['koreksi']), $f['koreksi'], "{$tag} minus nol");
            }
        }

        $this->assertSame(['kg SERTIFIKAT!L29', 'kg SERTIFIKAT!L30', 'gram SERTIFIKAT!L33'], $sel);
    }

    #[DataProvider('varian')]
    public function test_u95_koreksi_sama_nilai_dan_teks_kecuali_titik_rusak_master(string $tag): void
    {
        $h = self::hitung($tag);
        $f = self::format($tag, $h);

        foreach ($h['titik'] as $i => $t) {
            $ex = self::wb($tag)['akurasi'][$i]['u95'];
            $ke = $i + 1;
            $this->assertSame($ex['format'], $f['u95'], "{$tag}: format U95");

            if (in_array($ke, self::RUSAK[$tag] ?? [], true)) {
                $this->assertGreaterThanOrEqual(self::nilai($ex), (float) $t['u95_koreksi'] + 1e-15, "{$tag} t{$ke}: master rusak, aplikasi tidak lebih kecil");

                continue;
            }

            $this->assertUSamaExcel($ex, (float) $t['u95_koreksi'], "{$tag} t{$ke} U95 koreksi");
            $this->assertTeksSama($ex, (float) $t['u95_koreksi'], $f['u95'], "{$tag} t{$ke} teks U95");
        }
    }

    /** @return array<string, array{string}> */
    public static function varianTanpaKg(): array
    {
        return ['gram' => ['gram'], 'substitusi' => ['sub']];
    }

    /**
     * Gram & substitusi: U95 penimbangan sama (titik rusak dikecualikan; substitusi sama karena lantai CMC 0,52 kg,
     * lihat B11-TB4); kg di B11-TB1.
     */
    #[DataProvider('varianTanpaKg')]
    public function test_u95_penimbangan_dan_k_sama(string $tag): void
    {
        $h = self::hitung($tag);
        $f = self::format($tag, $h);

        foreach ($h['titik'] as $i => $t) {
            $ex = self::wb($tag)['penimbangan'][$i]['u95'];
            $ke = $i + 1;
            $this->assertSame($ex['format'], $f['u95_penimbangan'], "{$tag}: format U95 penimbangan");

            if (in_array($ke, self::RUSAK[$tag] ?? [], true)) {
                continue;
            }

            $this->assertUSamaExcel($ex, (float) $t['u95_penimbangan'], "{$tag} t{$ke} U95 penimbangan");
            $this->assertTeksSama($ex, (float) $t['u95_penimbangan'], $f['u95_penimbangan'], "{$tag} t{$ke} teks");
        }

        $k = self::wb($tag)['k_Y54'];
        if ($tag === 'gram') {
            $this->assertKSamaExcel($k, (float) $h['titik'][0]['k_penimbangan'], "{$tag} k Y54");
        }
        $this->assertSame($k['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['titik'][0]['k_penimbangan'], $k['format'])));
    }

    #[DataProvider('varian')]
    public function test_lop_sama_nilai_dan_teks(string $tag): void
    {
        $h = self::hitung($tag);
        $f = self::format($tag, $h);
        $ex = self::wb($tag)['lop'];

        $this->assertUSamaExcel($ex, (float) $h['lop'], "{$tag} LOP");
        $this->assertSame($ex['format'], $f['lop'], "{$tag} format LOP");
        $this->assertTeksSama($ex, (float) $h['lop'], $f['lop'], "{$tag} teks LOP");
    }

    /**
     * B11-TB1 = M-1: kg Weighing. Dulu bawaan SELISIH (`bagi_k`). Lepas tahan TM-1 (keputusan pemilik 4 Des 2026):
     * saklar `timbangan.sumber_ui_koreksi_kg` berbawaan `master`, jadi bawaan kini SAMA dengan master; perilaku lama
     * tetap tersedia sebagai pilihan `bagi_k` dan lebih kecil dari master.
     */
    public function test_b11_tb1_kg_weighing_bawaan_sama_master_pilihan_bagi_k_selisih(): void
    {
        $bawaan = self::hitung('kg');
        $f = self::format('kg', $bawaan);
        $this->pakaiPenetapan(TimbanganCalculator::PARAMETER_SUMBER_UI_KOREKSI_KG, 'bagi_k', '2026-12-01');
        $bagiK = self::hitung('kg', '2026-12-05');

        foreach ($bawaan['titik'] as $i => $t) {
            $ex = self::wb('kg')['penimbangan'][$i]['u95'];
            $ke = $i + 1;

            $this->assertUSamaExcel($ex, (float) $t['u95_penimbangan'], "kg t{$ke} U95 penimbangan (bawaan master)");
            $this->assertSame($ex['teks'], self::teks((float) $t['u95_penimbangan'], $f['u95_penimbangan']), "kg t{$ke} teks");
            $this->assertLessThan(self::nilai($ex) - 1e-4, (float) $bagiK['titik'][$i]['u95_penimbangan'], "kg t{$ke}: pilihan bagi_k lebih kecil dari master");
        }

        $this->assertKSamaExcel(self::wb('kg')['k_Y54'], (float) $bawaan['titik'][0]['k_penimbangan'], 'kg k Y54 (bawaan master)');
    }

    /**
     * B11-TB4 SELISIH (= pertanyaan-lab-timbangan butir 3, TM-1): substitusi memasukkan U koreksi ke budget Weighing
     * sebagai `U / √3`, aplikasi `U / k`. k Weighing master `Y54` 1,99656, aplikasi 1,99300; U95 Weighing tetap 0,52 kg
     * di kedua sisi karena lantai CMC, teks `k` tetap `2`.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b11_tb4_substitusi_k_weighing_beda_cetak_tetap(): void
    {
        $h = self::hitung('sub');
        $k = self::wb('sub')['k_Y54'];

        $this->assertSame("='PERHITUNGAN U95%-Weighing'!R20", $k['rumus']);
        $this->assertGreaterThan(1e-3, abs(self::nilai($k) - (float) $h['titik'][0]['k_penimbangan']));
        $this->assertSame($k['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['titik'][0]['k_penimbangan'], $k['format'])));
        foreach ($h['titik'] as $t) {
            $this->assertTrue((float) $t['u95_penimbangan_hitung'] < (float) $t['u95_penimbangan'], 'lantai CMC menang');
        }
    }

    /**
     * Saklar `timbangan.ui_koreksi_substitusi` (B11-TB4, sapu 8 Des 2026): `bagi_akar3_master` memberi k Weighing
     * = `Y54` master; bawaan `bagi_k` tetap berbeda (tes di atas) dan varian lain tak terpengaruh.
     */
    public function test_saklar_ui_koreksi_substitusi_bagi_akar3_master_sama_dengan_y54(): void
    {
        $this->pakaiPenetapan(TimbanganCalculator::PARAMETER_UI_KOREKSI_SUBSTITUSI, 'bagi_akar3_master', '2000-01-01');
        $h = self::hitung('sub', '2026-12-08');

        $this->assertKSamaExcel(self::wb('sub')['k_Y54'], (float) $h['titik'][0]['k_penimbangan'], 'substitusi k Y54 (U/akar3)');
    }

    /** B11-TB2 = M-2: revisi gram 29 Mei 2026. Aplikasi = gram lama; sel yang beda di revisi dikunci. */
    #[Group('menunggu-keputusan-tm')]
    public function test_b11_tb2_gram_revisi_29_mei_beda_dari_aplikasi(): void
    {
        $beda = self::fixtureParitas('timbangan')['workbook']['beda_gram_29mei_lawan_lama'];
        $bedaTeks = array_values(array_filter($beda, static fn (array $b): bool => $b['teks_lama'] !== $b['teks_baru']));

        $this->assertCount(24, $beda);
        $this->assertCount(12, $bedaTeks);

        $h = self::hitung('gram');
        $baru = self::wb('gram_29mei');
        foreach ($h['titik'] as $i => $t) {
            if ($i === 8) {
                continue;
            }
            $this->assertGreaterThan(1e-6, abs(self::nilai($baru['penimbangan'][$i]['u95']) - (float) $t['u95_penimbangan']), 'gram revisi: U95 penimbangan beda dari aplikasi');
        }
        $this->assertGreaterThan(1e-5, abs(self::nilai($baru['lop']) - (float) $h['lop']), 'gram revisi: LOP beda dari aplikasi');
    }
}
