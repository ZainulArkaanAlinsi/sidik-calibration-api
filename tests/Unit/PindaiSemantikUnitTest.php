<?php

namespace Tests\Unit;

use App\Services\Visual\BacaUlangNilai;
use App\Services\Visual\BuktiNilai;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\PemeriksaKewajaran;
use App\Services\Visual\SinonimPindai;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Lapisan semantik pembaca foto: validasi bukti, sinonim, kewajaran, pemetaan ke skema, dan gabungan baca ulang.
 * Tanpa jaringan dan tanpa database.
 */
class PindaiSemantikUnitTest extends TestCase
{
    /** @return array{profil: string, field: list<array<string, mixed>>, tabel: list<array<string, mixed>>} */
    private function skema(): array
    {
        $sinonim = new SinonimPindai;

        return [
            'profil' => 'uji',
            'field' => [['key' => 'suhu_awal', 'label' => 'Env. Condition - First', 'tipe' => 'angka', 'satuan' => '°C', 'sinonim' => $sinonim->untuk('field', 'suhu_awal')]],
            'tabel' => [[
                'key' => 'hasil', 'judul' => 'Hasil',
                'kolom' => [
                    ['key' => 'pembacaan', 'label' => 'pH', 'tipe' => 'angka', 'satuan' => 'pH', 'sinonim' => $sinonim->untuk('kolom', 'pembacaan')],
                    ['key' => 'suhu', 'label' => '°C', 'tipe' => 'angka', 'satuan' => '°C', 'sinonim' => $sinonim->untuk('kolom', 'suhu')],
                ],
                'titik' => [['titik_ukur' => 4.0, 'label' => '4.00'], ['titik_ukur' => 7.0, 'label' => '7.00'], ['titik_ukur' => 10.01, 'label' => '10.01']],
                'pengulangan' => [1, 2, 3],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function butir(string $raw, string $st = 'terbaca', float $cf = 0.95, array|string $bb = [100, 100, 140, 200]): array
    {
        return ['raw' => $raw, 'st' => $st, 'cf' => $cf, 'bb' => $bb];
    }

    // ---- BuktiNilai

    public function test_nilai_lahir_dari_raw_text_dan_teks_tidak_berubah(): void
    {
        $b = BuktiNilai::periksa($this->butir(' 25,40 '), 'angka');
        $this->assertSame('25,40', $b['raw_text']);
        $this->assertSame(25.4, $b['nilai']);
        $this->assertSame('terbaca', $b['status']);
        $this->assertFalse($b['ragu']);
        $this->assertSame(['x0' => 0.1, 'y0' => 0.1, 'x1' => 0.2, 'y1' => 0.14], $b['bbox']);
        $this->assertSame(-0.05, BuktiNilai::periksa($this->butir('-0.05'), 'angka')['nilai']);
    }

    /** @return array<string, array{0: string}> */
    public static function bukanAngka(): array
    {
        return [['25.4 C'], ['O,5'], ['1 413'], ['1,413,5'], ['--3'], ['4,'], ['l0'], ['٣'], ['1e3']];
    }

    #[DataProvider('bukanAngka')]
    public function test_raw_text_yang_bukan_angka_murni_ditolak_tanpa_nilai(string $raw): void
    {
        $b = BuktiNilai::periksa($this->butir($raw), 'angka');
        $this->assertNull($b['nilai']);
        $this->assertSame('tak_terbaca', $b['status']);
        $this->assertTrue($b['ragu']);
        $this->assertSame($raw, $b['raw_text']);
    }

    public function test_tanpa_bbox_atau_raw_text_jadi_tak_terbaca(): void
    {
        foreach ([[], [10, 10, 5, 20], [0, 0, 1001, 5], [1, 2, 3], 'x'] as $bb) {
            $b = BuktiNilai::periksa($this->butir('4,01', 'terbaca', 0.99, $bb), 'angka');
            $this->assertNull($b['nilai'], json_encode($bb));
            $this->assertSame('tak_terbaca', $b['status']);
            $this->assertContains('tanpa_bbox', $b['alasan']);
        }
        $b = BuktiNilai::periksa($this->butir('', 'terbaca'), 'angka');
        $this->assertNull($b['nilai']);
        $this->assertContains('tanpa_raw_text', $b['alasan']);
    }

    public function test_status_kosong_tidak_pernah_berisi_nilai(): void
    {
        $b = BuktiNilai::periksa($this->butir('', 'kosong', 0.9, []), 'angka');
        $this->assertSame(['kosong', null, null, false], [$b['status'], $b['nilai'], $b['raw_text'], $b['ragu']]);

        // Kosong tetapi membawa teks = bukti bertentangan: bukan diisi, bukan dianggap kosong.
        $b = BuktiNilai::periksa($this->butir('4,01', 'kosong'), 'angka');
        $this->assertNull($b['nilai']);
        $this->assertSame('tak_terbaca', $b['status']);
        $this->assertContains('kosong_tapi_ada_teks', $b['alasan']);

        // Status tak dikenal = tak terbaca.
        $this->assertSame('tak_terbaca', BuktiNilai::periksa($this->butir('4', 'mungkin'), 'angka')['status']);
    }

    public function test_keyakinan_rendah_dan_coretan_ditandai_ragu_tapi_nilai_tetap(): void
    {
        $rendah = BuktiNilai::periksa($this->butir('7,01', 'terbaca', 0.3), 'angka');
        $this->assertTrue($rendah['ragu']);
        $this->assertSame(7.01, $rendah['nilai']);
        $this->assertContains('keyakinan_rendah', $rendah['alasan']);

        $ganti = BuktiNilai::periksa($this->butir('7,02', 'dicoret_diganti', 0.95), 'angka');
        $this->assertTrue($ganti['ragu']);
        $this->assertSame(7.02, $ganti['nilai']);
        $this->assertContains('dicoret_diganti', $ganti['alasan']);

        $this->assertTrue(BuktiNilai::periksa(array_merge($this->butir('7,01', 'terbaca', 0.95), ['cf' => null]), 'angka')['ragu']);
    }

    public function test_tipe_teks_tidak_diurai_jadi_angka(): void
    {
        $b = BuktiNilai::periksa($this->butir('SN-0012'), 'teks');
        $this->assertSame('SN-0012', $b['nilai']);
    }

    // ---- SinonimPindai

    public function test_sinonim_mencocokkan_judul_menurut_makna_bukan_posisi(): void
    {
        $kolom = $this->skema()['tabel'][0]['kolom'];
        $this->assertSame('pembacaan', SinonimPindai::cocokkan('Hasil Ukur', $kolom));
        $this->assertSame('pembacaan', SinonimPindai::cocokkan('  READING ', $kolom));
        $this->assertSame('pembacaan', SinonimPindai::cocokkan('Bacaan 2', $kolom));
        $this->assertSame('suhu', SinonimPindai::cocokkan('Temperature #3', $kolom));
        $this->assertSame('suhu', SinonimPindai::cocokkan('°C', $kolom));
        $this->assertNull(SinonimPindai::cocokkan('Keterangan', $kolom));
        $this->assertNull(SinonimPindai::cocokkan('', $kolom));
    }

    public function test_sinonim_ambigu_tidak_ditebak(): void
    {
        $kandidat = [
            ['key' => 'a', 'label' => 'Nilai', 'sinonim' => ['nominal']],
            ['key' => 'b', 'label' => 'Nominal'],
        ];
        $this->assertNull(SinonimPindai::cocokkan('nominal', $kandidat));
        $this->assertSame('a', SinonimPindai::cocokkan('nilai', $kandidat));
    }

    public function test_berkas_sinonim_bisa_dialihkan_lewat_config(): void
    {
        $jalur = tempnam(sys_get_temp_dir(), 'sin');
        file_put_contents($jalur, json_encode(['kolom' => ['suhu' => ['hangat']], 'field' => []]));
        config(['services.gemini.pindai_sinonim_path' => $jalur]);
        $this->assertSame(['hangat'], (new SinonimPindai)->untuk('kolom', 'suhu'));
        unlink($jalur);
        config(['services.gemini.pindai_sinonim_path' => '/tidak/ada.json']);
        $this->assertSame([], (new SinonimPindai)->untuk('kolom', 'suhu'));
    }

    // ---- PembacaSemantik::olah (pemetaan ke skema)

    /** @return array<string, mixed> */
    private function sel(string $kolom, string $judul, string $titik, int $n, string $raw, string $st = 'terbaca', ?array $bb = [300, 100, 340, 180]): array
    {
        return ['c' => $kolom, 'h' => $judul, 'r' => $titik, 'n' => $n, 'raw' => $raw, 'st' => $st, 'cf' => 0.95, 'bb' => $raw === '' ? [] : $bb];
    }

    public function test_pemetaan_mengikuti_kunci_skema_walau_urutan_baris_dan_kolom_beda(): void
    {
        $jawab = ['f' => [], 'tb' => [[
            'k' => 'hasil', 'j' => 'Hasil', 'h' => [],
            // Urutan di kertas: titik 10,01 dulu, suhu sebelum pembacaan.
            'c' => [
                $this->sel('suhu', 'Temp. 1', '10,01', 1, '25,1'),
                $this->sel('pembacaan', 'Hasil Ukur 1', '10,01', 1, '10,02'),
                $this->sel('pembacaan', 'Hasil Ukur 1', '4,00', 1, '4,01'),
            ],
        ]]];
        $hasil = PembacaSemantik::olah($jawab, $this->skema());
        $sel = $hasil['tabel'][0]['sel'];

        $this->assertSame(['hasil'], array_column($hasil['tabel'], 'key'));
        $this->assertSame(['suhu', 10.01, 1, 25.1], [$sel[0]['kolom'], $sel[0]['titik_ukur'], $sel[0]['pengulangan'], $sel[0]['nilai']]);
        $this->assertSame(['pembacaan', 10.01, 10.02], [$sel[1]['kolom'], $sel[1]['titik_ukur'], $sel[1]['nilai']]);
        $this->assertSame(['pembacaan', 4.0, 4.01, '4,01'], [$sel[2]['kolom'], $sel[2]['titik_ukur'], $sel[2]['nilai'], $sel[2]['raw_text']]);
        $this->assertSame([['header' => 'Temp. 1', 'key' => 'suhu'], ['header' => 'Hasil Ukur 1', 'key' => 'pembacaan']], $hasil['tabel'][0]['kolom_terpetakan']);
    }

    public function test_coretan_terlihat_selalu_ragu_dan_titik_tanpa_angka_dipetakan_lewat_urutan(): void
    {
        $b = BuktiNilai::periksa($this->butir('25,1') + ['cr' => true], 'angka');
        $this->assertTrue($b['ragu']);
        $this->assertContains('coretan', $b['alasan']);
        $this->assertFalse(BuktiNilai::periksa($this->butir('25,1') + ['cr' => false], 'angka')['ragu']);

        $skema = $this->skema();
        $skema['tabel'][0]['titik'] = [['titik_ukur' => null, 'label' => 'MIN'], ['titik_ukur' => null, 'label' => 'MAX']];
        $jawab = ['f' => [], 'tb' => [['k' => 'hasil', 'j' => 'Hasil', 'h' => [], 'c' => [
            ['ri' => 2] + $this->sel('pembacaan', 'x', 'MAX', 1, '4,5'),
        ]]]];
        $sel = PembacaSemantik::olah($jawab, $skema)['tabel'][0]['sel'][0];
        $this->assertSame(2, $sel['baris_ke']);
        $this->assertNull($sel['titik_ukur']);
        $this->assertNotContains('titik_tak_dikenal', $sel['catatan']);
    }

    public function test_baris_urutan_hanya_dicatat_bukan_ragu_bila_label_cetak_beda_atau_tak_ada(): void
    {
        $skema = $this->skema();
        $skema['tabel'][0]['titik'] = [['titik_ukur' => null, 'label' => 'Titik 1 / MIN'], ['titik_ukur' => null, 'label' => 'MID'], ['titik_ukur' => null, 'label' => 'MAX']];
        $olah = function (string $cetak, int $ri) use ($skema): array {
            $jawab = ['f' => [], 'tb' => [['k' => 'hasil', 'j' => '', 'h' => [], 'c' => [
                ['ri' => $ri] + $this->sel('pembacaan', 'x', $cetak, 1, '4,5'),
            ]]]];

            return PembacaSemantik::olah($jawab, $skema)['tabel'][0]['sel'][0];
        };

        // Cetak cocok skema (juga bila skema memuat cetakan): tidak ragu karena urutan.
        $this->assertNotContains('urutan_baris', $olah('MIN', 1)['catatan']);
        $this->assertNotContains('urutan_baris', $olah('mid', 2)['catatan']);
        // Geser satu baris yang konsisten (ri salah): label cetak MID tapi ri menunjuk MAX.
        $geser = $olah('MID', 3);
        $this->assertContains('urutan_baris', $geser['catatan']);
        $this->assertFalse($geser['ragu'], '`ragu` hanya soal keterbacaan (keputusan pemilik 15 Des 2026)');
        // Tanpa label cetak: dicatat, tidak ragu.
        $tanpa = $olah('', 2);
        $this->assertContains('urutan_baris', $tanpa['catatan']);
        $this->assertFalse($tanpa['ragu']);
    }

    public function test_urutan_titik_dari_model_menang_atas_cetakan_yang_beda_sedikit_dan_cetakan_jauh_ditandai(): void
    {
        $jawab = ['f' => [], 'tb' => [[
            'k' => 'hasil', 'j' => 'Hasil', 'h' => [],
            'c' => [
                // Dicetak 4,05 (titik skema 4,00, beda 1,25 %): dipetakan ke 4,00 tanpa tanda.
                ['ri' => 1] + $this->sel('pembacaan', 'x', '4,05', 1, '4,01'),
                // Dicetak 9 (titik skema 7,00): urutan dipercaya tetapi DITANDAI ragu.
                ['ri' => 2] + $this->sel('pembacaan', 'x', '9', 1, '7,02'),
                // Tanpa ri: perilaku lama (titik tak dikenal).
                $this->sel('pembacaan', 'x', '55', 1, '1,0'),
            ],
        ]]];
        $sel = PembacaSemantik::olah($jawab, $this->skema())['tabel'][0]['sel'];

        $this->assertSame(4.0, $sel[0]['titik_ukur']);
        $this->assertNotContains('titik_tak_dikenal', $sel[0]['catatan']);
        $this->assertNotContains('titik_beda_cetak', $sel[0]['catatan']);
        $this->assertSame(7.0, $sel[1]['titik_ukur']);
        $this->assertContains('titik_beda_cetak', $sel[1]['catatan']);
        $this->assertFalse($sel[1]['ragu'], 'titik cetak beda = catatan, bukan ragu');
        $this->assertContains('titik_tak_dikenal', $sel[2]['catatan']);
    }

    public function test_kunci_kolom_salah_dari_model_dipulihkan_lewat_judul_dan_judul_asing_tak_terpetakan(): void
    {
        $jawab = ['f' => [], 'tb' => [[
            'k' => '', 'j' => 'tabel apa saja', 'h' => [],
            'c' => [
                $this->sel('ngawur', 'Reading 2', '7,00', 2, '7,01'),
                $this->sel('ngawur', 'Keterangan', '7,00', 0, '4,5'),
            ],
        ]]];
        $hasil = PembacaSemantik::olah($jawab, $this->skema());

        // Skema hanya punya satu tabel: itu satu-satunya sasaran; kolom "Reading 2" -> pembacaan lewat sinonim.
        $this->assertCount(1, $hasil['tabel'][0]['sel']);
        $this->assertSame('pembacaan', $hasil['tabel'][0]['sel'][0]['kolom']);
        // Kolom yang tidak dikenal TIDAK dipaksakan dan tidak menghasilkan nilai.
        $this->assertSame([['jenis' => 'kolom', 'teks' => 'Keterangan']], $hasil['tak_terpetakan']);
    }

    public function test_kolom_diragukan_bila_kunci_model_bertentangan_dengan_judul(): void
    {
        $jawab = ['f' => [], 'tb' => [['k' => 'hasil', 'j' => '', 'h' => [], 'c' => [$this->sel('pembacaan', 'Suhu 1', '4,00', 1, '24,1')]]]];
        $sel = PembacaSemantik::olah($jawab, $this->skema())['tabel'][0]['sel'][0];
        $this->assertFalse($sel['ragu']);
        $this->assertContains('kolom_diragukan', $sel['catatan']);
    }

    public function test_titik_tak_dikenal_dan_duplikat_ditandai_dan_sel_kosong_tetap_kosong(): void
    {
        $jawab = ['f' => [['k' => 'suhu_awal', 'raw' => '', 'st' => 'kosong', 'cf' => 0.9, 'bb' => []], ['k' => 'bukan_field', 'raw' => '1', 'st' => 'terbaca', 'cf' => 1, 'bb' => [1, 1, 5, 5]]], 'tb' => [[
            'k' => 'hasil', 'j' => '', 'h' => [],
            'c' => [
                $this->sel('pembacaan', 'pH 1', '5,5', 1, '5,50'),
                $this->sel('pembacaan', 'pH 1', '7,00', 1, '7,01'),
                $this->sel('pembacaan', 'pH 1', '7,00', 1, '7,02'),
                $this->sel('pembacaan', 'pH 2', '7,00', 2, '', 'kosong'),
            ],
        ]]];
        $hasil = PembacaSemantik::olah($jawab, $this->skema());
        $sel = $hasil['tabel'][0]['sel'];

        $this->assertContains('titik_tak_dikenal', $sel[0]['catatan']);
        $this->assertFalse($sel[0]['ragu']);
        $this->assertSame(5.5, $sel[0]['titik_ukur']);
        $this->assertTrue($sel[1]['ragu'] && $sel[2]['ragu']);
        $this->assertContains('duplikat', $sel[2]['alasan']);
        $this->assertSame(['kosong', null, false], [$sel[3]['status'], $sel[3]['nilai'], $sel[3]['ragu']]);
        $this->assertSame('kosong', $hasil['bidang']['suhu_awal']['status']);
        $this->assertSame([['jenis' => 'field', 'teks' => 'bukan_field']], $hasil['tak_terpetakan']);
    }

    // ---- PemeriksaKewajaran

    public function test_kewajaran_urutan_titik_pencilan_dan_satuan_hanya_menandai(): void
    {
        $skemaTabel = $this->skema()['tabel'][0];
        $buat = fn (float $titik, int $n, string $raw): array => ['kolom' => 'pembacaan', 'titik_ukur' => $titik, 'pengulangan' => $n, 'nilai' => (float) str_replace(',', '.', $raw), 'raw_text' => $raw, 'ragu' => false, 'alasan' => [], 'peringatan' => []];
        $sel = [$buat(4.0, 1, '4,01'), $buat(4.0, 2, '4,02'), $buat(4.0, 3, '4,03'), $buat(4.0, 4, '40,2'), $buat(10.01, 1, '10,0'), $buat(7.0, 1, '7,0')];
        $salinan = $sel;

        $tabel = PemeriksaKewajaran::periksa($sel, $skemaTabel, [['header' => 'pH', 'key' => 'pembacaan'], ['header' => 'Suhu (mm)', 'key' => 'suhu']], null);

        $this->assertContains('urutan_titik_tidak_monoton', $tabel);
        $this->assertContains('satuan_beda:suhu', $tabel);
        $this->assertNotContains('satuan_beda:pembacaan', $tabel);
        $this->assertSame(['pencilan_pengulangan'], $sel[3]['peringatan']);
        $this->assertSame(['pencilan_pengulangan'], $sel[3]['catatan']);
        $this->assertFalse($sel[3]['ragu'], 'pencilan statistik bukan soal keterbacaan');
        $this->assertFalse($sel[0]['ragu']);
        // Hanya menandai: tidak ada nilai atau teks yang berubah.
        foreach ($sel as $i => $s) {
            $this->assertSame($salinan[$i]['nilai'], $s['nilai']);
            $this->assertSame($salinan[$i]['raw_text'], $s['raw_text']);
        }
    }

    public function test_kewajaran_urutan_turun_dan_naik_wajar(): void
    {
        $skemaTabel = $this->skema()['tabel'][0];
        foreach ([[4.0, 7.0, 10.01], [10.01, 7.0, 4.0]] as $urut) {
            $sel = array_map(fn (float $t): array => ['kolom' => 'pembacaan', 'titik_ukur' => $t, 'pengulangan' => 1, 'nilai' => $t, 'raw_text' => (string) $t, 'ragu' => false, 'alasan' => [], 'peringatan' => []], $urut);
            $this->assertNotContains('urutan_titik_tidak_monoton', PemeriksaKewajaran::periksa($sel, $skemaTabel, [], null));
        }
    }

    // ---- Baris grid tanpa titik angka (Termokopel n / Indikator / Suhu Ruang)

    /** @return array<string, array{string, string, bool}> */
    public static function labelBarisGrid(): array
    {
        return [
            'angka telanjang' => ['1', 'Termokopel 1', true],
            'TC 1' => ['TC 1', 'Termokopel 1', true],
            'T1' => ['T1', 'Termokopel 1', true],
            'CH01' => ['CH01', 'Termokopel 3', false],
            'CH03' => ['CH03', 'Termokopel 3', true],
            'Thermocouple 7' => ['Thermocouple 7', 'Termokopel 7', true],
            'TC 1 bukan 11' => ['TC 11', 'Termokopel 1', false],
            '10 bukan 1' => ['10', 'Termokopel 1', false],
            '1 bukan 10' => ['1', 'Termokopel 10', false],
            'TC 2 bukan 12' => ['12', 'Termokopel 2', false],
            'kosong' => ['', 'Termokopel 1', false],
            'kosong indikator' => ['', 'Indikator', false],
            'Indicator' => ['Indicator', 'Indikator', true],
            'Indikator Suhu' => ['Indikator Suhu', 'Indikator', true],
            'Display' => ['Display', 'Indikator', true],
            'angka bukan indikator' => ['3', 'Indikator', false],
            'Suhu ruang' => ['Suhu ruang', 'Suhu Ruang', true],
            'Suhu Ruangan' => ['Suhu Ruangan', 'Suhu Ruang', true],
            'T. Ruang' => ['T. Ruang', 'Suhu Ruang', true],
            'Room' => ['Room Temp', 'Suhu Ruang', true],
            'Ambient' => ['Ambient', 'Suhu Ruang', true],
            'indikator bukan suhu ruang' => ['Indikator', 'Suhu Ruang', false],
            'suhu ruang bukan indikator' => ['Suhu ruang', 'Indikator', false],
        ];
    }

    #[DataProvider('labelBarisGrid')]
    public function test_label_baris_grid_sinonim_ketat(string $cetak, string $skema, bool $harap): void
    {
        $this->assertSame($harap, PembacaSemantik::labelBarisCocok($cetak, $skema));
    }

    /** @return list<array<string, mixed>> */
    private function selGrid(string $teks, int $barisKe, array $nilai): array
    {
        $sel = [];
        foreach ($nilai as $i => $v) {
            $sel[] = ['kolom' => 'pembacaan', 'titik_ukur' => null, 'titik_teks' => $teks, 'baris_ke' => $barisKe, 'pengulangan' => $i + 1,
                'nilai' => $v, 'raw_text' => (string) $v, 'ragu' => false, 'alasan' => [], 'peringatan' => []];
        }

        return $sel;
    }

    public function test_grid_suhu_ruang_di_antara_nilai_50_tidak_dianggap_pencilan(): void
    {
        $sel = array_merge(
            $this->selGrid('1', 1, [50.2, 50.2, 50.0, 50.1, 50.0]),
            $this->selGrid('2', 2, [50.0, 49.9, 50.0, 50.1, 50.2]),
            $this->selGrid('Indikator', 3, [50.0, 50.1, 50.1, 50.0, 50.2]),
            $this->selGrid('Suhu ruang', 4, [23.6, 23.7, 23.8, 23.7, 23.6]),
        );
        PemeriksaKewajaran::periksa($sel, ['kolom' => []], [], null);
        foreach ($sel as $s) {
            $this->assertFalse($s['ragu'], $s['titik_teks'].' '.$s['nilai']);
        }
    }

    public function test_grid_pencilan_sungguhan_dalam_satu_baris_tetap_ditandai(): void
    {
        $sel = array_merge(
            $this->selGrid('1', 1, [50.2, 50.2, 50.0, 50.1, 40.9]),
            $this->selGrid('Suhu ruang', 2, [23.6, 23.7, 23.8, 23.7, 23.6]),
        );
        PemeriksaKewajaran::periksa($sel, ['kolom' => []], [], null);
        $this->assertSame(['pencilan_pengulangan'], $sel[4]['catatan']);
        $this->assertFalse($sel[4]['ragu']);
        $this->assertSame(40.9, $sel[4]['nilai']);
        $this->assertFalse($sel[0]['ragu']);
        $this->assertFalse($sel[7]['ragu']);
    }

    // ---- BacaUlangNilai::gabung

    public function test_nilai_yakin_tanpa_tanda_coretan_tetap_diperiksa_potongan_dan_beda_jadi_ragu(): void
    {
        // Kasus viskometer: sel berisi "44,7" DICORET dan "45,0" penggantinya; pembacaan foto penuh membaca
        // "44,7" yakin tanpa tanda coretan. Bawaan (semua nilai dibaca ulang dari potongan sel) menangkapnya.
        $jawab = ['f' => [], 'tb' => [['k' => 'hasil', 'j' => '', 'h' => [], 'c' => [
            $this->sel('suhu', 'T', '7,00', 3, '44,7') + ['cr' => false],
        ]]]];
        $semantik = PembacaSemantik::olah($jawab, $this->skema());
        $this->assertFalse($semantik['tabel'][0]['sel'][0]['ragu']);
        $this->assertSame([], BacaUlangNilai::daftar($semantik));
        $daftar = BacaUlangNilai::daftar($semantik, true);
        $this->assertCount(1, $daftar);
        $sel = BacaUlangNilai::gabung($semantik, $daftar, [1 => '45,0'])['tabel'][0]['sel'][0];
        $this->assertTrue($sel['ragu']);
        $this->assertContains('baca_ulang_beda', $sel['alasan']);
    }

    public function test_baca_ulang_beda_menandai_ragu_dan_mempertahankan_bacaan_pertama(): void
    {
        $jawab = ['f' => [], 'tb' => [['k' => 'hasil', 'j' => '', 'h' => [], 'c' => [
            $this->sel('pembacaan', 'pH 1', '4,00', 1, '4,01'),
            $this->sel('pembacaan', 'pH 2', '4,00', 2, '4,02'),
            $this->sel('pembacaan', 'pH 3', '4,00', 3, '4,03'),
            $this->sel('pembacaan', 'pH 4', '4,00', 4, '', 'kosong'),
        ]]]];
        $semantik = PembacaSemantik::olah($jawab, $this->skema());
        $daftar = BacaUlangNilai::daftar($semantik, true);
        // Sel kosong tidak ikut dibaca ulang.
        $this->assertCount(3, $daftar);

        // 1: sama (koma/titik setara), 2: beda, 3: tak terbaca.
        $hasil = BacaUlangNilai::gabung($semantik, $daftar, [1 => '4.01', 2 => '4,07', 3 => '~']);
        $sel = $hasil['tabel'][0]['sel'];
        $this->assertSame('selesai', $hasil['baca_ulang']);
        $this->assertFalse($sel[0]['ragu']);
        $this->assertTrue($sel[1]['ragu']);
        $this->assertSame('4,02', $sel[1]['raw_text']);
        $this->assertSame(4.02, $sel[1]['nilai']);
        $this->assertSame('4,07', $sel[1]['baca_ulang']);
        $this->assertContains('baca_ulang_beda', $sel[1]['alasan']);
        $this->assertContains('baca_ulang_beda', $sel[2]['alasan']);
        $this->assertFalse($sel[3]['ragu']);
    }

    public function test_baca_ulang_beda_digit_desimal_dianggap_beda(): void
    {
        $this->assertFalse(BuktiNilai::samaTeks('25,40', '25,4'));
        $this->assertTrue(BuktiNilai::samaTeks('25,4', '25.4'));
    }

    public function test_baca_ulang_gagal_total_menandai_semua_nilai_berisi_ragu(): void
    {
        $jawab = ['f' => [], 'tb' => [['k' => 'hasil', 'j' => '', 'h' => [], 'c' => [$this->sel('pembacaan', 'pH 1', '4,00', 1, '4,01')]]]];
        $semantik = PembacaSemantik::olah($jawab, $this->skema());
        $hasil = BacaUlangNilai::gabung($semantik, BacaUlangNilai::daftar($semantik, true), [], true);
        $this->assertSame('gagal', $hasil['baca_ulang']);
        $this->assertTrue($hasil['tabel'][0]['sel'][0]['ragu']);
        $this->assertContains('baca_ulang_tidak_ada', $hasil['tabel'][0]['sel'][0]['alasan']);
    }

    public function test_potong_menghasilkan_jpeg_dari_kotak_dan_null_untuk_gambar_rusak(): void
    {
        $img = imagecreatetruecolor(400, 300);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $b64 = BacaUlangNilai::potong($png, ['x0' => 0.1, 'y0' => 0.2, 'x1' => 0.3, 'y1' => 0.3]);
        $this->assertNotNull($b64);
        $dekode = imagecreatefromstring((string) base64_decode($b64, true));
        $this->assertNotFalse($dekode);
        // Kotak 80x30 + bantalan, diperbesar ke tinggi minimal 96.
        $this->assertGreaterThanOrEqual(96, imagesy($dekode));
        $this->assertNull(BacaUlangNilai::potong('bukan gambar', ['x0' => 0.1, 'y0' => 0.2, 'x1' => 0.3, 'y1' => 0.3]));
    }
}
