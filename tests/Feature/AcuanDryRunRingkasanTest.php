<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuanVersi;
use App\Support\JsonKanonik;
use App\Support\RingkasanAcuanDryRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `acuan:impor-awal --dry-run --ringkasan-json=` dan blok `acuan_dry_run` di
 * GET /api/health: satu-satunya cara melihat keadaan data acuan produksi tanpa
 * shell (Render Free) dan tanpa menulis ke database.
 */
class AcuanDryRunRingkasanTest extends TestCase
{
    use RefreshDatabase;

    private string $berkas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->berkas = tempnam(sys_get_temp_dir(), 'acuan-dry-').'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->berkas);
        @unlink(RingkasanAcuanDryRun::path());
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function ringkasan(array $param = ['profil' => 'micrometer']): array
    {
        Artisan::call('acuan:impor-awal', $param + ['--dry-run' => true, '--ringkasan-json' => $this->berkas]);

        return json_decode((string) file_get_contents($this->berkas), true, 16, JSON_THROW_ON_ERROR);
    }

    public function test_paket_belum_ada_berstatus_akan_dibuat(): void
    {
        $org = Organization::factory()->create();

        $r = $this->ringkasan();

        $this->assertSame(0, $r['kode']);
        $this->assertSame(['paket_baru' => 1, 'versi_baru' => 1, 'sama' => 0, 'galat' => 0], $r['hitung']);
        $this->assertSame('akan_dibuat', $r['paket'][0]['status']);
        $this->assertSame('micrometer', $r['paket'][0]['profil']);
        $this->assertSame($org->id, $r['paket'][0]['organisasi_id']);
        $this->assertSame(12, strlen($r['paket'][0]['sha12']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT[\d:]+Z$/', $r['selesai']);
        $this->assertSame(0, DB::table('paket_acuan')->count(), 'dry-run tidak boleh menulis');
    }

    public function test_versi_satu_sama_berstatus_sama(): void
    {
        Organization::factory()->create();
        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer'])->assertExitCode(0);

        $r = $this->ringkasan();

        $this->assertSame(0, $r['kode']);
        $this->assertSame(1, $r['hitung']['sama']);
        $this->assertSame('sama', $r['paket'][0]['status']);
    }

    public function test_versi_satu_beda_berstatus_beda_dan_kode_satu(): void
    {
        Organization::factory()->create();
        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer'])->assertExitCode(0);
        $isi = PaketAcuanVersi::query()->sole()->isiTerurai();
        $isi['balok_ukur']['2.5'] = 2.50015;
        $lain = JsonKanonik::serialisasi($isi);
        DB::table('paket_acuan_versi')->update(['isi' => $lain, 'isi_sha256' => JsonKanonik::sha256($lain)]);

        $r = $this->ringkasan();

        $this->assertSame(1, $r['kode']);
        $this->assertSame(1, $r['hitung']['galat']);
        $this->assertSame('beda', $r['paket'][0]['status']);
        $this->assertSame(substr(JsonKanonik::sha256($lain), 0, 12), $r['paket'][0]['sha12_db']);
        $this->assertStringNotContainsString('balok_ukur', (string) file_get_contents($this->berkas), 'isi data tidak boleh ikut');
    }

    public function test_versi_satu_hash_tersimpan_rusak_berstatus_galat(): void
    {
        Organization::factory()->create();
        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer'])->assertExitCode(0);
        DB::table('paket_acuan_versi')->update(['isi_sha256' => str_repeat('0', 64)]);

        $r = $this->ringkasan();

        $this->assertSame(1, $r['kode']);
        $this->assertSame('galat', $r['paket'][0]['status']);
    }

    public function test_ringkasan_json_ditolak_tanpa_dry_run(): void
    {
        Organization::factory()->create();

        $kode = Artisan::call('acuan:impor-awal', ['profil' => 'micrometer', '--ringkasan-json' => $this->berkas]);

        $this->assertSame(1, $kode);
        $this->assertSame(0, DB::table('paket_acuan')->count(), 'tanpa --dry-run tidak boleh menulis apa pun');
        $this->assertFalse(is_file($this->berkas) && filesize($this->berkas) > 0);
    }

    public function test_health_menampilkan_blok_dari_berkas(): void
    {
        Organization::factory()->create();
        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer'])->assertExitCode(0);
        DB::table('paket_acuan_versi')->update(['isi_sha256' => str_repeat('0', 64)]);
        Artisan::call('acuan:impor-awal', ['profil' => 'micrometer', '--dry-run' => true, '--ringkasan-json' => RingkasanAcuanDryRun::path()]);

        $resp = $this->getJson('/api/health')->assertJsonPath('acuan_dry_run.ada', true)
            ->assertJsonPath('acuan_dry_run.kode', 1)
            ->assertJsonPath('acuan_dry_run.hitung.galat', 1);

        $beda = $resp->json('acuan_dry_run.beda');
        $this->assertSame(['micrometer#'.Organization::query()->value('id').':galat'], $beda);
        $this->assertStringNotContainsString('"status":"ok"', json_encode($resp->json('acuan_dry_run')));
    }

    public function test_health_berkas_hilang_atau_rusak_ada_false(): void
    {
        @unlink(RingkasanAcuanDryRun::path());
        $this->getJson('/api/health')->assertJsonPath('acuan_dry_run', ['ada' => false]);

        file_put_contents(RingkasanAcuanDryRun::path(), '{bukan json');
        $this->getJson('/api/health')->assertJsonPath('acuan_dry_run', ['ada' => false]);

        file_put_contents(RingkasanAcuanDryRun::path(), '[1,2]');
        $this->getJson('/api/health')->assertJsonPath('acuan_dry_run', ['ada' => false]);
    }
}
