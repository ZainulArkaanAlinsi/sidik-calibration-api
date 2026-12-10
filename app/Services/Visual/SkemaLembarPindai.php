<?php

namespace App\Services\Visual;

use App\Services\Calibration\Profiles\CalibrationProfile;
use Throwable;

/**
 * Skema SASARAN pembaca foto, dibangun dari definisi lembar kerja profil (`bentukLembarKerja()`),
 * bukan dari bentuk tabel di foto: kunci field, label, satuan, dan semantik baris (titik ukur,
 * pembacaan ke-n, tahap) datang dari profil. Foto cuma dibaca MAKNA kolomnya lalu dipetakan ke
 * kunci-kunci ini, jadi urutan kolom / letak garis di kertas tidak menentukan hasil.
 *
 * Yang masuk: field angka/teks/tanggal yang diketik teknisi (bukan otomatis, bukan master, bukan
 * administratif). Yang tidak masuk tidak pernah diisi dari foto.
 */
class SkemaLembarPindai
{
    private const TIPE_FIELD = ['angka', 'teks', 'tanggal'];

    public function __construct(private readonly SinonimPindai $sinonim) {}

    /**
     * @return array{
     *     profil: string,
     *     field: list<array{key: string, label: string, tipe: string, satuan: string|null, sinonim: list<string>}>,
     *     tabel: list<array{key: string, judul: string, kolom: list<array{key: string, label: string, tipe: string, satuan: string|null, sinonim: list<string>}>, titik: list<array{titik_ukur: float|null, label: string}>, pengulangan: list<int>}>
     * }|null null bila profil tidak punya satu pun sasaran
     */
    public function dariProfil(CalibrationProfile $profil): ?array
    {
        try {
            $bentuk = $profil->bentukLembarKerja(false, null);
        } catch (Throwable) {
            return null;
        }

        $field = [];
        $tabel = [];
        foreach ((array) ($bentuk['bagian'] ?? []) as $bagian) {
            if (! is_array($bagian)) {
                continue;
            }
            foreach ((array) ($bagian['field'] ?? []) as $f) {
                if (! is_array($f) || ! is_string($f['kode'] ?? null) || ($f['hanya_admin'] ?? false)) {
                    continue;
                }
                if (($f['sumber'] ?? null) !== null || ! in_array($f['tipe'] ?? null, self::TIPE_FIELD, true)) {
                    continue;
                }
                $field[$f['kode']] ??= $this->butir($f, 'field');
            }
            foreach ((array) ($bagian['tabel'] ?? []) as $t) {
                $skemaTabel = is_array($t) ? $this->tabel($t) : null;
                if ($skemaTabel !== null) {
                    $tabel[] = $skemaTabel;
                }
            }
        }

        // Lembar ber-GRID (Bath/Furnace): tak punya `tabel`, hanya `grid_sensor`. Sasarannya satu tabel
        // "grid": baris = sensor (Termokopel 1..n, Indikator, Suhu Ruang) menurut profil, kolom = pembacaan,
        // pengulangan = jumlah pembacaan. Tidak ada titik yang dikarang: semuanya dari profil.
        if ($tabel === [] && is_array($bentuk['grid_sensor'] ?? null)) {
            $grid = $this->grid($bentuk);
            if ($grid !== null) {
                $tabel[] = $grid;
            }
        }
        $tabel = $this->bedakanTabelKembar($tabel);

        if ($field === [] && $tabel === []) {
            return null;
        }

        return ['profil' => $profil->kode(), 'field' => array_values($field), 'tabel' => $tabel];
    }

    /**
     * Tabel dengan `tahap` sama (UP/DOWN, Standard/UUT, suhu/kelembaban) memakai `grup` sebagai kunci supaya
     * jawaban model tidak jatuh ke tabel pertama; judul kembar dibedakan dengan satuannya.
     *
     * @param  list<array<string, mixed>>  $tabel
     * @return list<array<string, mixed>>
     */
    private function bedakanTabelKembar(array $tabel): array
    {
        $tahap = array_count_values(array_column($tabel, 'key'));
        $judul = array_count_values(array_column($tabel, 'judul'));
        foreach ($tabel as $i => $t) {
            if (($tahap[$t['key']] ?? 0) > 1 && ($t['grup'] ?? '') !== '') {
                $tabel[$i]['key'] = $t['grup'];
            }
            if (($judul[$t['judul']] ?? 0) > 1 && ($t['satuan'] ?? '') !== '') {
                $tabel[$i]['judul'] = $t['judul'].' ['.$t['satuan'].']';
            }
        }

        return $tabel;
    }

    /**
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>|null
     */
    private function grid(array $bentuk): ?array
    {
        $g = (array) $bentuk['grid_sensor'];
        $n = (int) ($g['jumlah_sensor_saran'] ?? 0);
        $ulang = array_values(array_filter((array) ($g['pengulangan'] ?? []), 'is_int'));
        if ($n < 1 || $ulang === []) {
            return null;
        }
        $titik = [];
        for ($i = 1; $i <= $n; $i++) {
            $titik[] = ['titik_ukur' => null, 'label' => 'Termokopel '.$i];
        }
        if ($g['baris_indikator'] ?? false) {
            $titik[] = ['titik_ukur' => null, 'label' => 'Indikator'];
        }
        if ($g['baris_suhu_ruang'] ?? false) {
            $titik[] = ['titik_ukur' => null, 'label' => 'Suhu Ruang'];
        }

        return [
            'key' => 'grid',
            'judul' => 'Data Kalibrasi',
            'kolom' => [$this->butir(['kode' => 'pembacaan', 'label' => 'Pembacaan', 'tipe' => 'angka', 'satuan' => $bentuk['satuan_suhu'] ?? ($bentuk['satuan'] ?? null)], 'kolom')],
            'titik' => $titik,
            'pengulangan' => $ulang,
        ];
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>|null
     */
    private function tabel(array $t): ?array
    {
        $kolom = [];
        foreach ((array) ($t['kolom'] ?? []) as $k) {
            if (is_array($k) && is_string($k['kode'] ?? null)) {
                $kolom[] = $this->butir($k, 'kolom');
            }
        }
        if ($kolom === []) {
            return null;
        }
        $titik = [];
        foreach ((array) ($t['baris'] ?? []) as $b) {
            if (is_array($b)) {
                $titik[] = [
                    'titik_ukur' => is_numeric($b['titik_ukur'] ?? null) ? (float) $b['titik_ukur'] : null,
                    'label' => (string) ($b['label'] ?? ($b['titik_ukur'] ?? '')),
                ];
            }
        }
        $ulang = array_values(array_filter((array) ($t['pengulangan'] ?? []), 'is_int'));

        return [
            'key' => (string) ($t['tahap'] ?? 'hasil'),
            'judul' => (string) ($t['judul'] ?? ''),
            'kolom' => $kolom,
            'titik' => $titik,
            'pengulangan' => $ulang,
            'grup' => (string) ($t['grup'] ?? ''),
            'satuan' => is_string($t['satuan'] ?? null) ? $t['satuan'] : '',
        ];
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array{key: string, label: string, tipe: string, satuan: string|null, sinonim: list<string>}
     */
    private function butir(array $b, string $jenis): array
    {
        $kunci = (string) $b['kode'];

        return [
            'key' => $kunci,
            'label' => (string) ($b['label'] ?? $kunci),
            'tipe' => (string) ($b['tipe'] ?? 'teks'),
            'satuan' => is_string($b['satuan'] ?? null) && $b['satuan'] !== '' ? $b['satuan'] : null,
            'sinonim' => $this->sinonim->untuk($jenis, $kunci),
        ];
    }
}
