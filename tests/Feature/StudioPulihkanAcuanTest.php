<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\SimulasiAcuan;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\SumberAcuan;
use App\Support\JsonKanonik;
use App\Support\Simulasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * "Kembalikan ke setelan awal" (`POST /api/studio/data-acuan/paket/{kode}/pulihkan`),
 * diuji di organisasi bertanda SIMULASI; lab sungguhan jadi pembanding yang tak boleh bergeser.
 */
class StudioPulihkanAcuanTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const ALASAN = 'Uji ujung ke ujung alat di simulasi';

    private Organization $sim;

    private Organization $asli;

    private User $pemilik;

    private PaketAcuanVersi $v1;

    protected function setUp(): void
    {
        parent::setUp();
        SumberAcuan::lupakanCache();
        Simulasi::lupakan();

        $this->sim = Organization::factory()->create(['nama' => Simulasi::NAMA_ORGANISASI, 'settings' => [Simulasi::KUNCI_PENANDA => true]]);
        $this->asli = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->sim, User::ROLE_SUPER_ADMIN, 'pemilik@simulasi.invalid');

        foreach ([$this->sim, $this->asli] as $o) {
            $this->artisan('acuan:impor-awal', ['profil' => 'micrometer', '--organisasi' => $o->id])->assertSuccessful();
        }

        $this->v1 = $this->versi1($this->sim);
    }

    private function versi1(Organization $o): PaketAcuanVersi
    {
        return PaketAcuanVersi::query()->where('organization_id', $o->id)->where('nomor_versi', 1)->firstOrFail();
    }

    private function aktif(Organization $o): PaketAcuanVersi
    {
        return PaketAcuanVersi::query()->where('organization_id', $o->id)->where('status', PaketAcuanVersi::STATUS_AKTIF)->sole();
    }

    private function sha(PaketAcuanVersi $v): string
    {
        return JsonKanonik::sha256((string) $v->isi);
    }

    /** Sunting satu sel lewat jalur Studio penuh (draf -> sunting -> simulasi -> simpan langsung). */
    private function ubah(User $u, float $nilai): PaketAcuanVersi
    {
        $r = $this->studio($u, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])->assertCreated();
        $v = PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'));
        $this->studio($u, 'PUT', "/api/studio/data-acuan/versi/{$v->id}/sel", [
            'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um', 'nilai' => $nilai,
            'alasan' => self::ALASAN, 'base_isi_sha256' => $this->sha($v),
        ])->assertOk();
        $sim = $this->studio($u, 'POST', "/api/studio/data-acuan/versi/{$v->id}/simulasi")->assertCreated();
        $this->studio($u, 'POST', "/api/studio/data-acuan/versi/{$v->id}/simpan-langsung", [
            'simulasi_id' => $sim->json('data.id'), 'alasan' => self::ALASAN,
        ])->assertOk();

        return $v->fresh();
    }

    /** @param  array<string, mixed>  $badan */
    private function pulihkan(User $u, array $badan): TestResponse
    {
        return $this->studio($u, 'POST', '/api/studio/data-acuan/paket/micrometer/pulihkan', $badan);
    }

    public function test_pulihkan_awal_mengembalikan_isi_versi_1_lewat_versi_baru_dan_versi_lama_utuh(): void
    {
        $asliSebelum = $this->sha($this->aktif($this->asli));
        $v2 = $this->ubah($this->pemilik, 0.123);
        $this->assertNotSame($this->sha($this->v1), $this->sha($this->aktif($this->sim)));
        $shaV2 = $this->sha($v2);

        $r = $this->pulihkan($this->pemilik, ['target' => 'awal', 'alasan' => self::ALASAN])
            ->assertOk()
            ->assertJsonPath('data.status', 'aktif')
            ->assertJsonPath('data.jalur', 'pulihkan')
            ->assertJsonPath('data.sumber_versi_id', $this->v1->id)
            ->assertJsonPath('data.nomor', 3);

        $aktif = $this->aktif($this->sim);
        $this->assertSame($r->json('data.versi_id'), $aktif->id);
        $this->assertSame($this->sha($this->v1), $this->sha($aktif));
        $this->assertSame($this->sha($this->v1), $r->json('data.isi_sha256'));

        // Versi lama beku: v1 dan v2 isinya tidak berubah, v2 hanya pensiun.
        $this->assertSame(PaketAcuanVersi::STATUS_PENSIUN, $v2->fresh()->status);
        $this->assertSame($shaV2, $this->sha($v2->fresh()));
        $this->assertSame($this->sha($this->v1), $this->sha($this->v1->fresh()));

        // Log: asal pemulihan tercatat di `dibuat`, pelaku + alasan di `sahkan`.
        $dibuat = PaketAcuanLog::query()->where('paket_acuan_versi_id', $aktif->id)->where('aksi', PaketAcuanLog::AKSI_DIBUAT)->sole();
        $this->assertSame('pulihkan', $dibuat->rincian['jalur']);
        $this->assertSame($this->v1->id, $dibuat->rincian['sumber_versi_id']);
        $this->assertSame($this->pemilik->id, (int) $dibuat->user_id);
        $sahkan = PaketAcuanLog::query()->where('paket_acuan_versi_id', $aktif->id)->where('aksi', PaketAcuanLog::AKSI_SAHKAN)->sole();
        $this->assertStringContainsString(self::ALASAN, (string) $sahkan->alasan);
        $this->assertStringContainsString('Pulihkan ke', (string) $sahkan->alasan);

        // Lab sungguhan tidak bergeser.
        $this->assertSame($asliSebelum, $this->sha($this->aktif($this->asli)));
        $this->assertSame(1, PaketAcuanVersi::query()->where('organization_id', $this->asli->id)->count());
    }

    public function test_pulihkan_ke_versi_tertentu_dan_sudah_sama_ditolak(): void
    {
        $v2 = $this->ubah($this->pemilik, 0.123);
        $this->ubah($this->pemilik, 0.456);

        $this->pulihkan($this->pemilik, ['target' => $v2->id, 'alasan' => self::ALASAN])->assertOk()->assertJsonPath('data.sumber_versi_id', $v2->id);
        $this->assertSame($this->sha($v2), $this->sha($this->aktif($this->sim)));

        // Target = isi yang sedang berlaku -> tidak membuat versi baru.
        $jumlah = PaketAcuanVersi::query()->where('organization_id', $this->sim->id)->count();
        $this->pulihkan($this->pemilik, ['target' => $v2->id, 'alasan' => self::ALASAN])->assertStatus(422)->assertJsonPath('kode', 'sudah_sama');
        $this->assertSame($jumlah, PaketAcuanVersi::query()->where('organization_id', $this->sim->id)->count());
    }

    public function test_alasan_wajib_target_salah_dan_draf_terbuka_menghalangi(): void
    {
        $this->ubah($this->pemilik, 0.123);

        $this->pulihkan($this->pemilik, ['target' => 'awal'])->assertStatus(422)->assertJsonValidationErrors('alasan');
        $this->pulihkan($this->pemilik, ['target' => 'awal', 'alasan' => 'pendek'])->assertStatus(422)->assertJsonValidationErrors('alasan');
        $this->pulihkan($this->pemilik, ['alasan' => self::ALASAN])->assertStatus(422)->assertJsonValidationErrors('target');
        $this->pulihkan($this->pemilik, ['target' => 'kemarin', 'alasan' => self::ALASAN])->assertStatus(422)->assertJsonValidationErrors('target');
        $this->pulihkan($this->pemilik, ['target' => 999999, 'alasan' => self::ALASAN])->assertNotFound();
    }

    public function test_draf_terbuka_menghalangi_pemulihan(): void
    {
        $this->ubah($this->pemilik, 0.123);
        $sebelum = $this->sha($this->aktif($this->sim));

        $this->studio($this->pemilik, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])->assertCreated();
        $this->pulihkan($this->pemilik, ['target' => 'awal', 'alasan' => self::ALASAN])->assertStatus(409)->assertJsonPath('kode', 'draf_sudah_ada');
        $this->assertSame($sebelum, $this->sha($this->aktif($this->sim)));
    }

    public function test_sesi_gagal_atau_sertifikat_terbit_berubah_wajib_diakui_klien_tidak_otomatis(): void
    {
        $this->ubah($this->pemilik, 0.123);
        $sebelum = $this->sha($this->aktif($this->sim));

        // Simulasi pemulihan "menemukan" satu sesi gagal dihitung.
        SimulasiAcuan::saving(function (SimulasiAcuan $s): void {
            if (is_array($s->ringkasan)) {
                $s->ringkasan = [...$s->ringkasan, 'sesi_gagal' => 1];
            }
        });

        $this->pulihkan($this->pemilik, ['target' => 'awal', 'alasan' => self::ALASAN])
            ->assertStatus(422)
            ->assertJsonPath('kode', 'pengakuan_wajib')
            ->assertJsonPath('rincian.butir', [AlurVersiAcuan::AKUI_SESI_GAGAL])
            ->assertJsonPath('rincian.ringkasan.sesi_gagal', 1);

        // Ditolak tanpa jejak aktif baru, dan draf tidak yatim (pemulihan berikutnya tidak 409).
        $this->assertSame($sebelum, $this->sha($this->aktif($this->sim)));
        $this->assertSame(0, PaketAcuanVersi::query()->where('organization_id', $this->sim->id)->where('status', PaketAcuanVersi::STATUS_DRAF)->count());

        $this->pulihkan($this->pemilik, [
            'target' => 'awal', 'alasan' => self::ALASAN,
            'pengakuan' => [AlurVersiAcuan::AKUI_SESI_GAGAL => 'Sesi gagal sudah dibaca, sesi uji simulasi saja'],
        ])->assertOk()->assertJsonPath('data.sumber_versi_id', $this->v1->id);
        $this->assertSame($this->sha($this->v1), $this->sha($this->aktif($this->sim)));
    }

    public function test_target_versi_lab_lain_404_dan_admin_403_dan_lab_lain_tak_bisa_memulihkan(): void
    {
        $this->ubah($this->pemilik, 0.123);
        $sebelum = $this->sha($this->aktif($this->sim));
        $v1Asli = $this->versi1($this->asli);

        // Pemilik SIMULASI menunjuk versi lab sungguhan -> 404.
        $this->pulihkan($this->pemilik, ['target' => $v1Asli->id, 'alasan' => self::ALASAN])->assertNotFound();

        // Super admin lab lain: memulihkan di paketnya sendiri tidak menyentuh SIMULASI; id versi SIMULASI -> 404.
        $lain = $this->akunLab($this->asli, User::ROLE_SUPER_ADMIN, 'lain@sidik.test');
        $this->pulihkan($lain, ['target' => $this->v1->id, 'alasan' => self::ALASAN])->assertNotFound();

        $admin = $this->akunLab($this->sim, User::ROLE_ADMIN, 'admin@simulasi.invalid');
        $this->pulihkan($admin, ['target' => 'awal', 'alasan' => self::ALASAN])->assertForbidden();

        $this->assertSame($sebelum, $this->sha($this->aktif($this->sim)));
        $this->assertSame(1, PaketAcuanVersi::query()->where('organization_id', $this->asli->id)->count());
    }
}
