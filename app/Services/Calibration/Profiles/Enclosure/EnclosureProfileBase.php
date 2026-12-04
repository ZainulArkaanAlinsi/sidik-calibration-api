<?php

namespace App\Services\Calibration\Profiles\Enclosure;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\EnclosureCalculator;
use App\Services\Calibration\Profiles\BentukSertifikatSuhu;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\TabelKalibratorEnclosure;
use App\Support\FormatMasterSertifikat;
use App\Support\GambarKhasSertifikat;
use App\Support\GridSensorMentah;
use App\Support\PenandaMetode;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Induk profil kalibrasi ENCLOSURE — logika bersama untuk kelima jenis enclosure
 * (Oven/Furnace/Bath/Inkubator/Refrigerator). BUKAN profil terdaftar sendiri;
 * yang didaftarkan di registry kelima anak-nya.
 *
 * ## Kenapa lima profil tipis, bukan satu `EnclosureProfile`
 *
 * `CalibrationProfileRegistry` mencocokkan SATU `nama_alat_kemampuan` per profil,
 * dan lampiran akreditasi (`database/data/kemampuan-kalibrasi.json`) memuat lima
 * baris CMC terpisah: Oven 1,5 (amb–300 °C), Furnace 3,0 (300–1000 °C), Bath 1,2
 * (0–100 °C), Inkubator 1,4 (15–100 °C), Refrigerator 1,5 (−20–10 °C). Jenis
 * enclosure itu IDENTITAS ALAT (oven tidak pernah jadi bath), jadi dia jadi
 * `nama_alat_kemampuan` seperti sepuluh alat lain — bukan kolom sesi. Mesin
 * hitung, budget, dan bentuk lembar kerjanya identik; yang beda cuma
 * [namaAlatKemampuan] + [kode] + kunci CMC-nya.
 *
 * ## Yang milik SESI (bukan alat): kalibrator & tipe sensor
 *
 * Enclosure yang sama bisa dikalibrasi pakai kalibrator berbeda hari ini vs
 * besok, dan tipe termokopel berbeda. Karena itu:
 *
 *  - **Merk kalibrator** (`constant`/`yokogawa`/`recorder`) dibaca dari
 *    `standards.merk` standar yang dicentang sesi — sama pola dengan TITS.
 *  - **Tipe sensor** (`Type N`/`Type K`) dari `calibration_sessions.tipe_sensor`,
 *    lewat `konteks` tiap titik.
 *
 * ## U95 PER SET POINT
 *
 * Beda dari TITS (satu U95 untuk seluruh sesi), tiap set point enclosure punya
 * budget & U95 sendiri — [u95PerTitik] `true`. Tetap lewat [hitungPerGrup]
 * karena tiap komponen "Type A"-nya statistik GRID (9 termokopel × 5 pengulangan
 * + Indikator), bukan STDEV satu deret yang muat di `komponenBudget()`.
 *
 * @see EnclosureCalculator
 * @see TabelKalibratorEnclosure
 * @see docs/pertanyaan-lab-enclosure.md
 */
abstract class EnclosureProfileBase extends CalibrationProfile
{
    use BentukSertifikatSuhu;

    /**
     * Oven, Furnace, Bath, Inkubator, Refrigerator membaca SATU tabel
     * (`tabel-kalibrator-enclosure.json`, master Constant_Yokogawa & Recorder).
     */
    public function kodePaketAcuan(): string
    {
        return 'enclosure';
    }

    public function namaPaketAcuan(): string
    {
        return 'Enclosure (Oven, Furnace, Bath, Inkubator, Refrigerator)';
    }

    /**
     * Skema `tabel-kalibrator-enclosure.json` untuk Studio Data Acuan — sama
     * untuk kelima profil. Alamat dari `docs/skrip/gen-tabel-kalibrator-enclosure.py`
     * (peta sel `database/data/peta-sel/enclosure.json`; master Recorder belum
     * dipetakan — selisih titik -20 °C antara JSON dan master, lihat peta).
     * Tiap tabel `titik => nilai` = satu lembar `baris` (kunci suhu teks).
     */
    public function skemaAcuan(): ?array
    {
        $kolom = static fn (string $kode, string $label, string $tipe, ?string $satuan, ?string $asal): array => [
            'kode' => $kode,
            'label' => $label,
            'tipe' => $tipe,
            'satuan' => $satuan,
            'asal' => $asal,
            'perlu_konfirmasi' => false,
        ];
        $baris = static fn (string $kode, string $label, string $jalur, string $kunci, string $labelNilai, ?string $asalKunci, ?string $asalNilai): array => [
            'kode' => $kode,
            'label' => $label,
            'jalur' => $jalur,
            'jenis' => 'baris',
            'kunci' => $kunci,
            'kolom' => [
                $kolom($kunci, $kunci === 'titik' ? 'Titik' : 'Tipe sensor', 'teks', $kunci === 'titik' ? '°C' : null, $asalKunci),
                $kolom('nilai', $labelNilai, 'desimal', '°C', $asalNilai),
            ],
            'boleh_tambah_baris' => false,
        ];
        $kode = static fn (string $s): string => strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $s));
        $huruf = static fn (int $k): string => Coordinate::stringFromColumnIndex($k);
        $CY = 'STANDAR KALIBRATOR';
        $RC = 'Standar_Kalibrator';
        $lembar = [];
        $tabel = static function (string $jalur, string $label, string $L, int $kNilai, int $b0, int $b1, string $jenisNilai) use (&$lembar, $baris, $kode, $huruf): void {
            $lembar[] = $baris($kode($jalur), $label, $jalur, 'titik', $jenisNilai, "{$L}!B{$b0}:B{$b1}", "{$L}!{$huruf($kNilai)}{$b0}:{$huruf($kNilai)}{$b1}");
        };

        // Meter Constant / Yokogawa (master Constant_Yokogawa): tipe => kolom pertama.
        foreach (['constant' => ['Constant', 3, ['PT100', 'Type K', 'Type N', 'Type B', 'Type T', 'Type R', 'Type S']], 'yokogawa' => ['Yokogawa', 14, ['PT100', 'Type K', 'Type N']]] as $merk => [$nama, $k0, $tipe]) {
            foreach ($tipe as $i => $t) {
                $tabel("meter/{$merk}/koreksi/{$t}", "Meter {$nama} — koreksi {$t}", $CY, $k0 + $i, 10, 27, 'Koreksi');
                $tabel("meter/{$merk}/u95/{$t}", "Meter {$nama} — U95 {$t}", $CY, $k0 + $i, 32, 49, 'U95');
            }

            $kl = $merk === 'constant' ? 'X' : 'Z';
            $kv = $merk === 'constant' ? 'Y' : 'AA';
            $lembar[] = $baris("meter_{$merk}_drift", "Meter {$nama} — drift", "meter/{$merk}/drift", 'tipe', 'U drift', "{$CY}!{$kl}6:{$kl}8", "{$CY}!{$kv}6:{$kv}8");
        }

        // Meter Recorder (master Recorder): 20 kanal per tipe.
        foreach (['Type N' => 3, 'Type K' => 23] as $t => $k0) {
            for ($ch = 1; $ch <= 20; $ch++) {
                $tabel("meter/recorder/koreksi/{$t}/{$ch}", "Meter Recorder — koreksi {$t} CH{$ch}", $RC, $k0 + $ch, 9, 24, 'Koreksi');
                $tabel("meter/recorder/u95/{$t}/{$ch}", "Meter Recorder — U95 {$t} CH{$ch}", $RC, $k0 + $ch, 30, 45, 'U95');
            }
        }

        $lembar[] = $baris('meter_recorder_drift', 'Meter Recorder — drift', 'meter/recorder/drift', 'tipe', 'U drift', "{$RC}!AT8:AT9", "{$RC}!AU8:AU9");

        // Sensor termokopel: [kanal pertama, kanal terakhir, kolom kanal pertama].
        foreach ([
            'yoko' => ['Constant_Yokogawa', $CY, ['Type K' => [1, 16, 4], 'Type N' => [3, 12, 20]], [64, 78], [85, 99], ['X', 'Y', 12, 14]],
            'recorder' => ['Recorder', $RC, ['Type K' => [1, 16, 24], 'Type N' => [3, 12, 4]], [53, 67], [72, 86], ['AT', 'AU', 15, 16]],
        ] as $wb => [$nama, $L, $tipe, [$kb0, $kb1], [$ub0, $ub1], [$kl, $kv, $db0, $db1]]) {
            foreach ($tipe as $t => [$c0, $c1, $k0]) {
                for ($ch = $c0; $ch <= $c1; $ch++) {
                    $tabel("sensor/{$wb}/koreksi/{$t}/{$ch}", "Sensor {$nama} — koreksi {$t} #{$ch}", $L, $k0 + $ch - $c0, $kb0, $kb1, 'Koreksi');
                    $tabel("sensor/{$wb}/u95/{$t}/{$ch}", "Sensor {$nama} — U95 {$t} #{$ch}", $L, $k0 + $ch - $c0, $ub0, $ub1, 'U95');
                }
            }

            $lembar[] = $baris("sensor_{$wb}_drift", "Sensor {$nama} — drift", "sensor/{$wb}/drift", 'tipe', 'U drift', "{$L}!{$kl}{$db0}:{$kl}{$db1}", "{$L}!{$kv}{$db0}:{$kv}{$db1}");
        }

        // Titik indeks kalibrator = gabungan kolom suhu tabel koreksi lalu U95 (urutan = data).
        $lembar[] = [
            'kode' => 'index_temps',
            'label' => 'Titik indeks kalibrator',
            'jalur' => 'index_temps',
            'jenis' => 'objek',
            'kunci' => null,
            'kolom' => [
                $kolom('yoko', 'Constant_Yokogawa', 'daftar_teks', '°C', null),
                $kolom('recorder', 'Recorder', 'daftar_teks', '°C', null),
            ],
            'boleh_tambah_baris' => false,
        ];

        return [
            'skema_versi' => 1,
            'sumber_json' => 'tabel-kalibrator-enclosure.json',
            'lembar' => $lembar,
        ];
    }

    /** Metode kalibrasi enclosure — `DATABASE!C68` master. */
    public const KODE_METODE = 'SIDIK-IK-CAL-0501_Rev.6';

    /**
     * Nomor formulir lembar kerja enclosure — dari kertasnya sendiri.
     *
     * Sebelumnya `null` dengan catatan "ditanyakan ke lab", karena satu-satunya
     * nomor yang kelihatan waktu itu (`SIDIK-FM-CAL-2403_Rev. 0`) ternyata
     * formulir sertifikat bersama, bukan lembar kerja. Pertanyaannya sekarang
     * sudah terjawab: pemilik proyek mengirim lembar kerjanya langsung, dan
     * kop halamannya bernomor `SIDIK-FM-CAL-0504 Rev.3`.
     *
     * Sengaja dipisah dari [KODE_METODE]: yang satu menomori LEMBAR KERJANYA,
     * yang satu menomori INSTRUKSI KERJA di baliknya. Dua-duanya naik revisi
     * sendiri-sendiri, dan menyamakannya bikin lembar tercetak mengaku ikut
     * revisi yang bukan revisinya.
     */
    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0504_Rev.3';

    public const SATUAN = '°C';

    /** Jumlah pengulangan per termokopel di master (`INPUT DATA` kolom 1–5). */
    public const PENGULANGAN = 5;

    /**
     * Termokopel minimum per set point supaya Keseragaman & Variasi punya arti.
     *
     * Bukan [EnclosureCalculator::SENSOR_MASTER]: chamber kecil kadang dipetakan
     * dengan titik lebih sedikit, dan memblokirnya di 9 bikin sesi yang sah
     * nggak bisa disimpan — grid yang lebih tipis dari master dicatat di jejak
     * audit, bukan ditolak. Tapi di bawah DUA keduanya bukan sekadar kurang
     * teliti: nggak ada selisih antar-posisi buat diukur sama sekali.
     */
    public const MIN_SENSOR = 2;

    /** Kode `penyimpangan` butir [penahanTerbit] untuk set point di luar jangkauan. */
    public const KODE_LUAR_JANGKAUAN = 'enclosure_luar_jangkauan';

    /**
     * Tiga baris "Standar used" yang TERCETAK di formulir
     * `SIDIK-FM-CAL-0504 Rev.3`, apa adanya dari kertasnya.
     *
     * Ditulis di sini, bukan ditarik dari master standar, karena yang dituntut
     * lembar ini "ceklis mana yang dipakai dari tiga yang tercetak" — bukan
     * "pilih dari seluruh standar lab". Kalau ditarik dari master, daftarnya
     * ikut berubah tiap ada standar baru dan lembarnya berhenti cocok sama
     * kertas yang ditandatangani.
     *
     * `cocok` dipakai mencocokkan ke baris master standar lewat nama ATAU
     * nomor seri — nomor serinya yang paling jarang salah ketik.
     *
     * Catatan: Victor 14+ masih tercetak di kertas Rev.3, TAPI di master TITS
     * yang sekarang Victor sudah dihapus (FORM VALIDASI rev. 11, 24 Mei 2024:
     * "Remove std. Victor / Add std kalibrator yokogawa"), dan sheet tabel
     * koreksinya sudah nggak ada — `Index_Victor_*` semuanya `#REF!`. Jadi
     * baris kedua ini kemungkinan besar sisa cetakan lama. Dibiarkan tampil
     * karena kertas yang dipegang teknisi memang masih begitu; yang nggak boleh
     * adalah lembar di HP beda dari lembar di tangan.
     *
     * ## Yokogawa DITAMBAHKAN, Victor tetap tinggal
     *
     * Kertas Rev.3 nyetak tiga baris dan Yokogawa BUKAN salah satunya — padahal
     * dia kalibrator enclosure yang paling kepakai: master olah datanya sendiri
     * bernama `Master Olah Data_Suhu_Enclosure_Constant_Yokogawa.xlsm`, sesi
     * acuan `EnclosureSesiTest` memakainya, dan `TabelKalibratorEnclosure::MERK`
     * sudah lama punya tabel koreksinya.
     *
     * Akibat kalau dibiarkan: teknisi yang mengalibrasi pakai Yokogawa NGGAK
     * PUNYA baris buat dicentang. Dia nggak dapat error — dia cuma nggak bisa
     * menautkan standar, `merkKalibrator()` pulang null, dan SELURUH titiknya
     * nggak kehitung. Itu persis kegagalan yang dilaporkan 26 Agt 2026.
     *
     * Yang menambahkannya bukan tebakan: FORM VALIDASI rev. 11 yang dikutip di
     * atas berbunyi "Add std kalibrator yokogawa". Jadi ini menjalankan
     * keputusan lab yang sudah tertulis, cuma belum nyampe ke kertas Rev.3.
     *
     * Victor SENGAJA nggak dibuang walau rev. 11 minta dihapus: kertas yang
     * dipegang teknisi masih memuatnya, dan baris yang hilang dari layar bikin
     * dia mengira salah lembar. Karena `terdaftar` sekarang dihitung dari master
     * (lihat `tautkanStandar()`), Victor bakal tampil apa adanya sebagai baris
     * yang NGGAK terdaftar — jujur, bukan disembunyikan.
     */
    public const STANDARD_TERCETAK = [
        [
            'label' => 'Temperature Calibrator / Constant / 40T / 99875850',
            'cocok' => ['Temperature Calibrator Constant 40T', '99875850'],
        ],
        [
            'label' => 'Temperature Calibrator / Yokogawa / CA 150 Handy Cal / 23P1005',
            'cocok' => ['Temperature Calibrator Yokogawa CA 150 Handy Cal', '23P1005'],
        ],
        [
            'label' => 'Temperature Calibrator / Victor / Victor 14+ / 992613877',
            'cocok' => ['Temperature Calibrator Victor 14+', '992613877'],
        ],
        [
            'label' => 'Temperature Recorder / Graptech / GL840-SDWV / C305B1470',
            'cocok' => ['Temperature Recorder Graptech GL840-SDWV', 'C305B1470'],
        ],
    ];

    private ?EnclosureCalculator $kalkulator = null;

    public function __construct(private readonly TabelKalibratorEnclosure $tabel = new TabelKalibratorEnclosure) {}

    /** Kode stabil profil — di-supply anak (`oven`/`bath`/…). */
    abstract public function kode(): string;

    /**
     * Ejaan PERSIS seperti di lampiran akreditasi & `kemampuan-kalibrasi.json`
     * (`Oven`/`Furnace`/`Bath`/`Inkubator`/`Refrigerator`). Kunci pencocokan ke
     * `equipments.nama_alat_kemampuan` DAN ke baris CMC.
     */
    abstract public function namaAlatKemampuan(): string;

    /**
     * Jalur foto AI DITOLAK buat kelima lembar Enclosure.
     *
     * Dua penanda bentuk (`kolom_suhu`, `standar_di_baris`) cuma sanggup
     * menggambarkan lembar "titik ukur × Repeat". Kertas Enclosure bentuknya
     * GRID — 9 termokopel × 5 pembacaan per set point, plus baris Indikator &
     * Suhu Ruang — dan nggak ada kombinasi dua penanda itu yang
     * menggambarkannya.
     *
     * Tanpa penolakan ini, yang terjadi bukan error. Prompt & skema JSON yang
     * dikirim ke pembaca foto dibangun dari dua penanda itu, jadi modelnya
     * diminta membaca tabel yang NGGAK PERNAH ADA di kertasnya — dan yang balik
     * ke teknisi angka ngawur yang kelihatan wajar, di lembar yang hasilnya
     * masuk sertifikat terakreditasi.
     *
     * Ini penolakan yang sama persis dengan Autoklaf (matriks 7 besaran × 5
     * titik waktu) dan TIDS (dua tabel interval waktu). Ketiganya sekarang
     * lengkap; sebelum ini cuma Enclosure yang ketinggalan, dan ketinggalannya
     * nggak bergejala.
     *
     * Yang TIDAK ikut ditolak: jalur OCR template lokal (`PINDAI LEMBAR
     * KERJA`). Dia nggak pakai dua penanda ini sama sekali — dia pakai berkas
     * geometri per sel, dan sejak `TemplateLembarKerja` bisa menerjemahkan
     * grid, kelima lembar ini punya 55 sel yang sah.
     *
     * @return array{kolom_suhu: bool, standar_di_baris: bool, didukung?: bool}
     */
    public function bentukPindaiFoto(): array
    {
        return ['kolom_suhu' => true, 'standar_di_baris' => false, 'didukung' => false];
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_ENCLOSURE;
    }

    public function besaran(): string
    {
        return 'suhu';
    }

    /** Tidak divonis PASS/FAIL — master enclosure nggak punya batas keberterimaan. */
    public function punyaToleransi(): bool
    {
        return false;
    }

    /** Tiap set point punya U95 sendiri (kolom `U95% ±` per baris di sertifikat). */
    public function u95PerTitik(): bool
    {
        return true;
    }

    /** Tiap set point GRID: 9 termokopel × 5 + Indikator. Lihat [hitungPerGrup]. */
    public function butuhGridSensor(): bool
    {
        return true;
    }

    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        return self::SATUAN;
    }

    /** Kolom hasil sertifikat: satu desimal (`SERTIFIKAT` blok sebaran). */
    public function desimalSertifikat(): ?int
    {
        return 1;
    }

    /**
     * Desimal cetak sertifikat Enclosure per VARIAN master — format angka sel
     * sheet `SERTIFIKAT` (dibaca dari kedua `.xlsm`, 15 Okt 2026). `null` =
     * format `General` (nol di belakang dibuang).
     *
     *   Constant/Yokogawa: B25 `0.0`, F25:S36 `0.0`, U25 `0.0`, P37 `0`,
     *                      C42 `0.0`, E42 `0.0`, J42/L42/O42 `0.0`
     *   Recorder:          B25 `0.0`, F25:S29 `0.00`, U25 `0.0`, N47 `0`,
     *                      C41 `General`, E41 `0.00`, J41/L41/O41 `0.00`
     *
     * Keputusan pemilik proyek 15 Okt 2026: cetak persis seperti Excel. Baris
     * Koreksi Recorder (`F26..`) tidak ikut terbaca waktu itu dan diasumsikan
     * sama dengan baris Terukur di atasnya (`0.00`) — lihat pertanyaan lab #14.
     *
     * @var array<string, array<string, int|null>>
     */
    public const FORMAT_CETAK = [
        'constant_yokogawa' => [
            'indikator' => 1, 'terukur' => 1, 'koreksi' => 1, 'u95' => 1, 'k' => 0,
            'setting' => 1, 'indikator_kinerja' => 1, 'kinerja' => 1,
        ],
        'recorder' => [
            'indikator' => 1, 'terukur' => 2, 'koreksi' => 2, 'u95' => 1, 'k' => 0,
            'setting' => null, 'indikator_kinerja' => 2, 'kinerja' => 2,
        ],
    ];

    /**
     * Format kolom `Suhu Setting` blok Kinerja per BARIS set point yang beda
     * dari [FORMAT_CETAK] (indeks set point 0-basis => desimal; `null` =
     * General). Master Constant/Yokogawa memformat `SERTIFIKAT!C42:C45` `0.0`
     * tetapi `C46:C47` (set point ke-5 & ke-6) `General` — dibaca dari .xlsm
     * asli 22 Okt 2026. K-50-15: sertifikat = lembar SERTIFIKAT master persis,
     * jadi set point 5/6 tercetak General (`45`, bukan `45.0`). Recorder:
     * seluruh kolom General (`FORMAT_CETAK['recorder']['setting']`).
     *
     * @var array<string, array<int, int|null>>
     */
    public const FORMAT_SETTING_PER_BARIS = [
        'constant_yokogawa' => [4 => null, 5 => null],
    ];

    /**
     * Format kolom `Pembacaan Indikator Enklosur` tabel Sebaran Suhu per BARIS
     * set point yang beda dari [FORMAT_CETAK] (indeks 0-basis => desimal).
     * Master Constant/Yokogawa memformat `SERTIFIKAT!B25:B31` `0.0` tetapi
     * `B33`/`B35` (set point ke-5 & ke-6) `0.00` — dibaca dari .xlsm asli
     * 22 Okt 2026 (temuan F-1 paritas format). K-50-15: dicetak persis master;
     * pertanyaan lab `docs/pertanyaan-lab-format-sertifikat.md` #2.
     *
     * @var array<string, array<int, int|null>>
     */
    public const FORMAT_INDIKATOR_PER_BARIS = [
        'constant_yokogawa' => [4 => 2, 5 => 2],
    ];

    /**
     * Ukuran huruf MEDIAN lembar `SERTIFIKAT` master Enclosure Recorder setelah
     * diskala ke A4 (pt) — cara ukur sama dengan
     * `FormatMasterSertifikat::FONT_MEDIAN_PT` (median huruf `sertifikat.terang.pdf`
     * x 595,3 / lebar halaman; audit 11 Nov: oven 7,44). Dipakai varian Recorder
     * profil yang belum menyatakan ukurannya sendiri (S-4: Bath, Furnace,
     * Refrigerator); jatuh ke tangga lama bila 0,95-1,00 x ini tidak muat satu
     * halaman (`SkalaUkuranSertifikat`).
     *
     * Satu sumber: nilainya DIBACA dari baris `oven` tabel
     * `FormatMasterSertifikat::FONT_MEDIAN_PT` (Oven memakai lembar Recorder yang
     * sama), tidak diketik ulang di sini.
     */
    public const FONT_MASTER_RECORDER_PT = FormatMasterSertifikat::FONT_MEDIAN_PT['oven'];

    /** @return array{varian: string, desimal: array<string, int|null>, desimal_setting_baris: array<int, int|null>, desimal_indikator_baris: array<int, int|null>} */
    public function formatCetakSertifikat(?string $merkKalibrator): array
    {
        $varian = $merkKalibrator === TabelKalibratorEnclosure::MERK_BERKANAL ? 'recorder' : 'constant_yokogawa';

        return [
            'varian' => $varian,
            'desimal' => self::FORMAT_CETAK[$varian],
            'desimal_setting_baris' => self::FORMAT_SETTING_PER_BARIS[$varian] ?? [],
            'desimal_indikator_baris' => self::FORMAT_INDIKATOR_PER_BARIS[$varian] ?? [],
        ];
    }

    /** U95: dua desimal. */
    public function desimalU95(): ?int
    {
        return 2;
    }

    /**
     * `k` dicetak presisi penuh di master (`SERTIFIKAT!P37 = 1,9616…`), tidak
     * dibulatkan seperti alat lain. Ditiru; ditanyakan ke lab. Dua desimal
     * dipilih supaya tetap kebaca — lihat `docs/pertanyaan-lab-enclosure.md` #9.
     */
    public function desimalFaktorCakupan(): ?int
    {
        return 2;
    }

    public function desimalSuhuEnv(): ?int
    {
        return 1;
    }

    public function desimalKelembabanEnv(): ?int
    {
        return 1;
    }

    /** Kalibrator dibaca nominal — koreksinya dari sertifikatnya sendiri. */
    public function standarBerkurvaSuhu(): bool
    {
        return false;
    }

    /**
     * Bentuk lembar SERTIFIKAT master enclosure (`171` Constant Yokogawa,
     * `172` Recorder; K-50-15) di luar dua bagian tabelnya: kolom Standard
     * used tanpa titik dua (`I52:Q52`) dan `Issuance Date` tanpa titik dua
     * (`B59`), sama di kedua master.
     *
     * `Thermocouple Position :` (`F18`) + GAMBAR posisi sensor kubus 1-9
     * (`171!J17`, `172!I17`) dicetak lewat `gambar_khas` (G2,
     * `GambarKhasSertifikat`); ukuran & posisi beda per master, jadi varian
     * dipilih dari merk kalibrator seperti `formatCetakSertifikat`.
     *
     * S-4 (banding ulang 12 Nov 2026; berlaku Bath, Furnace, Refrigerator, dan
     * juga Oven/Inkubator karena satu kelas dasar dan satu pasang master):
     *
     * - `kapasitas_master` (R7/P3): `171!F14` = `INPUT DATA!E15` dan `I14` =
     *   `E16` (`100 °C / 0.1 °C`) — satu angka kapasitas yang DIKETIK, bukan
     *   rentang `0–100`. Lihat [kapasitasCetakMaster].
     * - `tanggal_master.tambah_hari` (R6/P2): Issuance Date `171!B60` =
     *   `'INPUT DATA'!E168` = `P16+1` (Constant Yokogawa) dan `172!B60` =
     *   `'INPUT DATA'!E100` = `P16+4` (Recorder); `P16` = Calibration Date
     *   (`O11`). Varian dipilih dari merk kalibrator, sama dengan diagram.
     * - `judul_kelompok_master`: judul blok `A) Sebaran Suhu` (`171!B21`) dan
     *   `B) Kinerja Enklosur` (`B39`) bercampur huruf besar-kecil, bukan kapital.
     * - `font_master_pt` varian Recorder: huruf mengikuti median lembar `172`
     *   ([FONT_MASTER_RECORDER_PT]) — Oven sudah begitu lewat
     *   `FormatMasterSertifikat::FONT_MEDIAN_PT`; Bath/Furnace/Refrigerator Recorder
     *   tercetak 0,81 x master (6,0 pt, mode padat) sebelum S-4. Varian Constant
     *   Yokogawa tidak diubah (0,93 x master).
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        $induk = parent::tataLetakSertifikat($sesi);
        $recorder = $this->merkKalibrator($sesi->rawMeasurements->first()?->standard ?? $sesi->standard) === TabelKalibratorEnclosure::MERK_BERKANAL;
        $fontMaster = $induk['font_master_pt'] ?? ($recorder ? self::FONT_MASTER_RECORDER_PT : null);

        return [
            ...$induk,
            'kolom_standar_digunakan' => self::kolomStandarSuhuMaster(),
            'label_tanggal_terbit' => 'Issuance Date',
            'tanggal_master' => [
                ...($induk['tanggal_master'] ?? ['kepala' => 'en', 'terbit' => 'en']),
                'tambah_hari' => $recorder ? 4 : 1,
            ],
            'kapasitas_master' => ['graduasi' => 'resolusi'],
            'judul_kelompok_master' => true,
            ...($fontMaster === null ? [] : ['font_master_pt' => $fontMaster]),
            'gambar_khas' => GambarKhasSertifikat::untuk($recorder ? 'enclosure_recorder' : 'enclosure_constant_yokogawa'),
        ];
    }

    /**
     * Kapasitas yang dicetak master (`171!F14` = `INPUT DATA!E15`, diketik):
     * isian `spesifikasi_alat.kapasitas` ("Kapasitas Alat" di lembar kerja).
     * Belum diisi = rentang atas alat terdaftar (`equipments.range_max`);
     * tidak ada angka yang ditebak.
     */
    public function kapasitasCetakMaster(CalibrationSession $sesi): float|int|string|null
    {
        $kapasitas = $sesi->spesifikasi_alat['kapasitas'] ?? null;

        return is_numeric($kapasitas) ? (float) $kapasitas : parent::kapasitasCetakMaster($sesi);
    }

    /**
     * SENGAJA `null` (S-4, R5): lembar SERTIFIKAT master enclosure (`171`, `172`)
     * tidak punya baris `Standar: …, Sensor: …, Enclosure: …` di bawah
     * `Calibration Report :` — kalibrator dan sensor sudah ada di tabel
     * Standard used (`B53:Q54`), jenis alat di Equipment Name (`F10`). Baris
     * itu karangan aplikasi. Hanya sertifikat BARU kehilangannya (hasil hook
     * ini dibekukan di `snapshot.catatan_atas_hasil`).
     */
    public function catatanAtasTabelHasil(CalibrationSession $sesi): ?string
    {
        return null;
    }

    /**
     * SENGAJA `null` — enclosure nggak punya budget per titik lewat jalur
     * standar. U95 tiap set point lahir dari grid lewat [hitungPerGrup].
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
     * Kunci saklar `parameter_metode` efek radiasi & pembebanan jenis ini, atau `null` (jenis tanpa saklar: aturan
     * lama, tanpa penanda). Hanya [BathProfile] yang mengisinya (`bath.radiasi_pembebanan`, 4 Des 2026).
     */
    protected function kunciRadiasiPembebanan(): ?string
    {
        return null;
    }

    /**
     * Alasan "perlu dicek TM" tambahan untuk satu set point (mis. sel master yang diragukan). Bawaan kosong.
     *
     * @return list<string>
     */
    protected function raguTambahan(string $merk, int $titikKe): array
    {
        return [];
    }

    /**
     * Satu set point dihitung menurut saklar [kunciRadiasiPembebanan]. Tanpa saklar: satu hitungan, penanda `null`
     * (jenis lain tidak berubah satu byte). Dengan saklar: `aturan_jenis_lain` (radiasi & pembebanan seperti jenis
     * lain), `nol_master_12nov` (keduanya nol), `terbesar` (bawaan: dua-duanya dihitung, dipilih U95 sertifikat yang
     * lebih besar; seri = aturan jenis lain). Penanda menyimpan U95 kedua versi.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $hitung
     * @param  array<string, mixed>  $spek
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    private function hitungDenganSaklar(callable $hitung, array $spek, string $merk, int $titikKe): array
    {
        $kunci = $this->kunciRadiasiPembebanan();

        if ($kunci === null) {
            return [$hitung($spek), null];
        }

        $pilihan = app(ParameterKeputusanMetode::class)->nilai($kunci);
        $lain = $hitung([...$spek, 'radiasi_pembebanan_nol' => false]);
        $nol = $hitung([...$spek, 'radiasi_pembebanan_nol' => true]);
        $sumber = match ($pilihan) {
            'nol_master_12nov' => 'nol_master_12nov',
            'terbesar' => $nol['u95_sertifikat'] > $lain['u95_sertifikat'] ? 'nol_master_12nov' : 'aturan_jenis_lain',
            default => 'aturan_jenis_lain',
        };
        $hasil = $sumber === 'nol_master_12nov' ? $nol : $lain;

        $penanda = PenandaMetode::buat(
            $kunci,
            $pilihan,
            $sumber,
            [
                sprintf(
                    'Efek radiasi & pembebanan %s: master 12 Nov 2026 mengosongkannya, aturan jenis lain memakainya; '
                    .'belum disahkan TM. U95 memakai versi %s (saklar %s = %s).',
                    $this->namaAlatKemampuan(),
                    $sumber,
                    $kunci,
                    $pilihan,
                ),
                ...$this->raguTambahan($merk, $titikKe),
            ],
            [
                'u95_aturan_jenis_lain' => $lain['u95_sertifikat'],
                'u95_nol_master_12nov' => $nol['u95_sertifikat'],
                'u_hitung_aturan_jenis_lain' => $lain['ketidakpastian_diperluas'],
                'u_hitung_nol_master_12nov' => $nol['ketidakpastian_diperluas'],
            ],
        );

        return [$hasil, $penanda];
    }

    /**
     * Hitung seluruh sesi enclosure — satu baris hasil per SET POINT.
     *
     * Tiap `$titik` = satu set point, dan grid-nya (`sensor_grid` + `indikator`)
     * dibawa lewat `konteks` — diisi controller dari request atau seeder dari
     * master. Merk kalibrator dari `standards.merk`, tipe sensor dari
     * `konteks['tipe_sensor']`.
     *
     * @param  list<array{titik_ke: int, titik_ukur: float, standard: Standard, konteks?: array<string, mixed>}>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        $titik = array_values($titik);
        $konteks = $titik[0]['konteks'] ?? [];
        $tipe = $this->normalkanTipeSensor($konteks['tipe_sensor'] ?? null);
        $merk = $this->merkKalibrator($titik[0]['standard'] ?? null);

        $kurang = $this->syaratKurang($merk, $tipe, $titik[0]['standard'] ?? null);

        if ($kurang !== null) {
            return $this->semuaBelum($titik, $kurang);
        }

        $kemampuan = $this->kemampuanEnclosure($equipment);

        if ($kemampuan === null) {
            return $this->semuaBelum($titik, sprintf(
                'CMC buat enclosure "%s" belum ada di master kemampuan kalibrasi — jalankan '
                .'CalibrationCapabilitySeeder dulu.',
                $this->namaAlatKemampuan(),
            ));
        }

        $spek = [
            'merk' => $merk,
            'tipe_sensor' => $tipe,
            'cmc' => (float) $kemampuan->ketidakpastian_terbaik,
            'resolusi_alat' => (float) ($equipment->resolusi ?: 0.1),
        ];

        $hitungan = [];
        $belumDihitung = [];

        foreach ($titik as $t) {
            $grid = $t['konteks']['sensor_grid'] ?? null;
            $indikator = $t['konteks']['indikator'] ?? null;

            if (! is_array($grid) || $grid === [] || ! is_array($indikator) || $indikator === []) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Set point %s °C belum punya grid termokopel/Indikator lengkap — nggak bisa dihitung.',
                        $this->angka((float) $t['titik_ukur']),
                    ),
                ];

                continue;
            }

            // Keseragaman itu selisih antar-POSISI di dalam chamber. Dengan satu
            // termokopel selisih itu nggak ada isinya, dan yang tercetak di
            // kolom Keseragaman jadi `0,0` — dibaca pelanggan sebagai "sudah
            // dibuktikan seragam" padahal yang benar "belum diukur". Master
            // pakai 9 titik; di bawah dua nggak bisa dihitung sama sekali.
            if (count($grid) < self::MIN_SENSOR) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Set point %s °C cuma punya %d termokopel. Keseragaman & Variasi butuh minimal %d '
                        .'posisi (master pakai %d) — dengan satu sensor keduanya keluar 0,0 seolah sudah terbukti.',
                        $this->angka((float) $t['titik_ukur']),
                        count($grid),
                        self::MIN_SENSOR,
                        EnclosureCalculator::SENSOR_MASTER,
                    ),
                ];

                continue;
            }

            $hitung = fn (array $spekHitung): array => ($this->kalkulator ??= new EnclosureCalculator($this->tabel))->hitungSetpoint(
                array_map(static fn (array $s): array => [
                    'no' => (int) $s['no'],
                    'channel' => isset($s['channel']) ? (int) $s['channel'] : null,
                    'pembacaan' => array_map('floatval', $s['pembacaan']),
                ], array_values($grid)),
                array_map('floatval', array_values($indikator)),
                (float) $t['titik_ukur'],
                $spekHitung,
                (int) $t['titik_ke'],
            );

            [$hasil, $penanda] = $this->hitungDenganSaklar($hitung, $spek, $merk, (int) $t['titik_ke']);

            // Koreksi yang nggak ketemu di tabel bikin set point ini nggak boleh
            // terbit — sebaran suhu & keseragaman yang tercetak ikut salah, bukan
            // cuma U95. Lihat [EnclosureCalculator::hitungSensor].
            if ($hasil['koreksi_hilang'] !== []) {
                // Kalibrator sudah tahu KENAPA tiap koreksi hilang — kanal yang
                // kosong beda sebab dari nomor termokopel yang nggak ada di
                // tabel — dan sebab itu ikut disebut di sini.
                //
                // Sebelumnya cuma nomornya yang dicetak, jadi sesi Recorder yang
                // termokopelnya lupa diisi Channel dapat pesan "cek nomor
                // termokopel" — persis instruksi yang SALAH: nomornya sudah
                // benar, yang kosong kolom Channel-nya. Teknisi disuruh
                // membongkar penomoran yang nggak ada masalahnya.
                $kanalKosong = false;
                $luarTabel = false;

                $rincian = array_map(
                    static function (array $h) use (&$kanalKosong, &$luarTabel): string {
                        $sebab = [];

                        foreach ($h['hilang'] as $apa) {
                            // Di luar rentang tabel, atau di dalam rentang tanpa baris
                            // tepat di index itu (E26-1, Recorder 10 °C): dua-duanya
                            // data tabel yang kosong di suhu ini.
                            if (str_contains($apa, ' di luar tabel ') || str_contains($apa, ' tidak punya baris index ')) {
                                $luarTabel = true;
                                $sebab[] = $apa;

                                continue;
                            }

                            if ($apa === 'meter (kanal kosong)') {
                                $kanalKosong = true;
                                $sebab[] = 'nomor Channel belum diisi';

                                continue;
                            }

                            $sebab[] = $apa === 'meter'
                                ? 'koreksi kalibrator nggak ketemu'
                                : 'koreksi sensor nggak ketemu';
                        }

                        return sprintf('no. %d (%s)', $h['no'], implode(' & ', $sebab));
                    },
                    $hasil['koreksi_hilang'],
                );

                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Set point %s °C: termokopel %s di tabel kalibrator %s (%s). '
                        .'Koreksi yang hilang nggak boleh dianggap nol. %s',
                        $this->angka((float) $t['titik_ukur']),
                        implode(', ', $rincian),
                        TabelKalibratorEnclosure::MERK_TERCETAK[$merk] ?? $merk,
                        $tipe,
                        match (true) {
                            $kanalKosong => 'Isi kolom Channel (CH1..CH20) tiap termokopel — koreksi meter Recorder dibaca per kanal.',
                            $luarTabel => 'Data tabel sensor kosong di suhu ini, isi di Studio (paket acuan tabel kalibrator '
                                .'enclosure), lalu hitung ulang sesi. Nilai titik tepi atau baris tetangga tidak dipakai dan '
                                .'tidak dianggap nol; set point lain tetap dihitung.',
                            default => 'Cek nomor termokopelnya'
                                .($tipe === 'Type N' ? ' — sertifikat sensor Type N lab mulai dari no. 3.' : '.'),
                        },
                    ),
                ];

                continue;
            }

            // Termokopel yang pembacaannya kurang dari 4 nggak bisa dijalankan
            // lewat peta kolom master tanpa menebak isi kolom yang kosong, dan
            // tebakan itu mendarat di kolom Sebaran Suhu yang tercetak.
            // Lihat [EnclosureCalculator::MIN_PEMBACAAN].
            if ($hasil['pembacaan_kurang'] !== []) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Set point %s °C: termokopel %s pembacaannya kurang dari %d. Lengkapi dulu — '
                        .'kolom yang kosong nggak boleh ditebak dari pembacaan sebelumnya.',
                        $this->angka((float) $t['titik_ukur']),
                        implode(', ', array_map(
                            static fn (array $p): string => sprintf('no. %d (%d pembacaan)', $p['no'], $p['jumlah']),
                            $hasil['pembacaan_kurang'],
                        )),
                        EnclosureCalculator::MIN_PEMBACAAN,
                    ),
                ];

                continue;
            }

            $hitungan[] = $this->barisHitungan($hasil, $t['standard'], $kemampuan, $penanda);
        }

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);
        usort($belumDihitung, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $belumDihitung];
    }

    /**
     * Penahanan untuk set point yang tabelnya kosong, SEMPIT (keputusan pemilik
     * 4 Des 2026: penahanan hanya untuk angka yang memang tidak bisa dihitung,
     * dan itu tampil sebagai `belum_dihitung`, bukan menahan sesi).
     *
     * Set point yang index termokopelnya di luar rentang tabel kalibrator/sensor,
     * atau di dalam rentang tanpa baris tepat di index itu (E26-1, Recorder
     * 10 °C), kini `belum_dihitung` per titik di [hitungPerGrup]; set point lain
     * tetap dihitung dan sesinya boleh terbit (titik tak terhitung = PERINGATAN
     * `titik_tidak_terhitung` validator, tidak tercetak di sertifikat).
     *
     * Yang masih DITAHAN hanya hasil tersimpan yang BASI: titik seperti itu yang
     * sudah punya baris `uncertainty_calculations` (dihitung kode lama dengan
     * nilai titik tepi atau baris tetangga). Tanpa penahanan ini angka basi itu
     * ikut terbit. Lepas dengan menyimpan ulang atau `kalibrasi:hitung-ulang`
     * sesi; titiknya lalu jadi `belum_dihitung` dan barisnya hilang.
     *
     * Dibaca dari pembacaan MENTAH (`pembacaanTahanTerbit`) dan relasi hasil hitung
     * yang dimuat bersama daftar sesi; tanpa [hitungPerGrup] (hook ini dipanggil
     * `CalibrationResource` di tiap baris daftar).
     */
    public function penahanTerbit(CalibrationSession $sesi): array
    {
        $butir = parent::penahanTerbit($sesi);

        if (! $sesi->exists || $sesi->equipment === null) {
            return $butir;
        }

        $perTitik = $sesi->pembacaanTahanTerbit
            ->filter(static fn (RawMeasurement $m): bool => $m->titik_ukur !== null)
            ->groupBy('titik_ke')
            ->sortKeys();

        if ($perTitik->isEmpty()) {
            return $butir;
        }

        $tersimpan = $sesi->uncertaintyCalculations->pluck('titik_ke')->map(static fn ($k): int => (int) $k)->all();

        if ($tersimpan === []) {
            return $butir;
        }

        $merk = $this->merkKalibrator($perTitik->first()->first()->standard ?? $sesi->standard);
        $tipe = $this->normalkanTipeSensor($sesi->tipe_sensor);

        // Tanpa merk/tipe, tabel mana pun belum bisa dibaca; titiknya tidak dihitung
        // ([syaratKurang]) dan tidak punya baris tersimpan yang bisa basi.
        if ($merk === null || $tipe === null) {
            return $butir;
        }

        $kalkulator = $this->kalkulator ??= new EnclosureCalculator($this->tabel);

        foreach ($perTitik as $ke => $baris) {
            if (! in_array((int) $ke, $tersimpan, true)) {
                continue;
            }

            $setpoint = (float) $baris->first()->titik_ukur;
            $sebab = [];

            foreach (GridSensorMentah::dari($baris)['sensor_grid'] ?? [] as $s) {
                if (count($s['pembacaan']) === 0) {
                    continue;
                }

                $periksa = $kalkulator->periksaJangkauanSensor($s, $merk, $tipe);

                foreach ([...$periksa['luar'], ...$periksa['tanpa_baris']] as $apa) {
                    $sebab[] = sprintf('termokopel no. %d: %s', $s['no'], $apa);
                }
            }

            if ($sebab === []) {
                continue;
            }

            $sebab = array_values(array_unique($sebab));
            $ringkas = implode('; ', $sebab);

            $butir[] = [
                'penyimpangan' => self::KODE_LUAR_JANGKAUAN,
                'pesan' => sprintf(
                    'Titik ke-%d (set point %s °C) punya hasil hitung tersimpan, padahal data tabel sensor kosong di suhu ini: %s. '
                    .'Hasil itu dihitung dengan nilai tabel tetangga dan tidak boleh terbit. Simpan ulang atau hitung ulang sesi '
                    .'supaya titik ini jadi belum_dihitung (set point lain tetap terbit), atau isi tabelnya di Studio.',
                    $ke, $this->angka($setpoint), rtrim($ringkas, '. '),
                ),
                'konteks' => [
                    'profil' => $this->kode(),
                    'titik_ke' => (int) $ke,
                    'set_point' => $setpoint,
                    'sebab' => $sebab,
                    'alasan' => sprintf('hasil tersimpan titik ke-%d basi, data tabel sensor kosong (%s)', $ke, rtrim($sebab[0], '. ').(count($sebab) > 1 ? sprintf(' dan %d sebab lain', count($sebab) - 1) : '')),
                    'rujukan_tm' => null,
                ],
            ];
        }

        return $butir;
    }

    /**
     * Peringatan di layar teknisi/admin sebelum sertifikat terbit.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $peringatan = [];
        $tipe = $this->normalkanTipeSensor($sesi->tipe_sensor);

        if ($tipe === null) {
            $peringatan[] = [
                'kode' => 'enclosure_tipe_sensor_kosong',
                'pesan' => 'Tipe sensor (Type N / Type K) belum dipilih. Koreksi & U95 termokopel beda per tipe.',
            ];
        }

        // Cek yang butuh database cuma buat sesi yang BENERAN tersimpan — kontrak
        // `peringatanSesi()` juga dipanggil ke sesi in-memory (uji bentuk), dan
        // querying di situ bikin seluruh pemeriksaan meledak. Sama pola dengan
        // TITS yang pulang lebih awal sebelum nyentuh DB.
        if (! $sesi->exists) {
            return $peringatan;
        }

        $merk = $this->merkKalibrator($sesi->rawMeasurements->first()?->standard ?? $sesi->standard);

        // Penyebab paling umum merk kosong justru BUKAN belum dicentang, tapi
        // kebanyakan dicentang. Pesan lama ("belum kebaca") menyalahkan kotak
        // yang sudah dicentang teknisi — sesi Oven produksi KAL/2026/08/0002
        // tertahan begitu dengan dua kalibrator tercentang (3 Okt 2026).
        $ganda = $merk === null
            ? $this->masalahCentangStandar($sesi->standarDicek()->wherePivot('dipakai', true)->get())
            : null;

        if ($ganda !== null) {
            $peringatan[] = [
                'kode' => 'enclosure_kalibrator_ganda',
                'pesan' => $ganda,
            ];
        } elseif ($merk === null) {
            $peringatan[] = [
                'kode' => 'enclosure_kalibrator_kosong',
                'pesan' => 'Merk kalibrator (Constant/Yokogawa/Recorder) belum kebaca dari standar yang dicentang. '
                    .'Tabel koreksi & drift beda per kalibrator, jadi tanpa ini sesinya nggak kehitung.',
            ];
        }

        if ($this->kemampuanEnclosure($sesi->equipment) === null) {
            $peringatan[] = [
                'kode' => 'enclosure_cmc_kosong',
                'pesan' => sprintf('CMC buat enclosure "%s" belum ada di master kemampuan kalibrasi.', $this->namaAlatKemampuan()),
            ];
        }

        return $peringatan;
    }

    /** Enclosure nggak punya pasangan titik→standar tetap — setpoint bebas per kapasitas. */
    public function standarPerTitik(): array
    {
        return [];
    }

    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        $bentuk = [
            'kode_dokumen' => self::KODE_DOKUMEN,
            'kode_metode' => self::KODE_METODE,
            'judul' => sprintf('Calibration Worksheet - Enclosure (%s)', $this->namaAlatKemampuan()),
            'jumlah_pengulangan' => self::PENGULANGAN,
            'satuan' => self::SATUAN,
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Tiap set point diisi GRID: 9 termokopel × 5 pembacaan, plus baris Indikator '
                .'enclosure & Suhu Ruang. MERK KALIBRATOR (Constant/Yokogawa/Recorder) dan TIPE SENSOR '
                .'(Type N/Type K) wajib dipilih — koreksi, drift, dan U95 beda per keduanya. Untuk kalibrator '
                .'Recorder tiap termokopel juga wajib punya nomor Channel (CH1..CH20).',
            'grid_sensor' => [
                'jumlah_sensor_saran' => 9,
                'pengulangan' => range(1, self::PENGULANGAN),
                'butuh_channel_untuk' => TabelKalibratorEnclosure::MERK_BERKANAL,
                'baris_indikator' => true,
                'baris_suhu_ruang' => true,
                // Teks yang dibaca teknisi di layar. Wajib sama dengan aturan
                // yang benar-benar dipakai `EnclosureCalculator::hitungSetpoint()`
                // — dulu di sini tertulis "sensor pertama", padahal urutan grid
                // sudah tidak menentukan apa pun sejak kalkulator mengurutkan
                // nomor sendiri. Instruksi layar yang bilang urutan itu penting
                // membuat teknisi menjaga sesuatu yang tidak berpengaruh, dan
                // menutupi hal yang benar-benar berpengaruh: nomornya.
                'catatan_sensor_acuan' => 'Sensor Acuan = termokopel bernomor TERKECIL yang terisi '
                    .'(keseragaman diukur relatif ke sensor itu). Urutan pengisian grid bebas — yang '
                    .'menentukan nomornya, bukan posisinya.',
            ],
            'bagian' => [
                [
                    'kode' => 'identitas_alat',
                    'halaman' => 1,
                    'judul' => 'Identitas Alat dan Data Customer',
                    'field' => [
                        // `equipment_id` INI YANG BIKIN LEMBAR ENCLOSURE HIDUP.
                        //
                        // Sampai sebelum ini bentuk lembar enclosure cuma punya
                        // dua kotak (tipe sensor & lokasi) dan nggak ada satu pun
                        // tempat milih ALATNYA. Sementara tombol kirim di HP
                        // nahan kalau `_isian.alat == null`. Jadi sesi enclosure
                        // baru NGGAK BISA DIKIRIM sama sekali — bukan "kurang
                        // mirip kertas", tapi fitur mati sejak lahir.
                        $this->field('equipment_id', 'Pilih Alat', 'pilihan', sumber: 'master_alat'),
                        $this->field('equipment.nama_alat', 'Nama Alat', 'teks', sumber: 'otomatis'),
                        $this->field('alat_merk', 'Merk', 'teks'),
                        $this->field('alat_model', 'Type', 'teks'),
                        $this->field('alat_serial_number', 'No. Seri', 'teks'),
                        $this->field('spesifikasi_alat.rentang_ukur', 'Rentang Ukur', 'angka', satuan: self::SATUAN),
                        $this->field('spesifikasi_alat.kapasitas', 'Kapasitas Alat', 'angka', satuan: self::SATUAN),
                        $this->field('spesifikasi_alat.resolusi', 'Resolusi Alat', 'angka', satuan: self::SATUAN),
                        // Lokasi, kondisi lingkungan, dan thermohygro tercetak DI
                        // DALAM kop kertas FM-0504 — dulu masing-masing di bagian
                        // CALIBRATION DATA dan Kondisi Lingkungan sesudah dimensi.
                        // Yang pindah letaknya saja; kodenya tetap.
                        $this->field('lokasi', 'Lokasi Kalibrasi', 'pilihan', pilihan: [
                            ['nilai' => 'lab', 'label' => 'Inlab'],
                            ['nilai' => 'onsite', 'label' => 'Insitu'],
                        ]),
                        // Kelima profil enclosure lahir cuma dengan pilihan
                        // Inlab/Insitu — pasangan kotaknya nggak pernah ikut.
                        // Akibatnya sesi enclosure nggak punya tempat nyimpen
                        // LOKASINYA sama sekali, dan "Calibration Location" di
                        // sertifikat selalu jatuh ke tebakan
                        // `CertificateSnapshotBuilder::lokasiKalibrasi()`:
                        // `Laboratorium` buat yang Inlab, alamat pelanggan buat
                        // yang Insitu — dua-duanya kalimat yang nggak pernah
                        // diketik siapa pun.
                        $this->field('lokasi_nama', 'Nama Tempat (Insitu)', 'teks', tampilKalau: self::TAMPIL_KALAU_INSITU),
                        $this->field(
                            'room_id',
                            'Ruangan (Inlab)',
                            'pilihan',
                            sumber: 'master_ruangan',
                            tampilKalau: self::TAMPIL_KALAU_INLAB,
                        ),
                        $this->field('tanggal_terima', 'Tgl. Diterima', 'tanggal'),
                        $this->field('tanggal_kalibrasi', 'Tgl. Kalibrasi', 'tanggal'),
                        // ## Ini "Suhu Ruangan" yang HIDUP — jangan ketuker sama yang di grid
                        //
                        // Di lembar enclosure ada DUA hal bernama nyaris sama, dan cuma
                        // satu yang berpengaruh:
                        //
                        //  (a) "Suhu Ruangan" awal/akhir DI SINI — hidup. Di master dia
                        //      dirata-ratain, dikoreksi pakai sertifikat thermohygro,
                        //      diturunin U95-nya, lalu KECETAK di sertifikat sebagai
                        //      Env. Condition.
                        //  (b) baris "Suhu Ruang" di GRID sensor — mati. Nol konsumen
                        //      di seluruh workbook.
                        //
                        // Bedanya nyata: yang (b) di master Recorder rumus ringkasannya
                        // bahkan salah baris — nunjuk baris Indikator, bukan baris Suhu
                        // Ruang — dan keluar 67 °C padahal suhu ruang aslinya 24,6 °C.
                        // Selisih 43 °C yang nggak pernah ketahuan siapa pun, dan itu
                        // cuma mungkin kalau angkanya emang nggak pernah dipakai.
                        $this->field('suhu_awal', 'Suhu Ruangan — awal', 'angka', satuan: self::SATUAN),
                        $this->field('suhu_akhir', 'Suhu Ruangan — akhir', 'angka', satuan: self::SATUAN),
                        $this->field('kelembaban_awal', 'Kelembapan — awal', 'angka', satuan: '%RH'),
                        $this->field('kelembaban_akhir', 'Kelembapan — akhir', 'angka', satuan: '%RH'),
                        $this->field(
                            'thermohygro_standard_id',
                            'Thermohygro used',
                            'pilihan',
                            sumber: 'master_thermohygro',
                        ),
                    ],
                ],
                [
                    'kode' => 'pemilik',
                    'halaman' => 1,
                    'judul' => 'Data Customer',
                    'field' => [
                        $this->field('pemilik_nama', 'Nama Customer', 'teks'),
                        $this->field('pemilik_alamat', 'Alamat Customer', 'teks_panjang'),
                    ],
                ],
                [
                    'kode' => 'usage_check',
                    'halaman' => 1,
                    'judul' => 'Standar used',
                    'baris' => self::STANDARD_TERCETAK,
                    'field' => [
                        $this->field('standar_dicek.*.dipakai', 'Dipakai', 'centang'),
                        $this->field('standar_dicek.*.keterangan', 'Keterangan', 'teks'),
                        // Tipe termokopel dipilih DI SINI, seperti di kertas: FM-0504
                        // mencetak "Thermocouple Type-K" & "Type-N" sebagai kotak
                        // centang di blok Standar used. Kodenya tetap `tipe_sensor`
                        // (dulu di CALIBRATION DATA) — koreksi & U95 beda per tipe.
                        $this->field('tipe_sensor', 'Thermocouple Type', 'pilihan', pilihan: array_map(
                            static fn (string $t): array => ['nilai' => $t, 'label' => $t],
                            TabelKalibratorEnclosure::TIPE_SENSOR,
                        )),
                    ],
                ],
                [
                    'kode' => 'dimensi',
                    'halaman' => 1,
                    'judul' => 'Dimensi Alat',
                    // ## Blok ini CATATAN, bukan bahan hitung — dan itu dipastikan, bukan diduga
                    //
                    // Ditelusuri dua arah di dua master enclosure (15-16 sheet,
                    // termasuk yang tersembunyi):
                    //
                    //  - ke hulu: satu-satunya sel yang merujuk P/L/T & jari-jari
                    //    adalah dua sel Volume itu sendiri — 11 rujukan, semuanya
                    //    di dalam `INPUT DATA` baris 32 & 34.
                    //  - ke hilir: kedua sel Volume punya NOL konsumen. Nggak ada
                    //    satu pun sel di `PERHITUNGAN U95%`, `PERHITUNGAN FC`,
                    //    mau pun `SERTIFIKAT` yang mbacanya.
                    //
                    // Jadi dimensi nggak pernah nyentuh angka ketidakpastian dan
                    // nggak pernah kecetak di sertifikat. Ditulis di sini supaya
                    // yang berikutnya nggak menghabiskan waktu nyari "volume ini
                    // masuk komponen mana" — jawabannya: nggak masuk mana-mana.
                    //
                    // Yang beneran hidup di budget justru dua konstanta mati
                    // (efek radiasi 0,6 dan konduksi panas 0,1) plus efek
                    // pembebanan yang diturunkan dari keseragaman TERUKUR.
                    'field' => [
                        $this->field('dimensi_panjang', 'Panjang (P)', 'angka', satuan: 'm'),
                        $this->field('dimensi_lebar', 'Lebar (L)', 'angka', satuan: 'm'),
                        $this->field('dimensi_tinggi', 'Tinggi (T)', 'angka', satuan: 'm'),
                        $this->field('dimensi_jari_jari', 'Jari-Jari (r)', 'angka', satuan: 'm'),
                        $this->field('dimensi_tinggi_silinder', 'Tinggi silinder (T)', 'angka', satuan: 'm'),
                        // Volume DIHITUNG, bukan diketik — persis kayak masternya:
                        // balok `P × L × T`, silinder `π · r² · t`, dalam METER,
                        // tanpa satu pun faktor konversi.
                        //
                        // Satu hal yang SENGAJA nggak ditiru dari master: di sana
                        // penjaganya bocor. Rumusnya `IF(AND(r=0,t=0), P*L*T, "-")`
                        // dan kebalikannya, jadi waktu SEMUA kotak kosong dua-duanya
                        // kondisinya benar dan hasilnya `0`, bukan `"-"`. Di master
                        // Recorder itu beneran kejadian: blok dimensinya kosong
                        // total tapi volumenya terbaca `0 m³`. "Nol meter kubik"
                        // dan "belum diisi" itu dua hal yang beda, dan yang satu
                        // nggak boleh menyamar jadi yang lain.
                        // Namanya SENGAJA pakai titik sementara lima kotak di
                        // atasnya nggak. Di repo ini titik di kode kolom itu
                        // penanda "nilai turunan" — `FieldLembarKerja.turunan`
                        // baca `kode.contains('.')`, dan kolom turunan nggak
                        // dikasih kotak isian sama sekali.
                        //
                        // Jadi bedanya bukan gaya penamaan: `dimensi_panjang`
                        // diketik teknisi, `dimensi.volume` dihitung. Kalau
                        // kelimanya ikut pakai titik, blok dimensinya tampil
                        // tapi NGGAK BISA DIKETIK — dan nggak ada yang gagal,
                        // kotaknya cuma diam.
                        $this->field('dimensi.volume', 'Volume', 'angka', sumber: 'otomatis', satuan: 'm³'),
                        $this->field('persyaratan_alat', 'Persyaratan Alat (ΔT)', 'angka', satuan: self::SATUAN),
                    ],
                ],
                // Isian yang TIDAK tercetak di FM-0504 tapi dipakai sistem.
                // Kodenya tetap; yang pindah cuma letaknya (dulu CALIBRATION
                // DATA). Lihat `ProfilSuhuPasangan::bagianDiLuarKertas()`.
                //
                // Grid termokopel (`grid_sensor`) SENGAJA belum disentuh:
                // kertas 15 TC + kolom Channel + dua volume butuh widget HP,
                // dan `jumlah_sensor_saran` 9 → 15 menggeser kunci sel baris
                // Indikator & Suhu Ruang di berkas geometri OCR.
                [
                    'kode' => 'data_kalibrasi',
                    'halaman' => 1,
                    'judul' => 'Di luar kertas',
                    'di_luar_kertas' => true,
                    'field' => [
                        $this->field(
                            'calibration_method_id',
                            'Metode Kalibrasi',
                            'pilihan',
                            sumber: 'master_metode',
                            ekstra: ['di_luar_kertas' => true],
                        ),
                    ],
                ],
                [
                    'kode' => 'penutup',
                    'halaman' => 1,
                    'judul' => 'Catatan & Tanda Tangan',
                    'field' => [
                        $this->field('catatan_teknisi', 'Catatan', 'teks_panjang'),
                        $this->field('teknisi.nama', 'Dikalibrasi Oleh', 'teks', sumber: 'otomatis'),
                        $this->field('reviewer.nama', 'Diperiksa Oleh', 'teks', sumber: 'otomatis'),
                    ],
                ],
            ],
        ];

        return $this->tautkanStandar($this->isiPilihanThermohygro($bentuk, $equipment), $equipment);
    }

    /**
     * Baris "Standar used" yang tercetak DITAUTKAN ke baris `standards` asli.
     *
     * ## Kenapa ini ada
     *
     * Sampai 26 Agt 2026 lembar Enclosure mengirim baris tercetak apa adanya:
     * cuma `label` + `cocok`, TANPA `standard_id`. Layar HP membaca
     * `json['standard_id']` (lihat `lembar_kerja.dart`), dapat null, dan sesi
     * yang tersimpan `standard_id`-nya kosong.
     *
     * Dari situ jatuhnya beruntun dan senyap:
     * `merkKalibrator(null)` -> null -> `syaratKurang()` -> `semuaBelum()` —
     * SELURUH titik dicap belum dihitung. Yang dilihat admin bukan "standarnya
     * belum dipilih", tapi `titik_kosong` + `titik_tidak_terhitung` di tiap
     * titik: enam peringatan dari satu sebab, dan sebabnya paling nggak
     * kelihatan di antara semuanya.
     *
     * Kelima lembar Enclosure kena sekaligus karena semuanya mewarisi kelas ini.
     *
     * ## Kenapa nggak ketahuan test
     *
     * `EnclosureSesiTest` menyuapkan `standard_id` LANGSUNG ke payload, diambil
     * sendiri dari database. Dia nggak pernah lewat bentuk lembar kerja. Jadi
     * test membuktikan kalkulatornya benar, sementara jalur yang dilewati
     * manusia nggak pernah bisa sampai ke situ. Penjaganya sekarang ada di
     * `EnclosureStandarTertautTest`.
     *
     * ## Kenapa bentuknya begini
     *
     * Sama persis dengan `TitsProfile::tautkanStandar()` — sengaja, karena
     * dua-duanya menjawab kebutuhan yang sama dan dua bentuk yang beda buat satu
     * kebutuhan itu yang bikin salah satunya basi diam-diam. `whereNull(
     * 'parameter_kondisi')` menyaring ke KALIBRATOR: kolom itu cuma terisi di
     * baris thermohygro, dan tanpa saringan ini thermohygro bisa nyangkut jadi
     * kalibrator.
     *
     * Dicocokkan lewat nama ATAU nomor seri, seperti yang sudah dijanjikan
     * docblock `STANDARD_TERCETAK`. Nomor seri yang menyelamatkan baris
     * Recorder: kertas nyetak "Graptech GL840-SDWV" sementara master menulis
     * "Graphtech GL840" — beda huruf DAN beda model, jadi lewat nama nggak
     * akan pernah ketemu. Serialnya sama-sama `C305B1470`.
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    private function tautkanStandar(array $bentuk, ?Equipment $equipment = null): array
    {
        $master = $this->masterStandarTertaut($equipment);

        foreach ($bentuk['bagian'] as $i => $bagian) {
            if (($bagian['kode'] ?? null) !== 'usage_check') {
                continue;
            }

            $bentuk['bagian'][$i]['baris'] = array_map(
                function (array $baris) use ($master): array {
                    $cocok = $this->cocokkanStandar($master, $baris['cocok']);

                    return [
                        'label' => $baris['label'],
                        'standard_id' => $cocok?->id,
                        'merk' => $cocok?->merk,
                        'serial_number' => $cocok?->serial_number,
                        'no_sertifikat' => $cocok?->no_sertifikat,
                        'tertelusur_ke' => $cocok?->tertelusur_ke,
                        'terdaftar' => $cocok !== null,
                    ];
                },
                $bentuk['bagian'][$i]['baris'],
            );
        }

        return $bentuk;
    }

    /**
     * Unit thermohygro yang boleh dipilih di "Thermohygro used".
     *
     * Ketujuhnya — master Enclosure (Constant/Yokogawa) mencetak TH-1..TH-7
     * lengkap. Grup Inlab/Insitu-nya ikut penggolongan kanonik
     * (`LembarKerjaTemplate`, lembar pH); masternya TIDAK mencetak grup sama
     * sekali, cuma daftar namanya, jadi grup di sini bawaan dan bukan hasil
     * baca kertas. Aman: yang tersimpan `standard_id` yang sama apa pun
     * grupnya — ini cuma soal di bawah judul mana kotaknya muncul.
     */
    public const THERMOHYGRO_TERCETAK = [
        ['label' => 'TH-1', 'grup' => 'Inlab'],
        ['label' => 'TH-3', 'grup' => 'Inlab'],
        ['label' => 'TH-4', 'grup' => 'Inlab'],
        ['label' => 'TH-5', 'grup' => 'Inlab'],
        ['label' => 'TH-7', 'grup' => 'Inlab'],
        ['label' => 'TH-2', 'grup' => 'Insitu'],
        ['label' => 'TH-6', 'grup' => 'Insitu'],
    ];

    /**
     * Baris `uncertainty_calculations` untuk satu set point.
     *
     * @param  array<string, mixed>  $hasil
     * @return array<string, mixed>
     */
    private function barisHitungan(array $hasil, Standard $standar, CalibrationCapability $kemampuan, ?array $penanda = null): array
    {
        // Type B = RSS komponen yang IKUT & bukan "pengulangan" (aturan sama
        // dengan GumCalculator, biar kolom yang sama nggak beda arti).
        $typeB = sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter(
                $hasil['budget'],
                static fn (array $k): bool => $k['disertakan']
                    && ! str_starts_with((string) $k['sumber'], 'pengulangan'),
            ),
        )));

        $typeA = $this->akarKuadratPengulangan($hasil['budget']);

        return [
            'standard_id' => $standar->id,
            'titik_ke' => $hasil['titik_ke'],
            'titik_ukur' => $hasil['setpoint'],
            // Pembacaan Indikator enclosure — angka yang ditampilkan alat.
            'rata_rata' => $hasil['indikator_enclosure'],
            // Enclosure nggak punya "error/koreksi" satu angka per set point;
            // yang dilaporkan sebaran spasial (di type_b_components). Keseragaman
            // dipakai sebagai wakil koreksi terbesarnya.
            'error' => -$hasil['keseragaman'],
            'koreksi' => $hasil['keseragaman'],
            'standar_deviasi' => $hasil['kestabilan'],
            'jumlah_pengulangan' => self::PENGULANGAN,
            'type_a' => $typeA,
            'type_b_components' => [
                ...$this->jejakAudit($hasil, $kemampuan),
                ...($penanda === null ? [] : [PenandaMetode::barisDaftar($penanda)]),
                ...$this->jejakParameterMetode(),
            ],
            'type_b' => $typeB,
            'ketidakpastian_gabungan' => $hasil['ketidakpastian_gabungan'],
            'faktor_cakupan_k' => $hasil['faktor_cakupan_k'],
            'derajat_kebebasan_efektif' => $hasil['derajat_kebebasan_efektif'],
            'ketidakpastian_diperluas' => $hasil['u95_sertifikat'],
            'toleransi' => null,
            'keputusan' => null,
            'calculated_at' => Carbon::now(),
        ];
    }

    /**
     * Jejak audit `uncertainty_calculations.type_b_components` — LIST komponen
     * (bukan peta bertingkat, biar `CalibrationResource` nggak meledak), lalu
     * catatan penyimpangan, sebaran sensor, dan konteks sesi.
     *
     * @param  array<string, mixed>  $hasil
     * @return list<array<string, mixed>>
     */
    private function jejakAudit(array $hasil, CalibrationCapability $kemampuan): array
    {
        $audit = array_map(static fn (array $k): array => [
            'sumber' => $k['sumber'],
            'keterangan' => $k['keterangan'],
            'distribusi' => $k['distribusi'],
            'nilai' => $k['u'] * $k['ci'],
            'u_baku' => $k['u'],
            'ci' => $k['ci'],
            'vi' => $k['vi'],
            'disertakan' => $k['disertakan'],
        ], $hasil['budget']);

        foreach ($hasil['catatan_audit'] as $catatan) {
            $audit[] = [
                'sumber' => $catatan['kode'],
                'keterangan' => $catatan['pesan'],
                'distribusi' => '-',
                'nilai' => $hasil['ketidakpastian_diperluas'],
                // Penyimpangan dari master (sel, versi master vs sistem) —
                // AGENTS.md §Olah data butir 4. Cuma ada di catatan yang punya.
                ...(isset($catatan['rincian']) ? ['rincian' => $catatan['rincian']] : []),
            ];
        }

        $audit[] = [
            'sumber' => 'sebaran_sensor',
            'keterangan' => sprintf(
                'Kestabilan %s °C, Keseragaman %s °C, Variasi %s °C. %d sensor (acuan: no. %d); '
                .'Indikator enclosure %s °C.',
                $this->angka($hasil['kestabilan']),
                $this->angka($hasil['keseragaman']),
                $this->angka($hasil['variasi_keseluruhan']),
                count($hasil['sensor']),
                $hasil['sensor_acuan'],
                $this->angka($hasil['indikator_enclosure']),
            ),
            'distribusi' => '-',
            'nilai' => $hasil['ketidakpastian_diperluas'],
            'kestabilan' => $hasil['kestabilan'],
            'keseragaman' => $hasil['keseragaman'],
            'variasi_keseluruhan' => $hasil['variasi_keseluruhan'],
            // Nomor termokopel yang jadi acuan Keseragaman. Dicatat eksplisit
            // karena "sensor pertama" itu posisi di grid yang terkirim: sensor
            // yang kosong dibuang sebelum sampai kalkulator, jadi acuannya bisa
            // bergeser tanpa ada yang menyadari.
            'sensor_acuan' => $hasil['sensor_acuan'],
            'sensor' => $hasil['sensor'],
        ];

        $audit[] = [
            'sumber' => 'konteks_sesi',
            'keterangan' => sprintf(
                'Enclosure %s, kalibrator %s, sensor %s. CMC %s °C, U95 dari %s.',
                $this->namaAlatKemampuan(),
                TabelKalibratorEnclosure::MERK_TERCETAK[$hasil['merk_kalibrator']] ?? $hasil['merk_kalibrator'],
                $hasil['tipe_sensor'],
                $this->angka($hasil['cmc']),
                $hasil['sumber_u95'] === 'cmc' ? 'lantai CMC' : 'hitungan budget',
            ),
            'distribusi' => '-',
            'nilai' => $hasil['ketidakpastian_diperluas'],
            'enclosure' => $this->namaAlatKemampuan(),
            'merk_kalibrator' => $hasil['merk_kalibrator'],
            'tipe_sensor' => $hasil['tipe_sensor'],
            'cmc' => $hasil['cmc'],
            'cmc_parameter' => $kemampuan->parameter,
            'sumber_u95' => $hasil['sumber_u95'],
        ];

        return $audit;
    }

    /** Type A gabungan = RSS komponen "pengulangan" yang ikut. */
    private function akarKuadratPengulangan(array $budget): float
    {
        return sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter(
                $budget,
                static fn (array $k): bool => $k['disertakan'] && str_starts_with((string) $k['sumber'], 'pengulangan'),
            ),
        )));
    }

    /** Alasan sesi belum bisa dihitung, atau `null` kalau lengkap. */
    private function syaratKurang(?string $merk, ?string $tipe, ?Standard $standar): ?string
    {
        if ($merk === null) {
            return sprintf(
                'Kalibrator standar "%s" nggak dikenali merknya — tabel enclosure cuma ada buat Constant, '
                .'Yokogawa & Recorder. Betulin kolom `merk` standar itu.',
                $standar?->nama ?? '(kosong)',
            );
        }

        if ($tipe === null) {
            return 'Tipe sensor (Type N / Type K) belum dipilih di sesi ini. Koreksi, drift, & U95 beda per tipe.';
        }

        return null;
    }

    /**
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function semuaBelum(array $titik, string $alasan): array
    {
        return [
            'hitungan' => [],
            'belum_dihitung' => array_map(
                static fn (array $t): array => ['titik_ke' => (int) $t['titik_ke'], 'alasan' => $alasan],
                $titik,
            ),
        ];
    }

    /**
     * CMC untuk enclosure ini, dicocokkan lewat `nama_alat`.
     *
     * Disaring ke KATEGORI dan ORGANISASI alatnya kalau keduanya diketahui.
     * `nama_alat` sendiri tidak dijamin unik lintas kategori/organisasi, jadi
     * tanpa saringan ini baris pertama yang kebetulan cocok bisa berasal dari
     * lab lain — dan CMC yang salah langsung mendarat di sertifikat.
     *
     * Kategori saja TIDAK cukup, dan itu pelajaran yang baru dibayar: sampai
     * blokir scope organisasi ditutup, `calibration_capabilities` disebut "tidak
     * punya `organization_id` sendiri" di komentar ini. Kolomnya sudah ada sejak
     * migrasi 2026_08_24_100000, dan justru karena ada, dia bisa BEDA dari
     * organisasi kategorinya — baris milik lab A yang nangkring di kategori lab
     * B. Saringan kategori doang meloloskan baris itu bulat-bulat.
     */
    private function kemampuanEnclosure(?Equipment $equipment = null): ?CalibrationCapability
    {
        return CalibrationCapability::query()
            ->where('nama_alat', $this->namaAlatKemampuan())
            ->when(
                $equipment?->equipment_category_id !== null,
                fn ($q) => $q->where('equipment_category_id', $equipment->equipment_category_id),
            )
            ->when(
                $equipment?->organization_id !== null,
                fn ($q) => $q->milikOrganisasi($equipment->organization_id),
            )
            ->first();
    }

    /** Merk kalibrator dari `standards.merk`, jadi kunci tabel. */
    /**
     * Grid enclosure minta EMPAT pembacaan per sensor, bukan dua.
     *
     * Master memetakan kolom `[1,2,3,3,4]`; di bawah 4 kolom yang hilang harus
     * ditebak, dan tebakan itu mendarat di kolom Sebaran Suhu yang TERCETAK.
     */
    public function minPengulanganPerTitik(): int
    {
        return 4;
    }

    /**
     * Kalibrator sesi = satu-satunya standar tercentang yang merknya dikenal.
     *
     * "Satu-satunya" itu syarat, bukan kelonggaran. Lembar Enclosure mencentang
     * BANYAK baris — kalibrator, termohigrometer, sensor standar — dan cuma
     * salah satunya yang menentukan tabel koreksi. Kalau dua baris sama-sama
     * berbunyi Constant/Yokogawa/Recorder, nggak ada dasar buat memilih, dan
     * memilih diam-diam berarti sertifikat terbit dengan tabel koreksi yang
     * mungkin salah tanpa satu pun jejak. Lebih baik sesinya tetap belum
     * kehitung dengan peringatan yang jujur.
     *
     * @param  Collection<int, Standard>  $dicentang
     */
    public function standarSesiDariCentang(Collection $dicentang): ?Standard
    {
        $kalibrator = $dicentang
            ->filter(fn (Standard $s): bool => $this->merkKalibrator($s) !== null)
            ->values();

        return $kalibrator->count() === 1 ? $kalibrator->first() : null;
    }

    /**
     * Dua kalibrator atau lebih tercentang: `standarSesiDariCentang()` menolak
     * menebak (lihat alasannya di sana), jadi kirimannya yang ditolak — dengan
     * menyebut kalibrator mana saja yang tercentang, supaya teknisi tahu yang
     * harus dilepas. Nol kalibrator TIDAK ditolak di sini: `standard_id`
     * eksplisit atau sesi lama yang sudah punya kalibrator masih sah.
     */
    public function masalahCentangStandar(Collection $dicentang): ?string
    {
        $kalibrator = $dicentang
            ->filter(fn (Standard $s): bool => $this->merkKalibrator($s) !== null)
            ->values();

        if ($kalibrator->count() < 2) {
            return null;
        }

        return sprintf(
            'Centang SATU kalibrator saja. Yang tercentang "Dipakai" ada %d: %s. Tabel koreksi & drift '
            .'beda per kalibrator, jadi aplikasi tidak memilih sendiri — lepas centang kalibrator yang '
            .'tidak dipakai, lalu kirim lagi.',
            $kalibrator->count(),
            $kalibrator->map(fn (Standard $s): string => sprintf('%s (S/N %s)', $s->nama, $s->serial_number))->implode(', '),
        );
    }

    private function merkKalibrator(?Standard $standar): ?string
    {
        $merk = strtolower(trim((string) ($standar?->merk ?? '')));

        // "Temperature Recorder" / "Graphtech" / "Graptech" → recorder. Dua
        // ejaan itu beredar untuk SATU alat (S/N C305B1470): master menulis
        // "Graphtech", kertas lembar kerja "Graptech" — dan produksi punya
        // baris standar dengan ejaan kertas (id 62, 3 Okt 2026). Tanpa ejaan
        // kedua, sesi yang memakai baris itu tidak pernah terhitung.
        if (str_contains($merk, 'recorder') || str_contains($merk, 'graphtech') || str_contains($merk, 'graptech')) {
            return 'recorder';
        }

        return in_array($merk, TabelKalibratorEnclosure::MERK, true) ? $merk : null;
    }

    /**
     * Baris sensor acuan Standard Used (`SERTIFIKAT!B54` = `Thermocouple Type
     * K/N`, `-/Type K`, `TC-01,02`, `LK-064-IDN`): tipe dari kolom sesi
     * `tipe_sensor`, yang sama dengan pemilih tabel koreksi (B1 / R2).
     */
    protected function tipeSensorStandarTercetak(CalibrationSession $sesi): ?string
    {
        return $this->normalkanTipeSensor($sesi->tipe_sensor);
    }

    /** Ejaan tipe sensor diseragamkan (`Type N`/`Type K`, alias `n`/`k`). */
    private function normalkanTipeSensor(mixed $tipe): ?string
    {
        if (! is_string($tipe)) {
            return null;
        }

        $bersih = strtolower(preg_replace('/[\s_-]+/', ' ', trim($tipe)) ?? '');

        foreach (TabelKalibratorEnclosure::TIPE_SENSOR as $dikenal) {
            if ($bersih === strtolower($dikenal) || $bersih === strtolower(substr($dikenal, 5))) {
                return $dikenal;
            }
        }

        return null;
    }

    private function angka(float $nilai): string
    {
        return rtrim(rtrim(number_format($nilai, 8, '.', ''), '0'), '.') ?: '0';
    }
}
