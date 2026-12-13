<?php

namespace Tests\Feature;

use App\Jobs\GenerateCertificate;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Services\Simulasi\AlurUji;
use App\Services\Simulasi\PenyiapSimulasi;
use App\Support\Simulasi;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Uji alur penuh per profil alat (10 Des 2026): lembar kerja → hitung → ajukan → setujui →
 * nomor manual → PDF sertifikat, di lab PEMANGGIL lewat `POST /api/studio/uji/alur` dan di
 * organisasi SIMULASI lewat tahap `alur`. Logikanya satu: `AlurUji`.
 */
class UjiAlurPenuhTest extends TestCase
{
    use MasukSebagaiAkunStudio;
    use RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('arsip');
        Simulasi::lupakan();
        $this->freezeTime();

        $this->seed(DatabaseSeeder::class);
        $this->lab = Organization::query()->orderBy('id')->firstOrFail();

        // Lab lain berisi satu PT + satu alat: tidak boleh tersentuh apa pun.
        $this->labLain = Organization::factory()->create();
        $pt = Customer::factory()->create(['organization_id' => $this->labLain->id]);
        Equipment::factory()->create(['organization_id' => $this->labLain->id, 'customer_id' => $pt->id]);

        // Standar kedaluwarsa di data seeder tidak relevan dengan yang diuji di sini.
        DB::table('standards')->update(['berlaku_sampai' => now()->addYear()->toDateString()]);
    }

    /** @return array<string, int> */
    private function hitungBukanUji(): array
    {
        $ujiPt = Customer::query()->where('nama', AlurUji::NAMA_PELANGGAN)->pluck('id')->all();

        return [
            'pt_lain' => Customer::query()->whereNotIn('id', $ujiPt)->count(),
            'alat_lain' => Equipment::query()->whereNotIn('customer_id', $ujiPt)->count(),
            'sesi_lain' => CalibrationSession::withTrashed()->where(fn ($q) => $q->whereNull('client_request_id')->orWhere('client_request_id', 'not like', '51a1%'))->count(),
            'sertifikat_lain' => Certificate::query()->where('nomor', 'not like', 'UJI/%')->count(),
            'lab_lain_pt' => Customer::query()->where('organization_id', $this->labLain->id)->count(),
            'lab_lain_alat' => Equipment::query()->where('organization_id', $this->labLain->id)->count(),
            'lab_lain_sesi' => CalibrationSession::withTrashed()->where('organization_id', $this->labLain->id)->count(),
        ];
    }

    private function superAdmin(): User
    {
        return $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa-uji@lab.test');
    }

    public function test_studio_menjalankan_alur_di_lab_pemanggil_saja_dan_idempoten(): void
    {
        $sa = $this->superAdmin();
        $sebelum = $this->hitungBukanUji();

        $r = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter']);
        $r->assertOk();

        $laporan = $r->json('data.laporan.0');
        $this->assertSame('ph_meter', $laporan['profil']);
        $this->assertSame('ok', $laporan['langkah'], (string) $laporan['pesan']);
        $this->assertSame('ok', $laporan['hasil']);

        // PT "DATA UJI", satu alat "UJI ph_meter", sertifikat bernomor UJI/ph_meter/001 dengan PDF sungguhan.
        $pt = Customer::query()->where('organization_id', $this->lab->id)->where('nama', AlurUji::NAMA_PELANGGAN)->first();
        $this->assertNotNull($pt);
        $alat = Equipment::query()->where('customer_id', $pt->id)->get();
        $this->assertCount(1, $alat);
        $this->assertSame('UJI ph_meter', $alat->first()->nama_alat);

        $sertifikat = Certificate::query()->findOrFail($laporan['sertifikat_id']);
        $this->assertSame('UJI/ph_meter/001', $sertifikat->nomor);
        $this->assertSame(Certificate::STATUS_TERBIT, $sertifikat->status);
        Storage::disk('arsip')->assertExists($sertifikat->pdf_path);
        $this->assertSame($this->lab->id, $sertifikat->organization_id);

        // Pengisi = pemanggil, penyetuju = orang lain (pemisahan wewenang).
        $sesi = CalibrationSession::query()->findOrFail($laporan['sesi_id']);
        $this->assertSame($sa->id, $sesi->teknisi_id);
        $this->assertNotSame($sa->id, $sesi->reviewed_by);

        // Jejak audit: pelaku = pemanggil.
        $this->assertTrue(AuditLog::query()->where('entity_type', 'uji_alur')->where('changed_by', $sa->id)->exists());

        // Tidak ada PT/alat/sesi/sertifikat lain yang berubah, dan lab lain tidak tersentuh.
        $this->assertSame($sebelum, $this->hitungBukanUji());

        // Idempoten: panggilan ulang tidak menggandakan apa pun.
        $jumlah = [
            Customer::count(), Equipment::count(), CalibrationSession::withTrashed()->count(), Certificate::count(),
        ];
        $ulang = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter']);
        $ulang->assertOk();
        $this->assertSame(0, $ulang->json('data.diproses'));
        $this->assertTrue($ulang->json('data.selesai'));
        $this->assertSame(
            $jumlah,
            [Customer::count(), Equipment::count(), CalibrationSession::withTrashed()->count(), Certificate::count()],
        );

        // Laporan terakhir bisa dibaca.
        $baca = $this->studio($sa, 'GET', '/api/studio/uji/alur');
        $baca->assertOk();
        $baris = collect($baca->json('data.laporan'))->firstWhere('profil', 'ph_meter');
        $this->assertSame('ok', $baris['langkah']);
        $this->assertSame(1, $baca->json('data.ringkasan.ok'));
    }

    public function test_hanya_token_studio_super_admin_yang_boleh(): void
    {
        $admin = User::query()->where('organization_id', $this->lab->id)->where('role', User::ROLE_ADMIN)->firstOrFail();

        $this->actingAs($admin)->postJson('/api/studio/uji/alur', ['profil' => 'ph_meter'])->assertForbidden();
        $this->assertSame(0, CalibrationSession::withTrashed()->where('client_request_id', 'like', '51a1%')->count());
    }

    public function test_tanpa_akun_kedua_langkah_setujui_menunggu_dan_tidak_dipalsukan(): void
    {
        // Satu-satunya akun admin/super admin aktif adalah pemanggil sendiri.
        User::query()->where('organization_id', $this->lab->id)->whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN])
            ->update(['status' => User::STATUS_NONAKTIF]);
        $sa = $this->superAdmin();

        $r = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter']);
        $r->assertOk();
        $this->assertTrue($r->json('data.butuh_akun_kedua'));

        $l = $r->json('data.laporan.0');
        $this->assertSame('setujui', $l['langkah']);
        $this->assertSame('menunggu_akun_kedua', $l['hasil']);

        $sesi = CalibrationSession::query()->findOrFail($l['sesi_id']);
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $sesi->status);
        $this->assertNull($sesi->reviewed_by);
        $this->assertFalse(Certificate::query()->where('calibration_session_id', $sesi->id)->exists());

        // Akun kedua muncul → panggilan berikutnya melanjutkan sesi yang sama sampai PDF.
        $kedua = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');
        $lanjut = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter', 'ulangi_gagal' => true]);
        $lanjut->assertOk();
        $this->assertSame('ok', $lanjut->json('data.laporan.0.langkah'), (string) $lanjut->json('data.laporan.0.pesan'));
        $this->assertSame($sesi->id, $lanjut->json('data.laporan.0.sesi_id'));
        $this->assertSame($kedua->id, $sesi->fresh()->reviewed_by);
        $this->assertSame(1, CalibrationSession::withTrashed()->where('client_request_id', 'like', '51a1%')->count());
    }

    public function test_tahap_alur_simulasi_hanya_menulis_di_organisasi_simulasi(): void
    {
        $penyiap = app(PenyiapSimulasi::class);
        $kecil = ['super_admin' => 1, 'admin' => 1, 'teknisi' => 1, 'pelanggan' => 1, 'alat' => 1, 'sesi' => 0];

        do {
            $akun = $penyiap->jalankan('akun', $kecil, 100, false);
        } while (! $akun['selesai']);

        $sim = Simulasi::organisasi();
        $this->assertNotNull($sim);
        $sebelum = $this->hitungBukanUji();

        $hasil = $penyiap->jalankan('alur', $kecil, 1, false);
        $this->assertSame(1, $hasil['diproses']);

        $l = $hasil['laporan'][0];
        // Arahan pemilik 11 Des 2026: organisasi SIMULASI tidak punya standar terdaftar, tetapi data master yang kurang
        // TIDAK menahan lembar kerja — standar dibuatkan dari master dan ditandai `perlu_dilengkapi`.
        $this->assertSame('ok', $l['langkah'], (string) $l['pesan']);
        $this->assertTrue(Standard::query()->where('organization_id', $sim->id)->where('perlu_dilengkapi', true)->where('sumber', 'master')->exists());
        $this->assertSame(0, Standard::query()->where('organization_id', $this->labLain->id)->count());

        $this->assertSame($sebelum['lab_lain_pt'], Customer::query()->where('organization_id', $this->labLain->id)->count());
        $this->assertSame(0, CalibrationSession::withTrashed()->where('organization_id', '!=', $sim->id)->where('client_request_id', 'like', '51a1%')->count());
        $this->assertSame(0, Customer::query()->where('organization_id', $this->lab->id)->where('nama', AlurUji::NAMA_PELANGGAN)->count());
    }

    public function test_potongan_lebih_dari_satu_ditolak(): void
    {
        $this->studio($this->superAdmin(), 'POST', '/api/studio/uji/alur', ['potongan' => 2])->assertStatus(422);
    }

    public function test_kunci_anti_paralel_menjawab_409(): void
    {
        $sa = $this->superAdmin();
        $kunci = Cache::lock('uji-alur:'.$this->lab->id, 60);
        $this->assertTrue($kunci->get());

        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter'])
            ->assertStatus(409)->assertJsonPath('kode', 'uji_alur_sedang_jalan');
        $this->studio($sa, 'DELETE', '/api/studio/uji/alur')
            ->assertStatus(409)->assertJsonPath('kode', 'uji_alur_sedang_jalan');

        $kunci->release();
    }

    public function test_kunci_dilepas_dan_punya_ttl_setelah_alur_melempar_galat(): void
    {
        $sa = $this->superAdmin();
        $this->mock(AlurUji::class, fn ($m) => $m->shouldReceive('jalankan')->andThrow(new \LogicException('render gagal')));

        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'centrifuge'])
            ->assertStatus(500)->assertJsonPath('kode', 'uji_alur_galat');

        $kunci = Cache::lock('uji-alur:'.$this->lab->id, 5);
        $this->assertTrue($kunci->get(), 'kunci harus sudah dilepas setelah galat');
        $kunci->release();

        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'centrifuge'])->assertStatus(500);

    }

    public function test_alur_profil_centrifuge_terbit_sampai_pdf(): void
    {
        $sa = $this->superAdmin();
        $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');

        $r = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'centrifuge']);
        $r->assertOk();
        $this->assertSame('ok', $r->json('data.laporan.0.hasil'), (string) $r->json('data.laporan.0.pesan'));
        $this->assertSame(1, Certificate::query()->where('nomor', 'UJI/centrifuge/001')->count());
    }

    public function test_resume_mendorong_ulang_render_sertifikat_yang_tersangkut_menunggu_generate(): void
    {
        $sa = $this->superAdmin();
        $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');

        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'centrifuge'])->assertOk();

        // Meniru render yang mati di tengah (timeout PHP): sesi `disetujui`, barisnya tersangkut tanpa PDF.
        $sertifikat = Certificate::query()->where('nomor', 'UJI/centrifuge/001')->firstOrFail();
        Storage::disk('arsip')->delete((string) $sertifikat->pdf_path);
        $sertifikat->forceFill(['status' => Certificate::STATUS_MENUNGGU_GENERATE, 'pdf_path' => null])->save();
        $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sertifikat->session()->first()->status);

        $r = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'centrifuge', 'ulangi_gagal' => true]);
        $r->assertOk();
        $this->assertSame('ok', $r->json('data.laporan.0.hasil'), (string) $r->json('data.laporan.0.pesan'));

        $sertifikat->refresh();
        $this->assertSame(Certificate::STATUS_TERBIT, $sertifikat->status);
        $this->assertNotNull($sertifikat->pdf_path);
        $this->assertSame('UJI/centrifuge/001', $sertifikat->nomor);
        $this->assertSame(1, Certificate::query()->where('nomor', 'UJI/centrifuge/001')->count());
    }

    public function test_render_yang_mati_karena_fatal_dicatat_gagal_bukan_menggantung(): void
    {
        $sa = $this->superAdmin();
        $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');
        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'centrifuge'])->assertOk();

        $sertifikat = Certificate::query()->where('nomor', 'UJI/centrifuge/001')->firstOrFail();
        $sertifikat->forceFill(['status' => Certificate::STATUS_MENUNGGU_GENERATE, 'pdf_path' => null])->save();

        // Galat biasa (bukan fatal) tidak mengubah apa pun.
        GenerateCertificate::tandaiGagalBilaMati($sertifikat->id, ['type' => E_WARNING, 'message' => 'x']);
        $this->assertSame(Certificate::STATUS_MENUNGGU_GENERATE, $sertifikat->fresh()->status);

        GenerateCertificate::tandaiGagalBilaMati($sertifikat->id, [
            'type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => 'Cpdf.php', 'line' => 1,
        ]);
        $this->assertSame(Certificate::STATUS_GAGAL, $sertifikat->fresh()->status);
    }

    public function test_tidak_ada_notifikasi_dalam_aplikasi_dan_satu_render_pdf(): void
    {
        $sa = $this->superAdmin();
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');
        $sebelum = DB::table('notifications')->count();

        $r = $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter']);
        $r->assertOk();
        $this->assertSame('ok', $r->json('data.laporan.0.hasil'), (string) $r->json('data.laporan.0.pesan'));

        $this->assertSame($sebelum, DB::table('notifications')->count());
        $this->assertSame(0, $admin->notifications()->count());
        $this->assertSame(1, Certificate::query()->where('nomor', 'UJI/ph_meter/001')->count());
    }

    public function test_bersihkan_menghapus_hanya_data_uji_dan_sertifikat_asli_selamat(): void
    {
        $sa = $this->superAdmin();
        $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');

        $asliSesi = CalibrationSession::query()->where('organization_id', $this->lab->id)->first();
        $asliCert = Certificate::query()->where('organization_id', $this->lab->id)->first();
        $asliAlat = Equipment::query()->where('organization_id', $this->lab->id)->count();
        $asliPt = Customer::query()->where('organization_id', $this->lab->id)->count();
        $lainAlat = Equipment::query()->where('organization_id', $this->labLain->id)->count();

        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter'])->assertOk();
        $uji = Certificate::query()->where('nomor', 'UJI/ph_meter/001')->firstOrFail();
        $pdf = $uji->pdf_path;
        $this->assertTrue(Storage::disk('arsip')->exists($pdf));

        $r = $this->studio($sa, 'DELETE', '/api/studio/uji/alur');
        $r->assertOk();
        $this->assertSame(1, $r->json('data.dihapus.sertifikat'));
        $this->assertSame(1, $r->json('data.dihapus.pelanggan'));

        $this->assertFalse(Storage::disk('arsip')->exists($pdf));
        $this->assertSame(0, Certificate::query()->where('nomor', 'like', 'UJI/%')->count());
        $this->assertSame(0, Customer::withTrashed()->where('nama', AlurUji::NAMA_PELANGGAN)->count());
        $this->assertSame(0, Equipment::withTrashed()->where('serial_number', 'like', 'UJI-%')->count());
        $this->assertSame($asliAlat, Equipment::query()->where('organization_id', $this->lab->id)->count());
        $this->assertSame($asliPt, Customer::query()->where('organization_id', $this->lab->id)->count());
        $this->assertSame($lainAlat, Equipment::query()->where('organization_id', $this->labLain->id)->count());

        if ($asliSesi !== null) {
            $this->assertTrue(CalibrationSession::query()->whereKey($asliSesi->id)->exists());
        }
        if ($asliCert !== null) {
            $this->assertTrue(Certificate::query()->whereKey($asliCert->id)->exists());
        }

        $this->assertTrue(AuditLog::query()->where('entity_type', 'uji_alur')->where('action', 'uji_alur_dibersihkan')->where('changed_by', $sa->id)->exists());
    }

    public function test_bersihkan_melewati_alat_uji_yang_punya_sertifikat_nyata(): void
    {
        $sa = $this->superAdmin();
        $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');
        $this->studio($sa, 'POST', '/api/studio/uji/alur', ['profil' => 'ph_meter'])->assertOk();

        // Sertifikat bernomor nyata menumpang di alat uji: pembersih tidak boleh menyentuhnya.
        $uji = Certificate::query()->where('nomor', 'UJI/ph_meter/001')->firstOrFail();
        $uji->forceFill(['nomor' => 'CAL/2026/12/9999'])->saveQuietly();

        $r = $this->studio($sa, 'DELETE', '/api/studio/uji/alur');
        $r->assertOk();
        $this->assertSame(0, $r->json('data.dihapus.sertifikat'));
        $this->assertTrue(Certificate::query()->whereKey($uji->id)->exists());
        $this->assertSame(0, $r->json('data.dihapus.pelanggan'));
    }

    /**
     * Draf lama milik teknisi lain (pengisi run sebelumnya) dulu dijawab 404 generik oleh
     * `PUT /calibrations/{id}`, karena teknisi tidak boleh melihat draf orang lain. 13 Des 2026
     * di produksi: 15 profil macet dengan "Data yang dicari nggak ketemu." Alur kini meneruskan
     * draf itu sebagai pemiliknya.
     */
    public function test_draf_milik_teknisi_lain_diteruskan_sebagai_pemiliknya_bukan_404(): void
    {
        $alur = app(AlurUji::class);
        $pemilik = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi-pemilik@lab.test');
        $lain = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi-lain@lab.test');

        $awal = $alur->jalankan($this->lab, $pemilik, null, ['profil' => 'ph_meter']);
        $sesiId = $awal['laporan'][0]['sesi_id'];
        $this->assertNotNull($sesiId, (string) $awal['laporan'][0]['pesan']);
        $this->assertSame($pemilik->id, CalibrationSession::query()->findOrFail($sesiId)->teknisi_id);

        // Kembalikan ke draf: langkah `ajukan` berikutnya memanggil PUT sebagai pengisi.
        DB::table('calibration_sessions')->where('id', $sesiId)->update(['status' => CalibrationSession::STATUS_DRAFT]);

        $ulang = $alur->jalankan($this->lab, $lain, null, ['profil' => 'ph_meter', 'ulangi_gagal' => true]);
        $l = $ulang['laporan'][0];

        $this->assertStringNotContainsString('HTTP 404', (string) $l['pesan']);
        $this->assertSame('setujui', $l['langkah'], (string) $l['pesan']);
        $this->assertSame($sesiId, $l['sesi_id']);
        $sesi = CalibrationSession::query()->findOrFail($sesiId);
        $this->assertSame($pemilik->id, $sesi->teknisi_id);
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $sesi->status);
    }

    public function test_draf_terarsip_dilaporkan_jelas_bukan_404(): void
    {
        $alur = app(AlurUji::class);
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi-arsip@lab.test');

        $awal = $alur->jalankan($this->lab, $teknisi, null, ['profil' => 'ph_meter']);
        $sesiId = $awal['laporan'][0]['sesi_id'];
        DB::table('calibration_sessions')->where('id', $sesiId)
            ->update(['status' => CalibrationSession::STATUS_DRAFT, 'deleted_at' => now()]);

        $l = $alur->jalankan($this->lab, $teknisi, null, ['profil' => 'ph_meter', 'ulangi_gagal' => true])['laporan'][0];

        $this->assertSame('gagal', $l['hasil']);
        $this->assertSame($sesiId, $l['sesi_id']);
        $this->assertStringContainsString('terarsip', (string) $l['pesan']);
    }

    /** Produksi 13 Des 2026: render PDF di request mati di batas PHP 30 detik, jawabannya 500. */
    public function test_batas_waktu_php_dinaikkan_per_profil_tapi_tidak_pernah_diturunkan(): void
    {
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi-waktu@lab.test');

        try {
            set_time_limit(30);
            app(AlurUji::class)->jalankan($this->lab, $teknisi, null, ['profil' => 'ph_meter']);
            $this->assertSame((string) AlurUji::BATAS_DETIK_PER_PROFIL, ini_get('max_execution_time'));

            // Tanpa batas (CLI/worker) tetap tanpa batas.
            set_time_limit(0);
            app(AlurUji::class)->jalankan($this->lab, $teknisi, null, ['profil' => 'ph_meter', 'ulangi_gagal' => true]);
            $this->assertSame('0', ini_get('max_execution_time'));
        } finally {
            set_time_limit(0);
        }
    }
}
