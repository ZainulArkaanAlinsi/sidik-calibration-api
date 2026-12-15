<?php

namespace App\Services\LembarHitung;

use App\Services\Studio\Hitung\GrafDependensi;
use App\Services\Studio\Hitung\ModelHitung;
use App\Services\Studio\Workbook\TemplatDariInput;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Pengikat Lembar Hitung untuk jenis alat berbasis workbook (tanpa profil PHP):
 * sel mana yang diisi dari sesi dan sel mana yang dibaca sebagai hasil.
 *
 * Micrometer punya pengikat tulisan tangan (`database/data/lembar-hitung/*.json`).
 * Jenis workbook lahir dari master apa pun, jadi pengikatnya DITURUNKAN dari
 * workbook itu sendiri, dengan aturan sempit dan tanpa menebak:
 *
 *  - Masukan = tabel sheet INPUT yang sama dengan lembar kerja turunan
 *    ([TemplatDariInput]): kolom titik + kolom pembacaan, satu baris per titik.
 *    Sel lain di workbook (suhu, resolusi, tanggal, ...) TIDAK diikat dan tetap
 *    bernilai seperti di master.
 *  - Keluaran = tabel hasil di satu sheet selain INPUT/DATABASE/SERTIFIKAT yang
 *    judul kolomnya memuat rata-rata, koreksi, dan U95 (tepat satu kolom tiap
 *    judul, sejajar, satu baris per titik INPUT, berisi rumus). Kolom opsional:
 *    simpangan baku, u gabungan, k, veff.
 *  - Koreksi dan rata-rata wajib bergantung pada sel masukan (graf dependensi).
 *
 * Tidak ketemu atau meragukan = [GagalLembar] dengan alasan yang terbaca; tidak
 * pernah memilih diam-diam. Gagal berarti jenis ini tetap `gum-generik`.
 */
final class PengikatWorkbook
{
    public const FORMAT = 1;

    /** Judul kolom (huruf kecil, spasi dirapikan) → bidang. Urutan = prioritas pesan. */
    private const JUDUL = [
        'rata_rata' => '/^(rata[\s\-]?rata|rerata|average|mean)(\s|\(|$)/u',
        'koreksi' => '/^(koreksi|correction)(\s|\(|$)/u',
        'error' => '/^(error|kesalahan)(\s|\(|$)/u',
        'u95' => '/^(u\s*\(?\s*95|ketidakpastian\s+(diperluas|terentang)|expanded\s+uncertainty)/u',
        'standar_deviasi' => '/^(standar\s+deviasi|std\.?\s*dev|stdev|simpangan\s+baku|standard\s+deviation)/u',
        'uc' => '/^(ketidakpastian\s+gabungan|combined\s+uncertainty)/u',
        'k' => '/^(faktor\s+cakupan|coverage\s+factor)/u',
        'veff' => '/^(v\s*eff|veff|derajat\s+kebebasan)/u',
    ];

    public const WAJIB = ['rata_rata', 'koreksi', 'u95'];

    /** Sel hasil rusak di master (#REF! ...) tetap bagian tabel: titiknya nanti tak terhitung, bukan 0. */
    private const GALAT_EXCEL = ['#NULL!', '#DIV/0!', '#VALUE!', '#REF!', '#NAME?', '#NUM!', '#N/A', '#SPILL!', '#CALC!', '#GETTING_DATA'];

    private const LEMBAR_LUAR = ['DATABASE', 'SERTIFIKAT'];

    private function __construct() {}

    /**
     * @return array{format: int, masukan: array{lembar: string, kolom_titik: string, kolom_pembacaan: list<string>, baris: list<int>},
     *     keluaran: array{lembar: string, baris_awal: int, kolom: array<string, string>}}
     *
     * @throws GagalLembar
     */
    public static function turunkan(ModelHitung $model, GrafDependensi $graf): array
    {
        $masukan = self::masukan($model);
        $keluaran = self::keluaran($model, count($masukan['baris']));

        // Hasil wajib bereaksi pada masukan sesi; kalau tidak, lembar hanya menyalin angka contoh.
        $sel = [];

        foreach ($masukan['baris'] as $b) {
            foreach ([$masukan['kolom_titik'], ...$masukan['kolom_pembacaan']] as $kolom) {
                $sel[] = ModelHitung::kunci($masukan['lembar'], $kolom.$b);
            }
        }

        $kotor = array_fill_keys($graf->kotor($sel), true);

        foreach (['rata_rata', 'koreksi'] as $bidang) {
            $r = $keluaran['baris_awal'];

            if (! isset($kotor[ModelHitung::kunci($keluaran['lembar'], $keluaran['kolom'][$bidang].$r)])) {
                throw new GagalLembar('keluaran_tak_bergantung_masukan', "Kolom {$bidang} ({$keluaran['lembar']}!{$keluaran['kolom'][$bidang]}) tidak dihitung dari sel masukan tabel INPUT, jadi tidak bisa dihitung ulang untuk sesi.");
            }
        }

        return ['format' => self::FORMAT] + compact('masukan', 'keluaran');
    }

    /** Sidik isi pengikat — dibekukan di versi rumus; berubah = versi harus diaktifkan ulang. */
    public static function sidik(array $pengikat): string
    {
        return hash('sha256', (string) json_encode(self::kanonik($pengikat), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Urutan kunci objek dibakukan (daftar tetap berurutan). Kolom JSON MySQL menyusun ulang kunci objek
     * (panjang, lalu abjad) sedangkan SQLite menyimpan teks apa adanya; tanpa ini sidik yang dibekukan saat
     * aktivasi tidak sama dengan sidik pengikat yang dibaca ulang dari `formula_versions` di MySQL.
     *
     * @param  array<array-key, mixed>  $nilai
     * @return array<array-key, mixed>
     */
    private static function kanonik(array $nilai): array
    {
        foreach ($nilai as $k => $v) {
            if (is_array($v)) {
                $nilai[$k] = self::kanonik($v);
            }
        }

        if (! array_is_list($nilai)) {
            ksort($nilai, SORT_STRING);
        }

        return $nilai;
    }

    /** @return array{lembar: string, kolom_titik: string, kolom_pembacaan: list<string>, baris: list<int>} */
    private static function masukan(ModelHitung $model): array
    {
        foreach ($model->lembar as $l) {
            if (! TemplatDariInput::cocokNamaLembar((string) $l['judul'])) {
                continue;
            }

            $kanonik = [];

            foreach ($l['sel'] as $alamat => $s) {
                [$kolom, $baris] = Coordinate::coordinateFromString((string) $alamat);
                $dasar = ['b' => (int) $baris, 'k' => Coordinate::columnIndexFromString($kolom), 'r' => null];

                if ($s[0] === DataType::TYPE_NUMERIC && is_numeric($s[1])) {
                    $kanonik[] = $dasar + ['t' => 'n', 'n' => (float) $s[1]];
                } elseif ($s[0] === DataType::TYPE_STRING && is_string($s[1])) {
                    $kanonik[] = $dasar + ['t' => 's', 's' => $s[1]];
                }
            }

            $turunan = TemplatDariInput::turunkan($kanonik);

            if ($turunan === null) {
                break;
            }

            return [
                'lembar' => (string) $l['judul'],
                'kolom_titik' => $turunan['kolom_titik'],
                'kolom_pembacaan' => $turunan['kolom_pembacaan'],
                'baris' => $turunan['baris_titik'],
            ];
        }

        throw new GagalLembar('masukan_tidak_ditemukan', 'Sheet INPUT tidak punya tabel titik + pembacaan yang bisa dikenali (kolom titik dan minimal satu kolom pembacaan, tiga baris atau lebih).');
    }

    /** @return array{lembar: string, baris_awal: int, kolom: array<string, string>} */
    private static function keluaran(ModelHitung $model, int $jumlahTitik): array
    {
        $layak = [];

        foreach ($model->lembar as $l) {
            $judul = (string) $l['judul'];

            if (TemplatDariInput::cocokNamaLembar($judul) || self::lembarLuar($judul)) {
                continue;
            }

            $kandidat = [];

            foreach ($l['sel'] as $alamat => $s) {
                if ($s[0] !== DataType::TYPE_STRING || ! is_string($s[1])) {
                    continue;
                }

                $teks = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($s[1])));

                foreach (self::JUDUL as $bidang => $pola) {
                    if (preg_match($pola, $teks) === 1) {
                        $kandidat[$bidang][] = (string) $alamat;
                    }
                }
            }

            if (array_diff(self::WAJIB, array_keys($kandidat)) !== []) {
                continue;
            }

            $layak[$judul] = [$l, $kandidat];
        }

        if ($layak === []) {
            throw new GagalLembar('keluaran_tidak_ditemukan', 'Tidak ada sheet hasil yang memuat judul kolom rata-rata, koreksi, dan U95.');
        }

        if (count($layak) > 1) {
            throw new GagalLembar('keluaran_ganda', 'Lebih dari satu sheet memuat judul rata-rata, koreksi, dan U95 ('.implode(', ', array_keys($layak)).'); pengikat tidak memilih diam-diam.');
        }

        [$l, $kandidat] = reset($layak);
        $judul = (string) key($layak);
        $kolom = [];
        $awal = null;

        foreach (array_keys(self::JUDUL) as $bidang) {
            $wajib = in_array($bidang, self::WAJIB, true);
            $ada = $kandidat[$bidang] ?? [];

            if (count($ada) !== 1) {
                if ($wajib) {
                    throw new GagalLembar('keluaran_ambigu', "Judul kolom {$bidang} muncul ".count($ada)." kali di sheet {$judul}; harus tepat satu.");
                }

                continue;
            }

            [$huruf, $baris] = Coordinate::coordinateFromString($ada[0]);
            $mulai = self::barisAwalData($l['sel'], $huruf, (int) $baris, $jumlahTitik);

            if ($mulai === null) {
                if ($wajib) {
                    throw new GagalLembar('keluaran_tidak_lengkap', "Kolom {$bidang} ({$judul}!{$huruf}) tidak punya {$jumlahTitik} baris angka berumus tepat di bawah judulnya.");
                }

                continue;
            }

            if ($awal !== null && $awal !== $mulai) {
                if ($wajib) {
                    throw new GagalLembar('keluaran_tak_sejajar', "Kolom hasil di {$judul} mulai di baris berbeda ({$awal} dan {$mulai}).");
                }

                continue;
            }

            $awal = $mulai;
            $kolom[$bidang] = $huruf;
        }

        return ['lembar' => $judul, 'baris_awal' => (int) $awal, 'kolom' => $kolom];
    }

    /**
     * Baris pertama data: dalam tiga baris di bawah judul, lalu `$jumlah` baris
     * BERURUTAN yang semuanya rumus ber-cache angka (atau galat Excel).
     *
     * @param  array<string, array<int, mixed>>  $sel
     */
    private static function barisAwalData(array $sel, string $huruf, int $barisJudul, int $jumlah): ?int
    {
        for ($mulai = $barisJudul + 1; $mulai <= $barisJudul + 3; $mulai++) {
            $utuh = true;

            for ($i = 0; $i < $jumlah; $i++) {
                $s = $sel[$huruf.($mulai + $i)] ?? null;

                if ($s === null || $s[0] !== DataType::TYPE_FORMULA || ! (is_int($s[2]) || is_float($s[2]) || (is_string($s[2]) && in_array($s[2], self::GALAT_EXCEL, true)))) {
                    $utuh = false;

                    break;
                }
            }

            if ($utuh) {
                return $mulai;
            }
        }

        return null;
    }

    private static function lembarLuar(string $judul): bool
    {
        $norma = strtoupper(trim((string) preg_replace('/[\s_\-]+/', ' ', $judul)));

        foreach (self::LEMBAR_LUAR as $awalan) {
            if ($norma === $awalan || str_starts_with($norma, $awalan.' ')) {
                return true;
            }
        }

        return false;
    }
}
