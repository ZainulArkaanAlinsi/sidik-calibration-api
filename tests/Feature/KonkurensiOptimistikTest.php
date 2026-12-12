<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\Room;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/** Tulis-bersamaan: `diubah_pada` basi -> 409; segar/tanpa -> lolos. Plus Telusuri berindeks `nomor_norm`. */
class KonkurensiOptimistikTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
    }

    public function test_studio_data_dua_edit_dengan_diubah_pada_basi_yang_kedua_409(): void
    {
        $s = fn () => $this->sebagaiStudio($this->pemilik);
        $r = $s()->postJson('/api/studio/data/rooms', ['kode' => 'R-1', 'nama' => 'A', 'suhu_min' => 20, 'suhu_max' => 24, 'alasan' => 'baru'])->assertCreated();
        $id = $r->json('data.id');
        $lihat = $r->json('data.diubah_pada');

        $this->travel(5)->seconds();
        $s()->patchJson("/api/studio/data/rooms/$id", ['nama' => 'B', 'diubah_pada' => $lihat, 'alasan' => 'edit 1'])->assertOk();

        $s()->patchJson("/api/studio/data/rooms/$id", ['nama' => 'C', 'diubah_pada' => $lihat, 'alasan' => 'edit 2'])
            ->assertStatus(409)->assertJsonPath('kode', 'data_berubah');
        $this->assertSame('B', Room::find($id)->nama);

        // Stempel segar lolos; tanpa stempel (klien lama) tetap lolos.
        $segar = Room::find($id)->updated_at->toIso8601String();
        $this->travel(5)->seconds();
        $s()->patchJson("/api/studio/data/rooms/$id", ['nama' => 'D', 'diubah_pada' => $segar, 'alasan' => 'edit 3'])->assertOk();
        $s()->patchJson("/api/studio/data/rooms/$id", ['nama' => 'E', 'alasan' => 'edit 4'])->assertOk();
    }

    public function test_standar_basi_409_segar_lolos_tanpa_stempel_lolos(): void
    {
        $admin = User::factory()->admin()->create(['organization_id' => $this->lab->id]);
        $standar = Standard::factory()->create(['organization_id' => $this->lab->id]);
        $lihat = $standar->fresh()->updated_at->toIso8601String();

        $this->travel(5)->seconds();
        $this->actingAs($admin)->putJson("/api/standards/{$standar->id}", ['ketidakpastian' => 0.01, 'diubah_pada' => $lihat])->assertOk();
        $this->actingAs($admin)->putJson("/api/standards/{$standar->id}", ['ketidakpastian' => 0.02, 'diubah_pada' => $lihat])
            ->assertStatus(409)->assertJsonPath('kode', 'data_berubah');
        $this->assertEqualsWithDelta(0.01, (float) $standar->fresh()->ketidakpastian, 1e-12);

        $this->actingAs($admin)->putJson("/api/standards/{$standar->id}", ['ketidakpastian' => 0.03])->assertOk();
    }

    public function test_user_basi_409_segar_lolos(): void
    {
        $admin = User::factory()->admin()->create(['organization_id' => $this->lab->id]);
        $t = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI]);
        $lihat = $t->fresh()->updated_at->toIso8601String();

        $this->travel(5)->seconds();
        $this->actingAs($admin)->putJson("/api/users/{$t->id}", ['department' => 'A', 'diubah_pada' => $lihat])->assertOk();
        $this->actingAs($admin)->putJson("/api/users/{$t->id}", ['department' => 'B', 'diubah_pada' => $lihat])->assertStatus(409);
        $this->assertSame('A', $t->fresh()->department);
        $this->actingAs($admin)->putJson("/api/users/{$t->id}", ['department' => 'C', 'diubah_pada' => $t->fresh()->updated_at->toIso8601String()])->assertOk();
    }

    public function test_alat_basi_409_segar_lolos(): void
    {
        $admin = User::factory()->admin()->create(['organization_id' => $this->lab->id]);
        $alat = Equipment::factory()->create(['organization_id' => $this->lab->id]);
        $lihat = $alat->fresh()->updated_at->toIso8601String();

        $this->travel(5)->seconds();
        $this->actingAs($admin)->putJson("/api/equipments/{$alat->id}", ['merk' => 'M1', 'diubah_pada' => $lihat])->assertOk();
        $this->actingAs($admin)->putJson("/api/equipments/{$alat->id}", ['merk' => 'M2', 'diubah_pada' => $lihat])->assertStatus(409);
        $this->assertSame('M1', $alat->fresh()->merk);
    }

    public function test_telusuri_nomor_sama_dengan_pencarian_lama_dan_pakai_indeks(): void
    {
        $admin = User::factory()->admin()->create(['organization_id' => $this->lab->id]);
        $buat = function (string $nomor) use ($admin): Certificate {
            $alat = Equipment::factory()->create(['organization_id' => $this->lab->id, 'customer_id' => Customer::factory()->create(['organization_id' => $this->lab->id])->id]);

            return Certificate::factory()->create([
                'organization_id' => $this->lab->id, 'nomor' => $nomor, 'status' => Certificate::STATUS_TERBIT,
                'calibration_session_id' => CalibrationSession::factory()->create(['organization_id' => $this->lab->id, 'equipment_id' => $alat->id, 'teknisi_id' => $admin->id])->id,
            ]);
        };
        $a = $buat('KAL/2026/0100');
        $r = $buat('KAL/2026/0100-R1');
        $buat('KAL/2026/0200');

        $this->assertSame('KAL20260100', $a->fresh()->nomor_norm);

        foreach (['kal/2026/0100', 'KAL-2026-0100', 'kal.2026.0100', '0100'] as $q) {
            $nomor = collect($this->actingAs($admin)->getJson('/api/sertifikat/telusuri?q='.rawurlencode($q))->assertOk()->json('data'))->pluck('nomor')->sort()->values()->all();
            $this->assertSame(['KAL/2026/0100', 'KAL/2026/0100-R1'], $nomor, $q);
        }

        $driver = DB::connection()->getDriverName();
        $explainSql = $driver === 'sqlite'
            ? "EXPLAIN QUERY PLAN SELECT id FROM certificates WHERE organization_id = ? AND nomor_norm LIKE 'KAL20260100%' ESCAPE '!'"
            : "EXPLAIN SELECT id FROM certificates WHERE organization_id = ? AND nomor_norm LIKE 'KAL20260100%' ESCAPE '!'";
        $rencana = json_encode(DB::select($explainSql, [$this->lab->id]));
        $this->assertStringContainsString('certificates_org_nomor_norm_index', $rencana);
        $this->assertNotNull($r->fresh()->nomor_norm);
    }
}
