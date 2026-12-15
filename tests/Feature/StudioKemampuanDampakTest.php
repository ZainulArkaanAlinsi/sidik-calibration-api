<?php

namespace Tests\Feature;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Support\HydrometerMentah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Dampak mengubah CMC dari Studio pada sesi yang sudah ada — PERILAKU NYATA, bukan harapan.
 *
 *  - `PUT /studio/kemampuan/{id}` TIDAK menulis `uncertainty_calculations` mana pun, dan
 *    melaporkan `dampak` (hitungan sesi belum disetujui yang akan membaca CMC baru).
 *  - `kalibrasi:hitung-ulang` pada sesi yang punya snapshot CMC (`SnapshotCmc`, direkam saat sesi dihitung)
 *    memakai snapshot itu: angka sesi/sertifikat lama TIDAK bergeser walau CMC diubah di Studio. Sesi lama
 *    tanpa snapshot dan bersertifikat ditolak kecuali `--tanpa-snapshot-cmc` (lalu menimpa dengan CMC sekarang,
 *    dengan PERINGATAN). Sertifikatnya sendiri tidak disentuh.
 *
 * Memakai Hydrometer: lantai CMC-nya dibaca dari `calibration_capabilities` (DB). Profil yang
 * lantainya dari tabel data acuan/JSON (mis. Dial Indicator) TIDAK terpengaruh sunting CMC di DB
 * untuk hitungannya — dicatat di `docs/perintah-frontend-studio-pengguna.md`.
 */
class StudioKemampuanDampakTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    /** @return array<string, mixed> */
    private function payload(Equipment $alat): array
    {
        return [
            'equipment_id' => $alat->id,
            'standard_id' => Standard::query()->value('id'),
            'input_method' => 'manual',
            'tanggal_kalibrasi' => '2025-09-04',
            'suhu_awal' => 20.4, 'suhu_akhir' => 20.5,
            'kelembaban_awal' => 56, 'kelembaban_akhir' => 55,
            'tekanan_awal' => 933.2, 'tekanan_akhir' => 933.1,
            'measurements' => [
                ['titik_ukur' => 0.610, 'hydro_massa' => [21.2727, 21.2726, 21.2856], 'hydro_suhu' => [20.6, 20.6, 20.6]],
                ['titik_ukur' => 0.625, 'hydro_massa' => [22.7483, 22.7446, 22.7491], 'hydro_suhu' => [20.6, 20.6, 20.6]],
                ['titik_ukur' => 0.650, 'hydro_massa' => [25.4602, 25.4608, 25.4621], 'hydro_suhu' => [20.7, 20.7, 20.7]],
            ],
            'spesifikasi_alat' => [
                'rentang_ukur' => '0.600-0.650',
                HydrometerMentah::KUNCI_SESI => [
                    'pakai_beban_tambahan' => true, 'beban_tambahan' => 54.0052, 'massa_udara' => 39.9327,
                    'tegangan_permukaan' => 17.5, 'satuan_tegangan' => 'mN/m',
                    'suhu_acuan_alat' => 15, 'suhu_acuan_faktor' => 20,
                    'diameter_stem' => [0.708, 0.710, 0.709], 'resolusi' => 0.0005, 'satuan_densitas' => 'g/ml',
                ],
            ],
        ];
    }

    /** @return array<int, float> titik_ke => U95 tersimpan */
    private function angkaTersimpan(int $sesiId): array
    {
        return DB::table('uncertainty_calculations')->where('calibration_session_id', $sesiId)
            ->orderBy('titik_ke')->pluck('ketidakpastian_diperluas', 'titik_ke')
            ->map(fn ($v): float => (float) $v)->all();
    }

    public function test_ubah_cmc_dilaporkan_dampaknya_dan_hitung_ulang_sesi_terbit_memakai_snapshot_tidak_bergeser(): void
    {
        $org = Organization::factory()->create();
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $org->id, 'kode' => 'densitas', 'nama' => 'Densitas']);
        $pita = null;

        foreach ([[1.10, 1.70, 0.00070], [0.60, 1.00, 0.00051]] as [$min, $maks, $cmc]) {
            $baris = CalibrationCapability::factory()->create([
                'organization_id' => $org->id, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Hydrometer',
                'range_min' => $min, 'range_max' => $maks, 'satuan' => 'g/mL', 'ketidakpastian_terbaik' => $cmc,
                'satuan_ketidakpastian' => 'g/mL', 'faktor_cakupan' => 2, 'metode' => 'SIDIK-IK-CAL-0525 (Metode Cuckcow)',
            ]);
            $pita = $min === 0.60 ? $baris : $pita;
        }

        $alat = Equipment::factory()->create([
            'organization_id' => $org->id, 'equipment_category_id' => $kategori->id,
            'nama_alat' => 'Hydrometer Alla France L50', 'nama_alat_kemampuan' => 'Hydrometer',
            'serial_number' => '350015', 'satuan' => 'g/ml', 'range_min' => 0.600, 'range_max' => 0.650, 'resolusi' => 0.0005,
        ]);
        Standard::factory()->create(['organization_id' => $org->id, 'nama' => 'Analytical Balance Fujitsu', 'satuan_ketidakpastian' => 'g']);
        $teknisi = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
        $pemilik = $this->akunLab($org, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');

        // Dua sesi pada alat yang sama: satu akan "terbit", satu tetap menunggu approval.
        $idTerbit = $this->actingAs($teknisi)->postJson('/api/calibrations', $this->payload($alat))->assertSuccessful()->json('data.id');
        $idMenunggu = $this->actingAs($teknisi)->postJson('/api/calibrations', $this->payload($alat))->assertSuccessful()->json('data.id');
        $this->app['auth']->forgetGuards();

        $sesiTerbit = CalibrationSession::findOrFail($idTerbit);
        Certificate::factory()->create(['organization_id' => $org->id, 'calibration_session_id' => $idTerbit]);
        DB::table('calibration_sessions')->where('id', $idTerbit)->update(['status' => CalibrationSession::STATUS_DISETUJUI]);

        $sebelum = $this->angkaTersimpan($idTerbit);
        $sebelumMenunggu = $this->angkaTersimpan($idMenunggu);
        $this->assertCount(3, $sebelum);

        // Lantai CMC baru jauh di atas semua U95 sekarang.
        $respons = $this->studio($pemilik, 'PUT', "/api/studio/kemampuan/{$pita->id}", [
            'ketidakpastian_terbaik' => 0.5, 'konfirmasi_lampiran' => true, 'alasan' => 'uji dampak CMC',
        ])->assertOk();

        // Dampak: hanya sesi belum disetujui pada alat bernama sama; yang disetujui TIDAK terhitung.
        $respons->assertJsonPath('dampak.sesi_belum_disetujui', 1)
            ->assertJsonPath('dampak.per_status.'.CalibrationSession::STATUS_MENUNGGU_APPROVAL, 1);

        // PUT tidak menyentuh angka tersimpan sama sekali.
        $this->assertSame($sebelum, $this->angkaTersimpan($idTerbit));
        $this->assertSame($sebelumMenunggu, $this->angkaTersimpan($idMenunggu));

        // G3: sesi TERBIT punya snapshot CMC (direkam saat dihitung), jadi hitung-ulang memakai CMC LAMA.
        $this->assertNotNull(CalibrationSession::findOrFail($idTerbit)->cmc_snapshot, 'snapshot direkam saat sesi dihitung');
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesiTerbit->nomor_sesi]])->assertSuccessful();
        $this->assertSame($sebelum, $this->angkaTersimpan($idTerbit), 'hitung ulang sesi lama tidak membaca CMC baru');

        // Sesi lama TANPA snapshot dan bersertifikat: ditolak, angka utuh (tidak dikarang, tidak jalan otomatis).
        DB::table('calibration_sessions')->where('id', $idTerbit)->update(['cmc_snapshot' => null]);
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesiTerbit->nomor_sesi]])
            ->expectsOutputToContain('TANPA snapshot CMC')
            ->assertFailed();
        $this->assertSame($sebelum, $this->angkaTersimpan($idTerbit));

        // Dengan sengaja (`--tanpa-snapshot-cmc`): perilaku lama, dry-run memperingatkan lalu eksekusi menimpa.
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesiTerbit->nomor_sesi], '--dry-run' => true, '--tanpa-snapshot-cmc' => true])
            ->expectsOutputToContain('PERINGATAN: sesi ini sudah punya sertifikat')
            ->assertSuccessful();
        $this->assertSame($sebelum, $this->angkaTersimpan($idTerbit));

        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesiTerbit->nomor_sesi], '--tanpa-snapshot-cmc' => true])
            ->expectsOutputToContain('PERINGATAN: sesi ini sudah punya sertifikat')
            ->assertSuccessful();

        $sesudah = $this->angkaTersimpan($idTerbit);

        foreach ($sesudah as $ke => $u) {
            $this->assertGreaterThanOrEqual(0.5, $u, "titik {$ke}: lantai CMC baru tidak terbaca");
            $this->assertGreaterThan($sebelum[$ke], $u);
        }

        // Sesi yang tidak dihitung ulang tetap utuh, dan sertifikatnya tetap terbit.
        $this->assertSame($sebelumMenunggu, $this->angkaTersimpan($idMenunggu));
        $this->assertSame(Certificate::STATUS_TERBIT, Certificate::where('calibration_session_id', $idTerbit)->value('status'));
    }

    /**
     * 11 Des 2026 - jalur Studio -> sesi BARU untuk CMC di tabel kemampuan (DB): sesi yang disimpan SESUDAH sunting CMC
     * memakai lantai baru, sesi lama tetap.
     *
     * Hitung tangan: pita 0,60-1,00 g/mL v1 = 0,00051; U_A = max(U_hitung, 0,00051) (titik 1 terlantai tepat 0,00051).
     * Pita jadi 0,0015 g/mL (di atas U_hitung tiap titik, dicek lewat prasyarat) -> sesi B: U95 = max(U_hitung, 0,0015)
     * = 0,0015 tepat, selisih = 0,0015 - U_A. Hanya U yang bergeser; koreksi tidak.
     */
    public function test_sesi_baru_sesudah_sunting_cmc_memakai_lantai_baru_dan_sesi_lama_tidak_bergeser(): void
    {
        $org = Organization::factory()->create();
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $org->id, 'kode' => 'densitas', 'nama' => 'Densitas']);
        $pita = null;

        foreach ([[1.10, 1.70, 0.00070], [0.60, 1.00, 0.00051]] as [$min, $maks, $cmc]) {
            $baris = CalibrationCapability::factory()->create([
                'organization_id' => $org->id, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Hydrometer',
                'range_min' => $min, 'range_max' => $maks, 'satuan' => 'g/mL', 'ketidakpastian_terbaik' => $cmc,
                'satuan_ketidakpastian' => 'g/mL', 'faktor_cakupan' => 2, 'metode' => 'SIDIK-IK-CAL-0525 (Metode Cuckcow)',
            ]);
            $pita = $min === 0.60 ? $baris : $pita;
        }

        $alat = Equipment::factory()->create([
            'organization_id' => $org->id, 'equipment_category_id' => $kategori->id,
            'nama_alat' => 'Hydrometer Alla France L50', 'nama_alat_kemampuan' => 'Hydrometer',
            'serial_number' => '350015', 'satuan' => 'g/ml', 'range_min' => 0.600, 'range_max' => 0.650, 'resolusi' => 0.0005,
        ]);
        Standard::factory()->create(['organization_id' => $org->id, 'nama' => 'Analytical Balance Fujitsu', 'satuan_ketidakpastian' => 'g']);
        $teknisi = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
        $pemilik = $this->akunLab($org, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');

        $idA = $this->actingAs($teknisi)->postJson('/api/calibrations', $this->payload($alat))->assertSuccessful()->json('data.id');
        $this->app['auth']->forgetGuards();
        $a = $this->angkaTersimpan($idA);
        $this->assertCount(3, $a);

        foreach ($a as $ke => $u) {
            $this->assertGreaterThanOrEqual(0.00051, $u + 1e-8, "titik {$ke}: tidak di bawah lantai v1");
            $this->assertLessThan(0.0015, $u, "titik {$ke}: prasyarat lantai baru mengikat");
        }

        $this->studio($pemilik, 'PUT', "/api/studio/kemampuan/{$pita->id}", [
            'ketidakpastian_terbaik' => 0.0015, 'konfirmasi_lampiran' => true, 'alasan' => 'uji jalur Studio ke sesi baru',
        ])->assertOk();

        $this->assertSame($a, $this->angkaTersimpan($idA), 'sesi lama tidak tersentuh oleh sunting CMC');

        $idB = $this->actingAs($teknisi)->postJson('/api/calibrations', $this->payload($alat))->assertSuccessful()->json('data.id');
        $this->app['auth']->forgetGuards();
        $b = $this->angkaTersimpan($idB);

        foreach ($b as $ke => $u) {
            $this->assertEqualsWithDelta(0.0015, $u, 1e-8, "titik {$ke}: lantai baru 0,0015 g/mL");
            $this->assertEqualsWithDelta(0.0015 - $a[$ke], $u - $a[$ke], 1e-8, "titik {$ke}: selisih = 0,0015 - U_A");
        }

        $this->assertSame($a, $this->angkaTersimpan($idA), 'sesi lama tetap sesudah sesi baru disimpan');
    }

    /**
     * G3 (12 Des 2026): sesi lama tidak boleh bergeser walau CMC diubah di Studio, sesi baru memakai CMC baru.
     * Angka e2e: Hydrometer pita 0,60-1,00 g/mL U95 0,00051 -> 0,0015.
     */
    public function test_hitung_ulang_sesi_lama_memakai_snapshot_dan_sesi_baru_memakai_cmc_baru(): void
    {
        $org = Organization::factory()->create();
        $kategori = EquipmentCategory::factory()->create(['organization_id' => $org->id, 'kode' => 'densitas', 'nama' => 'Densitas']);
        $pita = null;

        foreach ([[1.10, 1.70, 0.00070], [0.60, 1.00, 0.00051]] as [$min, $maks, $cmc]) {
            $baris = CalibrationCapability::factory()->create([
                'organization_id' => $org->id, 'equipment_category_id' => $kategori->id, 'nama_alat' => 'Hydrometer',
                'range_min' => $min, 'range_max' => $maks, 'satuan' => 'g/mL', 'ketidakpastian_terbaik' => $cmc,
                'satuan_ketidakpastian' => 'g/mL', 'faktor_cakupan' => 2, 'metode' => 'SIDIK-IK-CAL-0525 (Metode Cuckcow)',
            ]);
            $pita = $min === 0.60 ? $baris : $pita;
        }

        $alat = Equipment::factory()->create([
            'organization_id' => $org->id, 'equipment_category_id' => $kategori->id,
            'nama_alat' => 'Hydrometer Alla France L50', 'nama_alat_kemampuan' => 'Hydrometer',
            'serial_number' => '350015', 'satuan' => 'g/ml', 'range_min' => 0.600, 'range_max' => 0.650, 'resolusi' => 0.0005,
        ]);
        Standard::factory()->create(['organization_id' => $org->id, 'nama' => 'Analytical Balance Fujitsu', 'satuan_ketidakpastian' => 'g']);
        $teknisi = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
        $pemilik = $this->akunLab($org, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');

        $idLama = $this->actingAs($teknisi)->postJson('/api/calibrations', $this->payload($alat))->assertSuccessful()->json('data.id');
        $this->app['auth']->forgetGuards();
        $lama = $this->angkaTersimpan($idLama);
        $this->assertCount(3, $lama);

        foreach ($lama as $u) {
            $this->assertEqualsWithDelta(0.00051, $u, 1e-8, 'prasyarat: lantai v1 mengikat');
        }

        $snapshot = CalibrationSession::findOrFail($idLama)->cmc_snapshot;
        $this->assertSame(1, $snapshot['versi']);
        $this->assertContains($pita->id, array_column($snapshot['baris'], 'id'));

        $sesiLama = CalibrationSession::findOrFail($idLama);
        Certificate::factory()->create(['organization_id' => $org->id, 'calibration_session_id' => $idLama]);
        DB::table('calibration_sessions')->where('id', $idLama)->update(['status' => CalibrationSession::STATUS_DISETUJUI]);

        $this->studio($pemilik, 'PUT', "/api/studio/kemampuan/{$pita->id}", [
            'ketidakpastian_terbaik' => 0.0015, 'konfirmasi_lampiran' => true, 'alasan' => 'uji snapshot CMC',
        ])->assertOk();

        // Sesi lama dihitung ulang SESUDAH CMC diubah: angkanya tetap (snapshot), bukan 0,0015.
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$sesiLama->nomor_sesi]])->assertSuccessful();
        $this->assertSame($lama, $this->angkaTersimpan($idLama));

        // Sesi BARU memakai CMC yang baru.
        $idBaru = $this->actingAs($teknisi)->postJson('/api/calibrations', $this->payload($alat))->assertSuccessful()->json('data.id');
        $this->app['auth']->forgetGuards();

        foreach ($this->angkaTersimpan($idBaru) as $ke => $u) {
            $this->assertEqualsWithDelta(0.0015, $u, 1e-8, "titik {$ke}: sesi baru memakai CMC baru");
        }

        // Sesi baru juga membawa snapshot dengan nilai baru; sesi lama tetap membawa yang lama.
        $baruSnap = collect(CalibrationSession::findOrFail($idBaru)->cmc_snapshot['baris'])->firstWhere('id', $pita->id);
        $lamaSnap = collect(CalibrationSession::findOrFail($idLama)->cmc_snapshot['baris'])->firstWhere('id', $pita->id);
        $this->assertEqualsWithDelta(0.0015, (float) $baruSnap['ketidakpastian_terbaik'], 1e-12);
        $this->assertEqualsWithDelta(0.00051, (float) $lamaSnap['ketidakpastian_terbaik'], 1e-12);
    }
}
