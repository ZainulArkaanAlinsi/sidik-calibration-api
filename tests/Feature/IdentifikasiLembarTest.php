<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\PenyediaProfilTambahan;
use App\Services\Studio\Workbook\ProfilWorkbook;
use App\Services\Visual\IdentifikasiLembar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Identifikasi jenis lembar dari kepala halaman (nama alat + kode form), TANPA model: transkripsi di
 * `tests/Fixtures/pindai/identifikasi-lembar.json` adalah teks FIKTIF per jenis, bukan foto pelanggan dan bukan keluaran Gemini.
 * Aturan: satu kandidat jelas = dipakai; nol = tidak dikenal; lebih dari satu setara = ragu + daftar kandidat, tidak menebak.
 */
class IdentifikasiLembarTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/pindai/identifikasi-lembar.json'), true);
    }

    /** @return array<string, array{0: string, 1: string|null, 2: string|null}> */
    public static function semuaJenis(): array
    {
        $hasil = [];
        foreach (self::fixture()['jenis'] as $j) {
            $hasil[$j['kode']] = [$j['kode'], $j['nama_alat'], $j['judul']];
        }

        return $hasil;
    }

    #[DataProvider('semuaJenis')]
    public function test_setiap_jenis_dikenali_tepat_satu_dari_kepala_halaman(string $kode, ?string $nama, ?string $judul): void
    {
        $h = app(IdentifikasiLembar::class)->identifikasi($nama, $judul);

        $this->assertSame(IdentifikasiLembar::PASTI, $h['status'], $kode.' '.json_encode($h));
        $this->assertSame($kode, $h['kode']);
        $this->assertNotEmpty($h['alasan']);
        $this->assertContains($h['sumber'], ['kode_form', 'nama']);
    }

    /** @return array<string, array{0: string, 1: string|null}> */
    public static function semuaNamaSaja(): array
    {
        $hasil = [];
        foreach (self::fixture()['jenis'] as $j) {
            $hasil[$j['kode']] = [$j['kode'], $j['nama_alat']];
        }

        return $hasil;
    }

    #[DataProvider('semuaNamaSaja')]
    public function test_nama_alat_saja_tanpa_kode_form_tidak_pernah_menunjuk_jenis_lain(string $kode, ?string $nama): void
    {
        $h = app(IdentifikasiLembar::class)->identifikasi($nama, null);

        // Boleh `pasti` jenis yang sama atau `ragu` yang memuat jenis ini; tidak boleh pasti ke jenis lain.
        if ($h['status'] === IdentifikasiLembar::PASTI) {
            $this->assertSame($kode, $h['kode']);
        } else {
            $this->assertContains($kode, array_column($h['kandidat'], 'kode'), $kode.' '.json_encode($h));
        }
    }

    public function test_fixture_memuat_semua_profil_registry(): void
    {
        $fixture = array_column(self::fixture()['jenis'], 'kode');
        $registry = array_map(fn ($p): string => $p->kode(), app(CalibrationProfileRegistry::class)->semua());

        $this->assertSame([], array_values(array_diff($registry, $fixture)), 'jenis baru wajib punya transkripsi di fixture identifikasi');
        $this->assertSame([], array_values(array_diff($fixture, $registry)));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function kasusAmbigu(): array
    {
        $hasil = [];
        foreach (self::fixture()['ambigu'] as $k) {
            $hasil[$k['nama']] = [$k];
        }

        return $hasil;
    }

    /** @param  array<string, mixed>  $kasus */
    #[DataProvider('kasusAmbigu')]
    public function test_ambigu_mengembalikan_daftar_kandidat_dan_tidak_menebak(array $kasus): void
    {
        $h = app(IdentifikasiLembar::class)->identifikasi($kasus['nama_alat'], $kasus['judul']);

        $this->assertSame(IdentifikasiLembar::RAGU, $h['status']);
        $this->assertNull($h['kode']);
        $this->assertNull($h['sumber']);
        $kandidat = array_column($h['kandidat'], 'kode');
        sort($kandidat);
        $diharapkan = $kasus['kandidat'];
        sort($diharapkan);
        $this->assertSame($diharapkan, $kandidat);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function kasusTakDikenal(): array
    {
        $hasil = [];
        foreach (self::fixture()['tidak_dikenal'] as $k) {
            $hasil[$k['nama']] = [$k];
        }

        return $hasil;
    }

    /** @param  array<string, mixed>  $kasus */
    #[DataProvider('kasusTakDikenal')]
    public function test_tidak_dikenal_tanpa_kandidat(array $kasus): void
    {
        $h = app(IdentifikasiLembar::class)->identifikasi($kasus['nama_alat'], $kasus['judul']);

        $this->assertSame(IdentifikasiLembar::TIDAK_DIKENAL, $h['status']);
        $this->assertNull($h['kode']);
        $this->assertSame([], $h['kandidat']);
    }

    public function test_kode_form_menyempitkan_kode_bersama_lewat_nama(): void
    {
        $h = app(IdentifikasiLembar::class)->identifikasi('Micropipette 100 uL', 'SIDIK-FM-CAL-0528_Rev.3');

        $this->assertSame('piston_pipette', $h['kode']);
        $this->assertContains('kode_form_dipakai_bersama_disempitkan_nama', $h['alasan']);
    }

    public function test_nama_terpanjang_menang_atas_nama_yang_hanya_potongannya(): void
    {
        $h = app(IdentifikasiLembar::class)->identifikasi('Differential Pressure Gauge', null);

        $this->assertSame('differential_pressure', $h['kode']);
    }

    public function test_teks_kepala_lain_dipakai_bila_nama_alat_kosong(): void
    {
        $h = app(IdentifikasiLembar::class)->identifikasi(null, 'Lembar Kerja Kalibrasi', ['Hydrometer', 'No. Seri HY-001']);

        $this->assertSame('hydrometer', $h['kode']);
    }

    public function test_jenis_workbook_studio_ikut_jadi_kandidat_hanya_untuk_organisasinya(): void
    {
        $lab = Organization::factory()->create();
        $labLain = Organization::factory()->create();
        $wb = new ProfilWorkbook('tanpa-profil:alat-uji-sintetis', 'Alat Uji Sintetis', 1, $lab->id);
        $this->app->instance(PenyediaProfilTambahan::class, new class($wb, $lab->id) implements PenyediaProfilTambahan
        {
            public function __construct(private readonly ProfilWorkbook $profil, private readonly int $org) {}

            public function untukOrganisasi(?int $organisasiId): array
            {
                return $organisasiId === $this->org ? [$this->profil->kode() => $this->profil] : [];
            }

            public function untukKode(?int $organisasiId, string $kode): ?ProfilWorkbook
            {
                return $this->untukOrganisasi($organisasiId)[$kode] ?? null;
            }

            public function untukNama(?int $organisasiId, string $nama): ?ProfilWorkbook
            {
                return null;
            }
        });

        $milik = app(IdentifikasiLembar::class)->identifikasi('Alat Uji Sintetis', null, [], $lab->id);
        $this->assertSame('tanpa-profil:alat-uji-sintetis', $milik['kode']);

        $varian = app(IdentifikasiLembar::class)->identifikasi('alat-uji-sintetis', null, [], $lab->id);
        $this->assertSame('tanpa-profil:alat-uji-sintetis', $varian['kode']);

        $lain = app(IdentifikasiLembar::class)->identifikasi('Alat Uji Sintetis', null, [], $labLain->id);
        $this->assertSame(IdentifikasiLembar::TIDAK_DIKENAL, $lain['status']);
    }

    public function test_endpoint_foto_dulu_ragu_membawa_kandidat_dan_tidak_memetakan_profil(): void
    {
        config([
            'services.gemini.api_key' => 'kunci-uji',
            'services.gemini.pindai_model' => 'gemini-3.6-flash',
            'services.gemini.pindai_satu_pass' => false,
            'services.gemini.kuota_harian' => 150,
            'services.gemini.baca_ganda' => false,
            'services.gemini.pindai_semantik' => true,
            'services.gemini.pindai_baca_ulang' => false,
            'services.gemini.maks_paralel' => 3,
        ]);
        Cache::flush();
        $org = Organization::factory()->create();
        $teknisi = User::factory()->create(['role' => User::ROLE_TEKNISI, 'organization_id' => $org->id]);
        Http::fake(function (PermintaanHttp $r) {
            $isi = ['a' => null, 't' => 'SIDIK-FM-CAL-0528_Rev.3', 'i' => [], 'tb' => [['j' => 'Pembacaan', 'k' => ['Titik', 'Bacaan 1'], 'b' => [['4,00', '4,01']]]]];

            return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($isi)]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10]]);
        });

        $data = $this->actingAs($teknisi)->post('/api/v1/pindai-lembar', [
            'foto' => UploadedFile::fake()->image('lembar.jpg', 801, 1100),
        ], ['Accept' => 'application/json'])->assertOk()->json('data');

        $this->assertNull($data['kode_profil_terdeteksi']);
        $this->assertTrue($data['profil_ragu']);
        $kandidat = array_column($data['kandidat_profil'], 'kode');
        sort($kandidat);
        $this->assertSame(['buret_digital', 'dispensett', 'piston_pipette'], $kandidat);
        $this->assertArrayNotHasKey('semantik', $data);
        // Nilai tabel tetap apa adanya dari transkripsi.
        $this->assertSame('4,00', $data['tabel'][0]['baris'][0][0]['teks']);
    }
}
