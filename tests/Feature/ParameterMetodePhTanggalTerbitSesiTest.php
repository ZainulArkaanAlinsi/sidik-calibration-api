<?php

namespace Tests\Feature;

use App\Jobs\GenerateCertificate;
use App\Models\CalibrationSession;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * Butir TM ph_meter#28 dari LEMBAR sampai SNAPSHOT sertifikat: tanggal terbit pH.
 *
 * Penetapan NYATA nomor 1 di `database/data/parameter-keputusan-metode.json`
 * (`sertifikat.tambah_hari.ph_meter` = `tambah_4`, berlaku mulai 2026-12-03) dibaca
 * dari berkasnya, bukan disuntik tes. Yang dijaga:
 *
 *  - sesi bertanggal kalibrasi SEBELUM `berlaku_mulai` tetap bentuk lama: Issuance Date =
 *    hari penerbitan sistem (bawaan `terbit_sistem`, FormatMasterSertifikat ph_meter = null);
 *  - sesi pada/sesudahnya: Issuance Date = min(tanggal kalibrasi + 4, hari penerbitan),
 *    sama dengan SERTIFIKAT!B41 `=T12+4` master pH revisi 17;
 *  - nilainya dibekukan di `snapshot.tata_letak.tanggal_master.tambah_hari`: penetapan
 *    berikutnya tidak menggeser sertifikat yang sudah terbit;
 *  - angka hitung tidak tersentuh (parameter ini hanya lingkup `cetak`).
 */
class ParameterMetodePhTanggalTerbitSesiTest extends TestCase
{
    use PenetapanParameterUji;
    use RefreshDatabase;

    /** `berlaku_mulai` penetapan nyata nomor 1. */
    private const BERLAKU = '2026-12-03';

    private const SEBELUM = '2026-12-02';

    private User $teknisi;

    private User $admin;

    private Equipment $alat;

    private Standard $buffer4;

    private Standard $buffer7;

    private Standard $buffer10;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        ParameterKeputusanMetode::lupakan();

        Organization::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->teknisi = User::factory()->create(['kode_teknisi' => 'DR']);

        $this->alat = Equipment::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => EquipmentCategory::factory()->create(['kode' => 'ph'])->id,
            'nama_alat' => 'pH Meter',
            'range_min' => 0, 'range_max' => 14,
            'satuan' => 'pH', 'resolusi' => 0.01, 'toleransi' => 0.2,
        ]);

        $this->buffer4 = Standard::factory()->create([
            'nama' => 'pH Buffer Solution 4',
            'koefisien_suhu' => ['a' => 3e-5, 'b' => -0.0023, 'c' => 4.0455],
        ]);
        $this->buffer7 = Standard::factory()->create([
            'nama' => 'pH Buffer Solution 7',
            'koefisien_suhu' => ['a' => 8e-5, 'b' => -0.0076, 'c' => 7.1182],
        ]);
        $this->buffer10 = Standard::factory()->create([
            'nama' => 'pH Buffer Solution 10',
            'koefisien_suhu' => ['a' => 9e-5, 'b' => -0.0148, 'c' => 10.262],
        ]);
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function badan(string $tanggalKalibrasi): array
    {
        return [
            'equipment_id' => $this->alat->id,
            'standard_id' => $this->buffer7->id,
            'tanggal_kalibrasi' => $tanggalKalibrasi,
            'tanggal_terima' => $tanggalKalibrasi,
            'suhu_awal' => 21.3,
            'suhu_akhir' => 21.5,
            'kelembaban_awal' => 53,
            'kelembaban_akhir' => 56,
            'measurements' => [
                [
                    'titik_ukur' => 4.00,
                    'standard_id' => $this->buffer4->id,
                    'pembacaan_sebelum' => [4.04, 4.04, 4.04, 5.00, 4.04],
                    'suhu_sebelum' => [22.2, 22.2, 22.2, 22.2, 22.2],
                    'pembacaan' => [4.00, 4.00, 4.00, 4.00, 4.00],
                    'suhu' => [22.2, 22.2, 22.1, 22.2, 22.2],
                ],
                [
                    'titik_ukur' => 7.00,
                    'standard_id' => $this->buffer7->id,
                    'pembacaan_sebelum' => [7.02, 7.04, 7.05, 7.02, 7.02],
                    'suhu_sebelum' => [22.3, 22.3, 22.3, 22.3, 22.3],
                    'pembacaan' => [7.01, 7.01, 7.00, 7.00, 7.00],
                    'suhu' => [22.2, 22.2, 22.2, 22.2, 22.2],
                ],
                [
                    'titik_ukur' => 10.01,
                    'standard_id' => $this->buffer10->id,
                    'pembacaan_sebelum' => [9.61, 9.94, 9.66, 9.61, 9.61],
                    'suhu_sebelum' => [22.2, 22.2, 22.2, 22.2, 22.2],
                    'pembacaan' => [10.11, 10.11, 10.11, 10.11, 10.11],
                    'suhu' => [22.1, 22.1, 22.1, 22.1, 22.1],
                ],
            ],
        ];
    }

    /**
     * Sesi dikalibrasi `$tanggalKalibrasi`, disimpan lewat API, lalu diterbitkan pada `$hariTerbit`
     * (jam dibekukan lewat `travelTo`, yang dipakai job sebagai `diterbitkan_pada`).
     *
     * @return array<string, mixed> snapshot sertifikat
     */
    private function terbitkan(string $tanggalKalibrasi, string $hariTerbit): array
    {
        $this->travelTo(Carbon::parse("{$hariTerbit} 10:00:00"));

        $this->actingAs($this->teknisi)
            ->postJson('/api/calibrations', $this->badan($tanggalKalibrasi))
            ->assertCreated();

        $sesi = CalibrationSession::latest('id')->firstOrFail();
        $sesi->update(['status' => CalibrationSession::STATUS_DISETUJUI]);

        (new GenerateCertificate($sesi->id, $this->admin->id))->handle();

        return $sesi->certificate()->firstOrFail()->snapshot;
    }

    public function test_sesi_sebelum_berlaku_mulai_tetap_tanggal_terbit_sistem(): void
    {
        $snapshot = $this->terbitkan(self::SEBELUM, '2026-12-20');

        $this->assertNull(data_get($snapshot, 'tata_letak.tanggal_master.tambah_hari'));
        $this->assertSame('2026-12-20', $snapshot['footer']['issuance_date'], 'Bentuk lama: hari penerbitan sistem.');
    }

    public function test_sesi_pada_berlaku_mulai_terbit_tanggal_kalibrasi_plus_4(): void
    {
        $snapshot = $this->terbitkan(self::BERLAKU, '2026-12-20');

        $this->assertSame(4, data_get($snapshot, 'tata_letak.tanggal_master.tambah_hari'));
        // SERTIFIKAT!B41 =T12+4: kalibrasi 3 Des -> terbit 7 Des, walau diterbitkan 20 Des.
        $this->assertSame('2026-12-07', $snapshot['footer']['issuance_date']);
    }

    public function test_plus_4_dibatasi_hari_penerbitan_sebenarnya(): void
    {
        $snapshot = $this->terbitkan(self::BERLAKU, '2026-12-05');

        $this->assertSame(4, data_get($snapshot, 'tata_letak.tanggal_master.tambah_hari'));
        $this->assertSame('2026-12-05', $snapshot['footer']['issuance_date'], 'Sertifikat tidak mengaku terbit sesudah hari ia diterbitkan.');
    }

    public function test_sertifikat_yang_sudah_terbit_beku_walau_penetapan_berikutnya_berubah(): void
    {
        $snapshot = $this->terbitkan(self::BERLAKU, '2026-12-20');
        $sesi = CalibrationSession::latest('id')->firstOrFail();
        $sertifikat = $sesi->certificate()->firstOrFail();

        // Penetapan nomor 2 (simulasi, BUKAN keputusan nyata) membalik ke tanggal terbit sistem untuk
        // tanggal kalibrasi yang sama. Pembanding: tata letak yang dihitung SEKARANG untuk sesi itu
        // sudah tanpa +N, tetapi sertifikat yang sudah terbit tidak boleh bergeser.
        $this->pakaiPenetapan('sertifikat.tambah_hari.ph_meter', 'terbit_sistem', self::BERLAKU);

        $this->assertNull(
            app(CalibrationProfileRegistry::class)->untukKode('ph_meter')->tataLetakSertifikat($sesi)['tanggal_master']['tambah_hari'],
        );
        $this->assertSame($snapshot, $sertifikat->fresh()->snapshot, 'Snapshot terbit tidak ditimpa.');
        $this->assertSame(4, data_get($sertifikat->fresh()->snapshot, 'tata_letak.tanggal_master.tambah_hari'));
        $this->assertSame('2026-12-07', $sertifikat->fresh()->snapshot['footer']['issuance_date']);
    }

    public function test_parameter_hanya_cetak_angka_hitung_tidak_bergeser(): void
    {
        $lama = $this->terbitkan(self::SEBELUM, '2026-12-20');
        $baru = $this->terbitkan(self::BERLAKU, '2026-12-20');

        $this->assertSame($lama['hasil'], $baru['hasil'], 'Tabel hasil pH identik: +4 hari hanya mengubah tanggal terbit.');
    }
}
