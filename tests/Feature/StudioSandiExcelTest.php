<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\PembacaXlsmWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * Sandi Excel di Studio (16 Des 2026): gerbang menu "Master Excel" (`kunci-master-excel`),
 * `sandi_berkas` di impor, dan `excel/buka-terkunci`. Fixture sintetis, tanpa data pelanggan.
 */
class StudioSandiExcelTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private const SANDI_AKUN = 'sandi-akun-uji-Zx9!';

    private Organization $lab;

    private User $sa;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['studio.disk_berkas' => 'arsip']);
        SumberModelHitung::lupakan();
        $this->siapkanFolderUji();
        $this->lab = Organization::factory()->create();
        $this->sa = User::factory()->create([
            'organization_id' => $this->lab->id,
            'role' => User::ROLE_SUPER_ADMIN,
            'status' => User::STATUS_AKTIF,
            'password' => bcrypt(self::SANDI_AKUN),
        ]);
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    private function kunci(string $sandi, ?User $user = null): TestResponse
    {
        return $this->sebagaiStudio($user ?? $this->sa)->postJson('/api/studio/kunci-master-excel', ['sandi' => $sandi]);
    }

    public function test_kunci_sandi_akun_benar_200_dan_tercatat_tanpa_sandi(): void
    {
        $this->kunci(self::SANDI_AKUN)->assertOk()->assertExactJson(['ok' => true]);

        $baris = AuditLog::query()->where('action', AuditLog::ACTION_MASTER_EXCEL_DIBUKA)->sole();
        $this->assertSame($this->sa->id, (int) $baris->changed_by);
        $this->assertStringNotContainsString(self::SANDI_AKUN, json_encode($baris->getAttributes()));
    }

    public function test_kunci_sandi_salah_422_dan_tidak_ada_jejak_sandi_di_log(): void
    {
        Log::spy();
        $r = $this->kunci('sandi-salah-qwerty')->assertStatus(422);
        $r->assertExactJson(['kode' => 'sandi_salah', 'message' => 'Sandi salah.']);
        $this->assertStringNotContainsString('sandi-salah-qwerty', (string) $r->getContent());
        $this->assertSame(0, AuditLog::query()->where('action', AuditLog::ACTION_MASTER_EXCEL_DIBUKA)->count());

        Log::shouldNotHaveReceived('error');
        $berkasLog = storage_path('logs/laravel.log');
        $isiLog = is_file($berkasLog) ? (string) file_get_contents($berkasLog) : '';
        $this->assertStringNotContainsString('sandi-salah-qwerty', $isiLog);
        $this->assertStringNotContainsString(self::SANDI_AKUN, $isiLog);
    }

    public function test_kunci_sandi_wajib_422_validasi(): void
    {
        $this->sebagaiStudio($this->sa)->postJson('/api/studio/kunci-master-excel', [])->assertStatus(422)->assertJsonValidationErrors('sandi');
    }

    public function test_kunci_throttle_5_per_menit_per_akun(): void
    {
        RateLimiter::clear('studio-kunci-master|'.$this->sa->id);

        for ($i = 0; $i < 5; $i++) {
            $this->kunci('salah-'.$i)->assertStatus(422);
        }

        $this->kunci(self::SANDI_AKUN)->assertStatus(429);

        // Akun lain tidak ikut terkunci.
        $lain = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF, 'password' => bcrypt('lain-lain-123')]);
        $this->kunci('lain-lain-123', $lain)->assertOk();
    }

    public function test_kunci_dan_buka_terkunci_hanya_super_admin(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI] as $peran) {
            $user = User::factory()->create(['organization_id' => $this->lab->id, 'role' => $peran, 'status' => User::STATUS_AKTIF, 'password' => bcrypt(self::SANDI_AKUN)]);
            $this->kunci(self::SANDI_AKUN, $user)->assertForbidden();
            $this->sebagaiStudio($user)->postJson('/api/studio/excel/buka-terkunci', [])->assertForbidden();
        }
    }

    private function unggahImpor(string $jalur, array $tambah = []): TestResponse
    {
        $salinan = $this->folderUji.DIRECTORY_SEPARATOR.'salinan-'.bin2hex(random_bytes(4)).'-'.basename($jalur);
        copy($jalur, $salinan);

        return $this->sebagaiStudio($this->sa)->withHeader('Accept', 'application/json')->post('/api/studio/workbook/impor', [
            'alasan' => 'Uji sandi berkas',
            'kunci_jenis' => 'uji:sandi',
            'berkas' => new UploadedFile($salinan, basename($jalur), null, null, true),
        ] + $tambah);
    }

    public function test_impor_terkunci_sandi_berkas_benar_salah_dan_hilang(): void
    {
        $berkas = $this->buatXlsxHitung('Terkunci Sandi Berkas.xlsx', self::SANDI_UJI);

        $this->unggahImpor($berkas, ['sandi_berkas' => ''])->assertStatus(422)->assertJsonPath('kode', 'sandi_berkas_wajib');
        $this->unggahImpor($berkas)->assertStatus(422)->assertJsonPath('kode', 'sandi_diperlukan'); // perilaku lama utuh

        $salah = $this->unggahImpor($berkas, ['sandi_berkas' => 'bukan-sandinya-zzz'])->assertStatus(422)->assertJsonPath('kode', 'sandi_berkas_salah');
        $this->assertStringNotContainsString('bukan-sandinya-zzz', (string) $salah->getContent());
        $this->assertSame(0, WorkbookMaster::query()->count());

        $benar = $this->unggahImpor($berkas, ['sandi_berkas' => self::SANDI_UJI])->assertCreated();
        $this->assertStringNotContainsString(self::SANDI_UJI, (string) $benar->getContent());
        $this->assertSame(1, WorkbookMaster::query()->count());
    }

    public function test_impor_berkas_polos_tidak_berubah_dengan_atau_tanpa_sandi_berkas(): void
    {
        $polos = $this->buatXlsxHitung('Polos Sandi Berkas.xlsx');

        $this->unggahImpor($polos)->assertCreated();
        $this->unggahImpor($polos, ['sandi_berkas' => ''])->assertOk()->assertJsonPath('data.status', 'sudah_ada');
        $this->assertSame(1, WorkbookMaster::query()->count());
    }

    private function bukaTerkunci(string $jalur, ?string $sandi = null, bool $kirimSandi = true): TestResponse
    {
        $salinan = $this->folderUji.DIRECTORY_SEPARATOR.'buka-'.bin2hex(random_bytes(4)).'-'.basename($jalur);
        copy($jalur, $salinan);
        $isi = ['berkas' => new UploadedFile($salinan, basename($jalur), null, null, true)];

        if ($kirimSandi) {
            $isi['sandi_berkas'] = $sandi;
        }

        return $this->sebagaiStudio($this->sa)->withHeader('Accept', 'application/json')->post('/api/studio/excel/buka-terkunci', $isi);
    }

    public function test_buka_terkunci_benar_salah_hilang_dan_tidak_menyimpan_apa_pun(): void
    {
        $polos = $this->buatXlsxHitung('Asal Polos.xlsx');
        $terkunci = $this->buatXlsxHitung('Asal Terkunci.xlsx', self::SANDI_UJI);
        $this->assertTrue(PembacaXlsmWorkbook::bersandi($terkunci));

        $this->bukaTerkunci($terkunci, null, false)->assertStatus(422)->assertJsonPath('kode', 'sandi_berkas_wajib');
        $this->bukaTerkunci($terkunci, '')->assertStatus(422)->assertJsonPath('kode', 'sandi_berkas_wajib');
        $salah = $this->bukaTerkunci($terkunci, 'bukan-sandinya-zzz')->assertStatus(422)->assertJsonPath('kode', 'sandi_berkas_salah');
        $this->assertStringNotContainsString('bukan-sandinya-zzz', (string) $salah->getContent());

        $r = $this->bukaTerkunci($terkunci, self::SANDI_UJI)->assertOk();
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $r->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="berkas-terbuka.xlsx"', $r->headers->get('Content-Disposition'));
        $byte = (string) $r->getContent();
        $this->assertSame('PK', substr($byte, 0, 2), 'hasilnya paket ZIP/OOXML polos');

        // Berkas polos dikembalikan apa adanya.
        $this->assertSame(file_get_contents($polos), (string) $this->bukaTerkunci($polos, null)->assertOk()->getContent());

        $this->assertSame(0, WorkbookMaster::query()->count(), 'tidak ada yang disimpan sebagai master');
        $this->assertSame([], glob(PembacaXlsmWorkbook::akarTemp().DIRECTORY_SEPARATOR.'impor-*') ?: [], 'temp privat bersih');
        $this->assertStringNotContainsString(self::SANDI_UJI, (string) (is_file(storage_path('logs/laravel.log')) ? file_get_contents(storage_path('logs/laravel.log')) : ''));
    }

    public function test_buka_terkunci_bukan_excel_422(): void
    {
        $palsu = $this->folderUji.DIRECTORY_SEPARATOR.'palsu.xlsx';
        file_put_contents($palsu, 'bukan excel sama sekali');
        $this->bukaTerkunci($palsu, 'apa-saja')->assertStatus(422)->assertJsonPath('kode', 'berkas_bukan_ooxml');
    }
}
