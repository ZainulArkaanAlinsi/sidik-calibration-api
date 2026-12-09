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

    public function test_daftar_tertaut_menyaring_standar_tercetak_dan_angka_tidak_berubah(): void
    {
        $this->seed(DatabaseSeeder::class);

        // Sesi yang mencetak >= 2 standar.
        $sesi = null;
        $awal = null;

        foreach (CalibrationSession::query()->orderBy('id')->get() as $kandidat) {
            try {
                $s = $this->snapshot($kandidat);
            } catch (\Throwable) {
                continue;
            }

            if (count($s['standar_digunakan'] ?? []) >= 2 && $kandidat->equipment !== null) {
                $sesi = $kandidat;
                $awal = $s;
                break;
            }
        }

        $this->assertNotNull($sesi, 'Tidak ada sesi bawaan dengan >= 2 standar tercetak.');

        $kode = app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->kode();
        $org = (int) $sesi->organization_id;
        $dicetak = collect($awal['standar_digunakan']);
        $simpan = Standard::query()->where('organization_id', $org)->where('nama', $dicetak->first()['name'])->firstOrFail();

        // Hapus: hanya standar pertama yang tertaut.
        StandarProfil::query()->create(['organization_id' => $org, 'standard_id' => $simpan->id, 'kode_profil' => $kode, 'urutan' => 0]);
        $sesudah = $this->snapshot($sesi);

        $this->assertSame([$simpan->nama], array_column($sesudah['standar_digunakan'], 'name'));
        // Angka tidak dibaca dari tabel ini: seluruh snapshot selain daftar standar sama.
        unset($awal['standar_digunakan'], $sesudah['standar_digunakan']);
        $this->assertEquals($awal, $sesudah);

        // Tambah: standar baru yang dicentang teknisi dan tertaut tetap tercetak; yang tak tertaut tidak.
        $baru = Standard::factory()->create(['organization_id' => $org, 'nama' => 'Standar Tambahan Uji', 'parameter_kondisi' => null]);
        $sesi->standarDicek()->attach($baru->id, ['dipakai' => true]);
        $this->assertNotContains('Standar Tambahan Uji', array_column($this->snapshot($sesi)['standar_digunakan'], 'name'));

        StandarProfil::query()->create(['organization_id' => $org, 'standard_id' => $baru->id, 'kode_profil' => $kode, 'urutan' => 1]);
        $nama = array_column($this->snapshot($sesi)['standar_digunakan'], 'name');
        $this->assertContains('Standar Tambahan Uji', $nama);
        $this->assertContains($simpan->nama, $nama);
        $this->assertCount(2, $nama);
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
