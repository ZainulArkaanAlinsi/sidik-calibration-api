<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WorkbookMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Kerja bareng di Studio: akun biasa boleh ikut, sel tidak saling menimpa. */
class StudioBarengTest extends TestCase
{
    use RefreshDatabase;

    private Organization $lab;

    private WorkbookMaster $workbook;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lab = Organization::factory()->create();
        $this->workbook = WorkbookMaster::query()->create([
            'organization_id' => $this->lab->id, 'nama' => 'Master Uji', 'sumber' => WorkbookMaster::SUMBER_CSV,
            'sha256' => str_repeat('a', 64), 'ukuran' => 1, 'jumlah_lembar' => 1,
            'berkas_disk' => 'local', 'berkas_path' => 'uji.csv', 'aktif' => true,
        ]);
    }

    /** Login sungguhan lewat pintu Studio, supaya ability tokennya yang asli. */
    private function token(string $role, ?Organization $lab = null): array
    {
        $user = User::factory()->create([
            'organization_id' => ($lab ?? $this->lab)->id, 'role' => $role, 'password' => 'rahasia-uji-123',
        ]);
        $jawab = $this->withHeaders(['X-Klien' => 'sidik-studio', 'X-Versi-Klien' => '9.9.9'])
            ->postJson('/api/login', ['identifier' => $user->email, 'password' => 'rahasia-uji-123']);

        return [$user, $jawab];
    }

    private function sebagai(string $token): static
    {
        app('auth')->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}"]);
    }

    private function sinkron(string $token, array $badan)
    {
        return $this->sebagai($token)->postJson("/api/studio/workbook/{$this->workbook->id}/bareng", $badan);
    }

    #[DataProvider('peranBiasa')]
    public function test_akun_biasa_masuk_dan_ikut_tapi_tidak_dapat_hak_super_admin(string $role): void
    {
        [, $login] = $this->token($role);
        $token = $login->assertOk()->json('data.token');

        $izin = $this->sebagai($token)->getJson('/api/studio/me')->assertOk()->json('data.izin.boleh');
        $this->assertNotContains('workbook.impor', $izin);
        $this->sinkron($token, [])->assertOk();
        $this->sebagai($token)->postJson('/api/studio/workbook/impor')->assertForbidden();
        $this->sebagai($token)->deleteJson("/api/studio/workbook/{$this->workbook->id}/bareng", ['sampai' => 1])->assertForbidden();
        // Token Studio tetap mati di rute lab.
        $this->sebagai($token)->getJson('/api/calibrations')->assertForbidden();
    }

    public static function peranBiasa(): array
    {
        return ['admin' => [User::ROLE_ADMIN], 'teknisi' => [User::ROLE_TEKNISI]];
    }

    public function test_viewer_dan_lab_lain_ditolak(): void
    {
        [, $viewer] = $this->token(User::ROLE_VIEWER);
        $viewer->assertForbidden();

        [, $luar] = $this->token(User::ROLE_TEKNISI, Organization::factory()->create());
        $this->sinkron($luar->json('data.token'), [])->assertNotFound();
    }

    public function test_pengguna_yang_berhenti_sinkron_hilang_dari_daftar_hadir_dan_selnya_bebas(): void
    {
        [, $loginA] = $this->token(User::ROLE_TEKNISI);
        [, $loginB] = $this->token(User::ROLE_ADMIN);
        $a_ = $loginA->json('data.token');
        $b_ = $loginB->json('data.token');

        $this->sinkron($b_, ['aktif' => ['lembar' => 'DATA', 'sel' => 'B2']])->assertOk();
        $this->assertCount(2, $this->sinkron($a_, [])->json('data.hadir'));

        // B tidak sinkron lagi (tab ditutup): lewat batas hadir, selnya tidak terkunci untuk A.
        $this->travel(20)->seconds();
        $jawab = $this->sinkron($a_, [])->assertOk();
        $this->assertCount(1, $jawab->json('data.hadir'));
    }

    public function test_sel_sama_tidak_ditimpa_sel_beda_masuk_dua_duanya(): void
    {
        [$a, $loginA] = $this->token(User::ROLE_TEKNISI);
        [, $loginB] = $this->token(User::ROLE_ADMIN);
        $a_ = $loginA->json('data.token');
        $b_ = $loginB->json('data.token');

        $this->sinkron($a_, [
            'aktif' => ['lembar' => 'DATA', 'sel' => 'B2'],
            'ubah' => [['lembar' => 'DATA', 'sel' => 'B2', 'isi' => '10', 'dasar' => 0]],
        ])->assertOk()->assertJsonPath('data.bentrok', []);

        // B belum melihat perubahan A: B2 ditolak, B3 masuk.
        $jawab = $this->sinkron($b_, ['ubah' => [
            ['lembar' => 'DATA', 'sel' => 'B2', 'isi' => '99', 'dasar' => 0],
            ['lembar' => 'DATA', 'sel' => 'B3', 'isi' => '=B2*2', 'dasar' => 0],
        ]])->assertOk();

        $jawab->assertJsonPath('data.bentrok.0.sel', 'B2')->assertJsonPath('data.bentrok.0.isi', '10');
        $this->assertCount(1, $jawab->json('data.bentrok'));
        $this->assertSame(['10', '=B2*2'], array_column($jawab->json('data.sel'), 'isi'));
        $this->assertSame($a->id, $jawab->json('data.sel.0.oleh.id'));
        $this->assertCount(2, $jawab->json('data.hadir'));
        $this->assertNotSame($a->id, $jawab->json('data.saya'));

        // Sesudah melihat revisinya, B boleh mengubah B2.
        $this->sinkron($b_, ['ubah' => [
            ['lembar' => 'DATA', 'sel' => 'B2', 'isi' => '99', 'dasar' => $jawab->json('data.sel.0.rev')],
        ]])->assertJsonPath('data.bentrok', []);
        $this->assertSame(3, DB::table('studio_sel_draf')->count());
    }

    public function test_sesudah_versi_baru_sisa_draf_pindah_dan_versi_lama_menolak_tulisan(): void
    {
        [, $login] = $this->token(User::ROLE_SUPER_ADMIN);
        $token = $login->json('data.token');
        $tulis = fn (string $sel) => ['ubah' => [['lembar' => 'DATA', 'sel' => $sel, 'isi' => '1', 'dasar' => 0]]];
        $rev = $this->sinkron($token, $tulis('A1'))->json('data.rev');
        $this->sinkron($token, $tulis('A2'))->assertOk();

        $this->workbook->update(['aktif' => false]);
        $baru = WorkbookMaster::query()->create([
            ...$this->workbook->only(['organization_id', 'nama', 'sumber', 'ukuran', 'jumlah_lembar', 'berkas_disk', 'berkas_path', 'kunci_jenis']),
            'sha256' => str_repeat('b', 64), 'aktif' => true,
        ]);
        $this->workbook->update(['digantikan_oleh_id' => $baru->id]);

        $this->sinkron($token, $tulis('A3'))->assertStatus(409)->assertJsonPath('kode', 'versi_baru');
        $this->sebagai($token)->deleteJson("/api/studio/workbook/{$this->workbook->id}/bareng", ['sampai' => $rev, 'ke' => $baru->id])
            ->assertOk()->assertJsonPath('data.ditutup', 1)->assertJsonPath('data.dipindah', 1);
        $this->assertSame([$baru->id], DB::table('studio_sel_draf')->whereNull('selesai_pada')->pluck('workbook_master_id')->all());
    }

    public function test_super_admin_menutup_draf_tanpa_menghapus_jejak(): void
    {
        [, $login] = $this->token(User::ROLE_SUPER_ADMIN);
        $token = $login->json('data.token');
        $rev = $this->sinkron($token, ['ubah' => [['lembar' => 'DATA', 'sel' => 'A1', 'isi' => '1', 'dasar' => 0]]])->json('data.rev');

        $this->sebagai($token)->deleteJson("/api/studio/workbook/{$this->workbook->id}/bareng", ['sampai' => $rev])
            ->assertOk()->assertJsonPath('data.ditutup', 1);

        $this->assertSame([], $this->sinkron($token, [])->json('data.sel'));
        $this->assertSame(1, DB::table('studio_sel_draf')->count());
    }
}
