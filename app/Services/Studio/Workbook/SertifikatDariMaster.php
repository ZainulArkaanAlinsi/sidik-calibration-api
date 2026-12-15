<?php

namespace App\Services\Studio\Workbook;

use App\Models\WorkbookMasterLembar;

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
 *  - `format` kolom => kode format sel (`0.000`), hanya yang didukung cetak.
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
     * @return array{status: string, alasan: ?string, lembar: ?string, tata_letak: array<string, mixed>, format: array<string, string>, rusak: array<string, string>, kolom_k: bool, dilewati: list<string>}
     */
    public static function baca(int $workbookId): array
    {
        $generik = static fn (string $alasan, ?string $lembar = null): array => [
            'status' => 'generik', 'alasan' => $alasan, 'lembar' => $lembar,
            'tata_letak' => [], 'format' => [], 'rusak' => [], 'kolom_k' => false, 'dilewati' => [],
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

        foreach ($tabel['kolom'] as $kolom => $kol) {
            $data = $peta[$tabel['baris_data']][$kol['k']] ?? null;
            $nama = $kolom === 'k' ? 'tambahan:k' : $kolom;
            $spek = ['kolom' => $nama, 'judul' => $kol['judul']];

            if ($data !== null && self::galat($data) !== null) {
                // Sel rusak di master tampil apa adanya (#REF! dst.), bukan angka karangan.
                $rusak[$kolom] = (string) self::galat($data);
                $spek['kolom'] = 'tambahan:master_'.$kolom;
            } elseif ($data !== null) {
                $kode = self::normalkanFormat(isset($data['f']) ? (string) $data['f'] : null);

                if ($kode === false) {
                    $dilewati[] = $kolom.': format sel `'.$data['f'].'` tidak didukung cetak';
                } elseif ($kode !== null) {
                    $format[$kolom] = $kode;
                    $spek['format'] = $kode;
                }
            }

            $kolomHasil[] = $spek;
        }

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
            'tata_letak' => $tata, 'format' => $format, 'rusak' => $rusak,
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
     * @return array{baris_header: int, baris_data: int, baris_satuan: bool, kolom: array<string, array{k: int, judul: string}>}|null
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
                        return ['baris_header' => $b, 'baris_data' => $r, 'baris_satuan' => $satuan, 'kolom' => $ketemu];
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
     * Kode format sel → kode yang didukung cetak (`General`, `0`, `0.00`, …).
     * `null` = General/tak diketahui (ikut aturan bawaan), `false` = tidak didukung.
     */
    private static function normalkanFormat(?string $f): string|false|null
    {
        if ($f === null || $f === '' || strcasecmp($f, 'General') === 0) {
            return null;
        }

        $bagian = explode(';', $f)[0];
        $bagian = str_replace(['_)', '_(', '\\', '"'], '', $bagian);
        $bagian = str_replace(['#,##0', '#,###'], '0', $bagian);

        return preg_match('/^0(\.0+)?$/', $bagian) === 1 ? $bagian : false;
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
