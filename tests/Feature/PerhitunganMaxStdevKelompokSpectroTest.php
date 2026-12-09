<?php

namespace Tests\Feature;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\SpectrophotometerProfile;
use App\Services\Calibration\SpectrophotometerCalculator;
use App\Services\PerhitunganBuilder;
use App\Support\SiapHitungSesi;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * Butir TM spectrophotometer#43: lembar PERHITUNGAN menampilkan MAX STDEV PER KELOMPOK
 * (Holmium, Didynium, %T) — tiga angka, sel M36 / M49 / M67 di sheet `PERHITUNGAN`.
 *
 * Sebelumnya lembar hanya punya SATU `max_stdev` untuk seluruh tabel, padahal Type A
 * budget tiap kelompok lahir dari MAX STDEV kelompoknya sendiri. Ini cacat tampilan:
 * tidak ada saklar, tidak ada angka hitung yang berubah.
 *
 * Yang dijaga:
 *  - tiga angka tampilan = `SpectrophotometerCalculator::hitungGrup()['standar_deviasi_maks']`
 *    pada pembacaan yang sama (nilai yang SAMA dengan yang jadi Type A budget);
 *  - pengecualian titik parameter keputusan `spectrophotometer.max_stdev_holmium` ikut tampil,
 *    dengan tanggal kalibrasi sesi sebagai acuan (sesi lama tetap semua titik);
 *  - `max_stdev` lama dan baris titik tidak berubah; alat lain tidak mendapat kelompok;
 *  - daftar HANYA di tabel After (as-found tidak masuk budget) dan HANYA titik aktif, disaring dengan
 *    `TitikUkurSesi::saringSiapHitung()` yang sama dengan masukan budget (`SiapHitungSesi`). Tabel tanpa
 *    titik aktif tidak punya daftar (null), bukan tiga baris strip.
 */
class PerhitunganMaxStdevKelompokSpectroTest extends TestCase
{
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const KUNCI = 'spectrophotometer.max_stdev_holmium';

    /** PERHITUNGAN!M36 =MAX(M27:M35) pada tiga titik Holmium uji (Master Olah Data_Spectrofotometer). */
    private const M36_TANPA_TITIK_PERTAMA = 0.15588457268125408;

    /** PERHITUNGAN!M49 pada tiga titik Didynium uji (513,7 nm memegang STDEV maks). */
    private const M49 = 0.15011106998929746;

    private User $teknisi;

    private Equipment $alat;

    /** @var array<string, Standard> */
    private array $standar = [];

    protected function setUp(): void
    {
        parent::setUp();

        ParameterKeputusanMetode::lupakan();
        $this->registriTanpaPenetapan(self::KUNCI);

        // `id` dipatok 1: lihat catatan di `SpectrophotometerApiTest::setUp()`.
        $org = Organization::factory()->create(['id' => 1]);
        $this->teknisi = User::factory()->create(['organization_id' => $org->id]);
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $org->id]);

        $filter = [
            SpectrophotometerCalculator::GRUP_HOLMIUM => ['Filter Standard 1', 'SPG080982.A', 0.1, 'nm'],
            SpectrophotometerCalculator::GRUP_DIDYNIUM => ['Filter Standard 2', 'SPG080982.B', 0.2, 'nm'],
            SpectrophotometerCalculator::GRUP_TRANSMITAN => ['Filter Standard 3', 'SPG080982.C', 0.5, '%T'],
        ];

        foreach ($filter as $grup => [$nama, $serial, $u, $satuan]) {
            $this->standar[$grup] = Standard::factory()->create([
                'organization_id' => $org->id,
                'nama' => $nama,
                'merk' => 'PG.Instrument',
                'serial_number' => $serial,
                'no_sertifikat' => $serial,
                'tertelusur_ke' => 'BSN-SNSU',
                'berlaku_sampai' => now()->addYear(),
                'ketidakpastian' => $u,
                'satuan_ketidakpastian' => $satuan,
                'faktor_cakupan' => 2,
                'koefisien_suhu' => null,
                'parameter_kondisi' => null,
            ]);
        }

        $cmc = [
            ['parameter' => 'panjang gelombang (nm)-Holmium', 'min' => 283, 'max' => 641, 'satuan' => 'nm', 'u' => 0.4],
            ['parameter' => 'panjang gelombang (nm)-Didynium', 'min' => 474, 'max' => 810, 'satuan' => 'nm', 'u' => 0.4],
            ['parameter' => 'akurasi (%T)', 'min' => 10, 'max' => 30.5, 'satuan' => '%T', 'u' => 0.5],
        ];

        foreach ($cmc as $c) {
            CalibrationCapability::create([
                'equipment_category_id' => $kategori->id,
                'nama_alat' => 'Spectrophotometer',
                'parameter' => $c['parameter'],
                'range_min' => $c['min'],
                'range_max' => $c['max'],
                'satuan' => $c['satuan'],
                'ketidakpastian_terbaik' => $c['u'],
                'satuan_ketidakpastian' => $c['satuan'],
                'faktor_cakupan' => 2,
                'metode' => SpectrophotometerProfile::KODE_METODE,
            ]);
        }

        $this->alat = Equipment::factory()->create([
            'organization_id' => $org->id,
            'customer_id' => Customer::factory()->create(['organization_id' => $org->id])->id,
            'equipment_category_id' => $kategori->id,
            'nama_alat' => 'Visible Spectrofotometer',
            'nama_alat_kemampuan' => 'Spectrophotometer',
            'merk' => 'Perkin Elmer',
            'model' => 'Lambda 25',
            'serial_number' => '501S13102801',
            'satuan' => 'nm',
            'resolusi' => 0.01,
            'resolusi_rentang' => [
                ['titik' => 0.0, 'resolusi' => 0.001, 'satuan' => '%T'],
                ['titik' => 9.9, 'resolusi' => 0.001, 'satuan' => '%T'],
                ['titik' => 20.0, 'resolusi' => 0.001, 'satuan' => '%T'],
                ['titik' => 30.1, 'resolusi' => 0.001, 'satuan' => '%T'],
                ['titik' => 100.0, 'resolusi' => 0.001, 'satuan' => '%T'],
            ],
            'toleransi' => null,
        ]);
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    private function hariIni(int $mundur): string
    {
        return CarbonImmutable::today()->subDays($mundur)->toDateString();
    }

    /**
     * Tiga titik per kelompok. Titik Holmium 279,6 nm sengaja ber-STDEV 2,0 (di workbook
     * sampel M26 = 0), supaya MAX STDEV Holmium dengan dan tanpa titik pertama BERBEDA.
     * Dua titik Holmium lain: STDEV 0,14224 dan 0,15588 (= M36).
     *
     * @return list<array{0: float, 1: string, 2: list<float>, 3: string}> nominal, satuan, pembacaan, kelompok
     */
    private function titikUji(): array
    {
        return [
            [279.6, 'nm', [278.0, 280.0, 282.0], SpectrophotometerCalculator::GRUP_HOLMIUM],
            [360.9, 'nm', [360.35, 360.59, 360.6], SpectrophotometerCalculator::GRUP_HOLMIUM],
            [637.9, 'nm', [637.45, 637.18, 637.18], SpectrophotometerCalculator::GRUP_HOLMIUM],
            [475.2, 'nm', [477.86, 477.93, 477.93], SpectrophotometerCalculator::GRUP_DIDYNIUM],
            [513.7, 'nm', [513.32, 513.58, 513.58], SpectrophotometerCalculator::GRUP_DIDYNIUM],
            [806.1, 'nm', [806.49, 806.35, 806.35], SpectrophotometerCalculator::GRUP_DIDYNIUM],
            [9.9, '%T', [9.668, 9.661, 9.666, 9.668, 9.661, 9.666], SpectrophotometerCalculator::GRUP_TRANSMITAN],
            [30.1, '%T', [29.25, 29.249, 29.249, 29.25, 29.249, 29.249], SpectrophotometerCalculator::GRUP_TRANSMITAN],
            [100.0, '%T', [100.004, 100.003, 100.001, 100.004, 100.003, 100.001], SpectrophotometerCalculator::GRUP_TRANSMITAN],
        ];
    }

    /**
     * @param  array<int, list<float>>  $sebelum  pembacaan as-found (`pembacaan_sebelum`) per indeks titik uji;
     *                                            kosong = tabel Before tanpa titik
     */
    private function simpan(string $tanggal, array $sebelum = []): CalibrationSession
    {
        $this->actingAs($this->teknisi)
            ->postJson('/api/calibrations', [
                'equipment_id' => $this->alat->id,
                'standard_id' => $this->standar[SpectrophotometerCalculator::GRUP_HOLMIUM]->id,
                'input_method' => 'manual',
                'tanggal_kalibrasi' => $tanggal,
                'suhu_awal' => 22.0,
                'suhu_akhir' => 22.0,
                'kelembaban_awal' => 57.0,
                'kelembaban_akhir' => 58.0,
                'measurements' => array_map(fn (array $t, int $i): array => [
                    'titik_ukur' => $t[0],
                    'satuan' => $t[1],
                    'pembacaan' => $t[2],
                    'standard_id' => $this->standar[$t[3]]->id,
                ] + (isset($sebelum[$i]) ? ['pembacaan_sebelum' => $sebelum[$i]] : []), $this->titikUji(), array_keys($this->titikUji())),
            ])
            ->assertCreated();

        return CalibrationSession::latest('id')->firstOrFail();
    }

    /**
     * Nonaktifkan titik sesi (as-found tetap tersimpan). Spectrophotometer belum mendukung `titik_sesi`
     * lewat API (`batasTitik()` didukung:false), jadi set ditulis langsung seperti bentuk yang dibaca
     * `TitikUkurSesi::dariSesi()`.
     *
     * @param  list<float>  $nominal
     */
    private function nonaktifkan(CalibrationSession $sesi, array $nominal): void
    {
        $titik = [];

        foreach ($nominal as $i => $n) {
            $titik[] = [
                'id' => 'uji-'.($i + 1),
                'tabel' => 'utama',
                'nominal' => $n,
                'asal' => 'teknisi',
                'aktif' => false,
                'alasan' => 'Titik diabaikan pada uji tampilan',
            ];
        }

        $spesifikasi = (array) $sesi->spesifikasi_alat;
        $spesifikasi['titik_sesi'] = ['revisi' => 1, 'titik' => $titik];
        $sesi->forceFill(['spesifikasi_alat' => $spesifikasi])->save();
    }

    /**
     * MAX STDEV tiap kelompok menurut JALUR BUDGET: `hitungGrup()` pada pembacaan uji.
     *
     * @param  list<float>  $kecualikanNm
     */
    private function maksMenurutBudget(string $grup, array $kecualikanNm = []): float
    {
        $titik = [];

        foreach ($this->titikUji() as $i => [$nominal, , $pembacaan, $g]) {
            if ($g === $grup) {
                $titik[] = ['titik_ke' => $i + 1, 'titik_ukur' => $nominal, 'pembacaan' => $pembacaan];
            }
        }

        return $this->maksDariTitik($grup, $titik, $kecualikanNm);
    }

    /**
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>}>  $titik
     * @param  list<float>  $kecualikanNm
     */
    private function maksDariTitik(string $grup, array $titik, array $kecualikanNm = []): float
    {
        $spek = [
            'grup' => $grup,
            'satuan' => SpectrophotometerProfile::TITIK[$grup]['satuan'],
            'u_standar' => 0.1,
            'resolusi' => SpectrophotometerProfile::TITIK[$grup]['resolusi'],
            'cmc' => 0.4,
        ];

        if ($kecualikanNm !== []) {
            $spek['stdev_maks_kecualikan_nm'] = $kecualikanNm;
        }

        return (new SpectrophotometerCalculator)->hitungGrup($titik, $spek)['standar_deviasi_maks'];
    }

    /** @return array<string, mixed> tabel lembar yang berisi titik */
    private function tabelBerisi(CalibrationSession $sesi): array
    {
        $lembar = app(PerhitunganBuilder::class)->bangun($sesi->fresh());
        $tabel = collect($lembar['hasil'])->first(fn (array $t): bool => $t['titik'] !== []);

        $this->assertNotNull($tabel, 'lembar harus memuat satu tabel berisi titik');
        $this->assertCount(9, $tabel['titik']);

        return $tabel;
    }

    /** @return array<string, mixed> tabel lembar untuk satu tahap (`sebelum_adjustment` / `sesudah_adjustment`) */
    private function tabelTahap(CalibrationSession $sesi, string $tahap): array
    {
        $lembar = app(PerhitunganBuilder::class)->bangun($sesi->fresh());
        $tabel = collect($lembar['hasil'])->first(fn (array $t): bool => $t['tahap'] === $tahap);

        $this->assertNotNull($tabel, "lembar harus memuat tabel tahap {$tahap}");

        return $tabel;
    }

    /** @return array<string, array<string, mixed>> kelompok, diindeks kode kelompok */
    private function kelompok(array $tabel): array
    {
        $this->assertIsArray($tabel['max_stdev_kelompok']);

        return collect($tabel['max_stdev_kelompok'])->keyBy('grup')->all();
    }

    public function test_tiga_angka_tampilan_sama_dengan_max_stdev_jalur_budget(): void
    {
        $kel = $this->kelompok($this->tabelBerisi($this->simpan($this->hariIni(1))));

        $this->assertSame(
            [SpectrophotometerCalculator::GRUP_HOLMIUM, SpectrophotometerCalculator::GRUP_DIDYNIUM, SpectrophotometerCalculator::GRUP_TRANSMITAN],
            array_keys($kel),
            'tepat tiga kelompok, urut Holmium, Didynium, %T',
        );

        foreach ($kel as $grup => $baris) {
            $this->assertEqualsWithDelta(
                $this->maksMenurutBudget($grup),
                $baris['max_stdev'],
                1e-12,
                "{$grup}: tampilan harus sama dengan standar_deviasi_maks hitungGrup()",
            );
            $this->assertSame(3, $baris['jumlah_titik']);
            $this->assertSame([], $baris['dikecualikan_nm'], 'bawaan: semua titik ikut MAX');
        }

        $this->assertEqualsWithDelta(2.0, $kel[SpectrophotometerCalculator::GRUP_HOLMIUM]['max_stdev'], 1e-12, 'bawaan: titik 279,6 (STDEV 2,0) ikut MAX');
        $this->assertEqualsWithDelta(self::M49, $kel[SpectrophotometerCalculator::GRUP_DIDYNIUM]['max_stdev'], 1e-12, 'PERHITUNGAN!M49');
        $this->assertSame('nm', $kel[SpectrophotometerCalculator::GRUP_HOLMIUM]['satuan']);
        $this->assertSame('%T', $kel[SpectrophotometerCalculator::GRUP_TRANSMITAN]['satuan']);
        $this->assertSame(
            SpectrophotometerProfile::TITIK[SpectrophotometerCalculator::GRUP_TRANSMITAN]['judul'],
            $kel[SpectrophotometerCalculator::GRUP_TRANSMITAN]['judul'],
        );
    }

    public function test_pengecualian_titik_pertama_holmium_ikut_tampil_dan_sama_dengan_budget(): void
    {
        $this->pakaiPenetapan(self::KUNCI, 'tanpa_titik_pertama', $this->hariIni(5));

        $kel = $this->kelompok($this->tabelBerisi($this->simpan($this->hariIni(1))));

        $holmium = $kel[SpectrophotometerCalculator::GRUP_HOLMIUM];

        $this->assertEqualsWithDelta(self::M36_TANPA_TITIK_PERTAMA, $holmium['max_stdev'], 1e-12, 'PERHITUNGAN!M36 =MAX(M27:M35)');
        $this->assertEqualsWithDelta($this->maksMenurutBudget(SpectrophotometerCalculator::GRUP_HOLMIUM, [279.6]), $holmium['max_stdev'], 1e-12);
        $this->assertSame([279.6], $holmium['dikecualikan_nm'], 'layar menyebut titik yang tidak ikut');

        // Didynium dan %T tidak punya pengecualian.
        $this->assertEqualsWithDelta(self::M49, $kel[SpectrophotometerCalculator::GRUP_DIDYNIUM]['max_stdev'], 1e-12);
        $this->assertSame([], $kel[SpectrophotometerCalculator::GRUP_DIDYNIUM]['dikecualikan_nm']);
        $this->assertSame([], $kel[SpectrophotometerCalculator::GRUP_TRANSMITAN]['dikecualikan_nm']);
    }

    public function test_sesi_bertanggal_sebelum_berlaku_mulai_tetap_semua_titik_di_tampilan(): void
    {
        $this->pakaiPenetapan(self::KUNCI, 'tanpa_titik_pertama', $this->hariIni(5));

        $kel = $this->kelompok($this->tabelBerisi($this->simpan($this->hariIni(9))));

        $holmium = $kel[SpectrophotometerCalculator::GRUP_HOLMIUM];

        $this->assertEqualsWithDelta(2.0, $holmium['max_stdev'], 1e-12, 'sesi lama: titik 279,6 tetap ikut, sama dengan budget-nya');
        $this->assertSame([], $holmium['dikecualikan_nm']);
    }

    public function test_max_stdev_lama_dan_baris_titik_tidak_berubah(): void
    {
        $tabel = $this->tabelBerisi($this->simpan($this->hariIni(1)));

        $stdevTitik = array_column($tabel['titik'], 'stdev');

        $this->assertSame(max($stdevTitik), $tabel['max_stdev'], '`max_stdev` lama tetap satu angka untuk seluruh tabel');

        foreach (['titik_ke', 'standard', 'standard_nominal', 'satuan', 'pembacaan', 'average', 'correction', 'stdev'] as $kunci) {
            $this->assertArrayHasKey($kunci, $tabel['titik'][0], "kunci baris titik `{$kunci}` tetap ada");
        }
    }

    /**
     * PERUBAHAN PERILAKU YANG DISENGAJA (O2 putaran 1, temuan 2). Versi awal tes ini mengunci tiga baris
     * "—" pada tabel tanpa titik; tinjauan meminta tabel tanpa titik tidak mencetak apa pun. Sekarang
     * `max_stdev_kelompok` = null. Ini mengganti kontrak yang dikunci, bukan melonggarkan pemeriksaan.
     */
    public function test_tabel_tanpa_titik_tidak_punya_daftar_kelompok(): void
    {
        $sesi = $this->simpan($this->hariIni(1));

        $lembar = app(PerhitunganBuilder::class)->bangun($sesi->fresh());
        $kosong = collect($lembar['hasil'])->first(fn (array $t): bool => $t['titik'] === []);

        $this->assertNotNull($kosong, 'tahap sebelum adjustment (as-found) tidak punya titik: semua pembacaan uji masuk sesudah adjustment');
        $this->assertSame('sebelum_adjustment', $kosong['tahap']);
        $this->assertNull($kosong['max_stdev_kelompok'], 'tabel tanpa titik tidak mencetak tiga baris strip');
    }

    public function test_tabel_before_as_found_tidak_punya_daftar_dan_after_tetap_tiga_kelompok(): void
    {
        // Tiga titik Holmium punya pembacaan as-found. Tabel Before kini berisi titik, tetapi budget hanya
        // memakai sesudah adjustment, jadi daftar MAX STDEV kelompok tidak boleh muncul di sana.
        $sesi = $this->simpan($this->hariIni(1), [
            0 => [277.0, 281.0, 285.0],
            1 => [360.1, 360.5, 360.9],
            2 => [637.0, 637.4, 637.8],
        ]);

        $before = $this->tabelTahap($sesi, 'sebelum_adjustment');
        $after = $this->tabelTahap($sesi, 'sesudah_adjustment');

        $this->assertCount(3, $before['titik'], 'tabel Before memuat tiga titik as-found');
        $this->assertNull($before['max_stdev_kelompok'], 'as-found tidak masuk budget: tidak ada daftar kelompok');
        $this->assertNotNull($before['max_stdev'], '`max_stdev` lama di tabel Before tetap ada');

        $kel = $this->kelompok($after);

        $this->assertCount(9, $after['titik']);
        $this->assertCount(3, $kel);
        $this->assertEqualsWithDelta(2.0, $kel[SpectrophotometerCalculator::GRUP_HOLMIUM]['max_stdev'], 1e-12, 'angka After tidak dipengaruhi as-found');

        $html = view('filament.perhitungan', ['perhitungan' => app(PerhitunganBuilder::class)->bangun($sesi->fresh())])->render();

        foreach (SpectrophotometerProfile::TITIK as $blok) {
            $this->assertSame(1, substr_count($html, 'MAX STDEV '.e($blok['judul']).':'), "{$blok['judul']}: dicetak sekali (After saja)");
        }
    }

    public function test_titik_nonaktif_dikeluarkan_dari_daftar_dengan_gerbang_yang_sama_dengan_budget(): void
    {
        $sesi = $this->simpan($this->hariIni(1));
        $this->nonaktifkan($sesi, [279.6]);

        $sesi = $sesi->fresh();

        // Masukan budget: SiapHitungSesi menyaring titik nonaktif dengan TitikUkurSesi::saringSiapHitung().
        $siap = SiapHitungSesi::dari($sesi);
        $this->assertCount(8, $siap, 'budget: satu titik nonaktif keluar dari sembilan');
        $this->assertNotContains(279.6, array_column($siap, 'titik_ukur'));

        $holmiumBudget = array_values(array_filter(
            $siap,
            static fn (array $t): bool => abs($t['titik_ukur'] - 360.9) < 1e-9 || abs($t['titik_ukur'] - 637.9) < 1e-9,
        ));
        $this->assertCount(2, $holmiumBudget);

        $kel = $this->kelompok($this->tabelTahap($sesi, 'sesudah_adjustment'));
        $holmium = $kel[SpectrophotometerCalculator::GRUP_HOLMIUM];

        $this->assertSame(2, $holmium['jumlah_titik'], 'tampilan memakai titik aktif yang sama dengan budget');
        $this->assertEqualsWithDelta(
            $this->maksDariTitik(
                SpectrophotometerCalculator::GRUP_HOLMIUM,
                array_map(static fn (array $t): array => [
                    'titik_ke' => $t['titik_ke'],
                    'titik_ukur' => $t['titik_ukur'],
                    'pembacaan' => $t['pembacaan'],
                ], $holmiumBudget),
            ),
            $holmium['max_stdev'],
            1e-12,
            'MAX STDEV Holmium = hitungGrup() pada masukan budget (tanpa titik nonaktif)',
        );
        $this->assertEqualsWithDelta(self::M36_TANPA_TITIK_PERTAMA, $holmium['max_stdev'], 1e-12, 'STDEV 2,0 dari 279,6 tidak ikut: PERHITUNGAN!M36');
        $this->assertSame([], $holmium['dikecualikan_nm'], 'bukan pengecualian parameter metode: titik nonaktif tidak dihitung sama sekali');

        // Kelompok lain tidak tersentuh.
        $this->assertSame(3, $kel[SpectrophotometerCalculator::GRUP_DIDYNIUM]['jumlah_titik']);
        $this->assertEqualsWithDelta(self::M49, $kel[SpectrophotometerCalculator::GRUP_DIDYNIUM]['max_stdev'], 1e-12);
        $this->assertSame(3, $kel[SpectrophotometerCalculator::GRUP_TRANSMITAN]['jumlah_titik']);
    }

    public function test_titik_nonaktif_tidak_mengubah_max_stdev_lama_dan_baris_titik(): void
    {
        $sesi = $this->simpan($this->hariIni(1));
        $sebelumDisaring = $this->tabelTahap($sesi, 'sesudah_adjustment');

        $this->nonaktifkan($sesi, [279.6]);

        $sesudahDisaring = $this->tabelTahap($sesi, 'sesudah_adjustment');

        $this->assertSame($sebelumDisaring['titik'], $sesudahDisaring['titik'], 'baris titik tabel tidak disentuh');
        $this->assertSame($sebelumDisaring['max_stdev'], $sesudahDisaring['max_stdev'], '`max_stdev` lama tidak berubah');
    }

    public function test_semua_titik_nonaktif_tidak_punya_daftar(): void
    {
        $sesi = $this->simpan($this->hariIni(1));
        $this->nonaktifkan($sesi, array_column($this->titikUji(), 0));

        $this->assertNull(
            $this->tabelTahap($sesi, 'sesudah_adjustment')['max_stdev_kelompok'],
            'tanpa titik aktif tidak ada daftar, bukan tiga baris strip',
        );
        $this->assertSame([], SiapHitungSesi::dari($sesi->fresh()), 'budget juga tanpa titik');
    }

    public function test_alat_tanpa_kelompok_tidak_mendapat_baris_tambahan(): void
    {
        $profil = app(CalibrationProfileRegistry::class);

        $this->assertNull($profil->untukKode('ph_meter')->maxStdevPerKelompok([]));
        $this->assertNull($profil->untukKode('turbidimeter')->maxStdevPerKelompok([]));
    }

    public function test_tampilan_lembar_memuat_tiga_baris_max_stdev_kelompok(): void
    {
        $sesi = $this->simpan($this->hariIni(1));
        $lembar = app(PerhitunganBuilder::class)->bangun($sesi->fresh());

        $html = view('filament.perhitungan', ['perhitungan' => $lembar])->render();

        foreach (SpectrophotometerProfile::TITIK as $blok) {
            $this->assertStringContainsString('MAX STDEV '.e($blok['judul']), $html);
        }

        $this->assertStringContainsString('0,1501111', $html, 'MAX STDEV Didynium (M49) tertulis di layar');
    }
}
