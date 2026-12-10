<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Simulasi\AlurUji;
use App\Services\Simulasi\PenyiapSimulasi;
use App\Support\Simulasi;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        // Organisasi SIMULASI tidak punya standar master: yang diuji berhenti di langkah isi dengan
        // alasan yang menyebut standarnya — bukan sesi karangan, bukan galat diam.
        $this->assertSame('isi', $l['langkah']);
        $this->assertStringContainsString('tidak ada di organisasi ini', (string) $l['pesan']);

        $this->assertSame($sebelum['lab_lain_pt'], Customer::query()->where('organization_id', $this->labLain->id)->count());
        $this->assertSame(0, CalibrationSession::withTrashed()->where('organization_id', '!=', $sim->id)->where('client_request_id', 'like', '51a1%')->count());
        $this->assertSame(0, Customer::query()->where('organization_id', $this->lab->id)->where('nama', AlurUji::NAMA_PELANGGAN)->count());
    }
}
