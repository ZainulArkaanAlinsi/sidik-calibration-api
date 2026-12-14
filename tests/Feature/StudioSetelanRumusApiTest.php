<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\SesiDisetujui;
use App\Services\CalibrationValidator;
use App\Support\SetelanStudio;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/** Studio: rumus berversi, setelan Gemini/versi aplikasi, teks notifikasi (11 Des 2026). */
class StudioSetelanRumusApiTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const ALASAN = 'Perubahan uji dari Studio';

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
    }

    public function test_gemini_batas_270_di_validasi_dan_di_kode(): void
    {
        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/gemini', ['kuota_bulanan' => 271, 'alasan' => self::ALASAN])
            ->assertStatus(422)->assertJsonValidationErrors('kuota_bulanan');

        // Env liar (mis. 5000) tetap dijepit di kode.
        config(['services.gemini.kuota_bulanan' => 5000, 'services.gemini.kuota_harian' => 9999]);
        $this->assertSame(270, SetelanStudio::kuotaBulanan());
        $this->assertSame(270, SetelanStudio::kuotaHarian());
    }

    public function test_gemini_override_menang_atas_env_dan_null_mengembalikan_env(): void
    {
        config(['services.gemini.kuota_bulanan' => 100, 'services.gemini.baca_ganda' => true]);

        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/gemini', [
            'kuota_bulanan' => 50, 'baca_ganda' => false, 'alasan' => self::ALASAN,
        ])->assertOk();

        $this->assertSame(50, SetelanStudio::kuotaBulanan());
        $this->assertFalse(SetelanStudio::geminiNyala('baca_ganda'));

        $audit = AuditLog::where('action', AuditLog::ACTION_SETELAN_DIUBAH)->latest('id')->firstOrFail();
        $this->assertSame($this->pemilik->id, $audit->changed_by);
        $this->assertSame(self::ALASAN, $audit->new_data['alasan']);

        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/gemini', [
            'kuota_bulanan' => null, 'baca_ganda' => null, 'alasan' => self::ALASAN,
        ])->assertOk();
        $this->assertSame(100, SetelanStudio::kuotaBulanan());
        $this->assertTrue(SetelanStudio::geminiNyala('baca_ganda'));
    }

    public function test_kuota_harian_tanpa_bulanan_ditolak(): void
    {
        config(['services.gemini.kuota_bulanan' => 0, 'services.gemini.kuota_harian' => 0]);

        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/gemini', ['kuota_harian' => 10, 'alasan' => self::ALASAN])
            ->assertStatus(422)->assertJsonValidationErrors('kuota_bulanan');
        $this->assertNull(SetelanStudio::overrideGemini('kuota_harian'));
    }

    public function test_alasan_wajib(): void
    {
        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/gemini', ['kuota_bulanan' => 10])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');
    }

    public function test_versi_aplikasi_bawaan_tidak_berubah_lalu_wajib_update(): void
    {
        $fake = fn () => Http::fake(['api.github.com/*' => Http::response([
            'tag_name' => 'v1.0.600+600', 'body' => '', 'published_at' => null,
            'assets' => [['name' => 'sidik-kalibrasi-1.0.600.apk', 'browser_download_url' => 'https://x/a.apk', 'size' => 1]],
        ])]);
        $fake();
        Cache::flush();

        $this->getJson('/api/app/versi-terbaru')->assertOk()
            ->assertJsonPath('wajib', false)->assertJsonMissingPath('versi_minimum');

        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/versi', [
            'aplikasi' => 'lab', 'versi_minimum' => '1.0.590', 'wajib_update' => true, 'alasan' => self::ALASAN,
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/app/versi-terbaru')->assertOk()
            ->assertJsonPath('wajib', true)->assertJsonPath('versi_minimum', '1.0.590');

        // Studio tidak ikut terkena setelan lab.
        $this->assertFalse(SetelanStudio::versiAplikasi('studio')['wajib_update']);

        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/versi', [
            'aplikasi' => 'lab', 'versi_minimum' => 'abc', 'wajib_update' => false, 'alasan' => self::ALASAN,
        ])->assertStatus(422);
    }

    public function test_teks_notifikasi_override_dan_fallback(): void
    {
        $sesi = new SesiDisetujui(1, 'S-001', 'Timbangan', 'PASS');
        $asli = $sesi->toDatabase($this->pemilik)['body'];
        $this->assertStringContainsString('sudah disetujui admin', $asli);

        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/notifikasi', [
            'kategori' => 'sesi_disetujui', 'judul' => 'Lolos', 'isi' => '{nomorSesi} ({namaAlat}) lolos. {isi_asli}',
            'alasan' => self::ALASAN,
        ])->assertOk();

        $baru = $sesi->toDatabase($this->pemilik->fresh());
        $this->assertSame('Lolos', $baru['title']);
        $this->assertSame("S-001 (Timbangan) lolos. {$asli}", $baru['body']);
        $this->assertSame('Lolos', $sesi->toPush($this->pemilik->fresh())['judul']);

        // Lab lain tetap teks bawaan.
        $lain = $this->akunLab($this->labLain, User::ROLE_ADMIN, 'lain@sidik.test');
        $this->assertSame($asli, $sesi->toDatabase($lain)['body']);

        // Kosongkan = kembali ke bawaan.
        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/notifikasi', [
            'kategori' => 'sesi_disetujui', 'judul' => null, 'isi' => null, 'alasan' => self::ALASAN,
        ])->assertOk();
        $this->assertSame($asli, $sesi->toDatabase($this->pemilik->fresh())['body']);

        $this->studio($this->pemilik, 'PUT', '/api/studio/setelan/notifikasi', [
            'kategori' => 'tidak_ada', 'judul' => 'x', 'isi' => 'y', 'alasan' => self::ALASAN,
        ])->assertStatus(422);
    }

    public function test_alur_rumus_draf_simulasi_setujui_dan_pulihkan(): void
    {
        $rumus = Formula::factory()->create(['organization_id' => $this->lab->id]);
        $v1 = FormulaVersion::factory()->create([
            'formula_id' => $rumus->id, 'organization_id' => $this->lab->id, 'nomor_versi' => 1,
            'sumber' => FormulaVersion::SUMBER_KODE, 'status' => FormulaVersion::STATUS_AKTIF,
            'effective_from' => '2026-01-01', 'effective_until' => null,
        ]);

        $this->studio($this->pemilik, 'GET', '/api/studio/rumus')->assertOk();

        // Buat: draf bila langsung_aktif tidak dikirim (jalur setujui lama tetap hidup).
        $res = $this->studio($this->pemilik, 'POST', "/api/studio/rumus/{$rumus->id}/versi", [
            'sumber' => 'kode', 'berlaku_dari' => '2026-12-15', 'parameter' => ['a' => 1],
            'alasan' => self::ALASAN,
        ])->assertCreated()->assertJsonPath('data.status', 'draft');
        $v2 = $res->json('data.id');

        $this->studio($this->pemilik, 'POST', "/api/studio/rumus/versi/{$v2}/simulasi")
            ->assertOk()->assertJsonPath('data.dapat_disetujui', true)
            ->assertJsonPath('data.rentang_berlaku_ditutup_pada', '2026-12-14');
        $this->assertNull($v1->fresh()->effective_until, 'simulasi tidak boleh menulis');

        // Ubah status ke aktif lewat PATCH ditolak.
        $this->studio($this->pemilik, 'PATCH', "/api/studio/rumus/versi/{$v2}", ['status' => 'aktif', 'alasan' => self::ALASAN])
            ->assertStatus(422);

        $this->studio($this->pemilik, 'POST', "/api/studio/rumus/versi/{$v2}/setujui", ['alasan' => self::ALASAN])
            ->assertOk()->assertJsonPath('data.status', 'aktif');
        $this->assertSame('2026-12-14', $v1->fresh()->effective_until->toDateString());
        $this->assertSame(FormulaVersion::STATUS_AKTIF, $v1->fresh()->status);

        // Rollback = draf baru yang menyalin v1; v1 dan v2 tidak disunting.
        $this->studio($this->pemilik, 'POST', "/api/studio/rumus/versi/{$v1->id}/pulihkan", [
            'berlaku_dari' => '2027-01-01', 'alasan' => self::ALASAN,
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.nomor_versi', 3);

        $this->assertGreaterThanOrEqual(3, AuditLog::where('action', AuditLog::ACTION_RUMUS_DIUBAH)->count());
        $this->studio($this->pemilik, 'GET', "/api/studio/rumus/{$rumus->id}/versi")->assertOk()->assertJsonCount(3, 'data');
    }

    /**
     * Aturan pemilik "tidak menahan": mengaktifkan versi formula dari Studio (tanpa `versi_rumus` di
     * parameternya) tidak boleh menahan sesi baru maupun sesi lama, dan tidak mengubah satu angka pun.
     */
    public function test_aktivasi_versi_dari_studio_tidak_menahan_sesi_baru_maupun_lama(): void
    {
        $this->seed(DatabaseSeeder::class);
        $sesi = CalibrationSession::query()
            ->whereHas('equipment', fn ($q) => $q->where('serial_number', 'DEMO-PG-13G-001'))
            ->with('uncertaintyCalculations')
            ->firstOrFail();
        $lab = Organization::findOrFail($sesi->organization_id);
        $super = $this->akunLab($lab, User::ROLE_SUPER_ADMIN, 'sa-sesi@sidik.test');
        $angkaAwal = $sesi->uncertaintyCalculations->map->only(['id', 'ketidakpastian_diperluas', 'faktor_cakupan'])->all();
        $versiLama = $sesi->uncertaintyCalculations->first()->formula_version_id;
        $rumusId = FormulaVersion::findOrFail($versiLama)->formula_id;

        $dari = now()->addDay()->toDateString();
        $periksa = fn (CalibrationSession $x) => app(CalibrationValidator::class)->periksa($x->fresh());
        // Data contoh seeder sudah membawa galat lain yang tidak berhubungan (hasil basi saklar metode);
        // yang diuji: aktivasi versi tidak menambah galat apa pun.
        $kodeError = fn (array $h) => collect($h['temuan'])->where('tingkat', 'error')->pluck('kode')->sort()->values()->all();
        $dasar = $kodeError($periksa($sesi));
        $this->assertNotContains('versi_rumus_tidak_sepadan', $dasar);

        $id = $this->studio($super, 'POST', "/api/studio/rumus/{$rumusId}/versi", [
            'sumber' => 'kode', 'berlaku_dari' => $dari, 'parameter' => ['faktor' => 1], 'alasan' => self::ALASAN,
        ])->assertCreated()->json('data.id');
        $this->studio($super, 'POST', "/api/studio/rumus/versi/{$id}/setujui", ['alasan' => self::ALASAN])->assertOk();

        // (b) sesi LAMA: tetap terbuka, galatnya sama seperti sebelum aktivasi.
        $this->assertSame($dasar, $kodeError($periksa($sesi)));

        // (a) sesi BARU (distempel versi baru, seperti sesi yang tanggalnya sesudah versi baru): hanya PERINGATAN versi, angka sama.
        $sesi->uncertaintyCalculations->each(fn ($u) => $u->update(['formula_version_id' => $id]));
        $baru = $periksa($sesi);
        $this->assertSame($dasar, $kodeError($baru));
        $this->assertContains('versi_rumus_tidak_sepadan', collect($baru['temuan'])->where('tingkat', 'peringatan')->pluck('kode')->all());
        $this->assertSame($angkaAwal, $sesi->fresh()->uncertaintyCalculations->map->only(['id', 'ketidakpastian_diperluas', 'faktor_cakupan'])->all());
    }

    public function test_rumus_lab_lain_404_dan_peran_lain_403(): void
    {
        $rumusLain = Formula::factory()->create(['organization_id' => $this->labLain->id]);
        $this->studio($this->pemilik, 'GET', "/api/studio/rumus/{$rumusLain->id}/versi")->assertNotFound();
        $this->studio($this->pemilik, 'POST', "/api/studio/rumus/{$rumusLain->id}/versi", [
            'sumber' => 'kode', 'berlaku_dari' => '2026-12-15', 'alasan' => self::ALASAN,
        ])->assertNotFound();

        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');
        foreach (['/api/studio/setelan', '/api/studio/rumus'] as $uri) {
            $this->studio($admin, 'GET', $uri)->assertForbidden();
        }
        $this->studio($admin, 'PUT', '/api/studio/setelan/gemini', ['kuota_bulanan' => 5, 'alasan' => self::ALASAN])->assertForbidden();
    }

    public function test_rute_baru_bergerbang_studio_super_admin_dan_throttle(): void
    {
        $ditemukan = 0;

        foreach (Route::getRoutes()->getRoutes() as $rute) {
            if (! preg_match('#^api/studio/(rumus|setelan)#', $rute->uri())) {
                continue;
            }

            $ditemukan++;
            $mw = $rute->gatherMiddleware();
            $this->assertContains('studio', $mw, $rute->uri().': gerbang studio hilang');
            $this->assertContains('role:super_admin', $mw, $rute->uri().': role:super_admin hilang');
            $this->assertNotContains('aplikasi:internal', $mw);
            $this->assertNotEmpty(
                array_filter($mw, fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:')),
                $rute->uri().': throttle hilang',
            );
        }

        $this->assertSame(11, $ditemukan);
    }

    public function test_satu_super_admin_membuat_versi_rumus_langsung_aktif_tanpa_persetujuan_kedua(): void
    {
        // Keputusan pemilik 15 Des 2026: simpan = berlaku seketika oleh yang menyimpan.
        $rumus = Formula::factory()->create(['organization_id' => $this->lab->id]);
        $v1 = FormulaVersion::factory()->create([
            'formula_id' => $rumus->id, 'organization_id' => $this->lab->id, 'nomor_versi' => 1,
            'sumber' => FormulaVersion::SUMBER_KODE, 'status' => FormulaVersion::STATUS_AKTIF,
            'effective_from' => '2026-01-01', 'effective_until' => null,
        ]);

        $this->studio($this->pemilik, 'POST', "/api/studio/rumus/{$rumus->id}/versi", [
            'sumber' => 'kode', 'berlaku_dari' => '2026-12-15', 'parameter' => ['a' => 1],
            'langsung_aktif' => true, 'alasan' => self::ALASAN,
        ])->assertCreated()->assertJsonPath('data.status', 'aktif');

        $this->assertSame('2026-12-14', $v1->fresh()->effective_until->toDateString());
    }
}
