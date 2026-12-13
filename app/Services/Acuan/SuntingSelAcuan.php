<?php

namespace App\Services\Acuan;

use App\Support\JsonKanonik;
use stdClass;

/**
 * Menyunting SATU sel di isi kanonik versi data acuan (Studio Data Acuan,
 * sunting sel dari Studio).
 *
 * Sel dialamatkan persis seperti `SelAcuan` (kode lembar skema, kunci baris
 * konvensi `SelAcuan`, kode kolom skema), jadi suntingan yang dicatat cocok
 * dengan `GET /data-acuan/versi/{v}/sel/{lembar}/{kunci}/{kolom}/riwayat`.
 * Letak sel di pohon JSON dicari dengan aturan jalur yang SAMA dengan
 * `SelAcuan::baris()` (jalur `/`, `*` = tiap elemen, awalan induk `:`).
 *
 * Yang dijaga:
 *  - isi dibaca sebagai pohon `stdClass` (objek tetap objek, `{}` tetap `{}`);
 *    isi yang tidak stabil terhadap kanonikalisasi ditolak, bukan diam-diam
 *    dinormalkan;
 *  - baris harus SUDAH ada (tidak menambah baris/kolom: itu struktur, lapis 2/3);
 *    sel bolong di kolom opsional skema (TIPE_BOLEH_BOLONG) boleh diisi,
 *    dan bukan kolom kunci baris;
 *  - nilai dibuktikan sesuai `tipe` kolom; angka tidak dibulatkan, tipe
 *    int/float sel dipertahankan bila nilainya sama persis;
 *  - SESUDAH menulis, seluruh sel semua lembar dibaca ulang lewat `SelAcuan`:
 *    hanya sel sasaran yang boleh berbeda, dan nilainya harus persis nilai
 *    baru. Selain itu → ditolak, tidak ada yang ditulis.
 */
final class SuntingSelAcuan
{
    /** Tipe kolom yang boleh kosong di isi, jadi sel bolongnya boleh diisi lewat Studio. */
    private const TIPE_BOLEH_BOLONG = ['desimal_opsional', 'desimal_kosong', 'teks_kosong'];

    public function __construct(private readonly SelAcuan $sel) {}

    /**
     * @param  array{skema_versi: int, lembar: list<array<string, mixed>>}  $skema
     * @param  mixed  $nilai  hasil json_decode (int|float|string|bool|null)
     * @param  string|null  $literal  teks literal angka dari badan JSON (untuk menolak kehilangan presisi); null bila bukan angka
     * @return array{isi: string, lama: mixed, baru: mixed, kunci: string}
     *
     * @throws AlurVersiAcuanDitolak
     */
    public function terapkan(
        string $isiKanonik,
        array $skema,
        string $lembar,
        ?string $kunci,
        string $kolom,
        mixed $nilai,
        ?string $literal,
        bool $konfirmasiKolom,
    ): array {
        $defLembar = null;

        foreach ($skema['lembar'] as $l) {
            if (($l['kode'] ?? null) === $lembar) {
                $defLembar = $l;
                break;
            }
        }

        if ($defLembar === null) {
            throw new AlurVersiAcuanDitolak('sel_di_luar_skema', "Lembar `{$lembar}` tidak ada di skema paket ini.");
        }

        $defKolom = null;

        foreach ($defLembar['kolom'] ?? [] as $k) {
            if (($k['kode'] ?? null) === $kolom) {
                $defKolom = $k;
                break;
            }
        }

        if ($defKolom === null) {
            throw new AlurVersiAcuanDitolak('sel_di_luar_skema', "Kolom `{$kolom}` tidak ada di lembar `{$lembar}`.");
        }

        if ($kunci === null) {
            if (($defLembar['jenis'] ?? null) !== 'objek') {
                throw new AlurVersiAcuanDitolak('sel_di_luar_skema', "Lembar `{$lembar}` butuh kunci_baris.");
            }

            $kunci = SelAcuan::KUNCI_OBJEK;
        }

        if (($defLembar['kunci'] ?? null) === $kolom) {
            throw new AlurVersiAcuanDitolak('kolom_kunci_tidak_boleh', "Kolom `{$kolom}` adalah kunci baris; mengubahnya mengubah identitas baris (struktur), bukan angka.");
        }

        if (! empty($defKolom['perlu_konfirmasi']) && ! $konfirmasiKolom) {
            throw new AlurVersiAcuanDitolak(
                'konfirmasi_kolom_wajib',
                "Kolom `{$kolom}` belum dipastikan satuan/maknanya oleh lab. Kirim konfirmasi_kolom=true bila memang sudah dikonfirmasi.",
            );
        }

        // Isi harus stabil terhadap kanonikalisasi; kalau tidak, menulis ulang
        // akan ikut menggeser sel lain.
        $pohon = json_decode($isiKanonik, false, 512, JSON_THROW_ON_ERROR);

        if (JsonKanonik::serialisasi($pohon) !== $isiKanonik) {
            throw new AlurVersiAcuanDitolak('isi_tidak_kanonik', 'Isi draf tidak stabil terhadap bentuk kanonik; tidak disunting. Hubungi pengembang.', status: 409);
        }

        // Sel bolong (kolom opsional yang ada di skema, barisnya ada, tapi kuncinya tidak tertulis
        // di isi) boleh DIISI: itu bukan menambah baris/kolom, kolomnya sudah ada di skema
        // (keputusan pemilik 13 Des 2026: data bolong diisi lewat Studio).
        $bolehKosong = in_array((string) ($defKolom['tipe'] ?? ''), self::TIPE_BOLEH_BOLONG, true);
        $sebelum = json_decode($isiKanonik, true, 512, JSON_THROW_ON_ERROR);
        $jalan = $this->cari($pohon, $defLembar, $kunci, $kolom, $bolehKosong);
        $baca = $this->sel->nilai($defLembar, $sebelum, $kunci, $kolom);

        if ($jalan === null || (! $baca['ada'] && ! $bolehKosong)) {
            throw new AlurVersiAcuanDitolak('sel_tidak_ada', "Sel ({$lembar}, {$kunci}, {$kolom}) tidak ada di isi draf ini. Menambah baris/kolom bukan suntingan sel.");
        }

        $lama = $baca['ada'] ? $this->ambil($pohon, $jalan) : null;

        if (! is_scalar($lama) && $lama !== null) {
            throw new AlurVersiAcuanDitolak('sel_bukan_skalar', 'Sel ini berisi daftar/objek; hanya sel nilai tunggal yang bisa disunting.');
        }

        $baru = $this->periksaNilai($defKolom, $nilai, $literal, $lama);

        if ($baru === $lama) {
            throw new AlurVersiAcuanDitolak('nilai_sama', 'Nilai baru sama persis dengan nilai sekarang (termasuk tipe int/float); tidak ada yang diubah.');
        }

        $this->tulis($pohon, $jalan, $baru);

        $isiBaru = JsonKanonik::serialisasi($pohon);
        $sesudah = json_decode($isiBaru, true, 512, JSON_THROW_ON_ERROR);

        $this->buktikanHanyaSatuSel($skema, $sebelum, $sesudah, $lembar, $kunci, $kolom, $baru);

        return ['isi' => $isiBaru, 'lama' => $lama, 'baru' => $baru, 'kunci' => $kunci];
    }

    /**
     * Teks yang disimpan di `paket_acuan_suntingan.nilai_*`: angka dalam bentuk
     * kanonik (`0.5`, `200`, `200.0`), teks apa adanya, bool `true`/`false`.
     */
    public static function teksNilai(mixed $nilai): ?string
    {
        return match (true) {
            $nilai === null => null,
            is_bool($nilai) => $nilai ? 'true' : 'false',
            is_int($nilai), is_float($nilai) => JsonKanonik::serialisasi($nilai),
            default => (string) $nilai,
        };
    }

    // ─── validasi nilai ──────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $defKolom
     */
    private function periksaNilai(array $defKolom, mixed $nilai, ?string $literal, mixed $lama): mixed
    {
        $tipe = (string) ($defKolom['tipe'] ?? '');

        switch ($tipe) {
            case 'desimal':
            case 'desimal_opsional':
                return $this->angka($nilai, $literal, $lama);

            case 'desimal_kosong':
                return $nilai === null ? null : $this->angka($nilai, $literal, $lama);

            case 'bulat':
                if (! is_int($nilai) || ($literal !== null && preg_match('/^-?(0|[1-9][0-9]*)$/', $literal) !== 1)) {
                    throw new AlurVersiAcuanDitolak('nilai_tidak_valid', 'Kolom ini bilangan bulat; kirim angka tanpa pecahan/eksponen.');
                }

                return $nilai;

            case 'teks':
                return $this->teks($nilai, wajibIsi: true);

            case 'teks_kosong':
                return $nilai === null ? null : $this->teks($nilai, wajibIsi: true);

            case 'tanggal':
                $t = $this->teks($nilai, wajibIsi: true);

                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $t) !== 1
                    || ! checkdate((int) substr($t, 5, 2), (int) substr($t, 8, 2), (int) substr($t, 0, 4))) {
                    throw new AlurVersiAcuanDitolak('nilai_tidak_valid', 'Tanggal harus YYYY-MM-DD yang sah.');
                }

                return $t;

            case 'boolean':
                if (! is_bool($nilai)) {
                    throw new AlurVersiAcuanDitolak('nilai_tidak_valid', 'Kolom ini boolean (true/false).');
                }

                return $nilai;

            case 'angka_atau_teks':
                return is_string($nilai) ? $this->teks($nilai, wajibIsi: true) : $this->angka($nilai, $literal, $lama);

            default:
                // daftar_angka, daftar_teks, dan tipe yang belum dikenal: bukan sel tunggal.
                throw new AlurVersiAcuanDitolak('tipe_kolom_belum_didukung', "Kolom bertipe `{$tipe}` belum bisa disunting lewat API ini.");
        }
    }

    private function angka(mixed $nilai, ?string $literal, mixed $lama): int|float
    {
        if (! is_int($nilai) && ! is_float($nilai)) {
            throw new AlurVersiAcuanDitolak('nilai_tidak_valid', 'Nilai harus angka JSON (bukan teks, bool, atau null).');
        }

        if (is_float($nilai) && (is_nan($nilai) || is_infinite($nilai))) {
            throw new AlurVersiAcuanDitolak('nilai_tidak_valid', 'Nilai harus angka terhingga (bukan NaN/INF/di luar jangkauan float).');
        }

        if ($literal === null) {
            throw new AlurVersiAcuanDitolak('nilai_tidak_terbaca', 'Literal angka di badan permintaan tidak terbaca; kirim JSON dengan nilai berupa angka.');
        }

        // Literal harus kembali persis dari nilai yang diterima PHP: menolak
        // pembulatan diam-diam ke float (mis. 0.1234567890123456789) atau int
        // yang meluap ke float.
        if (self::normal($literal) !== self::normal(JsonKanonik::serialisasi($nilai))) {
            throw new AlurVersiAcuanDitolak(
                'presisi_hilang',
                'Angka ini tidak bisa disimpan persis sebagai float64/int64 (digit akan terbulat). Kirim angka dengan digit yang muat, atau sumber angkanya diperiksa.',
                ['literal' => $literal, 'tersimpan' => JsonKanonik::serialisasi($nilai)],
            );
        }

        // Klien JS tidak bisa membedakan 250 dari 250.0. Tipe sel dipertahankan
        // selama nilainya sama persis (int → float aman hanya sampai 2^53).
        if (is_float($lama) && is_int($nilai) && abs($nilai) <= 9007199254740992) {
            return (float) $nilai;
        }

        return $nilai;
    }

    private function teks(mixed $nilai, bool $wajibIsi): string
    {
        if (! is_string($nilai)) {
            throw new AlurVersiAcuanDitolak('nilai_tidak_valid', 'Nilai harus teks.');
        }

        if (($wajibIsi && $nilai === '') || mb_strlen($nilai) > 255 || preg_match('/[\x00-\x1F\x7F]/', $nilai) === 1 || ! mb_check_encoding($nilai, 'UTF-8')) {
            throw new AlurVersiAcuanDitolak('nilai_tidak_valid', 'Teks wajib 1–255 karakter UTF-8 tanpa karakter kontrol.');
        }

        return $nilai;
    }

    /** Bentuk normal literal desimal: `tanda|digit signifikan|posisi titik` (nol → `0`). */
    private static function normal(string $teks): string
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', $teks, $m) !== 1) {
            return 'tidak-dikenal:'.$teks;
        }

        $digit = $m[2].($m[3] ?? '');
        $posisi = strlen($m[2]) + (isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0);
        $depan = strspn($digit, '0');
        $digit = rtrim(substr($digit, $depan), '0');

        if ($digit === '') {
            return '0';
        }

        return $m[1].'|'.$digit.'|'.($posisi - $depan);
    }

    // ─── pencarian sel di pohon (aturan jalur = SelAcuan::simpul/baris) ──────

    /**
     * Jalur kunci dari akar ke sel sasaran, atau null bila tidak ada.
     *
     * @param  array<string, mixed>  $lembar
     * @return list<string|int>|null
     */
    private function cari(mixed $pohon, array $lembar, string $kunci, string $kolom, bool $bolehKosong = false): ?array
    {
        $kunciKolom = $lembar['kunci'] ?? null;
        $kolomSkema = array_map(static fn (array $k): string => (string) $k['kode'], $lembar['kolom'] ?? []);
        $kolomNilai = array_values(array_filter($kolomSkema, static fn (string $k): bool => $k !== $kunciKolom));
        $ditemukan = [];

        foreach ($this->simpul($pohon, (string) $lembar['jalur']) as $awalan => [$jalurSimpul, $node]) {
            switch ($lembar['jenis'] ?? null) {
                case 'objek':
                    if ($this->gabung((string) $awalan, SelAcuan::KUNCI_OBJEK) === $kunci
                        && $node instanceof stdClass && ($bolehKosong || property_exists($node, $kolom))) {
                        $ditemukan[] = [...$jalurSimpul, $kolom];
                    }
                    break;

                case 'baris':
                    foreach ($this->anak($node) as $k => $nilai) {
                        if ($this->gabung((string) $awalan, (string) $k) !== $kunci) {
                            continue;
                        }

                        if ($nilai instanceof stdClass) {
                            if ($bolehKosong || property_exists($nilai, $kolom)) {
                                $ditemukan[] = [...$jalurSimpul, $k, $kolom];
                            }
                        } elseif (count($kolomNilai) === 1 && $kolomNilai[0] === $kolom) {
                            $ditemukan[] = [...$jalurSimpul, $k];
                        }
                    }
                    break;

                case 'daftar':
                    if (! is_array($node) || ! array_is_list($node)) {
                        break;
                    }

                    foreach ($node as $posisi => $obj) {
                        if (! $obj instanceof stdClass) {
                            continue;
                        }

                        $k = $kunciKolom !== null && property_exists($obj, $kunciKolom) && is_scalar($obj->{$kunciKolom})
                            ? (string) $obj->{$kunciKolom}
                            : (string) $posisi;

                        if ($this->gabung((string) $awalan, $k) === $kunci && ($bolehKosong || property_exists($obj, $kolom))) {
                            $ditemukan[] = [...$jalurSimpul, $posisi, $kolom];
                        }
                    }
                    break;
            }
        }

        if (count($ditemukan) > 1) {
            throw new AlurVersiAcuanDitolak('kunci_ambigu', "Kunci baris `{$kunci}` menunjuk lebih dari satu baris di isi ini; tidak disunting.");
        }

        return $ditemukan[0] ?? null;
    }

    /**
     * @return array<string, array{0: list<string|int>, 1: mixed}> awalan => [jalur ke simpul, simpul]
     */
    private function simpul(mixed $pohon, string $jalur): array
    {
        $simpul = ['' => [[], $pohon]];

        if ($jalur === '') {
            return $simpul;
        }

        foreach (explode('/', $jalur) as $segmen) {
            $lanjut = [];

            foreach ($simpul as $awalan => [$jalurNode, $node]) {
                if ($segmen === '*') {
                    foreach ($this->anak($node) as $k => $anak) {
                        $lanjut[$this->gabung((string) $awalan, (string) $k)] = [[...$jalurNode, $k], $anak];
                    }
                } elseif ($node instanceof stdClass && property_exists($node, $segmen)) {
                    $lanjut[(string) $awalan] = [[...$jalurNode, $segmen], $node->{$segmen}];
                } elseif (is_array($node) && ctype_digit($segmen) && array_key_exists((int) $segmen, $node)) {
                    $lanjut[(string) $awalan] = [[...$jalurNode, (int) $segmen], $node[(int) $segmen]];
                }
            }

            $simpul = $lanjut;
        }

        return $simpul;
    }

    /** @return array<array-key, mixed> anak langsung objek/list; skalar → kosong. */
    private function anak(mixed $node): array
    {
        return match (true) {
            $node instanceof stdClass => get_object_vars($node),
            is_array($node) => $node,
            default => [],
        };
    }

    private function gabung(string $awalan, string $kunci): string
    {
        return $awalan === '' ? $kunci : $awalan.SelAcuan::PEMISAH_INDUK.$kunci;
    }

    /** @param  list<string|int>  $jalan */
    private function ambil(mixed $pohon, array $jalan): mixed
    {
        foreach ($jalan as $k) {
            $pohon = $pohon instanceof stdClass ? $pohon->{$k} : $pohon[$k];
        }

        return $pohon;
    }

    /** @param  list<string|int>  $jalan */
    private function tulis(mixed &$pohon, array $jalan, mixed $nilai): void
    {
        if ($jalan === []) {
            $pohon = $nilai;

            return;
        }

        $k = array_shift($jalan);

        if ($pohon instanceof stdClass) {
            $this->tulis($pohon->{$k}, $jalan, $nilai);
        } else {
            $this->tulis($pohon[$k], $jalan, $nilai);
        }
    }

    // ─── bukti sesudah tulis ─────────────────────────────────────────────────

    /**
     * @param  array<string, array<string, mixed>>  $baris
     * @return array<string, array<string, mixed>>
     */
    private function urutBaris(array $baris): array
    {
        foreach ($baris as &$sel) {
            ksort($sel);
        }

        return $baris;
    }

    /**
     * @param  array{lembar: list<array<string, mixed>>}  $skema
     * @param  array<array-key, mixed>  $sebelum
     * @param  array<array-key, mixed>  $sesudah
     */
    private function buktikanHanyaSatuSel(array $skema, array $sebelum, array $sesudah, string $lembar, string $kunci, string $kolom, mixed $baru): void
    {
        foreach ($skema['lembar'] as $l) {
            $harap = $this->sel->baris($l, $sebelum);

            if (($l['kode'] ?? null) === $lembar) {
                $harap[$kunci][$kolom] = $baru;
            }

            // Urutan kunci per baris diabaikan (sel bolong yang baru diisi muncul di posisi
            // skema, bukan di ujung); nilai dan tipe tetap dibandingkan ketat.
            if ($this->urutBaris($harap) !== $this->urutBaris($this->sel->baris($l, $sesudah))) {
                throw new AlurVersiAcuanDitolak('suntingan_tidak_terbukti', 'Hasil tulis berbeda dari yang diharapkan di lembar `'.($l['kode'] ?? '?').'`; tidak ada yang disimpan.', status: 500);
            }
        }
    }
}
