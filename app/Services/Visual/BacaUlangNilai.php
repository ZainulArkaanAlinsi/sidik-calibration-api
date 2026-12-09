<?php

namespace App\Services\Visual;

use App\Support\PengamanCitra;
use GdImage;
use Throwable;

/**
 * Baca ULANG murah untuk verifikasi: tiap nilai berisi dipotong dari foto (kotaknya + bantalan),
 * semua potongan dikirim dalam SATU panggilan, dan bacaan kedua dibandingkan ke bacaan pertama.
 * Beda (atau bacaan kedua tak terbaca) = `ragu` + alasan `baca_ulang_beda`; bacaan pertama TETAP
 * dipakai (tidak ada yang "dipilih yang lebih masuk akal"). Potongan membuat model memandang SATU
 * angka tanpa konteks tabel, sehingga salah-baca yang bergantung konteks ikut tertangkap.
 */
class BacaUlangNilai
{
    /** Batas potongan per foto: biaya dan ukuran permintaan terkendali. Sisanya tidak terverifikasi (ragu). */
    public const MAKS_POTONGAN = 80;

    /** Bantalan tiap sisi, sebagai pecahan ukuran kotak, dengan lantai pecahan foto. */
    private const BANTALAN = 0.25;

    private const BANTALAN_MIN = 0.008;

    /**
     * Sel yang perlu dibaca ulang: ada nilai (bukan kosong / tak terbaca), kotak sah, dan (bawaan) sudah ragu.
     *
     * @param  array<string, mixed>  $semantik
     * @return list<array{id: int, jalur: list<string|int>, bbox: array{x0: float, y0: float, x1: float, y1: float}, raw: string}>
     */
    public static function daftar(array $semantik, bool $semua = false): array
    {
        $hasil = [];
        $tambah = function (array $jalur, array $bukti) use (&$hasil, $semua): void {
            // Bawaan: hanya nilai yang PERLU diverifikasi (ragu: keyakinan rendah, kewajaran, dicoret/diganti,
            // atau tidak disepakati dua bacaan penuh). Nilai yang disepakati dan yakin tidak dibaca ulang.
            if (! $semua && ! $bukti['ragu']) {
                return;
            }
            if ($bukti['nilai'] !== null && $bukti['bbox'] !== null && is_string($bukti['raw_text'])) {
                $hasil[] = ['id' => count($hasil) + 1, 'jalur' => $jalur, 'bbox' => $bukti['bbox'], 'raw' => $bukti['raw_text']];
            }
        };
        foreach ($semantik['bidang'] as $kunci => $bukti) {
            $tambah(['bidang', $kunci], $bukti);
        }
        foreach ($semantik['tabel'] as $i => $t) {
            foreach ($t['sel'] as $j => $s) {
                $tambah(['tabel', $i, 'sel', $j], $s);
            }
        }

        return $hasil;
    }

    /**
     * Potong satu kotak (dengan bantalan) jadi JPEG base64. Null bila gambar tidak terbaca.
     *
     * @param  array{x0: float, y0: float, x1: float, y1: float}  $bbox
     */
    public static function potong(string|GdImage $isiGambar, array $bbox): ?string
    {
        try {
            // Decode hanya lewat PengamanCitra (batas piksel dari header); pemanggil berulang
            // sebaiknya mendekode sekali lalu mengirim GdImage.
            $gambar = $isiGambar instanceof GdImage ? $isiGambar : PengamanCitra::dekode($isiGambar);
            if ($gambar === null) {
                return null;
            }
            $w = imagesx($gambar);
            $h = imagesy($gambar);
            $px = max(self::BANTALAN * ($bbox['x1'] - $bbox['x0']), self::BANTALAN_MIN);
            $py = max(self::BANTALAN * ($bbox['y1'] - $bbox['y0']), self::BANTALAN_MIN);
            $x0 = (int) floor(max(0.0, $bbox['x0'] - $px) * $w);
            $y0 = (int) floor(max(0.0, $bbox['y0'] - $py) * $h);
            $x1 = (int) ceil(min(1.0, $bbox['x1'] + $px) * $w);
            $y1 = (int) ceil(min(1.0, $bbox['y1'] + $py) * $h);
            $potong = imagecrop($gambar, ['x' => $x0, 'y' => $y0, 'width' => max(1, $x1 - $x0), 'height' => max(1, $y1 - $y0)]);
            if ($potong === false) {
                return null;
            }
            // Potongan kecil diperbesar supaya goresan tipis tetap terlihat model.
            if (imagesy($potong) < 96) {
                $besar = imagescale($potong, (int) max(1, round(imagesx($potong) * 96 / imagesy($potong))), 96);
                $potong = $besar !== false ? $besar : $potong;
            }
            ob_start();
            imagejpeg($potong, null, 88);

            return base64_encode((string) ob_get_clean());
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> responseJsonSchema jawaban baca ulang */
    public static function skemaJawaban(): array
    {
        return [
            'type' => 'object',
            'properties' => ['r' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => ['i' => ['type' => 'integer'], 't' => ['type' => 'string']],
                'required' => ['i', 't'],
            ]]],
            'required' => ['r'],
        ];
    }

    public static function instruksi(): string
    {
        return <<<'TXT'
Each image is a small crop of ONE handwritten value from a calibration worksheet, labelled "Crop N".
For every crop return t = the characters exactly as written (keep comma vs point, zeros, sign).
If the value is struck out and replaced, return ONLY the replacement. If nothing readable is written, or you are not sure, return "~".
Never guess, never round, never complete. Output only JSON matching the schema.
TXT;
    }

    /**
     * Gabungkan bacaan kedua ke `semantik`. `$bacaan` = id => teks bacaan kedua; id yang tidak ada = tidak
     * dibaca. `$gagal` = panggilan baca ulang gagal total: tak satu pun terverifikasi.
     *
     * @param  array<string, mixed>  $semantik
     * @param  list<array{id: int, jalur: list<string|int>, bbox: array<string, float>, raw: string}>  $daftar
     * @param  array<int, string>  $bacaan
     * @return array<string, mixed>
     */
    public static function gabung(array $semantik, array $daftar, array $bacaan, bool $gagal = false): array
    {
        foreach ($daftar as $butir) {
            $bukti = &self::rujuk($semantik, $butir['jalur']);
            $kedua = $bacaan[$butir['id']] ?? null;

            if ($gagal || $kedua === null) {
                $bukti['ragu'] = true;
                $bukti['alasan'][] = 'baca_ulang_tidak_ada';

                continue;
            }
            $kedua = trim($kedua);
            if ($kedua === '' || $kedua === '~' || ! BuktiNilai::samaTeks($kedua, $butir['raw'])) {
                $bukti['ragu'] = true;
                $bukti['alasan'][] = 'baca_ulang_beda';
                $bukti['baca_ulang'] = $kedua === '' ? '~' : $kedua;

                continue;
            }
            $bukti['baca_ulang'] = $kedua;
            unset($bukti);
        }
        $semantik['baca_ulang'] = $gagal ? 'gagal' : 'selesai';

        return $semantik;
    }

    /**
     * @param  array<string, mixed>  $akar
     * @param  list<string|int>  $jalur
     * @return array<string, mixed>
     */
    private static function &rujuk(array &$akar, array $jalur): array
    {
        $ptr = &$akar;
        foreach ($jalur as $k) {
            $ptr = &$ptr[$k];
        }

        return $ptr;
    }
}
