# Studio: editor data generik (`/api/studio/data`)

Gerbang: token `studio` + `super_admin`. Selalu lab pemilik token. Daftar tabel + kolom: `config/studio_data.php`.

| Rute | Fungsi |
|---|---|
| `GET /studio/data` | tabel yang boleh: `tabel`, `label`, `kolom`, `wajib` |
| `GET /studio/data/{tabel}?cari=&filter[kolom]=&per_halaman=` | daftar (`data`, `meta`) |
| `GET /studio/data/{tabel}/{id}` | satu baris |
| `POST /studio/data/{tabel}` | buat; `alasan` wajib |
| `PATCH /studio/data/{tabel}/{id}` | ubah kolom yang dikirim; `alasan` wajib |
| `DELETE /studio/data/{tabel}/{id}` | hapus-lunak; `alasan` wajib (body JSON) |

Kolom di luar daftar (`id`, `organization_id`, `deleted_at`, rahasia, dll) = 422 pada `kolom`. Kode ganda = 422 pada `kode`.
Tiap tulis: baris audit model + baris `*_studio` berisi alasan, dan `konfigurasi_versi` berubah (klien ambil ulang).
Catatan: `konfigurasi_versi` memakai `updated_at` beresolusi detik; dua perubahan dalam detik yang sama dengan jumlah baris sama bisa menghasilkan versi sama.
Tabel awal: `equipment_categories`, `rooms`, `calibration_methods`. Menambah tabel = satu entri config + `KonfigurasiVersi::TABEL_ORGANISASI`.
