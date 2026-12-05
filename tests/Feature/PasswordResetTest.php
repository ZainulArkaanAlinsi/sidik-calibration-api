<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Organization::factory()->create();
    }

    public function test_email_terdaftar_dapat_link_reset(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'teknisi@sidik.test']);

        $this->postJson('/api/forgot-password', ['email' => 'teknisi@sidik.test'])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class);
    }

    /**
     * Email yang NGGAK terdaftar dapat balasan yang sama persis.
     *
     * Disengaja: kalau dibedain, endpoint ini jadi alat buat nebak siapa aja yang
     * punya akun — tinggal coba ratusan email, yang balasannya beda berarti ada.
     */
    public function test_email_nggak_terdaftar_balasannya_sama_persis(): void
    {
        Notification::fake();

        $terdaftar = $this->postJson('/api/forgot-password', ['email' => 'ada@sidik.test']);
        User::factory()->create(['email' => 'ada@sidik.test']);
        $asing = $this->postJson('/api/forgot-password', ['email' => 'nggak-ada@sidik.test']);

        $asing->assertOk();
        $this->assertSame($terdaftar->json('message'), $asing->json('message'));

        Notification::assertNothingSentTo([User::firstWhere('email', 'ada@sidik.test')]);
    }

    public function test_reset_pakai_token_valid_ganti_password_dan_cabut_semua_token(): void
    {
        $user = User::factory()->create([
            'email' => 'teknisi@sidik.test',
            'password' => 'passwordlama',
        ]);

        // Sesi lama yang masih hidup di HP lain.
        $user->createToken('hp-lama');
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $token = Password::createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'teknisi@sidik.test',
            'password' => 'passwordbaru123',
            'password_confirmation' => 'passwordbaru123',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Password berhasil diubah. Silakan login lagi.');

        $this->assertTrue(Hash::check('passwordbaru123', $user->fresh()->password));

        // Justru karena orang me-reset password, sesi lama harus mati.
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->postJson('/api/login', [
            'identifier' => 'teknisi@sidik.test',
            'password' => 'passwordbaru123',
        ])->assertOk();
    }

    public function test_token_ngawur_ditolak_422(): void
    {
        User::factory()->create(['email' => 'teknisi@sidik.test']);

        $this->postJson('/api/reset-password', [
            'token' => 'token-karangan',
            'email' => 'teknisi@sidik.test',
            'password' => 'passwordbaru123',
            'password_confirmation' => 'passwordbaru123',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Token reset nggak valid atau udah kadaluarsa. Minta link baru ya.');
    }

    public function test_konfirmasi_password_kalau_dikirim_dan_beda_ditolak(): void
    {
        User::factory()->create(['email' => 'teknisi@sidik.test']);

        $this->postJson('/api/reset-password', [
            'token' => 'apa-aja',
            'email' => 'teknisi@sidik.test',
            'password' => 'passwordbaru123',
            'password_confirmation' => 'beda-sendiri',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password_confirmation');
    }

    /**
     * Kontrak mobile cuma ngirim token + password (tanpa field konfirmasi) —
     * konfirmasinya dicek di UI. Backend harus nerima bentuk itu.
     */
    public function test_reset_tanpa_field_konfirmasi_tetap_jalan(): void
    {
        $user = User::factory()->create([
            'email' => 'teknisi@sidik.test',
            'password' => 'passwordlama',
        ]);

        $this->postJson('/api/reset-password', [
            'token' => Password::createToken($user),
            'email' => 'teknisi@sidik.test',
            'password' => 'passwordbaru123',
        ])->assertOk();

        $this->assertTrue(Hash::check('passwordbaru123', $user->fresh()->password));
    }

    /**
     * Audit lupa sandi 5 Des 2026: mailer yang gagal (SMTP salah/mati) tidak boleh jadi
     * 500. Email tak terdaftar tidak pernah mengirim, jadi 500 cuma muncul untuk email
     * yang ADA — membuka daftar akun. Balasannya harus sama dengan email tak terdaftar.
     */
    public function test_mailer_gagal_tetap_200_dengan_balasan_yang_sama(): void
    {
        User::factory()->create(['email' => 'teknisi@sidik.test']);
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('SMTP mati'));

        $ada = $this->postJson('/api/forgot-password', ['email' => 'teknisi@sidik.test'])->assertOk()->json();
        $tidak = $this->postJson('/api/forgot-password', ['email' => 'orang-asing@sidik.test'])->assertOk()->json();

        $this->assertSame($tidak, $ada);
    }

    /**
     * Kontrak aplikasi Lab PR #272 (butir 3): tautan email =
     * `sidik://reset-password?token=…&email=…`, dan `POST /reset-password` menerima
     * `{token, email, password, password_confirmation}` dari tautan itu apa adanya.
     */
    public function test_tautan_email_berbentuk_sidik_reset_password_dan_bisa_dipakai(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'teknisi+uji@sidik.test']);

        $this->postJson('/api/forgot-password', ['email' => 'teknisi+uji@sidik.test'])->assertOk();

        $tautan = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user, &$tautan) {
            $tautan = $n->toMail($user)->actionUrl;

            return true;
        });

        $this->assertStringStartsWith('sidik://reset-password?token=', $tautan);
        parse_str((string) parse_url($tautan, PHP_URL_QUERY), $kueri);
        $this->assertSame(['token', 'email'], array_keys($kueri));
        $this->assertSame('teknisi+uji@sidik.test', $kueri['email']);

        $this->postJson('/api/reset-password', [
            'token' => $kueri['token'],
            'email' => $kueri['email'],
            'password' => 'sandi-baru-panjang-9',
            'password_confirmation' => 'sandi-baru-panjang-9',
        ])->assertOk();

        $this->assertTrue(Hash::check('sandi-baru-panjang-9', $user->refresh()->password));
    }
}
