# Perintah frontend: Studio mengelola standar acuan per alat + Simpan langsung Data Acuan

Berlaku 9 Des 2026. Untuk klien Sidik Studio. Dasarnya keputusan pemilik 9 Des 2026
(`docs/permintaan-user-7.md` §63): standar acuan = standar milik PT Sidik sendiri, ditautkan ke
alat SEBAGAI DATA (satu standar fisik boleh melayani banyak alat), dan menyunting standar / tabel
koreksi di Studio berlaku SEKARANG untuk sesi baru oleh satu orang setelah dampaknya ditinjau.
Sesi dan sertifikat yang sudah ada TIDAK berubah (angkanya beku per sesi; versi lama hanya
dipensiunkan).

## Gerbang

Semua rute: `Authorization: Bearer <token studio>`, `X-Klien: sidik-studio`, `X-Versi-Klien`, akun
Studio, **peran `super_admin`**. Peran lain / token lab = 403 seragam. Standar atau versi lab lain =
404. Galat: `{message, kode?, rincian?}`; validasi Laravel `{message, errors:{...}}` (422).
Jatah: baca `studio-baca` (300/mnt); `PUT alat-standar` 20/mnt; simulasi 6/mnt; simpan-langsung
20/mnt, per pengguna; 429 membawa `Retry-After`.

## 1. Standar per alat

Kunci alat = `kode` profil (`conductivity_meter`, `micrometer`, ...), sama dengan
`CalibrationProfile::kode()`.

Sumber daftar:
- `sumber: "bawaan"` = belum ada baris di tabel; lembar kerja memakai daftar bawaan profil (sama persis
  seperti sebelum fitur ini). Daftar yang dikirim adalah standar yang tertaut oleh daftar bawaan itu.
- `sumber: "tabel"` = daftar ditetapkan lewat Studio; HANYA standar ini yang tampil di baris
  "Standard Used" lembar kerja, urut `urutan`. Baris tercetak yang memang belum terdaftar di master
  (`baris_tidak_terdaftar`) tetap tampil di lembar sebagai `terdaftar:false`.

### `GET /api/studio/alat-standar`
```json
{"data":[{"kode":"conductivity_meter","nama":"Conductivity Meter","kode_paket_acuan":"conductivity_meter",
          "sumber":"bawaan","jumlah_standar":5}]}
```
`kode_paket_acuan` null bila profil belum punya data acuan berversi.

### `GET /api/studio/alat-standar/{kode}`
```json
{"data":{"kode":"micrometer","nama":"Micrometer","kode_paket_acuan":"micrometer",
  "paket_acuan":{"id":3,"versi_aktif_id":12,"nomor_versi_aktif":2},
  "sumber":"tabel",
  "standar":[{"standard_id":41,"nama":"Gauge Block Set","merk":"Mitutoyo","model":null,"serial_number":"GB-1",
              "no_sertifikat":"SNSU/2025/P-0142","tertelusur_ke":"SNSU-BSN","berlaku_sampai":"2027-03-01",
              "masih_berlaku":true,"label":"Gauge Block Set","label_cetak":null,"urutan":0,"dihapus":false}],
  "baris_tidak_terdaftar":[{"label":"...","label_cetak":null}]}}
```
`paket_acuan` null bila tidak ada paket. `versi_aktif_id` dipakai membuka layar Data Acuan
(tabel koreksi) alat itu. `{kode}` tak dikenal = 404.

### `PUT /api/studio/alat-standar/{kode}/standar`
Menggantikan SELURUH daftar tertaut. Daftar kosong = kembali ke bawaan profil.
```json
{"standar":[{"standard_id":41,"label_cetak":"Tulisan di kertas","urutan":0},{"standard_id":57}],
 "alasan":"min. 10 karakter, maks. 500"}
```
- `standar` wajib ada (boleh `[]`), maks. 50, `standard_id` tidak boleh kembar; `label_cetak` opsional
  (menimpa tulisan di baris lembar); `urutan` opsional (bawaan: urutan dikirim); `hanya_cetak` opsional
  (bool, bawaan false): true = standar ikut tercetak di sertifikat tetapi bukan baris lembar kerja
  (mis. termometer master, standar yang sudah dipakai sesi lama). Item GET membawa `hanya_cetak` dan
  `bukan_acuan`; kirim balik apa adanya saat menyimpan.
- Standar lab lain / tidak ada = 404 (tak ada yang tersimpan). Standar thermohygro (`parameter_kondisi`
  terisi) = 422 `standar_bukan_acuan`.
- 200 → bentuk yang sama dengan `GET {kode}`. Berlaku langsung untuk lembar kerja BARU
  (`GET /api/calibrations/lembar-kerja`, baris `usage_check`); bentuk baris tidak berubah.
- Audit: satu baris `audit_logs` per simpan (`entity_type=standar_profil`, `entity_id`=id organisasi,
  `old_data`/`new_data` = `{kode_profil, sumber, standar:[{standard_id,label_cetak,urutan}]}`,
  `changed_by`, `note`=alasan, waktu). Itulah versi sebelum/sesudah.

Mengubah identitas standar (nama, nomor sertifikat, tanggal, dst.): rute yang sudah ada
`PUT /api/studio/standards/{id}` (`docs/perintah-frontend-studio-pengguna.md`). Berlaku langsung untuk
lembar & sesi baru; jejak lewat `audit_logs` entitas `standards`; sesi yang sudah tersimpan tidak
dihitung ulang.

## 2. Simpan langsung Data Acuan (satu orang, berlaku sekarang)

Alur layar: buat draf (`POST /api/studio/data-acuan/paket/{kode}/draf`) → sunting sel
(`PUT .../versi/{v}/sel`) → **simulasi dampak** → tampilkan dampak → **Simpan**. Jalur dua orang
(ajukan/aktifkan di rute lab) tetap ada dan tidak berubah.

### `POST /api/studio/data-acuan/versi/{versi}/simulasi` (rute #366, dipakai ulang) → 201
Menjalankan simulasi yang SAMA dengan jalur lab terhadap semua sesi tersimpan profil itu.
```json
{"message":"Simulasi selesai.","data":{"status":"terbaru","id":88,"isi_sha256":"...","dijalankan_oleh":1,
 "selesai":"2026-12-09T10:00:00+07:00","ringkasan":{"terbit_cetak_berubah":0,"sesi_gagal":0,"...":0},
 "wajib_diakui":["terbit_cetak_berubah"]}}
```
Laporan rinci (sesi mana, angka mana, angka cetak mana bergeser): `GET /api/data-acuan/versi/{versi}/simulasi`
→ `data.laporan`. Tampilkan sebelum Simpan.

### `POST /api/studio/data-acuan/versi/{versi}/simpan-langsung`
```json
{"simulasi_id":88,"alasan":"min. 10 karakter","pengakuan":{"terbit_cetak_berubah":"alasan >= 10 karakter"}}
```
- `simulasi_id` = id yang tadi ditampilkan (bukti dampak sudah ditinjau). Bukan simulasi terakhir versi
  itu → 422 `simulasi_tidak_cocok` (`rincian.simulasi_terakhir_id`).
- `pengakuan`: wajib untuk butir di `wajib_diakui` (aturan yang sama dengan jalur lab).
- 200:
```json
{"message":"Versi v3 aktif, berlaku mulai 2026-12-09 untuk sesi baru.",
 "data":{"versi_id":14,"paket":"micrometer","nomor":3,"status":"aktif","berlaku_mulai":"2026-12-09",
         "simulasi_id":88,"jalur":"satu_orang_keputusan_pemilik_2026-12-09"}}
```
- Galat (semua `{message, kode}`, 422 kecuali dicatat): `simulasi_belum_ada`, `simulasi_tidak_cocok`,
  `simulasi_kedaluwarsa` (isi draf atau sesi profil berubah sesudah simulasi: jalankan ulang),
  `simulasi_gagal`, `pengakuan_wajib` (`rincian.butir`), `status_tidak_sesuai` (bukan draf),
  `rentang_bentrok` (ada versi aktif yang mulai SESUDAH hari ini).
- Versi aktif sebelumnya dipensiunkan (isinya tidak diubah). Beberapa simpan dalam satu hari
  diperbolehkan (nomor versi terbesar menang). Sesi/sertifikat lama memegang versi stempelnya.
- Log `paket_acuan_log`: aksi `ajukan` lalu `sahkan` dengan pelaku, alasan, `simulasi_id`, ringkasan,
  pengakuan, dan `rincian.jalur` = `satu_orang_keputusan_pemilik_2026-12-09`. Pemisahan wewenang BR-08
  dikesampingkan HANYA di rute ini.

## 3. Sertifikat mengikuti daftar tertaut (keputusan pemilik 9 Des 2026)

Bila sebuah alat punya baris `standar_profil` (`sumber:"tabel"`), kolom "Standard Used" pada snapshot
sertifikat BARU hanya memuat standar yang tertaut (yang dicentang teknisi dan tertaut tetap tercetak;
yang tak tertaut tidak). Dikecualikan: standar yang dipakai rumus profil (`standarTambahanSesi`).
Urutan cetak tidak berubah (`urutan` milik lembar kerja) dan `label_cetak` hanya teks kertas lembar,
bukan nama di sertifikat. Tanpa baris tautan: sertifikat identik. Snapshot yang sudah tersimpan/terbit
tidak dibangun ulang kecuali lewat `sertifikat:bangun-ulang` (tinjau dry-run dulu). Angka tidak dibaca
dari tabel ini. `standar-profil:semai` mengisi juga standar master-selalu-cetak dan standar yang sudah
dipakai sesi tersimpan sebagai `hanya_cetak`, sehingga sertifikat sesi yang ada tidak berubah.

## 4. Ganti standar + berlaku segera di semua perangkat (11 Des 2026)

### `POST /api/studio/standards/{id}/ganti` (super_admin, jatah `studio-kelola-tulis`) → 201
Standar dikalibrasi ulang / unitnya diganti. Body = isian standar baru (aturan sama dengan `POST /standards`:
`nama` wajib; kolom lain yang tidak dikirim DISALIN dari standar lama) + `alasan` (10-500 huruf, masuk
`audit_logs`) + `pensiunkan_lama` (bool, bawaan true).
```json
{"nama":"Gauge Block Set","no_sertifikat":"SNSU/2026/P-0042","berlaku_sampai":"2028-06-30","alasan":"kalibrasi ulang 2026"}
```
- Membuat baris standar BARU; semua alat yang menautkan yang lama (baris `standar_profil` maupun daftar bawaan
  profil) pindah ke yang baru dengan label/urutan/`hanya_cetak` yang sama (satu `audit_logs` `standar_profil`
  per alat, catatan "Ganti standar #lama dengan #baru"); yang lama dihapus-lunak (bisa dipulihkan).
- Serial yang sama dengan standar lama boleh (yang lama dipensiunkan). Standar lab lain = 404. Isian thermohygro
  (`parameter_kondisi`) saat yang lama tertaut ke alat = 422 `standar_bukan_acuan`.
- 201: `{"data":{"baru":{...StandardResource},"lama_id":3,"lama_dipensiunkan":true,"profil_dipindah":["micrometer"]}}`.
- Riwayat: sesi dan sertifikat lama tetap menunjuk standar lama (relasi `withTrashed`, angka beku); hanya lembar
  kerja dan sesi BARU memakai yang baru. Tidak menyentuh rumus.

### `konfigurasi_versi` (GET /me/permissions) kini ikut berubah oleh tautan standar-alat
`standar_profil` ditambahkan ke stempel versi (hitungan, `max(updated_at)`, `max(id)`), jadi `PUT alat-standar/{kode}/standar`
dan "Ganti" menaikkan versi. HP/Windows membandingkan versi saat app kembali ke depan, saat lembar kerja dibuka, dan tiap
tarikan berkala, lalu menarik ulang daftar standar dan lembar kerja tanpa update app.
