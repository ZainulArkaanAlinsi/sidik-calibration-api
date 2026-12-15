<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Standard;
use App\Services\Calibration\TabelStandarVolumetric;
use App\Services\Calibration\VolumetricGlasswareCalculator;
use App\Support\Angka;
use App\Support\TataLetakSertifikat;
use App\Support\VolumetricGlasswareMentah as M;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Kelas dasar **Volumetric Glassware** — kalibrasi gravimetri gelas volumetrik,
 * metode `SIDIK-IK-CAL-0510`, Lab. Volumetrik.
 *
 * ## Dua mesin, enam pintu (keputusan pemilik proyek 21 Sep 2026)
 *
 * Lab memegang DUA workbook master — Fixed (satu tanda) dan Graduated
 * (berskala) — tapi lampiran akreditasi LK-285-IDN memuat ENAM alat dengan
 * tabel CMC masing-masing. Jadi dua kelas turunan membawa perbedaan metode
 * antar workbook, dan enam kelas konkret cuma menyumbang nama lampiran:
 *
 * | Keluarga | Alat (no. lampiran) |
 * |---|---|
 * | [FixedVolumetricGlasswareProfile] | Labu Ukur (18), Pipet Volume (20), Picnometer (21) |
 * | [GraduatedVolumetricGlasswareProfile] | Buret (13), Gelas Ukur (17), Pipet Ukur (19) |
 *
 * Picnometer di Fixed itu dugaan pengembang (bertanda satu, seperti labu ukur)
 * — pertanyaan lab no. 6.
 *
 * ## Yang diisi teknisi BUKAN volume
 *
 * Per titik tiga deret × tiga ulangan: berat wadah kosong (g), berat wadah +
 * air (g), dan suhu air suling (°C). V20 yang dicetak lahir di
 * [VolumetricGlasswareCalculator::hitungSesi] — sudah diadu ke kedua workbook
 * dari masukan mentahnya (`tests/Unit/VolumetricGlasswareSesiTest.php`).
 *
 * ## Correction tercetak = V20 − Nominal
 *
 * Kolom "Correction" sertifikat master berisi `N21 − E21` = Actual − Nominal,
 * padahal sheet budget melabelinya "Nominal − V20" (pertanyaan lab no. 11).
 * Yang TERCETAK yang ditiru. Validator menegakkan `koreksi = −error`, jadi
 * yang disimpan `error = V20 − Nominal`, `koreksi = Nominal − V20`, dan
 * [tandaKoreksiSertifikat] membalik tandanya saat cetak.
 *
 * ## Lantai CMC dari KAPASITAS alat
 *
 * `PERHITUNGAN_U95%!C27 = INPUT DATA!E15` — kapasitas maksimum, bukan nominal
 * tiap titik — lalu `MAX(U, CMC)` dicetak SATU angka di bawah tabel (Fixed
 * 0,003; Graduated 0,34 di contoh master). Pencarian barisnya nominal
 * TERDEKAT, seperti `INDEX/MATCH(MIN(ABS(...)))` master.
 */
abstract class VolumetricGlasswareProfile extends CalibrationProfile
{
    /**
     * Workbook & master metode lab menulis `Rev.7`; lampiran akreditasi masih
     * `Rev.6` (pertanyaan lab no. 3). Dipakai yang tertulis di workbook —
     * workbook itulah yang menghitung sertifikat lab hari ini.
     */
    public const KODE_METODE = 'SIDIK-IK-CAL-0510_Rev.7';

    /** Kode `penyimpangan` butir [penahanTerbit] untuk kapasitas B10-2 (master `#N/A`). */
    public const KODE_LUAR_JANGKAUAN = 'volumetric_luar_jangkauan';

    public const SATUAN = 'ml';

    public const PENGULANGAN = VolumetricGlasswareCalculator::PENGULANGAN;

    /**
     * Tiga standar yang TERCETAK di kedua kertas (`SIDIK-FM-CAL-0513/0514`).
     *
     * Neraca ketiga (Fujitsu di Fixed, Precisa di Graduated) dan kalibrator
     * Yokogawa TIDAK tercetak — padahal U95 Yokogawa masuk budget. Neraca
     * Precisa bahkan tidak punya catatan standar di database. Dicatat di
     * `docs/volumetric-sisa-pekerjaan.md`; lembar ini meniru kertasnya.
     */
    public const STANDARD_TERCETAK = [
        ['label' => 'Balance Excellent', 'cocok' => ['Electronic Balance Excellent', 'HSEX1403752']],
        ['label' => 'Balance Mettler Toledo', 'cocok' => ['Analytical Balance', '1129063525']],
        ['label' => 'RTD Sensor', 'cocok' => ['PRT Pt-100', 'SH1/20']],
    ];

    /** Dropdown "Thermohygro used" `INPUT DATA` kedua workbook (TH-1..TH-7). */
    public const THERMOHYGRO_TERCETAK = ['TH-1', 'TH-2', 'TH-3', 'TH-4', 'TH-5', 'TH-6', 'TH-7'];

    private ?VolumetricGlasswareCalculator $kalk = null;

    /** `fixed` atau `graduated` — sumbu workbook. */
    abstract public function keluarga(): string;

    abstract protected function kodeDokumen(): string;

    abstract protected function judulLembar(): string;

    /**
     * Kotak isian khusus keluarga di blok identitas (resolusi, dst).
     *
     * @return list<array<string, mixed>>
     */
    abstract protected function fieldKeluarga(string $kunci): array;

    /**
     * Penyimpangan yang DISENGAJA dari master, dengan angka master sebagai
     * pembanding — keputusan pemilik proyek 21 Sep (K3, K4).
     *
     * @param  array<string, mixed>  $h
     * @return list<array{kode: string, pesan: string, nilai: float|null}>
     */
    abstract protected function catatanAudit(array $h, float $uHitung): array;

    public function kodeFormula(): string
    {
        return 'gum-volumetric-'.$this->kode();
    }

    public function besaran(): string
    {
        return 'volume';
    }

    public function kodeMetode(): ?string
    {
        return self::KODE_METODE;
    }

    public function dalamLingkupAkreditasi(): bool
    {
        return true;
    }

    /** `SERTIFIKAT!E15` kedua workbook. */
    public function judulKolomStandar(): string
    {
        return 'Nominal Value';
    }

    /** `SERTIFIKAT!N15` kedua workbook. */
    public function judulKolomUut(): string
    {
        return 'Actual Volume';
    }

    /** Nominal / Actual / Correction 4 desimal. */
    /**
     * Keenam profil Volumetric membaca SATU tabel
     * (`tabel-standar-volumetric.json`, dua master Fixed & Graduated), jadi
     * satu paket data acuan — bukan enam salinan yang bisa saling menyimpang.
     */
    public function kodePaketAcuan(): string
    {
        return 'volumetric';
    }

    public function namaPaketAcuan(): string
    {
        return 'Volumetric Glassware (Fixed & Graduated)';
    }

    /**
     * Skema `tabel-standar-volumetric.json` untuk Studio Data Acuan — sama
     * untuk keenam profil (dijaga `SkemaAcuanProfilTest`). Alamat dari
     * `docs/skrip/gen-tabel-standar-volumetric.py` atas ekspor CSV kedua
     * master (peta sel `database/data/peta-sel/volumetric.json`; lembar
     * khusus Fixed/Graduated memakai filter `varian` di peta).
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

        $cmc = static fn (string $kode, string $nama, string $kNominal, string $kCmc): array => [
            'kode' => 'cmc_'.$kode,
            'label' => "CMC {$nama}",
            'jalur' => "cmc/{$nama}",
            'jenis' => 'daftar',
            'kunci' => 'nominal_ml',
            'kolom' => [
                $kolom('nominal_ml', 'Kapasitas', 'desimal', 'ml', "DATABASE!{$kNominal}5:{$kNominal}16"),
                $kolom('cmc_ml', 'CMC', 'desimal', 'ml', "DATABASE!{$kCmc}5:{$kCmc}16"),
            ],
            // 12 baris tersedia di master; lampiran akreditasi yang menentukan isinya.
            'boleh_tambah_baris' => true,
        ];

        $neraca = static fn (string $varian, ?string $kRes, string $kStdev): array => [
            'kode' => 'neraca_'.$varian,
            'label' => 'Neraca standar — '.ucfirst($varian),
            'jalur' => "neraca/{$varian}",
            'jenis' => 'daftar',
            'kunci' => 'nama',
            'kolom' => [
                $kolom('nama', 'Nama', 'teks', null, 'DATABASE!V18:V20'),
                $kolom('merk_type', 'Merk/tipe', 'teks', null, 'DATABASE!W18:W20'),
                $kolom('serial', 'Nomor seri', 'teks', null, 'DATABASE!X18:X20'),
                $kolom('u95_g', 'U95', 'desimal', 'g', 'DATABASE!AB18:AB20'),
                // Master Graduated tidak punya kolom Res. — null, bukan nol.
                $kolom('resolusi_g', 'Resolusi', 'desimal_kosong', 'g', $kRes),
                $kolom('stdev_g', 'Simpangan baku', 'desimal', 'g', $kStdev),
            ],
            'boleh_tambah_baris' => false,
        ];

        return [
            'skema_versi' => 1,
            'sumber_json' => 'tabel-standar-volumetric.json',
            'lembar' => [
                $cmc('gelas_ukur', 'Gelas Ukur', 'V', 'W'),
                $cmc('labu_ukur', 'Labu Ukur', 'X', 'Y'),
                $cmc('buret', 'Buret', 'Z', 'AA'),
                $cmc('picnometer', 'Picnometer', 'AB', 'AC'),
                $cmc('pipet_volume', 'Pipet Volume', 'AD', 'AE'),
                $cmc('pipet_ukur', 'Pipet Ukur', 'AF', 'AG'),
                [
                    'kode' => 'diameter_iso4787',
                    'label' => 'Diameter internal maksimum tabung (ISO 4787)',
                    'jalur' => 'diameter_iso4787',
                    'jenis' => 'daftar',
                    'kunci' => 'batas_galat_ml',
                    'kolom' => [
                        $kolom('batas_galat_ml', 'Batas galat volumetrik', 'desimal', 'ml', 'Tabel_Maximum_Internal_Diameter!A2:A46'),
                        $kolom('diameter_maks_mm', 'Diameter maksimum', 'desimal', 'mm', 'Tabel_Maximum_Internal_Diameter!B2:B46'),
                    ],
                    'boleh_tambah_baris' => false,
                ],
                [
                    'kode' => 'koefisien_muai',
                    'label' => 'Koefisien muai bahan',
                    'jalur' => 'koefisien_muai',
                    'jenis' => 'daftar',
                    'kunci' => 'material',
                    'kolom' => [
                        $kolom('material', 'Material', 'teks', null, 'Tabel_Koefisien_Muai_Bahan!A3:A16'),
                        $kolom('gamma_per_c', 'Koefisien muai kubik', 'desimal', '/°C', 'Tabel_Koefisien_Muai_Bahan!B3:B16'),
                    ],
                    'boleh_tambah_baris' => true,
                ],
                [
                    'kode' => 'koreksi_kalibrator',
                    'label' => 'Koreksi & U95 kalibrator suhu (PT100)',
                    'jalur' => 'koreksi_suhu/kalibrator',
                    'jenis' => 'daftar',
                    'kunci' => 'titik_c',
                    'kolom' => [
                        $kolom('titik_c', 'Titik', 'desimal', '°C', 'STANDARD_KALIBRATOR!B8:B25'),
                        $kolom('koreksi_c', 'Koreksi', 'desimal', '°C', 'STANDARD_KALIBRATOR!C8:C25'),
                        $kolom('u95_c', 'U95', 'desimal_kosong', '°C', 'STANDARD_KALIBRATOR!C29:C46'),
                    ],
                    'boleh_tambah_baris' => false,
                ],
                [
                    'kode' => 'koreksi_sensor_prt',
                    'label' => 'Koreksi sensor PRT Pt-100',
                    'jalur' => 'koreksi_suhu/sensor_prt',
                    'jenis' => 'daftar',
                    'kunci' => 'titik_c',
                    'kolom' => [
                        $kolom('titik_c', 'Titik', 'desimal', '°C', 'FC_Prt_Pt100!A11:A60'),
                        $kolom('koreksi_c', 'Koreksi', 'desimal', '°C', 'FC_Prt_Pt100!M11:M60'),
                    ],
                    'boleh_tambah_baris' => false,
                ],
                [
                    'kode' => 'u95_suhu',
                    'label' => 'U95 termometer & sensor',
                    'jalur' => 'koreksi_suhu/u95',
                    'jenis' => 'objek',
                    'kunci' => null,
                    'kolom' => [
                        $kolom('termometer_c', 'U95 termometer', 'desimal', '°C', 'DATABASE!AB21'),
                        $kolom('sensor_c', 'U95 sensor', 'desimal', '°C', 'DATABASE!AB22'),
                    ],
                    'boleh_tambah_baris' => false,
                ],
                $neraca('fixed', 'DATABASE!AD18:AD20', 'DATABASE!AE18:AE20'),
                $neraca('graduated', null, 'DATABASE!AD18:AD20'),
            ],
        ];
    }

    public function desimalSertifikat(): ?int
    {
        return 4;
    }

    /** `k` dicetak bulat; `U = k·uc` tetap memakai nilai penuh. */
    public function desimalFaktorCakupan(): ?int
    {
        return 0;
    }

    /** Lihat docblock kelas — Correction tercetak = V20 − Nominal. */
    public function tandaKoreksiSertifikat(): int
    {
        return -1;
    }

    // ---- Bentuk lembar SERTIFIKAT master (K-50-15) -------------------------
    //
    // Kedua master aktif Studio — `(NEW) Master Olah Data_Fixed Volumetric
    // Glassware_2026` (id 143) dan `(New) Master Olah Data_Graduated Volumetric
    // Glassware _ 2026` (id 144) — mencetak bentuk yang sama di luar format
    // angka tabel hasil (yang ada di kelas keluarga). Hanya bentuk cetak; tidak
    // satu nilai pun dihitung ulang.

    /** Kunci `header_tambahan` untuk kotak `Class/Permitted Error`. */
    public const KEPALA_KELAS_TOLERANSI = 'kelas_toleransi';

    /**
     * Timpaan bentuk mayoritas:
     *
     * - label lingkungan `Environmental Condition` (`143!O11`, `144!O11`);
     * - kotak `Class/Permitted Error` (`143!O14:U14`, `144!O14:U14`) di kolom
     *   kanan sesudah kondisi lingkungan — baris terakhir grid (sebelahan
     *   Technician ID), urutan baca sama dengan master tanpa menambah baris;
     * - kalimat `k` `143!E23` / `144!E27` "The uncertainty is taken at a
     *   convidence level 95 % and coverage factor (k) = " — huruf kecil ikut
     *   master, salah ketik "convidence" TIDAK ditiru (G4,
     *   `TataLetakSertifikat::MAYORITAS_MASTER`);
     * - `143!G45` / `144!G49` "------------------ End of Certificate
     *   ------------------".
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

        return [
            ...$tataLetak,
            'kepala' => $kepala,
            'kalimat_k' => 'The uncertainty is taken at a confidence level 95 % and coverage factor (k)',
            'akhir_sertifikat' => '------------------ End of Certificate ------------------',
            // G0-b (P3): Capacity/Graduation seperti sel master `F11`/`I11`
            // (`250 ml / - ml` labu ukur & pipet volume, `100 ml / 1 ml` gelas
            // ukur) — hanya alat yang masternya sudah dibaca selnya. Pipet ukur
            // memakai master Fixed (`pipet-ukur-pv-*`): `N ml / - ml`.
            ...(in_array($this->kode(), self::KAPASITAS_MASTER_KODE, true)
                ? ['kapasitas_master' => ['graduasi' => $this instanceof FixedVolumetricGlasswareProfile || $this->kode() === 'pipet_ukur' ? 'strip' : 'resolusi']]
                : []),
        ];
    }

    /** Alat yang Capacity/Graduation-nya sudah dibuktikan dari sel master (G0-b P3). */
    private const KAPASITAS_MASTER_KODE = ['labu_ukur', 'pipet_volume', 'gelas_ukur', 'pipet_ukur'];

    /**
     * Master `F11` = `INPUT DATA!E15` (kapasitas yang DIKETIK), bukan rentang
     * `0–X`: blok sesi `kapasitas_ml`, cadangan rentang atas alat.
     *
     * Kapasitas non-bulat dicetak SEBENARNYA (`0,5 ml`): sel master `F11`
     * berformat `0` sehingga membulatkan 0,5 menjadi `1` — penyimpangan sengaja
     * (nilai yang dicetak sertifikat tidak boleh menyalahi alatnya), bersumber
     * `SERTIFIKAT!F11` (docs/sertifikat-g0b-format-master.md).
     */
    public function kapasitasCetakMaster(CalibrationSession $sesi): float|int|string|null
    {
        $blok = M::blokSesi($sesi->spesifikasi_alat);

        return $blok['kapasitas_ml'] ?? parent::kapasitasCetakMaster($sesi);
    }

    /**
     * `143!T14:U14` / `144!T14:U14` = `CONCATENATE(kelas, "/±", toleransi)` +
     * satuan: `B/±0,008 ml`. Kuncinya selalu ada (isi `null` = kelas belum
     * diisi) karena sel kepala di [tataLetakSertifikat] menyebutnya.
     *
     * @return array<string, string|null>
     */
    public function isiTambahanKepala(CalibrationSession $sesi): array
    {
        $blok = M::blokSesi($sesi->spesifikasi_alat);
        $teks = null;

        if ($blok !== null && $blok['kelas'] !== null) {
            $teks = $blok['kelas'].($blok['toleransi_ml'] === null
                ? ''
                : '/±'.Angka::nilaiStandar($blok['toleransi_ml'], 6).' '.self::SATUAN);
        }

        return [self::KEPALA_KELAS_TOLERANSI => $teks];
    }

    /**
     * `143!E18:N18` / `144!E18:N18` "Suhu Dasar Volume : 20 °C", di antara
     * `Calibration Report :` dan judul kolom tabel hasil. `L18 = INPUT
     * DATA!E16` = suhu acuan 20 °C; `N18` menulis "0C" (o kecil sebagai tanda
     * derajat) — dicetak `°C`.
     *
     * @return list<array<string, mixed>>
     */
    public function catatanSertifikat(CalibrationSession $sesi): array
    {
        return [[
            'posisi' => TataLetakSertifikat::POSISI_ATAS_HASIL,
            'tabel' => [['Suhu Dasar Volume', ':', Angka::nilaiStandar(VolumetricGlasswareCalculator::SUHU_ACUAN, 2).' °C']],
        ]];
    }

    /**
     * Baris `Tekanan Udara <P> hPa ± <U> hPa` di Environmental Condition
     * (`143!T13:Y13`, `144!T13:Y13`) untuk SEMUA turunan keluarga ini (Fixed
     * non-Rev.7 seperti picnometer, dan Graduated: buret, gelas ukur, pipet
     * ukur). Nilainya `U13 = PERHITUNGAN!G19 = AVERAGE(E19:F19)` — rata-rata
     * tekanan BACAAN tanpa koreksi thermobarometer, persis [FixedVolumetric
     * GlasswareRev7Profile::tekananEnvSertifikat] dan tekanan yang masuk
     * hitungan densitas udara.
     * Tekanan dicetak TANPA koreksi thermobarometer sementara suhu & RH di baris
     * yang sama terkoreksi: ditiru dari master, pertanyaan lab volumetric no. 22
     * (`FixedVolumetricGlasswareRev7Profile` mewarisi metode ini). Sesi Volumetrik tanpa tekanan tidak bisa
     * menerbitkan volume, jadi `null` di sini hanya berarti data belum ada.
     *
     * Master Graduated `144!V13:Y13` rusak salin-tempel (`#REF!` pada satuan,
     * `±`, dan satuan U; nilai `X13 = PERHITUNGAN!P19` tetap sehat). Dicetak
     * `hPa ± U hPa` seperti master Fixed `143!V13:Y13` — pertanyaan lab
     * Tahap B2 no. 1 (`docs/pertanyaan-lab-sertifikat-b2.md`).
     *
     * Hanya cetak: snapshot lama tidak punya baris ini dan tidak dibangun ulang.
     */
    public function tekananEnvSertifikat(CalibrationSession $sesi): ?float
    {
        $terisi = array_values(array_filter(
            [$sesi->tekanan_awal, $sesi->tekanan_akhir],
            static fn ($p): bool => $p !== null,
        ));

        return $terisi === [] ? null : array_sum(array_map('floatval', $terisi)) / count($terisi);
    }

    /**
     * Tidak ada PASS/FAIL. Tidak satu sel pun di kedua workbook membandingkan
     * hasil dengan batas keberterimaan; sertifikatnya berhenti di Correction +
     * U95%. Toleransi kelas tetap diisi — sebagai masukan diameter meniskus
     * (Fixed), bukan batas vonis.
     */
    public function punyaToleransi(): bool
    {
        return false;
    }

    /**
     * Yang tercatat gram dan °C, bukan mL yang terbaca di skala alat —
     * mengadunya ke resolusi alat memunculkan peringatan palsu di tiap sesi.
     */
    public function pembacaanDiadukeResolusi(): bool
    {
        return false;
    }

    public function resolusiTitik(float $titikUkur): ?float
    {
        return null;
    }

    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        return self::SATUAN;
    }

    /**
     * Tidak lewat pindai foto: tiga tabel yang harus sinkron per titik, dan
     * bentuk pindai cuma mengenal lembar "titik × Repeat" satu tabel.
     */
    public function bentukPindaiFoto(): array
    {
        return ['kolom_suhu' => false, 'standar_di_baris' => false, 'didukung' => false, 'lokal' => false];
    }

    /** Jalur simpan sendiri — lihat [CalibrationProfile::butuhBlokVolumetric]. */
    public function butuhBlokVolumetric(): bool
    {
        return true;
    }

    /** Budget lahir di [hitungPerGrup] — butuh konteks seluruh sesi. */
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
     * Jumlah bacaan suhu air (`vol_suhu`) per titik yang diterima lembar ini:
     * `[3]`, atau `[3, 6]` untuk profil Rev.7 (awal & akhir tiap ulangan).
     * Satu sumber — `VolumetricGlasswareCalculator::jumlahBacaanSuhuDiterima()`
     * dengan parameter hitung profil ini — dibaca validasi request, jalur
     * simpan, dan bentuk lembar.
     *
     * @return list<int>
     */
    public function jumlahBacaanSuhuDiterima(): array
    {
        return VolumetricGlasswareCalculator::jumlahBacaanSuhuDiterima($this->parameterHitung());
    }

    /** Lembar ini menyediakan enam kotak suhu air (awal & akhir per ulangan)? */
    private function suhuAwalAkhir(): bool
    {
        return in_array(VolumetricGlasswareCalculator::BACAAN_SUHU_AWAL_AKHIR, $this->jumlahBacaanSuhuDiterima(), true);
    }

    /** @return array<string, mixed> */
    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        $bentuk = [
            'kode_dokumen' => $this->kodeDokumen(),
            'kode_metode' => self::KODE_METODE,
            'nomor_lingkup' => 'LK-285-IDN',
            'judul' => $this->judulLembar(),
            'jumlah_pengulangan' => self::PENGULANGAN,
            'satuan' => self::SATUAN,
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Yang diisi BUKAN volume: tiap titik diisi tiga kali berat wadah kosong, '
                .'tiga kali berat wadah berisi air suling (gram), dan '
                .($this->suhuAwalAkhir()
                    ? 'enam kali suhu air (°C) — awal & akhir tiap ulangan, urut X1 awal, X1 akhir, X2 awal, '
                        .'X2 akhir, X3 awal, X3 akhir (kalau suhu dibaca sekali per ulangan, isi kotak Awal '
                        .'saja). '
                    : 'tiga kali suhu air (°C). ')
                .'Volume pada 20 °C dihitung server secara gravimetri. Tekanan udara (hPa) wajib walau tidak '
                .'tercetak di kertas: densitas udara dihitung dari situ.',
            'budget_ketidakpastian' => $this->budgetKetidakpastianLembar(),
            'bagian' => [
                $this->bagianIdentitas(),
                $this->bagianPemilik(),
                $this->bagianStandard(),
                $this->bagianMeasurement(),
                $this->bagianPenutup(),
            ],
        ];

        return $this->isiPilihanThermohygro(
            $this->tautkanStandarTercetak($bentuk, $equipment),
            $equipment,
        );
    }

    /**
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>, standard: Standard}>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}|null
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        // Disapu, bukan `$titik[0]`: jalur hitung ulang mengelompokkan lewat
        // `groupBy`, dan urutannya tidak dijamin — alasan yang sama dengan
        // `HydrometerProfile::hitungPerGrup()`.
        $konteksSesi = [];
        foreach ($titik as $t) {
            if (isset($t['konteks']['spesifikasi_alat'])) {
                $konteksSesi = $t['konteks'];

                break;
            }
        }

        $blok = M::blokSesi($konteksSesi['spesifikasi_alat'] ?? null);

        if ($blok === null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(static fn (array $t): array => [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => 'Sesi Volumetric belum punya blok `spesifikasi_alat.'.M::KUNCI_SESI.'` — '
                        .'kelas, toleransi, kapasitas, dan neraca yang dipakai lahir di situ, bukan per titik.',
                ], $titik),
            ];
        }

        foreach (['suhu', 'kelembaban', 'tekanan'] as $besaran) {
            $blok["{$besaran}_awal"] = $konteksSesi["{$besaran}_awal"] ?? null;
            $blok["{$besaran}_akhir"] = $konteksSesi["{$besaran}_akhir"] ?? null;
        }

        $masukan = [];
        $belumDihitung = [];
        $standarPerTitik = [];

        foreach ($titik as $t) {
            $k = $t['konteks'] ?? [];
            $kosong = array_map('floatval', $k[M::KONTEKS_KOSONG] ?? []);
            $isi = array_map('floatval', $k[M::KONTEKS_ISI] ?? []);
            $suhu = array_map('floatval', $k[M::KONTEKS_SUHU] ?? []);

            // Deret datar tanpa peran DITOLAK, bukan ditebak: berat kosong,
            // berat isi, dan suhu tidak bisa dipisahkan lagi begitu perannya
            // hilang, dan V20 dari deret tertukar tetap terbit — cuma salah.
            if ($kosong === [] && $isi === [] && $suhu === []) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Titik %d nggak punya baris ber-peran `%s`/`%s`/`%s`. Lembar Volumetric menyimpan '
                        .'tiga deret terpisah — deret datar nggak bisa dipakai.',
                        $t['titik_ke'], M::PERAN_KOSONG, M::PERAN_ISI, M::PERAN_SUHU,
                    ),
                ];

                continue;
            }

            $standarPerTitik[(int) $t['titik_ke']] = $t['standard'] ?? null;
            $masukan[] = [
                'titik_ke' => (int) $t['titik_ke'],
                'nominal' => (float) $t['titik_ukur'],
                'kosong' => $kosong,
                'isi' => $isi,
                'suhu' => $suhu,
            ];
        }

        // Parameter per profil lewat SATU pintu ini: jalur simpan,
        // `CalibrationValidator`, dan `HitungUlangSesi` semuanya memanggil
        // `hitungPerGrup()`, jadi ketiganya memakai parameter yang sama.
        $hasil = $this->kalk()->hitungSesi($this->keluarga(), $masukan, $blok, null, $this->parameterHitung());

        foreach ($hasil['ditolak'] as $d) {
            $belumDihitung[] = $d;
        }

        $kapasitas = $this->kapasitasUntukCmc($blok, $masukan);

        if ($hasil['boleh_terbit'] && $kapasitas === null) {
            foreach ($hasil['titik'] as $h) {
                $belumDihitung[] = ['titik_ke' => $h['titik_ke'], 'alasan' => 'Kapasitas alat (mL) belum diisi. '
                    .'Lantai CMC diambil dari kapasitas, bukan dari nominal titik.'];
            }
            $hasil['titik'] = [];
        }

        // B10-2: kapasitas yang membuat master `#N/A` tidak boleh diam-diam
        // mendapat pita terdekat. Sama dengan blok kapasitas kosong di atas:
        // yang menahan sertifikatnya ketiadaan baris hitungan.
        $pita = null;

        if ($hasil['boleh_terbit'] && $kapasitas !== null && $hasil['titik'] !== []) {
            $pita = $this->pitaKemampuan($equipment);
            $alasanNa = $this->alasanKapasitasNaMaster($pita, (float) $kapasitas);

            if ($alasanNa !== null) {
                foreach ($hasil['titik'] as $h) {
                    $belumDihitung[] = ['titik_ke' => $h['titik_ke'], 'alasan' => $alasanNa];
                }
                $hasil['titik'] = [];
            }
        }

        usort($belumDihitung, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        // Budget yang tidak utuh tidak melahirkan satu pun baris hitungan —
        // yang menahan sertifikatnya harus ketiadaan barisnya, bukan peringatan
        // yang boleh dilewati admin.
        if (! $hasil['boleh_terbit'] || $hasil['titik'] === []) {
            return ['hitungan' => [], 'belum_dihitung' => $belumDihitung];
        }

        $cmc = $this->cmcTerdekat($pita ?? $this->pitaKemampuan($equipment), (float) $kapasitas);
        $sekarang = Carbon::now();
        $hitungan = [];

        foreach ($hasil['titik'] as $h) {
            $agregat = $h['agregat'];
            $uHitung = (float) $agregat['ketidakpastian_diperluas'];
            $u95 = max($uHitung, $cmc['cmc'] ?? 0.0);
            $typeA = (float) $h['masukan_budget']['u_keterulangan'];
            $uc = (float) $agregat['ketidakpastian_gabungan'];

            $hitungan[] = [
                'standard_id' => ($standarPerTitik[$h['titik_ke']] ?? null)?->id,
                'titik_ke' => $h['titik_ke'],
                'titik_ukur' => $h['nominal'],
                'rata_rata' => $h['v20'],
                'error' => $h['deviasi'],
                'koreksi' => -$h['deviasi'],
                'standar_deviasi' => $h['stdev_v20'],
                'jumlah_pengulangan' => self::PENGULANGAN,
                'type_a' => $typeA,
                'type_b_components' => $this->jejakAudit($h, $hasil['praolah'], $uHitung, $u95, $cmc, (float) $kapasitas),
                'type_b' => sqrt(max(0.0, $uc ** 2 - $typeA ** 2)),
                'ketidakpastian_gabungan' => $uc,
                'faktor_cakupan_k' => $agregat['faktor_cakupan_k'],
                'derajat_kebebasan_efektif' => $agregat['derajat_kebebasan_efektif'],
                'ketidakpastian_diperluas' => $u95,
                'toleransi' => null,
                'keputusan' => null,
                'metode' => self::KODE_METODE,
                'calculated_at' => $sekarang,
            ];
        }

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $belumDihitung];
    }

    /**
     * Blok sesi yang belum lengkap tidak boleh lewat diam-diam. Yang MENAHAN
     * sertifikatnya [hitungPerGrup] (nol baris hitungan); pesan ini
     * menjelaskan kenapa sesinya kosong.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $blok = M::blokSesi($sesi->spesifikasi_alat);

        if ($blok === null) {
            return [[
                'kode' => 'volumetric_blok_sesi_kosong',
                'pesan' => 'Kelas, toleransi, kapasitas, dan neraca belum diisi — sesi ini tidak bisa '
                    .'menerbitkan volume.',
            ]];
        }

        $peringatan = [];

        if ($sesi->tekanan_awal === null || $sesi->tekanan_akhir === null) {
            $peringatan[] = [
                'kode' => 'volumetric_tekanan_kosong',
                'pesan' => 'Tekanan udara ruangan (hPa) belum lengkap. Densitas udara dihitung dari situ, '
                    .'jadi tanpa tekanan tidak ada volume yang bisa diterbitkan.',
            ];
        }

        if (VolumetricGlasswareCalculator::gammaDariKelas($blok['kelas']) === null) {
            $peringatan[] = [
                'kode' => 'volumetric_kelas_tidak_dikenal',
                'pesan' => sprintf('Kelas alat "%s" bukan A atau B.', (string) $blok['kelas']),
            ];
        }

        $diLuarLampiran = $this->peringatanKapasitasDiLuarLampiran($sesi, $blok);

        if ($diLuarLampiran !== null) {
            $peringatan[] = $diLuarLampiran;
        }

        return [...$peringatan, ...$this->peringatanTitikBelumDihitung($sesi)];
    }

    /**
     * B10-2 sebagai penahanan KERAS (keputusan pemilik 3 Des 2026). Sesi baru
     * sudah tertahan karena [hitungPerGrup] tidak melahirkan baris hitungan;
     * sesi LAMA yang tersimpan sebelum aturan ini masih punya baris dengan pita
     * terdekat, dan hitung ulangnya cuma memberi peringatan yang bisa dilewati.
     * Hook ini menutupnya di approve API, panel, dan job dengan syarat yang sama
     * persis ([alasanKapasitasNaMaster]), dibaca dari blok sesi.
     */
    public function penahanTerbit(CalibrationSession $sesi): array
    {
        $butir = parent::penahanTerbit($sesi);
        $kapasitas = (M::blokSesi($sesi->spesifikasi_alat) ?? [])['kapasitas_ml'] ?? null;

        // Hook jenis dulu: `pitaKemampuan()` itu query, dan hook ini dipanggil di
        // tiap baris daftar sesi. Pipet Ukur & keluarga Fixed tidak pernah #N/A.
        if (! $this->indeksCmcMasterBerselKosong() || $sesi->equipment === null || ! is_numeric($kapasitas)) {
            return $butir;
        }

        $alasan = $this->alasanKapasitasNaMaster($this->pitaKemampuan($sesi->equipment), (float) $kapasitas);

        if ($alasan !== null) {
            $butir[] = [
                'penyimpangan' => self::KODE_LUAR_JANGKAUAN,
                'pesan' => $alasan,
                'konteks' => [
                    'profil' => $this->kode(),
                    'kapasitas_ml' => (float) $kapasitas,
                    'alasan' => sprintf('kapasitas %.12g mL di luar jangkauan master (B10-2)', (float) $kapasitas),
                    'rujukan_tm' => 'B10-2',
                ],
            ];
        }

        return $butir;
    }

    /**
     * Kapasitas di luar nominal lampiran yang master TETAP hitung (mis. Buret
     * 12,5-25 atau > 50 mL, Pipet Ukur < 1 atau > 25 mL): angkanya tidak
     * diubah, pita terdekat tetap dipakai seperti master — hanya diberi tahu,
     * karena boleh tidaknya terbit berlogo akreditasi keputusan Manajer
     * Teknis. Kapasitas yang membuat master `#N/A` tidak lewat sini; titiknya
     * sudah ditahan [hitungPerGrup] dan alasannya muncul per titik.
     *
     * @param  array<string, mixed>  $blok
     * @return array{kode: string, pesan: string}|null
     */
    private function peringatanKapasitasDiLuarLampiran(CalibrationSession $sesi, array $blok): ?array
    {
        $kapasitas = $blok['kapasitas_ml'] ?? null;

        if ($sesi->equipment === null || ! is_numeric($kapasitas)) {
            return null;
        }

        $kapasitas = (float) $kapasitas;
        $pita = $this->pitaKemampuan($sesi->equipment);
        $nominal = self::nominalPita($pita);

        if ($nominal === [] || $this->alasanKapasitasNaMaster($pita, $kapasitas) !== null) {
            return null;
        }

        $terkecil = min($nominal);
        $terbesar = max($nominal);

        if ($kapasitas >= $terkecil && $kapasitas <= $terbesar) {
            return null;
        }

        return [
            'kode' => 'volumetric_kapasitas_di_luar_lampiran',
            'pesan' => sprintf(
                'Kapasitas %.12g mL di luar nominal lampiran akreditasi %s (%.12g sampai %.12g mL). Lantai CMC '
                .'tetap memakai pita terdekat seperti workbook master; boleh tidaknya terbit berlogo akreditasi '
                .'diputuskan Manajer Teknis.',
                $kapasitas, $this->namaAlatKemampuan(), $terkecil, $terbesar,
            ),
        ];
    }

    /**
     * `true` bila indeks CMC jenis ini di workbook master punya sel KOSONG di
     * bawah baris terisi. Sel kosong dibaca 0 oleh `ABS(Index - kapasitas)`,
     * jadi kapasitas di bawah separuh nominal terkecil memilih sel kosong dan
     * `PERHITUNGAN U95%!J49` jadi `#N/A` (B10-2). Bawaan `false`: hanya jenis
     * yang dibuktikan dari workbook yang menimpanya.
     */
    protected function indeksCmcMasterBerselKosong(): bool
    {
        return false;
    }

    /**
     * Sel U95 di sheet SERTIFIKAT master yang ikut `#N/A` bila [indeksCmcMasterBerselKosong]
     * berlaku, hanya untuk teks alasan. Graduated (Buret, Gelas Ukur) `Q26`; Picnometer
     * (master Fixed Volumetric 2026) menimpanya.
     */
    protected function selU95SertifikatMaster(): string
    {
        return 'Q26';
    }

    /**
     * Alasan penahanan B10-2, atau `null` bila master tetap berangka.
     *
     * Syarat `#N/A` master: kapasitas < nominal terkecil / 2. Tepat di separuh
     * jaraknya seri, dan `MATCH(..., 0)` mengambil baris terisi yang lebih dulu
     * (Buret 12,5 mL tetap pita 25). Terbukti hitung ulang Excel 16
     * (`sidik-dokumentasi/2026-12-03/olah-data/PARITAS-PR324.md` §2).
     *
     * @param  Collection<int, CalibrationCapability>  $pita
     */
    private function alasanKapasitasNaMaster(Collection $pita, float $kapasitas): ?string
    {
        if (! $this->indeksCmcMasterBerselKosong()) {
            return null;
        }

        $nominal = self::nominalPita($pita);

        if ($nominal === []) {
            return null;
        }

        $terkecil = min($nominal);

        if ($kapasitas >= $terkecil / 2) {
            return null;
        }

        return sprintf(
            'Kapasitas %.12g mL di bawah separuh nominal CMC terkecil %s (%.12g mL / 2 = %.12g mL). Di workbook '
            .'master kapasitas ini memilih sel indeks kosong, sehingga `PERHITUNGAN U95%%!J49` (CMC), `J50`, dan '
            .'`SERTIFIKAT!%s` bernilai #N/A. U95 tidak diterbitkan dan pita %.12g mL tidak dipakai diam-diam; '
            .'keputusan pita atau penolakan ada di Manajer Teknis (B10-2).',
            $kapasitas, $this->namaAlatKemampuan(), $terkecil, $terkecil / 2, $this->selU95SertifikatMaster(), $terkecil,
        );
    }

    /**
     * Nominal (`range_max`) baris CMC yang dipakai [cmcTerdekat] — baris tanpa
     * nominal atau tanpa CMC dilewati di sana, jadi di sini juga.
     *
     * @param  Collection<int, CalibrationCapability>  $pita
     * @return list<float>
     */
    private static function nominalPita(Collection $pita): array
    {
        $nominal = [];

        foreach ($pita as $p) {
            if ($p->range_max !== null && $p->ketidakpastian_terbaik !== null) {
                $nominal[] = (float) $p->range_max;
            }
        }

        return $nominal;
    }

    /**
     * ALASAN titik yang punya pembacaan tapi tidak punya baris hitungan.
     *
     * Sesi Volumetric bisa tersimpan (201) dengan nol baris hitungan — mis.
     * alat berkemampuan "Pipet Ukur" (berskala) dengan satu titik, atau
     * resolusi yang belum diisi. `CalibrationValidator` sudah menahannya
     * (`titik_kosong` / `titik_tidak_terhitung`), tapi kalimat di sana sebab
     * umum ("pengulangan kurang, standar belum kebaca") yang bukan sebab di
     * alat ini. Di sini sesinya dihitung ulang dari baris mentah lewat
     * [hitungPerGrup] — pintu yang sama dengan jalur simpan — dan alasan
     * aslinya diteruskan apa adanya, pola Sieve/Hydrometer.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    private function peringatanTitikBelumDihitung(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        if ($alat === null) {
            return [];
        }

        $terhitung = $sesi->uncertaintyCalculations->pluck('titik_ke')->map(static fn ($k): int => (int) $k)->all();
        $mentah = $sesi->rawMeasurements
            ->where('tahap', 'sesudah_adjustment')
            ->groupBy('titik_ke');

        // SELURUH titik ikut dihitung ulang, bukan cuma yang hilang: budget
        // Graduated satu untuk semua titik, jadi alasan titik yang hilang baru
        // benar kalau tetangganya ikut. Yang dilaporkan tetap yang hilang saja.
        $hilang = $mentah->keys()
            ->map(static fn ($ke): int => (int) $ke)
            ->reject(static fn (int $ke): bool => in_array($ke, $terhitung, true))
            ->values()
            ->all();

        if ($hilang === []) {
            return [];
        }

        $konteksSesi = [
            'spesifikasi_alat' => $sesi->spesifikasi_alat ?? [],
            'suhu_awal' => $sesi->suhu_awal,
            'suhu_akhir' => $sesi->suhu_akhir,
            'kelembaban_awal' => $sesi->kelembaban_awal,
            'kelembaban_akhir' => $sesi->kelembaban_akhir,
            'tekanan_awal' => $sesi->tekanan_awal,
            'tekanan_akhir' => $sesi->tekanan_akhir,
        ];

        $titik = $mentah->map(static fn ($baris, $ke): array => [
            'titik_ke' => (int) $ke,
            'titik_ukur' => (float) ($baris->first()?->titik_ukur ?? 0.0),
            'pembacaan' => [],
            'standard' => null,
            'konteks' => [...M::dari($baris), ...$konteksSesi],
        ])->values()->all();

        $peringatan = [];

        foreach ($this->hitungPerGrup($titik, $alat)['belum_dihitung'] ?? [] as $b) {
            if (! in_array((int) $b['titik_ke'], $hilang, true)) {
                continue;
            }

            $peringatan[] = [
                'kode' => 'volumetric_titik_belum_dihitung',
                'pesan' => sprintf('Titik ke-%d tidak terhitung: %s', $b['titik_ke'], $b['alasan']),
            ];
        }

        return $peringatan;
    }

    /**
     * Ringkasan budget di bentuk lembar. Bawaan: workbook master 2026
     * (delapan komponen). Profil Rev.7 menimpanya — lihat
     * [FixedVolumetricGlasswareRev7Profile].
     *
     * @return array{tersedia: bool, sumber: string, catatan: string}
     */
    protected function budgetKetidakpastianLembar(): array
    {
        return [
            'tersedia' => true,
            'sumber' => 'Master Olah Data Volumetric Glassware 2026 (Fixed & Graduated, .xlsm)',
            'catatan' => 'Delapan komponen dalam mL, k dari t-Student (v_eff dipotong ke bawah), lantai '
                .'CMC dari lampiran akreditasi pada kapasitas alat, dan satu U95 untuk seluruh titik. '
                .'Sesi dengan kelas selain A/B, neraca yang bukan milik lembarnya, atau kondisi '
                .'lingkungan tak lengkap TIDAK diterbitkan.',
        ];
    }

    /**
     * Parameter hitung yang menimpa `VolumetricGlasswareCalculator::parameterBawaan()`.
     * Bawaan kosong — angka profil lama tidak bergeser. Labu Ukur & Pipet
     * Volume mengoper `parameterRev7()` (keputusan pemilik 8 Okt 2026).
     *
     * @return array<string, mixed>
     */
    protected function parameterHitung(): array
    {
        return [];
    }

    /**
     * Kapasitas untuk lantai CMC. Bawaan: wajib diisi di blok sesi.
     *
     * @param  array<string, mixed>  $blok
     * @param  list<array{nominal: float}>  $masukan
     */
    protected function kapasitasUntukCmc(array $blok, array $masukan): ?float
    {
        return $blok['kapasitas_ml'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $h
     * @param  array<string, mixed>  $praolah
     * @param  array{cmc: float, nominal: float}|null  $cmc
     * @return list<array<string, mixed>>
     */
    private function jejakAudit(array $h, array $praolah, float $uHitung, float $u95, ?array $cmc, float $kapasitas): array
    {
        $budget = array_map(fn (array $k): array => $this->barisAudit([
            'sumber' => 'volumetric_'.strtolower(str_replace(' ', '_', $k['nama'])),
            'keterangan' => sprintf('%s — U %.12g ÷ %.12g', $k['nama'], $k['u_diperluas'], $k['pembagi']),
            'distribusi' => match (true) {
                $k['pembagi'] == 1.0 => 'normal (tipe A)',
                $k['pembagi'] == 2.0 => 'normal',
                default => 'rectangular',
            },
            'u' => $k['u'],
            'ci' => $k['ci'],
            'vi' => $k['vi'],
        ]), $h['komponen_budget']);

        // WAJIB — `CalibrationValidator::cmcTitik()` mencarinya untuk gerbang
        // `u95_meledak_dari_cmc`.
        $budget[] = $this->barisPerbandinganCmc($uHitung, $cmc['cmc'] ?? null, self::SATUAN);

        foreach ($this->catatanAudit($h, $uHitung) as $c) {
            $budget[] = [
                'sumber' => $c['kode'],
                'keterangan' => $c['pesan'],
                'distribusi' => '-',
                'nilai' => $c['nilai'],
                'u_baku' => 0.0,
                'ci' => 0.0,
                'kontribusi' => 0.0,
                'satuan' => self::SATUAN,
            ];
        }

        // Enam bacaan suhu (awal & akhir per ulangan): keenam suhu terkoreksi
        // ikut tertulis, bukan cuma rata-rata per ulangannya — `O35`/`P35`
        // membaca bacaan, bukan rata-rata. Tiga bacaan: kalimatnya tetap.
        $suhuBacaan = $h['suhu_terkoreksi_per_bacaan'] ?? [];
        $suhuJejak = count($suhuBacaan) === VolumetricGlasswareCalculator::BACAAN_SUHU_AWAL_AKHIR
            ? self::deret($suhuBacaan).' (awal & akhir X1–X3; per ulangan '.self::deret($h['suhu_terkoreksi_per_ulangan']).')'
            : self::deret($h['suhu_terkoreksi_per_ulangan']);

        $budget[] = [
            'sumber' => 'jejak_titik',
            'keterangan' => sprintf(
                'ρ udara %.12g g/mL (T %.12g °C · RH %.12g %% · P %.12g hPa) · kelas %s γ %.12g /°C · '
                .'neraca %s (u timbang %.12g g) · massa per ulangan %s g · suhu terkoreksi %s °C · '
                .'ρ air per ulangan %s g/mL · V20 per ulangan %s mL · lantai CMC %s pada kapasitas %.12g mL · '
                .'U95%% terbit %.12g mL',
                $praolah['rho_udara'], $praolah['suhu_ruang'], $praolah['kelembaban'], $praolah['tekanan'],
                $praolah['kelas'], $praolah['gamma'], $praolah['neraca']['nama'], $praolah['u_timbang'],
                self::deret($h['massa_per_ulangan']), $suhuJejak,
                self::deret($h['rho_air_per_ulangan']), self::deret($h['v20_per_ulangan']),
                $cmc === null ? 'tidak ada (di luar lampiran)' : sprintf('%.12g (baris %.12g mL)', $cmc['cmc'], $cmc['nominal']),
                $kapasitas, $u95,
            ),
            'distribusi' => 'jejak',
            'nilai' => null,
            'u_baku' => 0.0,
            'ci' => 0.0,
            'kontribusi' => 0.0,
            'satuan' => self::SATUAN,
        ];

        return $budget;
    }

    /**
     * Semua baris CMC alat ini dari lampiran akreditasi (`calibration_capabilities`).
     *
     * @return Collection<int, CalibrationCapability>
     */
    private function pitaKemampuan(Equipment $equipment): Collection
    {
        return CalibrationCapability::query()
            ->where('nama_alat', $this->namaAlatKemampuan())
            ->when(
                $equipment->equipment_category_id !== null,
                fn ($q) => $q->where('equipment_category_id', $equipment->equipment_category_id),
            )
            ->when(
                $equipment->organization_id !== null,
                fn ($q) => $q->milikOrganisasi($equipment->organization_id),
            )
            ->orderBy('range_max')
            ->get();
    }

    /**
     * Baris CMC dengan nominal (`range_max`) TERDEKAT ke kapasitas; seri →
     * yang pertama (terkecil). Meniru `INDEX/MATCH(MIN(ABS(...)))` master dan
     * [TabelStandarVolumetric::cmc].
     *
     * @param  Collection<int, CalibrationCapability>  $pita
     * @return array{cmc: float, nominal: float}|null
     */
    private function cmcTerdekat(Collection $pita, float $kapasitas): ?array
    {
        $terpilih = null;
        $jarakTerkecil = INF;

        foreach ($pita as $p) {
            if ($p->range_max === null || $p->ketidakpastian_terbaik === null) {
                continue;
            }

            $jarak = abs((float) $p->range_max - $kapasitas);
            if ($jarak < $jarakTerkecil) {
                $jarakTerkecil = $jarak;
                $terpilih = ['cmc' => (float) $p->ketidakpastian_terbaik, 'nominal' => (float) $p->range_max];
            }
        }

        return $terpilih;
    }

    /** @param  list<float>  $x */
    private static function deret(array $x): string
    {
        return implode(' · ', array_map(static fn (float $v): string => sprintf('%.12g', $v), $x));
    }

    /** @return array<string, mixed> */
    private function bagianIdentitas(): array
    {
        $kunci = 'spesifikasi_alat.'.M::KUNCI_SESI;
        $neraca = array_map(
            static fn (array $n): array => ['nilai' => $n['nama'], 'label' => $n['nama'].' ('.$n['merk_type'].')'],
            (new TabelStandarVolumetric)->semuaNeraca($this->keluarga()),
        );

        return [
            'kode' => 'identitas_alat',
            'halaman' => 1,
            'judul' => 'Equipment',
            'field' => [
                $this->field('equipment_id', 'Pilih Alat', 'pilihan', sumber: 'master_alat'),
                $this->field('equipment.nama_alat', 'Name', 'teks', sumber: 'otomatis'),
                $this->field("{$kunci}.kapasitas_ml", 'Capacity', 'angka', satuan: self::SATUAN),
                ...$this->fieldKeluarga($kunci),
                // Dropdown, bukan teks bebas: kelas selain A/B tidak punya γ,
                // dan γ yang salah menggeser seluruh V20 tanpa error.
                $this->field("{$kunci}.kelas", 'Class', 'pilihan', pilihan: [
                    ['nilai' => 'A', 'label' => 'Class A'],
                    ['nilai' => 'B', 'label' => 'Class B'],
                ]),
                $this->field("{$kunci}.toleransi_ml", 'Tolerance (±)', 'angka', satuan: self::SATUAN),
                // Neraca PER KELUARGA — neraca ketiga beda fisik (Fujitsu di
                // Fixed, Precisa di Graduated).
                $this->field("{$kunci}.neraca", 'Balance Used', 'pilihan', pilihan: $neraca),
                $this->field('tanggal_terima', 'Received Date', 'tanggal'),
                $this->field('tanggal_kalibrasi', 'Calibration Date', 'tanggal'),
                $this->field('alat_merk', 'Manufacture', 'teks'),
                $this->field('alat_model', 'Model/Type', 'teks'),
                $this->field('alat_serial_number', 'Serial Number', 'teks'),
                $this->field('suhu_awal', 'Env. Condition — First (°C)', 'angka', satuan: '°C'),
                $this->field('suhu_akhir', 'Env. Condition — End (°C)', 'angka', satuan: '°C'),
                $this->field('kelembaban_awal', 'Env. Condition — First (%RH)', 'angka', satuan: '%RH'),
                $this->field('kelembaban_akhir', 'Env. Condition — End (%RH)', 'angka', satuan: '%RH'),
                // Tidak tercetak di kertas Rev.4, tapi densitas udara butuh.
                $this->field('tekanan_awal', 'Tekanan Udara — awal', 'angka', satuan: 'hPa'),
                $this->field('tekanan_akhir', 'Tekanan Udara — akhir', 'angka', satuan: 'hPa'),
                $this->field('lokasi', 'Location', 'pilihan', pilihan: [
                    ['nilai' => 'lab', 'label' => 'Inlab'],
                    ['nilai' => 'onsite', 'label' => 'Insitu'],
                ]),
                $this->field(
                    'room_id', 'Ruangan (Inlab)', 'pilihan',
                    sumber: 'master_ruangan', tampilKalau: self::TAMPIL_KALAU_INLAB,
                ),
                $this->field(
                    'lokasi_nama', 'Nama Tempat (Insitu)', 'teks',
                    tampilKalau: self::TAMPIL_KALAU_INSITU,
                ),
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
                $this->field('pemilik_nama', 'Name', 'teks'),
                $this->field('pemilik_alamat', 'Address', 'teks_panjang'),
                $this->field('nomor_order', 'Order Number', 'teks'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function bagianStandard(): array
    {
        return [
            'kode' => 'usage_check',
            'halaman' => 1,
            'judul' => 'Standar Used',
            // `static::` — profil Rev.7 menimpa daftarnya (neraca Fujitsu &
            // termometer standar workbook).
            'baris' => static::STANDARD_TERCETAK,
            'field' => [
                $this->field('standar_dicek.*.dipakai', 'Usage Check', 'centang'),
                $this->field('standar_dicek.*.keterangan', 'Keterangan', 'teks'),
            ],
        ];
    }

    /**
     * Tiga tabel yang barisnya SINKRON: kolom ke-n ketiganya merujuk titik
     * yang sama. Pola persis `HydrometerProfile::bagianMeasurement()` —
     * `offset_kunci` beda per tabel supaya HP tidak berbagi kotak isian, dan
     * `simpan_ke` bernama supaya ketiga deret sampai server terpisah.
     *
     * @return array<string, mixed>
     */
    private function bagianMeasurement(): array
    {
        $jumlahTitik = VolumetricGlasswareCalculator::TITIK_MAKS[$this->keluarga()];
        $baris = static fn (string $satuan, int $desimal): array => array_map(
            static fn (int $n): array => [
                'nomor' => $n,
                // `null` membuka kotak Nominal untuk diketik — kertasnya
                // membiarkan kolom itu kosong. Baris tanpa nominal ditahan HP.
                'titik_ukur' => null,
                'label' => 'Titik '.$n,
                'satuan' => $satuan,
                'desimal' => $desimal,
            ],
            range(1, $jumlahTitik),
        );

        $tabel = static fn (string $grup, int $offset, string $judul, string $satuan, string $label, string $ulang, int $desimal): array => [
            'tahap' => 'sesudah_adjustment',
            'grup' => $grup,
            'offset_kunci' => $offset,
            'judul' => $judul,
            'satuan' => $satuan,
            'judul_nilai' => 'Nominal (mL)',
            'judul_pengulangan' => $ulang,
            'titik_bisa_diubah' => false,
            'simpan_ke' => 'measurements[].'.$grup,
            'baris' => $baris($satuan, $desimal),
            'kolom' => [['kode' => 'pembacaan', 'label' => $label, 'tipe' => 'angka', 'satuan' => $satuan]],
            'pengulangan' => range(1, self::PENGULANGAN),
        ];

        $tabelSuhu = $tabel(M::PERAN_SUHU, 3000, 'c. Temperature of Destillate Water (°C)', M::SATUAN_SUHU, 'Suhu', 'Baca ke', 1);

        // Rev.7 (Labu Ukur & Pipet Volume): enam kotak — awal & akhir tiap
        // ulangan, `INPUT DATA!H39:M39`. Urutan kotak = urutan `vol_suhu` yang
        // dikirim, dan labelnya lewat `pengulangan_arah` (sudah dibaca HP ke
        // kepala kolom), jadi HP tidak perlu menurunkan arti dari nomor.
        if ($this->suhuAwalAkhir()) {
            $tabelSuhu['pengulangan'] = range(1, VolumetricGlasswareCalculator::BACAAN_SUHU_AWAL_AKHIR);
            $tabelSuhu['pengulangan_arah'] = array_map(
                static fn (int $i): array => ['ke' => $i + 1, 'label' => M::LABEL_KOTAK_SUHU[$i]],
                range(0, VolumetricGlasswareCalculator::BACAAN_SUHU_AWAL_AKHIR - 1),
            );
        }

        return [
            'kode' => 'hasil',
            'halaman' => 1,
            'judul' => 'Measurement',
            'field' => [],
            'tabel' => [
                $tabel(M::PERAN_KOSONG, 1000, 'a. Empty Container Weight (g)', M::SATUAN_MASSA, 'Berat Kosong', 'Timbang ke', 4),
                $tabel(M::PERAN_ISI, 2000, 'b. Weight of Contents (g)', M::SATUAN_MASSA, 'Berat Isi', 'Timbang ke', 4),
                $tabelSuhu,
            ],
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
                $this->field('catatan_teknisi', 'Note', 'teks_panjang'),
                $this->field('teknisi.nama', 'Calibrated by', 'teks', sumber: 'otomatis'),
                $this->field('reviewer.nama', 'Checked by', 'teks', sumber: 'otomatis'),
            ],
        ];
    }

    private function kalk(): VolumetricGlasswareCalculator
    {
        return $this->kalk ??= new VolumetricGlasswareCalculator;
    }
}
