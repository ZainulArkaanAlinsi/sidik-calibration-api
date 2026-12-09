# Paritas aplikasi lawan Excel: batch 9A (Autoclave, Gas Detector, Dispensett)

Dibuat 3 Des 2026 (cabang `feat/paritas-batch9a`, dari `origin/main` 70fa8ae3). Tidak ada kode aplikasi (`app/`) yang diubah dan tidak ada rumus produksi, env, Render, atau database produksi yang disentuh. Yang masuk hanya tes, fixture, generator fixture, dan dokumen ini. Dokumen ini melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda antara aplikasi dan Excel yang terbukti dari sel atau teks rumus Excel (konflik bernomor `B9A-n`; tes mengunci perilaku aplikasi sekarang dan berada di grup `menunggu-keputusan-tm`). Bila sampel yang tersimpan tidak menghasilkan angka cetak yang berbeda, bagian rincian menulis "tidak terukur pada sampel" atau "belum terbukti"; selisih angka itu baru nyata pada masukan lain (mis. B9A-6, B9A-8, B9A-9). **MENUNGGU** = butuh keputusan TM atau data yang belum ada (cacat master laten, sel bergantung tanggal, sampel yang tidak tersimpan); tes mengunci fakta yang bisa dibuktikan dan grupnya sama.

Hitungan di tabel adalah jumlah KASUS TES per label (satu `test_*`, atau satu data set bila memakai data provider), bukan jumlah sel; jumlah sel yang diadu ada di kolom "Pernyataan". Tes yang tidak berlabel SELISIH atau MENUNGGU dihitung SAMA, termasuk penjaga struktur (mis. "sel bergantung tanggal tidak dipakai sebagai acuan") dan penjaga batas bukti.

## 1. Ringkasan

| Alat | Hasil | Kasus tes / pernyataan | SAMA | SELISIH | MENUNGGU |
|---|---|---|---|---|---|
| Autoclave (set point 121 C, tiga disk, indikator, tekanan 1,12 bar, thermohygro TH-6) | tabel acuan, kestabilan, variasi, indikator, disk 2 dan 3, budget suhu 6 komponen (uc, v_eff, k, U), lima komponen pertama tekanan, kondisi lingkungan, angka cetak lain SAMA; 3 konflik (B9A-1 pemetaan titik waktu disk, B9A-2 komponen ekstrapolasi tekanan, B9A-3 rentang thermohygro master) | 12 / 1502 | 9 | 2 tes (B9A-1, B9A-2) | 1 tes (B9A-3) |
| Gas Detector (CO, H2S, CH4, O2; standar botol gas; thermobarometer Lutron) | konstanta, profil gas, tabel thermobarometer, rata-rata, STDEV, koreksi, lima komponen budget, uc, v_eff, k, U, CMC, teks cetak per gas, k tercetak, delta dan U95 kondisi lingkungan SAMA; 4 konflik (B9A-4 titik koreksi thermohygro, B9A-5 format %RH, B9A-6 sumber resolusi, B9A-7 tanggal botol) | 14 / 693 | 10 | 3 tes (B9A-4, B9A-5, B9A-6) | 1 tes (B9A-7) |
| Dispensett (jenis `E5 = 2` di master Piston Volume Fixed dan Graduated) | pemilih jenis, tabel MPE (identik di kedua master), MPE pada nominal persis, nominal tabel, sub-jenis lain tanpa MPE, pemilih kolom MPE, pita CMC pada kapasitas bulat SAMA; 4 konflik (B9A-8 MPE nominal terdekat, B9A-9 celah pita CMC, B9A-10 `#N/A` blok MPE titik 2 dan 3, B9A-11 tidak ada sampel) | 25 / 339 | 12 | 10 kasus (B9A-8 lima, B9A-9 lima) | 3 kasus (B9A-10 satu, B9A-11 dua) |

Total: 51 kasus tes, 2534 pernyataan, 11 konflik bernomor (B9A-1 sampai B9A-11).

Angka CETAK:

- **Autoclave:** U95 suhu cetak 0,44 C (U hitung 0,4419439 lebih besar dari CMC 0,34) dan U95 tekanan 0,059 bar (CMC menang atas U 0,009237) sama dengan master. Yang BERBEDA di sertifikat (B9A-1): baris disk 1 dan 2 serta Keseragaman. Terukur: F26 master 121.39 lawan aplikasi 121.40; K26 121.47 lawan 121.46; F27 0.39 lawan 0.40; K27 0.47 lawan 0.46; Keseragaman 0.47 lawan 0.46 (nilai 0,466 lawan 0,464). Perilaku aplikasi (0,464) adalah keputusan pemilik yang tercatat di docblock `AutoclaveCalculator` dan dikunci `AutoclaveCalculatorTest`; batch ini hanya mengukur bedanya terhadap cache master.
- **Gas Detector:** uc, v_eff, k, U, dan teks cetak tiap gas sama dengan Excel pada sampel. Yang BERBEDA di sertifikat (B9A-4, B9A-5): kondisi lingkungan. Suhu master 22.95 lawan aplikasi 23.85; %RH master 53.7 lawan aplikasi 53.0 (B9A-4, karena titik koreksi thermohygro dipilih berbeda), dan %RH tercetak "53.7" di master lawan bulat di aplikasi (B9A-5; diadu pada nilai master supaya hanya format yang dibandingkan: "54").
- **Dispensett:** TIDAK ADA angka cetak yang terbukti. Kedua master tidak menyimpan sampel Dispensett (B9A-11), jadi rantai hitung, U95, dan vonis Dispensett tidak bisa diadu. Yang terbukti hanya tabel MPE, pita CMC pada kapasitas bulat, dan pemilih jenis.

Batas: satu sesi contoh per alat (Dispensett: nol sesi). Tiap bagian rincian di bawah menyebut apa yang TIDAK dibuktikan oleh satu sesi itu.

## 2. Cara membaca, menjalankan, dan menghasilkan ulang

- Tes: `tests/Feature/Paritas/ParitasAutoclaveTest.php`, `ParitasGasDetectorTest.php`, `ParitasDispensettTest.php`. Ketiganya memakai trait `tests/Concerns/MenegakkanParitas.php` dan (Gas Detector) `MenyiapkanAlatAnalitik`; kedua trait tidak diubah. Perangkat bantu per alat tinggal di kelas tesnya.
- Jalankan satu berkas: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasDispensettTest.php` (SQLite; `php artisan test` menggantung di mesin kerja). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan, dan gate itu tetap wajib sebelum modul disebut selesai. Hanya tes paritas yang dijalankan (lihat hasil di §8).
- Fixture: `tests/Fixtures/paritas/autoclave.json`, `gas-detector.json`, `dispensett.json`. Tiap nilai Excel membawa alamat sel (`SHEET!SEL`); pesan galat tes menyebut sel itu (contoh: `Paritas CO: uc: Excel PERHITUNGAN U95%!AB15 = 2.56604209817873, aplikasi = 2.56347861955917, selisih 2.563e-3 (batas 2.566e-10)`).
- Workbook (`Downloads\EXEL CALIBRATION SIDIK\`, dibuka dengan sandi dari pemilik, hanya di memori lewat env `SIDIK_MASTER_SANDI`; sandi tidak ada di berkas mana pun): `Master Olah Data_Autoclave.xlsm` (sha256 12 awal `a638317fd0a1`), `Gas Detector Uli Skin (std Rigaz).xlsm` (`925639dcb8cc`), `Master Olah Data_Fixed Piston Volume.xlsm` (`228991d12034`) dan `Master Olah Data_Graduated Piston Volume.xlsm` (`8cc500b5a01d`). Dispensett tidak punya workbook sendiri: jenisnya satu cabang (`INPUT DATA!E5 = 2`) di dua master Piston Volume.
- Generator menghitung ulang rantai dari sel hulu sebelum menulis dan berhenti bila selisihnya melebihi 1e-11 (1e-9 untuk `k` dan `U`): selisih relatif maksimum terhadap cache Autoclave 1,2e-16 (119 pembandingan; `k` dan `U` 1,4e-14), Gas Detector 1,9e-16 (215 pembandingan; `k` dan `U` 3,0e-12). Dispensett tidak punya rantai yang direkonstruksi (tak ada sampel); fixture-nya menyalin tabel, pita, dan teks rumus sel.
- Titik panggil (tanpa HTTP): Autoclave lewat `AutoclaveProfile` dan `AutoclaveCalculator`; Gas Detector lewat `GasDetectorProfile` dengan `Carbon::setTestNow('2026-12-03 12:00:00')` (tanggal standar bergantung hari); Dispensett lewat `DispensettProfile` dan `TabelStandarPistonVolume::mpe()` / `::cmc()`. Tes memakai `RefreshDatabase` karena `SumberAcuan::isi` bisa membaca database.
- Angka cetak diadu lewat format kolom profil dan pemformat produksi (`Angka::id`), bukan render PDF penuh dan bukan render Excel asli (teks Excel di fixture = nilai sel dengan format sel).

### Regenerasi fixture

```
py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch9a.py "C:\Users\<user>\Downloads" [autoclave] [gas_detector] [dispensett]
```

Tanpa nama alat, ketiganya dibangun. Sandi dibaca dari `SIDIK_MASTER_SANDI`; skrip berhenti bila env kosong. Jangan menyunting fixture dengan tangan. Fixture hanya memuat sel angka dan sel teks teknis (satuan, label dropdown, teks rumus); tidak ada nama atau alamat pelanggan, nomor sertifikat, nomor order, nomor seri, atau nama teknisi.

### Toleransi dan asalnya (bukan dipilih agar lulus)

Semua dari `tests/Concerns/MenegakkanParitas.php` (alasan tiap angka ditulis di kepala berkas itu, tidak diubah di batch ini): batas = `max(1e-12 mutlak, 1e-11 x |acuan|)`; `k` hasil kuantil mutlak 1e-9 (Excel `TINV` lawan `StudentTDistribution::quantile` adalah dua algoritma iteratif berbeda); `U` mengikuti `k`. Selisih yang lebih kecil dari batas itu tidak terdeteksi: lulus berarti "sama sampai sekitar 12 desimal", bukan "sama bit demi bit".

Pemeriksaan kepekaan (3 Des 2026, fixture dimutasi lalu DIPULIHKAN; `git status` bersih sesudahnya): Autoclave, `uc` suhu x1,001 dan `v_eff` tekanan x0,5 membuat 2 tes merah (`test_budget_suhu_enam_komponen_dan_agregat_sama_excel`, `test_b9a_2_komponen_ekstrapolasi_tekanan_hanya_di_aplikasi`); Gas Detector, `uc` CO x1,001 dan `U` CO x0,999 membuat 1 tes merah (`test_uc_veff_k_u_dan_cmc_cocok_excel`, pesan menyebut `PERHITUNGAN U95%!AB15`); Dispensett, mutasi tabel MPE dan pita CMC membuat 5 tes merah. Jadi tes memang memeriksa nilai fixture, bukan lulus kosong.

## 3. Autoclave, rincian per butir

Sesi contoh: set point 121 C, tiga disk dengan lima titik waktu, indikator, tekanan set point 1,12 bar, ruang TH-6. Master: `Master Olah Data_Autoclave.xlsm`, sheet `INPUT DATA`, `PERHITUNGAN FC`, `PERHITUNGAN U95%`, `SERTIFIKAT`, `DATABASE`.

| # | Butir | Sel Excel | Status | Bukti dan catatan |
|---|---|---|---|---|
| A-1 | Tabel acuan (Pressure Disk, standar suhu, resolusi) aplikasi = workbook | `DATABASE` (sel di fixture) | SAMA | `test_tabel_acuan_aplikasi_sama_workbook` |
| A-2 | Kestabilan, variasi, rata-rata indikator (tidak bergantung pemetaan disk) | `PERHITUNGAN FC` kinerja | SAMA | `test_kinerja_suhu_yang_tidak_terpengaruh_pemetaan_disk_sama_excel` |
| A-3 | Disk 3 (himpunan bacaan sama karena K37 = H37) | `PERHITUNGAN FC!J25` dan turunannya | SAMA | `test_disk_ketiga_sama_excel_karena_himpunan_bacaan_sama` |
| A-4 | Disk 2 (extrem) dan koreksi standar | `PERHITUNGAN FC` | SAMA | `test_disk_kedua_extrem_dan_koreksi_standar_sama_excel` |
| A-5 | Budget suhu enam komponen, uc, v_eff, k, U, CMC | `PERHITUNGAN U95%!AC16:AC21` | SAMA | `test_budget_suhu_enam_komponen_dan_agregat_sama_excel`. uc 0,2241822142971117; v_eff 209,38864755710154; k 1,9713602363081708; U 0,4419439029528431; CMC 0,34 (U menang) |
| A-6 | Tekanan: tahap dan lima komponen pertama | `PERHITUNGAN U95%!AC31:AC35` | SAMA | `test_tekanan_tahap_dan_lima_komponen_pertama_sama_excel` |
| A-7 | Angka cetak yang tidak terdampak B9A-1 | `SERTIFIKAT` | SAMA | `test_angka_cetak_yang_sama_dengan_master` |
| A-8 | Kondisi lingkungan TH-6 pada sesi contoh (titik terpilih 19,33) | `PERHITUNGAN FC!H15:H16` | SAMA | `test_kondisi_lingkungan_th6_sama_excel`; hanya pada sesi contoh, lihat B9A-3 |
| A-9 | Sel NOW() dan `#REF!` tidak dipakai sebagai acuan | `INPUT DATA!S23:S26`, `DATABASE!Z13:Z16`, `SERTIFIKAT!B40:U41` | MENUNGGU (dikecualikan sengaja) | `test_sel_bergantung_tanggal_dan_ref_tidak_dipakai_sebagai_acuan`: status kedaluwarsa bergantung tanggal buka berkas; baris sertifikat master `#REF!` tidak punya nilai |
| B9A-1 | Pemetaan titik waktu disk 1 dan 2 | `PERHITUNGAN FC!D23:I25` | SELISIH | `test_b9a_1_pemetaan_titik_waktu_disk_master_dan_aplikasi_beda` |
| B9A-2 | Komponen ekstrapolasi tekanan ke-6 | `PERHITUNGAN U95%!AC31:AC38` | SELISIH | `test_b9a_2_komponen_ekstrapolasi_tekanan_hanya_di_aplikasi` |
| B9A-3 | Rentang dan aturan pilih titik thermohygro | `PERHITUNGAN FC!H15`, `H16` | MENUNGGU | `test_b9a_3_rentang_dan_aturan_pilih_titik_thermohygro_master_bergeser` |

**B9A-1 (SELISIH).** Master menarik `INPUT DATA` kolom D, F, H, H, I untuk tiap disk (titik waktu ke-5, kolom K, terbuang; H dihitung dua kali). Aplikasi merata-rata kelima titik (D, F, H, I, K). Disk 3 tidak terpengaruh karena K37 = H37. Terukur dari cache: rata-rata disk 1 dan 2 berbeda lebih dari 1e-3; Tmax disk 1 master 121,27 lawan aplikasi 121,28; delta T disk 1 master 0,01 lawan aplikasi 0,02; Keseragaman master 0,466 lawan aplikasi 0,464. Perilaku aplikasi dikunci (keputusan pemilik); bila aplikasi diubah menyamai master, tes ini merah dan memberi tahu. Penjaga-angka independen menghitung ulang dengan pemetaan penuh dan mendapat angka aplikasi (selisih relatif maksimum 6e-14), jadi aplikasi benar secara aritmetika dan rujukan master tampak salah salin-tempel. Aturan repo mewajibkan penyimpangan seperti ini dicatat sebagai catatan audit di `type_b_components` sesi dengan sumber sel; catatan itu tidak ditemukan, dan "keputusan pemilik" hanya tertulis di docblock. TM atau pemilik perlu menetapkan sumbernya. Sampai itu, sertifikat Autoclave yang mencetak Keseragaman atau baris disk 1 dan 2 ditahan.

**B9A-2 (SELISIH).** Set point tekanan 1,12 bar di bawah titik terendah tabel Pressure Disk (1,5 bar). Aplikasi menambah komponen ekstrapolasi ke-6 (vi 1.000.000, keputusan 17 Sep 2026); master hanya lima komponen. Identitas yang dibuktikan: uc aplikasi kuadrat = uc master kuadrat + (ui x ci) komponen ke-6 kuadrat (tak ada pengaruh lain). uc master 0,004428378183187759 lawan aplikasi 0,004441906497590119; v_eff ikut naik tetapi `floor(v_eff)` sama (20), jadi k sama; U bentangan beda tetapi keduanya kalah dari CMC 0,059 bar, jadi U95 cetak sama.

**B9A-3 (MENUNGGU).** `PERHITUNGAN FC!H15` (indeks suhu thermohygro) membaca `DATABASE!C57:C61` padahal titik TH-6 ada di baris 56 sampai 60 (satu baris bergeser: titik 14,64 TH-6 keluar, titik 15,32 TH-7 masuk), dan mencocokkan pembacaan AKHIR ke kolom indeks (standar). `H16` (RH) memakai rentang yang benar (`G56:G60`) dan pembacaan RATA-RATA. Aplikasi mencocokkan rata-rata ke kolom INSTRUMEN. Pada sesi contoh ketiganya memilih 19,33 sehingga hasilnya sama; di dekat batas titik atau pada 15 C hasilnya beda. Dua probe terakhir di tes BUKAN sel Excel: aturan rumus master dihitung ulang di tes dari sel `DATABASE` yang ada di fixture.

Tidak dibuktikan oleh sesi ini: pembagi literal 3 dan vi dua komponen "Pengulangan" tekanan di master, serta status kedaluwarsa standar (NOW()); lihat §7.

## 4. Gas Detector, rincian per butir

Sesi contoh: empat gas (CO, H2S, CH4, O2), standar botol gas, thermobarometer Lutron. Master: `Gas Detector Uli Skin (std Rigaz).xlsm`. Hasil per gas (uc / v_eff / k / U, semuanya SAMA dengan sel `PERHITUNGAN U95%`):

| Gas | uc | v_eff | k | U | CMC |
|---|---|---|---|---|---|
| CO | 2,5634786195591683 | 206,09590353218718 | 1,9715466694452266 | 5,054017734585925 | 0 |
| H2S | 0,7649525163549551 | 48,55737329832666 | 2,0106347576242314 | 1,538040117315391 | 0 |
| CH4 | 1,325622901046062 | 166,9595597339689 | 1,9743577636580343 | 2,617253866363179 | 0 |
| O2 | 0,4497145735270871 | 203,35073577395218 | 1,9717188484634527 | 0,886710701052061 | 0 |

| # | Butir | Status | Bukti dan catatan |
|---|---|---|---|
| GD-1 | Konstanta aplikasi = workbook | SAMA | `test_konstanta_aplikasi_sama_dengan_workbook` |
| GD-2 | Profil gas (satuan, titik, resolusi) | SAMA | `test_profil_gas_sama_dengan_workbook` |
| GD-3 | Tabel thermobarometer (seeder) | SAMA | `test_tabel_thermobarometer_seeder_sama_dengan_workbook` |
| GD-4 | Rata-rata, STDEV, koreksi standar | SAMA | `test_nilai_standar_rata_rata_stdev_dan_koreksi_cocok_excel` |
| GD-5 | Lima komponen budget per gas | SAMA | `test_lima_komponen_budget_cocok_excel` (elemen ke-6 `perbandingan_cmc` hanya catatan audit, bukan komponen budget) |
| GD-6 | uc, v_eff, k, U, CMC | SAMA | `test_uc_veff_k_u_dan_cmc_cocok_excel` |
| GD-7 | Teks cetak per gas | SAMA | `test_angka_cetak_per_gas_sama_dengan_sertifikat_excel` |
| GD-8 | k tercetak `2` | SAMA | `test_k_tercetak_sama_dengan_sertifikat_excel` |
| GD-9 | Delta dan U95 kondisi lingkungan | SAMA | `test_delta_dan_u95_kondisi_lingkungan_sama` |
| GD-10 | Batas bukti: sampel sebelum = sesudah adjustment | SAMA (penjaga batas) | `test_batas_bukti_sampel_sebelum_sama_dengan_sesudah_adjustment` |
| B9A-4 | Titik koreksi thermohygro suhu dan RH | SELISIH | `test_b9a4_titik_koreksi_thermohygro_suhu_dan_rh_beda_dari_master` |
| B9A-5 | Format %RH tercetak | SELISIH | `test_b9a5_format_rh_kondisi_lingkungan_bulat_di_aplikasi_general_di_master` |
| B9A-6 | Sumber resolusi | SELISIH (sama pada sampel) | `test_b9a6_resolusi_konstanta_profil_bukan_ketikan_dan_master_membaca_sel_co` |
| B9A-7 | Tanggal jatuh tempo botol | MENUNGGU | `test_b9a7_tanggal_jatuh_tempo_botol_diketik_tidak_sama_dengan_rumus_interval` |

**B9A-4 (SELISIH).** Master (`PERHITUNGAN!H19/H20`) memilih titik koreksi suhu dan RH dari kolom STANDAR (`indexed`) yang terdekat ke pembacaan AKHIR; tekanan (`H21`) memakai rata-rata. Aplikasi (`Standard::parameterKondisi`) memilih kolom INSTRUMEN terdekat ke RATA-RATA untuk ketiganya. Akibatnya suhu dan RH jatuh ke baris tabel lain dengan koreksi lain: suhu master memilih titik 20,1 (koreksi 0,1) dan mencetak 22,95, aplikasi memilih instrumen 25 (titik 26,0, koreksi 1,0) dan menghasilkan 23,85; RH master memilih 59,2 (koreksi -0,8) dan mencetak 53,7, aplikasi memilih instrumen 50 (titik 48,5, koreksi -1,5) dan menghasilkan 53,0. U95 tidak terpengaruh (sama di semua baris). Pemilihan titik ini berpotensi memengaruhi alat lain yang memakai thermohygro (lihat §8).

**B9A-5 (SELISIH).** `SERTIFIKAT!U15` berformat `General` (tercetak 53.7); aplikasi mencetak %RH bulat (`desimalKelembabanEnvSesi` bawaan 0). Suhu SAMA (format `0.0` dan 1 desimal) dan U95 suhu serta RH SAMA.

**B9A-6 (SELISIH, tidak terukur pada sampel).** Master membaca resolusi yang diketik di `INPUT DATA!E18:E21`, tetapi `PERHITUNGAN U95%!M28` (H2S) dan `M46` (CH4) berumus `=$G$6*0.5`, yaitu sel resolusi CO; hanya `M10` (CO) dan `M64` (O2, `G60`) memakai sel gasnya sendiri. Aplikasi memakai konstanta per gas dari profil dan mengabaikan `equipments.resolusi` (dibuktikan: ui resolusi tidak berubah walau resolusi alat 5). Sama pada sampel (resolusi 1, 1, 1, 0,1 di kedua sisi); beda bila resolusi H2S atau CH4 diketik berbeda dari CO.

**B9A-7 (MENUNGGU).** Jatuh tempo botol di workbook diketik 2028-10-16 (`DATABASE!Y13:Y16`), sedangkan kalibrasi + interval (`W13 + X13` = 2023-03-16 + 5 tahun) memberi 2028-03-16: workbook bertentangan dengan dirinya sendiri; seeder memakai yang diketik. `DATABASE!Q31` (jatuh tempo thermobarometer) berumus `=P31+($AJ$4*2+1)` dengan `$AJ$4` kosong, tidak dipakai sebagai acuan. Status kedaluwarsa (`DATABASE!Z13:Z16 = Y - NOW()`) bergantung tanggal buka berkas dan tidak dibandingkan.

Batas bukti: pembacaan SEBELUM dan SESUDAH adjustment identik di workbook, jadi tahap yang dipakai aplikasi (sesudah) tidak bisa dibedakan dari sebelum dengan sampel ini. Sampel dengan sebelum berbeda dari sesudah dibutuhkan untuk membuktikan pemilihan tahap.

## 5. Dispensett, rincian per butir

Dispensett = `INPUT DATA!E5 = 2` ("Dispenset") di master Piston Volume Fixed dan Graduated. Kedua master tidak menyimpan sampel Dispensett: sampel tersimpan di Fixed adalah Piston pipette (`E5 = 3`, single stroke, `E14` = 10) dan di Graduated adalah Buret Digital (`E5 = 1`). Karena itu rantai hitung penuh Dispensett (rata-rata, budget, U95, vonis) TIDAK bisa diadu; batch ini hanya mengadu data referensi dan teks rumus cabang Dispensett.

| # | Butir | Sel Excel | Status | Bukti dan catatan |
|---|---|---|---|---|
| D-1 | Profil, pemilih jenis (`E5 = 2` -> "Dispenset"), dan sub-jenis (Single Stroke, Multi Stroke; Motor Driven dan Hand Driven milik Buret) | `INPUT DATA!Y15`, `Tabel MPE!G3:H6` | SAMA (per master) | `test_profil_dan_pemilih_jenis` |
| D-2 | Tabel MPE Dispenset identik di kedua master (17 nominal) | `Tabel MPE!B31:D47` | SAMA | `test_tabel_mpe_kedua_master_identik` |
| D-3 | MPE tabel aplikasi = master pada nominal persis (single dan multi); master "-" pada tiga nominal terkecil kolom Single (`C31:C33`) = aplikasi tanpa MPE | `Tabel MPE!B31:D47` | SAMA (per master) | `test_mpe_tabel_sama_pada_nominal_persis` |
| D-4 | Daftar nominal tabel aplikasi = master | `Tabel MPE!B31:B47` | SAMA | `test_nominal_tabel_aplikasi_sama_dengan_master` |
| D-5 | Sub-jenis lain (Hand Driven, Motor Driven, kosong, tak dikenal): master "cek ulang", aplikasi tanpa MPE | `SERTIFIKAT!AE10` | SAMA (per master) | `test_sub_jenis_lain_tidak_punya_mpe_dispenset` |
| D-6 | Pemilih kolom MPE: Single Stroke kolom 2, Multi Stroke kolom 3 | `AE10` | SAMA (per master) | `test_pemilih_kolom_mpe_master` |
| D-7 | Pita CMC pada kapasitas bulat (0,5 sampai 100 ml, juga dalam µl); nilai sel 0,0082, 0,042, 0,083 | `DATABASE!Z6:AA8`, `PERHITUNGAN U95%!J48` | SAMA (per master) | `test_cmc_pita_sama_pada_kapasitas_bulat`; batas atas aplikasi 100 ml |
| B9A-8 | MPE pada nominal yang bukan baris tabel | `AI9`, `AE10` | SELISIH (5 kasus) | `test_b9a_8_master_memakai_nominal_terdekat_aplikasi_menuntut_persis` |
| B9A-9 | Celah pita CMC dan kapasitas di atas 100 ml | `PERHITUNGAN U95%!J48` | SELISIH (5 kasus) | `test_b9a_9_celah_pita_cmc_master_cek_range_aplikasi_pita_kontinu` |
| B9A-10 | Blok MPE titik 2 dan 3 `#N/A` di master Graduated | `AE18`, `AE24` | MENUNGGU | `test_b9a_10_blok_mpe_titik_2_dan_3_membaca_indeks_piston_pipette` |
| B9A-11 | Tidak ada sampel Dispensett tersimpan | `INPUT DATA!E5` | MENUNGGU (2 kasus, per master) | `test_b9a_11_tidak_ada_sampel_dispensett_tersimpan` |

**B9A-8 (SELISIH).** Master mencari baris MPE dengan nominal TERDEKAT (`AI9`: `INDEX/MATCH(MIN(ABS(Index_dispenset-$AE$8)), ...)`); aplikasi (`TabelStandarPistonVolume::mpe()`) hanya menerima nominal PERSIS dan mengembalikan null, sehingga vonis tidak terbit. Kasus yang dikunci (nominal ml, baris master, MPE single / multi dalam µl):

| Nominal titik | Baris master | Single | Multi | Aplikasi |
|---|---|---|---|---|
| 0,004 ml | 0,003 ml | "-" | 0,075 | tanpa MPE |
| 0,3 ml | 0,2 ml | 2 | 2 | tanpa MPE |
| 3 ml | 2 ml | 12 | 16 | tanpa MPE |
| 7 ml | 5 ml | 30 | 30 | tanpa MPE |
| 15 ml | 10 ml | 60 | 50 | tanpa MPE |

Catatan data (bukan konflik bernomor): di `Tabel MPE` baris 0,003 ml multi 0,075 µl lebih kecil dari baris 0,002 ml (0,1 µl), jadi tabel tidak monoton. Aplikasi menyalinnya apa adanya, sama dengan master; layak ditanyakan ke lab apakah itu salah ketik.

**B9A-9 (SELISIH).** `J48` memakai batas bilangan bulat (ml: sampai 10 -> `AA6`; 11 sampai 50 -> `AA7`; 51 sampai 100 -> `AA8`; µl dikali 1000). Kapasitas di celah (10 sampai 11, 50 sampai 51) dan di atas 100 ml menjawab "cek range", dan `MAX(U, "cek range")` = U tanpa lantai CMC (G-7 di `docs/pertanyaan-lab-piston-volume.md`). Aplikasi memakai pita kontinu: 10,5 ml -> 0,042; 50,5 ml -> 0,083; 100,5, 150, dan 200 ml -> tidak ada CMC (di luar lingkup akreditasi, sesi diblokir, errata E-5). Pada kapasitas di celah, U hasil aplikasi naik ke lantai CMC sedangkan master mencetak U tanpa lantai; tidak ada sampel yang mengukur seberapa besar bedanya.

**B9A-10 (MENUNGGU).** Di master Graduated, blok MPE titik 2 dan 3 (`AE18`, `AE24`) mencari kunci di `$AE$17` dan `$AE$23`, yaitu sel indeks PISTON PIPETTE yang kosong (`""`) untuk Dispenset, bukan `$AI$17`/`$AI$23` (indeks Dispenset). `VLOOKUP("")` = `#N/A`; titik pertama (`AE10`) memakai `$AI$9` yang benar. Tidak ada nilai cache Dispenset untuk dibandingkan. Pola yang sama sudah terbukti `#N/A` pada Buret Digital di `ParitasPistonVolumeGraduatedTest::test_blok_mpe_tersembunyi_master_dan_aplikasi_tanpa_vonis`; pertanyaan lab G-4 dan V-6 (`docs/pertanyaan-lab-piston-volume.md`). Aplikasi memberi MPE bila nominal persis ada di tabel (mis. 2 ml single = 12 µl) sehingga di titik 2 dan 3 aplikasi punya angka sedangkan master `#N/A`.

**B9A-11 (MENUNGGU, blocker).** Tes ini gagal bila fixture suatu hari dibangun ulang dari workbook yang MEMUAT sampel Dispensett; itu penanda bahwa rantai hitung Dispensett sekarang bisa diadu sel demi sel. Yang dibutuhkan: workbook Piston Volume (Fixed atau Graduated) terisi sampel Dispensett (`INPUT DATA!E5 = 2`, sub-jenis Single atau Multi Stroke, kapasitas dalam lingkup 1 sampai 100 ml) dari lab.

## 6. Konflik untuk Manajer Teknis

| No | Alat | Isi | Mengubah angka CETAK sertifikat? | Perilaku aplikasi sekarang |
|---|---|---|---|---|
| B9A-1 | Autoclave | master menarik disk D, F, H, H, I (K terbuang, H dobel) | YA: F26, K26, F27, K27 dan Keseragaman (0,47 lawan 0,46) | merata-rata kelima titik waktu; Keseragaman 0,464 (keputusan pemilik, dikunci `AutoclaveCalculatorTest`) |
| B9A-2 | Autoclave | komponen ekstrapolasi tekanan ke-6 hanya di aplikasi (set point di bawah titik terendah tabel) | tidak pada sesi contoh (CMC 0,059 bar menang) | menambah komponen ke-6 (keputusan 17 Sep 2026) |
| B9A-3 | Autoclave | rentang indeks suhu thermohygro `H15` bergeser satu baris dan aturan pilih titik beda dari `H16` | tidak pada sesi contoh (titik terpilih sama, 19,33); bisa pada pembacaan dekat batas titik | mencocokkan rata-rata ke kolom instrumen |
| B9A-4 | Gas Detector | titik koreksi thermohygro: master kolom standar terdekat ke pembacaan AKHIR; aplikasi kolom instrumen terdekat ke RATA-RATA | YA: suhu 22.95 lawan 23.85; %RH 53.7 lawan 53.0 | kolom instrumen terdekat ke rata-rata |
| B9A-5 | Gas Detector | format %RH: master `General`, aplikasi bulat | YA: "53.7" lawan "54" | %RH 0 desimal |
| B9A-6 | Gas Detector | resolusi H2S dan CH4 di master membaca sel resolusi CO; aplikasi memakai konstanta profil | tidak pada sampel (resolusi sama) | konstanta profil, mengabaikan resolusi alat |
| B9A-7 | Gas Detector | jatuh tempo botol diketik 2028-10-16 lawan kalibrasi + 5 tahun = 2028-03-16; `DATABASE!Q31` merujuk sel kosong | tidak (tanggal standar, bukan angka cetak) | memakai tanggal yang diketik |
| B9A-8 | Dispensett | master: MPE dari nominal TERDEKAT; aplikasi: nominal PERSIS | belum terbukti (tak ada sampel); YA bila titik tidak ada di tabel (vonis tidak terbit lawan terbit) | nominal persis, selain itu tanpa MPE |
| B9A-9 | Dispensett | celah pita CMC (10 sampai 11, 50 sampai 51) dan di atas 100 ml: master "cek range" = U tanpa lantai | belum terbukti; U cetak bisa beda di celah | pita kontinu; di atas 100 ml tanpa CMC dan sesi diblokir |
| B9A-10 | Dispensett | blok MPE titik 2 dan 3 master Graduated `#N/A` (sel indeks salah) | belum terbukti (tak ada nilai cache); vonis master tak terbit | MPE per nominal persis dari tabel |
| B9A-11 | Dispensett | kedua master tidak menyimpan sampel Dispensett | tidak dapat dinilai | rantai hitung Dispensett tidak teruji lawan Excel |

Dokumen ini tidak memutuskan mana yang benar. Keadaan di dokumen lain: B9A-1 dan B9A-2 adalah keputusan pemilik yang sudah tercatat di docblock `AutoclaveCalculator` dan `AutoclaveCalculatorTest` (batch ini hanya mengukur bedanya, mengunci perilaku, dan menandai bila berubah). B9A-8, B9A-9, dan B9A-10 menyangkut G-4, G-7, V-5, V-6, dan V-21 di `docs/pertanyaan-lab-piston-volume.md`; B9A-9 juga menyangkut errata E-5. B9A-3, B9A-4, B9A-5, B9A-6, B9A-7, dan B9A-11 BELUM punya pertanyaan lab bernomor; usulan: angkat ke `docs/pertanyaan-lab-autoklaf.md` dan `docs/pertanyaan-lab-gas-detector.md` bila TM setuju.

## 7. Alat yang tidak dikerjakan di batch ini dan alasannya

- **Dispensett, rantai hitung penuh:** blocker. Tidak ada sampel Dispensett di workbook mana pun yang tersedia (B9A-11). Butuh workbook Piston Volume terisi sampel Dispensett dari lab, lalu generator `dispensett` diperluas untuk merekonstruksi rantainya dan tes paritas rantai dibuat.
- **Autoclave, sel tidak dipakai sebagai acuan:** `NOW()` (status kedaluwarsa standar, `INPUT DATA!S23:S26`, `DATABASE!Z13:Z16`) dan `SERTIFIKAT!B40:U41` (`#REF!` di master). Pembagi literal 3 dan jumlah vi dua komponen "Pengulangan" tekanan di master tidak diadu sel demi sel; butuh keputusan TM bila ingin diadu.
- **Gas Detector, pemilihan tahap sebelum lawan sesudah adjustment:** tidak terbukti, karena sampel memuat bacaan identik di kedua tahap.
- **Pembuktian lintas versi dan lintas sampel:** tiap alat hanya satu sesi contoh (Autoclave satu sesi 121 C; Gas Detector satu sesi empat gas).
- **Render PDF penuh:** tidak diadu; hanya teks yang dihasilkan format kolom profil.

## 8. Risiko dan hal yang perlu dicek peninjau

- **Hasil tes paritas (SQLite, `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml`, 3 Des 2026):** `ParitasAutoclaveTest` 12 lulus / 1502 pernyataan; `ParitasGasDetectorTest` 14 lulus / 693; `ParitasDispensettTest` 25 lulus / 339; `ParitasEnclosureTest` (berkas paritas lain yang memakai trait bersama, tidak diubah) 64 lulus / 1495. Gate MySQL penuh (3 jam) BELUM dijalankan; wajib sebelum modul disebut selesai.
- **Docblock keliru (laporan, tidak diubah):** docblock `AutoclaveCalculator` dan `AutoclaveCalculatorTest` menyebut cache master "kontradiksi" dan bahwa "persis master tidak terdefinisi". Terukur di batch ini: disk 1 dan 2 cocok dengan pemetaan D, F, H, H, I, dan yang bertahan di disk 3 hanya kebetulan K37 = H37. Cache `PERHITUNGAN FC` tidak kontradiksi bila disk 3 dibaca sebagai himpunan bacaan yang sama; pernyataan "tidak ada satu rumus konsisten" perlu ditinjau ulang oleh pemilik docblock. Perilaku aplikasi tidak diubah; hanya teks komentar yang menyesatkan. Perbaikannya di `app/` dan `tests/Unit`, di luar tugas batch ini.
- **B9A-4 berpotensi lebih luas dari Gas Detector.** Pemilihan titik koreksi thermohygro (kolom instrumen ke rata-rata) ada di kode bersama `Standard::parameterKondisi`. Satu-satunya pemanggil di `app/` adalah `KondisiLingkungan::hitung`, jadi semua profil dengan thermohygro lewat jalur yang sama. Terukur oleh penjaga-angka lewat sapuan bacaan (hanya tabel thermohygro, bukan sesi nyata): Gas Detector suhu 15 dari 301 titik (5,0%) memilih baris koreksi berbeda dengan selisih koreksi maksimum 1,30, %RH 9 dari 121 (7,4%) maksimum 1,10; Autoclave (aturan master bergeser lawan aplikasi, terkait B9A-3) suhu 61 dari 701 titik (8,7%) maksimum 0,68 C, %RH 202 dari 1241 (16,3%) maksimum 1,84 %RH. Alat thermohygro lain belum diukur; selisih serupa mungkin secara struktur dan bergantung pada bacaan serta tabel tiap alat. Selisih yang sama sudah tercatat untuk Viscometer (V-7) dan Refractometer (P-21); satu jawaban TM soal kolom standar lawan instrumen menutup semuanya.
- **Dokumen lain yang keliru (dilaporkan, tidak diubah di batch ini):** `docs/paritas-batch4.md` D-7 (TH-2 dinyatakan SAMA karena indeks diketik tangan) bertentangan dengan pemindaian master oleh penjaga-angka; perlu ditinjau terpisah.
- **Autoclave, TH-6 dan TH-7:** B9A-3 menunjukkan master Autoclave menarik satu baris titik TH-7 ke dalam rentang TH-6. Selisih hanya muncul di dekat batas titik; sesi contoh tidak menyentuhnya.
- **`NOW()` pada tes Gas Detector:** tes memakai `Carbon::setTestNow('2026-12-03 12:00:00')`; tanggal tetap itu sengaja. Tes yang bergantung hari nyata akan rapuh.
- **Keanehan data tabel MPE Dispenset** (baris 0,003 ml, multi 0,075 µl lebih kecil dari baris 0,002 ml): aplikasi menyalin apa adanya; layak ditanyakan ke lab.
- **Kepekaan fixture:** hasil mutasi di §2. Mutasi dilakukan pada salinan, fixture dipulihkan identik (`git status` bersih).
- **Data pelanggan:** fixture dan tes tidak memuat nama, alamat, nomor sertifikat, nomor seri, atau sandi workbook. Nama berkas workbook mengikuti yang sudah ada di repo (`GasDetectorProfile`, seeder).

## Sapu paritas 8 Des 2026: Gas Detector

**B9A-5 (DIPERBAIKI, kelas a).** `SERTIFIKAT!U15` berformat `General` (tercetak `53.7`). `GasDetectorProfile::desimalKelembabanEnv()` sekarang `null` (General, pola Chlorine `156!O12`), jadi %RH tercetak `53.7` bukan `54`. Hanya cetak; U95 dan nilai tersimpan tidak berubah. Tes: `ParitasGasDetectorTest::test_b9a5_format_rh_kondisi_lingkungan_general_sama_dengan_master`.

**B9A-4 (saklar `gas_detector.titik_koreksi_thermohygro`, kelas b).** Pertanyaan TM: titik koreksi suhu dan RH thermobarometer dipilih menurut kolom instrumen terdekat ke rata-rata (`instrumen_rata2`, bawaan) atau kolom standar terdekat ke pembacaan AKHIR seperti `PERHITUNGAN!H19/H20` (`master`)? Pilihan `master` pada sampel: suhu 22,95 (bawaan 23,85) dan %RH 53,7 (bawaan 53,0), U95 tidak berubah; tekanan tetap. Tes: `ParitasGasDetectorTest::test_b9a4_saklar_*`. B9A-6 tidak disaklarkan: aplikasi sengaja membaca resolusi per gas dari profil (docblock kelas) dan master mengunci dua gas ke sel CO; tidak ada pilihan hitung yang bisa dibedakan pada sampel. B9A-7 (tanggal botol) tetap MENUNGGU, bukan angka cetak.

## Sapu saklar 9 Des 2026 (Autoklaf dan Dispensett)

Aturan tetap pemilik 8 Des 2026: bawaan = perilaku produksi, pilihan = master; semua di registri `parameter_metode` (Studio), tanggal sesi lewat `AutoclaveCalculator::hitung($input, $tanggal)` (preview menerima `tanggal_kalibrasi` opsional).

| Butir | Status | Kunci | Pilihan master | Tes |
|---|---|---|---|---|
| B9A-1 | saklar | `autoclave.pemetaan_titik_waktu_disk` (bawaan `lima_titik`) | `dfhhi_master`: disk, Tmax, Tmin, delta T, Keseragaman 0,466, cetak F26/K26/F27/K27 = sel cache | `test_saklar_b9a_1_dfhhi_master_sama_excel` |
| B9A-2 | saklar | `autoclave.komponen_ekstrapolasi_tekanan` (bawaan `komponen_enam`) | `lima_komponen_master`: uc, v_eff, k, U = AC31:AC35 | `test_saklar_b9a_2_lima_komponen_master_sama_excel` |
| B9A-3 | tidak disaklar | - | - | Master memilih titik thermohygro dari rentang bergeser (titik TH-7) lewat `KondisiLingkungan`/`Standard::parameterKondisi`, jalur bersama semua alat; tak ada sel cache yang beda pada sesi contoh. Perlu bukti master alat lain dan keputusan pemilik sebelum jalur bersama disentuh. |
| B9A-8 | saklar | `dispensett.mpe_nominal` (bawaan `persis`) | `terdekat_master`: baris `AI9`, lima titik terkunci | `test_saklar_b9a_8_bawaan_persis_pilihan_master_terdekat` |
| B9A-9 | sudah tersaklar | `dispensett.versi_metode` (4 Des 2026; bawaan `terbesar`, pilihan `master`) | pita CMC master (celah = tanpa lantai) | `test_b9a_9_celah_pita_cmc_ditangani_saklar_versi_metode_yang_sudah_ada`; di atas 100 ml tetap diblokir (errata E-5, lingkup akreditasi) |
| B9A-10 | tidak disaklar | - | - | Master `#N/A` (bukan angka) dan keduanya tidak menerbitkan vonis; tidak ada angka cetak untuk dicocokkan. |
| B9A-11 | tidak ada bukti | - | - | Tidak ada sampel Dispensett di kedua master; rantai hitung tidak bisa diadu. |
