# Studio Formulir — kontrak untuk klien Studio (11 Des 2026)

Revisi lembar kerja asli (peta + draf) dikelola dari Studio tanpa update aplikasi HP. Semua rute
`/api/studio/formulir/*`: token `studio` + `role:super_admin`, lab sendiri saja (lab lain 404).

## Model
- Satu formulir = satu paket `paket_acuan` berkode `formulir.{dasar}` (`dasar` = nama berkas peta tanpa
  `.peta.json`, mis. `ph_meter-0509`). Versinya `paket_acuan_versi` `jenis = bentuk`; `isi` = `{"peta":…,"draf":…}`.
- Berkas `database/ocr-templates/asli/` = cadangan. `php artisan formulir:impor-awal` (juga saat boot,
  `FORMULIR_SEMAI_ON_BOOT=false` untuk mematikan) menyemai v1 aktif; idempoten, tidak menimpa suntingan Studio.
  Paket yang masih persis v1 semai dan berkasnya berubah → versi baru aktif otomatis (v1 pensiun).
- Dibaca server: versi aktif/terjadwal-yang-sudah-berlaku di DB; tanpa itu berkas repo. Semua revisi
  (`kode_dokumen`) tetap terpilih lewat `FormulirAsli::pilihPeta`.
- Stempel: jawaban `GET /worksheet-templates/{kode}?kertas=asli` membawa `formulir_versi_id` + `formulir_sha256`
  (null = dari berkas). `?formulir_versi_id=` membaca versi itu persis. `POST /worksheet-scans` (dan
  `/ocr/sel`) menerima `formulir_versi_id` opsional; `worksheet_scans.formulir_versi_id/formulir_sha256` mencatatnya.

## Rute
| Metode | Jalur | Isi |
|---|---|---|
| GET | `/formulir` | daftar: `dasar, template_id, kode_dokumen, revisi, terverifikasi, ada_berkas, sumber_dibaca (db/berkas), versi_berlaku, jumlah_draf, jumlah_diajukan` |
| GET | `/formulir/{dasar}` | detail + daftar versi (tanpa isi) |
| POST | `/formulir/{dasar}/draf` `{alasan}` | draf dari versi berlaku (menyemai bila perlu); 409 `draf_sudah_ada` |
| POST | `/formulir/revisi-baru` `{dari, kode_dokumen, alasan}` | formulir baru (kode_dokumen baru) = draf v1 salinan `dari`; 409 `kode_dokumen_sudah_ada` |
| GET | `/formulir/versi/{v}` | versi + `isi` + `isi_sha256_sekarang` + `galat_validasi` + status simulasi |
| PUT | `/formulir/versi/{v}/jalur` `{jalur, aksi: ubah/tambah/hapus, nilai, alasan, base_isi_sha256}` | jalur `peta/sel/3/x`; `tambah` menambah elemen ke daftar di jalur |
| PUT | `/formulir/versi/{v}/isi` `{isi, alasan, base_isi_sha256}` | ganti seluruh isi |
| POST | `/formulir/versi/{v}/validasi` `{isi?}` | `{sah, galat[]}` tanpa menyimpan |
| POST | `/formulir/versi/{v}/ajukan` `{alasan}` | draf → diajukan (isi dikunci) |
| POST | `/formulir/versi/{v}/simulasi` | dampak: sel ditambah/dihapus/bergeser, siap_pindai lama→baru, pindai & sesi terkait |
| POST | `/formulir/versi/{v}/aktifkan` `{berlaku_mulai, simulasi_id, alasan, pengakuan{}}` | aktif (hari ini) / terjadwal (nanti); butuh simulasi terbaru |
| POST | `/formulir/versi/{v}/tolak` `{alasan}` | draf → dibuang, diajukan → ditolak |
| POST | `/formulir/versi/{v}/tarik` `{alasan}` | aktif/terjadwal → ditarik (versi tidak dihapus) |
| GET | `/formulir/versi/{v}/riwayat` | `paket_acuan_log` + `paket_acuan_suntingan` |

Galat: `{message, kode, rincian}`; `isi_tidak_sah` membawa `rincian.galat[]` (jalur + pesan Indonesia).
`pengakuan` wajib (alasan >= 10 karakter) untuk butir `sel_dihapus` dan `jadi_tidak_siap_pindai`.

## Yang TIDAK berubah
Tidak ada perhitungan yang disentuh. Pindai/sesi berstempel tetap dibaca versi stempelnya; versi baru
berlaku untuk pembacaan baru. Templat cetak bermarker (`*-v1.json`) belum di jalur ini.
