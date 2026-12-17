<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Lembar yang diedit di Studio ("Lembar kerja alat") ikut ke kamera (skema pindai), templat OCR, kontrak `batas_titik`,
 * dan jalur simpan/hitung, TANPA pemetaan per formulir; perubahan satu lab tidak bocor ke lab lain.
 */
class LembarStudioIkutKameraDanTemplatTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    private User $teknisi;

    private User $teknisiLain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
        $this->teknisi = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
        $this->teknisiLain = User::factory()->create(['organization_id' => $this->labLain->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
    }

    /** @param  array<string, mixed>  $perubahan */
    private function simpan(string $profil, array $perubahan): void
    {
        $this->studio($this->pemilik, 'PUT', "/api/studio/lembar-kerja/{$profil}", ['perubahan' => $perubahan, 'catatan' => 'uji'])->assertOk();
    }

    /** @return array<string, mixed> */
    private function skema(string $kode, ?int $organisasiId): array
    {
        $profil = app(CalibrationProfileRegistry::class)->untukKode($kode, $organisasiId);

        return app(SkemaLembarPindai::class)->dariProfil($profil, $organisasiId);
    }

    /** @return array<string, mixed> */
    private function templat(User $pengguna, string $kode): array
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($pengguna, 'sanctum')->getJson("/api/worksheet-templates/{$kode}")->assertOk()->json('data');
    }

    public function test_label_studio_masuk_skema_kamera_dan_kunci_cache_berubah_hanya_di_lab_itu(): void
    {
        $asli = $this->skema('ph_meter', $this->lab->id);
        $this->assertArrayNotHasKey('kunci_cache', $asli, 'tanpa edit Studio kunci cache = perilaku lama');
        $kunci = $asli['field'][0]['key'];

        $this->simpan('ph_meter', ['field' => [$kunci => ['label' => 'Label Studio Uji']]]);

        $baru = $this->skema('ph_meter', $this->lab->id);
        $this->assertSame('Label Studio Uji', $baru['field'][0]['label']);
        $this->assertSame($kunci, $baru['field'][0]['key'], 'kode field tidak berubah');
        $this->assertStringStartsWith('ph_meter+lk:', $baru['kunci_cache']);

        // Lab lain dan jalur tanpa organisasi: bentuk asli, kunci cache tidak berubah.
        $lain = $this->skema('ph_meter', $this->labLain->id);
        $this->assertSame($asli['field'][0]['label'], $lain['field'][0]['label']);
        $this->assertArrayNotHasKey('kunci_cache', $lain);
        $this->assertSame($asli, $this->skema('ph_meter', null));

        // Edit lain = kunci cache lain (bacaan lama dari skema lama tidak disajikan ulang).
        $this->simpan('ph_meter', ['field' => [$kunci => ['label' => 'Label Studio Dua']]]);
        $this->assertNotSame($baru['kunci_cache'], $this->skema('ph_meter', $this->lab->id)['kunci_cache']);
    }

    public function test_templat_ocr_memakai_judul_dan_pengulangan_studio_tanpa_bocor_ke_lab_lain(): void
    {
        $sebelum = $this->templat($this->teknisi, 'ph_meter');

        $this->simpan('ph_meter', ['judul' => 'Judul Studio Uji', 'jumlah_pengulangan' => 7]);

        $sesudah = $this->templat($this->teknisi, 'ph_meter');
        $this->assertSame('Judul Studio Uji', $sesudah['judul']);
        $this->assertSame(7, $sesudah['jumlah_pengulangan']);
        $this->assertGreaterThan(count($sebelum['sel']), count($sesudah['sel']), 'ulangan 7 > bawaan: kotak bertambah');

        $lain = $this->templat($this->teknisiLain, 'ph_meter');
        $this->assertSame($sebelum['judul'], $lain['judul']);
        $this->assertSame($sebelum['jumlah_pengulangan'], $lain['jumlah_pengulangan']);
        $this->assertCount(count($sebelum['sel']), $lain['sel']);

        // Pilihan eksplisit menang atas Studio.
        $this->app['auth']->forgetGuards();
        $tiga = $this->actingAs($this->teknisi, 'sanctum')->getJson('/api/worksheet-templates/ph_meter?jumlah_pengulangan=3')->assertOk()->json('data');
        $this->assertSame(3, $tiga['jumlah_pengulangan']);
    }

    public function test_batas_titik_bawaan_pengulangan_mengikuti_studio_dan_dijepit(): void
    {
        $this->app['auth']->forgetGuards();
        $asli = $this->actingAs($this->teknisi, 'sanctum')->getJson('/api/calibrations/lembar-kerja?profil=ph_meter')->assertOk()->json('data');
        $this->assertSame(5, $asli['batas_titik']['tabel'][0]['pengulangan']['bawaan']);

        $this->simpan('ph_meter', ['jumlah_pengulangan' => 7]);

        $this->app['auth']->forgetGuards();
        $baru = $this->actingAs($this->teknisi, 'sanctum')->getJson('/api/calibrations/lembar-kerja?profil=ph_meter')->assertOk()->json('data');
        $this->assertSame(7, $baru['batas_titik']['tabel'][0]['pengulangan']['bawaan']);
        $this->assertSame($asli['batas_titik']['tabel'][0]['pengulangan']['min'], $baru['batas_titik']['tabel'][0]['pengulangan']['min']);

        $this->app['auth']->forgetGuards();
        $lain = $this->actingAs($this->teknisiLain, 'sanctum')->getJson('/api/calibrations/lembar-kerja?profil=ph_meter')->assertOk()->json('data');
        $this->assertSame(5, $lain['batas_titik']['tabel'][0]['pengulangan']['bawaan']);
    }

    public function test_alur_studio_tujuh_pengulangan_disimpan_dan_dihitung_dari_semuanya(): void
    {
        $this->simpan('ph_meter', ['jumlah_pengulangan' => 7]);
        $alat = Equipment::factory()->create([
            'organization_id' => $this->lab->id,
            'nama_alat' => 'pH Meter Mettler Toledo',
            'customer_id' => Customer::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'PT Uji Sintetis'])->id,
            'equipment_category_id' => EquipmentCategory::factory()->create(['kode' => 'ph'])->id,
            'satuan' => 'pH',
            'resolusi' => 0.01,
            'toleransi' => 0.05,
        ]);
        $standar = Standard::factory()->create(['organization_id' => $this->lab->id]);
        $pembacaan = [7.02, 7.04, 7.03, 7.05, 7.01, 7.06, 7.03];

        $this->app['auth']->forgetGuards();
        $res = $this->actingAs($this->teknisi, 'sanctum')->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
            'input_method' => 'manual',
            'tanggal_kalibrasi' => '2026-12-09T00:00:00+07:00',
            'suhu_awal' => 22.2, 'suhu_akhir' => 22.4, 'kelembaban_awal' => 55.0, 'kelembaban_akhir' => 56.0,
            'measurements' => [['titik_ukur' => 7.0, 'satuan' => 'pH', 'pembacaan' => $pembacaan, 'suhu' => array_fill(0, 7, 22.2)]],
        ])->assertCreated();

        $sesi = CalibrationSession::query()->where('equipment_id', $alat->id)->firstOrFail();
        $mentah = RawMeasurement::query()->where('calibration_session_id', $sesi->id)->get();
        $this->assertSame(7, $mentah->where('titik_ukur', 7.0)->count(), 'ketujuh pembacaan tersimpan');

        $rata = array_sum($pembacaan) / 7;
        $titik = $res->json('data.titik.0');
        $this->assertEqualsWithDelta($rata, (float) $titik['rata_rata'], 1e-7, 'rata-rata memakai ketujuh pembacaan');

        // `kalibrasi:hitung-ulang` hanya mendukung alat hitung per-kelompok (bukan pH); angka tersimpan dari jalur simpan
        // yang sama dengan approve diadu ke rata-rata ketujuh pembacaan.
        $hitung = $sesi->fresh()->uncertaintyCalculations()->firstOrFail();
        $this->assertEqualsWithDelta($rata, (float) $hitung->rata_rata, 1e-7, 'hasil tersimpan memakai ketujuh pembacaan');
    }
}
