<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\GayaCalculator;
use App\Services\Calibration\Profiles\ProvingRingProfile;
use App\Services\Calibration\TabelStandarGaya;
use App\Support\GayaMentah;
use App\Support\TataLetakSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * PARITAS Proving Ring: aplikasi lawan `Master Olah Data_Gaya_Profing Ring.xlsm` (10 titik 0-500 kgf, standar Load
 * Cell 3000 kN, enam bacaan dial per titik). Fixture `tests/Fixtures/paritas/proving-ring.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-batch11.py` dari nilai-cache workbook (rantai direkonstruksi; hash di fixture).
 *
 * Titik panggil: `ProvingRingProfile::hitungPerGrup()` (jalur pratinjau, simpan, `CalibrationValidator`, dan
 * `HitungUlangSesi`), pita CMC dari lampiran akreditasi yang sama dengan seeder produksi, hook cetak profil.
 *
 * SAMA: J, K, L tiap titik; Y = Z (koreksi standar 3000 kN nol); faktor kalibrasi AA; enam komponen budget, AC17, uc,
 * veff, k, U %, U kN; kolom cetak E/L/Q/V (nilai dan teks); k tercetak `2`; rata-rata faktor `L40` (nilai dan teks).
 *
 * SELISIH (B11-PR-n, `docs/paritas-batch11.md`):
 *  - B11-PR1 = W-1 (TM-4, G14): pita CMC. Master `AC22 = IF(Z3="Load Cell 5 kN"; S6; S5)` memilih pita 10-88 kN
 *            (0,22 kN) untuk standar 3000 kN, U95 tercetak `22.4` kgf (`P38`); aplikasi memilih pita 0-500 kgf
 *            (2,3 kgf = 0,022563 kN) dari kapasitas alat, U95 tercetak `2.3`. Sejak lepas tahan TM-4 (keputusan
 *            pemilik 4 Des 2026) saklar `proving_ring.pita_cmc` berbawaan `master`: bawaan kini SAMA (22.4);
 *            2,3 kgf tinggal pilihan `lampiran`.
 *
 * MENUNGGU: zero error dan misalignment dihitung tapi tidak dijumlahkan master (G8) - aplikasi meniru, nilainya diadu.
 */
#[Group('paritas')]
class ParitasProvingRingTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;
    use RefreshDatabase;

    /** @var list<array<string, mixed>>|null */
    private ?array $hitungan = null;

    /** @return array<string, mixed> */
    private static function wb(): array
    {
        return self::fixtureParitas('proving-ring')['workbook'];
    }

    /** @return array<string, mixed> */
    private static function blok(): array
    {
        $m = self::wb()['masukan'];
        $d = self::wb()['dasar'];
        $peta = [1 => '100kN', 2 => '3000kN', 3 => '5kN'];

        return [
            'satuan' => (string) $m['satuan_G15']['nilai'],
            'tipe_beban' => GayaMentah::ARAH_PUSH,
            'standar' => $peta[(int) self::nilai($m['kode_standar_Q23'])],
            'suhu_sertifikat_standar' => self::nilai($m['suhu_sertifikat_standar_G5']),
            'kapasitas' => self::nilai($m['kapasitas_E15']),
            'resolusi_uut' => self::nilai($m['resolusi_E16']),
            'resolusi_standar' => self::nilai($d['resolusi_standar_kn_K6']),
            'kapasitas_standar' => (float) $d['kapasitas_standar_teks_Z4']['nilai'],
            'preload_zero' => $m['preload_zero']['nilai'],
            'preload_max' => $m['preload_max']['nilai'],
            'misalignment' => $m['misalignment_mm']['nilai'],
            'kapasitas_dial_mm' => self::nilai($m['kapasitas_dial_mm_K14']),
            'resolusi_dial_mm' => self::nilai($m['resolusi_dial_mm_K15']),
        ];
    }

    private function alat(): Equipment
    {
        $org = Organization::factory()->create();
        $kat = EquipmentCategory::factory()->create(['organization_id' => $org->id, 'kode' => 'gaya', 'nama' => 'Gaya']);
        $nama = (new ProvingRingProfile)->namaAlatKemampuan();
        $lampiran = json_decode((string) file_get_contents(database_path('data/kemampuan-kalibrasi.json')), true, flags: JSON_THROW_ON_ERROR);

        foreach ($lampiran['kelompok_pengukuran'] as $kel) {
            foreach ($kel['alat'] as $a) {
                if ($a['nama_alat'] !== $nama) {
                    continue;
                }
                foreach ($a['rentang'] as $r) {
                    CalibrationCapability::factory()->create([
                        'organization_id' => $org->id, 'equipment_category_id' => $kat->id, 'nama_alat' => $nama,
                        'parameter' => $r['parameter'], 'range_min' => $r['min'], 'range_max' => $r['max'], 'satuan' => $r['satuan'],
                        'ketidakpastian_terbaik' => $r['ketidakpastian'], 'satuan_ketidakpastian' => $r['satuan_u'],
                        'faktor_cakupan' => 2, 'metode' => (string) $a['metode'],
                    ]);
                }
            }
        }

        return Equipment::factory()->create([
            'organization_id' => $org->id, 'equipment_category_id' => $kat->id, 'nama_alat' => $nama.' Uji Paritas',
            'nama_alat_kemampuan' => $nama, 'satuan' => self::blok()['satuan'], 'range_min' => 0,
            'range_max' => self::blok()['kapasitas'], 'resolusi' => self::blok()['resolusi_uut'],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function hitung(): array
    {
        if ($this->hitungan !== null) {
            return $this->hitungan;
        }

        $m = self::wb()['masukan'];
        $konteks = [
            'spesifikasi_alat' => [GayaMentah::KUNCI_SESI => self::blok()],
            'suhu_awal' => self::nilai($m['suhu_ruang_awal_E21']),
            'suhu_akhir' => self::nilai($m['suhu_ruang_akhir_F21']),
        ];
        $titik = array_map(static fn (array $t): array => [
            'titik_ke' => $t['titik_ke'], 'titik_ukur' => self::nilai($t['nominal_kgf']), 'pembacaan' => [], 'standard' => null,
            'konteks' => $konteks + ['bacaan' => array_map('floatval', $t['bacaan']['nilai'])],
        ], self::wb()['titik']);

        $hasil = (new ProvingRingProfile)->hitungPerGrup($titik, $this->alat());

        $this->assertNotNull($hasil);
        $this->assertSame([], $hasil['belum_dihitung']);
        $this->assertCount(10, $hasil['hitungan']);

        return $this->hitungan = $hasil['hitungan'];
    }

    private static function sesi(): CalibrationSession
    {
        return (new CalibrationSession)->forceFill(['spesifikasi_alat' => [GayaMentah::KUNCI_SESI => self::blok()]]);
    }

    public function test_faktor_ruangan_dan_rantai_tiap_titik_sama(): void
    {
        $this->assertSamaExcel(self::wb()['dasar']['faktor_ruangan_G52'], GayaCalculator::faktorRuangan(23.1), 'G52');

        foreach ($this->hitung() as $i => $h) {
            $ex = self::wb()['titik'][$i];
            $r = $h['type_b_components']['gaya_rantai'];
            $ke = $ex['titik_ke'];

            $this->assertSamaExcel($ex['J'], (float) $h['rata_rata'], "t{$ke} J");
            $this->assertSamaExcel($ex['K'], (float) $h['standar_deviasi'], "t{$ke} K");
            $this->assertSamaExcel($ex['Z'], (float) $h['titik_ukur'], "t{$ke} Z (Y = Z)");
            $this->assertSamaExcel($ex['W'], (float) $r['W_koreksi_standar_kn'], "t{$ke} W koreksi standar");
            if ($ex['L']['nilai'] !== null && $ke > 1) {
                $this->assertSamaExcel($ex['L'], (float) $r['L_rsd_persen'], "t{$ke} L RSD");
            }
            if ($ex['AA']['nilai'] !== null) {
                $this->assertSamaExcel($ex['AA'], (float) $h['koreksi'], "t{$ke} AA faktor kN/Div");
            } else {
                $this->assertNull($r['CF_faktor_kn_per_divisi'], "t{$ke}: master '-', aplikasi faktor null");
            }
        }
    }

    public function test_enam_komponen_budget_uc_veff_k_u_sama(): void
    {
        $b = self::wb()['budget'];
        $h = $this->hitung()[1];
        $jejak = $h['type_b_components'];
        $komponen = array_values(array_filter($jejak['komponen'] ?? [], static fn ($k): bool => is_array($k)));

        $this->assertSame('=SUM(AC9:AC14)', $b['rumus_AC17']);
        $this->assertSamaExcel($b['uc_AC18'], (float) $h['ketidakpastian_gabungan'], 'uc AC18');
        $this->assertSamaExcel($b['veff_AC19'], (float) $h['derajat_kebebasan_efektif'], 'veff AC19');
        $this->assertKSamaExcel($b['k_AC20'], (float) $h['faktor_cakupan_k'], 'k AC20');
        $this->assertUSamaExcel($b['U_persen_AC21'], (float) $jejak['gaya_budget']['u_persen'], 'U % AC21');
        $this->assertUSamaExcel($b['U_kn_AH21'], (float) $jejak['gaya_budget']['u_kn'], 'U kN AH21');

        foreach (array_slice($b['baris'], 0, 6) as $i => $baris) {
            $this->assertSamaExcel($baris['Z'], (float) $komponen[$i]['u'] * (float) $komponen[$i]['ci'], "komponen {$baris['nama']} (Z)");
        }
    }

    public function test_kolom_cetak_e_l_q_v_sama_nilai_dan_teks(): void
    {
        $profil = new ProvingRingProfile;
        $sesi = self::sesi();
        $cetak = $profil->cetakDalamSatuanAlat($sesi);
        $fmt = $profil->formatKolomSertifikat($sesi, 0.0);

        foreach ($this->hitung() as $i => $h) {
            $s = self::wb()['titik'][$i]['sertifikat'];
            $ke = $h['titik_ke'];
            $e = ($cetak['ubah'])((float) $h['titik_ukur'], $ke);

            $this->assertSamaExcel($s['E_standar_kgf'], $e, "t{$ke} E kgf");
            $nominal = self::nilai(self::wb()['titik'][$i]['nominal_kgf']);
            if (! $profil->titikDicetakSertifikat($sesi, $nominal, $ke)) {
                // Baris nol `E22:V22` disembunyikan master (format sel `0.0`); aplikasi juga tidak mencetaknya.
                $this->assertSame(0.0, $nominal, "t{$ke}: hanya titik nol yang dilewati");

                continue;
            }
            $this->assertSame($s['E_standar_kgf']['teks'], self::keTitik(TataLetakSertifikat::formatAngka($e, $fmt['standar'])), "t{$ke} teks E");
            $this->assertSamaExcel($s['L_uut_div'], (float) $h['rata_rata'], "t{$ke} L div");
            $this->assertSame($s['L_uut_div']['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['rata_rata'], $fmt['uut'])), "t{$ke} teks L");

            if ($s['Q_faktor']['nilai'] !== null) {
                $q = ($cetak['ubah'])((float) $h['koreksi'], $ke);
                $this->assertSamaExcel($s['Q_faktor'], $q, "t{$ke} Q kgf/Div");
                $this->assertSame($s['Q_faktor']['teks'], self::keTitik(TataLetakSertifikat::formatAngka($q, $fmt['koreksi'])), "t{$ke} teks Q");
                $this->assertSamaExcel($s['V_rsd'], (float) $h['type_b_components']['gaya_rantai']['L_rsd_persen'], "t{$ke} V RSD");
                $this->assertSame($s['V_rsd']['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $h['type_b_components']['gaya_rantai']['L_rsd_persen'], $fmt['sebaran'])), "t{$ke} teks V");
            }
        }

        $k = self::wb()['sertifikat']['k_U39'];
        $this->assertSame($k['format'], $fmt['k']);
        $this->assertSame($k['teks'], self::keTitik(TataLetakSertifikat::formatAngka((float) $this->hitung()[1]['faktor_cakupan_k'], $fmt['k'])), 'teks k U39');

        $faktor = [];
        foreach ($this->hitung() as $h) {
            if ($h['type_b_components']['gaya_rantai']['CF_faktor_kn_per_divisi'] !== null) {
                $faktor[] = ($cetak['ubah'])((float) $h['koreksi'], $h['titik_ke']);
            }
        }
        $rata = array_sum($faktor) / count($faktor);
        $this->assertSamaExcel(self::wb()['sertifikat']['rata_faktor_L40'], $rata, 'L40 rata-rata faktor');
        $this->assertSame(self::wb()['sertifikat']['rata_faktor_L40']['teks'], self::keTitik(TataLetakSertifikat::formatAngka($rata, '0.00')));
    }

    /**
     * B11-PR1 = W-1: master 22,4 kgf (pita 10-88 kN, `DATABASE!S5`). Dulu SELISIH (aplikasi 2,3 kgf, pita 0-500 kgf).
     * Lepas tahan TM-4 (keputusan pemilik 4 Des 2026): saklar `proving_ring.pita_cmc` berbawaan `master`, jadi
     * bawaan aplikasi kini SAMA dengan master; perilaku lama tetap tersedia sebagai pilihan `lampiran` (2,3 kgf).
     */
    public function test_b11_pr1_pita_cmc_bawaan_sama_master_22_4_kgf_pilihan_lampiran_2_3_kgf(): void
    {
        $b = self::wb()['budget'];
        $d = self::wb()['dasar'];
        $p38 = self::wb()['sertifikat']['u95_kgf_P38'];

        $this->assertSame('=IF(Z3="Load Cell 5 kN",DATABASE!S6,DATABASE!S5)', $b['rumus_AC22']);
        $this->assertSamaExcel($d['pita_cmc_S5_kn'], self::nilai($b['cmc_kn_AC22']), 'master memilih S5');
        $this->assertSame('22.4', $p38['teks']);

        $h = $this->hitung()[1];
        $u95Kgf = (float) $h['ketidakpastian_diperluas'] / TabelStandarGaya::faktorSatuan('kgf');
        $this->assertSamaExcel($d['pita_cmc_S5_kn'], (float) $h['ketidakpastian_diperluas'], 'bawaan = S5 (AC22) seperti master');
        $this->assertSame($p38['teks'], self::keTitik(TataLetakSertifikat::formatAngka($u95Kgf, '0.0')), 'bawaan tercetak = P38');

        // Pilihan `lampiran` (perilaku sebelum 4 Des): S6 0,022563 kN = 2,3 kgf, selisih nyata ~20 kgf dari master.
        $this->pakaiPenetapan(ProvingRingProfile::PARAMETER_PITA_CMC, 'lampiran', '2026-12-01');
        $hLampiran = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-05', function (): array {
            $this->hitungan = null;

            return $this->hitung()[1];
        });
        $this->hitungan = null;
        $u95Lampiran = (float) $hLampiran['ketidakpastian_diperluas'] / TabelStandarGaya::faktorSatuan('kgf');
        $this->assertSamaExcel($d['pita_cmc_S6_kn'], (float) $hLampiran['ketidakpastian_diperluas'], 'lampiran = S6 (0,022563 kN)');
        $this->assertSame('2.3', self::keTitik(TataLetakSertifikat::formatAngka($u95Lampiran, '0.0')));
        $this->assertGreaterThan(20.0, self::nilai($p38) - $u95Lampiran, 'selisih nyata ~20 kgf');
    }

    /** G8: zero error & misalignment dihitung, tidak dijumlahkan (keduanya sisi). */
    #[Group('menunggu-keputusan-tm')]
    public function test_zero_error_dan_misalignment_dihitung_di_luar_jumlah(): void
    {
        $b = self::wb()['budget'];
        $jejak = $this->hitung()[1]['type_b_components'];
        $luar = array_column($jejak['komponen_di_luar_jumlah'] ?? [], null, 'sumber');

        $this->assertSamaExcel($b['baris'][6]['N'], (float) ($luar['zero_error']['u'] ?? -1), 'zero error N15');
        $this->assertSamaExcel($b['baris'][7]['N'], (float) ($luar['misalignment']['u'] ?? -1), 'misalignment N16');
    }
}
