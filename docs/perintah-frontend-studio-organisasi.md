# Kontrak Studio — akun sendiri dan organisasi

9 Des 2026. Dijaga `StudioAkunOrganisasiApiTest`. Controller dan aturan lab dipakai ulang (satu pintu), jadi validasi,
kode galat, dan jejak audit sama persis dengan rute lab.

## Gerbang

Token `studio` (`X-Klien: sidik-studio`) + akun == `STUDIO_AKUN`. Ganti sandi: akun Studio mana pun. Organisasi: juga peran
`super_admin` (admin/teknisi/viewer `403`). Token lab `403`. Selalu lab pemilik token; `organization_id` di body diabaikan.

## POST `/api/studio/me/ganti-sandi` (jatah `studio-ganti-sandi` 5/menit/akun)

Padanan `POST /api/me/ganti-sandi`. Body: `{"sandi_lama":"...","sandi":"...","sandi_confirmation":"..."}`.
Sandi baru: min 10 karakter, maks 72 byte, tidak bocor (HIBP), beda dari yang lama, konfirmasi cocok.

- 200 `{"message":"Sandi berhasil diganti.","data":{"sesi_dicabut":N}}`. Token Studio yang dipakai BERTAHAN; token lain akun itu
  (termasuk app lab di HP) dicabut. Audit: satu baris `users`/`diubah`, kolom `password` disensor.
- 422 `{"kode":"sandi_lama_salah","message":"Sandi lama tidak cocok."}`; sandi lemah/konfirmasi beda/sama dengan lama: 422 galat validasi `errors.sandi`.

## GET `/api/studio/organisasi` (baca 300/menit)

200 `{"data":{"id","nama","alamat","telepon","email","no_akreditasi","standar_akreditasi","akreditasi_mulai","akreditasi_berakhir",
"akreditasi_masih_berlaku","logo_url","punya_tanda_tangan","tanda_tangan":{...},"settings":{...}}}` (`OrganizationResource`, sama dengan `GET /api/organization`).

## PUT `/api/studio/organisasi` (jatah `studio-kelola-tulis` 60/menit)

Body parsial: `nama, alamat, telepon, email, no_akreditasi, standar_akreditasi, akreditasi_mulai, akreditasi_berakhir` dan
`settings` sebagai PATCH PER KUNCI (kunci tak dikirim tak disentuh, `null` membuang kunci, kunci di luar daftar `422`). Daftar kunci
dan rentang: `OrganizationController::SETTINGS_API`. Respons 200 `{"data": <bentuk GET>}`; audit `organizations`/`diubah`.

## Logo

`POST /api/studio/organisasi/logo` (multipart `logo`, PNG/JPG maks 2 MB) dan `DELETE /api/studio/organisasi/logo`: controller lab yang
sama. Tanda tangan penandatangan belum dibuka di Studio.
