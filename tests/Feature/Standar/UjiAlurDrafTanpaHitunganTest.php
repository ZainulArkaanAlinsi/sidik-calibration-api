<?php

namespace Tests\Feature\Standar;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\UncertaintyCalculation;
use App\Models\User;
use App\Support\Simulasi;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * 11 Des 2026, simulasi produksi: 11 profil suhu/spektro gagal di langkah `hitung` dengan
 * "tidak satu pun titik terhitung. Server tidak menyebut alasan". Akar: sesi DRAF tersimpan
 * sebelum datanya lengkap (CMC belum ada) tetap nol hitungan selamanya — `ulangi_gagal` tidak
 * pernah menghitung ulangnya, sementara pratinjau (data sudah lengkap) menjawab "tidak ada
 * yang tertahan". Sekarang draf tanpa hitungan dihitung ulang, dan kalau tetap nol alasannya
 * datang dari server.
 */
class UjiAlurDrafTanpaHitunganTest extends TestCase
{
    use MasukSebagaiAkunStudio;
    use RefreshDatabase;

    /** @return array{0: Organization, 1: User} */
    private function labBaruDenganCmcSebagian(): array
    {
        Storage::fake('local');
        Storage::fake('arsip');
        Simulasi::lupakan();
        $this->freezeTime();
        $this->seed(DatabaseSeeder::class);

        $master = Organization::query()->orderBy('id')->firstOrFail();
        config(['kalibrasi.organisasi_master_id' => $master->id]);
        DB::table('standards')->update(['berlaku_sampai' => now()->addYear()->toDateString()]);

        $lab = Organization::factory()->create();
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $lab->id, 'kode' => 'x-sebagian', 'nama' => 'X']);

        // Baris CMC "sebagian" (pita di luar semua set point uji): aturan #409 "lab kosong" tidak
        // menyalin apa pun, jadi titik uji tidak punya CMC dan ditahan.
        CalibrationCapability::query()->create([
            'organization_id' => $lab->id,
            'equipment_category_id' => $kategori->id,
            'nama_alat' => 'Temperature Indicator tanpa Sensor',
            'parameter' => 'Suhu',
            'range_min' => 9000, 'range_max' => 9001, 'satuan' => '°C',
            'ketidakpastian_terbaik' => 1, 'satuan_ketidakpastian' => '°C', 'faktor_cakupan' => 2,
        ]);

        $sa = $this->akunLab($lab, User::ROLE_SUPER_ADMIN, 'sa-sebagian@lab.test');
        $this->akunLab($lab, User::ROLE_ADMIN, 'admin-sebagian@lab.test');

        return [$lab, $sa];
    }

    public function test_draf_tanpa_hitungan_dihitung_ulang_setelah_data_dilengkapi(): void
    {
        [$lab, $sa] = $this->labBaruDenganCmcSebagian();

        $pertama = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'tits', 'ulangi_gagal' => true]);
        $pertama->assertOk();
        $l1 = $pertama->json('data.laporan.0');
        $this->assertSame('hitung', $l1['langkah']);
        $this->assertSame('gagal', $l1['hasil']);
        // Alasan dari server, bukan "tidak menyebut alasan".
        $this->assertStringContainsString('CMC', (string) $l1['pesan']);
        $sesi = CalibrationSession::query()->findOrFail($l1['sesi_id']);
        $this->assertSame(0, $sesi->uncertaintyCalculations()->count());
        $this->assertGreaterThan(0, $sesi->rawMeasurements()->count());

        // Admin melengkapi: baris sebagian dibuang → lab tanpa CMC untuk profil ini (disalin dari master).
        CalibrationCapability::query()->where('organization_id', $lab->id)->delete();
        // Permintaan baru di produksi = proses/lingkup baru; ingatan "sudah dicek" tidak ikut terbawa.
        app()->forgetScopedInstances();

        $ulang = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'tits', 'ulangi_gagal' => true]);
        $ulang->assertOk();
        $l2 = $ulang->json('data.laporan.0');
        $this->assertSame('ok', $l2['hasil'], (string) $l2['pesan']);
        $this->assertSame($l1['sesi_id'], $l2['sesi_id']);
        $this->assertGreaterThan(0, UncertaintyCalculation::query()->where('calibration_session_id', $l1['sesi_id'])->count());
    }

    public function test_tetap_nol_maka_alasan_datang_dari_server_bukan_kalimat_kosong(): void
    {
        [$lab, $sa] = $this->labBaruDenganCmcSebagian();

        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'tits', 'ulangi_gagal' => true])->assertOk();
        app()->forgetScopedInstances();
        // Baris sebagian tetap ada: dihitung ulang pun tetap nol, dan alasannya disebut.
        $ulang = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'tits', 'ulangi_gagal' => true]);
        $l = $ulang->json('data.laporan.0');

        $this->assertSame('gagal', $l['hasil']);
        $this->assertSame('hitung', $l['langkah']);
        $this->assertStringNotContainsString('Server tidak menyebut alasan', (string) $l['pesan']);
        $this->assertStringContainsString('CMC', (string) $l['pesan']);
    }
}
