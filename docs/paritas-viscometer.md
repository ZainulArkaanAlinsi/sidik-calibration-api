# Paritas aplikasi lawan Excel: Viscometer

Dibuat 1 Des 2026 (cabang `feat/paritas-viscometer-o3-2des`, dari `origin/main` e5bafe08). Tidak ada kode aplikasi (`app/`) yang diubah. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Pola dan label sama dengan `docs/paritas-batch7.md`; nomor konflik di sini `V-n`. Pertanyaan lab yang sudah ada (`docs/pertanyaan-lab-viscometer.md`) tidak diulang, hanya ditunjuk.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci perilaku sekarang, penanda `SELISIH V-n`, grup `menunggu-keputusan-tm`). **HIPOTETIS** = angka dari masukan hipotetis yang dihitung ulang (blok skenario di fixture, atau aturan master dijalankan pada tabel aplikasi); hanya membuktikan penyebab, bukan hasil adu dengan Excel. **MENUNGGU** = butuh keputusan orang.

## 1. Ringkasan

Workbook `5. Viscometer ... terbaru .xlsm` (sha256 12 awal `4042b4910097`): tiga titik berpembacaan (100, 1000, 3000 cP) dan dua blok larutan tanpa pembacaan di sampel (60000, 100000 cP). Tes: `tests/Feature/Paritas/ParitasViscometerTest.php`, 17 kasus, 7 di antaranya berada di grup `menunggu-keputusan-tm` (V-1 sampai V-7).

SAMA: konstanta seeder (CMC 100/1000/60000 cP, UTemperature, U95 larutan 1000/3000/60000/100000 cP, k larutan 2, resolusi alat); nilai standar hasil interpolasi, rata-rata UUT, STDEV, dan koreksi titik 100 dan 1000 cP; rata-rata UUT dan STDEV titik 3000 cP; 4 komponen budget (vi, ui, ci, ui x ci) pada komponen yang dasarnya sama; agregator `GumCalculator::agregasiBudget` diberi ui master (uc, v_eff, k, U di titik 100 dan 1000 cP; uc dan v_eff di 3000 cP); U cetak 100 cP (lantai CMC 0,2 menang di kedua sisi); TK, SMC, Fullscale, MPE titik 100 dan 1000 cP; semua angka cetak sampel (standar, UUT, koreksi, U95; desimal 2/1/0 = format sel); CMC 60000 cP; rata-rata, delta, dan U95 kondisi lingkungan TH-3.

SELISIH terukur: V-1, V-2, V-3, V-4, V-6, V-7. MENUNGGU: V-5.

Angka CETAK sampel yang berbeda dari Excel: hanya titik 3000 cP, yaitu Standard Value dan Correction (V-4, `2496`/`-214` di master lawan nilai tabel resmi aplikasi) dan, di blok kondisi lingkungan, suhu ruang `24.7` lawan `24.8` (V-7). U95 tercetak sama di ketiga titik walau uc berbeda (V-1, V-2: tertutup pembulatan/lantai CMC; V-3: 9,95 lawan 10,09 sama-sama `10`).

## 2. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasViscometerTest.php` (SQLite, satu proses). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan. Perangkat bersama: `tests/Concerns/MenegakkanParitas.php` dan `MenyiapkanAlatAnalitik.php` (tidak diubah).
- Fixture: `tests/Fixtures/paritas/viscometer.json`. Tiap nilai Excel membawa alamat sel (`PERHITUNGAN U95%!AC21`, `SERTIFIKAT!C23`, dst.); pesan galat tes menyebut sel itu. Blok skenario (`dengan_resolusi_aplikasi`, `dengan_u_persen_aplikasi`, `dengan_k_dua`, `dengan_tabel_resmi`) BUKAN sel Excel: nilai dihitung ulang, tiap entri berlabel `sumber`. Rekonstruksi rantai (interpolasi, komponen, uc, v_eff, k, U, lantai CMC) dari sel dasar mereproduksi cache dengan selisih relatif maksimum 6,8e-16.
- Dibangun `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-viscometer.py "<folder berisi workbook>"`. Sandi workbook hanya dari env `SIDIK_MASTER_SANDI`, dibuka di memori; tidak ditulis ke berkas mana pun. Sel array formula dikenali (`ArrayFormula.text`) dan tercatat `rumus: true`. Fixture tanpa nama/alamat pelanggan, nomor sertifikat, nomor order, atau nama teknisi (dipindai).
- Titik panggil (tanpa HTTP): `GumCalculator::hitungTitik()` (jalur preview, simpan, dan hitung ulang), `ViscometerProfile::komponenBudget()` untuk blok tanpa pembacaan, `ViscometerProfile::fullscale()`/`tkModel()`/`smcSpindle()` untuk MPE. Konstanta dibaca dari seeder produksi (`ViscometerCapabilitySeeder`, `ViscometerSeeder`), bukan diketik ulang. Alat uji tanpa kolom toleransi (seperti alat sungguhan).
- Angka cetak diuji dengan `Angka::hasil()` dan desimal `ViscometerProfile::desimalSertifikatTitik()`; format sel workbook dibaca dari fixture. Bukan render PDF penuh dan bukan render Excel asli.
- Toleransi: batas baku `MenegakkanParitas` (relatif 1e-11, lantai mutlak 1e-12; k mutlak 1e-9; U relatif 1e-9). Kolom `u_temperature` bertipe `decimal(20,8)` (MySQL membulatkan): komponen suhu dan uc memakai batas penyimpanan `MenyiapkanAlatAnalitik` (2e-7, 1e-10, 1e-9). Tidak ada toleransi yang dilebarkan untuk butir SELISIH.

## 3. Konflik

| # | Butir | Sel master | Master | Aplikasi | Status |
|---|---|---|---|---|---|
| V-1 | Resolusi blok 1000 cP | `PERHITUNGAN U95%!N36` = `INPUT DATA!E16` (diketik 1); empat blok lain `K5` = 0,1 | ui resolusi 0,2887; uc 1,2209; U 2,4418 | resolusi alat 0,1 di semua titik: ui 0,0289; uc 1,1867; U 2,3733 | SELISIH. U cetak `2.4` sama. Skenario master dengan resolusi 0,1 = aplikasi. Pertanyaan lab butir 8 |
| V-2 | Kolom ketidakpastian larutan 100 cP | `N16` = 0,13 % x 99,65 (`Tabel Pengaruh Temperature!D41`) | U95 larutan 0,1295 cP; uc 0,07734 | 0,17 % (`ViscometerSeeder`): 0,1694 cP; uc 0,09466 | SELISIH. U cetak `0.20` sama: lantai CMC 0,2 menang di kedua sisi. Skenario 0,17 % = aplikasi. Pertanyaan lab butir 10 |
| V-3 | Faktor cakupan titik 3000 cP | `AC61` = `((2,35746*1,099)+(AC60*1,9599999))/AC60` | k 1,9724; U 9,9488; `SERTIFIKAT!U38` tetap mencetak `2` | k = 2 (`faktorCakupanTetap`); U 10,0881 (1,4 % lebih besar, arah aman) | SELISIH. uc dan v_eff SAMA. U cetak `10` sama. Skenario master dengan k = 2 = aplikasi. Pertanyaan lab butir 9 |
| V-4 | Nilai acuan titik 3000 cP | `PERHITUNGAN!T33`/`T34` DIKETIK 3437 / 1398 cP | standar 2495,6776; koreksi cetak -214,12 | tabel resmi larutan (3987 / 1613): standar 2891,0219; koreksi +181,22 | SELISIH, koreksi berbalik tanda; Standard Value dan Correction tercetak beda. Skenario FORECAST dengan tabel resmi = aplikasi. Pertanyaan lab butir 7 |
| V-5 | Titik 3000 cP tanpa spindle dan RPM | `SERTIFIKAT!AD44:AD45` = `#DIV/0!`; `PERHITUNGAN U95%!AC63` (CMC) kosong | tanpa MPE, tanpa vonis, tanpa lantai CMC | toleransi null, vonis null, U = k x uc | MENUNGGU: perilaku setara; TM menentukan apakah kolom MPE dikosongkan atau titik ditolak |
| V-6 | Blok 60000 dan 100000 cP: ci suhu | `X75` = `AE28/400*B71`, `X94` = `AE47/400*B90`; `AE28`/`AE47` kosong | ci suhu = 0; komponen suhu hilang dari uc | ci = (UTemperature/400) x nominal: 53,29 dan 89,96 | SELISIH. Komponen lain (U95 larutan, resolusi, vi, ui suhu) SAMA. 100000 cP tanpa baris CMC di kedua sisi |
| V-7 | Titik koreksi thermohygro TH-3 | `PERHITUNGAN!H14`/`H15`: kolom Standard Indication terdekat ke pembacaan AKHIR | suhu: titik 29,87, koreksi -0,59, tercetak 24,66; RH: 67,94, -2,06, 55,44 | `Standard::parameterKondisi`: kolom Instrument Indication terdekat ke RATA-RATA; suhu 19,83, -0,43, 24,82; RH 47,05, -2,55, 54,95 | SELISIH. Cetak suhu `24.7` lawan `24.8`; RH `55` sama. HIPOTETIS: aturan master pada tabel aplikasi = angka master. Seeder sudah mencatat pilihan ini (`ThermohygroSeeder`) |

Catatan V-6 (hitungan tangan dari sel fixture, tidak ada tes yang mengunci U blok ini): 60000 cP U hitung master 133,87 dan aplikasi sekitar 137,5 (k = 2), keduanya di bawah CMC 140, jadi U cetak `140` di kedua sisi; 100000 cP tanpa CMC, sehingga U hitung langsung tercetak: master 452,02 lawan aplikasi sekitar 459,75. Sampel tidak punya pembacaan di dua blok ini, jadi tidak ada angka cetak yang diadu.

## 4. Belum diuji

- Vonis PASS/FAIL titik 100 dan 1000 cP: MPE diadu (SAMA), tetapi vonis tidak ada di fixture karena master tidak menghitungnya (hanya blok `MPE Check`).
- Blok 60000 dan 100000 cP lewat `hitungTitik` (sampel tanpa pembacaan); hanya komponen budget lewat `komponenBudget()`.
- Interpolasi di luar sampel (suhu larutan lain), titik 61898 cP di luar lingkup 58021 cP, dan 30000 cP: lihat `docs/pertanyaan-lab-viscometer.md` butir 3 dan 4.
- Pembacaan ke-5 titik 60000 cP rusak (butir 1): tidak ada di sampel ini.
- Render PDF penuh dan cetak kondisi lingkungan di sertifikat (hanya nilai antara dan format sel).
- Gate MySQL penuh: wajib sebelum modul disebut selesai.

## Sapu paritas 8 Des 2026: Viscometer

**V-7 (saklar `viscometer.titik_koreksi_thermohygro`, kelas b).** Pertanyaan TM: titik koreksi suhu dan RH dipilih menurut kolom instrumen terdekat ke rata-rata (`instrumen_rata2`, bawaan, suhu tercetak `24.8`) atau kolom Standard Indication terdekat ke pembacaan AKHIR seperti `PERHITUNGAN!H14/H15` (`master`, `24.7`)? Mekanisme dipakai bersama Gas Detector (B9A-4). V-4 dan V-2 adalah DATA tabel larutan (3987/1613 lawan 3437/1398 diketik; 0,17 % lawan 0,13 %) dan diubah lewat Studio, bukan saklar kode. V-3 dan V-5 belum dikerjakan (lihat bawah).

**V-1 (saklar `viscometer.resolusi_blok_1000`, kelas b).** Pertanyaan TM: blok 1000 cP memakai resolusi alat 0,1 cP (`resolusi_alat`, bawaan) atau 1 cP yang diketik di `INPUT DATA!E16` seperti `PERHITUNGAN U95%!N36` (`diketik_1`)? Pilihan master menaikkan U blok itu (2,3733 menjadi 2,4418; tercetak tetap `2.4`). Tes: `test_saklar_v1_*`.

**V-6 (saklar `viscometer.ci_suhu_blok_tinggi`, kelas b).** Pertanyaan TM: ci suhu blok 60000 dan 100000 cP = (UTemperature/400) x nominal (`nominal`, bawaan) atau 0 seperti master, yang merujuk sel kosong `AE28`/`AE47` (`nol_master`)? Pilihan master MENURUNKAN U hitung dan perlu jawaban TM sebelum dipilih. Tes: `test_saklar_v6_*`.

**V-3 (belum).** k 1,9724 master (pendekatan t per titik 3000 cP) butuh kait k per titik di `GumCalculator::agregasiBudget` (kode bersama); tercetak `2` di kedua sisi dan pilihan master menurunkan U 1,4 %. **V-5**: tidak ada selisih angka (perilaku setara); tetap menunggu TM.
## 5. Saklar V-3 (9 Des 2026)

`viscometer.k_pendekatan_t`: `tetap_2` (BAWAAN, perilaku produksi) | `pendekatan_t_master` (k = ((2,35746 x 1,099) + (v_eff x 1,9599999)) / v_eff di blok 3000, 60000, 100000 cP; blok 100 dan 1000 cP tetap 2). Hook opsional `CalibrationProfile::konstantaPendekatanTFaktorCakupan()` (null di semua alat kecuali Viscometer) dan parameter ketiga `GumCalculator::agregasiBudget`. Tes: `test_saklar_v3_*`, `test_hook_pendekatan_t_*`. Pilihan master MENURUNKAN U (3000 cP 9,9488 lawan 10,0881; blok 100000 cP tanpa CMC mencetak U hitung): pertanyaan TM tetap butir 9. Blok 60000 dan 100000 cP baru diuji pada hook, belum pada rantai penuh (sampel tanpa pembacaan).

## Paritas 48 profil (10 Des 2026): V-2 dan V-4 TIDAK diubah di repo; baris untuk Studio

Tabel larutan standar viscometer adalah DATA (`standards.koefisien_suhu` = `{tabel: [...]}` per larutan, diisi `database/seeders/ViscometerSeeder.php`, diubah lewat Studio), dan angka bawaan seeder = sertifikat Paragon larutan itu. Nilai master `PERHITUNGAN!T33/T34` = 3437 / 1398 cP adalah ANGKA KETIKAN yang menimpa rumus ke `Tabel Pengaruh Temperature` (3987 / 1613) di workbook yang sama (`INPUT DATA!K34` dan budget U95 titik itu memakai 3987), jadi menyamakan seeder berarti memalsukan nilai sertifikat larutan dan memutus U95 budget dari nilai acuannya. Tidak ada penulisan ke DB produksi. Bila TM menetapkan ikut master, ubah lewat Studio (baris tabel suhu larutan `Viscosity Standard Solution 3000 cP`, S/N 2241502068): `suhu 25.0 nilai 3987 -> 3437`; `suhu 37.78 nilai 1613 -> 1398`; efek: Standard Value titik 3000 cP 2891,02 -> 2495,68 cP, koreksi +181,22 -> -214,12 (tercetak `2496` / `-214`). Untuk V-2: larutan 100 cP (S/N 1241202088) kolom `u_persen` pada suhu 25 C 0,17 -> 0,13 (U95 larutan 0,1694 -> 0,1295 cP, tertutup lantai CMC 0,2). Catatan: sertifikat CAL/2026/08/0047 hanya bisa direproduksi dengan 0,17 %.

## Baris untuk Studio, dibuktikan (11 Des 2026): V-4 dan V-2

Aturan pemilik 11 Des 2026: perhitungan harus sama persis dengan master. Tabel larutan ada di DATA, bukan di kode: `ViscometerSeeder` (nilai sertifikat Paragon larutan, hanya dipakai saat seed awal) dan baris `standards.koefisien_suhu` produksi. Tidak ada penulisan ke DB produksi dan seeder TIDAK diubah (alasan: baris itu nilai sertifikat larutan dan sertifikat terbit `CAL/2026/08/0047` hanya bisa dihitung ulang dengan 0,17 %; menaruh angka ketikan master di seeder tidak menyentuh produksi tetapi memutus tes paritas V-2/V-4 yang mengunci selisihnya). Jalur terbaik: Studio (Super Admin, audit dan alasan tercatat), baris berikut:

| Larutan | Baris Studio | Sekarang | Master | Sel master |
|---|---|---|---|---|
| 3000 cP, S/N 2241502068 | suhu 25,0 `nilai` | 3987 | 3437 | `PERHITUNGAN!T33` (diketik; `T32` = 5082 formula) |
| 3000 cP, S/N 2241502068 | suhu 37,78 `nilai` | 1613 | 1398 | `PERHITUNGAN!T34` (diketik) |
| 100 cP, S/N 1241202088 | `ketidakpastian` (U95 absolut, = `u_persen` 25 C x 99,65) | 0,169405 (0,17 %) | 0,129545 (0,13 %) | `PERHITUNGAN U95%!N16` (`Tabel Pengaruh Temperature!D41`) |

Efek, titik 3000 cP: Standard Value `K35` 2891,02 -> 2495,68 cP (cetak 2496), koreksi `SERTIFIKAT!O25` +181,22 -> -214,12 (cetak -214). Titik 100 cP: uc 0,09466 -> 0,07734, U hitung 0,1893 -> 0,1547, U cetak tetap 0,2 (lantai CMC). Peringatan, perlu keputusan pemilik sebelum diterapkan: T33/T34 adalah angka ketikan yang menimpa formula (T32 dan semua blok lain memakai tabel resmi; `INPUT DATA!K34` dan budget U95 titik itu tetap 3987), dan kolom 0,13 % master 20 Agu 2026 berarah terbalik terhadap master lama dan empat larutan lain (lihat komentar `ViscometerSeeder`). Menerapkannya mengubah nilai acuan sertifikat larutan fisik. Tes `test_baris_studio_v4_dan_v2_membuat_aplikasi_sama_dengan_master` menerapkan baris-baris ini pada larutan seeder (di memori) dan membuktikan aplikasi = master (K35, O25, AC21).
