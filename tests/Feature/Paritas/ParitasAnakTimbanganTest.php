<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Services\Calibration\AnakTimbanganCalculator;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\AnakTimbanganProfile;
use App\Services\Calibration\TabelStandarAnakTimbangan;
use App\Support\AnakTimbanganMentah as M;
use App\Support\TataLetakSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\TestCase;

/**
 * PARITAS Anak Timbangan (`1. 1 Anak Timbangan F1 1mg-500 g`, 20 keping dalam satu lembar): aplikasi lawan workbook
 * lab, tahap demi tahap. Fixture `tests/Fixtures/paritas/anak-timbangan.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-batch9b.py` dari nilai-cache workbook (nilai hulu, rantai, budget, U/k, angka cetak).
 *
 * Satu-satunya perbandingan di sini adalah aplikasi lawan sel master. `tests/Unit/AnakTimbanganMasterTest.php` dan
 * `tests/Fixtures/anak-timbangan-master.json` (batch lama, toleransi 5e-6, memuat identitas sesi contoh) sengaja
 * tidak dipakai ulang.
 *
 * Label tiap butir (lihat `docs/paritas-batch9b.md`): tes tanpa `Group` = SAMA dengan master; tes ber-`Group`
 * `menunggu-keputusan-tm` = SELISIH atau MENUNGGU, dikunci kedua sisinya (angka master dan perilaku aplikasi sekarang).
 *
 * Nomor selisih:
 *  B9B-4 SELISIH: titik 4-8 (0,005 g sampai 0,05 g) tidak ada di tabel densitas kelas F1. Master mencetak `#VALUE!` di
 *        massa konvensional dan ketidakpastian; aplikasi MENOLAK titiknya dengan alasan terbaca (pertanyaan lab §4).
 *  B9B-5 SELISIH: titik 17 (keping 10 g, T1 diketik 0,9998 bukan 9,9998). Master mencetak 5,5002 g dengan U95 0,12 mg
 *        yang tetap rapi; aplikasi menolak karena |de| jauh melebihi MPE (pertanyaan lab §3).
 *  B9B-6 SELISIH: U95 tekanan udara di kepala sertifikat. `SERTIFIKAT!Q11` master DIKETIK tangan 3,0017 (mengambil U
 *        meter kelembaban 3 dengan selisih tekanan 0,1), sedangkan `PERHITUNGAN FC!P17` dan aplikasi 2,0025
 *        (pertanyaan lab §7).
 *  B9B-7 SELISIH: bintang `*` keping kembar. Master hanya menulis `200*` (teks ketikan) di nominal titik 3; titik 7, 11,
 *        15, 19 tercetak tanpa bintang, dan baris bertanda bintang di tabel standar TIDAK PERNAH dipakai master maupun
 *        aplikasi (pertanyaan lab §8).
 *  MENUNGGU: rumus koreksi apung `b` (titik 2-3 = 0 karena sel rujukan kosong, titik 4 `#VALUE!`, titik >= 5 memakai ms
 *        titik 1; pertanyaan lab §2 dan §5). Aplikasi meniru master; `b_oiml_g` menunjukkan angka bila ms keping sendiri
 *        dipakai.
 */
#[Group('paritas')]
class ParitasAnakTimbanganTest extends TestCase
{
    use MenegakkanParitas;
    use RefreshDatabase;

    /** Titik yang dihitung master DAN aplikasi (14 dari 20). */
    private const TITIK_TERHITUNG = [1, 2, 3, 9, 10, 11, 12, 13, 14, 15, 16, 18, 19, 20];

    /** Tabel densitas kelas F1 tidak punya baris nominalnya: master `#VALUE!`, aplikasi menolak (B9B-4). */
    private const TITIK_TABEL_KOSONG = [4, 5, 6, 7, 8];

    /** T1 salah ketik satu digit: master mencetak angka meleset, aplikasi menolak (B9B-5). */
    private const TITIK_SALAH_KETIK = [17];

    private const KEMBAR_KEDUA = [3, 7, 11, 15, 19];

    private const TITIK_B_NOL = [2, 3];

    protected function setUp(): void
    {
        parent::setUp();

        TabelStandarAnakTimbangan::lupakanCache();
    }

    // ------------------------------------------------------------------ bahan

    /** @return array<string, mixed> */
    private static function wb(): array
    {
        return self::fixtureParitas('anak-timbangan')['workbook'];
    }

    /** @return array<string, mixed> */
    private static function titikFx(int $ke): array
    {
        return self::wb()['titik'][$ke - 1];
    }

    /** @return array<string, mixed> blok `spesifikasi_alat.anak_timbangan` seperti lembar kerja mengisinya */
    private static function blokMentah(): array
    {
        $w = self::wb();
        $l = $w['lingkungan'];
        $k = $w['konteks'];

        return [
            'kelas_uut' => $k['kelas_uut']['nilai'],
            'kelas_standar' => $k['kelas_standar']['nilai'],
            'timbangan' => $k['timbangan']['nilai'],
            'timbangan_daftar' => [$k['timbangan']['nilai']],
            'satuan' => 'g',
            'meter_lingkungan' => $k['meter_lingkungan']['nilai'],
            'suhu_awal' => self::nilai($l['suhu']['awal']),
            'suhu_akhir' => self::nilai($l['suhu']['akhir']),
            'kelembaban_awal' => self::nilai($l['kelembaban']['awal']),
            'kelembaban_akhir' => self::nilai($l['kelembaban']['akhir']),
            'tekanan_awal' => self::nilai($l['tekanan']['awal']),
            'tekanan_akhir' => self::nilai($l['tekanan']['akhir']),
            'bintang' => array_fill_keys($w['kembar_kedua'], true),
        ];
    }

    /** @return array<string, mixed> blok tingkat-sesi setelah dinormalkan, masukan kalkulator */
    private static function blokSesi(): array
    {
        return M::blokSesi([M::KUNCI_SESI => self::blokMentah()]);
    }

    private function profil(): AnakTimbanganProfile
    {
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat());

        $this->assertInstanceOf(AnakTimbanganProfile::class, $profil);

        return $profil;
    }

    private function alat(): Equipment
    {
        $alat = new Equipment;
        $alat->forceFill(['nama_alat_kemampuan' => (new AnakTimbanganProfile)->namaAlatKemampuan()]);

        return $alat;
    }

    private function sesi(): CalibrationSession
    {
        $sesi = new CalibrationSession;
        $sesi->forceFill(['spesifikasi_alat' => [M::KUNCI_SESI => self::blokMentah()]]);

        return $sesi;
    }

    /** @return array<string, mixed> keluaran penuh `AnakTimbanganCalculator::hitungSesi()` untuk masukan master */
    private function hitungSesiApp(): array
    {
        $titik = [];

        foreach (self::wb()['titik'] as $t) {
            $f = $t['fc'];
            $titik[] = [
                'titik_ke' => $t['titik_ke'],
                'nominal_g' => self::nilai($f['nominal']),
                'at_s1' => self::nilai($f['s1']),
                'at_t1' => self::nilai($f['t1']),
                'at_t2' => self::nilai($f['t2']),
                'at_s2' => self::nilai($f['s2']),
            ];
        }

        $hasil = (new AnakTimbanganCalculator)->hitungSesi($titik, self::blokSesi());

        $this->assertTrue($hasil['boleh_terbit'], 'titik yang ditolak tidak menahan titik lain');

        return $hasil;
    }

    /**
     * Jalur produksi (`hitungPerGrup()`: preview, simpan, validator, hitung ulang) untuk masukan yang sama.
     *
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array<string, mixed>>}
     */
    private function hitungProduksi(): array
    {
        $titik = [];

        foreach (self::wb()['titik'] as $t) {
            $f = $t['fc'];
            $titik[] = [
                'titik_ke' => $t['titik_ke'],
                'titik_ukur' => self::nilai($f['nominal']),
                'konteks' => [
                    'spesifikasi_alat' => [M::KUNCI_SESI => self::blokMentah()],
                    M::PERAN_S1 => self::nilai($f['s1']),
                    M::PERAN_T1 => self::nilai($f['t1']),
                    M::PERAN_T2 => self::nilai($f['t2']),
                    M::PERAN_S2 => self::nilai($f['s2']),
                ],
            ];
        }

        $hasil = $this->profil()->hitungPerGrup($titik, $this->alat());

        $this->assertNotNull($hasil, 'profil harus menghitung');

        return $hasil;
    }

    /**
     * @param  list<array<string, mixed>>  $daftar
     * @return array<int, array<string, mixed>> dikunci `titik_ke`
     */
    private static function perKe(array $daftar): array
    {
        $hasil = [];

        foreach ($daftar as $baris) {
            $hasil[(int) $baris['titik_ke']] = $baris;
        }

        return $hasil;
    }

    // ------------------------------------------------------------------ SAMA: pemilihan, konstanta, himpunan titik

    public function test_profil_terpilih_dari_registry_dan_kode_metode_sama(): void
    {
        $this->assertSame(self::wb()['kode_metode']['nilai'], AnakTimbanganProfile::KODE_METODE, 'kode metode `SERTIFIKAT!M8`');
        $this->assertSame('SIDIK-IK-CAL-0535_Rev.0', AnakTimbanganProfile::KODE_METODE);

        $this->profil();
    }

    /** Himpunan titik yang dihitung dan yang ditolak dikunci dari kedua sisi, supaya tidak bergeser diam-diam. */
    public function test_himpunan_titik_terhitung_dan_ditolak_dikunci(): void
    {
        $terhitungMaster = [];
        $galatMaster = [];

        foreach (self::wb()['titik'] as $t) {
            $ke = (int) $t['titik_ke'];

            if (($t['fc']['mt']['teks'] ?? null) === '#VALUE!') {
                $galatMaster[] = $ke;
            } else {
                $terhitungMaster[] = $ke;
            }
        }

        $this->assertCount(20, self::wb()['titik'], 'dua puluh keping');
        $this->assertSame($this->urut(array_merge(self::TITIK_TERHITUNG, self::TITIK_SALAH_KETIK)), $this->urut($terhitungMaster), 'master: 15 titik berangka (titik 17 ikut)');
        $this->assertSame(self::TITIK_TABEL_KOSONG, $galatMaster, 'master: 5 titik `#VALUE!`');

        $hasil = $this->hitungSesiApp();

        $this->assertSame(self::TITIK_TERHITUNG, array_column($hasil['titik'], 'titik_ke'), 'aplikasi menghitung 14 titik');
        $this->assertSame(
            $this->urut(array_merge(self::TITIK_TABEL_KOSONG, self::TITIK_SALAH_KETIK)),
            array_column($hasil['ditolak'], 'titik_ke'),
            'aplikasi menolak 6 titik, bukan menerbitkan angka',
        );
    }

    /**
     * @param  list<int>  $daftar
     * @return list<int>
     */
    private function urut(array $daftar): array
    {
        sort($daftar);

        return $daftar;
    }

    // ------------------------------------------------------------------ SAMA: lingkungan dan kerapatan udara

    public function test_lingkungan_dan_kerapatan_udara_sama_dengan_master(): void
    {
        $hasil = $this->hitungSesiApp();
        $pasangan = [
            'awal' => 'awal',
            'akhir' => 'akhir',
            'rata' => 'rata',
            'delta' => 'delta',
            'indeks' => 'titik_indeks',
            'koreksi' => 'koreksi_meter',
            'u95_meter' => 'u95_meter',
            'u95_tercetak' => 'u95_tercetak',
        ];

        foreach (['suhu', 'kelembaban', 'tekanan'] as $besaran) {
            foreach ($pasangan as $kunciMaster => $kunciApp) {
                $this->assertSamaExcel(
                    self::wb()['lingkungan'][$besaran][$kunciMaster],
                    (float) $hasil['lingkungan'][$besaran][$kunciApp],
                    "{$besaran}: {$kunciMaster} ({$kunciApp})",
                );
            }
        }

        $this->assertSamaExcel(self::wb()['udara']['rho_udara'], (float) $hasil['rho_udara'], 'kerapatan udara `PERHITUNGAN FC!AG25`');
    }

    // ------------------------------------------------------------------ SAMA: neraca dan keping standar

    public function test_neraca_terpilih_dan_data_keping_standar_sama_dengan_master(): void
    {
        $w = self::wb();
        $neraca = $w['standar']['timbangan'][$w['standar']['timbangan_terpilih']];

        $this->assertSame($w['konteks']['timbangan']['nilai'], $neraca['nama']['nilai'], 'neraca terpilih = neraca di `INPUT DATA`');
        $this->assertSame($neraca['nama']['nilai'], $neraca['nama_database']['nilai'], 'nama neraca di STD AT = di DATABASE');

        $hasil = $this->perKe($this->hitungSesiApp()['titik']);

        foreach (self::TITIK_TERHITUNG as $ke) {
            $n = "titik {$ke}";
            $kp = self::titikFx($ke)['keping'];
            $p = $hasil[$ke];
            $budget = self::titikFx($ke)['budget'];

            $this->assertSame($neraca['nama']['nilai'], $p['timbangan'], "{$n}: nama neraca");
            $this->assertSamaExcel($kp['N'], (float) $p['keping_standar']['nominal_g'], "{$n}: nominal keping `{$kp['N']['sel']}`");
            $this->assertSamaExcel($kp['O'], (float) $p['keping_standar']['konvensional_g'], "{$n}: massa konvensional `{$kp['O']['sel']}`");
            $this->assertSamaExcel($kp['Q'], (float) $p['keping_standar']['u_mg'], "{$n}: U sertifikat keping `{$kp['Q']['sel']}`");
            $this->assertSamaExcel($kp['R'], (float) $p['keping_standar']['drift_mg'], "{$n}: drift `{$kp['R']['sel']}`");

            // Sel di budget memang mengambil dari sheet STD AT yang sama.
            $this->assertSamaExcel($budget[0]['U'], self::nilai($neraca['simpangan_baku_mg']), "{$n}: keterulangan = `{$neraca['simpangan_baku_mg']['sel']}`");
            $this->assertSamaExcel($budget[5]['U'], self::nilai($neraca['u_sens_mg']), "{$n}: sensitivitas = `{$neraca['u_sens_mg']['sel']}`");
            $this->assertSamaExcel($budget[2]['U'], self::nilai($neraca['resolusi_g']) * 1000 / 2, "{$n}: setengah resolusi (mg)");
        }
    }

    // ------------------------------------------------------------------ SAMA: rantai hulu per titik

    public function test_rantai_hulu_per_titik_sama_dengan_master(): void
    {
        $hasil = $this->perKe($this->hitungSesiApp()['titik']);

        foreach (self::TITIK_TERHITUNG as $ke) {
            $n = "titik {$ke}";
            $f = self::titikFx($ke)['fc'];
            $p = $hasil[$ke];

            $this->assertSamaExcel($f['nominal'], (float) $p['nominal_g'], "{$n}: nominal `{$f['nominal']['sel']}`");
            $this->assertSamaExcel($f['rho_uut'], (float) $p['rho_uut'], "{$n}: kerapatan UUT `{$f['rho_uut']['sel']}`");
            $this->assertSamaExcel($f['rho_standar'], (float) $p['rho_standar'], "{$n}: kerapatan standar `{$f['rho_standar']['sel']}`");
            $this->assertSamaExcel($f['ms'], (float) $p['ms_g'], "{$n}: ms `{$f['ms']['sel']}`");
            $this->assertSamaExcel($f['de'], (float) $p['de_g'], "{$n}: de `{$f['de']['sel']}`");
            $this->assertSamaExcel($f['b'], (float) $p['b_g'], "{$n}: koreksi apung b `{$f['b']['sel']}`", mutlak: 0.0);
            $this->assertSamaExcel($f['mt'], (float) $p['mt_g'], "{$n}: mT `{$f['mt']['sel']}`");
        }
    }

    // ------------------------------------------------------------------ SAMA: budget, uc, veff, k, U95

    public function test_budget_enam_komponen_sama_dengan_master(): void
    {
        $hasil = $this->perKe($this->hitungSesiApp()['titik']);

        foreach (self::TITIK_TERHITUNG as $ke) {
            $master = self::titikFx($ke)['budget'];
            $app = $hasil[$ke]['budget'];

            $this->assertSame(array_column($master, 'sumber'), array_column($app, 'sumber'), "titik {$ke}: nama dan urutan komponen");
            $this->assertCount(6, $app, "titik {$ke}: enam komponen");

            foreach ($master as $i => $m) {
                $a = $app[$i];
                $n = "titik {$ke} {$m['sumber']}";
                $uici = (float) $a['u'] * (float) $a['ci'];

                $this->assertSamaExcel($m['ui'], (float) $a['u'], "{$n}: ui `{$m['ui']['sel']}` (bertanda, sensitivitas negatif)", mutlak: 0.0);
                $this->assertSamaExcel($m['ci'], (float) $a['ci'], "{$n}: ci `{$m['ci']['sel']}`", mutlak: 0.0);
                $this->assertSamaExcel($m['vi'], (float) $a['vi'], "{$n}: vi `{$m['vi']['sel']}`", mutlak: 0.0);
                $this->assertSamaExcel($m['uici'], $uici, "{$n}: ui*ci `{$m['uici']['sel']}`", mutlak: 0.0);
                $this->assertSamaExcel($m['kuadrat'], $uici ** 2, "{$n}: (ui*ci)^2 `{$m['kuadrat']['sel']}`", mutlak: 0.0);
                $this->assertSamaExcel($m['vi_term'], $uici ** 4 / (float) $a['vi'], "{$n}: (ui*ci)^4/vi `{$m['vi_term']['sel']}`", mutlak: 0.0);
            }
        }
    }

    public function test_uc_veff_k_dan_u95_sama_dengan_master(): void
    {
        $hasil = $this->perKe($this->hitungSesiApp()['titik']);

        foreach (self::TITIK_TERHITUNG as $ke) {
            $n = "titik {$ke}";
            $g = self::titikFx($ke)['agregat'];
            $p = $hasil[$ke];

            // Master dalam miligram, aplikasi dalam gram.
            $this->assertSamaExcel($g['uc'], (float) $p['ketidakpastian_gabungan_g'] * 1000, "{$n}: uc `{$g['uc']['sel']}`");
            $this->assertSamaExcel($g['veff'], (float) $p['derajat_kebebasan_efektif'], "{$n}: veff `{$g['veff']['sel']}`");
            $this->assertKSamaExcel($g['k'], (float) $p['faktor_cakupan_k'], "{$n}: k `{$g['k']['sel']}`");
            $this->assertUSamaExcel($g['U'], (float) $p['u95_g'] * 1000, "{$n}: U `{$g['U']['sel']}`");
            $this->assertUSamaExcel($g['u95'], (float) $p['u95_g'] * 1000, "{$n}: U95 `{$g['u95']['sel']}`");
        }
    }

    /** CMC lembar master kosong (`PERHITUNGAN U95%!AA21:AD21`), jadi U95 = U; aplikasi tidak memasang lantai CMC di sini. */
    public function test_cmc_kosong_di_master_u95_sama_dengan_u(): void
    {
        foreach (self::TITIK_TERHITUNG as $ke) {
            $g = self::titikFx($ke)['agregat'];

            foreach ($g['cmc_pt_sidik'] as $sel) {
                $this->assertNull($sel['nilai'], "titik {$ke}: CMC `{$sel['sel']}` kosong");
            }

            $this->assertSame(self::nilai($g['U']), self::nilai($g['u95']), "titik {$ke}: U95 master = U");
        }
    }

    // ------------------------------------------------------------------ SAMA: jalur produksi

    /** Preview/simpan/hitung ulang memakai kalkulator yang sama: angka yang tersimpan identik, titik yang ditolak ditahan. */
    public function test_jalur_produksi_menyimpan_angka_yang_sama_dan_menahan_titik_ditolak(): void
    {
        $sesi = $this->perKe($this->hitungSesiApp()['titik']);
        $prod = $this->hitungProduksi();
        $hitungan = $this->perKe($prod['hitungan']);

        $this->assertSame(self::TITIK_TERHITUNG, array_keys($hitungan), 'baris `hitungan`: 14 titik');
        $this->assertSame(
            $this->urut(array_merge(self::TITIK_TABEL_KOSONG, self::TITIK_SALAH_KETIK)),
            array_column($prod['belum_dihitung'], 'titik_ke'),
            'baris `belum_dihitung`: 6 titik, bukan baris berangka',
        );

        foreach ($prod['belum_dihitung'] as $b) {
            $this->assertNotSame('', trim((string) $b['alasan']), "titik {$b['titik_ke']}: alasan terbaca");
        }

        foreach (self::TITIK_TERHITUNG as $ke) {
            $n = "titik {$ke}";
            $h = $hitungan[$ke];
            $p = $sesi[$ke];

            $this->assertSame($p['nominal_g'], $h['titik_ukur'], "{$n}: titik_ukur = nominal");
            $this->assertSame($p['mt_g'], $h['rata_rata'], "{$n}: rata_rata = mT");
            $this->assertSame($p['mt_g'] - $p['nominal_g'], $h['error'], "{$n}: error = mT - nominal");
            $this->assertSame(-($p['mt_g'] - $p['nominal_g']), $h['koreksi'], "{$n}: koreksi = -(mT - nominal)");
            $this->assertSame($p['ketidakpastian_gabungan_g'], $h['ketidakpastian_gabungan'], "{$n}: uc");
            $this->assertSame($p['faktor_cakupan_k'], $h['faktor_cakupan_k'], "{$n}: k");
            $this->assertSame($p['derajat_kebebasan_efektif'], $h['derajat_kebebasan_efektif'], "{$n}: veff");
            $this->assertSame($p['u95_g'], $h['ketidakpastian_diperluas'], "{$n}: U95");
            $this->assertSame(AnakTimbanganProfile::KODE_METODE, $h['metode'], "{$n}: kode metode");
            $this->assertNull($h['toleransi'], "{$n}: tanpa toleransi (master tidak memutuskan lulus/gagal)");

            // Angka tersimpan sama dengan master (jalur yang dipakai preview dan hitung ulang).
            $f = self::titikFx($ke)['fc'];
            $g = self::titikFx($ke)['agregat'];
            $this->assertSamaExcel($f['mt'], (float) $h['rata_rata'], "{$n}: tersimpan = mT master");
            $this->assertUSamaExcel($g['u95'], (float) $h['ketidakpastian_diperluas'] * 1000, "{$n}: tersimpan = U95 master (mg)");
            $this->assertKSamaExcel($g['k'], (float) $h['faktor_cakupan_k'], "{$n}: tersimpan = k master");
        }
    }

    // ------------------------------------------------------------------ SAMA: angka cetak

    /**
     * Teks cetak aplikasi untuk satu titik, dibangun dari baris `hitungPerGrup()` lewat pintu yang sama dengan
     * `CertificateSnapshotBuilder`: nominal = titik_ukur, Conventional Mass = rata_rata (mT), U95 dalam miligram (spek
     * `kolom_hasil` profil), format dan desimal dari profil.
     *
     * @param  array<string, mixed>  $h
     * @return array<string, string> teks per kolom (titik desimal)
     */
    private function teksCetakApp(array $h): array
    {
        $profil = $this->profil();
        $sesi = $this->sesi();
        $titikUkur = (float) $h['titik_ukur'];

        $this->assertFalse($profil->nilaiStandarDariKoreksi(), 'kolom Nominal = titik_ukur');

        $baris = [
            'standard_value' => $h['titik_ukur'],
            'unit_under_test' => $h['rata_rata'],
            'correction' => $h['koreksi'],
            'u95' => $h['ketidakpastian_diperluas'],
            'desimal' => $profil->desimalSertifikatTitikSesi($sesi, $titikUkur, 'g') ?? $profil->desimalSertifikat(),
            'desimal_u95' => $profil->desimalU95TitikSesi($sesi, $titikUkur, 'g') ?? $profil->desimalU95(),
            'desimal_k' => $profil->desimalFaktorCakupan(),
            'tanda_nol' => $profil->tandaNolDicetak(),
            'standar_ringkas' => $profil->nolBelakangStandarDibuang(),
            'format' => TataLetakSertifikat::normalisasiFormat($profil->formatKolomSertifikat($sesi, $titikUkur, 'g')),
        ];

        $spek = [];

        foreach ($profil->tataLetakSertifikat($sesi)['kolom_hasil'] as $kolom) {
            $spek[$kolom['kolom']] = $kolom;
        }

        $teks = [];

        foreach (['standar', 'uut', 'u95'] as $kolom) {
            $teks[$kolom] = self::keTitik(TataLetakSertifikat::teksSel($baris, $kolom, [], (int) $baris['desimal'], $spek[$kolom] ?? null));
        }

        $teks['k'] = self::keTitik(TataLetakSertifikat::teksK($baris, (float) $h['faktor_cakupan_k']));

        return $teks;
    }

    public function test_angka_cetak_mt_u95_dan_k_sama_dengan_sheet_sertifikat(): void
    {
        $hitungan = $this->perKe($this->hitungProduksi()['hitungan']);

        $this->assertSame('2', (string) self::wb()['k_cetak']['teks'], 'master mencetak k = 2 (`SERTIFIKAT!N38`)');

        foreach (self::TITIK_TERHITUNG as $ke) {
            $n = "titik {$ke}";
            $sert = self::titikFx($ke)['sert'];
            $app = $this->teksCetakApp($hitungan[$ke]);

            $this->assertSame($sert['mt']['teks_cetak'], $app['uut'], "{$n}: Conventional Mass `{$sert['mt']['sel']}`");
            $this->assertSame($sert['u95']['teks_cetak'], $app['u95'], "{$n}: Uncertainty (mg) `{$sert['u95']['sel']}`");
            $this->assertSame('2', $app['k'], "{$n}: k tercetak");
        }
    }

    public function test_angka_cetak_nominal_sama_dengan_sheet_sertifikat_kecuali_bintang_titik_3(): void
    {
        $hitungan = $this->perKe($this->hitungProduksi()['hitungan']);

        foreach (array_diff(self::TITIK_TERHITUNG, [3]) as $ke) {
            $sert = self::titikFx($ke)['sert'];
            $app = $this->teksCetakApp($hitungan[$ke]);

            $this->assertSame($sert['nominal']['teks_cetak'], $app['standar'], "titik {$ke}: Nominal `{$sert['nominal']['sel']}`");
        }
    }

    // ------------------------------------------------------------------ SELISIH B9B-4: titik tanpa baris densitas

    /**
     * SELISIH B9B-4 (pertanyaan lab Anak Timbangan §4). Titik 4-8 (0,005; 0,01; 0,02; 0,02*; 0,05 g) tidak punya baris
     * di tabel densitas kelas F1 (`PERHITUNGAN FC!AD30:AH...`), jadi master menulis "tdk ada di tabel", `b` jadi
     * `#VALUE!`, dan baris sertifikatnya mencetak `#VALUE!` di Conventional Mass dan Uncertainty. Aplikasi MENOLAK
     * titiknya dengan alasan terbaca dan tidak menerbitkan angka; titik lain tetap terbit (`boleh_terbit`). Dikunci
     * kedua sisinya.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b9b4_titik_tanpa_baris_densitas_master_value_aplikasi_menolak(): void
    {
        $sesi = $this->hitungSesiApp();
        $prod = $this->hitungProduksi();
        $ditolak = $this->perKe($sesi['ditolak']);
        $belum = $this->perKe($prod['belum_dihitung']);
        $baris = $this->perKe($sesi['titik']);

        foreach (self::TITIK_TABEL_KOSONG as $ke) {
            $n = "titik {$ke}";
            $t = self::titikFx($ke);

            // Sisi master.
            // Yang hilang adalah kerapatan UUT kelas F1; kerapatan standar ada di sebagian titik (2300 dan 3400 g/cm3 di titik 5 dan 8).
            $this->assertSame('tdk ada di tabel', $t['fc']['rho_uut']['teks'], "{$n}: master rho UUT `{$t['fc']['rho_uut']['sel']}`");
            $this->assertSame('#VALUE!', $t['fc']['b']['teks'], "{$n}: master b `{$t['fc']['b']['sel']}`");
            $this->assertSame('#VALUE!', $t['fc']['mt']['teks'], "{$n}: master mT `{$t['fc']['mt']['sel']}`");
            $this->assertSame('#VALUE!', $t['agregat']['u95']['teks'], "{$n}: master U95 `{$t['agregat']['u95']['sel']}`");
            $this->assertSame('#VALUE!', $t['sert']['mt']['teks_cetak'], "{$n}: tercetak di Conventional Mass `{$t['sert']['mt']['sel']}`");
            $this->assertSame('#VALUE!', $t['sert']['u95']['teks_cetak'], "{$n}: tercetak di Uncertainty `{$t['sert']['u95']['sel']}`");

            // Sisi aplikasi.
            $this->assertArrayNotHasKey($ke, $baris, "{$n}: aplikasi tidak menerbitkan angka");
            $this->assertArrayHasKey($ke, $ditolak, "{$n}: kalkulator menolak");
            $this->assertArrayHasKey($ke, $belum, "{$n}: jalur produksi menahan");
            $this->assertStringContainsString('#VALUE!', $ditolak[$ke]['alasan'], "{$n}: alasan menyebut perilaku master");
            $this->assertStringContainsString('§4', $ditolak[$ke]['alasan'], "{$n}: alasan menyebut pertanyaan lab");
            $this->assertSame($ditolak[$ke]['alasan'], $belum[$ke]['alasan'], "{$n}: alasan sama di jalur produksi");
        }
    }

    // ------------------------------------------------------------------ SELISIH B9B-5: salah ketik titik 17

    /**
     * SELISIH B9B-5 (pertanyaan lab §3). Titik 17 (keping 10 g): T1 diketik 0,9998 (harusnya 9,9998), jadi de = -4,50005 g.
     * Master tetap menghitung dan mencetak mT 5,5002 g dengan U95 0,12 mg yang rapi, tanpa tanda apa pun. Aplikasi
     * menolak titik yang |de|-nya lebih dari sepuluh kali MPE kelas dengan alasan terbaca. Dikunci kedua sisinya.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b9b5_salah_ketik_titik_17_master_mencetak_angka_aplikasi_menolak(): void
    {
        $t = self::titikFx(17);
        $f = $t['fc'];

        // Sisi master: angkanya ada, rapi, dan konsisten dengan masukan yang salah.
        $this->assertSame(0.9998, self::nilai($f['t1']), 'masukan T1 master');
        $this->assertSame(10.0, self::nilai($f['nominal']));
        $this->assertSame('5.5002', $t['sert']['mt']['teks_cetak'], 'master mencetak mT 5,5002 g');
        $this->assertSame('0.12', $t['sert']['u95']['teks_cetak'], 'master mencetak U95 0,12 mg');
        $this->assertSamaHitungUlang(
            self::nilai($f['ms']) + self::nilai($f['de']) + self::nilai($f['b']),
            self::nilai($f['mt']),
            'mT master = ms + de + b dari sel dasarnya',
        );
        $this->assertSamaHitungUlang(
            (self::nilai($f['t1']) - self::nilai($f['s1']) - self::nilai($f['s2']) + self::nilai($f['t2'])) / 2,
            self::nilai($f['de']),
            'de master dari empat pembacaan',
        );
        $this->assertGreaterThan(1.0, abs(self::nilai($f['mt']) - self::nilai($f['nominal'])), 'master mencetak keping 10 g sebagai 5,5 g');

        // Sisi aplikasi.
        $sesi = $this->hitungSesiApp();
        $prod = $this->hitungProduksi();
        $ditolak = $this->perKe($sesi['ditolak']);
        $belum = $this->perKe($prod['belum_dihitung']);

        $this->assertArrayNotHasKey(17, $this->perKe($sesi['titik']), 'aplikasi tidak menerbitkan angka titik 17');
        $this->assertArrayNotHasKey(17, $this->perKe($prod['hitungan']), 'jalur produksi tidak menyimpan titik 17');
        $this->assertArrayHasKey(17, $ditolak);
        $this->assertStringContainsString('|de|', $ditolak[17]['alasan']);
        $this->assertStringContainsString('§3', $ditolak[17]['alasan']);
        $this->assertSame($ditolak[17]['alasan'], $belum[17]['alasan'], 'alasan sama di jalur produksi');
    }

    // ------------------------------------------------------------------ SELISIH B9B-6: U95 tekanan di kepala

    /**
     * SELISIH B9B-6 (pertanyaan lab §7). `SERTIFIKAT!Q11` (U95 tekanan udara) di master DIKETIK tangan 3,0017,
     * sedangkan `PERHITUNGAN FC!P17` yang seharusnya diacu bernilai 2,0025. Angka 3,0017 ternyata akar(3^2 + 0,1^2):
     * memakai U meter KELEMBABAN (3) bersama selisih tekanan (0,1). Suhu dan kelembaban di kepala master diambil dari
     * sel rumus yang benar. Aplikasi (kalkulator, `lingkungan.tekanan.u95_tercetak`) = P17. Dikunci kedua sisinya.
     *
     * Batas bukti: kalkulator tidak punya pemakai di jalur cetak (`u95_tercetak` hanya dibaca tes); angka U95
     * lingkungan di kepala sertifikat aplikasi berasal dari kolom sesi `*_ketidakpastian` yang tidak ditelusuri di batch
     * ini.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b9b6_u95_tekanan_di_kepala_master_diketik_beda_dari_p17(): void
    {
        $w = self::wb();
        $q11 = $w['cetak_lingkungan']['tekanan']['u95'];
        $p17 = $w['lingkungan']['tekanan']['u95_tercetak'];

        // Sisi master: Q11 adalah konstanta ketikan, bukan rumus; suhu dan kelembaban tetap rumus.
        $this->assertFalse($q11['rumus'], 'Q11 master diketik, bukan rumus');
        $this->assertTrue($w['cetak_lingkungan']['suhu']['u95']['rumus'], 'Q9 master rumus');
        $this->assertTrue($w['cetak_lingkungan']['kelembaban']['u95']['rumus'], 'Q10 master rumus');
        $this->assertNotSame(self::nilai($q11), self::nilai($p17), 'Q11 tidak sama dengan P17');
        $this->assertSame('3.0', $q11['teks_cetak'], 'master mencetak 3,0');

        $deltaTekanan = self::nilai($w['lingkungan']['tekanan']['delta']);
        $this->assertSamaHitungUlang(
            sqrt(self::nilai($w['lingkungan']['kelembaban']['u95_meter']) ** 2 + $deltaTekanan ** 2),
            self::nilai($q11),
            'Q11 = akar(U meter kelembaban^2 + delta tekanan^2): U meter yang salah',
        );
        $this->assertSamaHitungUlang(
            sqrt(self::nilai($w['lingkungan']['tekanan']['u95_meter']) ** 2 + $deltaTekanan ** 2),
            self::nilai($p17),
            'P17 = akar(U meter tekanan^2 + delta tekanan^2)',
        );

        // Sisi aplikasi: sama dengan P17, bukan dengan ketikan Q11.
        $app = (float) $this->hitungSesiApp()['lingkungan']['tekanan']['u95_tercetak'];

        $this->assertSamaExcel($p17, $app, 'aplikasi = FC!P17');
        $this->assertGreaterThan(0.5, abs($app - self::nilai($q11)), 'aplikasi berbeda dari Q11 master');
    }

    // ------------------------------------------------------------------ SELISIH B9B-7: bintang keping kembar

    /**
     * SELISIH B9B-7 (pertanyaan lab §8). Tabel standar punya keping kembar (`0,02` dan `0,02*`, dst). Master memilih
     * baris angka pertama untuk SEMUA titik kembar (titik 3, 7, 11, 15, 19), tetapi mencetak bintang hanya di nominal
     * titik 3 (`200*`, teks ketikan di `SERTIFIKAT!F19`); titik lain mencetak angka biasa. Aplikasi meniru pemilihan baris
     * itu dan tidak mencetak bintang di baris sertifikat; bintang hanya menandai keping mana yang ditimbang. Baris
     * ber-bintang tidak pernah dipakai, dan massa konvensionalnya memang berbeda, jadi pilihan ini menentukan angka.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b9b7_bintang_keping_kembar_baris_angka_pertama_dipakai(): void
    {
        $w = self::wb();
        $tabel = $w['standar']['tabel_keping_N5_R29']['nilai'];
        $sesi = $this->perKe($this->hitungSesiApp()['titik']);
        $hitungan = $this->perKe($this->hitungProduksi()['hitungan']);

        $this->assertSame(self::KEMBAR_KEDUA, $w['kembar_kedua'], 'titik kembar dari fixture');

        // Titik 7 (0,02*) ikut kembar tetapi ditolak aplikasi dan `#VALUE!` di master (B9B-4): tidak ada angka untuk diadu.
        $this->assertSame(['#VALUE!'], [self::titikFx(7)['fc']['mt']['teks']], 'titik 7 kembar tetapi galat di master');
        $this->assertArrayNotHasKey(7, $sesi, 'titik 7 ditolak aplikasi');

        foreach (array_values(array_intersect(self::KEMBAR_KEDUA, self::TITIK_TERHITUNG)) as $ke) {
            $n = "titik {$ke}";
            $t = self::titikFx($ke);
            $nominal = self::nilai($t['fc']['nominal']);
            $angka = null;
            $bintang = null;

            foreach ($tabel as $baris) {
                if (is_string($baris[0]) && str_ends_with($baris[0], '*') && abs((float) rtrim($baris[0], '*') - $nominal) < 1e-12) {
                    $bintang ??= $baris;
                } elseif (is_numeric($baris[0]) && abs((float) $baris[0] - $nominal) < 1e-12) {
                    $angka ??= $baris;
                }
            }

            $this->assertNotNull($angka, "{$n}: baris angka di tabel standar");
            $this->assertNotNull($bintang, "{$n}: baris ber-bintang di tabel standar");
            $this->assertGreaterThan(1e-9, abs($angka[1] - $bintang[1]), "{$n}: massa konvensional kedua baris berbeda, jadi pilihan menentukan angka");

            // Sisi master: ms = baris angka pertama.
            $this->assertSamaExcel($t['fc']['ms'], (float) $angka[1], "{$n}: ms master = baris angka");

            // Sisi aplikasi: baris angka pertama, bukan baris ber-bintang; bintang hanya penanda keping.
            $this->assertTrue($sesi[$ke]['bintang'], "{$n}: keping ditandai ber-bintang");
            $this->assertSamaHitungUlang((float) $angka[1], (float) $sesi[$ke]['ms_g'], "{$n}: ms aplikasi = baris angka");
            $this->assertSamaHitungUlang((float) $angka[1], (float) $sesi[$ke]['keping_standar']['konvensional_g'], "{$n}: keping aplikasi = baris angka");
            $this->assertGreaterThan(1e-9, abs((float) $bintang[1] - (float) $sesi[$ke]['ms_g']), "{$n}: baris ber-bintang tidak dipakai");

            // Cetak: aplikasi tidak menulis bintang.
            $this->assertStringNotContainsString('*', $this->teksCetakApp($hitungan[$ke])['standar'], "{$n}: aplikasi mencetak nominal tanpa bintang");
        }

        foreach (array_diff(self::TITIK_TERHITUNG, self::KEMBAR_KEDUA) as $ke) {
            $this->assertFalse($sesi[$ke]['bintang'], "titik {$ke}: bukan keping kembar");
        }

        // Master: bintang cuma ada di titik 3, dan itu teks ketikan.
        $f3 = self::titikFx(3)['sert']['nominal'];

        $this->assertSame('200*', $f3['teks'] ?? null, 'master titik 3: `200*` teks');
        $this->assertFalse($f3['rumus'], 'master titik 3: diketik, bukan rumus');
        $this->assertSame('200*', $f3['teks_cetak']);

        foreach (array_diff(self::KEMBAR_KEDUA, [3]) as $ke) {
            $sert = self::titikFx($ke)['sert']['nominal'];

            $this->assertNull($sert['teks'] ?? null, "master titik {$ke}: nominal bukan teks");
            $this->assertStringNotContainsString('*', (string) $sert['teks_cetak'], "master titik {$ke}: tercetak tanpa bintang");
        }
    }

    // ------------------------------------------------------------------ MENUNGGU: rumus koreksi apung b

    /**
     * MENUNGGU TM (pertanyaan lab §2 dan §5). Rumus `b = (rho_udara - 1,2) * (1/rho_UUT - 1/rho_standar) * ms` di master:
     *  - titik 1 benar (ms = `AG29` = ms titik 1);
     *  - titik 2 dan 3 merujuk sel kosong (`AM26/AM29`, `AS26/AS29`), jadi b = 0 (kerusakan salin-tempel);
     *  - titik 4 `#VALUE!` (sel rujukan kosong + densitas tidak ada);
     *  - titik >= 5 menyalin `AG29` tanpa mengubah rujukan, sehingga memakai ms titik 1 (100 g) untuk SEMUA keping.
     * Aplikasi meniru master (`b_g` = master, sudah dikunci di tes rantai); `b_oiml_g` adalah b bila ms keping sendiri
     * dipakai. Selisihnya menggeser mT tercetak: keping kecil menyimpang jauh lebih besar dari MPE-nya. Aplikasi tidak
     * diubah; ini menunggu keputusan manajer teknis.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_menunggu_rumus_b_salin_tempel_master_ditiru_aplikasi_dengan_alternatif_terukur(): void
    {
        $w = self::wb();
        $rhoUdara = self::nilai($w['udara']['rho_udara']);
        $rhoAcuan = self::nilai($w['udara']['rho_acuan']);
        $ms1 = self::nilai($w['udara']['ms_titik_1']);
        $sesi = $this->perKe($this->hitungSesiApp()['titik']);

        $this->assertSamaExcel(self::titikFx(1)['fc']['ms'], $ms1, 'AG29 = ms titik 1');
        $this->assertSame(1.2, $rhoAcuan, 'AG26 = 1,2');

        foreach (self::TITIK_TERHITUNG as $ke) {
            $n = "titik {$ke}";
            $f = self::titikFx($ke)['fc'];
            $p = $sesi[$ke];
            $faktor = (1 / self::nilai($f['rho_uut']) - 1 / self::nilai($f['rho_standar']));
            $bBenar = ($rhoUdara - $rhoAcuan) * $faktor * self::nilai($f['ms']);

            // Alternatif aplikasi (ms keping sendiri) diturunkan dari sel master, tidak dari kode aplikasi.
            $this->assertSamaHitungUlang($bBenar, (float) $p['b_oiml_g'], "{$n}: b dengan ms keping sendiri", mutlak: 1e-15);

            if (in_array($ke, self::TITIK_B_NOL, true)) {
                $this->assertSame('salin_tempel_rusak', $f['pola_b'], "{$n}: pola b master");
                $this->assertCount(2, $f['acuan_kosong'], "{$n}: dua sel rujukan");

                foreach ($f['acuan_kosong'] as $sel) {
                    $this->assertNull($sel['nilai'], "{$n}: rujukan `{$sel['sel']}` kosong");
                }

                $this->assertSame(0.0, self::nilai($f['b']), "{$n}: master b = 0");
                $this->assertSame(0.0, (float) $p['b_g'], "{$n}: aplikasi meniru b = 0");
                $this->assertSame(0.0, (float) $p['b_jalur_master_g'], "{$n}: jalur master di aplikasi = 0");
                $this->assertGreaterThan(1e-6, abs($bBenar), "{$n}: b yang benar tidak nol");
                $this->assertSame($ke, $p['kotak_master'], "{$n}: kotak master");

                continue;
            }

            $this->assertSame('ms_titik_1', $f['pola_b'], "{$n}: pola b master");
            $this->assertStringContainsString('AG29', $f['rumus_b'], "{$n}: rumus b master merujuk AG29");
            $this->assertSamaHitungUlang(($rhoUdara - $rhoAcuan) * $faktor * $ms1, self::nilai($f['b']), "{$n}: b master = rumus dengan ms titik 1", mutlak: 1e-15);
            $this->assertSamaHitungUlang(self::nilai($f['b']), (float) $p['b_jalur_master_g'], "{$n}: jalur master di aplikasi = b master", mutlak: 1e-15);

            if ($ke === 1) {
                $this->assertSamaHitungUlang(self::nilai($f['b']), (float) $p['b_oiml_g'], 'titik 1: b benar = b master', mutlak: 1e-15);

                continue;
            }

            $this->assertGreaterThan(1e-9, abs(self::nilai($f['b']) - $bBenar), "{$n}: b master beda dari b dengan ms keping sendiri");
        }
    }

    /** Titik 4: rumus b master sama rusaknya dengan titik 2-3, ditambah densitas tidak ada, jadi `#VALUE!` (lihat B9B-4). */
    #[Group('menunggu-keputusan-tm')]
    public function test_menunggu_rumus_b_titik_4_juga_salin_tempel_rusak_di_master(): void
    {
        $f = self::titikFx(4)['fc'];

        $this->assertSame('salin_tempel_rusak', $f['pola_b']);
        $this->assertCount(2, $f['acuan_kosong']);

        foreach ($f['acuan_kosong'] as $sel) {
            $this->assertNull($sel['nilai'], "rujukan `{$sel['sel']}` kosong");
        }

        $this->assertSame('#VALUE!', $f['b']['teks']);
    }
}
