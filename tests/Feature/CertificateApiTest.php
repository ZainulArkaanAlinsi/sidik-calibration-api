<?php

namespace Tests\Feature;

use App\Jobs\GenerateCertificate;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Services\BerkasPdfSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Endpoint mobile buat ngambil hasil dari alur approve → PDF: daftar sertifikat,
 * unduh PDF-nya, dan retry yang gagal generate.
 */
class CertificateApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $teknisi;

    private User $teknisiLain;

    private Equipment $alat;

    private Standard $standar;

    protected function setUp(): void
    {
        parent::setUp();

        // Disk privat tempat PDF sertifikat disimpen — dipalsuin biar test nggak
        // nyentuh filesystem beneran.
        Storage::fake('local');

        Organization::factory()->create();
        $this->admin = User::factory()->admin()->create();
        $this->teknisi = User::factory()->create();
        $this->teknisiLain = User::factory()->create();
        $this->alat = Equipment::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => EquipmentCategory::factory()->create(['kode' => 'panjang'])->id,
            'satuan' => 'mm', 'resolusi' => 0.01, 'toleransi' => 0.05,
        ]);
        $this->standar = Standard::factory()->create();
    }

    /** Bikin satu sertifikat terbit, atas nama teknisi tertentu. */
    private function terbitkanSertifikat(User $teknisi): Certificate
    {
        $this->actingAs($teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $this->alat->id,
            'standard_id' => $this->standar->id,
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => [50.02, 50.01, 50.03]]],
        ])->assertCreated();

        $sesi = CalibrationSession::latest('id')->firstOrFail();
        $sesi->update(['status' => CalibrationSession::STATUS_DISETUJUI]);
        (new GenerateCertificate($sesi->id, $this->admin->id))->handle();

        return $sesi->certificate()->firstOrFail();
    }

    public function test_teknisi_bisa_unduh_sertifikat_miliknya(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);

        $this->actingAs($this->teknisi)
            ->get("/api/certificates/{$sertifikat->id}/download")
            ->assertOk()
            // Slash di nomor (CAL/2026/07/0001) harus jadi strip di nama file.
            ->assertDownload('Sertifikat-'.str_replace('/', '-', $sertifikat->nomor).'.pdf');
    }

    public function test_unduh_jalur_cepat_kirim_content_length_etag_dan_isi_utuh(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        $isi = Storage::disk('arsip')->get($sertifikat->pdf_path);

        $r = $this->actingAs($this->teknisi)->get("/api/certificates/{$sertifikat->id}/download")->assertOk();

        $this->assertSame($isi, $r->streamedContent());
        $this->assertSame((string) strlen($isi), $r->headers->get('Content-Length'));
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $r->headers->get('Cache-Control'));
        $this->assertNotEmpty($r->headers->get('ETag'));
    }

    public function test_unduh_dengan_if_none_match_sama_dijawab_304(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        $etag = $this->actingAs($this->teknisi)->get("/api/certificates/{$sertifikat->id}/download")->headers->get('ETag');

        $this->actingAs($this->teknisi)
            ->get("/api/certificates/{$sertifikat->id}/download", ['If-None-Match' => $etag])
            ->assertStatus(304);

        // Berkas diganti (cetak ulang di path sama) -> ukuran beda -> ETag beda -> 200 penuh.
        Storage::disk('arsip')->put($sertifikat->pdf_path, '%PDF-1.4 '.str_repeat('x', 3000));
        $this->actingAs($this->teknisi)
            ->get("/api/certificates/{$sertifikat->id}/download", ['If-None-Match' => $etag])
            ->assertOk();
    }

    public function test_cetak_ulang_paksa_dengan_ukuran_sama_mengubah_etag(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        $sertifikat->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
        $etag = $this->actingAs($this->teknisi)->get("/api/certificates/{$sertifikat->id}/download")->headers->get('ETag');

        $isi = Storage::disk('arsip')->get($sertifikat->pdf_path);
        $this->assertNotNull(app(BerkasPdfSertifikat::class)->cetakUlang($sertifikat->fresh()));
        Storage::disk('arsip')->put($sertifikat->pdf_path, $isi); // ukuran identik

        $baru = $this->actingAs($this->teknisi)
            ->get("/api/certificates/{$sertifikat->id}/download", ['If-None-Match' => $etag])
            ->assertOk()->headers->get('ETag');
        $this->assertNotSame($etag, $baru);
    }

    public function test_unduh_berkas_raib_tetap_dibangun_ulang_dari_snapshot(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        Storage::disk('arsip')->delete($sertifikat->pdf_path);

        $r = $this->actingAs($this->teknisi)->get("/api/certificates/{$sertifikat->id}/download")->assertOk();

        $this->assertStringStartsWith('%PDF', $r->streamedContent());
        $this->assertTrue(Storage::disk('arsip')->exists($sertifikat->pdf_path));
    }

    public function test_unduh_berkas_rusak_bukan_pdf_dibangun_ulang(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        Storage::disk('arsip')->put($sertifikat->pdf_path, str_repeat('z', 4000));

        $r = $this->actingAs($this->teknisi)->get("/api/certificates/{$sertifikat->id}/download")->assertOk();

        $this->assertStringStartsWith('%PDF', $r->streamedContent());
    }

    public function test_teknisi_nggak_bisa_unduh_sertifikat_teknisi_lain(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisiLain);

        $this->actingAs($this->teknisi)
            ->getJson("/api/certificates/{$sertifikat->id}/download")
            ->assertNotFound();
    }

    public function test_admin_boleh_unduh_sertifikat_teknisi_manapun(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);

        $this->actingAs($this->admin)
            ->get("/api/certificates/{$sertifikat->id}/download")
            ->assertOk();
    }

    public function test_unduh_sertifikat_yang_belum_terbit_404(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        $sertifikat->update(['status' => Certificate::STATUS_GAGAL]);

        $this->actingAs($this->admin)
            ->getJson("/api/certificates/{$sertifikat->id}/download")
            ->assertNotFound();
    }

    public function test_sertifikat_organisasi_lain_nggak_bisa_diunduh(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);

        $orgLain = Organization::factory()->create();
        $adminLain = User::factory()->admin()->create(['organization_id' => $orgLain->id]);

        $this->actingAs($adminLain)
            ->getJson("/api/certificates/{$sertifikat->id}/download")
            ->assertNotFound();
    }

    public function test_daftar_sertifikat_teknisi_cuma_miliknya(): void
    {
        $milikSaya = $this->terbitkanSertifikat($this->teknisi);
        $this->terbitkanSertifikat($this->teknisiLain);

        $this->actingAs($this->teknisi)
            ->getJson('/api/certificates')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $milikSaya->id)
            ->assertJsonPath('data.0.pdf_url', route('certificates.download', $milikSaya));
    }

    public function test_admin_lihat_semua_sertifikat_di_organisasinya(): void
    {
        $this->terbitkanSertifikat($this->teknisi);
        $this->terbitkanSertifikat($this->teknisiLain);

        $this->actingAs($this->admin)
            ->getJson('/api/certificates')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_daftar_sertifikat_terisolasi_antar_organisasi(): void
    {
        $this->terbitkanSertifikat($this->teknisi);

        $orgLain = Organization::factory()->create();
        $adminLain = User::factory()->admin()->create(['organization_id' => $orgLain->id]);

        $this->actingAs($adminLain)
            ->getJson('/api/certificates')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_detail_sesi_nyertain_pdf_url_sertifikat(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);

        $this->actingAs($this->teknisi)
            ->getJson("/api/calibrations/{$sertifikat->calibration_session_id}")
            ->assertOk()
            ->assertJsonPath('data.certificate_id', $sertifikat->id)
            ->assertJsonPath('data.sertifikat.status', Certificate::STATUS_TERBIT)
            ->assertJsonPath('data.sertifikat.pdf_url', route('certificates.download', $sertifikat));
    }

    public function test_detail_sesi_tanpa_sertifikat_pdf_url_null(): void
    {
        $this->actingAs($this->teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $this->alat->id,
            'standard_id' => $this->standar->id,
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => [50.02, 50.01, 50.03]]],
        ])->assertCreated();
        $sesi = CalibrationSession::latest('id')->firstOrFail();

        // Sesi masih draft/menunggu — belum ada sertifikat sama sekali.
        $this->actingAs($this->teknisi)
            ->getJson("/api/calibrations/{$sesi->id}")
            ->assertOk()
            ->assertJsonPath('data.sertifikat', null);
    }

    /** Retry tidak boleh menahan admin selama PDF dirender di worker. */
    public function test_admin_retry_sertifikat_gagal_masuk_antrean(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        $sertifikat->update(['status' => Certificate::STATUS_GAGAL, 'pdf_path' => null]);

        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson("/api/certificates/{$sertifikat->id}/retry")
            ->assertOk()
            ->assertJsonPath('data.status', Certificate::STATUS_GAGAL)
            ->assertJsonPath('message', 'Sertifikat masuk antrean penerbitan.');

        // Status tidak dipindah sebelum worker mengambil job. Kalau worker
        // berhenti, tombol retry tetap terlihat alih-alih macet diam-diam.
        $this->assertNull($sertifikat->fresh()->pdf_path);

        Queue::assertPushed(GenerateCertificate::class, function (GenerateCertificate $job) use ($sertifikat): bool {
            return $job->calibrationSessionId === $sertifikat->calibration_session_id
                && $job->issuedBy === $this->admin->id;
        });
    }

    public function test_job_yang_habis_semua_percobaan_membuka_retry_lagi(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        $sertifikat->update(['status' => Certificate::STATUS_MENUNGGU_GENERATE]);

        (new GenerateCertificate($sertifikat->calibration_session_id, $this->admin->id))
            ->failed(new \RuntimeException('Worker kehabisan waktu.'));

        $this->assertSame(Certificate::STATUS_GAGAL, $sertifikat->fresh()->status);
    }

    public function test_retry_sertifikat_yang_udah_terbit_ditolak(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);

        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson("/api/certificates/{$sertifikat->id}/retry")
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_teknisi_nggak_boleh_retry(): void
    {
        $sertifikat = $this->terbitkanSertifikat($this->teknisi);
        $sertifikat->update(['status' => Certificate::STATUS_GAGAL]);

        $this->actingAs($this->teknisi)
            ->postJson("/api/certificates/{$sertifikat->id}/retry")
            ->assertForbidden();
    }
}
