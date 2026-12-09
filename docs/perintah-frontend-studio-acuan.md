# Perintah frontend: Studio menyunting sel Data Acuan

Berlaku 7 Des 2026; alur pengesahan ditambah 9 Des 2026. Untuk klien Sidik Studio. Kontrak ini menambah **tulis lapis 1**
(AGENTS.md §Olah data): membuat draf, mengubah SATU sel draf, lalu mengajukan, simulasi, menolak, dan mengaktifkan
(`POST /api/studio/data-acuan/versi/{versi}/{ajukan|simulasi|tolak|aktifkan}`, bagian 5). Rute lab (`/api/data-acuan/versi/*/ajukan` dst.)
TETAP `aplikasi:internal` dan menolak token Studio (403).

## Gerbang

Semua rute di bawah: header `Authorization: Bearer <token studio>`, `X-Klien: sidik-studio`,
`X-Versi-Klien`, akun Studio, **peran `super_admin`**. Peran lain (admin/teknisi/viewer) dan token lab
(`internal`) = 403 seragam (id ada atau tidak). Versi/paket lab lain = 404. Jatah: 120 tulis/menit/pengguna
(`studio-acuan-tulis`), 429 membawa `Retry-After`.

Galat memakai bentuk `{message, kode, ...}`; galat validasi Laravel `{message, errors:{field:[...]}}` (422).

## Membaca (rute yang SUDAH ada, `/api/data-acuan/*`, token Studio diterima)

JSON memakai `JSON_PRESERVE_ZERO_FRACTION`: `20.0` tetap `20.0`.

| Tujuan | Rute |
|---|---|
| Daftar paket | `GET /api/data-acuan/paket` |
| Paket + skema + ringkasan | `GET /api/data-acuan/paket/{kode}` |
| Versi berlaku pada tanggal | `GET /api/data-acuan/paket/{kode}/berlaku?tanggal=YYYY-MM-DD` |
| Garis waktu versi paket | `GET /api/data-acuan/paket/{kode}/versi` |
| Alur (versi + simulasi + log) | `GET /api/data-acuan/paket/{kode}/alur` |
| Satu versi + isi | `GET /api/data-acuan/versi/{versi}` |
| Banding dua versi | `GET /api/data-acuan/versi/{versi}/banding/{pembanding}` |
| Riwayat satu sel | `GET /api/data-acuan/versi/{versi}/sel/{lembar}/{kunci}/{kolom}/riwayat` |

`{kunci}` di path riwayat harus di-URL-encode (`m3%2Fh`).

`GET /api/data-acuan/paket/{kode}` → `data`:
`{kode, nama, skema_versi, diimpor, versi_aktif:{id,nomor,status,berlaku_mulai,berlaku_sampai,sha256}|null,
versi_terjadwal:[...], jumlah_draf, jumlah_diajukan, skema:{skema_versi, sumber_json, lembar:[{kode,label,jalur,jenis,kunci,
boleh_tambah_baris, kolom:[{kode,label,tipe,satuan,asal,perlu_konfirmasi}]}]}}`.
Skema inilah daftar sel yang sah: sel dialamatkan `(lembar.kode, kunci baris, kolom.kode)`.

`GET /api/data-acuan/versi/{versi}` → `data`:
`{id, paket, jenis, nomor, status, skema_versi, dasar_versi_id, berlaku_mulai, berlaku_sampai, isi_sha256 (null selama draf),
alasan, rujukan, catatan_keputusan, dibuat_oleh, diajukan_oleh, ..., lock_versi, created_at, updated_at, isi:{...}}`.
`isi` adalah objek JSON berkas acuan apa adanya (bentuk per paket); kolom `isi_sha256` BARU terisi saat diajukan.
Klien membaca nilai sel dari `isi` memakai `jalur` + `jenis` skema, atau lebih mudah dari
rute riwayat sel (`data.nilai`, `data.ada`).

`GET .../sel/{lembar}/{kunci}/{kolom}/riwayat` → `data`:
`{paket, versi:{id,nomor,status,...}, lembar, kunci, kolom:{...definisi}, ada, nilai,
riwayat:[{versi:{...}, ada, nilai}], suntingan:[{id, paket_acuan_versi_id, nomor_versi, nilai_lama, nilai_baru, sumber, alasan,
user:{id,nama}|null, created_at}]}`. `nilai_lama`/`nilai_baru` adalah TEKS (angka kanonik: `0.5`, `200`, `200.0`).

### Konvensi kunci baris (`kunci_baris`)

Sama persis dengan `SelAcuan`:
- lembar `objek` → `"0"` (di PUT boleh `null`; respons selalu `"0"`). Bila jalurnya memakai `*`, awalan induk + `:` (mis. `1:0`).
- lembar `baris` → kunci objek peta (`"1.0"`, `"m3/h"`), sebagai string.
- lembar `daftar` → nilai kolom `kunci` skema, atau POSISI (mulai `"0"`) bila `kunci` null; awalan induk `<posisi>:`.
Kolom kunci baris (`lembar.kunci`) tidak bisa disunting.

## Alur klien

1. `GET /api/data-acuan/paket/{kode}` (skema, versi aktif, `jumlah_draf`).
2. Tidak ada draf → `POST /api/studio/data-acuan/paket/{kode}/draf`. Ada draf → cari id-nya di
   `GET /api/data-acuan/paket/{kode}/versi` (status `draf`).
3. `GET /api/data-acuan/versi/{draf}` untuk isi; `GET /api/studio/data-acuan/versi/{draf}/hash` untuk `base_isi_sha256`.
4. Tiap sel yang diubah → `PUT .../sel` dengan `base_isi_sha256` terakhir; simpan `data.isi_sha256` dari jawaban untuk sel berikutnya.
5. 409 `draf_berubah` → muat ulang isi + hash, tampilkan, ulangi.

## Rute tulis

### 1. Buat draf — `POST /api/studio/data-acuan/paket/{kode}/draf`

Body `{ "alasan": "min 3, maks 500 karakter" }`. Draf `data` berisi salinan byte kanonik dari versi berlaku hari ini
(`dasar_versi_id` terisi). Paket yang tidak ada / milik lab lain → 404. Isi `isi_sha256` versi masih `null` (dikunci saat diajukan).

201:
```json
{"data":{"versi_id":42,"paket":"micrometer","nomor":2,"status":"draf","dasar_versi_id":17,
 "isi_sha256":"9f2c...64 hex"}}
```
409 `draf_sudah_ada` (satu draf per paket):
```json
{"message":"Paket ini sudah punya draf v2; ...","kode":"draf_sudah_ada","versi_id":42,"nomor":2}
```
422: `skema_tidak_ada`, `tidak_ada_versi_berlaku`, `skema_versi_beda`, atau validasi `alasan`.
409 `nomor_versi_bentrok`: permintaan bersamaan, ulangi.

### 2. Sunting satu sel — `PUT /api/studio/data-acuan/versi/{versi}/sel`

```json
{"lembar":"konstanta","kunci_baris":null,"kolom":"wringing_um","nilai":0.123,
 "alasan":"Rekalibrasi standar, sertifikat baru","base_isi_sha256":"<64 hex huruf kecil>",
 "konfirmasi_kolom":false}
```
- `kunci_baris` wajib ada (boleh `null` hanya untuk lembar `objek`). `nilai` wajib ada (boleh `null` untuk `desimal_kosong`/`teks_kosong`).
- `alasan` 3–500 karakter. `konfirmasi_kolom: true` wajib bila `kolom.perlu_konfirmasi` true di skema.
- Hanya versi `data` berstatus `draf`. Satu permintaan = satu sel = satu transaksi (isi + 1 baris `paket_acuan_suntingan`
  dengan `user_id` pemanggil, `sumber=ketik` + 1 baris log `sunting`).

Aturan nilai menurut `kolom.tipe`: `desimal`/`desimal_opsional`: angka JSON; `desimal_kosong`: angka atau `null`;
`bulat`: bilangan bulat; `teks`/`teks_kosong`: 1–255 karakter UTF-8 tanpa karakter kontrol; `tanggal`: `"YYYY-MM-DD"` sah;
`boolean`: `true/false`; `angka_atau_teks`: angka atau teks. `daftar_angka`/`daftar_teks` belum bisa disunting (422).
Angka tidak pernah dibulatkan: literal yang tidak muat persis di float64/int64 ditolak (`presisi_hilang`); NaN/INF/teks pada
kolom angka ditolak. Tipe int/float sel dipertahankan: mengirim `3` ke sel float tersimpan `3.0` (klien JS tidak bisa
membedakan `3` dari `3.0`).

Hash CAS: `base_isi_sha256` = sha256 hex dari byte isi kanonik tersimpan (sama dengan `isi_sha256` setelah diajukan). Untuk
draf, `isi_sha256` di tabel masih `null`, jadi hash dihitung server dari isi saat itu. Klien mendapat hash dari
`POST .../draf` (`data.isi_sha256`), jawaban PUT sebelumnya, atau `GET /api/studio/data-acuan/versi/{versi}/hash`.

200:
```json
{"data":{"versi_id":42,"isi_sha256":"ab12...","sel":{"lembar":"konstanta","kunci_baris":"0","kolom":"wringing_um",
 "nilai_lama":0.5,"nilai_baru":0.123}}}
```
Galat:

| Status | `kode` | Arti |
|---|---|---|
| 409 | `draf_berubah` (+ `hash_terbaru`) | isi berubah sejak dimuat; muat ulang |
| 409 | `bukan_draf` (+ `rincian.status`) | versi bukan draf |
| 409 | `isi_tidak_kanonik` | isi tersimpan tidak stabil; hubungi pengembang |
| 422 | `sel_di_luar_skema` | lembar/kolom tidak ada di skema, atau kunci_baris kosong untuk lembar non-objek |
| 422 | `sel_tidak_ada` | sel tidak ada di isi (tidak menambah baris/kolom) |
| 422 | `kolom_kunci_tidak_boleh` | kolom adalah kunci baris |
| 422 | `kunci_ambigu` | kunci menunjuk lebih dari satu baris |
| 422 | `sel_bukan_skalar` / `tipe_kolom_belum_didukung` | sel daftar/objek |
| 422 | `konfirmasi_kolom_wajib` | kolom perlu_konfirmasi |
| 422 | `nilai_tidak_valid`, `nilai_tidak_terbaca`, `presisi_hilang` | nilai salah tipe/tak terhingga/terbulat |
| 500 | `suntingan_tidak_terbukti` | tulis dibatalkan: hasil baca ulang menunjukkan sel lain ikut berubah (tidak ada yang tersimpan) |
| 422 | `nilai_sama` | nilai (dan tipe) sama dengan yang sekarang |
| 422 | `jenis_tidak_didukung`, `skema_tidak_ada`, `skema_versi_beda` | versi bukan data / skema berubah |
| 422 | validasi | `alasan`, `base_isi_sha256`, field wajib |

### 3. Buang draf — `DELETE /api/studio/data-acuan/versi/{versi}`

Body `{ "alasan": "3–500 karakter" }`. Memakai `AlurVersiAcuan::tolak` (draf → `dibuang`, baris dan suntingan tetap ada,
log `buang`). 200 `{"data":{"versi_id":42,"status":"dibuang"}}`. Bukan draf → 409 `bukan_draf` (versi diajukan/aktif tidak
bisa dibuang di sini). Sesudahnya paket boleh punya draf baru.

### 4. Hash isi — `GET /api/studio/data-acuan/versi/{versi}/hash`

200 `{"data":{"versi_id":42,"status":"draf","isi_sha256":"..."}}`.

### 5. Alur pengesahan (9 Des 2026)

Controller dan `AlurVersiAcuan` SAMA dengan rute lab (satu pintu); body, respons, kode galat, dan jejak `paket_acuan_log` identik
dengan kontrak `docs/kontrak-api.md` bagian Data Acuan. Gerbang: token `studio` + `role:super_admin`; peran lain 403, lab lain 404.

| Rute | Body | Sukses |
|---|---|---|
| `POST /versi/{versi}/ajukan` | `{alasan (10-2000), rujukan?[]}` | 200, status `diajukan`, isi dibekukan |
| `POST /versi/{versi}/simulasi` | kosong | 201, `data.status`, `ringkasan`, `wajib_diakui[]` |
| `POST /versi/{versi}/tolak` | `{alasan (10-2000)}` | 200 |
| `POST /versi/{versi}/aktifkan` | `{berlaku_mulai Y-m-d, password, pengakuan?{butir:alasan}, catatan?}` | 200, status `aktif` |

Aturan yang tetap berlaku: simulasi ditinjau dulu (`simulasi_belum_ada` / `simulasi_kedaluwarsa` / `simulasi_gagal`), semua butir
`wajib_diakui` butuh alasan >= 10 karakter (`pengakuan_wajib`), sandi konfirmasi (`konfirmasi_sandi_salah`), `berlaku_mulai` >= hari ini.
Jatah: ember `studio-acuan-alur` 20/menit (ajukan, tolak, aktifkan) dan `studio-acuan-simulasi` 6/menit, terpisah dari `studio-acuan-tulis`.

**Pemisahan wewenang (BR-08).** Token Studio itu SATU akun. Akun yang membuat draf, menyunting selnya, mengajukannya, atau mengimpor
master sumbernya TIDAK bisa mengaktifkannya: `422 pengesah_ikut_menyunting` (`PemisahanWewenang`), kode sama dengan jalur lab. Klien
harus menampilkan galat ini apa adanya; pengesahan butuh super admin LAIN (login Studio sebagai akun lain atau aplikasi lab).

## Yang TIDAK ada di sini (sengaja)

Menambah/menghapus baris atau kolom, dan suntingan beberapa sel sekaligus (tempel/impor), belum dibuka.
