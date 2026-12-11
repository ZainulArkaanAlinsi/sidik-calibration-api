<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Room;
use App\Models\User;
use App\Support\KonfigurasiVersi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/** Editor data generik Studio (`/api/studio/data`, config/studio_data.php). */
class StudioDataGenerikTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
    }

    private function studio(): static
    {
        return $this->sebagaiStudio($this->pemilik);
    }

    public function test_hanya_super_admin_studio_yang_boleh(): void
    {
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'adm@sidik.test');
        $this->sebagaiStudio($admin)->getJson('/api/studio/data')->assertForbidden();
        $this->sebagaiStudio($admin)->postJson('/api/studio/data/rooms', ['kode' => 'R1', 'alasan' => 'uji uji'])->assertForbidden();
    }

    public function test_tanpa_token_ditolak(): void
    {
        $this->getJson('/api/studio/data')->assertUnauthorized();
    }

    public function test_tabel_di_luar_daftar_404(): void
    {
        $this->studio()->getJson('/api/studio/data/users')->assertNotFound();
        $this->studio()->getJson('/api/studio/data/audit_logs')->assertNotFound();
        $this->studio()->postJson('/api/studio/data/certificates', ['alasan' => 'uji uji'])->assertNotFound();
    }

    public function test_daftar_tabel_dan_buat_ubah_hapus_lunak_dengan_audit_dan_versi(): void
    {
        $v0 = KonfigurasiVersi::untuk($this->pemilik->fresh());

        $this->studio()->getJson('/api/studio/data')->assertOk()->assertJsonFragment(['tabel' => 'rooms']);

        $id = $this->studio()->postJson('/api/studio/data/rooms', [
            'kode' => 'R-1', 'nama' => 'Ruang Suhu', 'suhu_min' => 20, 'suhu_max' => 24, 'alasan' => 'ruang baru',
        ])->assertCreated()->json('data.id');

        $v1 = KonfigurasiVersi::untuk($this->pemilik->fresh());
        $this->assertNotSame($v0, $v1, 'buat harus menaikkan konfigurasi_versi');

        $this->travel(2)->seconds(); // updated_at beresolusi detik
        $this->studio()->patchJson("/api/studio/data/rooms/$id", ['nama' => 'Ruang Suhu 2', 'alasan' => 'ganti nama'])
            ->assertOk()->assertJsonPath('data.nama', 'Ruang Suhu 2');
        $v2 = KonfigurasiVersi::untuk($this->pemilik->fresh());
        $this->assertNotSame($v1, $v2);

        $this->studio()->getJson('/api/studio/data/rooms?cari=Suhu')->assertOk()->assertJsonPath('meta.total', 1);

        $this->travel(2)->seconds();
        $this->studio()->deleteJson("/api/studio/data/rooms/$id", ['alasan' => 'tidak dipakai'])->assertOk();
        $this->assertSoftDeleted('rooms', ['id' => $id]);
        $this->assertNotSame($v2, KonfigurasiVersi::untuk($this->pemilik->fresh()));
        $this->studio()->getJson("/api/studio/data/rooms/$id")->assertNotFound();

        $catatan = AuditLog::query()->where('entity_type', 'rooms')->where('entity_id', $id)->pluck('note', 'action');
        $this->assertSame('Studio data: ganti nama', $catatan['diubah_studio']);
        $this->assertSame('Studio data: tidak dipakai', $catatan['dihapus_studio']);
        $this->assertTrue($catatan->has('dibikin_studio'));
        $ubah = AuditLog::query()->where('action', 'diubah_studio')->first();
        $this->assertSame('Ruang Suhu', $ubah->old_data['nama']);
        $this->assertSame('Ruang Suhu 2', $ubah->new_data['nama']);
        $this->assertSame($this->pemilik->id, $ubah->changed_by);
    }

    public function test_kolom_dilindungi_dan_asing_ditolak_dan_alasan_wajib(): void
    {
        foreach (['organization_id' => $this->labLain->id, 'id' => 99, 'deleted_at' => '2026-01-01', 'password' => 'x'] as $k => $v) {
            $this->studio()->postJson('/api/studio/data/rooms', ['kode' => 'R', 'nama' => 'n', $k => $v, 'alasan' => 'uji uji'])
                ->assertStatus(422)->assertJsonValidationErrors('kolom');
        }
        $this->assertDatabaseCount('rooms', 0);

        $this->studio()->postJson('/api/studio/data/rooms', ['kode' => 'R', 'nama' => 'n'])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');

        $r = Room::factory()->create(['organization_id' => $this->lab->id]);
        $this->studio()->patchJson("/api/studio/data/rooms/{$r->id}", ['organization_id' => $this->labLain->id, 'alasan' => 'uji uji'])
            ->assertStatus(422);
        $this->assertSame($this->lab->id, $r->fresh()->organization_id);
        $this->studio()->deleteJson("/api/studio/data/rooms/{$r->id}")->assertStatus(422);
        $this->assertNotSoftDeleted('rooms', ['id' => $r->id]);
    }

    public function test_lab_lain_404_dan_kode_ganda_422_dan_relasi_lintas_lab_ditolak(): void
    {
        $milikLain = Room::factory()->create(['organization_id' => $this->labLain->id]);
        $this->studio()->getJson("/api/studio/data/rooms/{$milikLain->id}")->assertNotFound();
        $this->studio()->patchJson("/api/studio/data/rooms/{$milikLain->id}", ['nama' => 'x', 'alasan' => 'uji uji'])->assertNotFound();
        $this->studio()->deleteJson("/api/studio/data/rooms/{$milikLain->id}", ['alasan' => 'uji uji'])->assertNotFound();
        $this->assertSame($milikLain->nama, $milikLain->fresh()->nama);
        $this->studio()->getJson('/api/studio/data/rooms')->assertOk()->assertJsonPath('meta.total', 0);

        $this->studio()->postJson('/api/studio/data/rooms', ['kode' => 'DUP', 'nama' => 'a', 'alasan' => 'uji uji'])->assertCreated();
        $this->studio()->postJson('/api/studio/data/rooms', ['kode' => 'DUP', 'nama' => 'b', 'alasan' => 'uji uji'])
            ->assertStatus(422)->assertJsonValidationErrors('kode');

        $katLain = EquipmentCategory::factory()->create(['organization_id' => $this->labLain->id]);
        $this->studio()->postJson('/api/studio/data/calibration_methods', [
            'kode' => 'IK-1', 'equipment_category_id' => $katLain->id, 'alasan' => 'uji uji',
        ])->assertStatus(422)->assertJsonValidationErrors('equipment_category_id');
    }
}
