<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\ImporWorkbook;
use App\Services\Studio\Workbook\KunciJenisWorkbook;
use App\Services\Studio\Workbook\PembacaXlsmWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * `GET /api/studio/workbook/{id}/berkas` — byte berkas Excel asli untuk penambal sel Studio.
 */
class StudioBerkasAsliTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private Organization $lab1;

    private WorkbookMaster $wb;

    private string $asli;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        SumberModelHitung::lupakan();
        $this->siapkanFolderUji();
        $this->lab1 = Organization::factory()->create();
        $this->asli = $this->buatXlsxHitung();
        $this->artisan('studio:impor-workbook', ['--xlsm' => [$this->asli], '--organisasi' => (string) $this->lab1->id, '--oleh' => $this->olehLab($this->lab1)])->assertSuccessful();
        $this->wb = WorkbookMaster::query()->sole();
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    private function pengguna(Organization $lab, string $role): User
    {
        return User::factory()->create(['organization_id' => $lab->id, 'role' => $role, 'status' => User::STATUS_AKTIF]);
    }

    public function test_pemilik_super_admin_menerima_byte_identik_dan_tersimpan_terenkripsi_di_disk(): void
    {
        $this->assertStringEndsWith(ImporWorkbook::AKHIRAN_TERENKRIPSI_APLIKASI, (string) $this->wb->berkas_path);
        $this->assertNotSame(hash_file('sha256', $this->asli), hash('sha256', (string) Storage::disk('local')->get((string) $this->wb->berkas_path)), 'di disk terenkripsi');

        $user = $this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN);
        $r = $this->sebagaiStudio($user)->get("/api/studio/workbook/{$this->wb->id}/berkas")->assertOk();

        $this->assertSame(hash_file('sha256', $this->asli), hash('sha256', $r->getContent()));
        $r->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $r->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString('attachment; filename=', (string) $r->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Lembar Hitung Uji.xlsx', (string) $r->headers->get('Content-Disposition'));
        $this->assertFalse($r->headers->has('X-Sidik-Perlu-Sandi'));
    }

    public function test_berkas_bersandi_pemilik_dikirim_apa_adanya_dengan_header_perlu_sandi(): void
    {
        $byte = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".random_bytes(64);
        Storage::disk('local')->put('workbook-master/uji/bersandi.xlsm', $byte);
        $this->wb->forceFill(['berkas_path' => 'workbook-master/uji/bersandi.xlsm', 'berkas_terenkripsi' => true, 'nama' => 'Master Uji.xlsm'])->save();

        $r = $this->sebagaiStudio($this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN))->get("/api/studio/workbook/{$this->wb->id}/berkas")->assertOk();

        $this->assertSame($byte, $r->getContent());
        $r->assertHeader('X-Sidik-Perlu-Sandi', '1');
        $r->assertHeader('Content-Type', 'application/vnd.ms-excel.sheet.macroEnabled.12');
    }

    public function test_lab_lain_404(): void
    {
        $this->sebagaiStudio($this->pengguna(Organization::factory()->create(), User::ROLE_SUPER_ADMIN))
            ->getJson("/api/studio/workbook/{$this->wb->id}/berkas")->assertNotFound();
        $this->assertSame(0, AuditLog::query()->where('action', AuditLog::ACTION_BERKAS_DIUNDUH)->count());
    }

    public function test_viewer_403_tanpa_token_401(): void
    {
        $uri = "/api/studio/workbook/{$this->wb->id}/berkas";

        // Admin & teknisi ikut kerja bareng (15 Des 2026): yang tetap ditolak viewer.
        foreach ([User::ROLE_VIEWER] as $role) {
            $this->sebagaiStudio($this->pengguna($this->lab1, $role))->getJson($uri)->assertForbidden();
            $this->app['auth']->forgetGuards();
        }

        $this->getJson($uri)->assertUnauthorized();
    }

    public function test_master_csv_409_berkas_asli_tidak_ada(): void
    {
        $csv = WorkbookMaster::create([
            'organization_id' => $this->lab1->id,
            'nama' => 'Master CSV',
            'sumber' => WorkbookMaster::SUMBER_CSV,
            'sha256' => str_repeat('d', 64),
            'ukuran' => 1,
            'jumlah_lembar' => 1,
        ]);

        $this->sebagaiStudio($this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN))
            ->getJson("/api/studio/workbook/{$csv->id}/berkas")
            ->assertStatus(409)->assertJsonPath('kode', 'berkas_asli_tidak_ada');
    }

    public function test_nama_berkas_dengan_spasi_persen_kutip_garis_miring_dan_non_ascii_tidak_500(): void
    {
        $nama = 'Master "Uji" 50% a/b ünï.xlsx';
        $this->wb->forceFill(['nama' => $nama])->save();

        $r = $this->sebagaiStudio($this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN))->get("/api/studio/workbook/{$this->wb->id}/berkas")->assertOk();

        $kepala = (string) $r->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment; filename=', $kepala);
        $this->assertStringContainsString("filename*=utf-8''", $kepala);
        $this->assertStringContainsString(rawurlencode('ünï'), $kepala);
        $this->assertSame(hash_file('sha256', $this->asli), hash('sha256', $r->getContent()));
    }

    /** Master terenkripsi lewat jalur impor asli (enkripsi_ulang), bukan fixture buatan. */
    private function masterBersandi(User $user, string $nama = 'Master Bersandi Uji.xlsx'): WorkbookMaster
    {
        $polos = $this->buatXlsxHitung($nama);
        $salinan = $this->folderUji.DIRECTORY_SEPARATOR.'unggah-'.$nama;
        copy($polos, $salinan);
        $r = $this->sebagaiStudio($user)->withHeader('Accept', 'application/json')->post('/api/studio/workbook/impor', [
            'alasan' => 'Master bersandi uji', 'sandi' => self::SANDI_UJI, 'enkripsi_ulang' => '1',
            'kunci_jenis' => KunciJenisWorkbook::dari(null, null, basename($polos)),
            'berkas' => new UploadedFile($salinan, basename($polos), null, null, true),
        ])->assertCreated();
        $this->app['auth']->forgetGuards();

        return WorkbookMaster::query()->findOrFail((int) $r->json('data.id'));
    }

    public function test_post_berkas_mendekripsi_di_server_dan_mengirim_paket_polos(): void
    {
        $user = $this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN);
        $wb = $this->masterBersandi($user);
        $uri = "/api/studio/workbook/{$wb->id}/berkas";

        // GET tetap mengirim paket OLE apa adanya + penanda.
        $get = $this->sebagaiStudio($user)->get($uri)->assertOk()->assertHeader('X-Sidik-Perlu-Sandi', '1');
        $this->assertTrue(str_starts_with($get->getContent(), PembacaXlsmWorkbook::MAGIC_OLE));
        $this->app['auth']->forgetGuards();

        $r = $this->sebagaiStudio($user)->post($uri, ['sandi' => self::SANDI_UJI])->assertOk();
        $this->assertSame(hash_file('sha256', $this->folderUji.DIRECTORY_SEPARATOR.'Master Bersandi Uji.xlsx'), hash('sha256', $r->getContent()));
        $r->assertHeader('Cache-Control', 'no-store, private');
        $r->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertFalse($r->headers->has('X-Sidik-Perlu-Sandi'));
        $this->assertStringContainsString('Master Bersandi Uji.xlsx', (string) $r->headers->get('Content-Disposition'));
        $this->assertSame([], $this->isiTemp(), 'temp privat dekripsi tidak tersisa');

        $baris = AuditLog::query()->where('action', AuditLog::ACTION_BERKAS_DIUNDUH)->where('entity_id', $wb->id)->orderByDesc('id')->firstOrFail();
        $this->assertTrue($baris->new_data['didekripsi']);
        $this->assertStringNotContainsString(self::SANDI_UJI, (string) json_encode(AuditLog::query()->get()->map->getAttributes()->all()));
    }

    public function test_post_berkas_sandi_salah_kosong_dan_izin_tanpa_kebocoran_sandi(): void
    {
        $user = $this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN);
        $wb = $this->masterBersandi($user);
        $uri = "/api/studio/workbook/{$wb->id}/berkas";

        $salah = $this->sebagaiStudio($user)->postJson($uri, ['sandi' => 'sandi-salah-zzz'])
            ->assertStatus(422)->assertJsonPath('kode', 'sandi_workbook_salah');
        $this->assertStringNotContainsString('sandi-salah-zzz', (string) $salah->getContent());
        $this->sebagaiStudio($user)->postJson($uri, [])->assertStatus(422)->assertJsonPath('kode', 'sandi_diperlukan');
        $this->assertSame(0, AuditLog::query()->where('action', AuditLog::ACTION_BERKAS_DIUNDUH)->count(), 'gagal tidak diaudit sebagai unduhan');
        $this->assertSame([], $this->isiTemp());
        $log = storage_path('logs/laravel.log');
        $this->assertStringNotContainsString(self::SANDI_UJI, is_file($log) ? (string) file_get_contents($log) : '');
        $this->app['auth']->forgetGuards();

        $this->sebagaiStudio($this->pengguna(Organization::factory()->create(), User::ROLE_SUPER_ADMIN))
            ->postJson($uri, ['sandi' => self::SANDI_UJI])->assertNotFound();
        $this->app['auth']->forgetGuards();

        // Admin & teknisi ikut kerja bareng (15 Des 2026): yang tetap ditolak viewer.
        foreach ([User::ROLE_VIEWER] as $role) {
            $this->sebagaiStudio($this->pengguna($this->lab1, $role))->postJson($uri, ['sandi' => self::SANDI_UJI])->assertForbidden();
            $this->app['auth']->forgetGuards();
        }

        $this->postJson($uri, ['sandi' => self::SANDI_UJI])->assertUnauthorized();
    }

    public function test_post_berkas_master_csv_409(): void
    {
        $csv = WorkbookMaster::create([
            'organization_id' => $this->lab1->id, 'nama' => 'Master CSV', 'sumber' => WorkbookMaster::SUMBER_CSV,
            'sha256' => str_repeat('e', 64), 'ukuran' => 1, 'jumlah_lembar' => 1,
        ]);

        $this->sebagaiStudio($this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN))
            ->postJson("/api/studio/workbook/{$csv->id}/berkas", ['sandi' => 'x'])->assertStatus(409)->assertJsonPath('kode', 'berkas_asli_tidak_ada');
    }

    public function test_unduhan_diaudit_tanpa_isi(): void
    {
        $user = $this->pengguna($this->lab1, User::ROLE_SUPER_ADMIN);
        $this->sebagaiStudio($user)->get("/api/studio/workbook/{$this->wb->id}/berkas")->assertOk();

        $baris = AuditLog::query()->where('action', AuditLog::ACTION_BERKAS_DIUNDUH)->sole();
        $this->assertSame($user->id, (int) $baris->changed_by);
        $this->assertSame($this->wb->id, (int) $baris->entity_id);
        $this->assertSame('workbook_master', $baris->entity_type);
        $this->assertSame($this->lab1->id, (int) $baris->organization_id);
        $this->assertSame($this->wb->sha256, $baris->new_data['sha256']);
        $this->assertSame(filesize($this->asli), $baris->new_data['ukuran']);
        $this->assertSame(['sha256', 'ukuran', 'perlu_sandi'], array_keys($baris->new_data));
    }
}
