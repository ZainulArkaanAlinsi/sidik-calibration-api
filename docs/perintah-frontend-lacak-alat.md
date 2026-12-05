# Perintah frontend: Lacak satu alat dengan kode unik

> **Keputusan pemilik 5 Des 2026 — lacak TANPA login DICABUT.** `POST /api/pelanggan/v1/lacak`
> dan `GET /api/pelanggan/v1/lacak/sertifikat/{s}/unduh` sekarang `404`. Penggantinya
> `GET /api/pelanggan/v1/lacak?q=` (perlu login pelanggan, hanya alat perusahaannya sendiri),
> kontraknya di `docs/perintah-frontend-akun-mandiri.md` §Lacak. Sisi LAB (§1–§2: membuat,
> melihat, dan mencabut kode akses) TETAP berlaku — kode akses kini salah satu kunci
> pencarian `q`. Bagian publik di bawah §2 adalah sejarah 4 Des. Test: `LacakAlatTest`.

Keputusan pemilik 4 Des 2026: pelanggan bisa melihat status dan sertifikat SATU ALAT tanpa login dan
tanpa berulang kali meminta ke admin. Admin memberi kode unik untuk alat itu; kode berlaku per alat
(bukan semua alat perusahaan) dan bisa dipakai berulang kali sampai dicabut atau diganti.

Server: `KodeAksesAlatController` (lab), `Pelanggan\LacakAlatController` (publik),
`Services\Pelanggan\PenerbitKodeAkses`, tabel `kode_akses_alat`. Dijaga
`tests/Feature/Pelanggan/LacakAlatTest.php`.

## 1. Kode

- 10 simbol dari `ABCDEFGHJKMNPQRSTUVWXYZ23456789` (tanpa `0 O 1 I L`), ditampilkan `XXXXX-XXXXX`.
- Server menormalisasi masukan: huruf besar, spasi dan tanda minus dibuang. Aplikasi boleh
  menampilkan field apa adanya; tidak perlu memformat sebelum mengirim.
- Kode polos hanya dipulangkan SEKALI (respons `POST` pembuatan). Server hanya menyimpan HMAC-SHA256
  (kunci `APP_KEY`) dan 4 simbol terakhir (`akhiran`). Memutar `APP_KEY` membatalkan semua kode. Kode yang hilang tidak bisa ditampilkan ulang: buat kode baru.
- Satu kode aktif per alat. Membuat kode baru langsung mencabut kode lama.

## 2. Sisi lab (aplikasi internal, token ability `internal`)

Peran: `admin`, `super_admin`. Peran lain `403`. Alat milik lab lain `404`.

### `POST /api/alat-pelanggan/{alat}/kode-akses`

`201`:

```json
{ "data": { "kode": "ABCDE-23456", "akhiran": "3456", "dibuat_pada": "2026-12-04T10:00:00+07:00" } }
```

`422 {kode: "alat_tanpa_pelanggan", message}` bila alat belum ditautkan ke perusahaan pelanggan.
Tampilkan kode sekali dengan tombol salin; jangan simpan di perangkat.

### `GET /api/alat-pelanggan/{alat}/kode-akses`

```json
{ "data": { "aktif": true, "akhiran": "3456", "dibuat_pada": "2026-12-04T10:00:00+07:00" } }
```

atau `{ "data": null }` bila tidak ada kode aktif.

### `DELETE /api/alat-pelanggan/{alat}/kode-akses`

`204`, juga bila memang tidak ada kode aktif (idempoten).

Throttle `kode-akses-alat`: 20/menit per akun untuk `POST`/`DELETE`.

Panel Filament (halaman ubah Alat): aksi **Buat kode akses** (kode tampil sekali di notifikasi) dan
**Cabut kode akses**. Super admin di panel tetap baca saja (`HakTulisPanel`).

## 3. Publik (aplikasi pelanggan, TANPA token)

Di dalam gerbang `fitur.pelanggan` (`503 belum_tersedia` bila modul mati), di luar `auth:sanctum`.

### `POST /api/pelanggan/v1/lacak`

Body salah satu:

```json
{ "kode": "ABCDE-23456" }
{ "nomor_seri": "SN-123", "nomor_order": "ORD/2026/12/0042" }
```

- `nomor_seri` saja (tanpa `nomor_order`) → `422`, error di field `nomor_order`. Nomor seri tercetak
  di badan alat dan bisa dilihat siapa pun; nomor order hanya dipegang pelanggan.
- `nomor_order` diterima dalam dua bentuk: nomor paket/order lab (`orders.nomor`) atau Order Number
  yang tercetak di sertifikat. Pencocokan persis (spasi di ujung dibuang). Hanya order (tanggal masuk)
  atau sesi (tanggal kalibrasi) dalam 12 bulan terakhir yang dihitung; yang lebih tua → `404`, minta
  kode akses ke lab.
- Pengaman per nomor seri: maksimal 10 percobaan seri+order GAGAL per nomor seri per hari (dari IP mana
  pun; nomor seri dinormalisasi huruf besar tanpa spasi/minus). Sesudah itu seri tersebut dijawab
  `429 terlalu_sering` sampai berganti hari, termasuk untuk pasangan yang benar. Jalur `kode` tidak kena.
- Bila `kode` diisi, `nomor_seri`/`nomor_order` diabaikan.

`200`:

```json
{
  "data": {
    "alat": { "nama": "…", "merek": "…", "tipe": "…", "nomor_seri": "…" },
    "perusahaan": { "nama": "PT …" },
    "order_terakhir": {
      "nomor_order": "ORD/2026/12/0042",
      "tahap": "menunggu_pemeriksaan",
      "tahap_label": "Hasil sedang diperiksa",
      "diperbarui_pada": "2026-12-04T10:00:00+07:00"
    },
    "sertifikat": [
      {
        "nomor": "CAL/2026/11/0001",
        "tanggal_kalibrasi": "2026-11-20",
        "berlaku_sampai": "2027-11-20",
        "status": "berlaku",
        "url_unduh": "https://…/api/pelanggan/v1/lacak/sertifikat/12/unduh?alat=34&expires=…&signature=…"
      }
    ]
  }
}
```

- `order_terakhir`: order terbaru (bukan yang dibatalkan) milik perusahaan pemilik alat yang memuat
  alat ini, termasuk yang sudah selesai; `null` bila tidak ada. `tahap` memakai kode tahap pelanggan
  yang sama dengan `/paket` (`menunggu_pengesahan` dilipat ke `menunggu_pemeriksaan`); label
  `tahap_label` dari server, jangan disalin di aplikasi.
- `sertifikat`: hanya yang sudah TERBIT untuk alat ini, terbaru dulu. `status` = `berlaku` atau
  `digantikan` (sudah ada revisi). `tanggal_kalibrasi`/`berlaku_sampai` bisa `null`.
- `url_unduh`: tautan bertanda tangan, berlaku **15 menit**; `null` bila sertifikat belum punya PDF.
  Tautan kedaluwarsa → lacak ulang untuk mendapat tautan baru. Jangan simpan tautannya.
- Tidak pernah memuat email, telepon, alamat, atau ID internal pengguna/perusahaan.

`404` seragam untuk SEMUA kegagalan (kode salah, kode dicabut, kode lama yang sudah diganti, pasangan
seri+order tidak cocok, alat dihapus):

```json
{ "kode": "tidak_ditemukan", "message": "Data alat tidak ditemukan. Periksa kembali kode atau nomor seri dan nomor order Anda." }
```

Aplikasi tidak boleh mencoba menebak penyebabnya.

`429 {kode: "terlalu_sering"}`: 10 percobaan/menit dan 100/hari per IP. Tampilkan hitung mundur,
jangan retry otomatis.

### `GET /api/pelanggan/v1/lacak/sertifikat/{sertifikat}/unduh?...`

Hanya lewat `url_unduh` di atas (buka apa adanya). `200` PDF. Tanda tangan salah, dibuang, atau
kedaluwarsa → `404 tidak_ditemukan` (bukan 403). Sertifikat yang dibatalkan sesudah tautan dibuat →
`410`. Throttle 30/menit per IP.

## 4. Jejak audit

- Pembuatan dan pencabutan kode: `audit_logs` entitas `equipments`, aksi `kode_akses_dibuat` /
  `kode_akses_dicabut`, `changed_by` = akun lab, `new_data.akhiran` (tanpa kode polos/hash).
- Lacak berhasil: aksi `lacak_publik` (`new_data.cara` = `kode`/`seri_order`, `ip_hash`).
- Lacak dengan kode yang sudah dicabut: aksi `lacak_publik_gagal` pada alat itu.
- Kegagalan lain (alat tidak diketahui): log server `lacak_publik_gagal` (cara, 4 simbol akhir, hash
  IP). Kode polos tidak pernah dicatat.
- Unduh lewat tautan lacak: aksi `diunduh_pelanggan` pada sertifikat, `changed_by` null,
  `new_data.jalur` = `lacak_alat`.
