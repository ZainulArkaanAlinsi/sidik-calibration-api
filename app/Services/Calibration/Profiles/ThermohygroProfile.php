<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\Standard;
use App\Services\Calibration\TabelKalibratorSuhu3Alat;
use App\Services\Calibration\ThermohygroCalculator;
use App\Support\Angka;
use App\Support\PasanganStandarUutMentah;
use App\Support\TataLetakSertifikat;
use Carbon\Carbon;

/**
 * Profil **Thermohygrometer** (alat ke-20) — lampiran akreditasi LK-285-IDN
 * "Suhu dan Kelembapan" no. 11, metode
 * `SIDIK-IK-CAL-0518_Rev.4 (Perbandingan langsung)`.
 *
 * Master: `Master_Olah_Data_Suhu__Kelembapan.xlsm`, sesi **0312-CAL-624**
 * (order 2406.25.AR, PT Perkebunan Contoh Lestari, NOKLEAD NK5253 s/n TR-001,
 * 2 Juli 2024).
 *
 * ## Alat yang dikalibrasi lab, dan alat yang dipakai lab
 *
 * Kebetulan yang perlu ditulis supaya tidak jadi kekeliruan: unit `TH-1`…`TH-7`
 * yang muncul di dropdown "Environmental Meter Used" di SELURUH lembar kerja
 * repo ini juga thermohygrometer. Bedanya peran, bukan jenis — di lembar lain
 * mereka ALAT UKUR KONDISI RUANGAN (`standards.parameter_kondisi` terisi), di
 * lembar ini yang seperti mereka justru UUT-nya.
 *
 * Karena itu profil ini tetap punya kotak "Environmental Meter Used" sendiri:
 * sesi thermohygro juga dikerjakan di ruangan yang suhunya perlu dicatat, dan
 * yang mencatatnya unit TH lab — bukan UUT yang sedang diperiksa.
 *
 * ## Dua parameter, TIGA budget
 *
 * Satu-satunya alat suhu berparameter dua (°C dan %RH), dan kelembapannya
 * dikalibrasi di DUA chamber karena satu chamber tidak menjangkau seluruh
 * rentang. Uraian lengkapnya — berikut apa yang rusak kalau ketiganya
 * digabung — ada di [ThermohygroCalculator].
 *
 * Chamber TIDAK dipilih teknisi: dia diturunkan dari set point
 * ([ThermohygroCalculator::chamberUntuk]). Yang menentukan kemampuan fisik
 * chamber-nya, dan satu sesi memakai dua-duanya sekaligus — jadi tidak ada satu
 * nilai per sesi yang bisa benar.
 *
 * ## `suhu_ketidakpastian` & `kelembaban_ketidakpastian` akhirnya punya isi
 *
 * Dua kolom itu sudah lama ada di `calibration_sessions` dan selama ini diisi
 * U95 KONDISI LINGKUNGAN (koreksi thermohygro ruangan) di alat lain. Di alat
 * ini artinya bertabrakan: U95 hasil kalibrasinya sendiri juga suhu &
 * kelembapan. Yang tersimpan di dua kolom itu tetap **kondisi lingkungan**,
 * sama seperti 19 alat lain; U95 hasil kalibrasi tinggal di
 * `uncertainty_calculations` per titik seperti biasa. Menukarnya akan membuat
 * satu sesi melaporkan ketidakpastian ruangan sebagai ketidakpastian alat.
 *
 * @see ThermohygroCalculator
 * @see TabelKalibratorSuhu3Alat
 * @see docs/pertanyaan-lab-suhu-3alat.md
 */
class ThermohygroProfile extends ProfilSuhuPasangan
{
    use BentukSertifikatSuhu;

    /**
     * Nomor formulir lembar kerja, dari kertasnya sendiri — dan SATU-SATUNYA
     * dari sebelas formulir yang nomor revisinya BERSELISIH dengan dirinya.
     *
     * Kaki halaman dokumennya menulis `SIDIK-FM-CAL-0525`, **`Revise : 2`**.
     * Nama berkasnya menulis **`Rev.3`**. Sepuluh formulir lain yang diperiksa
     * hari yang sama cocok antara nama berkas dan kaki halamannya; cuma yang ini
     * yang tidak.
     *
     * Yang dipakai **Rev.2**, yaitu yang dinyatakan DI DALAM dokumen
     * terkendalinya. Alasannya bukan selera: nomor revisi yang dicetak di lembar
     * kerja ikut diaudit, dan mengklaim revisi yang tidak bisa dibuktikan dari
     * isi dokumennya sendiri lebih berisiko daripada mengutip yang tertulis.
     * Kalau ternyata lab sudah menerbitkan Rev.3 dan kaki halamannya yang lupa
     * diperbarui, yang perlu diganti satu baris ini. Diangkat sebagai pertanyaan
     * lab di `docs/pertanyaan-lab-suhu-3alat.md`.
     */
    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0525_Rev.2';

    /** `DATABASE!C87`, dan cocok dengan lampiran akreditasi no. 11. */
    public const KODE_METODE = 'SIDIK-IK-CAL-0518_Rev.4';

    public const SATUAN_SUHU = '°C';

    public const SATUAN_RH = '%RH';

    public const NOMOR_LINGKUP = 'LK-285-IDN';

    /**
     * Titik awal layar suhu — lima titik sesi master, sama dengan rentang
     * akreditasi 15…50 °C.
     *
     * @var list<float>
     */
    public const TITIK_SUHU = [15.0, 25.0, 35.0, 45.0, 50.0];

    /**
     * Titik awal layar kelembapan — lima titik sesi master, dua di antaranya
     * (30 & 49 %RH) jatuh ke chamber GEA dan tiga sisanya ke Biobase.
     *
     * @var list<float>
     */
    public const TITIK_RH = [30.0, 49.0, 50.0, 70.0, 90.0];

    /**
     * Kepala kolom pengulangan seperti TERCETAK di FM-0525: `STD1`…`STD5` di
     * tabel Pembacaan Standard, `UUT1`…`UUT5` di tabel alat yang dikalibrasi.
     *
     * Kertasnya menulis kolom pertama "STD 1" (berspasi) dan sisanya "STD2"…
     * — spasi itu salah ketik, tidak disalin. Cuma label: nomor ulangan (`ke`)
     * yang jadi kunci sel.
     */
    public const LABEL_STD = ['STD1', 'STD2', 'STD3', 'STD4', 'STD5'];

    public const LABEL_UUT = ['UUT1', 'UUT2', 'UUT3', 'UUT4', 'UUT5'];

    /** `SERTIFIKAT!B71` — satu standar, dan cuma satu. */
    public const STANDARD_TERCETAK = [
        ['label' => 'Temperature Humidity Meter', 'cocok' => ['Temperature Humidity Meter', '201701023483']],
    ];

    private ?ThermohygroCalculator $kalkulator = null;

    public function __construct(private readonly TabelKalibratorSuhu3Alat $tabel = new TabelKalibratorSuhu3Alat) {}

    public function kode(): string
    {
        return 'thermohygro';
    }

    /** Ejaan PERSIS lampiran akreditasi no. 11. */
    public function namaAlatKemampuan(): string
    {
        return 'Thermohygrometer';
    }

    /**
     * Ejaan yang beredar di kertas & di mulut teknisi.
     *
     * `Thermohygro` sengaja ikut walau pendek: dia sudah dipakai sebagai nama
     * unit standar lab (TH-1…TH-7) di seluruh repo, jadi kalau tidak
     * didaftarkan, alat pelanggan bernama "Thermohygro Digital" tidak ketemu
     * profil ini dan jatuh ke pH tanpa error.
     *
     * **`Hydrometer` SENGAJA tidak didaftarkan, walau kelihatan sekeluarga.**
     * Sempat masuk daftar ini dan langsung ditangkap
     * `ProfilDariNamaAlatTest::test_nama_alat_generik_balik_null`. Hydrometer
     * itu alat DENSITAS (kelompok "Densitas" di lampiran akreditasi, satuan
     * g/mL · °Brix · °Baumé) — bukan kelembapan. Pencocokan registry menerima
     * kunci yang nempel di TENGAH nama, jadi alias itu akan menyeret tiap
     * "Hydrometer …" pelanggan ke lembar thermohygro: teknisi mengisi tabel
     * suhu & %RH untuk alat yang mengukur berat jenis, dan U95 yang terbit
     * lantainya CMC kelembapan 4,8 %RH. Nol error di sepanjang jalur itu.
     *
     * @return list<string>
     */
    public function aliasNama(): array
    {
        return ['Thermohygro', 'Thermohygrometer Digital', 'Termohigrometer'];
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_THERMOHYGRO;
    }

    /**
     * Besaran utamanya suhu — itu yang dipakai penomoran sertifikat & filter
     * daftar. Parameter keduanya (%RH) tinggal di tiap titik lewat
     * [satuanTitik].
     */
    public function besaran(): string
    {
        return 'suhu';
    }

    /**
     * Satuan per TITIK, bukan per alat — satu-satunya profil yang begitu.
     *
     * Yang membedakan titik suhu dari titik kelembapan: `parameter` di konteks
     * titiknya. Waktu bentuk lembar kerja digambar, tabel suhu & tabel
     * kelembapan sudah membawa satuannya masing-masing, jadi method ini cuma
     * dipakai jalur yang cuma pegang angka.
     *
     * Rentang akreditasi suhu 15…50 °C dan kelembapan 30…90 %RH tidak
     * bertumpuk, jadi ambang di 90 aman: titik ≤ 90 yang berasal dari tabel
     * kelembapan tetap dikenali lewat konteksnya.
     */
    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        return self::SATUAN_SUHU;
    }

    /** Kolom standar & koreksi DUA desimal (`SERTIFIKAT!E22`/`N22` format `0.00`). */
    public function desimalSertifikat(): ?int
    {
        return 2;
    }

    /** `U95` SATU desimal (`SERTIFIKAT!M29` & `U22` format `0.0`). */
    public function desimalU95(): ?int
    {
        return 1;
    }

    /**
     * Bentuk lembar SERTIFIKAT master `154` (K-50-15), sejauh yang bisa
     * dinyatakan profil:
     *
     * - label lingkungan `Environmental Condition` (`L13`);
     * - kolom `Standard Reading | Unit Under Test | Correction | Uncertainty
     *   95% ±` (`E20:U20`), satuan di baris sendiri (`E21:N21`, sel U95
     *   kosong), U95 sebagai KOLOM yang digabung (`U22`; baris ringkas
     *   `E29:M29` disembunyikan master);
     * - Standard used tanpa titik dua (`I70:Q70`); `Issuance Date :` (`B74`)
     *   = bawaan.
     *
     * - seksi `1. Temperature` / `2. Humidity` (`E19`/`E32`), masing-masing
     *   tabel sendiri bersatuan `(oC)` / `(%RH)` (`E21`/`E34`): remark &
     *   satuan per titik dari parameter titiknya ([satuanTitikSesi],
     *   [remarkTitikSesi]).
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        $induk = parent::tataLetakSertifikat($sesi);

        return [
            ...$induk,
            'kepala' => self::labelKepala($induk['kepala'], 'env_condition', 'Environmental Condition'),
            'kolom_hasil' => [
                ['kolom' => 'standar', 'judul' => 'Standard Reading'],
                ['kolom' => 'uut', 'judul' => 'Unit Under Test'],
                ['kolom' => 'koreksi', 'judul' => 'Correction'],
                ['kolom' => 'u95', 'judul' => self::LABEL_U95_SUHU, 'satuan' => '', 'gabung' => true],
            ],
            'kolom_standar_digunakan' => self::kolomStandarSuhuMaster(),
            // B1 / R7: dua baris Capacity/Graduation (°C, %RH).
            'kapasitas_master' => ['graduasi' => 'baris'],
        ];
    }

    /**
     * Capacity/Graduation master `SERTIFIKAT!F14:J15` (dua baris):
     * `-10 - 60 oC / 0.1 oC` (`INPUT DATA!E15`/`E16`) dan
     * `10 - 95 %RH / 1 %RH` (`E18`/`E19`). Dibaca dari isian teknisi
     * `spesifikasi_alat.kapasitas`, `.resolusi`, `.kapasitas_kelembaban`,
     * `.resolusi_kelembaban` — kotak Kapasitas/Resolusi Temp. dan Humi. di
     * lembar kerja. Salah satu kosong = bentuk lama, tidak ditebak.
     *
     * @return list<string>|null
     */
    public function kapasitasBarisMaster(CalibrationSession $sesi): ?array
    {
        $spek = is_array($sesi->spesifikasi_alat) ? $sesi->spesifikasi_alat : [];

        foreach (['kapasitas', 'resolusi', 'kapasitas_kelembaban', 'resolusi_kelembaban'] as $k) {
            if (! is_scalar($spek[$k] ?? null) || trim((string) $spek[$k]) === '') {
                return null;
            }
        }

        return [
            $this->barisKapasitas((string) $spek['kapasitas'], self::SATUAN_SUHU, (string) $spek['resolusi']),
            $this->barisKapasitas((string) $spek['kapasitas_kelembaban'], self::SATUAN_RH, (string) $spek['resolusi_kelembaban']),
        ];
    }

    /**
     * Format sel: Standard & Correction `0.00` (`E22`/`N22`, `E35`/`N35`),
     * U95 `0.0` (`U22`, `U35`), `k` `0` (`T30`). UUT ikut parameter: suhu
     * `0.0` (`K22`), %RH `0` (`K35`) — `$satuan` = satuan cetak titik dari
     * [satuanTitikSesi].
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        return [
            'standar' => '0.00',
            'uut' => $satuan === self::SATUAN_RH ? '0' : '0.0',
            'koreksi' => '0.00',
            'u95' => '0.0',
            'k' => '0',
        ];
    }

    /**
     * Satuan cetak titik dari PARAMETER titiknya — baris mentah ber-satuan
     * `%RH` = kelembapan ([PasanganStandarUutMentah::dari], aturan yang sama
     * dengan jalur hitung). Master `154!E21` `(oC)`, `E34` `(%RH)`.
     */
    public function satuanTitikSesi(CalibrationSession $sesi, float $titikUkur, int $titikKe, ?Equipment $equipment = null): ?string
    {
        return $this->parameterTitik($sesi, $titikKe) === ThermohygroCalculator::PARAMETER_KELEMBABAN
            ? self::SATUAN_RH
            : self::SATUAN_SUHU;
    }

    /**
     * Baris `Uncertainty 95% ± <U95> %RH` di bawah tabel Humidity
     * (`SERTIFIKAT!E63`/`M63`/`N63`). Di master selnya RUSAK: `M63 = #REF!`
     * (kerusakan salin-tempel; padanan baris suhu `M29` =
     * `'PERHITUNGAN U95%'!AC32`, kelembapan `U35` = `'PERHITUNGAN U95%'!AC72`).
     * `#REF!` TIDAK dicetak; yang dicetak U95 kelembapan yang benar — angka
     * yang sama dengan kolom U95 tabel Humidity (`U35`), format `0.0` — dan
     * penyimpangannya tertulis di jejak sesi (`thermohygro_u95_rh_ref_rusak`,
     * [jejakAudit]). Perhitungan tidak disentuh.
     *
     * Dicetak sesudah SEMUA tabel (blok `bawah_hasil`), bukan di antara tabel
     * Humidity dan kalimat `k` seperti master.
     *
     * @return list<array<string, mixed>>
     */
    public function catatanSertifikat(CalibrationSession $sesi): array
    {
        $u95 = [];

        foreach ($sesi->uncertaintyCalculations->sortBy('titik_ke') as $titik) {
            if ($titik->ketidakpastian_diperluas === null
                || $this->parameterTitik($sesi, (int) $titik->titik_ke) !== ThermohygroCalculator::PARAMETER_KELEMBABAN) {
                continue;
            }

            $teks = Angka::keTitik(TataLetakSertifikat::formatAngka((float) $titik->ketidakpastian_diperluas, '0.0'));
            $u95[$teks] = ['Uncertainty 95% ±', $teks, self::SATUAN_RH];
        }

        return $u95 === [] ? [] : [[
            'posisi' => TataLetakSertifikat::POSISI_BAWAH_HASIL,
            'tabel' => array_values($u95),
        ]];
    }

    /** Judul seksi master: `1. Temperature` (`154!E19`), `2. Humidity` (`E32`). */
    public function remarkTitikSesi(CalibrationSession $sesi, int $titikKe, float $titikUkur): ?string
    {
        return $this->parameterTitik($sesi, $titikKe) === ThermohygroCalculator::PARAMETER_KELEMBABAN
            ? '2. Humidity'
            : '1. Temperature';
    }

    private function parameterTitik(CalibrationSession $sesi, int $titikKe): string
    {
        $baris = $sesi->rawMeasurements->filter(static fn ($b): bool => (int) $b->titik_ke === $titikKe);

        return PasanganStandarUutMentah::dari($baris)['parameter'] ?? ThermohygroCalculator::PARAMETER_SUHU;
    }

    /**
     * Hitung seluruh sesi: satu grup suhu + sampai dua grup kelembapan.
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
        $standar = $titik[0]['standard'] ?? null;

        if ($standar === null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(
                    static fn (array $t): array => [
                        'titik_ke' => (int) $t['titik_ke'],
                        'alasan' => 'Sesi ini belum menunjuk Temperature Humidity Meter standar. Koreksi & '
                            .'U95-nya diambil dari sertifikat standar itu.',
                    ],
                    $titik,
                ),
            ];
        }

        $kemampuan = [
            ThermohygroCalculator::PARAMETER_SUHU => $this->kemampuan($equipment, 'Suhu'),
            ThermohygroCalculator::PARAMETER_KELEMBABAN => $this->kemampuan($equipment, 'Kelembapan'),
        ];

        $kurang = [];

        foreach ($kemampuan as $parameter => $baris) {
            if ($baris === null) {
                $kurang[] = $parameter;
            }
        }

        if ($kurang !== []) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(
                    static fn (array $t): array => [
                        'titik_ke' => (int) $t['titik_ke'],
                        'alasan' => sprintf(
                            'Baris CMC Thermohygrometer parameter %s belum ada di master kemampuan kalibrasi — '
                            .'jalankan CalibrationCapabilitySeeder dulu.',
                            implode(' & ', $kurang),
                        ),
                    ],
                    $titik,
                ),
            ];
        }

        $resolusi = $this->resolusi($equipment);

        $masukan = array_map(
            static fn (array $t): array => [
                'parameter' => (string) ($t['konteks']['parameter'] ?? ThermohygroCalculator::PARAMETER_SUHU),
                'titik_ke' => (int) $t['titik_ke'],
                'titik_ukur' => (float) $t['titik_ukur'],
                'standar' => $t['konteks']['standar'] ?? [],
                'uut' => $t['konteks']['uut'] ?? [],
            ],
            $titik,
        );

        $hasil = ($this->kalkulator ??= new ThermohygroCalculator($this->tabel))->hitungSesi($masukan, [
            'resolusi_suhu' => $resolusi['suhu'],
            'resolusi_kelembaban' => $resolusi['kelembaban'],
            'cmc_suhu' => (float) $kemampuan[ThermohygroCalculator::PARAMETER_SUHU]->ketidakpastian_terbaik,
            'cmc_kelembaban' => (float) $kemampuan[ThermohygroCalculator::PARAMETER_KELEMBABAN]->ketidakpastian_terbaik,
        ]);

        $hitungan = [];

        foreach ($hasil['grup'] as $grup) {
            $hitungan = [...$hitungan, ...$this->barisHitungan($grup, $standar, $kemampuan[$grup['parameter']])];
        }

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $hasil['belum_dihitung']];
    }

    /**
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $peringatan = [];
        $spesifikasi = $sesi->getAttribute('spesifikasi_alat');
        $spesifikasi = is_array($spesifikasi) ? $spesifikasi : [];

        foreach ([
            'resolusi' => 'Resolusi Suhu',
            'resolusi_kelembaban' => 'Resolusi Humi.',
        ] as $kunci => $label) {
            $nilai = $spesifikasi[$kunci] ?? null;

            if (! is_numeric($nilai) || (float) $nilai <= 0.0) {
                $peringatan[] = [
                    'kode' => 'thermohygro_'.$kunci.'_kosong',
                    'pesan' => sprintf(
                        '%s belum diisi. Komponen `Readability` budget %s lahir dari situ; dikosongin, '
                        .'yang dipakai bawaan master (%s).',
                        $label,
                        $kunci === 'resolusi' ? 'suhu' : 'kelembapan',
                        $kunci === 'resolusi' ? '0,1 °C' : '1 %RH',
                    ),
                ];
            }
        }

        // Titik kelembapan yang jatuh persis di ambang dua chamber. Bukan error,
        // tapi teknisi perlu tahu chamber mana yang budget-nya kepakai.
        $ambang = ThermohygroCalculator::AMBANG_CHAMBER_RH;
        // Relasi dibaca sebagai PROPERTI (`->rawMeasurements`), bukan
        // dipanggil sebagai method (`->rawMeasurements()`), dan bedanya
        // bukan gaya. `HasOneOrMany::getResults()` memulangkan koleksi
        // kosong tanpa nembak database kalau kunci induknya null; method-nya
        // memulangkan query builder yang melewati penjaga itu, lalu jalan
        // dengan `where calibration_session_id is null`. Sesi yang belum
        // tersimpan — persis yang dipakai `PeringatanProfilBentukTest` —
        // bikin peringatan ini meledak, bukan pulang kosong.
        $diAmbang = $sesi->rawMeasurements
            ->where('peran_sensor', 'standar')
            ->pluck('titik_ukur')
            ->map(static fn ($v): float => (float) $v)
            ->unique()
            ->filter(static fn (float $t): bool => abs($t - $ambang) < 1e-9)
            ->values();

        if ($diAmbang->isNotEmpty()) {
            $peringatan[] = [
                'kode' => 'thermohygro_titik_di_ambang_chamber',
                'pesan' => sprintf(
                    'Titik %s %%RH persis di ambang dua chamber — yang dipakai budget chamber BIOBASE '
                    .'(rentang %s…90 %%RH). Kalau titik itu sebenarnya diukur di chamber GEA, stabilitas & '
                    .'homogenitas yang kepakai bukan milik chamber-nya.',
                    $diAmbang->implode(', '),
                    rtrim(rtrim(number_format($ambang, 1, ',', '.'), '0'), ','),
                ),
            ];
        }

        return $peringatan;
    }

    /**
     * @return list<array{titik: float, standar: list<string>}>
     */
    public function standarPerTitik(): array
    {
        return array_map(
            static fn (float $t): array => [
                'titik' => $t,
                'standar' => ['Temperature Humidity Meter', '201701023483'],
            ],
            [...self::TITIK_SUHU, ...self::TITIK_RH],
        );
    }

    /**
     * @return list<array{label: string, cocok: list<string>}>
     */
    protected function standardTercetak(): array
    {
        return self::STANDARD_TERCETAK;
    }

    /** Kop FM-0525 menulis "Standar : Temp. Humidity Meter"; kotaknya mengikuti aturan "Standar Used" (15 Des 2026). */
    protected function judulStandar(): string
    {
        return 'Standar Used';
    }

    /**
     * @return array<string, mixed>
     */
    protected function bentukLengkap(?Equipment $equipment): array
    {
        return [
            'kode_dokumen' => self::KODE_DOKUMEN,
            'kode_metode' => self::KODE_METODE,
            'judul' => 'Calibration Worksheet - Temperatur & Kelembapan (Thermohygro)',
            'jumlah_pengulangan' => self::PENGULANGAN,
            'larutan_standar' => self::TITIK_SUHU,
            'satuan' => self::SATUAN_SUHU,
            'satuan_suhu' => self::SATUAN_SUHU,
            // Lembar bersatuan CAMPUR — dan ini bukan penanda kosmetik.
            //
            // Tanpa kunci ini, layar teknisi memakai satuan LEMBAR (`°C`) untuk
            // seluruh baris, termasuk lima baris kelembapan. Yang terjadi bukan
            // label yang salah: `measurements[].satuan` ikut kekirim `°C` untuk
            // titik %RH, dan waktu sesi itu dikembalikan admin, kelima baris
            // kelembapan nggak bisa dibedakan lagi dari baris suhu — set point
            // `50` ada di dua-duanya.
            //
            // Mekanismenya yang sama dipakai Conductivity (µS/cm vs mS/cm) dan
            // Spectrophotometer (nm vs %T).
            'satuan_campuran' => true,
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Kolom yang belum bisa diisi di lapangan boleh dikosongin — lembar kerja '
                .'tetap bisa dikirim. Alat ini punya DUA parameter: suhu (°C) dan kelembapan (%RH), '
                .'masing-masing dengan tabel & U95 sendiri. Chamber kelembapan dipilih sistem dari set '
                .'point-nya: ≥ 50 %RH BIOBASE, < 50 %RH GEA.',
            // Urutan & tulisan ikut `SIDIK-FM-CAL-0525` (revisi tampilan 9 Okt
            // 2026). Lokasi pindah ke kop seperti di kertas, jadi bagian
            // PENGERJAAN yang dulu cuma memuat lokasi tidak ada lagi.
            //
            // Kertasnya menaruh TEMPERATURE dan HUMIDITY BERDAMPINGAN dalam satu
            // tabel per peran. Di sini tetap dua bagian (suhu, lalu kelembapan)
            // — menyandingkannya butuh widget HP baru, dan grup tabelnya kunci
            // sel OCR yang tidak boleh berubah.
            'bagian' => [
                ...$this->bagianUmumAtas([
                    $this->field('spesifikasi_alat.rentang_ukur', 'Rentang Ukur Temp.', 'teks', satuan: self::SATUAN_SUHU),
                    $this->field('spesifikasi_alat.kapasitas', 'Kapasitas Temp.', 'teks', satuan: self::SATUAN_SUHU),
                    $this->field('spesifikasi_alat.resolusi', 'Resolusi Temp.', 'angka', satuan: self::SATUAN_SUHU),
                    $this->field('spesifikasi_alat.rentang_ukur_kelembaban', 'Rentang Ukur Humi.', 'teks', satuan: self::SATUAN_RH),
                    $this->field('spesifikasi_alat.kapasitas_kelembaban', 'Kapasitas Humi.', 'teks', satuan: self::SATUAN_RH),
                    $this->field('spesifikasi_alat.resolusi_kelembaban', 'Resolusi Humi.', 'angka', satuan: self::SATUAN_RH),
                ]),
                [
                    'kode' => 'hasil_suhu',
                    'halaman' => 1,
                    'judul' => 'TEMPERATURE',
                    // Tampilan saja: satu kartu per set point, Standard & UUT
                    // berdampingan di layar lebar — kertas memasangkan STD 1-5
                    // dan UUT 1-5 per nomor (permintaan pemilik 5 Okt 2026).
                    'tampilan' => 'kartu_per_set_point',
                    'kartu_sejajar' => true,
                    'nominal_berbintang' => false,
                    'field' => [],
                    'tabel' => [
                        [
                            ...$this->tabelPembacaan(
                                'standar',
                                'Pembacaan Standard',
                                self::TITIK_SUHU,
                                self::SATUAN_SUHU,
                                'Data Kalibrasi/Ulangan (°C)',
                                grup: 'suhu_standar',
                                labelPengulangan: self::LABEL_STD,
                                judulNilai: 'Alat (°C)',
                            ),
                            'parameter' => ThermohygroCalculator::PARAMETER_SUHU,
                            // Bukan tulisan kertas — keterangan sistem. Suhu
                            // selalu dibaca di chamber BIOBASE; kelembapan
                            // dipilihkan per set point (`chamber_per_baris`).
                            'catatan' => 'Suhu dibaca di chamber BIOBASE.',
                        ],
                        [
                            ...$this->tabelPembacaan(
                                'uut',
                                'Pembacaan Alat yang Dikalibrasi',
                                self::TITIK_SUHU,
                                self::SATUAN_SUHU,
                                'Data Kalibrasi/Ulangan (°C)',
                                grup: 'suhu_uut',
                                labelPengulangan: self::LABEL_UUT,
                                judulNilai: 'Alat (°C)',
                            ),
                            'parameter' => ThermohygroCalculator::PARAMETER_SUHU,
                        ],
                    ],
                ],
                [
                    'kode' => 'hasil_kelembaban',
                    'halaman' => 1,
                    'judul' => 'HUMIDITY',
                    'tampilan' => 'kartu_per_set_point',
                    'kartu_sejajar' => true,
                    'nominal_berbintang' => false,
                    'field' => [],
                    'tabel' => [
                        [
                            ...$this->tabelPembacaan(
                                'standar',
                                'Pembacaan Standard',
                                self::TITIK_RH,
                                self::SATUAN_RH,
                                'Data Kalibrasi/Ulangan (%RH)',
                                grup: 'kelembaban_standar',
                                labelPengulangan: self::LABEL_STD,
                                judulNilai: 'Alat (%RH)',
                            ),
                            'parameter' => ThermohygroCalculator::PARAMETER_KELEMBABAN,
                            // Chamber ditempel per BARIS supaya layar bisa
                            // menuliskannya di sebelah set point — teknisi harus
                            // tahu unit mana yang dipakai tiap titik, dan
                            // sistem yang menentukannya, bukan dia.
                            'chamber_per_baris' => array_map(
                                static fn (float $t): array => [
                                    'titik_ukur' => $t,
                                    'chamber' => ThermohygroCalculator::chamberUntuk($t),
                                ],
                                self::TITIK_RH,
                            ),
                        ],
                        [
                            ...$this->tabelPembacaan(
                                'uut',
                                'Pembacaan Alat yang Dikalibrasi',
                                self::TITIK_RH,
                                self::SATUAN_RH,
                                'Data Kalibrasi/Ulangan (%RH)',
                                grup: 'kelembaban_uut',
                                labelPengulangan: self::LABEL_UUT,
                                judulNilai: 'Alat (%RH)',
                            ),
                            'parameter' => ThermohygroCalculator::PARAMETER_KELEMBABAN,
                        ],
                    ],
                ],
                $this->bagianPenutup(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $grup
     * @return list<array<string, mixed>>
     */
    private function barisHitungan(array $grup, Standard $standar, CalibrationCapability $kemampuan): array
    {
        $typeB = sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter(
                $grup['budget'],
                static fn (array $k): bool => $k['disertakan'] && $k['distribusi'] !== 't-student',
            ),
        )));

        $typeA = sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter(
                $grup['budget'],
                static fn (array $k): bool => $k['disertakan'] && $k['distribusi'] === 't-student',
            ),
        )));

        $sekarang = Carbon::now();
        $audit = $this->jejakAudit($grup, $kemampuan);

        return array_map(static fn (array $t): array => [
            'standard_id' => $standar->id,
            'titik_ke' => $t['titik_ke'],
            // Lihat ThermocoupleProfile::barisHitungan.
            'titik_ukur' => $t['standar_terkoreksi'],
            'rata_rata' => $t['uut_terkoreksi'],
            'error' => $t['uut_terkoreksi'] - $t['standar_terkoreksi'],
            'koreksi' => $t['koreksi'],
            'standar_deviasi' => $t['standar_deviasi_uut'],
            'jumlah_pengulangan' => count($t['pembacaan_uut']),
            'type_a' => $typeA,
            'type_b_components' => $audit,
            'type_b' => $typeB,
            'ketidakpastian_gabungan' => $grup['ketidakpastian_gabungan'],
            'faktor_cakupan_k' => $grup['faktor_cakupan_k'],
            'derajat_kebebasan_efektif' => $grup['derajat_kebebasan_efektif'],
            'ketidakpastian_diperluas' => $grup['u95_sertifikat'],
            'toleransi' => null,
            'keputusan' => null,
            'calculated_at' => $sekarang,
        ], $grup['titik']);
    }

    /**
     * @param  array<string, mixed>  $grup
     * @return list<array<string, mixed>>
     */
    private function jejakAudit(array $grup, CalibrationCapability $kemampuan): array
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
            $grup['budget'],
        );

        foreach ($grup['catatan_audit'] as $catatan) {
            $audit[] = [
                'sumber' => $catatan['kode'],
                'keterangan' => $catatan['pesan'],
                'distribusi' => '-',
                'nilai' => $grup['ketidakpastian_diperluas'],
            ];
        }

        // Penyimpangan master (AGENTS.md "Olah data" butir 4): sel rusak
        // `SERTIFIKAT!M63 = #REF!` tidak ditiru; U95 kelembapan dicetak benar.
        if ($grup['parameter'] === ThermohygroCalculator::PARAMETER_KELEMBABAN) {
            $audit[] = [
                'sumber' => 'thermohygro_u95_rh_ref_rusak',
                'keterangan' => sprintf(
                    'Master `SERTIFIKAT!M63` ("Uncertainty 95%% ± #REF! %%RH") berisi `=#REF!` — sel rusak salin-tempel. '
                    .'Sertifikat mencetak U95 kelembapan %s %%RH (sama dengan kolom U95 tabel Humidity, '
                    .'`SERTIFIKAT!U35` = `PERHITUNGAN U95%%!AC72`), bukan #REF!. Perhitungan tidak diubah.',
                    rtrim(rtrim(number_format($grup['u95_sertifikat'], 8, '.', ''), '0'), '.'),
                ),
                'distribusi' => '-',
                'nilai' => $grup['u95_sertifikat'],
            ];
        }

        $audit[] = [
            'sumber' => 'konteks_sesi',
            'keterangan' => sprintf(
                'Grup %s chamber %s (%d titik). STDEV terbesar UUT %s %s. CMC %s %s, U95 dilaporkan dari %s — '
                .'berlaku untuk SELURUH titik grup ini, bukan cuma titik ini.',
                $grup['parameter'],
                strtoupper($grup['chamber']),
                count($grup['titik']),
                rtrim(rtrim(number_format($grup['standar_deviasi_maks_uut'], 8, '.', ''), '0'), '.'),
                $grup['satuan'],
                rtrim(rtrim(number_format($grup['cmc'], 8, '.', ''), '0'), '.'),
                $grup['satuan'],
                $grup['sumber_u95'] === 'cmc' ? 'lantai CMC' : 'hitungan budget',
            ),
            'distribusi' => '-',
            'nilai' => $grup['ketidakpastian_diperluas'],
            'parameter' => $grup['parameter'],
            'chamber' => $grup['chamber'],
            'satuan' => $grup['satuan'],
            'cmc' => $grup['cmc'],
            'cmc_id' => $kemampuan->id,
            'sumber_u95' => $grup['sumber_u95'],
            'ketidakpastian_diperluas_hitung' => $grup['ketidakpastian_diperluas'],
        ];

        return $audit;
    }

    /**
     * Daya baca kedua parameter, dari `spesifikasi_alat` sesi kalau ada.
     *
     * Bawaan mengikuti master (`INPUT DATA!E16 = 0,1 °C`, `E19 = 1 %RH`) supaya
     * sesi yang kolom itu belum diisi tetap menghasilkan budget yang bisa
     * dibaca — dengan peringatan, bukan diam-diam.
     *
     * @return array{suhu: float, kelembaban: float}
     */
    private function resolusi(Equipment $alat): array
    {
        $suhu = is_numeric($alat->resolusi) && (float) $alat->resolusi > 0.0 ? (float) $alat->resolusi : 0.1;

        $rh = $alat->getAttribute('resolusi_kelembaban');
        $rh = is_numeric($rh) && (float) $rh > 0.0 ? (float) $rh : 1.0;

        return ['suhu' => $suhu, 'kelembaban' => $rh];
    }

    private function kemampuan(Equipment $alat, string $parameter): ?CalibrationCapability
    {
        return CalibrationCapability::query()
            ->where('nama_alat', $this->namaAlatKemampuan())
            ->where('parameter', $parameter)
            ->when(
                $alat->organization_id !== null,
                fn ($q) => $q->milikOrganisasi($alat->organization_id),
            )
            ->first();
    }
}
