<?php

namespace Tests\Feature;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\Profiles\ProvingRingProfile;
use App\Services\Calibration\TabelStandarGaya;
use App\Support\GayaMentah;
use App\Support\TataLetakSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * Saklar `proving_ring.pita_cmc` (TM-4 / G14), keputusan pemilik 4 Des 2026: Proving Ring
 * dilepas dari `profil_ditahan` dengan bawaan setara workbook master.
 *
 * Sampel: `tests/Fixtures/paritas/proving-ring.json` (PR #328, nilai-cache
 * `Master Olah Data_Gaya_Profing Ring.xlsm`: alat 500 kgf, standar Load Cell 3000 kN).
 *
 *  - `master` (bawaan): lantai CMC dipilih dari STANDAR, `PERHITUNGAN U95%!AC22
 *    =IF(Z3="Load Cell 5 kN",DATABASE!S6,DATABASE!S5)` = S5 0,22 kN, U95 tercetak
 *    `SERTIFIKAT!P38` 22,4 kgf. Budget tidak berubah.
 *  - `lampiran`: pita dari kapasitas alat (perilaku kode lama) = S6 0,022563 kN, `2.3` kgf.
 *  - `beban_alat`: Daya Baca Standar `((K6/K4)*100/2)/akar 3` alih-alih `N11 = ((K6/Z4)*100)/2`
 *    dibagi akar 3; lima komponen lain sama dengan master; U95 tercetak 6,1 kgf.
 *
 * Angka harapan dari SEL master (fixture) dan dari rumus sel itu, bukan dari aplikasi.
 */
class ParameterMetodeProvingRingTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;
    use RefreshDatabase;

    private const KUNCI = ProvingRingProfile::PARAMETER_PITA_CMC;

    private const BERLAKU = '2026-12-05';

    private const SESUDAH = '2026-12-06';

    protected function setUp(): void
    {
        parent::setUp();
        ParameterKeputusanMetode::lupakan();
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function wb(): array
    {
        return self::fixtureParitas('proving-ring')['workbook'];
    }

    /** @return array<string, mixed> */
    private static function blok(?string $standar = null): array
    {
        $m = self::wb()['masukan'];
        $d = self::wb()['dasar'];
        $peta = [1 => '100kN', 2 => '3000kN', 3 => '5kN'];

        return [
            'satuan' => (string) $m['satuan_G15']['nilai'],
            'tipe_beban' => GayaMentah::ARAH_PUSH,
            'standar' => $standar ?? $peta[(int) self::nilai($m['kode_standar_Q23'])],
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
            'organization_id' => $org->id, 'equipment_category_id' => $kat->id, 'nama_alat' => $nama.' Uji Saklar',
            'nama_alat_kemampuan' => $nama, 'satuan' => self::blok()['satuan'], 'range_min' => 0,
            'range_max' => self::blok()['kapasitas'], 'resolusi' => self::blok()['resolusi_uut'],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function hitung(?string $tanggal = null, ?string $standar = null): array
    {
        $m = self::wb()['masukan'];
        $konteks = [
            'spesifikasi_alat' => [GayaMentah::KUNCI_SESI => self::blok($standar)],
            'suhu_awal' => self::nilai($m['suhu_ruang_awal_E21']),
            'suhu_akhir' => self::nilai($m['suhu_ruang_akhir_F21']),
        ];
        $titik = array_map(static fn (array $t): array => [
            'titik_ke' => $t['titik_ke'], 'titik_ukur' => self::nilai($t['nominal_kgf']), 'pembacaan' => [], 'standard' => null,
            'konteks' => $konteks + ['bacaan' => array_map('floatval', $t['bacaan']['nilai'])],
        ], self::wb()['titik']);

        $alat = $this->alat();
        $jalan = static fn (): ?array => (new ProvingRingProfile)->hitungPerGrup($titik, $alat);
        $hasil = $tanggal === null ? $jalan() : app(ParameterKeputusanMetode::class)->untukTanggal($tanggal, $jalan);

        $this->assertNotNull($hasil);
        $this->assertSame([], $hasil['belum_dihitung']);
        $this->assertCount(10, $hasil['hitungan']);

        return $hasil['hitungan'];
    }

    private static function teksKgf(float $kn): string
    {
        return self::keTitik(TataLetakSertifikat::formatAngka($kn / TabelStandarGaya::faktorSatuan('kgf'), '0.0'));
    }

    public function test_bawaan_master_lantai_pita_dari_standar_sama_dengan_ac22_dan_p38(): void
    {
        $b = self::wb()['budget'];
        $p38 = self::wb()['sertifikat']['u95_kgf_P38'];

        $this->assertSame('master', app(ParameterKeputusanMetode::class)->nilai(self::KUNCI));
        $this->assertSame('=IF(Z3="Load Cell 5 kN",DATABASE!S6,DATABASE!S5)', $b['rumus_AC22']);

        foreach ($this->hitung() as $h) {
            $jejak = $h['type_b_components'];
            $this->assertSamaExcel($b['cmc_kn_AC22'], (float) $jejak['gaya_budget']['cmc_kn'], "t{$h['titik_ke']} lantai CMC = AC22");
            $this->assertSamaExcel($b['cmc_kn_AC22'], (float) $h['ketidakpastian_diperluas'], "t{$h['titik_ke']} U95 kN");
            $this->assertUSamaExcel($b['U_kn_AH21'], (float) $jejak['gaya_budget']['u_kn'], 'budget tidak berubah: U kN AH21');
            $this->assertSamaExcel($p38, (float) $h['ketidakpastian_diperluas'] / TabelStandarGaya::faktorSatuan('kgf'), 'U95 kgf P38');
            $this->assertSame($p38['teks'], self::teksKgf((float) $h['ketidakpastian_diperluas']), 'teks cetak 22.4');
            $this->assertSame('master', $jejak['gaya_budget']['pita_cmc']);
            $this->assertSame([self::KUNCI], array_column($jejak['parameter_metode'], 'parameter'), 'jejak sesi menyebut saklarnya');
        }
    }

    /** Cabang kedua IF master: standar Load Cell 5 kN memilih S6 (pita 0-500 kgf). */
    public function test_bawaan_master_standar_5kn_memilih_pita_s6(): void
    {
        $d = self::wb()['dasar'];

        foreach ($this->hitung(standar: '5kN') as $h) {
            $this->assertSamaExcel($d['pita_cmc_S6_kn'], (float) $h['type_b_components']['gaya_budget']['cmc_kn'], "t{$h['titik_ke']} lantai = S6");
        }
    }

    public function test_pilihan_lampiran_mengembalikan_perilaku_lama_2_3_kgf(): void
    {
        $this->pakaiPenetapan(self::KUNCI, 'lampiran', self::BERLAKU);

        $d = self::wb()['dasar'];
        $bawaan = $this->hitung();
        $lampiran = $this->hitung(self::SESUDAH);

        foreach ($lampiran as $i => $h) {
            $this->assertSamaExcel($d['pita_cmc_S6_kn'], (float) $h['ketidakpastian_diperluas'], "t{$h['titik_ke']} U95 = S6");
            $this->assertSame('2.3', self::teksKgf((float) $h['ketidakpastian_diperluas']));
            $this->assertSame('lampiran', $h['type_b_components']['gaya_budget']['pita_cmc']);

            // Hanya lantai CMC yang bergeser: budget dan semua kolom lain identik.
            $this->assertSame($bawaan[$i]['type_b_components']['komponen'], $h['type_b_components']['komponen']);
            $this->assertSame($bawaan[$i]['ketidakpastian_gabungan'], $h['ketidakpastian_gabungan']);
            $this->assertSame($bawaan[$i]['koreksi'], $h['koreksi']);
            $this->assertSame($bawaan[$i]['rata_rata'], $h['rata_rata']);
        }
    }

    public function test_pilihan_beban_alat_hanya_mengganti_daya_baca_standar_relatif_kapasitas_alat(): void
    {
        $this->pakaiPenetapan(self::KUNCI, 'beban_alat', self::BERLAKU);

        $b = self::wb()['budget'];
        $d = self::wb()['dasar'];
        $h = $this->hitung(self::SESUDAH)[1];
        $komponen = $h['type_b_components']['komponen'];
        $k4 = self::nilai($d['kapasitas_kn_K4']);
        $k6 = self::nilai($d['resolusi_standar_kn_K6']);

        // Daya Baca Standar = ((K6 / K4) * 100 / 2) / akar 3 (master: Z4 di tempat K4).
        $uBaru = (($k6 / $k4) * 100 / 2) / sqrt(3);
        $this->assertSame('daya_baca_standar', $komponen[2]['sumber']);
        $this->assertSamaHitungUlang($uBaru, (float) $komponen[2]['u'], 'u daya baca standar relatif K4');

        // Lima komponen lain sama dengan sel master.
        foreach ([0, 1, 3, 4, 5] as $i) {
            $this->assertSamaExcel($b['baris'][$i]['Z'], (float) $komponen[$i]['u'] * (float) $komponen[$i]['ci'], "komponen {$b['baris'][$i]['nama']}");
        }

        // uc = akar(uc master^2 - u lama^2 + u baru^2).
        $uLama = self::nilai($b['baris'][2]['Z']);
        $ucHarap = sqrt(self::nilai($b['uc_AC18']) ** 2 - $uLama ** 2 + $uBaru ** 2);
        $this->assertSamaHitungUlang($ucHarap, (float) $h['ketidakpastian_gabungan'], 'uc beban_alat');

        // U kN = k x uc % / 100 x K4; lantai = pita dari kapasitas alat (S6) yang kalah.
        $uKn = (float) $h['faktor_cakupan_k'] * $ucHarap / 100 * $k4;
        $this->assertSamaHitungUlang($uKn, (float) $h['ketidakpastian_diperluas'], 'U95 kN beban_alat');
        $this->assertSamaExcel($d['pita_cmc_S6_kn'], (float) $h['type_b_components']['gaya_budget']['cmc_kn'], 'lantai S6');
        // Tercetak 6,1 kgf. Perkiraan "sekitar 6,2-6,3" di PARITAS-PR328 memakai k sekitar 2; k di sini dari
        // veff Welch-Satterthwaite (komponen resolusi vi 1e6 mendominasi, k 1,9603; U95 6,148 kgf).
        $this->assertSame('6.1', self::teksKgf((float) $h['ketidakpastian_diperluas']));
        $this->assertSame('beban_alat', $h['type_b_components']['gaya_budget']['pita_cmc']);
    }

    public function test_sesi_sebelum_penetapan_tetap_bawaan_master(): void
    {
        $this->pakaiPenetapan(self::KUNCI, 'lampiran', self::BERLAKU);

        $this->assertSame(
            array_column($this->hitung(), 'ketidakpastian_diperluas'),
            array_column($this->hitung('2026-12-04'), 'ketidakpastian_diperluas'),
        );
    }
}
