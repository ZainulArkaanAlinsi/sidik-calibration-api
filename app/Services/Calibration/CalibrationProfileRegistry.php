<?php

namespace App\Services\Calibration;

use App\Models\Equipment;
use App\Services\Calibration\Profiles\AnakTimbanganProfile;
use App\Services\Calibration\Profiles\AutoclaveProfile;
use App\Services\Calibration\Profiles\BuretDigitalProfile;
use App\Services\Calibration\Profiles\BuretProfile;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\CentrifugeProfile;
use App\Services\Calibration\Profiles\ChlorineProfile;
use App\Services\Calibration\Profiles\ConductivityProfile;
use App\Services\Calibration\Profiles\DialIndicatorProfile;
use App\Services\Calibration\Profiles\DifferentialPressureProfile;
use App\Services\Calibration\Profiles\DispensettProfile;
use App\Services\Calibration\Profiles\DoMeterProfile;
use App\Services\Calibration\Profiles\Enclosure\BathProfile;
use App\Services\Calibration\Profiles\Enclosure\FurnaceProfile;
use App\Services\Calibration\Profiles\Enclosure\InkubatorProfile;
use App\Services\Calibration\Profiles\Enclosure\OvenProfile;
use App\Services\Calibration\Profiles\Enclosure\RefrigeratorProfile;
use App\Services\Calibration\Profiles\FlowmeterFlowrateProfile;
use App\Services\Calibration\Profiles\FlowmeterTotalizerProfile;
use App\Services\Calibration\Profiles\GasDetectorProfile;
use App\Services\Calibration\Profiles\GelasUkurProfile;
use App\Services\Calibration\Profiles\HeightGaugeProfile;
use App\Services\Calibration\Profiles\HydrometerProfile;
use App\Services\Calibration\Profiles\JangkaSorongProfile;
use App\Services\Calibration\Profiles\LabuUkurProfile;
use App\Services\Calibration\Profiles\LoadCellProfile;
use App\Services\Calibration\Profiles\MicrometerProfile;
use App\Services\Calibration\Profiles\PhMeterProfile;
use App\Services\Calibration\Profiles\PicnometerProfile;
use App\Services\Calibration\Profiles\PipetUkurProfile;
use App\Services\Calibration\Profiles\PipetVolumeProfile;
use App\Services\Calibration\Profiles\PistonPipetteProfile;
use App\Services\Calibration\Profiles\PressureGaugeProfile;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\Profiles\ProvingRingProfile;
use App\Services\Calibration\Profiles\RefractometerProfile;
use App\Services\Calibration\Profiles\SieveProfile;
use App\Services\Calibration\Profiles\SpectrophotometerProfile;
use App\Services\Calibration\Profiles\TachometerProfile;
use App\Services\Calibration\Profiles\ThermocoupleProfile;
use App\Services\Calibration\Profiles\ThermohygroProfile;
use App\Services\Calibration\Profiles\ThermometerGlassProfile;
use App\Services\Calibration\Profiles\TidsProfile;
use App\Services\Calibration\Profiles\TimbanganProfile;
use App\Services\Calibration\Profiles\TimerStopwatchProfile;
use App\Services\Calibration\Profiles\TitsProfile;
use App\Services\Calibration\Profiles\TurbidimeterProfile;
use App\Services\Calibration\Profiles\UtmProfile;
use App\Services\Calibration\Profiles\VacuumGaugeProfile;
use App\Services\Calibration\Profiles\ViscometerProfile;
use App\Services\Standar\PenyediaKemampuanMaster;
use App\Services\Studio\Workbook\PenyediaProfilWorkbook;
use LogicException;

/**
 * Daftar semua profil kalibrasi & pencocokannya ke alat.
 *
 * SATU tempat yang tahu semua jenis alat yang didukung. Nambah alat ke-3..48 =
 * tambah satu baris di [daftarProfil]. Nggak ada `switch besaran` yang
 * berserakan di controller / GumCalculator lagi.
 *
 * Pencocokan lewat `nama_alat_kemampuan` (bukan kategori): pH & Turbidimeter
 * satu kategori sama (`instrumen-analitik`), jadi kategori nggak cukup buat
 * misahin — yang misahin jenis alatnya.
 */
class CalibrationProfileRegistry
{
    /** @var list<CalibrationProfile> */
    private readonly array $profil;

    /**
     * Indeks ejaan nama alat -> profil: kunci udah dirapikan ([rapikanNama])
     * dan DIURUT dari yang paling panjang. Urutannya yang bikin
     * [kodeProfilDariNama] aman: "Chlorine Meter" harus dicoba sebelum "Meter"
     * yang lebih pendek, kalau nggak nama panjang mendarat di profil yang salah.
     *
     * @var array<string, CalibrationProfile>
     */
    private readonly array $indeksEjaan;

    public function __construct()
    {
        $this->profil = $this->daftarProfil();
        $this->indeksEjaan = $this->bangunIndeksEjaan();
    }

    /**
     * Registrasi profil. Tambah profil alat baru DI SINI.
     *
     * @return list<CalibrationProfile>
     */
    private function daftarProfil(): array
    {
        return [
            new PhMeterProfile,
            new TurbidimeterProfile,
            new ChlorineProfile,
            new RefractometerProfile,
            new ConductivityProfile,
            new SpectrophotometerProfile,
            new ViscometerProfile,
            new AutoclaveProfile,
            new DoMeterProfile,
            new GasDetectorProfile,
            new TitsProfile,
            // Saudaranya, "dengan sensor". Jalan penuh sejak kedua workbook
            // master TIDS turun 28 Agt 2026 — `TidsCalculator` mereproduksi
            // kedua sesi contohnya sampai digit terakhir (`TidsMasterTest`),
            // dan blokir U95 yang berdiri sejak profil ini lahir sudah dicabut.
            // Yang masih kurang cuma SESI CONTOH di seeder.
            new TidsProfile,
            // Kalibrasi enclosure — lima jenis, satu mesin hitung. Lihat
            // Profiles\Enclosure\EnclosureProfileBase.
            new OvenProfile,
            new FurnaceProfile,
            new BathProfile,
            new InkubatorProfile,
            new RefrigeratorProfile,
            // Tiga alat suhu yang lembar kerjanya berbentuk PASANGAN deret
            // (standar + UUT dibaca bergantian), lampiran akreditasi
            // "Suhu dan Kelembapan" no. 5, 4, dan 11. Lihat ProfilSuhuPasangan.
            //
            // Urutannya menentukan: `bangunIndeksEjaan()` mengurut kunci dari
            // yang paling panjang, jadi "Thermocouple Thermometer" dicoba
            // sebelum "Thermocouple" — tapi `Thermohygrometer` dan
            // `Thermohygro` juga saling memuat, dan yang panjang harus menang.
            // Diserahkan ke indeks ejaan, bukan ke urutan baris ini.
            new ThermocoupleProfile,
            new ThermometerGlassProfile,
            new ThermohygroProfile,
            // Alat ke-21, dan yang PERTAMA di kelompok Massa — lampiran
            // akreditasi LK-285-IDN no. 12. Tiga workbook master (kg, gram,
            // substitusi) jadi SATU profil dengan tiga revisi; lihat
            // VarianMasterTimbangan.
            new TimbanganProfile,
            // Alat ke-22, 23, dan 24 — kelompok "Waktu dan Frekuensi" lampiran
            // akreditasi LK-285-IDN no. 37, 38, dan 39, dan kelompok itu
            // sekarang LENGKAP.
            //
            // Tachometer & Centrifuge berbagi satu mesin hitung (ProfilPutaran)
            // karena sheet PERHITUNGAN kedua workbook masternya identik baris
            // demi baris; yang membedakan cuma pita CMC-nya. Timer/Stopwatch
            // berdiri sendiri: satu titiknya DUA deret waktu, bukan satu.
            new TimerStopwatchProfile,
            new CentrifugeProfile,
            new TachometerProfile,
            // Alat ke-25, dan yang pertama BERPROFIL di kelompok Panjang —
            // lampiran akreditasi LK-285-IDN no. 34. Ketiga saudaranya di
            // kelompok itu (Sieve, Vernier Caliper, Dial Indicator) masih
            // jatuh ke ProfilGenerik. Empat workbook master (0-25, 25-50,
            // 50-75, 75-100 mm) yang rumusnya identik baris demi baris jadi
            // SATU profil dengan empat pita CMC; lihat TabelStandarMicrometer.
            new MicrometerProfile,
            // Alat ke-26, kelompok Panjang — dan yang PERTAMA di kelompok itu
            // yang berprofil tapi TIDAK terakreditasi. Height Gauge tidak ada
            // di lampiran LK-285-IDN (kelompok Panjang cuma memuat Sieve,
            // Micrometer, Vernier Caliper, Dial Indicator), dan masternya
            // sendiri mengakuinya: sel lantai CMC-nya kosong, jadi U95 terbit
            // telanjang. Preseden perlakuannya Gas Detector; lihat
            // HeightGaugeCalculator.
            new HeightGaugeProfile,
            // Alat ke-27 & ke-28, dan yang PERTAMA di kelompok Aliran —
            // lampiran akreditasi LK-285-IDN no. 30 & 31. Dua workbook master
            // yang budgetnya BEDA GENERASI (8 komponen lawan 9, karena revisi
            // 20 Mei 2026 baru masuk ke Flowrate) jadi satu kelas dasar dengan
            // dua subkelas tipis; lihat FlowmeterProfile.
            //
            // Urutannya menentukan lewat `bangunIndeksEjaan()`, yang mengurut
            // kunci dari yang paling panjang. "Flow Meter Cairan (Totalizer)"
            // dan "(Flowrate)" tidak saling memuat, jadi keduanya aman
            // berdampingan. Yang TIDAK aman: alias "Ultrasonic Flowmeter" di
            // FlowmeterFlowrateProfile memuat kata "Flowmeter", jadi jangan
            // tambahkan alias telanjang "Flowmeter" ke salah satunya tanpa
            // mengadu ulang ProfilDariNamaAlatTest.
            new FlowmeterTotalizerProfile,
            new FlowmeterFlowrateProfile,
            // Alat ke-29, dan yang KEDUA di kelompok Massa sesudah Timbangan.
            // Di luar lampiran LK-285-IDN — nama lembar kerjanya sendiri
            // menyebut (Non KAN); preseden perlakuannya Height Gauge.
            //
            // Urutannya menentukan lewat `bangunIndeksEjaan()`, yang mengurut
            // kunci dari yang PALING PANJANG: `anak timbangan` (14 huruf) wajib
            // dicoba sebelum alias `timbangan` (9 huruf) milik TimbanganProfile.
            // Kalau urutan itu dicabut, SELURUH sesi anak timbangan mendarat di
            // lembar Timbangan — bentuk lembar yang sah, alat yang salah, nol
            // error. Dijaga `ProfilDariNamaAlatTest` dari kedua arah.
            new AnakTimbanganProfile,
            // Alat ke-30, kelompok Panjang — lampiran LK-285-IDN no. 36. Balok
            // ukurnya set fisik yang sama dengan Micrometer, jadi tabelnya
            // dibaca dari sana; lihat TabelStandarDialIndicator.
            new DialIndicatorProfile,
            // Alat ke-31, kelompok Panjang — lampiran no. 35 `Vernier Caliper`.
            // Alias TIDAK memuat kata telanjang `Caliper` supaya `Caliper
            // Checker` (standar Height Gauge) tidak mendarat di sini.
            new JangkaSorongProfile,
            // Alat ke-32, kelompok Panjang — lampiran no. 33 `Sieve`. Satu sesi
            // sampai 100 opening × tiga parameter lewat `spesifikasi_alat`.
            new SieveProfile,
            // Alat ke-33, dan yang PERTAMA di kelompok Volumetrik — lampiran
            // LK-285-IDN no. 25, metode SIDIK-IK-CAL-0525_Rev.3.
            //
            // Satu-satunya profil yang keluarannya BUKAN pembacaan teknisi:
            // yang dipungut lembar kerja massa hasil timbang + suhu air, dan
            // densitas yang dicetak sertifikat lahir dari metode Cuckow. Dua
            // workbook master jadi satu profil DUA VARIAN (dengan & tanpa
            // beban tambahan), dan varian dipilih toggle teknisi — bukan
            // ditebak dari angka rentang. Lihat HydrometerCalculator.
            //
            // Ejaan `Hidrometer` ikut terdaftar sebagai alias: kedua master
            // mengejanya beda di sel yang sama.
            new HydrometerProfile,
            // Alat ke-34..39, kelompok Volumetrik — lampiran no. 13, 17, 18,
            // 19, 20, 21, metode SIDIK-IK-CAL-0510. DUA workbook master (Fixed
            // & Graduated) jadi dua kelas keluarga dengan satu mesin hitung
            // bersama; keenam profil ini cuma menyumbang nama lampiran. Lihat
            // VolumetricGlasswareProfile.
            //
            // `Buret` sengaja menolak `Buret Digital` lewat `namaBukanMilik()`
            // — alat lampiran lain (no. 14) yang namanya memuat "buret".
            new LabuUkurProfile,
            new PipetVolumeProfile,
            new PicnometerProfile,
            new BuretProfile,
            new GelasUkurProfile,
            new PipetUkurProfile,
            // Keluarga GAYA, alat ke-40. UTM duluan dari tiga alat gaya: cabang
            // CMC-nya paling lengkap, dan tiga dari temuan master ada di Proving
            // Ring — mengerjakan yang bermasalah belakangan bikin pola benarnya
            // sudah terbentuk sebelum menghadapinya.
            //
            // Ditaruh di URUTAN AKHIR, bukan awal, dan itu bukan selera: profil
            // pertama di daftar ini jadi cadangan buat nama alat yang tidak
            // dikenali. Waktu UTM sempat ditaruh paling atas, alat bernama
            // kosong berhenti jatuh ke pH Meter dan mendarat di UTM —
            // `RoutingProfilSepakatTest` yang menangkapnya.
            new UtmProfile,
            // Alat gaya kedua. Rantai hitungnya sama persis dengan UTM — yang
            // beda cuma data: satuan kN, standar 100 kN, dua desimal, dan
            // kolom Standard Value yang memakai Y bukan Z (G12).
            new LoadCellProfile,
            // Alat gaya ketiga. Rantainya paling beda dari dua di atas: yang
            // dibaca DIVISI dial, keluarannya faktor kalibrasi kN/Div, dan
            // budget-nya cuma menjumlahkan enam dari delapan komponen.
            new ProvingRingProfile,
            // Keluarga TEKANAN, alat ke-43..45 — lampiran LK-285-IDN no. 23–26,
            // kertas bersama SIDIK-FM-CAL-0507_Rev.5. Empat workbook master
            // (DRUCK07G, DRUCK13G, SPMK, Differential) BUKAN empat alat
            // melainkan empat kalibrator: jadi VARIAN yang dipilih teknisi per
            // sesi, bukan profil. Lihat TekananProfile.
            //
            // `Differential Pressure Gauge` memuat `Pressure Gauge`, tapi kunci
            // terpanjang yang menang lewat `bangunIndeksEjaan()`, jadi dia
            // mendarat di Differential. Dijaga ProfilDariNamaAlatTest.
            new PressureGaugeProfile,
            new VacuumGaugeProfile,
            new DifferentialPressureProfile,
            // Keluarga PISTON VOLUME, alat ke-46..48 — lampiran no. 15, 16, 14,
            // metode SIDIK-IK-CAL-0522. Dua workbook (Fixed & Graduated) jadi
            // VARIAN per sesi, bukan profil. `Buret Digital` sudah ditolak
            // `BuretProfile::namaBukanMilik()` sejak Volumetric mendarat.
            new PistonPipetteProfile,
            new DispensettProfile,
            new BuretDigitalProfile,
        ];
    }

    /**
     * Semua profil terdaftar.
     *
     * Dipakai jalur yang harus nyapu SEMUA jenis alat sekaligus — mis. daftar
     * template OCR (`App\Services\Ocr\TemplateLembarKerja::daftar()`). Tanpa ini
     * pemanggilnya kepaksa nyalin daftar profil sendiri, dan salinan itu pasti
     * ketinggalan waktu alat ke-7 ditambahin di sini.
     *
     * @return list<CalibrationProfile>
     */
    public function semua(): array
    {
        return $this->profil;
    }

    /**
     * Profil default buat nama yang KOSONG — pH, karena itu jalur yang paling
     * matang & udah kepakai. Alat lama yang `nama_alat_kemampuan`-nya kosong
     * nggak boleh bikin request meledak; dia jatuh ke pH apa adanya (perilaku
     * persis sebelum ada registry).
     *
     * DULU ini juga jadi jawaban buat nama yang keisi tapi nggak dikenali, dan
     * di situ dia racun: Buret Digital dihitung sebagai pH Meter. Sekarang
     * yang itu dapat `ProfilGenerik` — lihat [untukNamaAlat]. Yang masih
     * manggil [default] langsung tinggal jalur yang emang nggak punya alat
     * sama sekali (`RumusKalibrasi::versiBerlaku()`, `formulaGumPh()`,
     * `PerhitunganBuilder` buat sesi tanpa `equipment`).
     */
    public function default(): CalibrationProfile
    {
        return $this->profil[0];
    }

    /**
     * Profil buat satu alat, dicocokin dari `nama_alat_kemampuan` (fallback ke
     * `nama_alat`). Selalu balik profil — nggak pernah null.
     */
    public function untukAlat(Equipment $equipment): CalibrationProfile
    {
        $profil = $this->untukNamaAlat(
            $equipment->nama_alat_kemampuan ?? $equipment->nama_alat ?? '',
            $equipment->organization_id === null ? null : (int) $equipment->organization_id,
        );

        // CMC yang belum ada di lab disalin dari master (profil suhu/spektro) — tidak boleh menahan hitung.
        app(PenyediaKemampuanMaster::class)->pastikan($equipment, $profil);

        return $profil;
    }

    /**
     * Profil yang MENGHITUNG sesi buat sebuah nama jenis alat. Selalu balik
     * profil — nggak pernah null.
     *
     * ## Aturan cocoknya SATU, sama persis dengan [kodeProfilDariNama]
     *
     * Dua-duanya lewat [cocokkanNama]. Ini bukan kerapian: sampai 24 Agt 2026
     * masing-masing punya salinan aturan sendiri, dan salinannya BEDA — yang
     * ini cocok PERSIS & nggak baca `aliasNama()` sama sekali, yang itu baca
     * alias & nerima kunci yang nempel di tengah nama. Akibatnya diam dan
     * mahal: buat "Temperature Indikator With Sensors" — judul lembar kerja
     * TIDS-nya sendiri — HP dapat lembar TIDS sementara server ngitung pakai
     * PhMeterProfile, jadi `TidsProfile::hitungPerGrup()` yang seluruh
     * penjagaan angkanya bertumpu di situ nggak pernah kepanggil dan U95
     * lahir dari lantai CMC. Bentuk yang sama juga kena "Water Bath",
     * "Turbidimeter Hach", "Incubator", dan tiap nama alat pelanggan yang
     * nggak byte-exact. Kalau nanti aturannya mau diubah, ubah di
     * [cocokkanNama] — jangan bikin salinan ketiga.
     *
     * ## Bedanya cuma di yang NGGAK ketemu
     *
     * [kodeProfilDariNama] balik `null` = "pakai form generik". Di sini nggak
     * ada null, jadi padanannya dua:
     *
     *  - **nama KOSONG** → [default] (pH). Kompatibilitas yang sengaja dijaga:
     *    alat lama yang `nama_alat_kemampuan`-nya belum pernah keisi udah ada
     *    di produksi sejak sebelum kolomnya lahir, dan nama kosong itu "belum
     *    ngaku apa-apa", bukan "jelas bukan pH". Perilakunya persis kayak
     *    sebelum registry ada.
     *  - **nama KEISI tapi nggak dikenali** (Buret Digital, Termometer Gelas,
     *    …) → [ProfilGenerik]. Ini yang DICABUT dari pH: alat yang jelas-jelas
     *    bukan pH nggak boleh dicap rumus `gum-ph` di jejak audit, apalagi
     *    dapat lima komponen budget pH. U95-nya sendiri nggak geser — lihat
     *    docblock `ProfilGenerik`.
     */
    public function untukNamaAlat(string $nama, ?int $organizationId = null): CalibrationProfile
    {
        $cocok = $this->cocokkanNama($nama);

        if ($cocok !== null) {
            return $cocok;
        }

        // Jenis berbasis workbook Studio (organisasi pemanggil saja) — SESUDAH
        // 48 profil gagal, jadi tak satu pun nama yang sudah punya jawaban bergeser.
        $workbook = $this->profilWorkbook()->untukNama($organizationId, $nama);

        if ($workbook !== null) {
            return $workbook;
        }

        return self::rapikanNama($nama) === '' ? $this->default() : new ProfilGenerik;
    }

    /**
     * Profil dari kode stabilnya (`ph_meter` / `turbidimeter` / `chlorine_meter`),
     * atau null kalau
     * nggak ada. Dipakai routing yang ngirim kode eksplisit, bukan nama alat.
     */
    public function untukKode(string $kode, ?int $organizationId = null): ?CalibrationProfile
    {
        foreach ($this->profil as $p) {
            if ($p->kode() === $kode) {
                return $p;
            }
        }

        return $this->profilWorkbook()->untukKode($organizationId, $kode);
    }

    /**
     * 48 profil terdaftar + jenis berbasis workbook Studio milik SATU organisasi.
     * `semua()` tetap hanya yang terdaftar; hanya daftar template yang memakai ini.
     *
     * @return list<CalibrationProfile>
     */
    public function semuaUntukOrganisasi(?int $organizationId): array
    {
        return [...$this->profil, ...array_values($this->profilWorkbook()->untukOrganisasi($organizationId))];
    }

    private function profilWorkbook(): PenyediaProfilWorkbook
    {
        return app(PenyediaProfilWorkbook::class);
    }

    /**
     * Satu profil WAKIL per paket data acuan (`kodePaketAcuan()`), hanya profil
     * yang punya `skemaAcuan()`, urut registry: yang pertama di registry
     * mewakili paketnya. Beberapa profil bisa berbagi satu paket karena
     * berbagi satu kelas `Tabel*` (Volumetric, Tekanan, ...).
     *
     * @return array<string, CalibrationProfile> kode paket => wakil
     */
    public function paketAcuan(): array
    {
        $hasil = [];

        foreach ($this->profil as $p) {
            if ($p->skemaAcuan() !== null) {
                $hasil[$p->kodePaketAcuan()] ??= $p;
            }
        }

        return $hasil;
    }

    /** Wakil paket data acuan `$kodePaket` (lihat [paketAcuan]), atau null. */
    public function untukPaketAcuan(string $kodePaket): ?CalibrationProfile
    {
        return $this->paketAcuan()[$kodePaket] ?? null;
    }

    /**
     * Semua profil ber-skema yang memakai paket `$kodePaket`, urut registry.
     *
     * @return list<CalibrationProfile>
     */
    public function profilPaketAcuan(string $kodePaket): array
    {
        return array_values(array_filter(
            $this->profil,
            static fn (CalibrationProfile $p): bool => $p->skemaAcuan() !== null && $p->kodePaketAcuan() === $kodePaket,
        ));
    }

    /**
     * Kode profil lembar kerja dari sebuah nama alat, atau **null** kalau nggak
     * ada yang cocok. Ini yang dikirim `GET /api/categories/{kode}` ke HP lewat
     * field `profil`.
     *
     * Aturan cocoknya SAMA PERSIS dengan [untukNamaAlat] — dua-duanya lewat
     * [cocokkanNama]. Yang beda cuma jawaban waktu nggak ketemu: di sini
     * `null` ("pakai form generik", jawaban yang bener, bukan kegagalan),
     * di sana `ProfilGenerik` / pH buat nama kosong. Lihat [untukNamaAlat].
     */
    public function kodeProfilDariNama(string $nama, ?int $organizationId = null): ?string
    {
        return $this->cocokkanNama($nama)?->kode()
            ?? $this->profilWorkbook()->untukNama($organizationId, $nama)?->kode();
    }

    /**
     * SATU-SATUNYA tempat yang tahu cara nyocokin nama alat ke profil.
     *
     * Dipakai [kodeProfilDariNama] (lembar kerja yang dikirim ke HP) DAN
     * [untukNamaAlat] (profil yang menghitung). Dua pertanyaan itu wajib
     * dijawab sama — kalau nggak, teknisi ngisi lembar satu alat sementara
     * server ngitung pakai aturan alat lain, dan nggak ada satu pun error yang
     * muncul di sepanjang jalur itu.
     *
     * Pencocokannya sengaja dibikin PERSIS sama dengan yang dulu di HP
     * (`profilLembarKerjaUntuk` di `instrument_picker_screen.dart`), karena
     * jawaban server harus sama dengan jawaban APK lama biar rilis mobile
     * berikutnya nggak diam-diam mindahin alat ke lembar lain:
     *
     *  - huruf besar/kecil diabaikan & spasi dobel dirapikan — `nama_alat` itu
     *    teks bebas dari lampiran akreditasi, bukan enum;
     *  - kunci boleh NEMPEL DI TENGAH nama, karena yang nanya kadang ngoper nama
     *    alat pelanggan ("Visible Spectrofotometer", "Turbidimeter Hach", "pH
     *    Meter Mettler Toledo") — nggak ada satu pun yang cocok persis;
     *  - kunci terpanjang dicoba duluan, lihat [indeksEjaan].
     */
    private function cocokkanNama(string $nama): ?CalibrationProfile
    {
        $cari = self::rapikanNama($nama);

        if ($cari === '') {
            return null;
        }

        // Cocok persis duluan: nama yang emang identik nggak perlu diadu ke
        // seluruh indeks, dan hasilnya nggak mungkin beda dari penelusuran di
        // bawah (kunci itu pasti nempel di dirinya sendiri).
        if (isset($this->indeksEjaan[$cari]) && ! $this->bukanMilik($this->indeksEjaan[$cari], $cari)) {
            return $this->indeksEjaan[$cari];
        }

        foreach ($this->indeksEjaan as $ejaan => $p) {
            if (str_contains($cari, $ejaan) && ! $this->bukanMilik($p, $cari)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Nama yang dicari memuat nama alat LAIN yang ditolak profil ini — lihat
     * [CalibrationProfile::namaBukanMilik]. Contoh: `Buret Digital` memuat
     * `buret`, tapi bukan milik profil Buret.
     */
    private function bukanMilik(CalibrationProfile $p, string $cari): bool
    {
        foreach ($p->namaBukanMilik() as $nama) {
            $kunci = self::rapikanNama($nama);

            if ($kunci !== '' && str_contains($cari, $kunci)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bangun [indeksEjaan] dari `namaAlatKemampuan()` + `aliasNama()` tiap
     * profil. Dipanggil sekali di konstruktor.
     *
     * Ejaan kembar antar-profil bikin `LogicException` — bukan menang-menangan
     * diam-diam. Dua profil yang ngaku ejaan sama artinya alat itu bisa mendarat
     * di lembar mana aja tergantung urutan [daftarProfil], dan bug seperti itu
     * cuma kelihatan waktu teknisi udah pegang lembar yang salah di lapangan.
     *
     * @return array<string, CalibrationProfile>
     */
    private function bangunIndeksEjaan(): array
    {
        $indeks = [];

        foreach ($this->profil as $p) {
            foreach ([$p->namaAlatKemampuan(), ...$p->aliasNama()] as $ejaan) {
                $kunci = self::rapikanNama($ejaan);

                if ($kunci === '') {
                    continue;
                }

                if (isset($indeks[$kunci]) && $indeks[$kunci]->kode() !== $p->kode()) {
                    throw new LogicException(
                        "Ejaan nama alat '{$kunci}' diklaim dua profil: "
                        ."{$indeks[$kunci]->kode()} & {$p->kode()}.",
                    );
                }

                $indeks[$kunci] = $p;
            }
        }

        // Terpanjang duluan — alasannya di docblock [indeksEjaan].
        uksort($indeks, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return $indeks;
    }

    /**
     * Bentuk baku nama alat buat dibandingin: huruf kecil semua, spasi beruntun
     * jadi satu, pinggirannya dipangkas. Sama persis dengan yang dipakai HP.
     */
    private static function rapikanNama(string $nama): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($nama)));
    }
}
