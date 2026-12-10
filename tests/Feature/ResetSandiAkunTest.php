<?php

namespace Tests\Feature;

use App\Console\Commands\ResetSandiAkun;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ResetSandiAkunTest extends TestCase
{
    use RefreshDatabase;

    public const SANDI_UJI = 'AbC\\<def>Ghi1234567890!@#$%^&*()xy';

    private User $akun;

    protected function setUp(): void
    {
        parent::setUp();

        $this->akun = User::factory()->create([
            'organization_id' => Organization::factory()->create()->id,
            'email' => 'Pemilik@Contoh.test',
            'employee_id' => 'EMP-0042',
            'role' => User::ROLE_SUPER_ADMIN,
            'status' => User::STATUS_AKTIF,
            'password' => 'sandi-lama-123',
        ]);
        $this->akun->createToken('lab');
        $this->akun->createToken('studio');

        // `Str::password()` tidak lewat `Str::random()`; timpa pembuatnya.
        Artisan::registerCommand(new class extends ResetSandiAkun
        {
            protected function buatSandi(): string
            {
                return ResetSandiAkunTest::SANDI_UJI;
            }
        });
    }

    private function jalankanBerhasil(string $login): void
    {
        $this->artisan('akun:reset-sandi', ['login' => $login])
            ->expectsConfirmation('Setel ulang sandi akun ini dan cabut semua sesinya?', 'yes')
            ->assertSuccessful();
    }

    public function test_reset_lewat_email_case_insensitive(): void
    {
        $this->jalankanBerhasil('pemilik@contoh.TEST');

        $segar = $this->akun->fresh();
        $this->assertFalse(Hash::check('sandi-lama-123', $segar->password));
        $this->assertTrue(Hash::check(self::SANDI_UJI, $segar->password));
        $this->assertSame(User::ROLE_SUPER_ADMIN, $segar->role);
        $this->assertSame(User::STATUS_AKTIF, $segar->status);
    }

    public function test_reset_lewat_id_pegawai(): void
    {
        $this->jalankanBerhasil('EMP-0042');

        $this->assertTrue(Hash::check(self::SANDI_UJI, $this->akun->fresh()->password));
    }

    public function test_semua_token_dicabut(): void
    {
        $this->assertSame(2, PersonalAccessToken::count());

        $this->jalankanBerhasil('EMP-0042');

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_login_tak_dikenal_gagal_dan_tak_ada_yang_berubah(): void
    {
        $hashLama = $this->akun->password;

        $this->artisan('akun:reset-sandi', ['login' => 'tidak@ada.test', '--force' => true])
            ->expectsOutputToContain('Akun tidak ditemukan.')
            ->assertFailed();

        $this->assertSame($hashLama, $this->akun->fresh()->password);
        $this->assertSame(2, PersonalAccessToken::count());
        $this->assertSame(0, AuditLog::where('note', 'like', '%akun:reset-sandi%')->count());
    }

    public function test_menolak_konfirmasi_tidak_mengubah_apa_pun(): void
    {
        $hashLama = $this->akun->password;

        $this->artisan('akun:reset-sandi', ['login' => 'EMP-0042'])
            ->expectsConfirmation('Setel ulang sandi akun ini dan cabut semua sesinya?', 'no')
            ->assertFailed();

        $this->assertSame($hashLama, $this->akun->fresh()->password);
        $this->assertSame(2, PersonalAccessToken::count());
    }

    public function test_force_melewati_konfirmasi(): void
    {
        $this->artisan('akun:reset-sandi', ['login' => 'EMP-0042', '--force' => true])
            ->assertSuccessful();

        $this->assertTrue(Hash::check(self::SANDI_UJI, $this->akun->fresh()->password));
    }

    public function test_audit_tertulis_satu_baris_tanpa_sandi(): void
    {
        $this->jalankanBerhasil('EMP-0042');

        $baris = AuditLog::where('entity_type', 'users')
            ->where('entity_id', $this->akun->id)
            ->where('action', AuditLog::ACTION_DIUBAH)
            ->where('note', 'like', '%akun:reset-sandi%')
            ->get();

        $this->assertCount(1, $baris);
        $this->assertNull($baris[0]->changed_by);
        $this->assertSame('artisan akun:reset-sandi', $baris[0]->new_data['jalur']);

        $json = json_encode(AuditLog::all()->map->getAttributes());
        $this->assertStringNotContainsString('def', (string) $json);
        $this->assertStringNotContainsString($this->akun->fresh()->password, (string) $json);
    }

    public function test_sandi_tercetak_mentah_termasuk_backslash_dan_kurung_sudut(): void
    {
        $this->artisan('akun:reset-sandi', ['login' => 'EMP-0042', '--force' => true])
            ->expectsOutputToContain(self::SANDI_UJI)
            ->assertSuccessful();
    }
}
