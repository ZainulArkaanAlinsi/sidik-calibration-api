# Paritas aplikasi lawan Excel: batch 9B (Flowmeter Totalizer, Flowmeter Flowrate, Anak Timbangan)

Dibuat 3 Des 2026 (cabang `feat/paritas-batch9b`, dari `origin/main` 70fa8ae3). Tidak ada kode aplikasi (`app/`) yang diubah, tidak ada rumus produksi yang disentuh, tidak ada env, Render, atau database produksi yang dipakai. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Pola dan istilah sama dengan `docs/paritas-batch8.md`. Nomor selisih batch ini `B9B-n`; butir yang menunggu keputusan diberi nama pendek (`M-...`) di dalam satu alat.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda yang TERUKUR dari sel Excel (konflik bernomor `B9B-n`; tes mengunci KEDUA sisi, angka master dan perilaku aplikasi sekarang, dan berada di grup `menunggu-keputusan-tm`). **MENUNGGU** = butuh keputusan orang atau bukti yang belum ada; tes MENUNGGU mencatat apa yang teramati, bukan memutuskannya. Status "TERBUKTI" per alat BUKAN diputuskan di sini.

Hitungan di tabel adalah jumlah KASUS TES per label (satu tes = satu `test_*`), bukan jumlah sel; jumlah pernyataan (assertion) ada di kolom terpisah. Tes tanpa `Group` `menunggu-keputusan-tm` dihitung SAMA.

## 1. Ringkasan

| Alat | Hasil | Kasus tes / pernyataan | SAMA | SELISIH | MENUNGGU |
|---|---|---|---|---|---|
| Flowmeter Ultrasonic Totalizer (2 titik, 1000-1900 L) | geometri, pita CMC, hulu, budget (kecuali suhu fluida), agregat GUM dari komponen master, jalur produksi, format sel dan angka cetak SAMA; 3 selisih | 14 / 646 | 10 | 3 (B9B-1, B9B-2, B9B-3) | 1 (kode metode) |
| Flowmeter Ultrasonic Flowrate (2 titik, 100-300 Lpm) | idem; B9B-2 tidak berlaku; satu titik tercetak beda karena lantai CMC | 15 / 694 | 11 | 2 (B9B-1, B9B-3) | 2 (kode metode, pembagi `cross_sectional_area`) |
| Anak Timbangan, UUT kelas F1 dan standar kelas E2 (set "1 mg-500 g" menurut nama workbook; sesi contoh 20 titik, 5 mg sampai 200 g, 15 nominal unik, 1 lembar) | 14 dari 20 titik dihitung master dan aplikasi, semuanya SAMA (lingkungan, kerapatan udara, neraca, keping, rantai, enam komponen budget, uc, veff, k, U95, angka cetak); 6 titik dihentikan aplikasi; 4 selisih | 17 / 2384 | 11 | 4 (B9B-4, B9B-5, B9B-6, B9B-7) | 2 (rumus `b` titik 2-3 dan 4; `b` titik >= 5) |

Angka CETAK:

- **Flowmeter:** angka cetak sama dengan master di semua kolom KECUALI yang tercatat: Totalizer titik 2 standar `1883.86` (master) lawan `1883.88` (aplikasi) dan koreksi `-18.91` lawan `-18.89` (B9B-2); Flowrate titik 2 U95 relatif `1.0` (master) lawan `1.2` (aplikasi) (B9B-3). k tercetak `2` di kedua sisi.
- **Anak Timbangan:** untuk 14 titik yang dihitung, nilai Conventional Mass, Uncertainty (mg), dan k tercetak sama persis dengan teks master; Nominal sama kecuali bintang titik 3 (B9B-7). Titik 4-8 tercetak `#VALUE!` di master dan ditahan aplikasi (B9B-4); titik 17 tercetak `5.5002` dan `0.12` di master dan ditahan aplikasi (B9B-5).

Batas: satu sesi contoh (satu workbook) per alat. Tiap bagian di bawah menyebut apa yang TIDAK dibuktikan oleh satu sesi itu.

## 2. Cara membaca, menjalankan, dan menghasilkan ulang

- Tes: `tests/Feature/Paritas/ParitasFlowmeterTotalizerTest.php`, `ParitasFlowmeterFlowrateTest.php`, `ParitasAnakTimbanganTest.php`. Dua tes Flowmeter berbagi trait `tests/Concerns/MenegakkanParitasFlowmeter.php` (13 tes yang sama di kedua alat; kelas alat memegang yang khas). Perangkat dasar tetap `tests/Concerns/MenegakkanParitas.php` (tidak diubah).
- Jalankan satu berkas: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasAnakTimbanganTest.php` (SQLite; `php artisan test` menggantung di mesin kerja). Hasil terakhir: Totalizer 14 lulus / 646 pernyataan, Flowrate 15 / 694, Anak Timbangan 17 / 2384. Hanya butir SELISIH dan MENUNGGU: `--group menunggu-keputusan-tm`. **Gate MySQL penuh (3 jam) BELUM dijalankan dan tetap wajib sebelum modul disebut selesai**; CI menjalankan shard SQLite dan MySQL.
- Fixture: `tests/Fixtures/paritas/flowmeter-totalizer.json`, `flowmeter-flowrate.json`, `anak-timbangan.json`. Tiap nilai Excel membawa alamat sel (`SHEET!SEL`); pesan galat tes menyebut sel itu. Fixture disapu sebelum `git add`: tanpa nama atau alamat pelanggan, nomor seri alat, nomor sertifikat, nomor order, nama teknisi, nomor seri neraca lab, teks ketertelusuran, atau nama berkas workbook Anak Timbangan. Sel-sel itu sengaja tidak dibaca generator.
- Workbook (`Downloads\EXEL CALIBRATION SIDIK\` untuk dua Flowmeter, `.xlsm` bersandi; sandi hanya di memori lewat env `SIDIK_MASTER_SANDI`, tidak ditulis ke berkas mana pun). Anak Timbangan: satu `.xlsx` di folder `Downloads` tanpa sandi. Hash penuh ada di `workbook.sumber` tiap fixture; 12 awal: Totalizer `0131d11e7db8`, Flowrate `cfe74b4f1df3`, Anak Timbangan `ebe6acae102d`.
- Generator menghitung ulang rantai dari sel hulu sebelum menulis dan berhenti bila selisihnya melebihi toleransi rekonstruksi: selisih relatif maksimum terhadap cache Totalizer 1,2e-14, Flowrate 9,7e-14, Anak Timbangan 1,09e-11 (k dan U di dalam 1e-9, karena `TINV` Excel iteratif, scipy eksak).
- Titik panggil (tanpa HTTP): Flowmeter lewat `FlowmeterCalculator` dan `hitungPerGrup()` profilnya; Anak Timbangan lewat `AnakTimbanganCalculator::hitungSesi()` dan `AnakTimbanganProfile::hitungPerGrup()` (fungsi yang SAMA dengan pratinjau, simpan, validator, dan `HitungUlangSesi`). Kesetaraan jalur hitung ulang disimpulkan dari satu fungsi hitung bersama, bukan dari tes `raw_measurements` baru.
- Angka cetak diadu lewat `TataLetakSertifikat::teksSel()` / `teksK()` dan konfigurasi desimal profil, bukan render PDF penuh dan bukan render Excel asli (teks Excel di fixture = nilai sel dengan format sel).

### Regenerasi fixture

```
py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch9b.py "C:\Users\<user>\Downloads" [flowmeter_totalizer] [flowmeter_flowrate] [anak_timbangan]
```

Argumen pertama adalah FOLDER yang langsung memuat berkas Anak Timbangan; dua Flowmeter dicari di subfolder `EXEL CALIBRATION SIDIK` di dalamnya. Berkas Anak Timbangan dicari dengan pola glob (nomor seri di namanya diganti `*`), harus tepat satu cocok. Tanpa nama alat, ketiganya dibangun. Sandi dibaca dari `SIDIK_MASTER_SANDI`; skrip berhenti bila env kosong dan berkasnya bersandi. Jangan menyunting fixture dengan tangan. Membangun ulang Anak Timbangan dua kali menghasilkan berkas yang identik byte demi byte (sha256 sama).

### Toleransi dan asalnya (bukan dipilih agar lulus)

Semua dari `tests/Concerns/MenegakkanParitas.php` (alasan tiap angka ditulis di kepala berkas itu, tidak diubah di batch ini): batas = `max(1e-12 mutlak, 1e-11 x |acuan|)`; `k` mutlak 1e-9; U = k x uc relatif 1e-9; teks angka CETAK harus sama persis. Untuk nilai antara yang sangat kecil di Anak Timbangan (kuadrat, `vi_term`, `ci` apung, `b`) tes memakai batas mutlak 0, supaya lantai 1e-12 tidak menyembunyikan selisih. Tidak ada toleransi yang dilebarkan untuk butir SELISIH; butir itu dikunci pada selisihnya.

Untuk SELISIH Flowmeter, acuan sisi aplikasi adalah rantai `hitung_ulang` di fixture, dihitung di Python dari sel master dengan keputusan aplikasi diterapkan, BUKAN dari kode aplikasi.

## 3. Flowmeter: yang SAMA

Berlaku untuk Totalizer dan Flowrate (trait bersama): `test_profil_terpilih_dari_registry`, `test_geometri_pipa_sama_dengan_workbook`, `test_pita_cmc_sama_dengan_workbook`, `test_hulu_tiap_titik_sama_dengan_workbook` (rata-rata, STDEV, densitas, standar terkoreksi, deviasi), `test_komponen_budget_sama_dengan_workbook_kecuali_suhu_fluida` (E, pembagi, ci tiap komponen), `test_agregasi_gum_dari_komponen_master_sama_dengan_workbook` (uc, veff, k, U dari komponen master lewat `GumCalculator`), `test_jalur_produksi_sama_dengan_hitung_sesi_dan_jejak_sama_dengan_workbook`, `test_format_sel_tabel_hasil_sama_dengan_workbook`, `test_angka_cetak_sama_dengan_workbook_kecuali_kolom_selisih`, dan `test_kolom_cetak_selisih_sama_dengan_deklarasi` (daftar kolom cetak yang boleh beda diturunkan dari fixture, jadi deklarasi tidak bisa menyembunyikan selisih baru).

## 4. Flowmeter: selisih terukur dan butir menunggu

| # | Butir | Sel Excel | Status | Bukti dan catatan |
|---|---|---|---|---|
| **B9B-1** | `Ut-water` (komponen suhu fluida): master menunjuk sel kosong di luar blok suhu, jadi selalu 0 walau berlabel `(Tmax-Tmin)Water`; aplikasi menghitung `(Tmax-Tmin)/(2 sqrt 3)` dari suhu air sesi | `PERHITUNGAN U95%!I24` (merujuk `PERHITUNGAN FC!Q52-Q54` Totalizer, `P53-P55` Flowrate) | SELISIH | `u_temperature` master 0,2780287755, aplikasi 0,2795234039 (+0,54 %; Ut-water 0,0288675). uc dan U bergeser 1,0e-7 relatif (Totalizer) dan 5,6e-8 sampai 1,6e-7 (Flowrate); veff 2,2e-7 sampai 6,6e-7. Arah aman (u membesar). Angka cetak tidak bergeser. Dihitung benar, selisih ditulis. Pertanyaan lab Flowmeter bagian 12. `test_selisih_b9b1_*` |
| **B9B-2** [8 Des 2026: TIDAK DIUBAH. `K59` = densitas air pada 25,3 C (dicek: rumus aplikasi di 25,3 C = 0,9969686812561164), nilai sel di luar kolom titik 1-2 yang bukan masukan sesi; tidak terbaca dari data sesi, jadi master tidak bisa ditiru tanpa mengarang suhu. Menunggu jawaban TM, bagian 7.] | Rasio densitas Totalizer titik 2: `H64 = AVERAGE(H59:K59)` mencaplok `K59` (kolom titik 3), sedangkan `H65 = AVERAGE(H59:J59)`; rasio master berbeda dari 1 sebesar 8,78e-6 (relatif), aplikasi 1 | `PERHITUNGAN FC!H64`, `H65`, `K59` | SELISIH | standar terkoreksi master 1883,8594625886044, aplikasi 1883,8759999999997; deviasi master -18,907204 lawan -18,890667. Tercetak: standar `1883.86` lawan `1883.88`, koreksi `-18.91` lawan `-18.89`. Efek pada budget, diukur terpisah oleh penjaga angka (bagian 10): B9B-2 sendiri menggeser uc dan U 1,63e-10 relatif dan veff 6,5e-10, tetapi `std_terk` dan ci suhu titik 2 bergeser 8,78e-6. Master juga mencampur dua nilai standar: `H66` (1883,8594626) dipakai di `I69`, sedangkan `H36` (1883,876) dipakai di sel lain. Flowrate tidak punya rentang yang mencaplok (`test_tidak_ada_selisih_b9b2_di_flowrate`). BUTIR BARU: belum ada di `docs/pertanyaan-lab-flowmeter.md`; usulannya di bagian 7. `test_selisih_b9b2_*` |
| **B9B-3** | Lantai CMC: sel CMC di blok titik master kosong atau teks, jadi `U95 = U`; aplikasi memasang `U95 = max(U, CMC% x UUT / 100)` dari pita `DATABASE!S5:S6` | blok CMC di `PERHITUNGAN U95%` (sel di fixture, `sel_cmc_kosong`) | SELISIH | Totalizer: lantai tidak pernah dipakai (U 13,57 dan 25,62 di atas lantai 12,05 dan 22,83). Flowrate titik 2: U master 3,2512388, lantai 1,2 % x UUT 310,6 = 3,7277107, U95 aplikasi = lantai; tercetak U95 relatif `1.0` (master) lawan `1.2` (aplikasi). Arah aman. Pertanyaan lab Flowmeter bagian 2, dikunci juga `FlowmeterLantaiCmcTest`. `test_selisih_b9b3_*` |
| M-kode-metode | Kode Instruksi Kerja: master `SIDIK-IK-CAL-0528_Rev.6`, aplikasi `Rev.4` (revisi di lampiran akreditasi) | `SERTIFIKAT!O12` | MENUNGGU | pertanyaan lab Flowmeter-Gravimetri (butir kecil). `test_menunggu_kode_metode_*` |
| M-pembagi | Pembagi `cross_sectional_area`: Totalizer 2 (`F52`), Flowrate 1,73 (`F52`). Tiap profil sama dengan masternya sendiri, tetapi dua master metode yang sama tidak sepakat | `PERHITUNGAN U95%!F52` di kedua workbook | MENUNGGU | `test_menunggu_pembagi_cross_sectional_flowrate_lawan_totalizer` |

Yang tidak dibuktikan: lebih dari 2 titik, satuan selain L dan Lpm, jalur gravimetri, dan sel `K82` master yang `#DIV/0!` serta sel `#N/A` yang memblokir titik 3 dan 4 (tidak ada di sesi contoh; kehadiran dan penjagaannya menunggu keputusan TM, lihat pertanyaan lab Flowmeter). Set suhu M-1 dan k per titik (§14 lab) tidak diadu.

## 5. Anak Timbangan: rincian per butir

Sesi contoh: kelas UUT F1 (`INPUT DATA!AB24`), standar kelas E2 (`INPUT DATA!AB25`; soal kelas standar E2 lawan F1 dibahas di lab §29 untuk set F2), 20 titik dengan nominal 100, 200, 200*, 0,005, 0,01, 0,02, 0,02, 0,05, 0,1, 0,2, 0,2, 0,5, 1, 2, 2, 5, 10, 20, 20, 50 g (5 mg sampai 200 g, 15 nominal unik; "1 mg-500 g" di nama workbook adalah nama set, bukan isi sesi), neraca "Analytical Balance" (resolusi 0,0001 g), meter lingkungan satu set, keping kembar ber-bintang di titik 3, 7, 11, 15, 19. Master menghitung 15 titik (titik 4-8 `#VALUE!`); aplikasi menghitung 14 titik (menahan juga titik 17).

| # | Butir | Sel Excel | Status | Bukti dan catatan |
|---|---|---|---|---|
| A-1 | Profil terpilih dari registry, kode metode `SIDIK-IK-CAL-0535_Rev.0` | `SERTIFIKAT!M8` | SAMA | `test_profil_terpilih_dari_registry_dan_kode_metode_sama` |
| A-2 | Himpunan titik: master 15 berangka + 5 `#VALUE!`; aplikasi 14 dihitung + 6 ditolak (titik 4-8 dan 17), `boleh_terbit` tetap benar | `PERHITUNGAN FC` kolom `b`/`mT` | SAMA (himpunannya dikunci), lihat B9B-4 dan B9B-5 | `test_himpunan_titik_terhitung_dan_ditolak_dikunci` |
| A-3 | Lingkungan: awal, akhir, rata-rata, selisih, titik indeks koreksi, koreksi meter, U meter, U tercetak untuk suhu, kelembaban, tekanan; kerapatan udara | `PERHITUNGAN FC!AG25` dan sel lingkungan di fixture | SAMA (U tekanan tercetak: lihat B9B-6) | `test_lingkungan_dan_kerapatan_udara_sama_dengan_master`. Aplikasi mengikuti `PERHITUNGAN FC!P17`, bukan sel ketikan `SERTIFIKAT!Q11` |
| A-4 | Neraca terpilih, data keping standar (nominal, massa konvensional, U, drift); keterulangan dan sensitivitas neraca; setengah resolusi | `STD AT!N5:R29`, sel neraca di `STD AT` | SAMA | `test_neraca_terpilih_dan_data_keping_standar_sama_dengan_master` |
| A-5 | Rantai per titik: nominal, kerapatan UUT, kerapatan standar, `ms`, `de = (T1-S1-S2+T2)/2`, `b`, `mT = ms + de + b` | `PERHITUNGAN FC` (alamat per sel di fixture) | SAMA (14 titik) | `test_rantai_hulu_per_titik_sama_dengan_master`; `b` dengan batas mutlak 0. Pola `b` titik 2-3 dan >= 5: lihat M-b |
| A-6 | Enam komponen budget (keterulangan, sertifikat kalibrator AT, resolusi neraca, instability, buoyancy, sensitivitas): nama dan urutan, `ui`, `ci`, `vi`, `ui*ci`, kuadrat, `vi_term` | `PERHITUNGAN U95%` (sel per komponen di fixture) | SAMA (14 titik x 6) | `test_budget_enam_komponen_sama_dengan_master`; sensitivitas bertanda negatif di kedua sisi |
| A-7 | `uc` (mg), `veff`, `k = TINV(0.05, veff)`, `U`, `U95` | `PERHITUNGAN U95%` agregat | SAMA (14 titik) | `test_uc_veff_k_dan_u95_sama_dengan_master` |
| A-8 | CMC master kosong, jadi `U95 = U`; aplikasi tidak memasang lantai CMC di profil ini | sel `cmc_pt_sidik` (4 sel kosong per titik) | SAMA | `test_cmc_kosong_di_master_u95_sama_dengan_u`. Tidak adanya lantai CMC adalah keanehan master (lab §16), ditiru |
| A-9 | Jalur produksi: `hitungPerGrup()` menyimpan angka yang identik dengan `hitungSesi()` (nominal, mT, error, koreksi, uc, veff, k, U95, kode metode, tanpa toleransi) dan menahan 6 titik dengan alasan terbaca | semua di atas | SAMA | `test_jalur_produksi_menyimpan_angka_yang_sama_dan_menahan_titik_ditolak` |
| A-10 | Angka cetak: Conventional Mass, Uncertainty (mg, format `0.00`), k tercetak `2`, Nominal | `SERTIFIKAT` kolom hasil, `SERTIFIKAT!N38` | SAMA (14 titik; Nominal kecuali bintang titik 3) | `test_angka_cetak_mt_u95_dan_k_*`, `test_angka_cetak_nominal_*` |
| **B9B-4** | Titik 4-8 (0,005 sampai 0,05 g): tabel densitas kelas F1 tidak punya barisnya; kerapatan UUT "tdk ada di tabel", `b` dan `mT` `#VALUE!`, tercetak `#VALUE!` di Conventional Mass dan Uncertainty. Aplikasi MENOLAK titiknya dengan alasan terbaca (menyebut `#VALUE!` dan pertanyaan lab §4) dan tidak menerbitkan angka | `PERHITUNGAN FC!AA36:AA40` (kerapatan UUT), `b`, `mT`, `SERTIFIKAT` baris titik 4-8 | SELISIH | kerapatan standar ada di titik 5 (2300) dan 8 (3400) tetapi bukan penyebabnya. Lab §4. `test_selisih_b9b4_*` |
| **B9B-5** | Titik 17 (keping 10 g): T1 diketik 0,9998 bukan 9,9998, `de = -4,50005 g`. Master tetap menghitung dan mencetak mT `5.5002` g dengan U95 `0.12` mg yang rapi; aplikasi menolak karena `|de|` melebihi sepuluh kali MPE kelas | `INPUT DATA` (T1 titik 17), `PERHITUNGAN FC` mT titik 17 | SELISIH | master mT 5,500162932954039 g (= ms + de + b dari sel dasarnya), U95 0,12255789748826322 mg. Aplikasi menolak, memakai alasan yang menyebut `|de|` dan lab §3. Pola salah ketik satu digit, bukan kerusakan salin-tempel. `test_selisih_b9b5_*` |
| **B9B-6** | U95 tekanan udara di kepala sertifikat: `SERTIFIKAT!Q11` DIKETIK 3,0016662039607276 (bukan rumus) = akar(U meter kelembaban 3^2 + delta tekanan 0,1^2); nilai yang benar akar(2^2 + 0,1^2) = 2,0024984394500795 = `PERHITUNGAN FC!P17`, dan itu yang dihitung aplikasi. Suhu dan kelembaban di kepala master berumus yang benar | `SERTIFIKAT!Q11`, `PERHITUNGAN FC!P17` | SELISIH | tercetak master `3.0`. Batas bukti: kalkulator tidak punya pemakai `u95_tercetak` di jalur cetak (hanya tes yang membacanya); kepala sertifikat aplikasi menyusun teks lingkungan dari kolom sesi, dan angka U95 lingkungan di sana tidak ditelusuri di batch ini. Lab §7. `test_selisih_b9b6_*` |
| **B9B-7** | Bintang keping kembar: tabel standar punya `0,02` dan `0,02*` dan seterusnya. Master memilih baris angka pertama untuk semua titik kembar tetapi mencetak bintang hanya di nominal titik 3 (`200*`, teks ketikan); titik lain tercetak tanpa bintang. Aplikasi meniru pemilihan baris dan tidak mencetak bintang | `SERTIFIKAT` nominal titik 3 (teks), `STD AT!N5:R29` (baris kembar) | SELISIH | baris ber-bintang tidak pernah dipakai di master maupun aplikasi, dan massa konvensionalnya berbeda, jadi pilihan baris menentukan angka. Titik 7 kembar tetapi `#VALUE!` (B9B-4). Lab §8. `test_selisih_b9b7_*` |
| M-b | Koreksi apung `b = (rho_udara - 1,2)(1/rho_UUT - 1/rho_std) ms`: titik 1 benar; titik 2-3 merujuk sel kosong (`AM26/AM29`, `AS26/AS29`) jadi `b = 0`; titik 4 `#VALUE!`; titik >= 5 memakai `ms` titik 1 (`AG29`, 100,000144 g) untuk SEMUA keping | kolom `b` di `PERHITUNGAN FC` | MENUNGGU | aplikasi meniru master (keputusan pemilik 8 Okt 2026, `pertanyaan-lab-anak-timbangan.md` bagian akhir). Tes menurunkan nilai dengan `ms` keping sendiri dari sel master (bukan dari kode aplikasi) dan memastikan keluaran informasi `b_oiml_g` aplikasi sama dengannya. Pertanyaan lab §2 dan §5. `test_menunggu_rumus_b_*` (dua tes) |

Efek M-b pada angka tercetak (dihitung ulang dari sel fixture, mg): titik 9 `mT - nominal` = -1,1503 dengan `b` master -1,1563 lawan -0,0012 bila `ms` keping sendiri; titik 10 dan 11 +1,1596 (b +1,1563 lawan +0,0023); titik 12 -2,4788 (b -2,4779 lawan -0,0124); titik 13 -2,5469 (b -2,6105 lawan -0,0261); titik 14 -1,2951 dan titik 15 -1,2451 (b -1,5143 lawan -0,0303). Angka ini sama dengan tabel di lab §2, yang berarti pertanyaan itu sudah mencatat efeknya; batch ini hanya mengonfirmasinya dari sel cache secara terpisah. Karena aplikasi meniru master, sertifikat Anak Timbangan mencetak massa konvensional keping 0,1 g sampai 2 g (titik 9-15) yang menyimpang 1,15 sampai 2,55 mg dari nominalnya (`|mT - nominal|`; angka 2,61 adalah `b` titik 13, bukan penyimpangan massa), padahal MPE F1 di titik itu 0,05 sampai 0,12 mg (sheet tersembunyi `MPE AT` di master: 0,1 g = 0,05; 0,2 g = 0,06; 0,5 g = 0,08; 1 g = 0,10; 2 g = 0,12 mg; kecocokan dengan OIML R111 resmi perlu konfirmasi ahli).

Keanehan master yang ditiru dan SUDAH ada sebagai pertanyaan lab bernomor (tidak ada pertanyaan baru dari Anak Timbangan): repeatability berlabel "Rata-rata" berisi simpangan baku (§1), `b` (§2, §5), titik 17 (§3), `#VALUE!` (§4), tekanan (§7), keping kembar (§8), ID Number kosong (§11), koreksi lingkungan dihitung lalu tidak dipakai (§13), rumus kerapatan udara pendekatan (§14), k dicetak sekali (§18), dimensi sensitivitas apung (§20). Yang angkanya diadu di tes ini: §1, §13, §14, §18, dan nilai `ci` apung (§20) lewat tes SAMA; §2 dan §5 lewat M-b; §3, §4, §7, §8 lewat B9B-5, B9B-4, B9B-6, B9B-7. §11 tidak diadu, dan hal yang dipertanyakan di §1, §13, §14, §20 (apakah rumusnya benar) DITIRU, tidak dibuktikan benar atau salah di sini.

Yang tidak dibuktikan: set lain (F2, M1, M2, M3, kilogram), neraca lain dalam satu sesi (lab §28), beberapa neraca per keping, `kelas_uut` selain F1, satuan selain gram, desimal cetak untuk neraca lain (lab "Keputusan 14 Okt 2026"), `u95_tercetak` lingkungan di PDF, dan PDF sertifikat penuh. Kolom `ID Number` tidak diadu. Tidak ada tes MySQL. Aplikasi tidak dibandingkan dengan sesi tersimpan di `raw_measurements`; yang dibandingkan fungsi hitung bersama.

## 6. Konflik untuk Manajer Teknis

| No | Alat | Isi | Mengubah angka CETAK sertifikat? | Perilaku aplikasi sekarang |
|---|---|---|---|---|
| B9B-1 | Flowmeter (kedua) | master `Ut-water` = 0 karena menunjuk sel kosong | tidak pada sesi contoh (efek 1e-7 relatif) | menghitung dari suhu air sesi (lebih besar, aman) |
| B9B-2 | Flowmeter Totalizer | rentang densitas titik 2 mencaplok kolom titik 3 | YA: standar dan koreksi tercetak titik 2 (0,02 satuan) | rasio densitas 1 |
| B9B-3 | Flowmeter (kedua) | master tanpa lantai CMC | YA di Flowrate titik 2 (U95 relatif 1,0 lawan 1,2) | memasang lantai CMC |
| B9B-4 | Anak Timbangan | titik tanpa baris densitas: master `#VALUE!` | master mencetak `#VALUE!` | menolak titiknya, alasan terbaca |
| B9B-5 | Anak Timbangan | titik 17 salah ketik satu digit: master mencetak angka 5,5002 g | master mencetak angka yang meleset | menolak titiknya |
| B9B-6 | Anak Timbangan | U95 tekanan di kepala master diketik 3,0017 (seharusnya 2,0025) | master mencetak 3,0; aplikasi tidak mencetak U95 lingkungan sendiri | menghitung 2,0025 |
| B9B-7 | Anak Timbangan | bintang nominal hanya titik 3 di master | nominal titik 3: `200*` lawan `200` | tanpa bintang |

Dokumen ini tidak memutuskan mana yang benar.

## 7. Usulan butir baru untuk pertanyaan lab Flowmeter (B9B-2)

`docs/pertanyaan-lab-flowmeter.md` TIDAK diubah di batch ini. Usulan teks butir baru:

> Master Totalizer, sheet `PERHITUNGAN FC`, titik 2: rasio densitas `H64` memakai `AVERAGE(H59:K59)`, sedangkan `H65` memakai `AVERAGE(H59:J59)`. Rentang `H64` mencaplok `K59`, kolom milik titik 3, jadi rasio titik 2 berbeda dari 1 sebesar 8,78e-6 (relatif) dan standar terkoreksi titik 2 di master 1883,859, sedangkan rentang `H59:J59` memberi 1883,876 (tercetak `1883.86` lawan `1883.88`; koreksi `-18.91` lawan `-18.89`). Master juga mencampur `H66` (1883,8594626, dipakai `I69`) dan `H36` (1883,876) di sel yang berbeda. Apakah rentang `H64` seharusnya `H59:J59` (kerusakan salin-tempel), dan apakah sertifikat Totalizer yang sudah terbit dengan sel itu perlu ditinjau?

## 8. Yang tidak dikerjakan dan batas bukti

- Instrumen lain tidak disentuh (tugas dibatasi tiga alat). Tidak ada perubahan `app/`, `phpunit.xml`, `phpunit.mysql.xml`, `.github/`, atau `config/`.
- Batas percobaan gagal (3) tidak tercapai: tes Anak Timbangan lulus pada eksekusi ketiga. Eksekusi pertama berhenti di salah sintaks tes; eksekusi kedua memuat tiga kegagalan (urutan array di tes, asumsi bahwa kerapatan standar titik 5 dan 8 juga hilang padahal ada, titik kembar 7 yang tidak punya angka aplikasi). Semuanya kesalahan di tes, bukan di aplikasi.
- Sel yang bergantung waktu (`NOW()`) tidak dipakai sebagai acuan angka.
- Hanya satu sesi contoh per alat. "Sama" berarti sama pada sesi itu, bukan terbukti untuk semua nominal, kelas, dan neraca.
- Workbook Anak Timbangan memuat nama dan alamat pelanggan nyata dan nomor seri alat di sel yang tidak dibaca generator; fixture diperiksa bebas dari nama, alamat, nomor seri, nomor sertifikat, nomor order, nomor seri neraca lab, teks ketertelusuran, dan inisial teknisi.

## 9. Risiko dan hal yang perlu dicek peninjau

- Fixture dan tes sama-sama memakai nilai cache workbook; workbook yang dihitung ulang pada hari lain bisa menggeser sel berbasis waktu. Sel itu tidak dipakai.
- Sisi aplikasi untuk SELISIH Flowmeter diadu ke rantai `hitung_ulang` yang dibangun generator di Python dari sel master (dengan bukti rekonstruksi); peninjau perlu menilai apakah rantai itu cukup mewakili "perilaku yang dimaksud aplikasi".
- `AnakTimbanganProfile::hitungPerGrup()` memanggil `kemampuanSesi()` (kueri database); di tes dengan `RefreshDatabase` dan tanpa kemampuan yang di-seed, kode metode jatuh ke `KODE_METODE`. Hasil produksi bisa memakai metode dari baris kemampuan.
- Anak Timbangan: aplikasi meniru master di titik >= 5 (`b` memakai `ms` titik 1). Itu keputusan pemilik 8 Okt 2026, tetapi mencetak massa konvensional keping 0,1 g sampai 2 g yang menyimpang 1,15 sampai 2,55 mg dari nominal (lihat M-b); risiko sertifikat terbit dengan angka yang pelanggan bisa pertanyakan sampai lab menjawab §2.
- Trait `MenegakkanParitasFlowmeter` dipakai bersama oleh dua kelas tes; perubahan padanya menggeser kedua.
- Vendor di worktree ini disalin dari worktree lain (`phpoffice` 5.10.0, tidak ikut git, hanya lokal) supaya tes jalan; CI memakai `composer install` sendiri.
- Gate MySQL penuh (3 jam) belum dijalankan. Tinjauan kode independen (`sidik-peninjau`) sudah dijalankan orkestrator dengan vonis LULUS; tinjauan angka di bagian 10.

## 10. Tinjauan independen penjaga angka (3 Des 2026)

Penjaga angka menghitung ulang dari workbook (bukan dari kode aplikasi) dan menjalankan ketiga berkas tes dua kali, satu di HEAD `3ea5ce9d` (Totalizer 14 lulus / 646, Flowrate 15 / 694, Anak Timbangan 17 / 2384). Vonis: **ADA SELISIH, semuanya sudah tercatat di dokumen ini; tidak ada selisih angka cetak yang baru.** Jumlah kasus tes per label cocok dengan tabel bagian 1. Koreksi fakta dari tinjauan itu sudah dimasukkan ke bagian 1, 4, 5, 7, dan 9 (kelas standar E2, rentang nominal sesi, rentang MPE 0,05 sampai 0,12 mg, penyimpangan 1,15 sampai 2,55 mg, rasio 8,78e-6 dan efek budget B9B-2).

Tautan luar dan sheet tersembunyi (rujuk silang ke lab, tidak diadu di batch ini): Anak Timbangan memakai nama terdefinisi `Barometer_Tekanan` ke `[1]DATABASE!$K$32:$N$40` dan `CMC_AT` ke `[2]DATABASE!$R$5:$T$21` (salinan lokal rentang itu kosong, jadi CMC Anak Timbangan kosong; lihat A-8 dan lab AT §16), dengan sheet tersembunyi `MPE AT` dan `7 Drift AT`. Flowmeter: Totalizer 2 tautan luar, Flowrate 3 (butir "Tautan luar" di `docs/pertanyaan-lab-flowmeter.md`); sheet drift tersembunyi di lab Flowmeter §11.

Temuan baru (belum ada di dokumen ini atau di pertanyaan lab; tidak satu pun mengubah angka cetak sesi contoh):

| # | Sel | Temuan | Status |
|---|---|---|---|
| N-1 | Anak Timbangan `SERTIFIKAT!F20` (nominal titik 4), format `0.00` | nominal 0,005 g tercetak `0.01`, sama dengan titik 5 (0,01 g): dua keping berbeda bernominal sama di sertifikat master | aplikasi menahan titik 4 (B9B-4); format cetak nominal keping 5 mg perlu diputuskan sebelum B9B-4 dibuka |
| N-2 | Anak Timbangan `SERTIFIKAT!N11` | tekanan di kepala sertifikat diketik tangan 933,1500000000001 (sama dengan `PERHITUNGAN FC!G17` sekarang, cetak `933`); jenis yang sama dengan `Q11` (B9B-6) | tidak ada beda cetak hari ini; basi bila tekanan sesi lain berbeda |
| N-3 | pengandaian ci apung per mg (lab AT §20) | bila `ci` apung dibaca per mg, U95 titik 1 naik 0,34 % (lab §20 menulis 0,35 %; selisih kecil ini belum ditelusuri), titik 13 naik 3,42 %, titik 14-15 naik 4,58 % dan cetak `0.12` menjadi `0.13` | pengandaian; master dan aplikasi sekarang sama. Masukan untuk jawaban lab §20 |
| N-4 | Flowrate `PERHITUNGAN U95%!E67` | merujuk langsung `'STANDAR KALIBRATOR'!U11`, sedangkan Totalizer memakai `VLOOKUP`; `I70` memakai `I66:K66^2` | catatan struktur; sesi dengan standar lain tidak diadu |
| N-5 | Totalizer `SERTIFIKAT!O23..O25` | uji satuan terhadap `G16/G17/G18` (kolom kosong), dengan cabang L terhadap `$G$15` | catatan; belum ditelusuri sampai cetak |

### Sesi yang disarankan DITAHAN (rekomendasi; keputusan pada TM)

Menurut catatan repo 23 Sep 2026 belum ada sertifikat terbit untuk ketiga alat ini di produksi, jadi yang dimaksud adalah sesi baru.

1. Anak Timbangan dengan titik 5 mg sampai 50 mg (B9B-4): tahan sampai densitas UUT F1 untuk rentang itu diputuskan (lab AT §4, §6).
2. Anak Timbangan dengan keping 0,1 g sampai 5 g (M-b): penyimpangan 1,15 sampai 2,55 mg terukur di titik 9-15 (0,1 g sampai 2 g) lawan MPE F1 0,05 sampai 0,12 mg. Tahan sampai TM memutuskan `b`.
3. Anak Timbangan dengan T1 salah ketik seperti titik 17 (B9B-5): aplikasi menahan; lepas hanya setelah lembar kerja dikoreksi.
4. Anak Timbangan dengan keping kembar (B9B-7): tahan bila lab mengharuskan bintang (lab AT §8).
5. Flowmeter Totalizer yang titik 2-nya memakai `H64` (B9B-2): tahan sampai TM menjawab bagian 7. Apakah sesi lain terkena bergantung isi `K59`; itu tidak diuji.
6. Flowmeter Flowrate yang U-nya di bawah lantai CMC (B9B-3): tahan sampai lab Flowmeter §2 dijawab.

### Pertanyaan untuk pemilik metode

1. B9B-2: apakah `H64 = AVERAGE(H59:K59)` kesalahan salin-tempel, dan apakah rasio densitas titik 2 seharusnya 1? (bagian 7, termasuk campuran `H66`/`H36`)
2. M-kode-metode: revisi IK Flowmeter yang berlaku `Rev.6` (master) atau `Rev.4` (aplikasi)?
3. M-pembagi: pembagi `cross_sectional_area` 2 (Totalizer) atau 1,73 (Flowrate), atau memang berbeda per alat?
4. Kelas standar Anak Timbangan sesi contoh E2, bukan F1: apakah templat sertifikat mengikuti E2 (lab AT §29)?
5. Format cetak nominal Anak Timbangan: berapa desimal untuk keping 5 mg, 2 mg, 1 mg (N-1)?
6. Lab AT §20: jawaban "per mg" menggeser U95 tercetak titik 1 g dan 2 g dari `0.12` ke `0.13` (N-3).
7. M-b: apakah penyimpangan 1,15 sampai 2,55 mg untuk keping 0,1 g sampai 2 g diterima untuk diterbitkan, atau titik itu diblokir sampai master dibetulkan?
8. `SERTIFIKAT!N11` dan `Q11` diketik tangan: apakah sertifikat final mengikuti sel itu atau `PERHITUNGAN FC!G17`/`P17`?

## Saklar keputusan metode Flowmeter UFM (sapu paritas 8 Des 2026)

B9B-1 dan B9B-3 sekarang saklar `parameter_metode` per profil (`flowmeter_totalizer.*`, `flowmeter_flowrate.*`); BAWAAN = perilaku produksi sebelumnya, `penetapan` kosong. Pilihan `master` dikunci tes terhadap nilai sel Excel (`MenegakkanParitasFlowmeter::test_saklar_*`). B9B-2 (rentang densitas H64) TIDAK disentuh (sudah diputuskan).

**B9B-1 `*.ut_water`.** Pertanyaan TM: komponen `Ut-water` dihitung dari suhu air sesi (`hitung`, bawaan) atau nol seperti `PERHITUNGAN U95%!I24` master yang menunjuk sel kosong (`master`)? Efek sekitar 1e-7 relatif pada U; cetak tidak bergeser.

**B9B-3 `*.lantai_cmc`.** Pertanyaan TM: U95 diberi lantai CMC dari pita `DATABASE!S5:S6` (`dipasang`, bawaan) atau tanpa lantai seperti master yang sel CMC-nya kosong/teks (`master`)? Pilihan `master` MENURUNKAN U95 di bawah CMC terakreditasi (Flowrate titik 2: `1.0` lawan `1.2`), jadi jangan dipilih tanpa jawaban TM.

**Pembagi `cross_sectional_area` (2 Totalizer lawan 1,73 Flowrate).** Tiap profil sudah sama dengan masternya sendiri; tidak ada selisih app-lawan-Excel untuk disaklarkan. Pertanyaan TM tetap: apakah dua master metode yang sama memang berbeda pembagi? Tidak ada perubahan kode.

## Paritas 48 profil (10 Des 2026): B9B-3 ikut master

Keputusan pemilik 9 Des 2026 (ikut master walau U95 turun): `flowmeter_totalizer.lantai_cmc` dan `flowmeter_flowrate.lantai_cmc` ditetapkan `master` (penetapan nomor 1, berlaku sesi >= 2026-12-10; sesi sebelumnya tetap `dipasang`). Sampel Flowrate titik 2: U95 3,7277107 Lpm (1,2000 %OR, lantai dipakai) menjadi 3,2512393 Lpm (1,0466 %OR, cetak 1.0). Totalizer sampel tidak berubah (U di atas lantai). PERINGATAN: U95 tercetak dapat berada di bawah CMC terakreditasi (pita `DATABASE!S5:S6`), yang dapat bertentangan dengan lingkup akreditasi; TM dapat membalik saklar ini di Studio (penetapan baru `dipasang`). Tes: `test_penetapan_pemilik_9_des_lantai_cmc_ikut_master_sesi_lama_tidak_bergeser` (kedua profil).
