<?php

namespace Tests\Feature;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\CertificateSnapshotBuilder;
use App\Services\DataTampilanSertifikat;
use App\Services\SertifikatSatuHalaman;
use App\Services\Studio\Hitung\PagarMemori;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\MemoBerkasMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * Sertifikat jenis workbook mengikuti sheet SERTIFIKAT master (label, urutan
 * kolom, number format sel, sel rusak apa adanya); tanpa sheet itu tata letak
 * generik. Workbook SINTETIS saja. Angka tetap dari hasil hitung tersimpan.
 */
class WorkbookSertifikatTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private const KUNCI = 'tanpa-profil:alat-lembar-sintetis';

    private int $queryMaster = 0;

    private bool $menghitung = false;

    private Organization $lab;

    private User $sa;

    private User $teknisi;

    protected function setUp(): void
    {
        parent::setUp();
        $batas = PagarMemori::byte((string) ini_get('memory_limit'));
        if ($batas > 0) {
            config(['studio.hitung.ambang_memori' => min(1.0, (memory_get_usage(true) + 256 * 1024 * 1024) / $batas)]);
        }
        Storage::fake('local');
        config(['studio.disk_berkas' => 'arsip']);
        SumberModelHitung::lupakan();
        $this->siapkanFolderUji();

        $this->lab = Organization::factory()->create();
        $this->sa = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF]);
        $this->teknisi = User::factory()->create(['organization_id' => $this->lab->id]);

        // Hitung query ke tabel workbook_master hanya selama jendela bangun+render.
        DB::listen(function ($q): void {
            if ($this->menghitung && preg_match('/["`]workbook_master["`]/', $q->sql) === 1) {
                $this->queryMaster++;
            }
        });
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    public function test_sheet_sertifikat_master_dipakai_label_urutan_dan_desimal(): void
    {
        $this->impor(true);
        [$snap, $html] = $this->terbit();

        $kolom = array_column($snap['tata_letak']['kolom_hasil'], 'judul', 'kolom');
        $this->assertSame(['standar', 'uut', 'koreksi', 'u95', 'tambahan:k'], array_keys($kolom));
        $this->assertSame('Standar Master', $kolom['standar']);
        $this->assertSame('Environmental Condition', $snap['tata_letak']['kepala'][5][1]['label'] ?? null);
        $this->assertSame('Issuance Date :', $snap['tata_letak']['label_tanggal_terbit']);

        $teks = $this->teks($html);
        foreach (['Standar Master', 'Koreksi Master', 'Environmental Condition', 'Convidence Level'] as $label) {
            $this->assertStringContainsString($label, $teks);
        }
        // Desimal dari number format sel master: 0.000 / 0.00 / 0.0000 / 0.00000.
        $this->assertStringContainsString('10.000', $teks);
        $this->assertStringContainsString('10.13', $teks);
        $this->assertStringContainsString('-0.1333', $teks);
        $this->assertStringContainsString('0.06960', $teks);
        // k tidak ada di hasil tersimpan: tidak dikarang.
        $this->assertNull($snap['hasil'][0]['faktor_cakupan_k']);
        // Kalimat k master tercetak apa adanya (catatan master), tapi sel k tabel kosong ('—'), bukan angka karangan.
        $this->assertStringContainsString('0.06960 —', $teks);
        $this->assertStringContainsString('—', $teks);
        // Nilai snapshot tetap presisi penuh.
        $this->assertEqualsWithDelta(10.1333333333, $snap['hasil'][0]['unit_under_test'], 1e-6);
    }

    public function test_sel_rusak_master_tampil_apa_adanya(): void
    {
        $this->impor(true, '=#REF!');
        [, $html] = $this->terbit();

        $this->assertStringContainsString('#REF!', $this->teks($html));
        $this->assertStringNotContainsString('0.06960', $this->teks($html));
    }

    public function test_tanpa_sheet_sertifikat_tata_letak_generik(): void
    {
        $this->impor(false);
        [$snap, $html] = $this->terbit();

        $this->assertArrayNotHasKey('kolom_hasil', $snap['tata_letak'] ?? []);
        $this->assertStringContainsString('Standard Value', $this->teks($html));
        $this->assertStringNotContainsString('Standar Master', $this->teks($html));
    }

    public function test_sertifikat_master_tetap_satu_halaman(): void
    {
        $this->impor(true);
        [, , $sertifikat] = $this->terbit();

        $pdf = app(SertifikatSatuHalaman::class)->isi($sertifikat->fresh());
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertNull(app(SertifikatSatuHalaman::class)->terbuktiTidakMuat($sertifikat->fresh()));
    }

    public function test_format_per_baris_titik_dan_baris_terakhir_dipakai_untuk_titik_berlebih(): void
    {
        $this->impor(true, null, '0.0');
        [$snap, $html] = $this->terbit([
            ['titik_ukur' => 10.0, 'satuan' => 'kN', 'pembacaan' => [10.1, 10.2, 10.1]],
            ['titik_ukur' => 20.0, 'satuan' => 'kN', 'pembacaan' => [20.1, 20.2, 20.1]],
            ['titik_ukur' => 30.0, 'satuan' => 'kN', 'pembacaan' => [30.1, 30.2, 30.1]],
        ]);

        // Baris master 1: U95 `0.00000`; baris master 2: `0.0`; titik ke-3 memakai baris terakhir.
        $this->assertSame(['0.00000', '0.0', '0.0'], array_map(fn (array $h): ?string => $h['format']['u95'] ?? null, $snap['hasil']));
        $this->assertSame(['0.000', '0.000', '0.000'], array_map(fn (array $h): ?string => $h['format']['standar'] ?? null, $snap['hasil']));
    }

    public function test_query_workbook_master_tidak_tumbuh_dengan_jumlah_titik(): void
    {
        $this->impor(true);
        $this->terbit();
        $satu = $this->queryMaster;

        // Lab kedua (kategori/kode alat unik per organisasi) dengan tiga titik.
        $this->lab = Organization::factory()->create();
        $this->sa = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF]);
        $this->teknisi = User::factory()->create(['organization_id' => $this->lab->id]);
        $this->impor(true);
        $this->terbit([
            ['titik_ukur' => 10.0, 'satuan' => 'kN', 'pembacaan' => [10.1, 10.2, 10.1]],
            ['titik_ukur' => 20.0, 'satuan' => 'kN', 'pembacaan' => [20.1, 20.2, 20.1]],
            ['titik_ukur' => 30.0, 'satuan' => 'kN', 'pembacaan' => [30.1, 30.2, 30.1]],
        ]);

        $this->assertGreaterThan(0, $satu);
        $this->assertSame($satu, $this->queryMaster);
    }

    public function test_memo_berkas_master_dilepas_antar_job_sehingga_ganti_master_terlihat(): void
    {
        $this->impor(true);
        [, , $sertifikat] = $this->terbit();
        $sesi = CalibrationSession::query()->findOrFail($sertifikat->calibration_session_id);
        $master = WorkbookMaster::query()->where('organization_id', $this->lab->id)->firstOrFail();
        $memo = fn (): array => app(MemoBerkasMaster::class)->berkas[$master->id] ?? [];
        $lama = $memo();
        $this->assertNotSame([], $lama);

        // Master diganti (sha/updated_at berubah) di tengah proses yang sama: memo bertahan.
        WorkbookMaster::query()->whereKey($master->id)->update(['sha256' => str_repeat('b', 64), 'updated_at' => now()->addHour()]);
        app(CertificateSnapshotBuilder::class)->bangun($sesi->fresh(), $sertifikat);
        $this->assertSame($lama, $memo());

        // Job/request berikutnya: container melepas instance scoped, perubahan terbaca.
        app()->forgetScopedInstances();
        app(CertificateSnapshotBuilder::class)->bangun($sesi->fresh(), $sertifikat);
        $this->assertNotSame($lama, $memo());
        $this->assertSame(str_repeat('b', 64), $memo()[0]);
    }

    public function test_sel_general_tidak_jatuh_ke_desimal_profil(): void
    {
        $this->impor(true, null, null, 'General');
        [$snap, $html] = $this->terbit();

        $this->assertSame('xl:General', $snap['hasil'][0]['format']['u95'] ?? null);
        $this->assertStringContainsString('0.0696', $this->teks($html));
        $this->assertStringNotContainsString('0.07 ', $this->teks($html));
    }

    public function test_format_ilmiah_persen_dan_ribuan_tercetak_seperti_excel(): void
    {
        $this->impor(true, null, null, '0.00E+00');
        [$snap, $html] = $this->terbit();

        $this->assertSame('xl:0.00E+00', $snap['hasil'][0]['format']['u95']);
        $this->assertStringContainsString('6.96E-02', $this->teks($html));
    }

    /**
     * @param  list<array<string, mixed>>|null  $ukur
     * @return array{0: array<string, mixed>, 1: string, 2: Certificate}
     */
    private function terbit(?array $ukur = null): array
    {
        $alat = $this->siapkanAlat();
        $standar = Standard::factory()->create(['organization_id' => $this->lab->id]);
        $this->actingAs($this->teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id, 'standard_id' => $standar->id, 'tanggal_kalibrasi' => now()->toDateString(),
            'measurements' => $ukur ?? [['titik_ukur' => 10.0, 'satuan' => 'kN', 'pembacaan' => [10.1, 10.2, 10.1]]],
        ])->assertCreated();

        $sesi = CalibrationSession::query()->where('equipment_id', $alat->id)->firstOrFail();
        $sertifikat = Certificate::factory()->create(['organization_id' => $this->lab->id, 'calibration_session_id' => $sesi->id]);
        $this->queryMaster = 0;
        $this->menghitung = true;
        $snap = app(CertificateSnapshotBuilder::class)->bangun($sesi->fresh(), $sertifikat);
        $sertifikat->update(['snapshot' => $snap]);

        $bahan = app(DataTampilanSertifikat::class)->untuk($sertifikat->fresh());
        $html = view('sertifikat.pdf', $bahan)->render();
        $this->menghitung = false;

        return [$snap, $html, $sertifikat];
    }

    private function teks(string $html): string
    {
        $tanpaGaya = preg_replace('#<style>.*?</style>#su', '', $html);

        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($tanpaGaya)));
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

    private function impor(bool $adaSertifikat, ?string $rumusU95Sertifikat = null, ?string $formatU95Baris2 = null, ?string $formatU95 = null): void
    {
        $ss = new Spreadsheet;
        $a = $ss->getActiveSheet();
        $a->setTitle('INPUT DATA');
        $a->setCellValue('A1', 'Alat lembar sintetis');
        $a->setCellValue('B6', 'Titik (kN)');
        $a->setCellValue('C6', 'Bacaan 1');
        $a->setCellValue('D6', 'Bacaan 2');
        $a->setCellValue('E6', 'Bacaan 3');
        $p = $ss->createSheet();
        $p->setTitle('PERHITUNGAN');
        foreach (['A3' => 'Titik', 'B3' => 'Rata-rata', 'C3' => 'Koreksi', 'D3' => 'Standar Deviasi', 'E3' => 'U95%'] as $k => $v) {
            $p->setCellValue($k, $v);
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
            $p->setCellValue("E{$out}", "=2*SQRT((D{$out}/SQRT(3))^2+0.0001)");
        }

        if ($adaSertifikat) {
            $s = $ss->createSheet();
            $s->setTitle('SERTIFIKAT');
            $kiri = ['Certificate Number', 'Page', 'Order Number', 'Received Date', 'Equipment Name', 'Manufacturer', 'Model/Type', 'Serial Number'];
            $kanan = ['Owner', 'Address', 'Calibration Location', 'Calibration Date', 'Calibration Method', 'Environmental Condition'];
            foreach ($kiri as $i => $l) {
                $s->setCellValue('B'.(2 + $i), $l);
                $s->setCellValue('C'.(2 + $i), ':');
            }
            foreach ($kanan as $i => $l) {
                $s->setCellValue('H'.(2 + $i), $l);
                $s->setCellValue('I'.(2 + $i), ':');
            }
            $s->setCellValue('B12', 'Calibration Report :');
            foreach (['B' => 'Standar Master', 'D' => 'Unit Under Test', 'F' => 'Koreksi Master', 'H' => 'U95% Master', 'J' => 'k'] as $kol => $j) {
                $s->setCellValue("{$kol}14", $j);
                $s->setCellValue("{$kol}15", 'kN');
            }
            $s->setCellValue('B16', '=PERHITUNGAN!A4')->getStyle('B16')->getNumberFormat()->setFormatCode('0.000');
            $s->setCellValue('D16', '=PERHITUNGAN!B4')->getStyle('D16')->getNumberFormat()->setFormatCode('0.00');
            $s->setCellValue('F16', '=PERHITUNGAN!C4')->getStyle('F16')->getNumberFormat()->setFormatCode('0.0000');
            $s->setCellValue('H16', $rumusU95Sertifikat ?? '=PERHITUNGAN!E4')->getStyle('H16')->getNumberFormat()->setFormatCode($formatU95 ?? '0.00000');

            if ($formatU95Baris2 !== null) {
                // Baris master kedua: format U95 berbeda (Gas Detector `0.0/0.0/0.0/0.00`).
                $s->setCellValue('B17', '=PERHITUNGAN!A5')->getStyle('B17')->getNumberFormat()->setFormatCode('0.000');
                $s->setCellValue('D17', '=PERHITUNGAN!B5')->getStyle('D17')->getNumberFormat()->setFormatCode('0.00');
                $s->setCellValue('F17', '=PERHITUNGAN!C5')->getStyle('F17')->getNumberFormat()->setFormatCode('0.0000');
                $s->setCellValue('H17', '=PERHITUNGAN!E5')->getStyle('H17')->getNumberFormat()->setFormatCode($formatU95Baris2);
                $s->setCellValue('J17', 2)->getStyle('J17')->getNumberFormat()->setFormatCode('0');
            }
            $s->setCellValue('J16', 2)->getStyle('J16')->getNumberFormat()->setFormatCode('0');
            $s->setCellValue('B18', 'The Uncertainty is taken at a Convidence Level 95 % and Coverage Factor ( k ) = 2');
            $s->setCellValue('B19', '- Calibration results are not to be announced and only apply to related tools -');
            $s->setCellValue('B20', 'Issuance Date :');
        }

        $ss->createSheet()->setTitle('DATABASE');
        $jalur = $this->folderUji.DIRECTORY_SEPARATOR.'Alat Lembar Sintetis.xlsx';
        (new Xlsx($ss))->save($jalur);
        $ss->disconnectWorksheets();

        $this->sebagaiStudio($this->sa)->withHeader('Accept', 'application/json')->post('/api/studio/workbook/impor', [
            'alasan' => 'Master baru dari lab',
            'kunci_jenis' => self::KUNCI,
            'berkas' => new UploadedFile($jalur, basename($jalur), null, null, true),
        ])->assertCreated();
    }
}
