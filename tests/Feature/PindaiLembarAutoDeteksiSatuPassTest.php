<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Foto TANPA `kode_profil` di mode 1-pass: profil dikenali dari transkripsi pertama, lalu peta field dijalankan di
 * request yang SAMA (HP tidak pernah mengirim ulang). Gemini selalu di-fake; ini membuktikan pipa server, bukan
 * akurasi tulisan tangan.
 */
class PindaiLembarAutoDeteksiSatuPassTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pindai-lembar';

    private User $teknisi;

    private int $nomorFoto = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.api_key' => 'kunci-uji',
            'services.gemini.pindai_model' => 'gemini-3.5-flash-lite',
            'services.gemini.pindai_model_standar' => 'gemini-3.8-flash',
            'services.gemini.pindai_eskalasi' => true,
            'services.gemini.pindai_langsung_standar' => [],
            'services.gemini.pindai_eskalasi_min_terpetakan' => 0.8,
            'services.gemini.pindai_eskalasi_maks_ragu' => 0.2,
            'services.gemini.pindai_satu_pass' => true,
            'services.gemini.kuota_harian' => 100000,
            'services.gemini.kuota_bulanan' => 100000,
            'services.gemini.baca_ganda' => false,
            'services.gemini.pindai_semantik' => true,
            'services.gemini.pindai_baca_ulang' => false,
            'services.gemini.maks_paralel' => 3,
        ]);
        Cache::flush();
        $org = Organization::factory()->create();
        $this->teknisi = User::factory()->create(['role' => User::ROLE_TEKNISI, 'organization_id' => $org->id]);
    }

    private function balasan(array $isi): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($isi)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]];
    }

    private function skema(): array
    {
        return app(SkemaLembarPindai::class)->dariProfil(app(CalibrationProfileRegistry::class)->untukKode('autoclave'));
    }

    private function jawabanDari(int $cadaTerpetakan = 100): array
    {
        $f = [];
        $no = 0;
        foreach ($this->skema()['field'] as $fd) {
            $raw = match ($fd['tipe']) {
                'angka' => '1'.(++$no).',50',
                // Field pilihan hanya menerima salah satu opsi yang tercetak persis.
                'pilihan' => $fd['opsi'][0]['label'],
                default => 'Teks '.(++$no),
            };
            $f[] = ['k' => $fd['key'], 'raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [10, 10, 40, 90]];
        }
        foreach (PembacaSemantik::rencanaSlot($this->skema()) as $s) {
            $f[] = ['k' => $s['id'], 'raw' => (10 + (++$no % 80)).',50', 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [100, 100, 130, 180]];
        }
        $salah = (int) round(count($f) * (100 - $cadaTerpetakan) / 100);
        for ($i = 0; $i < $salah; $i++) {
            $f[$i]['k'] = '#999999'.$i;
        }

        return ['bk' => false, 'a' => '', 't' => '', 'f' => $f, 'tb' => []];
    }

    /** Transkripsi (pass utama) mengenali Autoclave; semantik: lite menjawab `$lite`, standar `$standar` (null = HTTP 500). */
    private function fake(?array $lite, ?array $standar = null, string $nama = 'Autoclave'): void
    {
        Http::fake(function (PermintaanHttp $r) use ($lite, $standar, $nama) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (! str_contains($sistem, 'TARGET SCHEMA')) {
                return Http::response($this->balasan([
                    'a' => $nama, 't' => $nama === 'Autoclave' ? 'SIDIK-FM-CAL-0539_Rev.4' : null, 'i' => [['No. Seri', 'SN-1']],
                    'tb' => [['j' => 'Pembacaan', 'k' => ['Titik', 'Bacaan 1'], 'b' => [['4,00', '4,01']]]],
                ]));
            }
            $isi = str_contains($r->url(), 'gemini-3.8-flash') ? $standar : $lite;

            return $isi === null ? Http::response('', 500) : Http::response($this->balasan($isi));
        });
    }

    /** @return list<string> model per panggilan, berurutan */
    private function model(): array
    {
        return collect(Http::recorded())->map(fn ($p) => str_contains($p[0]->url(), 'gemini-3.8-flash') ? '3.8' : 'lite')->all();
    }

    private function kirim(): TestResponse
    {
        return $this->actingAs($this->teknisi->fresh())->post(self::URL, [
            'foto' => UploadedFile::fake()->image('lembar.jpg', 800 + ++$this->nomorFoto, 1100),
        ], ['Accept' => 'application/json']);
    }

    public function test_profil_terdeteksi_semantik_terisi_di_request_yang_sama_dua_panggilan(): void
    {
        $this->fake($this->jawabanDari());

        $res = $this->kirim()->assertOk();

        $this->assertSame(['lite', 'lite'], $this->model());
        $res->assertJsonPath('data.kode_profil_terdeteksi', 'autoclave');
        $res->assertJsonPath('data.semantik.profil', 'autoclave');
        $this->assertNotEmpty($res->json('data.semantik.bidang'));
    }

    public function test_pemetaan_buruk_eskalasi_ke_standar(): void
    {
        $this->fake($this->jawabanDari(50), $this->jawabanDari());

        $res = $this->kirim()->assertOk();

        $this->assertSame(['lite', 'lite', '3.8'], $this->model());
        $res->assertJsonPath('data.model', 'gemini-3.8-flash');
        $res->assertJsonPath('data.kode_profil_terdeteksi', 'autoclave');
        $this->assertNotEmpty($res->json('data.semantik.bidang'));
    }

    public function test_semantik_gagal_sel_transkripsi_tetap_kembali_dan_tidak_disimpan(): void
    {
        $this->fake(null, null);

        foreach ([1, 2] as $_) {
            $res = $this->actingAs($this->teknisi->fresh())->post(self::URL, ['foto' => UploadedFile::fake()->image('lembar.jpg', 777, 1100)], ['Accept' => 'application/json'])->assertOk();
            $this->assertNull($res->json('data.semantik'));
            $this->assertSame('4,00', $res->json('data.tabel.0.baris.0.0.teks'));
            $this->assertSame('autoclave', $res->json('data.kode_profil_terdeteksi'));
        }
        // Tidak di-cache: foto yang sama mencoba lagi (2 x [transkripsi + semantik lite + eskalasi standar]).
        $this->assertGreaterThanOrEqual(4, count($this->model()));
    }

    public function test_profil_tak_dikenal_satu_panggilan_tanpa_semantik(): void
    {
        $this->fake($this->jawabanDari(), null, 'Alat Tak Dikenal XYZ');

        $res = $this->kirim()->assertOk();

        $this->assertSame(['lite'], $this->model());
        $this->assertNull($res->json('data.kode_profil_terdeteksi'));
        $this->assertArrayNotHasKey('semantik', $res->json('data'));
    }

    public function test_kuota_semantik_habis_transkripsi_saja(): void
    {
        // Jatah 1: dipakai reservasi pass utama; langkah semantik tidak kebagian.
        config(['services.gemini.kuota_harian' => 1, 'services.gemini.kuota_bulanan' => 0]);
        $this->fake($this->jawabanDari(), $this->jawabanDari());

        $res = $this->kirim()->assertOk();

        $this->assertSame(['lite'], $this->model());
        $this->assertNull($res->json('data.semantik'));
        $this->assertSame('4,00', $res->json('data.tabel.0.baris.0.0.teks'));
    }
}
