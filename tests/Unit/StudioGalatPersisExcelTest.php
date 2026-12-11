<?php

namespace Tests\Unit;

use App\Services\Studio\Hitung\GrafDependensi;
use App\Services\Studio\Hitung\HasilHitung;
use App\Services\Studio\Hitung\IsiSel;
use App\Services\Studio\Hitung\MesinHitung;
use App\Services\Studio\Hitung\ModelHitung;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;
use ZipArchive;

/**
 * Keputusan pemilik 11 Des 2026: Studio berperilaku PERSIS master Excel, termasuk sel rusak —
 * kode galat (#REF!, #NAME?, #N/A, #DIV/0!, #VALUE!) sama di sel yang sama; tautan luar yang tidak
 * diperbarui memakai nilai cache tersimpan. Satu aturan per test; acuan = nilai cache Excel di master
 * asli (sebut sheet!sel) atau perilaku Excel yang terdokumentasi.
 */
class StudioGalatPersisExcelTest extends TestCase
{
    /** @return array{0: string, 1: mixed, 2: mixed, 3: null, 4: null} */
    private static function f(string $rumus, mixed $cache = null): array
    {
        return [DataType::TYPE_FORMULA, $rumus, $cache, null, null];
    }

    /** @return array{0: string, 1: mixed, 2: null, 3: null, 4: null} */
    private static function n(mixed $v): array
    {
        return [is_string($v) ? DataType::TYPE_STRING : (is_bool($v) ? DataType::TYPE_BOOL : DataType::TYPE_NUMERIC), $v, null, null, null];
    }

    /**
     * @param  array<string, array<int, mixed>>  $sel  alamat → sel (lembar `S`)
     * @param  list<array{nama: string, lembar: string|null, nilai: string, lokal: bool, cakupan: string|null}>  $nama
     * @param  array<string, mixed>  $luar
     * @param  list<array{judul: string, alamat: string, isi: IsiSel}>  $edit
     */
    private function hitung(array $sel, array $nama = [], array $luar = [], array $edit = [], bool $penuh = true): HasilHitung
    {
        $model = new ModelHitung([['judul' => 'S', 'status' => 'visible', 'sel' => $sel]], $nama, '1900', $luar);

        return app(MesinHitung::class)->hitung($model, GrafDependensi::bangun($model), $edit, 46309.5, $penuh, microtime(true) + 30);
    }

    private function nilai(array $sel, string $alamat = 'Z1', array $nama = [], array $luar = []): mixed
    {
        return $this->hitung($sel, $nama, $luar)->nilai['S!'.$alamat] ?? null;
    }

    /** Tabel kecil A1:B3 = (1,10) (2,20) (0,30) dan C1:C3 = (1,#VALUE!,3). */
    private static function tabel(): array
    {
        return [
            'A1' => self::n(1), 'B1' => self::n(10), 'A2' => self::n(2), 'B2' => self::n(20), 'A3' => self::n(0), 'B3' => self::n(30),
            'C1' => self::n(1), 'C2' => [DataType::TYPE_ERROR, '#VALUE!', null, null, null], 'C3' => self::n(3),
        ];
    }

    public function test_nama_tak_terdefinisi_jadi_name_dan_ifna_tidak_menangkapnya(): void
    {
        // Suhu Enclosure Yokogawa, PERHITUNGAN FC!L24: U96_Sensor tak ada di workbook.
        $sel = self::tabel() + ['Z1' => self::f('=IFNA(VLOOKUP(1,Tak_Ada,2,0),"x")'), 'Z2' => self::f('=IFERROR(VLOOKUP(1,Tak_Ada,2,0),"x")')];
        $hasil = $this->hitung($sel);

        $this->assertSame('#NAME?', $hasil->nilai['S!Z1']);
        $this->assertSame('x', $hasil->nilai['S!Z2']);
    }

    public function test_nama_hilang_tidak_tersentuh_edit_tetap_nilai_cache_excel(): void
    {
        // Excel tidak menghitung ulang sel yang tidak kotor: cache 0.76 tetap tampil walau nama U96_Sensor sudah tak ada.
        $sel = self::tabel() + ['Z1' => self::f('=VLOOKUP(1,U96_Sensor,2,0)', 0.76), 'Z2' => self::f('=Z1+1', 1.76), 'Z3' => self::f('=A1+1', 2.0)];

        $penuh = $this->hitung($sel);
        $this->assertSame(0.76, $penuh->nilai['S!Z1']);
        $this->assertSame(1.76, $penuh->nilai['S!Z2']);

        // Mode kotor + edit pada pendahulu NAMA saja (A1): Z1 tidak bergantung pada A1 lewat rujukan → tetap cache.
        $kotor = $this->hitung($sel, [], [], [['judul' => 'S', 'alamat' => 'A1', 'isi' => IsiSel::dariKetikan('5')]], false);
        $this->assertArrayNotHasKey('S!Z1', $kotor->nilai);

        // Rumus sel itu sendiri diedit → dihitung → #NAME? (perilaku Excel setelah sel disentuh).
        $diedit = $this->hitung($sel, [], [], [['judul' => 'S', 'alamat' => 'Z1', 'isi' => IsiSel::dariKetikan('=VLOOKUP(1,U96_Sensor,2,0)')]], false);
        $this->assertSame('#NAME?', $diedit->nilai['S!Z1']);
        $this->assertSame('#NAME?', $diedit->nilai['S!Z2']);
    }

    public function test_tautan_luar_memakai_cache_tersimpan_lewat_nama_dan_rumus(): void
    {
        // Suhu Thermocouple, Koreksi_Yokogawa = '[4]STANDAR KALIBRATOR'!$M$10:$U$27 (cache externalLink4).
        $luar = [
            'peta' => ['1|DB' => '_LUAR1_0', '1|GAGAL' => '#REF!', '1|SEBAGIAN' => '_LUAR1_1'],
            'gagal' => ['_LUAR1_1' => true],
            'sel' => ['_LUAR1_1' => ['P13' => [DataType::TYPE_NUMERIC, 40.0]], '_LUAR1_0' => ['A1' => [DataType::TYPE_NUMERIC, 7.0], 'B1' => [DataType::TYPE_NUMERIC, -0.145], 'A2' => [DataType::TYPE_STRING, 'x']]],
        ];
        $nama = [['nama' => 'Tab_Luar', 'lembar' => null, 'nilai' => "'[1]DB'!\$A\$1:\$B\$2", 'lokal' => false, 'cakupan' => null]];
        $sel = [
            'P1' => self::n(7),
            'Z1' => self::f('=VLOOKUP(P1,Tab_Luar,2,0)'),
            'Z2' => self::f("='[1]DB'!B1*2"),
            'Z3' => self::f("='[1]GAGAL'!E43"),
            'Z4' => self::f("=SUM('[1]GAGAL'!\$A\$1:\$B\$2)+1"),
            'Z5' => self::f("='[1]DB'!A2"),
            'Z6' => self::f("='[1]SEBAGIAN'!P13"),
            'Z7' => self::f("='[1]SEBAGIAN'!T13"),
            'Z8' => self::f("='[1]DB'!C9"),
        ];
        $hasil = $this->hitung($sel, $nama, $luar);

        $this->assertSame(-0.145, $hasil->nilai['S!Z1']);
        $this->assertSame(-0.29, $hasil->nilai['S!Z2']);
        // Lembar luar gagal diperbarui tanpa cache sel (refreshError) → #REF! seperti Excel (Autoclave SERTIFIKAT!I40).
        $this->assertSame('#REF!', $hasil->nilai['S!Z3']);
        $this->assertSame('#REF!', $hasil->nilai['S!Z4']);
        $this->assertSame('x', $hasil->nilai['S!Z5']);
        // refreshError tapi sebagian sel tersimpan: sel tersimpan = nilainya, sel tunggal yang tak tersimpan = #REF! (Refractometer B97);
        // lembar yang sehat: sel tak tersimpan = kosong = 0.
        $this->assertSame(40.0, $hasil->nilai['S!Z6']);
        $this->assertSame('#REF!', $hasil->nilai['S!Z7']);
        $this->assertSame(0.0, (float) $hasil->nilai['S!Z8']);
    }

    public function test_pemisah_desimal_teks_mengikuti_bukti_cache_workbook(): void
    {
        $buat = static fn (array $sel) => new ModelHitung([['judul' => 'S', 'status' => 'visible', 'sel' => $sel]], [], '1900');

        $this->assertSame(',', $buat([])->pemisahDesimal());
        $this->assertSame('.', $buat(['A1' => self::f('=CONCATENATE("A/±",B1)', 'A/±0.15')])->pemisahDesimal());
        $this->assertSame(',', $buat(['A1' => self::f('="B/±"&B1', 'B/±0,5')])->pemisahDesimal());
        // Angka literal di rumus bukan bukti lokal mesin.
        $this->assertSame(',', $buat(['A1' => self::f('="x 0.5 "&B1', 'x 0.5 1')])->pemisahDesimal());
    }

    public function test_cache_tautan_luar_dibaca_dari_paket_xlsx_dan_nama_global_dipulihkan(): void
    {
        $jalur = sys_get_temp_dir().DIRECTORY_SEPARATOR.'luar-'.bin2hex(random_bytes(6)).'.zip';
        $zip = new ZipArchive;
        $zip->open($jalur, ZipArchive::CREATE);
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns:r="x"><definedNames><definedName name="Tab_Luar">\'[1]DB\'!$A$1:$B$2</definedName><definedName name="Lokal" localSheetId="0">\'[1]DB\'!$A$1</definedName></definedNames>'
            .'<externalReferences><externalReference r:id="rId9"/></externalReferences></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="rId9" Type="x" Target="externalLinks/externalLink1.xml"/></Relationships>');
        $zip->addFromString('xl/externalLinks/externalLink1.xml', '<externalLink><externalBook><sheetNames><sheetName val="DB"/><sheetName val="Rusak"/></sheetNames><sheetDataSet>'
            .'<sheetData sheetId="0"><row r="1"><cell r="A1"><v>7</v></cell><cell r="B1" t="str"><v>teks</v></cell><cell r="C1" t="e"><v>#N/A</v></cell><cell r="D1" t="b"><v>1</v></cell></row></sheetData>'
            .'<sheetData sheetId="1" refreshError="1"/></sheetDataSet></externalBook></externalLink>');
        $zip->close();

        try {
            $luar = ModelHitung::luarDariZip($jalur);
        } finally {
            @unlink($jalur);
        }

        $this->assertSame(['1|DB' => '_LUAR1_0', '1|RUSAK' => '#REF!'], $luar['peta']);
        $this->assertSame([DataType::TYPE_NUMERIC, 7.0], $luar['sel']['_LUAR1_0']['A1']);
        $this->assertSame([DataType::TYPE_STRING, 'teks'], $luar['sel']['_LUAR1_0']['B1']);
        $this->assertSame([DataType::TYPE_ERROR, '#N/A'], $luar['sel']['_LUAR1_0']['C1']);
        $this->assertSame([DataType::TYPE_BOOL, true], $luar['sel']['_LUAR1_0']['D1']);
        $this->assertArrayNotHasKey('_LUAR1_1', $luar['sel']);
        // Hanya nama GLOBAL yang dipulihkan (reader PhpSpreadsheet mengubahnya jadi #REF!).
        $this->assertSame(["'[1]DB'!\$A\$1:\$B\$2"], array_values($luar['nama']));
        $this->assertArrayHasKey('TAB_LUAR', $luar['nama']);
    }

    public function test_rujukan_lembar_dengan_ref_rusak_jadi_galat_ref(): void
    {
        // Ultrasonic Flowrate DATABASE!S26: =1/'PERHITUNGAN FC'!#REF!
        $sel = ['Z1' => self::f("=1/'PERHITUNGAN FC'!#REF!", '#REF!'), 'Z2' => self::f('=[3]OD!#REF!', '#REF!')];
        $hasil = $this->hitung($sel);

        $this->assertSame('#REF!', $hasil->nilai['S!Z1']);
        $this->assertSame('#REF!', $hasil->nilai['S!Z2']);
        $this->assertSame([], $hasil->galat);
    }

    public function test_fungsi_statistik_meneruskan_galat_di_rentang(): void
    {
        // Hydrometer PERHITUNGAN!T37: AVERAGE atas sel #VALUE! = #VALUE! (bukan #DIV/0!).
        $sel = self::tabel() + [
            'Z1' => self::f('=AVERAGE(C1:C3)'), 'Z2' => self::f('=MEDIAN(C1:C3)'), 'Z3' => self::f('=LARGE(C1:C3,1)'),
            'Z4' => self::f('=SLOPE(C1:C3,A1:A3)'), 'Z5' => self::f('=SUMPRODUCT(C1:C3,A1:A3)'), 'Z6' => self::f('=AVERAGE(A1:A3)'),
            'Z7' => self::f('=COUNT(C1:C3)'), 'Z8' => self::f('=SUM(C1:C3)'),
        ];
        $hasil = $this->hitung($sel);

        foreach (['Z1', 'Z2', 'Z3', 'Z4', 'Z5', 'Z8'] as $a) {
            $this->assertSame('#VALUE!', $hasil->nilai['S!'.$a], $a);
        }

        $this->assertSame(1.0, (float) $hasil->nilai['S!Z6']);
        $this->assertSame(2, $hasil->nilai['S!Z7']);
    }

    public function test_forecast_galat_di_larik_dan_tanpa_pasangan_angka(): void
    {
        // Thermocouple Interpolasi!B52: known_y memuat #REF! → #REF!. Tanpa pasangan angka → #DIV/0!.
        $sel = [
            'A1' => self::n(1), 'A2' => self::n(2), 'B1' => self::n(5), 'B2' => [DataType::TYPE_ERROR, '#REF!', null, null, null],
            'D1' => self::n(1), 'D2' => self::n(2), 'E1' => self::n(3), 'E2' => self::n(5),
            'Z1' => self::f('=FORECAST(1.5,B1:B2,A1:A2)'), 'Z2' => self::f('=FORECAST(1.5,A1:A2,B1:B2)'),
            'Z3' => self::f('=FORECAST(1.5,Y1:Y2,A1:A2)'), 'Z4' => self::f('=FORECAST(3,E1:E2,D1:D2)'),
        ];
        $hasil = $this->hitung($sel);

        $this->assertSame('#REF!', $hasil->nilai['S!Z1']);
        $this->assertSame('#REF!', $hasil->nilai['S!Z2']);
        $this->assertSame('#DIV/0!', $hasil->nilai['S!Z3']);
        $this->assertEqualsWithDelta(7.0, $hasil->nilai['S!Z4'], 1e-12);
    }

    public function test_lookup_nilai_cari_kosong_dicari_sebagai_nol_dan_tidak_cocok_sel_kosong(): void
    {
        // DRUCK07G PERHITUNGAN FC!AH24: VLOOKUP(sel kosong, tabel berisi baris 0) = baris 0.
        $sel = self::tabel() + [
            'Z1' => self::f('=VLOOKUP(Y9,A1:B3,2,0)'), // baris 0 → 30
            'Z2' => self::f('=VLOOKUP(Y9,A1:B2,2,0)'), // tanpa 0 → #N/A
            'Z3' => self::f('=VLOOKUP(Y9,X1:Y3,2,0)'), // tabel kosong → #N/A (Tipe_Enclosure, INPUT DATA!X6)
            'Z4' => self::f('=MATCH(Y9,A1:A3,0)'),
            'Z5' => self::f('=MATCH(Y9,A1:A2,0)'),
        ];
        $hasil = $this->hitung($sel);

        $this->assertEquals(30, $hasil->nilai['S!Z1']);
        $this->assertSame('#N/A', $hasil->nilai['S!Z2']);
        $this->assertSame('#N/A', $hasil->nilai['S!Z3']);
        $this->assertSame(3, $hasil->nilai['S!Z4']);
        $this->assertSame('#N/A', $hasil->nilai['S!Z5']);
    }

    public function test_vlookup_boolean_float_penuh_dan_indeks_kolom_di_luar_tabel(): void
    {
        $sel = [
            'A1' => self::n(13.309000000000225), 'B1' => self::n(0.28), 'A2' => self::n(1.5), 'B2' => self::n(9.0),
            'C1' => self::n(13.309000000000225), 'D1' => self::n(false),
            // Timbangan Subtitusi PERHITUNGAN FC!D164: angka >14 digit harus cocok persis dengan selnya sendiri.
            'Z1' => self::f('=VLOOKUP(C1,A1:B2,2,0)'),
            // Turbidimeter SERTIFIKAT!I35: nilai-cari FALSE tidak cocok dengan apa pun → #N/A.
            'Z2' => self::f('=VLOOKUP(D1,A1:B2,2,0)'),
            // Timbangan Subtitusi INPUT DATA!AD21: indeks kolom 5 > 2 kolom — tak ketemu #N/A, ketemu #REF!.
            'Z3' => self::f('=VLOOKUP(99,A1:B2,5,0)'), 'Z4' => self::f('=VLOOKUP(1.5,A1:B2,5,0)'),
        ];
        $hasil = $this->hitung($sel);

        $this->assertSame(0.28, $hasil->nilai['S!Z1']);
        $this->assertSame('#N/A', $hasil->nilai['S!Z2']);
        $this->assertSame('#N/A', $hasil->nilai['S!Z3']);
        $this->assertSame('#REF!', $hasil->nilai['S!Z4']);
    }

    public function test_match_tipe_1_memakai_pencarian_biner_pada_data_tak_terurut(): void
    {
        // Thermocouple Graptech Interpolasi!C102: MATCH(50,{0,100,200,25},1) = 1 di Excel (linear: 4).
        $sel = [
            'A1' => self::n(0), 'A2' => self::n(100), 'A3' => self::n(200), 'A4' => self::n(25),
            'B1' => self::n(10), 'B2' => self::n(20), 'B3' => self::n(30), 'B4' => self::n(40),
            'Z1' => self::f('=MATCH(50,A1:A4,1)'), 'Z2' => self::f('=MATCH(150,A1:A4,1)'), 'Z3' => self::f('=MATCH(-5,A1:A4,1)'),
            'Z4' => self::f('=MATCH(500,A1:A3,1)'),
        ];
        $hasil = $this->hitung($sel);

        $this->assertSame(1, $hasil->nilai['S!Z1']);
        $this->assertSame(2, $hasil->nilai['S!Z2']);
        $this->assertSame('#N/A', $hasil->nilai['S!Z3']);
        $this->assertSame(3, $hasil->nilai['S!Z4']);
    }

    public function test_minus_unar_pada_sel_kosong_nol_dan_pada_teks_value(): void
    {
        // Suhu Enclosure Recorder Interpolasi!O59: =-Standar_Kalibrator!P64 (sel kosong) = 0.
        $sel = ['A1' => self::n('abc'), 'A2' => self::n(2.5), 'Z1' => self::f('=-Y9'), 'Z2' => self::f('=-A1'), 'Z3' => self::f('=-A2*2'), 'Z4' => self::f('=3*-A2')];
        $hasil = $this->hitung($sel);

        $this->assertSame('0', sprintf('%.17G', (float) $hasil->nilai['S!Z1']));
        $this->assertSame('#VALUE!', $hasil->nilai['S!Z2']);
        $this->assertSame(-5.0, (float) $hasil->nilai['S!Z3']);
        $this->assertSame(-7.5, (float) $hasil->nilai['S!Z4']);
    }

    public function test_angka_jadi_teks_dengan_koma_desimal_seperti_excel_indonesia(): void
    {
        // Graduated Volumetric SERTIFIKAT!T14: CONCATENATE("B","/±",0.5) = "B/±0,5".
        $sel = [
            'A1' => self::n(0.5), 'A2' => self::n(1 / 3), 'A3' => self::n(100.0), 'A4' => self::n(1e-7),
            'Z1' => self::f('=CONCATENATE("B","/±",A1)'), 'Z2' => self::f('=A1&"x"'), 'Z3' => self::f('=A2&""'),
            'Z4' => self::f('=A3&"%"'), 'Z5' => self::f('=A4&""'), 'Z6' => self::f('=A1+0.1&""'),
        ];
        $hasil = $this->hitung($sel);

        $this->assertSame('B/±0,5', $hasil->nilai['S!Z1']);
        $this->assertSame('0,5x', $hasil->nilai['S!Z2']);
        $this->assertSame('0,333333333333333', $hasil->nilai['S!Z3']);
        $this->assertSame('100%', $hasil->nilai['S!Z4']);
        $this->assertSame('1E-07', $hasil->nilai['S!Z5']);
        $this->assertSame('0,6', $hasil->nilai['S!Z6']);
    }

    public function test_model_dengan_tautan_luar_lolos_larik_dan_kembali(): void
    {
        $luar = ['peta' => ['1|DB' => '_LUAR1_0'], 'sel' => ['_LUAR1_0' => ['A1' => [DataType::TYPE_NUMERIC, 7.0]]]];
        $model = new ModelHitung([['judul' => 'S', 'status' => 'visible', 'sel' => []]], [], '1900', $luar);
        $kembali = ModelHitung::dariLarik($model->keLarik());

        $this->assertSame($luar, $kembali?->luar);
        // Model lama tanpa kunci `luar` tetap terbaca.
        $lama = $model->keLarik();
        unset($lama['luar']);
        $this->assertSame([], ModelHitung::dariLarik($lama)?->luar);
    }
}
