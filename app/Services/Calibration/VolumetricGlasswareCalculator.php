<?php

namespace App\Services\Calibration;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\GumCalculator;
use App\Services\StudentTDistribution;
use InvalidArgumentException;

/**
 * Rantai inti **Volumetric Glassware** — kalibrasi gravimetri gelas ukur
 * volumetrik, metode `SIDIK-IK-CAL-0510`, Lab. Volumetrik.
 *
 * Dipakai bersama oleh DUA keluarga profil yang strategi budget-nya berbeda:
 *
 *  - **Fixed** (satu nominal): Labu Ukur, Pipet Volume, Picnometer
 *  - **Graduated** (sampai 5 titik skala): Gelas Ukur, Buret, Pipet Ukur
 *
 * Keenamnya alat terpisah di lampiran akreditasi LK-285-IDN (no. 13, 17, 18,
 * 19, 20, 21) dengan tabel CMC masing-masing — "Fixed"/"Graduated" itu sumbu
 * workbook Excel, bukan sumbu akreditasi, dan tidak pernah muncul sebagai nama
 * alat di mana pun.
 *
 * ## Dibuktikan sebelum ditulis
 *
 * Seluruh rantai di bawah diadu lebih dulu ke cache Excel kedua workbook
 * master, dan baru sesudah cocok kelas ini ditulis. Hasilnya **selisih nol**
 * untuk V20 kedua alat, kedelapan koefisien sensitivitas Fixed, dan `uc` kedua
 * alat. Test yang mengulang adu itu:
 * `tests/Unit/VolumetricGlasswareMasterTest.php`.
 *
 * ## Yang TIDAK boleh dipakai ulang dari Hydrometer
 *
 * Keduanya sekeluarga metode (gravimetri, densitas udara psikrometrik), dan
 * itu membuat pakai-ulang terasa aman padahal tidak. Yang sudah diperiksa
 * angka per angka:
 *
 * | | Hydrometer | Volumetric | Boleh dipakai ulang? |
 * |---|---|---|---|
 * | Densitas udara | `((0,34848·P) − (0,009·RH)·e^(0,061·T)) / (T+273,15) / 1000` | sama persis | **YA** |
 * | Densitas air | polinom orde-5 | bentuk Tanaka | **TIDAK** — lihat bawah |
 * | ρ anak timbangan | **8,0** g/mL | **7,95** g/mL | **TIDAK** |
 *
 * Densitas airnya **tidak setara**: selisih keduanya mencapai `5,0·10⁻⁶` pada
 * rentang 15–35 °C — persis di ambang toleransi rekonsiliasi repo. Di titik uji
 * master selisihnya `3,76·10⁻⁶` dan `4,03·10⁻⁶`, jadi sebagian suhu lolos dan
 * sebagian tidak. Memakai fungsi Hydrometer membuat vektor uji V20 yang
 * sekarang selisihnya NOL jadi meleset — dan melesetnya bergantung suhu sesi,
 * jadi bisa hijau hari ini dan merah bulan depan.
 *
 * `ρ_AT` pun beda: 8,0 di Hydrometer, 7,95 di sini. Memakai yang salah
 * menggeser SELURUH V20 tanpa satu pun error.
 *
 * Dokumen analisis yang menyertai master menulis "ρ_AT … sama seperti
 * Hydrometer" — itu keliru, dan sudah diperiksa ke `TabelStandarHydrometer`.
 */
class VolumetricGlasswareCalculator
{
    /** Saklar Studio K4: `jumlah` (bawaan, Welch-Satterthwaite penuh) atau `baris_akhir_master` (= Excel `K45`). */
    public const PARAMETER_VEFF_PENYEBUT = 'volumetrik.veff_penyebut';

    /** Saklar Studio: `master_h60` (bawaan, = `PERHITUNGAN!H60`) atau `iso_4787` (suku muai kaca pengali terpisah). */
    public const PARAMETER_RUMUS_V20 = 'volumetrik.rumus_v20';

    public const RUMUS_V20_MASTER = 'master_h60';

    public const RUMUS_V20_ISO = 'iso_4787';

    /**
     * Densitas konvensional anak timbangan standar, g/mL.
     *
     * `PERHITUNGAN!H58` kedua workbook. **7,95, BUKAN 8,0** — lihat tabel di
     * docblock kelas.
     */
    public const DENSITAS_ANAK_TIMBANGAN = 7.95;

    /** Koefisien muai kubik borosilicate 3.3 (/°C) — dipetakan dari Class A. */
    public const GAMMA_KELAS_A = 9.9e-6;

    /** Koefisien muai kubik borosilicate 5.0 (/°C) — dipetakan dari Class B. */
    public const GAMMA_KELAS_B = 15e-6;

    /**
     * ρ anak timbangan workbook **Rev.7** (`PERHITUNGAN!H58` = 8), g/mL.
     *
     * Hanya untuk profil yang memakai [parameterRev7] — Labu Ukur & Pipet
     * Volume. Konstanta bersama [DENSITAS_ANAK_TIMBANGAN] tidak digeser.
     */
    public const DENSITAS_ANAK_TIMBANGAN_REV7 = 8.0;

    /** γ kelas A workbook Rev.7 (`PERHITUNGAN!H59` = `10/1000000`), /°C. */
    public const GAMMA_KELAS_A_REV7 = 10e-6;

    /**
     * Sakelar butir D: suhu mana yang melahirkan ρ air ulangan ke-1 dan ke-2
     * pada profil Rev.7.
     *
     *  - [SUHU_DENSITAS_AIR_UKUR] — suhu terkoreksi tiap ulangan (hitung
     *    benar). Catatan audit tetap menulis V20 kalau master ditiru.
     *  - [SUHU_DENSITAS_AIR_MASTER] — meniru `PERHITUNGAN!H40`/`J40` workbook
     *    Rev.7 yang berisi ANGKA MATI 25,5 °C; hanya `L40` berumus
     *    `AVERAGE(L39:M39)`. Catatan audit menulis V20 hitung benar.
     *
     * **Keputusan pemilik 8 Okt 2026 (terakhir): `master`** — angka sertifikat
     * ikut workbook Pak Rohman 100%. Cabang `ukur` tetap dihitung di belakang
     * layar dan V20 + U-nya tercatat di jejak sesi
     * (`volumetric_rev7_suhu_densitas_air`); kalau angka CETAK V20/Correction
     * kedua cabang berbeda, validator memunculkan peringatan
     * `volumetric_suhu_25_5_menggeser_cetak` (lihat
     * `FixedVolumetricGlasswareRev7Profile::peringatanSuhuMenggeserCetak()`).
     * Pertanyaan lab volumetric no. 14.
     */
    public const SUHU_DENSITAS_AIR_REV7 = self::SUHU_DENSITAS_AIR_MASTER;

    public const SUHU_DENSITAS_AIR_UKUR = 'ukur';

    public const SUHU_DENSITAS_AIR_MASTER = 'master';

    /** `PERHITUNGAN!H40`/`J40` workbook Rev.7 — angka mati, °C. */
    public const SUHU_DENSITAS_AIR_MATI_REV7 = 25.5;

    /** Suhu acuan volume, °C. */
    public const SUHU_ACUAN = 20.0;

    public const KELUARGA_FIXED = 'fixed';

    public const KELUARGA_GRADUATED = 'graduated';

    /** Ulangan per deret per titik — tiga, di kedua workbook. */
    public const PENGULANGAN = 3;

    /**
     * Bacaan suhu air per titik workbook **Rev.7**: awal & akhir tiap ulangan,
     * `INPUT DATA!H39:M39` (X1 awal, X1 akhir, X2 awal, X2 akhir, X3 awal,
     * X3 akhir). Hanya profil yang memakai [parameterRev7] — lihat
     * [jumlahBacaanSuhuDiterima].
     */
    public const BACAAN_SUHU_AWAL_AKHIR = 6;

    /** Titik per sesi: Fixed satu nominal, Graduated sampai lima titik skala. */
    public const TITIK_MAKS = [self::KELUARGA_FIXED => 1, self::KELUARGA_GRADUATED => 5];

    /**
     * Ketidakpastian densitas air (kolom U budget), g/mL — BEDA per keluarga.
     *
     * Fixed menulis `=0,05/1000` (5·10⁻⁵), Graduated angka mati 5·10⁻⁸.
     * Pertanyaan lab no. 10; ditiru masing-masing sampai dijawab.
     */
    public const U_DENSITAS_AIR = [self::KELUARGA_FIXED => 5e-05, self::KELUARGA_GRADUATED => 5e-08];

    /** Tanda ci muai termal — pertanyaan lab no. 5. */
    public const TANDA_CI_MUAI = [self::KELUARGA_FIXED => 1, self::KELUARGA_GRADUATED => -1];

    /** `n` pembagi stdev neraca (`PERHITUNGAN_U95%!C16` kedua workbook). */
    public const N_STDEV_NERACA = 10;

    /**
     * Jumlah sel kosong yang ikut dibaca NOL oleh keterulangan Graduated master.
     *
     * `H55 = STDEV(IFERROR(H54:Q54, ""))` menyapu sepuluh sel berpasangan
     * (H..Q, tiap titik dua kolom tergabung). Sel pasangan yang kosong lolos
     * `IFERROR` sebagai 0 — lima nol yang bukan pengukuran. Dipakai HANYA
     * untuk angka pembanding di jejak audit (keputusan pemilik proyek 21 Sep,
     * pertanyaan lab no. 2), tidak pernah untuk U yang terbit.
     */
    public const NOL_HANTU_MASTER = 5;

    /**
     * Saklar GR-1 / B10-1 (keputusan pemilik 8 Des 2026). Bawaan `titik_nyata`
     * (AGENTS.md "IFERROR jangan ditiru"); `ikut_master_nol` = keterulangan
     * master `H55` dengan lima nol hantu. Berlaku untuk seluruh keluarga Graduated.
     */
    public const PARAMETER_KETERULANGAN_SEL_KOSONG = 'volumetrik_graduated.keterulangan_sel_kosong';

    public const PILIHAN_TITIK_NYATA = 'titik_nyata';

    public const PILIHAN_IKUT_MASTER_NOL = 'ikut_master_nol';

    /**
     * Parameter hitung workbook Fixed **Rev.7** (`SIDIK-IK-CAL-0510_Rev.7`) —
     * Labu Ukur LU-200/250/500 & Pipet Volume PV 0,5/2/3/4 (keputusan pemilik
     * 8 Okt 2026: workbook lab adalah acuan).
     *
     * Beda dari parameter bawaan (workbook `Fixed_Volumetric_Glassware_2026`):
     *
     * | | Bawaan | Rev.7 | Sel Rev.7 |
     * |---|---|---|---|
     * | ρ anak timbangan | 7,95 | 8 | `PERHITUNGAN!H58` |
     * | γ kelas A | 9,9·10⁻⁶ | 10·10⁻⁶ | `PERHITUNGAN!H59` |
     * | keterulangan di budget | ya (baris ke-8) | **tidak** — tujuh komponen | `PERHITUNGAN U95%!I36:I42` |
     * | ρ air ulangan 1 & 2 | suhu terkoreksi | sakelar [SUHU_DENSITAS_AIR_REV7] | `PERHITUNGAN!H40`/`J40` |
     *
     * Dipakai PROFIL lewat `VolumetricGlasswareProfile::parameterHitung()`,
     * jadi jalur simpan, `CalibrationValidator`, dan `HitungUlangSesi` —
     * ketiganya lewat `hitungPerGrup()` — memakai parameter yang sama.
     *
     * @return array{rev7: bool, rho_anak_timbangan: float, gamma_kelas: array{A: float, B: float}, keterulangan_di_budget: bool, suhu_densitas_air: string}
     */
    public static function parameterRev7(?string $suhuDensitasAir = null): array
    {
        return [
            'rev7' => true,
            'rho_anak_timbangan' => self::DENSITAS_ANAK_TIMBANGAN_REV7,
            'gamma_kelas' => ['A' => self::GAMMA_KELAS_A_REV7, 'B' => self::GAMMA_KELAS_B],
            'keterulangan_di_budget' => false,
            'suhu_densitas_air' => $suhuDensitasAir ?? self::SUHU_DENSITAS_AIR_REV7,
        ];
    }

    /**
     * Parameter bawaan — workbook `Fixed_Volumetric_Glassware_2026` dan
     * Graduated. Dipakai semua profil yang tidak menimpa `parameterHitung()`.
     *
     * @return array{rev7: bool, rho_anak_timbangan: float, gamma_kelas: array{A: float, B: float}, keterulangan_di_budget: bool, suhu_densitas_air: string}
     */
    public static function parameterBawaan(): array
    {
        return [
            'rev7' => false,
            'rho_anak_timbangan' => self::DENSITAS_ANAK_TIMBANGAN,
            'gamma_kelas' => ['A' => self::GAMMA_KELAS_A, 'B' => self::GAMMA_KELAS_B],
            'keterulangan_di_budget' => true,
            'suhu_densitas_air' => self::SUHU_DENSITAS_AIR_UKUR,
        ];
    }

    /**
     * Jumlah bacaan suhu air per titik yang diterima dengan parameter ini.
     *
     * Tiga = satu bacaan per ulangan (payload lama, semua profil). Enam =
     * awal & akhir per ulangan, `INPUT DATA!H39:M39` workbook Rev.7 — HANYA
     * untuk parameter Rev.7 (Labu Ukur & Pipet Volume). Profil lain tetap
     * tiga: workbook mereka tidak punya sel awal/akhir, jadi enam angka di sana
     * tidak punya arti yang bisa dibuktikan.
     *
     * Satu pintu untuk tiga tempat: validasi request, jalur simpan
     * (`CalibrationController::susunBlokVolumetric()`), dan [hitungSesi].
     *
     * @param  array<string, mixed>  $parameter  `parameterRev7()`/kosong (= bawaan)
     * @return list<int>
     */
    public static function jumlahBacaanSuhuDiterima(array $parameter = []): array
    {
        $p = array_replace(self::parameterBawaan(), $parameter);

        return $p['rev7'] ? [self::PENGULANGAN, self::BACAAN_SUHU_AWAL_AKHIR] : [self::PENGULANGAN];
    }

    /**
     * Densitas udara psikrometrik, g/mL.
     *
     * `PERHITUNGAN!H57`. Pembagian `/1000` DI UJUNG, bukan konstanta yang sudah
     * dibagi — urutan operasi float ikut menentukan digit terakhir yang diadu
     * test rekonsiliasi. Alasan yang sama persis sudah ditulis di
     * `HydrometerCalculator`, dan rumusnya memang identik.
     */
    public static function densitasUdara(float $suhuRuang, float $kelembaban, float $tekanan): float
    {
        return ((0.34848 * $tekanan) - (0.009 * $kelembaban) * exp(0.061 * $suhuRuang))
            / ($suhuRuang + 273.15) / 1000;
    }

    /**
     * Densitas air suling, g/mL — bentuk Tanaka (1975).
     *
     * `PERHITUNGAN!H45`, lewat sel antara `B43`/`B44`/`B45`. Ditulis dalam
     * bentuk Tanaka aslinya, BUKAN polinom orde-5 milik Hydrometer. Keduanya
     * mendekati besaran fisis yang sama tapi **tidak setara secara numerik** —
     * lihat docblock kelas.
     */
    public static function densitasAirSuling(float $t): float
    {
        $a1 = -3.983035;
        $a2 = 301.797;
        $a3 = 522528.9;
        $a4 = 69.34881;

        return 0.99997495 * (1 - ((($t + $a1) ** 2) * ($t + $a2)) / ($a3 * ($t + $a4)));
    }

    /**
     * Volume terkoreksi ke 20 °C, mL.
     *
     * Dua rumus, dipilih saklar Studio `volumetrik.rumus_v20` ([PARAMETER_RUMUS_V20]):
     *
     * `master_h60` (bawaan, `PERHITUNGAN!H60`):
     *
     * ```
     * V20 = massa · ( 1/(ρ_air − ρ_udara) · (1 − (ρ_udara/ρ_AT) · (1 − γ·(t−20))) )
     * ```
     *
     * **Struktur operatornya disalin persis, jangan diturunkan ulang dari
     * ingatan rumus ISO 4787.** Suku muai termal `γ·(t−20)` BERSARANG di dalam
     * suku daya apung — dikalikan `ρ_udara/ρ_AT` — bukan faktor pengali
     * terpisah di luar. Akibatnya suku muai kaca nyaris hilang dari hasil.
     *
     * `iso_4787`:
     *
     * ```
     * V20 = massa / (ρ_air − ρ_udara) · (1 − ρ_udara/ρ_AT) · (1 − γ·(t−20))
     * ```
     *
     * Beda keduanya ≈ `γ·(t−20)` relatif. Audit paritas 10 Des 2026 menghitung
     * 0,0111 mL pada Labu 200 mL (m = 199,028 g, t = 25,56 °C, γ = 1·10⁻⁵):
     * 199,85125 mL (master) lawan 199,84014 mL (ISO), sekitar 25 % dari U cetak
     * 0,044 mL. Catatan lama "~0,0001 mL" di sini keliru.
     *
     * @param  string  $rumus  `master_h60` | `iso_4787` (nilai lain = galat, bukan diam-diam master)
     */
    public static function v20(
        float $massa,
        float $densitasAir,
        float $densitasUdara,
        float $gamma,
        float $suhuAir,
        float $densitasAnakTimbangan = self::DENSITAS_ANAK_TIMBANGAN,
        string $rumus = self::RUMUS_V20_MASTER,
    ): float {
        $muai = 1 - ($gamma * ($suhuAir - self::SUHU_ACUAN));

        return match ($rumus) {
            self::RUMUS_V20_MASTER => $massa * (
                1 / ($densitasAir - $densitasUdara)
                * (1 - ($densitasUdara / $densitasAnakTimbangan) * $muai)
            ),
            self::RUMUS_V20_ISO => $massa / ($densitasAir - $densitasUdara)
                * (1 - ($densitasUdara / $densitasAnakTimbangan))
                * $muai,
            default => throw new InvalidArgumentException("Rumus V20 `{$rumus}` tidak dikenal."),
        };
    }

    /**
     * Delapan komponen budget ketidakpastian — `PERHITUNGAN_U95%` baris 36–43.
     *
     * Memulangkan bahan mentah untuk `GumCalculator::agregasiBudget()`, BUKAN
     * hasil agregasinya. Agregasinya sengaja diserahkan ke sana: mesin itu
     * sudah terbukti cocok dengan `TINV` Excel termasuk pemotongan `veff` ke
     * bawah, dan dia membagi dengan **jumlah** `(ui·ci)⁴/vi` — yang otomatis
     * membetulkan `Veff` workbook Fixed yang membagi dengan baris terakhir saja
     * (`K43`, bukan `K44`; lihat `docs/pertanyaan-lab-volumetric.md` no. 1).
     *
     * Masukan `u_*` adalah ketidakpastian yang tertulis di kolom **U** master
     * (sebelum dibagi pembaginya), supaya tiap angkanya bisa diadu langsung ke
     * sel yang sama di workbook.
     *
     * ## Yang beda antar keluarga — ditiru masing-masing, bukan diseragamkan
     *
     * | Masukan | Fixed | Graduated |
     * |---|---|---|
     * | `u_massa` | resolusi neraca ÷ √3 | U95 sertifikat neraca ÷ 2 |
     * | `u_rho_air` | 5·10⁻⁵ (`=0,05/1000`) | 5·10⁻⁸ (angka mati) |
     * | `u_meniskus` | tabel diameter ISO 4787 | resolusi ÷ (2√3) |
     * | `tanda_ci_muai` | +1 | −1 |
     *
     * Keempatnya pertanyaan lab (no. 5, 9, 10). Sampai dijawab, masing-masing
     * keluarga memakai caranya sendiri — memilih salah satu sebagai "yang benar"
     * berarti diam-diam menggeser angka yang sudah tercetak.
     *
     * @param  array{
     *     massa: float, rho_udara: float, rho_air: float, suhu_air: float, gamma: float,
     *     u_massa: float, u_suhu: float, u_meniskus: float, u_rho_air: float,
     *     u_keterulangan: float|null, tanda_ci_muai: int, rho_anak_timbangan?: float
     * }  $m  `u_keterulangan` null = baris ke-8 TIDAK ada — budget tujuh
     *        komponen workbook Rev.7 (`PERHITUNGAN U95%!I36:I42`)
     * @return list<array{nama: string, u_diperluas: float, pembagi: float, u: float, ci: float, vi: float}>
     */
    public static function komponenBudget(array $m): array
    {
        $r3 = $m['massa'];
        $r4 = $m['rho_udara'];
        $r5 = $m['rho_air'];
        $r6 = $m['rho_anak_timbangan'] ?? self::DENSITAS_ANAK_TIMBANGAN;
        $r7 = $m['suhu_air'];
        $r8 = $m['gamma'];

        // Nama variabel mengikuti sel catatan master (J3..J8) supaya rumus di
        // bawah bisa diadu baris per baris ke `PERHITUNGAN_U95%` kolom H.
        $faktorMuai = 1 - ($r8 * ($r7 - self::SUHU_ACUAN));
        $ciRho = $r3 * (($r6 - $r5) / ($r6 * (($r5 - $r4) ** 2))) * $faktorMuai;

        $baris = [
            ['Weight of Destillate Water', $m['u_massa'], 2.0, 18.0,
                (($r6 - $r4) / ($r6 * ($r5 - $r4))) * $faktorMuai],
            ['Density of Air', 0.1 * $r4, sqrt(3), 50.0, $ciRho],
            ['Density of Destillate Water', $m['u_rho_air'], 2.0, 60.0, -$ciRho],
            ['Density of Weight Standard', 0.1 * $r6, sqrt(3), 50.0,
                $r3 * $r4 / ($r6 ** 2 * ($r5 - $r4)) * $faktorMuai],
            ['Temperature of Destillate Water', $m['u_suhu'], 2.0, 60.0,
                (-$r3 * $r8 * ($r6 - $r4) * ($r7 - self::SUHU_ACUAN) / ($r6 * ($r5 - $r4)))],
            ['Expansion Coefficient of Material', 0.1 * $r8, sqrt(3), 40.0,
                $m['tanda_ci_muai'] * ($r3 * ($r6 - $r4)) / ($r6 * ($r5 - $r4))],
            ['Meniscus', $m['u_meniskus'], sqrt(3), 50.0, 1.0],
        ];

        if ($m['u_keterulangan'] !== null) {
            $baris[] = ['Repeated measurements', $m['u_keterulangan'], 1.0, 2.0, 1.0];
        }

        return array_map(static fn (array $b): array => [
            'nama' => $b[0],
            'u_diperluas' => $b[1],
            'pembagi' => $b[2],
            'u' => $b[1] / $b[2],
            'ci' => $b[4],
            'vi' => $b[3],
        ], $baris);
    }

    /**
     * Ketidakpastian meniskus keluarga FIXED (mL) — `PERHITUNGAN_U95%` B27–B32.
     *
     * Tebal garis 0,1 mm → Up = 0,05 mm; luas penampang `E = 3,14·ø²/4`;
     * `U = Up·E` (mm³) → ÷1000 ke mL. Diameter `ø` dari tabel ISO 4787 lewat
     * toleransi alat (`TabelStandarVolumetric::diameterMaksimum()`).
     *
     * **3,14, bukan `M_PI`** — master menulis angka itu, dan selisihnya
     * (~0,05%) cukup untuk menggeser digit yang diadu test rekonsiliasi.
     */
    public static function meniskusFixed(float $diameterMm): float
    {
        $up = 0.1 / 2;
        $luas = (3.14 * ($diameterMm ** 2)) / 4;

        return ($up * $luas) / 1000;
    }

    /**
     * Ketidakpastian meniskus keluarga GRADUATED (mL) — `PERHITUNGAN_U95%` B28.
     *
     * `resolusi / (2√3)` — dari resolusi alat, BUKAN tabel diameter seperti
     * Fixed. Budget lalu membaginya dengan √3 LAGI sebagai pembagi komponen;
     * pembagian ganda itu milik master dan ditiru.
     */
    public static function meniskusGraduated(float $resolusiMl): float
    {
        return $resolusiMl / (2 * sqrt(3));
    }

    /**
     * Koefisien muai bahan dari kelas alat.
     *
     * Master cuma memetakan DUA pilihan, walau workbook Graduated menyertakan
     * tabel 14 material (borosilicate, soda-lime, aneka plastik, aluminium,
     * stainless steel, dst). Tabel itu kapasitas yang **belum diaktifkan**:
     * rumusnya sendiri tetap `IF(Class="A", B4, IF(Class="B", B5, "cek kelas"))`
     * — dan `B4`/`B5` persis dua nilai yang di-hardcode di workbook Fixed.
     *
     * Mengaktifkan 14 material butuh keputusan lab lebih dulu: apakah "Class
     * A/B" itu kelas akurasi ISO 4787 atau representasi bahan gelas. Sampai itu
     * dijawab, kelas di luar A/B **ditolak** — tidak dipetakan diam-diam ke
     * nilai bawaan, karena γ yang meleset menggeser seluruh V20 tanpa error.
     *
     * `$peta` = `gamma_kelas` dari [parameterRev7]/[parameterBawaan]; null =
     * peta bawaan.
     *
     * @param  array{A: float, B: float}|null  $peta
     */
    public static function gammaDariKelas(?string $kelas, ?array $peta = null): ?float
    {
        $peta ??= self::parameterBawaan()['gamma_kelas'];

        return match (strtoupper(trim((string) $kelas))) {
            'A' => $peta['A'],
            'B' => $peta['B'],
            default => null,
        };
    }

    /**
     * Ketidakpastian suhu air (kolom U budget), °C — `PERHITUNGAN_U95%!H25`.
     *
     *   √[(U95 termometer / 2)² + (U95 sensor / 2)² + ((Tmax − Tmin) / 2√3)²]
     *
     * Rumus yang sama di kedua workbook; cuma rentang suhunya yang disapu
     * berbeda (Fixed: tiga ulangan satu titik; Graduated: seluruh titik).
     */
    public static function uSuhu(float $u95Termometer, float $u95Sensor, float $rentang): float
    {
        return sqrt(($u95Termometer / 2) ** 2 + ($u95Sensor / 2) ** 2 + ($rentang / (2 * sqrt(3))) ** 2);
    }

    /**
     * Hitung SATU sesi Volumetric — kedua keluarga lewat pintu yang sama.
     *
     * `$titik`: list `{titik_ke, nominal, kosong, isi, suhu}` (massa gram,
     * suhu °C BACAAN — koreksi kalibrator + sensor dipasang di sini).
     * `suhu` berisi tiga bacaan (satu per ulangan), atau — hanya parameter
     * Rev.7 — enam bacaan awal & akhir per ulangan; lihat bagian di bawah.
     *
     * `$blok`: `{kelas, toleransi_ml, resolusi_ml, neraca, suhu_awal, suhu_akhir,
     * kelembaban_awal, kelembaban_akhir, tekanan_awal, tekanan_akhir}`.
     *
     * ## Budget: Fixed per titik, Graduated SATU untuk semua titik
     *
     * Graduated master menyusun satu budget dari agregat seluruh titik (MAX
     * massa rata-rata `R38`, MAX ρ air rata-rata `R85`, rata-rata semua suhu
     * `Z49`), dan satu U itu dipakai tiap baris sertifikat. Ditiru. Akibatnya
     * satu titik yang rusak menahan SELURUH sesi Graduated: menghitung budget
     * dari titik yang tersisa berarti U yang tercetak bergantung pada titik
     * mana yang kebetulan diketik benar.
     *
     * ## Yang ditolak, bukan ditebak
     *
     * Kelas di luar A/B, neraca yang bukan milik keluarganya, kondisi
     * lingkungan tak lengkap (ρ udara lahir dari situ), toleransi yang tidak
     * ada di tabel ISO 4787 (Fixed), resolusi kosong (Graduated), deret yang
     * bukan tepat tiga angka (suhu: lihat [jumlahBacaanSuhuDiterima]), massa
     * air ≤ 0, dan Graduated dengan kurang dari dua titik — keterulangannya
     * STDEV dari simpangan baku per titik, dan STDEV satu angka tidak
     * terdefinisi (master menutupinya dengan nol hantu; pertanyaan lab no. 12).
     *
     * ## Enam bacaan suhu air — workbook Rev.7 (`PERHITUNGAN!H35:P40`)
     *
     * Urutannya X1 awal, X1 akhir, X2 awal, X2 akhir, X3 awal, X3 akhir
     * (`INPUT DATA!H39:M39`). Rantainya, sel demi sel, sama di ketujuh workbook:
     *
     *  - tiap bacaan dikoreksi SENDIRI (`H36:M38` mencari titik tabel dari
     *    bacaannya sendiri; `H39:M39` = bacaan + koreksi meter + koreksi sensor);
     *  - suhu ulangan = rata-rata awal & akhir TERKOREKSI (`L40 =
     *    AVERAGE(L39:M39)`), dan ρ air ulangan dihitung dari suhu rata-rata itu
     *    (`L45`) — bukan rata-rata dua ρ. Cabang `master` tetap menimpa ulangan
     *    1 & 2 dengan 25,5 °C (`H40`/`J40` angka mati);
     *  - tair = `N35 = AVERAGE(H39:M39)`. Dihitung sebagai rata-rata ketiga
     *    suhu ulangan — setara persis secara matematis karena tiap ulangan
     *    punya tepat dua bacaan — supaya enam bacaan kembar (awal = akhir)
     *    memberi angka yang IDENTIK bit per bit dengan payload tiga bacaan;
     *  - rentang u suhu = `O35 − P35` = MAX lima bacaan pertama (`H39:L39`,
     *    `M39` TIDAK ikut) − MIN keenamnya (`H39:M39`). Kejanggalan ditiru —
     *    keputusan pemilik 8 Okt 2026: workbook lab acuan, kejanggalan ditiru
     *    lalu diangkat jadi pertanyaan lab (volumetric no. 15) — dengan pola
     *    "gabungkan" yang sama dengan 25,5 °C: rentang & U bila `M39` ikut
     *    tercatat di jejak sesi, dan validator memberi peringatan
     *    `volumetric_o35_menggeser_u_cetak` kalau angka cetak U95-nya bergeser.
     *
     * Payload tiga bacaan menempuh jalur lama, tidak bergeser satu digit pun.
     *
     * ## Parameter per profil
     *
     * `$parameter` menimpa [parameterBawaan] — kosong = perilaku lama, persis.
     * Labu Ukur & Pipet Volume mengoper [parameterRev7]; profil lain tidak
     * mengoper apa pun dan angkanya tidak bergeser.
     *
     * @param  list<array{titik_ke: int, nominal: float, kosong: list<float>, isi: list<float>, suhu: list<float>}>  $titik
     * @param  array<string, mixed>  $blok
     * @param  array<string, mixed>  $parameter
     * @return array{boleh_terbit: bool, ditolak: list<array{titik_ke: int, alasan: string}>, praolah: array<string, mixed>, titik: list<array<string, mixed>>}
     */
    public function hitungSesi(
        string $keluarga,
        array $titik,
        array $blok,
        ?TabelStandarVolumetric $tabel = null,
        array $parameter = [],
    ): array {
        $p = array_replace(self::parameterBawaan(), $parameter);

        if (! in_array($p['suhu_densitas_air'], [self::SUHU_DENSITAS_AIR_UKUR, self::SUHU_DENSITAS_AIR_MASTER], true)) {
            throw new InvalidArgumentException(sprintf(
                'suhu_densitas_air "%s" tidak dikenal — pilih ukur atau master.',
                (string) $p['suhu_densitas_air'],
            ));
        }

        // Rev.7 cuma dibuktikan untuk workbook Fixed (satu ulangan = satu
        // pasang sel H/J/L baris 40). Graduated tidak punya sel itu.
        if ($p['rev7'] && $keluarga !== self::KELUARGA_FIXED) {
            throw new InvalidArgumentException('Parameter Rev.7 hanya berlaku untuk keluarga Fixed.');
        }

        $tabel ??= new TabelStandarVolumetric;
        $tolakSemua = static fn (string $alasan): array => [
            'boleh_terbit' => false,
            'ditolak' => array_map(static fn (array $t): array => [
                'titik_ke' => (int) $t['titik_ke'],
                'alasan' => $alasan,
            ], $titik),
            'praolah' => [],
            'titik' => [],
        ];

        if ($titik === []) {
            return ['boleh_terbit' => false, 'ditolak' => [], 'praolah' => [], 'titik' => []];
        }

        $gamma = self::gammaDariKelas($blok['kelas'] ?? null, $p['gamma_kelas']);
        $rumusV20 = app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_RUMUS_V20);
        $rhoAt = (float) $p['rho_anak_timbangan'];
        if ($gamma === null) {
            return $tolakSemua(sprintf(
                'Kelas alat "%s" bukan A atau B. Koefisien muai cuma dipetakan untuk dua kelas itu, '
                .'dan γ yang salah menggeser seluruh V20 tanpa error — pilih kelasnya dulu.',
                (string) ($blok['kelas'] ?? ''),
            ));
        }

        $neraca = is_string($blok['neraca'] ?? null) ? $tabel->neraca($keluarga, $blok['neraca']) : null;
        if ($neraca === null) {
            return $tolakSemua(sprintf(
                'Neraca "%s" bukan neraca workbook %s. Neraca ketiga beda fisik antar keluarga '
                .'(Fujitsu di Fixed, Precisa di Graduated), jadi tidak dicocokkan lintas keluarga.',
                (string) ($blok['neraca'] ?? ''),
                $keluarga === self::KELUARGA_FIXED ? 'Fixed' : 'Graduated',
            ));
        }

        $lingkungan = [];
        foreach (['suhu', 'kelembaban', 'tekanan'] as $besaran) {
            $awal = $blok["{$besaran}_awal"] ?? null;
            $akhir = $blok["{$besaran}_akhir"] ?? null;
            if (! is_numeric($awal) || ! is_numeric($akhir)) {
                return $tolakSemua(
                    'Kondisi lingkungan belum lengkap (suhu, kelembaban, dan tekanan udara — awal & akhir). '
                    .'Densitas udara dihitung dari ketiganya; tanpa itu tidak ada V20 yang bisa diterbitkan.'
                );
            }
            // Rata-rata BACAAN mentah, bukan yang terkoreksi thermohygro —
            // `PERHITUNGAN!G16/G17/G19` memakai kolom G (AVERAGE(E, F)).
            $lingkungan[$besaran] = ((float) $awal + (float) $akhir) / 2;
        }

        $rhoUdara = self::densitasUdara($lingkungan['suhu'], $lingkungan['kelembaban'], $lingkungan['tekanan']);

        if ($keluarga === self::KELUARGA_FIXED) {
            $diameter = is_numeric($blok['toleransi_ml'] ?? null)
                ? $tabel->diameterMaksimum((float) $blok['toleransi_ml'])
                : null;
            if ($diameter === null) {
                return $tolakSemua(sprintf(
                    'Toleransi %s mL tidak ada di tabel diameter ISO 4787. Master memakai pencocokan '
                    .'PERSIS (`VLOOKUP(..., 0)` → #N/A); ketidakpastian meniskus tidak bisa dihitung '
                    .'dari diameter tetangga.',
                    (string) ($blok['toleransi_ml'] ?? 'kosong'),
                ));
            }
            $uMeniskus = self::meniskusFixed($diameter);
            $uTimbang = (float) $neraca['resolusi_g'] / sqrt(3);
        } else {
            $resolusi = is_numeric($blok['resolusi_ml'] ?? null) ? (float) $blok['resolusi_ml'] : null;
            if ($resolusi === null || $resolusi <= 0) {
                return $tolakSemua(
                    'Resolusi alat (mL) belum diisi. Ketidakpastian meniskus Graduated lahir dari '
                    .'resolusi, dan komponen itu yang mendominasi budget-nya.'
                );
            }
            $diameter = null;
            $uMeniskus = self::meniskusGraduated($resolusi);
            $uTimbang = (float) $neraca['u95_g'] / 2;
        }

        $uMassa = sqrt($uTimbang ** 2 + ((float) $neraca['stdev_g'] / sqrt(self::N_STDEV_NERACA)) ** 2);

        $ditolak = [];
        $olah = [];
        $batas = self::TITIK_MAKS[$keluarga];
        $jumlahSuhuDiterima = self::jumlahBacaanSuhuDiterima($p);

        foreach ($titik as $t) {
            $ke = (int) $t['titik_ke'];

            if ($ke > $batas) {
                $ditolak[] = ['titik_ke' => $ke, 'alasan' => sprintf(
                    'Titik ke-%d melebihi batas %d titik untuk alat %s.', $ke, $batas,
                    $keluarga === self::KELUARGA_FIXED ? 'bernominal tunggal' : 'berskala',
                )];

                continue;
            }

            foreach (['kosong', 'isi', 'suhu'] as $nama) {
                $diterima = $nama === 'suhu' ? $jumlahSuhuDiterima : [self::PENGULANGAN];

                if (! in_array(count($t[$nama]), $diterima, true)) {
                    $ditolak[] = ['titik_ke' => $ke, 'alasan' => sprintf(
                        'Titik ke-%d: deret %s berisi %d angka, harus tepat %s.',
                        $ke, $nama, count($t[$nama]), count($diterima) === 1
                            ? (string) $diterima[0]
                            : implode(' atau ', $diterima).' (enam = awal & akhir tiap ulangan)',
                    )];

                    continue 2;
                }
            }

            // Enam bacaan = awal & akhir tiap ulangan (`INPUT DATA!H39:M39`),
            // hanya lolos ke sini untuk parameter Rev.7.
            $awalAkhir = count($t['suhu']) === self::BACAAN_SUHU_AWAL_AKHIR;

            $massa = [];
            $suhu = [];
            $suhuBacaan = [];
            $rhoAir = [];
            $koreksi = [];

            for ($i = 0; $i < self::PENGULANGAN; $i++) {
                $m = (float) $t['isi'][$i] - (float) $t['kosong'][$i];
                if ($m <= 0) {
                    $ditolak[] = ['titik_ke' => $ke, 'alasan' => sprintf(
                        'Titik ke-%d ulangan %d: berat berisi air (%s g) tidak lebih besar dari berat '
                        .'kosong (%s g) — kemungkinan kedua deret tertukar.',
                        $ke, $i + 1, $t['isi'][$i], $t['kosong'][$i],
                    )];

                    continue 2;
                }

                if ($awalAkhir) {
                    // Tiap bacaan dikoreksi SENDIRI — `PERHITUNGAN!H36:M38`
                    // mencari titik tabel dari bacaannya sendiri.
                    $pasangan = [];
                    foreach ([2 * $i, 2 * $i + 1] as $j) {
                        $k = $tabel->koreksiSuhu((float) $t['suhu'][$j]);
                        if ($k === null) {
                            $ditolak[] = ['titik_ke' => $ke, 'alasan' => sprintf(
                                'Titik ke-%d ulangan %d (suhu %s): %s °C tidak punya koreksi sensor di tabel standar.',
                                $ke, $i + 1, $j % 2 === 0 ? 'awal' : 'akhir', $t['suhu'][$j],
                            )];

                            continue 3;
                        }

                        $pasangan[] = $k['terkoreksi_c'];
                        $koreksi[] = $k;
                    }

                    // `L40 = AVERAGE(L39:M39)`: suhu ulangan = rata-rata awal &
                    // akhir TERKOREKSI, lalu ρ air dari suhu rata-rata itu
                    // (`L45`) — bukan rata-rata dua ρ.
                    $suhuUlangan = ($pasangan[0] + $pasangan[1]) / 2;

                    $massa[] = $m;
                    $suhu[] = $suhuUlangan;
                    array_push($suhuBacaan, ...$pasangan);
                    $rhoAir[] = self::densitasAirSuling($suhuUlangan);

                    continue;
                }

                $k = $tabel->koreksiSuhu((float) $t['suhu'][$i]);
                if ($k === null) {
                    $ditolak[] = ['titik_ke' => $ke, 'alasan' => sprintf(
                        'Titik ke-%d ulangan %d: suhu %s °C tidak punya koreksi sensor di tabel standar.',
                        $ke, $i + 1, $t['suhu'][$i],
                    )];

                    continue 2;
                }

                $massa[] = $m;
                $suhu[] = $k['terkoreksi_c'];
                $suhuBacaan[] = $k['terkoreksi_c'];
                $koreksi[] = $k;
                $rhoAir[] = self::densitasAirSuling($k['terkoreksi_c']);
            }

            // Butir D — Rev.7 `PERHITUNGAN!H40`/`J40` angka mati 25,5 °C untuk
            // ulangan 1 & 2; `L40` berumus. Kedua cara dihitung supaya yang
            // tidak dipakai tetap terbaca di jejak audit.
            $pembandingSuhu = null;
            if ($p['rev7']) {
                $rhoAirMaster = $rhoAir;
                $rhoAirMaster[0] = $rhoAirMaster[1] = self::densitasAirSuling(self::SUHU_DENSITAS_AIR_MATI_REV7);
                $pakaiMaster = $p['suhu_densitas_air'] === self::SUHU_DENSITAS_AIR_MASTER;
                $rhoAirLain = $pakaiMaster ? $rhoAir : $rhoAirMaster;
                if ($pakaiMaster) {
                    $rhoAir = $rhoAirMaster;
                }
                $pembandingSuhu = [
                    'dipakai' => $p['suhu_densitas_air'],
                    'lain' => $pakaiMaster ? self::SUHU_DENSITAS_AIR_UKUR : self::SUHU_DENSITAS_AIR_MASTER,
                    'rho_air_rata_rata_lain' => self::rata($rhoAirLain),
                ];
            }

            $v20 = [];
            foreach ($massa as $i => $m) {
                $v20[] = self::v20($m, $rhoAir[$i], $rhoUdara, $gamma, $suhu[$i], $rhoAt, $rumusV20);
            }

            $massaRata = self::rata($massa);
            // Enam bacaan: = `N35 = AVERAGE(H39:M39)` — rata-rata tiga suhu
            // ulangan yang masing-masing rata-rata DUA bacaan sama dengan
            // rata-rata keenamnya (lihat docblock metode).
            $suhuRata = self::rata($suhu);
            $rhoAirRata = self::rata($rhoAir);

            // Fixed mencetak V20 dari RATA-RATA (`PERHITUNGAN!H60`: massa N29,
            // suhu N35, ρ air N45); Graduated mencetak rata-rata V20 per
            // ulangan (`H53`). Bedanya di digit ke-16 untuk contoh master,
            // tapi itu dua rumus yang berbeda dan masing-masing ditiru.
            $v20Terbit = $keluarga === self::KELUARGA_FIXED
                ? self::v20($massaRata, $rhoAirRata, $rhoUdara, $gamma, $suhuRata, $rhoAt, $rumusV20)
                : self::rata($v20);

            if ($pembandingSuhu !== null) {
                $pembandingSuhu['v20_lain'] = self::v20(
                    $massaRata, $pembandingSuhu['rho_air_rata_rata_lain'], $rhoUdara, $gamma, $suhuRata, $rhoAt, $rumusV20,
                );
            }

            $olah[] = [
                'titik_ke' => $ke,
                'nominal' => (float) $t['nominal'],
                'massa_per_ulangan' => $massa,
                'suhu_terkoreksi_per_ulangan' => $suhu,
                // Tiga (satu per ulangan) atau enam (awal & akhir per ulangan,
                // `PERHITUNGAN!H39:M39`). Tiga bacaan: sama dengan di atas.
                'suhu_terkoreksi_per_bacaan' => $suhuBacaan,
                'koreksi_suhu' => $koreksi,
                'rho_air_per_ulangan' => $rhoAir,
                'v20_per_ulangan' => $v20,
                'massa_rata_rata' => $massaRata,
                'suhu_rata_rata' => $suhuRata,
                'rho_air_rata_rata' => $rhoAirRata,
                'v20' => $v20Terbit,
                'deviasi' => $v20Terbit - (float) $t['nominal'],
                'stdev_v20' => self::stdev($v20),
                'pembanding_suhu_densitas_air' => $pembandingSuhu,
            ];
        }

        if ($keluarga === self::KELUARGA_GRADUATED) {
            if ($ditolak !== []) {
                // Satu budget untuk semua titik — lihat docblock. Titik yang
                // sehat ikut ditahan, dengan alasan yang menyebut sebabnya.
                foreach ($olah as $o) {
                    $ditolak[] = ['titik_ke' => $o['titik_ke'], 'alasan' => sprintf(
                        'Titik ke-%d ditahan: budget alat berskala satu untuk semua titik, dan titik lain '
                        .'di sesi ini ditolak.', $o['titik_ke'],
                    )];
                }
                $olah = [];
            } elseif (count($olah) < 2) {
                foreach ($olah as $o) {
                    $ditolak[] = ['titik_ke' => $o['titik_ke'], 'alasan' => 'Alat berskala butuh minimal dua '
                        .'titik. Keterulangan budget-nya adalah STDEV dari simpangan baku per titik, dan '
                        .'STDEV satu angka tidak terdefinisi (pertanyaan lab no. 12).'];
                }
                $olah = [];
            }
        }

        $u95Suhu = $tabel->u95Suhu();
        $praolah = [
            'keluarga' => $keluarga,
            'rho_udara' => $rhoUdara,
            'suhu_ruang' => $lingkungan['suhu'],
            'kelembaban' => $lingkungan['kelembaban'],
            'tekanan' => $lingkungan['tekanan'],
            'gamma' => $gamma,
            'kelas' => strtoupper(trim((string) $blok['kelas'])),
            'neraca' => $neraca,
            'u_timbang' => $uTimbang,
            'u_massa' => $uMassa,
            'u_meniskus' => $uMeniskus,
            'diameter_mm' => $diameter,
            'u95_termometer' => $u95Suhu['termometer_c'],
            'u95_sensor' => $u95Suhu['sensor_c'],
        ];

        usort($ditolak, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        if ($olah === []) {
            return ['boleh_terbit' => false, 'ditolak' => $ditolak, 'praolah' => $praolah, 'titik' => []];
        }

        $gum = app(GumCalculator::class);
        $hasil = [];

        if ($keluarga === self::KELUARGA_FIXED) {
            foreach ($olah as $o) {
                $bacaan = $o['suhu_terkoreksi_per_bacaan'];
                $rentangDenganM39 = null;

                if (count($bacaan) === self::BACAAN_SUHU_AWAL_AKHIR) {
                    // `PERHITUNGAN U95%!H21 = O35 − P35`: `O35 = MAX(H39:L39)`
                    // berhenti di bacaan KELIMA (akhir X3, `M39`, tidak ikut),
                    // `P35 = MIN(H39:M39)` menyapu keenamnya. Ditiru; yang
                    // menyapu keenamnya tercatat di jejak (pertanyaan lab no. 15).
                    $rentang = max(array_slice($bacaan, 0, self::BACAAN_SUHU_AWAL_AKHIR - 1)) - min($bacaan);
                    $rentangDenganM39 = max($bacaan) - min($bacaan);
                } else {
                    $rentang = max($o['suhu_terkoreksi_per_ulangan']) - min($o['suhu_terkoreksi_per_ulangan']);
                }

                $uKeterulangan = $o['stdev_v20'] / sqrt(self::PENGULANGAN);
                $masukan = [
                    'massa' => $o['massa_rata_rata'],
                    'rho_udara' => $rhoUdara,
                    'rho_air' => $o['rho_air_rata_rata'],
                    'suhu_air' => $o['suhu_rata_rata'],
                    'gamma' => $gamma,
                    'u_massa' => $uMassa,
                    'u_suhu' => self::uSuhu($u95Suhu['termometer_c'], $u95Suhu['sensor_c'], $rentang),
                    'u_meniskus' => $uMeniskus,
                    'u_rho_air' => self::U_DENSITAS_AIR[$keluarga],
                    'u_keterulangan' => $p['keterulangan_di_budget'] ? $uKeterulangan : null,
                    'tanda_ci_muai' => self::TANDA_CI_MUAI[$keluarga],
                    'rho_anak_timbangan' => $rhoAt,
                ];
                $komponen = self::komponenBudget($masukan);
                $agregat = $gum->agregasiBudget($komponen);

                // Saklar `volumetrik.veff_penyebut` (B11-PC1/K4): `baris_akhir_master` meniru `K45 = I45^4/K43`
                // workbook Fixed (penyebut = baris terakhir saja); bawaan `jumlah` = Welch-Satterthwaite penuh.
                $veffMaster = $p['keterulangan_di_budget']
                    && app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_VEFF_PENYEBUT) === 'baris_akhir_master';

                if ($veffMaster) {
                    $agregat = self::agregatVeffBarisAkhirMaster($agregat, $komponen);
                }

                // Pembanding K4: master LAMA membagi Veff dengan baris TERAKHIR
                // (`K43`), bukan jumlahnya (`K44`). Di Rev.7 baris keterulangan
                // hilang dan `K43` justru baris SUM — tidak ada selisih, jadi
                // tidak ada pembanding.
                $veffBarisAkhir = null;
                if ($p['keterulangan_di_budget'] && ! $veffMaster) {
                    $akhir = $komponen[array_key_last($komponen)];
                    $sukuAkhir = (($akhir['u'] * $akhir['ci']) ** 4) / $akhir['vi'];
                    $veffBarisAkhir = $sukuAkhir > 0 ? ($agregat['ketidakpastian_gabungan'] ** 4) / $sukuAkhir : null;
                }

                $pembanding = ['veff_dibagi_baris_akhir' => $veffBarisAkhir];

                if ($p['rev7']) {
                    $lain = $o['pembanding_suhu_densitas_air'];
                    $pembanding['rev7'] = [
                        'u_keterulangan' => $uKeterulangan,
                        'u95_dengan_keterulangan' => $gum->agregasiBudget(self::komponenBudget(
                            ['u_keterulangan' => $uKeterulangan] + $masukan,
                        ))['ketidakpastian_diperluas'],
                        'suhu_densitas_air' => $lain['dipakai'],
                        'suhu_densitas_air_lain' => $lain['lain'],
                        'v20_lain' => $lain['v20_lain'],
                        'u95_lain' => $gum->agregasiBudget(self::komponenBudget(
                            ['rho_air' => $lain['rho_air_rata_rata_lain']] + $masukan,
                        ))['ketidakpastian_diperluas'],
                    ];

                    // Hanya enam bacaan: tiga bacaan tidak punya `M39` yang
                    // terlewat (tiap bacaan mewakili awal = akhir).
                    if ($rentangDenganM39 !== null) {
                        $pembanding['rev7']['rentang_suhu_o35'] = $rentang;
                        $pembanding['rev7']['rentang_suhu_dengan_m39'] = $rentangDenganM39;
                        $pembanding['rev7']['u95_rentang_dengan_m39'] = $gum->agregasiBudget(self::komponenBudget(
                            ['u_suhu' => self::uSuhu($u95Suhu['termometer_c'], $u95Suhu['sensor_c'], $rentangDenganM39)]
                            + $masukan,
                        ))['ketidakpastian_diperluas'];
                    }
                }

                $hasil[] = $o + [
                    'rentang_suhu' => $rentang,
                    'masukan_budget' => $masukan,
                    'komponen_budget' => $komponen,
                    'agregat' => $agregat,
                    'pembanding_master' => $pembanding,
                ];
            }
        } else {
            $semuaSuhu = array_merge(...array_column($olah, 'suhu_terkoreksi_per_ulangan'));
            $rentang = max($semuaSuhu) - min($semuaSuhu);
            $stdevPerTitik = array_column($olah, 'stdev_v20');

            $masukan = [
                'massa' => max(array_column($olah, 'massa_rata_rata')),
                'rho_udara' => $rhoUdara,
                'rho_air' => max(array_column($olah, 'rho_air_rata_rata')),
                'suhu_air' => self::rata($semuaSuhu),
                'gamma' => $gamma,
                'u_massa' => $uMassa,
                'u_suhu' => self::uSuhu($u95Suhu['termometer_c'], $u95Suhu['sensor_c'], $rentang),
                'u_meniskus' => $uMeniskus,
                'u_rho_air' => self::U_DENSITAS_AIR[$keluarga],
                'u_keterulangan' => self::stdev($stdevPerTitik) / sqrt(self::PENGULANGAN),
                'tanda_ci_muai' => self::TANDA_CI_MUAI[$keluarga],
                'rho_anak_timbangan' => $rhoAt,
            ];

            // Pembanding K3: keterulangan master dengan lima nol hantu.
            $h55Master = self::stdev(array_merge($stdevPerTitik, array_fill(0, self::NOL_HANTU_MASTER, 0.0)));
            $agregatMaster = $gum->agregasiBudget(self::komponenBudget(
                ['u_keterulangan' => $h55Master / sqrt(self::PENGULANGAN)] + $masukan,
            ));

            $pilihanKeterulangan = app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_KETERULANGAN_SEL_KOSONG);
            if ($pilihanKeterulangan === self::PILIHAN_IKUT_MASTER_NOL) {
                $masukan['u_keterulangan'] = $h55Master / sqrt(self::PENGULANGAN);
            }
            $komponen = self::komponenBudget($masukan);
            $agregat = $gum->agregasiBudget($komponen);

            foreach ($olah as $o) {
                $hasil[] = $o + [
                    'rentang_suhu' => $rentang,
                    'masukan_budget' => $masukan,
                    'komponen_budget' => $komponen,
                    'agregat' => $agregat,
                    'pembanding_master' => [
                        'stdev_keterulangan_nol_hantu' => $h55Master,
                        'stdev_keterulangan_benar' => self::stdev($stdevPerTitik),
                        'u95_nol_hantu' => $agregatMaster['ketidakpastian_diperluas'],
                        'jumlah_titik_budget' => count($olah),
                        'pilihan_keterulangan' => $pilihanKeterulangan,
                    ],
                ];
            }
        }

        return ['boleh_terbit' => true, 'ditolak' => $ditolak, 'praolah' => $praolah, 'titik' => $hasil];
    }

    /**
     * Veff master Fixed (K4): `I45^4 / K43` — penyebut hanya suku komponen TERAKHIR; k = TINV(0,05; floor(veff)).
     *
     * @param  array<string, mixed>  $agregat
     * @param  list<array<string, mixed>>  $komponen
     * @return array<string, mixed>
     */
    private static function agregatVeffBarisAkhirMaster(array $agregat, array $komponen): array
    {
        $akhir = $komponen[array_key_last($komponen)];
        $suku = (($akhir['u'] * $akhir['ci']) ** 4) / $akhir['vi'];

        if ($suku <= 0.0) {
            return $agregat;
        }

        $veff = min(($agregat['ketidakpastian_gabungan'] ** 4) / $suku, 999_999_999_999.0);
        $k = (new StudentTDistribution)->quantile(0.975, max(1.0, floor($veff)));

        return [
            'derajat_kebebasan_efektif' => $veff,
            'faktor_cakupan_k' => $k,
            'ketidakpastian_diperluas' => $k * $agregat['ketidakpastian_gabungan'],
        ] + $agregat;
    }

    /** @param  list<float>  $x */
    private static function rata(array $x): float
    {
        return array_sum($x) / count($x);
    }

    /**
     * Simpangan baku sampel (`STDEV` Excel, pembagi n−1). `0.0` untuk n < 2 —
     * pemanggil yang membutuhkan n ≥ 2 wajib menolak lebih dulu.
     *
     * @param  list<float>  $x
     */
    private static function stdev(array $x): float
    {
        $n = count($x);
        if ($n < 2) {
            return 0.0;
        }
        $rata = array_sum($x) / $n;

        return sqrt(array_sum(array_map(static fn (float $v): float => ($v - $rata) ** 2, $x)) / ($n - 1));
    }
}
