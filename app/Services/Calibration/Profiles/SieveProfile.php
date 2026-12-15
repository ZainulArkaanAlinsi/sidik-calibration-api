<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Standard;
use App\Services\Calibration\SieveCalculator;
use App\Services\Calibration\TabelStandarSieve;
use App\Support\SieveMentah;
use App\Support\TataLetakSertifikat;
use Carbon\Carbon;

/**
 * Lembar & hitungan **Sieve Mesh** — lampiran akreditasi LK-285-IDN no. 33
 * ("Sieve": 45–4000 µm U 4,33 µm; 4–100 mm U 0,02 mm), metode
 * SIDIK-IK-CAL-0526, kertas SIDIK-FM-CAL-0536 Rev.2.
 *
 * Workbook master `Master Olah Data_Sieve Mesh.xlsm` (ber-password);
 * angkanya dijaga `SieveMasterTest` komponen demi komponen di ketiga budget.
 * Rumus, penyimpangan yang ditiru, dan yang dihitung benar ada di docblock
 * [SieveCalculator].
 *
 * ## Tiga grup, bukan seratus titik
 *
 * Satu sesi = sampai 100 opening × (warp, weft, Ø kawat), tapi ketidakpastian
 * dan vonisnya lahir per PARAMETER. Jadi `titik_ke` 1/2/3 = warp/weft/kawat —
 * lihat [SieveMentah]. `komponenBudget()` memulangkan `null` karena bentuk per
 * titik memang tidak ada.
 *
 * ## Tabel opening lewat `spesifikasi_alat`, bukan `measurements[]`
 *
 * Kertasnya satu tabel: tiap baris SATU opening dengan tiga kolom (Wrap x',
 * Weft y', Ø Kawat), dua blok × 15 baris. Di HP itu satu `tabel` berbaris
 * opening dan berkolom tiga — dikirim sebagai cerminan tabel lewat
 * `simpan_ke: spesifikasi_alat.sieve.opening`. Jalur `measurements[]` tidak
 * dipakai karena dua hal: tiap baris akan jadi satu "titik" ber-`titik_ukur`
 * wajib yang artinya cuma nomor opening, dan `measurements` dibatasi 60
 * sementara ASTM E11 meminta sampai 100 opening. Yang MENULIS
 * `raw_measurements` controller (`susunBlokSieve`), dan hitung ulang membaca
 * `raw_measurements` — cerminan di `spesifikasi_alat` cuma bahan lembar.
 *
 * ## Vonis
 *
 * Guarded acceptance (keputusan proyek 14 Jul): warp/weft PASS kalau
 * `|deviasi| + U ≤ Y` DAN simpangan baku ≤ batas; kawat PASS kalau Ø
 * terkoreksi di dalam [min, max]. Vonis versi master (tanpa U, tanpa koreksi
 * standar) ikut di jejak audit.
 */
class SieveProfile extends CalibrationProfile
{
    use SertifikatDimensi;

    /**
     * Skema `tabel-standar-sieve.json` untuk Studio Data Acuan. Alamat dari
     * `docs/skrip/gen-tabel-standar-sieve.py` (peta sel
     * `database/data/peta-sel/sieve.json`, diverifikasi pada CSV dan .xlsm
     * asli). `tanda` Tabel_MPE bukan data — diturunkan `TabelStandarSieve::tanda()`.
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
        $K = 'STANDAR_KALIBRATOR';
        $standar = static fn (string $kode, string $label, int $b, string $res): array => $lembar("standar_{$kode}", $label, "standar/{$kode}", 'objek', null, [
            $kolom('nama', 'Nama', 'teks', null, "DATABASE!S{$b}"),
            $kolom('merk_tipe', 'Merek/tipe', 'teks', null, "DATABASE!T{$b}"),
            $kolom('seri', 'Nomor seri', 'teks', null, "DATABASE!U{$b}"),
            $kolom('traceability', 'Ketertelusuran', 'teks', null, "DATABASE!V{$b}"),
            $kolom('tanggal_kalibrasi', 'Tanggal kalibrasi', 'tanggal', null, "DATABASE!W{$b}"),
            $kolom('interval_tahun', 'Interval', 'bulat', 'tahun', "DATABASE!X{$b}"),
            $kolom('berlaku_sampai', 'Berlaku sampai', 'tanggal', null, "DATABASE!Y{$b}"),
            $kolom('resolusi_mm', 'Resolusi', 'desimal', 'mm', "{$K}!{$res}"),
        ]);
        $koreksi = static fn (string $kode, string $label, string $kn, string $kt, string $kk, int $b0, int $b1): array => $lembar("koreksi_{$kode}", $label, "koreksi/{$kode}", 'daftar', 'nilai_standar_mm', [
            $kolom('nilai_standar_mm', 'Nilai standar', 'desimal', 'mm', "{$K}!{$kn}{$b0}:{$kn}{$b1}"),
            $kolom('penunjukan_mm', 'Rata-rata penunjukan', 'desimal', 'mm', "{$K}!{$kt}{$b0}:{$kt}{$b1}"),
            $kolom('koreksi_mm', 'Koreksi', 'desimal', 'mm', "{$K}!{$kk}{$b0}:{$kk}{$b1}"),
        ]);
        $mpe = static fn (string $kode, string $label, string $k, string $tipe = 'angka_atau_teks', ?string $satuan = 'mm'): array => $kolom($kode, $label, $tipe, $satuan, "{$K}!{$k}41:{$k}136");

        return [
            'skema_versi' => 1,
            'sumber_json' => 'tabel-standar-sieve.json',
            'lembar' => [
                $standar('caliper', 'Digital Caliper', 13, 'K7'),
                $standar('mikroskop', 'Digital Microscope', 14, 'C7'),
                $koreksi('caliper', 'Koreksi caliper', 'K', 'L', 'N', 12, 21),
                $koreksi('mikroskop_x', 'Koreksi mikroskop sumbu X', 'C', 'D', 'F', 12, 22),
                $koreksi('mikroskop_y', 'Koreksi mikroskop sumbu Y', 'C', 'D', 'F', 26, 36),
                $lembar('u95_sertifikat', 'U95 sertifikat standar', 'u95_sertifikat_mm', 'objek', null, [
                    $kolom('caliper', 'Caliper', 'desimal', 'mm', "{$K}!O12"),
                    $kolom('mikroskop_x', 'Mikroskop X', 'desimal', 'mm', "{$K}!G12"),
                    $kolom('mikroskop_y', 'Mikroskop Y', 'desimal', 'mm', "{$K}!G26"),
                ]),
                $lembar('cmc_master_mikroskop', 'CMC master — mikroskop', 'cmc_master/0', 'objek', null, [
                    $kolom('label', 'Label', 'teks', null, 'DATABASE!S5'),
                    $kolom('standar', 'Standar', 'teks', null, null),
                    $kolom('ukuran_min_mm', 'Ukuran min', 'desimal', 'mm', null),
                    $kolom('ukuran_maks_mm', 'Ukuran maks', 'desimal', 'mm', null),
                    $kolom('u95_mm', 'CMC', 'desimal', 'mm', 'DATABASE!T5'),
                ]),
                $lembar('cmc_master_caliper', 'CMC master — caliper', 'cmc_master/1', 'objek', null, [
                    $kolom('label', 'Label', 'teks', null, 'DATABASE!S6'),
                    $kolom('standar', 'Standar', 'teks', null, null),
                    $kolom('ukuran_min_mm_eksklusif', 'Ukuran min (eksklusif)', 'desimal', 'mm', null),
                    $kolom('ukuran_maks_mm', 'Ukuran maks', 'desimal_kosong', 'mm', null),
                    $kolom('u95_mm', 'CMC', 'desimal', 'mm', 'DATABASE!T6'),
                ]),
                $lembar('cmc_lampiran', 'CMC lampiran LK-285-IDN', 'cmc_lampiran', 'daftar', null, [
                    $kolom('label', 'Label', 'teks', null, null),
                    $kolom('ukuran_min_mm', 'Ukuran min', 'desimal', 'mm', null),
                    $kolom('ukuran_maks_mm', 'Ukuran maks', 'desimal', 'mm', null),
                    $kolom('u95_mm', 'CMC', 'desimal', 'mm', null),
                ]),
                $lembar('konstanta', 'Konstanta metode', 'konstanta', 'objek', null, [
                    $kolom('suhu_acuan_c', 'Suhu acuan', 'desimal', '°C', null),
                    $kolom('delta_alpha_per_c', 'Δα', 'desimal', '/°C', null),
                    $kolom('vi_sertifikat', 'vi sertifikat', 'bulat', null, null),
                    $kolom('daya_baca_pengali', 'Pengali daya baca', 'desimal', null, null),
                    $kolom('vi_daya_baca', 'vi daya baca', 'bulat', null, null),
                    $kolom('geometri_mm', 'Geometri', 'desimal', 'mm', null),
                    $kolom('vi_geometri', 'vi geometri', 'bulat', null, null),
                    $kolom('vi_suhu', 'vi suhu', 'bulat', null, null),
                    $kolom('pembagi_pengulangan', 'Pembagi pengulangan', 'bulat', null, null),
                    $kolom('vi_pengulangan', 'vi pengulangan', 'bulat', null, null),
                    $kolom('jumlah_opening_pengulangan', 'Jumlah opening', 'bulat', null, null),
                    $kolom('k', 'k', 'desimal', null, null),
                ]),
                $lembar('konstanta_u_alpha', 'Pengali u(α)', 'konstanta/u_alpha_pengali', 'objek', null, [
                    $kolom('mikroskop', 'Mikroskop', 'desimal', null, null),
                    $kolom('caliper', 'Caliper', 'desimal', null, null),
                ]),
                $lembar('konstanta_pembagi_sertifikat', 'Pembagi sertifikat', 'konstanta/pembagi_sertifikat', 'objek', null, [
                    $kolom('mikroskop', 'Mikroskop', 'desimal', null, null),
                    $kolom('caliper', 'Caliper', 'desimal', null, null),
                ]),
                $lembar('mpe', 'Tabel_MPE (ASTM E11 / ISO 3310-1)', 'mpe', 'daftar', 'ukuran_mm', [
                    $mpe('ukuran_mm', 'Ukuran', 'B', 'desimal'),
                    $mpe('sieve_no', 'Sieve No.', 'C', 'teks', null),
                    $mpe('ukuran_um', 'Ukuran', 'D', satuan: 'µm'),
                    $mpe('ukuran_inch', 'Ukuran', 'E', satuan: 'inch'),
                    $mpe('x_mm', '+X', 'I'),
                    $mpe('y_mm', '±Y', 'J'),
                    $mpe('max_stdev_mm', 'Maks. stdev', 'K'),
                    $mpe('kawat_preferred_mm', 'Ø kawat preferred', 'L'),
                    $mpe('kawat_max_mm', 'Ø kawat maks', 'M'),
                    $mpe('kawat_min_mm', 'Ø kawat min', 'N'),
                ]),
                $lembar('mpe_min_opening', 'Tabel_MPE — Σ sample opening', 'mpe/*/min_opening', 'objek', null, [
                    $mpe('compliance', 'Compliance sieve', 'F', satuan: null),
                    $mpe('inspection', 'Inspection sieve', 'G', satuan: null),
                    $mpe('calibration', 'Calibration sieve', 'H', satuan: null),
                ]),
            ],
        ];
    }

    public const SATUAN = 'mm';

    /** Baris opening yang tercetak di kertas: dua blok × 15. */
    public const BARIS_KERTAS = 30;

    /** Baris frame yang tercetak di kertas (`2. Kalibrasi Diameter dan Ketinggian Rangka`). */
    public const BARIS_FRAME = 3;

    public const KODE_METODE = 'SIDIK-IK-CAL-0526_Rev.3';

    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0536_Rev.2';

    /** Offset kunci baris tabel frame — jauh di atas 100 opening. */
    public const OFFSET_FRAME = 1000;

    public const STANDARD_TERCETAK = [
        [
            'label' => 'Digital Microscope/Dino-Lite',
            'cocok' => ['Digital Microscope', 'Dino-Lite', 'AF3113', 'B1401068'],
        ],
        [
            'label' => 'Digital Caliper Tesa',
            'cocok' => ['Digital Caliper', 'Cal-IP67', 'LPI-0368'],
        ],
    ];

    /** Ketujuh unit thermohygro `DATABASE!B31:B61` (`INPUT DATA!F25` = 1..7). */
    public const THERMOHYGRO_TERCETAK = ['TH-1', 'TH-2', 'TH-3', 'TH-4', 'TH-5', 'TH-6', 'TH-7'];

    private ?SieveCalculator $kalk = null;

    public function kode(): string
    {
        return 'sieve';
    }

    public function namaAlatKemampuan(): string
    {
        return 'Sieve';
    }

    public function aliasNama(): array
    {
        return ['Sieve Mesh', 'Test Sieve', 'Ayakan', 'Ayakan Uji'];
    }

    public function kodeFormula(): string
    {
        return 'gum-sieve';
    }

    public function besaran(): string
    {
        return 'panjang';
    }

    public function kodeMetode(): ?string
    {
        return self::KODE_METODE;
    }

    public function butuhBlokSieve(): bool
    {
        return true;
    }

    public function dalamLingkupAkreditasi(): bool
    {
        return true;
    }

    /**
     * Toleransinya datang dari Tabel MPE ASTM E11 per ukuran, bukan dari
     * kolom `toleransi` alat — dibiarkan `true`, form Alat meminta angka yang
     * tidak punya isi yang benar dan teknisi mengarangnya.
     */
    public function punyaToleransi(): bool
    {
        return false;
    }

    public function faktorCakupanTetap(): ?float
    {
        // `PERHITUNGAN U95%!AC20/AC37/AC55` — angka 2 ketikan. Pertanyaan lab §2.
        return 2.0;
    }

    /**
     * Label baris sertifikat — persis `SERTIFIKAT!B20:B22` master, ejaan
     * "Wrap" ikut master. `titik_ke` 1/2/3 = warp/weft/kawat
     * ([SieveMentah::titikKe]); nominalnya tidak bisa membedakan warp dari weft.
     *
     * Tiga kelompok satu baris masing-masing, dan itu memang bentuknya: tiap
     * parameter punya budget, U95, dan vonisnya sendiri.
     */
    public function remarkTitikKe(int $titikKe, float $titikUkur): ?string
    {
        return match ($titikKe) {
            1 => "Wrap (x')",
            2 => "Weft (y')",
            3 => 'Wire Diameter (Ø)',
            default => null,
        };
    }

    /**
     * Kolom `Correction` master Sieve = opening terukur − nominal (`K20 = H20 − E20`),
     * kebalikan konvensi Standard − UUT alat lain. Lihat
     * [CalibrationProfile::tandaKoreksiSertifikat].
     */
    public function tandaKoreksiSertifikat(): int
    {
        return -1;
    }

    /** `SERTIFIKAT!H18` master: kolom opening terukur berjudul "Standard Indication". */
    public function judulKolomUut(): string
    {
        return 'Standard Indication';
    }

    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        return self::SATUAN;
    }

    public function desimalSertifikat(): ?int
    {
        // `SERTIFIKAT!H20:K22` berformat 0.0000.
        return 4;
    }

    public function desimalU95(): ?int
    {
        return 4;
    }

    // ---- Bentuk lembar SERTIFIKAT (K-50-15) --------------------------------

    /** Label baris blok simpangan baku `169!B26:B28`, per `titik_ke` ([remarkTitikKe]). */
    private const LABEL_STDEV_SERTIFIKAT = [
        1 => 'Standard Deviation of Warp',
        2 => 'Standard Deviation of Weft',
        3 => 'Standard Deviation of Φ',
    ];

    /**
     * Master `169` mencetak SATU tabel "Hole Dimension" (`B17:N22`), bukan tiga
     * tabel per parameter: `Parameters | Nominal Value | Standard Indication |
     * Correction | U95%` (`B18:N18`), baris satuan `mm` (`E19:N19`, kolom
     * Parameters tanpa satuan), U95 per baris (`N20:N22`).
     *
     * Kepala: `Capacity/Sieve No.` (`B11`) dan baris tambahan `Type of Test
     * Sieve` (`B13`) di bawah Technician ID.
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        $tataLetak = $this->tataLetakDimensi(parent::tataLetakSertifikat($sesi));

        $tataLetak['kepala'] = array_map(
            static fn (array $baris): array => array_map(
                static fn (?array $sel): ?array => $sel !== null && $sel['kunci'] === 'capacity_graduation'
                    ? [...$sel, 'label' => 'Capacity/Sieve No.']
                    : $sel,
                $baris,
            ),
            $tataLetak['kepala'],
        );
        $tataLetak['kepala'][] = [['kunci' => 'tipe_sieve', 'label' => 'Type of Test Sieve'], null];

        return [
            ...$tataLetak,
            'pisah_per_remark' => false,
            'kolom_hasil' => [
                ['kolom' => 'remark', 'judul' => 'Parameters', 'satuan' => ''],
                ['kolom' => 'standar', 'judul' => 'Nominal Value'],
                ['kolom' => 'uut', 'judul' => 'Standard Indication'],
                ['kolom' => 'koreksi', 'judul' => 'Correction'],
                ['kolom' => 'u95', 'judul' => 'U95%'],
            ],
        ];
    }

    /**
     * `Type of Test Sieve` (`169!E13` = `INPUT DATA!Z14`, `Inspection`) dari
     * pilihan teknisi `tipe`. Kosong = `null` (kepala mencetak `—`), bukan
     * tebakan.
     *
     * @return array<string, string|null>
     */
    public function isiTambahanKepala(CalibrationSession $sesi): array
    {
        $tipe = SieveMentah::blokSesi($sesi->spesifikasi_alat)['tipe'] ?? null;

        return ['tipe_sieve' => $tipe === null ? null : ucfirst($tipe)];
    }

    /**
     * Format sel master `169`: Nominal Value · Standard Indication ·
     * Correction · U95 `0.0000` (`E20:N22`), `k` `0` (`O23`). `k` = 2 dipatok
     * sejak K-50-15 membatalkan k t-Student (keputusan 16 Sep 2026), jadi
     * "2" di bawah tabel kini benar untuk ketiga parameter.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        return ['standar' => '0.0000', 'uut' => '0.0000', 'koreksi' => '0.0000', 'u95' => '0.0000', 'k' => '0'];
    }

    /**
     * Blok master di sekitar tabel:
     *
     * - `Hole Dimension` (`169!B17`), judul di atas tabel;
     * - `Standard Deviation of Warp / Weft / Φ : 0.0000` (`169!B26:G28` =
     *   `PERHITUNGAN!G83/J83/L83`, STDEV opening) — dari `standar_deviasi`
     *   tersimpan tiap parameter, angka yang sama yang diadu ke master di
     *   `SieveMasterTest`.
     *
     * - `Minimum Number of Apertures Examined (openings and diameter) : <n>
     *   Sample Openings Per Sieves` (`169!B25`, `L25 = INPUT DATA!F16`, `M25`),
     *   satu baris di antara kalimat `k` dan Standard Deviation (Tahap B2).
     *   Angkanya dari [SieveCalculator::minimumOpening] — fungsi yang SAMA yang
     *   menegakkan minimum itu waktu menghitung, jadi tak ada dua jalur. Master
     *   `F16` mengambil kolom Inspection untuk tipe Calibration; di sini kolom
     *   tipe yang benar (penyimpangan lama, docblock kalkulator no. 3). Tanpa
     *   blok sesi / ukuran di luar Tabel MPE / `all` tanpa jumlah total, baris
     *   tidak dicetak (tidak mengarang angka).
     *
     * @return list<array<string, mixed>>
     */
    public function catatanSertifikat(CalibrationSession $sesi): array
    {
        $minimum = $this->minimumApertureSertifikat($sesi);
        $stdev = [];

        foreach ($sesi->uncertaintyCalculations->sortBy([['titik_ke', 'asc'], ['id', 'asc']]) as $t) {
            $label = self::LABEL_STDEV_SERTIFIKAT[(int) $t->titik_ke] ?? null;

            if ($label !== null && $t->standar_deviasi !== null) {
                $stdev[] = [$label, ':', TataLetakSertifikat::formatAngka((float) $t->standar_deviasi, '0.0000')];
            }
        }

        return [
            ['posisi' => TataLetakSertifikat::POSISI_ATAS_HASIL, 'judul' => 'Hole Dimension'],
            ...($minimum === null ? [] : [[
                'posisi' => TataLetakSertifikat::POSISI_BAWAH_HASIL,
                'baris' => ['Minimum Number of Apertures Examined (openings and diameter) : '.$minimum.' Sample Openings Per Sieves'],
            ]]),
            ...($stdev === [] ? [] : [['posisi' => TataLetakSertifikat::POSISI_BAWAH_HASIL, 'tabel' => $stdev]]),
        ];
    }

    /** Lihat [catatanSertifikat]: `null` = tidak bisa ditentukan dari data sesi. */
    private function minimumApertureSertifikat(CalibrationSession $sesi): ?int
    {
        $blok = SieveMentah::blokSesi($sesi->spesifikasi_alat);

        if ($blok === null || $blok['tipe'] === null || $blok['nominal'] === null) {
            return null;
        }

        $mpe = (new TabelStandarSieve)->barisMpe((float) $blok['nominal'], $blok['satuan']);

        return $mpe === null
            ? null
            : SieveCalculator::minimumOpening($mpe, (string) $blok['tipe'], $blok['jumlah_opening_total']);
    }

    /**
     * Kertasnya grid 15 × 2 blok yang BELUM pernah diadu ke foto formulir
     * asli — geometri template OCR masih grid hasil generator. Membuka jalur
     * kamera dengan geometri karangan memungut sel yang salah, dan yang balik
     * bukan error melainkan angka wajar di opening yang keliru.
     */
    public function bentukPindaiFoto(): array
    {
        return [
            'kolom_suhu' => false,
            'standar_di_baris' => false,
            'didukung' => false,
            'lokal' => true,
        ];
    }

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
     * Tiga grup (warp, weft, kawat) dari seluruh opening sesi.
     *
     * Deret opening DISATUKAN dari semua titik yang dioper, bukan dibaca dari
     * titik dengan `titik_ke` yang sama: jalur simpan mengoper ketiga deret di
     * tiap titik, jalur hitung ulang mengoper satu deret per `titik_ke` — dan
     * kalkulatornya butuh ketiganya sekaligus karena gerbang minimum opening
     * dan MPE berlaku tingkat sesi.
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        $konteksSesi = [];
        $opening = ['warp' => [], 'weft' => [], 'kawat' => []];
        $standarPerTitik = [];

        foreach ($titik as $t) {
            $k = $t['konteks'] ?? [];

            if ($konteksSesi === [] && isset($k['spesifikasi_alat'])) {
                $konteksSesi = $k;
            }

            foreach (SieveMentah::PARAMETER as $peran => $parameter) {
                foreach ((array) ($k[$peran] ?? []) as $no => $nilai) {
                    if (is_numeric($nilai)) {
                        $opening[$parameter][(int) $no] = (float) $nilai;
                    }
                }
            }

            $standarPerTitik[(int) $t['titik_ke']] = $t['standard'] ?? null;
        }

        $blok = SieveMentah::blokSesi($konteksSesi['spesifikasi_alat'] ?? null);
        $nomorTitik = array_map(static fn (array $t): int => (int) $t['titik_ke'], $titik);

        if ($blok === null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(static fn (int $n): array => [
                    'titik_ke' => $n,
                    'alasan' => 'Sesi Sieve belum punya blok `spesifikasi_alat.'.SieveMentah::KUNCI_SESI.'` — tipe sieve, '
                        .'nominal + satuan, dan standar yang dipakai lahir di situ.',
                ], array_values(array_unique($nomorTitik))),
            ];
        }

        $hasil = $this->kalk()->hitungSesi($opening, [
            'tipe' => $blok['tipe'],
            'nominal' => $blok['nominal'],
            'satuan' => $blok['satuan'],
            'standar_dipakai' => $blok['standar_dipakai'],
            'jumlah_opening_total' => $blok['jumlah_opening_total'],
            // `> 0`, bukan sekadar angka: jalur hitung ulang memakai
            // `MicrometerMentah::rataSuhuRuang()` yang memulangkan 0,0 untuk suhu
            // kosong — dan 0 °C di Lab Dimensi bukan pengukuran, dia sel kosong.
            'suhu_ruang_rata_c' => is_numeric($konteksSesi['suhu_ruang_rata'] ?? null)
                && (float) $konteksSesi['suhu_ruang_rata'] > 0.0
                ? (float) $konteksSesi['suhu_ruang_rata']
                : null,
            'tanggal_kalibrasi' => $this->tanggalKalibrasi($konteksSesi),
        ]);

        // Sesi yang tertahan TIDAK melahirkan satu pun baris hitungan — peringatan
        // sesi bisa dilewati admin, ketiadaan baris tidak. Alasan sama dengan
        // Height Gauge.
        if (! $hasil['boleh_terbit']) {
            $alasan = implode(' ', array_map(
                static fn (array $d): string => (string) $d['alasan'],
                $hasil['ditolak'],
            ));

            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(static fn (int $n): array => [
                    'titik_ke' => $n,
                    'alasan' => trim('Sesi Sieve tertahan, tidak ada grup yang diterbitkan. '.$alasan),
                ], [1, 2, 3]),
            ];
        }

        $kemampuan = $this->kemampuanSesi($equipment);
        $sekarang = Carbon::now();
        $hitungan = [];

        foreach ($hasil['parameter'] as $p) {
            $hitungan[] = [
                'standard_id' => ($standarPerTitik[$p['titik_ke']] ?? null)?->id
                    ?? (reset($standarPerTitik) ?: null)?->id,
                'titik_ke' => $p['titik_ke'],
                'titik_ukur' => $p['nominal_parameter_mm'],
                // Rata-rata TERKOREKSI — yang tercetak sebagai "Standard
                // indication" di sertifikat master (`SERTIFIKAT!H20`).
                'rata_rata' => $p['terkoreksi'],
                // `error` = terkoreksi − nominal = kolom "Correction" SERTIFIKAT
                // master (`K20 = H20 − E20`). Namanya di master "Correction",
                // artinya penyimpangan.
                'error' => $p['deviasi'],
                'koreksi' => -$p['deviasi'],
                'standar_deviasi' => $p['simpangan_baku'],
                'jumlah_pengulangan' => $p['jumlah'],
                'type_a' => $this->typeA($p['budget']),
                'type_b_components' => $this->jejakAudit($hasil, $p, (string) $blok['tipe']),
                'type_b' => $p['type_b'],
                'ketidakpastian_gabungan' => $p['ketidakpastian_gabungan'],
                'faktor_cakupan_k' => $p['faktor_cakupan_k'],
                'derajat_kebebasan_efektif' => $p['derajat_kebebasan_efektif'],
                'ketidakpastian_diperluas' => $p['u95_sertifikat'],
                'toleransi' => $p['vonis']['batas']['y_mm'] ?? null,
                'keputusan' => $p['keputusan'],
                'metode' => $kemampuan?->metode ?? self::KODE_METODE,
                'calculated_at' => $sekarang,
            ];
        }

        return ['hitungan' => $hitungan, 'belum_dihitung' => []];
    }

    /**
     * Catatan yang TIDAK menahan: pemeriksaan stdev yang tidak berlaku ("-"),
     * stdev kawat & batas +X yang tidak dinilai, dan vonis yang berbeda dari
     * versi master. Yang menahan ketiadaan baris di [hitungPerGrup].
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $blok = SieveMentah::blokSesi($sesi->spesifikasi_alat);

        if ($blok === null) {
            return [];
        }

        $opening = ['warp' => [], 'weft' => [], 'kawat' => []];
        $semua = SieveMentah::dari($sesi->rawMeasurements()->get());

        foreach (SieveMentah::PARAMETER as $peran => $parameter) {
            $opening[$parameter] = $semua[$peran] ?? [];
        }

        $hasil = $this->kalk()->hitungSesi($opening, [
            'tipe' => $blok['tipe'],
            'nominal' => $blok['nominal'],
            'satuan' => $blok['satuan'],
            'standar_dipakai' => $blok['standar_dipakai'],
            'jumlah_opening_total' => $blok['jumlah_opening_total'],
            'suhu_ruang_rata_c' => SieveMentah::rataSuhuRuang($sesi->suhu_awal, $sesi->suhu_akhir),
            'tanggal_kalibrasi' => $sesi->tanggal_kalibrasi ? Carbon::parse($sesi->tanggal_kalibrasi) : Carbon::now(),
        ]);

        $temuan = [];

        // Standar kedaluwarsa tanpa menahan (saklar `standar.tahan_kedaluwarsa` mati): kode `standar_kedaluwarsa`.
        foreach ($hasil['peringatan_standar'] ?? [] as $p) {
            $temuan[] = $p;
        }

        foreach ($hasil['catatan'] as $i => $c) {
            $temuan[] = ['kode' => 'sieve_catatan_'.($i + 1), 'pesan' => $c];
        }

        foreach ($hasil['parameter'] as $p) {
            if ($p['vonis']['lulus'] !== $p['vonis']['lulus_master']) {
                $temuan[] = [
                    'kode' => 'sieve_vonis_beda_dari_master_'.$p['parameter'],
                    'pesan' => sprintf(
                        'Vonis %s %s, sementara rumus master (tanpa U & tanpa koreksi standar) akan mencetak %s. '
                        .'Yang terbit memakai guarded acceptance keputusan proyek.',
                        $p['parameter'], $p['keputusan'], $p['vonis']['lulus_master'] ? 'PASS' : 'NOT PASS',
                    ),
                ];
            }
        }

        return $temuan;
    }

    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        $bentuk = [
            'kode_dokumen' => self::KODE_DOKUMEN,
            'kode_metode' => self::KODE_METODE,
            'nomor_lingkup' => 'LK-285-IDN',
            'judul' => 'Calibration Worksheet - Sieve Mesh',
            'jumlah_pengulangan' => 1,
            'satuan' => self::SATUAN,
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Isi tipe sieve, nominal + satuan, dan standar yang dipakai LEBIH DULU — ketiganya '
                .'menentukan batas MPE ASTM E11, jumlah minimum opening, dan budget. Nominal wajib persis ukuran '
                .'ASTM E11 (penanda inch ditulis dalam inch, mis. 0,75). Opening diisi berurutan dari nomor 1: '
                .'opening 1..6 WAJIB lengkap karena ketidakpastian pengulangan diambil dari keenamnya. Jumlah '
                .'opening minimal mengikuti tabel (Inspection 19 mm = 15). Koma atau titik desimal sama-sama diterima.',
            'budget_ketidakpastian' => [
                'tersedia' => true,
                'sumber' => 'Master Olah Data_Sieve Mesh.xlsm',
                'catatan' => 'Tiga budget tingkat-SESI (warp, weft, Ø kawat) dalam mm, enam komponen masing-masing, '
                    .'k = 2. Lantai CMC = yang lebih besar dari pita lampiran dan pita master. Sesi dengan nominal di '
                    .'luar Tabel MPE, opening di bawah minimum, opening 1..6 tidak lengkap, standar kedaluwarsa, '
                    .'atau tanpa pita CMC TIDAK diterbitkan.',
            ],
            'bagian' => [
                $this->bagianIdentitas(),
                $this->bagianPemilik(),
                $this->bagianStandard(),
                $this->bagianOpening(),
                $this->bagianFrame(),
                $this->bagianDiLuarKertas(),
                $this->bagianPenutup(),
            ],
        ];

        return $this->isiPilihanThermohygro(
            $this->tautkanStandarTercetak($bentuk, $equipment),
            $equipment,
        );
    }

    /** @param  array<string, mixed>  $konteks */
    private function tanggalKalibrasi(array $konteks): \DateTimeInterface
    {
        $tanggal = $konteks['tanggal_kalibrasi'] ?? null;

        return $tanggal ? Carbon::parse($tanggal) : Carbon::now();
    }

    /** @param  list<array<string, mixed>>  $budget */
    private function typeA(array $budget): float
    {
        foreach ($budget as $b) {
            if ($b['distribusi'] === 't-student') {
                return (float) $b['u'] * (float) $b['ci'];
            }
        }

        return 0.0;
    }

    /**
     * @param  array<string, mixed>  $hasil
     * @param  array<string, mixed>  $p
     * @return list<array<string, mixed>>
     */
    private function jejakAudit(array $hasil, array $p, string $tipe = ''): array
    {
        $baris = array_map(fn (array $b): array => $this->barisAudit($b), $p['budget']);

        $baris[] = $this->barisPerbandinganCmc(
            (float) $p['ketidakpastian_diperluas'],
            $hasil['lantai_cmc']['u95_mm'] ?? null,
            self::SATUAN,
        );

        $batas = $p['vonis']['batas'];

        $baris[] = [
            'sumber' => 'jejak_titik',
            'keterangan' => sprintf(
                '%s · %d opening · rata-rata mentah %s mm · koreksi standar %s mm (titik %s mm) · terkoreksi %s mm · '
                .'deviasi %s mm · stdev %s mm · stdev opening 1..6 %s mm · U95 %s mm · batas %s · vonis %s '
                .'(versi master tanpa U: %s) · ukuran MPE %s mm, minimum opening %s',
                $p['parameter'], $p['jumlah'], $p['rata_rata'], $p['koreksi_standar'],
                $p['titik_koreksi']['nilai_standar_mm'], $p['terkoreksi'], $p['deviasi'], $p['simpangan_baku'],
                $p['simpangan_baku_pengulangan'], $p['u95_sertifikat'],
                isset($batas['y_mm']) ? '±'.$batas['y_mm'].' mm' : $batas['min_mm'].'–'.$batas['max_mm'].' mm',
                $p['keputusan'], $p['vonis']['lulus_master'] ? 'PASS' : 'NOT PASS',
                $hasil['nominal_mm'], $hasil['minimum_opening'] ?? '-',
            ),
            'distribusi' => 'jejak',
            'nilai' => null,
            'u_baku' => 0.0,
            'ci' => 0.0,
            'vi' => 0.0,
        ];

        // AGENTS.md §Olah data butir 4 + pengecualian K-50-15 (pemilik 18 Okt
        // 2026: sel master rusak salin-tempel → hitung benar + catat di jejak
        // sesi). Yang LAIN di budget ini persis master (÷6, k = 2).
        $baris[] = [
            'sumber' => 'penyimpangan_master',
            'keterangan' => sprintf(
                'Standard Indication %s = rata-rata mentah + koreksi standar %s mm. Master `169!H20:H22` '
                .'(`PERHITUNGAN!G82/J82/L82`) menambah 0: VLOOKUP(...; Koreksi_*; 3; 0) menunjuk kolom kosong, '
                .'kolom Koreksi ada di kolom 4 (salin-tempel, docs/pertanyaan-lab-sieve.md §4). Master mencetak %s mm; '
                .'selisih %s mm. U95 tidak terpengaruh (tidak ada komponen budget yang memakai nilai terkoreksi).',
                $p['parameter'], $p['koreksi_standar'], $p['rata_rata'], $p['koreksi_standar'],
            ),
            'distribusi' => 'jejak',
            'nilai' => null,
            'u_baku' => 0.0,
            'ci' => 0.0,
            'vi' => 0.0,
        ];

        $selisihMinimum = $this->jejakMinimumOpeningMaster($hasil, $tipe);

        if ($selisihMinimum !== null) {
            $baris[] = $selisihMinimum;
        }

        return $baris;
    }

    /**
     * AGENTS.md §Olah data butir 4: minimum opening tipe Calibration. Master
     * `INPUT DATA!F16` memakai kolom 6 (Inspection) untuk tipe Inspection DAN
     * Calibration; Tabel_MPE punya kolom Calibration sendiri (kolom 7) dan
     * keduanya beda pada 79 dari 96 baris. Yang ditegakkan DAN dicetak
     * (`169!L25`) kolom tipenya; baris jejak ini menyebut selisih terhadap master.
     * `null` bila bukan tipe Calibration atau tidak ada selisih.
     *
     * @param  array<string, mixed>  $hasil  hasil `SieveCalculator::hitungSesi`
     * @return array<string, mixed>|null
     */
    public function jejakMinimumOpeningMaster(array $hasil, string $tipe): ?array
    {
        $minimum = $hasil['minimum_opening'] ?? null;
        $minimumMaster = SieveCalculator::minimumOpening($hasil['mpe'] ?? [], 'inspection', $minimum);

        if ($tipe !== 'calibration' || $minimum === null || $minimumMaster === null || $minimumMaster === $minimum) {
            return null;
        }

        return [
            'sumber' => 'penyimpangan_master',
            'keterangan' => sprintf(
                'Minimum opening tipe Calibration = %s (kolom Calibration Tabel_MPE, ukuran %s mm), yang ditegakkan '
                .'dan dicetak di Minimum Number of Apertures Examined. Master `INPUT DATA!F16` (dicetak `169!L25`) '
                .'memakai kolom Inspection untuk tipe Calibration = %s; selisih %s opening '
                .'(docs/pertanyaan-lab-sieve.md §5). Angka hitung U95 tidak terpengaruh.',
                $minimum, $hasil['nominal_mm'], $minimumMaster, abs($minimum - $minimumMaster),
            ),
            'distribusi' => 'jejak',
            'nilai' => null,
            'u_baku' => 0.0,
            'ci' => 0.0,
            'vi' => 0.0,
        ];
    }

    /** @return array<string, mixed> */
    private function bagianIdentitas(): array
    {
        return [
            'kode' => 'identitas_alat',
            'halaman' => 1,
            // Judul & nomor 1–5 = tulisan kertas FM-0536 Rev.2.
            'judul' => 'Equipment Identity and Customer Data',
            'field' => [
                $this->field('equipment_id', 'Pilih Alat', 'pilihan', sumber: 'master_alat'),
                $this->field('equipment.nama_alat', '1. Name', 'teks', sumber: 'otomatis'),
                // Satuan sebelum nominal — dia yang menentukan kolom Tabel MPE
                // yang dicocokkan (inch ke kolom inch). Di kertas dia kurung
                // "( )" di belakang Range/Nominal Sieve.
                $this->field('spesifikasi_alat.sieve.satuan', '2. Range/Nominal Sieve — satuan ( )', 'pilihan', pilihan: [
                    ['nilai' => 'mm', 'label' => 'mm'],
                    ['nilai' => 'inch', 'label' => 'inch'],
                    ['nilai' => 'µm', 'label' => 'µm'],
                ]),
                $this->field('spesifikasi_alat.sieve.nominal', '2. Range/Nominal Sieve', 'angka'),
                $this->field('alat_model', '3. Type/Model', 'teks'),
                $this->field('alat_serial_number', '4. Serial Number', 'teks'),
                $this->field('alat_merk', '5. Merk/Manufacture', 'teks'),
                // Tipe Sieve & jumlah total opening TIDAK ada di kertas —
                // pindah ke blok "Di luar kertas" ([bagianDiLuarKertas]).
                $this->field('tanggal_terima', 'Received Date', 'tanggal'),
                $this->field('tanggal_kalibrasi', 'Calibration Date', 'tanggal'),
                $this->field('suhu_awal', 'Suhu — First', 'angka', satuan: '°C'),
                $this->field('suhu_akhir', 'Suhu — End', 'angka', satuan: '°C'),
                $this->field('kelembaban_awal', 'Kelembapan — First', 'angka', satuan: '%RH'),
                $this->field('kelembaban_akhir', 'Kelembapan — End', 'angka', satuan: '%RH'),
                $this->field('lokasi', 'Location', 'pilihan', pilihan: [
                    ['nilai' => 'lab', 'label' => 'Inlab'],
                    ['nilai' => 'onsite', 'label' => 'Insitu'],
                ]),
                $this->field('room_id', 'Ruangan (Inlab)', 'pilihan', sumber: 'master_ruangan', tampilKalau: self::TAMPIL_KALAU_INLAB),
                $this->field('lokasi_nama', 'Nama Tempat (Insitu)', 'teks', tampilKalau: self::TAMPIL_KALAU_INSITU),
                $this->field('thermohygro_standard_id', 'Thermohygro Used', 'pilihan', sumber: 'master_thermohygro'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function bagianPemilik(): array
    {
        return [
            'kode' => 'pemilik',
            'halaman' => 1,
            'judul' => 'Owner',
            'field' => [
                $this->field('pemilik_nama', '1. Name', 'teks'),
                $this->field('pemilik_alamat', '2. Address', 'teks_panjang'),
            ],
        ];
    }

    /**
     * Blok "Di luar kertas": isian yang tidak tercetak di FM-0536 Rev.2 tapi
     * dipakai olah data/sertifikat. Tidak disembunyikan; kodenya sama persis
     * dengan sebelum dipindah (9 Okt 2026).
     *
     * @return array<string, mixed>
     */
    private function bagianDiLuarKertas(): array
    {
        $luar = ['di_luar_kertas' => true];

        return [
            'kode' => 'di_luar_kertas',
            'halaman' => 1,
            'judul' => 'Di luar kertas — dipakai hitung',
            'di_luar_kertas' => true,
            'catatan' => 'Tidak ada di formulir kertas SIDIK-FM-CAL-0536, tapi dipakai olah data. Tetap diisi.',
            'field' => [
                $this->field('spesifikasi_alat.sieve.tipe', 'Tipe Sieve', 'pilihan', pilihan: [
                    ['nilai' => 'compliance', 'label' => 'Compliance'],
                    ['nilai' => 'inspection', 'label' => 'Inspection'],
                    ['nilai' => 'calibration', 'label' => 'Calibration'],
                ], ekstra: $luar),
                $this->field('spesifikasi_alat.sieve.jumlah_opening_total', 'Jumlah total opening (untuk ukuran "all")', 'angka', ekstra: $luar),
                $this->field('nomor_order', 'Order Number', 'teks', ekstra: $luar),
            ],
        ];
    }

    /**
     * Standar dipilih SEBELUM mengukur: dia yang menentukan pembagi sertifikat
     * (2,02 / 2), koefisien muai (1× / 2× Δα), resolusi, tabel koreksi, dan
     * lantai CMC. Centang "Usage Check" kertas tidak cukup — dua centang yang
     * saling meniadakan tidak bisa divalidasi, jadi yang dihitung dari field
     * pilihan `standar_dipakai`.
     *
     * @return array<string, mixed>
     */
    private function bagianStandard(): array
    {
        return [
            'kode' => 'usage_check',
            'halaman' => 1,
            'judul' => 'Standar Used',
            'baris' => self::STANDARD_TERCETAK,
            'field' => [
                // Tidak tercetak (kertas cuma centang Usage Check), tapi dia
                // yang dihitung — tetap di blok standar, ditandai.
                $this->field('spesifikasi_alat.sieve.standar_dipakai', 'Standar yang dipakai mengukur', 'pilihan', pilihan: [
                    ['nilai' => 'mikroskop', 'label' => 'Digital Microscope/Dino-Lite'],
                    ['nilai' => 'caliper', 'label' => 'Digital Caliper Tesa'],
                ], ekstra: ['di_luar_kertas' => true]),
                $this->field('standar_dicek.*.dipakai', 'Usage Check', 'centang'),
                $this->field('standar_dicek.*.keterangan', 'Keterangan', 'teks'),
            ],
        ];
    }

    /**
     * `1. Kalibrasi Dimensi Lubang dan Diameter Kawat` — satu baris = satu
     * opening, tiga kolom. Kertasnya dua blok × 15 baris (30 opening);
     * `titik_bisa_diubah` supaya teknisi bisa menambah sampai 100 (minimum
     * Calibration ukuran kecil memang lebih dari 30).
     *
     * `titik_ukur` = nomor opening. Nomor itu yang jadi `sensor_ke`, dan
     * opening 1..6 sumber komponen pengulangan.
     *
     * @return array<string, mixed>
     */
    private function bagianOpening(): array
    {
        return [
            'kode' => 'hasil',
            'halaman' => 1,
            'judul' => '1. Kalibrasi Dimensi Lubang dan Diameter Kawat',
            // Tampilan saja: satu kartu per opening (Wrap, Weft, Ø Kawat).
            // Dua set berdampingan & kolom Nominal per baris kertas = W2.
            'tampilan' => 'kartu_per_set_point',
            'kartu_sejajar' => false,
            'nominal_berbintang' => false,
            'field' => [],
            'tabel' => [[
                'tahap' => 'sesudah_adjustment',
                'grup' => 'opening',
                'judul' => 'Measurement Result',
                'satuan' => null,
                'judul_nilai' => 'No',
                'judul_pengulangan' => 'Opening',
                'titik_bisa_diubah' => true,
                'simpan_ke' => 'spesifikasi_alat.sieve.opening',
                // Nomor opening berurutan 1..30 seperti master (`INPUT DATA`
                // kolom No.), tapi kertas FM-0536 mencetak dua blok berdampingan
                // yang masing-masing bernomor 1..15. Label menyebut bloknya
                // supaya baris kertas "kanan 1" tidak disalin ke opening 1.
                'baris' => array_map(static fn (int $n): array => [
                    'nomor' => $n,
                    'titik_ukur' => (float) $n,
                    'label' => $n <= self::BARIS_KERTAS / 2
                        ? sprintf('%d (kiri %d)', $n, $n)
                        : sprintf('%d (kanan %d)', $n, $n - self::BARIS_KERTAS / 2),
                    'satuan' => null,
                ], range(1, self::BARIS_KERTAS)),
                'kolom' => [
                    ['kode' => 'warp', 'label' => "Wrap (x')", 'tipe' => 'angka', 'satuan' => null],
                    ['kode' => 'weft', 'label' => "Weft (y')", 'tipe' => 'angka', 'satuan' => null],
                    ['kode' => 'kawat', 'label' => 'Ø Kawat', 'tipe' => 'angka', 'satuan' => null],
                ],
                'pengulangan' => [1],
            ]],
        ];
    }

    /**
     * `2. Kalibrasi Diameter dan Ketinggian Rangka` — tiga baris, SELALU mm.
     * Dicatat saja: master cuma memungut satu angka masing-masing
     * (`INPUT DATA!F17/F18`) dan tidak menghitung maupun mencetaknya.
     *
     * @return array<string, mixed>
     */
    private function bagianFrame(): array
    {
        return [
            'kode' => 'frame',
            'halaman' => 1,
            'judul' => '2. Kalibrasi Diameter dan Ketinggian Rangka',
            'tampilan' => 'kartu_per_set_point',
            'kartu_sejajar' => false,
            'nominal_berbintang' => false,
            'field' => [],
            'tabel' => [[
                'tahap' => 'sesudah_adjustment',
                'grup' => 'frame',
                'judul' => 'Measurement Result',
                'satuan' => self::SATUAN,
                'judul_nilai' => 'No',
                'judul_pengulangan' => 'Rangka',
                'titik_bisa_diubah' => false,
                'offset_kunci' => self::OFFSET_FRAME,
                'simpan_ke' => 'spesifikasi_alat.sieve.frame',
                'baris' => array_map(static fn (int $n): array => [
                    'nomor' => $n,
                    'titik_ukur' => null,
                    'label' => (string) $n,
                    'satuan' => self::SATUAN,
                ], range(1, self::BARIS_FRAME)),
                'kolom' => [
                    ['kode' => 'diameter', 'label' => 'Ø Rangka (mm)', 'tipe' => 'angka', 'satuan' => self::SATUAN],
                    ['kode' => 'tinggi', 'label' => 'Ketinggian Rangka (mm)', 'tipe' => 'angka', 'satuan' => self::SATUAN],
                ],
                'pengulangan' => [1],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function bagianPenutup(): array
    {
        return [
            'kode' => 'penutup',
            'halaman' => 1,
            'judul' => 'Catatan & Tanda Tangan',
            'field' => [
                $this->field('catatan_teknisi', 'Catatan', 'teks_panjang'),
                $this->field('teknisi.nama', 'Calibrated by', 'teks', sumber: 'otomatis'),
                $this->field('reviewer.nama', 'Checked by', 'teks', sumber: 'otomatis'),
            ],
        ];
    }

    private function kalk(): SieveCalculator
    {
        return $this->kalk ??= new SieveCalculator;
    }
}
