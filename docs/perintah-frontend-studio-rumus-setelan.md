# Studio: rumus, setelan Gemini, versi aplikasi, teks notifikasi (11 Des 2026)

Semua rute di grup Studio (`studio` + `role:super_admin`), semua tulis wajib `alasan` (3-500) dan menulis `audit_logs`
(`rumus_diubah` / `setelan_diubah`) dengan nilai sebelum/sesudah.

## Rumus (`FormulaController` lab dipakai ulang; tidak ada kode hitung berubah)
- `GET /studio/rumus`, `GET /studio/rumus/{formula}/versi`
- `POST /studio/rumus/{formula}/versi` -> selalu DRAF (`langsung_aktif` diabaikan). Sumber `database` tetap ditolak.
- `POST /studio/rumus/versi/{v}/simulasi` -> uji-kering: bentrok rentang, versi yang akan ditutup. Tidak menulis.
- `POST /studio/rumus/versi/{v}/setujui` -> aktifkan draf + tutup rentang versi berlaku (satu transaksi).
- `PATCH /studio/rumus/versi/{v}` (`status: arsip` / `catatan`); `status: aktif` ditolak (pakai setujui).
- `POST /studio/rumus/versi/{v}/pulihkan` (`berlaku_dari`) -> salin versi lama jadi draf baru (rollback). Versi lama tidak disunting.

## Setelan (`GET /studio/setelan`)
- `PUT /studio/setelan/gemini`: `kuota_bulanan`, `kuota_harian`, `baca_ganda`, `pindai_semantik`, `pindai_baca_ulang`; `null` = hapus override (env berlaku).
  **Batas keras 270 panggilan/bulan** di `App\Support\SetelanStudio::GEMINI_BULANAN_MAKS` (dijepit juga pada nilai env). Kuota harian > 0 wajib berpasangan dengan bulanan > 0.
- `PUT /studio/setelan/versi`: `aplikasi` (`lab`|`studio`), `versi_minimum`, `wajib_update`. `GET /app/versi-terbaru` menambah `versi_minimum` dan menyetel `wajib: true`; tanpa setelan = respons lama.
- `PUT /studio/setelan/notifikasi`: `kategori`, `judul`, `isi` (`{variabel}` boleh; kosong = teks bawaan kode). Per lab (`organizations.settings.teks_notifikasi`).

Penyimpanan tanpa tabel baru: `organizations.settings.setelan_studio` pada organisasi pertama (berlaku seluruh server).
