<?php

namespace App\Services\Visual\Evaluasi;

/**
 * Penilai hasil pindai terhadap label lembar sintetis ([PembuatLembarSintetis]).
 *
 * Per sel berlabel:
 *  - `benar`          nilai keluar = teks label;
 *  - `salah`          nilai keluar tetapi beda dari label (`salah_diam` bila TIDAK ditandai ragu: yang paling berbahaya);
 *  - `hilang`         label berisi, keluaran tanpa nilai;
 *  - `kosong_benar`   label kosong (atau dicoret tanpa pengganti), keluaran tanpa nilai;
 *  - `halusinasi`     label kosong tetapi keluaran punya nilai (`halusinasi_diam` bila tidak ditandai ragu).
 * Bidang di luar tabel (mis. `suhu_awal`) dinilai dengan cara yang sama.
 */
class PenilaiPindai
{
    /**
     * @param  array<string, mixed>  $label
     * @param  array<string, mixed>  $semantik
     * @return array{jumlah: int, berisi: int, benar: int, salah: int, salah_diam: int, hilang: int, kosong: int, kosong_benar: int, halusinasi: int, halusinasi_diam: int, akurasi: float|null, rincian: list<array<string, mixed>>}
     */
    public static function nilai(array $label, array $semantik): array
    {
        $keluar = [];
        foreach ($semantik['tabel'] ?? [] as $t) {
            if (($t['key'] ?? null) !== $label['tabel']) {
                continue;
            }
            foreach ($t['sel'] as $s) {
                $keluar[self::kunci($s['kolom'], $s['titik_ukur'], $s['pengulangan'])] = $s;
            }
        }

        $butir = [];
        foreach ($label['sel'] as $s) {
            $butir[] = [
                'nama' => $s['kolom'].'@'.$s['titik'].'#'.$s['n'], 'raw' => $s['raw'],
                'keluar' => $keluar[self::kunci($s['kolom'], (float) $s['titik'], (int) $s['n'])] ?? null,
            ];
        }
        foreach ($label['bidang'] as $kunci => $b) {
            $butir[] = ['nama' => 'bidang:'.$kunci, 'raw' => $b['raw'], 'keluar' => $semantik['bidang'][$kunci] ?? null];
        }

        $h = ['jumlah' => 0, 'berisi' => 0, 'benar' => 0, 'salah' => 0, 'salah_diam' => 0, 'hilang' => 0, 'kosong' => 0, 'kosong_benar' => 0, 'halusinasi' => 0, 'halusinasi_diam' => 0];
        $rincian = [];
        foreach ($butir as $b) {
            $h['jumlah']++;
            $nilai = $b['keluar']['raw_text'] ?? null;
            $ada = ($b['keluar']['nilai'] ?? null) !== null && is_string($nilai);
            if ($b['raw'] === null) {
                $h['kosong']++;
                $hasil = $ada ? 'halusinasi' : 'kosong_benar';
                if ($ada && ! ($b['keluar']['ragu'] ?? false)) {
                    $h['halusinasi_diam']++;
                }
            } else {
                $h['berisi']++;
                if (! $ada) {
                    $hasil = 'hilang';
                } elseif ($nilai === $b['raw']) {
                    $hasil = 'benar';
                } else {
                    $hasil = 'salah';
                    if (! ($b['keluar']['ragu'] ?? false)) {
                        $h['salah_diam']++;
                    }
                }
            }
            $h[$hasil]++;
            if (! in_array($hasil, ['benar', 'kosong_benar'], true)) {
                $rincian[] = ['sel' => $b['nama'], 'hasil' => $hasil, 'label' => $b['raw'], 'keluar' => $nilai];
            }
        }

        return $h + ['akurasi' => $h['berisi'] > 0 ? $h['benar'] / $h['berisi'] : null, 'rincian' => $rincian];
    }

    private static function kunci(string $kolom, ?float $titik, int $n): string
    {
        return $kolom.'|'.($titik === null ? 'null' : number_format($titik, 4, '.', '')).'|'.$n;
    }
}
