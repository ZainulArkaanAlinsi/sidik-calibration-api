<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\PistonVolumeCalculator as K;
use App\Services\Calibration\TabelStandarPistonVolume as Tabel;
use App\Support\Angka;
use App\Support\LogMetodeTekananPiston as LogMetode;
use App\Support\PenandaMetode;
use App\Support\PistonVolumeMentah as M;
use App\Support\StandarKedaluwarsa;
use App\Support\TataLetakSertifikat;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Induk ketiga alat PISTON VOLUME — Piston Pipette, Dispensett, Buret Digital
 * (lampiran LK-285-IDN no. 15, 16, 14), metode SIDIK-IK-CAL-0522, gravimetri
 * ISO 8655.
 *
 * ## Profil = nama lampiran, varian = workbook master
 *
 * Dua workbook (Fixed & Graduated) bukan dua jenis alat: pipet piston yang sama
 * bisa bervolume tetap atau dapat diatur. Jadi profil mengikuti nama lampiran
 * (kunci ke `equipments.nama_alat_kemampuan` dan pita CMC-nya), dan keluarga
 * dipilih teknisi per sesi lewat `spesifikasi_alat.piston.keluarga` — pola
 * Hydrometer (dua varian, toggle teknisi).
 *
 * ## Yang dicatat teknisi: massa KUMULATIF
 *
 * Kertas FM-0528/FM-0529 memungut M0..M10 — angka di timbangan yang terus
 * bertambah; sistem yang menghitung selisihnya. Satu digit salah di kolom ini
 * merusak DUA massa dengan arah berlawanan, rata-ratanya nyaris tidak berubah,
 * yang membengkak cuma STDEV. Karena itu kolom kumulatif wajib naik monoton
 * (diblokir), dan tabelnya membawa `kumulatif: true` supaya HP menampilkan
 * kolom selisih di sebelahnya.
 *
 * ## Pernyataan kesesuaian BELUM diterbitkan — dan itu disengaja
 *
 * Master Graduated mencetak `#N/A` di blok MPE & PASS/NOT PASS (G-4), master
 * Fixed tidak punya blok itu sama sekali (G-5), dan aturan keputusannya tidak
 * tertulis di mana pun (master simple acceptance; aturan lab 14 Jul guarded).
 * ISO/IEC 17025 §7.8.6.1: pernyataan kesesuaian cuma boleh terbit kalau aturan
 * keputusannya jelas — jadi [punyaToleransi] `false` (sama seperti Volumetric
 * Glassware), kolom `toleransi`/`keputusan` kosong, dan MPE beserta VONIS
 * USULAN-nya ditaruh di jejak audit (`kesesuaian`) supaya siap dipakai begitu
 * pertanyaan lab V-6 dijawab. Nominal yang tidak ada di tabel MPE ditulis
 * alasannya — tidak `#N/A`, tidak dikosongkan diam-diam.
 */
abstract class PistonVolumeProfile extends CalibrationProfile
{
    /**
     * Piston Pipette, Dispensett, dan Buret Digital membaca SATU tabel
     * (`tabel-standar-piston-volume.json`, master Fixed & Graduated yang
     * membawa tabel yang sama) — satu paket data acuan.
     */
    public function kodePaketAcuan(): string
    {
        return 'piston_volume';
    }

    public function namaPaketAcuan(): string
    {
        return 'Piston Volume (Piston Pipette, Dispensett, Buret Digital)';
    }

    /**
     * Skema `tabel-standar-piston-volume.json` untuk Studio Data Acuan — sama
     * untuk ketiga profil. Alamat dari `baca_tabel()` di
     * `docs/skrip/gen-tabel-standar-piston-volume.py` (peta sel
     * `database/data/peta-sel/piston_volume.json`, diverifikasi pada kedua
     * .xlsm asli).
     */
    public function skemaAcuan(): ?array
    {
        $kolom = static fn (string $kode, string $label, string $tipe, ?string $satuan, ?string $asal, bool $perlu = false): array => [
            'kode' => $kode,
            'label' => $label,
            'tipe' => $tipe,
            'satuan' => $satuan,
            'asal' => $asal,
            'perlu_konfirmasi' => $perlu,
        ];
        $lembar = static fn (string $kode, string $label, string $jalur, string $jenis, ?string $kunci, array $kol): array => [
            'kode' => $kode,
            'label' => $label,
            'jalur' => $jalur,
            'jenis' => $jenis,
            'kunci' => $kunci,
            'kolom' => $kol,
            'boleh_tambah_baris' => false,
        ];
        $cmc = static fn (string $jenis, string $label, string $k, int $n): array => $lembar("cmc_{$jenis}", "CMC {$label}", "cmc/{$jenis}", 'daftar', null, [
            $kolom('maks_ml', 'Kapasitas maks pita', 'bulat', 'ml', null),
            $kolom('nilai_ml', 'CMC', 'desimal', 'ml', "DATABASE!{$k}6:{$k}".(5 + $n)),
        ]);

        return [
            'skema_versi' => 1,
            'sumber_json' => 'tabel-standar-piston-volume.json',
            'lembar' => [
                $lembar('tanaka', 'Densitas air (Tanaka)', 'konstanta/tanaka', 'objek', null, [
                    $kolom('a1', 'a1', 'desimal', '°C', null),
                    $kolom('a2', 'a2', 'desimal', '°C', null),
                    $kolom('a3', 'a3', 'desimal', '°C²', null),
                    $kolom('a4', 'a4', 'desimal', '°C', null),
                    $kolom('a5', 'a5', 'desimal', 'kg/m³', null),
                ]),
                $lembar('konstanta', 'Konstanta metode', 'konstanta', 'objek', null, [
                    $kolom('densitas_anak_timbangan', 'Densitas anak timbangan', 'desimal', 'g/cm³', null),
                    $kolom('koefisien_muai', 'Koefisien muai', 'desimal', '/°C', null),
                    $kolom('u_operator', 'u operator', 'desimal', null, null, true),
                ]),
                $lembar('timbangan', 'Timbangan standar', 'timbangan', 'daftar', 'nomor', [
                    $kolom('nomor', 'Nomor', 'bulat', null, 'DATABASE!U13:U15'),
                    $kolom('nama', 'Nama', 'teks', null, 'DATABASE!V13:V15'),
                    $kolom('merk_tipe', 'Merek/tipe', 'teks', null, 'DATABASE!W13:W15'),
                    $kolom('nomor_seri', 'Nomor seri', 'teks', null, 'DATABASE!X13:X15'),
                    $kolom('tertelusur', 'Ketertelusuran', 'teks', null, 'DATABASE!Y13:Y15'),
                    $kolom('jatuh_tempo', 'Jatuh tempo', 'tanggal', null, 'DATABASE!Z13:Z15'),
                    $kolom('u95', 'U95', 'desimal', 'g', 'DATABASE!AB13:AB15'),
                    $kolom('resolusi', 'Resolusi', 'desimal', 'g', 'DATABASE!AD13:AD15'),
                    $kolom('stdev', 'Stdev', 'desimal', 'g', 'DATABASE!AE13:AE15'),
                ]),
                $lembar('termometer', 'Termometer standar', 'termometer', 'objek', null, [
                    $kolom('nama', 'Nama', 'teks', null, 'DATABASE!V16'),
                    $kolom('merk_tipe', 'Merek/tipe', 'teks', null, 'DATABASE!W16'),
                    $kolom('nomor_seri', 'Nomor seri', 'teks', null, 'DATABASE!X16'),
                    $kolom('tertelusur', 'Ketertelusuran', 'teks', null, 'DATABASE!Y16'),
                    $kolom('jatuh_tempo', 'Jatuh tempo', 'tanggal', null, 'DATABASE!Z16'),
                    $kolom('u95', 'U95', 'desimal', '°C', 'DATABASE!AB16'),
                ]),
                $lembar('sensor', 'Sensor suhu PRT PT100', 'sensor', 'objek', null, [
                    $kolom('nama', 'Nama', 'teks', null, null),
                    $kolom('jatuh_tempo', 'Jatuh tempo', 'tanggal', null, 'DATABASE!Z17'),
                    $kolom('u95', 'U95', 'desimal', '°C', 'DATABASE!AB17'),
                ]),
                $lembar('koreksi_meter_suhu', 'Koreksi meter suhu', 'koreksi_meter_suhu', 'daftar', 'indeks', [
                    $kolom('indeks', 'Titik', 'desimal', '°C', 'STANDARD KALIBRATOR!B10:B21'),
                    $kolom('koreksi', 'Koreksi', 'desimal', '°C', 'STANDARD KALIBRATOR!C10:C21'),
                ]),
                $lembar('koreksi_sensor_suhu', 'Koreksi sensor PT100', 'koreksi_sensor_suhu', 'daftar', 'indeks', [
                    $kolom('indeks', 'Titik', 'desimal', '°C', 'SENSOR PT100!D9:D15'),
                    $kolom('koreksi', 'Koreksi', 'desimal', '°C', 'SENSOR PT100!E9:E15'),
                ]),
                $cmc('buret_digital', 'Buret Digital', 'W', 2),
                $cmc('piston_pipette', 'Piston Pipette', 'Y', 3),
                $cmc('dispensett', 'Dispensette', 'AA', 3),
                $lembar('mpe_piston_pipette', 'MPE Piston Pipette', 'mpe/piston_pipette', 'daftar', 'nominal_ml', [
                    $kolom('nominal_ml', 'Nominal', 'desimal', 'ml', 'Tabel MPE!C4:C16'),
                    $kolom('mpe_ul', 'MPE', 'desimal', 'µl', 'Tabel MPE!D4:D16'),
                ]),
                $lembar('mpe_buret_digital', 'MPE Buret Digital', 'mpe/buret_digital', 'daftar', 'nominal_ml', [
                    $kolom('nominal_ml', 'Nominal', 'desimal', 'ml', 'Tabel MPE!B20:B27'),
                    $kolom('hand_driven_ul', 'MPE hand-driven', 'desimal', 'µl', 'Tabel MPE!C20:C27'),
                    $kolom('motor_driven_ul', 'MPE piston/motor-driven', 'desimal', 'µl', 'Tabel MPE!D20:D27'),
                ]),
                $lembar('mpe_dispensett', 'MPE Dispensette', 'mpe/dispensett', 'daftar', 'nominal_ml', [
                    $kolom('nominal_ml', 'Nominal', 'desimal', 'ml', 'Tabel MPE!B31:B47'),
                    $kolom('single_stroke_ul', 'MPE single stroke', 'desimal_kosong', 'µl', 'Tabel MPE!C31:C47'),
                    $kolom('multi_stroke_ul', 'MPE multi stroke', 'desimal', 'µl', 'Tabel MPE!D31:D47'),
                ]),
            ],
        ];
    }

    /**
     * Blok STANDARD kertas FM-0528/0529, plus Fujitsu FSR-A yang dipakai
     * workbook Graduated tapi TIDAK tercetak di kertas (pertanyaan lab V-4).
     */
    public const STANDARD_TERCETAK = [
        ['label' => 'Timbangan Excellent/HSEX1403752', 'cocok' => ['Electronic Balance Excellent', 'HSEX1403752']],
        ['label' => 'Timbangan Mettler Toledo/1129063525', 'cocok' => ['Analytical Balance', '1129063525']],
        ['label' => 'Timbangan Fujitsu FSR-A/SIDIK/134/2024', 'cocok' => ['Electronic Balance Fujitsu', 'SIDIK/134/2024']],
        ['label' => 'RTD Sensor/SH1/20', 'cocok' => ['PRT Pt-100', 'SH1/20']],
        ['label' => 'Temp. Calibrator Constant', 'cocok' => ['Temperature Calibrator Constant 40T']],
        ['label' => 'Temp. Calibrator Yokogawa', 'cocok' => ['Temperature Calibrator Yokogawa CA 150 Handy Cal', '23P1005']],
    ];

    /** Ketujuh unit, ikut `INPUT DATA!E23` master (TH-1..TH-7). */
    public const THERMOHYGRO_TERCETAK = ['TH-1', 'TH-2', 'TH-3', 'TH-4', 'TH-5', 'TH-6', 'TH-7'];

    public const KODE_METODE = 'SIDIK-IK-CAL-0522_Rev.5';

    /** Saklar B9A-8: MPE Dispensett dari nominal `persis` (bawaan) atau `terdekat_master` (`AI9`). */
    public const PARAMETER_MPE_NOMINAL = 'dispensett.mpe_nominal';

    /** Batas kewajaran selisih massa terhadap nominal (adendum OCR K-3). */
    public const BATAS_SELISIH_RELATIF = 0.2;

    private ?K $kalk = null;

    /** `piston_pipette` / `dispensett` / `buret_digital`. */
    abstract public function jenis(): string;

    /**
     * Timbangan dari centang Standard Used, bukan dropdown kedua.
     *
     * Nilainya nama di `tabel-standar-piston-volume.json` — yang kebetulan
     * sama dengan nama master pertama di `cocok` tiap baris timbangan.
     */
    public function kolomDariCentang(): array
    {
        $baris = [];

        foreach (self::STANDARD_TERCETAK as $b) {
            if (in_array($b['cocok'][0], Tabel::namaTimbangan(), true)) {
                $baris[] = ['cocok' => $b['cocok'], 'nilai' => $b['cocok'][0]];
            }
        }

        return [M::KUNCI_SESI.'.timbangan' => ['judul' => 'timbangan', 'baris' => $baris]];
    }

    /**
     * Pilihan sub-jenis yang menentukan kolom tabel MPE, atau `[]` kalau alat
     * ini tidak punya sub-jenis.
     *
     * @return list<array{nilai: string, label: string}>
     */
    abstract public function pilihanSubJenis(): array;

    public function besaran(): string
    {
        return 'volume';
    }

    public function kodeMetode(): ?string
    {
        return self::KODE_METODE;
    }

    public function kodeFormula(): string
    {
        return 'PISTON-VOLUME-'.strtoupper($this->kode());
    }

    public function versiRumus(): ?string
    {
        return LogMetode::versiTerakhir(LogMetode::PISTON);
    }

    /** Kunci saklar `parameter_metode` versi metode profil ini (`piston_volume.versi_metode`, `piston_pipette.versi_metode`). */
    public function kunciVersiMetode(): string
    {
        return $this->kode().'.versi_metode';
    }

    /**
     * Lepas tahan tahap 2 (keputusan pemilik 4 Des 2026): sesi yang memicu G-2/G-7/G-8 TIDAK lagi ditahan menunggu
     * V-7/V-11/V-12. Angkanya dipilih saklar [kunciVersiMetode] (bawaan `terbesar`: U95 = max(master, benar), V20
     * versi benar) dan titiknya diberi penanda "perlu dicek TM". Yang masih ditahan: daftar config (kelas dasar) dan
     * hasil tersimpan BASI (baris sebelum 4 Des dihitung `benar`); lepas lewat hitung ulang sesi.
     */
    public function penahanTerbit(CalibrationSession $sesi): array
    {
        $dariConfig = parent::penahanTerbit($sesi);

        if (! $sesi->exists) {
            return $dariConfig;
        }

        $kunci = $this->kunciVersiMetode();
        $sekarang = app(ParameterKeputusanMetode::class)->nilai($kunci, $sesi->tanggal_kalibrasi ?? now());

        return [...$dariConfig, ...$this->butirHasilBasiSaklar(
            $sesi,
            $kunci,
            static function (array $j) use ($sekarang): ?string {
                if (! isset($j['piston_budget'], $j['versi_master'])) {
                    return null;
                }

                $penanda = PenandaMetode::baca($j);

                if ($penanda !== null) {
                    return (string) $penanda['pilihan'];
                }

                // Baris sebelum 4 Des 2026: dihitung `benar`, tanpa penanda. Sesi yang memicu cacat yang dulu menahan
                // terbit (G-2/G-7/G-8) SELALU basi, walau angkanya sama: penanda dan `perlu_cek_tm` harus tertulis
                // lewat hitung ulang supaya terlihat di Studio (keputusan pemilik 4 Des 2026).
                if (LogMetode::menahanTerbit(LogMetode::PISTON, (array) ($j['penyimpangan_terpicu'] ?? [])) !== []) {
                    return 'benar_tanpa_penanda';
                }

                $u95Master = (float) $j['versi_master']['u95'];
                $u95Benar = (float) $j['piston_budget']['u95'];
                $v20Beda = abs((float) $j['versi_master']['V20_ml_titik_ini'] - (float) ($j['piston_rantai']['V20_ml'] ?? 0.0)) > 0.0;

                return match ($sekarang) {
                    'terbesar' => $u95Master > $u95Benar ? 'benar' : 'terbesar',
                    'master' => $u95Master !== $u95Benar || $v20Beda ? 'benar' : 'master',
                    default => 'benar',
                };
            },
        )];
    }

    public function butuhBlokPiston(): bool
    {
        return true;
    }

    /** Lihat docblock kelas: vonis menunggu aturan keputusan (V-6). */
    public function punyaToleransi(): bool
    {
        return false;
    }

    /** Volumetrik: kolom pertama `Nominal Value`, kedua `Actual Volume`, koreksi = V20 − Nominal. */
    public function judulKolomStandar(): string
    {
        return 'Nominal Value';
    }

    public function judulKolomUut(): string
    {
        return 'Actual Volume';
    }

    public function tandaKoreksiSertifikat(): int
    {
        return -1;
    }

    public function desimalSertifikat(): ?int
    {
        return 4;
    }

    /**
     * @param  array<string, mixed>  $konteksTitik
     */
    public function komponenBudget(
        CalibrationCapability $kemampuan,
        Equipment $equipment,
        Standard $standard,
        float $titikUkur,
        float $typeA,
        int $n,
        ?float $suhuRuang = null,
        array $konteksTitik = [],
    ): ?array {
        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array<string, mixed>>}
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        usort($titik, static fn (array $a, array $b): int => (int) $a['titik_ke'] <=> (int) $b['titik_ke']);

        $konteks = [];
        foreach ($titik as $t) {
            if (isset($t['konteks']['spesifikasi_alat'])) {
                $konteks = $t['konteks'];

                break;
            }
        }

        $blok = M::blokSesi($konteks['spesifikasi_alat'] ?? null);
        $semua = static fn (string $alasan): array => [
            'hitungan' => [],
            'belum_dihitung' => array_map(static fn (array $t): array => [
                'titik_ke' => (int) $t['titik_ke'],
                'alasan' => $alasan,
            ], $titik),
        ];

        $penghalang = $this->penghalangSesi($blok, $konteks, $titik);

        if ($penghalang !== null) {
            return $semua($penghalang);
        }

        $masukan = [
            'keluarga' => $blok['keluarga'],
            'jenis' => $this->jenis(),
            'sub_jenis' => $blok['sub_jenis'],
            'satuan' => $blok['satuan'],
            'kapasitas' => (float) $blok['kapasitas'],
            'timbangan' => $blok['timbangan'],
            'suhu_ruang' => [(float) $konteks['suhu_awal'], (float) $konteks['suhu_akhir']],
            'kelembaban' => [(float) $konteks['kelembaban_awal'], (float) $konteks['kelembaban_akhir']],
            'tekanan_udara' => [(float) $konteks['tekanan_awal'], (float) $konteks['tekanan_akhir']],
            'titik' => array_map(fn (array $t): array => [
                'label' => $blok['keluarga'] === K::FIXED ? 'TUNGGAL' : (M::LABEL_TITIK[(int) $t['titik_ke']] ?? (string) $t['titik_ke']),
                'nominal' => (float) $t['titik_ukur'],
                'kumulatif' => array_map('floatval', $t['konteks'][M::KONTEKS_KUMULATIF] ?? []),
                'suhu_air' => array_map('floatval', $t['konteks'][M::KONTEKS_SUHU_AIR] ?? []),
                'penguapan' => (float) ($blok['penguapan'][(int) $t['titik_ke']] ?? 0.0),
            ], $titik),
        ];

        try {
            $benar = $this->kalk()->hitungSesi($masukan, K::MODE_BENAR);
            $master = $this->kalk()->hitungSesi($masukan, K::MODE_MASTER);
        } catch (InvalidArgumentException $e) {
            return $semua($e->getMessage());
        }

        $temuanSesi = $this->temuanSesi($benar, $konteks);
        $terpicu = $this->kalk()->penyimpanganTerpicu($masukan);
        $kaliSatuan = (float) $benar['faktor_nominal'] === 1.0 ? 1.0 : 1000.0;
        // Saklar versi metode (lepas tahan 4 Des 2026). Bawaan `terbesar`: U95 = max(master, benar), V20 versi benar
        // (V20 master memakai sel tara-ulang yang salah, G-2/G-8). `master`: angka master seluruhnya. `benar`: perilaku
        // 28 Sep sampai 4 Des 2026.
        $kunciMetode = $this->kunciVersiMetode();
        $pilihan = app(ParameterKeputusanMetode::class)->nilai($kunciMetode);
        $u95Benar = (float) $benar['u95'];
        $u95Master = (float) $master['u95'];
        $sumberU = $pilihan === 'master' || ($pilihan === 'terbesar' && $u95Master > $u95Benar) ? 'master' : 'benar';
        $versiU = $sumberU === 'master' ? $master : $benar;
        $tahan = array_column(LogMetode::menahanTerbit(LogMetode::PISTON, $terpicu), 'kode');

        $uc = (float) $versiU['uc'] * $kaliSatuan;
        // Bagian Type A dari komponen massa: s/2 masuk sebagai U (k=2) lalu
        // dibagi 2 → s/4, dikali ci massa. Disimpan untuk jejak saja.
        $typeA = ((float) $versiU['maks_stdev'] / 4) * (float) $versiU['komponen'][0]['ci'] * $kaliSatuan;
        $u95 = $sumberU === 'master' ? $u95Master : $u95Benar;
        $sekarang = Carbon::now();
        $hitungan = [];

        foreach ($benar['per_titik'] as $i => $p) {
            $pv = $pilihan === 'master' ? $master['per_titik'][$i] : $p;
            $v20 = (float) $pv['V20'] * $kaliSatuan;
            $penanda = PenandaMetode::buat(
                $kunciMetode,
                $pilihan,
                $sumberU,
                $tahan === [] ? [] : [sprintf(
                    'Cacat master %s (pertanyaan TM V-7/V-11/V-12) belum dijawab; U95 memakai versi %s (saklar %s = %s)%s.',
                    implode(', ', $tahan),
                    $sumberU,
                    $kunciMetode,
                    $pilihan,
                    $pilihan === 'master' ? '' : '; V20 dihitung benar',
                )],
                [
                    'u95_master' => $u95Master,
                    'u95_benar' => $u95Benar,
                    'V20_master_ml' => (float) $master['per_titik'][$i]['V20'],
                    'V20_benar_ml' => (float) $p['V20'],
                    'penyimpangan_terpicu' => $terpicu,
                ],
            );
            $nominal = (float) $p['nominal'];
            $mpe = $this->mpeTitik($blok, (float) $p['nominal_ml'], $kaliSatuan);
            $error = $v20 - $nominal;

            $hitungan[] = [
                'titik_ke' => (int) $titik[$i]['titik_ke'],
                'titik_ukur' => $nominal,
                // `Actual Volume` = V20; `Correction` tercetak = V20 − Nominal
                // lewat `tandaKoreksiSertifikat() = -1` (pola Volumetric).
                'rata_rata' => $v20,
                'error' => $error,
                'koreksi' => -$error,
                'standar_deviasi' => (float) $p['stdev'],
                'jumlah_pengulangan' => count($p['m']),
                'type_a' => $typeA,
                'type_b_components' => [
                    ...$this->jejakAudit($benar, $master, $i, $mpe, $blok, $temuanSesi, abs($error), $u95, $terpicu),
                    PenandaMetode::KUNCI => $penanda,
                    'parameter_metode' => $this->jejakParameterMetode(),
                ],
                'type_b' => sqrt(max(0.0, $uc ** 2 - $typeA ** 2)),
                'ketidakpastian_gabungan' => $uc,
                'faktor_cakupan_k' => $versiU['k'],
                'derajat_kebebasan_efektif' => $versiU['veff'],
                'ketidakpastian_diperluas' => $u95,
                // Vonis TIDAK terbit sampai aturan keputusan dijawab (V-6);
                // MPE & vonis usulan ada di jejak `kesesuaian`.
                'toleransi' => null,
                'keputusan' => null,
                'metode' => self::KODE_METODE,
                'calculated_at' => $sekarang,
            ];
        }

        return ['hitungan' => $hitungan, 'belum_dihitung' => []];
    }

    /**
     * MPE dalam satuan alat, atau `null` — keluarga FIXED tidak memvonis (G-5),
     * dan nominal yang tidak ada di tabel sub-jenisnya tidak boleh diberi vonis.
     *
     * @param  array<string, mixed>  $blok
     */
    protected function mpeTitik(array $blok, float $nominalMl, float $kaliSatuan): ?float
    {
        if ($blok['keluarga'] !== K::GRADUATED) {
            return null;
        }

        // Saklar `dispensett.mpe_nominal` (B9A-8): `terdekat_master` = baris MPE bernominal terdekat seperti master
        // `AI9`; bawaan `persis` = hanya nominal yang ada di tabel. Hanya Dispensett; alat piston lain tak berubah.
        $mpeUl = $this->jenis() === Tabel::DISPENSETT
            && app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_MPE_NOMINAL) === 'terdekat_master'
            ? Tabel::mpeTerdekat($this->jenis(), $blok['sub_jenis'], $nominalMl)
            : Tabel::mpe($this->jenis(), $blok['sub_jenis'], $nominalMl);

        return $mpeUl === null ? null : $mpeUl / 1000 * $kaliSatuan;
    }

    /**
     * Yang MEMBLOKIR (bukan label) — prompt panduan §11 & Bagian VI:
     * blok sesi, keluarga, satuan, kapasitas, timbangan, sub-jenis (penentu
     * MPE), kondisi lingkungan termasuk TEKANAN UDARA (masuk ρ udara → V20),
     * jumlah titik, tepat 11 massa kumulatif & 2 suhu air per titik, kumulatif
     * naik monoton, dan standar (timbangan, termometer, sensor) belum lewat
     * jatuh tempo pada TANGGAL KALIBRASI.
     *
     * @param  array<string, mixed>|null  $blok
     * @param  array<string, mixed>  $konteks
     * @param  list<array<string, mixed>>  $titik
     */
    protected function penghalangSesi(?array $blok, array $konteks, array $titik): ?string
    {
        if ($blok === null) {
            return 'Sesi piston volume belum punya blok `spesifikasi_alat.'.M::KUNCI_SESI.'` — keluarga, satuan, '
                .'kapasitas, dan timbangan lahir di situ.';
        }

        if (! in_array($blok['keluarga'], [K::FIXED, K::GRADUATED], true)) {
            return 'Pilih keluarga alat: volume tetap (One Mark, FM-0528) atau dapat diatur (Graduated, FM-0529).';
        }

        if (! in_array($blok['satuan'], ['ml', 'µl'], true)) {
            return 'Satuan alat wajib ml atau µl (`Tabel_Satuan` master).';
        }

        if (($blok['kapasitas'] ?? 0.0) <= 0.0) {
            return 'Kapasitas alat wajib diisi dan lebih dari nol — dia yang memilih pita CMC.';
        }

        // Errata E-5: di luar SEMUA pita lampiran = di luar ruang lingkup
        // akreditasi. Dihitung pun, U95-nya lahir tanpa lantai CMC dan tetap
        // tercetak di bawah logo KAN — master menjawabnya "cek range" lalu
        // `MAX(U, "cek range")` = U polos (G-7).
        $kapasitasMl = (float) $blok['kapasitas'] * ($blok['satuan'] === 'µl' ? 0.001 : 1.0);

        if (Tabel::cmc($this->kode(), $kapasitasMl) === null) {
            $maks = Tabel::kapasitasMaksCmc($this->kode());

            return sprintf(
                'Kapasitas %s %s di luar semua pita CMC %s di lampiran LK-285-IDN%s. Sesi tidak dihitung: U95 tanpa '
                .'lantai CMC tidak boleh terbit sebagai kalibrasi terakreditasi (errata E-5).',
                rtrim(rtrim(number_format((float) $blok['kapasitas'], 6, ',', ''), '0'), ','),
                $blok['satuan'],
                $this->namaAlatKemampuan(),
                $maks === null ? '' : sprintf(' (terbesar %s ml)', rtrim(rtrim(number_format($maks, 6, ',', ''), '0'), ',')),
            );
        }

        if ($blok['timbangan'] === null || Tabel::timbangan($blok['timbangan']) === null) {
            return sprintf('Timbangan wajib dipilih dari tabel standar (%s).', implode(', ', Tabel::namaTimbangan()));
        }

        $pilihanSub = array_column($this->pilihanSubJenis(), 'nilai');

        if ($pilihanSub !== [] && ! in_array($blok['sub_jenis'], $pilihanSub, true)) {
            return sprintf('Sub-jenis %s wajib dipilih (%s) — dia menentukan tabel MPE.', $this->namaAlatKemampuan(), implode(' / ', $pilihanSub));
        }

        foreach (['suhu_awal', 'suhu_akhir', 'kelembaban_awal', 'kelembaban_akhir', 'tekanan_awal', 'tekanan_akhir'] as $k) {
            if (! isset($konteks[$k]) || $konteks[$k] === '' || ! is_numeric($konteks[$k])) {
                return sprintf(
                    'Kondisi lingkungan `%s` wajib diisi. Suhu, kelembaban, DAN tekanan udara (hPa) masuk rumus densitas '
                    .'udara, dan densitas udara masuk V20 — kertas FM-0528/0529 belum punya kotak tekanan (pertanyaan lab V-3).',
                    $k,
                );
            }
        }

        $wajib = $blok['keluarga'] === K::FIXED ? 1 : 3;

        if (count($titik) !== $wajib) {
            return $blok['keluarga'] === K::FIXED
                ? sprintf('Volume tetap cuma SATU titik (nominal alat); terisi %d.', count($titik))
                : sprintf('Graduated wajib TIGA titik (MIN, MID, MAX); terisi %d.', count($titik));
        }

        $tanggal = isset($konteks['tanggal_kalibrasi']) && $konteks['tanggal_kalibrasi'] !== null
            ? Carbon::parse($konteks['tanggal_kalibrasi'])->startOfDay()
            : null;

        foreach ($titik as $t) {
            $kum = $t['konteks'][M::KONTEKS_KUMULATIF] ?? [];
            $suhu = $t['konteks'][M::KONTEKS_SUHU_AIR] ?? [];
            $ke = (int) $t['titik_ke'];

            $celah = K::celahKumulatif((array) $kum, (string) $ke);

            if ($celah !== null) {
                return $celah;
            }

            if (! K::jumlahKumulatifDiterima((string) $blok['keluarga'], count($kum))) {
                return K::pesanJumlahKumulatif((string) $blok['keluarga'], (string) $ke, count($kum));
            }

            if (count($suhu) !== 2) {
                return sprintf('Titik %d wajib dua suhu air (awal & akhir); terisi %d.', $ke, count($suhu));
            }

            $retara = $blok['keluarga'] === K::GRADUATED && $blok['satuan'] === 'ml' && (float) end($kum) > 200;

            for ($i = 1; $i < count($kum); $i++) {
                if ((float) $kum[$i] < (float) $kum[$i - 1] && ! ($retara && in_array($i, [4, 7], true))) {
                    return sprintf(
                        'Titik %d: massa kumulatif M%d (%s) lebih kecil dari M%d (%s). Massa air di timbangan tidak '
                        .'mungkin berkurang — hampir pasti salah ketik/salah baca, dan kesalahannya menyembunyikan diri '
                        .'di rata-rata.',
                        $ke, $i, $kum[$i], $i - 1, $kum[$i - 1],
                    );
                }
            }

            if ((float) $t['titik_ukur'] <= 0.0) {
                return sprintf('Titik %d belum punya nominal.', $ke);
            }
        }

        // Saklar `standar.tahan_kedaluwarsa` (11 Des 2026): bawaan mati = tidak menahan; peringatannya
        // keluar dari [peringatanSesi].
        if ($tanggal !== null && StandarKedaluwarsa::menahan($tanggal)) {
            $lewat = $this->standarKedaluwarsa($blok, $tanggal)[0] ?? null;

            if ($lewat !== null) {
                return sprintf(
                    'Standar %s jatuh tempo %s, sebelum tanggal kalibrasi %s. Perbarui data sertifikat standarnya '
                    .'di tabel referensi dulu — memakai standar yang lewat masa berlakunya menerbitkan sertifikat '
                    .'yang ketelusurannya putus.',
                    $lewat['nama'], $lewat['jatuh_tempo'], $tanggal->toDateString(),
                );
            }
        }

        return null;
    }

    /**
     * Standar tabel acuan (timbangan terpilih + termometer) yang jatuh tempo SEBELUM `$tanggal`, urut seperti
     * penjaga lama (timbangan dulu).
     *
     * @param  array<string, mixed>  $blok
     * @return list<array{nama: string, jatuh_tempo: string}>
     */
    protected function standarKedaluwarsa(array $blok, Carbon $tanggal): array
    {
        $standar = [
            'Timbangan '.$blok['timbangan'] => Tabel::timbangan($blok['timbangan'])['jatuh_tempo'] ?? null,
            'Termometer '.(Tabel::termometer()['merk_tipe'] ?? '') => Tabel::termometer()['jatuh_tempo'] ?? null,
        ];

        $lewat = [];

        foreach ($standar as $nama => $jatuhTempo) {
            if ($jatuhTempo !== null && $tanggal->gt(Carbon::parse($jatuhTempo))) {
                $lewat[] = ['nama' => (string) $nama, 'jatuh_tempo' => (string) $jatuhTempo];
            }
        }

        return $lewat;
    }

    /**
     * Standar tabel acuan yang kedaluwarsa pada tanggal kalibrasi, saat saklar `standar.tahan_kedaluwarsa` MATI
     * (bawaan): sesi tetap dihitung, penyetuju melihat peringatan `standar_kedaluwarsa`.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $blok = M::blokSesi($sesi->spesifikasi_alat);

        if ($blok === null || $sesi->tanggal_kalibrasi === null || ($blok['timbangan'] ?? null) === null) {
            return [];
        }

        $tanggal = Carbon::parse($sesi->tanggal_kalibrasi)->startOfDay();

        if (StandarKedaluwarsa::menahan($tanggal)) {
            return [];
        }

        return array_map(
            static fn (array $s): array => StandarKedaluwarsa::peringatan($s['nama'], $s['jatuh_tempo'], $tanggal->toDateString()),
            $this->standarKedaluwarsa($blok, $tanggal),
        );
    }

    /**
     * Peringatan — terlihat, tidak memblokir (ambang dari adendum OCR K-3; angka
     * pastinya keputusan metode, pertanyaan lab V-8).
     *
     * @param  array<string, mixed>  $h
     * @param  array<string, mixed>  $konteks
     * @return list<string>
     */
    protected function temuanSesi(array $h, array $konteks): array
    {
        $temuan = [];

        foreach ($h['per_titik'] as $p) {
            $nominalG = (float) $p['nominal_ml'];

            // Isian lapangan tak penuh (keputusan pemilik 14 Okt 2026): dihitung
            // dari pemindahan yang ada, tapi penyetuju harus melihatnya.
            if (count($p['m']) < K::PEMINDAHAN) {
                $temuan[] = sprintf(
                    'Titik %s hanya %d dari %d pemindahan (M0..M%d) — rata-rata & STDEV dihitung dari yang ada.',
                    $p['label'], count($p['m']), K::PEMINDAHAN, count($p['m']),
                );
            }

            foreach ($p['m'] as $i => $mi) {
                if ($nominalG > 0 && abs($mi - $nominalG) > self::BATAS_SELISIH_RELATIF * $nominalG) {
                    $temuan[] = sprintf(
                        'Titik %s pemindahan ke-%d = %s g, lebih dari ±20%% nominal %s ml — cek kolom kumulatif M%d/M%d.',
                        $p['label'], $i + 1, round($mi, 6), $p['nominal_ml'], $i, $i + 1,
                    );

                    break;
                }
            }

            foreach ($p['t_terkoreksi'] as $t) {
                if ($t < 15 || $t > 35) {
                    $temuan[] = sprintf('Titik %s suhu air %s °C di luar 15–35 °C — salah baca atau salah kolom?', $p['label'], round($t, 3));

                    break;
                }
            }
        }

        foreach (['tekanan_awal', 'tekanan_akhir'] as $k) {
            $v = (float) $konteks[$k];

            if ($v < 900 || $v > 1100) {
                $temuan[] = sprintf('Tekanan udara %s hPa di luar 900–1100 hPa (Bandung ≈930) — salah digit?', $v);
            }
        }

        return $temuan;
    }

    /**
     * @param  array<string, mixed>  $benar
     * @param  array<string, mixed>  $master
     * @param  array<string, mixed>  $blok
     * @param  list<string>  $temuanSesi
     * @param  list<string>  $terpicu  kode log metode yang mengubah angka sesi ini
     * @return array<string, mixed>
     */
    protected function jejakAudit(
        array $benar,
        array $master,
        int $i,
        ?float $mpe,
        array $blok,
        array $temuanSesi,
        float $deviasiMutlak,
        float $u95,
        array $terpicu = [],
    ): array {
        $p = $benar['per_titik'][$i];

        return [
            'komponen' => $benar['komponen'],
            'piston_rantai' => [
                'keluarga' => $benar['keluarga'],
                'label' => $p['label'],
                'kumulatif' => $p['kumulatif'],
                'selisih' => $p['m'],
                'selisih_terkoreksi_penguapan' => $p['m_terkoreksi'],
                'm_rata' => $p['m_rata'],
                'stdev' => $p['stdev'],
                'indeks_suhu' => $p['indeks_suhu'],
                'koreksi_meter' => $p['koreksi_meter'],
                'koreksi_sensor' => $p['koreksi_sensor'],
                't_terkoreksi' => $p['t_terkoreksi'],
                't_rata' => $p['t_rata'],
                'rho_air' => $p['rho_air'],
                'rho_udara' => $benar['rho_udara'],
                'V20_ml' => $p['V20'],
                'deviasi_ml' => $p['deviasi'],
                'deviasi_ul' => $p['deviasi_ul'],
            ],
            'piston_budget' => [
                'acuan_ci' => $benar['acuan'],
                'U_massa' => $benar['U_massa'],
                'U_suhu' => $benar['U_suhu'],
                'U_densitas_air' => $benar['U_rho'],
                'uc_ml' => $benar['uc'],
                'v_eff' => $benar['veff'],
                'df_inverse_t' => $benar['df'],
                // `k` PENUH — master Graduated & Fixed mencetaknya tanpa
                // pembulatan, sementara kolom `faktor_cakupan_k` cuma 2 desimal.
                'k' => $benar['k'],
                'u_hitung_ml' => $benar['U'],
                'cmc_ml' => $benar['cmc'],
                'u95' => $benar['u95'],
                'lantai_cmc_menang' => $benar['cmc'] !== null && $benar['cmc'] > $benar['U'],
                'di_luar_lampiran' => $benar['cmc'] === null,
            ],
            'kesesuaian' => [
                'diterbitkan' => false,
                'mpe' => $mpe,
                'vonis_usulan_guarded' => $mpe === null ? null : ($deviasiMutlak + $u95 <= $mpe ? 'PASS' : 'FAIL'),
                'vonis_usulan_simple' => $mpe === null ? null : ($deviasiMutlak <= $mpe ? 'PASS' : 'NOT PASS'),
                'aturan' => 'BELUM diterbitkan: aturan keputusan menunggu pertanyaan lab V-6 (master simple '
                    .'acceptance; aturan lab 14 Jul guarded acceptance).',
                'alasan_tanpa_vonis' => $mpe !== null ? null : ($blok['keluarga'] === K::FIXED
                    ? 'Master Fixed tidak punya blok pernyataan kesesuaian (G-5, pertanyaan V-5).'
                    : 'MPE tidak tersedia untuk nominal ini di tabel sub-jenisnya — hubungi Technical Manager.'),
            ],
            'versi_master' => [
                'keterangan' => 'Angka kalau cacat master G-2/G-8/G-9/G-7 DITIRU. Selisih > 0 cuma kalau cacatnya terpicu.',
                'u_hitung_ml' => $master['U'],
                'u95' => $master['u95'],
                'cmc_ml' => $master['cmc'],
                'U_densitas_air' => $master['U_rho'],
                'V20_ml_titik_ini' => $master['per_titik'][$i]['V20'],
            ],
            // Versi rumus yang BENAR-BENAR menghitung baris ini — diadu
            // `CalibrationValidator` ke versi formula yang distempelkan.
            'versi_rumus' => LogMetode::stempel(LogMetode::PISTON),
            // Kode log metode yang BENAR-BENAR mengubah angka sesi ini —
            // dibaca `penahanTerbit()` dari hasil tersimpan.
            'penyimpangan_terpicu' => $terpicu,
            'penyimpangan_master' => array_filter([
                'g9_densitas_air' => $benar['keluarga'] === K::GRADUATED
                    ? 'Graduated `P87 = (SQRT(P86^2)+(H87^2))` — kurung salah; dihitung √(P86² + H87²). Pertanyaan V-9.'
                    : null,
                'g7_pita_cmc' => '`J48` memakai batas pita bilangan bulat (celah 1–2, 5–6 ml → "cek range" → tanpa lantai CMC); '
                    .'di sini pitanya kontinu. Pertanyaan V-7.',
                'metode_beda_antar_master' => 'Densitas air Fixed ÷2 / Graduated ÷√3; suhu air Fixed ÷√3 / Graduated ÷2 — '
                    .'ditiru per master (pertanyaan V-10).',
            ], static fn (?string $x): bool => $x !== null),
            'temuan_sesi' => $temuanSesi,
        ];
    }

    protected function kalk(): K
    {
        return $this->kalk ??= new K;
    }

    // ---- Bentuk lembar SERTIFIKAT master (K-50-15) -------------------------
    //
    // Dua master aktif Studio: `Master Olah Data_Fixed Piston Volume` (id 160)
    // dan `Master Olah Data_Graduated Piston Volume` (id 164). Lembarnya dipilih
    // KELUARGA sesi (`spesifikasi_alat.piston.keluarga`), bukan profil — sama
    // dengan hitungannya (docblock kelas). Hanya bentuk cetak; tidak satu
    // nilai pun dihitung ulang.

    /**
     * Suhu dasar volume yang dicetak `160!E18:N18` / `164!E18:N18` "Suhu Dasar
     * Volume : 20 0C" (`L18 = 'INPUT DATA'!E16`/`E17` = 20). Angka yang sama
     * dengan suku `(t − 20)` muai termal di `PistonVolumeCalculator` (V20).
     */
    public const SUHU_DASAR_VOLUME = 20.0;

    /** Kunci `header_tambahan` kotak `Class/Permitted Error` (`160!O14`). */
    public const KEPALA_KELAS_TOLERANSI = 'kelas_toleransi';

    /** Isi sel master `INPUT DATA!I16`/`I17` selama tak diketik. */
    public const KELAS_TOLERANSI_KOSONG = '- /± -';

    /**
     * Timpaan bentuk mayoritas, sama di 160 & 164:
     *
     * - label lingkungan `Environmental Condition` (`O11`);
     * - kalimat `k` `160!E23` / `164!E25` "The uncertainty is taken at a
     *   convidence level 95 % and coverage factor (k) = " — huruf kecil ikut
     *   master, salah ketik "convidence" TIDAK ditiru (G4);
     * - `160!G45` / `164!G47` "------------------ End of Certificate
     *   ------------------".
     *
     * Kotak kepala `Class/Permitted Error` (`160!O14:U14`, `164!O14:U14`)
     * dipasang sejak Tahap B2 (sebelumnya ditahan: sesi piston tak punya
     * field-nya). Isi master `T14 = 'INPUT DATA'!I16` (Fixed) / `I17`
     * (Graduated) adalah TEKS YANG DIKETIK lab, dan sel itu sendiri berisi
     * `- /± -` selama tak diisi, lalu satuan `U14 = 'INPUT DATA'!J16` (Fixed) / `J17`
     * (Graduated), keduanya `= G15` (satuan kapasitas). Dicetak persis itu: isian teknisi
     * (`spesifikasi_alat.piston.kelas_toleransi`) atau `- /± -` bila kosong
     * — bawaan master sendiri, bukan karangan. Pertanyaan lab Tahap B2 no. 2.
     * Kotak ditaruh di kolom kanan baris terakhir grid kepala (sebelahan
     * Technician ID), cara yang sama dengan Volumetrik.
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        $tataLetak = parent::tataLetakSertifikat($sesi);

        $kepala = array_map(
            static fn (array $baris): array => array_map(
                static fn (?array $sel): ?array => ($sel['kunci'] ?? null) === 'env_condition'
                    ? [...$sel, 'label' => 'Environmental Condition']
                    : $sel,
                $baris,
            ),
            $tataLetak['kepala'],
        );
        $kelas = ['kunci' => self::KEPALA_KELAS_TOLERANSI, 'label' => 'Class/Permitted Error'];
        $terakhir = array_key_last($kepala);

        if ($kepala[$terakhir][1] === null) {
            $kepala[$terakhir][1] = $kelas;
        } else {
            $kepala[] = [null, $kelas];
        }

        $tataLetak['kepala'] = $kepala;

        return [
            ...$tataLetak,
            'kalimat_k' => 'The uncertainty is taken at a confidence level 95 % and coverage factor (k)',
            'akhir_sertifikat' => '------------------ End of Certificate ------------------',
        ];
    }

    /**
     * `160!T14:U14` / `164!T14:U14` = teks kelas/toleransi yang diketik +
     * satuan kapasitas (`U14 = INPUT DATA!J16` Fixed / `J17` Graduated): `- /± - ml`. Kuncinya selalu ada
     * karena sel kepala di [tataLetakSertifikat] menyebutnya.
     *
     * @return array<string, string|null>
     */
    public function isiTambahanKepala(CalibrationSession $sesi): array
    {
        $blok = is_array($sesi->spesifikasi_alat) && is_array($sesi->spesifikasi_alat[M::KUNCI_SESI] ?? null)
            ? $sesi->spesifikasi_alat[M::KUNCI_SESI]
            : [];
        $ketik = trim((string) ($blok['kelas_toleransi'] ?? ''));
        $satuan = trim((string) ($blok['satuan'] ?? '')) ?: ($sesi->equipment?->satuan ?: 'ml');

        return [self::KEPALA_KELAS_TOLERANSI => ($ketik === '' ? self::KELAS_TOLERANSI_KOSONG : $ketik).' '.$satuan];
    }

    /**
     * `E18:N18` "Suhu Dasar Volume : 20 °C", di antara `Calibration Report :`
     * dan judul kolom tabel hasil. Master menulis "0C" (o kecil sebagai tanda
     * derajat) — dicetak `°C`, seperti Volumetrik.
     *
     * @return list<array<string, mixed>>
     */
    public function catatanSertifikat(CalibrationSession $sesi): array
    {
        return [[
            'posisi' => TataLetakSertifikat::POSISI_ATAS_HASIL,
            'tabel' => [['Suhu Dasar Volume', ':', Angka::nilaiStandar(self::SUHU_DASAR_VOLUME, 2).' °C']],
        ]];
    }

    /**
     * Format sel tabel hasil per master keluarga:
     *
     * - Fixed (`160`): Nominal Value `E21` `0`, Actual Volume `N21` &
     *   Correction `S21` `0.0000`, U95 `Q22` `0.000`, k `V23` `0`;
     * - Graduated (`164`): `E21:S23` `0.00` ketiga kolom, U95 `Q24` `0.00`,
     *   k `V25` `0`.
     *
     * Keluarga belum diisi → `[]` (aturan lama `desimalSertifikat`). Hanya
     * cetak; nilai snapshot tetap presisi penuh.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        return match (M::blokSesi($sesi->spesifikasi_alat)['keluarga'] ?? null) {
            K::FIXED => ['standar' => '0', 'uut' => '0.0000', 'koreksi' => '0.0000', 'u95' => '0.000', 'k' => '0'],
            K::GRADUATED => ['standar' => '0.00', 'uut' => '0.00', 'koreksi' => '0.00', 'u95' => '0.00', 'k' => '0'],
            default => [],
        };
    }

    /**
     * Tekanan udara di kondisi lingkungan: `160!U13` / `164!U13` =
     * `PERHITUNGAN!G18`/`G19` = `AVERAGE` tekanan awal & akhir BACAAN (tanpa
     * koreksi, format `0`). Nilai yang sama yang masuk hitungan densitas udara
     * ([hitungPerGrup] `tekanan_udara`).
     */
    public function tekananEnvSertifikat(CalibrationSession $sesi): ?float
    {
        $terisi = array_values(array_filter(
            [$sesi->tekanan_awal, $sesi->tekanan_akhir],
            static fn ($p): bool => $p !== null,
        ));

        return $terisi === [] ? null : array_sum(array_map('floatval', $terisi)) / count($terisi);
    }

    /** @return array<string, mixed> */
    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        return $this->isiPilihanThermohygro(
            $this->tautkanStandarTercetak($this->rangkaLembar(), $equipment),
            $equipment,
        );
    }

    /** @return array<string, mixed> */
    protected function rangkaLembar(): array
    {
        $sub = $this->pilihanSubJenis();
        $identitas = [
            $this->field('equipment_id', 'Pilih Alat', 'pilihan', sumber: 'master_alat'),
            $this->field('alat_model', 'Model/Type', 'teks'),
            $this->field('alat_merk', 'Manufacture', 'teks'),
            $this->field('alat_serial_number', 'Serial Number', 'teks'),
            $this->field('spesifikasi_alat.'.M::KUNCI_SESI.'.keluarga', 'Keluarga alat', 'pilihan', pilihan: [
                ['nilai' => K::FIXED, 'label' => 'Volume tetap — One Mark (FM-0528)'],
                ['nilai' => K::GRADUATED, 'label' => 'Dapat diatur — Graduated (FM-0529)'],
            ], ekstra: ['mempengaruhi_ketidakpastian' => true]),
            $this->field('spesifikasi_alat.'.M::KUNCI_SESI.'.kapasitas', 'Capacity', 'angka',
                ekstra: ['mempengaruhi_ketidakpastian' => true]),
            $this->field('spesifikasi_alat.'.M::KUNCI_SESI.'.satuan', 'Satuan', 'pilihan', pilihan: ['ml', 'µl']),
            // `INPUT DATA!I16`/`I17` master "Class/Tolerance" — teks bebas yang
            // dicetak di kotak Class/Permitted Error sertifikat; kosong = `- /± -`.
            $this->field('spesifikasi_alat.'.M::KUNCI_SESI.'.kelas_toleransi', 'Class/Tolerance', 'teks'),
        ];

        if ($sub !== []) {
            $identitas[] = $this->field('spesifikasi_alat.'.M::KUNCI_SESI.'.sub_jenis', 'Sub-jenis', 'pilihan',
                pilihan: $sub, ekstra: ['mempengaruhi_ketidakpastian' => true]);
        }

        $baris = array_map(
            static fn (int $n): array => ['nomor' => $n, 'titik_ukur' => null, 'label' => [1 => 'Titik 1 / MIN', 2 => 'MID', 3 => 'MAX'][$n]],
            [1, 2, 3],
        );

        return [
            'kode_dokumen' => 'SIDIK-FM-CAL-0529_Rev.3',
            'kode_metode' => self::KODE_METODE,
            'nomor_lingkup' => 'LK-285-IDN',
            'judul' => 'Calibration Worksheet - Piston Volume',
            'jumlah_pengulangan' => K::PEMINDAHAN,
            'semua_kolom_opsional' => false,
            'catatan_pengisian' => 'Tulis massa KUMULATIF di timbangan (M0 = tara, M1..M10 sesudah tiap pemindahan) — '
                .'sistem yang menghitung selisihnya. Volume tetap: isi Titik 1 saja. Graduated: isi MIN, MID, MAX, '
                .'masing-masing dengan suhu air awal & akhirnya. Tekanan udara (hPa) WAJIB: masuk densitas udara.',
            'budget_ketidakpastian' => [
                'tersedia' => true,
                'sumber' => 'Master Olah Data Fixed/Graduated Piston Volume, PERHITUNGAN & PERHITUNGAN U95%',
                'catatan' => 'Tujuh komponen dengan koefisien sensitivitas turunan parsial V20, k dari t-Student dengan '
                    .'v_eff dipotong ke bawah, lantai CMC lampiran LK-285-IDN.',
            ],
            'bagian' => [
                ['kode' => 'identitas_alat', 'halaman' => 1, 'judul' => 'Equipment Identity', 'field' => $identitas],
                [
                    'kode' => 'pemilik',
                    'halaman' => 1,
                    'judul' => 'Owner',
                    'field' => [
                        $this->field('pemilik_nama', 'Name', 'teks'),
                        $this->field('pemilik_alamat', 'Address', 'teks_panjang'),
                        $this->field('suhu_awal', 'Env. Condition — First (°C)', 'angka', satuan: '°C'),
                        $this->field('suhu_akhir', 'Env. Condition — End (°C)', 'angka', satuan: '°C'),
                        $this->field('kelembaban_awal', 'Env. Condition — First (%RH)', 'angka', satuan: '%RH'),
                        $this->field('kelembaban_akhir', 'Env. Condition — End (%RH)', 'angka', satuan: '%RH'),
                        $this->field('tekanan_awal', 'Tekanan Udara — First (hPa)', 'angka', satuan: 'hPa',
                            ekstra: ['mempengaruhi_ketidakpastian' => true]),
                        $this->field('tekanan_akhir', 'Tekanan Udara — End (hPa)', 'angka', satuan: 'hPa',
                            ekstra: ['mempengaruhi_ketidakpastian' => true]),
                        $this->field('lokasi', 'Location', 'pilihan', pilihan: [
                            ['nilai' => 'lab', 'label' => 'Inlab'],
                            ['nilai' => 'onsite', 'label' => 'Insitu'],
                        ]),
                        $this->field('room_id', 'Ruangan (Inlab)', 'pilihan', sumber: 'master_ruangan', tampilKalau: self::TAMPIL_KALAU_INLAB),
                        $this->field('lokasi_nama', 'Nama Tempat (Insitu)', 'teks', tampilKalau: self::TAMPIL_KALAU_INSITU),
                        $this->field('thermohygro_standard_id', 'Thermohygro Used', 'pilihan', sumber: 'master_thermohygro'),
                    ],
                ],
                [
                    'kode' => 'usage_check',
                    'halaman' => 1,
                    'judul' => 'Standar Used',
                    'baris' => static::STANDARD_TERCETAK,
                    // Timbangan lahir dari baris yang dicentang — lihat
                    // `kolomDariCentang()`. Dropdown keduanya dicabut 6 Okt 2026.
                    'field' => [],
                ],
                [
                    'kode' => 'hasil',
                    'halaman' => 2,
                    'judul' => 'Reading of Weighing Result',
                    'field' => [],
                    'tabel' => [
                        [
                            'tahap' => 'sesudah_adjustment',
                            'grup' => M::PERAN_KUMULATIF,
                            'offset_kunci' => 1000,
                            'judul' => 'Weight of Content — massa KUMULATIF (gram)',
                            'judul_nilai' => 'Nominal UUT',
                            'judul_pengulangan' => 'M',
                            'titik_bisa_diubah' => false,
                            'simpan_ke' => 'measurements[].'.M::PERAN_KUMULATIF,
                            // HP menampilkan kolom SELISIH M_i − M_{i−1} di
                            // sebelahnya — itu yang membuat salah ketik terlihat
                            // waktu mengetik (adendum OCR K-1).
                            'kumulatif' => true,
                            'baris' => $baris,
                            'kolom' => [['kode' => 'pembacaan', 'label' => 'Massa (g)', 'tipe' => 'angka']],
                            'pengulangan' => range(1, K::PEMINDAHAN + 1),
                            'pengulangan_arah' => array_map(
                                static fn (int $i): array => ['ke' => $i + 1, 'label' => 'M'.$i],
                                range(0, K::PEMINDAHAN),
                            ),
                        ],
                        [
                            'tahap' => 'sesudah_adjustment',
                            'grup' => M::PERAN_SUHU_AIR,
                            'offset_kunci' => 2000,
                            'judul' => 'Suhu Air Destilasi (°C)',
                            'judul_nilai' => 'Nominal UUT',
                            'judul_pengulangan' => 'Suhu',
                            'titik_bisa_diubah' => false,
                            'simpan_ke' => 'measurements[].'.M::PERAN_SUHU_AIR,
                            'baris' => $baris,
                            'kolom' => [['kode' => 'pembacaan', 'label' => 'Suhu (°C)', 'tipe' => 'angka']],
                            'pengulangan' => [1, 2],
                            'pengulangan_arah' => [['ke' => 1, 'label' => 'Awal'], ['ke' => 2, 'label' => 'Akhir']],
                        ],
                    ],
                ],
                [
                    'kode' => 'penutup',
                    'halaman' => 2,
                    'judul' => 'Catatan & Tanda Tangan',
                    'field' => [
                        $this->field('catatan_teknisi', 'Catatan', 'teks_panjang'),
                        $this->field('teknisi.nama', 'Calibrated by', 'teks', sumber: 'otomatis'),
                        $this->field('reviewer.nama', 'Checked by', 'teks', sumber: 'otomatis'),
                    ],
                ],
            ],
        ];
    }

    /**
     * Cloud OCR mati; jalur lokal (kunci sel sebelum baca) — kolom kumulatif &
     * tiga blok berdampingan Graduated paling rawan salah-kolom. Adendum §3.
     *
     * @return array{kolom_suhu: bool, standar_di_baris: bool, didukung: bool, lokal: bool}
     */
    public function bentukPindaiFoto(): array
    {
        return ['kolom_suhu' => false, 'standar_di_baris' => false, 'didukung' => false, 'lokal' => true];
    }
}
