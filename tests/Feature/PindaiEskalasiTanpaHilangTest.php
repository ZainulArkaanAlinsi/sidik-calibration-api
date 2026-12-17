<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Pindai 1-pass: apa yang SUDAH dibaca model pindai (lite) tidak pernah hilang. Eskalasi ke model standar yang gagal
 * (HTTP 5xx / waktu habis) = hasil lite dipakai; lite yang gagal 429/5xx = model standar jadi cadangan; pemetaan
 * miskin = tulisan yang tak menemukan field tetap kembali (ragu). Gemini selalu di-fake.
 */
class PindaiEskalasiTanpaHilangTest extends TestCase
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

    /** @param  array<string, mixed>  $isi */
    private function balasan(array $isi): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($isi)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]];
    }

    /**
     * Jawaban semantik lite: tabel pH dengan kolom "Beban (g)" yang tak dikenal skema (nilainya tertulis tapi tak
     * menemukan kolom), jadi pemetaan miskin.
     *
     * @return array<string, mixed>
     */
    private function jawabanTakTerpetakan(): array
    {
        $c = [];
        foreach ([['100', '100,02'], ['200', '200,01'], ['300', '300,03']] as [$titik, $nilai]) {
            $c[] = ['c' => '', 'h' => 'Beban (g)', 'r' => $titik, 'n' => 0, 'ri' => 0, 'raw' => $nilai, 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [1, 1, 5, 5]];
        }

        return ['bk' => false, 'a' => 'Autoclave', 't' => '', 'f' => [], 'tb' => [['k' => 'tidak_ada', 'j' => 'Hasil', 'h' => ['Beban (g)'], 'c' => $c]]];
    }

    /** @return array<string, mixed> jawaban semantik yang terpetakan penuh (field di luar tabel saja) */
    private function jawabanBagus(): array
    {
        return ['bk' => false, 'a' => 'Autoclave', 't' => '', 'f' => [], 'tb' => []];
    }

    /** Model -> perilaku: array = 200 dengan isi itu; int = status HTTP; 'koneksi' = waktu habis. */
    private function fake(mixed $lite, mixed $standar, mixed $transkripsiLite = null, mixed $transkripsiStandar = null): void
    {
        Http::fake(function (PermintaanHttp $r) use ($lite, $standar, $transkripsiLite, $transkripsiStandar) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            $standarModel = str_contains($r->url(), 'gemini-3.8-flash');
            $perilaku = str_contains($sistem, 'TARGET SCHEMA')
                ? ($standarModel ? $standar : $lite)
                : ($standarModel ? $transkripsiStandar : $transkripsiLite);
            if ($perilaku === 'koneksi') {
                throw new ConnectionException('cURL error 28: timeout');
            }
            if (is_int($perilaku)) {
                return Http::response('', $perilaku);
            }

            return Http::response($this->balasan($perilaku ?? [
                'a' => 'Autoclave', 't' => 'SIDIK-FM-CAL-0539_Rev.4', 'i' => [['No. Seri', 'SN-1']],
                'tb' => [['j' => 'Pembacaan', 'k' => ['Titik', 'Bacaan 1'], 'b' => [['4,00', '4,01']]]],
            ]));
        });
    }

    /** @return list<string> */
    private function model(): array
    {
        return collect(Http::recorded())->map(fn ($p) => str_contains($p[0]->url(), 'gemini-3.8-flash') ? '3.8' : 'lite')->all();
    }

    /** @param  array<string, mixed>  $tambahan */
    private function kirim(array $tambahan = []): TestResponse
    {
        return $this->actingAs($this->teknisi->fresh())->post(self::URL, [
            'foto' => UploadedFile::fake()->image('lembar.jpg', 800 + ++$this->nomorFoto, 1100),
        ] + $tambahan, ['Accept' => 'application/json']);
    }

    public function test_eskalasi_503_hasil_lite_tetap_dan_tulisan_tak_terpetakan_kembali_ragu(): void
    {
        $this->fake($this->jawabanTakTerpetakan(), 503);

        $res = $this->kirim(['kode_profil' => 'autoclave'])->assertOk();

        $this->assertSame(['lite', '3.8'], $this->model());
        $res->assertJsonPath('data.model', 'gemini-3.5-flash-lite');
        $res->assertJsonPath('data.semantik.tak_terpetakan.0.jenis', 'kolom');
        $this->assertSame(['100,02', '200,01', '300,03'], array_column($res->json('data.semantik.sel_tak_terpetakan'), 'teks_mentah'));
        $this->assertContains(['kode' => 'angka_tak_terpetakan', 'jumlah' => 3], $res->json('data.semantik.peringatan'));
        // Tidak ada tabel tambahan di kontrak lama: nilai tak terpetakan TIDAK ikut `tabel` (mobile mencocokkan tabel menurut bentuk).
        foreach ((array) $res->json('data.tabel') as $t) {
            $this->assertStringNotContainsString('belum terpetakan', (string) $t['judul']);
        }
    }

    public function test_eskalasi_waktu_habis_hasil_lite_tetap_bukan_502(): void
    {
        $this->fake($this->jawabanTakTerpetakan(), 'koneksi');

        $res = $this->kirim(['kode_profil' => 'autoclave'])->assertOk();

        $res->assertJsonPath('data.model', 'gemini-3.5-flash-lite');
        $this->assertCount(3, $res->json('data.semantik.sel_tak_terpetakan'));
    }

    public function test_lite_503_model_standar_jadi_cadangan_200(): void
    {
        $this->fake(503, $this->jawabanBagus());

        $res = $this->kirim(['kode_profil' => 'autoclave'])->assertOk();

        $this->assertSame(['lite', '3.8'], $this->model());
        $res->assertJsonPath('data.model', 'gemini-3.8-flash');
    }

    public function test_lite_dan_standar_sama_sama_503_tetap_502_tanpa_data_untuk_dilindungi(): void
    {
        $this->fake(503, 503);

        $this->kirim(['kode_profil' => 'autoclave'])->assertStatus(502)->assertJsonPath('kode', 'pembaca_awan_gagal');
    }

    public function test_deteksi_otomatis_transkripsi_lite_503_standar_jadi_cadangan(): void
    {
        $this->fake($this->jawabanBagus(), null, 503, null);

        $res = $this->kirim()->assertOk();

        $this->assertSame('autoclave', $res->json('data.kode_profil_terdeteksi'));
        $this->assertContains('3.8', $this->model());
    }

    public function test_jenis_langsung_standar_yang_gagal_jatuh_ke_lite_bukan_502(): void
    {
        config(['services.gemini.pindai_langsung_standar' => ['autoclave']]);
        $this->fake($this->jawabanBagus(), 'koneksi');

        $res = $this->kirim(['kode_profil' => 'autoclave'])->assertOk();

        $res->assertJsonPath('data.model', 'gemini-3.5-flash-lite');
    }

    public function test_pemetaan_baik_tidak_menambah_tabel_tak_terpetakan(): void
    {
        $this->fake($this->jawabanBagus(), 503);

        $res = $this->kirim(['kode_profil' => 'autoclave'])->assertOk();

        $this->assertNull($res->json('data.semantik.sel_tak_terpetakan'));
    }
}
