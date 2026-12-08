# Paritas aplikasi lawan Excel: TIDS (Temperature Indicator dengan Sensor, dua workbook master)

Dibuat 2 Des 2026 (cabang `feat/paritas-piston-o3b-2des`, satu commit per alat). Tidak ada kode aplikasi (`app/`) yang diubah. Dokumen ini hanya melaporkan; selisih tidak diperbaiki dan tidak dipilih agar tes lulus. Nama konflik di sini mengikuti `docs/pertanyaan-lab-tids-workbook.md` (D1 sampai D4), ditambah `K` untuk faktor cakupan. Pertanyaan lab yang sudah ada tidak diulang; satu pertanyaan baru (T6) ditambahkan ke berkas itu.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci perilaku sekarang). **CATATAN** = kejanggalan yang ditiru atau tanpa efek angka cetak. **HIPOTETIS** = perilaku di luar sampel master, dihitung dari rumus master, tanpa angka cetak master.

Hasil: TIDS belum bisa disebut TERBUKTI penuh. Rantai per titik (rata-rata, STDEV, indeks tabel, koreksi meter, koreksi sensor, nilai terkoreksi, koreksi sertifikat, angka cetak) SAMA di semua 6 titik (4 Recorder, 2 Yokogawa). Budget SAMA di 10 dari 12 baris (Recorder) dan 12 dari 12 baris (Yokogawa). Tiga selisih terukur datang dari keputusan lab 16 Sep 2026 yang sengaja menyimpang dari master (D2, D3, D4), satu dari sel tetap yang ditiru dan menunggu Manajer Teknis (D1), satu dari cara mencari `k` (K). Angka U95 yang tercetak di Recorder BERBEDA dari master (master `1.6`, aplikasi `1.7`); di Yokogawa sama (`1.1`), tetapi karena kebetulan.

## 1. Ringkasan

| Workbook | Standar | Sensor | Titik | Baris budget | sha256 12 awal |
|---|---|---|---|---|---|
| Master Recorder (Graptech) | Temperature Recorder | Thermocouple Type K, dryblock A, No. 1 sampai 4 | 4 (0, 60, 100, 200 °C) | 12 dihitung, 12 dijumlah (`SUM(AC24:AD35)`) | `db5209443c4c` |
| Master Yokogawa K,N | Yokogawa | PRT PT100 No. 17, dryblock A | 2 (0 dan 35 °C) | 12 dihitung, 9 dijumlah (`SUM(AC24:AD32)`) | `78b6eb128650` |

Tes: `tests/Feature/Paritas/ParitasTidsTest.php`, 54 kasus (data-provider per titik dan per workbook dihitung satu kasus tiap data set; 1622 asersi). 3 kasus di grup `menunggu-keputusan-tm` (D1 satu, K dua). D2, D3, D4 dikunci tanpa grup itu karena arah dan angkanya sudah diputuskan lab 16 Sep 2026. Rincian kasus: 38 SAMA, 4 SELISIH diputuskan lab, 3 menunggu TM, 9 CATATAN atau HIPOTETIS. Tes tidak memakai database (tanpa `RefreshDatabase`). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan.

SAMA, dari pembacaan mentah yang sama dengan sel master, per titik: set point, rata-rata `J`, STDEV sampel `K`, indeks tabel `P`, koreksi meter `Q`, koreksi sensor `R`, standar terkoreksi `S`, rata-rata dan STDEV UUT, sel `SERTIFIKAT` Standard, UUT, Correction (nilai dan teks cetak, format sel); STDEV standar terbesar `M23`, indeks tertinggi `P37`, set point tertinggi `D56`, selisih titik es; baris budget Recorder `ketidakpastian_standar` (sel tetap `T30`), `inhomogenitas`, `drift_sensor`, `daya_baca`, `keterulangan`, `stabilitas`, `keseragaman`, `self_heating`, `interpolasi`, `drift_uut` dan seluruh 12 baris Yokogawa (ui, ci, vi); seluruh tabel koreksi dan U95 meter dan sensor per kanal (nilai terisi sama, sel kosong dan `#REF!` tidak punya nilai di aplikasi); drift meter dan sensor di tabel; dryblock A; pita CMC `0,86 / 1,4 / 3,1` dan pita yang dipilih set point tertinggi; k tercetak `2`; format U95 satu desimal.

## 2. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasTidsTest.php` atau `php artisan test --filter=ParitasTidsTest` (SQLite, satu proses, sekitar 8 detik). Perangkat bersama `tests/Concerns/MenegakkanParitas.php` tidak diubah.
- Fixture: `tests/Fixtures/paritas/tids.json`, kunci `sampel.recorder` dan `sampel.yokogawa`. Tiap nilai Excel membawa alamat sel (`SHEET!SEL`); pesan galat tes menyebut sel itu. Rantai direkonstruksi dari sel dasar oleh generator dan harus cocok dengan cache workbook: selisih relatif maksimum 1,92e-16 (Recorder, 150 perbandingan) dan 0 (Yokogawa, 130 perbandingan); k dan U selisih 0 terhadap cache.
- Dibangun `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-tids.py "<folder berisi dua workbook>" [recorder|yokogawa]` (satu proses per workbook; sampel yang tidak dibangun dipertahankan dari berkas yang ada). Sandi workbook hanya dari env `SIDIK_MASTER_SANDI`, dibuka di memori; tidak ditulis ke berkas mana pun. Generator hanya membaca sel angka dan teks rumus; sel identitas (pelanggan, alat, nomor, tanggal, teknisi, merk dan seri alat) tidak dibaca. Cakupan audit: Recorder 538 sel dibaca (266 rumus, 268 konstanta), Yokogawa 329 (175 rumus, 149 konstanta). Teks yang ada di fixture hanya alamat sel, kunci, nama jenis meter standar, tipe sensor dan huruf dryblock (nama kelompok dropdown yang dipakai aplikasi sendiri); sudah disapu.
- Teks cetak (`cetak.*.teks`) dihitung generator dari nilai sel dengan aturan tampilan Excel dan format sel `SERTIFIKAT`; bukan hasil render PDF. Tidak ada kolom Correction yang tercetak `-0.0` di kedua sampel (dikunci per titik).
- Titik panggil (tanpa HTTP): `TidsCalculator::hitungSesi()` (dipakai `TidsProfile::hitungPerGrup()`, jalur preview, simpan, `CalibrationValidator`, dan `HitungUlangSesi`), `TabelStandarTids` (publik) dan `TidsProfile::formatKolomSertifikat()` dengan `TataLetakSertifikat::formatAngka()` untuk angka cetak. Keluarga format cetak dikenali dari nomor seri sertifikat standar (`TabelStandarTids::KELUARGA_SERTIFIKAT`), dipasang lewat `Standard` tanpa database.
- Toleransi: batas baku `MenegakkanParitas` (relatif 1e-11, lantai mutlak 1e-12; k mutlak 1e-9; U relatif 1e-9; koreksi sertifikat lantai mutlak 1e-10 karena selisih dua angka puluhan sampai ratusan). Tidak ada toleransi yang dilebarkan untuk butir SELISIH.
- Kepekaan (dijalankan 2 Des 2026, fixture dipulihkan identik dengan `cmp`): dua nilai diubah (satu pembacaan standar Recorder titik 2 +0,5 dan uc Yokogawa ×1,001), 5 kasus merah.

## 3. Konflik

| # | Butir | Sel master | Master | Aplikasi | Status |
|---|---|---|---|---|---|
| D1 | U95 meter Recorder dari sel tetap | `PERHITUNGAN U95%!O24` = `Standar_Recorder!T30` (Type N, CH17, 0 °C) | 0,83, ui 0,415, untuk semua tipe sensor dan kanal | Meniru: 0,83. Tabel U95 recorder Type K di workbook yang sama 0,67 di semua kanal (ui 0,335) | DITIRU, menunggu TM: membetulkan menurunkan U |
| D2 | U95 sensor Recorder | `PERHITUNGAN U95%!O25` literal `0,14` (tanpa rujukan sel) | ui = 0,14 / 2 = 0,07 | Dari tabel termokopel: 0,44 (sensor No. 3, indeks 200), ui 0,22. Tabel workbook yang sama juga 0,44 | SELISIH, diputuskan lab 16 Sep 2026, U naik. Dikunci `tids_recorder_sel_tetap` |
| D3 | Drift meter Recorder | `PERHITUNGAN U95%!N27` = `Standar_Recorder!AM9` (sel di tabel koreksi) | −0,2, ui = −0,1155 (negatif; kuadratnya tetap positif) | `Tabel_Drift_Recorder` Type K 0,5 (`AU9`), ui 0,2887 | SELISIH, diputuskan lab 16 Sep 2026, U naik |
| D4 | Yokogawa: sembilan dari dua belas baris | `PERHITUNGAN U95%!AC36` = `SUM(AC24:AD32)` | Self Heating, Interpolasi, Drift UUT dihitung dan ditampilkan, tidak dijumlah. uc 0,542065, v_eff 258,7971, k 1,969174, U 1,067420 | Dua belas baris dijumlah. uc 0,579935, v_eff 310,3250, k 1,967638, U 1,141102 | SELISIH, diputuskan lab 16 Sep 2026, U naik. Catatan audit `tids_tiga_komponen_dijumlah` |
| K | Faktor cakupan | `PERHITUNGAN U95%!AC39` | Polinomial atas v_eff tidak dipotong | Kuantil t-Student 0,975 eksak, v_eff tidak dipotong (`FLOOR_V_EFF` false) | SELISIH k di atas toleransi 1e-9 dan di bawah 1e-3 pada v_eff master. Tercetak SAMA (format `0`, `2`) |

D2 dan D3, dampak gabungan pada sampel Recorder. Master: uc 0,815980, v_eff 82,7819, k 1,989048, U 1,623024 (CMC pita 1,4 di bawahnya, jadi U hitung dilaporkan), tercetak `1.6`. Aplikasi: uc 0,882793, v_eff 110,3819, k 1,981689, U 1,749422, tercetak `1.7`. Angka cetak U95 sertifikat Recorder berubah karena dua keputusan lab itu. Tes mengunci sisi master, sisi aplikasi, dan buktinya: bila hanya dua baris itu diganti dengan ui master, uc dan v_eff aplikasi sama dengan master (dua belas baris, sisanya identik). Jadi selisih seluruhnya berasal dari D2 dan D3, bukan dari rantai lain. Catatan audit `tids_recorder_sel_tetap` dan `tids_recorder_standard_used_bergeser` hadir di sesi.

D4, dampak pada sampel Yokogawa. Tanpa tiga baris itu, uc dan v_eff aplikasi sama dengan master (diuji); dengan tiga baris U naik dari 1,0674 ke 1,1411. Kedua nilai tercetak `1.1`, jadi dampak cetak pada sampel nol dan itu kebetulan, bukan bukti rantainya sama.

D1, konteks. Sel `T30` milik blok Type N, padahal sampel memakai Type K; tabel di workbook yang sama berbunyi 0,67 untuk seluruh kolom Type K. Aplikasi meniru (`TidsCalculator::U95_METER_RECORDER_TETAP`), jadi baris ini SAMA dengan master, dan itu justru yang perlu diputuskan TM. Tes mengunci sel sumber, kedua nilai, dan bahwa membaca tabel akan menurunkan komponen ini. Lab D1.

K, konteks. Selisih k kecil dan baru terasa bila U hitung melewati CMC. Pada kedua sampel U hitung di atas CMC. Yang perlu diputuskan TM: polinomial atau kuantil eksak (versi parameter baru dan simulasi bila berubah).

Catatan (tanpa selisih angka cetak):

- Inhomogenitas Yokogawa: master `0,25% × MAX('INPUT DATA'!L33:L34) / 2`, dua sel set point pertama saja; aplikasi memakai set point tertinggi seluruh sesi. Pada sampel (dua titik, 0 dan 35) keduanya 35 °C, sama. HIPOTETIS (titik ketiga 100 °C, pembacaan rekaan): master tetap 35 (ui 0,025259), aplikasi 100 (ui 0,072169). Lab T2 sudah menanyakan.
- Repeatability memakai STDEV STANDAR terbesar (`M23`), bukan STDEV UUT. STDEV UUT dihitung dan tidak dipakai budget; keduanya diuji. Sensor yang dipakai tabel U95 mengikuti baris STDEV standar terbesar (Recorder sensor No. 3).
- Interpolasi (`O34`) adalah tautan luar `[n]Sheet2!$B$7`; nilai cache 0,19788162882115856 sama di kedua workbook, divisor 1. Diuji terhadap konstanta aplikasi. Lab T1.
- VLOOKUP U95 sensor Yokogawa tanpa argumen keempat (pencocokan perkiraan, titik terdekat di bawah). Pada sampel titik terpilih sama dengan indeks (25), jadi sama dengan pencocokan tepat aplikasi. Sel kosong dibaca VLOOKUP sebagai 0. Lihat T6 di lab.
- Tabel kosong dan `#REF!` (lab T6, baru): Yokogawa PRT No. 17 sensor koreksi dan U95 `#REF!` di 300 dan 400 °C, kosong di 500 sampai 1000; meter Yokogawa kosong di 900, 1000, 1200, 1400, 1700; Recorder meter kosong di 1200, sensor kosong di −20 dan 500 sampai 1000. Aplikasi tidak punya nilainya dan MENAHAN titik (`belum_dihitung`, alasan terbaca); master membaca kosong sebagai nol atau menyebar galat. Diuji untuk set point 300 dan 400 Yokogawa.
- Sel tetap Recorder `T30` dan daftar indeks: `B9:B24` Recorder tidak memuat 1200, padahal rentang VLOOKUP memuatnya (baris 1200 kosong). Tanpa efek di sampel.
- Pita CMC: master `IF` berlubang di 150 sampai 151 dan 400 sampai 401 (lab T3); aplikasi tidak meniru. Pita yang dipilih set point tertinggi sampel (200 dan 35) sama dengan master; CMC master `AC41` = 1,4 dan 0,86. Lantai CMC (`MAX(U, CMC)`) tidak aktif di sampel; dengan CMC rekaan 10 °C aplikasi melaporkan CMC dan menandai `sumber_u95` `cmc` (HIPOTETIS).
- Master Recorder tidak punya cabang PRT dan tidak punya Type N untuk sensor No. 1 dan 2 (lab T4); aplikasi menahan kombinasi itu.

## 4. Belum diuji

- Keluarga `constant` (tidak ada workbook sampel), tipe sensor Type N dan RTD di Recorder, dryblock B, sensor Recorder No. 5 sampai 20, titik di luar tabel dan peringatan jaraknya, dan set point di baris tabel yang kosong selain 300 dan 400 Yokogawa.
- Render PDF dan Excel sertifikat, tata letak halaman, nomor formulir, `TidsProfile::hitungPerGrup()`, `CalibrationValidator` dan `HitungUlangSesi` dengan sesi TIDS lengkap (dijaga `TidsMasterTest`, `TidsLembarKerjaTest`, bukan oleh berkas ini).
- Gate MySQL penuh: wajib sebelum modul disebut selesai.

## 5. Saklar parameter_metode (sapu paritas suhu, 8 Des 2026)

Aturan tetap pemilik 8 Des 2026: selisih karena keputusan metode atau keputusan lab sebelumnya menjadi saklar `parameter_metode`; bawaan = perilaku produksi sekarang, pilihan lain = ikut master, `penetapan` kosong. Tes: `ParitasTidsTest::test_saklar_*` (pilihan master = sel master untuk uc, v_eff, k, U).

- D1 (`tids.u95_meter_recorder`; bawaan `sel_tetap_master`, pilihan `tabel_per_tipe`). Pertanyaan TM: apakah sel tetap `T30` (0,83, milik blok Type N) benar dipakai untuk semua tipe sensor dan kanal Recorder, atau tabel U95 recorder per tipe dan kanal (Type K 0,67). Bawaan sama dengan master; memilih tabel MENURUNKAN U.
- D2 (`tids.u95_sensor_recorder`; bawaan `tabel`, pilihan `literal_master`). Pertanyaan TM: U95 sensor Recorder dari tabel termokopel (0,44, keputusan lab 16 Sep 2026) atau literal 0,14 di `O25`. Pilihan master menurunkan U (cetak sampel 1.7 menjadi 1.6 bersama D3).
- D3 (`tids.drift_meter_recorder`; bawaan `tabel`, pilihan `sel_koreksi_master`). Pertanyaan TM: drift meter dari `Tabel_Drift_Recorder` (0,5) atau sel `AM9` tabel koreksi (-0,2, ketidakpastian negatif). Pilihan master menurunkan U.
- D4 (`tids.tiga_komponen_yokogawa`; bawaan `dijumlah`, pilihan `tidak_dijumlah_master`). Pertanyaan TM: dua belas baris dijumlah (keputusan lab 16 Sep 2026) atau sembilan seperti `SUM(AC24:AD32)`. Pilihan master menurunkan U (1,1411 menjadi 1,0674; cetak sampel 1.1 sama).
- K memakai saklar bersama `suhu.algoritma_k` (kuantil eksak bawaan, `polinomial_master` pilihan; berlaku serentak untuk Termometer Gelas, Thermocouple, TIDS, TITS, Enclosure). Pertanyaan TM: polinomial `AC39` atau kuantil eksak.
