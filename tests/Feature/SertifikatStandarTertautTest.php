<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Standard;
use App\Models\StandarProfil;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\CertificateSnapshotBuilder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Standar yang tercetak di sertifikat mengikuti `standar_profil` (keputusan pemilik
 * 9 Des 2026). Tanpa baris tautan: snapshot identik. Disemai dari lembar bawaan:
 * identik untuk SEMUA sesi bawaan seeder. Angka tidak dibaca dari tabel ini.
 */
class SertifikatStandarTertautTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function snapshot(CalibrationSession $sesi): array
    {
        $sertifikat = new Certificate;
        $sertifikat->forceFill([
            'organization_id' => $sesi->organization_id,
            'calibration_session_id' => $sesi->id,
            'nomor' => 'UJI/'.$sesi->id,
            'qr_token' => 'uji-'.$sesi->id,
            'qr_payload' => 'https://contoh.invalid/verify/uji-'.$sesi->id,
            'diterbitkan_pada' => now()->startOfDay(),
            'berlaku_sampai' => now()->addYear()->startOfDay(),
            'status' => Certificate::STATUS_MENUNGGU_GENERATE,
        ]);

        $lengkap = CalibrationSession::with([
            'equipment.customer', 'organization', 'teknisi', 'reviewer', 'standard', 'thermohygro',
            'standarDicek', 'calibrationMethod', 'room', 'rawMeasurements', 'uncertaintyCalculations.standard',
        ])->findOrFail($sesi->id);

        return app(CertificateSnapshotBuilder::class)->bangun($lengkap, $sertifikat);
    }

    /** @return array<int, array<string, mixed>> */
    private function semuaSnapshot(): array
    {
        $hasil = [];

        foreach (CalibrationSession::query()->orderBy('id')->get() as $sesi) {
            try {
                $hasil[$sesi->id] = $this->snapshot($sesi);
            } catch (\Throwable $e) {
                $hasil[$sesi->id] = 'galat: '.$e->getMessage();
            }
        }

        return $hasil;
    }

    public function test_snapshot_semua_sesi_identik_sebelum_dan_sesudah_semai(): void
    {
        $this->seed(DatabaseSeeder::class);

        $sebelum = $this->semuaSnapshot();
        $this->assertGreaterThan(10, count($sebelum));

        $this->artisan('standar-profil:semai', ['--jalankan' => true])->assertSuccessful();
        $this->assertGreaterThan(0, StandarProfil::query()->count());

        $sesudah = $this->semuaSnapshot();

        foreach ($sebelum as $id => $s) {
            $this->assertSame($s, $sesudah[$id], "sesi #{$id}: snapshot berubah setelah semai");
        }
    }

    /**
     * Sesi pH (profil yang master-nya SELALU mencetak termometer) dengan standar termometer
     * terdaftar: cetak-saja = termometer; masuk angka = standar titik/sesi/centang.
     *
     * @return array{0: CalibrationSession, 1: string, 2: int, 3: Standard}
     */
    private function sesiDenganTermometer(): array
    {
        $this->seed(DatabaseSeeder::class);

        foreach (CalibrationSession::query()->whereHas('equipment')->orderBy('id')->get() as $sesi) {
            $kode = app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->kode();

            if ($kode !== 'ph_meter') {
                continue;
            }

            $org = (int) $sesi->organization_id;
            $termo = Standard::query()->where('organization_id', $org)->where('nama', 'Termometer & Sensor Std.')->first()
                ?? Standard::factory()->create(['organization_id' => $org, 'nama' => 'Termometer & Sensor Std.', 'serial_number' => '23P1005', 'parameter_kondisi' => null]);

            return [$sesi, $kode, $org, $termo];
        }

        $this->fail('Tidak ada sesi pH bawaan.');
    }

    public function test_daftar_tertaut_hanya_menyembunyikan_standar_cetak_saja_bukan_standar_angka(): void
    {
        [$sesi, $kode, $org, $termo] = $this->sesiDenganTermometer();

        $awal = $this->snapshot($sesi);
        $nama = array_column($awal['standar_digunakan'], 'name');
        $this->assertContains('Termometer & Sensor Std.', $nama);

        // Standar yang masuk angka sesi ini (titik, standar sesi, centang).
        $angka = collect([$sesi->standard])->merge($sesi->uncertaintyCalculations->pluck('standard'))
            ->merge($sesi->standarDicek->filter(fn ($d) => (bool) $d->pivot->dipakai))
            ->filter()->unique('id')->values();
        $this->assertNotEmpty($angka);

        // Tertaut hanya SATU standar sembarang yang bukan angka & bukan termometer → termometer (cetak-saja,
        // tak tertaut) hilang, SEMUA standar angka tetap tercetak walau tidak tertaut.
        $lain = Standard::factory()->create(['organization_id' => $org, 'nama' => 'Standar Lain Tertaut', 'parameter_kondisi' => null]);
        StandarProfil::query()->create(['organization_id' => $org, 'standard_id' => $lain->id, 'kode_profil' => $kode, 'urutan' => 0]);

        $sesudah = $this->snapshot($sesi);
        $namaSesudah = array_column($sesudah['standar_digunakan'], 'name');
        $this->assertNotContains('Termometer & Sensor Std.', $namaSesudah);

        foreach ($angka as $s) {
            $this->assertContains($s->nama, $namaSesudah, "standar angka {$s->nama} hilang dari sertifikat");
        }

        // Angka tidak berubah: seluruh snapshot selain daftar standar sama.
        unset($awal['standar_digunakan'], $sesudah['standar_digunakan']);
        $this->assertEquals($awal, $sesudah);

        // Menautkan termometer mengembalikannya.
        StandarProfil::query()->create(['organization_id' => $org, 'standard_id' => $termo->id, 'kode_profil' => $kode, 'urutan' => 1]);
        $this->assertContains('Termometer & Sensor Std.', array_column($this->snapshot($sesi)['standar_digunakan'], 'name'));
    }

    public function test_standar_dicentang_tercetak_baik_tertaut_maupun_tidak(): void
    {
        [$sesi, $kode, $org] = $this->sesiDenganTermometer();

        $baru = Standard::factory()->create(['organization_id' => $org, 'nama' => 'Standar Tambahan Uji', 'parameter_kondisi' => null]);
        $sesi->standarDicek()->attach($baru->id, ['dipakai' => true]);

        $lain = Standard::factory()->create(['organization_id' => $org, 'nama' => 'Standar Lain Tertaut', 'parameter_kondisi' => null]);
        StandarProfil::query()->create(['organization_id' => $org, 'standard_id' => $lain->id, 'kode_profil' => $kode, 'urutan' => 0]);

        // Dicentang & dipakai = masuk angka: tercetak walau tak tertaut.
        $this->assertContains('Standar Tambahan Uji', array_column($this->snapshot($sesi)['standar_digunakan'], 'name'));

        // Ditautkan: tetap tercetak.
        StandarProfil::query()->create(['organization_id' => $org, 'standard_id' => $baru->id, 'kode_profil' => $kode, 'urutan' => 1]);
        $this->assertContains('Standar Tambahan Uji', array_column($this->snapshot($sesi)['standar_digunakan'], 'name'));
    }

    public function test_bangun_ulang_sertifikat_terbit_tidak_menyaring_daftar_standar(): void
    {
        [$sesi, $kode, $org] = $this->sesiDenganTermometer();
        $lain = Standard::factory()->create(['organization_id' => $org, 'nama' => 'Standar Lain Tertaut', 'parameter_kondisi' => null]);
        StandarProfil::query()->create(['organization_id' => $org, 'standard_id' => $lain->id, 'kode_profil' => $kode, 'urutan' => 0]);

        $sertifikat = new Certificate;
        $sertifikat->forceFill(['organization_id' => $org, 'calibration_session_id' => $sesi->id, 'nomor' => 'TERBIT/1', 'qr_token' => 'terbit-1',
            'qr_payload' => 'https://contoh.invalid/verify/terbit-1', 'diterbitkan_pada' => now(), 'berlaku_sampai' => now()->addYear(), 'status' => Certificate::STATUS_TERBIT]);
        $lengkap = CalibrationSession::with(['equipment.customer', 'organization', 'teknisi', 'reviewer', 'standard', 'thermohygro', 'standarDicek', 'calibrationMethod', 'room', 'rawMeasurements', 'uncertaintyCalculations.standard'])->findOrFail($sesi->id);

        $disaring = app(CertificateSnapshotBuilder::class)->bangun($lengkap, $sertifikat);
        $utuh = app(CertificateSnapshotBuilder::class)->bangun($lengkap, $sertifikat, saringStandarTertaut: false);

        $this->assertNotContains('Termometer & Sensor Std.', array_column($disaring['standar_digunakan'], 'name'));
        $this->assertContains('Termometer & Sensor Std.', array_column($utuh['standar_digunakan'], 'name'));
    }

    public function test_snapshot_tersimpan_tidak_berubah_saat_daftar_diubah(): void
    {
        $this->seed(DatabaseSeeder::class);
        $sesi = CalibrationSession::query()->whereHas('equipment')->orderBy('id')->firstOrFail();

        $sertifikat = Certificate::query()->create([
            'organization_id' => $sesi->organization_id,
            'calibration_session_id' => $sesi->id,
            'nomor' => 'BEKU/1',
            'qr_token' => 'beku-1',
            'qr_payload' => 'https://contoh.invalid/verify/beku-1',
            'diterbitkan_pada' => now(),
            'berlaku_sampai' => now()->addYear(),
            'status' => Certificate::STATUS_MENUNGGU_GENERATE,
            'snapshot' => $this->snapshot($sesi),
        ]);
        $beku = $sertifikat->fresh()->snapshot;

        StandarProfil::query()->create([
            'organization_id' => $sesi->organization_id,
            'standard_id' => Standard::factory()->create(['organization_id' => $sesi->organization_id, 'parameter_kondisi' => null])->id,
            'kode_profil' => app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->kode(),
        ]);

        // Snapshot terbit adalah data tersimpan; mengubah daftar tertaut tidak menyentuhnya.
        $this->assertSame($beku, $sertifikat->fresh()->snapshot);
    }
}
