<?php

namespace App\Services\Visual\Evaluasi;

/**
 * Pengganti Gemini untuk tes dan evaluasi tanpa kunci: membuat jawaban model (bentuk [PembacaSemantik])
 * dari label lembar sintetis, dengan kesalahan yang bisa disuntikkan. Ini bukan model sungguhan dan
 * tidak membuktikan akurasi; ia membuktikan bahwa PIPELINE SERVER menangkap kesalahan yang disuntikkan.
 *
 * Kesalahan (`$salah`): halusinasi (sel kosong diisi nilai sel tetangga, status terbaca), salah_baca
 * (digit terakhir diubah pada setiap sel ke-3 yang berisi), tanpa_bbox, bukan_angka (satuan menempel).
 */
class SimulasiModel
{
    /**
     * @param  array<string, mixed>  $label
     * @param  array<string, mixed>  $tata
     * @param  list<string>  $salah
     * @return array<string, mixed>
     */
    public static function jawab(array $label, array $tata, array $salah = []): array
    {
        $sel = [];
        $terakhir = null;
        $hitung = 0;
        foreach ($label['sel'] as $s) {
            $raw = $s['raw'];
            $st = $s['status'] === 'kosong' ? 'kosong' : ($s['status'] === 'dicoret_tanpa_pengganti' ? 'tak_terbaca' : $s['status']);
            $bb = $s['bbox'] ?? [];
            if ($raw === null && in_array('halusinasi', $salah, true) && $terakhir !== null && $s['status'] === 'kosong') {
                $raw = $terakhir;
                $st = 'terbaca';
                $bb = [100, 100, 130, 180];
            }
            if ($raw !== null && in_array('salah_baca', $salah, true) && ++$hitung % 3 === 0) {
                $raw = self::ubahDigit($raw);
            }
            if ($raw !== null && in_array('bukan_angka', $salah, true) && $hitung % 5 === 0) {
                $raw .= ' mm';
            }
            if (in_array('tanpa_bbox', $salah, true) && $raw !== null && ($hitung + 1) % 4 === 0) {
                $bb = [];
            }
            if ($s['raw'] !== null) {
                $terakhir = $s['raw'];
            }
            $judul = self::judulKolom($tata, $s);
            $sel[] = [
                'c' => $s['kolom'], 'h' => $judul, 'r' => self::angka((float) $s['titik'], $tata), 'n' => $s['n'],
                'raw' => $raw ?? '', 'st' => $st, 'cf' => $raw === null ? 0.9 : 0.93, 'bb' => $bb,
            ];
        }
        // Urutan baris di jawaban mengikuti kertas (bukan urutan skema).
        usort($sel, fn (array $a, array $b): int => array_search((float) str_replace(',', '.', $a['r']), $tata['urutan_titik'], false)
            <=> array_search((float) str_replace(',', '.', $b['r']), $tata['urutan_titik'], false));

        $f = [];
        foreach ($label['bidang'] as $k => $b) {
            $f[] = ['k' => $k, 'raw' => $b['raw'] ?? '', 'st' => $b['raw'] === null ? 'kosong' : 'terbaca', 'cf' => 0.9, 'bb' => $b['bbox'] ?? []];
        }

        return [
            'f' => $f,
            'tb' => [['k' => $label['tabel'], 'j' => 'Before adjustment', 'h' => $tata['kolom'], 'c' => $sel]],
        ];
    }

    /**
     * Bacaan kedua yang dibuat dari label (pembaca kedua yang "sempurna"); sel tanpa label = "~".
     *
     * @param  array<string, mixed>  $label
     * @param  array<string, mixed>  $semantik
     * @param  list<array{id: int, jalur: list<string|int>, raw: string}>  $daftar
     * @return array<int, string>
     */
    public static function bacaanKedua(array $label, array $semantik, array $daftar): array
    {
        $peta = [];
        foreach ($label['sel'] as $s) {
            $peta[$s['kolom'].'|'.number_format((float) $s['titik'], 4, '.', '').'|'.$s['n']] = $s['raw'];
        }
        $bacaan = [];
        foreach ($daftar as $d) {
            if ($d['jalur'][0] === 'bidang') {
                $bacaan[$d['id']] = $label['bidang'][$d['jalur'][1]]['raw'] ?? '~';

                continue;
            }
            $s = $semantik['tabel'][$d['jalur'][1]]['sel'][$d['jalur'][3]];
            $kunci = $s['kolom'].'|'.number_format((float) $s['titik_ukur'], 4, '.', '').'|'.$s['pengulangan'];
            $bacaan[$d['id']] = $peta[$kunci] ?? '~';
        }

        return $bacaan;
    }

    /**
     * Bacaan penuh kedua (jalur ringkas lama) yang jujur: satu baris per titik (judul titik tercetak + nilai berisi),
     * dan satu baris untuk bidang di luar tabel.
     *
     * @param  array<string, mixed>  $label
     * @param  array<string, mixed>  $tata
     * @return list<list<string>>
     */
    public static function barisPenuh(array $label, array $tata): array
    {
        $baris = [];
        foreach ($label['sel'] as $s) {
            $k = number_format((float) $s['titik'], 4, '.', '');
            $baris[$k] ??= [self::angka((float) $s['titik'], $tata)];
            if ($s['raw'] !== null) {
                $baris[$k][] = $s['raw'];
            }
        }
        $baris = array_values($baris);
        $baris[] = array_values(array_filter(array_column($label['bidang'], 'raw'), 'is_string'));

        return $baris;
    }

    /** @param  array<string, mixed>  $tata */
    private static function angka(float $v, array $tata): string
    {
        $s = number_format($v, 2, '.', '');

        return $tata['koma'] ? str_replace('.', ',', $s) : $s;
    }

    /**
     * @param  array<string, mixed>  $tata
     * @param  array<string, mixed>  $s
     */
    private static function judulKolom(array $tata, array $s): string
    {
        foreach ($tata['kolom'] as $judul) {
            if (str_ends_with($judul, ' '.$s['n']) && self::jenis($judul) === $s['kolom']) {
                return $judul;
            }
        }

        return '';
    }

    private static function jenis(string $judul): string
    {
        return (bool) preg_match('/°|suhu|temp/i', $judul) ? 'suhu' : 'pembacaan';
    }

    private static function ubahDigit(string $raw): string
    {
        $i = strlen($raw) - 1;
        while ($i >= 0 && ! ctype_digit($raw[$i])) {
            $i--;
        }
        if ($i < 0) {
            return $raw;
        }
        $raw[$i] = (string) (((int) $raw[$i] + 3) % 10);

        return $raw;
    }
}
