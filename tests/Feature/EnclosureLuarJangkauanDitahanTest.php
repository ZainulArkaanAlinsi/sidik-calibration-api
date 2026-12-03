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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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

    private const STANDAR = [
        'yokogawa' => 'Temperature Calibrator Yokogawa CA 150 Handy Cal',
        'recorder' => 'Temperature Recorder Graphtech GL840',
    ];

    private const TIPE = ['yokogawa' => 'Type N', 'recorder' => 'Type K'];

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
     * Sesi dari HP lewat `POST /api/calibrations`: grid golden SP1 kalibrator `$kode` (Yokogawa Type N / Recorder
     * Type K, berkanal) digeser ke tiap `$setpoint`, siap disetujui.
     *
     * @param  float|list<float>  $setpoint
     */
    private function sesi(string $nama, float|array $setpoint, string $kode = 'yokogawa'): CalibrationSession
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
        $standar = Standard::where('organization_id', 1)->where('nama', self::STANDAR[$kode])->firstOrFail();

        $fix = json_decode((string) file_get_contents(base_path('tests/Fixtures/enclosure-golden.json')), true)[$kode]['setpoints'][0];

        $id = $this->actingAs($this->teknisi, 'sanctum')->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
            'input_method' => 'manual',
            'tanggal_kalibrasi' => now()->subDay()->toDateString(),
            'tipe_sensor' => self::TIPE[$kode],
            'suhu_awal' => 23.7, 'suhu_akhir' => 23.7, 'kelembaban_awal' => 47, 'kelembaban_akhir' => 46,
            'measurements' => array_map(static function (float $sp) use ($fix): array {
                $geser = $sp - (float) $fix['setpoint'];

                return [
                    'titik_ukur' => $sp,
                    'satuan' => '°C',
                    'sensor_grid' => array_map(static fn (array $s): array => [
                        'no' => $s['no'],
                        ...(isset($s['channel']) ? ['channel' => $s['channel']] : []),
                        'pembacaan' => array_map(static fn ($v): float => (float) $v + $geser, $s['pembacaan']),
                    ], $fix['sensors']),
                    'indikator' => array_map(static fn ($v): float => (float) $v + $geser, $fix['indikator']),
                ];
            }, (array) $setpoint),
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

    /**
     * Sesi campuran: SP1 300 °C dihitung, SP2 600 °C ditahan aturan pemilik. Sesi itu tidak boleh terbit
     * sebagian; butir penahanan hanya menyebut titik ke-2.
     */
    public function test_sesi_campuran_300_dan_600_ditolak_seluruhnya_hanya_titik_600_yang_disebut(): void
    {
        $sesi = $this->sesi('Furnace', [300.0, 600.0]);
        $this->assertSame(1, $sesi->uncertaintyCalculations()->count(), '300 °C dihitung, 600 °C tidak.');

        $this->assertDitolak($sesi, 'titik ke-2');

        $butir = app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi->fresh());
        $this->assertSame([2], array_column(array_column($butir, 'konteks'), 'titik_ke'));
    }

    /**
     * Penahanan murni karena tabel, tanpa aturan pemilik: Furnace Yokogawa Type K 500 °C (U95 sensor 0-400 °C).
     * Sesinya disimpan dengan Type N (dihitung, seperti sesi lama), lalu tipe sensornya dibaca Type K.
     */
    public function test_penahanan_murni_tabel_tanpa_aturan_pemilik(): void
    {
        $sesi = $this->sesi('Furnace', 500.0);
        $sesi->forceFill(['tipe_sensor' => 'Type K'])->save();

        $this->assertDitolak($sesi->fresh(), 'U95 sensor di luar tabel');
    }

    /**
     * E26-1 (keputusan pemilik 3 Des 2026): Recorder ber-index 10 °C ditahan karena master tidak punya baris 10
     * (VLOOKUP persis → #N/A → sel kosong), sementara aplikasi membaca baris 0 °C. Rata-rata termokopel sampel
     * di 10 dan 15 °C jatuh di index 10; di 0 dan 20 °C jatuh di index 0 dan 25.
     */
    public function test_recorder_index_10_ditahan_angka_tetap_dihitung(): void
    {
        foreach ([10.0, 15.0] as $sp) {
            $sesi = $this->sesi('Oven', $sp, 'recorder');
            $this->assertSame(1, $sesi->uncertaintyCalculations()->count(), "Recorder {$sp} °C: angka tetap dihitung.");
            $this->assertDitolak($sesi, 'tidak punya baris index 10 °C');
        }
    }

    public function test_recorder_0_dan_20_derajat_tetap_bisa_disetujui(): void
    {
        foreach ([0.0, 20.0] as $i => $sp) {
            Queue::fake();
            $sesi = $this->sesi('Oven', $sp, 'recorder');
            $this->assertSame([], app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi), "Recorder {$sp} °C");
            $this->setujui($sesi, 'UJI/REC/000'.$i)->assertOk();
            $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sesi->fresh()->status);
        }
    }

    public function test_kalibrator_lain_di_10_derajat_tidak_terpengaruh(): void
    {
        Queue::fake();
        $sesi = $this->sesi('Oven', 10.0, 'yokogawa');

        $this->assertSame([], app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi));
        $this->setujui($sesi, 'UJI/YOKO/0010')->assertOk();
    }

    /**
     * Temuan tinjauan #326 butir 1: hook ini dipanggil `CalibrationResource` di tiap baris daftar. Baris termokopel
     * di-eager-load sekali per halaman, dan `pembacaan_mentah` tidak ikut menggembungkan respons daftar.
     */
    public function test_daftar_sesi_tidak_query_pembacaan_per_sesi_dan_tidak_membawa_pembacaan_mentah(): void
    {
        $hitung = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $respons = $this->actingAs($this->admin, 'sanctum')->getJson('/api/calibrations?per_page=50')->assertOk();
            DB::disableQueryLog();

            foreach ($respons->json('data') as $baris) {
                $this->assertArrayNotHasKey('pembacaan_mentah', $baris);
            }

            return collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'raw_measurements'))->count();
        };

        $this->sesi('Furnace', 600.0);
        $satu = $hitung();
        $this->sesi('Furnace', 600.0);
        $this->sesi('Refrigerator', -20.0);
        $tiga = $hitung();

        $this->assertSame($satu, $tiga, 'Jumlah query raw_measurements tidak boleh tumbuh per sesi.');
        $this->assertLessThanOrEqual(1, $tiga);

        $daftar = $this->actingAs($this->admin, 'sanctum')->getJson('/api/calibrations?per_page=50')->json('data');
        $ditahan = collect($daftar)->filter(fn (array $b): bool => ($b['penerbitan_ditahan']['ditahan'] ?? false) === true)->count();
        $this->assertGreaterThanOrEqual(3, $ditahan, 'Daftar tetap memberi tahu sesi mana yang ditahan.');
    }

    /** Temuan tinjauan #326 butir 5: revisi D2 dari sertifikat yang sesinya kini ditahan ditolak dan dicatat. */
    public function test_revisi_sertifikat_yang_sesinya_kini_ditahan_ditolak(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('arsip');
        Notification::fake();

        $sesi = $this->sesi('Furnace', 500.0);
        $sesi->forceFill(['status' => CalibrationSession::STATUS_DISETUJUI, 'reviewed_by' => $this->admin->id])->save();
        (new GenerateCertificate($sesi->id, $this->admin->id, null, 'UJI/LUAR/0500'))->handle();
        $asal = $sesi->certificate()->sole();
        $this->assertSame(Certificate::STATUS_TERBIT, $asal->status);

        // Sesi yang sama kini terbaca di luar jangkauan (seperti sesi lama sebelum aturan 3 Des 2026).
        RawMeasurement::where('calibration_session_id', $sesi->id)->update(['titik_ukur' => 600.0]);

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/certificates/{$asal->id}/revisi", [
            'perubahan' => ['nomor_seri' => 'SN-BARU-01'],
            'alasan' => 'Salah ketik nomor seri',
        ])->assertStatus(422)->assertJsonValidationErrors('sertifikat');

        $this->assertSame(1, Certificate::where('calibration_session_id', $sesi->id)->count(), 'Tidak ada baris -R1.');
        $this->assertTrue(AuditLog::query()->where('action', AuditLog::ACTION_PENERBITAN_DITAHAN)->where('entity_id', $sesi->id)->get()
            ->contains(fn (AuditLog $j): bool => ($j->new_data['pintu'] ?? null) === PenahananProfil::PINTU_REVISI));
    }
}
