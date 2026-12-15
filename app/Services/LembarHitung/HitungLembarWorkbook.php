<?php

namespace App\Services\LembarHitung;

use App\Models\WorkbookMaster;
use App\Services\Studio\Hitung\GagalHitung;
use App\Services\Studio\Hitung\GrafDependensi;
use App\Services\Studio\Hitung\HasilHitung;
use App\Services\Studio\Hitung\HitungWorkbook;
use App\Services\Studio\Hitung\IsiSel;
use App\Services\Studio\Hitung\MesinHitung;
use App\Services\Studio\Hitung\ModelHitung;
use App\Services\Studio\Hitung\SumberModelHitung;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Menghitung satu sesi jenis alat berbasis workbook memakai RUMUS workbook itu
 * sendiri: pembacaan sesi ditulis ke tabel INPUT (menurut [PengikatWorkbook]),
 * mesin hitung mode PENUH menjalankan semua rumus, lalu kolom hasil dibaca.
 * Tidak menulis apa pun ke DB.
 *
 * Dua tingkat kegagalan, dan tidak ada yang jatuh diam-diam ke angka lain:
 *  - lembar tidak bisa dipakai sama sekali → [GagalLembar];
 *  - satu titik: salah satu sel hasilnya galat/rusak (#REF!, #DIV/0!, ...) atau
 *    bukan angka → titik itu `galat` berisi alasannya, bidangnya null (bukan 0).
 */
final class HitungLembarWorkbook
{
    private const GALAT_EXCEL = ['#NULL!', '#DIV/0!', '#VALUE!', '#REF!', '#NAME?', '#NUM!', '#N/A', '#SPILL!', '#CALC!', '#GETTING_DATA'];

    public function __construct(
        private readonly SumberModelHitung $sumber,
        private readonly MesinHitung $mesin,
    ) {}

    /**
     * @param  array<string, mixed>  $pengikat
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>}>  $titik
     * @return array{workbook: array{id: int, nama: string, versi: int, sha256: string}, titik: array<int, array<string, mixed>>}
     *
     * @throws GagalLembar
     */
    public function hitung(WorkbookMaster $wb, array $pengikat, array $titik, \DateTimeInterface $tanggal, float $batasDetik): array
    {
        try {
            [$model, $graf] = $this->sumber->ambil($wb);
        } catch (GagalHitung $e) {
            throw new GagalLembar($e->kode, $e->getMessage());
        }

        $hasil = $this->hitungModel($model, $graf, $pengikat, $titik, $tanggal->format('Y-m-d'), $batasDetik);

        return ['workbook' => ['id' => (int) $wb->id, 'nama' => (string) $wb->nama, 'versi' => (int) $wb->versi, 'sha256' => (string) $wb->sha256]] + $hasil;
    }

    /**
     * @param  array<string, mixed>  $pengikat
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>}>  $titik
     * @return array{titik: array<int, array<string, mixed>>}
     *
     * @throws GagalLembar
     */
    public function hitungModel(ModelHitung $model, GrafDependensi $graf, array $pengikat, array $titik, ?string $tanggalIso, float $batasDetik): array
    {
        $in = $pengikat['masukan'];
        $baris = $in['baris'];
        $kolomBaca = $in['kolom_pembacaan'];
        $perTitik = [];

        foreach ($titik as $t) {
            $ke = (int) $t['titik_ke'];

            if ($ke < 1 || $ke > count($baris)) {
                throw new GagalLembar('titik_di_luar_lembar', "Titik {$ke} tidak punya baris di tabel INPUT workbook ({$this->jumlah($baris)} baris).");
            }

            if (count($t['pembacaan']) > count($kolomBaca)) {
                throw new GagalLembar('deret_terlalu_panjang', "Titik {$ke} punya ".count($t['pembacaan']).' pembacaan, tabel INPUT workbook hanya menampung '.count($kolomBaca).'.');
            }

            $perTitik[$ke] = $t;
        }

        // SEMUA sel masukan tabel ditulis (yang tidak terisi dikosongkan), supaya
        // data contoh di master tidak ikut terhitung.
        $edit = [];

        foreach ($baris as $n => $b) {
            $t = $perTitik[$n + 1] ?? null;
            $edit[] = $this->sel($in['lembar'], $in['kolom_titik'].$b, $t === null ? null : $t['titik_ukur']);

            foreach ($kolomBaca as $i => $kolom) {
                $edit[] = $this->sel($in['lembar'], $kolom.$b, $t === null ? null : ($t['pembacaan'][$i] ?? null));
            }
        }

        try {
            $hasil = $this->mesin->hitung($model, $graf, $edit, HitungWorkbook::serialWaktu($tanggalIso), true, microtime(true) + $batasDetik);
        } catch (GagalHitung $e) {
            throw new GagalLembar($e->kode, $e->getMessage());
        }

        $sisa = $this->sisaCache($graf, $hasil, $edit);
        $sel = $this->selModel($model);
        $keluaran = $pengikat['keluaran'];
        $hasilTitik = [];

        foreach (array_keys($perTitik) as $ke) {
            $r = $keluaran['baris_awal'] + $ke - 1;
            $nilai = [];
            $galat = [];

            foreach ($keluaran['kolom'] as $bidang => $kolom) {
                $alamat = $kolom.$r;
                $kunci = ModelHitung::kunci($keluaran['lembar'], $alamat);

                if (isset($hasil->galat[$kunci])) {
                    $galat[] = "{$keluaran['lembar']}!{$alamat}: {$hasil->galat[$kunci]}";

                    continue;
                }

                if (isset($sisa[$kunci])) {
                    $galat[] = "{$keluaran['lembar']}!{$alamat}: memakai nilai cache Excel master (nama terdefinisi hilang di workbook)";

                    continue;
                }

                $v = ($sel[$kunci][0] ?? null) === DataType::TYPE_FORMULA ? ($hasil->nilai[$kunci] ?? null) : ($sel[$kunci][1] ?? null);

                if (is_string($v) && in_array($v, self::GALAT_EXCEL, true)) {
                    $galat[] = "{$keluaran['lembar']}!{$alamat}: {$v}";

                    continue;
                }

                if (is_int($v) || is_float($v)) {
                    $nilai[$bidang] = (float) $v;
                } else {
                    $galat[] = "{$keluaran['lembar']}!{$alamat}: bukan angka";
                }
            }

            // Bidang wajib hilang = titik tidak terhitung; opsional hilang = null.
            $wajibHilang = array_diff(PengikatWorkbook::WAJIB, array_keys($nilai));
            $hasilTitik[$ke] = $nilai + ['galat' => $wajibHilang === [] ? null : implode('; ', $galat ?: ['sel hasil kosong'])];
        }

        return ['titik' => $hasilTitik];
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public function selModel(ModelHitung $model): array
    {
        $hasil = [];

        foreach ($model->lembar as $l) {
            foreach ($l['sel'] as $alamat => $s) {
                $hasil[ModelHitung::kunci($l['judul'], (string) $alamat)] = [$s[0], $s[1]];
            }
        }

        return $hasil;
    }

    /**
     * Sel yang nilainya tinggal dari cache Excel master (rumus bernama-hilang
     * yang tak tersentuh edit) beserta semua yang bergantung padanya.
     *
     * @param  list<array{judul: string, alamat: string, isi: IsiSel}>  $edit
     * @return array<string, true>
     */
    public function sisaCache(GrafDependensi $graf, HasilHitung $hasil, array $edit): array
    {
        $diedit = [];

        foreach ($edit as $e) {
            $diedit[ModelHitung::kunci($e['judul'], $e['alamat'])] = true;
        }

        $sisa = array_keys(array_diff_key(array_fill_keys($graf->rumus, true), array_fill_keys($hasil->kotor, true), $diedit));

        return $sisa === [] ? [] : array_fill_keys($sisa, true) + $graf->penutupan($sisa);
    }

    /** @return array{judul: string, alamat: string, isi: IsiSel} */
    private function sel(string $judul, string $alamat, ?float $nilai): array
    {
        return [
            'judul' => $judul,
            'alamat' => $alamat,
            // var_export: representasi float bulat-balik penuh.
            'isi' => IsiSel::dariKetikan($nilai === null ? '' : var_export($nilai, true)),
        ];
    }

    /** @param  list<int>  $baris */
    private function jumlah(array $baris): int
    {
        return count($baris);
    }
}
