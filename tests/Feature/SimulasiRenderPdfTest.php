<?php

namespace Tests\Feature;

use App\Jobs\GenerateCertificate;
use App\Models\Certificate;
use App\Models\DeviceToken;
use App\Models\Organization;
use App\Models\User;
use App\Services\Push\PengirimPush;
use App\Services\Simulasi\PenyiapSimulasi;
use App\Support\Simulasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\JalurPelanggan;
use Tests\TestCase;

/**
 * Sertifikat organisasi SIMULASI dirender jadi PDF sungguhan (11 Des 2026),
 * tetap bertanda organisasi simulasi, tanpa surel/push, dan ikut terhapus saat
 * `bersihkan`.
 */
class SimulasiRenderPdfTest extends TestCase
{
    use JalurPelanggan, RefreshDatabase;

    private const TOKEN = 'token-uji-simulasi-yang-cukup-panjang';

    private const JUMLAH = ['super_admin' => 1, 'admin' => 2, 'teknisi' => 3, 'pelanggan' => 3, 'alat' => 25, 'sesi' => 20];

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanJalurPelanggan();
        Storage::fake('local');
        Storage::fake('arsip');
        Simulasi::lupakan();
        Organization::factory()->create();
        config(['simulasi.token' => self::TOKEN]);
    }

    private function api(string $uri, array $data = [])
    {
        return $this->postJson($uri, $data, ['X-Simulasi-Token' => self::TOKEN]);
    }

    private function siapkan(): void
    {
        $this->api('/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH])->assertOk();
        do {
            $r = $this->api('/api/simulasi/siapkan', ['tahap' => 'alat', 'potongan' => 10, ...self::JUMLAH])->assertOk()->json('data');
        } while (! $r['selesai']);
        do {
            $r = $this->api('/api/simulasi/siapkan', ['tahap' => 'sesi', 'potongan' => 8, ...self::JUMLAH])->assertOk()->json('data');
        } while (! $r['selesai']);
    }

    private function sertifikatSim()
    {
        return Certificate::query()->where('organization_id', Simulasi::organisasi()->id);
    }

    public function test_sertifikat_simulasi_dirender_pdf_asli_tanpa_surel_atau_notifikasi(): void
    {
        // Tanpa fake notifikasi/surel: yang diuji justru pagar sungguhannya.
        $pengirim = new class implements PengirimPush
        {
            public int $terkirim = 0;

            public function kirim(DeviceToken $perangkat, string $judul, string $isi, array $data = []): bool
            {
                $this->terkirim++;

                return true;
            }

            public function tokenMati(): bool
            {
                return false;
            }
        };
        $this->app->instance(PengirimPush::class, $pengirim);
        $this->app->make(ChannelManager::class)->forgetDrivers();

        $this->siapkan();

        $adminSim = User::query()->where('organization_id', Simulasi::organisasiId())->where('role', User::ROLE_ADMIN)->firstOrFail();
        DeviceToken::query()->create(['user_id' => $adminSim->id, 'token' => 'tok-sim', 'platform' => 'android', 'aplikasi' => DeviceToken::aplikasiUntuk($adminSim)]);

        $terbit = $this->sertifikatSim()->where('status', Certificate::STATUS_TERBIT)->get();
        $this->assertCount(PenyiapSimulasi::MAKS_DISETUJUI, $terbit);

        foreach ($terbit as $s) {
            $this->assertNotNull($s->pdf_path);
            Storage::disk('arsip')->assertExists($s->pdf_path);
            $this->assertStringStartsWith('%PDF', Storage::disk('arsip')->get($s->pdf_path));
            $this->assertTrue(Simulasi::adalahOrganisasi($s->organization));
        }

        $this->assertSame(0, $pengirim->terkirim, 'push simulasi harus ditahan');
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages(), 'tidak ada surel ke siapa pun');
    }

    public function test_pelanggan_dan_staf_organisasi_simulasi_bisa_mengunduh_pdf(): void
    {
        $this->siapkan();
        $s = $this->sertifikatSim()->where('status', Certificate::STATUS_TERBIT)->firstOrFail();
        $admin = User::query()->where('organization_id', $s->organization_id)->where('role', User::ROLE_ADMIN)->firstOrFail();

        $this->actingAs($admin)->get("/api/certificates/{$s->id}/download")->assertOk();
    }

    public function test_pelanggan_simulasi_mengunduh_pdf_lewat_api_pelanggan(): void
    {
        $this->siapkan();
        $s = $this->sertifikatSim()->where('status', Certificate::STATUS_TERBIT)->firstOrFail();
        $customerId = $s->session->equipment->customer_id;
        $userId = DB::table('customer_members')->where('customer_id', $customerId)->value('user_id');
        $pelanggan = User::query()->findOrFail($userId);
        $this->assertTrue(Simulasi::adalahPengguna($pelanggan));

        $this->permintaanBaru();
        $respons = $this->withHeaders($this->bearer($pelanggan) + ['X-Perusahaan-Id' => (string) $customerId])
            ->getJson("/api/pelanggan/v1/sertifikat/{$s->id}/unduh")->assertOk();

        $this->assertStringStartsWith('%PDF', $respons->streamedContent());
    }

    public function test_subset_render_maks_membatasi_sisanya_diparkir(): void
    {
        config(['simulasi.render_maks' => 1]);

        $this->siapkan();

        $this->assertSame(1, $this->sertifikatSim()->whereNotNull('pdf_path')->count());
        $this->assertSame(PenyiapSimulasi::MAKS_DISETUJUI - 1, $this->sertifikatSim()
            ->where('status', Certificate::STATUS_MENUNGGU_GENERATE)->count());
    }

    public function test_saklar_mati_kembali_diparkir_di_antrean_simulasi(): void
    {
        config(['simulasi.render_pdf' => false]);
        Queue::fake();

        $this->siapkan();

        Queue::assertPushedOn(Simulasi::ANTREAN, GenerateCertificate::class);
        Queue::assertNotPushed(GenerateCertificate::class, fn ($j) => $j->queue !== Simulasi::ANTREAN);
    }

    public function test_job_simulasi_aktif_di_antrean_biasa_dengan_pembatas_laju(): void
    {
        Queue::fake();
        $this->siapkan();

        Queue::assertPushed(GenerateCertificate::class, fn (GenerateCertificate $j) => $j->queue === null && count($j->middleware()) === 1);
    }

    public function test_bersihkan_menghapus_pdf_simulasi_dari_penyimpanan(): void
    {
        $this->siapkan();
        $paths = $this->sertifikatSim()->whereNotNull('pdf_path')->pluck('pdf_path')->all();
        $this->assertNotEmpty($paths);
        foreach ($paths as $p) {
            Storage::disk('arsip')->assertExists($p);
        }

        $this->api('/api/simulasi/bersihkan')->assertOk();

        foreach ($paths as $p) {
            Storage::disk('arsip')->assertMissing($p);
        }
        $this->assertSame(0, DB::table('certificates')->where('organization_id', Simulasi::organisasi()->id)->count());
    }
}
