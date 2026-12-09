<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\SumberAcuan;
use App\Support\JsonKanonik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio — alur versi Data Acuan (ajukan, simulasi, tolak, aktifkan) lewat
 * `/api/studio/data-acuan/versi/{id}/*` (9 Des 2026). Controller + `AlurVersiAcuan`
 * sama dengan rute lab, jadi aturannya harus identik; ini mengujinya dari pintu Studio.
 */
class StudioAcuanAlurApiTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const ALASAN = 'Rekalibrasi standar, sertifikat baru';

    private Organization $lab;

    private User $pemilik;

    private User $sa2;

    protected function setUp(): void
    {
        parent::setUp();
        SumberAcuan::lupakanCache();

        $this->lab = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
        $this->sa2 = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa2@sidik.test');

        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer', '--organisasi' => $this->lab->id])->assertSuccessful();
    }

    private function drafDisunting(User $oleh): PaketAcuanVersi
    {
        $r = $this->studio($oleh, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN]);
        $r->assertCreated();
        $v = PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'));

        $this->studio($oleh, 'PUT', "/api/studio/data-acuan/versi/{$v->id}/sel", [
            'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um',
            'nilai' => 0.123, 'alasan' => self::ALASAN, 'base_isi_sha256' => JsonKanonik::sha256((string) $v->fresh()->isi),
        ])->assertOk();

        return $v->fresh();
    }

    private function ajukan(User $oleh, PaketAcuanVersi $v): TestResponse
    {
        return $this->studio($oleh, 'POST', "/api/studio/data-acuan/versi/{$v->id}/ajukan", ['alasan' => self::ALASAN]);
    }

    private function simulasi(User $oleh, PaketAcuanVersi $v): TestResponse
    {
        return $this->studio($oleh, 'POST', "/api/studio/data-acuan/versi/{$v->id}/simulasi");
    }

    /** @param  array<string, string>  $pengakuan */
    private function aktifkan(User $oleh, PaketAcuanVersi $v, array $pengakuan = []): TestResponse
    {
        return $this->studio($oleh, 'POST', "/api/studio/data-acuan/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(),
            'password' => 'sandi-akun-studio-1',
            'pengakuan' => $pengakuan,
        ]);
    }

    /** @return array<string, string> pengakuan untuk semua butir wajib dari simulasi */
    private function pengakuanUntuk(TestResponse $sim): array
    {
        $isi = [];

        foreach ($sim->json('data.wajib_diakui') as $butir) {
            $isi[$butir] = 'Dampak sudah ditinjau dan diterima pemilik.';
        }

        return $isi;
    }

    public function test_token_studio_menjalankan_alur_penuh_dengan_dua_super_admin(): void
    {
        $v = $this->drafDisunting($this->sa2);

        $this->ajukan($this->sa2, $v)->assertOk()->assertJsonPath('data.status', 'diajukan');

        // Aktifkan tanpa simulasi → ditolak, kode sama dengan jalur lab.
        $this->aktifkan($this->pemilik, $v)->assertStatus(422)->assertJsonPath('kode', 'simulasi_belum_ada');

        $sim = $this->simulasi($this->pemilik, $v)->assertCreated();
        $this->assertSame('terbaru', $sim->json('data.status'));

        $this->aktifkan($this->pemilik, $v, $this->pengakuanUntuk($sim))
            ->assertOk()->assertJsonPath('data.status', 'aktif');

        $v->refresh();
        $this->assertSame($this->pemilik->id, $v->disahkan_oleh);
        $this->assertSame(
            ['dibuat', 'sunting', 'ajukan', 'simulasi', 'sahkan'],
            PaketAcuanLog::query()->where('paket_acuan_versi_id', $v->id)->orderBy('id')->pluck('aksi')->all(),
        );
    }

    public function test_pembuat_draf_tidak_bisa_mengesahkan_sendiri_kode_sama_dengan_jalur_lab(): void
    {
        $v = $this->drafDisunting($this->pemilik);
        $this->ajukan($this->pemilik, $v)->assertOk();
        $sim = $this->simulasi($this->pemilik, $v)->assertCreated();

        $studio = $this->aktifkan($this->pemilik, $v, $this->pengakuanUntuk($sim))
            ->assertStatus(422)->assertJsonPath('kode', 'pengesah_ikut_menyunting');

        $lab = $this->actingAs($this->pemilik)->postJson("/api/data-acuan/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(), 'password' => 'sandi-akun-studio-1',
            'pengakuan' => $this->pengakuanUntuk($sim),
        ])->assertStatus(422);

        $this->assertSame($lab->json('kode'), $studio->json('kode'));
        $this->assertSame($lab->json('message'), $studio->json('message'));
        $this->assertSame(PaketAcuanVersi::STATUS_DIAJUKAN, $v->fresh()->status);
    }

    public function test_sandi_salah_dan_pengakuan_wajib_berlaku_di_pintu_studio(): void
    {
        $v = $this->drafDisunting($this->sa2);
        $this->ajukan($this->sa2, $v)->assertOk();
        $this->simulasi($this->pemilik, $v)->assertCreated();

        $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(), 'password' => 'salah',
        ])->assertStatus(422)->assertJsonPath('kode', 'konfirmasi_sandi_salah');

        $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->subDay()->toDateString(), 'password' => 'sandi-akun-studio-1',
        ])->assertStatus(422);
    }

    public function test_tolak_lewat_studio_mencatat_log_dan_alasan(): void
    {
        $v = $this->drafDisunting($this->sa2);
        $this->ajukan($this->sa2, $v)->assertOk();

        $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/tolak", ['alasan' => 'singkat'])
            ->assertStatus(422);
        $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/tolak", ['alasan' => 'Nilai wringing belum ada sertifikatnya.'])
            ->assertOk();

        $log = PaketAcuanLog::query()->where('paket_acuan_versi_id', $v->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($this->pemilik->id, $log->user_id);
        $this->assertSame('Nilai wringing belum ada sertifikatnya.', $log->alasan);
        $this->assertSame(PaketAcuanVersi::STATUS_DIAJUKAN, $log->status_dari);
        $this->assertNotSame(PaketAcuanVersi::STATUS_DIAJUKAN, $v->fresh()->status);
    }

    public function test_bukan_super_admin_dan_lab_lain_ditolak_di_rute_studio(): void
    {
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');
        $v = $this->drafDisunting($this->pemilik);

        foreach (['ajukan', 'simulasi', 'tolak', 'aktifkan'] as $aksi) {
            $this->studio($admin, 'POST', "/api/studio/data-acuan/versi/{$v->id}/{$aksi}", ['alasan' => self::ALASAN])
                ->assertForbidden();
        }

        $this->assertSame(PaketAcuanVersi::STATUS_DRAF, $v->fresh()->status);

        // Lab lain → 404, bukan mengakui ada.
        $labLain = Organization::factory()->create();
        $asing = $this->akunLab($labLain, User::ROLE_SUPER_ADMIN, 'asing@sidik.test');
        $this->ajukan($asing, $v)->assertNotFound();
    }

    public function test_jalur_lab_tidak_berubah_token_studio_ditolak_dan_token_internal_ditolak_di_studio(): void
    {
        $v = $this->drafDisunting($this->sa2);

        $this->studio($this->sa2, 'POST', "/api/data-acuan/versi/{$v->id}/ajukan", ['alasan' => self::ALASAN])
            ->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');

        $this->actingAs($this->sa2)->postJson("/api/studio/data-acuan/versi/{$v->id}/ajukan", ['alasan' => self::ALASAN])
            ->assertForbidden();

        $this->assertSame(PaketAcuanVersi::STATUS_DRAF, $v->fresh()->status);
    }

    public function test_daftar_paket_membawa_jumlah_diajukan_dan_jumlah_draf(): void
    {
        $this->studio($this->pemilik, 'GET', '/api/data-acuan/paket')->assertOk()
            ->assertJsonFragment(['kode' => 'micrometer', 'jumlah_draf' => 0, 'jumlah_diajukan' => 0]);

        $v1 = $this->drafDisunting($this->sa2);
        $this->ajukan($this->sa2, $v1)->assertOk();
        $this->drafDisunting($this->sa2);

        $baris = collect($this->studio($this->pemilik, 'GET', '/api/data-acuan/paket')->assertOk()->json('data'));
        $mikro = $baris->firstWhere('kode', 'micrometer');
        $this->assertSame(1, $mikro['jumlah_diajukan']);
        $this->assertSame(1, $mikro['jumlah_draf']);
        $this->assertTrue($baris->every(fn (array $b): bool => array_key_exists('jumlah_diajukan', $b)), 'semua paket, termasuk yang belum diimpor, membawa jumlah_diajukan');

        // Detail paket tetap sama.
        $this->studio($this->pemilik, 'GET', '/api/data-acuan/paket/micrometer')->assertOk()
            ->assertJsonPath('data.jumlah_diajukan', 1);
    }
}
