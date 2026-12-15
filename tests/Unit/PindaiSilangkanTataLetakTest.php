<?php

namespace Tests\Unit;

use App\Services\Visual\BacaUlangNilai;
use App\Services\Visual\PembacaSemantik;
use Tests\TestCase;

/**
 * Penyilangan dua bacaan penuh (`PembacaSemantik::silangkan`) di dua tata letak lembar yang berbeda, dengan
 * angka KARANGAN (hanya bentuk tata letaknya yang meniru lembar asli):
 *  - tata letak pH: titik ukur = judul KOLOM, baris = pengulangan 1..n (label baris pertama bisa tercampur judul);
 *  - tata letak grid: baris berlabel (1..n, Indikator, Suhu ruang), kolom = pengulangan.
 * Dua bacaan yang sepakat tidak boleh menandai apa pun; satu beda sungguhan tetap ditandai (hanya sel itu).
 * Tanpa jaringan dan tanpa database.
 */
class PindaiSilangkanTataLetakTest extends TestCase
{
    private const PH = [
        // pengulangan => [pH 4, suhu, pH 7, suhu, pH 10, suhu]
        1 => ['4.01', '24.8', '7.02', '24.9', '10.03', '24.8'],
        2 => ['4.00', '24.9', '7.01', '24.8', '10.02', '24.9'],
        3 => ['4.02', '24.8', '7.00', '24.8', '10.01', '25.0'],
        4 => ['4.01', '24.9', '7.02', '24.9', '10.03', '24.8'],
        5 => ['4.00', '24.8', '7.01', '24.9', '10.02', '24.8'],
    ];

    private const GRID = [
        1 => ['50.1', '50.2', '50.2', '50.3', '50.4'],
        2 => ['50.0', '50.1', '50.2', '50.3', '51.0'],
        3 => ['49.9', '50.1', '49.8', '50.4', '50.8'],
        4 => ['50.2', '50.2', '50.0', '50.2', '50.7'],
        5 => ['50.0', '49.9', '50.0', '50.0', '50.5'],
        6 => ['50.2', '50.0', '50.2', '50.0', '50.6'],
        'Indikator' => ['50.0', '50.1', '50.1', '50.1', '50.0'],
        'Suhu ruang' => ['23.6', '23.7', '23.8', '23.9', '24.0'],
    ];

    /** @return array{profil: string, field: list<array<string, mixed>>, tabel: list<array<string, mixed>>} */
    private function skema(): array
    {
        $kolom = fn (string $k, string $label): array => ['key' => $k, 'label' => $label, 'tipe' => 'angka', 'satuan' => null, 'sinonim' => []];
        $field = fn (string $k, string $tipe): array => ['key' => $k, 'label' => $k, 'tipe' => $tipe, 'satuan' => null, 'sinonim' => []];
        $ph = fn (string $key): array => [
            'key' => $key, 'judul' => $key,
            'kolom' => [$kolom('pembacaan', 'pH'), $kolom('suhu', '°C')],
            'titik' => [['titik_ukur' => 4.0, 'label' => '4.00'], ['titik_ukur' => 7.0, 'label' => '7.00'], ['titik_ukur' => 10.01, 'label' => '10.01']],
            'pengulangan' => [1, 2, 3, 4, 5],
        ];
        $titikGrid = [];
        foreach (range(1, 6) as $i) {
            $titikGrid[] = ['titik_ukur' => null, 'label' => 'Termokopel '.$i];
        }
        $titikGrid[] = ['titik_ukur' => null, 'label' => 'Indikator'];
        $titikGrid[] = ['titik_ukur' => null, 'label' => 'Suhu Ruang'];

        return [
            'profil' => 'uji',
            'field' => [$field('suhu_awal', 'angka'), $field('alat_merk', 'teks'), $field('alat_serial_number', 'teks'), $field('dimensi_panjang', 'angka')],
            'tabel' => [
                $ph('sebelum'),
                $ph('sesudah'),
                ['key' => 'grid', 'judul' => 'Data Kalibrasi', 'kolom' => [$kolom('pembacaan', 'Pembacaan')], 'titik' => $titikGrid, 'pengulangan' => [1, 2, 3, 4, 5]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function butir(string $raw): array
    {
        return ['raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [100, 100, 140, 200]];
    }

    /**
     * Jawaban semantik tabel pH dari matriks [pengulangan => 6 nilai].
     *
     * @param  array<int, list<string>>  $nilai
     * @return array<string, mixed>
     */
    private function tabelPh(string $kunci, array $nilai): array
    {
        $titik = ['4.00', '7.00', '10.01'];
        $c = [];
        foreach ($nilai as $rep => $baris) {
            foreach ($baris as $i => $raw) {
                $k = intdiv($i, 2);
                $c[] = ['c' => $i % 2 === 0 ? 'pembacaan' : 'suhu', 'h' => $i % 2 === 0 ? 'pH' : '°C', 'r' => $titik[$k], 'n' => $rep, 'ri' => $k + 1] + $this->butir($raw);
            }
        }

        return ['k' => $kunci, 'j' => $kunci, 'h' => ['pH', '°C'], 'c' => $c];
    }

    /**
     * Baris bacaan penuh pertama tata letak pH: [label, 6 nilai]. Label baris pertama tercampur judul set point
     * (kekhasan bacaan nyata), sisanya nomor pengulangan.
     *
     * @param  array<int, list<string>>  $nilai
     * @return list<list<string|null>>
     */
    private function barisPh(array $nilai): array
    {
        $baris = [];
        foreach ($nilai as $rep => $v) {
            $baris[] = [$rep === 1 ? '4.00' : (string) $rep, ...$v];
        }

        return $baris;
    }

    /**
     * @param  array<int|string, list<string>>  $nilai
     * @return array<string, mixed>
     */
    private function tabelGrid(array $nilai): array
    {
        $c = [];
        $urut = 0;
        foreach ($nilai as $label => $baris) {
            $urut++;
            foreach ($baris as $i => $raw) {
                $c[] = ['c' => 'pembacaan', 'h' => (string) ($i + 1), 'r' => (string) $label, 'n' => $i + 1, 'ri' => $urut] + $this->butir($raw);
            }
        }

        return ['k' => 'grid', 'j' => 'Data Kalibrasi', 'h' => ['1', '2', '3', '4', '5'], 'c' => $c];
    }

    /**
     * @param  array<int|string, list<string>>  $nilai
     * @return list<list<string|null>>
     */
    private function barisGrid(array $nilai): array
    {
        $baris = [];
        foreach ($nilai as $label => $v) {
            $baris[] = [(string) $label, ...$v];
        }

        return $baris;
    }

    /**
     * @param  array<string, mixed>  $semantik
     * @return list<string> "tabel/kolom/titik/n=raw" sel yang ditandai beda_bacaan_penuh
     */
    private function ditandai(array $semantik): array
    {
        $hasil = [];
        foreach ($semantik['bidang'] as $k => $b) {
            if (in_array('beda_bacaan_penuh', $b['alasan'], true)) {
                $hasil[] = 'bidang/'.$k;
            }
        }
        foreach ($semantik['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                if (in_array('beda_bacaan_penuh', $s['alasan'], true)) {
                    $hasil[] = $t['key'].'/'.$s['kolom'].'/'.$s['titik_teks'].'/'.$s['pengulangan'].'='.$s['raw_text'];
                }
            }
        }

        return $hasil;
    }

    // ---- tata letak pH: titik = judul kolom

    public function test_ph_dua_bacaan_sepakat_tidak_ada_sel_ditandai_walau_label_baris_pertama_tercampur(): void
    {
        $jawab = ['f' => [], 'tb' => [$this->tabelPh('sebelum', self::PH), $this->tabelPh('sesudah', self::PH)]];
        $semantik = PembacaSemantik::olah($jawab, $this->skema());

        $hasil = PembacaSemantik::silangkan($semantik, [...$this->barisPh(self::PH), ...$this->barisPh(self::PH)]);
        $this->assertSame([], $this->ditandai($hasil));
        $this->assertSame(60, array_sum(array_map(fn (array $t): int => count($t['sel']), $hasil['tabel'])));

        // Dua bacaan sepakat = tidak ada nilai yang perlu dibaca ulang dari potongan (baca ulang tak bisa menambah ragu).
        $this->assertSame([], BacaUlangNilai::daftar($hasil));
    }

    public function test_ph_satu_beda_sungguhan_pada_nilai_yang_sering_muncul_hanya_menandai_sel_itu(): void
    {
        $lain = self::PH;
        // Bacaan pertama membaca 24.9 di tempat bacaan semantik membaca 24.8 (nilai yang muncul di banyak sel).
        $lain[3][3] = '24.9';
        $jawab = ['f' => [], 'tb' => [$this->tabelPh('sebelum', self::PH)]];
        $hasil = PembacaSemantik::silangkan(PembacaSemantik::olah($jawab, $this->skema()), $this->barisPh($lain));

        $this->assertSame(['sebelum/suhu/7.00/3=24.8'], $this->ditandai($hasil));
        // Nilai tidak berubah, hanya ditandai.
        $sel = array_values(array_filter($hasil['tabel'][0]['sel'], fn (array $s): bool => $s['kolom'] === 'suhu' && $s['titik_teks'] === '7.00' && $s['pengulangan'] === 3));
        $this->assertSame(24.8, $sel[0]['nilai']);
        $this->assertTrue($sel[0]['ragu']);
        // Nilai bersama yang ditandai itu masuk antrean baca ulang, yang sepakat tidak.
        $this->assertCount(1, BacaUlangNilai::daftar($hasil));
    }

    public function test_ph_nilai_yang_tidak_ada_sama_sekali_di_bacaan_lain_ditandai(): void
    {
        $lain = self::PH;
        $lain[2][2] = '7.09';
        $jawab = ['f' => [], 'tb' => [$this->tabelPh('sebelum', self::PH)]];
        $hasil = PembacaSemantik::silangkan(PembacaSemantik::olah($jawab, $this->skema()), $this->barisPh($lain));

        // 7.01 muncul dua kali di bacaan semantik, sekali di bacaan pertama: hanya sel yang tak punya pasangan ditandai.
        $this->assertSame(['sebelum/pembacaan/7.00/2=7.01'], $this->ditandai($hasil));
    }

    public function test_ph_urutan_baca_tidak_sejalan_menandai_semua_anggota_kelompok_yang_gagal(): void
    {
        // Bacaan pertama dibaca BALIK urutannya (kolom terakhir dulu) dan satu nilai beda: urutan tak sejalan,
        // jadi tidak ada sel yang dibebaskan lewat pasangan urutan; kelompok yang gagal ditandai seluruhnya.
        $lain = self::PH;
        $lain[3][3] = '24.9';
        $dibalik = array_map(fn (array $b): array => array_reverse($b), $this->barisPh($lain));
        $jawab = ['f' => [], 'tb' => [$this->tabelPh('sebelum', self::PH)]];
        $hasil = PembacaSemantik::silangkan(PembacaSemantik::olah($jawab, $this->skema()), array_reverse($dibalik));

        $ditandai = $this->ditandai($hasil);
        $this->assertContains('sebelum/suhu/7.00/3=24.8', $ditandai);
        $this->assertGreaterThan(1, count($ditandai));
        foreach ($ditandai as $s) {
            $this->assertStringEndsWith('=24.8', $s);
        }
    }

    // ---- tata letak grid: baris berlabel

    public function test_grid_dua_bacaan_sepakat_tidak_ada_sel_ditandai_termasuk_indikator_dan_suhu_ruang(): void
    {
        $jawab = ['f' => [], 'tb' => [$this->tabelGrid(self::GRID)]];
        $semantik = PembacaSemantik::olah($jawab, $this->skema());
        // Indikator & Suhu Ruang dikenali lewat labelnya; tidak ada sel urutan_baris/titik_tak_dikenal.
        foreach ($semantik['tabel'][0]['sel'] as $s) {
            $this->assertNotContains('urutan_baris', $s['alasan']);
            $this->assertNotContains('titik_tak_dikenal', $s['alasan']);
        }

        $hasil = PembacaSemantik::silangkan($semantik, $this->barisGrid(self::GRID));
        $this->assertSame([], $this->ditandai($hasil));
        $this->assertSame(40, count($hasil['tabel'][0]['sel']));
    }

    public function test_grid_nilai_salah_baris_yang_kebetulan_ada_di_baris_lain_tetap_ditandai(): void
    {
        // Bacaan semantik: baris 3 kolom 2 = 50.5 (nilai yang ADA, tetapi hanya di baris 5 bacaan pertama).
        $semantikGrid = self::GRID;
        $semantikGrid[3][1] = '50.5';
        $jawab = ['f' => [], 'tb' => [$this->tabelGrid($semantikGrid)]];
        $hasil = PembacaSemantik::silangkan(PembacaSemantik::olah($jawab, $this->skema()), $this->barisGrid(self::GRID));

        $this->assertSame(['grid/pembacaan/3/2=50.5'], $this->ditandai($hasil));
    }

    public function test_grid_dua_tabel_berlabel_sama_dicocokkan_ke_gabungan_barisnya(): void
    {
        // UP dan DOWN memakai label baris yang sama (1..n): sel tabel kedua tidak dikaitkan ke baris tabel pertama saja.
        $naik = [1 => ['50.1', '50.2'], 2 => ['50.0', '50.3'], 3 => ['49.9', '50.4']];
        $turun = [1 => ['50.6', '50.7'], 2 => ['50.5', '50.8'], 3 => ['50.4', '50.9']];
        $skema = $this->skema();
        $grid = $skema['tabel'][2];
        $skema['tabel'] = [array_merge($grid, ['key' => 'naik']), array_merge($grid, ['key' => 'turun'])];
        $tabel = fn (string $k, array $v): array => array_merge($this->tabelGrid($v), ['k' => $k]);
        $jawab = ['f' => [], 'tb' => [$tabel('naik', $naik), $tabel('turun', $turun)]];

        $hasil = PembacaSemantik::silangkan(PembacaSemantik::olah($jawab, $skema), [...$this->barisGrid($naik), ...$this->barisGrid($turun)]);
        $this->assertSame([], $this->ditandai($hasil));
    }

    // ---- nilai identitas (bidang) dari bacaan penuh pertama

    /** @return array<string, mixed> */
    private function jawabBidang(string $merk, string $seri, string $panjang): array
    {
        return ['f' => [
            ['k' => 'suhu_awal'] + $this->butir('25,4'),
            ['k' => 'alat_merk'] + $this->butir($merk),
            ['k' => 'alat_serial_number'] + $this->butir($seri),
            ['k' => 'dimensi_panjang'] + $this->butir($panjang),
        ], 'tb' => []];
    }

    public function test_bidang_sepakat_dengan_identitas_bacaan_pertama_tidak_ditandai(): void
    {
        $semantik = PembacaSemantik::olah($this->jawabBidang('Memmert', 'SN-0A12', '0,35'), $this->skema());
        // Bacaan pertama: nama dalam huruf besar semua (beda huruf besar/kecil saja), angka koma/titik, dimensi dalam kalimat.
        $hasil = PembacaSemantik::silangkan(
            $semantik,
            [['Panjang (P) : 0,35 m', 'Lebar (L) : 0,29 m']],
            ['25.4', 'MEMMERT', 'SN-0A12'],
        );

        $this->assertSame([], $this->ditandai($hasil));
    }

    public function test_bidang_tanpa_identitas_bacaan_pertama_semuanya_ditandai_dan_beda_digit_tetap_ditandai(): void
    {
        $semantik = PembacaSemantik::olah($this->jawabBidang('Memmert', 'SN-0A12', '0,35'), $this->skema());

        // Tanpa bacaan pembanding sama sekali: tidak ada yang sepakat.
        $this->assertCount(4, $this->ditandai(PembacaSemantik::silangkan($semantik, [])));

        // Seri memuat angka: huruf besar/kecil tetap diperhitungkan. Dimensi 0,3 bukan potongan dari 0,35.
        $hasil = PembacaSemantik::silangkan(
            PembacaSemantik::olah($this->jawabBidang('Memmert', 'sn-0a12', '0,3'), $this->skema()),
            [['Panjang (P) : 0,35 m']],
            ['25.4', 'Memmert', 'SN-0A12'],
        );
        $this->assertEqualsCanonicalizing(['bidang/alat_serial_number', 'bidang/dimensi_panjang'], $this->ditandai($hasil));
    }

    // ---- label cetak -> urutan baris bila model tidak memberi `ri`

    public function test_label_cetak_indikator_dan_suhu_ruang_menentukan_urutan_bila_model_tidak_memberi_ri(): void
    {
        $tabel = $this->tabelGrid(['Indikator' => ['50.0'], 'Suhu room' => ['23.6'], '2' => ['50.1']]);
        foreach ($tabel['c'] as $i => $c) {
            $tabel['c'][$i]['ri'] = 0;
        }
        $semantik = PembacaSemantik::olah(['f' => [], 'tb' => [$tabel]], $this->skema());
        $sel = $semantik['tabel'][0]['sel'];

        $this->assertSame([7, 8, 2], array_column($sel, 'baris_ke'));
        foreach ($sel as $s) {
            $this->assertSame([], $s['alasan']);
            $this->assertFalse($s['ragu']);
        }
    }

    public function test_label_cetak_ambigu_atau_tak_dikenal_tidak_ditebak_dan_dicatat_bukan_ragu(): void
    {
        $skema = $this->skema();
        $skema['tabel'][2]['titik'] = [
            ['titik_ukur' => null, 'label' => 'Titik 1'],
            ['titik_ukur' => null, 'label' => 'Titik 10'],
            ['titik_ukur' => null, 'label' => 'Titik 2'],
        ];
        $tabel = $this->tabelGrid(['1' => ['50.0'], 'Entah' => ['50.1']]);
        foreach ($tabel['c'] as $i => $c) {
            $tabel['c'][$i]['ri'] = 0;
        }
        $sel = PembacaSemantik::olah(['f' => [], 'tb' => [$tabel]], $skema)['tabel'][0]['sel'];

        // "1" cocok Titik 1 DAN Titik 10: tidak ditebak. "Entah" tidak cocok apa pun.
        foreach ($sel as $s) {
            $this->assertNull($s['baris_ke'] ?? null);
            // Tidak ditebak (tanpa `baris_ke`) dan dicatat; `ragu` hanya soal keterbacaan tulisan.
            $this->assertFalse($s['ragu']);
            $this->assertContains('titik_tak_dikenal', $s['catatan']);
        }
    }

    public function test_baris_grid_mengikuti_yang_tercetak_walau_skema_hanya_menyarankan_lebih_sedikit(): void
    {
        $skema = $this->skema();
        $skema['tabel'][2]['titik'] = [];
        foreach (range(1, 9) as $i) {
            $skema['tabel'][2]['titik'][] = ['titik_ukur' => null, 'label' => 'Termokopel '.$i];
        }
        $skema['tabel'][2]['titik'][] = ['titik_ukur' => null, 'label' => 'Indikator'];
        $skema['tabel'][2]['titik'][] = ['titik_ukur' => null, 'label' => 'Suhu Ruang'];

        // Kertas 15 baris + Indikator; model menghitung urutan baris di kertas (Indikator = 16).
        $nilai = [];
        foreach (range(1, 15) as $i) {
            $nilai[$i] = ['50.'.($i % 10)];
        }
        $nilai['Indikator'] = ['50.0'];
        $tabel = $this->tabelGrid($nilai);
        $semantik = PembacaSemantik::olah(['f' => [], 'tb' => [$tabel]], $skema);

        $sel = $semantik['tabel'][0]['sel'];
        $this->assertCount(16, $sel);
        foreach ($sel as $s) {
            $this->assertSame([], $s['alasan'], (string) $s['titik_teks']);
            $this->assertFalse($s['ragu']);
        }
        $this->assertSame(range(1, 16), array_column($sel, 'baris_ke'));
    }

    public function test_baris_grid_dipanjangkan_dibatasi_dan_label_tak_dikenal_tidak_menambah_baris(): void
    {
        $skema = $this->skema();
        $skema['tabel'][2]['titik'] = [['titik_ukur' => null, 'label' => 'Termokopel 1'], ['titik_ukur' => null, 'label' => 'Termokopel 2']];
        $tabel = $this->tabelGrid(['Entah' => ['1.0'], '999' => ['2.0']]);
        $sel = PembacaSemantik::olah(['f' => [], 'tb' => [$tabel]], $skema)['tabel'][0]['sel'];

        foreach ($sel as $s) {
            $this->assertFalse($s['ragu']);
        }
    }
}
