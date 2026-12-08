# Paritas aplikasi lawan Excel: TITS (Temperature Indicator tanpa sensor, fungsi Measure dan Source)

Dibuat 2 Des 2026 (cabang `feat/paritas-piston-o3b-2des`, satu commit per alat). Tidak ada kode aplikasi (`app/`) yang diubah. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Nomor konflik di sini `TITS-n`. Pertanyaan lab yang sudah ada (`docs/pertanyaan-lab-tits.md`, gabungan di `docs/pertanyaan-lab-suhu.md`) tidak diulang, hanya ditunjuk; satu koreksi atas penjelasan §6 (TITS-4) ditambahkan di kedua berkas itu.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci perilaku sekarang, grup `menunggu-keputusan-tm`). **CATATAN** = kejanggalan yang ditiru atau tanpa efek angka cetak. **HIPOTETIS** = perilaku di luar sampel master, dihitung dari rumus master, tanpa angka cetak master.

Hasil: TITS belum bisa disebut TERBUKTI penuh. Rantai per titik (rata-rata, STDEV, indeks tabel, koreksi kalibrator, standard terkoreksi, koreksi sertifikat, angka cetak) SAMA di semua 17 titik. Budget SAMA di empat dari lima baris (Measure) dan empat dari enam baris (Source, satu baris sel mati); tiga selisih terukur di uc, v_eff, k, U (TITS-1, TITS-2, TITS-3) dan satu perbedaan aturan yang tidak terbukti oleh sampel (TITS-4). Angka U95 yang tercetak di sertifikat sampel sama dengan master di kedua workbook, tetapi karena kebetulan (lihat §3).

## 1. Ringkasan

Dua workbook master TITS, satu sampel per workbook, kalibrator Yokogawa, enam pembacaan per titik (tiga naik, tiga turun):

| Workbook | Fungsi | Tipe sensor | Titik | Budget | sha256 12 awal |
|---|---|---|---|---|---|
| `Master Olah Data_Suhu_TITS fungsi Measure utk UUT` | Measure (UUT = sumber) | Type N | 9 | 5 komponen | `f6ae73944312` |
| `Master Olah Data_Suhu_TITS fungsi Source utk UUT` | Source (UUT = pengukur) | Type S | 8 | 6 komponen (satu sel mati) | `dc8daf25f809` |

Tes: `tests/Feature/Paritas/ParitasTitsTest.php`, 78 kasus (data-provider per titik dan per workbook dihitung satu kasus tiap data set; 978 asersi), 8 kasus di grup `menunggu-keputusan-tm` (TITS-1 tiga, TITS-2, TITS-3 dua, TITS-4 dua). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan.

SAMA, dari pembacaan mentah yang sama dengan sel master, per titik: set point, rata-rata pembacaan `J`, STDEV sampel `K`, indeks tabel `P`, koreksi kalibrator `Q`, standard terkoreksi (Measure `R`, Source `N`), sel `SERTIFIKAT` Standard, UUT, Correction (nilai dan teks cetak), `error = -koreksi`; STDEV terbesar `M23`, indeks tertinggi (`P41` Measure, `P39` Source); baris budget `ketidakpastian_standar`, `drift_standar`, `resolusi_alat`, `pengulangan_pembacaan` (ui, ci, vi) dan ci dan vi `ac_pick_up`; seluruh tabel kalibrator (koreksi dan U95 tiap titik terisi, drift per tipe sensor, `O19`); CMC per tipe sensor; k tercetak `2`; U95 Source tercetak `1.2`.

SELISIH terukur: TITS-1 (ui AC Pick Up, lalu uc, v_eff, k, U di kedua workbook), TITS-2 (baris Drift bernilai mati di Source), TITS-3 (k polinomial lawan kuantil eksak). HIPOTETIS: TITS-4 (indeks Source dari rata-rata pembacaan; aturan seri Measure).

## 2. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasTitsTest.php` (SQLite, satu proses, sekitar 10 detik). Perangkat bersama `tests/Concerns/MenegakkanParitas.php` tidak diubah.
- Fixture: `tests/Fixtures/paritas/tits.json`, kunci `sampel.measure` dan `sampel.source`. Tiap nilai Excel membawa alamat sel (`SHEET!SEL`); pesan galat tes menyebut sel itu. Rantai direkonstruksi dari sel dasar oleh generator dan harus cocok dengan cache workbook: selisih relatif maksimum 2,73e-16 (Measure, 104 perbandingan) dan 4,12e-16 (Source, 103 perbandingan); k dan U selisih 0 terhadap cache.
- Dibangun `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-tits.py "<folder berisi workbook>" [measure|source]` (tanpa argumen kedua kedua workbook; satu proses per workbook; sampel yang tidak dibangun dipertahankan dari berkas yang ada). Sandi workbook hanya dari env `SIDIK_MASTER_SANDI`, dibuka di memori; tidak ditulis ke berkas mana pun. Generator hanya membaca sel angka sampel dan teks rumus; sel identitas (pelanggan, alat, nomor, tanggal, teknisi, merk dan seri alat) tidak dibaca. Cakupan audit: Measure 266 sel dibaca (203 rumus, 54 konstanta), Source 264 (193 rumus, 63 konstanta).
- Teks cetak (`cetak.*.teks`) dihitung generator dari nilai sel dengan aturan tampilan Excel (15 digit signifikan, lalu pembulatan setengah menjauhi nol) dan format sel `SERTIFIKAT`; bukan hasil render PDF. Kolom Correction yang di Excel tercetak `-0.0` (negatif yang membulat ke nol) dibandingkan TANPA tanda, karena aplikasi sengaja tidak mencetak minus (`TitsProfile::tandaNolDicetak()` false); jumlahnya dikunci: Measure 1 baris (titik 6, koreksi −0,0133), Source 0.
- Titik panggil (tanpa HTTP): `TitsCalculator::hitungSesi()` (dipakai `TitsProfile::hitungPerGrup()`, jalur preview, simpan, `CalibrationValidator`, dan `HitungUlangSesi`), `TitsCalculator::hitungTitik()`, `TabelKalibratorSuhu` (publik), dan `TitsProfile::formatKolomSertifikat()` dengan `TataLetakSertifikat::formatAngka()` untuk angka cetak.
- Toleransi: batas baku `MenegakkanParitas` (relatif 1e-11, lantai mutlak 1e-12; k mutlak 1e-9; U relatif 1e-9; koreksi sertifikat lantai mutlak 1e-10 karena selisih dua angka ratusan). Tidak ada toleransi yang dilebarkan untuk butir SELISIH.
- Kepekaan (dijalankan 2 Des 2026, fixture dipulihkan identik dengan `cmp`): dua nilai diubah (satu pembacaan Source titik 4 +0,5 dan uc Measure ×1,001), 5 tes merah.

## 3. Konflik

| # | Butir | Sel master | Master | Aplikasi | Status |
|---|---|---|---|---|---|
| TITS-1 | AC Pick Up dibagi akar dua kali | `PERHITUNGAN U95%!U22` (Measure), `U23` (Source): `=N/SQRT(Q)`, `Q` = `SQRT(3)` | ui = 0,2 / 3^0,25 = 0,151974 | ui = 0,2 / √3 = 0,115470 (3^0,25 = 1,316 kali lebih kecil). Measure: uc 0,341326 (master 0,355337), v_eff 5,5437 (6,5068), k 2,4966 (2,4016), U 0,852144 (0,853369). Source: uc 0,360017 (master 0,576113; selisih terbesar di TITS-2) | SELISIH di ui, uc, v_eff, k, U. Tercetak SAMA di sampel: Measure keduanya `0.85`, Source CMC `1.2`. Lab §1 |
| TITS-2 | Source: baris Drift bernilai mati | `PERHITUNGAN U95%!N22` (`='STANDAR KALIBRATOR'!Y8`), `X22`, `S22` | Baris ada: nilai 0,38, ÷√3, ci 2, vi 1000001; kuadrat 0,1925 dari jumlah 0,3319 (58%). uc 0,576113, v_eff 161,6557, U 1,137680 | Baris tidak ada (`TitsCalculator::SERTAKAN_DRIFT_MATI` false). Tambahkan satu baris itu dan ganti ui AC (TITS-1): uc dan v_eff = master | SELISIH di uc, v_eff, k, U. Tercetak SAMA di sampel: U master 1,1377 dan U aplikasi 0,7419 sama-sama di bawah CMC 1,2, jadi keduanya mencetak CMC. Lab §3 |
| TITS-3 | k polinomial, bukan kuantil eksak | `PERHITUNGAN U95%!AC27` (Measure), `AC28` (Source) | `=1.95996+2.37356/v+2.818745/v^2+2.546662/v^3+1.761829/v^4+0.245458/v^5+1.000764/v^6`, v = v_eff tidak dipotong. Measure v 6,5068: k 2,401577. Source v 161,66: k 1,974751 | Kuantil t-Student 0,975 eksak, v_eff tidak dipotong (`FLOOR_V_EFF` false). Pada v_eff master: Measure 2,401446, Source 1,974747 | SELISIH k: master − eksak = 1,31e-4 (Measure), 3,84e-6 (Source), di atas toleransi k 1e-9. Tercetak SAMA (format `0`, `2`). Lab §2 |
| TITS-4 | Indeks tabel kalibrator: Source dari rata-rata pembacaan, aplikasi dari set point; aturan seri Measure | Source `PERHITUNGAN FC!P23:P37`: `INDEX(r, MATCH(MIN(ABS(r-J)), ABS(r-J), 0))`. Measure `P23:P39`: rumus sama, tetapi mengindeks dari `B` (set point) | Source mengindeks dari `J` (rata-rata pembacaan). Seri: `MATCH(…, 0)` mengambil titik PERTAMA (terendah) | Kedua mode mengindeks dari set point. Seri: titik tertinggi menang | HIPOTETIS, tidak terbukti di sampel. Lab §6 (penjelasannya keliru, lihat bawah) |

TITS-1, konteks. Aplikasi membagi dengan √3 (distribusi persegi, GUM 4.3.7) dan master dengan √(√3). Tes mengunci sisi master (`0,2`, `Q` = √3, ui, pembagi `PEMBAGI_AC_PICKUP_MASTER`), sisi aplikasi (0,2/√3) dan rasionya 3^0,25. Bila satu baris itu diganti dengan nilai master, uc dan v_eff aplikasi = master (Measure langsung; Source dengan baris TITS-2). Dampak cetak Measure kebetulan nol: uc dan v_eff lebih kecil, k lebih besar karena v_eff lebih kecil, dua pengaruh yang hampir meniadakan (U 0,8521 lawan 0,8534), dan kedua U di atas CMC 0,83 sehingga tercetak `0.85`. Itu bukan bukti rantainya sama. Yang perlu diputuskan TM: pembagi √3 atau √(√3) (lab §1 sudah menanyakan).

TITS-2, konteks. Sel `N22` Source membaca `Y8` tabel kalibrator (drift Type N mode Constant, 0,38) padahal sampel Type S Yokogawa; sel itu tidak terhubung ke tipe sensor yang dipakai. Master tetap memasukkannya ke jumlah kuadrat (ci 2, vi 1000001). Aplikasi tidak memasukkan baris itu dan menyimpannya sebagai penyimpangan. Tes mengunci kedua sisi dan jumlah yang harus ditambahkan untuk mendapat uc dan v_eff master. Yang perlu diputuskan TM: baris itu sel mati atau komponen yang disengaja (lab §3). Catatan dokumen: lab §3 menulis "yang dipakai sekarang: ikut disertakan", tetapi kode sejak 16 Sep 2026 membuangnya (`SERTAKAN_DRIFT_MATI` false, paket keputusan B-1, paraf TM menyusul); teks lab §3 perlu diselaraskan oleh pemilik dokumen itu. Angka lab §3 "uc 0,5761 menjadi 0,3733" = uc master tanpa baris itu dan dengan ui AC master; uc aplikasi 0,3600 karena ui AC juga beda (TITS-1).

TITS-3, konteks. Selisih k kecil dan hanya terasa bila U hitung melewati CMC. Di Measure U hitung di atas CMC dan k dipakai langsung; selisih 1,3e-4 pada k = 2,4 menggeser U 5e-5 relatif, di bawah ketelitian cetak. Yang perlu diputuskan TM: polinomial atau kuantil eksak (versi parameter baru dan simulasi bila berubah).

TITS-4a, konteks dan koreksi atas lab §6. Penjelasan di `docs/pertanyaan-lab-tits.md` §6, `docs/pertanyaan-lab-suhu.md` B-4, dan docblock `TabelKalibratorSuhu::terdekat` (berkas `app/`, TIDAK diubah di sini) menyebut titik 7 Source (set point 1100) sebagai kasus seri antara 1000 dan 1200 yang master selesaikan ke 1200. Sel menunjukkan lain: `P35` mengindeks dari rata-rata pembacaan `J35` = 1103,85, yang berjarak 103,85 ke 1000 dan 96,15 ke 1200, jadi 1200 menang tanpa seri. Set point 1100 memang seri, tetapi master tidak membaca set point. Aplikasi mengindeks dari set point dan menyelesaikan seri ke titik tertinggi, jadi hasil sampel sama karena kebetulan. Perbedaan muncul bila rata-rata pembacaan dan set point jatuh di sisi berbeda dari titik tengah tabel. Contoh rekaan (HIPOTETIS, dihitung dari rumus master tanpa angka cetak master): set point 1100, enam pembacaan 1096,0; master mengindeks 1000 (koreksi −0,15), aplikasi 1200 (−0,20), standard terkoreksi beda 0,05. Pertanyaan untuk lab: apakah Source memang sengaja mengindeks dari rata-rata pembacaan, atau dari set point seperti Measure.

TITS-4b, konteks. `MATCH(…, 0)` Excel mengembalikan kecocokan pertama, yaitu titik terendah pada jarak yang sama. Aplikasi memilih titik tertinggi (`TabelKalibratorSuhu::terdekat`, ikatan menurut sampel Source di atas, yang ternyata bukan ikatan). Tidak ada ikatan di kedua sampel, jadi aturan master belum terbukti dari sel TITS. Dukungan tidak langsung: `docs/pertanyaan-lab-suhu.md` B-4 mencatat bahwa Enclosure (set point 75 antara indeks 50 dan 100) mengambil yang LEBIH RENDAH, sesuai semantik `MATCH`. Contoh rekaan Measure: set point 650 antara 600 (koreksi −0,09) dan 700 (−0,115); master 600, aplikasi 700, standard terkoreksi beda 0,025.

Catatan (tanpa selisih angka cetak):

- Type A dan jumlah pengulangan: master `K` = STDEV atas enam pembacaan (naik dan turun) dan Type A = `M23` ÷ √`Q` dengan `Q` = 3 (pengulangan per arah), vi = `Q` − 1 = 2. Aplikasi sama (`jumlah_pengulangan` 3, `type_a` = stdev ÷ √3). Diuji; ui Type A sama dengan sel. Dicatat karena pembaginya √3, bukan √6 yang bisa dibaca dari "enam pembacaan"; tidak ada di pertanyaan lab.
- Drift kalibrator: Measure dibagi 2 (`N20`), Source tidak. Aplikasi meniru; diuji terhadap nilai tabel (Measure 0,024, Source 0,056). Lab §4.
- U95 kalibrator per mode: Measure memakai U95 terbesar seluruh tipe sensor (`O19`, 0,18 = 0,36 ÷ 2), Source memakai U95 di indeks tertinggi sesi (0,28 = 0,56 ÷ 2). Diuji. Lab §5.
- Source `P39 = MAX(P23:P36)` berhenti di baris 36; titik ke-8 (baris 37, indeks 1200) di luar rentang. Tanpa efek di sampel karena titik 7 sudah 1200 (`P35`); diuji. Bila urutan titik berbeda, master akan memberi indeks tertinggi yang salah dan aplikasi tidak meniru (aplikasi mengambil maksimum atas semua titik).
- Baris tabel kosong: Source Type S baris −100 dan −20 serta 1400 dan 1700 kosong atau nol berpasangan (lab §9); Measure Type N baris 1400 dan 1700. Aplikasi membuang barisnya, sehingga pencarian titik terdekat jatuh ke titik terisi berikutnya. `MATCH` master berjalan atas seluruh kolom titik. Tes mengunci daftar baris kosong dan bahwa titik itu tidak pernah menang di aplikasi; hasil master pada set point dekat −100 atau −20 tidak punya sampel.
- Resolusi: ui = `resolusi` ÷ (2√3) = 0,1 ÷ 3,4641 = 0,0288675, vi 1000000. SAMA di kedua workbook.
- CMC: Type N 0,83, Type S 1,2 (sel `AC29`/`AC30`) sama dengan `TitsProfile::CMC_TIPE_SENSOR`. Lantai CMC: `dilaporkan = MAX(U hitung, CMC)`; sumber `hitung` di Measure, `cmc` di Source (aplikasi), master Source mencetak CMC juga.

## 4. Belum diuji

- Kalibrator `constant` (hanya Yokogawa yang punya sampel), tipe sensor selain Type N dan Type S, RTD, `Type B`, tabel U95 negatif Type K (lab §7), kolom `#REF!`.
- Titik di luar sampel: set point dekat −100 atau −20 di Source, ikatan sungguhan (TITS-4b), jarak titik ke tabel lebih dari 50 °C (peringatan `tits_titik_jauh_dari_tabel`).
- Rentang akreditasi per tipe sensor (`CMC_TIPE_SENSOR` min dan maks), nomor formulir (lab §8), render PDF dan Excel sertifikat, catatan audit `catatan_audit` per penyimpangan, `TitsProfile::hitungPerGrup()`, `CalibrationValidator` dan `HitungUlangSesi` dengan sesi TITS lengkap (dijaga `TitsSesiTest`, `TitsBudgetTest`, bukan oleh berkas ini).
- Gate MySQL penuh: wajib sebelum modul disebut selesai.

## 5. Saklar parameter_metode (sapu paritas suhu, 8 Des 2026)

Bawaan = perilaku produksi sekarang, pilihan lain = ikut master, `penetapan` kosong. Tes: `ParitasTitsTest::test_saklar_master_tits_1_2_3_sama_excel_penuh` (uc, v_eff, k, U = sel master di kedua workbook).

- TITS-1 (`tits.pembagi_ac_pickup`; bawaan `akar_3`, pilihan `akar_ganda_master`). Pertanyaan TM: AC Pick Up dibagi akar 3 (GUM 4.3.7) atau 3^1/4 seperti `U22`/`U23 = N/SQRT(Q)`. Pilihan master menaikkan ui 0,1155 menjadi 0,1520.
- TITS-2 (`tits.drift_mati_source`; bawaan `dibuang`, pilihan `disertakan_master`). Pertanyaan TM: baris Drift Source (`N22`, 0,38 dari drift Constant Type N) sel mati atau komponen sengaja; pilihan master menaikkan uc Source (0,3600 menjadi 0,5761).
- TITS-3 memakai saklar bersama `suhu.algoritma_k` (lihat `docs/paritas-tids.md` bagian 5).
- TITS-4 (indeks tabel Source dari rata-rata pembacaan, aturan seri) TIDAK dibuat saklar: butir (d), HIPOTETIS, sampel master tidak membuktikan mana yang benar (kedua sampel tanpa seri, hasil sama); perlu jawaban lab (lab §6).
