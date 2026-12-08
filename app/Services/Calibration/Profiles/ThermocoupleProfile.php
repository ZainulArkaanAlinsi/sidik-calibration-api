<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\TabelKalibratorSuhu3Alat;
use App\Services\Calibration\ThermocoupleCalculator;
use Carbon\Carbon;

/**
 * Profil **Thermocouple** (alat ke-18) — lampiran akreditasi LK-285-IDN
 * "Suhu dan Kelembapan" no. 5, metode `SIDIK-IK-CAL-0529_Rev.2; ASTM E220-13`.
 *
 * Master: `Master_Olah_Data_Suhu_Thermocouple.xlsm`, sesi **0513-CAL-1124**
 * (order 2411.50.I, PT Pangan Contoh Indonesia, Hanna HI93530 s/n J0037794,
 * 3 Desember 2024, tiga titik 50/100/150 °C).
 *
 * ## Ini BUKAN workbook TIDS yang selama ini ditunggu
 *
 * Kekeliruan ini nyaris terjadi dan pantas dicatat, karena semua tanda
 * permukaannya cocok. Workbook ini memuat PERSIS keempat sheet yang selama ini
 * disebut hilang untuk TIDS — `PERHITUNGAN U95%`, `Variasi axial Dryblok A`,
 * `Variasi axial Dryblok B`, `stdev drywell` — lengkap dengan dryblock Isotech &
 * Techne yang sebelumnya tidak pernah muncul di repo ini. Dan `PERHITUNGAN
 * U95%!D6` menulis dengan huruf besar-kecil yang benar:
 * *"Temperature indikator dengan sensor"*.
 *
 * Yang membantahnya angka, bukan label. Tabel CMC workbook ini
 * (`DATABASE!R5:S7`) berbunyi **0,84 / 1,5 / 3,3 °C** — dan itu baris **no. 5
 * Thermocouple** di lampiran akreditasi, bukan **no. 2 TIDS** yang berbunyi
 * 0,86 / 1,4 / 3,1 °C. Tiga angka, tiga-tiganya beda, dan yang dipakai rumus
 * budget-nya sendiri (`AC34`) tabel yang 0,84.
 *
 * Jadi `D6` itu label basi — workbook ini turunan dari master TIDS dan judul
 * jenis alatnya ikut terbawa waktu disalin. **K2 tetap terbuka**, `TidsProfile`
 * tidak disentuh, dan blokir U95 TIDS tetap berdiri. Sekali lagi: label yang
 * kelihatan meyakinkan kalah oleh tabel yang benar-benar dibaca rumusnya.
 *
 * ## Nomor metode: yang tercetak di master BEDA dari yang diakreditasi
 *
 * `SERTIFIKAT!O13` sesi contoh mencetak `SIDIK-IK-CAL-0502_Rev.3` — itu metode
 * **TITS**. Bukan karena lab memakai metode TITS untuk termokopel, tapi karena
 * dropdown `Metode_Kalibrasi` di workbook Thermocouple berhenti di nomor 24 dan
 * **tidak memuat baris Thermocouple sama sekali**; teknisinya memilih yang
 * paling dekat. Workbook Termometer Gelas — yang daftarnya lebih panjang —
 * memuatnya di nomor 29: `Thermocouple → SIDIK-IK-CAL-0529_Rev.2`, dan itu cocok
 * dengan lampiran akreditasi.
 *
 * Yang dipakai di sini **`SIDIK-IK-CAL-0529_Rev.2`**: lampiran akreditasi
 * dokumen yang mengikat lab, dan nomor metode ikut tercetak di sertifikat yang
 * diaudit. Selisihnya dicatat di `docs/pertanyaan-lab-suhu-3alat.md` supaya lab
 * memutuskan apakah sertifikat 0513-CAL-1124 perlu diperbaiki.
 *
 * ## Titiknya TIDAK tetap
 *
 * Sama seperti TITS: yang menentukan rentang UUT yang datang. [TITIK_SARAN]
 * cuma isian awal layar; yang berlaku angka yang diketik teknisi.
 *
 * ## Yang TIDAK divonis
 *
 * Master tidak punya satu pun kolom batas keberterimaan — [punyaToleransi]
 * `false`, `keputusan` sesi null.
 *
 * @see ThermocoupleCalculator — rantai koreksi & budget, berikut penyimpangan master
 * @see TabelKalibratorSuhu3Alat
 * @see docs/pertanyaan-lab-suhu-3alat.md
 */
class ThermocoupleProfile extends ProfilSuhuPasangan
{
    use BentukSertifikatSuhu;

    /**
     * Nomor formulir lembar kerja, dari kertasnya sendiri.
     *
     * Sempat `null` sampai 11 Sep 2026, dan alasannya benar waktu itu: seluruh
     * WORKBOOK cuma memuat `SIDIK-FM-CAL-2403_Rev. 0` di footer sheet
     * `SERTIFIKAT` — formulir SERTIFIKAT yang dipakai bersama semua alat, bukan
     * lembar kerjanya. Menaruh nomor karangan di dokumen terkendali yang ikut
     * diaudit lebih mahal daripada kolom kosong yang jelas kosong.
     *
     * Yang berubah bukan penilaian itu melainkan BUKTINYA: formulir cetaknya ada
     * di `Project-PT-Sidik/worksheet_alat_calibration/`, dan dokumen itu
     * menyatakan nomornya sendiri di kaki halaman — `SIDIK-FM-CAL-0535`,
     * `Revise : 2` — berikut `Metode : SIDIK-IK-CAL-0529` yang cocok persis
     * dengan [kodeMetode] profil ini dan nomor lingkup `LK-285-IDN`.
     */
    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0535_Rev.2';

    /** Metode dari lampiran akreditasi no. 5 — lihat docblock kelas. */
    public const KODE_METODE = 'SIDIK-IK-CAL-0529_Rev.2';

    /** Nomor metode yang TERCETAK di master, disimpan supaya selisihnya bisa diuji. */
    public const KODE_METODE_TERCETAK_MASTER = 'SIDIK-IK-CAL-0502_Rev.3';

    public const SATUAN = '°C';

    /** Saklar B7-11: `bersambung` (bawaan, pita lampiran) | `celah_master` (`AC34` berlubang di 150-151 dan 400-401 °C). */
    public const PARAMETER_PITA_CMC_CELAH = 'thermocouple.pita_cmc_celah';

    public const NOMOR_LINGKUP = 'LK-285-IDN';

    /**
     * Titik awal layar — tiga titik sesi master, dilebarkan ke enam yang
     * mencakup rentang akreditasi (−20…600 °C).
     *
     * @var list<float>
     */
    public const TITIK_SARAN = [50.0, 100.0, 150.0, 200.0, 400.0, 600.0];

    /**
     * Baris STANDARD `SERTIFIKAT!B41:B42` + `DATABASE!Q14:U17` / `Q20:V23`.
     *
     * `cocok` memuat NAMA lebih dulu, baru serial — lihat
     * [ProfilSuhuPasangan::tautkanStandar] soal seri `23P1005` yang dipakai dua
     * baris master sekaligus.
     */
    public const STANDARD_TERCETAK = [
        ['label' => 'Temperature Calibrator Constant 40T', 'cocok' => ['Temperature Calibrator Constant 40T', '99875850']],
        ['label' => 'Temperature Calibrator Yokogawa CA 150 Handy Cal', 'cocok' => ['Temperature Calibrator Yokogawa CA 150 Handy Cal', '23P1005']],
        ['label' => 'PRT Pt-100', 'cocok' => ['PRT Pt-100', 'PRT PT100', 'SH1/20']],
        ['label' => 'Thermocouple Type K', 'cocok' => ['Thermocouple Type K', 'TC-01,02']],
        ['label' => 'Thermocouple Type N', 'cocok' => ['Thermocouple Type N', 'TCN-06,11']],
    ];

    /**
     * Dua dryblock lab, `PERHITUNGAN U95%!U9:AH10`.
     *
     * Rentangnya dicetak di lembar kerjanya sendiri (`INPUT DATA!R25`):
     * `A: -20 ~150 °C`, `B: 150~600 °C`.
     *
     * ## Angka budget A & B SAMA hari ini, dan itu bukan salah kita
     *
     * Sheet `Variasi axial Dryblok A` di workbook master isinya **identik
     * byte-per-byte** dengan `Variasi axial Dryblok B`, dan dua-duanya menulis
     * kepala yang sama: *Techne TeCal 700xs, SN `DB-B-2`, kapasitas 0~600 °C* —
     * itu dryblock **B**. Jadi di master lab sendiri, data Isotech (blok A)
     * tidak pernah diisi; sheet-nya salinan B.
     *
     * Akibatnya `variasi_aksial` (0,2 °C) dan `variasi_antar_lubang` (0,13 °C)
     * sama buat kedua blok. Kita menyalin master apa adanya — angka kita = angka
     * Excel, dan test oracle-nya menjaga itu — tapi buat sesi yang memakai blok
     * A, kedua komponen itu diukur di blok yang BUKAN blok yang dipakai.
     *
     * Yang perlu hati-hati waktu membaca kode ini: pesan `syaratKurang()`
     * menjanjikan komponen itu "diambil dari tabel dryblock-nya masing-masing".
     * Hari ini janji itu belum bisa ditepati, dan yang menahannya data lab,
     * bukan kode di sini. Begitu lab mengisi sheet A dengan hasil ukur Isotech
     * yang sebenarnya, ekstraksi ulang `tabel-master-suhu-3alat.json` langsung
     * memisahkan keduanya tanpa satu baris pun berubah di berkas ini.
     *
     * Jangan "membetulkan" dengan mengarang angka Isotech: itu mengarang
     * komponen ketidakpastian, dan U95-nya berhenti bisa diadu ke Excel lab.
     *
     * @see docs/permintaan-user-7.md — butir terbuka buat lab
     */
    public const DRYBLOCK = [
        ['nilai' => 'A', 'label' => 'A — Isotech Fast Cal Low (−20…150 °C)', 'min' => -20.0, 'maks' => 150.0],
        ['nilai' => 'B', 'label' => 'B — Techne Tecal 700xs (150…600 °C)', 'min' => 150.0, 'maks' => 600.0],
    ];

    /**
     * Tipe termokopel ALAT PELANGGAN — `INPUT DATA!E4` (`Sensor Type (UUT)`).
     *
     * ## Beda dari [TabelKalibratorSuhu3Alat::TIPE_SENSOR_STANDAR], dan bedanya penting
     *
     * Yang itu sensor ACUAN milik lab: tiga tipe, punya nomor seri dan
     * ketertelusuran, dan dia yang memilih tabel koreksi plus dua komponen
     * budget. Yang ini tipe termokopel alat yang SEDANG DIKALIBRASI — punya
     * pelanggan, dan lab tidak memilikinya.
     *
     * Kertas kerja `SIDIK-FM-CAL-0535_Rev.2` menaruhnya di blok *Identitas Alat
     * dan Data Customer*, bukan di *Pengerjaan* — jadi di sini pun ikut ke
     * bagian identitas.
     *
     * ## Kenapa ini TIDAK menyentuh satu angka pun
     *
     * Diadu ke masternya: `SERTIFIKAT` mencetak identitas UUT (`Model/Type`,
     * `Serial Number`, tanggal, metode) TANPA tipe sensornya, dan tabel standar
     * di bawahnya mencetak sensor ACUAN (`Thermocouple Type K / -/Type K /
     * TC-01,02 / LK-064-IDN`) — bukan yang ini. Budget-nya pun nol menyentuh:
     * kesembilan komponennya soal kalibrator, probe acuan, dryblock, AC pick-up,
     * dan daya baca.
     *
     * Jadi kolom ini CATATAN KERJA, dan disimpan sebagai `spesifikasi_alat`
     * seperti rentang/kapasitas/resolusi — bukan kolom sesi, karena dia sifat
     * alat pelanggan, bukan keputusan pengerjaan.
     *
     * ## Daftarnya ikut KERTAS, bukan combobox Excel
     *
     * Excel (`DATABASE!Q20:Q27`) memuat delapan: N, K, PT100, B, T, R, S, J.
     * Kertas Rev.2 memuat sepuluh — kedelapan itu plus **E** dan **Others …**.
     * Yang dipakai daftar kertas: dia superset, dan dia yang dipegang teknisi
     * waktu mengisi. Kalau dipakai daftar Excel, termokopel Type E yang datang
     * ke lab tidak punya tempat sama sekali — dan yang hilang catatan alat apa
     * yang sebenarnya dikalibrasi.
     */
    public const TIPE_UUT_LAINNYA = 'Lainnya';

    public const TIPE_THERMOCOUPLE_UUT = [
        'Type K', 'Type N', 'Type S', 'Type J', 'Type B',
        'Type E', 'Type T', 'Type R', 'RTD/PT100', self::TIPE_UUT_LAINNYA,
    ];

    /** Kotak tulis yang cuma muncul waktu [TIPE_UUT_LAINNYA] dipilih. */
    public const TAMPIL_KALAU_TIPE_UUT_LAIN = [
        'kode' => 'spesifikasi_alat.tipe_thermocouple',
        'nilai' => [self::TIPE_UUT_LAINNYA],
    ];

    /**
     * Detik baca tiap pengulangan sisi STANDAR & sisi UUT.
     *
     * Detiknya bukan hiasan: standar dan UUT dibaca BERGANTIAN dalam satu
     * sapuan 90 detik, dan urutan itu yang bikin dua deret bisa dipasangkan
     * per titik. Tercetak begini di master (`INPUT DATA!D33:K33` & `D50:K50`).
     *
     * Sejak 9 Okt 2026 BUKAN lagi label kolom di layar: kertas
     * `SIDIK-FM-CAL-0535_Rev.2` & `0537_Rev.2` menulis `X1`…`X5` di kepala
     * kolom kedua tabel, dan layar ikut kertas. Urutan bacanya tetap dijelaskan
     * di `catatan_pengisian`.
     */
    public const LABEL_STANDAR = ['0″', '20″', '40″', '60″', '80″'];

    public const LABEL_UUT = ['10″', '30″', '50″', '70″', '90″'];

    private ?ThermocoupleCalculator $kalkulator = null;

    public function __construct(private readonly TabelKalibratorSuhu3Alat $tabel = new TabelKalibratorSuhu3Alat) {}

    public function kode(): string
    {
        return 'thermocouple';
    }

    /**
     * Ejaan PERSIS lampiran akreditasi no. 5 — satu kata, tanpa embel-embel.
     *
     * Kunci pencocokan ke `equipments.nama_alat_kemampuan` DAN ke
     * `calibration_capabilities.nama_alat`; beda satu huruf berarti alatnya
     * jatuh ke profil default (pH) tanpa error apa pun.
     */
    public function namaAlatKemampuan(): string
    {
        return 'Thermocouple';
    }

    /**
     * Ejaan yang dipakai pelanggan & master.
     *
     * `Thermocouple Thermometer` itu nama alat di sesi master (`INPUT DATA!E10`).
     * `Termokopel` ejaan Indonesia yang dipakai teknisi.
     *
     * Kunci pendek seperti "TC" SENGAJA tidak didaftarkan: pencocokan menerima
     * kunci yang nempel di TENGAH nama, dan dua huruf akan menyeret alat lain
     * yang kebetulan memuatnya ke lembar termokopel.
     *
     * @return list<string>
     */
    public function aliasNama(): array
    {
        return ['Thermocouple Thermometer', 'Termokopel'];
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_THERMOCOUPLE;
    }

    public function besaran(): string
    {
        return 'suhu';
    }

    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        return self::SATUAN;
    }

    /** Kolom hasil sertifikat SATU desimal (`SERTIFIKAT!E20:L22` format `0.0`). */
    public function desimalSertifikat(): ?int
    {
        return 1;
    }

    /** `U95` DUA desimal (`SERTIFIKAT!L34` format `0.00`). */
    public function desimalU95(): ?int
    {
        return 2;
    }

    /**
     * Bentuk lembar SERTIFIKAT master `175` (K-50-15): judul `Standard Reading
     * (oC)` tanpa baris satuan (`E19:L19`), label `Uncertainty  95%  ±`
     * (`E34`), Standard used tanpa titik dua (`B40:Q40`), `Issuance Date`
     * tanpa titik dua (`B47`). `End of Certificate` ADA: grup garis-teks-garis `H57:N59` di
     * dalam print area (`175` objek.json "Group 10"; bukan sel teks) — dicetak lewat
     * `AkhirSertifikatMaster` (G0-a). Docblock lama "tidak ada" salah (PDF master memuatnya).
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        return self::tataLetakSuhuMaster(parent::tataLetakSertifikat($sesi));
    }

    /**
     * `A`/`B` → nama dryblock-nya, dibaca dari daftar yang sama dengan yang
     * dikirim ke dropdown teknisi.
     *
     * Dinormalkan `strtoupper` supaya sepakat dengan [hitungPerGrup] dan
     * [peringatanSesi], yang dua-duanya juga menaikkan huruf sebelum
     * mencocokkan. Kalau di sini nggak ikut, sesi lama yang menyimpan `a`
     * kecil bakal dihitung budget-nya dengan benar tapi tampil tanpa nama di
     * layar admin — beda perilaku yang lahir dari satu pemanggilan yang
     * kelewat.
     */
    public function labelAlatBantu(?string $kode): ?string
    {
        $blok = collect(self::DRYBLOCK)
            ->firstWhere('nilai', strtoupper((string) $kode));

        return $blok['label'] ?? null;
    }

    /**
     * Hitung seluruh sesi sekaligus — budget-nya satu untuk semua titik.
     *
     * Tipe sensor standar, dryblock, dan merk kalibrator dibaca dari SESI &
     * `standards`, bukan dari master alat: satu termokopel bisa datang lagi
     * dikalibrasi di dryblock lain, dan tiap kombinasi punya tabel koreksinya
     * sendiri.
     *
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>, standard: Standard|null, konteks?: array<string, mixed>}>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        $titik = array_values($titik);
        $konteks = $titik[0]['konteks'] ?? [];
        $standar = $titik[0]['standard'] ?? null;

        $tipeSensor = $this->normalkanTipeSensor($konteks['tipe_sensor'] ?? null);
        $dryblock = strtoupper((string) ($konteks['alat_bantu'] ?? ''));
        $merk = $this->merkKalibrator($standar);

        $kurang = $this->syaratKurang($tipeSensor, $dryblock, $merk, $standar, $equipment);

        if ($kurang !== null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(
                    static fn (array $t): array => ['titik_ke' => (int) $t['titik_ke'], 'alasan' => $kurang],
                    $titik,
                ),
            ];
        }

        $kemampuan = $this->kemampuanUntukTitik($equipment, $titik);

        if ($kemampuan === null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(
                    fn (array $t): array => [
                        'titik_ke' => (int) $t['titik_ke'],
                        'alasan' => sprintf(
                            'Lab belum punya baris CMC Thermocouple yang mencakup titik %s °C — lampiran '
                            .'akreditasi cuma memuat −20…600 °C dalam tiga pita. Sesinya boleh disimpan, tapi '
                            .'U95-nya nggak bisa diterbitkan.',
                            $this->angka((float) $t['titik_ukur']),
                        ),
                    ],
                    $titik,
                ),
            ];
        }

        $masukan = array_map(
            static fn (array $t): array => [
                'titik_ke' => (int) $t['titik_ke'],
                'titik_ukur' => (float) $t['titik_ukur'],
                'standar' => $t['konteks']['standar'] ?? [],
                'uut' => $t['konteks']['uut'] ?? [],
                'no_probe' => (int) ($t['konteks']['no_probe'] ?? 0),
            ],
            $titik,
        );

        $hasil = ($this->kalkulator ??= new ThermocoupleCalculator($this->tabel))->hitungSesi($masukan, [
            'merk_kalibrator' => $merk,
            'tipe_sensor' => $tipeSensor,
            'dryblock' => $dryblock,
            'resolusi' => (float) $equipment->resolusi,
            'cmc' => $this->cmcUntukSesi($kemampuan, $titik),
        ]);

        $hitungan = $this->barisHitungan($hasil, $standar, $kemampuan);

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $hasil['belum_dihitung']];
    }

    /**
     * Peringatan sebelum sertifikat terbit — tiga hal yang kalau lolos tidak
     * memunculkan error di mana pun.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $peringatan = [];
        $tipeSensor = $this->normalkanTipeSensor($this->atributSesi($sesi, 'tipe_sensor'));
        $dryblock = strtoupper((string) ($this->atributSesi($sesi, 'alat_bantu') ?? ''));

        if ($tipeSensor === null) {
            $peringatan[] = [
                'kode' => 'thermocouple_tipe_sensor_kosong',
                'pesan' => 'Tipe sensor STANDAR belum dipilih. Koreksi kalibrator, ketidakpastiannya, dan '
                    .'drift-nya beda per tipe — tanpa itu sesinya nggak kehitung sama sekali.',
            ];
        }

        if ($dryblock === '') {
            $peringatan[] = [
                'kode' => 'thermocouple_dryblock_kosong',
                'pesan' => 'Dryblock yang dipakai belum dipilih. Dua komponen budget (variasi aksial & antar '
                    .'lubang) diambil dari tabel dryblock-nya masing-masing.',
            ];
        }

        // Set point di luar rentang fisik dryblock yang dicentang. Bukan error —
        // angkanya tetap keluar — tapi variasi aksialnya diukur di rentang lain.
        $blok = collect(self::DRYBLOCK)->firstWhere('nilai', $dryblock);

        if ($blok !== null) {
            // Relasi dibaca sebagai PROPERTI (`->rawMeasurements`), bukan
            // dipanggil sebagai method (`->rawMeasurements()`), dan bedanya
            // bukan gaya. `HasOneOrMany::getResults()` memulangkan koleksi
            // kosong tanpa nembak database kalau kunci induknya null; method-nya
            // memulangkan query builder yang melewati penjaga itu, lalu jalan
            // dengan `where calibration_session_id is null`. Sesi yang belum
            // tersimpan — persis yang dipakai `PeringatanProfilBentukTest` —
            // bikin peringatan ini meledak, bukan pulang kosong.
            $diLuar = $sesi->rawMeasurements
                ->where('peran_sensor', 'uut')
                ->pluck('titik_ukur')
                ->map(static fn ($v): float => (float) $v)
                ->unique()
                ->filter(static fn (float $t): bool => $t < $blok['min'] || $t > $blok['maks'])
                ->values();

            if ($diLuar->isNotEmpty()) {
                $peringatan[] = [
                    'kode' => 'thermocouple_titik_di_luar_dryblock',
                    'pesan' => sprintf(
                        'Titik %s °C di luar rentang dryblock %s (%s…%s °C) yang dicentang. Angkanya tetap '
                        .'keluar, tapi variasi aksial & antar-lubang yang dipakai diukur di rentang lain.',
                        $diLuar->implode(', '),
                        $dryblock,
                        $this->angka($blok['min']),
                        $this->angka($blok['maks']),
                    ),
                ];
            }
        }

        return $peringatan;
    }

    /**
     * Kalibrator yang menempel ke tiap baris tabel sebagai NILAI AWAL.
     *
     * Yang dipasang Yokogawa, bukan Constant, dan itu bukan urutan abjad: sesi
     * master memakainya, dan sertifikat Constant 40T sudah lewat masa berlaku
     * (28 Agustus 2025). Kalau lab memakai Constant, teknisi mengganti
     * pilihannya — dan profil ini membaca merk dari standar yang benar-benar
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
     * @return list<array{label: string, cocok: list<string>}>
     */
    protected function standardTercetak(): array
    {
        return self::STANDARD_TERCETAK;
    }

    /**
     * @return array<string, mixed>
     */
    protected function bentukLengkap(?Equipment $equipment): array
    {
        $alat = TabelKalibratorSuhu3Alat::ALAT_THERMOCOUPLE;

        return [
            'kode_dokumen' => self::KODE_DOKUMEN,
            'kode_metode' => self::KODE_METODE,
            'judul' => 'Calibration Worksheet - Thermocouple',
            'jumlah_pengulangan' => self::PENGULANGAN,
            'larutan_standar' => self::TITIK_SARAN,
            'satuan' => self::SATUAN,
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Kolom yang belum bisa diisi di lapangan boleh dikosongin — lembar kerja '
                .'tetap bisa dikirim. Khusus alat ini: TIPE SENSOR STANDAR, DRYBLOCK, dan NO. TERMOKOPEL tiap '
                .'baris wajib diisi. Ketiganya nentuin ANGKA, bukan catatan — tabel koreksi & dua komponen '
                .'budget diambil dari situ. Sensor standar dipilih di blok Standard Used; DRYBLOCK (blok '
                .'"Di luar kertas") dan NO. TERMOKOPEL tidak tercetak di kertas. Tiap titik dibaca DUA deret '
                .'bergantian: standar X1–X5 (detik ke-0, '
                .'20, 40, 60, 80) dan UUT X1–X5 (detik ke-10, 30, 50, 70, 90).',
            // Urutan & tulisan ikut `SIDIK-FM-CAL-0535_Rev.2` (revisi tampilan
            // 9 Okt 2026), kecuali dua hal yang ditahan kerangka bersama:
            // blok Standard Used tetap SEBELUM tabel (di kertas di bawahnya),
            // dan isian di luar kertas dikumpulkan sebelum tanda tangan.
            //
            // Tabelnya SENGAJA tanpa `tampilan: kartu_per_set_point`: kartu di
            // HP melewati kolom `no_probe`, dan nomor termokopel itu yang
            // memilih kolom tabel koreksi. Delapan baris kosong kertas juga
            // belum diikuti — titik saran di bawah bernilai, dan menambah dua
            // baris menggeser kunci sel OCR.
            'bagian' => [
                ...$this->bagianUmumAtas(
                    [
                        $this->field('spesifikasi_alat.rentang_ukur', 'Rentang Ukur', 'teks', satuan: self::SATUAN),
                        $this->field('spesifikasi_alat.kapasitas', 'Kapasitas Alat', 'angka', satuan: self::SATUAN),
                        $this->field('spesifikasi_alat.resolusi', 'Resolusi Alat', 'angka', satuan: self::SATUAN),
                    ],
                    [
                        // Tipe termokopel ALAT PELANGGAN — kolom kanan kertas,
                        // bukan sensor acuan lab (`tipe_sensor` di bawah).
                        $this->field(
                            'spesifikasi_alat.tipe_thermocouple',
                            'Tipe Thermocouple',
                            'pilihan',
                            pilihan: array_map(
                                static fn (string $t): array => ['nilai' => $t, 'label' => $t],
                                self::TIPE_THERMOCOUPLE_UUT,
                            ),
                        ),
                        $this->field(
                            'spesifikasi_alat.tipe_thermocouple_lain',
                            'Tipe Thermocouple — Others',
                            'teks',
                            tampilKalau: self::TAMPIL_KALAU_TIPE_UUT_LAIN,
                        ),
                    ],
                    ['Nama Cust.', 'Alamat Cust.'],
                    [
                        // Sensor ACUAN lab — di kertas dicentang di blok Standard
                        // Used (PRT PT100 / TC Type-N / TC Type-K), jadi kotaknya
                        // di blok itu, sama seperti TIDS & Enclosure. Kodenya
                        // tetap `tipe_sensor` (dulu di PENGERJAAN): dia memilih
                        // tabel koreksi & dua komponen budget.
                        $this->field('tipe_sensor', 'Standar Sensor', 'pilihan', pilihan: array_map(
                            static fn (string $t): array => ['nilai' => $t, 'label' => $t],
                            TabelKalibratorSuhu3Alat::TIPE_SENSOR_STANDAR,
                        )),
                    ],
                ),
                [
                    'kode' => 'hasil',
                    'halaman' => 1,
                    'judul' => 'Data Kalibrasi',
                    'field' => [],
                    'tabel' => [
                        [
                            ...$this->tabelPembacaan(
                                'standar',
                                'Pembacaan Standard',
                                self::TITIK_SARAN,
                                self::SATUAN,
                                'Data Kalibrasi/Ulangan (°C)',
                                judulNilai: 'Setpoint',
                            ),
                            // Kolom tambahan yang cuma alat ini punya: tiap baris
                            // standar menyebut PROBE mana yang dicelup. Tersimpan
                            // ke `raw_measurements.sensor_ke`. Tidak tercetak di
                            // kertas — penandanya dibaca layar, kodenya tetap.
                            'kolom_baris' => [
                                $this->field(
                                    'no_probe',
                                    'No. Termokopel',
                                    'pilihan',
                                    pilihan: $this->pilihanProbe($alat),
                                    ekstra: ['di_luar_kertas' => true],
                                ),
                            ],
                            'catatan' => 'Type N mulai dari nomor 3; PRT PT100 (RTD) selalu nomor 17.',
                        ],
                        $this->tabelPembacaan(
                            'uut',
                            'Pembacaan Alat yang Dikalibrasi',
                            self::TITIK_SARAN,
                            self::SATUAN,
                            'Data Kalibrasi/Ulangan (°C)',
                            judulNilai: 'Setpoint',
                        ),
                    ],
                ],
                $this->bagianDiLuarKertas([
                    $this->field('alat_bantu', 'Dry Block Used', 'pilihan', pilihan: array_map(
                        static fn (array $d): array => ['nilai' => $d['nilai'], 'label' => $d['label']],
                        self::DRYBLOCK,
                    )),
                ]),
                $this->bagianPenutup(),
            ],
        ];
    }

    /**
     * Pilihan No. Termokopel untuk seluruh tipe sensor sekaligus, ber-`grup`
     * supaya layar bisa menyaringnya begitu tipe sensor dipilih.
     *
     * @return list<array<string, string>>
     */
    private function pilihanProbe(string $alat): array
    {
        $pilihan = [];

        foreach (TabelKalibratorSuhu3Alat::TIPE_SENSOR_STANDAR as $tipe) {
            foreach ($this->tabel->nomorProbeTersedia($alat, $tipe) as $nomor) {
                $pilihan[] = [
                    'nilai' => (string) $nomor,
                    'label' => sprintf('%d — %s', $nomor, $this->tabel->probe($alat, $tipe, $nomor) ?? '?'),
                    'grup' => $tipe,
                ];
            }
        }

        return $pilihan;
    }

    /**
     * Baris `uncertainty_calculations` tiap titik.
     *
     * Semua titik membawa `uc`/`v_eff`/`k`/`U95` yang SAMA — itu memang yang
     * dicetak sertifikatnya (satu baris `Uncertainty 95% ±` di bawah tabel).
     *
     * @param  array<string, mixed>  $hasil
     * @return list<array<string, mixed>>
     */
    private function barisHitungan(array $hasil, ?Standard $standar, CalibrationCapability $kemampuan): array
    {
        // RSS komponen Type B saja — aturannya identik dengan
        // `GumCalculator::hitungDariBudget()` supaya dua jalur ini tidak berbeda
        // arti untuk kolom yang sama.
        $typeB = sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter(
                $hasil['budget'],
                static fn (array $k): bool => $k['disertakan'] && $k['distribusi'] !== 't-student',
            ),
        )));

        $sekarang = Carbon::now();
        $audit = $this->jejakAudit($hasil, $kemampuan);

        // Sumbangan Type A yang BENAR-BENAR dipakai budget sesi ini — satu
        // angka untuk seluruh sesi, sama seperti `uc`/`k`/`U95` di bawah,
        // karena budget Thermocouple memang satu untuk semua titik.
        $typeA = (float) (collect($hasil['budget'])->firstWhere('sumber', 'pengulangan')['u'] ?? 0.0);

        return array_map(static fn (array $t): array => [
            'standard_id' => $standar?->id,
            'titik_ke' => $t['titik_ke'],
            // `titik_ukur` menyimpan nilai STANDAR TERKOREKSI, bukan set point.
            // Itu kolom yang dicetak sertifikat sebagai `Standard Reading`
            // (`CertificateSnapshotBuilder`: `standard_value = titik_ukur`), dan
            // aturannya sama untuk TITS & Enclosure. Set point mentahnya tetap
            // hidup di `raw_measurements.titik_ukur`.
            'titik_ukur' => $t['standar_terkoreksi'],
            'rata_rata' => $t['uut_terkoreksi'],
            'error' => $t['uut_terkoreksi'] - $t['standar_terkoreksi'],
            // `SERTIFIKAT!L20 = E20-J20` — standar dikurangi UUT.
            'koreksi' => $t['koreksi'],
            'standar_deviasi' => $t['standar_deviasi_uut'],
            'jumlah_pengulangan' => count($t['pembacaan_uut']),
            // Sumbangan keterulangan yang dipakai budget (satu untuk seluruh
            // sesi). Dulu selalu NOL karena budget master sembilan komponen
            // tidak memuat Type A sama sekali; sejak jawaban lab §17.5
            // komponennya disertakan — lihat catatan audit `type_a_masuk_budget`.
            'type_a' => $typeA,
            'type_b_components' => [
                ...$audit,
                [
                    'sumber' => 'probe_dipakai',
                    'keterangan' => sprintf(
                        'Probe standar titik ini %s (No. %d) — koreksi probe %s °C, koreksi meter %s °C, '
                        .'index tabel %s °C.',
                        $t['probe'],
                        $t['no_probe'],
                        rtrim(rtrim(number_format($t['koreksi_probe_standar'], 8, '.', ''), '0'), '.'),
                        rtrim(rtrim(number_format($t['koreksi_meter_standar'], 8, '.', ''), '0'), '.'),
                        rtrim(rtrim(number_format($t['index_standar'], 2, '.', ''), '0'), '.'),
                    ),
                    'distribusi' => '-',
                    'nilai' => $t['koreksi_probe_standar'],
                ],
            ],
            'type_b' => $typeB,
            'ketidakpastian_gabungan' => $hasil['ketidakpastian_gabungan'],
            'faktor_cakupan_k' => $hasil['faktor_cakupan_k'],
            'derajat_kebebasan_efektif' => $hasil['derajat_kebebasan_efektif'],
            'ketidakpastian_diperluas' => $hasil['u95_sertifikat'],
            // Nggak divonis — master nggak punya kolom batas keberterimaan.
            'toleransi' => null,
            'keputusan' => null,
            'calculated_at' => $sekarang,
        ], $hasil['titik']);
    }

    /**
     * Baris `type_b_components`: komponen budget + tiap penyimpangan master
     * yang ditiru, berikut konteks sesinya.
     *
     * @param  array<string, mixed>  $hasil
     * @return list<array<string, mixed>>
     */
    private function jejakAudit(array $hasil, CalibrationCapability $kemampuan): array
    {
        $audit = array_map(
            static fn (array $k): array => [
                'sumber' => $k['sumber'],
                'keterangan' => $k['keterangan'],
                'distribusi' => $k['distribusi'],
                'nilai' => $k['u'],
                'ci' => $k['ci'],
                'vi' => $k['vi'],
                'disertakan' => $k['disertakan'],
            ],
            $hasil['budget'],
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
                'STDEV terbesar %s °C dari %d titik (nggak masuk budget). CMC %s °C, U95 dilaporkan dari %s.',
                rtrim(rtrim(number_format($hasil['standar_deviasi_maks'], 8, '.', ''), '0'), '.'),
                count($hasil['titik']),
                rtrim(rtrim(number_format($hasil['cmc'], 8, '.', ''), '0'), '.'),
                $hasil['sumber_u95'] === 'cmc' ? 'lantai CMC' : 'hitungan budget',
            ),
            'distribusi' => '-',
            'nilai' => $hasil['ketidakpastian_diperluas'],
            'cmc' => $hasil['cmc'],
            'cmc_id' => $kemampuan->id,
            'index_maks' => $hasil['index_maks'],
            'sumber_u95' => $hasil['sumber_u95'],
            'ketidakpastian_diperluas_hitung' => $hasil['ketidakpastian_diperluas'],
        ];

        return $audit;
    }

    /**
     * Tiga hal yang tanpanya hitungan BUKAN sekadar kurang teliti — dia
     * mengarang.
     */
    private function syaratKurang(?string $tipeSensor, string $dryblock, ?string $merk, ?Standard $standar, Equipment $alat): ?string
    {
        if ($standar === null) {
            return 'Sesi ini belum menunjuk kalibrator mana pun. Koreksi & U95-nya diambil dari sertifikat '
                .'kalibrator, jadi tanpa itu nggak ada yang bisa dihitung.';
        }

        if ($merk === null) {
            return sprintf(
                'Kalibrator "%s" nggak punya tabel koreksi Thermocouple — yang punya cuma %s. Cek kolom '
                .'`merk` baris standar itu di master.',
                $standar->nama,
                implode(' & ', array_map(
                    static fn (string $m): string => TabelKalibratorSuhu3Alat::MERK_TERCETAK[$m] ?? $m,
                    TabelKalibratorSuhu3Alat::MERK,
                )),
            );
        }

        if ($tipeSensor === null) {
            return 'Tipe sensor STANDAR belum dipilih (RTD / Type K / Type N). Koreksi kalibrator, U95-nya, '
                .'dan drift-nya beda per tipe.';
        }

        if ($dryblock === '' || $this->tabel->dryblock($dryblock) === null) {
            return 'Dryblock yang dipakai belum dipilih (A atau B). Variasi aksial & antar-lubang di budget '
                .'diambil dari tabel dryblock-nya masing-masing.';
        }

        if (! is_numeric($alat->resolusi) || (float) $alat->resolusi <= 0.0) {
            return 'Resolusi indikator alat ini belum diisi di master alat. Komponen daya baca budget lahir '
                .'dari situ, jadi tanpa dia budget-nya nggak lengkap.';
        }

        return null;
    }

    /**
     * Baris CMC yang mencakup SELURUH titik sesi.
     *
     * Master memilih pita lewat `IF(AND(U18>=-20,U18<=150),…)` yang punya LUBANG
     * di 150…151 dan 400…401 °C — set point 150,5 tidak mendapat CMC sama sekali
     * dan `AC34` memulangkan teks "cek kapasitas" yang lalu ikut `MAX()`. Yang
     * dipakai di sini pita lampiran akreditasi lewat `calibration_capabilities`,
     * yang bersambung tanpa lubang.
     *
     * @param  list<array<string, mixed>>  $titik
     */
    private function kemampuanUntukTitik(Equipment $alat, array $titik): ?CalibrationCapability
    {
        $maks = max(array_map(static fn (array $t): float => (float) $t['titik_ukur'], $titik));

        return CalibrationCapability::query()
            ->where('nama_alat', $this->namaAlatKemampuan())
            ->where('range_min', '<=', $maks)
            ->where('range_max', '>=', $maks)
            ->when(
                $alat->organization_id !== null,
                fn ($q) => $q->milikOrganisasi($alat->organization_id),
            )
            // Pita yang bertumpuk di batasnya (150 °C ada di pita −20…150 DAN
            // 150…400) dimenangkan pita BAWAH — mengikuti rantai `IF` master,
            // `IF(AND(U18>=-20,U18<=150), S5, IF(AND(U18>151,…)))`, yang
            // menyerahkan batas atas ke pita di bawahnya. Sesi contoh berhenti
            // tepat di 150 °C dan sertifikatnya terbit dengan CMC 0,84 — bukan
            // 1,5. Menaruh pita atas duluan di sini akan menaikkan U95
            // sertifikat itu tanpa satu pun angka lain berubah.
            ->orderBy('range_max')
            ->first();
    }

    /**
     * CMC lantai sesi. Saklar B7-11 `thermocouple.pita_cmc_celah`: `celah_master` = rumus master `AC34` yang berlubang
     * di 150 < U18 <= 151 dan 400 < U18 <= 401 °C (teks "cek kapasitas", diabaikan `MAX`) = tanpa lantai CMC (0).
     * Bawaan `bersambung` = pita lampiran akreditasi tanpa lubang.
     *
     * @param  list<array<string, mixed>>  $titik
     */
    private function cmcUntukSesi(CalibrationCapability $kemampuan, array $titik): float
    {
        $maks = max(array_map(static fn (array $t): float => (float) $t['titik_ukur'], $titik));
        $diCelah = ($maks > 150.0 && $maks <= 151.0) || ($maks > 400.0 && $maks <= 401.0);

        if ($diCelah && app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_PITA_CMC_CELAH) === 'celah_master') {
            return 0.0;
        }

        return (float) $kemampuan->ketidakpastian_terbaik;
    }

    private function merkKalibrator(?Standard $standar): ?string
    {
        $merk = strtolower(trim((string) $standar?->merk));

        return in_array($merk, TabelKalibratorSuhu3Alat::MERK, true) ? $merk : null;
    }

    /**
     * Baris sensor acuan Standard Used (`SERTIFIKAT!B42` = `INPUT DATA!X13`,
     * `VLOOKUP … Standar_Sensor`): sensor yang dipilih sesi (`tipe_sensor`
     * RTD / Type K / Type N), B1 / R2.
     */
    protected function tipeSensorStandarTercetak(CalibrationSession $sesi): ?string
    {
        return $this->normalkanTipeSensor($this->atributSesi($sesi, 'tipe_sensor'));
    }

    /**
     * Terima ejaan master (`PRT PT100`, `Thermocouple Type K`) maupun ejaan repo
     * (`RTD`, `Type K`) — dua-duanya beredar di kertas lab yang sama.
     */
    private function normalkanTipeSensor(mixed $tipe): ?string
    {
        if (! is_string($tipe) || trim($tipe) === '') {
            return null;
        }

        $rapi = trim(preg_replace('/\s+/', ' ', $tipe) ?? '');
        $rapi = str_ireplace(['PRT PT100', 'PT100', 'Thermocouple '], ['RTD', 'RTD', ''], $rapi);

        foreach (TabelKalibratorSuhu3Alat::TIPE_SENSOR_STANDAR as $sah) {
            if (strcasecmp($sah, $rapi) === 0) {
                return $sah;
            }
        }

        return null;
    }

    private function angka(float $nilai): string
    {
        return rtrim(rtrim(number_format($nilai, 2, ',', '.'), '0'), ',');
    }
}
