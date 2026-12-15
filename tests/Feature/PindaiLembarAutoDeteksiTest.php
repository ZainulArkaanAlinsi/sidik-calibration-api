<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\Visual\DeteksiProfilDariBacaan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `POST /api/v1/pindai-lembar` TANPA `kode_profil`: server mengenali alat dari isi foto (nama alat + kode form
 * yang terbaca pass utama), lalu memetakan field lewat langkah semantik. Gemini SELALU di-fake.
 * Yang diuji di sini: routing/deteksi, bukan akurasi tulisan tangan (belum terukur).
 */
class PindaiLembarAutoDeteksiTest extends TestCase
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
            'services.gemini.pindai_model' => 'gemini-3.6-flash',
            // Mode banyak panggilan (1-pass dimatikan): berkas ini menguji jalur semantik/baca ulang/baca ganda lama.
            'services.gemini.pindai_satu_pass' => false,
            'services.gemini.kuota_harian' => 150,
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

    private function fake(?string $nama, ?string $judul): void
    {
        Http::fake(function (PermintaanHttp $r) use ($nama, $judul) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                return Http::response($this->balasan(['f' => [], 'tb' => []]));
            }

            return Http::response($this->balasan([
                'a' => $nama, 't' => $judul, 'i' => [['No. Seri', 'SN-1']],
                'tb' => [['j' => 'Pembacaan', 'k' => ['Titik', 'Bacaan 1'], 'b' => [['4,00', '4,01']]]],
            ]));
        });
    }

    /** @return array{utama: int, semantik: int} */
    private function panggilan(): array
    {
        $h = ['utama' => 0, 'semantik' => 0];
        foreach (Http::recorded() as [$r]) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            $h[str_contains($sistem, 'TARGET SCHEMA') ? 'semantik' : 'utama']++;
        }

        return $h;
    }

    private function kirim(array $payload = []): TestResponse
    {
        return $this->actingAs($this->teknisi->fresh())->post(self::URL, array_merge([
            'foto' => UploadedFile::fake()->image('lembar.jpg', 800 + ++$this->nomorFoto, 1100),
        ], $payload), ['Accept' => 'application/json']);
    }

    public function test_kode_form_autoclave_dikenali_dan_semantik_dijalankan_serial(): void
    {
        $this->fake('Autoclave', 'SIDIK-FM-CAL-0539_Rev.4');
        $data = $this->kirim()->assertOk()->json('data');

        $this->assertSame('autoclave', $data['kode_profil_terdeteksi']);
        $this->assertSame('kode_form', $data['sumber_deteksi']);
        $this->assertSame('autoclave', $data['semantik']['profil']);
        $this->assertSame('Autoclave', $data['nama_alat']);
        $this->assertSame('SIDIK-FM-CAL-0539_Rev.4', $data['judul']);
        // Jatah sama dengan profil diketahui: utama + semantik, tidak lebih.
        $this->assertSame(['utama' => 1, 'semantik' => 1], $this->panggilan());
    }

    public function test_hanya_nama_dikenal_dipetakan_lewat_nama(): void
    {
        $this->fake('Autoclave Steam Sterilizer', 'Lembar Kerja Kalibrasi');
        $data = $this->kirim()->assertOk()->json('data');

        $this->assertSame('autoclave', $data['kode_profil_terdeteksi']);
        $this->assertSame('nama', $data['sumber_deteksi']);
        $this->assertSame('autoclave', $data['semantik']['profil']);
    }

    public function test_nama_tak_dikenal_dan_kode_form_kosong_transkripsi_saja_tanpa_crash(): void
    {
        $this->fake('Alat Tak Dikenal XYZ', null);
        $res = $this->kirim()->assertOk();
        $data = $res->json('data');

        $this->assertNull($data['kode_profil_terdeteksi']);
        $this->assertNull($data['sumber_deteksi']);
        $this->assertArrayNotHasKey('semantik', $data);
        $this->assertSame('Alat Tak Dikenal XYZ', $data['nama_alat']);
        $this->assertSame([['label' => 'No. Seri', 'nilai' => 'SN-1', 'ragu' => false]], $data['identitas']);
        $this->assertSame('4,00', $data['tabel'][0]['baris'][0][0]['teks']);
        $this->assertSame(['utama' => 1, 'semantik' => 0], $this->panggilan());
    }

    public function test_tak_dikenal_dengan_baca_ganda_memakai_jatah_kedua_sebagai_bacaan_ganda(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $this->fake('Alat Tak Dikenal XYZ', null);
        $data = $this->kirim()->assertOk()->json('data');

        $this->assertNull($data['kode_profil_terdeteksi']);
        $this->assertArrayNotHasKey('semantik', $data);
        $this->assertSame(['utama' => 2, 'semantik' => 0], $this->panggilan());
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function varianKodeForm(): array
    {
        return [
            'timbangan 0508.A' => ['Timbangan Elektronik', 'SIDIK-FM-CAL-0508.A_Rev.4', 'timbangan'],
            'timbangan 0508 (tanpa varian)' => ['Timbangan Elektronik', 'SIDIK-FM-CAL-0508_Rev.6', 'timbangan'],
            'micrometer 0522.B' => ['Micrometer', 'SIDIK-FM-CAL-0522.B_Rev.1', 'micrometer'],
            'kode form tanpa awalan, spasi' => ['Mikrometer Sekrup', 'FM-CAL-0522 . B', 'micrometer'],
            'kode dipakai bersama, disempitkan nama' => ['Piston Pipette', 'SIDIK-FM-CAL-0528_Rev.3', 'piston_pipette'],
            'kode form menang atas nama menyesatkan' => ['Alat Ukur', 'SIDIK-FM-CAL-0522.B_Rev.1', 'micrometer'],
        ];
    }

    #[DataProvider('varianKodeForm')]
    public function test_resolver_memilih_profil_dari_varian_kode_form(string $nama, string $judul, string $diharapkan): void
    {
        $hasil = app(DeteksiProfilDariBacaan::class)->deteksi($nama, $judul);

        $this->assertSame($diharapkan, $hasil['kode']);
        $this->assertContains($hasil['sumber'], ['kode_form', 'nama']);
    }

    public function test_kode_form_berbagi_tanpa_nama_pembeda_tidak_menebak(): void
    {
        $hasil = app(DeteksiProfilDariBacaan::class)->deteksi('Alat Tak Dikenal XYZ', 'SIDIK-FM-CAL-0528_Rev.3');

        $this->assertNull($hasil['kode']);
        $this->assertNull($hasil['sumber']);
    }

    public function test_kode_form_ekstraksi_bakukan_varian_dan_abaikan_revisi(): void
    {
        $this->assertSame('SIDIK-FM-CAL-0508.A', DeteksiProfilDariBacaan::kodeFormDariTeks('SIDIK-FM-CAL-0508.A_Rev.4'));
        $this->assertSame('SIDIK-FM-CAL-0508', DeteksiProfilDariBacaan::kodeFormDariTeks('SIDIK-FM-CAL-0508 Rev.6'));
        $this->assertSame('SIDIK-FM-CAL-0522.B', DeteksiProfilDariBacaan::kodeFormDariTeks('fm cal 0522 b'));
        $this->assertNull(DeteksiProfilDariBacaan::kodeFormDariTeks('Lembar Kerja Kalibrasi'));
    }

    public function test_kode_form_varian_lewat_endpoint_micrometer(): void
    {
        $this->fake('Micrometer', 'SIDIK-FM-CAL-0522.B_Rev.1');
        $data = $this->kirim()->assertOk()->json('data');

        $this->assertSame('micrometer', $data['kode_profil_terdeteksi']);
        $this->assertSame('kode_form', $data['sumber_deteksi']);
        $this->assertSame('micrometer', $data['semantik']['profil']);
    }

    public function test_hasil_terdeteksi_di_cache_foto_sama_tidak_memanggil_gemini_lagi(): void
    {
        $this->fake('Autoclave', 'SIDIK-FM-CAL-0539_Rev.4');
        $kirim = fn () => $this->actingAs($this->teknisi->fresh())->post(self::URL, [
            'foto' => UploadedFile::fake()->image('sama.jpg', 777, 1099),
        ], ['Accept' => 'application/json'])->assertOk();

        $kirim();
        $kedua = $kirim()->json('data');

        $this->assertSame('autoclave', $kedua['kode_profil_terdeteksi']);
        $this->assertSame(['utama' => 1, 'semantik' => 1], $this->panggilan());
    }

    public function test_semantik_gagal_saat_deteksi_tidak_disimpan_foto_sama_mencoba_lagi(): void
    {
        $semantikSehat = false;
        Http::fake(function (PermintaanHttp $r) use (&$semantikSehat) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                return $semantikSehat ? Http::response($this->balasan(['f' => [], 'tb' => []])) : Http::response('', 400);
            }

            return Http::response($this->balasan(['a' => 'Autoclave', 't' => 'SIDIK-FM-CAL-0539_Rev.4', 'i' => [], 'tb' => []]));
        });
        $kirim = fn () => $this->actingAs($this->teknisi->fresh())->post(self::URL, [
            'foto' => UploadedFile::fake()->image('sama.jpg', 778, 1099),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertNull($kirim()->json('data.semantik'));
        $semantikSehat = true;
        $this->assertNotNull($kirim()->json('data.semantik'));
        $this->assertSame(['utama' => 2, 'semantik' => 2], $this->panggilan());
    }

    public function test_regresi_profil_diketahui_dari_hp_tetap_paralel_dan_tanpa_deteksi_ekstra(): void
    {
        $this->fake('pH Meter', 'LK-PH');
        $data = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data');

        $this->assertSame('ph_meter', $data['semantik']['profil']);
        $this->assertSame('ph_meter', $data['kode_profil_terdeteksi']);
        $this->assertSame('petunjuk', $data['sumber_deteksi']);
        $this->assertSame(['utama' => 1, 'semantik' => 1], $this->panggilan());
    }

    public function test_pass_utama_gagal_saat_deteksi_memberi_502_bukan_crash(): void
    {
        Http::fake(fn () => Http::response('', 400));

        $this->kirim()->assertStatus(502)->assertJsonPath('kode', 'pembaca_awan_gagal');
    }
}
