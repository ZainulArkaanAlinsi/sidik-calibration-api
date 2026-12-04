<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\Standard;
use App\Services\Calibration\TabelKalibratorSuhu;
use App\Services\Calibration\TitsCalculator;
use Carbon\Carbon;

/**
 * Profil TITS — **Temperature Indikator Tanpa Sensor** (alat ke-11). Metode
 * `SIDIK-IK-CAL-0502_Rev.3` (`DATABASE!C70`), form sertifikat
 * `SIDIK-FM-CAL-2403_Rev. 0`.
 *
 * Master: `Master Olah Data_Suhu_TITS fungsi Measure utk UUT.xlsm` (sesi
 * **01-CAL-625**, order 22506.01.A, PT Sistem Dirgantara Inovasi Teknologi,
 * Graphtech GL840, 8 Mei 2025) dan `… fungsi Source utk UUT.xlsm` (sesi
 * **0159-CAL-626**, order 2606.08.C, PT Turbin Contoh Nusantara, Siemens
 * Simatic IPC477FE, 10 Juni 2026).
 *
 * ## "Tanpa sensor" itu bagian dari nama alat, bukan keterangan
 *
 * Yang dikalibrasi indikator/recorder/controller suhu yang menerima sinyal
 * termokopel atau RTD dari luar — sensornya sendiri TIDAK ikut. Kalibratornya
 * yang berperan sebagai sensor tiruan. Karena itu tiap sesi harus tahu **tipe
 * sensor** yang disimulasikan (Type K/N/B/T/R/S/J atau RTD): koreksi kalibrator,
 * ketidakpastiannya, drift-nya, dan CMC lab semuanya berbeda per tipe.
 *
 * Saudaranya, TIDS (Temperature Indikator **Dengan** Sensor,
 * `SIDIK-IK-CAL-0503`), alat yang lain lagi dan belum dibuat.
 *
 * ## Dua MODE, dan mode itu milik sesi — bukan milik alat
 *
 * Satu indikator bisa dikalibrasi dua-duanya, dan lab menerbitkan dua sertifikat
 * dengan dua nomor:
 *
 *  - **Measure** — UUT membaca; kalibrator men-source sinyal. Yang diulang
 *    enam kali bacaan UUT.
 *  - **Source** — UUT men-source; kalibrator yang membaca. Yang diulang enam
 *    kali bacaan kalibrator, dan setpoint-nya justru angka di UUT.
 *
 * Karena itu mode disimpan di `calibration_sessions.mode_kalibrasi`, bukan di
 * master alat. Arah perhitungannya berbalik antara keduanya — lihat
 * [TitsCalculator].
 *
 * ## Kenapa profil ini mengambil alih [hitungPerGrup]
 *
 * `PERHITUNGAN U95%` cuma punya SATU tabel budget untuk seluruh sesi, dan
 * komponen keterulangannya diberi makan STDEV TERBESAR dari semua titik
 * (`M23 = MAX(K23:L40)`). Sembilan titik keluar dengan U95 yang sama, dan angka
 * itu tidak bisa diturunkan dari satu titik saja — persis alasan
 * Spectrophotometer mengambil alih hook yang sama.
 *
 * ## Titiknya TIDAK tetap
 *
 * Beda dari sepuluh alat sebelumnya yang titiknya konstanta (pH 4/7/10, gas
 * 101/25/50/17,9). Titik TITS ditentukan rentang UUT yang datang: sesi contoh
 * measure memakai −20…1000 sembilan titik, sesi source 0…1200 delapan titik.
 * [TITIK_SARAN] cuma saran awal di layar; yang berlaku angka yang diketik
 * teknisi.
 *
 * ## UP & DOWN
 *
 * Tiap titik dibaca naik tiga kali lalu turun tiga kali. Master merata-rata dan
 * mencari STDEV atas keenamnya sekaligus, jadi di sini UP/DOWN cuma urutan:
 * `pembacaan_ke` 1–3 UP, 4–6 DOWN. Histeresis tidak dilaporkan terpisah di
 * sertifikat TITS.
 *
 * ## Yang TIDAK divonis
 *
 * Master tidak punya satu pun sel yang membandingkan hasil ke batas
 * keberterimaan, dan sertifikatnya berhenti di baris `Uncertainty 95%`. Sama
 * seperti Autoklaf, DO Meter, dan Gas Detector: [punyaToleransi] `false`,
 * `keputusan` sesi null.
 *
 * ## Kejanggalan master
 *
 * Empat yang ditiru (dengan catatan audit) dan satu yang tidak — semuanya
 * diuraikan di [TitsCalculator]. Dua lagi yang murni soal cetakan:
 *
 *  1. **`k` dicetak nol desimal** (`SERTIFIKAT!O30` format `0`). `k = 2,40`
 *     tercetak `2`, dan pembaca sertifikat tidak punya cara tahu bedanya dari
 *     `k = 2` yang sebenarnya. Ditiru lewat [desimalFaktorCakupan] karena itu
 *     bentuk dokumen yang sudah terbit; ditanyakan ke lab.
 *  2. **Desimal `U95` beda antar dua workbook** — `0.00` di Measure, `0.0` di
 *     Source. Yang dipakai DUA untuk keduanya ([desimalU95]): 1,2 tercetak
 *     `1,20` (tidak mengubah nilai), sementara memaksa Source ke satu desimal
 *     akan membulatkan U95 measure 0,853 jadi `0,9`.
 *
 * @see TitsCalculator
 * @see TabelKalibratorSuhu
 * @see docs/pertanyaan-lab-tits.md
 */
class TitsProfile extends CalibrationProfile
{
    use BentukSertifikatSuhu;

    /**
     * Titik ukur sesi BELUM dibuka untuk TITS (review §55, 22 Okt 2026): titik
     * tercetak = setpoint + koreksi kalibrator, dua mode (Measure/Source)
     * menukar sisi hitungan, dan penghubung titik ↔ pembacaan lewat nominal
     * belum diuji per profil.
     *
     * @param  array<string, mixed>  $spesifikasi
     * @return array<string, mixed>
     */
    public function batasTitik(?Equipment $equipment = null, array $spesifikasi = []): array
    {
        return self::batasTidakDidukung('TITS belum diverifikasi untuk titik ukur sesi (titik tercetak = setpoint + '
            .'koreksi kalibrator, dua mode hitung).');
    }

    /**
     * Paket `kalibrator_suhu`: tabel koreksi/U95/drift kalibrator suhu
     * (`tabel-kalibrator-suhu.json`, master TITS Measure & Source). TITS
     * pemiliknya; TIDS, Enclosure, dan tiga alat suhu ikut membacanya lewat
     * `TabelKalibratorSuhu`.
     */
    public function kodePaketAcuan(): string
    {
        return 'kalibrator_suhu';
    }

    public function namaPaketAcuan(): string
    {
        return 'Kalibrator suhu (TITS Measure & Source)';
    }

    /**
     * Skema `tabel-kalibrator-suhu.json` untuk Studio Data Acuan. Alamat dari
     * `_sumber` JSON (lembar 'STANDAR KALIBRATOR'), dibuktikan peta sel
     * `database/data/peta-sel/kalibrator_suhu.json` pada CSV dan .xlsm asli
     * kedua master.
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
        $L = 'STANDAR KALIBRATOR';
        // kalibrator => [kolom titik, tipe => kolom koreksi/U95, kolom label & nilai drift]
        $kalibrator = [
            'constant' => ['B', ['RTD' => 'C', 'Type K' => 'D', 'Type N' => 'E', 'Type B' => 'F', 'Type T' => 'G', 'Type R' => 'H', 'Type S' => 'I'], ['X', 'Y']],
            'yokogawa' => ['M', ['RTD' => 'N', 'Type K' => 'O', 'Type N' => 'P', 'Type T' => 'R', 'Type R' => 'S', 'Type S' => 'T', 'Type J' => 'U'], ['Z', 'AA']],
        ];
        $lembar = [];

        foreach (['measure' => 'Measure', 'source' => 'Source'] as $mode => $labelMode) {
            foreach ($kalibrator as $kal => [$kT, $tipe, [$kLabel, $kNilai]]) {
                foreach ($tipe as $jenis => $k) {
                    $lembar[] = [
                        'kode' => "{$mode}_{$kal}_".strtolower(str_replace(' ', '_', $jenis)),
                        'label' => "{$labelMode} — ".ucfirst($kal)." — {$jenis}",
                        'jalur' => "mode/{$mode}/{$kal}/titik/{$jenis}",
                        'jenis' => 'daftar',
                        'kunci' => 'titik',
                        'kolom' => [
                            $kolom('titik', 'Titik', 'desimal', '°C', "{$L}!{$kT}10:{$kT}27"),
                            $kolom('koreksi', 'Koreksi', 'desimal', '°C', "{$L}!{$k}10:{$k}27"),
                            // Sel U95 kosong/#REF! = null (bukan nol); TitsCalculator jatuh ke lantai CMC.
                            $kolom('u95', 'U95', 'desimal_kosong', '°C', "{$L}!{$k}32:{$k}49"),
                        ],
                        'boleh_tambah_baris' => false,
                    ];
                }

                $lembar[] = [
                    'kode' => "{$mode}_{$kal}_drift",
                    'label' => "{$labelMode} — ".ucfirst($kal).' — drift',
                    'jalur' => "mode/{$mode}/{$kal}/drift",
                    'jenis' => 'baris',
                    'kunci' => 'tipe',
                    'kolom' => [
                        $kolom('tipe', 'Tipe sensor', 'teks', null, "{$L}!{$kLabel}7:{$kLabel}13"),
                        $kolom('nilai', 'U drift', 'desimal', '°C', "{$L}!{$kNilai}7:{$kNilai}13"),
                    ],
                    'boleh_tambah_baris' => false,
                ];
            }
        }

        // Konstanta budget yang dulu konstanta TitsCalculator (4 Des 2026) — lihat TabelKalibratorSuhu::konstanta().
        $lembar[] = [
            'kode' => 'konstanta',
            'label' => 'Konstanta budget — catatan',
            'jalur' => 'konstanta',
            'jenis' => 'objek',
            'kunci' => null,
            'kolom' => [$kolom('_sumber', 'Catatan sumber', 'teks', null, null)],
            'boleh_tambah_baris' => false,
        ];
        $lembar[] = [
            'kode' => 'konstanta_measure',
            'label' => 'Measure — konstanta budget',
            'jalur' => 'konstanta/measure',
            'jenis' => 'objek',
            'kunci' => null,
            'kolom' => [$kolom('ac_pick_up', 'Pengaruh AC Pick Up', 'desimal', '°C', 'PERHITUNGAN U95%!N22')],
            'boleh_tambah_baris' => false,
        ];
        $lembar[] = [
            'kode' => 'konstanta_source',
            'label' => 'Source — konstanta budget',
            'jalur' => 'konstanta/source',
            'jenis' => 'objek',
            'kunci' => null,
            'kolom' => [
                $kolom('ac_pick_up', 'Pengaruh AC Pick Up', 'desimal', '°C', 'PERHITUNGAN U95%!N23'),
                $kolom('drift_mati', 'Drift mati (jejak audit)', 'desimal', '°C', 'PERHITUNGAN U95%!N22'),
            ],
            'boleh_tambah_baris' => false,
        ];

        return [
            'skema_versi' => 1,
            'sumber_json' => 'tabel-kalibrator-suhu.json',
            'lembar' => $lembar,
        ];
    }

    /**
     * Nomor formulir lembar kerja, dari footer PDF-nya sendiri:
     * `Page 1 of 1   Revise : 3   SIDIK-FM-CAL-0505`.
     *
     * Sampai 24 Agustus 2026 ini sengaja `null`, dan alasannya waktu itu benar:
     * seluruh workbook cuma memuat `SIDIK-FM-CAL-2403_Rev. 0` di footer sheet
     * `SERTIFIKAT` — itu formulir SERTIFIKAT, dipakai bersama semua alat, bukan
     * lembar kerjanya. Nomor formulir itu dokumen terkendali, jadi menaruh nomor
     * karangan di lembar yang ikut diaudit lebih mahal daripada kolom kosong
     * yang jelas kosong.
     *
     * Yang berubah bukan aturannya, tapi buktinya: formulir cetaknya akhirnya
     * ada, dan nomornya kebaca langsung dari footer-nya. Jadi ini BUKAN tebakan
     * yang akhirnya diambil — ini nomor yang akhirnya punya sumber.
     */
    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0505_Rev.3';

    /** Metode kalibrasi, `DATABASE!C70` baris 2 — yang tercetak di sertifikat. */
    public const KODE_METODE = 'SIDIK-IK-CAL-0502_Rev.3';

    /** Satuan tunggal seluruh alat ini. */
    public const SATUAN = '°C';

    /**
     * Dua arah pembacaan per titik: UP lalu DOWN.
     *
     * Dipakai [TitsCalculator] untuk menurunkan jumlah pengulangan PER ARAH dari
     * jumlah pembacaan total — master menulis `Q23 = 3` (bukan 6) sebagai
     * pembagi & derajat kebebasan Type A.
     */
    public const ARAH_PER_TITIK = 2;

    /** Pembacaan per arah di master (`INPUT DATA` D/F/H) — UP 3×, DOWN 3×. */
    public const PENGULANGAN_PER_ARAH = 3;

    /**
     * Judul kolom NILAI per mode — `INPUT DATA` B31 di kedua workbook.
     *
     * @var array<string, string>
     */
    public const JUDUL_NILAI = [
        TabelKalibratorSuhu::MODE_MEASURE => 'Standard Indication',
        TabelKalibratorSuhu::MODE_SOURCE => 'UUT Indication',
    ];

    /**
     * Judul kolom PENGULANGAN per mode — `INPUT DATA` D31.
     *
     * @var array<string, string>
     */
    public const JUDUL_PENGULANGAN = [
        TabelKalibratorSuhu::MODE_MEASURE => 'Reading Unit Under Test',
        TabelKalibratorSuhu::MODE_SOURCE => 'Reading Standard',
    ];

    /**
     * Titik yang muncul sebagai SARAN awal di lembar kerja — dari sesi measure
     * contoh (`INPUT DATA` B33:B49).
     *
     * Bukan daftar tertutup: rentang UUT beda-beda, dan sesi source contoh
     * memakai deret yang lain sama sekali (0…1200 kelipatan 200). Teknisi boleh
     * menambah, menghapus, dan mengubah angkanya — lihat `titik_bisa_diubah` di
     * [bentukLembarKerja].
     *
     * @var list<float>
     */
    public const TITIK_SARAN = [-20.0, 10.0, 50.0, 100.0, 200.0, 400.0, 600.0, 800.0, 1000.0];

    /**
     * Tipe sensor → label `parameter` baris CMC di lampiran akreditasi
     * (`database/data/kemampuan-kalibrasi.json`, kelompok "Suhu dan
     * Kelembapan", alat "Temperature Indicator tanpa Sensor").
     *
     * Perlu peta karena dua dokumen menamai barang yang sama dengan cara
     * berbeda: master Excel menulis `Type K` di dropdown enclosure, lampiran
     * akreditasi menulis `Thermocouple sensor type K`. Yang dipakai jadi kunci
     * di seluruh modul ini ejaan master (itu yang diketik teknisi); yang dipakai
     * mencari baris CMC ejaan lampiran (itu yang mengikat lab).
     *
     * `Type B` tidak punya baris CMC sama sekali — lab belum mengklaimnya, dan
     * tabel kalibratornya pun setengah kosong. Sesi Type B tetap bisa disimpan,
     * tapi tidak akan menghasilkan U95 sampai barisnya ada.
     *
     * @var array<string, string>
     */
    public const PARAMETER_CMC = [
        'Type K' => 'Thermocouple sensor type K',
        'Type J' => 'Thermocouple sensor type J',
        'Type T' => 'Thermocouple sensor type T',
        'Type N' => 'Thermocouple sensor type N',
        'Type R' => 'Thermocouple sensor type R',
        'Type S' => 'Thermocouple sensor type S',
        'RTD' => 'Resistance sensor',
    ];

    /**
     * Rentang berlaku CMC per tipe sensor — dipakai teks peringatan saja; angka
     * CMC yang masuk hitungan dibaca dari master `calibration_capabilities`
     * (`CalibrationCapabilitySeeder`), supaya lab bisa memperbaruinya tanpa
     * rilis kode.
     *
     * Diambil dari LAMPIRAN AKREDITASI, bukan dari `DATABASE!T5:T11` master
     * Excel — dan keduanya berbeda di satu baris: sensor resistif (`RTD`)
     * tertulis **−20…800 °C** di lampiran, **−10…800 °C** di master. Yang
     * dipakai lampiran: itu dokumen yang mengikat lab, dan yang lebih longgar
     * di sini justru yang resmi. Ditanyakan ke lab.
     *
     * @var array<string, array{cmc: float, min: float, maks: float}>
     */
    public const CMC_TIPE_SENSOR = [
        'Type K' => ['cmc' => 0.63, 'min' => -20.0, 'maks' => 1000.0],
        'Type J' => ['cmc' => 0.63, 'min' => 0.0, 'maks' => 1000.0],
        'Type T' => ['cmc' => 0.56, 'min' => -20.0, 'maks' => 400.0],
        'Type N' => ['cmc' => 0.83, 'min' => -20.0, 'maks' => 1000.0],
        'Type R' => ['cmc' => 1.0, 'min' => 0.0, 'maks' => 1000.0],
        'Type S' => ['cmc' => 1.2, 'min' => 0.0, 'maks' => 1000.0],
        'RTD' => ['cmc' => 0.5, 'min' => -20.0, 'maks' => 800.0],
    ];

    /**
     * Baris STANDARD yang tercetak di lembar kerja.
     *
     * Dua kalibrator, dan yang dipakai sesi ini yang dicentang teknisi — merk-nya
     * yang menentukan tabel koreksi mana yang dibaca ([TabelKalibratorSuhu]).
     *
     * @var list<array{label: string, cocok: list<string>}>
     */
    /**
     * ## JANGAN dibalikin ke Victor walau kertasnya nulis Victor
     *
     * Formulir cetak `SIDIK-FM-CAL-0505 Rev.3` masih memuat baris
     * `Temperature Calibrator/Victor/Victor 14+/992613877`. Yang benar Yokogawa,
     * dan kertasnya yang ketinggalan revisi. Buktinya berlapis, dari workbook
     * TITS yang sekarang dipakai:
     *
     *  1. Tabel `Standar_Meter` (`DATABASE!Q13:U16`) — satu-satunya tabel yang
     *     menentukan identitas standar yang dicetak — barisnya Constant/40T dan
     *     DUA baris Yokogawa CA 150 Handy Cal (23P1005). Victor nggak ada.
     *  2. `FORM VALIDASI` rev. 11 (24 Mei 2024, PIC "HN") menulis harfiah:
     *     "Remove std. Victor / Add std kalibrator yokogawa".
     *  3. Sheet tabel koreksi Victor sudah DIHAPUS: defined name
     *     `Index_Victor_PT100`, `Index_Victor_TypeK`, `Index_Victor_TypeN`
     *     semuanya `#REF!`. Secara fisik nggak ada tabel Victor buat dibaca.
     *  4. "Victor 14+ / 992613877" masih ada di berkas, tapi cuma di CACHE
     *     tautan luar — snapshot beku dari `Master Olah Data_Suhu_TIDS 2022.xlsm`.
     *     Nggak ada satu rumus pun yang mbacanya.
     *
     * Kalau daftar ini "dibetulkan" biar cocok sama kertas, yang terjadi bukan
     * label yang berubah — tapi tabel koreksi yang dibaca jadi tabel yang nggak
     * ada, dan seluruh kolom koreksi ikut salah tanpa satu pun error.
     */
    public const STANDARD_TERCETAK = [
        ['label' => 'Temperature Calibrator Constant 40T', 'cocok' => ['Temperature Calibrator Constant 40T', '99875850']],
        ['label' => 'Temperature Calibrator Yokogawa CA 150 Handy Cal', 'cocok' => ['Temperature Calibrator Yokogawa CA 150 Handy Cal', '23P1005']],
    ];

    /**
     * Unit thermohygro yang boleh dipilih di "Environmental Meter Used".
     *
     * Ketujuhnya, dan itu dari kertasnya sendiri: kedua master TITS
     * (`..._fungsi_Measure_utk_UUT.xlsm` dan `..._fungsi_Source_utk_UUT.xlsm`)
     * sama-sama mencetak TH-1..TH-7 lengkap di bawah judul "Thermohygro Used".
     *
     * Grup Inlab/Insitu-nya ikut penggolongan kanonik (`LembarKerjaTemplate`,
     * lembar pH). Kedua master TITS TIDAK mencetak grup sama sekali — cuma
     * daftar namanya — jadi grup di sini bawaan, bukan hasil baca kertas.
     * Aman: yang tersimpan `standard_id` yang sama persis apa pun grupnya, jadi
     * ini murni soal di bawah judul mana kotaknya muncul di layar. Kalau
     * cetakan TITS ternyata menaruh TH-7 di Insitu (seperti Conductivity &
     * TIDS), yang berubah cuma baris ini.
     *
     * Mempersempit daftar ini sudah pernah dicoba di profil lain dan hasilnya
     * kebalikan dari niatnya: sertifikat pH master `012-CAL-524` memakai TH-3,
     * dan TH-3 nggak ada di daftar yang dipersempit itu — teknisinya jadi
     * nggak punya pilihan yang benar sama sekali.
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

    private ?TitsCalculator $kalkulator = null;

    public function __construct(private readonly TabelKalibratorSuhu $tabel = new TabelKalibratorSuhu) {}

    public function kode(): string
    {
        return 'tits';
    }

    /**
     * Ejaan PERSIS seperti di lampiran akreditasi — huruf kecil di "tanpa".
     *
     * Ini kunci pencocokan ke `equipments.nama_alat_kemampuan` DAN ke
     * `calibration_capabilities.nama_alat`; beda satu huruf berarti alatnya
     * jatuh ke profil default (pH) tanpa error apa pun.
     */
    public function namaAlatKemampuan(): string
    {
        return 'Temperature Indicator tanpa Sensor';
    }

    /**
     * Lampiran akreditasi LK-285-IDN no. 1 nulis "Indicator" (Inggris, lihat
     * [namaAlatKemampuan]), sementara judul lembar kerja & dokumen labnya nulis
     * "Indikator" (Indonesia). Dua-duanya didaftarin.
     *
     * Singkatan "TITS" sengaja TIDAK didaftarin. Pencocokan di
     * `CalibrationProfileRegistry::kodeProfilDariNama()` nerima kunci yang
     * nempel di TENGAH nama, dan empat huruf itu terlalu pendek buat aman —
     * satu nama alat yang kebetulan memuatnya bakal diam-diam dapat lembar
     * suhu. Nama panjangnya sendiri selalu ada: yang dicocokin `nama_alat`
     * lampiran akreditasi, bukan singkatan yang diketik teknisi.
     *
     * @return list<string>
     */
    public function aliasNama(): array
    {
        return ['Temperature Indikator tanpa Sensor'];
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_TITS;
    }

    public function besaran(): string
    {
        return 'suhu';
    }

    /**
     * Satu angka per sel — TIDAK ada kolom suhu di dalam tiap pengulangan.
     *
     * Bawaan [CalibrationProfile::bentukPindaiFoto] `kolom_suhu = true` menuruti
     * bentuk lembar pH, yang tiap selnya memuat SEPASANG angka (pembacaan + °C).
     * Lembar ini cuma punya kolom `pembacaan`; suhu ruangnya dicatat sekali di
     * blok kondisi lingkungan.
     *
     * Dibiarkan `true`, pembaca foto diminta membaca kolom °C yang tidak pernah
     * ada di kertasnya — dan yang balik bukan error, tapi angka yang dikarang
     * supaya kolomnya kelihatan terisi.
     *
     * @return array{kolom_suhu: bool, standar_di_baris: bool, didukung: bool}
     */
    public function bentukPindaiFoto(): array
    {
        return ['kolom_suhu' => false, 'standar_di_baris' => false, 'didukung' => true];
    }

    /**
     * Tidak divonis PASS/FAIL — master tidak punya kolom batas keberterimaan.
     * Lihat docblock kelas.
     */
    public function punyaToleransi(): bool
    {
        return false;
    }

    /**
     * SATU U95 untuk seluruh sesi, dicetak sebagai baris di bawah tabel
     * (`SERTIFIKAT!E29 = 'Uncertainty 95% ±'`), bukan kolom per titik. Itu
     * memang bentuk budget-nya: satu tabel `PERHITUNGAN U95%` untuk semua titik.
     */
    public function u95PerTitik(): bool
    {
        return false;
    }

    /** Satuan tunggal — `°C` di seluruh kolom, kedua mode. */
    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        return self::SATUAN;
    }

    /**
     * Kolom hasil sertifikat: SATU desimal (`SERTIFIKAT!E20:L28` format `0.0`,
     * sama di kedua workbook).
     */
    public function desimalSertifikat(): ?int
    {
        return 1;
    }

    /**
     * `U95`: DUA desimal. Master Measure menulis `0.00`, master Source `0.0` —
     * yang dipakai yang lebih teliti. Lihat kejanggalan nomor 2 di docblock
     * kelas.
     */
    public function desimalU95(): ?int
    {
        return 2;
    }

    /**
     * `k` NOL desimal, mengikuti `SERTIFIKAT!O30` (format `0`).
     *
     * Ditiru karena itu bentuk sertifikat yang sudah terbit, walau artinya
     * `k = 2,40` tercetak `2`. Ditanyakan ke lab di
     * `docs/pertanyaan-lab-tits.md`.
     */
    public function desimalFaktorCakupan(): ?int
    {
        return 0;
    }

    /** `PERHITUNGAN FC!P15` format `0.0` — satu desimal untuk suhu ruang. */
    public function desimalSuhuEnv(): ?int
    {
        return 1;
    }

    /**
     * Kelembaban NOL desimal — `SERTIFIKAT!P14` (Measure, `173`) dan `P10`
     * (Source, `174`) berformat `0` (`61`).
     *
     * Dulu `1`, mengacu `PERHITUNGAN FC!P16` (`0.0`). K-50-15 (18 Okt 2026):
     * yang dicetak mengikuti format sel lembar SERTIFIKAT. Tampilan saja —
     * nilai di sesi tidak berubah.
     */
    public function desimalKelembabanEnv(): ?int
    {
        return 0;
    }

    /**
     * Kalibrator dibaca NOMINAL — tidak ada kurva suhu larutan di alat ini.
     * Koreksi kalibratornya datang dari tabel sertifikatnya sendiri, bukan dari
     * polinomial suhu.
     */
    public function standarBerkurvaSuhu(): bool
    {
        return false;
    }

    /**
     * Baris `Mode : …` yang tercetak persis di atas tabel hasil
     * (`SERTIFIKAT!E18 = CONCATENATE("Mode : Measure ", 'INPUT DATA'!X7)`).
     *
     * Bukan hiasan: dua sertifikat alat yang sama, dengan angka yang sama
     * bentuknya, hanya dibedakan baris ini dan nomor sertifikatnya.
     */
    public function catatanAtasTabelHasil(CalibrationSession $sesi): ?string
    {
        $mode = $this->modeSesi($sesi);
        $tipe = $this->tipeSensorSesi($sesi);

        if ($mode === null) {
            return null;
        }

        return trim(sprintf('Mode : %s %s', $mode === TabelKalibratorSuhu::MODE_MEASURE ? 'Measure' : 'Source', $tipe ?? ''));
    }

    /**
     * Bentuk lembar SERTIFIKAT master (K-50-15). Bersama keluarga Suhu
     * ([BentukSertifikatSuhu]): judul `Standard Reading (oC)` tanpa baris
     * satuan, label `Uncertainty  95%  ±`, kolom Standard used & `Issuance
     * Date` tanpa titik dua (`173!B34:Q35`, `173!B41`; `174!B29:Q30`,
     * `174!B36`). Khas TITS: `End of Certificate` sesudah tanda tangan
     * (`173!F53`, `174!F47` — bunyi sama, spasi tepi master dibuang).
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        return [
            ...self::tataLetakSuhuMaster(parent::tataLetakSertifikat($sesi)),
            'akhir_sertifikat' => '--------- End of Certificate  ---------',
            // G0-b (P3): `173!F14` = `INPUT DATA!E15` (kapasitas diketik, mis.
            // `2000 °C / 0.1 °C`), Source `174!F10` = `-`.
            'kapasitas_master' => ['graduasi' => 'resolusi'],
        ];
    }

    /**
     * Kapasitas yang dicetak master (`spesifikasi_alat.kapasitas`, diketik) —
     * BUKAN rentang ukur alat. Tidak diisi = `-` (master Source).
     */
    public function kapasitasCetakMaster(CalibrationSession $sesi): float|int|string|null
    {
        $kapasitas = $sesi->spesifikasi_alat['kapasitas'] ?? null;

        return is_numeric($kapasitas) ? (float) $kapasitas : null;
    }

    /**
     * Master TITS mencetak selisih yang membulat ke nol sebagai `0.0`, bukan
     * `-0.0` (PDF master `173!L20:L28`; G0-b P4, keputusan pemilik 10 Nov 2026).
     * Hanya cetak: `tanda_nol` dibekukan per baris snapshot, nilai tidak berubah.
     */
    public function tandaNolDicetak(): bool
    {
        return false;
    }

    /**
     * Format sel tabel hasil: Standard, UUT, Correction `0.0` di kedua master
     * (`173!E20:L28`, `174!E16:L23` — `5.0`, bukan `5`). U95 beda per varian:
     * Measure `0.00` (`173!L29` `0.85`), Source `0.0` (`174!L24` `1.2`). `k`
     * `0` (`173!O30`, `174!O25`). Mode tidak terbaca = bentuk Measure, sama
     * dengan [desimalU95] lama. Dibaca dari `format_sertifikat` peta sel
     * `kalibrator_suhu` (K-50-15), bukan konstanta.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        // Dari `format_sertifikat` peta sel `kalibrator_suhu` (varian = mode master).
        return $this->formatSertifikatMaster(
            $this->modeSesi($sesi) === TabelKalibratorSuhu::MODE_SOURCE ? 'source' : 'measure',
            $titikUkur,
        );
    }

    /**
     * SENGAJA `null` — alat ini tidak punya budget per titik. U95-nya lahir
     * sekali untuk seluruh sesi lewat [hitungPerGrup]. Balik `null` bikin
     * `GumCalculator::hitungTitik()` jatuh ke jalur CMC apa adanya kalau suatu
     * saat terpanggil untuk alat ini, bukan menyusun budget karangan yang
     * kelihatan sah.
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
     * Hitung seluruh sesi sekaligus — pengganti jalur per-titik untuk alat ini.
     *
     * Mode & tipe sensor dibaca dari `konteks` tiap titik, bukan dari master
     * alat: dua-duanya milik SESI (satu indikator dikalibrasi dua mode, dan bisa
     * dengan tipe sensor berbeda tiap kali). Pemanggil mengisinya dari
     * `calibration_sessions.mode_kalibrasi` & `.tipe_sensor`.
     *
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>, standard: Standard, konteks?: array<string, mixed>}>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        $titik = array_values($titik);
        $konteks = $titik[0]['konteks'] ?? [];
        $mode = $this->normalkanMode($konteks['mode_tits'] ?? null);
        $tipeSensor = $this->normalkanTipeSensor($konteks['tipe_sensor'] ?? null);
        $standar = $titik[0]['standard'];
        $merk = $this->merkKalibrator($standar);

        // Tanpa salah satu dari tiga hal ini, hitungannya BUKAN cuma kurang
        // teliti — dia mengarang. Yang dilaporkan alasannya per titik, bukan
        // pengecualian yang menghentikan seluruh permintaan: teknisi masih boleh
        // menyimpan lembar kerja yang belum lengkap.
        $kurang = $this->syaratKurang($mode, $tipeSensor, $merk, $standar);

        if ($kurang !== null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(
                    static fn (array $t): array => ['titik_ke' => (int) $t['titik_ke'], 'alasan' => $kurang],
                    $titik,
                ),
            ];
        }

        $kemampuan = $this->kemampuanTipeSensor($equipment, $tipeSensor);

        if ($kemampuan === null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(
                    static fn (array $t): array => [
                        'titik_ke' => (int) $t['titik_ke'],
                        'alasan' => isset(self::PARAMETER_CMC[$tipeSensor])
                            ? sprintf(
                                'CMC buat sensor %s ("%s") belum ada di master kemampuan kalibrasi — jalankan '
                                .'CalibrationCapabilitySeeder dulu.',
                                $tipeSensor,
                                self::PARAMETER_CMC[$tipeSensor],
                            )
                            : sprintf(
                                'Lab belum punya klaim CMC buat sensor %s — lampiran akreditasi cuma memuat '
                                .'Type K/J/T/N/R/S dan Resistance sensor. Sesinya boleh disimpan, tapi U95-nya '
                                .'nggak bisa diterbitkan.',
                                $tipeSensor,
                            ),
                    ],
                    $titik,
                ),
            ];
        }

        // Titik yang tidak punya baris di tabel koreksi kalibrator dibuang
        // dengan alasan yang kebaca, bukan dipaksa memakai koreksi nol.
        $siap = [];
        $belumDihitung = [];

        foreach ($titik as $t) {
            $setpoint = (float) $t['titik_ukur'];

            if ($this->tabel->koreksi($mode, $merk, $tipeSensor, $setpoint) === null) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Tabel koreksi kalibrator %s mode %s untuk sensor %s nggak punya satu pun titik — '
                        .'titik %s °C nggak bisa dikoreksi.',
                        TabelKalibratorSuhu::MERK_TERCETAK[$merk] ?? $merk,
                        $mode,
                        $tipeSensor,
                        $setpoint,
                    ),
                ];

                continue;
            }

            $siap[] = [
                'titik_ke' => (int) $t['titik_ke'],
                'titik_ukur' => $setpoint,
                'pembacaan' => $t['pembacaan'],
            ];
        }

        if ($siap === []) {
            usort($belumDihitung, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

            return ['hitungan' => [], 'belum_dihitung' => $belumDihitung];
        }

        $hasil = ($this->kalkulator ??= new TitsCalculator($this->tabel))->hitungSesi($siap, [
            'mode' => $mode,
            'merk_kalibrator' => $merk,
            'tipe_sensor' => $tipeSensor,
            'resolusi' => (float) $equipment->resolusi,
            'cmc' => (float) $kemampuan->ketidakpastian_terbaik,
        ]);

        $hitungan = $this->barisHitungan($hasil, $standar, $kemampuan);

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);
        usort($belumDihitung, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $belumDihitung];
    }

    /**
     * Peringatan yang muncul di layar teknisi & admin SEBELUM sertifikat terbit.
     *
     * Tiga hal yang dijaga, dan ketiganya jenis kesalahan yang tidak memunculkan
     * error di mana pun kalau lolos:
     *
     *  1. **Mode atau tipe sensor belum diisi.** Tanpa keduanya sesi tidak
     *     kehitung sama sekali — lebih baik teknisi tahu sekarang, bukan waktu
     *     sertifikatnya ditahan admin.
     *  2. **Titik di luar rentang RLK tipe sensor itu.** CMC Type T cuma berlaku
     *     sampai 400 °C; titik 600 °C di sesi Type T tetap keluar angkanya, tapi
     *     angka itu di luar yang diakui akreditasi.
     *  3. **Titik jauh dari titik tabel kalibrator terdekat.** Koreksi diambil
     *     dari titik tabel TERDEKAT tanpa interpolasi — setpoint 1100 dengan
     *     tabel yang cuma punya 1000 & 1200 mengambil koreksi titik 100 °C
     *     jauhnya, dan itu tidak kelihatan dari angka manapun di sertifikat.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $peringatan = [];
        $mode = $this->modeSesi($sesi);
        $tipeSensor = $this->tipeSensorSesi($sesi);

        if ($mode === null) {
            $peringatan[] = [
                'kode' => 'tits_mode_kosong',
                'pesan' => 'Mode kalibrasi (Measure / Source) belum dipilih. Arah perhitungan koreksi berbalik '
                    .'antara keduanya, jadi tanpa ini sesinya nggak bisa dihitung sama sekali.',
            ];
        }

        if ($tipeSensor === null) {
            $peringatan[] = [
                'kode' => 'tits_tipe_sensor_kosong',
                'pesan' => 'Tipe sensor (Type K/N/B/T/R/S/J atau RTD) belum dipilih. Koreksi kalibrator, '
                    .'ketidakpastiannya, drift-nya, dan CMC lab semuanya beda per tipe.',
            ];
        }

        if ($mode === null || $tipeSensor === null) {
            return $peringatan;
        }

        $rlk = self::CMC_TIPE_SENSOR[$tipeSensor] ?? null;
        $merk = $this->merkKalibrator($sesi->rawMeasurements->first()?->standard);

        foreach ($sesi->uncertaintyCalculations as $baris) {
            $setpoint = (float) $baris->titik_ukur;

            if ($rlk !== null && ($setpoint < $rlk['min'] || $setpoint > $rlk['maks'])) {
                $peringatan[] = [
                    'kode' => 'tits_titik_luar_rlk',
                    'pesan' => sprintf(
                        'Titik ke-%d (%s °C) di luar rentang RLK sensor %s (%s…%s °C) — angkanya tetap keluar '
                        .'tapi di luar yang diakui akreditasi.',
                        $baris->titik_ke,
                        $setpoint,
                        $tipeSensor,
                        $rlk['min'],
                        $rlk['maks'],
                    ),
                ];
            }

            if ($merk === null) {
                continue;
            }

            $koreksi = $this->tabel->koreksi($mode, $merk, $tipeSensor, $setpoint);

            if ($koreksi !== null && abs($koreksi['titik'] - $setpoint) > self::JARAK_TITIK_WAJAR) {
                $peringatan[] = [
                    'kode' => 'tits_titik_jauh_dari_tabel',
                    'pesan' => sprintf(
                        'Titik ke-%d (%s °C) mengambil koreksi kalibrator dari titik tabel %s °C — selisih %s °C. '
                        .'Tabelnya nggak diinterpolasi, jadi koreksi %s °C dipakai utuh.',
                        $baris->titik_ke,
                        $setpoint,
                        $koreksi['titik'],
                        round(abs($koreksi['titik'] - $setpoint), 3),
                        $koreksi['nilai'],
                    ),
                ];
            }
        }

        return $peringatan;
    }

    /**
     * Selisih setpoint ke titik tabel kalibrator yang masih dianggap wajar.
     *
     * 50 °C: cukup longgar untuk setpoint bulat yang meleset dari titik tabel
     * (995 vs 1000), cukup ketat untuk menangkap setpoint yang jatuh di tengah
     * dua titik tabel yang berjauhan — 1100 di antara 1000 & 1200 kena, dan
     * memang itu kasus yang paling berbahaya.
     */
    public const JARAK_TITIK_WAJAR = 50.0;

    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        $bentuk = $this->bentukLengkap();

        if ($untukAdmin) {
            $bentuk['bagian'][] = $this->bagianAdmin();
        }

        return $this->tautkanStandarTitik($this->tautkanStandar($this->isiPilihanThermohygro($bentuk, $equipment), $equipment), $equipment);
    }

    /**
     * Kalibrator yang menempel ke tiap baris tabel sebagai NILAI AWAL.
     *
     * Beda arti dari sembilan alat lain: di sana tiap titik memang punya
     * standarnya sendiri (buffer pH 4 tidak bisa dipakai untuk titik 7). Di sini
     * satu kalibrator melayani semua titik, dan yang dipilih ditentukan
     * teknisi lewat "Usage Check" — pasangan ini cuma mengisi kotaknya supaya
     * lembar kerja tidak datang dengan sembilan baris ber-`standard_id` kosong
     * yang harus diisi satu per satu.
     *
     * **Yang dipasang Yokogawa**, bukan Constant, dan itu bukan urutan abjad:
     * kedua sesi master memakainya, dan sertifikat Constant 40T sudah lewat masa
     * berlaku (28 Agustus 2025). Kalau lab memakai Constant, teknisi mengganti
     * pilihannya — dan `TitsProfile` membaca merk dari standar yang benar-benar
     * dikirim, bukan dari daftar ini.
     *
     * @return list<array{titik: float, standar: list<string>}>
     */
    public function standarPerTitik(): array
    {
        return array_map(
            static fn (float $t): array => [
                'titik' => $t,
                'standar' => ['Temperature Calibrator Yokogawa CA 150 Handy Cal', '23P1005'],
            ],
            self::TITIK_SARAN,
        );
    }

    /**
     * Baris `uncertainty_calculations` untuk tiap titik.
     *
     * Semua titik membawa `uc` / `v_eff` / `k` / `U95` yang SAMA — itu memang
     * yang dicetak sertifikatnya (satu baris `Uncertainty 95% ±` di bawah tabel,
     * bukan per titik). Yang beda per titik cuma nilai standar terkoreksi,
     * pembacaan UUT, koreksi, STDEV, dan Type A-nya sendiri.
     *
     * @param  array<string, mixed>  $hasil
     * @return list<array<string, mixed>>
     */
    private function barisHitungan(array $hasil, Standard $standar, CalibrationCapability $kemampuan): array
    {
        // RSS komponen Type B saja — yang IKUT dijumlah DAN bukan pengulangan.
        // Aturannya identik dengan `GumCalculator::hitungDariBudget()` supaya dua
        // jalur ini tidak berbeda arti untuk kolom yang sama.
        $typeB = sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter(
                $hasil['budget'],
                static fn (array $k): bool => $k['disertakan'] && $k['distribusi'] !== 't-student',
            ),
        )));

        $audit = $this->jejakAudit($hasil, $kemampuan);
        $sekarang = Carbon::now();

        return array_map(static fn (array $t): array => [
            'standard_id' => $standar->id,
            'titik_ke' => $t['titik_ke'],
            // Kolom `Standard Reading` sertifikat — setpoint + koreksi kalibrator
            // (mode measure) atau rata-rata bacaan standar + koreksi (mode
            // source). Setpoint mentahnya tetap utuh di `raw_measurements`.
            'titik_ukur' => $t['titik_ukur'],
            // Kolom `Unit Under Test`.
            'rata_rata' => $t['rata_rata'],
            'error' => $t['error'],
            'koreksi' => $t['koreksi'],
            'standar_deviasi' => $t['standar_deviasi'],
            'jumlah_pengulangan' => $t['jumlah_pengulangan'],
            'type_a' => $t['type_a'],
            'type_b_components' => $audit,
            'type_b' => $typeB,
            'ketidakpastian_gabungan' => $hasil['ketidakpastian_gabungan'],
            'faktor_cakupan_k' => $hasil['faktor_cakupan_k'],
            'derajat_kebebasan_efektif' => $hasil['derajat_kebebasan_efektif'],
            'ketidakpastian_diperluas' => $hasil['u95_sertifikat'],
            // Tidak divonis PASS/FAIL — lihat [punyaToleransi].
            'toleransi' => null,
            'keputusan' => null,
            'calculated_at' => $sekarang,
        ], $hasil['titik']);
    }

    /**
     * Jejak audit yang disimpan di `uncertainty_calculations.type_b_components`.
     *
     * Bentuknya **LIST komponen**, bukan peta bertingkat — `CalibrationResource`
     * memetakannya dengan `array_map(fn (array $k) => …)`, jadi peta bertingkat
     * bikin seluruh endpoint sesi meledak HTTP 500 begitu ada satu sesi alat ini
     * dibuka. Ketahuan lewat `kalibrasi:uji-profil`, bukan lewat suite — test
     * profil ini tidak pernah melewati resource.
     *
     * Isinya komponen budget dulu, lalu tiap catatan penyimpangan master sebagai
     * baris tersendiri, lalu konteks sesi (mode/tipe sensor/kalibrator) yang
     * tanpa itu pembaca jejak audit tidak punya cara tahu tabel mana yang
     * dipakai.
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
            // Ditulis eksplisit termasuk waktu `true`: pembaca jejak audit harus
            // bisa lihat komponen mana yang IKUT tanpa hafal kuirk master.
            'disertakan' => $k['disertakan'],
        ], $hasil['budget']);

        // Baris pembanding CMC, SELALU — bukan cuma waktu CMC menang.
        //
        // `CalibrationValidator::periksaU95MeledakDariCmc()` mencari angka CMC
        // titik lewat baris ini (`cmcTitik()`). Tanpa dia gerbangnya `continue`
        // diam-diam, dan sesi ber-U95 ratusan kali CMC — persis bentuk
        // `CAL/2026/08/0043` — lolos terbit tanpa satu pun peringatan. Baris
        // `lantai_cmc` di catatan audit TIDAK bisa menggantikannya: dia cuma
        // lahir waktu CMC > U hitung, yaitu justru bukan kasus yang berbahaya,
        // dan `nilai`-nya U hitung, bukan CMC.
        $audit[] = $this->barisPerbandinganCmc(
            (float) $hasil['ketidakpastian_diperluas'],
            (float) ($hasil['cmc'] ?? 0.0),
            self::SATUAN,
        );

        foreach ($hasil['catatan_audit'] as $catatan) {
            $audit[] = [
                'sumber' => $catatan['kode'],
                'keterangan' => $catatan['pesan'],
                'distribusi' => '-',
                'nilai' => $hasil['ketidakpastian_diperluas'],
            ];
        }

        $audit[] = [
            'sumber' => 'konteks_sesi',
            'keterangan' => sprintf(
                'Mode %s, sensor %s, kalibrator %s. STDEV terbesar %s °C dari %d titik, %d pembacaan per arah. '
                .'CMC "%s" %s °C, U95 dilaporkan dari %s.',
                $hasil['mode'],
                $hasil['tipe_sensor'],
                TabelKalibratorSuhu::MERK_TERCETAK[$hasil['merk_kalibrator']] ?? $hasil['merk_kalibrator'],
                rtrim(rtrim(number_format($hasil['standar_deviasi_maks'], 8, '.', ''), '0'), '.'),
                count($hasil['titik']),
                $hasil['jumlah_pengulangan'],
                (string) $kemampuan->parameter,
                rtrim(rtrim(number_format($hasil['cmc'], 8, '.', ''), '0'), '.'),
                $hasil['sumber_u95'] === 'cmc' ? 'lantai CMC' : 'hitungan budget',
            ),
            'distribusi' => '-',
            'nilai' => $hasil['ketidakpastian_diperluas'],
            'mode' => $hasil['mode'],
            'tipe_sensor' => $hasil['tipe_sensor'],
            'merk_kalibrator' => $hasil['merk_kalibrator'],
            'cmc' => $hasil['cmc'],
            'cmc_parameter' => $kemampuan->parameter,
            'sumber_u95' => $hasil['sumber_u95'],
            'ketidakpastian_diperluas_hitung' => $hasil['ketidakpastian_diperluas'],
        ];

        return $audit;
    }

    /**
     * Alasan sesi ini belum bisa dihitung, atau `null` kalau syaratnya lengkap.
     */
    private function syaratKurang(?string $mode, ?string $tipeSensor, ?string $merk, ?Standard $standar): ?string
    {
        if ($mode === null) {
            return 'Mode kalibrasi (Measure / Source) belum dipilih di sesi ini. Arah perhitungan koreksi '
                .'berbalik antara keduanya, jadi hitungannya nggak boleh nebak.';
        }

        if ($tipeSensor === null) {
            return 'Tipe sensor (Type K/N/B/T/R/S/J atau RTD) belum dipilih di sesi ini. Koreksi kalibrator, '
                .'ketidakpastian, drift, dan CMC semuanya beda per tipe.';
        }

        if ($merk === null) {
            return sprintf(
                'Kalibrator standar "%s" nggak dikenali merknya — tabel koreksinya cuma ada buat Constant '
                .'& Yokogawa. Betulin kolom `merk` standar itu di master.',
                $standar?->nama ?? '(kosong)',
            );
        }

        if ($this->tabel->drift($mode, $merk, $tipeSensor) === null
            && $this->tabel->u95Maksimum($mode, $merk, $tipeSensor) === null) {
            return sprintf(
                'Kalibrator %s mode %s nggak punya tabel sama sekali buat sensor %s.',
                TabelKalibratorSuhu::MERK_TERCETAK[$merk] ?? $merk,
                $mode,
                $tipeSensor,
            );
        }

        return null;
    }

    /**
     * CMC untuk tipe sensor ini, dicocokkan lewat kolom `parameter`.
     *
     * BUKAN lewat `range_min`/`range_max` seperti sepuluh alat lain: rentang RLK
     * ketujuh tipe sensor saling tumpang tindih (Type K −20…1000 dan Type N
     * −20…1000 identik), jadi pencocokan berbasis rentang akan memulangkan baris
     * pertama yang muat dan diam-diam memakai CMC tipe lain.
     *
     * `$equipment` dipakai buat MENGUNCI ORGANISASI. Sebelumnya parameter itu
     * diterima tapi tidak pernah dibaca, jadi pencarian ini menyisir SELURUH
     * `calibration_capabilities` lintas lab: `first()` memulangkan baris TITS
     * lab mana pun yang kebetulan lebih dulu ke-insert, dan angka CMC-nya
     * langsung jadi lantai U95 di sertifikat lab yang lagi kerja. Satu-PT bikin
     * itu tidak pernah kelihatan; PT kedua bikin dia jadi temuan audit.
     */
    private function kemampuanTipeSensor(Equipment $equipment, string $tipeSensor): ?CalibrationCapability
    {
        $parameter = self::PARAMETER_CMC[$tipeSensor] ?? null;

        if ($parameter === null) {
            return null;
        }

        return CalibrationCapability::query()
            ->where('nama_alat', $this->namaAlatKemampuan())
            ->where('parameter', $parameter)
            ->when(
                $equipment->organization_id !== null,
                fn ($q) => $q->milikOrganisasi($equipment->organization_id),
            )
            ->first();
    }

    /**
     * TITS **nggak** diadu ke `equipments.resolusi`. Buktinya berlapis:
     *
     * 1. **Kolom "Resolusi" di lembar TITS itu isian header, bukan spesifikasi
     *    per alat.** Dua sesi contoh di master — GL840 dan Siemens Simatic —
     *    sama-sama tertulis `0,1`, dua merk yang sama sekali beda.
     *
     * 2. **Alat di sesi Measure itu Graphtec GL840 s/n C305B1470 — kotak fisik
     *    yang SAMA dengan Recorder standar lab sendiri.** Dan soal kotak itu
     *    `CalibrationValidator` sudah menulis, buat jalur Enclosure: *"Data
     *    master asli memang berpresisi 0,01 °C."* Dua tempat di produk ini
     *    nggak boleh menyatakan dua daya baca berbeda buat satu alat.
     *
     * 3. **Angkanya sendiri berpindah daya baca menurut besarannya.** Di master
     *    Measure: −20,05 / 9,85 / 50,16 / 199,65 / 399,85 berpresisi 0,01,
     *    sementara 600,70 / 800,80 / 1000,10 — delapan belas angka beruntun di
     *    tiga titik teratas — semuanya kelipatan 0,1. Itu indikator yang
     *    pindah rentang, dan daya baca yang pindah rentang **nggak bisa
     *    diwakili satu skalar** di `equipments.resolusi`.
     *
     * Akibat sebelum ini: 25 dari 54 pembacaan sesi `22506.01.A` ke-flag
     * "bukan kelipatan resolusi alat, jadi layarnya nggak mungkin nunjukin
     * angka itu" — menuduh salah ketik atas angka yang disalin apa adanya dari
     * lembar master lab, tiap kali sesi TITS Measure mau di-approve.
     *
     * **Yang TIDAK dilakukan: mengubah `0,1` jadi `0,01` di master.** Angka itu
     * kecetak di sertifikat dan ikut ngitung budget ketidakpastian (`Z21`);
     * menggesernya menggeser U95 yang sekarang cocok dengan Excel lab sampai
     * digit terakhir. Kalau lab memang mau membetulkan angkanya, itu keputusan
     * lab atas data master — bukan efek samping dari membereskan kebisingan
     * layar.
     *
     * Perlindungan yang beneran penting tetap jalan: `pembacaan_di_luar_rentang`
     * nggak ikut dimatikan, jadi koma yang kegeser tetap ketangkep.
     */
    public function pembacaanDiadukeResolusi(): bool
    {
        return false;
    }

    /** Mode sesi, dinormalkan ke `measure`/`source` atau `null`. */
    private function modeSesi(CalibrationSession $sesi): ?string
    {
        return $this->normalkanMode($sesi->mode_kalibrasi);
    }

    /** Tipe sensor sesi, dinormalkan ke ejaan [TabelKalibratorSuhu::TIPE_SENSOR]. */
    private function tipeSensorSesi(CalibrationSession $sesi): ?string
    {
        return $this->normalkanTipeSensor($sesi->tipe_sensor);
    }

    private function normalkanMode(mixed $mode): ?string
    {
        $mode = is_string($mode) ? strtolower(trim($mode)) : null;

        return in_array($mode, [TabelKalibratorSuhu::MODE_MEASURE, TabelKalibratorSuhu::MODE_SOURCE], true)
            ? $mode
            : null;
    }

    /**
     * Ejaan tipe sensor diseragamkan sebelum dipakai jadi kunci tabel.
     *
     * Master sendiri memakai dua nama untuk barang yang sama — `PT100` di header
     * tabel STANDAR KALIBRATOR, `RTD` di tabel CMC dan dropdown enclosure. Yang
     * berlaku di sini `RTD`; `pt100` diterima sebagai alias supaya data yang
     * datang dari lembar kertas tidak ditolak karena beda nama.
     */
    private function normalkanTipeSensor(mixed $tipe): ?string
    {
        if (! is_string($tipe)) {
            return null;
        }

        $bersih = strtolower(preg_replace('/[\s_-]+/', ' ', trim($tipe)) ?? '');

        if (in_array($bersih, ['pt100', 'pt 100', 'rtd', 'prt'], true)) {
            return 'RTD';
        }

        foreach (TabelKalibratorSuhu::TIPE_SENSOR as $dikenal) {
            if ($bersih === strtolower($dikenal)) {
                return $dikenal;
            }
        }

        // "type k" ditulis "k" doang di sebagian lembar kertas.
        foreach (TabelKalibratorSuhu::TIPE_SENSOR as $dikenal) {
            if (str_starts_with($dikenal, 'Type ') && $bersih === strtolower(substr($dikenal, 5))) {
                return $dikenal;
            }
        }

        return null;
    }

    /**
     * Merk kalibrator dari master `standards`, jadi kunci tabel koreksi.
     *
     * Dibaca dari kolom `merk`, bukan dari nama: nama standar diketik admin dan
     * bentuknya bebas ("Temperature Calibrator Yokogawa CA 150 Handy Cal"),
     * sementara `merk` kolom terkendali yang isinya memang satu kata.
     */
    private function merkKalibrator(?Standard $standar): ?string
    {
        $merk = strtolower(trim((string) ($standar?->merk ?? '')));

        return in_array($merk, TabelKalibratorSuhu::MERK, true) ? $merk : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function bentukLengkap(): array
    {
        return [
            'kode_dokumen' => self::KODE_DOKUMEN,
            // Nomor METODE ikut, walau nomor FORMULIR-nya belum ada. Dua hal
            // yang beda: yang FM dokumen terkendali yang memang belum terbit,
            // yang IK sudah dipakai dan tercetak di sertifikat. Tanpa baris ini
            // kop lembar kerja TITS kosong melompong — satu-satunya dari
            // sebelas alat — padahal nomor metodenya sudah diketahui.
            'kode_metode' => self::KODE_METODE,
            'judul' => 'Calibration Worksheet - Temperature Indicator Tanpa Sensor (TITS)',
            'jumlah_pengulangan' => self::PENGULANGAN_PER_ARAH,
            'arah_pembacaan' => ['UP', 'DOWN'],
            'larutan_standar' => self::TITIK_SARAN,
            'satuan' => self::SATUAN,
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Kolom yang belum bisa diisi di lapangan boleh dikosongin — lembar kerja '
                .'tetap bisa dikirim. Titik yang datanya belum cukup nggak ikut dihitung. Khusus alat ini, '
                .'MODE (Measure/Source) dan TIPE SENSOR wajib dipilih: arah perhitungan koreksi berbalik antara '
                .'dua mode, dan koreksi kalibrator beda per tipe sensor.',
            // Urutan & tulisan ikut `SIDIK-FM-CAL-0505_Rev.3` (revisi tampilan
            // 9 Okt 2026) — kertasnya BERBAHASA INGGRIS, jadi labelnya pun
            // Inggris. Dua hal ditahan kerangka bersama: blok Standard Used
            // tetap SEBELUM tabel (di kertas di bawahnya), dan isian di luar
            // kertas dikumpulkan sebelum tanda tangan.
            //
            // Tabelnya SENGAJA tanpa `tampilan: kartu_per_set_point`: tabel
            // Before dilipat (keputusan 6 Okt 2026), dan baris UP/DOWN per set
            // point seperti kertas butuh widget HP baru.
            'bagian' => [
                [
                    'kode' => 'identitas_alat',
                    'halaman' => 1,
                    'judul' => 'Identitas Alat dan Data Customer',
                    'field' => [
                        // Urutannya sengaja SAMA dengan tujuh lembar suhu yang
                        // lain: pilih alat dulu, identitas yang keisi otomatis
                        // menyusul, dua tanggal sesudahnya.
                        //
                        // Dulu dua tanggal itu ada di PALING ATAS — cuma di
                        // lembar ini. Teknisi yang pindah antar lembar suhu
                        // ketemu kotak pertama yang beda tiap kali, dan kotak
                        // pertama itu justru yang paling sering salah isi:
                        // matanya sudah hafal "yang atas itu Pilih alat".
                        $this->field('equipment_id', 'Pilih Alat', 'pilihan', sumber: 'master_alat'),
                        $this->field('equipment.nama_alat', 'Name', 'teks', sumber: 'otomatis'),
                        $this->field('alat_merk', 'Merk', 'teks'),
                        $this->field('alat_model', 'Type', 'teks'),
                        $this->field('alat_serial_number', 'Serial Number', 'teks'),
                        $this->field('spesifikasi_alat.kapasitas', 'Capacity', 'angka', satuan: self::SATUAN),
                        $this->field('spesifikasi_alat.resolusi', 'Graduation/Resolution', 'angka', satuan: self::SATUAN),
                        $this->field('lokasi', 'Calibration Location', 'pilihan', pilihan: [
                            ['nilai' => 'lab', 'label' => 'Inlab'],
                            ['nilai' => 'onsite', 'label' => 'Insitu'],
                        ]),
                        // Kolom teks bebas nama tempat buat sesi Insitu. Tanpa
                        // dia sertifikat Insitu kecetak nama RUANG LAB — tempat
                        // yang alatnya nggak pernah ke sana.
                        $this->field('lokasi_nama', 'Nama Tempat (Insitu)', 'teks', tampilKalau: self::TAMPIL_KALAU_INSITU),
                        $this->field(
                            'room_id',
                            'Ruangan (Inlab)',
                            'pilihan',
                            sumber: 'master_ruangan',
                            tampilKalau: self::TAMPIL_KALAU_INLAB,
                        ),
                        // "Type Cal." di kertas = tipe sensor yang disimulasikan
                        // kalibrator. Menentukan angka (koreksi kalibrator beda
                        // per tipe), dan memang tercetak di kop — bukan isian di
                        // luar kertas. Daftar pilihannya TIDAK diubah ke kertas
                        // (kertas tanpa "B"): itu kosakata tabel koreksi.
                        $this->field('tipe_sensor', 'Type Cal.', 'pilihan', pilihan: array_map(
                            static fn (string $t): array => ['nilai' => $t, 'label' => $t],
                            TabelKalibratorSuhu::TIPE_SENSOR,
                        )),
                        $this->field('tanggal_terima', 'Received Date', 'tanggal'),
                        $this->field('tanggal_kalibrasi', 'Calibration Date', 'tanggal'),
                        // Environment Condition + Thermohygro dicetak DI DALAM
                        // panel identitas kertas FM-0505, bukan di Calibration
                        // Result — dulu di sini ditumpangkan ke bagian `hasil`.
                        //
                        // Awalan `Env. Condition —` SENGAJA dipertahankan (kertas:
                        // "Environment Condition : T awal / RH awal"): lembar cetak
                        // OCR menyusun tabel kondisi lingkungannya dari awalan
                        // itu (`TataLetakLembar::AWALAN_LINGKUNGAN`). Yang ikut
                        // kertas nama barisnya — awal/akhir.
                        $this->field('suhu_awal', 'Env. Condition — awal', 'angka', satuan: '°C'),
                        $this->field('kelembaban_awal', 'Env. Condition — awal', 'angka', satuan: '%RH'),
                        $this->field('suhu_akhir', 'Env. Condition — akhir', 'angka', satuan: '°C'),
                        $this->field('kelembaban_akhir', 'Env. Condition — akhir', 'angka', satuan: '%RH'),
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
                        $this->field('pemilik_nama', 'Owner', 'teks'),
                        $this->field('pemilik_alamat', 'Address', 'teks_panjang'),
                    ],
                ],
                [
                    'kode' => 'usage_check',
                    'halaman' => 1,
                    'judul' => 'Standard Used',
                    'baris' => self::STANDARD_TERCETAK,
                    'field' => [
                        $this->field('standar_dicek.*.dipakai', 'Usage Check', 'centang'),
                        $this->field('standar_dicek.*.keterangan', 'Keterangan', 'teks'),
                    ],
                ],
                [
                    'kode' => 'hasil',
                    'halaman' => 1,
                    'judul' => 'Data Kalibrasi',
                    'field' => [],
                    'tabel' => [
                        // Kertas 0505 cuma punya SATU tabel; Before tidak
                        // dihitung maupun dicetak. Keputusan pemilik 6 Okt 2026:
                        // dilipat secara bawaan di HP, JANGAN dihapus — isiannya
                        // tetap tersimpan dan bisa dibuka saat pemeriksaan.
                        [...$this->tabelHasil('sebelum_adjustment', 'Before Adjustment Reading'), 'terlipat' => true],
                        $this->tabelHasil('sesudah_adjustment', 'After Adjustment Reading'),
                    ],
                ],
                // Isian yang TIDAK tercetak di FM-0505 tapi dipakai olah data.
                // Kodenya tetap; yang pindah cuma letaknya (dulu CALIBRATION
                // DATA, di depan tabel). Lihat `ProfilSuhuPasangan::bagianDiLuarKertas()`.
                [
                    'kode' => 'data_kalibrasi',
                    'halaman' => 1,
                    'judul' => 'Di luar kertas',
                    'di_luar_kertas' => true,
                    'field' => array_map(
                        static fn (array $f): array => [...$f, 'di_luar_kertas' => true],
                        [
                            // Menentukan ARAH koreksi — berbalik antara dua mode.
                            $this->field('mode_kalibrasi', 'Mode (Measure/Source)', 'pilihan', pilihan: [
                                ['nilai' => TabelKalibratorSuhu::MODE_MEASURE, 'label' => 'Measure (UUT membaca)'],
                                ['nilai' => TabelKalibratorSuhu::MODE_SOURCE, 'label' => 'Source (UUT men-source)'],
                            ]),
                            // Kertas cuma mencetak Capacity & Graduation/Resolution.
                            $this->field('spesifikasi_alat.rentang_ukur', 'Rentang Ukur', 'angka', satuan: self::SATUAN),
                            $this->field(
                                'calibration_method_id',
                                'Metode Kalibrasi',
                                'pilihan',
                                sumber: 'master_metode',
                            ),
                        ],
                    ),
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
    }

    /**
     * @return array<string, mixed>
     */
    private function bagianAdmin(): array
    {
        return [
            'kode' => 'administratif',
            'halaman' => 1,
            'judul' => 'Data Administratif (Admin)',
            'field' => [
                $this->field('nomor_order', 'Order Number', 'teks', hanyaAdmin: true),
                $this->field('certificate.nomor', 'Certificate Number', 'teks', sumber: 'otomatis', hanyaAdmin: true),
                $this->field('suhu_ketidakpastian', 'U95% Suhu', 'angka', sumber: 'otomatis', satuan: '°C', hanyaAdmin: true),
                $this->field('kelembaban_ketidakpastian', 'U95% Kelembaban', 'angka', sumber: 'otomatis', satuan: '%RH', hanyaAdmin: true),
            ],
        ];
    }

    /**
     * Satu tabel hasil: baris = titik, kolom = pembacaan, enam kali per titik
     * (UP 1–3, DOWN 1–3).
     *
     * `titik_bisa_diubah` = baris tabel ini SARAN, bukan daftar tertutup —
     * satu-satunya alat sejauh ini yang begitu. Rentang UUT beda-beda, dan
     * memaksa sembilan titik master ke alat berentang 0–200 °C berarti teknisi
     * mengosongkan enam baris tiap sesi.
     *
     * @return array<string, mixed>
     */
    private function tabelHasil(string $tahap, string $judul): array
    {
        $nomor = range(1, self::PENGULANGAN_PER_ARAH * self::ARAH_PER_TITIK);

        return [
            'tahap' => $tahap,
            'judul' => $judul,
            'satuan' => self::SATUAN,
            // Judul kedua kolom BERTUKAR mengikuti mode — master menulisnya
            // `Standard Indication` / `Reading UUT` di mode measure dan
            // `UUT Indication` / `Reading Standard` di mode source.
            //
            // Dikirim DUA KALI, dan itu disengaja. Kunci polos `judul_nilai`
            // tetap STRING karena sepuluh alat lain mengisinya string dan
            // aplikasi teknisi membacanya `as String?` — dikirim peta, cast itu
            // melempar `TypeError` dan yang gagal bukan satu kolom melainkan
            // SELURUH lembar (`LembarKerja.fromJson` di luar jangkauan
            // `parseListAman`). Petanya menyusul di kunci `_per_mode`, yang
            // dibaca layar yang sudah mengerti mode.
            //
            // Yang dipakai sebagai nilai polos varian MEASURE, bukan tanda
            // hubung atau teks netral: aplikasi versi lama tetap menggambar
            // lembar yang kebaca, cuma judulnya salah kalau modenya source.
            'judul_nilai' => self::JUDUL_NILAI[TabelKalibratorSuhu::MODE_MEASURE],
            'judul_nilai_per_mode' => self::JUDUL_NILAI,
            'judul_pengulangan' => self::JUDUL_PENGULANGAN[TabelKalibratorSuhu::MODE_MEASURE],
            'judul_pengulangan_per_mode' => self::JUDUL_PENGULANGAN,
            'titik_bisa_diubah' => true,
            'baris' => array_map(
                static fn (float $t): array => [
                    'titik_ukur' => $t,
                    'label' => rtrim(rtrim(number_format($t, 1, ',', '.'), '0'), ',').' °C',
                    'satuan' => self::SATUAN,
                ],
                self::TITIK_SARAN,
            ),
            'kolom' => [
                ['kode' => 'pembacaan', 'label' => self::SATUAN, 'tipe' => 'angka', 'satuan' => self::SATUAN],
            ],
            // Enam pembacaan per titik: 1–3 UP, 4–6 DOWN.
            //
            // `pengulangan` tetap DAFTAR ANGKA, alasannya sama seperti
            // `judul_nilai` di atas: aplikasi menyaringnya `whereType<num>()`,
            // jadi daftar objek lolos tanpa error tapi menghasilkan nol kolom
            // pembacaan — lembar kerja yang terbuka rapi dan tidak bisa diisi.
            'pengulangan' => $nomor,
            // Arah & labelnya menyusul di kunci sendiri, supaya layar tidak
            // menghitung "1–3 UP, 4–6 DOWN" dari indeks. Kalau lab suatu saat
            // membaca empat kali per arah, yang berubah cukup di sini.
            'pengulangan_arah' => array_map(
                static fn (int $i): array => [
                    'ke' => $i,
                    'arah' => $i <= self::PENGULANGAN_PER_ARAH ? 'UP' : 'DOWN',
                    'label' => sprintf(
                        '%s X%d',
                        $i <= self::PENGULANGAN_PER_ARAH ? 'UP' : 'DOWN',
                        (($i - 1) % self::PENGULANGAN_PER_ARAH) + 1,
                    ),
                ],
                $nomor,
            ),
        ];
    }

    /**
     * Cocokin baris STANDARD tercetak ke master `standards` lab (nama/serial).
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
}
