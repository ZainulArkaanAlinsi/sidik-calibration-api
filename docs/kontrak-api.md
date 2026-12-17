# Kontrak API — apa yang dibutuhin Mobile

Dokumen ini buat @raihannazhiif (backend, [`sidik-calibration-api`](https://github.com/ZainulArkaanAlinsi/sidik-calibration-api)). Isinya daftar endpoint yang app Flutter panggil, plus bentuk JSON yang diharapkan — biar nggak ada tebak-tebakan nama field.

**Kalau ada yang mau diubah, boleh banget** — tapi kabarin dulu, jangan diam-diam, karena mobile ngoding persis ngikutin bentuk di sini. Ubah namanya di dokumen ini juga biar tetap satu sumber kebenaran.

---

## 0. Aturan Umum (berlaku buat semua endpoint)

**Base URL**: `/api` — mobile nembak ke `http://10.0.2.2:8000/api` waktu dev (itu cara emulator Android manggil `localhost` laptop).

**Auth**: token Bearer lewat header. Semua endpoint butuh ini kecuali `/health`, `/login`, dan `/verify/{qr_token}`.
```
Authorization: Bearer <token>
Accept: application/json
```

> **Update 14 Jul — bukan JWT, tapi Laravel Sanctum.** Buat mobile caranya sama persis (tetap `Authorization: Bearer <token>`, tinggal simpan stringnya), cuma bentuk tokennya beda: `1|JpQDXLhSEz...`, bukan `eyJhbGci...`. Konsekuensinya: **token Sanctum nggak punya masa berlaku, jadi nggak ada endpoint `/refresh`** dan nggak perlu logic auto-refresh di app. Token cuma mati kalau dipanggil `/logout` atau dicabut admin.

**Tanggal**: selalu format ISO 8601 (`2026-07-14T09:30:00Z`), jangan `14/07/2026` — biar Dart bisa `DateTime.parse()` langsung tanpa nebak format.

**Angka desimal**: kirim sebagai **number**, bukan string. `"nilai": 10.05` ✅, `"nilai": "10.05"` ❌.

**Sukses (1 objek)** — data selalu dibungkus `data`:
```json
{ "data": { "id": 1, "nama": "..." } }
```

**Sukses (list, pakai paginasi Laravel)**:
```json
{
  "data": [ { "id": 1 }, { "id": 2 } ],
  "meta": { "current_page": 1, "last_page": 5, "per_page": 15, "total": 68 }
}
```

**Error validasi (422)** — format bawaan Laravel, mobile udah siap baca ini buat nampilin error per field:
```json
{
  "message": "Data yang dikirim tidak valid.",
  "errors": {
    "nama_alat": ["Nama alat wajib diisi."],
    "serial_number": ["Nomor seri sudah dipakai alat lain."]
  }
}
```

**Error lain**: `401` token invalid/kadaluarsa · `403` role nggak punya akses · `404` nggak ketemu · `500` error server. Selalu ada field `message` yang layak ditampilin ke user.

> **18 Nov 2026 — field bertipe salah = `422`, bukan `500`.** Pintu publik (`POST /login`,
> `/pelanggan/v1/auth/masuk`, `/lupa-sandi`, `/atur-ulang-sandi`, `/terima-undangan`) dulu menjawab `500`
> "Array to string conversion" bila `identifier`/`email`/`kode`/`telepon` dikirim sebagai array/objek.
> Sekarang `422` dengan pesan pada field itu, seperti kesalahan validasi lain. Klien yang benar tidak terdampak.

> **18 Nov 2026 — batas input yang dulu `500` atau tanpa batas, sekarang `422`/`404` (aditif).**
> - `catatan` alat: maksimal **2000** karakter.
> - Angka yang disimpan di kolom `decimal(20,8)` (`range_min`, `range_max`, `resolusi`, `toleransi` alat; `titik_ukur` &
>   `pembacaan` kalibrasi): nilai mutlak maksimal **999.999.999.999**; lebih dari itu `422`, bukan `500`.
> - `POST /calibrations`: maksimal **60 titik** per sesi dan paling banyak **10** pembacaan per titik (`measurements[].pembacaan`);
>   ditolak `422` SEBELUM aturan lain diperiksa (dulu 10.000 titik menggantung > 2 menit lalu `500`).
> - Suhu (`suhu_ruang`, `suhu_awal`, `suhu_akhir`, juga di `POST /calibrations/autoclave`): **−50 … 150 °C**;
>   kelembaban tetap **0 … 100 %**.
> - Id di URL (`/equipments/{id}`, `/calibrations/{id}`, `/customers/{id}`, `/standards/{id}`, `/rooms/{id}`, `/orders/{id}`, …)
>   harus **angka**; `1abc` → `404` (dulu MySQL/TiDB membacanya sebagai `1`). Sejak 19 Nov 2026 berlaku juga untuk rute
>   penugasan (`/penugasan/{id}`, `/penugasan/item/{id}`; dulu `GET /penugasan/1abc` → `200`).
> - `GET /customers?search=` membaca `%` dan `_` secara harfiah (dulu `?search=%` mengembalikan semua pelanggan).
>   Sejak 19 Nov 2026 berlaku juga untuk `GET /users?search=` (dulu `?search=%` mengembalikan semua pengguna).
> - Password BARU maksimal **72 byte** (batas bcrypt; lebih panjang dipotong diam-diam sehingga dua sandi berbeda dianggap
>   sama) → `422` pada `password` untuk `POST /users` (akun admin) dan `POST /users/{id}/reset-password` (19 Nov 2026). Password
>   yang sudah ada tidak diperiksa saat masuk, jadi tidak ada akun yang patah. Sejak QA ronde 2-B batas yang sama berlaku
>   di jalur penetapan sandi lain: `POST /reset-password` (`password`), `POST /technicians` (`password`), `POST /me/ganti-sandi`
>   (`sandi`), dan di dunia pelanggan `ganti-sandi`, `atur-ulang-sandi`, `terima-undangan` (`sandi`) — `422` pada field sandinya
>   dengan pesan yang menyebut 72.
> - Angka **tak terhingga** (`1e400` di JSON) di semua field angka di atas → `422` pada field itu (dulu `500`
>   `NumberFormatException` dari aturan batas); berlaku juga untuk `PUT /organization` `settings.*` dan suhu/kelembaban autoclave.
> - `POST /orders`: nomor order berikutnya melompati nomor order yang sudah dihapus (dulu `500` permanen sampai bulan berganti
>   bila order bernomor tertinggi dihapus). Nomor yang pernah tercetak tidak dipakai ulang.
> - `POST/PUT /orders`: alat yang sama dua kali di `items` → `422` pada `items.N.equipment_id` (19 Nov 2026; dulu `500`
>   karena indeks unik `order_items(order_id, equipment_id)`).
> - `GET /calibrations/{id}/validasi`: sesi Micrometer tidak lagi memuntahkan `pembacaan_di_luar_rentang` untuk nominal keping
>   balok ukur (`mikro_balok`); pembacaan UUT yang sungguhan di luar rentang tetap diperingatkan.
> - **Parameter query yang tidak dikenal DIABAIKAN diam-diam (tidak berubah, hanya didokumentasikan).** Pakai nama yang
>   tertulis: `GET /equipments?category=…&customer_id=…` (bukan `kategori`). Salah ketik nama filter = daftar tidak tersaring,
>   bukan galat.
> - **Badan jawaban `404` untuk data lab/perusahaan lain sama persis dengan ID yang tidak ada (19 Nov 2026).** Dulu keduanya `404`
>   tetapi `message`-nya beda (ID tak ada: "Data yang dicari nggak ketemu."; milik lab/perusahaan lain: kosong), cukup untuk
>   membedakan "ada tapi bukan punyamu" dari "tidak ada". Sekarang semua `abort(404)` tanpa pesan memakai kalimat generik yang sama
>   (sesi, alat, pelanggan, penugasan, sertifikat, order, hasil pindai, dunia pelanggan). Rute yang tidak ada dan `404` yang
>   sengaja berpesan tidak berubah.
> - **`per_page` dihormati di `GET /equipments`, `/customers`, `/certificates`, `/orders`, `/users`, `/rooms` (19 Nov 2026, BUG-16).**
>   Bilangan bulat **1–100**, bawaan tetap **15** (klien yang tidak mengirimnya tidak berubah); di luar batas atau bukan
>   bilangan bulat → `422` pada `per_page` (tidak dijepit diam-diam). `meta.per_page` melaporkan angka yang dipakai dan tautan
>   `links` membawa `per_page` (di `/users` sekarang juga membawa `role`/`search`/`status`; dulu tautannya menjatuhkan semuanya).
>   Bentuk respons tidak berubah. `GET /standards` tetap tanpa paginasi; `GET /calibrations` (≤ 50) tidak disentuh. `/rooms` dulu tetap 15
>   dan mengabaikan `per_page` walau dokumen lama menyebutnya menghormati.
>
> **19 Nov 2026 — QA ronde 2 (R2-8): pintu angka yang dulu belum dijaga kini `422` per field (aditif).**
> - `POST/PUT /standards`: `ketidakpastian`, `drift`, `faktor_cakupan`, `koefisien_suhu.a|b|c`, dan
>   `parameter_kondisi.{suhu,kelembaban}.{indexed_value,correction,u95}` — angka tak terhingga (`1e400`, `"1e999"`)
>   dan di luar kolom (nilai mutlak > **999.999.999.999**) → `422` (dulu `500`, atau `201` dengan angka ekstrem
>   TERSIMPAN di kolom JSON).
> - `POST/PUT /rooms`: `suhu_min`/`suhu_max` nilai mutlak maksimal **999.999,99** (kolom `decimal(8,2)`);
>   `kelembaban_*` tetap 0…100; tak terhingga → `422` (dulu `500`).
> - `POST /calibrations/autoclave/preview` memakai aturan yang SAMA dengan simpan: semua angka ukur dibatasi ke
>   kolom, dan `suhu_awal`/`suhu_akhir`/`kelembaban_*` diperiksa (−50…150 / 0…100). Dulu preview menjawab `500`
>   untuk `1e400` dan `200` untuk `suhu_awal: INF`, sementara simpan menjawab `422`.
> - `POST/PUT /calibrations` (`spesifikasi_alat.*`): angka bersarang — termasuk blok berstruktur bebas
>   (keterulangan, eksentrisitas, histeresis, …) — yang tak terhingga atau di luar kolom → `422` pada jalur angkanya.
>   Isian bukan-angka di deret tabel (`micrometer.pra_evaluasi`, `height_gauge.*`, `dial_indicator.pra_evaluasi`,
>   `flowmeter.*_pipa_mm`; mis. `"NaN"`, `"abc"`) dulu DIBUANG diam-diam sehingga pembacaannya hilang; sekarang
>   `422` pada indeks kotak itu. Kotak kosong (`null`/`""`) tetap sah, dan koma desimal (`"19,06"`) dibakukan.
>
> **19 Nov 2026 — QA ronde 2 (R2-7): peran diperiksa SEBELUM route model binding.** Peran tanpa hak atas sebuah rute
> mendapat `403` yang SERAGAM untuk ID apa pun (ada, tidak ada, atau milik lab lain). Dulu ID yang tidak ada `404`
> sementara yang ada `403` — selisih itu membuka keberadaan ID. Peran yang berhak tidak berubah (ID lab lain / tidak
> ada tetap `404`), tamu tetap `401`, dan token dari aplikasi yang salah (`bukan_aplikasi_ini`) juga `403` untuk ID apa
> pun. Dijaga `PeranSebelumBindingTest`, yang menyapu seluruh rute internal ber-parameter dan ber-`role:`.
>
> **19 Nov 2026 — QA ronde 2 (R2-6): `GET /audit-logs` (dan `/export`) tidak lagi mengembalikan baris
> `akses_lintas_lab` kepada admin.** Baris itu lahir hanya untuk ID yang ADA di lab lain (404 yang dicatat), jadi
> `?entity_type=customers&entity_id=<id>` atau naiknya jumlah baris membuka keberadaan ID itu. Barisnya tetap
> TERCATAT; hanya super admin yang menerimanya lewat API. Bentuk respons tidak berubah.
>
> **19 Nov 2026 — QA ronde 2 (R2-5): `PUT /calibrations/{id}` dan `PUT /calibrations/autoclave/{id}` memeriksa kepemilikan
> sesi SEBELUM badan divalidasi.** Sesi lab lain (atau sesi teknisi lain bagi teknisi) → `404`, sama dengan `GET`;
> dulu `422` "Alat yang mau dikalibrasi wajib diisi" membuka keberadaan ID. Pemilik sesi dan admin tidak berubah
> (badan tidak valid tetap `422`). Satu percobaan lintas lab kini tercatat SEKALI di `audit_logs` (dulu dua kali bila
> lewat FormRequest).
>
> **19 Nov 2026 — 404 dari route model binding memakai pesan generik.** Jawabannya kini
> `404 {"message": "Data yang dicari nggak ketemu."}`; dulu pesan mentah Laravel
> `No query results for model [App\Models\CalibrationSession] 25` yang membocorkan nama kelas internal dan tampil apa
> adanya di antrean draf teknisi. **Status `404` dan bentuk `{message}` tidak berubah** (jangan mencocokkan teksnya);
> 404 lain (rute tidak ada, penjaga lintas lab) tidak tersentuh.


`401` dengan `"kode": "akun_nonaktif"` (baru 1 Okt 2026) = akun ini dinonaktifkan atau belum disetujui admin. Semua token akun itu sudah dicabut server, jadi aplikasi keluar ke layar login dan menampilkan `message`. Jangan mencoba ulang.

---

## 1. PALING PERTAMA — Health Check

Bikin ini duluan, hari ini juga kalau bisa. Kecil, tapi begitu ada, mobile bisa buktiin sambungannya jalan sebelum fitur beneran dibangun di atasnya.

**`GET /api/health`** — tanpa auth.
```json
{ "status": "ok", "app": "sidik-calibration-api", "time": "2026-07-14T09:30:00Z" }
```

> ✅ **Live sejak 14 Jul.** Satu bedanya: `app` isinya ambil dari `APP_NAME` backend, sekarang nilainya `"SIDIK Calibration"` (bukan `"sidik-calibration-api"`). Kalau mobile nggak nge-assert field itu, aman.

---

## 2. Auth (dibutuhin Minggu 2)

> ✅ **Semua endpoint di bagian ini udah live sejak 14 Jul** — login (ID pegawai & email dua-duanya jalan), register, `/me`, `/logout`, plus approval admin (`GET /api/users?status=pending`, `approve`, `reject`). Dites end-to-end, termasuk skenario daftar-sambil-ngaku-admin: role dari client diabaikan, akunnya tetap `teknisi` + `pending`.
>
> Yang belum ada di dokumen ini, tolong dicatat mobile:
> - **`429 Too Many Requests`** bisa muncul: login dibatesin **10 percobaan/menit per AKUN + IP** (sejak 3 Okt 2026; dulu per IP saja, jadi orang ke-11 dari satu WiFi kantor ikut ditolak), register **5/menit**. Siapin pesan "coba lagi sebentar" di UI.
> - Akun **`nonaktif`** ditolak `403` juga, pesannya `"Akun ini nonaktif. Hubungi admin."` (beda dari pesan `pending`).
> - **`organization_id` masih `null`** buat akun hasil register — tabel `organizations` belum ada (baru dirancang di ERD hari ini). Jangan dianggap wajib int dulu di sisi Dart, biar nggak crash pas parsing.
> - Akun dev buat nyoba: `SDK-0001` (admin) · `SDK-0002` (teknisi) · `SDK-0003` (viewer) · `SDK-0099` (sengaja `pending`, buat nyobain layar "belum disetujui"). Password semua `rahasia123` — **di laptop doang**. Di server sandinya dari `SEED_ADMIN_PASSWORD`, atau acak kalau variabel itu kosong.

### `POST /api/login`

**Login nerima ID pegawai ATAU email** di satu field `identifier` — teknisi di lapangan hafal nomor pegawainya (`SDK-0001`), bukan emailnya. Backend yang nebak: kalau ada `@` anggap email, kalau nggak anggap `employee_id`.

Request:
```json
{ "identifier": "SDK-0001", "password": "rahasia123" }
```
(atau `{ "identifier": "admin@sidik.test", "password": "..." }` — dua-duanya harus jalan)

Response `200`:
```json
{
  "data": {
    "token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9...",
    "user": {
      "id": 1,
      "nama": "Budi Santoso",
      "email": "admin@sidik.test",
      "employee_id": "SDK-0001",
      "role": "admin",
      "status": "aktif",
      "department": "Quality Control",
      "organization_id": 1
    }
  }
}
```
Kredensial salah → `401` `{ "message": "ID pegawai / email atau password salah." }`

> **`role` wajib: `admin` / `teknisi` / `viewer`** — persis, huruf kecil. Mobile pakai ini buat nentuin menu mana yang dirender.
> **`status` wajib: `aktif` / `pending` / `nonaktif`.**
> **`employee_id` wajib unik** (dipakai buat login).

**PENTING — akun `pending` WAJIB ditolak login di backend** dengan `403`
(`kode` stabil ditambah 5 Des 2026 — bercabanglah pada `kode`, bukan kalimatnya):
```json
{ "kode": "akun_menunggu_persetujuan", "message": "Akun kamu belum disetujui admin. Tunggu konfirmasi dulu ya." }
```
Mobile juga nolak di sisi UI, **tapi itu nggak cukup** — orang bisa nembak API langsung pakai curl, jadi backend harus jadi benteng aslinya.

### `POST /api/daftar` — pendaftaran mandiri karyawan lab (5 Des 2026)

**Keputusan pemilik 5 Des 2026** (menggantikan pencabutan 18 Sep di bawah): karyawan
lab baru boleh mendaftar sendiri. Akunnya `status=pending`, `role=teknisi`, organisasi
lab tunggal; admin/super admin memilih perannya saat menyetujui (§2 "Akun menunggu").

Request:
```json
{ "name": "Calon Teknisi", "email": "calon@lab.test", "password": "minimal8karakter",
  "password_confirmation": "minimal8karakter", "employee_id": "SDK-0123", "departemen": "Kalibrasi Suhu" }
```
`employee_id` dan `departemen` opsional. Sandi min 8, maks 72 byte, wajib sama dengan konfirmasi.

| HTTP | Isi |
|---|---|
| `201` | `{"status":"menunggu_persetujuan","message":"..."}` — juga untuk email/ID pegawai yang SUDAH terdaftar (tidak ada akun kedua; jawaban seragam supaya tidak bisa menyisir akun) |
| `422` | validasi |
| `429` | `{"kode":"terlalu_sering"}` — throttle `daftar-lab` **5/jam per IP** |

Login sebelum disetujui → `403 akun_menunggu_persetujuan` (di atas). Pendaftaran memicu
notifikasi `akun_menunggu` (database + push) ke admin & super admin — data push dan baris
database memuat `tujuan: "akun_menunggu"` (persis, untuk deep link) — dan baris
`audit_logs` `akun_didaftarkan`.

### Akun menunggu — `GET /api/akun-menunggu` · `POST /{user}/setujui` · `POST /{user}/tolak` (5 Des 2026)

Admin & super admin, token aplikasi lab ATAU Studio, organisasi sendiri. Memuat akun
`pending` dari `POST /daftar` (lab) dan dari "Masuk dengan Google" pelanggan.

- `GET /api/akun-menunggu?q=&jenis=pelanggan|lab&per_page=` → `data[]` `{id, name, email,
  jenis, employee_id, departemen, created_at, role, status, lewat_google}`, terbaru
  dulu; `meta {total, per_page, current_page, last_page}`. `q` mencari nama/email.
- `POST /api/akun-menunggu/{user}/setujui` — pelanggan: `{customer_id}` wajib (perusahaan
  organisasi sendiri; lain → 422) → akun aktif + anggota perusahaan. Lab: `{role}` wajib,
  `admin` atau `teknisi` (`User::rolesAkunBaru()`). `200 {message, data}`.
- `POST /api/akun-menunggu/{user}/tolak` `{alasan?}` (maks 500) → `nonaktif`, token dicabut.
- Akun organisasi lain atau yang tidak `pending` → `404`. Diputus admin lain bersamaan →
  `409 sudah_diputus`. Teknisi/viewer → `403`. Throttle `akun-menunggu-putus` 30/menit per admin.
- Semua keputusan tercatat di `audit_logs` (`akun_disetujui` / `akun_ditolak`) dengan
  pelaku, peran pelaku, `customer_id`/`role`, dan alasan.

Panduan klien: `docs/perintah-frontend-akun-mandiri.md`.

### ~~`POST /api/register`~~ — DICABUT 18 Sep 2026 (diganti `POST /api/daftar`, 5 Des 2026)

Pendaftaran mandiri orang lab **tidak ada lagi**. Endpoint ini menjawab `404`.

Penggantinya: **admin membuat akun langsung di panel** (Filament → Users →
Create). Tidak ada antrean persetujuan untuk akun yang dia ketik sendiri.

Kenapa dicabut — lengkapnya di `AGENTS.md` §Akun Lahir dari Undangan. Ringkasnya:
yang lama memang tidak pernah memberi akses langsung (statusnya `pending`, admin
tetap harus menyetujui), tapi pintunya membuka dua hal lain — antrean yang bisa
dibanjiri siapa pun dari internet, dan pemohon yang mengarang `employee_id` lalu
lolos karena admin sedang buru-buru.

Yang TETAP ada: layar persetujuan akun `pending` (`GET /api/users?status=pending`,
`POST /api/users/{id}/approve`, `/reject`). Baris `pending` lama di produksi
masih harus bisa diputuskan.

Dijaga `PintuDaftarMandiriTertutupTest`.

### `POST /api/forgot-password`
Request: `{ "email": "admin@sidik.test" }`
Response `200`: `{ "message": "Link reset password udah dikirim ke email kamu." }`
Email nggak terdaftar → `404` `{ "message": "Email ini nggak terdaftar." }`

> **Reset lewat email, bukan lewat `employee_id`** — biar yang bisa ganti password cuma orang yang megang emailnya. Kalau reset bisa pakai ID pegawai doang, siapa pun yang tahu nomor pegawai orang lain bisa reset password dia.
>
> ⚠️ **Catatan keamanan yang perlu kita omongin.** Balikin `404 "Email ini nggak terdaftar"` itu **ngebocorin email mana yang punya akun** (namanya *user enumeration*) — orang bisa nebak-nebak email buat tahu siapa aja karyawan yang punya akun. Praktik yang lebih aman: **selalu** jawab `200 "Kalau emailnya terdaftar, link udah dikirim"`, tanpa ngasih tahu ada atau nggak.
>
> Buat sekarang mobile ngikutin catatan harian (yang minta state "error email nggak terdaftar"), tapi kalau kamu setuju, kita ganti dua-duanya ke pola yang aman. **Ini keputusan yang perlu diambil bareng, bukan diam-diam.**

> ### ✅ Keputusan (backend, 14 Jul): **pakai pola yang aman.**
> Kamu bener, jadi backend ngikutin usulan kamu. `POST /api/forgot-password` **selalu** balikin `200` dengan pesan yang sama, mau emailnya terdaftar atau nggak — **nggak ada `404`**:
> ```json
> { "message": "Kalau email itu terdaftar, link reset password udah dikirim ke sana." }
> ```
> **Efeknya buat mobile: layar Reset Password cuma butuh 2 state, bukan 3.** State "error email nggak terdaftar" nggak bisa dibikin (backend emang nggak ngasih tahu), jadi ganti aja jadi layar "cek email kamu". Catatan harian [[2026-07-20]] udah dikoreksi.
>
> Rate limit: **5 percobaan/menit per IP**, jatahnya sendiri — nggak nyampur sama jatah login.

### `POST /api/reset-password`
Dipakai dari link di email (deep link ke app).

> **Dikunci 5 Des 2026 (kontrak aplikasi Lab PR #272):** tautan di email reset dibangun
> `ResetPassword::createUrlUsing` = `RESET_PASSWORD_URL` (bawaan `sidik://reset-password`)
> `?token=<token>&email=<email ter-urlencode>`; body `POST /reset-password` =
> `{token, email, password, password_confirmation}`. Dijaga `PasswordResetTest`.
>
> ⚠️ **Audit 5 Des 2026 (`sidik-dokumentasi/2026-12-05/AUDIT-LUPA-SANDI.md`):** sampai
> `origin/main` aplikasi Lab yang diperiksa, aplikasi belum mendaftarkan scheme `sidik://` dan
> `resetPassword()`-nya tidak mengirim `token` (diperbaiki di sisi aplikasi lewat PR #272).
> Panel `/admin` dan Studio tidak punya layar lupa sandi.

Request — **`email` ikut dikirim**, ya:
```json
{ "token": "...", "email": "teknisi@sidik.test", "password": "passwordbaru123" }
```

> ✅ **Live sejak 14 Jul.** Tiga catatan:
> - **`email` wajib ada.** Token reset itu nempel ke email, jadi backend butuh dua-duanya buat nyocokin. Mobile udah punya nilainya: link di email bentuknya `sidik://reset-password?token=...&email=...` — tinggal dibaca dari deep link-nya.
> - **Deep link `sidik://`** — tolong daftarin scheme itu di Android manifest. Waktu dev backend pakai `MAIL_MAILER=log`, jadi link-nya nongol di `storage/logs/laravel.log` (bisa di-copy manual buat tes).
> - **`password_confirmation` opsional.** Kalau dikirim, dicek harus sama; kalau nggak, ya udah — konfirmasinya kamu cek di UI.
> - Sukses → `200 { "message": "Password berhasil diubah. Silakan login lagi." }`. Token ngawur/kadaluarsa → `422`.
> - **Semua token login lama otomatis dicabut** sesudah reset berhasil. Jadi kalau HP lama masih megang sesi, sesinya mati — justru itu alasan orang me-reset password.

### `GET /api/me`
Buat validasi token yang tersimpan waktu app dibuka (splash). Response: objek `user` yang sama kayak di atas.

### `GET /api/me/permissions` — matriks peran (live 26 Jul)

Yang bikin tombol bisa **disembunyiin sebelum ditekan**, bukan dipajang lalu kena
`403`. Panggil sekali sehabis login, simpen di state.

```json
{
  "data": {
    "role": "teknisi",
    "boleh": [
      "alat.lihat", "alat.tambah", "alat.ubah",
      "kalibrasi.lihat", "kalibrasi.buat", "kalibrasi.ubah",
      "kalibrasi.hitung-preview", "kalibrasi.pindai-foto",
      "kalibrasi.verifikasi-pindai",
      "sertifikat.lihat", "sertifikat.unduh",
      "laporan.lihat", "laporan.export",
      "arsip.lihat", "arsip.berkas.unduh",
      "pelanggan.dropdown", "standar.lihat", "ruangan.lihat",
      "metode.lihat", "kategori.lihat", "kategori.kemampuan.tambah",
      "dashboard.lihat", "notifikasi.lihat"
    ],
    "batasan": {
      "kalibrasi": "sendiri",
      "sertifikat": "sendiri",
      "laporan": "sendiri",
      "dashboard": "sendiri"
    }
  }
}
```

Jumlah izin sekarang (dihitung ulang 12 Nov 2026 dari `MatriksIzin::bolehUntuk()`): **super_admin 64 · admin 63 · teknisi 28 · viewer 19.**

**`audit.lihat` (baru, 12 Nov 2026).** Izin tersendiri untuk riwayat perubahan data: `GET /api/audit-logs` dan
`GET /api/audit-logs/export` (dua rute itu satu gerbang `role:admin`, dijaga `MeIzinTest`). **Siapa yang boleh tidak
berubah**: `admin` dan `super_admin` ada di `boleh`; `teknisi` dan `viewer` tidak (rutenya tetap `403`).
Sebelumnya aplikasi terpaksa menebaknya dari `pengguna.kelola` (sama-sama admin-only) — tebakan yang putus
diam-diam kalau salah satu rutenya pindah blok. Menu "Riwayat Perubahan" cukup digerbangi `boleh.contains('audit.lihat')`.
Nama izinnya stabil; `test/fixtures/nama_izin.json` di repo mobile digenerate dari `MatriksIzin::PETA` oleh
`docs/skrip/gen-nama-izin-mobile.php` (keluarannya 64 nama). Fixture itu **perlu digenerate ulang di repo mobile**
begitu aplikasi lab mulai memakai `audit.lihat` (menambah `NamaIzin` baru) — `nama_izin_test.dart` menuntut tiap
nama yang dipakai aplikasi ada di fixture. Sebelum itu tidak ada yang rusak: nama tambahan di server tidak
dituntut siapa pun, dan aplikasi lama mengabaikan nama yang tidak dikenalnya. Jangan sunting fixture dengan tangan.

**`super_admin` sejak 15 Okt 2026 (K-49-14):** `boleh`-nya = gabungan admin + teknisi
(semua izin tulis keduanya, di organisasinya sendiri). `batasan`-nya `semua`. Yang TIDAK
ikut berubah: dia tetap tidak bisa menyetujui sesi yang dia ISI sendiri atau yang konfirmasi
pindainya dia lakukan (`422 pemisahan_wewenang`, lihat `approve` di §5) — `boleh` menjawab
"tombolnya ada", bukan "sesi ini boleh dia putuskan". **Revisi 15 Okt 2026 (K-50-01/02/07):**
izin `kalibrasi.tolak`, `kalibrasi.sahkan`, `kalibrasi.kembalikan-dari-pengesahan`,
`kalibrasi.tarik-pengajuan`, `pengesahan.antrean` DICABUT; izin baru `kalibrasi.bandingkan`
dan `sertifikat.tarik` (admin & super admin).

> Contoh di atas disalin dari keluaran `MatriksIzin::bolehUntuk('teknisi')`.
> Kalau angkanya berubah, yang berubah middleware rutenya — bukan daftar ini.
> `kategori.kemampuan.tambah` SENGAJA ada di situ: teknisi boleh menambah nama
> alat baru dari layar pilih-alat, dan contoh lama yang melewatkannya bikin
> developer mobile menyembunyikan tombol yang sebenarnya boleh.

- **`boleh` itu daftar putih.** Nama izin yang nggak ada di situ = ditolak. Jangan
  nebak dari `role` lagi — itu yang bikin bug "mulus di admin, mentok di teknisi".
- **`batasan` beda dari `boleh`.** `boleh` jawab "layarnya kebuka apa nggak";
  `batasan` jawab "isinya sebanyak apa". Teknisi **boleh** buka `/calibrations`,
  cuma dapat pekerjaannya sendiri. Nilainya `sendiri` atau `semua`.
- **Ini alat TAMPILAN, bukan penjagaan.** Penjagaannya tetap di server: kalau
  mobile ngeyel manggil, tetap `403`. Jangan dipakai buat mutusin hal yang
  sifatnya keamanan.
- **Nama izinnya STABIL** — aman di-hardcode di mobile. Yang bisa berubah itu
  isi `boleh` per role.

> **Kenapa ini nggak bisa basi.** Daftarnya nggak ditulis tangan — dihitung dari
> middleware `role:` di rute yang beneran terdaftar (`app/Services/MatriksIzin.php`).
> Jadi begitu ada yang mindahin rute masuk/keluar blok `role:admin`, jawaban
> endpoint ini ikut berubah di request berikutnya. `MeIzinTest` manggil **semua**
> endpoint yang dipetakan pakai ketiga role dan mastiin `403`-nya kejadian persis
> kalau izinnya nggak ada — jadi daftar ini nggak bisa bohong tanpa test-nya merah.

**Jawaban tiga pertanyaan di `permintaan-endpoint-fase-2.md` §1:**

1. **Viewer boleh lihat arsip & sertifikat?** **Boleh** — baca semua, nulis nggak
   ada sama sekali. Persis kayak asumsi mobile sekarang.
2. **Teknisi boleh lihat sesi teknisi lain?** **Nggak.** `batasan.kalibrasi:
   "sendiri"`. Kalau nebak ID lewat `GET /calibrations/{id}` punya orang lain,
   dapat `404` (bukan `403` — biar nggak jadi cara ngintip ID mana yang ada).
3. **Ada rencana role keempat?** **Nggak.** Penanda tangan sertifikat diputusin
   jadi **atribut**, bukan role (keputusan 26 Jul), jadi `UserRole` di mobile tetap
   tiga.

### `POST /api/logout`
Response `200`: `{ "message": "Berhasil logout." }`

### `POST /api/me/ganti-sandi` — ganti sandi SENDIRI (additive, 12 Nov 2026)

Semua peran internal yang sudah masuk lewat aplikasi lab: `admin`, `teknisi`, `viewer`, **dan `super_admin`**.
Ini bukan "menulis data lab" — hanya sandi akun pemanggil sendiri, jadi `viewer` pun boleh. Rute baru; klien lama
tidak terpengaruh. Panduan layar untuk tim frontend: `docs/perintah-frontend-ganti-sandi-lab.md`.

Request (`Authorization: Bearer <token aplikasi lab>`):
```json
{ "sandi_lama": "…", "sandi": "…", "sandi_confirmation": "…" }
```
- `sandi_lama` wajib; harus cocok dengan sandi sekarang.
- `sandi` wajib, **minimal 10 karakter**, tidak boleh sandi yang pernah bocor (cek k-anonymity ke Have I Been
  Pwned; bila layanan itu tidak terjangkau server tidak memblokir), dan **tidak boleh sama** dengan `sandi_lama`.
  Aturannya sama dengan ganti sandi pelanggan (`POST /pelanggan/v1/saya/ganti-sandi`).
- `sandi_confirmation` wajib sama dengan `sandi` (aturan `confirmed` Laravel).

Response `200`:
```json
{ "message": "Sandi berhasil diganti.", "data": { "sesi_dicabut": 2 } }
```
`sesi_dicabut` = jumlah token **lain** milik akun itu yang dihapus (HP lain, Sidik Studio untuk akun
`STUDIO_AKUN`, dst.). **Token yang sedang dipakai dipertahankan** — layar berikutnya tidak 401, pengguna tidak
diusir. Peran (`role`), status, dan data akun lain tidak disentuh.

| Status | `kode` | Artinya | Aplikasi |
|---|---|---|---|
| 422 | `sandi_lama_salah` | `sandi_lama` tidak cocok | Tampilkan di bawah kolom sandi lama; bercabang pada `kode`, bukan `message` |
| 422 | — (galat validasi Laravel: `message` + `errors.{sandi_lama,sandi,sandi_confirmation}`) | sandi baru < 10 karakter / bocor / sama dengan lama / konfirmasi tidak cocok / ada yang kosong | Tampilkan `errors.<field>[0]` di kolom yang bersangkutan |
| 401 | — | tanpa token, token tidak valid, atau akun nonaktif (`kode: akun_nonaktif`) | Layar masuk |
| 403 | `bukan_aplikasi_ini` | token bukan token aplikasi lab (token aplikasi Pelanggan atau token Sidik Studio) | Tidak untuk dipanggil dari aplikasi itu |
| 429 | — | lebih dari **5 percobaan per menit per akun** | "Tunggu sebentar" |

Jejak audit: satu baris `audit_logs` (`entity_type = users`, `entity_id` = id pemanggil, `action = diubah`,
`changed_by` = pemanggil) dengan `old_data.password` dan `new_data.password` = `"[disensor]"` — **tidak ada**
sandi, polos maupun hash, di jejak, log, maupun balasan. Dilihat lewat `GET /api/audit-logs` (izin `audit.lihat`).
Pembeda dari reset oleh admin (`POST /users/{id}/reset-password`): `changed_by == entity_id`.
Dijaga `GantiSandiLabTest`.

> Catatan: sandi **awal** akun yang dibuat admin tetap diketahui admin (belum ada "wajib ganti saat pertama
> masuk" — lihat `AGENTS.md` §Akun Lahir dari Undangan). Endpoint ini yang menutup kesenjangan itu secara
> sukarela: pengguna mengganti sandi awalnya sendiri.

### Approval akun (admin-only) — dibutuhin biar register-nya ada gunanya
- **`GET /api/users?status=pending`** — daftar akun yang nunggu disetujui
- **`POST /api/users/{id}/approve`** — body `{ "role": "teknisi" }`. Admin yang nentuin role-nya di sini, bukan si pendaftar. Setelah ini `status` jadi `aktif` dan orangnya baru bisa login
- **`POST /api/users/{id}/reject`** — tolak pendaftaran. **Hanya untuk akun `pending`** (18 Nov 2026): akun aktif atau nonaktif dijawab `422` `{"kode": "bukan_pending", "message": …}` dan tidak berubah. Dulu `reject` pada akun aktif menonaktifkannya sambil menjawab "Pendaftaran ditolak." — menonaktifkan akun aktif lewat `PUT /users/{id}` `{"status": "nonaktif"}`.

> **✅ 18 Nov 2026 — penjaga penonaktifan (aditif, kode respons baru).** `PUT /api/users/{id}` yang memindahkan akun `aktif` ke `nonaktif`/`pending` dijawab `422` bila:
> - `{"kode": "tidak_boleh_nonaktifkan_diri_sendiri"}` — pemanggil menonaktifkan AKUNNYA SENDIRI;
> - `{"kode": "admin_terakhir_aktif"}` — sasarannya admin AKTIF TERAKHIR di organisasi (admin lab lain tidak dihitung; berlaku juga untuk super admin sebagai pemanggil).
>
> Menyetel `nonaktif` pada akun yang memang sudah nonaktif, menonaktifkan teknisi/viewer, dan menonaktifkan admin selama masih ada admin aktif lain tetap `200`. Izin tidak berubah (teknisi/viewer `403`, lab lain `404`). Dua admin yang saling menonaktifkan bersamaan: yang kedua melihat admin lain sudah nonaktif → `admin_terakhir_aktif`. Aplikasi sebaiknya menampilkan `message` apa adanya. (Belum dijaga: menurunkan role admin terakhir lewat `PUT` `role`, dan `POST /users/{id}/nonaktifkan` milik super admin — keputusan terpisah.)

Kalau endpoint approve belum ada, **register jadi jebakan**: orang daftar, terus nggak pernah bisa masuk selamanya, dan nggak ada yang tahu. Jadi dua-duanya harus jalan bareng.

> ⚠️ **20 Jul — perubahan perilaku, tolong dicek di sisi mobile.** `GET /api/users` sebelumnya balikin user dari **semua PT**, bukan cuma PT-nya admin yang login — itu bug, bukan fitur. Sekarang udah dikunci per organisasi.
>
> Efeknya buat mobile: **jumlah baris di layar approval bisa berkurang** kalau selama ini ada data lintas-PT yang keikut. Dan `{id}` milik PT lain sekarang balik **`404`** di `approve`/`reject`/`update`/`reset-password`, yang tadinya `200`. Kalau ada layar yang nyimpen ID hasil listing lama, itu yang perlu diperiksa.
>
> Catatan yang sama berlaku buat `GET /api/technicians` (Bagian 9) — dari awal emang udah dikunci per PT.

---

## 3. Data Alat (dibutuhin Minggu 3)

### `GET /api/equipments`
Query params yang mobile pakai: `?search=kaliper&category=panjang&status=overdue&page=1`

```json
{
  "data": [
    {
      "id": 12,
      "nama_alat": "Jangka Sorong Mitutoyo",
      "serial_number": "MT-500-196-30",
      "kategori": "panjang",
      "merk": "Mitutoyo",
      "pelanggan": { "id": 3, "nama": "PT Maju Jaya" },
      "tanggal_kalibrasi_terakhir": "2026-01-15T00:00:00Z",
      "tanggal_jatuh_tempo": "2027-01-15T00:00:00Z",
      "status": "aktif"
    }
  ],
  "meta": { "current_page": 1, "last_page": 3, "per_page": 15, "total": 42 }
}
```

> **`status` wajib salah satu dari: `aktif` / `overdue` / `nonaktif`.**
> **`kategori`** ngikutin kelompok pengukuran di `data-kemampuan-kalibrasi.json` (panjang, massa, suhu, tekanan, volume, dst) — pakai **string huruf kecil** yang konsisten, jangan campur "Panjang" dan "panjang".

> ## ✅ Live sejak 14 Jul — tapi BACA INI DULU sebelum ngoding
>
> **1. Kode kategorinya bukan `"suhu"`.** Kelompok pengukuran di lampiran akreditasi ada 10, dan kodenya slug dari nama aslinya — jadi ada yang panjang. **Jangan di-hardcode dari ingatan**, ambil dari `GET /api/categories`. Daftar lengkapnya:
>
> `panjang` · `massa` · `volume` · `tekanan` · `gaya` · `aliran` · `densitas` · `instrumen-analitik` · **`suhu-dan-kelembapan`** · **`waktu-dan-frekuensi`**
>
> **2. Nulis alat pakai `pelanggan_id`, bukan objek `pelanggan`.** Responsnya tetap objek (`"pelanggan": {"id":3,"nama":"..."}`), tapi buat `POST`/`PUT` kirim `"pelanggan_id": 3`.
>
> **3. `status: "overdue"` NGGAK bisa dikirim.** Dia dihitung backend dari `tanggal_jatuh_tempo` — kalau dikirim di body, ditolak `422`. Yang bisa diset cuma `aktif`/`nonaktif`. Sebabnya: kalau `overdue` disimpen, nilainya basi tiap ganti hari.
>
> **4. Hak akses**: baca = semua role (termasuk viewer). Nulis (`POST`/`PUT`) = **admin & teknisi**; viewer ditolak `403`. **`DELETE` = admin (+ super admin) saja sejak 20 Okt 2026** — teknisi `403`, izin `alat.hapus` hilang dari `/me/permissions` teknisi.
>
> **5. Field bonus di response** (di luar kontrak, aman diabaikan): `model`, `no_identifikasi`, `range_min`, `range_max`, `satuan`, `resolusi`, `toleransi`, `lokasi`, dan **`nama_alat_kemampuan`**. Ini dibutuhin nanti pas layar kalibrasi.
>
> **6. `meta` paginasinya lebih gemuk dari yang kamu tulis** — Laravel ikut ngirim `from`, `to`, `path`, `links`. Superset, jadi aman; abaikan aja yang nggak kepakai.
>
> **✅ 18 Jul — audit ulang, `nama_alat_kemampuan` sekarang beneran dipakai mobile.** Sebelumnya field ini kekirim di response tapi nggak pernah diisi lewat form Alat — efeknya SEMUA alat yang didaftarin lewat app selama ini kemungkinan kalibrasinya jatuh ke jalur ketidakpastian generik (standar+resolusi), bukan CMC resmi hasil akreditasi (`GumCalculator::kemampuanUntukTitik()` di backend cocokin lewat field ini + rentang, bukan cuma `equipment_category_id`). Form Alat sekarang punya dropdown "Jenis Alat (Kemampuan Kalibrasi)" yang isinya dari `GET /api/categories/{kode}` → `kemampuan[].nama_alat`, opsional tapi direkomendasiin diisi. Field `catatan` juga sekarang kepakai (ada di `EquipmentRequest` tapi belum pernah dikirim mobile).

> **27 Nov 2026 — `sesi_terakhir` (ADITIF, status per alat).** Tiap alat di `GET /api/equipments` dan `GET|PUT /api/equipments/{id}`
> (juga `/api/studio/equipments`) membawa `"sesi_terakhir": null | {"id", "status", "tahap", "tahap_label", "diperbarui_pada"}`.
> `status` = status mentah sesi kalibrasi terakhir alat itu, `tahap` = salah satu dari delapan tahap `TahapPaket` (diturunkan,
> bukan tahap baru). Kuncinya selalu ada; `null` = belum ada sesi. Terakhir = id sesi terbesar; sesi yang diarsipkan dan sesi
> lab lain tidak dihitung; **teknisi hanya melihat sesi miliknya** (aturan `GET /calibrations`). Alat yang bersarang di respons
> lain (`alat` di baris order) TIDAK memuat kunci ini. Tanpa realtime: HP melihat perubahan setelah menyegarkan. Rincian:
> `docs/perintah-frontend-status-alat.md`. Dijaga `StatusPerAlatTest`.

### `GET /api/equipments/{id}` — 1 objek, bentuk sama.
### `POST /api/equipments` · `PUT /api/equipments/{id}` · `DELETE /api/equipments/{id}`
Body sama seperti field di atas (tanpa `id`). Teknisi & admin boleh; **viewer harus ditolak `403`.**

### `GET /api/equipments/{id}/sertifikat` — riwayat sertifikat satu alat (field `keputusan` ADITIF, 19 Nov 2026)
Bentuk penuh baris, peran, dan paginasi kursor ada di `docs/perintah-frontend-super-admin.md` §3.5. Yang ditambahkan
19 Nov 2026 (uji kontrak app lawan API, P-1): tiap baris sekarang memuat **`"keputusan": "PASS" | "FAIL" | null`** —
kunci dan nilai yang sudah dibaca `SertifikatRingkas.fromJson` di aplikasi (lencana PASS/FAIL di Riwayat sertifikat;
sebelumnya tidak pernah muncul karena API tidak mengirimnya).
- Nilainya keputusan sesi yang **tersimpan** (bukan dihitung ulang), sumber yang sama dengan `keputusan` di
  `GET /api/certificates/{id}` dan `GET /api/verify/{token}` dan dengan yang tercetak di PDF bila organisasi
  menyalakan `tampilkan_keputusan_di_pdf`. Dijaga `AlatDanRiwayatSertifikatLabTest`.
- `null` = jenis alat itu tidak divonis (mayoritas profil) — aplikasi tidak menampilkan lencana. Kuncinya SELALU ada.
- Aditif murni: klien yang tidak membacanya tidak terpengaruh.

### `GET /api/categories`
Mobile butuh ini buat isi dropdown kategori + nyiapin worksheet dinamis (kolom tiap kategori beda-beda):
```json
{
  "data": [
    {
      "kode": "panjang",
      "nama": "Panjang",
      "rentang_ukur": "0 – 300 mm",
      "ketidakpastian_terbaik": 0.005,
      "satuan": "mm"
    }
  ]
}
```

> ✅ **Live sejak 14 Jul**, isinya 10 kategori dari lampiran akreditasi (151 rentang kemampuan).
>
> **Paket CRUD 18 Nov 2026 (additive; kontrak lengkapnya `docs/perintah-frontend-crud-lengkap.md` §2):** tiap item kini juga memuat `id`, `aktif`, `nonaktif_pada`, `jumlah_alat`. **Default hanya kategori `aktif`** (dropdown form baru tidak menawarkan yang dinonaktifkan); `?termasuk_nonaktif=1` untuk Master Data/super admin. `GET /api/categories/{kode}` tetap 200 untuk kategori nonaktif. Kelola: `POST /categories`, `PUT /categories/{kode}`, `POST /categories/{kode}/nonaktifkan|aktifkan`, `DELETE /categories/{kode}` (hanya yang tidak dipakai) — `role:admin`, throttle `kategori-tulis`.
>
> ⚠️ **`rentang_ukur` / `ketidakpastian_terbaik` / `satuan` di sini cuma RINGKASAN, jangan dipakai buat validasi.** Satu kelompok pengukuran bisa punya banyak satuan sekaligus — "Panjang" isinya µm **dan** mm, "Instrumen Analitik" isinya pH, NTU, cP, µS. Angka yang ditampilin itu diambil dari satuan yang paling sering muncul di kelompok itu, jadi cocoknya buat dipajang sekilas doang.
>
> Buat validasi rentang & nyiapin worksheet, pakai **`GET /api/categories/{kode}`** — balikin semua rentang kemampuan (CMC) kategori itu satu per satu:
> ```json
> { "data": { "kode": "panjang", "nama": "Panjang", "kemampuan": [
>     { "nama_alat": "Micrometer", "parameter": null, "range_min": 0, "range_max": 25,
>       "range_note": null, "satuan": "mm", "ketidakpastian_terbaik": 0.00083,
>       "satuan_ketidakpastian": "mm", "faktor_cakupan": 2, "metode": "SIDIK-IK-CAL-0515_Rev.3",
>       "sumber": "akreditasi", "tanpa_cmc": false, "alasan_tanpa_cmc": null,
>       "profil": null, "punya_toleransi": true }
> ] } }
> ```
> **`penerbitan_ditahan` (aditif, 18 Nov 2026)** ikut di tiap baris `kemampuan[]` —
> `{ "ditahan": bool, "alasan": string|null, "rujukan_tm": string|null, "varian": string[]|null }`.
> `ditahan: true` = penerbitan sertifikat jenis alat ini ditahan menunggu Technical Manager (lembar tetap
> bisa diisi, dipratinjau, dan dihitung). **`varian` terisi = hanya varian itu yang ditahan** (Timbangan:
> `["kg"]`); jangan menyimpulkan "seluruh jenis alat". Dikirim di sini supaya layar teknisi memberi tahu
> SEBELUM lembar dikirim. Tekanan tidak muncul `true` di sini (penahanannya bersyarat dan dibaca dari
> hasil hitung): untuk Tekanan, pakai `data.penerbitan_ditahan` di respons sesi. Detail:
> `docs/perintah-frontend-tahan-profil.md`.
>
> **`range_min` bisa `null`** — 59 dari 151 kemampuan emang nggak punya batas bawah numerik: ada yang titik tunggal (buret "25 mL"), ada yang batasnya kata-kata (oven "ambient ~ 300 °C" → teks aslinya ada di `range_note`). Jangan diparse jadi `double` mentah-mentah, nanti crash.
>
> ### `punya_toleransi` — Update 27 Agt
>
> **`false` = jenis alat ini NGGAK divonis PASS/FAIL, jadi `equipments.toleransi` boleh kosong.** Berlaku buat **43 dari 48** profil — yang DIVONIS justru minoritas: cuma pH Meter, Turbidimeter, Chlorine Meter, Refractometer, dan Viscometer. Sisanya (Conductivity, Spectrophotometer, Autoklaf, DO Meter, Gas Detector, TITS, TIDS, Timbangan, Anak Timbangan, kelima Enclosure, ketiga alat suhu, ketiga alat Waktu & Frekuensi, Micrometer, Height Gauge, kedua Flowmeter Ultrasonic, Dial Indicator, Jangka Sorong, Sieve — yang ini divonis dari Tabel MPE ASTM E11 di server, bukan dari toleransi alat — Hydrometer, keenam Volumetric Glassware: Labu Ukur, Pipet Volume, Picnometer, Buret, Gelas Ukur, Pipet Ukur, Mesin UTM, Load Cell, Proving Ring, ketiga alat tekanan (Pressure Gauge, Vacuum Gauge, Differential Pressure), dan ketiga alat piston volume (Piston Pipette, Dispensett, Buret Digital — MPE ISO 8655-nya ada, tapi vonisnya DITAHAN sampai aturan keputusan dijawab lab, pertanyaan V-6); toleransi kelas Volumetric Glassware diisi di `spesifikasi_alat.volumetric.toleransi_ml` sebagai masukan meniskus, bukan batas vonis) masternya berhenti di `Correction` + `U95%` — nggak ada batas keberterimaan sama sekali di lembar kerjanya.
>
> `true` juga buat nama alat yang nggak dikenal profil mana pun (jalur generik): di situ toleransi memang penentu PASS/FAIL-nya.
>
> Jawabannya lahir dari `CalibrationProfileRegistry`, jadi profil ke-21 ikut kejawab tanpa rilis APK baru — alasan yang sama persis kayak `profil` di baris yang sama. Jangan bikin daftar nama alat tandingan di sisi mobile.
>
> **Yang mobile perlu lakuin:** form Alat berhenti mewajibkan `toleransi` waktu `punya_toleransi: false`. Field yang nggak ada di response (server lama) dianggap `true` — perilaku lama.
>
> **Saklar `tanpa_vonis` mengubah jawaban ini per TANGGAL HARI INI.** Parameter keputusan metode `<alat>.vonis_pass_fail` (pH Meter, Turbidimeter, Chlorine Meter, Refractometer) dibaca pada tanggal hari ini: sejak 2026-12-10 nilainya `tanpa_vonis` (master tanpa PASS/FAIL), jadi `punya_toleransi` buat keempatnya `false` dan form Alat tidak lagi mewajibkan `toleransi`. Sebelum tanggal itu tetap `true`. Field-nya sama, hanya nilainya yang ikut; tidak ada field baru. Sesi dihitung menurut tanggal kalibrasinya sendiri, bukan tanggal hari ini (`keputusan` null untuk sesi >= 2026-12-10).
>
> **Kenapa ini penting, bukan kosmetik:** form Alat dulu mewajibkan `toleransi` buat SEMUA alat, alasannya "nanti kena 422". 422 itu nggak pernah datang (lihat catatan di §4), dan yang datang justru teknisi mengarang angka toleransi — mengarang kriteria kelulusan buat alat yang nggak divonis. Mengisi kolom itu pernah mematikan seluruh sesi Conductivity.
>
> ### Rentang master dipecah per GOLONGAN, bukan per alat
>
> Satu `nama_alat` biasanya punya beberapa baris. Yang perlu diperhatiin waktu ngerangkumnya jadi satu rentang alat: **baris-baris itu bisa beda SATUAN, dan yang beda satuan nggak boleh digabung.**
>
> | `nama_alat` | baris master | rentang alatnya |
> |---|---|---|
> | Thermocouple | −20–150, 150–400, 400–600 °C | −20–600 °C ✅ satu satuan, sah digabung |
> | Termometer Gelas | 0–100, 100–200 °C | 0–200 °C ✅ |
> | Thermohygrometer | Suhu 15–50 °C, Kelembapan 30–90 %RH | ❌ dua besaran, JANGAN jadi 15–90 |
> | Autoklaf | Suhu 105–121 °C, Tekanan 0–4 bar | ❌ JANGAN jadi 0–121 |
> | Mesin UTM | 0–500 kgf, 10–3000 kN | ❌ JANGAN jadi 0–3000 |
>
> Angka gabungan lintas satuan kayak gitu nggak ditolak siapa pun — dia lolos ke `range_min`/`range_max` alat, ikut ke lembar kerja, dan ikut ke sertifikat.

---

## 4. Kalibrasi (dibutuhin Minggu 4, jalur kamera Minggu 5)

> ## ✅ Live sejak 14 Jul — tapi ADA 2 PERUBAHAN KONTRAK, baca dulu sebelum ngoding
>
> Bentuk `hasil` & nilai enum-nya persis kayak yang kamu tulis. Yang berubah cuma dua, dan dua-duanya nggak bisa dihindarin:
>
> **1. `standard_id` sekarang WAJIB di `POST`/`PUT` — ini field baru, belum ada di dokumen versi kamu.**
>
> Ketidakpastian standar acuan itu **komponen Type B terbesar** di perhitungan GUM. Tanpa dia, `ketidakpastian_diperluas` (U) yang kita hitung jadi lebih kecil dari yang sebenernya — dan alat yang harusnya FAIL malah lolos jadi PASS. Buat lab terakreditasi itu temuan serius, jadi backend nolak `422` kalau `standard_id` nggak dikirim.
>
> **Yang mobile perlu siapin**: dropdown "Standar Acuan" di layar kalibrasi. Endpoint-nya **udah ada** — lihat `GET /api/standards` di bawah. Standar hasil seeder id-nya `1` (Gauge Block Set Grade 0).
>
> **2. Keputusan PASS/FAIL pakai *guarded acceptance* (ILAC-G8), bukan `|error| ≤ toleransi`.**
>
> Alat lulus cuma kalau **`|error| + U ≤ toleransi`** — ketidakpastian pengukurannya ikut diperhitungkan. Efeknya: alat yang errornya mepet batas sekarang **FAIL**, padahal aturan sederhana bakal bilang PASS.
> ```
> toleransi ±0.05 · error 0.047 · U 0.0062
>   |error| ≤ toleransi        → 0.047  ≤ 0.05  → PASS   ❌ nggak dipakai
>   |error| + U ≤ toleransi    → 0.0532 > 0.05  → FAIL   ✅ ini yang dipakai
> ```
> Mobile nggak perlu ngitung apa pun — cukup tahu kenapa ada alat yang kelihatannya "masih masuk toleransi" tapi hasilnya FAIL, biar nggak dikira bug.
>
> ### Aturan lain yang bikin `422` (siapin pesannya di UI)
> - **Tiap titik ukur minimal 2 pembacaan.** Type A itu standar deviasi antar-pengulangan — dari satu angka nggak ada sebaran yang bisa dihitung. (Aturan "minimal 3" yang kamu tulis di contoh reject itu **nggak** dipaksain backend — biar tetap jadi penilaian admin.)
>   **⚠️ Update 17 Nov 2026 — dua alat punya batas IK yang DITEGAKKAN:** **Micrometer 5** pembacaan per titik dan **Timer/Stopwatch 3** ulangan per set point (`CalibrationProfile::minPengulanganIK()`; alat lain tetap 2). Menyimpan lembar (draf maupun kirim) **tetap boleh** setengah jadi dan tidak ada pembacaan yang dibuang, tapi `POST /calibrations/{id}/approve` dijawab `422` dengan `validasi.temuan[]` berkode `pengulangan_kurang_dari_ik` (tingkat `error`; `konteks.minimum` + `konteks.titik[] {titik_ke, titik_ukur, terisi, minimum}`) selama masih ada titik aktif di bawah batas. Sesi yang **sudah disetujui** tidak berubah — validator hanya melaporkannya sebagai `info`. `GET /calibrations/{id}/validasi` menampilkan temuan yang sama. Lihat `docs/pertanyaan-lab-pengulangan-ik.md`.
> - **Alat yang `toleransi`-nya masih kosong ditolak — TAPI cuma buat alat yang emang divonis PASS/FAIL.** Tanpa batas, PASS/FAIL nggak ada artinya. Isi dulu lewat `PUT /api/equipments/{id}`.
>   **⚠️ Update 27 Agt — batasannya:** 43 dari 48 profil (semua kecuali pH, Turbidimeter, Chlorine, Refractometer, Viscometer) masternya emang berhenti di `U95%` tanpa batas keberterimaan, dan `CalibrationValidator::periksaKelengkapanHitung()` sengaja melewatinya — 422-nya nggak pernah datang buat alat-alat itu. Jangan dibaca sebagai "semua alat wajib toleransi": bacaan itu bikin form Alat mewajibkan kolom yang nggak punya isi yang benar, dan teknisi ngarang angkanya. Tanya server lewat `punya_toleransi` di `GET /api/categories/{kode}` (§3). Saklar `tanpa_vonis` mengubah jawaban itu per tanggal hari ini: sejak 2026-12-10 pH, Turbidimeter, Chlorine, dan Refractometer `punya_toleransi: false`, dan validator tidak menahan sesi tanpa toleransi (`toleransi_kosong` tidak muncul).
> - **Standar yang sertifikatnya kadaluarsa ditolak.** Ketertelusurannya putus.
> - `tanggal_kalibrasi` nggak boleh di masa depan.
>
> ### Tambahan di luar kontrak
> - **`status: "draft"` boleh dikirim di `POST`** — buat "simpan dulu, lanjut nanti". Kalau nggak dikirim, sesi langsung masuk antrean approval (`menunggu_approval`), sesuai contoh kamu.
> - **`PUT /api/calibrations/{id}`** — teknisi ngerjain ulang sesi yang ditolak admin (`perlu_revisi`) atau nerusin draft. Body-nya sama kayak `POST`. Tanpa ini, tombol "reject" jadi jalan buntu: teknisi dikasih catatan revisi tapi nggak bisa ngapa-ngapain. `catatan_revisi` & `revisi_field` cuma dikosongkan kalau kiriman berakhir `menunggu_approval`; `status: "draft"` mempertahankan keduanya (15 Okt 2026 — sebelumnya dikosongkan di tiap simpan, termasuk draft). Sesi yang udah `disetujui` **nggak bisa** diubah (`422`) — angka di sertifikat yang udah dipegang pelanggan nggak boleh berubah diam-diam.
> - **Gerbang "Tahan sampai dicek" — `422` `kode: sel_foto_belum_dicek` (baru 11 Des 2026).** Berlaku di `POST /calibrations` dan `PUT /calibrations/{id}` untuk kiriman final (`status` selain `draft`; `draft` selalu lolos). HP mengirim `cek_bacaan: {perlu_cek: [kunci…], sudah_dicek: [kunci…]}` (sudah dikirim sejak PR mobile #279); selama `perlu_cek` berisi satu kunci saja, server menolak dan **tidak menyimpan apa pun**. Balasan: `{message, kode: "sel_foto_belum_dicek", jumlah, sel: [{kunci, jenis: tabel|matriks|isian|grid|lain, tanpa_titik}]}`. `tanpa_titik: true` = sel yatim: kunci `tabel|<titik>|…` yang titiknya tidak ada di `measurements`; tetap menahan, HP menunjuknya sebagai sel tanpa tempat (harus dibaca ulang/dibuang). Kompatibel mundur: tanpa `cek_bacaan`, `perlu_cek` kosong, atau bentuk tak dikenal (bukan array, entri bukan string/angka) → lolos seperti isian tangan; server tidak menebak asal-usul sel dari `ocr` per baris. Berlaku juga di `POST /calibrations/autoclave` dan `PUT /calibrations/autoclave/{id}` (kunci `matriks|…`).
> - **Tabel kosong untuk sesi yang sudah punya pembacaan → `422` (baru 25 Sep 2026).** `measurements: []`, atau tabel yang tidak menghasilkan satu baris pun (mis. semua sel kosong), ditolak dengan `errors.measurements` — **tidak ada yang dihapus**. Dulu kiriman begitu menghapus seluruh pembacaan secara permanen dengan jawaban `200`. Untuk simpan bagian atas lembar saja, jangan kirim kunci `measurements` sama sekali. Sieve dan alat berblok lain yang datanya di `spesifikasi_alat` tidak terpengaruh: yang diukur hasil susunannya, bukan isi array.
> - **Kiriman ganda berbarengan dengan `client_request_id` sama → `200` replay (baru 25 Sep 2026).** Dulu yang kalah balapan dijawab `500` padahal datanya sudah tersimpan satu.
> - **Field bonus di response** (superset, aman diabaikan): `nomor_sesi` (`KAL/2026/07/0001`), `standar_acuan`, `suhu_ruang`, `kelembaban`, `lokasi`, `sertifikat`, dan **`titik`** — rincian tiap titik ukur. Mobile udah nampilin ini di layar Detail Hasil Kalibrasi (`lib/screens/history/calibration_detail_screen.dart`), sinkron sama `CalibrationResource::toArray()`.
>
> **✅ Bentuk `titik` — dikonfirmasi dari `CalibrationResource.php` (commit `06af54e`, 18 Jul):**
> ```json
> "titik": [
>   {
>     "titik_ke": 2,
>     "titik_ukur": 6.9889072,
>     "rata_rata": 7.004,
>     "error": 0.0150928,
>     "koreksi": -0.0150928,
>     "standar_deviasi": 0.0054772256,
>     "jumlah_pengulangan": 5,
>     "type_a": 0.0054772256,
>     "type_b": 0.01047,
>     "type_b_components": [
>       { "sumber": "ketidakpastian_standar", "keterangan": "Sertifikat standar pH Buffer Solution 7 (U=0.02 pH, k=2)", "distribusi": "normal", "nilai": 0.01 },
>       { "sumber": "resolusi_alat", "keterangan": "Resolusi alat 0.01 pH", "distribusi": "persegi", "nilai": 0.005 }
>     ],
>     "ketidakpastian_gabungan": 0.010714869,
>     "faktor_cakupan_k": 1.9706589608,
>     "ketidakpastian_diperluas": 0.0211089499,
>     "toleransi": 0.05,
>     "keputusan": "PASS",
>     "standar_acuan": { "id": 3, "nama": "pH Buffer Solution 7", "no_sertifikat": "HC46341939" }
>   }
> ]
> ```
> **15 Des 2026 — boleh `null`:** `type_a`, `type_b`, `ketidakpastian_gabungan`, `faktor_cakupan_k`, dan `standar_deviasi` bisa `null` untuk jenis alat workbook yang master Excel-nya tidak punya kolom itu (persis master, tidak dikarang). Tampilkan "—", jangan 0. `type_b_components[]` membawa `k_ada_di_master` / `uc_ada_di_master` (`false` = memang tidak ada di master, bukan galat). Catatan: `kalibrasi:hitung-ulang` pada sesi jenis workbook yang dihitung sebelum lembar aktif menstempel ulang ke formula `wb-…` versi kode; angkanya identik.

> Catatan buat mobile: **nggak ada `satuan` atau `pembacaan` di dalam tiap `titik`** — beda dari yang mobile kira sebelumnya. Pembacaan mentahnya ada di field terpisah `pembacaan_mentah` (array top-level, cuma ikut di `GET /api/calibrations/{id}` — bukan di daftar), isinya `{id, titik_ke, pembacaan_ke, pembacaan, input_source, is_verified, photo_path, ocr_confidence, ocr_raw_text}`, dikelompokkan lewat `titik_ke` yang sama. `type_b_komponen` yang mobile tulis sebelumnya salah nama field — yang bener `type_b_components` (komponennya `sumber`/`keterangan`/`distribusi`/`nilai`, dan `keterangan` udah diformat siap-tampil, jangan disusun ulang jadi kalimat sendiri).
>
> **Butir baru di `type_b_components`: `sumber: "parameter_metode"` (PR #298, merge `3ab0a8f3`).** Tiap `titik` sesi **Refractometer**, **Conductivity Meter**, dan **Spectrophotometer** yang dihitung/dihitung ulang sesudah PR itu membawa SATU elemen tambahan di ujung daftar budget, **juga saat tidak ada keputusan baru** (pilihan bawaan = perilaku kode yang lama). **Diperluas PR #306:** sesi yang dihitung sesudahnya juga membawa SATU butir tiap `titik` buat **pH Meter**, **Turbidimeter**, dan **Chlorine Meter**, dan **Refractometer** kini membawa TIGA butir tiap `titik` (dulu satu), juga tanpa keputusan apa pun. Bentuknya tetap empat kunci yang sama dengan butir lain, tapi artinya beda:
> ```json
> { "sumber": "parameter_metode",
>   "keterangan": "Parameter keputusan metode refractometer.sumber_deviasi_suhu = suhu_ruang (bawaan kode (belum ada penetapan yang berlaku pada tanggal kalibrasi); status menunggu TM; butir TM refractometer#24). Perilaku ini BERBEDA dari workbook master. Dasar: …. Pilihan lain: baris_tetap_21c.",
>   "distribusi": "-", "nilai": null }
> ```
> - **`nilai` selalu `null`** (bukan 0 dan bukan angka): butir ini catatan jejak, **bukan komponen ketidakpastian**. Tidak ikut `type_b`, `ketidakpastian_gabungan`, atau `ketidakpastian_diperluas`; angka sertifikat tidak berubah karenanya. Klien yang menjumlahkan `nilai` semua butir harus melewati `null` (di Dart `UncertaintyComponent.fromJson` sudah menganggapnya 0), dan yang memfilter berdasarkan `sumber` boleh membuang `parameter_metode` dari tabel budget.
> - **`keterangan` berupa kalimat siap-tampil**, menyebut nama parameter, pilihan yang berlaku, asalnya (`bawaan kode …` atau `penetapan #N berlaku mulai <tanggal>`), status (`menunggu TM` / `diputuskan`), butir lembar centang TM, lalu apakah perilaku itu SAMA / SEBAGIAN / BERBEDA dari workbook master beserta sel dasarnya. **Untuk pilihan bawaan alat-alat itu kalimatnya BUKAN "SAMA"**: Refractometer, Spectrophotometer, pH Meter, Turbidimeter, dan Chlorine Meter menyebut BERBEDA dari workbook master, Conductivity SEBAGIAN — memang begitu keadaannya sampai Manajer Teknis menjawab, jadi jangan disembunyikan dan jangan ditulis ulang di klien.
> - **`distribusi` = `"-"`**, sama dengan butir catatan lain yang bukan komponen (mis. `titik_luar_rentang_cmc`).
> - **Posisi tidak dijamin ujung.** Di Spectrophotometer butir ini ada SESUDAH baris budget dan catatan audit tetapi SEBELUM `titik_luar_rentang_cmc` bila titiknya di luar rentang CMC; cari lewat `sumber`, jangan lewat indeks.
> - **Sesi lama** (dihitung sebelum PR itu) tidak punya butirnya sampai `kalibrasi:hitung-ulang` menjalankannya; jangan menganggap ketiadaannya sebagai galat (dibaca sebagai pilihan bawaan). Alat tanpa parameter `hitung` di registri tidak mendapat butir ini. **Timbangan juga tidak**, walau punya parameter (saklar `master`): `TimbanganCalculator` tidak memanggil `jejakParameterMetode()`, jadi jejaknya cuma nama parameter di teks komponen "Uncertainty of Correction", tanpa nomor penetapan, `berlaku_mulai`, atau status.
>
> **Penanda "perlu dicek TM" per `titik` (lepas tahan tahap 2, 4 Des 2026; aditif).** Tiap `titik` kini membawa `perlu_cek_tm` (bool, selalu ada; `false` untuk titik tanpa penanda dan sesi lama) dan `penanda_metode` (objek atau `null`). Objeknya: `parameter` (kunci saklar `parameter_metode`), `pilihan`, `sumber_u95` (versi yang menentukan U95 tersimpan), `sumber_default` (`"terbesar"` bila bawaan konservatif dipakai, selain itu `null`), `perlu_cek_tm`, `ragu` (list kalimat alasan siap-tampil), `angka` (U95 tiap versi dan pembanding lain). Diisi Tekanan, Piston, dan Bath; alat lain `null`. Angka sertifikat tidak berubah karena penanda ini; sertifikat tetap terbit. Saringan daftar: `GET /api/calibrations?perlu_cek_tm=1` (sesi yang punya titik bertanda) / `=0` (tanpa titik bertanda); nilai lain `422`.
> - Kunci tambahan di sisi server (`parameter`, `pilihan`, `penetapan`, `berlaku_mulai`, dll.) **tidak dikirim** ke klien; `CalibrationResource` hanya meneruskan `sumber`, `keterangan`, `distribusi`, `nilai`.
>
> **`titik` cuma keisi setelah sesi lewat kalkulasi** (`disetujui` / `menunggu_approval` yang udah diproses) — mobile nganggep array kosong `[]` buat `draft`, dan nampilin pesan "belum dihitung" bukan tabel kosong.
> - **`sertifikat`** (bukan `certificate_id` doang) — objek `{id, nomor, status, pdf_url}` embed langsung di detail sesi, `pdf_url` cuma keisi kalau `status: "terbit"`. Mobile masih manggil `GET /api/certificates/{id}` terpisah lewat `approval_service.dart` (belum dipindah ke sini) — dua-duanya jalan, tapi kalau mau lebih hemat 1 request, tinggal pakai field ini.
> - **`measurements[].standard_id`** (per titik, opsional) — buat kategori yang butuh standar BEDA per titik ukur, kayak pH (buffer 4/7/10 masing-masing sertifikatnya sendiri, lihat `SERTIFIKAT.csv` di worksheet asli). ✅ **Mobile sekarang ngirim ini** — `ph_calibration_input_screen.dart` punya dropdown "Standar Acuan (Termometer & Sensor)" buat sesi (kondisi lingkungan) + dropdown standar buffer terpisah di tiap kartu titik (4/7/10), masing-masing kekirim sebagai `measurements[i].standard_id`.
> - **`measurements[].pembacaan_sebelum`** (per titik, opsional, array angka) — pembacaan **as-found** (sebelum alat di-adjustment). ✅ **Live sejak 20 Jul.** Murni dokumentasi kondisi alat, **TIDAK ikut** `GumCalculator::hitungTitik()` — cuma disimpan ke `raw_measurements` dengan `tahap: sebelum_adjustment` (lawannya `sesudah_adjustment`, yang dipakai buat hitungan resmi). Nggak ada minimum jumlah pembacaan (beda dari `pembacaan` utama yang wajib ≥2). Ikut balik di `GET /api/calibrations/{id}` lewat `pembacaan_mentah[].tahap`.
> - **`client_request_id`** (opsional, UUID) — idempotency key buat retry submit yang aman kalau koneksi putus pas nunggu respons. ✅ **Mobile sekarang ngirim ini** — di-generate sekali (`generateUuidV4()`, `lib/core/utils/uuid.dart`) waktu layar input dibuka, dipakai ulang tiap tap tombol kirim/simpan draft di sesi form yang sama.
> - **`lokasi`** sekarang enum `lab` / `onsite` (default `lab`), bukan teks bebas. ✅ **Mobile sekarang punya field-nya** — dropdown "Lokasi Kalibrasi" (Lab / Onsite) di kedua layar input (generik & pH).
> - **`hasil` itu ringkasan dari titik PENENTU**, bukan titik pertama. Sesi bisa punya banyak titik ukur tapi sertifikat cuma nampilin satu keputusan — yang dipajang adalah titik yang paling mepet ke batas (|error| + U terbesar). **Satu titik FAIL bikin seluruh sesi FAIL.**
>
> ### Soal `?mine=true`
> Teknisi **selalu** cuma dapat sesi miliknya sendiri — nggak peduli query param-nya diisi apa. `mine=false` bukan pintu belakang. Param `mine=true` cuma berfungsi buat **admin & viewer** yang mau nyaring punya sendiri. Ada testnya.

### `GET /api/calibrations/lembar-kerja?profil=...` — bentuk per jenis alat

> **19 Nov 2026 (uji kontrak S-5):** `profil` yang DIKIRIM tetapi tidak dikenal server (tanpa `equipment_id` dan tanpa
> `instrumen` sebagai cadangan) → `422 {"kode": "profil_tidak_dikenal", "message": "…"}`. Dulu `200` dengan lembar pH — teknisi
> yang memegang kode usang mengisi lembar yang SALAH tanpa tanda apa pun. Tanpa `profil` (bawaan pH), `profil` yang dikenal,
> `equipment_id`, dan klien lama yang mengirim `instrumen` tidak berubah.

✅ **Live (Turbidimeter, Agu).** Bentuk lembar kerja beda per jenis alat.
`?profil=turbidimeter` (atau `?instrumen=Turbidimeter`) balikin lembar NTU
(titik 1/100/1000, resolusi per-titik di `bagian[].tabel[].baris[].desimal`).
Tanpa param = pH (default — mobile lama nggak berubah). Detail rumus & arsitektur
profil: `docs/SPEC-turbidimeter-profile.md`.

> **`bagian[].halaman` — DUA halaman untuk semua lembar (26 Sep 2026).** Endpoint ini
> membelah tiap lembar lewat `CalibrationProfile::susunDuaHalaman()`:
> **halaman 1** = semua bagian sampai `usage_check` (identitas, pemilik, standar) plus bagian
> persiapan yang langsung menyusul — tanpa tabel, tanpa isian angka (lokasi, ruang, metode);
> **halaman 2** = mulai bagian pengukuran pertama (punya tabel atau isian angka) sampai penutup.
> Lembar yang sudah menyusun halamannya sendiri (Gaya) tidak diubah. HP menggambar halamannya
> dari nilai ini; grid sensor Enclosure digambar di bagian pertama halaman TERAKHIR. Kertas
> cetak, geometri OCR, dan sertifikat tidak membaca kunci ini. Dijaga `LembarKerjaDuaHalamanTest`.

> **`?pengulangan=` dan batas IK (17 Nov 2026).** `?pengulangan=` tetap menerima 2–10 untuk
> hampir semua lembar. **Micrometer** minimal **5** dan **Timer/Stopwatch** minimal **3**
> (Instruksi Kerja): di bawah itu `422` bentuk galat validasi biasa
> (`errors.pengulangan[0]`), seperti angka di luar 2–10. Tanpa `?pengulangan=` bentuk bawaan
> tidak berubah (5 / 3). Nilai yang sama muncul sebagai `meta.titik_sesi.batas.tabel[].pengulangan.min`
> (dulu 2) dan menjadi batas `titik_sesi.pengulangan` yang diterima server — tidak ada kunci baru.
> Lihat `docs/pertanyaan-lab-pengulangan-ik.md`.

> **`versi_acuan` + `ETag` (8 Okt 2026).** Tiap lembar sekarang membawa
> `data.versi_acuan` (`null` untuk profil yang data acuannya belum berversi) dan
> header `ETag`; `If-None-Match` yang cocok → `304` tanpa badan. Field lama tidak
> berubah. Rinciannya §15.

### Lembar **Timbangan** (`profil=timbangan`) — alat ke-21, kelompok Massa

✅ **Live 31 Agt 2026.** Satu-satunya lembar yang bentuknya **tujuh blok**, bukan satu tabel
titik. Handoff lengkap: `docs/perintah-frontend-timbangan.md`.

Yang beda dari dua puluh lembar lain, dan yang wajib dibaca sebelum menggambar layarnya:

- **Dua bagian ber-`tabel`.** `akurasi` (10 baris × 4 kolom) dan `keterulangan` (2 baris × 10
  pengulangan × **2 sub-kolom**). Bentuknya sama dengan lembar TIDS & ketiga alat suhu, jadi
  widget tabel yang ada bisa dipakai ulang — yang baru cuma sub-kolom kedua di keterulangan.
- **Empat kolom `akurasi` BUKAN pengulangan.** `pengulangan_arah` melabelinya `z`, `m`, `m'`,
  `z'` — nol sebelum, dua pembacaan berbeban, nol sesudah. Jangan ditulis "Pengulangan 1..4".
- **Empat dropdown menentukan ANGKA**, bukan tampilan: `tipe_timbangan`
  (`Non-Analytical`/`Analytical` — memilih tabel anak timbangan F1 vs E2), `varian_master`
  (`kg`/`gram`/`substitusi` — memilih revisi master), `tipe_display`, `jenis_timbangan`.
  Pilihannya dikirim server; **jangan dipetakan ulang di HP.**
- **Blok tingkat-sesi lewat `spesifikasi_alat`**, bukan `measurements`: `keterulangan`,
  `eksentrisitas`, `histeresis`, plus `varian_master`/`tipe_display`/`tipe_timbangan`/`satuan`.
- **`measurements[].titik_ukur` tetap wajib** (jumlah nominal keping, = kolom `Nominal` kertas).
  Massa konvensionalnya diturunkan server dari tabel anak timbangan, jangan dikirim dari HP.
- **`spesifikasi_alat.keterulangan` / `.eksentrisitas` / `.histeresis` berbentuk OBJEK**, bukan
  teks — kunci `spesifikasi_alat` lain tetap teks pendek (maks 64 karakter).
- **`measurements[].nominal` urutannya MENGIKAT** — Mass 1..6 kolom-major. Slot pertama dapat
  `ci` = 10 di varian substitusi; keping yang mendarat di slot salah menggeser budget tanpa error.
- **DUA ketidakpastian per titik** (NMI Monograph 4). `ketidakpastian_diperluas` = U95% of
  **Correction** (kolom Correction, bagian 3 sertifikat). U95% of **Weighing** (bagian 7) ikut di
  `type_b_components` sebagai baris ber-`sumber: "u95_penimbangan"`. Tiap baris budget bawa
  `budget: "koreksi" | "penimbangan"` — nama komponennya memang bertabrakan antar-budget.
- **Belum ada jalur kamera** (`bentuk_pindai_foto.didukung = false`) dan **belum ada vonis
  PASS/FAIL** (`punyaToleransi()` = false; batas keberterimaannya MPE kelas SNSU PK.M-02:2021
  yang butuh nilai `e` dari teknisi). Jangan gambar tombol foto atau chip lulus/tidak.
- **`kode_dokumen` null** — kertas lembar kerjanya belum pernah dikirim lab; ketiga workbook cuma
  memuat `SIDIK-FM-CAL-2403_Rev. 0`, formulir SERTIFIKAT bersama.

Tiga sesi contoh sudah ter-seed: `011-CAL-525` (kg), `019-CAL-425` (gram, Analytical),
`0136-CAL-123` (substitusi 2000 kg).

### `status_standar` di respons sesi — banner kepala lembar kerja

✅ **Live 25 Jul.** Ikut di `GET /api/calibrations` & `GET /api/calibrations/{id}`.

```json
"status_standar": {
  "ringkasan": "expired",
  "pesan": "ONE OR MORE STANDARD EXPIRED",
  "standar": [
    { "id": 10, "nama": "pH Buffer Solution 7", "status": "valid", "hari_menuju_kadaluarsa": 190 },
    { "id": 12, "nama": "Termometer & Sensor Std.", "status": "expired", "hari_menuju_kadaluarsa": -3 }
  ]
}
```

- **`ringkasan` itu status TERBURUK** dari semua standar yang kepakai di sesi itu:
  standar default sesi, thermohygro, standar per titik ukur (buffer 4/7/10
  masing-masing punya sertifikat sendiri), dan baris Usage Check. Satu yang
  kadaluarsa udah cukup nahan penerbitan sertifikat, jadi banner-nya nggak boleh
  kalem cuma karena standar lain masih valid.
- **`pesan` udah siap tampil** — jangan disusun ulang di mobile, biar kalimatnya
  sama sama yang tercetak di lembar kerja. **`null` = nggak usah nampilin banner
  sama sekali.**
- **`standar[]`** buat badge per baris di bagian PENGERJAAN. Standar yang kepakai
  dari dua jalur (mis. standar default sesi juga kepakai di titik pertama) cukup
  muncul sekali.

### `GET /api/standards` — isi dropdown "Standar Acuan"

✅ **Live sejak 14 Jul.** Baca: semua role (termasuk viewer). Nggak pakai paginasi — daftar standar lab itu pendek, jadi langsung kekirim semua (sama kayak `/categories`).

```json
{
  "data": [
    {
      "id": 1,
      "nama": "Gauge Block Set Grade 0",
      "merk": "Mitutoyo",
      "model": "516-905",
      "serial_number": "GB-STD-001",
      "no_sertifikat": "SNSU/2025/P-0142",
      "tertelusur_ke": "SNSU-BSN",
      "berlaku_sampai": "2027-07-13",
      "masih_berlaku": true,
      "ketidakpastian": 0.0004,
      "satuan_ketidakpastian": "mm",
      "faktor_cakupan": 2,
      "drift": null
    }
  ]
}
```

> ## ✅ 25 Jul — `status_kalibrasi` & `hari_menuju_kadaluarsa` (worksheet-ph §2.1)
>
> `masih_berlaku` (bool) nggak cukup buat kepala lembar kerja: worksheet-nya punya
> state **TENGAH** — "mau kadaluarsa". Sekarang tiap standar ikut bawa:
>
> ```json
> "status_kalibrasi": "valid",          // valid | warning | expired
> "hari_menuju_kadaluarsa": 23
> ```
>
> - **`hari_menuju_kadaluarsa` BERTANDA**: positif = sisa hari, `0` = habis hari
>   ini, **negatif = udah lewat** (`-12` artinya kadaluarsa 12 hari lalu). `null`
>   kalau standar itu nggak punya tanggal berlaku — beda artinya dari `0`.
> - **Ambang `warning` ditentukan BACKEND**, per organisasi
>   (`organization.settings.reminder_hari_sebelum`, default **30 hari**) — knob yang
>   sama dipakai reminder alat jatuh tempo. Sengaja satu sumber: kalau mobile
>   nentuin ambangnya sendiri, dia bisa nampilin VALID buat standar yang nanti
>   ditolak backend waktu approve, dan teknisi baru tahu setelah kerjaannya kelar.
> - ⚠️ **`status_kalibrasi` yang jadi pegangan, BUKAN `hari_menuju_kadaluarsa`.**
>   Standar yang habis HARI INI balik `hari_menuju_kadaluarsa: 0` tapi
>   `status_kalibrasi: "expired"` — konsisten sama `masih_berlaku` dan sama aturan
>   yang nolak `POST /calibrations` dengan `422`. Jangan nurunin status sendiri
>   dari angka harinya; pakai angkanya buat teks doang ("lewat 12 hari").

> **Pakai `masih_berlaku`, jangan banding-bandingin `berlaku_sampai` sendiri** — gampang salah zona waktu. Standar yang `masih_berlaku: false` **ditolak `422`** kalau dipakai kalibrasi (ketertelusurannya putus), jadi jangan dibikin bisa dipilih di dropdown.
>
> Standar kadaluarsa **tetap ikut kekirim**, sengaja — kalau disembunyiin, teknisi yang nyari standar yang biasa dia pakai bakal ngira datanya kehapus, padahal cuma perlu dikalibrasi ulang. Kalau mau yang bersih aja: **`GET /api/standards?berlaku_saja=true`**.
>
> `ketidakpastian` itu nilai **diperluas** (udah dikali `faktor_cakupan`), persis kayak yang tertulis di sertifikat standarnya. Backend yang bagi balik waktu ngitung Type B — **mobile cukup nampilin apa adanya, jangan diutak-atik.**
>
> Ada juga **`GET /api/standards/{id}`** kalau butuh satu objek.
>
> **✅ 18 Jul — `POST`/`PUT`/`DELETE /api/standards` ternyata udah ada** (admin doang, dijaga `role:admin`) — dokumen ini ketinggalan, mobile baru sadar pas ngecek `StandardController.php` langsung. Layar kelola Standar Acuan (list + form CRUD) sekarang ada di app (Profil → Standar Acuan admin), dan field `model` yang sebelumnya kelewat di model mobile sekarang ikut ditangkep.

### `POST /api/calibrations`
Bikin sesi kalibrasi + kirim data mentah sekaligus. **Data dari input manual dan dari hasil scan kamera masuk ke endpoint yang sama persis** — nggak usah bikin endpoint terpisah buat OCR. Bedanya cuma di field `input_method` (buat statistik, bukan buat logic beda).

```json
{
  "equipment_id": 12,
  "kategori": "panjang",
  "input_method": "manual",
  "tanggal_kalibrasi": "2026-07-14T09:00:00Z",
  "suhu_ruang": 23.5,
  "kelembaban": 55.0,
  "measurements": [
    { "titik_ukur": 50.0, "pembacaan": [50.02, 50.01, 50.03], "satuan": "mm" },
    { "titik_ukur": 100.0, "pembacaan": [100.05, 100.04, 100.05], "satuan": "mm" }
  ]
}
```
`input_method`: `manual` atau `ocr`.

Response `201` — balikin sesi yang udah kehitung (lihat bentuknya di bawah).

> ## ✅ 26 Agt — bentuk PASANGAN buat 3 alat suhu baru (+ TIDS, 28 Agt)
>
> **Thermocouple · Termometer Gelas · Thermohygrometer** (alat ke-18, 19, 20) TIDAK
> memakai `measurements[].pembacaan`. **TIDS menyusul 28 Agt** — lihat blok
> khususnya di bawah. Keempatnya membaca **dua deret per titik** —
> probe standar lab dan UUT dicelup bersamaan ke dryblock/oilbath/chamber yang
> sama, lalu dibaca bergantian tiap 10 detik dalam satu sapuan 90 detik:
>
> ```
> 0″ standar · 10″ UUT · 20″ standar · 30″ UUT · … · 80″ standar · 90″ UUT
> ```
>
> Jadi nilai standarnya **data sesi**, bukan konstanta dari master `standards`
> seperti buffer pH 4,01. Kirim dua-duanya:
>
> ```json
> {
>   "equipment_id": 31,
>   "standard_id": 7,
>   "tipe_sensor": "Type K",
>   "alat_bantu": "A",
>   "measurements": [
>     { "titik_ukur": 50,  "no_probe": 1, "standar": [49.5, 49.5, 49.5, 49.5, 49.5], "uut": [49.9, 49.9, 49.9, 49.9, 49.9] },
>     { "titik_ukur": 100, "no_probe": 2, "standar": [99, 99, 99, 99, 99],           "uut": [99.9, 99.9, 99.9, 99.9, 99.9] }
>   ]
> }
> ```
>
> **Cara tahu lembar mana yang begini:** `GET /api/calibrations/lembar-kerja`
> memulangkan `bagian[].tabel[]` yang tiap elemennya punya **`peran`**
> (`standar` / `uut`). Lembar datar tidak punya `peran`. Jangan hardcode daftar
> kode profil — baca `peran`.
>
> **`grup` tidak selalu ada.** Tiga lembar pasangan pertama (Thermocouple,
> Termometer Gelas, Thermohygrometer) mengisinya; **TIDS tidak mengirim kuncinya
> sama sekali** — hilang dari JSON, bukan berisi `null`. Identitas tabel TIDS
> dipegang `tahap` (`pembacaan_standard` / `pembacaan_uut`), karena kunci sel
> berkas geometri OCR-nya dibangun dari situ dan kertasnya sudah tercetak. Jadi
> yang membaca wajib punya jalur cadangan kunci-hilang (`kunciTabel` di HP jatuh
> ke `peran`, dan itu tetap unik) — bukan cuma pemeriksaan `=== null`.
>
> ### `tipe_sensor` vs `tipe_thermocouple` — dua hal, dan gampang ketuker
>
> Namanya mirip, letaknya beda, dan yang satu menggerakkan angka sementara yang
> satu tidak.
>
> | | `tipe_sensor` | `spesifikasi_alat.tipe_thermocouple` |
> |---|---|---|
> | Milik siapa | sensor **acuan lab** | alat **pelanggan** yang dikalibrasi |
> | Di kertas | blok *Pengerjaan* | blok *Identitas Alat dan Data Customer* |
> | Pilihan | 3 (yang lab punya sertifikatnya) | 10 (sesuai `SIDIK-FM-CAL-0535_Rev.2`) |
> | Efek ke angka | **memilih tabel koreksi** + 2 komponen budget | **nol** |
> | Di sertifikat | tercetak di tabel standar | tidak tercetak |
>
> Di master dua-duanya ada dan sering bernilai sama — `INPUT DATA!E4`
> (`Sensor Type (UUT)`) dan `INPUT DATA!O23` (`Standar Sensor`) sama-sama `2` di
> sesi contoh, dua-duanya Type K. Kebetulan itu yang bikin gampang disangka satu
> kolom.
>
> **Jangan memanjangkan `tipe_sensor` jadi sepuluh** cuma karena kertas UUT-nya
> sepuluh: lab cuma punya sertifikat & ketertelusuran buat RTD, Type K, dan
> Type N. Tujuh sisanya di `DATABASE!Q23:Q27` memang tercantum tanpa nomor seri
> dan tanpa ketertelusuran — lab tidak memilikinya.
>
> ### Field per alat
>
> | Field | Alat | Isi | Kalau kosong |
> |---|---|---|---|
> | `tipe_sensor` | Thermocouple | `RTD` · `Type K` · `Type N` | angkanya DITAHAN, alasannya di `belum_dihitung` |
> | `spesifikasi_alat.tipe_thermocouple` | Thermocouple | `Type K/N/S/J/B/E/T/R` · `RTD/PT100` · `Lainnya` | tidak menahan apa pun — catatan kerja |
> | `spesifikasi_alat.tipe_thermocouple_lain` | Thermocouple | teks bebas, cuma waktu pilihannya `Lainnya` | idem |
> | `alat_bantu` | Thermocouple | `A` (Isotech, −20…150 °C) · `B` (Techne, 150…600 °C) | idem |
> | `alat_bantu` | Termometer Gelas | `satu` · `dua` (dua oilbath) | idem |
> | `measurements[].no_probe` | Thermocouple | Type K → 1–16 · Type N → **3–12** · RTD → 17 | titik itu diblokir |
> | `tipe_pencelupan` | Termometer Gelas | `Partial` / `Total` / `Complete Immersion` | cuma peringatan (tercetak di sertifikat) |
> | `titik_es` | Termometer Gelas | array 3 angka, uji titik es 30 menit | komponen budget-nya dihitung nol |
> | `measurements[].parameter` | Thermohygro | `suhu` / `kelembaban` | dianggap `suhu` |
> | `tipe_sensor` | **TIDS** | `RTD` · `Type K` · `Type N` | angkanya DITAHAN |
> | `alat_bantu` | **TIDS** | `A` (Isotech) · `B` (Techne) | angkanya DITAHAN |
> | `measurements[].no_probe` | **TIDS** | Type K → 1–16 · Type N → **3–12** · RTD → 17 | titik itu diblokir |
> | `titik_es` | **TIDS** | array 2 angka (Awal & Akhir uji titik es 0 °C) | komponen `Drift UUT` jadi nol + peringatan sesi |
>
> **`no_probe` penomorannya BEDA per tipe** dan itu dari kertasnya sendiri: *"If
> using Thermocouple Type N, No. Thermocouple START FROM 3. If using PRT PT100
> (RTD), No. Thermocouple ALL 17."* Dropdown-nya sudah dikirim bentuk lembar kerja
> lengkap dengan `grup` = nama tipe sensornya, jadi saring dari situ — jangan
> ditulis ulang di HP.
>
> ### 🆕 28 Agt — TIDS ikut jalur pasangan, dan `pembacaan` datar DIPENSIUNKAN
>
> Lembar **Temperatur Indikator dengan Sensor** (`SIDIK-FM-CAL-0506 Rev.4`) pindah
> ke jalur ini begitu dua workbook master TIDS turun dari lab. Yang berubah buat
> HP:
>
> | | Sebelum | Sesudah |
> |---|---|---|
> | Tabel `Pembacaan Standard` | `simpan_ke: null` — **35 kotak yang diisi teknisi nggak pernah nyampe server** | `measurements[].standar` |
> | Tabel `Pembacaan Alat` | `measurements[].pembacaan` | `measurements[].uut` |
> | `tabel[].peran` | tidak ada | `standar` / `uut` |
> | Kolom per baris | tidak ada | `kolom_baris`: `no_probe` (No. Termokopel) |
> | Uji titik es | `spesifikasi_alat.titik_es_awal` / `.titik_es_akhir` | `titik_es_1` / `titik_es_2` → kolom sesi `titik_es` |
> | `budget_ketidakpastian.tersedia` | `false` | **`true`** |
> | `sumbu_uut.keputusan_skema` | `belum_diambil` | **`lima_ulangan`** |
>
> **Payload lama tetap tersimpan.** Server memindahkan `measurements[].pembacaan`
> ke deret `uut` kalau `standar`/`uut` dua-duanya kosong — jadi APK yang belum
> diperbarui nggak kehilangan kerja lapangannya. Yang HILANG tetap deret
> standarnya (memang nggak pernah dikirim), dan tanpa itu sesinya nggak kehitung.
>
> **Lima kolom itu lima ULANGAN, bukan lima UUT.** Kepala kolom di kertas berbunyi
> `0" (UUT1)`…`90" (UUT5)` dan dulu dibaca sebagai lima alat pelanggan dalam satu
> lembar. Dua workbook master menamai kolom yang sama `PRT1`…`PRT5` lalu
> memakainya `AVERAGE`+`STDEV` per baris. Label cetaknya **tidak diubah** (itu
> jangkar sumbu mendatar jalur foto); yang berubah artinya, dan artinya dikirim di
> `sumbu_uut.keputusan_skema` + `sumbu_uut.daftar[].label_master`.
>
> **Tiga baris `Standard used`, bukan dua.** Baris ketiga Temperature Recorder
> Graptech GL840 (s/n `C305B1470`) — keluarga standar itu yang menentukan tabel
> koreksi mana yang dipakai (`recorder` per KANAL, `constant`/`yokogawa` per tipe
> sensor). Server menurunkannya dari `standard_id` yang dipilih; HP nggak perlu
> mengirim kode keluarganya.
>
> **Peringatan sesi baru yang wajib ditampilkan:**
> `tids_master_recorder_sel_tetap` & `tids_master_tiga_komponen_tidak_dijumlah` —
> dua-duanya menyebut penyimpangan workbook master yang ditiru apa adanya, dan
> tiga dari empat penyimpangan itu bikin U95 lebih KECIL. Ini yang menahan tombol
> APPROVE sampai ada manusia yang membacanya.
>
> **Thermohygro tidak punya `alat_bantu`.** Chamber-nya (Biobase ≥ 50 %RH / GEA
> < 50 %RH) diturunkan SERVER dari set point, karena satu sesi memakai dua-duanya
> sekaligus dan masing-masing punya U95 sendiri. Tabel standar kelembapan membawa
> `chamber_per_baris` supaya HP bisa menuliskannya di sebelah set point.
>
> ### Yang balik di `GET /api/calibrations/{id}`
>
> `alat_bantu`, `tipe_pencelupan`, `titik_es`, dan `pembacaan_mentah[].peran_sensor`
> + `.sensor_ke` semuanya ikut. Itu yang bikin sesi yang dikembalikan admin pulang
> UTUH — tanpa `peran_sensor`, HP tidak punya cara tahu angka mana milik deret yang
> mana, dan teknisi mengetik ulang dua tabel penuh.
>
> Plus **`alat_bantu_label`** — nama unitnya, bukan kodenya:
>
> ```json
> { "alat_bantu": "A", "alat_bantu_label": "A — Isotech Fast Cal Low (−20…150 °C)" }
> ```
>
> Ada karena dua pembaca respons ini butuh hal berbeda. Lembar kerja yang dibuka
> lagi butuh `alat_bantu` mentah — dropdown-nya mencocokkan `nilai`, dan nama tiap
> pilihan sudah datang bareng `GET /api/calibrations/lembar-kerja`. Layar detail
> admin tidak memuat template itu, jadi di sana `A` tetap `A`.
>
> **Jangan salin peta kode→nama ke HP.** Daftarnya bertambah begitu lab membeli
> dryblock baru, dan peta yang tertinggal menampilkan kode mentah tanpa satu pun
> error — di layar yang justru dipakai memutuskan penerbitan sertifikat. `null`
> untuk alat yang tidak punya alat bantu (termasuk Thermohygro) dan untuk kode
> yang tidak dikenal profilnya.
>
> **U95-nya SATU per sesi** (Thermohygro: satu per grup parameter+chamber), dicetak
> sebagai baris di bawah tabel — bukan kolom per titik. `desimal_u95` tetap dibaca
> dari respons seperti biasa.

> ## ✅ 2 Sep — TEBAKAN MESIN per sel (`*_ocr`), buat mengukur akurasi kamera
>
> Kunci OPSIONAL. Lembar yang seluruhnya diketik tangan tidak mengirimnya sama
> sekali, dan tanpa kunci ini perilaku server sama persis seperti sebelumnya.
>
> ### Kenapa ada
>
> Teknisi mengoreksi angka hasil foto **di kotak yang sama**. Begitu dia mengetik
> ulang, tebakan mesinnya tertimpa — dan yang sampai server cuma angka akhir.
> Akibatnya akurasi kamera **tidak bisa dihitung sama sekali**, termasuk metrik
> yang paling menentukan: sel yang keisi otomatis dengan keyakinan tinggi padahal
> salah. Itu satu-satunya kegagalan yang tidak ada yang lihat sampai sertifikatnya
> terbit.
>
> Yang membacanya `php artisan ocr:akurasi-kamera`.
>
> ### Bentuk dasarnya
>
> ```json
> { "raw_text": "5O.O2", "confidence": 0.93 }
> ```
>
> - `raw_text` — teks **APA ADANYA** dari pengenal, maksimal 255 karakter.
>   Jangan dibersihkan, jangan ditambah koma, jangan ditebak desimalnya.
>   Yang jelas ngawur justru contoh paling berharga.
> - `confidence` — 0..1, **boleh tidak ada**. ML Kit cuma menyetel skor di
>   sebagian versi & perangkat. Yang tidak diketahui **jangan diisi angka
>   karangan**: kunci `confidence`-nya dihilangkan saja. Skor karangan persis
>   yang bikin sel salah divonis hijau.
>
> ### Enam bentuk, ikut bentuk deret nilainya
>
> | Lembar | Kunci | Bentuk |
> |---|---|---|
> | ~13 lembar titik × Repeat | `measurements[].ocr` | deret, sejajar `pembacaan` |
> | Thermocouple, T. Gelas, Thermohygro, **TIDS** | `measurements[].standar_ocr` · `.uut_ocr` | deret, sejajar deret sisinya |
> | Timer/Stopwatch | `measurements[].standar_ocr` · `.uut_ocr` | deret berisi **objek per kotak**: `{jam: {...}, menit: {...}, detik: {...}, milidetik: {...}}` |
> | 5 Enclosure (grid) | `measurements[].sensor_grid[].ocr` | deret, sejajar `pembacaan` baris itu |
> | 5 Enclosure (dua baris deret) | `measurements[].indikator_ocr` · `.suhu_ruang_ocr` | deret, sejajar deret angkanya |
> | Timbangan (blok Repeatability) | `spesifikasi_alat.keterulangan.baris[].<kolom>_ocr` | deret, sejajar `<kolom>` |
> | Autoklaf (`POST` · `PUT /calibrations/autoclave`) | `ocr.<jalur nilainya>` | bercermin ke jalur nilainya, berawalan `ocr.` |
>
> ### Aturan yang MENGIKAT
>
> 1. **Panjangnya selalu sepanjang deret nilainya**, termasuk `null`-nya. Server
>    membaca `$ocr[$urutan]` dengan indeks `pembacaan` yang **sama persis**, jadi
>    deret yang dirapatkan bikin tebakan Repeat 3 tercatat sebagai tebakan
>    Repeat 1 — pasangan yang salah, tanpa satu pun error.
> 2. **Sisi standar & sisi UUT tidak boleh tertukar.** Yang tercetak di sertifikat
>    `Correction`, yaitu SELISIH keduanya; tebakan yang tertukar sisi menggeser
>    selisih itu sementara kedua angkanya tetap wajar.
> 3. **Jangan kirim kunci kosong.** Deret berisi `null` semua bikin pembacanya
>    mengira ada jalur kamera di kolom itu. Satu set point grid bisa punya 40
>    baris; kunci kosong di tiap baris itu beban yang tidak dibayar apa pun.
> 4. **Timer/Stopwatch: jangan gabungkan empat kotak jadi satu teks.** Server yang
>    menyusunnya jadi satu penunjukan, lewat jalur yang **sama** dengan yang
>    menyusun nilai finalnya. Kalau HP yang menyusun, dua sisi memakai jalan
>    berbeda — dan begitu salah satunya berubah, yang diadu bukan lagi dua besaran
>    yang sama.
>
> ### Yang ditolak server
>
> | Keadaan | Akibat |
> |---|---|
> | Kotak Timer yang tidak dikenal (mis. `milidetk`) | **422** |
> | `confidence` di luar 0..1, `raw_text` > 255 karakter | **422** |
> | Timer: ada kotak berisi yang tidak ketebak | tebakannya **dibuang** — menyusun dari sebagian berarti mencampur tebakan mesin dengan ketikan teknisi |
> | Timer: tebakan bukan angka (mis. `1S`) | **ditolak**, tidak dibulatkan. `(int) '1S'` di PHP itu `1` — diam dan salah |
>
> ### Efek sampingnya ke gerbang verifikasi
>
> Baris yang **membawa tebakan** lahir `is_verified: false` dan
> `input_source: "ocr"` — **walaupun `input_method` sesinya `manual`**. Ini
> disengaja: sebelumnya beberapa jalur cuma punya satu gerbang (`input_method`),
> jadi baris yang benar-benar dari kamera lolos jadi terverifikasi begitu sesinya
> tercatat manual, dan gerbang approve tidak pernah bunyi.
>
> Konsekuensi buat HP: sesi yang mengirim tebakan **wajib** melewati
> `POST /calibrations/{id}/measurements/verify` sebelum bisa disetujui admin.
>
> **Sejak 2 Okt 2026** konfirmasi itu mencatat **siapa & kapan**
> (`raw_measurements.verified_by`, `verified_at`) dan hanya diterima selama sesi
> `draft`, `perlu_revisi`, atau `menunggu_approval`; status lain dijawab `422`.
> Orang yang mengonfirmasi hasil pindai sebuah sesi **tidak bisa** menyetujui
> atau mengesahkan sesi itu (lihat `approve` di bawah).

#### Lembar Enclosure: centang SATU kalibrator (sejak 4 Okt 2026)

Lembar Enclosure (Oven, Furnace, Bath, Inkubator, Refrigerator) tidak punya
kotak `standard_id`. Server menurunkan kalibrator sesi dari baris
`standar_dicek` yang `dipakai: true` dan merk-nya Constant, Yokogawa, atau
Recorder (ejaan "Graphtech" dan "Graptech" sama-sama dikenali).

| Keadaan | Akibat |
|---|---|
| Satu kalibrator tercentang | diturunkan jadi `standard_id` sesi, titik terhitung |
| Dua kalibrator atau lebih tercentang, **dikirim** (tanpa `status` atau `menunggu_approval`) | **422** di `errors.standar_dicek`, menyebut nama + S/N tiap kalibrator yang tercentang. Sesi tidak tersimpan |
| Sama, tapi `status: "draft"` | tersimpan, kalibrator **tidak ditebak**, peringatan sesi `enclosure_kalibrator_ganda` |
| `standard_id` dikirim eksplisit | `standard_id` itu yang dipakai, centangan tidak dinilai |

`POST /calibrations/preview` memakai validasi yang sama, jadi preview juga
menjawab 422 begitu dua kalibrator tercentang. Itu disengaja: teknisi tahu
sebelum menekan Kirim. HP cukup menampilkan `errors.standar_dicek` apa adanya.

Latar: sesi Oven produksi `KAL/2026/08/0002` mencentang Constant 40T dan
Yokogawa CA 150, lolos terkirim, lalu 220 pembacaannya tidak menghasilkan
satu titik pun.

#### `meta.belum_dihitung` di jawaban simpan (8 Okt 2026)

`POST /api/calibrations` (201) dan `PUT /api/calibrations/{id}` (200) sekarang
membawa `meta.belum_dihitung` — **bentuk sama persis** dengan
`data.belum_dihitung` di preview (4a): `[{titik_ke, alasan}]`. Kosong (`[]`)
kalau semua titik terhitung, atau kalau kiriman tidak membawa `measurements`.
Kunci tambahan, tidak mengubah `data`.

Gunanya: sesi bisa tersimpan dengan NOL baris hitungan (mis. alat berkemampuan
"Pipet Ukur" — lembar berskala — dikirim dengan satu titik). Dulu jawabannya
201 tanpa satu kalimat pun. HP sebaiknya menampilkan isinya sesudah kirim
("Tersimpan, tapi titik X belum dihitung: …"). Jawaban kiriman ulang
(`client_request_id` yang sama) tidak membawa `meta`.

Admin melihat alasan yang sama di `GET /calibrations/{id}/validasi` sebagai
peringatan `volumetric_titik_belum_dihitung` (lembar Volumetric).

#### Labu Ukur & Pipet Volume: standar sesi diturunkan server (8 Okt 2026)

Lembar Volumetric tidak punya kotak `standard_id`. Untuk Labu Ukur & Pipet
Volume, server menurunkan `standard_id` sesi dari neraca yang dipakai
(`spesifikasi_alat.volumetric.neraca`, dicocokkan ke master standar lewat nama &
S/N). Mencentang SATU neraca di Usage Check (Excellent / Mettler / **Fujitsu**)
menimpa isian "Balance Used"; mencentang dua neraca lalu mengirim → **422**
`errors.standar_dicek`. Termometer standar (Yokogawa CA 150 "Termometer & Sensor
Std.") dan sensor PRT Pt-100 SELALU dianggap dipakai — tidak perlu dicentang.

#### Labu Ukur & Pipet Volume: enam bacaan suhu air (9 Okt 2026)

`measurements[].vol_suhu` Labu Ukur & Pipet Volume menerima **3 atau 6** kotak
per titik. Enam = awal & akhir tiap ulangan, urut X1 awal, X1 akhir, X2 awal,
X2 akhir, X3 awal, X3 akhir (workbook Rev.7 `INPUT DATA!H39:M39`). Profil Volumetric
lain tetap tepat 3 (`size:3`).

APK terpasang membaca `pengulangan`/`pengulangan_arah` dari server, jadi otomatis
menggambar enam kotak. Kiriman **tiga** angka hanya datang dari HP yang memakai
bentuk lembar lama ter-cache/offline, atau klien lama; tetap diterima dan angkanya
tidak bergeser.

Enam kotak ditafsir **per posisi** — kotak kosong tidak pernah dirapatkan:

| Isi enam kotak | Hasil |
|---|---|
| keenamnya terisi | enam bacaan (awal & akhir tiap ulangan) |
| hanya Awal (kotak 1, 3, 5), ketiga Akhir kosong | **satu bacaan per ulangan** — dihitung persis jalur tiga bacaan, tersimpan `sensor_ke` 1..3; nilai Akhir tidak dikarang |
| pola lain (mis. X1 lengkap, X2 hanya Akhir) | titik **tidak disimpan**; alasannya menyebut kotak yang kurang, mis. *"suhu air X2 Awal, X3 Awal, X3 Akhir belum diisi — lengkapi keenam kotak, atau isi kotak Awal saja …"* |

Ke mana alasan "tidak disimpan" itu pulang **bergantung pada keadaan sesi**:

- `POST` pertama, atau `PUT` atas sesi yang **belum** punya pembacaan → **201/200**,
  titik itu tidak punya baris sama sekali (berat & suhu yang sudah diketik pun
  tidak tersimpan di server), alasannya di `meta.belum_dihitung`.
- `PUT` atas sesi yang **sudah** punya pembacaan, dan tidak satu titik pun lengkap
  → **422** `errors.measurements` berisi alasan per titik di atas ("Belum ada titik
  yang lengkap untuk disimpan — pembacaan yang tersimpan tetap utuh, nggak ada yang
  dihapus. …"). Pembacaan lama tidak tersentuh. HP **wajib menyimpan isian lokalnya**
  — 422 ini bukan perintah memuat ulang.

Lainnya:

- Panjang selain 3/6 → **422** `errors["measurements.N.vol_suhu"]`, pesan
  menyebut kedua bentuk yang sah. Profil lain yang mengirim 6 → **422**.
- Tersimpan sebagai baris `raw_measurements` `peran_sensor = vol_suhu`,
  `sensor_ke` 1..6 (enam) atau 1..3 (satu per ulangan) — **nol kolom baru**.
  `CalibrationValidator` dan `kalibrasi:hitung-ulang` membacanya lewat
  `VolumetricGlasswareMentah`.
- `GET /calibrations/{id}` → `pembacaan_mentah`: titik Labu Ukur/PV yang
  tersimpan dengan TIGA suhu (sesi lama, atau kiriman Awal saja) disajikan dengan
  `pembacaan_ke` **1, 3, 5** — kotak X1/X2/X3 Awal — supaya draft yang dibuka ulang
  tidak mendarat di X1 Awal, X1 Akhir, X2 Awal. Baris tersimpan tidak diubah
  (`sensor_ke` tetap 1..3); dikirim ulang tanpa diubah = tiga bacaan yang sama.
- Bentuk lembar: tabel `vol_suhu` membawa `pengulangan: [1..6]` dan
  `pengulangan_arah` berlabel `X1 Awal` … `X3 Akhir` (kunci yang sudah dibaca HP).
- Jejak titik sesi enam bacaan memuat `volumetric_rev7_rentang_suhu_o35_tanpa_m39`
  (rentang u suhu meniru `O35 = MAX(H39:L39)`; U yang dipakai dan U bila `M39`
  ikut; pertanyaan lab volumetric no. 15). Kalau angka CETAK U95 bila `M39` ikut
  berbeda dari yang dipakai, `GET /calibrations/{id}/validasi` memberi PERINGATAN
  `volumetric_o35_menggeser_u_cetak` (pola `volumetric_suhu_25_5_menggeser_cetak`).

Rincian untuk HP: `docs/perintah-frontend-volumetric.md` §8.

#### `POST /api/calibrations/autoclave` · `PUT /api/calibrations/autoclave/{id}` — simpan & perbarui sesi Autoklaf (PUT live di produksi 15 Okt 2026, `main` `56668b1`)

Lembar Autoklaf (matriks) tidak lewat `POST`/`PUT /calibrations`: bodynya data ukur
mentah (`set_point`, `suhu`, `tekanan`, `waktu`, `ocr`) + identitas sesi, dan hasilnya
dibekukan di `hasil_autoclave`. Rincian body: `docs/perintah-frontend-autoclave.md`.

- **`POST /api/calibrations/autoclave`** → **201** `{data: CalibrationResource}`. Selalu
  membuat sesi BARU (kecuali `client_request_id` yang sama → **200** replay).
- **`PUT /api/calibrations/autoclave/{id}`** → **200**
  `{data: CalibrationResource, meta: {belum_dihitung: []}}`. Memperbarui sesi yang SAMA —
  dipakai waktu draft Autoklaf dibuka lagi lalu disimpan/dikirim. Dulu HP cuma punya
  `POST`, jadi tiap simpan ulang melahirkan draft kedua.
  - **Body sama persis dengan `POST`** (`AutoclaveStoreRequest`). `client_request_id`
    boleh ikut, tapi diabaikan: sesinya ditunjuk lewat URL, tidak ada replay.
  - `hasil_autoclave` dihitung ulang dari kiriman lewat jalur yang sama dengan `POST`
    (termasuk `lembar` mentah & blok `ocr`). `nomor_sesi`, pengisi lembar
    (`teknisi_id`), dan `client_request_id` tidak berubah.
  - `lembar` **bukan field body** — server yang menyalin data ukur kiriman ke
    `hasil_autoclave.lembar`. Data ukur diganti UTUH dari kiriman ini (blok yang tidak
    dikirim hilang dari snapshot), dan `equipment_id`, `input_method` (→ `manual`),
    `lokasi` (→ `lab`), `tanggal_kalibrasi` (→ kosong) selalu ditulis ulang. HP wajib
    mengirim lembar utuh, bukan selisihnya.
  - `status: "draft"` → jadi/tetap draft, `submitted_at` null. Berlaku untuk sesi
    `draft` **dan `perlu_revisi`** (Simpan Draf revisi lembar yang dikembalikan, sama
    dengan `PUT /calibrations/{id}`). Sesi `menunggu_approval` tidak bisa disimpan balik
    jadi draft (422, tabel di bawah).
  - Tanpa `status` atau `menunggu_approval` → masuk antrean approval, admin dikabari,
    lembar diarsip ke folder PT — sama dengan `POST`. `submitted_at`:
    - dari `draft`/`perlu_revisi` → waktu kirim ini (`now()`), sama dengan `PUT /calibrations/{id}`;
    - sunting admin atas sesi yang sudah `menunggu_approval` → waktu kirim lama
      **dipertahankan** (sunting bukan pengiriman baru).
  - **`set_point` boleh kosong untuk draft** (di `POST` maupun `PUT`). `hasil_autoclave`
    tetap dihitung dari bacaan yang ada, dengan `set_point: null` — server **tidak
    mengarang** set point (tak satu pun angka olahan bergantung padanya; dia cuma dicetak
    di sertifikat). Kiriman non-draft tanpa `set_point` tetap **422** `errors.set_point`.
  - Field admin (`nomor_order`, `suhu_ketidakpastian`, `kelembaban_ketidakpastian`)
    dari akun selain admin & super_admin **dibuang diam-diam** (bukan 422), di `POST` maupun `PUT` —
    sama dengan `POST /calibrations`. Dari admin, dua field ketidakpastian divalidasi
    `numeric|min:0`.
  - `catatan_revisi` & `revisi_field` dikosongkan **hanya kalau kiriman berakhir
    `menunggu_approval`**; `status: "draft"` (mis. Simpan Draf revisi lembar
    `perlu_revisi`) mempertahankan keduanya. Sama dengan `PUT /calibrations/{id}`.
    Sebelum 15 Okt 2026 keduanya dikosongkan di tiap `PUT` yang berhasil.
  - `meta.belum_dihitung` selalu `[]` (Autoklaf tidak punya titik GUM); kuncinya ada
    supaya bentuknya sama dengan `PUT /calibrations/{id}`. `POST` tidak membawa `meta`.

| Keadaan | Jawaban |
|---|---|
| Teknisi yang bukan pengisi lembar, atau sesi lab lain | **404** |
| Viewer | **403** (gerbang rute `role:admin,teknisi`) |
| super_admin (sejak 15 Okt 2026, K-49-14) | diperlakukan **sama dengan admin** — boleh mengubah lembar orang lain & lembar `menunggu_approval` (koreksi angka wajib `alasan_koreksi`, tercatat sebagai koreksi atas namanya) |
| Sesi bukan sesi Autoklaf (`hasil_autoclave` kosong) | **422** `message`: "Sesi ini bukan sesi Autoklaf — simpan lewat PUT /calibrations/{id}, bukan jalur Autoklaf." |
| Sesi `disetujui` (semua peran) | **422** `message`: "Sesi yang udah disetujui nggak bisa diubah — sertifikatnya udah terbit." |
| Teknisi atas sesi `menunggu_approval` (atau status lain di luar `draft`/`perlu_revisi`) | **422** `message`: "Sesi yang lagi nunggu approval nggak bisa diubah teknisi. …" |
| `status: "draft"` untuk sesi `menunggu_approval` (praktisnya admin — teknisi sudah ditolak baris di atas) | **422** `message`: "Lembar ini sedang menunggu approval, jadi nggak bisa disimpan balik jadi draft. Simpan tanpa `status: draft`, atau kembalikan lembarnya ke teknisi lewat Tolak." |
| Kiriman non-draft tanpa `set_point` | **422** `errors.set_point`, sama dengan `POST` |
| Kiriman tanpa satu bacaan pun (disk, indikator, suhu ruang, Indikator Pressure, pembacaan standar semuanya kosong/absen) padahal lembar tersimpan sudah berisi bacaan | **422** `errors.lembar` — **tidak ada yang dihapus**. HP wajib menyimpan isian lokalnya dan memuat ulang lembar, bukan mengulang kiriman yang sama. Draft yang memang belum berisi bacaan tetap boleh disimpan kosong |
| Admin mengubah angka lembar sesi `menunggu_approval` tanpa `alasan_koreksi` | **422** `errors.alasan_koreksi` (min 10, maks 500 karakter) — sama dengan `PUT /calibrations/{id}` |
| Admin mengirim `suhu_ketidakpastian`/`kelembaban_ketidakpastian` bukan angka atau negatif | **422** `errors.<field>` |
| Body tidak lolos `AutoclaveStoreRequest` | **422** `errors.*`, sama dengan `POST` |

Admin boleh mengubah `draft`, `perlu_revisi`, dan `menunggu_approval`. Koreksi admin atas
angka yang sudah dikirim tercatat di jejak audit (nilai lama & baru `lembar` + alasan), dan
admin itu **tidak bisa** menyetujui sesi yang sama (`penyetuju_mengoreksi_pembacaan`).
Menyimpan ulang tanpa mengubah angka (mis. cuma nomor seri) tidak meminta alasan.

**Batas yang diketahui (belum ditutup, 15 Okt 2026):**
- Sesi Autoklaf yang tersimpan sebelum `lembar` ikut disimpan (20 Agt 2026, `2b64fec`)
  tidak terdeteksi sebagai koreksi admin — tanpa `alasan_koreksi`, tanpa penanda untuk
  `PemisahanWewenang` — dan tidak dilindungi penjaga `errors.lembar`.
- Tiap `PUT` yang berakhir `menunggu_approval` mengirim ulang kabar ke semua admin aktif,
  termasuk sunting admin atas sesi yang sudah antre.
- Tidak ada versi/ETag: simpan terakhir yang menang, tidak ada 409. Nilai lama tetap di
  `audit_logs` (`Diaudit`), tapi tidak ada yang diperingatkan.

Mobile memakai `PUT` ini sejak rilis 1.0.695 (PR mobile #205). Rincian untuk HP:
`docs/perintah-frontend-autoclave.md` §8.

### 4a. `POST /api/calibrations/preview` — hitung sambil ngetik

✅ **Live 25 Jul.** Diminta di `permintaan-worksheet-ph.md` §4. Admin & teknisi;
viewer `403`. Rate limit **120/menit per IP** (dipanggil tiap selesai satu baris,
bukan sekali per sesi).

**Body-nya SAMA PERSIS kayak `POST /api/calibrations`** — kirim aja draft yang
sedang diisi. Nggak perlu payload kedua, nggak perlu field tambahan.
`client_request_id` boleh ikut, diabaikan (preview bukan submit).

**Nggak nyimpen apa pun**: nggak ada baris sesi/pembacaan/hitungan, nggak makan
nomor sesi, nggak ngirim notifikasi, nggak nyiarin sinyal realtime. Aman dipanggil
tiap ketukan.

Response `200`:

```json
{
  "data": {
    "keputusan": "PASS",
    "hasil": {
      "rata_rata": 7.03, "error": 0.03,
      "ketidakpastian_gabungan": 0.01055448,
      "faktor_cakupan_k": 2, "ketidakpastian_diperluas": 0.02110895,
      "keputusan": "PASS"
    },
    "titik": [ { "titik_ke": 1, "rata_rata": 7.03, "error": 0.03, "koreksi": -0.03, "…": "…" } ],
    "lembar_perhitungan": [
      { "tahap": "sebelum_adjustment", "judul": "Before Adjustment Reading",
        "titik": [ { "titik_ke": 1, "standard": 7.0021, "average": 7.11, "correction": 0.1079, "stdev": 0.01414, "…": "…" } ],
        "max_stdev": 0.01414 },
      { "tahap": "sesudah_adjustment", "judul": "After Adjustment Reading", "titik": [ "…" ], "max_stdev": 0.01 }
    ],
    "kondisi_lingkungan": {
      "suhu": { "awal": 22.2, "akhir": 22.4, "average": 22.3, "delta": 0.2, "u95_sertifikat": 0.2, "nilai_terkoreksi": 22.3, "satuan": "°C" },
      "kelembaban": { "…": "…" },
      "thermohygro": null, "thermohygro_serial": null
    },
    "belum_dihitung": [
      { "titik_ke": 3, "alasan": "Baru 1 pembacaan terisi, minimal 2 — standar deviasi nggak bisa dihitung dari satu angka." }
    ]
  }
}
```

**Yang penting dipahami soal bentuknya:**

- **`hasil` & `titik` sama arti + sama bentuk kayak di `GET /api/calibrations/{id}`.**
  Dua-duanya lewat helper yang sama di backend, jadi **parser yang udah ada bisa
  dipakai ulang apa adanya**. `hasil` = ringkasan titik penentu (yang paling mepet
  batas toleransi), bukan gabungan semua titik.
- **`lembar_perhitungan` = `data.hasil`-nya `GET /api/calibrations/{id}/perhitungan`**,
  byte-per-byte. Namanya beda **sengaja**: di detail sesi, key `hasil` artinya
  ringkasan titik penentu. Satu nama dua arti itu jebakan, jadi di sini dipisah.
  Isinya dua tabel (Before/After adjustment) lengkap sama baris Average,
  Correction, STDEV, dan MAX STDEV — persis kolom yang dihitung Excel-nya lab.
  Tiap tabel juga membawa kunci `max_stdev_kelompok`: `null` untuk semua alat selain
  Spectrophotometer, untuk tabel Before (as-found tidak masuk budget), dan untuk tabel
  tanpa titik aktif; selain itu tiga baris `{grup, judul, satuan, max_stdev, jumlah_titik, dikecualikan_nm}`
  (Holmium, Didynium, %T). Klien lama boleh mengabaikannya, `max_stdev` tidak berubah.
- **`belum_dihitung`** ngasih tahu KENAPA satu titik belum keluar angkanya. Tanpa
  ini, titik yang nggak muncul di `titik` kelihatan kayak bug. Alasannya sudah
  berupa kalimat siap tampil — jangan disusun ulang di mobile.
- **`keputusan` di top-level** sama nilainya sama `hasil.keputusan`. Ada di luar
  supaya tetap kebaca waktu `hasil` masih `null` (belum ada titik yang kehitung).
- `titik` **cuma berisi titik yang bisa dihitung**. Titik yang belum cukup datanya
  pindah ke `belum_dihitung`, jadi `titik` bisa lebih pendek dari `measurements`.

> **Angkanya dijamin identik sama yang nanti tersimpan** — bukan "mirip". Preview
> dan submit mutar fungsi yang sama, dan pembulatan ke presisi kolom DB dilakuin
> sebelum keduanya, jadi nggak ada selisih di desimal jauh. Ada test yang ngirim
> payload sama ke `/preview` dan ke `/calibrations` terus ngebandingin field per
> field (`CalibrationPreviewTest`). Ini yang bikin aman nampilin angkanya ke
> teknisi: yang di layar sama sama yang bakal tercetak di sertifikat.
>
> Makanya **jangan hitung Average/Correction/STDEV sendiri di mobile** walau
> rumusnya kelihatan sepele. Bukan soal susah — soal `standard` di lembar
> perhitungan itu nilai buffer pada SUHU LARUTAN saat itu (4,0092252 di 22,2 °C),
> bukan nominal 4,00, dan diturunkan dari persamaan di sertifikat buffer.

### `GET /api/calibrations` · `GET /api/calibrations/{id}`
```json
{
  "data": {
    "id": 88,
    "equipment": { "id": 12, "nama_alat": "Jangka Sorong Mitutoyo" },
    "teknisi": { "id": 4, "nama": "Andi" },
    "tanggal_kalibrasi": "2026-07-14T09:00:00Z",
    "status": "menunggu_approval",
    "hasil": {
      "rata_rata": 50.02,
      "error": 0.02,
      "ketidakpastian_gabungan": 0.0031,
      "faktor_cakupan_k": 2.0,
      "ketidakpastian_diperluas": 0.0062,
      "keputusan": "PASS"
    },
    "catatan_revisi": null,
    "certificate_id": null
  }
}
```

> **`penerbitan_ditahan` (aditif, 18 Nov 2026)** ada di tiap sesi (daftar, detail, respons simpan):
> `{ "ditahan": bool, "alasan": string|null, "rujukan_tm": string|null }`. `ditahan: true` = `approve`
> akan dijawab `422 profil_ditahan` (lihat `approve`). Mengisi, pratinjau, dan hitung tidak terpengaruh.
> Sesi yang sertifikatnya sudah `terbit` selalu `ditahan: false`. Klien lama mengabaikan kuncinya.

> **`status` wajib salah satu dari: `draft` / `menunggu_approval` / `disetujui` / `perlu_revisi`.**
> **`keputusan`: `PASS` atau `FAIL`** (huruf besar). Ingat: **FAIL tetap boleh terbit sertifikat**, statusnya aja beda — jangan diblokir di backend.
> Perhitungan GUM (Type A + Type B → gabungan → `U = k × u_c`) dan keputusan ILAC-G8 **dihitung di backend**, mobile cuma nampilin. Mobile nggak ngitung apa pun.

> ## ✅ 25 Jul — objek embed digemukin (permintaan-endpoint.md §5c–5e)
>
> Layar pencocokan sertifikat dulu kepaksa nembak tiga endpoint tambahan cuma
> buat ngisi kepala dokumen. Sekarang ikut di `GET /api/calibrations/{id}`:
>
> ```json
> "teknisi": {
>   "id": 4, "nama": "Dwi Rahayu",
>   "employee_id": "SDK-2001",     // buat login
>   "kode_teknisi": "DR",          // <- INI yang dicetak di kolom "Technician ID"
>   "department": "Kalibrasi"
> },
> "reviewer": { "id": 1, "nama": "Alex Misramto", "kode_teknisi": "AM" },
> "standar_acuan": {
>   "id": 10, "nama": "pH Buffer Solution 7", "no_sertifikat": "HC46341939",
>   "merk": "Supelco", "model": "Merck",
>   "merk_type": "Supelco/Merck",   // kolom "Merk/Type" digabung backend
>   "serial_number": "HC46341939",
>   "tertelusur_ke": "Merck KGaA"
> },
> "sertifikat": {
>   "id": 9, "nomor": "012-CAL-524", "status": "terbit", "pdf_url": "...",
>   "diterbitkan_pada": "2024-05-30",
>   "berlaku_sampai": "2025-05-29",
>   "qr_token": "DEMOQR123",
>   "qr_payload": "https://.../verify/DEMOQR123"
> }
> ```
>
> - ⚠️ **Kolom "Technician ID" di lembar kerja & sertifikat isinya `kode_teknisi`
>   (`DR`), BUKAN `employee_id` (`SDK-2001`).** Contoh di `permintaan-endpoint.md`
>   §5c nulis `"employee_id": "DR"` — itu ketuker. Kalau `kode_teknisi` belum
>   diisi, backend jatuh ke inisial nama; lebih baik inisial daripada kolom kosong
>   di dokumen resmi.
> - **`reviewer` = "Checked by"** — admin yang approve/reject sesi. `null` selama
>   sesinya belum diperiksa.
> - **`merk_type` digabung di backend** (`merk` + `model`, dipisah `/`, yang kosong
>   dilewat) supaya dua klien nggak bikin dua gaya penulisan buat satu kolom di
>   dokumen resmi. Bagian mentahnya tetap ikut kalau mau dirender sendiri.
> - **`standar_acuan` bentuknya SAMA di level sesi dan di tiap `titik[]`** — satu
>   parser cukup.
> - **`qr_payload` udah URL siap di-render** jadi QR; jangan nyusun URL sendiri
>   dari `qr_token`, biar domainnya nggak bisa salah.
> - **Penanda tangan sertifikat BELUM ada** — masih nunggu keputusan apakah
>   "Manajer Teknis" itu role keempat atau atribut di user.
>
> ### 🔄 PERUBAHAN 26 Jul: semua field tanggal jadi TANGGAL POLOS
>
> **Yang berubah:** field bertipe tanggal sekarang keluar sebagai `"2024-05-30"`,
> **bukan lagi** `"2024-05-29T17:00:00Z"`.
>
> **Kenapa:** kolomnya cast `date` (nggak ada jamnya) dan `APP_TIMEZONE`-nya
> `Asia/Jakarta` — begitu diserialisasi ke UTC dia mundur 7 jam, ke jam 17:00
> **hari sebelumnya**. Jadi `diterbitkan_pada: "2024-05-29T17:00:00Z"` itu
> sebenernya **tanggal 30 Mei**. Konsumen yang ngambil 10 karakter pertama dapat
> tanggal salah sehari, dan nilainya nggak bisa dipakai balik jadi penyaring
> tanggal. Di sertifikat, tanggal terbit yang salah sehari itu cacat dokumen
> terkendali.
>
> **Field yang kena:**
>
> | Endpoint | Field |
> |---|---|
> | `GET /calibrations`, `/{id}` | `tanggal_kalibrasi`, `tanggal_terima` |
> | `GET /certificates/{id}` & embed `sertifikat` | `diterbitkan_pada`, `berlaku_sampai` |
> | `GET /equipments` | `tanggal_kalibrasi_terakhir`, `tanggal_jatuh_tempo` |
> | `GET /standards` | `berlaku_sampai` |
> | `GET /organization` | `akreditasi_mulai`, `akreditasi_berakhir` |
> | `GET /calibration-methods` | `berlaku_mulai` |
> | `GET /verify/{qr_token}` | `diterbitkan_pada`, `berlaku_sampai`, `tanggal_kalibrasi` |
> | `GET /laporan/kalibrasi` | `tanggal_kalibrasi` |
>
> **Yang TIDAK berubah:** `created_at`/`dibuat_pada`/`dibaca_pada` — itu `datetime`
> asli, jamnya beneran berarti, jadi tetap ISO `2026-07-26T09:10:00Z`.
>
> **Dampak buat mobile:** kecil. `DateTime.parse("2024-05-30")` di Dart tetap
> jalan, dan sekarang hasilnya **bener** tanpa perlu konversi zona waktu. Kode
> yang motong 10 karakter pertama juga jadi bener sendiri. Yang perlu diperiksa
> cuma kode yang menganggap string-nya **pasti** ada `T`/`Z`-nya (mis. regex ISO
> ketat, atau `substring(11)` buat ngambil jam).
>
> Dijaga `tests/Feature/FormatTanggalApiTest.php` biar nggak balik ke ISO.

### Riwayat
`GET /api/calibrations?mine=true` — teknisi cuma lihat kalibrasi miliknya sendiri; **admin lihat semua**. Filter ini penting, jangan sampai teknisi bisa lihat punya orang lain.

### `POST` · `DELETE /api/calibrations/{id}/sembunyikan` — sembunyikan dari Riwayat akun sendiri (8 Okt 2026)

Preferensi tampilan **per akun**. Sesi, pembacaan, sertifikat, dan jejak audit **tidak berubah sama
sekali**, dan akun lain (mis. admin) tetap melihat sesinya tanpa tanda.

- `POST` = sembunyikan → `200 {"data":{"id":88,"tersembunyi":true}}`
- `DELETE` = tampilkan lagi → `200 {"data":{"id":88,"tersembunyi":false}}`
- **Idempoten.** POST dua kali / DELETE dua kali tetap `200`, tanpa baris kembar.
- **Siapa boleh** = siapa yang melihat sesi itu di `GET /api/calibrations`: admin, teknisi, viewer
  seorganisasi; **teknisi cuma sesinya sendiri**. Sesi teknisi lain / lab lain → `404`.
  Super admin → boleh, sama dengan admin (sejak 15 Okt 2026, K-49-14; sebelumnya `403`).
- Throttle `riwayat-sembunyikan`: 60/menit per akun → `429`.

`GET /api/calibrations` sekarang membawa `"tersembunyi": true|false` di **tiap item**, dihitung untuk
**akun yang login**. Daftarnya **tidak disaring** — HP yang memilih menampilkan atau tidak (mis. sakelar
"Tampilkan yang disembunyikan"). Paginasi tetap 15 per halaman termasuk yang tersembunyi.

> Di endpoint lain (`GET /calibrations/{id}`, respons simpan/approve/tolak) kuncinya ikut ada tapi
> **selalu `false`** — tandanya cuma dibaca di daftar. Jangan memakai nilai dari detail untuk
> menimpa tanda di daftar.

---

## 5. Approval & Sertifikat (dibutuhin Minggu 8)

### `POST /api/calibrations/{id}/approve` — **admin & super admin**, teknisi/viewer → `403`.
Response: sesi dengan `status: "disetujui"`. Generate sertifikat jalan di **queue** (async), jadi `certificate_id` boleh masih `null` sesaat.
**Pengesahan dicabut (15 Okt 2026, K-50-07):** approve menerbitkan LANGSUNG — tidak ada status
`menunggu_pengesahan` baru, rute `sahkan` / `kembalikan-dari-pengesahan` / `tarik-pengajuan` /
`GET /pengesahan/antrean` tidak ada lagi (`404`), dan `penandatangan_user_id` / `catatan_pengajuan`
di body tidak dipakai lagi.

**No. Sertifikat WAJIB diketik saat Setujui (15 Okt 2026, K-50-04/13).** Body:

```json
{ "nomor_sertifikat": "KAL/2026/0123", "berlaku_sampai": "2029-02-28", "abaikan_peringatan": false }
```

Aturan `nomor_sertifikat`: wajib · maks 100 karakter · hanya huruf, angka, `.` `_` `/` `-` (tanpa
spasi) · TIDAK boleh berakhiran `-R<angka>` · unik per organisasi di semua status. Semua `422`,
status sesi tidak berubah, bentuk sama dengan galat Order Number
(`message`, `kode`, `errors.nomor_sertifikat[]`):

| `kode` | Arti |
|---|---|
| `nomor_sertifikat_wajib` | kosong / spasi |
| `nomor_sertifikat_tidak_valid` | karakter tidak aman, terlalu panjang, atau berakhiran `-R<n>` |
| `nomor_sertifikat_dipakai` | sudah dipakai; tambahan `sertifikat: { id, nomor, status, nomor_sesi }` menyebut pemiliknya |

Order Number tetap wajib (`nomor_order_wajib`) dan diisi bersamaan (K-50-13): dialog Setujui =
No. Sertifikat + Order Number. Pengecualian: sesi yang sertifikatnya DITARIK (lihat `POST
/certificates/{id}/tarik`) terbit ulang otomatis sebagai `<nomor>-R<n>` — `nomor_sertifikat` tidak
diminta (diabaikan kalau dikirim). Penomoran otomatis `CAL/yyyy/mm/nnnn` tinggal untuk data lama
& seeder.

Super admin boleh sejak 15 Okt 2026 (K-49-14), di organisasinya sendiri; sesi lab lain → `404`.

**Penerbitan ditahan per jenis alat (18 Nov 2026, menunggu Technical Manager).** Sertifikat yang salah
di lab terakreditasi lebih berbahaya daripada yang tertunda, jadi tujuh jenis alat TIDAK bisa
disetujui sampai TM menjawab: **Timbangan varian kg (TM-1), Proving Ring (TM-4), Tekanan x3 —
`pressure_gauge`/`vacuum_gauge`/`differential_pressure` (TM-3), Picnometer (TM-7), Bath (TM-8)**.
`approve` dijawab `422` dan **status sesi tidak berubah**, nomor yang diketik belum terpakai, tidak ada
job penerbitan:

```json
{
  "message": "Penerbitan sertifikat jenis alat ini ditahan menunggu keputusan Technical Manager: Proving Ring: U95 tercetak 2,3 kgf (pita 0 sampai 500 kgf lampiran LK-285-IDN), sedangkan master 22,4 kgf (pita 10 sampai 88 kN), sekitar 10 kali lebih besar daripada sertifikat yang sudah pernah terbit. Pita CMC mana yang benar (G14) belum diputuskan. Lembar tetap bisa diisi dan dihitung.",
  "kode": "profil_ditahan",
  "profil": "proving_ring",
  "varian": null,
  "rujukan_tm": "TM-4",
  "alasan": "Proving Ring: U95 tercetak 2,3 kgf (…) belum diputuskan",
  "penahan": [ { "penyimpangan": "profil_ditahan", "pesan": "Ditahan menunggu keputusan Technical Manager (TM-4): …" } ]
}
```

- **Yang ditahan CUMA penerbitan.** Mengisi lembar, `POST /calibrations/preview`, simpan (`POST`/`PUT`),
  dan `GET …/perhitungan` tetap jalan dan angkanya tidak berubah. `GET …/validasi` memuat penahanannya
  sebagai temuan `error` berkode `menunggu_keputusan_tm` (`konteks.penyimpangan: "profil_ditahan"`).
- **Diperiksa PALING AWAL** (sesudah cek status `menunggu_approval`), jadi urutan `422`-nya: status →
  `profil_ditahan` → hasil pindai belum dikonfirmasi → `pemisahan_wewenang` → … Tidak ada
  `abaikan_peringatan`, nomor, atau peran (termasuk super admin) yang menembusnya. Tombol Setujui
  panel `/admin` menahan hal yang sama (notifikasi, bukan `422`).
- **Timbangan: hanya varian `kg`.** `gram` dan `substitusi` tidak ditahan. Varian dibaca dari
  `spesifikasi_alat.varian_master`; kalau belum dipilih, dari bawaan (kapasitas di atas 200 kg →
  `substitusi`, satuan `g` → `gram`, selain itu `kg`).
- **Tekanan** sudah ditahan lebih dulu lewat log metode dan **bersyarat**: hanya sesi yang hasil
  hitungnya memicu cacat master P-1/P-2/P-11 (kalibrator SPMK tidak). Jadi untuk Tekanan penahanan baru
  terbaca SETELAH sesi tersimpan (hasil hitung ada); `penahan[].penyimpangan` berisi `T-1`/`T-2`/`T-11`
  dan `rujukan_tm` berisi nomor pertanyaan (`P-2`, …).
- Cabangkan pada `kode`, bukan teks `message`. `alasan` dan `rujukan_tm` aman ditampilkan apa adanya.
- Sesi yang SUDAH `disetujui` sebelum penahanan tidak diubah statusnya. Sertifikatnya yang sudah
  `terbit` tidak disentuh; yang belum sempat terbit (`menunggu_generate`) ditandai `gagal` oleh job
  (nomor tetap, alasan di notifikasi admin & jejak audit) dan tombol "Terbitkan ulang" kembali
  berfungsi begitu penahanan dilepas. Lihat `docs/tahan-penerbitan-profil.md`.
- Tiap penolakan tercatat di `audit_logs` (`action: "penerbitan_ditahan"`, pelaku, pintu, alasan).
- Field aditif `penerbitan_ditahan` di respons sesi dan di `GET /categories/{kode}` memberi tahu klien
  lebih dulu; lihat `docs/perintah-frontend-tahan-profil.md`.

**Order Number wajib (15 Okt 2026, K-49-14).** Sesi yang `nomor_order`-nya kosong
(atau cuma spasi) dijawab `422` dan **statusnya tidak berubah**:

```json
{
  "message": "Order Number belum diisi. Master Data (atau super admin) wajib mengisinya di Data administrasi sebelum sesi disetujui — nomor itu tercetak di sertifikat.",
  "kode": "nomor_order_wajib",
  "errors": { "nomor_order": ["…pesan yang sama…"] }
}
```

- Diisi lewat `PATCH /api/calibrations/{id}/admin` `{ "nomor_order": "…" }` (admin & super
  admin), atau ikut di body `POST`/`PUT` sesi kalau pengirimnya admin/super admin.
  Kiriman **teknisi** untuk `nomor_order` tetap dibuang diam-diam (tidak `422`).
- Diperiksa **sesudah** pemisahan wewenang dan **sebelum** validasi `berlaku_sampai` &
  hitung ulang. Jadi urutan `422`-nya: status → `profil_ditahan` → hasil pindai belum dikonfirmasi →
  `pemisahan_wewenang` → `nomor_order_wajib` → `nomor_sertifikat_*` → galat validasi body →
  temuan validator.
- Tombol Setujui panel `/admin` menahan hal yang sama (notifikasi, bukan `422`).
- Bacanya dari `kode`, bukan dari teks `message`.

**Pemisahan wewenang (2 Okt 2026, keputusan K-30-03: blokir tanpa pengecualian).**
Yang MENGISI lembar (`teknisi_id`) atau yang mengonfirmasi hasil pindainya dijawab `422`.
(Revisi 15 Okt 2026, K-50-02: admin yang MENGOREKSI pembacaan **boleh** menyetujuinya — cabang
`penyetuju_mengoreksi_pembacaan` dicabut; koreksinya dijaga jejak lama → baru, lihat
`GET /calibrations/{id}/bandingkan`.)

```json
{
  "message": "Kamu yang mengisi lembar kerja ini, jadi tidak bisa menyetujuinya sendiri. Minta Master Data atau super admin lain yang menyetujuinya.",
  "kode": "pemisahan_wewenang",
  "wewenang": { "bersih": false, "memblokir": true, "temuan": [{ "kode": "penyetuju_sama_dengan_teknisi", "pesan": "…" }] }
}
```

`message` spesifik per penyebab (10 Nov 2026): `penyetuju_sama_dengan_teknisi` → "Kamu yang mengisi
lembar kerja ini…", `penyetuju_mengonfirmasi_pindai` → "Kamu yang mengonfirmasi hasil pindai sesi
ini…", keduanya sekaligus → satu kalimat gabungan; semuanya diakhiri tindakan "Minta Master Data atau
super admin lain yang menyetujuinya." Hanya kalimatnya yang berubah — `kode` `pemisahan_wewenang` dan
status `422` tetap, jadi cabangkan pada `kode`, bukan teks.

`abaikan_peringatan` **tidak** menembusnya. Tampilkan `wewenang.temuan[].pesan`, jangan
tawarkan "lanjutkan". Aturan yang sama berlaku di tombol Setujui panel `/admin`.

Selain `nomor_sertifikat` (wajib), body opsional:

```json
{ "nomor_sertifikat": "KAL/2026/0123", "berlaku_sampai": "2029-02-28", "abaikan_peringatan": false }
```

**`berlaku_sampai` — masa berlaku sertifikat, ditentukan admin (baru 26 Jul).**
Interval kalibrasi itu keputusan teknis: beda per jenis alat, seberapa sering
dipakai, dan permintaan pelanggan. Jadi angkanya milik admin, bukan dipaku di kode.

Tiga lapis, dari yang paling spesifik:

1. `berlaku_sampai` dikirim → dipakai apa adanya
2. nggak dikirim → **default organisasi**, `settings.masa_berlaku_sertifikat_bulan`
   (bisa disetel di panel: Pengaturan Organisasi → Penerbitan sertifikat)
3. organisasi belum nyetel → **12 bulan**

- **Dihitung dari `tanggal_kalibrasi`, bukan tanggal terbit.** Sertifikat bisa
  terbit beberapa hari sesudah alat dikerjain (contoh Tirta Contoh: kalibrasi
  26 Mei, terbit 30 Mei). Kalau dihitung dari tanggal terbit, masa berlakunya
  diam-diam kepanjangan dan alat lewat jatuh tempo tanpa ada yang sadar.
- Harus **sesudah** `tanggal_kalibrasi` → kalau nggak, `422`.
- Maksimal **10 tahun** dari sekarang → nahan salah ketik tahun (2035 → 2350).
- Kalau validasinya gagal, **sesinya nggak keburu disetujui** — statusnya tetap
  `menunggu_approval`.
- **Sesudah sertifikat terbit, masa berlakunya nggak bisa diubah lagi.** Aturan
  yang sama kayak `PATCH /calibrations/{id}/admin`: sertifikat yang udah terbit
  itu dokumen terkendali. Kalau salah, jalannya lewat revisi (§38) atau tarik sertifikat →
  koreksi → setujui ulang (`<nomor>-R<n>`), biar ada jejaknya.

**Buat UI:** taruh date-picker `berlaku_sampai` di dialog "Setujui", **prefilled**
pakai default organisasi (`tanggal_kalibrasi` + N bulan) supaya admin nggak perlu
ngetik tiap kali — ngetik tanggal manual berulang itu justru sumber salah ketik di
kolom yang nentuin kapan alat harus dikalibrasi lagi.

**`503` — sesi disetujui, penerbitan gagal dimulai (baru 25 Sep 2026).** Kalau
antrean menolak job penerbitan (tabel `jobs` tidak bisa ditulisi), sesinya TETAP
`disetujui` dan respons membawa `message` + `data` sesi seperti biasa, tapi
statusnya `503`. Server meninggalkan baris sertifikat `status: "gagal"` dengan
**`nomor: null`** — nomornya baru dialokasikan waktu diterbitkan ulang, jadi
dokumen yang tidak pernah terbit tidak menghabiskan nomor. Mobile cukup
menampilkan `message` dan tombol retry biasa di sertifikatnya. Dulu keadaan ini
dijawab `500` dan sesinya tertinggal tanpa sertifikat maupun tombol retry.

**`422 sertifikat_lebih_satu_halaman` — sertifikat terbukti tidak muat satu halaman (17 Nov 2026,
PK-6).** **⚠️ BAWAAN MATI (opt-in) — gerbangnya ada dan teruji, tetapi belum menyala di produksi
sampai satu `approve` diukur di sana (lihat butir "Menyalakan" di bawah). Selama mati, `approve`
berperilaku persis seperti sebelum PK-6 dan `422` ini TIDAK muncul.** Sertifikat selalu satu halaman
(`Page : 1 of 1` ditulis mati); lembar yang meluap tidak pernah diterbitkan. Dulu hal itu baru ketahuan
SESUDAH sesi disetujui: nomor sertifikat yang diketik sudah terpakai dan PDF-nya `gagal` sampai isinya
dipangkas (itu tetap yang terjadi selama gerbang mati). Bila gerbang NYALA, `approve` merender
sertifikat sementara (tidak disimpan) dengan renderer yang sama dengan penerbitan dan menolak lebih awal:

```json
{
  "message": "Sertifikat sesi ini tidak muat satu halaman (jadi 2 halaman walau sudah dipadatkan sepenuhnya), sehingga sesi TIDAK disetujui dan nomor sertifikat belum terpakai. Kurangi isi yang memanjang tanpa menambah baris — nama atau alamat pelanggan, nama lokasi, merk/model/nomor seri, jumlah titik ukur — lalu setujui lagi.",
  "kode": "sertifikat_lebih_satu_halaman",
  "halaman": 2
}
```

- Status sesi **tidak berubah**, tidak ada baris sertifikat, nomor yang diketik **belum terpakai**
  (boleh dipakai lagi sesudah isinya dipangkas), tidak ada job penerbitan.
- Diperiksa PALING AKHIR (render itu yang termahal): sesudah `pemisahan_wewenang` →
  `nomor_order_wajib` → `nomor_sertifikat_*` → galat validasi body → temuan validator → baru ini.
  Tombol Setujui panel `/admin` memakai gerbang yang sama (notifikasi, bukan `422`).
- `halaman` = jumlah halaman hasil render mode terpadat. Cabangkan pada `kode`, bukan teks `message`.
  Tidak ada `abaikan_peringatan` yang menembusnya: PDF dua halaman bertulis "1 of 1" itu dokumen yang
  menyatakan hal yang tidak benar.
- Yang dipangkas ada di data sesi (alamat/nama yang panjang, lokasi onsite, jumlah titik). Teks
  pesannya tidak menyebut kolom tertentu karena penyebabnya bisa lebih dari satu.
- Gagal terbuka: bila render gerbangnya sendiri gagal (bukan "tidak muat"), `approve` jalan seperti
  dulu dan jalur penerbitan yang memutuskan.
- Ongkos: SATU render dompdf tambahan di dalam request `approve` (sesi yang muat membayar satu render
  mode terpadat; yang tidak muat membayar seluruh tangga). Lokal: median 2 s, maks 2,5 s; sesi tak-muat
  sampai 17 s. Di produksi (0,1 CPU, 512 MB dibagi dengan worker) **belum terukur**, dan klien mobile
  menunggu `approve` 60 detik — itu alasan gerbangnya bawaan MATI.
- **Menyalakan (pemilik, lewat env Render):** setel `SERTIFIKAT_PRA_APPROVE_SATU_HALAMAN=true`
  (config `sertifikat.pra_approve_satu_halaman`; hanya `true`/`1`/`on`/`yes` yang menyalakan, nilai
  lain tetap mati). Kunci ini SENGAJA belum ada di `render.yaml`/`.env.example`; bila sinkron blueprint
  ternyata menghapus env dashboard, daftarkan di kedua berkas itu. **SARAN: ukur DUA `approve` di
  produksi lebih dulu**: satu sesi yang muat (mis. Autoklaf/Viscometer) DAN satu sesi yang TIDAK muat
  (kasus terburuk: seluruh tangga render, lokal sampai ±17 s). Nyalakan hanya bila keduanya jauh di
  bawah 60 detik dengan margin. Timeout PHP (`set_time_limit` 120 s) itu fatal dan tidak ditolong
  fail-open, jadi bila sesi tak-muat mendekati batas, jangan dinyalakan. Matikan lagi dengan
  menghapus/mengosongkan env itu. Tulis nilai persis `true` (tanpa spasi).
- Mobile tidak perlu perubahan: `422` dengan `message` sudah ditampilkan seperti galat `approve` lain.

### `POST /api/calibrations/{id}/reject` — **DICABUT (15 Okt 2026, K-50-01)**

Rute, izin `kalibrasi.tolak`, tombol Tolak panel, dan notifikasi `sesi_perlu_revisi` sudah tidak
ada (`404`). Master Data/super admin tidak mengembalikan lembar ke teknisi lagi: dia
**mengoreksinya sendiri** lewat `PUT` lalu menyetujui. Sesi lama yang sudah `perlu_revisi` di data
produksi tetap bisa dikirim ulang teknisi (`PUT /calibrations/{id}` seperti biasa), dan
`catatan_revisi` / `revisi_field` lama tetap terbaca. Jangan tampilkan tombol Tolak.

### Edit Admin — `PUT /api/calibrations/{id}` (dan `PUT /api/calibrations/autoclave/{id}`) pada `menunggu_approval`

Admin & super admin mengirim body penuh yang sama dengan teknisi (semua field). Kalau ANGKA
pembacaan berubah, **`alasan_koreksi` wajib** (10–500 karakter; satu alasan boleh untuk beberapa
sel sekaligus), kalau tidak `422` galat validasi `alasan_koreksi`. Hasil: nilai lama dan baru
tercatat di `audit_logs` (pelaku, waktu, alasan), dan **isian asli teknisi tetap utuh** di kolom
`input_asli` (dibekukan sekali saat kirim pertama, tidak pernah ditimpa; sesi lama dibekukan tepat
sebelum koreksi pertama). Sesi `disetujui` tetap terkunci (jalannya: revisi atau tarik sertifikat).

### `GET /api/calibrations/{id}/bandingkan` — **admin & super admin** (15 Okt 2026)

Asli teknisi lawan keadaan sekarang, per sel; teknisi/viewer → `403`, lab lain → `404`.

> **✅ 18 Nov 2026 — angka dibandingkan sebagai angka (perbaikan, bentuk respons tidak berubah).** Dulu sel dengan nilai
> sama tapi beda bentuk (`6` lawan `6.0`, atau `"6.00000000"` dari kolom DECIMAL) ikut ditandai `berubah: true`
> (di TiDB 8 dari 9 sel), sehingga koreksi sungguhan tenggelam dan `jumlah_berubah` menyesatkan. Sekarang angka
> dibandingkan sebagai angka tanpa toleransi (selisih sekecil apa pun tetap berubah); teks/boolean/null tetap
> dibandingkan ketat.

```json
{
  "data": {
    "sesi_id": 88, "status": "menunggu_approval",
    "asli_dibekukan_pada": "2026-10-15T09:00:00+00:00",
    "ada_asli": true, "jenis": "pembacaan", "total_sel": 3, "jumlah_berubah": 1,
    "sel": [
      { "kunci": "titik_1.-.sesudah_adjustment.sensor_-.pembacaan_1", "asli": 50.02, "sekarang": 50.05,
        "berubah": true, "diubah_oleh": { "id": 3, "nama": "Admin Pemeriksa" },
        "diubah_pada": "2026-10-15T10:00:00+00:00",
        "alasan": "Koreksi pembacaan oleh Master Data: Digit kedua salah salin dari logger." },
      { "kunci": "titik_1.-.sesudah_adjustment.sensor_-.pembacaan_2", "asli": 50.01, "sekarang": 50.01, "berubah": false }
    ]
  }
}
```

`jenis`: `pembacaan` (kunci `titik_<titik_ke>.<peran_sensor>.<tahap>.sensor_<n>.pembacaan_<n>`) atau
`autoclave` (kunci = jalur titik di `lembar`, mis. `lembar.suhu.disk.0.0`). `ada_asli: false` =
sesi lama yang belum pernah dikoreksi: semua `berubah: false`.

### `POST /api/certificates/{id}/tarik` — **admin & super admin** (15 Okt 2026, K-50-03)

Tarik sertifikat `terbit` kembali ke lembar kerja untuk dikoreksi. Body:

```json
{ "alasan": "Angka disk 1 salah salin dari logger.", "password": "sandi akun yang menarik" }
```

`alasan` wajib 10–2000 karakter; `password` = sandi akun pelaku (konfirmasi). `422`:
galat validasi, `kode: "konfirmasi_sandi_salah"`, atau `errors.sertifikat` (bukan `terbit`, sudah
ditarik/dibatalkan, sudah punya revisi, sesi bukan `disetujui`). Teknisi `403`, lab lain `404`.
Throttle `sertifikat-ubah` (20/menit).

Efek (satu transaksi): sertifikat `status: "ditarik"` (+ `ditarik_pada`, `ditarik_oleh`,
`alasan_ditarik`; baris & PDF tetap ada, nomor tidak dipakai ulang), sesi kembali
`menunggu_approval`, input mentah TIDAK disentuh. Lalu koreksi lewat `PUT` dan `POST
/calibrations/{id}/approve` **tanpa** `nomor_sertifikat` → terbit `<nomor>-R1` (`revision_of` =
yang ditarik; tarik lagi → `-R2`). QR lama menampilkan "Sertifikat ini ditarik" + penggantinya;
`GET /api/verify/{token}` → `status_dokumen: "ditarik"`, `digantikan_oleh`; unduh publik `410`.
`status_dokumen` di resource sertifikat: `berlaku | digantikan | dibatalkan | ditarik | belum_terbit`.
`digantikan_oleh` (verifikasi publik & resource lab) hanya menunjuk revisi yang berlaku (`terbit`);
revisi yang `dibatalkan` TIDAK ditunjuk (`null`) tetapi pendahulunya tetap `digantikan` (K38-2).
Halaman web `/verify/{token}` untuk kasus itu menampilkan bilah "sudah direvisi, revisinya
dibatalkan" tanpa tautan "yang berlaku".

### `GET /api/calibrations/{id}/riwayat-persetujuan` — **admin & super admin saja** (6 Okt 2026)

Kolom `catatan_revisi` sesi cuma menyimpan alasan TERAKHIR. Endpoint ini membaca jejak audit sesi dan
memulangkan seluruh riwayat — tiap penolakan dengan alasannya masing-masing, pengajuan ulang, persetujuan.
Teknisi & viewer → `403` (keputusan pemilik proyek); sesi lab lain → `404`.

```json
{
  "data": [
    { "jenis": "ditolak", "status": "perlu_revisi", "status_sebelumnya": "menunggu_approval",
      "waktu": "2026-10-06T08:12:00+00:00", "oleh": { "id": 3, "nama": "Admin Pemeriksa" },
      "alasan": "Titik 3 meleset", "kolom": ["alat_merk", "sel:sesudah_adjustment:7:pembacaan:1"] },
    { "jenis": "diajukan_ulang", "status": "menunggu_approval", "status_sebelumnya": "perlu_revisi",
      "waktu": "2026-10-06T09:01:00+00:00", "oleh": { "id": 7, "nama": "Teknisi Lapangan" } }
  ]
}
```

- Urut waktu, terlama dulu. `jenis`: `diajukan`, `diajukan_ulang`, `ditolak`, `menunggu_pengesahan`, `disetujui`, `kembali_ke_draft`.
- `alasan` & `kolom` hanya ada di `ditolak`. `kolom` = kode kolom / kode sel yang ditandai (`revisi_field`), selalu daftar.
- `oleh` `null` = perubahan oleh sistem (queue/command). Hanya nama — tanpa email.

### `GET /api/certificates/{id}`
```json
{
  "data": {
    "id": 21,
    "nomor": "CAL/2026/07/0001",
    "calibration_id": 88,
    "status": "terbit",
    "pdf_url": "https://.../certificates/CAL-2026-07-0001.pdf",
    "qr_token": "a1b2c3d4e5",
    "revision_of": null,
    "diterbitkan_pada": "2026-07-14T10:15:00Z"
  }
}
```
> **`status`: `menunggu_generate` / `terbit` / `gagal`.** Kalau `gagal`, mobile nampilin tombol retry — jadi tolong sediain `POST /api/certificates/{id}/retry`.
> Retry yang antreannya menolak job dijawab **`503`** dengan `message` (baru 25 Sep 2026); barisnya tetap `gagal`, jadi tombol retry tetap ada. Sertifikat `gagal` bisa ber-`nomor: null` — lihat `approve` di atas.
> `pdf_url` idealnya URL yang bisa langsung diunduh mobile (signed URL / route yang nerima Bearer token).

### `GET /api/verify/{qr_token}` — **tanpa auth** (dipakai orang luar yang scan QR).

> ✅ **Live sejak 14 Jul — dan ADA DUA VERSINYA, ini penting buat nentuin isi QR-nya.**
>
> **1. `GET /verify/{qr_token}` (halaman web, bukan `/api`).** Ini yang harus ditaruh di QR sertifikat. Alasannya: yang scan itu orang luar (auditor, pelanggan) pakai **kamera HP biasa** — yang kebuka **browser**, bukan app kita. Kalau QR-nya diisi URL `/api/...`, yang muncul di layar mereka JSON mentah. Halaman webnya nampilin nomor sertifikat, alat, nomor seri, tanggal, dan hasil PASS/FAIL dengan rapi (kartu ringkasnya TANPA nama pelanggan — lihat catatan 11 Nov 2026 di bawah) + kop lab & nomor akreditasi. QR ngawur → halaman "Sertifikat tidak ditemukan" (404), bukan error mentah.
>
> **2. `GET /api/verify/{qr_token}` (JSON).** Ini buat kalau **mobile** mau nampilin hasil scan di dalam app (misal teknisi scan sertifikat lama pakai fitur scan di app):
> ```json
> { "data": {
>     "nomor": "CAL/2026/07/0001", "status": "terbit", "keputusan": "PASS",
>     "diterbitkan_pada": "2026-06-15T00:00:00Z", "berlaku_sampai": "2027-06-14T00:00:00Z",
>     "kadaluarsa": false,
>     "alat": { "nama_alat": "Jangka Sorong Mitutoyo", "serial_number": "MT-500-196-30" },
>     "tanggal_kalibrasi": "2026-06-14T00:00:00Z",
>     "diterbitkan_oleh": { "nama": "PT Sistem Dirgantara Inovasi Teknologi (PT Sidik)", "no_akreditasi": "LK-285-IDN" }
> } }
> ```
> QR nggak ketemu → `404 { "message": "Sertifikat dengan kode QR ini tidak terdaftar." }`
>
> **11 Nov 2026 — `alat.pemilik` DIHAPUS dari JSON (breaking, disengaja).** Nama pelanggan adalah data
> rahasia klien (ISO/IEC 17025 klausul 4.2) dan endpoint ini publik tanpa auth. JSON publik tidak pernah
> memuat nama pelanggan, alamat, atau nomor order; `alat` sekarang persis `{ nama_alat, serial_number }`
> (`serial_number` dipertahankan supaya pemindai bisa mencocokkannya dengan label alat). Halaman web:
> kartu ringkas dan kartu lama (tanpa snapshot) tidak lagi menampilkan "Pemilik alat" — juga tidak yang
> disamarkan. Konsumen dicek: aplikasi mobile lab dan pelanggan tidak memanggil `/api/verify` (hanya
> membangun URL `/verify/{token}` untuk QR). Yang TIDAK berubah: "Tampilkan lembar lengkap" dan unduhan
> PDF/Excel di halaman web tetap salinan sah sertifikat yang memuat identitas pelanggan (spesifikasi
> poin 13) — keputusan produk tersendiri. Dijaga `VerifikasiPublikMinimalTest`.
>
> **19 Nov 2026 (QA ronde 2, R2-12) — verifikasi publik TIDAK PERNAH patah untuk sertifikat terbit.** `DELETE /equipments/{id}` adalah
> hapus lunak dan tidak menolak alat yang sudah bersertifikat; dulu `GET /api/verify/{token}` menjawab `500` begitu alatnya dihapus.
> Sekarang sesi, alat, dan pelanggan dibaca walau terhapus: jawabannya `200` dan isinya SAMA dengan sebelum alat dihapus (halaman web
> `/verify/{token}` dan unduhan lewat QR juga). Menolak hapus alat bersertifikat = keputusan produk tersendiri, belum diambil.
>
> Dua-duanya **cuma nampilin sertifikat yang statusnya `terbit`** — yang masih `menunggu_generate` dianggap nggak ada. Isinya sengaja dibatesin (nggak ada data mentah pengukuran, nggak ada nama/email teknisi), karena ini halaman publik.
>
> **Sertifikat contoh buat nyoba**: token `DEMOQR123` → `http://10.0.2.2:8000/verify/DEMOQR123` (udah ada di seeder).

---

## 6. Notifikasi (dibutuhin Minggu 9)

### `GET /api/notifications`

> ## ⛔ KOREKSI 25 Juli 2026 — tiga nama field di versi lama SALAH
>
> Bentuk yang dulu ditulis di sini nggak pernah cocok sama yang backend kirim.
> Yang salah: `tipe` → sebenarnya **`kategori`**, `pesan` → **`isi`**,
> `created_at` → **`dibuat_pada`**. Kalau parser dibikin ngikutin versi lama,
> judul & isi notifikasinya **kosong di layar** tanpa error apa pun.
>
> Bentuk di bawah dicek langsung ke `app/Http/Resources/NotificationResource.php`.

```json
{
  "data": [
    {
      "id": "9f1c...-uuid",
      "kategori": "sesi_menunggu_approval",
      "judul": "Sesi KAL/2026/07/0012 menunggu persetujuan",
      "isi": "pH Meter Mettler Toledo · teknisi Dwi Rahayu",
      "ikon": "heroicon-o-inbox-arrow-down",
      "warna": "info",
      "tautan": { "tipe": "calibration", "id": 12 },
      "dibaca": false,
      "dibaca_pada": null,
      "dibuat_pada": "2026-07-14T08:00:00Z"
    }
  ]
}
```

Catatan yang bikin beda dari dugaan:

- **`id` itu UUID string**, bukan integer — barisnya `DatabaseNotification`
  bawaan Laravel. Jangan di-parse jadi `int`.
- **`kategori`**, nilai yang beneran dipakai (dari `app/Notifications/`):
  `jatuh_tempo` · `sesi_menunggu_approval` · `sesi_disetujui` ·
  `sesi_perlu_revisi` · `sertifikat_terbit` · **`akun.menunggu_persetujuan`** ·
  **`sertifikat.gagal`** · **`standar.kadaluarsa`** · `umum` (fallback).
- **`tautan`** bentuknya `{ "tipe": ..., "id": ... }` — dipakai buat langsung
  buka layar yang dimaksud waktu notifikasinya diketuk. Bisa `null`.
- **`ikon`** itu nama ikon Heroicon (dipakai lonceng panel admin). Mobile boleh
  abaikan dan pakai ikon sendiri berdasarkan `kategori`.
- `warna` isinya token Filament (`info`, `warning`, `danger`, `success`).

**Muatan push FCM (G5, K-50-13).** Notifikasi sistem diantre setelah commit; tidak
ada aksi Kirim/Setujui yang menunggu FCM. Blok `notification` berisi `title`/`body`;
`data` (semua string):

| Kunci | Isi |
|---|---|
| `kategori` | sama dengan kolom `kategori` di atas |
| `tujuan` | `tipe:id`, mis. `calibration:12`, `certificate:34`; kosong = beranda |
| `tautan_tipe`, `tautan_id` | bentuk lama, tetap dikirim |
| `notification_id` | UUID baris notifikasi database (buang toast ganda realtime vs push) |
| `android_channel_id` | `sidik_kerja` (kejadian kerja) atau `sidik_pengingat` (jatuh tempo alat/standar) |

Android: `notification.icon` = `ic_stat_sidik`, `notification.color` = `#1D4292`,
`channel_id` = nilai `android_channel_id`. Tanpa kredensial FCM, push dilewati dan
dicatat di log (tanpa exception).

### Endpoint notifikasi yang tersedia

```
GET    /api/notifications
GET    /api/notifications/unread-count
POST   /api/notifications/{id}/read        ← `/read`, BUKAN `/baca`
POST   /api/notifications/read-all
DELETE /api/notifications/{id}
```

> Dokumen lain sempat nyebut `POST /notifications/{id}/baca`. Itu nggak ada —
> yang bener `/read`.

### Tiga kejadian baru yang sekarang nyampe ke admin (live 26 Jul)

Nutup `permintaan-endpoint-fase-2.md` §2 — *"kalo ada sesuatu dan yang dibutuhkan
sama admin maka semuanya dikirim ke bagian admin."* Tiga yang tadinya nggak
dikabarin ke siapa pun:

| `kategori` | Kapan | `tautan` | Warna |
|---|---|---|---|
| ~~`akun.menunggu_persetujuan`~~ | DICABUT bareng `POST /register` | `{tipe: "users", filter: "pending", id}` | `warning` |
| `sertifikat.gagal` | PDF sertifikat gagal dibuat | `{tipe: "certificates", id}` | `danger` |
| `standar.kadaluarsa` | scheduler harian nemu standar mendekati/lewat habis | `{tipe: "standards", filter: "expired"\|"warning", standar: [...]}` | `danger`/`warning` |

Yang dikabarin: **admin `aktif` di organisasi itu**. `pending`/`nonaktif` nggak —
mereka nggak bisa login, jadi notifikasinya cuma numpuk. Teknisi & viewer juga
nggak: tiganya cuma bisa ditindak admin.

**`standar.kadaluarsa` bawa daftar rincian di `tautan.standar`**, jadi tap-nya bisa
langsung nampilin standar mana aja yang kena tanpa request tambahan:

```json
"tautan": {
  "tipe": "standards",
  "filter": "expired",
  "standar": [
    {
      "id": 5, "nama": "TH-5", "no_sertifikat": "LK-285-IDN",
      "berlaku_sampai": "2024-06-18",
      "hari_menuju_kadaluarsa": -768,
      "status_kalibrasi": "expired"
    }
  ]
}
```

- **`hari_menuju_kadaluarsa` bertanda:** negatif = udah lewat segitu hari.
- **Ambangnya sama** dengan badge `warning` di `GET /standards`:
  `organization.settings.reminder_hari_sebelum` (default 30). Sengaja satu angka —
  kalau ambang notifikasi beda dari ambang badge, admin bisa lihat badge kuning
  tanpa pernah dikabarin, atau sebaliknya.

> ### Anti-spam: isi yang sama nggak diulang tiap pagi
>
> `standar.kadaluarsa` dipicu scheduler **harian** dan ambangnya **30 hari**. Tanpa
> penjaga, admin dapat baris yang persis sama 30 kali berturut-turut — dan sesudah
> minggu pertama nggak ada yang buka loncengnya lagi.
>
> Aturannya dua:
>
> 1. **Isi sama** → dilewat selama **7 hari**, terus diingetin lagi.
> 2. **Isi berubah** (standar baru masuk jendela, atau satu berubah dari `warning`
>    jadi `expired`) → dikirim **saat itu juga**, nggak nunggu masa tenang. Itu
>    justru kabar yang paling nggak boleh telat.
>
> Efeknya buat mobile: **nggak ada.** Ini murni di sisi server; yang berubah cuma
> jumlah baris yang masuk. Tapi berguna diketahui waktu nyoba manual — kalau
> command-nya dijalanin dua kali dan yang kedua nggak nambah notifikasi, itu
> perilaku yang benar, bukan bug.
>
> `akun.menunggu_persetujuan` & `sertifikat.gagal` **nggak** kena penjaga ini: tiap
> kejadiannya beneran beda, dan nahan salah satunya berarti ada kabar yang nggak
> nyampe. Sertifikat yang gagal lagi sesudah retry tetap dikabarin — kegagalan
> kedua itu kabar baru (berarti bukan gangguan sesaat).

**Yang jalan otomatis** (butuh `php artisan schedule:work` di dev, atau cron ke
`schedule:run` di prod):

```
07:00  alat:cek-jatuh-tempo        alat mendekati/lewat jatuh tempo
07:05  standar:cek-kadaluarsa      sertifikat standar acuan
```

Bisa juga dipanggil manual: `php artisan standar:cek-kadaluarsa --hari=45`
(`--hari` maksa ambang yang sama ke semua organisasi, buat nyoba).

---

## 7. Dashboard (biar nggak ngambil 5 endpoint sekaligus)

### `GET /api/dashboard`
Isinya beda tergantung role — teknisi dapat ringkasan miliknya, admin dapat lintas-teknisi. Backend yang nentuin dari token, mobile nggak ngirim role.
```json
{
  "data": {
    "total_alat": 42,
    "alat_overdue": 3,
    "kalibrasi_draft": 2,
    "menunggu_approval": 5,
    "kalibrasi_selesai": 27,
    "menunggu_proses": 8,
    "total_sertifikat": 137,
    "sertifikat_bulan_ini": 12,
    "grafik_pekerjaan": [
      { "bulan": "2026-02", "label": "Feb 2026", "masuk": 4, "selesai": 3 },
      { "bulan": "2026-03", "label": "Mar 2026", "masuk": 0, "selesai": 0 },
      { "bulan": "2026-04", "label": "Apr 2026", "masuk": 7, "selesai": 6 },
      { "bulan": "2026-05", "label": "May 2026", "masuk": 5, "selesai": 5 },
      { "bulan": "2026-06", "label": "Jun 2026", "masuk": 9, "selesai": 8 },
      { "bulan": "2026-07", "label": "Jul 2026", "masuk": 3, "selesai": 1 }
    ]
  }
}
```

> ✅ **Live sejak 14 Jul**, persis bentuk ini. Role diambil dari token (teknisi cuma ngitung kalibrasi miliknya sendiri; admin & viewer lintas-teknisi) — mobile nggak usah ngirim apa-apa.
>
> **✅ 20 Jul — tiga field baru, key lama semuanya dipertahanin** jadi layar yang sekarang nggak pecah:
>
> - **`kalibrasi_selesai`** — jumlah sesi berstatus `disetujui`. Sengaja **bukan** "sertifikat terbit": generate PDF jalan di queue, jadi sesi yang baru di-approve bakal kehitung "belum selesai" kalau worker lagi ngantre, padahal kerjaan teknisinya udah kelar.
> - **`menunggu_proses`** — semua sesi yang **bukan** `disetujui`, jadi `draft` + `menunggu_approval` + `perlu_revisi` nyatu di satu angka. Ini yang dimaksud kartu "Menunggu proses" di spec; `kalibrasi_draft` & `menunggu_approval` tetap ada kalau mobile mau mecah lagi rinciannya.
>   > ⚠️ Ini **numpuk** sama `kalibrasi_draft` + `menunggu_approval`, bukan angka terpisah. Jangan dijumlahin bareng ketiganya di satu baris total — nanti kehitung dobel.
> - **`grafik_pekerjaan`** — 6 bulan terakhir termasuk bulan berjalan, urutannya **lama → baru**, jadi bisa langsung digambar tanpa nyortir. `masuk` = sesi yang tanggal kalibrasinya jatuh di bulan itu; `selesai` = yang di-approve di bulan itu. **Bulan tanpa kerjaan tetap keluar dengan nilai `0`, nggak dilewat** — jadi sumbu X-nya selalu 6 titik dan jaraknya rata.
>     - `bulan` (`"2026-07"`) buat key/sorting, `label` (`"Jul 2026"`) udah siap tempel ke sumbu X — mobile nggak usah nerjemahin nama bulan sendiri.
>       > ⚠️ Namanya `bulan`, **bukan** `periode`. Yang ngirim `periode` cuma `GET /dashboard/tren`. Mobile sempat salah baca key ini dan akibatnya sumbu X grafik Dashboard kosong melompong di HP, padahal semua test ijo — `MockDashboardService` waktu itu ngelewatin parser-nya. Sekarang mock-nya ikut lewat `fromJson`, dan ada `test/dashboard_response_test.dart` yang nguji pakai potongan respons asli.
>     - Grafiknya ikut kesaring per role, sama kayak kartu angkanya: teknisi cuma lihat kerjaannya sendiri.
>
> **✅ 21 Jul — `total_sertifikat`** (sertifikat terbit sepanjang waktu).
>
> ⚠️ **Cakupan angkanya nggak seragam**, dan ini nentuin cara nampilinnya:
>
> | Kelompok | Field | Cakupan |
> |---|---|---|
> | Sesi | `kalibrasi_draft`, `menunggu_approval`, `kalibrasi_selesai`, `menunggu_proses`, `grafik_pekerjaan` | teknisi = **punya dia sendiri**; admin/viewer = se-lab |
> | Alat & sertifikat | `total_alat`, `alat_overdue`, `total_sertifikat`, `sertifikat_bulan_ini` | **selalu se-lab**, termasuk buat teknisi |
>
> Jadi di layar teknisi wajar muncul "Kalibrasi selesai: 2" bareng "Sertifikat: 137". Dashboard misahin dua kelompok ini secara visual (kartu hero berlabel "SE-LAB" vs seksi "KALIBRASI SAYA") — jangan digabung jadi satu deret kartu tanpa keterangan, nanti kebaca kayak datanya ngaco.

### `GET /api/dashboard/tren` — grafik rentang bebas (live 26 Jul)

Buat grafik yang periodenya dipilih user, bukan dipatok 6 bulan kayak
`grafik_pekerjaan`. **Semua role**; teknisi cuma dapat pekerjaannya sendiri.

```
GET /api/dashboard/tren?dari=2026-05-01&sampai=2026-07-31&satuan=bulan
```

| Penyaring | Isi | Bawaan kalau nggak dikirim |
|---|---|---|
| `satuan` | `hari` · `minggu` · `bulan` | `bulan` |
| `sampai` | `YYYY-MM-DD` | hari ini |
| `dari` | `YYYY-MM-DD` | `hari` → 30 hari · `minggu` → 12 minggu · `bulan` → 6 bulan |

```json
{
  "data": [
    { "periode": "2026-05", "label": "Mei 2026", "masuk": 14, "selesai": 11 },
    { "periode": "2026-06", "label": "Jun 2026", "masuk": 9,  "selesai": 9  },
    { "periode": "2026-07", "label": "Jul 2026", "masuk": 6,  "selesai": 3  }
  ],
  "penyaring": { "dari": "2026-05-01", "sampai": "2026-07-31", "satuan": "bulan" }
}
```

- **Urutannya lama → baru**, bisa langsung digambar tanpa nyortir.
- **Periode kosong tetap keluar dengan nilai `0`, nggak dilewat** — kalau dilewat,
  grafiknya bohong: jeda kosong ketutup dan tren naik-turunnya kelihatan lebih
  mulus dari kenyataan.
- `masuk` = sesi yang **tanggal kalibrasinya** jatuh di periode itu.
  `selesai` = yang **di-approve** di periode itu (`reviewed_at`), bukan tanggal
  sertifikat terbit — generate PDF jalan di queue, jadi sesi yang baru di-approve
  bakal kehitung "belum selesai" kalau worker lagi ngantre.
- `label` udah siap tempel ke sumbu X. `hari`/`minggu` → `"23 Jul"`,
  `bulan` → `"Jul 2026"`. Minggu dilabeli tanggal **mulai**nya — `"W30"` nggak
  berarti apa-apa buat yang lihat grafik.
- **Kunci `periode` buat `minggu` pakai tahun-minggu ISO**: `"2026-W01"`. Perhatiin
  di pergantian tahun — 29 Des 2025 itu minggu ke-1 tahun **2026** menurut ISO,
  jadi jangan diasumsikan 4 karakter pertamanya sama dengan tahun tanggalnya.
- **`dari`/`sampai` dinormalisasi ke batas periode.** `dari=2026-01-31&satuan=bulan`
  tetap mulai dari `2026-01`, bukan ngelewatin Januari.

> ⚠️ **Nama kuncinya `periode`, BUKAN `bulan`.** Sebaliknya `grafik_pekerjaan` di
> `GET /dashboard` pakai `bulan`, bukan `periode`. Dua-duanya sengaja beda dan
> **nggak** dibikin alias — mobile pernah kena bug nyata gara-gara ketuker (sumbu X
> Dashboard kosong melompong padahal semua test ijo). Satu endpoint, satu nama.

**Batas: maksimal 400 periode.** Lebih dari itu `422`, bukan hasil yang dipotong —
hasil yang dipotong sepi-sepi bikin orang salah baca tren, dan 400+ batang di layar
HP itu garis abu-abu, bukan grafik. Kalau kena, sempitin rentangnya atau naikin
`satuan` (`hari` → `minggu` → `bulan`). `satuan` ngawur & `sampai` lebih awal dari
`dari` juga `422`.

> **Angkanya dijamin sama dengan `grafik_pekerjaan`.** Dua-duanya narik dari satu
> service (`TrenPekerjaan`), dan ada test yang ngebandingin keluaran keduanya bulan
> per bulan. Jadi `/dashboard/tren?satuan=bulan` yang dibuka tanpa penyaring bakal
> ngasih angka identik dengan grafik di Dashboard — kalau beda, itu bug, bukan beda
> definisi.

---

## 8. Master Data PT & Pelanggan — **admin doang** (live 14 Jul)

Belum ada di kontrak versi kamu, tapi udah jalan di backend. Dibutuhin buat layar Pengaturan (admin).

> **✅ 18 Nov 2026 — kode/nama yang pernah dihapus: `422` yang bisa ditindaklanjuti + endpoint Pulihkan (aditif).**
> Indeks unik database tetap memegang kode/nama baris yang sudah dihapus (soft-delete), jadi kodenya
> terkunci. Dulu ruangan & Instruksi Kerja menjawab `500` (validasi lebih longgar dari indeks), dan nama PT
> menjawab `422` generik tanpa jalan keluar. Sekarang untuk `POST`/`PUT` `/rooms`, `/calibration-methods`
> (kode + revisi), dan `/customers` (nama), bila kuncinya dipegang baris TERHAPUS:
>
> ```json
> { "message": "Kode ruangan pernah dipakai dan sudah dihapus (terhapus): pulihkan yang lama atau pakai kode lain.",
>   "errors": { "kode": ["…sama…"] },
>   "kode": "terhapus", "id": 12, "entitas": "rooms" }
> ```
>
> `entitas` ∈ `rooms` · `calibration-methods` · `customers`; `id` = baris lama (milik lab ini saja). Bila yang
> memegang baris yang masih HIDUP, jawabannya tetap `422` lama tanpa `kode`/`id`. Dua `POST` bersamaan dengan
> kode yang sama: yang kalah `422` (bukan `500`). Keunikan nama PT **tidak dilepas** (nama = kunci folder arsip).
>
> **`POST /api/{entitas}/{id}/pulihkan`** — `entitas` ∈ `rooms` · `calibration-methods` · `standards` ·
> `equipments` · `customers`. Admin & super admin saja (sama dengan yang boleh menghapus; teknisi/viewer `403`).
> Body opsional `{ "alasan": "…" }` (teks ≤ 300 → masuk `audit_logs.note`). Balik `200 { "data": <objek entitas> }`.
>
> | Kasus | Jawaban |
> |---|---|
> | baris lab lain / tidak ada / `id` bukan angka | `404` (sama seperti `DELETE`) |
> | baris tidak sedang terhapus | `422` `{"kode": "tidak_terhapus"}` |
> | alat yang PT pemiliknya masih terhapus | `422` `{"kode": "pt_terhapus", "id": <id PT>, "entitas": "customers"}` — pulihkan PT dulu |
> | **standar** yang nomor serinya sudah dipakai standar aktif lain (19 Nov 2026) | `422` `{"kode": "serial_dipakai", "id": <id standar aktif>, "entitas": "standards", "message": "…"}` — standar tetap terhapus, tanpa baris audit; ubah/hapus standar aktif itu dulu |
>
> Satu baris `audit_logs` per pemulihan: `action = dipulihkan`, pelaku, waktu, sebelum `{deleted_at: …}` →
> sesudah `{deleted_at: null}`, dan alasan. Baris lama tidak pernah dipulihkan otomatis.

- **`GET /api/organization`** · **`PUT /api/organization`** — data PT: `nama`, `alamat`, `telepon`, `email`, `no_akreditasi`, plus **`logo_url`** (read-only, diisi lewat endpoint di bawah). Ini yang bakal dicetak di kop sertifikat. *Nggak ada create/delete* — satu instalasi = satu PT.
  > **✅ 18 Jul — response-nya lebih gemuk dari yang didokumentasiin, mobile baru nyusul makainya**: `standar_akreditasi`, `akreditasi_mulai`, `akreditasi_berakhir`, dan `akreditasi_masih_berlaku` (dihitung backend, read-only — jangan dikirim balik waktu `PUT`). Ini yang nentuin akreditasi lab (LK-285-IDN) masih sah apa nggak; sebelumnya nggak ada di layar mana pun. `settings` (array) juga ada di response tapi mobile sengaja belum kasih UI buat itu — bentuknya belum didokumentasiin.
  >
  > **✅ 18 Nov 2026 — `settings` di `PUT` adalah PATCH PER KUNCI (aditif, memperbaiki bug).** Dulu satu
  > `PUT {"settings": {"prefix_sertifikat": "E2E"}}` mengganti SELURUH kolom, jadi penanda tangan, catatan
  > KAN, saklar QR, dan kode dokumen hilang tanpa galat — dan sertifikat berikutnya tercetak dengan nama
  > admin yang menekan approve. Sekarang:
  > - kunci yang **tidak dikirim tidak pernah disentuh**; kunci yang dikirim menimpa nilainya saja;
  > - **`null` pada satu kunci** membuang kunci itu (kembali ke bawaan); `settings: null` atau `{}` = tidak ada perubahan;
  > - **kunci yang tidak dikenal → `422`** (`errors.settings`), dan tidak ada kunci lain yang ikut tertulis;
  > - field di luar `settings` (`nama`, `alamat`, …) tidak berubah perilakunya.
  >
  > Kunci yang diterima (tipe → aturan): `prefix_sertifikat` (teks ≤ 20), `masa_berlaku_sertifikat_bulan`
  > (bulat 1–120), `faktor_cakupan_default` (angka 1–10), `tampilkan_qr_di_pdf` & `tampilkan_keputusan_di_pdf`
  > (boolean; disimpan sebagai `true`/`false` sungguhan), `penandatangan_nama`, `penandatangan_jabatan`,
  > `kode_dokumen_form` (teks ≤ 255), `catatan_ketidakpastian`, `catatan_penggandaan` (teks ≤ 1000),
  > `reminder_hari_sebelum` (bulat 1–3650), `desimal_sertifikat` (bulat 0–6), `ttd_geser_x_mm`,
  > `ttd_geser_y_mm`, `ttd_lebar_mm` (angka; dibatasi saat dibaca, lihat §14). `kop_path` sengaja **tidak**
  > bisa diubah lewat API. Klien yang mengirim balik seluruh objek `settings` hasil `GET` harus membuang
  > `kop_path` bila ada.
- **`POST /api/organization/logo`** · **`DELETE /api/organization/logo`** — ✅ live 25 Jul.
  Logo yang dicetak di kop sertifikat. Multipart, field **`logo`**, admin doang.
  > **PNG atau JPG doang, maks 2 MB.** WEBP ditolak `422` walau itu gambar sah:
  > logonya berakhir di PDF lewat dompdf yang nggak bisa render WEBP, dan mime-nya
  > ditebak dari ekstensi — WEBP bakal dilabeli JPEG dan kop sertifikatnya rusak
  > tanpa error apa pun.
  >
  > Balikannya objek organisasi lengkap (sama kayak `GET /organization`), jadi
  > `logo_url` yang baru langsung kepakai tanpa request ulang.
  >
  > `logo_url` **`null`** artinya org ini belum ngunggah logo — **bukan** berarti
  > sertifikatnya bakal tanpa logo. PDF jatuh ke logo bawaan
  > (`public/images/logo-sidik.png`); kalau itu juga nggak ada, kop-nya jadi teks
  > doang dan PDF tetap kebuat.
  >
  > Ganti logo otomatis ngehapus yang lama. `DELETE` idempoten — aman dipanggil
  > walau belum ada logonya.
- **`GET /api/customers?search=&page=`** · **`POST`** · **`GET/PUT/DELETE /api/customers/{id}`** — CRUD pelanggan. Field: `nama`, `alamat`, `contact_person`, `telepon`, `email` (+ `jumlah_alat` di response).
- **Pelanggan yang masih punya alat nggak bisa dihapus** → `422`. Kalau dipaksa, alat & riwayat kalibrasinya jadi yatim. Mobile: tampilin pesannya apa adanya.
- **`POST /api/customers/{id}/undangan`** `{email, peran}` — undang anggota pelanggan (admin + super_admin; teknisi/viewer `403`, lab lain `404`). Balasan `201` memuat **`data.kode`** (8 karakter, kode polos yang sama dengan di email), `data.berlaku_sampai`, dan `data.email_terkirim` (bool). ⚠️ **`kode` hanya muncul SEKALI, di balasan ini** — server cuma menyimpan hash-nya; tampilkan sekarang, jangan di-log. `email_terkirim: false` = galat kirim atau mailer server belum sungguhan (`log`) → bacakan kodenya langsung. Rincian: `kontrak-api-pelanggan.md` §4.

Teknisi & viewer yang nembak endpoint ini dapat `403`.

> ⚠️ **21 Jul — jangan pakai `GET /customers` buat isi dropdown pelanggan di form Alat.**
>
> `POST /equipments` boleh dipakai **teknisi**, tapi `/customers` admin-only. Waktu picker pelanggan di form Alat masih narik dari sini, hasilnya: form-nya mulus waktu dites pakai akun admin, tapi di akun teknisi request-nya `403` → daftarnya kosong. Dan `pelanggan_id` itu **wajib**, jadi teknisi mentok, nggak bisa nyimpen alat sama sekali.
>
> Pakai **`GET /api/arsip/perusahaan?search=`** (kebuka semua role) — balikannya `data[].id` & `data[].nama`, `id`-nya yang dipakai jadi `pelanggan_id`. Di mobile ini `CustomerLookupService`, kepisah dari `CustomerService` yang buat layar CRUD Pelanggan.
>
> Daftarnya **dipaginasi 15/halaman**, jadi pencariannya dilempar ke server lewat `?search=` — nyaring di sisi mobile cuma nyaring halaman pertama, dan pelanggan ke-16 dst. jadi nggak kejangkau.

> ## ⛔ KOREKSI 25 Juli 2026 — saran di atas SALAH, jangan diikutin
>
> Dicek ke `FolderController@index`. Empat hal keliru, dan yang pertama bisa
> nyimpen data ke pelanggan yang salah:
>
> | Klaim di atas | Kenyataan |
> |---|---|
> | `data[].id` dipakai jadi `pelanggan_id` | ⛔ **`id` itu id FOLDER, bukan pelanggan.** Id pelanggan ada di **`data[].pelanggan.id`**. Ngirim id folder sebagai `pelanggan_id` bakal ditolak `422` — atau lebih buruk, nyantol ke pelanggan lain yang id-nya kebetulan sama |
> | `?search=` | Param yang kebaca **`?q=`**. `search` diabaikan diam-diam, jadi daftarnya balik utuh dan kelihatan kayak filternya nggak jalan |
> | "dipaginasi 15/halaman" | **Nggak dipaginasi sama sekali** — `->get()`, semua baris balik |
> | "kebuka semua role" | Kebuka, **tapi isinya disaring per role.** Buat teknisi cuma folder yang ada isinya buat DIA |
>
> **Yang terakhir itu yang bikin saran ini nggak nyelesaiin masalahnya.** Endpoint
> ini ngelist FOLDER, dan folder cuma ada buat PT yang udah pernah punya
> sertifikat. Jadi buat teknisi yang mau nyimpen alat milik pelanggan **baru**,
> PT-nya nggak akan nongol — persis dead-end yang mau dihindarin.
>
> **Pakai ini:** ✅ **`GET /api/customers/lookup`** (live 25 Jul, kebuka semua
> role) — dibikin persis buat kasus ini. Bentuknya di bawah.
>
> **⚠️ Update 27 Agt (2) — baris pertama tabel itu KAMBUH di layar Arsip.**
> Layar Arsip juga membaca `data[].id` dari `/arsip/perusahaan` dan
> mengirimnya ke `GET /arsip/perusahaan/{customer}/folder`, yang ngiket ke
> `Customer`. Hasilnya admin membuka arsip **PT lain** — status 200, nol error,
> judulnya tetap nama PT yang dipencet. Diuji tiga PT: **dua kebuka arsip PT
> lain.** Sekarang tiap baris membawa `pelanggan.id` sendiri (lihat §8a), jadi
> yang membaca nggak perlu menebak dari `id`. Dijaga
> `IdPelangganDiDaftarArsipTest`.
>
> **⚠️ Update 27 Agt — mobile baru beneran pindah hari ini.** Koreksi ini ditulis
> 25 Jul, endpoint-nya jadi hari itu juga, tapi `ApiCustomerLookupService` di
> repo mobile masih nembak `/arsip/perusahaan?search=` sampai 27 Agt. Jadi
> keempat baris tabel di atas itu bukan bahaya teoretis — itu yang berjalan di
> APK selama sebulan. Kalau nemu jalur lain yang masih nembak
> `/arsip/perusahaan` buat ngisi daftar pelanggan, itu bug yang sama, bukan
> pilihan lain.

### `GET /api/customers/lookup` — dropdown pelanggan, semua role

✅ **Live 25 Jul.** Ini yang dipakai picker pelanggan di form Alat, **bukan**
`/arsip/perusahaan` (lihat koreksi di atas) dan bukan `/customers` (admin-only).

```
GET /api/customers/lookup?search=tirta&page=1
```

```json
{
  "data": [
    { "id": 3, "nama": "PT TIRTA CONTOH MANDIRI", "alamat": "Jl. Contoh Primer A-10 ..." }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 1 }
}
```

- **`data[].id` itu id PELANGGAN** — langsung kepakai jadi `pelanggan_id` waktu
  `POST`/`PUT /equipments`. Nggak perlu diturunin dari apa pun.
- **Pelanggan baru yang belum punya sertifikat TETAP nongol.** Ini bedanya paling
  penting dari `/arsip/perusahaan`, yang cuma ngelist PT yang udah punya arsip.
- **Dipaginasi 15/halaman**, jadi pencariannya dilempar ke server lewat `?search=`
  — nyaring di sisi mobile cuma nyaring halaman pertama, dan pelanggan ke-16 dst.
  jadi nggak kejangkau. `?q=` diterima juga sebagai alias.
- **Update 27 Agt — `?search=` nyari `nama` ATAU `alamat`.** Begitu cara teknisi
  mengingat pelanggannya: satu kawasan industri isinya belasan PT bernama mirip,
  dan yang dia pegang alamat penjemputannya. `?search=Cikarang` mulangin semua PT
  di Cikarang. Saringan organisasinya tetap kepasang (kurungnya eksplisit di
  query) — endpoint ini kebuka semua role, dan `orWhere` tanpa kurung bakal
  nembus ke pelanggan lab sebelah.
- **Cuma `id`, `nama`, `alamat`.** `contact_person`/`telepon`/`email` sengaja
  nggak ikut: ini dropdown, bukan layar CRUD — role yang nggak boleh ngelola
  pelanggan nggak perlu megang kontaknya. `alamat` ikut karena blok OWNER di
  lembar kerja butuh (dan itu udah kekirim lewat `EquipmentResource.pelanggan`).
- CRUD pelanggan **tetap admin-only** — endpoint ini bukan pintu belakang ke situ.
- **Update 29 Agt — tahan tanda baca.** `?search=PT Maju` sekarang juga ketemu
  `PT. Maju Jaya`, lewat kolom turunan `nama_normal` (huruf kecil semua, tanda
  baca & spasi ganda diratakan). Bentuk badan usaha **tidak** dibuang: `PT Maju`
  dan `CV Maju` dua badan hukum berbeda dengan NPWP berbeda. Yang nggak ketemu
  bakal didaftarkan ulang, dan kembar bikin riwayat kalibrasi satu perusahaan
  terbelah.

---

### `GET /api/customers/direktori` — cari PT di direktori LUAR (live 29 Agt)

Role: **admin & teknisi**. Di-throttle `30/menit`.

```http
GET /api/customers/direktori?search=sinar%20rejeki
```

```json
{
  "data": [
    { "ref": "ChIJ...", "nama": "PT Sinar Rejeki Manufaktur", "alamat": "Kawasan Industri MM2100 ..." }
  ]
}
```

Dipakai waktu `/customers/lookup` nol hasil — pelanggannya beneran belum pernah
masuk master lab. Tanpa ini teknisi mengetik nama & alamat dari ingatan, dan
alamat yang salah ketik mendarat di blok OWNER sertifikat.

- **Ini proxy, bukan HP nembak penyedianya langsung.** API key-nya cuma ada di
  `.env` server (`DIREKTORI_PERUSAHAAN_KEY`). Key di dalam APK bisa dicabut siapa
  pun dari berkasnya lalu dipakai orang lain atas tagihan lab ini — dan
  endpointnya ditagih **per request**.
- **`ref` itu id tempat menurut direktorinya, BUKAN `customers.id`.** Dia nggak
  bisa dipakai jadi `pelanggan_id`. Barisnya baru punya id pelanggan sesudah
  dikirim ke `POST /api/customers/cepat`.
- **Tiga jawaban yang WAJIB dibedakan klien:**

  | Status | Artinya | Yang harus dilakukan layar |
  |---|---|---|
  | `200` + daftar (boleh kosong) | Direktorinya menjawab, segitu hasilnya | Pajang apa adanya |
  | `503` + `tersedia: false` | API key belum disetel di server ini | Bilang belum disetel; **jangan** tawarkan "coba lagi" |
  | `502` + `tersedia: true` | Direktorinya nggak bisa dihubungi / nolak | Bilang lagi mati, arahkan ke ketik tangan |

  Diratakan jadi "daftar kosong", teknisi membacanya sebagai *PT-nya nggak ada di
  direktori* lalu mendaftarkan ulang perusahaan yang sebenarnya ada di sana —
  nambah kembar justru lewat fitur yang dipasang buat menguranginya.
- **Bukan data akta.** Sumbernya direktori tempat usaha (perusahaan sebagaimana
  muncul di peta). AHU/OSS tidak membuka API publik. Hasilnya harus tetap bisa
  disunting teknisi sebelum tersimpan.
- Pesan error penyedianya **tidak** diteruskan ke klien — bisa memuat potongan
  key atau id proyek.

---

### `POST /api/customers/cepat` — daftarkan PT baru dari lapangan (live 29 Agt)

Role: **admin & teknisi**. Langsung kepakai, tanpa antrean persetujuan — sejalan
dengan keputusan K3/K4 buat nama alat.

```json
{ "nama": "PT Sinar Rejeki", "alamat": "MM2100 Blok C-3", "direktori_ref": "ChIJ...", "tetap_buat": false }
```

Sukses `201`:

```json
{ "data": { "id": 42, "nama": "PT Sinar Rejeki", "alamat": "MM2100 Blok C-3" } }
```

- **Cuma `nama` & `alamat`.** `contact_person`/`telepon`/`email` **tidak
  diterima** — teknisi di gerbang pabrik nggak punya data itu, dan kolom yang ada
  di form pasti ada yang mengisinya dengan tebakan.
- **`sumber` & `organization_id` diisi SERVER, dan payload-nya diabaikan.**
  `sumber` = `direktori` kalau `direktori_ref` ada, kalau nggak `admin`/`teknisi`
  menurut role. Kalau `sumber` boleh datang dari klien, satu `{"sumber":"admin"}`
  dari HP cukup buat bikin baris ketikan lapangan menyamar jadi baris yang sudah
  diperiksa admin.
- **`409` = ada yang mirip, dan itu jalan keluarnya, bukan kegagalan:**

  ```json
  {
    "message": "Ada pelanggan dengan nama yang mirip. ...",
    "nama_persis_sudah_ada": false,
    "kandidat": [ { "id": 7, "nama": "PT. Maju Jaya", "alamat": "..." } ]
  }
  ```

  - `nama_persis_sudah_ada: false` → bisa ditembus dengan `tetap_buat: true`.
  - `nama_persis_sudah_ada: true` → **buntu.** Ditahan unique index di database;
    `tetap_buat` nggak menembusnya. Layar **tidak boleh** menampilkan tombol
    tembus di keadaan ini.

  Kemiripannya diadu lewat `nama_normal` **dan** `direktori_ref`, dan keduanya
  disaring ke organisasi pemanggil.

---

## 8a. Folder Manager — buka folder satu PT (live 25 Jul)

### Bentuk baris `GET /api/arsip/perusahaan` — DUA id, beda arti

```json
{ "data": [
    { "id": 3, "nama": "PT Alfa", "tipe": "sistem", "parent_id": null,
      "pelanggan": { "id": 1, "nama": "PT Alfa", "alamat": "Jl. Raya Cikarang KM 27, Bekasi" },
      "jumlah_alat": 4, "jumlah_sertifikat": 2, "jumlah_folder": 3, "jumlah_file": 12 }
] }
```

| Kunci | Artinya | Dipakai buat |
|---|---|---|
| `id` | **id FOLDER** | `GET /arsip/folders/{id}` |
| `pelanggan.id` | **id PELANGGAN** | `GET /arsip/perusahaan/{customer}/folder` |

**Dua-duanya sering beda.** Folder akar PT dibikin belakangan (find-or-create
waktu PT-nya pertama dibuka), jadi urutannya nggak ikut urutan pelanggan.
Mengirim `id` ke rute pelanggan membuka arsip PT lain yang id-nya kebetulan
sama — **status 200, nol error**, dan judulnya tetap nama PT yang dipencet.

`pelanggan` **bisa `null`**: `folders.customer_id` boleh kosong (folder akar
manual, mis. "Dokumen Mutu"). Di situ yang benar dibuka lewat `id` sebagai
folder biasa — jangan ditebak ke pelanggan.

`pelanggan.alamat` ikut sejak 27 Agt; kartu PT di layar Arsip memang
menampilkannya (nama tebal, alamat kecil di bawahnya), dan sebelum ini baris
kecil itu selalu kosong tanpa ada error yang bunyi.

### Update 26 Sep — daftar akar yang dibuka ADMIN memuat SEMUA PT

Sebelumnya daftar ini cuma memuat PT yang **sudah punya folder**, dan folder
baru lahir dari lembar kerja/sertifikat. Lab yang belum punya sesi disetujui
melihat Arsip kosong, dan PT yang nggak tampil nggak bisa dipencet, jadi
find-or-create di `/arsip/perusahaan/{customer}/folder` pun nggak pernah
kepanggil.

Sekarang `GET /api/arsip/perusahaan` dan `GET /api/folders` (tanpa `parent_id`)
yang dipanggil **admin** membuatkan folder akar untuk tiap PT organisasinya
yang belum punya, lalu baru mendaftar. Bentuk barisnya sama persis dengan
tabel di atas: PT yang baru dibuatkan foldernya muncul dengan `jumlah_folder`
dan `jumlah_file` = 0.

| Peran | Membuat folder? | Yang tampil |
|---|---|---|
| admin | **ya**, sekali per PT | semua PT |
| super_admin (sejak 15 Okt 2026, K-49-14) | **ya**, sama dengan admin | semua PT |
| viewer | tidak | folder yang sudah ada |
| teknisi | tidak | folder yang berisi kerjaannya sendiri (tetap) |

**`?search=` sekarang diterima sebagai alias `?q=`.** Mobile mengirim `search`,
dan sebelumnya parameter itu diabaikan diam-diam: daftarnya balik utuh dan
kotak cari kelihatan jalan tanpa menyaring apa pun. Kalau dua-duanya
dikirim, `q` yang dipakai. Dijaga `FolderTiapPelangganTest`.

Dua hal di `file[]` yang perlu diketahui layar Arsip, dua-duanya **bukan**
perubahan. Buktinya rekaman `GET /arsip/folders/{id}` dari kode server,
26 Sep:

- Baris **sertifikat** (`sumber: sertifikat`) dan **unggahan**
  (`sumber: unggahan`) punya `lembar_kerja: null`. Parser yang mewajibkan
  `lembar_kerja.calibration_session_id` membuang keduanya, sehingga PDF
  sertifikat terbit tidak pernah tampil.
- Baris **lembar kerja** tidak pernah membawa `sertifikat` (selalu `null`).
  Sertifikat sesi itu datang sebagai baris sendiri. Kartu lembar kerja yang
  menulis "sertifikat belum terbit" dari `sertifikat == null` selalu salah.

### `GET /api/arsip/perusahaan/{customer}/folder`

Tap PT → lihat isinya. `{customer}` itu **id PELANGGAN**, bukan id folder (lihat
koreksi di §8 — ini beda yang gampang kebalik).

Balikannya **bentuk yang sama persis** kayak `GET /api/arsip/folders/{id}`
(breadcrumb + `sub_folder[]` + `file[]`), karena handler-nya memang yang sama.
Jadi **parser folder yang udah ada bisa dipakai apa adanya.**

### Bentuk isi folder — Update 27 Agt, bentuknya sempat NGGAK NYAMBUNG

```json
{ "data": {
    "id": 2, "nama": "2026", "tipe": "sistem", "parent_id": 1,
    "pelanggan": { "id": 1, "nama": "PT Alfa", "alamat": "Jl. Raya Cikarang KM 27" },
    "breadcrumb": [
      { "id": 1, "nama": "PT Alfa", "is_root": true },
      { "id": 2, "nama": "2026",    "is_root": false }
    ],
    "sub_folder": [ { "id": 3, "nama": "Revisi", "tipe": "manual", "parent_id": 2 } ],
    "file": [
      { "id": 1, "nama": "Lembar kerja", "sumber": "lembar_kerja", "sertifikat": null,
        "lembar_kerja": {
          "calibration_session_id": 5, "nomor_sesi": "KAL/2026/08/0005",
          "status": "disetujui", "keputusan": "PASS",
          "tanggal_kalibrasi": "2026-08-26",
          "equipment": { "nama_alat": "Thermocouple Fluke 51-II" },
          "teknisi": { "nama": "Budi Teknisi" }
        } }
    ]
} }
```

> **⛔ Sampai 27 Agt 2026 sisi mobile membaca bentuk yang beda sama sekali** —
> `json['folder']`, `json['subfolder']`, dan `json['data']` sebagai daftar
> berkas. Nggak satu pun kunci itu pernah ada. Yang menentukan: `json['data']`
> yang sebenarnya OBJEK bikin `as List` di Dart **ngelempar**, jadi tiap folder
> yang dibuka lawan server asli gagal dan layar Arsip berhenti di pesan error.
> Nol test nangkep itu di kedua repo — semua test arsip lewat mock yang bikin
> objeknya langsung, jadi parser-nya nggak pernah sekali pun dilewati.
> Sekarang dijaga `BentukIsiFolderArsipTest` (sisi API) dan
> `arsip_bentuk_asli_test.dart` (sisi mobile, nyuapin JSON rekaman asli).

**Tiga hal yang perlu diperhatiin waktu membacanya:**

| | |
|---|---|
| `data[].file[].id` | id baris **`folder_files`** |
| `data[].file[].lembar_kerja.calibration_session_id` | id **SESI KALIBRASI** — ini yang dipakai buka detail sesi & yang diminta `PUT /arsip/berkas/{sesiId}/pindah` |
| `is_root` | **nggak dikirim**; turunin dari `parent_id === null` |

- **`breadcrumb` cuma ada di sini, nggak di `GET /arsip/perusahaan`.** Daftar
  akar bisa berisi ratusan PT dan tiap baris bakal manjat `parent` sendiri buat
  jalur yang selalu satu langkah. Yang butuh jejaknya cuma layar yang lagi
  berdiri di DALAM satu folder.
- **`lembar_kerja` bawa `equipment`, `teknisi`, `tanggal_kalibrasi`, `keputusan`**
  sejak 27 Agt. Keempatnya yang dipajang kartu berkas, dan nggak satu pun bisa
  diturunkan dari baris `folder_files` — di situ cuma ada nama berkas dan
  penunjuk sesinya.
- **`lembar_kerja` `null`** buat berkas yang bukan lembar kerja (sertifikat
  unggahan, berkas manual). Barisnya tetap dikirim; yang nggak punya sesi emang
  nggak bisa dibuka ke layar detail sesi.

Bedanya sama `GET /api/arsip/folders/{id}`: yang ini **find-or-create** — PT yang
belum pernah punya sertifikat pun tetap kebuka, folder akarnya dibikin saat itu.
Tanpa ini tap PT mentok `404` padahal PT-nya jelas ada.

**Siapa yang bisa apa** — beda per role, dan ini bukan kebetulan:

| Role | Folder belum ada | Folder udah ada |
|---|---|---|
| admin | **dibikin**, balik `200` | `200` |
| teknisi | `404` (nggak dibikin) | `200` **kalau ada berkas yang dia boleh lihat**, kalau nggak `404` |
| viewer | `404` (nggak dibikin) | `200` |

- **Cuma admin yang bikin.** `POST`/`PUT`/`DELETE /folders` semuanya admin-only,
  jadi endpoint ini nggak boleh jadi celah nulis buat role yang di tempat lain
  ditolak. Viewer itu role baca-saja — bikin baris sebagai efek samping `GET`
  bikin klaim itu berhenti benar.
- **Teknisi dapat `404` buat PT yang dia nggak punya kerjaan di situ**, bukan
  folder kosong. Ini aturan privasi Folder Manager yang udah lama jalan: folder
  kosong yang ditampilin ngasih tahu "PT ini ada arsipnya, cuma bukan urusanmu",
  dan menu ini ada di navbar teknisi. Di alur normal nggak kerasa — daftar PT
  yang teknisi lihat udah tersaring, jadi yang bisa dia tap selalu ada isinya.
- PT milik lab lain → `404` (bukan `403`), dan nggak ninggalin folder apa pun.

### `PUT /api/arsip/folders/{id}/pindah` — pindah folder (live 27 Jul)

**Admin doang.** Kepisah dari `PUT /arsip/folders/{id}` yang cuma rename, karena
yang ini nyentuh struktur pohonnya.

```json
{ "parent_id": 12 }
```

- **`parent_id` WAJIB dikirim**, tapi boleh `null` — `null` artinya jadiin folder
  akar. Kalau nggak dikirim sama sekali → `422` (biar "lupa ngirim" nggak diam-diam
  kebaca sebagai "pindahin ke akar").
- Balikannya objek folder, bentuknya sama kayak `PUT /arsip/folders/{id}`.
- **Drag ke induk yang sama → `200`**, bukan error. Biar UI drag-drop nggak
  nampilin merah cuma gara-gara user naruh balik di tempat asalnya.

**Empat penolakan `422`, dan tiga di antaranya perlu dipatuhi UI:**

| Kasus | Kenapa |
|---|---|
| Folder bertipe **`sistem`** | `FolderOrganizer` nemuin folder akar PT dari `parent_id = null` dan folder tahun dari `parent_id = akar->id`. Begitu dipindah, kriterianya nggak nyocok, sertifikat berikutnya bikin folder **baru**, dan arsip satu PT **kepecah dua**. Aturan yang sama yang udah nolak rename folder sistem |
| Dipindah ke **dirinya sendiri** | — |
| Dipindah ke **keturunannya sendiri** | Bikin siklus: folder-nya lepas dari pohon dan **ilang dari semua layar** tanpa error. Barisnya masih di DB, tapi nggak bisa dijangkau |
| **Nama bentrok** di folder tujuan | Nama folder harus unik dalam satu induk — aturan yang sama kayak rename & create |

> **Buat UI:** folder yang `tipe`-nya `sistem` jangan dibikin bisa di-drag sama
> sekali. `tipe` udah ikut di respons `/folders`, jadi ini bisa dicegah sebelum
> user nyoba dan kena `422`.

### `PUT /api/arsip/berkas/{sesiId}/pindah` — pindah berkas (live 27 Jul)

**Admin doang.** `{sesiId}` itu **id SESI KALIBRASI**, bukan id `folder_files` —
itu yang dipegang mobile di layar arsip.

```json
{ "folder_id": 12 }
```

- `folder_id` **wajib**, nggak boleh `null` (berkas harus ada di suatu folder).
- Balikannya objek berkas, bentuknya sama kayak `PUT /api/folder-files/{id}`.
- Drag ke folder yang sama → `200`.

| Kasus | Status |
|---|---|
| Sesi belum punya sertifikat | `404` — belum ada berkasnya di arsip |
| Sertifikatnya belum pernah ditautkan ke folder | `404` |
| Sertifikat tertaut di **lebih dari satu** folder | `422` + daftar kandidatnya di `data` |
| Sertifikat udah ada di folder tujuan | `422` |
| Sesi / folder tujuan milik lab lain | `404` / `422` |

> **Soal yang `422` "tertaut di lebih dari satu folder":** unique index-nya
> `(folder_id, certificate_id)`, bukan `certificate_id` sendiri — jadi satu
> sertifikat **bisa** nyangkut di dua folder. Kalau kejadian, backend **nanya**
> bukan nebak, dan daftar kandidatnya ikut dikirim di `data` biar admin bisa milih
> tanpa nyari lagi. Pindahin yang dipilih pakai `PUT /api/folder-files/{id}` dengan
> id berkasnya langsung.
>
> Kenapa nggak ditebak aja: yang salah kepindah **nggak keliatan sebagai error** —
> cuma sebagai berkas yang ilang dari folder yang orangnya lihat.

---

## 9. Master Data Ruangan & Teknisi (live 20 Jul)

Dua master data terakhir dari spec yang sebelumnya belum ada backend-nya sama sekali.

### `GET /api/rooms` — ruangan lab

Beda sama `lokasi` di sesi kalibrasi. Field itu enum `lab`/`onsite`, cuma misahin "dikerjain di lab" vs "di tempat pelanggan". Yang ini jawab pertanyaan lain: ruangan **mana** di dalam lab, dan syarat suhu/kelembabannya berapa.

```json
{
  "data": [
    {
      "id": 1,
      "kode": "R-01",
      "nama": "Ruang Kalibrasi Massa",
      "lokasi": "Lantai 2",
      "suhu_min": 18.0,
      "suhu_max": 25.0,
      "kelembaban_min": 40.0,
      "kelembaban_max": 60.0,
      "keterangan": null,
      "aktif": true
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 1 }
}
```

- **`GET /api/rooms?search=&hanya_aktif=&page=`** · **`GET /api/rooms/{id}`** — **semua role boleh baca**, beda sama master data lain. Teknisi butuh ini buat isi dropdown "Ruangan" waktu ngisi sesi.
- **`POST`** · **`PUT /api/rooms/{id}`** · **`DELETE /api/rooms/{id}`** — **admin doang**, teknisi/viewer → `403`.
- **`?hanya_aktif=1`** buat dropdown — ruangan lama dinonaktifin (`aktif: false`), bukan dihapus, biar sesi tahun lalu yang nunjuk ke situ tetap kebaca pas audit. Layar master data jangan pakai filter ini, biar yang nonaktif tetap kelihatan & bisa diaktifin lagi.
- **`search`** nyari di `nama` **atau** `kode` — orang lab hafalnya "R-01", yang kebaca di layar "Ruang Kalibrasi Massa".
- `kode` unik **per PT**, bukan global. Dobel → `422` di field `kode`.
- Rentang kebalik (`suhu_max` < `suhu_min`, atau kelembabannya) ditolak `422`, **termasuk kalau `PUT`-nya cuma ngirim satu sisi** — batas satunya diambil dari data tersimpan. Kalau lolos, tiap sesi di ruangan itu ketulis melanggar syarat selamanya.
- `kelembaban_min`/`max` itu persen, dibatasi 0–100.
- Semua angka dikirim sebagai **number**, bukan string — nullable semua (nggak semua ruangan punya syarat terkendali).

> ⚠️ **Belum nyambung ke sesi kalibrasi.** Ini masih master data berdiri sendiri — `POST /api/calibrations` **belum** nerima `room_id`. Nambahin itu ngubah bentuk sesi, jadi ditahan dulu sampai disepakati. Kalau mobile mau layar sesi bisa milih ruangan, bilang dulu biar dibarengin.

### `GET /api/technicians` — data teknisi (**admin doang**)

```json
{
  "data": [
    {
      "id": 4,
      "nama": "Budi Santoso",
      "employee_id": "SDK-2001",
      "email": "budi@sidik.test",
      "department": "Kalibrasi",
      "status": "aktif",
      "jumlah_kalibrasi": 12
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 1 }
}
```

- **`GET /api/technicians?search=&status=&page=`** · **`POST`** · **`GET/PUT/DELETE /api/technicians/{id}`** — semuanya admin, teknisi/viewer → `403`.
- **Teknisi itu `users` yang role-nya `teknisi`, bukan tabel terpisah.** Jadi `id` di sini **sama** dengan `teknisi_id` yang muncul di sesi kalibrasi & sertifikat — aman dipakai buat nyambungin layar. Dibikin tabel sendiri, orang yang sama bakal punya dua identitas: satu buat login, satu buat ditulis di sertifikat.
- **`POST`** butuh `nama`, `employee_id`, `email`, `password` (min 8), `department` opsional. Akun langsung `aktif` & role `teknisi` — nggak nyangkut di antrean approval, karena itu gunanya nyaring pendaftar mandiri, bukan akun yang dibikinin admin.
- **`role` nggak bisa dikirim** — diabaikan, selalu dipaksa `teknisi`. Kalau bisa, layar "tambah teknisi" berubah jadi jalan pintas bikin akun admin.
- **`password` nggak bisa dikirim waktu `PUT`** → `422`. Ganti password lewat `POST /api/users/{id}/reset-password`, biar aksi sensitif itu nggak nempel diam-diam di form edit biasa.
- **`PUT` dengan `status: "nonaktif"` langsung nyabut semua token orangnya** — dia ketendang dari app saat itu juga.
- **Teknisi yang punya riwayat kalibrasi nggak bisa dihapus** → `422`. Namanya nempel di sertifikat yang udah terbit; hapus dia = putus ketertelusuran yang justru dicari asesor waktu audit. `jumlah_kalibrasi` di response ada persis buat ini — pakai buat nge-disable tombol hapus + jelasin kenapa. Jalan keluarnya: `PUT` jadi `nonaktif`.
- `search` nyari di `nama` atau `employee_id`. `status` isinya `aktif`/`nonaktif`.
- ID yang bukan teknisi (admin/viewer) balik **`404`**, bukan `403` — endpoint ini nggak boleh jadi jalan pintas ngintip atau ngehapus akun admin lewat URL yang kedengarannya nggak berbahaya.

---

## 10. Laporan Kalibrasi + Export (live 26 Jul)

### `GET /api/laporan/kalibrasi`

**Semua role boleh.** Tapi **teknisi cuma dapat pekerjaannya sendiri** — aturan
yang sama kayak `/calibrations?mine=true`. Kalau di sini dilonggarin, penyaringan
di layar Riwayat jadi nggak ada artinya: tinggal buka Laporan buat ngintip.

```
GET /api/laporan/kalibrasi?dari=2026-07-01&sampai=2026-07-31
    &pelanggan_id=3&teknisi_id=5&kategori=instrumen-analitik
    &status=disetujui&keputusan=PASS&page=1
```

| Penyaring | Isi | Catatan |
|---|---|---|
| `dari` / `sampai` | `YYYY-MM-DD` | **Dua ujungnya INKLUSIF.** "1–31 Juli" ikut tanggal 31 |
| `pelanggan_id` | id dari `GET /customers/lookup` | |
| `teknisi_id` | id dari `GET /technicians` | |
| `kategori` | **KODE** kategori (`instrumen-analitik`), bukan id | Sama gayanya kayak penyaring `/equipments` |
| `status` | `draft` · `menunggu_approval` · `disetujui` · `perlu_revisi` | Nilai lain → `422` |
| `keputusan` | `PASS` · `FAIL` | |

Semua opsional. `sampai` lebih awal dari `dari` → `422`.

```json
{
  "data": [
    {
      "id": 2,
      "nomor_sesi": "2405.13.A",
      "tanggal_kalibrasi": "2024-05-26",
      "pelanggan": { "id": 3, "nama": "PT TIRTA CONTOH MANDIRI" },
      "alat": { "id": 6, "nama_alat": "pH Meter", "serial_number": "B628755900" },
      "kategori": { "kode": "instrumen-analitik", "nama": "Instrumen Analitik" },
      "teknisi": { "id": 5, "nama": "Dwi Rahayu", "kode_teknisi": "DR" },
      "status": "disetujui",
      "keputusan": "PASS",
      "ketidakpastian_diperluas": 0.0303272,
      "sertifikat": { "id": 2, "nomor": "012-CAL-524", "status": "terbit" }
    }
  ],
  "ringkasan": {
    "total": 4, "pass": 3, "fail": 0,
    "belum_ada_keputusan": 1, "disetujui": 3
  },
  "penyaring": {
    "Dari tanggal": "2026-07-01", "Sampai tanggal": "2026-07-31",
    "Pelanggan": "PT Tirta Contoh Mandiri", "Teknisi": null,
    "Kategori": "Instrumen Analitik", "Status": "disetujui", "Keputusan": "PASS"
  },
  "meta": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 4 }
}
```

> ### ⚠️ `tanggal_kalibrasi` di sini TANGGAL POLOS — beda dari endpoint lain
>
> `"2024-05-26"`, bukan `"2024-05-25T17:00:00Z"`. Ini **sengaja beda** dari field
> `date` di endpoint lain (lihat peringatan di §4 soal `diterbitkan_pada`), karena
> dua alasan:
>
> 1. Tanggalnya harus **sama** dengan yang dicetak di PDF/Excel. Satu sesi nggak
>    boleh punya dua tanggal beda tergantung dilihat di mana.
> 2. Nilainya harus bisa **dipakai balik jadi penyaring** `dari`/`sampai`. Kalau
>    dikirim sebagai ISO, tombol "filter tanggal sesi ini" balik kosong, dan
>    date-picker "1–31 Juli" diam-diam ngebuang sesi tanggal 1.
>
> Jadi di endpoint ini **boleh** dipakai apa adanya buat ditampilin & buat
> penyaring — nggak usah di-`DateTime.parse()`.

- **`ringkasan` dihitung dari SELURUH hasil penyaring, bukan dari halaman yang
  kebuka.** `ringkasan.total` == `meta.total`. Angka "total 15" yang ternyata cuma
  berarti "15 di halaman ini" itu menyesatkan di dokumen yang dikirim ke asesor.
- **`ringkasan.belum_ada_keputusan`** = sesi yang belum lewat perhitungan (draft /
  datanya belum cukup). Dipisah biar `total` nggak kelihatan nggak nyambung sama
  `pass + fail`.
- **`penyaring` itu penyaring versi manusia** — pakai buat nampilin "sedang
  disaring: …" di kepala layar. `null` artinya "Semua". Id dari lab lain
  di-resolve jadi `null`, bukan nama PT orang.
- **`ketidakpastian_diperluas` diambil dari titik PENENTU** (yang paling mepet
  batas toleransi) — **angka yang sama** yang muncul di `hasil` detail sesi, bukan
  rata-rata semua titik. `null` kalau sesinya belum dihitung.
- **Barisnya sengaja RINGKAS.** Nggak ada `titik[]`, `pembacaan_mentah`,
  `type_b_components`, atau `status_standar` — laporan itu tabel, dan bawa semua
  itu per baris bikin HP keabisan memori di lab yang datanya setahun. Butuh
  rinciannya? `GET /calibrations/{id}`.
- Urutannya `tanggal_kalibrasi` naik, lalu `id`. 15 baris/halaman.

### `GET /api/laporan/kalibrasi/export?format=pdf|xlsx`

`format` **wajib** (`pdf` atau `xlsx`; lain → `422`). **Semua penyaring di atas
jalan sama persis di sini** — query-nya dipegang satu service yang sama, jadi file
yang kedownload isinya sama dengan yang dilihat di layar.

- Balikannya **file download** (`Content-Disposition: attachment`), nama
  `Laporan-Kalibrasi-YYYY-MM-DD.pdf|xlsx`. Bukan JSON.
- **Nggak ada baris yang cocok → `404`**, bukan file kosong. File 11 kolom tanpa
  isi itu kelihatan kayak "nggak ada data" padahal bisa jadi penyaringnya salah.
- PDF-nya **A4 landscape** — 11 kolom nggak masuk di portrait.
- **Penyaring & ringkasannya ikut dicetak di kepala file.** File yang udah nyebar
  harus bisa dijelasin isinya periode/pelanggan mana; itu pertanyaan pertama
  asesor waktu lihat rekap.
- Maksimal **5000 baris** per export. Lebih dari itu, sempitin rentang tanggalnya.
- Throttle **`20/menit`** khusus buat `/export` (endpoint layar-nya nggak
  dithrottle) — bikin file dari 5000 baris jauh lebih berat dari baca biasa.
  Kalau kena, respons `429`. Jadi jangan panggil `/export` tiap penyaring diubah;
  panggil waktu tombol "Unduh" ditekan aja.

---

## 11. Riwayat Perubahan Data / Audit (live 27 Jul)

**Admin doang, dan baca-saja.** Nggak ada `POST`/`PUT`/`DELETE` — baris audit lahir
dari perubahan datanya sendiri, bukan dari request. Riwayat yang bisa ditulis tangan
berhenti jadi bukti.

Kenapa ini ada: ISO/IEC 17025 minta rekaman bisa ditelusuri — siapa ngubah apa,
kapan, dari nilai berapa ke berapa. Menu "Kelola Data" di desktop ngasih admin
keleluasaan kayak phpMyAdmin, dan phpMyAdmin nggak nyatet apa pun
(`arsitektur-desktop-database.md` Keputusan 4).

### `GET /api/audit-logs`

```
GET /api/audit-logs?entity_type=standards&entity_id=1&action=diubah
    &changed_by=5&dari=2026-07-01&sampai=2026-07-31&page=1
```

| Penyaring | Isi |
|---|---|
| `entity_type` | **nama TABEL**, mis. `standards`, `equipment`, `calibration_sessions` |
| `entity_id` | id baris yang diubah |
| `action` | `dibikin` · `diubah` · `dihapus` · `dipulihkan` (lain → `422`) |
| `changed_by` | id user pelakunya |
| `dari` / `sampai` | `YYYY-MM-DD`, **dua ujungnya inklusif** — aturan yang sama kayak `/laporan/kalibrasi` |

```json
{
  "data": [
    {
      "id": 812,
      "entitas": { "tipe": "standards", "id": 1 },
      "aksi": "diubah",
      "perubahan": {
        "nama": { "lama": "TH-1", "baru": "TH-1 (kalibrasi ulang)" }
      },
      "pelaku": { "id": 1, "nama": "Alex Misramto", "role": "admin" },
      "oleh_sistem": false,
      "catatan": null,
      "dicatat_pada": "2026-07-27T10:17:43Z"
    }
  ],
  "penyaring": { "entity_type": "standards", "entity_id": 1 },
  "meta": { "current_page": 1, "last_page": 1, "per_page": 25, "total": 1 }
}
```

- **`entity_type` itu nama TABEL, bukan nama kelas PHP.** Nama kelas bisa berubah
  kalau kodenya di-refactor, dan riwayat lama nggak boleh ikut basi gara-gara itu.
- **`perubahan` disusun per kolom** (`lama` → `baru`), bukan dua objek utuh yang
  harus dibandingin sendiri di layar. Yang dicari asesor "apa yang berubah", bukan
  seluruh isi baris.
- **Cuma kolom yang BERUBAH yang kecatat.** Snapshot penuh tiap update bikin
  riwayatnya nggak kebaca manusia. `updated_at` sengaja nggak ikut — dia berubah di
  setiap update, jadi kalau ikut, tiap baris punya "perubahan" palsu.
- **`aksi: "dihapus"` / `"dipulihkan"` `perubahan`-nya kosong `{}`** — yang penting
  di situ kejadiannya, bukan nilainya. Isi barisnya masih bisa dilihat dari riwayat
  `dibikin`/`diubah` sebelumnya.
- **`oleh_sistem: true` (dan `pelaku: null`)** artinya perubahannya BUKAN dari orang
  yang login — job di queue (`GenerateCertificate`), command artisan, atau seeder.
  Itu bukan data hilang; dibiarin `null` lebih jujur daripada dituduhin ke user acak.
- Urutannya **terbaru dulu**, 25 baris/halaman.

> ### `password` nggak pernah masuk riwayat
>
> Nilainya diganti `"[disensor]"`, tapi **nama kolomnya tetap kecatat** — jadi masih
> kelihatan "password diubah", tanpa nyimpen isinya. Alasannya bukan kerapian:
> `password` itu hash, dan hash yang kesimpen di tabel lain berarti satu kebocoran
> jadi dua. Sama perlakuannya buat `remember_token`.

### `GET /api/audit-logs/export` — CSV

Penyaringnya **sama persis** kayak `index`. Balikannya file CSV (`text/csv`,
`Content-Disposition: attachment`), nama `Riwayat-Perubahan-YYYY-MM-DD.csv`.

```
Waktu,Entitas,ID,Aksi,Pelaku,Role,Kolom,Nilai Lama,Nilai Baru,Catatan
2026-07-27 10:17:43,standards,1,diubah,Alex Misramto,admin,nama,TH-1,TH-1 (kalibrasi ulang),
```

- **Satu baris per KOLOM yang berubah**, bukan satu baris dengan sel berisi JSON.
  CSV yang selnya JSON nggak bisa disaring atau di-pivot di Excel — dan itu
  satu-satunya alasan orang mau CSV-nya.
- Ada **BOM UTF-8**. Tanpa itu, Excel di Windows nampilin nama PT yang ada karakter
  non-ASCII jadi kacau, dan itu yang dibaca asesor.
- Pelaku `null` ditulis `(sistem)`.
- Maksimal **10.000 baris**, di-stream (nggak numpuk di memori). Throttle `20/menit`.

### Yang perlu diketahui frontend

- **Pencatatannya OTOMATIS lewat model event**, bukan ditempel per endpoint. Jadi
  semua jalur ikut kecatat: API, panel Filament, command artisan, job di queue.
  Nggak ada yang perlu dipanggil dari sisi klien.
- **Entitas yang diaudit:** `equipment`, `customers`, `standards`, `users`,
  `calibration_sessions`, `certificates`, `folders`, `folder_files`,
  `organizations`, `rooms`, `calibration_methods`, `equipment_categories`.
- **Baris `akses_lintas_lab` (percobaan membuka data lab lain, 404) TIDAK dikirim ke admin** — hanya ke super admin
  (R2-6, 19 Nov 2026). Barisnya tetap tercatat; kalau dikirim ke admin, daftar/filter/ekspor menjadi cara menebak ID
  mana yang ada di lab lain.
- **Riwayat lab lain nggak kebaca** — di-scope `organization_id`. Ini justru tabel
  yang paling nggak boleh kebuka lebar: isinya nilai sebelum & sesudah dari seluruh
  data lab, termasuk data pelanggan dan angka kalibrasi. Itu juga alasan
  teknisi/viewer dapat `403`, bukan daftar kosong.

---

## 12. Rumus Kalibrasi Berversi (live 27 Jul — fondasi)

**Admin doang.** Salah ngetik di sini ngubah angka yang masuk sertifikat
terakreditasi — ini menu paling berbahaya di seluruh aplikasi
(`arsitektur-desktop-database.md` Keputusan 5).

> ### ⚠️ Yang UDAH ada vs yang BELUM
>
> **Udah:** pencatatan versi + stempel versi di tiap hasil hitung + validasi rentang
> berlaku. Ini fondasi ketertelusurannya, dan **inilah bagian yang bikin rumus boleh
> diubah nanti**: tanpa stempel, ngubah rumus bikin seluruh riwayat kalibrasi nggak
> bisa dipertanggungjawabkan.
>
> **Belum:** evaluator ekspresinya. Jadi ngubah versi rumus **belum ngubah cara
> ngitungnya sama sekali** — dia baru nyatet "dihitung pakai aturan versi berapa".
> `sumber: "database"` ditolak `422` selama evaluatornya belum ada, sengaja: versi
> yang tercatat "dihitung dari database" padahal angkanya tetap dari kode itu riwayat
> yang bohong, dan itu lebih berbahaya daripada fiturnya belum ada.

### `GET /api/formulas`

```json
{
  "data": [
    {
      "id": 2, "kode": "gum-ph", "nama": "Ketidakpastian GUM (jalur pH)",
      "besaran": "ph", "jumlah_versi": 1,
      "versi_berlaku": {
        "id": 2, "nomor_versi": 1, "sumber": "kode", "status": "aktif",
        "berlaku_dari": "2000-01-01", "berlaku_sampai": null,
        "parameter": { "faktor_cakupan_k": 2, "dihitung_oleh": "App\\Services\\GumCalculator" },
        "ekspresi": null, "pembuat": null, "oleh_sistem": true
      }
    }
  ]
}
```

- **Versi 1 dibikin OTOMATIS** waktu organisasinya pertama buka endpoint ini atau
  pertama nyimpen kalibrasi. Nggak ada langkah setup — lab yang udah jalan sebelum
  fitur ini ada nggak boleh dipaksa nyetel rumus dulu sebelum bisa nyimpen kalibrasi.
- **`sumber: "kode"`** artinya angkanya dihitung program (`GumCalculator`), dan
  `parameter` nyatet nilai yang beneran dipakai. Ini jujur: rumus yang sekarang jalan
  MEMANG ada di kode.
- **`berlaku_dari` versi 1 dipatok `2000-01-01`**, bukan hari ini. Kalau dipatok hari
  ini, sesi lama yang di-revisi nggak nemu versi yang berlaku di tanggalnya.
- `berlaku_sampai: null` = masih berlaku sampai sekarang.

### Arti `status` — beda dari bacaan naifnya, dan ini penting

Keputusan 5 nulis "versi lama diarsipkan". Kalau itu dibaca sebagai "statusnya jadi
`arsip`", fiturnya justru **rusak**: pencarian versi per-tanggal cuma ngambil yang
`aktif`, jadi sesi tahun lalu nggak nemu versinya lagi.

Yang nentuin versi mana berlaku buat suatu tanggal itu **rentang tanggalnya**, bukan
statusnya:

| Status | Arti |
|---|---|
| `aktif` | Bagian dari garis waktu yang sah. Versi yang udah **digantikan tetap `aktif`**, cuma `berlaku_sampai`-nya ditutup — dia masih jawaban yang BENAR buat tanggal di rentangnya |
| `draft` | Belum masuk garis waktu. Boleh ada beberapa sekaligus; admin bisa nyiapin calon sebelum milih |
| `arsip` | **Dibatalkan**, jangan dipakai buat tanggal apa pun. Buat versi yang kebikin karena salah — **bukan** buat versi yang digantikan secara wajar |

### `GET /api/formulas/{id}/versions`

Riwayat versi, terbaru dulu. Sesudah nerbitin versi 2:

```
v2: aktif  2026-08-01 → sekarang
v1: aktif  2000-01-01 → 2026-07-31
```

### `GET /api/formulas/{id}/versi-berlaku?tanggal=2024-05-26`

**Pertanyaan yang bikin fitur ini ada:** *"sesi 26 Mei dihitung pakai aturan yang
mana?"* — beda dari "aturan apa yang dipakai sekarang". `tanggal` opsional (bawaan:
hari ini). Balikannya satu objek versi, atau `null` kalau nggak ada yang berlaku.

### `POST /api/formulas/{id}/versions` — terbitin versi baru

```json
{
  "sumber": "kode",
  "berlaku_dari": "2026-08-01",
  "parameter": { "faktor_cakupan_k": 2 },
  "catatan": "Ikut IK Rev.7",
  "langsung_aktif": true
}
```

- **`langsung_aktif: true` bikin DUA hal dalam satu transaksi**: versi baru dibikin
  `aktif`, dan rentang versi sebelumnya **ditutup sehari sebelum** versi baru mulai.
  Dua langkah itu satu operasi — kalau dipisah, ada jeda di mana dua versi sama-sama
  berlaku buat satu tanggal, dan di jeda itu "sesi ini pakai versi mana" nggak punya
  jawaban.
- **Tanpa `langsung_aktif` → jadi `draft`**, dan ini yang disarankan. Keputusan 5
  minta "uji coba sebelum disimpan", dan draft yang belum masuk garis waktu itu
  tempat paling aman buat nyoba.
- `sumber: "database"` → `422` (evaluator belum ada, lihat peringatan di atas).
- Rentang yang tumpang tindih sama versi aktif lain → `422` dengan pesan yang nyebut
  versi mana yang nabrak.

### `PATCH /api/formula-versions/{id}`

Cuma `status` (→ `aktif` / `arsip`) dan `catatan`.

- **Rentang tanggalnya SENGAJA nggak bisa diubah.** Ngubah rentang versi yang udah
  dipakai berarti ngubah jawaban dari "sesi ini dihitung pakai versi apa" — secara
  retroaktif, buat sesi yang sertifikatnya udah terbit. Kalau aturannya salah,
  jalannya terbitin versi baru.
- **Versi yang udah kepakai di hasil hitung nggak bisa diarsipin** → `422`. Kalau
  diarsipin, angka yang udah terbit nggak bisa dijelasin lagi — kebalikan dari
  gunanya fitur ini.
- Ngaktifin `draft` yang rentangnya nabrak → `422`.

### Stempel di hasil hitung

`uncertainty_calculations.formula_version_id` — versi yang **menghasilkan** angka di
baris itu. Distempel dari versi yang berlaku di **tanggal kalibrasi** sesi, bukan
"yang aktif sekarang".

Bedanya bikin atau nggak: sesi 26 Mei yang di-revisi hari ini harus tetap kestempel
versi yang berlaku 26 Mei. Kalau pakai "yang aktif sekarang", angkanya dihitung
aturan lama tapi kecatat aturan baru — dan itu **lebih menyesatkan daripada nggak
distempel sama sekali**.

`null` cuma buat baris yang udah ada sebelum fitur ini dipasang. Itu jujur: versinya
beneran nggak diketahui, dan nebak lebih buruk.

> **Semua perubahan versi rumus kecatat di `audit_logs`** (§11) — Keputusan 5 minta
> itu eksplisit. Termasuk penutupan rentang versi lama, jadi satu operasi "terbitin
> versi baru" ninggalin jejak lengkap: siapa, kapan, versi mana yang ditutup.

---

## 13. Kirim Sertifikat ke Email Pelanggan (live 27 Jul)

**Admin doang.** Nutup `permintaan-endpoint-fase-2.md` §3d.

Kenapa di backend dan bukan di mobile — dua alasan dari permintaannya:
alamat pengirim harus domain lab (bukan Gmail teknisi), dan **pengirimannya wajib
tercatat buat audit**: siapa ngirim sertifikat ke siapa, kapan.

### `POST /api/certificates/{id}/kirim-email`

```json
{ "ke": ["pic@pelanggan.co.id"], "cc": ["manajer@pelanggan.co.id"] }
```

| Field | Aturan |
|---|---|
| `ke` | **wajib**, array, 1–10 alamat, format email valid |
| `cc` | opsional, array, maks 10 |

```json
{
  "message": "Sertifikat terkirim ke pic@pelanggan.co.id.",
  "data": {
    "id": 7,
    "ke": ["pic@pelanggan.co.id"],
    "cc": ["manajer@pelanggan.co.id"],
    "status": "terkirim",
    "error": null,
    "dikirim_oleh": { "id": 1, "nama": "Alex Misramto" },
    "dikirim_pada": "2026-07-27T04:31:24Z"
  }
}
```

- **PDF-nya DILAMPIRKAN**, bukan dikirim sebagai tautan unduh. Tautan ke disk privat
  butuh login dan pelanggan nggak punya akun; tautan publik berarti sertifikat bisa
  diakses siapa pun yang dapat URL-nya. Nama lampirannya `Sertifikat-{nomor}.pdf`.
- **Dikirim SINKRON**, bukan lewat queue. Admin yang mencet "Kirim" perlu tahu
  hasilnya saat itu juga — kiriman yang di-queue lalu gagal diam-diam berarti
  pelanggan nggak pernah nerima dan nggak ada yang sadar sampai ditanya. Jadi
  responsnya baru balik sesudah email-nya beneran keluar.
- Alamat yang dobel digabung otomatis.
- Throttle **`20/menit`** — ini ngirim dokumen resmi ke luar, bukan baca data.

**Status yang mungkin:**

| Kode | Kapan |
|---|---|
| `200` | Terkirim |
| `502` | **Gagal kirim** (SMTP nolak/mati). Percobaannya **tetap tercatat**, dan `data.error` bawa pesan aslinya |
| `422` | Sertifikat belum terbit · sertifikat belum punya PDF · PDF-nya raib dari penyimpanan · alamat nggak valid · lebih dari 10 alamat |
| `403` | Teknisi / viewer |
| `404` | Sertifikat lab lain |

> **`422`-nya dipisah per sebab.** "Belum terbit" dan "belum punya PDF" itu dua
> masalah beda dengan dua tindakan beda, jadi pesannya nggak digabung — pesan
> gabungan bikin admin baca "harus terbit & punya PDF, yang ini statusnya `terbit`"
> dan nyangka backend-nya ngaco.

### `GET /api/certificates/{id}/riwayat-email`

Riwayat pengiriman sertifikat itu, **terbaru dulu**. Bentuk barisnya sama kayak
`data` di atas.

- **Semua percobaan tercatat, termasuk yang GAGAL.** "Kami udah nyoba kirim tapi
  alamatnya nolak" itu justru informasi yang dicari waktu pelanggan ngaku nggak
  nerima. Kalau cuma yang sukses dicatat, riwayatnya bohong lewat kelalaian.
- **Riwayatnya tabel terpisah, bukan kolom `dikirim_pada` di sertifikat.** Kirim
  ulang itu kejadian normal (pelanggan kehilangan filenya, ganti PIC, alamatnya
  salah ketik), dan kolom tunggal cuma nyimpen yang terakhir — "kapan kita ngirim ke
  PIC yang lama" jadi nggak bisa dijawab.
- Barisnya **nggak bisa diubah** (ditolak di level model), sama alasannya kayak
  `audit_logs`.

### Soal alamat pengirim — dan kenapa `From`-nya bukan email lab

Permintaannya: *"alamat pengirim harus domain lab (bukan Gmail teknisi)."* Itu
dipenuhi lewat **`MAIL_FROM_ADDRESS` di `.env`**, yang disetel ke domain lab.

Email organisasi (`organization.email`) ditaruh di **`Reply-To`**, **bukan** `From`.
Ini bukan kelalaian: `From` yang domainnya beda dari domain yang beneran ngirim bikin
**SPF/DKIM gagal**, dan email-nya masuk spam atau ditolak server penerima. Jadi
`From` = domain pengirim yang sah, dan balasan pelanggan tetap nyampe ke lab lewat
`Reply-To`.

> ### Yang masih perlu dari sisi operasional
>
> Kodenya **selesai dan udah diuji**, termasuk lampiran PDF-nya. Yang belum: **isi
> `MAIL_*` di `.env` produksi**. Sekarang `MAIL_MAILER=log`, jadi email-nya kerender
> lengkap tapi masuk `storage/logs/laravel.log`, bukan ke internet — dan itu memang
> perilaku yang bener buat dev.
>
> Begitu SMTP-nya diisi, **nggak ada kode yang perlu diubah**. Yang perlu disetel:
>
> ```
> MAIL_MAILER=smtp
> MAIL_HOST=…
> MAIL_PORT=587
> MAIL_USERNAME=…
> MAIL_PASSWORD=…
> MAIL_FROM_ADDRESS="sertifikat@domain-lab.com"   ← WAJIB domain lab
> MAIL_FROM_NAME="PT Sidik Kalibrasi"
> ```

---

## 14. Tanda Tangan di Sertifikat (live 27 Jul)

**Admin doang.** Nutup `permintaan-endpoint-fase-2.md` §3c — bagian terakhir dari
"Pelengkap sertifikat" (logo & QR udah live duluan di §8).

Gambar tanda tangan penanggung jawab teknis, dicetak **di atas garis tanda tangan**
di footer sertifikat. Nama & jabatannya tetap dari `settings.penandatangan_nama` /
`settings.penandatangan_jabatan` yang udah ada — yang baru di sini cuma gambarnya.

> **Gambarnya disimpen di disk PRIVAT, dan itu keputusan keamanan.** Logo ada di disk
> publik karena itu identitas yang memang dipajang. Tanda tangan **nggak boleh**:
> gambar tanda tangan yang URL-nya bisa diakses siapa pun berarti siapa pun bisa
> nempelin ke dokumen palsu. Konsekuensinya buat mobile: **responsnya nggak bawa
> `tanda_tangan_url`** — nggak akan pernah ada. Yang ada cuma penanda
> `punya_tanda_tangan`, dan pratinjaunya lewat endpoint yang ngecek hak akses.

### Yang nambah di objek organisasi

Muncul di semua respons yang bawa organisasi (`GET /organization`, dst):

```json
{
  "punya_tanda_tangan": true,
  "tanda_tangan": { "geser_x_mm": -8.5, "geser_y_mm": 4, "lebar_mm": 42 }
}
```

`tanda_tangan` **selalu ada dan selalu lengkap**, walaupun gambarnya belum diunggah —
isinya nilai bawaan. Mobile nggak perlu nyiapin cabang buat `null`.

### Yang nambah di objek `sertifikat`

Muncul di `GET /calibrations/{id}` (objek `sertifikat` yang di-embed) **dan** di
respons sertifikat sendiri:

```json
"penanda_tangan": { "nama": "Alex Misramto", "jabatan": "Technical Manager" }
```

- **Nilainya BEKU dari snapshot sertifikat**, bukan dibaca live dari pengaturan
  organisasi. Ganti penandatangan di pengaturan **nggak ngubah sertifikat yang udah
  terbit** — kalau berubah, sertifikat lama bakal nampilin nama yang beda dari yang
  kecetak di PDF-nya sendiri, dan yang lihat nggak punya cara buat tahu mana yang
  bener.
- `null` kalau sertifikatnya belum terbit / belum punya snapshot.
- **Nggak ada `ttd_url`** di sini, sama alasannya kayak di atas.

### `POST /api/organization/tanda-tangan`

Multipart, field **`tanda_tangan`**.

| Field | Aturan |
|---|---|
| `tanda_tangan` | **wajib**, gambar, **PNG doang**, maks **2 MB** |

> **PNG doang — bukan PNG/JPG kayak logo.** JPG nggak punya latar transparan, jadi
> tanda tangannya kecetak sebagai **kotak putih** yang nutupin garis tanda tangan &
> nama di bawahnya. Rusaknya **sunyi**: nggak ada error, ketahuannya baru waktu ada
> yang buka PDF-nya. Jadi ditolak di pintu masuk, dan pesan `422`-nya nyebut alasannya
> — tampilkan apa adanya ke admin, jangan diganti "format tidak didukung".

Balikannya objek organisasi dengan `punya_tanda_tangan: true`. Gambar lama otomatis
kehapus — tapi **sesudah** yang baru kesimpen, biar unggahan yang gagal nggak bikin
sertifikat berikutnya terbit tanpa tanda tangan tanpa ada yang sadar.

### `GET /api/organization/tanda-tangan`

Nge-stream gambarnya (`Content-Type: image/png`) — **bukan JSON**. Ini yang dipakai
buat nampilin pratinjau di layar pengaturan & nanti di UI drag-and-drop.

Ada karena file-nya di disk privat, jadi nggak bisa dipanggil lewat URL storage.
Butuh header `Authorization` kayak endpoint lain — di Flutter berarti lewat
`Image.memory` dari respons `http`, **bukan** `Image.network`.

`404` kalau belum ada gambarnya.

### `DELETE /api/organization/tanda-tangan`

Hapus gambarnya. Sertifikat balik nyetak **garis kosong buat tanda tangan basah** —
itu state yang sah, bukan sertifikat rusak.

### `PATCH /api/organization/tanda-tangan/posisi`

Posisi & ukuran cetaknya. Semua field opsional — kirim yang berubah aja.

```json
{ "geser_x_mm": -8.5, "geser_y_mm": 4, "lebar_mm": 42 }
```

| Field | Aturan | Bawaan |
|---|---|---|
| `geser_x_mm` | numerik, **−40 … 40**. Negatif = ke kiri | `0` |
| `geser_y_mm` | numerik, **−40 … 40**. **POSITIF = NAIK** | `0` |
| `lebar_mm` | numerik, **10 … 80**. Tingginya ngikut, rasio dijaga | `35` |

- **Kirim `null`** di suatu field = balikin ke bawaan (kuncinya dibuang, bukan
  disimpen `null`).
- Setelan lain di `settings` (penandatangan, kode dokumen, ambang reminder, masa
  berlaku) **nggak keinjek** — yang dikirim digabung, bukan nimpa seluruh objek.
- Nilai di luar batas → `422`. Nilai ngawur yang masuk lewat jalur lain
  (`PUT /organization` yang nerima `settings` bebas, atau panel admin) **tetap
  dibatasin waktu dibaca**, jadi API nggak akan pernah balikin angka di luar rentang.

> **`geser_y_mm` POSITIF = NAIK.** Ini kebalikan dari koordinat layar, jadi gampang
> kebalik waktu bikin UI drag. Kalau drag ke atas malah bikin tanda tangannya turun,
> yang salah tanda di sisi UI — backend-nya udah dites buat arah ini.

> **Geserannya RELATIF ke blok tanda tangan, bukan koordinat absolut halaman.** Tinggi
> isi sertifikat berubah-ubah (jumlah titik ukur & standar beda tiap sesi), jadi blok
> tanda tangannya naik-turun. Koordinat absolut yang pas di satu sertifikat bakal
> nimpa tabel di sertifikat lain — dan itu baru ketahuan sesudah PDF-nya nyampe
> pelanggan.

### Kenapa posisinya disimpen SEKALI, bukan per sertifikat

Sertifikat yang udah terbit itu **dokumen terkendali**. Kalau posisi tanda tangan
disimpen per sertifikat, berarti sertifikat yang udah dikirim ke pelanggan bisa
diubah — dan dua orang bisa punya PDF beda dengan nomor sertifikat yang sama. Dengan
disimpen di tingkat template, admin geser **sekali** dan semua sertifikat konsisten.

Ini juga alasan tinggi blok tanda tangannya **dipatok**, nggak ikut tinggi gambar: dua
sertifikat dengan format resmi yang sama nggak boleh beda tata letak cuma gara-gara
yang satu diunggahin gambar TTD.

**Status yang mungkin** (berlaku buat keempat endpoint):

| Kode | Kapan |
|---|---|
| `200` | Beres |
| `422` | Bukan PNG · lebih dari 2 MB · nggak ada file · nilai posisi di luar batas |
| `403` | Teknisi / viewer — **nggak boleh nyentuh sama sekali**, termasuk pratinjau |
| `404` | `GET` waktu gambarnya belum ada |
| `401` | Tanpa token |

> ### Yang masih perlu dari sisi operasional
>
> Kodenya **selesai dan udah diuji** end-to-end sampai PDF-nya (22 test), pakai PNG
> placeholder. Yang belum: **file PNG tanda tangan asli + jabatan resminya** dari lab.
> Nggak ada kode yang perlu diubah waktu file aslinya masuk — admin tinggal unggah
> lewat panel atau endpoint di atas.

---

## 15. Telusuri No. Sertifikat, Arsip satu pintu, jatuh tempo (K-50-05/06/08, 16 Okt 2026)

**Telusuri No. Sertifikat** — `GET /api/sertifikat/telusuri?q=` (semua peran internal; throttle
`sertifikat-telusuri` 60/menit; izin `sertifikat.telusuri`). `q` wajib 2–100 huruf; `LIKE` pada
`nomor` (termasuk `-R<n>`), satu organisasi, teknisi hanya sesinya sendiri. `per_page` ≤ 50.
Tiap baris: `id, nomor, perusahaan, alat, merk, model, serial_number, status` (mentah),
`status_dokumen` (`berlaku|digantikan|dibatalkan|ditarik|belum_terbit`), `revisi_ke` (null =
terbitan pertama), `diterbitkan_pada`, `berlaku_sampai`, `tahap_paket` (TahapPaket, null bila
alat tak berada di paket), `pdf_url` (null bila belum terbit). Pelacakan paket
(`/pelacakan*`) tetap ada untuk serah terima fisik, tetapi pencarian nomor pindah ke sini.

**Arsip satu pintu** — struktur otomatis `PT › Tahun › Bulan (10-Oktober) › Jenis alat`. Tahun &
bulan dari `diterbitkan_pada` (sertifikat) atau `tanggal_kalibrasi` (lembar kerja); jenis alat dari
kategori alat (`Lainnya` bila kosong). Revisi `-R<n>` mendarat di folder sertifikat aslinya.
Teknisi melihat semua folder induk dari berkasnya sampai akar PT. Pintu `/arsip/*`:
`GET /arsip/perusahaan`, `GET /arsip/perusahaan/{customer}/folder`, `GET /arsip/folders/{id}`,
`GET /arsip/berkas?folder_id=`, `GET /arsip/berkas/{id}/unduh`, `PUT /arsip/berkas/{id}` (ganti
nama, admin), `PUT /arsip/berkas/{calibration}/pindah`, `PUT /arsip/folders/{id}[/pindah]`;
kirim sertifikat tetap `POST /certificates/{id}/kirim-email`. `/folders*` dan `/folder-files*`
lama MASIH ada (alias handler sama) sampai aplikasi lab selesai pindah; setelah itu dicabut
tanpa membuang data. Berkas lama: `php artisan arsip:rapikan --dry-run|--jalankan`.

**Ubah jatuh tempo** — `POST /api/equipments/{id}/jatuh-tempo` (admin & super admin; throttle
`sertifikat-ubah`; izin `alat.ubah-jatuh-tempo`), body `tanggal_jatuh_tempo` (`Y-m-d`) + `alasan`
(5–2000). Jawaban memuat `jalur`: `jadwal_alat` (200; hanya jadwal alat, tanpa sertifikat aktif
bertanggal; audit lama → baru + alasan) atau `revisi_sertifikat` (202; tanggal tercetak berubah
sehingga dibuat revisi `-R<n>` lewat `RevisiSertifikat`, `sertifikat.{id,nomor}`; jadwal alat ikut
berubah via `SinkronJadwalAlat` setelah PDF terbit). `422` bila tanggal sama / alasan kosong.
Layar pelanggan dan pengingat membaca `equipments.tanggal_jatuh_tempo` yang sama.

## 16. Dicabut: permintaan/koreksi/foto pelanggan (K-50-09, 16 Okt 2026)

Rute lab `/permintaan-pelanggan*`, `/koreksi-pelanggan*`, `/foto-pelanggan/{id}` dihapus (404),
beserta izin `permintaan.lihat|putuskan|balas` di `/me/permissions`, notifikasi lab & pelanggan
terkaitnya. Aplikasi lab: hapus menu Permintaan/Koreksi/Pusat Pelanggan. Tabel dibiarkan.
Sisi pelanggan: `kontrak-api-pelanggan.md` §6.

---

## 17. Data Acuan (baca) — Studio Data Acuan P1 (8 Okt 2026)

Data acuan = lapis 1 olah data (tabel balok ukur, pita CMC, konstanta metode) yang
dulu cuma ada di `database/data/*.json`, sekarang berversi di database. Rancangan
lengkapnya `docs/studio-data-acuan/` (02-SRS FR-01/03/04/11/21/28, 03-SDD §3).
Hari ini baru **Micrometer** yang punya paket.

**BACA saja.** Satu izin, `data-acuan.lihat` (muncul di `GET /api/me/permissions`),
dan semua role lab memilikinya. Izin tulis (`sunting`/`impor`/`ajukan`/`sahkan`)
belum lahir — rute tulisnya belum ada.

| Siapa | Yang dilihat |
|---|---|
| admin, viewer, super admin | semua paket & semua versi lab sendiri, banding, riwayat sel |
| teknisi | paket + versi **`aktif`** saja. Versi lain → `404` (bukan `403`: 403 mengakui drafnya ada). Daftar/detail paket TANPA `jumlah_draf`/`jumlah_diajukan`/`versi_terjadwal` (kuncinya tidak dikirim, bukan `null`). Banding & riwayat sel → `404` |
| organisasi lain | `404` di semua rute ber-parameter. Paket dicari per lab pemanggil + kode profil, jadi `paket/micrometer` selalu paket lab SENDIRI |

Penyembunyian tombol di aplikasi cuma kenyamanan — aturan di atas ditegakkan server.

> **Angka dikirim apa adanya, tipe ikut.** Respons rute `/data-acuan/*` di-encode
> dengan `JSON_PRESERVE_ZERO_FRACTION`: `20.0` tetap `20.0`, `200` tetap `200`. Isi
> kanonik membedakan keduanya (tipe itu sampai ke calculator), jadi klien yang
> mengkanonikkan ulang `isi` yang diterimanya mendapat `isi_sha256` yang sama.
> Jangan dibulatkan di klien selain untuk tampilan.

### `GET /api/data-acuan/paket` — daftar paket (FR-01)

```json
{
  "data": [
    {
      "kode": "micrometer", "nama": "Micrometer", "skema_versi": 1, "diimpor": true,
      "versi_aktif": { "id": 12, "nomor": 1, "status": "aktif", "berlaku_mulai": "2024-01-01",
                       "berlaku_sampai": null, "sha256": "ba1fa153…f585" },
      "versi_terjadwal": [],
      "jumlah_draf": 0,
      "jumlah_diajukan": 0
    }
  ]
}
```

- `versi_aktif` = versi `data` yang **berlaku hari ini** (aturan sama dengan
  `berlaku` di bawah), atau `null`.
- Profil yang punya skema tapi lab ini belum mengimpornya ikut tampil dengan
  `diimpor: false`, `versi_aktif: null` — tampilkan abu-abu "belum diimpor".
- `versi_terjadwal`, `jumlah_draf`, dan `jumlah_diajukan` (versi `data`) **tidak dikirim ke teknisi**.
- `jumlah_draf` & `jumlah_diajukan` (9 Des 2026) dihitung SEMUA paket dalam satu query, jadi klien tidak perlu memanggil
  `/paket/{kode}/alur` per paket cuma untuk badge. Paket yang belum diimpor membawa `0`. Penambahan kunci saja (aditif).

### `GET /api/data-acuan/paket/{kode}` — detail paket

Bentuk sama dengan satu baris daftar, plus `skema` (lembar & kolom dari
`skemaAcuan()` profil — label, satuan, tipe, `asal` sel master, `perlu_konfirmasi`)
dan, selain teknisi, `jumlah_diajukan`. Kode yang tidak dimiliki lab ini → `404`.

### `GET /api/data-acuan/paket/{kode}/berlaku?tanggal=2025-05-02&jenis=data` (FR-04)

"Sesi bertanggal X dihitung pakai versi data acuan yang mana?" — versi berstatus
`aktif`/`pensiun` yang rentangnya memuat tanggal itu (inklusif), **tanpa** jatuh ke
versi aktif hari ini.

```json
{ "data": { "id": 12, "paket": "micrometer", "jenis": "data", "nomor": 1, "status": "aktif",
            "berlaku_mulai": "2024-01-01", "berlaku_sampai": null, "isi_sha256": "ba1f…", "…": "…" },
  "alasan": null }
```

Tidak ada → `{"data": null, "alasan": "Tanggal 2023-12-31 sebelum versi data pertama berlaku (2024-01-01)."}`.
`tanggal` wajib `YYYY-MM-DD`; `jenis` opsional `data` (bawaan) | `bentuk` → selain itu `422`.

**Teknisi** cuma melihat versi `aktif`. Tanggal yang jatuh di versi `pensiun`, tanggal
sebelum versi pertama, dan jenis yang belum punya versi dijawab SAMA:
`{"data": null, "alasan": "Tidak ada versi aktif yang berlaku pada tanggal itu."}` — tanpa
status dan tanpa tanggal versi non-aktif, jadi ketiganya tidak bisa dibedakan dari sisi
teknisi. Alasan rinci (contoh di atas) hanya untuk admin, viewer, super admin. Klien
cukup menampilkan `alasan` apa adanya; jangan mengurainya.

### `GET /api/data-acuan/paket/{kode}/versi` — garis waktu (FR-28)

List versi (tanpa `isi`), urut `jenis` lalu `nomor`. Teknisi: yang `aktif` saja.

### `GET /api/data-acuan/versi/{versi}` — satu versi + isi

Metadata (`id, paket, jenis, nomor, status, skema_versi, dasar_versi_id,
berlaku_mulai, berlaku_sampai, isi_sha256, alasan, rujukan, catatan_keputusan,
dibuat_oleh, diajukan_oleh, diajukan_pada, disahkan_oleh, disahkan_pada,
ditolak_oleh, ditolak_pada, lock_versi, created_at, updated_at`) + `isi` = dokumen
kanonik terurai (objek tetap objek). `*_oleh` masih **id user**. `isi_sha256: null`
= draf yang isinya belum dikunci. Teknisi + versi bukan `aktif` → `404`.

### `GET /api/data-acuan/versi/{versi}/banding/{pembanding}` — banding (FR-11)

`{versi}` = lama, `{pembanding}` = baru. Bukan untuk teknisi (`404`).

```json
{
  "data": {
    "paket": "micrometer", "skema_versi": 1,
    "lama": { "id": 12, "nomor": 1, "…": "…" }, "baru": { "id": 15, "nomor": 2, "…": "…" },
    "lembar": [
      { "kode": "balok_ukur", "label": "Balok ukur — nilai terkoreksi",
        "sel_berubah": [
          { "lembar": "balok_ukur", "kunci": "19.0", "kolom": "nilai_terkoreksi_mm",
            "lama": 19.00011, "baru": 19.00211,
            "selisih_absolut": 0.0019999999999988916, "selisih_relatif": 0.00010526254847992415 }
        ],
        "baris_tambah": [], "baris_hapus": [] }
    ],
    "ringkasan": { "lembar_berubah": 1, "sel_berubah": 1, "baris_tambah": 0, "baris_hapus": 0 }
  }
}
```

- `lembar` memuat SEMUA lembar skema (yang tidak berubah: list kosong).
- `selisih_absolut` = `baru − lama` (**bertanda**), `selisih_relatif` = selisih ÷ |lama|
  (`null` kalau lama nol). Presisi penuh float apa adanya — contoh di atas memang
  `0.0019999999999988916`, bukan `0.002`; format tampilan urusan klien. Dua kunci
  ini hanya ada kalau lama & baru sama-sama angka. Angka di contoh ini angka uji.
- `baris_tambah`/`baris_hapus`: `[{kunci, sel: {kolom: nilai}}]`.
- `422 {message, kode}`: `versi_beda_paket`, `versi_beda_jenis`, `jenis_belum_didukung`
  (versi `bentuk`), `skema_tidak_ada`.

**Kunci baris** (dipakai juga di rute riwayat): lembar `objek` → `0`; lembar `baris`
→ kunci objeknya (`1.0`, `101.6`, `200`); lembar `daftar` → nilai kolom kunci
(`A`), atau posisi mulai `0` kalau tanpa kunci; jalur ber-`*` diberi awalan elemen
induk dengan `:` — titik pra-cetak varian ke-2 baris ke-4 = `1:3`.

### `GET /api/data-acuan/versi/{versi}/sel/{lembar}/{kunci}/{kolom}/riwayat` (FR-03, FR-28)

Bukan untuk teknisi (`404`). `lembar`/`kolom` di luar skema → `404`; kunci yang tidak
ada di versi mana pun → `200` dengan `ada: false`.

```json
{
  "data": {
    "paket": "micrometer", "versi": { "id": 15, "nomor": 2, "…": "…" },
    "lembar": "balok_ukur", "kunci": "19.0",
    "kolom": { "kode": "nilai_terkoreksi_mm", "label": "Nilai terkoreksi", "tipe": "desimal",
               "satuan": "mm", "asal": "Standar_GB!R10:R132", "perlu_konfirmasi": false },
    "ada": true, "nilai": 19.00211,
    "riwayat": [
      { "versi": { "id": 12, "nomor": 1, "…": "…" }, "ada": true, "nilai": 19.00011 },
      { "versi": { "id": 15, "nomor": 2, "…": "…" }, "ada": true, "nilai": 19.00211 }
    ],
    "suntingan": [
      { "id": 7, "paket_acuan_versi_id": 15, "nomor_versi": 2, "nilai_lama": "19.00011",
        "nilai_baru": "19.00211", "sumber": "ketik", "alasan": "…",
        "user": { "id": 3, "nama": "…" }, "created_at": "2026-10-08T10:00:00+07:00" }
    ]
  }
}
```

`riwayat` = semua versi paket berjenis sama, urut nomor (termasuk draf).

### Field baru di endpoint lama (tambahan saja — field lama tidak berubah)

**`GET /api/calibrations/lembar-kerja`** (FR-21):

```json
{ "data": { "…": "…", "versi_acuan": { "paket": "micrometer",
                                       "data": { "nomor": 1, "sha256": "ba1f…" },
                                       "bentuk": null } } }
```

- `versi_acuan` **selalu ada**; `null` untuk profil yang data acuannya belum
  berversi (hari ini semua selain Micrometer).
- `data` = versi yang berlaku **hari ini** di lab pemanggil, atau `null` kalau server
  masih membaca berkas JSON (`DATA_ACUAN_SUMBER=json`, bawaan) atau belum ada versi
  berlaku. Lembarnya dibangun DI DALAM versi itu, jadi nominal titik pra-cetak di
  layar berasal dari versi yang sama dengan yang menghitung sesinya.
- `bentuk` (versi bentuk lembar, lapis 3) masih `null` — lahir di P6.
- Header **`ETag`** = `"` + sha256 badan JSON final + `"`, `Cache-Control: private,
  no-cache`. Kirim `If-None-Match: <ETag>` → **`304` tanpa badan** kalau tidak ada
  yang berubah (versi acuan, peran, alat, pengulangan, isi master yang tercetak).
  ETag lain → `200` badan penuh.

**`GET /api/calibrations/{id}/perhitungan`** (kunci tingkat atas), **`GET
/api/calibrations/{id}/validasi`** (di samping `valid/boleh_terbit/temuan/ringkasan`),
dan **snapshot sertifikat** (kunci tingkat atas; `snapshot.versi` TETAP `1`):

```json
"paket_acuan_versi": { "nomor": 1, "sha256": "ba1f…", "paket": "micrometer" }
```

Dibaca dari **stempel** hasil tersimpan (`uncertainty_calculations.paket_acuan_versi_id`)
— bukan dicari ulang dari tanggal. Tanpa stempel = hasilnya tanpa stempel (sesi dihitung
dari berkas JSON, sesi lama) atau stempelnya **tidak seragam** antar titik.

- **Perhitungan & validasi:** kuncinya **selalu ada**; tanpa stempel → `null`.
- **Snapshot sertifikat:** kuncinya **hanya ada bila hasilnya berstempel**. Tanpa stempel
  kuncinya TIDAK ADA (bukan `null`) — sama persis dengan snapshot yang terbit sebelum
  fitur ini, jadi `sertifikat:bangun-ulang` tidak menilai sertifikat lama "berubah" lalu
  menulis ulang snapshot, `validasi`, dan PDF-nya. Pembaca: kunci tidak ada = `null`
  (`snapshot['paket_acuan_versi'] ?? null`). Snapshot membekukannya saat terbit.

**Status yang mungkin** (rute `/data-acuan/*`):

| Kode | Kapan |
|---|---|
| `200` | Beres (termasuk `berlaku` tanpa versi → `data: null` + `alasan`) |
| `404` | Paket/versi bukan milik lab ini · teknisi membuka versi non-aktif, banding, atau riwayat · lembar/kolom di luar skema |
| `422` | Query `berlaku` salah · banding dua versi beda paket/jenis |
| `401` | Tanpa token |

---

## 18. Studio Workbook — "Workbook Alat", mode Asli Excel baca-saja (S1b, 13 Okt 2026)

Workbook master tiap alat ditampilkan persis Excel (nama & urutan sheet, alamat sel, nilai,
rumus, format, merge, lebar, freeze) untuk dilihat dan dicocokkan. Keputusan K-49-08..12
(`docs/permintaan-user-7.md` §49), rancangan `docs/sidik-studio/03-SDD.md` §4.6 + ADR-49-10.
Isinya diimpor server lewat `php artisan studio:impor-workbook` (CSV di repo atau `.xlsm`
ber-sandi); **tidak ada endpoint tulis, unggah, atau unduh berkas asli** di tahap ini.

**Izin:** `workbook.lihat` (muncul di `GET /api/me/permissions`) — admin, teknisi, viewer; super
admin membaca lewat aturan baca (lab sendiri saja). Pelanggan `403`, tanpa token `401`.
Workbook lab lain dan lembar yang bukan milik workbook di URL → `404`. Throttle `studio-baca`
300/menit per pengguna. Angka dikirim dengan tipenya (`JSON_PRESERVE_ZERO_FRACTION`: `60.0`
tetap `60.0`); jangan dibulatkan di klien selain untuk tampilan.

**Sheet DATABASE / SERTIFIKAT** (+ `SERTIFIKAT (2)`, `SERTIFIKAT STYLE n`, `Certificate (n)`,
`konsep`) — **berubah 13 Okt 2026 (K-49-12, format kanonik 3):** isinya DIIMPOR dan dikirim
apa adanya seperti sheet lain (`dikecualikan: false`, `alasan_dikecualikan: null`). Lembarnya
hanya ditandai `tautan_tabel` (`customers` / `certificates`) — tampilkan sebagai keterangan
"lembar ini juga ada di tabel X", bukan sebagai pengganti grid. Isi itu terkurung organisasi
(lab lain `404`). Baris lama format 1-2 bisa masih ber-`dikecualikan: true` + `sel: []` sampai
diimpor ulang; tangani keduanya.

**Satu master aktif per jenis (K-49-13, keputusan pemilik 15 Okt 2026).** Studio hanya memuat
master asli; olah data/pekerjaan tidak pernah masuk. Tiap workbook punya `kunci_jenis`
(`{keluarga|kode_profil}:{varian}`, mis. `micrometer:micrometer-0-25mm`; varian beda rentang/
standar = jenis berbeda: Micrometer 0-25 ≠ 25-50, Timbangan gram ≠ kg ≠ substitusi, Enclosure
Constant-Yokogawa ≠ Recorder). Impor master baru untuk jenis yang sama MENGGANTI yang aktif; yang
lama jadi **riwayat** — tersembunyi dari daftar, tetap bisa dibuka (detail, lembar, gambar,
hitung) lewat id-nya atau `…/riwayat`. Workbook yang **diarsipkan** (dikeluarkan dari Studio)
dijawab `404` di semua rute Studio; barisnya tidak dihapus.

### `GET /api/studio/workbook?kode_profil=micrometer&cari=volumetric`

**Hanya master AKTIF** (K-49-13; riwayat lewat `GET …/{workbook}/riwayat`). Filter opsional:
`kode_profil` (persis), `cari` (bagian `nama`). Urut: **`xlsm` dulu**, lalu `nama` (tahap A,
13 Okt 2026).

```json
{ "data": [ {
  "id": 14, "nama": "Master_Olah_Data_Micrometer_0-25mm",
  "kode_profil": "micrometer", "keluarga": null,
  "sumber": "csv", "sha256": "3f0c…", "ukuran": 48213, "jumlah_lembar": 8,
  "berkas_asli_tersimpan": false, "berkas_asli_terenkripsi": null,
  "ada_versi_xlsm": true, "versi_xlsm_id": 61,
  "kunci_jenis": "micrometer:micrometer-0-25mm", "aktif": true, "status": "aktif",
  "versi": 2, "digantikan_oleh_id": null, "jumlah_riwayat": 1,
  "diimpor_pada": "2026-10-13T08:12:30+00:00"
} ] }
```

- **Field jenis (K-49-13, 15 Okt 2026; juga di detail & riwayat; tambahan — klien lama tidak
  terpengaruh):**

  | Field | Bentuk | Arti |
  |---|---|---|
  | `kunci_jenis` | string | jenis/varian master; kelompok "satu aktif" |
  | `aktif` | bool | master aktif jenisnya (selalu `true` di daftar) |
  | `utama` | bool | (11 Des 2026) workbook UTAMA jenis alatnya: satu per `grup`; yang lain = "versi lain", tidak dihapus |
  | `grup` | string | jenis alat = bagian `kunci_jenis` sebelum ":" |
  | `status` | `aktif` \| `riwayat` | arsip tidak pernah dikirim (404) |
  | `versi` | int ≥ 1 | urutan impor di dalam jenis (1 = paling awal). Master aktif BIASANYA versi terbesar, tetapi admin bisa mengaktifkan versi lama — jangan menyimpulkan "aktif" dari angka ini |
  | `digantikan_oleh_id` | int \| null | riwayat → id workbook yang menggantikannya |
  | `jumlah_riwayat` | int | jumlah versi lama (riwayat, tanpa arsip) di jenis yang sama — tampilkan tombol "Riwayat (n)" bila > 0 |

- `GET /api/studio/workbook` juga mengirim `kelompok`: `[{grup, utama_id, lain_ids[]}]` (satu baris per jenis alat).
  `POST /api/studio/workbook/{id}/utama` `{alasan}` (super_admin + token `studio`, `alasan` 3–500 huruf, tercatat di
  `audit_logs`) menjadikan workbook aktif itu utama jenisnya; utama lama jadi versi lain. Riwayat/arsip → 422/404.
  Impor aktif terbaru otomatis jadi utama; `studio:tetapkan-utama [--kering] [--pilih=jenis=potongan-nama]` menata ulang.

- `kode_profil: null` + `keluarga` terisi = satu workbook melayani beberapa profil
  (`volumetric_fixed`, `volumetric_graduated`, `enclosure`, `piston_volume`,
  `tekanan_druck`) atau pemetaannya masih pertanyaan lab (`volumetric`). Kelompokkan daftar
  dengan `keluarga ?? kode_profil`.
- `sumber`: `csv` (ekspor di repo; nilai, rumus hanya di sebagian folder, tanpa format/gaya/tata
  letak) atau `xlsm` (berkas asli: rumus + format + gaya + tata letak).
- `berkas_asli_tersimpan`: `.xlsm` asli tersimpan di server apa adanya (K-49-11). Belum ada
  rute unduhnya.
- `berkas_asli_terenkripsi` (13 Okt 2026, tinjau S1b #5): `true` = berkas asli yang tersimpan
  masih terenkripsi; `false` = sumber `.xlsm`-nya ZIP polos (tidak bersandi) dan disimpan apa
  adanya — tampilkan sebagai peringatan, jangan sebagai "terenkripsi"; `null` = tidak ada berkas
  asli (`sumber: csv`). Klien lama yang tidak membacanya tidak terpengaruh (field tambahan).
- `versi_xlsm_id` / `ada_versi_xlsm` (tahap A, 13 Okt 2026; juga di detail): id workbook
  `xlsm` yang sebaiknya dibuka untuk baris ini. Baris `xlsm` → id-nya sendiri. Baris `csv` →
  id versi `.xlsm` setara di lab yang sama (nama sama bila `_`/spasi/tanda baca diabaikan, atau
  `keluarga ?? kode_profil` sama dan nama yang satu akhiran nama yang lain; beberapa → yang
  terbaru), atau `null`. `ada_versi_xlsm = versi_xlsm_id != null`. Sesudah `.xlsm` diimpor, baris
  csv setara TETAP ada (sumber berbeda); klien yang ingin "persis Excel" membuka `versi_xlsm_id`
  — jangan menyalin aturan pencocokan ke klien.

### `GET /api/studio/workbook/{workbook}` — meta + daftar lembar TANPA sel

```json
{ "data": {
  "id": 14, "nama": "…", "kode_profil": "micrometer", "keluarga": null, "sumber": "xlsm",
  "sha256": "…", "ukuran": 912384, "jumlah_lembar": 8, "berkas_asli_tersimpan": true,
  "berkas_asli_terenkripsi": true, "diimpor_pada": "…", "catatan": "…",
  "boleh_edit_sel_terkunci": false,
  "lembar": [
    { "id": 101, "urutan": 1, "nama": "INPUT DATA", "tersembunyi": "tidak",
      "dikecualikan": false, "alasan_dikecualikan": null, "tautan_tabel": null,
      "jumlah_baris": 42, "jumlah_kolom": 26, "jumlah_sel": 312, "jumlah_rumus": 40,
      "tata_letak": {
        "merge": ["A5:C5"],
        "lebar_kolom": { "B": 20.0 },
        "tinggi_baris": { "3": 30.0 },
        "kolom_tersembunyi": ["E"], "baris_tersembunyi": [4],
        "lebar_kolom_bawaan": 12.5, "tinggi_baris_bawaan": 18.0, "lebar_perkiraan": false,
        "freeze": "B3", "garis_kisi": false, "zoom": 85, "jumlah_komentar": 1,
        "dilindungi": true, "sel_tidak_terkunci": ["B2:B3", "E5:E1048576"] } },
    { "id": 102, "urutan": 2, "nama": "DATABASE", "tersembunyi": "tidak",
      "dikecualikan": false, "alasan_dikecualikan": null,
      "tautan_tabel": "customers", "jumlah_baris": 120, "jumlah_kolom": 30,
      "jumlah_sel": 2400, "jumlah_rumus": 0,
      "tata_letak": { "merge": [], "lebar_kolom": { "A": 9.140625 }, "tinggi_baris": {}, "freeze": null, "…": "…" } }
  ] } }
```

- `tersembunyi`: `tidak` | `hidden` | `veryHidden` (status sheet Excel; csv selalu `tidak`).
- `urutan` xlsm = urutan sheet Excel. csv tidak menyimpan urutan sheet: `INPUT DATA` dulu, lalu
  nama berkas urut alami tanpa peka huruf.
- `tata_letak` selalu berbentuk sama (semua kunci di bawah selalu ada; baris lama yang
  kehilangan kunci diisi nilai bawaan kolom "csv"). Bentuknya kontrak mobile
  `TataLetakLembar.fromJson` (diubah 13 Okt 2026, tinjau S1b #1 → format kanonik 2; tahap A →
  format kanonik 3, sha256 csv ikut berubah):

  | Kunci | Bentuk | Arti | csv |
  |---|---|---|---|
  | `lebar_kolom` | **objek** huruf kolom → angka, `{"B": 20.0}`; kosong `{}` | lebar kolom dalam satuan lebar kolom Excel (karakter, termasuk ruang tepi — Calibri 11: `9.140625` = 64 px) | PERKIRAAN (lihat `lebar_perkiraan`) |
  | `tinggi_baris` | **objek** nomor baris (kunci string) → angka, `{"3": 30.0}`; kosong `{}` | tinggi baris dalam poin | `{}` |
  | `merge` | list `"A1:C1"` | sel gabungan | `[]` |
  | `kolom_tersembunyi` | list huruf kolom | | `[]` |
  | `baris_tersembunyi` | list int (1-basis) | | `[]` |
  | `lebar_kolom_bawaan` | angka \| `null` | lebar kolom yang tidak ada di `lebar_kolom` (satuan sama). xlsm: `defaultColWidth` sheet, bila tidak ada → lebar bawaan font bawaan workbook (Calibri 11 → `9.140625`) | `null` |
  | `tinggi_baris_bawaan` | angka \| `null` | tinggi baris yang tidak ada di `tinggi_baris` (poin). xlsm: `defaultRowHeight` kustom sheet, bila tidak ada → tinggi bawaan font (Calibri 11 → `15.0`) | `null` |
  | `lebar_perkiraan` | bool | `true` = `lebar_kolom` BUKAN dari Excel, melainkan perkiraan server: panjang teks terpanjang di kolom (huruf, per baris) + 1, dibatasi 4..60; kolom tanpa sel tidak dicantumkan | `true` |
  | `freeze` | `"B4"` \| `null` | sel kiri-atas area yang TIDAK beku (`B4` = baris 1–3 & kolom A beku). xlsm: dari `xSplit`/`ySplit` pane beku, tidak terpengaruh posisi gulir saat master disimpan | `null` |
  | `garis_kisi` | bool | garis kisi sheet tampil (`showGridLines`) | `true` |
  | `zoom` | int \| `null` | persen zoom sheet bila bukan 100 | `null` |
  | `jumlah_komentar` | int | tambahan; boleh diabaikan | `0` |
  | `dilindungi` | bool | **format 5 (K-49-15, 15 Okt 2026):** sheet dilindungi di Excel (`Protect Sheet`). Baris lama tanpa kunci → `false` | `false` |
  | `sel_tidak_terkunci` | list rentang A1 (`"B2:B3"`, `"F2"`, `"E5:E1048576"`, `"G8:XFD8"`) | **format 5:** himpunan sel yang TIDAK terkunci, hanya diisi bila `dilindungi`; rentang boleh tumpang tindih. **Sel terkunci ⇔ `dilindungi` DAN tidak ada rentang yang memuatnya** — juga untuk sel kosong yang tidak dikirim di `sel`. Lihat "Proteksi lembar" di Tahap C | `[]` |

  Peta kosong selalu dikirim sebagai objek JSON `{}`, tidak pernah `[]`.

- `boleh_edit_sel_terkunci` (detail saja, K-49-15, 15 Okt 2026): `true` = pemanggil boleh
  menyunting sel terkunci di lembar yang dilindungi (saat ini hanya `super_admin`). Dari server —
  jangan disimpulkan dari peran di klien.

### `GET /api/studio/workbook/{workbook}/riwayat` — semua versi jenis yang sama (K-49-13)

Baca saja, izin & throttle sama dengan detail. `{workbook}` boleh versi mana pun di jenis itu.
Memuat master aktif + semua riwayat (tanpa arsip): **master aktif dulu, lalu riwayat dengan versi
terbesar dulu** (diubah 15 Okt 2026, tinjau C-3 #3 — dulu murni versi terbesar dulu, sehingga
master aktif versi lama muncul di tengah); tiap baris berbentuk sama dengan baris daftar. Lab
lain / arsip → `404`.

**Lama/baru diputuskan dari `status` dan `digantikan_oleh_id`, BUKAN dari `versi`.** `versi` =
urutan impor di dalam jenis dan tidak pernah dinomori ulang; admin bisa mengaktifkan versi lama
(`studio:rapikan-workbook --aktifkan`), jadi master aktif bisa ber-`versi` lebih kecil dari
riwayatnya. Tampilkan "aktif" hanya untuk `status: "aktif"`, dan penanda "digantikan #id" dari
`digantikan_oleh_id`.

**`id` bisa berganti sesudah ekstrak ulang.** `studio:impor-workbook --ganti` (dipakai sesudah
format kanonik naik) membuat baris BARU yang mewarisi jenis, status, versi, dan penunjuk riwayat,
lalu baris lama dihapus — `id` lama dijawab `404` di semua rute Studio. Klien yang menyimpan `id`
(tab terbuka, riwayat navigasi, simulasi `/hitung`) memperlakukan `404` sebagai "muat ulang daftar"
dan mencari kembali lewat `kunci_jenis`, bukan sebagai galat fatal.

```json
{ "data": [
  { "id": 139, "nama": "1. 1 Anak Timbangan F1 …", "sumber": "xlsm", "status": "aktif",
    "aktif": true, "versi": 2, "digantikan_oleh_id": null, "jumlah_riwayat": 1, "…": "…" },
  { "id": 102, "nama": "1__1_Anak_Timbangan_F1_…", "sumber": "csv", "status": "riwayat",
    "aktif": false, "versi": 1, "digantikan_oleh_id": 139, "jumlah_riwayat": 1, "…": "…" }
], "kunci_jenis": "anak_timbangan:anak-timbangan-f1-1mg-500-g-202501022-imp" }
```

Detail (`GET …/{workbook}`) baris riwayat tetap `200` dengan `status: "riwayat"` — tampilkan
penanda "Versi lama — digantikan #`digantikan_oleh_id`" di atas grid.

### `GET /api/studio/workbook/{workbook}/lembar/{lembar}?baris_dari=1&baris_sampai=200`

Sel dalam rentang baris inklusif (1-basis). `baris_dari` bawaan `1`; `baris_sampai` bila tidak
dikirim = `baris_dari + 199` (200 baris mulai `baris_dari`, jadi `?baris_dari=300` → `300..499`).
Rentang lebih dari **500 baris dipangkas** ke 500 dan `baris_sampai` di jawaban menyebut batas
yang dipakai. `baris_sampai < baris_dari` atau bukan bilangan ≥ 1 → `422`.

```json
{ "data": {
  "sel": [
    { "a": "C2", "b": 2, "f": "0.000", "g": null, "k": 3, "n": 3.0,
      "r": "=B2*2", "s": "3.000", "t": "f" },
    { "a": "A1", "b": 1, "f": null, "g": { "isi": "#FFFF00", "tebal": true }, "k": 1, "n": null,
      "r": null, "s": "Judul", "t": "s" },
    { "a": "F6", "b": 6, "f": null, "k": 6, "n": null, "r": null, "s": "", "t": "kosong",
      "g": { "border": { "atas": "thin", "bawah": "thin", "kanan": "thin", "kiri": "thin" } } }
  ],
  "baris_dari": 1, "baris_sampai": 200, "jumlah_baris": 42 } }
```

| Kunci | Arti |
|---|---|
| `a` | alamat A1 |
| `b`, `k` | baris & kolom, 1-basis (kolom A = 1) |
| `t` | `n` angka · `s` teks · `b` boolean · `e` galat (`#REF!`…) · `f` rumus (nilai cache di `n`/`s`) · `kosong` sel tanpa nilai yang disimpan karena ber-`isi` atau ber-`border` (yang digambar Excel walau kosong; gaya huruf/perataan saja tidak) |
| `n` | angka (float) bila nilainya numerik, selain itu `null`. Tidak pernah dibulatkan |
| `s` | teks tampil. csv: teks sel apa adanya. xlsm: nilai cache diformat dengan `f` — server TIDAK menghitung ulang rumus |
| `r` | rumus dengan `=` di depan seperti bilah rumus Excel; rumus larik `{=…}`; `null` = konstan |
| `f` | number format Excel, `null` = General (csv selalu `null`) |
| `g` | gaya ringkas, hanya kunci yang bukan bawaan (kontrak mobile `GayaSel.fromJson`, diubah 13 Okt 2026, tinjau S1b #2): `tebal` `true`, `miring` `true`, `isi` warna isi `"#RRGGBB"`, `teks` warna teks `"#RRGGBB"` (hitam bawaan tidak dikirim), `rata` perataan horizontal Excel apa adanya (`left`, `center`, `right`, `fill`, `justify`, `centerContinuous`, `distributed`; `general` tidak dikirim), `border` objek per sisi `{"atas","kanan","bawah","kiri"}` → gaya garis Excel (`thin`, `medium`, `thick`, `double`, `dashed`, `dotted`, `hair`, …), hanya sisi yang bergaris. **Tahap A (format 3):** `vertikal` perataan vertikal Excel apa adanya (`top`, `center`, `justify`, `distributed`) — **tanpa kunci = `bottom`** (bawaan Excel), `bungkus` `true` (wrap text), `ukuran` ukuran font dalam poin (float, mis. `8.0`) bila beda dari font bawaan workbook, `font` nama font bila beda dari font bawaan workbook (tanpa kunci = font bawaan, umumnya Calibri 11). `null` = tanpa gaya (csv selalu `null`) |

Sel kosong tidak dikirim (kecuali `t: "kosong"` di atas). Urutan: baris, lalu kolom. Kunci
objek sel terurut alfabet (bentuk kanonik server). Lembar lama ber-`dikecualikan: true`
(format 1-2) → `sel: []` dan `jumlah_baris: 0`, berapa pun rentangnya.

**Status yang mungkin** (rute `/studio/workbook/*`):

| Kode | Kapan |
|---|---|
| `200` | Beres |
| `404` | Workbook bukan milik lab ini · lembar bukan milik workbook di URL · id tidak ada |
| `422` | `baris_dari`/`baris_sampai` salah |
| `403` | Peran bukan orang lab (pelanggan) |
| `401` | Tanpa token |
| `429` | Lewat jatah `studio-baca` |
| `426` | `{"kode":"klien_kedaluwarsa","message":"…","versi_minimum":"x.y.z"}` — lihat di bawah |

### Tahap C (14 Okt 2026) — Lembar Hitung "persis Excel", gambar, conditional formatting

**Impor:** `studio:impor-workbook --xlsm=<berkas|folder> --oleh=<id|email>` menerima `.xlsm` DAN
`.xlsx`. `--oleh` (orang lab di organisasi tujuan) WAJIB kecuali `--kering` — sejak 15 Okt 2026
(tinjau C-3 #2), sama dengan `studio:rapikan-workbook`: jejak audit perubahan master selalu punya
pelaku. Sandi
hanya ditanya bila ada berkas bersandi. Berkas tanpa sandi disimpan terenkripsi kunci aplikasi
(`*.enc`, `berkas_asli_terenkripsi: false` tetap berarti "sumbernya tanpa sandi"; K-49-15
mencatatnya sebagai keputusan, membalik "apa adanya" K-49-11 untuk berkas tanpa sandi). Format
kanonik naik ke **4** (`tata_letak` + `gambar`, `cf`, `cf_gaya_dasar`), lalu **5** (15 Okt 2026,
K-49-15: `tata_letak` + `dilindungi`, `sel_tidak_terkunci`) — master lama perlu diimpor ulang
(`--ganti`) untuk mendapat proteksinya; sampai itu lembarnya `dilindungi: false`.

**Lembar (resource yang sudah ada):** `tersembunyi` SUDAH ada sejak S1b sebagai string
`"tidak" | "hidden" | "veryHidden"` (bukan bool — klien mobile sudah mengurainya begitu).
`tata_letak.gambar`: `[{"id":"<32 hex>","dari":{"kolom":"E","baris":2,"dx":3,"dy":4},"lebar":px,
"tinggi":px,"jenis":"png"|"jpeg"|"lain"(+"ekstensi":"emf"…)}]` — id = sha256 gambar (gambar sama
di banyak tempat = id sama). `tata_letak.cf` / `cf_gaya_dasar`: aturan conditional formatting &
gaya sebelum CF — klien TIDAK perlu membacanya; `g` sel sudah memuat hasil CF (impor: dari nilai
cache Excel; `/hitung`: dari nilai baru). Didukung `cellIs` (semua operator, pembanding literal),
`containsText`/`notContainsText`/`beginsWith`/`endsWith`, `containsBlanks`/`notContainsBlanks`,
`containsErrors`/`notContainsErrors`; efek ke `g.isi`, `g.teks`, `g.tebal`, `g.miring`.
`iconSet`/`dataBar`/`colorScale`/`expression` tercatat `didukung:false`, tidak mengubah `g`.

#### `GET /api/studio/workbook/{workbook}/gambar/{id}`

Byte gambar (`image/png` / `image/jpeg`, `Cache-Control: private, max-age=86400`). Jenis lain →
`415 {"kode":"jenis_gambar_tidak_didukung","jenis":"emf"}`. Id yang tidak terdaftar di workbook
ini → `404`. Izin & throttle = baca workbook.

#### `POST /api/studio/workbook/{workbook}/hitung` (throttle `studio-hitung` 30/menit/pengguna)

Izin `workbook.hitung`: **admin, teknisi, super_admin** (viewer & pelanggan `403`, lab lain `404`;
super_admin dikonfirmasi K-49-15 — kendali Studio ada di super_admin). Rute ini TIDAK menulis data
apa pun — stateless: klien mengirim SEMUA edit yang berlaku.

**Proteksi lembar (K-49-15, 15 Okt 2026).** Di lembar ber-`tata_letak.dilindungi: true`, sel yang
tidak dimuat rentang mana pun di `tata_letak.sel_tidak_terkunci` TERKUNCI: hanya `super_admin`
(`boleh_edit_sel_terkunci: true` di detail) yang boleh menyuntingnya. Selain itu server menjawab
`422 sel_terkunci` — tombol gembok di klien hanya kenyamanan, server yang memutuskan. Aturan
Excel yang ditiru server: sel terkunci kecuali gayanya `locked = false`; sel kosong ikut gaya baris,
lalu gaya kolom (kolom input yang dibuka utuh tetap terbuka sampai baris 1.048.576). "Allow Edit
Ranges" Excel tidak dibaca: sel terkunci di rentang itu tetap terkunci bagi selain super_admin.

```json
{"edit":[{"lembar_id":12,"a":"E12","isi":"3"},{"lembar_id":12,"a":"E21","isi":"21.3"}],
 "waktu_acuan":"2026-10-14T10:00:00+07:00"}
```

`isi` diketik seperti Excel: `""` = kosongkan; diawali `=` = rumus (sintaks Inggris, koma);
diawali `'` = teks apa adanya; angka bertitik desimal (`12.5`, `-3`, `1e-3`, `5%`); `TRUE`/`FALSE`;
selain itu teks ("1,5" dan "14/10/2026" tetap TEKS). Edit ganda di sel sama: yang terakhir
berlaku. `waktu_acuan` (opsional) = jam dinding NOW()/TODAY() di offset yang dikirim; tanpa itu
= sekarang WIB.

```json
200 {"data":{"lembar":[{"lembar_id":12,"sel":[{"a":"E12","b":12,"f":null,"g":null,"k":5,"n":3.0,"r":null,"s":"3","t":"n"}, …]}],
            "jumlah_dihitung":412,"durasi_ms":1830,
            "galat":[{"lembar_id":14,"a":"AB24","pesan":"Mesin gagal menghitung sel ini (…) — nilai cache Excel dipakai."}]}}
```

`sel` = hanya sel yang nilai/teks tampil/gayanya beda dari snapshot impor + SEMUA sel yang diedit,
format & urutan kunci sama persis dengan `GET …/lembar/{lembar}` → klien menimpa (overlay) di
atas grid. Angka presisi penuh (`n`), `s` diformat dengan number format sel. Lembar tanpa sel
berubah tidak dikirim. `galat`: sel yang tidak bisa dihitung mesin (nilainya = nilai cache Excel)
dan sel yang dihitung dari nilai itu — tampilkan sebagai peringatan, jangan disembunyikan.

| Kode | Kapan |
|---|---|
| `401` | Tanpa token |
| `403` | Peran tanpa izin `workbook.hitung` (viewer, pelanggan) — jangan coba lagi |
| `404` | Workbook bukan milik lab ini · id tidak ada · workbook diarsipkan (dikeluarkan dari Studio, K-49-13). Riwayat tetap boleh dihitung |
| `409 berkas_asli_tidak_ada` | Workbook sumber CSV / berkas asli hilang |
| `409 perlu_sandi` | Workbook bersandi yang model hitungnya belum/tidak lagi disiapkan → admin: `php artisan studio:siapkan-hitung <id>` |
| `422 edit_tidak_valid` | lembar_id bukan milik workbook · alamat salah · rumus tak terurai · rumus > 8192 huruf · fungsi di luar daftar putih (WEBSERVICE, FILTERXML, CALL, REGISTER, INFO, CELL, RAND…) · rujukan **baris penuh** (`1:1`, `$2:$5`) — mesin memotongnya beda dari Excel, tulis rentangnya (`A1:Z1`) — `errors` per `edit.N.*` |
| `422 rumus_terlalu_berat` | Pagar beban rumus EDIT (dicek sebelum mesin jalan): merujuk > **10.000 sel** (rentang + nama; kolom penuh `A:A` dihitung sampai baris terakhir berisi di lembar itu, termasuk sel yang diedit) · hasil kali dua rentang terbesar > **250.000** (fungsi larik/pencarian/siaran yang kuadratik) · rujukan dinamis (`INDIRECT`, `OFFSET`, rentang yang ujungnya hasil fungsi `A1:INDEX(…)`) · **teks × larik** (15 Okt 2026, tinjau C-3 #1): jumlah operasi teks per unsur (operator `&`, LEFT/RIGHT/MID/TRIM/UPPER/LOWER/PROPER/CLEAN/CONCATENATE/REPLACE/SUBSTITUTE/REPT/TEXT/FIXED/DOLLAR/T/CHAR/UNICHAR/ADDRESS) × larik terbesar yang bisa terbentuk (rentang; dua rentang atau lebih → siaran baris × kolom, dengan TRANSPOSE → dua sisi terpanjang) > **4.000** — tiap unsur bisa 32.767 huruf, `REPT("a",32767)&ROW(A1:A10000)` = 366 MB dalam satu operasi; `&` antar sel tunggal tidak pernah kena — kecuali mengetik ulang rumus asli sel itu apa adanya. `errors` per `edit.N.isi`, pesan menyebut angkanya |
| `422 hitung_terlalu_berat` | (15 Okt 2026, tinjau C-3 #1) Pemakaian memori hitung melewati ambang server (0,8 × batas memori request) di tengah evaluasi — diperiksa per sel, tiap kali sel/rentang dibaca, dan per unsur fungsi teks (mis. rumus ASLI `REPT(…,B1+0*ROW(A1:A10000))` dengan B1 disunting 32.767). Tanpa `errors`; edit terakhir yang dibatalkan biasanya cukup. Jangan diulang tanpa mengubah edit |
| `422 sel_terkunci` | (K-49-15) Edit ke sel TERKUNCI di lembar yang dilindungi Excel, oleh selain super_admin. Semua sel terkunci di request disebut sekaligus: `{"message":"2 sel terkunci di lembar yang dilindungi Excel: INPUT DATA!C2, INPUT DATA!A20. Hanya super admin yang boleh mengubahnya.","kode":"sel_terkunci","errors":{"edit.1.a":["…"],"edit.2.a":["…"]},"sel_terkunci":[{"lembar_id":12,"a":"C2"},{"lembar_id":12,"a":"A20"}]}` (alamat dinormalkan: huruf besar, tanpa `$`). Tidak ada yang dihitung; buang edit itu (atau minta super admin) lalu kirim ulang |
| `422` (validasi) | `edit` bukan larik · > 300 edit · `waktu_acuan` bukan tanggal |
| `429` | Lewat jatah `studio-hitung` (30/menit/pengguna; tiap request ikut dihitung, termasuk yang dijawab 422/409/504). Body `{"message":"…"}`; header **`Retry-After`** (detik sampai boleh lagi), `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `X-RateLimit-Reset` (epoch) → klien menunggu `Retry-After` lalu kirim ulang edit terakhir |
| `504 hitung_terlalu_lama` | Melewati batas 20 s — diperiksa sebelum tiap sel DAN tiap kali sel/rentang dibaca di dalam evaluasi satu sel |

Rumus ASLI workbook tidak ditimbang (INDIRECT/OFFSET bawaan workbook tetap jalan), tetapi mesin
tidak pernah merinci rentang > 100.000 sel (mis. `INDIRECT` yang membaca alamat dari sel yang
diedit jadi `A1:A1048576`): sel itu masuk `galat` dengan pesan
`"Mesin tidak menghitung sel ini (rentang N sel melebihi batas 100000 sel) — nilai cache Excel dipakai."`
dan request tetap `200`.

**Batas argumen fungsi (tinjau C-2, 15 Okt 2026).** Batas Excel ditegakkan di dalam fungsinya,
jadi berlaku untuk rumus edit DAN untuk rumus asli yang menerima nilai sunting (`=REPT("-",B3)`
dengan B3 = 1e9). Hasilnya galat SEL biasa (bukan 4xx), sama dengan yang ditampilkan Excel
(diadu lewat Excel COM): `FIXED`/`DOLLAR` desimal ≥ 128 atau hasil > 255 huruf → `#VALUE!` ·
`REPT` hasil > 32.767 huruf atau hitungan ≥ 2³¹ → `#VALUE!` · `TEXT` format atau hasil > 255
huruf, atau format tanggal untuk serial di luar 1900–9999 → `#VALUE!` · `SUBSTITUTE` hasil >
32.767 huruf → `#VALUE!` · `FACT` n > 170 → `#NUM!` · `COMBIN` luap atau n ≥ 2³¹−1 → `#NUM!` ·
`GCD`/`LCM` argumen (atau hasil LCM) > 2⁵³ → `#NUM!` · `DATE`/`EDATE`/`EOMONTH`/`WORKDAY`/
`NETWORKDAYS` di luar 1900–9999 → `#NUM!`. Satu batas MESIN (bukan Excel): `TDIST`/`T.DIST.2T`/
`T.DIST.RT`/`CHISQ.INV`/`CHIINV`/`CHISQ.INV.RT` dengan derajat bebas > 10⁶ → `#NUM!` (Excel memberi
nilai sampai 10¹⁰; biaya mesin tumbuh dengan df).

**Paritas statistik (15 Okt 2026, tinjau C-3 #5, diadu ke Excel COM):** `T.DIST.RT` dengan x < 0
kini memberi nilai seperti Excel (= 1 − `T.DIST.RT(−x)`; dulu `#NUM!`); `TDIST`/`T.DIST.2T` dengan
x < 0 tetap `#NUM!` — Excel juga. `CHIINV`/`CHISQ.INV.RT` dulu memulangkan **100** diam-diam bila
akarnya > 100 (mis. `CHIINV(0.05,150)`); kini akar sebenarnya (Excel 179,58…), p = 1 → 0, p = 0 →
`#NUM!`. Sisa selisih terhadap Excel di tingkat ULP (rinciannya di laporan bangun).

### Akun Studio, login, dan unggah master (K-50-12, 17 Okt 2026; DIUBAH 9 Des 2026: banyak akun)

> Catatan penomoran: bagian Studio di berkas ini §17-§18 (bukan §15-§16; §15-§16 dipakai
> revisi 16 Okt). **9 Des 2026 (keputusan pemilik, menggantikan K-50-12):** akun Studio = SEMUA `super_admin` AKTIF sebuah lab; env `STUDIO_AKUN` tidak lagi dibaca dan boleh dihapus.

**Login.** Tetap `POST /api/login` yang sama. Dengan header `X-Klien: sidik-studio`:
akun `super_admin` aktif -> `200` `{data:{token, user}}`, token ber-ability
`studio` SAJA (tidak memuat `internal`). Peran lain (admin/teknisi/viewer/pelanggan) atau akun nonaktif/pending ->
`403 {kode:"bukan_akun_studio", message:"Akun ini tidak punya akses ke Sidik Studio."}`;
sandi salah tetap `401`. Tanpa header (aplikasi lapangan) tidak berubah: token `internal`.

**Gerbang.** Semua `/api/studio/*` menuntut token `studio` DAN pemilik token `super_admin` aktif (diperiksa
tiap request; peran dicabut/akun nonaktif = token lama mati). Token lab/sesi panel/akun lain -> `403`
(`bukan_token_studio` | `bukan_akun_studio`; `studio_tertutup` tidak lagi dikirim); nonaktif -> `401 akun_nonaktif`.
Sebaliknya token `studio` di rute lab -> `403 bukan_aplikasi_ini`. Hak penuh: semua izin
`workbook.*`, sel terkunci boleh disunting (`boleh_edit_sel_terkunci: true`). Workbook lab lain tetap 404.

**Alat (26 Nov 2026):** `GET|POST /api/studio/equipments`, `GET|PUT|PATCH|DELETE /api/studio/equipments/{id}`
— gerbang `studio` + `role:super_admin` (peran lain `403`), bentuk/validasi sama dengan `/api/equipments`
(`EquipmentRequest`), lab lain `404`, `DELETE` = hapus-lunak, tulis ber-throttle `studio-alat-tulis` 60/menit.
Rute lab `/api/equipments` tidak berubah dan tetap menolak token `studio`. Rincian:
`docs/perintah-frontend-studio-alat.md`.

**Akun & organisasi (9 Des 2026):** `POST /api/studio/me/ganti-sandi` (`{sandi_lama, sandi, sandi_confirmation}`; aturan = `/api/me/ganti-sandi`,
token Studio bertahan, token lain dicabut, `studio-ganti-sandi` 5/menit), `GET|PUT /api/studio/organisasi` (+ `POST|DELETE /api/studio/organisasi/logo`;
`studio` + `role:super_admin`, `OrganizationController` lab yang sama, lab sendiri saja). Rincian: `docs/perintah-frontend-studio-organisasi.md`.

**Pengganti `/me`:** `GET /api/studio/me` -> `{data:{user, izin:{role:"studio", boleh:[workbook.lihat,
workbook.hitung, workbook.impor, workbook.sel-terkunci.sunting], batasan:{}}}}`;
`POST /api/studio/logout` mencabut token. `/me/permissions` tidak lagi memuat `workbook.*`.

**`POST /api/studio/workbook/impor`** (multipart; throttle 6/menit; satu impor sekali jalan).
Field: `berkas` (wajib; .xlsm/.xlsx/.csv, maks 30 MB), `alasan` (wajib, 5-2000), `sandi` (opsional;
dipakai di dalam proses lalu dibuang, tidak disimpan/dilog/dikembalikan), `gantikan` (opsional,
id workbook yang jenisnya diganti; alias lama `gantikan_id`), `kunci_jenis` (opsional).
Semantik = `studio:impor-workbook`: master aktif jenis itu diganti, yang lama jadi riwayat;
isi sama persis -> `200 status:"sudah_ada"`. Baru/diganti -> `201 {data:{status,id,nama,sumber,sha256,
kode_profil,kunci_jenis,versi,status_jenis,menggantikan,lembar,sel,rumus,...}}`. Berkas asli
disimpan di disk awet. Pelaku audit = pemilik token; `alasan` masuk `catatan` (audit `dibikin`).
Galat `422` ber-`kode`: `sandi_diperlukan`, `sandi_workbook_salah`, `berkas_bukan_ooxml`,
`berkas_rusak`, `profil_enkripsi_ditolak`, `gagal_muat`, `format_tidak_didukung` (ekstensi lain),
`jenis_tidak_dikenal` (`gantikan`/`kunci_jenis` tidak sah, ATAU tanpa `kunci_jenis`/`gantikan` dan nama
berkas tidak cocok profil/keluarga mana pun -- tidak ditebak). Validasi biasa (alasan kosong, berkas
> 30 MB) -> `422` tanpa `kode` + `errors`. `429 impor_berjalan` bila ada impor lain berjalan.

`enkripsi_ulang` (opsional, boolean): berkas `.xlsx/.xlsm` POLOS dienkripsi Agile (AES-256/SHA-512,
100000 putaran) dengan `sandi` SEBELUM disimpan, jadi versi baru tetap terenkripsi di penyimpanan
seperti versi sebelumnya (`berkas_asli_terenkripsi: true`) dan diparse seperti unggahan bersandi.
`enkripsi_ulang: true` tanpa `sandi` -> `422 sandi_diperlukan`. Berkas yang sudah bersandi dan CSV tidak
disentuh.

**Berkas asli master (untuk penambal sel di Studio, 10 Des 2026).** Gerbang & jatah = impor
(`studio` + `role:super_admin`, throttle `studio-impor` 6/menit). Lab lain / diarsipkan `404`; master
CSV (tanpa berkas Excel asli) `409 {kode:"berkas_asli_tidak_ada"}`; admin/teknisi `403`; tanpa token `401`.
- `GET /api/studio/workbook/{workbook}/berkas` -> `200` biner, byte-persis berkas yang diimpor.
  `Content-Type` `application/vnd.ms-excel.sheet.macroEnabled.12` (.xlsm) atau
  `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` (.xlsx),
  `Content-Disposition: attachment; filename="…"; filename*=utf-8''…` (nama asli), `Cache-Control: no-store`.
  Berkas yang tersimpan terenkripsi kunci aplikasi (`.enc`) dikirim terdekripsi. Bila sumbernya bersandi
  pemilik (paket OLE) dikirim APA ADANYA + header `X-Sidik-Perlu-Sandi: 1`.
- `POST /api/studio/workbook/{workbook}/berkas` body `{sandi}` (di badan, bukan URL): sama, tetapi paket
  OLE didekripsi di server dan paket ZIP POLOS yang dikirim (tanpa `X-Sidik-Perlu-Sandi`). Sandi salah ->
  `422 sandi_workbook_salah`; kosong untuk berkas bersandi -> `422 sandi_diperlukan`. Sandi tidak
  disimpan/dilog/diaudit; temp dekripsi dihapus.
- Audit: satu baris `audit_logs` `berkas_diunduh` per unduhan sukses (`entity_type` `workbook_master`,
  `changed_by` = pelaku, `new_data` `{sha256, ukuran, perlu_sandi[, didekripsi]}`; tanpa isi berkas).

**Sandi Excel di Studio (16 Des 2026).** Gerbang `studio` + `role:super_admin` (admin/teknisi `403`, tanpa token `401`).
- `POST /api/studio/kunci-master-excel` body `{sandi}`: memverifikasi sandi AKUN pemanggil sendiri (bukan sandi master
  Excel; `SIDIK_MASTER_SANDI` tidak pernah diterima dari klien). Benar -> `200 {ok:true}`; salah -> `422
  {kode:"sandi_salah", message:"Sandi salah."}`; kosong -> `422` validasi. Throttle `studio-kunci-master` 5/menit per
  akun (`429`). Audit: satu baris `master_excel_dibuka` per verifikasi sukses (`entity_type` `users`, tanpa sandi).
  Sandi tidak dilog/disimpan/dikembalikan.
- `POST /api/studio/workbook/impor` mendapat field opsional `sandi_berkas`: sandi berkas terenkripsi, dipakai sekali
  (menggantikan `sandi` bila terisi). Bila field DIKIRIM (walau kosong) galat sandi bernama baru: berkas bersandi tanpa
  sandi -> `422 {kode:"sandi_berkas_wajib"}`, sandi keliru -> `422 {kode:"sandi_berkas_salah"}`. Field tidak dikirim ->
  perilaku lama (`sandi_diperlukan` / `sandi_workbook_salah`). Berkas polos tidak berubah.
- `POST /api/studio/excel/buka-terkunci` (multipart `berkas`, `sandi_berkas`; maks sama dengan impor; throttle
  `studio-buka-terkunci` 6/menit): `200` byte xlsx POLOS (`Content-Type` spreadsheetml.sheet, `Cache-Control: no-store`)
  untuk dibuka di browser. Tidak ada yang disimpan; temp dihapus; sandi tidak dilog. Galat `422`: `sandi_berkas_wajib`,
  `sandi_berkas_salah`, `berkas_bukan_ooxml`, `berkas_rusak`, `profil_enkripsi_ditolak`. Berkas polos dikembalikan apa adanya.

Impor satu langkah (aditif): klien tidak perlu memilih jenis; alat dideteksi dari nama berkas dan master
aktif jenis itu diganti. Kunci baru di `data`: `alat {kode_profil, keluarga, kunci_jenis, nama, jenis_baru}`,
`versi_baru` (null bila `sudah_ada`), `diperbarui {master, master_menjadi_riwayat, acuan_sel,
acuan_versi_aktif, standar}` (hitungan; `standar` selalu 0: `standar_profil` bukan turunan master dan
tidak ditimpa), dan `acuan.aktivasi.status`: `aktif` (draf acuan dari master langsung berlaku lewat
simpan-langsung, pelaku = pengunggah, §63), `perlu_tinjau` (simulasi menuntut pengakuan; draf TIDAK
aktif, ada `simulasi_id` + `wajib_diakui` untuk diteruskan ke `simpan-langsung`), `ditolak`/`gagal`
(draf tetap), `tidak_perlu`. Sertifikat/sesi lama tidak berubah (versi lama hanya dipensiunkan).

### `GET /api/studio/sertifikat/{certificate}/unduh` — PDF sertifikat untuk Studio (10 Des 2026)

Layar "Uji alur" Studio mengunduh PDF lewat rute ini, bukan `/api/certificates/{id}/download`
(rute itu tetap `403 bukan_aplikasi_ini` untuk token Studio). Controller-nya SAMA dengan
`download`: berkas PDF yang sama (dibangun ulang bila raib dari disk), status terbit/dibatalkan/
ditarik saja, selain itu `404`. Token Studio + peran `super_admin` (peran lain `403`, tanpa
token `401`); sertifikat lab lain `404` dan tercatat `akses_lintas_lab`. Baca saja; throttle
`studio-baca`. Respons: unduhan `application/pdf`, nama berkas `Sertifikat-<nomor>.pdf`.

### Identitas klien & `426 klien_kedaluwarsa` (semua rute `/api/*`, ST-T-013)

Studio mengirim `X-Klien: sidik-studio` dan `X-Versi-Klien: <versi build>` di setiap request.
Server mencatat keduanya di konteks log (dipangkas ke `[A-Za-z0-9._+-]`, 64 huruf). Bila
`X-Klien` = `sidik-studio` (tanpa peka huruf) dan versi < `STUDIO_VERSI_MINIMUM` (bawaan
`0.0.0` = tidak pernah), jawabannya `426` di rute mana pun, termasuk `POST /login`. Versi
dibanding `mayor.minor.patch`; akhiran `-beta`/`+45` diabaikan; versi tidak terbaca dianggap
`0.0.0`. Request tanpa header (aplikasi lapangan) tidak pernah kena. Header ini bukan kontrol
akses — izin tetap dari server.

## 19. Arsip & pencarian terpadu (additive, 12 Nov 2026)

Satu pencarian untuk empat layar, garis waktu arsip, dan Riwayat yang bisa dimuat sampai habis. Semuanya
**additive**: rute lama, field lama, dan urutan lama tidak berubah; kunci baru di request/respons boleh
diabaikan app lama. Contoh respons nyata dan alur per layar ada di
[`perintah-frontend-arsip-cari.md`](perintah-frontend-arsip-cari.md) (berdiri sendiri).

**Pencarian terpadu `q`** (`App\Services\Pencarian\CariDokumenLab`; satu aturan, empat layar). Mencocokkan:
nomor seri alat (yang terdaftar dan yang diketik teknisi di lembar), nomor sertifikat, nomor order
(`orders.nomor` dan `calibration_sessions.nomor_order`), nomor sesi, nama alat, merek, dan nama PT.
Nomor **dinormalisasi** di kedua sisi: huruf besar/kecil, `/`, `-`, `.`, `_`, dan spasi diabaikan
(`CAL/2026/10/0001` = `cal-2026-10-0001` = `cal.2026.10.0001` = `cal 2026 10 0001`); **nomor seri ikut
dinormalisasi sejak 13 Nov 2026** (`SN-123/4` = `sn 123 4`); revisi `-R<n>` ikut karena nomor dasar
adalah awalan nomor revisinya. `%` yang diketik dibaca sebagai huruf biasa; `_` bukan wildcard (ia pemisah
nomor). Hasil berperingkat:
persis, lalu awalan, lalu mengandung. Selalu dikurung `organization_id` pemanggil. **Biaya O(N) per
laboratorium** (`LIKE '%…%'` dan normalisasi tidak memakai indeks): kira-kira 1–4 s pada 10.000 baris (diukur SEBELUM normalisasi nomor seri 13 Nov 2026; sesudahnya mikro-benchmark MySQL lokal pada 50 rb baris: 1 kolom mentah 46 ms, 3 REPLACE 186 ms, 5 REPLACE 247 ms; 4 kolom 144/632/981 ms; belum diukur ulang pada 10.000 baris),
cukup untuk ribuan baris (produksi kini ±17 sertifikat/±25 sesi); untuk data ≥ ±50 ribu baris perlu kolom
nomor ternormalisasi (keputusan pemilik). Klien wajib debounce ≥ 300 ms dan mengirim `q`/`search` hanya bila
≥ 2 karakter. `q`/`search` harus teks (larik → `422`, ≤100). Berlaku di:

| Rute | Parameter | Catatan |
|---|---|---|
| `GET /sertifikat/telusuri` | `q` (2–100) | Dulu hanya `nomor`. Bentuk baris tidak berubah. |
| `GET /arsip/berkas` | `q` (≤100, tanpa `min` di server) | Dulu hanya nama berkas (`Sertifikat-CAL-2026-10-0001.pdf`, jadi `CAL/2026/10/0001` tak ketemu). Kini juga nomor sertifikat/seri/order/PT dari sertifikat atau lembar kerja yang ditautkan. |
| `GET /calibrations` | `q` (2–100) | Baru; 1 huruf → `422`. |
| `GET /equipments` | `search` (≤100) | Seri, nama, merek, PT; nomor sertifikat/order hanya bila **persis**. Tanpa `min` di server (klien lama mengirim 1 huruf). `urut=jatuh_tempo` menang atas peringkat. |

**`GET /calibrations` (Riwayat)** — parameter baru, semua opsional: `q`, `dari` & `sampai`
(`YYYY-MM-DD`, tanggal kalibrasi, kedua ujung termasuk), `customer_id`, `per_page` (1–50, bawaan 15;
51 → `422`), `bentuk=ringan`. `bentuk=ringan` memakai resource daftar tanpa relasi berat
(`CalibrationRingkasResource`: tanpa `titik`, standar, metode, reviewer, pembacaan; kunci yang sama
dengan bentuk penuh memakai nama dan arti yang sama; `hasil` hanya memuat `keputusan`). Urutan tetap
`id` menurun (unik) — saat `q` diisi, peringkat mendahului — sehingga memuat halaman demi halaman tidak
menggandakan atau melewatkan baris. `ringkas=1` yang sudah ada tidak berubah. Teknisi tetap hanya
sesinya sendiri apa pun parameternya.

**`GET /arsip/garis-waktu`** — semua peran internal (teknisi: sertifikat sesinya sendiri); throttle
`arsip-garis-waktu` 60/menit. Arsip dikelompokkan TAHUN > BULAN > PEKAN > HARI menurut `diterbitkan_pada`
sebagai **tampilan** (folder fisik PT › Tahun › Bulan › Jenis tidak disentuh). Parameter: `tingkat`
(`tahun` bawaan | `bulan` | `pekan` | `hari`), induk `tahun` / `bulan` / `pekan` (wajib sesuai tingkat),
`tanggal` (tingkat hari, mempersempit ke satu hari), `customer_id`, `q` (2–100), `per_page` (≤50, bawaan 20),
`page`. Pekan = ISO 8601 (Senin–Minggu) **dipotong per bulan** supaya jumlah pekan menjumlah ke bulannya.
Respons: `data.{tingkat, induk, total_dokumen, kelompok[{kunci,label,jumlah,mulai,selesai,telusuri}],
item[]}` + `meta` (halaman `item`; `item` hanya terisi pada tingkat `hari`). Induk yang salah →
`422`. Dokumen yang dihitung: `terbit`, `dibatalkan`, `ditarik` dengan tanggal terbit.

**`POST/PUT /equipments`** — nomor seri yang dipegang alat yang sudah **dihapus** (soft delete) kini `422`
dengan pesan sendiri (`errors.serial_number[0]`), bukan lolos validasi lalu `500`; balapan (indeks unik
yang memutuskan) dijawab `422` yang sama. Alat lama **tidak** dipulihkan otomatis. Unik per laboratorium
(tidak berubah).

## 20. Pengelolaan Pengguna & Anggota Pelanggan di aplikasi lab (18 Nov 2026)

Menggantikan panel web `/admin` untuk dua hal: akun internal lab dan anggota perusahaan pelanggan.
Semuanya **additive** (rute lama, field lama, dan izin lama tidak berubah). Contoh JSON, tabel galat
(`kode` stabil), dan alur layar ada di [`perintah-frontend-super-admin.md`](perintah-frontend-super-admin.md)
(berdiri sendiri). Ringkasnya:

| Rute | Peran | Isi |
|---|---|---|
| `GET /customers/{customer}/anggota` | admin, super admin | Anggota (+ `pic_utama_terakhir`, `bisa_dicabut`, siapa yang menonaktifkan) dan undangan menunggu; kode undangan tidak pernah ikut |
| `POST /customers/{customer}/anggota/{anggota}/nonaktifkan` | admin, super admin | Cabut anggota; body `{alasan}` wajib 3–500; satu pintu dengan jalur PIC utama (`Keanggotaan::nonaktifkan`); `422 pic_utama_terakhir` / `sudah_nonaktif`; throttle `pelanggan-cabut-anggota` 30/menit |
| `POST /users` | **super admin saja** | Tambah akun **admin** (`role` hanya `admin`; `organization_id` dari token); throttle `akun-lab-buat` 10/menit |
| `POST /users/{user}/nonaktifkan` | **super admin saja** | `{alasan}` wajib; cabut semua token; `422 sudah_nonaktif`; throttle `akun-lab-status` 30/menit |
| `POST /users/{user}/aktifkan` | **super admin saja** | `{alasan}` opsional; sandi & role tidak berubah; `422 sudah_aktif` / `perlu_persetujuan` (akun `pending` lewat `approve`) |
| `GET /customers/{customer}/alat` | admin, super admin | Alat PT ringkas, paginasi **kursor** (`cursor`, `limit` 1–50; kursor rusak → `422`): status kalibrasi (`status_alat` = kode yang sama dengan aplikasi pelanggan), jadwal, `jumlah_sertifikat`, `sertifikat_terbaru`; throttle `alat-pelanggan-lab` 60/menit |
| `GET /equipments/{equipment}/sertifikat` | semua peran internal (teknisi: hanya sesinya sendiri) | Riwayat sertifikat satu alat tahun ke tahun, terbaru dibuat dulu, paginasi kursor; revisi = baris baru, yang lama tampil `digantikan` + `digantikan_oleh`; tanpa `snapshot`; throttle `riwayat-sertifikat-alat` 60/menit |
| `GET /customers`, `GET /customers/{customer}` | admin, super admin | **Tambahan** kunci `alat_count`, `sertifikat_count` (terbit + dibatalkan, sama dengan yang dilihat pelanggan), `anggota_aktif_count`, `undangan_menunggu_count`, `tanpa_akun`, `nama_normal_kosong` — satu query per halaman; kunci lama tidak berubah |
| `POST /customers/{customer}/pindahkan-alat` | admin, super admin | Pindahkan alat (sertifikat ikut lewat alat, **tidak disentuh**) ke PT lain di lab yang sama. `dry_run: true` = pratinjau tanpa menulis; eksekusi wajib `konfirmasi: true` + `alasan`; `422` `pt_tujuan_sama` / `alat_bukan_milik_pt_asal` / `konfirmasi_wajib`, `409` `alat_sudah_pindah`; throttle `pindah-alat-pelanggan` 10/menit; audit `alat_dipindah_pt` |
| `GET /users` | admin, super admin | **Tambahan** query `role` (`admin`/`teknisi`/`viewer`, lain → `422`) dan `search` (nama/email/ID pegawai, ≤100); bentuk respons tidak berubah |

Izin baru di `GET /me/permissions`: `anggota-pelanggan.lihat`, `anggota-pelanggan.cabut`, `pelanggan.alat-lihat`,
`pelanggan.pindah-alat` (admin + super admin), `alat.riwayat-sertifikat` (semua peran internal),
`pengguna.buat-admin`, `pengguna.ubah-status` (super admin saja).

Perintah artisan (bukan endpoint): `php artisan pelanggan:isi-nama-normal` — mengisi `customers.nama_normal` yang
kosong; dry-run bawaan, `--jalankan` menulis, keluaran hanya hitungan. Dijalankan pemilik di server.

Isian `alasan` (3–500 karakter, dihitung per karakter) disimpan utuh di `audit_logs.new_data.alasan`; kolom `note`
(`string(500)`) hanya ringkasan yang dipotong ke 500 karakter (`AuditLog::catatan()`).

Aturan yang tetap dan sengaja tidak dilonggarkan: super admin terkurung di lab sendiri (lab lain dan akun
`super_admin`/pelanggan → `404`, tanpa membedakan "tidak ada" dari "bukan punyamu", termasuk waktu `alasan`
kosong); `super_admin` tidak pernah lahir lewat API; `viewer` tidak ditawarkan untuk akun baru; tidak ada hapus
akun maupun hapus anggota. Jejak: tiap aksi menulis baris `audit_logs` (`anggota_dicabut`, `akun_dinonaktifkan`,
`akun_diaktifkan`) atas nama akun yang menekan, dengan `peran_pelaku` dan `alasan`, di samping baris `diubah`
otomatis (status lama → baru).

---

## 21. Penugasan: selesaikan & buka lagi (QA ronde 2-B, R2-2, 19 Nov 2026)

Dulu penugasan tidak pernah bisa `selesai`: teknisi melapor 1/1 (`persen_tuntas` 100, `siap_ditutup` true) tetapi
status tetap `aktif`, dan satu-satunya jalan keluar adalah `batalkan`. Dua rute baru (aplikasi belum memakainya;
rincian untuk aplikasi di `docs/perintah-frontend-penugasan-selesai.md`):

| Rute | Siapa | Syarat | Hasil |
|---|---|---|---|
| `POST /api/penugasan/{p}/selesaikan` | admin & super admin | `aktif` dan `persen_tuntas` = 100 | `selesai`, `diselesaikan_pada` terisi, audit `diselesaikan`, notifikasi `penugasan_selesai` ke anggota |
| `POST /api/penugasan/{p}/buka-lagi` | **super admin saja** | `selesai`; `alasan` 5–400 | `aktif`, `diselesaikan_pada` null, audit `dibuka_lagi` (lama → baru + alasan), notifikasi `penugasan_dibuka_lagi` (dengan alasan) ke anggota |

Kode galat `422`: `penugasan_belum_tuntas` (+ `persen_tuntas`), `penugasan_sudah_selesai`, `penugasan_tidak_aktif`
(dibatalkan), `penugasan_tidak_selesai` (buka lagi pada yang bukan `selesai`). Peran diperiksa sebelum ID dicari
(teknisi/viewer, dan admin untuk `buka-lagi`: `403` seragam untuk ID mana pun); lab lain → `404`. Izin:
`penugasan.selesaikan`, `penugasan.buka-lagi` di `GET /api/me/permissions`. Field additive `diselesaikan_pada`
(ISO-8601 atau `null`) di semua bentuk penugasan. Tanpa migrasi (kolom `status` dan `diselesaikan_pada` sudah ada).

---

## 22. OCR awan — baca satu foto halaman (Google Cloud Vision, 23 Nov 2026)

**Status: kode ada, BAWAAN MATI. Belum boleh dinyalakan di produksi untuk teknisi sungguhan** sampai pemilik
memastikan kontrak pelanggan dan ISO/IEC 17025 bagian 4.2 mengizinkan foto halaman (memuat nama dan nomor
sertifikat) dikirim ke pihak ketiga. Aturan lengkap: `AGENTS.md` §OCR awan. Aditif: tidak ada rute, kunci,
atau izin lama yang berubah.

### `POST /api/ocr/halaman` — `multipart/form-data`, peran teknisi / Master Data (super admin lewat aturan umum)

| Field | Wajib | Isi |
|---|---|---|
| `foto` | ya | gambar `jpg/jpeg/png/webp`, **maks 6 MB** (batas server `GOOGLE_VISION_MAKS_BYTE`) |
| `calibration_session_id` | tidak | sesi kerja; bila ada, dipakai untuk **batas per lembar** (`GOOGLE_VISION_MAKS_PER_SESI`, bawaan 5). Foto yang dibuat sebelum sesi ada hanya terkena limiter per akun `ocr-halaman` (6/menit). **Batas ini tidak dikunci**: dua permintaan yang tiba bersamaan pada sesi yang sama bisa sama-sama lolos, jadi total bisa melewati batas sebanyak permintaan yang berebut (kelebihannya sebanyak permintaan yang masih berjalan bersamaan per akun; limiter `ocr-halaman`, 6/menit, membatasi laju, bukan kelebihan); jangan dipakai sebagai jaminan tepat. Nilai env di bawah 1 (kosong atau 0) dipaksa 1 |

Mengirim SELURUH foto halaman ke Google Cloud Vision (`DOCUMENT_TEXT_DETECTION`), satu panggilan. Hasilnya
**teks mentah + koordinat**, TIDAK disimpan, dan **tidak ada nilai sel yang diputuskan di server**: pemetaan ke
sel adalah urusan klien/tahap berikutnya, dan semuanya tetap USULAN yang dikonfirmasi teknisi.

**`200`**

```json
{
  "halaman": { "lebar": 1000, "tinggi": 2000 },
  "blok": [
    { "id": 0, "teks": "333.7 418", "kotak": { "x0": 0.1, "y0": 0.1, "x1": 0.5, "y1": 0.13 }, "keyakinan": 0.98 }
  ],
  "kata": [
    { "teks": "333.7", "kotak": { "x0": 0.1, "y0": 0.1, "x1": 0.3, "y1": 0.13 }, "keyakinan": 0.99, "blok": 0 },
    { "teks": "418",   "kotak": { "x0": 0.32, "y0": 0.1, "x1": 0.5, "y1": 0.13 }, "keyakinan": 0.62, "blok": 0 }
  ],
  "meta": { "sumber": "google_vision", "fitur": "DOCUMENT_TEXT_DETECTION", "unit": 1, "jumlah_halaman": 1, "usulan": true, "terpotong": false }
}
```

- `kotak`: sejajar sumbu, **dinormalkan 0..1** terhadap halaman (`halaman.lebar`/`tinggi` = piksel gambar menurut
  Google). `keyakinan`: 0..1 **dari Google**, `null` bila tidak diberikan; tidak pernah dibulatkan naik atau diisi
  angka pengganti. Keyakinan Google adalah keyakinan OCR umum, bukan jaminan angka tulisan tangan itu benar.
- Halaman tanpa teks: `200` dengan `blok: []`, `kata: []` dan **`halaman: null`** bila Google tidak menyebut ukuran halaman (klien wajib menangani `null`; sel kosong tetap kosong); tetap tercatat satu unit. Jawaban `200` yang bukan bentuk Vision sama sekali (tanpa `responses[0]`) BUKAN halaman kosong: dijawab `502 ocr_cloud_gagal` dan tidak tercatat tertagih.
- **Teks dikembalikan APA ADANYA**: tanpa pembulatan ke nilai terdekat, tanpa menambah atau membuang koma, titik,
  atau minus, tanpa penyesuaian ke format, rentang, atau templat. Kata tanpa simbol dibuang (bukan diisi). Penolakan
  atau penandaan "ragu" adalah tugas lapisan pemetaan (tahap 2), yang wajib menyimpan nilai mentahnya apa adanya.
  Dijaga `OcrHalamanTest::test_teks_dikembalikan_apa_adanya_tanpa_koreksi_otomatis` dan tes masukan acak.
- `meta.jumlah_halaman`: jumlah halaman yang dibaca Google (1 untuk gambar). `meta.unit`: unit yang dicatat server.
- `meta.terpotong: true` bila melewati pagar 800 blok / 4.000 kata (daftar dipotong, tidak ada galat).
- **Belum diverifikasi:** apakah Google memutar koordinat mengikuti EXIF orientasi foto. Klien jangan mengandalkannya
  sampai diuji dengan foto uji.

**Galat** — semuanya membawa `message`, `kode`, `fallback_manual: true` (klien jatuh ke pembaca yang ada dan
menandai sel untuk diperiksa; tidak ada crash). `message` adalah **kalimat tetap per `kode`**: pesan galat Google
(yang lazim memuat nomor proyek dan alamat konsol) tidak pernah diteruskan ke klien dan tidak dicatat di log.
Foto di atas 20 MB ditolak validasi (`422`, tanpa `kode`); di antara `GOOGLE_VISION_MAKS_BYTE` dan 20 MB dijawab `foto_terlalu_besar`:

| HTTP | `kode` | Sebab |
|---|---|---|
| `503` | `fitur_dimatikan` | kill switch Super Admin `ocr_cloud` mati (sebelum route model binding) |
| `503` | `ocr_cloud_belum_aktif` | env `GOOGLE_VISION_AKTIF=false` (bawaan) |
| `503` | `ocr_cloud_belum_disetel` | kredensial kosong/rusak, atau Google menolak penukaran token (tidak sampai ke Vision, tidak memakan jatah) |
| `422` | `foto_terlalu_besar` | melewati `GOOGLE_VISION_MAKS_BYTE` (ditolak sebelum dikirim) |
| `422` | `gambar_tidak_terbaca` | Google menolak gambarnya (galat per gambar) |
| `429` | `batas_per_lembar` | jatah panggilan per sesi habis (ditolak sebelum dikirim); yang dihitung hanya panggilan BERHASIL (`unit_vision` > 0), galat Google tidak memakan jatah |
| `429` | `gagal_berulang_per_lembar` | sudah `GOOGLE_VISION_MAKS_GAGAL_PER_SESI` (bawaan 3) panggilan untuk sesi itu yang sampai ke Google tetapi gagal; total per lembar, bukan beruntun. Google TIDAK dihubungi lagi untuk lembar itu; klien kembali ke jalur biasa (baca di HP / isi manual). Penolakan lokal (foto terlalu besar, jatah habis, env mati) tidak dihitung; jaringan putus, waktu habis, atau 5xx/429 saat meminta token ikut dihitung. **Batas ini TIDAK dikunci**: dua permintaan yang tiba bersamaan pada sesi yang sama bisa sama-sama lolos, jadi total kegagalan bisa melewati batas sebanyak permintaan yang berebut (kelebihannya sebanyak permintaan yang masih berjalan bersamaan per akun; limiter 6/menit membatasi laju, bukan kelebihan); jangan dipakai sebagai jaminan tepat. Nilai env di bawah 1 dipaksa 1. Tidak ada jendela waktu: kegagalan dihitung selama sesi itu ada |
| `429` | — | limiter `ocr-halaman` per akun |
| `502` | `ocr_cloud_gagal` | Google menolak (kuota, izin, layanan sibuk), waktu habis, jaringan ke Google putus, penukaran token gagal sementara (jaringan, waktu habis, 5xx/429), atau jawabannya bukan bentuk Vision |
| `403` / `404` | — | sesi milik teknisi lain / sesi tidak ada di organisasi (sama dengan jalur pindai lain) |

### Pemantauan: supaya konfigurasi yang salah cepat terlihat

Tiga sinyal untuk admin, semuanya tanpa pesan Google dan tanpa isi kredensial:

1. **Riwayat perubahan (`audit_logs`, dibaca admin lewat `GET /api/audit-logs`).** Saat satu lembar mencapai batas kegagalan
   ditulis SATU baris per sesi: `action` = `ocr_dihentikan`, `entity_type` = `ocr_cloud_sesi`, `entity_id` = id sesi,
   `changed_by` = teknisi yang memicu, `new_data` = `{"batas": 3, "jenis": {"gagal": n, "ditolak": m}, "sebab": {"<kalimat tetap atau HTTP + kode status Google>": jumlah}}`.
   `note` menyuruh admin memeriksa kredensial, izin API Vision, dan jaringan HANYA bila ada kegagalan `gagal`; bila semuanya `ditolak`
   (Google tidak bisa membaca fotonya) `note` menyebut kemungkinan kualitas foto, supaya foto buram tidak menjadi alarm konfigurasi palsu.
   Penulisannya idempoten dan dilengkapi lagi oleh penolakan `429 gagal_berulang_per_lembar` berikutnya bila penulisan pertama gagal.
   Aksi ini tidak masuk daftar penyaring `action` (seperti aksi khusus lain), tetapi barisnya tampil di daftar.
2. **Log server.** `warning` saat lembar dihentikan; `error` "OCR awan aktif tetapi belum disetel benar" bila kredensial kosong/rusak
   atau token ditolak, dan `warning` untuk kegagalan pada foto TANPA sesi kerja (alur kamera dari beranda tidak punya batas per lembar,
   jadi tanpa ini kegagalannya tidak meninggalkan sinyal apa pun). Dua yang terakhir dibatasi satu kali per 10 menit (yang tanpa sesi per
   organisasi) supaya log tidak banjir.
3. **`GET /api/admin/ocr-cloud`** (HANYA admin dan super admin terautentikasi, token `internal`; gerbang yang sama dengan endpoint admin
   lain: tamu `401`, teknisi/viewer/token bukan-internal `403`). TIDAK di belakang saklar `ocr_cloud`, supaya tetap terlihat saat fitur
   dimatikan. **Sengaja BUKAN bagian `GET /api/health`**: endpoint itu publik dan tidak memuat blok ini sama sekali. Isi: `aktif` (env), `kredensial_disetel` (terisi), `kredensial_terbaca` (bentuk JSON service account
   benar DAN kunci privatnya terbaca OpenSSL; pemeriksaan lokal, bukan bukti Google menerimanya), `salah_setel` (`aktif` tetapi kredensial tidak terbaca). Bila `aktif`, ditambah
   `jendela_jam` (24) dan `hitungan` per `status` (`sukses`, `gagal`, `ditolak`, `dibatasi`, `belum_disetel`) untuk jalur OCR awan
   saja dan hanya milik organisasi pemanggil, atau `hitungan: null` bila database tidak terbaca. Nol permintaan ke Google;
   saat env `GOOGLE_VISION_AKTIF` mati endpoint ini tidak menyentuh database (status saklar `ocr_cloud` tidak ditampilkan).
   **Utang teknis:** `worksheet_extraction_logs` belum punya kolom `organization_id`, jadi hitungan disaring lewat pengguna
   (`whereHas('user', ...)`). Akibatnya baris yang `user_id`-nya NULL (pengguna terhapus) tidak terhitung, jadi hitungan bisa KURANG
   (tidak pernah bocor ke organisasi lain), dan kuerinya bergabung ke `users`. Pelunasan: migrasi tersendiri yang menambah
   `organization_id` (nullable, diisi controller saat mencatat, baris lama diisi ulang dari `users`) beserta indeks
   `(organization_id, model, created_at)`, lalu `whereHas` diganti. Belum dikerjakan.
   Yang perlu dilihat manusia: `salah_setel: true`, `belum_disetel` > 0, atau `gagal` / `dibatasi` yang naik.

### Audit

Tiap percobaan yang sampai ke controller masuk `worksheet_extraction_logs` (`model` = `google-vision:DOCUMENT_TEXT_DETECTION`):
waktu (`created_at`), `unit_vision`, `ukuran_gambar_byte`, `durasi_ms`, `status` (`sukses` / `gagal` / `ditolak` /
`dimatikan` / `dibatasi` / `belum_disetel`). **Gambar dan teks hasil tidak disimpan**, dan kolom `error` hanya memuat kalimat tetap atau status HTTP dan kode status Google (mis. `HTTP 403 PERMISSION_DENIED`), tanpa `error.message` atau `error_description` Google. `unit_vision` = `NULL` bila tidak
sampai ke Vision karena sisi kita (penolakan lokal, kredensial kosong atau rusak, token ditolak Google): tidak ikut batas apa pun; `0` bila Google dihubungi (Vision, atau penukaran token yang gagal sementara: jaringan, waktu habis, 5xx/429) tetapi gagal (tidak tertagih, ikut batas kegagalan); `1` bila sukses.

> **Asumsi biaya, belum terbukti:** satu unit = satu fitur untuk satu gambar. Cocokkan `SUM(unit_vision)` dengan laporan
> tagihan Google Cloud setelah satu panggilan uji (dengan foto uji sendiri, bukan foto pelanggan) sebelum ada klaim biaya.

---

## 22A. OCR awan atas potongan sel angka (25 Nov 2026)

**Status: kode ada, BAWAAN MATI, tes memakai Google palsu.** Keputusan pemilik 25 Nov 2026: ke Google hanya potongan
sel angka (dan formulir kosong); bukan foto utuh, bukan sel identitas (nama, alamat, nomor seri pelanggan, tanda tangan);
Gemini tidak termasuk. `POST /api/ocr/halaman` (foto utuh, bagian 22) tidak berubah. Aditif: tidak ada rute, kunci, atau izin
lama yang berubah. Catatan klien: `docs/perintah-frontend-ocr-sel-awan.md`.

### `POST /api/worksheet-scans/{worksheetScan}/ocr-awan` — JSON, teknisi pemilik / Master Data / super admin

Gerbang, semuanya harus terbuka: saklar Super Admin `pindai_lembar` DAN `ocr_cloud_sel` (`503 fitur_dimatikan`, sebelum
route model binding), env `GOOGLE_VISION_AKTIF` (`503 ocr_cloud_belum_aktif`, tanpa env baru), lalu kepemilikan (organisasi
lain `404`, teknisi lain `403`, viewer `403`, tamu `401`). Saklar hanya bisa MEMATIKAN (daftar tersimpan = yang dimatikan);
bawaan mati dijamin env. Limiter `ocr-sel-awan`: 4/menit per akun.

| Field | Wajib | Isi |
|---|---|---|
| `kunci` | tidak | daftar kunci sel (`tabel\|baris\|repeat\|field`), 1 sampai `ocr.awan_sel.maks_sel_per_permintaan` (48). Tanpa kolom ini server memilih sel angka yang belum hijau dan tidak kosong |

**Tidak ada gambar dari klien.** Server memotong sendiri dari `citra_warp_path` memakai kotak sel di `worksheet_scan_cells`
(JPEG kualitas 85, margin `ocr.awan_sel.margin_px` = 4 px, tanpa pembesaran). Penyaring GAGAL-TUTUP: sel hanya dikirim bila
barisnya bertipe `angka` di `worksheet_scans.hasil.tabel`. Tidak dikirim: `isian`, `centang`, baris `jam`, sel yang tidak
ketemu di peta tipe, sel kosong di HP; identitas dan tanggal bukan baris sel. Citra formulir asli yang rasionya tidak cocok
dengan `ukuran_referensi` tidak dipotong (`citra_bukan_halaman_utuh`).

**`200`** — `hasil[]` per sel `{kunci, teks_awan, keyakinan, status, teks_normal, nilai_awan, dinormalkan, alasan[]}`,
`dilewati[]` `{kunci, alasan}`, dan `meta` `{sumber, fitur, unit, jumlah_dikirim, jumlah_panggilan, usulan: true, sebagian,
dilewati_otomatis, sisa_sel_scan}`.

- `teks_awan` = teks Google APA ADANYA (`null` bila Google gagal untuk sel itu, `""` bila tak ada tulisan). `teks_normal` /
  `nilai_awan` = bentuk angka murni dari `NormalisasiAngka` bila lolos, selain itu `null`; `dinormalkan: true` bila bentuknya
  beda dari `teks_awan`. Tidak ada koreksi diam-diam (huruf tidak diganti digit, "1,413" ambigu ditolak, spasi di tengah ditolak).
- `status` paling tinggi `kuning`, tidak pernah `hijau`; `merah` untuk teks yang tidak lolos normalisasi, `keyakinan` < `ocr.ambang.kuning`
  (0,60) atau tidak ada, dan sel yang ditolak Google; `kosong` bila Google tidak melihat tulisan.
- **Nilai sel di database TIDAK berubah.** Endpoint ini hanya mengusulkan.
- `meta.sebagian: true` bila Google gagal di tengah (sel yang belum terbaca ada di `dilewati`, alasan `google_gagal`).

**Pengiriman ke Google:** `GoogleVisionOcr::bacaSel`, satu `POST /v1/images:annotate` berisi paling banyak 16 gambar
(`DOCUMENT_TEXT_DETECTION`), respons dicocokkan menurut urutan dan ditolak seluruhnya bila jumlahnya tidak sama. Batch tidak
lebih murah per sel (asumsi 1 gambar = 1 unit); yang dihemat putaran jaringan, permintaan token, dan baris log. Satu panggilan
= satu baris `worksheet_extraction_logs` = satu jatah `GOOGLE_VISION_MAKS_PER_SESI`; sisa jatah dihitung sebelum mengirim.

**Batas** (config `ocr.awan_sel`, tanpa env baru): `maks_sel_per_permintaan` 48, `maks_sel_per_scan` 80 (hitungan LUNAK di cache,
TTL 30 hari, bisa hilang bersama cache; pagar biaya, bukan catatan resmi), `margin_px` 4. Jatah dan batas kegagalan per lembar
SATU kolam dengan jalur foto utuh (`GOOGLE_VISION_MAKS_PER_SESI`, `GOOGLE_VISION_MAKS_GAGAL_PER_SESI`, juga tidak dikunci):
satu panggilan berhasil lewat jalur mana pun mengurangi sisa jatah lembar itu untuk kedua jalur (dikunci tes dua arah).

**Batas piksel citra** (config `ocr.maks_piksel_citra`, tingkat atas, tanpa env baru): **16.000.000 piksel**, lebar x tinggi,
dibaca dari HEADER sebelum citra didekode. Foto HP 12 MP (4000x3000) dan 4608x3456 lolos; 48 MP (8000x6000) dan di atasnya
ditolak. Alasannya memori, bukan ukuran berkas: GD memakan ~4 byte per piksel, jadi JPEG 750 KB bisa berisi 48 MP dan
butuh ~190 MB, sedangkan `memory_limit` produksi 128 MB; kehabisan memori itu fatal (500 polos tanpa `fallback_manual`).
Citra yang melebihi batas, sisinya nol, atau bukan citra yang terbaca dijawab `422 citra_rusak` + `fallback_manual: true`,
Google tidak dihubungi, dan penolakannya tercatat di log tanpa isi gambar. Tidak ada kode galat baru. Pengaman yang sama
(`App\Support\PengamanCitra`) dipakai juga oleh `GET /worksheet-scans/{id}/crop` (`422 Citra hasil pindai rusak.`) dan oleh
penebalan tanda tangan sertifikat (citra terlalu besar dibiarkan apa adanya, sertifikat tetap terbit).

**Hasil pindai tanpa sesi kalibrasi** (`calibration_session_id` null) diizinkan dan DIKUNCI tes: jatah per lembar dan batas
kegagalan per lembar tidak berlaku karena tidak ada lembar yang dihitung. Pagarnya tinggal limiter `ocr-sel-awan` (4/menit per
akun) dan `maks_sel_per_scan` (80 sel per hasil pindai). Baris log tetap ditulis, dengan `calibration_session_id` null.
Pindai tanpa sesi adalah perilaku yang dipilih, bukan kelupaan; menutupnya perlu keputusan baru.

**Galat** (`message`, `kode`, `fallback_manual: true`; `message` kalimat tetap, pesan Google tidak diteruskan):

| HTTP | `kode` | Sebab |
|---|---|---|
| `503` | `fitur_dimatikan` / `ocr_cloud_belum_aktif` / `ocr_cloud_belum_disetel` | seperti bagian 22 |
| `503` | `citra_tidak_bisa_dipotong` | ekstensi GD tidak ada di server |
| `422` | `citra_tidak_tersimpan` / `citra_rusak` | citra hasil pindai tidak ada, tidak terbaca, atau melebihi `ocr.maks_piksel_citra` (16 MP) |
| `422` | — (validasi Laravel, tanpa `kode`) | `kunci` kosong, bukan larik, atau lebih dari batas per permintaan |
| `422` | `gambar_tidak_terbaca` | Google menolak semua potongan dalam permintaan |
| `429` | `batas_per_lembar` / `gagal_berulang_per_lembar` | seperti bagian 22 (kolam yang sama) |
| `429` | `batas_sel_per_scan` | batas sel per hasil pindai habis |
| `429` | — | limiter `ocr-sel-awan` |
| `502` | `ocr_cloud_gagal` | Google gagal, waktu habis, atau jaringan putus |

**Audit:** tiap panggilan Google masuk `worksheet_extraction_logs` (`model` = `google-vision:DOCUMENT_TEXT_DETECTION`) dengan
`unit_vision` (jumlah gambar terjawab), `ukuran_gambar_byte` (jumlah byte semua potongan), `durasi_ms`, `status`. Gambar dan
teks hasil TIDAK disimpan. Penolakan lokal (env mati, batas) masuk dengan `unit_vision` NULL. Sinyal admin
(`ocr_dihentikan`, `GET /api/admin/ocr-cloud`) dipakai bersama bagian 22.

> **Belum terbukti:** akurasi pada tulisan tangan nyata (tidak ada panggilan nyata ke Google, tidak ada foto uji berlabel
> manusia), asumsi 1 gambar = 1 unit tagihan, dan kualitas potongan sel kecil tanpa pembesaran.

---

## 22B. OCR awan atas potongan sel angka yang DIUNGGAH HP (25 Nov 2026)

**Status: kontrak ditulis lebih dulu supaya tim mobile bisa mulai; kode menyusul di PR yang sama. BAWAAN MATI, tes memakai
Google palsu.** Aditif: bagian 22 (`POST /api/ocr/halaman`, foto utuh) dan 22A (`POST /api/worksheet-scans/{id}/ocr-awan`)
tidak berubah satu huruf pun. Catatan klien: `docs/perintah-frontend-ocr-sel-awan.md`.

**Kenapa ada.** Aplikasi Lab tidak punya hasil pindai tersimpan di server: foto dan halaman utuh tidak pernah meninggalkan
HP (K-50-11), dan `POST /worksheet-scans` menolak lembar tanpa data yang tidak dihasilkan HP. Jadi `scan_id` untuk 22A tidak
pernah ada. Di sini HP memotong sendiri sel angka dari fotonya dan mengunggah HANYA potongan itu. Keputusan pemilik 24-25 Nov
2026: ke Google hanya potongan sel angka; bukan foto utuh, bukan sel identitas, bukan tanggal, bukan centang; Gemini tidak termasuk.

### `POST /api/ocr/sel-awan` — `multipart/form-data`, teknisi / Master Data / super admin

Gerbang, semuanya harus terbuka (sama dengan 22A): saklar Super Admin `pindai_lembar` DAN `ocr_cloud_sel` (`503 fitur_dimatikan`),
env `GOOGLE_VISION_AKTIF` (`503 ocr_cloud_belum_aktif`, tanpa env baru), peran (viewer `403`, tamu `401`). Bawaan mati dijamin
env. Limiter `ocr-sel-unggah`: 4/menit per akun (terpisah dari `ocr-sel-awan` milik 22A; keduanya bisa terpakai bersamaan).

| Field | Wajib | Isi |
|---|---|---|
| `template_id` | ya | kode templat, nilai `template_id` dari `GET /worksheet-templates` (pengenal yang SAMA dengan `POST /worksheet-scans`) |
| `kertas` | tidak | `cetak` (bawaan) atau `asli`; sama dengan `GET /worksheet-templates/{kode}?kertas=` |
| `kode_dokumen` | tidak | kode FM formulir asli yang dibaca HP dari kaki kertas (pemilih varian). Diabaikan untuk `cetak` |
| `equipment_id` | tidak | alat seorganisasi; bentuk templat bisa mengikuti alat. Id alat lab lain diperlakukan seperti tanpa alat |
| `jumlah_pengulangan` | tidak | 2 sampai 10, seperti di `GET /worksheet-templates/{kode}` |
| `calibration_session_id` | tidak | sesi kerja seorganisasi. Dengan sesi: jatah dan batas kegagalan per lembar berlaku (kolam yang SAMA dengan 22 dan 22A). Tanpa sesi: lihat Batas |
| `sel[n][kunci]` | ya | kunci sel templat (`tabel\|baris\|repeat\|field`), `n` = 0, 1, 2, ... |
| `sel[n][gambar]` | ya | berkas potongan satu sel, JPEG atau PNG |

Satu permintaan memuat 1 sampai `ocr.awan_sel.maks_sel_per_permintaan` (**48**) sel. Tiap `sel[n]` wajib punya `kunci` DAN `gambar`.

**Server mencocokkan tiap kunci ke templat server** (`template_id` + `kertas` + `kode_dokumen` + `equipment_id` + `jumlah_pengulangan`),
bukan ke klaim klien, dan GAGAL-TUTUP: potongan hanya dikirim ke Google bila kuncinya ada di templat DAN barisnya bertipe `angka`
(bukan `jam`). Kunci `isian|...`, `centang|...`, baris `jam`, kunci yang tidak ada di templat, dan kunci kembar TIDAK dikirim. Identitas,
alamat, nomor seri, tanda tangan, dan tanggal bukan kunci sel templat sama sekali, jadi tidak bisa dipilih lewat jalur ini.
**Keputusan: penolakan per sel, bukan seluruh permintaan.** Sel yang ditolak masuk `dilewati[]` dengan alasan, potongannya
dibuang tanpa dibaca isinya, dan sel lain tetap diproses (sama dengan 22A). Bila TIDAK ADA satu pun sel yang boleh dikirim:
`422 tidak_ada_potongan_valid` + `fallback_manual: true` (dan `dilewati[]`), Google tidak dihubungi.

**Batas potongan** (config `ocr.awan_sel`, tanpa env baru; mengubah angka = PR). Per sel, dicek di server, pelanggaran masuk
`dilewati[]` (bukan menggagalkan sel lain):

| Batas | Nilai | `dilewati[].alasan` |
|---|---|---|
| ukuran berkas per potongan | 300 KB (`maks_byte_potongan` = 307.200 byte) | `potongan_kebesaran_byte` |
| piksel per potongan (lebar x tinggi, dari HEADER) | 500.000 (`maks_piksel_potongan`) | `potongan_kebesaran_piksel` |
| bukan citra yang terbaca (rusak, format asing, sisi nol) | | `potongan_bukan_citra` |

Piksel dibaca dari header lewat `App\Support\PengamanCitra` (satu-satunya tempat decode); potongan TIDAK didekode di server, byte-nya
diteruskan apa adanya ke Google. Batas 500.000 piksel menjaga agar "potongan sel" tidak bisa berupa foto halaman yang dikecilkan
dan dikompres; plafon umum 16 juta piksel (`ocr.maks_piksel_citra`) tetap berlaku di bawahnya. Angka 300 KB / 500.000 adalah
tebakan awal yang BELUM diukur pada potongan sel foto nyata.

**Potongan tidak disimpan.** Tidak ke disk aplikasi, tidak ke database, tidak ke log; satu-satunya jejaknya berkas sementara
unggahan PHP, yang dihapus PHP di akhir permintaan. Yang tercatat hanya hitungan (lihat Audit).

**`200`** — bentuk per sel SAMA dengan 22A: `hasil[]` `{kunci, teks_awan, keyakinan, status, teks_normal, nilai_awan, dinormalkan,
alasan[]}`, `dilewati[]` `{kunci, alasan}`, dan `meta` `{sumber, fitur, unit, jumlah_dikirim, jumlah_panggilan, usulan: true,
sebagian, sisa_sel_lembar}`. Beda dengan 22A: tidak ada `dilewati_otomatis` dan `sisa_sel_scan` (tidak ada hasil pindai di server;
pemilihan sel sepenuhnya di tangan HP), dan `sisa_sel_lembar` menggantikannya.

- `teks_awan` = teks Google APA ADANYA (`null` bila Google gagal untuk sel itu, `""` bila tak ada tulisan; sel kosong tetap kosong).
  `teks_normal` / `nilai_awan` = bentuk angka murni dari `NormalisasiAngka` bila lolos, selain itu `null`; `dinormalkan: true`
  bila bentuknya beda dari `teks_awan`. Tidak ada koreksi diam-diam (aturan `AGENTS.md`).
- `status` paling tinggi `kuning`, tidak pernah `hijau` (tulisan tangan); `merah` untuk teks yang tidak lolos normalisasi,
  `keyakinan` < `ocr.ambang.kuning` (0,60) atau tidak ada, dan sel yang ditolak Google; `kosong` bila Google tidak melihat tulisan.
- **Semua ini USULAN.** Server tidak menulis nilai sel apa pun; HP menampilkan, teknisi mengonfirmasi.
- `meta.sebagian: true` bila Google gagal di tengah (sel yang belum terbaca ada di `dilewati`, alasan `google_gagal`).
- `dilewati[].alasan` selain tabel batas di atas: `kunci_kembar`, `tidak_ada_di_templat`, `isian_tidak_dikirim`,
  `centang_tidak_dikirim`, `bukan_sel_angka`, `melebihi_batas_lembar`, `jatah_lembar_habis`, `google_gagal`.

**Batas per lembar.** (1) Dengan `calibration_session_id`: jatah panggilan dan batas kegagalan per sesi yang SAMA dengan 22 dan 22A
(`GOOGLE_VISION_MAKS_PER_SESI`, `GOOGLE_VISION_MAKS_GAGAL_PER_SESI`; satu panggilan Google = hingga 16 sel). (2) Hitungan sel LUNAK di
cache (bisa hilang bersama cache; pagar biaya, bukan catatan resmi): `maks_sel_unggah_per_lembar` = **160** sel per sesi (TTL 30
hari), atau tanpa sesi `maks_sel_unggah_tanpa_sesi_per_hari` = **240** sel per akun per hari. Angka 160 dan 240 adalah tebakan
awal (dua kali batas 22A), belum diukur. Sel yang tidak muat dilaporkan di `dilewati` (`melebihi_batas_lembar`); bila tidak ada
sisa sama sekali: `429 batas_sel_per_lembar`.

**Galat.** Semuanya `{message, kode, fallback_manual: true}` kecuali dua yang dihasilkan middleware bersama (`503 fitur_dimatikan`
dan jawaban `401`/`403` peran), yang tidak membawa `fallback_manual`: **klien memperlakukan SETIAP jawaban bukan-2xx dari endpoint
ini sebagai "jatuh ke pembaca di HP / isi manual"**. `message` kalimat tetap; pesan Google tidak diteruskan.

| HTTP | `kode` | Sebab |
|---|---|---|
| `503` | `fitur_dimatikan` / `ocr_cloud_belum_aktif` / `ocr_cloud_belum_disetel` | seperti bagian 22 |
| `422` | `permintaan_tidak_valid` | field wajib hilang, `sel` kosong atau lebih dari 48, `kunci` bukan teks, `gambar` bukan berkas. Membawa `errors` (nama field -> daftar kalimat, bentuk galat validasi Laravel; kunci bersarang seperti `sel.0.gambar`) |
| `422` | `templat_tidak_dikenal` | `template_id` / `kertas` / `kode_dokumen` tidak menghasilkan templat |
| `422` | `tidak_ada_potongan_valid` | tidak ada satu pun sel yang boleh dikirim (semuanya ada di `dilewati`) |
| `422` | `gambar_tidak_terbaca` | Google menolak semua potongan dalam permintaan |
| `404` | `sesi_tidak_ditemukan` | sesi tidak ada atau milik organisasi lain (jawabannya SAMA persis) |
| `403` | `bukan_sesi_anda` | teknisi memakai sesi teknisi lain |
| `429` | `batas_per_lembar` / `gagal_berulang_per_lembar` | seperti 22 (kolam yang sama) |
| `429` | `batas_sel_per_lembar` | hitungan sel lunak habis |
| `429` | `terlalu_sering` | limiter `ocr-sel-unggah` |
| `502` | `ocr_cloud_gagal` | Google gagal, waktu habis, jaringan putus, atau galat tak terduga di sisi server (tidak pernah 500 polos dari jalur ini) |

**Batas PHP yang harus diketahui klien.** `max_file_uploads` PHP (bawaan **20**, `Dockerfile` hanya menyetel `upload_max_filesize` dan
`post_max_size`) membuang diam-diam berkas ke-21 dan seterusnya dalam satu permintaan. Server mendeteksinya sebagai `gambar`
yang hilang (`422 permintaan_tidak_valid`). Sampai nilai itu dinaikkan di server, **kirim paling banyak 20 sel per permintaan**
(dua permintaan untuk 40 sel; limiter 4/menit cukup). Batas 48 di atas adalah batas aplikasi, bukan jaminan bahwa PHP menerimanya.

**Audit:** sama dengan 22A. Tiap panggilan Google masuk `worksheet_extraction_logs` (`model` = `google-vision:DOCUMENT_TEXT_DETECTION`) dengan
`unit_vision`, `ukuran_gambar_byte` (jumlah byte potongan yang DIKIRIM), `durasi_ms`, `status`, `calibration_session_id` (boleh NULL).
Gambar dan teks hasil TIDAK disimpan. Penolakan lokal (env mati, batas) masuk dengan `unit_vision` NULL. Sinyal admin
(`ocr_dihentikan`, `GET /api/admin/ocr-cloud`) dipakai bersama bagian 22.

> **Belum terbukti:** akurasi pada tulisan tangan nyata, asumsi 1 gambar = 1 unit tagihan, dan kualitas potongan hasil crop di HP
> (resolusi, margin, kompresi). Penyalaan di produksi menunggu pemilik (`AGENTS.md` §OCR awan butir 4): potongan angka tabel tetap
> meninggalkan server walau sel identitas tidak pernah dikirim.

---

## 22C. Studio: tambah kemampuan kalibrasi (CMC) — `POST /api/studio/kemampuan` (9 Des 2026)

Token Studio, `role:super_admin`, throttle `studio-kemampuan-tulis` (20/menit/akun). Kontrak lengkap Studio:
`docs/perintah-frontend-studio-pengguna.md` §4. Rute lab `POST /categories/{kode}/kemampuan` tetap hanya nama
dan tertutup untuk token Studio; aturan nama alat dipakai bersama (`KemampuanKalibrasiRequest`).

```json
POST /api/studio/kemampuan
{ "kategori_kode": "panjang", "nama_alat": "Mikrometer Luar", "alasan": "Alat baru",
  "parameter": null, "satuan": "mm", "range_min": 0, "range_max": 25, "range_note": null,
  "ketidakpastian_terbaik": 0.002, "satuan_ketidakpastian": "mm", "faktor_cakupan": 2,
  "metode": null, "keterangan": null }
```

`201 { "message": "Kemampuan ditambahkan.", "data": { id, kategori_kode, kategori_nama, nama_alat, parameter,
range_min, range_max, range_note, satuan, ketidakpastian_terbaik, satuan_ketidakpastian, faktor_cakupan,
metode, keterangan, sumber: "admin", tanpa_cmc, dari_akreditasi } }`. Wajib: `kategori_kode`, `nama_alat`,
`alasan`. `422` validasi / nama kembar / kategori tak dikenal, `403` bukan super_admin atau bukan token Studio.

### 22C.1 `PUT /api/studio/kemampuan/{id}` — identitas ikut bisa diubah (10 Des 2026)

Keputusan pemilik 9 Des (`docs/permintaan-user-7.md` §62/§63): semua di Studio bisa disunting, berlaku langsung,
sertifikat lama tidak berubah. Body PUT kini menerima juga `kategori_kode`, `nama_alat`, `parameter` (semua opsional,
aturan sama dengan POST; nama dirapikan spasinya). `alasan` tetap wajib. Respons dan audit (`diubah`, nilai lama/baru
per kolom, `kategori_kode` bukan id) tidak berubah bentuk.

- Nama kembar dalam kategori + lab (tanpa peduli huruf besar-kecil), atau kombinasi nama+parameter kembar: `422`
  `errors.nama_alat` / `errors.parameter` ("Nama alat \"X\" sudah ada di kategori ini."). Kategori tak dikenal / milik lab lain: `422`.
  Baris lab lain: `404`; bukan super_admin: `403`.
- Alat mencocokkan CMC lewat NAMA (`equipments.nama_alat_kemampuan`). Ganti nama ikut mengganti rujukan alat lab itu
  (kategori lama + nama lama) dalam transaksi yang sama; jumlahnya dikembalikan di `alat_ikut_diganti` (level atas respons, 0 bila nama tidak berubah) dan dicatat di `new_data.alat_ikut_diganti` pada audit.
  Ditolak `422` dengan `kode` bila akan memutus kecocokan: `kemampuan_nama_dipakai_baris_lain` (baris lain masih
  bernama sama dan dipakai alat), `kemampuan_nama_ganti_profil` (nama baru dikenali profil hitung lain),
  `kemampuan_kategori_dipakai_alat` (pindah kategori saat ada alat merujuk). Semuanya memuat `jumlah_alat`. Tambahan `kemampuan_nama_kanonik`: baris yang namanya nama kanonik sebuah profil hitung (mis. `Vernier Caliper`, `Autoklaf`) tidak bisa diganti nama/kategorinya sama sekali, ada alat tertaut atau tidak (rumus mencari baris CMC lewat nama itu); parameter dan angka tetap bisa diubah.
- Baris `akreditasi`: mengubah identitas juga butuh `konfirmasi_lampiran: true` (sama dengan angka lampiran).
- Sertifikat terbit, `uncertainty_calculations`, dan sesi tersimpan tidak disentuh.

## 22D. Studio: ringkasan Beranda — `GET /api/studio/ringkasan` (14 Des 2026)

Satu request menggantikan 9 GET paralel `per_page=1` yang dipakai Beranda hanya untuk angka lencana. Token Studio,
`role:super_admin` (peran lain `403`, tanpa token `401`), throttle `studio-baca`. Hanya organisasi pemanggil;
hasil di-cache 30 detik per organisasi (cache store bawaan; `meta.cache_detik`). Tidak ada parameter.

```json
{ "data": { "akun_menunggu": 1, "pengajuan_akun": 0, "penetapan_menunggu": 0, "pengguna": 5, "pelanggan": 12,
            "alat": 80, "kemampuan": 40, "sesi_disetujui": 33, "sesi_menunggu_approval": 4 },
  "meta": { "cache_detik": 30 } }
```

Tiap angka = `meta.total` daftar aslinya tanpa saringan lain: `akun_menunggu` (`/studio/akun-menunggu`),
`pengajuan_akun` (`/studio/admin/pengajuan-akun`, status menunggu), `penetapan_menunggu` (penetapan `menunggu_tm` di
`/studio/parameter-metode`), `pengguna`, `pelanggan` (`/studio/customers`), `alat` (`/studio/equipments`), `kemampuan`,
`sesi_disetujui` / `sesi_menunggu_approval` (`/studio/sesi?status=`). Satu hitungan gagal = `null` untuk angka itu saja
(hasil tidak di-cache). Angka bisa tertinggal sampai 30 detik dari daftar aslinya. Kontrak lama tidak berubah.

### 22D.1 `ETag` pada GET workbook (14 Des 2026)

`GET /api/studio/workbook`, `/workbook/{id}`, dan `/workbook/{id}/lembar/{lembar}` kini membawa `ETag` dan
`Cache-Control: private, no-cache`. Klien yang mengirim `If-None-Match` dengan ETag itu mendapat `304` tanpa isi bila data
tidak berubah (ETag lembar mencakup isi sel + rentang baris). Bentuk `200` tidak berubah.

## 23. Studio: standar acuan per alat & Simpan langsung Data Acuan (9 Des 2026)

Keputusan pemilik 9 Des 2026 (`docs/permintaan-user-7.md` §63). Semua di grup Studio (`studio` +
`role:super_admin`). Bentuk lengkap: `docs/perintah-frontend-studio-standar-alat.md`.

| Rute | Fungsi |
|---|---|
| `GET /api/studio/alat-standar` | daftar profil alat: `{kode, nama, kode_paket_acuan, sumber: bawaan\|tabel, jumlah_standar}` |
| `GET /api/studio/alat-standar/{kode}` | identitas lengkap standar tertaut + `paket_acuan:{id, versi_aktif_id, nomor_versi_aktif}` |
| `PUT /api/studio/alat-standar/{kode}/standar` | tetapkan daftar `{standar:[{standard_id,label_cetak?,urutan?}], alasan}`; `[]` = bawaan; audit |
| `POST /api/studio/data-acuan/versi/{versi}/simulasi` | simulasi dampak (rute #366, dipakai ulang; 201) |
| `POST /api/studio/data-acuan/versi/{versi}/simpan-langsung` | `{simulasi_id, alasan, pengakuan?}` → aktif hari ini, satu orang |
| `POST /api/studio/data-acuan/paket/{kode}/pulihkan` | "Kembalikan ke setelan awal" (13 Des 2026). `{target: "awal"\|id_versi, alasan (min 10), pengakuan?}` → versi BARU berisi salinan isi target, lewat simulasi + simpan langsung, aktif hari ini; versi lama tidak diubah. 200 `data{versi_id, nomor, status, berlaku_mulai, isi_sha256, sumber_versi_id, simulasi_id, jalur:"pulihkan"}`. 422 `pengakuan_wajib` + `rincian{butir, ringkasan}` bila sertifikat terbit berubah / ada sesi gagal: tampilkan ringkasan, kirim ulang dengan `pengakuan`. Lain: 404, 409 `draf_sudah_ada`, 422 `sudah_sama`/`skema_versi_beda`/`target_belum_berlaku` |

Tabel baru `standar_profil` (N:N standar ↔ `kode_profil`). Tanpa baris untuk sebuah kode, baris
`usage_check` di `GET /api/calibrations/lembar-kerja` persis seperti sebelumnya; bentuk baris tidak
berubah. Perintah `php artisan standar-profil:semai [--jalankan]` mengisi tabel dari daftar bawaan
tiap profil (dry-run bawaan).

## 24. Studio: lembar bayangan Micrometer (Lembar Hitung fase 1)

Membandingkan hitungan PHP dengan workbook master untuk satu sesi tersimpan. **Tidak menulis apa
pun** dan tidak dipakai jalur store/preview/hitung-ulang/validator.

- `GET /api/studio/bayangan-lembar/{calibration}` — `super_admin`, throttle `studio-baca`.
  Sesi lab lain atau alat bukan Micrometer → 404.
- `php artisan studio:bayangan-lembar micrometer {--sesi=*} {--json}` — keluar gagal bila ada sesi `gagal`.

Balasan per sesi: `sesi_id`, `nomor_sesi`, `status` (`lolos`|`gagal`), `selisih[]`
`{titik_ke, kolom, php, lembar, jenis, status, penyimpangan}`. Bila workbook bisa dihitung: `workbook`,
`varian`, `titik_dibandingkan`, `catatan[]`, `penyimpangan_tercatat[]` (`lantai_cmc_cek_range`,
`panjang_sensitivitas_f61`, `umur_drift_negatif`: tanggal sesi lebih awal dari tanggal sertifikat
balok ukur, PHP memakai drift 0, master memakai umur negatif; dimaafkan hanya bila u drift lembar
persis hasil umur negatif dan turunannya cocok),
`pra_evaluasi_identik`: semua bacaan pra-evaluasi sama, profil PHP menahan, master menerbitkan. Bila tidak: `kode` + `alasan`; kode: `varian_tidak_dikenali`,
`workbook_tidak_ada`, `workbook_ganda`, `struktur_tidak_cocok`, `sel_masukan_berumus`, `sel_galat`
(termasuk nilai galat Excel dan sel yang hanya punya cache Excel karena nama terdefinisi hilang),
serta kode gagal mesin hitung Studio.

### Lembar Hitung resmi (fase 2)

Bawaan MATI: tanpa versi rumus aktif, hitungan persis seperti sebelumnya. Diaktifkan per lab:
`php artisan studio:aktifkan-lembar micrometer --organisasi= --oleh= [--mulai=Y-m-d] [--matikan] [--jalankan]`
(tanpa `--jalankan` = dry-run). `--oleh` = super admin lab itu; `--mulai` tidak boleh lampau; keempat varian wajib punya master; semua sesi Micrometer lab itu harus `lolos` bayangan dan jalur resmi. Ditolak bila `DATA_ACUAN_SUMBER=db`.
Berlaku untuk sesi ber-`tanggal_kalibrasi` mulai `--mulai`; `formula_version_id` menunjuk versi lembar.

- Bentuk respons tidak berubah. Jejak `type_b_components` bertambah baris `sumber: lembar_hitung`
  (`keterangan`, `agregasi_beda_dari_gum`, `pra_evaluasi_identik`).
- Kode peringatan sesi baru: `lembar_pra_evaluasi_identik`, `agregasi_beda_dari_gum`.
- Lembar gagal (workbook berubah/tidak ada, sel galat, waktu habis): titik masuk `belum_dihitung`
  dengan alasan `Lembar Hitung gagal: …`; tidak jatuh ke angka profil PHP.

## Operasional: kesehatan dan saklar fitur (19 Nov 2026)

Semuanya **aditif**: kunci, rute, dan izin lama tidak berubah. Latar dan keputusan:
`docs/operasional/kesehatan-sentry-saklar.md`.

### `GET /api/health` — blok `kesehatan` (tanpa auth)

Kunci baru `kesehatan`; kunci lama (`status`, `app`, `time`, `direktori_perusahaan`, `deploy`, `pelanggan`,
`realtime`, `push`, `data_acuan`, `append_only_db`, `php_versi`, `json_float_shortest`) tidak berubah.

```json
{
  "status": "ok",
  "kesehatan": {
    "db": "ok",
    "penyimpanan": "ok",
    "antrean": { "menunggu": 0, "gagal": 0, "tertua_detik": 0 },
    "sertifikat_tertunda": 0,
    "alasan": []
  }
}
```

- `status` tetap `ok` bila semuanya sehat; selain itu `degraded` dan `kesehatan.alasan` berisi kode dari
  daftar tertutup: `db_gagal`, `penyimpanan_gagal`, `antrean_macet` (job tertua yang belum jalan > 30 menit,
  atau job gagal >= 10 dalam 24 jam, atau tabel antrean tidak terbaca), `sertifikat_menggantung`
  (`menunggu_generate` tanpa PDF, sesi disetujui, > 60 menit). Ambang di `config/kesehatan.php`.
- **HTTP `503` hanya untuk `db_gagal` dan `penyimpanan_gagal`**; yang lain `200` dengan `status: degraded`.
  Kata `"status":"ok"` tidak muncul di tempat lain di respons, jadi pemantau kata kunci tidak tertipu.
- `db`: `ok`/`gagal`. `penyimpanan`: `ok`/`gagal`/`dilewati` (disk arsip di object storage `s3` TIDAK ditulisi
  dari endpoint publik; hanya disk lokal diuji tulis-hapus). Angka `null` = tidak diketahui (database mati,
  atau antrean bukan `database`). Tidak ada nama tabel, jalur berkas, atau pesan galat di respons.
- Klien yang hanya membaca `status`/`deploy.versi` tidak patah; klien yang menganggap `status` selalu `ok`
  harus menerima `degraded`.

### `GET /api/me/permissions` — field `fitur_nonaktif`

`data.fitur_nonaktif`: daftar kode fitur opsional yang sedang dimatikan Super Admin untuk lab ini
(`[]` = semua nyala). Izin baru `fitur.atur` (super admin saja). Kontrak lengkap:
[`perintah-frontend-saklar-fitur.md`](perintah-frontend-saklar-fitur.md).

### Saklar fitur — `GET` / `PUT /api/organization/fitur` (super admin saja)

| Rute | Peran | Isi |
|---|---|---|
| `GET /organization/fitur` | **super admin saja** (lain `403`) | `data.fitur[]` (`kode`, `label`, `deskripsi`, `aktif`) dan `data.fitur_nonaktif[]` |
| `PUT /organization/fitur` | **super admin saja** | Body `{fitur_nonaktif: [kode...], alasan}` menggantikan seluruh daftar; `alasan` wajib 5-400; kode tak dikenal atau fitur inti -> `422`; audit `fitur_dimatikan` / `fitur_dinyalakan` per fitur (daftar lama/baru, pelaku, alasan); throttle `fitur-saklar` 20/menit |

- Kode awal: `pindai_lembar` (`/worksheet-templates*`, `/worksheet-scans*`), `kirim_email_sertifikat`
  (`POST /certificates/{id}/kirim-email`); sejak 23 Nov 2026 juga `ocr_cloud` (`POST /ocr/halaman`, bagian 22); sejak
  25 Nov 2026 juga `ocr_cloud_sel` (`POST /worksheet-scans/{id}/ocr-awan`, bagian 22A, yang juga berada di belakang
  `pindai_lembar`). Daftar ini hanya bisa mematikan; bawaan "mati" dijamin env `GOOGLE_VISION_AKTIF`.
  Rute fitur yang mati menjawab `503` dengan
  `{"kode": "fitur_dimatikan", "fitur": "<kode>", "message": "..."}` — sesudah pemeriksaan peran (peran tanpa hak
  tetap `403`) dan sebelum route model binding.
- **Pengisian, hitung, persetujuan, dan penerbitan tidak bisa dimatikan.**
- Disimpan di `organizations.settings.fitur_nonaktif` (tanpa migrasi). Kunci itu tidak ada di daftar pengaturan
  `PUT /organization`, jadi Master Data tidak bisa menyentuhnya (`422`) dan PUT biasa tidak menghapusnya.
- Satu lab: tidak ada parameter organisasi; `organization_id` di badan diabaikan.


---

## Akun buat nyoba (seeder)

| ID pegawai | Email | Role | Status |
|---|---|---|---|
| `SDK-0001` | admin@sidik.test | admin | aktif |
| `SDK-0002` | teknisi@sidik.test | teknisi | aktif |
| `SDK-0003` | viewer@sidik.test | viewer | aktif |
| `SDK-0099` | eko@sidik.test | teknisi | **pending** (buat nyoba layar "belum disetujui") |

Password semua `rahasia123`. Login boleh pakai ID pegawai **atau** email.

Datanya juga udah keisi: **5 alat** (2 di antaranya sengaja `overdue`), 2 pelanggan, 10 kategori, 151 rentang kemampuan kalibrasi. Jadi layar Dashboard & Daftar Alat bisa langsung nampilin data asli — nggak usah pakai dummy.

---

## Yang paling penting buat disepakati sekarang

1. ✅ **`GET /api/health`** — udah ada sejak 14 Jul.
2. ✅ **`POST /api/login` pakai `identifier`** (ID pegawai **atau** email) — udah jalan, dua-duanya.
3. ✅ **Akun `pending` ditolak login di backend** (403) — udah, dan diuji pakai curl langsung (bukan cuma lewat app).
4. ✅ **User nggak bisa milih role sendiri waktu daftar** — `role` dari client diabaikan; ada test yang khusus nyoba nyelipin `"role":"admin"` waktu register, hasilnya tetap `teknisi` + `pending`.
5. ✅ **Nama field: bahasa Indonesia** — diikutin, `nama` bukan `name`. Dikunci pakai test, jadi kalau ada yang ngubah diam-diam, testnya merah duluan sebelum app-nya rusak.
6. ✅ **Nilai enum persis** — diikutin, termasuk `PASS`/`FAIL` huruf besar. **Kecuali satu**: kode kategori nggak sesingkat contoh di dokumen ini (`suhu-dan-kelembapan`, bukan `suhu`) — ambil dari `GET /api/categories`, jangan di-hardcode.
7. ✅ **CORS** — nggak disentuh, sesuai saran kamu.

### Tiga lubang yang sempat kebuka — semuanya udah ditutup 14 Jul

**1. `POST /api/logout-all`** — auth, semua role.
```json
{ "message": "Berhasil keluar dari semua perangkat.", "data": { "sesi_dicabut": 2 } }
```
Token Sanctum nggak kadaluarsa sendiri, jadi tanpa ini sesi di HP yang ilang bakal hidup **selamanya**. Mobile: taruh tombol "Keluar dari semua perangkat" di layar Profil. Sesudah manggil ini, token yang lagi dipakai ikut mati juga — jadi langsung lempar ke layar login.

**2. `organization_id` pendaftar baru sekarang langsung keisi**, nggak nunggu approve. Satu instalasi = satu PT, jadi nggak ada yang perlu dipilih. Layar profil aman, nggak bakal dapat PT kosong.

**3. Admin bisa benerin akun & nyetel ulang password** — ini penting: reset password jalannya lewat **email**, tapi login pakai **ID pegawai**. Orang yang salah ketik emailnya waktu daftar (`eko@gmial.com`) bakal kekunci selamanya kalau nggak ada yang bisa benerin.

- **`PUT /api/users/{id}`** — admin-only. Body (semua opsional): `nama`, `email`, `employee_id`, `department`, `role`, `status`. Nyetel `status: "nonaktif"` langsung mutusin sesi orangnya.
- **`POST /api/users/{id}/reset-password`** — admin-only. Body: `{ "password": "passwordbaru123" }` (min 8). Semua sesi lama user itu dicabut. Password barunya admin kasih tahu langsung ke orangnya.

Teknisi/viewer yang nembak dua endpoint itu dapat `403` — udah dites, termasuk skenario teknisi nyoba nyetel ulang password admin.

### `GET /api/worksheet-templates` — kunci tambahan `boleh_ai` dan `asli.mode` (14 Des 2026, ADDITIVE)

Tiap entri membawa `boleh_ai` (bool; `true` untuk setiap jenis yang punya lembar) dan `asli.mode` (`"peta"` bila formulir asli
terpetakan, `"ai"` bila tidak). Jenis `"ai"` dipindai lewat `POST /v1/pindai-lembar` tanpa geometri formulir; server mengenali
jenisnya dari foto (`kode_profil_terdeteksi`). Semantik `asli.boleh`/`siap_pindai`/`mode_uji` tidak berubah (aplikasi lama aman).

### `GET /api/worksheet-templates` + `/{kode}` — jenis alat dari workbook Studio (15 Des 2026, ADDITIVE)

Master Excel yang diimpor lewat `POST /api/studio/workbook/impor` dengan `kunci_jenis` dan TANPA profil kode (`kode_profil` dan
`keluarga` null) kini muncul sebagai satu entri di daftar template, `template_id` = `kunci_jenis` (mis. `tanpa-profil:nama-alat`;
pakai `rawurlencode` di path). Hanya milik organisasi pemanggil (organisasi lain tidak melihatnya; `/{kode}` = 404).

Kunci tambahan (hanya pada entri jenis ini; entri 48 profil kode TIDAK membawanya): `sumber: "workbook"`, `perlu_dicek: true`.
`GET /{kode}` juga membawa `asal_workbook` (`workbook_id`, `baris`, `kolom_titik`, `kolom_pembacaan`, `dipotong`). Klien harus
menampilkan lembar ini sebagai "turunan workbook, cek dulu": titik ukur dan jumlah pengulangan adalah tebakan dari sheet INPUT
(tabel angka konstan terpanjang; kolom angka terkiri = titik, sisanya pengulangan 1..m, satuan hanya bila judul kolom titik
memuat "(satuan)"). `siap_pindai` selalu `false` (`geometri_belum_diukur`); `boleh_ai` `true` bila ada sel. Tidak ada tabel INPUT
terbaca = `sel: []`, `boleh_ai: false`.

Perhitungan (diperbarui 15 Des 2026, ADDITIVE): bawaannya sesi jenis ini dihitung seperti alat tanpa profil (`ProfilGenerik`):
jalur CMC generik, rumus `gum-generik`; `GET /calibrations/lembar-kerja?profil=<kunci_jenis>` menjawab 200 dengan lembar turunan
workbook (`sumber: "workbook"`, `perlu_dicek: true`), bukan 422. Organisasi lain: 422 `profil_tidak_dikenal`.

**Lembar Hitung resmi.** Begitu impor selesai (jenis aktif, `.xlsm`/`.xlsx`, tanpa profil kode/keluarga), server menjalankan
gerbang paritas: mesin hitung menghitung SEMUA rumus workbook lalu mengadu hasilnya ke nilai Excel TERSIMPAN (cache) di berkas itu
sendiri, dan menjalankan jalur produksi (tulis tabel INPUT → baca kolom hasil) dengan data contoh sheet INPUT. Respons impor
`POST /api/studio/workbook/impor` mendapat kunci tambahan `lembar_hitung` (hanya untuk jenis tanpa profil kode):

- `{"status":"aktif","versi":N,"berlaku_mulai":"YYYY-MM-DD", "ringkasan":{titik, sel_dibandingkan, sel_beda, sel_rusak, sel_bergantung_waktu, sel_dilewati_mesin, ...}}`
  = lolos, langsung berlaku (tanpa pengesah kedua; `formula_versions.created_by` = pengimpor). Rumus `wb-<hash kunci_jenis>`,
  `ekspresi.mesin = "lembar_hitung"`, `ekspresi.pengikat` (sel masukan/hasil yang diturunkan) dan `ekspresi.paritas` tersimpan.
- `{"status":"tidak_lolos","kode":"paritas_beda|keluaran_tidak_ditemukan|keluaran_ambigu|...","alasan":"…","ringkasan":{…,"contoh_beda":[{sel,cache,hitung}]}}`
  = TIDAK menahan apa pun: impor tetap 201, jenis tetap `gum-generik`, versi lembar lama (bila ada) dimatikan, dan alasannya
  ditambahkan ke `catatan` workbook (diawali `PERINGATAN Lembar Hitung:`; perubahan tercatat di audit).

Berlaku untuk sesi ber-`tanggal_kalibrasi` ≥ `berlaku_mulai` milik organisasi pengimpor; sesi lebih lama dan organisasi lain tidak
berubah (angka maupun stempel `formula_version_id`). Simpan, pratinjau, `CalibrationValidator`, dan `kalibrasi:hitung-ulang` memakai
satu fungsi (`ProfilWorkbook::hitungPerGrup`) sehingga angkanya sama. Pengikat hanya mengisi kolom titik + pembacaan tabel INPUT
(sel lain tetap seperti di master) dan membaca kolom hasil berjudul rata-rata, koreksi, U95 (opsional: simpangan baku, u gabungan,
k, veff). Sel hasil rusak (#REF!, #DIV/0!, ...) tidak diperbaiki: titiknya masuk `belum_dihitung` dengan alasan, tidak jadi 0.
Workbook tidak merinci komponen budget, jadi `type_b_components` memuat satu baris `lembar_hitung`; `GumCalculator` jadi pengawas
(peringatan sesi `agregasi_beda_dari_gum` bila U95 berbeda). Jalankan ulang gerbang / matikan:
`php artisan studio:aktifkan-lembar <kunci_jenis> --organisasi=ID --oleh=EMAIL_SUPER_ADMIN [--jalankan] [--matikan] [--mulai=]`.

## Perubahan perilaku 15 Des 2026: tanpa pengesahan orang kedua

Keputusan pemilik (arahan Pak Rohman: tim mau cepat). Simpan = langsung berlaku oleh yang menyimpan; simulasi/paritas hanya INFO.

- `POST /api/studio/data-acuan/versi/{v}/simpan-langsung`: `simulasi_id` kini opsional (hanya dicatat); simulasi dijalankan server bila belum terbaru, galatnya tidak menghalangi. Tidak ada lagi `simulasi_belum_ada`, `simulasi_tidak_cocok`, `simulasi_kedaluwarsa`, `pengakuan_wajib`. `alasan` tetap wajib (min 10).
- `POST /api/data-acuan/versi/{v}/aktifkan` dan `/api/studio/data-acuan/versi/{v}/aktifkan` (baris lama `diajukan`): tidak lagi 422 `pengesah_ikut_menyunting`, simulasi/pengakuan tidak wajib. Konfirmasi sandi tetap (keamanan akun).
- `POST /api/studio/formulir/versi/{v}/aktifkan`: `simulasi_id` opsional; simulasi/pengakuan tidak memblokir.
- `POST /api/studio/rumus/{id}/versi`: `langsung_aktif: true` kini dihormati (sebelumnya selalu draf); `setujui` lama tetap.
- `POST /api/studio/parameter-metode/{kunci}/penetapan`: langsung `disetujui` (`keputusan_oleh` = penyimpan); `setujui` tetap untuk baris `menunggu_tm` lama. Aturan tidak berlaku surut tetap.
- Tidak berubah: Setujui sesi oleh Master Data, `PemisahanWewenang::periksaPersetujuan`, persetujuan akun mendaftar sendiri.

## `POST /api/v1/pindai-lembar` — pemetaan semantik berbasis daftar field (15 Des 2026)

Keputusan pemilik: pemetaan nilai tulisan tangan ke field TIDAK bergantung pada bentuk tabel/geometri kertas.
Server mengirim ke model DAFTAR FIELD lengkap (dari skema profil, ditambah `daftar_field` dari aplikasi); model
memetakan tiap nilai tertulis ke id field menurut makna (label baris/kolom, S/T, titik, pengulangan, satuan), termasuk
tata letak selang-seling ABBA dan dua separuh berdampingan. Semua perubahan ADDITIVE: kunci lama tidak berubah.

**Request (multipart), kunci baru opsional**

| Kunci | Bentuk |
|---|---|
| `daftar_field` | JSON string (multipart) ATAU array: `[{kunci, label?, satuan?, tipe?: angka\|teks\|tanggal, kelompok?, titik?, pengulangan?, peran?, tahap?, urutan?}]`. Maks 1500 butir; butir tanpa `kunci`/kembar dibuang diam-diam (bukan 422). Dengan `kode_profil`/`petunjuk_alat` yang dikenal: butir ditambahkan ke skema profil (kunci yang sudah ada di profil dilewati). Tanpa profil: daftar ini sendiri jadi sasaran, jawabannya di `semantik.bidang[kunci]`. |
| `equipment_id` | integer, opsional (additif, 17 Des 2026). Alat yang dikalibrasi; dimuat HANYA di organisasi pemanggil. Bentuk lembar sebagian profil bergantung alat (Timbangan: tangga titik dari `range_max`). Id organisasi lain / tak ada / tanpa id = perilaku sama, tanpa 403/404. Bukan bilangan bulat = 422. Kunci cache hasil ikut hash bentuk lembar hanya bila alat mengubahnya. |

Perubahan respons additif (17 Des 2026): (1) baris tabel yang semua `titik_ukur`-nya kembar (Timbangan tanpa alat: 0) kini `titik_ukur: null` + `baris_ke`; (2) tabel dengan `titik_bisa_diubah` mendapat kolom sasaran `nominal` (`pengulangan: 0`) untuk nominal tercetak; (3) sel `tb` yang tabelnya tak dikenal dipilah ke tabel skema menurut sebutan judul kolom (`database/data/pindai-sinonim.json` > `tabel`), nilai dan `raw_text` tidak berubah.

**Response, kunci tambahan di `data.semantik`**: `peta: "daftar_field"`; tiap nilai (`bidang[kunci]` dan `tabel[].sel[]`) membawa
`teks_mentah` (salinan persis `raw_text`: "25,50" tetap "25,50", nol di belakang koma utuh), `ragu`, `alasan`, dan `catatan`
(informasi konteks: `titik_beda_cetak`, `urutan_baris`, `desimal_melebihi_resolusi`, `pencilan_pengulangan`, ... TIDAK membuat `ragu`).
`bukan_lembar` (bool) dan `identitas_lembar {nama_alat, judul}` juga ada di `semantik`.

**`ragu` hanya soal keterbacaan tulisan**: `keyakinan_rendah`, `tak_terbaca`, `dicoret_diganti`, `coretan`, `duplikat` (dua jawaban untuk satu id),
`baca_ulang_beda`. BUKAN karena jumlah digit/desimal, posisi di tabel, peran S/T yang disimpulkan, atau pencilan. Nilai terbaca tanpa kotak (`bbox`)
tetap dipakai.

**Foto apa pun (tidak pernah 5xx karena isi foto/jawaban model)**

- Foto bukan lembar kerja: 200, `data.bukan_lembar: true`, `data.alasan_kosong: "bukan_lembar_kerja"`, `tabel: []`, `identitas: []`,
  `semantik.bidang/tabel` kosong, tanpa baca ulang. (Kuota: pembacaan utama + semantik sudah terpakai sebelum server tahu.)
- Jawaban model rusak/terpotong/bukan skema di KEDUA bacaan: 200, `data.alasan_kosong: "jawaban_tak_terbaca"`, sel kosong.
  Hanya bacaan tabel lama yang gagal tetapi peta semantik jadi: 200, `alasan_kosong: "bacaan_tabel_gagal"`, `tabel: []`, `semantik` terisi.
- Lembar jenis lain dari profil yang diminta: tetap dipetakan ke field yang diminta menurut makna, plus
  `data.kode_profil_terdeteksi`, `data.sumber_deteksi`, `data.profil_beda: true`, dan
  `data.daftar_field_terdeteksi {profil, field[{kunci,label,satuan,tipe}], tabel[{kunci,judul,kolom[],titik[],pengulangan[]}]}`.
- Tetap 502 `pembaca_awan_gagal` (HP jatuh ke ML Kit): koneksi/HTTP Gemini gagal, atau galat tak terduga di server (dilaporkan ke log).

**Teks asli pembacaan di sesi**: `pembacaan_mentah[].pembacaan_teks` (additive, GET sesi). Terisi bila aplikasi mengirim
`measurements[].ocr[].raw_text` berupa angka murni yang bernilai sama dengan pembacaan yang disimpan ("25,50" untuk 25.5);
selain itu `null` (tebakan mesin yang dikoreksi teknisi bukan teks pembacaan; field `ocr_raw_text` tetap membawa tebakan mesin apa adanya).
Perhitungan tetap memakai angka `pembacaan`. Tanpa migrasi: memakai kolom `raw_measurements.ocr_raw_text` yang sudah ada.
**Aplikasi wajib mengirim `ocr[i].raw_text` = `teks_mentah` hasil pindai (yang sudah dikonfirmasi teknisi) agar nol di belakang koma terjaga.**
Pembacaan yang diketik manual tanpa `raw_text` tidak punya teks asli di server (hanya angka).

### Mode 1-pass + hybrid lite -> standar (15 Des 2026)

- **Satu panggilan Gemini per foto** (bawaan, `GEMINI_PINDAI_SATU_PASS=true`): foto dibaca SEKALI dan tiap nilai tertulis dipetakan ke id field.
  `nama_alat`/`judul`/`identitas`/`tabel` (kontrak lama) disusun dari jawaban yang sama; `semantik` terisi penuh. Saklar ini MENANG atas
  `GEMINI_PINDAI_SEMANTIK` / `GEMINI_PINDAI_BACA_ULANG` / `GEMINI_BACA_GANDA` (termasuk override Studio): nilai lama di dashboard tidak lagi
  membuat 2-3 panggilan. Mati hanya lewat `GEMINI_PINDAI_SATU_PASS=false` (kembali ke mode lama). Tanpa `kode_profil` dan tanpa `daftar_field`
  (deteksi dari foto): satu panggilan transkripsi yang MENGENALI lembarnya (`kode_profil_terdeteksi`), tanpa `semantik`; klien mengirim ulang
  dengan `kode_profil`.
- **Model**: bawaan `gemini-3.5-flash-lite` (`GEMINI_PINDAI_MODEL`). Hasil lite yang buruk dieskalasi OTOMATIS ke `gemini-3.8-flash`
  (`GEMINI_PINDAI_MODEL_STANDAR`, prompt sama, 1-pass), dan hasil standar yang dipakai. Diukur dari jawaban lite, bukan dari daftar jenis lembar:
  rasio nilai tertulis yang menemukan field `< 0,8` (`GEMINI_PINDAI_ESKALASI_MIN_TERPETAKAN`), atau rasio ragu `> 0,2`
  (`GEMINI_PINDAI_ESKALASI_MAKS_RAGU`), atau jawaban lite rusak/tak valid/HTTP gagal (waktu habis tidak dieskalasi). `GEMINI_PINDAI_ESKALASI=false`
  mematikan. Eskalasi dilewati bila panggilan pertama sudah > 45 s atau kuota tak cukup (hasil lite dikembalikan, bukan 5xx).
  `GEMINI_PINDAI_LANGSUNG_STANDAR=kode1,kode2` (kosong bawaan) = jenis yang langsung ke standar; server juga mengingat jenis yang tereskalasi 2x
  berturut-turut selama 12 jam (cache, tanpa kolom DB).
- **Thinking** (`GEMINI_PINDAI_THINKING`, parameter `generationConfig.thinkingConfig.thinkingLevel`): serendah yang diizinkan per model
  (docs ai.google.dev/gemini-api/docs/thinking, 15 Des 2026): lite `minimal`; 3.8-flash `low` (`minimal` ditolak 400, otomatis diturunkan ke `low`).
- **Kuota**: tiap panggilan (lite + eskalasi) dihitung ke kuota harian/bulanan. `data.model` = model yang hasilnya dipakai.
- **Log `pindai-lembar-gemini`** (tanpa isi): `model`, `model_awal`, `eskalasi`, `alasan_eskalasi` (`terpetakan_rendah|ragu_tinggi|jawaban_rusak:<sebab>|tanpa_nilai_terbaca|jenis_langsung_standar`),
  `eskalasi_dibatalkan` (`waktu|kuota`), `jumlah_panggilan`, `panggilan_rinci[{model, token_masuk, token_keluar, sebab}]`, `token_masuk`/`token_keluar` (total).
- **Tanpa kehilangan bacaan (17 Des 2026)**: eskalasi yang gagal (5xx/429, waktu habis, jawaban rusak) TIDAK menjatuhkan hasil lite; panggilan eskalasi
  dipotong supaya selesai 3 detik sebelum tenggat 68 s. Lite yang gagal 429/5xx dicoba satu kali di model standar (`alasan_eskalasi`
  `jawaban_rusak:<sebab>`); jenis yang langsung ke standar dan gagal jatuh ke lite (`cadangan_lite:<sebab>`); deteksi dari foto: transkripsi lite 5xx/429 dicoba
  di model standar. Semua tunduk pada kuota dan sisa waktu; dua-duanya gagal = 502 seperti sebelumnya.
- **Tulisan yang tak menemukan field (additive)**: nilai tertulis yang tak menemukan field/kolom/tabel skema dicatat di `semantik.sel_tak_terpetakan`
  (`[{tabel, kolom, titik_teks, pengulangan, teks_mentah, status}]`, teks persis, hanya bila ada) dan `semantik.peringatan` memuat `{kode: "angka_tak_terpetakan", jumlah: N}`.
  Nilai itu TIDAK ditambahkan ke kontrak lama `tabel` (klien mencocokkan tabel menurut bentuk; sel salah alamat lebih buruk dari sel kosong). Tidak ada nilai dikarang atau dinormalkan.
  Log: `cadangan_utama` = `cadangan_standar:<sebab>` bila transkripsi deteksi-dari-foto jatuh ke model standar.
- **Lembar yang diedit di Studio ikut kamera**: skema pindai profil memakai judul/label/satuan/jumlah ulangan Studio lab pengguna (`PerubahanLembarKerja`); `kode` field tetap.
  Bila ada perubahan, `kunci_cache` skema = `<profil>+lk:<hash>` sehingga hasil cache lama tidak disajikan. `GET /worksheet-templates[/{kode}]` dan
  `batas_titik.tabel[].pengulangan.bawaan` di `GET /calibrations/lembar-kerja` juga mengikuti perubahan itu.

### `pembacaan_teks` (teks pembacaan persis) — revisi 15 Des 2026

Menggantikan keterangan sebelumnya di atas (yang bergantung pada `ocr[].raw_text`).

- **Kirim** (POST/PUT sesi): `measurements[].pembacaan_teks: [string|null, ...]` sejajar `pembacaan`; untuk grid sensor juga
  `measurements[].sensor_grid[].pembacaan_teks` sejajar `sensor_grid[].pembacaan`. Opsional, additive. Deret per peran (`*_ocr`) belum punya padanan teks.
- **Validasi**: teks dipakai hanya bila angka murni (digit, tanda, satu koma/titik) yang bernilai SAMA dengan pembacaan pada indeks itu. Selain itu
  teksnya diabaikan (nilai angka tetap berlaku) dan request TIDAK ditolak; bentuk bukan daftar juga diabaikan.
- **Simpan**: kolom baru `raw_measurements.pembacaan_teks` (varchar 64, nullable, migrasi additive). Tidak memakai `ocr_raw_text`: itu tebakan mesin
  (dibandingkan dengan angka akhir oleh `ocr:akurasi-kamera`) dan tidak pernah ditimpa. Hitungan tetap memakai angka.
- **GET sesi**: `pembacaan_mentah[].pembacaan_teks` = teks tersimpan; baris lama tanpa kolom ini memakai `ocr_raw_text` bila angkanya sama; selain itu `null`.

## 25. Studio: Lembar kerja alat — `/api/studio/lembar-kerja` (16 Des 2026)

Studio menampilkan lembar tiap alat persis seperti di HP dan mengubah teks tampilannya; HP langsung memakainya (tanpa update app).
Gerbang: token Studio + `role:super_admin` (selain itu 403). Lab lain tidak pernah terlihat. Simpan = berlaku langsung untuk lembar yang
dibuka sesudahnya (tanpa pengesah kedua, keputusan 15 Des); sesi yang sudah dibuat tidak diubah. Bentuk HP tetap `GET /api/calibrations/lembar-kerja`
(`perubahan aktif` diterapkan sebelum penyusunan dua halaman). `kode` field/bagian dan semua angka tidak pernah berubah.

- `GET /studio/lembar-kerja` → `{data:[{profil, nama, kode_dokumen, jumlah_perubahan, diubah_pada|null, diubah_oleh|null}]}` (urut nama).
- `GET /studio/lembar-kerja/{profil}` → `{data:{profil, nama, bentuk, asli, perubahan, bisa_diubah, versi}}`. `bentuk` = yang diterima teknisi (sudah
  memakai perubahan), `asli` = tanpa perubahan, `perubahan` = objek aktif (`{}` bila belum ada), `versi` = nomor versi aktif atau `null`. 404 bila profil tak dikenal.
  `bisa_diubah`: `field_terkunci` (semua `kode` field; tidak boleh dihapus/disembunyikan), `titik` (selalu `false`), `pengulangan` + `pengulangan_min/maks`
  (`true` hanya bila `batas_titik` profil menyatakan rentang min < maks: ph_meter, turbidimeter, chlorine_meter, refractometer, viscometer, do_meter,
  gas_detector, timer_stopwatch; selain itu `false`/`null`).
- `PUT /studio/lembar-kerja/{profil}` body `{perubahan:{judul?, bagian?:{kode:{judul}}, field?:{kode:{label?, satuan?}}, jumlah_pengulangan?}, catatan?}`.
  `perubahan` MENGGANTIKAN set sebelumnya (kirim set lengkap; `{}` = semua asli). Nilai yang sama dengan asli tidak dihitung. `satuan` hanya teks tampilan
  (null/kosong = tanpa satuan). Respons 200 = detail baru. 422 `{message, errors}`, kunci galat `perubahan.<jalur>` (mis. `perubahan.field.<kode>.label`): label/judul kosong atau
  >200 huruf, id bagian/field tak ada, kunci tak dikenal, `titik` (belum/tak diizinkan), `jumlah_pengulangan` di luar batas atau profil tak mengizinkan,
  `hapus`/`sembunyi` pada field terkunci.
- `GET /studio/lembar-kerja/{profil}/riwayat` → `{data:[{versi, diubah_pada, diubah_oleh, catatan, ringkas:[string]}]}` (terbaru dulu).
- `POST /studio/lembar-kerja/{profil}/kembalikan` body `{versi:int|null}` (`null` = bentuk asli; `versi` wajib dikirim). Melahirkan versi BARU berisi perubahan
  versi target; versi lama tidak ditimpa. 422 bila nomor versi tak ada di lab ini. Respons 200 = detail baru.

Penyimpanan: paket `lembar.<profil>` + versi `jenis = bentuk` di tabel versi acuan (tanpa migrasi); satu versi `aktif`, sisanya `pensiun`; tiap
simpan tercatat di `paket_acuan_log` (pelaku, waktu, catatan, perubahan sebelum/sesudah). Belum tercakup: `GET /worksheet-templates/{kode}` (pindai foto) memakai judul/label bawaan.
