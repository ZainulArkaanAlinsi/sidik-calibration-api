<?php

namespace App\Support;

/**
 * Tampilan angka seperti number format sel Excel — HANYA dipakai sertifikat
 * jenis workbook (keputusan pemilik: sertifikat = sheet SERTIFIKAT master
 * persis, termasuk format angka sel). Profil lain tetap memakai kode `0.00`
 * dan [Angka]; kode di sini selalu berawalan [AWALAN] (`xl:`).
 *
 * Yang didukung: `General`; `0`, `0.00`, `#.00`, `0.##`, `#,##0.00`; ilmiah
 * `0.00E+00` / `0.0E-00`; persen `0.0%`; literal berkutip / `\x` / `$ - + ( )`;
 * `[Red]`, `[Color n]`, `[$€-407]`; padding `_x` dan `*x` (diabaikan); bagian
 * `positif;negatif;nol`. Selain itu ([>100], tanggal, `?`, `@`, skala koma
 * `0,`, pecahan) = TIDAK didukung → [dukung] mengembalikan false dan pemanggil
 * jatuh ke aturan bawaan sambil mencatatnya.
 *
 * Keluaran bunyi [Angka] (koma desimal). Pemisah ribuan diberi penanda
 * [RIBUAN] yang diganti [TataLetakSertifikat::angka] sesuai pemisah desimal
 * tata letak (`.` → `,` gaya US; `,` → `.`), supaya [Angka::keTitik] tidak
 * membuangnya. Pembulatan = tampilan Excel (15 angka penting, lalu setengah
 * menjauhi nol; sama dengan [Angka::tampilanExcel]).
 *
 * General meniru Excel kolom lebar: maks 11 karakter angka (tanda tidak
 * dihitung), notasi E bila bilangan bulat > 11 digit atau |x| < 1e-4, mantisa
 * E selebar sisa 11 karakter. Tidak ada Excel di mesin ini — aturan itu dari
 * perilaku Excel yang didokumentasikan, bukan hasil uji berdampingan.
 */
final class FormatAngkaExcel
{
    public const AWALAN = 'xl:';

    public const RIBUAN = "\u{E000}";

    /** Titik desimal yang tak diapit angka (`5.` dari `0.##`, `.50` dari `#.00`): lolos dari [Angka::keTitik]. */
    public const DESIMAL = "\u{E001}";

    /** @var array<string, array<string, mixed>|false> */
    private static array $cache = [];

    /** Bisakah kode format Excel ini dicetak? */
    public static function dukung(string $f): bool
    {
        return self::urai($f) !== false;
    }

    /** Jumlah desimal tetap format ini (null = General/ilmiah/persen/tak tetap) — untuk sel Excel numerik. */
    public static function desimal(string $f): ?int
    {
        $u = self::urai($f);

        if ($u === false || $u['general'] || $u['bagian'][0] === null) {
            return null;
        }

        $b = $u['bagian'][0];

        return $b['ilmiah'] || $b['persen'] > 0 ? null : $b['desimalMaks'];
    }

    public static function tampil(float $nilai, string $f, string $kosong = '—'): string
    {
        $u = self::urai($f);

        if ($u === false) {
            throw new \InvalidArgumentException("Format angka Excel `{$f}` tidak didukung.");
        }

        if (! is_finite($nilai)) {
            return $kosong;
        }

        if ($u['general']) {
            return ($nilai < 0 ? '-' : '').self::general(abs($nilai));
        }

        $n = count($u['bagian']);
        $indeks = match (true) {
            $nilai > 0 => 0,
            $nilai < 0 => $n >= 2 ? 1 : 0,
            default => $n >= 3 ? 2 : 0,
        };
        $bagian = $u['bagian'][$indeks];

        if ($bagian === null) {
            return ''; // bagian kosong = sel disembunyikan
        }

        // Satu bagian: tanda minus otomatis di depan; dua+ bagian: bagian negatif
        // menanggung tandanya sendiri (`(0.00)`, `-0.00`).
        $minus = $nilai < 0 && $n === 1 ? '-' : '';

        return $minus.$bagian['awal'].self::isi($bagian, abs($nilai)).$bagian['akhir'];
    }

    // ---- penguraian -----------------------------------------------------

    /** @return array{general: bool, bagian: list<array<string, mixed>|null>}|false */
    private static function urai(string $f): array|false
    {
        if (array_key_exists($f, self::$cache)) {
            return self::$cache[$f];
        }

        return self::$cache[$f] = self::uraiBaru($f);
    }

    /** @return array{general: bool, bagian: list<array<string, mixed>|null>}|false */
    private static function uraiBaru(string $f): array|false
    {
        $f = trim($f);

        if ($f === '' || strcasecmp($f, 'General') === 0) {
            return ['general' => true, 'bagian' => []];
        }

        $bagian = [];

        foreach (self::pisahBagian($f) as $teks) {
            if ($teks === '') {
                $bagian[] = null;

                continue;
            }

            $b = self::uraiBagian($teks);

            if ($b === false) {
                return false;
            }

            $bagian[] = $b;
        }

        if ($bagian === [] || count($bagian) > 4) {
            return false;
        }

        return ['general' => false, 'bagian' => array_slice($bagian, 0, 3)];
    }

    /** @return list<string> */
    private static function pisahBagian(string $f): array
    {
        $hasil = [''];
        $dalamKutip = false;
        $panjang = strlen($f);

        for ($i = 0; $i < $panjang; $i++) {
            $c = $f[$i];

            if ($c === '\\' && ! $dalamKutip && $i + 1 < $panjang) {
                $hasil[count($hasil) - 1] .= $c.$f[++$i];

                continue;
            }

            if ($c === '"') {
                $dalamKutip = ! $dalamKutip;
            }

            if ($c === ';' && ! $dalamKutip) {
                $hasil[] = '';

                continue;
            }

            $hasil[count($hasil) - 1] .= $c;
        }

        return $hasil;
    }

    /** @return array<string, mixed>|false */
    private static function uraiBagian(string $s): array|false
    {
        $awal = '';
        $akhir = '';
        $pola = '';
        $ilmiah = null;
        $persen = 0;
        $fase = 0; // 0 sebelum pola, 1 dalam pola, 2 sesudah pola
        $panjang = strlen($s);

        $literal = static function (string $t) use (&$awal, &$akhir, &$fase): void {
            if ($fase === 0) {
                $awal .= $t;
            } else {
                $fase = 2;
                $akhir .= $t;
            }
        };

        for ($i = 0; $i < $panjang; $i++) {
            $c = $s[$i];

            if ($c === '"') {
                $tutup = strpos($s, '"', $i + 1);

                if ($tutup === false) {
                    return false;
                }

                $literal(substr($s, $i + 1, $tutup - $i - 1));
                $i = $tutup;
            } elseif ($c === '\\') {
                if ($i + 1 >= $panjang) {
                    return false;
                }

                $literal($s[++$i]);
            } elseif ($c === '_' || $c === '*') {
                $i++; // padding / pengisi: diabaikan
            } elseif ($c === '[') {
                $tutup = strpos($s, ']', $i);

                if ($tutup === false) {
                    return false;
                }

                $isi = substr($s, $i + 1, $tutup - $i - 1);
                $i = $tutup;

                if (preg_match('/^(black|blue|cyan|green|magenta|red|white|yellow|color\s*\d+)$/i', $isi) === 1) {
                    continue;
                }

                if (preg_match('/^\$([^-\]]*)(-[0-9A-Fa-f]+)?$/', $isi, $m) === 1) {
                    $literal($m[1]);

                    continue;
                }

                return false; // kondisi [>100] dst.
            } elseif (strpos('#0.,', $c) !== false) {
                if ($fase === 2) {
                    return false;
                }

                $fase = 1;
                $pola .= $c;
            } elseif (($c === 'E' || $c === 'e') && $fase === 1 && preg_match('/\G([+-])(0+)/', $s, $m, 0, $i + 1) === 1) {
                $ilmiah = ['tanda' => $m[1], 'min' => strlen($m[2])];
                $i += strlen($m[0]);
                $fase = 2;
            } elseif ($c === '%') {
                $persen++;
                $literal('%');
            } elseif (strpos(' $-+()/:!^&\'~{}<>=', $c) !== false || ord($c) >= 0x80) {
                $literal($c);
            } else {
                return false; // huruf lain (tanggal, @, ?, …)
            }
        }

        if ($pola === '' && $ilmiah === null && $persen === 0) {
            // Bagian berisi literal saja (`"nol"`): tampil teksnya apa adanya.
            return ['awal' => $awal, 'akhir' => $akhir, 'persen' => 0, 'ilmiah' => false, 'literal' => true,
                'ribuan' => false, 'bulatMin' => 0, 'desimalMin' => 0, 'desimalMaks' => 0, 'titik' => false];
        }

        if ($pola === '' || preg_match('/^[#0,]*(\.[#0]*)?$/', $pola) !== 1) {
            return false;
        }

        [$bulat, $pecah] = array_pad(explode('.', $pola, 2), 2, '');

        if (str_ends_with($bulat, ',') && $pecah === '' && ! str_contains($pola, '.')) {
            return false; // skala ribuan `0,`
        }

        $ribuan = str_contains($bulat, ',');
        $bulat = str_replace(',', '', $bulat);

        if (preg_match('/^#*0*$/', $bulat) !== 1 || preg_match('/^0*#*$/', $pecah) !== 1) {
            return false;
        }

        if ($ilmiah !== null && ! in_array($bulat, ['0'], true)) {
            return false; // ilmiah teknik (`##0.0E+0`) tidak ditiru
        }

        return [
            'awal' => $awal, 'akhir' => $akhir, 'persen' => $persen, 'ilmiah' => $ilmiah !== null ? $ilmiah : false,
            'ribuan' => $ribuan, 'literal' => false, 'bulatMin' => substr_count($bulat, '0'),
            'desimalMin' => substr_count($pecah, '0'), 'desimalMaks' => strlen($pecah),
            'titik' => str_contains($pola, '.'),
        ];
    }

    // ---- angka ----------------------------------------------------------

    /**
     * 15 angka penting & posisi titik: nilai = 0,DIGIT × 10^posisi.
     *
     * @return array{0: string, 1: int}
     */
    private static function digit(float $mutlak): array
    {
        if ($mutlak == 0.0) {
            return [str_repeat('0', 15), 1];
        }

        [$mantisa, $eksponen] = explode('e', sprintf('%.14e', $mutlak));

        return [str_replace('.', '', $mantisa), (int) $eksponen + 1];
    }

    /** Bilangan bulat (string) hasil membulatkan `0,DIGIT` ke `$simpan` digit pertama, setengah menjauhi nol. */
    private static function potong(string $digit, int $simpan): string
    {
        if ($simpan < 0) {
            return '0';
        }

        $digit = str_pad($digit, $simpan + 1, '0');
        $kepala = substr($digit, 0, $simpan);

        if ((int) $digit[$simpan] >= 5) {
            $i = $simpan - 1;

            while ($i >= 0 && $kepala[$i] === '9') {
                $kepala[$i] = '0';
                $i--;
            }

            $kepala = $i < 0 ? '1'.$kepala : substr_replace($kepala, (string) ((int) $kepala[$i] + 1), $i, 1);
        }

        return $kepala === '' ? '0' : $kepala;
    }

    /** @param  array<string, mixed>  $b */
    private static function isi(array $b, float $mutlak): string
    {
        if ($b['literal']) {
            return '';
        }

        [$digit, $posisi] = self::digit($mutlak);
        $posisi += $mutlak == 0.0 ? 0 : 2 * $b['persen'];

        if ($b['ilmiah'] !== false) {
            return self::ilmiah($b, $digit, $posisi, $mutlak == 0.0);
        }

        $n = self::potong($digit, $posisi + $b['desimalMaks']);
        $n = str_pad($n, $b['desimalMaks'] + 1, '0', STR_PAD_LEFT);
        $bulat = $b['desimalMaks'] > 0 ? substr($n, 0, -$b['desimalMaks']) : $n;
        $pecah = $b['desimalMaks'] > 0 ? substr($n, -$b['desimalMaks']) : '';

        $bulat = ltrim($bulat, '0');
        $bulat = str_pad($bulat, $b['bulatMin'], '0', STR_PAD_LEFT);

        // `0.##`: desimal opsional dibuang dari belakang sampai minimal.
        while (strlen($pecah) > $b['desimalMin'] && str_ends_with($pecah, '0')) {
            $pecah = substr($pecah, 0, -1);
        }

        if ($b['ribuan'] && strlen($bulat) > 3) {
            $kelompok = '';

            foreach (str_split($bulat) as $i => $d) {
                $kelompok .= ($i > 0 && (strlen($bulat) - $i) % 3 === 0 ? self::RIBUAN : '').$d;
            }

            $bulat = $kelompok;
        }

        return $bulat.($b['titik'] ? ($bulat === '' || $pecah === '' ? self::DESIMAL : ',') : '').$pecah;
    }

    /** @param  array<string, mixed>  $b */
    private static function ilmiah(array $b, string $digit, int $posisi, bool $nol): string
    {
        $sig = 1 + $b['desimalMaks'];
        $eksp = $nol ? 0 : $posisi - 1;
        $n = $nol ? str_repeat('0', $sig) : self::potong($digit, $sig);

        if (strlen($n) > $sig) { // 9,99 → 10,0
            $n = substr($n, 0, $sig);
            $eksp++;
        }

        $pecah = substr($n, 1);

        while (strlen($pecah) > $b['desimalMin'] && str_ends_with($pecah, '0')) {
            $pecah = substr($pecah, 0, -1);
        }

        $tanda = $eksp < 0 ? '-' : ($b['ilmiah']['tanda'] === '+' ? '+' : '');

        return $n[0].($b['titik'] ? ($pecah === '' ? self::DESIMAL : ',') : '').$pecah.'E'.$tanda
            .str_pad((string) abs($eksp), $b['ilmiah']['min'], '0', STR_PAD_LEFT);
    }

    private static function general(float $mutlak): string
    {
        if ($mutlak == 0.0) {
            return '0';
        }

        [$digit, $posisi] = self::digit($mutlak);
        $panjangBulat = max(1, $posisi);

        if ($posisi - 1 >= -4 && $panjangBulat <= 11) {
            $desimal = max(0, 10 - $panjangBulat);
            $n = str_pad(self::potong($digit, $posisi + $desimal), $desimal + 1, '0', STR_PAD_LEFT);
            $bulat = $desimal > 0 ? substr($n, 0, -$desimal) : $n;
            $pecah = $desimal > 0 ? rtrim(substr($n, -$desimal), '0') : '';

            if (strlen(ltrim($bulat, '0')) <= 11) {
                return ($bulat === '' ? '0' : $bulat).($pecah !== '' ? ',' : '').$pecah;
            }
        }

        // Notasi E: mantisa selebar sisa 11 karakter (E±nn = 4, tiga digit = 5).
        $eksp = $posisi - 1;
        $n = self::potong($digit, 6);

        if (strlen($n) > 6) {
            $n = substr($n, 0, 6);
            $eksp++;
        }

        $lebarEksp = abs($eksp) >= 100 ? 3 : 2;
        $sig = $lebarEksp === 3 ? 5 : 6;

        if ($sig < 6) {
            $n = self::potong($digit, $sig);

            if (strlen($n) > $sig) {
                $n = substr($n, 0, $sig);
                $eksp++;
            }
        }

        $pecah = rtrim(substr($n, 1), '0');

        return $n[0].($pecah !== '' ? ',' : '').$pecah.'E'.($eksp < 0 ? '-' : '+')
            .str_pad((string) abs($eksp), 2, '0', STR_PAD_LEFT);
    }
}
