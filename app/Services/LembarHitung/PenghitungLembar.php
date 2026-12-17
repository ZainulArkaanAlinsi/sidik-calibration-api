<?php

namespace App\Services\LembarHitung;

use App\Models\CalibrationSession;
use App\Models\Standard;
use App\Models\WorkbookMaster;
use App\Services\Calibration\TabelStandarMicrometer;
use App\Services\Studio\Hitung\GagalHitung;
use App\Services\Studio\Hitung\GrafDependensi;
use App\Services\Studio\Hitung\HasilHitung;
use App\Services\Studio\Hitung\HitungWorkbook;
use App\Services\Studio\Hitung\IsiSel;
use App\Services\Studio\Hitung\MesinHitung;
use App\Services\Studio\Hitung\ModelHitung;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Support\MicrometerMentah;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Lembar Hitung fase BAYANGAN: sesi → workbook master lab sesi → sel masukan
 * menurut pengikat `database/data/lembar-hitung/{kode_profil}.json` → mesin
 * hitung mode PENUH → sel keluaran. Tidak menulis apa pun ke DB.
 *
 * NOW() workbook dibekukan ke tanggal kalibrasi sesi (`DATABASE!X11`).
 * Sel keluaran yang tidak bisa dihitung mesin = gagal; nilai cache Excel master
 * (milik sesi contoh) tidak pernah dipakai diam-diam.
 */
final class PenghitungLembar
{
    private const GALAT_EXCEL = ['#NULL!', '#DIV/0!', '#VALUE!', '#REF!', '#NAME?', '#NUM!', '#N/A', '#SPILL!', '#CALC!', '#GETTING_DATA'];

    public function __construct(
        private readonly SumberModelHitung $sumber,
        private readonly MesinHitung $mesin,
    ) {}

    /**
     * @return array{workbook: array{id: int, nama: string, versi: int, sha256: string}, varian: string, faktor_ke_mm: float,
     *     titik: array<int, array<string, mixed>>, budget: array<string, array<string, mixed>>, sesi: array<string, mixed>}
     *
     * @throws GagalLembar
     */
    public function hitung(CalibrationSession $sesi, string $kodeProfil, float $batasDetik): array
    {
        $ikat = $this->pengikat($kodeProfil);
        [$kodeVarian, $pita] = $this->varian($sesi);
        $wb = $this->workbook($sesi, $ikat, $kodeVarian);

        try {
            [$model, $graf] = $this->sumber->ambil($wb);
        } catch (GagalHitung $e) {
            throw new GagalLembar($e->kode, $e->getMessage());
        }

        $sel = $this->selModel($model);
        $this->periksaJangkar($ikat['jangkar'], $sel);

        // `DATA_ACUAN_SUMBER=db`: tabel standar workbook tidak boleh menyimpang dari versi data acuan sesi.
        $selisihAcuan = app(SelarasAcuanLembar::class)->periksa($sel);

        if ($selisihAcuan !== []) {
            throw new AcuanBedaDariWorkbook($selisihAcuan);
        }

        $edit = $this->edit($ikat, $sesi, $pita, $sel);

        try {
            $hasil = $this->mesin->hitung(
                $model,
                $graf,
                array_values($edit),
                HitungWorkbook::serialWaktu($sesi->tanggal_kalibrasi?->toDateString()),
                true,
                microtime(true) + $batasDetik,
            );
        } catch (GagalHitung $e) {
            throw new GagalLembar($e->kode, $e->getMessage());
        }

        return [
            'workbook' => ['id' => (int) $wb->id, 'nama' => (string) $wb->nama, 'versi' => (int) $wb->versi, 'sha256' => (string) $wb->sha256],
            'varian' => $kodeVarian,
            'faktor_ke_mm' => (float) $ikat['satuan']['faktor_ke_mm'][(string) (data_get($sesi->spesifikasi_alat, 'micrometer.satuan') ?: $ikat['satuan']['bawaan'])],
            ...$this->baca($ikat, $hasil, $edit, $sel, $this->sisaCache($graf, $hasil, $edit)),
        ];
    }

    /** @return array<string, mixed> */
    private function pengikat(string $kodeProfil): array
    {
        $berkas = database_path("data/lembar-hitung/{$kodeProfil}.json");

        if (preg_match('/^[a-z0-9_]+$/', $kodeProfil) !== 1 || ! is_file($berkas)) {
            throw new GagalLembar('pengikat_tidak_ada', "Belum ada pengikat Lembar Hitung untuk '{$kodeProfil}'.");
        }

        return json_decode((string) file_get_contents($berkas), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Varian kertas = pita CMC kapasitas alat (cara yang sama dengan profil);
     * kapasitas blok sesi hanya cadangan.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function varian(CalibrationSession $sesi): array
    {
        $tabel = new TabelStandarMicrometer;
        $pita = $tabel->pitaCmc((float) ($sesi->equipment?->range_max ?? 0))
            ?? $tabel->pitaCmc((float) data_get($sesi->spesifikasi_alat, 'micrometer.kapasitas_mm', 0));

        if ($pita === null) {
            throw new GagalLembar('varian_tidak_dikenali', 'Kapasitas alat kosong atau di luar empat varian kertas Micrometer, jadi workbook masternya tidak bisa ditentukan.');
        }

        return [(string) $pita['kode'], $pita];
    }

    /**
     * Master aktif tiap varian di satu lab; varian tanpa master tunggal dilewati.
     *
     * @return array<string, WorkbookMaster>
     */
    public function masterPerVarian(int $organisasi, string $kodeProfil): array
    {
        $ikat = $this->pengikat($kodeProfil);
        $sesi = (new CalibrationSession)->forceFill(['organization_id' => $organisasi]);
        $hasil = [];

        foreach (array_keys($ikat['varian']) as $varian) {
            try {
                $hasil[$varian] = $this->workbook($sesi, $ikat, (string) $varian);
            } catch (GagalLembar) {
                continue;
            }
        }

        return $hasil;
    }

    /** @param  array<string, mixed>  $ikat */
    private function workbook(CalibrationSession $sesi, array $ikat, string $varian): WorkbookMaster
    {
        $pola = $ikat['varian'][$varian] ?? null;

        // `utama` hanya satu per jenis alat, jadi tidak dipakai untuk memilih varian.
        $cocok = WorkbookMaster::query()
            ->where('organization_id', $sesi->organization_id)
            ->where('kode_profil', $ikat['kode_profil'])
            ->where('aktif', true)
            ->where('sumber', WorkbookMaster::SUMBER_XLSM)
            ->whereNull('diarsipkan_pada')
            ->orderBy('id')
            ->get()
            ->filter(static function (WorkbookMaster $w) use ($pola): bool {
                $jenis = (string) str_replace('-', ' ', (string) strstr((string) $w->kunci_jenis, ':'));

                return $pola !== null && preg_match('/'.$pola.'/', ltrim($jenis, ':')) === 1;
            })
            ->values();

        if ($cocok->count() !== 1) {
            throw $cocok->isEmpty()
                ? new GagalLembar('workbook_tidak_ada', "Belum ada workbook master .xlsm aktif untuk Micrometer varian {$varian} di lab ini.")
                : new GagalLembar('workbook_ganda', "Ada {$cocok->count()} workbook master aktif untuk varian {$varian} (#".$cocok->pluck('id')->implode(', #').'); arsipkan yang bukan master umum.');
        }

        return $cocok->first();
    }

    /** @return array<string, array{0: string, 1: mixed}> `Judul!A1` → [tipe, nilai] */
    private function selModel(ModelHitung $model): array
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
     * @param  array<string, string>  $jangkar
     * @param  array<string, array{0: string, 1: mixed}>  $sel
     */
    private function periksaJangkar(array $jangkar, array $sel): void
    {
        foreach ($jangkar as $alamat => $teks) {
            $ada = $sel[self::kunci($alamat)][1] ?? null;

            if (trim((string) $ada) !== $teks) {
                throw new GagalLembar('struktur_tidak_cocok', "Struktur workbook tidak cocok dengan pengikat: {$alamat} seharusnya \"{$teks}\".");
            }
        }
    }

    /**
     * SEMUA sel masukan ditulis (yang kosong dikosongkan), supaya data sesi
     * contoh di master tidak ikut terhitung.
     *
     * @param  array<string, mixed>  $ikat
     * @param  array<string, mixed>  $pita
     * @param  array<string, array{0: string, 1: mixed}>  $sel
     * @return array<string, array{judul: string, alamat: string, isi: IsiSel}> berkunci `Judul!A1`
     */
    private function edit(array $ikat, CalibrationSession $sesi, array $pita, array $sel): array
    {
        $satuan = (string) (data_get($sesi->spesifikasi_alat, 'micrometer.satuan') ?: $ikat['satuan']['bawaan']);
        $faktor = $ikat['satuan']['faktor_ke_mm'][$satuan] ?? null;

        if ($faktor === null) {
            throw new GagalLembar('satuan_tidak_dikenali', "Satuan alat '{$satuan}' tidak ada di pengikat.");
        }

        $data = [
            'spek' => (array) $sesi->spesifikasi_alat,
            'varian' => $pita,
            'sesi' => $this->dataSesi($sesi),
        ];
        $edit = [];
        $tulis = function (string $alamat, mixed $nilai, bool $timpaRumus = false) use (&$edit, $sel): void {
            $kunci = self::kunci($alamat);

            if (! $timpaRumus && ($sel[$kunci][0] ?? null) === DataType::TYPE_FORMULA) {
                throw new GagalLembar('sel_masukan_berumus', "Sel masukan {$alamat} berisi rumus di workbook ini; pengikat tidak boleh menimpanya.");
            }

            [$judul, $a] = ModelHitung::urai($kunci);
            $edit[$kunci] = ['judul' => $judul, 'alamat' => $a, 'isi' => self::isi($nilai)];
        };

        $tulis($ikat['satuan']['sel'], $ikat['satuan']['kode'][$satuan]);

        foreach ($ikat['masukan'] as $m) {
            $nilai = data_get($data, $m['sumber']);

            if (($m['bagi_faktor_satuan'] ?? false) && is_numeric($nilai)) {
                $nilai = (float) $nilai / $faktor;
            }

            $tulis($m['sel'], $nilai);
        }

        foreach ($ikat['deret'] as $d) {
            $deret = array_values((array) data_get($data, $d['sumber'], []));

            if (count($deret) > count($d['sel'])) {
                throw new GagalLembar('deret_terlalu_panjang', "Isian {$d['sumber']} lebih banyak dari sel yang disediakan lembar.");
            }

            foreach ($d['sel'] as $i => $alamat) {
                $tulis($alamat, $deret[$i] ?? null);
            }
        }

        $this->editTitik($ikat['titik'], $sesi, (float) $faktor, $tulis);

        return $edit;
    }

    /**
     * @param  array<string, mixed>  $titik
     * @param  callable(string, mixed, bool=): void  $tulis
     */
    private function editTitik(array $titik, CalibrationSession $sesi, float $faktor, callable $tulis): void
    {
        $m = $titik['masukan'];
        $baris = $sesi->rawMeasurements->where('tahap', 'sesudah_adjustment');
        $luar = $baris->whereIn('peran_sensor', [$m['balok']['peran'], $m['pembacaan']['peran']])
            ->filter(static fn ($b): bool => (int) $b->titik_ke < 1 || (int) $b->titik_ke > $titik['jumlah']);

        if ($luar->isNotEmpty()) {
            throw new GagalLembar('titik_di_luar_lembar', "Sesi punya titik di luar {$titik['jumlah']} baris lembar.");
        }

        for ($n = 0; $n < $titik['jumlah']; $n++) {
            $milik = $baris->where('titik_ke', $n + 1);
            $awal = $m['baris_awal'] + $titik['langkah'] * $n;

            foreach (['balok', 'pembacaan'] as $jenis) {
                $spek = $m[$jenis];
                $deret = $milik->where('peran_sensor', $spek['peran'])
                    ->sortBy(static fn ($b): int => (int) ($b->sensor_ke ?? $b->pembacaan_ke))
                    ->values();
                // Keping balok mengisi ke samping lalu turun (D, E per baris);
                // pembacaan hanya baris pertama blok, baris lain dikosongkan.
                $slot = [];

                for ($r = 0; $r < $spek['baris']; $r++) {
                    foreach ($spek['kolom'] as $kolom) {
                        $slot[] = "{$m['lembar']}!{$kolom}".($awal + $r);
                    }
                }

                $muat = $jenis === 'balok' ? count($slot) : count($spek['kolom']);

                if ($deret->count() > $muat) {
                    throw new GagalLembar('deret_terlalu_panjang', 'Titik '.($n + 1)." punya {$deret->count()} {$jenis}, lembar hanya menampung {$muat}.");
                }

                foreach ($slot as $i => $alamat) {
                    $b = $deret->get($i);
                    $nilai = null;

                    if ($b !== null) {
                        // Balok selalu mm (kolom mm lembar). Pembacaan mentah dalam
                        // satuan alat; lembar sendiri yang mengalikannya.
                        $nilai = $jenis === 'balok'
                            ? (float) $b->pembacaan
                            : (float) $b->pembacaan * (MicrometerMentah::keMm(1.0, $b->satuan) / $faktor);
                    }

                    $tulis($alamat, $nilai, (bool) ($spek['boleh_timpa_rumus'] ?? false));
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function dataSesi(CalibrationSession $sesi): array
    {
        $th = $sesi->thermohygro_standard_id === null ? null : Standard::query()
            ->withTrashed()
            ->where('organization_id', $sesi->organization_id)
            ->whereKey($sesi->thermohygro_standard_id)
            ->value('nama');
        $baik = static fn (string $kunci): ?bool => match (data_get($sesi->spesifikasi_alat, "micrometer.{$kunci}")) {
            'baik' => true,
            'buruk' => false,
            default => null,
        };
        $serial = static fn ($t): ?float => $t === null ? null : HitungWorkbook::serialWaktu($t->toDateString());

        return [
            'suhu_awal' => $sesi->suhu_awal,
            'suhu_akhir' => $sesi->suhu_akhir,
            'kelembaban_awal' => $sesi->kelembaban_awal,
            'kelembaban_akhir' => $sesi->kelembaban_akhir,
            'nomor_thermohygro' => preg_match('/TH[- ]?([1-7])\b/i', (string) $th, $m) === 1 ? (int) $m[1] : null,
            'tanggal_terima' => $serial($sesi->tanggal_terima),
            'tanggal_kalibrasi' => $serial($sesi->tanggal_kalibrasi),
            'kerataan_baik' => $baik('kerataan_muka_ukur'),
            'kesejajaran_baik' => $baik('kesejajaran_muka_ukur'),
        ];
    }

    /**
     * Sel yang nilainya berasal dari cache Excel master: mesin sengaja tidak
     * menghitung ulang rumus bernama-hilang yang tak tersentuh edit (dan tidak
     * memasukkannya ke `galat`). Termasuk semua sel yang bergantung padanya.
     *
     * @param  array<string, array{judul: string, alamat: string, isi: IsiSel}>  $edit
     * @return array<string, true>
     */
    private function sisaCache(GrafDependensi $graf, HasilHitung $hasil, array $edit): array
    {
        $sisa = array_keys(array_diff_key(array_fill_keys($graf->rumus, true), array_fill_keys($hasil->kotor, true), $edit));

        return $sisa === [] ? [] : array_fill_keys($sisa, true) + $graf->penutupan($sisa);
    }

    /**
     * @param  array<string, mixed>  $ikat
     * @param  array<string, array{judul: string, alamat: string, isi: IsiSel}>  $edit
     * @param  array<string, array{0: string, 1: mixed}>  $sel
     * @param  array<string, true>  $sisaCache
     * @return array{titik: array<int, array<string, mixed>>, budget: array<string, array<string, mixed>>, sesi: array<string, mixed>}
     */
    private function baca(array $ikat, HasilHitung $hasil, array $edit, array $sel, array $sisaCache): array
    {
        $galat = [];
        $ambil = function (string $alamat) use (&$galat, $hasil, $edit, $sel, $sisaCache): mixed {
            $kunci = self::kunci($alamat);

            if (isset($hasil->galat[$kunci])) {
                $galat[$alamat] = $hasil->galat[$kunci];

                return null;
            }

            if (isset($edit[$kunci])) {
                return $edit[$kunci]['isi']->nilai;
            }

            if (isset($sisaCache[$kunci])) {
                $galat[$alamat] = 'memakai nilai cache Excel master (nama terdefinisi hilang di workbook)';

                return null;
            }

            $nilai = ($sel[$kunci][0] ?? null) === DataType::TYPE_FORMULA ? ($hasil->nilai[$kunci] ?? null) : ($sel[$kunci][1] ?? null);

            if (is_string($nilai) && in_array($nilai, self::GALAT_EXCEL, true)) {
                $galat[$alamat] = $nilai;

                return null;
            }

            return $nilai;
        };
        $angka = static fn (mixed $v): ?float => is_int($v) || is_float($v) ? (float) $v : null;

        $k = $ikat['titik']['keluaran'];
        $titik = [];

        for ($n = 0; $n < $ikat['titik']['jumlah']; $n++) {
            $r = $k['baris_awal'] + $ikat['titik']['langkah'] * $n;
            $ada = true;

            foreach ($k['ada_bila'] as $kolom) {
                $ada = $angka($ambil("{$k['lembar']}!{$kolom}{$r}")) !== null && $ada;
            }

            if (! $ada) {
                continue;
            }

            $baris = [];

            foreach ($k['kolom'] as $nama => $kolom) {
                $baris[$nama] = $angka($ambil("{$k['lembar']}!{$kolom}{$r}"));
            }

            $jumlah = 0;

            for ($i = 0; $i < $k['hitung_pembacaan']['baris']; $i++) {
                foreach ($k['hitung_pembacaan']['kolom'] as $kolom) {
                    $jumlah += $angka($ambil("{$k['lembar']}!{$kolom}".($r + $i))) !== null ? 1 : 0;
                }
            }

            $titik[$n + 1] = $baris + ['jumlah_pengulangan' => $jumlah];
        }

        $b = $ikat['budget'];
        $budget = [];

        foreach ($b['baris'] as $sumber => $r) {
            foreach ($b['kolom'] as $nama => $kolom) {
                $budget[$sumber][$nama] = $angka($ambil("{$b['lembar']}!{$kolom}{$r}"));
            }

            $budget[$sumber]['kontribusi'] = $angka($ambil("{$b['lembar']}!{$b['kolom_kontribusi']}{$r}"));
        }

        $sesi = [];

        foreach ($ikat['sesi'] as $nama => $alamat) {
            $nilai = $ambil($alamat);
            // Teks `cek range` di sel CMC adalah hasil sah master, bukan galat.
            $sesi[$nama] = $angka($nilai) ?? (is_string($nilai) ? $nilai : null);
        }

        if ($galat !== []) {
            $contoh = array_slice($galat, 0, 3, true);

            throw new GagalLembar('sel_galat', count($galat).' sel keluaran tidak bisa dihitung mesin: '
                .implode('; ', array_map(static fn (string $a, string $p): string => "{$a} ({$p})", array_keys($contoh), $contoh)));
        }

        return ['titik' => $titik, 'budget' => $budget, 'sesi' => $sesi];
    }

    /** `Judul!A1` pengikat → kunci model. */
    private static function kunci(string $alamat): string
    {
        $pisah = (int) strrpos($alamat, '!');

        return ModelHitung::kunci(substr($alamat, 0, $pisah), substr($alamat, $pisah + 1));
    }

    private static function isi(mixed $nilai): IsiSel
    {
        return IsiSel::dariKetikan(match (true) {
            $nilai === null || $nilai === '' => '',
            is_bool($nilai) => $nilai ? 'TRUE' : 'FALSE',
            // var_export: representasi float bulat-balik penuh.
            is_numeric($nilai) => var_export((float) $nilai, true),
            default => "'".$nilai,
        });
    }
}
