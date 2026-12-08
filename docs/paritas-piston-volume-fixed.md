# Paritas aplikasi lawan Excel: Piston Volume Fixed (Piston Pipette)

Dibuat 2 Des 2026 (cabang `feat/paritas-piston-o3b-2des`, satu commit per alat). Tidak ada kode aplikasi (`app/`) yang diubah. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Nomor konflik di sini `PVF-n`. Pertanyaan lab yang sudah ada (`docs/pertanyaan-lab-piston-volume.md`) tidak diulang, hanya ditunjuk; V-19 sampai V-21 ditambahkan oleh dokumen ini.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci perilaku sekarang, grup `menunggu-keputusan-tm`). **MENUNGGU** = aplikasi menyalin master dan paritas terjaga, tetapi rumus master dipertanyakan. **CATATAN** = kejanggalan yang ditiru atau tanpa efek angka cetak.

## 1. Ringkasan

Satu workbook master Fixed (Piston Pipette 10 mL, single stroke, neraca Analytical Balance), satu titik nominal 10 mL, sepuluh pemindahan, dua bacaan suhu air. sha256 12 awal `228991d12034`. Tes: `tests/Feature/Paritas/ParitasPistonVolumeFixedTest.php`, 13 kasus (358 asersi), 2 di grup `menunggu-keputusan-tm` (PVF-1, PVF-2). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan.

SAMA, dari nilai mentah yang sama dengan sel master: konstanta (resolusi dan U95 neraca, U95 termometer dan sensor, densitas anak timbangan, koefisien muai, CMC tabel, MPE tabel); massa per pemindahan, rata-rata, STDEV; suhu air (titik indeks, koreksi meter dan sensor, suhu terkoreksi, rata-rata); densitas udara dan densitas air (dua bacaan, rata-rata); V20 dan deviasinya; masukan budget (u massa, u suhu, selisih densitas air, acuan `J3:J8`); tujuh baris budget (U, pembagi, vi, ui, ci, ui x ci, kuadrat, pangkat empat per vi); uc, v_eff, k, U, lantai CMC; kedua mode hitung (master dan benar) yang memberi angka sama untuk Fixed; jalur produksi `hitungPerGrup()` (V20, error, koreksi tersimpan, uc, v_eff, k, U cetak) tanpa temuan sesi dan tanpa penyimpangan master terpicu; kondisi lingkungan Thermobarometer Lutron (suhu, kelembaban; tekanan tanpa U95); angka lingkungan tercetak; format sel dan teks cetak tabel hasil (Standard Value "10", Actual Volume "10.0312", Correction "0.0312", U95 "0.019", k "2").

SELISIH terukur: PVF-1 (U95 tekanan di sertifikat). MENUNGGU: PVF-2 (koefisien sensitivitas). Angka cetak tabel hasil sampel ini sama dengan master.

## 2. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasPistonVolumeFixedTest.php` (SQLite, satu proses, sekitar 7 detik). Perangkat bersama `tests/Concerns/MenegakkanParitas.php` dan `MenyiapkanAlatAnalitik.php` tidak diubah.
- Fixture: `tests/Fixtures/paritas/piston-volume-fixed.json`. Tiap nilai Excel membawa alamat sel; pesan galat tes menyebut sel itu. Rantai (massa, suhu terkoreksi, densitas, V20, tujuh komponen, uc, v_eff, k, U, lantai CMC) direkonstruksi dari sel dasar oleh generator dan harus cocok dengan cache workbook: selisih relatif maksimum 2,2e-16 (rantai) dan 2,2e-16 (k dan U); sel sertifikat 0.
- Dibangun `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-piston-volume-fixed.py "<folder berisi workbook>"`. Sandi workbook hanya dari env `SIDIK_MASTER_SANDI`, dibuka di memori; tidak ditulis ke berkas mana pun. Sel array formula tercatat: `H15`, `H16`, `H18`, `H49` (`PERHITUNGAN`). Fixture tanpa nama/alamat pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi (dipindai); label dropdown neraca ("Analytical Balance") dan thermohygro dipertahankan seperti pada fixture alat lain.
- Titik panggil (tanpa HTTP): `PistonVolumeCalculator::hitungSesi()` untuk tahap antara; `PistonPipetteProfile::hitungPerGrup()` lewat `CalibrationProfileRegistry` untuk angka akhir; `KondisiLingkungan::hitung()` untuk Lutron. Konstanta dibaca dari `TabelStandarPistonVolume` dan seeder thermohygro produksi.
- Angka cetak diuji lewat `TataLetakSertifikat::teksSel()`/`teksK()` dengan format sel dari profil; bukan render PDF penuh dan bukan render Excel asli.
- Toleransi: batas baku `MenegakkanParitas` (relatif 1e-11, lantai mutlak 1e-12; k mutlak 1e-9; U relatif 1e-9). Tidak ada toleransi yang dilebarkan untuk butir SELISIH. Kepekaan diperiksa dengan mengubah dua nilai di fixture (V20 `H63` dan U `I47` diketik pendek): empat tes merah, fixture dipulihkan identik (`cmp`).

## 3. Konflik

| # | Butir | Sel master | Master | Aplikasi | Status |
|---|---|---|---|---|---|
| PVF-1 | U95 tekanan di blok lingkungan sertifikat | `PERHITUNGAN!N18` = `DATABASE!J32`; tercetak di `SERTIFIKAT!X13` | Membaca kolom U95 KELEMBABAN Lutron (3): U95 tekanan 3,0016662, tercetak "3.0" | Kolom tekanan tabel Lutron (`DATABASE!N32` = 2): 2,0024984, tercetak "2.0" | SELISIH. Hanya baris lingkungan sertifikat; tidak masuk budget. Pertanyaan lab V-20 |
| PVF-2 | Koefisien sensitivitas bukan turunan V20 | `PERHITUNGAN U95%!H38`, `H40`, `H41` | `H38` −9,0381, `H40` −0,02239, `H41` −10,0536 | Menyalin master (paritas SAMA). Turunan beda hingga: −10,0786, −0,003016, −74,648 | MENUNGGU. Dengan turunan sebenarnya: uc 0,009222 → 0,008072, v_eff 31,9 → 19,4, k 2,0395 → 2,0930, U 0,018809 → 0,016894, cetak "0.019" → "0.017". Pertanyaan lab V-19 |

PVF-1, konteks. Rujukan salin-tempel dari baris kelembaban (`N16`); baris tekanan seharusnya membaca `DATABASE!N32`, yang Graduated baca dengan benar. `AGENTS.md` ("Master lab ditiru, bukan dibetulkan diam-diam"): kerusakan salin-tempel dihitung benar dan selisihnya ditulis. Tes mengunci kedua sisi: rumus master `=DATABASE!J32` dan nilainya sama dengan U95 kelembaban, aplikasi sama dengan `DATABASE!N32`, dan teks cetak "3.0" lawan "2.0". Yang perlu diputuskan TM: konfirmasi bahwa U95 tekanan sertifikat memang kolom tekanan.

PVF-2, konteks. Tiga dari tujuh koefisien (`H36`, `H37`, `H39`) memang turunan V20; `H40` membawa faktor `(T − 20)` milik turunan terhadap γ dan `H41` tidak membawanya, dan `H38` menyimpang 10,3%. Aplikasi menyalin master (komentar di `PistonVolumeCalculator`), jadi tidak ada selisih aplikasi lawan Excel. Yang perlu diputuskan TM: master dibetulkan atau ditiru. `H38` saja menggeser U ±7e-9 relatif tanpa efek cetak; `H40` dan `H41` yang menggeser U dan angka cetak. Bila dibetulkan: versi parameter baru dan simulasi (`AGENTS.md`, Olah data butir 3).

Catatan (tanpa selisih angka cetak):

- V-21, blok MPE tersembunyi: `SERTIFIKAT!AC6:AF12` (di luar area cetak) memuat MPE tabel 10 mL `AE10` = 60 µl, koreksi mutlak `AE11` = 31,193 µl, status `AD12` = "PASS". Tes memastikan MPE tabel aplikasi dan koreksi µl di jejak sama dengan master, dan aplikasi tidak menerbitkan vonis untuk Fixed (G-5, V-5). V-21 menanyakan apakah blok itu sah; bertentangan dengan V-5.
- V-16: pertanyaan itu menulis `k` dicetak penuh. Format `SERTIFIKAT!V23` `0` mencetak "2", dan aplikasi mencetak "2" dengan format sel yang sama. V-16 tidak disunting di sini.
- `SERTIFIKAT!V13`, `W13`, `Y13` memuat tautan luar `[7]` ke workbook lain (satuan dan ± baris tekanan); angkanya (`U13`, `X13`) tidak ikut. Tes tidak meniru tautan itu.
- `PERHITUNGAN U95%!D6` berlabel "Equipment Nominal - V20", sedangkan `SERTIFIKAT!S21` mencetak V20 − nominal (+0,0312). Aplikasi mencetak tanda master (`tandaKoreksiSertifikat() = -1`); koreksi tersimpan nominal − V20 (tes memeriksa kedua tanda).
- V-14: termometer Yokogawa jatuh tempo 12 Agt 2026 di tabel standar. Tes tidak mengisi `tanggal_kalibrasi`, jadi blokir kedaluwarsa tidak diuji; sesi dengan tanggal sesudahnya akan diblokir aplikasi.

## 4. Belum diuji

- Vonis PASS/FAIL: master Fixed hanya memuat blok tersembunyi V-21; aplikasi tidak memvonis Fixed.
- Hanya satu sampel: 10 mL, satu titik, satu neraca. Kapasitas lain, Dispensett (single/multi stroke), satuan µl, penguapan di atas nol (kertas tidak memungutnya, V-2), dan jumlah bacaan kumulatif selain sebelas tidak punya sampel master di fixture ini.
- Cabang tara-ulang (G-2, G-8) dan G-9 hanya ada di Graduated; Fixed tidak punya cabang itu.
- Pita CMC di celah dan di luar tabel (V-7): sampel 10 mL jatuh di pita tabel.
- Render PDF penuh dan Excel sertifikat.
- Gate MySQL penuh: wajib sebelum modul disebut selesai.

## Sapu paritas 8 Des 2026: Piston Pipette

**PVF-1 (saklar `piston_pipette.u95_tekanan_env`, kelas b).** Pertanyaan TM (V-20): U95 tekanan pada Env. Condition dibaca dari kolom tekanan thermobarometer (`kolom_tekanan`, bawaan, 2,0, tercetak `2.0`) atau dari kolom U95 kelembaban seperti `PERHITUNGAN!N18 = DATABASE!J32` (`kolom_kelembaban`, 3,0, tercetak `3.0`)? Tidak masuk budget. Pilihan master menaikkan U95 tercetak. PVF-2 tetap MENUNGGU (V-19): aplikasi menyalin master; turunan sebenarnya menurunkan U sehingga bukan saklar yang aman.
