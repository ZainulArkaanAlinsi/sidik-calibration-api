<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Services\Calibration\Profiles\GasDetectorProfile;
use App\Services\GumCalculator;
use App\Services\KondisiLingkungan;
use App\Support\Angka;
use App\Support\TataLetakSertifikat;
use Database\Seeders\GasDetectorCapabilitySeeder;
use Database\Seeders\GasDetectorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Gas Detector: aplikasi lawan `Gas Detector Uli Skin (std Rigaz).xlsm` (empat gas: CO, H2S,
 * CH4, O2), tahap demi tahap. Fixture `tests/Fixtures/paritas/gas-detector.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-batch9a.py` dari nilai-cache workbook.
 *
 * Titik panggil terkecil tanpa HTTP: `GumCalculator::hitungTitik()`. Konstanta aplikasi dibaca dari
 * SEEDER produksi (`GasDetectorSeeder`, `GasDetectorCapabilitySeeder`, `ThermohygroSeeder`). Masukan
 * konteks titik (`delta_suhu`, `delta_tekanan`) disusun seperti `CalibrationValidator::deltaKondisi()`:
 * |akhir - awal| mentah, dalam hPa untuk tekanan (profil yang membaginya 10 menjadi kPa, `M13 = M21/10`).
 *
 * Konflik yang dikunci di sini (nomor di `docs/paritas-batch9a.md`):
 *  B9A-4 titik koreksi thermohygro: master mencocokkan pembacaan AKHIR ke kolom standar (`INDEXED`),
 *        aplikasi mencocokkan RATA-RATA ke kolom `instrument`; suhu dan RH memilih titik berbeda;
 *  B9A-5 format %RH kondisi lingkungan: master `General` (`SERTIFIKAT!U15`), aplikasi bulat (0 desimal);
 *  B9A-6 resolusi: master memakai angka yang DIKETIK (`INPUT DATA!E18:E21`) dan dua gas membaca sel CO
 *        (`$G$6`); aplikasi memakai konstanta per gas dari profil;
 *  B9A-7 tanggal jatuh tempo botol (diketik 2028-10-16, rumus +5 tahun memberi 2028-03-16) dan jatuh
 *        tempo thermobarometer (`DATABASE!Q31`, rujukan ke sel kosong).
 */
#[Group('paritas')]
class ParitasGasDetectorTest extends TestCase
{
    use MenegakkanParitas;
    use MenyiapkanAlatAnalitik;
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const STANDAR = [
        'CO' => 'Standar Gas Mixture (CO)',
        'H2S' => 'Standar Gas Mixture (H₂S)',
        'CH4' => 'Standar Gas Mixture (CH4)',
        'O2' => 'Standar Gas Mixture (O2)',
    ];

    /** Kunci fixture => `sumber` komponen aplikasi, urutan = `PERHITUNGAN U95%` baris 9-13 (blok CO). */
    private const KOMPONEN = [
        'pengulangan' => 'pengulangan_pembacaan',
        'resolusi' => 'resolusi_alat',
        'sertifikat_botol' => 'ketidakpastian_standar',
        'suhu' => 'pengaruh_suhu',
        'tekanan' => 'pengaruh_tekanan',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Seeder mempertahankan tanggal asli botol (2028-10-16) selama masih > 60 hari dari "sekarang".
        // Dibekukan supaya tes tidak berubah sifat pada Agustus 2028.
        Carbon::setTestNow('2026-12-03 12:00:00');

        $this->siapkanAnalitik([GasDetectorCapabilitySeeder::class, GasDetectorSeeder::class], thermohygro: true);
    }

    /** @return array<string, mixed> */
    private static function w(): array
    {
        return self::fixtureParitas('gas-detector')['workbook'];
    }

    private function alat(float $resolusi = 1.0): Equipment
    {
        // Resolusi alat hanya cadangan: budget memakai resolusi per gas dari profil (`resolusiTitik`).
        return $this->alatAnalitik('Gas Detector', 'ppm', $resolusi);
    }

    /** Selisih awal-akhir mentah, persis `CalibrationValidator::deltaKondisi()`. */
    private static function delta(string $kunci): float
    {
        [$awal, $akhir] = self::w()['masukan']['lingkungan'][$kunci]['nilai'];

        return abs($akhir - $awal);
    }

    /** @return array<string, mixed> */
    private function hitung(int $indeks, ?Equipment $alat = null): array
    {
        $g = self::w()['gas'][$indeks];
        $masukan = self::w()['masukan']['gas'][$indeks];

        return (new GumCalculator)->hitungTitik(
            $indeks + 1,
            self::nilai($g['titik_ukur']),
            array_map('floatval', $masukan['pembacaan_sesudah']['nilai']),
            $alat ?? $this->alat(),
            $this->standarSeeder(self::STANDAR[$g['kode']]),
            null,
            null,
            [
                'delta_suhu' => self::delta('suhu_awal_akhir_c'),
                'delta_tekanan' => self::delta('tekanan_awal_akhir_hpa'),
            ],
        );
    }

    /** @return array<string, mixed>|null */
    private function kondisiTekanan(float $awal, float $akhir): ?array
    {
        $sesi = new CalibrationSession;
        $sesi->forceFill(['tekanan_awal' => $awal, 'tekanan_akhir' => $akhir]);
        $sesi->setRelation('thermohygro', $this->standarSeeder('Thermobarometer Lutron'));

        return app(KondisiLingkungan::class)->hitung($sesi, 'tekanan');
    }

    /** Jumlah desimal dari kode format sel Excel; `General` = null. */
    private static function desimalFormat(string $format): ?int
    {
        if ($format === 'General') {
            return null;
        }

        return str_contains($format, '.') ? strlen(substr(strrchr($format, '.'), 1)) : 0;
    }

    /** @return array{sel: string, nilai: mixed} */
    private static function unsur(array $deret, int $i): array
    {
        return ['sel' => $deret['sel'][$i], 'nilai' => $deret['nilai'][$i]];
    }

    // ------------------------------------------------------------------ konstanta

    /**
     * Konstanta aplikasi (seeder produksi) = sel workbook: U95 botol (`DATABASE!V13:V16 = V11 * nominal`),
     * k botol (pembagi `PERHITUNGAN U95%!P11/P29/P47/P65` = 2), nominal botol (`PERHITUNGAN!G27/I27/K27/M27`),
     * CMC (`DATABASE!S5/S23/S41/S59`, KOSONG di workbook = 0 di aplikasi).
     */
    public function test_konstanta_aplikasi_sama_dengan_workbook(): void
    {
        $w = self::w();
        $botolApp = GasDetectorSeeder::standar();

        $this->assertSame(0.05, self::nilai($w['botol']['fraksi_u95']), 'V11 = 5%');

        foreach ($w['gas'] as $i => $g) {
            $kode = $g['kode'];
            $botol = $w['botol']['gas'][$i];
            $std = $this->standarSeeder(self::STANDAR[$kode]);

            $this->assertSame($kode, $botol['kode'], "urutan botol = urutan gas ({$kode})");
            $this->assertSamaExcel($botol['u95'], (float) $std->ketidakpastian, "{$kode}: U95 botol");
            $this->assertSamaExcel($g['budget']['komponen']['sertifikat_botol']['pembagi'], (float) $std->faktor_cakupan, "{$kode}: k botol = pembagi komponen sertifikat");
            $this->assertSamaExcel($w['masukan']['gas'][$i]['standar_nominal'], $botolApp[$i]['nominal'], "{$kode}: nominal botol");
            $this->assertSamaExcel($g['titik_ukur'], $botolApp[$i]['nominal'], "{$kode}: titik ukur = nominal botol");

            // U95 botol adalah rumus 5% x nominal di workbook (bukan angka ketikan), nominalnya = nominal botol aplikasi.
            $this->assertSamaHitungUlang($botolApp[$i]['nominal'], $this->nominalRumus($botol['rumus_u95']['rumus']), "{$kode}: {$botol['rumus_u95']['sel']} = V11 * nominal");
        }

        // CMC: sel DATABASE kosong untuk keempat gas, aplikasi mengisi 0 (tanpa lantai CMC).
        $kemampuan = CalibrationCapability::where('equipment_category_id', $this->kategoriAnalitik->id)->where('nama_alat', 'Gas Detector')->get();
        $this->assertCount(1, $kemampuan);
        $this->assertSame(0.0, (float) $kemampuan[0]->ketidakpastian_terbaik, 'CMC aplikasi 0');

        foreach ($w['gas'] as $g) {
            $this->assertNull($g['budget']['cmc_sel_kosong']['nilai'], "{$g['kode']}: {$g['budget']['cmc_sel_kosong']['sel']} kosong di workbook");
            $this->assertSame(0.0, self::nilai($g['budget']['cmc']), "{$g['kode']}: CMC terbaca 0");
        }
    }

    /**
     * Pengali nominal dari rumus botol: `=V11*25` (H2S, CH4, O2) atau `=5%*101` (CO, persen diketik
     * langsung, bukan rujukan `V11`; nilainya sama).
     */
    private function nominalRumus(string $rumus): float
    {
        $this->assertSame(1, preg_match('/^=(?:V11|5%)\*([0-9.]+)$/', $rumus, $m), "rumus botol {$rumus}");

        return (float) $m[1];
    }

    /**
     * Label, satuan, rentang, resolusi, dan desimal cetak per gas di profil = sel `INPUT DATA` /
     * format sel `SERTIFIKAT` (desimal dibaca dari kode format, bukan diketik ulang di tes).
     */
    public function test_profil_gas_sama_dengan_workbook(): void
    {
        $profil = new GasDetectorProfile;
        $w = self::w();

        foreach ($w['gas'] as $i => $g) {
            $m = $w['masukan']['gas'][$i];
            $titik = self::nilai($g['titik_ukur']);
            $gas = $profil->gasUntukTitik($titik);
            $ke = $g['kode'];

            $this->assertNotNull($gas, "{$ke}: profil mengenali titik {$titik}");
            $this->assertSame($m['label']['nilai'], $gas['label'], "{$ke}: label ({$m['label']['sel']})");
            $this->assertSame($m['satuan']['nilai'], $gas['satuan'], "{$ke}: satuan ({$m['satuan']['sel']})");
            $this->assertSamaExcel($m['rentang'], (float) $gas['rentang'], "{$ke}: rentang ukur");
            $this->assertSamaExcel($m['resolusi'], (float) $profil->resolusiTitik($titik), "{$ke}: resolusi (sampel: diketik = konstanta profil, lihat B9A-6)");

            $s = $g['sertifikat'];
            $this->assertSame(self::desimalFormat($s['uut']['format']), $profil->desimalSertifikatTitik($titik), "{$ke}: desimal UUT = format {$s['uut']['sel']}");
            $this->assertSame(self::desimalFormat($s['koreksi']['format']), $profil->desimalSertifikatTitik($titik), "{$ke}: desimal koreksi = format {$s['koreksi']['sel']}");
            $this->assertSame(self::desimalFormat($s['u95']['format']), $profil->desimalU95Titik($titik), "{$ke}: desimal U95 = format {$s['u95']['sel']}");
        }

        $this->assertTrue($profil->u95PerTitik(), 'U95 dicetak per baris gas (SERTIFIKAT kolom U)');
    }

    /** Tabel koreksi thermobarometer Lutron di seeder (`ThermohygroSeeder`) = `DATABASE!C31:N39`. */
    public function test_tabel_thermobarometer_seeder_sama_dengan_workbook(): void
    {
        $tabel = self::w()['tabel_thermobarometer'];
        $th = $this->standarSeeder('Thermobarometer Lutron');

        $this->assertSame('Thermobarometer Lutron', self::w()['masukan']['lingkungan']['thermohygro']['nilai']);

        foreach (['suhu', 'kelembaban', 'tekanan'] as $param) {
            $titik = $th->parameter_kondisi[$param]['titik'];
            $this->assertCount(count($tabel[$param]['indexed']['nilai']), $titik, "{$param}: jumlah titik tabel");

            foreach ($titik as $i => $t) {
                $this->assertSamaExcel(self::unsur($tabel[$param]['indexed'], $i), (float) $t['indexed_value'], "{$param}[{$i}]: indexed");
                $this->assertSamaExcel(self::unsur($tabel[$param]['instrumen'], $i), (float) $t['instrument'], "{$param}[{$i}]: instrumen");
                $this->assertSamaExcel(self::unsur($tabel[$param]['koreksi'], $i), (float) $t['correction'], "{$param}[{$i}]: koreksi");
                $this->assertSamaExcel(self::unsur($tabel[$param]['u95'], $i), (float) $t['u95'], "{$param}[{$i}]: U95");
            }
        }
    }

    // ------------------------------------------------------------------ tahap titik

    /**
     * Nilai standar, rata-rata UUT, STDEV sampel, koreksi. Cetak: Correction = Std - UUT
     * (`SERTIFIKAT!R24:R27`); lembar: UUT - Std (`PERHITUNGAN!G44`).
     */
    public function test_nilai_standar_rata_rata_stdev_dan_koreksi_cocok_excel(): void
    {
        foreach (self::w()['gas'] as $i => $g) {
            $h = $this->hitung($i);
            $s = $g['sesudah_adjustment'];
            $ke = $g['kode'];

            $this->assertSamaExcel($g['titik_ukur'], $h['titik_ukur'], "{$ke}: nilai standar nominal");
            $this->assertSamaExcel($s['rata'], $h['rata_rata'], "{$ke}: rata-rata UUT sesudah adjustment");
            $this->assertSamaExcel($s['stdev'], $h['standar_deviasi'], "{$ke}: STDEV sampel");
            $this->assertSamaExcel($g['sertifikat']['koreksi'], $h['koreksi'], "{$ke}: koreksi cetak (Std - UUT)");
            $this->assertSamaExcel($s['koreksi_uut_minus_standar'], -$h['koreksi'], "{$ke}: koreksi lembar (UUT - Std) = -koreksi aplikasi");
        }
    }

    // ------------------------------------------------------------------ tahap budget

    /** Lima komponen (vi, ui, ci, ui*ci) sel demi sel di keempat gas, urutan seperti workbook. */
    public function test_lima_komponen_budget_cocok_excel(): void
    {
        foreach (self::w()['gas'] as $i => $g) {
            $h = $this->hitung($i);
            // Lima komponen budget urut seperti workbook; elemen keenam hanya catatan audit perbandingan CMC.
            $this->assertSame([...array_values(self::KOMPONEN), 'perbandingan_cmc'], array_column($h['type_b_components'], 'sumber'), "{$g['kode']}: urutan komponen = workbook");
            $komp = collect($h['type_b_components'])->keyBy('sumber');

            foreach (self::KOMPONEN as $kunci => $sumber) {
                $x = $g['budget']['komponen'][$kunci];
                $b = $komp[$sumber];
                $ke = "{$g['kode']} {$sumber}";

                $this->assertSamaExcel($x['vi'], (float) $b['vi'], "{$ke}: vi");
                $this->assertSamaExcel($x['ui'], (float) $b['u_baku'], "{$ke}: ui = u/pembagi");
                $this->assertSamaExcel($x['ci'], (float) $b['ci'], "{$ke}: ci");
                $this->assertSamaExcel($x['uici'], (float) $b['nilai'], "{$ke}: ui*ci");
            }
        }
    }

    // ------------------------------------------------------------------ tahap agregat

    /**
     * Jumlah kuadrat, jumlah pangkat-4/vi, uc, v_eff, k (TINV, df dipotong), U, CMC dan U cetak.
     * Lantai CMC tidak berlaku (CMC 0), jadi U cetak = U hitung.
     */
    public function test_uc_veff_k_u_dan_cmc_cocok_excel(): void
    {
        foreach (self::w()['gas'] as $i => $g) {
            $h = $this->hitung($i);
            $b = $g['budget'];
            $ke = $g['kode'];
            $komp = array_values(array_filter($h['type_b_components'], fn (array $c): bool => in_array($c['sumber'], self::KOMPONEN, true)));
            $this->assertCount(5, $komp);

            $this->assertSamaExcel($b['jumlah_kuadrat'], array_sum(array_map(fn (array $c): float => (float) $c['nilai'] ** 2, $komp)), "{$ke}: jumlah (ui*ci)^2", rel: self::TOL_SIMPAN_UC);
            $this->assertSamaExcel($b['jumlah_pangkat4_per_vi'], array_sum(array_map(fn (array $c): float => ((float) $c['nilai'] ** 4) / (float) $c['vi'], $komp)), "{$ke}: jumlah (ui*ci)^4/vi", rel: self::TOL_SIMPAN_UC);
            $this->assertSamaExcel($b['uc'], $h['ketidakpastian_gabungan'], "{$ke}: uc", rel: self::TOL_SIMPAN_UC);
            $this->assertSamaExcel($b['v_eff'], (float) $h['derajat_kebebasan_efektif'], "{$ke}: v_eff", rel: self::TOL_SIMPAN_VEFF);
            $this->assertKSamaExcel($b['k'], $h['faktor_cakupan_k'], "{$ke}: k (TINV, df dipotong)");
            $this->assertUSamaExcel($b['U'], $h['ketidakpastian_gabungan'] * $h['faktor_cakupan_k'], "{$ke}: U = k*uc sebelum lantai");
            $this->assertUSamaExcel($b['U_cetak'], $h['ketidakpastian_diperluas'], "{$ke}: U sesudah lantai CMC (CMC 0, tanpa lantai)");
        }
    }

    // ------------------------------------------------------------------ angka cetak

    /**
     * Angka CETAK per gas (`SERTIFIKAT!J24:U27`), teks sama persis dengan pemformat produksi
     * `TataLetakSertifikat::teksSel()` yang memakai tata letak profil dan desimal per titik
     * (`desimalSertifikatTitik` 0/0/0/1, `desimalU95Titik` 1/1/1/2).
     */
    public function test_angka_cetak_per_gas_sama_dengan_sertifikat_excel(): void
    {
        $profil = new GasDetectorProfile;
        $snapshot = ['tata_letak' => $profil->tataLetakSertifikat(new CalibrationSession)];

        foreach (self::w()['gas'] as $i => $g) {
            $h = $this->hitung($i);
            $titik = self::nilai($g['titik_ukur']);
            $c = $g['sertifikat'];
            $desimal = $profil->desimalSertifikatTitik($titik);

            $baris = [
                'standard_value' => $h['titik_ukur'],
                'unit_under_test' => $h['rata_rata'],
                'correction' => $h['koreksi'],
                'u95' => $h['ketidakpastian_diperluas'],
                'desimal' => $desimal,
                'desimal_u95' => $profil->desimalU95Titik($titik),
            ];

            foreach (['standar' => 'Standard Value', 'uut' => 'UUT', 'koreksi' => 'Correction', 'u95' => 'U95'] as $kolom => $nama) {
                $this->assertSame(
                    $c[$kolom]['teks'],
                    self::keTitik(TataLetakSertifikat::teksSel($baris, $kolom, $snapshot, $desimal)),
                    "{$g['kode']}: {$nama} vs {$c[$kolom]['sel']} (format {$c[$kolom]['format']})",
                );
            }

            // Angka yang dicetak sama dengan sel cache (bukan hanya teksnya).
            $this->assertSamaExcel($c['standar'], $h['titik_ukur'], "{$g['kode']}: nilai {$c['standar']['sel']}");
            $this->assertSamaExcel($c['uut'], $h['rata_rata'], "{$g['kode']}: nilai {$c['uut']['sel']}");
            $this->assertSamaExcel($c['koreksi'], $h['koreksi'], "{$g['kode']}: nilai {$c['koreksi']['sel']}");
            $this->assertUSamaExcel($c['u95'], $h['ketidakpastian_diperluas'], "{$g['kode']}: nilai {$c['u95']['sel']}");
        }
    }

    /**
     * Kalimat k: master menulis SATU k (`SERTIFIKAT!U28 = 'PERHITUNGAN U95%'!AB71`, blok O2), format `0`.
     * Aplikasi memakai k baris pertama (CO, `k_tunggal = baris_pertama`). Nilainya beda (1,97155 lawan
     * 1,97172) tetapi sama-sama tercetak "2": SAMA di kertas. Selama format `0` menelan perbedaannya.
     */
    public function test_k_tercetak_sama_dengan_sertifikat_excel(): void
    {
        $profil = new GasDetectorProfile;
        $tata = $profil->tataLetakSertifikat(new CalibrationSession);
        $this->assertSame('baris_pertama', $tata['k_tunggal']);

        $k = self::w()['sertifikat_k'];
        $this->assertKSamaExcel($k, $this->hitung(3)['faktor_cakupan_k'], 'k blok O2 = SERTIFIKAT!U28');
        $this->assertSame('0', $k['format']);

        $baris = [];
        foreach (self::w()['gas'] as $i => $g) {
            $baris[] = ['faktor_cakupan_k' => $this->hitung($i)['faktor_cakupan_k']];
        }

        $dipakai = TataLetakSertifikat::barisK($baris, $tata['k_tunggal']);
        $this->assertNotNull($dipakai);
        $this->assertSame($k['teks'], self::keTitik(TataLetakSertifikat::teksK($dipakai, (float) $dipakai['faktor_cakupan_k'], $tata)), "k tercetak vs {$k['sel']}");
    }

    // ------------------------------------------------------------------ kondisi lingkungan

    /**
     * Delta (M19:M21), U95 sertifikat thermobarometer (O19:O21) dan U95 gabungan (Q19:Q21) SAMA untuk
     * suhu, RH, dan tekanan. Titik koreksi tekanan SAMA (indeks 0, 931 / koreksi 1,0). Pemilihan titik
     * suhu dan RH berbeda: B9A-4.
     */
    public function test_delta_dan_u95_kondisi_lingkungan_sama(): void
    {
        $l = self::w()['lingkungan'];
        $m = self::w()['masukan']['lingkungan'];

        $suhu = $this->kondisiLingkungan('Thermobarometer Lutron', 'suhu', ...$m['suhu_awal_akhir_c']['nilai']);
        $rh = $this->kondisiLingkungan('Thermobarometer Lutron', 'kelembaban', ...$m['kelembaban_awal_akhir_pct']['nilai']);
        $tekanan = $this->kondisiTekanan(...$m['tekanan_awal_akhir_hpa']['nilai']);

        foreach (['suhu' => $suhu, 'kelembaban' => $rh, 'tekanan' => $tekanan] as $param => $app) {
            $this->assertNotNull($app, $param);
            $this->assertSamaExcel($l[$param]['average'], $app['average'], "{$param}: rata-rata awal/akhir");
            $this->assertSamaExcel($l[$param]['delta'], $app['delta'], "{$param}: delta |akhir - awal|");
            $this->assertSamaExcel($l[$param]['u95_std_th'], $app['u95_std_th'], "{$param}: U95 sertifikat thermobarometer");
            $this->assertSamaExcel($l[$param]['u95_sertifikat'], $app['u95_sertifikat'], "{$param}: U95 gabungan sqrt(U95^2 + delta^2)");
        }

        // Tekanan: titik terpilih sama (indeks 0), jadi nilai koreksi dan nilai terkoreksi pun sama.
        $this->assertSamaExcel($l['tekanan']['indexed_value'], $tekanan['indexed_value'], 'tekanan: titik standar terpilih');
        $this->assertSamaExcel($l['tekanan']['koreksi'], $tekanan['correction'], 'tekanan: koreksi');

        // Delta yang diumpankan ke budget = delta yang tertulis di workbook.
        $this->assertSamaExcel($l['suhu']['delta'], self::delta('suhu_awal_akhir_c'), 'delta suhu yang masuk budget');
        $this->assertSamaExcel($l['tekanan']['delta'], self::delta('tekanan_awal_akhir_hpa'), 'delta tekanan (hPa) yang masuk budget');
    }

    // ------------------------------------------------------------------ konflik

    /**
     * SELISIH B9A-4 — titik koreksi thermobarometer. Master (`PERHITUNGAN!H19/H20`):
     * `INDEX(DATABASE!C31:C35, MATCH(MIN(ABS(C31:C35 - F19)), ...))`: kolom STANDAR (`indexed`) terdekat
     * ke pembacaan AKHIR (suhu 22,9; RH 56). Tekanan (`H21`) membandingkan kolom standar ke RATA-RATA.
     * Aplikasi (`Standard::parameterKondisi`): kolom `instrument` terdekat ke RATA-RATA untuk ketiganya.
     * Akibatnya suhu dan RH memilih baris tabel lain, koreksi lain, dan nilai tercetak lain.
     * U95 tidak terpengaruh (sama di semua baris).
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b9a4_titik_koreksi_thermohygro_suhu_dan_rh_beda_dari_master(): void
    {
        $l = self::w()['lingkungan'];
        $m = self::w()['masukan']['lingkungan'];

        $this->assertStringContainsString('F19', $l['suhu']['rumus_indeks']['rumus'], 'master suhu mencocokkan pembacaan AKHIR (F19)');
        $this->assertStringContainsString('F20', $l['kelembaban']['rumus_indeks']['rumus'], 'master RH mencocokkan pembacaan AKHIR (F20)');
        $this->assertStringContainsString('G21', $l['tekanan']['rumus_indeks']['rumus'], 'master tekanan mencocokkan RATA-RATA (G21)');

        // Suhu: master pilih indexed 20,1 (koreksi 0,1); aplikasi pilih instrumen 25 (indexed 26,0, koreksi 1,0).
        $suhu = $this->kondisiLingkungan('Thermobarometer Lutron', 'suhu', ...$m['suhu_awal_akhir_c']['nilai']);
        $this->assertSamaExcel($l['suhu']['indexed_value'], 20.1, 'suhu master: titik terpilih');
        $this->assertSamaHitungUlang(26.0, $suhu['indexed_value'], 'suhu aplikasi: titik terpilih (instrumen 25)');
        $this->assertSamaHitungUlang(1.0, $suhu['correction'], 'suhu aplikasi: koreksi 1,0');
        $this->assertSamaExcel($l['suhu']['koreksi'], 0.1, 'suhu master: koreksi 0,1');
        $this->assertSamaHitungUlang(22.85 + 1.0, $suhu['nilai_terkoreksi'], 'suhu aplikasi: nilai terkoreksi');
        $this->assertSamaExcel($l['sertifikat']['suhu']['nilai'], 22.85 + 0.1, 'suhu master: SERTIFIKAT!U14 = rata-rata + 0,1');
        $this->assertGreaterThan(0.5, abs($suhu['nilai_terkoreksi'] - self::nilai($l['sertifikat']['suhu']['nilai'])), 'suhu: aplikasi 23,85 lawan master 22,95 (SELISIH B9A-4)');

        // RH: master pilih indexed 59,2 (koreksi -0,8); aplikasi pilih instrumen 50 (indexed 48,5, koreksi -1,5).
        $rh = $this->kondisiLingkungan('Thermobarometer Lutron', 'kelembaban', ...$m['kelembaban_awal_akhir_pct']['nilai']);
        $this->assertSamaExcel($l['kelembaban']['indexed_value'], 59.2, 'RH master: titik terpilih');
        $this->assertSamaHitungUlang(48.5, $rh['indexed_value'], 'RH aplikasi: titik terpilih (instrumen 50)');
        $this->assertSamaHitungUlang(-1.5, $rh['correction'], 'RH aplikasi: koreksi -1,5');
        $this->assertSamaExcel($l['kelembaban']['koreksi'], -0.8, 'RH master: koreksi -0,8');
        $this->assertSamaHitungUlang(54.5 - 1.5, $rh['nilai_terkoreksi'], 'RH aplikasi: nilai terkoreksi');
        $this->assertSamaExcel($l['sertifikat']['kelembaban']['nilai'], 54.5 - 0.8, 'RH master: SERTIFIKAT!U15 = rata-rata - 0,8');
        $this->assertGreaterThan(0.5, abs($rh['nilai_terkoreksi'] - self::nilai($l['sertifikat']['kelembaban']['nilai'])), 'RH: aplikasi 53,0 lawan master 53,7 (SELISIH B9A-4)');
    }

    /**
     * B9A-4 (kelas b, saklar `gas_detector.titik_koreksi_thermohygro`). Bawaan = perilaku produksi
     * (tes di atas tidak berubah); pilihan `master` = kolom standar terdekat ke pembacaan AKHIR:
     * suhu 22,95 (`SERTIFIKAT!U14`) dan RH 53,7 (`SERTIFIKAT!U15`); tekanan tetap.
     */
    public function test_b9a4_saklar_master_menyamakan_suhu_dan_rh_dengan_excel_bawaan_tidak_berubah(): void
    {
        $l = self::w()['lingkungan'];
        $m = self::w()['masukan']['lingkungan'];
        $alat = (new Equipment)->forceFill(['nama_alat' => 'Gas Detector', 'nama_alat_kemampuan' => 'Gas Detector']);

        $hitung = function (string $parameter, float $awal, float $akhir) use ($alat): array {
            $sesi = new CalibrationSession;
            $sesi->forceFill($parameter === 'suhu'
                ? ['suhu_awal' => $awal, 'suhu_akhir' => $akhir]
                : ($parameter === 'kelembaban'
                    ? ['kelembaban_awal' => $awal, 'kelembaban_akhir' => $akhir]
                    : ['tekanan_awal' => $awal, 'tekanan_akhir' => $akhir]));
            $sesi->forceFill(['tanggal_kalibrasi' => '2026-12-10']);
            $sesi->setRelation('equipment', $alat);
            $sesi->setRelation('thermohygro', $this->standarSeeder('Thermobarometer Lutron'));

            return app(KondisiLingkungan::class)->hitung($sesi, $parameter);
        };

        $awalAkhir = fn (string $k): array => $m[$k]['nilai'];

        // Bawaan: tidak berubah.
        $this->assertSamaHitungUlang(22.85 + 1.0, $hitung('suhu', ...$awalAkhir('suhu_awal_akhir_c'))['nilai_terkoreksi'], 'bawaan suhu 23,85');
        $this->assertSamaHitungUlang(54.5 - 1.5, $hitung('kelembaban', ...$awalAkhir('kelembaban_awal_akhir_pct'))['nilai_terkoreksi'], 'bawaan RH 53,0');
        $tekananBawaan = $hitung('tekanan', ...$awalAkhir('tekanan_awal_akhir_hpa'));

        $this->pakaiPenetapan('gas_detector.titik_koreksi_thermohygro', 'master', '2000-01-01');

        $suhu = $hitung('suhu', ...$awalAkhir('suhu_awal_akhir_c'));
        $rh = $hitung('kelembaban', ...$awalAkhir('kelembaban_awal_akhir_pct'));
        $tekanan = $hitung('tekanan', ...$awalAkhir('tekanan_awal_akhir_hpa'));

        $this->assertSamaExcel($l['sertifikat']['suhu']['nilai'], $suhu['nilai_terkoreksi'], 'suhu = SERTIFIKAT!U14');
        $this->assertSamaExcel($l['sertifikat']['kelembaban']['nilai'], $rh['nilai_terkoreksi'], 'RH = SERTIFIKAT!U15');
        $this->assertSamaExcel($l['suhu']['u95_sertifikat'], $suhu['u95_sertifikat'], 'U95 suhu tidak berubah');
        $this->assertSamaHitungUlang($tekananBawaan['nilai_terkoreksi'], $tekanan['nilai_terkoreksi'], 'tekanan tidak berubah');
    }

    /**
     * B9A-5 (DIPERBAIKI 8 Des 2026, kelas a) — format %RH kondisi lingkungan. Master `SERTIFIKAT!U15`
     * berformat `General` (tercetak 53,7); aplikasi dulu mencetak %RH BULAT ("54"). Sekarang
     * `desimalKelembabanEnv()` null = General (pola Chlorine `156!O12`). Suhu tetap `0.0`: master
     * `0.0` dan aplikasi 1 desimal; U95 suhu dan RH `0.0` di keduanya. Hanya cetak, U95 tidak berubah.
     * Diadu dengan NILAI MASTER supaya hanya format yang dibandingkan (nilai berbeda: B9A-4).
     */
    public function test_b9a5_format_rh_kondisi_lingkungan_general_sama_dengan_master(): void
    {
        $l = self::w()['lingkungan']['sertifikat'];
        $profil = new GasDetectorProfile;
        $sesi = new CalibrationSession;

        $this->assertSame('0.0', $l['suhu']['nilai']['format']);
        $this->assertSame(1, $profil->desimalSuhuEnvSesi($sesi), 'suhu: 1 desimal = format 0.0');
        $this->assertSame($l['suhu']['nilai']['teks'], self::keTitik(Angka::id(self::nilai($l['suhu']['nilai']), $profil->desimalSuhuEnvSesi($sesi))), 'suhu tercetak vs SERTIFIKAT!U14');
        $this->assertSame($l['suhu']['u95']['teks'], self::keTitik(Angka::id(self::nilai($l['suhu']['u95']), 1)), 'U95 suhu tercetak vs SERTIFIKAT!X14');
        $this->assertSame($l['kelembaban']['u95']['teks'], self::keTitik(Angka::id(self::nilai($l['kelembaban']['u95']), 1)), 'U95 RH tercetak vs SERTIFIKAT!X15');

        $this->assertSame('General', $l['kelembaban']['nilai']['format']);
        $this->assertSame('53.7', $l['kelembaban']['nilai']['teks'], 'master mencetak 53.7');
        $this->assertNull($profil->desimalKelembabanEnvSesi($sesi), 'aplikasi: %RH General');
        $this->assertSame($l['kelembaban']['nilai']['teks'], self::keTitik(Angka::nilaiStandar(self::nilai($l['kelembaban']['nilai']), 2)), 'aplikasi mencetak 53.7 untuk nilai master (B9A-5 diperbaiki)');
    }

    /**
     * SELISIH B9A-6 — resolusi. Master membaca resolusi yang DIKETIK di `INPUT DATA!E18:E21` dan memakainya
     * di `PERHITUNGAN U95%!M10 = $G$6*0.5` (CO), `M28` dan `M46` (`= $G$6*0.5`: H2S dan CH4 memakai sel
     * CO!) serta `M64 = G60*0.5` (O2). Aplikasi memakai konstanta per gas dari profil dan mengabaikan
     * resolusi alat. Sama pada sampel (1, 1, 1, 0,1 di kedua sisi); beda bila resolusi H2S atau CH4
     * diketik lain dari CO.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b9a6_resolusi_konstanta_profil_bukan_ketikan_dan_master_membaca_sel_co(): void
    {
        $w = self::w();
        $profil = new GasDetectorProfile;

        $rumus = array_map(fn (array $g): string => $g['budget']['rumus_resolusi']['rumus'], $w['gas']);
        $this->assertSame(['=$G$6*0.5', '=$G$6*0.5', '=$G$6*0.5', '=G60*0.5'], $rumus, 'M10, M28, M46 membaca $G$6 (resolusi CO); M64 membaca G60 (O2)');

        foreach ($w['gas'] as $g) {
            $titik = self::nilai($g['titik_ukur']);
            $this->assertSamaExcel($g['budget']['resolusi_dipakai_master'], (float) $profil->resolusiTitik($titik), "{$g['kode']}: resolusi dipakai master = konstanta profil (sampel)");
        }

        // Aplikasi mengabaikan resolusi alat: ui resolusi tidak berubah walau `equipments.resolusi` 5.
        foreach ($w['gas'] as $i => $g) {
            $a = collect($this->hitung($i)['type_b_components'])->keyBy('sumber')['resolusi_alat'];
            $b = collect($this->hitung($i, $this->alat(5.0))['type_b_components'])->keyBy('sumber')['resolusi_alat'];
            $this->assertSamaHitungUlang((float) $a['u_baku'], (float) $b['u_baku'], "{$g['kode']}: ui resolusi tidak ikut resolusi alat (SELISIH B9A-6)");
            $this->assertSamaExcel($g['budget']['komponen']['resolusi']['ui'], (float) $b['u_baku'], "{$g['kode']}: ui resolusi = master pada sampel");
        }
    }

    /**
     * MENUNGGU B9A-7 — tanggal. (a) Jatuh tempo botol di workbook DIKETIK 2028-10-16 (`DATABASE!Y13:Y16`),
     * sedangkan kalibrasi + interval (`W13 + X13` = 2023-03-16 + 5 tahun) memberi 2028-03-16: workbook
     * bertentangan dengan dirinya sendiri; seeder memakai yang diketik. (b) `DATABASE!Q31` (jatuh tempo
     * thermobarometer) berumus `=P31+($AJ$4*2+1)` dengan `$AJ$4` kosong: tidak dipakai sebagai acuan.
     * (c) Status kedaluwarsa (`DATABASE!Z13:Z16 = Y - NOW()`) bergantung tanggal buka berkas: tidak dibandingkan.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_b9a7_tanggal_jatuh_tempo_botol_diketik_tidak_sama_dengan_rumus_interval(): void
    {
        $w = self::w();

        foreach ($w['botol']['gas'] as $botol) {
            $diketik = Carbon::parse($botol['jatuh_tempo_diketik']['nilai']);
            $hitung = Carbon::parse($botol['kalibrasi']['nilai'])->addYears((int) self::nilai($botol['interval_tahun']));

            $std = $this->standarSeeder(self::STANDAR[$botol['kode']]);
            $this->assertSame($diketik->toDateString(), $std->berlaku_sampai->toDateString(), "{$botol['kode']}: seeder memakai tanggal yang DIKETIK ({$botol['jatuh_tempo_diketik']['sel']})");
            $this->assertSame('2028-03-16', $hitung->toDateString(), "{$botol['kode']}: kalibrasi + interval");
            $this->assertNotSame($hitung->toDateString(), $diketik->toDateString(), "{$botol['kode']}: tanggal diketik tidak sama dengan kalibrasi + interval (MENUNGGU B9A-7)");
        }

        $q31 = $w['tidak_dipakai']['jatuh_tempo_termobarometer'];
        $this->assertSame('=P31+($AJ$4*2+1)', $q31['rumus']);
    }

    /**
     * Batas bukti sampel: pembacaan SEBELUM dan SESUDAH adjustment identik di workbook, jadi tahap yang
     * dipakai aplikasi (sesudah) tidak bisa dibedakan dari sebelum dengan sampel ini.
     */
    public function test_batas_bukti_sampel_sebelum_sama_dengan_sesudah_adjustment(): void
    {
        foreach (self::w()['masukan']['gas'] as $m) {
            $this->assertSame($m['pembacaan_sebelum']['nilai'], $m['pembacaan_sesudah']['nilai'], "{$m['kode']}: sampel sebelum = sesudah");
        }

        foreach (self::w()['gas'] as $g) {
            $this->assertSame($g['sebelum_adjustment']['rata']['nilai'], $g['sesudah_adjustment']['rata']['nilai'], "{$g['kode']}: rata-rata sebelum = sesudah (sel beda, nilai sama)");
        }
    }
}
