# Cadangan database harian (`db:cadangkan`) dan pemulihan (`db:pulihkan`)

Produksi sudah jalan di TiDB Cloud Starter (diperiksa 14 Des 2026: `DB_HOST` Render berakhiran
`tidbcloud.com`, database `sidik_kalibrasi`, token dan audit terisi hari itu). Aiven Free MySQL yang dipakai
sebelumnya dimatikan dan datanya dihapus 21 Des 2026; tidak ada data produksi yang bergantung padanya lagi.
Cadangan ini satu-satunya salinan di luar TiDB.

## Apa yang terjadi

- Terjadwal 02:00 WIB (`routes/console.php`). Container gratis tidur, jadi tiap 30 menit ada
  tangkapan basi: bila cadangan sukses terakhir > 26 jam, dijalankan. Gagal → menunggu 3 jam.
- Tabel tanpa PK dibaca satu query tanpa halaman (tanpa buffer di MySQL) agar tak ada baris ganda/hilang.
- Dump logis murni PHP (image tidak punya `mysqldump`): `DROP/CREATE TABLE` dari `SHOW CREATE TABLE`
  + `INSERT` per potongan, semua tabel termasuk `migrations`, nilai biner sebagai heks, satu
  transaksi konsisten. Streaming ke gzip di tmp, memori rendah.
- Dienkripsi per potongan 1 MiB (AES lewat Encrypter Laravel) dengan `CADANGAN_KUNCI`, bila kosong
  `APP_KEY`. **Kehilangan kunci = cadangan tidak bisa dibuka**: simpan salinan APP_KEY/CADANGAN_KUNCI
  di manajer sandi pemilik (di luar Render). Bucket R2 privat; enkripsi adalah lapis kedua.
- Diunggah ke disk `arsip` (R2, butuh `ARSIP_DRIVER=s3`): `cadangan/db/YYYY/MM/sidik-YYYYMMDD-HHMMSS.sql.gz.enc`
  + `.sha256`. Di `ARSIP_DRIVER=local` cadangan ikut hilang tiap deploy: `/api/health` `deploy.arsip.awet`
  harus `true`.
- Retensi: terbaru tiap hari untuk 30 hari terakhir yang punya cadangan + terbaru tiap bulan untuk 12
  bulan. Hanya berkas bernama pola di atas di bawah `cadangan/db/` yang pernah dihapus.
- Isi tabel `cache` dan `cache_locks` tidak dibawa (strukturnya ya). Trigger dan view tidak dibawa;
  setelah memulihkan ke MySQL jalankan `php artisan acuan:pasang-trigger` (TiDB tidak mendukung trigger,
  penjaga model tetap jalan).
- `db:cadangkan` GAGAL bila disk bukan awet (`ARSIP_DRIVER=local`); `--izinkan-lokal` hanya untuk uji/lokal. `/api/health` memuat `cadangan: {terakhir, ukuran, umur_jam, awet, ok}`. `ok` = awet dan sukses terakhir <= 30 jam.
  Tidak memengaruhi `status`. Pasang alarm luar pada `"ok":false` di blok itu.

## Menjalankan manual

```bash
php artisan db:cadangkan                  # dump + unggah + retensi
php artisan db:cadangkan --jika-basi      # seperti scheduler
# dari laptop, langsung ke berkas lokal (tanpa unggah/status), mis. dari koneksi `produksi`:
php artisan db:cadangkan --koneksi=produksi --berkas=C:\cadangan\sidik.sql.gz.enc
```

Render Free tanpa Shell: jalankan dari laptop dengan `DB_PRODUKSI_*` (lihat `config/database.php`), atau
tunggu scheduler.

## Mengunduh dari R2

Dashboard Cloudflare → R2 → bucket → `cadangan/db/...`, atau dengan kunci `AWS_*` yang sama:

```bash
aws s3 cp s3://$AWS_BUCKET/cadangan/db/2026/12/sidik-20261210-020000.sql.gz.enc . --endpoint-url $AWS_ENDPOINT
aws s3 cp s3://$AWS_BUCKET/cadangan/db/2026/12/sidik-20261210-020000.sql.gz.enc.sha256 . --endpoint-url $AWS_ENDPOINT
sha256sum -c sidik-20261210-020000.sql.gz.enc.sha256
```

`db:pulihkan` memeriksa sidecar `.sha256` di sebelah berkas (atau di bucket) sendiri.

## Memulihkan (juga untuk migrasi ke TiDB)

Tujuan harus disebut eksplisit. Koneksi default (produksi), atau koneksi lain yang menunjuk host+database
yang sama, **ditolak tanpa `--paksa`**. Tujuan yang sudah berisi tabel ditolak tanpa `--timpa` (dump memuat
`DROP TABLE`). Butuh `CADANGAN_KUNCI`/`APP_KEY` yang sama dengan saat dibuat.

```bash
# env tujuan (nilai di manajer sandi, bukan di repo):
#   DB_TIDB_HOST DB_TIDB_PORT=4000 DB_TIDB_DATABASE DB_TIDB_USERNAME DB_TIDB_PASSWORD DB_TIDB_SSL_CA
php artisan db:pulihkan sidik-20261210-020000.sql.gz.enc --koneksi=tidb
# langsung dari bucket:
php artisan db:pulihkan cadangan/db/2026/12/sidik-20261210-020000.sql.gz.enc --dari-arsip --koneksi=tidb
# tanpa koneksi bernama:
php artisan db:pulihkan berkas.sql.gz.enc --host=H --port=4000 --basis-data=D --pengguna=U --sandi-env=NAMA_ENV --ssl-ca=CA.pem
```

Selesai dengan tabel perbandingan jumlah baris per tabel (dump vs tujuan); ada yang beda → exit 1.

Urutan migrasi Aiven → TiDB: (1) `db:cadangkan` terakhir (atau `--koneksi=produksi --berkas=`), (2) `db:pulihkan
--koneksi=tidb`, (3) periksa tabel perbandingan, (4) ganti `DB_*` di Render (izin pemilik) lalu deploy,
(5) `acuan:pasang-trigger` bila tujuannya MySQL. Uji pemulihan ke MySQL/TiDB kosong minimal sekali sebelum
21 Des; cadangan yang belum pernah dipulihkan belum terbukti.

Sesudah `db:pulihkan`, hapus kunci cache `boot.tugas_sekali.kunci` (atau tunggu hari UTC berikutnya / deploy baru) supaya tugas sekali-jalan boot (kemampuan, formulir, direktori) jalan lagi.

## Variabel

`CADANGAN_KUNCI` (opsional, format `base64:...`), `CADANGAN_DISK` (bawaan `arsip`), `DB_TIDB_*` (hanya untuk
pemulihan). Tidak ada di `render.yaml`/`.env.example` (belum ada izin menyentuh berkas itu di tugas ini).
