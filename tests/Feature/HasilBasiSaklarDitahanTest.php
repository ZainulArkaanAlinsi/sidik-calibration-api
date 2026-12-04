<?php

namespace Tests\Feature;

use App\Filament\Resources\CalibrationSessions\Pages\ListCalibrationSessions;
use App\Jobs\GenerateCertificate;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\User;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\ProvingRingProfile;
use App\Services\Calibration\TimbanganCalculator;
use App\Services\PenahananProfil;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * Temuan 1 TINJAU-PR329 (blokir): hasil TERSIMPAN yang dihitung sebelum lepas tahan 4 Des 2026 memakai pilihan lama
 * (Proving Ring pita `lampiran` 2,3 kgf, Timbangan kg `bagi_k`). Selisih hitung ulang hanya PERINGATAN, jadi tanpa
 * penahanan hasil lama itu bisa terbit lewat `abaikan_peringatan` atau retry job.
 *
 * Sekarang: sesi seperti itu ditahan di ketiga pintu (approve API, panel, job) dengan pesan "jalankan hitung ulang"
 * (`CalibrationProfile::KODE_HASIL_BASI_SAKLAR`); sesudah hitung ulang sertifikat memakai angka bawaan baru (master).
 * Hitung ulang otomatis di pintu sengaja TIDAK dipakai: hook dipanggil tiap baris daftar sesi (harus murah), dan
 * angka yang berubah di approve/job bukan angka yang dilihat penyetuju.
 *
 * Sesi basi dibuat seperti aslinya: sesi contoh seeder dihitung ulang dengan penetapan pilihan lama, lalu penetapan
 * dicabut (bawaan sekarang berlaku lagi). Proving Ring juga dibuang kunci `gaya_budget.pita_cmc`-nya, persis baris
 * yang tersimpan sebelum PR ini.
 */
class HasilBasiSaklarDitahanTest extends TestCase
{
    use PenetapanParameterUji;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        // Penyetuju yang bukan pengisi lembar sesi contoh (pemisahan wewenang).
        $this->admin = User::factory()->create(['organization_id' => 1, 'role' => User::ROLE_ADMIN, 'status' => User::STATUS_AKTIF]);
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    private function sesiBasi(string $nomor, string $kunci, string $pilihanLama): CalibrationSession
    {
        $sesi = CalibrationSession::where('nomor_sesi', $nomor)->firstOrFail();
        $sesi->forceFill(['status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL, 'nomor_order' => 'ORD/UJI/'.$sesi->id])->save();

        $this->pakaiPenetapan($kunci, $pilihanLama, '2000-01-01');
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesi->id]])->assertSuccessful();
        ParameterKeputusanMetode::lupakan();

        return $sesi->fresh();
    }

    private function sesiProvingRingBasi(): CalibrationSession
    {
        $sesi = $this->sesiBasi('DEMO-PR-001', ProvingRingProfile::PARAMETER_PITA_CMC, 'lampiran');

        foreach ($sesi->uncertaintyCalculations as $baris) {
            $this->assertEqualsWithDelta(0.022563, (float) $baris->ketidakpastian_diperluas, 1e-8, 'hasil lama 2,3 kgf tersimpan');
            $jejak = $baris->type_b_components;
            unset($jejak['gaya_budget']['pita_cmc']);
            $baris->type_b_components = $jejak;
            $baris->save();
        }

        return $sesi->fresh();
    }

    private function assertApiDitolak(CalibrationSession $sesi, string $nomor): void
    {
        Queue::fake();

        $respons = $this->actingAs($this->admin, 'sanctum')->postJson("/api/calibrations/{$sesi->id}/approve", [
            'nomor_sertifikat' => $nomor,
            'abaikan_peringatan' => true,
        ])->assertStatus(422)->assertJsonPath('kode', PenahananProfil::KODE);

        $this->assertContains(CalibrationProfile::KODE_HASIL_BASI_SAKLAR, array_column($respons->json('penahan'), 'penyimpangan'));
        $this->assertStringContainsString('hitung ulang', (string) $respons->json('alasan'));
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $sesi->fresh()->status);
        $this->assertSame(0, Certificate::query()->where('calibration_session_id', $sesi->id)->count());
        $this->assertTrue(Queue::pushed(GenerateCertificate::class)->isEmpty());
    }

    public function test_proving_ring_hasil_lama_2_3_kgf_ditahan_di_ketiga_pintu_lalu_terbit_22_4_sesudah_hitung_ulang(): void
    {
        $sesi = $this->sesiProvingRingBasi();

        // Pintu 1: approve API, walau peringatan diabaikan.
        $this->assertApiDitolak($sesi, 'UJI/BASI/0001');

        // Pintu 2: tombol Setujui panel.
        Livewire::actingAs($this->admin)
            ->test(ListCalibrationSessions::class)
            ->callAction(TestAction::make('approve')->table($sesi), ['nomor_sertifikat' => 'UJI/BASI/0002', 'abaikan_peringatan' => true]);
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $sesi->fresh()->status);
        $this->assertSame(0, Certificate::query()->where('calibration_session_id', $sesi->id)->count());

        // Pintu 3: job (sesi yang telanjur disetujui, mis. retry sertifikat `gagal`).
        Notification::fake();
        $sesi->forceFill(['status' => CalibrationSession::STATUS_DISETUJUI])->save();
        (new GenerateCertificate($sesi->id, $this->admin->id, null, 'UJI/BASI/0003'))->handle();
        $gagal = $sesi->certificate()->sole();
        $this->assertSame(Certificate::STATUS_GAGAL, $gagal->status);
        $this->assertNull($gagal->pdf_path);
        $gagal->delete();
        $sesi->forceFill(['status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL])->save();

        // Hitung ulang dengan bawaan sekarang (master): penahanan lepas, sertifikat memakai 22,4 kgf.
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesi->id]])->assertSuccessful();
        $sesi = $sesi->fresh();
        foreach ($sesi->uncertaintyCalculations as $baris) {
            $this->assertEqualsWithDelta(0.22, (float) $baris->ketidakpastian_diperluas, 1e-8, 'master AC22 0,22 kN');
            $this->assertSame('master', $baris->type_b_components['gaya_budget']['pita_cmc']);
        }
        $this->assertSame([], app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi));

        Queue::fake();
        $setuju = $this->actingAs($this->admin, 'sanctum')->postJson("/api/calibrations/{$sesi->id}/approve", [
            'nomor_sertifikat' => 'UJI/BASI/0004',
            'abaikan_peringatan' => true,
        ]);
        $this->assertSame(200, $setuju->status(), (string) $setuju->getContent());
        Notification::fake();
        (new GenerateCertificate($sesi->id, $this->admin->id, null, 'UJI/BASI/0004'))->handle();

        $sertifikat = $sesi->certificate()->sole();
        $this->assertNotSame(Certificate::STATUS_GAGAL, $sertifikat->status);
        $snapshot = json_encode($sertifikat->snapshot, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('22.4', $snapshot, 'U95 master tercetak');
        $this->assertStringNotContainsString('"2.3"', $snapshot, 'hasil lama 2,3 kgf tidak pernah tercetak');
    }

    public function test_timbangan_kg_hasil_bagi_k_ditahan_lalu_lepas_sesudah_hitung_ulang(): void
    {
        $sesi = $this->sesiBasi('011-CAL-525', TimbanganCalculator::PARAMETER_SUMBER_UI_KOREKSI_KG, 'bagi_k');
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment);

        $butir = $profil->penahanTerbit($sesi);
        $this->assertSame([CalibrationProfile::KODE_HASIL_BASI_SAKLAR], array_column($butir, 'penyimpangan'));
        $this->assertSame('bagi_k', $butir[0]['konteks']['pilihan_tersimpan']);
        $this->assertSame('master', $butir[0]['konteks']['pilihan_sekarang']);

        $this->assertApiDitolak($sesi, 'UJI/BASI/0101');

        Notification::fake();
        $sesi->forceFill(['status' => CalibrationSession::STATUS_DISETUJUI])->save();
        (new GenerateCertificate($sesi->id, $this->admin->id, null, 'UJI/BASI/0102'))->handle();
        $this->assertSame(Certificate::STATUS_GAGAL, $sesi->certificate()->sole()->status);

        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesi->id]])->assertSuccessful();
        $this->assertSame([], $profil->penahanTerbit($sesi->fresh()));
    }

    /** Sesi yang dihitung dengan pilihan yang berlaku (seeder, bawaan master) dan varian gram tidak ditahan. */
    public function test_hasil_dengan_pilihan_sekarang_dan_varian_gram_tidak_ditahan(): void
    {
        $registry = app(CalibrationProfileRegistry::class);

        foreach (['DEMO-PR-001', '011-CAL-525', '019-CAL-425', '0136-CAL-123'] as $nomor) {
            $sesi = CalibrationSession::where('nomor_sesi', $nomor)->firstOrFail();
            $this->assertNotSame(0, $sesi->uncertaintyCalculations()->count(), $nomor);
            $this->assertNotContains(
                CalibrationProfile::KODE_HASIL_BASI_SAKLAR,
                array_column($registry->untukAlat($sesi->equipment)->penahanTerbit($sesi), 'penyimpangan'),
                $nomor,
            );
        }

        // Varian gram: penetapan `bagi_k` tidak berlaku untuknya, hasil tersimpan tidak dianggap basi.
        $gram = $this->sesiBasi('019-CAL-425', TimbanganCalculator::PARAMETER_SUMBER_UI_KOREKSI_KG, 'bagi_k');
        $this->assertNotContains(
            CalibrationProfile::KODE_HASIL_BASI_SAKLAR,
            array_column($registry->untukAlat($gram->equipment)->penahanTerbit($gram), 'penyimpangan'),
        );
    }
}
