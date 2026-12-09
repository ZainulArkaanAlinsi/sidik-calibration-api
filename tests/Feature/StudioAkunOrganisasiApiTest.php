<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio — ganti sandi sendiri (`POST /api/studio/me/ganti-sandi`) dan profil
 * organisasi (`GET|PUT /api/studio/organisasi`); controller lab dipakai ulang.
 * Kontrak: `docs/perintah-frontend-studio-organisasi.md`.
 */
class StudioAkunOrganisasiApiTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const LAMA = 'sandi-akun-studio-1';

    private const BARU = 'KataSandiBaru#2026Studio';

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(UncompromisedVerifier::class, new class implements UncompromisedVerifier
        {
            public function verify($data): bool
            {
                return true;
            }
        });

        $this->lab = Organization::factory()->create(['nama' => 'PT Lab Satu']);
        $this->labLain = Organization::factory()->create(['nama' => 'PT Lab Dua']);
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
    }

    /** @return array<string, string> */
    private function badan(array $ubah = []): array
    {
        return ['sandi_lama' => self::LAMA, 'sandi' => self::BARU, 'sandi_confirmation' => self::BARU, ...$ubah];
    }

    // ------------------------------------------------------------ sandi

    public function test_ganti_sandi_berhasil_token_studio_bertahan_token_lain_dicabut_dan_diaudit(): void
    {
        $this->pemilik->createToken('hp-lain', ['internal']);
        $this->studio($this->pemilik, 'GET', '/api/studio/me')->assertOk(); // membuat token studio

        $this->studio($this->pemilik, 'POST', '/api/studio/me/ganti-sandi', $this->badan())
            ->assertOk()
            ->assertExactJson(['message' => 'Sandi berhasil diganti.', 'data' => ['sesi_dicabut' => 1]]);

        $this->assertTrue(Hash::check(self::BARU, (string) $this->pemilik->fresh()->password));
        $sisa = PersonalAccessToken::query()->where('tokenable_id', $this->pemilik->id)->pluck('name')->all();
        $this->assertSame(['studio'], $sisa);

        $audit = AuditLog::query()->where('entity_type', 'users')->where('entity_id', $this->pemilik->id)
            ->where('action', AuditLog::ACTION_DIUBAH)->sole();
        $this->assertSame($this->pemilik->id, $audit->changed_by);
        $this->assertSame(['password' => '[disensor]'], $audit->new_data);

        // Token Studio masih hidup.
        $this->studio($this->pemilik, 'GET', '/api/studio/me')->assertOk();
    }

    public function test_sandi_lama_salah_422_dan_tidak_mengubah_apa_pun(): void
    {
        $this->studio($this->pemilik, 'POST', '/api/studio/me/ganti-sandi', $this->badan(['sandi_lama' => 'salah-salah-1']))
            ->assertStatus(422)->assertJsonPath('kode', 'sandi_lama_salah');

        $this->assertTrue(Hash::check(self::LAMA, (string) $this->pemilik->fresh()->password));
        $this->assertSame(0, AuditLog::query()->where('entity_type', 'users')->where('action', AuditLog::ACTION_DIUBAH)->count());
    }

    public function test_sandi_lemah_atau_konfirmasi_beda_422(): void
    {
        $this->studio($this->pemilik, 'POST', '/api/studio/me/ganti-sandi', $this->badan(['sandi' => 'Pendek#12', 'sandi_confirmation' => 'Pendek#12']))
            ->assertStatus(422)->assertJsonValidationErrors('sandi');
        $this->studio($this->pemilik, 'POST', '/api/studio/me/ganti-sandi', $this->badan(['sandi_confirmation' => 'beda-sekali-123']))
            ->assertStatus(422)->assertJsonValidationErrors('sandi');
        $this->studio($this->pemilik, 'POST', '/api/studio/me/ganti-sandi', $this->badan(['sandi' => self::LAMA, 'sandi_confirmation' => self::LAMA]))
            ->assertStatus(422)->assertJsonValidationErrors('sandi');

        $this->assertTrue(Hash::check(self::LAMA, (string) $this->pemilik->fresh()->password));
    }

    public function test_token_lab_biasa_tidak_bisa_memakai_rute_studio(): void
    {
        $this->actingAs($this->pemilik)->postJson('/api/studio/me/ganti-sandi', $this->badan())->assertForbidden();
        $this->assertTrue(Hash::check(self::LAMA, (string) $this->pemilik->fresh()->password));
    }

    // ------------------------------------------------------- organisasi

    public function test_baca_organisasi_sendiri(): void
    {
        $this->studio($this->pemilik, 'GET', '/api/studio/organisasi')
            ->assertOk()
            ->assertJsonPath('data.id', $this->lab->id)
            ->assertJsonPath('data.nama', 'PT Lab Satu')
            ->assertJsonStructure(['data' => ['id', 'nama', 'alamat', 'telepon', 'email', 'no_akreditasi', 'logo_url', 'settings']]);
    }

    public function test_ubah_profil_dan_settings_per_kunci_tercatat_audit_dan_lab_lain_tidak_tersentuh(): void
    {
        $this->studio($this->pemilik, 'PUT', '/api/studio/organisasi', [
            'nama' => 'PT Lab Satu Baru', 'alamat' => 'Jl. Uji 1', 'telepon' => '021123',
            'settings' => ['prefix_sertifikat' => 'XYZ', 'desimal_sertifikat' => 3],
        ])->assertOk()
            ->assertJsonPath('data.nama', 'PT Lab Satu Baru')
            ->assertJsonPath('data.settings.prefix_sertifikat', 'XYZ')
            ->assertJsonPath('data.settings.desimal_sertifikat', 3);

        // Patch per kunci: kunci yang tidak dikirim tidak hilang.
        $this->studio($this->pemilik, 'PUT', '/api/studio/organisasi', ['settings' => ['prefix_sertifikat' => 'ABC']])
            ->assertOk()->assertJsonPath('data.settings.desimal_sertifikat', 3)->assertJsonPath('data.settings.prefix_sertifikat', 'ABC');

        $this->assertSame('PT Lab Dua', $this->labLain->fresh()->nama);

        $audit = AuditLog::query()->where('entity_type', 'organizations')->where('entity_id', $this->lab->id)
            ->where('action', AuditLog::ACTION_DIUBAH)->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(1, $audit->count());
        $this->assertSame($this->pemilik->id, $audit->first()->changed_by);
        $this->assertSame(0, AuditLog::query()->where('entity_type', 'organizations')->where('entity_id', $this->labLain->id)->where('action', AuditLog::ACTION_DIUBAH)->count());
    }

    public function test_validasi_organisasi_sama_dengan_rute_lab(): void
    {
        $this->studio($this->pemilik, 'PUT', '/api/studio/organisasi', ['email' => 'bukan-email'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->studio($this->pemilik, 'PUT', '/api/studio/organisasi', ['settings' => ['kop_path' => 'x']])
            ->assertStatus(422)->assertJsonValidationErrors('settings');
        $this->assertSame('PT Lab Satu', $this->lab->fresh()->nama);
    }

    public function test_admin_ditolak_403_di_organisasi_dan_lab_lain_tidak_bisa_dibaca(): void
    {
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');

        $this->studio($admin, 'GET', '/api/studio/organisasi')->assertForbidden();
        $this->studio($admin, 'PUT', '/api/studio/organisasi', ['nama' => 'Dibajak'])->assertForbidden();
        $this->assertSame('PT Lab Satu', $this->lab->fresh()->nama);

        // Super admin lab lain hanya melihat labnya sendiri.
        $asing = $this->akunLab($this->labLain, User::ROLE_SUPER_ADMIN, 'asing@sidik.test');
        $this->studio($asing, 'GET', '/api/studio/organisasi')->assertOk()->assertJsonPath('data.id', $this->labLain->id);
    }

    public function test_token_lab_biasa_ditolak_di_rute_organisasi_studio(): void
    {
        $this->actingAs($this->pemilik)->getJson('/api/studio/organisasi')->assertForbidden();
    }
}
