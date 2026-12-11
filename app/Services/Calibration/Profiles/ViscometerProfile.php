<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\TabelStandarViscometer;
use App\Support\Angka;
use RuntimeException;

/**
 * Profil Viscometer rotasi Brookfield (alat ke-7). Formulir
 * `SIDIK-FM-CAL-0524_Rev.3`, metode `SIDIK-IK-CAL-0517_Rev.3` (DATABASE row 17),
 * master `Master Olah Data_Viscometer`.
 *
 * ## Dua hal yang bikin alat ini beda dari enam sebelumnya
 *
 * **1. Nilai acuan standarnya bergerak, dan bergeraknya tajam.** Larutan 60000 cP
 * bernilai 95192 cP pada 20 °C dan 19259 cP pada 37,78 °C — turun 80 % dalam 18
 * derajat. Jadi kolom "Standard Value" di sertifikat BUKAN angka nominal botol,
 * melainkan hasil interpolasi linier tabel sertifikat larutan pada suhu terukur
 * titik itu. Yang ngerjain [Standard::nilaiPadaSuhu] bentuk tabel, dipanggil
 * `GumCalculator::hitungTitik()` — jalur yang sama yang dipakai kurva kuadratik
 * buffer pH, cuma bentuk datanya beda.
 *
 * Yang TIDAK dipakai: persamaan kubik yang ikut tercetak di bawah tabel master
 * (`y = -0,0007x³ + 0,1522x² - 11,693x + 313,28`). Itu trendline grafik. Pada
 * 26,52 °C dia ngasih 97,16 cP sementara sel masternya 93,88 cP — beda 3,5 %,
 * cukup buat mbalik vonis MPE.
 *
 * **2. Batas keberterimaannya dihitung, bukan diisi.** Enam alat lain mbandingin
 * hasil ke satu kolom `equipments.toleransi`. Viscometer nggak punya angka itu;
 * yang ada MPE yang lahir dari alat & cara pakainya:
 *
 *   Fullscale = TK × SMC × 10000 / RPM
 *   MPE       = 1 % × Fullscale + 1 % × rata-rata pembacaan
 *
 * `TK` sifat model alatnya (satu per sesi, [TABEL_TK]); `SMC` dari spindle yang
 * dipasang dan `RPM` dari kecepatan yang dipilih — dua-duanya **per titik**.
 * Sesi contoh master pakai tiga spindle berbeda (SMC 1 / 4 / 400) dengan dua
 * kecepatan (63 / 62 rpm) dalam satu lembar, jadi ini beneran per titik, bukan
 * penyederhanaan yang kebetulan seragam.
 *
 * ## Yang SENGAJA sama kayak alat lain
 *
 * Budgetnya lahir per TITIK (bukan per kelompok kayak Spectrophotometer), jadi
 * [komponenBudget] yang dipakai dan `hitungPerGrup()` sengaja nggak di-override.
 * Koefisien sensitivitas suhunya juga rumus rumah yang sama:
 * `ci = (UTemperature / 400) × nilai nominal titik` — persis
 * [TurbidimeterProfile::komponenBudget] & [ChlorineProfile::komponenBudget].
 * Yang beda cuma derajat kebebasannya (50 di sini, 200 di dua alat itu) dan
 * "nilai nominal titik" yang buat alat ini WAJIB nilai @25 °C, bukan nilai
 * hasil interpolasi — lihat [SUHU_ACUAN].
 *
 * ## LIMA titik, bukan tiga — master 20 Agustus 2026
 *
 * Berkas `5. Viscometer 86068360 terbaru .xlsm` (sesi **0817-CAL-726**, PT
 * Logam Contoh Cikarang, Brookfield DV Plus) menjawab tiga hal yang selama ini
 * menggantung di `docs/pertanyaan-lab-viscometer.md`:
 *
 *  1. **Larutan 30000 cP tidak pernah ada — yang benar 3000 cP.** Blok yang
 *     dulu seluruh barisnya `#DIV/0!` sekarang hidup penuh, dengan larutan
 *     Paragon Scientific/N1400 (S/N 2241502068) dan tabel sertifikat suhunya
 *     sendiri. Kertas Rev.3 yang menulis "30000" yang keliru satu nol.
 *     Ditambah SATU titik lagi yang belum pernah muncul di berkas mana pun:
 *     **100000 cP** (Paragon/RT100000, S/N 1251704078).
 *  2. **Kolom ketidakpastian larutan 100 cP berubah — dan perubahan itu TIDAK
 *     diikuti.** Master baru menulis 0,13 % pada 25 °C, master lama 0,17 %.
 *     Sempat dibaca sebagai lot yang diganti, ternyata bukan: `DATABASE!T13`
 *     di KEDUA master menulis S/N yang sama (1241202088), nilai viskositas &
 *     densitasnya identik, dan arah kolomnya melawan keempat larutan lain di
 *     workbook yang sama. Yang dipakai angka master lama; lihat butir 10
 *     `docs/pertanyaan-lab-viscometer.md`.
 *  3. **Format sel sertifikatnya akhirnya bisa dibaca.** Lihat
 *     [desimalSertifikatTitik] — dan jawabannya bukan angka seragam.
 *
 * Yang TIDAK berubah: kedua tabel suhu 1000 cP & 60000 cP sama persis sampai
 * digit terakhir, jadi sesi yang sudah dihitung dengan dua larutan itu tidak
 * bergeser sama sekali.
 *
 * ## Yang MASIH menggantung sesudah master baru
 *
 * **Sel `k` masih memakai dua aturan sekaligus.** Blok 100 & 1000 cP mematok
 * `2`; blok 3000, 60000, & 100000 cP memakai pendekatan t-student
 * `k = (2,35746 × 1,099 + v_eff × 1,9599999) / v_eff`. Sertifikatnya sendiri
 * mencetak `Coverage Factor ( k ) = 2` (`SERTIFIKAT!U38`, membaca sel blok
 * 100 cP) DAN memberi judul kolom keempatnya `U95%, k=2`.
 *
 * Yang dipakai di sini tetap **k = 2 untuk semua titik** — lihat
 * [faktorCakupanTetap]. Alasannya sama seperti 19 Agustus: yang mengikat
 * dokumen yang terbit, dan dokumen itu menulis 2 dua kali. Konsekuensinya
 * `U95` titik 3000/60000/100000 keluar ~1,4 % lebih besar dari sel masternya
 * (10,09 vs 9,95 cP di titik 3000) — arah yang aman, dan tercatat di
 * `docs/pertanyaan-lab-viscometer.md` untuk ditanyakan.
 *
 * ## Cetakan Rev.3 vs master: dua selisih yang tersisa
 *
 *  1. **Daftar larutan standar.** Kertas menulis "Larutan Std Visco 100 cP"
 *     DUA KALI, lalu 30000 cP & 60000 cP. Yang berlaku lima larutan di
 *     [STANDARD_TERCETAK]. Kertasnya ketinggalan dua revisi standar.
 *  2. **Kotak Spindle & RPM per titik ditambahkan.** Kertas cuma punya daftar
 *     spindle global buat dilingkari — nggak cukup buat MPE. Lihat
 *     [SPINDLE_TIDAK_DIPINDAI] soal kenapa dua kotak ini nggak jadi sel pindai.
 *
 * @see docs/PRD-viscometer.md
 * @see docs/pertanyaan-lab-viscometer.md
 */
class ViscometerProfile extends CalibrationProfile
{
    /** Nomor FORMULIR lembar kerjanya (footer kanan bawah cetakan + "Rev: 3"). */
    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0524_Rev.3';

    /**
     * Metode kalibrasinya, TERCETAK di lembar kerja ("Methode :
     * SIDIK-IK-CAL-0517"). Nomor lengkapnya dari `DATABASE` baris 17. Sengaja
     * dipisah dari [KODE_DOKUMEN] biar dua nomor yang beda jenis nggak saling
     * nimpa — kasus yang pernah kejadian di Conductivity & Spectrophotometer.
     */
    public const KODE_METODE = 'SIDIK-IK-CAL-0517_Rev.3';

    public const JUMLAH_PENGULANGAN = 5;

    /** Saklar V-1: `resolusi_alat` (bawaan) | `diketik_1` (master `INPUT DATA!E16`). */
    public const PARAMETER_RESOLUSI_BLOK_1000 = 'viscometer.resolusi_blok_1000';

    /** Saklar V-6: `nominal` (bawaan) | `nol_master` (master `X75`/`X94` merujuk sel kosong). */
    public const PARAMETER_CI_SUHU_BLOK_TINGGI = 'viscometer.ci_suhu_blok_tinggi';

    /** Saklar V-3: `tetap_2` (bawaan) | `pendekatan_t_master` (master `AC61`, blok 3000/60000/100000 cP). */
    public const PARAMETER_K_PENDEKATAN_T = 'viscometer.k_pendekatan_t';

    /**
     * V-4 dan V-2 (keputusan pemilik 11 Des 2026, persis Excel): `sertifikat` (bawaan kode, nilai sertifikat larutan
     * di `standards`) atau `ketikan_master` (nilai yang dipakai sel master: `PERHITUNGAN!T33`/`T34` = 3437/1398 cP
     * pada 25/37,78 C untuk larutan 3000 cP S/N 2241502068, dan `PERHITUNGAN U95%!N16` = 0,13 % x 99,65 untuk
     * larutan 100 cP S/N 1241202088). Data `standards` tidak diubah; sesi bertanggal sebelum `berlaku_mulai` tak bergeser.
     */
    public const PARAMETER_NILAI_LARUTAN = 'viscometer.nilai_larutan';

    private const SERIAL_LARUTAN_3000 = '2241502068';

    private const SERIAL_LARUTAN_100 = '1241202088';

    public const SATUAN = 'cP';

    /**
     * Suhu acuan tabel sertifikat larutan.
     *
     * Dua angka di budget diambil dari BARIS INI, bukan dari suhu terukur:
     * nilai nominal larutan dan persen ketidakpastiannya. Sudah diuji
     * dua-duanya lawan master — cuma nilai @25 °C yang cocok, dan `INPUT DATA`
     * pun nulisnya eksplisit ("Index nilai 100cP : 25", "Value visco on 100cP :
     * 99,65").
     *
     * Nilai hasil interpolasi tetap dipakai buat kolom "Standard Value" &
     * "Correction" — dua peran yang beda, jangan ketuker.
     */
    public const SUHU_ACUAN = 25.0;

    /**
     * Derajat kebebasan komponen pengaruh temperature.
     *
     * **50, bukan 200.** Turbidimeter & Chlorine pakai 200 buat komponen yang
     * rumusnya sama persis; master Viscometer pakai 50 (`PERHITUNGAN U95%`
     * kolom `vi`). Angka master yang dipakai karena dia yang mereproduksi
     * `veff` di ketiga titik — 5,376144439333908 / 60,620109476367105 /
     * 168,2349490679152. Diseragamin ke 200, ketiganya meleset.
     */
    public const VI_TEMPERATURE = 50;

    /** Derajat kebebasan sertifikat kalibrator — sama kayak lima alat lain. */
    public const VI_KALIBRATOR = 200;

    /**
     * Pembagi koefisien sensitivitas suhu. Rumus rumah lab, bukan angka khusus
     * alat ini: `ci = (UTemperature / 400) × nilai nominal titik`, sama persis
     * kayak Turbidimeter & Chlorine.
     */
    public const PEMBAGI_CI_SUHU = 400.0;

    /**
     * Persentase MPE, dipakai DUA KALI: 1 % dari Fullscale + 1 % dari pembacaan.
     * Diturunkan dari blok "MPE Check for Viscometer" di sheet `SERTIFIKAT`,
     * dan cocok di ketiga titik (4,141803174603175 / 22,079825806451613 /
     * 1921,8410806451611 cP).
     */
    public const PERSEN_MPE = 0.01;

    /**
     * Desimal cetak CADANGAN, buat titik yang nggak dikenal [TITIK].
     *
     * Sampai 19 Agustus 2026 angka ini berlaku seragam untuk seluruh kolom,
     * karena berkas `.xlsm`-nya belum ada — yang ada cuma export CSV, dan CSV
     * nggak nyimpen format sel (butir 5 `docs/pertanyaan-lab-viscometer.md`).
     *
     * Berkasnya sekarang ada, dan format selnya BUKAN seragam: `SERTIFIKAT`
     * C23:R27 masing-masing `0.00` · `0.0` · `0` · `0.0` · `0.0`. Yang
     * berlaku sekarang [desimalSertifikatTitik], per baris; konstanta ini cuma
     * kepakai kalau ada titik di luar kelima yang dikenal.
     *
     * Yang dibulatkan CUMA bentuk cetaknya — seluruh rantai hitung (nilai
     * acuan, koreksi, `uc`, `veff`, `U95`, MPE) tetap jalan di presisi penuh
     * dan yang disimpan di `uncertainty_calculations` juga angka penuh.
     */
    public const DESIMAL_SERTIFIKAT = 2;

    /**
     * Kenapa Spindle & RPM nggak jadi sel yang dipindai kamera.
     *
     * Kotaknya ADA di lembar cetak kita (kertas Rev.3 nggak punya) supaya
     * teknisi nulisnya sekalian waktu ngukur. Tapi dia nggak masuk grid sel
     * pindai, dan itu keputusan sadar: alfabet pembaca angka di pipeline ini
     * MURNI digit (`config('ocr.angka.whitelist')` = `0123456789,.-`), sementara
     * kode spindle bentuknya `HA7`, `CPE-51 or CPA-51Z`, `LV4 or 4B2`. Dipaksa
     * jadi sel pindai, hasilnya bukan "kadang salah" tapi "SELALU MERAH" —
     * teknisi tetap ngetik ulang, cuma sesudah nunggu proses pindai.
     *
     * Jadi dua-duanya diisi di layar, dari daftar pilihan tertutup ([TABEL_SMC]
     * & angka), supaya SMC yang masuk rumus MPE nggak pernah lahir dari salah
     * ketik. Rentang SMC 0,327 sampai 1280 — satu salah pilih menggeser
     * Fullscale ribuan kali.
     */
    public const SPINDLE_TIDAK_DIPINDAI = true;

    /**
     * Lima titik kalibrasi. `nilai` = viskositas larutan pada
     * [SUHU_ACUAN] (`Tabel Pengaruh Temperature` baris 25 °C), `u_persen` =
     * ketidakpastian sertifikat larutan di baris yang sama.
     *
     * `nilai` di sini BUKAN titik yang kecetak di sertifikat — yang kecetak
     * hasil interpolasi pada suhu terukur. Yang ini nilai nominalnya, dan cuma
     * dipakai dua tempat: pengali `ci` suhu dan pengali `u_persen`. Lihat
     * [SUHU_ACUAN].
     *
     * `resolusi` 0,1 cP — angka CADANGAN, dan angka ini milik ALAT PELANGGAN
     * bukan milik profil: yang dipakai menghitung `equipments.resolusi`
     * masing-masing alat, dan [peringatanSesi] yang bilang kalau yang ditulis
     * teknisi per titik ternyata beda.
     *
     * 0,1 dan bukan 1 walau `INPUT DATA!E16` master terbaru menulis 1 —
     * lihat [resolusiTitik] soal kenapa.
     *
     * `desimal_sertifikat` dari FORMAT SEL `SERTIFIKAT` C23:R27 — lihat
     * [desimalSertifikatTitik].
     *
     * @var list<array{nilai: float, label: string, resolusi: float, desimal: int, u_persen: float, standar: list<string>, cmc_parameter: string}>
     */
    public const TITIK = [
        [
            'nilai' => 99.65,
            'label' => '100',
            'resolusi' => 0.1,
            'desimal' => 1,
            'desimal_sertifikat' => 2,
            // 0,17 %, bukan 0,13 % seperti master terbaru — lihat catatan
            // panjang di `ViscometerSeeder::STANDAR` dan butir 10
            // `docs/pertanyaan-lab-viscometer.md`. Ringkasnya: serial botolnya
            // sama di kedua master, nilai & densitasnya identik, arah kolomnya
            // melawan empat larutan lain, dan sertifikat yang sudah terbit
            // cuma bisa direproduksi dengan 0,17 %.
            'u_persen' => 0.17,
            'standar' => ['Viscosity Standard Solution 100 cP', '1241202088'],
            'cmc_parameter' => 'viskositas (cP)-Std 100 cP',
        ],
        [
            'nilai' => 1018.0,
            'label' => '1000',
            'resolusi' => 0.1,
            'desimal' => 1,
            'desimal_sertifikat' => 1,
            'u_persen' => 0.23,
            'standar' => ['Viscosity Standard Solution 1000 cP', '1252905118'],
            'cmc_parameter' => 'viskositas (cP)-Std 1000 cP',
        ],
        [
            'nilai' => 3987.0,
            'label' => '3000',
            'resolusi' => 0.1,
            'desimal' => 1,
            'desimal_sertifikat' => 0,
            'u_persen' => 0.25,
            'standar' => ['Viscosity Standard Solution 3000 cP', '2241502068'],
            // Sengaja null: `DATABASE!S8` (baris CMC ke-4) kosong. Lihat
            // [TITIK_TANPA_CMC].
            'cmc_parameter' => null,
        ],
        [
            'nilai' => 59003.0,
            'label' => '60000',
            'resolusi' => 0.1,
            'desimal' => 1,
            'desimal_sertifikat' => 1,
            'u_persen' => 0.23,
            'standar' => ['Viscosity Standard Solution 60000 cP', '4230901097'],
            'cmc_parameter' => 'viskositas (cP)-Std 60000 cP',
        ],
        [
            'nilai' => 99613.0,
            'label' => '100000',
            'resolusi' => 0.1,
            'desimal' => 1,
            'desimal_sertifikat' => 1,
            'u_persen' => 0.46,
            'standar' => ['Viscosity Standard Solution 100000 cP', '1251704078'],
            // `DATABASE!S9` juga kosong.
            'cmc_parameter' => null,
        ],
    ];

    /**
     * Titik yang PUNYA larutan standar tapi BELUM punya CMC terakreditasi —
     * 3000 cP & 100000 cP.
     *
     * `DATABASE!S5:S7` cuma berisi tiga angka (102 cP → 0,2 · 1028 cP → 2,1 ·
     * 58021 cP → 140), sementara baris ke-4 & ke-5 punya nomor tapi kolom
     * CMC-nya kosong. Sel `CMC Laboratory` di blok 3000 & 100000
     * (`PERHITUNGAN U95%!AC63` & `AC101`) memang kosong juga, jadi
     * `MAX(U, kosong)` di sana = U hitung apa adanya.
     *
     * Artinya lab MENGUKUR dua titik itu tapi tidak MENGKLAIM kemampuan di
     * situ — dan itu keadaan yang sah, bukan data bolong. Yang dilaporkan
     * ketidakpastian hitungnya, tanpa lantai. Sama perlakuannya dengan titik
     * 61898 cP yang di luar batas lingkup KAN.
     */
    public const TITIK_TANPA_CMC = ['3000', '100000'];

    /**
     * Tabel D-2 Brookfield (`MPE Visco.csv`) — LABEL model alat, urut baris
     * master `B6:C17`. Dua kolom modelnya dua-duanya tercetak di kertas: yang
     * di BADAN alat dan yang di LAYAR. Teknisi milih satu baris; dua-duanya
     * ditampilkan biar dia bisa cocokin dari mana pun yang kebaca. Angka TK
     * (`D6:D17`) = data acuan lapis 1 [TabelStandarViscometer::tk], dipasang
     * per posisi oleh [tabelTk].
     *
     * @var list<array{badan: string, layar: string}>
     */
    public const TABEL_TK = [
        ['badan' => 'DV2TLV', 'layar' => 'LV'],
        ['badan' => '2.5DV2TLV', 'layar' => 'L3'],
        ['badan' => '5DV2TLV', 'layar' => 'L5'],
        ['badan' => '1/4DV2TRV', 'layar' => 'RQ'],
        ['badan' => '1/2DV2TRV', 'layar' => 'RH'],
        ['badan' => 'DV2TRV', 'layar' => 'RV'],
        ['badan' => 'DV2THA', 'layar' => 'HA'],
        ['badan' => '2DV2THA', 'layar' => 'A2'],
        ['badan' => '2.5DV2THA', 'layar' => 'A3'],
        ['badan' => 'DV2THB', 'layar' => 'HB'],
        ['badan' => '2DV2THB', 'layar' => 'B3'],
        ['badan' => '2.5DV2THB', 'layar' => 'B5'],
    ];

    /**
     * Tabel D-1 Brookfield (`MPE Visco.csv`) — LABEL spindle (urut baris
     * master `C22:C84`), dikelompokkan seperti di kertas. Angka SMC
     * (`D22:D84`) = data acuan lapis 1 [TabelStandarViscometer::smc], dipasang
     * per posisi oleh [tabelSmc].
     *
     * Ditulis lengkap 63 baris, bukan cuma tiga yang kepakai sesi contoh:
     * daftarnya yang tercetak di lembar kerja, dan teknisi milih dari situ.
     *
     * @var list<array{spindle: string, grup: string}>
     */
    public const TABEL_SMC = [
        ['spindle' => 'RV1', 'grup' => 'RV'],
        ['spindle' => 'RV2', 'grup' => 'RV'],
        ['spindle' => 'RV3', 'grup' => 'RV'],
        ['spindle' => 'RV4', 'grup' => 'RV'],
        ['spindle' => 'RV5', 'grup' => 'RV'],
        ['spindle' => 'RV6', 'grup' => 'RV'],
        ['spindle' => 'RV7', 'grup' => 'RV'],
        ['spindle' => 'HA1', 'grup' => 'HA'],
        ['spindle' => 'HA2', 'grup' => 'HA'],
        ['spindle' => 'HA3', 'grup' => 'HA'],
        ['spindle' => 'HA4', 'grup' => 'HA'],
        ['spindle' => 'HA5', 'grup' => 'HA'],
        ['spindle' => 'HA6', 'grup' => 'HA'],
        ['spindle' => 'HA7', 'grup' => 'HA'],
        ['spindle' => 'HB1', 'grup' => 'HB'],
        ['spindle' => 'HB2', 'grup' => 'HB'],
        ['spindle' => 'HB3', 'grup' => 'HB'],
        ['spindle' => 'HB4', 'grup' => 'HB'],
        ['spindle' => 'HB5', 'grup' => 'HB'],
        ['spindle' => 'HB6', 'grup' => 'HB'],
        ['spindle' => 'HB7', 'grup' => 'HB'],
        ['spindle' => 'LV1', 'grup' => 'LV'],
        ['spindle' => 'LV2', 'grup' => 'LV'],
        ['spindle' => 'LV3', 'grup' => 'LV'],
        ['spindle' => 'LV4 or 4B2', 'grup' => 'LV'],
        ['spindle' => 'LV5', 'grup' => 'LV'],
        ['spindle' => 'LV-2C', 'grup' => 'LV'],
        ['spindle' => 'LV-3C', 'grup' => 'LV'],
        ['spindle' => 'SPIRAL', 'grup' => 'SPIRAL'],
        ['spindle' => 'T-A', 'grup' => 'T'],
        ['spindle' => 'T-B', 'grup' => 'T'],
        ['spindle' => 'T-C', 'grup' => 'T'],
        ['spindle' => 'T-D', 'grup' => 'T'],
        ['spindle' => 'T-E', 'grup' => 'T'],
        ['spindle' => 'T-F', 'grup' => 'T'],
        ['spindle' => 'ULA', 'grup' => 'ULA'],
        ['spindle' => 'DIN-81', 'grup' => 'DIN'],
        ['spindle' => 'DIN-82', 'grup' => 'DIN'],
        ['spindle' => 'DIN-83', 'grup' => 'DIN'],
        ['spindle' => 'DIN-85', 'grup' => 'DIN'],
        ['spindle' => 'DIN-86', 'grup' => 'DIN'],
        ['spindle' => 'DIN-87', 'grup' => 'DIN'],
        ['spindle' => 'SC4-14', 'grup' => 'SC4'],
        ['spindle' => 'SC4-15', 'grup' => 'SC4'],
        ['spindle' => 'SC4-16', 'grup' => 'SC4'],
        ['spindle' => 'SC4-18', 'grup' => 'SC4'],
        ['spindle' => 'SC4-21', 'grup' => 'SC4'],
        ['spindle' => 'SC4-25', 'grup' => 'SC4'],
        ['spindle' => 'SC4-27', 'grup' => 'SC4'],
        ['spindle' => 'SC4-28', 'grup' => 'SC4'],
        ['spindle' => 'SC4-29', 'grup' => 'SC4'],
        ['spindle' => 'SC4-31', 'grup' => 'SC4'],
        ['spindle' => 'SC4-34', 'grup' => 'SC4'],
        ['spindle' => 'CPE-40 or CPA-40Z', 'grup' => 'CPE/CPA'],
        ['spindle' => 'CPE-41 or CPA-41Z', 'grup' => 'CPE/CPA'],
        ['spindle' => 'CPE-42 or CPA-42Z', 'grup' => 'CPE/CPA'],
        ['spindle' => 'CPE-51 or CPA-51Z', 'grup' => 'CPE/CPA'],
        ['spindle' => 'CPE-52 or CPA-52Z', 'grup' => 'CPE/CPA'],
        ['spindle' => 'V-71', 'grup' => 'V'],
        ['spindle' => 'V-72', 'grup' => 'V'],
        ['spindle' => 'V-73', 'grup' => 'V'],
        ['spindle' => 'V-74', 'grup' => 'V'],
        ['spindle' => 'V-75', 'grup' => 'V'],
    ];

    /**
     * Baris tabel STANDARD di lembar kerja. Tiga larutan + termometer & sensor
     * standar (`DATABASE` R13:Z17). Kertas Rev.3 nulis larutan 100 cP dua kali
     * lalu 30000 cP — lihat "Cetakan Rev.3 vs master" di dokumentasi kelas.
     *
     * @var list<array{label: string, cocok: list<string>}>
     */
    public const STANDARD_TERCETAK = [
        ['label' => 'Viscosity Standard Solution 100 cP', 'cocok' => ['Viscosity Standard Solution 100 cP', '1241202088']],
        ['label' => 'Viscosity Standard Solution 1000 cP', 'cocok' => ['Viscosity Standard Solution 1000 cP', '1252905118']],
        ['label' => 'Viscosity Standard Solution 3000 cP', 'cocok' => ['Viscosity Standard Solution 3000 cP', '2241502068']],
        ['label' => 'Viscosity Standard Solution 60000 cP', 'cocok' => ['Viscosity Standard Solution 60000 cP', '4230901097']],
        ['label' => 'Viscosity Standard Solution 100000 cP', 'cocok' => ['Viscosity Standard Solution 100000 cP', '1251704078']],
        ['label' => 'Termometer & Sensor Std.', 'cocok' => ['Termometer & Sensor Std.', '23P1005', 'SH1/20']],
    ];

    /**
     * SEMUA unit thermohygro lab, dikelompokkan Insitu vs Inlab. Cetakan Rev.3
     * cuma NYETAK empat kotak — TH-2, TH-6, TH-7 (Insitu) & TH-4 (Inlab) —
     * dan itu ditandai `di_kertas`, BUKAN dipakai buat mempersempit daftarnya.
     *
     * Mempersempit persis itu yang pernah dicoba dan gagal: sertifikat pH
     * master `012-CAL-524` memakai TH-3, TH-3 nggak ada di daftar yang
     * dipersempit, dan Env. Condition tiga alat meleset dari master pada 10 Agt
     * 2026 — bukan karena salah hitung, tapi karena tabel koreksi unit yang
     * salah. Yang tau unit mana yang beneran dibawa itu teknisinya.
     *
     * @var list<array{label: string, grup: string, di_kertas: bool}>
     */
    public const THERMOHYGRO_TERCETAK = [
        ['label' => 'TH-1', 'grup' => 'Inlab', 'di_kertas' => false],
        ['label' => 'TH-3', 'grup' => 'Inlab', 'di_kertas' => false],
        ['label' => 'TH-4', 'grup' => 'Inlab', 'di_kertas' => true],
        ['label' => 'TH-5', 'grup' => 'Inlab', 'di_kertas' => false],
        ['label' => 'TH-7', 'grup' => 'Insitu', 'di_kertas' => true],
        ['label' => 'TH-2', 'grup' => 'Insitu', 'di_kertas' => true],
        ['label' => 'TH-6', 'grup' => 'Insitu', 'di_kertas' => true],
    ];

    public function kode(): string
    {
        return 'viscometer';
    }

    /** Lapis 1: angka TK & SMC Brookfield (`tabel-standar-viscometer.json`). */
    public function skemaAcuan(): ?array
    {
        return TabelStandarViscometer::skemaAcuan();
    }

    public function namaAlatKemampuan(): string
    {
        return 'Viscometer';
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_VISCOMETER;
    }

    public function besaran(): string
    {
        return 'viskositas';
    }

    /**
     * Larutan standar viskositas PUNYA kurva suhu — bedanya dari buffer pH cuma
     * bentuk datanya (tabel sertifikat, bukan polinom kuadratik). Dibiarin
     * `true` supaya `CalibrationValidator` beneran mperingatin kalau
     * `koefisien_suhu` standarnya belum keisi: tanpa tabel itu, suhu yang
     * susah-susah dicatat teknisi kebuang dan nilai acuannya jatuh ke nominal
     * botol.
     */
    public function standarBerkurvaSuhu(): bool
    {
        return true;
    }

    /**
     * Alat ini DIVONIS, tapi batasnya nggak datang dari `equipments.toleransi`
     * — dia dihitung per titik lewat [toleransiTitik]. `true` di sini bikin
     * validator tetap nganggep vonis itu wajib ada; yang nyediain angkanya
     * profil ini, bukan kolom master alat.
     */
    public function punyaToleransi(): bool
    {
        return true;
    }

    /**
     * Batasnya MPE per titik, bukan satu angka di `equipments.toleransi` —
     * lihat `toleransiTitik()`. Kolom alatnya sengaja NULL.
     */
    public function toleransiDariKolomAlat(): bool
    {
        return false;
    }

    /**
     * Cadangan buat titik yang nggak ada di [TITIK] — dua desimal, aturan umum
     * alat beresolusi kecil. Titik yang dikenal lewat
     * [desimalSertifikatTitik], yang menang duluan.
     */
    public function desimalSertifikat(): ?int
    {
        return self::DESIMAL_SERTIFIKAT;
    }

    /**
     * Desimal cetak PER BARIS, dibaca dari format sel `SERTIFIKAT` C23:R27
     * master terbaru: `0.00` · `0.0` · `0` · `0.0` · `0.0`.
     *
     * Ini yang menjawab butir 5 `docs/pertanyaan-lab-viscometer.md`. Waktu
     * dokumen itu ditulis yang ada cuma export CSV — dan CSV nggak nyimpen
     * format sel, jadi jumlah desimalnya memang belum bisa dibuktikan dan
     * dipakai dua desimal seragam sementara. Berkas `.xlsm`-nya sekarang ada,
     * dan bunyinya BUKAN seragam.
     *
     * Kenapa beda-beda masuk akal: 79,90 cP dan 2709,8 cP dibaca alat yang
     * sama dengan resolusi yang sama (1 cP). Menulis `2709,80` mengklaim dua
     * angka penting yang nggak ada, dan menulis `79,9` membuang satu yang ada.
     */
    public function desimalSertifikatTitik(float $titikUkur): ?int
    {
        $titik = $this->titikTerdekatRelatif($titikUkur);

        return $titik['desimal_sertifikat'] ?? null;
    }

    /**
     * Kolom Standard Value ditulis PENUH sebanyak desimal barisnya (B3a / R9,
     * K-50-15): `SERTIFIKAT!C23` berformat `0.00` dan master mencetak `79.90`
     * (`sertifikat.terang.pdf`), bukan `79.9`. Format tetap Excel tidak
     * membuang nol di belakang. Baris lain tidak berubah: `C24` `0.0` →
     * `755.7`, `C25` `0` → `2496` (tidak punya nol di belakang yang terbuang).
     * Dibekukan per baris snapshot BARU (`standar_ringkas`).
     */
    public function nolBelakangStandarDibuang(): bool
    {
        return false;
    }

    /**
     * `k` dikunci 2, nggak dihitung dari `v_eff`.
     *
     * Sumbernya dokumen lab, bukan penyederhanaan: sel `k` di
     * `PERHITUNGAN U95%` isinya `2` buat titik 100 & 1000 cP, sertifikat
     * masternya nulis `Coverage Factor ( k ) = 2`, dan keempat baris CMC
     * viscometer di `calibration_capabilities` juga `faktor_cakupan = 2`.
     *
     * Tanpa ini, titik 100 cP kena t-student `2,5706` (v_eff cuma 5,376 karena
     * Type A dominan di 5 pengulangan) dan U95-nya kecetak `0,63` — 28,5% di
     * atas `0,49` yang ada di lembar lab.
     *
     * **Cuma viscometer.** Workbook pH lab ngitung k beneran, termasuk
     * `2,77645` waktu `v_eff`-nya 4,92 — lihat
     * `CalibrationProfile::faktorCakupanTetap()`. Dipukul rata ke semua alat,
     * sertifikat pH yang udah beredar ikut berubah bunyi.
     */
    public function faktorCakupanTetap(): ?float
    {
        return 2.0;
    }

    /**
     * V-3 (saklar `viscometer.k_pendekatan_t` = `pendekatan_t_master`): blok 3000, 60000, dan 100000 cP memakai
     * pendekatan t master `PERHITUNGAN U95%!AC61` = ((2,35746 x 1,099) + (v_eff x 1,9599999)) / v_eff; blok 100 dan
     * 1000 cP tetap k = 2 (sel k diketik 2). Bawaan `tetap_2`: null, k = 2 di semua titik.
     */
    public function nilaiAcuanStandar(Standard $standard, ?float $suhuLarutan, float $titikUkur, bool $varianMili = false): ?float
    {
        if ((string) $standard->no_sertifikat === self::SERIAL_LARUTAN_3000 && $this->nilaiLarutanMaster()) {
            $tabel = $standard->koefisien_suhu['tabel'] ?? null;

            if (is_array($tabel)) {
                $ketikan = [[25.0, 3437.0], [37.78, 1398.0]];

                foreach ($tabel as &$baris) {
                    foreach ($ketikan as [$suhu, $nilai]) {
                        if (isset($baris['suhu']) && abs((float) $baris['suhu'] - $suhu) < 1e-9) {
                            $baris['nilai'] = $nilai;
                        }
                    }
                }
                unset($baris);

                $salinan = $standard->replicate();
                $salinan->koefisien_suhu = ['tabel' => $tabel];

                return $salinan->nilaiPadaSuhu($suhuLarutan);
            }
        }

        return parent::nilaiAcuanStandar($standard, $suhuLarutan, $titikUkur, $varianMili);
    }

    private function nilaiLarutanMaster(): bool
    {
        return app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_NILAI_LARUTAN) === 'ketikan_master';
    }

    public function konstantaPendekatanTFaktorCakupan(float $titikUkur, Standard $standard): ?float
    {
        if (app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_K_PENDEKATAN_T) !== 'pendekatan_t_master') {
            return null;
        }

        $nominal = $this->nominalTitik($titikUkur, $standard);

        if ($nominal === null) {
            return null;
        }

        foreach ([3987.0, 59003.0, 99613.0] as $blok) {
            if (abs($nominal - $blok) < 1e-9) {
                return 2.35746 * 1.099;
            }
        }

        return null;
    }

    /**
     * Kolom keempat `U95%, k=2`, satu angka per baris — persis
     * `SERTIFIKAT.csv` baris 19-22.
     *
     * Tiap titik viscometer punya U95 sendiri dan jaraknya jauh: 0,49 cP di
     * titik 100, 145,72 cP di titik 60000. Waktu lembarnya masih diringkas satu
     * baris `Uncertainty U95% = ±` (bentuk lima alat lain), yang kecetak cuma
     * punya titik pertama dan dua angka sisanya nggak muncul di dokumen sama
     * sekali.
     */
    public function u95PerTitik(): bool
    {
        return true;
    }

    /**
     * Kepala master viscometer (`5-viscometer…!B12:I13`, `master-olah-data-
     * viscometer!B12:I13`) memakai DUA baris berlabel terpisah, bukan satu
     * `Capacity/Graduation`: `Capacity : - cP` dan `Graduation : Variable cP`
     * (master terbaru; master lama `0.1 cP`). B1 / R7.
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        $tataLetak = parent::tataLetakSertifikat($sesi);
        $kepala = [];

        foreach ($tataLetak['kepala'] as $baris) {
            if (($baris[0]['kunci'] ?? null) === 'capacity_graduation') {
                $kepala[] = [['kunci' => 'capacity', 'label' => 'Capacity'], null];
                $kepala[] = [['kunci' => 'graduation', 'label' => 'Graduation'], null];

                continue;
            }

            $kepala[] = $baris;
        }

        return [...$tataLetak, 'kepala' => $kepala];
    }

    /**
     * Nilai dua baris kepala di atas. Capacity master selalu `-` (`INPUT
     * DATA!E15` kedua workbook): viscometer ini berganti spindle & rentang,
     * jadi tidak punya satu kapasitas. Graduation: `Variable` bila resolusi
     * per titik yang ditulis teknisi (`spesifikasi_alat.resolusi_titik_N`)
     * tidak seragam (master terbaru, `F13`), selain itu resolusi alat
     * (master lama, `INPUT DATA!E16`). Satuan `cP`.
     *
     * @return array<string, string|null>
     */
    public function isiTambahanKepala(CalibrationSession $sesi): array
    {
        $spek = is_array($sesi->spesifikasi_alat) ? $sesi->spesifikasi_alat : [];
        $perTitik = [];

        foreach (array_keys(self::TITIK) as $i) {
            $nilai = $spek['resolusi_titik_'.($i + 1)] ?? null;

            if (is_numeric($nilai)) {
                $perTitik[] = (float) $nilai;
            }
        }

        $beragam = $perTitik !== [] && max($perTitik) - min($perTitik) > 1e-9;
        $resolusi = $sesi->equipment?->resolusi;

        $graduasi = match (true) {
            $beragam => 'Variable',
            $resolusi === null => '-',
            default => Angka::idRingkas((float) $resolusi, 6),
        };

        return [
            'capacity' => '- '.self::SATUAN,
            'graduation' => $graduasi.' '.self::SATUAN,
        ];
    }

    /**
     * `Spindel No. : HA1, HA2, HA7` — `Speed (rpm) : 63, 62, 62`. Persis
     * posisinya di `SERTIFIKAT.csv` baris 18: satu baris di atas tabel
     * `CALIBRATION REPORT`, sekali per sertifikat.
     *
     * Master nyetak kolom "No." SEBAGAI ANGKA doang (`1,2,7`, bukan
     * `HA1,HA2,HA7`) — lihat `INPUT DATA.csv` baris 44, kolom "No.Spindle
     * (automatic filled)". Itu turunan Excel dari kode spindle, murni
     * dekorasi: nggak pernah masuk satu sel hitungan pun (SMC dicari dari
     * KODE spindle lewat [TABEL_SMC], bukan dari angka ini), dan nggak ada
     * aturan yang jelas buat spindle yang nggak berakhiran satu digit
     * (`T-A`, `SPIRAL`, `ULA`, dst — 60 dari 63 baris [TABEL_SMC]). Yang
     * dicetak di sini kode spindle ASLINYA: nggak ambigu, kebaca lengkap,
     * dan sama persis sama yang dipilih teknisi di layar & yang masuk rumus
     * MPE.
     *
     * Titik yang spindle/RPM-nya belum diisi teknisi dilewati, bukan bikin
     * seluruh baris gagal cetak — sama semangatnya kayak "belum divonis" di
     * [toleransiTitik]: yang kosong dilaporkan sebagai kosong, bukan
     * dihilangkan diam-diam ATAU nge-block baris yang lain.
     */
    public function catatanAtasTabelHasil(CalibrationSession $sesi): ?string
    {
        $pembacaanPerTitik = $sesi->rawMeasurements
            ->where('tahap', 'sesudah_adjustment')
            ->groupBy('titik_ke');

        $spindle = [];
        $rpm = [];

        foreach ($sesi->uncertaintyCalculations->sortBy('titik_ke') as $titik) {
            $baris = $pembacaanPerTitik->get((int) $titik->titik_ke)?->first();

            if ($baris === null || $baris->spindle === null || $baris->rpm === null) {
                continue;
            }

            $spindle[] = $baris->spindle;
            $rpm[] = Angka::idRingkas((float) $baris->rpm, 2);
        }

        if ($spindle === []) {
            return null;
        }

        return sprintf(
            'Spindel No. : %s — Speed (rpm) : %s',
            implode(', ', $spindle),
            implode(', ', $rpm),
        );
    }

    /**
     * Tiap sel di lembar ini isinya SEPASANG angka (pembacaan cP + suhu larutan
     * °C), dan standarnya berdiri sebagai judul baris dengan Repeat 1..5
     * berjajar ke kanan — bentuk yang sama persis kayak lembar pH &
     * Turbidimeter. Bukan bentuk spektro.
     */
    public function bentukPindaiFoto(): array
    {
        // `didukung` & `lokal` disebut EKSPLISIT, bukan diwarisi bawaan.
        //
        // Dua kunci ini sempat dihilangkan dari sini, dan nilainya diam-diam
        // datang dari bawaan gabungan di `WorksheetExtractionController`. Itu
        // berarti gerbang yang menentukan foto lembar ini boleh keluar HP atau
        // nggak diputuskan di CONTROLLER, bukan di profil yang tahu kertasnya.
        // Waktu bawaan itu diturunkan buat menutup lubang lain, jalur foto
        // lembar ini ikut mati tanpa ada yang berniat begitu.
        return [
            'kolom_suhu' => true,
            'standar_di_baris' => false,
            'didukung' => true,
            'lokal' => true,
        ];
    }

    /**
     * Resolusi seragam di kelima titik, jadi balik `null` dan pemakainya jatuh
     * ke `equipments.resolusi`. Kertas Rev.3 nyediain kotak resolusi per titik
     * ("* Resolusi tuliskan pada masing-masing titik kalibrasi"); yang diisi
     * teknisi ke situ dicatat di `spesifikasi_alat` dan dibandingin di
     * [peringatanSesi] — bukan diam-diam dipakai buat ngitung sebelum lab
     * mastiin ada alat yang beneran begitu.
     *
     * Angkanya milik ALAT PELANGGAN, bukan milik profil — yang dipakai
     * `equipments.resolusi` masing-masing alat.
     *
     * ## Kenapa 0,1 dan bukan 1, walau `INPUT DATA!E16` menulis 1
     *
     * Master terbaru memakai DUA angka resolusi dalam satu sesi, dan tidak
     * konsisten ke dua arah sekaligus:
     *
     *   blok U95      sel resolusi          pembacaan di lembar     cocok?
     *   100 cP        `K5` = 0,1            79,7 / 79,6  (0,1)      ya
     *   1000 cP       `K31` = `E16` = 1     779,5        (0,1)      tidak
     *   3000 cP       `K50` = `K5` = 0,1    2709 / 2710  (1)        tidak
     *   60000 cP      `K69` = `K50` = 0,1   —                       —
     *   100000 cP     `K88` = `K69` = 0,1   —                       —
     *
     * Tidak ada satu angka yang mereproduksi kelima blok, jadi yang dipilih
     * yang paling banyak didukung: **0,1**, dipakai empat dari lima blok DAN
     * dikonfirmasi pembacaan di dua titik pertama (alat yang resolusinya 1 cP
     * tidak bisa menampilkan 79,7).
     *
     * Konsekuensinya blok 1000 cP kita keluar `uc` 1,1867 sementara sel master
     * 1,2209 — 2,8 % lebih kecil. Itu satu-satunya titik yang meleset karena
     * hal ini, dan arahnya diketahui. Ditanyakan ke lab di
     * `docs/pertanyaan-lab-viscometer.md`: alat DV Plus ini daya bacanya
     * berubah menurut rentang (0,1 cP di bawah ~1000, 1 cP di atasnya), dan
     * kalau memang begitu yang perlu ditambah bukan satu angka melainkan
     * resolusi per titik — kotaknya sudah ada di lembar kerja.
     */
    public function resolusiTitik(float $titikUkur): ?float
    {
        return null;
    }

    /**
     * Jangkauan tabel sertifikat larutan pada suhu kerja 20-37,78 °C, per
     * titik. Ini yang jadi pita sel pindai, bukan nominal ±10 %.
     *
     * Lihat `CalibrationProfile::pitaPembacaan()` soal kenapa aturan umumnya
     * nggak bisa dipakai di sini.
     */
    public const JANGKAUAN_LARUTAN = [
        // Sengaja LIST, bukan map bernomor: kunci array PHP nggak bisa float —
        // `99.65 => …` diam-diam jadi `99 => …` dan barisnya nggak pernah
        // ketemu, sementara dua baris lain (1018, 59003) yang kebetulan bulat
        // tetap jalan. Setengah fitur yang kelihatan hidup.
        ['nominal' => 99.65, 'min' => 51.1, 'maks' => 134.0],
        ['nominal' => 1018.0, 'min' => 419.5, 'maks' => 1504.0],
        ['nominal' => 3987.0, 'min' => 1613.0, 'maks' => 5082.0],
        ['nominal' => 59003.0, 'min' => 19259.0, 'maks' => 95192.0],
        ['nominal' => 99613.0, 'min' => 71819.056, 'maks' => 110487.0],
    ];

    /**
     * Kelonggaran di luar jangkauan larutan, buat alat yang MEMANG meleset.
     *
     * Yang dibaca sel itu pembacaan UUT, bukan nilai larutannya: alat yang
     * belum di-adjust boleh jauh dari acuan. 20 % dipilih karena masih 5x
     * lebih ketat dari kesalahan yang mau ditangkap penjaga ini — geseran
     * titik desimal, yang selalu 10x.
     */
    public const KELONGGARAN_PITA = 1.2;

    /**
     * Pita per baris, dari jangkauan larutan × kelonggaran.
     *
     * Penjaga rasio ikut dilonggarkan ke 0,25-2,0×: batas bawah baris 60000 cP
     * (16049 cP) itu 0,27× nominalnya, jadi rasio bawaan 0,5 bakal nolak
     * pembacaan sah di suhu tinggi sebelum pitanya sempat dipakai. 10x tetap
     * ketangkep — 631813 itu 10,7× dan 6318 itu 0,107×.
     */
    public function pitaPembacaan(float $titikUkur): ?array
    {
        foreach (self::JANGKAUAN_LARUTAN as $j) {
            if (abs($titikUkur - $j['nominal']) > 1e-6) {
                continue;
            }

            return [
                'min' => $j['min'] / self::KELONGGARAN_PITA,
                'maks' => $j['maks'] * self::KELONGGARAN_PITA,
                'rasio_min' => 0.25,
                'rasio_maks' => 2.0,
            ];
        }

        return null;
    }

    /**
     * Tiap titik cuma boleh diisi pakai larutannya sendiri — 60000 cP nggak
     * pernah dibaca pakai botol 100 cP.
     *
     * Toleransi pencocokannya relatif ([TOLERANSI_PASANGAN_TITIK], 2 %), dan
     * di sini itu MASIH sempit: jarak antar titik nominal 99,65 → 1018 → 59003
     * itu sepuluh kali lipat, sementara jendelanya cuma ±2 %.
     *
     * @return list<array{titik: float, standar: list<string>}>
     */
    public function standarPerTitik(): array
    {
        return array_map(
            static fn (array $t): array => ['titik' => $t['nilai'], 'standar' => $t['standar']],
            self::TITIK,
        );
    }

    /**
     * Budget 4 komponen Viscometer buat satu titik.
     *
     * Balik `null` kalau `u_temperature` belum keisi di baris CMC-nya — jatuh ke
     * jalur CMC lama, bukan ngarang komponen suhu dari angka yang nggak ada.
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

        // Nilai NOMINAL @25 °C, bukan `$titikUkur` yang sudah tergeser suhu.
        //
        // `$titikUkur` yang nyampe ke sini sudah dilewatin
        // `Standard::nilaiPadaSuhu()` sama `GumCalculator::hitungTitik()`, jadi
        // isinya 93,87566510172147 — bukan 99,65. Dipakai di dua komponen di
        // bawah, ci suhu dan U kalibrator meleset ~6 % dan ketiga U95 nggak
        // cocok lagi sama master.
        $nominal = $this->nominalTitik($titikUkur, $standard);

        if ($nominal === null) {
            return null;
        }

        $sqrt3 = sqrt(3);
        $kStandar = $standard->faktor_cakupan ?: 2.0;
        $uTemperature = (float) $kemampuan->u_temperature;
        $resolusi = (float) ($equipment->resolusi ?: self::TITIK[0]['resolusi']);

        // U95 sertifikat kalibrator = persen sertifikat × nilai nominalnya.
        // Diambil dari `standards.ketidakpastian` kalau sudah keisi absolut
        // (jalur normal, diisi seeder), dan dihitung dari tabel sertifikat
        // kalau belum — biar standar yang baru diinput lab lewat panel nggak
        // diam-diam jatuh ke nol.
        $uStandar = $standard->ketidakpastian !== null
            ? (float) $standard->ketidakpastian
            : $this->uStandarDariTabel($standard, $nominal);

        if ($uStandar === null) {
            return null;
        }

        // V-2: master `PERHITUNGAN U95%!N16` = 0,13 % x 99,65 (`Tabel Pengaruh Temperature!D41`).
        if ((string) $standard->no_sertifikat === self::SERIAL_LARUTAN_100 && $this->nilaiLarutanMaster()) {
            $uStandar = 0.0013 * $nominal;
        }

        // Rumus rumah lab, sama persis kayak Turbidimeter & Chlorine —
        // bedanya cuma pengalinya nilai NOMINAL, bukan titik tergeser.
        $ciSuhu = ($uTemperature / self::PEMBAGI_CI_SUHU) * $nominal;

        $gerbang = app(ParameterKeputusanMetode::class);

        // V-1 (saklar `viscometer.resolusi_blok_1000` = `diketik_1`): master `N36 = INPUT DATA!E16`
        // = 1 cP hanya di blok 1000 cP. Bawaan `resolusi_alat` (resolusi alat di semua titik).
        if (abs($nominal - 1018.0) < 1e-9) {
            $putusanRes = $gerbang->putusan(self::PARAMETER_RESOLUSI_BLOK_1000);
            if ($putusanRes->nilai === 'diketik_1' && isset($putusanRes->data['resolusi'])) {
                $resolusi = (float) $putusanRes->data['resolusi'];
            }
        }

        // V-6 (saklar `viscometer.ci_suhu_blok_tinggi` = `nol_master`): master `X75`/`X94` merujuk
        // sel kosong (`AE28`/`AE47`), jadi ci suhu blok 60000 dan 100000 cP = 0. Bawaan `nominal`.
        if ((abs($nominal - 59003.0) < 1e-9 || abs($nominal - 99613.0) < 1e-9)
            && $gerbang->nilai(self::PARAMETER_CI_SUHU_BLOK_TINGGI) === 'nol_master') {
            $ciSuhu = 0.0;
        }

        return [
            [
                'sumber' => 'ketidakpastian_standar',
                'keterangan' => sprintf(
                    'Sertifikat kalibrator %s (U=%s %s, k=%s) pada %s °C',
                    $standard->nama, $uStandar, self::SATUAN, $kStandar, self::SUHU_ACUAN,
                ),
                'distribusi' => 'normal',
                'u' => $uStandar / $kStandar,
                'ci' => 1.0,
                'vi' => self::VI_KALIBRATOR,
            ],
            [
                'sumber' => 'resolusi_alat',
                'keterangan' => sprintf('Daya baca alat %s %s', $resolusi, self::SATUAN),
                'distribusi' => 'persegi',
                'u' => ($resolusi / 2.0) / $sqrt3,
                'ci' => 1.0,
                'vi' => 1_000_000,
            ],
            [
                'sumber' => 'ketidakpastian_temperature',
                'keterangan' => sprintf(
                    'UTemperature %s °C (÷√3), ci (%s/%s)·%s',
                    $uTemperature, $uTemperature, self::PEMBAGI_CI_SUHU, $nominal,
                ),
                'distribusi' => 'persegi',
                'u' => $uTemperature / $sqrt3,
                'ci' => $ciSuhu,
                'vi' => self::VI_TEMPERATURE,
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
     * Batas keberterimaan titik ini = MPE Brookfield. `null` kalau spindle atau
     * RPM-nya belum keisi — tanpa dua itu Fullscale nggak punya arti, dan
     * ngarang angka toleransi berarti ngarang vonis PASS/FAIL.
     *
     * @param  array<string, mixed>  $konteks  `spindle`, `rpm`, `tk` dari baris pembacaan & sesi
     */
    public function toleransiTitik(
        float $titikUkur,
        float $rataRata,
        Equipment $equipment,
        array $konteks = [],
    ): ?float {
        $fullscale = $this->fullscale(
            $konteks['tk'] ?? null,
            $konteks['spindle'] ?? null,
            $konteks['rpm'] ?? null,
        );

        if ($fullscale === null) {
            return null;
        }

        return self::PERSEN_MPE * $fullscale + self::PERSEN_MPE * abs($rataRata);
    }

    /**
     * `Fullscale = TK × SMC × 10000 / RPM`, satuan cP.
     *
     * Publik karena dua pemakai di luar jalur hitung: test yang ngadu ke blok
     * "MPE Check" master, dan layar yang mau nampilin Fullscale-nya ke teknisi
     * biar dia bisa lihat spindle-nya kekecilan atau nggak.
     *
     * @param  float|string|null  $tk  Torque Constant, atau kode model ([TABEL_TK])
     * @param  string|null  $spindle  kode spindle ([TABEL_SMC])
     */
    public function fullscale(float|string|null $tk, ?string $spindle, float|int|null $rpm): ?float
    {
        $nilaiTk = is_string($tk) ? $this->tkModel($tk) : ($tk === null ? null : (float) $tk);
        $smc = $spindle === null ? null : $this->smcSpindle($spindle);
        $rpm = $rpm === null ? null : (float) $rpm;

        if ($nilaiTk === null || $smc === null || $rpm === null || $rpm <= 0.0) {
            return null;
        }

        return $nilaiTk * $smc * 10000.0 / $rpm;
    }

    /** TK dari kode model, dicocokin ke nama di BADAN maupun di LAYAR. */
    public function tkModel(string $model): ?float
    {
        $cari = mb_strtolower(trim($model));

        foreach (self::tabelTk() as $baris) {
            if (mb_strtolower($baris['badan']) === $cari || mb_strtolower($baris['layar']) === $cari) {
                return $baris['tk'];
            }
        }

        return null;
    }

    /**
     * Tabel D-2 lengkap: label kode ([TABEL_TK]) + angka TK data acuan
     * ([TabelStandarViscometer::tk]) dipasang per posisi baris master.
     *
     * @return list<array{badan: string, layar: string, tk: float}>
     */
    public static function tabelTk(): array
    {
        return self::pasangkan(self::TABEL_TK, TabelStandarViscometer::tk(), 'tk');
    }

    /**
     * Tabel D-1 lengkap: label spindle & grup ([TABEL_SMC]) + angka SMC data
     * acuan ([TabelStandarViscometer::smc]), per posisi baris master.
     *
     * @return list<array{spindle: string, smc: float, grup: string}>
     */
    public static function tabelSmc(): array
    {
        $hasil = [];

        foreach (self::pasangkan(self::TABEL_SMC, TabelStandarViscometer::smc(), 'smc') as $b) {
            $hasil[] = ['spindle' => $b['spindle'], 'smc' => $b['smc'], 'grup' => $b['grup']];
        }

        return $hasil;
    }

    /**
     * Pasang angka acuan ke label kode per posisi. Jumlah beda = data acuan
     * tidak lagi sebaris dengan label lembar kerja — gagal keras, jangan
     * memasang SMC spindle lain diam-diam.
     *
     * @param  list<array<string, string>>  $label
     * @param  list<float>  $angka
     * @return list<array<string, string|float>>
     */
    private static function pasangkan(array $label, array $angka, string $kunci): array
    {
        if (count($label) !== count($angka)) {
            throw new RuntimeException(sprintf(
                'Data acuan viscometer brookfield.%s berisi %d angka, label lembar kerja %d baris.',
                $kunci, count($angka), count($label),
            ));
        }

        return array_map(static fn (array $l, float $x): array => $l + [$kunci => $x], $label, $angka);
    }

    /** SMC dari kode spindle. */
    public function smcSpindle(string $spindle): ?float
    {
        $cari = mb_strtolower(trim($spindle));

        foreach (self::tabelSmc() as $baris) {
            if (mb_strtolower($baris['spindle']) === $cari) {
                return $baris['smc'];
            }
        }

        return null;
    }

    /**
     * Peringatan khas Viscometer buat satu sesi. Semuanya tingkat PERINGATAN:
     * hal yang MUNGKIN benar tapi pantas dilihat mata admin — bukan yang pasti
     * salah.
     *
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $temuan = [];

        $spesifikasi = is_array($sesi->spesifikasi_alat) ? $sesi->spesifikasi_alat : [];
        $model = $spesifikasi['model_visco'] ?? null;

        if ($model === null || $this->tkModel((string) $model) === null) {
            $temuan[] = [
                'kode' => 'model_visco_belum_dipilih',
                'pesan' => 'Model viscometer (kolom "Mohon pilih salah satu tipe visco") belum dipilih '
                    .'atau nggak dikenal, jadi TK-nya nggak ketemu dan MPE nggak bisa dihitung. '
                    .'Tanpa MPE, sertifikatnya terbit tanpa vonis PASS/FAIL.',
            ];
        }

        $tanpaSpindle = [];
        $suhuDiLuarTabel = [];
        $resolusiBeda = [];

        foreach ($sesi->rawMeasurements as $baris) {
            $titikKe = (int) $baris->titik_ke;

            if ($baris->spindle === null || $baris->rpm === null) {
                $tanpaSpindle[$titikKe] = $titikKe;
            }
        }

        foreach ($this->suhuRataRataPerTitik($sesi) as $titikKe => $data) {
            if ($data['suhu'] === null || $data['standard'] === null) {
                continue;
            }

            if ($data['standard']->nilaiPadaSuhu($data['suhu']) === null) {
                $suhuDiLuarTabel[$titikKe] = $data['suhu'];
            }
        }

        $resolusiAlat = $sesi->equipment?->resolusi === null ? null : (float) $sesi->equipment->resolusi;

        foreach (self::TITIK as $i => $t) {
            $ditulis = $spesifikasi['resolusi_titik_'.($i + 1)] ?? null;

            if ($ditulis === null || $resolusiAlat === null) {
                continue;
            }

            if (abs((float) $ditulis - $resolusiAlat) > 1e-9) {
                $resolusiBeda[] = sprintf('titik %s cP ditulis %s', $t['label'], $ditulis);
            }
        }

        if ($tanpaSpindle !== []) {
            $temuan[] = [
                'kode' => 'spindle_rpm_kosong',
                'pesan' => sprintf(
                    'Spindle atau RPM belum diisi di titik ke-%s. Fullscale = TK × SMC × 10000 / RPM, '
                    .'jadi tanpa dua angka itu MPE titik tersebut nggak dihitung dan vonisnya kosong.',
                    implode(', ', $tanpaSpindle),
                ),
            ];
        }

        if ($suhuDiLuarTabel !== []) {
            $pesan = [];
            foreach ($suhuDiLuarTabel as $titikKe => $suhu) {
                $pesan[] = sprintf('titik ke-%d pada %s °C', $titikKe, $suhu);
            }

            $temuan[] = [
                'kode' => 'suhu_di_luar_tabel_standar',
                'pesan' => sprintf(
                    'Suhu larutan di luar jangkauan tabel sertifikat standarnya (%s), jadi nilai acuannya '
                    .'NGGAK digeser dan yang dipakai nilai nominal botol. Ekstrapolasi sengaja nggak '
                    .'dilakukan — kurva viskositas melengkung tajam, kemiringan satu ruas nggak berlaku '
                    .'di ruas sebelahnya.',
                    implode(', ', $pesan),
                ),
            ];
        }

        if ($resolusiBeda !== []) {
            $temuan[] = [
                'kode' => 'resolusi_titik_beda_dari_master_alat',
                'pesan' => sprintf(
                    'Resolusi yang ditulis teknisi per titik beda dari resolusi alat di master (%s cP): %s. '
                    .'Yang dipakai ngitung tetap resolusi master alat — kalau yang benar yang di kertas, '
                    .'betulin dulu data alatnya sebelum approve.',
                    $resolusiAlat, implode('; ', $resolusiBeda),
                ),
            ];
        }

        return $temuan;
    }

    /**
     * Baris [TITIK] yang paling dekat SECARA RELATIF ke satu nilai.
     *
     * Relatif, bukan mutlak — dan itu wajib di alat ini: jarak 93,88 ke 99,65
     * cuma 5,8 sementara jarak 61898 ke 59003 sudah 2895, jadi ambang mutlak
     * apa pun bakal salah di salah satu ujung.
     *
     * Nilai yang masuk ke sini nilai yang SUDAH digeser suhu, jadi dia bisa
     * jauh dari nominalnya (larutan 60000 cP bernilai 95192 cP pada 20 °C —
     * cukup dekat ke nominal titik 100000 untuk memenangkannya). Itu aman buat
     * satu-satunya pemakai method ini, [desimalSertifikatTitik]: dua titik itu
     * sama-sama dicetak 1 desimal. JANGAN dipakai buat memilih nilai acuan
     * atau CMC — untuk itu ada [nominalTitik], yang bertanya ke tabel
     * sertifikat standarnya dulu dan karena itu tidak bisa ketukar.
     *
     * @return array<string, mixed>
     */
    private function titikTerdekatRelatif(float $nilai): array
    {
        $terdekat = self::TITIK[0];
        $selisihTerkecil = null;

        foreach (self::TITIK as $t) {
            $selisih = abs($t['nilai'] - $nilai) / max($t['nilai'], 1e-9);

            if ($selisihTerkecil === null || $selisih < $selisihTerkecil) {
                $selisihTerkecil = $selisih;
                $terdekat = $t;
            }
        }

        return $terdekat;
    }

    /**
     * Nilai NOMINAL @[SUHU_ACUAN] buat satu titik.
     *
     * Dicari dua arah, dan urutannya penting: tabel sertifikat standarnya dulu
     * (itu data lab yang beneran), baru [TITIK] sebagai cadangan. Kalau
     * standarnya diganti lot baru, nilai barunya kebawa tanpa harus ngedit
     * konstanta di file ini.
     */
    private function nominalTitik(float $titikUkur, Standard $standard): ?float
    {
        $baris = $standard->barisTabelSuhu(self::SUHU_ACUAN);

        if ($baris !== null && isset($baris['nilai'])) {
            return $baris['nilai'];
        }

        // Cadangan: titik [TITIK] yang paling dekat SECARA RELATIF. Mutlak
        // nggak bisa dipakai — jarak 93,88 ke 99,65 itu 5,8, sementara jarak
        // 61898 ke 59003 itu 2895; ambang mutlak apa pun bakal salah di salah
        // satu ujung.
        $terdekat = null;
        $selisihTerkecil = null;

        foreach (self::TITIK as $t) {
            $selisih = abs($t['nilai'] - $titikUkur) / max($t['nilai'], 1e-9);

            if ($selisihTerkecil === null || $selisih < $selisihTerkecil) {
                $selisihTerkecil = $selisih;
                $terdekat = $t['nilai'];
            }
        }

        // 30 % — cukup lebar buat nampung geseran suhu terjauh yang masuk akal
        // (larutan 100 cP pada 37,78 °C = 51,1 cP itu −49 %, tapi kalibrasi
        // rutinnya di suhu ruang), dan masih jauh lebih sempit dari jarak
        // antar titik yang sepuluh kali lipat.
        return $selisihTerkecil !== null && $selisihTerkecil <= 0.3 ? $terdekat : null;
    }

    /**
     * U95 kalibrator dari tabel sertifikat (`u_persen` × nilai), buat standar
     * yang `ketidakpastian` absolutnya belum keisi.
     */
    private function uStandarDariTabel(Standard $standard, float $nominal): ?float
    {
        $baris = $standard->barisTabelSuhu(self::SUHU_ACUAN);

        if ($baris === null || ! isset($baris['u_persen'])) {
            return null;
        }

        return $baris['u_persen'] / 100.0 * $nominal;
    }

    /**
     * Rata-rata suhu larutan + standar acuan per titik, buat [peringatanSesi].
     *
     * @return array<int, array{suhu: float|null, standard: Standard|null}>
     */
    private function suhuRataRataPerTitik(CalibrationSession $sesi): array
    {
        $kumpul = [];

        foreach ($sesi->rawMeasurements as $baris) {
            $titikKe = (int) $baris->titik_ke;
            $kumpul[$titikKe]['standard'] ??= $baris->standard;

            if ($baris->suhu !== null) {
                $kumpul[$titikKe]['suhu'][] = (float) $baris->suhu;
            }
        }

        $hasil = [];

        foreach ($kumpul as $titikKe => $data) {
            $suhu = $data['suhu'] ?? [];

            $hasil[$titikKe] = [
                'suhu' => $suhu === [] ? null : array_sum($suhu) / count($suhu),
                'standard' => $data['standard'] ?? null,
            ];
        }

        return $hasil;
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
     * @return array<string, mixed>
     */
    private function bentukLengkap(): array
    {
        return [
            'kode_dokumen' => self::KODE_DOKUMEN,
            'kode_metode' => self::KODE_METODE,
            'judul' => 'Calibration Worksheet - Viscometer',
            'jumlah_pengulangan' => self::JUMLAH_PENGULANGAN,
            'larutan_standar' => array_map(static fn (array $t): float => $t['nilai'], self::TITIK),
            'satuan' => self::SATUAN,
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Kolom yang belum bisa diisi di lapangan boleh dikosongin — lembar '
                .'kerja tetap bisa dikirim. Khusus alat ini: Spindle & RPM tiap titik ikut nentuin batas '
                .'keberterimaan (MPE), jadi titik yang dua kolom itu kosong tetap dihitung U95%-nya tapi '
                .'nggak dapat vonis PASS/FAIL.',
            'bagian' => [
                [
                    'kode' => 'identitas_alat',
                    'halaman' => 1,
                    'judul' => 'General Information',
                    'field' => [
                        $this->field('tanggal_terima', 'Received Date', 'tanggal'),
                        $this->field('tanggal_kalibrasi', 'Calibration Date', 'tanggal'),
                        $this->field('equipment_id', 'Equipment', 'pilihan', sumber: 'master_alat'),
                        $this->field('equipment.nama_alat', 'Equipment Name', 'teks', sumber: 'otomatis'),
                        $this->field('alat_merk', 'Manufacturer', 'teks'),
                        $this->field('alat_model', 'Type', 'teks'),
                        $this->field('alat_serial_number', 'SN', 'teks'),
                        $this->field('spesifikasi_alat.rentang_ukur', 'Range', 'teks', satuan: self::SATUAN),
                        // Resolusi ditulis PER TITIK di kertas ("* Resolusi
                        // tuliskan pada masing-masing titik kalibrasi"), jadi
                        // kotak di kepala lembar ini cuma ringkasan. Yang
                        // dipakai ngitung `equipments.resolusi`; kalau ketiganya
                        // beda, `peringatanSesi()` yang ngasih tau.
                        $this->field('spesifikasi_alat.resolusi', 'Resolution', 'teks', satuan: self::SATUAN),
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
                    'judul' => 'OWNER',
                    'field' => [
                        $this->field('pemilik_nama', 'Customer', 'teks'),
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
                    'kode' => 'data_kalibrasi',
                    'halaman' => 1,
                    'judul' => 'CALIBRATION DATA',
                    'field' => [
                        $this->field('lokasi', 'Location of Calibration', 'pilihan', pilihan: [
                            ['nilai' => 'lab', 'label' => 'Inlab'],
                            ['nilai' => 'onsite', 'label' => 'Insitu'],
                        ]),
                        $this->field('lokasi_nama', 'Nama Tempat (Insitu)', 'teks', tampilKalau: self::TAMPIL_KALAU_INSITU),
                        $this->field('teknisi.kode', 'Technician ID', 'teks', sumber: 'otomatis'),
                        $this->field(
                            'room_id',
                            'Ruangan (Inlab)',
                            'pilihan',
                            sumber: 'master_ruangan',
                            tampilKalau: self::TAMPIL_KALAU_INLAB,
                        ),
                        // Tercetak di kertas sebagai "Methode : SIDIK-IK-CAL-0517"
                        // — teknisi melihatnya, tapi yang MEMILIH baris master
                        // metodenya admin.
                        $this->field(
                            'calibration_method_id',
                            'Methode',
                            'pilihan',
                            sumber: 'master_metode',
                        ),
                    ],
                ],
                [
                    'kode' => 'model_visco',
                    'halaman' => 1,
                    'judul' => 'Model Viscometer (menentukan TK)',
                    'catatan' => 'Pilih satu tipe visco. Nilai TK dari tabel ini masuk langsung ke '
                        .'rumus Fullscale = TK × SMC × 10000 / RPM, jadi salah pilih menggeser MPE.',
                    'field' => [
                        $this->field(
                            'spesifikasi_alat.model_visco',
                            // Kertas Rev.3 nulis 'MODEL (on body) / MODEL (on screen
                            // display)'. Di lembar cetak label sepanjang itu kepotong di
                            // tengah — kotak labelnya 43 mm, tulisan 8 pt cuma muat ~30
                            // huruf. Judul bagiannya udah nyebut TK, jadi yang perlu
                            // dibedain cuma badan vs layar.
                            'Model — badan / layar',
                            'pilihan',
                            pilihan: array_map(
                                static fn (array $m): array => [
                                    'nilai' => $m['badan'],
                                    'label' => sprintf('%s / %s (TK %s)', $m['badan'], $m['layar'], $m['tk']),
                                ],
                                self::tabelTk(),
                            ),
                        ),
                    ],
                ],
                [
                    'kode' => 'hasil',
                    'halaman' => 1,
                    'judul' => 'Data Result',
                    'field' => [
                        $this->field('suhu_awal', 'T awal', 'angka', satuan: '°C'),
                        $this->field('suhu_akhir', 'T akhir', 'angka', satuan: '°C'),
                        $this->field('kelembaban_awal', 'RH awal', 'angka', satuan: '%RH'),
                        $this->field('kelembaban_akhir', 'RH akhir', 'angka', satuan: '%RH'),
                        // Spindle, RPM, dan resolusi PER TITIK.
                        //
                        // Ditulis sebagai field bernomor (`_titik_1..3`), BUKAN
                        // lewat idiom `measurements.*` kayak `standar_dicek.*`.
                        // Alasannya bukan selera: `TataLetakLembar::isian()`
                        // membuang field yang kodenya mengandung `*` — kepala
                        // lembar cetak itu satu baris per isian, dan wildcard
                        // nggak punya baris. Dipakai `*`, ketiga kotak ini
                        // NGGAK KEGAMBAR di kertas sama sekali, dan itu persis
                        // yang mau dihindari: MPE butuh SMC & RPM per titik,
                        // dan teknisi nggak bisa nulis apa yang nggak ada
                        // kotaknya.
                        //
                        // Yang DISIMPAN tetap per baris pembacaan
                        // (`raw_measurements.spindle`/`rpm`) — lihat migrasi
                        // 2026_08_18_100000. Isian di sini jalur cadangan yang
                        // dibaca `CalibrationController` kalau HP ngirimnya
                        // lewat `spesifikasi_alat`, bukan per baris.
                        //
                        // Sengaja BUKAN sel pindai; lihat [SPINDLE_TIDAK_DIPINDAI].
                        ...$this->fieldPerTitik(),
                    ],
                    'tabel' => [
                        $this->tabelHasil('sebelum_adjustment', 'Before Adjustment'),
                        $this->tabelHasil('sesudah_adjustment', 'After Adjustment'),
                    ],
                    // Tanpa kartu: standar dipilih per titik, dan kartu HP belum
                    // punya pemilih standar per titik (sama dengan pH, 9 Okt).
                    // Blok kertas (Standard + Rpm/Resolusi/Spindle per larutan) = W2.
                ],
                [
                    'kode' => 'penutup',
                    'halaman' => 1,
                    'judul' => 'Catatan & Tanda Tangan',
                    'field' => [
                        $this->field('catatan_teknisi', 'Catatan', 'teks_panjang'),
                        $this->field('teknisi.nama', 'Calibrated by', 'teks', sumber: 'otomatis'),
                        $this->field('reviewer.nama', 'Corrected by', 'teks', sumber: 'otomatis'),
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
     * Satu tabel hasil: baris = titik standar, kolom = pembacaan cP + suhu
     * larutan °C, Repeat 1..5.
     *
     * Bentuknya DUA tabel (Before / After) berisi tiga baris — bukan ENAM blok
     * terpisah kayak cetakan Rev.3. Isinya sama persis; yang beda cuma
     * tata letak, dan yang dipakai tata letak rumah karena: (a) enam lembar
     * lain sudah begitu, jadi teknisi nggak perlu belajar bentuk ketujuh;
     * (b) tiga baris dalam satu grid muat jauh lebih longgar di A4 daripada
     * enam blok bertumpuk, dan kotak yang lebih besar itu yang bikin tulisan
     * tangan kebaca kamera; (c) jalur cetak & pindai (`ocr:rangka-geometri`,
     * `ocr:cetak-lembar`) sudah dibentuk buat pola ini, jadi nggak ada kode
     * bersama yang perlu diubah cuma buat niru tata letak.
     *
     * @return array<string, mixed>
     */
    private function tabelHasil(string $tahap, string $judul): array
    {
        return [
            'tahap' => $tahap,
            'judul' => $judul,
            'satuan' => self::SATUAN,
            'judul_nilai' => 'Standard',
            'judul_pengulangan' => 'UUT Reading',
            'baris' => array_map(
                static fn (array $t): array => [
                    // Nilai NOMINAL @25 °C. Yang kecetak di sertifikat nanti
                    // hasil interpolasi pada suhu terukur — beda peran, dan
                    // yang di lembar kerja memang nominalnya: itu yang tertulis
                    // di botol yang dipegang teknisi.
                    'titik_ukur' => $t['nilai'],
                    'label' => $t['label'],
                    'resolusi' => $t['resolusi'],
                    'desimal' => $t['desimal'],
                    'satuan' => self::SATUAN,
                ],
                self::TITIK,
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

    /**
     * Tiga isian per titik: Spindle, RPM, dan Resolusi UUT.
     *
     * Dibangkitkan dari [TITIK], bukan ditulis sembilan kali — kalau lab nambah
     * titik keempat, kotaknya ikut muncul tanpa ada yang perlu ingat.
     *
     * @return list<array<string, mixed>>
     */
    private function fieldPerTitik(): array
    {
        $pilihanSpindle = array_map(
            static fn (array $s): array => [
                'nilai' => $s['spindle'],
                'label' => sprintf('%s (SMC %s)', $s['spindle'], $s['smc']),
                'grup' => $s['grup'],
            ],
            self::tabelSmc(),
        );

        $field = [];

        foreach (self::TITIK as $i => $t) {
            $ke = $i + 1;

            $field[] = $this->field(
                "spesifikasi_alat.spindle_titik_{$ke}",
                // Tulisan kertas 0524 Rev.3 per blok: "Spindle used : No. …",
                // "Rpm used : …(rpm)", "Resolusi UUT: ( )".
                sprintf('Spindle used — %s cP', $t['label']),
                'pilihan',
                pilihan: $pilihanSpindle,
            );
            $field[] = $this->field(
                "spesifikasi_alat.rpm_titik_{$ke}",
                sprintf('Rpm used — %s cP', $t['label']),
                'angka',
                satuan: 'rpm',
            );
            $field[] = $this->field(
                "spesifikasi_alat.resolusi_titik_{$ke}",
                sprintf('Resolusi UUT — %s cP', $t['label']),
                'angka',
                satuan: self::SATUAN,
            );
        }

        return $field;
    }

    /** Master Viscometer: `PERHITUNGAN!G14` format `General` → `25,02`. */
    public function desimalSuhuEnv(): ?int
    {
        // K-50-15, pemilik 20 Okt 2026 ("ikut master semua"): sel lembar
        // SERTIFIKAT `178!T12` berformat `0.0` (25.0), bukan General.
        return 1;
    }

    /** Master Viscometer: `PERHITUNGAN!G15` format `General` → `56,5`. */
    public function desimalKelembabanEnv(): ?int
    {
        // `178!T13` berformat `0` (57). Lihat [desimalSuhuEnv].
        return 0;
    }
}
