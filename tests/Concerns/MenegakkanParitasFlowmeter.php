<?php

namespace Tests\Concerns;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\FlowmeterCalculator;
use App\Services\Calibration\Profiles\FlowmeterProfile;
use App\Services\Calibration\TabelStandarFlowmeter;
use App\Services\GumCalculator;
use App\Support\FlowmeterMentah as M;
use App\Support\TataLetakSertifikat;
use PHPUnit\Framework\Attributes\Group;

/**
 * Perangkat bersama tes PARITAS Flowmeter Ultrasonic (Totalizer dan Flowrate): aplikasi lawan workbook master,
 * tahap demi tahap. Dipakai BERSAMA `MenegakkanParitas` (toleransi, `assertSamaExcel`, `keTitik`) oleh
 * `ParitasFlowmeterTotalizerTest` dan `ParitasFlowmeterFlowrateTest`.
 *
 * Fixture (`tests/Fixtures/paritas/flowmeter-{totalizer,flowrate}.json`, dibangun
 * `docs/skrip/gen-fixture-paritas-batch9b.py`) memuat tiga lapis:
 *  - sel master (`{sel, nilai}`): dasar, rantai, budget `E:L`, agregat, angka cetak;
 *  - `hitung_ulang`: rantai yang sama dengan tiga KEPUTUSAN APLIKASI diterapkan (B9B-1 Ut-water, B9B-2 rasio densitas,
 *    B9B-3 lantai CMC) dihitung dari sel master di Python, BUKAN dari kode aplikasi. Ini acuan tes SELISIH: aplikasi
 *    harus sama dengannya, dan harus berbeda dari master tepat di tempat yang tercatat;
 *  - `rekonstruksi`: bukti bahwa rantai Python itu sendiri mereproduksi sel cache master (selisih relatif maks 1e-13).
 *
 * Label tiap butir (lihat `docs/paritas-batch9b.md`): tes tanpa `Group` = SAMA dengan master; tes ber-`Group`
 * `menunggu-keputusan-tm` = SELISIH atau MENUNGGU, dikunci kedua sisinya (perilaku sekarang dan angka master).
 *
 * Kelas pemakai wajib menyediakan [namaFixture], [kelasProfil], dan [cetakSelisih].
 */
trait MenegakkanParitasFlowmeter
{
    /** Kolom cetak aplikasi lawan kunci `sertifikat` di fixture (`k` terpisah: `k_cetak`). */
    private const KOLOM_CETAK_FLOWMETER = ['standar' => 'std', 'uut' => 'uut', 'koreksi' => 'koreksi', 'u95_relatif' => 'u95_relatif'];

    /** Jalur bawah dan atas selisih uc/veff/U akibat B9B-1 (terukur, lihat `docs/paritas-batch9b.md` bagian 4). */
    private const SELISIH_B9B1_MIN = 1e-8;

    private const SELISIH_B9B1_MAKS = 1e-5;

    /** @return string nama berkas fixture tanpa `.json` */
    abstract protected static function namaFixture(): string;

    /** @return class-string<FlowmeterProfile> */
    abstract protected static function kelasProfil(): string;

    /**
     * Kolom cetak (nama kolom aplikasi: `standar`, `uut`, `koreksi`, `u95_relatif`, `k`) yang SENGAJA beda dari
     * master per titik (nomor urut 0), karena keputusan aplikasi B9B-2 atau B9B-3. Tes memastikan himpunannya
     * sama dengan yang diturunkan dari fixture, jadi deklarasi ini tidak bisa menyembunyikan selisih baru.
     *
     * @return array<int, list<string>>
     */
    abstract protected static function cetakSelisih(): array;

    // ------------------------------------------------------------------ bahan

    /** @return array<string, mixed> */
    private static function wb(): array
    {
        return self::fixtureParitas(static::namaFixture())['workbook'];
    }

    /** @return array<string, mixed> blok `spesifikasi_alat.flowmeter` seperti lembar kerja mengisinya */
    private static function blokSesiFlowmeter(): array
    {
        $k = self::wb()['konteks'];

        return [
            'mode' => self::wb()['mode'],
            'varian_metode' => 'ufm',
            'satuan' => $k['satuan']['nilai'],
            'resolusi' => self::nilai($k['resolusi']),
            'diameter_pipa_mm' => $k['diameter_pipa_mm']['nilai'],
            'ketebalan_pipa_mm' => $k['ketebalan_pipa_mm']['nilai'],
        ];
    }

    private function profilFlowmeter(): FlowmeterProfile
    {
        $kelas = static::kelasProfil();

        return new $kelas;
    }

    private function alatFlowmeter(): Equipment
    {
        $alat = new Equipment;
        $alat->forceFill(['nama_alat_kemampuan' => $this->profilFlowmeter()->namaAlatKemampuan()]);

        return $alat;
    }

    private function sesiFlowmeter(): CalibrationSession
    {
        $sesi = new CalibrationSession;
        $sesi->forceFill(['spesifikasi_alat' => [M::KUNCI_SESI => self::blokSesiFlowmeter()]]);

        return $sesi;
    }

    /** @return array<string, mixed> keluaran penuh `FlowmeterCalculator::hitungSesi()` untuk masukan master */
    private function hitungSesiApp(): array
    {
        $titik = [];

        foreach (self::wb()['titik'] as $i => $t) {
            $m = $t['masukan'];
            $titik[] = [
                'titik_ke' => $i + 1,
                'uut' => $m['uut']['nilai'],
                'std' => $m['std']['nilai'],
                'suhu_awal' => $m['suhu_awal']['nilai'],
                'suhu_akhir' => $m['suhu_akhir']['nilai'],
                'densitas_uut' => [],
            ];
        }

        $blok = self::blokSesiFlowmeter();
        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-08', fn (): array => (new FlowmeterCalculator)->hitungSesi($titik, [
            'mode' => $blok['mode'],
            'satuan' => $blok['satuan'],
            'resolusi' => $blok['resolusi'],
            'diameter_pipa_mm' => $blok['diameter_pipa_mm'],
            'ketebalan_pipa_mm' => $blok['ketebalan_pipa_mm'],
        ]));

        $this->assertSame([], $hasil['ditolak'], 'tidak ada titik ditolak kalkulator');
        $this->assertCount(count($titik), $hasil['titik'], 'jumlah titik hasil');

        return $hasil;
    }

    /**
     * Jalur produksi (`hitungPerGrup()`: preview, simpan, validator, hitung ulang) untuk masukan yang sama.
     *
     * @return list<array<string, mixed>> baris `hitungan`, urut titik
     */
    private function hitungProduksiFlowmeter(): array
    {
        $titik = [];

        foreach (self::wb()['titik'] as $i => $t) {
            $m = $t['masukan'];
            $titik[] = [
                'titik_ke' => $i + 1,
                'konteks' => [
                    'spesifikasi_alat' => [M::KUNCI_SESI => self::blokSesiFlowmeter()],
                    M::PERAN_UUT => $m['uut']['nilai'],
                    M::PERAN_STD => $m['std']['nilai'],
                    M::PERAN_SUHU_AWAL => $m['suhu_awal']['nilai'],
                    M::PERAN_SUHU_AKHIR => $m['suhu_akhir']['nilai'],
                ],
            ];
        }

        // Tanpa lingkup tanggal pembaca saklar gagal keras (audit paritas 10 Des 2026): tanggal dipatok 2026-12-08 (sebelum
        // penetapan ikut master 10 Des) kecuali pemanggil sudah membuka lingkupnya sendiri.
        $gerbang = app(ParameterKeputusanMetode::class);
        $hitung = fn (): ?array => $this->profilFlowmeter()->hitungPerGrup($titik, $this->alatFlowmeter());
        $hasil = $gerbang->tanggalLingkup() === null ? $gerbang->untukTanggal('2026-12-08', $hitung) : $hitung();

        $this->assertNotNull($hasil, 'profil harus menghitung');
        $this->assertSame([], $hasil['belum_dihitung'], 'tidak ada titik ditahan');
        $this->assertCount(count($titik), $hasil['hitungan'], 'satu baris hitungan per titik');

        return $hasil['hitungan'];
    }

    /**
     * @param  list<array<string, mixed>>  $daftar
     * @return array<string, array<string, mixed>> dikunci nama `sumber`
     */
    private static function perSumber(array $daftar): array
    {
        $hasil = [];

        foreach ($daftar as $baris) {
            $hasil[(string) $baris['sumber']] = $baris;
        }

        return $hasil;
    }

    /** Titik yang rentang densitas master mencaplok kolom titik lain (B9B-2). */
    private static function titikDenganB9b2(): array
    {
        return array_keys(array_filter(self::wb()['titik'], static fn (array $t): bool => $t['hulu']['rho_tambahan'] !== []));
    }

    // ------------------------------------------------------------------ SAMA: pemilihan dan konstanta

    public function test_profil_terpilih_dari_registry(): void
    {
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alatFlowmeter());

        $this->assertInstanceOf(static::kelasProfil(), $profil, 'profil menurut nama alat kemampuan');
        $this->assertSame(self::wb()['mode'], $profil->mode(), 'mode profil = mode workbook');
    }

    /** Geometri pipa: luas A (`PERHITUNGAN U95%`), u_A, rata-rata diameter luar dan tebal dinding, pi = 3,14 dari master. */
    public function test_geometri_pipa_sama_dengan_workbook(): void
    {
        $g = self::wb()['geometri'];
        $app = $this->hitungSesiApp()['geometri'];

        $this->assertSamaExcel($g['diameter_rata'], $app['diameter_luar'], 'diameter luar rata-rata');
        $this->assertSamaExcel($g['tebal_rata'], $app['ketebalan'], 'tebal dinding rata-rata');
        $this->assertSamaExcel($g['A'], $app['a'], 'luas penampang A');
        $this->assertSamaExcel($g['u_A'], $app['u_a'], 'u_A');
    }

    /** Pita CMC (`DATABASE!R5:S6`): label, batas, dan persen of reading. */
    public function test_pita_cmc_sama_dengan_workbook(): void
    {
        $pita = (new TabelStandarFlowmeter)->semuaPitaCmc(self::wb()['mode']);
        $master = self::wb()['pita_cmc'];

        $this->assertCount(count($master), $pita, 'jumlah pita');

        foreach ($master as $i => $p) {
            $this->assertSame($p['label']['nilai'], $pita[$i]['label'], "pita {$i}: label {$p['label']['sel']}");
            $this->assertSamaExcel($p['persen'], (float) $pita[$i]['cmc_persen_of_reading'], "pita {$i}: persen of reading");
            $this->assertEqualsWithDelta((float) $p['min'], (float) $pita[$i]['min'], 1e-12, "pita {$i}: batas bawah");
            $this->assertEqualsWithDelta((float) $p['maks'], (float) $pita[$i]['maks'], 1e-12, "pita {$i}: batas atas");
        }
    }

    // ------------------------------------------------------------------ SAMA: hulu per titik

    /**
     * Rata-rata UUT dan standar, baris tabel standar terdekat (`standard`, `uut`, koreksi, persen of reading, `u`),
     * koreksi titik tabel, standar terkoreksi sederhana, STDEV selisih, dan densitas standar. `std_terkoreksi` dan
     * `deviasi` hanya untuk titik tanpa selisih B9B-2 (titik itu dikunci di tes SELISIH).
     */
    public function test_hulu_tiap_titik_sama_dengan_workbook(): void
    {
        $hasil = $this->hitungSesiApp();
        $flowrate = self::wb()['mode'] === 'flowrate';

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $h = $t['hulu'];
            $p = $hasil['titik'][$i];

            $this->assertSamaExcel($h['uut_rata'], $p['uut_rata'], "{$n}: rata-rata UUT");
            $this->assertSamaExcel($h['std_rata'], $p['std_rata'], "{$n}: rata-rata standar");
            $this->assertSamaExcel($h['nearest'], $p['baris_tabel']['standard'], "{$n}: baris tabel standar terdekat");

            foreach (['standard', 'uut', 'koreksi', 'persen_of_reading', 'u'] as $kolom) {
                $this->assertSamaExcel($t['tabel_standar'][$kolom], (float) $p['baris_tabel'][$kolom], "{$n}: tabel standar {$kolom}");
            }

            $this->assertSamaExcel($h['koreksi'], $p['koreksi_standar'], "{$n}: koreksi titik tabel");
            $this->assertSamaExcel($h['std_terkoreksi_simpel'], $p['std_terkoreksi_simpel'], "{$n}: standar terkoreksi sederhana");
            $this->assertSamaExcel($h['stdev_selisih'], $p['simpangan_baku_standar'], "{$n}: STDEV selisih standar-UUT");
            $this->assertSamaExcel($h['rho_bersih'], $p['densitas_standar'], "{$n}: densitas standar (kolom suhu titik sendiri)");

            if ($flowrate) {
                $this->assertSamaExcel($h['sd_maks'], (float) $p['simpangan_baku_uut'], "{$n}: STDEV UUT terbesar");
            }

            if ($h['rho_tambahan'] === []) {
                $this->assertSamaExcel($h['std_terkoreksi'], $p['std_terkoreksi'], "{$n}: standar terkoreksi");
                $this->assertSamaExcel($h['deviasi'], $p['deviasi'], "{$n}: deviasi (standar terkoreksi - UUT)");
            }
        }
    }

    // ------------------------------------------------------------------ SAMA: budget dan agregasi

    /**
     * Komponen budget baris demi baris (`PERHITUNGAN U95%` kolom E:L): urutan, nilai mentah E, pembagi F, vi G, u H,
     * ci I, dan J/K/L diturunkan dari komponen aplikasi. Dikecualikan: `suhu_fluida` E/H/J/K/L (B9B-1, tes SELISIH)
     * dan ci `suhu_fluida` di titik ber-B9B-2.
     */
    public function test_komponen_budget_sama_dengan_workbook_kecuali_suhu_fluida(): void
    {
        $hasil = $this->hitungSesiApp();
        $b9b2 = self::titikDenganB9b2();

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $app = $hasil['titik'][$i]['budget'];

            $this->assertSame(
                array_column($t['budget'], 'sumber'),
                array_column($app, 'sumber'),
                "{$n}: urutan dan nama komponen",
            );

            foreach ($t['budget'] as $j => $m) {
                $k = $app[$j];
                $nama = "{$n}: {$m['sumber']} (baris {$m['baris']})";

                $this->assertSamaExcel($m['F'], (float) $k['pembagi'], "{$nama}: pembagi (F)");
                $this->assertSamaExcel($m['G'], (float) $k['vi'], "{$nama}: vi (G)");

                if ($m['sumber'] === 'suhu_fluida') {
                    if (! in_array($i, $b9b2, true)) {
                        $this->assertSamaExcel($m['I'], (float) $k['ci'], "{$nama}: ci (I)");
                    }

                    continue;
                }

                $uici = (float) $k['u'] * (float) $k['ci'];

                $this->assertSamaExcel($m['E'], (float) $k['u_mentah'], "{$nama}: nilai mentah (E)");
                $this->assertSamaExcel($m['H'], (float) $k['u'], "{$nama}: u (H)");
                $this->assertSamaExcel($m['I'], (float) $k['ci'], "{$nama}: ci (I)");
                $this->assertSamaExcel($m['J'], $uici, "{$nama}: u*ci (J)");
                $this->assertSamaExcel($m['K'], $uici ** 2, "{$nama}: (u*ci)^2 (K)");
                $this->assertSamaExcel($m['L'], $uici ** 4 / (float) $k['vi'], "{$nama}: (u*ci)^4/vi (L)");
            }
        }
    }

    /**
     * Agregasi GUM: komponen MASTER (u = H, ci = I, vi = G) dioper ke `GumCalculator::agregasiBudget()`. uc, veff, k
     * (TINV) dan U harus sama dengan sel master (`SUM`, `SQRT`, `TINV`). Ini membuktikan agregasinya sama, terpisah
     * dari selisih komponen.
     */
    public function test_agregasi_gum_dari_komponen_master_sama_dengan_workbook(): void
    {
        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $a = $t['agregat'];

            $komponen = array_map(static fn (array $b): array => [
                'u' => self::nilai($b['H']),
                'ci' => self::nilai($b['I']),
                'vi' => self::nilai($b['G']),
            ], $t['budget']);

            $gum = (new GumCalculator)->agregasiBudget($komponen);
            $jumlahK = array_sum(array_map(static fn (array $c): float => ($c['u'] * $c['ci']) ** 2, $komponen));
            $jumlahL = array_sum(array_map(static fn (array $c): float => ($c['u'] * $c['ci']) ** 4 / $c['vi'], $komponen));

            $this->assertSamaExcel($a['sum_K'], $jumlahK, "{$n}: jumlah (u*ci)^2");
            $this->assertSamaExcel($a['sum_L'], $jumlahL, "{$n}: jumlah (u*ci)^4/vi");
            $this->assertSamaExcel($a['uc'], (float) $gum['ketidakpastian_gabungan'], "{$n}: uc");
            $this->assertSamaExcel($a['veff'], (float) $gum['derajat_kebebasan_efektif'], "{$n}: veff");
            $this->assertKSamaExcel($a['k'], (float) $gum['faktor_cakupan_k'], "{$n}: k (TINV)");
            $this->assertUSamaExcel($a['U'], (float) $gum['ketidakpastian_diperluas'], "{$n}: U = k * uc");
        }
    }

    // ------------------------------------------------------------------ SAMA: jalur produksi

    /**
     * `hitungPerGrup()` memberi angka yang SAMA PERSIS (`assertSame`) dengan `hitungSesi()`, dan jejak audit
     * (`type_b_components`) tiap komponen non-suhu sama dengan sel master: u, ci, vi, dan u*ci. Kode metode
     * tersimpan = konstanta profil (lihat tes MENUNGGU kode metode).
     */
    public function test_jalur_produksi_sama_dengan_hitung_sesi_dan_jejak_sama_dengan_workbook(): void
    {
        $hasil = $this->hitungSesiApp();
        $hitungan = $this->hitungProduksiFlowmeter();
        $b9b2 = self::titikDenganB9b2();

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $p = $hasil['titik'][$i];
            $h = $hitungan[$i];

            $this->assertSame($i + 1, $h['titik_ke'], "{$n}: nomor titik");
            $this->assertSame($p['std_terkoreksi'], $h['titik_ukur'], "{$n}: titik_ukur = standar terkoreksi");
            $this->assertSame($p['uut_rata'], $h['rata_rata'], "{$n}: rata_rata = rata-rata UUT");
            $this->assertSame($p['deviasi'], $h['koreksi'], "{$n}: koreksi = deviasi (standar - UUT)");
            $this->assertSame(-$p['deviasi'], $h['error'], "{$n}: error = -deviasi");
            $this->assertSame($p['ketidakpastian_gabungan'], $h['ketidakpastian_gabungan'], "{$n}: uc");
            $this->assertSame($p['faktor_cakupan_k'], $h['faktor_cakupan_k'], "{$n}: k");
            $this->assertSame($p['derajat_kebebasan_efektif'], $h['derajat_kebebasan_efektif'], "{$n}: veff");
            $this->assertSame($p['u95_sertifikat'], $h['ketidakpastian_diperluas'], "{$n}: U95 sertifikat");
            $this->assertSame(FlowmeterProfile::KODE_METODE, $h['metode'], "{$n}: kode metode tersimpan");

            $jejak = self::perSumber($h['type_b_components']);

            foreach (['perbandingan_cmc', 'jejak_titik'] as $sumber) {
                $this->assertArrayHasKey($sumber, $jejak, "{$n}: baris jejak {$sumber}");
            }

            foreach ($t['budget'] as $m) {
                $this->assertArrayHasKey($m['sumber'], $jejak, "{$n}: jejak komponen {$m['sumber']}");

                if ($m['sumber'] === 'suhu_fluida') {
                    continue;
                }

                $j = $jejak[$m['sumber']];
                $nama = "{$n}: jejak {$m['sumber']}";

                $this->assertSamaExcel($m['H'], (float) $j['u_baku'], "{$nama}: u (H)");
                $this->assertSamaExcel($m['I'], (float) $j['ci'], "{$nama}: ci (I)");
                $this->assertSamaExcel($m['G'], (float) $j['vi'], "{$nama}: vi (G)");
                $this->assertSamaExcel($m['J'], (float) $j['nilai'], "{$nama}: u*ci (J)");
            }

            if ($b9b2 !== [] && in_array($i, $b9b2, true)) {
                continue;
            }

            $this->assertSamaExcel($t['hulu']['std_terkoreksi'], (float) $h['titik_ukur'], "{$n}: titik_ukur tersimpan = standar terkoreksi master");
            $this->assertSamaExcel($t['hulu']['deviasi'], (float) $h['koreksi'], "{$n}: koreksi tersimpan = deviasi master");
        }
    }

    // ------------------------------------------------------------------ SAMA: angka cetak

    /**
     * Teks cetak aplikasi untuk satu titik, dibangun dari baris `hitungPerGrup()` lewat pintu yang sama dengan
     * `CertificateSnapshotBuilder`: standar = UUT + koreksi (`nilaiStandarDariKoreksi`), koreksi bertanda profil,
     * format dan desimal dari profil.
     *
     * @param  array<string, mixed>  $h
     * @return array<string, string> teks per kolom (titik desimal)
     */
    private function teksCetakApp(array $h): array
    {
        $profil = $this->profilFlowmeter();
        $sesi = $this->sesiFlowmeter();
        $blok = self::blokSesiFlowmeter();
        $titikUkur = (float) $h['titik_ukur'];

        $this->assertTrue($profil->nilaiStandarDariKoreksi(), 'standar cetak = UUT + koreksi');

        $baris = [
            'standard_value' => $h['rata_rata'] + $h['koreksi'],
            'unit_under_test' => $h['rata_rata'],
            'correction' => $profil->tandaKoreksiSertifikat() * $h['koreksi'],
            'u95' => $h['ketidakpastian_diperluas'],
            'desimal' => $profil->desimalSertifikatTitikSesi($sesi, $titikUkur, $blok['satuan']) ?? $profil->desimalSertifikat(),
            'desimal_u95' => $profil->desimalU95TitikSesi($sesi, $titikUkur, $blok['satuan']) ?? $profil->desimalU95(),
            'tanda_nol' => $profil->tandaNolDicetak(),
            'standar_ringkas' => $profil->nolBelakangStandarDibuang(),
            'format' => TataLetakSertifikat::normalisasiFormat($profil->formatKolomSertifikat($sesi, $titikUkur, $blok['satuan'])),
        ];

        $teks = [];

        foreach (array_keys(self::KOLOM_CETAK_FLOWMETER) as $kolom) {
            $teks[$kolom] = self::keTitik(TataLetakSertifikat::teksSel($baris, $kolom, [], (int) $baris['desimal']));
        }

        $teks['k'] = self::keTitik(TataLetakSertifikat::teksK($baris, (float) $h['faktor_cakupan_k']));

        return $teks;
    }

    /**
     * Teks cetak MASTER per titik (`SERTIFIKAT`), kunci kolom aplikasi.
     *
     * @return array<string, string>
     */
    private static function teksCetakMaster(int $i): array
    {
        $s = self::wb()['titik'][$i]['sertifikat'];
        $teks = [];

        foreach (self::KOLOM_CETAK_FLOWMETER as $kolomApp => $kolomMaster) {
            $teks[$kolomApp] = (string) $s[$kolomMaster]['teks'];
        }

        $teks['k'] = (string) self::wb()['k_cetak']['teks'];

        return $teks;
    }

    /**
     * Teks cetak dari rantai `hitung_ulang` (keputusan aplikasi diterapkan), kunci kolom aplikasi.
     *
     * @return array<string, string>
     */
    private static function teksCetakHitungUlang(int $i): array
    {
        $c = self::wb()['hitung_ulang']['titik'][$i]['cetak'];
        $teks = [];

        foreach (self::KOLOM_CETAK_FLOWMETER as $kolomApp => $kolomMaster) {
            $teks[$kolomApp] = (string) $c[$kolomMaster];
        }

        $teks['k'] = (string) $c['k'];

        return $teks;
    }

    /** Format sel tabel hasil aplikasi = format sel master (`SERTIFIKAT`): standar, UUT, koreksi, U95 relatif, k. */
    public function test_format_sel_tabel_hasil_sama_dengan_workbook(): void
    {
        $format = $this->profilFlowmeter()->formatKolomSertifikat(
            $this->sesiFlowmeter(),
            (float) self::wb()['titik'][0]['hulu']['std_terkoreksi']['nilai'],
            self::blokSesiFlowmeter()['satuan'],
        );

        $s = self::wb()['titik'][0]['sertifikat'];

        foreach (self::KOLOM_CETAK_FLOWMETER as $kolomApp => $kolomMaster) {
            $this->assertSame($s[$kolomMaster]['format'], $format[$kolomApp] ?? null, "format kolom {$kolomApp} ({$s[$kolomMaster]['sel']})");
        }

        $this->assertSame(self::wb()['k_cetak']['format'], $format['k'] ?? null, 'format kolom k ('.self::wb()['k_cetak']['sel'].')');
    }

    /**
     * Angka yang TERCETAK, kolom yang tidak diumumkan beda: teks aplikasi sama persis dengan teks master.
     * Kolom yang beda (B9B-2/B9B-3) dikunci di tes SELISIH.
     */
    public function test_angka_cetak_sama_dengan_workbook_kecuali_kolom_selisih(): void
    {
        $hitungan = $this->hitungProduksiFlowmeter();

        foreach (array_keys(self::wb()['titik']) as $i) {
            $n = 'titik '.($i + 1);
            $app = $this->teksCetakApp($hitungan[$i]);
            $master = self::teksCetakMaster($i);

            foreach ($master as $kolom => $teksMaster) {
                if (in_array($kolom, static::cetakSelisih()[$i] ?? [], true)) {
                    continue;
                }

                $this->assertSame($teksMaster, $app[$kolom], "{$n}: cetak {$kolom}");
            }
        }
    }

    /**
     * Deklarasi `cetakSelisih()` = himpunan kolom yang beda antara cetak master dan cetak rantai aplikasi
     * (`hitung_ulang`). Selisih cetak baru yang belum dicatat membuat tes ini merah.
     */
    public function test_kolom_cetak_selisih_sama_dengan_deklarasi(): void
    {
        $turunan = [];

        foreach (array_keys(self::wb()['titik']) as $i) {
            $beda = array_keys(array_filter(
                self::teksCetakMaster($i),
                static fn (string $teks, string $kolom): bool => $teks !== self::teksCetakHitungUlang($i)[$kolom],
                ARRAY_FILTER_USE_BOTH,
            ));

            if ($beda !== []) {
                $turunan[$i] = $beda;
            }
        }

        $this->assertSame(static::cetakSelisih(), $turunan, 'kolom cetak yang beda dari master per titik');
    }

    // ------------------------------------------------------------------ SELISIH B9B-1: Ut-water

    /**
     * SELISIH B9B-1 (pertanyaan lab Flowmeter bagian 12). Master `PERHITUNGAN U95%!I24` (`Ut-water`) menunjuk
     * `'PERHITUNGAN FC'!Q52-Q54` (Totalizer) atau `P53-P55` (Flowrate): kolom di luar blok suhu, sel kosong, jadi
     * `Ut-water` SELALU 0 walau labelnya `(Tmax-Tmin)Water`. Aplikasi menghitungnya dari suhu air sesi:
     * `(Tmax-Tmin)/(2 sqrt 3)`. Arahnya aman (u membesar). Dikunci: master 0 dan u_temperature master; aplikasi =
     * rantai `hitung_ulang`, komponen `suhu_fluida` berbeda dari E/H master, dan uc/veff/U bergeser kecil
     * (jalur 1e-8 sampai 1e-5 relatif). Dihitung benar, selisih ditulis (`AGENTS.md`).
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b9b1_ut_water_master_nol_aplikasi_dari_suhu_air(): void
    {
        $u = self::wb()['suhu_u95'];
        $hu = self::wb()['hitung_ulang'];
        $hasil = $this->hitungSesiApp();

        // Sisi master: Ut-water menunjuk sel kosong.
        $this->assertSame(0.0, self::nilai($u['ut_water_selisih']), 'master I24: selisih suhu air = sel kosong = 0');
        $this->assertSame(0.0, self::nilai($u['ut_water']), 'master: Ut-water = 0');
        $this->assertSamaHitungUlang(
            sqrt(self::nilai($u['yokogawa_u']) ** 2 + self::nilai($u['termokopel_u']) ** 2),
            self::nilai($u['u_temperature']),
            'master: u_temperature tanpa suku Ut-water',
        );

        // Sisi aplikasi: (Tmax - Tmin) / (2 sqrt 3) atas semua suhu air sesi.
        $suhu = array_map('floatval', $hu['suhu_dipakai']);
        $utWater = (max($suhu) - min($suhu)) / (2 * sqrt(3));
        $this->assertSamaHitungUlang($utWater, (float) $hu['ut_water'], 'rantai hitung ulang: Ut-water dari suhu air');
        $this->assertGreaterThan(0.0, $utWater, 'suhu air sesi punya rentang, jadi Ut-water > 0');
        $this->assertSamaHitungUlang((float) $hu['u_temperature'], (float) $hasil['u_temperature'], 'aplikasi: u_temperature');

        $relatif = abs($hasil['u_temperature'] - self::nilai($u['u_temperature'])) / self::nilai($u['u_temperature']);
        $this->assertGreaterThan(1e-3, $relatif, 'u_temperature aplikasi beda dari master');
        $this->assertLessThan(1e-1, $relatif, 'selisihnya kecil (satu suku kecil di bawah akar)');
        $this->assertGreaterThan(self::nilai($u['u_temperature']), $hasil['u_temperature'], 'arah aman: aplikasi lebih besar');

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $acuan = $hu['titik'][$i];
            $p = $hasil['titik'][$i];
            $app = self::perSumber($p['budget'])['suhu_fluida'];
            $ref = self::perSumber($acuan['budget'])['suhu_fluida'];
            $master = self::perSumber($t['budget'])['suhu_fluida'];

            // Komponen: aplikasi = rantai hitung ulang, bukan E/H master.
            $this->assertSamaHitungUlang((float) $ref['u_mentah'], (float) $app['u_mentah'], "{$n}: suhu_fluida nilai mentah");
            $this->assertSamaHitungUlang((float) $ref['u'], (float) $app['u'], "{$n}: suhu_fluida u");
            $this->assertGreaterThan(1e-3, abs($app['u'] - self::nilai($master['H'])) / self::nilai($master['H']), "{$n}: suhu_fluida u beda dari master H");
            $this->assertGreaterThan(self::nilai($master['H']), (float) $app['u'], "{$n}: arah aman");

            // Agregat: aplikasi = rantai hitung ulang; beda dari master hanya sedikit.
            $this->assertSamaHitungUlang((float) $acuan['uc'], (float) $p['ketidakpastian_gabungan'], "{$n}: uc aplikasi");
            $this->assertSamaHitungUlang((float) $acuan['veff'], (float) $p['derajat_kebebasan_efektif'], "{$n}: veff aplikasi");
            $this->assertSamaHitungUlang((float) $acuan['k'], (float) $p['faktor_cakupan_k'], "{$n}: k aplikasi", rel: 0.0, mutlak: 1e-9);
            $this->assertSamaHitungUlang((float) $acuan['U'], (float) $p['ketidakpastian_diperluas'], "{$n}: U aplikasi", rel: 1e-9);

            foreach ([
                'uc' => [$t['agregat']['uc'], $p['ketidakpastian_gabungan']],
                'veff' => [$t['agregat']['veff'], $p['derajat_kebebasan_efektif']],
                'U' => [$t['agregat']['U'], $p['ketidakpastian_diperluas']],
            ] as $nama => [$excel, $aplikasi]) {
                $rel = abs((float) $aplikasi - self::nilai($excel)) / abs(self::nilai($excel));

                $this->assertGreaterThan(self::SELISIH_B9B1_MIN, $rel, "{$n}: {$nama} aplikasi beda dari master ({$excel['sel']})");
                $this->assertLessThan(self::SELISIH_B9B1_MAKS, $rel, "{$n}: selisih {$nama} masih seukuran efek Ut-water");
            }
        }
    }

    // ------------------------------------------------------------------ SELISIH B9B-3: lantai CMC

    /**
     * SELISIH B9B-3 (pertanyaan lab Flowmeter bagian 2, dikunci `FlowmeterLantaiCmcTest`). Master: sel CMC di blok
     * titik KOSONG (`MAX` atas satu angka, kadang teks `CMC`), jadi `U95 = U` tanpa lantai. Aplikasi memasang lantai:
     * `U95 = max(U; CMC% x UUT / 100)` dengan pita `DATABASE!S5:S6`. Titik yang U-nya di atas lantai tidak berubah;
     * yang di bawahnya naik ke lantai (cetak U95 relatif ikut naik). Dikunci per titik: lantai dan penggunaannya
     * sama dengan rantai `hitung_ulang`; master tanpa lantai.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b9b3_lantai_cmc_master_kosong_aplikasi_memasang(): void
    {
        $hasil = $this->hitungSesiApp();
        $pernahDipakai = false;

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $acuan = self::wb()['hitung_ulang']['titik'][$i];
            $p = $hasil['titik'][$i];
            $a = $t['agregat'];

            // Sisi master: sel CMC kosong atau teks, U95 = U.
            $this->assertNotEmpty($a['sel_cmc_kosong'], "{$n}: sel CMC master yang dibaca");

            foreach ($a['sel_cmc_kosong'] as $sel) {
                $this->assertFalse(is_numeric($sel['nilai']), "{$n}: sel CMC master {$sel['sel']} kosong atau teks");
            }

            $this->assertSamaExcel($a['U'], self::nilai($a['u95']), "{$n}: master U95 = U (tanpa lantai)");

            // Sisi aplikasi: lantai dari pita, sama dengan rantai hitung ulang.
            $this->assertSame($acuan['pita']['label'], $p['pita_cmc']['label'], "{$n}: pita CMC");
            $this->assertSamaHitungUlang((float) $acuan['pita']['persen'], (float) $p['pita_cmc']['cmc_persen_of_reading'], "{$n}: persen pita");
            $this->assertSamaHitungUlang((float) $acuan['lantai_cmc'], (float) $p['lantai_cmc'], "{$n}: lantai CMC");
            $this->assertSamaHitungUlang((float) $p['pita_cmc']['cmc_persen_of_reading'] * $p['uut_rata'] / 100, (float) $p['lantai_cmc'], "{$n}: lantai = persen x UUT / 100");
            $this->assertSame((bool) $acuan['lantai_dipakai'], (bool) $p['lantai_cmc_dipakai'], "{$n}: lantai dipakai");
            $this->assertSamaHitungUlang((float) $acuan['u95'], (float) $p['u95_sertifikat'], "{$n}: U95 sertifikat aplikasi", rel: 1e-9);

            if ($acuan['lantai_dipakai']) {
                $pernahDipakai = true;
                $this->assertSamaHitungUlang((float) $p['lantai_cmc'], (float) $p['u95_sertifikat'], "{$n}: U95 = lantai");
                $this->assertGreaterThan(self::nilai($a['u95']) * (1 + 1e-3), (float) $p['u95_sertifikat'], "{$n}: aplikasi di atas master (arah aman)");
            } else {
                $this->assertSame($p['ketidakpastian_diperluas'], $p['u95_sertifikat'], "{$n}: lantai tidak dipakai, U95 = U");
                $this->assertGreaterThan($p['lantai_cmc'], $p['ketidakpastian_diperluas'], "{$n}: U di atas lantainya");
            }
        }

        $this->assertSame(
            $pernahDipakai,
            $this->lantaiTerpakaiDiCetak(),
            'lantai terpakai hanya bila ada kolom cetak u95_relatif yang beda dari master',
        );
    }

    /** Apakah deklarasi `cetakSelisih()` memuat `u95_relatif` (jejak B9B-3 di angka cetak). */
    private function lantaiTerpakaiDiCetak(): bool
    {
        foreach (static::cetakSelisih() as $kolom) {
            if (in_array('u95_relatif', $kolom, true)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ MENUNGGU: kode metode

    /**
     * MENUNGGU TM (pertanyaan lab Flowmeter-Gravimetri, butir kecil). Master mencetak kode Instruksi Kerja
     * `SIDIK-IK-CAL-0528_Rev.6` di `SERTIFIKAT!O12`, sedangkan aplikasi memakai `Rev.4`: revisi yang tercantum
     * di lampiran akreditasi. Mana yang dicetak menunggu keputusan manajer teknis; tes mengunci kedua sisi.
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_menunggu_kode_metode_master_rev6_aplikasi_rev4(): void
    {
        $kode = self::wb()['cetak_info']['kode_metode'];

        $this->assertSame('SIDIK-IK-CAL-0528_Rev.6', $kode['nilai'], "master {$kode['sel']}");
        $this->assertSame('SIDIK-IK-CAL-0528_Rev.4', FlowmeterProfile::KODE_METODE, 'aplikasi: konstanta profil');

        foreach ($this->hitungProduksiFlowmeter() as $h) {
            $this->assertSame(FlowmeterProfile::KODE_METODE, $h['metode'], 'aplikasi: kode metode tersimpan per titik');
        }
    }

    // ------------------------------------------------------------------ saklar keputusan metode (sapu paritas 8 Des 2026)

    /**
     * Pasang penetapan uji untuk `$pilihan` (kunci => nilai) lalu jalankan `$jalan` pada tanggal sesudah berlakunya.
     * Registri dipulihkan di akhir, apa pun hasilnya.
     *
     * @param  array<string, string>  $pilihan
     */
    private function denganPenetapan(array $pilihan, callable $jalan): mixed
    {
        $isi = json_decode((string) file_get_contents(base_path(ParameterKeputusanMetode::BERKAS)), true, 512, JSON_THROW_ON_ERROR);

        foreach ($isi['parameter'] as &$p) {
            if (isset($pilihan[$p['kunci']])) {
                $p['penetapan'] = [];
                $p['penetapan'][] = [
                    'nomor' => 1,
                    'berlaku_mulai' => '2026-12-01',
                    'dicatat_pada' => '2026-12-01',
                    'tanggal_keputusan' => '2026-12-01',
                    'nilai' => $pilihan[$p['kunci']],
                    'diputuskan_oleh' => 'Manajer Teknis (uji, bukan keputusan nyata)',
                    'alasan' => 'simulasi jawaban TM untuk menguji pilihan non-bawaan',
                    'rujukan' => 'tes otomatis, bukan lembar centang',
                ];
            }
        }

        unset($p);

        try {
            ParameterKeputusanMetode::pakai($isi);

            return app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-06', $jalan);
        } finally {
            ParameterKeputusanMetode::lupakan();
        }
    }

    /** Bawaan saklar = perilaku produksi sebelumnya: Ut-water dihitung dan lantai CMC dipasang (angka sama dengan hitungSesiApp). */
    public function test_saklar_bawaan_tidak_mengubah_angka_produksi(): void
    {
        ParameterKeputusanMetode::lupakan();
        $app = $this->hitungSesiApp();

        foreach ($this->hitungProduksiFlowmeter() as $i => $h) {
            $this->assertSame((float) $app['titik'][$i]['u95_sertifikat'], (float) $h['ketidakpastian_diperluas'], 'titik '.($i + 1).': U95 bawaan');
            $this->assertSame((float) $app['titik'][$i]['ketidakpastian_gabungan'], (float) $h['ketidakpastian_gabungan'], 'titik '.($i + 1).': uc bawaan');
        }
    }

    /** B9B-1 + B9B-3: kedua pilihan `master` bersama = uc, veff, k, dan U95 sel Excel. */
    public function test_saklar_ut_water_dan_lantai_cmc_pilihan_master_sama_dengan_excel(): void
    {
        $kode = (new (static::kelasProfil()))->kode();
        $hasil = $this->denganPenetapan(
            [$kode.'.ut_water' => 'master', $kode.'.lantai_cmc' => 'master'],
            fn (): array => $this->hitungProduksiFlowmeter(),
        );

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $h = $hasil[$i];

            // Toleransi 1e-8 relatif: B9B-2 (Totalizer titik 2, sudah diputuskan, tidak diubah) menggeser uc sekitar 2e-10.
            $this->assertSamaHitungUlang(self::nilai($t['agregat']['uc']), (float) $h['ketidakpastian_gabungan'], "{$n}: uc {$t['agregat']['uc']['sel']}", rel: 1e-8);
            $this->assertSamaHitungUlang(self::nilai($t['agregat']['veff']), (float) $h['derajat_kebebasan_efektif'], "{$n}: veff {$t['agregat']['veff']['sel']}", rel: 1e-8);
            $this->assertSamaHitungUlang(self::nilai($t['agregat']['U']), (float) $h['ketidakpastian_diperluas'], "{$n}: U95 tanpa lantai {$t['agregat']['U']['sel']}", rel: 1e-8);
        }
    }

    /** B9B-3 saja: lantai CMC dicabut, U95 = U hasil budget (tanpa lantai), Ut-water tetap dihitung. */
    public function test_saklar_lantai_cmc_master_mencabut_lantai_saja(): void
    {
        $kode = (new (static::kelasProfil()))->kode();
        $app = $this->hitungSesiApp();
        $hasil = $this->denganPenetapan([$kode.'.lantai_cmc' => 'master'], fn (): array => $this->hitungProduksiFlowmeter());

        foreach ($hasil as $i => $h) {
            $this->assertSame((float) $app['titik'][$i]['ketidakpastian_diperluas'], (float) $h['ketidakpastian_diperluas'], 'titik '.($i + 1).': U95 = U hitung');
        }
    }

    /** B9B-1 saja: Ut-water nol, hanya komponen suhu fluida yang berubah (uc = Excel bila B9B-2 tidak menyentuh budget). */
    public function test_saklar_ut_water_master_membuat_komponen_suhu_sama_dengan_excel(): void
    {
        $kode = (new (static::kelasProfil()))->kode();
        $hasil = $this->denganPenetapan([$kode.'.ut_water' => 'master'], fn (): array => $this->hitungProduksiFlowmeter());

        foreach (self::wb()['titik'] as $i => $t) {
            $this->assertSamaHitungUlang(self::nilai($t['agregat']['uc']), (float) $hasil[$i]['ketidakpastian_gabungan'], 'titik '.($i + 1).": uc {$t['agregat']['uc']['sel']}", rel: 1e-8);
        }
    }

    /**
     * Keputusan pemilik 9 Des 2026 (ikut master), berlaku sesi >= 2026-12-10: `*.lantai_cmc` = `master`, jadi U95 = U
     * hitung (tanpa lantai CMC). Sesi bertanggal 9 Des tetap `dipasang`: U95 = max(U, lantai).
     */
    public function test_penetapan_pemilik_9_des_lantai_cmc_ikut_master_sesi_lama_tidak_bergeser(): void
    {
        ParameterKeputusanMetode::lupakan();
        $gerbang = app(ParameterKeputusanMetode::class);
        $app = $this->hitungSesiApp();

        $lama = $gerbang->untukTanggal('2026-12-09', fn (): array => $this->hitungProduksiFlowmeter());
        $baru = $gerbang->untukTanggal('2026-12-10', fn (): array => $this->hitungProduksiFlowmeter());

        foreach (self::wb()['titik'] as $i => $t) {
            $n = 'titik '.($i + 1);
            $this->assertSame((float) $app['titik'][$i]['u95_sertifikat'], (float) $lama[$i]['ketidakpastian_diperluas'], "{$n}: sesi 9 Des tetap dengan lantai");
            // Sesi 10 Des: lantai dicabut DAN Ut-water ikut master (penetapan 9 Des lain): U95 = sel U master.
            $this->assertSamaHitungUlang(self::nilai($t['agregat']['U']), (float) $baru[$i]['ketidakpastian_diperluas'], "{$n}: sesi 10 Des tanpa lantai = U master {$t['agregat']['U']['sel']}", rel: 1e-8);
        }
    }
}
