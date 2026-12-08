# Paritas aplikasi lawan Excel: Enclosure (Oven, Furnace, Bath, Inkubator, Refrigerator)

Dibuat 2 Des 2026 (cabang `feat/paritas-piston-o3b-2des`, satu commit per alat). Tidak ada kode aplikasi (`app/`) yang diubah. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Nomor konflik di sini `ENC-n`. Pertanyaan lab yang sudah ada (`docs/pertanyaan-lab-enclosure.md` no. 3, 4, 5, 6) tidak diulang, hanya ditunjuk. Tidak ada pertanyaan lab baru.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci perilaku sekarang, grup `menunggu-keputusan-tm`). **MENUNGGU** = aplikasi menyalin master dan paritas terjaga, tetapi rumus master dipertanyakan. **CATATAN** = kejanggalan yang ditiru atau tanpa efek angka cetak. **HIPOTETIS** = perilaku di luar sampel master, dihitung dari rumus, tanpa angka master.

## 1. Ringkasan

Dua workbook master Enclosure, satu sampel per workbook, sembilan sensor per set point, lima pembacaan per sensor, indikator enclosure:

| Workbook | Set point | Titik | Budget | sha256 12 awal |
|---|---|---|---|---|
| Constant/Yokogawa, termokopel Type N | 15 / 35 / 75 / 100 °C | `yokogawa-sp1` sampai `sp4` | 11 komponen | `1633940b2dd9` |
| Recorder, termokopel Type K | 67 / 67 / 67 °C (tiga ulangan) | `recorder-sp1` sampai `sp3` | 10 komponen | `c39a81233fe2` |

Tes: `tests/Feature/Paritas/ParitasEnclosureTest.php`, 64 kasus (data-provider per titik dihitung satu kasus; 1495 asersi), 12 kasus di grup `menunggu-keputusan-tm` (ENC-1 tiga titik, ENC-2, ENC-3, ENC-4 tujuh titik). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan.

SAMA, dari nilai mentah yang sama dengan sel master, per titik: fixture utuh dan rekonstruksi rantai dari sel dasar cocok cache workbook; indeks tabel dan rata-rata terkoreksi tiap sensor (kecuali ENC-3); statistik `R40`, `R41` kestabilan, `R42` keseragaman, `R43` variasi keseluruhan (kecuali `R43` Recorder SP3, ENC-3), STDEV indikator; setiap baris budget (ci, vi, ui, ui x ci, kuadrat, pangkat empat per vi), kecuali baris di ENC-1 dan ENC-2; uc dan v_eff Yokogawa SP1, SP2, SP4; CMC dan U95 yang dilaporkan di semua tujuh titik (lantai CMC menang: Yokogawa 1,4 dan Recorder 1,5); catatan audit di jejak sesi menyebut penyimpangan master yang ditiru (`pembagi_drift_173`, `v_eff_tidak_dipotong`, `sensor_acuan`, `lantai_cmc`, `pembagi_pengulangan_sqrtsqrt3` untuk Recorder, `master_sp3_sel_kalibrator` untuk Yokogawa SP3).

SELISIH terukur: ENC-1 (uc, v_eff, k, U Recorder), ENC-2 (uc, v_eff, k, U Yokogawa SP3), ENC-3 (rata-rata terkoreksi, `R43`, v_eff, k, U Recorder SP3), ENC-4 (k dan U, semua titik). CATATAN: Jalur B (lab no. 4), bukan konflik angka cetak. Angka U95 yang tercetak di sertifikat sampel ini sama dengan master di ketujuh titik, karena U hitung selalu di bawah CMC.

## 2. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasEnclosureTest.php` (SQLite, satu proses, sekitar 16 detik). Perangkat bersama `tests/Concerns/MenegakkanParitas.php` tidak diubah.
- Fixture: `tests/Fixtures/paritas/enclosure.json`, kunci `sampel.yokogawa` dan `sampel.recorder`. Tiap nilai Excel membawa alamat sel (`SHEET!SEL`); pesan galat tes menyebut sel itu. Rantai direkonstruksi dari sel dasar oleh generator dan harus cocok dengan cache workbook: selisih relatif maksimum 3,2e-16 (Yokogawa, 544 perbandingan) dan 2,1e-16 (Recorder, 396 perbandingan); k dan U 0.
- Dibangun `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-enclosure.py "<folder berisi workbook>"`. Sandi workbook hanya dari env `SIDIK_MASTER_SANDI`, dibuka di memori; tidak ditulis ke berkas mana pun. Generator hanya membaca sel angka sampel dan teks rumus; sel identitas (pelanggan, alat, nomor, tanggal, teknisi, merk dan seri alat) tidak dibaca. Cakupan audit: Yokogawa 1394 sel dibaca (982 rumus, 340 konstanta), Recorder 1103 (793 rumus, 283 konstanta). Sel array formula dicatat di `audit_sel.sel_rumus_array` (Yokogawa `PERHITUNGAN FC!M` dan `O` baris 23 sampai 31, 50 sampai 58, 79 sampai 87, 108 sampai 116; Recorder `PERHITUNGAN FC!P` baris 23 sampai 31, 51 sampai 59, 79 sampai 87).
- Titik panggil (tanpa HTTP): `EnclosureCalculator::hitungSetpoint()`, satu-satunya jalur hitung untuk preview, simpan, `CalibrationValidator`, dan `HitungUlangSesi`.
- Dua jalur masukan. Jalur A (semua tes SAMA dan SELISIH): lima pembacaan per sensor persis seperti yang dibaca master di `PERHITUNGAN FC` (kolom `INPUT DATA` D, F, H, H, I; pembacaan ke-3 ganda, ke-5 tidak terbaca). Jalur B: grid `INPUT DATA` penuh (D, F, H, I, K), yang memicu catatan `peta_kolom_master_rusak`.
- Toleransi: batas baku `MenegakkanParitas` (relatif 1e-11, lantai mutlak 1e-12; k mutlak 1e-9; U relatif 1e-9). Tidak ada toleransi yang dilebarkan untuk butir SELISIH.
- Kepekaan (dijalankan 2 Des 2026, fixture dipulihkan identik dengan `cmp`): (1) uc Yokogawa SP1 diubah, 2 tes merah; (2) dua nilai diubah (rata-rata terkoreksi Recorder SP1 sensor 5 dan ui `drift_sensor` Yokogawa SP2), 3 tes merah.

## 3. Konflik

| # | Butir | Sel master | Master | Aplikasi | Status |
|---|---|---|---|---|---|
| ENC-1 | Pengulangan standar Recorder dibagi akar dua kali | `PERHITUNGAN U95%!U29`, `U50`, `U71` (`=N/SQRT(Q)`, `Q` = √3) | ui 0,01519671 (pembagi 3^0,25 = 1,31607). uc 0,5954350, v_eff 298,2547, k 1,967950, U 1,171786 (SP1, SP2) | ui 0,01154701 (N/√3). uc 0,595353 (turun 1,4e-4 relatif), v_eff 298,0968, k dan U ikut. Penyimpangan tercatat `pembagi_pengulangan_sqrtsqrt3` | SELISIH 24% di ui; tanpa efek angka cetak (U 1,17 di bawah CMC 1,5). Lab no. 3 |
| ENC-2 | Yokogawa SP3: U95 kalibrator membaca tabel drift | `PERHITUNGAN U95%!O75` | `VLOOKUP(...Tabel_Drift_Yokogawa...)` = 0,035, ui 0,0175. uc 0,623430, v_eff 1448,579, U 1,222921 | Tabel U95 kalibrator seperti SP1, SP2, SP4: ui 0,12. uc 0,634633 (1,8% lebih besar), v_eff 1540,23, U 1,2448. Tercatat `master_sp3_sel_kalibrator` | SELISIH di uc, v_eff, k, U; cetak sama (lantai CMC 1,4). Lab no. 5(a) |
| ENC-3 | Recorder SP3: koreksi sensor 1 sampai 4 jatuh ke nol, v_eff tidak menghitung tiga baris | `PERHITUNGAN FC!R79:R82`, `AC79:AC82`, `R99`; `PERHITUNGAN U95%!AG67:AG69`, `AC77`, `AC78` | Koreksi sensor 1 sampai 4 = 0 (sensor 5 sampai 9 = −0,08, dan seluruh sensor SP1 = −0,08). Rata-rata terkoreksi 67,112 / 67,622 / 68,842 / 67,838. `R43` 2,72. `AG67:AG69` kosong, jadi v_eff 1620,09 dan k 1,961426. U 1,167902 | Koreksi sensor −0,08 untuk semua sensor: rata-rata terkoreksi sensor 1 sampai 4 lebih rendah 0,08; `R43` 2,64 (sama dengan `R43` master SP1). v_eff 298,097 (semua baris dihitung), k 1,96795, U 1,1716 | SELISIH di rata-rata terkoreksi, `R43`, v_eff, k, U; cetak sama (lantai CMC 1,5). uc master SP3 sama dengan uc master SP1 (0,5954350). Lab no. 5(b) |
| ENC-4 | k master polinomial, aplikasi kuantil eksak | `PERHITUNGAN U95%!AC37`, `AC63`, `AC89`, `AC115` (Yokogawa SP1 sampai SP4); `AC36`, `AC57`, `AC78` (Recorder SP1 sampai SP3) | `=1.95996+2.37356/v+2.818745/v^2+2.546662/v^3+1.761829/v^4+0.245458/v^5+1.000764/v^6`, v = v_eff tidak dipotong | Kuantil t-Student 0,975 eksak pada v_eff yang sama, tidak dipotong (`FLOOR_V_EFF` false; catatan `v_eff_tidak_dipotong`). Master dikurangi eksak: Yokogawa −3,09e-6 sampai −3,11e-6 (relatif 1,57e-6 sampai 1,58e-6); Recorder SP1 dan SP2 +2,9e-7 (v_eff 298); Recorder SP3 −3,2e-6 (v_eff master 1620) | SELISIH di k dan U, di atas toleransi k 1e-9; cetak sama (U di bawah CMC di ketujuh titik, k tercetak format `0`). Lab no. 6 dan 9 |

ENC-1, konteks. `Q` di `U29` adalah `SQRT(3)` dan rumusnya `N/SQRT(Q)`: akar diambil dua kali. Master Constant/Yokogawa memakai √3 yang benar pada komponen yang sama. Kode aplikasi sekarang membagi dengan √3 dan menyimpan versi master di catatan audit (`PEMBAGI_PENGULANGAN_RECORDER_MASTER`); teks "yang dipakai sekarang" di lab no. 3 masih menyebut √(√3) dan perlu diselaraskan oleh pemilik dokumen itu. Tes mengunci sisi master (teks rumus, ui, pembagi), sisi aplikasi (N/√3), dan selisihnya: bila satu baris itu diganti dengan nilai master, uc aplikasi = uc master dan v_eff = rekonstruksi master dari semua baris. Yang perlu diputuskan TM: pembagi √3 atau √(√3).

ENC-2, konteks. Tiga set point lain membaca `U95_Yokogawa` (U95 kalibrator 0,24 dibagi 2 = 0,12). `O75` membaca `Tabel_Drift_Yokogawa`, rumus milik baris drift kalibrator. Bila baris ui diganti dengan nilai master 0,0175, uc dan v_eff aplikasi sama dengan master (diuji). Catatan audit aplikasi menyimpan `u_c_master` dan `u_c_sistem`; tes mengunci keduanya. Yang perlu diputuskan TM: konfirmasi `O75` salah sel dan master dibetulkan.

ENC-3, konteks. Pembacaan SP1 dan SP3 Recorder identik (diuji), jadi kedua set point seharusnya identik. Pada master SP3 koreksi sensor 1 sampai 4 dibaca 0, dan sel `AG` tiga baris (resolusi standar, drift kalibrator, drift sensor) kosong sehingga penyebut Welch-Satterthwaite memuat tujuh baris dan bukan sepuluh: v_eff = uc^4 / jumlah AG berisi = 1620,09, diuji. Aplikasi menghitung semua baris, jadi SP3 sama dengan SP1. Yang perlu diputuskan TM: konfirmasi blok SP3 rusak sel. Tidak ada angka cetak yang berubah di sampel ini.

ENC-4, konteks. Selisih k kecil dan hanya terasa bila U hitung melewati CMC; di sampel ini U selalu di bawah CMC. Tes mengunci rumus polinomial master, nilai master = polinomial atas v_eff master, `U` master = k x uc, dan jarak polinomial lawan kuantil eksak pada v_eff aplikasi (batas 1e-7 sampai 1e-5, diukur 2,9e-7 sampai 3,1e-6). Yang perlu diputuskan TM: polinomial atau kuantil eksak (versi parameter baru dan simulasi bila berubah).

Jalur B (lab no. 4), CATATAN. Master membaca kolom `[D, F, H, H, I]` pada baris termokopel, jadi pembacaan ke-3 ganda dan ke-5 tidak terbaca. Keputusan pemilik 15 Okt 2026: sistem memakai seluruh pembacaan dan mencatat versi master. Tes memberi grid penuh: `versi_master` pada catatan `peta_kolom_master_rusak` sama dengan sel master (R41, R42, R43, rata-rata terkoreksi tiap sensor, kecuali Recorder SP3 sensor 1 sampai 4 dan `R43`, ENC-3); `versi_sistem` dihitung ulang dari fixture (rata-rata kelima kolom + koreksi) dan sama. Statistik yang bergeser dari master bila kelima kolom dibaca dikunci per titik: Yokogawa SP1 keseragaman dan variasi keseluruhan, SP2 kestabilan, SP3 variasi keseluruhan, SP4 tidak ada; Recorder SP1, SP2, SP3 kestabilan dan variasi keseluruhan. Bila indeks tabel sebuah sensor bergeser pada grid penuh, tidak ada sel master pembanding untuk sensor itu dan cek independen dilewati; tes membatasinya sebagai syarat tertulis.

Catatan (tanpa selisih angka cetak):

- Lab no. 1: dua master punya struktur budget berbeda (Yokogawa 11 komponen, Recorder 10; radiasi 0,6 lawan 0,1; pembebanan 20% x deviasi maks lawan 0,1 konstan; konduksi panas hanya Yokogawa). Tes membandingkan tiap baris budget ke sel masing-masing workbook; tidak ada selisih kecuali ENC-1 dan ENC-2.
- Lab no. 2: pembagi drift kalibrator dan sensor `1,73` literal di kedua master. Aplikasi menirunya (`pembagi_drift_173`, diuji muncul di catatan audit); tiap baris drift sama dengan sel.
- Lab no. 13: sensor acuan keseragaman = sensor pertama; aplikasi mencatat `sensor_acuan` (diuji muncul).
- Lab no. 12, 14: batas kelengkapan grid dan format cetak tidak punya sampel di master; lihat §4.
- `R41` kestabilan = 0,5 x spread maksimum; `R42` dari deviasi sensor non-acuan terhadap acuan; `R43` = maksimum dikurangi minimum seluruh bacaan terkoreksi. Rumusnya terkunci di fixture dan direkonstruksi oleh generator (selisih ≤ 3,2e-16).
- Lantai CMC: `U95 dilaporkan = MAX(U hitung; CMC)`; di ketujuh titik CMC menang, jadi ENC-1 sampai ENC-4 tidak mengubah angka sertifikat sampel ini.

## 4. Belum diuji

- Kasus U hitung di atas CMC: ENC-1 sampai ENC-4 akan mengubah angka cetak di sesi seperti itu; tidak ada sampel master dan tidak ada angka acuan (HIPOTETIS).
- Hanya dua sampel: Incubator (Yokogawa Type N, empat set point) dan Oven (Recorder Type K, tiga set point 67 °C). Furnace, Bath, Refrigerator, tipe sensor lain, dan kalibrator lain tidak punya sampel di fixture ini.
- Batas kelengkapan grid (lab no. 12): jumlah pembacaan dan termokopel minimum, sel kosong, sensor dipakai ulang antar set point. Tidak ada contoh di master.
- Sertifikat: format cetak (lab no. 14), format sel `k` (`0`, tampil 2; lab no. 9), render PDF, dan render Excel sertifikat.
- PT100 (`#REF!` di 300 dan 400 °C, lab no. 7) dan masa berlaku standar Recorder (lab no. 8): tidak diuji; tes memanggil `EnclosureCalculator`, bukan profil, jadi pemeriksaan tabel standar dan blokir kedaluwarsa tidak terjangkau.
- Gate MySQL penuh: wajib sebelum modul disebut selesai.

## 5. Saklar parameter_metode (sapu paritas suhu, 8 Des 2026)

Bawaan = perilaku produksi sekarang, pilihan lain = ikut master, `penetapan` kosong. Tes: `ParitasEnclosureTest::test_saklar_master_enc_sama_excel_penuh` (Recorder SP1, SP2; Yokogawa SP1, SP3, SP4: uc, v_eff, k, U hitung = sel master). Berlaku untuk semua jenis enclosure (oven, inkubator, furnace, refrigerator, bath) karena satu `EnclosureCalculator`.

- ENC-1 (`enclosure.pembagi_pengulangan_recorder`; bawaan `akar_3`, pilihan `akar_ganda_master`). Pertanyaan TM: pengulangan standar budget Recorder dibagi akar 3 atau 3^1/4 (`U29 = N29/SQRT(Q29)`).
- ENC-2 (`enclosure.u95_kalibrator_sp3`; bawaan `tabel_u95`, pilihan `drift_master`). Pertanyaan TM: apakah `O75` (blok SET POINT 3 Yokogawa membaca `Tabel_Drift_Yokogawa`) salah sel. Berlaku untuk set point ke-3 saja (meniru posisi master); pilihan master menurunkan U. Turunannya B10-3 (Bath) ikut.
- ENC-4 memakai saklar bersama `suhu.algoritma_k` (lihat `docs/paritas-tids.md` bagian 5).
- ENC-3 (Recorder SP3: koreksi sensor 1 sampai 4 nol dan tiga baris `AG` kosong) TIDAK dibuat saklar: itu sel rusak khusus sampel, bukan aturan metode yang bisa dinyatakan untuk sesi lain. Pertanyaan TM: konfirmasi blok SP3 rusak sel.
