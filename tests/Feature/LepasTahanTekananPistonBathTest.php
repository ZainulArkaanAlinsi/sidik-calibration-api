<?php

namespace Tests\Feature;

use App\Filament\Resources\CalibrationSessions\Pages\ListCalibrationSessions;
use App\Jobs\GenerateCertificate;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\UncertaintyCalculation;
use App\Models\User;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\Enclosure\BathProfile;
use App\Support\PenandaMetode;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * Lepas tahan tahap 2 (keputusan pemilik 4 Des 2026): Tekanan (P-1/P-2/P-11), Piston (G-2/G-7/G-8), dan Bath (TM-8)
 * tidak lagi ditahan. Angkanya dipilih saklar `parameter_metode` dengan bawaan `terbesar` (U95 = max dua versi),
 * titik yang bergantung pada pertanyaan TM ditandai `penanda_metode` + kolom `perlu_cek_tm` (bisa disaring Studio),
 * dan hasil tersimpan yang dihitung dengan pilihan lain ditahan sebagai hasil basi sampai dihitung ulang.
 */
class LepasTahanTekananPistonBathTest extends TestCase
{
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const TEKANAN = ['DEMO-DP-ADT-001', 'DEMO-PG-13G-001', 'DEMO-VG-07G-001'];

    private const PISTON = ['DEMO-PP-FIX-001', 'DEMO-BD-GRD-001', 'DEMO-DS-FIX-001'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        // Penyetuju yang bukan pengisi lembar sesi contoh (pemisahan wewenang).
        $this->admin = User::factory()->create(['organization_id' => 1, 'role' => User::ROLE_ADMIN, 'status' => User::STATUS_AKTIF]);
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    private function sesi(string $nomor): CalibrationSession
    {
        $sesi = CalibrationSession::where('nomor_sesi', $nomor)->firstOrFail();
        $sesi->forceFill(['status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL, 'nomor_order' => 'ORD/UJI/'.$sesi->id])->save();

        return $sesi->fresh();
    }

    private function penahan(CalibrationSession $sesi): array
    {
        $sesi = $sesi->fresh();

        return app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment)->penahanTerbit($sesi);
    }

    private function hitungUlang(CalibrationSession $sesi, ?string $kunci = null, ?string $pilihan = null): CalibrationSession
    {
        ParameterKeputusanMetode::lupakan();

        if ($kunci !== null) {
            $this->pakaiPenetapan($kunci, (string) $pilihan, '2000-01-01');
        }

        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesi->id]])->assertSuccessful();
        ParameterKeputusanMetode::lupakan();

        return $sesi->fresh();
    }

    private function setujuiApi(CalibrationSession $sesi, string $nomor): void
    {
        Queue::fake();
        $respons = $this->actingAs($this->admin, 'sanctum')->postJson("/api/calibrations/{$sesi->id}/approve", [
            'nomor_sertifikat' => $nomor,
            'abaikan_peringatan' => true,
        ]);
        $this->assertSame(200, $respons->status(), $sesi->nomor_sesi.': '.$respons->getContent());
        $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sesi->fresh()->status);
    }

    private function terbitkanJob(CalibrationSession $sesi, string $nomor): void
    {
        Notification::fake();
        (new GenerateCertificate($sesi->id, $this->admin->id, null, $nomor))->handle();
        $sertifikat = $sesi->certificate()->sole();
        $this->assertNotSame(Certificate::STATUS_GAGAL, $sertifikat->status, $sesi->nomor_sesi);
    }

    // ------------------------------------------------------------------ Tekanan

    public function test_tekanan_tiga_sesi_contoh_lolos_ketiga_pintu_dengan_u95_terbesar_dan_bertanda(): void
    {
        foreach (self::TEKANAN as $i => $nomor) {
            $sesi = $this->sesi($nomor);
            $this->assertSame([], $this->penahan($sesi), "{$nomor}: tidak lagi ditahan log metode");
            $this->assertGreaterThan(0, $sesi->uncertaintyCalculations()->count(), $nomor);

            foreach ($sesi->uncertaintyCalculations as $baris) {
                $penanda = PenandaMetode::baca($baris->type_b_components);
                $this->assertSame('terbesar', $penanda['pilihan'], $nomor);
                $this->assertSame('terbesar', $penanda['sumber_default'], $nomor);
                $this->assertTrue($penanda['perlu_cek_tm'], "{$nomor}: sesi memicu cacat master, bertanda");
                $this->assertTrue($baris->perlu_cek_tm, "{$nomor}: kolom perlu_cek_tm terisi dari jejak");
                $this->assertNotSame([], $penanda['angka']['penyimpangan_terpicu'], $nomor);
                $this->assertEqualsWithDelta(
                    max($penanda['angka']['u95_master'], $penanda['angka']['u95_benar']),
                    (float) $baris->ketidakpastian_diperluas,
                    1e-8,
                    "{$nomor} titik {$baris->titik_ke}: U95 = max(master, benar)",
                );
            }

            if ($i < 2) {
                // Pintu 1 (approve API) lalu pintu 3 (job penerbitan).
                $this->setujuiApi($sesi, 'UJI/LT2/T'.$i);
            } else {
                // Pintu 2: tombol Setujui panel.
                Livewire::actingAs($this->admin)
                    ->test(ListCalibrationSessions::class)
                    ->callAction(TestAction::make('approve')->table($sesi), ['nomor_sertifikat' => 'UJI/LT2/T'.$i, 'abaikan_peringatan' => true]);
                $this->assertSame(CalibrationSession::STATUS_DISETUJUI, $sesi->fresh()->status, "{$nomor}: panel menyetujui");
            }

            $this->terbitkanJob($sesi, 'UJI/LT2/T'.$i);
        }
    }

    public function test_saklar_tekanan_pilihan_benar_dan_master_mengikuti_versinya_lalu_basi_ditahan(): void
    {
        $kunci = 'vacuum_gauge.versi_metode';
        $sesi = $this->sesi('DEMO-VG-07G-001');
        $terbesar = $sesi->uncertaintyCalculations->sortBy('titik_ke')->values();

        $benar = $this->hitungUlang($sesi, $kunci, 'benar')->uncertaintyCalculations->sortBy('titik_ke')->values();
        foreach ($benar as $i => $b) {
            $p = PenandaMetode::baca($b->type_b_components);
            $this->assertSame(['benar', 'benar'], [$p['pilihan'], $p['sumber_u95']]);
            $this->assertNull($p['sumber_default']);
            $this->assertEqualsWithDelta($p['angka']['u95_benar'], (float) $b->ketidakpastian_diperluas, 1e-8);
            $this->assertEqualsWithDelta($p['angka']['koreksi_benar'], (float) $b->koreksi, 1e-8);
            $this->assertEqualsWithDelta((float) $b->type_b_components['tekanan_budget']['k'], (float) $b->faktor_cakupan_k, 1e-8);
            $this->assertGreaterThanOrEqual((float) $b->ketidakpastian_diperluas - 1e-12, (float) $terbesar[$i]->ketidakpastian_diperluas);
        }

        // Hasil tersimpan `benar` sementara bawaan `terbesar`: basi, ditahan di approve API.
        $this->assertSame([CalibrationProfile::KODE_HASIL_BASI_SAKLAR], array_column($this->penahan($sesi), 'penyimpangan'));
        Queue::fake();
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/calibrations/{$sesi->id}/approve", [
            'nomor_sertifikat' => 'UJI/LT2/B1', 'abaikan_peringatan' => true,
        ])->assertStatus(422)->assertJsonPath('kode', 'profil_ditahan');

        $master = $this->hitungUlang($sesi, $kunci, 'master')->uncertaintyCalculations->sortBy('titik_ke')->values();
        foreach ($master as $i => $m) {
            $p = PenandaMetode::baca($m->type_b_components);
            $this->assertSame(['master', 'master'], [$p['pilihan'], $p['sumber_u95']]);
            $this->assertEqualsWithDelta($p['angka']['u95_master'], (float) $m->ketidakpastian_diperluas, 1e-8);
            $this->assertEqualsWithDelta($p['angka']['koreksi_master'], (float) $m->koreksi, 1e-8);
            $this->assertEqualsWithDelta((float) $m->type_b_components['versi_master']['k'], (float) $m->faktor_cakupan_k, 1e-8);
            $this->assertEqualsWithDelta($p['angka']['koreksi_master'], (float) $m->type_b_components['tekanan_rantai']['koreksi_up_tampil'], 1e-12, 'kolom cetak UP versi master');
            $this->assertGreaterThanOrEqual((float) $m->ketidakpastian_diperluas - 1e-12, (float) $terbesar[$i]->ketidakpastian_diperluas);
        }

        // Kembali ke bawaan: penahanan lepas.
        $this->hitungUlang($sesi);
        $this->assertSame([], $this->penahan($sesi));
    }

    /** Baris tersimpan sebelum 4 Des 2026: tanpa penanda, dihitung `benar`. */
    private function sesiTekananLama(string $nomor, bool $tanpaTerpicu = false): CalibrationSession
    {
        $sesi = $this->hitungUlang($this->sesi($nomor), 'vacuum_gauge.versi_metode', 'benar');

        foreach ($sesi->uncertaintyCalculations as $baris) {
            $jejak = $baris->type_b_components;
            unset($jejak[PenandaMetode::KUNCI]);
            if ($tanpaTerpicu) {
                unset($jejak['penyimpangan_terpicu']);
            }
            $baris->type_b_components = $jejak;
            $baris->save();
        }

        return $sesi->fresh();
    }

    /**
     * Temuan peninjau PR #331 (1): baris lama sesi yang memicu cacat yang dulu menahan terbit (DRUCK07G: T-1, T-2)
     * SELALU basi, walau U95 master tidak lebih besar (di sini dua versi sama di lantai CMC). Keputusan pemilik
     * 4 Des 2026: penanda harus terlihat di Studio, jadi sesi wajib dihitung ulang dulu.
     */
    public function test_tekanan_baris_lama_tanpa_penanda_yang_memicu_cacat_selalu_basi(): void
    {
        $sesi = $this->sesiTekananLama('DEMO-VG-07G-001');
        $this->assertFalse($sesi->uncertaintyCalculations->contains(
            static fn (UncertaintyCalculation $b): bool => (float) $b->type_b_components['versi_master']['u95'] > (float) $b->type_b_components['tekanan_budget']['u95'],
        ), 'prasyarat: versi master tidak lebih besar');
        $this->assertFalse($sesi->uncertaintyCalculations->first()->perlu_cek_tm, 'tanpa penanda = kolom false');

        $butir = $this->penahan($sesi);
        $this->assertSame([CalibrationProfile::KODE_HASIL_BASI_SAKLAR], array_column($butir, 'penyimpangan'));
        $this->assertSame('benar_tanpa_penanda', $butir[0]['konteks']['pilihan_tersimpan']);

        $sesi = $this->hitungUlang($sesi);
        $this->assertSame([], $this->penahan($sesi));
        $this->assertTrue($sesi->uncertaintyCalculations->first()->perlu_cek_tm, 'sesudah hitung ulang penanda tertulis');
    }

    /**
     * Temuan peninjau PR #331 (2): baris lama tanpa kunci `penyimpangan_terpicu` membaca pemicu dari varian
     * (`penyimpanganTerpicu`), bukan dianggap kosong. Dengan saklar `master` baris itu basi.
     */
    public function test_tekanan_baris_lama_tanpa_kunci_terpicu_dibaca_dari_varian_pada_saklar_master(): void
    {
        $sesi = $this->sesiTekananLama('DEMO-VG-07G-001', tanpaTerpicu: true);
        $this->assertArrayNotHasKey('penyimpangan_terpicu', $sesi->uncertaintyCalculations->first()->type_b_components);

        $this->pakaiPenetapan('vacuum_gauge.versi_metode', 'master', '2000-01-01');
        $butir = $this->penahan($sesi);
        $this->assertSame([CalibrationProfile::KODE_HASIL_BASI_SAKLAR], array_column($butir, 'penyimpangan'));
        $this->assertSame('master', $butir[0]['konteks']['pilihan_sekarang']);
        $this->assertSame('benar_tanpa_penanda', $butir[0]['konteks']['pilihan_tersimpan']);
    }

    // ------------------------------------------------------------------ Piston

    public function test_piston_sesi_contoh_tidak_memicu_tidak_bertanda_dan_terbit(): void
    {
        foreach (self::PISTON as $i => $nomor) {
            $sesi = $this->sesi($nomor);
            $this->assertSame([], $this->penahan($sesi), $nomor);

            foreach ($sesi->uncertaintyCalculations as $baris) {
                $p = PenandaMetode::baca($baris->type_b_components);
                $this->assertSame('terbesar', $p['pilihan'], $nomor);
                $this->assertFalse($p['perlu_cek_tm'], "{$nomor}: G-2/G-7/G-8 tidak terpicu");
                $this->assertFalse($baris->perlu_cek_tm, $nomor);
                $this->assertEqualsWithDelta(
                    max($p['angka']['u95_master'], $p['angka']['u95_benar']),
                    (float) $baris->ketidakpastian_diperluas,
                    1e-8,
                    $nomor,
                );
            }

            $this->setujuiApi($sesi, 'UJI/LT2/P'.$i);
            $this->terbitkanJob($sesi, 'UJI/LT2/P'.$i);
        }
    }

    public function test_saklar_piston_pilihan_benar_dan_master_mengikuti_versinya(): void
    {
        $kunci = 'piston_pipette.versi_metode';
        $sesi = $this->sesi('DEMO-PP-FIX-001');

        foreach (['benar' => 'u95_benar', 'master' => 'u95_master'] as $pilihan => $angka) {
            foreach ($this->hitungUlang($sesi, $kunci, $pilihan)->uncertaintyCalculations as $b) {
                $p = PenandaMetode::baca($b->type_b_components);
                $this->assertSame([$pilihan, $pilihan], [$p['pilihan'], $p['sumber_u95']]);
                $this->assertEqualsWithDelta($p['angka'][$angka], (float) $b->ketidakpastian_diperluas, 1e-8, $pilihan);
            }

            $this->assertSame([CalibrationProfile::KODE_HASIL_BASI_SAKLAR], array_column($this->penahan($sesi), 'penyimpangan'), $pilihan);
        }
    }

    // ------------------------------------------------------------------ Bath

    /** Sesi contoh Oven (grid lengkap) dijadikan Bath; dihitung ulang dengan profil Bath. */
    private function sesiBath(): CalibrationSession
    {
        $sesi = $this->sesi('2406.25.AI');
        $sesi->equipment->forceFill(['nama_alat' => 'Bath', 'nama_alat_kemampuan' => 'Bath'])->save();
        $sesi = $this->hitungUlang($sesi->fresh());
        $this->assertInstanceOf(BathProfile::class, app(CalibrationProfileRegistry::class)->untukAlat($sesi->equipment));
        $this->assertGreaterThan(0, $sesi->uncertaintyCalculations()->count());

        return $sesi;
    }

    /** @return array<string, mixed>|null */
    private static function komponen(UncertaintyCalculation $b, string $sumber): ?array
    {
        return collect($b->type_b_components)->firstWhere('sumber', $sumber);
    }

    public function test_bath_bawaan_terbesar_bertanda_dan_lolos_approve_lalu_pilihan_lain_mengikuti_rumusnya(): void
    {
        $sesi = $this->sesiBath();
        $this->assertSame([], $this->penahan($sesi), 'Bath tidak lagi ditahan config');

        foreach ($sesi->uncertaintyCalculations as $b) {
            $p = PenandaMetode::baca($b->type_b_components);
            $this->assertSame(BathProfile::KUNCI_RADIASI_PEMBEBANAN, $p['parameter']);
            $this->assertSame('terbesar', $p['pilihan']);
            $this->assertTrue($p['perlu_cek_tm']);
            $this->assertTrue($b->perlu_cek_tm);
            $this->assertEqualsWithDelta(max($p['angka']['u95_aturan_jenis_lain'], $p['angka']['u95_nol_master_12nov']), (float) $b->ketidakpastian_diperluas, 1e-8);
            $this->assertGreaterThanOrEqual($p['angka']['u_hitung_nol_master_12nov'], $p['angka']['u_hitung_aturan_jenis_lain'], 'u nol tidak pernah lebih besar');
            // Temuan peninjau PR #331 (3a): versi master yang bisa dihitung (aturan nol 12 Nov) tidak pernah
            // melebihi angka terbit.
            $this->assertGreaterThanOrEqual($p['angka']['u95_nol_master_12nov'] - 1e-12, (float) $b->ketidakpastian_diperluas);
            // (3b): data standar 2026 belum ada, U95 master per baris belum bisa dihitung ulang: alasan ragu terlihat.
            $this->assertContains(BathProfile::RAGU_DATA_STANDAR_2026, $p['ragu']);
            $this->assertNotNull(collect($b->type_b_components)->firstWhere('sumber', 'parameter_metode'), 'jejak parameter_metode Bath');
        }

        // Pilihan nol master 12 Nov: radiasi & pembebanan u = 0, U95 = versi nol.
        foreach ($this->hitungUlang($sesi, BathProfile::KUNCI_RADIASI_PEMBEBANAN, 'nol_master_12nov')->uncertaintyCalculations as $b) {
            $p = PenandaMetode::baca($b->type_b_components);
            $this->assertSame('nol_master_12nov', $p['sumber_u95']);
            $this->assertSame(0.0, (float) self::komponen($b, 'efek_radiasi')['u_baku']);
            $this->assertSame(0.0, (float) self::komponen($b, 'efek_pembebanan')['u_baku']);
            $this->assertEqualsWithDelta($p['angka']['u95_nol_master_12nov'], (float) $b->ketidakpastian_diperluas, 1e-8);
        }
        $this->assertSame([CalibrationProfile::KODE_HASIL_BASI_SAKLAR], array_column($this->penahan($sesi), 'penyimpangan'));

        // Pilihan aturan jenis lain: radiasi > 0, U95 = versi jenis lain.
        foreach ($this->hitungUlang($sesi, BathProfile::KUNCI_RADIASI_PEMBEBANAN, 'aturan_jenis_lain')->uncertaintyCalculations as $b) {
            $p = PenandaMetode::baca($b->type_b_components);
            $this->assertSame('aturan_jenis_lain', $p['sumber_u95']);
            $this->assertGreaterThan(0.0, (float) self::komponen($b, 'efek_radiasi')['u_baku']);
            $this->assertEqualsWithDelta($p['angka']['u95_aturan_jenis_lain'], (float) $b->ketidakpastian_diperluas, 1e-8);
        }

        // Kembali ke bawaan, lalu approve API dan job.
        $sesi = $this->hitungUlang($sesi);
        $this->assertSame([], $this->penahan($sesi));
        $this->setujuiApi($sesi, 'UJI/LT2/BATH');
        $this->terbitkanJob($sesi, 'UJI/LT2/BATH');
    }

    public function test_bath_baris_lama_tanpa_penanda_ditahan_sampai_dihitung_ulang(): void
    {
        $sesi = $this->sesiBath();

        foreach ($sesi->uncertaintyCalculations as $b) {
            $b->type_b_components = array_values(array_filter(
                $b->type_b_components,
                static fn (array $k): bool => ($k['sumber'] ?? null) !== PenandaMetode::KUNCI,
            ));
            $b->save();
        }

        $butir = $this->penahan($sesi);
        $this->assertSame([CalibrationProfile::KODE_HASIL_BASI_SAKLAR], array_column($butir, 'penyimpangan'));
        $this->assertSame('aturan_jenis_lain', $butir[0]['konteks']['pilihan_tersimpan']);

        $this->hitungUlang($sesi);
        $this->assertSame([], $this->penahan($sesi));
    }

    // ------------------------------------------------------------------ API

    public function test_api_menampilkan_penanda_dan_menyaring_sesi_perlu_cek_tm(): void
    {
        $tekanan = $this->sesi('DEMO-VG-07G-001');
        $piston = $this->sesi('DEMO-PP-FIX-001');

        $detail = $this->actingAs($this->admin, 'sanctum')->getJson("/api/calibrations/{$tekanan->id}")->assertOk();
        $this->assertTrue($detail->json('data.titik.0.perlu_cek_tm'));
        $this->assertSame('vacuum_gauge.versi_metode', $detail->json('data.titik.0.penanda_metode.parameter'));
        $this->assertNotSame([], $detail->json('data.titik.0.penanda_metode.ragu'));

        $ya = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/calibrations?perlu_cek_tm=1&per_page=50')->assertOk()->json('data'))->pluck('id');
        $tidak = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/calibrations?perlu_cek_tm=0&per_page=50')->assertOk()->json('data'))->pluck('id');

        $this->assertContains($tekanan->id, $ya);
        $this->assertNotContains($piston->id, $ya);
        $this->assertContains($piston->id, $tidak);
        $this->assertNotContains($tekanan->id, $tidak);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/calibrations?perlu_cek_tm=apa')->assertStatus(422);
    }
}
