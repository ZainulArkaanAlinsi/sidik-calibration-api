# Kontrak Studio — saklar fitur lab (`/api/studio/fitur`)

7 Des 2026. Dijaga `StudioFiturApiTest`. Padanan token Studio untuk `/api/organization/fitur`
(`docs/perintah-frontend-saklar-fitur.md`); controller lab dipakai ulang, payload dan respons sama persis.

## Gerbang

Token `studio` (`X-Klien: sidik-studio`) + akun == `STUDIO_AKUN` + peran `super_admin`.
Admin/teknisi/viewer: `403`. Token lab: `403`. Tanpa token: `401`. Rute lab `/api/organization/fitur`
tetap `403 bukan_aplikasi_ini` untuk token Studio. Tanpa parameter organisasi: yang dibaca/diubah SELALU
lab pemilik token; `organization_id` di body diabaikan. Jatah: baca 300/menit; tulis 20/menit (`fitur-saklar`)
dan 60/menit (`studio-kelola-tulis`). Lewat jatah: `429`.

## GET `/api/studio/fitur`

```json
{ "data": {
  "fitur": [ { "kode": "pindai_lembar", "label": "...", "deskripsi": "...", "aktif": true } ],
  "fitur_nonaktif": ["ocr_cloud"]
} }
```

Daftar tertutup (`FiturSaklar::DAFTAR`); Studio hanya menampilkan apa adanya, tanpa menambah kode.

## PUT `/api/studio/fitur`

Menetapkan daftar fitur yang MATI (menggantikan seluruhnya). Mengubah satu saklar = kirim daftar
`fitur_nonaktif` saat ini ditambah/dikurangi kode itu (ambil dari GET dulu). Daftar kosong = nyalakan semua.

```json
{ "fitur_nonaktif": ["ocr_cloud", "kirim_email_sertifikat"], "alasan": "OCR salah baca terus sejak kemarin" }
```

Respons `200`:

```json
{ "message": "Pengaturan fitur disimpan.",
  "perubahan": { "dimatikan": ["kirim_email_sertifikat"], "dinyalakan": [] },
  "data": { "fitur": [ ... ], "fitur_nonaktif": ["ocr_cloud", "kirim_email_sertifikat"] } }
```

Tanpa perubahan: `message` "Tidak ada perubahan.", tidak ada audit.

## Galat

- `422` `{message, errors}`: `fitur_nonaktif` wajib ada (boleh `[]`) dan berupa larik; kode tak dikenal;
  fitur inti (pengisian, perhitungan, persetujuan, penerbitan) tidak bisa dimatikan; `alasan` wajib 5-400 karakter.
- `403`, `401`, `429` seperti di atas.

## Jejak audit

Tiap fitur yang berubah menulis satu baris `audit_logs` (`fitur_dimatikan`/`fitur_dinyalakan`) berisi daftar
lama/baru, pelaku (akun login), peran, dan alasan; sama dengan rute lab.
