<?php

namespace Tests\Feature;

use App\Filament\Resources\CalibrationSessions\Pages\ListCalibrationSessions;
use App\Jobs\GenerateCertificate;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\Enclosure\EnclosureProfileBase;
use App\Services\PenahananProfil;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Keputusan pemilik 3 Des 2026: Furnace di atas 500 °C, Refrigerator di bawah 0 °C, dan set point Enclosure di luar
 * rentang tabel kalibrator/termokopel DITAHAN keras lewat `EnclosureProfileBase::penahanTerbit()` — bukan peringatan
 * yang bisa dilewati `abaikan_peringatan`. Ketiga pintu (approve API, tombol Setujui panel, job `GenerateCertificate`)
 * membaca hook yang sama lewat `PenahananProfil::periksa()`.
 *
 * Batas tepat (500 °C Furnace, 0 °C Refrigerator) tetap dihitung dan tetap bisa terbit: tafsiran "di atas"/"di bawah"
 * sebagai batas eksklusif, dicatat di PR untuk dikonfirmasi Technical Manager.
 */
class EnclosureLuarJangkauanDitahanTest extends TestCase
{
    use RefreshDatabase;

    private const STANDAR_YOKOGAWA = 'Temperature Calibrator Yokogawa CA 150 Handy Cal';

    private User $teknisi;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->teknisi = User::where('organization_id', 1)->where('role', User::ROLE_TEKNISI)
            ->where('status', User::STATUS_AKTIF)->firstOrFail();
        $this->admin = User::where('organization_id', 1)->where('role', User::ROLE_ADMIN)
            ->where('status', User::STATUS_AKTIF)->firstOrFail();
    }

    /**
     * Sesi dari HP lewat `POST /api/calibrations`: grid golden Yokogawa SP1 digeser ke `$setpoint`, siap disetujui.
     */
    private function sesi(string $nama, float $setpoint): CalibrationSession
    {
        $kategori = EquipmentCategory::where('organization_id', 1)->where('nama', 'Suhu dan Kelembapan')->firstOrFail();
        $alat = Equipment::factory()->create([
            'organization_id' => 1,
            'equipment_category_id' => $kategori->id,
            'nama_alat' => $nama,
            'nama_alat_kemampuan' => $nama,
            'satuan' => '°C',
            'resolusi' => 0.1,
        ]);
        $standar = Standard::where('organization_id', 1)->where('nama', self::STANDAR_YOKOGAWA)->firstOrFail();

        $fix = json_decode((string) file_get_contents(base_path('tests/Fixtures/enclosure-golden.json')), true)['yokogawa']['setpoints'][0];
        $geser = $setpoint - (float) $fix['setpoint'];

        $id = $this->actingAs($this->teknisi, 'sanctum')->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
            'input_method' => 'manual',
            'tanggal_kalibrasi' => now()->subDay()->toDateString(),
            'tipe_sensor' => 'Type N',
            'suhu_awal' => 23.7, 'suhu_akhir' => 23.7, 'kelembaban_awal' => 47, 'kelembaban_akhir' => 46,
            'measurements' => [[
                'titik_ukur' => $setpoint,
                'satuan' => '°C',
                'sensor_grid' => array_map(static fn (array $s): array => [
                    'no' => $s['no'],
                    'pembacaan' => array_map(static fn ($v): float => (float) $v + $geser, $s['pembacaan']),
                ], $fix['sensors']),
                'indikator' => array_map(static fn ($v): float => (float) $v + $geser, $fix['indikator']),
            ]],
        ])->assertCreated()->json('data.id');

        $sesi = CalibrationSession::findOrFail($id);
        $sesi->forceFill(['nomor_order' => 'ORD/UJI/'.$id, 'status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL])->save();

        return $sesi->fresh();
    }

    private function setujui(CalibrationSession $sesi, string $nomor = 'UJI/LUAR/0001'): TestResponse
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson("/api/calibrations/{$sesi->id}/approve", [
            'nomor_sertifikat' => $nomor,
            'abaikan_peringatan' => true,
        ]);
    }

    private function assertDitolak(CalibrationSession $sesi, string $potongan): void
    {
        Queue::fake();

        $respons = $this->setujui($sesi)
            ->assertStatus(422)
            ->assertJsonPath('kode', PenahananProfil::KODE);

        $this->assertStringContainsString($potongan, (string) $respons->json('alasan'));
        $this->assertContains(EnclosureProfileBase::KODE_LUAR_JANGKAUAN, array_column($respons->json('penahan'), 'penyimpangan'));
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $sesi->fresh()->status);
        $this->assertNull($sesi->fresh()->reviewed_by);
        $this->assertSame(0, Certificate::query()->where('calibration_session_id', $sesi->id)->count());
        $this->assertTrue(Queue::pushed(GenerateCertificate::class)->isEmpty());
    }

    public function test_approve_furnace_600_ditolak_walau_abaikan_peringatan(): void
    {
        $this->assertDitolak($this->sesi('Furnace', 600.0), 'di atas 500 °C');
    }

    public function test_approve_refrigerator_minus_20_ditolak_walau_abaikan_peringatan(): void
    {
        $this->assertDitolak($this->sesi('Refrigerator', -20.0), 'di bawah 0 °C');
    }

    public function test_furnace_tepat_500_dan_refrigerator_tepat_0_tidak_ditahan_dan_furnace_500_bisa_disetujui(): void
    {
        $kulkas = $this->sesi('Refrigerator', 0.0);
        $this->assertSame(1, $kulkas->uncertaintyCalculations()->count(), 'Refrigerator 0 °C tetap dihitung.');
        $this->assertSame([], app(CalibrationProfileRegistry::class)->untukAlat($kulkas->equipment)->penahanTerbit($kulkas));

        Queue::fake();
        $sesi = $this->sesi('Furnace', 500.0);
        $this->assertSame(1, $sesi->uncertaintyCalculations()->count(), 'Furnace 500 °C tetap dihitung.');

        $this->setujui($sesi, 'UJI/LUAR/0500')->assertOk();

        $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sesi->fresh()->status);
        $this->assertFalse(Queue::pushed(GenerateCertificate::class)->isEmpty());
    }

    /**
     * Sesi LAMA: tersimpan dengan hasil hitung (dulu nilai tepi tabel dipakai), lalu terbaca dengan aturan baru.
     * Ditiru dengan menggeser set point mentah sesi 500 °C yang sudah dihitung ke 600 °C. Hook membaca pembacaan
     * MENTAH, bukan hasil tersimpan, jadi sesi itu tetap tertahan di approve, panel, dan job.
     */
    public function test_sesi_lama_yang_sudah_terhitung_ikut_ditahan_di_ketiga_pintu(): void
    {
        $sesi = $this->sesi('Furnace', 500.0);
        $this->assertSame(1, $sesi->uncertaintyCalculations()->count());
        RawMeasurement::where('calibration_session_id', $sesi->id)->update(['titik_ukur' => 600.0]);
        $sesi = $sesi->fresh();

        // Pintu 1: approve API.
        $this->assertDitolak($sesi, 'di atas 500 °C');

        // Pintu 2: tombol Setujui panel.
        Livewire::actingAs($this->admin)
            ->test(ListCalibrationSessions::class)
            ->callAction(TestAction::make('approve')->table($sesi), ['nomor_sertifikat' => 'UJI/LUAR/0002', 'abaikan_peringatan' => true]);
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $sesi->fresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', AuditLog::ACTION_PENERBITAN_DITAHAN)
            ->where('entity_id', $sesi->id)->get()
            ->filter(fn (AuditLog $j): bool => ($j->new_data['pintu'] ?? null) === PenahananProfil::PINTU_APPROVE_PANEL)->count());

        // Pintu 3: job (sesi yang telanjur disetujui sebelum aturan ini).
        Notification::fake();
        $sesi->forceFill(['status' => CalibrationSession::STATUS_DISETUJUI])->save();
        (new GenerateCertificate($sesi->id, $this->admin->id, null, 'UJI/LUAR/0003'))->handle();

        $sertifikat = $sesi->certificate()->sole();
        $this->assertSame(Certificate::STATUS_GAGAL, $sertifikat->status);
        $this->assertNull($sertifikat->pdf_path);
    }
}
