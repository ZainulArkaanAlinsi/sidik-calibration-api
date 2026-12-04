<?php

namespace Tests\Feature;

use App\Filament\Resources\CalibrationSessions\Pages\ListCalibrationSessions;
use App\Jobs\GenerateCertificate;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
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
 * Enclosure di tepi tabel kalibrator/termokopel, sesudah keputusan pemilik 4 Des 2026 (lepas tahan):
 *
 *  - Furnace di atas 500 °C dan Refrigerator di bawah 0 °C TIDAK lagi ditahan per aturan suhu. Type N Yokogawa:
 *    tabelnya mencakup -20 sampai 1000 °C, master menghitung nilai nyata (PARITAS-PR326), aplikasi ikut.
 *  - Index termokopel di luar rentang tabel (Type K 500/600/1000 °C, -20 °C) atau tanpa baris tepat di index
 *    (E26-1, Recorder 10 °C) = `belum_dihitung` PER TITIK dengan pesan "data tabel sensor kosong, isi di Studio";
 *    set point lain tetap dihitung dan sesinya boleh terbit (titik tak terhitung = PERINGATAN validator, tidak
 *    tercetak). Master diam-diam memakai 0 di sel kosong; itu tidak ditiru.
 *  - Yang masih ditahan keras di ketiga pintu (approve API, panel, job) dan revisi: HASIL TERSIMPAN BASI, yaitu
 *    titik seperti itu yang masih punya baris `uncertainty_calculations` dari kode lama. Lepas lewat hitung ulang.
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

    /** @var list<array{titik_ke: int, alasan: string}> `meta.belum_dihitung` respons simpan terakhir. */
    private array $belumDihitung = [];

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
    private function sesi(string $nama, float|array $setpoint, string $kode = 'yokogawa', ?string $tipe = null): CalibrationSession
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
            'tipe_sensor' => $tipe ?? self::TIPE[$kode],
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
        ])->assertCreated();
        $this->belumDihitung = (array) $id->json('meta.belum_dihitung');
        $id = $id->json('data.id');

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

    /**
     * Sesi tersimpan dengan Type N 500 °C (dihitung), lalu tipe sensornya dibaca Type K: U95 sensor Type K Yokogawa
     * hanya 0-400 °C, jadi hasil tersimpan titik itu basi (dulu nilai tepi tabel dipakai).
     */
    private function sesiBasi(): CalibrationSession
    {
        $sesi = $this->sesi('Furnace', 500.0);
        $this->assertSame(1, $sesi->uncertaintyCalculations()->count());
        $sesi->forceFill(['tipe_sensor' => 'Type K'])->save();

        return $sesi->fresh();
    }

    private function setujuiOk(CalibrationSession $sesi, string $nomor): void
    {
        Queue::fake();
        $this->setujui($sesi, $nomor)->assertOk();
        $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sesi->fresh()->status);
        $this->assertFalse(Queue::pushed(GenerateCertificate::class)->isEmpty());
    }

    /** Furnace Type N 600 dan 1000 °C: master menghitung nilai nyata (ks 1,49/2,55, us 2,7), aplikasi ikut. */
    public function test_furnace_type_n_600_dan_1000_dihitung_seperti_master_dan_bisa_disetujui(): void
    {
        $sesi = $this->sesi('Furnace', [600.0, 1000.0]);

        $this->assertSame([], $this->belumDihitung);
        $this->assertSame(2, $sesi->uncertaintyCalculations()->count());
        $this->assertSame([], app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi));
        // CMC Furnace 3,0 °C (lampiran) adalah lantai; master U = CMC 3 di kedua titik.
        foreach ($sesi->uncertaintyCalculations as $u) {
            $this->assertGreaterThanOrEqual(3.0, (float) $u->ketidakpastian_diperluas);
        }

        $this->setujuiOk($sesi, 'UJI/LUAR/0600');
    }

    /** Refrigerator Yokogawa Type N -20 °C: tabel Type N mulai -20 °C (master ks -0,15, us 0,76), dihitung. */
    public function test_refrigerator_type_n_minus_20_yokogawa_dihitung_dan_bisa_disetujui(): void
    {
        $sesi = $this->sesi('Refrigerator', -20.0);

        $this->assertSame([], $this->belumDihitung);
        $this->assertSame(1, $sesi->uncertaintyCalculations()->count());
        $this->setujuiOk($sesi, 'UJI/LUAR/0020');
    }

    /**
     * Type K 600 °C (tabel sensor Type K Yokogawa berhenti di 500/400 °C; master membaca sel kosong sebagai 0):
     * titik itu `belum_dihitung` dengan pesan Studio, titik 300 °C tetap dihitung, sesi boleh terbit.
     */
    public function test_type_k_600_belum_dihitung_per_titik_titik_lain_terbit(): void
    {
        $sesi = $this->sesi('Furnace', [300.0, 600.0], 'yokogawa', 'Type K');

        $this->assertSame([1], $sesi->uncertaintyCalculations()->pluck('titik_ke')->map(fn ($k) => (int) $k)->all());
        $this->assertSame([2], array_column($this->belumDihitung, 'titik_ke'));
        $this->assertStringContainsString('di luar tabel', $this->belumDihitung[0]['alasan']);
        $this->assertStringContainsString('Data tabel sensor kosong di suhu ini, isi di Studio', $this->belumDihitung[0]['alasan']);
        $this->assertSame([], app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi));

        $validasi = $this->actingAs($this->admin, 'sanctum')->getJson("/api/calibrations/{$sesi->id}/validasi")->assertOk();
        $validasi->assertJsonPath('data.boleh_terbit', true);
        $this->assertNotNull(collect($validasi->json('data.temuan'))->firstWhere('kode', 'titik_tidak_terhitung'));

        $this->setujuiOk($sesi, 'UJI/LUAR/0300');
    }

    /** Hasil tersimpan basi ditahan di approve API, tombol Setujui panel, dan job. */
    public function test_hasil_tersimpan_basi_ditahan_di_ketiga_pintu(): void
    {
        $sesi = $this->sesiBasi();

        // Pintu 1: approve API.
        $this->assertDitolak($sesi, 'U95 sensor di luar tabel');

        // Pintu 2: tombol Setujui panel.
        Livewire::actingAs($this->admin)
            ->test(ListCalibrationSessions::class)
            ->callAction(TestAction::make('approve')->table($sesi), ['nomor_sertifikat' => 'UJI/LUAR/0002', 'abaikan_peringatan' => true]);
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $sesi->fresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', AuditLog::ACTION_PENERBITAN_DITAHAN)
            ->where('entity_id', $sesi->id)->get()
            ->filter(fn (AuditLog $j): bool => ($j->new_data['pintu'] ?? null) === PenahananProfil::PINTU_APPROVE_PANEL)->count());

        // Pintu 3: job (sesi yang telanjur disetujui).
        Notification::fake();
        $sesi->forceFill(['status' => CalibrationSession::STATUS_DISETUJUI])->save();
        (new GenerateCertificate($sesi->id, $this->admin->id, null, 'UJI/LUAR/0003'))->handle();

        $sertifikat = $sesi->certificate()->sole();
        $this->assertSame(Certificate::STATUS_GAGAL, $sertifikat->status);
        $this->assertNull($sertifikat->pdf_path);
    }

    /**
     * Hitung ulang membuang baris basi (titiknya jadi `belum_dihitung`, operator mengonfirmasi penghapusan titik
     * itu); titik lain tetap, penahanannya lepas. Sesi satu titik dilepas lewat simpan ulang dari aplikasi:
     * `kalibrasi:hitung-ulang` sengaja menolak mengosongkan seluruh hasil sesi.
     */
    public function test_hitung_ulang_melepas_penahanan_hasil_basi(): void
    {
        $sesi = $this->sesi('Furnace', [300.0, 500.0]);
        $this->assertSame(2, $sesi->uncertaintyCalculations()->count());
        $sesi->forceFill(['tipe_sensor' => 'Type K'])->save();
        $sesi = $sesi->fresh();

        $profil = app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment);
        $this->assertSame([2], array_column(array_column($profil->penahanTerbit($sesi), 'konteks'), 'titik_ke'));

        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesi->id]])
            ->expectsConfirmation('  Terusin dan hapus hasil titik 2?', 'yes')
            ->assertSuccessful();

        $segar = $sesi->fresh();
        $this->assertSame([1], $segar->uncertaintyCalculations()->pluck('titik_ke')->map(fn ($k) => (int) $k)->all());
        $this->assertSame([], $profil->penahanTerbit($segar));
    }

    /**
     * E26-1 (keputusan pemilik 3 Des, diubah 4 Des 2026): Recorder ber-index 10 °C. Master tidak punya baris 10
     * (VLOOKUP persis -> #N/A -> sel kosong); baris 0 °C tidak lagi dipakai. Titiknya `belum_dihitung`.
     */
    public function test_recorder_index_10_belum_dihitung_dengan_pesan_studio(): void
    {
        foreach ([10.0, 15.0] as $sp) {
            $sesi = $this->sesi('Oven', $sp, 'recorder');
            $this->assertSame(0, $sesi->uncertaintyCalculations()->count(), "Recorder {$sp} °C: tidak dihitung.");
            $this->assertStringContainsString('tidak punya baris index 10 °C', $this->belumDihitung[0]['alasan'] ?? '');
            $this->assertStringContainsString('isi di Studio', $this->belumDihitung[0]['alasan']);
            $this->assertSame([], app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi));

            // Satu-satunya titik tidak terhitung: sesi tanpa hasil, ditolak validator (bukan penahanan).
            $this->assertNotSame(PenahananProfil::KODE, $this->setujui($sesi)->assertStatus(422)->json('kode'));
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

        $this->sesiBasi();
        $satu = $hitung();
        $this->sesiBasi();
        $this->sesiBasi();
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

        // Hasil tersimpan sesi yang sama kini basi (tipe sensor Type K: U95 sensor hanya sampai 400 °C).
        $sesi->forceFill(['tipe_sensor' => 'Type K'])->save();

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/certificates/{$asal->id}/revisi", [
            'perubahan' => ['nomor_seri' => 'SN-BARU-01'],
            'alasan' => 'Salah ketik nomor seri',
        ])->assertStatus(422)->assertJsonValidationErrors('sertifikat');

        $this->assertSame(1, Certificate::where('calibration_session_id', $sesi->id)->count(), 'Tidak ada baris -R1.');
        $this->assertTrue(AuditLog::query()->where('action', AuditLog::ACTION_PENERBITAN_DITAHAN)->where('entity_id', $sesi->id)->get()
            ->contains(fn (AuditLog $j): bool => ($j->new_data['pintu'] ?? null) === PenahananProfil::PINTU_REVISI));
    }
}
