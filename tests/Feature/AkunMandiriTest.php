<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerMember;
use App\Models\DeviceToken;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\AkunBaruMenunggu;
use App\Services\Push\PengirimPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\JalurPelanggan;
use Tests\TestCase;

/**
 * Akun mandiri (keputusan pemilik 5 Des 2026): `POST /api/daftar` (lab), login akun
 * pending, `GET|POST /api/akun-menunggu…` (admin & super admin), kabar ke penyetuju.
 * Kontrak: docs/perintah-frontend-akun-mandiri.md. Sisi Google pelanggan di
 * `MasukGoogleTest`; "akun pending tidak melihat data" di `PintuDaftarMandiriTertutupTest`.
 */
class AkunMandiriTest extends TestCase
{
    use JalurPelanggan, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanJalurPelanggan();
    }

    /** @param array<string, mixed> $ganti */
    private function daftar(array $ganti = [])
    {
        $this->permintaanBaru();

        return $this->postJson('/api/daftar', array_merge([
            'name' => 'Calon Teknisi',
            'email' => 'Calon@Lab.test',
            'password' => 'sandi-uji-panjang-1',
            'password_confirmation' => 'sandi-uji-panjang-1',
            'employee_id' => 'SDK-5501',
            'departemen' => 'Kalibrasi Suhu',
        ], $ganti));
    }

    private function adminDanSuper(): array
    {
        return [$this->adminLab(), $this->adminLab(User::ROLE_SUPER_ADMIN)];
    }

    // --- POST /daftar ------------------------------------------------------------

    public function test_daftar_lab_201_akun_pending_teknisi_dan_tidak_bisa_masuk(): void
    {
        Notification::fake();
        [$admin, $super] = $this->adminDanSuper();
        $teknisiLain = $this->adminLab(User::ROLE_TEKNISI);

        $this->daftar()
            ->assertCreated()
            ->assertJsonPath('status', 'menunggu_persetujuan')
            ->assertJsonMissingPath('token');

        $akun = User::query()->where('email', 'calon@lab.test')->sole();
        $this->assertSame(User::ROLE_TEKNISI, $akun->role);
        $this->assertSame(User::STATUS_PENDING, $akun->status);
        $this->assertSame('Kalibrasi Suhu', $akun->department);
        $this->assertSame((int) Organization::query()->min('id'), (int) $akun->organization_id);

        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'users',
            'entity_id' => $akun->id,
            'action' => AuditLog::ACTION_AKUN_DIDAFTARKAN,
        ]);
        Notification::assertSentTo([$admin, $super], AkunBaruMenunggu::class);
        Notification::assertNotSentTo($teknisiLain, AkunBaruMenunggu::class);

        // Login akun pending: 403 dengan kode stabil, tanpa token.
        $this->permintaanBaru();
        $this->postJson('/api/login', ['identifier' => 'calon@lab.test', 'password' => 'sandi-uji-panjang-1'])
            ->assertForbidden()
            ->assertJsonPath('kode', 'akun_menunggu_persetujuan')
            ->assertJsonMissingPath('data.token');
    }

    public function test_daftar_email_atau_id_pegawai_terdaftar_jawabannya_sama_tanpa_akun_kedua(): void
    {
        $this->daftar()->assertCreated();
        $jumlah = User::query()->count();

        $a = $this->daftar(['email' => 'calon@lab.test', 'employee_id' => null])->assertCreated()->json();
        $b = $this->daftar(['email' => 'lain@lab.test', 'employee_id' => 'SDK-5501'])->assertCreated()->json();

        $this->assertSame($a, $b);
        $this->assertSame($jumlah, User::query()->count());
    }

    public function test_daftar_validasi_dan_throttle_5_per_jam(): void
    {
        $this->daftar(['password_confirmation' => 'beda'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->daftar(['email' => 'bukan-email'])->assertStatus(422)->assertJsonValidationErrors('email');

        for ($i = 0; $i < 3; $i++) {
            $this->daftar(['email' => "orang{$i}@lab.test", 'employee_id' => null])->assertCreated();
        }

        $this->daftar(['email' => 'keenam@lab.test', 'employee_id' => null])
            ->assertStatus(429)
            ->assertJsonPath('kode', 'terlalu_sering');
        $this->assertDatabaseMissing('users', ['email' => 'keenam@lab.test']);
    }

    /** Push gagal (FCM mati, token rusak) TIDAK menggagalkan pendaftaran. */
    public function test_push_gagal_tidak_menggagalkan_pendaftaran(): void
    {
        $admin = $this->adminLab();
        DeviceToken::create([
            'user_id' => $admin->id,
            'token' => 'token-admin',
            'platform' => 'android',
            'aplikasi' => DeviceToken::aplikasiUntuk($admin),
        ]);
        $this->app->instance(PengirimPush::class, new class implements PengirimPush
        {
            public function kirim(DeviceToken $perangkat, string $judul, string $isi, array $data = []): bool
            {
                throw new \RuntimeException('FCM mati');
            }

            public function tokenMati(): bool
            {
                return false;
            }
        });

        $this->daftar()->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'calon@lab.test', 'status' => User::STATUS_PENDING]);
        $this->assertDatabaseHas('audit_logs', ['action' => AuditLog::ACTION_AKUN_DIDAFTARKAN]);
    }

    // --- /akun-menunggu ----------------------------------------------------------

    public function test_daftar_akun_menunggu_terbaru_dulu_cari_saring_paginasi(): void
    {
        $admin = $this->adminLab();
        $lab = $this->adminLab(User::ROLE_TEKNISI);
        $lab->forceFill(['status' => User::STATUS_PENDING, 'name' => 'Teknisi Baru', 'created_at' => now()->subDay()])->save();
        $pel = $this->pelanggan(User::STATUS_PENDING, ['name' => 'Pelanggan Baru', 'email' => 'pel.baru@contoh.test']);
        $this->pelanggan(User::STATUS_AKTIF, ['name' => 'Sudah Aktif']);

        $this->permintaanBaru();
        $semua = $this->withHeaders($this->bearerInternal($admin))->getJson('/api/akun-menunggu')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->json('data');
        $this->assertSame([$pel->id, $lab->id], array_column($semua, 'id'));
        $this->assertSame(['pelanggan', 'lab'], array_column($semua, 'jenis'));

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($admin))->getJson('/api/akun-menunggu?jenis=lab')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $lab->id);

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($admin))->getJson('/api/akun-menunggu?q=pel.baru')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $pel->id);

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($admin))->getJson('/api/akun-menunggu?per_page=1')
            ->assertOk()->assertJsonPath('meta.last_page', 2)->assertJsonCount(1, 'data');
    }

    public function test_setujui_pelanggan_wajib_perusahaan_lalu_jadi_anggota_dan_tercatat(): void
    {
        $super = $this->adminLab(User::ROLE_SUPER_ADMIN);
        $pel = $this->pelanggan(User::STATUS_PENDING);
        $pt = $this->perusahaan('PT Tujuan');
        $ptLabLain = Customer::factory()->create(['organization_id' => Organization::factory()->create()->id]);

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($super))
            ->postJson("/api/akun-menunggu/{$pel->id}/setujui", [])
            ->assertStatus(422)->assertJsonValidationErrors('customer_id');

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($super))
            ->postJson("/api/akun-menunggu/{$pel->id}/setujui", ['customer_id' => $ptLabLain->id])
            ->assertStatus(422)->assertJsonValidationErrors('customer_id');
        $this->assertSame(User::STATUS_PENDING, $pel->refresh()->status);

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($super))
            ->postJson("/api/akun-menunggu/{$pel->id}/setujui", ['customer_id' => $pt->id, 'role' => User::ROLE_ADMIN])
            ->assertOk()
            ->assertJsonPath('data.status', User::STATUS_AKTIF)
            ->assertJsonPath('data.role', User::ROLE_PELANGGAN);

        $this->assertSame(User::ROLE_PELANGGAN, $pel->refresh()->role);
        $this->assertDatabaseHas('customer_members', [
            'user_id' => $pel->id,
            'customer_id' => $pt->id,
            'status' => CustomerMember::STATUS_AKTIF,
        ]);
        $audit = AuditLog::query()->where('action', AuditLog::ACTION_AKUN_DISETUJUI)->sole();
        $this->assertSame($super->id, $audit->changed_by);
        $this->assertSame($pt->id, $audit->new_data['customer_id']);
        $this->assertSame(User::ROLE_SUPER_ADMIN, $audit->new_data['peran_pelaku']);

        // Sudah diputus: tidak bisa diputus ulang.
        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($super))
            ->postJson("/api/akun-menunggu/{$pel->id}/tolak")
            ->assertNotFound();
    }

    public function test_setujui_lab_wajib_peran_akun_baru_lalu_bisa_masuk(): void
    {
        $admin = $this->adminLab();
        $this->daftar()->assertCreated();
        $akun = User::query()->where('email', 'calon@lab.test')->sole();

        foreach ([[], ['role' => User::ROLE_VIEWER], ['role' => User::ROLE_SUPER_ADMIN], ['role' => User::ROLE_PELANGGAN]] as $body) {
            $this->permintaanBaru();
            $this->withHeaders($this->bearerInternal($admin))
                ->postJson("/api/akun-menunggu/{$akun->id}/setujui", $body)
                ->assertStatus(422)->assertJsonValidationErrors('role');
        }

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($admin))
            ->postJson("/api/akun-menunggu/{$akun->id}/setujui", ['role' => User::ROLE_ADMIN])
            ->assertOk()
            ->assertJsonPath('data.role', User::ROLE_ADMIN);

        $this->permintaanBaru();
        $this->postJson('/api/login', ['identifier' => 'SDK-5501', 'password' => 'sandi-uji-panjang-1'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_tolak_menonaktifkan_mencabut_token_dan_mencatat_alasan(): void
    {
        $admin = $this->adminLab();
        $pel = $this->pelanggan(User::STATUS_PENDING);
        $pel->createToken('lama', ['pelanggan:menunggu']);

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($admin))
            ->postJson("/api/akun-menunggu/{$pel->id}/tolak", ['alasan' => 'Bukan pelanggan kami'])
            ->assertOk()
            ->assertJsonPath('data.status', User::STATUS_NONAKTIF);

        $this->assertSame(0, $pel->tokens()->count());
        $audit = AuditLog::query()->where('action', AuditLog::ACTION_AKUN_DITOLAK)->sole();
        $this->assertSame($admin->id, $audit->changed_by);
        $this->assertSame('Bukan pelanggan kami', $audit->new_data['alasan']);

        // Alasan boleh kosong.
        $lain = $this->pelanggan(User::STATUS_PENDING);
        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($admin))
            ->postJson("/api/akun-menunggu/{$lain->id}/tolak")
            ->assertOk();
    }

    public function test_hanya_admin_dan_super_admin_organisasi_sendiri(): void
    {
        $pel = $this->pelanggan(User::STATUS_PENDING);
        $aktif = $this->pelanggan();

        foreach ([User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $orang = $this->adminLab($peran);
            $this->permintaanBaru();
            $this->withHeaders($this->bearerInternal($orang))->getJson('/api/akun-menunggu')->assertForbidden();
            $this->permintaanBaru();
            $this->withHeaders($this->bearerInternal($orang))
                ->postJson("/api/akun-menunggu/{$pel->id}/tolak")->assertForbidden();
        }

        // Token aplikasi pelanggan tidak masuk.
        $this->permintaanBaru();
        $this->withHeaders($this->bearer($this->anggota()))->getJson('/api/akun-menunggu')->assertForbidden();

        // Admin lab lain: akun organisasi lain = 404, dan tidak terlihat di daftar.
        $labLain = Organization::factory()->create();
        $adminLain = User::factory()->create([
            'organization_id' => $labLain->id,
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_AKTIF,
        ]);
        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($adminLain))
            ->postJson("/api/akun-menunggu/{$pel->id}/tolak")->assertNotFound();
        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($adminLain))->getJson('/api/akun-menunggu')
            ->assertOk()->assertJsonPath('meta.total', 0);

        // Akun yang tidak menunggu = 404.
        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($this->adminLab()))
            ->postJson("/api/akun-menunggu/{$aktif->id}/setujui", ['customer_id' => $this->perusahaan()->id])
            ->assertNotFound();
        $this->assertSame(User::STATUS_PENDING, $pel->refresh()->status);
    }

    /** Kontrak aplikasi Lab PR #272 (butir 1): `tujuan` = `akun_menunggu` di push DAN database. */
    public function test_kabar_akun_baru_membawa_tujuan_akun_menunggu(): void
    {
        $admin = $this->adminLab();
        $this->daftar()->assertCreated();

        $baris = $admin->notifications()->sole();
        $this->assertSame('akun_menunggu', $baris->data['tujuan']);
        $this->assertSame('akun_menunggu', $baris->data['kategori']);

        $akun = User::query()->where('email', 'calon@lab.test')->sole();
        $push = AkunBaruMenunggu::dari($akun)->toPush($admin);
        $this->assertSame('akun_menunggu', $push['data']['tujuan']);
    }

    /** Kontrak aplikasi Lab PR #272 (butir 2): kunci item `GET /akun-menunggu`. */
    public function test_item_akun_menunggu_memakai_kunci_kontrak_aplikasi(): void
    {
        $admin = $this->adminLab();
        $this->daftar()->assertCreated();
        $this->pelanggan(User::STATUS_PENDING, ['email' => 'pel@contoh.test', 'employee_id' => null, 'department' => null]);

        $this->permintaanBaru();
        $data = $this->withHeaders($this->bearerInternal($admin))
            ->getJson('/api/akun-menunggu?q=calon')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Calon Teknisi')
            ->assertJsonPath('data.0.email', 'calon@lab.test')
            ->assertJsonPath('data.0.jenis', 'lab')
            ->assertJsonPath('data.0.employee_id', 'SDK-5501')
            ->assertJsonPath('data.0.departemen', 'Kalibrasi Suhu')
            ->json('data.0');
        foreach (['id', 'name', 'email', 'jenis', 'employee_id', 'departemen', 'created_at'] as $kunci) {
            $this->assertArrayHasKey($kunci, $data);
        }
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $data['created_at']);

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($admin))
            ->getJson('/api/akun-menunggu?q=pel@contoh')
            ->assertOk()
            ->assertJsonPath('data.0.jenis', 'pelanggan')
            ->assertJsonPath('data.0.employee_id', null)
            ->assertJsonPath('data.0.departemen', null);
    }
}
