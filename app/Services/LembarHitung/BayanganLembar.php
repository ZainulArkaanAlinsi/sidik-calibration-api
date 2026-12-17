<?php

namespace App\Services\LembarHitung;

use App\Models\CalibrationSession;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\MicrometerCalculator;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\TabelStandarMicrometer;
use App\Services\GumCalculator;
use App\Support\MicrometerMentah;
use App\Support\SiapHitungSesi;

/**
 * Laporan BAYANGAN: Lembar Hitung diadu ke hasil profil PHP per titik per
 * kolom. Baca saja; angka resmi tetap dari profil.
 *
 * Angka PHP dihitung ulang dari pembacaan mentah lewat jalur yang sama dengan
 * `kalibrasi:hitung-ulang` (bukan dibaca dari kolom `decimal(20,8)`).
 *
 * Status tiap selisih:
 *  - `tercatat`: salah satu dari EMPAT penyimpangan yang sudah diketahui, dan
 *    kondisinya terbukti terpenuhi di sesi ini;
 *  - `beda`: selain itu — sesi gagal gerbang.
 */
final class BayanganLembar
{
    public const TOLERANSI_RELATIF = 1e-12;

    /** `DATA_ACUAN_SUMBER=db`: tabel standar workbook != versi data acuan sesi; lembar dilewati, profil PHP dipakai. */
    public const ACUAN_BEDA_WORKBOOK = 'acuan_db_beda_workbook';

    public const LANTAI_CMC = 'lantai_cmc_cek_range';

    public const PANJANG_F61 = 'panjang_sensitivitas_f61';

    /** Keputusan pemilik: sesi sebelum sertifikat balok = drift 0 (PHP), master memakai umur negatif. */
    public const UMUR_DRIFT = 'umur_drift_negatif';

    /** Keputusan pemilik: pra-evaluasi identik ikut master (terbit); profil PHP menahan. */
    public const PRA_IDENTIK = 'pra_evaluasi_identik';

    public function __construct(
        private readonly PenghitungLembar $lembar,
        private readonly CalibrationProfileRegistry $profil,
        private readonly PenentuVersiAcuan $acuan,
    ) {}

    /** Sesi ini milik profil Micrometer? */
    public function cocok(CalibrationSession $sesi, string $kodeProfil): bool
    {
        return $sesi->equipment !== null && $this->profil->untukAlat($sesi->equipment)->kode() === $kodeProfil;
    }

    /** @return array<string, mixed> */
    public function laporan(CalibrationSession $sesi, float $batasDetik): array
    {
        $kepala = ['sesi_id' => (int) $sesi->id, 'nomor_sesi' => (string) $sesi->nomor_sesi];

        // Versi data acuan yang SAMA dipakai kedua sisi (lembar memeriksa tabel standar workbook terhadapnya).
        $pilihan = $this->acuan->untukSesiTersimpan($sesi);

        try {
            ['hasil' => $lembar] = $this->acuan->jalankanDengan($pilihan['versi'], fn (): array => $this->lembar->hitung($sesi, 'micrometer', $batasDetik), $sesi);
        } catch (GagalLembar $e) {
            return $kepala + ['status' => 'gagal', 'kode' => $e->kode, 'alasan' => $e->getMessage(), 'selisih' => []];
        } catch (AcuanBedaDariWorkbook $e) {
            // Aman, bukan salah: sesi ini dihitung profil PHP (versi DB). Tidak ada yang diadu, dan itu dilaporkan.
            ['hasil' => $php] = $this->acuan->jalankanDengan($pilihan['versi'], fn (): array => $this->hitungPhp($sesi), $sesi);

            return $kepala + [
                'status' => 'lolos',
                'kode' => self::ACUAN_BEDA_WORKBOOK,
                'alasan' => $e->getMessage(),
                'fallback_php' => true,
                'titik_dibandingkan' => 0,
                'catatan' => $php['catatan'],
                'penyimpangan_tercatat' => [self::ACUAN_BEDA_WORKBOOK],
                'selisih_acuan' => $e->selisih,
                'selisih' => [],
            ];
        }

        ['hasil' => $php] = $this->acuan->jalankanDengan($pilihan['versi'], fn (): array => $this->hitungPhp($sesi), $sesi);
        $selisih = $this->adu($php, $lembar);
        $beda = array_filter($selisih, static fn (array $s): bool => $s['status'] === 'beda');

        $dibandingkan = count(array_intersect_key($php['titik'], $lembar['titik']));

        // Tanpa satu titik pun, tidak ada yang terbukti.
        return $kepala + [
            'status' => $beda === [] && $dibandingkan > 0 ? 'lolos' : 'gagal',
            'workbook' => $lembar['workbook'],
            'varian' => $lembar['varian'],
            'titik_dibandingkan' => $dibandingkan,
            'catatan' => $php['catatan'],
            'penyimpangan_tercatat' => array_values(array_unique(array_filter(array_column($selisih, 'penyimpangan')))),
            'selisih' => $selisih,
        ];
    }

    /**
     * @return array{profil: CalibrationProfile, titik: array<int, array<string, mixed>>, budget: array<string, array<string, float>>,
     *     terbit: bool, pita: ?array<string, mixed>, u_drift_master: ?float, masukan_budget: list<array<string, mixed>>, catatan: list<string>}
     */
    private function hitungPhp(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;
        $profil = $this->profil->untukAlat($alat);
        $siap = SiapHitungSesi::dari($sesi);
        $grup = $siap === [] ? null : LembarResmi::dengan(false, static fn (): ?array => $profil->hitungPerGrup($siap, $alat));

        // Kalkulator yang sama dengan yang dibungkus profil: dipakai untuk rincian
        // budget, dan untuk angka sesi yang profilnya menahan penerbitan.
        $konteks = $siap[0]['konteks'] ?? [];
        $blok = MicrometerMentah::blokSesi($sesi->spesifikasi_alat) ?? ['kapasitas_mm' => 0.0, 'resolusi_mm' => 0.0, 'pra_evaluasi' => []];
        $varian = (new TabelStandarMicrometer)->pitaCmc((float) $alat->range_max);
        $hitung = (new MicrometerCalculator)->hitungSesi(
            array_map(static fn (array $t): array => [
                'titik_ke' => (int) $t['titik_ke'],
                'nominal' => array_map('floatval', $t['konteks'][MicrometerMentah::PERAN_BALOK] ?? []),
                'pembacaan' => array_map('floatval', $t['konteks'][MicrometerMentah::PERAN_PEMBACAAN] ?? []),
            ], $siap),
            $blok + [
                'tanggal_kalibrasi' => $sesi->tanggal_kalibrasi ?? now(),
                'suhu_ruang_rata_c' => (float) ($konteks['suhu_ruang_rata'] ?? 0.0),
                'balok_pra_evaluasi' => array_map('floatval', $varian['balok_pra_evaluasi_mm'] ?? []),
            ],
        );

        $mentah = $sesi->rawMeasurements
            ->where('tahap', 'sesudah_adjustment')
            ->whereIn('peran_sensor', [MicrometerMentah::PERAN_BALOK, MicrometerMentah::PERAN_PEMBACAAN]);
        // `F61` master = keping pertama tumpukan titik terakhir.
        $keping = $mentah->where('peran_sensor', MicrometerMentah::PERAN_BALOK)
            ->sortBy([['titik_ke', 'desc'], ['sensor_ke', 'asc']])
            ->first();

        // Umur negatif (sesi sebelum sertifikat balok): u drift yang dipakai master.
        $uDrift = null;
        $kalkulator = new MicrometerCalculator;

        if ($sesi->tanggal_kalibrasi !== null && $kalkulator->umurStandarHari($sesi->tanggal_kalibrasi) === null) {
            $tabel = new TabelStandarMicrometer;
            $k = $tabel->konstanta();
            $hari = ($sesi->tanggal_kalibrasi->getTimestamp() - (new \DateTimeImmutable($tabel->standar()['tanggal_kalibrasi']))->getTimestamp()) / 86400;
            $uDrift = ((float) $k['drift_a_um'] + (float) $k['drift_b_um_per_mm'] * (float) $blok['kapasitas_mm']) * ($hari / 365) / sqrt(3);
        }

        $budget = [];

        foreach ($hitung['budget'] as $k) {
            $budget[$k['sumber']] = ['u_baku' => (float) $k['u'], 'ci' => (float) $k['ci'], 'vi' => (float) $k['vi']];
        }

        $titik = [];

        foreach ($grup['hitungan'] ?? [] as $h) {
            $titik[(int) $h['titik_ke']] = [
                'titik_ukur' => (float) $h['titik_ukur'],
                'rata_rata' => (float) $h['rata_rata'],
                'koreksi' => (float) $h['koreksi'],
                'standar_deviasi' => (float) $h['standar_deviasi'],
                'jumlah_pengulangan' => (int) $h['jumlah_pengulangan'],
                'type_a' => (float) $h['type_a'],
                'type_b' => (float) $h['type_b'],
                'ketidakpastian_gabungan' => (float) $h['ketidakpastian_gabungan'],
                'derajat_kebebasan_efektif' => $h['derajat_kebebasan_efektif'],
                'faktor_cakupan_k' => (float) $h['faktor_cakupan_k'],
                'ketidakpastian_diperluas' => (float) $h['ketidakpastian_diperluas'],
            ];
        }

        $terbit = $titik !== [];

        if (! $terbit) {
            $typeA = ($budget['pengulangan']['u_baku'] ?? 0.0) / 1000;

            foreach ($hitung['titik'] as $h) {
                $titik[(int) $h['titik_ke']] = [
                    'titik_ukur' => (float) $h['total_nominal'],
                    'rata_rata' => (float) $h['rata_rata'],
                    'koreksi' => (float) $h['koreksi'],
                    'standar_deviasi' => (float) $h['simpangan_baku'],
                    'jumlah_pengulangan' => (int) $h['jumlah_pengulangan'],
                    'type_a' => $typeA,
                    'type_b' => $hitung['type_b'] / 1000,
                    'ketidakpastian_gabungan' => $hitung['ketidakpastian_gabungan'] / 1000,
                    'derajat_kebebasan_efektif' => $hitung['derajat_kebebasan_efektif'],
                    'faktor_cakupan_k' => (float) $hitung['faktor_cakupan_k'],
                    // Tidak diterbitkan PHP.
                    'ketidakpastian_diperluas' => null,
                ];
            }
        }

        return [
            'profil' => $profil,
            'titik' => $titik,
            'budget' => $budget,
            'terbit' => $terbit,
            'pita' => $hitung['pita_cmc'],
            'u_drift_master' => $uDrift,
            'titik_mentah' => $mentah->pluck('titik_ke')->map(static fn ($t): int => (int) $t)->unique()->values()->all(),
            'f61_master' => $keping === null ? null : (new TabelStandarMicrometer)->nilaiTerkoreksi((float) $keping->pembacaan),
            // Syarat terbit profil selain pita CMC (`MicrometerCalculator::boleh_terbit`).
            'lengkap_selain_cmc' => count($blok['pra_evaluasi']) >= 2
                && max($blok['pra_evaluasi']) !== min($blok['pra_evaluasi'])
                && $blok['resolusi_mm'] > 0.0,
            'pra_identik' => count($blok['pra_evaluasi']) >= 2
                && max($blok['pra_evaluasi']) === min($blok['pra_evaluasi'])
                && $blok['resolusi_mm'] > 0.0,
            'masukan_budget' => $hitung['budget'],
            'catatan' => array_values(array_map(
                static fn (array $d): string => ($d['titik_ke'] > 0 ? "titik {$d['titik_ke']}: " : '').$d['alasan'],
                [...($grup['belum_dihitung'] ?? []), ...($terbit ? $hitung['ditolak'] : [])],
            )),
        ];
    }

    /**
     * @param  array<string, mixed>  $php
     * @param  array<string, mixed>  $lembar
     * @return list<array{titik_ke: ?int, kolom: string, php: mixed, lembar: mixed, jenis: string, status: string, penyimpangan: ?string}>
     */
    private function adu(array $php, array $lembar): array
    {
        $sesi = $lembar['sesi'];
        $angka = static fn (mixed $v): ?float => is_float($v) || is_int($v) ? (float) $v : null;
        // Sel U95 lembar bersatuan alat; kolom aplikasi mm.
        $faktor = $lembar['faktor_ke_mm'];

        // type_b = RSS kolom uici di luar pengulangan (master tidak punya sel tunggalnya).
        $kontribusi = array_column(array_diff_key($lembar['budget'], ['pengulangan' => true]), 'kontribusi');
        $perKolom = [
            'type_a' => $angka($lembar['budget']['pengulangan']['u_baku'] ?? null),
            'type_b' => sqrt(array_sum(array_map(static fn ($x): float => (float) $x ** 2, $kontribusi))) / 1000,
            'ketidakpastian_gabungan' => $angka($sesi['ketidakpastian_gabungan']),
            'derajat_kebebasan_efektif' => $angka($sesi['derajat_kebebasan_efektif']),
            'faktor_cakupan_k' => $angka($sesi['faktor_cakupan_k']),
            'ketidakpastian_diperluas' => $angka($sesi['u95_sertifikat']),
        ];
        $perKolom['type_a'] = $perKolom['type_a'] === null ? null : $perKolom['type_a'] / 1000;
        $perKolom['ketidakpastian_gabungan'] = $perKolom['ketidakpastian_gabungan'] === null ? null : $perKolom['ketidakpastian_gabungan'] / 1000;
        $perKolom['ketidakpastian_diperluas'] = $perKolom['ketidakpastian_diperluas'] === null ? null : $perKolom['ketidakpastian_diperluas'] * $faktor;

        // Hanya bila pita CMC yang hilang itu SATU-SATUNYA alasan PHP menahan.
        $lantai = $php['pita'] === null && $sesi['cmc'] === 'cek range' && $php['lengkap_selain_cmc'];
        $skala = $this->skalaF61($php, $angka($sesi['panjang_sensitivitas']));
        // Berlaku hanya bila drift lembar persis drift berumur negatif.
        $uDrift = $php['u_drift_master'] !== null
            && self::sama($angka($lembar['budget']['drift_standar']['u_baku'] ?? null), $php['u_drift_master'])
            ? $php['u_drift_master'] : null;

        // Angka PHP seandainya meniru master; dipakai HANYA untuk membuktikan asal selisih.
        $alternatif = [];

        if ($uDrift !== null) {
            $alternatif[] = [self::UMUR_DRIFT, $this->phpAlternatif($php, 1.0, $uDrift)];
        }

        if ($skala !== null) {
            $alternatif[] = [self::PANJANG_F61, $this->phpAlternatif($php, $skala, null)];
        }

        if ($uDrift !== null && $skala !== null) {
            $alternatif[] = [self::UMUR_DRIFT, $this->phpAlternatif($php, $skala, $uDrift)];
        }

        $asal = static function (\Closure $ambil, ?float $y) use ($alternatif, $angka): ?string {
            foreach ($alternatif as [$nama, $alt]) {
                $x = $angka($ambil($alt));

                // Kosong/teks bukan bukti: sama(null, null) bernilai benar.
                if ($x !== null && $y !== null && self::sama($x, $y)) {
                    return $nama;
                }
            }

            return null;
        };

        $profil = $php['profil'];
        $desimal = [
            'titik_ukur' => $profil->desimalSertifikat(),
            'rata_rata' => $profil->desimalSertifikat(),
            'koreksi' => $profil->desimalSertifikat(),
            'ketidakpastian_diperluas' => $profil->desimalU95(),
            'faktor_cakupan_k' => $profil->desimalFaktorCakupan() ?? 2,
        ];

        $hasil = [];
        $catat = static function (?int $titik, string $kolom, mixed $a, mixed $b, string $jenis, ?string $penyimpangan = null) use (&$hasil): void {
            $hasil[] = [
                'titik_ke' => $titik, 'kolom' => $kolom, 'php' => $a, 'lembar' => $b, 'jenis' => $jenis,
                'status' => $penyimpangan === null ? 'beda' : 'tercatat', 'penyimpangan' => $penyimpangan,
            ];
        };

        foreach (array_keys($php['titik'] + $lembar['titik']) as $n) {
            $p = $php['titik'][$n] ?? null;
            $l = $lembar['titik'][$n] ?? null;

            if ($p === null || $l === null) {
                $catat($n, 'titik', $p === null ? 'tidak dihitung' : 'dihitung', $l === null ? 'tidak dihitung' : 'dihitung', 'titik');

                continue;
            }

            $l += $perKolom;

            foreach ($p as $kolom => $nilai) {
                $x = $angka($nilai);
                $y = $angka($l[$kolom] ?? null);
                $d = $desimal[$kolom] ?? null;
                $cetakBeda = $d !== null && $x !== null && $y !== null && number_format($x, $d, '.', '') !== number_format($y, $d, '.', '');

                if (self::sama($x, $y) && ! $cetakBeda) {
                    continue;
                }

                $penyimpangan = match (true) {
                    // PHP menahan penerbitan, master mencetak U tanpa lantai.
                    $kolom === 'ketidakpastian_diperluas' && $lantai && $x === null && $y !== null && self::sama((float) $angka($sesi['u95_hitung']) / 1000, $y) => self::LANTAI_CMC,
                    $kolom === 'ketidakpastian_diperluas' && $php['pra_identik'] && $x === null && $y !== null => self::PRA_IDENTIK,
                    // Selisih hilang bila PHP meniru master (F61 dan/atau drift).
                    default => $asal(static fn (array $alt): mixed => $alt[$kolom] ?? null, $y),
                };

                $catat($n, $kolom, $x, $y, $cetakBeda ? 'angka_cetak' : 'nilai', $penyimpangan);
            }
        }

        foreach (array_keys($php['budget'] + $lembar['budget']) as $sumber) {
            foreach (['u_baku', 'ci', 'vi'] as $kolom) {
                $x = $angka($php['budget'][$sumber][$kolom] ?? null);
                $y = $angka($lembar['budget'][$sumber][$kolom] ?? null);

                if (self::sama($x, $y)) {
                    continue;
                }

                $penyimpangan = $asal(static fn (array $alt): mixed => $alt['budget'][$sumber][$kolom] ?? null, $y);
                $catat(null, "budget.{$sumber}.{$kolom}", $x, $y, 'nilai', $penyimpangan);
            }
        }

        // Titik yang punya isian tetapi kosong di KEDUA sisi tidak boleh hilang diam-diam.
        foreach (array_diff($php['titik_mentah'], array_keys($php['titik'] + $lembar['titik'])) as $n) {
            $catat($n, 'titik', 'tidak dihitung', 'tidak dihitung', 'titik');
        }

        // Keputusan terbit: master terbit bila sel U95 sertifikatnya angka.
        $terbitLembar = $perKolom['ketidakpastian_diperluas'] !== null && $lembar['titik'] !== [];

        if ($php['terbit'] !== $terbitLembar) {
            $catat(null, 'keputusan_terbit', $php['terbit'] ? 'terbit' : 'ditahan', $terbitLembar ? 'terbit' : 'ditahan', 'keputusan', match (true) {
                $lantai && $terbitLembar => self::LANTAI_CMC,
                $php['pra_identik'] && $terbitLembar => self::PRA_IDENTIK,
                default => null,
            });
        }

        return $hasil;
    }

    /**
     * `F61 / total nominal terbesar` bila master memang memakai panjang lain,
     * yaitu `PERHITUNGAN!F61` = nilai keping pertama titik terakhir.
     *
     * @param  array<string, mixed>  $php
     */
    private function skalaF61(array $php, ?float $f61): ?float
    {
        $panjang = $php['titik'] === [] ? 0.0 : max(array_column($php['titik'], 'titik_ukur'));

        if ($f61 === null || $panjang <= 0.0 || self::sama($f61, $panjang) || ! self::sama($f61, $php['f61_master'])) {
            return null;
        }

        return $f61 / $panjang;
    }

    /**
     * Angka PHP dengan koefisien sensitivitas diskalakan dan/atau u drift diganti.
     *
     * @param  array<string, mixed>  $php
     * @return array<string, mixed>
     */
    private function phpAlternatif(array $php, float $skala, ?float $uDrift): array
    {
        $budget = array_map(static function (array $k) use ($skala, $uDrift): array {
            if (in_array($k['sumber'], ['suhu_ruang', 'koefisien_muai', 'selisih_suhu'], true)) {
                $k['ci'] *= $skala;
            }

            if ($uDrift !== null && $k['sumber'] === 'drift_standar') {
                $k['u'] = $uDrift;
            }

            return $k;
        }, $php['masukan_budget']);

        $agregat = (new GumCalculator)->agregasiBudget(array_map(
            static fn (array $k): array => ['u' => $k['u'], 'ci' => $k['ci'], 'vi' => $k['vi']],
            $budget,
        ));
        $u95 = $php['pita'] === null ? null : max($agregat['ketidakpastian_diperluas'], (float) $php['pita']['u95_um']);

        $alt = [
            'type_b' => sqrt(array_sum(array_map(
                static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
                array_filter($budget, static fn (array $k): bool => $k['distribusi'] !== 't-student'),
            ))) / 1000,
            'ketidakpastian_gabungan' => $agregat['ketidakpastian_gabungan'] / 1000,
            'derajat_kebebasan_efektif' => $agregat['derajat_kebebasan_efektif'],
            'faktor_cakupan_k' => $agregat['faktor_cakupan_k'],
            'ketidakpastian_diperluas' => $u95 === null ? null : $u95 / 1000,
            'budget' => [],
        ];

        foreach ($budget as $k) {
            $alt['budget'][$k['sumber']] = ['u_baku' => $k['u'], 'ci' => $k['ci'], 'vi' => $k['vi']];
        }

        return $alt;
    }

    public static function sama(?float $a, ?float $b): bool
    {
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }

        return abs($a - $b) <= self::TOLERANSI_RELATIF * max(abs($a), abs($b));
    }
}
