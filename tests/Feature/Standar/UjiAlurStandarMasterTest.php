<?php

namespace Tests\Feature\Standar;

use App\Models\CalibrationSession;
use App\Models\Organization;
use App\Models\Standard;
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
 * Langkah `isi` tidak lagi 422 "tidak ada di organisasi ini": lab tanpa standar terdaftar
 * dibuatkan dari master, dan angka yang digerakkan nilai standar (titik terkoreksi suhu buffer, error, koreksi, Type A, u standar)
 * SAMA dengan lab master. CMC/rumus per-lab (kemampuan kalibrasi, formula) sengaja tidak dibandingkan: itu data per organisasi
 * di luar standar, dan lab kosong memang belum punya.
 */
class UjiAlurStandarMasterTest extends TestCase
{
    use MasukSebagaiAkunStudio;
    use RefreshDatabase;

    public function test_lab_tanpa_standar_tetap_jalan_dan_angkanya_sama_dengan_lab_master(): void
    {
        Storage::fake('local');
        Storage::fake('arsip');
        Simulasi::lupakan();
        $this->freezeTime();
        $this->seed(DatabaseSeeder::class);

        $master = Organization::query()->orderBy('id')->firstOrFail();
        config(['kalibrasi.organisasi_master_id' => $master->id]);
        DB::table('standards')->update(['berlaku_sampai' => now()->addYear()->toDateString()]);

        $labBaru = Organization::factory()->create();
        $this->assertSame(0, Standard::query()->where('organization_id', $labBaru->id)->count());

        $hasil = [];
        foreach ([$master, $labBaru] as $i => $org) {
            $sa = $this->akunLab($org, User::ROLE_SUPER_ADMIN, "sa{$i}@lab.test");
            $this->akunLab($org, User::ROLE_ADMIN, "admin{$i}@lab.test");

            $r = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter']);
            $r->assertOk();
            $laporan = $r->json('data.laporan.0');
            $this->assertSame('ok', $laporan['langkah'], (string) $laporan['pesan']);

            $hasil[$i] = UncertaintyCalculation::query()
                ->where('calibration_session_id', $laporan['sesi_id'])->orderBy('titik_ke')->get()
                ->map(fn ($u) => collect($u->toArray())->only(['titik_ke', 'titik_ukur', 'rata_rata', 'error', 'koreksi', 'standar_deviasi', 'type_a', 'toleransi'])
                    ->put('u_standar', collect($u->type_b_components)->firstWhere('sumber', 'ketidakpastian_standar')['nilai'] ?? null)->all())
                ->all();
        }

        $this->assertNotEmpty($hasil[0]);
        $this->assertSame($hasil[0], $hasil[1]);

        $dibuat = Standard::query()->where('organization_id', $labBaru->id)->get();
        $this->assertNotEmpty($dibuat);
        $this->assertTrue($dibuat->every(fn (Standard $s) => $s->perlu_dilengkapi && $s->sumber === 'master'));
        $this->assertTrue($dibuat->contains('nama', 'pH Buffer Solution 7'));
        $this->assertTrue($dibuat->contains('nama', 'TH-3'));
        // Lab master tidak ikut ditandai.
        $this->assertSame(0, Standard::query()->where('organization_id', $master->id)->where('perlu_dilengkapi', true)->count());
        $this->assertSame(2, CalibrationSession::withTrashed()->where('client_request_id', 'like', '51a1%')->count());
    }
}
