# Paritas aplikasi lawan Excel: batch 10 (Buret, Pipet Ukur, Furnace, Bath, Refrigerator)

Dibuat 3 Des 2026 (cabang `feat/paritas-batch10`, dari `origin/main` 9c5a22ea). Tidak ada kode aplikasi (`app/`) yang diubah, tidak ada rumus produksi yang disentuh, tidak ada env, Render, atau database produksi yang dipakai. Dokumen ini hanya melaporkan; selisih = KONFLIK untuk Manajer Teknis (TM), tidak diperbaiki dan tidak dipilih agar tes lulus. Pola dan istilah sama dengan `docs/paritas-batch9b.md`. Nomor butir batch ini `B10-n`.

Label: **SAMA** = aplikasi = Excel dalam toleransi bertulis, dibuktikan tes yang dijalankan. **SELISIH** = beda TERUKUR dari sel Excel (tes mengunci KEDUA sisi, grup `menunggu-keputusan-tm`). **MENUNGGU** = butuh keputusan orang; tes mencatat yang teramati. Hitungan di tabel = jumlah KASUS TES (satu kasus = satu `test_*` per baris data-provider). Status "TERBUKTI" per alat tidak diputuskan di sini.

## 1. Kenapa batch ini berbeda: profil turunan tanpa sampel master sendiri

Kelima profil tidak punya workbook atau sesi contoh sendiri. Workbook master keluarganya memilih jenis alat lewat satu sel:

| Profil | Workbook master | Sel pilihan | Sampel yang sudah diadu |
|---|---|---|---|
| `BuretProfile`, `PipetUkurProfile` (turunan `GraduatedVolumetricGlasswareProfile`) | `(New) Master Olah Data_Graduated Volumetric Glassware _ 2026.xlsm` (sha256 12 awal `b0355579c014`) | `INPUT DATA!E6` (indeks `Type_Alat`), kapasitas `INPUT DATA!E15` | Gelas Ukur 100 mL (`ParitasVolumetrikGraduatedTest`, GR-1) |
| `FurnaceProfile`, `BathProfile`, `RefrigeratorProfile` (turunan `EnclosureProfileBase`) | Enclosure Constant Yokogawa (`1633940b2dd9`) dan Enclosure Recorder (`c39a81233fe2`) di `Downloads\suhu` | `INPUT DATA!E5` (indeks `Tipe_Enclosure`) | Inkubator (Yokogawa, 4 set point) dan Oven (Recorder, 3 set point) (`ParitasEnclosureTest`, ENC-1 sampai ENC-4) |

Cara membuktikan (bukan menebak) apa yang berubah bila jenis diganti:

1. **Tutupan ketergantungan.** Generator membangun graf preseden statis SELURUH rumus workbook (rujukan sel, rentang, lintas lembar, nama terdefinisi; tautan luar `[n]` dan nama `#REF!` dilewati) dan menghitung semua sel yang bisa berubah bila sel pilihan diubah. Uji pelacak: tutupan sel masukan massa (`INPUT DATA!H38`) dan pembacaan sensor (`INPUT DATA!D40`) wajib sampai ke sel U master, jadi pengurai terbukti mengikuti rantai. Rumus OFFSET hanya ada di lembar tersembunyi `Interpolasi` kedua workbook Enclosure (91 dan 368 sel); generator berhenti bila sel itu atau argumen statisnya ada di tutupan.
2. **Hasil tutupan.** Graduated, jenis: `INPUT DATA!Y15`, `PERHITUNGAN U95%!F33`, `B49`, `J49`, `J50`, `SERTIFIKAT!Q26`; kapasitas: `PERHITUNGAN!E8` (tanpa dependen), `C33`, `B49`, `J49`, `J50`, `SERTIFIKAT!F11`, `Q26`. Enclosure: label (`INPUT DATA!X7`, `PERHITUNGAN U95%!U21` dan salinannya), CMC (`=VLOOKUP($U$21,CMC_Enclosure,2,0)`), U95 dilaporkan (`=MAX(AC..:AI..)`), dan sel cetak `SERTIFIKAT!U25`, `U27`, ... . Sel U hitung, uc, V20, keterulangan, dan seluruh budget berada DI LUAR tutupan: rantai hitung master tidak bergantung pada jenis alat.
3. **Skenario.** Nilai sel tutupan bila jenis (dan kapasitas) diganti dihitung dengan EMULASI rumus master yang teksnya dikunci di fixture (`INDEX/MATCH(MIN(ABS()))`, `VLOOKUP(...,0)`, `MAX`, rujukan langsung) atas nilai-cache. Ini BUKAN hitung ulang Excel; hasilnya kemudian dikonfirmasi hitung ulang Excel, lihat §8. Skenario kendali (jenis dan kapasitas sampel) wajib sama persis dengan nilai-cache; generator berhenti bila tidak.

Konsekuensi: yang dibuktikan di sini adalah bagian yang BERBEDA antar jenis (pemilihan profil, tabel CMC master lawan aplikasi lawan seeder, pemilihan pita, U95 dilaporkan dan teks cetaknya) ditambah bukti bahwa rantai sisanya sama dengan sampel yang sudah diadu. Data sampel dipakai sebagai Buret, Pipet Ukur, Furnace, Bath, dan Refrigerator adalah SKENARIO, bukan sesi nyata alat itu.

## 2. Ringkasan

| Alat | Hasil | Kasus | SAMA | SELISIH | MENUNGGU |
|---|---|---|---|---|---|
| Buret | profil, tabel CMC (25 / 50 mL), pita terpilih (termasuk seri 37,5 mL), rantai identik Gelas Ukur, teks U95 cetak SAMA; GR-1 sampai ke angka U95 (CMC di bawah U); kapasitas di bawah separuh nominal terkecil | 15 + 3 bersama | 8 | 6 (B10-1) | 1 (B10-2) |
| Pipet Ukur | profil, tabel CMC (1 / 2 / 5 / 10 / 25 mL), pita terpilih, rantai identik, teks U95 cetak SAMA; GR-1 sampai ke angka U95 | 20 + 3 bersama | 11 | 9 (B10-1) | 0 |
| Furnace | profil, CMC 3,0 di kedua master = seeder, U95 dilaporkan (lantai CMC) dan teks `3.0` di 7 set point SAMA | 2 + 2 bersama | 2 | 0 | 0 |
| Bath | profil, CMC 1,2 = seeder; Recorder 3 set point SAMA (lantai menang); Yokogawa 4 set point: U hitung di atas CMC, ENC-2/ENC-4 sampai ke angka U95, teks cetak `1.2` sama | 3 + 2 bersama | 2 | 1 (B10-3) | 0 |
| Refrigerator | profil, CMC 1,5 = seeder, U95 dilaporkan dan teks `1.5` di 7 set point SAMA | 2 + 2 bersama | 2 | 0 | 0 |
| Oven, Inkubator (kendali) | profil, CMC, U95 dilaporkan sama master lewat jalur `hitungPerGrup()` | 4 | 4 | 0 | 0 |

Kasus bersama: Graduated 3 (tutupan, registry, `Type_Alat`), Enclosure 2 (tutupan per workbook). Tes: `ParitasBuretPipetUkurTest` 38 kasus / 872 pernyataan, `ParitasEnclosureTurunanTest` 13 kasus / 433 pernyataan; grup `menunggu-keputusan-tm`: 16 dan 1.

Angka CETAK: semua teks U95 yang diadu sama dengan teks master (format sel master `0.00` Graduated, `0.0` Enclosure). Selisih B10-1 dan B10-3 menggeser angka U95 tersimpan, tidak menggeser teks cetak pada data sampel.

## 3. Menjalankan dan menghasilkan ulang

- Tes: `php vendor/phpunit/phpunit/phpunit --configuration=phpunit.xml tests/Feature/Paritas/ParitasBuretPipetUkurTest.php` (sekitar 15 detik) dan `.../ParitasEnclosureTurunanTest.php` (sekitar 100 detik; tiap kasus menjalankan `DatabaseSeeder`). Hanya SELISIH/MENUNGGU: `--group menunggu-keputusan-tm`. **Gate MySQL penuh (3 jam) BELUM dijalankan dan tetap wajib sebelum modul disebut selesai**; CI menjalankan shard SQLite dan MySQL.
- Fixture: `tests/Fixtures/paritas/batch10-graduated-turunan.json`, `batch10-enclosure-turunan.json`. Masukan titik dibaca dari fixture lama `volumetrik-graduated.json` (sampel GU-100) dan `enclosure.json` (jalur A); tes memastikan sha256 12 awal workbook sama.
- Regenerasi: `py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch10.py "C:\Users\<user>\Downloads"` (Graduated di folder itu, Enclosure di `suhu\`). Sandi hanya dari env `SIDIK_MASTER_SANDI`, dekripsi di memori. Dijalankan dua kali: fixture byte-identik (`cmp`). Generator hanya membaca teks rumus, tabel DATABASE yang disebut, dan sel angka di tutupan; tidak membaca sel identitas. Fixture disapu: tanpa nama/alamat pelanggan, nomor seri, nomor sertifikat/order, nama teknisi.
- Titik panggil (tanpa HTTP): `VolumetricGlasswareProfile::hitungPerGrup()` dan `EnclosureProfileBase::hitungPerGrup()` (fungsi yang sama dengan pratinjau, simpan, `CalibrationValidator`, `HitungUlangSesi`), CMC dari `calibration_capabilities` hasil seeder produksi. Teks U95 Graduated lewat `TataLetakSertifikat::teksSel()`; Enclosure lewat `Angka::hasil(..., tandaNol: true)` dengan desimal `formatCetakSertifikat()`, pintu yang sama dengan blok enclosure `pdf.blade.php`.
- Toleransi: `tests/Concerns/MenegakkanParitas.php` tidak diubah. CMC dan U95 dilaporkan saat lantai menang diadu `assertSame` (persis).
- Kepekaan (dijalankan, fixture dipulihkan dan dibangun ulang byte-identik): CMC Buret `DATABASE!AA5` 0,019 diubah ke 0,02 di fixture, 1 tes merah; CMC Furnace Recorder `DATABASE!T6` 3,0 ke 3,1, 1 tes merah.

## 4. Buret dan Pipet Ukur: rincian

| # | Butir | Sel Excel | Status | Bukti |
|---|---|---|---|---|
| BP-1 | Tutupan jenis dan kapasitas hanya `Y15`, `F33`, `B49`, `J49`, `J50`, `Q26` (+ `E8`, `C33`, `F11`); `I45:I48`, `H53`, `H55` di luar | lihat §1 | SAMA (bukti) | `test_ganti_jenis_dan_kapasitas_hanya_menyentuh_cmc_u95_dilaporkan_dan_label` |
| BP-2 | Profil dari registry; `Buret Digital` tidak jatuh ke `BuretProfile` | - | SAMA | `test_profil_terpilih_dari_registry` |
| BP-3 | `Type_Alat` master = `TabelStandarVolumetric::jenisAlat()` (6 jenis, urutan sama) | `DATABASE!U35:V40` | SAMA | `test_type_alat_master_sama_dengan_urutan_jenis_aplikasi` |
| BP-4 | Tabel CMC master = tabel aplikasi = `calibration_capabilities`: Buret 25/0,019, 50/0,035; Pipet Ukur 1/0,0033, 2/0,0067, 5/0,017, 10/0,033, 25/0,034 | `CMC_buret` `DATABASE!Z5:AA15`, `CMC_pipetukur` `AF5:AG15` | SAMA | `test_tabel_cmc_master_sama_dengan_tabel_aplikasi_dan_seeder` |
| BP-5 | Rantai lewat `BuretProfile`/`PipetUkurProfile` IDENTIK (`assertSame`) dengan `GelasUkurProfile` di 12 kolom (V20, error, koreksi, STDEV, type A/B, uc, v_eff, k, metode), V20 = `H53` | `PERHITUNGAN!H53` | SAMA | `test_rantai_hitung_turunan_identik_dengan_gelas_ukur_dan_master` |
| BP-6 | Per skenario (Buret 25, 50, 30, 37,5, 40, 100 mL; Pipet Ukur 1, 2, 5, 10, 25, 1,5, 3,5, 7,5, 50 mL): CMC aplikasi = `J49`, pita = `B49` di jejak, seri memilih baris pertama di kedua sisi, U95 = MAX(U, CMC), teks U95 `0.34` = `Q26` (format master dan format profil) | `B49`, `J49`, `Q26` | SAMA | `test_skenario_cmc_terpilih_dan_u95_tercetak_sama_master` |
| **B10-1** | GR-1 sampai ke angka U95. CMC Buret/Pipet Ukur (0,0033 sampai 0,035 mL) jauh di bawah U hitung sampel, jadi lantai CMC tidak menutupi GR-1 seperti pada Gelas Ukur 100 mL (CMC 0,34): master `J50 = I48` = 0,3373059190207 (keterulangan dengan lima nol hantu), aplikasi U95 = U hitung = 0,337034289377864 (tiga titik nyata), relatif 8,05e-4. Penyebab: `PERHITUNGAN!H55 = STDEV(IFERROR(H54:Q54,""))`; lima sel kosong `I54, K54, M54, O54, Q54` terbaca 0 di dalam array. H55 master 0,035379817, aplikasi 0,033397445. Selisih ini SISTEMATIS di setiap sesi Graduated karena kolom ganjil selalu kosong; besarnya pada U95 bergantung data, dan angka cetak bergeser bila U dekat batas pembulatan `0.00` | `PERHITUNGAN U95%!J50`, `I48`, `PERHITUNGAN!H55` | SELISIH | teks cetak `0.34` sama di kedua sisi pada sampel ini. Sumbernya sama dengan GR-1 (`docs/paritas-volumetrik-graduated.md`, catatan audit `volumetric_keterulangan_tanpa_nol_hantu` ada di jejak). Sistematis di setiap sesi; pergeseran cetak per sesi belum terukur. `test_selisih_b10_1_*` (15 kasus) |
| **B10-2** | Kapasitas di bawah separuh nominal terkecil. `Index_buret` (`Z5:Z15`) hanya berisi 25 dan 50. Sel kosong `Z7:Z15` dibaca 0 oleh `ABS(Index_buret-C33)`, sehingga `B49` memilih sel kosong bila `C33 < 25/2`; pada jarak seri, MATCH mengambil baris terisi yang lebih dulu. Buret < 12,5 mL (mis. 10 dan 5 mL): `J49`/`J50`/`SERTIFIKAT!Q26` `#N/A`, TERBUKTI dengan hitung ulang Excel 16 (`sidik-dokumentasi/2026-12-03/olah-data/PARITAS-PR324.md` §2). Buret 12,5 sampai 25 mL: master memakai pita 25, sama dengan aplikasi. Aplikasi memilih pita terdekat tanpa batas bawah (`VolumetricGlasswareProfile::cmcTerdekat()`), sehingga Buret < 12,5 mL tetap mendapat pita 25 mL (CMC 0,019) dan U95 terbit tanpa catatan. `titik_di_luar_cmc` juga tidak menyala karena baris CMC volumetrik ber-`range_min` null | `PERHITUNGAN U95%!B49`, `J49`, `DATABASE!Z7` | DIPERBAIKI 3 Des (lihat §9) | aplikasi kini menahan seperti master `#N/A`; TM tetap memutuskan pita atau tolak. `test_b10_2_*`, `test_batas_b10_2_*` |

Catatan (tanpa nomor): Pipet Ukur 50 mL dan Buret 100 mL (di atas pita terbesar) memakai pita terbesar di kedua sisi (SAMA), padahal kapasitasnya di luar lampiran; layak disebut bersama B10-2. Pipet Ukur tidak punya sel kosong di `Index_pipetukur` (`AF5:AF9`), jadi kapasitas kecil tidak memicu `#N/A`. Gelas Ukur punya 3 sel kosong (`V13:V15`), jadi kapasitas di bawah 5 mL memicu pola yang sama dengan B10-2; Gelas Ukur 3 mL terbukti `#N/A` oleh hitung ulang Excel (belum ada tes di repo). Buret 12,5-25 mL dan > 50 mL serta Pipet Ukur < 1 mL dan > 25 mL berada di luar nominal lampiran, tetapi master tetap menghitung; perlu keputusan TM apakah boleh terbit berlogo akreditasi.

Yang tidak dibuktikan: sesi Buret/Pipet Ukur nyata (data GU-100 dipakai sebagai skenario), toleransi/kelas khas buret, label kapasitas cetak Pipet Ukur (`kapasitas_master graduasi strip`), PDF penuh, MySQL.

## 5. Furnace, Bath, Refrigerator: rincian

| # | Butir | Sel Excel | Status | Bukti |
|---|---|---|---|---|
| EN-1 | Tutupan `E5` hanya label, CMC, MAX, sel cetak; sel U tiap set point di luar; OFFSET hanya `Interpolasi`, tidak di tutupan | lihat §1 | SAMA (bukti) | `test_ganti_jenis_hanya_menyentuh_cmc_u95_dilaporkan_dan_label` (2 workbook) |
| EN-2 | Profil dari registry; nama `Tipe_Enclosure` kedua master = nama lampiran (Recorder menulis `Oven `, `Bath `, `Inkubator `, `Refrigerator ` dengan spasi di belakang; konsisten di `Tipe_Enclosure` dan `CMC_Enclosure` Recorder, jadi VLOOKUP master tetap cocok) | Yokogawa `DATABASE!Q3:S10`, Recorder `R3:T10` | SAMA | `test_profil_terpilih_dan_cmc_master_sama_dengan_kemampuan_seeder` |
| EN-3 | CMC master = `calibration_capabilities`: Oven 1,5; Furnace 3,0; Bath 1,2; Inkubator 1,4; Refrigerator 1,5; kedua master sepakat | Yokogawa `CMC_Enclosure` `DATABASE!R5:S10`, Recorder `S5:T10` | SAMA | idem |
| EN-4 | Lewat `hitungPerGrup()`: CMC di jejak `konteks_sesi` = master; saat lantai menang di kedua sisi, U95 tersimpan = MAX master PERSIS dan teks cetak sama (Furnace `3.0`, Refrigerator `1.5`, Oven `1.5`, Inkubator `1.4` di 7 set point; Bath `1.2` di 3 set point Recorder) | `PERHITUNGAN U95%!AC39/AC40...`, `SERTIFIKAT!U25...` | SAMA | `test_skenario_cmc_dan_u95_dilaporkan_sama_master_saat_lantai_cmc_menang` |
| **B10-3** | Bath, workbook Yokogawa: CMC 1,2 lebih ketat dari U hitung keempat set point, jadi U hitung yang dilaporkan di kedua sisi dan selisih ENC-4 (k polinomial master lawan kuantil eksak) dan ENC-2 (SP3) tidak tertutup lantai. Master/aplikasi: SP1 1,22368831 / 1,22369024 (1,58e-6); SP2 1,22227724 / 1,22227916 (1,57e-6); SP3 1,22292107 / 1,24483637 (1,79e-2); SP4 1,22893378 / 1,22893573 (1,58e-6) | `PERHITUNGAN U95%!AC38`, `AC40`, `AC64`, `AC66`, `AC90`, `AC92`, `AC116`, `AC118` | SELISIH | teks cetak `1.2` sama di kedua sisi (format `0.0`). Recorder: U 1,17 di bawah 1,2, lantai menang. Bath tetap ditahan konfigurasi (`sertifikat.profil_ditahan.bath`, TM-8). Konflik turunan dari ENC-2 dan ENC-4 (lab Enclosure no. 5a dan 6), bukan konflik baru. Penyebab ENC-2 di SP3: master `PERHITUNGAN U95%!O75` membaca `Tabel_Drift_Yokogawa` (0,035; ui 0,0175), sedangkan set point lain memakai U95 kalibrator (ui 0,12). uc master 0,623430 lawan aplikasi 0,634633; v_eff 1448,58 lawan 1540,23. Komponen k (ENC-4) saja hanya 1,58e-6. Teks cetak `1.2` sama pada sampel; pada sesi Bath nyata dengan U sekitar 1,25, cetaknya bisa 1.2 (master) lawan 1.3 (aplikasi). `test_selisih_b10_3_*` |

Yang tidak dibuktikan: rentang kerja Furnace (300 sampai 1000 °C) dan Refrigerator (-20 sampai 10 °C) jauh di luar set point sampel (15 sampai 100 °C); "SAMA" untuk keduanya hanya berarti pemilihan profil, CMC, dan lantai CMC benar pada data 15 sampai 100 °C. **Paragraf lama di sini basi (diperbarui 3 Des 2026).** Dulu tertulis bahwa `nilaiTitikTerdekat()` memilih titik tepi tanpa batas dan penahanan belum ada. Itu sudah diperbaiki di #326: di luar rentang tabel tidak ada nilai, set point itu tidak dihitung, dan sesinya ditahan keras di semua pintu terbit (lihat §9). Bukti master per titik ada di `sidik-dokumentasi/2026-12-03/olah-data/PARITAS-PR326.md`. Yang tersisa dan diputuskan di §10: index Recorder 10 °C (E26-1). Baris meter Type K/N 1200-1700 = 0,0 masih perlu dikonfirmasi ahli. Aturan master baru Bath (radiasi dan pembebanan nol, alasan penahanan TM-8) tidak ada di kedua workbook ini dan tidak diadu.

## 6. Yang dilewati dan alasannya

| Profil | Alasan |
|---|---|
| Pressure Gauge, Differential Pressure | Sudah tercakup: rantai `PERHITUNGAN FC`/`U95%` di `tests/Unit/TekananMasterTest.php`, CMC di `tests/Feature/TekananCmcTest.php`, lembar `SERTIFIKAT` di `ParitasTekananTest` (batch 4, `docs/paritas-batch4.md` §6, butir PR-5 sampai PR-8). Pencarian nama kelas tidak menemukannya karena tes memakai `TekananProfile`/varian `DRUCK07G`, `DRUCK13G`, `SPMK`, `Differential`. |
| Oven, Inkubator | Sudah tercakup `ParitasEnclosureTest`; di batch ini hanya kendali. |
| Picnometer (TM-7), Proving Ring (TM-4), Timbangan, Timer Stopwatch | Sengaja ditahan sesuai instruksi. |

Workbook `Pipet Ukur PV 0.5/2/3/4-1-26.xlsm` di Downloads BUKAN Pipet Ukur berskala: keempatnya memilih tipe alat 5 (Pipet Volume, Fixed) dan sudah dipakai `ParitasVolumetrikFixedTest` (lihat `docs/pertanyaan-lab-volumetric.md`). Tidak ditemukan workbook atau sesi master Buret, Pipet Ukur berskala, Furnace, Bath, atau Refrigerator di `Downloads` (tiga tingkat folder) maupun `Downloads\suhu`.

## 7. Konflik untuk Manajer Teknis

| No | Alat | Isi | Mengubah angka CETAK? | Perilaku aplikasi sekarang |
|---|---|---|---|---|
| B10-1 | Buret, Pipet Ukur | GR-1 (lima nol hantu `H55`) tidak lagi tertutup lantai CMC karena pita CMC kecil | tidak pada sampel (`0.34` kedua sisi); sistematis di setiap sesi; pergeseran cetak per sesi belum terukur | keterulangan tiga titik nyata, catatan audit di jejak |
| B10-2 | Buret < 12,5 mL; Gelas Ukur < 5 mL (profil aktif, pola sama, belum ada tes) | kapasitas < nominal terkecil / 2: master `#N/A` (terbukti Excel), aplikasi pita terdekat | YA: master `#N/A`, aplikasi mencetak U95 | pita terdekat tanpa catatan |
| B10-3 | Bath | U hitung di atas CMC 1,2: ENC-2/ENC-4 sampai ke U95 | tidak pada sampel (`1.2` kedua sisi) | kuantil eksak; aplikasi memakai U95 kalibrator (ui 0,12) di SP3, sedangkan master memakai drift `O75`; penerbitan ditahan TM-8 |

Dokumen ini tidak memutuskan mana yang benar.

## 8. Risiko dan hal yang perlu dicek peninjau

- Emulasi skenario sudah diverifikasi independen dengan Excel 16 (berkas asli dibuka read-only, sandi dari env, tanpa salinan di disk; seluruh sel berumus dibandingkan, sel volatil dikeluarkan). Tutupan dan hasil skenario sama untuk sampel 15-100 °C (`sidik-dokumentasi/2026-12-03/olah-data/PARITAS-PR324.md` §1). Asumsi sel kosong = 0 terbukti benar. Rumusan B10-2 dikoreksi menjadi "< nominal terkecil / 2".
- Pengurai graf preseden ditulis sendiri (regex). Uji pelacak dan kendali menahan kesalahan besar, tetapi rujukan eksotis (rumus 3D, nama berparameter, tabel terstruktur) tidak didukung; generator tidak menemukan rujukan kolom utuh dan hanya OFFSET di `Interpolasi`.
- B10-1 dan B10-3 memakai U hitung aplikasi = `k x uc` tersimpan (perkalian yang sama dengan `GumCalculator::agregasiBudget()`), dikunci ke nilai persis (0,337034289377864; Bath SP1-SP4 1,22369024061458 / 1,22227916115035 / 1,24483636993643 / 1,22893573036353) dengan batas presisi float relatif 1e-12, lalu dibandingkan ke sel master; bukan perbandingan aplikasi dengan aplikasi.
- `ParitasEnclosureTurunanTest` menjalankan `DatabaseSeeder` 11 kali (sekitar 100 detik SQLite); bobot shard belum terukur.

## 9. Perbaikan hitung di luar jangkauan (3 Des 2026, cabang `fix/hitung-luar-jangkauan`)

Izin pemilik 3 Des 2026, syarat: hasil yang sudah benar tidak berubah sedikit pun; hanya kasus di luar jangkauan yang berubah.

- **B10-2 (Volumetrik):** `VolumetricGlasswareProfile::hitungPerGrup()` menahan SEMUA titik (`belum_dihitung`, rujukan `PERHITUNGAN U95%!J49` #N/A, nol baris hitungan) bila kapasitas < nominal CMC terkecil / 2 dan indeks master jenis itu punya sel kosong (`indeksCmcMasterBerselKosong()`: Buret `Z7:Z15`, Gelas Ukur `V13:V15`; Pipet Ukur dan keluarga Fixed tidak). Tepat separuh tetap pita terkecil (seri, MATCH mengambil baris terisi lebih dulu). Kapasitas di luar nominal lampiran yang master tetap hitung hanya diberi peringatan `volumetric_kapasitas_di_luar_lampiran`; angkanya tetap.
- **Enclosure:** `TabelKalibratorEnclosure::nilaiTitikTerdekat()` mengembalikan `null` bila titik index di luar rentang tabel (terkecil sampai terbesar titik berisi); di dalam rentang tetap titik terdekat. `EnclosureCalculator::hitungSensor()` mencatat tabel yang tidak mencakup titik itu (koreksi/U95 meter, koreksi/U95 sensor) di `koreksi_hilang` dengan sebab "di luar tabel (titik X °C; tabel A sampai B °C)", jadi set point itu `belum_dihitung`. `FurnaceProfile` menahan set point > 500 °C dan `RefrigeratorProfile` < 0 °C (keputusan pemilik).
- **Celah di dalam rentang tidak diubah:** tabel sensor Recorder tidak punya titik 10 °C dan tabel meter U95 Recorder tidak punya -20/10 °C, padahal `index_temps` Recorder punya. Index 10 °C tetap membaca titik terdekat (0 °C) seperti sebelumnya; perilaku master di sana belum diadu.
- **Penerbitan (penahanan keras, keputusan pemilik 3 Des 2026):** peringatan yang bisa dilewati `abaikan_peringatan` tidak cukup. `EnclosureProfileBase::penahanTerbit()` menyusun ulang set point dari pembacaan mentah (`sesudah_adjustment`, `GridSensorMentah`) lewat `hitungPerGrup()` dan menambah butir `enclosure_luar_jangkauan` untuk set point yang ditahan aturan pemilik atau di luar tabel; `VolumetricGlasswareProfile::penahanTerbit()` menambah `volumetric_luar_jangkauan` untuk kapasitas B10-2. Approve API, tombol Setujui panel, dan job `GenerateCertificate` membaca hook yang sama (`PenahananProfil::periksa()`), jadi sesi itu tidak terbit sebagian dan sesi LAMA yang dulu dihitung dengan nilai tepi ikut tertahan. Tafsiran untuk TM: batas eksklusif, tepat 500 °C (Furnace) dan tepat 0 °C (Refrigerator) tetap dihitung dan bisa terbit. Dijaga `EnclosureLuarJangkauanDitahanTest` dan `ParitasBuretPipetUkurTest::test_sesi_lama_kapasitas_b10_2_ditahan_keras_di_gerbang_terbit`. Lihat laporan `sidik-dokumentasi/2026-12-03/olah-data/LAPORAN-LUAR-JANGKAUAN.md`.

## 10. Index Recorder 10 °C ditahan (E26-1, keputusan pemilik 3 Des 2026, cabang `fix/tahan-recorder-10c`)

- **Temuan (penjaga-angka, `PARITAS-PR326.md`):** `Index_Kalibrator` Recorder memuat 10 °C, tetapi `koreksi_sensornew`, `U95_Sensor`, dan `Tabel_u95Rec` tidak punya baris 10. Master `VLOOKUP(…,0)` memberi #N/A, lalu `IFNA(…,"")` membuat `U25` kosong. Aplikasi memakai baris terdekat, yaitu 0 °C.
- **Keputusan:** sesi Enclosure Recorder dengan index 10 °C DITAHAN. Angka hitungan tidak diubah; `hitungPerGrup()` tetap memakai baris 0 °C. Yang berubah hanya penerbitan.
- **Batas:** batasnya diturunkan dari aturan index yang sama dengan master (`MATCH(MIN(ABS(Index − rata)))`, seri ke titik lebih rendah) atas daftar index Recorder `-20, 0, 10, 25, …`. Hasilnya: index 10 dipakai bila rata-rata pembacaan termokopel lebih dari 5 °C dan paling tinggi 17,5 °C. Tepat 5 °C memakai index 0 dan tidak ditahan; tepat 17,5 °C memakai index 10 dan ditahan. Yang dibaca adalah rata-rata pembacaan tiap termokopel, sama seperti master, bukan angka set point.
- **Aturan di kode:** aturannya umum, yaitu "index ada di daftar index tetapi tabel yang rentangnya mencakup index itu tidak punya baris tepat di situ" (`TabelKalibratorEnclosure::adaBaris*`, `EnclosureCalculator::periksaJangkauanSensor`). Dari data `tabel-kalibrator-enclosure.json` saat ini aturan itu hanya mengena index Recorder 10 °C: tabel meter U95 Recorder Type K/N di semua kanal dan tabel sensor koreksi/U95 Recorder Type K/N. Tabel Yokogawa/Constant tidak punya celah index.
- **Gerbang:** `EnclosureProfileBase::penahanTerbit()` dibaca approve API, panel, job `GenerateCertificate`, dan revisi D2 (`RevisiSertifikat`, `PINTU_REVISI`). Sesi lama ikut tertahan karena hook membaca baris termokopel mentah (`CalibrationSession::pembacaanTahanTerbit`). Hook tidak lagi menjalankan `hitungPerGrup()`: daftar sesi memanggilnya di tiap baris. Relasinya di-eager-load di `CalibrationController::RELASI`, jadi jumlah query daftar tidak tumbuh per sesi.
- Dijaga oleh `EnclosureLuarJangkauanDitahanTest`.

## Saklar B10-1 / GR-1 (8 Des 2026)

Keputusan pemilik: keterulangan sel kosong menjadi saklar `volumetrik_graduated.keterulangan_sel_kosong` (`database/data/parameter-keputusan-metode.json`), satu tempat untuk Gelas Ukur, Buret, dan Pipet Ukur (`VolumetricGlasswareCalculator::hitungSesi`, cabang Graduated). Bawaan `titik_nyata` = perilaku sebelumnya (AGENTS.md: `IFERROR(...,"")` tidak ditiru), sertifikat tidak berubah dan ekspektasi lama tidak diubah. Pilihan `ikut_master_nol` memakai `PERHITUNGAN!H55` dengan lima nol hantu (H55 0,035379817; `J50 = I48` = 0,3373059190207) dan dikunci oleh `test_b10_1_saklar_ikut_master_nol_u95_sama_j50_master` (15 kasus) dan `test_gr1_saklar_ikut_master_nol_sama_master`. Pilihan non-bawaan hanya berlaku lewat `penetapan` registri (Studio) dan tanggal sesi; catatan audit berganti kode `volumetric_keterulangan_ikut_master_nol`.
