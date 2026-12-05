# Perintah frontend: akun mandiri, akun menunggu, lacak di balik login

Untuk: aplikasi Lab (`sidik-calibration-mobile`), aplikasi Pelanggan (`sidik-pelanggan-mobile`),
dan Sidik Studio (`studio-web`). Berdiri sendiri; kontrak induk ada di
`docs/kontrak-api.md` (lab) dan `docs/kontrak-api-pelanggan.md` §16 (pelanggan).

## Keputusan pemilik 5 Des 2026

Menggantikan "Akun Lahir dari Undangan" (18 Sep 2026) dan "lacak tanpa login" (4 Des 2026):

1. Lacak tanpa login DICABUT. Lacak hanya untuk pengguna pelanggan yang sudah masuk, dan hanya
   alat perusahaannya sendiri.
2. "Masuk dengan Google" pelanggan: email Google yang belum terdaftar dibuatkan akun. Akun baru
   belum terhubung ke perusahaan, jadi tidak melihat data apa pun sampai admin/super admin
   menghubungkannya (ISO/IEC 17025 4.2).
3. Karyawan lab baru boleh mendaftar sendiri; akunnya menunggu persetujuan admin/super admin,
   yang memilih perannya.
4. Tiap akun baru memicu pemberitahuan ke admin dan super admin (notifikasi database + push +
   `audit_logs`) dan tampil di daftar "Akun menunggu".

Server tidak pernah mempercayai tombol yang disembunyikan: semua aturan di bawah ditegakkan API.

## 1. Aplikasi Pelanggan

### 1.1 `POST /api/pelanggan/v1/masuk/google` `{id_token, nama_perangkat?}`

| HTTP | Badan | Tindakan aplikasi |
|---|---|---|
| 200 | `{data: {token, kedaluwarsa_pada, kemampuan, user}}` | Seperti sebelumnya |
| **202** | `{"status":"menunggu_persetujuan","pesan":"..."}` — TANPA token | Layar "Akun Anda menunggu persetujuan PT Sidik". Jangan simpan sesi. Tombol "Coba masuk lagi" memanggil endpoint yang sama; 202 lagi = masih menunggu |
| 403 | `kode: akun_belum_terdaftar`, `data.ada_undangan: true` | Email punya undangan tertunda: arahkan ke layar Terima Undangan |
| 403 | `bukan_akun_pelanggan` · `akun_nonaktif` · `email_google_belum_terverifikasi` | Seperti sebelumnya. `akun_nonaktif` juga berarti pendaftaran DITOLAK admin |
| 409 | `akun_google_bentrok` | Seperti sebelumnya |
| 429 | `terlalu_sering` | Terlalu banyak akun baru dari jaringan ini (5/jam per IP) atau percobaan masuk |
| 503 | `masuk_google_tidak_tersedia` | Tawarkan email + sandi |

Akun baru memakai nama dari akun Google dan sandi acak (pengguna tidak tahu sandinya; kalau ingin
masuk dengan email + sandi, pakai Lupa sandi). Setelah disetujui, masuk Google berikutnya = 200 + token.

### 1.2 Lacak: `GET /api/pelanggan/v1/lacak?q=<teks>` (perlu token)

- DICABUT (jawab 404): `POST /lacak`, `GET /lacak/sertifikat/{s}/unduh`. Hapus layar lacak tanpa login.
- Header sama dengan rute data lain (Bearer + `X-Perusahaan-Id` bila anggota beberapa perusahaan).
- `q` wajib, maks 120 karakter. Dicocokkan ke nomor seri (tidak peduli spasi/tanda baca), nomor order
  (nomor paket atau Order Number di sertifikat), atau kode akses alat dari admin (`XXXXX-XXXXX`, boleh
  huruf kecil/tanpa tanda minus). `per_page` opsional (1–100, bawaan 20).
- Respons = bentuk `GET /alat` persis (`data[]` objek alat + `meta {total, per_page, current_page,
  last_page, jendela_segera_hari}`). Pakai parser dan kartu alat yang sama. Tidak ada hasil = 200
  `data: []` (tampilkan "Alat tidak ditemukan di perusahaan Anda").
- Akun menunggu/tanpa perusahaan: 403 `akun_belum_diverifikasi` atau 404. 429 `terlalu_sering`
  (30/menit per pengguna).
- Unduh sertifikat dari hasil lacak: `GET /sertifikat/{id}/unduh` seperti biasa.

## 2. Aplikasi Lab

### 2.1 Daftar: `POST /api/daftar`

```json
{ "name": "Calon Teknisi", "email": "calon@lab.test", "password": "minimal8karakter",
  "password_confirmation": "minimal8karakter", "employee_id": "SDK-0123", "departemen": "Kalibrasi Suhu" }
```

- `201 {"status":"menunggu_persetujuan","message":"..."}` → layar "Pendaftaran diterima, tunggu
  persetujuan admin". Jawaban SAMA juga bila email/ID pegawai sudah terdaftar (tidak ada akun kedua);
  jangan menampilkan "email sudah terdaftar".
- `422` validasi (nama, email, sandi min 8 + konfirmasi). `429 terlalu_sering` (5/jam per IP).
- Login sebelum disetujui: `POST /api/login` → `403 {"kode":"akun_menunggu_persetujuan"}`.
  Bercabang pada `kode`, bukan kalimat. Ditolak admin → `403` "Akun ini nonaktif".

### 2.2 Akun menunggu (admin & super admin)

- `GET /api/akun-menunggu?q=&jenis=pelanggan|lab&per_page=` → `data[]`:
  `{id, name, email, jenis, employee_id, departemen, created_at, role, status, lewat_google}`,
  terbaru dulu, `meta {total, per_page, current_page, last_page}`.
- `POST /api/akun-menunggu/{id}/setujui`
  - pelanggan: `{"customer_id": 12}` wajib (pilih dari daftar perusahaan lab ini; ID lain → 422
    `errors.customer_id`). Hasil: akun aktif + anggota perusahaan (PIC utama bila perusahaan belum
    punya anggota aktif, selain itu staf).
  - lab: `{"role": "teknisi"}` atau `"admin"` wajib (`viewer`/lainnya → 422 `errors.role`).
- `POST /api/akun-menunggu/{id}/tolak` `{"alasan": "..."}` (opsional, maks 500) → akun `nonaktif`.
- `404` = akun lab lain atau sudah tidak menunggu (segarkan daftar). `409 sudah_diputus` = admin
  lain memutus lebih dulu. Teknisi/viewer `403`.
- Notifikasi: kategori `akun_menunggu`, `tautan {tipe: "akun_menunggu", id}`, dan
  `tujuan: "akun_menunggu"` (persis, tanpa `:id`) di data push DAN di baris database →
  buka layar Akun menunggu.

## 3. Sidik Studio

- Token Studio (`X-Klien: sidik-studio`, akun super admin) diterima `/api/akun-menunggu*` — rutenya
  `aplikasi:internal,studio` + `role:admin` (super admin lewat aturan K-49-14). Layar "Akun menunggu"
  memakai kontrak §2.2 apa adanya.

## 4. Kesehatan

`GET /api/health` menambah `surel: {driver, siap}`. `siap: false` berarti email lupa sandi/OTP tidak
benar-benar terkirim (mis. `driver: "log"`). Tidak ada host/user/sandi di respons.

## 5. Penjaga di server

`AkunMandiriTest`, `MasukGoogleTest`, `LacakAlatTest`, `IsolasiPerusahaanTest::test_lacak_tidak_menembus_perusahaan_lain`,
`PintuDaftarMandiriTertutupTest` (akun pending/tanpa perusahaan ditolak di setiap rute data pelanggan),
`HealthSurelTest`.
