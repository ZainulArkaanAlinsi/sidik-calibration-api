# Penahanan penerbitan sertifikat per jenis alat (18 Nov 2026)

Keputusan pemilik 18 Nov 2026: **sertifikat salah di lab terakreditasi lebih berbahaya daripada sertifikat
tertunda.** Tujuh jenis alat tidak bisa diterbitkan sampai Technical Manager (TM) menjawab butir yang
bersangkutan di `SIDIK-PERTANYAAN-UNTUK-TECHNICAL-MANAGER.md`. Sumber penilaiannya peta 48 profil
(rating "JANGAN TERBITKAN"). **Yang ditahan hanya penerbitan.** Mengisi lembar, pratinjau, simpan, dan
hitung tetap jalan, dan tidak satu angka pun diubah (aturan olah data butir 5).

## Lepas tahan 4 Des 2026 (keputusan pemilik)

Sistem harus bergerak cepat; penahanan keras terasa seperti bug bagi klien. Prinsip baru: sertifikat terbit
dengan pilihan bawaan yang paling aman (setara workbook master; bila master meragukan, U yang lebih besar),
pilihan rumus yang diperdebatkan jadi saklar `parameter_metode` yang bisa diubah TM lewat Studio (jejak
audit penetapan), dan penahanan hanya untuk angka yang memang tidak bisa dihitung, sebagai `belum_dihitung`.

| Jenis alat | Sebelum | Sesudah |
|---|---|---|
| Timbangan kg (TM-1) | ditahan config | dilepas; saklar `timbangan.sumber_ui_koreksi_kg` bawaan `master` (ui = U mentah, U95 = workbook kg) |
| Proving Ring (TM-4) | ditahan config | dilepas; saklar baru `proving_ring.pita_cmc`: `master` (bawaan, `AC22`, 22,4 kgf pada sampel), `lampiran` (2,3), `beban_alat` (6,1) |
| Picnometer (TM-7) | ditahan config | dilepas; kapasitas < 12,5 mL (1, 10 mL; master `#N/A`) jadi `belum_dihitung` (B10-2) |
| Bath (TM-8) | ditahan config | dilepas tahap 2 (4 Des): saklar `bath.radiasi_pembebanan` bawaan `terbesar` (per set point, max U95 aturan jenis lain dan nol master 12 Nov); semua titik bertanda perlu dicek TM |
| Tekanan x3 (P-1/P-2/P-11) dan Piston x4 (G-2/G-7/G-8) | ditahan log metode bila terpicu | dilepas tahap 2 (4 Des): saklar `<profil>.versi_metode` (`terbesar` bawaan, `benar`, `master`); titik yang memicu cacat master bertanda perlu dicek TM |
| Enclosure Furnace > 500 °C, Refrigerator < 0 °C (#326) | ditahan per aturan suhu | aturan suhu dicabut; Type N mengikuti master (tabel -20 sampai 1000 °C) |
| Enclosure index di luar tabel / tanpa baris (Type K 500-1000 °C, -20 °C, Recorder 10 °C; #326/#327) | sesi ditahan | `belum_dihitung` per titik ("data tabel sensor kosong, isi di Studio"); titik lain terbit (PERINGATAN `titik_tidak_terhitung`). Hanya hasil tersimpan BASI titik seperti itu yang masih ditahan, lepas lewat `kalibrasi:hitung-ulang` |
| Buret < 12,5 mL, Gelas Ukur < 5 mL (#326) | `belum_dihitung` + tahan | tidak berubah |

### Tahap 2 (4 Des 2026): Tekanan, Piston, Bath

Keputusan pemilik yang sama, diperluas: semua yang masih ditahan dilepas. Bawaan tiap saklar `terbesar` (U95 =
max dua versi yang sudah dihitung berdampingan), dan setiap titik yang angkanya bergantung pada pertanyaan TM yang
belum dijawab menyimpan penanda di jejak (`type_b_components.penanda_metode`, Enclosure: baris `sumber` =
`penanda_metode`) plus kolom terindeks `uncertainty_calculations.perlu_cek_tm` (diisi `UncertaintyCalculation::save()`
dari jejak). API: `titik[].perlu_cek_tm`, `titik[].penanda_metode`, dan saringan `GET /api/calibrations?perlu_cek_tm=1`
untuk layar Studio "perlu dicek TM". Sertifikat tetap terbit.

- Tekanan: koreksi standar UP tetap versi benar pada `terbesar` (T-11 master membaca kolom U95 sebagai koreksi);
  `master` mencetak koreksi master. SPMK tidak memicu cacat: tiga pilihan sama, tanpa penanda.
- Piston: V20 versi benar pada `terbesar`; G-9 tidak memicu penanda.
- Bath: aturan nol master 12 Nov (commit aebf277c, `PERHITUNGAN U95%!N31/N32`, Recorder `DATABASE!V7:W7`) jadi
  pilihan `nol_master_12nov`. Data standar enclosure 2026 (7 dari 16 baris di bawah master) adalah data lapis 1:
  diperbaiki lewat Studio, bukan saklar. SP6 Yokogawa `M151` atau `M180` belum terbukti dari sel master, jadi BELUM
  jadi saklar; set point 6 Yokogawa/Constant diberi penanda.
- Hasil tersimpan sebelum tahap 2 (tanpa penanda) dibaca sebagai pilihan `benar` (Tekanan/Piston; basi hanya bila
  versi master lebih besar) atau `aturan_jenis_lain` (Bath; selalu basi), ditahan `hasil_tersimpan_basi_saklar`
  sampai dihitung ulang.

**Mengganti saklar (atau bawaannya) tidak mengubah hasil yang sudah tersimpan.** Pilihan baru berlaku saat sesi
dihitung (simpan/preview) atau dihitung ulang (simpan ulang lembar, `kalibrasi:hitung-ulang`); pada tanggal kalibrasi
sesi itu. Bawaan registri tidak berlingkup tanggal, jadi hitung ulang sesi LAMA pun memakai bawaan yang baru (untuk
`proving_ring.pita_cmc` dan `timbangan.sumber_ui_koreksi_kg` sejak 4 Des: `master`). Sertifikat yang sudah terbit tetap
beku (snapshot); mengubahnya hanya lewat revisi.

**Hasil tersimpan basi ditahan, bukan diterbitkan** (temuan 1 TINJAU-PR329). Sesi Proving Ring dan Timbangan kg yang
baris tersimpannya dihitung dengan pilihan saklar selain yang berlaku sekarang ditahan di ketiga pintu (approve API,
panel, job) dengan butir `hasil_tersimpan_basi_saklar` ("jalankan hitung ulang"). Pilihan yang dipakai dibaca dari jejak
baris (`gaya_budget.pita_cmc`, baris lama tanpa kunci = `lampiran`; keterangan "U mentah" di budget Weighing kg).
Hitung ulang otomatis di pintu sengaja tidak dipakai: hook dipanggil tiap baris daftar sesi, dan angka yang berubah di
approve/job bukan angka yang dilihat penyetuju. Sebelum deploy, pemilik sebaiknya menghitung (baca saja) sesi
`proving_ring`/`timbangan` kg yang `menunggu_approval` atau `disetujui` tanpa sertifikat terbit.

Daftar `profil_ditahan` masih di `config/sertifikat.php` (hook `penahanTerbit()` tetap); pindah ke data yang
bisa disunting Studio dengan audit adalah PR berikutnya.

## Tujuh jenis alat (keadaan 18 Nov sampai 4 Des 2026)

| Jenis alat | Kode profil | Butir TM | Cakupan | Sumber penahanan |
|---|---|---|---|---|
| Timbangan **kg** | `timbangan` | TM-1 | varian `kg`, DAN varian apa pun yang tidak cocok dengan skala fisik alat bukan-gram (lihat bawah). Gram & substitusi yang cocok dengan skalanya tidak | `config/sertifikat.php` `profil_ditahan` |
| Proving Ring | `proving_ring` | TM-4 | semua sesi | config |
| Bath | `bath` | TM-8 | semua sesi | config |
| Picnometer | `picnometer` | TM-7 | semua sesi | config |
| Pressure Gauge | `pressure_gauge` | TM-3 | sesi yang memicu cacat master P-1/P-2/P-11 | log metode (sudah ada sejak 28 Sep) |
| Vacuum Gauge | `vacuum_gauge` | TM-3 | idem | log metode |
| Differential Pressure | `differential_pressure` | TM-3 | idem | log metode |

Tekanan SENGAJA tidak ditulis di config: penahanannya sudah ada, bersyarat (kalibrator SPMK tidak
terkena cacatnya, keputusan 28 Sep), dan dilepas lewat jawaban TM di
`database/data/log-metode-tekanan-piston.json`. Menulis `pressure_gauge` di config berarti menahan
SEMUA varian termasuk SPMK; itu keputusan pemilik, bukan efek samping.

## Cara kerja: satu daftar, satu hook, tiga pintu

```
config/sertifikat.php  profil_ditahan  ──┐
log metode Tekanan/Piston ───────────────┤  CalibrationProfile::penahanTerbit($sesi)   (satu hook)
                                         │      ├─ CalibrationValidator → temuan ERROR `menunggu_keputusan_tm`
                                         │      └─ App\Services\PenahananProfil::periksa($sesi)
                                         │             ├─ pintu 1  CalibrationController::approve()   → 422 `profil_ditahan`
                                         │             ├─ pintu 2  tombol Setujui panel               → notifikasi
                                         │             └─ pintu 3  job GenerateCertificate            → sertifikat `gagal`
```

- **Hook** `CalibrationProfile::penahanTerbit()` sudah dipakai Tekanan dan Piston sebelum ini. Kelas
  dasarnya sekarang membaca daftar config (lewat `PenahananProfil::butirDariConfig()`); profil yang
  menimpanya wajib memanggil `parent::penahanTerbit()` (Tekanan dan Piston sudah; dijaga
  `ProfilDitahanTest::test_profil_lain_tidak_ditahan_dan_semua_kode_terdaftar_dibaca_hook_profilnya`).
  Tidak ada mekanisme kedua.
- **Varian.** Entri ber-`varian` hanya menahan sesi bervarian itu; profil yang varian-nya per sesi
  menimpa `CalibrationProfile::varianPenahan()` (Timbangan sudah, aturannya sama dengan hitungannya).
  Varian yang tidak bisa ditentukan pada entri ber-`varian` ikut ditahan.
- **Timbangan: skala fisik, bukan pilihan teknisi (R2-9, 19 Nov 2026).** Dulu penahanan hanya membaca
  `spesifikasi_alat.varian_master`, jadi timbangan 100 kg yang dihitung sebagai `substitusi` atau `gram`
  lolos tanpa peringatan dan terbit ("pilihan teknisi menang"). Sekarang `TimbanganProfile::penahanTerbit()`
  menahan JUGA bila varian yang dipilih berbeda dari varian skala fisik alat dan skala itu bukan gram.
  Skala fisik = `VarianMasterTimbangan::bawaanUntuk()` dari satuan dan `range_max` baris ALAT (jatuh ke
  `spesifikasi_alat` hanya bila alatnya tidak mengisi): satuan `g` = gram, kapasitas di atas 200 kg =
  substitusi, selain itu kg (lampiran LK-285-IDN no. 12; tidak ada ambang baru). Alat bersatuan `g` tidak
  terpengaruh; varian yang cocok dengan skalanya tetap mengikuti entri config (kg ditahan, substitusi
  di atas 200 kg tidak). Pesannya menyebut varian yang dipilih dan skala alatnya; butirnya meminjam alasan dan
  rujukan TM dari entri `timbangan`, jadi menghapus entri itu melepas keduanya.
  Akibat praktis: alat yang `satuan`/`range_max`-nya salah di master data sekarang tertahan sampai Master
  Data membetulkan alatnya (arah yang aman). `GET /categories/{kode}` tetap melaporkan `varian: ["kg"]`;
  klien tidak boleh menyimpulkan bahwa varian lain pasti lolos.
- **Entri yang rusak tetap menahan** (bukan array, alasan kosong, `varian` kosong): salah ketik tidak
  boleh diam-diam melepas. Kode yang tidak terdaftar sebagai profil ditolak `ProfilDitahanTest`.

## Perilaku menurut keadaan sesi

| Keadaan | Yang terjadi |
|---|---|
| `draft` / `perlu_revisi` | Bebas diisi, dipratinjau, disimpan, dihitung. Respons sesi membawa `penerbitan_ditahan.ditahan: true`. |
| `menunggu_approval` | `approve` (API dan panel) dijawab `422 profil_ditahan` sebelum pemeriksaan lain. Status tidak berubah, nomor yang diketik belum terpakai, tidak ada job, satu baris `audit_logs` `penerbitan_ditahan`. |
| `disetujui`, sertifikat belum ada atau `menunggu_generate` (disetujui SEBELUM penahanan dipasang) | Sesi tetap `disetujui` (tidak dimundurkan). Job penerbitan menolak: baris sertifikat dijadikan `gagal` (nomor yang sudah dipegang tetap; tanpa PDF), admin dapat notifikasi `SertifikatGagal` berisi alasannya, dan audit mencatat pintu `job_terbit`. Penyapu `sertifikat:sapu-tertunda` tidak mendorongnya lagi (hanya `menunggu_generate`). |
| sertifikat `gagal` | "Terbitkan ulang" menjalankan job yang sama: tetap `gagal` dan tercatat lagi sampai penahanan dilepas; sesudah dilepas tombol itu menerbitkannya seperti biasa. |
| sertifikat `terbit` | Tidak disentuh. `penerbitan_ditahan.ditahan` untuk sesinya `false` (yang ditahan penerbitan BARU). |
| sertifikat ditarik (K-50-03), terbit ulang `-R<n>` | Lewat `approve()`, jadi ditahan juga. |
| `ReviseCertificate` (revisi sertifikat yang sudah terbit) | Tidak diubah paket ini; lihat "Belum dicakup". |

## Melepas satu jenis alat (PR kecil, bukan env)

Jawaban TM masuk, lalu satu PR:

1. Hapus entri jenis alat itu dari `config/sertifikat.php` `profil_ditahan` (Timbangan: hapus
   `'kg'` dari `varian` kalau hanya satu varian yang dijawab; hapus seluruh entri kalau semuanya).
   **Tekanan:** jawab di log metode (versi baru yang menurunkan `tahan_terbit`), bukan di config.
2. Sesuaikan penjaga: hapus kasusnya dari `ProfilDitahanTest::jenisAlatDiConfig()` /
   `varianTimbangan()` dan dari daftar di `test_kode_di_config_terdaftar_dan_isinya_lengkap()`.
   Suite sengaja merah kalau entri hilang tanpa perubahan ini: pelepasan harus kelihatan di PR.
3. Sertakan buktinya di PR: jawaban TM, sel master yang diadu, dan angka cetak sebelum/sesudah.
   Penahanan dilepas sesudah angkanya terbukti, bukan sebelum.
4. Sesi yang sempat `gagal` karena job menolak: admin menekan "Terbitkan ulang" sesudah deploy.

JANGAN melepas lewat variabel lingkungan Render: angka di sertifikat tidak boleh bergantung pada
setelan dashboard yang bisa tertimpa sinkron blueprint.

## Jejak audit

`audit_logs.action = 'penerbitan_ditahan'`, entitas `calibration_sessions`, `changed_by` = yang menekan
(atau yang menyetujui, untuk job), `new_data` = `{pintu: approve_api | approve_panel | job_terbit,
profil, varian, rujukan_tm, alasan, status_sesi, peran_pelaku}`, `note` = pesan yang sama dengan `422`
(dipotong `AuditLog::catatan()` di 500 karakter; teks lengkap di `new_data.alasan`). Status sesi tidak
berubah, jadi baris `diubah` otomatis tidak ada; baris ini satu-satunya bukti percobaannya. Tiap klik
"Setujui" yang ditolak menulis satu baris.

## Tes

- `tests/Feature/ProfilDitahanTest.php` (sesi kosong, tiap jenis alat): `422` + status + nomor + job +
  audit, urutan di depan pemeriksaan lain, varian Timbangan, profil lain tidak terpengaruh (semua 48
  profil), melepas satu entri, config rusak, panel, job (tiga keadaan sertifikat), field klien, panjang
  kolom audit.
- `tests/Feature/ProfilDitahanDataSeederTest.php` (sesi contoh seeder): ketujuh jenis alat ditolak dengan
  data nyata, hitung/validasi tetap jalan, Tekanan bersyarat, pratinjau dan simpan tetap jalan.
- Mutan yang dicoba dan harus merah: cabut gerbang di `approve()`, cabut di panel, cabut di job, salah
  ketik kode profil di config, `varian` dilebarkan/dihapus, hook Tekanan lupa `parent::`.

## Belum dicakup (dicatat, bukan lupa)

- `ReviseCertificate` / `RevisiSertifikat` (revisi dokumen yang SUDAH terbit) tidak diubah.
- Tekanan: penahanan bersyarat dibaca dari hasil hitung tersimpan, jadi lembar yang belum pernah
  disimpan belum bisa memberi tahu klien. Klien tahu begitu simpan pertama (respons simpan membawa
  `penerbitan_ditahan`).
- Gram `xlsm2` (TM-2), Gaya (TM-5), Anak Timbangan (TM-6) dan seterusnya TIDAK ditahan: peta
  menilainya "HATI-HATI", bukan "JANGAN TERBITKAN".
- Gate MySQL penuh (3 jam) wajib sebelum modul disebut selesai; paket ini baru dijalankan di SQLite
  dan pembagian shard.
