<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Ocr\Formulir\SumberFormulir;
use App\Services\Ocr\Formulir\ValidatorFormulir;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio Formulir (11 Des 2026): revisi lembar kerja asli sebagai versi di tabel versi acuan.
 * Formulir uji: ph_meter (SIDIK-FM-CAL-0509_Rev.4, berkas `ph_meter-0509`).
 */
class StudioFormulirTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const DASAR = 'ph_meter-0509';

    private const ALASAN = 'Revisi kertas, geometri disesuaikan';

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    private User $teknisi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
        $this->teknisi = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
    }

    private function semai(?Organization $org = null): void
    {
        $this->artisan('formulir:impor-awal', ['--organisasi' => ($org ?? $this->lab)->id])->assertSuccessful();
        app(SumberFormulir::class)->lupakan();
    }

    /** @return array<string, mixed> */
    private function templateAsli(array $query = [], ?User $oleh = null): array
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($oleh ?? $this->teknisi)
            ->getJson('/api/worksheet-templates/ph_meter?'.http_build_query(['kertas' => 'asli', ...$query]))
            ->assertOk()->json('data');
    }

    private function buatDraf(string $dasar = self::DASAR): PaketAcuanVersi
    {
        $r = $this->studio($this->pemilik, 'POST', "/api/studio/formulir/{$dasar}/draf", ['alasan' => self::ALASAN])->assertCreated();

        return PaketAcuanVersi::query()->findOrFail($r->json('data.id'));
    }

    private function sunting(PaketAcuanVersi $v, string $jalur, mixed $nilai, string $aksi = 'ubah'): TestResponse
    {
        return $this->studio($this->pemilik, 'PUT', "/api/studio/formulir/versi/{$v->id}/jalur", [
            'jalur' => $jalur, 'aksi' => $aksi, 'nilai' => $nilai, 'alasan' => self::ALASAN,
            'base_isi_sha256' => hash('sha256', (string) $v->fresh()->isi),
        ]);
    }

    /** Draf → simulasi → aktif hari ini. */
    private function aktifkan(PaketAcuanVersi $v, array $pengakuan = []): TestResponse
    {
        $sim = $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/simulasi")->assertCreated();

        return $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(), 'simulasi_id' => $sim->json('data.id'), 'alasan' => self::ALASAN, 'pengakuan' => $pengakuan,
        ]);
    }

    // ─── penyemaian ──────────────────────────────────────────────────────────

    public function test_semai_membuat_satu_paket_aktif_per_peta_dan_idempoten(): void
    {
        $jumlahBerkas = count(glob(database_path('ocr-templates/asli/*.peta.json')));
        $this->assertGreaterThan(50, $jumlahBerkas);

        $this->semai();
        $this->semai();

        $this->assertSame($jumlahBerkas, PaketAcuan::query()->where('organization_id', $this->lab->id)->where('kode_profil', 'like', 'formulir.%')->count());
        $this->assertSame($jumlahBerkas, PaketAcuanVersi::query()->where('organization_id', $this->lab->id)->where('jenis', 'bentuk')->count());
        $this->assertSame(0, PaketAcuanVersi::query()->where('organization_id', $this->labLain->id)->count());
        $this->assertSame($jumlahBerkas, PaketAcuanVersi::query()->where('jenis', 'bentuk')->where('status', 'aktif')->where('nomor_versi', 1)->count());
    }

    public function test_semua_berkas_repo_lolos_validator(): void
    {
        $this->semai();
        $validator = new ValidatorFormulir;

        foreach (PaketAcuanVersi::query()->where('jenis', 'bentuk')->get() as $v) {
            $this->assertSame([], $validator->periksa($v->isiTerurai()), 'Berkas '.$v->paketAcuan->kode_profil.' tidak lolos validator.');
        }
    }

    public function test_semai_tidak_menimpa_versi_hasil_studio(): void
    {
        $this->semai();
        $v2 = $this->buatDraf();
        $this->sunting($v2, 'peta/perlu_konfirmasi_lab', true)->assertOk();
        $this->aktifkan($v2)->assertOk()->assertJsonPath('data.status', 'aktif');
        $sha = $v2->fresh()->isi_sha256;
        $jumlah = PaketAcuanVersi::query()->count();

        $this->semai();

        $this->assertSame($jumlah, PaketAcuanVersi::query()->count());
        $this->assertSame('aktif', $v2->fresh()->status);
        $this->assertSame($sha, $v2->fresh()->isi_sha256);
    }

    // ─── aktivasi mengganti yang dilayani ────────────────────────────────────

    public function test_tanpa_semai_dilayani_dari_berkas_tanpa_stempel(): void
    {
        $data = $this->templateAsli();

        $this->assertNull($data['formulir_versi_id']);
        $this->assertNull($data['formulir_sha256']);
        $this->assertSame('SIDIK-FM-CAL-0509', $data['kode_dokumen']);
    }

    public function test_hasil_semai_sama_dengan_berkas_kecuali_stempel(): void
    {
        $sumber = app(SumberFormulir::class);
        $this->semai();

        $diperiksa = 0;
        foreach ($sumber->dasarBerkas() as $dasar) {
            $bundel = $sumber->bundelBerkas($dasar);
            $this->assertNotNull($bundel, "{$dasar}: bundel berkas tidak terbaca");

            $versi = $sumber->versiBerlaku($this->lab->id, SumberFormulir::kodePaket($dasar));
            $this->assertNotNull($versi, "{$dasar}: tidak tersemai");

            $dariDb = collect($sumber->petaUntukTemplate((string) $bundel['peta']['template_id'], $this->lab->id))
                ->first(fn (array $p): bool => ($p[SumberFormulir::PENANDA]['versi_id'] ?? null) === $versi->id);
            $this->assertNotNull($dariDb, "{$dasar}: versi DB tidak dilayani");

            $stempel = $dariDb[SumberFormulir::PENANDA];
            unset($dariDb[SumberFormulir::PENANDA]);
            $this->assertEquals($bundel['peta'], $dariDb, "{$dasar}: peta DB beda dari berkas");
            $this->assertEquals($bundel['draf'], $stempel['draf'], "{$dasar}: draf DB beda dari berkas");
            $this->assertSame(64, strlen((string) $stempel['sha']), "{$dasar}: sha256 tidak terisi");
            $diperiksa++;
        }

        $this->assertGreaterThan(50, $diperiksa);

        // Jalur HTTP: keluaran templat asli yang sama, selain stempel.
        $this->assertNotNull($this->templateAsli()['formulir_versi_id']);
    }

    public function test_aktivasi_mengganti_apa_yang_dilayani_daftar_dan_detail(): void
    {
        $this->semai();
        $this->assertFalse($this->templateAsli()['perlu_konfirmasi_lab']);

        $v2 = $this->buatDraf();
        $this->sunting($v2, 'peta/perlu_konfirmasi_lab', true)->assertOk();

        // Draf belum dilayani.
        $this->assertFalse($this->templateAsli()['perlu_konfirmasi_lab']);

        $this->aktifkan($v2)->assertOk();

        $this->assertTrue($this->templateAsli()['perlu_konfirmasi_lab']);
        $this->assertSame($v2->id, $this->templateAsli()['formulir_versi_id']);

        $this->app['auth']->forgetGuards();
        $daftar = $this->actingAs($this->teknisi)->getJson('/api/worksheet-templates')->assertOk()->json('data');
        $ph = collect($daftar)->firstWhere('kode', 'ph_meter') ?? collect($daftar)->first(fn ($e) => ($e['template_id'] ?? $e['id'] ?? null) === 'ph_meter');
        $this->assertTrue($ph['asli']['perlu_konfirmasi_lab']);
        $this->assertSame('pensiun', PaketAcuanVersi::query()->where('nomor_versi', 1)->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', 'formulir.'.self::DASAR))->value('status'));
    }

    public function test_versi_terjadwal_baru_dilayani_saat_tanggalnya_tiba(): void
    {
        $this->semai();
        $v2 = $this->buatDraf();
        $this->sunting($v2, 'peta/perlu_konfirmasi_lab', true)->assertOk();
        $sim = $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v2->id}/simulasi")->assertCreated();
        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v2->id}/aktifkan", [
            'berlaku_mulai' => now()->addDays(3)->toDateString(), 'simulasi_id' => $sim->json('data.id'), 'alasan' => self::ALASAN,
        ])->assertOk()->assertJsonPath('data.status', 'terjadwal');

        $this->assertFalse($this->templateAsli()['perlu_konfirmasi_lab']);

        $this->travel(4)->days();
        app(SumberFormulir::class)->lupakan();
        $this->assertTrue($this->templateAsli()['perlu_konfirmasi_lab']);
    }

    // ─── semua revisi tetap terpilih ─────────────────────────────────────────

    public function test_revisi_baru_dan_lama_sama_sama_dicocokkan_pilih_peta(): void
    {
        $this->semai();
        $lama = $this->templateAsli(['kode_dokumen' => 'SIDIK-FM-CAL-0509_Rev.4']);

        $r = $this->studio($this->pemilik, 'POST', '/api/studio/formulir/revisi-baru', [
            'dari' => self::DASAR, 'kode_dokumen' => 'SIDIK-FM-CAL-0509_Rev.5', 'alasan' => self::ALASAN,
        ])->assertCreated();
        $v = PaketAcuanVersi::query()->findOrFail($r->json('data.id'));
        $this->assertSame('draf', $v->status);

        // Sebelum aktif: kode baru belum dikenal, yang lama tetap jalan.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->teknisi)->getJson('/api/worksheet-templates/ph_meter?kertas=asli&kode_dokumen=SIDIK-FM-CAL-0509_Rev.5')->assertNotFound();

        $this->aktifkan($v)->assertOk();

        $baru = $this->templateAsli(['kode_dokumen' => 'SIDIK-FM-CAL-0509_Rev.5']);
        $lamaLagi = $this->templateAsli(['kode_dokumen' => 'SIDIK-FM-CAL-0509_Rev.4']);

        $this->assertSame($v->id, $baru['formulir_versi_id']);
        $this->assertSame('5', $baru['revisi']);
        $this->assertSame($lama['formulir_versi_id'], $lamaLagi['formulir_versi_id']);
        $this->assertSame('4', $lamaLagi['revisi']);
        // Bawaan alat (tanpa kode diminta) tetap formulir yang cocok dengan profil.
        $this->assertSame($lama['formulir_versi_id'], $this->templateAsli()['formulir_versi_id']);
    }

    public function test_revisi_baru_dengan_kode_yang_sudah_dipakai_ditolak(): void
    {
        $this->semai();

        $this->studio($this->pemilik, 'POST', '/api/studio/formulir/revisi-baru', [
            'dari' => self::DASAR, 'kode_dokumen' => 'SIDIK-FM-CAL-0509_Rev.4', 'alasan' => self::ALASAN,
        ])->assertStatus(409)->assertJsonPath('kode', 'kode_dokumen_sudah_ada');
    }

    // ─── stempel ─────────────────────────────────────────────────────────────

    public function test_stempel_lama_membaca_revisi_lama_walau_sudah_diganti(): void
    {
        $this->semai();
        $stempelLama = $this->templateAsli()['formulir_versi_id'];

        $v2 = $this->buatDraf();
        $this->sunting($v2, 'peta/perlu_konfirmasi_lab', true)->assertOk();
        $this->aktifkan($v2)->assertOk();

        $this->assertTrue($this->templateAsli()['perlu_konfirmasi_lab']);

        $lama = $this->templateAsli(['formulir_versi_id' => $stempelLama]);
        $this->assertFalse($lama['perlu_konfirmasi_lab']);
        $this->assertSame($stempelLama, $lama['formulir_versi_id']);
    }

    public function test_stempel_milik_organisasi_lain_diabaikan(): void
    {
        $this->semai($this->labLain);
        $milikLain = PaketAcuanVersi::query()->where('organization_id', $this->labLain->id)
            ->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', 'formulir.'.self::DASAR))->value('id');
        $this->semai();
        $sendiri = $this->templateAsli()['formulir_versi_id'];

        $this->assertNotSame($milikLain, $sendiri);
        $this->assertSame($sendiri, $this->templateAsli(['formulir_versi_id' => $milikLain])['formulir_versi_id']);
    }

    // ─── validasi ────────────────────────────────────────────────────────────

    public function test_koordinat_di_luar_halaman_ditolak_dengan_pesan_indonesia(): void
    {
        $this->semai();
        $v = $this->buatDraf();
        $sebelum = (string) $v->fresh()->isi;

        $r = $this->sunting($v, 'peta/sel/0/x', 1.5)->assertStatus(422)->assertJsonPath('kode', 'isi_tidak_sah');
        $this->assertStringContainsString('peta.sel[0].x', $r->json('message'));
        $this->assertStringContainsString('antara 0 dan 1', $r->json('message'));
        $this->assertSame($sebelum, (string) $v->fresh()->isi);
    }

    public function test_kunci_ganda_template_id_dan_kode_dokumen_salah_ditolak(): void
    {
        $this->semai();
        $v = $this->buatDraf();
        $kunci = $v->isiTerurai()['peta']['sel'][0]['kunci'];

        $this->sunting($v, 'peta/sel/1/kunci', $kunci)->assertStatus(422)->assertJsonPath('kode', 'isi_tidak_sah');
        $this->sunting($v, 'peta/template_id', 'timbangan')->assertStatus(422);
        $this->sunting($v, 'peta/kode_dokumen', 'FORM-ASAL')->assertStatus(422);
        $this->sunting($v, 'peta/sel/0/kunci', 'rusak|tanpa|empat')->assertStatus(422);
        $this->sunting($v, 'draf/sel/0/w', 0)->assertStatus(422);
        $this->sunting($v, 'peta/tidak/ada/sama/sekali', 1)->assertStatus(422)->assertJsonPath('kode', 'jalur_tidak_ada');
        $this->sunting($v, 'lain/x', 1)->assertStatus(422)->assertJsonPath('kode', 'jalur_tidak_sah');
    }

    public function test_tambah_dan_hapus_titik_lewat_jalur(): void
    {
        $this->semai();
        $v = $this->buatDraf();
        $jumlah = count($v->isiTerurai()['peta']['sel']);

        $this->sunting($v, 'peta/sel', ['kunci' => 'ph_s9|1|1|pembacaan', 'x' => 0.5, 'y' => 0.5], 'tambah')->assertOk();
        $this->assertCount($jumlah + 1, $v->fresh()->isiTerurai()['peta']['sel']);

        $this->sunting($v, 'peta/sel/'.$jumlah, null, 'hapus')->assertOk();
        $this->assertCount($jumlah, $v->fresh()->isiTerurai()['peta']['sel']);
    }

    public function test_isi_basi_ditolak_409_dan_validasi_mengembalikan_daftar_galat(): void
    {
        $this->semai();
        $v = $this->buatDraf();

        $this->studio($this->pemilik, 'PUT', "/api/studio/formulir/versi/{$v->id}/jalur", [
            'jalur' => 'peta/sel/0/x', 'nilai' => 0.2, 'alasan' => self::ALASAN, 'base_isi_sha256' => str_repeat('a', 64),
        ])->assertStatus(409)->assertJsonPath('kode', 'isi_berubah');

        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/validasi", ['isi' => ['peta' => [], 'draf' => []]])
            ->assertOk()->assertJsonPath('sah', false);
        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/validasi")->assertOk()->assertJsonPath('sah', true);
    }

    // ─── alur & jejak ────────────────────────────────────────────────────────

    public function test_aktifkan_mencatat_jejak_dan_simulasi_hanya_info(): void
    {
        $this->semai();
        $v = $this->buatDraf();
        $this->sunting($v, 'peta/perlu_konfirmasi_lab', true)->assertOk();

        // Simulasi dijalankan lalu isi disunting lagi: simulasi kedaluwarsa, tetapi tidak menahan (15 Des 2026).
        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/simulasi")->assertCreated();
        $this->sunting($v, 'peta/perlu_konfirmasi_lab', false)->assertOk();

        $this->aktifkan($v)->assertOk();

        $aksi = PaketAcuanLog::query()->where('paket_acuan_versi_id', $v->id)->orderBy('id')->pluck('aksi')->all();
        $this->assertSame(['dibuat', 'sunting', 'simulasi', 'sunting', 'simulasi', 'ajukan', 'sahkan'], $aksi);
        $this->studio($this->pemilik, 'GET', "/api/studio/formulir/versi/{$v->id}/riwayat")->assertOk()->assertJsonCount(2, 'data.suntingan');

        // Versi aktif tidak bisa disunting lagi.
        $this->sunting($v, 'peta/perlu_konfirmasi_lab', true)->assertStatus(422)->assertJsonPath('kode', 'status_tidak_sesuai');
    }

    public function test_satu_super_admin_mengaktifkan_tanpa_simulasi_dan_tanpa_id_simulasi(): void
    {
        $this->semai();
        $v = $this->buatDraf();
        $this->sunting($v, 'peta/perlu_konfirmasi_lab', true)->assertOk();

        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(), 'alasan' => self::ALASAN,
        ])->assertOk();

        $v->refresh();
        $this->assertSame('aktif', $v->status);
        $this->assertSame($this->pemilik->id, $v->disahkan_oleh);
    }

    public function test_menghapus_titik_wajib_diakui_dan_simulasi_melaporkan_dampak(): void
    {
        $this->semai();
        $v = $this->buatDraf();
        $this->sunting($v, 'peta/sel/0', null, 'hapus')->assertOk();

        $sim = $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/simulasi")->assertCreated()
            ->assertJsonPath('data.ringkasan.sel_dihapus', 1);
        $this->assertContains('sel_dihapus', $sim->json('data.wajib_diakui'));

        // Pengakuan tidak lagi wajib (15 Des 2026): tanpa pengakuan tetap aktif; dampak tercatat di log.
        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(), 'simulasi_id' => $sim->json('data.id'), 'alasan' => self::ALASAN,
        ])->assertOk();

        $sah = PaketAcuanLog::query()->where('paket_acuan_versi_id', $v->id)->where('aksi', 'sahkan')->sole();
        $this->assertSame(1, $sah->rincian['ringkasan_simulasi']['sel_dihapus']);
    }

    public function test_tarik_mengembalikan_ke_berkas_dan_buang_draf(): void
    {
        $this->semai();
        $v1 = PaketAcuanVersi::query()->where('nomor_versi', 1)->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', 'formulir.'.self::DASAR))->firstOrFail();
        $this->assertNotNull($this->templateAsli()['formulir_versi_id']);

        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$v1->id}/tarik", ['alasan' => 'Salah semai'])->assertOk()->assertJsonPath('data.status', 'ditarik');
        $this->assertNull($this->templateAsli()['formulir_versi_id']);

        $d = $this->buatDraf();
        $this->studio($this->pemilik, 'POST', "/api/studio/formulir/versi/{$d->id}/tolak", ['alasan' => 'Batal'])->assertOk()->assertJsonPath('data.status', 'dibuang');
    }

    // ─── izin ────────────────────────────────────────────────────────────────

    public function test_hanya_super_admin_studio_dan_hanya_organisasi_sendiri(): void
    {
        $this->semai();
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');
        $v = $this->buatDraf();

        $this->studio($admin, 'GET', '/api/studio/formulir')->assertForbidden();
        $this->studio($admin, 'POST', '/api/studio/formulir/'.self::DASAR.'/draf', ['alasan' => self::ALASAN])->assertForbidden();

        // Token lab biasa (bukan `studio`) ditolak di rute Studio.
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->teknisi)->getJson('/api/studio/formulir')->assertForbidden();

        $pemilikLain = $this->akunLab($this->labLain, User::ROLE_SUPER_ADMIN, 'lain@sidik.test');
        $this->studio($pemilikLain, 'GET', "/api/studio/formulir/versi/{$v->id}")->assertNotFound();
        $this->studio($pemilikLain, 'POST', "/api/studio/formulir/versi/{$v->id}/tarik", ['alasan' => 'x y z'])->assertNotFound();
    }

    public function test_daftar_dan_detail_formulir(): void
    {
        $this->studio($this->pemilik, 'GET', '/api/studio/formulir')->assertOk()
            ->assertJsonFragment(['dasar' => self::DASAR, 'sumber_dibaca' => 'berkas']);
        $this->studio($this->pemilik, 'GET', '/api/studio/formulir/'.self::DASAR)->assertOk()->assertJsonPath('data.sudah_disemai', false);
        $this->studio($this->pemilik, 'GET', '/api/studio/formulir/tidak-ada-0000')->assertNotFound();

        $this->semai();
        $v = $this->buatDraf();
        $this->studio($this->pemilik, 'POST', '/api/studio/formulir/'.self::DASAR.'/draf', ['alasan' => self::ALASAN])->assertStatus(409)->assertJsonPath('kode', 'draf_sudah_ada');

        $daftar = collect($this->studio($this->pemilik, 'GET', '/api/studio/formulir')->assertOk()->json('data'))->firstWhere('dasar', self::DASAR);
        $this->assertSame('db', $daftar['sumber_dibaca']);
        $this->assertSame(1, $daftar['jumlah_draf']);
        $this->assertSame('SIDIK-FM-CAL-0509_Rev.4', $daftar['kode_dokumen']);
        $this->studio($this->pemilik, 'GET', "/api/studio/formulir/versi/{$v->id}")->assertOk()->assertJsonPath('data.galat_validasi', []);
    }
}
