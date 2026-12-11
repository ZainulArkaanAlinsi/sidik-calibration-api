# Paritas aplikasi lawan Excel: Volumetric Fixed (Labu Ukur dan Pipet Volume, Rev.7)

Dibuat 1 Des 2026 (cabang `feat/paritas-viscometer-o3-2des`, satu commit per alat). Tidak ada kode aplikasi (`app/`) yang diubah. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Pola dan label sama dengan `docs/paritas-batch7.md` dan `docs/paritas-viscometer.md`; nomor konflik di sini `VF-n`. Pertanyaan lab yang sudah ada (`docs/pertanyaan-lab-volumetric.md`) tidak diulang, hanya ditunjuk.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci perilaku sekarang, penanda `SELISIH VF-n`, grup `menunggu-keputusan-tm`). **CATATAN** = kejanggalan master yang ditiru atau tidak berefek angka, sudah punya pertanyaan lab.

## 1. Ringkasan

Tujuh workbook master Fixed Rev.7 (Labu Ukur 200, 250, 500 mL; Pipet Volume 0,5, 2, 3, 4 mL), masing-masing satu titik, tiga ulangan massa, enam pembacaan suhu air. sha256 12 awal: LU-200-1 `39ed916e3ed7`, LU-250-1 `cd3738028980`, LU-500-1 `5ce9b5a303d6`, PV-0.5 `e886596b32ee`, PV-2 `c824ec3ad91a`, PV-3 `e69b91d022bc`, PV-4 `a881384ba548`. Tes: `tests/Feature/Paritas/ParitasVolumetrikFixedTest.php`, 66 kasus (2199 asersi), 1 di grup `menunggu-keputusan-tm` (VF-1).

SAMA di ketujuh sampel, tahap demi tahap dari nilai mentah yang sama dengan sel master: konstanta (resolusi dan stdev neraca terpilih, U95 termometer dan sensor, diameter meniskus, nominal terindeks, CMC tabel dan CMC di `calibration_capabilities` hasil seeder produksi); massa rata-rata, enam suhu terkoreksi, suhu rata-rata, `O35`/`P35` dan rentang suhu, densitas udara, densitas anak timbangan, koefisien muai, densitas air tiga ulangan dan rata-ratanya, V20 dan deviasi; tujuh baris budget (U, pembagi, vi, ui, ci, ui x ci, kuadrat, pangkat empat per vi) plus u massa, u suhu, u meniskus; jumlah, uc, v_eff, k, U; jalur produksi `hitungPerGrup()` (V20, error, koreksi tersimpan, uc, v_eff, k, U cetak = MAX(U, CMC)); kondisi lingkungan Thermobarometer Lutron (suhu, kelembaban, tekanan: rata-rata, titik koreksi, koreksi, delta, U95 standar, U95 sertifikat) dan teks lingkungan yang tercetak; angka cetak dengan format sel master (Standard Value, UUT, Correction, U95, k).

SELISIH terukur: VF-1 (format cetak). Tidak ada selisih angka hitung: semua nilai V20, budget, uc, v_eff, k, U, dan CMC sama.

## 2. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasVolumetrikFixedTest.php` (SQLite, satu proses, sekitar 50 detik). Gate MySQL penuh BELUM dijalankan di sini; CI yang menjalankan. Perangkat bersama: `tests/Concerns/MenegakkanParitas.php` dan `MenyiapkanAlatAnalitik.php` (tidak diubah).
- Fixture: `tests/Fixtures/paritas/volumetrik-fixed.json`. Tiap nilai Excel membawa alamat sel (`PERHITUNGAN U95%!I47`, `SERTIFIKAT!S21`, dst.); pesan galat tes menyebut sel itu. Rantai (rata-rata massa, suhu terkoreksi, densitas, V20, komponen, uc, v_eff, k, U, lantai CMC) direkonstruksi dari sel dasar oleh generator dan harus cocok dengan cache workbook: selisih relatif maksimum 2,25e-14 untuk rantai dan 3,06e-11 untuk k dan U (TINV Excel lawan scipy; gerbang 1e-9 hanya untuk kelompok k dan U, sisanya 1e-11).
- Dibangun `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-volumetrik-fixed.py "<folder berisi workbook>"`. Sandi workbook hanya dari env `SIDIK_MASTER_SANDI`, dibuka di memori; tidak ditulis ke berkas mana pun. Sel array formula dikenali (`ArrayFormula.text`) dan tercatat `rumus: true`. Fixture tanpa nama/alamat pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi (dipindai).
- Titik panggil (tanpa HTTP): `VolumetricGlasswareCalculator::hitungSesi()` dengan `parameterRev7()` untuk tahap antara; `VolumetricGlasswareProfile::hitungPerGrup()` lewat profil dari `CalibrationProfileRegistry` (`LabuUkurProfile`, `PipetVolumeProfile`) untuk angka akhir dan CMC; `KondisiLingkungan::hitung()` untuk suhu, kelembaban, dan tekanan Lutron. Konstanta dibaca dari seeder produksi (`CalibrationCapabilitySeeder`, `ThermohygroSeeder`) dan `TabelStandarVolumetric`, bukan diketik ulang.
- Angka cetak diuji lewat `TataLetakSertifikat::teksSel()`/`teksK()` dengan `Angka` yang sama dengan `CertificateSnapshotBuilder`; format sel workbook dibaca dari fixture. Bukan render PDF penuh dan bukan render Excel asli.
- Toleransi: batas baku `MenegakkanParitas` (relatif 1e-11, lantai mutlak 1e-12; k mutlak 1e-9; U relatif 1e-9). Tidak ada toleransi yang dilebarkan untuk butir SELISIH. Kepekaan tes diperiksa dengan mengubah satu nilai V20 di fixture sebesar 1e-5: dua tes merah (V20 sampel itu di tahap antara dan di jalur produksi), fixture dipulihkan identik.

## 3. Konflik

| # | Butir | Sel master | Master | Aplikasi | Status |
|---|---|---|---|---|---|
| VF-1 | Format sel cetak tabel hasil | `SERTIFIKAT!E21`, `N21`, `S21`, `Q22`, `V23` (format per alat, salinan Rev.7) | Labu Ukur `0.00`/`0.00`/`0.00`/`0.000`; PV 0,5 dan 3 mL `0.000`/`0.000`/`0.000`/`0.0000`; PV 2 mL `0.00`/`0.00`/`0.00`/`0.0000`; PV 4 mL `0.0000` di empat kolom; `k` `0`. Contoh Labu 200 mL: `200.00 | 199.85 | -0.15 | 0.044 | 2` | Satu format tetap `0.0`/`0.0000`/`0.0000`/`0.0000`/`0` (`FixedVolumetricGlasswareProfile::formatKolomSertifikat()`). Labu 200 mL: `200.0 | 199.8513 | -0.1487 | 0.0440 | 2` | SELISIH. Nilai sama (tes format sel master lulus di tujuh sampel); beda jumlah desimal tercetak. Tabel master/aplikasi per sampel dikunci di tes |

VF-1, konteks. Format tetap itu keputusan commit `6cda2c3d` (K-50-15, "master 143 menang": desimal per salinan Rev.7 dibuang supaya layar HP, peringatan digit cetak, dan sertifikat seragam). `docs/pertanyaan-lab-volumetric.md` butir 21 masih menulis sikap lama ("ikut workbook per nominal, `PipetVolumeProfile::desimalSertifikatTitik()`"), padahal kait itu sudah tidak ada di kode. Yang perlu diputuskan TM: sertifikat Fixed mengikuti format master 143 (sekarang) atau format per alat Rev.7 (workbook yang dipakai lab sehari-hari). K-50-15 menyatakan sertifikat persis lembar `SERTIFIKAT` master alatnya; kedua master (143 dan salinan Rev.7) memuat format berbeda untuk alat yang sama.

Catatan (tidak ada selisih angka; semuanya sudah punya pertanyaan lab, tidak ditanyakan ulang):

- Pertanyaan 8, rujukan meleset: `PERHITUNGAN U95%!C17` untuk neraca Fujitsu menunjuk `DATABASE!AE20` (baris Excellent), bukan `AE21`. Nilai kedua baris 0, jadi `Urepeat` 0 di tiga Labu Ukur; aplikasi memakai stdev neraca terpilih. Tes mengunci rumus C17 dan nilai 0.
- Pertanyaan 11, label Correction: `PERHITUNGAN U95%!C6:D6` berlabel "Equipment Nominal - V20", sedangkan `SERTIFIKAT!S21` mencetak V20 - nominal (LU-200-1: -0,1487). Aplikasi mencetak tanda master (`tandaKoreksiSertifikat() = -1`); koreksi tersimpan nominal - V20.
- Pertanyaan 14, `H40`/`J40` diketik 25,5 (ρ air ulangan 1 dan 2): ditiru, tes memakai nilai itu dan membandingkan tiga densitas air.
- Pertanyaan 15, `O35 = MAX(H39:L39)` berhenti sebelum `M39`, sedangkan `P35 = MIN(H39:M39)`: ditiru; tes mengunci teks rumus dan rentang `O35 - P35`.
- Pertanyaan 19, berkas "Pipet Ukur" berisi Pipet Volume (`INPUT DATA!E6` = 5): profil dipilih `PipetVolumeProfile`; tes memastikan pemilihan profil.
- Pertanyaan 22, tekanan tercetak tanpa koreksi thermobarometer: tes mengunci rata-rata bacaan (format `0`) dan U95 tekanan (format `0.0`).
- Pertanyaan 13, nominal di luar lampiran: PV 3 mL memakai pita 2 mL (CMC 0,0034) dan PV 4 mL memakai pita 5 mL (CMC 0,0039), sama di master (`MATCH(MIN(ABS(...)))`) dan aplikasi (`nominalTerindeks`).

## 4. Belum diuji

- Vonis PASS/FAIL terhadap toleransi: master tidak menghitungnya di lembar ini, jadi tidak ada sel pembanding.
- Peringatan angka cetak bergeser (`peringatanSuhuMenggeserCetak`, `peringatanO35MenggeserCetak`): bukan angka master, tidak ada di fixture; ada di `tests/Feature/VolumetrikRev7AlurTest.php` dan `VolumetrikEnamSuhuAirTest.php`.
- Mode "Awal saja" suhu air (pertanyaan 16) dan sesi tiga bacaan suhu: fixture hanya enam bacaan.
- Nominal lain di luar tujuh sampel, kelas B, dan neraca Excellent (Fixed): tabel dibaca dari seeder, tetapi tidak ada sampel master.
- Rev.6 / master 2026 Fixed (tanpa salinan Rev.7): bukan bagian fixture ini.
- Gelas Ukur (Graduated), Piston, Enclosure, TIDS/TITS: fixture terpisah.
- Render PDF penuh dan Excel sertifikat; kunci perubahan dengan `tests/Unit/VolumetrikRev7WorkbookTest.php` (tujuh kasus tersemat, tidak disentuh di sini).
- Gate MySQL penuh: wajib sebelum modul disebut selesai.

## Sapu paritas 8 Des 2026: Volumetric Fixed

**VF-1 (saklar `volumetrik_fixed.format_cetak`, kelas b).** Pertanyaan TM: tabel hasil sertifikat Labu Ukur dan Pipet Volume memakai satu format tetap master 143 (`tetap_143`, bawaan; Labu 200 mL `200.0 | 199.8513 | -0.1487 | 0.0440 | 2`) atau format sel per alat salinan Rev.7 (`per_alat_rev7`; `200.00 | 199.85 | -0.15 | 0.044 | 2`)? Dua master memuat format berbeda untuk alat yang sama (K-50-15 "persis master"), jadi bukan bug aplikasi. Pilihan `per_alat_rev7` hanya mengubah cetak (tujuh sampel = teks Excel); nominal Pipet Volume tanpa sampel master dan Picnometer tetap format tetap; peringatan angka cetak bergeser masih memakai desimal bawaan. Tes: `ParitasVolumetrikFixedTest::test_saklar_vf1_*`.

## Paritas 48 profil (10 Des 2026): saklar rumus V20

`VolumetricGlasswareCalculator::v20` menyalin `PERHITUNGAN!H60`: suku muai kaca `gamma(t-20)` bersarang di suku daya apung `1 - (rho_udara/rho_AT)(1 - gamma dt)`, jadi hampir hilang dibanding ISO 4787 `(1 - rho_udara/rho_AT)[1 - gamma dt]`. Docblock lama ("~0,0001 mL") keliru: Labu 200 mL (LU-200-1, m 199,028 g, 25,56 C, gamma 1e-5) master 199,85125 mL lawan ISO 199,84014 mL = 0,0111 mL (25 % dari U cetak 0,044 mL; 0,028 mL pada 500 mL). Sekarang saklar `volumetrik.rumus_v20`: `master_h60` (BAWAAN, ikut master, perilaku produksi tak berubah) atau `iso_4787`; berlaku untuk Labu Ukur, Pipet Volume, Picnometer, Buret, Gelas Ukur, Pipet Ukur (satu kalkulator). Master tampak salah fisika; keputusan ISO menunggu TM lewat Studio. Tes: `test_saklar_rumus_v20_*` (`ParitasVolumetrikFixedTest`, `ParitasVolumetrikGraduatedTest`).
