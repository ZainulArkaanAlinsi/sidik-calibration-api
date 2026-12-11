# Paritas aplikasi lawan Excel: batch 11 (Timer/Stopwatch, Proving Ring, Timbangan, Picnometer)

Dibuat 4 Des 2026 (cabang `test/paritas-batch11`, dari `origin/main` 4b7f8b70). Satu-satunya perubahan aplikasi:
putaran tinjauan PR #328 menerapkan penahanan B10-2 (keputusan pemilik 3 Des, #326) ke Picnometer (§7) dan memperbarui
alasan `profil_ditahan.picnometer` di `config/sertifikat.php`. Data (`database/`), env, Render, dan database produksi
tidak diubah atau dipakai. Selisih lain = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar
tes lulus. Pola dan istilah sama dengan
`docs/paritas-batch10.md`. Nomor butir batch ini `B11-<alat>-n`.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis (relatif 1e-11, mutlak 1e-12; `k` mutlak 1e-9), dibuktikan
tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel; tes mengunci KEDUA sisi, grup `menunggu-keputusan-tm`.
**MENUNGGU** = butuh keputusan orang; tes mencatat yang teramati, nilai yang dipakai = default berbasis bukti (perilaku
kode sekarang) dan bisa diubah lewat Studio.

## 1. Peta cakupan: profil konkret registri lawan tes paritas

Dibuktikan dengan grep nama kelas profil di `tests/Feature/Paritas/*.php` (registri: `CalibrationProfileRegistry`),
ditambah tiga profil yang diuji lewat kalkulator/keluarga (bukti: kepala berkas tesnya).

| Profil | Tes paritas |
|---|---|
| AnakTimbangan | ParitasAnakTimbanganTest |
| Autoclave | ParitasAutoclaveTest (lewat `AutoclaveCalculator`, kepala berkas: `Master Olah Data_Autoclave.xlsm`) |
| Bath, Furnace, Refrigerator | ParitasEnclosureTurunanTest (batch 10) |
| Inkubator, Oven | ParitasEnclosureTurunanTest, ParitasEnclosureTest |
| Buret, PipetUkur | ParitasBuretPipetUkurTest (batch 10) |
| BuretDigital | ParitasPistonVolumeGraduatedTest |
| Centrifuge, Tachometer | ParitasPutaranTest |
| Chlorine | ParitasChlorineMeterTest |
| Conductivity | ParitasConductivityTest |
| DialIndicator | ParitasDialIndicatorTest |
| Dispensett | ParitasDispensettTest |
| DoMeter | ParitasDoMeterTest |
| FlowmeterFlowrate / FlowmeterTotalizer | ParitasFlowmeterFlowrateTest / ParitasFlowmeterTotalizerTest |
| GasDetector | ParitasGasDetectorTest |
| GelasUkur | ParitasVolumetrikGraduatedTest, ParitasBuretPipetUkurTest |
| HeightGauge | ParitasHeightGaugeTest |
| Hydrometer | ParitasHydrometerTest |
| JangkaSorong | ParitasJangkaSorongTest |
| LabuUkur, PipetVolume | ParitasVolumetrikFixedTest |
| LoadCell | ParitasLoadCellTest |
| Micrometer | ParitasMicrometerTest |
| PhMeter | ParitasPhMeterTest |
| PistonPipette | ParitasPistonVolumeFixedTest |
| PressureGauge, DifferentialPressure, VacuumGauge | ParitasTekananTest (kepala berkas: keluarga Tekanan, empat master) |
| Refractometer | ParitasRefractometerTest |
| Sieve | ParitasSieveTest |
| Spectrophotometer | ParitasSpectrophotometerTest |
| Thermocouple / Thermohygro / ThermometerGlass | ParitasThermocoupleTest / ParitasThermohygroTest / ParitasThermometerGlassTest |
| Tids / Tits | ParitasTidsTest / ParitasTitsTest |
| Turbidimeter | ParitasTurbidimeterTest |
| Utm | ParitasUtmTest |
| Viscometer | ParitasViscometerTest |
| **TimerStopwatch** | **ParitasTimerStopwatchTest (baru)** |
| **ProvingRing** | **ParitasProvingRingTest (baru)** |
| **Timbangan** | **ParitasTimbanganTest (baru)** |
| **Picnometer** | **ParitasPicnometerTest (baru)** |

Sebelum batch ini empat profil terakhir tidak punya tes paritas. Semua workbook masternya ada di `Downloads`; tidak ada
blocker "workbook tidak ada". Picnometer tidak punya workbook atau sampel sendiri: dia jenis ke-4 `Type_Alat` di master
Fixed Volumetric 2026 (pola batch 10, §5).

## 2. Ringkasan

| Alat | Kasus | SAMA | SELISIH | MENUNGGU | Status terbit (`config/sertifikat.php` `profil_ditahan`) |
|---|---|---|---|---|---|
| Timer/Stopwatch | 10 | 5 | 3 (B11-T1, T2, T4) | 2 (W-3, B11-T3) + pertanyaan TM B11-T5 | tidak ditahan |
| Proving Ring | 5 | 3 | 1 (B11-PR1 = W-1/G14) | 1 (G8) + pertanyaan TM B11-PR2 | **ditahan seluruhnya, TM-4** |
| Timbangan | 15 | 12 (termasuk TB3) | 3 (B11-TB1 = M-1, TB2 = M-2, TB4) | 0 (titik rusak T6/T7 dikecualikan) | **varian kg ditahan, TM-1**; gram & substitusi terbit |
| Picnometer | 8 | 7 (termasuk PC2) | 1 (B11-PC1 = K4) | PK-3 (nilai = default) | **ditahan seluruhnya, TM-7**; < 12,5 mL juga ditahan keras B10-2 tanpa TM-7 |

Workbook (sha256 12 awal): Timer `8c768a870558` (salinan `.xlsm1` `a17dc15ad711`, sel cetak sama), Proving Ring
`c346c0193fef`, Timbangan kg `9c38b9bf339f`, gram `ce1a3936a59d`, gram revisi 29 Mei `7b288cdbede9`, substitusi
`2a591844292b`, Fixed Volumetric 2026 `ebb810974c11`.

## 3. Menjalankan dan menghasilkan ulang

```
php artisan test --filter='ParitasTimerStopwatchTest|ParitasProvingRingTest|ParitasTimbanganTest|ParitasPicnometerTest'
php artisan test --group=menunggu-keputusan-tm --filter='Paritas(TimerStopwatch|ProvingRing|Timbangan|Picnometer)Test'
py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch11.py "C:\Users\USER\Downloads" [timer proving_ring timbangan picnometer]
```

Generator membaca workbook dalam memori dengan sandi dari env `SIDIK_MASTER_SANDI` (tidak dicetak, tidak ditulis),
tidak menyimpan salinan terbuka, merekonstruksi rantai dari masukan lalu berhenti bila selisih relatif rekonstruksi
lawan nilai-cache melewati 1e-11 (k 1e-9). Hasil rekonstruksi tercatat di fixture: Timer 0, Proving Ring 1,5e-16
(k 3,4e-11), Picnometer 0 (k 2,6e-13). Fixture tanpa nama/alamat pelanggan, seri, nomor sertifikat/order, tanggal, atau
nama teknisi.

Uji kepekaan (dijalankan, tidak dikomit): menggeser `PERHITUNGAN!H60` Picnometer dan `J` titik 4 Proving Ring sebesar
1e-10 relatif membuat tes yang bersangkutan merah.

Teks master di fixture adalah EMULASI tampilan Excel (`teks_excel`) untuk SEMUA alat, bukan `Range.Text`. Penjaga angka
PR #328 menghitung ulang keempat workbook di Excel 16 (COM, read-only): nilai fixture = recalc (selisih 0), teks sama
kecuali tiga sel minus-nol Timbangan yang emulasinya salah (B11-TB3, sudah dikoreksi di generator: `teks_excel_b11`).
Pembantu bersama `teks_excel` (generator batch lain) masih mempertahankan minus pada nilai yang membulat ke nol; fixture
batch lain yang memuat `-0.0…` perlu diperiksa ulang terhadap Excel.

## 4. Timer/Stopwatch

Master `Master Olda_Timer dan Stopwatch.xlsm`. Titik panggil `WaktuCalculator::hitungTitik()` (jalur
`TimerStopwatchProfile::hitungPerGrup`) dan hook cetak profil lewat `TataLetakSertifikat::teksPecah`.

SAMA: koreksi standar, nominal, koreksi (ms), stdev maks lima titik berisi; kolom Standard/UUT/Correction pecahan
H|M|S|S(0,001) nilai dan teks (`SERTIFIKAT!E19:W23`); U95 tercetak `0.8` (lantai CMC 0,81 s menang di master `AC20` dan
di aplikasi); CMC lampiran = `AC19`; budget Set Point 1 dengan tabel versi master (drift 4 baris, uHRTB dua operator):
lima komponen, k, U, U95 sama.

- **B11-T1 SELISIH (W-1 waktu).** Tabel produksi (drift 13 sertifikat, uHRTB empat operator): uc 0,2058 lawan master
  0,1932 s, U 0,4042 lawan 0,3797 s, k 1,9640 lawan 1,9652. Arah aman; U95 tercetak tetap `0.8` karena CMC.
- **B11-T2 SELISIH.** Lima titik hantu (baris 24-28): master mencetak Correction `30` ms dari sel kosong; aplikasi
  menolak titik tanpa bacaan (aturan `IFERROR` = blokir, AGENTS.md).
- **B11-T4 SELISIH (lapis 1, tanpa dampak cetak).** `database/data/tabel-standar-waktu.json` menyimpan `stdev`
  operator dibulatkan 10 desimal (0,0385009379); master menghitung `STDEV` dari sepuluh selisih. uHRTSD beda relatif
  1,03e-9 dari `U13`. Bukti penyebab: STDEV deret `beda` di berkas yang sama = `U13` dalam 1e-11. uc diadu dengan batas
  relatif 1e-9 karena ini. Perbaikan (bila disetujui): generator tabel menulis `stdev` presisi penuh.
- **W-3 MENUNGGU.** `k` `V29` berformat General (tampilan tergantung lebar kolom); aplikasi `0.000`. Nilai diadu, teks
  tidak.
- **B11-T3 MENUNGGU.** Set Point 2..10 di lembar U95 `#REF!` (21 sel kolom AC); hanya Set Point 1 yang bisa diadu.
- **B11-T5 pertanyaan TM.** U95 tercetak `0.8` s (format `0.0`), padahal nilainya lantai CMC 0,81 s. Teks cetak
  membulatkan ke BAWAH CMC, jadi sertifikat mengklaim U lebih kecil dari kemampuan terbaik lab. Master dan aplikasi sama
  (`0.8`). Ditanyakan: cetak `0.81` (format dua desimal) atau bulatkan ke atas?

## 5. Proving Ring

Master `Master Olah Data_Gaya_Profing Ring.xlsm` (10 titik 0-500 kgf, standar Load Cell 3000 kN). Titik panggil
`ProvingRingProfile::hitungPerGrup()` dengan pita CMC dari `kemampuan-kalibrasi.json`.

SAMA: faktor ruangan `G52`; J, K, L, W, Z (= Y), faktor AA tiap titik (titik nol: faktor null = master `-`); enam
komponen budget, uc `AC18`, veff `AC19`, k `AC20`, U % `AC21`, U kN `AH21`; kolom cetak E/L/Q/V nilai dan teks; k `U39`
`2`; rata-rata faktor `L40` `0.12`. Baris nol `E22:V22` tidak dicetak di kedua sisi (`titikDicetakSertifikat`).

- **B11-PR1 SELISIH = W-1 / G14.** Master `AC22 = IF(Z3="Load Cell 5 kN"; S6; S5)` memilih pita 10-88 kN (0,22 kN) untuk
  standar 3000 kN, U95 tercetak `22.4` kgf (`P38`). Aplikasi memilih pita 0-500 kgf (2,3 kgf = 0,022563 kN) dari
  kapasitas alat, U95 tercetak `2.3`. Default lembar keputusan TM bila terpaksa memilih: A (pita master). Aplikasi BELUM
  mengikuti default itu; `app/` tidak diubah. Ini selisih cetak terbesar batch ini (~20 kgf).
- **G8 MENUNGGU.** Zero error dan misalignment dihitung, tidak dijumlahkan (kedua sisi); nilainya sama (`N15`, `N16`).
- **B11-PR2 pertanyaan TM (bagian G14).** Resolusi standar dihitung relatif ke kapasitas STANDAR:
  `N11 = ((K6/Z4)*100)/2` dengan Z4 = 3000 kN; lalu `AH21 = AC21/100*K4` dengan K4 = kapasitas alat 4,905 kN. U hitung
  0,0211 kN = 2,15 kgf (aplikasi meniru, sama). Bila resolusi dihitung relatif ke beban alat, U sekitar 6,2-6,3 kgf
  (hitungan penjaga angka). Ditanyakan bersama G14: rujukan resolusi standar ke kapasitas standar atau ke beban uji.
- **Status terbit.** Seluruh Proving Ring ditahan `profil_ditahan.proving_ring` (TM-4) di approve API, panel, dan job.
  Jangan dilepas sebelum G14 diputuskan; arah selisih PR1 tidak konservatif (U aplikasi ~10x lebih kecil).

## 6. Timbangan

Tiga master (`kg`, `gram`, `substitusi`) + revisi gram 29 Mei 2026. Masukan sesi dari
`database/data/sesi-master-timbangan.json`; jembatannya standar `C28:C37` = `total_cn` aplikasi. Titik panggil
`TimbanganCalculator::hitung()` dan `formatCetakMaster` + `jagaFormatKetidakpastian` + `teksAngkaCetak` (jalur PDF,
teks dibandingkan lewat `Angka::keTitik` seperti `TataLetakSertifikat::angka` bermode titik).

SAMA: standar dan koreksi bagian akurasi (nilai dan teks, toleransi baku tanpa pelonggaran), U95 koreksi nilai dan teks (titik rusak gram 9 / substitusi 9
dikecualikan, T6/T7), U95 penimbangan gram dan substitusi, k gram, LOP nilai dan teks ketiga varian, format sel semua
kolom.

- **B11-TB1 SELISIH = M-1 (TM-1).** kg U95 Weighing: master `ui = U` mentah (0,043-0,053 kg), aplikasi bawaan `bagi_k`
  (lebih kecil di semua 10 titik). Parameter `timbangan.sumber_ui_koreksi_kg = master` (default A) mengembalikan U95,
  teks, dan k ke angka master; penetapannya belum ada di registri.
- **B11-TB2 SELISIH = M-2.** Revisi gram 29 Mei 2026 beda di 24 sel cetak dari gram lama (12 beda teks: U95 akurasi
  0,00058 → 0,00057, LOP 0,00077 → 0,00030, U95 Weighing 0,00060 → 0,00057, k 2,0049 → 1,9794). Aplikasi mengikuti gram
  LAMA. Default A (revisi tertinggi) belum diterapkan.
- **B11-TB3 SAMA (dikoreksi).** Koreksi negatif yang membulat ke nol (kg `L29`, `L30`, gram `L33`): Excel 16 hasil
  hitung ulang menampilkan `0.00` / `0.0000` tanpa minus, sama dengan aplikasi (`Angka::id`). Versi pertama fixture
  memuat `-0.00` dari emulasi; generator kini memakai `teks_excel_b11`. `teksAngkaCetak` tidak diubah.
- **B11-TB4 SELISIH (= pertanyaan-lab-timbangan butir 3).** Substitusi memasukkan U koreksi ke budget Weighing sebagai
  `U / √3`, aplikasi `U / k`: k `Y54` 1,99656 lawan 1,99300. U95 Weighing 0,52 kg di kedua sisi (lantai CMC), teks k
  `2`.
- **Status terbit.** Varian kg ditahan `profil_ditahan.timbangan` (TM-1; arah TB1 tidak konservatif). Gram dan
  substitusi terbit (TB2 arah aplikasi lebih besar; TB4 cetak sama).

## 7. Picnometer (turunan, emulasi)

Satu-satunya master: `(NEW) Master Olah Data_Fixed Volumetric Glassware_2026.xlsm`, `INPUT DATA!E6` = 4. Sampel
workbook = Pipet Volume 1 mL; data sampel dipakai sebagai Picnometer adalah SKENARIO, bukan sesi nyata.

- Tutupan ketergantungan `E6`: hanya `INPUT DATA!Y15`, `PERHITUNGAN U95%!F33`, `B49`, `J49`, `J50`, `SERTIFIKAT!Q22`.
  V20, budget, uc, U di luar tutupan.
- SAMA: konstanta template 2026 (C13, C17, H13 0,72, H17, B29, H58 7,95, densitas air dari suhu terukur `=H39`); rantai
  N29, N35, N45, V20 `H60`, deviasi `H61`, C20, H25, B32, delapan komponen (ui·ci, vi), uc `I45`; teks V20 `N21` dan
  koreksi `S21`; CMC dan U95 skenario 25 / 37,5 / 50 / 75 / 100 / 150 mL = emulasi `J49`/`J50` dan teks `Q22`.
- **B11-PC1 SELISIH = K4.** veff master `I45^4/K43` (baris terakhir), aplikasi jumlah `K44`; k bergeser, teks k tetap
  `2`.
- **B11-PC2 SAMA (diperbaiki di app).** Kapasitas di bawah 25 / 2 = 12,5 mL (diuji 1 dan 10 mL): master `#N/A` (sel
  kosong `AB8` terpilih, dikonfirmasi hitung ulang Excel 16). Dulu aplikasi memakai pita ≤ 25 mL (0,018) dan menerbitkan
  U95. Sekarang `PicnometerProfile::indeksCmcMasterBerselKosong() = true` (pola B10-2 Buret/Gelas Ukur): semua titik
  `belum_dihitung` dengan rujukan `J49` #N/A, dan sesi lama ditahan `PenahananProfil` walaupun entri TM-7 dicabut.
  Diferensial `hitungPerGrup` sebelum/sesudah: 12,5 / 15 / 25 / 37,5 / 50 / 75 / 100 / 150 mL identik (selain
  `calculated_at`); hanya 1, 10, 12,4999 mL yang berubah menjadi ditahan.
  Dampak ke data contoh: sesi seeder `DEMO-VOL-003` (Picnometer, masukan pinjaman Pipet Volume 1 mL) dulu berkapasitas
  1 mL, yang di master `#N/A`. Seeder kini memakai kapasitas 25 mL (skenario yang dikonfirmasi hitung ulang Excel 16,
  J49 = 0,018), jadi sesi contoh tetap terhitung dan terbit (`kalibrasi:uji-profil`, `kalibrasi:sapu-sesi`).
- **PK-3 MENUNGGU.** Angka mati 25,5 °C, U95 termometer 0,058 atau 0,72, template Rev.7 atau 2026, keluarga Fixed atau
  Graduated. Default = perilaku kode sekarang (Fixed, 2026, 0,72).
- **Status terbit.** Seluruh Picnometer ditahan `profil_ditahan.picnometer` (TM-7; alasan di config diperbarui).

## 8. Batas bukti

- Skenario Picnometer: emulasi pembangun, dikonfirmasi hitung ulang Excel 16 oleh penjaga angka di 8 kapasitas.
- Timer dan Timbangan diadu lewat kalkulator (`WaktuCalculator`, `TimbanganCalculator`) + hook cetak profil, bukan
  lewat `hitungPerGrup` profil; Autoclave dan keluarga Tekanan di batch sebelumnya juga. Lapis pemilihan pita CMC
  profil (lapis tempat bug PR1 berada) tidak tertutup tes kalkulator.
- Timer: hanya Set Point 1 punya budget master; Proving Ring dan Timbangan: satu sampel per workbook.
- Suite MySQL penuh tidak dijalankan lokal; gate MySQL (CI 6 shard) tetap wajib sebelum modul disebut selesai.
- Peninjau independen (LULUS) dan penjaga angka (ADA SELISIH, ditindaklanjuti di atas) sudah dijalankan pada head
  aa5e8991; perubahan putaran perbaikan belum ditinjau ulang.

## Sapu paritas 8 Des 2026: saklar Timer, Timbangan, Picnometer

- **B11-T1 (Timer, tabel drift dan reaksi).** Saklar `timer_stopwatch.tabel_drift_reaksi`: `lengkap` (bawaan) atau `master` (drift 4 baris `K26`, uHRTB dua operator `N23`; budget Set Point 1 = Excel). Pertanyaan TM: apakah drift dan reaksi operator memakai seluruh data (bukan hanya baris berrumus)? U95 cetak sama (lantai CMC). B11-T2 (titik hantu `30` ms dari sel kosong) dan B11-T3 (`#REF!`) tidak punya nilai untuk ditiru; B11-T4 (stdev tabel 10 desimal) tanpa dampak cetak; B11-T5 (cetak `0.8` di bawah CMC 0,81) tetap pertanyaan TM.
- **B11-TB4 (Timbangan substitusi).** Saklar `timbangan.ui_koreksi_substitusi`: `bagi_k` (bawaan) atau `bagi_akar3_master` (k Weighing `Y54` 1,99656). Pertanyaan TM: koreksi diperluas dibagi `k` atau `akar 3`? Cetak sama. **B11-TB1** dan **B11-PR1** sudah saklar bawaan master sejak 4 Des. **B11-TB2** (revisi gram 29 Mei 2026) TIDAK dikerjakan: butuh varian master baru (24 sel cetak, 12 beda teks, LOP 0,00077 menjadi 0,00030 = turun) dan menurunkan angka, jadi menunggu TM.
- **B11-PC1 (Picnometer, K4).** Saklar `volumetrik.veff_penyebut`: `jumlah` (bawaan) atau `baris_akhir_master` (`I46 = I45^4/K43`; veff, k `I47`, U `I48` = Excel). Pertanyaan TM: v_eff dengan penyebut jumlah suku (Welch-Satterthwaite) disahkan? Berlaku untuk semua profil volumetrik Fixed 2026 yang budget-nya memuat baris keterulangan. **PK-3** (angka mati 25,5 C, U95 termometer, template) tetap menunggu TM; bawaan = perilaku sekarang.

## Paritas 48 profil (10 Des 2026): B11-TB2 (revisi gram 29 Mei 2026) BELUM bisa dikerjakan

Aplikasi mengikuti master gram LAMA (`ce1a3936a59d`); revisi (`7b288cdbede9`, `...gram.xlsm2.xlsm`) beda di 24 sel cetak: U95 Correction (`SERTIFIKAT!U28:U37`) dan U95 Weighing (`H49:H53`, `W49:W53`) menjadi 0,00057 PERSIS di semua titik (lama 0,000573 sampai 0,000576 dan 0,000600), LOP `M46` 0,00077 menjadi 0,00030, k `Y54` 2,0049 menjadi 1,9794. Fixture hanya menyimpan nilai cache dan alamat sel; RUMUS sel budget revisi (`PERHITUNGAN U95% - Correction!R27/R53/R79...`, `PERHITUNGAN U95%-Weighing!R20`, sel LOP) tidak ada di repo, dan nilai-nilai itu tidak bisa diturunkan dari cache (k berubah, jadi derajat bebas ikut berubah). Per aturan "rumus dibuktikan sebelum ditulis": tidak ada kode. Yang dibutuhkan: dump rumus (sheet!sel + nilai hitung ulang) workbook revisi dari mesin yang bisa membuka master (sandi lewat `SIDIK_MASTER_SANDI`; openpyxl/msoffcrypto tidak terpasang di mesin audit). Setelah ada: bila aplikasi cuma ketinggalan revisi = bug aplikasi (ikut master, tambah fixture `gram_29mei` yang sudah ada di `timbangan.json`); bila beda metode = saklar dengan bawaan master. Tes `test_b11_tb2_gram_revisi_29_mei_beda_dari_aplikasi` tetap mengunci selisihnya.

## Persis Excel termasuk sel rusak (11 Des 2026): Timer/Stopwatch

Keputusan pemilik 11 Des 2026 menggantikan "sel master rusak tidak ditiru" (10 Des). Saklar `timer_stopwatch.titik_rusak_master` (`hitung_benar` bawaan kode untuk sesi lama, `persis_master` ditetapkan pemilik, berlaku untuk sesi >= 2026-12-11).
- **B11-T2 (titik hantu).** Set point 0 dengan pembacaan nol/kosong dibaca nominal terendah 5 detik, koreksi standar +30 ms: Standard `0|0|0|30`, UUT `0`, Correction 30 ms, sama dengan `SERTIFIKAT!E24:W28` dan `PERHITUNGAN!G98:G158`. Sebelum: ditolak dengan alasan; sesudah: angka itu. Tanpa blok budget (master tidak punya) sehingga uc, v_eff, k, U tanpa angka dan jejak memuat `galat_excel` (titik_hantu).
- **B11-T3 (`#REF!`).** Set Point 2-5 membawa penanda `#REF!` pada TEPAT 21 sel `PERHITUNGAN U95%!AC31..AC94` (pengulangan, jumlah, uc, v_eff, k Set Point 3, U); k diketik 2 di Set Point 2, 4, 5. Kolom uc/v_eff/U tersimpan `null` (migrasi `2026_12_11_100000` melonggarkan NOT NULL uc dan k), penanda di `type_b_components` (`galat_excel`, komponen pengulangan `galat: #REF!`). Sebelum: budget dihitung sendiri per titik; sesudah: tanpa angka karangan. U95 tercetak titik 2-5 = U95 Set Point 1 (`SERTIFIKAT!X19 = AC20`, 0.8); `k` tercetak = baris pertama (`V29 = AC17`).
- Tes: `ParitasTimerStopwatchTest::test_b11_t2_*`, `test_b11_t3_*`, `ParitasTimerStopwatchPersisMasterTest`.
- Belum: pembulatan (B11-T5, cetak 0.8 di bawah CMC 0,81) sudah sama dengan Excel; W-3 teks `k` General tetap.

## B11-TB2 SELESAI (11 Des 2026): gram revisi 29 Mei 2026 = saklar `timbangan.revisi_gram_29mei`

Workbook: `(New) Master Olda Timbangan gram.xlsm2.xlsm` (sha256 12 awal `7b288cdbede9`), dibuka dengan `SIDIK_MASTER_SANDI` dari env, dibandingkan sel demi sel (rumus dan nilai) dengan gram lama `ce1a3936a59d`. Catatan revisi `FORM VALIDASI!E67` (NS, 29 Mei 2026) dan rumus yang berubah:

| # | Perubahan master | Sel | Aplikasi (`TimbanganCalculator`, varian gram, saklar `revisi_29mei`) |
|---|---|---|---|
| 1 | STDEV keterulangan atas deviasi bernilai nol (pembacaan - nol - nominal), tanpa `IF(ISERROR)` | `PERHITUNGAN FC!E99:E108`, `H99:H108`, `E109`, `H109` | `stdevAtasPembacaan` false; lantai Sres pada STDEV nol tanpa syarat resolusi (`E109`/`H109` tidak punya syarat itu) |
| 2 | Sr budget koreksi = STDEV keterulangan Middle (titik <= `FC!C96`) atau Maximum (`FC!F96`), bukan STDEV(m, m') titik itu; titik ke-10 memakai `ROUNDDOWN(titik,0)` | `PERHITUNGAN U95% - Correction!N8`, `N34`, ... `N242` | `SR_PITA_REVISI_29MEI` |
| 3 | Cabang `"cek"` diganti `N9` (Sres): `0 < Sr < Sres` jatuh ke Sres, vi 1000 | `Correction!J19`, `J45`, ... `J253`, `M19` | tidak lagi menolak titik |
| 4 | Pembulatan = resolusi alat / 3,4641 (dulu 0,5/1000 tetap dibagi 1,73) | `Correction!J20:K20` (`='INPUT DATA'!$E$17`, 3,4641) dan 9 blok lain | `uPembulatanTetap` null, pembagi 3,4641 |
| 5 | Difference LP terhadap Center (dulu nominal `FC!F128`) | `FC!D133:D137` | tidak ada perubahan angka: range (maks - min) invarian terhadap geseran konstan, aplikasi sudah memakai Center |
| 6 | Data standar: F1 100 g (koreksi 0,00028, U 0,000092), M2 20 kg x10 (`STANDAR_AT!E67:G92`, `Drift AT M2(20kg)!I15:I57`), tanggal kalibrasi `J60` 30 Sep 2026 | `STANDAR_AT!E41:G41`, `E67:G92` | DATA, bukan rumus: tidak disentuh (sampel gram tidak memakainya); lewat Studio |

Gerbang tanggal: `parameter-keputusan-metode.json` kunci `timbangan.revisi_gram_29mei`, bawaan kode `lama` (agar sesi lama tidak bergeser) tetapi pilihan EFEKTIF sejak 2026-12-11 = `revisi_29mei` (master), penetapan nomor 1 `berlaku_mulai` 2026-12-11 (keputusan pemilik 11 Des 2026). Sesi bertanggal sebelum itu memakai gram lama, angkanya tidak bergeser (`test_sesi_sebelum_berlaku_mulai_sama_dengan_gram_lama`).

Sebelum/sesudah titik 1 (5,000032 g): U hitung koreksi `Correction!R25` 0,000573 -> 0,0000994 g (uc 2,920e-4 -> 5,067e-5; veff 1041,5 -> 1859,1; k 1,9622 -> 1,9612); U95 cetak 0,00057 g di kedua sisi (lantai CMC `R26` menang); U hitung weighing `R21` 0,000600 -> 0,000162 g; k weighing `Y54` 2,0049 -> 1,9794; LOP `SERTIFIKAT!M46` 0,00077 -> 0,00030 g. U cetak sama, jadi sertifikat sampel hanya berubah di LOP dan k (turun).

Titik 9 sampel: master (lama dan revisi) masih memuat T6 (`Correction!B214 = 'PERHITUNGAN FC'!B76`, drift keping 20 g untuk titik 45 g); aplikasi menghitung benar (uc 5,57e-5 lawan 5,52e-5, tidak lebih kecil). Tes: `tests/Feature/Paritas/ParitasTimbanganGramRevisiTest.php`, fixture `tests/Fixtures/paritas/timbangan-gram-revisi-29mei.json` (bangkit: `docs/skrip/gen-fixture-timbangan-gram-revisi-29mei.py`, hanya sel angka). `test_b11_tb2_gram_revisi_29_mei_beda_dari_aplikasi` tetap menguji tanpa tanggal (bawaan `lama`).

Di luar tugas, dicatat: jalur gram LAMA hanya memberi lantai Sres pada STDEV nol bila resolusi > 0,001 g, padahal `FC!E109` lama tidak punya syarat itu (hanya relevan bila ke-10 pembacaan identik pada timbangan analitik); revisi menutupnya, jalur lama tidak diubah supaya sesi terbit tidak bergeser.
