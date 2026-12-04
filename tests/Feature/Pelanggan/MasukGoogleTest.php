<?php

namespace Tests\Feature\Pelanggan;

use App\Models\AuditLog;
use App\Models\UndanganPelanggan;
use App\Models\User;
use App\Services\Pelanggan\TokenPelanggan;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\JalurPelanggan;
use Tests\TestCase;

/**
 * `POST /api/pelanggan/v1/masuk/google` — "Masuk dengan Google" lewat Firebase
 * Auth (keputusan pemilik 4 Des 2026). Google TIDAK pernah dihubungi: kunci
 * publik securetoken dipalsukan lewat `Http::fake` dengan pasangan RSA yang
 * dibangkitkan per kelas test.
 */
class MasukGoogleTest extends TestCase
{
    use JalurPelanggan, RefreshDatabase;

    private const PROJECT = 'sidik-kalibrasi-tes';

    private const URL_KUNCI = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    private const KID = 'kunci-tes-1';

    /** @var array{privat: string, sertifikat: string}|null */
    private static ?array $rsa = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanJalurPelanggan();

        config([
            'services.firebase_auth.project_id' => self::PROJECT,
            'services.firebase_auth.url_kunci' => self::URL_KUNCI,
            'services.firebase_auth.toleransi_detik' => 60,
        ]);
        Cache::flush();

        $rsa = self::rsa();
        // Lewat closure supaya satu test bisa membuat Google "gagal": stub
        // `Http::fake` kedua tidak menimpa yang pertama.
        Http::fake([
            self::URL_KUNCI => fn () => $this->googleGagal
                ? Http::response('galat', 500)
                : Http::response(
                    [self::KID => $rsa['sertifikat']],
                    200,
                    ['Cache-Control' => 'public, max-age=3600, must-revalidate, no-transform'],
                ),
        ]);
    }

    private bool $googleGagal = false;

    /** @return array{privat: string, sertifikat: string} */
    private static function rsa(): array
    {
        if (self::$rsa !== null) {
            return self::$rsa;
        }

        $opsi = self::opsiOpenssl();
        $kunci = openssl_pkey_new($opsi);
        openssl_pkey_export($kunci, $privat, null, $opsi);
        $csr = openssl_csr_new(['commonName' => 'securetoken.tes'], $kunci, $opsi);
        $x509 = openssl_csr_sign($csr, null, $kunci, 1, $opsi);
        openssl_x509_export($x509, $sertifikat);

        return self::$rsa = ['privat' => $privat, 'sertifikat' => $sertifikat];
    }

    /**
     * PHP Windows (Laragon) tidak membawa `openssl.cnf` di lokasi bawaannya,
     * jadi `openssl_pkey_new()` gagal tanpa `config`. Berkas minimal ditulis ke
     * direktori temp supaya test sama di Windows dan CI Linux.
     *
     * @return array<string, mixed>
     */
    private static function opsiOpenssl(): array
    {
        $cnf = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sidik-tes-openssl.cnf';

        if (! is_file($cnf)) {
            file_put_contents($cnf, '[ req ]
distinguished_name = req_dn
[ req_dn ]
');
        }

        return [
            'config' => $cnf,
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'digest_alg' => 'sha256',
        ];
    }

    /** @param array<string, mixed> $ganti */
    private function token(array $ganti = [], ?string $kunciPrivat = null, string $kid = self::KID): string
    {
        $sekarang = now()->getTimestamp();

        $klaim = array_merge([
            'iss' => 'https://securetoken.google.com/'.self::PROJECT,
            'aud' => self::PROJECT,
            'auth_time' => $sekarang - 10,
            'user_id' => 'uid-google-budi',
            'sub' => 'uid-google-budi',
            'iat' => $sekarang - 10,
            'exp' => $sekarang + 3600,
            'email' => 'budi@pelanggan.test',
            'email_verified' => true,
            'firebase' => [
                'identities' => ['google.com' => ['1234567890'], 'email' => ['budi@pelanggan.test']],
                'sign_in_provider' => 'google.com',
            ],
        ], $ganti);

        return JWT::encode($klaim, $kunciPrivat ?? self::rsa()['privat'], 'RS256', $kid);
    }

    private function masukGoogle(string $idToken): TestResponse
    {
        return $this->postJson('/api/pelanggan/v1/masuk/google', [
            'id_token' => $idToken,
            'nama_perangkat' => 'Pixel 8a Budi',
        ]);
    }

    private function anggotaBudi(): User
    {
        $user = $this->anggota();
        $user->forceFill(['email' => 'budi@pelanggan.test'])->save();

        return $user->refresh();
    }

    public function test_token_sah_memberi_token_sanctum_dan_mengikat_uid(): void
    {
        $user = $this->anggotaBudi();

        $balasan = $this->masukGoogle($this->token())
            ->assertOk()
            ->assertJsonPath('data.kemampuan', TokenPelanggan::ABILITY_PENUH)
            ->assertJsonStructure(['data' => ['token', 'kedaluwarsa_pada', 'kemampuan', 'user' => ['keanggotaan']]]);

        $token = PersonalAccessToken::findToken(explode('|', (string) $balasan->json('data.token'), 2)[1]);
        $this->assertNotNull($token);
        $this->assertSame($user->id, (int) $token->tokenable_id);
        $this->assertSame(['pelanggan'], $token->abilities);
        $this->assertSame('Pixel 8a Budi', $token->name);
        $this->assertSame('uid-google-budi', $user->refresh()->firebase_uid);

        // Pengikatan tercatat lewat `Diaudit`; token dan email tidak ikut.
        $audit = AuditLog::query()
            ->where('entity_type', 'users')
            ->where('entity_id', $user->id)
            ->where('action', AuditLog::ACTION_DIUBAH)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('uid-google-budi', $audit->new_data['firebase_uid'] ?? null);
        $this->assertStringNotContainsString('budi@pelanggan.test', json_encode($audit->new_data));

        // Masuk kedua dengan uid yang sama tetap lolos.
        $this->masukGoogle($this->token())->assertOk();
    }

    public function test_respons_sama_bentuknya_dengan_masuk_email(): void
    {
        $user = $this->anggotaBudi();

        $google = $this->masukGoogle($this->token())->assertOk()->json('data');
        $email = $this->postJson('/api/pelanggan/v1/auth/masuk', [
            'email' => (string) $user->email,
            'sandi' => $this->sandiBenar,
            'nama_perangkat' => 'Pixel 8a Budi',
        ])->assertOk()->json('data');

        $this->assertSame(array_keys($email), array_keys($google));
        $this->assertSame($email['kemampuan'], $google['kemampuan']);
        $this->assertSame($email['user'], $google['user']);
        $this->assertNotSame($email['token'], $google['token']);
    }

    public function test_email_dicocokkan_tanpa_peduli_huruf_besar(): void
    {
        $this->anggotaBudi();

        $this->masukGoogle($this->token(['email' => 'Budi@Pelanggan.TEST']))->assertOk();
    }

    public function test_aud_salah_ditolak(): void
    {
        $this->anggotaBudi();

        $this->masukGoogle($this->token(['aud' => 'project-lain']))
            ->assertStatus(401)
            ->assertJsonPath('kode', 'token_google_tidak_sah');
    }

    public function test_iss_salah_ditolak(): void
    {
        $this->anggotaBudi();

        $this->masukGoogle($this->token(['iss' => 'https://securetoken.google.com/project-lain']))
            ->assertStatus(401)
            ->assertJsonPath('kode', 'token_google_tidak_sah');
    }

    public function test_token_kedaluwarsa_ditolak(): void
    {
        $this->anggotaBudi();
        $lalu = now()->getTimestamp() - 7200;

        $this->masukGoogle($this->token(['iat' => $lalu, 'auth_time' => $lalu, 'exp' => $lalu + 3600]))
            ->assertStatus(401)
            ->assertJsonPath('kode', 'token_google_tidak_sah');
    }

    public function test_iat_atau_auth_time_di_masa_depan_ditolak(): void
    {
        $this->anggotaBudi();
        $nanti = now()->getTimestamp() + 600;

        $this->masukGoogle($this->token(['auth_time' => $nanti]))->assertStatus(401);
        $this->masukGoogle($this->token(['iat' => $nanti]))->assertStatus(401);
    }

    public function test_tanda_tangan_kunci_lain_ditolak(): void
    {
        $this->anggotaBudi();
        $opsi = self::opsiOpenssl();
        $lain = openssl_pkey_new($opsi);
        openssl_pkey_export($lain, $privatLain, null, $opsi);

        $this->masukGoogle($this->token([], $privatLain))
            ->assertStatus(401)
            ->assertJsonPath('kode', 'token_google_tidak_sah');
        $this->masukGoogle($this->token([], null, 'kid-tidak-dikenal'))->assertStatus(401);
        $this->masukGoogle('bukan.jwt.sama-sekali')->assertStatus(401);
    }

    public function test_sub_kosong_ditolak(): void
    {
        $this->anggotaBudi();

        $this->masukGoogle($this->token(['sub' => '']))->assertStatus(401);
    }

    public function test_email_belum_terverifikasi_ditolak(): void
    {
        $user = $this->anggotaBudi();

        $this->masukGoogle($this->token(['email_verified' => false]))
            ->assertStatus(403)
            ->assertJsonPath('kode', 'email_google_belum_terverifikasi');

        $this->assertNull($user->refresh()->firebase_uid);
    }

    public function test_penyedia_bukan_google_ditolak(): void
    {
        $this->anggotaBudi();

        $this->masukGoogle($this->token(['firebase' => ['sign_in_provider' => 'password']]))
            ->assertStatus(401)
            ->assertJsonPath('kode', 'token_google_tidak_sah');
    }

    public function test_email_tidak_terdaftar_403_tanpa_membuat_akun(): void
    {
        $jumlah = User::query()->count();

        $this->masukGoogle($this->token(['email' => 'orang.asing@contoh.test']))
            ->assertStatus(403)
            ->assertJsonPath('kode', 'akun_belum_terdaftar')
            ->assertJsonPath('data.ada_undangan', false);

        $this->assertSame($jumlah, User::query()->count());
    }

    public function test_undangan_tertunda_tidak_ditukar_otomatis_tapi_ditandai(): void
    {
        $perusahaan = $this->perusahaan();
        $admin = $this->adminLab();
        UndanganPelanggan::query()->forceCreate([
            'organization_id' => $perusahaan->organization_id,
            'customer_id' => $perusahaan->id,
            'email' => 'calon@pelanggan.test',
            'kode_hash' => bcrypt('KODE1234'),
            'peran' => 'staf',
            'dibuat_oleh' => $admin->id,
            'kedaluwarsa_pada' => now()->addDays(3),
        ]);
        $jumlah = User::query()->count();

        $this->masukGoogle($this->token(['email' => 'calon@pelanggan.test']))
            ->assertStatus(403)
            ->assertJsonPath('kode', 'akun_belum_terdaftar')
            ->assertJsonPath('data.ada_undangan', true);

        $this->assertSame($jumlah, User::query()->count());
    }

    public function test_akun_nonaktif_ditolak(): void
    {
        $this->pelanggan(User::STATUS_NONAKTIF, ['email' => 'budi@pelanggan.test']);

        $this->masukGoogle($this->token())
            ->assertStatus(403)
            ->assertJsonPath('kode', 'akun_nonaktif');
    }

    public function test_akun_internal_ditolak_di_pintu_pelanggan(): void
    {
        $admin = $this->adminLab();
        $admin->forceFill(['email' => 'budi@pelanggan.test'])->save();

        $this->masukGoogle($this->token())
            ->assertStatus(403)
            ->assertJsonPath('kode', 'bukan_akun_pelanggan');
    }

    public function test_uid_sudah_terikat_ke_akun_lain_ditolak(): void
    {
        $lain = $this->pelanggan(User::STATUS_AKTIF, ['email' => 'lain@pelanggan.test']);
        $lain->forceFill(['firebase_uid' => 'uid-google-budi'])->save();
        $budi = $this->anggotaBudi();

        $this->masukGoogle($this->token())
            ->assertStatus(409)
            ->assertJsonPath('kode', 'akun_google_bentrok');

        $this->assertNull($budi->refresh()->firebase_uid);
    }

    public function test_akun_sudah_terikat_ke_uid_lain_ditolak(): void
    {
        $budi = $this->anggotaBudi();
        $budi->forceFill(['firebase_uid' => 'uid-google-lama'])->save();

        $this->masukGoogle($this->token())
            ->assertStatus(409)
            ->assertJsonPath('kode', 'akun_google_bentrok');

        $this->assertSame('uid-google-lama', $budi->refresh()->firebase_uid);
    }

    public function test_kunci_publik_di_cache_sesuai_max_age(): void
    {
        $this->anggotaBudi();

        $this->masukGoogle($this->token())->assertOk();
        $this->masukGoogle($this->token())->assertOk();

        Http::assertSentCount(1);
    }

    public function test_google_tidak_bisa_dihubungi_503(): void
    {
        $this->googleGagal = true;
        $this->anggotaBudi();

        $this->masukGoogle($this->token())
            ->assertStatus(503)
            ->assertJsonPath('kode', 'masuk_google_tidak_tersedia');
    }

    public function test_project_kosong_503(): void
    {
        config(['services.firebase_auth.project_id' => '']);

        $this->masukGoogle($this->token())
            ->assertStatus(503)
            ->assertJsonPath('kode', 'masuk_google_tidak_tersedia');
    }

    public function test_ikut_saklar_fitur_pelanggan(): void
    {
        config(['pelanggan.fitur' => false]);

        $this->masukGoogle($this->token())->assertStatus(503);
    }

    public function test_id_token_wajib(): void
    {
        $this->postJson('/api/pelanggan/v1/masuk/google', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('id_token');
    }
}
