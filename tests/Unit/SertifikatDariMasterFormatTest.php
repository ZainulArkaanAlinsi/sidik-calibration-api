<?php

namespace Tests\Unit;

use App\Services\Studio\Workbook\SertifikatDariMaster;
use App\Support\Angka;
use App\Support\FormatAngkaExcel;
use App\Support\TataLetakSertifikat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Number format sel sheet SERTIFIKAT master dicetak seperti tampilan Excel
 * (sertifikat workbook = master persis). Angka uji dihitung dari aturan format
 * Excel yang terdokumentasi; tidak ada Excel di mesin uji.
 */
class SertifikatDariMasterFormatTest extends TestCase
{
    private const TITIK = ['pemisah_desimal' => '.'];

    private const KOMA = ['pemisah_desimal' => ','];

    /** @return array<string, array{float, string, string}> */
    public static function kasus(): array
    {
        return [
            'ilmiah 0.00E+00 kecil' => [0.0012, '0.00E+00', '1.20E-03'],
            'ilmiah 0.00E+00 besar' => [12345.678, '0.00E+00', '1.23E+04'],
            'ilmiah nol' => [0.0, '0.00E+00', '0.00E+00'],
            'ilmiah pembulatan naik eksponen' => [9.996, '0.00E+00', '1.00E+01'],
            'ilmiah negatif' => [-0.0012, '0.00E+00', '-1.20E-03'],
            'ilmiah 0.0E+00' => [0.00012345, '0.0E+00', '1.2E-04'],
            'ilmiah E- tanpa plus' => [1500.0, '0.0E-00', '1.5E03'],
            'persen' => [0.1234, '0.0%', '12.3%'],
            'persen setengah naik' => [0.0005, '0.0%', '0.1%'],
            'persen nol desimal' => [0.256, '0%', '26%'],
            'literal berkutip' => [1.5, '0.00"x"', '1.50x'],
            'literal backslash' => [2.0, '0.0\\x', '2.0x'],
            'warna merah positif' => [1.234, '[Red]0.00', '1.23'],
            'dua bagian negatif' => [-1.234, '0.00;[Red]-0.00', '-1.23'],
            'dua bagian kurung' => [-1.234, '0.00_);(0.00)', '(1.23)'],
            'dua bagian positif padding' => [1.234, '0.00_);(0.00)', '1.23'],
            'tiga bagian nol' => [0.0, '0.0;-0.0;"nol"', 'nol'],
            'tiga bagian positif' => [2.25, '0.0;-0.0;"nol"', '2.3'],
            'padding _- diabaikan' => [1.234, '0.00_-', '1.23'],
            'opsional 0.## bulat' => [5.0, '0.##', '5.'],
            'opsional 0.## satu' => [5.1, '0.##', '5.1'],
            'opsional 0.## dua' => [5.126, '0.##', '5.13'],
            'opsional 0.0# minimal' => [5.0, '0.0#', '5.0'],
            'ribuan' => [1234567.891, '#,##0.00', '1,234,567.89'],
            'ribuan kecil' => [12.3, '#,##0.00', '12.30'],
            'ribuan tanpa desimal' => [1234.5, '#,##0', '1,235'],
            'ribuan kurung merah' => [-1234.5, '#,##0.00_);[Red](#,##0.00)', '(1,234.50)'],
            'tanpa nol depan' => [0.5, '#.00', '.50'],
            'tanpa nol depan bulat' => [12.345, '#.00', '12.35'],
            'tanpa nol depan nol' => [0.0, '#.00', '.00'],
            'minus mungil tampil -0.00' => [-0.001, '0.00', '-0.00'],
            'General 12 digit' => [123456789012.0, 'General', '1.23457E+11'],
            'General 11 digit' => [12345678901.0, 'General', '12345678901'],
            'General sepertiga' => [1 / 3, 'General', '0.333333333'],
            'General derau biner' => [0.1 + 0.2, 'General', '0.3'],
            'General kecil' => [0.00001, 'General', '1E-05'],
            'General batas kecil' => [0.0001, 'General', '0.0001'],
            'General bulat' => [100.0, 'General', '100'],
            'General sepuluh digit sig' => [1234567.891234567, 'General', '1234567.891'],
            'General negatif' => [-0.5, 'General', '-0.5'],
            'General nol' => [0.0, 'General', '0'],
            'General k' => [2.0864, 'General', '2.0864'],
        ];
    }

    #[DataProvider('kasus')]
    public function test_tampilan_seperti_excel(float $nilai, string $format, string $harapan): void
    {
        $kode = FormatAngkaExcel::AWALAN.$format;

        $this->assertSame($harapan, TataLetakSertifikat::angka(TataLetakSertifikat::formatAngka($nilai, $kode), self::TITIK));
    }

    public function test_ribuan_ikut_gaya_tata_letak(): void
    {
        $teks = TataLetakSertifikat::formatAngka(1234567.891, 'xl:#,##0.00');

        $this->assertSame('1,234,567.89', TataLetakSertifikat::angka($teks, self::TITIK));
        $this->assertSame('1.234.567,89', TataLetakSertifikat::angka($teks, self::KOMA));
    }

    /** @return array<string, array{string}> */
    public static function tidakDidukung(): array
    {
        return ['kondisi' => ['[>100]0.0'], 'tanggal' => ['yyyy-mm-dd'], 'tanda tanya' => ['0.0?'], 'skala ribuan' => ['0,'], 'pecahan' => ['# ?/?'], 'teks' => ['@']];
    }

    #[DataProvider('tidakDidukung')]
    public function test_format_tak_didukung_ditolak_bukan_ditebak(string $format): void
    {
        $this->assertFalse(FormatAngkaExcel::dukung($format));
    }

    public function test_format_tetap_sama_dengan_tampilan_excel_angka(): void
    {
        mt_srand(11);

        for ($i = 0; $i < 400; $i++) {
            $nilai = (mt_rand(-10 ** 6, 10 ** 6) / 10 ** mt_rand(0, 6)) + (mt_rand(0, 1) ? 0.005 : 0.0);
            $desimal = mt_rand(0, 6);
            $kode = $desimal === 0 ? '0' : '0.'.str_repeat('0', $desimal);

            $this->assertSame(
                ($nilai < 0 ? '-' : '').Angka::tampilanExcel($nilai, $desimal),
                TataLetakSertifikat::formatAngka($nilai, FormatAngkaExcel::AWALAN.$kode),
                "nilai {$nilai} format {$kode}",
            );
        }
    }

    public function test_kode_xl_diterima_normalisasi_format_dan_profil_lain_tak_berubah(): void
    {
        $this->assertSame(['u95' => 'xl:0.0E+00', 'k' => '0.00'], TataLetakSertifikat::normalisasiFormat(['u95' => 'xl:0.0E+00', 'k' => '0.00']));
        $this->assertSame('1,0', TataLetakSertifikat::formatAngka(1.0, '0.0'));
        $this->assertSame(1, TataLetakSertifikat::desimalFormat('0.0'));
        $this->assertNull(TataLetakSertifikat::desimalFormat('xl:0.00E+00'));
        $this->assertSame(2, TataLetakSertifikat::desimalFormat('xl:#,##0.00'));

        $this->expectException(\InvalidArgumentException::class);
        TataLetakSertifikat::normalisasiFormat(['u95' => 'xl:yyyy']);
    }

    // ---- bentuk tabel dari sheet SERTIFIKAT -----------------------------

    /** @return array<string, mixed> */
    private static function sel(int $baris, int $kolom, string $tipe, string $s, ?string $f = null): array
    {
        return ['b' => $baris, 'k' => $kolom, 't' => $tipe, 's' => $s, 'f' => $f];
    }

    /** @return list<array<string, mixed>> */
    private static function sheet(string $formatRrpe = '0.00%'): array
    {
        $sel = [];

        foreach ([2 => 'Standard', 4 => 'Unit Under Test', 6 => 'Correction', 8 => 'U95%', 10 => 'k', 12 => 'RRPE', 14 => 'Remark', 16 => 'Kolom Lain', 18 => 'Kolom Rusak'] as $k => $judul) {
            $sel[] = self::sel(14, $k, 's', $judul);
        }

        // Tiga baris data; format U95 beda per baris (Gas Detector).
        foreach ([16 => '0.0', 17 => '0.0', 18 => '0.00'] as $b => $f95) {
            $sel[] = self::sel($b, 2, 'f', '10', null);          // General
            $sel[] = self::sel($b, 4, 'f', '10.1', '0.00');
            $sel[] = self::sel($b, 6, 'f', '-0.1', '0.0000');
            $sel[] = self::sel($b, 8, 'f', '0.06', $f95);
            $sel[] = self::sel($b, 10, 'n', '2', '0');
            $sel[] = self::sel($b, 12, 'f', '0.5', $formatRrpe);
            $sel[] = self::sel($b, 14, 's', 'OK');
            $sel[] = self::sel($b, 16, 'f', '3.3', '0.0');
            $sel[] = self::sel($b, 18, 'e', '#REF!');
        }

        return $sel;
    }

    public function test_format_per_baris_master_dan_general_bukan_desimal_profil(): void
    {
        $hasil = SertifikatDariMaster::dariSel(self::sheet(), 'SERTIFIKAT');

        $this->assertSame('master', $hasil['status']);
        $this->assertSame(['0.0', '0.0', '0.00'], array_column($hasil['format_baris'], 'u95'));
        $this->assertSame('xl:General', $hasil['format_baris'][0]['standar']);
        $this->assertSame('0.0000', $hasil['format']['koreksi']);
        $this->assertSame('0', $hasil['format']['k']);
    }

    public function test_kolom_tambahan_master_dikenali_dan_tidak_membuang_kolom(): void
    {
        $hasil = SertifikatDariMaster::dariSel(self::sheet(), 'SERTIFIKAT');
        $kolom = array_column($hasil['tata_letak']['kolom_hasil'], 'judul', 'kolom');

        $this->assertSame(
            ['standar', 'uut', 'koreksi', 'u95', 'tambahan:k', 'sebaran', 'remark', 'tambahan:master_ekstra16', 'tambahan:master_ekstra18'],
            array_keys($kolom),
        );
        $this->assertSame('RRPE', $kolom['sebaran']);
        // RRPE persen: nilai hasil sudah persen, `%` hanya dicetak (tidak ×100 lagi).
        $this->assertSame('xl:0.00"%"', $hasil['format']['sebaran']);
        // Sel rusak master tercetak apa adanya; angka sel master (data contoh) tidak dipakai.
        $this->assertSame(['ekstra18' => '#REF!'], $hasil['rusak']);
    }

    /** @return array<string, array{string, string}> */
    public static function formatSebaran(): array
    {
        return [
            'persen escape 1 desimal' => ['0.0\\%', 'xl:0.0\\%'],
            'persen escape 2 desimal' => ['0.00\\%', 'xl:0.00\\%'],
            'persen sungguhan' => ['0%', 'xl:0"%"'],
            'campuran escape dan sungguhan' => ['0.0\\%;-0.0%', 'xl:0.0\\%;-0.0"%"'],
        ];
    }

    #[DataProvider('formatSebaran')]
    public function test_format_rrpe_persen_escape_tetap_literal(string $formatMaster, string $harapan): void
    {
        $hasil = SertifikatDariMaster::dariSel(self::sheet($formatMaster), 'SERTIFIKAT');

        $this->assertSame($harapan, $hasil['format']['sebaran']);
        $this->assertTrue(FormatAngkaExcel::dukung(substr($harapan, 3)));
    }

    public function test_persen_escape_literal_tanpa_kali_100_persen_sungguhan_dikali(): void
    {
        $this->assertSame('12.3%', TataLetakSertifikat::angka(TataLetakSertifikat::formatAngka(12.3, 'xl:0.0\\%'), self::TITIK));
        $this->assertSame('12.35%', TataLetakSertifikat::angka(TataLetakSertifikat::formatAngka(12.345, 'xl:0.00\\%'), self::TITIK));
        $this->assertSame('12%', TataLetakSertifikat::angka(TataLetakSertifikat::formatAngka(0.12, 'xl:0%'), self::TITIK));
    }
}
