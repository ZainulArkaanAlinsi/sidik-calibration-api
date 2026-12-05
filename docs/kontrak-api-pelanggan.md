# Kontrak API — SIDIK Pelanggan (`/api/pelanggan/v1`)

> Versi 0.4 · 16 Sep 2026 · Cakupan: **M1-03 s/d M1-09** (auth, akun, undangan, anggota, hapus akun).
> Endpoint alat, sertifikat, permintaan, dan pesan menyusul di Fase 6.

Dokumen ini buat @ZainulArkaanAlinsi (Flutter, repo `sidik-pelanggan-mobile`).
Isinya endpoint yang SUDAH jalan di server, bukan rencana.

Berbeda dari `docs/kontrak-api.md` (app internal teknisi): **base URL-nya lain,
tokennya lain, dan akunnya lain.** Satu akun tidak bisa dipakai di dua aplikasi —
itu disengaja, lihat §2.

**Kalau ada yang mau diubah, kabarin dulu.** Contoh JSON di bawah bukan diketik
tangan: dia disalin dari `tests/Fixtures/pelanggan/*.json`, yang diadu ulang tiap
kali suite jalan (`KontrakResponsPelangganTest`). Jadi kalau dokumen ini dan
server berbeda, yang salah dokumennya — dan testnya sudah merah duluan.

---

## 0. Aturan umum

**Base URL**: `/api/pelanggan/v1`. Waktu dev dari emulator Android:
`http://10.0.2.2:8000/api/pelanggan/v1`.

**Header yang selalu dikirim**:

```
Authorization: Bearer <token>      (kecuali endpoint §1)
Accept: application/json
X-App-Versi: 1.0.0+12
X-Request-Id: <uuid v4>
```

**Sukses** selalu dibungkus `data`; list menambah `meta` paginasi Laravel.

**Error 422** bentuknya bawaan Laravel (`message` + `errors` per field).

**Error selain 422 SELALU punya `kode`** — dan `kode` itulah yang dipakai
aplikasi buat bercabang, **bukan `message`**:

```json
{ "kode": "email_belum_diverifikasi", "message": "Email Anda belum diverifikasi. …" }
```

Alasannya: aplikasi yang sudah terpasang di HP orang tidak bisa disuruh ikut
berubah hari itu juga. Kalimat Indonesianya boleh diperbaiki kapan saja; `kode`
tidak (NFR-12).

### Daftar `kode` yang sudah dipakai

| `kode` | HTTP | Kapan | Yang harus dilakukan aplikasi |
|---|---|---|---|
| `belum_tersedia` | 503 | `FITUR_PELANGGAN` mati | Layar "belum tersedia", jangan retry otomatis |
| `versi_aplikasi_usang` | 426 | Di bawah `versi_minimum` | Layar wajib update (S21) |
| `terlalu_sering` | 429 | Rate limit | Tampilkan hitung mundur, jangan retry langsung |
| `kredensial_salah` | 401 | Email/sandi salah | "Email atau sandi salah" — jangan bedakan |
| `email_belum_diverifikasi` | 403 | Akun `pending_email` | Lempar ke layar OTP (S05 langkah 3) |
| `akun_nonaktif` | 403 | Nonaktif / dihapus | Layar kontak PT Sidik |
| `bukan_akun_pelanggan` | 403 | Akun lab masuk di sini | "Pakai aplikasi teknisi" |
| `bukan_aplikasi_ini` | 403 | Token dari aplikasi lain | Paksa keluar, hapus token lokal |
| `sesi_berakhir` | 401 | Token nganggur > 30 hari | Ke layar masuk, **draf lokal jangan dihapus** |
| `token_lama` | 401 | Token lama lewat masa transisi | Sama seperti `sesi_berakhir` |
| `otp_salah` | 422 | Kode salah / kedaluwarsa / sudah dipakai | Kosongkan field, izinkan coba lagi |
| `otp_terkunci` | 429 | Salah 5 kali | Hitung mundur 15 menit |
| `sandi_lama_salah` | 422 | Ganti sandi, sandi lama meleset | Tandai field sandi lama |
| `akun_belum_diverifikasi` | 403 | Token `pelanggan:menunggu` menyentuh data | Kembali ke S06 |
| `undangan_tidak_berlaku` | 422 | Kode undangan salah / kedaluwarsa / sudah dipakai | Satu pesan saja — jangan tebak mana penyebabnya |
| `undangan_akun_internal` | 422 | Email undangan ternyata akun internal PT Sidik | "Email ini akun internal, tidak bisa diundang" |
| `sandi_akun_lama_salah` | 422 | Terima undangan, email sudah punya akun, `sandi` bukan sandi akun itu (§11) | Tandai kolom sandi, kode undangan tetap; tawarkan "Lupa sandi?" |
| `undangan_organisasi_berbeda` | 422 | Terima undangan, akun terdaftar di laboratorium lain (§11) | Layar kontak PT Sidik |
| `batas_anggota` | 422 | Perusahaan sudah penuh (`data.maks_anggota`) | Tampilkan angkanya, arahkan hubungi PT Sidik |
| `pic_utama_terakhir` | 422 | PIC utama terakhir menonaktifkan dirinya | Minta angkat PIC utama lain dulu |
| `sudah_diputus` | 409 | Admin lain mendahului (sisi lab) | Muat ulang antrean |
| `perusahaan_belum_dipilih` | 400 | Anggota > 1 perusahaan, `X-Perusahaan-Id` kosong | Tampilkan pemilih dari `data.pilihan` |
| `bukan_pic_utama` | 403 | Aksi keanggotaan oleh staf. Dijawab SERAGAM untuk ID mana pun (milik sendiri, milik perusahaan lain, atau tidak ada): peran diperiksa sebelum ID dicari, supaya 403-vs-404 tidak membuka keberadaan ID | Sembunyikan tombolnya, jangan tampilkan lalu gagal |
| `sudah_nonaktif` | 422 | Anggota sudah nonaktif | Muat ulang daftar |
| `sandi_salah` | 422 | Sandi salah waktu menghapus akun | Tandai field sandi, akun tidak jadi dihapus |
| ~~`tidak_ditemukan`~~ | 404 | DICABUT 5 Des 2026 bersama `POST /lacak` publik (lihat §16) | — |
| `token_google_tidak_sah` | 401 | `/masuk/google`: Firebase ID token tidak lolos verifikasi | Minta token baru, coba sekali lagi |
| `email_google_belum_terverifikasi` | 403 | `/masuk/google`: email Google belum terverifikasi | Sarankan akun Google lain atau email + sandi |
| `akun_belum_terdaftar` | 403 | `/masuk/google`: sejak 5 Des 2026 HANYA bila email punya undangan tertunda (`data.ada_undangan: true`) | Layar terima undangan |
| `akun_google_bentrok` | 409 | `/masuk/google`: akun SIDIK terikat akun Google lain, atau sebaliknya | "Masuk dengan email + sandi, atau minta admin melepas ikatan Google" |
| `masuk_google_tidak_tersedia` | 503 | `/masuk/google`: server belum disetel / Google tak terjangkau | Tawarkan email + sandi |

---

## 1. Tanpa token

### `GET /app/status`

Satu-satunya endpoint yang tetap jalan waktu `FITUR_PELANGGAN` mati. Dipanggil
tiap kali aplikasi dibuka dan tiap kali kembali dari background.

```json
{
  "data": {
    "versi_minimum": "0.0.0",
    "versi_terbaru": "0.0.0",
    "maintenance": false,
    "pesan_maintenance": "Aplikasi sedang dalam perbaikan. Silakan coba lagi sebentar lagi."
  }
}
```

### `GET /app/info` — kontak, dokumen hukum, alamat lab (10 Nov 2026, additive)

Dipakai layar Bantuan. **Publik** (tanpa token) dan **di luar gerbang `FITUR_PELANGGAN`** seperti
`/app/status`, supaya layar "belum tersedia"/pemeliharaan tetap bisa menampilkan tombol hubungi lab.
Nol query database; isinya dari env `PELANGGAN_INFO_*` (lewat `config/pelanggan.php`).

**Bawaan kontak resmi (17 Nov 2026, perintah pemilik).** Nama, alamat, telepon, WhatsApp
(`whatsapp`, `whatsapp_url`) dan `email` punya bawaan yang disalin PERSIS dari situs resmi
https://pt-sidik.com/calibration/ (PT Sistem Dirgantara Inovasi Teknologi (SIDIK), Komplek Nuansa Mas Estate
Blk. E No.2 Cipamokolan Rancasari Bandung 40292, telepon 082260060037, wa.me/6282260060037,
sidikkalibrasi@pt-sidik.com), sehingga layar Bantuan terisi tanpa menunggu env; env di dashboard
**menimpa**, dan env kosong (`""`/spasi) = `null` = tombol disembunyikan. Tambahan **aditif** (aplikasi
lama mengabaikannya): `kontak.email_pemasaran`, `kontak.instagram_url`, `kontak.linkedin_url`,
`dokumen.ruang_lingkup_url` (PDF ruang lingkup akreditasi KAN LK-285-IDN) — tanpa env, nilainya dari
situs yang sama, berubah = ikut deploy.

Selain itu field yang belum diisi **selalu `null`** (bukan `""`, bukan 404, bukan error) dan aplikasi
menyembunyikan tombolnya: `jam_layanan`, dokumen hukum, `hapus_akun_url`, `petunjuk_pengemasan` TIDAK
punya bawaan (tidak tertulis di situs). Server tidak pernah mengarang nomor atau tautan;
`whatsapp_url` tidak diturunkan dari `whatsapp`. `versi` dokumen ikut `PELANGGAN_VERSI_KEBIJAKAN_PRIVASI` /
`PELANGGAN_VERSI_SYARAT_KETENTUAN` dan hanya dikirim bila `url`-nya terisi (kalau tidak, `null`).
Bentuk respons (nilai `null` di bawah = tidak diisi; produksi memakai bawaan resmi di atas):

```json
{
  "data": {
    "organisasi": { "nama": null, "alamat": null, "telepon": null },
    "kontak": {
      "whatsapp": null, "whatsapp_url": null, "email": null, "jam_layanan": null,
      "email_pemasaran": null, "instagram_url": null, "linkedin_url": null
    },
    "dokumen": {
      "kebijakan_privasi": { "url": null, "versi": null },
      "syarat_ketentuan": { "url": null, "versi": null },
      "hapus_akun_url": null,
      "ruang_lingkup_url": null
    },
    "petunjuk_pengemasan": null
  }
}
```

| Field respons | Env |
|---|---|
| `organisasi.nama` / `.alamat` / `.telepon` | `PELANGGAN_INFO_NAMA_ORGANISASI` / `_ALAMAT_ORGANISASI` / `_TELEPON_ORGANISASI` |
| `kontak.whatsapp` / `.whatsapp_url` | `PELANGGAN_INFO_WHATSAPP` / `_WHATSAPP_URL` |
| `kontak.email` / `.jam_layanan` | `PELANGGAN_INFO_EMAIL` / `_JAM_LAYANAN` |
| `dokumen.kebijakan_privasi.url` / `dokumen.syarat_ketentuan.url` | `PELANGGAN_INFO_KEBIJAKAN_PRIVASI_URL` / `_SYARAT_URL` |
| `dokumen.hapus_akun_url` | `PELANGGAN_INFO_HAPUS_AKUN_URL` |
| `petunjuk_pengemasan` | `PELANGGAN_INFO_PETUNJUK_PENGEMASAN` |

Penjaga: `InfoAplikasiPelangganTest`, `KontrakResponsPelangganTest::test_bentuk_respons_app_info`.

### ~~`POST /auth/daftar`~~ · ~~`/auth/verifikasi-email`~~ · ~~`/auth/kirim-ulang-otp`~~ — DICABUT 18 Sep 2026

Ketiganya menjawab **404**. Pendaftaran mandiri pelanggan tidak ada lagi.

**Satu-satunya cara akun pelanggan lahir: undangan** — `POST /auth/terima-undangan`
di bawah. Kodenya dikirim admin lab atau PIC utama perusahaan itu ke alamat email
calon anggota.

Kenapa dicabut — lengkapnya di `AGENTS.md` §Akun Lahir dari Undangan. Ringkasnya:
yang menjamin seseorang berhak atas data PT X bukan klaim yang dia ketik sendiri
di layar daftar, melainkan bahwa orang yang SUDAH berwenang mengirim kode ke
alamat emailnya.

**Yang aplikasi harus ubah:** buang layar daftar. Layar yang tersisa di alur
masuk cuma **masuk**, **terima undangan**, dan **lupa sandi**.

**OTP tidak ikut mati.** `lupa-sandi` dan `atur-ulang-sandi` masih memakainya,
dengan aturan yang persis sama (berlaku 10 menit, kunci 15 menit sesudah 5
percobaan salah). Yang hilang cuma OTP bertujuan verifikasi email.

Dijaga `PintuDaftarMandiriTertutupTest`.

### `POST /auth/terima-undangan` — REQ-AUTH-06

Throttle: **10 per 15 menit per email**.

Jalur KEDUA masuk ke aplikasi, dan sengaja berbeda dari `daftar`: di sini
**tidak ada OTP dan tidak ada antrean verifikasi**. Yang menjamin orangnya
berhak bukan klaim yang dia ketik, melainkan bahwa seseorang yang sudah
berwenang (PIC utama perusahaan itu, atau admin lab) mengirim kode ke alamat
emailnya.

```json
{
  "email": "budi@contoh.test",
  "kode": "K7M2QP4R",
  "nama": "Budi Diundang",
  "sandi": "Kalibrasi#2026Sidik",
  "telepon": "0812-3456-7890",
  "jabatan": "QA Staff",
  "setuju_syarat": true,
  "nama_perangkat": "Pixel 8a Budi"
}
```

- **Kode 8 simbol**, abjadnya **tanpa `O` `0` `I` `1` `L`** — orang mengetiknya
  ulang dari email. Huruf kecil dan spasi **dirapikan server**, jadi kirim apa
  adanya dari field input.
- Berlaku **7 hari**, sekali pakai, dan hanya cocok untuk email yang diundang.
- Undangan **baru membatalkan yang lama** untuk pasangan email+perusahaan yang
  sama.
- Email yang **sudah punya akun pelanggan** tidak dibuatkan akun kedua — dia
  jadi anggota perusahaan tambahan (kasus konsultan). **Sejak 12 Nov 2026 (§11)
  kode saja tidak cukup:** `sandi` yang dikirim harus **sandi akun yang sudah
  ada** (bukan sandi baru), diperiksa sebelum token terbit. `nama`, `telepon`,
  dan `jabatan` yang dikirim tetap **diabaikan** untuk akun yang sudah ada, dan
  sandi akun tidak pernah diubah oleh jalur ini.

Balasan **201**, bentuknya sama dengan `masuk`:

```json
{
  "data": {
    "token": "<token>",
    "kedaluwarsa_pada": "<iso8601>",
    "kemampuan": "pelanggan",
    "user": {
      "id": "<int>",
      "nama": "Budi Diundang",
      "email": "budi@contoh.test",
      "telepon": "+6281234567890",
      "jabatan": "QA Staff",
      "status": "aktif",
      "butuh_verifikasi": false,
      "keanggotaan": [
        {
          "customer_id": "<int>",
          "nama_perusahaan": "PT Contoh Pelanggan",
          "peran": "staf"
        }
      ],
      "pengajuan": null
    },
    "akun_sudah_ada": false
  }
}
```

- **`data.akun_sudah_ada`** (bool, additive 12 Nov 2026): `true` bila email itu **sudah punya akun
  pelanggan sebelum undangan ini ditukar** (kasus konsultan: dia ditambahkan sebagai anggota
  perusahaan baru; `nama`/`telepon`/`jabatan` yang dikirim diabaikan dan `sandi` hanya dipakai
  membuktikan akun, lihat §11), `false` bila akun
  baru dibuat oleh panggilan ini. Gunanya untuk teks layar sukses ("gunakan sandi akun Anda yang
  sudah ada" vs "akun Anda sudah dibuat"). Hanya ada di balasan **201** ini — `masuk` tidak
  memilikinya — dan klien lama yang tidak membacanya tidak terpengaruh. Nilainya hanya dikirim
  kepada pemegang kode yang sah (email + kode cocok); semua kegagalan tetap satu jawaban yang sama.

Semua kegagalan kode dijawab **satu pesan yang sama** (`undangan_tidak_berlaku`)
— jangan tampilkan tebakan "mungkin sudah kedaluwarsa"; server memang tidak
memberi tahu yang mana.

**Kegagalan khusus email yang sudah punya akun** — hanya terlihat setelah kodenya
terbukti sah, dan diperiksa berurutan (sandi lebih dulu supaya status dan
laboratorium akun tidak terbaca tanpa sandinya):

| Urutan | Kondisi | HTTP | `kode` |
|---|---|---|---|
| 1 | Akun internal PT Sidik | 422 | `undangan_akun_internal` (tidak berubah) |
| 2 | Email terkunci: 5 kegagalan sandi per 15 menit, **satu ember dengan `masuk`** | 429 | `terlalu_sering` |
| 3 | `sandi` bukan sandi akun itu | 422 | `sandi_akun_lama_salah` |
| 4 | `users.organization_id` berbeda dari organisasi perusahaan/undangan | 422 | `undangan_organisasi_berbeda` |
| 5 | Akun `pending_email` | 403 | `email_belum_diverifikasi` (sama dengan `masuk`) |
| 6 | Akun `nonaktif` atau sudah dianonimkan | 403 | `akun_nonaktif` (sama dengan `masuk`) |

Penolakan tidak memakai kode undangan: undangan tetap hidup dan bisa dicoba lagi
dengan sandi yang benar. Pihak tanpa kode sah tidak pernah menerima salah satu
kode di atas — jawabannya tetap `undangan_tidak_berlaku` apa pun status akunnya,
dan kegagalan kode tidak menghitung ke ember sandi. Validasi field
(`sandi` min 10 karakter dan bukan sandi bocor, dst.) tetap berjalan lebih dulu
untuk semua orang. Bentuk galat: `{"kode": "...", "message": "..."}`.

**Validasi kekuatan sandi ikut berlaku untuk sandi LAMA di pintu ini.** `sandi`
selalu divalidasi lebih dulu (min 10 karakter, maks 72 byte — batas bcrypt, sejak QA ronde 2-B — DAN bukan sandi yang
tercatat bocor), sebelum server tahu apakah email itu punya akun — kalau tidak,
jawabannya bisa membedakan akun ada dari tidak ada. Akibatnya akun lama yang sandinya
kurang dari 10 karakter, lebih dari 72 byte, atau kini tercatat bocor mendapat galat
validasi `errors.sandi` walau sandinya benar; jalan keluarnya `POST /auth/lupa-sandi`,
lalu ulangi undangan. (Masuk biasa lewat `POST /auth/masuk` tidak memeriksa batas ini.)

**Kode hanya bisa ditukar sekali, juga bila dua request datang bersamaan.** Server
mengklaim undangan secara atomik (`UPDATE … WHERE dipakai_pada IS NULL AND
dibatalkan_pada IS NULL`); request yang kalah dijawab `undangan_tidak_berlaku`.
Klaim terjadi sesudah sandi terbukti dan dibatalkan bersama transaksinya bila
`daftarkan` menolak (mis. `batas_anggota`), jadi sandi salah atau batas anggota
tidak menghanguskan kode.

### `POST /auth/masuk` — REQ-AUTH-03/07/08/10

Throttle: **10 per menit per IP**, DAN **5 kegagalan per email → kunci 15 menit**.

```json
{ "email": "budi@contoh.test", "sandi": "Kalibrasi#2026Sidik", "nama_perangkat": "Pixel 8a Budi" }
```

```json
{
  "data": {
    "token": "<token>",
    "kedaluwarsa_pada": "<iso8601>",
    "kemampuan": "pelanggan",
    "user": {
      "id": "<int>",
      "nama": "Budi Anggota",
      "email": "budi@contoh.test",
      "telepon": "+628123456789",
      "jabatan": "QA Manager",
      "status": "aktif",
      "butuh_verifikasi": false,
      "keanggotaan": [
        {
          "customer_id": "<int>",
          "nama_perusahaan": "PT Contoh Pelanggan",
          "peran": "pic_utama"
        }
      ],
      "pengajuan": null
    }
  }
}
```

- `kemampuan` = `pelanggan` (sudah ditautkan admin) atau `pelanggan:menunggu`
  (masih antre). Aplikasi memakai ini buat memilih beranda vs layar S06.
- `kedaluwarsa_pada` = **90 hari** sejak terbit. Token juga mati kalau **nganggur
  30 hari**. Dua-duanya membalas 401 dengan `kode` sendiri — jangan hapus draf
  lokal waktu itu terjadi.
- Gagal → **401 `kredensial_salah`**, dan pesannya sama persis buat "email tidak
  terdaftar" dan "sandi salah". Jangan bikin kalimat yang membedakan.

```json
{
  "kode": "kredensial_salah",
  "message": "Email atau sandi salah."
}
```

### `POST /masuk/google` — Masuk dengan Google (4 Des 2026; akun baru sejak 5 Des 2026)

Firebase Auth (project `sidik-kalibrasi`) hanya membuktikan pemilik email
Google; akun tetap di server ini. **Keputusan pemilik 5 Des 2026:** email yang
belum punya akun DIBUATKAN akun pelanggan `pending` tanpa perusahaan (lihat 202
di bawah dan §16). Throttle sama dengan `/auth/masuk` + 5 akun baru/jam per IP;
ikut sakelar `FITUR_PELANGGAN`.

```json
{ "id_token": "<Firebase ID token>", "nama_perangkat": "Pixel 8a Budi" }
```

`id_token` wajib (maks 4096); `nama_perangkat` opsional (maks 120). Token
diverifikasi RS256 terhadap kunci publik securetoken Google (`aud`/`iss` =
project, `exp`/`iat`/`auth_time`, `sub`, `email_verified: true`,
`firebase.sign_in_provider: google.com`). Email dicocokkan tanpa peduli huruf
besar ke akun yang sudah ada.

**200** — `data` identik dengan `POST /auth/masuk` (`token`,
`kedaluwarsa_pada`, `kemampuan`, `user`). Masuk Google pertama mengikat
`firebase_uid` ke akun.

| HTTP | `kode` | Kapan |
|---|---|---|
| 401 | `token_google_tidak_sah` | Tanda tangan / `alg` / `kid` / `aud` / `iss` / waktu / `sub` / penyedia tidak sah |
| 403 | `email_google_belum_terverifikasi` | `email_verified` bukan `true` |
| **202** | — (`{"status":"menunggu_persetujuan","pesan":"..."}`) | Email belum punya akun → akun `pending` dibuat (nama dari Google, sandi acak, uid terikat), TANPA token. Akun pending yang sama masuk lagi → 202 yang sama, tanpa akun kedua |
| 403 | `akun_belum_terdaftar` | Email belum punya akun TAPI punya undangan tertunda; `data.ada_undangan: true` → arahkan ke terima undangan (tidak ada akun dibuat) |
| 429 | `terlalu_sering` | Lebih dari 5 akun baru dari satu IP dalam sejam |
| 403 | `bukan_akun_pelanggan` · `akun_nonaktif` · `email_belum_diverifikasi` | Sama seperti `/auth/masuk` |
| 409 | `akun_google_bentrok` | Akun terikat uid lain, atau uid terikat akun lain. Pesan: minta admin melepas ikatan Google |
| 503 | `masuk_google_tidak_tersedia` | Project tidak disetel atau kunci Google tidak terambil |

Ikatan `firebase_uid` lepas otomatis saat atur-ulang sandi berhasil, akun
dinonaktifkan/dianonimkan, atau keanggotaan dinonaktifkan; admin lab bisa
melepasnya lewat `DELETE /api/pelanggan-akun/{id}/ikatan-google` (§4).
Panduan klien: `docs/perintah-frontend-pelanggan-masuk-google.md`.

### `POST /auth/lupa-sandi` · `POST /auth/atur-ulang-sandi`

Throttle: `lupa-sandi` **3 per 15 menit per email** (ember kirim),
`atur-ulang-sandi` **10 per 15 menit per email** (ember periksa).

```json
{ "email": "budi@contoh.test" }
```

Selalu **200**, bahkan buat email yang tidak ada. Lalu:

```json
{ "email": "budi@contoh.test", "otp": "483920", "sandi": "SandiBaru#2026Sidik" }
```

Berhasil → **200**, dan **SEMUA sesi di semua perangkat dicabut**. Aplikasi wajib
menghapus token lokalnya dan kembali ke layar masuk.

---

## 2. Butuh token — akun yang masih menunggu verifikasi pun boleh

Token `pelanggan:menunggu` **boleh** menyentuh grup ini. Itu yang bikin layar S06
("menunggu verifikasi", tarik untuk refresh) bisa membaca statusnya sendiri.

### `GET /saya`

```json
{
  "data": {
    "id": "<int>",
    "nama": "Budi Menunggu",
    "email": "budi@contoh.test",
    "telepon": "+628123456789",
    "jabatan": "QA Manager",
    "status": "pending_verifikasi",
    "butuh_verifikasi": true,
    "keanggotaan": [],
    "pengajuan": {
      "status": "menunggu",
      "nama_perusahaan": "PT Klaim Pendaftar",
      "diajukan_pada": "<iso8601>",
      "diputus_pada": null,
      "alasan_tolak": null
    }
  }
}
```

Sesudah admin menolak:

```json
{
  "data": {
    "id": "<int>",
    "nama": "Budi Ditolak",
    "email": "budi@contoh.test",
    "telepon": "+628123456789",
    "jabatan": "QA Manager",
    "status": "pending_verifikasi",
    "butuh_verifikasi": true,
    "keanggotaan": [],
    "pengajuan": {
      "status": "ditolak",
      "nama_perusahaan": "PT Klaim Pendaftar",
      "diajukan_pada": "<iso8601>",
      "diputus_pada": null,
      "alasan_tolak": "Nama perusahaan tidak cocok dengan data kami."
    }
  }
}
```

`butuh_verifikasi` adalah jawaban SERVER buat "boleh buka beranda atau belum".
Jangan hitung sendiri dari `status` — daftar statusnya bisa bertambah.

### `PATCH /saya`

Body boleh sebagian: `nama`, `telepon`, `jabatan`. Field yang tidak dikirim
tidak berubah.

**`email` tidak bisa diganti sendiri** — dikirim pun diabaikan. Ganti email
lewat admin (M1-05).

### `POST /saya/ganti-sandi`

```json
{ "sandi_lama": "…", "sandi": "SandiBaru#2026Sidik" }
```

Berhasil → **200**, `data.sesi_dicabut` berisi jumlah sesi LAIN yang dicabut.
Sesi yang sedang dipakai **tetap hidup**, jadi aplikasi tidak perlu masuk ulang.

### `DELETE /saya` — REQ-AUTH-11

Throttle: **5 per menit per orang**.

```json
{ "sandi": "Kalibrasi#2026Sidik", "konfirmasi": true }
```

`konfirmasi` wajib `true` — konfirmasi KEDUA di luar sandi, karena ini tidak bisa
dibatalkan dan satu tap yang salah di layar HP tidak boleh cukup.

```json
{
  "message": "Akun Anda sudah dihapus.",
  "data": {
    "dihapus": [
      "nama",
      "email",
      "nomor HP",
      "jabatan",
      "seluruh sesi & perangkat"
    ],
    "tetap_tersimpan": [
      "data perusahaan",
      "alat",
      "permintaan kalibrasi",
      "sertifikat"
    ]
  }
}
```

**Layar konfirmasi WAJIB menyebut `tetap_tersimpan` sebelum tombolnya ditekan.**
Ambil kalimatnya dari balasan ini, jangan ditulis ulang di aplikasi — kalau
berbeda dari yang benar-benar dilakukan server, yang dijanjikan ke orangnya
bukan yang dia dapatkan.

Kenapa data itu tetap: perusahaan, alat, permintaan, dan sertifikat adalah
**rekaman laboratorium terakreditasi**. Sertifikat yang sudah terbit harus tetap
bisa ditelusuri ke alat dan sesi kalibrasinya selama masa simpan yang diwajibkan
ISO/IEC 17025. Yang hilang identitas orangnya, bukan jejak pengukurannya.

Boleh dipakai akun yang **masih menunggu verifikasi** juga — orang yang ditolak
tidak boleh terjebak dengan data pribadi yang tidak bisa dia cabut.

PIC utama **terakhir** BOLEH menghapus akunnya (beda dari `nonaktifkan` yang
menolak). Admin lab yang dikabari bahwa perusahaan itu jadi tanpa PIC utama.

Sesudah berhasil: seluruh sesi mati seketika. Aplikasi hapus token lokalnya dan
kembali ke layar sambutan.

### Halaman web hapus akun — REQ-PRV-03

`GET /hapus-akun` di domain yang sama (bukan di bawah `/api`). Wajib dicantumkan
di listing Play Store: Google menuntut URL yang bisa dibuka **tanpa memasang
aplikasinya**.

Halaman itu **tidak ikut mati** waktu `FITUR_PELANGGAN=false`.

### `POST /auth/keluar` · `POST /auth/keluar-semua`

`keluar` mencabut token yang sedang dipakai saja. `keluar-semua` mencabut
semuanya termasuk yang sekarang, dan memulangkan `data.sesi_dicabut`.

---

## 3. Butuh token DAN akun terverifikasi

Semua endpoint di bagian ini juga melewati **`KonteksPerusahaan`**, jadi tiga
aturan berlaku buat semuanya:

- **`X-Perusahaan-Id` menentukan perusahaan aktif.** Anggota SATU perusahaan
  boleh menghilangkannya — server memilihkan. Anggota lebih dari satu WAJIB
  mengirimnya, kalau tidak dapat **400 `perusahaan_belum_dipilih`** beserta
  `data.pilihan` yang siap ditampilkan sebagai pemilih.
- **Header yang bukan miliknya dijawab 404, bukan 403** — termasuk keanggotaan
  yang sudah dinonaktifkan. Jangan tampilkan "akses ditolak"; perlakukan seperti
  perusahaan yang tidak ada dan kembalikan ke pemilih.
- **Perusahaan tidak pernah dikirim di body atau di URL.** Server mengambilnya
  dari header saja.

### `GET /anggota` — REQ-ANG-03

Semua peran boleh melihat.

```json
{
  "data": {
    "anggota": [
      {
        "id": "<int>",
        "peran": "pic_utama",
        "status": "aktif",
        "bergabung_pada": "<iso8601>",
        "dinonaktifkan_pada": null,
        "orang": {
          "id": "<int>",
          "nama": "Budi PIC",
          "email": "budi@contoh.test",
          "telepon": "+628123456789",
          "jabatan": "QA Manager"
        },
        "saya": true
      },
      {
        "id": "<int>",
        "peran": "staf",
        "status": "aktif",
        "bergabung_pada": "<iso8601>",
        "dinonaktifkan_pada": null,
        "orang": {
          "id": "<int>",
          "nama": "Sari Staf",
          "email": "sari@contoh.test",
          "telepon": "+628123456789",
          "jabatan": "QA Manager"
        },
        "saya": false
      }
    ],
    "undangan_menunggu": [],
    "maks_anggota": 50,
    "saya": {
      "customer_id": "<int>",
      "member_id": "<int>",
      "peran": "pic_utama"
    }
  }
}
```

`undangan_menunggu` ikut supaya PIC utama tahu dia sudah mengundang seseorang —
tanpa itu dia mengundang lagi, dan undangan kedua **membatalkan** kode yang sudah
terkirim.

**Yang dilihat staf berbeda (additive/penyempitan sisi server, 12 Nov 2026).** Contoh di atas adalah
balasan untuk **PIC utama**. Untuk pemanggil berperan `staf` (`data.saya.peran = "staf"`) server
sendiri yang membatasi — bukan hanya aplikasi:

| Field | PIC utama | Staf |
|---|---|---|
| `undangan_menunggu` | daftar penuh | **selalu `[]`** (alamat email orang yang sedang diundang bukan urusan staf) |
| `anggota[].orang.telepon` milik **rekan** | nomor | **`null`** |
| `anggota[].orang.telepon` milik **diri sendiri** (`saya: true`) | nomor | nomor |

Balasan staf (disalin dari fixture `tests/Fixtures/pelanggan/anggota-staf.json`; yang melihat adalah "Sari Staf",
`saya: true` di barisnya sendiri, sementara perusahaan punya satu undangan menunggu yang TIDAK ikut dikirim):

```json
{
  "data": {
    "anggota": [
      { "id": "<int>", "peran": "pic_utama", "status": "aktif", "bergabung_pada": "<iso8601>",
        "dinonaktifkan_pada": null,
        "orang": { "id": "<int>", "nama": "Budi PIC", "email": "budi@contoh.test",
                   "telepon": null, "jabatan": "QA Manager" },
        "saya": false },
      { "id": "<int>", "peran": "staf", "status": "aktif", "bergabung_pada": "<iso8601>",
        "dinonaktifkan_pada": null,
        "orang": { "id": "<int>", "nama": "Sari Staf", "email": "sari@contoh.test",
                   "telepon": "+628123456789", "jabatan": "QA Manager" },
        "saya": true }
    ],
    "undangan_menunggu": [],
    "maks_anggota": 50,
    "saya": { "customer_id": "<int>", "member_id": "<int>", "peran": "staf" }
  }
}
```

Kunci `telepon` dan `undangan_menunggu` **tetap ada** di balasan staf (nilainya `null` / `[]`), jadi
bentuk JSON tidak berubah dan klien tidak perlu cabang parsing baru. Nomor HP rekan tidak pernah dipakai
layar mana pun di aplikasi 0.2.2 (`Anggota.dariJson` tidak membaca `telepon`; `DaftarAnggota.dariJson`
memakai `?? const []` untuk `undangan_menunggu`), sehingga APK yang sudah terpasang aman. Peran yang
dipakai adalah peran di perusahaan **aktif** (`X-Perusahaan-Id`): konsultan yang PIC utama di pabrik A dan
staf di pabrik B melihat isi lengkap di A dan isi terbatas di B. `POST /anggota/{id}/nonaktifkan`
(PIC utama saja) tetap memulangkan `orang.telepon` seperti biasa. Penjaga: `AnggotaDanPeranTest`.

`saya` di tiap baris anggota dijawab server, jangan dihitung aplikasi dari id
yang disimpan lokal (nilai yang gampang basi sesudah ganti akun).

### `POST /anggota/undangan` — REQ-ANG-01 · **PIC utama saja**

Throttle: **5 per menit per orang** (lebih ketat dari jalur admin lab: tiap
undangan mengirim email ke alamat yang diketik pemanggil).

```json
{ "email": "rekan@contoh.test", "peran": "staf" }
```

`peran` boleh `staf` atau `pic_utama` — PIC utama memang boleh mengangkat PIC
utama lain, supaya perusahaan yang PIC-nya keluar kerja tidak perlu menelepon
lab.

### `DELETE /anggota/undangan/{id}` · **PIC utama saja**

Membatalkan, bukan menghapus — jejak "siapa mengundang siapa" tetap ada.

Undangan yang sudah ditukar dijawab `422 undangan_sudah_dipakai`; yang sudah
dibatalkan dijawab `422 undangan_sudah_dibatalkan` (waktu pembatalan pertama
tidak ditimpa). Undangan perusahaan lain `404`; staf `403 bukan_pic_utama`.

### `POST /anggota/{id}/nonaktifkan` — REQ-ANG-02 · **PIC utama saja**

Seluruh sesi orang itu dicabut di request yang sama, **kecuali** dia masih
anggota aktif di perusahaan lain (kasus konsultan) — lalu yang berubah cuma
`X-Perusahaan-Id` yang boleh dia pakai.

PIC utama **terakhir** tidak bisa menonaktifkan dirinya sendiri: `422
pic_utama_terakhir`. Arahkan dia mengangkat PIC utama lain dulu.



Token `pelanggan:menunggu` ditolak di SELURUH bagian ini dengan:

```json
{
  "kode": "akun_belum_diverifikasi",
  "message": "Akun Anda masih menunggu verifikasi PT Sidik. Kami kabari begitu selesai."
}
```

---

## 4. Sisi LAB — `/api/admin/...` (aplikasi internal, bukan aplikasi pelanggan)

Ditulis di dokumen ini, bukan di `docs/kontrak-api.md`, supaya satu modul
terbaca di satu tempat. Pemanggilnya **aplikasi internal** dengan token
ber-ability `internal` dan `role:admin` — base URL `/api`, bukan
`/api/pelanggan/v1`.

Rutenya sengaja **tidak** ikut mati waktu `FITUR_PELANGGAN=false`: antrean yang
telanjur berisi tetap harus bisa diputus.

| Metode | Path | Keterangan |
|---|---|---|
| GET | `/api/admin/pengajuan-akun` | `?status=menunggu` (default) · `disetujui` · `ditolak` |
| POST | `/api/admin/pengajuan-akun/{id}/setujui` | `{customer_id}` **atau** `{pelanggan_baru:{nama,…}}` — wajib salah satu |
| POST | `/api/admin/pengajuan-akun/{id}/tolak` | `{alasan}` minimal 10 karakter |
| POST | `/api/customers/{id}/undangan` | `{email, peran}` |
| DELETE | `/api/customers/{id}/undangan/{undanganId}` | Membatalkan, bukan menghapus |
| PATCH | `/api/customers/{id}/pic-admin` | `{user_id}` (boleh `null`) |
| DELETE | `/api/pelanggan-akun/{userId}/ikatan-google` | `{alasan}` 3–500 karakter; admin & super admin; diaudit. `data.dilepas` false bila memang tidak terikat. Akun bukan pelanggan / lab lain → 404 (4 Des 2026) |

#### `POST /api/customers/{id}/undangan` — kode ikut dibalas (Fase 1a, 10 Nov 2026)

Pemanggil: `admin` dan `super_admin` (K-49-14) di organisasinya sendiri.
`teknisi`/`viewer` `403`, akun pelanggan `403`/`404`, admin lab lain `404`.
Throttle `pelanggan-undang` (20/menit per admin).

```json
// 201
{
  "message": "Undangan dibuat untuk budi@contoh.test. Kirim kodenya langsung bila email tidak sampai.",
  "data": {
    "id": 12,
    "email": "budi@contoh.test",
    "peran": "staf",
    "kedaluwarsa_pada": "2026-11-17T09:00:00+07:00",
    "berlaku_sampai": "2026-11-17T09:00:00+07:00",
    "kode": "K7M2QX9P",
    "email_terkirim": false
  }
}
```

- **`data.kode` hanya muncul SEKALI, di balasan pembuatan ini.** Server cuma
  menyimpan hash-nya; tidak ada endpoint yang bisa membacanya lagi. Aplikasi lab
  yang ingin menampilkannya harus menampilkannya sekarang (dan jangan menyimpannya
  di log, analytics, atau penyimpanan lokal). Lupa/hilang = buat undangan baru
  (yang lama otomatis batal).
- Kode ini persis yang dikirim di email dan yang ditampilkan panel Filament:
  8 karakter `A-Z2-9` tanpa `0 O 1 I L`, ditukar di `POST /pelanggan/v1/auth/terima-undangan`.
- **`data.email_terkirim`**: `true` hanya bila email diserahkan ke mailer sungguhan
  tanpa galat. `false` bila terjadi galat kirim (yang ditelan server) ATAU server
  masih memakai mailer `log`/`array`. Ini BUKAN bukti email sampai ke kotak masuk
  penerima — kalau orangnya bilang belum menerima, bacakan `kode`-nya langsung.
  `false` bukan kegagalan: undangannya sah dan kodenya bisa dipakai.
- `berlaku_sampai` bernilai sama dengan `kedaluwarsa_pada` (nama lama tetap ada).
- Pada `422` (anggota aktif sudah ada, batas anggota) dan semua penolakan lain
  tidak ada `kode` di balasan.
- `POST /api/pelanggan/v1/anggota/undangan` (PIC utama) **tidak** berubah: kodenya
  hanya lewat email.

```json
{
  "data": [
    {
      "id": "<int>",
      "status": "menunggu",
      "diajukan_pada": "<iso8601>",
      "klaim": {
        "nama_perusahaan": "PT Klaim Pendaftar",
        "alamat_perusahaan": "Jl. Contoh No. 1, Bandung",
        "jabatan": "QA Manager"
      },
      "pemohon": {
        "id": "<int>",
        "nama": "Budi Menunggu",
        "email": "budi@contoh.test",
        "telepon": "+628123456789",
        "status": "pending_verifikasi"
      },
      "keputusan": null,
      "saran_pelanggan": [
        {
          "id": "<int>",
          "nama": "PT Klaim Pendaftar",
          "alamat": "Jl. Contoh No. 1, Bandung",
          "sama_persis": true
        }
      ]
    }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 20,
    "total": 1
  }
}
```

Tiga hal yang menentukan bentuk layarnya:

- **`klaim`, bukan `nama_perusahaan`.** Yang ada di situ nama yang DIKETIK
  pendaftar, bukan pelanggan yang sudah terverifikasi. Menyajikannya sebagai
  fakta menuntun admin menyetujui tanpa memeriksa — itu pintu R-D02.
- **`saran_pelanggan` itu saran, bukan pilihan.** Aturannya sama dengan impor
  pelanggan: badan usaha yang berbeda (`PT` vs `CV`) tidak pernah disarankan
  berpasangan, karena itu dua badan hukum dengan NPWP berbeda.
- **Admin WAJIB memilih.** Mengirim keduanya, atau tidak sama sekali, dijawab
  422. Tidak ada jalan "terima klaim apa adanya".

Dua admin menekan "setujui" bersamaan: yang kedua dapat **409 `sudah_diputus`**
beserta nama admin yang mendahului. Muat ulang antrean, jangan ulangi kirim.

## 5. Yang SENGAJA belum ada

Ditulis supaya tidak ditunggu:

| Belum ada | Kapan | Catatan |
|---|---|---|
| `POST/DELETE /perangkat` (FCM) | Fase 6 | `device_tokens.aplikasi` sudah ada |
| `/beranda`, `/alat`, `/sertifikat`, `/permintaan`, `/pesan` | Fase 6 | |

## 6. Keadaan akhir aplikasi pelanggan — hanya baca (K-50-09, 16 Okt 2026)

Permintaan, koreksi, dan foto DICABUT (keputusan pemilik 15 Okt). Rute yang **dihapus** (balasan
sekarang `404`): `/permintaan*` (daftar, buat, detail, batal, pesan, resi, foto item),
`/koreksi*`, `/foto*`, `/alat/{id}/foto`, `/alat/{id}/minta-koreksi`,
`/sertifikat/{id}/minta-koreksi`. Sisi lab: `/permintaan-pelanggan*`, `/koreksi-pelanggan*`,
`/foto-pelanggan/{id}` dan izin `permintaan.*` ikut hilang. Tabel & kolom TIDAK di-drop.

Rute yang dipakai aplikasi: `auth/{terima-undangan,masuk,keluar,keluar-semua,lupa-sandi,
atur-ulang-sandi}`, `beranda`, `alat` (daftar, `alat/{id}` termasuk `riwayat_sertifikat`, dan
status jatuh tempo `aman|segera|lewat|belum_ada|nonaktif`), `sertifikat` (daftar + `?q=` nomor/alat/nomor order/
seri di PT sendiri — nomor PT lain = daftar kosong, `sertifikat/{id}`, `sertifikat/{id}/unduh`),
`notifikasi*`, `saya`, `preferensi-notifikasi`, `app/status`, `app/info`. `/anggota*` dan `/paket*` tidak (selain `?q=` nomor order di `/paket`, §9)
disentuh. **`PATCH /alat/{id}` DICABUT 20 Okt 2026** (keputusan pemilik; balasan sekarang `405`/`404`):
pelanggan tidak mengubah data alat, perubahan lewat lab. Field `terkunci`/`field_terkunci`/`catatan`/
`resolusi` di detail alat tetap dikirim (kontrak tidak dipersempit). Rute tulis yang tersisa dikunci
`PengecualianTulisPelangganTest`.

Respons sertifikat tidak lagi memuat `bisa_minta_koreksi`, `koreksi_menunggu`, `data_cetak`; respons
detail alat tidak lagi memuat `foto` dan `koreksi_menunggu`. Pesan `field_terkunci` kini
"Hubungi lab bila ada yang keliru". Nomor sertifikat yang `ditarik` tidak terlihat pelanggan sampai
revisi `-R<n>` terbit.


## 7. `status_alat` — lima status alat (additive, 20 Okt 2026)

Field BARU di setiap objek alat: `GET /alat` (`data[]`), `GET /alat/{id}` (`data`), dan
`GET /beranda` (`data.perlu_perhatian[]`). Field lama `status_kalibrasi`
(`aman|segera_jatuh_tempo|lewat_jatuh_tempo|belum_ada_jadwal|nonaktif`) **tetap dikirim** apa
adanya — tidak ada yang dihapus atau diganti nama.

| `status_alat` | Aturan (dicek berurutan, turunan, tidak disimpan) |
|---|---|
| `nonaktif` | `equipments.status = nonaktif` |
| `belum_pernah` | belum ada sertifikat berstatus `terbit` untuk alat ini **dan** `tanggal_kalibrasi_terakhir` kosong (alat impor bertanggal kalibrasi dinilai dari tanggal) |
| `lewat_jadwal` | `hari_ke_jatuh_tempo < 0` |
| `mendekati_jadwal` | `0 ≤ hari_ke_jatuh_tempo ≤ 30` (= anak tangga pertama pengingat, `meta.jendela_segera_hari`) |
| `terkalibrasi` | selain di atas (termasuk bersertifikat tanpa tanggal jatuh tempo) |

`dalam_proses` (REQ-ALT-05) **tidak dikirim**: sumbernya permintaan kalibrasi pelanggan, yang dicabut
K-50-09. Aplikasi pelanggan (`StatusKalibrasi.dariApi`) sudah membaca keenam kode dan jatuh ke
`status_kalibrasi` kalau `status_alat` tidak ada, jadi APK lama maupun baru aman.
Ringkasan beranda (`ringkasan.*`) tidak berubah. Penjaga: `StatusAlatPelangganTest`.

## 8. Notifikasi `sertifikat terbit` ke anggota perusahaan (additive, 10 Nov 2026)

Sebelumnya `GenerateCertificate::kabarin()` hanya mengabari teknisi & admin penerbit; pelanggan
baru tahu bila admin mengirim email manual atau membuka aplikasi. Sekarang, begitu sertifikat
berstatus `terbit`, server mengirim notifikasi ke **anggota aktif perusahaan pemilik alat**
(`equipment.customer` dari sesi sertifikat; akun `aktif` DAN `customer_members.status = aktif`).
Tidak ada rute baru, tidak ada migrasi, tidak ada field respons baru: notifikasinya muncul lewat
`GET /notifikasi` yang sudah ada dan lewat push FCM (`NotifikasiSistem::toPush`).

| Kejadian | `kategori` | `tautan` | Saklar |
|---|---|---|---|
| Sertifikat pertama terbit | `pelanggan.sertifikat_terbit` | `{tipe: "pelanggan_sertifikat", id: <id sertifikat>}` | `status_permintaan` (bawaan menyala) |
| Revisi `<nomor>-R<n>` terbit (hasil tarik → setujui ulang) | `pelanggan.sertifikat_direvisi` | `{tipe: "pelanggan_sertifikat", id: <id revisi>}` | **tidak ada** — selalu dikirim (ISO/IEC 17025 §7.8.8) |

Isi `sertifikat_terbit` (netral; tampil di layar kunci lewat push):
`judul` "Sertifikat kalibrasi Anda sudah terbit", `isi` "Sertifikat {nomor} untuk {nama alat}
(terbit dd-mm-yyyy) sudah bisa dibuka di aplikasi." Tidak memuat nomor seri, nama perusahaan,
hasil/PASS-FAIL, nama teknisi atau penerbit, maupun catatan internal. Notifikasi revisi memakai
`SertifikatBerubah` yang sudah ada (hanya `catatan_pelanggan`).

Aturan pengiriman:

- Hanya sertifikat berstatus `terbit` (bukan `gagal`, `menunggu_generate`, `ditarik`, `dibatalkan`);
  status dibaca ulang dari database saat mengirim.
- Hanya perusahaan pemilik alat; perusahaan yang `organization_id`-nya tidak sama dengan sertifikat
  dilewati. Anggota/akun nonaktif tidak dikabari.
- Sekali per sertifikat per akun: `tanda_tangan` di payload (`pelanggan.sertifikat_terbit:<id>`)
  diperiksa sebelum mengirim; job yang diulang untuk sertifikat terbit juga berhenti lebih awal.
  Retry sertifikat `gagal` mengabari sekali, saat akhirnya terbit.
- Kegagalan notifikasi tidak pernah menggagalkan penerbitan atau me-retry job; log hanya memuat
  `certificate_id` dan kelas galat (tanpa pesan galat, email, atau nama).

Penjaga: `NotifikasiSertifikatTerbitPelangganTest` (14 kasus).

#### Kabar susulan untuk anggota yang bergabung SESUDAH sertifikat terbit (12 Nov 2026)

Kabar di atas hanya menjangkau anggota yang sudah aktif saat sertifikat terbit. Anggota yang
diundang/diaktifkan belakangan **sudah bisa membuka** sertifikat perusahaannya (isolasi per
`customer_id` dari `KonteksPerusahaan`, bukan per tanggal masuk; perusahaan lain tetap `404`),
tapi dulu tidak pernah diberi tahu. Sekarang, di pintu tunggal `Keanggotaan::daftarkan()` (undangan
ditukar di `POST /auth/terima-undangan`, atau admin menyetujui pengajuan), anggota yang BARU
bergabung atau dihidupkan kembali dikabari **sekali, ringkas**. Tanpa rute baru, tanpa migrasi,
tanpa field respons baru: muncul lewat `GET /notifikasi` dan push.

| Kejadian | `kategori` | `tautan` | Saklar |
|---|---|---|---|
| Bergabung ke perusahaan yang sudah punya sertifikat berlaku | `pelanggan.sertifikat_tersedia` | `null` (buka beranda) | `status_permintaan` (bawaan menyala) |

Isi (netral; layar kunci): `judul` "Sertifikat kalibrasi sudah tersedia", `isi` "{n} sertifikat
kalibrasi perusahaan Anda sudah bisa dibuka di aplikasi." Hanya jumlah — tanpa nomor, nama alat,
nama perusahaan, atau hasil.

Aturan:

- Satu kabar, bukan satu per sertifikat. Yang dihitung hanya sertifikat perusahaan itu sendiri
  yang `terbit` dan belum digantikan (lewat `LingkupData`); `0` = tidak ada kabar.
- Sekali per akun per perusahaan: `tanda_tangan` `pelanggan.sertifikat_tersedia:<customer_id>`.
  Undangan ulang / pengaktifan kembali tidak mengirim lagi. Memanggil `daftarkan()` untuk anggota
  yang sudah aktif bukan "bergabung".
- Saklar `status_permintaan` dihormati, termasuk untuk anggota lama yang diundang kembali.
- Perusahaan yang `organization_id`-nya beda dari keanggotaannya, anggota/akun nonaktif: dilewati.
- Kegagalan tidak pernah menggagalkan pendaftaran anggota; log hanya `customer_member_id` dan
  kelas galat. Dikirim sesudah transaksi commit (`DB::afterCommit`).

Penjaga: `KabarSusulanAnggotaBaruTest`. Kebijakan produk yang masih terbuka (kabar ini
satu kali atau tiap kali bergabung kembali, perlu tidaknya tautan ke daftar sertifikat) dicatat
di `docs/pertanyaan-lab-notifikasi-susulan.md`.

### Catatan serah terima untuk aplikasi pelanggan (`sidik-pelanggan-mobile`, diperiksa pada `origin/main` 5d4d4a5)

**Tidak ada yang wajib diubah agar notifikasi ini tampil dan bisa dibuka.**

- `lib/screens/tautan.dart` sudah memetakan `pelanggan_sertifikat` + id → `SertifikatDetailScreen`,
  dipakai bersama oleh ketukan baris kotak masuk dan ketukan push. `lib/screens/notifikasi/notifikasi_screen.dart`
  hanya membaca `judul`/`isi`/`tautan`; `kategori` hanya dibedakan untuk `pelanggan_alat_jatuh_tempo`.
  Jadi `pelanggan.sertifikat_terbit` dan `pelanggan.sertifikat_direvisi` tampil dengan judul/isi dari
  server dan membuka detail sertifikat. `test/model_test.dart` sudah menguji bentuk tautan ini.
- Teks kosong-state kotak masuk dan teks izin push ("Kami kabari saat sertifikat terbit …") sudah
  menjanjikan kabar ini; sekarang janjinya benar.

Yang bisa dipertimbangkan (tidak memblokir, belum dikerjakan di repo aplikasi):

1. **Tidak ada layar `preferensi-notifikasi` di aplikasi** (tidak ada rujukan ke endpoint itu di `lib/`).
   Saklar `status_permintaan` karenanya tidak bisa dimatikan pengguna dari aplikasi; bawaannya menyala.
   Bila layar itu dibuat, labelnya jangan "status permintaan" saja — permintaan kalibrasi dicabut
   (K-50-09) dan saklar itu sekarang juga memegang kabar sertifikat terbit.
2. Id kanal Android push `sidik_kerja` / `sidik_pengingat` tidak ditemukan di kode Android aplikasi
   pelanggan (`lib/`, `android/`). Pengingat jatuh tempo sudah memakai pola yang sama; perilaku
   kanal bawaan FCM di HP nyata **belum diverifikasi**.
3. `kategori` baru tidak punya ikon khusus; kotak masuk memakai tampilan yang sama untuk semua baris.


## 9. Pencarian dari NOMOR ORDER (additive, 11 Nov 2026)

Tanpa migrasi, tanpa field respons baru, tanpa rute baru — hanya parameter `q` yang kini lebih luas.

| Rute | Perubahan |
|---|---|
| `GET /sertifikat?q=` | Selain nomor sertifikat, nama alat, dan nomor seri, `q` kini juga mencocokkan **nomor order**: `calibration_sessions.nomor_order` (yang tercetak di sertifikat) dan `orders.nomor` (nomor order pelacakan) dari sertifikat tersebut. Pencocokan memakai `PolaCari` (§13; sebelum 13 Nov 2026 `LIKE %q%` harfiah), `max:100` karakter. |
| `GET /paket?q=` | **Parameter baru** (opsional, `max:100`): mencari `orders.nomor` (`PolaCari`, §13). Berlaku bersama `selesai`, `per_page`, dan pagination. |

Aturan isolasi tidak berubah dan dijaga `IsolasiPerusahaanTest` serta `CariDariNomorOrderTest`:

- Pencarian hanya berjalan **di dalam** himpunan milik perusahaan pemanggil (`LingkupData`). Nomor order PT
  lain dijawab `200` dengan daftar kosong (`meta.total = 0`), sama persis dengan nomor yang tidak ada —
  bukan `403`, bukan `404`.
- Order yang dicocokkan lewat `orders.nomor` dikunci ke `customer_id` pemanggil (dari `Konteks`, tidak dari
  request); sesi yang salah-tautan ke order PT lain tidak bisa dipakai menebak nomor itu.
- Nomor order yang tercetak di sertifikat dibaca dari kolom `calibration_sessions.nomor_order`, bukan dari
  `snapshot.header.order_number` (pencarian di dalam JSON tidak dibuktikan setara di MySQL; kolom
  biasanya sama dengan isi snapshot karena Order Number wajib terisi sebelum sesi disetujui).

Aplikasi pelanggan tidak wajib diubah; kolom pencarian yang sudah ada otomatis menerima nomor order.

> **Diperbarui 13 Nov 2026 (§13):** pencocokan tidak lagi `LIKE %q%` harfiah — pemisah (`/ - . _` dan spasi)
> tidak berpengaruh, dan `%`/`_` yang diketik bukan wildcard.


## 10. Tindak lanjut temuan aplikasi Pelanggan (additive/penyempitan sisi server, 12 Nov 2026)

Tanpa migrasi, tanpa rute baru, tanpa versi `/v2`. `/pelanggan/v1` tidak berubah perilaku untuk klien lama.

| Rute | Perubahan | Aman untuk app 0.2.2 karena |
|---|---|---|
| `GET /anggota` | Untuk pemanggil **staf**: `undangan_menunggu` = `[]` dan `anggota[].orang.telepon` milik rekan = `null` (milik diri sendiri tetap nomor). PIC utama tidak berubah. Rincian di §3 `GET /anggota`. | `DaftarAnggota.dariJson` membaca `undangan_menunggu` dengan `?? const []` dan sudah membuangnya untuk non-PIC; `Anggota.dariJson` tidak membaca `telepon`. |
| `POST /auth/terima-undangan` | Field baru `data.akun_sudah_ada` (bool) di balasan **201**. Rincian di §1. | Kunci tambahan diabaikan klien yang tidak membacanya. |

Pembatasan `GET /anggota` ditegakkan **di server** (`AnggotaController::index` tidak lagi menjalankan query
undangan untuk staf, `AnggotaResource` mengisi `telepon` hanya bila pemintanya PIC utama atau barisnya milik
dirinya sendiri) — aplikasi yang dimodifikasi atau `curl` dengan token staf memperoleh jawaban yang sama
dengan aplikasi resmi. Penjaga: `AnggotaDanPeranTest`, `TerimaUndanganTest`, `IsolasiPerusahaanTest`,
`KontrakResponsPelangganTest` (fixture PIC `anggota.json` tidak berubah; fixture baru `anggota-staf.json`;
`terima-undangan.json` bertambah satu kunci, `akun_sudah_ada` — perubahan additive, tidak ada kunci yang hilang).


## 11. Perbaikan keamanan: `terima-undangan` untuk email yang SUDAH punya akun (12 Nov 2026)

**Ini satu-satunya perubahan perilaku `/pelanggan/v1` pada gelombang ini, dan disengaja.** Aturan
"`/pelanggan/v1` hanya additive" (AGENTS.md §Modul Pelanggan butir 6) dikecualikan di sini karena yang
diubah adalah lubang pengambilalihan akun, bukan fitur. Tanpa migrasi, tanpa rute baru, tanpa `/v2`.
**Akun BARU tidak berubah sama sekali** (sandi di formulir tetap sandi baru yang disimpan, balasan 201
sama persis).

**Lubangnya.** Untuk email yang sudah punya akun pelanggan, server hanya memeriksa `role` lalu
menerbitkan token — tanpa sandi, tanpa status, tanpa organisasi. Admin lab menerima kode polos undangan
(`POST /api/customers/{c}/undangan` → `data.kode`), jadi dapat mengundang email pelanggan mana pun, menukar
kodenya sendiri dengan `sandi` sembarang, dan memegang token akun itu (bukti: `UndanganAkunLamaTest::
test_regresi_admin_lab_tidak_bisa_mengambil_alih_akun_pelanggan_lama`).

**Aturan sekarang** (rincian urutan dan kode galat di §1 `terima-undangan`):

- **(A) Sandi akun lama wajib benar** (`Hash::check`). Salah = **422 `sandi_akun_lama_salah`**. Kegagalan
  dihitung di ember yang **sama** dengan `masuk` (5 per 15 menit per email → **429 `terlalu_sering`**),
  jadi jatah menebak satu akun tidak berlipat ganda lewat dua pintu. Sandi benar mengosongkan hitungan,
  seperti `masuk`. Tiap kegagalan mencatat satu baris `audit_logs` (`undangan_ditolak`,
  `new_data.alasan = sandi_salah`, `percobaan_ke`, tanpa pelaku, tanpa sandi/kode/email).
- **(E) Organisasi.** `users.organization_id` harus sama dengan organisasi perusahaan dan undangan; kalau
  beda → **422 `undangan_organisasi_berbeda`** (alasan `organisasi_beda` di audit).
- **(F) Status.** Kode dan status HTTP sama dengan `masuk` karena memakai satu method: `pending_email` →
  403 `email_belum_diverifikasi`; `nonaktif` atau `dianonimkan_pada` terisi → 403 `akun_nonaktif`.
  Satu-satunya beda: `message` `email_belum_diverifikasi` di jalur undangan menyuruh menghubungi PT Sidik
  (tidak ada kode 6 digit untuk diminta; `kirim-ulang-otp` sudah dicabut).
- **Satu kode, satu penukaran.** Klaim undangan atomik sesudah sandi terbukti (§1); dua request bersamaan
  menghasilkan satu token, satu keanggotaan, satu audit `undangan_ditukar`.
- **(D) Penukaran yang sah** mencatat satu baris `audit_logs` (`undangan_ditukar`, entitas `users`,
  `changed_by` = akun itu, `old_data`/`new_data.jumlah_perusahaan_aktif`, `customer_id`, `peran`,
  `diundang_oleh`, `undangan_id`, `ip`) dan mengirim **notifikasi netral** ke pemilik akun
  (`kategori` `pelanggan.akun_ditautkan`, judul "Akun Anda ditautkan ke perusahaan lain", tanpa nama
  perusahaan, IP, atau `tautan`; tidak melewati saklar `PreferensiNotifikasi`).
- **Pihak tanpa kode sah tidak melihat apa pun dari butir di atas.** Kode salah / terpakai / kedaluwarsa
  / dibatalkan tetap satu jawaban `undangan_tidak_berlaku` apa pun akunnya, tidak menyentuh ember sandi
  (jadi tidak bisa dipakai mengunci login pemilik akun), dan tidak menulis audit. Pemeriksaan sandi,
  organisasi, dan status hanya berjalan setelah kodenya terbukti sah; sandi lebih dulu supaya status dan
  laboratorium akun tidak terbaca tanpa sandinya.
- Akun internal tetap `undangan_akun_internal` dan sandinya tidak pernah diperiksa di pintu ini.

**Dampak untuk aplikasi pelanggan 0.2.2 (tidak diubah di repo aplikasi oleh perbaikan ini).** Aplikasi itu
selalu meminta "sandi baru" dan menebak "akun lama" dari jawaban; pengguna dengan email yang sudah punya
akun yang mengisi sandi baru sekarang menerima **422 `sandi_akun_lama_salah`** (layar menampilkan
`message` sebagai galat formulir, kode undangan tetap hidup) dan harus mengisi sandi akun lamanya. Dialog
"sandi baru tidak dipakai" menjadi menyesatkan. Perubahan yang dibutuhkan aplikasi ditulis lengkap di
`docs/perintah-frontend-undangan-akun-lama.md`.

Penjaga: `UndanganAkunLamaTest` (regresi pengambilalihan, sukses + audit + notifikasi, akun baru tidak
berubah, ember dibagi dengan `masuk`, organisasi, tiga status, pihak tanpa kode), `TerimaUndanganTest`
(`test_akun_sudah_ada_true_…` kini mengirim sandi akun lama), `MasukKeluarTest` (refactor status `masuk`).


## 12. Garis waktu sertifikat (additive, 12 Nov 2026)

Rute baru `GET /sertifikat/garis-waktu`, satu rute, tanpa migrasi data dan tanpa perubahan pada rute yang
ada (`/sertifikat`, `/sertifikat/{id}`, `/sertifikat/{id}/unduh` tidak berubah). Contoh respons nyata dan
alur layar ada di [`perintah-frontend-arsip-cari.md`](perintah-frontend-arsip-cari.md) §7.

- Sertifikat perusahaan pemanggil dikelompokkan TAHUN > BULAN > PEKAN > HARI menurut `diterbitkan_pada`.
  Pekan = ISO 8601 (Senin–Minggu), **dipotong per bulan** supaya hitungan pekan menjumlah ke bulannya.
- Parameter: `tingkat` (`tahun` | `bulan` | `pekan` | `hari`), induk `tahun` / `bulan` / `pekan`,
  `tanggal`, `q` (2–100; biaya O(N) per lab, debounce ≥ 300 ms), `termasuk_digantikan` (bawaan tidak, sama\n  dengan `/sertifikat`), `per_page` (≤50),
  `page`. Induk yang tidak sesuai tingkat → `422`.
- Respons: `data.{tingkat, induk, total_dokumen, kelompok[], item[]}` + `meta`. `item` (hanya tingkat
  `hari`) berbentuk **persis baris `GET /sertifikat`** (`SertifikatPelangganResource`) ditambah
  `nomor_order` (dari snapshot, yang tercetak di PDF) — model baris di app bisa dipakai ulang.
- `q` memakai pencarian terpadu: nomor sertifikat dinormalisasi (huruf, `/`, `-`, spasi diabaikan; revisi
  ikut), nomor seri, nomor order, nama alat. Order hanya dari order milik perusahaan pemanggil. Sejak
  13 Nov 2026 `GET /sertifikat?q=` juga tidak peduli pemisah (§13), dan `.` serta `_` ikut jadi pemisah di
  garis waktu.
- Isolasi: kueri dasarnya `LingkupData::sertifikat()` — `customer_id` dari `KonteksPerusahaan`, tidak dari
  request (`?customer_id=` diabaikan). Sertifikat perusahaan lain tidak pernah terhitung, tampil, atau
  tertemu; kasusnya di `IsolasiPerusahaanTest` dan `GarisWaktuSertifikatPelangganTest`.
- Throttle `pelanggan-garis-waktu` 60/menit per pengguna.


## 13. Kata cari `q` tidak peduli pemisah (additive, 13 Nov 2026)

Tanpa migrasi, tanpa rute baru, tanpa field respons baru, tanpa parameter baru. Hanya cara server membaca `q`
yang berubah, di tiga rute daftar:

| Rute | Kolom yang dicari |
|---|---|
| `GET /sertifikat?q=` | nomor sertifikat, nama alat, nomor seri, Order Number tercetak (`calibration_sessions.nomor_order`), nomor order pelacakan (`orders.nomor`) |
| `GET /alat?q=` | nama alat, nomor seri, nomor identifikasi, merek |
| `GET /paket?q=` | nomor order (`orders.nomor`) |

`GET /sertifikat/garis-waktu?q=` sudah tidak peduli `/ - spasi` sejak §12; kini `.` dan `_` ikut, dan nomor seri
dibandingkan dengan cara yang sama.

**Aturannya** (`App\Services\Pencarian\PolaCari`):

1. `q` dipecah di rangkaian pemisah: spasi/tab, `-`, `/`, `\`, `_`, `.`, dan `%`. Tiap potongan harus muncul di
   kolom **berurutan**, apa pun pemisah yang tersimpan di antaranya. `CAL-2026-10-0001`, `cal 2026 10 0001`,
   `CAL.2026.10.0001`, `CAL_2026_10_0001`, dan `CAL\2026\10\0001` semuanya menemukan `CAL/2026/10/0001`. Sebaliknya
   nomor yang tersimpan `ISO-A-0001` ditemukan oleh `iso/a/0001`.
2. Potongan boleh **dilewati di tengah** (`CAL 2026 0001` menemukan `CAL/2026/10/0001`), tetapi tidak boleh
   **tertukar urutannya** (`CAL 0001 2026` tidak menemukan apa-apa). Tiap potongan dicocokkan sebagai teks
   "mengandung", seperti dulu.
3. Huruf besar/kecil tidak berpengaruh.
4. Paling banyak **8 potongan pertama** yang dipakai; sisanya diabaikan. `max:100` karakter tetap, 101 → `422`.
5. Kata tanpa pemisah berperilaku sama seperti sebelumnya (`%kata%`); hasilnya tidak pernah lebih sedikit dari dulu.
6. **`%` dan `_` yang diketik bukan wildcard lagi** — keduanya jadi pemisah. Kata yang **hanya** berisi pemisah
   (`%`, `-`, `/`, `_`, `.`, spasi) dijawab `200` dengan `data: []` dan `meta.total: 0`, **bukan** daftar utuh.
   (Dulu `%` dan `_` mencocokkan semuanya.) Kata kosong tetap berarti "tanpa `q`" seperti biasa.
7. **Hasil bisa lebih banyak dari dulu** untuk kata yang berpemisah — itu tujuannya. Potongan pendek seperti `0001`
   atau `10` bisa mencocokkan beberapa nomor; layar sebaiknya menampilkan semua baris yang kembali, bukan
   mengambil baris pertama saja.

**Yang tidak berubah:** bentuk respons (`data[]`, `meta`), `per_page`, `termasuk_digantikan`, `saring`, `selesai`,
urutan hasil, throttle, dan isolasi perusahaan. Pencarian tetap hanya berjalan **di dalam** himpunan
`LingkupData` perusahaan pemanggil: nomor, seri, atau order milik PT lain dijawab `200` + daftar kosong, persis
sama dengan nomor yang tidak ada (bukan `403`/`404`), sebanyak apa pun pemisahnya dilonggarkan.

**Untuk aplikasi Pelanggan.** Teks petunjuk kolom cari Arsip (app Pelanggan PR #19, 13 Nov 2026) yang menulis
"Tulis nomor persis seperti di sertifikat." sudah tidak benar setelah perubahan ini. Pengganti yang disarankan:

> Cari nomor sertifikat, nomor seri, atau Order Number. Tanda `/`, `-`, `.`, `_`, dan spasi boleh berbeda dari
> yang tercetak — misalnya `CAL-2026-10-0001` untuk `CAL/2026/10/0001`.

Aplikasi **tidak perlu** membersihkan atau mengubah huruf kata cari sebelum mengirim (kirim apa adanya, boleh
`trim`), dan tidak perlu menahan kata yang hanya berisi tanda baca — server menjawab kosong. Kosong = jangan
kirim parameternya. Debounce ≥ 300 ms tetap dianjurkan; biaya pencarian tidak berubah kelasnya.

Dijaga `Tests\Feature\Pelanggan\CariPemisahBedaTest` (tiga rute daftar), `GarisWaktuSertifikatPelangganTest` (garis
waktu), dan `Tests\Unit\Pencarian\PolaCariTest` (aturan di atas); `IsolasiPerusahaanTest` dan
`CariDariNomorOrderTest` tidak diubah dan tetap hijau.


## 14. Pelacakan alat: `equipment_id`, `sedang_dikerjakan`, penjaga tampilan, notifikasi tahap (additive, 13 Nov 2026)

PRD: `docs/permintaan-user-7.md` §57. Kontrak untuk aplikasi Pelanggan:
`docs/perintah-frontend-pelacakan-pelanggan.md`. **Tidak ada rute baru, tidak ada field yang dihapus atau
diganti nama.** Satu migrasi additive (kolom saklar `tahap_alat`, bawaan menyala).

### 14.1 `equipment_id` di item paket

`GET /paket` (`data[].alat[]`), `GET /paket/{id}` (`data.alat[]`), `GET /beranda` (`data.paket_berjalan[].alat[]`):
tiap item membawa `equipment_id` (= `id` di `GET /alat/{id}`). Urutan kunci item sekarang:
`id`, `equipment_id`, `nama`, `merk`, `serial`, `tahap`, `tahap_label`, `diserahkan_kepada`, `sertifikat_id`.
`id` tetap `order_items.id` (kunci teknis); satu alat bisa muncul di beberapa paket, jadi `equipment_id`
bukan kunci unik daftar item.

### 14.2 `sedang_dikerjakan` di objek alat

`GET /alat` (`data[]`), `GET /alat/{id}` (`data`), `GET /beranda` (`data.perlu_perhatian[]`):

```json
"sedang_dikerjakan": { "paket_id": 120, "order_item_id": 981, "nomor_order": "ORD/2026/11/0042",
                       "tahap": "menunggu_pemeriksaan", "tahap_label": "Hasil sedang diperiksa",
                       "garis_waktu": [ { "kode": "diterima", "label": "Alat diterima lab", "lewat": true, "sekarang": false }, "..." ] }
```

(Kunci `garis_waktu` ditambahkan 14 Nov 2026, lengkap di §15.2; contoh di atas memotong isinya.)
atau `null`. Kuncinya SELALU ada di tiga rute itu. Aturan (`App\Services\Pelanggan\PaketAktifAlat`):

| Aturan | Isi |
|---|---|
| Lingkup | hanya paket **perusahaan pemanggil** yang berjalan: `LingkupData::paketAktif()` (bukan `selesai`, bukan `dibatalkan`, `customer_id` + `organization_id` disaring). Order perusahaan lain yang memuat alat ini tidak pernah terlihat |
| Diserahkan | alat dengan tahap `diserahkan` → `null`; paket berjalan lain (bila ada) dipakai |
| Beberapa paket | yang terbaru: `tanggal_masuk`, lalu `order_id`, lalu id item |
| `tahap` | tahap yang dilihat pelanggan (pengesahan dilipat ke `menunggu_pemeriksaan`), sama dengan `/paket` |
| Biaya | empat kueri per halaman, berapa pun jumlah alatnya (dijaga `PelacakanAlatPelangganTest`) |

Enam kunci itu saja (lima yang asli dari 13 Nov 2026, `garis_waktu` dari 14 Nov 2026, §15.2). Tidak ada nama
teknisi/pereview, kode teknisi, nomor sesi, kondisi terima, catatan, status/peringatan hitung.

### 14.3 Penjaga tampilan: item beralat pelanggan lain disembunyikan

Item paket yang `equipments.customer_id`-nya **tidak null dan berbeda** dari perusahaan pemanggil (atau yang
`organization_id`-nya beda) **tidak dikirim** di `GET /paket`, `GET /paket/{id}` (termasuk `garis_waktu`), dan
`GET /beranda` (`paket_berjalan`). Yang disembunyikan **itemnya**, bukan paketnya; `jumlah_alat`,
`jumlah_selesai`, `tahap`, dan `garis_waktu` dihitung dari item yang terlihat. Alat tanpa pemilik (`customer_id`
null) tetap tampil; alat yang dihapus lunak tetap dihitung. Satu tempat: `LingkupData::relasiPaket()`.
Dijaga `IsolasiPerusahaanTest` (tiga pintu) dan `PelacakanAlatPelangganTest`.

Ini juga menambal sisi tulis: `POST /api/orders` dan `PUT /api/orders/{id}` (aplikasi Lab) menolak `422` bila alat
milik pelanggan lain (`OrderRequest`; `docs/permintaan-user-7.md` §57).

### 14.4 Saklar `tahap_alat` dan notifikasi `pelanggan.tahap_alat`

`GET /preferensi-notifikasi` dan `PUT /preferensi-notifikasi` sekarang membawa **lima** kunci:

```json
{ "data": { "pengingat_jadwal": true, "status_permintaan": true, "pesan_lab": true,
            "ringkasan_email_mingguan": false, "tahap_alat": true } }
```

`tahap_alat` bawaan **menyala** (anggota tanpa baris preferensi pun menerima), per anggota per perusahaan seperti
saklar lain. `PUT` sebagian tetap berlaku; nilai bukan boolean → `422`.

| Kejadian | `kategori` | `tautan` | Saklar |
|---|---|---|---|
| Tahap yang dilihat pelanggan untuk satu alat berubah (fisik: `siap_diambil`, `diserahkan`; turunan, **bawaan MATI**: `dikalibrasi`, `perlu_diulang`, `menunggu_pemeriksaan`) | `pelanggan.tahap_alat` | `{tipe: "pelanggan_paket", id: <id paket>}` (**tipe baru**) | `tahap_alat` |

Isi: `judul` "Status alat Anda diperbarui"; `isi` "{nama} {merk} (No. seri {serial}): {tahap_label}. Order {nomor}.".
Tidak memuat nama perusahaan, nama teknisi/penerima/pereview, kode internal, nomor sesi, kondisi terima, catatan,
PASS/FAIL. Aturan pengiriman (`App\Services\Pelanggan\KabarTahapAlat`):

- Hanya bila tahap versi pelanggan **benar-benar berpindah**. Tahap fisik menang atas turunan, jadi perubahan sesi
  sesudah tahap fisik dicatat tidak dikabarkan; `disetujui` tidak mengubah "Hasil sedang diperiksa" (tidak dikabarkan).
- `sertifikat_terbit` **tidak** lewat kategori ini (sudah ada `pelanggan.sertifikat_terbit`); mundur dari tahap
  sertifikat (ditarik/direvisi) juga tidak (itu `pelanggan.sertifikat_direvisi`).
- Penerima: anggota aktif + akun aktif perusahaan pemilik order, lewat `PreferensiNotifikasi::penerima(…, 'tahap_alat')`.
  PT lain di lab yang sama tidak menerima apa pun; order `dibatalkan` dan item beralat pelanggan lain dilewati.
- Sekali per peristiwa per akun (`tanda_tangan` `pelanggan.tahap_alat:<item>:<tahap>:<peristiwa>`); tahap yang sama
  pada peristiwa baru tetap dikirim.
- Dikirim lewat `ShouldQueueAfterCommit` dan saluran `database`/`broadcast`/`push` yang ada. Kegagalan tidak pernah
  menggagalkan serah terima atau penyimpanan sesi; log hanya `order_item_id` + kelas galat.
- Titik pemicu: `POST /api/pelacakan/item/{item}/tahap-fisik` (fisik) dan observer `SesiKabarTahapAlat` pada
  `CalibrationSession` (turunan; hanya sesi ber-`order_item_id`). Sejak 13 Nov 2026 sesi BARU otomatis tertaut ke item
  order aktif alatnya saat dibuat bila ada TEPAT SATU kandidat (`PenautanSesiKeOrder`, `docs/permintaan-user-7.md` §57 F); ambigu atau sesi lama tidak.
- **Kabar tahap TURUNAN bawaan MATI** (env `KABAR_TAHAP_TURUNAN`, config `pelanggan.kabar_tahap_turunan`) sampai aplikasi Pelanggan punya layar preferensi;
  kabar tahap FISIK dan `pelanggan.sertifikat_terbit` tidak terpengaruh. Tampilan `/paket` tetap hidup.
- Tautan `pelanggan_paket` belum dipetakan aplikasi Pelanggan (`lib/screens/tautan.dart` mengenal `pelanggan_sertifikat` dan
  `pelanggan_alat`): tipe yang belum dikenal menghasilkan `null` dan pemanggil yang memutuskan (push -> kotak masuk). Isi
  notifikasi tetap terbaca utuh.

Penjaga: `KabarTahapAlatTest` (19 kasus), `PreferensiNotifikasiTest`.


## 15. Beranda "Jejak": hitungan `ringkasan`, `garis_waktu` per alat, nilai tahap terkunci (additive, 14 Nov 2026)

PRD: `docs/permintaan-user-7.md` §59. Kontrak untuk aplikasi Pelanggan: `docs/perintah-frontend-pelacakan-pelanggan.md`
§6. **Tidak ada rute baru, tidak ada migrasi, tidak ada field yang dihapus atau diganti nama.** Semua kunci baru
OPSIONAL dari sisi aplikasi (aplikasi lama mengabaikannya; aplikasi baru jatuh ke perilaku lama bila kuncinya tidak ada).

### 15.1 `data.ringkasan` di `GET /beranda`: empat hitungan baru

Lima kunci lama tidak berubah (`jumlah_alat`, `lewat_jatuh_tempo`, `segera_jatuh_tempo`, `paket_berjalan`,
`notifikasi_belum_dibaca`), empat kunci baru ditambahkan di belakangnya. Semuanya bilangan bulat >= 0, dihitung dari
seluruh data perusahaan pemanggil (`LingkupData`: `customer_id` + `organization_id`), **tidak ikut batas daftar**
(5 sertifikat, 3 paket) di bawahnya.

| Kunci | Definisi persis | Diadu ke |
|---|---|---|
| `alat_berlaku` | Alat **aktif** dengan `status_alat` = `terkalibrasi` ATAU `mendekati_jadwal`: sudah pernah dikalibrasi (sertifikat terbit di sistem atau `tanggal_kalibrasi_terakhir` terisi) dan jatuh temponya hari ini atau sesudahnya, atau tidak berjadwal. **Tidak** termasuk `lewat_jadwal`, `belum_pernah`, `nonaktif` | jumlah `status_alat` `terkalibrasi` + `mendekati_jadwal` di `GET /alat` |
| `alat_belum_pernah` | Alat **aktif** dengan `status_alat` = `belum_pernah`: tidak ada sertifikat `terbit` di sistem DAN `tanggal_kalibrasi_terakhir` kosong | jumlah `status_alat == "belum_pernah"` di `GET /alat` |
| `paket_siap_diambil` | Paket **berjalan** (bukan `selesai`, bukan `dibatalkan`) perusahaan ini yang `tahap`-nya `siap_diambil` menurut `TahapPaket`, dari item yang TERLIHAT (item beralat pelanggan lain tersembunyi, sama dengan `/paket`). Tahap paket = tahap alat yang paling tertinggal: semua alat terlihat `siap_diambil` atau `diserahkan`, sekurangnya satu `siap_diambil` | jumlah `tahap == "siap_diambil"` di `GET /paket` |
| `sertifikat_baru_7_hari` | Sertifikat `terbit`, belum digantikan, milik perusahaan ini (kepemilikan dari alat sesinya, termasuk alat yang dihapus lunak), dengan `diterbitkan_pada` dari 7 hari lalu sampai hari ini (kolom tanggal; hari ini dan tanggal-7 ikut, tanggal di depan hari ini TIDAK). Revisi yang terbit dihitung satu kali; pendahulunya (digantikan) dan yang `dibatalkan` tidak | himpunan yang sama dengan `sertifikat_terbaru`, tanpa `limit` |

Catatan yang perlu diketahui aplikasi:

- `jumlah_alat` **tetap** semua alat aktif, termasuk yang `belum_pernah`. `alat_berlaku` + `alat_belum_pernah` <=
  `jumlah_alat`; selisihnya persis alat `lewat_jadwal` (aktif). Jangan memakai `lewat_jatuh_tempo`/`segera_jatuh_tempo`
  sebagai pecahan dari `jumlah_alat`: dua kunci lama itu dihitung dari tanggal jatuh tempo saja dan tidak peduli
  `belum_pernah`.
- **Keputusan pemilik (14 Nov 2026): alat `mendekati_jadwal` IKUT `alat_berlaku`.** Sertifikatnya belum jatuh tempo, jadi
  nama "berlaku" tidak boleh mengecualikannya; jendela 30 hari itu urusan `segera_jatuh_tempo`. (Versi pertama hari yang sama
  menghitung `terkalibrasi` saja, mengikuti `kebutuhan-api-pelanggan.md` §7a di `sidik-pelanggan-mobile`; teks di repo itu
  perlu ikut diubah.) Aplikasi **tidak terpengaruh**: kalimat "Semua alat Anda berlaku." hanya tercapai bila daftar
  perhatian kosong, dan alat `mendekati_jadwal` sudah mengisinya lewat `segera_jatuh_tempo`. Kalimat itu hanya aman dipakai
  bila `alat_berlaku` = `jumlah_alat`.
- Biaya (`App\Services\Pelanggan\RingkasanBerandaPelanggan`): satu kueri `count()` per angka untuk `alat_berlaku`,
  `alat_belum_pernah`, `sertifikat_baru_7_hari`. `paket_siap_diambil` memakai `TahapPaket` yang sama dengan `/paket` (tahap
  sengaja tidak disimpan, jadi tidak diulang dalam SQL) dengan **lima kueri tetap**, berapa pun jumlah paketnya, dan hanya
  memuat paket berjalan yang punya sekurangnya satu item `tahap_fisik` = `siap_diambil` (prasaring SQL di kueri `orders`
  yang sama: nol kueri tambahan; sah karena `siap_diambil` hanya lahir dari kolom itu, dikunci `TahapPaketTerkunciTest`).
  **Batas skala belum diukur** (perusahaan dengan ratusan paket yang berisi item siap). Tidak ada N+1; dijaga `RingkasanBerandaPelangganTest::test_jumlah_kueri_beranda_tidak_bertambah_dengan_banyaknya_alat_paket_dan_sertifikat`.

### 15.2 `sedang_dikerjakan.garis_waktu`: jejak tahap per alat

`GET /alat` (`data[]`), `GET /alat/{id}` (`data`), `GET /beranda` (`data.perlu_perhatian[]`): `sedang_dikerjakan` (§14.2)
sekarang membawa **enam** kunci, `garis_waktu` yang baru di belakang:

```json
"sedang_dikerjakan": {
  "paket_id": 120, "order_item_id": 981, "nomor_order": "ORD/2026/11/0042",
  "tahap": "menunggu_pemeriksaan", "tahap_label": "Hasil sedang diperiksa",
  "garis_waktu": [
    { "kode": "diterima",             "label": "Alat diterima lab",       "lewat": true,  "sekarang": false },
    { "kode": "dikalibrasi",          "label": "Sedang dikalibrasi",      "lewat": true,  "sekarang": false },
    { "kode": "menunggu_pemeriksaan", "label": "Hasil sedang diperiksa",  "lewat": false, "sekarang": true  },
    { "kode": "sertifikat_terbit",    "label": "Sertifikat sudah terbit", "lewat": false, "sekarang": false },
    { "kode": "siap_diambil",         "label": "Siap diambil",            "lewat": false, "sekarang": false },
    { "kode": "diserahkan",           "label": "Sudah diserahkan",        "lewat": false, "sekarang": false }
  ]
}
```

Bentuknya **sama persis** dengan `garis_waktu` di `GET /paket/{id}` (`[{kode, label, lewat, sekarang}]`): satu fungsi,
`TahapPaket::garisWaktu($tahap, untukPelanggan: true)`, dipanggil dengan **tahap ALAT itu** (bukan tahap paket; paket
berisi dua alat bisa membuat dua jejak berbeda). Tidak ada kueri tambahan. Tidak ada kunci `status` terpisah: `lewat`
(sudah dilalui), `sekarang` (di sini), dan keduanya `false` = nanti. Bila `sedang_dikerjakan` `null`, tidak ada jejak.

### 15.3 Nilai yang TERKUNCI (urutan dan label tahap)

Aplikasi Pelanggan masih menyimpan **salinan** urutan tahap (`lib/models/garis_tahap_pelanggan.dart` di
`sidik-pelanggan-mobile`, portasi `_garisServer` di `test/beranda_jejak_test.dart`) untuk layar yang belum membaca
`garis_waktu`. Nilai berikut dikunci `Tests\Unit\TahapPaketTerkunciTest`; mengubah salah satunya membuat tes merah
dengan pesan **"beri tahu app Pelanggan (salinan Dart)"**.

`TahapPaket::URUTAN` (awal ke akhir) dan `LABEL_PELANGGAN`:

| # | Kode | Label pelanggan |
|---|---|---|
| 0 | `diterima` | Alat diterima lab |
| 1 | `dikalibrasi` | Sedang dikalibrasi |
| 2 | `perlu_diulang` | Sedang dikerjakan ulang |
| 3 | `menunggu_pemeriksaan` | Hasil sedang diperiksa |
| 4 | `menunggu_pengesahan` | Hasil sedang diperiksa |
| 5 | `sertifikat_terbit` | Sertifikat sudah terbit |
| 6 | `siap_diambil` | Siap diambil |
| 7 | `diserahkan` | Sudah diserahkan |

Aturan jejak untuk pelanggan (`garisWaktu(..., untukPelanggan: true)`), semuanya terkunci:

- `menunggu_pengesahan` **dilipat** ke `menunggu_pemeriksaan` (kode itu tidak pernah terlihat di `tahap` maupun
  `garis_waktu`; `PaketPelangganResource::untukPelanggan`).
- Jejak berisi **enam** langkah: `diterima`, `dikalibrasi`, `menunggu_pemeriksaan`, `sertifikat_terbit`, `siap_diambil`,
  `diserahkan`. `perlu_diulang` HANYA muncul (langkah ketiga, jadi **tujuh** langkah) saat tahapnya memang `perlu_diulang`.
- `lewat` = posisinya di `URUTAN` lebih awal dari tahap sekarang; `sekarang` = posisi yang sama; tepat satu langkah
  `sekarang`.
- **Kode tahap yang tidak dikenal** (hanya mungkin lahir dari perubahan `TahapPaket`; `order_items.tahap_fisik` berupa enum
  `siap_diambil`/`diserahkan`): `garisWaktu()` menandai langkah pertama, `diterima`, sebagai `sekarang` dan tidak menandai
  satu pun `lewat`. Di `sedang_dikerjakan`, `tahap` membawa kode itu apa adanya dan `tahap_label` jatuh ke kode itu sendiri.
  Aplikasi sebaiknya menampilkan `tahap_label` dan `garis_waktu` dari server, bukan menafsirkan kode.
- **Perbedaan yang SENGAJA antara server dan salinan Dart:** untuk kode asing server menandai `diterima` sebagai `sekarang`;
  salinan Dart tidak menandai langkah mana pun (aplikasi tidak mengarang tik "sekarang" untuk kode yang tidak
  dikenalnya). Keduanya dibiarkan berbeda; jejak dari server yang dipakai, salinan Dart hanya cadangan.

### 15.4 Isolasi dan penjaga

Semua angka dan jejak di-scope perusahaan DAN lab (`LingkupData`); `customer_id` di query string tidak dipercaya. Order
PT B yang memuat alat PT A tidak menggeser `paket_siap_diambil` A dan tidak melahirkan `sedang_dikerjakan`/`garis_waktu`
di alat A. Resource pelanggan tetap berdiri sendiri (tidak mewarisi Resource internal). Penjaga:
`RingkasanBerandaPelangganTest`, `GarisWaktuAlatPelangganTest`, `TahapPaketTerkunciTest`, `IsolasiPerusahaanTest`
(`test_ringkasan_beranda_dan_garis_waktu_alat_tidak_menembus_perusahaan_lain`), `PelacakanAlatPelangganTest`.

---

## 16. Akun mandiri & lacak di balik login (keputusan pemilik 5 Des 2026)

**Keputusan pemilik 5 Des 2026** menggantikan "Akun Lahir dari Undangan" (18 Sep) dan
"lacak tanpa login" (4 Des). Ini perubahan MERUSAK yang disengaja pada `/pelanggan/v1`
(pengecualian sadar atas AGENTS.md §Modul Pelanggan butir 6). Panduan klien lengkap:
`docs/perintah-frontend-akun-mandiri.md`.

| Rute | Sebelum | Sekarang |
|---|---|---|
| `POST /lacak` (tanpa token) | 200/404/422/429 | **404** (dicabut) |
| `GET /lacak/sertifikat/{s}/unduh` (tautan bertanda tangan) | PDF / 404 | **404** (dicabut; unduh lewat `GET /sertifikat/{id}/unduh` yang login) |
| `GET /lacak?q=` | — | **BARU**, butuh token + akun aktif + perusahaan. `q` wajib (maks 120): nomor seri (longgar pemisah), nomor order (`orders.nomor` / `calibration_sessions.nomor_order`), atau kode akses alat dari admin. Bentuk respons = `GET /alat` (`data[]` + `meta`). Tidak ada hasil = 200 `data: []`. Throttle 30/menit per pengguna (`pelanggan-lacak`) |
| `POST /masuk/google` email baru | 403 `akun_belum_terdaftar` | **202** `menunggu_persetujuan`, akun pending dibuat (lihat atas) |

Akun pending/tanpa perusahaan: tidak ada token dari Google; kalau toh memegang token
(mis. masuk email + sandi setelah atur ulang sandi), semua rute §3 menjawab 403
`akun_belum_diverifikasi` atau 404 — dijaga `PintuDaftarMandiriTertutupTest` dengan
menyapu seluruh rute dari router. Admin menghubungkan akun ke perusahaan lewat
`POST /api/akun-menunggu/{user}/setujui` (`docs/kontrak-api.md`).
