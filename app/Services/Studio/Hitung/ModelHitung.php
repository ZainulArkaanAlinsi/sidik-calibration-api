<?php

namespace App\Services\Studio\Hitung;

use PhpOffice\PhpSpreadsheet\Calculation\Information\ExcelError;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\DefinedName;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Bentuk ringkas workbook untuk mesin hitung (Studio tahap C): nilai, rumus,
 * nilai cache Excel, atribut rumus larik, status lembar, nama terdefinisi,
 * dan kalender tanggal — TANPA gaya. Hanya larik PHP skalar, jadi aman
 * di-`unserialize` dengan `allowed_classes => false` dan tidak terikat versi
 * kelas PhpSpreadsheet.
 *
 * Dibangun sekali per sha256 berkas asli (`SumberModelHitung`, saat impor atau
 * saat cache kosong), lalu tiap request `/hitung` membangun Spreadsheet ramping
 * baru darinya (`keSpreadsheet()`, ~0,5 s untuk 34 rb sel) — edit request tidak
 * pernah menyentuh model tersimpan.
 *
 * Sel: `[tipe, nilai, cache, atribut, evaluasi]` dengan `tipe` DataType
 * PhpSpreadsheet (`n`, `s`, `b`, `e`, `f`), `nilai` rumus (dengan `=`) untuk
 * `f`, `cache` nilai terakhir yang dihitung Excel (`f` saja), `atribut` hanya
 * rumus larik (`['t' => 'array', 'ref' => …]`), `evaluasi` rumus yang
 * dievaluasi bila beda dari `nilai` (`PenulisUlangPangkat`), selain itu null.
 */
final class ModelHitung
{
    /**
     * Naikkan bila bentuk larik berubah — cache lama otomatis tidak terpakai.
     * 2 (14 Okt 2026): elemen ke-5 sel = rumus evaluasi (`^` → SIDIK.PANGKAT).
     * Penulisan ulang rumus (`^`, `-` ber-ABS, `< <= > >=`) dilakukan SAAT evaluasi (`keSpreadsheet`), bukan
     * dari elemen ke-5 cache, supaya aturan baru berlaku tanpa menaikkan VERSI (cache model workbook bersandi
     * tidak bisa dibangun ulang tanpa sandi — Render tanpa shell).
     */
    public const VERSI = 2;

    /**
     * Revisi ATURAN bangun cache (bukan bentuk larik, jadi VERSI tidak naik): cache lama tetap terbaca,
     * tapi yang `rev`-nya lebih kecil dianggap usang dan dibangun ulang `studio:siapkan-hitung --hanya-usang`.
     * 1 (PR #396): cache tautan luar (`luar`). Naikkan bila aturan bangun berubah lagi; JANGAN naikkan VERSI
     * (cache workbook bersandi pemilik tidak bisa dibangun ulang tanpa sandi — Render tanpa shell).
     */
    public const REVISI_BANGUN = 1;

    /**
     * @param  list<array{judul: string, status: string, sel: array<string, array{0: string, 1: mixed, 2: mixed, 3: array<string, string>|null}>}>  $lembar
     * @param  list<array{nama: string, lembar: string|null, nilai: string, lokal: bool, cakupan: string|null}>  $nama
     * @param  array{peta?: array<string, string>, sel?: array<string, array<string, array{0: string, 1: mixed}>>}  $luar
     *                                                                                                                     Cache tautan workbook luar (`xl/externalLinks`): `peta` "N|NAMA LEMBAR" → judul lembar
     *                                                                                                                     tersembunyi, `sel` judul → alamat → [tipe, nilai]. Excel yang tidak memperbarui tautan
     *                                                                                                                     memakai nilai tersimpan ini; `keSpreadsheet` memasangnya sebagai lembar `_LUAR…`.
     */
    public function __construct(
        public readonly array $lembar,
        public readonly array $nama,
        public readonly string $kalender,
        public readonly array $luar = [],
    ) {}

    /**
     * Cache tautan luar dari paket OOXML polos (`$zip`). Rujukan `[N]` di rumus/nama = urutan
     * `<externalReference>` di workbook.xml (1-based), bukan nomor berkas.
     *
     * @return array{peta: array<string, string>, sel: array<string, array<string, array{0: string, 1: mixed}>>, nama?: array<string, string>}
     */
    /**
     * Pemisah desimal yang dipakai Excel saat master terakhir dihitung (angka disambung ke teks mengikuti
     * lokal mesin itu). Bukti: cache teks rumus penyambung (`&`/CONCAT) tanpa angka literal di rumusnya.
     * Seri/tidak ada bukti → koma (lokal Indonesia).
     */
    public function pemisahDesimal(): string
    {
        $titik = 0;
        $koma = 0;

        foreach ($this->lembar as $l) {
            foreach ($l['sel'] as $s) {
                if ($s[0] !== DataType::TYPE_FORMULA || ! is_string($s[2] ?? null)) {
                    continue;
                }

                if (! str_contains($s[1], '&') && ! str_contains(strtoupper($s[1]), 'CONCAT')) {
                    continue;
                }

                if (preg_match('/\d[.,]\d/', $s[1]) === 1) {
                    continue;
                }

                $titik += preg_match('/\d\.\d/', $s[2]) === 1 ? 1 : 0;
                $koma += preg_match('/\d,\d/', $s[2]) === 1 ? 1 : 0;
            }
        }

        return $titik > $koma ? '.' : ',';
    }

    public static function luarDariZip(string $zip): array
    {
        $hasil = ['peta' => [], 'sel' => []];
        $za = new \ZipArchive;

        if ($za->open($zip) !== true) {
            return $hasil;
        }

        try {
            $wb = $za->getFromName('xl/workbook.xml');
            $rels = $za->getFromName('xl/_rels/workbook.xml.rels');

            if (! is_string($wb) || ! is_string($rels) || ! str_contains($wb, 'externalReference')) {
                return $hasil;
            }

            $target = [];

            if (preg_match_all('/<Relationship\b[^>]*>/', $rels, $m) > 0) {
                foreach ($m[0] as $tag) {
                    if (preg_match('/\bId="([^"]+)"/', $tag, $a) === 1 && preg_match('/\bTarget="([^"]+)"/', $tag, $b) === 1) {
                        $target[$a[1]] = $b[1];
                    }
                }
            }

            // Nama global yang menunjuk tautan luar: reader PhpSpreadsheet menggantinya `#REF!` — teks aslinya dipulihkan.
            if (preg_match_all('/<definedName\b([^>]*)>([^<]*)<\/definedName>/', $wb, $dn, PREG_SET_ORDER) > 0) {
                foreach ($dn as $d) {
                    if (! str_contains($d[1], 'localSheetId') && preg_match('/\[\d+\]/', $d[2]) === 1 && preg_match('/\bname="([^"]+)"/', $d[1], $nm) === 1) {
                        $hasil['nama'][mb_strtoupper(html_entity_decode($nm[1]))] = html_entity_decode($d[2], ENT_QUOTES | ENT_XML1);
                    }
                }
            }

            preg_match_all('/<externalReference\b[^>]*r:id="([^"]+)"/', $wb, $refs);

            foreach ($refs[1] as $i => $rid) {
                $n = $i + 1;
                $t = isset($target[$rid]) ? str_replace('\\', '/', $target[$rid]) : null;
                $jalur = $t === null ? null : (str_starts_with($t, '/') ? ltrim($t, '/') : 'xl/'.$t);
                $xml = $jalur !== null ? $za->getFromName($jalur) : false;

                if (! is_string($xml)) {
                    continue;
                }

                $doc = @simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);

                if ($doc === false || ! isset($doc->externalBook)) {
                    continue;
                }

                $nama = [];

                foreach ($doc->externalBook->sheetNames->sheetName ?? [] as $sn) {
                    $nama[] = (string) $sn['val'];
                }

                foreach ($nama as $idx => $namaLembar) {
                    $judul = '_LUAR'.$n.'_'.$idx;
                    $hasil['peta'][$n.'|'.mb_strtoupper($namaLembar)] = $judul;
                    $hasil['sel'][$judul] = [];
                }

                foreach ($doc->externalBook->sheetDataSet->sheetData ?? [] as $sd) {
                    $judul = '_LUAR'.$n.'_'.(int) $sd['sheetId'];

                    // Lembar luar yang gagal diperbarui dan tak punya cache sel (refreshError): Excel menampilkan #REF!.
                    if ((string) $sd['refreshError'] === '1' && ! isset($sd->row)) {
                        $kunciPeta = array_search($judul, $hasil['peta'], true);

                        if ($kunciPeta !== false) {
                            $hasil['peta'][$kunciPeta] = '#REF!';
                        }

                        unset($hasil['sel'][$judul]);

                        continue;
                    }

                    // Gagal diperbarui tapi sebagian sel masih tersimpan: sel tunggal yang TIDAK tersimpan = #REF! (bukan kosong/0).
                    if ((string) $sd['refreshError'] === '1') {
                        $hasil['gagal'][$judul] = true;
                    }

                    foreach ($sd->row ?? [] as $row) {
                        foreach ($row->cell ?? [] as $c) {
                            $t = (string) $c['t'];
                            $v = (string) $c->v;
                            $hasil['sel'][$judul][(string) $c['r']] = match (true) {
                                $t === 'str' => [DataType::TYPE_STRING, $v],
                                $t === 'b' => [DataType::TYPE_BOOL, $v === '1'],
                                $t === 'e' => [DataType::TYPE_ERROR, $v],
                                $v === '' => [DataType::TYPE_NULL, null],
                                default => [DataType::TYPE_NUMERIC, (float) $v],
                            };
                        }
                    }
                }
            }
        } finally {
            $za->close();
        }

        return $hasil;
    }

    /** `'[4]LEMBAR'!A1` / `[4]LEMBAR!A1` → `'_LUAR4_i'!A1` (rujukan ke lembar tautan luar yang kita punya cache-nya). */
    public function tulisUlangLuar(string $teks): string
    {
        // Rujukan rusak `Lembar!#REF!` (sel/lembar dihapus): Excel = galat #REF!; parser PhpSpreadsheet gagal total.
        if (str_contains($teks, '!#REF!')) {
            $teks = (string) preg_replace("/(?:'(?:[^']|'')+'|[^\\s,()+\\-*\\/^&=<>'!]+)!#REF!/u", '#REF!', $teks);
        }

        if ($this->luar === [] || ! str_contains($teks, '[')) {
            return $teks;
        }

        $peta = $this->luar['peta'] ?? [];
        $gagal = $this->luar['gagal'] ?? [];
        $isiLuar = $this->luar['sel'] ?? [];

        return (string) preg_replace_callback("/'?\\[(\\d+)\\]((?:[^'!\\]]|'')+)'?!(\\\$?[A-Za-z]{1,3}\\\$?\\d+(?::\\\$?[A-Za-z]{1,3}\\\$?\\d+)?)?/u", static function (array $m) use ($peta, $gagal, $isiLuar): string {
            $judul = $peta[$m[1].'|'.mb_strtoupper(str_replace("''", "'", $m[2]))] ?? null;

            if ($judul === null) {
                return $m[0];
            }

            if ($judul === '#REF!') {
                return '#REF!';
            }

            if (isset($gagal[$judul], $m[3]) && ! str_contains($m[3], ':') && ! isset($isiLuar[$judul][strtoupper(str_replace('$', '', $m[3]))])) {
                return '#REF!';
            }

            return "'".$judul."'!".($m[3] ?? '');
        }, $teks);
    }

    /**
     * @param  array{peta?: array<string, string>, sel?: array<string, array<string, array{0: string, 1: mixed}>>}  $luar
     */
    public static function dariSpreadsheet(Spreadsheet $ss, array $luar = []): self
    {
        $lembar = [];

        foreach ($ss->getAllSheets() as $ws) {
            $sel = [];
            $koleksi = $ws->getCellCollection();

            foreach ($koleksi->getCoordinates() as $alamat) {
                $cell = $koleksi->get($alamat);

                if ($cell === null) {
                    continue;
                }

                $tipe = $cell->getDataType();
                $nilai = self::polos($cell->getValue());

                if ($tipe === DataType::TYPE_FORMULA) {
                    $rumus = (string) $nilai;
                    $atribut = $cell->getFormulaAttributes();
                    $rumus = str_starts_with($rumus, '=') ? $rumus : '='.$rumus;
                    $sel[$alamat] = [
                        DataType::TYPE_FORMULA,
                        $rumus,
                        self::polos($cell->getOldCalculatedValue()),
                        is_array($atribut) && ($atribut['t'] ?? null) === 'array' ? array_map('strval', $atribut) : null,
                        PenulisUlangPangkat::tulisUlang($rumus),
                    ];

                    continue;
                }

                if ($nilai === null || $nilai === '') {
                    continue;
                }

                $sel[$alamat] = [self::tipeKonstan($tipe, $nilai), $nilai, null, null, null];
            }

            $lembar[] = ['judul' => $ws->getTitle(), 'status' => $ws->getSheetState(), 'sel' => $sel];
        }

        $nama = [];

        foreach ($ss->getDefinedNames() as $dn) {
            $nilaiNama = $dn->getValue();

            if (! $dn->getLocalOnly() && $nilaiNama === '#REF!' && isset($luar['nama'][mb_strtoupper($dn->getName())])) {
                $nilaiNama = $luar['nama'][mb_strtoupper($dn->getName())];
            }

            $nama[] = [
                'nama' => $dn->getName(),
                'lembar' => $dn->getWorksheet()?->getTitle(),
                'nilai' => $nilaiNama,
                'lokal' => $dn->getLocalOnly(),
                'cakupan' => $dn->getScope()?->getTitle(),
            ];
        }

        return new self($lembar, $nama, (string) $ss->getExcelCalendar(), ($luar['sel'] ?? []) === [] ? [] : $luar);
    }

    /**
     * Spreadsheet ramping baru untuk satu kali hitung. Nilai cache Excel ikut
     * dipasang (`setCalculatedValue`) — jalur cadangan PhpSpreadsheet untuk
     * rujukan workbook luar memakainya.
     *
     * `$rumusDihitung` (mode sel kotor): rumus yang TIDAK ada di daftar ini
     * dipasang sebagai KONSTAN bernilai cache Excel-nya. Setara dengan mengisi
     * cache kalkulasi, tetapi rujukan ke sel itu jadi baca nilai langsung —
     * tanpa `Cell::getCalculatedValue()` per sel yang dirujuk VLOOKUP/rentang
     * (biaya terbesar hitung kotor di workbook kalibrasi). Rumus tanpa nilai
     * cache tetap rumus. Null = semua rumus tetap rumus (mode penuh).
     *
     * @param  array<string, true>|null  $rumusDihitung  kunci `Judul!A1`
     */
    public function keSpreadsheet(?array $rumusDihitung = null): Spreadsheet
    {
        $ss = new Spreadsheet;
        $ss->removeSheetByIndex(0);
        $ss->setExcelCalendar((int) $this->kalender);
        $peta = [];

        foreach ($this->lembar as $l) {
            $ws = new Worksheet($ss, $l['judul']);
            $ss->addSheet($ws);
            $ws->setSheetState($l['status']);
            $peta[$l['judul']] = $ws;

            foreach ($l['sel'] as $alamat => $s) {
                [$tipe, $nilai, $cache, $atribut] = $s;
                $cell = $ws->getCell((string) $alamat);

                if ($tipe === DataType::TYPE_FORMULA && $rumusDihitung !== null && $cache !== null
                    && ! isset($rumusDihitung[$l['judul'].'!'.$alamat])) {
                    $cell->setValueExplicit($cache, self::tipeKonstan(DataType::TYPE_STRING, $cache, true));

                    continue;
                }

                $cell->setValueExplicit($tipe === DataType::TYPE_FORMULA ? (PenulisUlangPangkat::tulisUlang($this->tulisUlangLuar((string) $nilai)) ?? $this->tulisUlangLuar((string) $nilai)) : $nilai, $tipe);

                if ($tipe === DataType::TYPE_FORMULA) {
                    $cell->setCalculatedValue($cache, false);

                    if ($atribut !== null) {
                        $cell->setFormulaAttributes($atribut);
                    }
                }
            }
        }

        // Cache tautan luar: lembar tersembunyi berisi nilai tersimpan Excel (tautan tidak diperbarui).
        foreach (($this->luar['sel'] ?? []) as $judul => $isi) {
            $ws = new Worksheet($ss, (string) $judul);
            $ss->addSheet($ws);
            $ws->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
            $peta[(string) $judul] = $ws;

            foreach ($isi as $alamat => [$tipe, $nilai]) {
                if ($tipe !== DataType::TYPE_NULL) {
                    $ws->getCell((string) $alamat)->setValueExplicit($nilai, $tipe);
                }
            }
        }

        foreach ($this->nama as $n) {
            $nilaiNama = $this->tulisUlangLuar($n['nilai']);
            $lembarNama = $n['lembar'] !== null ? ($peta[$n['lembar']] ?? null) : null;

            if ($lembarNama === null && preg_match("/^'(_LUAR\\d+_\\d+)'!/", $nilaiNama, $mm) === 1) {
                $lembarNama = $peta[$mm[1]] ?? null;
            }

            $ss->addDefinedName(DefinedName::createInstance(
                $n['nama'],
                $lembarNama,
                $nilaiNama,
                $n['lokal'],
                $n['cakupan'] !== null ? ($peta[$n['cakupan']] ?? null) : null,
            ));
        }

        if ($ss->getSheetCount() > 0) {
            $ss->setActiveSheetIndex(0);
        }

        return $ss;
    }

    /** @return array<string, mixed> */
    public function keLarik(): array
    {
        return ['versi' => self::VERSI, 'rev' => self::REVISI_BANGUN, 'lembar' => $this->lembar, 'nama' => $this->nama, 'kalender' => $this->kalender] + ($this->luar === [] ? [] : ['luar' => $this->luar]);
    }

    /** Larik cache ini dibangun dengan aturan lebih lama dari `REVISI_BANGUN` (tanpa `rev` = sebelum penanda ada)? */
    public static function usang(array $larik): bool
    {
        return (int) ($larik['rev'] ?? 0) < self::REVISI_BANGUN;
    }

    /** @param  array<string, mixed>  $larik */
    public static function dariLarik(array $larik): ?self
    {
        if (($larik['versi'] ?? null) !== self::VERSI || ! is_array($larik['lembar'] ?? null) || ! is_array($larik['nama'] ?? null)) {
            return null;
        }

        return new self($larik['lembar'], $larik['nama'], (string) ($larik['kalender'] ?? '1900'), is_array($larik['luar'] ?? null) ? $larik['luar'] : []);
    }

    /** Kunci sel lintas lembar, sama dengan kunci cache Calculation PhpSpreadsheet. */
    public static function kunci(string $judul, string $alamat): string
    {
        return $judul.'!'.$alamat;
    }

    /** @return array{0: string, 1: string} [judul, alamat] */
    public static function urai(string $kunci): array
    {
        $i = (int) strrpos($kunci, '!');

        return [substr($kunci, 0, $i), substr($kunci, $i + 1)];
    }

    private static function polos(mixed $v): mixed
    {
        return $v instanceof RichText ? $v->getPlainText() : $v;
    }

    private static function tipeKonstan(string $tipe, mixed $nilai, bool $kodeGalatJadiGalat = false): string
    {
        return match (true) {
            is_bool($nilai) => DataType::TYPE_BOOL,
            is_int($nilai), is_float($nilai) => DataType::TYPE_NUMERIC,
            $tipe === DataType::TYPE_ERROR => DataType::TYPE_ERROR,
            // Nilai cache rumus berupa galat (#N/A …) tetap galat saat dijadikan konstan.
            $kodeGalatJadiGalat && is_string($nilai) && in_array($nilai, ExcelError::ERROR_CODES, true) => DataType::TYPE_ERROR,
            default => DataType::TYPE_STRING,
        };
    }
}
