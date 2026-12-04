<?php

namespace Tests\Feature;

use App\Jobs\GenerateCertificate;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\TabelStandarTekanan as Tabel;
use App\Services\PenahananProfil;
use App\Support\TekananMentah as M;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Pasangan `ProfilDitahanTest` yang memakai DATA SEEDER (sesi contoh dari master
 * lab), bukan sesi kosong: ketujuh jenis alat yang ditahan memang punya sesi
 * nyata di sini, dan Tekanan hanya bisa dibuktikan lewat hasil hitung tersimpan
 * (penahanannya bersyarat dan dibaca dari jejak hasil).
 *
 * Dipisah dari kelas induknya karena seeder mengasumsikan organisasi 1 belum
 * dibuat oleh `setUp()`.
 */
class ProfilDitahanDataSeederTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $daftarAsli;

    protected function setUp(): void
    {
        parent::setUp();

        // Daftar NYATA dari berkas config — jangan diganti salinan.
        $this->daftarAsli = (require base_path('config/sertifikat.php'))['profil_ditahan'];
        config(['sertifikat.profil_ditahan' => $this->daftarAsli]);
    }

    /**
     * Lepas tahan 4 Des 2026 (keputusan pemilik): Timbangan kg, Proving Ring, dan
     * Picnometer tidak lagi ditahan; sesi contoh seeder mereka DISETUJUI penuh lewat
     * approve API (status `disetujui`, job terbit). Tahap 2 (4 Des 2026): Tekanan
     * juga dilepas (saklar `<profil>.versi_metode`, bawaan `terbesar`); tidak ada
     * sesi contoh seeder yang ditahan. Approve Tekanan di ketiga pintu dijaga
     * `LepasTahanTekananPistonBathTest`.
     */
    public function test_data_seeder_semua_jenis_alat_dilepas_bisa_disetujui_termasuk_tekanan(): void
    {
        Queue::fake();
        $this->seed(DatabaseSeeder::class);

        $registry = app(CalibrationProfileRegistry::class);
        $penahan = app(PenahananProfil::class);
        $perProfil = [];

        foreach (CalibrationSession::query()->with(['equipment', 'uncertaintyCalculations', 'certificate'])->get() as $sesi) {
            $kode = $registry->untukAlat($sesi->equipment)->kode();
            $varian = $kode === 'timbangan' ? ($sesi->spesifikasi_alat['varian_master'] ?? '?') : null;
            $perProfil[$kode.($varian !== null ? ":{$varian}" : '')][] = $penahan->periksa($sesi) !== null;
        }

        foreach (['timbangan:kg', 'timbangan:gram', 'timbangan:substitusi', 'proving_ring', 'picnometer'] as $kunci) {
            $this->assertArrayHasKey($kunci, $perProfil, "Seeder tidak punya sesi {$kunci}.");
            $this->assertNotContains(true, $perProfil[$kunci], "{$kunci} sudah dilepas 4 Des 2026, tapi masih ada sesi yang ditahan.");
        }

        // Tahap 2 (4 Des 2026): Tekanan tidak lagi ditahan log metode; tidak ada sesi seeder yang ditahan.
        foreach (['pressure_gauge', 'vacuum_gauge', 'differential_pressure'] as $kunci) {
            $this->assertArrayHasKey($kunci, $perProfil, "Seeder tidak punya sesi {$kunci}.");
        }

        foreach ($perProfil as $kunci => $hasil) {
            $this->assertNotContains(true, $hasil, "{$kunci} ikut tertahan.");
        }

        // Approve penuh satu sesi contoh tiap jenis alat yang dilepas.
        foreach (['timbangan' => 'kg', 'proving_ring' => null, 'picnometer' => null] as $kode => $varian) {
            $sesi = CalibrationSession::query()
                ->where('status', CalibrationSession::STATUS_MENUNGGU_APPROVAL)
                ->whereHas('equipment', fn ($q) => $q->where('nama_alat_kemampuan', $registry->untukKode($kode)->namaAlatKemampuan()))
                ->get()
                ->first(fn (CalibrationSession $s): bool => $varian === null || ($s->spesifikasi_alat['varian_master'] ?? null) === $varian);
            $this->assertNotNull($sesi, "Tidak ada sesi contoh {$kode} berstatus menunggu_approval.");

            $this->denganOrderNumber($sesi->id)->sebagaiPemeriksaLain($sesi)
                ->postJson("/api/calibrations/{$sesi->id}/approve", ['nomor_sertifikat' => $this->nomorUji(), 'abaikan_peringatan' => true])
                ->assertOk();

            $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sesi->fresh()->status, "{$kode} {$sesi->nomor_sesi}");
        }

        $this->assertCount(3, Queue::pushed(GenerateCertificate::class));
        $this->assertSame(0, AuditLog::query()->where('action', AuditLog::ACTION_PENERBITAN_DITAHAN)->count());

        // Validator Proving Ring tidak lagi memuat temuan `profil_ditahan`.
        $proving = CalibrationSession::query()
            ->where('status', '!=', CalibrationSession::STATUS_DISETUJUI)
            ->whereHas('equipment', fn ($q) => $q->where('nama_alat_kemampuan', $registry->untukKode('proving_ring')->namaAlatKemampuan()))
            ->first();

        if ($proving !== null) {
            $admin = User::query()->where('organization_id', $proving->organization_id)->where('role', User::ROLE_ADMIN)->firstOrFail();
            $validasi = $this->actingAs($admin, 'sanctum')->getJson("/api/calibrations/{$proving->id}/validasi")->assertOk();
            $this->assertNull(collect($validasi->json('data.temuan'))->firstWhere('konteks.penyimpangan', 'profil_ditahan'));
        }
    }

    /**
     * Keputusan pemilik 4 Des 2026 (tahap 2) menggantikan keputusan 28 Sep 2026: sesi Tekanan yang memicu
     * cacat master (DRUCK07G: T-1, T-2) tidak lagi ditahan menunggu P-1/P-2; approve berhasil, tanpa jejak
     * penahanan, dan Tekanan tetap tidak ditulis di config.
     */
    public function test_tekanan_yang_memicu_cacat_master_tidak_lagi_ditahan(): void
    {
        $this->seed(DatabaseSeeder::class);

        $sesi = CalibrationSession::query()
            ->whereHas('equipment', fn ($q) => $q->where('serial_number', 'DEMO-VG-07G-001'))
            ->firstOrFail();
        $this->assertEqualsCanonicalizing(['T-1', 'T-2'], $sesi->uncertaintyCalculations->first()->type_b_components['penyimpangan_terpicu']);

        Queue::fake();
        $this->denganOrderNumber($sesi->id)->sebagaiPemeriksaLain($sesi)
            ->postJson("/api/calibrations/{$sesi->id}/approve", ['nomor_sertifikat' => $this->nomorUji(), 'abaikan_peringatan' => true])
            ->assertOk();

        $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sesi->fresh()->status);
        $this->assertArrayNotHasKey('vacuum_gauge', $this->daftarAsli);
        $this->assertSame(0, AuditLog::query()->where('action', AuditLog::ACTION_PENERBITAN_DITAHAN)->count());
    }

    /**
     * Pratinjau dan simpan Tekanan DRUCK13G vakum (memicu T-2 dan T-11). Sejak tahap 2 (4 Des 2026)
     * sesinya tidak ditahan; titiknya bertanda "perlu dicek TM" di respons simpan.
     */
    public function test_pratinjau_dan_simpan_tekanan_vakum_tidak_ditahan_dan_bertanda(): void
    {
        $this->seed(DatabaseSeeder::class);
        $alat = Equipment::where('serial_number', 'DEMO-VG-07G-001')->firstOrFail();
        $teknisi = User::where('role', User::ROLE_TEKNISI)->where('status', User::STATUS_AKTIF)->firstOrFail();

        $badan = [
            'equipment_id' => $alat->id,
            'input_method' => 'manual',
            'tanggal_kalibrasi' => '2026-09-24',
            'suhu_awal' => 24.5, 'suhu_akhir' => 24.7,
            'kelembaban_awal' => 51, 'kelembaban_akhir' => 52,
            'measurements' => [
                ['titik_ukur' => '0', M::PERAN_UP => ['0', '0', '0'], M::PERAN_DOWN => ['0', '0', '0']],
                ['titik_ukur' => '100', M::PERAN_UP => ['99,8', '99,9', '99,8'], M::PERAN_DOWN => ['99,7', '99,7', '99,8']],
                ['titik_ukur' => '200', M::PERAN_UP => ['199,7', '199,6', '199,7'], M::PERAN_DOWN => ['199,6', '199,6', '199,7']],
            ],
            'spesifikasi_alat' => [M::KUNCI_SESI => [
                'varian' => Tabel::DRUCK13G, 'satuan' => 'Psi', 'tampilan' => M::TAMPILAN_ANALOG,
                'rasio_jarum' => '1/5', 'resolusi' => '1', 'kapasitas' => '200',
            ]],
        ];

        $this->actingAs($teknisi)->postJson('/api/calibrations/preview', $badan)->assertOk();

        $simpan = $this->actingAs($teknisi)->postJson('/api/calibrations', $badan)->assertCreated();
        $simpan->assertJsonPath('data.penerbitan_ditahan.ditahan', false);
        $simpan->assertJsonPath('data.titik.0.perlu_cek_tm', true);
        $this->assertEqualsCanonicalizing(['T-2', 'T-11'], $simpan->json('data.titik.0.penanda_metode.angka.penyimpangan_terpicu'));
        $this->assertGreaterThan(0, CalibrationSession::findOrFail($simpan->json('data.id'))->uncertaintyCalculations()->count());
    }
}
