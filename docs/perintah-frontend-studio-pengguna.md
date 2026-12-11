# Kontrak Studio P1 — pengguna, akun menunggu, pelanggan, kemampuan (CMC)

6 Des 2026. Untuk klien Sidik Studio. Dijaga `StudioPenggunaApiTest`,
`StudioPelangganApiTest`, `StudioKemampuanApiTest`.

## Prinsip

- Semua rute di bawah prefix `/api/studio/...`. Payload dan respons **sama persis dengan rute lab**
  (controller + request lab dipakai ulang); hanya path dan gerbangnya yang beda.
- Gerbang: token `studio` (login `X-Klien: sidik-studio`) + email == `STUDIO_AKUN` + peran
  **`super_admin`**. Peran lain yang memegang token Studio sah: `403` seragam (ID ada/tidak ada).
  Token lab pada rute `/studio/*`: `403` (`bukan_token_studio`). Tanpa token: `401`.
- Rute lab (`/api/users`, `/api/customers`, `/api/admin/pengajuan-akun`, ...) **tetap** `403 bukan_aplikasi_ini`
  untuk token Studio. Jangan dipanggil dari Studio.
- Data lab lain: `404` (bukan 403). Aksi tercatat di `audit_logs` dengan pelaku = akun login dan
  peran = `super_admin`.
- Jatah per menit per akun: baca 300; tulis pengguna/pelanggan 60; tulis kemampuan 20; buat akun admin 10;
  nonaktifkan/aktifkan 30; setujui/tolak akun menunggu 30; setujui/tolak pengajuan 30. Lewat jatah: `429`
  `{message}`.
- Galat validasi `422` `{message, errors:{kolom:[..]}}`; galat aturan bisnis `{message, kode}`.

## 1. Pengguna lab — `/api/studio/users`

| Metode | Path | Catatan |
|---|---|---|
| GET | `/studio/users` | Filter `role`, `status`, `search` **atau `q`** (alias `search`), `per_page`, `page`. Hanya akun internal (admin/teknisi/viewer) lab sendiri; super admin & pelanggan tidak muncul. |
| POST | `/studio/users` | Buat akun lab. Body: `role` (wajib: `admin` atau `teknisi`; `viewer`/`super_admin`/`pelanggan` `422`), `nama`, `email`, `employee_id`, `department?`, `password` (min 8). `201` + `data`. |
| PUT | `/studio/users/{id}` | Body (semua opsional): `nama`, `email`, `employee_id`, `department`, `role` (`admin`/`teknisi`), `status`. Menonaktifkan diri sendiri / admin aktif terakhir: `422` `tidak_boleh_nonaktifkan_diri_sendiri` / `admin_terakhir_aktif`. |
| POST | `/studio/users/{id}/nonaktifkan` | Body `alasan` (wajib, 3–500). Sesi akun dicabut. `422 sudah_nonaktif`. |
| POST | `/studio/users/{id}/aktifkan` | Body `alasan?`. `422 sudah_aktif`, `422 perlu_persetujuan` (akun pending: setujui dulu). |
| POST | `/studio/users/{id}/approve` | Body `role` (`admin`/`teknisi`). Untuk akun pending. |
| POST | `/studio/users/{id}/reject` | Tanpa body. Hanya akun `pending` (`422 bukan_pending`). |
| POST | `/studio/users/{id}/reset-password` | Body `password` (min 8). Semua sesi akun dicabut. |

Bentuk item (`UserResource`): `id, nama, email, employee_id, role, status, department, organization_id, ...`
(kunci nama pengguna = **`nama`**, bukan `name`). Daftar: `{data:[...], links, meta}` (paginasi Laravel).

## 2. Akun menunggu — `/api/studio/akun-menunggu`

Lihat juga `docs/perintah-frontend-akun-mandiri.md`.

| Metode | Path | Catatan |
|---|---|---|
| GET | `/studio/akun-menunggu` | Query `q` (nama/email), `jenis` (`pelanggan`/`lab`), `per_page` (1–100). Respons `{data:[{id,name,email,jenis,employee_id,departemen,created_at,role,status,lewat_google}], meta:{total,per_page,current_page,last_page}}`. |
| POST | `/studio/akun-menunggu/{id}/setujui` | Pelanggan: `customer_id` (perusahaan lab sendiri; ID lab lain `422`). Lab: `role` (`admin`/`teknisi`). Pilih perusahaan lewat `GET /studio/customers?search=`. |
| POST | `/studio/akun-menunggu/{id}/tolak` | Body `alasan?`. Status jadi `nonaktif`. |

Akun yang bukan `pending`, super admin, atau milik lab lain: `404`.

**Dua pintu, sengaja.** `/api/akun-menunggu` (rute lab, `aplikasi:internal,studio` + `role:admin`, sejak #339)
juga menerima token Studio; itu dibiarkan. `/api/studio/akun-menunggu` lebih sempit (hanya `super_admin`)
dan SATU-SATUNYA yang boleh dipakai klien Studio. Payload keduanya identik.

## 3. Pelanggan — `/api/studio/customers`

| Metode | Path | Catatan |
|---|---|---|
| GET | `/studio/customers` | `search` (nama, literal), `per_page`, `page`. |
| GET | `/studio/customers/{id}` | |
| POST | `/studio/customers` | `nama` (wajib, unik per lab), `alamat?`, `contact_person?`, `telepon?`, `email?`. `201`. |
| PUT | `/studio/customers/{id}` | Field sama, semua opsional. |
| DELETE | `/studio/customers/{id}` | Hapus-lunak. `422` bila masih punya alat. |
| POST | `/studio/customers/{id}/pulihkan` | Body `alasan?`. Pelanggan terhapus lab sendiri; yang tidak terhapus `422 tidak_terhapus`. |

### Pengajuan akun pelanggan (alur lama) — `/api/studio/admin/pengajuan-akun`

| Metode | Path | Catatan |
|---|---|---|
| GET | `/studio/admin/pengajuan-akun` | Sama dengan lab. |
| POST | `/studio/admin/pengajuan-akun/{id}/setujui` | `customer_id` **atau** `pelanggan_baru:{nama,alamat?,contact_person?,telepon?,email?}`. |
| POST | `/studio/admin/pengajuan-akun/{id}/tolak` | `alasan` (wajib, min sesuai lab, maks 500). |

Catatan: seperti di lab, validasi body berjalan sebelum pemeriksaan lab, jadi body kosong ke pengajuan
lab lain menjawab `422` (bukan 404). Dengan body sah: `404`.

## 4. Kemampuan kalibrasi (CMC) — `/api/studio/kemampuan` (BARU)

Data lapis 1 (parameter). Struktur perhitungan dan sertifikat yang sudah terbit **tidak berubah**:
angka tersimpan di `uncertainty_calculations` tidak dihitung ulang; perubahan hanya dibaca perhitungan baru.

| Metode | Path | Catatan |
|---|---|---|
| GET | `/studio/kemampuan` | `kategori` (kode), `q` (nama alat), `per_page`. `{data:[...], meta}`. |
| GET | `/studio/kemampuan/{id}` | `{data}`. |
| POST | `/studio/kemampuan` | Tambah baris. Lihat "POST" di bawah. |
| PUT | `/studio/kemampuan/{id}` | Lihat bawah. |
| DELETE | `/studio/kemampuan/{id}` | Hapus-lunak. Body `alasan` (wajib), `konfirmasi_lampiran?`. |

Item: `id, kategori_kode, kategori_nama, nama_alat, parameter, range_min, range_max, range_note, satuan,
ketidakpastian_terbaik, satuan_ketidakpastian, faktor_cakupan, metode, keterangan, sumber, tanpa_cmc,
dari_akreditasi`. `nama_alat`, kategori, `sumber`, dan organisasi **tidak bisa diubah**.

### POST

Body: `kategori_kode` (wajib, kode kategori milik lab akun), `nama_alat` (wajib; spasi dirapikan, tidak boleh
kembar dalam kategori yang sama tanpa peduli huruf besar-kecil, aturan yang SAMA dengan
`POST /categories/{kode}/kemampuan`), `alasan` (wajib, 3-500 karakter), dan opsional `parameter, satuan,
keterangan, range_min, range_max, range_note, ketidakpastian_terbaik (> 0), satuan_ketidakpastian (wajib bila
ketidakpastian diisi), faktor_cakupan (1-10, bawaan 2), metode`. `sumber` dan organisasi tidak dibaca dari
body: `sumber` selalu `admin`, organisasi dari akun. Throttle sama dengan PUT/DELETE (20/menit).

Respons `201 {message:"Kemampuan ditambahkan.", data:{...item...}}` (bentuk item sama dengan GET).
`422` untuk validasi (termasuk nama kembar dan `kategori_kode` tak dikenal), `422 {kode:"kategori_nonaktif"}`,
`403` bukan super_admin / bukan token Studio. Audit: satu baris `dibikin` (pelaku, alasan, nilai baru).
Baris tanpa `ketidakpastian_terbaik` lahir `tanpa_cmc: true`.

### PUT

Body (semua opsional kecuali `alasan`; yang tidak dikirim tidak berubah):

| Kolom | Aturan |
|---|---|
| `alasan` | wajib, 3–500 karakter; masuk jejak audit |
| `ketidakpastian_terbaik` | angka **> 0** (null/0/negatif ditolak; baris lama bernilai 0 = "tak ada klaim CMC" boleh dikirim ulang apa adanya, tidak dihitung perubahan) |
| `faktor_cakupan` | 1–10; **harus 2** untuk baris `dari_akreditasi` (k lampiran LK-285-IDN = 2) |
| `satuan_ketidakpastian` | teks, wajib bila dikirim, maks 50 |
| `satuan` | teks/null, maks 50 |
| `range_min`, `range_max` | angka/null; `range_min` hanya bila `range_max` ada; **min < max** |
| `range_note`, `keterangan` | teks/null, maks 255 |
| `metode` | teks/null, maks 2000 |
| `konfirmasi_lampiran` | boolean |

- Baris `dari_akreditasi: true` (salinan lampiran KAN): mengubah kolom angka/satuan
  (`range_*`, `satuan`, `ketidakpastian_terbaik`, `satuan_ketidakpastian`, `faktor_cakupan`) wajib
  `konfirmasi_lampiran: true`, kalau tidak `422 {kode:"konfirmasi_lampiran_wajib"}`. UI sebaiknya
  menampilkan peringatan dulu (padanan sakelar "Buka kunci angka CMC" di panel).
- Tidak ada yang berubah: `200 {message:"Tidak ada perubahan."}`, tanpa audit.
- Respons sukses memuat `dampak: {sesi_belum_disetujui, per_status:{draft|menunggu_approval|menunggu_pengesahan|perlu_revisi: n}}`:
  hitungan sesi lab ini yang belum disetujui pada alat bernama kemampuan sama, yang akan membaca CMC baru
  saat dihitung/disetujui. Tampilkan ke pengguna.
- Sukses: `200 {message, data}`. Audit: satu baris `audit_logs` (`entity_type=calibration_capabilities`,
  `action=diubah`, `old_data`/`new_data` hanya kolom yang berubah, `new_data.peran_pelaku=super_admin`,
  `new_data.alasan`, `changed_by`=pelaku).

### Apa yang TIDAK dan YANG terpengaruh oleh perubahan CMC

- **Sertifikat terbit mempertahankan angka tersimpan** (`uncertainty_calculations` tidak ditulis oleh PUT/DELETE,
  dan dibaca apa adanya saat sertifikat dibuka).
- **Sesi belum disetujui dan `kalibrasi:hitung-ulang` memakai CMC baru.** Hitung-ulang pada sesi yang
  SUDAH punya sertifikat MENIMPA `uncertainty_calculations`-nya dengan CMC yang berlaku sekarang (terbukti di
  `StudioKemampuanDampakTest`: U95 naik ke lantai baru). Perintah itu memang jalur koreksi angka salah;
  sekarang ia mencetak `PERINGATAN: sesi ini sudah punya sertifikat ...`. PDF/snapshot sertifikat tidak
  ikut berubah sampai `sertifikat:bangun-ulang` (keputusan mutu terpisah). Jangan menjalankan hitung-ulang
  pada sesi terbit sesudah mengubah CMC kecuali memang itu maksudnya.
- **Tidak semua profil membaca CMC dari tabel ini.** Setiap baris membawa `sumber_cmc` (GET daftar/detail, POST, PUT):
  `kemampuan` (dibaca dari tabel ini), `acuan` (lantai dari Data Acuan: sunting di sini TIDAK mengubah hitungan; mis.
  Timbangan, Micrometer, Jangka Sorong, Dial Indicator, Flowmeter, Sieve, Autoklaf, Piston Pipette/Dispensette/Buret
  Digital) atau `tidak_ada` (Height Gauge, Anak Timbangan: di luar lampiran, tanpa lantai CMC). Untuk `acuan` ada juga
  `paket_acuan` (kode paket di Data Acuan). POST/PUT tetap tersimpan, tetapi untuk `acuan`/`tidak_ada` responsnya memuat
  `peringatan` (teks pendek) yang wajib ditampilkan; untuk `kemampuan` nilainya `null`. Sumber diklasifikasi di
  `App\Services\Calibration\SumberCmc::PETA` dan dijaga `SumberCmcProfilTest`. `dampak` menghitung sesi per nama alat
  tanpa membedakan itu, jadi anggap sebagai batas atas.

### DELETE

- `409 {kode:"kemampuan_dipakai_riwayat", message, jumlah_sesi, jumlah_sertifikat}` bila ada alat lab ini
  bernama kemampuan sama (`equipments.nama_alat_kemampuan = nama_alat`) yang sudah punya sesi kalibrasi
  (termasuk draf terarsip). Alasan: menghapus mencabut lantai CMC dari perhitungan berikutnya tanpa error.
  Ubah angkanya (dengan alasan) sebagai gantinya.
- Baris `dari_akreditasi` wajib `konfirmasi_lampiran: true` (`422 konfirmasi_lampiran_wajib`).
- Sukses: `200 {message}`. Audit `action=dihapus` dengan `old_data` = isi baris, `new_data.alasan`,
  `peran_pelaku`.

## 5. Standar acuan — `/api/studio/standards`

Pembungkus `StandardController` lab (validasi, penyaring organisasi, 404 lintas lab sama persis). Gerbang `studio` + `role:super_admin`.

| Aksi | Rute | Catatan |
|---|---|---|
| Daftar | `GET /studio/standards` | Semua standar lab, urut nama. Tanpa halaman (`meta` tidak ada). `?berlaku_saja=1` menyaring yang kedaluwarsa. |
| Satu | `GET /studio/standards/{id}` | |
| Tambah | `POST /studio/standards` | `nama` wajib. `serial_number` unik per lab. `faktor_cakupan` 1 sampai 5. |
| Ubah | `PUT /studio/standards/{id}` | Parsial. Sesi lama TIDAK dihitung ulang; sertifikat terbit tidak berubah. |
| Hapus | `DELETE /studio/standards/{id}` | Hapus-lunak. Sesi lama tetap menunjuk standar ini. |
| Pulihkan | `POST /studio/standards/{id}/pulihkan` | `{id}` bukan model binding (baris terhapus). |

## Yang BELUM ada

Pulihkan kemampuan terhapus, hapus pengguna (lab hanya nonaktifkan),
anggota/undangan pelanggan, kode akses alat.
