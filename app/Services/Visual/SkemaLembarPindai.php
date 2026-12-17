<?php

namespace App\Services\Visual;

use App\Models\Equipment;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Studio\LembarKerja\PerubahanLembarKerja;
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

    public const MAKS_DAFTAR_FIELD = 1500;

    /**
     * Daftar field kiriman aplikasi (`daftar_field`, additive) -> daftar bersih. Setiap butir:
     * `kunci` (wajib, unik, dikembalikan apa adanya sebagai kunci `semantik.bidang`), `label`, `satuan`, `tipe`
     * (angka|teks|tanggal, bawaan teks), `kelompok`, `titik`, `pengulangan`, `peran`, `tahap`, `urutan`.
     * Butir tak sah dibuang diam-diam (bukan 422: daftar ini hanya petunjuk).
     *
     * @return list<array<string, mixed>>
     */
    public static function bersihkanDaftarField(mixed $daftar): array
    {
        if (is_string($daftar)) {
            $daftar = json_decode($daftar, true);
        }
        if (! is_array($daftar)) {
            return [];
        }
        $teks = static fn (mixed $v, int $maks = 120): ?string => (is_string($v) || is_int($v) || is_float($v)) && trim((string) $v) !== ''
            ? mb_substr(trim((string) $v), 0, $maks)
            : null;
        $hasil = [];
        foreach (array_slice(array_values($daftar), 0, self::MAKS_DAFTAR_FIELD) as $b) {
            if (! is_array($b)) {
                continue;
            }
            $kunci = $teks($b['kunci'] ?? ($b['key'] ?? null), 80);
            if ($kunci === null || isset($hasil[$kunci])) {
                continue;
            }
            $tipe = $teks($b['tipe'] ?? null, 12);
            $hasil[$kunci] = [
                'kunci' => $kunci,
                'label' => $teks($b['label'] ?? null) ?? $kunci,
                'satuan' => $teks($b['satuan'] ?? null, 24),
                'tipe' => in_array($tipe, self::TIPE_FIELD, true) ? $tipe : 'teks',
                'kelompok' => $teks($b['kelompok'] ?? null),
                'titik' => $teks($b['titik'] ?? null, 40),
                'pengulangan' => $teks($b['pengulangan'] ?? null, 12),
                'peran' => $teks($b['peran'] ?? null, 40),
                'tahap' => $teks($b['tahap'] ?? null, 40),
                'urutan' => $teks($b['urutan'] ?? null, 12),
            ];
        }

        return array_values($hasil);
    }

    /**
     * Skema SASARAN dari daftar field kiriman aplikasi saja (jenis/workbook yang tidak punya profil). Semua butir
     * jadi `field` datar; jawaban modelnya masuk `semantik.bidang[kunci]`. Tidak ada tabel yang dikarang.
     *
     * @param  list<array<string, mixed>>  $daftar  hasil [bersihkanDaftarField]
     * @return array<string, mixed>|null
     */
    public function dariDaftarField(array $daftar): ?array
    {
        $field = self::butirDaftar($daftar, []);

        return $field === [] ? null : [
            'profil' => 'daftar_field',
            'field' => $field,
            'tabel' => [],
            'kunci_cache' => 'df:'.hash('sha256', (string) json_encode($daftar)),
        ];
    }

    /**
     * Ringkasan skema untuk aplikasi (`daftar_field_terdeteksi`): field + tabel (kolom, titik, pengulangan).
     *
     * @param  array<string, mixed>  $skema
     * @return array{profil: string, field: list<array<string, mixed>>, tabel: list<array<string, mixed>>}
     */
    public static function ringkas(array $skema): array
    {
        return [
            'profil' => (string) $skema['profil'],
            'field' => array_map(fn (array $f): array => ['kunci' => $f['key'], 'label' => $f['label'], 'satuan' => $f['satuan'], 'tipe' => $f['tipe']], $skema['field']),
            'tabel' => array_map(fn (array $t): array => [
                'kunci' => $t['key'],
                'judul' => $t['judul'],
                'kolom' => array_map(fn (array $k): array => ['kunci' => $k['key'], 'label' => $k['label'], 'satuan' => $k['satuan'], 'tipe' => $k['tipe']], $t['kolom']),
                'titik' => array_map(fn (array $b): array => ['titik_ukur' => $b['titik_ukur'], 'label' => $b['label']], $t['titik']),
                'pengulangan' => $t['pengulangan'],
            ], $skema['tabel']),
        ];
    }

    /**
     * Daftar field aplikasi ditambahkan ke skema profil (kunci yang sudah ada di profil dilewati).
     *
     * @param  array<string, mixed>  $skema
     * @param  list<array<string, mixed>>  $daftar
     * @return array<string, mixed>
     */
    public function tambahDaftarField(array $skema, array $daftar): array
    {
        $ada = array_column($skema['field'], 'key');
        $tambahan = self::butirDaftar($daftar, $ada);
        if ($tambahan === []) {
            return $skema;
        }
        $skema['field'] = [...$skema['field'], ...$tambahan];
        $skema['kunci_cache'] = ($skema['kunci_cache'] ?? $skema['profil']).'+df:'.hash('sha256', (string) json_encode($daftar));

        return $skema;
    }

    /**
     * @param  list<array<string, mixed>>  $daftar
     * @param  list<string>  $lewati
     * @return list<array<string, mixed>>
     */
    private static function butirDaftar(array $daftar, array $lewati): array
    {
        $field = [];
        foreach ($daftar as $b) {
            if (in_array($b['kunci'], $lewati, true)) {
                continue;
            }
            $info = [];
            foreach (['kelompok' => 'group', 'titik' => 'set point', 'pengulangan' => 'repeat', 'peran' => 'role', 'tahap' => 'stage', 'urutan' => 'order'] as $k => $nama) {
                if (($b[$k] ?? null) !== null) {
                    $info[] = $nama.' '.$b[$k];
                }
            }
            $field[] = [
                'key' => $b['kunci'],
                'label' => $b['label'],
                'tipe' => $b['tipe'],
                'satuan' => $b['satuan'],
                'sinonim' => [],
                'info' => implode(', ', $info),
            ];
        }

        return $field;
    }

    /**
     * @return array{
     *     profil: string,
     *     field: list<array{key: string, label: string, tipe: string, satuan: string|null, sinonim: list<string>}>,
     *     tabel: list<array{key: string, judul: string, kolom: list<array{key: string, label: string, tipe: string, satuan: string|null, sinonim: list<string>}>, titik: list<array{titik_ukur: float|null, label: string}>, pengulangan: list<int>}>
     * }|null null bila profil tidak punya satu pun sasaran
     */
    public function dariProfil(CalibrationProfile $profil, ?int $organisasiId = null, ?Equipment $alat = null): ?array
    {
        try {
            $bentuk = $profil->bentukLembarKerja(false, null);
        } catch (Throwable) {
            return null;
        }

        // Alat yang sedang difoto (Timbangan: tangga titik dari rentang ukur alat). Alat hanya dipakai bila bentuk lembar
        // BENAR-BENAR berubah karenanya; kunci cache hasil lalu memuat hash bentuk itu, jadi dua alat dengan rentang berbeda
        // tidak berbagi bacaan lama. Alat dari organisasi lain tidak sampai ke sini (controller membuangnya).
        $kunciAlat = null;
        if ($alat !== null) {
            try {
                $bentukAlat = $profil->bentukLembarKerja(false, $alat);
                if (json_encode($bentukAlat) !== json_encode($bentuk)) {
                    $bentuk = $bentukAlat;
                    $kunciAlat = '+eq:'.substr(hash('sha256', (string) json_encode($bentukAlat)), 0, 16);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Lembar yang diedit di Studio (label, satuan tampilan, judul, jumlah ulangan) lab ini ikut ke kamera lewat pintu
        // yang sama dengan lembar HP; `kode` field tidak berubah, jadi kunci skema stabil. Tanpa organisasi = bentuk asli.
        $kunciUbah = null;
        if ($organisasiId !== null) {
            try {
                $pintu = app(PerubahanLembarKerja::class);
                $perubahan = $pintu->aktif($organisasiId, $profil->kode());
                if ($perubahan !== []) {
                    $bentuk = PerubahanLembarKerja::terapkan($bentuk, $perubahan);
                    $n = $pintu->pengulanganTerjepit($perubahan, $profil, null);
                    if ($n !== null) {
                        $bentuk = CalibrationProfile::setelKolomPengulangan($bentuk, $n, $profil->minPengulanganIK());
                    }
                    // Kunci cache hasil ikut berubah: bacaan lama dari skema lama tidak boleh disajikan ulang.
                    $kunciUbah = $profil->kode().'+lk:'.substr(hash('sha256', (string) json_encode($perubahan)), 0, 16);
                }
            } catch (Throwable $e) {
                report($e);
            }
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
                if (($f['sumber'] ?? null) !== null || ! $this->tipeProfilBisaDibaca($f)) {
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

        $kunciCache = ($kunciUbah ?? ($kunciAlat !== null ? $profil->kode() : '')).($kunciAlat ?? '');

        return ['profil' => $profil->kode(), 'field' => array_values($field), 'tabel' => $tabel]
            + ($kunciCache !== '' ? ['kunci_cache' => $kunciCache] : []);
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
        // Tangga titik yang tak membedakan baris (semua baris titik_ukur sama, mis. 0 untuk Timbangan tanpa alat: rentang
        // tidak diketahui) bukan titik ukur: titik angkanya dibuang, baris tinggal berurutan ("Titik N"). Tak ada nominal dikarang.
        $angkaTitik = array_filter(array_column($titik, 'titik_ukur'), 'is_float');
        $titikSamaSemua = ($t['titik_bisa_diubah'] ?? false) === true && count($titik) >= 2 && count($angkaTitik) === count($titik) && max($angkaTitik) - min($angkaTitik) < 1e-9;
        if ($titikSamaSemua) {
            $titik = array_map(fn (array $b): array => ['titik_ukur' => null, 'label' => $b['label']], $titik);
        }
        // Titik hanya SARAN (`titik_bisa_diubah`, Timbangan): nominal yang tercetak di kertas ("Beban (g)") adalah isian per
        // baris (`kolom_baris.nominal`). Ia jadi kolom sasaran (sekali per baris, tanpa pengulangan) supaya nominal tercetak
        // ikut terbaca dan tidak jatuh ke tak_terpetakan; nilainya tetap hanya yang tertulis di foto.
        if (($t['titik_bisa_diubah'] ?? false) === true && $titik !== []) {
            foreach ((array) ($t['kolom_baris'] ?? []) as $kb) {
                if (is_array($kb) && ($kb['kode'] ?? null) === 'nominal' && ! in_array('nominal', array_column($kolom, 'key'), true)) {
                    $kolom[] = $this->butir(['tipe' => 'teks'] + $kb, 'kolom') + ['sekali' => true];
                }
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
            // Kunci akhir tabel = `grup` bila tahap kembar (lihat bedakanTabelKembar), jadi sebutan dicari lewat keduanya.
            'sinonim' => array_values(array_unique([
                ...(($t['grup'] ?? '') !== '' ? $this->sinonim->untuk('tabel', (string) $t['grup']) : []),
                ...$this->sinonim->untuk('tabel', (string) ($t['tahap'] ?? 'hasil')),
            ])),
        ];
    }

    /**
     * Field header profil yang boleh dibaca dari foto: angka/teks/tanggal, `teks_panjang` (alamat, catatan), dan `pilihan`
     * hanya bila daftar opsinya ada (jawaban dicocokkan persis ke opsi). Field `sumber` (master) disaring di pemanggil.
     *
     * @param  array<string, mixed>  $f
     */
    private function tipeProfilBisaDibaca(array $f): bool
    {
        $tipe = $f['tipe'] ?? null;
        if (in_array($tipe, self::TIPE_FIELD, true) || $tipe === 'teks_panjang') {
            return true;
        }

        return $tipe === 'pilihan' && $this->opsiDari($f) !== [];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return list<array{nilai: string, label: string}>
     */
    private function opsiDari(array $f): array
    {
        $hasil = [];
        foreach ((array) ($f['pilihan'] ?? []) as $o) {
            if (is_array($o) && is_string($o['label'] ?? null) && $o['label'] !== '') {
                $hasil[] = ['nilai' => (string) ($o['nilai'] ?? $o['label']), 'label' => $o['label']];
            }
        }

        return $hasil;
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array{key: string, label: string, tipe: string, satuan: string|null, sinonim: list<string>}
     */
    private function butir(array $b, string $jenis): array
    {
        $kunci = (string) $b['kode'];
        $opsi = ($b['tipe'] ?? null) === 'pilihan' ? ['opsi' => $this->opsiDari($b)] : [];

        return $opsi + [
            'key' => $kunci,
            'label' => (string) ($b['label'] ?? $kunci),
            'tipe' => (string) ($b['tipe'] ?? 'teks'),
            'satuan' => is_string($b['satuan'] ?? null) && $b['satuan'] !== '' ? $b['satuan'] : null,
            'sinonim' => $this->sinonim->untuk($jenis, $kunci),
        ];
    }
}
