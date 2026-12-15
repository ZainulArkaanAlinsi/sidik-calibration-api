<?php

namespace Tests\Feature;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\CalibrationValidator;
use App\Services\LembarHitung\GerbangLembarWorkbook;
use App\Services\LembarHitung\PengikatWorkbook;
use App\Services\Studio\Hitung\PagarMemori;
use App\Services\Studio\Hitung\SumberModelHitung;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;
use ZipArchive;

/**
 * Jenis alat berbasis workbook dihitung RESMI memakai rumus workbook-nya sendiri
 * (Lembar Hitung), setelah gerbang paritas terhadap nilai Excel TERSIMPAN di
 * master. Workbook SINTETIS saja: titik di INPUT DATA, hasil di PERHITUNGAN.
 */
class WorkbookLembarResmiTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private const KUNCI = 'tanpa-profil:alat-lembar-sintetis';

    private Organization $lab;

    private Organization $labLain;

    private User $sa;

    private User $teknisi;

    private User $admin;

    private User $saLain;

    protected function setUp(): void
    {
        parent::setUp();
        // The Studio soft memory guard compares absolute process memory to 0.8 x memory_limit.
        // In a CI shard the PHPUnit process already holds memory from thousands of earlier tests,
        // so the guard tripped (hitung_terlalu_berat) inside the parity gate. Anchor it to this
        // test's own usage instead, as StudioPagarHitungTest does; the guard itself is tested there.
        $batas = PagarMemori::byte((string) ini_get('memory_limit'));
        if ($batas > 0) {
            config(['studio.hitung.ambang_memori' => min(1.0, (memory_get_usage(true) + 256 * 1024 * 1024) / $batas)]);
        }
        Storage::fake('local');
        config(['studio.disk_berkas' => 'arsip']);
        SumberModelHitung::lupakan();
        $this->siapkanFolderUji();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->sa = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF]);
        $this->saLain = User::factory()->create(['organization_id' => $this->labLain->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF]);
        $this->teknisi = User::factory()->create(['organization_id' => $this->lab->id]);
        $this->admin = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_ADMIN, 'status' => User::STATUS_AKTIF]);
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    public function test_lolos_gerbang_sesi_baru_dihitung_rumus_workbook_dan_sama_dengan_excel(): void
    {
        $ringkasan = $this->impor();

        $this->assertSame('aktif', $ringkasan['lembar_hitung']['status']);
        $this->assertSame(4, $ringkasan['lembar_hitung']['ringkasan']['titik']);
        $this->assertSame(0, $ringkasan['lembar_hitung']['ringkasan']['sel_beda']);
        $this->assertStringContainsString('gerbang paritas LOLOS', (string) WorkbookMaster::query()->sole()->catatan);

        $versi = $this->versiLembar();
        $this->assertSame($this->sa->id, (int) $versi->created_by, 'berlaku langsung oleh pengimpor');
        $this->assertSame('lembar_hitung', $versi->ekspresi['mesin']);

        $sesi = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1]);
        $h = $sesi->uncertaintyCalculations->sole();

        // Angka = rumus sheet PERHITUNGAN yang sama dihitung tangan.
        $rata = (10.1 + 10.2 + 10.1) / 3;
        $sd = sqrt(((10.1 - $rata) ** 2 * 2 + (10.2 - $rata) ** 2) / 2);
        $this->assertEqualsWithDelta($rata, (float) $h->rata_rata, 1e-8);
        $this->assertEqualsWithDelta(10.0 - $rata, (float) $h->koreksi, 1e-8);
        $this->assertEqualsWithDelta(sqrt(($sd / sqrt(3)) ** 2 + 0.0001) * 2, (float) $h->ketidakpastian_diperluas, 1e-8);
        $this->assertSame($versi->id, (int) $h->formula_version_id);
        $this->assertSame('lembar_hitung', collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung')['sumber']);

        // Validator dan hitung-ulang memberi angka yang sama dengan simpan.
        $temuan = collect(app(CalibrationValidator::class)->periksa($sesi->fresh())['temuan'])->pluck('kode')->all();
        $this->assertNotContains('hitung_ulang_beda', $temuan);
        $this->assertNotContains('hitung_ulang_gagal', $temuan);

        $sebelum = (float) $h->ketidakpastian_diperluas;
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesi->id]])->assertSuccessful();
        $sesudah = $sesi->fresh()->uncertaintyCalculations->sole();
        $this->assertEqualsWithDelta($sebelum, (float) $sesudah->ketidakpastian_diperluas, 1e-8);
        $this->assertSame($versi->id, (int) $sesudah->formula_version_id);
    }

    public function test_sesi_bertanggal_sebelum_mulai_tetap_jalur_generik(): void
    {
        $this->impor();

        $sesi = $this->simpanSesi(now()->subDays(5)->toDateString(), [10.1, 10.2, 10.1]);
        $h = $sesi->uncertaintyCalculations->sole();

        $this->assertNull(collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung'));
        $this->assertNotSame($this->versiLembar()->id, (int) $h->formula_version_id);
    }

    public function test_gagal_gerbang_tetap_generik_dengan_peringatan_dan_sesi_tidak_tertahan(): void
    {
        // Nilai tersimpan salah satu sel hasil diubah: Excel (tersimpan) ≠ hitung.
        $ringkasan = $this->impor(static fn (string $xml): string => (string) preg_replace('/(<c r="C4"[^>]*><f>[^<]*<\/f><v>)[^<]*(<\/v>)/', '${1}999${2}', $xml));

        $this->assertSame('tidak_lolos', $ringkasan['lembar_hitung']['status']);
        $this->assertSame('paritas_beda', $ringkasan['lembar_hitung']['kode']);
        $this->assertNotEmpty($ringkasan['lembar_hitung']['ringkasan']['contoh_beda']);
        $this->assertStringContainsString('TIDAK LOLOS', (string) WorkbookMaster::query()->sole()->catatan);
        $this->assertNull($this->versiLembarAtauNull());

        $sesi = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1]);
        $h = $sesi->uncertaintyCalculations->sole();
        $this->assertSame('gum-generik', $h->formulaVersion->formula->kode);
        $this->assertNull(collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung'));
    }

    public function test_workbook_tanpa_kolom_hasil_dikenali_tidak_lolos_tanpa_menahan(): void
    {
        $ringkasan = $this->impor(null, false);

        $this->assertSame('tidak_lolos', $ringkasan['lembar_hitung']['status']);
        $this->assertSame('keluaran_tidak_ditemukan', $ringkasan['lembar_hitung']['kode']);
        $this->assertSame('gum-generik', $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1])->uncertaintyCalculations->sole()->formulaVersion->formula->kode);
    }

    public function test_sel_rusak_hasil_membuat_titik_tak_terhitung_bukan_nol(): void
    {
        // Titik ke-2 (baris 5) memakai #REF! di U95 pada master; Excel menyimpan #REF! juga.
        $ringkasan = $this->impor(null, true, '=#REF!');

        // Sel rusak yang cache-nya sama dengan hitung tidak menggagalkan gerbang (ikut Excel)...
        $this->assertSame('aktif', $ringkasan['lembar_hitung']['status'], json_encode($ringkasan['lembar_hitung']));
        $this->assertGreaterThanOrEqual(1, $ringkasan['lembar_hitung']['ringkasan']['sel_rusak']);

        // ...tetapi titik yang hasilnya rusak tidak jadi 0: tidak terhitung dengan alasan.
        $kategori = $this->siapkanAlat();
        $this->actingAs($this->teknisi);
        $respons = $this->postJson('/api/calibrations/preview', $this->muatan($kategori, now()->toDateString(), [10.1, 10.2, 10.1], 20.0))->assertOk();
        $this->assertSame([1], array_map(static fn ($h): int => (int) $h['titik_ke'], (array) $respons->json('data.titik')));
        $this->assertSame([2], array_map(static fn ($h): int => (int) $h['titik_ke'], (array) $respons->json('data.belum_dihitung')));
        $this->assertStringContainsString('#REF!', json_encode($respons->json()));
    }

    public function test_organisasi_lain_tidak_terpengaruh(): void
    {
        $this->impor();

        $this->assertSame(0, Formula::query()->where('organization_id', $this->labLain->id)->where('kode', 'like', 'wb-%')->count());

        $kategori = EquipmentCategory::factory()->create(['organization_id' => $this->labLain->id, 'kode' => 'gaya-uji']);
        CalibrationCapability::factory()->create(['organization_id' => $this->labLain->id, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Alat Lembar Sintetis']);
        $teknisiLain = User::factory()->create(['organization_id' => $this->labLain->id]);
        $alat = Equipment::factory()->create([
            'organization_id' => $this->labLain->id,
            'customer_id' => Customer::factory()->create(['organization_id' => $this->labLain->id])->id,
            'equipment_category_id' => $kategori->id,
            'nama_alat_kemampuan' => 'Alat Lembar Sintetis', 'satuan' => 'kN', 'resolusi' => 0.1, 'toleransi' => 1.0,
        ]);
        $standar = Standard::factory()->create(['organization_id' => $this->labLain->id]);

        $this->actingAs($teknisiLain)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id, 'standard_id' => $standar->id, 'tanggal_kalibrasi' => now()->toDateString(),
            'measurements' => [['titik_ukur' => 10.0, 'satuan' => 'kN', 'pembacaan' => [10.1, 10.2, 10.1]]],
        ])->assertCreated();

        $h = CalibrationSession::query()->where('equipment_id', $alat->id)->firstOrFail()->uncertaintyCalculations->sole();
        $this->assertSame('gum-generik', $h->formulaVersion->formula->kode);
        $this->assertNull(collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung'));
    }

    public function test_perintah_aktifkan_lembar_menjalankan_ulang_gerbang_dan_mematikan(): void
    {
        $this->impor(static fn (string $xml): string => (string) preg_replace('/(<c r="C4"[^>]*><f>[^<]*<\/f><v>)[^<]*(<\/v>)/', '${1}999${2}', $xml));
        $this->assertNull($this->versiLembarAtauNull());

        $this->artisan('studio:aktifkan-lembar', ['kode_profil' => self::KUNCI, '--organisasi' => $this->lab->id, '--oleh' => $this->sa->email])
            ->assertFailed();

        $this->assertNull($this->versiLembarAtauNull(), 'gagal tidak menulis versi');
    }

    public function test_perintah_mematikan_lembar_lalu_sesi_kembali_generik(): void
    {
        $this->impor();
        $args = ['kode_profil' => self::KUNCI, '--organisasi' => $this->lab->id, '--oleh' => $this->sa->email];

        $this->artisan('studio:aktifkan-lembar', $args)->assertSuccessful();   // dry-run: gerbang lolos
        $this->artisan('studio:aktifkan-lembar', $args + ['--matikan' => true, '--jalankan' => true])->assertSuccessful();

        $sesi = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1]);
        $this->assertNull(collect($sesi->uncertaintyCalculations->sole()->type_b_components)->firstWhere('sumber', 'lembar_hitung'));
    }

    public function test_tanpa_kolom_k_uc_error_dikosongkan_dan_asumsi_error_tercatat(): void
    {
        $this->impor();
        $sesi = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1]);
        $h = $sesi->uncertaintyCalculations->sole();
        $jejak = collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung');

        $this->assertNull($h->faktor_cakupan_k);
        $this->assertNull($h->ketidakpastian_gabungan);
        $this->assertNull($h->type_a);
        $this->assertNull($h->type_b);
        $this->assertEqualsWithDelta(-(float) $h->koreksi, (float) $h->error, 1e-12);
        $this->assertFalse($jejak['k_ada_di_master']);
        $this->assertFalse($jejak['uc_ada_di_master']);
        $this->assertFalse($jejak['error_dari_master']);
        $this->assertStringContainsString('k tidak ada di master', $jejak['keterangan']);
        $this->assertStringContainsString('ASUMSI: master tidak punya kolom error', $jejak['keterangan']);
    }

    public function test_master_ber_k_dan_uc_dipakai_apa_adanya_type_ab_turunan_bertanda(): void
    {
        $this->impor(null, true, null, ['k' => '=2', 'uc' => '=E{OUT}/2']);
        $h = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1])->uncertaintyCalculations->sole();
        $jejak = collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung');

        $this->assertEqualsWithDelta(2.0, (float) $h->faktor_cakupan_k, 1e-9);
        $this->assertEqualsWithDelta((float) $h->ketidakpastian_diperluas / 2, (float) $h->ketidakpastian_gabungan, 1e-8);
        $sd = 0.057735026918963;
        $this->assertEqualsWithDelta($sd / sqrt(3), (float) $h->type_a, 1e-8);
        $this->assertEqualsWithDelta(0.01, (float) $h->type_b, 1e-7);
        $this->assertStringContainsString('turunan, bukan budget master', $jejak['keterangan']);
    }

    public function test_uc_lebih_kecil_dari_type_a_type_b_null_bukan_diklem(): void
    {
        $this->impor(null, true, null, ['k' => '=2', 'uc' => '=D{OUT}/10']);
        $h = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1])->uncertaintyCalculations->sole();
        $jejak = collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung');

        $this->assertNotNull($h->type_a);
        $this->assertNull($h->type_b);
        $this->assertStringContainsString('type B tidak dihitung', $jejak['keterangan']);
    }

    public function test_ber_uc_tanpa_k_k_tetap_null(): void
    {
        $this->impor(null, true, null, ['uc' => '=E{OUT}/2']);
        $h = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1])->uncertaintyCalculations->sole();

        $this->assertNull($h->faktor_cakupan_k);
        $this->assertNotNull($h->ketidakpastian_gabungan);
    }

    public function test_kolom_error_master_dipakai_bukan_minus_koreksi(): void
    {
        $this->impor(null, true, null, ['error' => '=2*(B{OUT}-A{OUT})']);
        $h = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1])->uncertaintyCalculations->sole();
        $jejak = collect($h->type_b_components)->firstWhere('sumber', 'lembar_hitung');

        $this->assertEqualsWithDelta(-2 * (float) $h->koreksi, (float) $h->error, 1e-8);
        $this->assertTrue($jejak['error_dari_master']);
        $this->assertStringContainsString('error dari kolom error master', $jejak['keterangan']);
    }

    public function test_u_kecil_mikro_tetap_dihitung_dan_gerbang_menyebut_definisi_koreksi(): void
    {
        $ringkasan = $this->impor(null, true, null, ['u95' => '=0.000001*(1+D{OUT})']);

        $this->assertSame('aktif', $ringkasan['lembar_hitung']['status']);
        $this->assertStringContainsString('=A4-B4', $ringkasan['lembar_hitung']['ringkasan']['definisi_sel']['koreksi']);
        $this->assertStringContainsString('Definisi kolom koreksi', (string) WorkbookMaster::query()->sole()->catatan);

        $h = $this->simpanSesi(now()->toDateString(), [10.1, 10.2, 10.1])->uncertaintyCalculations->sole();
        $this->assertEqualsWithDelta(0.000001 * (1 + 0.057735026918963), (float) $h->ketidakpastian_diperluas, 1e-8);
    }

    public function test_sidik_pengikat_tidak_bergantung_urutan_kunci_objek_kolom_json_mysql(): void
    {
        $a = ['format' => 1, 'masukan' => ['lembar' => 'X', 'baris' => [7, 8]], 'keluaran' => ['kolom' => ['u95' => 'E', 'koreksi' => 'C']]];
        // Susunan kunci seperti yang dikembalikan kolom JSON MySQL (panjang kunci, lalu abjad); daftar tetap berurutan.
        $b = ['format' => 1, 'masukan' => ['baris' => [7, 8], 'lembar' => 'X'], 'keluaran' => ['kolom' => ['u95' => 'E', 'koreksi' => 'C']]];
        $c = ['keluaran' => ['kolom' => ['koreksi' => 'C', 'u95' => 'E']], 'masukan' => ['lembar' => 'X', 'baris' => [7, 8]], 'format' => 1];

        $this->assertSame(PengikatWorkbook::sidik($a), PengikatWorkbook::sidik($b));
        $this->assertSame(PengikatWorkbook::sidik($a), PengikatWorkbook::sidik($c));
        $this->assertNotSame(PengikatWorkbook::sidik($a), PengikatWorkbook::sidik(['format' => 1, 'masukan' => ['lembar' => 'X', 'baris' => [8, 7]], 'keluaran' => $a['keluaran']]));
    }

    public function test_toleransi_gerbang_relatif_murni_dengan_lantai_absolut_sangat_kecil(): void
    {
        $sama = new \ReflectionMethod(GerbangLembarWorkbook::class, 'sama');

        // U dalam µm (1e-6): selisih relatif 5e-7 harus TERTANGKAP (dulu lolos karena lantai 1.0).
        $this->assertFalse($sama->invoke(null, 1.0e-6, 1.0000005e-6));
        $this->assertTrue($sama->invoke(null, 1.0e-6, 1.0e-6 * (1 + 1e-10)));
        $this->assertTrue($sama->invoke(null, 12345.678, 12345.678 * (1 + 5e-10)));
        $this->assertFalse($sama->invoke(null, 12345.678, 12345.678 * (1 + 5e-9)));
        $this->assertTrue($sama->invoke(null, 0.0, 1e-16));
        $this->assertFalse($sama->invoke(null, 0.0, 1e-12));
    }

    /** @param  (callable(string): string)|null  $ubahXmlHasil  ubah XML sheet PERHITUNGAN (nilai tersimpan) */
    private function impor(?callable $ubahXmlHasil = null, bool $adaKolomHasil = true, ?string $rumusU95Titik2 = null, array $opsi = []): array
    {
        $ss = new Spreadsheet;
        $a = $ss->getActiveSheet();
        $a->setTitle('INPUT DATA');
        $a->setCellValue('A1', 'Alat lembar sintetis');
        $a->setCellValue('B2', 'Rentang');
        $a->setCellValue('C2', 100);
        $a->setCellValue('B6', 'Titik (kN)');
        $a->setCellValue('C6', 'Bacaan 1');
        $a->setCellValue('D6', 'Bacaan 2');
        $a->setCellValue('E6', 'Bacaan 3');

        $p = $ss->createSheet();
        $p->setTitle('PERHITUNGAN');

        if ($adaKolomHasil) {
            foreach (['A3' => 'Titik', 'B3' => 'Rata-rata', 'C3' => 'Koreksi', 'D3' => 'Standar Deviasi', 'E3' => 'U95%'] as $k => $v) {
                $p->setCellValue($k, $v);
            }
            foreach (['k' => ['F3', 'Faktor Cakupan'], 'uc' => ['G3', 'Ketidakpastian Gabungan'], 'error' => ['H3', 'Error']] as $kunci => [$sel, $judul]) {
                if (isset($opsi[$kunci])) {
                    $p->setCellValue($sel, $judul);
                }
            }
        } else {
            $p->setCellValue('A3', 'Nilai');
        }

        foreach ([10, 20, 30, 40] as $i => $titik) {
            $in = 7 + $i;
            $out = 4 + $i;
            $a->setCellValue("B{$in}", $titik);
            $a->setCellValue("C{$in}", $titik + 0.1);
            $a->setCellValue("D{$in}", $titik + 0.2);
            $a->setCellValue("E{$in}", $titik + 0.1);
            $p->setCellValue("A{$out}", "='INPUT DATA'!B{$in}");
            $p->setCellValue("B{$out}", "=AVERAGE('INPUT DATA'!C{$in}:E{$in})");
            $p->setCellValue("C{$out}", "=A{$out}-B{$out}");
            $p->setCellValue("D{$out}", "=STDEV('INPUT DATA'!C{$in}:E{$in})");
            $p->setCellValue("E{$out}", $rumusU95Titik2 !== null && $out === 5 ? $rumusU95Titik2 : ($opsi['u95'] ?? '=2*SQRT((D{OUT}/SQRT(3))^2+0.0001)'));
            $p->setCellValue("E{$out}", str_replace('{OUT}', (string) $out, (string) $p->getCell("E{$out}")->getValue()));

            foreach (['k' => 'F', 'uc' => 'G', 'error' => 'H'] as $kunci => $kolom) {
                if (isset($opsi[$kunci])) {
                    $p->setCellValue("{$kolom}{$out}", str_replace('{OUT}', (string) $out, $opsi[$kunci]));
                }
            }
        }

        $ss->createSheet()->setTitle('DATABASE');
        $jalur = $this->folderUji.DIRECTORY_SEPARATOR.'Alat Lembar Sintetis.xlsx';
        (new Xlsx($ss))->save($jalur);
        $ss->disconnectWorksheets();

        if ($ubahXmlHasil !== null) {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($jalur));
            $xml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
            $baru = $ubahXmlHasil($xml);
            $this->assertNotSame($xml, $baru, 'nilai tersimpan harus berubah');
            $zip->addFromString('xl/worksheets/sheet2.xml', $baru);
            $zip->close();
        }

        $r = $this->sebagaiStudio($this->sa)->withHeader('Accept', 'application/json')->post('/api/studio/workbook/impor', [
            'alasan' => 'Master baru dari lab',
            'kunci_jenis' => self::KUNCI,
            'berkas' => new UploadedFile($jalur, basename($jalur), null, null, true),
        ])->assertCreated();

        return $r->json('data') ?? $r->json();
    }

    private function versiLembarAtauNull(): ?FormulaVersion
    {
        $formula = Formula::query()->where('organization_id', $this->lab->id)->where('kode', 'like', 'wb-%')->first();

        return $formula?->versions()->where('sumber', 'database')->first();
    }

    private function versiLembar(): FormulaVersion
    {
        return $this->versiLembarAtauNull() ?? $this->fail('versi lembar tidak ada');
    }

    private function siapkanAlat(): Equipment
    {
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'gaya-uji']);
        CalibrationCapability::factory()->create(['organization_id' => $this->lab->id, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Alat Lembar Sintetis']);

        return Equipment::factory()->create([
            'organization_id' => $this->lab->id,
            'customer_id' => Customer::factory()->create(['organization_id' => $this->lab->id])->id,
            'equipment_category_id' => $kategori->id,
            'nama_alat_kemampuan' => 'Alat Lembar Sintetis', 'satuan' => 'kN', 'resolusi' => 0.1, 'toleransi' => 1.0,
        ]);
    }

    /** @return array<string, mixed> */
    private function muatan(Equipment $alat, string $tanggal, array $pembacaan, float $titik2 = 20.0): array
    {
        $standar = Standard::factory()->create(['organization_id' => $this->lab->id]);

        return [
            'equipment_id' => $alat->id, 'standard_id' => $standar->id, 'tanggal_kalibrasi' => $tanggal,
            'measurements' => [
                ['titik_ukur' => 10.0, 'satuan' => 'kN', 'pembacaan' => $pembacaan],
                ['titik_ukur' => $titik2, 'satuan' => 'kN', 'pembacaan' => $pembacaan],
            ],
        ];
    }

    private function simpanSesi(string $tanggal, array $pembacaan): CalibrationSession
    {
        $alat = $this->siapkanAlat();
        $standar = Standard::factory()->create(['organization_id' => $this->lab->id]);

        $this->actingAs($this->teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id, 'standard_id' => $standar->id, 'tanggal_kalibrasi' => $tanggal,
            'measurements' => [['titik_ukur' => 10.0, 'satuan' => 'kN', 'pembacaan' => $pembacaan]],
        ])->assertCreated();

        return CalibrationSession::query()->where('equipment_id', $alat->id)->with('uncertaintyCalculations')->firstOrFail();
    }
}
