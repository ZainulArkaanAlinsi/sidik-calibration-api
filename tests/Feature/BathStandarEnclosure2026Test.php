<?php

namespace Tests\Feature;

use App\Console\Commands\DrafStandarEnclosure;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanSuntingan;
use App\Models\PaketAcuanVersi;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\Enclosure\BathProfile;
use App\Services\Calibration\TabelKalibratorEnclosure;
use App\Support\JsonKanonik;
use App\Support\PenandaMetode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * Data standar enclosure 2026 (master 12 Nov 2026) sebagai DRAF paket acuan, lalu paritas Bath saat versinya aktif.
 *
 * Angka master dihitung ulang lewat Excel COM (read-only, makro mati, tidak disimpan) dengan INPUT DATA = sampel
 * jalur A `tests/Fixtures/paritas/enclosure.json` dan `INPUT DATA!E5` = 3 (Bath):
 * - Recorder (`Master Olah Data_Suhu_Enclosure_Recorder.xlsm2.xlsm`, sha256 23cfb9a9...):
 *   `'PERHITUNGAN U95%'!AC37/AC58/AC79` = 1,2933164445469496 / 1,2933164445469496 / 1,2911274611842594,
 *   CMC `AC38/AC59/AC80` = 1,2, dilaporkan `AC39/AC60/AC81` = U (cetak 1,3).
 * - Yokogawa (`Master Olah Data_Suhu_Enclosure_Yokogawa.xlsm`, sha256 900e4b4e..., `P24` = 1): U
 *   `AC38/AC64/AC90/AC116` = 1,0248 sampai 1,0259, dilaporkan 1,2 (lantai CMC).
 */
class BathStandarEnclosure2026Test extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;
    use RefreshDatabase;

    /** Master Recorder 12 Nov, E5 = Bath: U (= U95 dilaporkan) per set point. */
    private const U_MASTER_RECORDER = [1.2933164445469496, 1.2933164445469496, 1.2911274611842594];

    /** Master Yokogawa 12 Nov, E5 = Bath: U per set point; dilaporkan = lantai CMC 1,2. */
    private const U_MASTER_YOKOGAWA = [1.024774884704339, 1.0200965853416206, 1.0259328613705128, 1.0247748847043392];

    private const U95_MASTER_YOKOGAWA = 1.2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        SumberAcuan::lupakanCache();
        ParameterKeputusanMetode::lupakan();
    }

    protected function tearDown(): void
    {
        SumberAcuan::lupakanCache();
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    private function paket(): PaketAcuan
    {
        return PaketAcuan::query()->where('organization_id', 1)->where('kode_profil', 'enclosure')->firstOrFail();
    }

    /** v1 dari acuan:impor-awal, lalu draf 2026 dari perintah. */
    private function siapkanDraf(): PaketAcuanVersi
    {
        $this->artisan('acuan:impor-awal', ['profil' => 'enclosure', '--organisasi' => 1])->assertSuccessful();
        $this->artisan('acuan:draf-standar-enclosure', ['--organisasi' => 1])->assertSuccessful();

        return $this->paket()->versi()->where('status', PaketAcuanVersi::STATUS_DRAF)->sole();
    }

    /**
     * Aktifkan draf seperti hasil pengesahan Studio: v1 pensiun sampai 4 Des 2026, versi 2026 berlaku 5 Des 2026,
     * `isi_sha256` dikunci. Alur simulasi/ajukan/sahkan sendiri dijaga test alur versi acuan.
     */
    private function aktifkan(PaketAcuanVersi $draf): void
    {
        $this->paket()->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->update(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => '2026-12-04']);
        $draf->forceFill([
            'status' => PaketAcuanVersi::STATUS_AKTIF,
            'berlaku_mulai' => '2026-12-05',
            'isi_sha256' => JsonKanonik::sha256((string) $draf->isi),
        ])->save();
    }

    /**
     * Sampel jalur A workbook enclosure lewat `BathProfile::hitungPerGrup`, dalam versi data acuan yang berlaku pada
     * `$tanggal` dan pilihan saklar `$opsi`.
     *
     * @return array{versi: ?PaketAcuanVersi, titik: list<array<string, mixed>>}
     */
    private function hitungBath(string $kode, string $tanggal, string $opsi): array
    {
        $standarNama = ['yokogawa' => 'Temperature Calibrator Yokogawa CA 150 Handy Cal', 'recorder' => 'Temperature Recorder Graphtech GL840'];
        $w = self::fixtureParitas('enclosure')['sampel'][$kode];
        $res = null;
        foreach ($w['titik'][0]['budget'] as $b) {
            if ($b['komponen'] === 'resolusi_alat') {
                $res = 2 * self::nilai($b['nilai_n']);
            }
        }
        $kategori = EquipmentCategory::where('organization_id', 1)->where('nama', 'Suhu dan Kelembapan')->firstOrFail();
        $eq = Equipment::factory()->create(['organization_id' => 1, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Bath', 'nama_alat_kemampuan' => 'Bath', 'satuan' => '°C', 'resolusi' => $res]);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($eq);
        $this->assertInstanceOf(BathProfile::class, $profil);
        $standar = Standard::where('organization_id', 1)->where('nama', $standarNama[$kode])->firstOrFail();

        $titik = [];
        foreach ($w['titik'] as $i => $t) {
            $titik[] = ['titik_ke' => $i + 1, 'titik_ukur' => self::nilai($t['setpoint']), 'pembacaan' => [], 'standard' => $standar,
                'konteks' => ['tipe_sensor' => $w['tipe_sensor'],
                    'sensor_grid' => array_map(static function (array $s): array {
                        $e = ['no' => (int) self::nilai($s['no']), 'pembacaan' => $s['pembacaan_fc']['nilai']];
                        if (isset($s['kanal_input'])) {
                            $e['channel'] = (int) self::nilai($s['kanal_input']);
                        }

                        return $e;
                    }, $t['sensor']),
                    'indikator' => $t['indikator']['pembacaan']['nilai']]];
        }

        ParameterKeputusanMetode::lupakan();
        $this->pakaiPenetapan(BathProfile::KUNCI_RADIASI_PEMBEBANAN, $opsi, '2000-01-01');
        $versi = app(PenentuVersiAcuan::class)->untukProfil(1, 'enclosure', new \DateTimeImmutable($tanggal));
        $hitung = fn () => app(ParameterKeputusanMetode::class)->untukTanggal($tanggal, fn () => $profil->hitungPerGrup($titik, $eq));
        $hasil = $versi === null ? $hitung() : app(SumberAcuan::class)->denganVersi($versi, $hitung);
        $this->assertSame([], $hasil['belum_dihitung'], "{$kode} {$tanggal}: semua set point terhitung");

        return ['versi' => $versi, 'titik' => array_map(static fn (array $h): array => [
            'u95' => (float) $h['ketidakpastian_diperluas'],
            'penanda' => PenandaMetode::baca($h['type_b_components']),
            'u_baku' => collect($h['type_b_components'])->filter(static fn ($k): bool => is_array($k) && array_key_exists('u_baku', $k))->pluck('u_baku', 'sumber')->all(),
            'catatan' => collect($h['type_b_components'])->filter(static fn ($k): bool => is_array($k) && isset($k['sumber']))->pluck('keterangan', 'sumber')->all(),
        ], $hasil['hitungan'])];
    }

    public function test_perintah_membuat_draf_tanpa_mengaktifkan_dan_idempoten(): void
    {
        $draf = $this->siapkanDraf();

        $this->assertSame(PaketAcuanVersi::STATUS_DRAF, $draf->status);
        $this->assertSame(2, $draf->nomor_versi);
        $this->assertNull($draf->berlaku_mulai);
        $this->assertSame('master-2026-11-12', $draf->isiTerurai()['edisi_standar']['kode']);
        $this->assertSame(JsonKanonik::serialisasi(DrafStandarEnclosure::isiTerperiksa()), (string) $draf->isi);
        $this->assertSame(1, (int) $this->paket()->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->count());
        $this->assertNotSame($draf->id, app(PenentuVersiAcuan::class)->untukProfil(1, 'enclosure', now())?->id, 'draf tidak pernah dipilih');

        // Jejak per sel: drift recorder Type K 0,5 -> 0,4 (Drift Rec TC Type K!W50).
        $drift = PaketAcuanSuntingan::where('paket_acuan_versi_id', $draf->id)->where('lembar', 'meter')->where('kunci_baris', 'recorder/drift')->where('kolom', 'Type K')->sole();
        $this->assertSame(['0.5', '0.4'], [$drift->nilai_lama, $drift->nilai_baru]);
        $this->assertGreaterThan(1000, PaketAcuanSuntingan::where('paket_acuan_versi_id', $draf->id)->count());

        $this->artisan('acuan:draf-standar-enclosure', ['--organisasi' => 1])->assertSuccessful();
        $this->assertSame(2, $this->paket()->versi()->count(), 'jalan ulang tidak membuat draf kembar');
    }

    public function test_tanpa_paket_perintah_tidak_menulis_apa_pun(): void
    {
        $this->artisan('acuan:draf-standar-enclosure', ['--organisasi' => 1])->assertSuccessful();
        $this->assertSame(0, PaketAcuanVersi::count());
    }

    public function test_recorder_versi_2026_aktif_sama_dengan_master_12_nov_dan_sesi_lama_tidak_bergeser(): void
    {
        config(['acuan.sumber' => 'db']);
        $this->aktifkan($this->siapkanDraf());

        // Sesi 2024: versi 1, angka lama (data standar 2026 belum dipakai, alasan ragu tetap terpasang).
        $lama = $this->hitungBath('recorder', '2024-06-01', 'terbesar');
        $this->assertSame(1, $lama['versi']?->nomor_versi);
        foreach ($lama['titik'] as $t) {
            $this->assertEqualsWithDelta(1.2, $t['u95'], 1e-12);
            $this->assertContains(BathProfile::RAGU_DATA_STANDAR_2026, $t['penanda']['ragu']);
        }

        foreach (['nol_master_12nov', 'terbesar'] as $opsi) {
            $baru = $this->hitungBath('recorder', '2026-12-10', $opsi);
            $this->assertSame(2, $baru['versi']?->nomor_versi);
            $this->assertCount(3, $baru['titik']);

            foreach ($baru['titik'] as $i => $t) {
                $master = self::U_MASTER_RECORDER[$i];
                $sp = 'SP'.($i + 1);

                // Komponen yang diubah data standar 2026 = sel master persis (Z23/Z24/Z26/Z27, blok SP2 +21, SP3 +42).
                $this->assertSame(0.315, $t['u_baku']['ketidakpastian_kalibrator'], "{$sp} U95 kalibrator/2 = Z23 (FC!O37 0,63)");
                $this->assertSame(0.42, $t['u_baku']['ketidakpastian_sensor'], "{$sp} U95 sensor/2 = Z24 (FC!N37 0,84)");
                $this->assertSame(0.23121387283236997, $t['u_baku']['drift_kalibrator'], "{$sp} drift 0,4/1,73 = Z26");
                $this->assertSame(0.31791907514450868, $t['u_baku']['drift_sensor'], "{$sp} drift sensor 0,55/1,73 = Z27");

                // Sisa selisih U hanya dua penyimpangan yang sudah tercatat di jejak: pengulangan standar ÷√3 (butir
                // A-1; master Z29 = N29/SQRT(√3) = 0,0152) dan k t-Student eksak (pertanyaan lab enclosure #6). Dengan
                // pembagi master, U jejak = 1,29332 (master 1,29332, selisih k ~5e-6).
                // SP3: master AG75 = SUM(AG65:AG74) tanpa AG67:AG69 (v_eff 914 lawan 401 di SP1, komponen identik;
                // docs/pertanyaan-lab-enclosure.md #5b). Sistem menghitung SP3 seperti SP1, jadi pembandingnya U SP1.
                $acuan = $i === 2 ? self::U_MASTER_RECORDER[0] : $master;
                $this->assertGreaterThanOrEqual($master, $t['penanda']['angka']['u_hitung_nol_master_12nov'] + 2e-4, "{$sp} tidak di bawah master lebih dari selisih A-1");
                $this->assertEqualsWithDelta($acuan, $t['penanda']['angka']['u_hitung_nol_master_12nov'], 2e-4, "{$sp} U aturan nol ~ master");
                if ($opsi === 'nol_master_12nov') {
                    // Catatan jejak versi yang dipakai (aturan nol): U bila pembagi master ÷√(√3) dipakai.
                    $this->assertStringContainsString('U29=N29/SQRT(Q29)', $t['catatan']['pembagi_pengulangan_sqrtsqrt3']);
                    $this->assertSame(1, preg_match('/U95 hitung jadi (\d\.\d+)/', $t['catatan']['pembagi_pengulangan_sqrtsqrt3'], $m));
                    $this->assertEqualsWithDelta($acuan, (float) $m[1], 1e-5, "{$sp} U dengan pembagi master = master");
                }
                if ($opsi === 'terbesar') {
                    $this->assertGreaterThanOrEqual($master, $t['u95'], "{$sp} bawaan terbesar >= master");
                }
                $this->assertSame('1.3', number_format($t['u95'], 1, '.', ''), 'cetak 1 desimal = master');
                $this->assertNotContains(BathProfile::RAGU_DATA_STANDAR_2026, $t['penanda']['ragu']);
            }
        }
    }

    public function test_yokogawa_versi_2026_aktif_tidak_di_bawah_master_12_nov(): void
    {
        config(['acuan.sumber' => 'db']);
        $this->aktifkan($this->siapkanDraf());

        $nol = $this->hitungBath('yokogawa', '2026-12-10', 'nol_master_12nov');
        $terbesar = $this->hitungBath('yokogawa', '2026-12-10', 'terbesar');
        $this->assertCount(count(self::U_MASTER_YOKOGAWA), $terbesar['titik']);

        foreach ($terbesar['titik'] as $i => $t) {
            $this->assertGreaterThanOrEqual(self::U95_MASTER_YOKOGAWA - 1e-12, $t['u95'], 'SP'.($i + 1).' >= master');
            $this->assertGreaterThanOrEqual(self::U95_MASTER_YOKOGAWA - 1e-12, $nol['titik'][$i]['u95']);
            $this->assertNotContains(BathProfile::RAGU_DATA_STANDAR_2026, $t['penanda']['ragu']);
        }
    }

    public function test_berkas_json_lama_tidak_punya_edisi_sehingga_ragu_tetap(): void
    {
        $this->assertNull((new TabelKalibratorEnclosure)->edisiStandar());
    }
}
