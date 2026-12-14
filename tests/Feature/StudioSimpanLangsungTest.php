<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\SumberAcuan;
use App\Support\JsonKanonik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Simpan langsung Data Acuan (keputusan pemilik 9 Des 2026): satu orang,
 * berlaku sekarang untuk sesi baru, setelah dampak (simulasi) ditinjau.
 * Kontrak: `docs/perintah-frontend-studio-standar-alat.md`.
 */
class StudioSimpanLangsungTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const ALASAN = 'Rekalibrasi standar, sertifikat baru';

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    private PaketAcuanVersi $v1;

    protected function setUp(): void
    {
        parent::setUp();
        SumberAcuan::lupakanCache();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');

        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer', '--organisasi' => $this->lab->id])->assertSuccessful();
        $this->v1 = PaketAcuanVersi::query()->where('organization_id', $this->lab->id)->where('nomor_versi', 1)->firstOrFail();
    }

    private function drafDisunting(float $nilai = 0.123): PaketAcuanVersi
    {
        $r = $this->studio($this->pemilik, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])->assertCreated();
        $v = PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'));

        return $this->sunting($v, $nilai);
    }

    private function sunting(PaketAcuanVersi $v, float $nilai): PaketAcuanVersi
    {
        $this->studio($this->pemilik, 'PUT', "/api/studio/data-acuan/versi/{$v->id}/sel", [
            'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um', 'nilai' => $nilai,
            'alasan' => self::ALASAN, 'base_isi_sha256' => JsonKanonik::sha256((string) $v->fresh()->isi),
        ])->assertOk();

        return $v->fresh();
    }

    private function simulasi(PaketAcuanVersi $v): TestResponse
    {
        return $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/simulasi")->assertCreated();
    }

    /** @param  array<string, mixed>  $ganti */
    private function simpan(PaketAcuanVersi $v, int $simulasiId, array $ganti = []): TestResponse
    {
        return $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/simpan-langsung", [
            'simulasi_id' => $simulasiId, 'alasan' => self::ALASAN, ...$ganti,
        ]);
    }

    public function test_simpan_langsung_aktif_hari_ini_tanpa_pengesah_kedua_dan_versi_lama_utuh(): void
    {
        $shaLama = JsonKanonik::sha256((string) $this->v1->isi);
        $v2 = $this->drafDisunting();
        $sim = $this->simulasi($v2);
        $this->assertNotNull($sim->json('data.id'));

        // Pembuat draf = penyunting = pengaju = pengesah: jalur dua orang akan menolak, jalur ini tidak.
        $this->simpan($v2, $sim->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.status', 'aktif')
            ->assertJsonPath('data.berlaku_mulai', now()->toDateString())
            ->assertJsonPath('data.jalur', AlurVersiAcuan::JALUR_SATU_ORANG);

        $v2->refresh();
        $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $v2->status);
        $this->assertSame($this->pemilik->id, (int) $v2->disahkan_oleh);

        // Versi lama beku: isi tak berubah, hanya dipensiunkan.
        $this->v1->refresh();
        $this->assertSame(PaketAcuanVersi::STATUS_PENSIUN, $this->v1->status);
        $this->assertSame($shaLama, JsonKanonik::sha256((string) $this->v1->isi));

        // Log: pelaku, alasan, simulasi, dan penanda jalur.
        $log = PaketAcuanLog::query()->where('paket_acuan_versi_id', $v2->id)->where('aksi', 'sahkan')->sole();
        $this->assertSame($this->pemilik->id, (int) $log->user_id);
        $this->assertSame(self::ALASAN, $log->alasan);
        $this->assertSame(AlurVersiAcuan::JALUR_SATU_ORANG, $log->rincian['jalur']);
        $this->assertSame($sim->json('data.id'), $log->rincian['simulasi_id']);
        $this->assertSame([$this->v1->id], $log->rincian['versi_dipensiunkan']);
        $ajukan = PaketAcuanLog::query()->where('paket_acuan_versi_id', $v2->id)->where('aksi', 'ajukan')->sole();
        $this->assertSame(AlurVersiAcuan::JALUR_SATU_ORANG, $ajukan->rincian['jalur']);

        // Simpan kedua di HARI YANG SAMA tetap jalan (penentu versi memilih nomor terbesar).
        $v3 = $this->drafDisunting(0.456);
        $sim3 = $this->simulasi($v3);
        $this->simpan($v3, $sim3->json('data.id'))->assertOk()->assertJsonPath('data.nomor', 3);
        $this->assertSame(1, PaketAcuanVersi::query()->where('paket_acuan_id', $v2->paket_acuan_id)->where('status', PaketAcuanVersi::STATUS_AKTIF)->count());
        $this->assertSame(PaketAcuanVersi::STATUS_PENSIUN, $v2->fresh()->status);
    }

    public function test_alasan_pendek_tetap_ditolak_dan_tak_ada_yang_aktif(): void
    {
        $v2 = $this->drafDisunting();
        $sim = $this->simulasi($v2);

        $this->simpan($v2, $sim->json('data.id'), ['alasan' => 'pendek'])->assertStatus(422);

        $this->assertSame(PaketAcuanVersi::STATUS_DRAF, $v2->fresh()->status);
        $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $this->v1->fresh()->status);
    }

    public function test_satu_super_admin_menyimpan_tanpa_simulasi_atau_dengan_id_simulasi_salah_langsung_aktif(): void
    {
        // Keputusan pemilik 15 Des 2026: simulasi/simulasi_id hanya info. Server menjalankan simulasi
        // sendiri bila belum ada, lalu mencatatnya di log.
        $v2 = $this->drafDisunting();

        $this->simpan($v2, 1)->assertOk()->assertJsonPath('data.status', 'aktif');
        $v2->refresh();
        $this->assertSame($this->pemilik->id, $v2->disahkan_oleh);
        $this->assertSame(PaketAcuanVersi::STATUS_PENSIUN, $this->v1->fresh()->status);
        $log = PaketAcuanLog::query()->where('paket_acuan_versi_id', $v2->id)->where('aksi', 'sahkan')->sole();
        $this->assertNotNull($log->rincian['simulasi_id']);
        $this->assertSame($v2->simulasi_terakhir_id, $log->rincian['simulasi_id']);
    }

    public function test_isi_berubah_sesudah_simulasi_tetap_aktif_dan_simulasi_dijalankan_ulang_sebagai_info(): void
    {
        $v2 = $this->drafDisunting();
        $sim = $this->simulasi($v2);
        $this->sunting($v2, 0.789);

        $this->simpan($v2, $sim->json('data.id'))->assertOk();
        $v2->refresh();
        $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $v2->status);
        $this->assertNotSame($sim->json('data.id'), $v2->simulasi_terakhir_id, 'simulasi baru dijalankan untuk isi terbaru');
    }

    public function test_hanya_draf_yang_boleh_disimpan_langsung(): void
    {
        $v2 = $this->drafDisunting();
        $sim = $this->simulasi($v2);
        $this->simpan($v2, $sim->json('data.id'))->assertOk();

        $this->simpan($v2, $sim->json('data.id'))->assertStatus(422)->assertJsonPath('kode', 'status_tidak_sesuai');
    }

    public function test_lab_lain_404_dan_admin_403(): void
    {
        $v2 = $this->drafDisunting();
        $sim = $this->simulasi($v2);

        $lain = $this->akunLab($this->labLain, User::ROLE_SUPER_ADMIN, 'lain@sidik.test');
        $this->studio($lain, 'POST', "/api/studio/data-acuan/versi/{$v2->id}/simulasi")->assertNotFound();
        $this->studio($lain, 'POST', "/api/studio/data-acuan/versi/{$v2->id}/simpan-langsung", ['simulasi_id' => $sim->json('data.id'), 'alasan' => self::ALASAN])->assertNotFound();

        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');
        $this->studio($admin, 'POST', "/api/studio/data-acuan/versi/{$v2->id}/simpan-langsung", ['simulasi_id' => $sim->json('data.id'), 'alasan' => self::ALASAN])->assertForbidden();
        $this->studio($admin, 'POST', "/api/studio/data-acuan/versi/{$v2->id}/simulasi")->assertForbidden();

        $this->assertSame(PaketAcuanVersi::STATUS_DRAF, $v2->fresh()->status);
    }
}
