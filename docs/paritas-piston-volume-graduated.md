# Paritas aplikasi lawan Excel: Piston Volume Graduated (Buret Digital)

Dibuat 2 Des 2026 (cabang `feat/paritas-piston-o3b-2des`, satu commit per alat). Tidak ada kode aplikasi (`app/`) yang diubah. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Nomor konflik di sini `PVG-n`. Pertanyaan lab yang sudah ada (`docs/pertanyaan-lab-piston-volume.md`) tidak diulang, hanya ditunjuk; V-22 ditambahkan oleh dokumen ini dan V-19 diberi akibatnya pada Graduated. Pasangan Fixed: `docs/paritas-piston-volume-fixed.md`.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci perilaku sekarang, grup `menunggu-keputusan-tm`). **MENUNGGU** = aplikasi menyalin master dan paritas terjaga, tetapi rumus master dipertanyakan. **CATATAN** = kejanggalan yang ditiru atau tanpa efek angka cetak. **HIPOTETIS** = perilaku di luar sampel master, dihitung dari rumus, tanpa angka master.

## 1. Ringkasan

Satu workbook master Graduated (Buret Digital Hand Driven 50 mL, neraca Electronic Balance), tiga titik nominal 2 / 4 / 10 mL (MIN, MID, MAX), sepuluh pemindahan per titik, dua bacaan suhu air. sha256 12 awal `c09a6efdb172`. Tes: `tests/Feature/Paritas/ParitasPistonVolumeGraduatedTest.php`, 14 kasus (633 asersi), 3 di grup `menunggu-keputusan-tm` (PVG-1, PVG-2, PVG-3). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan.

SAMA, dari nilai mentah yang sama dengan sel master: konstanta (resolusi dan U95 neraca, U95 termometer dan sensor, densitas anak timbangan, koefisien muai, CMC tabel); pemilihan profil Buret Digital; massa per pemindahan, rata-rata, STDEV; suhu air (titik indeks, koreksi meter dan sensor, suhu terkoreksi, rata-rata); densitas udara dan densitas air; V20 dan deviasinya (mL dan µL) di tiga titik; masukan budget dan acuan `J3:J8`; tujuh baris budget (U, pembagi, vi, ui, ci, ui x ci, kuadrat, pangkat empat per vi); uc, v_eff, k, U, lantai CMC (dengan mode hitung yang meniru master, lihat PVG-3); jalur produksi `hitungPerGrup()` (V20, error, koreksi tersimpan, k, U cetak) tanpa temuan sesi dan tanpa penyimpangan master terpicu; kondisi lingkungan Thermobarometer Lutron (suhu, kelembaban, tekanan dengan U95); angka lingkungan tercetak; format sel dan teks cetak tabel hasil (Standard Value "2.00 / 4.00 / 10.00", Actual Volume "1.97 / 3.98 / 9.99", Correction "-0.03 / -0.02 / -0.01", U95 "0.02", k "2"); blok MPE tersembunyi (|koreksi| µL sama dengan master, MPE tabel, vonis usulan hanya di jejak).

SELISIH terukur: PVG-3 (uc dan v_eff, bukan angka cetak). MENUNGGU: PVG-2. CATATAN/HIPOTETIS: PVG-1. Angka cetak tabel hasil sampel ini sama dengan master.

## 2. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasPistonVolumeGraduatedTest.php` (SQLite, satu proses, sekitar 5 detik). Perangkat bersama `tests/Concerns/MenegakkanParitas.php` dan `MenyiapkanAlatAnalitik.php` tidak diubah.
- Fixture: `tests/Fixtures/paritas/piston-volume-graduated.json`. Tiap nilai Excel membawa alamat sel; pesan galat tes menyebut sel itu. Rantai direkonstruksi dari sel dasar oleh generator dan harus cocok dengan cache workbook: selisih relatif maksimum 8,3e-16 (rantai) dan 1,2e-15 (k dan U); sel sertifikat 0.
- Dibangun `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-piston-volume-graduated.py "<folder berisi workbook>"`. Sandi workbook hanya dari env `SIDIK_MASTER_SANDI`, dibuka di memori; tidak ditulis ke berkas mana pun. Generator hanya membaca sel angka sampel; sel identitas (pelanggan, alat, nomor, tanggal, teknisi) tidak dibaca. Sel array formula tercatat: `PERHITUNGAN!H16`, `H17`, `H19`, `H62`, `J62`, `L62` dan `SERTIFIKAT!AM9`, `AM17`, `AM23`. Label dropdown neraca ("Electronic Balance Fujitsu") dan thermohygro dipertahankan seperti pada fixture alat lain. Generator berhenti bila sampel memicu cabang tara-ulang (G-2, G-8), kolom `+ME` terisi, atau neraca bukan yang dimodelkan.
- Titik panggil (tanpa HTTP): `PistonVolumeCalculator::hitungSesi()` untuk tahap antara; `BuretDigitalProfile::hitungPerGrup()` lewat `CalibrationProfileRegistry` (tiga grup titik) untuk angka akhir; `KondisiLingkungan::hitung()` untuk Lutron. Konstanta dibaca dari `TabelStandarPistonVolume` dan seeder thermohygro produksi.
- Angka cetak diuji lewat `TataLetakSertifikat::teksSel()`/`teksK()` dengan format sel dari profil; bukan render PDF penuh dan bukan render Excel asli.
- Toleransi: batas baku `MenegakkanParitas` (relatif 1e-11, lantai mutlak 1e-12; k mutlak 1e-9; U relatif 1e-9). Tidak ada toleransi yang dilebarkan untuk butir SELISIH. Kepekaan diperiksa dengan mengubah dua nilai di fixture; hasilnya di laporan commit, fixture dipulihkan identik (`cmp`).

## 3. Konflik

| # | Butir | Sel master | Master | Aplikasi | Status |
|---|---|---|---|---|---|
| PVG-1 | Indeks dan koreksi tekanan mencocokkan kelembaban | `PERHITUNGAN!H19`, `I19` | `INDEX(DATABASE!K32:K40, MATCH(MIN(ABS(K32:K40-G17)),…))`: `G17` = rata-rata kelembaban (55,5), bukan `G19` (tekanan). Semua `K32:K40` di atas 900, jadi selalu baris pertama (931 hPa, koreksi 1,0) | Mencocokkan tekanan. Sampel 933,15 hPa: 931 / 1,0, sama dengan master. Di 945 hPa: 941,1 / 1,1 lawan master 931 / 1,0 | CATATAN, HIPOTETIS. Sampel SAMA; `I19` dan `M19` tidak masuk budget maupun angka cetak. Pertanyaan lab V-22 |
| PVG-2 | Koefisien sensitivitas bukan turunan V20 | `PERHITUNGAN U95%!H38`, `H40`, `H41` | `H38` −8,99715, `H40` −0,0161372, `H41` −10,00753 | Menyalin master (paritas SAMA). Turunan beda hingga di `J3:J8`: −10,03305, −0,00300226, −53,79079 | MENUNGGU. Dengan turunan sebenarnya: uc 4,8327e-3 → 3,9868e-3, v_eff 42,75 → 21,88, k 2,01808 → 2,07961, U 9,7528e-3 → 8,2911e-3; keduanya di bawah lantai CMC 0,023, cetak "0.02" tetap. Pertanyaan lab V-19 |
| PVG-3 | `P87` salah kurung menggeser uc dan v_eff | `PERHITUNGAN!P87` = `(SQRT(P86^2)+(H87^2))` | 1,000226e-6 (`I44` uc 4,832709e-3, `I45` v_eff 42,7518) | 1,506852e-5 (mode benar, yang diterbitkan): uc 4,833340e-3, v_eff 42,7741; k sama (`floor(v_eff)` = 42), U 9,7541e-3, cetak "0.02" | SELISIH uc 1,3e-4 relatif dan v_eff 5e-4 relatif; tanpa efek angka cetak. Pertanyaan lab V-9 |

PVG-1, konteks. Rujukan `G17` di `H19` menunjuk baris kelembaban, bukan baris tekanan (`G19`); tampaknya salin-tempel. `N19` membaca kolom tekanan yang benar (`DATABASE!N32`), jadi U95 tekanan sertifikat sama dengan aplikasi (tidak seperti PVF-1 di Fixed). Tes mengunci teks rumus master, kesamaan di sampel, dan perilaku aplikasi di 945 hPa. Yang perlu diputuskan TM: konfirmasi bahwa baris tekanan memang mencocokkan tekanan; bila master dibetulkan tidak ada angka cetak sampel yang bergeser.

PVG-2, konteks. Tiga dari tujuh koefisien (`H36`, `H37`, `H39`) memang turunan V20; `H38` menyimpang 10,3%, `H40` membawa faktor `(T − 20)` yang milik turunan terhadap γ (rasio 5,375 = T − 20) dan `H41` menyimpang 81%. Aplikasi menyalin master (komentar di `PistonVolumeCalculator`), jadi tidak ada selisih aplikasi lawan Excel. Yang perlu diputuskan TM: master dibetulkan atau ditiru. Pada Graduated U di bawah lantai CMC dengan kedua versi, jadi angka cetak tidak berubah. Bila dibetulkan: versi parameter baru dan simulasi (`AGENTS.md`, Olah data butir 3).

PVG-3, konteks. Aplikasi menerbitkan U densitas air yang dihitung benar (V-9, keputusan 28 Sep 2026); jejak sesi membawa angka yang meniru master (`versi_master`). Tes budget memakai mode master dan sama dengan sel; tes PVG-3 mengunci kedua nilai `P87` dan selisih uc dan v_eff. Porsi baris densitas air 1,2e-4 % dari jumlah (ui x ci)² di master, jadi U tetap di bawah lantai CMC pada kedua mode. V-9 memutuskan apakah master dibetulkan.

Catatan (tanpa selisih angka cetak):

- V-6, blok MPE tersembunyi: `SERTIFIKAT!AC6:AF26` (di luar area cetak). Kunci pencarian `$AI$9`, `$AE$17`, `$AE$23` menunjuk sel kosong (indeks sebenarnya di `AM9`, `AM17`, `AM23` = 2, 5, 10; nominal 4 mL dibulatkan ke 5), jadi MPE `AE10` dan status `AD12` bernilai `#N/A` di tiga blok. `AE11` (|koreksi| µL) tetap terhitung dan sama dengan |V20 − nominal| aplikasi. Aplikasi mencari MPE tabel Buret Digital Hand Driven dari nominal titik (2 mL: 10 µL, 10 mL: 30 µL; 4 mL tidak ada di tabel, vonis ditahan dengan alasan "hubungi Technical Manager"). Vonis usulan hanya di jejak (`diterbitkan` false): simple MIN "NOT PASS", MAX "PASS"; guarded keduanya "FAIL". Tes mengunci ini; vonis tidak diterbitkan sampai TM menjawab V-6.
- V-16: `SERTIFIKAT!V25` berformat `0` mencetak k "2"; aplikasi mencetak "2" dengan format sel yang sama.
- Cabang tara-ulang (G-2, G-8): total pemindahan sampel 19,67 / 39,74 / 99,67 g, jadi tidak ada cabang yang terpicu; `penyimpanganTerpicu` kosong dan tidak ada titik ditahan. MIN (19,67 g) hanya 0,33 g di bawah ambang m7 20 g. Tes mengunci teks rumus dan ambangnya.
- V-14: termometer Yokogawa jatuh tempo 12 Agt 2026 di tabel standar. Tes tidak mengisi `tanggal_kalibrasi`, jadi blokir kedaluwarsa tidak diuji; sesi dengan tanggal sesudahnya akan diblokir aplikasi.
- `SERTIFIKAT!Q24` (U95, angka) ada di fixture; sel identitas di `INPUT DATA` dan `SERTIFIKAT` tidak dibaca.

## 4. Belum diuji

- Vonis PASS/FAIL: master Graduated mencetak `#N/A` di blok MPE (V-6); aplikasi tidak memvonis.
- Hanya satu sampel: Buret Digital Hand Driven 50 mL, tiga titik, satu neraca. Motor Driven, kapasitas lain, satuan µl, penguapan di atas nol (kertas tidak memungutnya, V-2), dan jumlah bacaan kumulatif selain sebelas tidak punya sampel master di fixture ini.
- Cabang tara-ulang master yang terpicu (G-2, G-8; V-11, V-12): HIPOTETIS, tidak ada sampel master dan tidak ada angka acuan.
- Kolom koreksi massa `+ME` (`PERHITUNGAN!H52`, `J52`, `L52`): kosong di sampel; aplikasi tidak punya masukan itu.
- Pita CMC di celah dan di luar tabel (V-7): sampel 50 mL jatuh di pita tabel.
- Render PDF penuh dan Excel sertifikat.
- Gate MySQL penuh: wajib sebelum modul disebut selesai.
