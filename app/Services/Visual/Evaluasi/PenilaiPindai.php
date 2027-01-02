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
 *
 * Keluaran yang tidak punya pasangan di label (tabel lain, pengulangan atau bidang yang tidak ada di label)
 * tidak masuk jumlah/berisi/kosong, tetapi bila berisi nilai ia dihitung `halusinasi`. Bila dua sel tabel jatuh di
 * posisi yang sama, yang pertama dipindah ke daftar ini dan yang terakhir yang dinilai. Sel ganda yang sudah dibuang
 * `PembacaSemantik` sebelum sampai ke sini tidak dinilai di sini.
 *
 * `berisi_tabel` dan `hilang_tabel` hanya menghitung sel tabel, bukan bidang. [JalurEvaluasi] memakainya untuk
 * menentukan apakah bacaan terbaca.
 */
class PenilaiPindai
{
    /**
     * @param  array<string, mixed>  $label
     * @param  array<string, mixed>  $semantik
     * @return array{jumlah: int, berisi: int, benar: int, salah: int, salah_diam: int, hilang: int, kosong: int, kosong_benar: int, halusinasi: int, halusinasi_diam: int, berisi_tabel: int, hilang_tabel: int, akurasi: float|null, rincian: list<array<string, mixed>>}
     */
    public static function nilai(array $label, array $semantik): array
    {
        $keluar = [];
        $sisa = [];
        foreach ($semantik['tabel'] ?? [] as $t) {
            $kunciTabel = $t['key'] ?? null;
            foreach ($t['sel'] ?? [] as $s) {
                if ($kunciTabel !== $label['tabel']) {
                    $sisa[] = ['nama' => self::nama($kunciTabel, $s), 'sel' => $s];

                    continue;
                }
                $k = self::kunci($s['kolom'], $s['titik_ukur'], $s['pengulangan']);
                if (isset($keluar[$k])) {
                    $sisa[] = ['nama' => self::nama($label['tabel'], $keluar[$k]), 'sel' => $keluar[$k]];
                }
                $keluar[$k] = $s;
            }
        }

        $butir = [];
        $dipakai = [];
        foreach ($label['sel'] as $s) {
            $k = self::kunci($s['kolom'], (float) $s['titik'], (int) $s['n']);
            $dipakai[$k] = true;
            $butir[] = [
                'nama' => $s['kolom'].'@'.$s['titik'].'#'.$s['n'], 'raw' => $s['raw'], 'tabel' => true,
                'keluar' => $keluar[$k] ?? null,
            ];
        }
        foreach ($label['bidang'] as $kunci => $b) {
            $butir[] = ['nama' => 'bidang:'.$kunci, 'raw' => $b['raw'], 'tabel' => false, 'keluar' => $semantik['bidang'][$kunci] ?? null];
        }
        foreach ($keluar as $k => $s) {
            if (! isset($dipakai[$k])) {
                $sisa[] = ['nama' => self::nama($label['tabel'], $s), 'sel' => $s];
            }
        }
        foreach ($semantik['bidang'] ?? [] as $kunci => $b) {
            if (! array_key_exists($kunci, $label['bidang'])) {
                $sisa[] = ['nama' => 'bidang:'.$kunci, 'sel' => $b];
            }
        }

        $h = ['jumlah' => 0, 'berisi' => 0, 'benar' => 0, 'salah' => 0, 'salah_diam' => 0, 'hilang' => 0, 'kosong' => 0, 'kosong_benar' => 0, 'halusinasi' => 0, 'halusinasi_diam' => 0, 'berisi_tabel' => 0, 'hilang_tabel' => 0];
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
                if ($b['tabel']) {
                    $h['berisi_tabel']++;
                }
                if (! $ada) {
                    $hasil = 'hilang';
                    if ($b['tabel']) {
                        $h['hilang_tabel']++;
                    }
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

        foreach ($sisa as $u) {
            $nilai = $u['sel']['raw_text'] ?? null;
            if (($u['sel']['nilai'] ?? null) === null || ! is_string($nilai)) {
                continue;
            }
            $h['halusinasi']++;
            if (! ($u['sel']['ragu'] ?? false)) {
                $h['halusinasi_diam']++;
            }
            $rincian[] = ['sel' => $u['nama'], 'hasil' => 'halusinasi', 'label' => null, 'keluar' => $nilai];
        }

        return $h + ['akurasi' => $h['berisi'] > 0 ? $h['benar'] / $h['berisi'] : null, 'rincian' => $rincian];
    }

    private static function kunci(string $kolom, ?float $titik, int $n): string
    {
        return $kolom.'|'.($titik === null ? 'null' : number_format($titik, 4, '.', '')).'|'.$n;
    }

    /** Nama keluaran yang tidak punya pasangan di label, untuk rincian. */
    private static function nama($tabel, $sel): string
    {
        return 'keluaran tanpa pasangan, tabel '.($tabel ?? '?').': '.($sel['kolom'] ?? '?').'@'.($sel['titik_ukur'] ?? '?').'#'.($sel['pengulangan'] ?? '?');
    }
}
