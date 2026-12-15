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
use App\Models\WorkbookMaster;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\Profiles\ProfilWorkbook;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\TemplatDariInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * Jenis alat baru lahir dari menjatuhkan master Excel-nya ke Studio (pemilik,
 * 14 Des 2026): impor → muncul di `/worksheet-templates` → templatnya memuat
 * titik dari sheet INPUT, ditandai `sumber=workbook` + `perlu_dicek`, dan
 * tidak pernah terlihat organisasi lain. Workbook SINTETIS saja.
 */
class ProfilWorkbookTemplateTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private const KUNCI = 'tanpa-profil:alat-uji-sintetis';

    private Organization $lab;

    private Organization $labLain;

    private User $sa;

    private User $teknisi;

    private User $teknisiLain;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['studio.disk_berkas' => 'arsip']);
        SumberModelHitung::lupakan();
        $this->siapkanFolderUji();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->sa = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF]);
        $this->teknisi = User::factory()->create(['organization_id' => $this->lab->id]);
        $this->teknisiLain = User::factory()->create(['organization_id' => $this->labLain->id]);
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    public function test_impor_jenis_baru_muncul_di_daftar_dan_templatnya_memuat_titik_input(): void
    {
        $this->imporAlatUji();

        $this->actingAs($this->teknisi);
        $daftar = $this->getJson('/api/worksheet-templates')->assertOk()->json('data');

        $entri = collect($daftar)->firstWhere('template_id', self::KUNCI);
        $this->assertNotNull($entri, 'jenis baru harus tampil');
        $this->assertSame('workbook', $entri['sumber']);
        $this->assertTrue($entri['perlu_dicek']);
        $this->assertSame(12, $entri['jumlah_sel']);   // 4 titik x 3 pengulangan
        $this->assertFalse($entri['siap_pindai']);
        $this->assertSame('geometri_belum_diukur', $entri['alasan_belum_siap']);
        $this->assertTrue($entri['boleh_ai']);
        $this->assertSame('ai', $entri['asli']['mode']);

        // Entri profil kode tidak membawa kunci tambahan.
        $ph = collect($daftar)->firstWhere('template_id', 'ph_meter');
        $this->assertArrayNotHasKey('sumber', $ph);
        $this->assertArrayNotHasKey('perlu_dicek', $ph);

        $t = $this->getJson('/api/worksheet-templates/'.rawurlencode(self::KUNCI))->assertOk()->json('data');
        $this->assertSame('workbook', $t['sumber']);
        $this->assertTrue($t['perlu_dicek']);
        $this->assertEquals([10.0, 20.0, 30.0, 40.0], array_column($t['tabel'][0]['baris'], 'titik_ukur'));
        $this->assertSame([1, 2, 3], $t['tabel'][0]['pengulangan']);
        $this->assertSame('kN', $t['satuan']);
        $this->assertCount(12, $t['sel']);
        $this->assertArrayHasKey('hasil|1|1|pembacaan', $t['sel']);
    }

    public function test_teknisi_memilih_jenis_workbook_mengisi_dan_menyimpan_sesi_tanpa_diblokir(): void
    {
        $this->imporAlatUji();
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'gaya-uji']);
        CalibrationCapability::factory()->create([
            'organization_id' => $this->lab->id, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Alat Uji Sintetis',
        ]);

        $this->actingAs($this->teknisi);

        // (1) Picker: server menuturkan kode profil = kunci_jenis.
        $kemampuan = $this->getJson('/api/categories/'.$kategori->kode)->assertOk()->json('data.kemampuan')
            ?? $this->getJson('/api/categories/'.$kategori->kode)->json('data.capabilities');
        $this->assertSame(self::KUNCI, collect($kemampuan)->firstWhere('nama_alat', 'Alat Uji Sintetis')['profil']);

        // (2) Lembar kerja: dilayani, bentuk yang dibaca aplikasi (bagian ber-kode + tabel ber-tahap).
        $lembar = $this->getJson('/api/calibrations/lembar-kerja?profil='.rawurlencode(self::KUNCI))->assertOk()->json('data');
        $this->assertSame('workbook', $lembar['sumber']);
        $this->assertTrue($lembar['perlu_dicek']);
        $tabel = collect($lembar['bagian'])->pluck('tabel')->flatten(1)->first();
        $this->assertSame('sesudah_adjustment', $tabel['tahap']);
        $this->assertCount(4, $tabel['baris']);
        $this->assertSame([1, 2, 3], $tabel['pengulangan']);
        foreach ($lembar['bagian'] as $bagian) {
            $this->assertNotEmpty($bagian['kode']);
        }

        // Organisasi lain: kode itu tidak dikenal (422), bukan bocor.
        $this->actingAs($this->teknisiLain)
            ->getJson('/api/calibrations/lembar-kerja?profil='.rawurlencode(self::KUNCI))
            ->assertStatus(422)->assertJsonPath('kode', 'profil_tidak_dikenal');

        // Filter alat per profil memakai org yang sama.
        $this->actingAs($this->teknisi)->getJson('/api/equipments?profil='.rawurlencode(self::KUNCI))->assertOk();
        $this->actingAs($this->teknisiLain)->getJson('/api/equipments?profil='.rawurlencode(self::KUNCI))->assertStatus(422);

        // (3) Simpan sesi: tidak diblokir, dihitung jalur generik (gum-generik).
        $alat = Equipment::factory()->create([
            'organization_id' => $this->lab->id,
            'customer_id' => Customer::factory()->create(['organization_id' => $this->lab->id])->id,
            'equipment_category_id' => $kategori->id,
            'nama_alat_kemampuan' => 'Alat Uji Sintetis', 'satuan' => 'kN', 'resolusi' => 0.1, 'toleransi' => 1.0,
        ]);
        $standar = Standard::factory()->create(['organization_id' => $this->lab->id]);

        $this->actingAs($this->teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
            'tanggal_kalibrasi' => '2026-12-10',
            'measurements' => [['titik_ukur' => 10.0, 'satuan' => 'kN', 'pembacaan' => [10.1, 10.2, 10.1]]],
        ])->assertCreated();

        $sesi = CalibrationSession::query()->where('equipment_id', $alat->id)->firstOrFail();
        $this->assertSame('gum-generik', $sesi->uncertaintyCalculations->first()->formulaVersion->formula->kode);
    }

    public function test_sel_lembar_input_rusak_menjadi_template_kosong_bukan_500(): void
    {
        $this->imporAlatUji();
        $wb = WorkbookMaster::query()->where('kunci_jenis', self::KUNCI)->sole();
        $wb->lembar()->where('nama', 'INPUT DATA')->update(['sel' => '{bukan json']);

        $this->actingAs($this->teknisi);
        $t = $this->getJson('/api/worksheet-templates/'.rawurlencode(self::KUNCI))->assertOk()->json('data');
        $this->assertSame([], $t['sel']);
        $this->assertTrue($t['perlu_dicek']);
    }

    public function test_organisasi_lain_tidak_melihat_jenis_itu(): void
    {
        $this->imporAlatUji();

        $this->actingAs($this->teknisiLain);
        $daftar = $this->getJson('/api/worksheet-templates')->assertOk()->json('data');
        $this->assertNull(collect($daftar)->firstWhere('template_id', self::KUNCI));
        $this->getJson('/api/worksheet-templates/'.rawurlencode(self::KUNCI))->assertNotFound();

        // Juga lewat equipment_id milik organisasi sendiri.
        $alat = Equipment::factory()->create(['organization_id' => $this->labLain->id]);
        $this->getJson('/api/worksheet-templates/'.rawurlencode(self::KUNCI).'?equipment_id='.$alat->id)->assertNotFound();

        $registry = new CalibrationProfileRegistry;
        $this->assertNull($registry->untukKode(self::KUNCI, $this->labLain->id));
        $this->assertNull($registry->untukKode(self::KUNCI));
        $this->assertNotInstanceOf(ProfilWorkbook::class, $registry->untukNamaAlat('Alat Uji Sintetis', $this->labLain->id));
    }

    public function test_registry_menjawab_kode_dan_nama_dan_perhitungan_tetap_generik(): void
    {
        $this->imporAlatUji();
        $registry = new CalibrationProfileRegistry;

        $kode = $registry->untukKode(self::KUNCI, $this->lab->id);
        $this->assertInstanceOf(ProfilWorkbook::class, $kode);

        foreach (['Alat Uji Sintetis', '  alat   UJI sintetis ', 'alat-uji-sintetis'] as $nama) {
            $this->assertSame($kode->kode(), $registry->untukNamaAlat($nama, $this->lab->id)->kode(), $nama);
        }

        // Tanpa organisasi atau organisasi lain = jawaban lama (ProfilGenerik).
        $this->assertSame(ProfilGenerik::KODE, $registry->untukNamaAlat('Alat Uji Sintetis')->kode());

        // Lewat alat: perhitungan = ProfilGenerik (tanpa komponen budget khusus).
        $alat = Equipment::factory()->create(['organization_id' => $this->lab->id, 'nama_alat_kemampuan' => 'Alat Uji Sintetis']);
        $profil = $registry->untukAlat($alat);
        $this->assertInstanceOf(ProfilGenerik::class, $profil);
        $this->assertInstanceOf(ProfilWorkbook::class, $profil);
        $this->assertSame('gum-generik', $profil->kodeFormula());

        // 48 profil terdaftar tidak berubah.
        $this->assertCount(count($registry->semua()), $registry->semuaUntukOrganisasi($this->labLain->id));
        $this->assertCount(count($registry->semua()) + 1, $registry->semuaUntukOrganisasi($this->lab->id));
    }

    public function test_profil_bernama_baku_tidak_bergeser_oleh_workbook(): void
    {
        $this->imporAlatUji();
        $registry = new CalibrationProfileRegistry;

        $this->assertSame('ph_meter', $registry->untukNamaAlat('pH Meter', $this->lab->id)->kode());
        $this->assertSame('ph_meter', $registry->untukKode('ph_meter', $this->lab->id)->kode());
    }

    public function test_workbook_tanpa_tabel_input_tetap_terdaftar_dengan_template_kosong(): void
    {
        WorkbookMaster::query()->create([
            'organization_id' => $this->lab->id, 'kode_profil' => null, 'keluarga' => null,
            'kunci_jenis' => 'tanpa-profil:kosong', 'aktif' => true, 'nama' => 'Kosong',
            'sumber' => 'xlsm', 'sha256' => str_repeat('a', 64), 'ukuran' => 1, 'jumlah_lembar' => 0,
        ]);

        $this->actingAs($this->teknisi);
        $t = $this->getJson('/api/worksheet-templates/'.rawurlencode('tanpa-profil:kosong'))->assertOk()->json('data');
        $this->assertSame([], $t['sel']);
        $this->assertTrue($t['perlu_dicek']);

        $entri = collect($this->getJson('/api/worksheet-templates')->json('data'))->firstWhere('template_id', 'tanpa-profil:kosong');
        $this->assertFalse($entri['boleh_ai']);
    }

    public function test_heuristik_menolak_blok_identitas_dan_melewati_nomor_urut(): void
    {
        $sel = [];
        $taruh = static function (int $b, int $k, mixed $v) use (&$sel): void {
            $sel[] = is_string($v)
                ? ['b' => $b, 'k' => $k, 't' => 's', 's' => $v, 'r' => null]
                : ['b' => $b, 'k' => $k, 't' => 'n', 'n' => (float) $v, 'r' => null];
        };
        // Identitas: hanya dua baris berangka — di bawah ambang tiga baris.
        $taruh(2, 2, 9);
        $taruh(2, 3, 1);
        $taruh(3, 2, 5);
        $taruh(3, 3, 6);
        // Tabel: kolom A nomor urut, B titik, C-D bacaan.
        $taruh(9, 2, 'Titik (bar)');
        foreach ([[1, 5.0, 5.1, 5.2], [2, 10.0, 10.1, 10.2], [3, 15.0, 15.1, 15.2]] as $i => $r) {
            foreach ($r as $j => $v) {
                $taruh(10 + $i, 1 + $j, $v);
            }
        }

        $hasil = TemplatDariInput::turunkan($sel);

        $this->assertSame([5.0, 10.0, 15.0], $hasil['titik']);
        $this->assertSame('B', $hasil['kolom_titik']);
        $this->assertSame(['C', 'D'], $hasil['kolom_pembacaan']);
        $this->assertSame('bar', $hasil['satuan']);
        $this->assertNull(TemplatDariInput::turunkan([]));
    }

    /** Impor lewat API Studio, satu-satunya jalur: tanpa kode, hanya `kunci_jenis`. */
    private function imporAlatUji(): void
    {
        $ss = new Spreadsheet;
        $a = $ss->getActiveSheet();
        $a->setTitle('INPUT DATA');
        $a->setCellValue('A1', 'Alat uji sintetis');
        $a->setCellValue('B2', 'Rentang');
        $a->setCellValue('C2', 100);
        $a->setCellValue('B6', 'Titik (kN)');
        $a->setCellValue('C6', 'Bacaan 1');
        $a->setCellValue('D6', 'Bacaan 2');
        $a->setCellValue('E6', 'Bacaan 3');

        foreach ([10, 20, 30, 40] as $i => $titik) {
            $baris = 7 + $i;
            $a->setCellValue("B{$baris}", $titik);
            $a->setCellValue("C{$baris}", $titik + 0.1);
            $a->setCellValue("D{$baris}", $titik + 0.2);
            $a->setCellValue("E{$baris}", $titik + 0.1);
        }

        $a->setCellValue('F7', '=AVERAGE(C7:E7)');
        $ss->createSheet()->setTitle('DATABASE');

        $jalur = $this->folderUji.DIRECTORY_SEPARATOR.'Alat Uji Sintetis.xlsx';
        (new Xlsx($ss))->save($jalur);
        $ss->disconnectWorksheets();

        $this->sebagaiStudio($this->sa)->withHeader('Accept', 'application/json')->post('/api/studio/workbook/impor', [
            'alasan' => 'Master baru dari lab',
            'kunci_jenis' => self::KUNCI,
            'berkas' => new UploadedFile($jalur, basename($jalur), null, null, true),
        ])->assertCreated();

        $wb = WorkbookMaster::query()->where('kunci_jenis', self::KUNCI)->sole();
        $this->assertNull($wb->kode_profil);
        $this->assertNull($wb->keluarga);
    }
}
