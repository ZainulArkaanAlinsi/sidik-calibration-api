# Perintah frontend: "Masuk dengan Google" (aplikasi Pelanggan)

Keputusan pemilik 4 Des 2026. Berkas ini berdiri sendiri untuk tim aplikasi
`sidik-pelanggan-mobile`.

## Prinsip

- Firebase Auth (project `sidik-kalibrasi`) HANYA dipakai untuk membuktikan
  "orang ini memegang akun Google dengan email X yang sudah diverifikasi".
- Akun, keanggotaan PT, dan seluruh data tetap di server SIDIK. Tidak ada
  Firestore. Token yang dipakai memanggil API tetap token Sanctum dari server.
- Google TIDAK membuat akun. Akun pelanggan hanya lahir dari undangan lab/PIC.
- OTP nomor HP tidak dikerjakan.

## Alur di aplikasi

1. Tombol "Masuk dengan Google" di layar Masuk (di samping email + sandi).
2. `google_sign_in` -> kredensial Google -> `FirebaseAuth.signInWithCredential`.
3. Ambil `await FirebaseAuth.instance.currentUser!.getIdToken()` (token segar,
   umur 1 jam). Jangan disimpan; kirim sekali.
4. `POST /api/pelanggan/v1/masuk/google`.
5. Sukses: simpan `data.token` persis seperti hasil `/auth/masuk`, lalu
   `FirebaseAuth.instance.signOut()` (sesi Firebase tidak dipakai lagi).
6. Keluar aplikasi tetap `POST /auth/keluar`; juga `GoogleSignIn().signOut()`
   supaya pemilihan akun muncul lagi di HP bersama.

## Kontrak

```
POST /api/pelanggan/v1/masuk/google
Content-Type: application/json

{ "id_token": "<Firebase ID token>", "nama_perangkat": "Pixel 8a Budi" }
```

- `id_token` wajib, string, maks 4096. `nama_perangkat` opsional, maks 120.
- Throttle sama dengan `/auth/masuk` (10/menit per IP, `kode: terlalu_sering`).
- Ikut sakelar `FITUR_PELANGGAN` (mati -> 503 `belum_tersedia`, sama seperti
  rute pelanggan lain).

### 200 sukses

Bentuk `data` IDENTIK dengan `POST /auth/masuk` (dirakit fungsi server yang
sama): `token`, `kedaluwarsa_pada`, `kemampuan`, `user` (AkunResource
pelanggan). Akun `pending_verifikasi` juga mendapat token ber-`kemampuan`
`pelanggan:menunggu`, sama seperti masuk email.

### Galat (bercabang pada `kode`, bukan `message`)

| HTTP | `kode` | Arti / tindakan aplikasi |
|---|---|---|
| 401 | `token_google_tidak_sah` | Token tidak lolos verifikasi (tanda tangan, aud/iss, kedaluwarsa, penyedia bukan `google.com`). Minta ulang token, coba sekali lagi. |
| 403 | `email_google_belum_terverifikasi` | Akun Google emailnya belum terverifikasi. Sarankan akun lain atau email+sandi. |
| **202** | — | **Keputusan pemilik 5 Des 2026.** Email belum punya akun → akun pelanggan `pending` dibuat, TANPA token. Badan: `{"status":"menunggu_persetujuan","pesan":"..."}`. Tampilkan layar "Akun Anda menunggu persetujuan PT Sidik" + tombol coba masuk lagi. Masuk lagi sebelum disetujui = 202 yang sama. Lihat `docs/perintah-frontend-akun-mandiri.md`. |
| 403 | `akun_belum_terdaftar` | Sejak 5 Des 2026 HANYA bila email punya undangan tertunda (`data.ada_undangan = true`): arahkan ke layar Terima Undangan (kode dari email). |
| 429 | `terlalu_sering` | Terlalu banyak akun baru dari jaringan ini (5/jam per IP). |
| 403 | `bukan_akun_pelanggan` | Email milik akun internal lab. Arahkan ke aplikasi teknisi. |
| 403 | `akun_nonaktif` | Sama seperti masuk email. |
| 403 | `email_belum_diverifikasi` | Akun lama berstatus pending email. Hubungi PT Sidik. |
| 409 | `akun_google_bentrok` | Akun SIDIK itu sudah terikat ke akun Google lain, atau akun Google ini sudah terikat ke akun SIDIK lain. Masuk dengan email+sandi, atau minta admin melepas ikatan Google. |
| 429 | `terlalu_sering` | Tunggu sebentar. |
| 503 | `masuk_google_tidak_tersedia` | Server belum disetel atau Google tidak terjangkau. Tawarkan email+sandi. |
| 422 | (validasi) | `id_token` kosong. |

## Pengikatan akun

- Masuk Google pertama yang berhasil mengikat `firebase_uid` ke akun (tercatat
  di audit). Sesudahnya akun itu hanya menerima akun Google yang sama.
- Ikatan lepas otomatis saat atur-ulang sandi, akun dinonaktifkan/dianonimkan, atau keanggotaan dinonaktifkan. Admin lab juga bisa melepasnya (`DELETE /api/pelanggan-akun/{id}/ikatan-google`); masuk Google berikutnya mengikat ulang.

## Yang TIDAK boleh dilakukan aplikasi

- Membuat akun atau menukar undangan dari hasil Google.
- Memakai Firebase ID token sebagai bearer API SIDIK.
- Menulis ID token atau email ke log/analitik/crash report.

## Konfigurasi server

`FIREBASE_PROJECT_ID` (bawaan: `FCM_PROJECT_ID`, lalu `sidik-kalibrasi`).
Kunci publik diambil dari
`https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com`
dan di-cache sesuai `Cache-Control: max-age`.
