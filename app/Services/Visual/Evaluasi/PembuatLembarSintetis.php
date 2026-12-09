<?php

namespace App\Services\Visual\Evaluasi;

use RuntimeException;

/**
 * Pembuat lembar kerja SINTETIS berlabel untuk menguji pembaca foto tanpa foto pelanggan.
 *
 * Satu lembar = tabel hasil gaya lembar pH (titik ukur x pengulangan x [pembacaan, suhu]) yang tata
 * letaknya diacak per benih: urutan kolom, letak kolom titik, kata judul kolom (sinonim), arah urutan
 * baris, garis tabel yang bergeser, kolom tambahan, rotasi, blur, sel kosong, nilai dicoret lalu diganti
 * (atau dicoret tanpa pengganti), dan font mirip tulisan tangan (bila tersedia; kalau tidak, font bawaan GD).
 *
 * KETERBATASAN yang harus dibaca bersama angka akurasinya: ini BUKAN tulisan tangan sungguhan. Lembar
 * sintetis hanya membuktikan jalur (tata letak berubah, sel kosong tetap kosong, nilai tanpa bukti
 * tertolak), bukan akurasi baca tulisan tangan di dunia nyata (belum terukur: butuh foto berlabel manusia).
 *
 * Label: `{profil, tabel, bidang: {kunci: raw|null}, sel: [{kolom, titik, n, raw|null, status, bbox}]}`;
 * `bbox` = [ymin,xmin,ymax,xmax] 0..1000 pada gambar AKHIR (setelah rotasi).
 */
class PembuatLembarSintetis
{
    private const FONT_KANDIDAT = [
        'C:/Windows/Fonts/Inkfree.ttf', 'C:/Windows/Fonts/segoepr.ttf', 'C:/Windows/Fonts/LHANDW.TTF',
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Oblique.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
    ];

    private const JUDUL_PEMBACAAN = ['pH', 'Reading', 'Bacaan', 'Hasil Ukur'];

    private const JUDUL_SUHU = ['°C', 'Suhu', 'Temp.', 'Temperature'];

    private const JUDUL_TITIK = ['Solution Standard', 'Titik Ukur', 'Set Point', 'Nominal'];

    private const TITIK = [4.0, 7.0, 10.01];

    private ?string $font = null;

    public function __construct()
    {
        foreach (self::FONT_KANDIDAT as $f) {
            if (is_file($f)) {
                $this->font = $f;
                break;
            }
        }
    }

    /**
     * @param  array{rotasi?: float, blur?: bool, kosong?: float, coret?: float, kolom_ekstra?: bool}  $opsi
     * @return array{png: string, label: array<string, mixed>, tata: array<string, mixed>}
     */
    public function buat(int $benih, array $opsi = []): array
    {
        mt_srand($benih);
        $lebar = 1000;
        $tinggi = 720;
        $img = imagecreatetruecolor($lebar, $tinggi);
        if ($img === false) {
            throw new RuntimeException('GD tidak tersedia.');
        }
        $putih = imagecolorallocate($img, 250, 249, 245);
        $hitam = imagecolorallocate($img, 25, 25, 35);
        $biru = imagecolorallocate($img, 20, 40, 130);
        imagefilledrectangle($img, 0, 0, $lebar, $tinggi, $putih);

        $koma = (bool) mt_rand(0, 1);
        $ulang = mt_rand(2, 3);
        $titik = mt_rand(0, 1) ? self::TITIK : array_reverse(self::TITIK);
        $judulP = self::JUDUL_PEMBACAAN[mt_rand(0, 3)];
        $judulS = self::JUDUL_SUHU[mt_rand(0, 3)];
        $judulT = self::JUDUL_TITIK[mt_rand(0, 3)];
        $titikKanan = (bool) mt_rand(0, 1);
        $ekstra = ($opsi['kolom_ekstra'] ?? true) && mt_rand(0, 1);
        $pKosong = $opsi['kosong'] ?? 0.15;
        $pCoret = $opsi['coret'] ?? 0.12;

        // Kolom, kiri ke kanan: titik (kiri/kanan), lalu pasangan [pembacaan n, suhu n] per pengulangan.
        $kolom = [];
        for ($n = 1; $n <= $ulang; $n++) {
            $kolom[] = ['jenis' => 'pembacaan', 'n' => $n, 'judul' => $judulP.' '.$n];
            $kolom[] = ['jenis' => 'suhu', 'n' => $n, 'judul' => $judulS.' '.$n];
        }
        $titikKol = ['jenis' => 'titik', 'n' => 0, 'judul' => $judulT];
        $titikKanan ? array_push($kolom, $titikKol) : array_unshift($kolom, $titikKol);
        if ($ekstra) {
            $kolom[] = ['jenis' => 'ekstra', 'n' => 0, 'judul' => 'Ket.'];
        }

        // Field di luar tabel: suhu awal.
        $suhuAwal = $this->angka(mt_rand(240, 262) / 10, 1, $koma);
        $this->teks($img, 'Calibration Worksheet', 40, 50, 26, $hitam, false);
        $this->teks($img, 'Env. Condition - First:', 40, 100, 22, $hitam, false);
        $bidang = ['suhu_awal' => ['raw' => null, 'bbox' => null]];
        $kosongBidang = mt_rand(1, 100) / 100 < $pKosong;
        if (! $kosongBidang) {
            $bb = $this->teks($img, $suhuAwal, 330 + mt_rand(-10, 20), 100 + mt_rand(-4, 4), 28, $biru, true);
            $bidang['suhu_awal'] = ['raw' => $suhuAwal, 'bbox' => $bb];
        }

        $x0 = 40;
        $y0 = 150;
        $barisH = 78;
        $lebarKol = (int) floor(920 / count($kolom));
        $xs = [];
        foreach ($kolom as $i => $_) {
            $xs[$i] = $x0 + $i * $lebarKol + ($i === 0 ? 0 : mt_rand(-4, 4));
        }
        $xs[] = $x0 + count($kolom) * $lebarKol;
        $y = [];
        for ($r = 0; $r <= count($titik) + 1; $r++) {
            $y[$r] = $y0 + $r * $barisH + ($r === 0 ? 0 : mt_rand(-3, 3));
        }
        foreach ($y as $yy) {
            imagesetthickness($img, 2);
            imageline($img, $x0, $yy, $xs[count($kolom)], $yy + mt_rand(-2, 2), $hitam);
        }
        foreach ($xs as $xx) {
            imageline($img, $xx, $y0, $xx + mt_rand(-2, 2), $y[count($titik) + 1], $hitam);
        }
        foreach ($kolom as $i => $k) {
            $this->teks($img, $k['judul'], $xs[$i] + 8, $y0 + 48, 17, $hitam, false);
        }

        $sel = [];
        foreach ($titik as $r => $t) {
            $yTeks = $y[$r + 1] + 52;
            foreach ($kolom as $i => $k) {
                $xTeks = $xs[$i] + 10 + mt_rand(0, 8);
                if ($k['jenis'] === 'titik') {
                    $this->teks($img, $this->angka($t, 2, $koma), $xTeks, $yTeks, 24, $hitam, false);
                } elseif ($k['jenis'] === 'ekstra') {
                    if (mt_rand(0, 3) === 0) {
                        $this->teks($img, 'ok', $xTeks, $yTeks, 22, $biru, true);
                    }
                } else {
                    $sel[] = $this->isiSel($img, $k, $t, $xTeks, $yTeks + mt_rand(-6, 6), $koma, $pKosong, $pCoret, $biru);
                }
            }
        }

        // Rotasi + blur.
        $sudut = $opsi['rotasi'] ?? (mt_rand(-30, 30) / 10);
        $akhir = $img;
        $w2 = $lebar;
        $h2 = $tinggi;
        if (abs($sudut) > 0.05) {
            $akhir = imagerotate($img, $sudut, (int) $putih);
            $w2 = imagesx($akhir);
            $h2 = imagesy($akhir);
        }
        if ($opsi['blur'] ?? (bool) mt_rand(0, 1)) {
            imagefilter($akhir, IMG_FILTER_GAUSSIAN_BLUR);
        }

        $ubah = fn (?array $bb): ?array => $bb === null ? null : $this->ubahKotak($bb, $sudut, $lebar, $tinggi, $w2, $h2);
        foreach ($sel as $i => $s) {
            $sel[$i]['bbox'] = $ubah($s['bbox']);
        }
        foreach ($bidang as $kunci => $b) {
            $bidang[$kunci]['bbox'] = $ubah($b['bbox']);
        }

        ob_start();
        imagepng($akhir);
        $png = (string) ob_get_clean();

        return [
            'png' => $png,
            'label' => ['profil' => 'ph_meter', 'tabel' => 'sebelum_adjustment', 'bidang' => $bidang, 'sel' => $sel],
            'tata' => [
                'kolom' => array_column($kolom, 'judul'), 'titik_kanan' => $titikKanan, 'urutan_titik' => $titik,
                'rotasi' => $sudut, 'ekstra' => $ekstra, 'koma' => $koma, 'font' => $this->font !== null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function isiSel(\GdImage $img, array $k, float $titik, int $x, int $y, bool $koma, float $pKosong, float $pCoret, int $warna): array
    {
        $dasar = ['kolom' => $k['jenis'], 'titik' => $titik, 'n' => $k['n']];
        $nilai = $k['jenis'] === 'pembacaan'
            ? $this->angka($titik + mt_rand(-6, 6) / 100, 2, $koma)
            : $this->angka(mt_rand(240, 262) / 10, 1, $koma);
        $dadu = mt_rand(1, 100) / 100;

        if ($dadu < $pKosong) {
            return $dasar + ['raw' => null, 'status' => 'kosong', 'bbox' => null];
        }
        if ($dadu < $pKosong + $pCoret) {
            $lama = $k['jenis'] === 'pembacaan' ? $this->angka($titik + mt_rand(7, 20) / 100, 2, $koma) : $this->angka(mt_rand(263, 290) / 10, 1, $koma);
            $bb = $this->teks($img, $lama, $x, $y, 28, $warna, true);
            imagesetthickness($img, 3);
            imageline($img, $bb[1] - 4, (int) (($bb[0] + $bb[2]) / 2), $bb[3] + 4, (int) (($bb[0] + $bb[2]) / 2) + mt_rand(-3, 3), $warna);
            if (mt_rand(0, 2) === 0) {
                return $dasar + ['raw' => null, 'status' => 'dicoret_tanpa_pengganti', 'bbox' => null];
            }
            $baru = $this->teks($img, $nilai, $x + mt_rand(0, 6), $y + 30, 24, $warna, true);

            return $dasar + ['raw' => $nilai, 'status' => 'dicoret_diganti', 'bbox' => $baru];
        }

        return $dasar + ['raw' => $nilai, 'status' => 'terbaca', 'bbox' => $this->teks($img, $nilai, $x, $y, 28, $warna, true)];
    }

    private function angka(float $v, int $desimal, bool $koma): string
    {
        $s = number_format($v, $desimal, '.', '');

        return $koma ? str_replace('.', ',', $s) : $s;
    }

    /**
     * Tulis teks dan kembalikan kotaknya [ymin,xmin,ymax,xmax] dalam piksel (belum rotasi).
     *
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function teks(\GdImage $img, string $teks, int $x, int $y, int $ukuran, int $warna, bool $tangan): array
    {
        if ($this->font !== null) {
            $kotak = imagettfbbox($ukuran, 0, $this->font, $teks);
            imagettftext($img, $ukuran, 0, $x, $y, $warna, $this->font, $teks);

            return [$y + (int) min($kotak[1], $kotak[3], $kotak[5], $kotak[7]), $x + (int) min($kotak[0], $kotak[2], $kotak[4], $kotak[6]),
                $y + (int) max($kotak[1], $kotak[3], $kotak[5], $kotak[7]), $x + (int) max($kotak[0], $kotak[2], $kotak[4], $kotak[6])];
        }
        $f = $tangan ? 5 : 4;
        imagestring($img, $f, $x, $y - 14, $teks, $warna);

        return [$y - 14, $x, $y + 2, $x + imagefontwidth($f) * strlen($teks)];
    }

    /**
     * @param  array{0: int, 1: int, 2: int, 3: int}  $bb
     * @return array{0: int, 1: int, 2: int, 3: int} [ymin,xmin,ymax,xmax] 0..1000 pada gambar akhir
     */
    private function ubahKotak(array $bb, float $sudut, int $w, int $h, int $w2, int $h2): array
    {
        $rad = deg2rad($sudut);
        $c = cos($rad);
        $s = sin($rad);
        $xs = [];
        $ys = [];
        foreach ([[$bb[1], $bb[0]], [$bb[3], $bb[0]], [$bb[1], $bb[2]], [$bb[3], $bb[2]]] as [$px, $py]) {
            $dx = $px - $w / 2;
            $dy = $py - $h / 2;
            $xs[] = $w2 / 2 + $dx * $c + $dy * $s;
            $ys[] = $h2 / 2 - $dx * $s + $dy * $c;
        }
        $kunci = fn (float $v, int $maks): int => (int) max(0, min(1000, round($v / $maks * 1000)));

        return [$kunci(min($ys), $h2), $kunci(min($xs), $w2), $kunci(max($ys), $h2), $kunci(max($xs), $w2)];
    }
}
