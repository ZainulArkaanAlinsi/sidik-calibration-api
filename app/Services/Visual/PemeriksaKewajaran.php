<?php

namespace App\Services\Visual;

use App\Services\Calibration\Profiles\CalibrationProfile;

/**
 * Cek kewajaran hasil baca di server, MEMAKAI info yang ada (profil, satuan skema). Hanya
 * MENCATAT (`peringatan` + `catatan`); tidak pernah mengubah, membetulkan, atau membuang nilai.
 * TIDAK PERNAH menyalakan `ragu` (keputusan pemilik 15 Des 2026): `ragu` hanya soal keterbacaan tulisan,
 * bukan jumlah desimal, pencilan statistik, atau posisi. Catatan hanya informasi untuk teknisi.
 *
 *  - `desimal_melebihi_resolusi`: kolom `pembacaan` bertulis lebih banyak desimal daripada resolusi titik itu;
 *  - `urutan_titik_tidak_monoton` (tabel): titik ukur yang tercetak tidak naik / turun;
 *  - `pencilan_pengulangan`: satu pembacaan jauh dari median pembacaan lain di titik yang sama;
 *  - `satuan_beda` (kolom): judul kolom menyebut satuan di dalam kurung yang tidak sama dengan satuan skema.
 */
class PemeriksaKewajaran
{
    /** Pencilan: |x - median| > K * max(1,4826*MAD, 0,2*|median|?...) lihat [pencilan]. */
    private const K_PENCILAN = 5.0;

    /**
     * @param  list<array<string, mixed>>  $sel  sel tabel hasil [TabelSemantik]; `ragu`/`alasan` ditambah di tempat
     * @param  array<string, mixed>  $skemaTabel
     * @param  list<array{header: string, key: string|null}>  $kolomTerpetakan
     * @return list<string> peringatan tingkat tabel
     */
    public static function periksa(array &$sel, array $skemaTabel, array $kolomTerpetakan, ?CalibrationProfile $profil): array
    {
        $peringatan = [];

        // Satuan kolom.
        $satuan = [];
        foreach ($skemaTabel['kolom'] ?? [] as $k) {
            $satuan[$k['key']] = $k['satuan'] ?? null;
        }
        foreach ($kolomTerpetakan as $km) {
            $dalam = self::satuanDiJudul($km['header']);
            $harap = $km['key'] !== null ? ($satuan[$km['key']] ?? null) : null;
            if ($dalam !== null && $harap !== null && self::normSatuan($dalam) !== self::normSatuan($harap)) {
                $peringatan[] = 'satuan_beda:'.$km['key'];
            }
        }

        // Urutan titik ukur tercetak (unik, urutan kemunculan).
        $titik = [];
        foreach ($sel as $s) {
            if ($s['titik_ukur'] !== null && ! in_array($s['titik_ukur'], $titik, true)) {
                $titik[] = $s['titik_ukur'];
            }
        }
        if (count($titik) >= 3) {
            $naik = $titik === self::urut($titik, false);
            $turun = $titik === self::urut($titik, true);
            if (! $naik && ! $turun) {
                $peringatan[] = 'urutan_titik_tidak_monoton';
            }
        }

        // Desimal vs resolusi (hanya kolom `pembacaan`).
        foreach ($sel as $i => $s) {
            if ($s['kolom'] !== 'pembacaan' || $s['nilai'] === null || $s['titik_ukur'] === null || $profil === null) {
                continue;
            }
            $maks = $profil->desimalTitik($s['titik_ukur']);
            if ($maks === null) {
                $res = $profil->resolusiTitik($s['titik_ukur']);
                $maks = $res !== null && $res > 0 ? max(0, (int) round(-log10($res))) : null;
            }
            if ($maks !== null && BuktiNilai::desimal((string) $s['raw_text']) > $maks) {
                self::tandai($sel[$i], 'desimal_melebihi_resolusi');
            }
        }

        // Pencilan antar pengulangan, per (kolom, titik).
        $grup = [];
        foreach ($sel as $i => $s) {
            if ($s['nilai'] !== null && is_float($s['nilai'])) {
                // Tanpa titik angka (grid termokopel): satu kelompok PER BARIS, bukan satu untuk seluruh kolom.
                $baris = $s['titik_ukur'] ?? (isset($s['baris_ke']) ? 'B:'.$s['baris_ke'] : 'T:'.($s['titik_teks'] ?? ''));
                $grup[$s['kolom'].'|'.$baris][] = $i;
            }
        }
        foreach ($grup as $indeks) {
            if (count($indeks) < 3) {
                continue;
            }
            $nilai = array_map(fn (int $i): float => $sel[$i]['nilai'], $indeks);
            $med = self::median($nilai);
            $mad = self::median(array_map(fn (float $v): float => abs($v - $med), $nilai));
            $batas = self::K_PENCILAN * max(1.4826 * $mad, 0.02 * abs($med), 1e-9);
            foreach ($indeks as $i) {
                if (abs($sel[$i]['nilai'] - $med) > $batas) {
                    self::tandai($sel[$i], 'pencilan_pengulangan');
                }
            }
        }

        return $peringatan;
    }

    /** @param  array<string, mixed>  $sel */
    private static function tandai(array &$sel, string $kode): void
    {
        $sel['catatan'][] = $kode;
        $sel['peringatan'][] = $kode;
    }

    /**
     * @param  list<float>  $nilai
     * @return list<float>
     */
    private static function urut(array $nilai, bool $turun): array
    {
        $salin = $nilai;
        $turun ? rsort($salin) : sort($salin);

        return $salin;
    }

    /** @param  list<float>  $v */
    private static function median(array $v): float
    {
        sort($v);
        $n = count($v);

        return $n % 2 === 1 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    private static function satuanDiJudul(string $header): ?string
    {
        return preg_match('/[(\[]\s*([^)\]]+?)\s*[)\]]/u', $header, $m) === 1 ? $m[1] : null;
    }

    private static function normSatuan(string $s): string
    {
        return (string) preg_replace('/[\s.°º]/u', '', mb_strtolower($s));
    }
}
