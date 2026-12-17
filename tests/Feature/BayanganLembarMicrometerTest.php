<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\FormulaVersion;
use App\Models\Organization;
use App\Models\PaketAcuanVersi;
use App\Models\UncertaintyCalculation;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\TabelStandarMicrometer;
use App\Services\LembarHitung\BayanganLembar;
use App\Services\LembarHitung\LembarResmi;
use App\Services\LembarHitung\SelarasAcuanLembar;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Support\JsonKanonik;
use App\Support\MicrometerMentah;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * Lembar Hitung Micrometer fase BAYANGAN. Workbooknya SINTETIS: tata letak sel
 * sama dengan pengikat, rumusnya ditulis ulang ringkas di bawah — bukan salinan
 * master lab.
 */
class BayanganLembarMicrometerTest extends TestCase
{
    use MasukSebagaiAkunStudio;
    use RefreshDatabase;
    use WorkbookUji;

    private Organization $lab;

    private CalibrationSession $sesi;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        SumberModelHitung::lupakan();
        $this->siapkanFolderUji();
        $this->seed(DatabaseSeeder::class);

        $this->lab = Organization::findOrFail(Equipment::where('serial_number', 'ZQ-100')->firstOrFail()->organization_id);
        // Sesi contoh seeder dibuang: gerbang aktivasi mengadu SEMUA sesi lab.
        CalibrationSession::whereHas('rawMeasurements', fn ($r) => $r->where('peran_sensor', MicrometerMentah::PERAN_PEMBACAAN))->get()->each->delete();
        $this->sesi = $this->kirim();
    }

    /** @param  list<float>|null  $praEvaluasi */
    private function kirim(?array $praEvaluasi = null, string $tanggal = '2025-05-02'): CalibrationSession
    {
        $alat = Equipment::where('serial_number', 'ZQ-100')->firstOrFail();
        $teknisi = User::where('role', User::ROLE_TEKNISI)->where('status', User::STATUS_AKTIF)->firstOrFail();
        $id = $this->actingAs($teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'input_method' => 'manual',
            'tanggal_kalibrasi' => $tanggal,
            'suhu_awal' => 20.5, 'suhu_akhir' => 20.6,
            'kelembaban_awal' => 41, 'kelembaban_akhir' => 40,
            'measurements' => [
                ['titik_ukur' => 25.0, 'pembacaan' => [25.001, 25.0, 25.001, 25.0, 25.001]],
                ['titik_ukur' => 27.5, 'pembacaan' => [27.502, 27.501, 27.502, 27.501, 27.502]],
                ['titik_ukur' => 31.0, 'pembacaan' => [31.003, 31.002, 31.003, 31.002, 31.003]],
            ],
            'spesifikasi_alat' => [
                'rentang_ukur' => '25-50', 'kapasitas' => '50', 'resolusi' => '0.001',
                MicrometerMentah::KUNCI_SESI => [
                    'satuan' => 'mm', 'kapasitas_mm' => 50.0, 'resolusi_mm' => 0.001,
                    'pra_evaluasi' => $praEvaluasi ?? [50.0, 50.0, 50.0, 49.999, 50.0, 50.0, 50.0, 50.001, 50.0, 50.0],
                ],
            ],
        ])->assertSuccessful()->json('data.id');

        return CalibrationSession::findOrFail($id);
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    public function test_sama_dengan_profil_php_tanpa_menulis_apa_pun(): void
    {
        $this->impor();
        $sebelum = $this->potret();

        $laporan = $this->laporan();

        $this->assertSame([], $laporan['selisih']);
        $this->assertSame('lolos', $laporan['status']);
        $this->assertSame(3, $laporan['titik_dibandingkan']);
        $this->assertSame($sebelum, $this->potret());
    }

    public function test_panjang_sensitivitas_f61_ditandai_tercatat(): void
    {
        // Keping pertama titik terakhir (titik 3).
        $this->impor(ubah: ['PERHITUNGAN!F61' => '=F37']);

        $laporan = $this->laporan();

        $this->assertSame('lolos', $laporan['status'], json_encode($laporan));
        $this->assertSame([BayanganLembar::PANJANG_F61], $laporan['penyimpangan_tercatat']);
        $this->assertContains('budget.suhu_ruang.ci', array_column($laporan['selisih'], 'kolom'));
    }

    public function test_lantai_cmc_cek_range_ditandai_tercatat(): void
    {
        $this->impor();
        $spek = $this->sesi->spesifikasi_alat;
        $spek[MicrometerMentah::KUNCI_SESI]['kapasitas_mm'] = 635.0;
        $this->sesi->forceFill(['spesifikasi_alat' => $spek])->save();

        $laporan = $this->laporan();

        $this->assertSame('lolos', $laporan['status'], json_encode($laporan));
        $this->assertSame([BayanganLembar::LANTAI_CMC], $laporan['penyimpangan_tercatat']);
        $this->assertContains('keputusan_terbit', array_column($laporan['selisih'], 'kolom'));
    }

    public function test_f61_yang_bukan_keping_pertama_titik_terakhir_tidak_dimaafkan(): void
    {
        $this->impor(ubah: ['PERHITUNGAN!F61' => '=F31']);

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertSame([], $laporan['penyimpangan_tercatat']);
    }

    public function test_lantai_cmc_hanya_untuk_teks_cek_range(): void
    {
        $this->impor(ubah: ['PERHITUNGAN U95%!X18' => '="pilih satuan"']);
        $spek = $this->sesi->spesifikasi_alat;
        $spek[MicrometerMentah::KUNCI_SESI]['kapasitas_mm'] = 635.0;
        $this->sesi->forceFill(['spesifikasi_alat' => $spek])->save();

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertNotContains(BayanganLembar::LANTAI_CMC, $laporan['penyimpangan_tercatat']);
    }

    public function test_nilai_galat_excel_di_keluaran_gagal(): void
    {
        $this->impor(ubah: ['PERHITUNGAN!AD31' => '=1/0']);

        $laporan = $this->laporan();

        $this->assertSame('sel_galat', $laporan['kode']);
        $this->assertStringContainsString('#DIV/0!', $laporan['alasan']);
    }

    public function test_keluaran_dari_cache_nama_hilang_gagal(): void
    {
        // X15 bergantung pada rumus bernama-hilang yang punya nilai cache.
        $this->impor(ubah: ['PERHITUNGAN U95%!Z1' => '=NamaHilang', 'PERHITUNGAN U95%!X15' => '=Z1'], cache: true);

        $laporan = $this->laporan();

        $this->assertSame('sel_galat', $laporan['kode'], json_encode($laporan));
        $this->assertStringContainsString('cache Excel', $laporan['alasan']);
    }

    public function test_titik_kosong_di_kedua_sisi_tidak_hilang_diam_diam(): void
    {
        $this->impor();
        $this->sesi->rawMeasurements()->where('titik_ke', 2)->where('peran_sensor', MicrometerMentah::PERAN_PEMBACAAN)->delete();

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertContains(
            ['titik_ke' => 2, 'kolom' => 'titik', 'php' => 'tidak dihitung', 'lembar' => 'tidak dihitung', 'jenis' => 'titik', 'status' => 'beda', 'penyimpangan' => null],
            $laporan['selisih'],
        );
    }

    public function test_drift_umur_negatif_tercatat_bukan_gagal(): void
    {
        $this->impor();
        $this->sesi->forceFill(['tanggal_kalibrasi' => '2023-05-02'])->save();

        $laporan = $this->laporan();

        $this->assertSame('lolos', $laporan['status'], json_encode($laporan));
        $this->assertSame([BayanganLembar::UMUR_DRIFT], $laporan['penyimpangan_tercatat']);
        $this->assertContains('budget.drift_standar.u_baku', array_column($laporan['selisih'], 'kolom'));
    }

    public function test_umur_negatif_tidak_memaafkan_selisih_lain(): void
    {
        $this->impor(ubah: ['PERHITUNGAN!AD31' => '=AB31-N31+0.001']);
        $this->sesi->forceFill(['tanggal_kalibrasi' => '2023-05-02'])->save();

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertSame(['koreksi'], array_column(array_filter($laporan['selisih'], fn (array $s): bool => $s['status'] === 'beda'), 'kolom'));
    }

    public function test_umur_negatif_tidak_memaafkan_keluaran_bukan_angka(): void
    {
        $this->impor(ubah: ['PERHITUNGAN!AD31' => 'x']);
        $this->sesi->forceFill(['tanggal_kalibrasi' => '2023-05-02'])->save();

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertSame(['koreksi'], array_column(array_filter($laporan['selisih'], fn (array $s): bool => $s['status'] === 'beda'), 'kolom'));
    }

    public function test_drift_lembar_yang_bukan_umur_negatif_tidak_dimaafkan(): void
    {
        // Lembar memakai drift dua kali lipat: bukan umur negatif saja.
        $this->impor(ubah: ['PERHITUNGAN U95%!K10' => '=2*(0.02+0.00025*PERHITUNGAN!L21)*((DATABASE!X11-DATABASE!W13)/365)']);
        $this->sesi->forceFill(['tanggal_kalibrasi' => '2023-05-02'])->save();

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertNotContains(BayanganLembar::UMUR_DRIFT, $laporan['penyimpangan_tercatat']);
    }

    public function test_drift_beda_pada_sesi_sesudah_sertifikat_tetap_gagal(): void
    {
        $this->impor(ubah: ['PERHITUNGAN U95%!K10' => '=-0.05']);

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertNotContains(BayanganLembar::UMUR_DRIFT, $laporan['penyimpangan_tercatat']);
    }

    public function test_selisih_lain_gagal(): void
    {
        $this->impor(ubah: ['PERHITUNGAN!AD31' => '=AB31-N31+0.001']);

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertSame([['titik_ke' => 1, 'kolom' => 'koreksi', 'status' => 'beda']], array_map(
            static fn (array $s): array => ['titik_ke' => $s['titik_ke'], 'kolom' => $s['kolom'], 'status' => $s['status']],
            $laporan['selisih'],
        ));
    }

    public function test_sel_galat_gagal_dengan_alasan_bukan_memakai_cache(): void
    {
        $this->impor(ubah: ['PERHITUNGAN U95%!X15' => '=WEBSERVICE("x")']);

        $laporan = $this->laporan();

        $this->assertSame('gagal', $laporan['status']);
        $this->assertSame('sel_galat', $laporan['kode']);
        $this->assertStringContainsString('X15', $laporan['alasan']);
    }

    public function test_sel_masukan_berumus_tidak_ditimpa(): void
    {
        $this->impor(ubah: ['INPUT DATA!F15' => '=25*2']);

        $this->assertSame('sel_masukan_berumus', $this->laporan()['kode']);
    }

    public function test_workbook_varian_lain_atau_lab_lain_tidak_dipakai(): void
    {
        $this->impor(nama: 'Master Olah Data Micrometer 0-25mm.xlsx');
        $this->assertSame('workbook_tidak_ada', $this->laporan()['kode']);

        SumberModelHitung::lupakan();
        $this->impor(lab: Organization::factory()->create());
        $this->assertSame('workbook_tidak_ada', $this->laporan()['kode']);
        $this->assertSame(2, WorkbookMaster::query()->count());
    }

    public function test_rute_hanya_super_admin_lab_pemilik_sesi(): void
    {
        $this->impor();
        $uri = "/api/studio/bayangan-lembar/{$this->sesi->id}";
        $milik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa1@uji.test');
        $asing = $this->akunLab(Organization::factory()->create(), User::ROLE_SUPER_ADMIN, 'sa2@uji.test');
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'adm@uji.test');
        $sebelum = $this->potret();

        $this->studio($asing, 'GET', $uri)->assertNotFound();
        $this->studio($admin, 'GET', $uri)->assertForbidden();
        $this->studio($milik, 'GET', $uri)->assertOk()->assertJsonPath('data.status', 'lolos');
        $this->assertSame($sebelum, $this->potret());
    }

    public function test_perintah_artisan(): void
    {
        $this->impor();

        $this->assertSame(0, Artisan::call('studio:bayangan-lembar', ['kode_profil' => 'micrometer', '--sesi' => [(string) $this->sesi->id]]));
        $this->assertStringContainsString('lolos', Artisan::output());
    }

    public function test_aktivasi_dry_run_tidak_menulis_versi(): void
    {
        $this->impor();
        $sebelum = FormulaVersion::query()->count();

        $this->assertSame(0, $this->aktifkan(jalankan: false), Artisan::output());
        $this->assertSame($sebelum, FormulaVersion::query()->count());
    }

    public function test_aktivasi_ditolak_bila_gerbang_paritas_gagal(): void
    {
        $this->impor(ubah: ['PERHITUNGAN!AD31' => '=AB31-N31+0.001']);

        $this->assertSame(1, $this->aktifkan(), Artisan::output());
        $this->assertSame(0, FormulaVersion::query()->where('sumber', FormulaVersion::SUMBER_DATABASE)->count());
    }

    public function test_sesi_baru_dihitung_lembar_dan_distempel_versinya(): void
    {
        $this->impor();
        $this->assertSame(0, $this->aktifkan(), Artisan::output());

        $baris = $this->kirim()->uncertaintyCalculations()->orderBy('titik_ke')->get();
        $versi = FormulaVersion::query()->where('sumber', FormulaVersion::SUMBER_DATABASE)->firstOrFail();

        $this->assertCount(3, $baris);
        $this->assertSame([$versi->id], $baris->pluck('formula_version_id')->unique()->values()->all());
        $jejak = collect($baris->first()->type_b_components)->firstWhere('sumber', LembarResmi::MESIN);
        $this->assertNotNull($jejak);
        $this->assertFalse($jejak['agregasi_beda_dari_gum']);
        // Sama dengan angka PHP sesi pertama (input identik).
        $lama = $this->sesi->uncertaintyCalculations()->orderBy('titik_ke')->get();
        foreach (['titik_ukur', 'koreksi', 'ketidakpastian_diperluas'] as $kolom) {
            $this->assertSame($lama->pluck($kolom)->all(), $baris->pluck($kolom)->all(), $kolom);
        }
    }

    public function test_pra_evaluasi_identik_terbit_hanya_lewat_lembar(): void
    {
        $this->impor();
        $identik = array_fill(0, 10, 50.0);
        $this->assertCount(0, $this->kirim($identik)->uncertaintyCalculations);

        $this->assertSame(0, $this->aktifkan(), Artisan::output());
        $sesi = $this->kirim($identik);

        $this->assertCount(3, $sesi->uncertaintyCalculations);
        $this->assertContains('lembar_pra_evaluasi_identik', array_column(
            app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->peringatanSesi($sesi),
            'kode',
        ));
    }

    public function test_workbook_berubah_sesudah_disahkan_tidak_dihitung(): void
    {
        $this->impor();
        $this->assertSame(0, $this->aktifkan(), Artisan::output());
        $versi = FormulaVersion::query()->where('sumber', FormulaVersion::SUMBER_DATABASE)->firstOrFail();
        $ekspresi = $versi->ekspresi;
        $ekspresi['workbook']['B']['sha256'] = str_repeat('0', 64);
        DB::table('formula_versions')->where('id', $versi->id)->update(['ekspresi' => json_encode($ekspresi)]);

        $this->assertCount(0, $this->kirim()->uncertaintyCalculations);
    }

    public function test_sesi_sebelum_tanggal_mulai_tetap_profil_php(): void
    {
        $this->impor();
        $this->assertSame(0, $this->aktifkan(), Artisan::output());

        $sesi = $this->kirim(tanggal: '2024-12-01');
        $jejak = $sesi->uncertaintyCalculations->first()->type_b_components;

        $this->assertNull(collect($jejak)->firstWhere('sumber', LembarResmi::MESIN));
    }

    /**
     * Sumber `db`: impor versi 1 data acuan lab ini dari berkas JSON. `$sunting` (bila ada) mengubah isinya jadi
     * versi 2 yang berlaku untuk sesi uji (2025-05-02).
     *
     * @param  (\Closure(array<string, mixed>): array<string, mixed>)|null  $sunting
     */
    private function acuanDb(?\Closure $sunting = null): void
    {
        SumberAcuan::lupakanCache();
        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer', '--organisasi' => $this->lab->id])->assertSuccessful();
        $v1 = PaketAcuanVersi::query()->where('organization_id', $this->lab->id)->sole();

        if ($sunting !== null) {
            $kanonik = JsonKanonik::serialisasi($sunting($v1->isiTerurai()));
            $v1->update(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => $v1->berlaku_mulai]);
            PaketAcuanVersi::create([
                'paket_acuan_id' => $v1->paket_acuan_id, 'organization_id' => $v1->organization_id,
                'jenis' => PaketAcuanVersi::JENIS_DATA, 'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_AKTIF,
                'isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik), 'skema_versi' => $v1->skema_versi,
                'dasar_versi_id' => $v1->id, 'berlaku_mulai' => '2025-05-02',
            ]);
        }

        config(['acuan.sumber' => 'db']);
    }

    /** @return list<string> */
    private function sumberJejak(CalibrationSession $sesi): array
    {
        return array_column($sesi->uncertaintyCalculations->first()->type_b_components, 'sumber');
    }

    public function test_db_tabel_sama_dengan_workbook_paritas_lolos_dan_lembar_dipakai(): void
    {
        $this->impor();
        $this->acuanDb();

        $laporan = $this->laporan();

        $this->assertSame('lolos', $laporan['status'], json_encode($laporan));
        $this->assertSame([], $laporan['selisih']);
        $this->assertSame(3, $laporan['titik_dibandingkan']);
        $this->assertArrayNotHasKey('fallback_php', $laporan);
        $this->assertSame(0, $this->aktifkan(), Artisan::output());

        $baru = $this->kirim();

        $this->assertContains(LembarResmi::MESIN, $this->sumberJejak($baru));
        $this->assertNotContains('lembar_hitung_dilewati', $this->sumberJejak($baru));
        $this->assertNotNull($baru->uncertaintyCalculations->first()->paket_acuan_versi_id);
    }

    public function test_db_balok_disunting_lembar_dilewati_hasil_ikut_db_dan_tercatat(): void
    {
        $this->impor();
        $this->acuanDb(function (array $isi): array {
            $isi['balok_ukur']['19.0'] = 19.00211;

            return $isi;
        });

        $laporan = $this->laporan();

        $this->assertSame('lolos', $laporan['status']);
        $this->assertTrue($laporan['fallback_php']);
        $this->assertSame([BayanganLembar::ACUAN_BEDA_WORKBOOK], $laporan['penyimpangan_tercatat']);
        $this->assertStringContainsString('balok 19', implode(' ', $laporan['selisih_acuan']));
        // Semua sesi memakai PHP: tidak ada yang diadu, jadi gerbang menolak (paritas kosong).
        $kode = $this->aktifkan();
        $keluaran = Artisan::output();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('Tidak ada sesi yang bisa diadu', $keluaran);
        $this->assertSame(0, $this->jumlahVersiLembar());

        $this->assertStringContainsString('Sesi diadu lembar-vs-PHP: 0', $keluaran);
    }

    public function test_db_campuran_satu_diadu_satu_dilewati_aktivasi_lolos_dan_jejak_tercatat(): void
    {
        $this->impor();
        // Sesi kedua bertanggal sebelum versi 2 berlaku: tetap versi 1 (= workbook), jadi benar-benar diadu.
        $awal = $this->kirim(tanggal: '2025-04-01');
        $lama = $this->sesi->uncertaintyCalculations()->orderBy('titik_ke')->pluck('koreksi')->all();
        $this->acuanDb(function (array $isi): array {
            $isi['balok_ukur']['19.0'] = 19.00211;

            return $isi;
        });
        $this->assertArrayNotHasKey('fallback_php', app(BayanganLembar::class)->laporan($awal->fresh(['equipment', 'rawMeasurements.standard']), 60.0));

        $kode = $this->aktifkan();
        $keluaran = Artisan::output();

        $this->assertSame(0, $kode, $keluaran);
        $this->assertStringContainsString('Sesi diadu lembar-vs-PHP: 1', $keluaran);
        $this->assertStringContainsString('memakai PHP karena data acuan beda dari workbook: 1', $keluaran);

        $baru = $this->kirim();
        $jejak = collect($baru->uncertaintyCalculations->first()->type_b_components)->firstWhere('sumber', 'lembar_hitung_dilewati');

        $this->assertNotContains(LembarResmi::MESIN, $this->sumberJejak($baru));
        $this->assertNotNull($jejak);
        $this->assertStringContainsString('balok 19', implode(' ', $jejak['selisih']));
        $this->assertNotSame($lama, $baru->uncertaintyCalculations()->orderBy('titik_ke')->pluck('koreksi')->all());
    }

    public function test_db_tanpa_versi_dalam_lingkup_dianggap_beda_bukan_selaras(): void
    {
        $this->impor();
        config(['acuan.sumber' => 'db']);

        $selisih = app(SelarasAcuanLembar::class)->periksa([]);

        $this->assertNotSame([], $selisih);
        $this->assertStringContainsString('tidak ada versi data acuan', $selisih[0]);
        $this->assertTrue(app(BayanganLembar::class)->laporan($this->sesi->fresh(['equipment', 'rawMeasurements.standard']), 60.0)['fallback_php']);
    }

    public function test_db_tabel_workbook_beda_dari_db_dilewati(): void
    {
        // DB = JSON, tetapi workbook master memuat nilai terkoreksi lain untuk satu keping.
        $this->impor(ubah: ['Standar_GB!R5' => 9.12345]);
        $this->acuanDb();

        $laporan = $this->laporan();

        $this->assertTrue($laporan['fallback_php']);
        $this->assertNotEmpty($laporan['selisih_acuan']);
    }

    public function test_db_bagian_lain_disunting_tangga_u_balok_dilewati(): void
    {
        $this->impor();
        $this->acuanDb(function (array $isi): array {
            $isi['ketidakpastian_balok_um']['aturan'][0]['u'] = 0.5;

            return $isi;
        });

        $laporan = $this->laporan();

        $this->assertTrue($laporan['fallback_php']);
        $this->assertStringContainsString('ketidakpastian_balok_um', implode(' ', $laporan['selisih_acuan']));
    }

    public function test_sumber_json_tidak_memeriksa_tabel_workbook(): void
    {
        $this->impor(ubah: ['Standar_GB!R5' => 9.12345]);

        $this->assertArrayNotHasKey('fallback_php', $this->laporan());
    }

    public function test_gerbang_tanpa_sesi_ditolak_juga_di_mode_db(): void
    {
        $this->impor();
        $this->acuanDb();
        $this->sesi->delete();

        $kode = $this->aktifkan();
        $keluaran = Artisan::output();
        $this->assertSame(1, $kode, $keluaran);
        $this->assertStringContainsString('belum punya sesi Micrometer', $keluaran);
    }

    private function lengkapiVarian(): void
    {
        foreach (['0-25mm' => 'A', '50-75mm' => 'C', '75-100mm' => 'D'] as $rentang => $tanda) {
            $this->impor(nama: "Master Olah Data Micrometer {$rentang}.xlsx", ubah: ['PERHITUNGAN!ZZ1' => $tanda]);
        }
    }

    private function jumlahVersiLembar(): int
    {
        return FormulaVersion::query()->where('sumber', FormulaVersion::SUMBER_DATABASE)->count();
    }

    public function test_rute_aktifkan_dry_run_tidak_menulis_dan_melapor_per_varian_dan_sesi(): void
    {
        $this->impor();
        $this->lengkapiVarian();
        $sa = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa-akt@uji.test');
        $sebelum = FormulaVersion::query()->count();

        $r = $this->studio($sa, 'POST', '/api/studio/aktifkan-lembar');

        $r->assertOk()->assertJsonPath('data.dry_run', true)->assertJsonPath('data.ditulis', false)
            ->assertJsonPath('data.lolos', true)->assertJsonCount(4, 'data.varian')
            ->assertJsonPath('data.sesi.0.sesi_id', $this->sesi->id)->assertJsonPath('data.sesi.0.lolos', true);
        $this->assertSame($sebelum, FormulaVersion::query()->count());
    }

    public function test_rute_aktifkan_jalankan_menulis_sekali_dan_kedua_ditolak_bersih(): void
    {
        $this->impor();
        $this->lengkapiVarian();
        $sa = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa-akt2@uji.test');

        $this->studio($sa, 'POST', '/api/studio/aktifkan-lembar', ['jalankan' => true])
            ->assertOk()->assertJsonPath('data.ditulis', true)->assertJsonPath('data.versi.dibuat_oleh', $sa->id);
        $this->assertSame(1, $this->jumlahVersiLembar());
        $this->assertSame($sa->id, (int) FormulaVersion::query()->where('sumber', FormulaVersion::SUMBER_DATABASE)->value('created_by'));

        $this->studio($sa, 'POST', '/api/studio/aktifkan-lembar', ['jalankan' => true])
            ->assertStatus(409)->assertJsonPath('data.kode', 'sudah_aktif')->assertJsonPath('data.ditulis', false);
        $this->assertSame(1, $this->jumlahVersiLembar());
    }

    public function test_rute_aktifkan_hanya_super_admin_dan_hanya_lab_sendiri(): void
    {
        $this->impor();
        $this->lengkapiVarian();
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'adm-akt@uji.test');
        $asing = $this->akunLab(Organization::factory()->create(), User::ROLE_SUPER_ADMIN, 'sa-asing@uji.test');

        $this->studio($admin, 'POST', '/api/studio/aktifkan-lembar', ['jalankan' => true])->assertForbidden();
        // Lab lain tidak bisa menyentuh lab ini: yang diadu hanya lab pemanggil (tanpa master/sesi = ditolak).
        $this->studio($asing, 'POST', '/api/studio/aktifkan-lembar', ['jalankan' => true])
            ->assertStatus(422)->assertJsonPath('data.kode', 'master_kurang');
        $this->assertSame(0, $this->jumlahVersiLembar());
    }

    public function test_rute_aktifkan_gerbang_paritas_gagal_memblokir_jalankan(): void
    {
        $this->impor(ubah: ['PERHITUNGAN!AD31' => '=AB31-N31+0.001']);
        $this->lengkapiVarian();
        $sa = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa-akt3@uji.test');

        $this->studio($sa, 'POST', '/api/studio/aktifkan-lembar')
            ->assertOk()->assertJsonPath('data.lolos', false)->assertJsonPath('data.kode', 'paritas_gagal');
        $this->studio($sa, 'POST', '/api/studio/aktifkan-lembar', ['jalankan' => true])
            ->assertStatus(422)->assertJsonPath('data.kode', 'paritas_gagal');
        $this->assertSame(0, $this->jumlahVersiLembar());
    }

    private function aktifkan(bool $jalankan = true, string $peran = User::ROLE_SUPER_ADMIN, bool $matikan = false, bool $lengkapi = true): int
    {
        // Gerbang menuntut keempat varian; varian B sudah diimpor test-nya.
        if ($lengkapi) {
            foreach (['0-25mm' => 'A', '50-75mm' => 'C', '75-100mm' => 'D'] as $rentang => $tanda) {
                $this->impor(nama: "Master Olah Data Micrometer {$rentang}.xlsx", ubah: ['PERHITUNGAN!ZZ1' => $tanda]);
            }
        }

        $oleh = $this->akunLab($this->lab, $peran, 'aktif'.uniqid().'@uji.test');
        // --mulai tidak boleh lampau.
        $this->travelTo('2025-01-01');
        $kode = Artisan::call('studio:aktifkan-lembar', [
            'kode_profil' => 'micrometer',
            '--organisasi' => (string) $this->lab->id,
            '--oleh' => (string) $oleh->id,
            '--mulai' => '2025-01-01',
            '--matikan' => $matikan,
            '--jalankan' => $jalankan,
        ]);
        $this->travelBack();

        return $kode;
    }

    public function test_aktivasi_ditolak_bila_bukan_super_admin_atau_master_kurang(): void
    {
        $this->impor();

        $this->assertSame(1, $this->aktifkan(peran: User::ROLE_ADMIN), Artisan::output());
        $this->assertSame(0, FormulaVersion::query()->where('sumber', FormulaVersion::SUMBER_DATABASE)->count());
    }

    public function test_aktivasi_ditolak_bila_varian_tanpa_master(): void
    {
        $this->impor();

        $this->assertSame(1, $this->aktifkan(lengkapi: false));
        $this->assertStringContainsString('A, C, D', Artisan::output());
    }

    public function test_matikan_di_hari_yang_sama_kembali_ke_php(): void
    {
        $this->impor();
        $this->assertSame(0, $this->aktifkan(), Artisan::output());
        $this->assertSame(0, $this->aktifkan(matikan: true, lengkapi: false), Artisan::output());

        $jejak = $this->kirim()->uncertaintyCalculations->first()->type_b_components;

        $this->assertNull(collect($jejak)->firstWhere('sumber', LembarResmi::MESIN));
    }

    public function test_bayangan_sesudah_aktif_tetap_diadu_ke_php(): void
    {
        $this->impor();
        $this->assertSame(0, $this->aktifkan(), Artisan::output());
        // Versi disahkan dengan sidik lain: jalur resmi menolak, bayangan tetap bisa membandingkan.
        DB::table('formula_versions')->where('sumber', FormulaVersion::SUMBER_DATABASE)->update(['ekspresi' => json_encode(['mesin' => LembarResmi::MESIN])]);

        $this->assertSame('lolos', $this->laporan()['status']);
    }

    /** @return array<string, mixed> */
    private function laporan(): array
    {
        return app(BayanganLembar::class)->laporan(
            CalibrationSession::with(['equipment', 'rawMeasurements.standard'])->findOrFail($this->sesi->id),
            60.0,
        );
    }

    /** Potret tabel yang tidak boleh tersentuh. */
    private function potret(): string
    {
        return json_encode([
            UncertaintyCalculation::query()->orderBy('id')->get()->toArray(),
            DB::table('calibration_sessions')->orderBy('id')->get(),
            DB::table('raw_measurements')->orderBy('id')->get(),
        ]);
    }

    /** @param  array<string, string>  $ubah */
    private function impor(string $nama = 'Master Olah Data Micrometer 25-50mm.xlsx', ?Organization $lab = null, array $ubah = [], bool $cache = false): void
    {
        $lab ??= $this->lab;

        $kode = Artisan::call('studio:impor-workbook', [
            '--xlsm' => [$this->buatMaster($nama, $lab->id, $ubah, $cache)],
            '--organisasi' => (string) $lab->id,
            '--oleh' => $this->olehLab($lab),
        ]);
        $this->assertSame(0, $kode, Artisan::output());
    }

    /** @param  array<string, string>  $ubah */
    private function buatMaster(string $nama, int $tanda, array $ubah, bool $cache): string
    {
        $tabel = new TabelStandarMicrometer;
        $k = $tabel->konstanta();
        $sel = [
            'INPUT DATA' => [
                'A1' => "sintetis lab {$tanda}", 'D29' => 'Nominal Balok Ukur (mm)',
                'Y13' => '=IF(H14=1,"mm",IF(H14=2,"inch","µm"))', 'H15' => '=Y13',
                // Data sesi contoh yang wajib tertimpa.
                'F15' => 25, 'I29' => 75, 'D40' => '=Standar_GB!Q1', 'G46' => 99, 'G47' => 99, 'D52' => 6,
            ],
            'DATABASE' => ['X11' => '=NOW()', 'W13' => 45315, 'T23' => 1, 'T24' => 25.4, 'T25' => 0.001],
            'Standar_GB' => [],
            'PERHITUNGAN' => [
                'C22' => 'Nominal Balok Ukur (mm)', 'C29' => 'Nominal Balok Ukur', 'H29' => 'Total Nominal', 'AD29' => 'Koreksi',
                'F8' => "='INPUT DATA'!Y13",
                'G8' => "='INPUT DATA'!F15*VLOOKUP(F8,{$this->faktorSel()},2,0)",
                'G9' => "='INPUT DATA'!F16*VLOOKUP(F8,{$this->faktorSel()},2,0)",
                'L21' => '=G8',
                'G14' => "=AVERAGE('INPUT DATA'!F21,'INPUT DATA'!G21)",
                'Q31' => '=G14-20',
                'F61' => '=MAX(H31:H60)',
                'N25' => '=STDEV(C25:L25)',
                'O25' => '=SQRT(SUMSQ(H23:M23))',
            ],
            'PERHITUNGAN U95%' => [],
        ];

        foreach (['mm' => 1, 'inch' => 25.4, 'µm' => 0.001] as $satuan => $faktor) {
            $baris = ['mm' => 1, 'inch' => 2, 'µm' => 3][$satuan];
            $sel['DATABASE']['A'.$baris] = $satuan;
            $sel['DATABASE']['B'.$baris] = $faktor;
        }

        $i = 1;

        foreach ($tabel->balokUkur() as $nominal => $nilai) {
            $sel['Standar_GB']['Q'.$i] = (float) $nominal;
            $sel['Standar_GB']['R'.$i] = $nilai;
            $i++;
        }

        foreach (['D', 'E', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'] as $n => $kolom) {
            $tujuan = chr(ord('C') + $n);
            $sel['PERHITUNGAN']["{$tujuan}25"] = "=IF('INPUT DATA'!{$kolom}31=\"\",\"\",'INPUT DATA'!{$kolom}31*VLOOKUP(\$F\$8,{$this->faktorSel()},2,0))";
        }

        foreach (['I' => 'H', 'J' => 'I', 'K' => 'J', 'L' => 'K', 'M' => 'L', 'N' => 'M'] as $asal => $tujuan) {
            $sel['PERHITUNGAN']["{$tujuan}22"] = "=IF('INPUT DATA'!{$asal}29=\"\",\"\",'INPUT DATA'!{$asal}29)";
            $sel['PERHITUNGAN']["{$tujuan}23"] = "=IF({$tujuan}22=\"\",0,IF({$tujuan}22<=10,0.12,IF({$tujuan}22<=21,0.14,IF({$tujuan}22<=50,0.25,IF({$tujuan}22<=100,0.26,0)))))";
        }

        for ($n = 0; $n < 11; $n++) {
            $r = 31 + 3 * $n;

            for ($j = 0; $j < 3; $j++) {
                $masuk = 37 + 3 * $n + $j;
                $p = $r + $j;

                foreach (['C' => ['D', 'F'], 'D' => ['E', 'G']] as $kolom => [$asal, $nilai]) {
                    $sel['PERHITUNGAN'][$kolom.$p] = "=IF('INPUT DATA'!{$asal}{$masuk}=0,\"\",'INPUT DATA'!{$asal}{$masuk})";

                    // F61 ditetapkan sendiri di atas.
                    if ($nilai.$p !== 'F61') {
                        $sel['PERHITUNGAN'][$nilai.$p] = "=IF({$kolom}{$p}=\"\",\"\",VLOOKUP({$kolom}{$p},Standar_GB!\$Q\$1:\$R\$40,2,0))";
                    }
                }

                foreach (['G' => 'I', 'H' => 'J', 'I' => 'K', 'J' => 'L', 'K' => 'M'] as $asal => $tujuan) {
                    $sel['PERHITUNGAN'][$tujuan.$p] = "=IF('INPUT DATA'!{$asal}{$masuk}=\"\",\"\",'INPUT DATA'!{$asal}{$masuk}*VLOOKUP(\$F\$8,{$this->faktorSel()},2,0))";
                }
            }

            $akhir = $r + 2;
            $sel['PERHITUNGAN']["H{$r}"] = "=IF(COUNT(C{$r}:D{$akhir})=0,\"\",SUM(F{$r}:G{$akhir}))";
            $sel['PERHITUNGAN']["N{$r}"] = "=IF(COUNT(I{$r}:M{$akhir})=0,\"\",AVERAGE(I{$r}:M{$akhir}))";
            $sel['PERHITUNGAN']["AB{$r}"] = "=H{$r}";
            $sel['PERHITUNGAN']["AC{$r}"] = "=IF(COUNT(I{$r}:M{$akhir})<2,\"\",STDEV(I{$r}:M{$akhir}))";
            $sel['PERHITUNGAN']["AD{$r}"] = "=IF(N{$r}=\"\",\"\",AB{$r}-N{$r})";
        }

        $akar = '=SQRT(3)';
        $u95 = &$sel['PERHITUNGAN U95%'];
        $nilaiK = [
            5 => ['=PERHITUNGAN!N25*1000', '=SQRT(10)', 9, 1],
            6 => ['=(PERHITUNGAN!G9*1000)/2', $akar, 200, 1],
            7 => ['=PERHITUNGAN!O25', 2, 200, 1],
            8 => ['=PERHITUNGAN!Q31', $akar, 200, '=K9*PERHITUNGAN!F61'],
            9 => ['=1/100000', $akar, 200, '=PERHITUNGAN!F61*K8'],
            10 => ["=({$k['drift_a_um']}+{$k['drift_b_um_per_mm']}*PERHITUNGAN!L21)*((DATABASE!X11-DATABASE!W13)/365)", $akar, 200, 1],
            11 => [(float) $k['wringing_um'], $akar, 200, 1],
            12 => [(float) $k['geometri_um'], $akar, 200, 1],
            13 => [0, $akar, 200, '=V8'],
        ];

        foreach ($nilaiK as $r => [$nilai, $pembagi, $vi, $ci]) {
            $u95 += ["K{$r}" => $nilai, "N{$r}" => $pembagi, "Q{$r}" => $vi, "T{$r}" => "=K{$r}/N{$r}", "V{$r}" => $ci, "X{$r}" => "=T{$r}*V{$r}"];
        }

        $u95['X15'] = '=SQRT(SUMSQ(X5:X13))';
        $u95['AC15'] = '=X15^4/('.implode('+', array_map(static fn (int $r): string => "X{$r}^4/Q{$r}", range(5, 13))).')';
        $u95['X16'] = '=TINV(0.05,AC15)';
        $u95['X17'] = '=X16*X15';
        $pita = array_column($tabel->semuaPitaCmc(), 'u95_um');
        $u95['X18'] = "=IF(PERHITUNGAN!G8<=25,{$pita[0]},IF(PERHITUNGAN!G8<=50,{$pita[1]},IF(PERHITUNGAN!G8<=75,{$pita[2]},IF(PERHITUNGAN!G8<=100,{$pita[3]},\"cek range\"))))";
        $u95['X19'] = '=MAX(X17:X18)/1000/VLOOKUP(PERHITUNGAN!F8,'.$this->faktorSel().',2,0)';
        unset($u95);

        foreach ($ubah as $alamat => $isi) {
            [$lembar, $a] = explode('!', $alamat);
            $sel[$lembar][$a] = $isi;
        }

        $ss = new Spreadsheet;
        $ss->removeSheetByIndex(0);

        foreach ($sel as $judul => $isi) {
            $ws = $ss->createSheet();
            $ws->setTitle($judul);

            foreach ($isi as $a => $v) {
                $ws->setCellValue($a, $v);
            }
        }

        $jalur = $this->folderUji.DIRECTORY_SEPARATOR.$nama;
        $w = new Xlsx($ss);
        // Dengan cache: nilai tersimpan ditulis seperti berkas Excel sungguhan.
        $w->setPreCalculateFormulas($cache);
        $w->save($jalur);
        $ss->disconnectWorksheets();

        return $jalur;
    }

    private function faktorSel(): string
    {
        return 'DATABASE!$A$1:$B$3';
    }
}
