<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class PulihkanSandiEnvTest extends TestCase
{
    use RefreshDatabase;

    private const BARU = 'Pemulihan-Sandi-Unik-7391!';

    private User $akun;

    protected function setUp(): void
    {
        parent::setUp();

        // `uncompromised()` bertanya ke HIBP; jangan keluar jaringan di test.
        Http::fake(['*' => Http::response('', 200)]);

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
    }

    private function setel(?string $login, ?string $sandi): void
    {
        config([
            'seeding.pulihkan_sandi.login' => $login,
            'seeding.pulihkan_sandi.sandi' => $sandi,
        ]);
    }

    public function test_env_kosong_tidak_mengubah_apa_pun(): void
    {
        $hash = $this->akun->password;

        foreach ([[null, null], ['EMP-0042', null], [null, self::BARU]] as [$l, $s]) {
            $this->setel($l, $s);
            $this->artisan('akun:pulihkan-sandi-env')->assertSuccessful();
        }

        $this->assertSame($hash, $this->akun->fresh()->password);
        $this->assertSame(2, PersonalAccessToken::count());
    }

    public function test_login_email_mereset_mencabut_token_dan_audit_tanpa_sandi(): void
    {
        $this->setel('pemilik@contoh.TEST', self::BARU);

        $this->artisan('akun:pulihkan-sandi-env')
            ->doesntExpectOutputToContain(self::BARU)
            ->assertSuccessful();

        $segar = $this->akun->fresh();
        $this->assertTrue(Hash::check(self::BARU, $segar->password));
        $this->assertSame(User::ROLE_SUPER_ADMIN, $segar->role);
        $this->assertSame(User::STATUS_AKTIF, $segar->status);
        $this->assertSame(0, PersonalAccessToken::count());

        $baris = AuditLog::where('entity_type', 'users')
            ->where('entity_id', $this->akun->id)
            ->where('note', 'like', '%PULIHKAN_SANDI%')
            ->get();
        $this->assertCount(1, $baris);
        $this->assertNull($baris[0]->changed_by);
        $this->assertSame('env PULIHKAN_SANDI', $baris[0]->new_data['jalur']);

        $json = (string) json_encode(AuditLog::all()->map->getAttributes());
        $this->assertStringNotContainsString(self::BARU, $json);
        $this->assertStringNotContainsString($segar->password, $json);
    }

    public function test_login_id_pegawai(): void
    {
        $this->setel('EMP-0042', self::BARU);

        $this->artisan('akun:pulihkan-sandi-env')->assertSuccessful();

        $this->assertTrue(Hash::check(self::BARU, $this->akun->fresh()->password));
    }

    public function test_jalan_kedua_idempoten_token_baru_tidak_dicabut(): void
    {
        $this->setel('EMP-0042', self::BARU);
        $this->artisan('akun:pulihkan-sandi-env')->assertSuccessful();

        $this->akun->createToken('sesudah-pulih');
        $hash = $this->akun->fresh()->password;
        $jumlahAudit = AuditLog::count();

        $this->artisan('akun:pulihkan-sandi-env')
            ->expectsOutputToContain('sudah sesuai')
            ->assertSuccessful();

        $this->assertSame($hash, $this->akun->fresh()->password);
        $this->assertSame(1, PersonalAccessToken::count());
        $this->assertSame($jumlahAudit, AuditLog::count());
    }

    public function test_sandi_lemah_ditolak_tanpa_perubahan(): void
    {
        $hash = $this->akun->password;
        $this->setel('EMP-0042', 'pendek1');

        $this->artisan('akun:pulihkan-sandi-env')->assertSuccessful();

        $this->assertSame($hash, $this->akun->fresh()->password);
        $this->assertSame(2, PersonalAccessToken::count());
    }

    public function test_login_tak_dikenal_sukses_tanpa_perubahan(): void
    {
        $hash = $this->akun->password;
        $this->setel('tidak@ada.test', self::BARU);

        $this->artisan('akun:pulihkan-sandi-env')
            ->doesntExpectOutputToContain(self::BARU)
            ->assertSuccessful();

        $this->assertSame($hash, $this->akun->fresh()->password);
        $this->assertSame(2, PersonalAccessToken::count());
    }
}
