<?php

namespace Tests\Feature;

use App\Jobs\GenerateCertificate;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Sesi & sertifikat dari Studio (11 Des 2026): rute `/api/studio/sesi*` dan
 * `/api/studio/sertifikat*` memakai controller Lab yang SAMA. Yang diuji: gerbang
 * (token Studio + super_admin), koreksi pembacaan beralasan dengan jejak lama -> baru,
 * approve dengan aturan yang sama, tarik/batalkan, dan batas antar-lab.
 */
class StudioSesiSertifikatTest extends TestCase
{
    use RefreshDatabase;

    private const STUDIO = ['X-Klien' => 'sidik-studio', 'X-Versi-Klien' => '1.0.0'];

    private User $pemilik;

    private User $admin;

    private User $teknisi;

    private Equipment $alat;

    private Standard $standar;

    private CalibrationSession $sesi;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        Organization::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->pemilik = User::factory()->create([
            'role' => User::ROLE_SUPER_ADMIN,
            'status' => User::STATUS_AKTIF,
            'password' => Hash::make('sandi-akun-studio-1'),
        ]);
        config(['studio.akun' => strtolower((string) $this->pemilik->email)]);

        $this->teknisi = User::factory()->create();
        $this->alat = Equipment::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => EquipmentCategory::factory()->create(['kode' => 'panjang'])->id,
            'satuan' => 'mm', 'resolusi' => 0.01, 'toleransi' => 0.05,
        ]);
        $this->standar = Standard::factory()->create();

        $this->actingAs($this->teknisi)->postJson('/api/calibrations', $this->badan([50.02, 50.01, 50.03]))->assertCreated();

        $this->sesi = CalibrationSession::latest('id')->firstOrFail();
        $this->sesi->update(['status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL, 'nomor_order' => 'ORD-STUDIO-1']);
        $this->sesi->refresh();

        $this->app['auth']->forgetGuards();
    }

    /** @return array<string, mixed> */
    private function badan(array $pembacaan): array
    {
        return [
            'equipment_id' => $this->alat->id,
            'standard_id' => $this->standar->id,
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => $pembacaan]],
        ];
    }

    /** @return array<string, string> */
    private function studio(): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$this->pemilik->createToken('uji', ['studio'])->plainTextToken] + self::STUDIO;
    }

    private function terbitkan(): Certificate
    {
        $this->sesi->update(['status' => CalibrationSession::STATUS_DISETUJUI]);
        (new GenerateCertificate($this->sesi->id, $this->admin->id))->handle();

        return $this->sesi->certificate()->firstOrFail();
    }

    public function test_gerbang_token_lab_dan_tamu_ditolak_token_studio_lolos(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/studio/sesi/{$this->sesi->id}")->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->admin->createToken('uji', ['internal'])->plainTextToken])
            ->getJson("/api/studio/sesi/{$this->sesi->id}")->assertForbidden();

        $this->withHeaders($this->studio())->getJson('/api/studio/sesi?status=menunggu_approval&q=ORD')->assertOk();
        $this->withHeaders($this->studio())->getJson("/api/studio/sesi/{$this->sesi->id}")->assertOk()
            ->assertJsonPath('data.id', $this->sesi->id);

        // Rute Lab tetap menolak token Studio.
        $this->withHeaders($this->studio())->getJson("/api/calibrations/{$this->sesi->id}")
            ->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');
    }

    public function test_koreksi_pembacaan_wajib_alasan_dan_menyimpan_lama_dan_baru(): void
    {
        $badan = $this->badan([50.09, 50.08, 50.07]);

        $this->withHeaders($this->studio())->putJson("/api/studio/sesi/{$this->sesi->id}", $badan)
            ->assertUnprocessable()->assertJsonValidationErrors('alasan_koreksi');

        $this->withHeaders($this->studio())->putJson("/api/studio/sesi/{$this->sesi->id}", $badan + [
            'alasan_koreksi' => 'Salah baca layar, angka benar dari foto lembar kerja.',
        ])->assertOk();

        $log = AuditLog::query()
            ->where('entity_type', 'calibration_sessions')
            ->where('entity_id', $this->sesi->id)
            ->where('note', 'like', AuditLog::CATATAN_KOREKSI_PEMBACAAN.'%')
            ->latest('id')->firstOrFail();

        $this->assertSame($this->pemilik->id, $log->changed_by);
        $this->assertEqualsWithDelta(50.02, $log->old_data['pembacaan'][0]['pembacaan'], 1e-9);
        $this->assertEqualsWithDelta(50.09, $log->new_data['pembacaan'][0]['pembacaan'], 1e-9);
        $this->assertStringContainsString('Salah baca layar', (string) $log->note);
    }

    public function test_sesi_disetujui_tidak_bisa_dikoreksi_langsung_seperti_lab(): void
    {
        $this->terbitkan();

        $this->withHeaders($this->studio())->putJson("/api/studio/sesi/{$this->sesi->id}", $this->badan([50.0, 50.0, 50.0]) + [
            'alasan_koreksi' => 'Coba koreksi sesudah terbit, harus lewat tarik.',
        ])->assertUnprocessable();
    }

    public function test_approve_dari_studio_memakai_aturan_lab_nomor_wajib_lalu_terbit(): void
    {
        $this->withHeaders($this->studio())->postJson("/api/studio/sesi/{$this->sesi->id}/approve", [])
            ->assertUnprocessable()->assertJsonPath('kode', 'nomor_sertifikat_wajib');

        $this->withHeaders($this->studio())->postJson("/api/studio/sesi/{$this->sesi->id}/approve", [
            'nomor_sertifikat' => 'STUDIO/2026/001',
            'abaikan_peringatan' => true,
        ])->assertOk();

        $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $this->sesi->fresh()->status);
        $this->assertSame($this->pemilik->id, $this->sesi->fresh()->reviewed_by);
        $this->assertSame('STUDIO/2026/001', $this->sesi->certificate()->value('nomor'));
    }

    public function test_pengisi_lembar_tetap_tidak_boleh_menyetujui_sendiri(): void
    {
        $this->sesi->update(['teknisi_id' => $this->pemilik->id]);

        $this->withHeaders($this->studio())->postJson("/api/studio/sesi/{$this->sesi->id}/approve", [
            'nomor_sertifikat' => 'STUDIO/2026/002',
            'abaikan_peringatan' => true,
        ])->assertUnprocessable()->assertJsonPath('kode', 'pemisahan_wewenang');
    }

    public function test_tarik_sertifikat_dari_studio_membuka_sesi_kembali(): void
    {
        $sertifikat = $this->terbitkan();

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/tarik", [
            'alasan' => 'Angka titik pertama keliru, perlu dikoreksi.',
            'password' => 'salah-sandi',
        ])->assertUnprocessable()->assertJsonPath('kode', 'konfirmasi_sandi_salah');

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/tarik", [
            'alasan' => 'Angka titik pertama keliru, perlu dikoreksi.',
            'password' => 'sandi-akun-studio-1',
        ])->assertOk();

        $this->assertSame(Certificate::STATUS_DITARIK, $sertifikat->fresh()->status);
        $this->assertSame(CalibrationSession::STATUS_MENUNGGU_APPROVAL, $this->sesi->fresh()->status);
    }

    public function test_batalkan_sertifikat_dari_studio_wajib_alasan(): void
    {
        $sertifikat = $this->terbitkan();

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/batalkan", [])
            ->assertUnprocessable()->assertJsonValidationErrors('alasan');

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/batalkan", [
            'alasan' => 'Alat ternyata bukan milik pelanggan ini.',
        ])->assertOk();

        $this->assertSame(Certificate::STATUS_DIBATALKAN, $sertifikat->fresh()->status);
    }

    public function test_ubah_nomor_hanya_selagi_belum_terbit_dengan_jejak(): void
    {
        $sertifikat = $this->terbitkan();

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/nomor", [
            'nomor' => 'BARU/2026/009', 'alasan' => 'Salah ketik nomor.',
        ])->assertUnprocessable()->assertJsonPath('kode', 'nomor_sertifikat_terkunci');

        $lama = $sertifikat->nomor;
        $sertifikat->update(['status' => Certificate::STATUS_GAGAL]);

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/nomor", [
            'nomor' => 'BARU/2026/009',
        ])->assertUnprocessable()->assertJsonValidationErrors('alasan');

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/nomor", [
            'nomor' => 'BARU/2026/009-R1', 'alasan' => 'Salah ketik nomor.',
        ])->assertUnprocessable()->assertJsonPath('kode', 'nomor_sertifikat_tidak_valid');

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/nomor", [
            'nomor' => 'BARU/2026/009', 'alasan' => 'Salah ketik nomor.',
        ])->assertOk();

        $this->assertSame('BARU/2026/009', $sertifikat->fresh()->nomor);

        $log = AuditLog::query()->where('entity_type', 'certificates')->where('entity_id', $sertifikat->id)
            ->where('note', 'like', 'Studio, ubah nomor%')->firstOrFail();
        $this->assertSame($lama, $log->old_data['nomor']);
        $this->assertSame('BARU/2026/009', $log->new_data['nomor']);
        $this->assertSame($this->pemilik->id, $log->changed_by);
    }

    public function test_cetak_ulang_menolak_yang_belum_terbit_dan_wajib_alasan(): void
    {
        $sertifikat = $this->terbitkan();

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/cetak-ulang", [])
            ->assertUnprocessable()->assertJsonValidationErrors('alasan');

        $sertifikat->update(['status' => Certificate::STATUS_GAGAL]);

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/cetak-ulang", ['alasan' => 'Tanda tangan diganti.'])
            ->assertUnprocessable()->assertJsonPath('kode', 'cetak_ulang_ditolak');
    }

    public function test_cetak_ulang_sertifikat_terbit_berhasil(): void
    {
        $sertifikat = $this->terbitkan();

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$sertifikat->id}/cetak-ulang", ['alasan' => 'Tanda tangan diganti.'])
            ->assertOk();

        $this->assertSame($sertifikat->nomor, $sertifikat->fresh()->nomor);
    }

    public function test_edit_sertifikat_terbit_satu_klik_jadi_revisi_dengan_jejak_dan_pdf_baru(): void
    {
        Storage::fake('arsip');
        $asal = $this->terbitkan();
        $nomorAsal = $asal->nomor;
        $pemilikLama = $asal->snapshot['header']['owner'] ?? null;

        $form = $this->withHeaders($this->studio())->getJson("/api/studio/sertifikat/{$asal->id}/edit")
            ->assertOk()->assertJsonPath('data.bisa_diedit', true)->assertJsonPath('data.nomor', $nomorAsal);
        $this->assertSame($pemilikLama, $form->json('data.tercetak.pemilik'));

        // Tanpa perubahan: ditolak, tidak ada revisi kosong.
        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$asal->id}/edit", [
            'pemilik' => $pemilikLama ?? 'x',
        ])->assertUnprocessable();

        $r = $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$asal->id}/edit", [
            'nomor' => 'KOREKSI/2026/001', 'pemilik' => 'PT Nama Benar', 'merk' => 'Merk Benar', 'catatan' => 'Salah ketik nama.',
        ])->assertStatus(202);

        $baru = Certificate::query()->where('revision_of', $asal->id)->firstOrFail();
        $this->assertSame('KOREKSI/2026/001-R1', $baru->nomor);
        $this->assertSame(Certificate::STATUS_TERBIT, $baru->status);
        $this->assertNotNull($baru->pdf_path);
        Storage::disk('arsip')->assertExists($baru->pdf_path);
        $this->assertSame('PT Nama Benar', $baru->snapshot['header']['owner']);
        $this->assertSame('Merk Benar', $baru->snapshot['header']['manufacturer']);
        $this->assertSame('Salah ketik nama.', $baru->catatan_pelanggan);
        $this->assertSame($r->json('data.id'), $baru->id);

        // Yang lama TIDAK ditimpa.
        $asal->refresh();
        $this->assertSame($nomorAsal, $asal->nomor);
        $this->assertSame($pemilikLama, $asal->snapshot['header']['owner'] ?? null);
        $this->assertFalse($asal->bisaDiubahStatusnya());

        // Jejak: pelaku, lama -> baru, alasan bawaan.
        $log = AuditLog::query()->where('entity_type', 'certificates')->where('entity_id', $baru->id)
            ->where('note', 'like', 'Studio, edit sertifikat%')->firstOrFail();
        $this->assertSame($nomorAsal, $log->old_data['nomor']);
        $this->assertSame('KOREKSI/2026/001-R1', $log->new_data['nomor']);
        $this->assertSame('PT Nama Benar', $log->new_data['pemilik']);
        $this->assertSame($pemilikLama, $log->old_data['pemilik']);
        $this->assertSame($this->pemilik->id, $log->changed_by);
        $this->assertNotNull($log->created_at);
        $this->assertStringContainsString('Koreksi penulisan', $log->note);
        $this->assertTrue(AuditLog::query()->where('entity_type', 'certificates')->where('entity_id', $asal->id)
            ->where('note', 'like', 'Studio, edit sertifikat%')->exists());

        // Sertifikat yang sudah digantikan tidak bisa diedit lagi; yang diedit revisi terakhir.
        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$asal->id}/edit", ['merk' => 'Lagi'])
            ->assertUnprocessable();
    }

    public function test_edit_sertifikat_menolak_nomor_dipakai_dan_belum_terbit_dan_pelanggan_melihat_revisi(): void
    {
        Storage::fake('arsip');
        $asal = $this->terbitkan();

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$asal->id}/edit", [
            'nomor' => Certificate::nomorDasar($asal->nomor).'-R2',
        ])->assertUnprocessable();

        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$asal->id}/edit", ['merk' => 'Merk Satu'])
            ->assertStatus(202);

        // Satu-satunya yang "belum digantikan" (dibaca aplikasi pelanggan) adalah revisinya.
        $terbaru = Certificate::query()->where('organization_id', $asal->organization_id)->belumDigantikan()
            ->where('status', Certificate::STATUS_TERBIT)->pluck('nomor')->all();
        $this->assertSame([Certificate::nomorDasar($asal->nomor).'-R1'], $terbaru);

        $baru = Certificate::query()->where('revision_of', $asal->id)->firstOrFail();
        $baru->update(['status' => Certificate::STATUS_GAGAL]);
        $this->withHeaders($this->studio())->postJson("/api/studio/sertifikat/{$baru->id}/edit", ['merk' => 'Dua'])
            ->assertUnprocessable();
    }

    public function test_lab_lain_dijawab_404_untuk_semua_aksi(): void
    {
        $sertifikat = $this->terbitkan();

        $labLain = Organization::factory()->create();
        $penyerang = User::factory()->create([
            'organization_id' => $labLain->id,
            'role' => User::ROLE_SUPER_ADMIN,
            'status' => User::STATUS_AKTIF,
        ]);
        config(['studio.akun' => strtolower((string) $penyerang->email)]);
        $this->app['auth']->forgetGuards();
        $kepala = ['Authorization' => 'Bearer '.$penyerang->createToken('uji', ['studio'])->plainTextToken] + self::STUDIO;

        $sid = $this->sesi->id;
        $cid = $sertifikat->id;
        $alasan = ['alasan' => 'Percobaan lintas lab.', 'password' => 'x'];

        foreach ([
            ['putJson', "/api/studio/sesi/{$sid}", $this->badan([1, 2, 3]) + ['alasan_koreksi' => 'Percobaan lintas lab ya.']],
            ['postJson', "/api/studio/sesi/{$sid}/approve", ['nomor_sertifikat' => 'X/1']],
            ['patchJson', "/api/studio/sesi/{$sid}/admin", ['nomor_order' => 'Z']],
            ['postJson', "/api/studio/sertifikat/{$cid}/tarik", $alasan],
            ['postJson', "/api/studio/sertifikat/{$cid}/batalkan", $alasan],
            ['postJson', "/api/studio/sertifikat/{$cid}/revisi", $alasan + ['perubahan' => ['merk' => 'X']]],
            ['postJson', "/api/studio/sertifikat/{$cid}/nomor", $alasan + ['nomor' => 'Q/1']],
            ['postJson', "/api/studio/sertifikat/{$cid}/edit", $alasan + ['pemilik' => 'X']],
            ['getJson', "/api/studio/sertifikat/{$cid}/edit", []],
            ['postJson', "/api/studio/sertifikat/{$cid}/cetak-ulang", $alasan],
            ['getJson', "/api/studio/sertifikat/{$cid}", []],
        ] as [$metode, $url, $badan]) {
            $this->app['auth']->forgetGuards();
            $r = $this->withHeaders($kepala)->{$metode}($url, $badan);
            $this->assertSame(404, $r->getStatusCode(), "{$metode} {$url}: lab lain harus 404.");
        }

        $this->assertSame(Certificate::STATUS_TERBIT, $sertifikat->fresh()->status);
    }

    public function test_akun_lab_non_super_admin_dengan_token_studio_ditolak(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->admin->createToken('uji', ['studio'])->plainTextToken] + self::STUDIO)
            ->postJson("/api/studio/sesi/{$this->sesi->id}/approve", ['nomor_sertifikat' => 'A/1'])
            ->assertForbidden();
    }
}
