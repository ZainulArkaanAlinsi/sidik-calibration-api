# Paritas aplikasi lawan Excel: batch 11 (Timer/Stopwatch, Proving Ring, Timbangan, Picnometer)

Dibuat 4 Des 2026 (cabang `test/paritas-batch11`, dari `origin/main` 4b7f8b70). Tidak ada kode aplikasi (`app/`), data
(`database/`), env, Render, atau database produksi yang diubah atau dipakai. Dokumen ini hanya melaporkan; selisih =
KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Pola dan istilah sama dengan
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

| Alat | Kasus | SAMA | SELISIH | MENUNGGU |
|---|---|---|---|---|
| Timer/Stopwatch | 10 (207 pernyataan) | 5 | 3 (B11-T1, T2, T4) | 2 (W-3, B11-T3) |
| Proving Ring | 5 (285) | 3 | 1 (B11-PR1 = W-1/G14) | 1 (G8) |
| Timbangan | 15 (459) | 11 | 4 (B11-TB1 = M-1, TB2 = M-2, TB3, TB4) | 0 (titik rusak T6/T7 dikecualikan di kasus SAMA) |
| Picnometer | 7 (140) | 5 | 2 (B11-PC1 = K4, PC2) | PK-3 (dicatat di kepala tes, nilai = default) |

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

## 6. Timbangan

Tiga master (`kg`, `gram`, `substitusi`) + revisi gram 29 Mei 2026. Masukan sesi dari
`database/data/sesi-master-timbangan.json`; jembatannya standar `C28:C37` = `total_cn` aplikasi. Titik panggil
`TimbanganCalculator::hitung()` dan `formatCetakMaster` + `jagaFormatKetidakpastian` + `teksAngkaCetak` (jalur PDF,
teks dibandingkan lewat `Angka::keTitik` seperti `TataLetakSertifikat::angka` bermode titik).

SAMA: standar dan koreksi bagian akurasi (nilai), U95 koreksi nilai dan teks (titik rusak gram 9 / substitusi 9
dikecualikan, T6/T7), U95 penimbangan gram dan substitusi, k gram, LOP nilai dan teks ketiga varian, format sel semua
kolom.

- **B11-TB1 SELISIH = M-1 (TM-1).** kg U95 Weighing: master `ui = U` mentah (0,043-0,053 kg), aplikasi bawaan `bagi_k`
  (lebih kecil di semua 10 titik). Parameter `timbangan.sumber_ui_koreksi_kg = master` (default A) mengembalikan U95,
  teks, dan k ke angka master; penetapannya belum ada di registri.
- **B11-TB2 SELISIH = M-2.** Revisi gram 29 Mei 2026 beda di 24 sel cetak dari gram lama (12 beda teks: U95 akurasi
  0,00058 → 0,00057, LOP 0,00077 → 0,00030, U95 Weighing 0,00060 → 0,00057, k 2,0049 → 1,9794). Aplikasi mengikuti gram
  LAMA. Default A (revisi tertinggi) belum diterapkan.
- **B11-TB3 SELISIH tampilan.** `teksAngkaCetak` memakai `Angka::id` yang membuang minus pada nilai negatif yang
  membulat ke nol; master mencetak `-0.00` / `-0.0000`. Tiga sel: kg `L29`, `L30`, gram `L33`. Profil lain memakai
  `Angka::hasil` yang mempertahankan minus (bukti kertas Turbidimeter, docblock `Angka`).
- **B11-TB4 SELISIH (= pertanyaan-lab-timbangan butir 3).** Substitusi memasukkan U koreksi ke budget Weighing sebagai
  `U / √3`, aplikasi `U / k`: k `Y54` 1,99656 lawan 1,99300. U95 Weighing 0,52 kg di kedua sisi (lantai CMC), teks k
  `2`.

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
- **B11-PC2 SELISIH.** Kapasitas 1 dan 10 mL (di bawah `Index_picno`): master `#N/A` (sel kosong terpilih, pola B10-2);
  aplikasi memakai pita lampiran terdekat (≤ 25 mL, 0,018 mL) dan menerbitkan U95.
- **PK-3 MENUNGGU.** Angka mati 25,5 °C, U95 termometer 0,058 atau 0,72, template Rev.7 atau 2026, keluarga Fixed atau
  Graduated. Default = perilaku kode sekarang (Fixed, 2026, 0,72).

## 8. Batas bukti

- Skenario Picnometer = emulasi rumus atas nilai-cache, belum dikonfirmasi hitung ulang Excel.
- Timer: hanya Set Point 1 punya budget master; Proving Ring dan Timbangan: satu sampel per workbook.
- Suite MySQL penuh tidak dijalankan lokal; gate MySQL (CI 6 shard) tetap wajib sebelum modul disebut selesai.
- Peninjau independen dan penjaga angka belum dijalankan untuk batch ini.
