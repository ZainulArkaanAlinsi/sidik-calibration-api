<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\TabelStandarTurbidimeter;

/**
 * Profil Turbidimeter (alat ke-2). Metode `SIDIK-IK-CAL-0523`, form
 * `SIDIK-FM-CAL-0530_Rev.2` (DATABASE row).
 *
 * TITIK = 3 (1 / 100 / 1000 NTU) — bukan 5. Form PDF-nya nyetak 5 kolom
 * (0,04/15/100/750/2000), TAPI master data lab (sheet DATABASE workbook) cuma
 * punya 3 standar turbidity yang beneran dimiliki (Supelco/Merck LRAD7304/
 * 7305/7089), dengan U95 sertifikat 0,04/3/21 & CMC 0,041/3,1/22. Sertifikat
 * trial 0189-CAL-624 juga pakai 3 titik itu. Jadi yang punya ANGKA ASLI cuma
 * 1/100/1000; 15 & 750 NTU belum ada standarnya. Kalau lab nambah standar itu +
 * sertifikatnya, tinggal tambah baris di sini + seeder.
 *
 * Beda inti dari pH, dan tiap beda HIDUP DI FILE INI doang:
 *  - Titik 1 / 100 / 1000 NTU (pH: 4 / 7 / 10), resolusi beda per titik
 *    (0,01 / 0,1 / 1 — INPUT DATA E17/F17/G17).
 *  - Nilai standar = NOMINAL apa adanya (turbidity nggak punya kurva suhu),
 *    jadi nggak perlu `koefisien_suhu`.
 *  - Budget ketidakpastian **4 komponen** (pH: 5) — nggak ada "pengaruh
 *    perbedaan suhu". Komponen suhunya rect (÷√3), ci = (UTemperature/400)·titik.
 *
 * Engine budget dicocokin ke sheet `PERHITUNGAN U95%` (titik 1000 → uc =
 * 10.508511455997626, sel AB44) di `TurbidimeterBudgetTest`.
 */
class TurbidimeterProfile extends CalibrationProfile
{
    /**
     * Nomor Instruksi Kerja alat ini — `DATABASE` baris 23, yang di lembar master dieja *Turbidy
     * Meter*. Nama alat `Turbidimeter` tidak memuat ejaan itu, jadi cadangan
     * pencocokan nama meleset dan yang terbit `SIDIK-IK-CAL-0523` TANPA
     * revisinya.
     *
     * Dicetak di kolom `Calibration Method` sertifikat lewat
     * [CalibrationProfile::kodeMetode]. Dinyatakan di sini, BUKAN dicocokkan
     * dari nama alat: cadangan pencocokan nama mencari "jenis pengukuran" di
     * dalam nama alat, dan meleset begitu pelanggan menamai alatnya di luar
     * kosakata master — yang terbit kolom kosong atau nomor tanpa revisi, di
     * dokumen terakreditasi.
     */
    public const KODE_METODE = 'SIDIK-IK-CAL-0523_Rev.1';

    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0530_Rev.2';

    public const JUMLAH_PENGULANGAN = 5;

    /** Parameter keputusan metode butir TM turbidimeter#29 — lihat [tandaNolDicetakUntukSesi]. */
    public const PARAMETER_TANDA_MINUS_NOL = 'turbidimeter.tanda_minus_nol';

    /** Saklar P-25: `terbesar` (bawaan) | `diketik` (master). */
    public const PARAMETER_RESOLUSI_TITIK = 'turbidimeter.resolusi_titik';

    /** Saklar P-23: `isian_awal_akhir` (bawaan) | `akhir_dua_kali` (master). */
    public const PARAMETER_RH_AWAL = 'turbidimeter.rh_awal';

    /**
     * Tiga titik standar turbidity yang lab BENERAN punya (DATABASE S13/S14/S15),
     * dengan resolusi per titik (INPUT DATA E17/F17/G17). `desimal` dikirim ke
     * mobile biar angkanya dipad tanpa buang nol belakang (999 tetap "999",
     * 4.60 tetap "4.60").
     *
     * @var list<array{nilai: float, resolusi: float, desimal: int}>
     */
    public const TITIK = [
        ['nilai' => 1.0, 'resolusi' => 0.01, 'desimal' => 2],
        ['nilai' => 100.0, 'resolusi' => 0.1, 'desimal' => 1],
        ['nilai' => 1000.0, 'resolusi' => 1.0, 'desimal' => 0],
    ];

    public const SATUAN = 'NTU';

    /**
     * Baris tabel STANDARD: 3 larutan turbidity yang dimiliki lab + RTD Sensor +
     * Victor 14+ (RTD & Victor sama kayak lembar pH). Dicocokin ke master
     * `standards` lewat nama/serial.
     *
     * @var list<array{label: string, cocok: list<string>}>
     */
    public const STANDARD_TERCETAK = [
        ['label' => 'Turbidity Standard 1 NTU', 'cocok' => ['Turbidity Standard 1 NTU']],
        ['label' => 'Turbidity Standard 100 NTU', 'cocok' => ['Turbidity Standard 100 NTU']],
        ['label' => 'Turbidity Standard 1000 NTU', 'cocok' => ['Turbidity Standard 1000 NTU']],
        ['label' => 'RTD Sensor/SH1/20', 'cocok' => ['Termometer & Sensor Std.', 'SH1/20', '23P1005']],
        ['label' => 'Victor 14+/992613877', 'cocok' => ['Victor 14+', '992613877']],
    ];

    /**
     * SEMUA unit thermohygro lab (TH-1..TH-7), dikelompokkan Insitu vs Inlab.
     *
     * Daftar ini dulu dipersempit jadi empat unit, dengan alasan "biar teknisi
     * nggak bisa milih unit yang secara prosedur nggak boleh dipakai". Niatnya
     * bener, akibatnya kebalikannya: sertifikat pH master `012-CAL-524` MEMAKAI
     * TH-3 — dan TH-3 nggak ada di daftar. Teknisi jadi nggak punya pilihan
     * yang benar sama sekali, lalu mau nggak mau milih unit lain.
     *
     * Itu yang kejadian 10 Agt 2026: pH kepilih TH-2, Turbidimeter TH-7,
     * Chlorine TH-2. Env. Condition ketiganya meleset dari master BUKAN karena
     * salah hitung — pembacaan suhu & kelembabannya sama persis — tapi karena
     * tabel koreksi yang kepakai punya unit yang beda.
     *
     * Yang milih unit itu teknisi yang megang alatnya, dan dia tau unit mana
     * yang beneran dibawa. Sistem nggak punya dasar buat nebak itu, jadi
     * jangan menghalangi.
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
     * Tiap titik NTU cuma boleh diisi pakai larutan senilai — 100 NTU nggak
     * pernah dibaca pakai botol 1 NTU.
     *
     * @return list<array{titik: float, standar: list<string>}>
     */
    public function standarPerTitik(): array
    {
        return [
            ['titik' => 1.0, 'standar' => ['Turbidity Standard 1 NTU']],
            ['titik' => 100.0, 'standar' => ['Turbidity Standard 100 NTU']],
            ['titik' => 1000.0, 'standar' => ['Turbidity Standard 1000 NTU']],
        ];
    }

    public function kode(): string
    {
        return 'turbidimeter';
    }

    /**
     * Saklar vonis Turbidimeter: `turbidimeter.vonis_pass_fail`. Pilihan `tanpa_vonis`
     * mengosongkan toleransi titik, jadi hasilnya hanya Correction dan U95 seperti
     * workbook master. Bawaan `dengan_toleransi` = perilaku kode sebelum saklar.
     */
    protected function kunciParameterVonis(): ?string
    {
        return 'turbidimeter.vonis_pass_fail';
    }

    public function namaAlatKemampuan(): string
    {
        return 'Turbidimeter';
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_TURBIDI;
    }

    public function besaran(): string
    {
        return 'turbidity';
    }

    /**
     * @return array<string, mixed>
     */
    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        $bentuk = $this->bentukLengkap();
        $bentuk = $this->tautkanStandar($bentuk, $equipment);
        $bentuk = $this->tautkanStandarTitik($bentuk, $equipment);
        $bentuk = $this->isiPilihanThermohygro($bentuk, $equipment);

        if ($untukAdmin) {
            $bentuk['bagian'][] = $this->bagianAdmin();
            $bentuk['untuk'] = 'admin';

            return $bentuk;
        }

        $bentuk['untuk'] = 'teknisi';
        $bentuk['bagian'] = array_map(
            fn (array $bagian): array => [
                ...$bagian,
                'field' => array_values(array_filter(
                    $bagian['field'] ?? [],
                    fn (array $field): bool => ! $field['hanya_admin'],
                )),
            ],
            $bentuk['bagian'],
        );

        return $bentuk;
    }

    /**
     * Budget 4 komponen turbidimeter buat satu titik. Balik `null` kalau
     * UTemperature (dari sertifikat termometer & sensor) belum keisi di
     * kemampuannya — biar jatuh ke jalur CMC lama, bukan ngarang angka.
     *
     * @return list<array{sumber: string, keterangan: string, distribusi: string, u: float, ci: float, vi: float}>|null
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
        if ($kemampuan->u_temperature === null) {
            return null;
        }

        $sqrt3 = sqrt(3);
        $kStandar = $standard->faktor_cakupan ?: 2.0;
        $uTemperature = (float) $kemampuan->u_temperature;
        $resolusi = $this->resolusiDipakai($titikUkur, $equipment, $konteksTitik);

        // Koefisien sensitivitas suhu turbidimeter: ci = (UTemperature/400)·titik
        // (sel W13/W27/W41 di sheet PERHITUNGAN U95%). Beda dari pH yang
        // nyimpen ci konstanta per titik — di sini dia turunan dari nilai
        // titiknya, makanya dihitung, bukan diseed.
        $ciSuhu = ($uTemperature / 400.0) * $titikUkur;

        return [
            [
                'sumber' => 'ketidakpastian_standar',
                'keterangan' => sprintf(
                    'Sertifikat kalibrator %s (U=%s %s, k=%s)',
                    $standard->nama, $standard->ketidakpastian, $standard->satuan_ketidakpastian ?? self::SATUAN, $kStandar,
                ),
                'distribusi' => 'normal',
                'u' => ($standard->ketidakpastian ?? 0.0) / $kStandar,
                'ci' => 1.0,
                'vi' => 200,
            ],
            [
                'sumber' => 'resolusi_alat',
                'keterangan' => sprintf('Daya baca alat %s %s (titik %s)', $resolusi, self::SATUAN, $titikUkur),
                'distribusi' => 'persegi',
                'u' => ($resolusi / 2.0) / $sqrt3,
                'ci' => 1.0,
                'vi' => 1_000_000,
            ],
            [
                'sumber' => 'ketidakpastian_temperature',
                'keterangan' => sprintf(
                    'UTemperature %s °C (÷√3), ci (%s/400)·%s',
                    $uTemperature, $uTemperature, $titikUkur,
                ),
                'distribusi' => 'persegi',
                'u' => $uTemperature / $sqrt3,
                'ci' => $ciSuhu,
                'vi' => 200,
            ],
            [
                'sumber' => 'pengulangan_pembacaan',
                'keterangan' => sprintf('Pengulangan %d pembacaan (Type A)', $n),
                'distribusi' => 't-student',
                'u' => $typeA,
                'ci' => 1.0,
                'vi' => max($n - 1, 1),
            ],
        ];
    }

    /**
     * Titik standar + resolusi dari data acuan (paket `turbidimeter`, Studio Data Acuan), cadangannya berkas
     * `tabel-standar-turbidimeter.json` yang isinya sama persis dengan konstanta [TITIK]
     * (dijaga `AcuanTurbidimeterTest`).
     *
     * @return list<array{nilai: float, resolusi: float, desimal: int}>
     */
    private function titik(): array
    {
        return TabelStandarTurbidimeter::titik();
    }

    /** Lapis 1: tabel titik standar + resolusi (`tabel-standar-turbidimeter.json`). */
    public function skemaAcuan(): ?array
    {
        return TabelStandarTurbidimeter::skemaAcuan();
    }

    /**
     * Resolusi buat titik ukur ini, dari [TITIK]. Dicocokin ke titik terdekat
     * biar geseran kecil nilai standar (mis. 999,8 vs 1000) tetap ketemu.
     */
    public function resolusiTitik(float $titikUkur): ?float
    {
        return $this->titikTerdekat($titikUkur)['resolusi'];
    }

    public function desimalTitik(float $titikUkur): ?int
    {
        return $this->titikTerdekat($titikUkur)['desimal'];
    }

    /**
     * Standar turbidity dibaca NOMINAL apa adanya — `TurbidimeterSeeder` sengaja
     * nulis `koefisien_suhu = null`. Sama alasannya kayak chlorine: suhu masuk
     * budget lewat komponen suhunya sendiri, bukan buat ngegeser nilai acuan.
     */
    public function standarBerkurvaSuhu(): bool
    {
        return false;
    }

    /**
     * Resolusi yang MASUK BUDGET di satu titik.
     *
     * GUM/EA-4/02: komponen resolusi `δx/(2√3)` memakai resolusi pada
     * pembacaan itu, dan turbidimeter autorange memang berganti resolusi per
     * rentang — jadi yang benar resolusi per titik, bukan satu angka untuk
     * seluruh lembar (jawaban lab 16 Sep 2026, §3.3).
     *
     * Yang dipakai TERBESAR antara tulisan teknisi dan angka master. Aturan
     * emas proyek: perbaikan rumus tidak boleh diam-diam mengecilkan U sebelum
     * Manajer Teknis memutuskan. Kalau teknisi menulis resolusi yang lebih
     * halus, angkanya tercatat & jadi peringatan, tapi budget tetap memakai
     * master.
     */
    public function resolusiDipakai(float $titikUkur, Equipment $equipment, array $konteksTitik = []): float
    {
        $master = $this->resolusiTitik($titikUkur) ?? (float) $equipment->resolusi;
        $ditulis = $this->resolusiDitulis((array) ($konteksTitik['spesifikasi_alat'] ?? []), $titikUkur);

        // P-25 (saklar `turbidimeter.resolusi_titik`): `diketik` = ikut master Excel
        // (`INPUT DATA!E17:G17` -> `M12 = L9*0.5`), angka yang diketik dipakai apa adanya
        // (boleh lebih halus dari master, U boleh turun); bawaan `terbesar`.
        if ($ditulis !== null && app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_RESOLUSI_TITIK) === 'diketik') {
            return $ditulis;
        }

        return $ditulis === null ? $master : max($master, $ditulis);
    }

    /**
     * Angka resolusi yang ditulis teknisi untuk titik ini, atau null.
     *
     * @param  array<string, mixed>  $spesifikasi
     */
    private function resolusiDitulis(array $spesifikasi, float $titikUkur): ?float
    {
        foreach ($this->titik() as $i => $t) {
            if ($t !== $this->titikTerdekat($titikUkur)) {
                continue;
            }

            $nilai = $spesifikasi['resolusi_titik_'.($i + 1)] ?? null;
            $nilai = is_string($nilai) ? str_replace(',', '.', trim($nilai)) : $nilai;

            return is_numeric($nilai) && (float) $nilai > 0 ? (float) $nilai : null;
        }

        return null;
    }

    /**
     * Kotak "Resolusi:" per titik di kepala tabel kertas FM-0530 — *"Tuliskan
     * resolusi UUT di masing-masing titik kalibrasi"*.
     *
     * Masuk budget lewat [resolusiDipakai]; beda dari angka master tetap naik
     * jadi peringatan sesi supaya admin tahu sebelum menerbitkan.
     *
     * @return list<array<string, mixed>>
     */
    private function fieldResolusiPerTitik(): array
    {
        return array_map(
            fn (int $i): array => $this->field(
                'spesifikasi_alat.resolusi_titik_'.($i + 1),
                sprintf('Resolusi UUT — %s %s', $this->labelTitik($this->titik()[$i]['nilai'], $this->titik()[$i]['desimal']), self::SATUAN),
                'angka',
                satuan: self::SATUAN,
            ),
            array_keys($this->titik()),
        );
    }

    /**
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $spesifikasi = (array) ($sesi->spesifikasi_alat ?? []);
        $beda = [];

        foreach ($this->titik() as $i => $t) {
            $ditulis = $spesifikasi['resolusi_titik_'.($i + 1)] ?? null;
            $ditulis = is_string($ditulis) ? str_replace(',', '.', trim($ditulis)) : $ditulis;

            if (! is_numeric($ditulis) || abs((float) $ditulis - $t['resolusi']) <= 1e-9) {
                continue;
            }

            $beda[] = sprintf('titik %s %s ditulis %s (dipakai %s)', $this->labelTitik($t['nilai'], $t['desimal']), self::SATUAN, $ditulis, $t['resolusi']);
        }

        if ($beda === []) {
            return [];
        }

        return [[
            'kode' => 'resolusi_titik_beda_dari_master',
            'pesan' => 'Resolusi UUT yang ditulis teknisi beda dari resolusi master: '.implode('; ', $beda)
                .'. Yang dipakai menghitung yang LEBIH BESAR dari keduanya — resolusi yang lebih halus '
                .'tidak boleh mengecilkan U95 sebelum Manajer Teknis memutuskan. Periksa lagi alatnya '
                .'sebelum approve.',
        ]];
    }

    /**
     * Label titik buat tampilan: nol belakang dibuang HANYA di bagian desimal.
     * "1.00"→"1", "100.0"→"100", "1000"→"1000" (bukan "1").
     */
    private function labelTitik(float $nilai, int $desimal): string
    {
        $label = number_format($nilai, $desimal, '.', '');

        return str_contains($label, '.') ? rtrim(rtrim($label, '0'), '.') : $label;
    }

    /**
     * Baris [TITIK] yang nilainya paling dekat ke titik ukur.
     *
     * @return array{nilai: float, resolusi: float, desimal: int}
     */
    private function titikTerdekat(float $titikUkur): array
    {
        $terdekat = $this->titik()[0];
        foreach ($this->titik() as $t) {
            if (abs($t['nilai'] - $titikUkur) < abs($terdekat['nilai'] - $titikUkur)) {
                $terdekat = $t;
            }
        }

        return $terdekat;
    }

    /**
     * @return array<string, mixed>
     */
    private function bentukLengkap(): array
    {
        return [
            'kode_dokumen' => self::KODE_DOKUMEN,
            'judul' => 'Calibration Worksheet - Turbidimeter',
            'jumlah_pengulangan' => self::JUMLAH_PENGULANGAN,
            'larutan_standar' => array_map(fn (array $t): float => $t['nilai'], $this->titik()),
            'satuan' => self::SATUAN,
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Kolom yang belum bisa diisi di lapangan boleh dikosongin — '
                .'lembar kerja tetap bisa dikirim. Titik yang datanya belum cukup nggak ikut dihitung, '
                .'dan sertifikatnya baru bisa terbit sesudah dilengkapi admin.',
            'bagian' => [
                [
                    'kode' => 'identitas_alat',
                    'halaman' => 1,
                    'judul' => 'EQUIPMENT IDENTITY AND CUSTOMER DATA',
                    'field' => [
                        $this->field('tanggal_terima', 'Received Date', 'tanggal'),
                        $this->field('tanggal_kalibrasi', 'Calibration Date', 'tanggal'),
                        $this->field('equipment_id', 'Equipment', 'pilihan', sumber: 'master_alat'),
                        $this->field('equipment.nama_alat', '1. Name', 'teks', sumber: 'otomatis'),
                        $this->field('equipment.range_resolusi', '2. Range/Resolution', 'teks', sumber: 'otomatis', satuan: self::SATUAN),
                        $this->field('alat_model', '3. Type/Model', 'teks'),
                        $this->field('alat_serial_number', '4. Serial Number/LPI', 'teks'),
                        $this->field('alat_merk', '5. Merk/Manufacture', 'teks'),
                    ],
                ],
                [
                    'kode' => 'pemilik',
                    'halaman' => 1,
                    'judul' => 'OWNER',
                    'field' => [
                        $this->field('pemilik_nama', '1. Name', 'teks'),
                        $this->field('pemilik_alamat', '2. Address', 'teks_panjang'),
                    ],
                ],
                [
                    'kode' => 'usage_check',
                    'halaman' => 1,
                    'judul' => 'Standar Used',
                    'baris' => self::STANDARD_TERCETAK,
                    'field' => [
                        // Kertas 0530 menulis "Standard Used :" di atas daftar
                        // kotak centangnya — tanpa kepala kolom "Usage Check".
                        $this->field('standar_dicek.*.dipakai', 'Standard Used', 'centang'),
                        $this->field('standar_dicek.*.keterangan', 'Keterangan', 'teks'),
                    ],
                ],
                [
                    'kode' => 'data_kalibrasi',
                    'halaman' => 1,
                    'judul' => 'CALIBRATION DATA',
                    'field' => [
                        $this->field('lokasi', '1. Location', 'pilihan', pilihan: [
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
                        $this->field(
                            'calibration_method_id',
                            '2. Calibration Methode',
                            'pilihan',
                            sumber: 'master_metode',
                        ),
                    ],
                ],
                [
                    'kode' => 'hasil',
                    'halaman' => 1,
                    'judul' => 'CALIBRATION RESULT',
                    'field' => [
                        $this->field('suhu_awal', 'Env. Condition — First', 'angka', satuan: '°C'),
                        $this->field('kelembaban_awal', 'Env. Condition — First', 'angka', satuan: '%RH'),
                        $this->field('suhu_akhir', 'Env. Condition — End', 'angka', satuan: '°C'),
                        $this->field('kelembaban_akhir', 'Env. Condition — End', 'angka', satuan: '%RH'),
                        // Di kertas 0530 kotak centang thermohygro ("TH used:")
                        // ada di kolom kanan blok CALIBRATION RESULT, bukan di
                        // EQUIPMENT IDENTITY — sama seperti lembar DO Meter.
                        // Cuma pindah tempat tampil; kode field-nya tetap.
                        $this->field(
                            'thermohygro_standard_id',
                            'TH used',
                            'pilihan',
                            sumber: 'master_thermohygro',
                        ),
                        ...$this->fieldResolusiPerTitik(),
                    ],
                    'tabel' => [
                        $this->tabelHasil('sebelum_adjustment', 'Before Adjustment Reading of UUT (NTU)'),
                        $this->tabelHasil('sesudah_adjustment', 'After Adjustment Reading of UUT (NTU)'),
                    ],
                    // SENGAJA tanpa `tampilan: kartu_per_set_point` (tabel tetap
                    // tampilan awal): kartu HP belum punya pemilih/centang
                    // standar per titik (`titikBisaDiisi`/`eksklusif_dengan`),
                    // padahal kartu jadi tampilan AWAL — teknisi yang perlu
                    // mengganti buffer per titik tidak menemukannya (tinjauan
                    // W1 9 Okt 2026 temuan 3). Repeat-turun
                    // (`sumbu_pengulangan`) juga belum: kunci itu ikut
                    // menggambar lembar cetak OCR v1.
                ],
                [
                    'kode' => 'penutup',
                    'halaman' => 1,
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
     * Satu tabel hasil: baris = titik standar (bawa `resolusi`/`desimal`),
     * kolom = pembacaan NTU + suhu larutan, Repeat 1..5.
     *
     * @return array<string, mixed>
     */
    private function tabelHasil(string $tahap, string $judul): array
    {
        return [
            'tahap' => $tahap,
            'judul' => $judul,
            'baris' => array_map(
                fn (array $t): array => [
                    'titik_ukur' => $t['nilai'],
                    // Label = nilai apa adanya. Nol belakang dibuang HANYA di
                    // bagian desimal ("1.00"→"1"), bilangan bulat utuh ("1000"
                    // tetap "1000" — jangan sampai kestrip jadi "1").
                    'label' => $this->labelTitik($t['nilai'], $t['desimal']),
                    // Resolusi & desimal per titik — dipakai layar buat mad angka
                    // ke jumlah desimal yang bener tanpa buang nol belakang.
                    'resolusi' => $t['resolusi'],
                    'desimal' => $t['desimal'],
                ],
                $this->titik(),
            ),
            'kolom' => [
                ['kode' => 'pembacaan', 'label' => self::SATUAN, 'tipe' => 'angka', 'satuan' => self::SATUAN],
                ['kode' => 'suhu', 'label' => '°C', 'tipe' => 'angka', 'satuan' => '°C'],
            ],
            'pengulangan' => range(1, self::JUMLAH_PENGULANGAN),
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

    /** Master Turbidimeter: sel T format `General` → `23,07`. */
    public function desimalSuhuEnv(): ?int
    {
        return null;
    }

    /** Master Turbidimeter: sel %RH format `0` → `52` (nilai 51,83 dibulatkan). */
    public function desimalKelembabanEnv(): ?int
    {
        return 0;
    }

    /**
     * U95 dicetak PER TITIK, bukan satu angka buat seluruh tabel.
     *
     * Permintaan pemilik lab (Pak Rohman, 3 Sep 2026) buat kelompok
     * `instrumen-analitik`. Diukur dulu sebelum disetel — U95 tiap titik di
     * sesi contoh: 0,041 / 3,1 / 22 NTU.
     *
     * Rentangnya 537 KALI LIPAT. Satu angka buat seluruh tabel di sini bukan
     * sekadar kehilangan detail — dia menyatakan ketidakpastian titik 0,041
     * NTU sebesar 22 NTU, atau sebaliknya.
     *
     * Faktor cakupannya SENGAJA nggak ikut dikunci ([faktorCakupanTetap] tetap
     * `null`): `k` di sini lahir per titik juga, jadi judul kolom `k=2` bakal
     * jadi pernyataan yang salah. Yang tercetak `U95% (±)`, dan `k`-nya
     * dilaporkan lengkap di kalimat di bawah tabel — preseden Gas Detector.
     *
     * Sertifikat yang SUDAH terbit nggak ikut berubah sendiri: bentuk cetaknya
     * dibekukan ke `snapshot['u95_per_titik']` waktu terbit.
     */
    public function u95PerTitik(): bool
    {
        return true;
    }

    /**
     * Format sel lembar `SERTIFIKAT` master Turbidimeter (Studio id 177,
     * K-50-15). Standard Value selalu `0` (`C22:C24`: `1`, `100`, `1000`);
     * UUT, Correction, dan U95 per rentang mengikuti resolusi titiknya —
     * `J22`/`P22`/`S22` `0.00`, `J23`/`P23`/`S23` `0.0`, `J24`/`P24`/`S24`
     * `0` — sama dengan `desimal` [TITIK] (2/1/0), tapi nol di belakang tetap
     * tercetak (`1.00`, `100.0`). `k` `U27` berformat `0.0` → `2.0`, satu-
     * satunya master analitik yang begitu. Hanya cetak.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        $desimal = $this->desimalTitik($titikUkur) ?? 0;
        $kode = $desimal === 0 ? '0' : '0.'.str_repeat('0', $desimal);

        return ['standar' => '0', 'uut' => $kode, 'koreksi' => $kode, 'u95' => $kode, 'k' => '0.0'];
    }

    /**
     * `true` = tanda minus dipertahankan (perilaku lama; BUKAN `-0.00` dibuang).
     * DITAHAN dari perubahan G0-b P4 (keputusan koordinator 10 Nov 2026): kertas
     * lama `0189-CAL-624` mencetak `-0,00` / `-0,0`, sedangkan PDF master
     * `master-olah-data-turbidimeter` mencetak `0.00` / `0.0` — bukti bertentangan
     * dan masternya lama (`+1` hari) tak sejalan dengan job Jun 2026 (`+4`).
     * Menunggu konfirmasi pemilik; `FormatMasterSertifikat` juga menahan
     * `tambah_hari` turbidimeter (`null`). Hanya cetak: nilai antara dan pembulatan
     * tidak berubah.
     *
     * Ini BAWAAN. Pemilik memilih lewat parameter `turbidimeter.tanda_minus_nol`
     * yang dibaca [tandaNolDicetakUntukSesi]; metode ini tidak dipanggil langsung
     * oleh sertifikat atau layar.
     */
    public function tandaNolDicetak(): bool
    {
        return true;
    }

    /**
     * Parameter keputusan metode butir TM turbidimeter#29: `dipertahankan`
     * (bawaan, = [tandaNolDicetak]) atau `tanpa_minus` (PDF master `0.00` / `0.0`).
     * Dibaca pada `tanggal_kalibrasi` sesi, jadi sertifikat yang sudah terbit tidak
     * bergeser: nilainya dibekukan per baris di snapshot (`baris[].tanda_nol`).
     * Sesi tanpa tanggal memakai bawaan, sama seperti `sertifikat.tambah_hari.*`.
     */
    public function tandaNolDicetakUntukSesi(CalibrationSession $sesi): bool
    {
        if ($sesi->tanggal_kalibrasi === null) {
            return $this->tandaNolDicetak();
        }

        $putusan = app(ParameterKeputusanMetode::class)
            ->putusan(self::PARAMETER_TANDA_MINUS_NOL, $sesi->tanggal_kalibrasi);

        return $putusan->bawaan
            ? $this->tandaNolDicetak()
            : ($putusan->data['tanda_nol'] ?? $this->tandaNolDicetak());
    }
}
