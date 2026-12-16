<?php

namespace App\Services\Studio\Workbook;

use App\Models\WorkbookMasterLembar;
use App\Support\FormatAngkaExcel;
use App\Support\TataLetakSertifikat;

/**
 * Bentuk sertifikat jenis workbook, dibaca dari sheet `SERTIFIKAT` workbook
 * master (keputusan pemilik: sertifikat = sheet SERTIFIKAT master PERSIS —
 * label, urutan kolom, jumlah desimal seperti tampilan Excel, sel rusak apa
 * adanya, tidak dikarang).
 *
 * Yang dibaca HANYA yang tersimpan di workbook (sel kanonik `KanonikWorkbook`):
 * teks label, urutan & judul kolom, number format sel data (`f`), nilai cache
 * sel rusak (`#REF!`). Angka sertifikat tidak diambil dari sini sama sekali;
 * semuanya tetap dari `uncertainty_calculations` yang tersimpan.
 *
 * Hasil `baca()`:
 *  - `status` = `master` bila ada sheet SERTIFIKAT dengan tabel hasil yang
 *    dikenali (judul kolom Standard/UUT/Correction ...), selain itu `generik`
 *    (tata letak bawaan tidak diubah) beserta `alasan`-nya.
 *  - `tata_letak` timpaan siap `TataLetakSertifikat::normalisasi()`.
 *  - `format` kolom => kode format sel baris data pertama (`0.000`, `xl:0.0E+00`);
 *    `format_baris` = daftar yang sama PER baris data master.
 *  - `rusak` kolom => teks galat sel master (`#REF!`), dicetak apa adanya.
 *  - `kolom_k` true bila master mencetak `k` sebagai kolom tabel.
 *  - `dilewati` format sel yang tidak didukung (jatuh ke desimal bawaan).
 */
final class SertifikatDariMaster
{
    private const POLA_LEMBAR = '/^SERTIFIKAT( \(\d+\)| STYLE \d+)?$/';

    /** Label kepala (dinormalkan: huruf kecil, tanpa spasi/titik/titik dua) → kunci kepala snapshot. */
    private const KEPALA = [
        'certificatenumber' => 'certificate_number',
        'page' => 'page',
        'owner' => 'owner',
        'ordernumber' => 'order_number',
        'address' => 'address',
        'receiveddate' => 'received_date',
        'equipmentname' => 'equipment_name',
        'manufacturer' => 'manufacturer',
        'calibrationlocation' => 'calibration_location',
        'model/type' => 'model_type',
        'calibrationdate' => 'calibration_date',
        'serialnumber' => 'serial_number',
        'calibrationmethod' => 'calibration_method',
        'capacity/graduation' => 'capacity_graduation',
        'envcondition' => 'env_condition',
        'environmentcondition' => 'env_condition',
        'environmentalcondition' => 'env_condition',
        'technicianid' => 'technician_id',
    ];

    /** Minimal label kepala yang ketemu supaya grid kepala master dipakai. */
    private const MINIMAL_KEPALA = 8;

    /**
     * @return array{status: string, alasan: ?string, lembar: ?string, tata_letak: array<string, mixed>, format: array<string, string>, format_baris: list<array<string, string>>, rusak: array<string, string>, kolom_k: bool, dilewati: list<string>}
     */
    public static function baca(int $workbookId): array
    {
        $generik = static fn (string $alasan, ?string $lembar = null): array => [
            'status' => 'generik', 'alasan' => $alasan, 'lembar' => $lembar,
            'tata_letak' => [], 'format' => [], 'format_baris' => [], 'rusak' => [], 'kolom_k' => false, 'dilewati' => [],
        ];

        $baris = self::pilihLembar($workbookId);

        if ($baris === null) {
            return $generik('tidak ada sheet SERTIFIKAT di workbook master');
        }

        try {
            $sel = WorkbookMasterLembar::query()->find($baris['id'])?->daftarSel() ?? [];
        } catch (\JsonException) {
            return $generik('sel sheet SERTIFIKAT rusak, tidak terbaca', $baris['nama']);
        }

        return self::dariSel($sel, $baris['nama']);
    }

    /**
     * Inti [baca] tanpa basis data: daftar sel kanonik (`b`, `k`, `t`, `s`, `f`)
     * satu sheet SERTIFIKAT → bentuk sertifikat.
     *
     * @param  list<array<string, mixed>>  $sel
     * @return array{status: string, alasan: ?string, lembar: ?string, tata_letak: array<string, mixed>, format: array<string, string>, format_baris: list<array<string, string>>, rusak: array<string, string>, kolom_k: bool, dilewati: list<string>}
     */
    public static function dariSel(array $sel, string $namaLembar): array
    {
        $baris = ['nama' => $namaLembar];
        $generik = static fn (string $alasan, ?string $lembar = null): array => [
            'status' => 'generik', 'alasan' => $alasan, 'lembar' => $lembar,
            'tata_letak' => [], 'format' => [], 'format_baris' => [], 'rusak' => [], 'kolom_k' => false, 'dilewati' => [],
        ];

        $peta = [];

        foreach ($sel as $c) {
            $peta[(int) $c['b']][(int) $c['k']] = $c;
        }

        $tabel = self::cariTabel($peta);

        if ($tabel === null) {
            return $generik('tabel hasil di sheet SERTIFIKAT tidak dikenali (judul kolom Standard/UUT tidak ketemu)', $baris['nama']);
        }

        $dilewati = [];
        $format = [];
        $rusak = [];
        $kolomHasil = [];
        $barisFormat = [];

        // Format PER BARIS data master (Gas Detector U95 `0.0/0.0/0.0/0.00`);
        // baris yang tak punya sel memakai format baris sebelumnya.
        foreach ($tabel['baris_data_semua'] as $i => $r) {
            $barisFormat[$i] = $i > 0 ? $barisFormat[$i - 1] : [];

            foreach ($tabel['kolom'] as $kolom => $kol) {
                $data = $peta[$r][$kol['k']] ?? null;

                if ($data === null || self::galat($data) !== null || ! in_array($kolom, TataLetakSertifikat::KOLOM_FORMAT, true)) {
                    continue;
                }

                $kode = self::normalkanFormat(isset($data['f']) ? (string) $data['f'] : null, $kolom === 'sebaran');

                if ($kode === false) {
                    $dilewati[$kolom.':'.$data['f']] = $kolom.': format sel `'.$data['f'].'` tidak didukung cetak';
                    unset($barisFormat[$i][$kolom]);
                } else {
                    $barisFormat[$i][$kolom] = $kode;
                }
            }
        }

        $format = $barisFormat[0] ?? [];

        foreach ($tabel['kolom'] as $kolom => $kol) {
            $data = $peta[$tabel['baris_data']][$kol['k']] ?? null;
            $nama = $kolom === 'k' ? 'tambahan:k' : $kolom;
            $spek = ['kolom' => $nama, 'judul' => $kol['judul']];

            if (str_starts_with($kolom, 'ekstra')) {
                // Kolom master di luar Standard/UUT/Correction/U95/k: nilainya tidak
                // dikarang. Galat sel dicetak apa adanya; tanpa sumber hasil = "—".
                $spek['kolom'] = $kol['kolom'];
            }

            if ($data !== null && self::galat($data) !== null) {
                // Sel rusak di master tampil apa adanya (#REF! dst.), bukan angka karangan.
                $rusak[$kolom] = (string) self::galat($data);
                $spek['kolom'] = 'tambahan:master_'.$kolom;
            } elseif (isset($format[$kolom])) {
                $spek['format'] = $format[$kolom];
            }

            $kolomHasil[] = $spek;
        }

        $dilewati = array_values($dilewati);

        $tata = ['kolom_hasil' => $kolomHasil, 'satuan_baris_sendiri' => $tabel['baris_satuan']];

        foreach ([
            'judul_laporan' => '/^calibration\s+report\s*:?$/i',
            'judul_standar_digunakan' => '/^standards?\s+used\s*:?$/i',
            'label_tanggal_terbit' => '/^issuance\s+date\s*:?$/i',
            'akhir_sertifikat' => '/^end\s+of\s+certificate$/i',
        ] as $kunci => $pola) {
            $teks = self::cariTeks($peta, $pola);

            if ($teks !== null) {
                $tata[$kunci] = $teks;
            }
        }

        $catatan = self::cariCatatan($peta, $tabel['baris_data']);

        if ($catatan !== []) {
            $tata['catatan'] = $catatan;
        }

        $kepala = self::kepala($peta, $tabel['baris_header']);

        if ($kepala !== null) {
            $tata['kepala'] = $kepala['grid'];
            $tata['kepala_titik_dua'] = $kepala['titik_dua'];
        } else {
            $dilewati[] = 'kepala: label identitas master tidak cukup dikenali, kepala bawaan dipakai';
        }

        return [
            'status' => 'master', 'alasan' => null, 'lembar' => $baris['nama'],
            'tata_letak' => $tata, 'format' => $format, 'format_baris' => $barisFormat, 'rusak' => $rusak,
            'kolom_k' => isset($tabel['kolom']['k']), 'dilewati' => $dilewati,
        ];
    }

    /** Hanya cek ada-tidaknya sheet SERTIFIKAT (tanpa memuat sel) — untuk jejak hitung. */
    public static function adaLembar(int $workbookId): bool
    {
        return self::pilihLembar($workbookId) !== null;
    }

    /** @return array{id: int, nama: string}|null */
    private static function pilihLembar(int $workbookId): ?array
    {
        $kandidat = [];

        foreach (WorkbookMasterLembar::query()->where('workbook_master_id', $workbookId)->orderBy('urutan')->get(['id', 'nama']) as $l) {
            $normal = PengecualianLembar::normalkan((string) $l->nama);

            if (preg_match(self::POLA_LEMBAR, $normal) === 1) {
                // `SERTIFIKAT` polos didahulukan atas variannya.
                $kandidat[$normal === 'SERTIFIKAT' ? 0 : 1][] = ['id' => (int) $l->id, 'nama' => (string) $l->nama];
            }
        }

        ksort($kandidat);

        return ($kandidat[0] ?? $kandidat[1] ?? [])[0] ?? null;
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $peta
     * @return array{baris_header: int, baris_data: int, baris_data_semua: list<int>, baris_satuan: bool, kolom: array<string, array{k: int, judul: string, kolom?: string}>}|null
     */
    private static function cariTabel(array $peta): ?array
    {
        $pola = [
            'standar' => '/^(standard|standar|nominal)\b/',
            'uut' => '/^(unit\s+under\s+test|uut)\b/',
            'koreksi' => '/^(correction|koreksi)\b/',
            'u95' => '/^u\s*95/',
            'k' => '/^(k|coverage\s+factor)(\s*\(.*\))?$/',
        ];

        ksort($peta);

        foreach ($peta as $b => $kolomSel) {
            $ketemu = [];
            ksort($kolomSel);

            foreach ($kolomSel as $k => $c) {
                $teks = self::teks($c);

                if ($teks === '') {
                    continue;
                }

                foreach ($pola as $nama => $p) {
                    if (! isset($ketemu[$nama]) && preg_match($p, mb_strtolower($teks)) === 1) {
                        $ketemu[$nama] = ['k' => (int) $k, 'judul' => $teks];

                        break;
                    }
                }
            }

            if (! isset($ketemu['standar'], $ketemu['uut'])) {
                continue;
            }

            uasort($ketemu, static fn (array $x, array $y): int => $x['k'] <=> $y['k']);

            $satuan = false;

            for ($r = $b + 1; $r <= $b + 4; $r++) {
                foreach ($ketemu as $kol) {
                    $c = $peta[$r][$kol['k']] ?? null;

                    if ($c === null) {
                        continue;
                    }

                    if (in_array($c['t'] ?? '', ['n', 'f', 'e'], true) || self::galat($c) !== null) {
                        $semua = self::barisData($peta, $r, $ketemu);

                        return [
                            'baris_header' => $b, 'baris_data' => $r, 'baris_data_semua' => $semua, 'baris_satuan' => $satuan,
                            'kolom' => self::tambahEkstra($peta, $b, $r, $ketemu),
                        ];
                    }

                    if (($c['t'] ?? '') === 's' && self::teks($c) !== '') {
                        $satuan = true;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Baris data berurutan dari `$awal` selama ada sel angka/rumus/galat di kolom
     * yang dikenali (baris titik ke-1, ke-2, … di master).
     *
     * @param  array<int, array<int, array<string, mixed>>>  $peta
     * @param  array<string, array{k: int, judul: string}>  $kolom
     * @return list<int>
     */
    private static function barisData(array $peta, int $awal, array $kolom): array
    {
        $hasil = [];

        for ($r = $awal; ; $r++) {
            $ada = false;

            foreach ($kolom as $kol) {
                $c = $peta[$r][$kol['k']] ?? null;

                if ($c !== null && (in_array($c['t'] ?? '', ['n', 'f', 'e'], true) || self::galat($c) !== null)) {
                    $ada = true;

                    break;
                }
            }

            if (! $ada) {
                return $hasil;
            }

            $hasil[] = $r;
        }
    }

    /**
     * Kolom judul tambahan di baris header yang sama (RRPE/sebaran, Remark,
     * kolom lain) antara kolom paling kiri yang dikenali dan sel data paling
     * kanan. `remark`/`sebaran` dikenali nama kolom hasilnya; sisanya
     * `ekstra<kolom>` — dicetak dari galat sel master atau "—", tidak pernah
     * dari angka sel master (itu data contoh master, bukan data sesi ini).
     *
     * @param  array<int, array<int, array<string, mixed>>>  $peta
     * @param  array<string, array{k: int, judul: string}>  $kolom
     * @return array<string, array{k: int, judul: string, kolom?: string}>
     */
    private static function tambahEkstra(array $peta, int $header, int $data, array $kolom): array
    {
        $dipakai = array_column($kolom, 'k');
        $kiri = min($dipakai);
        $kanan = max($dipakai);

        foreach ($peta[$data] ?? [] as $k => $c) {
            if (in_array($c['t'] ?? '', ['n', 'f', 'e', 's'], true) && (self::teks($c) !== '' || self::galat($c) !== null)) {
                $kanan = max($kanan, (int) $k);
            }
        }

        $baris = $peta[$header] ?? [];
        ksort($baris);

        foreach ($baris as $k => $c) {
            $teks = self::teks($c);

            if ($teks === '' || $k < $kiri || $k > $kanan || in_array($k, $dipakai, true) || ! in_array($c['t'] ?? 's', ['s', 'f'], true)) {
                continue;
            }

            $nama = match (true) {
                preg_match('/^remarks?\b/i', $teks) === 1 && ! isset($kolom['remark']) => 'remark',
                preg_match('/^(rrpe|sebaran|repeatab)/i', $teks) === 1 && ! isset($kolom['sebaran']) => 'sebaran',
                default => 'ekstra'.$k,
            };

            $kolom[$nama] = ['k' => (int) $k, 'judul' => $teks]
                + ($nama === 'ekstra'.$k ? ['kolom' => 'tambahan:master_'.$nama] : []);
        }

        uasort($kolom, static fn (array $x, array $y): int => $x['k'] <=> $y['k']);

        return $kolom;
    }

    /**
     * Grid kepala dua kelompok dari label di atas tabel: kolom paling kiri =
     * kelompok kiri, sisanya kanan. Dipakai hanya bila cukup label dikenali.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $peta
     * @return array{grid: list<list<array{kunci: string, label: string}|null>>, titik_dua: bool}|null
     */
    private static function kepala(array $peta, int $barisHeader): ?array
    {
        $ketemu = [];

        foreach ($peta as $b => $kolomSel) {
            if ($b >= $barisHeader) {
                continue;
            }

            foreach ($kolomSel as $k => $c) {
                $kunci = self::KEPALA[preg_replace('/[\s.:]+/u', '', mb_strtolower(self::teks($c))) ?? ''] ?? null;

                if ($kunci !== null && ! isset($ketemu[$kunci])) {
                    $ketemu[$kunci] = ['b' => (int) $b, 'k' => (int) $k, 'teks' => self::teks($c)];
                }
            }
        }

        if (count($ketemu) < self::MINIMAL_KEPALA) {
            return null;
        }

        $kiri = min(array_column($ketemu, 'k'));
        $pasangDua = 0;

        foreach ($ketemu as $f) {
            foreach ([1, 2] as $geser) {
                if (self::teks($peta[$f['b']][$f['k'] + $geser] ?? []) === ':') {
                    $pasangDua++;

                    break;
                }
            }
        }

        $titikDua = $pasangDua * 2 >= count($ketemu);
        $baris = [];

        foreach ($ketemu as $kunci => $f) {
            $label = $titikDua ? rtrim(rtrim($f['teks']), ':') : $f['teks'];
            $baris[$f['b']][$f['k'] === $kiri ? 0 : 1] ??= ['kunci' => $kunci, 'label' => trim($label)];
        }

        ksort($baris);

        return [
            'grid' => array_map(static fn (array $r): array => [$r[0] ?? null, $r[1] ?? null], array_values($baris)),
            'titik_dua' => $titikDua,
        ];
    }

    /**
     * Penafian/kalimat k di bawah tabel hasil: teks persis master (termasuk ejaan masternya).
     *
     * @param  array<int, array<int, array<string, mixed>>>  $peta
     * @return list<string>
     */
    private static function cariCatatan(array $peta, int $barisData): array
    {
        $hasil = [];
        ksort($peta);

        foreach ($peta as $b => $kolomSel) {
            if ($b <= $barisData) {
                continue;
            }

            ksort($kolomSel);

            foreach ($kolomSel as $c) {
                $teks = self::teks($c);

                if (preg_match('/^(the\s+uncertainty\s+is\s+taken|-?\s*calibration\s+results\s+are\s+not)/i', $teks) === 1) {
                    $hasil[] = $teks;

                    break;
                }
            }
        }

        return $hasil;
    }

    /** @param  array<int, array<int, array<string, mixed>>>  $peta */
    private static function cariTeks(array $peta, string $pola): ?string
    {
        ksort($peta);

        foreach ($peta as $kolomSel) {
            ksort($kolomSel);

            foreach ($kolomSel as $c) {
                $teks = self::teks($c);

                if ($teks !== '' && preg_match($pola, $teks) === 1) {
                    return $teks;
                }
            }
        }

        return null;
    }

    /**
     * Number format sel → kode cetak. Kode polos `0` / `0.00` tetap seperti
     * semula (jalur [Angka]); format Excel lain yang didukung
     * [FormatAngkaExcel] berawalan `xl:`. Tanpa format / `General` → `xl:General`
     * (Excel General, bukan desimal profil). `false` = tidak didukung cetak.
     *
     * `$persenSudahDikali`: nilai hasil sudah dalam persen (kolom sebaran/RRPE
     * snapshot) — tanda `%` hanya dicetak, tidak mengalikan 100.
     */
    private static function normalkanFormat(?string $f, bool $persenSudahDikali = false): string|false
    {
        $f = $f === null ? '' : trim($f);

        if ($f === '' || strcasecmp($f, 'General') === 0) {
            return FormatAngkaExcel::AWALAN.'General';
        }

        if (preg_match('/^0(\.0+)?$/', $f) === 1) {
            return $f;
        }

        // `%` tanpa escape = persen sungguhan (dicetak saja, nilai sudah persen);
        // `\%` sudah literal di Excel, jangan diberi kutip lagi.
        if ($persenSudahDikali && ! str_contains($f, '"')) {
            $f = preg_replace('/(?<!\\\\)%/', '"%"', $f) ?? $f;
        }

        return FormatAngkaExcel::dukung($f) ? FormatAngkaExcel::AWALAN.$f : false;
    }

    /** @param  array<string, mixed>  $c */
    private static function galat(array $c): ?string
    {
        $teks = trim((string) ($c['s'] ?? ''));

        if (($c['t'] ?? '') === 'e' || preg_match('/^#(REF!|NAME\?|DIV\/0!|N\/A|VALUE!|NUM!|NULL!)$/', $teks) === 1) {
            return $teks !== '' ? $teks : '#REF!';
        }

        return null;
    }

    /** @param  array<string, mixed>  $c */
    private static function teks(array $c): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) ($c['s'] ?? '')));
    }
}
