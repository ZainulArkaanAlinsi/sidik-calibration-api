<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Services\Acuan\FormatSertifikatAcuan;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\StandarProfilTertaut;
use App\Services\Calibration\SumberCmc;
use App\Services\Calibration\TitikUkurSesi;
use App\Services\GumCalculator;
use App\Services\PenahananProfil;
use App\Support\AkhirSertifikatMaster;
use App\Support\FormatMasterSertifikat;
use App\Support\StandarCetakMaster;
use App\Support\TataLetakSertifikat;
use Illuminate\Support\Collection;

/**
 * Satu **profil kalibrasi** = satu jenis alat (pH Meter, Turbidimeter, ...),
 * ditulis sebagai SATU file yang berdiri sendiri.
 *
 * Kenapa ada: lab bakal nambah sampai 48 jenis alat, dan tiap jenis punya
 * bentuk lembar kerja, titik standar, satuan, dan budget ketidakpastian yang
 * beda. Sebelum ini semuanya di-hardcode khusus pH di `LembarKerjaTemplate` &
 * `GumCalculator` — nambah alat berarti nyisipin `if besaran==...` di kelas
 * bersama, dan dalam lima alat aja itu udah nggak kebaca.
 *
 * Dengan profil: nambah alat ke-3..48 = bikin SATU subclass di folder ini +
 * satu seeder CMC-nya. Kelas bersama (`GumCalculator::agregasiBudget`, jalur
 * CMC, `PerhitunganBuilder`) nggak disentuh lagi.
 *
 * Yang TETAP di kelas bersama, bukan di profil: agregasi budget (Uc, Welch–
 * Satterthwaite, k dari t-student), lantai CMC, dan keputusan PASS/FAIL. Itu
 * aturan GUM yang sama buat semua alat — cuma DAFTAR KOMPONEN-nya yang beda,
 * dan itulah yang diserahin ke [komponenBudget].
 */
abstract class CalibrationProfile
{
    /** Kode stabil profil, mis. `ph_meter` / `turbidimeter`. Dipakai routing & log. */
    abstract public function kode(): string;

    /**
     * Nama jenis alat seperti yang tercatat di `equipments.nama_alat_kemampuan`
     * dan `calibration_capabilities.nama_alat` (mis. `pH Meter`, `Turbidimeter`).
     * Ini kunci yang dipakai [CalibrationProfileRegistry] buat nyocokin alat ke
     * profilnya.
     */
    abstract public function namaAlatKemampuan(): string;

    /**
     * Ejaan LAIN nama alat ini yang beneran muncul di data, di luar
     * [namaAlatKemampuan] — dipakai [CalibrationProfileRegistry::kodeProfilDariNama]
     * buat nebak lembar kerja dari teks bebas (`nama_alat` lampiran akreditasi,
     * `nama_alat` alat pelanggan, judul lembar kerja).
     *
     * Kenapa nempel di profil, bukan jadi satu tabel terjemahan terpisah: nambah
     * alat ke-17 itu bikin SATU file di folder ini, dan tabel terpisah adalah
     * tempat yang pasti kelupaan diisi. Ejaan alat hidup bareng profilnya.
     *
     * Isinya cuma ejaan yang PUNYA BUKTI di data (baris CMC, master Excel, atau
     * kolom `equipments.nama_alat`), bukan tebakan — tiap alias ditulis berikut
     * alasannya di profil masing-masing. Dan JANGAN isi singkatan pendek:
     * pencocokannya nerima kunci yang nempel di tengah nama, jadi "TITS" bakal
     * diam-diam ngasih lembar suhu ke alat lain yang kebetulan memuatnya.
     *
     * Default kosong — profil yang cuma punya satu ejaan nggak perlu override.
     *
     * @return list<string>
     */
    public function aliasNama(): array
    {
        return [];
    }

    /**
     * Nama alat LAIN yang memuat nama profil ini di dalamnya — dan karena itu
     * TIDAK boleh mendarat di sini.
     *
     * Registry mencocokkan nama lewat substring (kunci boleh menempel di
     * tengah nama alat pelanggan). Itu benar untuk "pH Meter Mettler Toledo",
     * tapi salah untuk `Buret` lawan `Buret Digital`: dua alat lampiran
     * akreditasi yang berbeda (no. 13 & 14), metode berbeda (0510 lawan 0522),
     * dan yang kedua belum punya profil. Tanpa pengecualian ini buret digital
     * mendarat di lembar gravimetri buret kaca, dihitung dengan rumus yang
     * salah, tanpa satu pun error.
     *
     * Dicocokkan dengan aturan yang sama (huruf kecil, spasi dirapikan,
     * substring). Bawaan kosong — tiga puluhan profil lain tidak berubah.
     *
     * @return list<string>
     */
    public function namaBukanMilik(): array
    {
        return [];
    }

    /** Kode Formula GUM buat besaran ini (`Formula::KODE_GUM_*`). */
    abstract public function kodeFormula(): string;

    /**
     * Versi rumus yang SEDANG dijalankan kode profil ini, dari log metode yang
     * append-only (mis. `TEKANAN-2026.09.28-1`). `null` = profil ini belum
     * dicatat di log metode mana pun — tiga puluhan profil lama.
     *
     * Kalau tidak null, versi ini distempelkan ke `parameter.versi_rumus` versi
     * formula pertama (`RumusKalibrasi`), ditulis ke jejak tiap hasil hitung,
     * dan diadu `CalibrationValidator` sebelum sertifikat terbit.
     */
    public function versiRumus(): ?string
    {
        return null;
    }

    /**
     * Alasan sesi ini TIDAK boleh terbit walau hitungannya lengkap — keputusan
     * metode yang belum diambil Technical Manager. `CalibrationValidator`
     * menjadikan tiap butirnya ERROR `menunggu_keputusan_tm`; tidak ada
     * "setujui tetap" untuk ini.
     *
     * Beda dengan `peringatanSesi()` (boleh dikonfirmasi admin) dan dengan
     * `penghalangSesi` (sesi tidak dihitung sama sekali): di sini angkanya
     * DIHITUNG, dua versinya ditampilkan berdampingan, tapi yang mana yang
     * sah belum diputuskan.
     *
     * Bawaannya membaca daftar penahanan per jenis alat di
     * `config/sertifikat.php` (`profil_ditahan`, kunci = [kode]) lewat
     * `PenahananProfil::butirDariConfig()` — profil yang tidak ada di daftar itu
     * tetap kosong. Profil yang punya sumber penahanan sendiri (Tekanan dan
     * Piston, dari log metode) menimpa method ini dan memanggil `parent::` supaya
     * daftar config tetap berlaku. Satu hook, bukan dua.
     *
     * @return list<array{penyimpangan: string, pesan: string, konteks: array<string, mixed>}>
     */
    public function penahanTerbit(CalibrationSession $sesi): array
    {
        return PenahananProfil::butirDariConfig($this->kode(), $this->varianPenahan($sesi));
    }

    /**
     * Varian sesi untuk entri `profil_ditahan` yang dibatasi `varian` (kode
     * huruf kecil), atau `null` bila profil ini tidak membedakan varian. Entri
     * ber-`varian` yang bertemu `null` MENAHAN (lihat
     * `PenahananProfil::butirDariConfig()`); jadi profil yang varian-nya per sesi
     * wajib menimpa ini sebelum entri semacam itu ditulis.
     */
    public function varianPenahan(CalibrationSession $sesi): ?string
    {
        return null;
    }

    /** Nama besaran buat metadata Formula (`ph`, `turbidity`, ...). */
    abstract public function besaran(): string;

    /**
     * Dari mana lantai CMC profil ini dibaca: `kemampuan` | `acuan` | `tidak_ada`
     * (lihat [SumberCmc]). Studio memakainya supaya sunting CMC yang tidak
     * berpengaruh tidak lewat diam-diam.
     */
    public function sumberCmc(): string
    {
        return SumberCmc::untuk($this);
    }

    /**
     * Resolusi alat buat satu titik ukur, kalau alatnya beda resolusi per titik
     * (mis. Turbidimeter 0,01/0,1/1). `null` = resolusi seragam — pemakai jatuh
     * ke `equipments.resolusi` yang tunggal. Default null; profil yang perlu
     * override.
     */
    public function resolusiTitik(float $titikUkur): ?float
    {
        return null;
    }

    /**
     * MAX STDEV PER KELOMPOK untuk lembar PERHITUNGAN (butir TM spectrophotometer#43),
     * bagi alat yang budget-nya disusun per kelompok titik (Spectrophotometer:
     * Holmium / Didynium / %T). Kunci `max_stdev` bawaan lembar (satu angka untuk seluruh
     * tabel) tidak cukup untuk alat itu: master punya tiga sel MAX STDEV terpisah.
     *
     * `$titikTabel` = baris titik tabel lembar PERHITUNGAN (`titik_ke`, `standard_nominal`,
     * `pembacaan[].nilai`) yang SUDAH disaring pemanggil (`PerhitunganBuilder`: tabel After,
     * titik aktif). Default `null` = alat tidak punya kelompok; lembar tidak
     * menampilkan baris tambahan, persis perilaku sebelum hook ini ada. Profil bergrup juga
     * memulangkan `null` bila tidak ada satu titik pun yang terhitung.
     *
     * @param  list<array<string, mixed>>  $titikTabel
     * @return list<array{grup: string, judul: string, satuan: string, max_stdev: float|null, jumlah_titik: int, dikecualikan_nm: list<float>}>|null
     */
    public function maxStdevPerKelompok(array $titikTabel): ?array
    {
        return null;
    }

    /**
     * `peran_sensor` baris mentah yang BUKAN pembacaan UUT: nominal keping balok
     * ukur / slot standar yang disimpan di sumbu yang sama dengan pembacaan.
     *
     * Lembar PERHITUNGAN (`PerhitunganBuilder`) merata-rata SEMUA baris satu
     * titik. Untuk alat yang menyimpan nominal standarnya sebagai baris mentah
     * (Micrometer `mikro_balok`, Jangka Sorong `js_*_nominal`), baris itu ikut
     * terbaca sebagai pembacaan dan layar approval menampilkan rata-rata,
     * koreksi, dan stdev yang salah — sementara sertifikat (dari hasil tersimpan)
     * benar. Profil yang menyimpan baris seperti itu menyebutnya di sini; default
     * kosong = semua baris adalah pembacaan, perilaku lama.
     *
     * @return list<string>
     */
    public function peranBukanPembacaan(): array
    {
        return [];
    }

    /**
     * Jumlah desimal buat nampilin nilai di titik ini (turunan resolusi). Dikirim
     * ke lembar perhitungan & sertifikat biar angkanya dipad ke resolusi tanpa
     * buang nol belakang (4,60 tetap 4,60). Default null.
     */
    public function desimalTitik(float $titikUkur): ?int
    {
        return null;
    }

    /**
     * Satuan yang berlaku DI TITIK ini. `null` = alatnya bersatuan seragam,
     * pemanggil jatuh ke `equipments.satuan` yang tunggal.
     *
     * Kebanyakan alat nggak perlu override: pH selalu pH, Turbidimeter selalu
     * NTU. Yang butuh cuma alat yang nyampur satuan dalam satu lembar —
     * Conductivity baca 25 & 1412 dalam µS/cm tapi 111 dalam mS/cm, dan
     * ambang pindahnya beda-beda per alat pelanggan.
     *
     * Ada di kelas induk (bukan cuma di profil Conductivity) supaya pemanggil
     * bersama — `CalibrationResource`, sertifikat, lembar perhitungan — bisa
     * nanya satu cara buat semua alat, tanpa `if (alat == conductivity)`.
     */
    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        return null;
    }

    /**
     * Konversi nilai budget -> satuan alat pelanggan buat baris SERTIFIKAT.
     *
     * `null` = tidak ada konversi, dan itu jawaban buat hampir semua alat:
     * budget-nya memang hidup dalam satuan yang sama dengan yang dicetak.
     *
     * Yang butuh ini cuma alat yang budget-nya SENGAJA dipindah ke satuan lain
     * sebelum dihitung. Flowmeter satu-satunya sejauh ini: pembacaan m3/h,
     * kg/h, GPM semuanya diubah ke Lpm dulu supaya satu mesin hitung melayani
     * semua satuan. Yang tercetak untuk pelanggan harus balik ke satuan
     * alatnya — master melakukan hal yang sama
     * (`SERTIFIKAT!E26 = 'PERHITUNGAN FC'!D63 / DATABASE!$S$22`).
     *
     * Balikannya sengaja closure, bukan faktor: satuan berbasis massa butuh
     * densitas fluida, dan densitas itu dibaca PER TITIK, bukan per sesi.
     *
     * Closure memulangkan `null` kalau nilainya tidak bisa dikonversi (mis.
     * satuan massa tanpa densitas). Pemanggil WAJIB memperlakukan itu sebagai
     * "jangan cetak angka", bukan jatuh diam-diam ke nilai budget — angka
     * dalam satuan yang salah tanpa tanda apa pun persis bentuk kekeliruan
     * yang bikin hook ini ada.
     *
     * @return array{satuan: string, ubah: \Closure(float, int): ?float}|null
     */
    public function cetakDalamSatuanAlat(CalibrationSession $sesi): ?array
    {
        return null;
    }

    /**
     * Keterangan kolom "Remark" buat titik ini — nama parameter atau judul
     * kelompoknya. `null` = titiknya nggak punya keterangan, kolomnya kosong.
     *
     * Dipakai dua arah: sertifikat ngelompokin barisnya lewat kolom ini
     * (Chlorine: `Free Chlorine` vs `Total Chlorine`; Spectrophotometer: tiga
     * blok filter), dan layar riwayat/approval butuh label yang SAMA biar tabel
     * di HP nggak beda dari PDF-nya.
     *
     * Ada di kelas induk — bukan cuma di dua profil yang ngisi — supaya
     * pemanggilnya bisa nanya satu cara buat semua alat. Sebelumnya
     * `CertificateSnapshotBuilder` kepaksa `method_exists()`, yang artinya
     * salah ketik nama method di profil baru nggak bakal ketahuan: kolomnya
     * cuma kosong diam-diam.
     */
    public function remarkTitik(float $titikUkur): ?string
    {
        return null;
    }

    /**
     * Remark satu titik bila yang membedakannya `titik_ke`, bukan nominalnya.
     *
     * Bawaannya [remarkTitik]. Ada karena Jangka Sorong mencetak TIGA tabel
     * (Outside/Inside/Depth) yang nominalnya sama persis — 25, 50, 100 mm muncul
     * di Outside DAN Inside — jadi remark dari nominal saja menaruh baris Inside
     * di kelompok Outside, dan U95 kelompok Outside tercetak untuk titik Inside.
     * Remark juga kunci pengelompokan tabel sertifikat (satu judul, satu baris
     * `Uncertainty U95% = ±`, satu `k` per kelompok).
     */
    public function remarkTitikKe(int $titikKe, float $titikUkur): ?string
    {
        return $this->remarkTitik($titikUkur);
    }

    /**
     * Pengali tanda kolom `Correction` di SERTIFIKAT: `1` = Standard − UUT (bawaan
     * semua alat), `-1` = UUT − Standard.
     *
     * Cuma Sieve yang `-1`: sertifikat masternya menulis `Correction = H20 − E20`
     * — opening terukur dikurangi nominal — di bawah kepala kolom yang sama.
     * Mencetak tanda bawaan membuat sertifikat kita berlawanan tanda dengan yang
     * lab terbitkan untuk sieve yang sama. Yang disimpan di
     * `uncertainty_calculations.koreksi` TIDAK berubah — ini cuma cara cetaknya.
     */
    public function tandaKoreksiSertifikat(): int
    {
        return 1;
    }

    /**
     * Baris keterangan yang dicetak DI ATAS tabel `CALIBRATION REPORT`, sebelum
     * kepala kolom Standard/UUT/Correction — beda dari `catatan` di snapshot
     * (dua baris baku DI BAWAH tabel) dan beda dari [remarkTitik] (per baris,
     * bukan sekali per sertifikat). `null` = alat ini nggak punya apa-apa buat
     * dicetak di situ, dan barisnya nggak muncul sama sekali — sertifikat lima
     * alat lain nggak berubah bentuk.
     *
     * Session-aware (bukan cuma `float $titikUkur` kayak [remarkTitik]) karena
     * isinya bisa beda tiap sesi — Viscometer override ini buat `Spindel No. :
     * 1,2,7` / `Speed (rpm) : 63,62,62`, dan spindle/rpm yang dipakai beda tiap
     * kali alat ini dikalibrasi. Lihat `SERTIFIKAT.csv` baris 18.
     */
    public function catatanAtasTabelHasil(CalibrationSession $sesi): ?string
    {
        return null;
    }

    /**
     * Koefisien determinasi (R²) satu KELOMPOK titik tercetak — kolom `R2` di
     * blok `%T` sertifikat Spectrophotometer. `null` = alat ini nggak nyetak
     * kolom itu, dan kolomnya nggak muncul sama sekali (bukan muncul kosong).
     *
     * ## Kenapa se-kelompok, bukan per titik kayak `remarkTitik()`
     *
     * R² itu pernyataan tentang SEKUMPULAN titik: seberapa rapat pasangan
     * (nilai standar, pembacaan alat) jatuh di satu garis. Satu titik nggak
     * punya R², dan nanya "R² titik ke-3 berapa" itu pertanyaan yang nggak ada
     * jawabannya. Makanya yang masuk seluruh baris kelompoknya sekaligus,
     * persis kayak U95 & faktor cakupan yang juga lahir per kelompok.
     *
     * Barisnya dateng udah dikelompokkan sama pemanggilnya (`remark` yang sama
     * = satu tabel tercetak), dan urutannya urutan cetak.
     *
     * @param  list<array{standard_value: float|null, unit_under_test: float|null}>  $baris
     */
    public function koefisienDeterminasi(array $baris): ?float
    {
        return null;
    }

    /**
     * Koreksi negatif yang MEMBULAT KE NOL dicetak pakai tanda minus atau nggak.
     *
     * Ini murni soal cetak — nilai mentahnya nggak kena sama sekali, dan
     * PASS/FAIL tetap diadu ke `koreksi` asli.
     *
     * Bukan aturan metrologi, melainkan format sel di master masing-masing
     * alat, dan masternya emang beda satu sama lain:
     *
     *  - Kertas Turbidimeter `0189-CAL-624` nyetak `-0,00` (koreksi -0,004) dan
     *    `-0,0` (koreksi -0,02) — diadu ke kertasnya langsung 10 Agt 2026. pH &
     *    Chlorine ikut pola yang sama. TAPI PDF master workbook turbidimeter
     *    (`master-olah-data-turbidimeter`) nyetak `0.00` / `0.0` tanpa minus; dua
     *    bukti itu bertentangan, jadi turbidimeter DITAHAN di `true` (perilaku
     *    lama) menunggu konfirmasi pemilik (koordinator, 10 Nov 2026).
     *  - PDF master Centrifuge, Dial Indicator, TITS, Micrometer, dan Tachometer
     *    nyetak `0.0`/`0.00` tanpa minus (G0-b P4) — override `false` di profilnya.
     *    Load Cell, Pressure, dan Timbangan belum terbukti dari PDF, jadi tidak
     *    diubah.
     *  - Master Conductivity nyimpen angka yang SAMA PERSIS kayak kita
     *    (`SERTIFIKAT STYLE 1` baris 35: `25` · `25.04` · `-0.03999999999999915`)
     *    tapi nyetaknya `0,0`, tanpa minus. Master Spectrophotometer sama:
     *    koreksi titik 0 %T & 100 %T dua-duanya negatif, dua-duanya kecetak
     *    `0,0`.
     *
     * Jadi jawabannya nggak bisa diturunkan dari nalar "tanda minus itu
     * informasi" — dua dokumen resmi lab jawabnya beda buat angka yang sama.
     * Default `true` (tanda dipertahankan) karena itu yang berlaku di empat
     * dari enam alat; yang beda cuma override sendiri.
     */
    public function tandaNolDicetak(): bool
    {
        return true;
    }

    /**
     * [tandaNolDicetak] untuk SATU sesi. Bawaannya meneruskan ke [tandaNolDicetak],
     * jadi profil lain tidak bergeser. Profil yang tanda minus nolnya jadi
     * parameter keputusan metode (Turbidimeter, `turbidimeter.tanda_minus_nol`)
     * menimpanya dan membaca pilihan yang berlaku pada `tanggal_kalibrasi` sesi.
     *
     * Dipanggil `CertificateSnapshotBuilder` (dibekukan per baris di snapshot) dan
     * `CalibrationResource` (tabel hasil di layar) — dua tempat yang HARUS sama.
     */
    public function tandaNolDicetakUntukSesi(CalibrationSession $sesi): bool
    {
        return $this->tandaNolDicetak();
    }

    /**
     * Peringatan khas alat ini buat SATU sesi, di luar aturan umum validator.
     *
     * Balikin daftar `[kode, pesan]`; `CalibrationValidator` yang mbungkus jadi
     * temuan tingkat PERINGATAN — nahan approve sekali, dan admin boleh lanjut
     * secara sadar. Bukan ERROR: yang diperingatin di sini hal yang mungkin
     * benar, bukan yang pasti salah.
     *
     * Ada di sini supaya validator bersama nggak perlu tau nama alat mana pun.
     * Alat yang nggak punya peringatan khusus nggak override apa-apa.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        return [];
    }

    /**
     * Apa larutan/standar acuan alat ini PUNYA kurva suhu (nilai acuannya
     * bergeser ikut suhu larutan, kayak buffer pH)?
     *
     * Dipakai [\App\Services\CalibrationValidator] buat mbedain dua hal yang di
     * tabel `standards` kelihatan sama persis — `koefisien_suhu` NULL:
     *
     *  - **data kurvanya belum diisi** → suhu yang susah-susah dicatat teknisi
     *    kebuang percuma, pantas diperingatin; dan
     *  - **standarnya emang nggak berkurva** (turbidity, chlorine) → NULL itu
     *    jawaban yang benar, bukan data yang bolong.
     *
     * Default `true` karena profil pertama (pH) emang berkurva. Profil yang
     * standarnya dibaca nominal apa adanya override jadi `false` — kalau nggak,
     * tiap sertifikatnya ke-flag `valid: false` gara-gara temuan yang sebenernya
     * perilaku yang diharapkan.
     */
    public function standarBerkurvaSuhu(): bool
    {
        return true;
    }

    /**
     * Nama unit pemanas yang KODE-nya tersimpan di
     * `calibration_sessions.alat_bantu`.
     *
     * Kolomnya menyimpan kode (`A`, `B`, `satu`, `dua`), bukan nama — dan kode
     * itu cuma punya arti di daftar `pilihan` yang profil ini sendiri yang
     * menulisnya. Layar detail admin menampilkan pilihan teknisi supaya bisa
     * diadu dengan lembar cetaknya; tanpa hook ini yang tampil huruf `A`, yang
     * sama nggak berartinya dengan tidak menampilkan apa pun.
     *
     * Diresolusi DI SINI, bukan di sisi HP, dan itu bukan selera. Unit yang
     * dipilih menentukan dua komponen budget, dan daftarnya bertambah begitu
     * lab beli dryblock baru. Peta kode→nama yang disalin ke HP bakal
     * ketinggalan diam-diam: kode baru tampil mentah, nol error, dan yang
     * membaca layar itu justru orang yang lagi memutuskan menerbitkan
     * sertifikat.
     *
     * Default null — tujuh belas alat lain nggak punya alat bantu, dan
     * memaksakan mereka mengisi hook ini cuma bikin belasan override kosong.
     */
    public function labelAlatBantu(?string $kode): ?string
    {
        return null;
    }

    /**
     * Bentuk lembar kerja (struktur bagian/field/tabel) — yang dulu di
     * `LembarKerjaTemplate::phMeter()`. Dibaca langsung layar input mobile.
     *
     * @return array<string, mixed>
     */
    abstract public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array;

    /**
     * Bentuk KERTASNYA buat pindai foto — bukan isinya.
     *
     * Dikirim ikut bentuk lembar kerja supaya mobile tinggal meneruskannya ke
     * `POST /raw-measurements/extract-from-photo` tanpa perlu hafal alat mana
     * yang kertasnya bentuknya beda.
     *
     *  - `kolom_suhu`: tiap sel isinya sepasang angka (pembacaan + suhu °C).
     *  - `standar_di_baris`: standarnya turun ke bawah & Repeat berjajar ke
     *    kanan (kebalikan lembar pH).
     *
     * Default-nya bentuk lembar pH karena lima profil pertama semuanya begitu.
     * Yang override cuma yang kertasnya beneran beda — dan bedanya bukan soal
     * rapi-rapian: prompt & skema JSON yang dikirim ke model dibangun dari dua
     * penanda ini, jadi salah nilai berarti model diminta membaca kolom suhu
     * yang nggak pernah ada di kertasnya.
     *
     *  - `didukung`: kertasnya masih muat di bentuk yang bisa dituturkan ke
     *    pembaca foto. `false` = jalur pindai AI DITOLAK buat alat ini, bukan
     *    dijalankan dengan bentuk yang salah.
     *
     * Kenapa `didukung` perlu ada padahal dua penanda di atas kelihatan cukup:
     * dua-duanya cuma bisa menggambarkan lembar "titik ukur × Repeat". Lembar
     * Autoklaf bentuknya matriks — tujuh baris besaran campur (suhu, tekanan,
     * jam) × lima titik waktu — dan nggak ada kombinasi `kolom_suhu` /
     * `standar_di_baris` yang menggambarkannya. Tanpa penanda ketiga, lembar
     * itu diam-diam diperlakukan sebagai lembar pH: model diminta membaca tabel
     * yang nggak pernah ada di kertasnya, dan yang balik ke teknisi cuma angka
     * ngawur yang kelihatan wajar.
     *
     * ## `didukung` vs `lokal` — DUA gerbang, dua akibat yang beda
     *
     * Keduanya menjawab pertanyaan yang berbeda, dan menyatukannya pernah
     * melebarkan batas data tanpa ada yang berniat begitu (27 Agt 2026, waktu
     * TIDS dinyalakan):
     *
     *  - **`didukung`** menggerbangi `POST /raw-measurements/extract-from-photo`
     *    — jalur AI Vision CLOUD, yang **mengirim foto lembar kerja pelanggan ke
     *    layanan pihak ketiga** (Gemini/Anthropic). Dia menjawab: "kertas alat
     *    ini muat di bentuk `titik ukur × Repeat` yang bisa dituturkan lewat dua
     *    penanda di atas?" Menyetelnya `true` **melebarkan batas data**, jadi
     *    dia cuma boleh naik kalau jawabannya beneran ya.
     *  - **`lokal`** menggerbangi tombol `FOTO TABEL INI` di aplikasi — ML Kit,
     *    **sepenuhnya di perangkat**, citranya tidak pernah keluar HP. Dia
     *    menjawab pertanyaan yang jauh lebih longgar: "pemeta di HP bisa
     *    menjangkar baris & kolom kertas ini?" Kertas yang barisnya dijangkar
     *    TULISAN (`Set point 1`, `Temp. Disk 1`) memenuhi yang kedua tanpa
     *    memenuhi yang pertama.
     *
     * Bawaannya `lokal` mengikuti `didukung`, jadi tujuh belas profil yang tidak
     * menyebutnya tidak berubah perilakunya. Yang perlu memisahkannya cuma
     * profil yang jalur lokalnya hidup sementara bentuk dua-penandanya tidak —
     * dan profil begitu wajib menyebut **dua-duanya**, supaya pilihan itu
     * tertulis, bukan tersirat.
     *
     * @return array{kolom_suhu: bool, standar_di_baris: bool, didukung?: bool, lokal?: bool}
     */
    public function bentukPindaiFoto(): array
    {
        return ['kolom_suhu' => true, 'standar_di_baris' => false, 'didukung' => true, 'lokal' => true];
    }

    /**
     * Pasangan TERCETAK "titik ukur → larutan standarnya", persis kayak di
     * formulir kertas: baris 7,00 di lembar pH cuma boleh diisi pakai pH Buffer
     * Solution 7, nggak pernah yang lain.
     *
     * Kunci `standar` isinya kunci pencocokan yang sama dipakai
     * `STANDARD_TERCETAK` (nama master ATAU serial), jadi satu sumber kebenaran
     * — bukan daftar kedua yang bisa jalan sendiri.
     *
     * Kenapa ada: sebelum ini titik ukur nggak punya pasangan sama sekali.
     * Teknisi milih sendiri dari dropdown berisi SELURUH master standar, satu
     * dropdown per titik. Salah pilih nggak keliatan salah — sampai muncul di
     * sertifikat: sesi pH 7 Agt 2026 kepilih Buffer 4 di titik 7,00, dan kolom
     * Correction-nya kecetak `-2,99` (= 4,0092 − 7,00) di antara dua angka yang
     * wajar. Pasangannya emang nggak pernah jadi keputusan teknisi; itu
     * tercetak di formulirnya.
     *
     * Balikin `[]` = profil ini nggak punya pasangan tetap, dan layar jatuh ke
     * pilihan manual kayak dulu.
     *
     * @return list<array{titik: float, standar: list<string>}>
     */
    public function standarPerTitik(): array
    {
        return [];
    }

    /**
     * Sedekat apa `titik_ukur` boleh meleset dari nilai di [standarPerTitik]
     * dan masih dianggap titik yang sama.
     *
     * Bukan `===`: titik chlorine kesimpen sebagai nilai standar SESUDAH
     * koreksi suhu (1,7401, bukan 1,74). Dipakai relatif ke nilai titik supaya
     * satu angka ini kepakai baik di 1,74 mg/L maupun 1000 NTU.
     */
    protected const TOLERANSI_PASANGAN_TITIK = 0.02;

    /**
     * Stempel `standard_id` ke tiap baris tabel hasil, dari pasangan tercetak
     * [standarPerTitik]. Dipanggil profil sesudah bentuknya jadi.
     *
     * Yang nggak ketemu pasangannya dibiarin `null` — layar bakal nawarin
     * pilihan manual buat titik itu doang, bukan buat semuanya. Standar yang
     * kepasang tapi belum keseed di master juga `null`, dengan alasan yang sama
     * kayak `tautkanStandar`: baris yang hilang lebih berbahaya daripada baris
     * yang belum ketaut.
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    /**
     * Master `standards` yang boleh ditautkan ke lembar alat ini.
     *
     * SATU PINTU buat kedua belas profil. Sebelum ini tiap profil menyalin
     * query yang sama, dan salinannya sama-sama kehilangan dua hal:
     *
     * **1. Saringan organisasi.** Baris standar tercetak bisa tertaut ke master
     * milik lab LAIN — dan yang ikut ke layar (lalu berpotensi ke sertifikat)
     * nomor sertifikat & ketertelusuran lab itu. Buat lab terakreditasi,
     * ketertelusuran yang menunjuk dokumen milik orang lain itu temuan audit
     * yang paling mahal jenisnya. Lebih jauh: `standard_id` yang bocor ikut
     * dipakai menurunkan kalibrator sesi, jadi teknisi lab kedua bakal ditolak
     * sistem dengan pesan menyebut kolom yang nggak pernah dia ketik.
     *
     * **2. Prioritas nama atas serial** — lihat [cocokkanStandar].
     *
     * > **`$equipment` null berarti TANPA saringan organisasi — dan barisnya
     * > membawa lebih dari label.** `when(false, ...)` tidak memasang `where`
     * > apa pun, jadi yang pulang seluruh baris `standards` milik SEMUA lab,
     * > lengkap dengan `no_sertifikat`, `tertelusur_ke`, `serial_number`, dan
     * > `id` yang bisa diklik di dropdown. Pemanggil HTTP WAJIB menyertakan
     * > konteks organisasi: `CalibrationController::lembarKerja()` memakai alat
     * > semu ber-`organization_id` pemanggil waktu `equipment_id` tidak
     * > dikirim. Dijaga `LembarKerjaTidakBocorLintasLabTest`.
     * >
     * > Null tetap diterima buat uji BENTUK lembar — di sana cuma ada satu
     * > organisasi, jadi tidak ada yang bisa bocor ke mana pun.
     *
     * @return Collection<int, Standard>
     */
    protected function masterStandarTertaut(?Equipment $equipment): Collection
    {
        return Standard::query()
            ->whereNull('parameter_kondisi')
            ->when(
                $equipment?->organization_id !== null,
                fn ($q) => $q->where('organization_id', $equipment->organization_id),
            )
            ->get(['id', 'nama', 'merk', 'serial_number', 'no_sertifikat', 'tertelusur_ke']);
    }

    /**
     * Unit THERMOHYGRO milik lab pemilik alat — isian dropdown
     * "Environmental Meter Used".
     *
     * Kembarannya [masterStandarTertaut], dan saringannya kebalikan:
     * thermohygro justru DIKENALI dari `parameter_kondisi` yang terisi (di
     * situlah koreksi suhu/kelembapannya disimpan).
     *
     * Saringan organisasinya sama pentingnya. Dropdown yang menawarkan
     * termohigrometer milik lab lain bukan cuma salah pilihan: `standard_id`
     * yang kepilih masuk ke sesi, koreksi kondisi lingkungannya dibaca dari
     * sertifikat lab itu, dan angkanya kecetak di sertifikat lab ini. Dan
     * `$equipment` null mematikan saringan itu — lihat peringatan di
     * [masterStandarTertaut].
     *
     * @return Collection<int, Standard>
     */
    protected function masterThermohygro(?Equipment $equipment, array $kolom = ['id', 'nama', 'parameter_kondisi']): Collection
    {
        return Standard::query()
            ->whereNotNull('parameter_kondisi')
            ->when(
                $equipment?->organization_id !== null,
                fn ($q) => $q->where('organization_id', $equipment->organization_id),
            )
            ->get($kolom);
    }

    /**
     * Satu field lembar kerja, bentuk baku yang dibaca HP.
     *
     * Dulu disalin `private` di enam belas profil — identik semua kecuali dua.
     * Yang menyalinnya bukan kecerobohan: waktu profil pertama ditulis belum
     * kelihatan bakal ada enam belas. Yang membuatnya berbahaya baru muncul
     * belakangan — perbaikan pada satu salinan tidak pernah sampai ke lima
     * belas lainnya, dan bentuk yang lama-lama menyimpang tidak menerbitkan
     * satu pun error. Persis yang sudah kejadian pada aturan pencocokan nama
     * alat; lihat docblock [CalibrationProfileRegistry::untukNamaAlat].
     *
     * `$ekstra` disebar PALING BELAKANG. Cuma Autoklaf yang mengisinya
     * (`di_kertas`), dan buat dua puluh empat profil lain sebaran larik kosong
     * tidak menambah kunci apa pun — bentuk keluarannya sama persis seperti
     * sebelum helper ini diangkat.
     *
     * @param  list<array<string, mixed>>  $pilihan
     * @param  array{kode: string, nilai: list<string>}|null  $tampilKalau
     * @param  array<string, mixed>  $ekstra  kunci tambahan khas satu lembar
     * @return array<string, mixed>
     */
    protected function field(
        string $kode,
        string $label,
        string $tipe,
        ?string $sumber = null,
        ?string $satuan = null,
        array $pilihan = [],
        bool $hanyaAdmin = false,
        ?array $tampilKalau = null,
        array $ekstra = [],
    ): array {
        return [
            'kode' => $kode,
            'label' => $label,
            'tipe' => $tipe,
            'wajib' => false,
            'sumber' => $sumber,
            'satuan' => $satuan,
            'pilihan' => $pilihan,
            'hanya_admin' => $hanyaAdmin,
            'tampil_kalau' => $tampilKalau,
            ...$ekstra,
        ];
    }

    /**
     * Isi dropdown "Environmental Meter Used" dengan unit yang tercetak di kop
     * master lembar ini, disaring ke lab pemilik alat.
     *
     * ## Dua bentuk `THERMOHYGRO_TERCETAK`, dan dua-duanya sah
     *
     * Konstanta itu ditulis dua gaya di repo ini, dan bedanya bukan
     * kecerobohan — dia mengikuti masternya:
     *
     *  - **larik string** (`['TH-1', 'TH-2', …]`) untuk lembar yang kop
     *    masternya cuma menawarkan daftar unit tanpa membedakan Inlab/Insitu;
     *  - **larik objek** (`[['label' => 'TH-1', 'grup' => 'Inlab'], …]`) untuk
     *    lembar yang kopnya memisahkan keduanya.
     *
     * Yang objek boleh membawa kunci TAMBAHAN, dan kunci itu diteruskan apa
     * adanya ke belakang `grup` — `di_kertas` (Spektrofotometer, Viscometer)
     * dan `tercetak` (Autoklaf) lahir dari situ. Menyeragamkan konstantanya
     * berarti mengubah data yang menuruti kertas lab, jadi yang diseragamkan
     * pembacanya, bukan datanya.
     *
     * Profil yang konstantanya bernama lain tetap override — lihat
     * [Profiles\TidsProfile::isiPilihanThermohygro], yang `THERMOHYGRO_TERCETAK`
     * miliknya sudah dipakai untuk hal yang BERBEDA.
     *
     * ## Syarat pakai
     *
     * Profil yang memanggil ini WAJIB punya `THERMOHYGRO_TERCETAK` sendiri.
     * Kelas ini SENGAJA tidak menyediakan nilai bawaan: bawaan larik kosong
     * bikin dropdown-nya terbit kosong tanpa satu pun error, dan lembar
     * terakreditasi yang kehilangan kolom "Environmental Meter Used" itu temuan
     * audit. Yang menjaganya lebih dulu `ThermohygroSemuaLembarTest`, yang
     * menyapu SEMUA profil terdaftar dan menuntut dropdown-nya terisi.
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    protected function isiPilihanThermohygro(array $bentuk, ?Equipment $equipment = null): array
    {
        $master = $this->masterThermohygro($equipment)->pluck('id', 'nama');

        $pilihan = [];

        foreach (static::THERMOHYGRO_TERCETAK as $unit) {
            $label = is_array($unit) ? $unit['label'] : $unit;
            $id = $master[$label] ?? null;

            if ($id === null) {
                continue;
            }

            $pilihan[] = [
                'nilai' => (string) $id,
                'label' => $label,
                'grup' => is_array($unit) ? $unit['grup'] : 'Thermohygro lab',
                ...(is_array($unit) ? array_diff_key($unit, ['label' => null, 'grup' => null]) : []),
            ];
        }

        foreach ($bentuk['bagian'] as $i => $bagian) {
            foreach ($bagian['field'] ?? [] as $j => $field) {
                if (($field['kode'] ?? null) === 'thermohygro_standard_id') {
                    $bentuk['bagian'][$i]['field'][$j]['pilihan'] = $pilihan;
                }
            }
        }

        return $bentuk;
    }

    /**
     * Terapkan tautan standar ↔ alat dari DATA (`standar_profil`, keputusan
     * pemilik 9 Des 2026) ke baris `usage_check` bentuk lembar. Tanpa baris
     * tautan untuk profil ini bentuknya dikembalikan apa adanya, jadi lembar
     * tetap ikut `STANDARD_TERCETAK`. Dipanggil di pintu lembar kerja HTTP
     * (`CalibrationController::lembarKerja`), sesudah `bentukLembarKerja()`.
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    public function terapkanStandarProfil(array $bentuk, ?Equipment $equipment): array
    {
        return app(StandarProfilTertaut::class)->terapkan($bentuk, $equipment?->organization_id, $this->kode());
    }

    /**
     * Tempelkan standar terdaftar ke baris `Standard Used` yang TERCETAK di
     * lembar, lewat `STANDARD_TERCETAK` milik profilnya.
     *
     * `terdaftar => false` sengaja tetap dikirim untuk baris yang tidak ketemu
     * di master: barisnya memang tercetak di kertas, jadi menghilangkannya dari
     * bentuk lembar membuat teknisi mengira kertasnya berubah.
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    protected function tautkanStandarTercetak(array $bentuk, ?Equipment $equipment): array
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

    /**
     * Baris CMC lampiran akreditasi buat alat ini, disaring ke lab pemiliknya.
     *
     * Dicocokkan lewat [namaAlatKemampuan] — ejaan lampiran, bukan
     * `nama_alat` yang diketik teknisi. Balik `null` kalau labnya belum punya
     * barisnya; pemanggil wajib memperlakukan itu sebagai "tidak ada lantai
     * CMC", bukan nol.
     */
    protected function kemampuanSesi(Equipment $equipment): ?CalibrationCapability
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
            ->first();
    }

    /**
     * Cocokkan satu baris standar tercetak ke master: **NAMA dulu, serial
     * belakangan.**
     *
     * Urutan ini bukan kosmetik, dan pelajarannya sudah dibayar dua kali:
     *
     * - Empat botol gas Rigas di master Gas Detector ber-S/N `WO0125576` yang
     *   SAMA (satu order pengisian, empat campuran). Pencarian yang menerima
     *   serial lebih dulu memulangkan botol paling depan untuk KEEMPAT titik —
     *   seluruh sertifikat mencetak "Carbon Monoxide (CO)" sebagai gas acuan,
     *   termasuk baris oksigen.
     * - Dua baris master lab ini berbagi seri `23P1005`: sensor RTD dan
     *   kalibrator Yokogawa CA 150 yang menempel padanya. Satu `first()` yang
     *   menerima nama ATAU serial sekaligus bikin yang menang cuma yang ID-nya
     *   terkecil, jadi baris Yokogawa di lembar tertaut ke dokumen SENSOR.
     *   Merknya kebetulan sama jadi angkanya nggak salah — yang salah nomor
     *   sertifikat & ketertelusurannya.
     *
     * Nama selalu lebih spesifik. Buat baris yang serialnya memang unik
     * hasilnya identik, karena namanya pun cocok.
     *
     * @param  Collection<int, Standard>  $master
     * @param  list<string>  $kunci
     */
    protected function cocokkanStandar(Collection $master, array $kunci): ?Standard
    {
        return $master->first(fn (Standard $s): bool => in_array($s->nama, $kunci, true))
            ?? $master->first(fn (Standard $s): bool => in_array($s->serial_number, $kunci, true));
    }

    protected function tautkanStandarTitik(array $bentuk, ?Equipment $equipment = null): array
    {
        $pasangan = $this->standarPerTitik();

        if ($pasangan === []) {
            return $bentuk;
        }

        $master = $this->masterStandarTertaut($equipment);

        $cocokkan = static function (float $titikUkur) use ($pasangan, $master): ?Standard {
            foreach ($pasangan as $p) {
                $batas = max(abs($p['titik']), 1.0) * self::TOLERANSI_PASANGAN_TITIK;

                if (abs($titikUkur - $p['titik']) > $batas) {
                    continue;
                }

                // NAMA dulu, serial belakangan — dan urutan ini bukan
                // kosmetik.
                //
                // Serial nggak dijamin unik antar standar. Keempat botol gas
                // Rigas di master Gas Detector ber-S/N `WO0125576` yang SAMA
                // (satu order pengisian, empat campuran), jadi pencarian yang
                // menerima serial lebih dulu memulangkan botol yang kebetulan
                // paling depan di koleksi untuk KEEMPAT titik. Akibatnya
                // seluruh sertifikat mencetak "Carbon Monoxide (CO)" sebagai
                // gas acuan keempat barisnya — termasuk baris oksigen.
                //
                // Nama selalu lebih spesifik. Buat sembilan alat lain yang
                // serialnya memang unik hasilnya identik, karena nama mereka
                // pun cocok.
                return $master->first(fn (Standard $s): bool => in_array($s->nama, $p['standar'], true))
                    ?? $master->first(fn (Standard $s): bool => in_array($s->serial_number, $p['standar'], true));
            }

            return null;
        };

        $stempel = static function (array $baris) use ($cocokkan): array {
            $standar = $cocokkan((float) $baris['titik_ukur']);

            return [
                ...$baris,
                'standard_id' => $standar?->id,
                'standard_nama' => $standar?->nama,
            ];
        };

        foreach ($bentuk['bagian'] as $i => $bagian) {
            foreach ($bagian['tabel'] ?? [] as $j => $tabel) {
                foreach ($tabel['baris'] ?? [] as $k => $baris) {
                    $bentuk['bagian'][$i]['tabel'][$j]['baris'][$k] = $stempel($baris);
                }

                // `baris_per_satuan` IKUT distempel.
                //
                // Alat yang satuannya bisa dipindah (Refractometer n20D/°Brix)
                // ngirim tabel cadangan per satuan, dan mobile nuker barisnya
                // waktu teknisi milih. Sebelum ini yang distempel cuma `baris`
                // bawaan, jadi begitu teknisi pindah ke °Brix titiknya bener
                // (2,5 & 40) tapi standarnya balik KOSONG — jatuh lagi ke
                // pilih-manual, persis lubang yang `standarPerTitik()` ada buat
                // nutup. Sesi pH 7 Agt 2026 kepilih Buffer 4 di titik 7,00 dan
                // Correction-nya kecetak `-2,99` gara-gara lubang yang sama.
                foreach ($tabel['baris_per_satuan'] ?? [] as $satuan => $barisSatuan) {
                    foreach ($barisSatuan as $k => $baris) {
                        $bentuk['bagian'][$i]['tabel'][$j]['baris_per_satuan'][$satuan][$k] = $stempel($baris);
                    }
                }
            }
        }

        return $bentuk;
    }

    /** Sedikit-dikitnya kolom pengulangan yang masuk akal buat lembar kerja. */
    public const MIN_KOLOM_PENGULANGAN = 2;

    /**
     * Sebanyak-banyaknya. Lembar kerja itu dicetak & diisi tangan — lebih dari
     * ini kolomnya kekecilan buat dibaca, dan nggak ada prosedur lab yang minta
     * sebanyak itu.
     */
    public const MAKS_KOLOM_PENGULANGAN = 10;

    /**
     * Batas bawah pengulangan PER TITIK yang ditegakkan server menurut
     * Instruksi Kerja alat ini — bukan sekadar yang sanggup dihitung kalkulator.
     *
     * Bawaannya sama dengan `MIN_KOLOM_PENGULANGAN` (2: di bawahnya simpangan
     * baku tidak ada), artinya TIDAK ada penegakan tambahan. Profil yang IK-nya
     * menyebut angka lebih besar menimpa method ini (Micrometer 5, Timer/
     * Stopwatch 3) — dan satu angka itu dipakai di empat tempat sekaligus:
     *
     *  - skema titik sesi (`batasTitik()['tabel'][*]['pengulangan']['min']`),
     *  - `?pengulangan=` di `GET /calibrations/lembar-kerja`,
     *  - jepitan `setelKolomPengulangan()`,
     *  - ERROR validator saat approve (`titikDiBawahPengulanganIK()`).
     *
     * Draf tetap boleh disimpan dengan pembacaan yang belum lengkap (teknisi
     * mengisi bertahap); yang ditahan penerbitannya. Jangan menurunkan angka
     * ini tanpa jawaban tertulis lab — n yang lebih kecil mengubah rata-rata
     * (dan koreksi tercetak) per titik, dan di alat yang Type A-nya lahir dari
     * pengulangan titik, juga u(A) dan veff.
     */
    public function minPengulanganIK(): int
    {
        return self::MIN_KOLOM_PENGULANGAN;
    }

    /**
     * Berapa pembacaan TERISI di satu titik, dari baris mentahnya — ukuran
     * yang dibandingkan dengan [minPengulanganIK].
     *
     * Bawaannya menghitung baris ber-nilai. Alat yang satu titiknya memuat
     * beberapa peran (balok ukur + pembacaan; standar + UUT) menimpa ini supaya
     * yang dihitung cuma pembacaan yang memang pengulangan.
     *
     * @param  Collection<int, RawMeasurement>  $barisTitik  baris satu `titik_ke`
     */
    public function pengulanganTerisi(Collection $barisTitik): int
    {
        return $barisTitik->filter(static fn ($b): bool => $b->pembacaan !== null)->count();
    }

    /**
     * Titik AKTIF sesi ini yang pembacaannya terisi kurang dari
     * [minPengulanganIK]. Kosong untuk profil tanpa penegakan tambahan.
     *
     * Satu sumber untuk `CalibrationValidator` (ERROR saat approve) dan
     * `kalibrasi:hitung-ulang` (laporan) — dua tempat yang menghitung sendiri-
     * sendiri adalah dua jawaban yang bisa berbeda diam-diam. Titik yang
     * sengaja dinonaktifkan (titik sesi) dan titik tanpa satu pun pembacaan
     * (itu urusan `titik_tidak_terhitung`) tidak ikut.
     *
     * @return list<array{titik_ke: int, titik_ukur: float|null, terisi: int, minimum: int}>
     */
    public function titikDiBawahPengulanganIK(CalibrationSession $sesi): array
    {
        $min = $this->minPengulanganIK();

        if ($min <= self::MIN_KOLOM_PENGULANGAN) {
            return [];
        }

        $set = TitikUkurSesi::dariSesi($sesi);
        $hasil = [];

        $perTitik = $sesi->rawMeasurements
            ->where('tahap', 'sesudah_adjustment')
            ->groupBy('titik_ke')
            ->sortKeys();

        foreach ($perTitik as $ke => $baris) {
            $titikUkur = $baris->first()?->titik_ukur;

            if (TitikUkurSesi::nonaktif($set, $titikUkur)) {
                continue;
            }

            $terisi = $this->pengulanganTerisi($baris);

            if ($terisi === 0 || $terisi >= $min) {
                continue;
            }

            $hasil[] = [
                'titik_ke' => (int) $ke,
                'titik_ukur' => is_numeric($titikUkur) ? (float) $titikUkur : null,
                'terisi' => $terisi,
                'minimum' => $min,
            ];
        }

        return $hasil;
    }

    /**
     * Jumlah kolom pengulangan bawaan lembar kerja HP (`GET
     * /calibrations/lembar-kerja`) bila `?pengulangan=` tidak dikirim, atau
     * null = bentuk bawaan `bentukLembarKerja()` apa adanya.
     *
     * Terpisah dari `bentukLembarKerja()` karena bentuk itu juga dipakai jalur
     * OCR (`TemplateLembarKerja`, `FormulirAsli`) yang punya aturan repeat
     * sendiri. Murni soal berapa kotak yang digambar — tidak menyentuh rumus.
     */
    public function pengulanganLembarBawaan(): ?int
    {
        return null;
    }

    /**
     * Batas titik ukur SESI (`App\Services\Calibration\TitikUkurSesi`) —
     * lapis 3 AGENTS.md §Olah data. Bentuk:
     *
     *     didukung: bool, alasan: ?string,
     *     tabel: list<{kode, judul, min, maks, boleh_tambah, boleh_nonaktif,
     *                  nominal: dipatok|saran|bebas, bawaan: list<float>,
     *                  fase: list<sebelum|sesudah>, satuan: ?string,
     *                  pengulangan: {min, maks, bawaan}|null,
     *                  alasan_tambah?: string, alasan_nonaktif?: string}>
     *
     * Bawaannya diturunkan dari bentuk lembar, dan HANYA untuk lembar jalur
     * DATAR (satu deret per titik, `titik_ukur` mentah = nominal baris). Lembar
     * berblok (`butuhBlok*`, grid, pasangan) menyimpan `titik_ukur` dengan arti
     * yang berbeda-beda, jadi penghubung titik ↔ pembacaan lewat nominal belum
     * terbukti di sana — mereka `didukung: false` sampai profilnya menimpa
     * method ini sendiri (pilot: Timer, Timbangan, Micrometer, Tekanan).
     *
     * @param  array<string, mixed>  $spesifikasi
     * @return array<string, mixed>
     */
    public function batasTitik(?Equipment $equipment = null, array $spesifikasi = []): array
    {
        $blok = [
            'butuhGridSensor', 'butuhPasanganStandarUut', 'butuhBlokTimbangan', 'butuhBlokWaktu',
            'butuhBlokMicrometer', 'butuhBlokHeightGauge', 'butuhBlokDialIndicator', 'butuhBlokSieve',
            'butuhBlokJangkaSorong', 'butuhBlokFlowmeter', 'butuhBlokAnakTimbangan', 'butuhBlokHydrometer',
            'butuhBlokVolumetric', 'butuhBlokGaya', 'butuhBlokTekanan', 'butuhBlokPiston',
        ];

        foreach ($blok as $m) {
            if ($this->{$m}()) {
                return self::batasTidakDidukung('lembar berblok ('.$m.') — penghubung titik ↔ pembacaan lewat '
                    .'nominal belum diverifikasi untuk bentuk ini.');
            }
        }

        try {
            $bentuk = $this->bentukLembarKerja(false, $equipment);
        } catch (\Throwable) {
            return self::batasTidakDidukung('bentuk lembar tidak bisa disusun tanpa data alat.');
        }

        $tabel = [];

        foreach ($bentuk['bagian'] ?? [] as $bagian) {
            foreach ($bagian['tabel'] ?? [] as $t) {
                if (! is_array($t['baris'] ?? null) || $t['baris'] === []
                    || str_starts_with((string) ($t['simpan_ke'] ?? ''), 'spesifikasi_alat')) {
                    continue;
                }

                $tabel[] = $t;
            }
        }

        if ($tabel === []) {
            return self::batasTidakDidukung('lembar ini tidak punya tabel titik ukur.');
        }

        $nominal = static fn (array $t): array => array_map(
            static fn (array $b): ?float => isset($b['titik_ukur']) && is_numeric($b['titik_ukur']) ? (float) $b['titik_ukur'] : null,
            $t['baris'],
        );

        $tanda = array_unique(array_map(static fn (array $t): string => (string) json_encode($nominal($t)), $tabel));

        if (count($tanda) > 1) {
            return self::batasTidakDidukung('lembar ini punya lebih dari satu blok titik dengan nominal berbeda; '
                .'baris mentah tidak menyimpan bloknya.');
        }

        foreach ($tabel as $t) {
            foreach ($t['baris'] as $b) {
                if (($b['eksklusif_dengan'] ?? null) !== null) {
                    return self::batasTidakDidukung('baris titik bervarian satuan (`eksklusif_dengan`).');
                }
            }
        }

        $daftar = $nominal($tabel[0]);
        $terisi = array_values(array_filter($daftar, static fn (?float $n): bool => $n !== null));

        if (count($terisi) !== count(array_unique(array_map('strval', $terisi)))) {
            return self::batasTidakDidukung('nominal baris lembar ini kembar.');
        }

        $bisaDiubah = collect($tabel)->contains(fn (array $t): bool => (bool) ($t['titik_bisa_diubah'] ?? false));
        $jenis = $terisi === [] ? 'bebas' : ($bisaDiubah ? 'saran' : 'dipatok');
        $tahap = collect($tabel)->pluck('tahap')->filter()->unique();
        $kolomUlang = count((array) ($tabel[0]['pengulangan'] ?? []));

        return [
            'didukung' => true,
            'alasan' => null,
            'tabel' => [[
                'kode' => 'utama',
                'judul' => (string) ($tabel[0]['judul'] ?? 'Titik ukur'),
                'min' => 1,
                'maks' => count($daftar),
                'boleh_tambah' => $jenis !== 'dipatok',
                'boleh_nonaktif' => true,
                'nominal' => $jenis,
                'bawaan' => $terisi,
                'fase' => $tahap->contains('sebelum_adjustment') ? ['sebelum', 'sesudah'] : ['sesudah'],
                'satuan' => $tabel[0]['satuan'] ?? ($tabel[0]['baris'][0]['satuan'] ?? null),
                'pengulangan' => $kolomUlang === 0 ? null : [
                    'min' => $this->minPengulanganIK(),
                    'maks' => self::MAKS_KOLOM_PENGULANGAN,
                    'bawaan' => $this->pengulanganLembarBawaan() ?? $kolomUlang,
                ],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    protected static function batasTidakDidukung(string $alasan): array
    {
        return ['didukung' => false, 'alasan' => $alasan, 'tabel' => []];
    }

    /**
     * Set titik bawaan — titik yang ditawarkan lembar sebelum teknisi
     * menyesuaikannya. `id` deterministik `profil-<tabel>-<n>` supaya dua
     * perangkat yang membangun set dari bawaan yang sama tidak bentrok.
     *
     * @param  array<string, mixed>  $spesifikasi
     * @return list<array<string, mixed>>
     */
    public function titikSesiBawaan(?Equipment $equipment = null, array $spesifikasi = []): array
    {
        $titik = [];

        foreach ($this->batasTitik($equipment, $spesifikasi)['tabel'] as $t) {
            foreach (array_values($t['bawaan'] ?? []) as $i => $n) {
                $titik[] = [
                    'id' => 'profil-'.$t['kode'].'-'.($i + 1),
                    'tabel' => $t['kode'],
                    'nominal' => (float) $n,
                    'satuan' => $t['satuan'] ?? null,
                    'fase' => ['sesudah'],
                    'aktif' => true,
                    'asal' => 'profil',
                    'alasan' => null,
                    'justifikasi_cmc' => null,
                    'tambahan' => false,
                ];
            }
        }

        return $titik;
    }

    /**
     * Cakupan CMC lampiran akreditasi (LK-285-IDN) dalam SATUAN TITIK, sebagai
     * daftar pita `{min, maks}`; `null` = tidak bisa ditentukan (validator
     * diam, bukan menebak — peringatan palsu melatih orang menekan "setujui
     * tetap").
     *
     * Bawaannya baris `calibration_capabilities` alat ini (organisasi alat,
     * kategori, nama kemampuan, ber-CMC) yang SATUANNYA sama dengan satuan
     * titik. Satuan beda tidak dikonversi di sini — profil yang tahu
     * konversinya menimpa method ini (Timbangan, Tekanan, Micrometer).
     *
     * @param  array<string, mixed>  $spesifikasi
     * @return list<array{min: float, maks: float}>|null
     */
    public function cakupanCmcTitik(Equipment $equipment, array $spesifikasi = [], ?string $satuan = null): ?array
    {
        $satuan = trim((string) ($satuan ?? $equipment->satuan ?? ''));

        if ($satuan === '' || $equipment->organization_id === null) {
            return null;
        }

        $pita = CalibrationCapability::query()
            ->where('nama_alat', $equipment->nama_alat_kemampuan ?? $this->namaAlatKemampuan())
            ->when(
                $equipment->equipment_category_id !== null,
                fn ($q) => $q->where('equipment_category_id', $equipment->equipment_category_id),
            )
            ->milikOrganisasi($equipment->organization_id)
            ->get()
            ->filter(fn (CalibrationCapability $k): bool => $k->punyaCmc()
                && $k->range_min !== null && $k->range_max !== null
                && strcasecmp(trim((string) $k->satuan), $satuan) === 0)
            ->map(fn (CalibrationCapability $k): array => ['min' => (float) $k->range_min, 'maks' => (float) $k->range_max])
            ->values()
            ->all();

        return $pita === [] ? null : $pita;
    }

    /**
     * Penanda TAMPIL-BERSYARAT di kontrak field — `['kode' => ..., 'nilai' =>
     * [...]]`, dibaca "tampilkan field ini cuma kalau field `kode` isinya salah
     * satu dari `nilai`". `null` (bawaan tiap field) artinya selalu tampil.
     *
     * Ada karena sebelumnya aplikasi teknisi NGE-HARDCODE nama fieldnya
     * (`grup.first.kode == 'lokasi_nama'`) buat mutusin kotak itu digambar apa
     * nggak. Akibatnya field bersyarat berikutnya — nomor Channel yang cuma
     * berlaku buat kalibrator Recorder, misalnya — nggak bisa dipasang dari
     * backend doang: satu field baru = satu rilis APK, dan teknisi yang belum
     * update nggak lihat kotaknya sama sekali. Dengan penanda ini HP cukup
     * punya SATU aturan yang nggak kenal nama field satu pun.
     *
     * APK lama yang belum ngerti kunci ini nggak rusak — dia cuma nampilin
     * kedua kotaknya sekaligus. Itu sebabnya labelnya tetap bawa "(Inlab)" /
     * "(Insitu)": di layar lama, label itu satu-satunya yang ngasih tau teknisi
     * kotak mana yang berlaku buat sesinya.
     */
    public const TAMPIL_KALAU_INSITU = ['kode' => 'lokasi', 'nilai' => ['onsite']];

    /**
     * Pasangannya buat kotak yang cuma berlaku di lab.
     *
     * `nilai` di sini nilai ENUM database (`lab`/`onsite`), BUKAN labelnya.
     * Labelnya yang diseragamkan jadi Inlab/Insitu; ngutak-atik enumnya berarti
     * migrasi kolom `calibration_sessions.lokasi` sekaligus mutusin semua APK
     * yang udah beredar.
     */
    public const TAMPIL_KALAU_INLAB = ['kode' => 'lokasi', 'nilai' => ['lab']];

    /**
     * Ganti jumlah KOLOM pengulangan di bentuk lembar kerja.
     *
     * Tiap profil punya jumlah bawaannya sendiri (5, ngikut form kertas), tapi
     * teknisi kadang cuma perlu 3 — mis. sampelnya terbatas atau alatnya lama
     * banget stabil. Angka ini murni soal berapa kotak yang DIGAMBAR: rumusnya
     * sendiri selalu ngikut berapa kotak yang beneran diisi (lihat
     * `GumCalculator::hitungTitik()`), jadi ngecilin kolom nggak ngubah cara
     * ngitungnya sama sekali.
     *
     * Ditulis ulang di sini — sekali, buat semua profil — bukan dioper sebagai
     * parameter ke tiap `bentukLembarKerja()`. Bentuknya nested dan tiap profil
     * nyusunnya beda; kalau tiap profil harus ngoper sendiri, cepat atau lambat
     * ada satu yang lupa dan kolomnya balik ke 5 diam-diam.
     *
     * `$min` = batas bawah profil pemanggil (`minPengulanganIK()`); bawaannya
     * 2, jadi pemanggil lama (jalur OCR) tidak berubah. Jepitan ini jaring
     * terakhir — `GET /calibrations/lembar-kerja` sudah menolak angka di bawah
     * batas profil dengan 422 sebelum sampai sini.
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    public static function setelKolomPengulangan(array $bentuk, int $jumlah, int $min = self::MIN_KOLOM_PENGULANGAN): array
    {
        $min = max(self::MIN_KOLOM_PENGULANGAN, min(self::MAKS_KOLOM_PENGULANGAN, $min));
        $jumlah = max($min, min(self::MAKS_KOLOM_PENGULANGAN, $jumlah));

        $tulisUlang = static function (array $simpul) use (&$tulisUlang, $jumlah): array {
            foreach ($simpul as $kunci => $nilai) {
                if ($kunci === 'jumlah_pengulangan' && is_int($nilai)) {
                    $simpul[$kunci] = $jumlah;

                    continue;
                }

                // `pengulangan` di tabel hasil isinya nomor kolom (`[1,2,3,4,5]`).
                // Dicek isinya, bukan cuma namanya, biar kunci bernama sama yang
                // isinya lain nggak ikut kegilas.
                if ($kunci === 'pengulangan' && is_array($nilai) && $nilai === range(1, count($nilai))) {
                    $simpul[$kunci] = range(1, $jumlah);

                    continue;
                }

                if (is_array($nilai)) {
                    $simpul[$kunci] = $tulisUlang($nilai);
                }
            }

            return $simpul;
        };

        return $tulisUlang($bentuk);
    }

    /**
     * Susun lembar kerja jadi DUA halaman di HP: persiapan | pengukuran.
     *
     * Permintaan pemilik proyek 25 Sep 2026 ("jadi 2 aja lebih rapih"): semua
     * lembar ikut pola Gaya, yang sejak mendarat memang dua halaman.
     *
     * - **Halaman 1** — semua bagian sampai `usage_check` (identitas, pemilik,
     *   standar), plus bagian PERSIAPAN yang langsung menyusul: tanpa tabel dan
     *   tanpa isian angka (lokasi, ruang, metode, tipe sensor, model).
     * - **Halaman 2** — mulai bagian PENGUKURAN pertama sesudah `usage_check`
     *   (punya tabel atau isian angka) sampai penutup.
     *
     * Diturunkan dari ISI bagian, bukan dari daftar kode bagian, supaya profil
     * baru ikut tanpa disentuh. Ditulis sekali di sini — dipakai endpoint lembar
     * kerja DAN generator mock HP — bukan di tiap `bentukLembarKerja()`: 186
     * titik sunting, dan yang ketinggalan satu pun jadi lembar yang diam-diam
     * tetap satu gulungan.
     *
     * Tidak mengubah apa pun kalau lembarnya sudah menyusun halamannya sendiri
     * (Gaya), tidak punya `usage_check`, atau tidak punya bagian pengukuran
     * sesudahnya — lembar yang tidak bisa dibelah dibiarkan satu halaman,
     * bukan dibelah di tempat karangan. `LembarKerjaDuaHalamanTest` memastikan
     * ke-42 lembar hari ini memang terbelah.
     *
     * Kertas cetak, geometri OCR, dan sertifikat TIDAK membaca `halaman` bagian
     * (masing-masing menghitung halaman kertasnya sendiri), jadi ini murni tata
     * letak layar HP.
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    public static function susunDuaHalaman(array $bentuk): array
    {
        $bagian = array_values($bentuk['bagian'] ?? []);

        foreach ($bagian as $b) {
            if ((int) ($b['halaman'] ?? 1) > 1) {
                return $bentuk;
            }
        }

        $standar = null;
        $mulai = null;

        foreach ($bagian as $i => $b) {
            if ($standar === null) {
                $standar = ($b['kode'] ?? null) === 'usage_check' ? $i : null;

                continue;
            }

            if (self::bagianPengukuran($b)) {
                $mulai = $i;

                break;
            }
        }

        if ($mulai === null) {
            return $bentuk;
        }

        foreach ($bagian as $i => $b) {
            $bagian[$i]['halaman'] = $i < $mulai ? 1 : 2;
        }

        $bentuk['bagian'] = $bagian;

        return $bentuk;
    }

    /**
     * Bagian yang isinya hasil UKUR: punya tabel, atau punya isian angka
     * (titik es, dimensi ruang, kondisi lingkungan, Scale Observation).
     *
     * @param  array<string, mixed>  $bagian
     */
    private static function bagianPengukuran(array $bagian): bool
    {
        if (($bagian['tabel'] ?? []) !== []) {
            return true;
        }

        foreach ($bagian['field'] ?? [] as $field) {
            if (($field['tipe'] ?? null) === 'angka') {
                return true;
            }
        }

        return false;
    }

    /**
     * Daftar komponen budget ketidakpastian buat SATU titik ukur, siap disuap
     * ke `GumCalculator::agregasiBudget()`. Balikin `null` kalau profil ini
     * nggak (atau belum) bisa nyusun budget penuh buat titik ini — pemanggil
     * bakal jatuh ke jalur CMC / generik yang lama, tanpa berubah perilaku.
     *
     * Tiap komponen: `['sumber','keterangan','distribusi','u','ci','vi']`.
     * Komponen pengulangan (Type A) WAJIB `'distribusi' => 't-student'` — itu
     * yang dipakai pemanggil buat misahin Type A dari Type B waktu ngitung
     * `type_b` (RSS Type B doang).
     *
     * @param  float  $typeA  ketidakpastian baku Type A (STDEV/√n) titik ini
     * @param  int  $n  jumlah pengulangan
     * @param  float|null  $suhuRuang  rata-rata suhu ruang MENTAH (awal+akhir)/2,
     *                                 sebelum koreksi sertifikat thermohygro.
     *                                 Refractometer butuh ini buat komponen
     *                                 "Pengaruh Perbedaan Temperature"; profil
     *                                 lain mengabaikannya. Lihat
     *                                 `GumCalculator::hitungTitik()`.
     * @param  array<string, mixed>  $konteksTitik  data per titik & per SESI yang
     *                                              cuma dimengerti profil alatnya, dioper apa
     *                                              adanya dari `GumCalculator::hitungTitik()`
     *                                              — sumber yang sama yang dipakai
     *                                              [toleransiTitik]. Gas Detector butuh ini
     *                                              buat `delta_suhu` & `delta_tekanan`:
     *                                              budget-nya pakai PERGESERAN ruangan
     *                                              (|akhir − awal|), bukan U95 sertifikat
     *                                              thermobarometer kayak delapan alat lain,
     *                                              dan pergeseran itu nggak bisa diturunkan
     *                                              dari `$suhuRuang` yang cuma bawa
     *                                              rata-ratanya. Profil yang nggak butuh
     *                                              nggak pernah bukanya.
     * @return list<array{sumber: string, keterangan: string, distribusi: string, u: float, ci: float, vi: float}>|null
     */
    abstract public function komponenBudget(
        CalibrationCapability $kemampuan,
        Equipment $equipment,
        Standard $standard,
        float $titikUkur,
        float $typeA,
        int $n,
        ?float $suhuRuang = null,
        array $konteksTitik = [],
    ): ?array;

    /**
     * Hitung SEMUA titik satu sesi sekaligus, buat alat yang ketidakpastiannya
     * lahir per KELOMPOK titik, bukan per titik.
     *
     * Default `null` = "profil ini nggak ambil alih" — pemanggil tetap jalan
     * per titik lewat `GumCalculator::hitungTitik()` persis kayak sebelum hook
     * ini ada. Cuma profil yang emang butuh yang nge-override.
     *
     * ## Kenapa hook ini perlu
     *
     * `GumCalculator::hitungTitik()` cuma lihat SATU titik, jadi dia nggak bisa
     * tahu STDEV titik tetangganya. Master Spectrophotometer nyusun satu budget
     * per kelompok filter dari **STDEV terbesar** di kelompok itu, lalu nyetak
     * satu `U95%` yang sama buat semua titik kelompok tersebut. Itu nggak bisa
     * diungkapin lewat [komponenBudget] yang per titik.
     *
     * Implementasi WAJIB balikin satu baris hitungan per titik yang berhasil
     * (bentuknya sama kayak keluaran `GumCalculator::hitungTitik()`), dan
     * ngelaporin titik yang nggak kehitung lewat `belum_dihitung` — bukan
     * ngebuang diam-diam.
     *
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>, standard: Standard}>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}|null
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        return null;
    }

    /**
     * Bagian sertifikat tingkat-SESI yang nggak muat di tabel empat kolom
     * `Standard | UUT | Correction | U95%`, atau `null` kalau alat ini emang
     * nyetak tabel itu apa adanya.
     *
     * Yang balikin non-null cuma alat yang sertifikat MASTER-nya beneran
     * berbentuk lain. Timbangan sejauh ini satu-satunya lewat jalur ini:
     * sertifikatnya DELAPAN bagian (Repeatability, Effect of Tare, Accuracy,
     * Loading Influence, Hysterisis, Limit of Performance, Weighing
     * Uncertainty, Standard Used), dan tujuh dari delapan nggak punya kolom
     * `Standard`/`UUT` sama sekali. Dipaksa masuk tabel empat kolom, tujuh
     * bagian itu hilang tanpa satu pun error — sertifikatnya tetap terbit
     * rapi, bernomor, dan kehilangan sebagian besar isinya.
     *
     * Bedanya dari `hasil_autoclave` (yang bentuknya sama-sama lain): Autoklaf
     * punya kolom sendiri di `calibration_sessions`, Timbangan nggak — blok
     * tingkat-sesinya (keterulangan, eksentrisitas, histeresis) hidup di
     * `spesifikasi_alat` sebagai MASUKAN, dan angka jadinya nggak pernah
     * disimpan. Jadi disusun di sini, waktu sertifikat terbit, lalu DIBEKUKAN
     * ke snapshot — sama persis alasannya kayak `desimal` & `judul_uut`:
     * cetakan ulang tahun depan harus keluar angka yang sama walau
     * kalkulatornya udah berubah.
     *
     * Balikin `null` = alat ini lewat jalur lama tanpa berubah sama sekali,
     * dan itu jawaban yang benar buat dua puluh alat lainnya.
     *
     * @return array<string, mixed>|null
     */
    public function ringkasanSertifikat(CalibrationSession $sesi): ?array
    {
        return null;
    }

    /**
     * Nomor Instruksi Kerja alat ini apa adanya (`SIDIK-IK-CAL-0505_Rev.7`),
     * atau `null` kalau profilnya nggak menyatakan.
     *
     * ## Kenapa perlu, padahal sudah ada cadangan pencocokan nama
     *
     * [\App\Services\CertificateSnapshotBuilder::metodeKalibrasi] mencocokkan
     * NAMA ALAT ke kolom "Jenis Pengukuran" tabel master. Itu jalan selama nama
     * alatnya memuat jenis pengukurannya ("Timbangan Elektronik" memuat
     * "Timbangan"), dan MELESET begitu tidak: timbangan yang di lapangan
     * bernama "Moisture Analyzer" tidak memuat kata "Timbangan" sama sekali,
     * jadi cadangannya tidak kena dan kolom `Calibration Method` sertifikat
     * terbit berisi rujukan pustaka (`NMI Monograph 4`) alih-alih nomor IK lab.
     *
     * Di dokumen terakreditasi itu salah menyebut metode — dan tidak ada error
     * di mana pun, karena kolomnya memang terisi.
     *
     * Yang nyatain di sini profilnya sendiri, bukan nama alatnya: satu profil
     * = satu jenis pengukuran = satu baris IK di master, apa pun nama yang
     * ditulis pelanggan di badan alatnya.
     *
     * Default `null` = alat ini lewat jalur lama tanpa berubah sama sekali.
     */
    public function kodeMetode(): ?string
    {
        // Dibaca dari konstanta `KODE_METODE` yang sudah jadi konvensi sepuluh
        // profil sebelum hook ini ada — jadi menyatakannya cukup dengan menulis
        // konstantanya, dan tidak ada dua cara melakukan hal yang sama.
        //
        // `static::`, bukan `self::`: yang dicari konstanta di kelas ANAK.
        $konstanta = static::class.'::KODE_METODE';

        return defined($konstanta) ? (string) constant($konstanta) : null;
    }

    /**
     * Apakah tiap titik ukur berupa GRID sensor (banyak termokopel × pengulangan
     * + Indikator), bukan satu deret pembacaan datar.
     *
     * Default `false` — sepuluh alat single-channel. Cuma enclosure yang `true`
     * (9 termokopel di dalam chamber). Waktu `true`, `CalibrationController`
     * membaca `measurements[i].sensor_grid` & `.indikator` dan menyimpannya ke
     * `raw_measurements` dengan sumbu `sensor_ke`/`peran_sensor`, alih-alih
     * `measurements[i].pembacaan` yang datar.
     */
    public function butuhGridSensor(): bool
    {
        return false;
    }

    /**
     * Apakah tiap titik ukur berupa DUA deret pembacaan — standar & UUT —
     * bukan satu deret datar yang diadu ke nilai nominal standar.
     *
     * Default `false`. `true` untuk Thermocouple, Termometer Gelas, &
     * Thermohygrometer: ketiganya mencelup UUT dan probe standar berbarengan
     * lalu membaca dua-duanya bergantian, jadi pembacaan STANDAR itu data
     * sesi — bukan konstanta yang bisa diambil dari master `standards`.
     *
     * Waktu `true`, `CalibrationController` membaca `measurements[i].standar` &
     * `.uut` dan menyimpan keduanya ke `raw_measurements` dengan
     * `peran_sensor` `standar`/`uut`, memakai sumbu yang sudah ada sejak
     * enclosure. Tanpa hook ini jalur datar cuma menyimpan satu deret, dan
     * deret standar — yang di master jadi SISI KIRI kolom `Correction` —
     * hilang tanpa error.
     */
    public function butuhPasanganStandarUut(): bool
    {
        return false;
    }

    /**
     * Apakah sesi ini berbentuk TUJUH BLOK lembar Timbangan, bukan tabel titik.
     *
     * Default `false`. `true` cuma untuk Timbangan: satu sesi memuat Scale
     * Observation, Effect of Tare, Accuracy, Repeatability, Loading Influence,
     * Hysterisis, dan Drift — dan cuma Accuracy yang jadi baris titik di
     * sertifikat. Empat blok lain menyumbang ke budget atau ke pernyataan
     * terpisah (LOP), jadi tidak punya `titik_ke` sama sekali.
     *
     * Waktu `true`, `CalibrationController` membaca `measurements[i].nominal`
     * berikut empat pembacaannya (`z1`, `m`, `m_aksen`, `z2`) dan menyimpannya
     * ke `raw_measurements` lewat sumbu `peran_sensor` yang sudah ada, sementara
     * blok tingkat-sesi masuk `spesifikasi_alat`.
     *
     * Tanpa hook ini jalur datar menyimpan SATU deret per titik, dan tiga dari
     * empat pembacaan tiap titik hilang tanpa error — termasuk kedua pembacaan
     * nol yang jadi sisi kiri kolom `Correction`.
     */
    public function butuhBlokTimbangan(): bool
    {
        return false;
    }

    /**
     * Apakah satu titik sesi ini berisi DUA deret waktu — stopwatch standar dan
     * alat pelanggan yang ditekan berbarengan.
     *
     * Default `false`. `true` cuma untuk Timer/Stopwatch. Waktu `true`,
     * `CalibrationController` menyimpan tiap ulangan sebagai dua baris
     * `raw_measurements` ber-`peran_sensor` `waktu_standar`/`waktu_uut`
     * (nilainya total milidetik, lihat `WaktuMentah::keMilidetik()`), dan jalur
     * hitung ulang menyusunnya balik lewat `WaktuMentah::dari()`.
     *
     * Tanpa hook ini jalur datar menyimpan satu deret campuran per titik, dan
     * koreksi yang lahir dari situ — selisih rata-rata standar dan UUT — tidak
     * berarti apa-apa. Tidak ada error yang terbit; yang muncul cuma angka yang
     * salah.
     */
    public function butuhBlokWaktu(): bool
    {
        return false;
    }

    /**
     * Apakah satu titik sesi ini berisi TUMPUKAN balok ukur plus deret
     * pembacaan yang terpisah.
     *
     * Default `false`. `true` cuma untuk Micrometer. Waktu `true`,
     * `CalibrationController` menyimpan tiap keping dan tiap pembacaan sebagai
     * baris `raw_measurements` ber-`peran_sensor`
     * `mikro_balok`/`mikro_pembacaan`, dan jalur hitung ulang menyusunnya balik
     * lewat `MicrometerMentah::dari()`.
     *
     * Tanpa hook ini jalur datar menyimpan satu deret campuran per titik —
     * nominal balok ukur berbaur dengan penunjukan alat — dan rata-rata yang
     * lahir dari situ menggeser koreksi tanpa satu pun error.
     */
    public function butuhBlokMicrometer(): bool
    {
        return false;
    }

    /**
     * Apakah satu titik sesi ini berisi SLOT NOMINAL Caliper Checker plus deret
     * pembacaan yang terpisah.
     *
     * Default `false`. `true` cuma untuk Height Gauge. Waktu `true`,
     * `CalibrationController` menyimpan tiap slot nominal dan tiap pembacaan
     * sebagai baris `raw_measurements` ber-`peran_sensor`
     * `hg_nominal`/`hg_pembacaan`, dan jalur hitung ulang menyusunnya balik
     * lewat `HeightGaugeMentah::dari()`.
     *
     * Bentuknya mirip [butuhBlokMicrometer] tapi TIDAK bisa dipakai bareng: di
     * sana satu titik itu tumpukan sampai tiga keping balok ukur yang
     * di-*wringing*, di sini satu nominal Caliper Checker per titik dan
     * kosakata `peran_sensor`-nya lain. Digabung jadi satu hook, sesi salah
     * satunya disusun ulang dengan kosakata alat yang lain — dan yang balik
     * bukan error melainkan deret kosong.
     */
    public function butuhBlokHeightGauge(): bool
    {
        return false;
    }

    /**
     * Apakah satu titik sesi ini berisi TUMPUKAN balok ukur yang diketik teknisi
     * plus deret penunjukan UP/DOWN.
     *
     * Default `false`. `true` cuma untuk `DialIndicatorProfile`. Waktu `true`,
     * `CalibrationController` menyimpan tiap keping dan tiap penunjukan sebagai
     * baris `raw_measurements` ber-`peran_sensor` `di_balok`/`di_pembacaan`, dan
     * jalur hitung ulang menyusunnya balik lewat `DialIndicatorMentah::dari()`.
     *
     * Kenapa bukan [butuhBlokMicrometer], padahal sama-sama tumpukan balok ukur:
     * di sana tumpukannya DIPATOK server per pita kertas dan HP tidak boleh
     * mengirimnya, di sini kertasnya kolom nominal kosong dan tumpukannya justru
     * WAJIB datang dari HP (`measurements.*.nominal`). Dipaksa lewat cabang
     * Micrometer, tumpukan kiriman teknisi dibuang dan diganti pita 0-25 mm
     * Micrometer — koreksi yang lahir dari situ salah tanpa satu pun error.
     */
    public function butuhBlokDialIndicator(): bool
    {
        return false;
    }

    /**
     * Apakah sesi ini lembar SIEVE MESH: sampai 100 opening × tiga parameter
     * (warp, weft, Ø kawat) yang datang lewat `spesifikasi_alat.sieve.opening`,
     * bukan `measurements[]`.
     *
     * Default `false`. `true` cuma untuk `SieveProfile`. Waktu `true`,
     * `CalibrationController` menulis tiap opening sebagai tiga baris
     * `raw_measurements` (`titik_ke` 1/2/3, `peran_sensor` `sieve_*`,
     * `sensor_ke` = nomor opening) dan jalur hitung ulang menyusunnya balik
     * lewat `SieveMentah::dari()`.
     *
     * Hook sendiri karena dua hal: datanya tidak lewat `measurements[]` sama
     * sekali (`measurements` dibatasi 60, ASTM E11 meminta sampai 100 opening),
     * dan `sensor_ke` itu NOMOR OPENING, bukan urutan terisi — komponen
     * pengulangan diambil dari opening 1..6, dan menomori ulang dari urutan
     * terisi menggeser opening ke-7 ke posisi ke-3 tanpa error.
     */
    public function butuhBlokSieve(): bool
    {
        return false;
    }

    /**
     * Apakah satu sesi ini berisi TIGA tabel titik (Outside, Inside, Depth) yang
     * masing-masing membawa slot nominal plus deret pembacaan sendiri.
     *
     * Default `false`. `true` cuma untuk `JangkaSorongProfile`. Waktu `true`,
     * `CalibrationController` memecah tiap `measurements[i]` — gabungan per POSISI
     * baris dari tiga tabel ber-kunci-bernama (`js_outside`, `js_inside`,
     * `js_depth`) — ke tiga rentang `titik_ke` terpisah (1.., 101.., 201..), dengan
     * `peran_sensor` `js_<grup>_nominal`/`js_<grup>_pembacaan`; jalur hitung ulang
     * menyusunnya balik lewat `JangkaSorongMentah::dari()`.
     *
     * Kenapa bukan cabang Height Gauge: di sana satu `measurements[i]` = satu
     * titik, di sini TIGA titik dari tiga tabel yang nominal & budgetnya berbeda.
     * Dipaksa lewat cabang itu, pembacaan Inside dan Depth tidak punya tempat dan
     * hilang tanpa error.
     */
    public function butuhBlokJangkaSorong(): bool
    {
        return false;
    }

    /**
     * Apakah satu titik sesi ini berisi DUA deret berdampingan — pembacaan UUT
     * dan pembacaan standar — plus deret suhu air dan densitas fluida.
     *
     * Default `false`. `true` cuma untuk kedua profil Flowmeter. Waktu `true`,
     * `CalibrationController` menyimpan tiap deret sebagai baris
     * `raw_measurements` ber-`peran_sensor` `flow_uut_pembacaan`,
     * `flow_std_pembacaan`, `flow_suhu_awal`, `flow_suhu_akhir`, dan
     * `flow_densitas_uut`; jalur hitung ulang menyusunnya balik lewat
     * `FlowmeterMentah::dari()`.
     *
     * Dua hal yang membedakannya dari [butuhBlokHeightGauge] dan
     * [butuhPasanganStandarUut], dan keduanya alasan kenapa dia hook sendiri:
     *
     *  1. Deret UUT-nya **bersarang** pada mode `flowrate` — `pembacaan_ke` itu
     *     ulangan, `sensor_ke` itu durasi, dan simpangan bakunya dihitung atas
     *     ketiga durasi ulangan ITU. Disusun ulang dengan kosakata alat lain,
     *     yang balik bukan error melainkan sebaran antar-ulangan yang jauh
     *     lebih besar.
     *  2. Blok tingkat-sesinya (`spesifikasi_alat.flowmeter`) memuat `mode` yang
     *     menentukan budgetnya 8 komponen atau 9. Tanpa itu sesinya tidak bisa
     *     dihitung sama sekali, dan menebaknya berarti menerbitkan budget
     *     generasi yang salah tanpa satu pun penanda.
     */
    public function butuhBlokFlowmeter(): bool
    {
        return false;
    }

    /**
     * Apakah satu titik lembar ini berisi EMPAT penimbangan ber-peran ABBA.
     *
     * Default `false`. `true` cuma untuk `AnakTimbanganProfile`. Waktu `true`,
     * `CalibrationController` menyimpan tiap deret sebagai baris
     * `raw_measurements` ber-`peran_sensor` `at_s1`, `at_t1`, `at_t2`, dan
     * `at_s2`; jalur hitung ulang menyusunnya balik lewat
     * `AnakTimbanganMentah::dari()`.
     *
     * ## Kenapa hook sendiri, bukan menumpang cabang yang sudah ada
     *
     * Yang membedakannya dari [butuhPasanganStandarUut] — yang juga membaca dua
     * deret — bukan jumlah deretnya, tapi **tanda** tiap suku:
     *
     * ```
     * de = (T1 − S1 − S2 + T2) / 2
     * ```
     *
     * Keempatnya masuk dengan tanda yang berbeda. Jalur pasangan cuma punya
     * kosakata `standar`/`uut`, jadi dipaksa lewat sana T2 mendarat sebagai
     * ulangan kedua `uut` dan S2 sebagai ulangan kedua `standar` — rata-ratanya
     * terlihat wajar, dan `de` yang lahir dari situ bisa terbalik ARAHNYA tanpa
     * satu pun error.
     *
     * ## Yang terjadi sebelum hook ini ada
     *
     * Tidak ada jalur kirim sama sekali. Keempat tabelnya tidak menyebut tujuan
     * simpan, jadi payload dari HP tidak membawa satu pun kunci peran, dan
     * `AnakTimbanganProfile::hitungPerGrup()` menolak SELURUH titik dengan
     * alasan "nggak punya baris ber-peran". Lembarnya kegambar penuh, teknisi
     * mengisi sepuluh keping × empat peran × tiga ulangan, tombol kirim jalan —
     * dan yang kembali sesi tanpa satu pun titik terhitung.
     *
     * Sesi contoh `DEMO-AT-001` tidak pernah memperlihatkannya karena seeder
     * menulis baris mentahnya LANGSUNG ke database, melewati controller.
     */
    public function butuhBlokAnakTimbangan(): bool
    {
        return false;
    }

    /**
     * Lembar ini punya jalur simpan sendiri di `CalibrationController`.
     *
     * Hydrometer: satu titik skala membawa DUA deret dengan arti yang beda —
     * tiga kali timbang (gram) dan tiga kali baca suhu air (°C). Alasan jalur
     * terpisahnya sama dengan sembilan di atas: loop per-titik cuma punya
     * tempat buat satu deret.
     *
     * Bedanya dari lembar dua-deret lain, dan kenapa cabangnya sendiri: di
     * sini deret kedua BUKAN pembacaan alat pembanding melainkan besaran lain
     * sama sekali, dan keduanya masuk ke rumus di tempat yang berbeda. Dipaksa
     * lewat cabang pasangan standar/UUT, suhu air tersimpan sebagai "pembacaan
     * standar" — dan rumus Cuckow yang membacanya memulangkan densitas yang
     * masih ber-orde satuan yang sama, jadi sertifikatnya terbit rapi dan
     * salah.
     */
    public function butuhBlokHydrometer(): bool
    {
        return false;
    }

    /**
     * Lembar **Volumetric Glassware**: satu titik membawa TIGA deret dengan
     * arti yang beda — berat wadah kosong (g), berat wadah + air (g), dan suhu
     * air suling (°C), masing-masing tiga ulangan.
     *
     * Jalur simpannya sendiri (`CalibrationController::susunBlokVolumetric()`)
     * karena loop per-titik bawaan cuma punya tempat untuk satu deret. Dipaksa
     * lewat jalur datar, dua dari tiga deret hilang — dan V20 yang lahir dari
     * sisanya tetap berorde mL yang wajar, jadi sertifikatnya terbit rapi dan
     * salah.
     *
     * Satu saklar untuk KEDUA keluarga (Fixed & Graduated): bentuk mentahnya
     * identik, bedanya cuma di cara profil menghitungnya.
     */
    public function butuhBlokVolumetric(): bool
    {
        return false;
    }

    /**
     * Lembar **Gaya** (UTM, Load Cell, Proving Ring): satu titik membawa EMPAT
     * deret — satu per posisi mesin uji (0°, 90°, 180°, 270°), tiga replikat
     * masing-masing.
     *
     * Jalur simpannya sendiri (`CalibrationController::susunBlokGaya()`) karena
     * loop per-titik bawaan cuma punya tempat untuk satu deret. Dipaksa lewat
     * jalur datar, tiga dari empat posisi hilang — dan rata-rata dari tiga
     * bacaan tersisa tetap berorde beban yang wajar, jadi sertifikatnya terbit
     * rapi dan salah. Lebih buruk lagi: yang hilang justru sebaran ANTAR
     * POSISI, yaitu satu-satunya hal yang membuat empat posisi diuji.
     */
    public function butuhBlokGaya(): bool
    {
        return false;
    }

    /**
     * Lembar **Tekanan** (Pressure Gauge, Vacuum Gauge, Differential Pressure):
     * satu titik membawa DUA deret — tiga bacaan standar arah naik (UP) dan
     * tiga arah turun (DOWN).
     *
     * Jalur simpannya sendiri (`CalibrationController::susunBlokTekanan()`).
     * Dipaksa lewat jalur datar, keenam bacaan jadi satu deret dan yang hilang
     * justru ARAHNYA: histeresis per pengulangan (`up[i] − down[i]`) tercetak
     * di sertifikat, dan tanpa arah angkanya tidak bisa disusun sama sekali.
     */
    public function butuhBlokTekanan(): bool
    {
        return false;
    }

    /**
     * Lembar **Piston Volume** (Piston Pipette, Dispensett, Buret Digital):
     * satu titik membawa SEBELAS massa KUMULATIF (M0..M10) dan dua suhu air.
     * Jalur simpannya sendiri (`CalibrationController::susunBlokPiston()`):
     * dipaksa lewat jalur datar, urutan M0..M10 hilang — dan selisih dari
     * urutan yang salah menghasilkan massa yang saling menutupi di rata-rata.
     */
    public function butuhBlokPiston(): bool
    {
        return false;
    }

    /**
     * Apakah jenis alat ini ADA di lampiran akreditasi LK-285-IDN.
     *
     * Menentukan satu hal, dan hal itu punya konsekuensi audit: apakah
     * sertifikat yang terbit boleh membawa klaim "Terakreditasi … No.
     * LK-285-IDN". Mencetak klaim itu untuk lingkup yang tidak diakreditasi
     * adalah temuan audit KAN — bukan bug tampilan.
     *
     * Bawaannya `true`, dan itu disengaja: 24 dari 26 profil memang ada di
     * lampiran, dan alat tanpa profil (`ProfilGenerik`) mempertahankan
     * perilaku lama. Membalik bawaannya jadi `false` berarti mencabut klaim
     * dari alat yang HAKNYA ada — kesalahan yang arahnya jauh lebih merugikan
     * daripada kelebihan klaim, karena pelanggan kehilangan bukti keterlusuran
     * yang sudah dibayar.
     *
     * ## Kenapa dipatok per profil, bukan dicocokkan namanya ke lampiran
     *
     * Pernah dirancang membaca `database/data/kemampuan-kalibrasi.json` dan
     * mencocokkan `nama_alat_kemampuan`. Itu SALAH, dan salahnya sunyi:
     * lampiran menulis ejaan Indonesia "Spektrofotometer" sementara profil &
     * master Excel menulis "Spectrophotometer". Pencocokan nama bakal
     * menyimpulkan Spectrophotometer di luar lingkup dan mencabut klaim
     * akreditasi dari alat yang sah terakreditasi — tanpa satu pun error.
     *
     * Dipatok di profilnya, jawabannya eksplisit, bisa di-grep, dan tiap
     * pengecualian membawa alasannya sendiri di tempat yang dibaca orang
     * berikutnya.
     *
     * Dijaga `KlaimAkreditasiIkutLingkupTest`, yang mengadu daftar ini ke
     * `CmcSemuaProfilTest::DILUAR_LAMPIRAN` supaya dua daftar itu tidak
     * menyimpang diam-diam.
     */
    public function dalamLingkupAkreditasi(): bool
    {
        return true;
    }

    /**
     * Status akreditasi untuk SATU sesi — bawaannya sama dengan
     * [dalamLingkupAkreditasi].
     *
     * Ada karena lampiran membatasi RENTANG, bukan cuma jenis alat: Vernier
     * Caliper diakreditasi 0-300 mm, sementara lab mengkalibrasi caliper 600 mm
     * juga (sesi contoh master Jangka Sorong). Dengan status per profil saja,
     * sesi 600 mm cuma punya dua pilihan buruk — terbit membawa klaim KAN di luar
     * lingkup (temuan audit), atau tidak terbit sama sekali.
     *
     * Method terpisah, bukan parameter tambahan di [dalamLingkupAkreditasi]:
     * override tanpa parameter di Height Gauge & Anak Timbangan tidak kompatibel
     * dengan induk yang berparameter, dan PHP menolaknya saat kelas dimuat.
     */
    public function dalamLingkupAkreditasiSesi(CalibrationSession $sesi): bool
    {
        return $this->dalamLingkupAkreditasi();
    }

    /**
     * Kolom `Standard Value` sertifikat DIHITUNG dari `rata_rata + koreksi`,
     * bukan diambil dari `titik_ukur`.
     *
     * Default `false` — dan buat dua puluh satu alat lain kedua jalur itu
     * memulangkan angka yang SAMA, karena `GumCalculator` menurunkan
     * `koreksi = titik_ukur − rata_rata`. Jadi identitas
     *
     *     Standard Value ≡ rata_rata + koreksi
     *
     * memang berlaku di seluruh sistem; yang beda cuma dari mana angkanya
     * diambil. Default dibiarkan `false` supaya sertifikat yang sudah terbit
     * tidak bergeser satu digit pun karena urutan operasi float.
     *
     * ## Kenapa ada alat yang butuh `true`
     *
     * Sepuluh alat menaruh NILAI ACUAN di `titik_ukur`: buffer pH 4,01 itu
     * konstanta dari sertifikat larutan, dan yang dibaca berulang alat
     * pelanggan. Kelompok Waktu dan Frekuensi kebalikannya — yang dibaca
     * berulang justru STANDARNYA, dan `titik_ukur` menyimpan set point, yaitu
     * penunjukan alat pelanggan.
     *
     * Buat mereka `titik_ukur` bukan nilai acuan, jadi mencetaknya di kolom
     * `Standard Value` menerbitkan tabel yang tidak konsisten dengan dirinya
     * sendiri: master Centrifuge mencetak `59,78 | 60 | −0,22`, sedangkan
     * `titik_ukur` apa adanya menerbitkan `60 | 59,98 | −0,22` — dan
     * 60 − 59,98 bukan −0,22. Tidak ada error yang terbit; yang terbit
     * sertifikat yang angkanya tidak menjumlah.
     */
    public function nilaiStandarDariKoreksi(): bool
    {
        return false;
    }

    /**
     * Normalisasi RATA-RATA pembacaan alat ke suhu acuannya. Default: nggak
     * ngapa-ngapain — pembacaan dipakai apa adanya.
     *
     * ## Beda dari `Standard::nilaiPadaSuhu()` — dua arah yang berlawanan
     *
     * Dua-duanya ngurus suhu, tapi yang digeser BEDA SISI:
     *
     *  - `Standard::nilaiPadaSuhu()` geser **nilai acuan**. Buffer pH "10.01"
     *    yang diukur pada 25,3 °C nilai benernya 9,9451681 — botolnya yang
     *    berubah, pembacaan alatnya sah apa adanya.
     *  - Method ini geser **pembacaan alat**. Refractometer dibaca pada 27 °C
     *    nunjukin 1,3362; kalau larutan yang sama dibaca pada 20 °C (suhu acuan
     *    n20D) alatnya bakal nunjukin 1,33935. Larutan standarnya tetap 1,33659.
     *
     * Kalau kebalik, kolom "Correction" di sertifikat kegeser sebesar dua kali
     * koreksi suhu dan bisa ketuker tanda.
     *
     * ## Kenapa RATA-RATA, bukan tiap pembacaan
     *
     * Master Excel lab ngerata-rata dulu pembacaan DAN suhunya, baru dikoreksi
     * (sheet `PERHITUNGAN` baris Average: `1,3362 | 27`). STDEV-nya dihitung
     * dari pembacaan MENTAH. Kalau tiap pembacaan dikoreksi sendiri-sendiri,
     * satu repeat yang suhunya nyeleneh (35 °C di sesi contoh) bikin STDEV
     * bukan nol dan seluruh budget-nya meleset.
     *
     * @param  float|null  $suhuLarutan  rata-rata suhu larutan titik ini (°C)
     */
    public function rataRataPadaSuhuAcuan(
        float $rataRata,
        ?float $suhuLarutan,
        Equipment $equipment,
    ): float {
        return $rataRata;
    }

    /**
     * Faktor pengali dari satuan yang DILAPORKAN ke satuan KANONIK titik ini.
     * Default `1.0` — hampir semua alat cuma punya satu satuan per titik, jadi
     * satuan laporannya memang satuan kanoniknya.
     *
     * ## Kenapa ada
     *
     * Conductivity bisa baca satu botol dalam dua satuan: `1412 µS/cm` dan
     * `1,412 mS/cm` itu larutan yang SAMA. Cuma jalur µS/cm yang pernah diadu
     * ke master Excel lab; jalur mS/cm nggak pernah keisi di sana.
     *
     * Kalau jalur mS/cm dihitung sendiri, dia jadi jalur kedua yang harus
     * divalidasi sendiri — dan tiap potongan konversi (nilai acuan, U botol,
     * resolusi, lantai CMC) jadi kesempatan salah yang terpisah. Waktu titik
     * ini pertama kali dijalanin, dua di antaranya emang salah sekaligus.
     *
     * Jadi jalannya dibalik: titiknya dinaikin ke satuan kanonik, dihitung
     * lewat jalur yang SUDAH terbukti, baru hasilnya diturunkan lagi. Yang
     * dilaporkan jadi identik dengan jalur µS/cm dibagi 1000 **secara
     * konstruksi**, bukan karena empat konversi kebetulan semuanya benar.
     *
     * Balikin `1.0` kalau titiknya emang udah kanonik.
     */
    public function faktorKanonik(float $titikUkur, Equipment $equipment): float
    {
        return 1.0;
    }

    /**
     * Skema data acuan lapis 1 alat ini untuk Studio Data Acuan (ADR-03):
     * STRUKTUR lembarnya dideklarasikan kode, ISInya data berversi. `null` =
     * alat ini belum dipindah ke Studio dan tabelnya masih dibaca dari JSON
     * apa adanya.
     *
     * Struktur ikut menentukan cara rumus membacanya, jadi dia lapis 2:
     * menambah lembar/kolom = PR + `skema_versi` naik, bukan suntingan Studio.
     *
     * Bentuk: `skema_versi` (int), `sumber_json` (nama berkas di
     * `database/data/`), `lembar` (list). Tiap lembar: `kode`, `label`,
     * `jalur` (jalur di JSON, dipisah `/`, `*` = tiap elemen list induk),
     * `jenis`, `kunci`, `kolom`, `boleh_tambah_baris`. Arti `jenis`:
     *
     *  - `objek`  — satu objek berkolom tetap; tiap kolom = satu kunci objek.
     *               `kunci` null.
     *  - `baris`  — objek peta `kunci baris => nilai`; `kunci` menamai kolom
     *               yang memegang kunci objek, kolom lain memegang nilainya.
     *               Boleh juga list nilai (kunci = POSISI, kolom kuncinya
     *               bertipe `bulat`) — `SelAcuan` membacanya sama.
     *  - `daftar` — list objek; tiap kolom = satu kunci objek baris. `kunci`
     *               menamai kolom pengenal baris, atau null kalau barisnya
     *               dikenali dari POSISI (urutan list itu data).
     *
     * Tiap kolom: `kode`, `label`, `tipe`, `satuan`, `asal` (alamat sel master
     * bila tercatat di kode/generator, selain itu null — tidak dikarang), dan
     * `perlu_konfirmasi` (satuan atau maknanya belum bisa dipastikan dari kode
     * dan wajib dikonfirmasi Lab sebelum disunting lewat Studio).
     *
     * `tipe`: `teks`, `teks_kosong` (teks atau null), `tanggal`, `desimal`,
     * `desimal_kosong` (float atau null — sel yang memang tidak ada di master,
     * bukan nol), `desimal_opsional` (float, atau KUNCI TIDAK ADA di baris itu —
     * bukan null; tabel jarang suhu 3 alat), `bulat` (int), `boolean`, `daftar_angka`, `daftar_teks` (list teks, mis. titik indeks Enclosure), `angka_atau_teks` (float atau teks penanda seperti `-`/`all` Tabel_MPE Sieve).
     *
     * @return array{skema_versi: int, sumber_json: string, lembar: list<array<string, mixed>>}|null
     */
    public function skemaAcuan(): ?array
    {
        return null;
    }

    /**
     * Kode PAKET data acuan profil ini — kunci `paket_acuan.kode_profil`,
     * lingkup `SumberAcuan`, nama berkas peta sel. Bawaan = [kode]. Profil
     * yang berbagi satu kelas `Tabel*` (satu berkas JSON, satu workbook
     * master) memulangkan kode paket yang SAMA, supaya satu tabel punya satu
     * riwayat versi — bukan salinan per profil yang bisa saling menyimpang.
     * Profil sepaket wajib memulangkan `skemaAcuan()` yang identik
     * (dijaga `SkemaAcuanProfilTest`).
     */
    public function kodePaketAcuan(): string
    {
        return $this->kode();
    }

    /** Nama paket data acuan untuk tampilan. Bawaan = [namaAlatKemampuan]. */
    public function namaPaketAcuan(): string
    {
        return $this->namaAlatKemampuan();
    }

    /**
     * Baris jejak PARAMETER KEPUTUSAN METODE milik profil ini, untuk disisipkan ke
     * `type_b_components` tiap hasil hitung (`ParameterKeputusanMetode`, aturan
     * Olah data butir 4: pilihan metode yang menyimpang dari master wajib terbaca
     * di jejak sesi, lengkap dengan nilai dan versinya).
     *
     * Bawaan: semua parameter berlingkup `hitung` yang di registri menyebut kode
     * profil ini; `[]` untuk profil tanpa parameter, jadi profil lain tidak
     * berubah satu byte. Dipanggil `GumCalculator::hitungTitik()` (jalur per
     * titik) dan jejak audit profil yang menghitung per kelompok.
     *
     * @return list<array<string, mixed>>
     */
    public function jejakParameterMetode(): array
    {
        return app(ParameterKeputusanMetode::class)->barisJejakProfil($this->kode());
    }

    /** Kode `penyimpangan` butir [butirHasilBasiSaklar]. */
    public const KODE_HASIL_BASI_SAKLAR = 'hasil_tersimpan_basi_saklar';

    /**
     * Butir `penahanTerbit()` untuk hasil TERSIMPAN yang dihitung dengan pilihan saklar `$kunci` yang berbeda dari
     * pilihan yang berlaku sekarang pada tanggal kalibrasi sesi (lepas tahan 4 Des 2026, temuan 1 TINJAU-PR329).
     *
     * Contoh: Proving Ring yang dihitung sebelum 4 Des menyimpan U95 pita `lampiran` (2,3 kgf); bawaan sekarang
     * `master` (22,4 kgf). Tanpa butir ini hasil lama bisa terbit lewat `abaikan_peringatan` (selisih hitung ulang
     * hanya PERINGATAN) atau lewat retry job. Hook ini dipanggil tiap baris daftar sesi, jadi TIDAK menghitung ulang:
     * pilihan yang dipakai dibaca dari jejak baris tersimpan (`$pilihanBaris`, `null` = baris tidak terkait saklar).
     * Penahanan lepas begitu sesi dihitung ulang (simpan ulang di aplikasi atau `kalibrasi:hitung-ulang`).
     *
     * @param  callable(array<mixed>): ?string  $pilihanBaris  jejak `type_b_components` baris -> pilihan yang dipakai
     * @return list<array{penyimpangan: string, pesan: string, konteks: array<string, mixed>}>
     */
    protected function butirHasilBasiSaklar(CalibrationSession $sesi, string $kunci, callable $pilihanBaris): array
    {
        if (! $sesi->exists) {
            return [];
        }

        $sekarang = app(ParameterKeputusanMetode::class)->nilai($kunci, $sesi->tanggal_kalibrasi ?? now());
        $basi = [];

        foreach ($sesi->uncertaintyCalculations as $baris) {
            $dipakai = $pilihanBaris((array) ($baris->type_b_components ?? []));

            if ($dipakai !== null && $dipakai !== $sekarang) {
                $basi[(int) $baris->titik_ke] = $dipakai;
            }
        }

        if ($basi === []) {
            return [];
        }

        ksort($basi);
        $titik = implode(', ', array_keys($basi));
        $lama = implode(', ', array_values(array_unique($basi)));
        $alasan = sprintf(
            'hasil tersimpan titik %s dihitung dengan saklar `%s` = `%s`, padahal yang berlaku sekarang `%s`; '
            .'jalankan hitung ulang sesi (simpan ulang lembar atau `kalibrasi:hitung-ulang`) supaya sertifikat memakai angka baru',
            $titik,
            $kunci,
            $lama,
            $sekarang,
        );

        return [[
            'penyimpangan' => self::KODE_HASIL_BASI_SAKLAR,
            'pesan' => sprintf(
                'Hasil tersimpan titik %s basi: dihitung dengan saklar %s = %s, sekarang %s. Jalankan hitung ulang sesi '
                .'(simpan ulang lembar atau kalibrasi:hitung-ulang); sertifikat tidak terbit dengan angka lama.',
                $titik,
                $kunci,
                $lama,
                $sekarang,
            ),
            'konteks' => [
                'alasan' => $alasan,
                'parameter' => $kunci,
                'pilihan_tersimpan' => $lama,
                'pilihan_sekarang' => $sekarang,
                'titik' => array_keys($basi),
            ],
        ]];
    }

    /**
     * Nilai acuan standar pada suhu larutan, dalam satuan kerja titik (setelah
     * `faktorKanonik`). Bawaan = persamaan di `standards.koefisien_suhu`
     * (`Standard::nilaiPadaSuhu`), `null` bila standar tak punya kurva atau suhu
     * larutan tak dicatat: pemanggil jatuh ke nilai nominal yang diketik.
     *
     * Titik masuk bagi parameter keputusan metode yang mengubah NILAI ACUAN
     * (Conductivity 1412 uS/cm). Profil lain tidak meng-override. `$varianMili` = titik dibaca dalam satuan
     * 1000x lebih besar dan sudah dinaikkan ke kanonik ([faktorKanonik] != 1).
     */
    public function nilaiAcuanStandar(Standard $standard, ?float $suhuLarutan, float $titikUkur, bool $varianMili = false): ?float
    {
        return $standard->nilaiPadaSuhu($suhuLarutan);
    }

    /**
     * Berapa desimal yang dipakai NYETAK angka hasil di sertifikat, kalau alat
     * ini emang beda dari aturan umum. `null` = ikut aturan umum
     * (`Organization::desimalSertifikat`, yaitu diturunkan dari resolusi alat).
     *
     * Aturan umumnya bener buat hampir semua alat: nulis desimal lebih banyak
     * dari yang bisa dibaca alatnya itu ngaku-ngaku presisi yang nggak ada.
     * Tapi lab-nya sendiri nggak ngikutin itu di semua alat, dan yang menentukan
     * dokumen resminya — bukan prinsipnya.
     */
    public function desimalSertifikat(): ?int
    {
        return null;
    }

    /**
     * Desimal cetak sertifikat yang berlaku DI TITIK ini, kalau alat ini
     * memformat tiap barisnya beda. `null` = ikut [desimalSertifikat] lalu
     * aturan umum, persis perilaku sebelum hook ini ada.
     *
     * ## Kenapa per baris, bukan satu angka per alat
     *
     * Sembilan alat pertama memformat seluruh kolom hasilnya seragam, dan
     * [desimalSertifikat] cukup untuk itu. Master Viscometer terbaru
     * (`5. Viscometer 86068360 terbaru .xlsm`) tidak: sel `SERTIFIKAT` C23:R27
     * diformat `0.00` · `0.0` · `0` · `0.0` · `0.0` — dua desimal di baris
     * 100 cP, nol desimal di baris 3000 cP.
     *
     * Itu bukan kelalaian ketik, itu skala: `79,90 cP` dan `2709,8 cP` dibaca
     * alat yang sama dengan resolusi yang sama, dan menulis `2709,80` berarti
     * mengklaim dua angka penting yang tidak ada. Sama seperti [satuanTitik] &
     * [resolusiTitik] — begitu satu alat mencampur, yang bertanya harus bisa
     * bertanya per baris.
     */
    public function desimalSertifikatTitik(float $titikUkur): ?int
    {
        return null;
    }

    /**
     * Desimal khusus baris `Uncertainty U95% = ±`, kalau alat ini nyetaknya
     * beda dari kolom hasil di atasnya. `null` = ikut desimal titiknya.
     *
     * Ada karena master Spectrophotometer nyetak U95 blok %T sebagai `0,50`
     * sementara kolom UUT & Correction di blok yang sama pakai TIGA desimal
     * (`9,665`). Dua angka, dua format, satu tabel — dan yang menentukan
     * dokumen resminya, bukan konsistensi yang kelihatan lebih rapi.
     *
     * Lima alat lain balik `null` dan sertifikatnya nggak berubah sama sekali.
     */
    public function desimalU95(): ?int
    {
        return null;
    }

    /**
     * Desimal kolom `U95%` yang berlaku DI BARIS ini, kalau alat ini
     * memformat tiap barisnya beda. `null` = ikut [desimalU95] lalu desimal
     * barisnya — persis perilaku sebelum hook ini ada.
     *
     * Pasangan [desimalSertifikatTitik], dan ada karena alasan yang sama:
     * master Gas Detector memformat `SERTIFIKAT` U24:U27 sebagai `0.0` · `0.0`
     * · `0.0` · `0.00` — satu desimal untuk tiga gas pertama, DUA untuk
     * oksigen. Kolom hasil di baris yang sama justru `0`/`0.0`, jadi dua
     * kolom bersebelahan di satu baris memang beda jumlah desimalnya.
     *
     * Bukan kerapian yang bisa diseragamkan: `U95` oksigen 0,887 % runtuh jadi
     * `0,9` pada satu desimal dan `1` pada nol — di kolom yang justru jadi inti
     * sertifikat.
     */
    public function desimalU95Titik(float $titikUkur): ?int
    {
        return null;
    }

    /**
     * [desimalSertifikatTitik] untuk alat yang desimal barisnya baru bisa
     * dijawab dengan konteks SESI. Bawaannya meneruskan ke hook per titik, jadi
     * profil yang tidak menimpanya tidak bergeser satu digit pun.
     *
     * Ada karena Anak Timbangan (keputusan pemilik 14 Okt 2026): master
     * mencetak tiap keping sebanyak desimal resolusi NERACA yang menimbangnya
     * (Semi Micro 5, Analytical 4, Fujitsu 3), dan neraca itu dipilih dari
     * daftar centang sesi + nominal keping — bukan dari nominal saja. Dua sesi
     * dengan keping 50 g yang sama bisa mencetak 4 atau 5 desimal.
     *
     * `$titikUkur` dalam satuan `uncertainty_calculations`. `$satuan` = satuan
     * angka yang akan DITULIS (label kolomnya); `null` = satuan cetak
     * sertifikat. Pemanggil yang menulis dalam satuan lain (layar HP menulis
     * angka hitungan apa adanya) wajib menyebutnya, supaya resolusi yang sama
     * menghasilkan desimal yang benar di kedua satuan.
     *
     * Pemanggilnya tiga dan wajib sepakat: `CertificateSnapshotBuilder`
     * (dibekukan ke snapshot; PDF & Excel membaca snapshot),
     * `CalibrationResource::petakanTitik()` (detail & pratinjau di HP), dan —
     * lewat [desimalTitikSesi] — `PerhitunganBuilder`.
     */
    public function desimalSertifikatTitikSesi(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): ?int
    {
        return $this->desimalSertifikatTitik($titikUkur);
    }

    /**
     * Pasangan [desimalSertifikatTitikSesi] untuk kolom U95. Bawaannya
     * meneruskan ke [desimalU95Titik] — perilaku lama.
     */
    public function desimalU95TitikSesi(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): ?int
    {
        return $this->desimalU95Titik($titikUkur);
    }

    /**
     * [desimalTitik] (desimal PEMBACAAN di lembar perhitungan) dengan konteks
     * sesi. `$titikUkur` di sini nilai MENTAH (`raw_measurements.titik_ukur`,
     * satuan yang diketik), sama seperti yang diterima [desimalTitik].
     * Bawaannya meneruskan ke [desimalTitik].
     */
    public function desimalTitikSesi(CalibrationSession $sesi, float $titikUkur): ?int
    {
        return $this->desimalTitik($titikUkur);
    }

    /**
     * Desimal angka `k` di kalimat `… Coverage Factor ( k ) = …`.
     * `null` = perilaku lama, yaitu 2 desimal dengan nol di belakang dibuang
     * (`1,97`, `2`).
     *
     * Ada karena master Spectrophotometer nyimpen `k` presisi penuh
     * (3,182446…; 2,364624…; 2,008559…) tapi SELNYA diformat 0 desimal, jadi
     * yang tercetak di sertifikat `3`, `2`, `2`. Sistem sebelumnya nyetak
     * `3,18` — angka yang bener, tapi bukan angka yang ada di dokumen lab.
     *
     * Sengaja per alat, bukan disamain: master alat lain nyimpen `k` yang
     * mirip-mirip (1,9714 di Turbidimeter, 1,9707 di pH) dan belum pernah diadu
     * ke cetakannya. Dipukul rata 0 desimal, empat sertifikat yang udah beredar
     * berubah bunyi tanpa satu pun bukti kertas.
     *
     * K-50-15 (18 Okt 2026) membatalkan pilihan "cetak `k` hitung bila master
     * belum diadu": `k` dicetak seperti format sel `k` lembar SERTIFIKAT master
     * (40 lembar berformat `0`). Bawaan `null` di sini tetap perilaku lama
     * sampai profilnya menyatakan format lewat
     * [formatKolomSertifikat] (`'k' => '0'`) atau hook ini.
     */
    public function desimalFaktorCakupan(): ?int
    {
        return null;
    }

    /**
     * Faktor cakupan `k` yang DIKUNCI buat alat ini, atau `null` kalau `k`
     * dihitung dari `v_eff` lewat t-student (lihat
     * `GumCalculator::agregasiBudget()`).
     *
     * Bawaannya `null` — dan itu yang bener buat lima alat pertama. Workbook pH
     * lab nyimpen EMPAT nilai k (1,96856; 1,97066; 1,97076; 2,77645) yang
     * cocok persis sama t-student dipotong ke bawah, termasuk yang 2,77645
     * waktu `v_eff`-nya cuma 4,92. Jadi lembar labnya sendiri emang ngitung k,
     * bukan ngunci 2.
     *
     * Viscometer beda, dan bedanya keputusan lab: sel `k` di
     * `PERHITUNGAN U95%` titik 100 & 1000 cP isinya `2` walau `v_eff`-nya
     * 5,376 (t-student bakal ngasih 2,5706), dan sertifikat masternya nulis
     * `Coverage Factor ( k ) = 2` hitam di atas putih. Keempat baris CMC
     * viscometer di `calibration_capabilities` juga `faktor_cakupan = 2`.
     */
    public function faktorCakupanTetap(): ?float
    {
        return null;
    }

    /**
     * Pembilang pendekatan t workbook per titik (k = (C + v_eff x 1,9599999) / v_eff), atau null = tanpa (bawaan semua
     * alat). Bila non-null, menggantikan [faktorCakupanTetap] untuk titik itu. Sekarang hanya Viscometer (V-3).
     */
    public function konstantaPendekatanTFaktorCakupan(float $titikUkur, Standard $standard): ?float
    {
        return null;
    }

    /**
     * `U95` dicetak sebagai KOLOM sendiri di tiap baris tabel hasil, bukan satu
     * baris ringkas `Uncertainty U95% = ±` di bawah tabel.
     *
     * Bawaannya `false`, dan itu yang bener buat alat yang U95-nya lahir per
     * KELOMPOK: sepuluh baris Holmium Spectrophotometer bawa angka yang sama
     * persis, dan nyetak angka yang sama sepuluh kali kebaca kayak sepuluh
     * hasil yang kebetulan mirip.
     *
     * Viscometer beda: tiap titik punya U95 sendiri (0,49 / 2,71 / 145,72 —
     * beda 300 kali lipat antar titik), dan masternya emang nyetak kolom
     * keempat `U95%, k=2` dengan satu angka per baris. Diringkas jadi satu
     * baris, dua dari tiga angka HILANG dari dokumen.
     */
    public function u95PerTitik(): bool
    {
        return false;
    }

    /**
     * Judul kolom kedua tabel CALIBRATION REPORT.
     *
     * Lima master nulis `Unit Under Test`; master Spectrophotometer nulis
     * `UUT` — dan konsisten begitu di KETIGA bloknya (`SERTIFIKAT!L18`, `L33`,
     * `L47`), jadi itu pilihan lab, bukan sel yang kepotong.
     *
     * Yang NGGAK ditiru: spasi yang ilang di `Correction(nm)`. Master spektro
     * sendiri nulisnya dua cara — `Correction (%T)` di blok %T, `Correction(%T)`
     * di blok SRE — jadi itu kelalaian ketik, bukan aturan. Niru kelalaian
     * bikin dokumen resmi kelihatan salah cetak.
     */
    public function judulKolomUut(): string
    {
        return 'Unit Under Test';
    }

    /**
     * Judul kolom PERTAMA tabel hasil sertifikat.
     *
     * Dua puluh master menulis `Standard` — kolomnya memang berisi nilai
     * standar yang dipakai membandingkan. Master Hydrometer menulis
     * **`Nominal Value`**, dan itu bukan sinonim: yang tercetak di situ angka
     * yang TERBACA di skala hydrometer, bukan nilai sebuah standar. Menyebutnya
     * `Standard` di dokumen terakreditasi berarti mengaku memakai standar
     * densitas yang tidak pernah ada di sesi itu.
     *
     * Ikut DIBEKUKAN ke snapshot sama alasannya dengan [judulKolomUut]:
     * sertifikat yang sudah terbit tidak boleh ganti judul kolom gara-gara
     * profilnya diedit sesudahnya. Snapshot lama yang belum punya kunci ini
     * dibaca `?? 'Standard'` — persis judul lamanya.
     *
     * K-50-15 (18 Okt 2026): bawaannya `Standard Value`, judul terbanyak di
     * lembar SERTIFIKAT master aktif (12 lembar: Chlorine `156!C16`,
     * Conductivity `157!C23`, Turbidimeter `177!C20`, Viscometer `178!C19`,
     * Refractometer `168!C16`, Gaya, Centrifuge, Tachometer, Timer). Yang
     * masternya lain menimpa: `Nominal Value` (Volumetrik, Piston, Hydrometer),
     * `Standard Reading (oC)` (TITS, TIDS, Thermocouple, Glass), `Standar
     * Reading` (Micrometer, Jangka Sorong, Height Gauge), `Nominal Standard`
     * (Dial), `Standard Indication` (DO, Tekanan), `Standard` (Spectro).
     */
    public function judulKolomStandar(): string
    {
        return 'Standard Value';
    }

    /**
     * Judul kolom KETIGA. Bawaannya `Correction`, dan buat empat puluh alat
     * itu memang yang dicetak masternya.
     *
     * Proving Ring tidak: kolom ketiganya `Calibration Factor`, dan isinya
     * bukan selisih melainkan PEMBAGIAN — berapa kN per satu divisi dial.
     * Menyebutnya `Correction` bukan cuma judul yang keliru, dia bikin pembaca
     * sertifikat mengurangkan dua kolom yang memang tidak bisa dikurangkan:
     * kN dan divisi.
     */
    public function judulKolomKoreksi(): string
    {
        return 'Correction';
    }

    /**
     * Kolom KEEMPAT: sebaran per titik. `null` = tidak dicetak (bawaan).
     *
     * Dipakai kelompok Gaya, dan sertifikat masternya memang punya kolom ini:
     * UTM & Load Cell menulis `RRPE (%)`, Proving Ring `Repeatability (%)`.
     * Keduanya menjawab pertanyaan yang sama untuk pelanggan — seberapa
     * konsisten mesinnya — dan itu yang membedakan "meleset tapi konsisten"
     * (bisa disetel) dari "rata-ratanya pas tapi acak" (masalah mekanis).
     *
     * Sampai 25 Sep 2026 kolom ini TIDAK ADA di berkas ini, jadi sertifikat
     * gaya terbit tanpa angka yang justru paling sering dicari pelanggan —
     * dan dokumentasinya terlanjur menjanjikannya.
     */
    public function judulKolomSebaran(): ?string
    {
        return null;
    }

    /**
     * Apakah kolom UUT ikut dikonversi ke satuan alat.
     *
     * Bawaannya `true`: empat puluh alat mencetak UUT dalam besaran yang sama
     * dengan standarnya, jadi keduanya ikut faktor satuan yang sama.
     *
     * Proving Ring tidak. Kolom UUT-nya jumlah DIVISI dial — bukan gaya sama
     * sekali. Ikut dibagi faktor kgf, angkanya melar seratus kali lipat dan
     * berlabel satuan yang bukan miliknya.
     */
    public function uutIkutSatuanAlat(): bool
    {
        return true;
    }

    /**
     * Desimal khusus kolom KETIGA. `null` = ikut desimal barisnya (bawaan).
     *
     * Ada karena Proving Ring: kolom ketiganya kN per divisi dial, berorde
     * 0,0012 — di dua desimal yang dipakai kolom gaya di sebelahnya dia runtuh
     * jadi `0,00` dan kehilangan SELURUH isinya. Preseden mekanismenya
     * `desimalU95()`, yang lahir dari kebutuhan yang sama.
     */
    public function desimalKolomKoreksi(): ?int
    {
        return null;
    }

    /**
     * Kolom **Standard Value** nulis nol di belakang koma atau nggak.
     *
     * `true` (bawaan) = nol di belakang dibuang — master Turbidimeter nulis
     * `1` / `100` / `1000`, bukan `1,00` / `100,0`, karena standarnya emang
     * angka bulat dan desimalnya nggak membawa informasi apa pun.
     *
     * `false` = ditulis penuh sebanyak desimal barisnya. Master
     * Spectrophotometer nulis `334,0` · `460,0` · `748,0` · `100,0` — kolomnya
     * ngelapor NILAI ACUAN FILTER, dan di daftar yang tetangganya `287,7` &
     * `637,9`, angka `334` kebaca kayak titik yang beda formatnya, bukan titik
     * yang kebetulan bulat.
     */
    public function nolBelakangStandarDibuang(): bool
    {
        return true;
    }

    // ---- Bentuk lembar SERTIFIKAT (K-50-15) --------------------------------
    //
    // Keputusan pemilik 18 Okt 2026: tiap sertifikat persis lembar `SERTIFIKAT`
    // master alatnya — kepala, urutan & judul bagian, kolom, satuan, desimal per
    // format sel, `k` seperti format selnya, catatan tetap, End of Certificate.
    // Hook di bawah yang menyatakannya. [tataLetakSertifikat] bawaannya bentuk
    // MAYORITAS master (`TataLetakSertifikat::MAYORITAS_MASTER`); sisanya
    // bawaannya "tidak menyatakan apa-apa" (kunci snapshot-nya tidak ditulis).
    // Snapshot LAMA tanpa `tata_letak` tetap dibaca bentuk lamanya
    // (`TataLetakSertifikat::BAWAAN`) — cetak ulangnya tidak berubah.
    // `sertifikat:bangun-ulang` (tanpa `--dry-run`) memang akan menulis bentuk
    // baru ke sertifikat terbit; itu keputusan operator, bukan efek samping.
    //
    // Yang dibekukan ke snapshot adalah JAWABAN hook ini waktu terbit; mengubah
    // profil sesudahnya hanya berlaku untuk sertifikat baru.

    /**
     * Timpaan tata letak lembar sertifikat sesi ini. Kunci yang dikenal dan
     * bentuk lamanya: `App\Support\TataLetakSertifikat::BAWAAN`. Kunci asing
     * DILEMPAR waktu terbit (salah ketik tidak boleh jadi sertifikat berbentuk
     * lama tanpa tanda).
     *
     * Ringkasnya: `kop` & `judul` (kop gambar dan "CALIBRATION CERTIFICATE"),
     * `kepala` (grid identitas: baris `[kiri, kanan]`, sel `[kunci, label]` atau
     * `null`), `env_bertumpuk` (T / %RH / P sebaris-sebaris), `judul_laporan`,
     * `kolom_hasil` (urutan & judul kolom tabel hasil, satuan per kolom, sel
     * `gabung`), `pisah_per_remark`, `satuan_baris_sendiri` (baris satuan di
     * bawah judul kolom, seperti master), `judul_kolom_u95`, `label_u95`,
     * `kalimat_k`, `catatan` (pengganti kalimat baku di bawah tabel, mis.
     * berstrip " - … -"), `judul_standar_digunakan`, `kolom_standar_digunakan`,
     * `label_tanggal_terbit`, `akhir_sertifikat` ("End of Certificate").
     *
     * Sumber tiap nilai wajib sel lembar `SERTIFIKAT` master (tulis `sheet!sel`
     * di docblock profilnya).
     *
     * Bawaannya bentuk mayoritas 52 lembar master aktif
     * (`TataLetakSertifikat::MAYORITAS_MASTER`, sumbernya di docblock
     * konstanta itu). Profil yang masternya beda MENIMPA di atasnya —
     * `[...parent::tataLetakSertifikat($sesi), 'akhir_sertifikat' => …]` —
     * supaya perbaikan bentuk bersama ikut sampai ke profil itu.
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        // "End of Certificate" berbentuk grup garis-teks-garis (G0-a, R1): satu
        // tabel data (`AkhirSertifikatMaster`) per kode profil, bukan `if` di tiap
        // profil. Profil yang masternya sel teks menimpa `akhir_sertifikat`
        // sendiri dan tidak ada di tabel itu.
        $garis = AkhirSertifikatMaster::untukProfil($this->kode());
        // G0-b (P1/P2): kertas berkop pracetak + tanggal seperti format sel
        // master, per kode profil (`FormatMasterSertifikat`). Profil tanpa master
        // di folder ekstraksi tidak menyatakan apa pun (bentuk lama).
        // Kop pracetak hanya bila sakelar `sertifikat.kop_pracetak` menyala
        // (bawaan MATI: kop/judul/kode dokumen tetap tercetak).
        $pracetak = config('sertifikat.kop_pracetak') === true
            ? FormatMasterSertifikat::ruangPracetakCm($this->kode())
            : null;
        $tanggal = $this->tanggalMasterDenganParameter(FormatMasterSertifikat::tanggalUntukProfil($this->kode()), $sesi);
        // A3: huruf mengikuti ukuran median master (hanya profil yang audit 11 Nov
        // tandai menyimpang); dibekukan di snapshot BARU, yang lama tak tersentuh.
        $fontMaster = FormatMasterSertifikat::fontMasterPt($this->kode());

        return [
            ...TataLetakSertifikat::MAYORITAS_MASTER,
            ...($garis === null ? [] : ['akhir_sertifikat_garis' => $garis]),
            ...($pracetak === null ? [] : ['kop_pracetak' => $pracetak]),
            ...($tanggal === null ? [] : ['tanggal_master' => $tanggal]),
            ...($fontMaster === null ? [] : ['font_master_pt' => $fontMaster]),
        ];
    }

    /**
     * `tanggal_master` dengan parameter keputusan metode `sertifikat.tambah_hari.<kode>`
     * (N di rumus Issuance Date master, atau tanggal terbit sistem) bila profil ini
     * punya parameternya DAN ada penetapan yang berlaku pada `tanggal_kalibrasi`
     * sesi. Tanpa penetapan yang berlaku tabel `FormatMasterSertifikat` dipakai
     * persis (nilai bawaan registri dijaga sama dengan tabel itu oleh tes), jadi
     * sertifikat yang sudah terbit dan sesi lama tidak bergeser.
     *
     * @param  array{kepala: string, terbit: string, tambah_hari: int|null}|null  $tanggal
     * @return array{kepala: string, terbit: string, tambah_hari: int|null}|null
     */
    private function tanggalMasterDenganParameter(?array $tanggal, CalibrationSession $sesi): ?array
    {
        $gerbang = app(ParameterKeputusanMetode::class);
        $kunci = 'sertifikat.tambah_hari.'.$this->kode();

        if ($tanggal === null || $sesi->tanggal_kalibrasi === null || ! $gerbang->punya($kunci)) {
            return $tanggal;
        }

        $putusan = $gerbang->putusan($kunci, $sesi->tanggal_kalibrasi);

        return $putusan->bawaan
            ? $tanggal
            : [...$tanggal, 'tambah_hari' => $putusan->data['tambah_hari'] ?? null];
    }

    /**
     * Kapasitas yang dicetak sel Capacity/Graduation master (G0-b P3), dipakai
     * hanya bila `tata_letak.kapasitas_master` dinyatakan. `null` = `-` bila
     * profil tidak punya sumber kapasitas ketikan; bawaannya rentang atas alat
     * (`equipments.range_max`).
     */
    public function kapasitasCetakMaster(CalibrationSession $sesi): float|int|string|null
    {
        $maks = $sesi->equipment?->range_max;

        return $maks === null ? null : (float) $maks;
    }

    /**
     * Baris Capacity/Graduation master yang BERTINGKAT (B1 / R7): autoclave
     * (suhu + tekanan), spectrophotometer (nm + %T), thermohygro (°C + %RH),
     * gas detector (CO/H2S/CH4/O2) — tiap baris `kapasitas satuan / resolusi
     * satuan` seperti sel master (`F14`/`I14`, `F15`/`I15`, …). Dipakai hanya
     * bila `tata_letak.kapasitas_master` = `['graduasi' => 'baris']`.
     *
     * `null` (bawaan, atau data sumbernya belum lengkap) = jatuh ke
     * Capacity/Graduation lama yang dibangun dari rentang alat; tidak ada
     * angka yang ditebak.
     *
     * @return list<string>|null
     */
    public function kapasitasBarisMaster(CalibrationSession $sesi): ?array
    {
        return null;
    }

    /**
     * Satu baris Capacity/Graduation master: `121 °C / 0.01 °C`. Angka
     * numerik ditulis ringkas (tanpa nol belakang, tanpa pemisah ribuan);
     * teks ketikan teknisi (`-10 - 60`, `200-700`) dibiarkan apa adanya;
     * kosong = `-`.
     */
    protected function barisKapasitas(float|int|string|null $kapasitas, ?string $satuan, float|int|string|null $resolusi, ?string $satuanResolusi = null, ?string $penanda = null): string
    {
        $teks = static function (float|int|string|null $n): string {
            if ($n === null || (is_string($n) && trim($n) === '')) {
                return '-';
            }

            return is_string($n)
                ? trim($n)
                : rtrim(rtrim(number_format((float) $n, 6, ',', ''), '0'), ',');
        };

        $satuanResolusi ??= $satuan;

        return trim($teks($kapasitas).($satuan ? ' '.$satuan : '').($penanda ? ' '.$penanda : ''))
            .' / '.$teks($resolusi).($satuanResolusi ? ' '.$satuanResolusi : '');
    }

    /**
     * Blok catatan/legenda khas alat, dalam URUTAN master. Tiap blok:
     * `['posisi' => TataLetakSertifikat::POSISI_*, 'judul' => ?string,
     * 'baris' => list<string>, 'tabel' => list<list<string>>]`.
     *
     * Contoh: Note Kerataan Muka Ukur (micrometer `B31:G33`, posisi
     * `bawah_hasil`, tabel `[['Kerataan Muka Ukur dalam Kondisi', ':', 'Baik']]`),
     * `Type of Force : Pull` (UTM `E18`, posisi `atas_hasil`), `Units Used`.
     *
     * Isinya TEKS yang dibaca dari data sesi, bukan angka yang dihitung ulang:
     * angka yang ikut tercetak di blok (Mean of Calibration Factor) wajib datang
     * dari nilai yang sama dengan tabel hasil, diformat seperti sel masternya.
     *
     * @return list<array<string, mixed>>
     */
    public function catatanSertifikat(CalibrationSession $sesi): array
    {
        return [];
    }

    /**
     * Field kepala di luar enam belas field baku (`Class`, `Capacity` Anak
     * Timbangan; `Dial Spesification` Proving Ring), `kunci => teks`. Kuncinya
     * boleh dipakai sel `kepala` di [tataLetakSertifikat]. Dibekukan ke
     * `snapshot.header_tambahan` — `snapshot.header` tetap enam belas field.
     *
     * @return array<string, string|null>
     */
    public function isiTambahanKepala(CalibrationSession $sesi): array
    {
        return [];
    }

    /**
     * Kolom tambahan satu baris tabel Standard Used (`nominal_mass` Timbangan &
     * Anak Timbangan, master `K57` / `E43`), `kunci => teks`. Dicetak bila
     * kuncinya disebut `kolom_standar_digunakan`.
     *
     * @return array<string, string|null>
     */
    public function isiTambahanStandarDigunakan(CalibrationSession $sesi, Standard $standar): array
    {
        return [];
    }

    /**
     * Format sel master per kolom di titik ini: `kolom => kode format`
     * (`General`, `0`, `0.0`, `0.000`, …). Kolom: `standar`, `uut`, `koreksi`,
     * `sebaran`, `u95`, `k`. Kolom yang tidak disebut ikut aturan lama
     * (`desimalSertifikat*`, `desimalU95*`, `desimalKolomKoreksi`,
     * `desimalFaktorCakupan`, `nolBelakangStandarDibuang`).
     *
     * Ini pengganti satu angka `desimalSertifikat` untuk seluruh baris: master
     * memformat kolom bersebelahan berbeda (UTM `E22` `0.0` lawan `Q22` `0.00`;
     * Volumetrik `E21` `0.0` lawan `N21` `0.0000`), dan format tetap `0.0` tidak
     * membuang nol di belakang (`5.0`, bukan `5`).
     *
     * Nilai di snapshot TETAP presisi penuh; format hanya mengatur cetak.
     * `$titikUkur` dalam satuan `uncertainty_calculations`, `$satuan` satuan
     * cetak baris itu.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        return [];
    }

    /**
     * [formatKolomSertifikat] untuk titik ke-`$titikKe` — yang dipanggil
     * `CertificateSnapshotBuilder`. Bawaannya meneruskan, jadi hanya profil yang
     * formatnya berbeda per BARIS master (sertifikat workbook) yang menimpanya.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikatTitik(CalibrationSession $sesi, float $titikUkur, int $titikKe, ?string $satuan = null): array
    {
        return $this->formatKolomSertifikat($sesi, $titikUkur, $satuan);
    }

    /**
     * Format sel lembar SERTIFIKAT master (K-50-15, sertifikat = lembar
     * SERTIFIKAT master persis) untuk varian master `$varian` di titik ini:
     * `kolom => kode format`. Sumbernya [FormatSertifikatAcuan] (versi data
     * acuan dalam lingkup, cadangan `format_sertifikat` peta sel paket ini).
     * Tanpa entri = `[]` (aturan lama). Yang dibekukan ke snapshot sertifikat
     * adalah JAWABAN ini waktu terbit — sertifikat terbit tidak berubah.
     *
     * @return array<string, string>
     */
    protected function formatSertifikatMaster(?string $varian, float $titikUkur): array
    {
        return FormatSertifikatAcuan::untuk($this->kodePaketAcuan(), $varian, $titikUkur);
    }

    /**
     * Apakah baris titik ini DICETAK di tabel hasil sertifikat. `false` untuk
     * baris yang disembunyikan master (titik nol UTM/Load Cell/Proving Ring,
     * `SERTIFIKAT!E21` baris tersembunyi). Barisnya tetap ada di snapshot
     * (presisi penuh, ditandai `dicetak: false`) — hanya cetaknya dilewati, di
     * PDF dan Excel.
     */
    public function titikDicetakSertifikat(CalibrationSession $sesi, float $titikUkur, int $titikKe): bool
    {
        return true;
    }

    /**
     * [satuanTitik] dengan konteks sesi & urutan titik — untuk alat yang
     * satuannya tidak bisa diturunkan dari nominal saja (Thermohygro: titik
     * suhu °C dan titik kelembapan %RH bisa bernominal mirip; master
     * `154!E32:U62` mencetak seksi `2. Humidity` sendiri). Dipakai builder
     * sertifikat. Bawaannya meneruskan ke [satuanTitik] — perilaku lama.
     */
    public function satuanTitikSesi(CalibrationSession $sesi, float $titikUkur, int $titikKe, ?Equipment $equipment = null): ?string
    {
        return $this->satuanTitik($titikUkur, $equipment);
    }

    /**
     * [remarkTitikKe] dengan konteks sesi (judul seksi per parameter,
     * `1. Temperature` / `2. Humidity`). Bawaannya meneruskan ke
     * [remarkTitikKe] — perilaku lama.
     */
    public function remarkTitikSesi(CalibrationSession $sesi, int $titikKe, float $titikUkur): ?string
    {
        return $this->remarkTitikKe($titikKe, $titikUkur);
    }

    /**
     * Identitas RENTANG titik ini untuk sel gabung (`kolom_hasil.gabung`).
     * `null` = tanpa identitas: sel bersebelahan digabung bila teks cetaknya
     * sama (perilaku lama). Dengan identitas, yang digabung hanya baris
     * berurutan dengan identitas sama — dua rentang Centrifuge yang
     * kebetulan sama-sama `3.2` tetap dua kotak (`180!S19:V30`).
     */
    public function kunciGabungTitik(CalibrationSession $sesi, float $titikUkur, int $titikKe): ?string
    {
        return null;
    }

    /**
     * Nilai kolom tambahan satu titik, `kunci => angka|teks|null`, dicetak oleh
     * kolom `tambahan:<kunci>` di `tata_letak.kolom_hasil` (mis. Fluids
     * Condition Flowmeter gravimetri `148!N20:R21`). HANYA nilai yang memang
     * ada di data sesi — jangan mengarang. Bawaannya kosong.
     *
     * @return array<string, float|int|string|null>
     */
    public function kolomTambahanTitik(CalibrationSession $sesi, float $titikUkur, int $titikKe): array
    {
        return [];
    }

    /**
     * Desimal NILAI suhu & kelembaban di baris `Env. Condition`.
     * `null` = tulis apa adanya (nol di belakang dibuang), padanan format
     * `General` di Excel.
     *
     * ## Kenapa ini per alat, bukan satu aturan
     *
     * Baris `Env. Condition` udah TIGA KALI digeser dan tiap kali balik lagi,
     * karena tiap kali dipatok ke SATU master lalu dikeluhkan dari master yang
     * lain. 10 Agt 2026 keempat workbook dibuka bareng dan sebabnya ketemu:
     * format selnya emang beda-beda per workbook.
     *
     *   alat           sel T        kecetak    sel %RH      kecetak
     *   pH             `0.0`        21,0       `General`    51,95
     *   Turbidimeter   `General`    23,07      `0`          52
     *   Chlorine       `General`    23,21      `General`    53
     *   Refractometer  `0.0`        22,0       `0`          60
     *   Conductivity   `0.0`        25,8       `0`          51
     *
     * Nggak ada satu aturan yang bener buat keempatnya — jadi jangan dicari.
     * Ketidakpastiannya beda: `0.0` di keempat workbook, jadi ITU tetap dipatok
     * global (1 desimal) di `CertificateSnapshotBuilder`.
     *
     * K-50-15 (18 Okt 2026): bawaannya format sel lembar `SERTIFIKAT` yang
     * terbanyak — T `0.0` & %RH `0` (± `0.0`), di 47 dari 52 lembar master
     * aktif (micrometer `165!O12`/`O13`, autoclave, Gaya, Suhu, Aliran, …).
     * Dulu `null` (General). Yang masternya General menimpa ke `null`:
     * Chlorine (`156` T & %RH), Tachometer (`182` T), Turbidimeter (`177` T).
     */
    public function desimalSuhuEnv(): ?int
    {
        return 1;
    }

    /** Lihat [desimalSuhuEnv]. */
    public function desimalKelembabanEnv(): ?int
    {
        return 0;
    }

    /**
     * [desimalSuhuEnv] dengan konteks sesi — untuk master yang formatnya beda
     * per varian. Bawaannya meneruskan ke [desimalSuhuEnv] (perilaku lama).
     */
    public function desimalSuhuEnvSesi(CalibrationSession $sesi): ?int
    {
        return $this->desimalSuhuEnv();
    }

    /**
     * [desimalKelembabanEnv] dengan konteks sesi — Timbangan varian gram
     * memformat %RH `0.0` (`145!AB14`), varian kg `0`. Bawaannya meneruskan
     * ke [desimalKelembabanEnv] (perilaku lama).
     */
    public function desimalKelembabanEnvSesi(CalibrationSession $sesi): ?int
    {
        return $this->desimalKelembabanEnv();
    }

    /**
     * Apa jenis alat ini PUNYA batas toleransi yang jadi dasar vonis PASS/FAIL?
     *
     * Dipakai `CalibrationValidator` buat mbedain dua hal yang di tabel
     * `equipments` kelihatan sama persis — `toleransi` NULL:
     *
     *  - **belum diisi** → sertifikat bakal terbit tanpa vonis padahal
     *    mestinya ada, dan itu pantas ditahan; dan
     *  - **alatnya emang nggak divonis** → NULL itu jawaban yang benar.
     *
     * Conductivity Meter masuk yang kedua: seluruh master-nya nggak punya satu
     * pun sel yang mbandingin hasil sama batas keberterimaan, dan kedua sheet
     * sertifikatnya cuma nyetak `Correction` + `U95%` lalu berhenti.
     *
     * Default `true` — keempat profil yang lebih dulu ada semuanya punya
     * toleransi, jadi perilaku mereka nggak berubah sama sekali.
     */
    /**
     * Pembacaan lembar ini boleh diadu ke `equipments.resolusi`?
     *
     * Pemeriksa `pembacaan_bukan_kelipatan_resolusi` berdiri di atas satu
     * premis: angka yang dicatat dibaca di LAYAR alat, dan layar itu punya satu
     * daya baca yang tetap. Buat sepuluh lembar pertama premis itu benar.
     *
     * Buat TITS nggak — lihat [TitsProfile::pembacaanDiadukeResolusi].
     *
     * Kalau premisnya nggak berlaku, pemeriksanya dimatikan, BUKAN angkanya
     * yang diubah. `equipments.resolusi` kecetak di sertifikat dan ikut ngitung
     * budget ketidakpastian; membetulkan kebisingan layar dengan menggeser
     * angka master berarti menggeser hasil yang sekarang cocok dengan Excel
     * lab. Perlindungan yang beneran penting — salah ketik yang komanya kegeser
     * — tetap dipegang `pembacaan_di_luar_rentang`, yang nggak ikut dimatikan.
     */
    public function pembacaanDiadukeResolusi(): bool
    {
        return true;
    }

    /**
     * Berapa pengulangan minimum sebelum satu titik bisa dihitung.
     *
     * Dipakai buat MENJELASKAN kenapa satu titik nggak kehitung, bukan buat
     * menahannya — yang menahan tetap kalkulatornya masing-masing. Ada di sini
     * supaya pesannya nyebut ambang yang beneran berlaku: GUM minta 2, grid
     * Enclosure minta 4 pembacaan per sensor karena master memetakan kolom
     * `[1,2,3,3,4]` dan di bawah 4 kolom yang hilang harus ditebak.
     *
     * Pesan yang nyebut angka yang salah bikin teknisi melengkapi sampai 2 lalu
     * heran kenapa titiknya tetap nggak muncul di sertifikat.
     */
    public function minPengulanganPerTitik(): int
    {
        return GumCalculator::MIN_PENGULANGAN;
    }

    public function punyaToleransi(): bool
    {
        return ! $this->tanpaVonisMetode();
    }

    /**
     * Kunci parameter keputusan metode `<alat>.vonis_pass_fail` milik profil ini,
     * atau `null` bila profil tidak punya saklar vonis (hampir semua profil).
     * Profil yang punya (Chlorine, pH, Refractometer, Turbidimeter) menimpanya.
     */
    protected function kunciParameterVonis(): ?string
    {
        return null;
    }

    /**
     * `true` bila pilihan yang berlaku adalah `tanpa_vonis`: workbook master tidak
     * punya sel toleransi maupun PASS/FAIL, jadi hasilnya hanya Correction dan
     * U95. Pilihan dibaca dari tanggal lingkup (`PenentuVersiAcuan`) atau, di luar
     * lingkup, bawaan kode (`dengan_toleransi`) — perilaku sebelum saklar ini.
     *
     * Memengaruhi tiga hal yang HARUS searah: toleransi titik dikosongkan
     * (`GumCalculator::hitungTitik`), gerbang "toleransi alat kosong" di preview
     * (`CalibrationController::alasanBelumBisaDihitung`), dan galat
     * `toleransi_kosong` di validator. Ketiganya berjalan di lingkup tanggal
     * `PenentuVersiAcuan::jalankanDengan` — simpan, preview, hitung ulang, dan
     * validator memakai pintu yang sama, jadi sesi yang sama tidak divonis dua
     * cara. Angka u, U, k, error, dan koreksi tidak disentuh.
     */
    public function tanpaVonisMetode(): bool
    {
        $kunci = $this->kunciParameterVonis();

        return $kunci !== null
            && app(ParameterKeputusanMetode::class)->nilai($kunci) === 'tanpa_vonis';
    }

    /**
     * Batas keberterimaan yang berlaku DI TITIK ini, kalau alatnya nggak punya
     * satu angka toleransi yang berlaku buat seluruh lembar. `null` = ikut
     * `equipments.toleransi` seperti biasa.
     *
     * ## Kenapa ada
     *
     * Enam alat pertama mbandingin hasil ke satu kolom `equipments.toleransi`
     * yang diisi admin — satu angka per alat, berlaku di semua titik. Itu benar
     * buat mereka: batas alat pH memang 0,2 pH di titik mana pun.
     *
     * Viscometer nggak begitu. Batasnya (MPE Brookfield) LAHIR dari cara alat
     * itu dipakai di titik tersebut:
     *
     *   Fullscale = TK × SMC × 10000 / RPM
     *   MPE       = 1 % × Fullscale + 1 % × pembacaan
     *
     * dan `SMC` (dari spindle) serta `RPM` beda per titik — sesi contoh master
     * pakai SMC 1 / 4 / 400 dengan 63 / 62 / 62 rpm dalam satu lembar. Batasnya
     * ikut beda: 4,14 / 22,08 / 1921,84 cP. Dipaksa jadi satu angka, dua dari
     * tiga titik divonis pakai batas yang bukan miliknya.
     *
     * `$konteks` isinya data per titik yang nggak muat di parameter lain —
     * buat Viscometer `spindle`, `rpm`, dan `tk`. Sengaja array bebas, bukan
     * parameter bernama: isinya beda per jenis alat, dan alat yang nggak butuh
     * nggak boleh kepaksa tau bentuknya.
     *
     * @param  float  $rataRata  rata-rata pembacaan titik ini (sesudah normalisasi suhu)
     * @param  array<string, mixed>  $konteks
     */
    /**
     * Pita angka yang MASUK AKAL buat satu sel pembacaan di lembar pindai —
     * kalau alat ini nggak bisa dilayani aturan umum.
     *
     * Aturan umumnya (`TemplateLembarKerja::aturanPembacaan()`): nominal titik
     * ±10 %, dengan penjaga rasio 0,5–2,0× nominal. Itu benar buat enam alat
     * pertama karena nilai acuannya DIAM — buffer pH 7 selalu ~7, standar
     * turbidity 100 NTU selalu ~100.
     *
     * Viscometer nggak. Nilai acuannya diinterpolasi dari tabel sertifikat
     * larutan pada suhu terukur, dan tabelnya curam: larutan 1000 cP itu
     * 1504 cP di 20 °C dan 419,5 cP di 37,78 °C. Pita ±10 % di sekitar nominal
     * 25 °C (1018 cP) jadi 916,2–1119,8 — dan pembacaan master yang paling
     * kecil 916,3, cuma 0,1 cP di atas batasnya. Sesi yang sama diukur di
     * 30 °C bakal ditolak SELURUH barisnya, dengan alasan yang kelihatan
     * seperti kegagalan baca kamera padahal angkanya benar.
     *
     * Balik `null` (bawaan) = pakai aturan umum. Yang override wajib bawa
     * alasan fisik, bukan sekadar melonggarkan penjaga.
     *
     * @return array{min: float, maks: float, rasio_min: float, rasio_maks: float}|null
     */
    public function pitaPembacaan(float $titikUkur): ?array
    {
        return null;
    }

    /**
     * Batas keberterimaannya dibaca dari kolom `equipments.toleransi`?
     *
     * Enam alat pertama: ya. Satu angka di master alat, dipakai semua titik,
     * dan kalau kolomnya kosong lembar kerjanya MEMANG belum bisa dihitung —
     * PASS/FAIL tanpa batas itu vonis tanpa dasar.
     *
     * Viscometer: nggak. Batasnya MPE, dan MPE lahir dari spindle & RPM titik
     * itu (`Fullscale = TK × SMC × 10000 / RPM`), jadi kolom alatnya sengaja
     * NULL. Tanpa hook ini penjaga di `CalibrationController::
     * alasanBelumBisaDihitung()` nolak SETIAP sesi Viscometer dengan alasan
     * "Toleransi alat masih kosong" — dan nolaknya rapi: sesinya tersimpan,
     * pengukurannya tersimpan, cuma nggak ada satu titik pun yang dihitung.
     *
     * Titik yang spindle/RPM-nya nggak keisi tetap dihitung, cuma nggak
     * divonis — lihat `toleransiTitik()`, yang balik `null` di situ. Itu benar:
     * angkanya ada, vonisnya yang nggak ada dasarnya.
     */
    /**
     * Turunkan standar acuan SESI dari baris standar yang dicentang teknisi.
     *
     * Default `null` — sepuluh lembar bertabel datar mengirim `standard_id`
     * secara eksplisit (pH malah per titik), jadi menebaknya di situ cuma bikin
     * pilihan teknisi bisa ketimpa diam-diam.
     *
     * Yang butuh ini lembar ENCLOSURE. Perhitungannya membaca `standard_id`
     * tingkat sesi buat tahu tabel koreksi mana yang dipakai
     * (Constant/Yokogawa/Recorder), tapi lembar kerjanya sama sekali NGGAK
     * punya kotak buat itu — yang ada cuma kolom centang "Dipakai", dan
     * centangan itu mendarat di tabel pivot yang nggak pernah dibaca jalur
     * hitung. Jadi tiap sesi Enclosure berakhir nol titik, dengan pesan yang
     * justru berbunyi "belum kebaca dari standar yang dicentang" — menyalahkan
     * kotak yang SUDAH dicentang teknisi.
     *
     * Diturunkan di server, bukan ditambah jadi kotak baru di HP, karena dua
     * alasan: teknisi sudah menyatakan alat mana yang dia pakai (mencentangnya),
     * dan menambah kotak kedua yang menanyakan hal yang sama membuka jalan
     * keduanya berbeda — di lab terakreditasi, dua jawaban buat satu pertanyaan
     * ketertelusuran itu temuan audit.
     *
     * @param  Collection<int, Standard>  $dicentang  Standar yang `dipakai`-nya true.
     */
    public function standarSesiDariCentang(Collection $dicentang): ?Standard
    {
        return null;
    }

    /**
     * Turunkan standar acuan SESI dari blok `spesifikasi_alat` kiriman —
     * pasangan [standarSesiDariCentang] untuk lembar yang memilih standarnya
     * lewat isian blok, bukan kotak `standard_id`.
     *
     * Default `null`: jalur lama tidak berubah. Yang memakainya Labu Ukur &
     * Pipet Volume ([FixedVolumetricGlasswareRev7Profile]): neraca yang
     * menghitung V20 dipilih di `spesifikasi_alat.volumetric.neraca`, dan
     * lembarnya tidak punya kotak `standard_id`. Tanpa turunan ini sesi dari
     * HP tersimpan tanpa standar acuan — validator melewati hitung ulangnya,
     * masa berlaku neracanya tidak pernah diperiksa, dan sertifikatnya tidak
     * mencetak neraca yang dipakai.
     *
     * Pilihan eksplisit `standard_id` tetap menang
     * (`CalibrationController::standarTurunan()`).
     *
     * @param  array<string, mixed>  $spesifikasiAlat
     */
    public function standarSesiDariSpesifikasi(array $spesifikasiAlat, Equipment $equipment): ?Standard
    {
        return null;
    }

    /**
     * Standar yang DIPAKAI sesi ini di luar `standard_id` sesi & titik —
     * diperiksa masa berlakunya oleh `CalibrationValidator`, dan yang
     * `dicetak` ikut tabel "Standard Used" sertifikat.
     *
     * Default kosong: validator & sertifikat alat lain tidak berubah sama
     * sekali. Yang memakainya Labu Ukur & Pipet Volume: termometer standar
     * (Yokogawa CA 150 + sensor PRT) yang tabel koreksi & U95-nya SELALU
     * dipakai rumus, thermohygro, dan standar yang dicentang "Dipakai".
     *
     * @return list<array{standar: Standard, dicetak: bool}>
     */
    public function standarTambahanSesi(CalibrationSession $sesi): array
    {
        return [];
    }

    /**
     * Tipe sensor acuan sesi (`Type K` / `Type N` / `RTD`) untuk baris sensor
     * Standard Used yang master pilih per sesi (`'INPUT DATA'!P24` →
     * `Standar_Sensor`). Bawaan `null` = profil tidak mencetak baris sensor
     * (semua alat di luar enclosure, TIDS, Thermocouple, Thermometer Glass).
     */
    protected function tipeSensorStandarTercetak(CalibrationSession $sesi): ?string
    {
        return null;
    }

    /**
     * Standar master-selalu-cetak profil ini (semua tipe sensor bila profil memilih
     * sensor per sesi) yang terdaftar di lab — bahan penyemaian `standar_profil`
     * supaya sertifikat tidak berubah saat mengikuti daftar tertaut.
     *
     * @return list<Standard>
     */
    public function standarCetakUntukSemai(int $organisasiId): array
    {
        $daftar = StandarCetakMaster::untukProfil($this->kode());

        if ((new \ReflectionMethod($this, 'tipeSensorStandarTercetak'))->getDeclaringClass()->getName() !== self::class) {
            $daftar = [...$daftar, ...array_values(StandarCetakMaster::SENSOR_PER_TIPE)];
        }

        if ($daftar === []) {
            return [];
        }

        $master = $this->masterStandarTertaut(new Equipment(['organization_id' => $organisasiId]));
        $hasil = [];

        foreach ($daftar as $kunci) {
            $s = $this->cocokkanStandar($master, $kunci);

            if ($s !== null) {
                $hasil[$s->id] = $s;
            }
        }

        return array_values($hasil);
    }

    /**
     * Standar yang master SELALU cetak di tabel Standard Used walau tidak
     * dicentang teknisi (baris "Termometer & Sensor Std."; G1/R2). Datanya
     * tabel per kode profil `App\Support\StandarCetakMaster`, jadi tidak ada
     * `if` per profil di sini — profil tanpa baris di tabel itu mengembalikan
     * kosong dan sertifikatnya tidak berubah.
     *
     * Hanya CETAK: masa berlaku standar ini TIDAK ikut diperiksa
     * `CalibrationValidator` (itu perilaku `standarTambahanSesi`, dan
     * melebarkannya mengubah gerbang terbit alat-alat ini — bukan lingkup
     * perubahan bentuk cetak). Baris yang tidak ketemu di master standar lab
     * dilewati.
     *
     * @return list<Standard>
     */
    public function standarSelaluTercetakSesi(CalibrationSession $sesi): array
    {
        $daftar = StandarCetakMaster::untukProfil($this->kode());

        // Baris sensor acuan (B1 / R2): dipilih master per sesi, bukan sel tetap.
        $sensor = StandarCetakMaster::sensorUntukTipe($this->tipeSensorStandarTercetak($sesi));

        if ($sensor !== null) {
            $daftar[] = $sensor;
        }

        if ($daftar === [] || $sesi->organization_id === null) {
            return [];
        }

        $master = Standard::query()
            ->whereNull('parameter_kondisi')
            ->where('organization_id', $sesi->organization_id)
            ->orderBy('id')
            ->get();

        $hasil = [];

        foreach ($daftar as $kunci) {
            $standar = $this->cocokkanStandar($master, $kunci);

            if ($standar !== null) {
                $hasil[] = $standar;
            }
        }

        return $hasil;
    }

    /**
     * Tekanan udara yang dicetak di baris `Env. Condition` sertifikat, atau
     * `null` = tidak dicetak (bawaan; perilaku lama semua alat).
     *
     * Ketidakpastiannya dibaca dari `tekanan_ketidakpastian` sesi (dihitung
     * `KondisiLingkungan` dari sertifikat thermobarometer + pergeseran awal–
     * akhir), sama dengan suhu & kelembaban.
     */
    public function tekananEnvSertifikat(CalibrationSession $sesi): ?float
    {
        return null;
    }

    /**
     * Kolom `spesifikasi_alat` yang nilainya LAHIR dari centang Standard Used.
     *
     * Kertas memilih load cell / timbangan dengan mencentang barisnya. Dropdown
     * kedua yang menanyakan hal yang sama itu UI dobel (laporan lapangan 5 Okt
     * 2026), dan dua sumber yang tidak terhubung bisa berselisih: tercentang
     * Load Cell 100 kN, terhitung 5 kN. Pola yang sama dengan neraca Anak
     * Timbangan.
     *
     * Kunci = jalur di bawah `spesifikasi_alat` (`gaya.standar`). `baris` =
     * baris kertas yang dikenali: `cocok` (nama/seri master, sama dengan
     * `STANDARD_TERCETAK`) dan `nilai` yang disimpan.
     *
     * @return array<string, array{judul: string, baris: list<array{cocok: list<string>, nilai: string}>}>
     */
    public function kolomDariCentang(): array
    {
        return [];
    }

    /**
     * Nilai tiap kolom [kolomDariCentang] dari standar yang dicentang — unik,
     * urut centang. Standar yang tidak dikenali (termometer, RTD) dilewati.
     *
     * @param  Collection<int, Standard>  $dicentang  Standar yang `dipakai`-nya true.
     * @return array<string, list<string>>
     */
    public function nilaiDariCentang(Collection $dicentang): array
    {
        $hasil = [];

        foreach ($this->kolomDariCentang() as $jalur => $kolom) {
            $nilai = [];

            foreach ($dicentang as $standar) {
                foreach ($kolom['baris'] as $baris) {
                    if (in_array($standar->nama, $baris['cocok'], true)
                        || in_array($standar->serial_number, $baris['cocok'], true)) {
                        $nilai[$baris['nilai']] = true;
                        break;
                    }
                }
            }

            $hasil[$jalur] = array_keys($nilai);
        }

        return $hasil;
    }

    /**
     * Kalimat penolakan kalau satu kolom [kolomDariCentang] tercentang lebih
     * dari satu baris, atau `null`. Aplikasi tidak memilih sendiri: satu sesi
     * memakai satu load cell / satu timbangan.
     *
     * @param  Collection<int, Standard>  $dicentang  Standar yang `dipakai`-nya true.
     */
    public function masalahKolomDariCentang(Collection $dicentang): ?string
    {
        $kolom = $this->kolomDariCentang();

        foreach ($this->nilaiDariCentang($dicentang) as $jalur => $nilai) {
            if (count($nilai) > 1) {
                return sprintf(
                    'Centang SATU %s saja. Yang tercentang "Dipakai": %s. Satu sesi memakai satu %s, '
                    .'jadi aplikasi tidak memilih sendiri — lepas centang yang tidak dipakai, lalu kirim lagi.',
                    $kolom[$jalur]['judul'],
                    implode(', ', $nilai),
                    $kolom[$jalur]['judul'],
                );
            }
        }

        return null;
    }

    /**
     * Alasan centangan ini TIDAK BISA dipakai menurunkan standar sesi — atau
     * `null` kalau tidak ada masalah.
     *
     * Pasangan wajib `standarSesiDariCentang()`. Kalau turunan itu mustahil
     * (mis. dua kalibrator Enclosure sama-sama dicentang), `CalibrationRequest`
     * menolak KIRIMAN dengan kalimat ini. Draft tetap boleh tersimpan. Tanpa
     * penolakan itu sesinya terkirim, lalu tidak satu titik pun terhitung, dan
     * teknisi baru tahu waktu admin gagal menyetujui.
     *
     * @param  Collection<int, Standard>  $dicentang  Standar yang `dipakai`-nya true.
     */
    public function masalahCentangStandar(Collection $dicentang): ?string
    {
        return null;
    }

    public function toleransiDariKolomAlat(): bool
    {
        return true;
    }

    public function toleransiTitik(
        float $titikUkur,
        float $rataRata,
        Equipment $equipment,
        array $konteks = [],
    ): ?float {
        return null;
    }

    /**
     * Ubah satu pembacaan ke satuan yang dipakai `equipments.range_min/max`,
     * biar pengecekan "pembacaan di luar rentang" mbandingin dua angka yang
     * SEBANDING.
     *
     * Default: nggak ngapa-ngapain. Hampir semua alat cuma punya satu satuan
     * di seluruh lembar, jadi pembacaan dan rentang alat udah otomatis
     * sebanding — dan buat mereka method ini nggak ngubah apa pun.
     *
     * Yang butuh cuma alat yang lembarnya NYAMPUR satuan. Conductivity Meter
     * nyatet titik 25 & 1412 dalam µS/cm tapi rentang alatnya `0–100 mS/cm`;
     * tanpa konversi, pembacaan 1413 µS/cm (= 1,413 mS/cm, jelas di dalam
     * rentang) ke-flag "jauh di luar rentang, komanya kegeser".
     *
     * @param  string|null  $satuanTitik  satuan yang kecatat di baris pembacaan
     */
    public function nilaiDalamSatuanAlat(float $nilai, ?string $satuanTitik, Equipment $equipment): float
    {
        return $nilai;
    }

    /**
     * Titik ukur (set point) dalam satuan alat — padanan [nilaiDalamSatuanAlat]
     * untuk angka yang BUKAN pembacaan.
     *
     * Default: sama persis dengan [nilaiDalamSatuanAlat], karena hampir semua
     * lembar menulis titik dan pembacaan dalam satuan baris yang sama. Beda di
     * Timer/Stopwatch: pembacaannya milidetik, titiknya sudah detik.
     *
     * @param  string|null  $satuanBaris  satuan yang kecatat di baris pembacaan
     */
    public function titikDalamSatuanAlat(float $titik, ?string $satuanBaris, Equipment $equipment): float
    {
        return $this->nilaiDalamSatuanAlat($titik, $satuanBaris, $equipment);
    }

    /**
     * Satu komponen budget → satu baris `type_b_components`.
     *
     * ## Kenapa perlu diterjemahkan sama sekali
     *
     * Kalkulator menyimpan komponennya sebagai `u`/`ci`/`vi`, sementara
     * `CalibrationResource::petakanTitik()` membaca kolom **`nilai`** — dan
     * `?? null` di sana berarti bentuk yang tidak diterjemahkan pulang sebagai
     *
     *     {"sumber": "resolusi_standar", "distribusi": "persegi", "nilai": null}
     *
     * di SETIAP komponen. Nol error; yang hilang seluruh budget ketidakpastian
     * dari layar teknisi dan admin — satu-satunya tempat angka U95 bisa
     * ditelusuri asal-usulnya sebelum disetujui.
     *
     * `nilai` = `u · ci` (sumbangan komponen ke `uc`, yang dicetak lembar
     * budget), `u_baku` = `u` mentahnya. Dua-duanya disimpan: yang pertama buat
     * dibaca manusia, yang kedua supaya RSS-nya bisa dihitung ulang dari jejak.
     *
     * Bentuknya sengaja sama persis dengan [\App\Services\GumCalculator]
     * supaya satu parser mobile berlaku buat jalur per-titik maupun
     * per-kelompok. Profil yang butuh kolom tambahan (`disertakan`,
     * `alasan_dikecualikan`) menggabungnya sendiri.
     *
     * @param  array{sumber: string, keterangan: string, distribusi: string, u: float, ci: float, vi: float}  $komponen
     * @return array<string, mixed>
     */
    protected function barisAudit(array $komponen): array
    {
        return [
            'sumber' => $komponen['sumber'],
            'keterangan' => $komponen['keterangan'],
            'distribusi' => $komponen['distribusi'],
            'nilai' => $komponen['u'] * $komponen['ci'],
            'u_baku' => $komponen['u'],
            'ci' => $komponen['ci'],
            'vi' => $komponen['vi'],
        ];
    }

    /**
     * Baris `perbandingan_cmc` — pembanding U95 hitung lawan CMC terakreditasi.
     *
     * ## Kenapa baris ini WAJIB ada, bukan hiasan
     *
     * `CalibrationValidator::cmcTitik()` mencari CMC titik ini dengan menyapu
     * `type_b_components` mencari `sumber` `perbandingan_cmc`/`lantai_cmc`/`cmc`.
     * Tidak ketemu berarti `null`, dan `null` mematikan gerbang ERROR
     * `u95_meledak_dari_cmc` — penjagaan yang lahir dari `CAL/2026/08/0043`,
     * satu pembacaan salah ketik yang menerbitkan U95 212x CMC lab.
     *
     * Terukur di jalur per-kelompok sebelum baris ini ada: sesi Tachometer
     * dengan satu pembacaan `60` diketik `6000` terbit ber-U95 **3298,42 rpm
     * lawan CMC 1,5 rpm — 2199x lipat** — dan lolos tanpa satu pun temuan.
     *
     * Diterbitkan SELALU (selama baris kemampuannya ada), bukan cuma waktu
     * lantainya menggigit: justru waktu U95 hitung jauh DI ATAS CMC gerbang itu
     * paling dibutuhkan.
     *
     * @return array<string, mixed>
     */
    protected function barisPerbandinganCmc(float $u95Hitung, ?float $cmc, string $satuan): array
    {
        return [
            'sumber' => 'perbandingan_cmc',
            'keterangan' => $cmc === null || $cmc <= 0
                ? sprintf('U hitung %s %s, tanpa lantai CMC (nggak ada baris kemampuan buat titik ini)', $u95Hitung, $satuan)
                : sprintf(
                    'U hitung %s %s vs CMC %s %s → dilaporkan %s',
                    $u95Hitung, $satuan, $cmc, $satuan, $cmc > $u95Hitung ? 'CMC' : 'hitung',
                ),
            'distribusi' => '-',
            'nilai' => $cmc,
            'u_baku' => $cmc,
            'ci' => 1.0,
            'vi' => 0.0,
        ];
    }
}
