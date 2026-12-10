<?php

namespace App\Services\Cadangan;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Memulihkan dump `PembuangSql` (.sql.gz) ke koneksi tujuan, pernyataan demi
 * pernyataan secara streaming. Pemisah pernyataan sadar-kutip (nilai berisi
 * `;` atau baris baru aman).
 */
final class PemulihSql
{
    /**
     * @return array{tabel: int, baris: int, diharapkan: array<string,int>, pernyataan: int}
     */
    public function pulihkan(string $gzPath, string $koneksi): array
    {
        $db = DB::connection($koneksi);
        $pdo = $db->getPdo();
        $dialekTujuan = PembuangSql::dialek($db->getDriverName());

        $gz = gzopen($gzPath, 'rb');
        if ($gz === false) {
            throw new RuntimeException('Berkas dump tidak bisa dibuka.');
        }

        $dialek = null;
        $diharapkan = [];
        $akhir = false;
        $tabel = 0;
        $buf = '';
        $kutip = null;
        $n = 0;

        try {
            while (($baris = gzgets($gz)) !== false) {
                if ($buf === '' && $kutip === null) {
                    if (str_starts_with($baris, '--')) {
                        if (preg_match('/^-- dialek: (\w+)/', $baris, $m)) {
                            $dialek = $m[1];
                            if ($dialek !== $dialekTujuan) {
                                throw new RuntimeException("Dump berdialek '{$dialek}', tujuan '{$dialekTujuan}'.");
                            }
                        } elseif (preg_match('/^-- baris: (.+)=(\d+)$/', rtrim($baris), $m)) {
                            $diharapkan[$m[1]] = (int) $m[2];
                        } elseif (preg_match('/^-- akhir: tabel=(\d+)/', $baris, $m)) {
                            $akhir = true;
                            $tabel = (int) $m[1];
                        }

                        continue;
                    }
                    if (trim($baris) === '') {
                        continue;
                    }
                    if ($dialek === null) {
                        throw new RuntimeException('Bukan berkas dump Sidik (kepala tidak dikenali).');
                    }
                }

                $buf .= $baris;
                $this->pindai($baris, $kutip, $dialek === 'mysql');

                if ($kutip === null && str_ends_with(rtrim($baris), ';')) {
                    $pdo->exec($buf);
                    $n++;
                    $buf = '';
                }
            }
        } finally {
            gzclose($gz);
        }

        if ($buf !== '' || $kutip !== null) {
            throw new RuntimeException('Dump berakhir di tengah pernyataan (terpotong).');
        }
        if (! $akhir) {
            throw new RuntimeException('Dump tidak punya penutup (terpotong); pemulihan tidak lengkap.');
        }

        return ['tabel' => $tabel, 'baris' => array_sum($diharapkan), 'diharapkan' => $diharapkan, 'pernyataan' => $n];
    }

    /** @return array<string, array{diharapkan:int, hasil:int, sama:bool}> */
    public function bandingkan(string $koneksi, array $diharapkan): array
    {
        $db = DB::connection($koneksi);
        $g = $db->getQueryGrammar();
        $hasil = [];
        foreach ($diharapkan as $tabel => $n) {
            $ada = (int) ((array) $db->selectOne('SELECT COUNT(*) AS n FROM '.$g->wrap($tabel)))['n'];
            $hasil[$tabel] = ['diharapkan' => $n, 'hasil' => $ada, 'sama' => $ada === $n];
        }

        return $hasil;
    }

    /** Lacak status kutip (`'` dan backtick); backslash meloncat hanya di dialek mysql. */
    private function pindai(string $baris, ?string &$kutip, bool $backslash): void
    {
        $len = strlen($baris);
        $i = 0;
        while ($i < $len) {
            if ($kutip === null) {
                $i += strcspn($baris, "'`", $i);
                if ($i >= $len) {
                    return;
                }
                $kutip = $baris[$i++];

                continue;
            }
            $set = ($kutip === "'" && $backslash) ? "'\\" : $kutip;
            $i += strcspn($baris, $set, $i);
            if ($i >= $len) {
                return;
            }
            if ($baris[$i] === '\\') {
                $i += 2;

                continue;
            }
            // Kutip ganda ('') = dua kali buka-tutup; hasil akhirnya sama.
            $kutip = null;
            $i++;
        }
    }
}
