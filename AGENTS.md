# Panduan repo — aturan kerja `sidik-calibration-api`

Pegangan siapa pun yang ngoding di repo ini. Dulu isinya ada di berkas lain dan
`AGENTS.md` cuma symlink ke situ; sekarang dibalik — yang ini berkas aslinya,
dan cuma ada satu. Satu sumber, jangan dikembar.

Backend REST API kalibrasi alat ukur & sertifikat digital PT Sidik (Laravel 13 +
Filament 5). Klien utamanya repo terpisah `sidik-calibration-mobile` — tidak ada
frontend web sendiri di luar panel admin Filament.

## Perintah

```bash
composer setup                      # install + .env + key + migrate + npm build
composer dev                        # serve + queue:listen + pail + vite, sekaligus
php artisan serve --host=0.0.0.0    # kalau mobile dites dari HP fisik lewat LAN
```

### Test

```bash
php artisan test                                  # SQLite in-memory (phpunit.xml) — dipakai sehari-hari
php artisan test --filter=NamaTest                # satu kelas test
php artisan test --filter='NamaTest::nama_metode' # satu metode
php artisan test tests/Feature/AutoclaveApiTest.php
php artisan test -c phpunit.mysql.xml             # suite yang sama di MySQL
```

**Dua suite itu bukan pilihan — dua-duanya wajib hijau sebelum modul disebut
selesai.** Produksi jalan di MySQL; SQLite membaca `decimal(20,8)` sebagai float
sementara MySQL memberi string, `AUTO_INCREMENT`-nya beda, dan strict mode-nya
beda. Empat bug pernah bersembunyi di celah itu. Alasan lengkapnya ditulis di
kepala `phpunit.mysql.xml`.

Sekali seumur mesin, buat database khusus test (BUKAN database kerja —
`RefreshDatabase` menghapus isinya) beserta user yang haknya SEMPIT:

```sql
CREATE DATABASE asmo_db_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sidik_test'@'127.0.0.1' IDENTIFIED BY '<sandi lokalmu>';
GRANT ALL PRIVILEGES ON asmo_db_test.* TO 'sidik_test'@'127.0.0.1';
```

**Haknya dikunci ke satu database, dan itu bukan kerapian.** Mesin kerja pemilik
proyek juga memegang `sidik_db` dan lima database proyek lain; `RefreshDatabase`
MENGHAPUS ISI database yang ditunjuknya, jadi user yang berhak lebih luas dari
satu database test cuma berjarak satu salah ketik `DB_DATABASE` dari kehilangan
data kerja.

Sandinya TIDAK masuk repo. Pembungkusnya `jalankan-test-mysql.ps1` (sudah
di-gitignore) yang menyetel `DB_USERNAME`/`DB_PASSWORD` lalu memanggil
`php artisan test -c phpunit.mysql.xml`. Tanpa pembungkus itu, user yang kepakai
ikut `.env` dan koneksinya ditolak localhost — gagal berisik di mesin sendiri,
bukan diam-diam menyentuh produksi.

Dicek 24 Sep 2026 di mesin kerja: MySQL 8.0.44, service `MySQL80`, port 3306.
Suite MySQL penuh **3 jam 3 menit** (SQLite 56 menit).

### Format & bantu ketik

```bash
vendor/bin/pint app/Services/Foo.php   # HANYA berkas yang kamu sentuh — lihat §Alur Kerja poin 10
composer ide-helper                    # regenerate _ide_helper.php + mixin model
```

### Perintah artisan milik proyek ini

```bash
php artisan kalibrasi:hitung-ulang     # hitung ulang sesi dari pembacaan mentah
php artisan kalibrasi:uji-profil       # sapu profil alat lawan datanya
php artisan kalibrasi:sapu-sesi
php artisan kemampuan:pastikan         # tegakkan baris CMC dari lampiran akreditasi
php artisan akun:admin
php artisan akun:super-admin <email>   # satu-satunya pintu yang melahirkan super_admin
php artisan kalibrasi:pindahkan-pengesahan   # dry-run; --jalankan memindah menunggu_pengesahan -> menunggu_approval (K-50-07)
php artisan flowmeter:audit-cmc
```

Daftar lengkapnya di `app/Console/Commands/` (24 perintah, dihitung 24 Sep 2026).

### Generator — jangan diketik tangan, dijalankan

```bash
php docs/skrip/gen-contoh-lembar-kerja.php   # tulis contoh_lembar_kerja_*.dart ke repo mobile
php docs/skrip/gen-kode-profil-mobile.php    # ekspor daftar kode profil ke mobile
```

`docs/skrip/gen-tabel-standar-*.py` dan `gen-sesi-*.py` membangun tabel standar &
fixture dari workbook master. Keluarannya disalin apa adanya — menyunting
hasilnya dengan tangan berarti berkasnya menyimpang diam-diam dari server, dan
itu sudah tiga kali meloloskan bug (TIDS, Timbangan, Micrometer).

### Dua jebakan waktu menjalankan suite — keduanya bikin hasil PALSU

**1. Jangan pernah dua suite sekaligus di satu checkout.** `Storage::fake()` menulis ke
`storage/framework/testing/disks`, satu direktori bersama, dan MENGHAPUS subdirektorinya tiap
dipanggil. Dua proses test di checkout yang sama berarti yang satu menghapus berkas milik yang
lain di tengah jalan. Gejalanya menyesatkan: yang merah test yang tidak berhubungan, beda-beda
tiap jalan — PDF hilang, berkas Excel hilang, `422` karena berkas yang divalidasi lenyap. Kalau
dua suite gagal di test yang BERBEDA tanpa satu pun irisan, curigai ini duluan, bukan kodenya.

**2. Worktree ber-`vendor` symlink menjalankan kode yang SALAH.** Laravel 11+ menyimpulkan base
path dari lokasi `ClassLoader` yang terdaftar — yaitu direktori induk `vendor`. Kalau `vendor` di
worktree cuma symlink ke checkout utama, base path-nya resolve ke CHECKOUT UTAMA, dan seluruh
`app/`, `config/`, serta `database/migrations/` dibaca dari sana. Berkas testnya tetap ditemukan
dari worktree (itu ikut `phpunit.xml`), jadi test barunya JALAN — melawan kode lama. Ini sudah
memakan satu jam: migrasi baru tidak pernah jalan, dan test penjaganya merah seolah migrasinya
salah. Kalau harus pakai worktree, salin `vendor` sungguhan atau setel `APP_BASE_PATH`; paling
aman, checkout branch-nya di direktori utama.

### Yang bikin CI beda dari lokal

CI memakai **PHP 8.4**, bukan 8.3 yang tertulis di `composer.json`. Itu batas
bawah beneran: `config/database.php` menyebut `Pdo\Mysql::ATTR_SSL_CA`, kelas
yang baru ada di 8.4 — di 8.3 config-nya fatal sebelum satu test pun jalan.
`.github/workflows/tes.yml` menjalankan test dulu, lalu mengetuk Deploy Hook
Render; commit merah berhenti di GitHub dan tidak sampai ke server yang dipakai
teknisi di lokasi.

**CI memecah suite jadi shard** (12 Nov 2026): 4 job SQLite + 6 job MySQL, tiap job
berkas test yang berbeda, lalu job agregat `phpunit` dan `PHPUnit MySQL 8.0`
(nama lama, tetap) yang merah kalau ada satu shard saja yang tidak hijau. Deploy
tetap menunggu keduanya. Tiap shard punya checkout dan database sendiri, jadi
jebakan `Storage::fake` di atas tidak kena — dan jangan pernah menyalakan test
paralel di dalam satu job. Pembaginya `.github/ci/shard.php`; langkah
`Verifikasi pembagian shard` menggagalkan build kalau ada berkas test yang
tidak kebagian shard. Berkas `*Test.php` BARU di luar `tests/Unit` dan
`tests/Feature` ikut menggagalkannya, kecuali dicatat sengaja di
`.github/ci/shard-data.json`. Cek di lokal tanpa menjalankan test:
`php .github/ci/shard.php verify --profil=mysql --of=6`. Penjelasan lengkap di
kepala `tes.yml`.

## Arsitektur

### Profil kalibrasi — sumbu utama repo ini

Satu jenis alat = satu berkas di `app/Services/Calibration/Profiles/`, turunan
`CalibrationProfile`. Lab menargetkan 48 jenis alat; 29 profil konkret sudah
mendarat. Nambah alat = **satu subclass + satu seeder CMC + satu baris di
`CalibrationProfileRegistry::daftarProfil()`** — bukan `if (besaran == ...)` di
kelas bersama.

Pencocokan alat → profil lewat `equipments.nama_alat_kemampuan` (+ `aliasNama()`),
**bukan kategori**: pH dan Turbidimeter satu kategori yang sama, jadi kategori
tidak cukup memisahkan.

Untuk alat yang **belum** punya Lembar Hitung aktif, yang **tetap** di kelas
bersama dan tidak boleh pindah ke profil: agregasi budget (u_c,
Welch–Satterthwaite, k), lantai CMC, dan keputusan PASS/FAIL. Profil cuma
menyetor DAFTAR KOMPONEN lewat `komponenBudget()`.

Untuk alat yang **sudah** punya Lembar Hitung aktif, agregasi itu boleh
dirumuskan di lembarnya sendiri (keputusan pemilik K-49-07, 9 Okt 2026,
`docs/permintaan-user-7.md` §49), dengan tiga syarat yang tidak bisa ditawar:

- Setiap lembar lahir dari templat yang memuat blok agregasi GUM bawaan, setara
  `GumCalculator`: `uc = √Σ(ui·ci)²`, Welch–Satterthwaite dengan penyebut JUMLAH
  semua baris, `k` = t-quantile 0,975 dengan derajat bebas `floor(veff)`, lantai
  CMC, PASS bila `|error| + U ≤ toleransi`. Versi pertama tiap alat tetap lewat
  gerbang paritas (§Olah data butir 1), jadi blok bawaannya identik dengan jalur
  sekarang.
- `GumCalculator` **tetap jalan sebagai pengawas.** Setiap sesi yang dihitung
  lembar juga dihitung agregasi bersamanya. Kalau beda, simulasi menampilkan
  selisihnya dan validator memberi PERINGATAN `agregasi_beda_dari_gum` yang
  terbaca di jejak sesi, dan penyimpangannya wajib punya catatan sumber (§Olah
  data butir 4). Tidak memblokir — pemilik mengizinkan suntingan — tapi tidak
  boleh diam.
- Kesalahan master yang sudah diketahui tidak ikut terbawa diam-diam. Contohnya
  veff Volumetric Fixed yang dibagi satu baris `K43`
  (`docs/pertanyaan-lab-volumetric.md` no. 1): lembar pertama memakai blok
  bawaan, dan meniru master butuh versi baru + simulasi + pengesahan + jawaban
  lab.

### Jalur angka, dari pembacaan sampai sertifikat

```
raw_measurements                      sumbu: peran_sensor / sensor_ke / tahap
      │                               blok tingkat-sesi → spesifikasi_alat
      ├─ App\Support\*Mentah          bentuk ulang baris mentah per keluarga alat
      ▼
GumCalculator                         JCGM 100:2008 — Type A+B → u_c → U = k·u_c
      │                               k dikunci 2 (lampiran akreditasi LK-285-IDN)
      ▼
uncertainty_calculations              DISIMPAN, tidak pernah dihitung ulang saat dibaca
      │                               sertifikat 5 tahun lalu wajib tetap sama angkanya
      ▼
CalibrationValidator                  sebelum terbit: hitung ULANG dari mentah, adu
      │                               ke yang tersimpan → error / peringatan / info
      ▼
PerhitunganBuilder → CertificateSnapshotBuilder → BerkasPdfSertifikat (dompdf)
                                      + QrCodeGenerator → endpoint verifikasi publik
```

PASS/FAIL memakai *guarded acceptance* (ILAC-G8): lulus kalau |error| **ditambah
U** masih masuk toleransi — bukan |error| saja. Keputusan lab, 14 Jul.

`php artisan kalibrasi:hitung-ulang` adalah jalur kedua yang menghitung hal yang
sama. Itu sebabnya alat baru wajib menyambung `*Mentah`-nya ke
`CalibrationValidator` **dan** `HitungUlangSesi` — pola ini sudah menggigit tujuh
kali (lihat §Aturan yang Lahir dari Kesalahan Nyata).

`RawMeasurement` memaksa `serialize_precision=-1` secara lokal saat menulis float
`pembacaan`/`titik_ukur` (`App\Support\AngkaFloatEksak`), dan flag
`json_float_shortest` di `/api/health` hanya melaporkan konfigurasi PHP worker yang
menjawab, bukan jaminan.

**Float beku titik seri (PK-1, 16 Nov 2026).** `decimal(20,8)` menggeser titik seri
`x,xx5` (master `0,75`, kolom `0,755` tercetak `0,76`). Karena itu float asli kolom
cetak (`titik_ukur`, `rata_rata`, `koreksi`, `ketidakpastian_diperluas`) ikut
tersimpan di `uncertainty_calculations.type_b_components` sebagai kunci
`presisi_penuh` (teks round-trip), dibaca HANYA `CertificateSnapshotBuilder` lewat
`App\Support\PresisiPenuh::baca()`. Akibatnya kolom itu kini bisa tersimpan sebagai
OBJEK `{"0":…,"presisi_penuh":…}`, bukan daftar `[…]`. Cast `App\Casts\JejakTypeB`
menyembunyikan kuncinya: `$baris->type_b_components` selalu daftar bersih (API,
profil, validator, tampilan) dan simpan-ulang lewat atribut tidak menghapusnya.
Jangan menulis pembaca SQL-JSON-path (`type_b_components->…`) atau membaca/menulis
kolom itu lewat `DB::table()`; keduanya melihat bentuk objek. Kunci yang tidak
sepadan dengan kolom (selisih > 5,5e-9, mis. |x| ≳ 1e6) ditolak diam-diam dan angka
dibaca dari kolom seperti dulu. Baris lama tanpa kunci tidak bergeser — mencetak
ulang dengan angka master = hitung ulang sesinya. Yang BELUM tertutup: layar approval
dan aplikasi mobile masih menampilkan kolom 8 desimal (0,755) sementara sertifikat
mencetak 0,75 (butuh keputusan kontrak angka siap-cetak), dan pembaca Rev7,
Thermohygro, Proving Ring, dan Sieve masih membaca kolom.

**Sertifikat satu halaman punya DUA pintu (PK-6, 17 Nov 2026) — pintu pertama BAWAAN MATI.**
`SertifikatSatuHalaman` menolak (melempar) lembar yang tak muat satu halaman walau mode
terpadat; "Page : 1 of 1" tidak pernah dikarang. Pintu pertama di depan persetujuan:
`approve()` API dan tombol Setujui panel memanggil `PraPeriksaSatuHalaman` (sertifikat sementara, tidak disimpan,
dirakit `CertificateSnapshotBuilder` yang sama; vonisnya
`SertifikatSatuHalaman::terbuktiTidakMuat()` = "`isi()` pasti melempar?", bukan hitungan
tinggi baru). Ditolak → `422 sertifikat_lebih_satu_halaman`, status sesi tidak berubah,
nomor yang diketik belum terpakai, tidak ada job. Pintu kedua tetap job penerbitan
(`gagal`, nomor & snapshot tetap) untuk yang lolos gerbang tapi gagal juga — dan SATU-SATUNYA
pintu selama gerbang mati. Gerbangnya gagal terbuka (galat render, kunci render dipegang
gerbang lain) dan ongkosnya SATU render dompdf di request approve (lokal median 2 s, maks
2,5 s; sesi tak-muat sampai 17 s). Itu belum terukur di produksi (0,1 CPU, 512 MB bersama
worker, klien mobile menunggu approve 60 s), jadi sakelar `sertifikat.pra_approve_satu_halaman`
bawaannya MATI (opt-in): mati = `approve()` persis seperti sebelum PK-6, tanpa render
tambahan (`test_bawaan_mati_approve_persis_seperti_sebelumnya_tanpa_render_ekstra`).
**Menyalakan = pemilik menyetel env Render `SERTIFIKAT_PRA_APPROVE_SATU_HALAMAN=true`** (hanya
`true`/`1`/`on`/`yes`); kuncinya sengaja belum ada di `render.yaml`/`.env.example` — kalau sinkron
blueprint menghapus env dashboard, daftarkan di keduanya. **Ukur DUA approve di produksi lebih
dulu: satu sesi yang muat dan satu sesi yang TIDAK muat** (tangga render penuh, lokal sampai 17 s;
timeout PHP itu fatal dan tidak ditolong fail-open). Jangan menduplikasi logika tinggi di gerbang;
ubah `SertifikatSatuHalaman`.
Skenario terburuk semua profil (baris terbesar skema + header panjang):
`SertifikatSkenarioTerburukTest`. Kontrak: `docs/kontrak-api.md` §5 approve.

### Lapisan lain

| Lapisan | Tempat | Catatan |
|---|---|---|
| Rute API | `routes/api.php` (satu berkas, ~640 baris) | Sanctum + `role:admin,teknisi`; hampir tiap aksi tulis punya `throttle:` sendiri |
| Panel admin | `app/Filament/` | Filament 5; `Concerns/ScopesToOrganization` yang menyaring per organisasi |
| Model | `app/Models/` | Semua data lab disaring `organization_id` — lihat skill `[[sidik-query-organisasi]]` |
| OCR / Vision | `app/Services/Ocr/`, `WorksheetVisionExtractor`, `app/Services/Vision/` (OCR awan) | `VISION_DRIVER` dipatok ke `anthropic` di kedua phpunit.xml, jangan diwarisi dari `.env`. OCR awan Google: lihat §OCR awan |
| Realtime | Laravel Reverb, `routes/channels.php` | `docs/realtime-sync.md` |
| Migrasi | `database/migrations/` (86) | Kolom baru itu pilihan TERAKHIR — lihat §Alur Kerja poin 4 |

### Data sumber & dokumen

- `Project-PT-Sidik/alat-alat-Pt-Sidik/` — workbook master lab per alat. Ini
  kebenaran untuk rumus.

  **JANGAN percaya status repo yang tertulis di berkas ini — periksa sendiri:**

  ```bash
  gh repo view ZainulArkaanAlinsi/sidik-calibration-api    --json visibility
  gh repo view ZainulArkaanAlinsi/sidik-calibration-mobile --json visibility
  ```

  Berkas ini sudah dua kali salah menulisnya, ke dua arah yang berbeda, dan
  nol error muncul dari keduanya. Pernah tertulis "PUBLIK" dua hari sesudah
  dibalik jadi privat; lalu tertulis "PRIVAT (dicek 10 Sep 2026)" sementara
  pemeriksaan **19 Sep 2026** memulangkan `PUBLIC` untuk **kedua** repo. Status
  yang ditulis di dokumen selalu membusuk; perintah di atas tidak.

  Apa pun hasilnya, **sapu nama & alamat pelanggan sebelum `git add` apa pun
  dari direktori ini** — dan itu bukan formalitas: 19 Sep 2026 ditemukan satu
  nama perusahaan pelanggan asli sudah masuk `database/seeders/HydrometerSeeder.php:89`,
  ikut alat ke-33 yang mendarat 18 Sep, sesudah sapuan besar `c0645f6`. Yang
  menyalinnya membaca workbook master yang memang memuat nama itu.

  Lihat §Sebelum repo dibalik jadi PUBLIK untuk daftar yang masih terbaca di
  riwayat git.
- Nilai CMC berasal dari lampiran akreditasi **LK-285-IDN**, diseed lewat
  `*CapabilitySeeder`, diringkas di `docs/Rekap-Data-Kemampuan-Kalibrasi.md`.
- `docs/BACA-DULU-BACKEND.md` — **satu-satunya dokumen status yang boleh
  dipercaya**. Berkas `docs/permintaan-*.md` itu permintaan dari mobile, dan
  beberapa tanda ✅-nya salah.
- Komentar `spesifikasi poin N` yang tersebar di ~45 tempat merujuk ke
  `docs/Spesifikasi-Aplikasi-Kalibrasi.md`.

### Sebelum repo dibalik jadi PUBLIK — yang menghalangi RIWAYAT, bukan berkasnya

Berkas kerjanya sudah bersih: nama & alamat pelanggan diganti sintetis di 81
berkas, commit `c0645f6`. **Riwayat git-nya belum.** Rewrite 10 Sep cuma
mencabut atribusi, dan tree `main` sebelum/sesudah sengaja diadu sampai identik
byte-per-byte — nol byte isi berubah, jadi commit lama masih memuat isinya yang
dulu. Dihitung ulang 10 Sep 2026 dengan `git log -S ... --all`:

| Yang masih terbaca di riwayat | Jumlah commit | Rahasia beneran? |
|---|---|---|
| Password MySQL LAN user `asmo_dev` | 3 | **YA** — kredensial asli |
| Nama pelanggan asli (sebelum `c0645f6`) | 3+ | **YA** |
| `rahasia123` | 46 | **BUKAN** — lihat bawah |

`rahasia123` **bukan** rahasia dan tidak perlu diganti. `MenyetelSandiAwal::sandiAwal()`
memulangkannya hanya kalau `app()->environment(['local','testing'])`; di luar itu
nilainya dari `SEED_ADMIN_PASSWORD`, dan kalau kosong seeder bikin acak 32 karakter.
Seeder juga tidak pernah menyetel ulang sandi baris yang sudah ada. Dia fixture lokal
yang disengaja — dokumentasi, `docs/skrip/e2e-ph.py`, dan delapan berkas test bersandar
padanya, jadi menggantinya memecahkan test tanpa menutup apa pun.

Menjadikan repo publik menerbitkan **seluruh riwayat**, bukan cuma keadaan
terakhir. `git log -S` bisa dijalankan siapa pun yang meng-clone. Urutan yang
mengikat:

1. **Ganti password `asmo_dev` di MySQL lebih dulu** — dan itu berlaku sekarang,
   tidak menunggu repo jadi publik: nilainya pernah tertulis polos di README dan
   sudah harus dianggap bocor ke siapa pun yang pernah punya akses repo. Kalau
   jalur LAN memang sudah pensiun, `DROP USER` lebih baik daripada ganti sandi.
2. Putuskan nasib yang **sengaja dibiarkan** waktu K27 dijawab: nama laboratorium
   lain di field `"lab"`, direktori bisnis `database/direktori/*.csv`, dan nomor
   seri alat. Ketiganya lolos sanitasi karena dinilai bukan data pelanggan —
   penilaian itu perlu diulang kalau pembacanya jadi umum.
3. **Baru** bahas menulis ulang riwayat. Itu butuh force-push, dan force-push
   **tidak boleh dijalankan tanpa perintah eksplisit** — lihat §Git Workflow.

Jangan menyimpulkan status repo dari ingatan atau dari dokumen ini; jalankan
`gh repo view --json visibility`. Berkas ini sendiri sempat salah menulis
"PUBLIK" selama dua hari setelah statusnya dibalik, dan tidak ada yang error.

## Modul Pelanggan — aturan keras

Role ketiga CertiCal (`pelanggan`) dan aplikasi Android yang memakainya. Per
16 Sep 2026 **belum ada satu baris pun** di repo ini — yang mendarat duluan
aturannya, karena ketujuhnya kalau dilanggar TIDAK menghasilkan error. Paket
rancangannya (`docs/pelanggan/`, 00–08 + ADR-001) juga belum masuk repo; poin 7
menunjuk ke sana supaya jelas ke mana arahnya begitu berkasnya mendarat.

1. **Rute pelanggan hanya di `routes/api_pelanggan.php`**, prefix
   `api/pelanggan/v1`. Jangan ada satu pun yang menumpang `routes/api.php` —
   begitu bercampur, gerbang `role:` di sana jadi satu-satunya yang memisahkan
   dua dunia, dan itu penjagaan yang terlalu tipis untuk kerahasiaan antar
   pelanggan (ISO/IEC 17025 klausul 4.2).
2. **Controller/Request/Resource pelanggan hanya di namespace `Pelanggan`.**
   Resource pelanggan TIDAK BOLEH memakai ulang atau mewarisi Resource
   internal. Resource internal memuat `nama_alat_kemampuan`, reviewer, dan
   status sesi; kalau diwarisi, satu field baru di sana bocor ke pelanggan
   tanpa ada yang sengaja menambahkannya.
3. **`customer_id` tidak pernah diambil dari request** — selalu dari
   `KonteksPerusahaan`. Body dan query string itu milik pemanggil, bukan milik
   kita.
4. **Data milik perusahaan lain dijawab 404, bukan 403.** 403 mengakui
   barangnya ada, dan itu sudah bocor: pelanggan bisa menyisir ID untuk
   memetakan alat pesaingnya.
5. **Setiap rute pelanggan ber-parameter wajib punya kasus di
   `IsolasiPerusahaanTest`.** Test itu membaca daftar rute sendiri, jadi rute
   baru yang lupa dikasih kasus uji bikin suite merah — bukan lolos diam-diam.
6. **Migrasi untuk pelanggan hanya additive**, dan perubahan merusak pada
   `/pelanggan/v1` dilarang. Aplikasi yang sudah terpasang di ribuan HP tidak
   bisa disuruh ikut berubah hari itu juga; kalau memang harus, buat `/v2`.

   **Keputusan pemilik 5 Des 2026 — pengecualian sadar.** Dua perubahan merusak di
   `/pelanggan/v1` diputuskan pemilik, bukan kelalaian: (a) lacak TANPA login
   (`POST /lacak`, `GET /lacak/sertifikat/{s}/unduh`) dicabut — 404 — diganti
   `GET /lacak?q=` di grup akun terverifikasi; (b) `POST /masuk/google` untuk email
   yang belum terdaftar tidak lagi 403 `akun_belum_terdaftar` melainkan 202
   `{status: menunggu_persetujuan}` tanpa token (akun pending dibuat). Dua-duanya
   tidak butuh migrasi. Kontrak: `docs/perintah-frontend-akun-mandiri.md`. Pengecualian
   berikutnya tetap butuh keputusan baru.
7. Rujukan lengkap: `docs/pelanggan/03-SDD.md`.

## Olah data — aturan keras

Rumus olah data memang berubah: master direvisi, standar direkalibrasi, pita CMC
diperbarui. Yang TIDAK boleh ikut berubah adalah kemampuan mengadu angkanya ke
workbook master dan ke lampiran akreditasi. ISO/IEC 17025 klausul 7.2.1.5 & 7.11
meminta metode perhitungan divalidasi sebelum dipakai — dan "divalidasi" tidak
bisa berarti "seseorang mengetik di form lalu menekan simpan".

Ini bukan kekhawatiran teoretis. Dua kesalahan yang lolos bertahun-tahun di
workbook lab berbentuk persis begitu: satu rujukan sel yang meleset
(`docs/pertanyaan-lab-hydrometer.md` §14) dan satu pita CMC yang terbaca dari
baris yang salah (0,0007 lawan 0,00051, §7). Dua-duanya selamat karena tidak ada
yang mengadu ulang. Editor rumus tanpa penjaga menghasilkan kelas kesalahan yang
sama, cuma lebih cepat.

1. **Tiga lapis. Lapis 1 & 3 berubah lewat konfigurasi; lapis 2 hanya lewat
   Lembar Hitung Sidik Studio yang lolos gerbang paritas.**

   | Lapis | Isi | Lewat konfigurasi? |
   |---|---|---|
   | **1. Parameter & tabel referensi** | pita CMC, tabel koreksi standar, tabel MPE, daftar nominal balok ukur, identitas & tanggal jatuh tempo standar, konstanta metode, batas jumlah titik | **Ya**, lewat alur versi di butir 3 |
   | **2. Struktur perhitungan** | rantai perhitungan, struktur budget ketidakpastian, ekspresi koefisien sensitivitas, urutan konversi satuan | **Ya, tapi hanya lewat Lembar Hitung Studio** (keputusan pemilik K-49-02, 9 Okt 2026) dengan syarat di bawah. Selama sebuah alat belum punya Lembar Hitung aktif, rumusnya tetap kode PHP: PR kode + test rekonsiliasi master |
   | **3. Bentuk lembar kerja** | jumlah titik, label field, satuan | **Ya, terbatas** — wajib divalidasi bahwa perhitungan tidak kehilangan input |

   **Syarat lapis 2 lewat Studio** (`docs/permintaan-user-7.md` §49). Kalau satu
   syarat tidak terpenuhi, rumusnya tidak boleh dipakai sesi mana pun:
   - Server satu-satunya yang mengevaluasi. Rumus disimpan sebagai versi di
     `formula_versions` (`sumber = database`) dengan sha256 isi kanonik. Versi
     yang sudah dipakai tidak boleh diubah atau dihapus, hanya dipensiunkan.
   - **Gerbang paritas:** Lembar Hitung pertama untuk sebuah alat baru aktif
     setelah hasilnya terbukti sama dengan profil PHP pada semua sesi tersimpan
     dan vektor master, termasuk angka cetak dan keputusan. Pemeriksanya
     independen.
   - Versi berikutnya wajib disimulasikan ke semua sesi tersimpan (butir 3),
     lalu disahkan `super_admin` yang bukan pembuat draf (`PemisahanWewenang`),
     dan baru berlaku untuk sesi baru menurut `tanggal_kalibrasi`.
     **Dicabut 15 Des 2026 (keputusan pemilik, arahan Pak Rohman: tim mau cepat):**
     tidak ada lagi pengesah orang kedua dan simulasi tidak memblokir. Simpan =
     langsung berlaku oleh yang menyimpan (`disahkan_oleh` = penyimpan); simulasi
     dan paritas tetap jalan, hasilnya hanya INFO (disimpan di log, ditampilkan).
     Untuk alat baru tanpa profil PHP, gerbang paritas membandingkan hasil dengan
     nilai Excel tersimpan (cached) di workbook master. Baris lama (`diajukan`,
     `ditolak`, `menunggu_tm`) tetap terbaca dan bisa diaktifkan satu langkah.
   - Sumber setiap versi (IK, sel master, siapa yang memutuskan, kapan) masuk
     log metode append-only. Penyimpangan dari master tetap mengikuti butir 4.
   - Agregasi (u_c, veff, k, lantai CMC, PASS/FAIL) ikut boleh disunting di
     lembar (K-49-07), tetapi `GumCalculator` tetap menghitungnya sebagai
     pengawas; beda dari pengawas = PERINGATAN `agregasi_beda_dari_gum` + catatan
     sumber, tidak pernah diam. Syarat lengkapnya di §Profil kalibrasi.

   Lapis 2 bersinggungan dengan §Profil kalibrasi di atas, tapi **sumbunya beda
   dan jangan dicampur**: yang di sana mengatur DI MANA kode duduk (kelas
   bersama lawan profil, atau lembar untuk alat ber-Lembar Hitung), yang di sini
   mengatur APAKAH boleh diubah tanpa PR. Sebuah nilai bisa tinggal di dalam
   profil dan tetap lapis 2.

   Hampir semua perubahan nyata di lab ini ada di lapis 1 — rekalibrasi standar,
   pita CMC, tabel koreksi. Jadi lapis 1 saja sudah menjawab sebagian besar
   kebutuhan "bisa diubah tanpa deploy".

2. **Tiap sertifikat wajib menyimpan `formula_version_id` yang dipakai
   menghitungnya.** §Jalur angka di atas sudah menuntut hasilnya kekal
   (`uncertainty_calculations` DISIMPAN, tidak pernah dihitung ulang saat
   dibaca); butir ini menyebut mekanisme yang menegakkannya.

   Versi yang sudah dipakai sertifikat terbit **tidak boleh diubah atau
   dihapus** — hanya dipensiunkan (`FormulaVersion::STATUS_ARSIP`). Versi baru
   berlaku untuk sesi baru saja, jadi sertifikat lima tahun lalu tetap bisa
   dihitung ulang persis seperti saat terbit.

   **Sesi yang tersimpan tanpa stempel versi adalah CACAT, bukan keadaan
   normal.** Angka lama "288 dari 288 berstempel (19 Sep 2026)" sudah **tidak
   berlaku**: ke-288 baris itu milik data contoh seeder yang dihapus 23 Sep 2026
   bersama 37 sesi & 25 sertifikatnya (cadangan `C:\cadangan-sidik`). Produksi
   sekarang: 2 sesi nyata, **nol** `uncertainty_calculations` — belum ada yang
   disetujui. Jadi sensus berikutnya mulai dari nol, dan aturannya tetap: begitu
   ada hasil hitung tersimpan tanpa `formula_version_id`, yang rusak jalur
   penyimpanannya — bukan datanya yang "kebetulan lama".

3. **Versi parameter baru tidak boleh aktif sebelum hasil simulasinya
   ditinjau.** Simulasi menjalankan versi baru terhadap seluruh sesi tersimpan,
   lalu menampilkan: sesi mana yang angkanya berubah, berubah berapa dan di
   kolom mana, dan mana yang **angka CETAKNYA** ikut berubah sesudah pembulatan.

   Kolom terakhir itu yang menentukan. Perubahan yang menggeser nilai antara
   tapi tidak menggeser angka cetak itu urusan konfigurasi; yang menggeser angka
   cetak sertifikat yang sudah di tangan pelanggan itu urusan ketidaksesuaian.
   Tanpa layar ini fitur ubah-parameter berbahaya; dengan layar ini dia justru
   lebih aman daripada menyunting Excel — karena Excel tidak pernah memberi tahu
   apa yang ikut berubah.

4. **Penyimpangan dari master wajib punya catatan audit yang terbaca di jejak
   sesi.** §Aturan yang Lahir dari Kesalahan Nyata di bawah sudah memutuskan
   *kapan* boleh menyimpang ("kerusakan salin-tempel → hitung benar + tulis
   selisihnya"). Yang ditambahkan di sini *bentuknya*, karena "tulis selisihnya"
   pernah dibaca sebagai komentar di kode — dan komentar tidak sampai ke orang
   yang menyetujui sesi.

   Catatannya hidup di `type_b_components` sesi yang bersangkutan, dan wajib
   menyebut **sumbernya**: nomor IK, halaman & butir lampiran akreditasi, atau
   alamat sel master yang bermasalah. Pola bakunya
   `pengulangan_standar_dibagi_n` di `ThermometerGlassProfile`; contoh terbaru
   `hydrometer_cmc_pita_akreditasi` dan `hydrometer_ci_stem_per_skala`.

   Ukurannya sederhana: orang yang membuka jejak sesi harus bisa tahu angka ini
   berbeda dari master, berapa bedanya, dan atas dasar apa — tanpa membuka kode.

5. **Nilai antara tidak dibulatkan.** Pembulatan cuma di lapisan render
   sertifikat, dan presisinya berbeda per alat (`desimalSertifikat`,
   `desimalU95`, `desimalFaktorCakupan`). Workbook master pun tidak memakai
   `ROUND()` di satu pun rumus perhitungannya — pembulatan di sana murni format
   tampilan. Membulatkan di tengah pipeline menyembunyikan justru jenis selisih
   yang paling mahal dicari.

6. Rujukan: `docs/pelanggan/09-Adendum-Olah-Data-Peran.md` §2.1 dan §3.

## Peran & pemisahan wewenang

1. **Kunci peran di database dan kode TETAP:** `admin`, `teknisi`, `viewer`,
   `super_admin`, `pelanggan`. Label tampilan untuk `admin` adalah **"Master
   Data"** — itu label saja. **Jangan pernah mengubah nilai kolom `role`.**
   Mengubahnya menyentuh `EnsureUserHasRole`, `MatriksIzin::PETA`, seluruh
   gerbang rute, `routes/channels.php`, dan puluhan test — risiko tinggi tanpa
   satu pun manfaat teknis.

2. **`super_admin` boleh membaca semua data lab tanpa batas.** Itu yang membuat
   pelacakan menyeluruh berguna. Per 23 Sep 2026 lintas organisasi sudah jalan
   **di panel** (`ScopesToOrganization`), berikut pencatatan aksesnya; **sisi API
   masih terkurung** di organisasinya sendiri — lihat §Keadaan nyata
   `super_admin` di bawah.

3. **`super_admin` boleh bertindak atas nama peran lain, tapi aksinya tercatat
   sebagai dilakukan oleh `super_admin`** — tidak pernah menyamar sebagai user
   lain. Jejak yang menyebut orang yang tidak melakukannya lebih buruk daripada
   tidak ada jejak sama sekali.

4. **Satu `user_id` yang sama tidak boleh menjadi PENGISI lembar kerja DAN
   penyetuju sesi yang sama.** Berlaku juga untuk `super_admin`.
   **Tanpa pengecualian** — K-30-03 (pemilik proyek, 1 Okt 2026), **DIPERSEMPIT
   15 Okt 2026 (K-50-02/K-50-07/K-50-14)**:

   - **Dicabut: kasus koreksi pemeriksa (K-50-02).** Admin/super admin yang
     MENGOREKSI pembacaan sekarang BOLEH menyetujui sesi itu. Sejak Tolak
     dicabut (K-50-01) Master Data mengoreksi lembar sendiri lalu menyetujui;
     independensi review dijaga jejak (lama → baru + alasan + `input_asli` +
     `GET /calibrations/{c}/bandingkan`), bukan larangan. Ini keputusan pemilik
     proyek yang melonggarkan independensi review ISO/IEC 17025 §7.8 — jangan
     dipulihkan tanpa keputusan baru.
   - **Dicabut: pengesahan (K-50-07).** Tidak ada `sahkan`, gerbang, atau
     `GERBANG_PENGESAHAN`; `approve()` menerbitkan langsung. Keputusan 26 Sep
     (gerbang pengesahan, super admin satu-satunya pengesah) dan sebagian K-30-03
     (butir `pengesah_*`) batal.
   - **Tetap:** pengisi lembar (`teknisi_id`) dan pengonfirmasi hasil pindai
     (`raw_measurements.verified_by`) tidak boleh menyetujui (`422
     pemisahan_wewenang`).

   Ini R-E08 di `docs/pelanggan/06-Risk-Register.md`. Penjagaannya satu pintu,
   `App\Services\PemisahanWewenang::periksaPersetujuan()`, dipanggil `approve()`
   API dan tombol Setujui panel. Tidak ada sakelar env (`PEMISAHAN_WEWENANG_
   MEMBLOKIR` dicabut). Dijaga `PemisahanWewenangPersetujuanTest`,
   `SuperAdminSemuaAksiTest`, `PengesahanDicabutTest`. Rincian:
   `docs/permintaan-user-7.md` §43.1b dan §52.

   Jangan menambahkan jalur pengecualian (flag, peran, atau env) tanpa keputusan
   baru dari pemilik proyek.

5. **Nilai yang diisi teknisi tidak pernah dihapus.** Kesalahan **ditandai**;
   koreksi menyimpan nilai lama DAN nilai baru beserta alasannya. Ini ISO/IEC
   17025 klausul 7.5.2: data asli maupun hasil perubahan sama-sama wajib
   disimpan. Menandai tidak mengubah nilai apa pun; mengoreksi mengubah nilainya
   tapi menyimpan dua-duanya.

6. Rujukan: `docs/pelanggan/09-Adendum-Olah-Data-Peran.md` §2.3 dan §4.

### Keadaan nyata `super_admin` — BACA 23 Sep 2026, TULIS di aplikasi 15 Okt 2026 (K-49-14)

Peran ini sebelumnya **terdaftar tapi macet**: diterima ENUM sejak 16 Sep lalu
tertolak di tujuh pintu, termasuk kontradiksi yang menyuruhnya "pakai panel admin
di peramban" sementara `canAccessPanel()` cuma menerima `ROLE_ADMIN`. Nol akun
kena karena nol super admin pernah dibuat (sensus 19 Sep 2026: 2 admin, 5
teknisi, 1 viewer, nol pelanggan, nol super admin). 23 Sep dibuka BACA saja;
**15 Okt 2026 pemilik proyek memutuskan K-49-14**: super admin boleh SEMUA aksi
tulis teknisi dan admin (Master Data) di organisasinya sendiri, dari satu tempat —
aplikasi.

Yang berlaku **sekarang**:

| Pintu | Keadaan | Rujukan |
|---|---|---|
| Login aplikasi | **terbuka**, token ability `internal` | `AuthController::login()` |
| Panel Filament `/admin` | **terbuka, BACA saja** | `User::canAccessPanel()` + `HakTulisPanel` |
| Rute API `GET`/`HEAD` | **terbuka**, walau namanya tidak ditulis di `role:` | `EnsureUserHasRole::lolosBacaSuperAdmin()` |
| Rute API tulis yang menerima `admin` atau `teknisi` | **terbuka** (15 Okt 2026, K-49-14), walau namanya tidak ditulis di `role:` — organisasi sendiri saja | `EnsureUserHasRole::lolosTulisSuperAdmin()` |
| Cabang "admin boleh X" di controller — ubah lembar orang lain & lembar `menunggu_approval`, koreksi pembacaan (wajib alasan), isi Order Number & kolom administratif, find-or-create folder PT, `sumber` pelanggan/kemampuan | **ikut admin** | `User::punyaHakAdmin()` (bukan `isAdmin()`) |
| Rute yang menyebut `pelanggan` & seluruh `/pelanggan/v1` | **tertutup** | dua aturan `lolos*` menolak `role:…pelanggan`; `api_pelanggan.php` dipagari `aplikasi:pelanggan` |
| Channel `organisasi.{id}` | **terbuka** | `routes/channels.php` lewat `rolesInternal()` |
| `POST /calibrations/{c}/sahkan` & `/kembalikan-dari-pengesahan` | **DICABUT** (15 Okt 2026, K-50-07) — `404`; approve menerbitkan langsung | — |
| `POST /pelacakan/item/{i}/tahap-fisik` & `POST /penugasan` | **terbuka** (29 Sep 2026), bersama admin | grup `role:admin,super_admin` |
| Menyetujui sesi yang dia ISI atau yang konfirmasi pindainya dia lakukan | **422 `pemisahan_wewenang`**, tanpa pengecualian. Koreksi pembacaan TIDAK lagi memblokir (K-50-02) | `PemisahanWewenang` (K-30-03, dipersempit) |
| Menyetujui sesi tanpa No. Sertifikat / dengan nomor bentrok | **422 `nomor_sertifikat_wajib` / `_tidak_valid` / `_dipakai`** (K-50-04) | `App\Services\NomorSertifikat` |
| Tarik sertifikat terbit ke lembar kerja | **terbuka**: admin & super admin, alasan + sandi (K-50-03) | `POST /certificates/{c}/tarik`, `TarikSertifikat` |
| Menyetujui sesi tanpa Order Number (semua peran) | **422 `nomor_order_wajib`** | `CalibrationSession::nomorOrderKosong()`, API & panel |
| Create/edit/delete di panel | **403** | `ScopesToOrganization` |
| Aksi tulis kustom di panel (approve sesi, retry sertifikat, reset sandi, undang/cabut anggota, ubah status ruangan, Pengaturan Organisasi) | **tersembunyi** — tetap, sesudah K-49-14 | `App\Filament\Concerns\HakTulisPanel` |
| Baca **lintas organisasi** di panel | **terbuka**, dan tiap layarnya tercatat | `ScopesToOrganization` + `App\Support\JejakLintasOrganisasi` |
| Baca/tulis lintas organisasi lewat **API** | **belum** — masih terkurung ke lab sendiri (404) | ~60 penyaring tulis tangan di controller |
| `User::roles()` | **tetap tidak memuatnya** — super admin tidak bisa mencetak super admin | lihat bawah |
| `/api/users` (daftar & ubah) | akun admin/teknisi/viewer lab sendiri: **boleh**, seperti admin. Akun super admin: **tetap tersaring / 404** | `UserController::pastikanAkunInternal()` |

Dijaga `SuperAdminAksesTest` (14 kasus), `SuperAdminSemuaAksiTest` (19) dan
`SuperAdminLintasOrganisasiTest` (5).

**Bikinnya lewat `php artisan akun:super-admin <email>`, bukan panel.** Dropdown
role di `/admin` dibangun dari `User::roles()`, jadi `super_admin` memang tidak
ada di sana — dan itu penjagaan, bukan kelupaan (lihat paragraf berikutnya).
Perintahnya minta konfirmasi (`--paksa` untuk terskrip), menolak email/ID pegawai
kembar dan organisasi yang tidak ada, dan **tidak pernah menaikkan akun yang
sudah ada** — yang belum ada dibuatkan, yang sudah ada urusan `/admin`. Sengaja
TIDAK dipasang di `docker/entrypoint.sh`: peran yang membaca menembus
`organization_id` tidak boleh lahir sebagai efek samping sebuah deploy. Dijaga
`PerintahAkunSuperAdminTest` (8 kasus).

**Dua daftar role, dan bedanya yang menahan eskalasi.** `User::roles()` menjawab
"role apa yang boleh DIBERIKAN admin ke orang lain" — dipakai `Rule::in`, jadi
memasukkan `super_admin` ke sana bikin admin biasa bisa mencetak super admin.
`User::rolesInternal()` menjawab "siapa yang bukan orang luar". Super admin ada
di yang kedua saja. **Jangan digabung.**

**Keputusan peran 20 Okt 2026** (`docs/permintaan-user-7.md` §53): teknisi tetap
menambah/mengubah alat, kemampuan, dan PT cepat dari lembar, tetapi
`DELETE /equipments/{e}` hanya admin & super admin. Aplikasi pelanggan hanya membaca —
`PATCH /pelanggan/v1/alat/{alat}` dicabut; rute tulis pelanggan dikunci daftar izin di
`PengecualianTulisPelangganTest`. `viewer` tidak ditawarkan untuk akun BARU dan akun lain
tidak bisa diubah MENJADI viewer (`User::rolesAkunBaru()`, `PUT /users/{u}` → 422); akun
viewer lama tetap sah dan `User::roles()` tidak berubah.

**K-49-14 — tulis dibuka di aplikasi, panel tetap baca saja.** Dulu tulis ditahan
sampai K4 (siapa yang boleh mengesahkan) turun. Pemilik proyek memutuskan 15 Okt
2026: super admin boleh semua yang teknisi & Master Data boleh, di organisasinya
sendiri, dari aplikasi. Tiga hal yang menahan keputusan itu supaya tidak jadi
lubang, dan ketiganya bukan opsional:

1. **Satu pintu.** Gerbang rutenya `EnsureUserHasRole::lolosTulisSuperAdmin()`
   (rute yang menerima `admin`/`teknisi`, bukan `pelanggan`) — bukan
   `super_admin` ditulis di puluhan `role:`. Cabang "admin boleh X" di
   controller memakai `User::punyaHakAdmin()`. `isAdmin()` sengaja tetap
   `false` untuk super admin dan dipakai panel saja. `MatriksIzin` memanggil
   aturan yang sama, jadi `/me/permissions` tidak bisa berbeda dari penjagaannya.
2. **Pemisahan wewenang tidak dilonggarkan oleh K-49-14.** Super admin yang
   mengisi lembar (`teknisi_id` = dia waktu dia yang membuat sesi) atau
   mengonfirmasi hasil pindai tidak bisa menyetujui sesi itu — orang lain yang
   harus. (Kasus mengoreksi dicabut 15 Okt 2026, K-50-02 — lihat butir 4.) Tidak
   ada flag, peran, atau env pengecualian.
3. **Panel tetap baca saja** (`HakTulisPanel` tidak berubah). Dua pintu tulis
   berarti dua tempat yang harus kompak menegakkan pemisahan wewenang, Order
   Number wajib, dan jejak audit; yang satu bisa tertinggal tanpa error.

Order Number (`nomor_order`) diisi Master Data atau super admin, **bukan
teknisi** (kirimannya dibuang di `prepareForValidation()`), dan sejak K-49-14
`approve()` API + tombol Setujui panel menolak sesi yang Order Number-nya kosong
(`422 nomor_order_wajib`). Sejak K-50-04/13 `approve()` juga menuntut
`nomor_sertifikat` (diketik saat Setujui; unik per organisasi; tidak boleh
berakhiran `-R<n>`); penomoran otomatis tinggal untuk data lama & seeder.
Rincian: `docs/permintaan-user-7.md` §51 dan §52.

**Gerbang pengesahan DICABUT (15 Okt 2026, K-50-07).** Pengecualian 29 Sep (rute
`sahkan` untuk super admin, grup `role:super_admin`), keputusan 26 Sep, sakelar
`GERBANG_PENGESAHAN`, `PengesahanController`, dan antrean pengesahan batal.
Sesi yang telanjur `menunggu_pengesahan` dipindah ke `menunggu_approval` oleh
`php artisan kalibrasi:pindahkan-pengesahan` (dry-run dulu, `--jalankan` terpisah).
Kolom pengajuan lama dibiarkan sebagai riwayat. Rincian: `docs/permintaan-user-7.md` §52.

**Dicabut 15 Des 2026 (keputusan pemilik, arahan Pak Rohman: tim mau cepat)**: pengesahan versi data acuan, formulir, rumus, dan penetapan metode oleh orang kedua (BR-08, `PemisahanWewenang::periksaPengesahanVersiAcuan`) tidak lagi ditegakkan. Tetap berlaku: Setujui sesi oleh Master Data, `PemisahanWewenang::periksaPersetujuan` (teknisi tidak menyetujui sesinya sendiri), persetujuan akun mendaftar sendiri, status `menunggu_pengesahan`, `kalibrasi:pindahkan-pengesahan`.
`GERBANG_PENGESAHAN` di `.env.example`/`render.yaml`: lihat catatan serah terima §52
(berkas itu tidak boleh disentuh sesi ini).

**Aksi panel baru wajib ikut `HakTulisPanel`.** `ScopesToOrganization` sudah
menutup create/edit/delete bawaan Filament, tapi `Action::make(...)` kustom tidak
tersentuh policy mana pun — Filament tidak tahu aksi itu menulis atau tidak.
Aksi tulis baru yang lupa memanggilnya **tidak memunculkan error**; dia cuma
tombol yang tetap nyala buat orang yang belum boleh menekannya.

**Lintas organisasi: dibuka di panel, DITUNDA di API — dan itu keputusan, bukan
kelupaan.** Panel punya satu pintu (`ScopesToOrganization`, dipakai kesepuluh
resource), jadi perubahannya satu berkas yang bisa diuji. Sisi API menyaring
organisasi di **~60 tempat tulis tangan** (±40 `where()`, 14 `abort_if`, 13
perbandingan `!==`) yang tersebar di 15 controller; melebarkan semuanya demi lab
kedua yang **belum ada** — produksi 23 Sep 2026: `organizations = 1`, 8 pengguna
— menukar risiko nyata (satu sunting meleset = kebocoran antar lab) dengan
manfaat nol. Kalau lab kedua mendarat, yang benar **memindahkan penyaring API ke
satu tempat dulu**, sebagai refactor tersendiri yang perilakunya dibuktikan tidak
berubah; baru sesudah itu lingkupnya dilebarkan.

**Tiap akses lintas lab WAJIB tercatat.** §35 `docs/permintaan-user-7.md`
menerima penembusan `organization_id` dengan syarat itu, karena yang ditembus
kerahasiaan antar pelanggan (ISO/IEC 17025 klausul 4.2). Pencatatnya
`App\Support\JejakLintasOrganisasi` — satu baris `audit_logs` per layar per
request (`action` = `dibaca`), dan diam total selama `organizations` cuma satu
baris. Pelebaran lingkup baru mana pun wajib memanggilnya di percabangan yang
sama, bukan di tempat terpisah: versi yang membuka tanpa mencatat tidak
menghasilkan error apa pun.

Konstantanya `User.php`, migrasi ENUM-nya
`2026_09_16_100100_tambah_role_pelanggan_dan_status_pending_ke_users.php:44`.

## Akun Mandiri (dulu "Akun Lahir dari Undangan")

**Keputusan pemilik 5 Des 2026** (menggantikan keputusan 18 Sep 2026 "tidak ada
pendaftaran mandiri, di kedua sisi"): akun boleh lahir dari pendaftaran mandiri,
tapi SELALU `status=pending` dan tidak melihat data apa pun sampai admin/super
admin memutuskannya. Undangan pelanggan tetap jalan berdampingan.

| Siapa | Akunnya lahir dari | Sebelum disetujui |
| --- | --- | --- |
| Orang lab | admin di panel/`POST /users` (aktif langsung), ATAU `POST /api/daftar` (pending, `role=teknisi`, throttle `daftar-lab` 5/jam per IP) | `POST /login` → 403 `akun_menunggu_persetujuan`; `EnsureUserHasRole` menolak non-aktif |
| Pelanggan | undangan berkode (`POST /pelanggan/v1/auth/terima-undangan`), ATAU `POST /pelanggan/v1/masuk/google` untuk email Google terverifikasi yang belum punya akun (pending, TANPA keanggotaan perusahaan, sandi acak) | 202 `menunggu_persetujuan` TANPA token; rute data menuntut `pelanggan.aktif` + `perusahaan` |

Diputus lewat `GET /api/akun-menunggu`, `POST /api/akun-menunggu/{user}/setujui`
(pelanggan: wajib `customer_id` organisasi sendiri → jadi anggota; lab: wajib `role`
dari `User::rolesAkunBaru()`) dan `/tolak` (`nonaktif`, token dicabut). Satu pintu:
`App\Services\AkunMenunggu` — transisi `UPDATE … WHERE status='pending'` (dua admin
bersamaan → yang kedua 409), `audit_logs` (`akun_didaftarkan`/`akun_disetujui`/
`akun_ditolak`, pelaku + alasan), dan kabar `AkunBaruMenunggu` (database + broadcast +
push) ke admin & super admin aktif organisasi itu. Gagal kabar/push tidak menggagalkan
pendaftaran.

**Penjaga.** `PintuDaftarMandiriTertutupTest` (nama lama dipertahankan) sekarang
menjaga: pintu lama (`/register`, `/pelanggan/v1/auth/daftar|verifikasi-email|
kirim-ulang-otp`) tetap 404; rute pendaftaran hanya `api/daftar`; dan akun pending
atau tanpa perusahaan ditolak di SETIAP rute data pelanggan (disapu dari router).
`AkunMandiriTest` dan `MasukGoogleTest` menjaga alurnya.

**Yang tidak dibangun ulang.** `POST /pelanggan/v1/auth/daftar` (pendaftaran pelanggan
berformulir dengan klaim nama perusahaan) TETAP dicabut: alasan 18 Sep (pemohon
mengaku dari PT X) masih berlaku, dan jalur Google tidak menerima klaim perusahaan
apa pun — admin yang memilih perusahaannya. Email yang punya undangan tertunda tidak
dibuatkan akun lewat Google (akun bersandi acak akan mengunci penukaran undangannya);
balasannya tetap 403 `akun_belum_terdaftar` + `ada_undangan: true`.

### Sejarah: keputusan 18 Sep 2026 (sudah diganti, dibiarkan untuk konteks)

Dulu tidak ada pendaftaran mandiri di kedua sisi; yang dicabut `POST /register`
dan `POST /pelanggan/v1/auth/daftar`, `/verifikasi-email`, `/kirim-ulang-otp`.
Alasannya: antrean persetujuan yang bisa dibanjiri siapa pun dari internet, dan
pemohon yang mengaku dari PT X lalu lolos karena admin sedang buru-buru. Keputusan
5 Des menjawab yang pertama dengan throttle + ember per IP, dan yang kedua dengan
tidak menerima klaim perusahaan sama sekali.

**Kode undangan TIDAK cukup untuk akun yang sudah ada (12 Nov 2026).** Admin lab
melihat kode polos undangannya, jadi kode hanya membuktikan "membaca email
undangan", bukan "pemilik akun". `terimaUndangan()` untuk email yang sudah punya
akun pelanggan wajib `Hash::check` sandi akun itu (ember kegagalan SATU dengan
`masuk()`), menolak organisasi lain dan status `nonaktif`/`dianonimkan`/
`pending_email` (satu method dengan `masuk()`), mencatat `audit_logs`, dan
mengabari pemilik akun. Pihak tanpa kode sah tetap hanya menerima
`undangan_tidak_berlaku`. Kode juga diklaim atomik (`klaimUndangan()`), jadi satu
kode hanya bisa ditukar sekali walau dua request datang bersamaan. Ini perubahan
perilaku `/pelanggan/v1` yang **disengaja** — pengecualian sadar atas butir 6
§Modul Pelanggan, karena yang ditutup lubang pengambilalihan akun. Jangan
melonggarkannya demi "konsultan lupa sandi" — jalannya `lupa-sandi`. Dijaga
`UndanganAkunLamaTest`; kontrak `docs/kontrak-api-pelanggan.md` §11.

**Yang SENGAJA ditinggal berdiri, jangan ikut dirapikan:**

- **Mesin OTP** (`otp_pelanggan`, `KodeOtp`). Bukan lagi untuk verifikasi email,
  tapi `lupa-sandi` dan `atur-ulang-sandi` masih memakainya — dan sesudah
  pencabutan, itu satu-satunya pintu yang menerbitkan OTP. Penjagaannya (kunci 5
  percobaan, hash, sekali pakai) ikut pindah ke `SayaDanSandiTest`.
- **Konstanta `OtpPelanggan::TUJUAN_VERIFIKASI_EMAIL`.** Nilainya tersimpan di
  baris yang mungkin masih ada; menghapus konstanta tidak menghapus barisnya.
- **Tabel `pengajuan_akun_pelanggan` beserta layar peninjauannya.** Barisnya
  bukan sekadar antrean — di situ tercatat bukti persetujuan syarat & kebijakan
  privasi, yang justru baru dikunci `restrictOnDelete` supaya tidak bisa
  terhapus (UU PDP). Antreannya memang tidak akan terisi lagi; membuang
  tabelnya demi kerapian berarti membuang bukti yang wajib disimpan.
- **Status `pending`, `pending_email`, `pending_verifikasi`.** `pending` dipakai
  lagi sejak 5 Des 2026 (akun mandiri, lihat atas). `pending_email` dan
  `pending_verifikasi` tidak dipakai akun baru, tapi baris lama bisa masih
  memakainya, dan jalur persetujuannya (`PersetujuanAkunLabTest`,
  `/admin/pengajuan-akun`) tetap harus bisa memutuskannya.

**Satu hal yang belum tertutup.** Admin membuat akun orang lab sambil mengetik
sandinya, jadi sandi awal itu diketahui admin. Belum ada mekanisme "wajib ganti
sandi saat pertama masuk". Diterima sadar, bukan kelupaan — dicatat di sini
supaya tidak ditemukan ulang sebagai temuan baru.

**Yang SUDAH ditutup 24 Sep 2026: menggantinya sendiri.** Panel `/admin` dulu
tidak punya layar profil sama sekali, jadi satu-satunya jalan ganti sandi adalah
admin lain menekan `resetPassword` (sandi barunya diketik orang lain) atau
`POST /forgot-password` lewat email — yang bergantung pada mailer produksi
benar-benar mengirim, dan 7 Sep 2026 dua percobaannya tercatat gagal karena
`MAIL_MAILER` masih `log`. Buat `super_admin` dua-duanya buntu: akunnya sengaja
tidak muncul di layar Pengguna, jadi tidak ada yang bisa mereset-kan untuknya.
Sekarang panel memakai `->profile()`; mengganti sandi sendiri **bukan** "menulis
data lab", jadi `HakTulisPanel` sengaja tidak menutupnya. Dijaga
`GantiSandiSendiriTest`.

## OCR awan (Google Cloud Vision) — aturan keras

Keputusan pemilik proyek, **23 Nov 2026**. Menggantikan larangan "foto tidak keluar
perangkat" (K-50-11) **khusus jalur ini**; jalur LLM (`WorksheetVisionExtractor`,
`EkstraktorDokumenGenerik`) dan `VISION_AKTIF=false` di produksi tidak berubah.

1. **Mesinnya Google Cloud Vision, fitur `DOCUMENT_TEXT_DETECTION`**, untuk SELURUH
   foto halaman (bukan hanya crop sel). Kelas: `App\Services\Vision\GoogleVisionOcr`
   (+ `GoogleVisionToken`); rute: `POST /api/ocr/halaman`. Ini OCR mentah (blok,
   kata, kotak, keyakinan). Bukan pengekstrak LLM: tidak ada prompt dan skema, jadi
   TIDAK ditambahkan sebagai penyedia di `WorksheetVisionExtractor`.
2. **Hanya lewat backend.** Kredensial (JSON service account, `GOOGLE_VISION_KREDENSIAL`)
   hanya di env server. Tidak boleh ada di repo mana pun, di log, di respons, atau di
   aplikasi mobile/APK.
3. **Bawaan MATI, dua gerbang, dan terpisah dari `VISION_AKTIF`.** Env
   `GOOGLE_VISION_AKTIF` (bawaan `false`) dan saklar Super Admin `ocr_cloud`
   (`FiturSaklar`, kill switch tanpa deploy). Menyalakan OCR awan tidak boleh ikut
   menyalakan jalur LLM, dan sebaliknya.
4. **Syarat menyalakannya di produksi untuk teknisi sungguhan:** pemilik lebih dulu
   memastikan kontrak pelanggan mengizinkan foto halaman yang memuat nama dan nomor
   sertifikat dikirim ke pihak ketiga, dan bahwa ISO/IEC 17025 bagian 4.2
   (kerahasiaan) tidak dilanggar. Sampai itu tertulis, kode boleh dibangun dan diuji,
   env tidak dinyalakan.
5. **Hasilnya USULAN.** Endpoint hanya mengembalikan teks mentah + koordinat. Tidak ada
   nilai sel yang diputuskan di server; sel kosong tetap kosong; tulisan tangan tidak
   pernah hijau; teknisi mengonfirmasi.
6. **Audit tanpa isi.** Tiap percobaan masuk `worksheet_extraction_logs` (waktu,
   `unit_vision`, `ukuran_gambar_byte`, `durasi_ms`, status). Gambar dan teks hasil
   TIDAK disimpan di log. Batas per lembar: `GOOGLE_VISION_MAKS_PER_SESI` (panggilan BERHASIL, dihitung dari
   log per sesi) dan `GOOGLE_VISION_MAKS_GAGAL_PER_SESI` (bawaan 3 kegagalan Google per sesi: setelah itu Google tidak
   dihubungi lagi dan klien kembali ke jalur biasa; keduanya tidak dikunci, jadi permintaan bersamaan bisa melewatinya
   sebanyak permintaan yang masih berjalan bersamaan per akun; limiter 6/menit membatasi laju, bukan kelebihan), ukuran: `GOOGLE_VISION_MAKS_BYTE`.
   Pemantauan (konfigurasi salah cepat terlihat): baris `audit_logs` `ocr_dihentikan` saat lembar mencapai batas kegagalan,
   log server (warning/error), dan `GET /api/admin/ocr-cloud` (HANYA admin terautentikasi; `GET /api/health` publik sengaja tidak memuat blok itu).
   Utang teknis: hitungan endpoint itu disaring organisasi lewat pengguna karena `worksheet_extraction_logs` belum punya
   `organization_id` (baris tanpa pengguna tidak terhitung); lihat `docs/kontrak-api.md` bagian Pemantauan.
7. **Tes tidak pernah memanggil Google** (`Http::fake`). Panggilan sungguhan pertama dan
   pengukuran akurasi hanya dengan foto uji yang disiapkan sendiri, BUKAN foto
   pelanggan. Jangan menyebut angka akurasi tanpa foto nyata berlabel manusia.
8. **Biaya:** asumsi 1 unit = 1 fitur untuk 1 gambar (`GoogleVisionOcr::UNIT_PER_GAMBAR`)
   BELUM dibuktikan. Cocokkan `SUM(unit_vision)` dengan laporan tagihan Google Cloud
   sebelum ada klaim biaya.
9. Kontrak: `docs/kontrak-api.md` (OCR awan); catatan klien: `docs/perintah-frontend-ocr-cloud.md`.
10. **Revisi formulir cetak = versi baru, berkas baru, berkas lama TETAP** (syarat pemilik, 23 Nov 2026).
    Tiap revisi mendapat nomor versi baru dan berkas geometri baru di `database/ocr-templates/` (formulir asli:
    peta + draf baru dengan `kode_dokumen` berisi revisi baru; templat cetak: `{kode}-v{N+1}.json`). Berkas versi
    lama tidak disunting dan tidak dihapus, supaya foto dari formulir lama tetap diproses dengan koordinat yang
    benar. **Pemetaan teks Google Vision ke sel dikunci per versi; tidak ada pemetaan yang dipakai lintas versi**
    (berlaku untuk pemeta tahap 2; endpoint `POST /ocr/halaman` sendiri tidak memetakan apa pun).
    Dijaga `tests/Feature/VersiTataLetakTemplatTest.php` + `tests/Fixtures/ocr/ledger-tata-letak.json` (ledger
    append-only): tata letak berubah di bawah nomor versi yang sama, versi lama hilang, versi baru belum tercatat,
    atau dua berkas berbagi kunci versi = tes merah. Cara mendaftarkan versi baru ada di kepala tes itu.
    **Versi baru belum terverifikasi sampai pemetaannya diuji pada foto nyata formulir versi itu.** Penolakan
    foto dari versi yang belum terverifikasi BELUM ditegakkan di kode (lihat laporan: bertabrakan dengan mode uji
    `OCR_FORMULIR_ASLI_UJI` yang sudah menyala di produksi); jangan mengubah perilaku itu tanpa persetujuan pemilik.

## Git Workflow
- Setiap mulai sesi kerja, jalankan `git pull origin main` dulu sebelum mengubah kode apapun.
- JANGAN commit atau push otomatis setiap habis mengubah kode. Tunggu sampai user minta eksplisit, misal: "commit dan push ya", "commit ini dong".
- Begitu diminta commit, baru jalankan urutan ini sekaligus:
  1. `git add` (file yang relevan dengan perubahan, hindari `git add -A`/`.` kalau ada file mencurigakan/besar)
  2. `git commit -m "pesan singkat sesuai perubahan yang dibuat"`
  3. `git push origin main`
- Kalau ada conflict saat pull atau push, jangan force push. Tampilkan conflict-nya ke user dan minta arahan.
- Selalu kasih tau user ringkasan file apa saja yang berubah sebelum commit.

### SATU PUSH, SATU DEPLOY — tunggu yang sebelumnya terverifikasi

**Push ke `main` = deploy ke produksi.** `.github/workflows/tes.yml` mengetuk
Deploy Hook Render begitu test hijau, dan langkah terakhirnya (`Pastiin versi
barunya beneran naik`) menunggu **25 menit** sampai `/api/health` menyajikan SHA
yang baru.

Aturannya:

1. **Tunggu deploy commit sebelumnya selesai diverifikasi sebelum push
   berikutnya.** Verifikasi = `gh run list` hijau **dan** `curl .../api/health`
   memulangkan `deploy.versi` yang cocok.
2. **Kalau ada beberapa perubahan siap, kumpulkan jadi SATU push.** Beberapa
   commit dalam satu `git push` cuma memicu satu run CI dan satu deploy — itu
   yang diinginkan, bukan dihindari.

**Kenapa ini aturan, bukan kerapian.** 19 Sep 2026: lima commit naik ke `main`
dalam ~1 jam. Waktu workflow `a9a1ed0` menunggu, Render sudah keburu membangun
`a697b0c`, jadi `a9a1ed0` **tidak pernah disajikan** dan langkah verifikasinya
merah — padahal `phpunit`-nya hijau penuh dan kodenya tidak salah sedikit pun.

Kali itu tidak ada kerusakan karena riwayatnya linear: `a697b0c` memuat isi
`a9a1ed0`. Tapi yang ditinggalkan mahal — **riwayat deploy berhenti cocok dengan
riwayat commit.** Begitu suatu saat perlu rollback, pertanyaan "versi mana yang
BENAR-BENAR pernah jalan di produksi" tidak bisa dijawab dari `git log`, dan CI
merah yang sebetulnya cuma balapan bikin orang berikutnya mengira ada kode yang
rusak. Untuk lab terakreditasi, "sertifikat ini terbit dari kode yang mana"
bukan pertanyaan opsional.

Kalau langkah `Pastiin versi barunya beneran naik` merah, **periksa dulu apakah
`phpunit`-nya hijau**. Kalau ya, hampir pasti balapan deploy — bukan kode. Cek
`deploy.versi` di `/api/health`; kalau yang live commit yang LEBIH BARU, isinya
sudah ikut naik dan tidak ada yang perlu diperbaiki selain menunggu.

## Pemilihan Model
- Subagent yang tugasnya mengumpulkan data (Explore, pencarian file, penghitungan, pembacaan mentah) jalankan dengan `model="haiku"`.
- Subagent yang tugasnya menganalisis, mereview, atau menyintesis jalankan dengan `model="sonnet"`.
- Sisakan Opus untuk thread utama dan keputusan arsitektur.

## MCP — kebijakan pemasangan & pemakaian

Sesi berikutnya akan ditawari MCP lagi, dan **setelan bawaannya justru yang
berbahaya**. Keputusan di bawah sudah diambil; jangan dibahas ulang dari nol.

### Aiven MCP — TIDAK dipasang (keputusan 19 Sep 2026)

Dua alasan, dan yang kedua yang menentukan:

1. **Tidak bisa menjalankan SQL.** Yang diberikannya cuma melihat service,
   metrik, log, dan konfigurasi. Untuk kebutuhan query yang benar-benar pernah
   muncul — sensus akun, jejak perubahan role, sertifikat hydrometer —
   `php artisan tinker --execute` dengan `DB::select()` sudah dipakai dan
   **lebih tepat**: dia menempuh konfigurasi Laravel yang sama dengan
   aplikasinya, jadi yang diperiksa memang jalur yang dijaga.
2. **Dokumentasinya sendiri menyatakan tools-nya bisa destruktif** — membuat,
   mengubah, dan menghapus service, database, serta data. Bandingkan Render MCP
   yang paling jauh bisa mengubah env var: **Aiven bisa menghapus database.**
   Database kita produksi dan berisi data pelanggan.

Kalau suatu saat tetap dipasang, dua syarat ini **keras, bukan opsional**:

- **Read-only di tingkat ORGANISASI** — Admin → Authentication → *Restrict MCP
  connections to read-only*. **Bukan** flag di sisi klien: flag klien bisa
  terlupa atau ketimpa, kebijakan organisasi tidak bisa di-override dari sana.
- **`AIVEN_ALLOW_SECRETS=false`, selalu.** Nilai `true` mengirim kredensial
  koneksi — termasuk URI dan password — ke agen, dan dokumentasinya membatasi
  itu untuk development dengan service NON-produksi.

### Render MCP — boleh, tapi baca saja

Dipakai **hanya** untuk membaca log dan metrik. **Dilarang menyetel environment
variable atau memicu deploy tanpa izin eksplisit** dari pemilik proyek, sekali
per kejadian — izin lama tidak berlaku untuk kejadian berikutnya.

Alasannya sudah terbukti di repo ini: `ARSIP_DRIVER` pernah digeser lewat
dashboard lalu ketimpa balik diam-diam oleh deploy berikutnya (1 Sep 2026, lihat
`render.yaml` §ARSIP_DRIVER), dan satu-satunya yang menangkapnya justru
`/api/health`. Env var di service ini bukan setelan yang aman diubah cepat-cepat.

### Aturan umum untuk MCP apa pun

- **Menulis ke produksi: tidak pernah**, tanpa pengecualian.
- Izin baca produksi berlaku **untuk pertanyaan yang sedang dibahas saat itu**.
  Pertanyaan baru di sesi lain: minta lagi.
- Sebelum memasang MCP baru, periksa dua hal dan laporkan ke pemilik proyek:
  apakah tools-nya bisa melakukan operasi destruktif, dan apakah pembatasannya
  bisa ditegakkan di tingkat organisasi (bukan cuma di klien).

### Akses database — siapa pegang apa

Kredensial database cuma ada di `.env` mesin kerja pemilik proyek, dan Claude
tidak pernah diberi akses langsung. Aturannya ditulis terpisah dan ikut dibaca:
urutan wajib untuk penghapusan permanen, keharusan menyebut tabel & perkiraan
jumlah baris sebelum query jalan, dan kenapa tawaran "kasih akses langsung"
ditolak.

@docs/aturan-akses-database.md

## Daftar Permintaan
- Tujuh permintaan besar dari pemilik proyek ada di `docs/permintaan-user-7.md` — itu yang jadi
  pegangan, bukan ingatan percakapan. Baca dulu sebelum mulai kerja, dan perbarui kolom Status di
  commit yang sama dengan perubahannya.
- Berkas itu juga menyimpan keputusan yang SUDAH diambil (jangan ditanya ulang), pertanyaan yang
  masih menunggu jawaban, dan jebakan yang sudah terbukti bikin salah.

## Alur Kerja Fitur Besar (vibe coding)

Dipakai buat pekerjaan sebesar "alat baru" atau modul baru — bukan buat perbaikan sebaris.
Urutannya dari pemilik proyek, disetel ke kenyataan repo ini:

1. **IDE → PRD.** Tanya dulu yang paling menentukan, baru tulis PRD-nya. Di repo ini PRD-nya
   BUKAN berkas baru: dia jadi §baru di `docs/permintaan-user-7.md` + baris di §Gelombang.
   Jangan mengarang persyaratan yang belum jelas — tulis sebagai pertanyaan bernomor di
   `docs/pertanyaan-lab-*.md`.
2. **Tech stack.** Sudah dipatok: Laravel + MySQL + Filament (API), Flutter + Riverpod (mobile).
   Yang masih perlu diputuskan cuma *di mana* kode barunya duduk — dan jawabannya hampir selalu
   "ikut pola alat yang sudah ada", bukan lapisan baru.
3. **Arsitektur.** Sebutkan berkas yang akan dibuat/diubah SEBELUM mengetik. Ini mengikat, bukan
   kebiasaan: §12 spesifikasi permintaan 7 memintanya eksplisit.
4. **Database.** Kolom baru itu pilihan TERAKHIR. Empat alat terakhir mendarat dengan **nol kolom
   baru** di `raw_measurements` — sumbu `peran_sensor`/`sensor_ke`/`tahap` yang sudah ada hampir
   selalu cukup, dan blok tingkat-sesi masuk `spesifikasi_alat`.
5. **Satu fitur satu waktu.** Jangan menyentuh kode yang tidak diminta.
6. **Review.** Jalankan `[[sidik-code-reviewer]]`; untuk angka `[[sidik-kalkulasi-presisi]]`.
7. **Test.** Gate-nya di `[[sidik-test-verifier]]`. Untuk alat baru, yang mengikat: tiap komponen
   budget diadu ke master, bukan cuma U95 akhirnya.
8. **Debug.** Cari akar sebabnya, jangan menebak. **Sebelum menyalahkan perubahan sendiri,
   bandingkan ke baseline** (`git stash` lalu jalankan test yang sama) — kegagalan yang muncul
   belum tentu milikmu.
9. **Deploy.** `render.yaml` + `docs/CHECKLIST-DEPLOY-VPS.md`. Key baru wajib ikut ke
   `.env.example` DAN blueprint.
10. **Refactor.** Perilaku tidak boleh berubah. `vendor/bin/pint` **cuma pada berkas yang kamu
    sentuh** — dijalankan pada direktori, dia merapikan berkas lain dan mengotori diff.
11. **Dokumentasi.** Alat/modul baru belum selesai sebelum ada `docs/perintah-frontend-*.md` yang
    berdiri sendiri.

## Aturan yang Lahir dari Kesalahan Nyata

Ditulis di sini karena keempatnya **tidak menghasilkan error** waktu dilanggar:

- **Master lab ditiru, bukan dibetulkan diam-diam.** Kejanggalan metode → tiru + angkat sebagai
  pertanyaan lab. Kerusakan salin-tempel (rujukan meleset, tautan luar `[n]` ke workbook lain) →
  hitung benar + tulis selisihnya. `IFERROR(…,"")` yang bikin sel kosong dibaca nol → **jangan
  pernah** ditiru; blokir titiknya dengan alasan yang kebaca.
- **Jangan percaya bacaan tabel yang terpotong.** Tabel lampiran akreditasi barisnya menyambung
  dengan kolom kosong. Membacanya sebagian pernah melahirkan peringatan sesi yang salah — dan
  peringatan palsu melatih admin menekan "setujui tetap" tanpa membaca.
- **Daftar nama alat di `EquipmentFactory` wajib tidak memuat nama yang punya profil.** Kalau
  memuat, fixture acak mendarat di lembar alat itu dan yang merah adalah test yang tidak
  berhubungan, bergantian tiap jalan.
- **Alat baru WAJIB lahir bareng jalur hitung ulangnya** (`App\Support\*Mentah`, disambung ke
  `CalibrationValidator` DAN `HitungUlangSesi`). Pola ini sudah menggigit tujuh kali.
- **Seeder tidak boleh menimpa baris yang sudah maju.** 26 seeder menanam sesi contohnya lewat
  `CalibrationSession::updateOrCreate(['organization_id','nomor_sesi'], [… 'status' =>
  STATUS_MENUNGGU_APPROVAL …])`. Di produksi 18 Sep 2026 `db:seed` memundurkan enam sesi yang
  sudah **disetujui** kembali ke `menunggu_approval`; `reviewed_by`/`reviewed_at` tidak ikut
  ditulis jadi tertinggal, dan karena `SapuSertifikatTertunda` cuma menyapu sesi `disetujui`,
  enam sertifikatnya berhenti selamanya di `menunggu_generate` sambil memegang nomor resmi
  `CAL/2026/09/0011`–`0017`. Sekarang ditahan di `CalibrationSession::booted()` — kolom `status`
  saja yang ditolak, sisanya tetap tersimpan, dan percobaannya masuk log. Dijaga
  `SesiDisetujuiTidakBisaDimundurkanTest`. **Nasib keenam baris & tujuh nomor itu belum
  diputuskan** — itu tulis ke produksi, urutannya di `docs/aturan-akses-database.md` butir 4.
- **Hasil OCR tidak diubah agar cocok dengan templat, rentang, atau pola angka** (keputusan pemilik,
  23 Nov 2026). `NormalisasiAngka` hanya MENERIMA teks yang sudah berupa angka murni atau MENOLAK (sel
  ragu, nilai kosong, `teks_mentah` tersimpan apa adanya). Tidak ada penggantian huruf/simbol ke digit
  (`O`→0, `S`→5, `|`→1: garis tabel pernah jadi angka 1), tidak ada pemilihan titik/koma lewat rentang
  atau jumlah desimal templat ("1,413" ambigu = ditolak), tidak ada pembuangan spasi di tengah angka atau
  pemisah ribuan. Validasi hanya boleh menolak atau menandai; rentang/format hanya untuk menolak.
  Dijaga `NormalisasiAngkaTest`, `ValidasiSelTanpaKoreksiTest` (masukan acak), dan
  `WorksheetScanTest::test_huruf_di_sel_angka_tidak_diganti_jadi_digit_dan_selnya_merah`.
  `NormalisasiJam` (sel jam Autoklaf) juga tidak mengubah apa pun: bacaan yang hanya berisi digit dan `:`
  diterima APA ADANYA (kuning, dikonfirmasi teknisi); huruf, pemisah lain, sisipan titik dua, detik/nol
  tambahan dicabut. Format jam di kertas (empat kelompok) tetap ditanyakan ke pemilik lab:
  `docs/pertanyaan-lab-autoklaf-format-jam.md`; format final baru boleh diketatkan setelah jawabannya dicatat.

Playbook lengkapnya: `[[sidik-alat-baru-dari-master]]`.

## Cara kerja agen di repo ini

- Setiap perubahan OCR wajib punya cara verifikasi yang bisa diukur: tes otomatis, perintah evaluasi, atau uji
  pembanding. Jangan menyatakan selesai tanpa itu.
- Kriteria selesai harus bisa diperiksa: semua tes lulus, dan batas percobaan ditulis di awal (3 percobaan
  gagal, lalu berhenti dan lapor). Metrik "hijau palsu" ditulis **"belum terukur"** sampai ada set uji berlabel
  manusia; jangan menulis "nol" tanpa set itu.
- Tinjauan kedua oleh agen lain dengan konteks baru dilakukan untuk perubahan yang menyentuh perhitungan atau
  OCR. Jalankan `sidik-code-reviewer` sekali sebelum commit.
- Jangan menjadwalkan atau menjalankan loop yang menyentuh server produksi, database, Render (env/deploy), atau
  billing Google tanpa persetujuan pemilik. Pemantauan CI (`gh run watch`, maks 10 menit) tetap boleh.
- Kalau hasil tidak memenuhi standar, catat perbaikan sebagai aturan, tes, atau fixture di repo, bukan hanya
  memperbaiki satu kasus.
- **Format kode (`pint`) HANYA pada berkas yang disentuh**, ditulis satu per satu: `vendor/bin/pint <berkas> <berkas>`.
  JANGAN pernah pada direktori (`app`, `tests`, dst.): `pint` merapikan berkas orang lain dan mengotori diff
  (23 Nov 2026 satu docblock di `CategoryController.php` ikut berubah). Aturan ini sudah ada di §Perintah dan §Alur Kerja
  butir 10; dilanggar karena terburu-buru, bukan karena tidak tertulis.
- **Mengembalikan berkas yang berubah tanpa sengaja:** (1) periksa dulu `git diff HEAD -- <berkas>`: kalau ada selisih yang
  BUKAN format (kode, komentar, isi), berkas itu punya pekerjaan lain, jangan ditimpa; (2) simpan salinannya (mis. ke scratchpad)
  sebelum menimpa; (3) hook format otomatis memformat ulang berkas `*.php` yang diubah lewat tool Edit, jadi mengembalikan
  lewat Edit sia-sia: pulihkan dengan `git show HEAD:<berkas> > <berkas>` (lewat shell, tidak memicu hook), lalu pastikan
  `git status` berkas itu bersih. Catat berkas apa saja yang tersentuh di laporan.

## Instruksi Compaction
Saat konteks dipadatkan, pertahankan hal berikut:
- Penunjuk ke `docs/permintaan-user-7.md` beserta permintaan mana yang sedang dikerjakan.
- Nama branch yang sedang dipakai dan file yang sudah diubah tapi belum di-commit.
- Keputusan teknis yang sudah diambil beserta alasannya, bukan proses perdebatannya.
- Status verifikasi: perintah test/tinker yang sudah dijalankan di MySQL berikut hasilnya.
- Blocker yang belum selesai dan langkah berikutnya.
- Untuk pekerjaan alat baru: varian master mana yang sudah dibuktikan cocok, dan penyimpangan
  master mana yang sudah diangkat jadi pertanyaan lab bernomor.
Boleh dibuang: isi file yang sudah dibaca utuh, output test yang sudah hijau, dan eksplorasi yang tidak jadi dipakai.
