<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Support\JsonKanonik;
use App\Support\Simulasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Organisasi SIMULASI punya data acuan versi 1 sendiri (tahap `alat` penyiap simulasi)
 * supaya suntingan Studio bisa diuji di sana; lab sungguhan tidak tersentuh dan
 * `acuan:impor-awal` tanpa --organisasi tetap melewati SIMULASI.
 */
class SimulasiAcuanTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-uji-simulasi-yang-cukup-panjang';

    private const JUMLAH = ['super_admin' => 1, 'admin' => 2, 'teknisi' => 3, 'pelanggan' => 3, 'alat' => 5, 'sesi' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Simulasi::lupakan();
        SumberAcuan::lupakanCache();
        config(['simulasi.token' => self::TOKEN]);
    }

    private function siapkan(string $tahap): array
    {
        return $this->json('POST', '/api/simulasi/siapkan', ['tahap' => $tahap, 'potongan' => 10, ...self::JUMLAH], ['X-Simulasi-Token' => self::TOKEN])
            ->assertOk()->json('data');
    }

    public function test_tahap_alat_menanam_versi_1_hanya_di_simulasi_dan_idempoten(): void
    {
        $asli = Organization::factory()->create();
        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer', '--organisasi' => $asli->id])->assertSuccessful();
        $asliSebelum = PaketAcuanVersi::query()->where('organization_id', $asli->id)->count();

        $this->siapkan('akun');
        $sim = Simulasi::organisasi();
        $this->assertNotNull($sim);
        $this->assertSame(0, PaketAcuan::query()->where('organization_id', $sim->id)->count());

        $hasil = $this->siapkan('alat');
        $this->assertTrue($hasil['acuan']['dibuat']);
        $this->assertFalse($hasil['acuan']['galat']);

        $butuh = count(app(CalibrationProfileRegistry::class)->paketAcuan());
        $this->assertSame($butuh, PaketAcuan::query()->where('organization_id', $sim->id)->count());

        $v1 = PaketAcuanVersi::query()->where('organization_id', $sim->id)->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', 'micrometer'))->sole();
        $this->assertSame(1, (int) $v1->nomor_versi);
        $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $v1->status);
        $this->assertSame(
            JsonKanonik::sha256(JsonKanonik::dariTeks((string) file_get_contents(base_path('database/data/tabel-standar-micrometer.json')))),
            JsonKanonik::sha256((string) $v1->isi),
        );

        // Idempoten: panggilan kedua tidak menambah apa pun.
        $jumlah = PaketAcuanVersi::query()->where('organization_id', $sim->id)->count();
        $lagi = $this->siapkan('alat');
        $this->assertFalse($lagi['acuan']['dibuat']);
        $this->assertSame($jumlah, PaketAcuanVersi::query()->where('organization_id', $sim->id)->count());

        // Lab sungguhan tidak tersentuh.
        $this->assertSame($asliSebelum, PaketAcuanVersi::query()->where('organization_id', $asli->id)->count());
        $this->assertSame(1, PaketAcuan::query()->where('organization_id', $asli->id)->count());
    }

    public function test_impor_awal_bawaan_tetap_melewati_simulasi(): void
    {
        $asli = Organization::factory()->create();
        $this->siapkan('akun');
        $sim = Simulasi::organisasi();

        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer'])->assertSuccessful();

        $this->assertSame(1, PaketAcuan::query()->where('organization_id', $asli->id)->count());
        $this->assertSame(0, PaketAcuan::query()->where('organization_id', $sim->id)->count());
    }
}
