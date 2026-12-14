# Tujuh permintaan pemilik proyek — daftar resmi

**Kenapa berkas ini ada.** Tujuh permintaan ini cuma pernah hidup di percakapan. Percakapan
dipadatkan, container sesi direklaim, sesi baru mulai dari nol — dan waktu itu terjadi, yang
hilang bukan cuma detailnya, tapi *mana yang sudah dikerjakan dan mana yang belum*. Sekali itu
terjadi dan akibatnya nyata: pemilik proyek mengunduh APK jam 02:48 lalu mencari permintaan 1
dan 5 di layar, padahal dua-duanya belum pernah dibangun sebaris pun.

Jadi berkas ini yang jadi pegangan, bukan ingatan. **Perbarui kolom Status tiap kali ada yang
berubah**, di commit yang sama dengan perubahannya.

Urutan di bawah = urutan yang ditulis pemilik proyek, BUKAN urutan pengerjaan. Urutan
pengerjaan ada di §Gelombang.

---

## 1. Pilih alat berjenjang + kelola daftar alat

Waktu teknisi mau mulai, alatnya banyak. Jadi dibuat berjenjang: **pilih jenis dulu**
(mis. Suhu), lalu **alat-alat di dalamnya** yang muncul (mis. `Temperature Indicator tanpa
Sensor`, `Temperatur Indikator dengan Sensor`). Begitu alatnya dipilih, **sistem sendiri yang
tahu lembar kerjanya yang mana** — teknisi tidak memilih lembar.

Dua hal lagi yang menempel di permintaan ini:

- **Daftar alat tersaring ke lembar kerjanya** — ✅ **BERES di server** (26 Agt 2026):
  `GET /api/equipments?profil=<kode>`. Sebelumnya penyaringnya cuma `?category=`, dan kategori
  jauh lebih kasar: "Suhu dan Kelembapan" memuat **11 jenis alat** yang memetakan ke **tujuh**
  lembar berbeda, jadi lembar TITS ikut menyodorkan Oven, Bath, Inkubator, Furnace, Refrigerator,
  dan TIDS. **Sisi mobile masih harus memanggil parameternya** — tanpa itu perilakunya tetap
  seperti sebelumnya.
- **Admin bisa mengedit nama-nama alat itu** — bebas menamai apa saja untuk daftar pilih alat.
- **Kalau alatnya tidak ada di daftar, teknisi bisa menambahkan nama alat itu sendiri,
  TANPA harus minta ke admin.** Ini dipertegas pemilik proyek: langsung bisa dipakai, tidak
  menunggu persetujuan.

> **Bahaya yang menempel di sini — jangan dihapus dari catatan.** Nama alat baru tidak punya
> baris CMC. Yang menentukan angka ketidakpastian di sertifikat adalah pencocokan titik ukur ke
> baris CMC; baris tanpa rentang tidak akan pernah cocok, sesinya jatuh ke jalur generik, dan
> **U yang terbit lebih kecil daripada yang diakreditasi — tanpa satu pun error.** Teknisi tetap
> harus bisa kerja (itu yang diminta); yang tidak boleh adalah angkanya terbit seolah-olah
> terakreditasi. Sesi seperti itu wajib menandai dirinya sendiri.

## 2. Lokasi kalibrasi: Inlab vs Insitu

- **Inlab** → dipilih dari ruangan lab PT Sidik yang terdaftar (nama ruangannya didaftarkan
  pemilik proyek).
- **Insitu** → di luar, dan **di bawahnya ada kolom teks bebas** untuk nama perusahaan/tempatnya.

Berlaku di **semua** lembar kerja, bukan cuma sebagian.

## 3. Cabut UI pindai lembar kerja

Hilangkan UI "pindai lembar kerja" dari semua lembar kerja — **untuk sekarang**. Bukan selamanya:
permintaan 7 akan membangunnya lagi.

## 4. Layar Draf tersendiri

Layar khusus draf, seperti perpustakaan: **dikelompokkan per alat**, ada namanya, ada kapan
disimpannya. Gampang dicari, rapi.

> **14 Okt 2026 — draft Autoklaf tidak lagi dobel (sisi server).** Lembar Autoklaf cuma punya
> `POST /calibrations/autoclave`, dan itu selalu membuat sesi baru: draft yang dibuka lagi lalu
> disimpan muncul dua kali di layar Draf. Sekarang ada `PUT /calibrations/autoclave/{id}`
> (`CalibrationController::perbaruiAutoclave`) — body sama dengan POST, sesi yang sama yang
> diperbarui, penjaga identik `PUT /calibrations/{id}` (pemilik/admin, `disetujui` 422, koreksi
> admin wajib alasan). Tambahan review: sesi `menunggu_approval` tidak bisa balik jadi draft
> (422; `perlu_revisi` → draft tetap boleh), sunting admin atas sesi antre tidak menggeser
> `submitted_at`, kiriman tanpa bacaan untuk lembar berisi ditolak (422, tidak ada yang dihapus),
> field admin dari teknisi dibuang di POST & PUT Autoklaf, dan draft tanpa `set_point` tersimpan
> (dulu 500 di `AutoclaveInputBuilder`; set point kosong disimpan null, tidak dikarang).
> Kontrak: `docs/kontrak-api.md` §4. Dijaga `AutoclaveUpdateTest` (21 test). **Live 15 Okt 2026**
> (PR #235, `56668b1`). Sisi mobile sudah: `_kirimMatriks` memanggil PUT kalau draft-nya sudah
> punya id (mobile PR #205, rilis 1.0.695). Gate MySQL penuh untuk `56668b1` sedang berjalan
> (15 Okt). Handoff: `docs/perintah-frontend-autoclave.md` §8. Celah yang sengaja belum ditutup: sesi lama tanpa `lembar` (koreksi admin
> tak terdeteksi) dan kabar admin berulang tiap sesi antre disimpan ulang.
>
> **15 Okt 2026 — draft revisi menyimpan catatan admin (sisi server, branch
> `fix/catatan-revisi-draf`, di-merge 15 Okt 2026).** Dulu `PUT /calibrations/{id}` dan
> `PUT /calibrations/autoclave/{id}` mengosongkan `catatan_revisi` & `revisi_field` di tiap
> simpan, termasuk Simpan Draf atas lembar `perlu_revisi`. Sekarang (keputusan pemilik proyek)
> keduanya dikosongkan hanya saat lembar dikirim (`menunggu_approval`); draft yang membawa
> catatan tetap membawanya. Rincian: `docs/BACA-DULU-BACKEND.md` entri 15 Okt. Sisi mobile
> (menampilkan catatan di draft): branch mobile `fix/draf-sinkron-saran`.

## 5. TITS & TIDS satu pintu

Khusus Temperatur Indikator **tanpa sensor** dan **dengan sensor**: sebelum masuk ke lembarnya,
muncul **dua pilihan** — tanpa sensor / dengan sensor.

**Pilihan itu logika utamanya.** Semua isi lembar kerjanya mengikuti apa yang dipilih, dan harus
konsisten: kalau dipilih "dengan sensor", seluruhnya versi dengan sensor; begitu juga sebaliknya.

## 6. Lembar kerja ikut tiga PDF resmi

Tampilan, cara pakai, dan animasi lembar kerja mengikuti tiga PDF yang dikirim:

| Dokumen | Berkas |
|---|---|
| TITS | `SIDIK-FM-CAL-0505 Rev.3` |
| Enclosure | `SIDIK-FM-CAL-0504 Rev.3` |
| TIDS | `SIDIK-FM-CAL-0506 Rev.4` |

## 7. Scan Tabel (kamera + OCR)

Spesifikasi lengkap dari pemilik proyek, perkiraannya sendiri ~14,5 hari kerja: OCR di HP +
AI cloud, tabel staging `ocr_scans` / `ocr_scan_cells`, layar review per sel.

**§12 spesifikasi itu mengikat:** *"Tunjukkan rencana file yang akan dibuat/diubah lebih dulu,
tunggu saya setujui, baru eksekusi."* Dan: *"Bahasa komentar kode dan pesan commit:
Bahasa Indonesia."*

> **Temuan yang mengubah ukurannya:** sebagian besar spec ini **sudah terbangun dengan nama
> lain** — `worksheet_scans` / `worksheet_scan_cells`, ML Kit di HP, `WorksheetVisionExtractor`,
> `pindai_review_screen.dart`, `ValidasiSel.php`, pipeline 7 tahap. Membuat tabel `ocr_scans`
> baru berarti dua tabel staging yang saling menyaingi selamanya. Petakan dulu, jangan
> membangun ulang.

> **Susulan 2 Sep 2026 — perintah "model pembaca sel buatan sendiri" BERHENTI di Gerbang 0.**
> Perintah itu minta mengganti `MlKitPembacaSel`. Ditelusuri, komponen itu **tidak pernah
> dipanggil aplikasi**: tombol `PINDAI LEMBAR KERJA` dicabut permanen 26 Agt 2026, dan
> `JalankanPindai` cuma diinstansiasi di test. Jadi M0 "selamatkan dataset" mengumpulkan **nol
> crop** — koreksi teknisi tidak punya pemanggil. Rantai buktinya, plus rekomendasi penggantinya
> (perekam ground truth di jalur `FOTO TABEL INI` yang hidup — satu berkas HP + satu perintah
> artisan, bukan 22 hari model), ada di **`docs/temuan-gerbang0-ocr-model-lokal.md`**.
> **SELESAI 2 Sep 2026.** Disetujui lalu dikerjakan: perekam tebakan mesin tersambung di
> **keenam** jalur kamera (titik × Repeat, grid Enclosure, matriks Autoklaf, pasangan
> standar/UUT, keterulangan Timbangan, Timer/Stopwatch), plus `ocr:akurasi-kamera` yang
> membaca tiga sumber (`raw_measurements`, `hasil_autoclave`, `spesifikasi_alat`).
> Kontraknya di `docs/kontrak-api.md` §"TEBAKAN MESIN per sel". Empat keputusan yang
> tersisa cuma bisa dijawab lab — `docs/pertanyaan-lab-akurasi-kamera.md`.

---

## 8. Revisi jangan menghapus satu tabel penuh

Ditambahkan pemilik proyek 26 Agt 2026, sesudah menolak satu sesi Inkubator:

> *"misal kalo ada bagian yang di revisi itu jangan di hapus full satu table tapi kasih aja
> misal bagian yang merah atau gimana lah intinya jangan asal hapus... perhatikan logic nya
> serta ui nya"*

Dua bagian, dan **dugaan awal saya soal bagian A keliru** — dicatat di sini supaya tidak
diulang: `terapkanPembacaan()` di HP **sudah ada, sudah dipanggil**
(`lembar_kerja_screen.dart:411`), mencocokkan per nilai titik ukur, tidak menimpa sel yang
sudah diketik, dan bertest penuh. Untuk **sepuluh lembar bertabel datar** pemulihan revisi
sudah jalan sejak lama. Yang benar-benar bolong jauh lebih sempit.

| | Isi | Status |
|---|---|---|
| **A** | Sesi yang dikembalikan pulang dengan isinya utuh | **grid Enclosure ditutup** — lihat di bawah |
| **B** | Yang salah ditandai per SEL, bukan per tabel | **jalan** — `KodeSelRevisi` + `TandaSel.revisi` |

**A — yang bolong cuma grid Enclosure.** Lembar Enclosure tidak punya kolom
`pembacaan`/`suhu` yang dicari jalur datar; angkanya duduk di sel *(set point, sensor ke-N,
repeat ke-M)*, dan yang membedakan satu baris dari yang lain justru `sensor_ke`. Barisnya
**tersimpan lengkap sejak ingest** — yang hilang cuma jalan pulangnya:
`CalibrationResource` tidak pernah mengirim `sensor_ke`, `peran_sensor`, maupun `channel`.
Akibatnya teknisi yang lembarnya dikembalikan mengetik ulang 9 termokopel × 5 repeat × tiap
set point — **180 sel** untuk sesi Inkubator 4 set point, termasuk angka yang sudah benar.

**B — mekanismenya sudah ada, tinggal sumbernya.** Penanda sel kuning
(`selRendahKeyakinan` + `kunciSel`) sudah dipakai jalur OCR sejak lama. Yang ditambah cuma
himpunan sejajar yang diisi dari kode sel di `revisi_field`, plus warna kedua
(`TandaSel.revisi`, merah) yang menang atas kuning: yang satu tebakan mesin, yang satu
keputusan orang yang akan menandatangani sertifikatnya.

Bentuk kodenya `sel:<tahap>:<titik_ukur>:<kolom>:<pembacaan_ke>` — muat di `max:64` yang
sudah berlaku, jadi **tidak ada migrasi**.

---

## 9. Sesi Enclosure harus bisa bersertifikat, dan layarnya berhenti berisik

Pemeriksaan 26 Agt 2026 (31 dugaan diuji, 11 terkonfirmasi) atas sesi Inkubator yang ditolak
pemilik lab. 25 baris "Butuh konfirmasi" di layar itu **satu sebab plus kebisingan**.

| Kode | Isi | Status |
|---|---|---|
| **A** | Nggak ada satu pun jalan mengisi kalibrator sesi Enclosure | **BERES** — server menurunkannya dari baris yang dicentang |
| **B** | Simpan sebagian menghapus `standard_id` & `tanggal_terima` senyap | **BERES** — dua-duanya cuma ditulis kalau dikirim |
| **C** | Pencarian standar nggak disaring per lab | **BERES SELURUHNYA** (27 Agt 2026) — 13 tempat, dijaga `StandarTidakBocorAntarLabTest` yang daftarnya dari registry |
| **D** | Baris Suhu Ruang diadu ke rentang chamber — 20 palsu/sesi | **BERES** — pitanya sendiri, 5–45 °C |
| **E** | Pesan "titik tidak terhitung" menebak tiga sebab | **BERES** — sebabnya ditanya ke profil |
| **F** | TITS Measure: 25 tuduhan salah ketik per sesi | **BERES** — TITS nggak diadu ke `equipments.resolusi` |
| **G** | Peringatan grid nggak nyebut baris mana | **BERES** — perannya ikut di label |
| **H** | Komentar "6 dari 17 lembar tanpa vonis" (sebenarnya 12) | **BERES** (27 Agt 2026) — daftarnya dibuang, bukan dipanjangin; sekarang 15 dari 20, dan dijaga sapuan registry |

### Yang TIDAK diubah, dan kenapa

- **`equipments.resolusi` TITS tetap `0,1`.** Angka itu kecetak di sertifikat dan ikut ngitung
  budget ketidakpastian (`Z21`); menggesernya ke `0,01` menggeser U95 yang sekarang cocok dengan
  Excel lab sampai digit terakhir. Yang dimatikan pemeriksanya, bukan datanya.
- **Toleransi Enclosure tetap NULL.** Master enclosure memang nggak punya batas keberterimaan.
  Sudah dibuktikan nggak memblokir apa pun: sesi Oven `2406.25.AI` bertoleransi NULL menghasilkan
  3 titik terhitung.
- **Baris Victor 14+ tetap tercetak** sebagai baris tidak terdaftar.

### ~~C di 12 profil lain~~ — SUDAH BERES (27 Agt 2026)

Polanya (`Standard::query()->whereNull('parameter_kondisi')` tanpa saringan organisasi) sudah
ditutup di **ketiga belas** tempatnya: Refractometer, Spectrophotometer, Viscometer, Gas
Detector, TITS, TIDS, Conductivity, DO, Chlorine, Autoclave, Turbidimeter, `EnclosureProfileBase`,
`LembarKerjaTemplate` (×2), dan pintu bersamanya `CalibrationProfile::masterStandarTertaut()`.

Dijaga `StandarTidakBocorAntarLabTest` + `BatasAntarLabTest` — 41 test, dan daftar profilnya
**diambil dari registry, bukan ditulis tangan**, jadi profil ke-18 ikut kesapu tanpa ada yang
perlu ingat menambahkannya. Itu yang bikin perbaikan ini nggak balik lagi: polanya dulu menyebar
justru karena disalin satu-satu.

### ~~H · Komentar "lembar tanpa vonis"~~ — BERES 27 Agt 2026

Butir ini ditulis sebagai "6 dari 17 (sebenarnya 12)". Waktu ditelusuri, **dua-duanya
sudah basi**: hari ini registry punya 20 profil dan **15** di antaranya
`punyaToleransi() === false`. Angkanya bergerak tiap kali lembar baru mendarat — tiga alat
suhu terakhir menggesernya 12 → 15 sendirian.

| Yang dicek | Hasil |
|---|---|
| Bunyi komentarnya di `CalibrationValidator` | "kelima Enclosure, TITS, Autoklaf, DO, Gas Detector, Conductivity, Spectro" → **11 nama** |
| Kebenarannya hari ini | **15** lembar (11 itu + TIDS + Thermocouple + Termometer Gelas + Thermohygro) |
| Kodenya sendiri | **nggak pernah salah** — dia nanya `punyaToleransi()`, bukan daftar |
| Test yang menjaganya | cuma `test_sebab_yang_disebut_beneran_berlaku`, dan itu **satu lembar** (Inkubator) |

Jadi ini nggak pernah jadi bug perilaku. Yang bolong: prosa yang basi di sebelah kode yang
benar, plus klaim luas yang cuma dibuktikan di satu lembar.

**Yang dikerjakan — daftarnya dibuang, bukan dipanjangin.** Menulis ulang "15 lembar" cuma
memindahkan tanggal kebasiannya ke lembar ke-21. Komentarnya sekarang menyebut PREDIKATNYA
(`punyaToleransi() === false`) plus satu baris yang beneran bisa dijalankan buat
menghitungnya, dan cerita kebasiannya ditinggal sebagai alasan kenapa nggak boleh ada
daftar di situ lagi. Nol baris non-komentar berubah di `CalibrationValidator.php`.

**Penjaganya diperluas dari 1 lembar ke 15, daftarnya dari registry.**
`test_sebab_toleransi_disaring_dari_registry_bukan_daftar_tulis_tangan` menyapu tiap sesi
ter-seed dan menurunkan harapannya dari `punyaToleransi()` profil sesi itu — jadi lembar
ke-21 ikut kesapu tanpa ada yang perlu ingat. Dijaga dua arah: cabut `if`-nya → Conductivity
merah; hapus sebabnya total → pH merah.

Cakupannya apa adanya: **10 dari 15** lembar tanpa vonis punya sesi contoh buat diadu. TIDS,
Furnace, Bath, dan Refrigerator belum punya sesi sama sekali; Autoklaf punya sesi tapi nol
pembacaan mentah, jadi pesannya nggak pernah lahir. Kelima itu ditulis di docblock test-nya,
bukan didiamkan.

### ~~Rentang inkubator 30–300 °C~~ — HANTU, ditelusuri 27 Agt 2026

Butir ini berbunyi *"perlu dicek ke spesifikasi unit fisiknya — angka itu lebih mirip oven"*.
Dugaan itu benar: **angkanya memang punya oven.** Yang salah alamatnya.

| Yang dicek | Hasil |
|---|---|
| `equipments` inkubator | INCUCELL LSIS-B2Y/IC 55 → **15–100 °C** |
| Riwayat `EnclosureSeeder` | `range_min => 15` sejak commit `0247205` yang menambahkannya; `git log -S "'range_min' => 30, 'range_max' => 300"` **nol hasil** |
| Pemilik angka 30–300 | `Oven Memmert UN55` (alat #4) dari `DemoDataSeeder` — **nol sesi kalibrasi** |
| Sesi Inkubator yang ditolak (`2405.03.AV`) | pakai alat #19, jadi rentang 15–100; dan **nol baris `suhu_ruang`** |

Jadi kekhawatiran aslinya — "rentang ukur ikut tercetak" — nggak pernah berlaku: nggak ada
sertifikat yang pernah mencetak 30–300 sebagai rentang inkubator.

**Asal-usulnya komentar ilustrasi yang kebaca sebagai data.**
`CalibrationValidator` menjelaskan bug D dengan tabel contoh jenis chamber (`Inkubator 30–300`,
`Furnace 300–1000`, `Refrigerator −20–10`) buat menunjukkan cara gagalnya. Ketiganya hipotetis;
`EnclosureSeeder` cuma menyemai dua alat, dan **25 °C masuk rentang dua-duanya**. Komentarnya
sekarang menyatakan itu eksplisit supaya nggak kebaca ulang sebagai data.

Yang TIDAK berubah: perbaikan D tetap benar. Mengadu suhu ruang ke rentang ukur chamber itu
penggaris yang salah terlepas dari angkanya, dan dia mulai menyala di hari lab mendaftarkan
furnace atau refrigerator — dua-duanya pekerjaan enclosure biasa. Yang dikoreksi cuma klaim
bahwa kebakarannya sudah menyala hari ini.

> **Batas bukti ini.** Semuanya dari database dev yang ter-seed. Kalau di produksi ada alat
> inkubator yang rentangnya beneran 30–300, itu baris data yang perlu dibetulkan di sana — dan
> nggak akan kelihatan dari sini.

---

## 10. Alat baru bisa didaftarkan dari lembar kerja

Pemilik proyek, 26 Agt 2026, sambil menunjukkan lembar **Bath** yang kotak "Pilih alat"-nya
berbunyi *"Belum ada alat."*:

> *"kalo semisal nya belum ada alat maka bisa langsung dari situ teknisi bikin sendiri…
> volume dan Calibration Methode itu nanti di isi nya manual… kalo udah pernah di daftarkan
> alat nya maka bakal ke isi otomatis"*

| Isi | Status |
|---|---|
| Lembar tanpa alat = jalan buntu | **BERES** — tombol "Alat baru", kategori & jenis sudah terisi dari lembar |
| `calibration_method_id` cuma bisa diisi admin | **BERES** — pindah jadi hak teknisi |
| Volume enclosure | sudah manual sejak awal — dihitung dari P×L×T / π·r²·t yang diketik teknisi |

**Kenapa buntunya lahir.** Dropdown "Pilih alat" disaring ke lembar yang lagi dibuka (26 Agt,
permintaan sebelumnya) — dan saringan itu benar: sebelum ada, teknisi yang membuka lembar
Refrigerator disodori SELURUH alat lab, dan salah pilih di situ tidak menghasilkan error di mana
pun. Sesinya tersimpan, lalu dihitung pakai aturan alat lain. **Yang ditambah jalan keluarnya,
bukan saringannya yang dilepas.**

Kategori & nama kemampuan dikirim **server** (`alat_baru` di bentuk lembar), bukan dipetakan di
HP: nama kemampuan itu satu-satunya kunci yang dipakai registry buat memilih profil, dan daftar
tandingan di sisi HP pasti ketinggalan begitu alat baru masuk. Alat yang jenisnya meleset satu
huruf jatuh ke form generik — persis masalah yang saringan tadi mau cegah.

### Urutan lembar suhu

Diperiksa kedelapan lembar kategori suhu. Yang benar-benar beda dan aman diseragamkan **satu**:
**TITS menaruh dua kotak tanggal di paling atas** sementara tujuh lembar lain menaruhnya di
bawah blok identitas. Sudah disamakan.

Urutan bagian: **SUDAH diseragamkan** (26 Agt 2026, atas keputusan pemilik lab).

Pola bersama tujuh belas lembar: `identitas_alat` > blok pemilik & lokasi > `usage_check` >
...pengukuran... > `penutup`. Dua yang dulu melenceng:

- **TIDS** naruh kotak dryblock SEBELUM blok `Standard used:`, ngikut `SIDIK-FM-CAL-0506 Rev.4`
  dibaca dari atas — satu-satunya dari tujuh belas yang `usage_check`-nya nggak di posisi ketiga.
- **Autoclave** membuka dengan `informasi_umum` + `kondisi_lokasi` lalu `identitas_alat` di urutan
  ketiga, dan blok standarnya nongol SESUDAH tabel hasil — jadi satu-satunya lembar yang nanya
  "standar mana yang dipakai" sesudah angkanya terlanjur diketik.

Yang **TIDAK** ikut berubah, dan ini yang bikin keputusannya aman buat lab terakreditasi:

- **Kertasnya.** Formulir terkendalinya nggak disentuh sama sekali.
- **Lembar cetak buat dipindai.** Jalur cetak punya definisinya sendiri (`bentukPindaiFoto()` +
  template OCR) dan nggak baca urutan array `bagian`. Yang digeser cuma urutan baca di LAYAR.
- **Isi tiap bagian.** Yang dipindah blok utuh; nggak ada field yang pindah rumah. Autoclave tetap
  punya DUA blok konteks karena di kertasnya General Information emang dua blok — maksa jadi satu
  bakal mengubah isi formulir, bukan cuma urutannya.

Dijaga `SemuaProfilLembarKerjaTest::test_urutan_bagian_seragam_di_semua_lembar()` — sapuan
registry, jadi profil ke-18 ikut kena tanpa ada yang perlu ingat. Dibuktikan menggigit: dengan
urutan lama, dua profil itu persis yang merah.

**TIDS masih menaruh 19 field di `identitas_alat`** (tujuh lembar lain: 10) — kondisi lingkungan,
lokasi, dan metode ikut di blok itu. Itu soal ISI bagian, bukan urutan, dan belum diseragamkan.

## 11. Tiga alat suhu baru — Thermocouple, Termometer Gelas, Thermohygrometer

Ditambahkan pemilik proyek 26 Agt 2026 bersama tiga workbook master ber-password:

> *"ada 3 alat itu parhatikan buat kanyak biasa nya serta olah data nya … sekrang
> buatkan bagian backendnya dulu dan juga tolong itu bagian kemera nya juga harus
> bisa juga"*

| | Isi | Status |
|---|---|---|
| **A** | Backend tiga alat (profil, lembar kerja, jalur simpan) | **BERES** — alat ke-18, 19, 20 |
| **B** | Olah data (koreksi + budget U95) sesuai master | **BERES** — cocok sampai digit terakhir, dijaga `Suhu3AlatMasterTest` |
| **C** | Bagian kamera (pindai lembar kerja) | **BERES 27 Agt 2026** — tombol `FOTO TABEL INI` ketiga lembar dulu selalu pulang nol sel; lihat §12 |
| **D** | Excel → CSV | **BERES** — 43 sheet di `sidik-calibration-mobile/Project-PT-Sidik/suhu CSV` |
| **E** | Sisi mobile (layar lembar kerja) | **BERES** (26–27 Agt 2026) — baris ini sempat basi, lihat §Gelombang G7 yang sudah mencatatnya selesai: layar tabel pasangan (mobile#108), golden ketiga lembar (mobile#111), dua deret dipecah di layar detail (mobile#112), tiga field sesi kebaca admin (mobile#113) |

**Ketiganya baris lampiran akreditasi LK-285-IDN yang selama ini kosong:** no. 5
Thermocouple, no. 4 Termometer Gelas, no. 11 Thermohygrometer. Baris CMC-nya
sudah ter-seed sejak dulu — yang belum ada cuma profil & mesin hitungnya.

### Bentuk lembarnya BEDA dari 17 alat sebelumnya

Ketiganya membaca **dua deret per titik** — probe standar dan UUT dicelup
bersamaan lalu dibaca bergantian tiap 10 detik. Jadi nilai standar itu **data
sesi**, bukan konstanta dari master `standards` seperti buffer pH 4,01. Jalur
datar `measurements[i].pembacaan` cuma punya tempat buat satu deret, jadi
ketiganya lewat jalur sendiri (`butuhPasanganStandarUut()` →
`susunPasanganStandarUut()`), memakai sumbu `peran_sensor` yang sudah ada sejak
Enclosure. **Nol kolom baru di `raw_measurements`.**

### Yang nyaris salah, dan pantas dicatat

Workbook Thermocouple memuat **persis keempat sheet yang selama ini disebut
hilang untuk TIDS** — `PERHITUNGAN U95%`, `Variasi axial Dryblok A`, `Variasi
axial Dryblok B`, `stdev drywell` — lengkap dengan dryblock Isotech & Techne yang
sebelumnya tidak pernah muncul di repo ini. Dan `PERHITUNGAN U95%!D6` menulis
persis: *"Temperature indikator dengan sensor"*.

Yang membantahnya angka, bukan label: tabel CMC workbook itu berbunyi **0,84 /
1,5 / 3,3 °C** — baris **no. 5 Thermocouple**, bukan **no. 2 TIDS** yang berbunyi
0,86 / 1,4 / 3,1 °C. `D6` itu sisa salinan dari master TIDS.

**Waktu itu K2 tetap terbuka** — `TidsProfile` tidak disentuh dan blokir U95 TIDS tetap
berdiri. **Sehari kemudian (28 Agt 2026) workbook TIDS-nya benar-benar turun**, dan kali ini
label DAN angkanya cocok: tabel CMC-nya berbunyi 0,86 / 1,4 / 3,1 — baris no. 2 TIDS. Lihat §13.

### Angka yang dicocokkan ke master

| Alat | Sesi master | U95 terbit | Sumber |
|---|---|---|---|
| Thermocouple | `0513-CAL-1124` | **0,84 °C** | lantai CMC (hitungan 0,7686) |
| Termometer Gelas | `0135-CAL-125` | **1,1174 °C** | hitungan budget (CMC 0,58) |
| Thermohygro suhu | `0312-CAL-624` | **1,9788 °C** | hitungan budget (CMC 1,7) |
| Thermohygro RH | idem, 2 chamber | **4,8 %RH** | lantai CMC (hitungan 4,334 & 3,327) |

Tiap kolom `Standard Reading` / `Unit Under Test` / `Correction`, tiap `ui`
komponen budget, `Uc`, dan `v_eff` cocok dalam 5·10⁻⁶.

### Penyimpangan master yang SENGAJA ditiru

Ketiganya melahirkan catatan audit tiap sesi yang menyebut berapa hasilnya kalau
dibetulkan — yang memutuskan manajer teknis lab, bukan diam-diam kode.

1. **Thermocouple:** budget sembilan komponen **tanpa keterulangan**, walau
   STDEV-nya dihitung & dipajang di `M23`.
2. **Gelas:** keterulangan STANDAR dibagi **5**, bukan √5 — sementara baris
   keterulangan UUT tepat di atasnya dibagi √5. Dibetulkan, U95 1,1174 → 1,1268.
3. **Thermohygro:** delapan baris memakai `U = N/SQRT(Q)` padahal `Q` sudah
   berisi pembaginya (kelas yang sama dengan `PEMBAGI_AC_PICKUP` TITS), dan baris
   drift budget GEA justru tidak. Tiga perlakuan, satu komponen, satu sheet.

Semuanya beserta enam butir lain ada di `docs/pertanyaan-lab-suhu-3alat.md`.

### Yang TIDAK ditiru: sel kosong dibaca nol

Tiap VLOOKUP master dibungkus `IFNA(…,"")`, jadi kombinasi yang tidak ada di
tabel pulang KOSONG dan kosong ikut dijumlah sebagai nol — sertifikat terbit
dengan koreksi yang hilang, tanpa error. Di sini titik seperti itu **diblokir
dengan alasan yang kebaca**. Bahayanya nyata: tabel Yokogawa Thermocouple datang
dari cache tautan luar yang memang berlubang (butir 8 dokumen pertanyaan).

### Satu bug yang ditangkap penjaga waktu dikerjakan

`Hydrometer` sempat didaftarkan sebagai alias Thermohygro — kelihatan
sekeluarga, ternyata alat **DENSITAS**. Ditangkap
`ProfilDariNamaAlatTest::test_nama_alat_generik_balik_null` sebelum mendarat.
Kalau lolos: teknisi mengisi tabel suhu & %RH untuk alat yang mengukur berat
jenis, dan U95-nya terbit berlantai CMC kelembapan 4,8 %RH. Nol error di
sepanjang jalur itu.

### Susulan: tiga field sesi itu kelihatan admin, bukan cuma teknisi

`alat_bantu`, `tipe_pencelupan`, dan `titik_es` sempat cuma hidup di jalur
lembar kerja teknisi — dipulangkan supaya draf yang dibuka lagi utuh, tapi tidak
pernah tergambar di layar detail yang dibaca admin sebelum menerbitkan
sertifikat. Bukan lubang perhitungan: kontribusi titik es tetap kebaca sebagai
komponen `stabilitas_titik_es` di tabel Type B. Yang hilang tiga keterangan yang
justru dipakai mengadu sesi dengan lembar cetak di meja.

Status: **selesai** — API menambah `alat_bantu_label`, layar detail mobile
menampilkan ketiganya.

Satu keputusan yang pantas dicatat: **nama alat bantu diresolusi di SERVER,
bukan dipetakan ulang di HP.** Kolomnya menyimpan kode (`A`, `B`, `satu`,
`dua`) yang cuma punya arti di daftar `pilihan` milik profilnya. Peta kode→nama
yang disalin ke HP gagal dengan cara paling sepi: lab beli dryblock ketiga,
seseorang menambahkannya ke `DRYBLOCK`, dan layar admin memajang `C` mentah
tanpa satu pun error. Hook-nya `CalibrationProfile::labelAlatBantu()`, default
null buat tujuh belas alat lain.

### Audit ulang 27 Agt 2026 — 43 sheet diadu, satu bug ketemu

Pemilik proyek minta ketiga alat dicek ulang: *"beneran bisa dipakai apa cuma gimmick"*, dan
apakah ada sheet master yang kelewat. Ketiga workbook dibongkar sheet demi sheet (19 + 15 + 9)
dan jalur pakainya dijalankan ujung-ke-ujung.

**Olah datanya bersih.** Tiap komponen budget diadu ulang ke kolom `ui` master, bukan cuma angka
akhirnya: Thermocouple 9 komponen, Termometer Gelas 11, Thermohygro 6 × 3 grup. Semuanya sama
sampai digit terakhir, termasuk kejanggalan yang gampang kelewat — komponen drift chamber **GEA**
punya pembagi (√3) DAN `vi` (200) yang beda dari chamber **Biobase** (0,866 dan 10⁶) padahal
`U`-nya sama-sama 0,635. `Uc` ketiga grup cocok sampai 10 desimal.

**Nol sheet kelewat.** Dua yang tidak diekstrak, dua-duanya benar:

| Sheet | Kenapa tidak dipakai |
|---|---|
| `STANDAR-VICTOR` | Sertifikat kalibratornya kedaluwarsa **25 Sep 2021**; Victor memang tidak ditawarkan ketiga profil |
| `gea_suhu` (blok suhu chamber GEA) | Blok suhu master memakai angka Biobase (0,5 / 0,1), jadi "suhu selalu Biobase" di kode memang ikut master |

Satu temuan data diangkat ke lab sebagai **K12** (sheet dryblock A berisi data blok B).

**Bug yang ketemu: hitung ulang mati buat ketiga alat.** Setiap titik di setiap sesi ketiga alat
pulang sebagai `hitung_ulang_gagal` — padahal datanya lengkap di database. `CalibrationValidator`
menyusun `konteks` buat hitung ulang, dan ketiga alat ini tidak kebagian kuncinya
(`alat_bantu`, `titik_es`, pasangan `standar`/`uut`, `no_probe`, `parameter`).

Ini kejadian **kelima** dengan pola yang sama — sesudah Viscometer, Gas Detector, TITS, dan
Enclosure — dan bahayanya sudah ditulis di kelas itu sendiri: peringatan yang selalu muncul
melatih admin menekan "setujui tetap" tanpa membaca. Yang hilang bukan cuma ketenangan layar,
tapi pemeriksaan "apakah angka tersimpan masih bisa direproduksi" — mati total buat ketiga alat.

Diperbaiki lewat `App\Support\PasanganStandarUutMentah`, saudaranya `GridSensorMentah`, dipakai
**dua** jalur hitung ulang (validator + `kalibrasi:hitung-ulang`). Sesudahnya ketiga sesi contoh
pulang `hitung_ulang_gagal = 0` **dan** `hitung_ulang_beda = 0` — jalan, dan hasilnya sama dengan
yang tersimpan.

> **Jebakan yang nyaris lolos, dan pantas dicatat.** Perbaikan sisi perintah sempat SALAH dan
> test-nya tetap hijau. Sebabnya `GridSensorMentah::dari()` balik `[]` cuma kalau tidak ada baris
> ber-`peran_sensor` sama sekali — dan baris ketiga alat suhu PUNYA `peran_sensor`, cuma
> kosakatanya lain (`standar`/`uut`). Jadi cabang `$grid === []` tidak pernah kena, tiap titik
> di-`continue`, dan perintahnya "sukses" tanpa menghitung apa pun. Angkanya kelihatan utuh
> karena memang tidak pernah disentuh. Test-nya sekarang MERUSAK satu angka dulu sebelum
> menjalankan perintah: angka yang dirusak cuma balik kalau perintahnya beneran menghitung.

#### Kejadian keenam sudah dicegah, bukan ditunggu (27 Agt 2026)

Lima kali pola yang sama, dan lima kali ditutup dengan test yang menyebut alatnya **satu per
satu** — jadi tiap kali alat berikutnya jatuh ke lubang yang sama, karena tidak ada yang
mengingatkan. `HitungUlangTigaAlatSuhuTest` sendiri cuma menyebut tiga nomor sesi; alat ke-21
tidak akan kesapu olehnya.

`HitungUlangSemuaSesiTest` menutup pengulangannya: daftarnya **seluruh sesi ter-seed yang punya
titik terhitung**, diambil dari database, bukan diketik. Hari ini 18 sesi, dan tiga penanda
ditegakkan sekaligus — `hitung_ulang_gagal`, `hitung_ulang_beda`, `keputusan_titik_beda`.

Yang kedua dan ketiga bukan hiasan. `hitung_ulang_gagal` nol cuma membuktikan hitung ulangnya
JALAN; konteks yang **salah isi** (dryblock B dikirim untuk sesi dryblock A) tetap lolos di situ —
hitung ulangnya sukses, angkanya saja yang meleset, dan itu justru yang tidak kelihatan sebagai
kegagalan.

Dibuktikan menggigit dengan mematikan `PasanganStandarUutMentah::dari()`: ketiga sesi suhu langsung
merah, **disebut nomor sesi dan nama alatnya**, bukan cuma "ada yang gagal".

Test per-alat yang sudah ada TIDAK diganti — keduanya menegakkan hal yang lebih dalam (bentuk yang
disusun ulang beneran dari baris mentah; perintah `kalibrasi:hitung-ulang` memulihkan angka yang
sengaja dirusak). Yang baru ini lantainya.

### Susulan 27 Agt — form Tambah Alat: yang perlu saja, sisanya dari data PT Sidik

Permintaan pemilik proyek sambil menunjukkan tangkapan layar form "TAMBAH ALAT" dengan kolom
TOLERANSI dilingkari:

> *"pas nambah alat itu cuma yang perlu aja kalo yang penting pentign itu bisa kita bikin jadi
> ootmatis masuk ke dalam sistem … toleransi dan juga rentang min dan juga maks nya kan di
> tentukan sama si PT sidik dan juga kan udah ada di exel itu … dan juga kalo misal nya nanti
> beda bisa tuh yang otomatis itu di edit manual"*

**Toleransi berhenti diwajibkan buat alat yang tidak divonis.** Form itu meminta `toleransi` untuk
SEMUA alat, alasannya ditulis di kodenya sendiri: *"alat tanpa toleransi nggak bisa dikalibrasi —
422 belakangan"*. Alasan itu keliru untuk **15 dari 20** profil — Conductivity, Spectro, Autoklaf,
DO, Gas Detector, TITS, TIDS, kelima Enclosure, dan ketiga alat suhu berhenti di `U95%` tanpa batas
keberterimaan — dan `CalibrationValidator::periksaKelengkapanHitung()` memang melewatinya
(`$profilAlat?->punyaToleransi() !== false`), jadi 422 yang ditakutkan itu tidak pernah datang.

Yang datang justru sebaliknya: teknisi dipaksa **mengarang angka toleransi** untuk alat yang tidak
divonis — mengarang kriteria kelulusan. Mengisi kolom itu pernah mematikan seluruh sesi
Conductivity.

Jawabannya sekarang dituturkan server: `punya_toleransi` per baris kemampuan di
`GET /api/categories/{kode}`, lahir dari `CalibrationProfileRegistry` — bukan daftar nama alat
yang disalin ke HP. Alasan yang sama persis dengan `profil` di baris yang sama: **profil ke-21
ikut terjawab tanpa rilis APK baru.** Field yang tidak ada (server lama) dibaca `true`, yaitu
perilaku lama — salah di sisi yang aman.

**Rentang & satuan terisi sendiri dari lampiran akreditasi.** Angkanya sudah dikirim server setiap
kali kategori dibuka; teknisi tidak perlu menyalinnya lagi dari kertas. Yang perlu diputuskan cuma
satu, dan keputusannya menentukan benar/salahnya angka di sertifikat:

**Baris satu `nama_alat` bisa beda SATUAN, dan yang beda satuan tidak boleh digabung.**

| `nama_alat` | baris master | hasil |
|---|---|---|
| Thermocouple | −20–150, 150–400, 400–600 °C | −20–600 °C — **terisi otomatis** |
| Termometer Gelas | 0–100, 100–200 °C | 0–200 °C — terisi otomatis |
| Thermohygrometer | Suhu 15–50 °C · Kelembapan 30–90 %RH | **dua tombol**, teknisi yang menekan |
| Autoklaf | Suhu 105–121 °C · Tekanan 0–4 bar | dua tombol |
| Mesin UTM | 0–500 kgf · 10–3000 kN | dua tombol |

Kolom `range_min`/`range_max` alat cuma **sepasang**, jadi memilihkan salah satu berarti menebak
besaran mana yang dimaksud lembarnya. Menggabungnya lebih buruk lagi: Thermohygro jadi "15–90
tanpa satuan", Autoklaf jadi "0–121" — angka yang tidak ada di master mana pun, dan tidak ada satu
pun yang menolaknya. Dia lolos ke kolom alat, ikut ke lembar kerja, ikut ke sertifikat. Jadi yang
satu satuan diisi sendiri; yang lebih dari satu **disodorkan sebagai tombol** berikut angkanya.

Batas yang bukan angka tetap kosong: Oven `range_min`-nya "ambient", dan nol itu **suhu**, bukan
"tidak ada angkanya".

**Yang sudah diketik teknisi tidak pernah ditimpa.** Isian otomatis cuma menyentuh kotak kosong
atau kotak yang isinya persis angka yang kita taruh sendiri terakhir kali — jadi ganti pilihan
tetap memperbarui angkanya, tapi alat pelanggan yang rentangnya memang lain aman.

> **Lubang yang ikut ketutup:** `MockCategoryService` tidak pernah punya baris kemampuan untuk
> ketiga alat suhu baru. Sama persis dengan yang dulu terjadi pada Viscometer, Spectrophotometer,
> dan TITS: di build `USE_MOCK=true` kartunya tidak muncul di picker, jadi ketiga lembarnya —
> yang sudah jadi dan teruji — tidak bisa dibuka lewat jalur mana pun.

### Susulan 27 Agt — pemilih pelanggan: nama besar, alamat kecil, tinggal ditekan

Permintaan yang sama:

> *"kan ini PT nya dari indoenesia semua nay … nama pt nya gede terus bawah nya alamat nya kecil
> terus tinggla di pencet aja"*

Tampilannya bagian yang gampang. Yang ditemukan waktu mengerjakannya jauh lebih berat: **daftar
pelanggan di form Tambah Alat selama ini ditarik dari `GET /api/arsip/perusahaan`, yang me-list
FOLDER, bukan pelanggan.**

| | Akibatnya |
|---|---|
| `id` yang datang itu **id folder** | Folder id 1 bisa milik pelanggan id 3. `pelanggan_id` yang terkirim **sah** tetapi menunjuk PT LAIN — alatnya tersimpan ke pelanggan yang salah, nol error di sepanjang jalur |
| Folder hanya ada untuk PT yang pernah punya sertifikat | Pelanggan **baru** — justru yang paling sering diinput — tidak muncul sama sekali |
| Daftarnya disaring lagi per-role | Teknisi biasa hanya diberi folder yang ada berkasnya untuk dia; sering **nol baris** — persis dead-end 403 yang dulu mau dihindari |
| `?search=` diabaikan | Server itu membaca `q`. Daftarnya kembali utuh tiap ketik, terlihat seperti pencariannya rusak |

Yang pantas dicatat: **koreksi ini sudah tertulis di `docs/kontrak-api.md` sejak 25 Juli 2026**,
lengkap dengan keempat baris tabel di atas, dan `GET /api/customers/lookup` sudah live hari itu
juga. Yang tidak pernah terjadi cuma satu: sisi mobile-nya tidak pernah pindah. Jadi keempatnya
berjalan di APK selama sebulan penuh — dokumen yang benar tidak memperbaiki kode dengan
sendirinya.

Sekarang `ApiCustomerLookupService` menembak `/customers/lookup`: `customers.id` yang benar,
`alamat` ikut, pelanggan baru muncul, teknisi dapat daftar penuh. Satu tambahan di sisi API —
`?search=` mencari **nama ATAU alamat**, kurungnya eksplisit supaya saringan organisasinya tidak
bocor ke lab sebelah. Itu cara teknisi mengingat pelanggannya: satu kawasan industri berisi
belasan PT bernama mirip, dan yang dia pegang alamat penjemputannya.

### Audit ulang 27 Agt — pola yang sama KAMBUH di layar Arsip

Pemilik proyek minta dicek lagi: *"takutnya masih ada yang kelewat"*. Tiga temuan, dan yang
pertama bentuknya persis sama dengan yang barusan diperbaiki.

**1 · Layar Arsip membuka arsip PT yang salah.** `GET /arsip/perusahaan` me-list FOLDER;
`ArsipPerusahaan.fromJson` membaca `json['id']` (id folder) dan layarnya mengirimkannya ke
`GET /arsip/perusahaan/{customer}/folder`, yang ngiket ke `Customer`. Diuji tiga PT: **dua kebuka
arsip PT lain** — status 200, nol error, judulnya tetap nama PT yang dipencet, isinya sertifikat
& alat milik pelanggan lain.

Ini kejadian **kedua** dengan bentuk yang sama dalam satu hari. Yang pertama pemilih pelanggan di
form Tambah Alat, yang juga menarik id folder dari endpoint yang sama. Satu endpoint salah
dipahami, dua layar terkena — dan keduanya diam.

Sekarang tiap baris membawa `pelanggan.id` sendiri, dan `ArsipPerusahaan` menyimpan dua id
terpisah: `id` (folder) dan `pelangganId`. Folder akar tanpa pelanggan (`customer_id` boleh
kosong) dibuka sebagai folder biasa lewat `id`, bukan ditebak ke pelanggan.

**2 · Alamat di kartu PT tidak pernah muncul.** Kartunya sudah menggambar nama tebal + alamat
kecil di bawahnya, tapi `FolderResource` tidak pernah mengirim `alamat`, dan modelnya membacanya
dari tingkat atas. Jadi cabang itu tidak pernah menyala, dan tidak ada satu pun error. Sekarang
`pelanggan.alamat` ikut dikirim.

**3 · Dua alat kelewat di tabel vonis mock.** `DO Meter` dan `Gas Detector` masih
`punyaToleransi: true` di `MockCategoryService` padahal registry bilang `false` — di build
`USE_MOCK=true` dua alat itu masih memaksa teknisi mengisi toleransi yang masternya tidak punya.
Ketahuan waktu mengadu seluruh 21 nama alat di mock satu per satu ke registry.

> **Yang dipetik.** Salinan tulis tangan ketinggalan tanpa bunyi — itu alasan yang sama yang
> dipakai menaruh `punya_toleransi` di server, dan tabel di mock ini melanggarnya sendiri. Karena
> mobile tidak bisa memanggil registry PHP, penjagaannya sekarang `VonisToleransiMockTest`: tabel
> vonis dipatok eksplisit, dan **nama alat baru yang tidak ada di tabel itu bikin test MERAH** —
> bukan diam-diam ikut bawaan `true`.

### Audit ulang 27 Agt (2) — layar Arsip nggak bisa membuka folder sama sekali

Pemilik proyek minta dicek sekali lagi. Yang ketemu jauh lebih besar dari empat temuan sebelumnya,
dan bentuknya beda: bukan angka yang salah, tapi **dua repo yang bicara bahasa berbeda.**

`GET /arsip/folders/{id}` mengirim `{data: {…, sub_folder[], file[]}}`. Parser mobile membaca
`{folder, subfolder, data[]}` — nggak satu pun kunci itu ada. Yang menentukan: `json['data']` yang
sebenarnya OBJEK bikin `as List` di Dart **melempar**, jadi **tiap folder yang dibuka gagal** dan
layarnya berhenti di pesan error. Dibuktikan dengan menyuapkan respons rekaman asli ke parser-nya:

```
NGELEMPAR: type '_Map<String, dynamic>' is not a subtype of type 'List<dynamic>?'
```

Hidup di APK rilis: `apk-rilis-cloud.yml` & `rilis-desktop.yml` nggak menyetel `USE_MOCK`, jadi yang
jalan `ApiArsipService`. Layarnya kejangkau dari Profil dan navbar desktop.

**Kenapa nol test menangkapnya, di kedua repo.** Semua test arsip lewat `MockArsipService`, yang
membangun `ArsipIsiFolder` lewat konstruktor. Parser JSON-nya nggak pernah sekali pun dilewati —
mock yang memulangkan objek jadi memang nggak bisa menguji pembacaan JSON. Itu bukan kelalaian
kecil; itu lubang berbentuk kelas, dan kelas yang sama masih dipakai di tempat lain.

**Keputusan pemilik proyek: dua-duanya menyesuaikan, seperlunya.**

| Sisi | Yang berubah |
|---|---|
| **API** | Tambah `breadcrumb` (cuma di tampilan isi folder, bukan di daftar akar), dan lengkapi `lembar_kerja` tiap berkas dengan `equipment`, `teknisi`, `tanggal_kalibrasi`, `keputusan` |
| **Mobile** | Ikut penamaan server: envelope `data`, `sub_folder`, `file`. `is_root` diturunkan dari `parent_id`. `ArsipBerkas.id` diambil dari `lembar_kerja.calibration_session_id` |

Pembagiannya bukan selera: yang ditambahkan di API cuma yang **mustahil diturunkan di HP** — nama
folder induk ada di baris induk yang nggak ikut terkirim, dan empat field kartu itu nggak ada di
baris `folder_files` sama sekali. Sisanya penamaan, dan penamaan lebih murah diikuti klien.

Penjaganya sekarang `BentukIsiFolderArsipTest` (API) dan `arsip_bentuk_asli_test.dart` (mobile,
menyuapkan **JSON rekaman respons sungguhan**, bukan objek buatan mock).

> **Jebakan yang nyaris lolos.** Dua dari empat penjaga di sisi mobile awalnya **nggak gigit**:
> fixture-nya kebetulan punya id sesi = id berkas (jadi "pakai id yang salah" nggak kelihatan
> bedanya), dan folder yang dipakai kebetulan bukan akar (jadi `is_root` yang diturunkan maupun
> yang dibaca dari kunci-yang-nggak-ada sama-sama `false`). Ketahuannya cuma karena tiap penjaga
> dibalikin dulu ke bentuk lama dan dicek beneran merah. **Fixture yang nggak bisa membedakan itu
> test yang lulus tanpa menguji apa pun** — dan lebih berbahaya daripada nggak ada test, karena
> dia bikin orang berhenti mencari.

**Sumber nama PT di luar data PT Sidik: SUDAH DIPILIH** (29 Agt 2026) — lihat K16. Tidak ada API
resmi & gratis untuk daftar perusahaan Indonesia: AHU (Kemenkumham) memegang data PT terdaftar tapi
tidak membuka API publik, dan OSS/BKPM hanya untuk mitra berizin. Yang tersedia sumber peta.

**Penyedianya diganti 31 Agt 2026 atas keputusan pemilik proyek: nol tagihan.** Yang gratis dan
bisa dipakai tanpa kunci cuma **OpenStreetMap lewat Nominatim**, dan itu yang jadi bawaan sekarang.
Google Places tetap ada di balik satu setelan (`DIREKTORI_PERUSAHAAN_DRIVER=google`) — antarmuka
`DirektoriPerusahaan` memang dipasang untuk ini, jadi controller, layar HP, dan bentuk datanya nol
berubah.

> **Keputusan itu baru benar-benar mendarat di kode 1 Sep 2026.** Paragraf di atas sudah ditulis
> 31 Agt, tapi nilainya tertinggal di `auto` (Google duluan) di TIGA tempat sekaligus —
> `config/services.php`, `.env.example`, dan `render.yaml` — jadi Places tetap ditembak tiap
> teknisi menekan cari. Itu yang jadi tagihan Google Cloud yang masuk 1 Sep 2026.
>
> Pelajarannya, dan alasan catatan ini nggak dihapus: **dokumen yang bilang "sekarang bawaannya X"
> bukan bukti bahwa bawaannya X.** Yang mengikat cuma nilai di berkas setelan dan test yang
> mengadunya. Sekarang keduanya ada — lihat `test_bawaannya_osm_dan_tetap_siap_tanpa_key`.
>
> Ikut dibetulkan sekalian: nilai yang **tidak dikenali** dulu jatuh ke susunan berlapis, yang ikut
> membangun `GooglePlacesDirektori`. Artinya satu huruf yang meleset di `.env` (`osmm`) menyalakan
> lagi jalur berbayar tanpa satu pun error. Sekarang jatuhnya ke `osm`.

Harganya nyata dan sudah diterima: cakupan OSM **lebih tipis**, jadi pabrik di kawasan industri
yang belum ada yang memetakan memang tidak akan ketemu. Lapis 3 ada justru untuk itu.

### `DIREKTORI_PERUSAHAAN_DRIVER` SENGAJA dipatok `value:` di blueprint — jangan "dibetulkan"

**Keputusan pemilik proyek 2 Sep 2026.** Ditulis di sini justru karena membalikkannya kelihatan
seperti perbaikan.

`render.yaml` menulis `value: osm`, artinya **blueprint yang menang**: tiap sync, nilai itu menimpa
apa pun yang diketik di dashboard Render. Aturan umum yang lahir dari insiden `ARSIP_DRIVER`
(PR #145) berbunyi *"apa pun yang diputuskan operator, bukan kode, jangan dipatok `value:` di
blueprint"* — jadi siapa pun yang membaca aturan itu lalu melihat baris ini akan mengira ini
pelanggaran yang belum dibereskan.

**Bukan.** Aturan yang sama menghasilkan jawaban berbeda karena yang dipatok berbeda sifatnya:

| | Kalau blueprint menang | Akibatnya |
|---|---|---|
| `ARSIP_DRIVER: local` | menimpa `s3` | **berkas arsip hilang** tiap deploy |
| `DIREKTORI_PERUSAHAAN_DRIVER: osm` | menimpa `auto`/`google` | cakupan pabrik lebih tipis |

`ARSIP_DRIVER` dipatok ke nilai yang **merusak**; yang ini dipatok ke nilai yang **aman**.

Yang lebih menentukan, bandingkan bentuk kegagalannya:

- **Dengan `value: osm`** → gagalnya *kelihatan*: ada yang mencoba menyalakan Google, lalu balik
  sendiri sesudah deploy. Menjengkelkan, nol rupiah.
- **Dengan `sync: false`** → gagalnya *diam*: `auto` tertinggal di dashboard, tidak ada yang
  menimpanya, tagihan jalan. **Itu persis yang sudah terjadi**, dan yang menemukannya tagihan
  Google Cloud — bukan seorang pun.

Kegagalan yang kelihatan jauh lebih murah daripada kegagalan yang diam.

**Harga yang sudah diterima:** kalau suatu hari OSM memblokir alamat IP server dan pencarian
direktori mati, jalur cepatnya **tidak bisa** dipindah ke Google lewat dashboard — harus ubah
`render.yaml` lalu deploy. Dampaknya terbatas: pendaftaran manual dan pencarian master lab tetap
jalan penuh, jadi yang hilang jalan pintasnya, bukan kemampuan kerjanya.

Mana yang sebenarnya menang bisa diperiksa tanpa dashboard:
`curl -s https://<domain>/api/health | jq .direktori_perusahaan` → `"bisa_ditagih": false` = aman.

Bentuknya **internal dulu, direktori luar sebagai jalan keluar** — bukan salah satunya:

| Lapis | Yang dipakai |
|---|---|
| 1 | `GET /customers/lookup` — master lab, gratis, instan. Sejak 29 Agt tahan tanda baca (`nama_normal`). Sejak 31 Agt daftar utuhnya disalin ke HP, jadi lapis ini tetap hidup waktu server tak terjangkau |
| 2 | `GET /customers/direktori` — proxy ke OpenStreetMap (bawaan) atau Google. Dipanggil hanya kalau teknisi menekannya |
| 3 | Ketik tangan — pabrik yang tidak pernah didaftarkan ke peta memang tidak akan ketemu |

Empat hal yang **tidak boleh dibongkar tanpa alasan baru**:

1. **Kredensial hidup di server, tidak pernah di APK.** Berlaku walau sekarang tidak ada kunci sama
   sekali: kalau penyedianya suatu saat ditukar balik ke yang berbayar, key di dalam aplikasi bisa
   dicabut siapa pun dari berkasnya lalu dipakai orang lain atas tagihan lab ini. Karena itu HP
   menembak `/customers/direktori`, bukan penyedianya langsung.
2. **"Belum disetel" ≠ "PT tidak ditemukan".** `503` (belum disetel) dan `502` (direktori mati)
   sengaja dipisah dari `200` + daftar kosong. Diratakan, teknisi membacanya sebagai PT-nya tidak
   ada di direktori lalu mendaftarkan ulang perusahaan yang sebenarnya ada di sana. Dengan driver
   `osm`, `503` berhenti pernah terjadi — tidak ada yang perlu disetel.
3. **Hasil direktori bukan data akta.** Nama & alamat di sana perusahaan sebagaimana muncul di
   peta. Selalu bisa disunting teknisi sebelum tersimpan, dan batas itu ditulis di layar — karena
   yang dipilih mendarat di blok OWNER sertifikat.
4. **Kewajiban ke Nominatim dijaga kode, bukan niat baik.** Layanan sukarela dengan kebijakan
   tegas, dan melanggarnya memblokir alamat IP server lab tanpa peringatan: User-Agent yang
   menyebut diri (dijamin `NominatimDirektori`, bukan setelan — setelan kosong mengembalikan
   string kosong, bukan `null`), limiter `direktori-luar` yang dihitung **global** bukan per-IP,
   bukan untuk autocomplete, dan atribusi ODbL yang ikut di badan respons.

**Yang MASIH tersisa:** satu uji nyata ke Nominatim dari server. Bentuk jawabannya di test ditulis
dari dokumentasi, bukan dari respons asli — jaringan lingkungan pengembangan tidak bisa menembus ke
`nominatim.openstreetmap.org`. Parsernya sengaja toleran, tapi itu bukan bukti.

---

## 12. Kamera tiap lembar kerja — audit 27 Agt 2026

Pemilik proyek: *"ini yang ada di dalam bagian kamera nya masing masing lembar kerja nya tolong
usahakan bisa karena tadi aku coba coba gk bisa, bisa sih bisa tapi kalo nangkap cuma berapa
table table aja sih."*

Ditelusuri, dan gejalanya persis apa adanya. Dari **20 lembar: 7 tidak punya tombol kamera sama
sekali, 3 punya tombol yang MUSTAHIL menghasilkan satu sel pun, dan 10 sisanya punya jalur jangkar
yang bisa ketemu.** Tiga sebab yang beda, dan cuma satu yang selama ini tercatat.

> **Batas klaim ini — dibetulkan 27 Agt 2026, karena versi sebelumnya di sini SALAH.**
>
> Yang dibuktikan seluruh pekerjaan §12 ini **PENEMPATAN, bukan PEMBACAAN**: kalau ML Kit
> memulangkan teks `"97,3"` di koordinat tertentu, angka itu pasti mendarat di sel yang benar —
> atau ditolak dan dilaporkan. Itu yang dijaga delapan berkas test foto.
>
> **Bahwa ML Kit bisa membaca tulisan tangan dari foto kertas: NOL bukti.** Kedelapan berkas test
> itu menyuapkan pasangan `(teks, kotak)` yang **ditulis test itu sendiri** — nggak satu pun lewat
> OCR beneran.
>
> Paragraf ini sebelumnya menulis *"yang diadu ke foto asli baru Viscometer dan Conductivity"*.
> Itu keliru, dan keliru di dua-duanya:
>
> | Aset | Isinya sebenarnya |
> |---|---|
> | `test/assets/tabel-viscometer-uji.png` | **Render komputer**, angka KETIKAN, lurus sempurna, latar putih bersih. Bukan foto |
> | `test/assets/lembar-conductivity-v1.png` | Template bermarker hasil `ocr:cetak-lembar` — **KOSONG**, nol angka di dalamnya |
>
> Nggak ada satu pun berkas foto (`.jpg`/`.heic`) di seluruh repo mobile, dan nggak ada satu pun
> citra bertulisan tangan. Jadi yang belum pernah diuji itu justru **satu-satunya hal yang
> menentukan fiturnya berguna atau tidak di lapangan.**
>
> **Kalau OCR-nya jelek, gagalnya ke arah mana.** Jangkar baris & kolom (`Set point 1`, `X1`,
> `0" (UUT1)`, `Temp. Disk 1`) itu TERCETAK, jadi besar kemungkinan kebaca; angkanya tulisan
> tangan. Hasil paling mungkin: tabel dikenali, sedikit/nol sel terisi, dan aplikasi bilang begitu
> — **bikin kesal, bukan bikin salah**. Yang berbahaya salah baca yang tetap berbentuk angka wajar
> (`4,04` → `404`, kasus yang docblock `ambil_foto_tabel.dart` sendiri sudah sebut). Penahannya
> tiga, semuanya heuristik: pemeriksaan beda orde (faktor 10), pemeriksaan satu Repeat menyimpang
> dari saudaranya, dan tiap sel hasil kamera **ditandai kuning "PERIKSA"**
> (`_isiSel(..., perluDicek: true)`).
>
> Jadi rancangannya: kamera itu **jalan pintas mengetik yang wajib dicek teknisi**, bukan sumber
> angka yang dipercaya. Klaim yang jujur buat pekerjaan ini **"jalur kameranya lengkap dan
> penempatannya benar di 20 dari 20 lembar"** — BUKAN "difoto langsung dapat angkanya".
>
> **Yang menyelesaikannya tetap F1: satu foto HP dari satu lembar yang sudah diisi tangan.**

### Yang sebenarnya jalan di HP hari ini — cuma SATU tombol

Ini yang paling gampang salah baca dari catatan lama, jadi ditulis eksplisit:

| Tombol | Statusnya |
|---|---|
| `PINDAI LEMBAR KERJA` (OCR template lokal, lembar bermarker) | **DICABUT PERMANEN** dari layar, 26 Agt 2026 |
| `FOTO TABEL INI` (ML Kit, satu jepretan per tabel) | satu-satunya yang tersisa |

Akibat yang perlu dicatat: **F1 sudah tidak menahan apa pun yang bisa disentuh teknisi.**
`terverifikasi` cuma menggerbangi jalur lembar bermarker, dan `PindaiReviewScreen` — layar review
per selnya — sekarang tidak pernah dibuka dari mana pun di aplikasi. Jadi "14 dari 20 lembar
`terverifikasi: false`" itu benar, tapi bukan sebab yang dirasakan pemilik proyek. Foto lembar
cetak tetap dibutuhkan kalau jalur bermarker suatu saat dipasang lagi; dia bukan blocker hari ini.

### Sebab 1 — tiga lembar yang tombolnya nyala tapi mustahil menghasilkan apa pun

`PetaTabelFoto` mengunci tiap angka ke DUA jangkar sebelum menaruhnya: nilai di kolom kiri
(baris), dan **tulisan kepala kolom** (kolom). Yang dicarinya `Xn`, `Repeat n`, atau deret nomor
polos. Tiga lembar tidak mencetak satu pun dari ketiganya:

| Lembar | Kepala kolom yang kecetak |
|---|---|
| TITS | `UP X1` `UP X2` `UP X3` `DOWN X1` `DOWN X2` `DOWN X3` |
| Thermocouple & Termometer Gelas (sisi standar) | `0″` `20″` `40″` `60″` `80″` |
| idem (sisi UUT) | `10″` `30″` `50″` `70″` `90″` |

Server **sudah** mengirim tulisan itu (`pengulangan_arah[].label`) dan layar **sudah**
menggambarnya sebagai kepala kolom — cuma pemetanya yang tidak pernah dikasih tahu.
`_kepalaPengulangan()` di HP membaca `prefiks_pengulangan` saja, dan cuma Spectrophotometer yang
mengirimnya. Jadi ketiganya pulang **nol sel** di tiap jepretan, sebagus apa pun fotonya.

Yang sampai ke teknisi bukan "kolomnya nggak kebaca" melainkan
*"tabelnya dikenali, tapi selnya masih kosong — isi dulu lembarnya"* — menyuruh dia mengisi lembar
yang sudah penuh di tangannya. Itu yang bikin gejalanya kebaca sebagai "kameranya gk bisa".

**Kenapa tulisannya tidak cukup dicocokkan apa adanya.** `MlKitPembacaHalaman` memulangkan hasil
OCR per **ELEMENT** — kira-kira per kata. `UP X1` tidak pernah datang utuh; yang sampai potongan
`UP` dan potongan `X1`. Dan `X1` kecetak DUA KALI di lembar TITS. Jadi selama `Xn` ikut jadi
calon, jangkar Repeat 1 bisa mendarat di kolom **DOWN**, dan yang masuk ke situ pembacaan arah
sebaliknya — tanpa satu pun error, dengan jumlah sel yang tetap pas dan angka yang tetap wajar.

Diperbaiki dua sisi sekaligus:

- `PetaTabelFoto` sekarang ikut mencocokkan **frasa** — gabungan elemen yang bersebelahan di baris
  yang sama (tumpang tindih tegak > ½ tinggi huruf, celah mendatar < 1 tinggi huruf). Kotaknya
  gabungan kotak keduanya, jadi jangkarnya duduk di tengah tulisan yang tercetak. Elemen aslinya
  tetap ikut, jadi kepala satu kata tidak berubah perilakunya.
- `_kepalaPengulangan()` memakai `pengulangan_arah[].label`, dan begitu labelnya bukan `Xn`,
  dia **sendirian** — bawaan `Xn`/`Repeat n` tidak boleh ikut bersuara. Label yang kebetulan `Xn`
  persis (Thermohygro, yang menerimanya sebagai nilai bawaan `tabelPembacaan`) digabung seperti
  dulu.

Dijaga `foto_tabel_kepala_tercetak_test.dart`. Dibuktikan menggigit: dengan frasa dimatikan,
jangkar kolom TITS `[]` — bukan berkurang, **nol**.

### Sebab 2 — kolom yang kepalanya kepotong menyedot kolom sebelahnya, diam-diam

Ini yang paling berbahaya dari ketiganya, dan berlaku di **semua** lembar, bukan cuma yang di
atas. `petakan()` memanggil `_kolomTerdekat()` **tanpa batas jarak**, padahal jalur ke-bawah
(Conductivity) sudah memakai batas setengah lebar kolom sejak lama.

Bawaan tanpa batas itu punya alasan yang ditulis di methodnya sendiri — "kolom Repeat selalu
berdampingan rapat, jadi yang paling dekat memang pemiliknya" — dan premis itu cuma berlaku waktu
SEMUA kolom kejangkar. Begitu satu kepala kolom kepotong dari frame, dia terbalik jadi bahaya:
angka di bawah kolom tanpa jangkar ditarik ke jangkar terdekat **sejauh apa pun**.

Akibatnya berlipat, dan dua-duanya senyap:

1. Angka mendarat di Repeat yang bukan miliknya.
2. Angka itu bentrok dengan angka sah di sel yang sama, lalu `_buangSelKembar` membuang
   **KEDUANYA** — jadi satu kepala kolom yang kepotong ikut menghapus kolom yang fotonya
   baik-baik saja.

Sekarang batasnya setengah lebar kolom, sama dengan jalur ke-bawah. Yang di luar itu DIBUANG dan
ikut kehitung `angkaTakTerpetakan`, jadi teknisi diberitahu ada yang tidak keangkut — persis janji
yang sudah tertulis di docblock `petakan`: *kolom yang kepalanya nggak kebaca nggak pernah keisi.*

### Sebab 3 — tujuh lembar belum punya jalur kamera sama sekali → **habis**

`pindai_foto.didukung = false` di **Autoklaf, TIDS, dan kelima Enclosure** (Oven, Bath, Inkubator,
Furnace, Refrigerator), dan penanda itu **tetap `false` sampai sekarang** — dengan benar: dia
menjawab pertanyaan "kertas alat ini muat di bentuk *titik ukur × Repeat* yang bisa dituturkan ke
pembaca foto CLOUD?", dan buat ketujuhnya jawabannya memang tidak. Yang menyalakan tombol kamera
di HP penanda yang LAIN (`pindai_foto.lokal`) — lihat susulan "satu penanda menggerbangi DUA hal"
di bawah, dan kenapa keduanya sempat jadi satu.

Yang dikerjakan bukan membalik penanda itu, tapi **memberi dua bentuk kertas itu jangkar barisnya
sendiri**:

| Kertas | Sumbu | Jangkar barisnya sekarang |
|---|---|---|
| **Grid** (kelima Enclosure) | set point × termokopel × pengulangan | **nomor termokopel yang DIBACA DARI FOTO**; sumbu KETIGA-nya dari blok tempat tombolnya ditekan, bukan dari citra |
| **Matriks** (Autoklaf) | besaran × titik waktu | **tulisan nama besaran** (`Temp. Disk 1`, `Indikator Pressure`) di kolom kiri |
| **Dua tabel interval** (TIDS) | set point × UUT | **tulisan `Set point 1`…`Set point 7`** di kolom kiri; kolomnya dari `0" (UUT1)`…`90" (UUT5)` yang sudah dikirim `pengulangan_uut[].label` |

> **Keputusan pemilik lab, 27 Agt 2026: teknisi MOTRET DULU, nomornya belakangan.** Rancangan
> pertama menjangkar baris grid ke nomor termokopel yang sudah diketik di layar — dan itu salah
> untuk urutan kerja yang sebenarnya: waktu tombolnya ditekan, layarnya memang masih kosong.
> Nomornya sekarang dibaca dari kolom `No.` di fotonya.
>
> Risikonya nyata dan ditanggung sadar: nomor yang salah baca memindahkan SELURUH baris ke
> termokopel yang salah, dan nomor itu yang menentukan koreksi mana yang dipakai. Yang bikin dia
> bisa ditanggung — **nomornya ikut ditaruh di kotaknya sendiri dan ikut ditandai kuning**, jadi
> kelihatan dan bisa dibetulkan di satu tempat; membetulkannya memindahkan barisnya utuh.
> Yang dijamin utuh **kebersamaan satu baris**, bukan ketepatan nomornya.

Dua hal yang bikin ini aman, dan dua-duanya aturan yang sudah berlaku di seluruh pemeta:

1. **Baris yang jangkarnya nggak kebaca nggak pernah keisi.** Termokopel yang nomornya belum
   diketik, atau baris matriks yang namanya kepotong dari frame, dilewat — bukan ditarik ke baris
   terdekat. Yang kebuang dilaporkan sebagai "ada yang nggak keangkut".
2. **Sumbu yang nggak bisa dibaca aman dari citra diambil dari LAYAR.** Aturan yang sama sudah
   dipakai lembar Conductivity buat slot bersatuan dobel: yang dituju titik yang lagi dicentang
   teknisi, bukan ditebak dari angka yang kebaca.

Baris `Time` di matriks Autoklaf ikut jadi jangkar tapi **tidak pernah diisi**: isinya jam
(`HH:mm:ss`), bukan hasil ukur. Dia ikut justru supaya angka yang kebetulan jatuh di barisnya
diklaim lalu dibuang — bukan melayang ke baris `Temp. Disk 1` di bawahnya.

Dijaga `foto_grid_enclosure_test.dart` (10 test) & `foto_matriks_autoclave_test.dart` (5 test).
Dua-duanya dibuktikan menggigit: penanda baris matriks dikembalikan ke `titik_ukur` aslinya (nol
semua) → **0 dari 5 baris kejangkar**; jalur label kata dimatikan → baris `Indikator` & `Suhu
Ruang` grid hilang, 15 dari 25 sel.

### Hitungannya sebelum & sesudah

| | Sebelum | Sesudah |
|---|---|---|
| Punya jalur jangkar yang bisa ketemu | **10** dari 20 | **20 dari 20** |
| Tombol nyala tapi mustahil dapat satu sel pun | 3 (TITS, Thermocouple, Termometer Gelas) | 0 |
| Belum punya jalur kamera sama sekali | 7 | **0** |

### ~~K18~~ — lembar TIDS terbuka dengan NOL baris — **DIJAWAB & DIKERJAKAN 27 Agt 2026**

Ketemu waktu menyiapkan jalur kamera buat ketujuh lembar itu, dan jauh lebih mahal daripada yang
dicari.

`TidsProfile` mengirim `titik_ukur: null` di **ketujuh** barisnya, di dua tabel sekaligus — dan itu
disengaja serta terdokumentasi: kertasnya mencetak tujuh baris set point KOSONG, jadi angkanya
ditentukan teknisi di lapangan (`titik_bisa_diubah: true`).

Sisi HP membacanya `(json['titik_ukur'] as num).toDouble()` — **cast keras**. Baris ber-null bikin
dia melempar, `parseListAman` menelan lemparannya, dan barisnya **dilewat diam-diam**. Jadi lembar
TIDS terbuka dengan dua kepala tabel dan nol kotak isian, tanpa satu pun error.

| Yang dicek | Hasil |
|---|---|
| `TabelHasil.fromJson` disuapi baris TIDS asli | `baris` → **`[]`** |
| Kenapa nggak ketangkap penjaga | `MockLembarKerjaService` **nggak punya bentuk TIDS sama sekali** — satu-satunya sumber bentuknya server, dan nggak ada test yang menyuapkan bentuk aslinya ke parser |
| Kelas kegagalannya | sama persis dengan `CalibrationHistoryItem`: *"draf tanpa tanggal cast-nya melempar, `parseListAman` nelen lemparannya, dan barisnya DILEWAT diam-diam"* |

**Pemilik proyek memilih A** (27 Agt 2026): tujuh baris tetap digambar, dan **tiap baris punya
kotak `Setpoint` sendiri** yang diisi teknisi — persis kertasnya.

Kenapa pilihan itu tidak bisa diambil sambil ngoding: `titikUkur` di HP yang dikirim sebagai
`measurements[].titik_ukur`. Menambal parser dengan memberi baris null sebuah angka (nomor
barisnya, 1–7) **membuat bug yang lebih buruk** — set point sesi terkirim sebagai "1 °C … 7 °C",
angka yang tidak pernah diketik siapa pun dan tidak ditolak apa pun.

Yang dikerjakan:

- Angkanya tetap ada sebagai **penanda posisi** (baris butuh identitas buat dibedakan dari enam
  tetangganya), ditandai `titikDitentukan: false`. Yang menentukan apa yang DIKIRIM
  `TitikState.titikUkurEfektif`, dan baris yang kotaknya dibiarkan kosong tidak ikut dikirim
  sama sekali.
- `PengaturTitik` tidak digambar untuk lembar begini: dua jalan mengisi satu hal yang sama bikin
  teknisi tidak tahu yang mana yang berlaku.
- Set point yang sudah diketik ikut selamat waktu tabelnya dibangun ulang.

Dijaga `tids_baris_tanpa_titik_test.dart` (8 test), dibuktikan menggigit dengan mengembalikan cast
lamanya: baris → `[]`.

### Dua lubang lain yang ketemu di lembar yang sama

Keduanya baru **hidup** sesudah barisnya ada — sebelum ini tabelnya kosong, jadi tidak ada yang
bisa hilang. Ditutup di commit yang sama, bukan ditinggal sebagai utang:

**1 · Kepala kolom TIDS tidak pernah kejangkar.** Kertasnya mencetak `0" (UUT1)`…`90" (UUT5)`, dan
server sudah mengirimnya di `pengulangan_uut[].label` — tapi sisi HP cuma membaca
`pengulangan_arah`. Kelas kegagalan yang sama persis dengan TITS & dua lembar suhu di §12 sebab 1.
Sekarang dua kunci itu dibaca ke peta yang sama.

**2 · Tabel `Pembacaan Standard` isinya tidak punya tempat di server.** Backend menyatakannya
eksplisit lewat `simpan_ke: null`, lengkap dengan peringatan di docblock-nya: *"Layar HP wajib
membaca kunci ini sebelum menyalakan tombol kirim untuk tabel ini — kalau tidak, teknisi mengisi
35 kotak yang hilang tanpa pesan apa pun."* **HP tidak pernah membacanya.**

Kotaknya tidak dimatikan — teknisi memang mencatat deret itu di kertas, dan layar yang menolak
angka yang sudah ada di tangannya lebih membingungkan daripada layar yang jujur. Yang ditambah
keterangannya, **di ATAS tabelnya**: yang membaca setelah mengisi 35 kotak sudah terlambat diberi
tahu.

Baru sesudah ketiganya beres `TidsProfile::bentukPindaiFoto()` dinyalakan — lewat `lokal: true`,
lihat susulan di bawah. Menyalakannya lebih dulu cuma menghasilkan tombol yang tiap jepretannya
nol sel — dan, lebih buruk, kamera yang mempercepat pengisian kotak yang memang belum punya
tempat.

### Susulan: satu penanda menggerbangi DUA hal — dan salah satunya mengirim foto pelanggan keluar

Ketemu waktu review PR, dan ini **regresi yang beneran kelepas**, bukan temuan teoretis.

Tombol kamera TIDS dinyalakan dengan menaikkan `pindai_foto.didukung` — satu-satunya gerbang yang
ada waktu itu. Yang ikut kebawa: penanda yang sama juga menggerbangi
`POST /raw-measurements/extract-from-photo`, endpoint AI Vision **yang mengirim foto lembar kerja
pelanggan ke layanan pihak ketiga** (Gemini/Anthropic). Jadi menyalakan kamera on-device buat satu
lembar diam-diam bikin lembar itu **memenuhi syarat dikirim keluar** begitu Vision di server nyala.
Tidak ada yang berniat begitu; gerbangnya cuma kebetulan satu.

Penjaga yang ada tidak menangkapnya karena cuma menguji **Autoklaf**, satu-satunya lembar yang
`didukung`-nya memang `false` waktu test itu ditulis.

Dibetulkan dengan **memisahkan gerbangnya**, bukan menerima pelebarannya:

| Penanda | Menggerbangi | Pertanyaannya | TIDS |
|---|---|---|---|
| `didukung` | `raw-measurements/extract-from-photo` — **foto keluar HP** | "kertas ini muat di bentuk *titik ukur × Repeat* yang bisa dituturkan ke pembaca cloud?" | **`false`** (tetap) |
| `lokal` | tombol `FOTO TABEL INI` — ML Kit, **sepenuhnya di perangkat** | "pemeta di HP bisa menjangkar baris & kolom kertas ini?" | **`true`** |

Bawaan `lokal` mengikuti `didukung`, jadi tujuh belas profil yang tidak menyebutnya tidak berubah
perilakunya, dan APK baru yang ketemu server lama (cuma mengirim `didukung`) tetap jalan. Yang
perlu memisahkan cuma profil yang jalur lokalnya hidup sementara bentuk dua-penandanya tidak — dan
profil begitu wajib menyebut **dua-duanya**, supaya pilihannya tertulis, bukan tersirat.

Empat penjaga baru berdiri di jalur itu, dan yang pertama yang paling penting:

| Penjaga | Yang ditegakkan |
|---|---|
| `WorksheetExtractionTest::test_tiap_lembar_tak_didukung_ditolak_sebelum_foto_keluar` | **Sapuan seluruh registry**: tiap profil ber-`didukung: false` ditolak 422 sebelum HTTP apa pun keluar (`Http::assertNothingSent()`). Lantai 7 profil |
| `BentukPindaiFotoCocokTabelTest` | Lembar tanpa tabel wajib mematikan **dua-duanya**, bukan salah satu |
| `LembarKerjaTest` + `TidsLembarKerjaTest` | Isi `pindai_foto` diadu utuh; kunci yang hilang atau nambah bikin merah |
| `pindai_ui_nyala_test.dart` (grup `gerbang lokal vs cloud`) | Di HP: `didukung: false` + `lokal: true` tombolnya **tetap ada**; `didukung: true` + `lokal: false` tombolnya **hilang** |

`WorksheetExtractionController::bentukKertas()` **membuang** `lokal` yang ikut pulang dari profil —
itu inti pemisahannya, dan alasannya ditulis di docblock-nya supaya tidak disatukan lagi.

### Susulan: angka TIDS yang diketik teknisi nggak pernah nyampe server

Ketemu waktu menulis test bolak-balik buat temuan review di atas — dan ini yang
**paling dalam dari semuanya**, karena dia bikin seluruh pekerjaan kamera TIDS
sia-sia tanpa satu pun gejala.

Kunci sel tiap tabel di HP itu `TabelHasil.kunciTabel`, isinya `tahap` yang
dikirim backend. Sembilan belas lembar mengirim `sesudah_adjustment`. Lembar
TIDS mengirim **`pembacaan_uut`**. Payload-nya sendiri dirakit
`TitikState.toSubmission()` dari kunci **MATI** `sesudah_adjustment`.

Dua sisi itu tidak pernah bertemu, dan yang terjadi bukan error:

| | |
|---|---|
| Yang diketik teknisi masuk ke | `pembacaan_uut\|pembacaan\|i` |
| Yang dibaca perakit payload | `sesudah_adjustment\|pembacaan\|i` — tidak pernah ada |
| Yang terkirim ke server | set point yang benar, `pembacaan` **null semua** |

Lembarnya penuh di layar, tombol kirimnya jalan mulus, kameranya mengisi tiga
puluh lima kotak — dan tak satu pun angka itu ada di server. Persis kelas
kegagalan yang §12 ini dibuka untuk menutupnya, cuma satu lapis lebih dalam
daripada semua yang sudah ketemu.

Tidak ada test yang kena karena tidak ada satu pun fixture TIDS yang memakai
`tahap` aslinya: yang ada menyalin tabel `Pembacaan Standard` dan memeriksa set
point-nya saja, tidak pernah angkanya.

**Yang membetulkan: kunci utamanya sekarang datang dari `simpan_ke`**, kunci
yang backend memang sudah mengirimkannya (`measurements[].pembacaan`) dan yang
selama ini cuma dibaca null-nya. Lembar ke-21 yang tahapnya beda lagi ikut benar
tanpa satu berkas pun disentuh; sembilan belas lembar yang tidak mengirim
`simpan_ke` jatuh ke bawaan `sesudah_adjustment` dan tidak bergeser sedikit pun.
Tiga tempat yang membaca kunci itu — perakit payload, pemulihan dari server, dan
ringkasan sebelum kirim — sekarang memakai satu sumber yang sama.

Dibuktikan merah dengan mengembalikan kunci matinya.

### Susulan: enam temuan review di sisi HP

Lima yang beneran menggigit, satu yang dipasang sebagai jaring:

| Temuan | Akibat kalau dibiarkan |
|---|---|
| **Draf TIDS yang dibuka ulang tampil kosong** | Yang dikirim `titikUkurEfektif` (`121,5`); yang mencari `_titikTerdekat` di kunci `titik` yang isinya NOMOR BARIS (1–7). Tidak pernah ketemu, tiap baris kehitung `kebuang`. Di sesi revisi: yang dikirim balik ke admin cuma sisa yang sempat diketik ulang dari kertas |
| **Penjaga orde menolak angka yang sah** | `adaPembacaanJauhDariTitik` mengadu pembacaan ke nomor baris. Set point 121,5 dengan pembacaan 121,5 kena rasio 121,5 dan barisnya ditahan — penjaga yang melatih teknisi menekan "lanjut" tanpa membaca |
| **Set point cacat membuang seluruh baris diam-diam** | Kotaknya menerima `12..5` / `1-2` / `--3`; `parseAngka` pulang null, `siapKirim` false, dan kelima kotak pembacaan yang sudah diisi ikut hilang. Sekarang kotaknya dibatasi seperti sel angka lain, DAN ada penjaga yang menahan sebelum kirim |
| **Set point yang baru diketik hilang tanpa konfirmasi** | `TitikState.adaIsian` tidak membaca kotak `Setpoint`, jadi lembar yang ketujuh set point-nya sudah diisi masih dianggap perawan waktu teknisi menekan back |
| **Kolom grid bernomor tak berurut salah tempat** | `terapkanHasilFoto` memakai `repeatNo - 1`. Kertas bernomor `2, 4, 6` bikin angka kolom `2` mendarat di kolom `4`, dan dua sisanya kebuang di pemeriksaan batas |
| **Penanda baris kembar menyuruh jepret ulang** | Grid & matriks memperlakukan hasil kosong sebagai salah framing. Baris kembar itu bentuk lembarnya — jepret ulang tidak pernah bisa menolong. (Tidak punya jalan masuk hari ini; dipasang sebagai jaring) |

Ditambah satu di pemeta yang sudah disebut §12 sebab 2, tapi dari sisi yang
belum ketutup: **`batasKolom` salah waktu kepala kolom yang hilang ada di
TENGAH.** `X1` & `X4` kejangkar sementara `X2` & `X3` hilang berarti
satu-satunya jarak yang tersisa **tiga kali** lebar kolom, jadi batasnya ikut
tiga kali lipat dan angka di bawah `X2` lolos lalu tersimpan sebagai `X1`.
Kolom tujuannya kosong di baris itu, jadi `_buangSelKembar` tidak punya apa pun
untuk dibandingkan dan `angkaTakTerpetakan` tetap **nol**. Sekarang tiap selisih
pusat dibagi jarak POSISI kolomnya dulu.

> **Jebakan yang ikut tercatat:** test pertama untuk temuan itu **hijau walau
> perbaikannya dicabut**, karena fixture-nya menyisakan dua jangkar yang
> bertetangga (`X4` & `X5`) — dan jarak tersempitnya jadi satu lebar kolom
> secara kebetulan. Syaratnya: **tidak boleh ada dua jangkar bertetangga.**

### Susulan: gerbangnya bisa dilewati dengan MENGHILANGKAN satu kolom opsional

Ketemu review CodeRabbit **sesudah PR-nya ke-merge**, dan temuannya benar.

`calibration_session_id` divalidasi `sometimes|nullable`. Dihilangkan dari
permintaan, `sesiTervalidasi` pulang null tanpa error, `bentukKertas` nggak punya
alat buat ditanya, dan bawaannya `didukung: true`.

Akibatnya: seluruh lembar yang sengaja ditolak — Autoklaf, TIDS, kelima
Enclosure — bisa dikirim ke penyedia AI pihak ketiga **cukup dengan
menghilangkan satu kolom opsional.** Dan `VISION_AKTIF` bawaannya `true`, jadi
ini lubang yang hidup, bukan teoretis.

**Pemisahan `didukung`/`lokal` nggak menutupnya — dia cuma memindahkan
pintunya.** Sapuan `test_tiap_lembar_tak_didukung_ditolak_sebelum_foto_keluar`
juga nggak: dia **selalu membuat sesi**, jadi buta persis di jalur yang nggak
punya profil sama sekali. Kebutaan yang sama dengan penjaga yang dia gantikan —
yang lama berdiri di satu profil, yang ini berdiri di satu bentuk permintaan.

Yang bikin ini paling pantas dicatat: **dua penjaga berturut-turut dibuat khusus
buat menutup kelas kegagalan ini, dan dua-duanya bolong di tempat yang sama.**
Sapuan lintas profil tidak menjamin apa pun tentang permintaan yang tidak punya
profil.

**Ditutup atas keputusan pemilik lab: tanpa sesi = ditolak.** Bawaan `didukung`
jatuh ke `false`; tiap profil menyebutnya eksplisit, jadi yang punya sesi tetap
dapat nilainya sendiri. Fitur "ekstrak tanpa sesi" berikut testnya dicabut, dan
biayanya nol nyata — aplikasi mobile **nggak punya satu pun call site** ke
endpoint ini.

Dua penjaga baru berdiri di dua bentuk permintaan yang beda, karena `nullable`
bikin keduanya sampai ke jalur yang sama:

| Penjaga | Bentuk permintaannya |
|---|---|
| `test_session_id_null_ditolak_sebelum_foto_keluar` | `calibration_session_id: null` eksplisit |
| `test_tanpa_kunci_session_id_ditolak_sebelum_foto_keluar` | kuncinya **nggak ada sama sekali** |

Dibuktikan merah dengan mengembalikan bawaannya ke `true` — dua-duanya jatuh.

### Susulan: `kolom_suhu` bohong di lima lembar

Ketemu waktu mengadu tiap profil ke tabel yang benar-benar dikirimnya. `bentukPindaiFoto()`
bawaannya `kolom_suhu = true` — bentuk lembar pH, yang tiap selnya memuat SEPASANG angka
(pembacaan + °C dicatat bersamaan). Lima lembar cuma punya kolom `pembacaan` tapi masih mengaku
punya kolom suhu: **TITS, Gas Detector, Thermocouple, Termometer Gelas, Thermohygrometer**.

Belum pernah menggigit hari ini karena penanda itu cuma memberi makan endpoint AI Vision cloud,
dan aplikasi mobile tidak pernah memanggilnya lagi. Tapi endpointnya masih hidup, dan yang terjadi
kalau dipanggil sudah tertulis di docblock bawaannya: modelnya diminta membaca kolom yang tidak
ada di kertasnya, lalu mengarang angka supaya kolomnya kelihatan terisi.

Seperti biasa yang bolong justru yang paling baru, dan sebabnya penjaganya berdiri di sisi yang
salah: penanda ini cuma pernah diuji di lembar pH (yang memang benar) dan lembar grid Enclosure.
Sekarang `BentukPindaiFotoCocokTabelTest` **menurunkan harapannya dari kolom tabel yang beneran
dikirim** — bukan dari daftar nama alat — jadi profil ke-21 ikut kesapu tanpa ada yang perlu
ingat. Tiga aturan × 20 profil, dan dibuktikan merah dengan mengembalikan `kolom_suhu` TITS ke
`true`.

---

## 13. Dua workbook master TIDS — 28 Agt 2026

Ditambahkan pemilik proyek bersama dua berkas ber-password (passwordnya dikirim terpisah di
percakapan — **jangan ditulis di repo**):

> *"ok jadi gw ada alat baru ini ya tolong cek aja ya terus bikin kanyak alat alat sebelum nya
> itu ada 2 alat okk okk buatkan dengan baik baik danjuga tolong ini juga hasil dari olah data
> nya yang bener yaa jangan sampai gk jelas gitu ookk"*

| | Isi | Status |
|---|---|---|
| **A** | Cek dua workbook & petakan olah datanya | **BERES** — `docs/pertanyaan-lab-tids-workbook.md` |
| **B** | Olah data (koreksi + budget U95) sesuai master | **BERES** — cocok sampai digit terakhir di DUA sesi contoh, dijaga `TidsMasterTest` |
| **C** | Backend "kayak alat-alat sebelumnya" | **BERES** — `TabelStandarTids` + `TidsCalculator`, pola yang sama dengan `TabelKalibratorSuhu3Alat`/`ThermocoupleCalculator` |
| **D** | Sisi mobile | **BERES** — bentuk mock TIDS, fixture dari server, 9 test, plus SATU BUG diperbaiki (lihat di bawah) |

### Verifikasi

| | |
|---|---|
| `TidsMasterTest` (unit) | 8 test — dua sesi contoh master diadu sel demi sel |
| Suite API di MySQL | 2.268 test · 1 gagal, dan gagal yang **sama persis** muncul di HEAD bersih `03a4d1c` (2.257 test, 1 gagal) — `IdPelangganDiDaftarArsipTest`, soal id folder arsip, nol sentuhan ke TIDS. Bukan regresi; sebabnya ada di jebakan AUTO_INCREMENT di bagian jebakan. |
| `flutter test` | 1240 test · `flutter analyze` bersih |
| `pint` | bersih untuk seluruh berkas yang disentuh |

### Bug sisi mobile yang ketangkap gara-gara ini

`toSubmissionPasangan()` mengirim `titikUkur` mentah, bukan `titikUkurEfektif`. Untuk tiga lembar
pasangan pertama keduanya SELALU sama — set point-nya tercetak di kertas. Lembar TIDS tidak:
kertasnya mencetak tujuh baris Setpoint **kosong**, dan `titikUkur` di situ cuma nomor barisnya
(1..7). Dibiarkan, tiap sesi TIDS terkirim dengan set point 1, 2, 3… — angkanya lengkap, kolom
`Correction` terbit, dan yang salah cuma titik yang diklaim sertifikat. Nol error di sepanjang
jalurnya.

Yang menemukannya bukan pembacaan kode, tapi **bentuk mock TIDS yang selama ini tidak ada**:
`MockLembarKerjaService` diam-diam jatuh ke bentuk pH untuk profil `tids`, jadi tidak ada satu
pun test yang pernah menyuapkan bentuk TIDS asli ke `LembarKerjaState`.

### Dua workbook = dua KELUARGA STANDAR, bukan dua alat baru

Ini yang paling gampang salah baca dari kalimat "ada 2 alat". Dua-duanya berkop
`KALIBRASI TEMPERATURE INDIKATOR DENGAN SENSOR (TIDS)`, bernomor lingkup `LK-285-IDN`, bermetode
`SIDIK-IK-CAL-0503_Rev.6`, dan bertabel CMC **0,86 / 1,4 / 3,1 °C** — satu baris lampiran
akreditasi yang sama. Yang berbeda **standar yang dipakai mengalibrasi**:

| workbook | standar meter | bentuk tabel koreksinya |
|---|---|---|
| `… Recorder Graptech.xlsm` | Temperature Recorder Graptech GL840 | per **KANAL** (CH1..CH20) × tipe sensor |
| `… Yokogawa K,N.xlsm` | Constant 40T & Yokogawa CA 150 | per **tipe sensor** |

Jadi hasilnya SATU profil dengan tiga keluarga standar — pola yang persis sama dengan TITS (dua
workbook: fungsi Measure & Source) dan Enclosure (dua workbook: Recorder & Constant/Yokogawa).
Memecahnya jadi dua profil mustahil: `CalibrationProfileRegistry` melempar `LogicException`
begitu dua profil mengaku ejaan nama alat yang sama.

### Yang dibalik workbook: K1 gugur, bukan terjawab

Kepala kolom PDF berbunyi `0" (UUT1)`…`90" (UUT5)` dan selama ini dibaca sebagai LIMA ALAT dalam
satu lembar — sampai-sampai keputusan "1 sesi 5 UUT vs 5 sesi terpisah" ditahan menunggu jawaban
lab. Dua workbook menulis kolom yang sama sebagai `PRT1`…`PRT5` lalu memakainya `AVERAGE(D:I)` +
`STDEV(D:I)` **per baris**. Satu baris = satu set point; lima kolom = lima ULANGAN.

Akibatnya lembar TIDS ternyata sekeluarga dengan Thermocouple/Gelas/Thermohygro
(`butuhPasanganStandarUut`), dan **tabel Pembacaan Standard akhirnya punya tempat simpan** —
sebelumnya `simpan_ke: null`, artinya 35 kotak yang diisi teknisi tidak pernah sampai ke server.

Label cetaknya TIDAK diubah (`0" (UUT1)` tetap): itu yang tertulis di kertas yang dipegang
teknisi dan yang jadi jangkar sumbu mendatar jalur foto. Yang berubah artinya, dan artinya ditulis
di `sumbu_uut.keputusan_skema = "lima_ulangan"`.

### Empat penyimpangan master yang DITIRU

Keempatnya menggeser U95 dan tidak satu pun memunculkan error. Aturan repo ini sudah dipakai TITS
(`SERTAKAN_DRIFT_MATI`) dan Thermocouple (`type_a_tidak_masuk_budget`): **master direproduksi apa
adanya** karena sertifikat yang sudah diserahkan ke pelanggan lahir dari workbook itu — lalu tiap
penyimpangan melahirkan catatan audit yang menyebut berapa angkanya kalau dibetulkan, DAN
peringatan sesi yang menahan tombol APPROVE.

| | Isi | Arah |
|---|---|---|
| **D1** | `O24` Recorder menunjuk sel tetap `T30` (0,83) — tabel Type K berbunyi 0,67 | U95 lebih BESAR |
| **D2** | `O25` Recorder literal 0,14 — tabel berbunyi 0,44 (K) / 0,76 (N) | U95 lebih kecil |
| **D3** | `N27` Recorder menunjuk `AM9` di tabel KOREKSI (−0,2) — `Tabel_Drift_Recorder` (0,25/0,5) ada & nggak dipakai | U95 lebih kecil |
| **D4** | `AC36` Constant/Yokogawa cuma menjumlah 9 dari 12 komponen | U95 lebih kecil |

**D4 yang paling mendesak dijawab lab**: workbook Recorder untuk alat yang SAMA menjumlah
keduabelasnya. Kalau ketiganya ikut, U95 sesi contoh Yokogawa 1,1411 °C, bukan 1,0674.

### Yang TIDAK ditiru

`IFNA(…,"")` yang bikin sel hilang dibaca NOL. Paling nyata di **PRT PT100 + recorder**: cabang
terakhir kedua rumus jatuh ke `VLOOKUP(…, 100, 0)` di tabel 42 kolom, jadi koreksi meter DAN
koreksi sensor dua-duanya hilang tanpa satu pun error. Kombinasi itu sekarang DIBLOKIR dengan
alasan yang kebaca.

### Bonus: K12 punya jawabannya di sini

Sheet `Variasi axial Dryblok A` & `B` di kedua workbook TIDS **berbeda** — A bertitik 0/50/150
(rentang Isotech −20…150 °C) dengan keseragaman 0,47 & stabilitas 0,0005; B bertitik 300/450/600
dengan keseragaman 0,1 & stabilitas 0,03. Bandingkan dengan workbook Thermocouple, yang dua
sheet-nya identik byte-per-byte dan dua-duanya berisi data blok B (itu isi K12). Angka blok A yang
asli akhirnya ada — **tapi belum dipakai ulang untuk Thermocouple**, karena sertifikat dryblock-nya
belum tentu sama tanggal. Lihat K12.


---

## 14. Alat baru **Timbangan** (Massa) — 31 Agt 2026

Ditambahkan pemilik proyek 31 Agt 2026 bersama tiga workbook master ber-password (ber-password):

> *"kita ada alat baru lagi yaitu jenis nya TIMBANGAN … pastikan harus beres juga olah data nya
> gk ada yang error dan juga aneh aneh"*

| | Isi | Status |
|---|---|---|
| **A** | Backend alat ke-21 (profil, lembar kerja, registry) | **BERES** — `TimbanganProfile`, alat pertama di kelompok **Massa** |
| **B** | Olah data sesuai master (koreksi + DUA budget U95) | **BERES** — 1.099 angka diadu, cocok sampai digit terakhir; `TimbanganMasterTest` |
| **C** | Tabel anak timbangan, CMC, drift | **BERES** — `database/data/tabel-standar-timbangan.json`, tiga snapshot |
| **D** | CMC diadu ke lampiran akreditasi | **BERES** — `TimbanganCmcCocokAkreditasiTest`, 17 pita cocok |
| **E** | Sisi mobile (layar lembar kerja) | **BERES** (31 Agt 2026) — lembarnya kegambar & payloadnya sampai; 13 test baru (`timbangan_lembar_test.dart`, `timbangan_layar_test.dart`). Lima cacat sunyi ditemukan & ditutup, lihat di bawah |
| **F** | Jalur kamera / pindai lembar | **NYALA per tabel** (31 Agt 2026, sesudah kertas masternya dikirim) — Repeatability ON, Accuracy OFF. Tiga cacat sunyi ditutup dulu; lihat di bawah |

### E — lima cacat SUNYI yang ketemu waktu HP disambungkan

Tidak satu pun menghasilkan error. Ini bagian yang paling mahal dari pekerjaan ini, dan urutannya
urutan ketemunya:

| # | Cacat | Kalau lolos |
|---|---|---|
| 1 | Kode kotak empat blok field bertitik **tanpa** awalan `spesifikasi_alat.` | Di HP itu berarti kolom TURUNAN: read-only, tidak pernah ikut payload. **39 kotak** digambar rapi, diisi teknisi dari kertas, lalu hilang waktu tombol kirim ditekan |
| 2 | Titik di dalam `spesifikasi_alat.*` dikirim DATAR | `spesifikasi_alat` kolom JSON tanpa skema, jadi lolos validasi tanpa keluhan — lalu dibaca **nol** kalkulatornya. Komponen Eccentricity nol di setiap sesi |
| 3 | Kedua tabel memakai `peran` sebagai nama blok | Di HP `peran` bukan label bebas: nilainya-yang-bukan-null berarti "lembar pasangan standar/UUT". SELURUH lembar belok ke jalur pasangan — payload berangkat berisi `standar`/`uut` **tanpa satu pun nominal** |
| 4 | Baris Accuracy 50/100 kg bentrok dengan Middle/Maximum Capacity | Empat baris berbagi dua kotak isian; angka yang diketik di satu tabel muncul di tabel satunya |
| 5 | `titik_bisa_diubah` nyala di DUA tabel | `titikKustom` di HP itu SATU daftar untuk seluruh lembar. Menyusun sepuluh titik Accuracy ikut mengubah tabel Repeatability jadi sepuluh baris Middle/Maximum yang tidak ada di kertas mana pun |

Yang menutupnya: awalan `spesifikasi_alat.` + peta bersarang (1 & 2), `grup` menggantikan `peran`
(3, dijaga aturan umum `SemuaProfilLembarKerjaTest::test_peran_tabel_cuma_buat_lembar_pasangan`),
`offset_kunci: 1000` (4), dan `titik_bisa_diubah: false` di Repeatability (5).

Dua kunci bentuk baru lahir dari sini, dua-duanya umum bukan khusus Timbangan:

- **`tabel.simpan_ke: "spesifikasi_alat.<kunci>"`** — isi tabel itu besaran tingkat-SESI, bukan
  titik. HP mengirimkannya sebagai cerminan tabelnya (`{baris: [{titik_ukur, <kode kolom>: […]}]}`)
  dan barisnya TIDAK ikut `measurements[]`. Tanpa ini, sertifikat terbit dengan dua baris titik
  tambahan yang tidak pernah diminta siapa pun — angkanya sah, set point-nya sah, nol error.
- **`tipe: "daftar_angka"`** pada `kolom_baris` — satu kotak, beberapa angka (`20+20+10`). Koma di
  situ koma DESIMAL, bukan pemisah: `20,5+10` wajib jadi dua keping, bukan tiga.

### F — kamera: dibatalkan, lalu DIHIDUPKAN LAGI waktu kertasnya dikirim

Pemilik proyek mengirim cetakan `CALIBRATION RESULT` ketiga master (31 Agt 2026, sesudah keputusan
di bawah), dan cetakan itu membatalkan dua dari tiga alasannya. Yang berlaku sekarang:

| Blok | Kamera | Sebabnya, dari kertasnya |
|---|---|---|
| `keterulangan` | **ON** | Grid sempurna: `No.` 1..10 turun, dua kapasitas ke samping, sub-kolom `Zero (kg)`/`Reading (kg)`. Ketiga jangkarnya tercetak |
| `akurasi` | **OFF** | Daftar MENURUN (`z1`, `m1`, `m1'`, `z2`…), pembedanya tulisan per baris. Pemeta yang ada menjangkar kolom ke nomor pengulangan |

Tiga hal yang harus dibetulkan supaya jangkarnya ada, dan ketiganya cacat SUNYI:

1. **Bentuk tabelnya transposed dari kertasnya.** Kami mengirim kapasitas sebagai baris dan
   pengulangan sebagai kolom; kertasnya kebalikan. Dua jangkar di sumbu yang salah = nol sel tiap
   jepretan. Ini juga yang bikin alasan lama *"kepala kolomnya tidak terjangkau"* keliru — yang
   salah bentuk kami, bukan kertasnya.
2. **Nomor baris polos bikin jangkar LENGKAP TAPI SALAH.** Kertas menomori `1`..`10`, dan angka `1`
   juga muncul di baris penomoran sub-kolom TEPAT DI ATAS isi tabel. Pencarian teks memilih
   kemunculan paling atas → `1` & `2` dari baris itu, `3`..`10` dari kolom `No.` → jumlahnya pas
   sepuluh, tidak ada penjagaan berbunyi, dan SELURUH grid bergeser satu baris. Ditutup
   `_jangkarNomorPolosBaris` (deret utuh, tegak satu kolom, di kiri kolom data — atau nol sel).
3. **Kapasitas uji diturunkan dari `range_max`.** Master gram membantahnya: alat 54 g diuji di
   25 g & 50 g, bukan 27/54. Angka itu masuk rumus lewat `deviasiKurangiNominal` (gram DAN
   substitusi) dan `srTerdekat()`. Sekarang diketik lewat `spesifikasi_alat.keterulangan.*.nominal`.

Satuan ikut jadi jangkar: label sub-kolom ditulis persis seperti tercetak (`Zero (g)` di master
gram), jadi lembar gram yang difoto ke sesi kilogram pulang NOL sel — gagal berisik, bukan
memindahkan `24,9999 g` ke kotak kilogram.

Yang HILANG: lembar ini tidak punya berkas geometri, jadi tidak bisa dipindai satu-halaman-penuh.
Pipeline geometri menurunkan tinggi sel & kotak jangkar SEKALI per lembar, sementara lembar ini
mencampur dua orientasi tabel — `ocr:rangka-geometri` sekarang menolaknya di muka daripada
menerbitkan kertas yang bertentangan dengan bentuknya sendiri.

### F (lama) — kamera: dicoba, lalu dibatalkan hari yang sama

Sempat dinyalakan per-tabel (`lokal: true` + `tabel[].pindai_foto`) dengan alasan bentuk layar
Repeatability memang grid sempurna. Dibatalkan setelah tiga hal terbukti, dan ketiganya bisa dicek
tanpa memegang kertasnya:

1. **Kertasnya belum ada** — `kode_dokumen` lembar ini `null`. Tombol "foto tabel ini" untuk
   formulir yang belum diterbitkan lab menjanjikan sesuatu yang tidak ada.
2. **Kepala kolomnya tidak terjangkau** — `PetaTabelFoto` menjangkar tiap pengulangan ke tulisan
   kepala kolomnya, bawaannya `X1` / `Repeat 1`. Tabel ini tidak mengirim `pengulangan_arah` maupun
   `prefiks_pengulangan`, jadi tiap jepretan pulang NOL sel.
3. **Blok Accuracy tidak sebentuk** — di kertas master dia daftar MENURUN (`z1`, `m1`, `m1'`, `z2`,
   …); grid empat kolom yang digambar layar itu bentuk LAYAR.

Mekanisme per-tabel yang sempat dibuat ikut dibuang: mesin tanpa pemakai lebih buruk daripada tidak
ada mesinnya. Syarat menyalakannya nanti ada di `docs/perintah-frontend-timbangan.md` §6.

**Baris lampiran akreditasi LK-285-IDN no. 12**, kelompok **Massa**, satu-satunya baris di
kelompok itu: *"Timbangan (Elektronik, mekanik)"*, 17 pita CMC dari 0–200 g (0,57 mg) sampai
1800–2000 kg (0,52 kg). Baris CMC-nya sudah ter-seed sejak dulu — yang belum ada cuma profil &
mesin hitungnya, sama persis seperti ketiga alat suhu di §11.

### Tiga workbook = tiga REVISI, bukan tiga alat

| Berkas | Sesi contoh | Basis | Metode |
|---|---|---|---|
| `New_Master_Olda_Timbangan_kg.xlsm` | `011-CAL-525` Bestar 100 kg | kg | langsung |
| `New_Master_Olda_Timbangan_gram.xlsm` | `019-CAL-425` Moisture Analyzer 54 g | g | langsung |
| `TERBARU_Master_Olda_Timbangan_Subtitusi_291025.xlsm` | `0136-CAL-123` Dini Argeo 2000 kg | kg | beban substitusi |

Dua yang pertama tinggal di folder yang namanya sendiri berbunyi *"Temuan No. 34 - (blm rampung
total)"* — kebaca dari tautan luar yang tertanam di workbook ketiga. Yang ketiga bernama "TERBARU"
dan bertanggal 29 Okt 2025.

Godaannya besar membuat tiga profil. Yang membantahnya lampiran akreditasi: **satu baris, satu
nama alat**. `CalibrationProfileRegistry` sendiri melempar `LogicException` kalau dua profil
mengaku ejaan nama yang sama. Jadi: satu profil, tiga varian master
(`VarianMasterTimbangan`), variannya properti SESI. Pola yang sama sudah dipakai TITS, Enclosure,
dan TIDS.

### Bentuk lembarnya BEDA dari 20 alat sebelumnya

Dua puluh alat sebelumnya punya SATU tabel: titik ukur turun, pengulangan ke kanan. Timbangan
punya **tujuh blok** yang tidak sebentuk — Scale Observation, Effect of Tare, Accuracy,
Repeatability, Loading Influence, Hysterisis, Drift — dan cuma satu (Accuracy) yang jadi baris
titik di sertifikat. Empat blok lain menyumbang ke budget atau ke pernyataan terpisah (LOP).

Jalur datar `measurements[i].pembacaan` maupun jalur pasangan standar/UUT dua-duanya tidak
cukup, jadi seluruh sesi dihitung sekali lewat `hitungPerGrup()`. **Nol kolom baru di
`raw_measurements`.**

### DUA ketidakpastian per titik, dua-duanya tercetak

Acuannya ditulis sendiri di sheet `Sekilas Info` ketiga workbook: **NMI Monograph 4 (CSIRO
2010)**, yang memisahkan *Uncertainty of Correction* (koreksi kalibrasi, tanpa keterulangan
pemakaian) dari *Uncertainty of Weighing* (seluruh proses, MEMUAT yang pertama sebagai
komponen). Sertifikat mencetak keduanya — bagian 3 dan bagian 7.

Urutannya searah dan mengikat: Correction dulu, hasilnya jadi bahan Weighing di titik yang sama.

### Angka yang dicocokkan ke master

| Sesi | Titik | U95 Correction titik 1 | U95 Weighing titik 1 | Sumber |
|---|---|---|---|---|
| `011-CAL-525` (kg) | 10 | **0,033 kg** | **0,04251 kg** | lantai CMC / hitungan |
| `019-CAL-425` (gram) | 10 | **0,00057298 g** | **0,00059956 g** | hitungan budget |
| `0136-CAL-123` (substitusi) | 10 | **0,52 kg** | **0,52 kg** | lantai CMC (hitungan 0,2801 / 0,3477) |

Yang diadu bukan cuma angka akhirnya: tiap `ui × ci`, tiap `vi`, `uc`, `veff`, `k`, `U`, `U95`
kedua budget × 10 titik × 3 workbook, plus tiap kolom turunan blok akurasi. **1.099 angka**,
toleransi 5·10⁻⁶.

Yang ikut terbukti di situ: `GumCalculator::agregasiBudget()` yang sudah ada — dengan `veff`
DIPOTONG ke bawah lalu t-student — cocok dengan `TINV(0,05; veff)` Excel di keenam puluh budget
itu. Tidak ada mesin agregasi kedua yang dibuat.

### Penyimpangan master yang SENGAJA ditiru

Sepuluh butir, semuanya di `docs/pertanyaan-lab-timbangan.md`. Yang paling menggeser angka:

1. **`ui` "U of Correction" di budget Weighing** — ketiganya memasukkan ketidakpastian DIPERLUAS
   sebagai komponen BAKU, lalu memperlakukannya beda: kg memakainya mentah, gram membaginya `k`
   (yang benar menurut GUM), substitusi membaginya `√3`. Bedanya **hampir dua kali** di U95
   Weighing (T2).
2. **`ci = 10`** di baris drift Mref master substitusi, tanpa keterangan (T4).
3. **Dua sel silang-kabel** master substitusi: `Sres MID` dibaca dari kolom **Maximum**, dan
   `Sres MAX` dari kolom ketiga yang di workbook itu tidak ada. Menaikkan U95 titik 1 **18%** (T5).
4. **`Rounding of Final Result`** — kg memakai resolusi alat dibagi `2√3`; dua lainnya angka
   tetap `0,5/1000` dibagi `√3` (T8).
5. **Enam baris drift** berlabel pembagi `Ö3` yang rumusnya tidak membagi (T3).

### Yang TIDAK ditiru, dan kenapa

- **Sel kosong dibaca nol.** Tiap `VLOOKUP` dibungkus `IFERROR(…,"")`, jadi nominal anak
  timbangan yang tidak ada di tabel pulang kosong dan kosong ikut dijumlah sebagai nol —
  sertifikat terbit dengan massa standar HILANG, tanpa error. Di sini titik seperti itu
  **diblokir dengan alasan yang kebaca**.
- **Dua sel yang rusak.** Master gram titik 9 membaca rujukan massa tiga baris terlalu jauh (T6);
  master substitusi titik 9 membaca komponen `Weight Standard` dari **workbook lain** lewat
  tautan luar `[3]` yang nilainya tinggal cache (T7). Dua-duanya kerusakan salin-tempel yang
  perilaku benarnya tidak ambigu — sembilan titik tetangga di berkas yang sama melakukannya
  dengan benar. Dihitung BENAR, selisihnya ditulis, dan `TimbanganMasterTest` menegakkan arah:
  hitungan kita harus lebih BESAR, bukan sekadar berbeda.

### Temuan yang paling mahal: tiga snapshot sertifikat anak timbangan

Ketiga workbook memuat **sertifikat anak timbangan yang berbeda untuk keping fisik yang sama**.
Keping E2 100 g: `100,0004 g` (kg) vs `100,000033 g` (gram) vs `99,999984 g` (substitusi) —
selisih kg↔gram **16× ketidakpastian keping itu sendiri**. Dan kolom ketidakpastian keping
0,1 g–500 g di master kg **seribu kali** lebih kecil daripada baris yang sama di master gram,
sementara baris 1 kg ke atas di berkas yang sama cocok persis.

Ketiganya disimpan dan dipilih per sesi, supaya tiap sesi bisa dihitung ulang jadi angka yang
sama dengan kertas yang menerbitkannya. Mana yang berlaku = **T1**, dan itu keputusan manajer
teknis lab.

### Dugaan awal yang KELIRU, dicatat supaya tidak diulang

Sempat disimpulkan bahwa pita CMC I..Q (200–2000 kg) **di luar** lampiran akreditasi, dan
peringatan sesi sempat ditulis atas dasar itu. **Salah** — bacaan tabel lampiran terpotong di
baris 45; lampiran no. 12 memang berlanjut sampai 1800–2000 kg, 17 pita, dan cocok angka demi
angka dengan `DATABASE!R5:T21`. Kalau dibiarkan, tiap sesi kapasitas besar terbit dengan
peringatan "di luar akreditasi" yang tidak benar — dan peringatan palsu melatih admin menekan
"setujui tetap" tanpa membaca, kelas kerusakan yang persis sudah ditulis di §9.

Yang menutupnya sekarang `TimbanganCmcCocokAkreditasiTest`: dua berkas diadu baris demi baris,
jadi salah satu yang digeser tanpa yang lain langsung merah.

### Hitung ulang: kejadian ketujuh dicegah, bukan ditunggu

Pola yang sudah menggigit enam kali (Viscometer, Gas Detector, TITS, Enclosure, tiga alat suhu,
lalu perintah `kalibrasi:hitung-ulang` yang "sukses" tanpa menghitung apa pun) ditutup
BERSAMAAN dengan profilnya, bukan ditemukan belakangan:
`App\Support\TimbanganMentah` disambung ke DUA jalur (`CalibrationValidator` &
`HitungUlangSesi`), dan di perintah itu blok Timbangan diperiksa **duluan** — `GridSensorMentah`
balik `[]` cuma kalau tidak ada `peran_sensor` sama sekali, dan kosakata Timbangan
(`z1`/`m`/`m_aksen`/`z2`/`nominal`) tetap punya `peran_sensor`.

Dibuktikan MENGGIGIT: dengan `TimbanganMentah::dari()` dimatikan,
`HitungUlangSemuaSesiTest` langsung merah dan menyebut ketiga sesi berikut nama alatnya —

```
011-CAL-525  [Timbangan (Elektronik, mekanik)] → hitung_ulang_gagal
019-CAL-425  [Timbangan (Elektronik, mekanik)] → hitung_ulang_gagal
0136-CAL-123 [Timbangan (Elektronik, mekanik)] → hitung_ulang_gagal
```

### Satu bug yang ditangkap penjaga waktu dikerjakan

`EquipmentFactory` mengundi `nama_alat` dari empat nama generik, dan salah satunya
**"Timbangan"** — nama yang sampai hari itu memang tidak diklaim profil mana pun. Begitu
`TimbanganProfile` lahir, satu dari empat fixture acak mendarat di lembar Timbangan, dan karena
namanya diundi yang merah **bergantian tiap jalan**: Sertifikat, Masa Berlaku, Pembacaan
Mustahil — sebelas test yang sama sekali tidak berhubungan dengan Timbangan.

Yang bikin ini pantas dicatat: peringatannya **sudah tertulis di berkas itu sendiri**, satu baris
di atas daftarnya (*"JANGAN pakai nama yang sama dengan `namaAlatKemampuan()` profil mana pun"*) —
persis bentuk yang sama dengan jebakan `calibration_method_id` di §Jebakan. Diganti
`Dial Indicator`, dan alasannya ditulis di tempat daftarnya.

### Dua bug SAYA sendiri di rumus LOP, ketangkap membaca ulang master

Bukan penyimpangan lab — dua-duanya salah saya, dan dua-duanya lolos dari test parity budget
karena LOP memang tidak diadu di situ. Yang menangkapnya membaca ulang `D155` master sel demi sel
sesudah semua budget hijau.

1. **`U(C max)` diambil dari U95 yang sudah dilantai CMC.** Master melihat
   `VLOOKUP(Cmax, Tabel_U_Correction, 3)`, dan kolom ketiga tabel itu berisi `k · uc` — bukan
   baris `U95% Sertifikat` dua baris di bawahnya. Di sesi kg lantai CMC 0,033 kg menang atas
   hitungan 0,0240 kg, jadi LOP terbit **0,0885 alih-alih 0,0795 kg — 11% terlalu besar**.
2. **`Maximun STDEV` diambil dari lantai `Sres` budget.** Di varian substitusi lantai itu memang
   sengaja disilang-kabel (T5), jadi mencampurnya melesetkan LOP
   2,26 × (0,041 − 0,0316) = **0,0212 kg**.

Pelajarannya bukan "kurang teliti": budget yang cocok 1.099 angka **tidak** membuktikan angka di
luar budget benar. Sekarang LOP, rentang eksentrisitas, dan histeresis ikut diadu ke master, plus
dua test yang MENGGIGIT — satu memastikan titik ber-|C| terbesar sesi kg memang yang U95-nya
dilantai (kalau tidak, test-nya berhenti membedakan dua angka itu), satu lagi memastikan
silang-kabel T5 masih ada di lantai budget dan TIDAK bocor ke `stdev_terbesar`.

### Sisi mobile: kenapa BELUM, dan apa yang sudah siap menerimanya

**Bukan dikecilkan ruang lingkupnya — kepentok alat.** Container sesi ini tidak punya toolchain
Flutter (`flutter: command not found`), sementara `sidik-calibration-mobile` punya **162 berkas
test**. Menulis layar baru yang tidak bisa dikompilasi maupun dijalankan test-nya, lalu
mendorongnya ke suite sebesar itu, lebih berbahaya daripada handoff yang jelas — dan
`[[sidik-fe-test-generator]]` memang mensyaratkan test menyertai tiap pekerjaan FE.

Yang sudah diperiksa dan **tidak perlu dibangun ulang** di sisi HP:

- **Tabel dua sub-kolom sudah didukung.** `TabelHasil.kolom` (`List<KolomTabelHasil>`) memang
  lahir buat sel pH yang isinya DUA angka (pembacaan + °C). Blok Keterulangan Timbangan
  (`zero` + `pembacaan` per pengulangan) memakai bentuk yang sama persis.
- **`pengulanganArah`, `peran`, `sumbuPengulangan` sudah ada** — dipakai lembar TIDS & ketiga
  alat suhu. Label `z / m / m' / z'` blok Akurasi tinggal ikut jalur itu.
- **Payload non-datar sudah punya tempatnya.** `LembarKerjaSubmission.measurementsGrid`
  (JSON mentah, dipakai Enclosure) yang akan membawa `measurements[].nominal` + empat
  pembacaannya; `measurements` datar tidak perlu disentuh.

Jadi sisa pekerjaannya pemetaan + layar + test, bukan kemampuan baru di model.

### Kamera SENGAJA belum

`bentukPindaiFoto()` memulangkan `didukung: false`. Tujuh blok yang tidak sebentuk tidak bisa
diungkapkan lewat `kolom_suhu` / `standar_di_baris` yang cuma memodelkan satu tabel datar.
Dibiarkan `true`, prompt & skema JSON yang dikirim ke pembaca foto dibangun untuk tabel yang
tidak ada di kertasnya — dan yang balik bukan error, tapi angka yang dikarang supaya kolomnya
kelihatan terisi. Alasan yang sama persis dipakai lembar Autoklaf & grid Enclosure.

### Sertifikatnya: delapan bagian, bukan tabel empat kolom

Yang terakhir dikerjakan, dan yang paling gampang dikira sudah beres karena lembarnya memang
terbit rapi. Sertifikat Timbangan di master (`SERTIFIKAT` di ketiga workbook) punya **delapan**
bagian, dan cuma satu (§3 ACCURACY) yang bentuknya mirip tabel `Standard | UUT | Correction`.
Lewat jalur generik, tujuh bagian sisanya hilang tanpa satu pun error — lembarnya tetap bernomor,
ber-QR, dan tinggal seperdelapan isinya.

Arsitekturnya ikut preseden **Autoklaf**: satu kunci di snapshot (`timbangan`) + satu cabang di
`resources/views/sertifikat/pdf.blade.php`. Bedanya, Autoklaf punya kolom sesi sendiri
(`hasil_autoclave`) sementara Timbangan tidak — angka jadinya (STDEV keterulangan, selisih tiap
posisi, perbandingan histeresis) tidak pernah tersimpan, cuma masukannya yang ada di
`spesifikasi_alat`. Jadi bloknya **disusun waktu sertifikat terbit** lalu dibekukan, dan test
mengunci §3-nya ke isi `uncertainty_calculations` supaya PDF, Excel, dan API tidak pernah bisa
memuat dua generasi angka.

Peta lengkap sel-per-sel, empat penyimpangan dari master berikut alasannya, dan aturan desimalnya
ada di `docs/perintah-frontend-timbangan.md` §5. Pertanyaan lab baru: **T14** (tiga workbook
memformat sel yang sama dengan jumlah desimal yang berbeda — §6 substitusi bahkan nol desimal,
jadi LOP 13,66 kg terbit `± 14 kg`).

---

## 15. Alat baru **kelompok Waktu dan Frekuensi** — 1 Sep 2026

Tiga workbook master turun sekaligus (`Master Olda Tachometer.xlsm`,
`Master Olda Centrifuge.xlsm`, `Master Olda Timer dan Stopwatch.xlsm`, semuanya
ber-password). Ketiganya baris lampiran akreditasi LK-285-IDN yang selama ini
kosong: **no. 37 Timer/Stopwatch, no. 38 Centrifuge, no. 39 Infrared
Tachometer** — dan dengan ini kelompok "Waktu dan Frekuensi" **lengkap**.

Baris CMC ketiganya **sudah ter-seed sejak dulu** lewat
`CalibrationCapabilitySeeder` yang membaca lampiran akreditasi, dan angkanya
cocok persis dengan tabel `DATABASE` di masing-masing workbook. Jadi tidak ada
seeder kemampuan baru — yang belum ada cuma profil & mesin hitungnya.

### Berkas yang dibuat/diubah

Disebut SEBELUM mengetik, sesuai §12:

| Berkas | Isi |
|---|---|
| `database/data/tabel-standar-{putaran,waktu}.json` | tabel sertifikat kalibrator, drift, human reaction — **digenerate skrip** |
| `database/data/sesi-master-waktu-frekuensi.json` | tiga sesi contoh, digenerate skrip |
| `app/Services/Calibration/TabelStandar{Putaran,Waktu}.php` | pembaca tabel + penjagaan "tidak ketemu = null" |
| `app/Services/Calibration/{Putaran,Waktu}Calculator.php` | dua mesin hitung |
| `app/Services/Calibration/Profiles/ProfilPutaran.php` | basis bersama Tachometer & Centrifuge |
| `…/Profiles/{Tachometer,Centrifuge,TimerStopwatch}Profile.php` | tiga profil |
| `app/Support/WaktuMentah.php` | penyusun ulang dua deret waktu |
| `database/seeders/WaktuFrekuensiSeeder.php` | tiga sesi contoh, angkanya DIHITUNG |
| `database/ocr-templates/{tachometer,centrifuge,timer_stopwatch}-v1.json` | rangka geometri (`terverifikasi: false`) |

**Nol kolom baru di `raw_measurements`** — sumbu `peran_sensor`/`sensor_ke` yang
sudah ada cukup, dan blok tingkat-sesi masuk `spesifikasi_alat`. Alat ke-22..24
berturut-turut mendarat tanpa migrasi.

### Dua bentuk, bukan tiga

Tachometer & Centrifuge berbagi **satu** mesin hitung: sheet `PERHITUNGAN` kedua
workbook identik baris demi baris, sampai ke data contohnya — workbook Tachometer
bahkan masih menyimpan tautan luar ke `Master Olda Centrifuge.xlsm` sebagai jejak
bahwa ia disalin dari sana. Yang benar-benar membedakan cuma pita CMC dan judul
lembarnya. Titiknya **deret datar**, jadi tidak butuh kelas `*Mentah`.

Timer/Stopwatch berdiri sendiri: satu titiknya **dua deret waktu** yang ditekan
berbarengan, tiap ulangan ditulis di empat kotak J/M/S/ms. Itu bentuk kedelapan
yang butuh penyusunan ulang, dan `WaktuMentah` ditulis **bersamaan** dengan
profilnya — bukan ditemukan belakangan lewat `hitung_ulang_gagal`.

### Pembuktiannya: 464 nilai, 5·10⁻⁶

Reimplementasi Python diadu ke ketiga workbook sel demi sel SEBELUM satu baris
PHP ditulis. **Setiap** selisih yang muncul punya penjelasan — tidak ada satu pun
yang dibiarkan. Yang menegakkannya di CI: `WaktuFrekuensiMasterTest` (16 test,
402 asersi) mengadu tiap kolom turunan tiap titik DAN tiap komponen budget tiap
blok, bukan cuma U95 akhirnya.

Satu temuan yang menyenangkan: master memakai `TINV(0,05; veff)` dan Excel
**memotong** derajat kebebasan ke bilangan bulat — jadi `GumCalculator::agregasiBudget()`
yang sudah memotong ke bawah (GUM G.4.1) cocok dengan master **tanpa satu pun
penyesuaian**. Dibuktikan di blok 5 Tachometer: `k` master `1,9725950790996611`
= `TINV(0,05; 189)`, bukan `TINV(0,05; 189,5179)`.

### Empat kerusakan master yang TIDAK ditiru

Semuanya membuat U95 master terbit lebih **kecil**, dan perilaku benarnya tidak
ambigu — blok tetangga di berkas yang sama, atau workbook saudaranya, melakukannya
dengan benar:

1. **Blok 5 Tachometer rusak di tiga tempat sekaligus** — pita sertifikat meleset
   satu baris (`F15` alih-alih `F18`), `u_drift` menunjuk `'[1]Drift Std
   Kalibrator'!K54` (sel KOSONG di workbook LAIN, ter-cache 0), dan pengulangannya
   menunjuk baris kosong. U95 master 1,69 rpm lawan 4,04 rpm yang benar.
2. **Blok 1 Centrifuge** memakai `PERHITUNGAN!G34` (satu sel) sementara sepuluh
   blok lain memakai `MAX(...)` sebaris penuh — dan workbook Tachometer memakai
   `MAX(G34:L34)` di blok yang datanya sama persis.
3. **Kolom `K` tabel drift** cuma berrumus di 5 dari 15 baris (rpm) dan 4 dari 13
   (waktu). Dilengkapi: 2,25 → 2,75 rpm, 298 → 322 ms.
4. **`uHRTB` Timer** `MAX(N21:N22)` — dua dari empat operator, sementara sel
   sebelahnya `P23 = MAX(P19:P22)` mencakup keempatnya.

Arah keempatnya ditegakkan test: hitungan kita wajib **lebih besar**, bukan
sekadar berbeda.

### Lima titik hantu, diblokir

Master Timer punya sepuluh blok set point; **lima kosong seluruhnya** — dan sel
kosong yang dibaca nol tetap melahirkan `CORRECTION = 30 ms` yang tercetak persis
seperti titik sungguhan. Kelimanya diblokir dengan alasan yang kebaca, tidak
pernah ditiru. Dijaga `test_titik_hantu_timer_diblokir`.

### Yang perlu jawaban lab

**Tiga belas** pertanyaan bernomor di `docs/pertanyaan-lab-waktu-frekuensi.md`.

> **Diputuskan 1 Sep 2026.** Pemilik proyek: *"rumus yang ada di Excel itu yang
> dipakai."* Arahan itu menutup **§4, §5, §7, dan §11** — keempatnya dengan
> membenarkan perilaku yang sudah berjalan, bukan mengubah kode.
>
> Yang **tetap terbuka** dan tidak bisa ditutup arahan itu, karena keduanya
> bukan soal rumus melainkan soal dokumen yang sudah dipegang pelanggan:
>
> - **§10** — sertifikat Tachometer yang sudah terbit memakai tanda koreksi
>   terbalik. Terbitkan ulang, atau berlaku maju?
> - **§13** — kalimat faktor cakupan mencetak satu `k` untuk baris yang `k`-nya
>   beda. Saran paling kecil risikonya: tambah "≈".
>
> Ditambah **§8 & §9** (pembagi drift dan jumlah hari drift — ditiru, belum
> dikonfirmasi) dan **satu permintaan DATA**: workbook Timer yang keempat
> bloknya hidup, supaya titik ke-2+ punya pembanding.

Yang terbesar:

- **§4** — arah pemutusan seri nominal **berbeda** antar kelompok: rpm ke atas
  (80 → 100, 150 → 200), waktu ke bawah (900 s → 600). Ditiru masing-masing;
  menyeragamkannya menggeser koreksi satu titik sebesar 10 ms.
- **§5** — master Timer cuma punya SATU blok yang menghitung; empat sisanya
  `#REF!` dengan penjumlahan yang memotong dua komponen. Artinya hitungan kita
  **belum bisa dibuktikan** di titik ke-2 dan seterusnya. Diminta satu workbook
  Timer yang keempat bloknya hidup.
- **§7** — blok 5 Centrifuge mengukur 15000–25000 rpm, **di luar** pita
  akreditasi yang berhenti di 9000 rpm, dan master tetap memakai CMC 1,6 rpm.
  Diangkat jadi peringatan sesi yang harus dilewati admin secara sadar.

### Yang belum: kertas & kamera

Ketiga workbook sudah disapu untuk pola `SIDIK-FM-…` dan yang ketemu cuma
`SIDIK-FM-CAL-2403_Rev. 0` — footer sertifikat bersama, bukan nomor lembar
kerjanya. Jadi `bentukPindaiFoto()['didukung'] = false` dan berkas geometrinya
lahir `terverifikasi: false`. **Input manual dulu**; jalur kamera dibuka begitu
kertasnya turun.

Untuk Timer ada alasan kedua yang lebih tajam: satu ulangan ditulis di EMPAT
kotak yang harus dibaca sebagai satu angka, dan satu kotak yang terbaca meleset
satu kolom mengubah waktunya ribuan kali lipat — tetap kelihatan seperti angka
yang sah.

Serah-terima frontend: `docs/perintah-frontend-waktu-frekuensi.md`.

---

## 16. Data pelanggan — nama PT & alamat (2 Sep 2026)

Permintaannya: teknisi berhenti mengetik ulang nama & alamat PT, **tanpa** memasukkan data yang
tidak bisa dipertanggungjawabkan ke sertifikat.

### A. Yang sudah ada — jangan dibangun ulang

Ditelusuri sebelum menulis kode, dan **seluruh rangkanya sudah lengkap server→HP**: enam kelas di
`app/Services/Direktori/` (kontrak, driver Google Places, driver Nominatim, berlapis, bercache,
pemilih driver), tiga endpoint (`GET /customers/direktori`, `GET /customers/lookup`,
`POST /customers/cepat`), `config/services.php:165`, dan di sisi HP
`customer_lookup_service.dart` + `pelanggan_baru_screen.dart` lengkap dengan string l10n ID & EN.

Skema `customers` juga sudah punya penjaganya: `nama_normal` (penjaga kembar), `sumber`,
`dibuat_oleh_user_id`, `direktori_ref`.

**Yang kurang isinya, bukan kodenya.**

### B. Yang tidak bisa disediakan, dan kenapa

Permintaan awalnya memuat "daftar nama PT beserta alamat lengkap seluruh Indonesia untuk ditanam
sebagai data awal". Itu **tidak bisa dipenuhi**, dan alasannya bukan formalitas:

- **AHU Online** (Kemenkumham) memegang nama badan hukum resmi, tapi **tidak punya API publik**;
  scraping-nya melanggar ketentuan pemakaian.
- **Google Places** dan **OpenStreetMap** punya API, tapi isinya **alamat peta, bukan alamat
  akta** — persis yang sudah ditulis komentar `config/services.php:147`.
- **OSS/BKPM** cuma buat mitra berizin.

Jadi tidak ada sumber yang bisa dikueri yang memuat nama badan hukum **sekaligus** alamat
terverifikasi. Yang bisa ditulis dari ingatan itu **karangan** — dan karangannya berbentuk wajar
(`Jl. Raya … KM 27, Kawasan Industri …`), jadi tidak ada yang curiga saat diperiksa.

Yang mengunci semuanya: `certificates.snapshot` membekukan data pelanggan saat sertifikat terbit,
jadi **alamat salah tidak bisa ditarik**. Memperbaiki `customers` besok tidak memperbaiki
sertifikat yang sudah dipegang pelanggan. Untuk lab terakreditasi SNI ISO/IEC 17025 itu temuan
audit, dan kelas kesalahan yang paling sulit ketahuan karena kelihatan benar.

### C. Milestone A — impor pelanggan historis lab · **BERES** (2 Sep 2026)

`php artisan customers:impor {berkas} --organization= --oleh= --sumber= --uji-coba --laporan=`

Tiga keranjang, dan yang meragukan **berhenti di laporan, bukan di database**: `baru` (ditulis),
`kembar_pasti` (dilewati), `perlu_tinjau` (TIDAK ditulis), plus `ditolak` untuk baris yang tidak
terbaca. Serah-terima operator: `docs/perintah-impor-pelanggan.md`.

Nol kolom baru, nol dependensi baru, nol perubahan di jalur tulis yang sudah ada.

**Enam jebakan yang dijaga test, semuanya gagal TANPA error kalau lolos:**

1. **Pemisah `;`.** Excel berlokal Indonesia menulis begitu. Dibaca dengan `,`, seluruh berkas jadi
   SATU kolom bernama `nama;alamat;telepon` dan yang lahir 300 pelanggan bernama sampah. Pemisahnya
   ditebak dari **baris header saja** — alamat penuh koma bikin `,` menang telak di seluruh berkas.
2. **`levenshtein()` PHP menyerah di atas 255 byte dan mengembalikan −1.** Dan `−1 <= 2` itu BENAR,
   jadi tanpa penjaga tiap nama panjang jadi "mirip" dengan tiap nama panjang lain.
3. **`PT` vs `CV` jaraknya cuma 2** (`UD` vs `PD` cuma 1). Tanpa penjaga bentuk badan usaha,
   keduanya muncul berpasangan di layar tinjauan sebagai "nyaris sama" — dan itu yang paling
   gampang di-"gabung saja". Dua badan hukum, dua NPWP.
4. **Soft delete tetap memegang unique index.** `customers_organization_id_nama_unique` jalan di
   baris yang `deleted_at`-nya terisi juga. Tanpa `withTrashed()`, pelanggan yang pernah dihapus
   terbaca "belum ada", lalu database menolak insert-nya di tengah transaksi dan **semua** baris
   lain ikut batal.
5. **Telepon jadi notasi ilmiah.** Excel menyimpan `081234567890` sebagai angka →
   `8.1234567890E+11`. Dikosongkan + peringatan, bukan disimpan: yang tersimpan kelihatan wajar di
   kolom sempit, tapi tidak ada nomor di baliknya.
6. **Riwayat audit tanpa penanggung jawab.** `Diaudit` mengambil pelakunya dari `Auth::id()`, dan
   di baris perintah itu selalu kosong. `--oleh` diteruskan ke sana, kalau tidak impor 500
   pelanggan mendarat di `audit_logs` sebagai 500 pembuatan "oleh entah siapa".

**Tiga janji yang dikunci test:** idempoten (jalan kedua nol baris baru), `perlu_tinjau` tidak
pernah menyentuh database, dan impor **tidak pernah meng-update** baris yang sudah ada — satu
jalan ulang dengan berkas lama tidak boleh menimpa alamat yang sudah dibetulkan admin.

**Kenapa CSV saja, bukan xlsx.** Membaca xlsx butuh PhpSpreadsheet, dan yang dibeli cuma satu
langkah manual ("Save As CSV") untuk perintah yang jalan beberapa kali seumur hidup lab. Kalau
suatu saat lab memintanya, yang ditambah pembaca baru — pemilah, laporan, dan perintahnya tidak
perlu berubah.

### D. Milestone B — nyalakan driver direktori · **MENUNGGU KEPUTUSAN BIAYA**

**Nol kode.** Keempat variabel `DIREKTORI_PERUSAHAAN_*` sudah ada di `.env.example`, dan `auto`
(Google dulu, OSM di belakang) sudah didukung `PilihanDriver`. Yang tersisa satu baris `.env` plus
API key Places.

Tapi itu **membatalkan K16** ("keputusan pemilik proyek 31 Agt: nol tagihan"), jadi bukan keputusan
yang boleh diambil sendiri. Lihat pertanyaan P1 di `docs/pertanyaan-lab-data-pelanggan.md`.

Kalau disetujui, yang **wajib** menyertainya: batas kuota dipasang di konsol penyedia (cache cuma
melindungi dari pencarian berulang, bukan dari pencarian baru yang membanjir), key tidak pernah
masuk APK, dan harga/kuota diverifikasi **saat itu** — angka di komentar config ditulis per Maret
2025.

### E. Milestone C & D — belum dikerjakan

C (perapian & penggabungan kembar) dan D (status verifikasi alamat) menunggu A dipakai dulu dengan
data sungguhan. Rinciannya di `docs/pertanyaan-lab-data-pelanggan.md`.

**Yang tidak boleh dilanggar waktu C dikerjakan:** penggabungan **tidak menyentuh**
`certificates.snapshot`. Sertifikat yang sudah terbit tetap memuat data lama — itu benar, bukan
bug.

### F. Direktori lokal — 10.320 PT bisa dicari tanpa keluar server (2 Sep 2026)

Pemilik proyek mengirim dua berkas: **Kawasan Industri Jababeka** (450 PT, sumbernya blog
Rotogravure bertanggal 4 Okt 2020) dan **Indonetwork Jawa Barat** (9.870 PT, hasil pengambilan 333
halaman situs Indonetwork, 2 Sep 2026). Permintaannya: teknisi & admin tinggal cari nama PT,
alamatnya ikut — **tanpa bikin APK maupun panel admin berat**.

**Rancangan yang paling kelihatan benar justru yang paling merusak.** Menyeed 10.320 baris ke
`customers` akan lolos semua test dan kelihatan berhasil, lalu:
`lib/services/simpanan_pelanggan.dart` menyalin SELURUH daftar pelanggan ke SharedPreferences HP
tiap teknisi (supaya pemilih pelanggan jalan di pabrik nol sinyal), dan SharedPreferences dibaca
**utuh ke memori tiap aplikasi nyala**. Diukur dari berkas aslinya: **1,36 MB JSON**, diurai tiap
buka aplikasi, selamanya. Ukuran unduhan APK tidak berubah — yang berubah waktu nyalanya, dan itu
tidak kelihatan dari mana pun sampai ada yang mengeluh lemot.

Yang dibangun: tabel rujukan **terpisah** `direktori_lokal` (tanpa `organization_id` — isinya data
publik, bukan data lab), dibaca lewat driver baru yang **memenuhi kontrak `DirektoriPerusahaan`
yang sudah ada**. Akibatnya **nol berkas berubah di sisi HP**: `GET /customers/direktori` sudah
dipanggil `cariDirektori()`, dan atribusinya sudah dirender di `pelanggan_baru_screen.dart:458`.

Lapis lokal ditaruh **paling depan, selalu**, apa pun setelan drivernya. Aman karena tiga hal: nol
jaringan/kuota/tagihan; nol hasil bukan jawaban akhir buat `DirektoriBerlapis` jadi cakupan tidak
berkurang; dan tabel kosong bikin `tersedia()` false sehingga pemasangan yang belum mengimpor
berperilaku **sama persis** seperti sebelum fitur ini ada. Yang ikut didapat: pencarian yang ketemu
lokal tidak pernah sampai ke Google, jadi lapis ini justru **mengurangi** request berbayar.

**Satu bug nyata ketemu waktu membangunnya, dan bentuk gagalnya paling buruk:**
`AppServiceProvider` memanggil `tersedia()` waktu membangun `DirektoriPerusahaan`, dan
`GET /api/health` menyelesaikan `DirektoriPerusahaan` — jadi pemasangan yang migrasinya belum jalan
bikin **health membalas 500**, endpoint yang justru dipakai buat mendiagnosis kenapa pemasangannya
belum benar. Ditutup dengan menelan kegagalan BACA jadi 0, dan test-nya dibuktikan merah dulu.

Isinya **petunjuk, bukan kebenaran** — kedua sumber memperingatkan dirinya sendiri (Jababeka: "banyak
perusahaan sudah pindah, berganti nama, atau tutup"; Indonetwork: "keakuratannya bervariasi"). Layar
teknisi memajang "Belum diverifikasi — cocokkan dengan surat pesanan sebelum dipakai di sertifikat",
dan itu bukan hiasan: `certificates.snapshot` bikin alamat salah **tidak bisa ditarik**.

Baris jadi data lab HANYA setelah teknisi memilihnya — lahir sebagai `customers` baru dengan
`sumber`, `dibuat_oleh_user_id`, dan `direktori_ref` berawalan `lokal:`.

**Pemasangan di produksi terpaksa lewat boot, dan sebabnya di luar kendali kode.** Rencana awalnya
satu perintah manual sekali seumur hidup lewat Render Shell — ternyata **paket gratis Render tidak
menyediakan shell sama sekali** (*"Shell is not supported for free compute plans"*). Jadi impornya
disambungkan ke `docker/entrypoint.sh` di belakang `--lewati-kalau-terisi`, yang memeriksa ISI tabel
sebelum membaca berkas: boot pertama membayar penuh, boot berikutnya cuma dua query `COUNT`.
Diperiksa isinya, bukan penanda "sudah pernah jalan", supaya database yang direset terisi lagi
sendiri — tanpa shell, tidak ada jalan lain membetulkannya. Impor yang gagal **tidak menjatuhkan
boot**: direktori ini fitur kenyamanan, dan menukarnya dengan seluruh server yang dipakai teknisi di
lokasi adalah pertukaran yang salah arah.

**Catatan kepatuhan, diangkat bukan didiamkan:** data Indonetwork hasil pengambilan 333 halaman
situs, sementara §10 no. 3 dokumen strategi pelanggan melarang scraping situs direktori. Berkasnya
sudah ada di tangan pemilik proyek dan pemakaiannya keputusan dia; dicatat di sini supaya kalau
ditanya asesor jawabannya sudah tertulis. Serah-terima: `docs/perintah-direktori-lokal.md`.

---

## 17. Alat baru **Micrometer** (Panjang) — 4 Sep 2026

Empat workbook master turun sekaligus (`Master_Olah_Data_Micrometer_025mm.xlsm`,
`_2550mm`, `_5075mm`, `_75100mm`, semuanya ber-password). Pemilik proyek
menyebutnya "4 alat baru" — **ternyata satu alat, empat rentang ukur**: baris
lampiran akreditasi LK-285-IDN **no. 34 Micrometer**, kelompok **Panjang** — dan
yang pertama BERPROFIL di kelompok itu.

Yang membuktikan itu satu alat: sheet `PERHITUNGAN` dan `PERHITUNGAN U95%`
keempat workbook identik baris demi baris, tabel balok ukurnya identik (32
keping, diadu otomatis oleh skrip generatornya), dan yang berbeda cuma pita
CMC, kapasitas, serta balok ukur yang dipakai. Jadi **satu profil dengan empat
pita**, bukan empat profil — pola yang sama dengan `TimbanganProfile`.

Baris CMC-nya **sudah ter-seed sejak dulu** lewat `CalibrationCapabilitySeeder`
yang membaca lampiran akreditasi, dan angkanya (0,83 / 0,87 / 0,91 / 0,91 µm)
cocok **persis** dengan `DATABASE!S5:T8` keempat workbook. Jadi tidak ada
seeder kemampuan baru.

### Berkas yang dibuat/diubah

Disebut SEBELUM mengetik, sesuai §12:

| Berkas | Isi |
|---|---|
| `database/data/tabel-standar-micrometer.json` | 32 balok ukur + 4 pita CMC + tetapan — **digenerate skrip** |
| `database/data/sesi-master-micrometer.json` | empat sesi contoh, digenerate skrip |
| `docs/skrip/gen-{tabel-standar,fixture,sesi}-micrometer.py` | tiga generator |
| `app/Services/Calibration/TabelStandarMicrometer.php` | pembaca tabel + penjagaan "tidak ketemu = null" |
| `app/Services/Calibration/MicrometerCalculator.php` | mesin hitung, 9 komponen tingkat-sesi |
| `app/Services/Calibration/Profiles/MicrometerProfile.php` | bentuk lembar + `hitungPerGrup()` |
| `app/Support/MicrometerMentah.php` | penyusun ulang tumpukan balok + deret pembacaan |
| `database/seeders/MicrometerSeeder.php` | **tiga** sesi contoh (dari empat varian — §21), angkanya DIHITUNG |
| `database/ocr-templates/micrometer-v1.json` | rangka geometri, digenerate `ocr:rangka-geometri` |
| `CalibrationProfileRegistry`, `CalibrationValidator`, `HitungUlangSesi`, `CalibrationController` | pendaftaran + dua jalur hitung ulang + jalur simpan |
| `tests/Unit/MicrometerMasterTest.php` + `tests/Fixtures/micrometer-master.json` | adu ke empat master |

**Nol kolom baru** di `raw_measurements` — sumbu `peran_sensor`/`sensor_ke`
cukup (`mikro_balok` / `mikro_pembacaan`), dan blok tingkat-sesi (pra-evaluasi,
suhu, kapasitas, resolusi) masuk `spesifikasi_alat`. Alat kelima berturut-turut
yang mendarat tanpa migrasi.

### Rumusnya dibuktikan dulu, baru ditulis

53 nilai diadu ke keempat workbook pada toleransi 5·10⁻⁶ — sembilan komponen
budget, `uc`, `veff`, `k`, `U95`, plus rumus drift dari tanggalnya sendiri.
Semuanya cocok. Termasuk konfirmasi bahwa `TINV` Excel memotong `veff` ke
bilangan bulat, yang sudah dilakukan `GumCalculator::agregasiBudget()`.

### Temuan yang mengubah angka tercetak

Lengkapnya di `docs/pertanyaan-lab-micrometer.md`. Dua yang paling tajam:

1. **Sesi 0-25 mm master terbit DI BAWAH lantai CMC-nya sendiri** — 0,735 µm
   padahal pitanya 0,83 µm. Rantainya: satuan tersetel `inch` → kapasitas
   25 × 25,4 = 635 mm → jatuh di luar keempat pita → lookup CMC memulangkan
   teks `"cek range"` → `MAX()` Excel mengabaikan teks → U95 terbit telanjang.
   **Persis bahaya yang sudah ditulis di permintaan 1**, sekarang terbukti
   terjadi di master lab sendiri. Kode memblokir sesi seperti itu.
2. **Umur drift dari `NOW()`** — U95 sesi yang sama tidak pernah terulang.
   Keempat workbook disimpan selang dua menit dan umur driftnya sudah beda
   (695,4212 vs 695,4225 hari). Kode memakai tanggal kalibrasi sesi.

### Kertasnya turun belakangan — lembar disetel ulang ke kertas

Sesudah semuanya di atas hijau, pemilik proyek mengirim **kertas lembar kerja
resminya**: `SIDIK-FM-CAL-0522.{A,B,C,D}_Rev.1`, empat, satu per rentang. Bentuk
lembar yang tadinya ditebak dari sheet `INPUT DATA` Excel disetel ulang
mengikuti kertas — permintaan 6 memang memerintahkan lembar mengikuti PDF resmi.

Yang berubah:

| | Sebelum (dari `INPUT DATA`) | Sesudah (dari kertas) |
|---|---|---|
| Nomor formulir | `null` — dikira belum ada kertasnya | **empat**, dipilih dari `equipments.range_max` |
| Bagian | 7 | **6** — `pra_evaluasi` & `pemeriksaan_muka` hilang |
| Tabel `hasil` | 2 (`mikro_balok` + `mikro_pembacaan`) | **1**, 11 baris **pra-cetak**, `titik_bisa_diubah = false` |
| Nominal titik | diketik teknisi | **dipatok kertas** — server memenangkannya atas kiriman HP |
| Tumpukan balok ukur | dikirim HP | **disusun server** dari varian |
| Blok pra-evaluasi | 2 tabel + 2 field suhu | **1 baris `Evaluasi`** (X1..X10) |
| Suhu balok ukur & UUT | 2 kotak isian | **diturunkan** dari rata-rata suhu ruangan |
| Template OCR | field datar | **2 tabel / 65 sel** |

Dua yang perlu dicatat karena keduanya keputusan, bukan penyesuaian mekanis:

1. **Suhu balok ukur & UUT diturunkan, tidak diminta.** Kertas tidak punya
   kotaknya, dan di **keempat** workbook master `suhu_balok = suhu_uut =
   (suhu_awal + suhu_akhir) / 2`. Jadi identitas itu diberlakukan dan
   ditegakkan test. Akibatnya komponen ke-9 budget ("selisih suhu mikrometer
   dengan balok ukur") selalu nol menurut konstruksi — ditiru apa adanya, dan
   diangkat sebagai pertanyaan lab §8.
2. **Kategori alatnya `Panjang`, bukan "Dimensi".** Seeder-nya sempat membuat
   kategori sendiri bernama Dimensi — kelompok yang tidak ada di lampiran.
   Yang lahir dari situ kategori HANTU: kartu kesebelas di layar pilih
   kategori HP, nol kemampuan kalibrasi di dalamnya, sementara alat contohnya
   duduk di sana dan baris CMC Micrometer tetap di Panjang. Nol error di kedua
   sisi; ketahuan waktu daftar kategori HP diadu ke lampiran. Sekarang dijaga
   `KategoriAlatIkutLampiranTest`, yang menyapu SEMUA kategori ter-seed, bukan
   cuma Micrometer.
3. **44 nominal pra-cetak diadu ke total tumpukan master**, toleransi 0,06 mm,
   nol selisih — generatornya menolak menulis kalau ada yang meleset. Termasuk
   titik 3 varian 25-50 mm (31 mm) dan 50-75 mm (51 mm), yang keluar dari pola
   +2,6 mm dan sempat disangka salah ketik kertas. **Kertasnya benar**: total
   masternya 30,99997 dan 51,00025 mm. Yang menentukan nominal adalah tumpukan
   keping yang tersedia, bukan deret aritmetika.

Serah-terima frontend: `docs/perintah-frontend-micrometer.md` — **ditulis ulang
penuh** untuk bentuk kertas ini; revisi lamanya sudah tidak berlaku.

---

## 18. Angkat helper profil yang terduplikasi — 4 Sep 2026

Diminta pemilik proyek sesudah alat ke-25 mendarat, karena Micrometer baru saja
menyalin keempatnya sekali lagi.

**Yang ditemukan waktu keempat salinan diadu** (langkah yang diminta duluan,
sebelum satu baris pun diubah):

| Helper | Salinan | Varian | Sebab variasinya |
|---|---|---|---|
| `field()` | 16 | 4 | dua profil menambah kunci sendiri (`di_kertas`, `ekstra`) |
| `isiPilihanThermohygro()` | 16 | **7** | bentuk `THERMOHYGRO_TERCETAK`-nya sendiri berbeda |
| `tautkanStandarTercetak()` | 3 | 2 | cuma visibilitas |
| `kemampuanSesi()` | 2 | 1 | identik |

Variasi `isiPilihanThermohygro` **bukan kecerobohan**: konstantanya ditulis dua
gaya — larik string untuk lembar yang kop masternya tidak memisahkan
Inlab/Insitu, larik objek untuk yang memisahkan — dan itu menuruti kertasnya.
Jadi yang diseragamkan **pembacanya, bukan datanya**: induk menerima kedua
bentuk dan meneruskan kunci tambahan (`di_kertas`, `tercetak`) apa adanya, di
posisi yang sama.

**Hasil:** 37 salinan → 6 (4 di induk + 2 override bersebab). Lapisan profil
menyusut **1.109 baris**, bertambah 227 (188 di antaranya kelas induk).

**Dua override yang DIPERTAHANKAN, masing-masing dengan komentar WHY:**

- `TidsProfile::isiPilihanThermohygro()` — kelas itu punya
  `THERMOHYGRO_TERCETAK` sendiri yang **artinya berbeda** (baris tabel kondisi
  lingkungan, berkunci `nama`/`lokasi`); daftar dropdown-nya di
  `THERMOHYGRO_PILIHAN`.
- `SpectrophotometerProfile::field()` — `di_kertas` duduk SEBELUM
  `tampil_kalau`, dan jalur `$ekstra` induk menyebar di belakang. Memakainya
  menggeser urutan kunci, dan bentuk field ikut dibandingkan utuh oleh test.

Perilaku tidak berubah: yang menjaganya `SemuaProfilLembarKerjaTest` dan
`ThermohygroSemuaLembarTest`, dua-duanya menyapu SEMUA profil terdaftar.

---

## Keputusan yang SUDAH diambil

Jangan ditanyakan ulang.

| Kode | Keputusan | Dari |
|---|---|---|
| K3 | Alat tambahan teknisi **langsung bisa dipakai**, tidak menunggu persetujuan admin | pemilik proyek, eksplisit |
| K4 | Nama alat baru **masuk master**, ditandai asalnya, supaya bisa dipakai ulang | pemilik proyek |
| K6 | **Dua** tombol kamera dicabut — `PINDAI LEMBAR KERJA` dan `FOTO TABEL INI` | disetujui lewat "gas G0" |
| K7 | UI pindai **disembunyikan di balik saklar**, bukan dihapus (`--dart-define=PINDAI_LEMBAR=true`) | idem |
| — | Isi Excel master dianggap benar & aman; tidak perlu ditanyakan ulang ke lab | pemilik proyek |
| **S1** | **UI pindai DINYALAKAN lagi** (25 Agt 2026) — ini MEMBALIK permintaan 3, yang dulu minta UI pindai dicabut "untuk sekarang". Saklarnya tetap ada supaya bisa dimatikan lagi tanpa ganti kode | pemilik proyek |
| **S2** | Pakai tabel `worksheet_scans`/`worksheet_scan_cells` yang sudah ada. **Tidak** membuat `ocr_scans` baru | pemilik proyek |
| **S3** | **SEMUA lembar bisa dipindai** (25 Agt 2026) — bukan cuma Enclosure, bukan cuma yang kimia. Kesembilan berkas geometri yang kurang sudah dibuat, jadi **17/17 punya template** | pemilik proyek |

## 19. Sisi HP lembar Micrometer — 4 Sep 2026

Diminta pemilik proyek langsung sesudah §17: *"sekarang kerjain sisi mobile nya ya"*.

### Yang ternyata TIDAK perlu dibuat

Penggambar lembar di HP jauh lebih data-driven daripada dugaan awal. Empat hal
yang disangka pekerjaan baru sudah ada dan generik: `titik_bisa_diubah` (bawaan
`false`, jadi baris terkunci jalan sendiri), `simpan_ke`, `offset_kunci`, dan
render `belum_dihitung`. Kategorinya pun tidak perlu ditambah — lihat catatan
kategori hantu di §17.

Yang dikerjakan tinggal empat: mock lembar (**digenerate** dari respons server,
bukan diketik), cabang `'micrometer'` di `lembar_kerja_service.dart`, satuan
alat masuk `_kodePenentuAngka` supaya teknisi DITANYA kalau belum memilihnya,
dan `test/micrometer_lembar_test.dart` (9 test).

### Tiga cacat SERVER yang ketahuan justru dari sini

Ini nilai sebenarnya dari mengerjakan sisi HP-nya. Ketiganya lolos seluruh
sapuan backend — 3.128 test hijau — karena test backend memakai payload yang
DITULIS backend sendiri. Yang menangkapnya cuma mengadu payload HP yang asli ke
bentuk lembarnya:

1. **Kode kolom tabel `nilai`.** Dua puluh empat lembar lain memakai
   `pembacaan`, dan itu satu-satunya kode yang dibaca jalur datar HP
   (`TitikState.toSubmission()` membacanya harfiah). Server menengok
   `measurements[].mikro_pembacaan` yang tidak pernah dikirim siapa pun:
   **nol baris tersimpan, nol hitungan**, tanpa satu pun error di kedua sisi.
   Sesi yang dikirim teknisi bakal sampai ke admin sebagai lembar KOSONG.
2. **Blok Evaluasi bentuk tabel.** HP mengirim setiap tabel ber-`simpan_ke`
   sebagai cerminan tabelnya (`{baris: [{titik_ukur, pembacaan: […]}]}`), bukan
   larik datar — sama seperti blok keterulangan Timbangan. Server menuntut
   larik datar, jadi **setiap sesi Micrometer dari HP pulang 422**, dengan
   keluhan yang menunjuk sepuluh angka yang sudah benar diisi teknisi.
3. **Pembacaan Evaluasi tidak ikut dikonversi satuan.** Sekarang dikonversi, dan
   di **kedua** bentuk (tabel maupun datar). Melewatkan yang datar berarti dua
   bentuk yang membawa angka sama berarti beda, tanpa ada error yang
   membedakannya — satuan itu sifat SESI, bukan sifat pembungkus payload.

Ketiganya ditambal di sisi server, dan yang menjaganya sekarang test di KEDUA
repo: `MicrometerSesiTest` mengirim bentuk HP yang asli, `micrometer_lembar_test.dart`
mengunci bentuk yang dikirim HP. Satu test saja di salah satu sisi tidak cukup —
itu yang membuat ketiganya bisa lolos sejak awal.

### Dua sapuan umum yang lahir dari sini

Ditulis sebagai ATURAN, bukan tambalan satu profil — keduanya kelas kegagalan
yang sudah berulang:

- **`SemuaProfilLembarKerjaTest::test_tabel_sekunci_tidak_berbagi_kunci_baris`.**
  Dua tabel yang di HP berbagi `kunciTabel` tidak boleh berbagi kunci baris.
  Sudah tiga kali: Thermohygrometer (set point 50 di dua blok), Timbangan
  (Accuracy vs Repeatability), Micrometer (Evaluasi vs Data Kalibrasi — belum
  sempat menggigit, cuma karena tidak ada nominal 1,0 mm). Sapuan ini
  membuktikan gigitannya dengan mencabut `offset_kunci` Timbangan: merah, lalu
  hijau lagi sesudah dikembalikan.
- **`KategoriAlatIkutLampiranTest`.** Kategori alat = sepuluh kelompok
  pengukuran lampiran akreditasi, titik. Menyapu SEMUA kategori ter-seed, bukan
  cuma Micrometer.

Serah-terima lengkapnya: `docs/perintah-frontend-micrometer.md` §9 & §9a.

---

## 20. Audit adversarial Micrometer — 4 Sep 2026

Diminta pemilik proyek: selesaikan sampai sertifikat terbit, lalu jalankan Bug
Hunter Protocol. Keduanya dikerjakan berurutan.

### Sertifikat diadu ke sheet `SERTIFIKAT` master

Sesi contoh `0106-CAL-1023` diterbitkan sungguhan, HTML-nya dirender, lalu
diadu baris demi baris ke `SERTIFIKAT!D18:L28`. Kesebelas baris
(Standar Reading / Unit Under Test / Correction) **cocok pada 5·10⁻⁶**.

U95 kita 0,00087097 mm vs master 0,00087377 mm. Selisihnya PERSIS komponen
drift yang di-nol-kan karena sesi contoh mendahului sertifikat balok ukurnya
(0,06192/√3 = 0,03575 µm dalam kuadratur) — penyimpangan §2 yang memang
disengaja. Di lima desimal keduanya tercetak `0,00087`.

Dijaga `MicrometerSertifikatTest` (5 test), yang merender HTML-nya, bukan cuma
memeriksa snapshot.

### Empat cacat yang ketemu — semuanya TANPA error

| # | Cacat | Dampak | Terbukti lewat |
|---|---|---|---|
| 1 | U95 disimpan µm, dicetak di kolom mm tanpa label satuan | Sertifikat menampilkan `0,00027` dan `0,871` di kolom yang SAMA — pembaca membaca U95 **1000× lebih besar** | render HTML diadu ke kertas master |
| 2 | Konversi satuan di ujung MASUK tidak idempoten | Simpan draft → buka → simpan lagi mengalikan 25,4 **tiap kali**: 1 inch → 25,4 → **645,16 mm** | reproduksi jalur draft PUT |
| 3 | Resolusi kosong menghapus komponen budget | U95 0,8722 → 0,6638 µm, lalu **ditutupi lantai CMC 0,87** jadi tercetak 0,8700 — selisih 0,25 % | dihitung dua kali dengan/tanpa resolusi |
| 4 | Baris dipetakan lewat POSISI indeks | Kalau HP membuang baris kosong, pembacaan mendarat di nominal yang salah (~4 mm meleset) | pembacaan kode lintas repo |

Cacat 1–3 sudah ditambal; cacat 4 dijaga dengan pemeriksa `titik_ukur` yang
mengubah salah-pemetaan jadi penolakan yang kebaca.

**Cacat 2 yang paling mahal**, dan cara ketemunya yang layak dicatat: dia cuma
muncul di jalur DRAFT. Sesi final berstatus `menunggu_approval` menolak PUT
dari teknisi, jadi test apa pun yang lewat jalur final hijau tanpa pernah
menyentuh bug-nya. Reproduksinya wajib memakai `status: draft`.

Akar sebabnya sekarang dihapus, bukan ditambal: **konversi satuan tidak lagi
terjadi waktu menyimpan.** Yang tersimpan angka mentah yang diketik teknisi
berikut satuannya (`raw_measurements.satuan`, `spesifikasi_alat.micrometer.satuan`),
dan yang mengubahnya ke mm `MicrometerMentah::keMm()` di tempat pakai. Menyimpan
payload yang sama dua kali sekarang menghasilkan baris yang sama persis.

### Dua pertanyaan lab baru

- **§9** — sel sertifikat master berformat `0.000`, jadi cetakannya menampilkan
  koreksi `0.000` di kesebelas titik dan U95 `0.001`. TIDAK ditiru (kita lima
  desimal); perlu diputuskan apakah sertifikat lama ditinjau.
- **§10** — kertas Rev.1 membuang Kerataan/Kesejajaran Muka Ukur, sementara
  formulir sertifikat masih menyediakan barisnya. Kode mengikuti KERTAS; lab
  yang memutuskan mana yang menyusul.

---

## 21. Cuma SATU dari empat rentang Micrometer yang ter-seed — 4 Sep 2026

Pemilik proyek bertanya lurus: *"empat yang saya kirim itu udah bener-bener apa
cuma gimmick, ada yang bolong?"* Jawabannya ada yang bolong, dan bolongnya di
tempat yang tidak berbunyi.

**Yang ketemu.** `MicrometerSeeder` menanam **satu** sesi (`_dipakai_seeder:
"2550"`), padahal `TimbanganSeeder` — pola yang seharusnya diikuti — menanam
ketiga variannya. Tiga pita CMC sisanya lolos SELURUH sapuan registry tanpa
pernah dijalankan ujung ke ujung sekali pun. Bukan test yang merah: test-nya
memang tidak pernah menyentuh varian itu.

Ini juga membuat catatan §17 dan `docs/perintah-frontend-micrometer.md` **salah**:
keduanya menulis "empat sesi contoh ter-seed". Keduanya sudah dikoreksi.

**Yang ditambal.** Varian C (50-75 mm, `002-UB.P-11-20`, Mahr) dan D (75-100 mm,
`003-UB.P-11-20`, Mitutoyo) sekarang ikut ditanam. Keduanya lengkap: 11 titik
ukur, sertifikat terbit, dan U95 masing-masing 0,00091 mm — di atas lantai CMC
pitanya. `MicrometerSertifikatTest` sekarang mengadu **ketiganya** ke sheet
`SERTIFIKAT` masternya lewat DataProvider, bukan cuma varian B.

**Yang TIDAK ditambal, dan kenapa.** Varian A (0-25 mm, `095-CAL-324`) tetap
tidak ditanam. Sebabnya bukan label satuannya — itu bisa dibetulkan — melainkan
blok pra-evaluasinya: **635,0 sepuluh kali**, nilai kapasitas hasil bug inch
yang bocor ke sana. Simpangan bakunya NOL. Menanamnya berarti menerbitkan sesi
yang komponen keterulangannya nol lalu ditutupi lantai CMC dan tampak wajar —
persis jebakan yang dijaga seluruh alat ini (§20 cacat no. 3, bentuk yang sama).
Membetulkannya berarti MENGARANG data keterulangan, dan keterulangan itu yang
jadi dasar seluruh budget.

Jalur blokirnya sendiri tidak bergantung pada sesi ter-seed:
`MicrometerMasterTest::test_kapasitas_di_luar_pita_cmc_diblokir_bukan_diterbitkan`
dan `MicrometerSesiTest::test_kapasitas_di_luar_pita_cmc_diblokir` menegakkannya
dari fixture.

**Pelajaran yang mahal.** Sapuan yang daftarnya datang dari database gagal tanpa
bersuara: `SertifikatSemuaAlatSatuHalamanTest` hijau dengan satu sertifikat
Micrometer persis seperti dia hijau dengan tiga. Yang menangkapnya cuma
pertanyaan manusia. Untuk alat berikutnya: **jumlah sesi ter-seed per varian
adalah angka yang harus dipatok di test**, bukan diserahkan ke seeder.

---

## 22. Keterulangan nol ditahan, dan §1/§3/§9 dijawab — 5 Sep 2026

Pemilik proyek minta ketiga pertanyaan lab yang menyangkut sertifikat terbit
dijawab sendiri: *"pake sepengatahuan kamu dan juga se enak nya kamu"*.

**Yang ternyata bukan cuma urusan dokumen.** §3 menyimpan cacat kode yang belum
ketahuan: gerbang penerbitan menghitung `n >= 2` pembacaan pra-evaluasi, tapi
tidak memeriksa apakah pembacaannya BERAGAM. Sepuluh nilai identik lolos mulus.

Diukur pada sesi 25-50 mm, hanya blok pra-evaluasinya diganti:

| Pra-evaluasi | `uc` | U95 terbit |
|---|---|---|
| beragam (asli) | 0,4439 µm | 0,8722 µm |
| sepuluh nilai identik | 0,4325 µm | **0,8700 µm** |

Angka kedua persis lantai CMC pita B. Bentuk kegagalan yang **sama persis**
dengan resolusi kosong (§20 cacat no. 3): komponen lenyap, U95 jatuh, lantai
menutupinya, hasilnya tampak wajar, nol error.

**Penjaga yang hampir dipasang, dan kenapa salah.** Refleks pertama: tolak
pembacaan di luar rentang alat. Itu **tidak menangkap kasus ini** — kapasitas di
workbook 0-25 mm ikut terkonversi jadi 635, jadi 635 memang di dalam rentangnya
sendiri. Bug-nya konsisten dengan dirinya. Yang membedakan varian cacat dari tiga
varian sehat cuma simpangan baku nol (3,2e-4 sampai 5,3e-4 mm di yang sehat).

Ini kedua kalinya "penjaga yang kedengarannya benar" ternyata tidak menyentuh
cacatnya. Pelajarannya: **ukur dulu penjaganya pada data cacat yang nyata**,
jangan pilih penjaga dari nalar saja.

**Yang sengaja TIDAK dilakukan:** memberi keterulangan lantai berbasis resolusi
waktu sebarannya memang nol — perlakuan lazim EA-4/02. Memilih lantai berarti
MENGUBAH U95 yang terbit, dan itu keputusan metode milik manajer teknis, bukan
keputusan yang boleh diambil diam-diam oleh kode.

### Berkas

| Berkas | Isi |
|---|---|
| `app/Services/Calibration/MicrometerCalculator.php` | gerbang stdev nol + alasan yang kebaca |
| `app/Console/Commands/AuditMicrometerCmc.php` | **BARU** — pelingkup arsip untuk tinjauan ketidaksesuaian |
| `tests/Feature/AuditMicrometerCmcTest.php` | **BARU** — 5 test, perintahnya benar-benar dijalankan |
| `tests/Unit/MicrometerMasterTest.php` | `test_pra_evaluasi_seragam_memblokir_penerbitan` |
| `docs/keputusan-lab-micrometer.md` | **BARU** — formulir keputusan satu halaman, siap diteken |

### Kenapa ada perintah artisan baru

`analisis-pertanyaan-lab-micrometer.md` §1 langkah 2 meminta lab "telusuri
arsip, daftar sertifikat yang U95-nya di bawah pita CMC". Selama itu kerjaan
tangan, tinjauannya mandek — bukan karena keputusannya sulit, tapi karena
datanya belum ada di meja.

`php artisan micrometer:audit-cmc --csv=...` menyisir seluruh arsip lintas
organisasi dan memulangkan tiap sesi yang kena salah satu dari **tiga** cacat
sebentuk: U95 di bawah lantai, keterulangan nol, resolusi kosong. Mencari satu
tanpa dua lainnya berarti melingkupi sepertiga masalah lalu mengira selesai.

Sengaja lintas organisasi (menyimpang dari aturan penyaringan `organization_id`
di seluruh repo) karena ini perkakas terminal, bukan endpoint — dan tinjauan
akreditasi memang harus melihat seluruh arsip.

Test-nya menjalankan perintahnya sungguhan, bukan memeriksa kodenya. Yang mahal
kalau dilewat bukan kegagalan besar melainkan salah nama kolom: `nomor` versus
`nomor_sertifikat` lolos `php -l`, lolos review mata, dan baru mati waktu
manajer teknis menjalankannya buat rapat. (Kejadian, dan ketangkap di sini.)

### Batas yang tidak dilanggar

Ketiga temuan menunjuk ke satu sertifikat yang sudah di tangan pelanggan
(`095-CAL-324`, PT Nusantara Perawatan Kulit, terbit 14 Mar 2024). Menarik atau menerbitkan ulang
sertifikat itu tindakan formal manajer teknis di bawah klausa Pekerjaan Tidak
Sesuai ISO/IEC 17025 — **tidak diputuskan sistem**, dan tidak akan.

Yang disiapkan: rekomendasi tegas, angka pendukungnya, alat pelingkupnya, dan
formulir siap teken. Yang tidak: tanda tangannya.

---

## 23. Alat baru **Height Gauge 600 mm** (Panjang) — 7 Sep 2026

Satu workbook master turun (`Master_olda_Height_Gauge_600_mm_2026.xlsm`,
ber-password), sudah diekspor ke CSV di
`Project-PT-Sidik/alat-alat-Pt-Sidik/panjang/Height_Gauge_600mm_CSV/`. Alat
ke-26, kelompok **Panjang** — yang KEDUA berprofil di kelompok itu sesudah
Micrometer.

Ekstensinya `.xlsm` tapi **tidak ada `vbaProject.bin`**: checkbox
"Good / Not Good"-nya Form Control biasa, jadi tidak ada logika tersembunyi.
Ada dua tautan luar (`SERTIFIKAT!Q11` dan `D34`) tapi keduanya cuma LABEL
(`⁰C`, `Uncertainty U95% = ±`) — literalnya ditulis di profil, bukan ditiru.

### Yang membuat alat ini beda dari 25 lainnya

**Dia DI LUAR lampiran akreditasi LK-285-IDN.** Kelompok Panjang di
`kemampuan-kalibrasi.json` cuma memuat Sieve, Micrometer, Vernier Caliper, dan
Dial Indicator. Masternya sendiri mengakuinya: sel lantai CMC
(`PERHITUNGAN U95%!AA19`) **kosong**, jadi `U95 = U` telanjang.

Itu membalik taruhan penjagaan komponen. Di Micrometer, budget yang kehilangan
komponen mendarat di lantai CMC dan hasilnya masih di atas kemampuan
terakreditasi — salah, tapi tertampung, dan justru lantai itu yang
menyamarkannya. Di sini **tidak ada yang menampung maupun menahan**: U95
langsung terbit terlalu kecil, tanpa satu pun angka yang terlihat ganjil. Jadi
gerbang penerbitannya dipatok eksplisit (tiga syarat) dan yang menahan
**ketiadaan baris hitungan**, bukan peringatan sesi.

Perlakuannya ikut preseden **Gas Detector**: baris kemampuan tetap dibuat
dengan CMC nol supaya jalur budget penuh tetap jalan.

### Tiga blok yang TIDAK sebangun

Yang paling membedakan bentuknya: satu sesi punya tiga blok pengukuran, dan
cuma satu di antaranya berbentuk titik ukur.

| Blok | Bentuk | Tempat simpan |
|---|---|---|
| 1. Paralelisme Ujung Scriber | 3 pembacaan, tingkat SESI | `spesifikasi_alat.height_gauge.paralelisme` |
| 2. Evaluation (pra-evaluasi) | 10 pembacaan berulang, tingkat SESI | `spesifikasi_alat.height_gauge.pra_evaluasi` |
| 3. Measurement | 10 titik ber-nominal PRA-CETAK × 3 pembacaan | `raw_measurements` |

Blok 1 tidak masuk budget dan tidak melahirkan titik ukur — dia catatan
kelulusan di kaki sertifikat. Blok 2 satu-satunya sumber Repeatability seluruh
sesi. **Nol kolom baru** di `raw_measurements`.

### Berkas yang dibuat/diubah

Disebut SEBELUM mengetik, sesuai §12:

| Berkas | Isi |
|---|---|
| `database/data/tabel-standar-height-gauge.json` | tabel Caliper Checker (Outside + Inside) & tetapan — **digenerate skrip** |
| `database/data/sesi-master-height-gauge.json` | sesi contoh + `_acuan_master`, digenerate skrip |
| `docs/skrip/gen-tabel-standar-height-gauge.py` | generator tabel standar |
| `docs/skrip/gen-sesi-height-gauge.py` | generator sesi contoh |
| `app/Services/Calibration/TabelStandarHeightGauge.php` | pembaca tabel, "nominal tidak ketemu = `null`" |
| `app/Services/Calibration/HeightGaugeCalculator.php` | 10 titik + 9 komponen budget (satuan **mm**) |
| `app/Services/Calibration/Profiles/HeightGaugeProfile.php` | bentuk lembar + `hitungPerGrup()` |
| `app/Support/HeightGaugeMentah.php` | susun ulang baris mentah + blok sesi |
| `database/seeders/HeightGaugeCapabilitySeeder.php` | baris kemampuan CMC nol (pola Gas Detector) |
| `database/seeders/HeightGaugeSeeder.php` | sesi contoh `001-UBLK-05.26`, angkanya DIHITUNG |
| `database/ocr-templates/height_gauge-v1.json` | digenerate `ocr:rangka-geometri`, `terverifikasi: false` |
| `tests/Unit/HeightGaugeMasterTest.php` | 17 test / 87 asersi, toleransi 5·10⁻⁶ |
| `tests/Feature/HeightGaugeSesiTest.php` | jalur simpan → hitung ulang + gerbang `boleh_terbit` |
| `tests/Feature/HeightGaugeSertifikatTest.php` | yang TERCETAK, termasuk satu temuan terbuka |
| `docs/pertanyaan-lab-height-gauge.md` | sepuluh butir bernomor |
| `docs/perintah-frontend-height-gauge.md` | kontrak buat repo mobile |

Yang **diubah** di luar berkas baru — dan semuanya satu baris/blok:
`CalibrationProfileRegistry` (satu `new HeightGaugeProfile`),
`CalibrationProfile` (hook `butuhBlokHeightGauge()`), `CalibrationValidator` +
`HitungUlangSesi` + `CalibrationController` + `CalibrationRequest` (wiring
`HeightGaugeMentah`), `UjiProfilKalibrasi` (ikut cabang Micrometer),
`DatabaseSeeder`, `EquipmentFactory` (cabut `'Height Gauge'`), plus tiga daftar
pengecualian sapuan dan hitungan profil di `docs/kontrak-api.md`.

### Angkanya dibuktikan SEBELUM PHP ditulis

Reimplementasi Python diadu ke workbook sel demi sel lebih dulu: kesepuluh
koreksi, kesembilan `ui`/`ci`/`vi`, dan kelima agregat — **nol beda** pada
5·10⁻⁶. Satu-satunya yang tidak cocok justru kontrol yang benar: `veff` harus
**dipotong ke bawah** sebelum `TINV`, persis yang sudah dilakukan
`GumCalculator::agregasiBudget()`.

```
Σ(ui·ci)² = 5,6417135376875704e-05
uc        = 0,0075111340939218825 mm
veff      = 20,474220669021
k         = 2,085963447265865
U         = 0,01566795116743346   mm
```

### Penyimpangan master — tiga ditiru, tiga tidak

**Ditiru** (kejanggalan METODE, diangkat jadi pertanyaan lab): pembagi drift
`/12` padahal selisihnya HARI (§1 — dipertahankan karena `/365` membuat U
**lebih kecil**, dan aturan proyek melarang penyimpangan yang mengecilkan
ketidakpastian); pembagi `√6` pada komponen berlabel `rect.` (§2); paralelisme
`STDEV(Max; Min)` alih-alih `Max − Min` (§5).

**Tidak ditiru** (kerusakan yang menggeser angka):

1. **Kolom termal cuma terisi di baris 35.** Baris 38..62 kosong dan rumus
   `Y`-nya membaca sel kosong sebagai nol. Hari ini tidak menggeser apa pun
   (`T35 = 0` juga), tapi begitu lab mencatat suhu UUT ≠ suhu standar, **cuma
   titik pertama yang terkoreksi**. Suku termal kami hidup di kesepuluh titik;
   arahnya ditegakkan test.
2. **Umur drift dari `NOW()`** — dipakai tanggal kalibrasi sesi. Akibatnya sesi
   contoh terbit `0,0156260 mm`, bukan `0,0156680 mm`; selisih 0,27 % yang
   seluruhnya berasal dari tanggal.
3. **`SERTIFIKAT!L27` cabang `inch` menunjuk kolom `M`** (rata-rata pembacaan)
   alih-alih `AA` (koreksi) — salin-tempel murni; kolom koreksi kami satu jalur.

Dua lagi yang **tidak dicetak** karena tidak bisa dikarang: tabel "Kesejajaran
Muka Ukur" Atas/Tengah/Bawah yang sembilan selnya `#REF!` (§4), dan checkbox
Kerataan Muka Ukur yang **dua-duanya tercentang** di sesi contoh — di lembar
kami dia satu field pilihan, karena dua boolean yang saling meniadakan tidak
bisa divalidasi.

### Satu bug SUNYI yang ketemu waktu test ditulis

Gerbang "sepuluh pembacaan identik ditolak" ditulis `stdev > 0` mengikuti
Micrometer — dan **diam-diam tidak pernah menyala**. Simpangan baku sepuluh
nilai identik cuma nol EKSAK kalau nilainya bisa direpresentasikan persis dalam
biner:

```
sepuluh kali 50,00  -> stdev 0,0e+0    (penjaga menyala)
sepuluh kali 599,95 -> stdev 1,2e-13   (penjaga TIDAK menyala)
```

599,95 justru nilai yang dipakai blok Evaluation sesi contoh. Jadi versi
`stdev > 0` lolos di test berangka bulat dan diam di data sungguhan.
Diganti `max !== min`, yang menguji hal yang sama tapi eksak apa pun nilainya.

> Penjaga yang sama di `MicrometerCalculator` **belum disentuh** — di luar
> lingkup permintaan ini, dan di sana lantai CMC masih menampungnya. Perlu
> dijadwalkan tersendiri.

### Status

**BERES di server** (7 Sep 2026), **dan sisi mobile juga** (7 Sep 2026, PR
mobile #161) — lembarnya kegambar, payload-nya sampai, 8 test baru. Menyambungkannya
membongkar satu drift lama: `Micrometer` masih ditulis `punyaToleransi=true` di
mock DAN di tabel vonisnya padahal server berbalik ke `false` sejak 4 Sep, jadi
di build `USE_MOCK=true` Micrometer memaksa teknisi mengisi toleransi yang
masternya tidak punya.

**Ekor 8 Sep 2026 — ritual `SEED_ON_BOOT` dicabut.** Menaruh baris kemampuan
Height Gauge ke produksi ternyata butuh menyalakan `SEED_ON_BOOT=true`,
redeploy, lalu mematikannya lagi — dan itu menjalankan `db:seed` PENUH (4,5
menit, plus data demo 26 alat), sementara langkah "matikan lagi" tidak
menerbitkan error kalau terlupa. Sekarang `entrypoint.sh` menjalankan
`kemampuan:pastikan` tiap boot: menanam baris kemampuan & nomor IK profil yang
belum ada, dan CUMA itu. Pemeriksaannya satu query, jadi boot yang sudah lengkap
tidak membayar apa-apa — penting, karena `CalibrationCapabilitySeeder` sendiri
makan 24,5 detik di produksi. Ikut ketahuan di situ: nomor IK
`SIDIK-IK-CAL-0539` tidak pernah ada di master `calibration_methods`, karena
`MetodeKalibrasiSeeder` membaca CSV ekspor manual berisi 34 baris yang lahir
sebelum alat ini.

**Klaim akreditasi diperbaiki di hari yang sama.** Sertifikat sempat membawa
`Terakreditasi … No. LK-285-IDN` untuk alat yang tidak diakreditasi, karena
klaim itu dicetak **tanpa syarat** di tingkat organisasi — dan **Gas Detector
sudah kena hal yang sama sejak alat ke-10**. Sekarang bersyarat lewat
`CalibrationProfile::dalamLingkupAkreditasi()` (bawaan `true`, `false` untuk dua
alat itu), dibekukan ke snapshot, dan kop banner ikut disetop karena
`kop-surat.png` memuat nomornya di dalam gambar. Dijaga
`KlaimAkreditasiIkutLingkupTest`.

Yang **belum** dan memang bukan keputusan kode: sertifikat kedua alat yang
**sudah terbit** tetap membawa klaim lamanya (snapshot-nya beku). Pertanyaan lab
§6 sekarang menanyakan perlakuannya, bukan lagi apakah klaimnya boleh dicetak.

---

## Permintaan 16 — U95 per titik di sertifikat instrumen analitik

Dari pemilik lab (Pak Rohman) lewat pemilik proyek, 3 September 2026: di
sertifikat **instrumen analitik**, nilai Uncertainty harus muncul di **tiap titik
pengukuran**, bukan satu angka untuk seluruh tabel.

Pertanyaan yang menyertainya — "cuma di analitik saja atau ada di yang lain
juga?" — dijawab dengan **mengukur**, bukan menebak: seluruh 24 sertifikat
bawaan disapu, dibandingkan bentuk cetaknya (`u95_per_titik`) dengan apakah U95
memang berbeda antar titik dalam satu kelompok cetak.

### Yang ditemukan

Empat alat analitik kehilangan informasi — U95-nya beda tiap titik, tapi
tercetak satu angka:

| alat | U95 tiap titik | akibat |
|---|---|---|
| Turbidimeter | 0,041 / 3,1 / 22 NTU | rentang **537×** diringkas jadi satu angka |
| Conductivity Meter | 0,499 / 8,109 / 1,7 µS/cm | selisih 16× |
| pH Meter | 0,023 / 0,021 / 0,031 pH | titik ketiga (0,03) hilang |
| Refractometer | 0,000527 / 0,00053 nD | beda di bawah presisi cetak |

Yang **tidak** perlu diubah, dan alasannya diukur bukan diasumsikan:

- **Autoclave, DO Meter, Chlorine Meter, Spectrophotometer** — analitik, tapi
  U95-nya memang sama di dalam tiap kelompok cetaknya. Spectrophotometer
  sempat kelihatan bermasalah (3 nilai beda dari 24 titik) sampai
  pengelompokannya diperiksa: ketiganya jatuh di tiga blok `remark` yang
  berbeda, dan masing-masing sudah mencetak U95-nya sendiri.
- **Gas Detector & Viscometer** — analitik, sudah per titik sejak awal.
- **Massa, Waktu-Frekuensi, Enclosure** — sudah per titik.

### Jawaban untuk "apa ada di yang lain juga"

**Ada satu, dan bukan soal U95.** Thermohygrometer (kelompok
`suhu-dan-kelembapan`) mencetak lima baris **kelembaban** di bawah kepala kolom
**°C**, dan U95 RH-nya (4,8) tidak muncul sama sekali. Itu lebih berat daripada
U95 yang diringkas, dan **sengaja tidak ikut diperbaiki di sini** — bentuk
dokumen terkendali itu keputusan pemilik lab. Rinciannya beserta tiga pertanyaan
bernomor: `docs/pertanyaan-lab-thermohygro-satuan.md`.

### Status

**BERES di server** (3 Sep 2026) — `u95PerTitik()` dinyalakan di keempat profil,
dijaga `U95PerTitikInstrumenAnalitikTest` yang mengadu tiap nilai U95 per titik
ke HTML sertifikat yang dirender (bukan sekadar memeriksa flag-nya menyala).
Faktor cakupan sengaja tidak ikut dikunci: `k` keempat alat ini lahir per titik,
jadi judul `k=2` bakal jadi pernyataan yang salah — yang tercetak `U95% (±)`,
preseden Gas Detector.

Sertifikat yang sudah terbit membekukan bentuk cetaknya di
`snapshot['u95_per_titik']`, jadi tidak berubah sendiri. Keputusan pemilik
proyek 3 Sep 2026: **dibangun ulang semuanya** lewat `sertifikat:bangun-ulang
--render-ulang-pdf`. Peringatan yang menyertainya ada di §Jebakan.

---

## 24. Master dirapikan ke `alat-alat-Pt-Sidik/`, dan `.gitignore` yang jadi tumpul — 8 Sep 2026

Pemilik proyek merapikan seluruh master lab dari jalur **datar**
(`Project-PT-Sidik/<Alat>_CSV/`) ke pohon berkelompok
(`Project-PT-Sidik/alat-alat-Pt-Sidik/<kelompok>/<Alat>/`). Rapi — tapi
memindahkannya **mematikan sepuluh aturan `.gitignore` sekaligus**, dan itu
terjadi **tanpa satu pun error**.

### Kenapa ini kelas jebakan, bukan sekadar rapi-rapi

Sepuluh aturan itu ditulis dengan alasan yang sama, tercatat di komentarnya
masing-masing: **CSV master membawa nama & alamat pelanggan asli**, sementara
angkanya sudah masuk `*CapabilitySeeder`/`*Seeder`. Begitu jalurnya bergeser,
polanya tidak cocok lagi — dan yang tersisa cuma `git status` yang menawarkan
97 berkas baru sebagai "untracked", persis seperti berkas biasa.

Repo ini **PUBLIK** (`github.com/ZainulArkaanAlinsi/sidik-calibration-api`).

Yang tertahan gara-gara aturan barunya, dihitung bukan dikira-kira: **12
direktori alat, 12 nama + alamat pelanggan** — pabrik consumer goods, perusahaan niaga komoditas,
pabrik es krim, perkebunan tebu, PDAM kota, kampus, pabrik logam, sampai lembaga biologi
militer.

### Yang sudah dikerjakan

- `.gitignore` ditulis ulang untuk tata letak baru, pakai pola `/*` + `!` supaya
  Height Gauge (satu-satunya yang sudah terlanjur ke-commit) tetap bisa
  di-*include* balik. Diuji satu per satu dengan `git check-ignore`.
- CSV Height Gauge **diredaksi**: `Nama Custromer`/`Alamat Customer`/`Owner`/
  `Address` jadi `[NAMA PELANGGAN DIREDAKSI]`/`[ALAMAT PELANGGAN DIREDAKSI]`.
  Tepat 6 baris, **nol angka bergeser**, dan `gen-tabel-standar-height-gauge.py`
  tetap keluarkan JSON identik byte-per-byte.
- Ekspor ulang Autoclave & DO Meter diadu sel-demi-sel ke versi lama: **nol
  angka kalibrasi berubah.** Delapan sel yang bergeser semuanya hitung-mundur
  `Due Date − NOW()` (ekspor lama 13 Jan 2026, baru 21 Agt 2026, selisih persis
  220 hari), dan status `VALID → WARNING/EXPIRED` mengikuti sebab yang sama.
- Lima sel `#REF!`/`#DIV/0!` yang dulu disembunyikan eksportir lama kini
  kelihatan. Ketiganya terbukti **di luar rantai hitung** — pada baris
  "Ketidakpastian Baku Daya Baca", `ui = 0,005/1,7320508 = 0,0028867513` tetap
  benar dan `#REF!`-nya duduk di kolom yang pada baris tetangga kosong.

### K27 — paparan yang JAUH lebih luas dari CSV, dan bukan keputusan kami

Redaksi di atas cuma menutup CSV. Sapuan ke seluruh repo menemukan nama &
alamat pelanggan yang sama di **~30 berkas terlacak lain**, sudah lama ter-push:

| Tempat | Contoh |
|---|---|
| Seeder sesi contoh | `AutoclaveSeeder`, `SpectrophotometerSeeder`, `GasDetectorSeeder`, `TitsSeeder`, `Suhu3AlatSeeder`, `EnclosureSeeder`, `ViscometerSeeder`, `RefractometerSeeder`, `ConductivitySeeder`, `DoMeterSeeder`, `DemoDataSeeder` |
| Data JSON | `sesi-master-height-gauge.json`, `sesi-master-micrometer.json`, `sesi-master-waktu-frekuensi.json` |
| Docblock profil | `DoMeterProfile`, `GasDetectorProfile`, `ThermohygroProfile`, `ThermometerGlassProfile`, `TitsProfile`, `ViscometerProfile` |
| Direktori perusahaan | `database/direktori/jababeka.csv` |
| Dokumen | 9 berkas `docs/` termasuk `pertanyaan-lab-*.md` |

**Kenapa tidak kami sapu sendiri:** seeder itu **membutuhkan** nama pelanggan
untuk membuat baris `customers` sesi demo. Menggantinya dengan nama sintetis
mengubah data demo yang dipakai belasan test, dan itu perubahan yang harus
disengaja — bukan efek samping dari commit rapi-rapi. Kemungkinan juga ini
memang diterima: nama PT pelanggan lab kalibrasi bukan rahasia dagang.

> **K27:** repo ini dibiarkan publik dengan nama & alamat pelanggan di dalamnya,
> atau (a) repo dijadikan privat, atau (b) nama pelanggan diganti sintetis di
> seeder & dokumen? Kalau (b), riwayat git tetap memuat yang lama — membersihkan
> riwayat berarti **force-push**, dan itu tidak diambil tanpa perintah eksplisit.

#### DIJAWAB 10 Sep 2026 — (a) DAN (b), dua-duanya

Pemilik proyek memilih **keduanya**, dijalankan berurutan hari itu juga.

**(a) Repo dijadikan PRIVAT.** Dilakukan pemilik proyek sendiri lewat setelan
GitHub. Ini yang membalikkan risiko terbesar dalam hitungan detik, dan sengaja
didahulukan supaya (b) tidak dikerjakan sambil dikejar waktu.

> ⚠️ **KOREKSI 10 Sep 2026 — di sini dulu tertulis "efeknya ke deploy NOL".**
> **Itu salah, dan sempat dicabut lalu ditegakkan lagi sebelum akhirnya
> terbukti.** Repo privat **mematahkan deploy Render**: Deploy Hook memulangkan
> **HTTP 400**. Alasan yang dulu ditulis benar sejauh yang disebutnya —
> `render.yaml` memang `autoDeploy: false`, dan Deploy Hook memang URL rahasia
> yang tidak peduli visibility — tapi tidak lengkap: Render tetap harus
> **menarik kode**, dan izin GitHub App-nya tidak mencakup repo privat ini.
>
> Buktinya garis waktu, dua konfirmasi ke masing-masing arah:
>
> | Waktu (WIB) | Commit | Repo | Hook |
> |---|---|---|---|
> | 9 Sep 18:33–20:55 | `c89d31e`, `ed2ea0f`, `8f266ed` | publik | ✅ |
> | 10 Sep 06:58 | `c0645f6` | publik | ✅ |
> | 10 Sep 09:46 | `1cbfa548` | **privat** | ❌ 400 |
> | 10 Sep 11:22 | `c02004e` | **privat** | ❌ 400 |
> | 10 Sep 13:08 | `41de058` | publik | ✅ |
>
> Sepanjang privat, `phpunit` SELALU hijau — yang gagal cuma langkah
> "Ketuk Deploy Hook". Jadi gejalanya CI merah padahal kodenya sehat, dan
> server tetap melayani versi lama tanpa satu pun tanda di aplikasi.
>
> **Jebakan pengukurannya, supaya tidak terulang:** koreksi ini sempat DICABUT
> karena run `a0bfa531` terlihat "success" sesudah repo privat. Ternyata run
> itu jalan di branch `chore/deploy-gratis-render` dan job `deploy ke Render`-nya
> **tidak ikut jalan sama sekali** — "success" di situ artinya test lulus, bukan
> deploy berhasil. Jangan membaca kesimpulan status run tanpa memeriksa job
> mana yang benar-benar jalan.
>
> **Keputusan pemilik proyek (10 Sep 2026):** tetap privat, dan Render diberi
> akses ke repo privatnya — GitHub → Settings → Applications → Render →
> Configure → masukkan `sidik-calibration-api` ke daftar repo yang diizinkan.

Yang berubah selain itu cuma kuota GitHub Actions: repo privat kena jatah
2.000 menit/bulan, dan satu run suite ini 12–17 menit — jadi ±130 push/bulan.

**(b) Nama pelanggan diganti sintetis.** Empat gelombang sapuan, karena tiap
gelombang menemukan yang tidak terlihat dari gelombang sebelumnya:

| Gel. | Temuan |
|---|---|
| 1 | delapan identitas yang terdaftar di komentar `.gitignore` + 24 alamat jalan — 65 berkas |
| 2 | **enam nama yang TIDAK ada di daftar itu** (GE Nusantara Turbine, Kaldu Sari Nabati, JABIL Circuit, MATRA Unikatama, Lamurindo, Trimandiri Plasindo) + varian `PT.` bertitik yang lolos peta pertama |
| 3 | `Puskesad` yang dieja panjang jadi "Pusat Kesehatan Angkatan Darat …" |
| 4 | `LDC` & `IPB` telanjang — termasuk penanda sesi `DEMO-SPECTRO-LDC` yang dipakai seeder + empat test, diganti serentak jadi `DEMO-SPECTRO-NIAGA` |

Total 81 berkas, commit `c0645f6`. Daftar di `.gitignore` sendiri ternyata
**tidak lengkap**, dan berkas itu terlacak — mendaftar nama pelanggan di
komentar aturan yang tugasnya menyembunyikan nama pelanggan membatalkan
aturannya sendiri. Sekarang digenerikkan.

**Celah yang bikin semua ini bisa batal dalam sekali jalan, ikut ditutup:**
`gen-sesi-micrometer.py` dan `gen-sesi-waktu-frekuensi.py` menyalin sel
identitas pelanggan langsung ke `database/data/*.json` yang ter-commit.
Keduanya sekarang meredaksi. Fixture-nya sengaja tetap memakai nama sintetis
yang berbeda per sesi — data demo yang bisa dibedakan lebih berguna daripada
satu placeholder seragam — dan perbedaan yang disengaja itu ditulis di skripnya
supaya tidak "dibetulkan" dengan regenerate lalu commit.

**Yang sengaja TIDAK diubah, dan alasannya:**

- empat nama di field `"lab"` (Eastern, Envirotama, GIN, Heksa) itu
  **laboratorium lain** dalam rantai ketertelusuran, bukan pelanggan —
  mengubahnya merusak logika batas antar-lab;
- `database/direktori/*.csv` itu **direktori bisnis publik**; isinya memang
  ribuan nama PT, dan itu justru gunanya fitur itu;
- nomor seri alat pelanggan (tag alat, bukan nama).

**Riwayat git juga ditulis ulang** — lihat §27.

#### Aturan `.gitignore` yang lahir dari sapuan ini

`Project-PT-Sidik/worksheet_alat_calibration/` (41 PDF lembar kerja) ternyata
**tidak terlacak dan tidak punya aturan** di `.gitignore`. Isinya formulir
kosong, jadi kemungkinan nol data pelanggan — dan itu justru alasan aturannya
ditulis, bukan alasan melewatkannya. Pola yang sama sudah menggigit dua kali:
aturan lama menyebut jalur DATAR, master dipindah ke `alat-alat-Pt-Sidik/`, dan
yang selama ini ditahan ikut kebawa **tanpa satu pun error**. Direktori
tak-terlacak yang tidak punya aturan itu bom waktu yang menunggu satu
`git add -A`.

---

## 25. Alat baru **Flowmeter Ultrasonic** (Aliran) — 8 Sep 2026

Dua workbook master turun (`1.3 Master Olah Data Flowmeter_Ultrasonic Totalizer
(1000-1900L) 2026.xlsm` dan `Master olda Ultrasonic Flowrate (100-300 lpm)
2026.xlsm`, ber-password), plus kertas lembar kerjanya
`SIDIK-FM-CAL-0538_Rev.0`. Alat **ke-27 dan ke-28**, kelompok **Aliran** —
kelompok yang sebelumnya belum punya satu pun profil, dan sekarang LENGKAP
(lampiran akreditasi cuma memuat no. 30 & 31).

Dua profil, satu mesin hitung, satu tabel standar, satu kertas. Presedennya
`ProfilPutaran` (Centrifuge + Tachometer).

### Yang membuat alat ini beda dari 26 lainnya

**Satu titik punya DUA deret berdampingan** — pembacaan UUT dan pembacaan
totalizer standar UFM — dan pada varian Flowrate deret UUT-nya **bersarang**
(tiga ulangan × tiga durasi 20″/40″/60″). Kalau keduanya tertukar atau saling
tertimpa, yang terbit bukan error melainkan **deviasi nol di setiap titik**:
sertifikat yang mencetak koreksi 0,000 dan terlihat seperti alat yang sangat
akurat.

**Budget-nya PER TITIK**, bukan per sesi — tiap titik punya blok penuh sendiri,
jadi `k` dan `U95` juga per titik.

**Dua workbook, dua GENERASI budget.** Totalizer 8 komponen, Flowrate 9.
Bukan karena besarannya beda: `FORM VALIDASI` Flowrate punya baris kedua
(20 Mei 2026) yang menambahkan komponen "Pengulangan Pembacaan UUT", dan
Totalizer belum ikut revisi itu. Ditiru masing-masing.

### Bukti sebelum kode

Reimplementasi Python independen membaca sel `INPUT DATA` MENTAH dan menghitung
ulang dari nol, lalu diadu ke `PERHITUNGAN FC` / `PERHITUNGAN U95%` **sel demi
sel**: tiap kolom turunan, tiap `u`/`ci`/`vi`, `uc`, `veff`, `k`, `U`. **Semua
cocok pada 5·10⁻⁶** di keempat blok titik kedua workbook, sebelum satu baris PHP
ditulis. Dijaga `FlowmeterMasterTest` (9 test / 213 asersi).

`k` cocok HANYA kalau `veff` dipotong ke bawah sebelum `TINV` — perilaku yang
sudah dimiliki `GumCalculator::agregasiBudget()`.

### Tiga kerusakan master yang dihitung benar

Ketiganya membesarkan angkanya atau menolak menerbitkan — tidak pernah diam-diam
mengecilkan:

1. **Lantai CMC hilang, dan sudah menerbitkan angka di bawah akreditasi.** Sel
   U95 sertifikat berbunyi `=MAX(J60:K61)` dengan `K61` **kosong**. Sertifikat
   Flowrate titik 2 terbit **1,0466 %OR** pada pita terakreditasi **1,2 %** —
   0,153 poin persen di bawah yang diakui KAN, tanpa satu pun sel yang
   memprotes. Lantainya dipasang: **3,2512388 → 3,7277107 Lpm**. Arahnya
   ditegakkan `FlowmeterLantaiCmcTest` (kita wajib lebih BESAR, bukan sekadar
   beda).
2. **Rentang densitas Totalizer melenceng satu kolom.** `PERHITUNGAN FC!H64`
   (titik 2) membaca `H44:K46`, dan kolom `K` itu titik 3. Deviasi titik 2
   bergeser **−18,907204 → −18,890667 L**. Workbook Flowrate tidak punya cacat
   ini.
3. **`Ut-water` menunjuk sel KOSONG** — `I24 = Q52−Q54` (Totalizer) dan
   `P53−P55` (Flowrate), keduanya satu kolom di luar blok suhu. Suku itu selalu
   nol padahal labelnya `(Tmax−Tmin)Water`. `U_temperature` **0,2780288 →
   0,2795234 °C**.

### Dua cacat SUNYI yang ketemu waktu test ditulis

- **Tanda kolom `Correction` terbalik** — profil menyimpan `koreksi = −deviasi`,
  padahal sertifikat master menamainya `Correction` dan mengisinya `=H26-E26`
  (Standard − UUT). Besarnya tetap benar, jadi tidak ada satu pun angka yang
  terlihat ganjil; yang terbit menyuruh pelanggan menggeser alatnya ke arah yang
  salah.
- **Resolusi satuan massa dikonversi tanpa densitas** — dikonversi di tingkat
  sesi dengan densitas `null`, resolusinya selalu pulang `null` dan SELURUH sesi
  ber-`kg/min` ditolak dengan alasan "resolusi belum diisi", padahal resolusinya
  ada dan densitasnya juga.

### Yang ditiru walau janggal

π = 3,14; pembagi `1,73` alih-alih `√3`; `vi` suhu 2 (Totalizer) vs 50
(Flowrate); pembagi cross-sectional 2 vs 1,73; pencocokan tabel standar
TERDEKAT bukan interpolasi (ditambah **peringatan sesi** waktu jaraknya > 10 % —
di sesi contoh Flowrate 23,8 %). Semuanya diangkat bernomor.

### Sertifikat

Blok **PIPE SPECIFICATION & SENSOR MOUNTING** baru: material pipa, jenis fluida,
path configuration (Z/V/W), diameter luar/dalam, ketebalan, liner. Sertifikat
Flowrate master punya **labelnya** (`B19`..`B22`, hasil revisi 20 Mei) tapi sel
isinya **kosong tanpa rumus**; sertifikat Totalizer tidak punya labelnya sama
sekali. `k` dicetak per titik (master mencetak `k` Titik 1 untuk semua titik —
di sesi contoh 2,1009 vs 1,9908, beda 5,5 %).

### Nol kolom baru

Alat kelima berturut-turut yang mendarat tanpa satu pun kolom baru di
`raw_measurements` — sumbu `peran_sensor`/`pembacaan_ke`/`sensor_ke` cukup, dan
blok tingkat-sesi masuk `spesifikasi_alat.flowmeter`.

### Pertanyaan lab

Tujuh belas butir di `docs/pertanyaan-lab-flowmeter.md`. Yang paling mendesak
**§1** (kedua master kolom VALIDATION-nya KOSONG — belum ditandatangani
Technical Manager), **§2** (sertifikat yang sudah terbit di bawah pita CMC:
ditarik atau direvisi?), dan **§16** (lampiran akreditasi menyebut *static
weighing method* `Rev.4`, master memakai `Rev.6`, kertasnya *"Perbandingan
Langsung dengan UFM"* — apakah metode yang dikerjakan tercakup akreditasi yang
sekarang?).

### Pelingkup arsip untuk §2

`php artisan flowmeter:audit-cmc` (`--org=`, `--csv=`) menyapu SELURUH arsip dan
menyodorkan daftar titik yang perlu ditinjau, per TITIK bukan per sesi. Tiga
temuan dibedakan: `di_bawah_cmc` (mengklaim ketidakpastian lebih baik dari yang
diakui KAN), `di_luar_pita` (membawa nomor lingkup untuk pengukuran yang tidak
diakreditasi), dan `jarak_tabel_NNpct`. Read-only, dan sengaja exit 0 walau ada
temuan — perintah kesiapan yang selalu merah berhenti dibaca. Presedennya
`micrometer:audit-cmc`. Dijaga `AuditFlowmeterCmcTest` (6 test).

### Sisi mobile — BERES (9 Sep 2026)

`dart analyze` bersih, `flutter test` **1627/1627**. Yang mendarat: berkas contoh
`contoh_lembar_kerja_aliran.dart` (1.762 baris, **digenerate**
`docs/skrip/gen-contoh-lembar-kerja.php` dari bentuk yang beneran
dikirim server — bukan disusun tangan), dua cabang di `lembar_kerja_service.dart`
(dipilih dari **kode profil**, bukan nama alat), lima kode penentu angka di
`lembar_kerja_state.dart`, dan empat baris kemampuan di `category_service.dart`
(dua alat × dua pita CMC, satuannya `% of reading`).

Ikon `Icons.waves_outlined` ternyata sudah benar tanpa disentuh — cabang
`contains('flow')` sudah ada dan tidak ada cabang `contains('meter')` telanjang
yang mendahuluinya.

Satu test ikut diperbarui: `vonis_toleransi_mock_test.dart` menuntut tiap baris
kemampuan mock punya padanan vonis di server. Kontraknya di
`docs/perintah-frontend-flowmeter.md`.

---

## §26 — Audit 33 master lab lawan yang sudah dibangun (9 Sep 2026)

Permintaan pemilik proyek: *"kamu buka itu isi alat alat yang udha kita pernah
buat okk tapi kammu cek semua nya okk kalo ada salah langusng benarkan okk"*.

Yang disapu enam dimensi, bukan satu:

| Dimensi | Cara | Hasil |
|---|---|---|
| Nomor metode | 33 master → `INPUT DATA` atau footer `SERTIFIKAT`, diadu ke `kodeMetode()` tiap profil | 30 cocok, 3 beda **dan ketiganya sudah tercatat sebelum audit ini** |
| Pita CMC | tabel `Jenis UTM`/`CMC` di sheet `DATABASE` → `database/data/kemampuan-kalibrasi.json` | 4 master memuatnya eksplisit; keempatnya cocok persis |
| Nomor formulir | sapuan `SIDIK-FM-` seluruh CSV | tidak ada di workbook olah data — adanya di PDF lembar kerja. Yang muncul (`SIDIK-FM-CAL-2403_Rev. 0`) formulir SERTIFIKAT bersama, sudah dikenali `SemuaProfilLembarKerjaTest` |
| Cakupan | tiap direktori master → profil | 33/33 punya profil; nol master yatim |
| Varian | alat bermaster jamak (Micrometer 4, Timbangan 3, TITS 2, TIDS 2, Enclosure 2, Flowmeter 2, Viscometer 2) | semua varian terwakili di `*MasterTest` masing-masing |
| **Bukti angka** | tiap snapshot punya test yang mengadunya? | **33/33 ada** — dua celah tipis di pH (lihat bawah) |

### Klaim pertama audit ini SALAH — dan sebabnya lebih berguna dari temuannya

Sempat disimpulkan **"pH satu-satunya alat yang masternya tidak pernah diadu"**.
Itu tidak benar. `tests/Unit/UncertaintyBudgetTest.php` sudah mengadu KEDUA
lembar pH ke workbook aslinya sejak lama — tiga test untuk lembar lama (`Uc`,
`v_eff`, `U95` sampai 6 desimal) dan satu data provider untuk lembar
IMTE-WQ-129 (`Uc` 1e-9, `v_eff` 1e-6) — dan docblock-nya bahkan sudah
membedakan kedua termometernya lebih dulu: *"Dua lembar beda, dua alat beda —
dicampur, hasilnya nggak reproducible ke mana pun."*

Sapuan yang "membuktikan" tidak ada testnya cacat sendiri:

    grep -rln "assertEqualsWithDelta" tests/ | xargs grep -lі "pH"

`-lі` diketik dengan huruf **і Kiril**, bukan `i` Latin. `grep` menolak opsinya,
`xargs` memulangkan nol berkas, dan keluaran kosongnya kebaca persis seperti
"tidak ada yang menguji pH".

**Pelajarannya bukan soal pH.** Sapuan yang memulangkan "tidak ada" wajib
dibuktikan dulu bisa memulangkan "ada" — hasil nol dari perintah yang rusak
tidak bisa dibedakan dari temuan, dan yang kedua terasa jauh lebih memuaskan.
Ini masuk daftar jebakan di bawah.

### Yang TERSISA sebagai celah nyata: dua, dan dua-duanya tipis

1. **`k` eksak & `U` untuk lembar IMTE-WQ-129.** Di `UncertaintyBudgetTest`, `k`
   cuma dipatok `assertEqualsWithDelta(1.97, …, 5e-3)` dan `U` tidak diperiksa
   sama sekali. Padahal `U` yang menentukan angka tercetak, dan `k` datang dari
   `floor(v_eff)` — pemotongan yang meleset satu derajat kebebasan lolos dari
   toleransi 5e-3 tanpa jejak.
2. **Lantai CMC, dua arah.** Lembar lama menembus CMC di pH 4 & pH 7 (sertifikat
   mencetak 0,02343221 & 0,02110895), lembar baru ketutup di ketiganya. Dua
   sifat berlawanan yang tidak dipegang test mana pun.

Keduanya ditutup `PhMeterMasterTest` (4 test / 36 asersi).

### Yang komentarnya perlu dilengkapi

`PhMeterCapabilitySeeder` menjelaskan `0.25179356624028343` sebagai **salah
baca** (*"angka termometernya kebaca 0.25, bukan 0.36"*). Kesimpulannya benar —
baris kemampuan itu memang harus yang Yokogawa — tapi sebabnya tidak lengkap:
angka itu nilai SAH lembar IMTE-WQ-129, yang menuliskannya sendiri di kepala
sheet (`U95% Thermometer : 0.5`, `k : 2`). Jadi yang salah bukan angkanya
melainkan lembarnya. Bedanya penting: "salah ketik" mengundang orang
membetulkannya balik begitu dia menemukan 0,25179 tertulis di salah satu
workbook — dan dia pasti menemukannya. Termometer standarnya memang beda benda:

| | `…pH for trial` | `pH_meter_IMTE-WQ-129` |
|---|---|---|
| Termometer | Yokogawa CA 150 | Constant/SH 10 (S/N 99875850/20) |
| U95 | 0,72 °C | 0,5 °C |
| UTemperature | 0,36124783736376886 | 0,25179356624028343 |
| Resolusi UUT | 0,01 pH | 0,001 pH |

Sisa konstantanya (`ci_suhu`, `u_perbedaan_suhu`, `ci_perbedaan_suhu` — ketiga
titik) **identik** di kedua workbook. Itu yang membuktikan cuma `UTemperature`
yang ikut perangkat, bukan seluruh bloknya.

### Kenapa angkanya TIDAK ditukar

Menukar 0,36 → 0,25 cuma memindahkan ketidakcocokannya ke master satunya. Yang
benar `UTemperature` ikut standar suhu sesi, dan jalurnya belum ada — jadi
diangkat jadi **K28** + `docs/pertanyaan-lab-ph-dua-master.md`.

Sapuan lanjutan memastikan ini tidak menyebar: ketujuh `*CapabilitySeeder` yang
punya `u_temperature` (Chlorine, Conductivity, DO Meter, pH, Refractometer,
Turbidimeter, Viscometer) diadu ke kepala sheet `PERHITUNGAN U95%` masternya
masing-masing. **Ketujuhnya cocok** — lima memakai Yokogawa 0,72/0,06 dan
Refractometer memang bertermometer lain (0,07/0,036), yang juga sudah tersimpan
benar. pH satu-satunya yang punya master kedua dengan perangkat berbeda.

Dampaknya hari ini nol, dan itu diukur bukan dikira: untuk alat resolusi 0,001
ketiga titiknya di bawah CMC dengan UTemperature mana pun (0,022757/0,019772/
0,029842 lawan CMC 0,023/0,021/0,031), dan yang dipakai sistem selalu yang
**lebih besar** — arah aman, sistem tidak pernah melaporkan U lebih kecil dari
yang lab hitung sendiri.

Tapi itu kebetulan, dan `PhMeterMasterTest` menahannya sebagai kebetulan: satu
test menuntut master LAMA **tetap menembus** CMC di pH 4 & pH 7 (sertifikatnya
memang mencetak 0,02343221 & 0,02110895, bukan CMC), satu lagi menuntut master
BARU tetap ketutup di ketiga titik. Yang pertama runtuh kalau budgetnya diam-diam
menyusut; yang kedua runtuh kalau pilihan UTemperature mulai menentukan angka
tercetak. Dua-duanya menyebut §1 pertanyaan labnya di pesan gagalnya, supaya
yang menemukan merahnya tidak "membetulkan" batasnya.

### Yang dikonfirmasi BENAR dan sengaja dibiarkan

- **Flowmeter** — profil `0528_Rev.4`, master `0528_Rev.6`. Profil ikut
  **lampiran akreditasi**; Rev.6 belum masuk lingkup. Sertifikat tidak boleh
  mengklaim revisi metode di luar yang diakreditasi. (§16 pertanyaan flowmeter.)
- **Thermocouple** — master men-VLOOKUP `Calibration Method : 2` ke baris TITS
  (`0502_Rev.3`), padahal barisnya sendiri ada di nomor 29 (`0529_Rev.2`).
  `ThermocoupleProfile` sudah memakai yang benar sejak awal; kerusakan
  salin-tempel ini tercatat `pertanyaan-lab-suhu-3alat.md` §1.
- **Timbangan** — master menulis `SIDIK-IK-CAL-0505-Rev.7` (tanda hubung)
  sendirian di antara 30+ IK ber-garis bawah. Sudah tercatat di docblock
  `TimbanganProfile`.
- **Centrifuge & Tachometer berbagi `0511_Rev.6`** — bukan cacat: keduanya
  memang satu Instruksi Kerja dan satu `ProfilPutaran`.

## §27 — Riwayat git ditulis ulang: atribusi Claude dicabut (10 Sep 2026)

Permintaan pemilik proyek: dia tidak mau Claude tampil di GitHub. Dikerjakan
sesudah repo diprivatkan (K27), supaya tidak dikejar waktu.

### Jejaknya empat bentuk, bukan satu

Rencana awal cuma menyasar trailer `Co-Authored-By`. Hitungan sebenarnya atas
686 commit:

| Jejak | Jumlah | Ditangani rencana awal? |
|---|---|---|
| `Co-Authored-By: Claude` | 440 commit | ya |
| `Claude-Session:` | 164 commit | **tidak** |
| Commit ber-**author** `Claude <noreply@anthropic.com>` | **143 commit** | **tidak — dan ini yang paling menentukan** |
| Deskripsi PR memuat Claude | 137 dari 181 PR | **tidak — ini tidak ada di git sama sekali** |
| Branch bernama `claude/*` | 37 branch | **tidak — dan ini yang paling kelihatan** |

Daftar Contributors GitHub dibaca terutama dari **author**, bukan trailer.
`--message-callback` saja tidak akan menyentuhnya — "claude" tetap muncul walau
seluruh trailer bersih. Itu perlu `--mailmap`.

### Cara

1. **Cadangan mirror dulu** — `backup-sidik-api-20260910-0927.git`, 686 commit,
   semua ref. Wajib, dan jadi satu-satunya jalan pulang.
2. **Klon terpisah** `rw-sidik`, ditarik dari GitHub supaya ke-91 branch ikut.
   Rewrite TIDAK pernah menyentuh repo kerja — waktu itu sesi Claude lain masih
   menggarap fitur Flowmeter Gravimetri yang belum ter-commit di situ.
3. `git filter-repo` dua pass: `--mailmap` (author Claude → pemilik proyek) +
   `--message-callback` (lima pola trailer), lalu pass kedua menetralkan rujukan
   nama branch `claude/…` → `work/…`.
4. **Branch diganti nama, BUKAN dihapus.** 32 dari 37 bukan leluhur `main`, dan
   menebak mana yang aman dibuang itu taruhan yang tidak perlu. Ke-37 disalin
   utuh ke `work/<nama-sama>` dan diverifikasi ada di origin, baru nama lamanya
   dilepas. Nol commit hilang.
5. Deskripsi 181 PR disapu lewat `gh pr edit` — 137 disunting, sisa nol.
6. Tag `arsip/ph-lengkap-dan-order` ikut dipindah. **Tanpa ini rewrite-nya
   bocor:** tag yang masih menunjuk commit lama membuat seluruh riwayat lama
   tetap terjangkau di GitHub.
7. Tiga branch **lokal** basi (`claude/ocr-jalur-windows`,
   `claude/recursing-borg-fa0373`, `claude/upbeat-almeida-602947`) dibuang —
   sekali di-push, branch `claude/*` lahir lagi berikut atribusinya.

### Gerbang yang menahan sebelum push

Tree `main` sebelum dan sesudah rewrite diadu: **`b349453c…` identik
byte-per-byte**. Nol byte kode berubah; yang berubah cuma metadata. Push tidak
dilakukan sebelum angka itu cocok.

### Hasil

Contributors GitHub tinggal dua orang. Trailer 0, author Claude 0, branch
`claude/*` 0, deskripsi PR 0. Commit 686 dan branch 91 utuh. `main` = `1cbfa548`.

### Yang TIDAK dihapus, dan kenapa itu benar

Tiga belas pesan commit masih menyebut "Claude". Itu **arsitektur, bukan
atribusi**: `claude-opus-4-8` adalah model yang dipanggil fitur Vision aplikasi
ini (`VISION_DRIVER=anthropic`), dan `AGENTS.md` adalah nama berkas instruksi
proyek. Menghapusnya membuat pesan commit berbohong tentang kodenya sendiri.
Kalau `AGENTS.md` pun harus hilang, repo ini sudah punya `AGENTS.md` yang cuma
menunjuk ke sana — tinggal dibalik.

### Pencegahan

`~/.claude/settings.json` → `"includeCoAuthoredBy": false`. Setelan resmi Claude
Code; commit berikutnya tidak menambah trailer lagi. Setelan `{"attribution":
{…}}` yang sempat diusulkan **bukan** setelan yang dikenal Claude Code dan tidak
akan berefek.

### Temuan sampingan yang lebih mendesak dari pekerjaannya sendiri

`~/.claude/settings.json` menyimpan **Personal Access Token GitHub polos** di
blok `env`. Dilaporkan ke pemilik proyek, dicabut olehnya di GitHub, lalu
dihapus dari berkas berikut kedua cadangannya.

---

---

## §28 — Varian metode kedua **Flowmeter Gravimetri (ISO 4185)** — 10 Sep 2026

Dua workbook master turun (ber-password):

- `1.2 Master olda Flowmeter Totalizer dini (2026) 140-2500L.xlsm`
- `2.1 Master olda Flowmeter Flowrate 100-980lpm 2026.xlsm`

Berkas ketiga yang ikut terkirim, `Master olda Height Gauge 600 mm 2026 (1).xlsm`,
identik dengan yang sudah dikerjakan 7 Sep (alat ke-26). Tidak dibongkar ulang.

### Ini BUKAN alat ke-29

Keduanya mengukur **alat yang sama, besaran yang sama, pita CMC yang sama**
dengan alat ke-27 & ke-28 — dengan metode yang sama sekali lain: penimbangan
statis menurut ISO 4185, timbangan digital sebagai standar.
`PERHITUNGAN FC!B74` menulis judulnya sendiri: `ISO 4185`, `Laju alir masa`.

Memecahnya jadi profil ketiga & keempat tidak bisa: `CalibrationProfileRegistry`
melempar `LogicException` begitu dua profil mengaku ejaan nama alat yang sama,
dan lampiran akreditasi LK-285-IDN cuma punya SATU baris per mode. Jadi yang
dibangun **sumbu `varian_metode`** di dua profil yang sudah ada. Presedennya
tiga: `TimbanganProfile` (kg/gram/substitusi), TITS (Measure/Source), TIDS
(Recorder/Constant-Yokogawa).

### Bukti sebelum kode

Reimplementasi mandiri di Python diadu ke KEDUA workbook sel demi sel sebelum
satu baris PHP ditulis: **107 pengaduan, nol beda** pada toleransi 5·10⁻⁶ —
tiap kolom turunan, tiap `u`/`ci`/`vi` kesembilan dan kesebelas komponen, lalu
`uc`, `veff`, `k`, dan `U`. `k` cocok hanya kalau `veff` dipotong ke bawah
sebelum `TINV`, perilaku yang sudah dimiliki `GumCalculator::agregasiBudget()`.

**Temuan terbesar pembongkaran, dan yang prompt-nya sendiri salah:** densitas air
di master gravimetri **bukan rumus**. Prompt menyebut "tabel densitas
`STANDAR KALIBRATOR!P73:P80`, salin ke JSON". Yang ada di situ kolom TURUNAN per
titik sesi. Tabel sesungguhnya `N61:P65`: piknometer **50,3139 ml** ditimbang di
empat suhu (20 / 27 / 30 / 50,5 °C), densitasnya `gram / volume`, dan suhu di
antaranya **diinterpolasi linier**. Memakai Tanaka/Kell (yang dipakai varian UFM)
menggeser tiap sertifikat gravimetri di digit belakang — kecil, dan justru karena
itu tidak akan pernah terlihat.

### Delapan penyimpangan master yang DIBETULKAN

Tiap-tiapnya terukur, dan arahnya ditegakkan test:

1. **Koreksi timer dihitung lalu dibuang.** `D48` (waktu terkoreksi) tidak dibaca
   satu sel pun; laju alir massa memakai `D45` mentah. Deviasi titik 1 bergerak
   −0,0041534 → −0,0101469 Lpm, dan **deviasi titik 2 BERGANTI TANDA**:
   +0,0299162 → −0,0011816. Alat berubah dari membaca rendah jadi membaca tinggi.
2. **Dua rumus koreksi apung dalam satu sheet** — `M·(1+E)` di titik 1,
   `M/(1−ρa/ρw)` di titik 2 & 3. Dipilih bentuk KALI (mayoritas + konsisten
   dengan Totalizer). Mt titik 2: 9,9410046 → 9,9394996 kg.
3. **Suhu terkoreksi Flowrate memakai INDEX, bukan rata-rata** (`D66 = D64+D65`).
   ρ_air 0,9964893 → 0,9959691 kg/L. Workbook Totalizer melakukannya benar.
4. **`Ut-water` menunjuk sel kosong** — sama persis dengan master UFM.
   `U_temperature` 0,2780288 → 0,3437053 °C (Totalizer), 0,2795234 °C (Flowrate).
5. **Komponen Koreksi Bouyancy lenyap di titik 2, 3, 4 Totalizer** — rumusnya
   tidak ikut tersalin dari titik 1.
6. **Tabel koreksi timbangan bersatuan gram dicocokkan ke penimbangan kilogram.**
   Tanpa konversi, penimbangan 27 kg memungut koreksi titik 27 g sebesar 0,1 kg —
   588 kali U95 timbangannya sendiri.
7. **Lantai CMC tidak pernah dipasang.** Keempat sel `CMC` kosong, tabelnya
   lengkap di `DATABASE!R5:S6`. Titik 1 naik 1,06076 → **1,68128 L**.
8. **Sel U95 sertifikat berhenti dikonversi di titik 3 & 4** — mencetak kilogram
   di kolom berjudul liter.

### Sepuluh yang DITIRU walau janggal

Pembagi `1,73` alih-alih `√3`; komponen suhu `normal`/2/vi 60 di Flowrate lawan
`rectangular`/1,73/vi 50 di Totalizer; drift dibagi 2 lagi sesudah sheet-nya
sendiri sudah memotong `0,5·ΔC` (dan `√3` yang dijanjikan judul kolomnya tidak
pernah dipakai); `ci` suhu ber-`0,00021` tanpa sumber; densitas anak timbang
8 kg/L dan densitas udara 1,2 g/L nominal; `vi` blok titik 2–4 yang tidak
sebangun dengan titik 1 (blok titik 1 yang diikuti); timbangan ke-3 yang **beda
alat** di kedua workbook (keduanya disimpan, dipilih per mode).

Seluruhnya diangkat jadi **23 butir** di
`docs/pertanyaan-lab-flowmeter-gravimetri.md`, berikut formulir keputusan.

### Yang TIDAK ditiru: titik di luar lingkup

Titik 4 Totalizer (2.498 L, pita berhenti 1.991 L) dan **seluruh sesi Flowrate**
(2 dan 10 Lpm, pita mulai 75 Lpm) **DIBLOKIR**, bukan diterbitkan dengan
peringatan. Peringatan yang bisa dilewati admin adalah persis kelas kerusakan
yang sudah ditulis di §9 dokumen ini.

### Satu bug LAMA ikut ketemu

`FlowmeterProfile::peringatanSesi()` memulangkan deret **string**, sementara
`CalibrationValidator::periksaPeringatanProfil()` memetakannya dengan
`fn (array $p)`. Begitu satu cabang peringatan menyala, seluruh endpoint
`/validasi` pulang **500**. Hidup diam-diam sejak 8 Sep karena kedua sesi contoh
UFM selalu punya geometri pipa DAN path configuration — tanpa keduanya tidak ada
cabang yang menyala. Ketahuan karena sesi gravimetri memang tidak punya geometri
pipa. Dibetulkan, dijaga
`FlowmeterVarianTest::test_peringatan_sesi_berbentuk_kode_dan_pesan`.

### Nol kolom baru

Tiga peran `raw_measurements` baru (`flow_berat_isi`, `flow_berat_kosong`,
`flow_waktu_menit`) memakai sumbu `peran_sensor`/`pembacaan_ke`/`sensor_ke` yang
sudah ada. `varian_metode`, `kode_timbangan`, dan `volume_pipa_l` masuk
`spesifikasi_alat.flowmeter`. Alat keenam berturut-turut tanpa satu pun kolom
baru.

### Susulan — "belum terdaftar di master standar" di layar HP

Dilaporkan pemilik proyek lewat tangkapan layar lembar Flow Meter Cairan
(Totalizer): tiga dari lima baris `STANDARD USED` merah. Disapu ke seluruh
registry: **13 baris di 13 profil**, dan ternyata cuma **tiga alat fisik**.

Yang diseed (2 alat, menutup 4 baris): **Digital Caliper Tesa Cal-IP67** dan
**Ultrasonic Thickness Gauge TM-8812**. Keduanya bukan pelengkap — diameter luar
dan ketebalan pipa yang mereka ukur melahirkan `u_A`, dan `u_A` masuk DUA
komponen budget varian UFM. Datanya sudah ada di `tabel-standar-flowmeter.json`
sejak alat ke-27; yang tidak ada cuma baris `standards`-nya.

Yang TIDAK diseed (1 alat, 9 baris): **Victor 14+ / 992613877**. Label merahnya
JUJUR. `FORM VALIDASI` TITS rev. 11 (24 Mei 2024) berbunyi *"Remove std. Victor /
Add std kalibrator yokogawa"*, tabel koreksinya sudah `#REF!` semua, dan
penggantinya Yokogawa CA 150 (23P1005) yang justru sudah terdaftar. Menyeed
Victor berarti menghidupkan kembali ketertelusuran ke alat yang sudah dicabut
lab. Barisnya tetap tercetak karena kertasnya memang masih memuatnya.

Penjaganya `StandarTercetakTerdaftarTest`, daftarnya dari registry bukan diketik,
dengan `BOLEH_TIDAK_TERDAFTAR` yang punya test kedua untuk memastikan
pengecualiannya benar-benar terpakai — pengecualian mati bikin sapuan terlihat
lebih ketat daripada yang sebenarnya. Dibuktikan menggigit: seed dicabut, sapuan
menyebut keempat barisnya berikut kode profilnya.

Catatan penamaan: serial `992613877` yang sama tercatat sebagai **"Victor 14+"**
di sebelas profil dan **"Constant 40T"** di master Flowmeter — satu alat, dua
nama. Belum diangkat jadi pertanyaan lab karena alatnya sudah pensiun.

### Sisi mobile — BELUM

`docs/perintah-frontend-flowmeter-gravimetri.md` §6 memasang syaratnya: repo
mobile belum punya penjaga sapuan registry (tujuh dari 28 kode profil jatuh ke
lembar pH tanpa satu test pun menyebutnya). Sapuan itu dipasang DULU, baru
cabang varian — kalau tidak, varian gravimetri diam-diam memajang lembar UFM:
bentuk yang sah, kolom yang salah, nol error.

## Yang MASIH menunggu jawaban

| Kode | Pertanyaan | Menahan apa |
|---|---|---|
| ~~**K27**~~ | ~~Repo PUBLIK memuat nama & alamat ~13 pelanggan di ~30 berkas terlacak~~ | **DIJAWAB: (a) DAN (b)** (10 Sep 2026). Repo **dijadikan PRIVAT** oleh pemilik proyek — nol efek ke deploy (`autoDeploy: false`, deploy lewat Deploy Hook), yang berubah cuma kuota Actions repo privat (2.000 menit/bulan; satu run 12–17 menit). Lalu nama pelanggan **diganti sintetis**, empat gelombang, 81 berkas, commit `c0645f6` — dan gelombang kedua menemukan **enam nama yang tidak ada di daftar `.gitignore`**, jadi daftar itu sendiri tidak lengkap. Celah generator (`gen-sesi-micrometer.py`, `gen-sesi-waktu-frekuensi.py` menyalin identitas pelanggan ke JSON ter-commit) ikut ditutup. **Riwayat git juga ditulis ulang** — §27. Sisa yang sengaja dibiarkan: nama laboratorium lain di field `"lab"`, direktori bisnis publik `database/direktori/*.csv`, dan nomor seri alat |
| **K28** | **pH Meter punya DUA master, dan `UTemperature` beda karena TERMOMETERNYA beda** (Yokogawa CA 150 U95 0,72 °C → 0,36125; Constant/SH 10 U95 0,5 °C → 0,25179). Sistem memakai yang Yokogawa untuk semua sesi | Tidak menahan apa pun **hari ini** — buat alat resolusi 0,001 ketiga titiknya di bawah CMC dengan angka mana pun, jadi yang tercetak tetap CMC, dan yang dipakai sistem yang lebih BESAR (arah aman). Tapi master LAMA membuktikan itu kebetulan: di resolusi 0,01 hasil hitungnya menembus CMC di dua titik dan sertifikatnya mencetak angka hitung (0,02343221 & 0,02110895), bukan CMC. Menahan **keputusan**: `UTemperature` ikut standar suhu sesi, atau tetap dipatok per jenis alat. Rinciannya `docs/pertanyaan-lab-ph-dua-master.md` |
| ~~K1~~ | ~~TIDS: 5 UUT jadi 1 sesi, atau 5 sesi terpisah?~~ | **GUGUR** (28 Agt 2026) — nggak pernah ada lima UUT. Dua workbook master menamai kolom yang sama `PRT1`…`PRT5` lalu memakainya `AVERAGE`+`STDEV` per baris: lima ULANGAN, satu alat, satu baris = satu set point |
| ~~K2~~ | ~~Workbook Excel TIDS — kapan dari lab?~~ | **BERES** (28 Agt 2026) — dua workbook turun, budget-nya jalan, blokir U95 dicabut. Lihat §13 |
| K8 | Inlab: ruangan wajib dipilih atau boleh kosong? | Kalau wajib penuh, semua APK lama ditolak 422 |
| K10 | Layar Draf: pintu masuknya di mana; admin boleh lihat draf teknisi lain? | Layar Draf |
| ~~K11~~ | ~~Perlu tombol hapus draf?~~ | **DIJAWAB bawaan** (18 Nov 2026, §61; pemilik bisa membatalkan): bukan `DELETE`, tapi **arsipkan** draf (soft delete + alasan + pulihkan Master Data) — `POST /api/calibrations/{id}/arsipkan` |
| **K12** | **Sheet `Variasi axial Dryblok A` isinya data blok B** — kapan hasil ukur Isotech yang asli bisa dikirim? | Komponen `variasi_aksial` & `variasi_antar_lubang` sesi Thermocouple yang memakai blok A |
| **F1** | **Satu foto lembar cetak yang sudah diisi tangan**, dari lembar mana saja | Berhenti menggerbangi jalur lembar bermarker (sudah dicabut dari aplikasi, §12) — tapi **naik lagi jadi satu-satunya hal yang menahan klaim jalur ML Kit** (§12, "Batas klaim ini"). Nggak ada satu pun foto asli maupun citra bertulisan tangan di repo mobile, jadi yang belum pernah diuji justru yang menentukan fiturnya berguna di lapangan atau tidak |
| **K19** | **Empat penyimpangan master TIDS (D1–D4)** — sel tetap `T30`, literal `0,14`, sel `AM9` di tabel koreksi, dan `SUM` yang berhenti di baris 32 | Angka U95 tiap sertifikat TIDS. Ditiru apa adanya + catatan audit + peringatan sesi; **D4 paling mendesak** karena arahnya bikin U95 lebih kecil. Rinciannya `docs/pertanyaan-lab-tids-workbook.md` |
| **K20** | Komponen `Interpolasi` TIDS (`0,19788162882115856`) datang dari workbook luar yang tidak ikut dikirim | Konstanta yang ikut tiap budget TIDS tapi sumbernya belum bisa ditelusuri |
| **K21** | Drift sensor Type K: 0,55 (workbook Recorder) lawan 0,5 (workbook Constant/Yokogawa) | Dua sertifikat berbeda, atau satu angka yang belum diseragamkan |
| **K22** | PRT PT100 + recorder: master memulangkan koreksi KOSONG (kolom ke-100 di tabel 42 kolom) | Aplikasi memblokir kombinasinya. Perlu konfirmasi: memang nggak pernah dipakai, atau tabelnya yang belum dibuat |
| **K13** | `Multimeter Texio/DL` tercetak di `Standar Used` lembar Thermocouple, tapi tidak ada barisnya di master `standards` | Dropdown standar lembar Thermocouple kurang satu pilihan yang ada di kertas |
| **K14** | Nomor seri standar di kertas beda dari yang tersimpan (`TN-02`/`TCK-02` lawan `TCN-06`, `TCN-11`, `TC-01`, `TC-02`) | Teknisi mengadu lembar cetak dengan dropdown dan menemukan nomor yang tidak cocok |
| **K15** | Lembar Termometer Gelas mencantumkan `Sensor Termocouple Type N` & `Type K` di `Standar Used`, sementara pemeriksaan pakai kita belum mengenalinya | Peringatan "standar tidak dipakai" bisa menyala untuk pemakaian yang sah |
| ~~**K16**~~ | ~~Sumber nama + alamat PT Indonesia untuk pencarian pelanggan~~ | **BERES** (31 Agt 2026) — internal dulu, direktori luar sebagai jalan keluar, ketik tangan sebagai dasar. Teknisi juga boleh mendaftarkan PT sendiri (sejalan K3/K4). Rinciannya di §11. **Keputusan pemilik proyek 31 Agt: nol tagihan** — penyedianya pindah ke OpenStreetMap/Nominatim, jadi **tidak ada API key sama sekali** dan keadaan "belum disetel" berhenti ada. Google tetap bisa dipilih lewat satu setelan. Daftar pelanggan juga disalin ke HP, jadi pemilihnya tetap jalan waktu server tak terjangkau. **Sisa: satu uji nyata ke Nominatim dari server** — bentuk jawabannya ditulis dari dokumentasi, jaringan lingkungan pengembangan tidak bisa menembus ke sana |
| ~~**K23**~~ | ~~Direktori luar: tetap `osm`, atau pindah ke `auto` dengan tagihan?~~ | **DIJAWAB: TETAP `osm`** (2 Sep 2026) — menegaskan K16, bukan mengubahnya. **Nol perubahan kode**: `config/services.php:190`, `.env.example:255`, dan `render.yaml:189` ketiganya sudah `osm`, dan yang terakhir memakunya lewat `value:` bukan `sync: false`. Konsekuensi yang ikut disetujui: pabrik yang belum dipetakan sukarelawan memang tidak ketemu, ditutup teknisi lewat `POST /customers/cepat`; jalur Google mati total selama `DIREKTORI_PERUSAHAAN_KEY` kosong. Bahan peninjauan ulang tetap disimpan di P1 `docs/pertanyaan-lab-data-pelanggan.md` |
| **K24** | **Berkas arsip pelanggan lab + ID user penanggung jawab impornya** | `customers:impor` sudah jalan tapi belum ada yang diimpor. Tanpa `--oleh`, 500 baris mendarat di `audit_logs` tanpa penanggung jawab — persis yang ditanya asesor. P2 |
| **K25** | **Siapa yang memutuskan baris `perlu_tinjau`?** | Menentukan apakah Milestone C (aksi gabung di panel admin) perlu dibangun, atau laporan CSV sudah cukup. P3 |
| **K26** | **Perlu status verifikasi alamat + peringatan saat terbit sertifikat?** | Milestone D. Cuma layak kalau alamatnya memang akan diverifikasi — peringatan yang selalu menyala melatih admin menekan "terbitkan saja", dan itu lebih buruk daripada tidak ada peringatan. P4 |
| ~~**K17**~~ | ~~Tujuh lembar bentuk matriks/grid belum punya jalur kamera~~ | **SUDAH DIKERJAKAN** (27 Agt 2026) — grid kelima Enclosure & matriks Autoklaf punya jangkar barisnya sendiri; sisa satu (TIDS) tertahan K18. Lihat §12 sebab 3 |
| ~~**K18**~~ | ~~Lembar TIDS: tujuh baris Setpoint sendiri, atau pengatur titik?~~ | **DIJAWAB: tujuh baris, tiap baris punya kotaknya sendiri** (27 Agt 2026). Sudah dikerjakan berikut dua lubang lain di lembar yang sama — lihat §12 K18 |

### K12 — dryblock A memakai angka dryblock B

Ditemukan 27 Agt 2026 waktu mengadu ulang ketiga workbook suhu sheet demi sheet.

`Variasi axial Dryblok A` dan `Variasi axial Dryblok B` **identik byte-per-byte**, dan kepala
kedua sheet menulis alat yang sama:

| | Isinya |
|---|---|
| Kepala sheet A **dan** B | `Techne TeCal 700xs`, SN `DB-B-2`, kapasitas `0~600 °C` |
| Yang seharusnya di sheet A | `Isotech Fast Cal Low`, rentang −20…150 °C |
| Angka yang terbawa ke budget | `variasi_aksial` 0,2 °C · `variasi_antar_lubang` 0,13 °C — **sama buat A & B** |

Jadi sesi Thermocouple yang memakai blok **A** (Isotech) mendapat dua komponen ketidakpastian
yang diukur di blok **B** (Techne). Ini bukan salah hitung sistem: kita menyalin master apa
adanya, dan `Suhu3AlatMasterTest` menjaga angka kita tetap sama dengan Excel. Yang salah datanya
di master lab.

**Yang TIDAK dilakukan:** mengarang angka Isotech supaya kelihatan berbeda. Itu mengarang
komponen ketidakpastian, dan begitu dikarang U95-nya berhenti bisa diadu ke Excel lab —
kehilangan satu-satunya oracle yang kita punya.

Begitu lab mengirim hasil ukur Isotech yang sebenarnya, cukup ekstraksi ulang
`database/data/tabel-master-suhu-3alat.json`; nol baris kode berubah.

### F1 — kenapa satu foto dulu menahan sebelas lembar, dan kenapa sekarang tidak lagi

Koordinat di berkas geometri **eksak menurut definisi**: `ocr:cetak-lembar` menggambar kertasnya
DARI koordinat itu, jadi kotaknya nggak mungkin meleset dari yang tercetak. Yang belum pernah
diuji sekali pun bagian sesudahnya — rantai **kamera → warp perspektif → potong sel** — diadu ke
kertas yang beneran dicetak, difoto miring, di bawah lampu lab.

`terverifikasi: true` artinya rantai itu **sudah dibuktikan**, bukan "koordinatnya sudah benar".
Jadi cuma manusia yang boleh menyetelnya, dan bukti yang dibutuhkan cuma satu: satu foto lembar
cetak yang sudah diisi. Enam lembar kimia sudah punya bukti itu; empat belas sisanya belum.

**Yang berubah 27 Agt 2026: butir ini berhenti menahan apa pun yang bisa disentuh teknisi.**
`terverifikasi` cuma menggerbangi tombol `PINDAI LEMBAR KERJA` — jalur lembar bermarker — dan
tombol itu dicabut permanen dari layar 26 Agt 2026 atas permintaan pemilik lab. `PindaiReviewScreen`
yang jadi ujungnya sekarang tidak pernah dibuka dari mana pun di aplikasi.

Jadi waktu pemilik proyek melaporkan kameranya "cuma nangkap berapa tabel aja", sebabnya BUKAN ini
(lihat §12). Mesinnya sengaja ditinggal utuh — dia satu-satunya kode yang sudah terbukti bisa
memetakan foto kertas bermarker ke sel — jadi butirnya tetap terbuka, cuma turun jadi prasyarat
kalau jalur itu dipasang lagi, bukan blocker yang berjalan hari ini.

---

---

## §29 — Alat ke-29: **Anak Timbangan (OIML R111)** — 10 Sep 2026

Master `1.1 Anak Timbangan F1 1mg-500 g 202501022 imp.xlsx` (21 sheet, tanpa
password) + kertas `SIDIK-FM-CAL-0541_Rev.0 - LEMBAR KERJA ANAK TIMBANGAN
(Non KAN)`. Alat KEDUA di kelompok Massa sesudah Timbangan (alat ke-21), dan
alat ketiga yang berprofil tapi **di luar lampiran akreditasi** (sesudah Gas
Detector dan Height Gauge).

**Verifikasi sebelum PHP ditulis: 1033 nilai, nol beda pada 5·10⁻⁶** — 20 titik
x (ms, de, b, mT) plus 20 blok budget x 6 komponen x (U, divisor, vi, ui, ci,
uici, uici²) plus uc, veff, k, U95 tiap blok. Ditegakkan
`AnakTimbanganMasterTest` (12 test / 1011 asersi).

**Nol kolom baru** di `raw_measurements` — sumbu `peran_sensor`/`pembacaan_ke`
yang sudah ada cukup, dan blok tingkat-sesi masuk `spesifikasi_alat`.

### Yang DIBETULKAN dari master (tiga kerusakan rujukan)

| Yang rusak | Dampak terukur |
|---|---|
| Kolom `b` memakai massa keping PERTAMA (100,000144 g), bukan massa keping yang sedang dihitung | sampai **2,58 mg pada keping 1 g yang toleransinya 0,10 mg** (25,8x MPE); sertifikat master mencetak keping 0,1 g sebagai 0,09884965 g — meleset 1,16 mg, 9,4x ketidakpastian yang dicetak di baris yang sama |
| Koreksi apung dua keping 200 g HILANG (rumusnya menunjuk sel kosong) | +0,0169 mg, kecil — yang tidak boleh ditiru cara diamnya |
| Ketidakpastian tekanan di sertifikat memakai angka KELEMBABAN meternya (3 hPa, bukan 2) | 3,0017 → 2,0025 hPa |

### Yang DITIRU + diangkat jadi pertanyaan (23 butir)

Yang paling menentukan, dan dampaknya sudah dihitung:

- **§1 keterulangan neraca.** Sel berlabel `Rata-rata STDev` sebenarnya berisi
  **SIMPANGAN BAKU dari keenam simpangan baku harian** — terbukti untuk kelima
  neraca sampai epsilon mesin (beda relatif 1,5·10⁻¹⁶). Nilainya (0,046363 mg)
  lebih kecil daripada keterulangan hari **mana pun** (0,0497–0,1732 mg), dan
  dia komponen terbesar di budget. Kalau diganti gabungan kuadrat harian,
  **U95 seluruh sertifikat naik 1,88–1,95x**. Ditiru karena `FORM VALIDASI`
  mencatatnya sebagai perubahan metode yang SENGAJA (revisi 3, 29 Mei 2026,
  sudah divalidasi Manajer Teknis) — yang memutuskan lab.
- **§6 tabel densitas** memuat nilai yang mustahil (10650 kg/m³ = timbal untuk
  F1 pada 5 g; 14400 kg/m³) dan kolom E2/F1 tertukar antara 0,1 g dan 0,2 g.
  Disalin apa adanya + ditandai `disengketakan`, karena dampaknya justru KECIL:
  koreksi apung yang benar untuk seluruh keping cuma 0,0012–0,0303 mg, di bawah
  seperempat U95.
- **§20 dimensi `ci` apung** tidak konsisten (kg/m³ x m³/kg x GRAM dibaca
  miligram). Dibaca konsisten, U95 naik 0,35 %.

### Gerbang yang menahan, bukan yang memperingatkan

Sertifikat master menerbitkan **`#VALUE!` di lima dari dua puluh baris** dan
satu keping 10 g sebagai **5,500163 g** — meleset 45 %, karena `T1` tertulis
0,9998 alih-alih 9,9998 — dengan ketidakpastian yang tetap rapi 0,1226 mg.
Nol sel memprotes.

Enam gerbang dipasang, dan semuanya **menolak titiknya**, bukan memperingatkan:
peran ABBA kosong, nominal tidak ada di tabel keping, densitas kelas tidak
ditabelkan, keping kembar tanpa `no_identitas`, `|de| > 10 x MPE`, dan blok
sesi belum lengkap. Ambang `|de|` memisahkan salah ketik (22.500x MPE) dari
titik sehat terjauh (di bawah 2x MPE) dengan jarak sangat lebar.

### Temuan dari KERTASNYA, yang tidak ada di workbook

Kertas Rev.0 dibaca lebih dulu supaya bentuk lembarnya benar, dan empat hal
cuma kelihatan dari situ: dia minta **tiga** pembacaan per baris ABBA (`X1 X2
X3`, dua belas angka per keping) sementara workbook memakai satu (§23); dia
**tidak punya kolom tekanan udara** sama sekali padahal tanpa tekanan densitas
udara tidak bisa dihitung (§21); dia menyebut `TH-3` sementara workbook memakai
`Thermobarometer`; dan merk Analytical Balance tertulis `X5204` di kertas lawan
`XS204` di workbook — beda satu karakter (§22).

Satu lagi dari generatornya sendiri: meter `TH-7` **tidak rekonsiliasi dengan
dirinya sendiri** (offset tetap 0,04 °C dan 0,40 %RH, meleset di empat dari
lima baris). Generatornya menolak menulis, dan penolakan itu memang menggigit
waktu pertama dijalankan — tabelnya karena itu tidak disalin ke server (§19).

### Status akreditasi

Kelompok Massa di LK-285-IDN cuma memuat no. 12 "Timbangan (Elektronik,
mekanik)" — alat yang MENIMBANG. `dalamLingkupAkreditasi() === false`, dan itu
bukan tafsiran: nama formulirnya sendiri menyebut **(Non KAN)**. Tapi kop
kertasnya **tetap mencetak `LK-285-IDN`** — satu lembar, dua pernyataan yang
saling meniadakan (§15).

Tabel CMC yang menggoda di `DATABASE` (sembilan pita) **tidak dipungut**:
labelnya sendiri berbunyi "Jenis Timbangan", dan namanya menunjuk workbook lain
lewat tautan luar.

## §30 — Alat ke-30..32: **Dial Indicator, Jangka Sorong, Sieve Mesh** — 15 Sep 2026

Tiga workbook master (ber-password) dari pemilik proyek, beserta analisis & prompt
implementasi yang ditempel. Kelompok Panjang di lampiran LK-285-IDN sekarang **lengkap
berprofil**: Sieve (no. 33), Micrometer (34), Vernier Caliper (35), Dial Indicator (36).

### Bukti sebelum kode

Ketiga workbook didekripsi dan tiap sel di-dump nilai + rumusnya, lalu direimplementasi di
Python dari INPUT mentah:

| Alat | Sel diadu | Beda | Test PHP yang menjaga |
|---|---|---|---|
| Dial Indicator | 108 | 0 (1·10⁻⁹) | `DialIndicatorMasterTest` 9 test / 109 asersi |
| Jangka Sorong | 311 | 0 (5·10⁻⁶) | `JangkaSorongMasterTest` 10 test |
| Sieve Mesh | 189 | 0 (5·10⁻⁶) | `SieveMasterTest` 16 test / 168 asersi |

Jalur HP → server → hitung ulang dijaga `DialIndicatorSesiTest` (6) dan `JangkaSorongSieveSesiTest` (4).

### Klaim prompt yang ternyata SALAH atau kurang

- Dial Indicator "5 repeat, √5" — Evaluation-nya **sepuluh** bacaan, dibagi √5 (pertanyaan §1).
  Kertas FM-0526 malah memungut **enam** bacaan per nominal (UP×3 + DOWN×3), workbook lima (§6).
- Nomor **formulir** `SIDIK-FM-CAL-0526` itu kertas **Dial Indicator**; Sieve `0536`, Jangka Sorong
  `0527`. (Nomor IK `IK-CAL-0526` memang Sieve — dua deret nomor yang berbeda.)
- Sieve "6 pengulangan H89:M91" — rentangnya H89:N91 dan isinya **rumus salinan opening 1..6**,
  bukan pengukuran ulang. Koreksi standar master **selalu 0** (VLOOKUP menunjuk kolom kosong).
- Sieve "CMC 45 µm–2 mm / 2–150 mm" benar untuk master, **berbeda** dari lampiran (45–4000 µm / 4–100 mm).
- Jangka Sorong "Kerataan boolean eksklusif" — dua checkbox terpisah; satuan µm tidak ada. Master
  **tanpa lantai CMC** padahal Vernier Caliper ada di lampiran; repeatability Depth selalu 0.

### Keputusan yang diambil hari ini

- **Koma desimal:** `App\Support\AngkaDesimal` — `"19,06"` → 19.06 di pembacaan, nominal, titik ukur,
  suhu, kelembapan untuk SEMUA lembar (sebelumnya 422). Bentuk ambigu `1.234,5` tetap ditolak. HP sudah
  membakukan sendiri (`parseAngka`); ini lapis kedua.
- **k:** Dial & Jangka Sorong dari t-Student v_eff (`GumCalculator::agregasiBudget`); Sieve dipatok 2
  (ditiru dari master, pertanyaan lab).
- **Lantai CMC dipasang di ketiga alat.** Dial Indicator & Sieve di luar pita lampiran → sesi diblokir.
- **Jangka Sorong > 300 mm** (sesi contoh master 600 mm): terbit **tanpa lantai CMC dan tanpa klaim
  akreditasi** — hook baru `CalibrationProfile::dalamLingkupAkreditasiSesi()`, dibekukan ke snapshot.
  Preseden Height Gauge, tapi per SESI karena lampiran membatasi rentang, bukan jenis alat.
  **Diputuskan** 15 Sep 2026 — pemilik proyek menyerahkan keputusannya ("pake keputusan mu").
- **Dial Indicator UP/DOWN digabung** jadi satu rata-rata & satu koreksi, mengikuti `AVERAGE` master dan
  format sertifikat satu kolom. Posisi kotak tetap tersimpan (`sensor_ke`) kalau histeresis kelak diminta.
- **Dua test yang selama ini `markTestSkipped` di CI kini memeriksa sungguhan:** kolom sumber input
  dibaca dari `sqlite_master` (enum SQLite = `CHECK … IN`), dan dropdown thermohygro Gas Detector wajib
  persis unit ber-kalibrasi tekanan. CI tinggal nol test dilewati.
- **Nominal di luar daftar terkalibrasi** (balok ukur, caliper checker, Tabel_MPE) → titik diblokir
  dengan alasan yang menyebut angkanya. Master menghilangkannya diam-diam lewat `IFERROR`.
- **Dial Indicator Evaluation identik terbit + peringatan** (beda dari Micrometer/Height Gauge, di mana
  itu terbukti data rusak).
- **Sieve:** minimum opening ditegakkan dengan kolom tipe yang BENAR (Calibration = kolom 7), nominal
  tidak dijepret ke terdekat, standar kedaluwarsa diblokir, verdict ±Y memakai guarded acceptance
  (keputusan 14 Jul).
- `kalibrasi:uji-profil` sekarang mendahulukan alat yang punya sesi terhitung — alat demo "Jangka Sorong
  Mitutoyo" (id kecil, nol sesi) sempat menutupi sesi contoh master.

### Nol kolom baru

`raw_measurements` memakai `peran_sensor`/`sensor_ke` yang sudah ada: `di_balok`/`di_pembacaan`,
`js_<grup>_nominal`/`js_<grup>_pembacaan` (titik_ke 1../101../201..), `sieve_warp|weft|kawat`
(`sensor_ke` = nomor opening). Blok tingkat-sesi di `spesifikasi_alat.dial_indicator|jangka_sorong|sieve`.

### Pertanyaan lab

`docs/pertanyaan-lab-dial-indicator.md` (13), `docs/pertanyaan-lab-jangka-sorong.md` (13),
`docs/pertanyaan-lab-sieve.md` (16).

### Belum

- ~~Sertifikat Jangka Sorong & Sieve~~ **BERES 15 Sep 2026.** Hook baru `remarkTitikKe()` (remark dari
  `titik_ke`, bukan nominal) memisahkan tiga tabel Jangka Sorong dengan judul persis master dan U95/`k`
  masing-masing; Sieve berlabel `Wrap (x')`/`Weft (y')`/`Wire Diameter (Ø)`, kolom UUT `Standard Indication`,
  dan `tandaKoreksiSertifikat() = -1` supaya `Correction` = terukur − nominal seperti master. Nilai
  `koreksi` tersimpan tidak berubah. Dijaga `DimensiSertifikatTest`; Sieve masuk mode padat (tiga kelompok).
- ~~Sisi mobile~~ **BERES 15 Sep 2026** (mobile `ccdb2bc`) — bentuk lembar digenerate dari server, test payload.
- Suite MySQL (`phpunit.mysql.xml`) belum dijalankan untuk perubahan ini.

## §31 — Lembar kerja disejajarkan ke kertas resmi, semua alat — 15 Sep 2026

Permintaan: *"bikin lembar kerja yang bener dari atas sampai bawah strukturnya … cek semua alat … gk
bingungin"*. Sumbernya 41 kertas di `Project-PT-Sidik/worksheet_alat_calibration/`, dibaca sebagai
GAMBAR (bukan dari ringkasan), diadu ke `bentukLembarKerja()` tiap profil. HP merender `bagian` persis
urutan server, jadi seluruh perbaikan ada di profil PHP.

### Yang diubah

| Alat | Selisih kertas | Perbaikan |
|---|---|---|
| Flowmeter gravimetri | Kotak "Volume Pipa dari Std. ke UUT (V) Liter" (FM-0538.A/.B) tidak punya field — `FlowmeterMentah` membacanya tapi nilainya tak pernah bisa sampai | Field `spesifikasi_alat.flowmeter.volume_pipa_l` (tampil hanya varian gravimetri) + aturan request. Belum masuk budget (pertanyaan lab §5 flowmeter gravimetri) |
| Turbidimeter, Conductivity | Kertas FM-0530/0510: "tulis resolusi UUT di masing-masing titik" — tidak ada field | `spesifikasi_alat.resolusi_titik_N` per titik. **Dicatat, angka tidak digeser** (pola Viscometer): beda dari resolusi yang dipakai budget → peringatan sesi `resolusi_titik_beda_dari_master`. Titik tengah Conductivity lolos di bentuk µS/cm maupun mS/cm |
| Dial Indicator | Kertas: Data Kalibrasi → Evaluasi | Evaluasi dipindah ke sesudah Data Kalibrasi |
| Jangka Sorong | Kertas: Pengukuran Luar → Evaluasi → Dalam → Kedalaman | Diurut begitu; Kesejajaran (tanpa kotak di kertas) ke akhir |
| TITS | Environment Condition + Thermohygro tercetak DI panel identitas FM-0505 | Dipindah dari bagian `hasil` ke `identitas_alat` |
| Thermocouple, Termometer Gelas, Thermohygro | Tanggal di kolom kanan, bukan baris teratas | Tanggal menutup blok identitas (sama dengan TITS/TIDS/Autoclave) |
| Refractometer | Judul disalin dari template pH | "General Information", "Standard Used", "Location of Calibration", "Methode", "Data Result", "Corrected by" — `kode` bagian tidak berubah |
| Timbangan | Nomor label 1..9 tidak sejajar nomor kertas FM-0508 | 1 Name · 2 Capacity · 3 Resolution · 4 e & kelas · 5 Type · 6 Serial · 7 Merk; Rentang Ukur tanpa nomor |
| 9 profil | Judul "Identitas Alat dan Data Customer" diikuti bagian "Data Customer"; dua kotak berlabel "Nama Alat" | Judul identitas → "Identitas Alat"; dropdown alat → "Pilih Alat" |
| HP | Petunjuk kotak `daftar_angka` dipatok `20+20+10` (gram) juga di Dial Indicator (mm) | "Pisahkan tiap keping dengan +" |

### Yang SENGAJA tidak diubah

- **Standar dipilih sebelum mengukur.** Di kertas kotak Standard selalu di bawah tabel; di aplikasi tetap di
  atas karena standar yang menentukan koreksi tiap pembacaan (`SemuaProfilLembarKerjaTest`).
- **Timer/Stopwatch kolom ke-4.** Kertas FM-0512 mencetak `0.01 S`, workbook master (sumber rumus) `0.001 S`
  dengan isi 123/211/45 — jelas milidetik. Kode ikut master; diangkat sebagai pertanyaan.
- **Nomor revisi.** Audit mengira FM-0515 Rev.5 & FM-0525 Rev.3 — kaki halaman kertasnya menulis `Revise : 4`
  dan `Revise : 2`, sama dengan kode. pH `kode_dokumen` ada di `LembarKerjaTemplate`.
- **Anak Timbangan "Technician ID".** Teknisi tercatat otomatis dari akun yang login; kotak kedua hanya
  menggandakan isian.

### Pertanyaan lab baru

1. Timer FM-0512: kolom ke-4 kertas `0.01 S`, master `0.001 S`. Stopwatch lab menampilkan berapa digit? Kalau
   centidetik, teknisi yang menyalin `12` dari layar akan tercatat 12 ms, bukan 120 ms.
2. Turbidimeter FM-0530 Rev.2 mencetak LIMA larutan (0.04 / 15 / 100 / 750 / 2000 NTU); master dan lampiran
   memakai TIGA (1 / 100 / 1000 NTU). Kertas mana yang berlaku?
3. Resolusi UUT per titik (Turbidimeter/Conductivity): cukup dicatat, atau menggantikan resolusi master di
   budget?
4. Centrifuge/Tachometer FM-0515 mencetak tabel **Before** dan **After adjustment** (5 repeat × 3 set point),
   sedangkan master hanya punya satu blok pembacaan per rentang (6 rentang × 3 set point × 5 repeat) tanpa
   adjustment. Lembar aplikasi ikut master. Apakah pembacaan sebelum adjustment perlu disimpan?

### Pengecekan visual susulan (15 Sep 2026)

- **Sieve FM-0536:** kertasnya 15 baris × dua blok berdampingan, masing-masing bernomor 1..15; master
  menomori opening berurutan. Nomor tetap berurutan 1..30 (yang disimpan & dihitung), tapi label baris
  sekarang `1 (kiri 1)` … `16 (kanan 1)` … `30 (kanan 15)`. Dropdown alat berlabel "Pilih Alat". Bagian 2
  "Diameter dan Ketinggian Rangka" (3 baris) sudah cocok.
- **Centrifuge/Tachometer FM-0515:** tidak diubah — lihat pertanyaan 4.

## §32 — Jawaban lab dikerjakan jadi kode — 16 Sep 2026

Sumbernya `jawaban.md` (16 Sep 2026): jawaban teknis atas ±270 butir pertanyaan lab. Yang dikerjakan
di sini butir yang **menaikkan U atau membetulkan rujukan yang rusak** — arah yang tidak pernah
membuat sertifikat mengaku lebih teliti dari yang bisa dibuktikan.

### Sudah mendarat

| Butir | Perubahan | Arah |
|---|---|---|
| §3.1 Timer | Kotak keempat boleh `sentidetik` (kertas FM-0512 `0.01 S`) selain `milidetik`; satuannya dari NAMA kotak, dipilih lembar dari resolusi alat sesi | — (mencegah salah 10×) |
| §3.3 Turbidimeter & Conductivity | Resolusi per titik masuk budget, diambil yang TERBESAR antara tulisan teknisi dan master | U naik / tetap |
| §3.4 Centrifuge & Tachometer | Tabel as-found (`sebelum_adjustment`) sesuai ISO/IEC 17025 §7.8.4.1; dicatat, tidak dihitung | — |
| §14.1 Sieve | Pengulangan `s/√n`, bukan `s/n` (GUM 4.2.3) | U naik ≈2× |
| §14.2 Sieve | `k` dari t-Student pada v_eff, bukan dipatok 2 | U naik |
| §14.9 Sieve | Tiga sel Tabel_MPE dibetulkan ke ASTM E11 saat dibaca (Ø kawat 80 µm 0,56 → 0,056) | Deviasi kawat benar |
| §11.5 Height Gauge | Paralelisme = `Max − Min` (ISO 1101), bukan `STDEV(Max;Min)` | Alat yang dulu lolos karena ÷√2 sekarang gagal |
| §17.3 Termometer Gelas | Keterulangan standar ÷√n, sama dengan baris UUT di atasnya | U naik |
| §17.5 Thermocouple | Komponen keterulangan yang master hitung tapi buang, sekarang masuk budget | U naik |
| §16 TIDS D2 | U95 sensor Recorder dari tabel termokopel, bukan literal 0,14 | U naik |
| §16 TIDS D3 | Drift Recorder dari `Tabel_Drift_Recorder`, bukan sel tabel KOREKSI (−0,2 — negatif) | U naik |
| §2.9 TIDS D4 | Dua belas komponen dijumlah, bukan sembilan (`SUM` yang berhenti di baris 32) | U naik |
| §8 T4 Timbangan | `ci` drift Mref dihitung (kapasitas ÷ nominal Mref); sesi master tetap 10 | Benar per sesi |

Tiap penyimpangan dari master tetap melahirkan catatan audit yang menyebut angka versi master, dan
test masternya sekarang menegakkan ARAH (kita wajib lebih besar), bukan kesamaan.

### SENGAJA belum dikerjakan — semuanya MENGECILKAN U

Aturan emas proyek: perbaikan yang mengecilkan U menunggu tanda tangan Manajer Teknis (jawaban.md
§21 "Rapat 3"). Yang masuk daftar ini: A-1 √(√3) TITS/Thermohygro, B-1 drift ganda TITS, Timbangan
T2 (`U/k`, kg 0,0425 → 0,0248) & T5, drift `/12 → /365` (Height Gauge, Dial, Jangka Sorong), dan
Dial §1 (√6).

**Micrometer §11 juga ditahan**, dan alasannya beda: satuan `ci` termalnya memang salah (mm di
budget µm), tapi membetulkannya sendirian menaikkan U95 ke ~0,978 µm — DI ATAS pita CMC 0,87 µm —
sementara `u` kedua komponennya juga belum benar (master memakai besaran itu sendiri sebagai
ketidakpastiannya). `docs/analisis-pertanyaan-lab-micrometer.md` §11 menyebut dua angka yang cuma
dimiliki lab: ketidakpastian pengukuran suhu Lab Dimensi, dan δα balok ukur vs rangka mikrometer.
Membetulkan satu sisi saja menukar kesalahan kecil dengan kesalahan yang lebih besar.

### Yang tetap milik lab

Butir 🔴 di `jawaban.md` §2 — sertifikat yang sudah di tangan pelanggan (Anak Timbangan §1 & §12,
Flowmeter CMC, Height Gauge §6, Micrometer 095-CAL-324, Suhu C-12/C-13, nomor metode Thermocouple,
satuan Thermohygro). Itu prosedur Pekerjaan Tidak Sesuai ISO/IEC 17025 §7.10 + sertifikat pengganti
§7.8.8, bukan pekerjaan kode.

## §33 — Paket keputusan Manajer Teknis, Bagian 1 dikerjakan — 16 Sep 2026

Sumbernya `jawaban.md` + paket keputusan MT yang dikirim pemilik proyek. Formulir parafnya masih
kosong; yang dipakai sebagai dasar **instruksi pemilik proyek** ("terapkan sekarang"), dan tiap
perubahan mencatat itu di jejak auditnya sendiri: *"disetujui pemilik proyek 16 Sep 2026, paraf
Manajer Teknis menyusul"*. Paraf MT tetap harus turun — dia catatan validasi metode
(ISO/IEC 17025 §7.2.2), bukan formalitas.

Ketujuh butir ini MENGECILKAN U, jadi sebelumnya ditahan aturan emas proyek. Yang berubah bukan
aturannya melainkan dasarnya: aturan itu berbunyi "U tidak boleh turun **tanpa dasar tertulis dan
persetujuan**", bukan "U tidak boleh turun".

### Yang mendarat

| # | Butir | Sifat kesalahan | Perubahan angka |
|---|---|---|---|
| 1 | A-1 pembagi √(√3) | `U = N/SQRT(Q)` padahal `Q` sudah berisi pembagi — 3^¼ bukan pembagi distribusi mana pun (GUM 4.3.7) | TITS AC Pick Up 0,15197 → 0,11547; Uc measure 0,3553 → 0,3351; Enclosure Recorder Uc 0,59543 → 0,59535; Thermohygro tiga grup bergeser |
| 2 | B-1 drift ganda TITS Source | Baris 22 menambah drift Constant Type N lewat alamat MUTLAK, di luar baris drift kalibrator yang benar (GUM 5.1) | Uc sesi contoh 0,5761 → 0,3600; U95 dilaporkan TETAP 1,2 (lantai CMC menang) |
| 3 | T2 Timbangan `U/k` | `U of Correction` itu ketidakpastian DIPERLUAS, masuk budget Weighing sebagai baku (GUM 4.3.3, EURAMET cg-18 §7). Master: kg mentah, gram ÷k, substitusi ÷√3 | Weighing kg titik 1 uc 0,02130 → 0,01293 |
| 5 | Drift `/12` → `/365` | Komponen mm/tahun (atau µm/tahun) dikali umur berSATUAN HARI | Height Gauge U 0,015668 → 0,015499; Dial & Jangka Sorong komponen drift ~30× lebih kecil, U95 umumnya tertutup lantai CMC. Depth Jangka Sorong tidak tersentuh — masternya memang tanpa faktor umur |
| 6 | Dial §1 √5 → √6 | `s/√n` dengan n = bacaan yang DIRATA-RATA per titik; kertas FM-0526 Rev.3 memungut 6 (UP×3 + DOWN×3), `vi` = 10 − 1 = 9 | U95 sesi contoh 0,008811 → 0,008642 |
| 7 | Pita CMC Termometer Gelas | Pita bertumpuk di batasnya dimenangkan pita BAWAH — ikut lampiran LK-285-IDN no. 4 dan dua alat saudaranya (`orderBy('range_max')`) | Nol hari ini; berlaku di titik batas 100 °C |

**Syarat butir 6 dipenuhi di kode, bukan di kertas.** UP & DOWN cuma boleh digabung sebagai
pengulangan kalau histeresisnya dinilai sendiri, jadi `DialIndicatorCalculator` sekarang menerbitkan
komponen ke-11 `histeresis`: setengah-lebar |rata UP − rata DOWN| terbesar sesi, distribusi persegi.
Nol berarti "tidak ada histeresis terukur", bukan "tidak diperiksa".

### Butir 4 (T5 silang-kabel Timbangan) — DICOBA lalu DIKEMBALIKAN

Ini satu-satunya butir yang tidak bisa diterapkan seperti tertulis, dan alasannya terukur: waktu
`K6`/`K7` dibaca dari kolomnya sendiri, kolom STDEV **Middle** workbook substitusi ternyata seragam
— simpangan bakunya 2,7·10⁻¹³, jadi komponen `Repeatability MID-range` praktis LENYAP dari budget
(0,0707 → ~0).

Itu menukar angka yang salah dengan komponen yang hilang, dan komponen hilang adalah kelas kegagalan
paling mahal di repo ini: nol error, U-nya cuma mengecil. Rujukan master tetap ditiru sampai lab
menjawab satu pertanyaan baru: **kolom Middle sesi substitusi itu memang tidak diukur, atau
salinannya rusak?** Kalau tidak diukur, yang benar bukan membaca kolomnya melainkan memblokir
titiknya. Alasannya ditulis di `TimbanganCalculator` supaya tidak "dibetulkan" balik tanpa membaca.

### Test master: dari "sama dengan master" ke "arahnya benar"

Belasan test master beralih dari mengadu nilai ke mengadu ARAH berikut batas bawahnya (mis. "uc
wajib < master TAPI > 0,9 × master"). Batas bawah itu bukan hiasan: tanpa dia, komponen yang HILANG
lolos sebagai "turun tipis" — persis yang menangkap butir 4 di atas.

### Berlaku maju

Sertifikat lama tidak diterbitkan ulang: versi lamanya mencetak U yang lebih BESAR — konservatif,
tidak merugikan pelanggan, dan ILAC P14 tidak melarang U di atas CMC. Yang perlu dicatat lab: nomor
revisi master & FORM VALIDASI, plus paraf MT di formulir paket keputusan.

## §34 — Paket keputusan Bagian 3: tekanan Autoclave, JALAN C — 17 Sep 2026

Pemilik proyek memilih **jalan C** dari tiga pilihan paket keputusan. Isinya: angka tetap dicetak,
tapi ketidakpastian pinjamannya dihitung dan klaim akreditasinya dicabut untuk baris itu saja.

**Masalahnya.** Siklus sterilisasi 121 °C berjalan di ~1,12 bar, sementara tabel sertifikat Pressure
Disk Logger mulai 1,5 bar. Koreksi & U95 standar di titik itu DIPINJAM dari baris 1,5 bar — 25 % dari
titik sebenarnya — dan sampai 16 Sep 2026 itu terjadi tanpa satu pun tanda. Nilai standar di titik
yang tidak pernah dikalibrasi tidak tertelusur (ISO/IEC 17025 §6.5).

**Yang dikerjakan:**

1. **Komponen ketidakpastian ekstrapolasi** masuk budget tekanan. Batasnya selisih koreksi antara dua
   baris tabel terdekat ke ujung yang terlampaui — ukuran seberapa cepat koreksi standar bergerak di
   sana, yaitu persis yang tidak diketahui. Distribusi persegi, `vi` besar (GUM G.4.2). Sesi contoh:
   Uc 0,0044284 → 0,0044419 bar.
2. **Baris tekanannya dicetak tanpa klaim akreditasi**, dengan sebabnya tertulis di sertifikat:
   titiknya di bawah titik kalibrasi terendah standar. **Baris suhu tidak terpengaruh** — standarnya
   memang terkalibrasi di rentang yang dipakai.
3. Penanda `ekstrapolasi_tekanan` yang sudah ada sejak audit tetap melahirkan catatan tingkat INFO
   di validator, jadi jejaknya ada di sesi maupun di dokumen.

**Yang membuat ini sementara.** Komponen dan catatannya HILANG SENDIRI begitu tabel kalibrator
diperluas sampai titik yang benar-benar dipakai — tidak ada kode yang perlu diubah, cukup tabelnya.
Itu jalan A, dan tetap yang disarankan di kalibrasi ulang logger berikutnya.

## §35 — Alur verifikasi lembar kerja & peran Super Admin — 17 Sep 2026

Permintaan pemilik proyek, disampaikan 17 Sep 2026. Intinya satu kalimat: **rantai teknisi →
pemeriksa → sertifikat harus kelihatan utuh, salahnya ditandai bukan dihapus, dan super admin
memegang hak penuh atas seluruh rantai itu.**

### Yang ternyata SUDAH ADA — dibaca sebelum satu baris ditulis

Ini ditulis paling atas karena menentukan ukuran pekerjaannya. Sebagian besar kerangkanya sudah
berdiri sejak lama, dan mengarang ulang berarti membangun yang kedua di sebelah yang pertama:

| Yang diminta | Sudah ada? | Di mana |
|---|---|---|
| Alur teknisi → pemeriksa → sertifikat | **ADA** | `draft` → `menunggu_approval` → `disetujui`/`perlu_revisi`, `CalibrationSession` |
| Pemeriksa membuka lembar kerja teknisi | **ADA** | Panel Filament, `CalibrationSessionsTable::detail()` |
| Tolak → balik ke teknisi + catatan | **ADA** | Aksi `reject`, menulis `catatan_revisi`, `reviewed_by`, `reviewed_at` |
| Teknisi mengerjakan ulang sesi yang ditolak | **ADA** | `CalibrationController` §"revisi" |
| Siapa yang mengirim & kapan | **ADA** | kolom teknisi + `submitted_at` di sesi |
| Notifikasi HP | **ADA** | `FcmPengirimPush`, `PengirimPush`, plus 7 kelas `Notification` (`SesiPerluRevisi`, `SesiDisetujui`, `SesiMenungguApproval`, `SertifikatTerbit`, …) |
| Aplikasi pelanggan | **ADA** (M0–M1 mendarat) | Modul CertiCal, `routes/api_pelanggan.php` |

**Jadi yang benar-benar baru cuma enam hal di bawah.** Sisanya menyambung, bukan membangun.

### Keputusan yang SUDAH diambil — jangan ditanya ulang

Empat keputusan pemilik proyek, 17 Sep 2026:

1. **"Master Data" itu label tampilan, bukan nilai `users.role`.** Database tetap `admin`. Yang
   berubah tulisan di panel dan aplikasi. Alasannya bukan malas: mengganti nilai ENUM menyentuh
   tiap `role:admin` di `routes/api.php`, tiap test, ability token, plus migrasi ENUM berikut
   datanya — untuk hasil yang identik di mata pengguna.
2. **Super admin melihat LINTAS laboratorium.** Bukan cuma semua peran dalam satu lab.
3. **Super admin boleh mengedit lembar kerja kapan saja, termasuk sesudah sertifikat terbit.**
4. **Notifikasi untuk SEMUA kejadian**: lembar masuk ke pemeriksa, lembar ditolak balik ke
   teknisi, sertifikat terbit ke pelanggan, sertifikat diunduh kembali ke lab.

### Yang bertabrakan dengan aturan yang sudah berlaku — dicatat, bukan didebat

Dua dari empat keputusan itu diambil SESUDAH risikonya disebutkan. Ditulis di sini supaya yang
membaca setahun lagi tahu ini pilihan sadar, bukan kelalaian:

**(a) Super admin lintas laboratorium menembus `organization_id`.** Seluruh data lab disaring
`organization_id`, dan penyaringan itu yang menjaga kerahasiaan antar pelanggan (ISO/IEC 17025
§4.2). Peran yang menembusnya berarti satu akun bisa membaca pekerjaan lab lain. Konsekuensinya
mengikat, bukan pilihan: **tiap akses lintas-organisasi WAJIB tercatat** — siapa, kapan, baris
mana, dari IP mana. Tanpa itu lab tidak bisa menjawab pertanyaan asesor "siapa yang pernah
melihat data pelanggan saya".

**(b) Edit sesudah sertifikat terbit menembus kebekuan angka.** `uncertainty_calculations`
DISIMPAN dan tidak pernah dihitung ulang saat dibaca — sertifikat 5 tahun lalu wajib tetap sama
angkanya. Kalau lembar kerjanya bisa berubah sesudah terbit, sertifikat yang SUDAH DIPEGANG
pelanggan bisa berbeda dari yang di server, dan itu persis yang dicari asesor akreditasi.
Konsekuensinya juga mengikat: **tiap edit sesudah terbit menyimpan snapshot sertifikat lama dan
melahirkan REVISI bernomor**, bukan menimpa diam-diam. Hak super admin tidak dikurangi — dia tetap
bisa mengubah apa pun, kapan pun; yang ditambahkan cuma jejaknya.

### Enam yang benar-benar baru

**1. Penandaan per titik, bukan satu catatan untuk seluruh sesi.**
Hari ini `catatan_revisi` satu kolom teks untuk satu sesi — teknisi dapat satu paragraf dan harus
menebak baris mana. Yang diminta: tanda menempel pada BAGIAN yang salah, isinya tidak dihapus.
Tabel baru `tanda_revisi` (bukan kolom baru di `raw_measurements` — sumbu yang ada tidak cocok
untuk data yang lahir dari orang lain di waktu lain): sesi, sasaran (baris mentah / blok
tingkat-sesi), catatan, ditandai_oleh, ditandai_pada, selesai_pada. Isi lembar tidak pernah
disentuh penandaan.

**2. Pemeriksa bisa memperbaiki sendiri, bukan cuma menolak.**
Hari ini pemeriksa cuma punya setujui/tolak. Ditambah: edit nilai, DENGAN jejak siapa yang
mengubah dari berapa jadi berapa. Untuk lab terakreditasi, "siapa yang memasukkan angka ini"
tidak boleh kabur.

**3. Peran `super_admin` dihidupkan.** Sudah ada di ENUM `users.role` sejak migrasi modul
pelanggan, perilakunya belum dibangun. Isinya: semua yang teknisi bisa + semua yang Master Data
bisa + lintas organisasi + edit sesudah terbit + kirim ke pelanggan. — **Dua yang pertama
DIKERJAKAN 15 Okt 2026 (K-49-14, §51)** untuk suntingan sebelum persetujuan; sesudah terbit
lewat rute revisi (§38). Lintas organisasi di API belum.

**4. Pencatatan akses lintas-organisasi.** Konsekuensi (a) di atas. — **SEBAGIAN
SELESAI 23 Sep 2026:** lintas organisasi dibuka di **panel** lewat satu pintu
(`ScopesToOrganization`), dan tiap layar yang dibuka super admin dengan lingkup
lintas lab dicatat `App\Support\JejakLintasOrganisasi` ke `audit_logs`
(`action = dibaca`, satu baris per layar per request; diam total selama
`organizations` cuma satu baris — produksi masih satu). Dijaga
`SuperAdminLintasOrganisasiTest`. **Sisi API sengaja belum**: ~60 penyaring
`organization_id` tulis tangan di 15 controller, dan melebarkannya demi lab kedua
yang belum ada menukar risiko kebocoran dengan manfaat nol. Urutan yang benar
kalau lab kedua mendarat: pindahkan penyaring API ke satu tempat dulu, baru
lebarkan.

**5. Revisi sertifikat bernomor.** Konsekuensi (b) di atas.

**6. Notifikasi "sertifikat diunduh".** Enam kejadian lain sudah punya kelas `Notification`-nya;
yang ini belum ada karena peristiwanya sendiri belum dicatat.

### Sertifikat sampai ke HP pelanggan

Jalurnya sudah setengah berdiri dan tidak perlu dibangun dari nol: modul CertiCal (M0–M1) sudah
mendarat — pendaftaran, verifikasi, konteks perusahaan, keanggotaan. Grup rute
`auth:sanctum` + `aplikasi:pelanggan` + `pelanggan.aktif` + `perusahaan` sudah berdiri dan
menunggu diisi. Yang kurang endpoint `/sertifikat` di grup itu, dan itu memang sudah terjadwal
sebagai pekerjaan berikutnya modul pelanggan.

Yang mengikat di sini: sertifikat yang dilihat pelanggan HARUS berkas yang sama dengan yang
diserahkan bersama alatnya — satu sumber, `CertificateSnapshotBuilder`, bukan dokumen kedua yang
dibangun ulang untuk aplikasi. Dokumen yang berbeda isinya antara cetak dan layar itu temuan
asesor, bukan ketidaknyamanan.

### Berkas yang akan disentuh — ditulis SEBELUM diketik

Mengikat, sesuai §12 permintaan 7.

**Baru:** migrasi `tanda_revisi` + `akses_lintas_organisasi` + kolom revisi di `certificates`;
`app/Models/TandaRevisi.php`; `app/Services/Verifikasi/PenandaRevisi.php`;
`app/Services/Verifikasi/SuntinganPemeriksa.php`; `app/Policies/SesiPolicy.php`;
`app/Http/Middleware/LintasOrganisasi.php`; `app/Notifications/SertifikatDiunduh.php`;
`app/Filament/Resources/CalibrationSessions/…` (aksi tandai & sunting).

**Diubah:** `app/Models/User.php` (super_admin masuk `roles()` internal — hari ini SENGAJA tidak,
dan itu harus jadi perubahan sadar, bukan efek samping); `routes/api.php`;
`app/Services/MatriksIzin.php`; `app/Filament/**` (label "Master Data");
`app/Http/Controllers/Api/AuthController.php` (guard `super_admin` — lihat catatan di bawah).

### Yang HARUS dikerjakan lebih dulu, di luar urutan — **SELESAI 23 Sep 2026**

Prasyaratnya dulu begini: `AuthController` menolak `super_admin` di pintu login internal, lalu
menyuruhnya "pakai panel admin di peramban" sementara `canAccessPanel()` cuma menerima
`ROLE_ADMIN` — petunjuk ke pintu yang ikut terkunci, jadi akun `super_admin` pertama tidak bisa
masuk ke mana pun.

Dibuka 23 Sep 2026, **baca saja**: login aplikasi, panel `/admin`, channel organisasi, dan semua
rute `GET`/`HEAD` lewat `EnsureUserHasRole::lolosBacaSuperAdmin()`. Menulis tetap 403 di API dan
tersembunyi di panel (`App\Filament\Concerns\HakTulisPanel`) karena K4 belum dijawab manajer
teknis — tombol `approve` di panel menerbitkan sertifikat berlogo akreditasi, dan itu wewenang
yang belum diputuskan. `User::roles()` sengaja tetap tidak memuat `super_admin` supaya admin biasa
tidak bisa mencetaknya; daftar "boleh masuk" pindah ke `User::rolesInternal()`. Dijaga
`SuperAdminAksesTest` (13 kasus).

**Sisa yang belum:** baca lintas organisasi (59 tempat penyaring `organization_id`) berikut
pencatatan aksesnya — slice terpisah, supaya perubahan isolasi data ditinjau sendiri.

## §36 — Alat ke-34..39: **Volumetric Glassware** (Fixed & Graduated) — 22 Sep 2026

Dua workbook master ber-password (`Volumetric_Glassware_2026`, Fixed & Graduated) dari
pemilik proyek, beserta analisis & prompt implementasi. Kelompok Volume di lampiran
LK-285-IDN sekarang berprofil untuk enam alat: Buret (13), Gelas Ukur (17), Labu Ukur (18),
Pipet Ukur (19), Pipet Volume (20), Picnometer (21). `Buret Digital` (14) tetap generik.

**Keputusan pemilik proyek (21 Sep):** dua mesin, enam pintu — dua kelas keluarga
(`FixedVolumetricGlasswareProfile`, `GraduatedVolumetricGlasswareProfile`) dan enam profil
konkret yang cuma menyumbang nama lampiran. Nol hantu `IFERROR` di keterulangan Graduated
dihitung benar, angka master disimpan sebagai pembanding di jejak sesi.

### Bukti

| Yang diadu | Hasil | Test |
|---|---|---|
| ρ udara, ρ air (Tanaka), V20 per ulangan & rata-rata, kedua keluarga | selisih nol | `VolumetricGlasswareMasterTest` |
| 8 koefisien sensitivitas Fixed & Graduated, `uc`, Veff, k, U Graduated | cocok master sampai U | `VolumetricGlasswareBudgetTest` |
| Masukan MENTAH `INPUT_DATA` → V20, deviasi, masukan budget, pembanding K3/K4 | cocok master | `VolumetricGlasswareSesiTest` (Unit, 6) |
| Payload HP → simpan → angka CETAK `SERTIFIKAT` (V20, Correction, U95 0,003 & 0,34) + validator + `kalibrasi:hitung-ulang` | cocok | `VolumetricGlasswareSesiTest` (Feature, 5) |
| Koreksi suhu kalibrator Yokogawa + sensor PRT (dari sheet LOKAL `FC_Prt_Pt100`, bukan tautan luar `[4]`) | 27,0 → 27,32502900705911 | `TabelStandarVolumetricTest` |

### Temuan yang mengubah rancangan

- **Lantai CMC dari KAPASITAS alat**, bukan nominal titik (`PERHITUNGAN_U95%!C27 = INPUT DATA!E15`),
  dan U95 dicetak SATU angka di bawah tabel. Blok sesi dapat kunci `kapasitas_ml`.
- **Correction tercetak = V20 − Nominal**; validator menegakkan `koreksi = −error`, jadi profilnya
  memakai `tandaKoreksiSertifikat() = −1` (pertanyaan lab no. 11).
- Generator tabel neraca versi pertama membaca kolom lewat INDEKS dan menulis stdev Graduated
  sebagai resolusi (Graduated tidak punya kolom Res). Dibetulkan: kolom dicari lewat judulnya.
- Registry mencocokkan nama lewat substring, jadi "Buret" menangkap "Buret Digital". Kait baru
  `CalibrationProfile::namaBukanMilik()` (bawaan kosong) menahannya.
- Graduated: satu budget untuk semua titik, jadi satu titik yang ditolak **menahan seluruh sesi**
  — di kalkulator DAN di jalur simpan. Kurang dari dua titik ditahan (pertanyaan lab no. 12).

Nol kolom baru. Pertanyaan lab: `docs/pertanyaan-lab-volumetric.md` (13). Serah-terima HP:
`docs/perintah-frontend-volumetric.md`. Sisa & riset: `docs/volumetric-sisa-pekerjaan.md`.

---

## §37 — Alat ke-40 & ke-41: **Mesin UTM** dan **Load Cell** (Gaya) — 24 Sep 2026

Kelompok besaran **Gaya** mendarat, dua dari tiga alatnya. Masternya
`Project-PT-Sidik/alat-alat-Pt-Sidik/Alat_Gaya/` (tiga workbook + panduan
gabungan); Proving Ring menyusul sebagai tahap tersendiri, alasannya di bawah.

### Kenapa gaya tidak bisa menumpang pola alat sebelumnya

**Satu titik = dua belas pembacaan.** Empat posisi (0°, 90°, 180°, 270°) × tiga
replikat. Bukan pengulangan biasa: kalau load cell standar tidak tepat di sumbu
piringan mesin uji, gaya tidak jatuh lurus dan ada momen lentur yang ikut
terbaca. Kesalahan itu **cuma kelihatan** kalau alat dihadapkan ke arah berbeda
— diuji satu posisi saja, dia tersembunyi. Karena itu pula ada komponen
`misalignment` di budget yang tidak ada di satu pun alat lain di repo ini.

**Dua blok tingkat-SESI yang bukan titik ukur:** preload (zero & kapasitas
maks, 3 replikat) dan empat pengukuran misalignment. Keduanya masuk budget, jadi
bukan catatan tambahan. Ditaruh di `spesifikasi_alat`, **nol kolom baru** —
sesuai §Alur Kerja poin 4.

**Sebaran dilaporkan dua kali dengan angka berbeda:** RSD masuk budget, RRPE
tercetak di sertifikat. Yang kedua yang memberi tahu pelanggan seberapa
konsisten mesinnya, dan yang membedakan "meleset tapi konsisten" (bisa disetel)
dari "rata-ratanya pas tapi acak" (masalah mekanis).

### Yang dibuktikan sebelum satu baris PHP ditulis

Rumusnya diadu di Python lawan ketiga workbook, sel demi sel, sebelum kode.
Hasil yang menentukan: **mesin GUM yang sudah ada di repo mereproduksi master
persis**, termasuk pemotongan `v_eff` ke bawah sebelum mencari `t` — jadi tidak
ada mesin agregasi kedua yang lahir. Nilai CMC diadu ke lampiran akreditasi dan
**cocok persis**, yang sekaligus menggugurkan satu dari enam temuan panduan
(G9): pita `Tarik 10–88 kN` memang tidak ada di akreditasi Load Cell, workbook
benar.

### Yang BEDA antara kedua alat, dan ketiganya menggeser angka kalau tertukar

| | UTM | Load Cell |
|---|---|---|
| Satuan sesi master | kgf | kN |
| Desimal sertifikat | 1 | 2 |
| Kolom `Standard Value` | `Z` (sesudah koreksi termal) | `Y` (sebelum) |
| Drift standar arah Tarik | `0` | `0,04` |

Desimalnya datang dari resolusi alat (0,1 kgf lawan 0,01 kN), bukan selera:
menyamakannya membuat `2,15` runtuh jadi `2,2`. Dan sertifikat dicetak dalam
satuan ALAT sementara hitungannya hidup dalam kN — tanpa `cetakDalamSatuanAlat()`
titik 200 kgf tercetak `2,0`, meleset 100 kali lipat tanpa satu pun error.
Presedennya G19 (Flowmeter), cacat yang persis sama.

### Satu penyimpangan master yang DISENGAJA

Workbook Load Cell memakai `Y` di kolom `Standard Value` **cuma pada cabang
satuan kN**; cabang N/lbf/kgf/tnf — dan penjaga `IF(…="")` di depannya — masih
menunjuk `Z`. Satu cabang disunting, lima tertinggal: itu suntingan yang
berhenti di tengah, bukan keputusan metode. Ditiru apa adanya, angka yang
TERCETAK berubah arti tergantung satuan tampilan yang dipilih teknisi.

Sistem memakai `Y` untuk semua satuan. Sesi bersatuan kN — satu-satunya yang
pernah dijalankan lab untuk alat ini, termasuk sesi masternya sendiri — identik
dengan master. Selisihnya ditulis di **jejak audit sesi**
(`penyimpangan_master.standard_value_hanya_cabang_kn`), bukan cuma di komentar
kode, sesuai §Olah data butir 4.

### Kenapa Proving Ring ditunda, bukan dikerjakan sekalian

Tiga dari enam temuan panduan ada di sana, dan yang terbesar baru terbukti di
sesi ini: **koreksi standarnya HILANG di semua titik**. `VLOOKUP`-nya gagal di
setiap baris, `ISERROR` menggantinya dengan string kosong, dan `Y = (B + W) × G52`
membacanya sebagai nol. Kolom set point-nya pun nol — kuncinya tidak pernah
terbentuk, kemungkinan besar karena identitas standarnya `#REF!` (G4).

Itu kelas kesalahan yang §Aturan yang Lahir dari Kesalahan Nyata melarang
ditiru. Titiknya akan **diblokir dengan alasan yang kebaca**, bukan dihitung
dengan `W = 0` — dan konsekuensinya perlu diketahui lab lebih dulu: sertifikat
Proving Ring yang sudah terbit dari workbook ini angkanya tidak memuat koreksi
standar. Itu G11, dan itu yang menahan tahapnya.

### Dua kekeliruan yang ditangkap gerbangnya sendiri, sebelum sertifikat terbit

Keduanya ditemukan `GayaSesiContohCocokMasterTest` di jalan PERTAMANYA, dan
keduanya **tidak menghasilkan satu pun error**.

**1. Kolom sertifikat tertukar, dan satu di antaranya 102x terlalu besar.**
`CertificateSnapshotBuilder` mengambil kolom `Standard Value` dari `titik_ukur`
selama `nilaiStandarDariKoreksi()` masih `false`. Untuk dua puluh satu alat itu
benar — buffer pH 4,01 memang nilai acuan. Di alat gaya kebalikannya: yang
dibaca berulang justru STANDARNYA (load cell), dan `titik_ukur` menyimpan set
point dalam satuan ALAT (kgf) sementara seluruh kolom lain bersatuan kN dan ikut
dibagi faktor satuan waktu dicetak. Akibatnya `Standard Value` dan `Unit Under
Test` bertukar tempat, DAN yang mendarat di `Standard Value` dibagi 0,00981
sekali lagi: titik 100 kgf tercetak `10193,7`.

Presedennya sudah ada dan terlewat — kelompok Waktu dan Frekuensi menghadapi
bentuk yang sama persis dan itulah kenapa hook-nya dibuat. Perbaikannya:
`rata_rata` menyimpan nominal mesin dalam kN (kolom UUT), `koreksi` tetap
`Standard − UUT`, dan hook-nya dinyalakan.

**Kenapa PDF-nya tidak pernah kelihatan salah:** `SertifikatSemuaAlatSatuHalamanTest`
merender sertifikatnya, tapi yang diperiksa cuma dia muat satu halaman. Test
unit berhenti di nilai antara. Di antara keduanya ada celah selebar seluruh
tabel hasil — dan celah itu yang sekarang ditutup.

**2. Sesi contoh UTM titik 300 kgf kehilangan satu pembacaan.** Master punya DUA
sel bernilai `300,2` (ke-4 dan ke-9 di deret `C:Q`); seeder menulis satu.
Rata-ratanya meleset 0,0084 kgf — pada satu desimal tetap tercetak `300,7`,
jadi angka CETAKNYA sama dan pemeriksaan yang berhenti di pembulatan akan
meluluskannya. Yang menangkapnya justru asersi nilai PENUH pada toleransi
5x10⁻⁶.

Penjaga ketiganya yang paling murah dan paling tajam: `Correction` wajib sama
dengan `Standard Value − UUT`. Itu berlaku di ketiga workbook
(`SERTIFIKAT!Q = E − L`), dan dia yang membuat pertukaran kolom ketahuan
walaupun kedua angkanya kelihatan wajar — di titik 100 kN bedanya cuma 0,13 %.

Nol kolom baru. Pertanyaan lab: `docs/pertanyaan-lab-gaya.md` (12, satu sudah
terjawab sendiri). Serah-terima HP: `docs/perintah-frontend-gaya.md`.

---

### Sesudah §37 mendarat: empat hal yang ketahuan karena gerbangnya dijalankan penuh

Ditulis terpisah karena keempatnya ditemukan SESUDAH commit pertama naik, dan
tiga di antaranya tidak akan pernah muncul dari membaca kode.

**1. HP belum bisa menyimpan lembar gaya sama sekali.**
`CalibrationController::susunPengukuran()` punya sebelas cabang alat dan nol
untuk gaya. Sesi contoh kedua alat lahir dari seeder yang menulis
`raw_measurements` LANGSUNG, jadi seluruh rantai hitung terbukti benar — sel
demi sel, sampai kolom sertifikat — sementara **pintu masuknya tidak ada**.
Fitur yang kelihatan selesai dari semua sudut kecuali yang dipakai orang.

Bentuknya sekarang: hook `butuhBlokGaya()` + `susunBlokGaya()` yang menyimpan
keempat deret posisi ke `peran_sensor` masing-masing. Yang digabung cuma
BUDGET-nya (dua belas bacaan jadi satu deret); penyimpanannya tetap terpisah,
karena lembar yang dibuka ulang harus tahu angka mana milik kotak mana — tanpa
itu teknisi yang mengoreksi satu bacaan mengoreksi kotak yang salah, tanpa
error. Dijaga `GayaSesiSimpanTest` (5 kasus, lewat HTTP).

**2. `spesifikasi_alat.gaya` belum terdaftar sebagai blok objek**, jadi kiriman
HP jatuh ke penjaga "harus teks, bukan objek" dan SELURUH sesi ditolak 422.
Kasus yang sama persis dengan Volumetric Glassware dan Anak Timbangan
sebelumnya — ketiga kalinya pola ini terulang.

**3. Koma desimal blok sesi tidak dinormalisasi.** `(float) "8,237"` di PHP
bukan galat melainkan **8.0**. Misalignment yang mendarat sebagai 8 meruntuhkan
simpangan bakunya dan MENGECILKAN U95 yang tercetak — arah yang salah, tanpa
satu pun gejala. Panduan §8.4 memintanya eksplisit dan itu terlewat.

**4. Aturan validasi §8.1/§8.2 dipasang** — 5 pemblokir, 8 peringatan.

Satu di antaranya SENGAJA menyimpang dari panduan: "nominal harus naik monoton"
didaftarkan panduan sebagai **pemblokir**, tapi sesi master Load Cell sendiri
urutannya `0 → 100 → 2 → 3 … 9 kN`. Ditegakkan sebagai pemblokir, lembar yang
benar-benar dipakai lab tidak bisa dikirim. Diturunkan jadi peringatan dan
diangkat sebagai pertanyaan lab G13.

Dan satu cacat implementasi yang ditangkap testnya sendiri: detektor pencilan
MAD **mati** persis pada bentuk data gaya yang paling normal. Sembilan bacaan
identik + tiga beda membuat median simpangannya NOL, jadi pembaginya nol dan
detektornya berhenti — justru di bentuk data yang paling sering muncul.
Diperbaiki dengan mengambil skala dari simpangan yang bukan nol; satu kasus
yang tetap tidak tertangkap (satu bacaan nyasar di antara sebelas yang identik)
ditulis terang di kodenya dan ditangkap RRPE di tingkat titik.

**Gerbang dua-suite akhirnya utuh.** MySQL lokal disetel 24 Sep 2026 (user
`sidik_test`, hak dikunci ke `asmo_db_test` saja), dan jalan pertamanya langsung
menemukan 9 test merah yang **tidak pernah terlihat di SQLite**: `AUTO_INCREMENT`
MySQL tidak ikut di-rollback antar test, jadi organisasi buatan `setUp()` dapat
id 2, 3, … sementara `PerintahAkunSuperAdminTest` dan `GantiSandiSendiriTest`
memaku id 1. Keduanya lahir bersama commit super admin 24 Sep dan tidak pernah
diuji di MySQL. Yang salah penjaganya, bukan kodenya.

### §37b — Alat ke-42: **Proving Ring**, dan tiga koreksi atas temuan sendiri (25 Sep 2026)

Kelompok Gaya lengkap. Proving Ring sengaja dikerjakan terakhir karena tiga dari
enam temuan panduan ada di sana — dan tiga di antaranya, sesudah diperiksa sel
demi sel, **ternyata salah arah**. Ditulis lengkap di sini karena ketiganya
pernah saya sampaikan sebagai fakta.

#### Rantainya paling tidak sebangun dua alat gaya lain

| | UTM / Load Cell | Proving Ring |
|---|---|---|
| Yang dibaca | gaya (kgf / kN) | **jumlah DIVISI dial** |
| Bacaan per titik | 12 (4 posisi × 3) | **6 (UP 3× + DOWN 3×)** |
| Keluaran sertifikat | Correction | **Calibration Factor (kgf/Div)** |
| Kolom sebaran | RRPE (dibagi beban) | **Repeatability (dibagi rata-rata bacaan)** |
| Koreksi suhu | termal ke suhu sertifikat | **faktor ruangan, acuan 23 °C** |
| Komponen budget dijumlahkan | delapan | **enam** |
| Divisor pengulangan | akar 12 | **akar 6** |
| Daya baca alat | resolusi gaya / rentang | **resolusi DIAL / kapasitas dial (mm)** |

Dibuktikan sebelum PHP, lalu diadu ulang di PHP: `J`, `K`, `L` cocok master di
kesepuluh titik pada 5×10⁻⁶, dan seluruh budget — `u_c` 0,2168694867,
`v_eff` 102,52446920, `k` 1,9834952586, `U95%` 0,4301595985 — cocok persis.
`ProvingRingMasterTest` (11 test / 90 asersi).

#### Tiga koreksi atas temuan yang sudah saya sampaikan

**G11 — saya nyatakan terlalu jauh.** Semula: "koreksi standar HILANG di semua
titik, ditelan `ISERROR`", dengan kesimpulan sertifikat yang sudah terbit
kehilangan koreksinya. Kenyataannya: dengan standar yang disebut workbook
(3000 kN), pencarian yang BENAR pun memulangkan nol — baris tabel di bawah
300 kN cuma baris nol. `ISERROR` **menyembunyikan**, bukan menyebabkan.

Masalah sebenarnya lebih dalam: alat **500 kgf** dikalibrasi dengan standar yang
titik terkalibrasi terendahnya **300 kN**, 61× kapasitasnya. Tabel 5 kN justru
pas menutupinya.

**G6 — "koreksi suhu ganda" ganda di rumus, TUNGGAL di hasil.** Lembar Proving
Ring tidak punya field *Actual Temperature of Standard* yang dipunyai lembar UTM,
jadi pengurangnya nol dan `Z` sama persis dengan `Y` di kesembilan barisnya.

**G8 — dari dugaan jadi terbukti.** Jumlah master cocok NOL BEDA dengan enam
komponen pertama; selisih terhadap delapan persis suku misalignment.

#### Satu temuan BARU, dan yang paling material

**G14 — pita CMC terbaca dari baris yang SALAH, sekitar 10×.** Lampiran
akreditasi memuat Proving Ring `0–500 kgf → 2,3 kgf`; budget master memakai
`0,22 kN`, yaitu baris `10–88 kN` yang **tidak mencakup** alat 500 kgf. Yang
benar 0,022563 kN.

Lantai CMC repo ini memilih pita berdasarkan kapasitas alat, jadi dia memakai
yang benar tanpa disetel — dan itu berarti U95 kita **~10× lebih kecil** dari
yang tercetak di sertifikat yang sudah terbit. Mengaku ketidakpastian yang lebih
KECIL dari yang pernah diterbitkan bukan keputusan yang boleh diambil di kode.

#### Dua celah bersama yang ikut tertutup

**1. Penjaga rentang tabel terlalu sempit.** `di_luar_rentang` cuma menangkap
yang melewati ujung tabel. Titik 0,29 kN yang mengambil koreksi dari baris 0 kN
sementara baris berikutnya 300 kN **ada di dalam** [0, 3000] — lolos tanpa suara.
Sekarang jaraknya diukur, dan yang meleset lebih dari 10 % dari bebannya jadi
temuan. Berlaku untuk ketiga alat gaya.

**2. Kolom sebaran tidak pernah ada di sertifikat.** Template cuma mencetak
`Standard | UUT | Correction | U95%`, padahal ketiga master punya kolom keempat
— dan dokumen serah-terima yang saya tulis 24 Sep terlanjur menjanjikannya.
Sekarang jadi kolom opsional: `RRPE` untuk UTM & Load Cell, `Repeatability`
untuk Proving Ring. Ikut lahir: judul kolom ketiga yang bisa diganti
(`Calibration Factor`), desimal khusus kolom ketiga (lima, bukan dua — faktor
0,126 kgf/Div runtuh jadi `0,13` di dua desimal), dan penanda bahwa kolom UUT
Proving Ring **tidak** ikut konversi satuan karena isinya divisi, bukan gaya.

Nol kolom baru di database. Pertanyaan lab: `docs/pertanyaan-lab-gaya.md` (14).

### §37c — Lembar Gaya & Timbangan dari HP: yang terkirim bukan yang diketik (25 Sep 2026)

Laporan pemilik proyek ("masih pada ngebug, apalagi 3 alat Gaya") diadu ke
bentuk kiriman HP yang SEBENARNYA — bukan payload rapi buatan test. Empat cacat,
semuanya tanpa error:

1. **Tabel Preload menghapus blok Gaya.** `simpan_ke` tabelnya
   `spesifikasi_alat.gaya`, dan HP menanam tabel dengan menimpa kunci tujuannya
   utuh (`{baris: …}`). Satuan, standar, kapasitas, dan misalignment ketiga alat
   hilang di tiap kiriman. Sekarang `spesifikasi_alat.gaya.preload`, dan
   `CalibrationRequest::bakukanBlokGaya()` menerjemahkan barisnya ke
   `preload_zero`/`preload_max`. Tanpa terjemahan itu preload bentuk HP
   diabaikan dan U95 Load Cell terbit **lebih kecil**: 0,29761 lawan 0,29858.
2. **Bacaan UP/DOWN Proving Ring tidak pernah dibaca jalur simpan.**
   `susunBlokGaya()` memutar `PERAN_POSISI` untuk ketiga alat, jadi sesinya
   tersimpan 201 tanpa satu bacaan pun. Sekarang deretnya milik profil
   (`GayaProfile::peranBacaan()`), dan `gaya_up`/`gaya_down` punya aturan
   validasi.
3. **Beban keterulangan Timbangan yang diketik hilang.** Diketik 40/90, yang
   tersimpan 50/100 bawaan kapasitas — penyebabnya sama dengan butir 1. Tabelnya
   pindah ke `spesifikasi_alat.keterulangan.tabel`, dan beban yang diketik menang.
4. **Deret bernama Flowmeter tanpa aturan validasi sama sekali.** Diberi aturan
   longgar (cuma "harus deret") karena Flowrate mengirim deret bersarang.

Penjaganya `KontrakLembarSemuaAlatTest`, yang menyapu SEMUA profil dari
registry — bukan daftar tangan. Dia memeriksa dua hal: tabel tidak boleh
`simpan_ke` ke kunci yang juga memuat isian lain, dan tiap deret bernama wajib
punya aturan validasi. Sebelum perbaikan dia menandai Timbangan, UTM, Load Cell,
Proving Ring, dan Flowmeter. Ditambah `GayaDariHpTest` (payload berbentuk HP,
U95 diadu ke payload baku) dan satu kasus di `TimbanganSesiTest`. HP membaca
`simpan_ke` dari server, jadi perbaikannya ikut naik bersama server; mock & test
mobile menyusul di PR mobile.

### §37d — Semua lembar kerja jadi dua halaman (26 Sep 2026)

Permintaan pemilik proyek 25 Sep ("jadi 2 aja lebih rapih"), disetujui bersama
§37c tapi tertinggal di belakang pilot OCR — sampai pemilik proyek memasang APK
terbaru dan melihat lembarnya masih satu gulungan. Sensus: cuma ketiga lembar
Gaya yang dua halaman; 39 lainnya satu.

Satu aturan, `CalibrationProfile::susunDuaHalaman()`, dipasang di endpoint
`GET /calibrations/lembar-kerja` dan di generator mock HP — bukan di 39
`bentukLembarKerja()` (186 titik sunting). Halaman 1 = sampai `usage_check`
plus bagian persiapan yang langsung menyusul (tanpa tabel, tanpa isian angka:
lokasi, ruang, metode, tipe sensor); halaman 2 = mulai bagian pengukuran pertama
sampai penutup. Diturunkan dari isi bagian, jadi profil baru ikut tanpa disentuh;
lembar Gaya yang menyusun halamannya sendiri tidak diubah. Membalik keputusan
"satu gulungan" `3ab1d09` untuk pH — atas permintaan pemilik proyek. Kertas
cetak, OCR, dan sertifikat tidak membaca `halaman`.

Ikut ketemu: generator mock membaca database `.env` (produksi), jadi
`standard_id` mock ikut keadaan produksi hari itu. Sekarang generator selalu
memakai SQLite in-memory yang dimigrasi & di-seed, dan berhenti kalau koneksinya
bukan itu — tujuh dari sembilan mock yang sudah ter-commit terbukti byte-identik
dengan keluarannya. Di HP, grid sensor Enclosure pindah ke bagian pertama
halaman terakhir supaya ikut halaman pengukuran.

### §37e — Arsip: "folder perusahaan kosong" & kotak cari yang tidak menyaring (26 Sep 2026)

Laporan pemilik proyek: "folder sama arsip harusnya buat nyimpen data pelanggan, dari kemarin masih
belum bisa" — tiga gejala dipilih: folder perusahaan kosong, tidak bisa unggah berkas, muncul pesan
error.

Yang terbukti di server, dan diperbaiki di sini:

- **Folder kosong.** Daftar akar Arsip (`GET /arsip/perusahaan`, `GET /folders`) cuma memuat PT yang
  SUDAH punya folder, dan folder baru lahir dari lembar kerja/sertifikat. Lab yang belum punya sesi
  disetujui melihat Arsip kosong total, dan PT yang tidak tampil tidak bisa ditekan — find-or-create
  di `folderPelanggan()` pun tidak pernah terpanggil. Sekarang daftar akar yang dibuka **admin**
  membuatkan folder akar untuk tiap PT yang belum punya (kunci baris yang sama dengan
  `folderPelanggan()`); teknisi, viewer, super admin tetap baca-saja.
- **Cari tidak menyaring.** Mobile mengirim `?search=`, server cuma membaca `?q=` — diabaikan diam-diam,
  daftar balik utuh. `search` kini alias `q`.

Yang terbukti di MOBILE dan diserahkan ke pengerja UI (bukan di PR ini — UI mobile sedang dikerjakan
sesi lain; patch + rekaman payload server ada di `Desktop\handoff-arsip-mobile\`):

- `ArsipIsiFolder.fromJson` MEMBUANG baris PDF sertifikat & unggahan (keduanya `lembar_kerja: null`),
  jadi sertifikat terbit tidak pernah tampil di layar Arsip. Kartu lembar kerja menulis "Sertifikat
  belum terbit" untuk semua sesi karena baris lembar kerja memang tidak pernah membawa `sertifikat`.
- Layar Arsip menampilkan Folder baru / ganti nama / hapus / tarik-pindah untuk semua peran → 403 untuk
  teknisi & viewer (kandidat kuat "muncul pesan error"; screenshot belum diterima).
- Tidak ada jalur unggah sama sekali di mobile, padahal `POST /folder-files` sudah ada.

Dijaga `FolderTiapPelangganTest` (13 kasus; dengan controller lama 7 merah — "actual size 0").

<!-- Baris G23 & G24 untuk tabel Gelombang & status: -->

## §38 — Revisi & pembatalan sertifikat — PRD (26 Sep 2026)

> "nanti kan ada fitur yang bisa edit sertificate asma hapus serta ada tanggal
> di sna nya juga" · "pikirin nanti kalo pas di cancel itu gimana dari pihak apk
> customer … lu harus bisa membaca situasi antara pihak sidik dengan si
> customer"

**Status: DIKERJAKAN 1 Okt 2026** (branch `feat/revisi-koreksi-sertifikat`) —
lihat §38.7 di bawah untuk yang mendarat dan dua penyimpangan dari rancangan.
Sebelumnya: kolom `certificates.revision_of` & `alasan_revisi` sudah ada sejak
14 Jul tapi tidak pernah ditulis kode produksi. `CetakUlangSertifikat` BUKAN
revisi — dia merender ulang snapshot yang sama.

### 38.1 Keputusan pemilik (26 Sep, jangan ditanya ulang)

| # | Keputusan |
|---|---|
| D1 | Tidak ada hapus permanen. "Edit" = **REVISI**: baris sertifikat BARU yang menggantikan yang lama; yang lama tetap tersimpan dan ditandai digantikan (ISO/IEC 17025 §7.8.8). "Hapus" = **BATALKAN**: status + alasan + tanggal; PDF tetap diarsip. |
| D2 | Revisi cuma **data administratif**: nama & alamat pelanggan, merk / tipe / nomor seri alat, lokasi kalibrasi, tanggal kalibrasi & berlaku sampai. Angka pengukuran TIDAK PERNAH berubah lewat jalur ini. |
| D3 | Sertifikat satu-satunya sebuah alat dibatalkan → **jadwal alat dikosongkan** (jatuh ke sertifikat sah sebelumnya kalau ada). Admin diperingatkan di layar konfirmasi. |
| D4 | **Dua catatan terpisah**: alasan internal (wajib, cuma orang lab) + catatan untuk pelanggan (opsional). Halaman QR publik cuma "Dibatalkan pada X" / "Digantikan oleh Y" — tanpa alasan. |
| D5 | Pelanggan **boleh minta koreksi** dari aplikasinya; lab yang memutuskan & menerbitkan. Pelanggan tidak pernah mengubah sertifikat sendiri. |
| D6 | Revisi ditandatangani **penandatangan resmi pada hari revisi**; PDF mencetak "Revisi ke-n, menggantikan <nomor>". |

### 38.2 Membaca situasi lab ↔ pelanggan

Sertifikat yang sudah terbit itu **sudah di tangan orang lain**: PDF-nya
dicetak, dilampirkan ke audit pelanggan, dipindai QR-nya oleh auditor pihak
ketiga. Revisi atau pembatalan tidak bisa menarik kertas itu kembali — yang
bisa dijaga cuma bahwa setiap pintu yang MEMERIKSA sertifikat itu menjawab
jujur. Ada empat pembaca dengan kebutuhan berbeda:

| Pembaca | Yang dia lihat saat sertifikat DIREVISI | … saat DIBATALKAN |
|---|---|---|
| Orang lab (panel/HP internal) | dua baris: X "digantikan oleh X′" + X′ aktif; alasan internal | status Dibatalkan, tanggal, siapa, alasan internal; PDF arsip tetap bisa diunduh |
| Pelanggan (aplikasi pelanggan) | X′ sebagai sertifikat berlaku; X tampil "Digantikan oleh X′" + catatan pelanggan | "Dibatalkan pada <tgl>" + catatan pelanggan (kalau diisi); tombol unduh MATI supaya PDF batal tidak beredar lagi sebagai dokumen sah |
| Auditor yang memindai QR di kertas lama | "Sertifikat ini sudah direvisi. Yang berlaku: X′ (terbit <tgl>)" | "Sertifikat ini DIBATALKAN pada <tgl>." Tanpa alasan |
| Jadwal & pengingat alat | ikut X′ (tanggal baru kalau direvisi) | kosong / jatuh ke sertifikat sah sebelumnya (D3) |

Alasan internal ≠ catatan pelanggan karena isinya bisa menyangkut sengketa,
salah ketik orang lab, atau urusan pembayaran — bukan untuk pihak ketiga.

**Aplikasi pelanggan belum punya rute sertifikat sama sekali**
(`routes/api_pelanggan.php`: "Yang masih kosong: /beranda, /alat,
/sertifikat, /permintaan"). Jadi status digantikan/dibatalkan dirancang masuk
`Resources\Pelanggan\SertifikatResource` sejak hari pertama, bukan ditambal:
status pelanggan dipetakan ke tiga label (`berlaku`, `digantikan`,
`dibatalkan`), membawa `digantikan_oleh {id, nomor}` dan `catatan_pelanggan`,
dan **tidak pernah** membawa alasan internal (REQ-SRT-05). "Minta koreksi"
(D5) ikut modul pelanggan `/permintaan` — di luar PR pertama.

### 38.3 Rancangan

**Nomor revisi: `<nomor asli>-R<n>`** (mis. `CAL/2026/09/0011-R1`) — skema
yang sudah dipakai fixture `FilamentAccessTest`. Nomor asli tidak pernah
dipakai ulang atau dinomori ulang. `revision_of` menunjuk **pendahulu
langsung** (rantai X → X′ → X″), sesuai `SinkronJadwalAlat::sertifikatAktif()`
yang memeriksa satu langkah.

> ⚠️ **Jebakan yang WAJIB ditutup di PR yang sama:**
> `GenerateCertificate::nomorBerikutnya()` (baris 473) mencari nomor terakhir
> bulan itu dengan `orderByDesc('nomor')` lalu `substr(..., -4)`. Begitu ada
> `CAL/2026/09/0011-R1`, string itu yang "terbesar", `substr` memulangkan
> `1-R1`, `(int)` → 1, dan sertifikat baru berikutnya dapat **`0002` — nomor
> yang sudah terbit**. Penyaringnya harus membuang nomor revisi, dan ada test
> yang menerbitkan sertifikat baru SESUDAH revisi di bulan yang sama.

**Snapshot revisi disalin, bukan dibangun ulang.** Job baru
`ReviseCertificate` (bukan perluasan `GenerateCertificate`, yang
`updateOrCreate` per sesi dan akan MENIMPA baris asli). Metode baru
`CertificateSnapshotBuilder::revisi(array $asli, array $perubahan)` menerima
daftar putih kunci `header`:

| Boleh diubah (D2) | Dikunci (disalin apa adanya) |
|---|---|
| `owner`, `address`, `manufacturer`, `model_type`, `serial_number`, `calibration_location`, `calibration_date` + kolom `berlaku_sampai` | `hasil[]`, `autoclave`, `timbangan`, `flowmeter`, `standar_digunakan[]`, `meta.keputusan`, `satuan`, `desimal*`, `equipment_name`, `order_number`, `received_date`, `calibration_method`, `capacity_graduation`, `env_condition`, `technician_id` |

Diganti otomatis: `header.certificate_number`, `meta.qr_token`/`qr_payload`
(X′ punya token sendiri), `footer.issuance_date`, dan `footer.penandatangan`/
`jabatan` dari pengaturan hari itu (D6). Kunci baru `header.catatan_revisi`
("Revisi ke-1, menggantikan CAL/…"). Kunci di luar daftar putih → exception,
bukan diabaikan. `formula_version_id` & `uncertainty_calculations` tidak
disentuh (milik sesi, bukan sertifikat).

**Status & kolom (migrasi additive + satu pelebaran ENUM).**
`certificates.status` itu ENUM MySQL SUNGGUHAN (SQLite tidak menegakkannya) →
pelebaran `dibatalkan` meniru pola `ubahEnum` di
`2026_09_16_100100_tambah_role_pelanggan_…` (`down()` menolak menyempit kalau
barisnya sudah dipakai). Kolom baru: `dibatalkan_pada`, `dibatalkan_oleh`
(FK users), `alasan_pembatalan`, `catatan_pelanggan`. Tidak ada kolom
`digantikan_oleh` — diturunkan satu langkah dari `revision_of`.

**Pintu yang harus ikut berubah:**

| Pintu | Perubahan |
|---|---|
| `VerificationController` (web) & `Api\VerificationController` (JSON) | sekarang 404 untuk yang bukan `terbit` → tampilkan halaman "dibatalkan" / "digantikan oleh" (38.2) |
| `SinkronJadwalAlat::sertifikatAktif()` | sertifikat yang punya penerus APA PUN statusnya dianggap tidak aktif; yang `dibatalkan` tidak aktif |
| `SinkronJadwalAlat::untuk()` | sengaja diam saat tak ada sertifikat aktif (melindungi tanggal impor Excel). Pembatalan memanggil jalur KHUSUS yang boleh mengosongkan (D3); sapuan rutin tetap diam |
| `FolderOrganizer::tautkanSertifikat()` | X′ dapat baris `folder_files` sendiri; baris X tidak disentuh |
| `CertificateController::kirimEmail`/WA | sudah menolak `!== terbit` → yang dibatalkan otomatis tertolak |
| `CertificateResource`, `CalibrationResource`, `FolderFileResource` | + `revision_of`, `digantikan_oleh`, status `dibatalkan`, `dibatalkan_pada`; alasan internal cuma di resource internal |
| Audit | `Certificate` sudah `Diaudit` → nilai lama/baru tercatat otomatis selama ditulis lewat Eloquent (bukan `DB::table()`), dan tidak pernah lewat `tanpaAudit()` |

**Rute (API, `role:admin`, `throttle:` sendiri):**
`POST /api/certificates/{certificate}/revisi`,
`POST /api/certificates/{certificate}/batalkan`. Super admin tetap 403
(baca-saja sampai K4). Aksi panel Filament wajib lewat `HakTulisPanel` —
fase 2, sesudah API.

### 38.4 Berkas yang akan dibuat / diubah (§12: disebut SEBELUM mengetik)

Baru: `app/Jobs/ReviseCertificate.php`, migrasi status+kolom,
`tests/Feature/RevisiSertifikatTest.php`, `BatalkanSertifikatTest.php`,
`VerifikasiSertifikatRevisiTest.php`, `NomorSertifikatSesudahRevisiTest.php`.
Diubah: `Certificate.php`, `GenerateCertificate.php` (penyaring nomor),
`CertificateSnapshotBuilder.php` (`revisi()`), `CertificateController.php`,
`routes/api.php`, `AppServiceProvider.php` (limiter), dua
`VerificationController`, view verifikasi, `SinkronJadwalAlat.php`, tiga
Resource, `CertificateFactory.php` (state `dibatalkan()`),
`docs/kontrak-api.md`.

### 38.5 Test yang mengikat

1. Revisi hanya mengubah kunci daftar putih — snapshot X′ dibandingkan
   kunci-per-kunci dengan X; `hasil[]` identik byte-per-byte.
2. Kunci di luar daftar putih ditolak 422.
3. Sertifikat baru SESUDAH revisi di bulan yang sama dapat nomor urut yang
   benar (jebakan 38.3).
4. QR X memulangkan "digantikan oleh X′"; QR sertifikat batal memulangkan
   "dibatalkan" tanpa alasan; JSON twin sama.
5. Batal satu-satunya sertifikat → jadwal alat kosong; batal sertifikat
   yang punya pendahulu sah → jadwal ikut pendahulu; sapuan rutin tetap
   tidak mengosongkan tanggal impor.
6. Revisi dari sertifikat yang sudah digantikan / dibatalkan ditolak 422.
7. Teknisi, viewer, super admin → 403.
8. **MySQL**: ENUM menerima `dibatalkan` sesudah migrasi (SQLite hijau palsu).

### 38.6 Pertanyaan terbuka (nomor lanjut; default dipakai kalau belum dijawab)

- **K38-1** Field header selain D2 (`equipment_name`, `order_number`,
  `received_date`, …) boleh direvisi? *Default: dikunci.*
- **K38-2** Membatalkan REVISI (X′): apakah X hidup lagi? *Default: tidak —
  "batalkan" berlaku untuk sertifikat itu seluruhnya; pendahulu tetap
  digantikan, tidak ada yang bangkit.*
- **K38-3** Pembatalan bisa dicabut? *Default: tidak — final; kalau salah,
  terbitkan sertifikat dari kalibrasi baru.*
- **K38-4** Pelanggan diberi tahu otomatis (email)? *Default: tidak —
  mengirim itu keputusan admin lewat jalur Kirim yang sudah ada; notifikasi
  in-app menyusul bersama modul pelanggan.*
- **K38-5** Tanggal kalibrasi direvisi → `berlaku_sampai` ikut bergeser?
  *Default: tidak otomatis; dua-duanya diisi eksplisit, divalidasi
  `berlaku_sampai` > tanggal kalibrasi.*
- **K38-6** Siapa yang boleh merevisi/membatalkan sertifikat yang dia sahkan
  sendiri? *Ikut K4 — belum diputuskan; sementara admin mana pun.*

### 38.7 Yang mendarat (1 Okt 2026)

- Migrasi `2026_10_01_100000`: ENUM `certificates.status` + `dibatalkan`
  (lewat `change()` — SQLite menulis ENUM sebagai `CHECK`, jadi test ikut
  menolak tanpa pelebaran ini), kolom `revisi_ke`, `dibatalkan_pada`,
  `dibatalkan_oleh`, `alasan_pembatalan`, `catatan_pelanggan`. `down()` menolak
  kalau sudah ada baris `dibatalkan`.
- `App\Services\RevisiSertifikat` (dipakai tombol admin DAN penerimaan koreksi
  pelanggan §42) + job `ReviseCertificate`; `App\Services\PembatalanSertifikat`
  + `SinkronJadwalAlat::sesudahPembatalan()` (jalur khusus yang boleh
  mengosongkan, D3). Rute `POST /api/certificates/{id}/revisi|batalkan`,
  throttle `sertifikat-ubah`.
- Penyaring `-R` di `GenerateCertificate::nomorBerikutnya()` + test yang
  menerbitkan sertifikat baru sesudah revisi di bulan yang sama.
- `CalibrationSession::certificate()` sekarang **cuma sertifikat asli**
  (`whereNull('revision_of')`) — tanpa itu `updateOrCreate` per sesi di
  `GenerateCertificate` menimpa revisi. Revisi dibaca lewat
  `Certificate::revisiTerakhir()`.
- `retry` & `sertifikat:sapu-tertunda` mendorong baris revisi ke
  `ReviseCertificate`, bukan `GenerateCertificate` (yang langsung berhenti
  karena sertifikat asli sesinya sudah terbit — revisinya tersangkut selamanya).
- PDF mencetak "Revisi ke-n, menggantikan <nomor>" di bawah judul
  (`header.catatan_revisi`); lembar lama tidak bergeser.
- Halaman QR: digantikan → bilah "sudah direvisi" + tautan yang berlaku, lembar
  lama tetap tampil sebagai riwayat; dibatalkan → kartu status saja, unduh 410.
  JSON kembarannya ikut. Kartu ringkas + nama pemilik disamarkan
  (`App\Support\SamarkanNama`), lembar lengkap di balik "Tampilkan lembar lengkap".
- Pelanggan: status `berlaku/digantikan/dibatalkan`, unduh batal 410, kabar
  in-app `SertifikatBerubah` ke semua anggota aktif (tidak lewat saklar —
  ISO/IEC 17025 §7.8.8).
- Dijaga `RevisiSertifikatTest` (20 kasus, §38.5 butir 1–7).

**Dua penyimpangan dari 38.3, disengaja:**

1. *"Sertifikat yang punya penerus APA PUN statusnya dianggap tidak aktif"* →
   yang dihitung menggantikan cuma penerus `terbit` atau `dibatalkan`
   (`Certificate::STATUS_PENGGANTI`). Revisi yang masih diantre atau gagal
   dirender TIDAK mematikan asalnya — kalau begitu alat kehilangan jadwal
   gara-gara dokumen yang tidak pernah ada (alasan yang sudah tertulis di
   `SinkronJadwalAlat` sebelum §38). K38-2 tetap dipenuhi lewat `dibatalkan`.
2. *K38-4 (tidak memberi tahu pelanggan otomatis)* → email memang tidak
   dikirim, tapi modul pelanggan sekarang ada, jadi kabar **in-app**
   dikirim. Dokumen yang dipegang pelanggan berubah status; diam di situ yang
   justru melanggar §7.8.8.

## §39 — Alat ke-43..48: **Tekanan** (Pressure/Vacuum/Differential) & **Piston Volume** — 28 Sep 2026

**Permintaan (28 Sep 2026):** enam master olah data baru (4 tekanan: DRUCK07G,
DRUCK13G, SPMK, Differential; 2 piston volume: Fixed & Graduated), backend +
frontend + olah data + OCR, "wajib singkron, gk boleh asal asalan". Datang
bersama tiga berkas panduan eksternal (panduan olah data, adendum OCR, prompt)
dan skrip verifikasi Python.

**Keputusan yang SUDAH diambil (jangan ditanya ulang):**

1. **Cacat master yang mengubah angka: dihitung DUA mode, sertifikat DITAHAN
   sampai Technical Manager menjawab** (keputusan akhir pemilik proyek 28 Sep
   2026, menggantikan "Hitung benar" pagi itu — lihat §39a butir 7). Tekanan:
   T-1 (`ABC4`), T-2 (`I44` kosong), T-11 (13G Vacum kolom 4) — semua sesi
   DRUCK07G/13G/Differential ditahan, SPMK tidak. Piston: G-2/G-7/G-8 ditahan
   hanya kalau terpicu; G-9 dihitung benar tanpa menahan. Angka versi master
   di jejak audit tiap sesi (`versi_master`). Kejanggalan METODE (pembagi 3,
   pilihan drift, beda metode antar master) tetap ditiru + ditanyakan.
2. **Profil = nama lampiran, varian = workbook master.** Empat master tekanan
   adalah empat KALIBRATOR; dua master piston adalah dua keluarga (volume
   tetap / graduated). Enam profil: `pressure_gauge`, `vacuum_gauge`,
   `differential_pressure`, `piston_pipette`, `dispensett`, `buret_digital`.
3. **Nol kolom & tabel baru** — `peran_sensor` (`tekanan_up/down`,
   `piston_kumulatif/suhu_air`) + `spesifikasi_alat.{tekanan,piston}`.

**Bukti sebelum kode:** `docs/skrip/gen-tabel-standar-tekanan.py` (962/962 sel
master cocok) dan `gen-tabel-standar-piston-volume.py` (274/274), dua mode
(master & benar). `TekananMasterTest` (3.191 asersi) & `PistonVolumeMasterTest`
(1.053) mengadu PHP ke keluaran itu pada `1e-12 × max(1,|x|)`.

**Temuan yang MEMBANTAH panduan eksternal** (panduan bukan sumber kebenaran —
selnya): CMC Vacum bukan "hasil tempel" (0,43 inHg lampiran no. 25
dikonversi); SPMK menambahkan koreksi beda tinggi ke bacaan standar;
Volumetric Glassware di repo memakai V20 bersarang (Cuckow), bukan bentuk
piston; indeks suhu Fixed bukan diketik tangan (rumus array lewat tautan luar);
Fixed & Graduated beda pembagi densitas air & suhu air; scipy 1.15.3 meleset
7e-11 di `k` sehingga skrip verifikasi eksternal sendiri merah.

**Langkah 0 (TINV):** `GumCalculator::agregasiBudget()` sudah memotong v_eff;
enam alat suhu sengaja tidak memotong (masternya polinomial, bukan TINV);
`StudentTDistribution` 4–9e-13 di bawah nilai eksak (dalam toleransi).

**Pertanyaan lab:** `docs/pertanyaan-lab-tekanan.md` (P-1..P-16),
`docs/pertanyaan-lab-piston-volume.md` (V-1..V-18). Kontrak HP:
`docs/perintah-frontend-tekanan-piston.md`. Paling mendesak: P-2 (sertifikat
tekanan terbit dengan komponen pengulangan nol — perlu ditinjau?), V-14
(termometer Yokogawa jatuh tempo 12 Agt 2026 di tabel master → sesi piston
sesudahnya DIBLOKIR sampai sertifikat barunya masuk), V-3 (kertas piston tanpa
kotak tekanan udara).

**OCR:** rangka geometri `*-v1.json` keenamnya ada (`terverifikasi: false`).
Pemetaan kotak → kunci profil (OCR-3) MENUNGGU persetujuan pemilik proyek.

### §39a — Acuan, catatan perubahan metode, dan percobaan paralel (28 Sep 2026)

Permintaan lanjutan, tiga langkah berurutan: tetapkan acuan dan catat tiap
perubahan metode sebagai kejadian (ISO/IEC 17025 7.2.1.5); rancang percobaan
paralel yang menghasilkan BUKTI; ajukan 2–3 sertifikat arsip per alat beserta
data mentahnya.

1. **Acuan:** `database/data/manifest-workbook-tekanan-piston.json` —
   keenam workbook pada sha256 yang dibekukan 28 Sep 2026 (diverifikasi ulang
   terhadap berkas asli: keenamnya cocok). Kedua generator kini MENOLAK menulis
   JSON kalau sha256 workbook yang dibaca tidak ada di manifest, dan mencatat
   sha256-nya di `_sumber.workbook_sha256`.
2. **Catatan perubahan:** `database/data/log-metode-tekanan-piston.json`,
   append-only. Tiap perbedaan aplikasi lawan acuan (T-1, T-2, T-11, G-2, G-7,
   G-8, G-9, V-6) tercatat dengan berkas, sel, rumus master, rumus aplikasi,
   dampak, siapa yang memutuskan, dan pertanyaan lab yang ditunggu. Versi rumus
   `TEKANAN-2026.09.28-1` / `PISTON-2026.09.28-1`.
3. **Versi rumus sampai ke sertifikat:** profil memulangkan `versiRumus()`;
   versi 1 formula tiap profil membawa `parameter.versi_rumus`; tiap hasil
   hitung menulis versi yang MENGHITUNGnya di `type_b_components.versi_rumus`;
   `CalibrationValidator` mengadu keduanya dan memulangkan ERROR
   `versi_rumus_tidak_sepadan` kalau beda. Artinya: menambah entri versi di log
   tanpa menerbitkan versi formula baru lewat alur versi = sesi baru tertahan,
   bukan diam-diam distempel versi lama. Seeder tekanan & piston ikut
   menstempel `formula_version_id` (sebelumnya tidak — cacat, sudah ditutup).
4. **Percobaan paralel:** `docs/skrip/uji-paralel-tekanan-piston.py` +
   `php artisan kalibrasi:hitung-mentah`. Data mentah yang SAMA dari workbook
   sesi masuk ke cache Excel, reimplementasi Python, dan mesin hitung aplikasi;
   yang diadu NILAI ANTARA (rata-rata naik/turun, simpangan baku, indeks,
   koreksi standar, tiap komponen U/pembagi/v/c/u, u_c, v_eff, df, k, U, CMC,
   U95), toleransi `1e-12 × max(1,|x|)`. Satu selisih = TAHAN. Laporan
   mencatat sha256 workbook sesi, kecocokan tabel referensinya dengan acuan,
   versi rumus, dan kode formula; ringkasan per ALAT (bukan per kalibrator)
   memperingatkan kurang dari 5 sesi atau variasi sempit. Uji asap pada
   keenam workbook master: 6/6 COCOK; uji negatif (gangguan satu nilai antara
   pada stdev, ci, v_eff, CMC): 8/8 TAHAN.
5. **Sertifikat arsip:** permintaannya di
   `docs/permintaan-arsip-sertifikat-tekanan-piston.md` — 2–3 per alat, WAJIB
   dengan workbook sesi asli dan scan lembar kerja. Disimpan di
   `CATATAN/arsip-uji-paralel/` (diabaikan git). **Belum diterima.**
6. **Errata panduan eksternal:** E-5 (kapasitas di luar semua pita CMC)
   diterapkan — sesi piston seperti itu DIBLOKIR. E-4 (tiru T-11) digantikan
   butir 7.
7. **Penahanan menunggu Technical Manager** (keputusan akhir 28 Sep 2026,
   sesudah masukan peninjau). Bunyi pertanyaan "Hitung benar" pagi itu hanya
   mencakup T-1/T-2/T-11 dan dibingkai sebagai salah ketik & sel kosong;
   pelebarannya ke piston dilakukan Claude tanpa bertanya — dicatat sebagai
   kesalahan di `keputusan` log metode. Keputusan akhir: sesi yang memicu cacat
   yang belum dijawab TM DIHITUNG dua mode, kedua angka (U hitung, U95 terbit,
   dan untuk T-11 koreksi per titik; untuk piston V20 per titik / CMC)
   ditampilkan di pesan temuan, tapi validator memulangkan ERROR
   `menunggu_keputusan_tm` — approve 422, tidak ada "setujui tetap". Mesinnya
   `CalibrationProfile::penahanTerbit()` (bawaan kosong) yang membaca
   `penyimpangan_terpicu` dari hasil TERSIMPAN, dan `tahan_terbit` di log:
   jawaban TM = entri versi baru → penahanan lepas tanpa sunting kode.
   `kalibrasi:sapu-sesi` melaporkan sesi itu sebagai DITAHAN (bukan rusak).
   Ketiga sesi contoh tekanan (07G, 13G, Differential) kini DITAHAN; ketiga
   sesi contoh piston tidak memicu apa pun dan tetap terbit. Temuan sampingan:
   di sesi contoh VG-07G, U95 TERCETAK kedua mode sama (1,4561477 kPa, lantai
   CMC Vacum) walau U-nya berbeda — karena itu pesan memuat U, bukan cuma U95.
   Dijaga `PenahananKeputusanTmTest` (8 test, mutasi 5/5 merah) dan
   `SertifikatSemuaAlatSatuHalamanTest` (daftar DITAHAN dipatok).

Dijaga `LogMetodeTekananPistonTest`, `VersiRumusTekananPistonTest`,
`PerintahHitungMentahTest`, dan `PistonSesiTest` (E-5). Uji mutasi: mencabut
pemeriksaan validator, stempel jejak, stempel versi formula, atau blok E-5 —
keempatnya membuat test merah.

## §40 — Paket 29 Sep 2026: gerbang pengesahan, pelacakan, penugasan, data pelanggan, sinkron antar-perangkat

Sumbernya paket `SIDIK-Paket-Lengkap-29Sep2026` (TIDAK di-commit): patch API 75
berkas berdasar `be0222f`, patch mobile 48 berkas berdasar `ad7a9df`, aplikasi
pelanggan utuh, 130 artboard, dan lima dokumen. Keputusan asalnya keputusan
26 Sep (gerbang sertifikat: "sahkan dulu, terbit belakangan").

### 40.1 Yang mendarat di server

- **Slice A–E:** gerbang pengesahan (`kalibrasi.gerbang_pengesahan`, env
  `GERBANG_PENGESAHAN`, bawaan `false` = `approve()` menulis & menerbitkan
  persis seperti sebelumnya; satu-satunya beda: dua field opsional baru,
  `penandatangan_user_id` & `catatan_pengajuan`, ikut divalidasi — klien lama
  tidak mengirimnya), data tidak bocor antar lab (`PenjagaOrganisasi`,
  `CatatAksesLintasOrganisasi`, `SapuRuteIsolasiOrganisasiTest`), pelacakan
  paket (`TahapPaket`: tahap DITURUNKAN dari status sesi & sertifikat, cuma
  dua tahap fisik yang disimpan), penugasan teknisi (tabel `penugasan`,
  `penugasan_teknisi`, `penugasan_item`), dan alarm jatuh tempo pelanggan
  (`pelanggan:cek-jatuh-tempo`, tiap hari 07.10).
- **Slice F:** API data aplikasi pelanggan — `/beranda`, `/alat`,
  `/sertifikat` (+ `/unduh` yang tercatat di audit sebagai
  `diunduh_pelanggan`), `/paket`, `/notifikasi`, `/perangkat`. Semua query
  lewat SATU tempat, `App\Support\Pelanggan\LingkupData`; controller &
  resource di namespace `Pelanggan` (aturan Modul Pelanggan butir 1–5).
- **Push disaring per aplikasi** (`DeviceToken::aplikasiUntuk`): kabar kerja
  lab tidak mendarat di aplikasi pelanggan pada HP yang memasang keduanya.
- Lima migrasi, semuanya additive.

### 40.2 Sinkron antar-perangkat — ditambahkan waktu memasang

Permintaan pemilik proyek (29 Sep): data harus sinkron di HP dan perangkat
mana pun tempat tiap peran masuk. Server tetap satu-satunya sumber data; yang
perlu dipastikan adalah KAPAN tiap perangkat menarik ulang.

- Paketnya ternyata belum menyiarkan apa pun dari ketiga controller baru:
  pengesahan dari HP super admin baru terlihat di laptop admin sesudah
  di-refresh tangan. Sekarang `PengesahanController` (disahkan /
  dikembalikan / ditarik), `PenugasanController` (dibuat / progres), dan
  `PelacakanController` (tahap fisik) menyiarkan `PerubahanDataOrganisasi`
  lewat `PerubahanDataOrganisasi::siarkanAman()` — siaran yang gagal (Reverb
  mati) dicatat ke log, tidak menggagalkan permintaan yang datanya sudah
  tersimpan. Dijaga tambahan di `GerbangPengesahanTest` (2),
  `PenugasanTeknisiTest` (1), `PelacakanPaketTest` (1).
- Mobile lab: `realtime_provider` ikut me-refresh antrean pengesahan,
  pelacakan, dan penugasan — termasuk lewat tarikan berkala 3 menit selama
  produksi masih `BROADCAST_CONNECTION=log`. Kata cari & saringan dipindah ke
  provider sendiri: Riverpod 3 membuat ulang `Notifier` tiap invalidate, jadi
  saringan di field hilang begitu sinyal dari perangkat lain masuk.
- Aplikasi pelanggan: data ditarik ulang waktu aplikasi kembali ke layar
  depan dan waktu push masuk (`sinkron_provider.dart`). `Rangka` memakai
  `IndexedStack`, jadi tanpa itu angka pagi masih tampil sore.

### 40.3 Yang WAJIB diputuskan sebelum sakelar dinyalakan

1. **`GERBANG_PENGESAHAN`** — nyalakan SESUDAH akun super admin pengesah dibuat
   (`php artisan akun:super-admin <email>`). Lebih dulu = semua sertifikat
   tertahan tanpa ada yang bisa mengesahkan.
2. **`PEMISAHAN_WEWENANG_MEMBLOKIR` bertentangan dengan AGENTS.md.** Paket
   memasang bawaan `false` (peringatan yang harus diakui + tercatat di
   `audit_logs`) dengan alasan PT Sidik baru punya satu super admin.
   AGENTS.md §Peran butir 4 menulis default aman "blokir dulu" dan melarang
   menulis bentuk pengecualian sebelum K4 turun. Selama gerbang mati, jalur
   pengesahan tidak pernah terpakai, jadi pertentangan ini belum berakibat —
   tapi K4 harus dijawab sebelum butir 1 dinyalakan.
3. **Super admin kini punya rute TULIS lewat API**: `sahkan` & `kembalikan`
   (baru bermakna saat gerbang nyala), tahap fisik pelacakan, dan membuat
   penugasan. Tabel §Keadaan nyata `super_admin` di AGENTS.md diperbarui.
4. `CalibrationController::approve()` masih belum membandingkan `teknisi_id`
   dengan penyetuju (AGENTS.md §Peran butir 4) — gerbang mati = perilaku lama.

### 40.4 Repo

- API: branch `redesign/backend-29sep`.
- Mobile lab: PR mobile #183 (`redesign/meja-kerja-lab`).
- Aplikasi pelanggan: repo baru **`sidik-pelanggan-mobile`** (privat) — folder
  platform dari `flutter create --org id.ptsidik`, CI analyze + test.

### 40.5 Belum

- Suite MySQL (±3 jam, mesin kerja).
- Golden mobile (macOS) pasti berubah karena reskin — dibuat ulang lalu
  ditinjau mata satu per satu; onboarding 3D & sakelar matahari/bulan wajib
  sama dengan golden lama.
- Sentence case tombol (commit terpisah, `alat/ke_sentence_case.py`).
- Firebase untuk aplikasi pelanggan (tanpa itu jalan penuh, cuma tanpa push).
- Desain saja: SA_Jadwal, SA_Pusat_Pelanggan, SA_Beranda khusus,
  PL_Sambutan, PL_Preferensi. Menunggu API: `/permintaan` pelanggan (5 layar).

### 40.6 30 Sep: stabilisasi

Dua hal dari peninjauan sesudah PR #203 mendarat. Cabang `fix/stabil-tes-sertifikat-throttle`.

**Tes goyah.** `SertifikatSemuaAlatSatuHalamanTest` ("Meluap ke halaman dua walau
mode padat dipaksa: 22506.01.A") merah sekali di suite MySQL penuh, dan
`SertifikatPunyaMarginTest` (`DEMO-FM-TOT-001` "lebih mepet") merah sekali di
suite SQLite penuh; keduanya hijau bila dijalankan sendiri.

Akarnya **belum berhasil direproduksi**, dan itu ditulis apa adanya. Yang sudah
dibuktikan: HTML lembar semua sesi bawaan (49 sertifikat) identik byte-per-byte
antara dua jalan sendirian dan satu jalan sesudah suite SQLite penuh (5068 tes);
margin normal & padat tiap sertifikat diukur ulang dan sama dengan baseline
(FM-TOT 34 px, juara `DEMO-FM-GRAV-TOT-001` 8 px, `22506.01.A` padat >260 px).
Jadi isi lembar bukan pelakunya, dan kehilangan >160 px bukan noise pecahan
piksel. Dua sumber yang tersisa dan sama-sama bisa dicabut:

- **Jam dinding.** Sapuan butuh 10-20 menit; tanggal terbit dicetak dari `now()`
  per sertifikat dan jatuh tempo standar dihitung dari `now()` waktu seeder.
- **Direktori sementara dompdf** (`sys_get_temp_dir()`, dipakai semua proses di
  mesin). Dua proses test bersamaan diuji: satu mati dengan
  `unlink(...cpdXXXX.tmp.png): Permission denied`.

Perbaikan di kedua berkas test: `freezeTime()` dan `dompdf.options.temp_dir`
unik per test (dibersihkan di `tearDown`). Ambang `MARGIN_MIN`, juara, `BUTUH_PADAT`
dan `DITAHAN` tidak disentuh. Kalau merah muncul lagi, pesan gagal margin sudah
membawa angka sisa ruangnya; catat suite mana yang berjalan bersamaan.

**Throttle rute tulis paket 29 Sep.** Enam rute belum ber-`throttle:`. Limiter
baru di `AppServiceProvider::rateLimiters()`, per pengguna, ember terpisah:

| Limiter | Jatah/menit | Rute |
|---|---|---|
| `penugasan-tulis` | 60 | `POST /penugasan`, `PATCH /penugasan/item/{penugasanItem}`, `POST /penugasan/{penugasan}/dilihat` |
| `pelacakan-tahap` | 60 | `POST /pelacakan/item/{orderItem}/tahap-fisik` |
| `pengesahan-balik` | 20 | `POST /calibrations/{calibration}/tarik-pengajuan`, `POST /calibrations/{calibration}/kembalikan-dari-pengesahan` |

`pengesahan` (20) sengaja tidak dipakai ulang: menarik atau mengembalikan tidak
melahirkan nomor sertifikat dan tidak boleh menguras jatah orang yang sedang
mengesahkan. Dijaga `ThrottleRuteTulisPaket29SepTest`.

## §41 — Permintaan kalibrasi dari pelanggan — 30 Sep 2026

Sumbernya layar paket 29 Sep (`PL_Ajukan`, `PL_Permintaan`, `PL_Daftar_Permintaan`,
`PL_Form_Alat`, `PL_Preferensi`) yang di matriks layar ditandai "menunggu API", plus
`03-BACKEND.md` §5. Branch `feat/permintaan-kalibrasi`. Kontrak frontend:
`docs/perintah-frontend-permintaan.md`.

### 41.1 Keputusan pemilik proyek (30 Sep 2026) — jangan ditanya ulang

1. Permintaan pelanggan masuk ke **SEMUA admin aktif** lab (notifikasi); siapa pun
   boleh memprosesnya. Tidak ada "ditugaskan ke".
2. Status awal `baru`. Admin meninjau lalu **MENERIMA** (lahir `Order` + `OrderItem`
   lewat penomoran order yang sama dengan meja penerimaan, dan `Equipment` untuk
   "alat baru" atas pelanggan itu) atau **MENOLAK** dengan alasan yang dibaca
   pelanggan. **Tidak pernah otomatis.**
3. Isi: alat yang sudah terdaftar dan/atau alat baru lewat formulir (field
   PL_Form_Alat), catatan, cara pengantaran `diantar_sendiri` | `diambil_lab`.
4. Satu utas pesan per permintaan, pelanggan ↔ admin lab.

### 41.2 Yang mendarat

- **Empat tabel, semuanya additive:** `permintaan_kalibrasi`,
  `permintaan_kalibrasi_item`, `pesan_permintaan`, `preferensi_notifikasi_anggota`.
  Nol kolom lama disentuh.
- **Pelanggan** (`routes/api_pelanggan.php`, grup terverifikasi): `GET/POST /permintaan`,
  `GET /permintaan/{id}`, `POST /permintaan/{id}/batal`, `GET/POST /permintaan/{id}/pesan`,
  `GET/PUT /preferensi-notifikasi`. Tulis ber-throttle per pengguna.
- **Lab** (`routes/api.php`, grup `role:admin`): `GET /permintaan-pelanggan`,
  `GET …/{id}`, `POST …/{id}/terima`, `POST …/{id}/tolak`, `GET/POST …/{id}/pesan`.
  Teknisi/viewer 403; super admin baca saja (POST 403); lab lain 404 sebelum validasi.
- **Penomoran order dipindah** ke `App\Services\PenomoranOrder` (perilaku sama) supaya
  meja penerimaan dan penerimaan permintaan tidak punya dua urutan.
- **Notifikasi:** ajuan baru & pesan pelanggan → semua admin aktif lab itu; diterima /
  ditolak / balasan lab → anggota aktif perusahaan yang saklarnya menyala. Semua
  `Notification::send` dibungkus `try/catch` + `Log::warning` (Reverb mati tidak boleh
  menjawab 500 sesudah data tersimpan), dan perubahan disiarkan lewat
  `PerubahanDataOrganisasi::siarkanAman('permintaan', …)`.
- **Preferensi notifikasi:** kunci per anggota per perusahaan. SATU tempat yang memilih
  penerima — `PreferensiNotifikasi::penerima()` — dipakai `PengingatJatuhTempoPelanggan`
  dan tiga notifikasi baru. Sekaligus REQ-NTF-05: alat yang sedang diajukan (`baru`)
  atau ada di order `baru/diproses` tidak diingatkan jatuh tempo.
- **`GET /equipments`:** `customer_id`, `jatuh_tempo_dalam`, `termasuk_lewat`,
  `urut=jatuh_tempo`. **`GET /certificates`:** `customer_id`. Bawaan tidak berubah.
- **Halaman verifikasi publik** direstyle mengikuti `Web_Verifikasi(_HP)`: layout
  sendiri `layouts/verifikasi` (bukan `layouts/publik`, yang dipakai beranda &
  hapus-akun). Data yang tampil tidak bertambah. Temuan di jalan: lembar penuh hasil
  pindai QR (`sertifikat/pdf.blade.php` mode web) **tidak punya** meta `robots` &
  `viewport` walau halaman ini memuat nama pelanggan utuh — sekarang ada, dijaga tes.

### 41.3 Jebakan yang ditutup di sini

- **`equipments.serial_number` NOT NULL dan UNIQUE per organisasi** (termasuk baris
  terhapus lunak), padahal formulir alat baru membolehkannya kosong. Alat baru karena
  itu tidak jadi baris `equipments` saat diajukan: disimpan sebagai JSON di item
  ajuan, dan baru dibuat saat admin MENERIMA — dengan kategori (juga wajib) dan nomor
  seri yang dilengkapi admin. Ajuan yang ditolak tidak meninggalkan alat sampah yang
  ikut menyalakan alarm jatuh tempo.
- **Nomor seri bentrok** dijawab 422 yang menyebut alatnya, bukan 500 dari batas
  UNIQUE. Waktu pelanggan mengajukan, hanya bentrok dengan alat perusahaan SENDIRI yang
  ditolak; bentrok dengan perusahaan lain sengaja tidak disebut (memetakan alat
  pesaing) dan diputuskan admin waktu menerima.
- **Validasi body jalan SESUDAH pencarian ID** di semua rute tulis ber-ID: kalau
  terbalik, ID milik perusahaan/lab lain dijawab 422 dan itu sudah mengakui barisnya ada.
- **Dua admin menekan Terima bersamaan:** baris dikunci (`lockForUpdate`) dan status
  dibaca ulang di dalam kunci — yang kedua dijawab 422, tidak lahir order kembar.

### 41.4 Yang sengaja BELUM (per 30 Sep) — **semuanya mendarat 1 Okt di §42 / §38.7**

- ~~Foto pelat nama~~ → §42.2.
- ~~`POST /alat/{id}/minta-koreksi`~~ → §42.1, antrean SENDIRI (bukan "permintaan
  jenis koreksi" — peringatan di bawah tetap berlaku) + kuncian identitas alat.
- ~~"Teknisi dijadwalkan" / resi pengiriman~~ → §42.3.
- ~~Status Digantikan/Dibatalkan & penyamaran nama di halaman verifikasi~~ → §38.7.
- ~~Ringkasan email mingguan~~ → §42.4.

Catatan lama yang tetap berlaku: jangan paksakan koreksi jadi "permintaan jenis
koreksi" — itu mencampur dua antrean yang penanganannya berbeda.

## §42 — Koreksi data pelanggan, foto pelat nama, resi & jadwal teknisi, ringkasan email mingguan — 1 Okt 2026

> "intinya yang belum-belum perintah gw kerjakan jangan gk di kerjakan" — sisa
> §41.4 dan layar paket 29 Sep (`PL_Ubah_Alat`, `PL_Form_Alat` foto,
> `PL_Daftar_Permintaan`, `PL_Preferensi`). Kontrak frontend untuk dua aplikasi:
> `docs/perintah-frontend-revisi-koreksi.md`.

**Keputusan yang diambil di sini (belum ditanyakan ke pemilik — default aman,
boleh diubah):**

| # | Keputusan | Kenapa |
|---|---|---|
| K42-1 | Koreksi = antrean SENDIRI (`koreksi_pelanggan`), admin mana pun memutus | §41.4 melarang mencampurnya dengan permintaan; pola "semua admin" sama dengan §41.1 |
| K42-2 | Koreksi ALAT yang diterima langsung mengubah kolom alat; koreksi SERTIFIKAT yang diterima menerbitkan REVISI lewat `RevisiSertifikat` | D5 §38 — lab memutuskan & menerbitkan; satu pintu revisi untuk dua jalur |
| K42-3 | Admin boleh membetulkan nilai sebelum menerapkan; yang diminta DAN yang diterapkan dua-duanya tercatat | ISO/IEC 17025 §7.5.2 |
| K42-4 | Satu koreksi `menunggu` per sasaran | dua ajuan menunggu untuk alat yang sama membingungkan admin |
| K42-5 | Identitas alat (9 kolom) terkunci begitu ada sertifikat TERBIT; lokasi & catatan selalu boleh | artboard `PL_Ubah_Alat` |
| K42-6 | Catatan pelanggan disimpan di kolom BARU `equipments.catatan_pelanggan` | `equipments.catatan` itu catatan INTERNAL lab dan tidak pernah dikirim ke pelanggan — menyuntingnya berarti membocorkan & menimpanya |
| K42-7 | Foto: maks 3 per pemilik (alat / item alat baru / koreksi), jpg/png/webp ≤ 5 MB, disk `arsip` privat, cuma lewat rute yang memeriksa kepemilikan | `PL_Form_Alat` "2 dari 3" |
| K42-8 | Foto alat baru DISALIN (baris kedua, berkas sama) ke alat yang lahir saat permintaan diterima; berkas dibuang cuma kalau tak ada baris lain yang memakainya | permintaan tetap menyimpan buktinya |
| K42-9 | Resi diisi pelanggan untuk `diantar_sendiri` yang sudah diterima, boleh diubah sampai alat ditandai tiba; jadwal teknisi diisi admin untuk `diambil_lab` | artboard `PL_Daftar_Permintaan` |
| K42-10 | Tahap permintaan dihitung server (`App\Support\TahapPermintaan`); yang lebih maju selalu menang | dua aplikasi tidak boleh punya dua salinan aturan |
| K42-11 | Ringkasan email: Senin 07.15, cuma ke yang menyalakan saklar, minggu kosong tidak dikirimi, sekali per orang per perusahaan per minggu ISO, diam selama `FITUR_PELANGGAN` mati | email kosong tiap minggu melatih orang mematikan semua email kita |

### 42.1 Koreksi data

Tabel `koreksi_pelanggan` (additive). Pelanggan: `POST /alat/{id}/minta-koreksi`,
`POST /sertifikat/{id}/minta-koreksi`, `GET /koreksi`, `GET /koreksi/{id}`,
`POST /koreksi/{id}/foto`. Lab: `GET/POST /api/koreksi-pelanggan…` (terima,
tolak; teknisi/viewer 403, super admin baca saja). `PATCH /alat/{id}` untuk
lokasi, catatan, dan identitas selama belum terkunci (422 `kode: field_terkunci`).

### 42.2 Foto pelat nama

Tabel `foto_pelanggan` (morph `pemilik`). `POST /alat/{id}/foto`,
`POST /permintaan/{id}/item/{item}/foto`, `GET|DELETE /foto/{id}`; lab membaca
lewat `GET /api/foto-pelanggan/{id}`. HP mengompres & membuang EXIF/GPS dulu.

### 42.3 Resi & jadwal teknisi

Kolom baru di `permintaan_kalibrasi` (additive): `kurir`, `nomor_resi`,
`resi_diisi_pada`, `jadwal_pada`, `jadwal_lokasi`, `jadwal_catatan`,
`alat_tiba_pada`. Pelanggan `POST /permintaan/{id}/resi`; lab
`POST /api/permintaan-pelanggan/{id}/jadwal|alat-tiba`. Daftar permintaan
pelanggan mengurutkan yang perlu tindakan ke atas.

### 42.4 Ringkasan email mingguan

`pelanggan:ringkasan-mingguan` (`--kosongan` untuk hitung saja), dijadwal
`weeklyOn(1, '07:15')`. `App\Services\Pelanggan\RingkasanMingguan` +
`App\Mail\Pelanggan\RingkasanMingguanEmail`. Kalau `MAIL_MAILER` masih `log`,
emailnya cuma mendarat di log — dicatat sebagai peringatan, bukan diklaim terkirim.

### 42.5 Test

`Pelanggan\KoreksiFotoResiTest` (16), `Pelanggan\RingkasanMingguanTest` (6),
`IsolasiPerusahaanTest` (fixture `item`, `koreksi`, `foto` — 12 rute baru ikut
disapu 404).
- **Suite MySQL penuh** tidak dijalankan untuk PR ini (jalur cepat pilihan pemilik
  proyek): yang dijalankan set terfilter saja.

## §43 — Paket perbaikan pra-rilis 30 Sep: Gelombang 1 bagian tanpa keputusan — 1 Okt 2026

Sumber: `docs/paket-30sep/PERINTAH-CLAUDE-CODE-PERBAIKAN-30SEP.md` (lokal, belum di-commit
karena belum disapu nama pelanggan). Berkas itu meminta "§41"; nomor itu sudah terpakai,
jadi paketnya dicatat di sini. Temuan diverifikasi ulang ke kode `0beb5bb` di
`docs/paket-30sep/VERIFIKASI-DAN-RENCANA-G0-G1.md`.

Pemilik memilih (1 Okt 2026): kerjakan dulu bagian Gelombang 1 yang **tidak** menunggu
K-30-01..05/10/16.

### 43.1 Yang mendarat

| Temuan | Perubahan | Penjaga |
|---|---|---|
| B04 | `tarik-pengajuan` hanya oleh `diajukan_oleh`; admin lain **403** (bukan 404 — sesinya memang terlihat olehnya). Baris lama tanpa `diajukan_oleh` tidak berubah perilaku | `GerbangPengesahanTest::test_admin_lain_tidak_bisa_menarik_pengajuan_orang_lain` |
| B06 | `EnsureUserHasRole` menolak akun non-`aktif` dengan **401** `kode: akun_nonaktif` dan mencabut SEMUA tokennya — menutup jalur panel yang tidak mencabut token | `AkunNonaktifDitolakTest` (3) |
| B08 | `reject()` memeriksa ulang status di bawah `lockForUpdate`; kalah balapan → **409**, status tidak turun. Tetap lewat model supaya `Diaudit` mencatat | `TolakSesiTidakMenimpaPersetujuanTest` |
| B12 | `GET /pelacakan?tahap=` disaring dulu baru dipaginasi; isi halaman & `meta.total` benar | `PelacakanPaketTest::test_saring_tahap_dipaginasi_sesudah_disaring` |

Kelima test baru dibuktikan merah di kode lama, hijau sesudah patch.

### 43.1b Keputusan K-30-03 & yang mendarat sesudahnya (2 Okt 2026)

**Keputusan pemilik proyek (1 Okt 2026), jangan ditanya ulang:** pemisahan wewenang
**diblokir, tanpa pengecualian, untuk semua peran termasuk super admin.** Ini menutup
tabrakan §Peran butir 4 AGENTS.md ("blokir dulu") vs keputusan 26 Sep ("peringatan dulu").
Sakelar `PEMISAHAN_WEWENANG_MEMBLOKIR` dicabut dari config, `render.yaml`, dan
`.env.example`: `render.yaml` memakunya "false", jadi keputusan yang bergantung pada env bisa
diam-diam tidak berlaku di produksi.

"Ikut mengisi" = pengisi lembar (`teknisi_id`), admin yang mengoreksi pembacaan (baris
`audit_logs` berawalan `AuditLog::CATATAN_KOREKSI_PEMBACAAN`), atau yang mengonfirmasi hasil
pindai (`raw_measurements.verified_by`). Mengisi kolom administratif tidak dihitung.

| Temuan | Perubahan | Penjaga |
|---|---|---|
| B01 | `approve()` memanggil `PemisahanWewenang::periksaPersetujuan()` → **422** `kode: pemisahan_wewenang` | `PemisahanWewenangPersetujuanTest` (3 kasus API) |
| B02 | Tombol Setujui panel memakai pemeriksaan yang sama **dan** ikut `GERBANG_PENGESAHAN` (mendarat di `menunggu_pengesahan`, `diajukan_*` terisi, tanpa job, super admin dikabari) | `PemisahanWewenangPersetujuanTest` (2 kasus panel) |
| B03 | Migrasi additive `raw_measurements.verified_by` + `verified_at`; `measurements/verify` mencatat pelaku & waktu, tertulis di audit sesi, ditolak sesudah sesi diputus | `PemisahanWewenangPersetujuanTest::test_verifikasi_mencatat_pelaku_dan_ditolak_sesudah_disetujui` |
| `sahkan` | Mode peringatan + `abaikan_peringatan` dicabut; temuan = **422**. Pengesah yang mengoreksi atau mengonfirmasi pindai juga ditahan | `GerbangPengesahanTest::test_pemisahan_wewenang_memblokir_pengesahan_tanpa_pengecualian` |
| B08 (panel) | Tombol Tolak panel memeriksa ulang status di bawah lock, sama dengan `reject()` API | pola yang sama dengan `TolakSesiTidakMenimpaPersetujuanTest`; belum ada test Livewire khusus |

Aplikasi lab: `422` tanpa `butuh_konfirmasi` tampil sebagai pesan biasa. Dialog
"lanjutkan walau ada peringatan" di layar pengesahan jadi tidak terpakai (dirapikan di repo
mobile, bukan blocker — gerbang masih mati di produksi).

### 43.2 Yang sengaja BELUM

- Masa berlaku token Sanctum — menunggu K-30-16.
- B05/B07 tata kelola akun & soft delete — menunggu K-30-04.
- B16 viewer di app — menunggu K-30-05. B13 apk pelanggan: izin `INTERNET` dikerjakan di
  repo `sidik-pelanggan-mobile`; kunci rilis & Firebase menunggu K-30-10.
- B12: penyaring memuat semua paket lab yang lolos penyaring lain. Papan Pantau (F11)
  butuh jalur hitung per tahap yang tidak memuat semuanya.

### 43.3 Simulasi lab sibuk & kiriman serentak (2 Okt 2026)

Permintaan pemilik: "data dummy kayak orang beneran yang lagi make … pas dikirim di saat
berbarengan gimana reaksinya". Dijalankan di DB tes lokal, **bukan produksi** — data dummy di
produksi pernah memakan nomor sertifikat resmi (18 Sep).

- `tests/Simulasi/SimulasiLabSerentakTest.php` menyiapkan `asmo_db_test`, 13 orang fiktif, 20
  alat pH, lalu menyalakan 4 server + 1 pekerja antrean (meniru FrankenPHP + `entrypoint.sh`).
  Di luar `tests/Unit`/`tests/Feature`, jadi tidak ikut CI. Jalankan:
  `.\jalankan-test-mysql.ps1 tests/Simulasi/SimulasiLabSerentakTest.php` (±4–5 menit).
- `docs/skrip/simulasi-lab-serentak.py` berisi 12 skenario (login pagi, satu WiFi, 10 kiriman
  di detik yang sama, kirim dobel, pemisahan wewenang, viewer, rebutan approve, approve lawan
  tolak, approve massal + baca, terbit sertifikat, QR + PDF), lalu test mengadu invarian DB.

**Bug yang ketemu & ditutup:** 5 dari 10 kiriman serentak dapat **500 `1213 Deadlock`** di
`nomorSesiBerikutnya()` — `SELECT … ORDER BY DESC LIMIT 1 FOR UPDATE` mengambil gap lock yang
dipegang dua transaksi sekaligus. Kirim dobel ber-`client_request_id` sama juga kena. Data tidak
hilang (kirim ulang berhasil, tidak ada sesi kembar), tapi teknisi melihat error. Perbaikan: kunci
baris organisasi dulu. Sesudahnya 12/12 skenario lulus, 10/10 kiriman serentak tersimpan.

**Yang aman sejak awal:** rebutan approve (satu 200, satu 409), approve lawan tolak (satu
menang, status konsisten), sertifikat dobel nol, nomor sertifikat unik tanpa celah.

**Batas login — DIPUTUSKAN 3 Okt 2026: per akun + IP.** Dulu 10/menit **per IP**, jadi dari
satu WiFi kantor orang ke-11 dan ke-12 dalam semenit ditolak 429 walau sandinya benar. Sekarang
kuncinya `login|<identifier huruf kecil>|<ip>`: 12 orang satu WiFi lolos semua, satu akun tetap
10 percobaan/menit per IP. Yang sengaja dilepas: password spraying satu IP ke banyak akun (10 per
akun, bukan 10 total) — diterima karena akun internal cuma belasan. Login pelanggan
(`pelanggan-masuk`) TIDAK diubah: angkanya dari NFR-02. Dijaga `RateLimitTest` (2 test baru,
merah di kode lama) dan simulasi S1b.

**Lanjutan 3 Okt — penomoran pelanggan & order ikut ditutup.** Simulasi ditambah S11 (8
pelanggan mengirim permintaan di detik yang sama) dan S12 (admin menerima 8 permintaan sambil
mencatat 6 order di meja depan, bersamaan), dengan `FITUR_PELANGGAN=true` di proses anak. Sebelum
perbaikan: **5/8 permintaan dan 3/14 terima+order dapat 500 `1213 Deadlock`** — pola yang sama
persis. `PenomoranOrder` juga dipakai `OrderController::store` (meja penerimaan), jadi celah `ORD/`
berlaku di produksi walau fitur pelanggan mati. Perbaikan: satu pintu
`Organization::kunciUntukPenomoran()` dipanggil ketiga penomoran (`KAL/`, `PMT/`, `ORD/`).
Sesudahnya **14/14 skenario lulus**, nomor PMT/ORD/CAL unik tanpa celah.

**Dua keanehan run simulasi — TERJELASKAN 3 Okt, keduanya bukan bug aplikasi.**

- *Run 2 Okt 20:48 yang "menggantung >1 jam" tanpa jejak di `laravel.log`:* laptop kerja masuk
  Modern Standby 31 detik sesudah `fixture.json` ditulis (log event Windows, `Kernel-Power` 506
  "Idle Timeout"), lalu bangun 23:09:47 — detik yang sama dengan job-nya dibunuh batas waktu.
  Selama standby server PHP, pekerja, dan Python beku. Run ulang 3 Okt dengan penahan standby:
  14/14 lulus dalam 3 menit 38 detik. Pembungkus lokal `jalankan-test-mysql.ps1` sekarang menahan
  standby selama test jalan. Keluaran yang ditulis selagi jalan (`keluaran.txt`) dan batas waktu
  yang lebih pendek (90 detik per request, 20 menit total) tetap dipertahankan.
- *Run 2 Okt 20:41 yang menghitung 13 sesi dari 12 kiriman `201`:* alat ukurnya yang bocor.
  Batas "baru" waktu itu `created_at >= now()->subSecond()` yang dihitung sesudah fixture, dan
  fixture selesai dalam 1–2 detik (`BCRYPT_ROUNDS=4`), jadi sesi `DEMO-*` terakhir dari seeder
  (`menunggu_approval`, persis status baris ke-13) bisa ikut terhitung. Dibuktikan lewat eliminasi,
  bukan dilihat langsung — DB tesnya sudah tertimpa run berikutnya: run itu mengirim tepat 14
  `POST /calibrations` (12 × `201`, 2 jawaban ulang `200`), `store()` satu-satunya jalur yang
  membuat sesi, ke-12 id-nya tercatat, dan id 64 yang kosong adalah id yang termakan kiriman
  dobel S3 yang ditolak unique index `(organization_id, client_request_id)` (celah yang sama
  muncul di tiap run sesudah kunci nomor sesi). Sekarang batasnya **id terbesar sesudah
  fixture**, dan `sesi_tak_dikenal` dijadikan **pelanggaran** — tiap baris di situ temuan
  sungguhan.

## §44 — Revisi lapangan Anak Timbangan, berlaku ke semua lembar kerja — 5 Okt 2026

Pemilik mencoba kalibrasi Anak Timbangan di lokasi dan mengirim delapan revisi.
Semuanya diminta berlaku ke **semua** lembar kerja. Malam itu yang dikerjakan
adalah yang menahan pekerjaan lapangan Anak Timbangan. Sisanya PRD di bawah ini.

| # | Permintaan | Status 5 Okt malam |
|---|---|---|
| 0 | Baris tabel kurang (kertas 10, set 15 keping) → bisa tambah baris/tabel | **Anak Timbangan & TIDS SELESAI di HP** (mobile#191): tombol Tambah baris di tabel bernominal-ketik; draft >10 keping pulih. Lembar bertitik cetak (pH dll.) dan "tambah tabel" belum |
| 1 | Tanda bintang (`20*`) bisa diketik dari HP mana pun | **Anak Timbangan SELESAI** (#219 + mobile#192): kotak teks No. Identitas per keping, keyboard biasa. Alat lain: belum ada kebutuhan konkret |
| 2 | "Standard Used" (centang neraca) dan dropdown "Neraca yang dipakai" ganda → gabung, tampilkan batas (maks/res), bisa tambah kalau tidak ada | **BELUM**. Rencana: neraca diturunkan dari centang standar lewat nomor seri (`TabelStandarAnakTimbangan` punya `no_seri`), dropdown dihapus, label centang memuat maks/res. Lalu sapu lembar lain yang punya pola ganda yang sama |
| 3 | Jumlah pengulangan bisa 1–10, hasil olah data harus konsisten | **BELUM — butuh keputusan metode.** Di beberapa alat jumlah ulangan masuk budget (Type A, `n` di pembagi, `veff`); mengubahnya mengubah U95. Per alat harus diputuskan lab apakah n bebas atau terkunci IK. Pertanyaan lab baru |
| 4 | Nomor seri per keping/per baris, satu lembar banyak seri | **Anak Timbangan SELESAI** (#219 + mobile#192): `measurements[].no_identitas` → `spesifikasi_alat.anak_timbangan.identitas[titik_ke]`. Alat lain: belum |
| 5 | Draft dibuka ulang: tidak boleh ada angka berubah | **SELESAI** (mobile#191): akar masalahnya `IsianTeknisi.fromJson` meratakan blok `spesifikasi_alat` BERSARANG jadi satu teks. Berlaku ke semua alat yang bloknya bersarang. Tabel yang disimpan ke `spesifikasi_alat` (bukan `measurements`) belum dicek pulang-pergi |
| 6 | UI mengikuti kertas — tabel berpasangan per nomor, bukan gulir naik-turun | **Anak Timbangan SELESAI** (#219 + mobile#192): `tampilan: kartu_per_baris`, cuma tampilan. Flowmeter (set point × 20"/40"/60"), Thermohygro (STD/UUT suhu & RH), Timbangan (Scale Obs./Accuracy z-m-m') belum; masing-masing perlu dibandingkan ke PDF formulirnya |
| 7 | Kapasitas alat: bisa beberapa tabel, satuan custom per lembar | **BELUM — perlu diperjelas**: maksudnya multi-rentang (satu alat dua kapasitas/resolusi) atau beberapa alat dalam satu lembar? Di produksi kotak "Kapasitas Alat" Anak Timbangan diisi teks bebas (`1-500`, `1000,500,200,50`) |
| 8 | Cek ulang olah data semua alat | Bukti terakhir: CI #218 menjalankan suite SQLite penuh (hijau); suite MySQL penuh terakhir 4 Okt (`4c0de53`, 5218/5218). Belum diulang untuk #218/#219 |

**Temuan data nyata yang ikut terbawa (5 Okt):**

- PR #218: koma desimal di kondisi ruangan Anak Timbangan dulu terbaca kosong, sehingga semua keping ditolak.
- PR #218: nominal salah satuan (keping 20 g ditulis `20000`) dulu terhitung mulus sebagai keping 20 kg. Sekarang dua penjaga menolaknya: kapasitas neraca terpilih, dan bacaan standar yang menyimpang lebih dari separuh nominal.
- Tabel densitas master tidak punya baris untuk:

  | Kelas | Nominal yang kosong |
  |---|---|
  | E1 | semua |
  | M3 | semua |
  | M2 | 0,001–50 g |
  | M1 | 0,001–0,5 g |
  | F2 | 0,001–0,1 g |
  | F1 | 0,001–0,05 g |
  | E2 | 0,001; 0,002; 0,005; 0,02 g |

  Ini **pertanyaan lab**, tidak boleh diisi dari pengetahuan umum OIML.

**Koreksi pemilik 6 Okt 2026 (dini hari), dikerjakan:**
- **Bintang ikut NOMINAL**, bukan kotak samping: tombol ★ di kotak Nominal AT (`20*`), dikirim
  sebagai `measurements[].bintang` → `spesifikasi_alat.anak_timbangan.bintang[titik_ke]`. Aturan
  keping kembar diganti: yang ditolak cuma keping bernominal sama yang tidak bisa dibedakan (tanpa
  bintang maupun No. Seri yang berbeda). Keputusan pemilik — menggantikan "kembar wajib No.
  Identitas" (pertanyaan lab §11).
- **Kotak samping = "No. Seri keping"** (bukan "No. Seri", label itu milik No. Seri alat).
- **Kapasitas Alat = rentang**: `kapasitas_min_g` (dari) + `kapasitas_g` (sampai).
- **#2 untuk Anak Timbangan SELESAI**: dropdown "Timbangan yang Dipakai" dihapus; neraca diturunkan
  dari centang "Standard yang Digunakan" lewat nomor seri (`TabelStandarAnakTimbangan::
  timbanganDariSeri`), label centang memuat maks/res, dan centang LEBIH DARI SATU neraca ditolak 422
  (pola Enclosure #216).
- Label kartu persis kertas: "Nominal AT", baris "Standard / UUT / UUT / Standard".
- **Belum**: sertifikat Anak Timbangan masih tabel generik — No. Seri keping, bintang, kelas, dan
  rentang kapasitas belum tercetak di PDF (audit 6 Okt). Dua kotak TH ("TH Used" + "Environmental
  Meter Used") masih dobel.

**6 Okt 2026 (siang) — audit 41 PDF lembar kerja, gelombang pertama:**
- **Ganti jumlah pengulangan tidak lagi mengosongkan lembar** (mobile#194, laporan lapangan):
  formulir dipasang ber-`key` jumlah pengulangan, jadi tiap ganti = State baru.
- **Kolom di kotak Standard Used tidak pernah tergambar di HP** (mobile#194). Kolom yang hilang:
  `gaya.standar`, kapasitas, resolusi, dan suhu standar (UTM/Load Cell/Proving Ring);
  `tekanan.varian`, media, dan tinggi (Pressure/Vacuum/Differential); `tipe_sensor` TIDS;
  `piston.timbangan`; dan `sieve.standar_dipakai`. Sesi gaya dari HP tertahan seluruh titiknya.
- **Tabel Preload Test UTM/Load Cell/Proving Ring crash** (`Null check operator`), lalu tampil
  sebagai kotak abu-abu di HP rilis (mobile#194). Kini dijaga `semua_lembar_tergambar_tanpa_error_test`,
  yang menggambar ke-48 lembar.
- **#2 menyebar ke Gaya & Piston**: dropdown "Load Cell Standar" dan "Timbangan" dicabut. Nilainya
  lahir dari centang Standard Used (`CalibrationProfile::kolomDariCentang()`), dan dua centang
  ditolak 422. Dropdown TIDS "Sensor Standard (lama)" dicabut (cadangan baca tetap).
- **Belum (butuh keputusan, bukan kode)**:
  - Tekanan `varian` vs centang: kotak tinggi SPMK bergantung pada `varian`.
  - Sieve `standar_dipakai`: caliper dan mikroskop bisa sama-sama dipakai?
  - Thermocouple `tipe_sensor` vs centang PRT/TC: dua sensor tercentang = ambigu.
  - Autoclave `uut_setting` vs baris Indikator Pressure.
  - TITS: tabel Before tidak dihitung.
  - Profil TDS 0540 belum ada.

  Rincian per lembar: laporan audit G1–G6 (scratchpad sesi, belum masuk repo).

**6 Okt 2026 (siang, gelombang kedua):**
- **Tata letak kartu per set point** (#6) diperluas ke Tekanan (UP | DOWN), UTM/Load Cell
  (0/90/180/270°), Proving Ring (UP | DOWN), dan Thermohygro (Standard | UUT):
  `tampilan: kartu_per_baris` + `kartu_sejajar`. Di layar lebar (tablet/Windows) berdampingan
  seperti satu baris kertas; di HP bertumpuk. Bintang hanya Anak Timbangan (`nominal_berbintang`).
- **Thermohygro: titik suhu dulu ikut menimpa titik %RH** (satu daftar titik kustom untuk seluruh
  lembar). Sekarang daftar titiknya per bagian — mobile.
- **Kapasitas Alat Anak Timbangan satu baris** (`[dari] g [sampai] g`). Beberapa rentang sekaligus
  ("bisa lebih dari satu") **menunggu bentuk dari pemilik**.
- **Sertifikat pas satu halaman** (aturan pemilik): Anak Timbangan diukur 15/30/40 keping muat,
  45 meluap. HP berhenti di 40 baris. Dijaga `AnakTimbanganSertifikatSatuHalamanTest`.
- **Dobel yang belum digabung, butuh keputusan**:
  - "Environmental Meter Used" (`thermohygro_standard_id`) vs "TH Used" (`meter_lingkungan`) di
    Anak Timbangan. Kertas cuma punya "TH Used". Tabel koreksi meter master hanya punya
    Thermobarometer, jadi pemetaan dari daftar TH master belum terbukti.
- **TITS**: tabel Before Adjustment **dilipat** secara bawaan (keputusan pemilik 6 Okt 2026), tidak
  dihapus; pemilih standar per titik pindah ke tabel After. Penanda server `terlipat`.
- **Timbangan Accuracy per blok nominal**: master MENGHITUNG per titik beban (`INPUT DATA!S37`,
  `PERHITUNGAN FC!B50:K86`, `PERHITUNGAN U95% - Correction` POINT 1–11); app sudah per titik. Tata
  letaknya menyusul + paritas penjaga-angka (syarat pemilik).
- **Pertanyaan lab baru**: `pertanyaan-lab-anak-timbangan.md` §24 (rentang kapasitas), §25 (TH Used vs
  Environmental Meter Used), §26 (kolom sertifikat AT & huruf set besar).
- **Antrian sesudah revisi lembar kerja selesai** (permintaan pemilik): riwayat penolakan lembar kerja
  (alasan lama ada di `audit_logs` tapi belum ada layarnya), test penjaga jejak tolak, `revisi_field`
  di panel, batas panjang `catatan_revisi`. → Tiga yang pertama dan batas panjang dikerjakan di §45;
  `revisi_field` di panel masih menunggu.

## §45 — Riwayat persetujuan sesi (riwayat penolakan lembar kerja) — 6–7 Okt 2026

**Masalah.** Sesi cuma menyimpan alasan tolak TERAKHIR (`catatan_revisi`); penolakan kedua
menimpanya. Alasan lama sebetulnya tidak hilang — trait `Diaudit` mencatat tiap `update()` ke
`audit_logs` — tapi tidak ada layar yang membacanya, dan tidak ada test yang menjaga jejaknya.

**Keputusan pemilik (6 Okt 2026):** hanya admin & super admin yang boleh melihat; panel dapat
tombol "Riwayat persetujuan" baca-saja.

**Yang dibangun:**
- `App\Support\RiwayatPersetujuanSesi` — memutar ulang baris audit sesi jadi daftar peristiwa
  (`diajukan`, `ditolak`, `diajukan_ulang`, `menunggu_pengesahan`, `disetujui`,
  `kembali_ke_draft`), lengkap dengan pelaku (nama saja), waktu, alasan, dan kolom yang ditandai.
  Diputar ulang, bukan dibaca per baris: penolakan dengan alasan yang kebetulan sama tidak membawa
  `catatan_revisi` di `new_data`. Tanpa tabel baru — satu sumber untuk satu kebenaran.
- `GET /api/calibrations/{calibration}/riwayat-persetujuan` (grup `role:admin`; super admin lewat
  `lolosBacaSuperAdmin`; lab lain 404). Kontrak di `docs/kontrak-api.md`.
- Panel: aksi "Riwayat persetujuan" (modal baca-saja) di tabel sesi.
- `catatan_revisi` dibatasi 5–2000 karakter, sama di API dan panel.
- Mobile (#198): kartu "Riwayat persetujuan" di detail sesi, khusus admin & super admin; dimuat
  saat dibuka, dan diambil ulang sesudah setuju/tolak dari aplikasi.

**Dijaga:** `RiwayatPersetujuanSesiTest` (7 kasus — termasuk alasan kembar, sesi lahir sebagai
draft, tolak lewat panel, akses per peran, super admin lab lain 404) dan satu kasus baru di
`BatasAntarLabTest`. Mobile: `riwayat_persetujuan_test.dart`.

**Status:** API PR #224, mobile PR #198. **Belum:** menandai `revisi_field` dari panel.

## §46 — Anak Timbangan dari kertas lapangan: satuan g/kg, beberapa neraca, satu pembacaan — 7 Okt 2026

**Asal.** Pemilik mengirim foto tiga lembar kertas Anak Timbangan (kalibrasi 5 Okt) dan
meminta ketiganya jadi sertifikat. Tiga hal di kertas tidak bisa dimasukkan:

1. **Bacaan dalam kg.** Keping 20 kg & 10 kg (M2) ditimbang di neraca Mettler 30 kg yang
   menunjukkan kg. Sesi produksi KAL/2026/10/0001 menulis nominal `20000` di samping bacaan
   `20,0018`, dan seluruh kepingnya ditolak.
2. **Tiga neraca dicentang** (set F2 1 g–500 g). Server dulu menolak "centang SATU neraca".
3. **Satu kotak pembacaan per baris.** Aplikasi meminta tiga (kertas Rev.0 lama).

**Keputusan pemilik (7 Okt 2026):** satuan bisa dipilih kg atau gram dan sistem menyesuaikan
sendiri; neraca menyesuaikan kondisi lapangan; pengulangan satu kali. Pengesahan tetap oleh
Pak Alex sendiri — Claude mengisi sebagai teknisi SDK-0005 atas izin pemilik, tidak login
sebagai orang lain.

**Yang dibangun:** lihat `docs/perintah-frontend-anak-timbangan.md` §5a. Ringkasnya:
- satuan `g`/`kg`, dikonversi di tempat pakai (pola Height Gauge);
- sertifikat sesi kg dicetak kg;
- tiap keping memakai neraca tercentang terkecil yang sanggup, tercatat di jejak audit;
- `jumlah_pengulangan` 1.

**Angka:** sesi gram satu neraca tidak bergeser (`AnakTimbanganMasterTest` tetap hijau). Lembar
kg = lembar gram yang sama persis (`test_satuan_kg_terhitung_sama_dengan_gram`).

**Masih tertahan (7 Okt):** lembar M3 (KAL/2026/10/0002) menunggu densitas M3 dari lab
(`pertanyaan-lab-anak-timbangan.md` §27). Aturan neraca per keping ditanyakan di §28.

**Hasil 8 Okt 2026 — TERBIT.** M3 memakai densitas asumsi OIML R111-1 Tabel B.7 (7100 kg/m³, §27).
Koreksi apung disamakan dengan workbook lab, dan workbook Pak Rohman dijadikan acuan (keputusan
pemilik, lihat "Keputusan pemilik 8 Okt 2026" di `pertanyaan-lab-anak-timbangan.md`). Sertifikat
yang berlaku:

| Lembar | Sesi | Sertifikat |
|---|---|---|
| F2 1 g – 500 g, tiga neraca | KAL/2026/10/0009 | CAL/2026/10/0009 — sama dengan workbook hal 1–3, 12/12 keping |
| M2 20/10 kg, satuan kg | KAL/2026/10/0010 | CAL/2026/10/0008 |
| M3 1000–50 g | KAL/2026/10/0011 | CAL/2026/10/0007 |

CAL/2026/10/0001–0006 adalah terbitan sebelumnya (format atau cara hitung lama). Semuanya
dibatalkan lewat aplikasi oleh admin, bukan dihapus. Ketiganya dicetak satu halaman, U95 per
keping, 5 desimal, tanpa logo KAN (AT tidak ada di LK-285-IDN). Pertanyaan kelas standar E2/F1
untuk set F2: §29.

## §47 — Sembunyikan sesi dari layar Riwayat (per akun) — 8 Okt 2026

**Keputusan pemilik (8 Okt 2026):** tiap akun boleh menyembunyikan sesi dari daftar Riwayat-nya
sendiri. Ini HANYA preferensi tampilan — sesi, pembacaan, sertifikat, dan audit tidak dihapus atau
diubah, dan akun lain (mis. admin) tetap melihat sesinya.

**Yang dibangun:**
- Tabel baru `riwayat_tersembunyi` (`user_id`, `calibration_session_id`, UNIQUE berdua, cascade) —
  additive, nol kolom baru di `calibration_sessions`. Relasi `CalibrationSession::penyembunyi()`.
- `POST`/`DELETE /api/calibrations/{calibration}/sembunyikan`, grup yang sama dengan
  `GET /calibrations` (`role:admin,teknisi,viewer`), throttle `riwayat-sembunyikan` 60/menit per
  akun. Idempoten. Penjaganya `pastikanBolehLihat` yang sama dengan detail sesi: lab lain 404,
  teknisi cuma sesinya sendiri (404). Super admin 403 (jalur bacanya cuma GET).
- `GET /api/calibrations` membawa `tersembunyi` per item untuk akun yang login (satu subquery
  `withExists`, bukan per baris). Daftarnya tidak disaring — HP yang menyaring. Kontrak di
  `docs/kontrak-api.md` §4 "Riwayat".

**Dijaga:** `RiwayatSembunyikanTest` (12 kasus — tanda per akun, tampilkan lagi, idempoten,
jumlah baris sesi/pembacaan/sertifikat/audit tidak berubah, teknisi lain & lab lain 404, viewer &
admin boleh, super admin 403, satu query untuk tanda, throttle terdaftar).

**Status:** **TERKIRIM 8 Okt 2026.** API `abdc80a` (PR #228) dan HP v1.0.684 (PR #200: kolom
pencarian, lencana status sertifikat, sembunyikan + Urungkan, chip "Tampilkan yang disembunyikan").

**Celah yang diketahui:** lencana memakai status sertifikat ASLI (relasi `certificate` menyaring
`revision_of`). Sertifikat yang sudah punya revisi `-Rn` tetap tampil hijau "Terbit", padahal
dokumennya sudah digantikan. Perbaikannya butuh API dan HP bersamaan
(`Certificate::labelDokumen()` sudah punya status `digantikan`), dan belum dikerjakan.

## §49 — Labu Ukur & Pipet Volume ikut workbook lab Rev.7 — 8 Okt 2026

Nomor §48 sudah dipakai Studio Data Acuan (branch `feat/studio-data-acuan`), jadi § ini §49.

**Asal.** Dua audit paritas (8 Okt 2026) mengadu server ke tujuh workbook lab template Fixed
`SIDIK-IK-CAL-0510_Rev.7`: Labu Ukur LU-200/250/500-1 dan "Pipet Ukur" PV 0,5/2/3/4-1-26, yang
sebenarnya Pipet Volume (`INPUT DATA!E6 = 5`, CMC `CMC_pipetvolume`). Lima selisih ditemukan
(A–E di bawah).

**Keputusan pemilik (8 Okt 2026):** workbook lab adalah acuan, sama seperti Anak Timbangan (§46).
Server disesuaikan; kejanggalan workbook ditiru lalu diangkat sebagai pertanyaan lab bernomor.
Butir D diputuskan pemilik 8 Okt 2026 (keputusan terakhir, menggantikan `ukur`): **angka ikut
workbook (`master`, 25,5 °C) + peringatan bila suhu terukur menggeser angka cetak**.

**Yang dibangun** (hanya `LabuUkurProfile` dan `PipetVolumeProfile`, lewat
`parameterHitung()` → `VolumetricGlasswareCalculator::parameterRev7()`; konstanta bersama dan
profil Volumetric lain tidak digeser):
- **A.** Budget tujuh komponen (`PERHITUNGAN U95%!I36:I42`), tanpa "Repeated measurements".
  `type_a` = 0. U dengan keterulangan tetap tercatat di jejak sesi
  (`volumetric_rev7_keterulangan_tidak_masuk_budget`).
- **B.** ρ anak timbangan 8 (`PERHITUNGAN!H58`), bukan 7,95.
- **C.** γ kelas A 10·10⁻⁶ (`PERHITUNGAN!H59`), bukan 9,9·10⁻⁶.
- **D.** Sakelar `SUHU_DENSITAS_AIR_REV7`: `master` meniru `PERHITUNGAN!H40`/`J40` (angka mati
  25,5 °C untuk ρ air ulangan 1 & 2); `ukur` memakai suhu terkoreksi tiap ulangan. **Keputusan
  pemilik: `master`** — `ukur` tetap dihitung dan tercatat; validator memberi PERINGATAN
  `volumetric_suhu_25_5_menggeser_cetak` kalau angka cetak V20/Correction kedua cara berbeda
  (di ketujuh workbook hanya LU-500). Cara yang tidak dipakai tetap dihitung dan tercatat
  (`volumetric_rev7_suhu_densitas_air`, berisi V20 dan U cara lainnya). Pada LU-500 angka cetak
  V20 berbeda antar cara (500,24 lawan 500,25 mL).
- **E.** Desimal cetak: Labu Ukur 2 / U95 3, k tetap bulat. Pipet Volume ikut workbook PER
  NOMINAL (`desimalSertifikatTitik()`, dibaca layar HP & sertifikat): 0,5→3, 2→2, 3→3, 4→4, lain
  3; U95 4.
- Pembanding K4 (`volumetric_veff_dibagi_jumlah`) tidak muncul lagi untuk kedua profil: di Rev.7
  `K43` adalah baris SUM.

Jalur simpan, `CalibrationValidator`, dan `kalibrasi:hitung-ulang` semuanya lewat
`hitungPerGrup()`, jadi memakai parameter yang sama.

**Pertanyaan lab baru:** `docs/pertanyaan-lab-volumetric.md` no. 14–21 (H40/J40 25,5; `O35`
tanpa `M39`; enam lawan tiga suhu; status neraca selalu VALID; Yokogawa lewat jatuh tempo
12 Agu 2026 dipakai 6 Okt 2026; berkas "Pipet Ukur" berisi Pipet Volume; keterulangan hilang dari
budget; desimal PV). No. 3 (Rev.7 lawan Rev.6) dan no. 8 (`C17` Fujitsu membaca `AE20`) masih
berlaku di Rev.7.

**Dijaga:** `VolumetrikRev7WorkbookTest` (ketujuh workbook × dua cabang sakelar: V20, deviasi,
tujuh u·c, u_c, ν_eff, k, U, U cetak dengan CMC, toleransi 1e-9 relatif; cabang `master` sama
dengan cache Excel, selisih terbesar 5,5·10⁻¹³ di k) dan `VolumetricGlasswareSesiTest`
(LU-200 dari payload HP sampai validator & hitung ulang). Ekspektasi Pipet Volume lama di test
itu diperbarui ke Rev.7 (V20 +8,7·10⁻⁷ mL; catatan K4 diganti dua catatan Rev.7).

**Status:** PR terbuka, belum di-merge. Gate MySQL penuh belum dijalankan. Sesi Labu Ukur/Pipet
Volume yang sudah tersimpan sebelum perubahan ini bisa memunculkan `hitung_ulang_beda` di
validator sampai dihitung ulang.

### §49 tahap 1 — alur, standar, dan isi sertifikat (8 Okt 2026)

Simulasi ujung ke ujung atas ketujuh workbook (angka cetak sudah sama) menemukan celah ALUR.
Pemilik memutuskan semuanya diperbaiki; deploy dua tahap — tahap 1 di bawah, tahap 2 (enam
bacaan suhu air, `INPUT DATA!H39:M39`) menyusul di branch terpisah.

| # | Celah | Perbaikan |
|---|---|---|
| 1.1 | Tiap sesi Volumetric dari HP memunculkan `standar_titik_hilang` palsu; hitung ulang validator DILEWATI (7/7) | Validator tidak menuntut standar per titik untuk keluarga Volumetric (rumusnya tidak membacanya — pola Anak Timbangan). Labu Ukur & PV: `standard_id` sesi diturunkan dari neraca blok (`standarSesiDariSpesifikasi()`) |
| 1.2 | Sesi tersimpan 201 dengan nol hitungan tanpa alasan (mis. kemampuan "Pipet Ukur" satu titik) | `meta.belum_dihitung` di jawaban `store`/`update` (bentuk preview), dan peringatan validator `volumetric_titik_belum_dihitung` berisi alasan asli dari `hitungPerGrup()` |
| 1.3 | Teks basi "menunggu keputusan" & "Delapan komponen" | Diperbarui ke keputusan terakhir (angka ikut workbook + peringatan pergeseran); bentuk lembar Labu Ukur/PV menulis "Tujuh komponen" + sumber workbook Rev.7 |
| D' | Keputusan terakhir: angka ikut workbook | Sakelar bawaan `master`; peringatan `volumetric_suhu_25_5_menggeser_cetak` (PERINGATAN) kalau angka cetak V20/Correction `master` ≠ `ukur`. Muncul di LU-500 (500,24 lawan 500,25) — diinginkan |
| E' | Desimal PV per nominal | `PipetVolumeProfile::desimalSertifikatTitik()`: 0,5→3, 2→2, 3→3, 4→4, lain 3 |
| 2.1 | Neraca Fujitsu tidak bisa dicentang | Usage Check Rev.7 = `DATABASE!V19:V22`: Excellent, Mettler, **Fujitsu**, Termometer & Sensor Std. Satu neraca tercentang menimpa "Balance Used"; dua → 422 (pola Piston/Gaya) |
| 2.2 | Thermobarometer Lutron tidak ada di pilihan | Ditambahkan (Labu Ukur & PV) |
| 2.3 | Termometer standar tidak tertaut | Yokogawa "Termometer & Sensor Std." + PRT Pt-100 diturunkan dari master standar lab tiap sesi diperiksa/diterbitkan (`standarTambahanSesi()`); U95-nya tetap dari tabel metode |
| 2.4 | Masa berlaku dibandingkan dengan HARI INI saja | `standar_kadaluarsa` (ERROR, pola semua alat) kini juga menyala kalau standar sudah lewat pada TANGGAL KALIBRASI. Aturan "lewat hari ini" tetap. Labu Ukur & PV ikut memeriksa termometer, sensor, thermohygro, dan standar tercentang |
| 3 | Isi sertifikat beda dari sheet `SERTIFIKAT` | Standard Used = neraca + Termometer & Sensor Std.; Env. Condition `T: 20,9°C ± 1,2°C — %RH: 49% ± 3,2% — P: 1001 hPa ± 2,0 hPa`; baris atas tabel `Class/Permitted Error : A/±0,15 ml — Suhu Dasar Volume : 20 °C`; nominal dengan nol di belakang (`200,00`, `0,500`). Hanya Labu Ukur & PV |

**Akibat yang perlu diketahui sebelum deploy:** di workbook, "Termometer & Sensor Std." jatuh
tempo 12 Agu 2026, lebih awal dari tanggal kalibrasi ketujuh workbook (6 Okt 2026). Kalau master
standar produksi mencatat tanggal yang sama, sesi seperti itu sekarang DITAHAN
(`standar_kadaluarsa`, ERROR) sampai sertifikat Yokogawa yang baru dicatat. Itu sengaja
(pertanyaan lab 18). Isi master produksi BELUM diperiksa (tidak ada akses baca DB di pekerjaan ini).

**Pertanyaan lab baru:** no. 22 (tekanan dicetak tanpa koreksi thermobarometer — ditiru).

**Dijaga:** `VolumetrikRev7AlurTest` (19 test) dan `VolumetrikRev7WorkbookTest` (bawaan `master`
sama dengan cache workbook sampai angka cetak `N21`/`S21`/`Q22` ketujuh berkas).

### §49 tahap 2 — enam bacaan suhu air (9 Okt 2026)

Workbook Rev.7 mencatat suhu air awal & akhir tiap ulangan (`INPUT DATA!H39:M39`, enam sel);
server sebelumnya tiga. Rantai `PERHITUNGAN!H35:P40` diperiksa ulang ke ketujuh workbook (rumus
sel identik di ketujuhnya) sebelum kode ditulis. Hanya `LabuUkurProfile` & `PipetVolumeProfile`
(lewat `parameterRev7()`); profil Volumetric lain tidak berubah perilaku.

| Bagian | Isi |
|---|---|
| Kontrak | `measurements[].vol_suhu` Labu Ukur & PV: **3 atau 6** kotak. 3 angka (HP berbentuk lembar lama ter-cache/offline, klien lama) = perilaku & angka lama persis. Enam kotak ditafsir per posisi: keenamnya = enam bacaan; **Awal saja** (1, 3, 5) = satu bacaan per ulangan, jalur tiga bacaan (nilai Akhir tidak dikarang); pola lain → titik tidak disimpan, alasan menyebut kotak yang kurang (`meta.belum_dihitung` pada simpan pertama; **422** pada `PUT` atas sesi yang sudah punya pembacaan — pembacaan lama utuh). Panjang lain → 422. Profil lain tetap `size:3` (6 → 422) |
| Bentuk lembar | Tabel `vol_suhu` Labu Ukur & PV: `pengulangan` 1..6 + `pengulangan_arah` `X1 Awal` … `X3 Akhir` — kunci yang sudah dibaca HP, jadi nol kode HP. `vol_kosong`/`vol_isi` tetap tiga |
| Hitung | Tiap bacaan dikoreksi sendiri (`H36:M39`); suhu ulangan = rata-rata awal & akhir terkoreksi (`L40`), ρ air dari suhu rata-rata itu (bukan rata-rata ρ); ulangan 1 & 2 tetap 25,5 °C (`master`) atau rata-rata awal/akhir-nya (`ukur`, tetap dihitung untuk peringatan pergeseran); tair = `N35` rata-rata keenamnya (`U95!J7`); rentang u suhu = `O35 − P35` = MAX lima bacaan pertama − MIN keenamnya |
| Kejanggalan ditiru | `O35 = MAX(H39:L39)` melewatkan `M39`. Dasar: keputusan pemilik 8 Okt 2026 (workbook lab acuan; kejanggalan ditiru lalu diangkat jadi pertanyaan lab volumetric no. 15), dengan pola "gabungkan" yang sama dengan 25,5 °C: dicatat per titik di `type_b_components` sebagai `volumetric_rev7_rentang_suhu_o35_tanpa_m39` (rentang & U yang dipakai, rentang & U bila `M39` ikut) **dan** PERINGATAN validator `volumetric_o35_menggeser_u_cetak` kalau angka CETAK U95 bila `M39` ikut berbeda. No. 16 diperbarui |
| Simpan / validator / hitung ulang | Baris `raw_measurements` `vol_suhu`, `sensor_ke` 1..6 (enam) atau 1..3 (satu per ulangan) — nol kolom baru. `CalibrationValidator` & `HitungUlangSesi` membaca lewat `VolumetricGlasswareMentah` yang sama; dibuktikan test |
| Draft lama tiga suhu | `GET /calibrations/{id}` menyajikan titik Labu Ukur/PV yang tersimpan dengan tiga suhu di `pembacaan_ke` 1, 3, 5 (X1/X2/X3 Awal) — pemulihan draft HP memakai `pembacaan_ke − 1`. Baris tersimpan tidak diubah; dikirim ulang tanpa diubah = tiga bacaan yang sama, angka identik |

Enam bacaan kembar (awal = akhir, isi ketujuh workbook) memberi angka **identik bit per bit**
dengan tiga bacaan, kedua cabang sakelar (`tair` dihitung sebagai rata-rata tiga suhu ulangan —
setara matematis dengan rata-rata keenamnya karena tiap ulangan tepat dua bacaan).

**Rekonsiliasi awal ≠ akhir:** diadu ke replika Python independen rumus workbook (tidak memakai
kode PHP; replika itu memulangkan cache Excel LU-250 & PV-2 dengan selisih ≤ 1,1·10⁻¹⁵ relatif
saat diberi suhu asli). LU-250 & PV-2, kedua cabang sakelar, suhu awal ≠ akhir dengan `M39`
tertinggi: N35, `O35 − P35`, u suhu, ρ air per ulangan, N45, V20, deviasi, tujuh u·c, u_c, ν_eff,
k, U, U cetak — V20 identik bit per bit, selisih terbesar 4,7·10⁻¹² relatif (di k); angka cetak
`N21`/`S21`/`Q22` sama persis.

**Dijaga:** `tests/Unit/VolumetrikEnamSuhuAirTest.php` (kembar = tiga, 7 workbook × 2 cabang;
rekonsiliasi replika; bentuk rantai sel; tafsir enam kotak; penolakan) dan
`tests/Feature/VolumetrikEnamSuhuAirTest.php` (HP → simpan → validator → hitung ulang; 422; Awal
saja = tiga bacaan; draft lama tiga suhu disajikan di kotak Awal lalu dikirim ulang identik; enam
kotak sebagian pada `POST` dan `PUT`; peringatan `volumetric_o35_menggeser_u_cetak` muncul & tidak
muncul; bentuk lembar).

**Ikut berubah:** rangka geometri OCR `database/ocr-templates/labu_ukur-v1.json` &
`pipet_volume-v1.json` digenerate ulang (`ocr:rangka-geometri --timpa`, SQLite in-memory ter-seed) —
hanya enam sel `vol_suhu`; keduanya tetap `terverifikasi: false` (lembar Volumetric memang tidak
lewat pindai). Dijaga `CetakLembarKerjaOcrTest`.

**Status:** PR #232 (`feat/volumetrik-enam-suhu-air`), putaran perbaikan 1 dari tinjauan (draft lama
tiga suhu, pesan `PUT`, peringatan O35, redaksi). Gate MySQL penuh belum dijalankan.
Fixture HP `contoh_lembar_kerja_volumetric_glassware.dart` digenerate ulang (ikut membawa drift
tahap 1 yang belum pernah digenerate).

## §50 — Desimal hasil = desimal resolusi pembacaan; Anak Timbangan ikut master per neraca — 14 Okt 2026

**Asal.** Pak Rohman (lewat pemilik): desimal hasil olah data = desimal input teknisi. Bukti workbook
(`_agents_workspace/studio-data-acuan/04-paritas-desimal.md`): "digit yang diketik" tidak didukung
master mana pun; yang terbukti = format kolom pembacaan, yaitu resolusi alat/neraca.

**Keputusan pemilik (14 Okt 2026)** — mengganti keputusan 7 Okt "lima desimal tetap":
1. Aturan umum: desimal HASIL = desimal resolusi alat/pembacaan, bukan digit yang diketik. Timpaan
   profil tetap berlaku di alat yang masternya memang beda (Spektro, Hydrometer, Volumetrik, dst.).
   Ini sudah perilaku `Organization::desimalSertifikat()` / `Angka::desimalDariResolusi()`; tidak ada
   kode alat lain yang diubah.
2. Anak Timbangan ikut master: Conventional Mass/koreksi = desimal resolusi neraca yang menimbang
   keping itu (Semi Micro 5, Analytical 4, Fujitsu 3, Excellent/Mettler 2; +3 di sesi kg); U95 =
   0,01 mg (5 desimal g / 8 kg); `k` 0 desimal. Sertifikat lama tidak berubah (desimal dibekukan di
   snapshot).

**Yang dibangun:**
- Hook bersama ber-konteks sesi: `CalibrationProfile::desimalSertifikatTitikSesi()`,
  `desimalU95TitikSesi()`, `desimalTitikSesi()`. Bawaannya memanggil hook per titik lama, jadi profil
  lain nol bergeser. Dipanggil `CertificateSnapshotBuilder` (dibekukan; PDF & Excel membaca snapshot),
  `CalibrationResource::petakanTitik()` (detail sesi + pratinjau), dan `PerhitunganBuilder`.
- `AnakTimbanganProfile` menurunkan neraca keping lewat `AnakTimbanganCalculator::pilihNeraca()` dan
  daftar neraca `neracaTercentang()` — fungsi yang sama yang dipakai menghitung, jadi neraca yang
  menentukan desimal pasti neraca yang menimbang. `desimalFaktorCakupan()` = 0.
- Nol kolom baru; nilai antara tetap presisi penuh.

**Bukti master:** format `SERTIFIKAT!I` = desimal resolusi neraca `INPUT DATA!AB20` di 27/27 baris
berdata nyata keempat workbook tanpa sandi (51/51 = format kolom pembacaan). U95 `0.00` mg 51/51,
`k` format `0`. Blok 4–5 F2 hal 1–3 (data sama di ketiga halaman) ditanyakan di
`pertanyaan-lab-anak-timbangan.md` §30, berikut pilihan kolom U95 g atau mg.

**Dijaga:** `AnakTimbanganDesimalPerBlokTest` (21 test: per blok 5/4/3, sesi kg, U95 mg dua desimal
termasuk setengah-tepat, k, alur HP → pratinjau → simpan → detail → perhitungan → snapshot → PDF →
Excel, snapshot lama tetap lima desimal).

**Ikut berubah:** konversi cetak sesi kg (`cetakDalamSatuanAlat`) membulatkan hasil bagi ke presisi
simpan gram (11 desimal kg) — tanpa itu U95 setengah-tepat (0,035 mg) tercetak `0,03` mg di sesi kg.

**Status:** DIKERJAKAN (branch `fix/desimal-anak-timbangan`). SQLite: `--filter=AnakTimbangan` 86/86,
24 kelas sertifikat/jalur bersama 234/234. MySQL `--filter=AnakTimbangan|Certificate|Sertifikat|Perhitungan|Snapshot`
529 test: 528 lulus + 1 gagal lama di main (`VolumetrikRev7AlurTest`, urutan kunci JSON MySQL — test
diperbaiki, MySQL 19/19). Paritas independen (penjaga-angka): COCOK 47 titik, 4 workbook.

## §51 — Super admin boleh semua aksi tulis, Order Number wajib sebelum disetujui — 15 Okt 2026

Nomor §50 sudah dipakai branch desimal Anak Timbangan (`feat/olah-data-isian-parsial`), jadi
§ ini §51. Kode keputusannya melanjutkan deret K-49 milik tabel keputusan Studio (§48 di branch
`feat/studio-*`, K-49-01..13).

### Keputusan pemilik proyek — jangan ditanya ulang

| Kode | Keputusan | Yang diturunkan |
|---|---|---|
| K-49-14 | **Super admin boleh SEMUA aksi tulis yang teknisi dan Master Data (admin) boleh, di organisasinya sendiri, dari aplikasi.** Pemilik, 15 Okt 2026. | Satu gerbang di middleware, bukan `super_admin` ditulis di puluhan `role:`. Tulis lintas organisasi TIDAK ikut dibuka. Panel Filament tetap baca saja — aplikasi jadi satu tempat. |
| K-30-03 (tetap) | Pemisahan wewenang memblokir tanpa pengecualian. | Sesi yang diisi, dikoreksi, atau dikonfirmasi pindainya oleh super admin wajib disetujui DAN disahkan orang lain. Tidak ada flag, peran, atau env pengecualian. |
| K-49-14 (Order Number) | **Order Number diisi Master Data atau super admin, tidak pernah teknisi.** Master Data bisa membuka lembar teknisi di form yang sama dan mengedit (koreksi = nilai lama + baru + alasan). | `approve()` menolak sesi tanpa Order Number. |

**Hubungan dengan §35 poin 3.** §35 meminta super admin "semua yang teknisi bisa + semua yang
Master Data bisa + lintas organisasi + edit sesudah terbit + kirim ke pelanggan". K-49-14
mengerjakan dua yang pertama untuk **suntingan sebelum persetujuan** (lembar `draft`,
`perlu_revisi`, `menunggu_approval`) termasuk kirim email/WhatsApp sertifikat. **Suntingan
sesudah terbit** tetap lewat rute revisi yang sudah ada (`POST /certificates/{c}/revisi`, §38) —
sekarang terbuka juga untuk super admin — bukan dengan membuka sesi `disetujui`. **Lintas
organisasi** di API tetap belum (AGENTS.md §Keadaan nyata `super_admin`).

### Yang dibangun

| Bagian | Perubahan | Berkas |
|---|---|---|
| Gerbang rute | `EnsureUserHasRole::lolosTulisSuperAdmin()`: super admin lolos tiap `role:` yang menerima `admin` atau `teknisi`, kecuali yang menyebut `pelanggan`. Aturan baca (`lolosBacaSuperAdmin`) tetap; keduanya disatukan `lolosSuperAdmin()` yang juga dipanggil `MatriksIzin`. | `app/Http/Middleware/EnsureUserHasRole.php`, `app/Services/MatriksIzin.php` |
| Hak admin di dalam controller | `User::punyaHakAdmin()` (admin ∥ super admin) menggantikan `isAdmin()` di cabang yang artinya "boleh aksi admin": ubah lembar orang lain & `menunggu_approval`, cabang koreksi (tercatat `CATATAN_KOREKSI_PEMBACAAN` atas nama super admin → ditangkap `PemisahanWewenang`), konfirmasi pindai, bentuk lembar kerja admin, field admin di `CalibrationRequest`/`AutoclaveStoreRequest`, find-or-create folder PT, `sumber` pelanggan/kemampuan. `isAdmin()` tetap ada dan tetap `false` untuk super admin — dipakai panel (`ImportExcel`). | `app/Models/User.php`, `CalibrationController`, `FolderController`, `CustomerController`, `KemampuanKalibrasiController`, dua FormRequest |
| Order Number wajib | `approve()` → **422** `kode: nomor_order_wajib` (+ `errors.nomor_order`) kalau `nomor_order` kosong/spasi, diperiksa sesudah pemisahan wewenang dan sebelum validator. Tombol Setujui panel menahan hal yang sama (notifikasi; panel tidak punya kotak isiannya, jadi pesannya menunjuk ke aplikasi). Satu penjaga: `CalibrationSession::nomorOrderKosong()`. | `CalibrationController::approve()`, `CalibrationSessionsTable`, `app/Models/CalibrationSession.php` |
| Panel | **Tidak berubah** untuk super admin: `HakTulisPanel` tetap menyembunyikan aksi tulis. Docblock-nya menulis alasannya. | `app/Filament/Concerns/HakTulisPanel.php` |

**Tidak ada migrasi, tidak ada kolom baru, `User::roles()` tidak berubah** (super admin tetap
tidak bisa dicetak lewat `Rule::in`, termasuk oleh super admin sendiri; akun super admin lain
tetap 404 di `/api/users`).

### Penjaga

- `SuperAdminSemuaAksiTest` (19): buat sesi (autoklaf & jalur umum, tercatat sebagai pengisi,
  Order Number tersimpan), `PUT` lembar teknisi + isi Order Number, `PATCH …/admin`, bentuk
  lembar kerja = bentuk admin, tolak, setujui sesi teknisi; super admin pengisi / pengoreksi /
  verifikator pindai **422 `pemisahan_wewenang`** di approve dan pengisi / pengoreksi di
  `sahkan`, admin atau super admin lain tetap bisa; approve tanpa Order Number **422
  `nomor_order_wajib`** (admin & super admin, termasuk spasi), panel menahan; teknisi tidak bisa
  mengisi Order Number (dibuang di `POST`/`PUT`, `PATCH …/admin` 403); retry & revisi sertifikat;
  lab lain **404**; rute `/pelanggan/v1` **403**; tidak bisa mencetak super admin.
- `SuperAdminAksesTest` (14) diperbarui: tiga kasus "tulis ditolak" dibalik (docblock-nya
  menyebut K-49-14), plus akun super admin lain tetap 404.
- Test lama yang menegaskan "super admin 403 di tulis" dibalik ke keputusan baru:
  `GerbangPengesahanTest` (super admin kini boleh menyetujui, tapi yang menyetujui tidak bisa
  mengesahkan sendiri → `pengesah_sama_dengan_pemeriksa`), `RevisiSertifikatTest`,
  `RiwayatSembunyikanTest`, `PermintaanKalibrasiLabTest`, `KoreksiFotoResiTest`,
  `FolderTiapPelangganTest`.
- Test yang menyetujui sesi kiriman teknisi/seeder kini mengisi Order Number dulu lewat
  `Tests\TestCase::denganOrderNumber()` (cuma mengisi yang kosong, tanpa jejak audit tambahan);
  factory sesi mendapat `nomor_order` bawaan. Seeder TIDAK diubah: sebelas seeder contoh yang
  menanam sesi `menunggu_approval` tanpa Order Number memang harus dilengkapi Master Data dulu.

### Yang sengaja belum

- **Order Number bisa dikosongkan lagi sesudah disetujui ketika gerbang pengesahan nyala.**
  `PATCH …/admin` menolak sesi `disetujui` saja; sesi `menunggu_pengesahan` masih bisa
  diubah, termasuk dikosongkan. `sahkan` tidak memeriksa ulang. Gerbang masih mati di
  produksi; kalau dinyalakan, tambahkan pemeriksaan yang sama di `sahkan`.
- Super admin yang menyunting `draft` milik teknisi (bukan `menunggu_approval`) tidak tercatat
  sebagai pengoreksi — perilaku yang sama dengan admin sejak dulu (koreksi baru dicatat untuk
  angka yang SUDAH dikirim).
- Kontrak HP: `docs/perintah-frontend-super-admin-order.md`.

**Status:** **DIKERJAKAN** (15 Okt 2026, branch `feat/super-admin-semua-aksi`). Gate MySQL
penuh belum dijalankan.

## §52 — Revisi pemilik 15 Okt 2026: Tolak & pengesahan dicabut, No. Sertifikat diketik, tarik sertifikat (K-50-01 … K-50-14)

Nomor §50 dipakai branch desimal Anak Timbangan dan §51 dipakai K-49-14, jadi keputusan
`K-50-xx` pemilik ditulis di § ini (rencana: `_agents_workspace/revisi-1510/02-rencana.md`
bagian B). Kontrak: `docs/kontrak-api.md` §5. HP: `docs/perintah-frontend-revisi-1510.md`.

### Keputusan pemilik proyek — jangan ditanya ulang

| Kode | Keputusan | Yang diturunkan (API, G1) |
|---|---|---|
| K-50-01 | **Tolak dicabut.** Master Data/super admin mengoreksi lembar teknisi sendiri lalu menyetujui. | Rute `POST /calibrations/{c}/reject`, izin `kalibrasi.tolak`, aksi Tolak panel, notifikasi `SesiPerluRevisi` dihapus. Sesi `perlu_revisi` lama tetap bisa dikirim teknisi. Edit lewat `PUT` pada `menunggu_approval` dengan `alasan_koreksi`; `GET /calibrations/{c}/bandingkan`; isian asli teknisi dibekukan di `calibration_sessions.input_asli` (additive, tulis-sekali) sebelum jalur hapus-tulis-ulang `isiUlangPengukuran()`. |
| K-50-02 | Cabang `pernahMengoreksi` dicabut: admin yang mengoreksi boleh menyetujui. Pengisi lembar tetap tidak boleh menyetujui lembarnya sendiri. | `PemisahanWewenang` hanya `penyetuju_sama_dengan_teknisi` + `penyetuju_mengonfirmasi_pindai`. Melonggarkan independensi review ISO/IEC 17025 — risiko diterima pemilik. |
| K-50-03 | **Tarik sertifikat** ke lembar kerja: sertifikat `ditarik`, sesi `menunggu_approval`, terbit ulang `<nomor>-R<n>`. | `POST /certificates/{c}/tarik` (alasan + sandi), `App\Services\TarikSertifikat`, migrasi additive (enum `ditarik`, `ditarik_pada/oleh`, `alasan_ditarik`), `GenerateCertificate` dengan `revisiDariId`, QR lama "ditarik, digantikan …-R1". Guard `CalibrationSession::booted()` dilonggarkan hanya lewat `tanpaPenjagaMundur()` di service ini. |
| K-50-04 | **No. Sertifikat diketik** saat Setujui; unik per organisasi, karakter aman, tidak berakhiran `-R<n>`. | `422 nomor_sertifikat_wajib / _tidak_valid / _dipakai` (menyebut sertifikat pemilik); `App\Services\NomorSertifikat`; `GenerateCertificate::nomorBerikutnya` hanya data lama & seeder. |
| K-50-07 | **Pengesahan dicabut**; approve menerbitkan langsung. | Rute `sahkan`/`kembalikan-dari-pengesahan`/`tarik-pengajuan`/`pengesahan/antrean`, `PengesahanController`, request/resource/notifikasinya, limiter, izin, dan `kalibrasi.gerbang_pengesahan` dihapus. `php artisan kalibrasi:pindahkan-pengesahan` (dry-run dulu). |
| K-50-13 | Order Number diisi Master Data/SA saat Setujui bersama No. Sertifikat; teknisi tidak pernah mengisinya. | Sudah dari §51; dialog Setujui HP = dua kotak. |
| K-50-14 | Hierarki super_admin > admin (Master Data) > teknisi. SA boleh semua aksi admin+teknisi; pengisi tidak menyetujui lembarnya sendiri. | §51 + K-50-02. |
| K-50-05, 06, 08–12 | (butir G2–G7: telusuri No. Sertifikat, arsip satu pintu, jatuh tempo, pelanggan, notifikasi, OCR, Studio satu akun) | Bukan bagian G1 API; lihat rencana. |
| K-50-15 | **Sertifikat persis lembar `SERTIFIKAT` master alatnya** (18 Okt 2026): struktur, kepala, urutan kolom, satuan, desimal & `k` sesuai format sel, catatan. Keputusan lama yang berbeda (micrometer 5 desimal, cetak `k` hitung) dibatalkan. Ditegaskan 20 Okt 2026 ("ikut master semua"): kop & judul besar tidak dicetak (lembar master tanpa kop), `k` dicetak format selnya (bawaan `0`, hanya cetak — U95 tidak berubah), titik desimal seperti master. Sertifikat TERBIT tidak dibangun ulang (`sertifikat:bangun-ulang` tidak dijalankan). Pengecualian: sel master rusak salin-tempel → hitung benar + catat selisih di jejak sesi. | Bentuk bersama `App\Support\TataLetakSertifikat::MAYORITAS_MASTER` (bawaan `CalibrationProfile::tataLetakSertifikat()`), dibekukan ke `snapshot.tata_letak`; snapshot tanpa kunci itu tercetak bentuk lama (`BAWAAN`). Hook profil: `tataLetakSertifikat`, `catatanSertifikat`, `isiTambahanKepala`, `isiTambahanStandarDigunakan`, `formatKolomSertifikat`, `titikDicetakSertifikat`. Audit: `_agents_workspace/revisi-1510/04-struktur-sertifikat-48.md`. Penyimpangan sadar: "Convidence" master tidak ditiru. Tahap B2 (12 Nov 2026): pembalikan tes picnometer Tekanan Udara (`VolumetrikRev7AlurTest`, dulu "tanpa hPa") menyusul K-50-15 "persis master" — master Fixed `143!T13:Y13` mencetak baris itu; detail `docs/pertanyaan-lab-sertifikat-b2.md`. |

**Dibatalkan & dicatat:** AGENTS.md §Peran butir 4 (kasus koreksi pemeriksa), K-30-03
sebagian (butir pengesah), keputusan 26 Sep (gerbang pengesahan, super admin satu-satunya
pengesah), pengecualian rute 29 Sep.

### Penjaga

`TolakDicabutTest`, `PengesahanDicabutTest`, `InputAsliBandingkanTest`,
`NomorSertifikatDanTarikTest`, `PemisahanWewenangPersetujuanTest` (K-50-02 dibalik),
`SuperAdminSemuaAksiTest`. Test lama yang menyetujui sesi kini menyisipkan
`nomor_sertifikat` lewat `Tests\TestCase::nomorUji()`; yang butuh sesi `perlu_revisi` lama
memakai `sesiPerluRevisiLama()`. `GerbangPengesahanTest` dan
`TolakSesiTidakMenimpaPersetujuanTest` dihapus (perilakunya dicabut).

### Yang belum / catatan serah terima

- **Env**: `GERBANG_PENGESAHAN` dihapus dari `render.yaml` dan `config/kalibrasi.php`. **`.env.example`
  tidak bisa disentuh sesi ini (akses ditolak)** — hapus barisnya di sana pada commit pemilik
  (config tidak lagi membacanya, jadi nilainya tak berpengaruh).
- Produksi: hitung sesi `menunggu_pengesahan` (BACA, butuh izin) sebelum deploy; jalankan
  `kalibrasi:pindahkan-pengesahan` dry-run lalu `--jalankan` atas perintah terpisah.
- Dua `approve` bersamaan dengan nomor yang sama: yang kedua kena unique index
  `(organization_id, nomor)` waktu job jalan (baris `gagal`, bisa diterbitkan ulang) — pemeriksaan
  di `approve()` menangkap kasus normal, bukan balapan persis bersamaan.
- Gate MySQL penuh belum dijalankan (migrasi `ENUM` berubah — wajib sebelum deploy).

**Status:** **DIKERJAKAN** (15 Okt 2026, branch `feat/super-admin-semua-aksi`, G1 API).
**Status G2 API (16 Okt 2026):** **DIKERJAKAN** — K-50-05 `GET /sertifikat/telusuri` (+ kasus
`IsolasiPerusahaanTest`), K-50-06 Arsip `PT › Tahun › Bulan › Jenis alat` + `arsip:rapikan`
(Folder Manager lama `/folders*` & `/folder-files*` masih ada sampai aplikasi lab pindah ke `/arsip/*`),
K-50-08 `POST /equipments/{id}/jatuh-tempo` (jalur `jadwal_alat` / `revisi_sertifikat`). Kontrak:
`kontrak-api.md` §15, HP: `perintah-frontend-revisi-1510.md` §8.
**Status G3 API (16 Okt 2026):** **DIKERJAKAN** — permintaan/koreksi/foto pelanggan dicabut di sisi lab
dan pelanggan (K-50-09), tabel tetap; `kontrak-api.md` §16, `kontrak-api-pelanggan.md` §6, HP §9.
Gate MySQL penuh belum dijalankan.

## §53 — Keputusan peran 20 Okt 2026 (teknisi tidak menghapus alat, pelanggan hanya baca, viewer tidak untuk akun baru)

Keputusan pemilik proyek 20 Okt 2026 — jangan ditanya ulang.

| Keputusan | Yang diturunkan (API) |
|---|---|
| Teknisi **tetap** boleh `POST`/`PUT /equipments`, `POST /categories/{kode}/kemampuan`, `POST /customers/cepat` (alat baru dari lembar), tapi **tidak** menghapus alat. | `DELETE /equipments/{e}` pindah ke grup `role:admin` (admin + super admin lewat K-49-14). Teknisi `403`. `/me/permissions` ikut sendiri karena `MatriksIzin` membaca middleware rute: `alat.hapus` hilang dari daftar teknisi. |
| Pelanggan **tidak** mengubah data alat. | `PATCH /pelanggan/v1/alat/{alat}` dan `AlatController::update()` dicabut (`404`/`405`). Detail alat tetap membawa `terkunci`, `field_terkunci`, `catatan`, `resolusi` (kontrak tidak dipersempit). Yang tetap: ganti sandi, `PATCH`/`DELETE /saya`, `PUT /preferensi-notifikasi`, kelola anggota PIC, perangkat push, tanda baca notifikasi, auth. |
| `viewer` tidak ditawarkan saat **membuat** akun. Akun viewer lama tetap sah; nilai kolom `role` tidak berubah. | `User::rolesAkunBaru()` = admin, teknisi. Dipakai `POST /users/{u}/approve` dan form **buat** akun panel. `User::roles()` (gerbang channel, saringan daftar pengguna, `rolesInternal()`) tidak diubah. `PUT /users/{u}` dan form ubah panel menolak mengubah akun MENJADI viewer (`422`) kecuali akunnya sudah viewer (keputusan orkestrator 20 Okt, dilaporkan ke pemilik). |

### Penjaga

`RoleAccessTest::test_teknisi_tidak_boleh_hapus_alat_tapi_admin_boleh`,
`PengecualianTulisPelangganTest` (membaca daftar rute pelanggan dari router; rute non-GET di luar
daftar izin → merah), `ViewerAkunBaruTest`, `MeIzinTest` (mencocokkan izin ke penjagaan asli).

**Status:** **DIKERJAKAN** (20 Okt 2026, branch `feat/peran-ocr-pelanggan`). Aplikasi lab yang
menampilkan tombol Hapus alat untuk teknisi membaca `alat.hapus` dari `/me/permissions`, jadi
tombolnya hilang tanpa rilis APK. Gate MySQL penuh belum dijalankan.

## §54 — Alur versi data acuan lapis 1: ajukan → simulasi → aktifkan (T2.2/T2.3) — 22 Okt 2026

Jalur resmi dari draf `paket_acuan_versi` (lahir dari impor master Studio, `DrafAcuanMaster`) ke
versi `aktif` — AGENTS.md §Olah data butir 3. Rujukan: `docs/studio-data-acuan/02-SRS.md` §3/§4,
`03-SDD-ADR.md` §3.

### Keputusan 22 Okt 2026 (koordinator, atas izin pemilik "SEMUA GW SETUJUIN") — jangan ditanya ulang

| Keputusan | Turunannya |
|---|---|
| Pengaktifan versi data acuan = **super admin saja**, orang KEDUA (BR-08: bukan pembuat draf, penyunting, pengaju, atau pengimpor master sumbernya). | Grup `role:super_admin`, konfirmasi sandi, `PemisahanWewenang::periksaPengesahanVersiAcuan()` → `422 pengesah_ikut_menyunting`. |

> **Dicabut 15 Des 2026 (keputusan pemilik, arahan Pak Rohman: tim mau cepat)**: baris BR-08 di atas tidak lagi ditegakkan; simpan = aktif oleh satu orang, simulasi hanya info. Konfirmasi sandi pada rute `aktifkan` (baris lama `diajukan`) tetap, sebagai keamanan akun.

| Path **`/aktifkan`**, bukan `/sahkan` (izin `data-acuan.aktifkan`). | Kata `sahkan` milik pengesahan SESI yang dicabut K-50-07; `PengesahanDicabutTest` tidak dilonggarkan. |
| Simulasi kedaluwarsa bila isi versi berubah **atau** keadaan data berubah: jumlah & `updated_at` terakhir sesi profil itu, jumlah sertifikat terbitnya. | `ringkasan.jejak_data` di `simulasi_acuan`; aktifkan → `422 simulasi_kedaluwarsa`. |
| Data bersama antar varian master (Micrometer: `balok_ukur`, `cmc[A-D].label/u95_um`, `standar.*`) yang berubah **tidak memblokir impor**, tapi wajib diakui saat aktifkan. | `DataBersamaVarian`: daun bersama yang berubah + master aktif varian lain yang tidak sepakat. |
| Pengakuan tertulis (alasan ≥ 10 karakter per butir) wajib bila simulasi menunjukkan: angka cetak sertifikat TERBIT bergeser, daun bersama antar varian berubah, atau sesi gagal disimulasikan. | `pengakuan:{terbit_cetak_berubah, bersama_antar_varian, sesi_gagal}` → `422 pengakuan_wajib`; isinya tercatat di log. |
| `berlaku_mulai` ≥ hari ini; versi aktif lama → `pensiun` (`berlaku_sampai` = sehari sebelumnya). Sesi berstempel tetap memakai versinya (BR-10/11). Status `terjadwal` + scheduler (T2.4) belum. | Berlaku mundur (FR-18) → `422 berlaku_mulai_lampau`. |

### Endpoint (`/api/data-acuan`)

| Endpoint | Siapa |
|---|---|
| `GET /paket/{kode}/alur` — versi data + status simulasi + `wajib_diakui` + log metode | admin, viewer, super admin; teknisi 404 |
| `GET /versi/{versi}/simulasi` — laporan simulasi terakhir utuh | idem |
| `POST /versi/{versi}/ajukan` `{alasan, rujukan[]}` — draf → diajukan, sha256 dikunci | admin, super admin |
| `POST /versi/{versi}/simulasi` — semua sesi profil itu; yang ditulis HANYA laporannya sendiri (`simulasi_acuan` + log + `simulasi_terakhir_id`), tidak satu pun data sesi, hasil hitung, atau sertifikat | admin, super admin |
| `POST /versi/{versi}/tolak` `{alasan}` — draf → dibuang; diajukan → ditolak (super admin) | admin, super admin |
| `POST /versi/{versi}/aktifkan` `{berlaku_mulai, password, catatan?, pengakuan}` | super admin saja |

Tiap transisi = satu baris `paket_acuan_log` (append-only): aksi, status dari → ke, isi sha256,
pelaku, alasan, sumber (workbook master id + sha256, peta sel, varian), rincian. Tidak ada yang
dihapus. Organisasi lain → 404.

**Append-only di dua lapis.** Model (`updating`/`deleting` melempar) DAN trigger database
(`2026_10_22_120000_kunci_append_only_log_dan_simulasi_acuan`: MySQL `SIGNAL SQLSTATE '45000'`,
SQLite `RAISE(ABORT)`) untuk `paket_acuan_log` dan `simulasi_acuan` — `update()`/`delete()` massal
juga ditolak. **Pengecualian sadar:** kedua tabel `organization_id … cascadeOnDelete`; aksi FK
berantai MySQL tidak menyalakan trigger, jadi menghapus ORGANISASI tetap ikut menghapus log &
simulasinya. Bila MySQL produksi menolak `CREATE TRIGGER` (binlog tanpa SUPER / tanpa hak TRIGGER),
migrasi tidak gagal tetapi menulis galat ke log & stderr — periksa log deploy.

**Catatan operasional lapis DB (22 Okt 2026).** Gate MySQL lokal membuktikan keadaan ini nyata:
MySQL 8 dengan binary log menolak `CREATE TRIGGER` dari pengguna tanpa SUPER (galat 1419), jadi
keempat trigger TIDAK terpasang dan hanya penjaga model yang menahan. Aiven MySQL produksi hampir
pasti sama. Keadaannya sekarang terlihat dari luar: `GET /api/health` → `append_only_db`
(`true` hanya bila keempat trigger `pal_tolak_ubah/hapus`, `sa_tolak_ubah/hapus` ada; dicache
5 menit; `App\Support\TriggerAppendOnlyAcuan`). Untuk menyalakan lapis DB di produksi:

1. Aiven console → service MySQL → *Advanced configuration* → `log_bin_trust_function_creators = true`
   (tulis ke infrastruktur aktif — butuh izin pemilik).
2. Redeploy, atau jalankan `php artisan acuan:pasang-trigger` (idempoten: yang sudah ada tidak
   disentuh; pulang FAILURE bila belum lengkap). `docker/entrypoint.sh` memanggilnya tiap boot
   sesudah `migrate` dengan `|| true`, jadi redeploy biasa sudah cukup.
3. Periksa `/api/health` → `append_only_db: true` (tunggu ≤ 5 menit cache, atau sesudah boot baru).

Dijaga `PasangTriggerAcuanTest` dan `AlurVersiAcuanTest::test_log_dan_simulasi_tidak_bisa_diubah_atau_dihapus_massal`
(SQLite: aksi massal wajib ditolak; MySQL tanpa trigger: wajib terbukti binlog tanpa trust DAN health
melapor `false`).

Semua transisi mengunci baris `paket_acuan` dulu, baru versinya, supaya dua pengaktifan dalam satu
paket tidak bisa sama-sama `aktif` (BR-03).

### Penjaga

`AlurVersiAcuanTest` (alur penuh Micrometer, BR-08, kedaluwarsa isi & data, tolak/buang, peran,
isolasi organisasi), `IzinDataAcuanTest`, `MeIzinTest`, `BatasAntarLabTest`, `PengesahanDicabutTest`.

**Status:** **DIKERJAKAN** (22 Okt 2026, branch `feat/studio-kendali-olah-data`). Gate MySQL penuh
belum dijalankan. Belum: Filament baca, `terjadwal`/scheduler, `kembalikan`/`tarik`, siaran
`data_acuan`, simulasi sebagai job, nama izin di mobile.

## §55 — Titik ukur sesi: tambah / ubah / nonaktifkan, sinkron lintas perangkat — 22 Okt 2026

**Permintaan pemilik (22 Okt 2026):** teknisi bisa menyesuaikan titik ukur khusus sesi dengan
cepat — menambah titik, mengubah nominal, menonaktifkan titik, memilih sebelum/sesudah adjustment,
jumlah pengulangan — dan hasilnya sama di HP, tablet, dan desktop; titik permintaan pelanggan
didukung.

**Keadaan sebelumnya:** titik tiap lembar dipatok profil (Micrometer 11 nominal, Tekanan maks 14,
dst.) atau `titik_bisa_diubah` (Timer, Timbangan, …). Titik kustom hanya hidup di draf lokal HP
(`_titikKustom`), tidak tersinkron dan tidak dipulihkan `muatDariSesi`. Rencana ADR-06
`batasBentuk()` belum ada.

### Yang dibangun (sisi API, branch `feat/titik-ukur-sesi`)

- **Lapis 3 AGENTS.md §Olah data**, rumus tidak disentuh. Titik nonaktif dikeluarkan dari masukan
  hitung SEBELUM `hitungPerGrup()` — artinya sama dengan baris master yang tidak diisi.
- `CalibrationProfile::batasTitik()` / `titikSesiBawaan()` / `cakupanCmcTitik()`. Bawaan
  diturunkan dari bentuk lembar untuk lembar **jalur datar** saja; lembar berblok `didukung:
  false` sampai profilnya menimpa sendiri. Pilot menimpa: Timer (saran, maks 10), Timbangan
  (saran, blok Accuracy, substitusi tidak boleh nonaktif — koreksi kumulatif), Micrometer
  (dipatok 11, tambah ditolak), Tekanan (bebas, maks 14, pengulangan dipatok 3).
- **Penyimpanan:** `calibration_sessions.spesifikasi_alat.titik_sesi` — nol kolom & nol tabel
  baru. Riwayat = `audit_logs` (satu baris per perubahan, lama → baru + ringkasan beralasan,
  awalan `TitikUkurSesi::CATATAN_AUDIT`), ditambah `Diaudit` sesi. Tabel riwayat sendiri tidak
  perlu: audit log sudah append-only dan terbaca di jejak sesi.
- **Penjaga** (`App\Services\Calibration\TitikUkurSesi`): titik tidak bisa dihapus (hanya
  nonaktif + alasan); pembacaan titik nonaktif wajib dikirim balik apa adanya (diubah/hilang =
  422, AGENTS.md §Peran butir 5); tiap baris mentah wajib jatuh ke titik terdaftar; nominal unik;
  jumlah aktif di `[min, maks]`; nominal dalam rentang alat (`CalibrationValidator::
  diLuarRentangAlat`, satu definisi dengan pemeriksa pembacaan); pengulangan tidak boleh membuang
  pembacaan tersimpan; revisi basi = **409** `titik_sesi_konflik`.
- **Jalur hitung:** simpan, preview (`saringTitikAktif`), hitung ulang (`SiapHitungSesi`), dan
  validator (titik nonaktif bukan `titik_tidak_terhitung`, tidak diperiksa "pembacaan mustahil")
  memakai penyaring yang sama.
- **CMC:** temuan baru `titik_di_luar_cmc` — ERROR (menahan terbit) tanpa `justifikasi_cmc`,
  PERINGATAN dengan justifikasi. Hanya sesi yang punya set; cakupan dari profil (Timbangan &
  Micrometer: tabel pita; Tekanan: baris lampiran + faktor kalibrator; lainnya: baris
  `calibration_capabilities` sesatuan). Cakupan tak diketahui = diam, bukan menebak.
- **Sertifikat:** titik `asal: pelanggan` aktif → catatan kaki "Titik atas permintaan pelanggan:
  …" di bawah tabel hasil (semua tata letak; kolom Remarks tidak disentuh).
- Kontrak HP: `docs/perintah-frontend-titik-ukur-sesi.md`. Realtime memakai siaran
  `PerubahanDataOrganisasi` yang sudah ada.
- Hasil sapuan registry (22 Okt 2026) — `didukung: true`: Timer, Timbangan, Micrometer, Pressure /
  Vacuum / Differential (pilot) + turunan generik jalur datar: pH, Turbidimeter, Chlorine,
  Refractometer, Conductivity, Viscometer, DO Meter, Gas Detector. TITS, Centrifuge, dan
  Tachometer sengaja `didukung: false` sampai diverifikasi per profil (review 22 Okt 2026).
  `didukung: false` (alasan terbaca di `batas.alasan`): Spectrophotometer (tiga blok titik
  bernominal beda), Autoklaf (nominal kembar), dan semua lembar berblok — TIDS, kelima Enclosure,
  Thermocouple, Termometer Gelas, Thermohygro, Height Gauge, Flowmeter ×2, Anak Timbangan, Dial
  Indicator, Jangka Sorong, Sieve, Hydrometer, enam Volumetric, UTM, Load Cell, Proving Ring,
  Piston Pipette, Dispensett, Buret Digital. Untuk lembar berblok `titik_ukur` mentahnya tidak
  selalu = nominal titik (mis. Anak Timbangan per keping, Sieve per opening, Gaya/Piston per
  setelan berderet), jadi penghubung lewat nominal perlu dibuktikan per profil dulu.
- Turunan generik baru diuji di pH (`test_jalur_datar_ph_nonaktif_dan_fase_sebelum`); tujuh
  profil datar lain didukung lewat aturan yang sama tanpa test khusus.
- Perbaikan review (22 Okt 2026): revisi diperiksa ATOMIK di dalam transaksi atas baris sesi
  yang dikunci (`lockForUpdate`); nominal titik yang sudah punya pembacaan tidak bisa diganti
  (nonaktifkan + tambah titik baru); titik pertama Tekanan dikunci aktif dan wajib baris
  pertama (zero error master `Q39` dibaca dari titik pertama — menggesernya belum diverifikasi
  penjaga angka); alat titik sesi jatuh ke alat sesi bila `equipment_id` tidak dikirim.
- Dijaga `TitikUkurSesiTest` (12 test, 330 asersi).

### Pertanyaan terbuka

1. **Micrometer titik tambahan.** Keputusan orkestrator mengizinkan titik tambahan, tapi titik di
   luar 11 nominal kertas butuh tumpukan balok ukur, dan tumpukan itu ditetapkan IK — server
   sengaja tidak menerima tumpukan dari HP (`MicrometerSesiTest`). Sertifikat master juga 11
   baris. Perlu: daftar tumpukan untuk nominal tambahan + bentuk baris sertifikat ke-12 dst.
   Sampai dijawab, Micrometer `boleh_tambah: false`. Height Gauge (lembar berblok) belum
   didukung dengan alasan yang sama.
2. **Timbangan maks titik**: lembar menggambar 10 baris tangga, master gram/kg punya 11 slot
   (`INPUT DATA` C55:C65). Dipakai 10 sampai lab memastikan.
3. **Cakupan CMC Timbangan**: tabel pita lab sampai 2000 kg, rekap lampiran sampai 1200 kg. Dipakai
   tabel (yang dipakai hitungan) — mohon dikonfirmasi.
4. **Pengulangan Timer/Micrometer 2–10**: mengikuti batas `?pengulangan=` lembar yang sudah ada.
   IK menyebut 3 (Timer) / 5 (Micrometer); apakah teknisi boleh di bawah itu?
   **17 Nov 2026 — default aman dipakai (audit 16 Nov D1), menunggu konfirmasi lab:** server menegakkan
   IK. Micrometer 5 / Timer 3 di skema titik sesi (`pengulangan.min`), `?pengulangan=` lembar kerja
   (`422`), dan ERROR validator `pengulangan_kurang_dari_ik` saat approve; draf tetap tersimpan,
   sesi lama tidak berubah (INFO), `kalibrasi:hitung-ulang` melaporkan hal yang sama. Dijaga
   `PengulanganMinimumIKTest`. Pertanyaan lanjutan (jumlah pembacaan Evaluasi Micrometer, tabel
   Evaluasi yang ikut menyusut): `docs/pertanyaan-lab-pengulangan-ik.md`.
5. **Sesi tanpa set** tidak diperiksa `titik_di_luar_cmc` (supaya sesi lama tidak berubah
   perilakunya) — nominal Tekanan yang diketik tanpa set tetap lolos seperti sebelumnya.

## §58 — Huruf Sieve kembali sepadan master + gerbang rasio huruf untuk semua profil — 13 Nov 2026

**Masalah (audit sertifikat 13 Nov, kode `7b85eb8b`, SISA-PEKERJAAN P0-1).** Huruf sertifikat `sieve` turun dari 0,93 ke 0,83 x
master (7,9 -> 7,1 pt) sesudah baris "Minimum Number of Apertures" (Tahap B2, PR #251) ditambah. Tidak ada tes yang merah.

**Penyebab (terbukti dengan ukuran, bukan dugaan).**

1. `sieve` tidak ada di `FormatMasterSertifikat::FONT_MEDIAN_PT`, jadi tidak punya penentu ukuran huruf per profil dan jatuh ke tangga
   kerapatan kasar (`longgar -2 ... rapat-2`, loncatan 13,5 / 12,5 / 11 / 10,5 / 9,5 px). Baris B2 menambah tinggi lembar, dan dengan
   alamat pelanggan dua baris tangga turun dari `longgar -1` (10,5 px = 7,9 pt) ke `longgar -2` (9,5 px = 7,1 pt).
2. **Data seeder tidak mereproduksi regresinya.** Alamat seeder Sieve cuma 32 karakter; diukur di kode `7b85eb8b` dengan data seeder
   Sieve TETAP 7,9 pt, dengan alamat 50 karakter (seperti penanda sintetis audit) 7,1 pt. Gerbang yang diukur dengan data seeder akan
   lolos tepat di regresi yang dibuatnya, jadi gerbang baru merender dengan nama & alamat sepanjang data nyata.
3. Gerbang yang ada tidak melihatnya: `SertifikatSemuaAlatSatuHalamanTest` hanya menghitung halaman (dan membedakan normal lawan
   padat), `UkuranHurufMengikutiMasterTest` hanya memagari 9 profil.

**Yang dikerjakan (hanya tata letak/huruf; nol angka hitung, nol migrasi, nol kolom, nol baris dihapus).**

1. `FONT_MEDIAN_PT['sieve'] = 8.52` (median huruf lembar `SERTIFIKAT` master Sieve Mesh, audit 13 Nov `master_page.json`). Snapshot BARU
   membawa `tata_letak.font_master_pt`; `SertifikatSatuHalaman::isiMengikutiMaster` memilih ukuran tabel terbesar yang muat (maks 11 px
   = normal): Sieve kini 11 px keluarga `rapat` = **8,2 pt = 0,96 x master**, SATU halaman (diukur 7,1 -> 8,2 pt pada alamat panjang;
   sertifikat terbit sebelumnya beku di snapshot-nya dan tidak berubah).
2. Gerbang rasio huruf untuk SEMUA profil terdaftar (48), memperluas `SertifikatSemuaAlatSatuHalamanTest` (bukan tes baru yang
   menyemai ulang): sesudah sapuan 52 sesi bawaan (49 terbit + 3 ditahan; angka "58" audit = 52 + 6 sesi sintetis Enclosure
   S-4), tiap sertifikat (ditambah 3 sesi sintetis Bath/Furnace/Refrigerator = 55 sesi) dirender ulang lewat `SertifikatSatuHalaman` dengan nama & alamat
   pelanggan panjang, median huruf PDF-nya diukur, dan rasionya terhadap median huruf master dikunci per profil di
   `tests/Fixtures/sertifikat-huruf/baseline-huruf-master.json` (ratchet DUA ARAH, pola `token_only_baseline.json` repo mobile):
   - rasio TURUN dari baseline = merah; NAIK di atas baseline tanpa baseline baru = merah dengan pesan "kunci dengan
     `SIDIK_TULIS_BASELINE=1 php artisan test --filter=SertifikatSemuaAlatSatuHalamanTest`" (perintah itu menolak menulis bila ada
     rasio yang turun atau keluar ambang);
   - rasio wajib dalam 0,90 - 1,10 (SEPADAN audit) kecuali `pengecualian` beralasan di baseline: **baseline sendiri tidak bisa
     dipakai menerima rasio di bawah 0,90**;
   - profil yang terdaftar tetapi tidak terukur, tidak ada di baseline, atau ada di baseline tapi tidak terdaftar = merah;
   - ukuran TERBURUK antar sesi menentukan nilai profil, DAN tiap sesi dikunci sendiri (`sesi` di baseline): profil bersesi banyak
     (micrometer 3, timbangan 3, tits 2, conductivity 2, flowmeter totalizer 2) tidak bisa mengecil di sesi yang bukan terburuk;
   - tiap sertifikat juga wajib SATU halaman setelah tangga pemadatan habis, dengan header panjang.
3. Alat ukur: `Tests\Concerns\PengukurHurufCanvas` (canvas dompdf yang mencatat ukuran huruf tiap teks, pembulatan sama dengan yang
   ditulis dompdf ke PDF, dicocokkan ke PDF lewat md5) dan penilainya `Tests\Concerns\GerbangHurufSertifikat`. Diuji cepat (tanpa
   render sapuan) oleh `Tests\Unit\GerbangHurufSertifikatTest` (21 kasus: median, pengukur lawan render dompdf sungguhan, tiap
   aturan penilai, ratchet per sesi, keutuhan baseline, pengikat `master_pt`).

**Keputusan yang diambil (jangan ditanya ulang kecuali pemilik mengubahnya).**

- **Tolok ukur = `master_pt` di baseline JSON (ekstraksi audit), BUKAN `FONT_MEDIAN_PT`.** Kalau gerbang membaca `FONT_MEDIAN_PT`,
  mengecilkan angka itu menggeser tolok ukurnya sendiri dan regresi tampak sepadan. `selarasDenganFontMedian` mengikat keduanya
  (selisih <= 0,05 pt). `master_pt` = master pertama tiap profil (konvensi STATUS-48-PROFIL; Bath/Furnace/Refrigerator = Enclosure
  Constant Yokogawa; profil bermaster ganda dengan huruf berbeda, mis. Jangka Sorong, tetap dibandingkan ke yang pertama).
- **`master_pt` tidak bisa disunting diam-diam (temuan tinjauan 14 Nov).** Tanpa pengikat, huruf yang sungguh mengecil bisa
  disembunyikan dengan menyunting `master_pt`, `app_pt`, dan `rasio` baseline bersama (mutan Jangka Sorong 5,7 / 5,4 / 0,95 lolos
  25/25). Sekarang `master_pt` juga tinggal di `tests/Fixtures/sertifikat-huruf/master-pt.json` bersama sumbernya (kunci master,
  median huruf PDF master, lebar halamannya; ekstraksi `master_page.json` audit 13 Nov), dan `GerbangHurufSertifikatTest` menjatuhkan
  bila (1) `master_pt` fixture != median x 595,3 / lebar, (2) `master_pt` baseline != fixture, atau (3) sha256 fixture != `HASH_MASTER_PT`
  di tes itu. Mengubah satu `master_pt` = menyunting tiga berkas dengan alasan di deskripsi PR. Yang tidak terkunci: ketiga angka
  ekstraksi itu sendiri bisa disunting bersama + hash, tetapi itu kini keputusan terang di diff, bukan satu angka di JSON.
- **Thermohygro = satu-satunya pengecualian** (rasio 1,48 x dikunci apa adanya): master dicetak skala 50 % (4,8 pt) untuk 20 baris
  tetap, menyamakannya berarti < 5 pt yang tak terbaca (SISA-PEKERJAAN P3-4). Pengecualian lain wajib alasan >= 20 karakter dan
  masuk diff PR.
- Bath/Furnace/Refrigerator tidak punya sesi seeder: dibuat sintetis dari grid master Yokogawa (pola `SertifikatS4BandingUlangTest`),
  HANYA varian Yokogawa. Varian Recorder ketiganya tidak diukur sendiri (kelas dasar sama dengan Oven yang ikut gerbang).
- Tiga profil tekanan yang ditahan (keputusan TM) diukur lewat snapshot tanpa terbit; tidak ada sertifikat diterbitkan.
- Ambang 0,90 / 1,10 dan toleransi 0,004 (pembulatan dua desimal rasio) ada di `GerbangHurufSertifikat` (kode, bukan JSON), supaya
  melonggarkannya terlihat di diff dan dijaga `GerbangHurufSertifikatTest`.

**Test.** `Tests\Unit\GerbangHurufSertifikatTest`; `Tests\Unit\UkuranHurufMengikutiMasterTest` (daftar `FONT_MEDIAN_PT` + `sieve`);
`Tests\Feature\SertifikatSemuaAlatSatuHalamanTest` (52/52 sesi bawaan tetap satu halaman, daftar `BUTUH_PADAT` TIDAK berubah, plus gerbang huruf: 55 sesi satu halaman dengan header panjang).
Angka terukur per profil cocok dengan audit 13 Nov untuk 46 dari 48 profil; yang berbeda hanya Sieve (7,1 -> 8,2, memang perbaikannya)
dan TIDS (audit 7,9, di sini 8,2; keduanya 0,97-1,00 x master, dalam ambang).

**Bukti.** (a) Kode yang berjalan dibuktikan per proses (worktree dan salinan mutasi memuat `vendor` salinan sungguhan; jalur
`App\Services\SertifikatSatuHalaman` dicetak di log tiap jalan). (b) Sapuan `SertifikatSemuaAlatSatuHalamanTest` hijau (1 test, 160
asersi, 912 dtk SQLite): 52/52 sesi bawaan satu halaman, `BUTUH_PADAT` tidak berubah, 48/48 profil dan 55/55 sesi lolos gerbang huruf. Kelas sertifikat
terkait (`SertifikatTahapB2`, `SertifikatDimensiBentukMaster`, `DimensiSertifikat`, `JangkaSorongSieveSesi`, `SertifikatS4BandingUlang`,
`SertifikatBekuTidakBerubah`, `SertifikatSatuHalaman`, `SertifikatPunyaMargin`, `TataLetakSertifikat`, `SertifikatBentukMasterPadat`,
`SertifikatTemplatMasterG0b`, `SertifikatCocokMaster`, `AnakTimbanganSertifikatSatuHalaman`, `GerbangHurufSertifikat`,
`UkuranHurufMengikutiMaster`): 115 test, 1.796 asersi, hijau. (c) Uji mutasi mandiri di salinan unik di luar worktree: **20 mutan,
20 terbunuh oleh kegagalan asersi, 0 selamat** — 16 cepat (ambang bawah/atas/toleransi dilonggarkan, pemeriksaan "tidak terukur"
dan cabang NAIK/TURUN dibuang, baseline Sieve dinaikkan tangan / diturunkan ke 0,83 / dihapus, `tulis` menerima TURUN, pembulatan
pengukur dan median genap diubah, `FONT_MEDIAN_PT['sieve']` digeser ke 7,1 atau dicabut, alasan pengecualian tak diperiksa, cek
ambang dilewati) dan 4 serentak di satu sapuan penuh pada profil berbeda (Sieve dicabut dari `FONT_MEDIAN_PT` -> gerbang menjawab
"sieve 7,1 pt / 8,52 = 0,83 MENYUSUT" persis angka audit; baseline Oven dinaikkan tangan -> TURUN; baseline Chlorine diturunkan
tangan -> NAIK tanpa baseline; TIDS dikeluarkan dari pengukuran -> TIDAK terukur). (d) Putaran 2 (14 Nov, sesudah tinjauan), 8 mutan
lagi, **8/8 terbunuh**: mutan peninjau (Jangka Sorong `master_pt`/`app_pt`/`rasio` disunting bersama, dulu lolos 25/25) kini
dibunuh `test_master_pt_baseline_wajib_sama_dengan_fixture_ekstraksi_master`; `master_pt` fixture dan baseline disunting bersama
tanpa menyentuh median; ekstraksi disunting konsisten (hanya hash sha256 yang menahan); cabang TURUN per sesi dibuang;
pemeriksaan per sesi tidak dipanggil; pembanding baseline-fixture dimatikan; serta dua mutan di satu sapuan penuh (baseline sesi
Micrometer yang bukan terburuk dinaikkan tangan -> "TURUN dari baseline sesi ini 1.15"; satu sesi Conductivity dihapus dari
baseline -> "terukur tetapi BELUM dibekukan"). Sapuan hijau sesudah baseline per sesi dibekukan: 160 asersi (CPU ~1.100 dtk; jam
dinding 52 menit karena mesin tersendat).

**Belum / risiko yang diterima.** Gate MySQL penuh dan SQLite penuh (CI). Sapuan jadi lebih lama (+61 render ulang bertangga;
sapuan 15-17 menit di SQLite lokal). Median huruf bersifat diskret (kelipatan 0,1 pt) dan profil di batas dua tingkat tangga
(TIDS contohnya) bisa berpindah 0,1 pt karena perubahan teks seeder; itu muncul sebagai merah dengan pesan jelas dan baseline
dibekukan ulang secara sadar. Alamat uji (50 karakter) adalah penanda dua baris, bukan jaminan terburuk: alamat tiga baris tetap
mungkin menurunkan huruf di produksi (tangga A3 turun sampai 0,95 x master lalu jatuh ke tangga lama). Untuk Sieve sendiri
tinjauan 14 Nov mengukur 8,2 pt, satu halaman, sampai alamat 119 dan sekitar 170 karakter dan lokasi onsite beralamat; profil lain
tidak diuji.

**Utang yang dicatat (bukan dikerjakan di sini).**

- **Flake satu kali, penyebab belum ditemukan:** dari empat sapuan penuh tinjauan 14 Nov, satu gagal di asersi LAMA `BUTUH_PADAT`
  (`SertifikatSemuaAlatSatuHalamanTest`, baris 474-481 sebelum perubahan ini): Thermocouple `0513-CAL-1124` tiba-tiba butuh mode
  padat. Tiga sapuan lain dan probe terpisah (Thermocouple satu halaman di mode normal 6 dari 6 render, dengan canvas pengukur
  maupun canvas bawaan) hijau; kepala tes itu sudah mencatat flake serupa yang tak berhasil direproduksi. Bukan akibat perubahan ini
  (jalur asersinya tak disentuh selain memasang canvas pengukur). **Kalau merah di CI pada asersi `BUTUH_PADAT`: ulang job dulu,
  jangan menyunting daftar, dan laporkan** (job, shard, nama alat).
- Bobot sapuan di `.github/ci/shard-data.json` (baris 299 SQLite 115,82 dtk, baris 774 MySQL 104,64 dtk, run CI 12 Nov) basi:
  tinjauan mengukur fase gerbang baru +25,6 % (364 dtk dari 1424 dtk), perkiraan CI 116 -> ~146 dtk. Segarkan sesudah run CI
  pertama: `php .github/ci/shard.php bobot run.txt`. Dampak kecil, tak mendesak.
- Header yang ditekan di gerbang hanya nama pemilik dan alamat. Lokasi onsite (`calibration_location`), nama alat/merk/model/seri
  panjang, dan titik ukur maksimum (P1-8 SISA-PEKERJAAN) belum ikut; menambah satu pass header sangat panjang untuk profil paling
  mepet (TIDS, Thermocouple, Thermometer Glass) berisiko menurunkan baseline karena input buatan, jadi ditunda sebagai pekerjaan sendiri.

## §56 — Kata cari `q` tidak peduli pemisah: aplikasi Pelanggan dan arsip Lab — 13 Nov 2026

**Masalah.** Pelanggan mengetik `CAL-2026-10-0001`, sertifikatnya `CAL/2026/10/0001`, hasil kosong.
`Pelanggan\SertifikatController::index` memakai `LIKE '%q%'` apa adanya, dan `%`/`_` yang diketik ikut
menjadi wildcard SQL.

**Keadaan nyata sebelum perubahan (dibaca dari kode, bukan dari bunyi tugas).**

- Sisi Lab/arsip (PR #258, `CariDokumenLab`) SUDAH menyamakan `/`, `-`, spasi untuk nomor sertifikat dan nomor
  order (`REPLACE` di kedua sisi). Celahnya tinggal dua: nomor **seri** dicocokkan apa adanya, dan `.`/`_`
  bukan pemisah.
- Rute pelanggan `GET /sertifikat`, `/alat`, `/paket` TIDAK memakai `CariDokumenLab`; ketiganya `LIKE` harfiah.
  Garis waktu pelanggan memakai `CariDokumenLab` (sudah menyamakan `/ - spasi`).

**Yang dikerjakan (API saja, nol migrasi, nol kolom, nol indeks, nol rute, nol field respons baru).**

1. `App\Services\Pencarian\PolaCari::like(string $q): ?string` — memecah `q` di rangkaian pemisah
   (spasi, `-`, `/`, `\`, `_`, `.`, `%`), membuang potongan kosong, memakai paling banyak 8 potongan pertama,
   dan merangkainya `'%'.implode('%', $potongan).'%'`. Tak ada potongan = `null`. Tanpa klausa `ESCAPE`
   (tidak portabel SQLite/MySQL): `%`, `_`, dan `\` tidak pernah tersisa di pola.
   Pasangannya `NormalisasiNomor::PEMISAH` dijadikan `public`, dan `PolaCari` menurunkan pemisahnya dari situ,
   supaya dua jalur tidak berbeda pendapat; `PolaCariTest` merah kalau salah satu menambah pemisah sendirian.
2. Dipasang di `Pelanggan\SertifikatController::index` (nomor, nama alat, nomor seri, Order Number tercetak,
   `orders.nomor`), `Pelanggan\AlatController::index` (nama, seri, no. identifikasi, merek), dan
   `Pelanggan\PaketController::index` (`orders.nomor`). Semuanya tetap di dalam himpunan `LingkupData`.
3. Sisi Lab: `NormalisasiNomor` ditambah `.` dan `_` (lima `REPLACE`, bukan tiga), dan nomor **seri**
   (`equipments.serial_number`, `calibration_sessions.alat_serial_number`) pindah dari `RumusCocok::kunci`
   (apa adanya) ke `RumusCocok::nomor` (dinormalisasi di kedua sisi). Berlaku di semua rute yang memakai
   `CariDokumenLab`: Telusuri, Riwayat, `GET /equipments?search`, `GET /arsip/berkas`, garis waktu arsip, dan
   garis waktu pelanggan. Peringkat persis/awalan/mengandung ikut bekerja untuk seri berpemisah beda.

**Keputusan yang diambil (jangan ditanya ulang kecuali pemilik mengubahnya).**

- **Kata yang hanya tanda baca (`%`, `-`, `...`) dijawab daftar KOSONG, bukan daftar utuh.** Permintaan
  awalnya memuat dua kalimat yang bisa dibaca bertentangan ("kosong = null, jangan menyaring" dan "`%` saja
  tidak menampilkan semuanya"). Dipilih yang kedua, sama dengan perilaku lab sejak #258
  (`test_kata_cari_yang_hanya_pemisah_tidak_mencocokkan_semuanya`). Helper-nya tetap mengembalikan `null`;
  keputusan "kosong" ada di tiga controller (satu baris `whereRaw('1 = 0')` tiap tempat) — membaliknya jadi
  "tanpa penyaring" hanya mengubah tiga baris itu.
- `%` dijadikan **pemisah**, bukan dibuang: `100%X` tetap menemukan seri `100%X`, dan `%` yang diketik tak pernah
  jadi "cocokkan semuanya". `\` juga pemisah: karakter lolos bawaan `LIKE` di MySQL (tidak di SQLite), dan
  `abc\ def` akan menjadi `%abc\%def%` yang MySQL baca sebagai `%` harfiah.
- Sisi Lab TIDAK memakai `PolaCari`. Alasannya: `CariDokumenLab` sudah punya normalisasi dua sisi yang
  presisi (potongan harus berimpit setelah pemisah dilepas) plus peringkat persis/awalan yang tidak bisa
  dipertahankan oleh pola `%a%b%`; menggantinya juga mematahkan kontrak teruji `%` harfiah di #258. Yang
  disamakan antara dua sisi adalah **himpunan pemisahnya**, bukan SQL-nya.
- Penyimpangan yang disadari: di sisi pelanggan `CAL 2026 0001` (melewati bulan) menemukan `CAL/2026/10/0001`;
  di sisi Lab tidak (potongan harus berimpit). Samakan hanya bila pemilik meminta.

**Test.** `Tests\Unit\Pencarian\PolaCariTest` (pemisah campuran, `%`/`_`/`\` yang diketik, potongan berlebih,
hanya pemisah, huruf besar kecil, 100 karakter, byte rusak, selaras dengan `NormalisasiNomor`);
`Tests\Feature\Pelanggan\CariPemisahBedaTest` (17: nomor sertifikat/seri/Order Number/paket, perusahaan lain
tetap kosong dan sama dengan nomor yang tidak ada, `%` saja kosong, bentuk respons sama);
`Tests\Feature\CariPemisahBedaLabTest` (11, termasuk peringkat serial alat/sesi/berkas); satu kasus di `GarisWaktuSertifikatPelangganTest`. Dua test lama
disesuaikan karena kontraknya memang bergeser: `NormalisasiDanPolaLikeTest::test_sql_kolom_…` (tiga → lima
`REPLACE`) dan nama `CariDokumenLabTest::test_persen_diperlakukan_…` (isi asersi tidak berubah).

**Bukti.** Uji mutasi mandiri di salinan unik di luar worktree: 30 mutan (13 pada helper dan himpunan
pemisah, 11 pada pemasangan di tiga controller pelanggan termasuk pagar order milik perusahaan, 6 pada
pemasangan serial di `CariDokumenLab`/`SubkueriCocok`), **30 terbunuh oleh kegagalan asersi, 0 selamat**. Satu
mutan ekuivalen (`+` pada regex pemisah) dihapus dengan menyederhanakan kodenya. Tes baru berjalan merah dulu
terhadap controller lama (10 dari 17 gagal), lalu hijau setelah controller diubah — itu juga bukti worktree
menjalankan kodenya sendiri. Diulang di MySQL lokal (`asmo_db_test`, lewat `jalankan-test-mysql.ps1`) untuk kelas yang sama: delapan kelas hijau (`CariPemisahBedaTest` 17, `CariPemisahBedaLabTest` 11, `CariDokumenLabTest` 15, `GarisWaktuSertifikatPelangganTest` 10, `IsolasiPerusahaanTest` 8, `CariDariNomorOrderTest` 8, `TelusuriSertifikatTest` 4, `KataCariValidasiDanUrutanTest` 5). Suite MySQL penuh tetap belum.

**Risiko yang diterima.** Hasil lebih LONGGAR — itu tujuannya: kata berpemisah kini bisa mengembalikan lebih
banyak baris (`0001` atau `10` cocok dengan banyak nomor). Isolasi perusahaan tidak berubah (pencarian tetap
di dalam `LingkupData`). Kontrak `/pelanggan/v1` additive: nol perubahan bentuk respons. `q` di
`GET /sertifikat`, `/alat`, `/paket` yang berisi `%`/`_` kini bukan wildcard dan yang hanya tanda baca dijawab
kosong — perubahan perilaku untuk kasus yang dulu mengembalikan semuanya. Kontrak untuk aplikasi Pelanggan
(teks petunjuk yang boleh dilonggarkan) ada di `docs/kontrak-api-pelanggan.md` §13.

**Belum.** Gate MySQL penuh dan SQLite penuh (CI yang menjalankan). `PelacakanController` (`GET /pelacakan`,
nomor order + seri) dan `OrderController` (`GET /orders`, nomor) di sisi Lab masih `LIKE` harfiah — di luar
"rute arsip", belum disentuh. Tanda hubung Unicode (– —) dan spasi tak-terputus belum dianggap pemisah.

## §57 — Pelacakan alat untuk pelanggan: integritas order, penjaga tampilan, field additive, notifikasi tahap — 13 Nov 2026

**Permintaan pemilik (13 Nov 2026).** Pelanggan melihat sampai mana alatnya: tahap per alat di aplikasi Pelanggan,
dikenali dari identitas yang dia mengerti, dan dikabari saat tahapnya berpindah.

**Keputusan pemilik (final, jangan ditanya ulang).**

- **Kunci tampil** untuk pelanggan: nama alat + merk + nomor seri = identitas utama; Order Number = pengait kedua.
  **Kunci teknis**: `order_items.id` dengan `equipment_id` sebagai penghubung. Nama PT bukan kunci.
- Nama penerima serah terima `diserahkan_kepada` **tetap tampil** seperti sekarang -- dicatat **"perlu konfirmasi
  lab"** (di bawah).
- Notifikasi perubahan tahap = **kategori preferensi BARU**, bawaan **menyala**.
- Tidak ada data internal ke pelanggan: nama teknisi/reviewer, kode, nomor sesi, kondisi terima, catatan,
  status/peringatan hitung.

**Keadaan nyata sebelum perubahan (dibaca dari kode di `origin/main` 7b85eb8b).**

- Tahap per alat SUDAH dipaparkan: `GET /paket` dan `/paket/{id}` (`PaketPelangganResource`: id item, nama, merk,
  serial, `tahap`, `tahap_label`, `diserahkan_kepada`, `sertifikat_id`). `equipment_id` tidak dikirim di item paket;
  `AlatPelangganResource` tidak memuat tahap.
- Hanya dua tahap yang DISIMPAN (`order_items.tahap_fisik`: `siap_diambil`, `diserahkan`); enam lainnya DITURUNKAN
  `TahapPaket` dari status sesi & sertifikat. Pemindahan tahap fisik cuma di
  `PelacakanController::tandaiTahapFisik` -- tanpa notifikasi.
- **Celah integritas.** `OrderRequest` hanya mengecek alat ada di ORGANISASI (`Rule::exists … organization_id`); tidak
  ada yang membandingkan `equipments.customer_id` dengan `orders.customer_id`. Akibatnya order PT A bisa memuat alat
  PT B di lab yang sama, dan PT A melihat nama + nomor seri alat PT B di `/paket`. `OrderTest` hanya menguji lintas
  ORGANISASI.

**Yang dikerjakan** (branch `feat/api-pelacakan-pelanggan-20261113`, belum commit).

| Bagian | Isi | Berkas |
|---|---|---|
| **A. Integritas order** | `POST /api/orders` dan `PUT /api/orders/{id}` menolak `422` (pesan Indonesia, menyebut nama + nomor seri alat, galat di `items.N.equipment_id`) bila `equipments.customer_id` TIDAK null dan berbeda dari pelanggan order. Alat tanpa pemilik (null) lolos -- keputusan; kolomnya `NOT NULL` hari ini, jadi cabang itu cuma penjaga. Ikut dijaga: mengganti `customer_id` lewat PUT tanpa menyentuh `items` ditolak bila alat yang tinggal (semua item; atau yang sudah bersesi bila `items` dikirim, sesuai `gantiItems`) milik pelanggan lama. PUT yang tidak menyentuh `customer_id`/`items` (mis. ganti status) TIDAK diblokir oleh order lama yang sudah tercampur. Order lab lain tetap `404`, bukan `422` | `OrderRequest` |
| **B. Penjaga tampilan** | Item paket yang alatnya milik pelanggan lain (atau lab lain) disembunyikan -- item-nya, bukan paketnya -- di `/paket`, `/paket/{id}` (termasuk `garis_waktu`), **dan `/beranda`** (`paket_berjalan` memuat item lewat resource yang sama; tidak disebut di tugas, tapi bocor lewat situ juga). `jumlah_alat`/`tahap` dihitung dari item yang terlihat. Satu tempat: `LingkupData::relasiPaket()` | `LingkupData`, `PaketController`, `BerandaController` |
| **C. Field additive** | `equipment_id` di tiap item paket; `sedang_dikerjakan` `{paket_id, order_item_id, nomor_order, tahap, tahap_label}` atau `null` di `GET /alat`, `/alat/{id}`, `/beranda` (`perlu_perhatian`); empat kueri per halaman (tanpa N+1) | `PaketPelangganResource`, `AlatPelangganResource`, `PaketAktifAlat`, `AlatController`, `BerandaController` |
| **D. Notifikasi tahap** | `KabarTahapAlat` + `TahapAlatBerubah` (kategori `pelanggan.tahap_alat`, tautan baru `pelanggan_paket`), saklar `tahap_alat` bawaan menyala. Titik pemicu: `tandaiTahapFisik` (fisik) dan observer `SesiKabarTahapAlat` pada `CalibrationSession` (turunan) | `KabarTahapAlat`, `TahapAlatBerubah`, `SesiKabarTahapAlat`, `PreferensiNotifikasi`, `PreferensiNotifikasiAnggota`, `PelacakanController`, `AppServiceProvider`, migrasi |
| **E. Dokumen** | `docs/kontrak-api-pelanggan.md` §14, `docs/perintah-frontend-pelacakan-pelanggan.md` (baru), `docs/perintah-frontend-permintaan.md` §2.7, bagian ini | -- |
| **F. Penautan sesi -> item order** | sesi BARU otomatis tertaut ke item order aktif alatnya (`calibration_sessions.order_item_id`) di `store` dan `simpanAutoclave`; menghidupkan tahap turunan, kabar tahap, dan dua penjaga order lab. Rincian, aturan, dan kueri sensus di bagian F di bawah | `PenautanSesiKeOrder`, `ItemOrderMilikAlat`, `CalibrationController`, `CalibrationRequest`, `AutoclaveStoreRequest` |

**Satu migrasi, tak terhindarkan** (`2026_11_13_100000_tambah_tahap_alat_ke_preferensi_notifikasi_anggota`): kolom
boolean `tahap_alat` default `true` di `preferensi_notifikasi_anggota`. Satu saklar = satu kolom di tabel itu
(`PreferensiNotifikasi::penerima()` membaca kolomnya di SQL, `simpan()` menulisnya, controller memvalidasi dari
daftar `BAWAAN`); kategori tanpa kolom membuat `simpan()` gagal. Additive, baris lama ikut menyala, `down()` ada.
`GET /preferensi-notifikasi` kini membawa lima kunci; satu test lama (`assertExactJson` empat kunci) disesuaikan
karena kontraknya memang bertambah.

**Aturan notifikasi (rincian di kontrak §14.4).** Hanya perubahan yang terlihat pelanggan; `sertifikat_terbit`
TIDAK lewat sini (sudah ada `pelanggan.sertifikat_terbit`; kabar kedua untuk kejadian yang sama hanya mengganda) --
keputusan pembangun yang bisa dibalik dengan satu baris di `KabarTahapAlat::kirim()`; mundur dari sertifikat
terbit (tarik/revisi) bukan urusan di sini (`SertifikatBerubah`); order `dibatalkan` dan item beralat pelanggan lain
dilewati; sekali per peristiwa per akun (`tanda_tangan`); tidak pernah menggagalkan serah terima / simpan sesi.
Satu notifikasi per ALAT per perubahan, bukan per paket -- menggabungkan 12 alat dalam satu paket adalah keputusan
produk tersendiri.

**TEMUAN (di luar tugas, tidak disentuh).**

1. **`calibration_sessions.order_item_id` tidak ditulis oleh jalur mana pun di `app/`** (dicari `order_item_id` /
   `orderItem` di seluruh `app/`: hanya dibaca; kolom ada di `$fillable` `CalibrationSession`, tetapi
   `CalibrationRequest` tidak memvalidasinya dan `atributDariRequest` tidak membawanya). Yang menautkan sesi ke
   item paket hari ini hanyalah factory test dan data yang diisi di luar API. Akibat nyata: tahap TURUNAN di `/paket`
   (sedang dikalibrasi, hasil diperiksa, dikerjakan ulang, sertifikat terbit) tidak lepas dari "Alat diterima lab"
   untuk sesi yang dibuat lewat aplikasi, dan notifikasi tahap turunan di bagian D tidak akan terkirim sampai
   tautannya ditulis. Yang praktis terkirim hari ini hanya tahap FISIK. **Perlu keputusan pemilik** (menautkan sesi
   ke item paket saat lembar kerja dibuat dari order -- bagian terpisah; atau cukup dengan tahap fisik).
   **DITUTUP di bagian F di bawah** (keputusan pemilik 13 Nov 2026: tahap alat harus hidup untuk pelanggan).
2. `docs/notifikasi-belum-nyala.md` ada di repo **mobile** (`sidik-calibration-mobile`), bukan di repo API, jadi tidak
   disentuh di sini. Teks koreksinya (FCM sudah ada di API; Tolak sebagai pemicu dicabut K-50-01) disiapkan untuk
   diterapkan di repo itu.
3. `/beranda` ikut memuat item paket -- lihat B.

**F. Penautan sesi kalibrasi ke item order (perbaikan lanjutan, 13 Nov 2026 -- keputusan pemilik: tahap alat harus
hidup untuk pelanggan).** Menutup temuan 1: `calibration_sessions.order_item_id` tidak ditulis jalur mana pun di `app/`.
Dampaknya lebih luas dari yang semula dilaporkan -- selain tahap turunan `/paket` dan kabar tahap, dua penjaga order lab
yang bergantung pada `has('calibrationSessions')` ikut mati (`OrderController::destroy` tak pernah menolak menghapus order
bersesi; `gantiItems` tak pernah mempertahankan item bersesi).

| Aspek | Aturan (`App\Services\PenautanSesiKeOrder`, nol migrasi) |
|---|---|
| Titik | `POST /api/calibrations` (`store`) dan `POST /api/calibrations/autoclave` (`simpanAutoclave`) -- satu-satunya dua tempat sesi dibuat. Hanya saat sesi DIBUAT: `PUT` tidak menulis, dan kiriman ulang `client_request_id` (replay) tidak menautkan ulang |
| Kandidat "aktif" | item belum `diserahkan` (`order_items.tahap_fisik` null atau bukan `diserahkan` -- satu-satunya tahap tersimpan yang mengakhiri perjalanan di `TahapPaket`); **dan** order belum `selesai`/`dibatalkan` serta tidak dihapus lunak (penyempurnaan atas definisi "belum diserahkan", sama dengan `LingkupData::paketAktif()`: tanpa ini item lama yang tahap fisiknya tak pernah dicatat akan selamanya "aktif" dan menang atas order yang sebenarnya); `orders.customer_id` = `equipments.customer_id`; `orders.organization_id` = organisasi sesi; `order_items.equipment_id` = alat sesi |
| Tepat satu kandidat | ditautkan |
| Dua atau lebih kandidat | **TIDAK ditautkan** (`null`, perilaku lama) dan semua kandidat (nomor order + id item) dicatat di jejak audit sesi, supaya admin bisa menautkannya kemudian. Keputusan pemilik 13 Nov 2026: kode tidak pernah menulis `selesai` dan `diserahkan` jarang dicatat, jadi "order terlama" bisa order basi dan memicu kabar ke pelanggan untuk order yang salah -- menebak lebih buruk daripada tidak menautkan. Aturan "order terlama" yang sempat ada DIHAPUS |
| Penautan gagal | **tidak pernah menggagalkan pembuatan sesi**: `tentukan` dan `catat` menelan semua galat (log peringatan `equipment_id` + kelas galat, tanpa pesan galat) dan jatuh ke tanpa tautan. Lembar kerja yang sudah diisi teknisi tidak boleh hilang karena pelengkap ini. Bila hanya penulisan catatan audit yang gagal, tautannya tetap tersimpan (jejak "dibikin" `Diaudit` memuat `order_item_id`) |
| Tidak ada kandidat | `order_item_id` = `null` (perilaku lama) |
| Kiriman klien | `order_item_id` opsional di body `POST` (belum dikirim aplikasi mana pun). Bila ada dan tidak null: harus item order untuk alat itu, di order organisasi yang sama dan milik pelanggan alat itu (`App\Rules\ItemOrderMilikAlat`), kalau tidak `422` pada `order_item_id` (pesan sama untuk id yang tak ada / milik lab lain -- tidak mengakui keberadaan baris). Yang valid dipakai apa adanya dan TIDAK ditimpa pilihan otomatis. `null` = tidak dikirim |
| Jejak | satu baris `audit_logs` per sesi: tertaut (`diubah`, `order_item_id` null -> id; catatan "Tertaut otomatis ke item order {nomor} (item #id)." atau "Tertaut atas kiriman klien ke item order {nomor} …") atau ambigu (`diubah` tanpa data, catatan "Tidak tertaut otomatis: ada N item order aktif untuk alat ini: ORD/… (item #…), … Tautkan manual setelah dipastikan order mana yang sedang dikerjakan."; maksimal 10 kandidat disebut, sisanya "dan lainnya") |

**Efek ke penjaga order lab (sekarang hidup, dites).** `DELETE /api/orders/{id}` untuk order yang itemnya bersesi dijawab `422`
dengan pesan yang sudah ada ("… Ubah statusnya jadi "dibatalkan" biar riwayatnya nggak putus.") dan jalan keluarnya
(`PUT status = dibatalkan`) berhasil; order tanpa sesi tetap bisa dihapus. Mengganti isi order lewat `PUT items` mempertahankan item
bersesi (sesuai `gantiItems`), dan mengganti pelanggan order yang masih memuat alat bersesi pelanggan lama ditolak oleh `OrderRequest`
(bagian A). Efek ke pelanggan: `/paket` menurunkan "Sedang dikalibrasi" dst. untuk sesi baru (tampilan, hidup). **Kabarnya (kabar tahap TURUNAN) bawaan
MATI** -- lihat "Sakelar `KABAR_TAHAP_TURUNAN`" di bawah.

**Sakelar `KABAR_TAHAP_TURUNAN` (keputusan pemilik 13 Nov 2026, bawaan `false`).** Setiap alat menembak satu notifikasi per perpindahan tahap turunan
(diukur peninjau: 4 kabar per alat per anggota, 12 alat = 48 per anggota per paket, ditambah 2 tiap putaran revisi; draf massal pagi hari menembak
push beruntun), dan aplikasi Pelanggan belum punya layar preferensi untuk mematikannya. Karena itu observer `SesiKabarTahapAlat` baru mengirim bila
`config('pelanggan.kabar_tahap_turunan')` (env `KABAR_TAHAP_TURUNAN`) menyala; mati = berhenti di baris pertama, nol kueri. Sakelar ini HANYA untuk
kabar turunan: kabar tahap FISIK (petugas menandai "Siap diambil"/"Sudah diserahkan", `PelacakanController`) dan "sertifikat terbit" (kategori yang
sudah ada) tetap jalan. Kunci ada di `config/pelanggan.php`, `.env.example` dan `render.yaml` (`value: "false"`); menyalakannya = perintah pemilik, satu per satu,
setelah layar preferensi (saklar `tahap_alat`) ada di aplikasi Pelanggan. Tampilan tahap di `/paket` dan `sedang_dikerjakan` TIDAK bergantung pada sakelar.

**Keterbatasan yang DIKENAL (tidak dikerjakan sekarang; keputusan pemilik 13 Nov 2026).**

1. **Tidak ada pindah/lepas tautan.** Tautan yang salah bersifat lengket: menghapus order ditolak `422`, mengganti isi order mempertahankan item bersesi, dan
   satu-satunya jalan keluar "batalkan" membatalkan SELURUH order; `PUT /api/calibrations/{id}` tidak menulis `order_item_id`. Tindak lanjut yang
   disarankan: endpoint admin `PUT /api/calibrations/{id}/tautan-order` (set/lepas, hanya sesi yang belum final, alasan wajib, dicatat di jejak audit
   lama -> baru) -- sekaligus jalan untuk menautkan sesi yang tidak ditautkan karena ambigu.
2. **Sesi yang lahir SEBELUM item order didaftarkan tidak tertaut** sampai ada mekanisme tautan susulan (penautan hanya terjadi saat sesi dibuat; lembar
   kerja sering dibuat sebelum order dicatat di meja depan). Solusi yang disarankan: tautan susulan saat item order dibuat/ditambah
   (`OrderController::store`/`update`/`gantiItems`): cari sesi alat itu yang belum final (`draft`/`menunggu_approval`/`perlu_revisi`), belum bertaut, di
   organisasi dan pelanggan yang sama, dan tautkan HANYA bila tepat satu item aktif (aturan yang sama), dengan catatan jejak audit.
3. Sesi LAMA (sebelum perubahan ini) tidak di-backfill -- keputusan terpisah di bawah.

**Keputusan TERPISAH, belum dikerjakan: backfill sesi lama.** Sesi yang sudah ada TIDAK ditautkan (itu TULIS ke produksi;
menunggu instruksi yang menyebut tabel + jumlah barisnya, `docs/aturan-akses-database.md` butir 1). Untuk memutuskannya, pemilik bisa
menjalankan satu SELECT baca-saja yang menghitung sesi tak tertaut yang alatnya kini punya item order aktif (definisi aktif sama dengan
di atas; hasilnya satu angka):

```sql
SELECT COUNT(*) AS sesi_tak_tertaut_beritem_aktif
FROM calibration_sessions s
JOIN equipments e ON e.id = s.equipment_id
WHERE s.order_item_id IS NULL
  AND EXISTS (
    SELECT 1
    FROM order_items oi
    JOIN orders o ON o.id = oi.order_id AND o.deleted_at IS NULL
    WHERE oi.equipment_id = s.equipment_id
      AND (oi.tahap_fisik IS NULL OR oi.tahap_fisik <> 'diserahkan')
      AND o.organization_id = s.organization_id
      AND o.customer_id = e.customer_id
      AND o.status NOT IN ('selesai', 'dibatalkan')
  );
```

Tabel: `calibration_sessions`, `equipments`, `order_items`, `orders`; membaca saja. Kueri ini dijalankan oleh
`PenautanSesiKeOrderTest::test_kueri_sensus_di_dokumen_menghitung_sesi_tak_tertaut_yang_punya_item_aktif` langsung dari teks di
dokumen ini, jadi isinya tidak bisa menyimpang diam-diam. Hati-hati menafsirkan angkanya: alat yang dikalibrasi ulang tahun depan
punya sesi LAMA tak tertaut dan item BARU aktif -- sesi lama itu terhitung walau memang bukan bagian order yang baru.

Karena sesi baru hanya ditautkan bila tepat satu kandidat, ada satu SELECT baca-saja lagi untuk mengukur seberapa sering alat punya LEBIH dari satu item
order aktif (alat itu tidak akan tertaut otomatis sampai ada pindah/lepas tautan atau salah satu order ditutup):

```sql
SELECT COUNT(*) AS alat_dengan_banyak_item_aktif
FROM (
  SELECT oi.equipment_id
  FROM order_items oi
  JOIN orders o ON o.id = oi.order_id AND o.deleted_at IS NULL
  JOIN equipments e ON e.id = oi.equipment_id
  WHERE (oi.tahap_fisik IS NULL OR oi.tahap_fisik <> 'diserahkan')
    AND o.organization_id = e.organization_id
    AND o.customer_id = e.customer_id
    AND o.status NOT IN ('selesai', 'dibatalkan')
  GROUP BY oi.equipment_id
  HAVING COUNT(*) > 1
) ambigu;
```

Dijaga `PenautanSesiKeOrderTest::test_kueri_sensus_ambigu_di_dokumen_menghitung_alat_dengan_lebih_dari_satu_item_aktif` (dijalankan dari teks ini).

**Perlu konfirmasi lab.** `diserahkan_kepada` (nama kurir/petugas yang mengambil alat) terlihat oleh SEMUA anggota
perusahaan di `/paket`. Sesuai putusan pemilik perilakunya tidak diubah; lab perlu menjawab apakah nama orang itu
boleh terlihat staf, atau hanya PIC utama. Nama itu tidak dimasukkan ke notifikasi.

**Kueri BACA-SAJA untuk pemilik** (Claude tidak pernah mengakses DB produksi; pemilik yang menjalankan, hanya
`SELECT`, hasilnya angka -- tidak ada nama pelanggan yang keluar). Menghitung baris `order_items` yang alatnya milik
pelanggan berbeda dari pelanggan order-nya, di order yang belum dihapus:

```sql
SELECT COUNT(*)                      AS item_tercampur,
       COUNT(DISTINCT oi.order_id)   AS order_terdampak,
       COUNT(DISTINCT o.customer_id) AS pelanggan_order_terdampak
FROM order_items oi
JOIN orders     o ON o.id = oi.order_id AND o.deleted_at IS NULL
JOIN equipments e ON e.id = oi.equipment_id
WHERE e.customer_id IS NOT NULL
  AND e.customer_id <> o.customer_id;
```

Tabel: `order_items` (perkiraan puluhan sampai ratusan baris), `orders`, `equipments`; membaca saja. Hasil `0` = tidak ada
yang perlu dibereskan, dan penjaga A + B cukup. Bila `> 0`, daftar id (tanpa nama) untuk diperbaiki lewat aplikasi lab:

```sql
SELECT o.id AS order_id, o.nomor, oi.id AS order_item_id, oi.equipment_id,
       e.customer_id AS pemilik_alat, o.customer_id AS pelanggan_order
FROM order_items oi
JOIN orders     o ON o.id = oi.order_id AND o.deleted_at IS NULL
JOIN equipments e ON e.id = oi.equipment_id
WHERE e.customer_id IS NOT NULL
  AND e.customer_id <> o.customer_id
ORDER BY o.id, oi.id
LIMIT 100;
```

Membereskan baris-baris itu (memindah alat atau mengganti pelanggan order) adalah TULIS ke produksi dan menunggu
instruksi terpisah yang menyebut tabel + jumlah barisnya (`docs/aturan-akses-database.md` butir 1).

**Test.** `OrderAlatLintasPelangganTest` (A, 10), `PelacakanAlatPelangganTest` (B + C, 13), `KabarTahapAlatTest` (D, 28),
`PenautanSesiKeOrderTest` (F, 24), tambahan `IsolasiPerusahaanTest` (2 kasus) dan `PreferensiNotifikasiTest` (2 baru, 1 disesuaikan).

**Bukti.**

- **Merah dulu, lalu hijau.** Lima kelas (tiga baru + `IsolasiPerusahaanTest` + `PreferensiNotifikasiTest`) dijalankan
  terhadap kode LAMA: 11 berkas sumber dikembalikan sementara ke `origin/main` (migrasi dan kelas baru dibiarkan) ->
  **66 tes: 23 gagal + 8 error + 35 lulus** (merah = kasus perilaku baru: order tercampur lolos 201/200, item PT B bocor
  di tiga pintu, nol notifikasi, saklar tak tersimpan; error = kunci `sedang_dikerjakan` / konstanta
  `PreferensiNotifikasi::TAHAP_ALAT` yang belum ada di kode lama; 35 lulus = kasus positif + penjaga). Sumber lalu dipulihkan (dicek `cmp` per berkas) dan kelas yang sama hijau. Worktree memakai `vendor`
  salinan sungguhan (bukan symlink), jadi `base_path()` = worktree; tes baru hijau di sini sedangkan checkout utama
  tidak punya fiturnya.
- **SQLite lokal.** Tiga kelas baru (10 + 13 + 19 = 42 tes) hijau, dan bersama `PreferensiNotifikasiTest` (14) + `IsolasiPerusahaanTest` (10) **66 dari 66 lulus** pada kode akhir; regresi terarah 279 tes (26 pola kelas: OrderTest*, IsolasiPerusahaanTest,
  PreferensiNotifikasiTest, DataPelangganTest, StatusAlatPelangganTest, PelacakanPaketTest,
  NotifikasiSertifikatTerbitPelangganTest, KabarSusulanAnggotaBaruTest, CariDariNomorOrderTest, CariPemisahBedaTest,
  KontrakResponsPelangganTest, PengecualianTulisPelangganTest, BatasAntarLabTest, SapuRuteIsolasiOrganisasiTest, dll.):
  273 lulus + 6 error `Class "PhpOffice\PhpSpreadsheet\Cell\Coordinate" not found` (`SapuRuteIsolasiOrganisasiTest` 2,
  `StudioBersamaPaketTest` 4) -- `vendor` salinan checkout utama lebih tua dari `composer.lock` `origin/main`
  (tidak memuat `phpoffice/phpspreadsheet`). Setelah `vendor` disamakan dengan lock (disalin dari worktree lain ber-lock
  identik) keenamnya **lulus 6/6**; bukan akibat perubahan ini.
- **MySQL lokal** (`asmo_db_test`, lewat `jalankan-test-mysql.ps1`): 9 kelas (tiga baru, `IsolasiPerusahaanTest`,
  `PreferensiNotifikasiTest`, `OrderTest*`, `DataPelangganTest`, `PelacakanPaketTest`, `StatusAlatPelangganTest`) -- **121
  tes, 121 lulus**. Suite MySQL penuh tetap belum (gate sebelum modul disebut selesai).
- **Mutasi mandiri**, salinan unik di luar worktree (`C:\Users\USER\mut-pelacakan-0113`, `…b`, `…c`): **35 mutan** (A 6:
  pemilik alat dibalik/dimatikan, ganti pelanggan, org lab lain, indeks galat; B 5: saringan pemilik/organisasi item,
  tiga pintu tanpa penjaga; C 8: diserahkan/terbaru/selesai/lingkup perusahaan, `equipment_id`, N+1, detail tanpa
  `sedang_dikerjakan`, kunci tak dikirim; D 16: saklar salah, idempotensi mati, `sertifikat_terbit` dobel, mundur dari
  sertifikat, tahap tak berubah, alat pelanggan lain, order dibatalkan, penerima = semua pelanggan, sesi baru, sesi
  lama, penanda peristiwa, titik pemicu fisik, bawaan saklar, isi tanpa Order Number, tautan salah, pembanding
  sebelum). Garis dasar tanpa perubahan hijau (10 / 23 / 33 tes). Putaran 1: 34 terbunuh, **1 selamat** (D16: pembanding
  sebelum/sesudah di `PelacakanController` tertutupi penjaga duplikat karena dua penandaan jatuh di detik yang sama) ->
  tes diperkuat (waktu digeser antar penandaan). Putaran 2 (semua diulang, nama tes yang gagal dicatat): **35 dari 35
  terbunuh oleh kegagalan asersi, 0 selamat, 0 yang hanya mati karena TypeError**.

**Bukti putaran perbaikan 2 (13 Nov 2026; peninjau independen: LULUS, 0 blokir).**

- *Antrean sesudah commit* (`KabarTahapAlat`): tes dengan antrean `database` -- 0 job di dalam transaksi, ada sesudah commit, rollback = 0
  job dan 0 notifikasi, jalur fisik diantre bukan sinkron. Mutan `Notification::sendNow` (selamat di putaran 1) kini terbunuh.
- *Galat jalur kabar* (`PelacakanController`): `tahapTampilAman()` + `kabariTahapFisik()` -- membaca tahap sebelum dan sesudah, memilih penerima,
  dan mengantre semuanya di dalam try/catch; galat pada pembacaan SEBELUM maupun SESUDAH penyimpanan tidak menggagalkan atau mendahului tahap fisik
  (tes dengan `KabarTahapAlat` yang melempar), pengirim push yang melempar juga tidak.
- *Default migrasi*: tes skema (NOT NULL, default menyala) + baris yang ditulis tanpa kolom itu terbaca menyala; mutan `default(false)` terbunuh.
- *F, merah dulu*: tiga berkas sumber (`CalibrationController`, `CalibrationRequest`, `AutoclaveStoreRequest`) dikembalikan ke `origin/main` ->
  `PenautanSesiKeOrderTest` **18 tes: 13 gagal, 5 lulus** (kasus "tidak tertaut" memang sudah benar di kode lama); dipulihkan (dicek `cmp`) -> 18/18.
- *Regresi SQLite terarah* (kelas yang disentuh + `IsolasiPerusahaanTest` + `OrderTest` + 20 kelas penciptaan sesi/kalibrasi/Autoklaf/profil):
  **539 tes, 538 lulus + 1 error** `RiwayatPersetujuanSesiTest::test_modal_riwayat_di_panel_kerender_dengan_alasan_lama`
  ("No application encryption key": worktree tanpa `.env`/`APP_KEY`; lulus 5/5 bila `APP_KEY` diberikan lewat variabel lingkungan; bukan dari perubahan ini).
- *MySQL lokal* (`asmo_db_test`, `jalankan-test-mysql.ps1`): 10 kelas (PenautanSesiKeOrderTest, KabarTahapAlatTest, PreferensiNotifikasiTest, OrderAlatLintasPelangganTest, PelacakanAlatPelangganTest, IsolasiPerusahaanTest, OrderTest*, ChaosSimpanLembarKerjaTest, AutoclaveStoreTest, PelacakanPaketTest) -- **137 tes, 137 lulus**.
- *Mutasi mandiri* (salinan unik di luar worktree): **19 mutan baru** -- antrean 1 (`sendNow`), galat 2 (try/catch dilonggarkan), default 1, penautan 15
  (tautan tak ditulis di `store`/`simpanAutoclave`, item pelanggan lain, order lab lain, item sudah diserahkan, urutan terbalik, tanpa pemecah id order,
  kiriman klien ditimpa/diabaikan, order selesai/dibatalkan/terhapus, validasi klien: alat lain / lab lain / pelanggan lain, jejak audit tak ditulis).
  Garis dasar hijau. Putaran 1: 18 terbunuh, **1 selamat** (T12: saringan organisasi di `ItemOrderMilikAlat` tertutupi saringan alat) -> tes diperkuat
  (alat DAN pelanggan sama, hanya organisasi order beda) -> putaran 2 **19 dari 19 terbunuh**; semua mati oleh asersi, bukan karena galat kompilasi.

**Bukti putaran perbaikan 3 (13 Nov 2026; keputusan pemilik atas temuan R1-R5 peninjau putaran 2).**

- *R1 isolasi penautan*: `PenautanSesiKeOrder::tentukan()` dan `catat()` menelan semua galat (log peringatan `equipment_id` + kelas galat); tes: penautan
  melempar -> `POST /api/calibrations` dan `POST /api/calibrations/autoclave` tetap `201`, `order_item_id` null, pesan galat (yang bisa memuat data
  pelanggan) tidak ikut tercatat; bila hanya penulisan catatan audit yang gagal, sesi dan tautannya tetap tersimpan.
- *R2 tepat satu kandidat*: dua atau lebih item aktif -> TIDAK ditautkan dan semua kandidat dicatat di jejak audit; aturan "order terlama" dihapus (kode,
  tes, dokumen). Satu SELECT sensus baru (alat dengan lebih dari satu item aktif), dijalankan tes dari teks dokumen.
- *R3/R4*: ditulis sebagai keterbatasan yang dikenal beserta usulan solusi (di atas); tidak dikerjakan.
- *R5 volume*: kabar tahap TURUNAN bawaan MATI lewat `KABAR_TAHAP_TURUNAN` (`config/pelanggan.php`, `.env.example`, `render.yaml` `value: "false"`; paritas dijaga
  `BlueprintDanEnvExampleSejalanTest`); tahap FISIK dan "sertifikat terbit" tidak terpengaruh. Kabar turunan menunggu layar preferensi di aplikasi Pelanggan.
- *Regresi SQLite terarah* (set yang sama dengan putaran 2 + `BlueprintDanEnvExampleSejalanTest` + `EntrypointBootTest`): **554 tes: 553 lulus + 1 error** `RiwayatPersetujuanSesiTest::test_modal_riwayat_di_panel_kerender_dengan_alasan_lama` (sama dengan putaran 2: worktree tanpa `.env`/`APP_KEY`; lulus 5/5 bila `APP_KEY` diberikan lewat variabel lingkungan; bukan dari perubahan ini).
- *MySQL lokal* (`asmo_db_test`, `jalankan-test-mysql.ps1`): 11 kelas (PenautanSesiKeOrderTest, KabarTahapAlatTest, PreferensiNotifikasiTest, OrderAlatLintasPelangganTest, PelacakanAlatPelangganTest, IsolasiPerusahaanTest, OrderTest*, ChaosSimpanLembarKerjaTest, AutoclaveStoreTest, PelacakanPaketTest, BlueprintDanEnvExampleSejalanTest) -- **147 tes, 147 lulus**.
- *Mutasi mandiri* (salinan unik di luar worktree): **25 mutan** -- R1 2 (try/catch dilonggarkan di `tentukan`/`catat`), R2 4 (menebak kandidat pertama, ambang
  bergeser, kandidat tak dicatat, daftar kandidat hilang dari catatan), sakelar 7 (created/updated mengabaikan sakelar, sakelar terbalik, bawaan config/blueprint/`.env.example`
  menyala, tahap fisik ikut mati), penautan 12 (diulang terhadap kode baru). Garis dasar hijau. **25 dari 25 terbunuh** oleh asersi. Dua mutan putaran 2 (urutan order
  terlama/terbaru, pemecah `orders.id`) dipensiunkan karena aturannya sudah dihapus.

**Belum.** Gate MySQL penuh dan SQLite penuh (CI yang menjalankan). Backfill sesi LAMA ke item order (keputusan terpisah,
tulis ke produksi; kueri sensus di bagian F). Tahap turunan dan kabarnya belum teruji pada data produksi nyata. Aplikasi Pelanggan perlu memetakan tautan
`pelanggan_paket` dan layar preferensi memuat saklar `tahap_alat` (`docs/perintah-frontend-pelacakan-pelanggan.md`).

## §59 — Beranda "Jejak" pelanggan: hitungan `ringkasan` pasti, `garis_waktu` per alat, tahap terkunci — 14 Nov 2026

**Permintaan (tinjauan Beranda Pelanggan, 14 Nov 2026; `docs/kebutuhan-api-pelanggan.md` §7 di `sidik-pelanggan-mobile`).**
Aplikasi Pelanggan terpaksa menebak karena server tidak memberi: (1) berapa alat yang BENAR-BENAR berlaku (`jumlah_alat`
ikut menghitung `belum_pernah`); (2) "N sertifikat baru" dihitung dari `sertifikat_terbaru` yang dipotong lima; (3) paket
siap diambil hanya terlihat dari tiga paket terbaru; (4) jejak tahap per alat tidak ada di `/beranda` dan `/alat`, jadi
aplikasi menyalin `TahapPaket::garisWaktu` ke Dart (risiko drift).

**Keadaan nyata sebelum perubahan (dibaca dari kode di `origin/main` d8dc320a).**

- `BerandaController` `ringkasan` sudah ada (lima kunci: `jumlah_alat`, `lewat_jatuh_tempo`, `segera_jatuh_tempo`,
  `paket_berjalan`, `notifikasi_belum_dibaca`); `jumlah_alat` = semua alat aktif termasuk `belum_pernah`.
- `sertifikat_terbaru` `limit(5)`, `paket_berjalan` `limit(3)`: pagar daftar, bukan hitungan.
- `sedang_dikerjakan` (§57) hanya lima kunci; `garis_waktu` hanya di `GET /paket/{id}`.
- `TahapPaket::URUTAN` / `LABEL_PELANGGAN` tidak dikunci tes mana pun; salinan Dart-nya bisa melenceng diam-diam.
- `order_items.tahap_fisik` berupa enum (`siap_diambil`, `diserahkan`): kode tahap asing hanya mungkin dari perubahan `TahapPaket`.

**Yang dikerjakan** (branch `feat/api-beranda-ringkasan-20261114`, belum commit; nol migrasi, nol rute, nol kolom).

| Bagian | Isi | Berkas |
|---|---|---|
| **A. `ringkasan` +4 kunci** | `alat_berlaku` (= `status_alat` `terkalibrasi` + `mendekati_jadwal`; keputusan pemilik), `alat_belum_pernah`, `paket_siap_diambil` (tahap paket versi pelanggan = `siap_diambil`, dari item terlihat; prasaring SQL `whereHas('items', tahap_fisik = siap_diambil)`), `sertifikat_baru_7_hari` (terbit, belum digantikan, 7 hari lalu s.d. hari ini, tanpa batas lima). Satu `count()` per angka untuk tiga angka; `paket_siap_diambil` memakai `TahapPaket` yang sama dengan `/paket` (lima kueri tetap, bukan N+1) | `RingkasanBerandaPelanggan` (baru), `BerandaController` |
| **B. `garis_waktu` per alat** | `sedang_dikerjakan` +kunci ke-enam, `TahapPaket::garisWaktu($tahapAlat, untukPelanggan: true)`, bentuk sama dengan `/paket/{id}`; nol kueri tambahan | `PaketAktifAlat`, `AlatPelangganResource` (komentar) |
| **C. Penjaga tahap** | `TahapPaketTerkunciTest`: urutan, label pelanggan, jejak tiap kode (nilai terketik), lipatan pengesahan, enam/tujuh langkah, perilaku kode asing; pesan gagal "BERI TAHU app Pelanggan (salinan Dart ...)" | tes baru |
| **D. Isolasi** | semua angka lewat `LingkupData` (perusahaan + lab); `IsolasiPerusahaanTest` memuat field baru; tanpa Resource baru; tanpa data internal | tes |
| **E. Dokumen** | `docs/kontrak-api-pelanggan.md` §15, `docs/perintah-frontend-pelacakan-pelanggan.md` §6, bagian ini | -- |

**Keputusan.**

1. **`alat_berlaku` = `status_alat` `terkalibrasi` + `mendekati_jadwal` (keputusan pemilik, 14 Nov 2026, atas rekomendasi peninjau).**
   Versi pertama hari yang sama menghitung `terkalibrasi` saja (mengikuti `kebutuhan-api-pelanggan.md` §7a di
   `sidik-pelanggan-mobile`), padahal sertifikat alat `mendekati_jadwal` masih berlaku: nama "berlaku" tidak boleh
   mengecualikannya. Klausa jadwalnya sekarang `tanggal_jatuh_tempo` kosong ATAU `>=` hari ini. **Aplikasi tidak terpengaruh**:
   kalimat "Semua alat Anda berlaku." hanya tercapai bila daftar perhatian kosong, dan alat `mendekati_jadwal` sudah mengisinya
   lewat `segera_jatuh_tempo`. **Teks `docs/kebutuhan-api-pelanggan.md` (repo mobile, baris 269: "`status_alat` = `terkalibrasi`")
   perlu ikut diubah di repo itu**; repo itu tidak saya sentuh.
2. **Jendela `sertifikat_baru_7_hari` = hari kalender, hari ini dan 7 hari ke belakang (8 tanggal), tanggal di depan hari ini
   tidak dihitung.** Sama dengan `hitungSertifikatBaru` di aplikasi (`-7 <= selisih hari <= 0`).
3. **Bentuk `garis_waktu` mengikuti `/paket`** (`kode`, `label`, `lewat`, `sekarang`), bukan kunci `status` baru: satu bentuk, satu sumber.
4. **Kode tahap asing: server dan salinan Dart SENGAJA berbeda.** Server (`garisWaktu()`) menandai `diterima` sebagai `sekarang`;
   salinan Dart tidak menandai langkah mana pun (aplikasi tidak mengarang tik "sekarang" untuk kode yang tidak dikenalnya).
   Keduanya dibiarkan; jejak dari server yang dipakai, salinan Dart hanya cadangan. Kolom `tahap_fisik` berupa enum, jadi kasusnya
   hanya mungkin lahir dari perubahan `TahapPaket`. Terkunci `TahapPaketTerkunciTest`.
5. **Prasaring `paket_siap_diambil`.** `siap_diambil` hanya lahir dari `tahap_fisik` (`TahapPaket::untukItem` menurunkan paling jauh
   `sertifikat_terbit`), jadi kueri hanya memuat paket berjalan yang punya sekurangnya satu item `tahap_fisik = siap_diambil`;
   keputusan akhir tetap `TahapPaket::untukPaket` atas item terlihat. Asumsi dikunci
   `TahapPaketTerkunciTest::siap_diambil_dan_diserahkan_hanya_lahir_dari_tahap_fisik`; hasil tak berubah (kasus tepi di
   `RingkasanBerandaPelangganTest::test_prasaring_paket_tidak_mengubah_hasil_untuk_kasus_tepi`), kueri tetap lima dan tidak
   tumbuh dengan data. **Batas skala belum diukur** (perusahaan dengan ratusan paket berisi item siap).

**Bukti (14 Nov 2026, SQLite in-memory; worktree dengan `vendor` SUNGGUHAN, kelas yang dimuat dibuktikan `ReflectionClass::getFileName()` menunjuk ke worktree).**

- *Merah dulu*: tes baru dijalankan terhadap `BerandaController` + `PaketAktifAlat` dari `origin/main` (di salinan, bukan di worktree): 26 tes, **1 lulus, 10 gagal, 15 error**. Terhadap kode baru: hijau.
- *Tes baru*: `TahapPaketTerkunciTest` 9/9 (termasuk penjaga asumsi prasaring: `siap_diambil`/`diserahkan` hanya lahir dari `tahap_fisik`), `RingkasanBerandaPelangganTest` 14/14 (termasuk kasus tepi prasaring dan tes bahwa prasaring benar-benar menyempitkan muatan item), `GarisWaktuAlatPelangganTest` 12/12 (8 skenario tahap x tiga rute x diadu ke `/paket/{id}`), `IsolasiPerusahaanTest` +1 kasus; `PelacakanAlatPelangganTest` satu kasus lama diubah dari "lima kunci" menjadi "enam kunci" (lima kunci asli dijaga nilai dan urutannya).
- *Regresi terarah*: putaran pertama (sebelum perubahan definisi/prasaring): seluruh `tests/Feature/Pelanggan` + `TahapPaketTerkunciTest` + `PelacakanPaketTest` + `BatasAntarLabTest` **417 tes, 410 lulus, 7 error** -- semuanya `HapusAkunTest` ("No application encryption key", worktree tanpa `.env`); dengan `APP_KEY` dari variabel lingkungan **18/18 lulus**, bukan dari perubahan ini. Putaran akhir (sesudah `alat_berlaku` = terkalibrasi + mendekati, prasaring paket, dan rebase lokal ke `origin/main` 425f4384): Ringkasan + TahapPaketTerkunci + GarisWaktuAlat + Isolasi + PelacakanAlat + StatusAlat + DataPelanggan + PelacakanPaket + KontrakResponsPelanggan **103/103**.
- *Diadu ke jawaban yang sudah ada*: `alat_berlaku`/`alat_belum_pernah` ke jumlah `status_alat` di `/alat` (alat impor, `menunggu_generate`, `dibatalkan`, hari ke-30/31, tanpa jadwal, nonaktif); `paket_siap_diambil` ke jumlah `tahap == siap_diambil` di `/paket`; `garis_waktu` alat ke `garis_waktu` `/paket/{id}`.
- *Mutasi mandiri* (salinan unik di luar worktree, `vendor` salinan sendiri, garis dasar hijau; diulang penuh sesudah perubahan 14 Nov): **42 mutan, 42 terbunuh oleh asersi** (tidak satu pun mati karena galat kompilasi). Angka salah (berlaku tanpa klausa jadwal, `>=` jadi `>`, mendekati dikecualikan lagi, kemarin masih berlaku, `tanggal_kalibrasi_terakhir` diabaikan, status sertifikat diabaikan, nonaktif ikut, paket selesai ikut, "ada satu item siap" menggantikan "paling tertinggal", `jumlah_alat` mengecualikan belum pernah) 10; tanpa scope PT/lab, `customer_id` dari query string, item paket beralat PT lain tak disembunyikan 6; batas 5 sertifikat / 3 paket kembali 2; jendela tanggal (8 hari, 6 hari, masa depan, dibatalkan, pendahulu digantikan) 5; N+1 (item paket tak di-eager-load, sertifikat dimuat satu-satu) 2, yang pertama diadu juga hanya ke tes jumlah kueri (34 -> 54 kueri); urutan kunci/field internal bocor (kunci ringkasan, `nomor_sesi`, label internal) 4; urutan tahap bertukar, label berubah (2), pengesahan tak dilipat, `perlu_diulang` selalu tampil, `lewat` bergeser, kode asing tak lagi jatuh ke `diterima`, langkah pengesahan muncul untuk pelanggan 8; `garis_waktu` per alat hilang 1; prasaring paket (salah status, terlalu sempit, dihapus [mati oleh tes muatan item, bukan oleh hasil], asumsi `tahap_fisik` runtuh di `TahapPaket`) 4.

**Belum.** Gate MySQL penuh dan SQLite penuh (CI). Tes dijalankan di SQLite in-memory saja. Aplikasi Pelanggan belum membaca
`garis_waktu`/`ringkasan` baru di build terpasang (kunci opsional). Hitungan `paket_siap_diambil` memuat paket berjalan yang
punya item siap (lima kueri tetap, prasaring SQL); batas skalanya (ratusan paket berisi item siap) belum diukur.

## §60 — Kunci `asli` di `GET /api/worksheet-templates`: beranda Lab tahu formulir asli yang siap dipindai — 15 Nov 2026

**Permintaan (rencana tombol "Pindai lembar kerja" di beranda app Lab, PR 1 dari 3).** Kesiapan formulir ASLI
(`siap_pindai`, `mode_uji`) hanya bisa dibaca per kode lewat `GET /worksheet-templates/{kode}?kertas=asli`; beranda yang
ingin tahu "ada lembar yang boleh dipindai?" butuh satu panggilan per entri (daftar nyata: **48**, bukan "~29"). Diminta:
satu kunci tambahan per entri daftar, tanpa migrasi dan tanpa mengubah kunci lama.

**Keadaan nyata sebelum perubahan (dibaca dari kode di `origin/main` 7dc0134d).**

- Daftar = `WorksheetScanController::templates()` (`routes/api.php:716`, bukan ~570) → `TemplateLembarKerja::daftar()` (tujuh kunci;
  `siap_pindai` di situ = lembar CETAK bermarker). Terukur (SQLite in-memory, laptop kerja): 48 entri, 113 kueri
  (2–3 per profil, nol tergantung jumlah baris), ±195–228 ms hangat, 10,4 KB.
- Kesiapan asli = `FormulirAsli::cari()` (`siap_pindai` di `:237`, `perlu_konfirmasi_lab` di `:247`, `mode_uji` di `:251` sebelum
  perubahan). `config/ocr.php`: `formulir_asli.mode_uji` = env `OCR_FORMULIR_ASLI_UJI` (bawaan kode `false`, `render.yaml`
  memakunya `"false"`, kedua `phpunit*.xml` `"true"`).
- **`perlu_konfirmasi_lab` ADA sumbernya di server** (perencana menulis tak ditemukan di `app/`): `FormulirAsli.php:247` membacanya dari
  peta formulir, lima peta menyalakannya (`turbidimeter`, `chlorine_meter`, `refractometer`, `conductivity_meter`, `do_meter`), dan
  pemroses pindai menolak formulir itu apa pun saklarnya (`PemrosesScanLembarKerja.php:715`). Jadi kuncinya DIKIRIM, tidak dihilangkan.
- 55 peta + 39 draf di `database/ocr-templates/asli/`, **nol yang `terverifikasi: true`**: produksi (saklar mati) = tidak ada yang boleh dipindai.

**Yang dikerjakan** (branch `feat/api-templat-asli-20261114`, belum commit; nol migrasi, nol rute, nol kolom, nol kunci lama berubah).

| Bagian | Isi | Berkas |
|---|---|---|
| **A. Sumber tunggal** | `FormulirAsli::cari()` dipecah: badan dipindah ke `cariDariProfil()` (perilaku `cari()` tak berubah, `$cetakBawaan` opsional); `ringkasanUntukDaftar()` memanggil `cariDariProfil()` dengan lembar yang SUDAH dibangun daftar dan menyalin lima nilai dari array yang sama dengan `?kertas=asli`. Tidak ada aturan kesiapan baru | `FormulirAsli` |
| **B. Titik sambung** | `TemplateLembarKerja::daftar($konteks, ?callable $tambahan = null)`: kunci tambahan ditempel SESUDAH ketujuh kunci lama (`+`, kunci lama menang). Tanpa `$tambahan` keluarannya persis lama. Callback, bukan `FormulirAsli` di sini, karena `FormulirAsli` sudah bergantung ke kelas ini | `TemplateLembarKerja` |
| **C. Rute** | `templates()` memasang `asli` memakai konteks organisasi yang sama dengan `template()` | `WorksheetScanController` |
| **D. Tes** | `DaftarTemplateAsliTest` (12 tes) | tes baru |
| **E. Dokumen** | `docs/perintah-frontend-templat-asli.md`, pointer di `docs/perintah-frontend-ocr-lembar-kerja.md` §1 dan `docs/SPEC-ocr-template-lokal.md` §6, bagian ini | -- |

**Bentuk (tiap entri, kunci ke-8):** `asli: {ada, kode_dokumen, revisi, siap_pindai, mode_uji, perlu_konfirmasi_lab}`.
`ada: false` (404 di `?kertas=asli`) = semua bendera `false`, kode/revisi `null`.

**Keputusan.**

1. **`ada: false` memaksa `mode_uji: false`.** `mode_uji` di `?kertas=asli` adalah nilai saklar global; untuk kode tanpa formulir yang
   bisa dibuka, "boleh dicoba" tidak bermakna dan akan menyalakan tombol di beranda untuk jenis yang tak punya apa pun.
2. **`perlu_konfirmasi_lab` dikirim, tidak diturunkan di klien.** Aturan "boleh" yang selaras server:
   `ada && !perlu_konfirmasi_lab && (siap_pindai || mode_uji)`. Saklar mati di produksi → **0 dari 48** boleh (tombol tersembunyi);
   saklar nyala (build uji) → 40 dari 48 (45 ada, 5 perlu konfirmasi).
3. **Daftar menjawab "tanpa alat dan tanpa kode FM".** Template ber-banyak formulir (Micrometer 0522.A–D) dijawab `ada: false` persis
   seperti `?kertas=asli` (404: server tidak menebak). `gas_detector` dan `height_gauge` memang belum punya peta. Tiga entri `ada: false`
   dari 48; keputusan "perlu tahu formulir apa saja yang ada per template?" sengaja tidak diambil di sini (akan menambah kunci di luar
   permintaan) — lihat Belum.
4. **Tidak ada tembolok.** Biaya ditimbang di bawah; tembolok per proses hanya menyelamatkan pembacaan draf yang dipakai bersama (45 pembacaan
   untuk 39 berkas draf berbeda; lima Enclosure berbagi satu draf) dan berisiko basi karena tes dan lab menulis ulang peta di proses yang
   sama; tembolok lintas permintaan akan jadi sumber kebenaran kedua untuk `siap_pindai`. Klien cukup meng-cache daftar (isinya hanya
   berubah saat deploy).
5. **`kode_dokumen` di daftar (cetak, `…-0509_Rev.4`) dan `asli.kode_dokumen` (`…-0509` + `revisi: "4"`) bukan string yang sama**, tapi
   untuk ke-45 entri `ada` sama setelah `_Rev.n` dipisah (diperiksa tes sementara 15 Nov, nol beda). Klaim perencana yang belum
   terverifikasi itu sekarang terverifikasi, dengan catatan bentuknya.

**Biaya (14–15 Nov 2026, SQLite in-memory, laptop kerja lemah, CLI tanpa opcache; BUKAN angka produksi).**

| | Sebelum | Sesudah |
|---|---|---|
| Kueri daftar | 113 | **115** (+2) |
| Waktu hangat | ±195–228 ms | ±430–520 ms |
| Ukuran respons | 10.404 B | 16.751 B |

- **+2 kueri, tetap dan tidak tumbuh dengan data**: satu-satunya profil yang `cari()` bangun dua kali adalah Anak Timbangan 0541 Rev.0 (peta mencetak
  X1–X3, bawaan profil 1; 2 kueri per pembangunan), sama dengan `?kertas=asli`. Dipaku tes `test_jumlah_kueri_tetap`: `<=` kueri daftar lama + 2, dan
  jumlah yang sama sesudah 25 baris `standards` + 10 alat ditambahkan. Profil ke-N yang kelak butuh pembangunan kedua akan menggagalkan tes itu, sengaja.
- **Biaya tambahan ≈ 220–228 ms per permintaan di mesin ini**; baca dan urai berkas (55 peta + 46 draf, ±1,6 MB draf) ≈ 81–104 ms, sisanya
  pencocokan titik→kotak di `cari()`. Ditimbang dan **tidak dibatasi** dengan tembolok (keputusan 4); batasnya statis (jumlah berkas formulir,
  bukan jumlah data lab). Kalau terukur lambat di produksi, jalan keluarnya: tembolok sisi klien, atau mempercepat `kotakTunggal()` (bukan
  perubahan perilaku, tapi menyentuh `cari()` yang dipakai pindai), atau lapis tembolok berkunci isi berkas — masing-masing keputusan terpisah.

**Bukti (15 Nov 2026, SQLite in-memory; worktree dengan `vendor` SUNGGUHAN, kelas yang dimuat dibuktikan `ReflectionClass::getFileName()` menunjuk ke salinan).**

- *Tes baru*: `DaftarTemplateAsliTest` 12/12 (bentuk & tipe enam kunci; kunci lama sama nilai dan urutan dengan `daftar()` tanpa tambahan; `asli` = `?kertas=asli` untuk
  tiap dari 48 kode; saklar mati; saklar nyala; `perlu_konfirmasi_lab` dari peta; formulir terverifikasi → `siap_pindai: true` terlepas dari saklar;
  tidak terverifikasi; Micrometer tidak ditebak; kueri tetap; isolasi lintas lab; pagar akses).
- *Regresi terarah*: `DaftarTemplate*` + `TemplateFormulirAsli` + `FormulirAsliPengulanganKertas` + `LembarKerjaTidakBocor*` + `IdentitasTabelUnik` +
  `PindaiFormulirAsli` + `GeometriFormulirAsliSemua` + `BatasAntarLab`: **972 tes lulus** (605.152 asersi).
- *Mutasi mandiri* (salinan unik di luar worktree, `vendor` salinan sendiri, garis dasar 12/12 hijau; salinan dihapus sesudahnya): **15 mutan, 14 terbunuh oleh
  asersi** (tidak satu pun karena galat kompilasi), **1 selamat dan ekuivalen**. Pemetaan saklar (`mode_uji` selalu `true`, dibalik, `siap_pindai` ikut `mode_uji`,
  `mode_uji` menyala untuk kode tanpa formulir) 4/4; kesamaan dengan `?kertas=asli` (`perlu_konfirmasi_lab` dibuang, `revisi` kosong, kode bersufiks `_Rev.n`,
  `jumlah_pengulangan` diteruskan) 4/4; kunci lama (satu kunci hilang, `asli` di depan, `jumlah_sel` dihitung dari hal lain) 3/3; isolasi & N+1 (konteks tanpa
  organisasi, lembar dibangun ulang tanpa memakai `$cetak` milik daftar, pembangunan kedua tanpa organisasi) 3/3. **Dua temuan dari mutasi**: (1) mutan
  `jumlah_sel` SELAMAT di putaran pertama karena tes kunci-lama membandingkan ke `daftar()` yang sama dengan yang dimutasi; tes diperkuat dengan pembanding dari rute detail
  (`versi`, `kode_dokumen`, `judul`, `siap_pindai`, `alasan_belum_siap`, `count(sel)`), lalu terbunuh. (2) Mutan "kode FM diminta diambil dari profil" selamat dan
  **ekuivalen pada data sekarang**: jalur "diminta" memilih peta yang sama dengan jalur bawaan selama kode profil cocok persis, yang berlaku untuk ke-48 kode; tidak ada
  tes yang bisa membedakannya tanpa menciptakan peta palsu. Mutan `jumlah_pengulangan` hanya terbunuh oleh tes kueri (+106 kueri), bukan oleh tes kesamaan
  (data nyata tidak membedakan).

**Belum.** Gate MySQL penuh dan SQLite penuh (CI): tes dijalankan di SQLite in-memory saja, terarah. Belum diukur di server produksi. Belum ada jawaban
untuk "template ber-banyak formulir ada formulirnya atau tidak" di daftar (butuh kunci tambahan seperti `jumlah_formulir`; keputusan pemilik/mobile).
Nomor §60 dipilih berdasarkan `origin/main` 7dc0134d; bila PR lain sudah memakainya, ganti nomor saat rebase.

## §61 — Paket CRUD: kategori alat, arsip draf, edit/batal penugasan — 18 Nov 2026

**Permintaan (pemilik proyek, 18 Nov 2026):** "sistem CRUD penting di setiap fitur"; aplikasi Lab pekan ini tuntas tanpa celah.
Audit CRUD menemukan tiga celah di API (API Berkas arsip, Order, dan Teknisi sudah lengkap — yang belum cuma aplikasinya):
(1) kategori alat hanya `GET`, (2) penugasan tanpa edit/batal, (3) draf lembar kerja tanpa jalan membuang (K11).

**Keputusan bawaan orkestrator (pemilik boleh membatalkan; semuanya ditulis di kontrak `docs/perintah-frontend-crud-lengkap.md`):**

- **Kategori** = buat / ubah nama / nonaktifkan / aktifkan / hapus-yang-tidak-dipakai; Master Data + super admin; nama unik per organisasi
  (tanpa beda huruf besar-kecil & spasi ganda). `kode` diturunkan server dari nama dan tidak pernah berubah. **Nonaktif ≠ dihapus:** nonaktif
  boleh walau dipakai alat, alat lama tetap menampilkannya, tapi tidak ditawarkan di form baru (alat, penugasan, nama alat baru). Hapus
  hanya bila tak dipakai alat (termasuk yang sudah dihapus), kemampuan CMC, baris penugasan, metode, rumus → `422 kategori_dipakai`.
  Kolom baru **satu**: `equipment_categories.nonaktif_pada` (tidak ada sumbu lain yang cocok; `deleted_at` akan membuat alat lama kehilangan
  kategorinya).
- **Draf (K11 DIJAWAB bawaan):** bukan `DELETE`, tapi **arsipkan** — hanya status `draft`, alasan wajib, pembuatnya atau Master Data/super
  admin, Master Data bisa memulihkan; `raw_measurements`, hasil hitung, dan nomor sesi tidak tersentuh (ISO/IEC 17025 7.5.2); nomor sesi
  tidak dipakai ulang. Kolom baru **satu**: `calibration_sessions.deleted_at`; alasan/pelaku/waktu di `audit_logs` (aksi `diarsipkan`).
  Sesi yang sudah dikirim/disetujui → `422 bukan_draf` (jalur koreksinya tetap pengembalian/revisi).
- **Penugasan** = edit (`PUT`) + batal (`POST .../batalkan`, alasan wajib) hanya selama `aktif`; batal tidak menghapus apa pun; progres
  teknisi (`jumlah_selesai`, catatan baris) tidak pernah tertimpa dan baris yang sudah dikerjakan tidak bisa dibuang.
- Rumus baru dan CMC **tidak** lewat API baru (tetap Lembar Hitung Studio + gerbang paritas).

**Yang SENGAJA dijaga (ditegakkan di server, bukan di tombol):** peran (`role:` + `MatriksIzin` kunci baru `kategori.kelola`,
`kalibrasi.arsipkan`, `kalibrasi.pulihkan`, `penugasan.ubah`, `penugasan.batalkan`), isolasi lab (404, dicatat bila lintas lab),
pemisahan wewenang & aturan peran di AGENTS.md tidak dilonggarkan, jejak audit (aksi baru `diarsipkan`/`dinonaktifkan`/`diaktifkan`/
`dibatalkan`).

**Pelajaran 18 Nov yang dipasang:** `audit_logs.note` hanya `string(500)`; alasan dibatasi **400 karakter** (hitungan karakter, bukan byte)
lewat `App\Support\CatatanAlasan`, dan `BatasPanjangAuditCrudTest` membaca panjang kolom langsung dari berkas migrasi (SQLite tidak
memeriksa panjang `varchar`, jadi test Feature biasa tidak bisa menangkapnya).

**Efek samping yang disengaja:** `CalibrationSession` kini `SoftDeletes` (pembangkit `nomor_sesi` dan replay `client_request_id` memakai
`withTrashed()`; `sertifikat:sapu-data-contoh` tetap hapus-permanen lewat `forceDelete()`).

**Belum.** Gerbang MySQL (CI shard) dan suite SQLite penuh; hanya test terarah di SQLite. `GET /calibrations/{id}` untuk draf terarsip tetap
404 (daftar arsip memuat ringkasan). Aplikasi (mobile) belum memakai kontrak ini.
Nomor §61 / G38 dipilih berdasarkan `origin/main` 7e510410 (sesudah PR #276); bila PR lain sudah memakainya, ganti nomor saat rebase.

## §48 — Studio Data Acuan: "Excel kedua" di panel desktop (CR-48) — 8 Okt 2026

**Permintaan pemilik (8 Okt 2026):** satu layar di laptop/PC yang rasanya seperti workbook
master, tempat data acuan olah data tiap alat diubah langsung. Data acuan di sini mencakup nilai
standar, koreksi, U standar, drift, pita CMC, tabel MPE, konstanta metode, dan bentuk lembar.
Begitu sebuah versi disahkan, server memakainya untuk menghitung, jadi semua HP dan laptop ikut
tanpa install ulang.

**Rujukan rinci:** `docs/studio-data-acuan/` — `00-CR-Impact-Analysis.md` (dampak ke DB, API, izin,
data lama, app lama), lalu 01–08 dan Lampiran A. Sesuai §Alur Kerja poin 1 di `AGENTS.md`, PRD
yang mengikat adalah § ini. Berkas 01-PRD dan seterusnya adalah rincian. Urutan kalau bertentangan:
`AGENTS.md`, lalu § ini, lalu paket.

**Batas yang tidak ikut berubah:**
- Studio hanya mengubah **lapis 1** (data acuan) dan **lapis 3** (bentuk lembar).
- **Lapis 2** (rumus, struktur budget, koefisien sensitivitas) tetap kode dan test rekonsiliasi
  master. Lapis 2 diubah lewat `prompts/P9-ubah-rumus-master.md`, tidak dari layar.
- Tidak ada versi yang berlaku tanpa simulasi dan pengesah orang kedua.
  (**Dicabut 15 Des 2026 (keputusan pemilik, arahan Pak Rohman: tim mau cepat)**: simulasi hanya info, tanpa pengesah kedua.)
- Sertifikat terbit tidak pernah dihitung ulang. Stempelnya `paket_acuan_versi_id`, di samping
  `formula_version_id`.
- Server tetap satu-satunya database.

### Keputusan K-48

Pemilik memilih (8 Okt 2026): **default untuk ketujuhnya.**

| ID | Pertanyaan | Jawaban |
|---|---|---|
| K-48-01 | Lapis 2 (rumus) boleh diubah dari UI lewat mesin ekspresi? | **Tidak.** Fase 1–3 tanpa itu; aturan keras §Olah data `AGENTS.md` tetap utuh |
| K-48-02 | Alat pilot | **Micrometer** (00 §5). pH jadi alat kedua, untuk membuktikan langkah "ekstrak konstanta PHP" |
| K-48-03 | Pengesah versi data acuan | **`super_admin`**, tidak pernah penyunting atau pengaju versi itu |
| K-48-04 | Versi baru berlaku menurut apa | **`tanggal_kalibrasi` sesi**, sama dengan `RumusKalibrasi::versiUntukSesi()` |
| K-48-05 | Master Data boleh menyunting tanpa mengajukan (draf pribadi) | **Boleh.** Draf tidak berpengaruh ke apa pun |
| K-48-06 | Teknisi boleh melihat tabel acuan aktif | **Boleh**, baca saja, tanpa riwayat draf |
| K-48-07 | Toleransi uji pembanding per alat | **Ditetapkan Lab per alat** (06 §3). **Belum ada yang diisi**, jadi belum ada alat yang boleh disebut selesai |

**Akibat K-48-03 yang harus dijaga di P2.** `super_admin` hari ini hanya boleh baca, kecuali
empat rute di §Keadaan nyata `super_admin` (`AGENTS.md`). Mengesahkan versi berarti menambah grup
rute tulis saudara seperti `sahkan` sertifikat (pola §40). Middleware `lolosBacaSuperAdmin` tidak
boleh dilonggarkan. `PemisahanWewenang` diperluas ke penyunting dan pengaju versi, tanpa
pengecualian (K-30-03). K-48-03 berlaku untuk data acuan saja; K4 tentang sertifikat tidak ikut
terjawab.

### P0 — persiapan (8 Okt 2026, branch `feat/studio-data-acuan`)

- Dokumen 00–08 dan Lampiran A diambil dari branch `docs/studio-data-acuan` (`023d366`), tidak
  ditulis ulang. Isinya identik dengan paket.
- Paket dipasang di `docs/studio-data-acuan/`: `katalog/` (32 paket), `alat-bantu/`, `prompts/`.
- `validasi_katalog.py` terhadap blob git `HEAD`: **LULUS**. Cakupan 15.738/15.738 sel di 21 paket
  ber-JSON, nol drift. Dijalankan pada working copy Windows, delapan JSON tampak DRIFT. Isinya
  sama byte-per-byte dengan blob sesudah CR dibuang; yang beda hanya akhir baris CRLF dari
  `core.autocrlf=true`. Katalog **tidak** dibangun ulang, karena membangun ulang di mesin ini
  justru menanam sha256 versi CRLF.
- `database/data/manifest-workbook-micrometer.json`: sha256 keempat workbook terenkripsi asli,
  tanggal ubah 4 Sep 2026. **Isi .xlsm = JSON, terbukti 8 Okt 2026.** Keempat berkas didekripsi
  ke folder sementara di luar repo, `gen-tabel-standar-micrometer.py` dijalankan ke sana, dan
  `git diff --ignore-cr-at-eol --exit-code` pada `tabel-standar-micrometer.json` kosong. Jadi
  versi 1 Micrometer di P1 boleh dibangun dari JSON itu.
- Validator dan pembangun katalog kini menormalkan CRLF sebelum hash, jadi validator LULUS
  langsung di folder kerja Windows.
- Pertanyaan untuk Lab (toleransi uji pembanding Micrometer, konfirmasi K-48):
  `docs/pertanyaan-lab-studio-acuan.md`.
- Tidak ada perubahan di `app/`, migrasi, atau test.

### P1 — fondasi server (8 Okt 2026, berjalan)

Rencana disetujui pemilik 8 Okt dengan empat penyimpangan dari prompt P1:

1. **P1 hanya membuat 3 dari 6 tabel rancangan**: `paket_acuan`, `paket_acuan_versi`,
   `paket_acuan_suntingan`. `simulasi_acuan` dan `simulasi_acuan_sesi` menyusul di P2,
   `unggahan_workbook` di P5. Kolom `calibration_sessions.bentuk_versi_id` menyusul di P6.
2. **Data dari DB hanya dibaca di jalur yang menstempel.** Di luar lingkup versi,
   `TabelStandarMicrometer` tetap membaca JSON. Alasannya: Dial Indicator memakai balok ukur
   Micrometer, dan versi baru Micrometer tidak boleh mengubah angka Dial Indicator tanpa stempel.
   Menyimpang dari kalimat ADR-04 "fallback JSON hanya di testing".
3. **Izin P1 hanya `data-acuan.lihat`.** Izin tulis lahir bersama rutenya di P2/P6.
4. Peta `PARAMETER` di `SapuRuteIsolasiOrganisasiTest` ditambah nama parameter rute baru.

**Alasan kolom stempel `uncertainty_calculations.paket_acuan_versi_id`:**
- Versi yang dipakai harus tercatat saat hasil dihitung. Mencari ulang dari `tanggal_kalibrasi`
  tidak cukup, karena rentang berlaku berubah sesudahnya (versi baru menutup rentang lama, versi
  bisa ditarik, versi terjadwal bisa bertanggal mundur).
- Menaruhnya di JSON `type_b_components` tidak cukup: tanpa FK tidak ada integritas, dan tanpa
  index tidak bisa menjawab "hasil mana yang dihitung dengan versi X" (dasar simulasi P2 dan
  penahan terbit saat versi ditarik).
- Polanya sama dengan `formula_version_id`: nullable, `nullOnDelete`. `null` = dihitung dari JSON.
- `bentuk_versi_id` ditunda karena di P1 belum punya penulis maupun pembaca.

**Versi 1 Micrometer terbukti setara master:** isi `.xlsm` = `tabel-standar-micrometer.json`
(8 Okt, lihat P0 di atas), jadi versi 1 yang dibangun dari JSON itu setara workbook.

**Status:** B1 data layer selesai (`f3b1b7b`). B2 selesai: `SumberAcuan`, `acuan:impor-awal`,
`skemaAcuan()` Micrometer (8 lembar, 175/175 daun JSON). Versi 1 kanonik sha256
`ba1fa153808d125a2ff1e54ca3589e25c723b59ccb23a68df7372862ef56f585`. B3 selesai:
`PenentuVersiAcuan` + stempel di store/update/preview/hitung-ulang + validator (`versi_acuan_ditarik`
PERINGATAN, `versi_acuan_tanpa_stempel` INFO). Dengan `DATA_ACUAN_SUMBER=json` stempel ditulis
`null`, bukan "tetap ditulis" seperti 07 §2 tahap 3: stempel yang menunjuk versi yang tidak
benar-benar dipakai lebih buruk daripada null. B4 selesai: izin `data-acuan.lihat`, tujuh rute
`GET /api/data-acuan/*` (daftar paket, detail, berlaku, garis waktu, versi, banding, riwayat sel;
teknisi hanya versi aktif, organisasi lain 404), `versi_acuan` + ETag/304 di lembar-kerja, kunci
`paket_acuan_versi` di perhitungan, validasi, dan snapshot (`VERSI` snapshot tetap 1). Kontrak:
`docs/kontrak-api.md` §15. `RuteInternalMenolakRoleLainTest` dan `BatasAntarLabTest` ikut
ditambah fixture rute baru; tidak ada asersi yang diubah.

**Tinjau P1 (9 Okt):** peninjau dan penjaga angka sama-sama LULUS. Angka dari JSON dan dari versi 1
DB identik bit per bit untuk keempat rentang Micrometer, pipeline 4 sesi seeder, dan 49 sesi alat
lain (termasuk Dial Indicator). Perbaikan putaran 1:
- Snapshot sertifikat hanya memuat `paket_acuan_versi` bila berstempel, supaya
  `sertifikat:bangun-ulang` tidak menulis ulang semua sertifikat lama.
- `GET /data-acuan/paket/{kode}/berlaku` untuk teknisi memberi alasan generik tanpa status atau
  tanggal versi yang tidak aktif.
- `kalibrasi:hitung-ulang` mencetak peringatan bila stempel dilepas karena sumbernya `json`.
- Test untuk tiga kode 422 di banding dan untuk cabang `untukSesiTersimpan`.

**Dibawa ke P2** (belum dikerjakan, tidak berdampak selama hanya ada versi 1):
- `lembar-kerja` memilih versi dengan tanggal hari ini, sedangkan simpan memakai
  `tanggal_kalibrasi`. Baris Micrometer dipetakan ke nominal cetak lewat posisi, dan klien tidak
  mengirim balik sha versi. Versi yang mengubah `titik_pra_cetak` bisa menggeser nominal tanpa error.
- Template OCR (`TemplateLembarKerja`) dan `dalamLingkupAkreditasiSesi` di
  `CertificateSnapshotBuilder` membaca di luar lingkup versi, jadi memakai JSON.
- Validator diam bila stempel tidak seragam antar titik (yang muncul hanya `hitung_ulang_beda`
  dengan penyebab yang salah) dan bila stempel menunjuk versi organisasi atau paket lain. Perlu
  temuan PERINGATAN sendiri. `ringkasanStempel` hanya mengecek organisasi, tidak `kode_profil`.
- Belum ada penjaga bahwa isi versi yang sudah terkunci tidak boleh diubah atau dihapus. Pengecekan
  `isi_sha256` di `SumberAcuan` hanya terjadi saat cache miss.

**Perlu dicek di .xlsm oleh pemilik:** asal `PERHITUNGAN!H23` untuk balok khusus 101,6 dan
200 mm serta nilai `lainnya`, dan `INPUT DATA!F5` untuk ambang kapasitas pita CMC. Keduanya baru
berbukti dari komentar kode.

## §49 — Sidik Studio: aplikasi terpisah, pusat kendali data & olah data — 9 Okt 2026

**Permintaan pemilik (9 Okt 2026):** Studio bukan menu di aplikasi lapangan. Sidik Studio adalah
aplikasi tersendiri yang menggantikan workbook Excel master dan akses MySQL bagi orang lab. Dari
situ cara olah data tiap alat (46 alat, bisa bertambah) diatur dan disunting, dan hasilnya langsung
dipakai API serta aplikasi lapangan. Contoh yang ditunjukkan pemilik: lembar "CALIBRATION BUDGET
UNCERTAINTY" workbook Volumetric Glassware (Pipet Ukur).

§ ini **mengubah tiga batas §48**. Bagian §48 yang tidak disebut di bawah tetap berlaku.

**Keputusan pemilik (9 Okt 2026, dijawab lewat pilihan terstruktur):**

| Kode | Pertanyaan | Keputusan |
|---|---|---|
| K-49-01 | Platform | Aplikasi Flutter **terpisah**: nama, ikon, identitas, dan desain berbeda total dari aplikasi lapangan. Dibangun untuk Windows dan tablet Android. |
| K-49-02 | Rumus (lapis 2) | **Boleh disunting langsung di Studio** lewat editor rumus mirip Excel dan mesin hitung di server, dengan versi, simulasi, dan pengesahan. Mengubah §48 "Lapis 2 tetap kode" dan `AGENTS.md` §Olah data butir 1. |
| K-49-03 | Cakupan | **Semua tabel database**, bukan hanya olah data. Invarian tetap berlaku (lihat bawah). |
| K-49-04 | Mesin rumus | `phpoffice/phpspreadsheet` (Calculation engine kompatibel Excel). |
| K-49-05 | Pengesah versi rumus & data acuan | `super_admin`, dan wajib orang kedua: berbeda dari pembuat draf (`PemisahanWewenang`). **Dicabut 15 Des 2026 (keputusan pemilik, arahan Pak Rohman: tim mau cepat)** |
| K-49-06 | Hapus dari Studio | **Tidak ada hapus permanen.** Studio hanya mengarsipkan (soft delete) dengan riwayat. Hapus permanen tetap lewat `docs/aturan-akses-database.md` butir 4. |
| K-49-07 | Agregasi budget (u_c, veff Welch–Satterthwaite, faktor k), lantai CMC, PASS/FAIL | **Ikut bisa disunting per alat di Lembar Hitung.** Mengubah `AGENTS.md` §Profil kalibrasi ("tetap di kelas bersama") untuk alat yang punya Lembar Hitung aktif, dengan syarat di bawah. Dijawab pemilik 9 Okt 2026 lewat pilihan terstruktur; menjawab Q-49-10. |
| K-49-08 | "Sama persis dengan Excel" | **Dua mode.** (a) **Asli Excel**: tata letak dan angka persis workbook master (nama sheet, baris/kolom, alamat sel, merge, lebar, format), untuk melihat dan mencocokkan. (b) **Rapi**: sheet standar per alat (MASUKAN/ACUAN/KONSTANTA/PERHITUNGAN/BUDGET), untuk menyunting. Isi sheet **DATABASE dan SERTIFIKAT** (data pelanggan & sertifikat) **tidak diekstrak dan tidak disimpan**; lembarnya tetap terdaftar dengan tanda `dikecualikan`, alasan, dan tautan ke tabel `customers` / `certificates`. Pemilik, 13 Okt 2026. |
| K-49-09 | Prioritas | Tampilan **Asli Excel baca-saja dimajukan** ke tahap baru **S1b** (sesudah S1, sebelum S2). Edit rumus tetap S5. Pemilik, 13 Okt 2026. |
| K-49-10 | Cakupan Asli Excel | **Semua alat**, bukan pilot: 57 `.xlsm` di Downloads + subfolder `suhu\` (berkas kunci `~$` dilewati), ditambah ekspor CSV di repo. Database = semua tabel (menegaskan K-49-03). Pemilik, 13 Okt 2026. |
| K-49-11 | Berkas `.xlsm` asli | **Ikut disimpan, apa adanya**: byte asli yang masih TERENKRIPSI, tidak pernah versi terdekripsi, di disk privat (`local` → `storage/app/private/workbook-master/{organization_id}/{sha256}.xlsm`), dengan disk, path, sha256, dan ukuran di baris workbook. Sandi tidak pernah disimpan atau dilog. **Membalik Q-49-06** ("berkas tidak disimpan"). Isi DATABASE/SERTIFIKAT tetap tidak diekstrak (K-49-08) — **dicabut K-49-12**. Pemilik, 13 Okt 2026, saat menyetujui rencana S1b. |
| K-49-12 | Data pelanggan di workbook | **Ditampilkan apa adanya**, termasuk isi sheet DATABASE, SERTIFIKAT (+ `(n)`, `STYLE n`, `Certificate (n)`), `konsep`, dan blok identitas pelanggan di INPUT DATA, untuk sumber `.xlsm` **dan** `.csv`. **Mencabut pengecualian isi K-49-08** (dan menutup risiko terbuka S1b soal redaksi INPUT DATA: tidak diredaksi). Lembar itu tetap ditandai `tautan_tabel` (`customers` / `certificates`) dengan `dikecualikan = false`. Batasnya pindah ke penyimpanan: berkas & DB tetap di luar repo (repo PUBLIC — test memakai fixture sintetis), dan API mengurung isinya per organisasi (lab lain 404). Penahan `--saya-paham-data-pelanggan` dicabut. Pemilik, 13 Okt 2026. |
| K-49-13 | Satu master per jenis | **Studio HANYA berisi master asli, SATU master aktif per jenis/varian**; olah data/pekerjaan tidak pernah masuk Studio. Impor master baru untuk jenis yang sama = **mengganti** yang aktif, yang lama disimpan sebagai **riwayat tersembunyi** (bisa dibuka), tidak dihapus. Varian beda rentang/standar = jenis berbeda (Micrometer 4 rentang, Timbangan gram/kg/substitusi, Enclosure Constant-Yokogawa vs Recorder, dst.). Implementasi: `workbook_master.kunci_jenis/aktif/versi/digantikan_oleh_id/diarsipkan_pada`, `studio:impor-workbook --gantikan/--kunci-jenis`, `studio:rapikan-workbook` (riwayat/aktifkan/arsip, tanpa hapus), `GET /api/studio/workbook/{w}/riwayat`; kontrak `docs/kontrak-api.md` §16. Pemilik, 15 Okt 2026. |
| K-49-15 | Kendali Studio & proteksi lembar Excel | **Kendali Studio ada di `super_admin`**; di bawahnya Master Data (`admin`); `teknisi` pegawai biasa. (1) `super_admin` boleh memakai semua fitur Studio, termasuk `POST …/hitung` (sudah jalan sejak tahap C, dikonfirmasi). (2) **Proteksi sheet Excel dihormati:** di lembar yang dilindungi di `.xlsm` asli, sel TERKUNCI tidak bisa disunting di simulasi Studio oleh admin atau peran lain selain `super_admin` (server menolak 422 `sel_terkunci`); `super_admin` boleh menyunting semuanya; sel tidak terkunci tetap mengikuti aturan yang ada (xlsm + berkas asli tersimpan + izin `workbook.hitung`). (3) Dicatat, sudah jalan: berkas asli tanpa sandi disimpan **terenkripsi kunci aplikasi** (`*.enc`) — **membalik "apa adanya" K-49-11** untuk berkas tanpa sandi; `tersembunyi` tetap teks (`tidak`/`hidden`/`veryHidden`); workbook bersandi perlu disiapkan ulang (`php artisan studio:siapkan-hitung <id>`, sandi pemilik) sesudah cache model hitungnya disapu karena 30 hari tidak dipakai. Implementasi: format kanonik 5 (`tata_letak.dilindungi`, `tata_letak.sel_tidak_terkunci`), `ProteksiLembar`, detail `boleh_edit_sel_terkunci`; kontrak `docs/kontrak-api.md` §16. Pemilik, 15 Okt 2026. |

**Syarat K-49-07** (penjabaran gerbang paritas dan simulasi di atas, bukan aturan baru): setiap
Lembar Hitung lahir dari templat yang memuat blok agregasi GUM bawaan, setara `GumCalculator`
(`uc = √Σ(ui·ci)²`, Welch–Satterthwaite dengan penyebut **jumlah** semua baris, `k` = t-quantile
0,975 dengan derajat bebas `floor(veff)`, lantai CMC, PASS bila `|error| + U ≤ toleransi`). Versi
pertama tiap alat tetap wajib lolos gerbang paritas, jadi blok bawaan itu harus identik dengan
jalur sekarang. `GumCalculator` tetap menghitung agregasi bersama untuk setiap sesi yang dihitung
lembar, sebagai **pengawas**: bila hasil lembar beda, simulasi menampilkan selisihnya dan validator
memberi PERINGATAN berkode (`agregasi_beda_dari_gum`) yang terbaca di jejak sesi, dan penyimpangan
itu wajib punya catatan sumber (`AGENTS.md` §Olah data butir 4). Tidak memblokir, karena pemilik
mengizinkan suntingan, tetapi tidak boleh diam. Kesalahan master yang sudah diketahui (mis. veff
Volumetric Fixed yang dibagi satu baris `K43`, `docs/pertanyaan-lab-volumetric.md` no. 1) tidak
otomatis ditiru: lembar pertama memakai blok bawaan; meniru master butuh versi baru, simulasi,
pengesahan, dan jawaban lab. Spike S0a (10 Okt 2026) menjawab soal t-quantile: `TINV`/`T.INV.2T`
bawaan mesin rumus tidak dipakai (2.162,91 ms pada df 10⁶); `k` di lembar memakai fungsi kustom
`SIDIK.KFAKTOR` yang identik bit dengan `GumCalculator`, dan simpangan baku memakai `SIDIK.STDEV`
(STDEV bawaan satu lintasan, selisih sampai 6,7e-8). Rincian: `docs/sidik-studio/03-SDD.md`
ADR-49-02 dan §6.4.

**Syarat yang membuat K-49-02 aman** (berlaku untuk setiap versi rumus yang dibuat di Studio):
1. Server tetap satu-satunya tempat menghitung. Studio menyunting; server mengevaluasi untuk
   pratinjau, simulasi, dan sesi nyata.
2. Rumus disimpan sebagai "Lembar Hitung" (sheet, sel, rumus, named range, pengikat input dan
   output) di `formula_versions` (`sumber = database`), dengan isi kanonik dan sha256. Versi yang
   sudah dipakai satu sesi saja tidak boleh diubah atau dihapus, hanya dipensiunkan.
3. **Gerbang paritas.** Versi Lembar Hitung pertama untuk sebuah alat baru boleh aktif bila
   hasilnya sama dengan profil PHP saat ini (nilai antara, U, angka cetak, keputusan) pada semua
   sesi tersimpan dan vektor master. Pemeriksaannya dilakukan pihak independen (penjaga angka).
4. Versi berikutnya: draf, lalu simulasi ke semua sesi tersimpan (apa yang berubah, berapa, dan
   apakah angka cetak berubah), lalu pengesahan orang kedua, lalu berlaku untuk sesi baru menurut
   `tanggal_kalibrasi` (**Dicabut 15 Des 2026 (keputusan pemilik, arahan Pak Rohman: tim mau cepat)**: tanpa pengesahan kedua, simulasi info). Sertifikat terbit tetap memakai versi yang distempelkan padanya.
5. Setiap versi wajib mencatat sumbernya (nomor IK, sel master, keputusan siapa dan kapan) di log
   metode append-only. Penyimpangan dari master tetap dicatat di `type_b_components`
   (`AGENTS.md` §Olah data butir 4).

**Invarian yang tidak ikut longgar walau Studio mengelola semua tabel:** nilai isian teknisi tidak
pernah dihapus (koreksi menyimpan nilai lama dan baru); `audit_logs`, `certificate_email_logs`, dan
`paket_acuan_suntingan` tidak bisa diubah; sertifikat terbit, sesi disetujui, dan
`uncertainty_calculations` tersimpan hanya bisa dibaca; penyaringan `organization_id`; pemisahan
wewenang; `super_admin` tetap baca saja di luar pengecualian yang sudah tercatat. Studio mengakses
tabel lewat API dengan daftar putih per tabel dan melewati model Eloquent, bukan SQL mentah.

**Tahap:** S0 fondasi (tutup P1, spike mesin rumus, spike aplikasi Studio, pembaca .xlsm) → S1
kerangka aplikasi → S2 Kelola Data → S3 data acuan tulis (P2 §48) → S4 mesin rumus dan Lembar
Hitung, pilot Volumetric dan Micrometer → S5 editor rumus → S6 migrasi per alat. Rencana kerja ada
di `_agents_workspace/studio-data-acuan/06-rencana-rescope.md` (lokal, tidak di-commit).

**Status (9 Okt 2026):** P1 selesai dengan dua suite hijau (SQLite 5408 lulus dan 2 dilewati dari
5410; MySQL 5410/5410, 286,5 menit). S0 berjalan.

**Butuh dari pemilik:** `.xlsm` asli per alat, minimal Volumetric dan Micrometer untuk pilot.
Ekspor CSV di `Project-PT-Sidik/alat-alat-Pt-Sidik/` memuat rumus, tetapi alamat rujukannya
bergeser 1–3 baris di 46 folder non-tekanan, jadi tidak bisa dipakai sebagai peta sel final.

**Temuan terpisah, belum dikerjakan:** `CalibrationController::isiUlangPengukuran()` menghapus
`raw_measurements` dan `uncertainty_calculations` saat revisi tanpa menyimpan nilai lama. Ini
dugaan pelanggaran `AGENTS.md` §Peran butir 5 dan belum dibuktikan dengan test.

### §49 S1b — Workbook Alat, mode Asli Excel baca-saja (sisi API, 13 Okt 2026)

Dasar: K-49-08..11. Rencana `_agents_workspace/studio-data-acuan/02-rencana-S1b.md` (lokal),
disetujui pemilik 13 Okt 2026. Rincian teknis: `docs/sidik-studio/03-SDD.md` ADR-49-10 (revisi)
dan §4.6, kontrak `docs/kontrak-api.md` §Studio Workbook, tugas ST-T-201..209.

- **Dua tabel additive**, nol kolom di tabel lama: `workbook_master` (satu baris per workbook per
  lab, unik `(organization_id, sha256)`) dan `workbook_master_lembar` (satu baris per sheet; sel
  sebagai JSON kanonik LONGTEXT, tata letak JSON).
- **Impor:** `php artisan studio:impor-workbook --csv` (folder CSV di repo, nilai + rumus bila
  ada) dan `--xlsm=<berkas|folder|pola>` (sandi lewat prompt tersembunyi, sekali per jalan).
  Idempoten per sha256; `--kering` tanpa tulis; `--oleh=<id|email>` mengisi `diimpor_oleh` +
  pelaku audit dan **wajib kecuali `--kering`** (15 Okt 2026, tinjau C-3 #2; juga
  `studio:rapikan-workbook`); `--ganti` mengganti impor lama ber-sumber sama (csv↔csv, xlsm↔xlsm) bernama
  sama di lab yang sama sesudah format kanonik naik (xlsm: berkas yang sama diekstrak ulang).
  Penahan `--saya-paham-data-pelanggan` sudah dicabut (K-49-12).
- **Dekripsi `.xlsm` tidak memakai temp sistem.** Spike S0c membuktikan reader PhpSpreadsheet
  meninggalkan ZIP terdekripsi di temp sistem saat exception/kill. Sekarang paket didekripsi
  sendiri (`AgileEncryption::decryptFile`) ke subfolder acak `storage/app/private/tmp-workbook`,
  dihapus sesudah reader dilepas, dengan shutdown handler dan penyapu terjadwal
  `studio:sapu-temp-workbook` (tiap jam, sisa > 60 menit). Putaran kunci dibatasi 100.000.
- **API baca:** `GET /api/studio/workbook`, `/{workbook}`, `/{workbook}/lembar/{lembar}` (sel
  per rentang baris, maks 500). Izin `workbook.lihat` (admin, teknisi, viewer; super admin baca
  lab sendiri). Tidak ada endpoint tulis maupun unduh berkas asli.
- **ST-T-013:** `X-Klien`/`X-Versi-Klien` masuk konteks log; Studio di bawah
  `STUDIO_VERSI_MINIMUM` dijawab 426 `klien_kedaluwarsa` (bawaan 0.0.0 = tidak pernah).
- **Impor CSV nyata ke DB lokal tablet (13 Okt):** 46 workbook, 473 lembar, 135.489 sel, 6.360
  rumus, 99 lembar dikecualikan, 4 workbook tanpa `kode_profil` (keluarga Fixed/Graduated
  Volumetric dan dua Enclosure). Enam folder tekanan/piston tidak ada di repo (di-gitignore
  karena memuat data pelanggan) dan menunggu impor `.xlsm`.

**Risiko yang dulu terbuka — DITUTUP K-49-12 (13 Okt 2026):** blok "IDENTITAS CUSTOMER" di
INPUT DATA `.xlsm` asli memang memuat nama pelanggan sesi terakhir. Pemilik memutuskan: diterima,
ditampilkan apa adanya (data internal lab, terkurung organisasi), tidak diredaksi.

### §49 Tahap A — "Workbook Alat persis Excel" (sisi API, 13 Okt 2026)

Dasar: K-49-12. Rincian: SDD §4.6 + ADR-49-10, kontrak `docs/kontrak-api.md` §16, tugas
ST-T-211..214.

- **Isi lembar disimpan (K-49-12).** DATABASE/SERTIFIKAT/konsep dibaca dari `.xlsm` dan `.csv`
  apa adanya; `PengecualianLembar` tinggal penanda `tautan_tabel`. Dijaga test: kanari sintetis
  TERSIMPAN dan terbaca lab pemiliknya, dan 404 + tanpa kanari untuk keempat peran lab lain.
- **Format kanonik 3** (tata letak `.xlsm` setia Excel, semua dari PhpSpreadsheet): lebar/tinggi
  per kolom/baris + bawaan sheet (cadangan: tabel font bawaan PhpSpreadsheet), merge, kolom/baris
  tersembunyi, `freeze` dari `xSplit`/`ySplit` pane (bukan `topLeftCell`), `garis_kisi`, `zoom`;
  gaya `g` + `bungkus`, `vertikal`, `ukuran`, `font`; sel kosong disimpan hanya bila ber-isi
  atau ber-garis. Batas yang diketahui: `baseColWidth` tanpa `defaultColWidth` tidak dibaca
  PhpSpreadsheet; gaya baris/kolom utuh tanpa elemen sel tidak ikut.
- **CSV:** `lebar_kolom` PERKIRAAN dari panjang teks terpanjang + 1 (4..60), ditandai
  `tata_letak.lebar_perkiraan = true`.
- **Daftar API:** xlsm dulu; `ada_versi_xlsm` + `versi_xlsm_id` memasangkan csv dengan versi
  `.xlsm`-nya (nama setara, atau profil sama + akhiran nama) di lab yang sama.
- **Impor `.xlsm` oleh pemilik:** skrip lokal `C:\Users\USER\sidik-studio-lokal\impor-xlsm.ps1`
  (di luar repo) — sandi diketik pemilik di prompt `secret()`, tidak pernah lewat agen.
- **Impor ulang CSV ke DB lokal tablet (13 Okt, format 3, `--csv --ganti`, cadangan
  `studio-lokal.sebelum-A.sqlite`):** 46 diganti, 473 lembar, 169.521 sel (sebelumnya 135.489),
  7.186 rumus, 0 dikecualikan, 99 lembar bertautan (semuanya berisi); ulang = `sudah_ada 46`.

### §49 Tahap C — Lembar Hitung "persis Excel" (sisi API, 14 Okt 2026)

Permintaan pemilik 14 Okt: Studio = Excel persis termasuk cara olah datanya, GENERIK untuk
semua workbook kalibrasi. Kontrak `docs/kontrak-api.md` §16 "Tahap C". Belum commit.

- **Impor `.xlsx`** lewat `studio:impor-workbook --xlsm=…`; sandi ditanya hanya bila ada berkas
  bersandi. Berkas tanpa sandi disimpan terenkripsi kunci aplikasi (`*.enc`). Format kanonik 4
  (`tata_letak.gambar`, `cf`, `cf_gaya_dasar`); `tersembunyi` (string, sejak S1b) tetap.
- **`POST /api/studio/workbook/{w}/hitung`** (admin, teknisi, super_admin; tidak menulis DB):
  mesin `App\Services\Studio\Hitung` = PhpSpreadsheet 5.10 + hitung sel kotor saja (graf
  dependensi dari parser, rumus tak kotor = konstan bernilai cache Excel), pruning ON dengan
  ulang pruning OFF bila "internal error", STDEV dua lintasan, TINV dari tabel nilai Excel,
  `^`/POWER seperti Excel (kuadrat-berulang / √ / exp·ln), NOW/TODAY = `waktu_acuan`, daftar
  putih fungsi, ≤300 edit, rumus ≤8192, batas 20 s → 504. Model hitung di-cache terenkripsi
  per sha256 berkas (disapu `studio:sapu-temp-workbook`; `studio:siapkan-hitung` untuk bersandi).
- **Gambar** `GET …/gambar/{id}` (PNG/JPEG, lain 415); **conditional formatting** diterapkan
  server ke `g` (impor & hasil hitung; cellIs/teks/kosong/galat; iconSet dll. tidak).
- **Paritas** generik: `docs/skrip/paritas-excel.ps1` (Excel COM pada SALINAN + `studio:paritas-excel`
  + `studio:paritas-skenario`). Angka & akar beda per workbook di
  `_agents_workspace/studio-data-acuan/C-anak-timbangan/excel-parity-report.md` (di luar repo).
- **Dijawab K-49-15 (15 Okt 2026):** super_admin boleh `/hitung` (dikonfirmasi); proteksi lembar
  Excel kini ditegakkan server (lihat bawah). **Masih menunggu pemilik:** workbook bersandi (57
  `.xlsm` + 2 Hydrometer `.xlsx`) — paritas & impor dijalankan pemilik dengan sandinya.

### §49 K-49-15 — proteksi lembar Excel di Studio (sisi API, 15 Okt 2026)

- **Impor (format kanonik 5):** per lembar `tata_letak.dilindungi` (`<sheetProtection sheet="1">`)
  dan `tata_letak.sel_tidak_terkunci` — HIMPUNAN sel yang tidak terkunci sebagai rentang A1
  (hanya bila dilindungi), bukan penanda per sel. Aturan Excel ditiru: terkunci kecuali gaya
  `locked="0"`; sel yang tidak ada di berkas ikut gaya baris, lalu gaya kolom, lalu xf 0 — kolom
  input yang dibuka lewat gaya kolom utuh tetap terbuka sampai baris 1.048.576. Baris format ≤ 4
  tanpa kunci = tidak dilindungi. `App\Services\Studio\Workbook\ProteksiLembar`.
- **`/hitung`:** edit ke sel terkunci di lembar dilindungi → 422 `sel_terkunci` (semua alamat
  disebut di `sel_terkunci`), kecuali `super_admin`. Diperiksa sebelum model hitung dimuat.
- **Detail workbook:** `boleh_edit_sel_terkunci` (true hanya super_admin) — klien tidak menebak
  dari peran.
- **Batas yang diketahui:** "Allow Edit Ranges" (`<protectedRanges>`) tidak dibaca (PhpSpreadsheet
  hanya membaca sandi format lama) — sel terkunci di rentang itu tetap terkunci bagi selain
  super_admin (lebih ketat dari Excel).
- **Perlu impor ulang** (`--ganti`) supaya master yang ada mendapat kunci format 5; sampai itu,
  semua lembar dianggap tidak dilindungi. Dijaga `StudioProteksiLembarTest`.

### §49 K-49-02 — Lembar Hitung Micrometer, fase 1 BAYANGAN (sisi API, 14 Des 2026)

- **Status: bayangan saja, BELUM aktif** untuk angka resmi. Gerbang paritas belum lolos.
- `GET /api/studio/bayangan-lembar/{calibration}` + `studio:bayangan-lembar` (kontrak §24). Pengikat:
  `database/data/lembar-hitung/micrometer.json`. Tanpa migrasi, tanpa tulis DB.
- Penyimpangan yang dimaafkan hanya `lantai_cmc_cek_range`, `panjang_sensitivitas_f61`, dan
  `umur_drift_negatif`.
- **Keputusan pemilik:** sesi bertanggal sebelum sertifikat balok tetap drift 0 seperti PHP. Fase 2
  (lembar resmi) wajib memberi drift 0 pada kasus ini.
- **Belum:** jalur satuan inch belum diuji dengan data nyata. Dijaga `BayanganLembarMicrometerTest`.

### §49 K-49-02 — Lembar Hitung Micrometer, fase 2 RESMI (sisi API, 14 Des 2026)

- **Status: dibangun, bawaan MATI.** Aktif hanya sesudah `studio:aktifkan-lembar` oleh super admin
  (kontrak §24). Belum diaktifkan di produksi.
- **Keputusan pemilik:** pra-evaluasi identik diterbitkan seperti master (peringatan
  `lembar_pra_evaluasi_identik`); kurang dari 2 bacaan tetap ditahan.
- **Sebelum diaktifkan:** impor 4 master ke lab yang dituju, ukur durasi hitung di Render (laptop 5-7 dtk).
- **Belum:** satuan inch dengan data nyata; tabel balok dari workbook, bukan versi Data Acuan (aktivasi
  ditolak bila `DATA_ACUAN_SUMBER=db`).

## §62 — Sidik Studio untuk banyak akun super admin — 9 Des 2026

Keputusan pemilik 9 Des 2026, menggantikan K-50-12 (satu akun `STUDIO_AKUN`): gerbang `studio` (`PastikanAkunStudio`, login `X-Klien: sidik-studio`, `PastikanAplikasi`) meloloskan setiap pengguna `super_admin` berstatus aktif; peran lain dan akun nonaktif/pending 403. Env `STUDIO_AKUN` diabaikan (boleh dihapus dari Render). Tidak berubah: token `studio` ditolak di rute lab, token lab ditolak di rute Studio, blok `role:super_admin`, isolasi per `organization_id`, pemisahan wewenang (kini dua super admin bisa menuntaskan pengesahan Data Acuan lewat Studio). Konsekuensi: "hak penuh" (sel terkunci workbook) berlaku untuk tiap super admin aktif. AGENTS.md terkunci untuk agen; bagian aturan satu-akun di sana perlu disesuaikan oleh pemilik. Dijaga `StudioBanyakAkunTest`.

## §63 — Standar acuan per alat sebagai data & Simpan langsung (keputusan pemilik 9 Des 2026)

- **Standar acuan = standar milik PT Sidik sendiri**, ditautkan ke alat sebagai DATA (`standar_profil`,
  N:N: satu standar fisik boleh melayani banyak alat), supaya lembar kerja HP menampilkan persis standar
  yang benar untuk alat itu. Tanpa baris tautan, lembar tetap ikut daftar bawaan profil (`STANDARD_TERCETAK`).
- **Menyunting standar / tabel koreksi di Studio**: tampilkan dampak (simulasi: sesi dan angka cetak mana
  berubah), lalu Simpan = **berlaku SEKARANG untuk sesi baru oleh SATU orang**, tanpa pengesah kedua.
  Ini mengesampingkan BR-08 (pemisahan wewenang pengesahan versi acuan) HANYA untuk jalur
  `POST /api/studio/data-acuan/versi/{v}/simpan-langsung`; jalur dua orang tetap tersedia. Syaratnya tidak
  dilonggarkan: simulasi wajib, klien mengirim balik `simulasi_id` yang ditinjau, alasan, dan pengakuan butir
  yang wajib diakui. (**Dicabut 15 Des 2026 (keputusan pemilik, arahan Pak Rohman: tim mau cepat)**: simulasi, `simulasi_id`, dan pengakuan kini opsional dan hanya dicatat; alasan tetap wajib untuk jejak audit.)
- **Sertifikat lama tidak berubah**: nilai beku per sesi, versi lama hanya dipensiunkan. Tiap simpan
  menyimpan versi + baris audit (siapa, kapan, apa yang berubah; log acuan diberi penanda
  `satu_orang_keputusan_pemilik_2026-12-09`).
- Kontrak: `docs/perintah-frontend-studio-standar-alat.md`, `docs/kontrak-api.md` §23.

## Gelombang & status

Urutannya ditentukan berkas yang bertabrakan, bukan selera — G1 dan G3 sama-sama menyentuh 12
berkas profil.

| Gel. | Isi | Status |
|---|---|---|
| G0 | Sertifikat Insitu, draf tanpa tanggal, ruangan ke-16, cabut UI pindai (perm. 3) | **TERKIRIM** — di `main`, ada di APK **v1.0.42** |
| G1 | Profil dari server (perm. 1a) + lokasi Inlab/Insitu (perm. 2) | **TERKIRIM** (v1.0.42) — perm. 2 jalan di **17/17** profil, dijaga `SemuaProfilLembarKerjaTest` (88 test = 17×5 aturan per-profil + 3 aturan lintas-profil) |
| G2 | Kelola daftar alat (perm. 1b) + layar Draf (perm. 4) | 1b jalan; perm. 4 **TERKIRIM** (v1.0.42). K10/K11 masih menahan pintu masuk & tombol hapus |
| G3 | Lembar kerja ikut PDF (perm. 6) | **sebagian TERKIRIM** (v1.0.42) — TITS `0505 Rev.3` & Enclosure `0504 Rev.3` (kepala lembar, `equipment_id`, blok dimensi + volume, nomor formulir, baris Suhu Ruang) sudah ikut PDF. **TIDS `0506 Rev.4` belum dibandingkan field-per-field** |
| G6 | Kolom "Environmental Meter Used" hidup di **17/17** lembar | **BERES di server** (25 Agt 2026) — TITS, TIDS & kelima Enclosure dropdown-nya nggak pernah diisi siapa pun, dan TIDS jalur cadangannya (`baris_thermohygro`) juga mati. Dijaga `ThermohygroSemuaLembarTest` + penjaga golongan sumber master. **Sisi HP menyusul** (27 Agt 2026, mobile#114): `thermohygro_dropdown_hidup_test.dart` menjaga dua arah — ada isi → dropdown kegambar, kosong → pesannya. Cakupannya 12 profil, yaitu yang bentuknya beneran dimodelkan mock; lima sisanya jatuh ke bentuk pH di sana, jadi klaim 17/17 tetap di sisi server. Yang ketangkap waktu penjaganya dipasang: bentuk mock Spectro, Visco & Gas punya kolomnya tapi daftar pilihannya KOSONG — di mode mock ketiga lembar itu memajang "belum ada unit" padahal server ngirim tujuh |
| G4 | TIDS (perm. 5) | **BERES di server** (28 Agt 2026) — dua workbook master turun, `TidsCalculator` lahir, dan angkanya cocok sampai digit terakhir dengan dua sesi contoh (`TidsMasterTest`). Lembarnya pindah ke jalur PASANGAN standar/UUT, jadi tabel Pembacaan Standard akhirnya punya tempat simpan. **Sisi mobile juga BERES** — bentuknya data-driven (`tabel[].peran`), plus bentuk mock TIDS, fixture dari server, 9 test, dan satu bug `titikUkur` vs `titikUkurEfektif` yang ketangkap gara-gara itu |
| G5 | Scan Tabel (perm. 7) — **perm. 3 DIBATALKAN oleh S1, UI pindai nyala lagi** | **S1/S2/S3 semuanya sudah dijawab**, dan kodenya sudah mendarat. Peta: `docs/peta-permintaan-7-scan-tabel.md`. Sebagian besar spec memang SUDAH terbangun sebelum permintaan 7 ditulis (`worksheet_scans`, pipeline 7 tahap, ML Kit, layar review). Yang ditambah: 9 berkas geometri baru (jadi **17/17**), gerbang bentuk kertas buat jalur foto AI, dan alasan pindai jadi kalimat. **Sisa satu-satunya: F1** — nunggu satu foto, bukan nunggu kode. **26 Sep 2026: pilot geometri formulir ASLI pH** (§5 panduan langkah 1–4) — draf dari vektor PDF `SIDIK-FM-CAL-0509_Rev.4` + peta tulisan manusia di `database/ocr-templates/asli/`, dirujuk lewat titik tengah; 60 sel tabel, 13 isian (termasuk 4 Env.), 9 centang. **Belum dipakai memindai**: `TemplateLembarKerja` tidak memuatnya, `ph_meter-v1.json` dikunci hash. Dijaga `GeometriFormulirAsliPhTest`. Langkah 5 (≥20 foto nyata) belum; dua pertanyaan baru di `docs/PANDUAN-OCR-LEMBAR-KERJA.md` §7 butir 7–8 |
| G8 | Alat baru **Timbangan** (perm. 14) — kelompok Massa, alat ke-21 | **BERES di server** (31 Agt 2026) — satu profil, tiga varian master (kg / gram / substitusi), dua budget U95 per titik ikut NMI Monograph 4. Angkanya cocok sampai digit terakhir dengan ketiga workbook: **1.099 angka** diadu `TimbanganMasterTest` (tiap `ui×ci`, tiap `vi`, `uc`, `veff`, `k`, `U`, `U95`), plus `TimbanganCmcCocokAkreditasiTest` yang mengadu 17 pita CMC ke lampiran akreditasi. Sepuluh pertanyaan lab di `docs/pertanyaan-lab-timbangan.md` — yang terbesar T1 (tiga snapshot sertifikat anak timbangan buat keping fisik yang sama) dan T2 (`ui` U-of-Correction: tiga perlakuan, selisih hampir 2×). **Sisi mobile BERES** (31 Agt 2026): lembarnya kegambar & payloadnya sampai, 13 test baru. Lima cacat SUNYI ketemu waktu disambungkan — 39 kotak yang read-only tanpa sadar, blok bersarang yang dibaca nol, `peran` yang membelokkan seluruh lembar ke jalur pasangan, kunci baris yang bentrok antar tabel, dan pengatur titik yang dipakai bersama; rinciannya di §14 E. Jalur kamera per TABEL nyala di blok Keterulangan saja (§14 F). **Sertifikatnya juga BERES** (31 Agt 2026): delapan bagian master (Repeatability · Effect of Tare · Accuracy · Loading Influence · Hysterisis · Limit of Performance · Weighing Uncertainty · Standard Used) dicetak lewat `snapshot['timbangan']` + cabang blade, ikut preseden Autoklaf; sebelumnya tujuh dari delapan bagian hilang diam-diam di tabel empat kolom generik. Dijaga `TimbanganSertifikatTest` (13 test) — angkanya diadu ke sel master DAN ke HTML yang dirender, plus penjaga satu halaman. Satu cacat SUNYI ketemu di situ: kolom `Correction` varian substitusi menyimpan `ΔI`, bukan kumulatif `Cn` yang dicetak master — titik terakhir terbit 1,4559 kg untuk lembar yang masternya menulis 13,309 kg |
| G7 | Tiga alat suhu baru (perm. 10) — Thermocouple, Termometer Gelas, Thermohygrometer | **BERES di server** (26 Agt 2026) — profil + olah data + geometri OCR + CSV. Angkanya cocok sama ketiga workbook master sampai digit terakhir; dijaga `Suhu3AlatMasterTest` (15 test) & `Suhu3AlatLembarKerjaTest` (14 test). **Sisi mobile BERES** (26–27 Agt 2026): layar lembar kerja tabel pasangan (mobile#108), golden ketiga lembar + generator golden tanpa Mac (mobile#111), dua deret pembacaan dipecah di layar detail (mobile#112), dan tiga field sesi (`alat_bantu`, `tipe_pencelupan`, `titik_es`) kebaca admin (api#111 + mobile#113). Nama alat bantu diresolusi SERVER lewat `CalibrationProfile::labelAlatBantu()` — kodenya (`A`/`satu`) cuma punya arti di daftar `pilihan` milik profilnya, jadi peta kode→nama JANGAN disalin ke HP |
| G9 | Alat baru **kelompok Waktu dan Frekuensi** (perm. 15) — Timer/Stopwatch, Centrifuge, Infrared Tachometer; alat ke-22..24 | **BERES di server** (1 Sep 2026) — dua mesin hitung untuk tiga alat, nol kolom baru di `raw_measurements`, dan lampiran akreditasi kelompok "Waktu dan Frekuensi" jadi LENGKAP. Rumusnya dibuktikan di Python SEBELUM PHP ditulis: **464 nilai** diadu sel demi sel ke ketiga workbook pada 5·10⁻⁶, dan setiap selisih punya penjelasan. Dijaga `WaktuFrekuensiMasterTest` (16 test, 402 asersi) yang mengadu tiap kolom turunan DAN tiap komponen budget, bukan cuma U95 akhirnya. Empat kerusakan master dihitung benar (arahnya ditegakkan test: kita wajib lebih BESAR) dan lima titik hantu diblokir. Tiga belas pertanyaan lab di `docs/pertanyaan-lab-waktu-frekuensi.md`; §4/§5/§7/§11 **ditutup 1 Sep 2026** oleh arahan pemilik proyek "pakai rumus Excel", menyisakan §8/§9 dan dua yang menyangkut dokumen terbit (§10 tanda koreksi, §13 kalimat `k`) plus satu permintaan data (workbook Timer yang keempat bloknya hidup). **Sisi mobile BERES** (1 Sep 2026, PR mobile #139) — ketiga lembar bisa diisi & dikirim dari HP tanpa layar baru; menyambungkannya membongkar tiga cacat lama yang gagal tanpa error: lembar Thermohygro terkirim KOSONG, tombol FOTO TABEL INI mengisi nol sel di lima lembar berpasangan, dan kolom U95 memakai desimal kolom hasil. Jalur kamera cloud tetap MATI sampai kertas ber-nomor `SIDIK-FM-` turun |
| G10 | Data pelanggan — nama PT & alamat (perm. 16) | **A BERES di server** (2 Sep 2026) — `customers:impor` mendarat dengan **43 test** (17 perintah + 15 pembaca CSV + 11 pemilah kembar), nol kolom baru dan nol dependensi baru. Rangka direktorinya ternyata **sudah lengkap server→HP** sejak sebelumnya; yang kurang isinya. Enam jebakan sunyi dikunci test — pemisah `;` Excel lokal ID, `levenshtein()` yang balik −1 di atas 255 byte, `PT`/`CV` yang jaraknya cuma 2, soft delete yang tetap memegang unique index, telepon yang jadi `8.12E+11`, dan riwayat audit tanpa penanggung jawab. **B menunggu keputusan biaya** (membatalkan K16, nol kode). **C & D belum** — nunggu A dipakai dengan data sungguhan. Daftar PT nasional **tidak bisa disediakan**: AHU punya datanya tanpa API, Places/OSM punya API tapi alamat peta bukan alamat akta — rinciannya §16 B  **Ditambah 2 Sep 2026: direktori lokal** — 10.320 PT (Jababeka 450 + Indonetwork 9.870) bisa dicari ±10 ms tanpa keluar server, lewat tabel rujukan terpisah `direktori_lokal` dan driver baru yang memenuhi kontrak `DirektoriPerusahaan` yang sudah ada. **Nol berkas berubah di sisi HP, nol tambahan ukuran APK.** Menyeed ke `customers` sengaja DITOLAK: `SimpananPelanggan` menyalin seluruh daftar pelanggan ke SharedPreferences yang dibaca utuh ke memori tiap aplikasi nyala — diukur **1,36 MB JSON** per buka aplikasi. Satu bug ketemu & dikunci test: `tersedia()` di service provider bikin **`/api/health` 500** waktu tabelnya belum ada. 22 test baru. Rinciannya §16 F |
| G11 | Alat baru **Micrometer** (Panjang, lampiran no. 34) — §17 | **BERES di server** (4 Sep 2026) — empat workbook master jadi SATU profil empat pita CMC; 53 nilai diadu ke keempat master pada 5·10⁻⁶, nol beda. Nol kolom baru di `raw_measurements`. Dua temuan yang mengubah angka tercetak (U95 terbit di bawah lantai CMC, umur drift dari `NOW()`) ditambal + diangkat jadi pertanyaan lab bernomor. Lembar lalu **disetel ulang ke kertas resmi** `SIDIK-FM-CAL-0522.{A,B,C,D}_Rev.1` yang turun belakangan: nomor formulir per rentang, 6 bagian, 11 nominal pra-cetak, suhu balok/UUT diturunkan dari suhu ruangan. **Sisi HP BERES** juga (§19) — dan justru dari situ tiga cacat server ketahuan, ketiganya lolos 3.128 test backend karena test backend memakai payload yang ditulis backend sendiri. **Sapuan lanjutan (§21):** seeder ternyata cuma menanam SATU dari empat rentang; varian C & D sekarang ikut, varian A tetap tidak (pra-evaluasinya 635,0 sepuluh kali → simpangan baku nol). **§22:** stdev nol itu ternyata juga lolos gerbang penerbitan untuk sesi BARU — sekarang ditahan, plus `micrometer:audit-cmc` buat melingkupi arsip dan formulir keputusan siap teken |
| G13 | Alat baru **Height Gauge 600 mm** (Panjang, DI LUAR lampiran akreditasi) — §23 | **BERES di server** (7 Sep 2026) — alat ke-26, satu workbook master, **nol kolom baru** di `raw_measurements`. Rumusnya dibuktikan di Python SEBELUM PHP ditulis: kesepuluh koreksi, kesembilan `ui`/`ci`/`vi`, dan kelima agregat cocok pada 5·10⁻⁶ — nol beda. Dijaga `HeightGaugeMasterTest` (17 test / 87 asersi). Bentuknya paling tidak biasa dari 26: **tiga blok yang tidak sebangun**, dan cuma satu yang berbentuk titik ukur. Yang membalik taruhannya — alat ini **tidak punya lantai CMC** (di luar LK-285-IDN, dan sel lantai masternya memang kosong), jadi komponen budget yang hilang tidak tertampung apa pun; gerbang penerbitannya dipatok tiga syarat dan yang menahan ketiadaan baris hitungan, bukan peringatan sesi. Tiga kejanggalan metode ditiru + diangkat (`/12` untuk selisih HARI, `√6` pada komponen `rect.`, paralelisme `STDEV(Max;Min)`), tiga kerusakan dihitung benar (suku termal yang di master cuma hidup di titik pertama, umur drift dari `NOW()`, rujukan sel `L27` yang meleset). Satu bug SUNYI ketemu waktu test ditulis: gerbang "sepuluh nilai identik" yang ditulis `stdev > 0` **tidak pernah menyala** untuk nilai yang tidak bisa direpresentasikan persis dalam biner (599,95 → stdev 1,2e-13) — diganti `max !== min`. Sepuluh pertanyaan lab di `docs/pertanyaan-lab-height-gauge.md`; §6 **prioritas satu** (sertifikat masih membawa klaim akreditasi untuk lingkup yang tidak diakreditasi — Gas Detector pun sudah begitu sejak alat ke-10). **Sisi mobile BERES** (7 Sep 2026) — `height_gauge_lembar_test.dart` ada dan hijau, dan `docs/perintah-frontend-height-gauge.md` sendiri sudah berstatus "SUDAH DIKERJAKAN". Baris ini tertinggal menulis "BELUM" sampai 9 Sep 2026: tabel Gelombang yang berkata sebaliknya dari badan dokumen mengembalikan persis masalah yang bikin dokumen ini ada, cuma arah kebalikannya |
| G14 | Alat baru **Flowmeter Ultrasonic** (Aliran, lampiran no. 30 & 31) — §25 | **BERES di server** (8 Sep 2026) — alat ke-27 & ke-28, dua workbook master jadi DUA profil + satu mesin hitung, **nol kolom baru** di `raw_measurements`. Kelompok Aliran sekarang LENGKAP. Rumusnya dibuktikan di Python SEBELUM PHP ditulis: tiap kolom turunan, tiap `u`/`ci`/`vi`, `uc`, `veff`, `k`, `U` keempat blok titik kedua workbook cocok pada 5·10⁻⁶ — nol beda. Dijaga `FlowmeterMasterTest` (9 test / 213 asersi). Bentuknya paling berbahaya dari 28: **satu titik punya DUA deret berdampingan** (UUT + totalizer standar), dan pada Flowrate deret UUT-nya **bersarang** tiga durasi per ulangan — tertukar atau tertimpa, yang terbit bukan error melainkan **deviasi nol di setiap titik**. Tiga kerusakan master dihitung benar dan arahnya ditegakkan test: lantai CMC yang hilang (**sertifikat lab sudah terbit 1,0466 % pada pita terakreditasi 1,2 %** → 3,2512 naik ke **3,7277 Lpm**), rentang densitas Totalizer yang melenceng satu kolom ke titik 3 (deviasi −18,9072 → **−18,8907 L**), dan `Ut-water` yang menunjuk sel kosong (`U_temperature` 0,27803 → **0,27952 °C**). Dua workbook ternyata **dua generasi budget** (8 vs 9 komponen) — ditiru masing-masing, bukan diseragamkan. Dua cacat SUNYI ketemu waktu test ditulis: tanda kolom `Correction` terbalik, dan resolusi satuan massa yang dikonversi tanpa densitas sehingga seluruh sesi `kg/min` ditolak. Sertifikatnya dapat blok **PIPE SPECIFICATION & SENSOR MOUNTING** yang di master ada labelnya tapi sel isinya kosong, plus `k` per titik. Tujuh belas pertanyaan lab di `docs/pertanyaan-lab-flowmeter.md`; **§1 prioritas satu** (kedua master kolom VALIDATION-nya KOSONG) dan **§16** (lampiran menyebut *static weighing method*, yang dikerjakan perbandingan langsung dengan UFM). **Sisi mobile BERES** (9 Sep 2026) — `dart analyze` bersih, `flutter test` 1627/1627; bentuk contohnya DIGENERATE dari respons server, bukan disusun tangan. Kontraknya di `docs/perintah-frontend-flowmeter.md`. **Plus satu penjaga yang bukan milik alat ini:** `bentuk_mock_semua_profil_test.dart` menyapu daftar kode profil yang digenerate registry server (`docs/skrip/gen-kode-profil-mobile.php`) dan menuntut tiap kode punya bentuk mock-nya sendiri. Waktu dipasang dia menemukan **tujuh** profil yang selama ini diam-diam memajang lembar pH di mode mock — `autoclave`, `conductivity_meter`, dan kelima Enclosure (lembar GRID 9 termokopel, yang bentuk pH-nya nggak punya satu pun kotak yang cocok). Ketujuhnya terdaftar sebagai UTANG berikut akibatnya, dan penjaganya menggigit dua arah: kode baru tanpa cabang merah, dan entri utang yang sudah lunas wajib dicabut. **Lima di antaranya — kelima Enclosure — DILUNASI hari yang sama** (9 Sep 2026): bentuknya digenerate dari server ke `contoh_lembar_kerja_enclosure.dart` (2.824 baris, 5 profil), dan generator contohnya sekalian disatukan jadi `gen-contoh-lembar-kerja.php` supaya emitter Dart-nya nggak digandakan per kelompok — pola yang §18 sudah cabut sekali. `conductivity_meter` menyusul lunas hari itu juga (`contoh_lembar_kerja_analitik.dart`) — dan sambil melunasinya ketahuan bahwa alasan utang yang pertama ditulis KELIRU: dia disebut "divonis PASS/FAIL", padahal `punyaToleransi()`-nya `false` dan `kontrak-api.md` sudah menempatkannya di kelompok yang berhenti di `U95%`. `autoclave` — utang terakhir — ikut lunas hari itu juga (`contoh_lembar_kerja_autoclave.dart`), jadi **ketujuh utangnya NOL**. Petanya sengaja dibiarkan ada walau kosong: dia tempat utang berikutnya mendarat, dan ketiga test menggantung padanya. Dihapus, profil ke-29 yang belum punya bentuk mock nggak punya jalan mendarat selain bikin sapuannya merah tanpa tempat mencatat alasannya — dan yang biasanya terjadi berikutnya bukan bentuk mock-nya dibuat, tapi sapuannya dilonggarkan. Itu jawaban atas pola yang berulang di dokumen ini — penjaga yang daftarnya diambil dari registry bertahan, yang ditulis tangan selalu ketinggalan |
| G12 | Angkat helper profil terduplikasi ke kelas induk — §18 | **BERES** (4 Sep 2026) — 37 salinan jadi 6; lapisan profil menyusut 1.109 baris. Dua override dipertahankan karena menyimpang bersebab (Tids konstantanya berarti lain, Spectro urutan kuncinya beda), masing-masing dengan komentar WHY. Perilaku tidak berubah — dijaga sapuan lembar kerja & thermohygro yang menyapu SEMUA profil |
| G15 | **Audit seluruh 33 master di `alat-alat-Pt-Sidik` lawan yang sudah dibangun** — §26 | **BERES** (9 Sep 2026) — enam dimensi disapu: nomor metode ke-33 master, pita CMC, nomor formulir, cakupan profil, varian per alat, dan apakah tiap snapshot punya test yang mengadu angkanya. **Nol kode produksi berubah** — dan itu hasilnya, bukan kemalasan. **Klaim pertama audit ini SALAH dan dicabut hari yang sama:** sempat disimpulkan "pH satu-satunya alat yang masternya tidak pernah diadu". Tidak benar — `UncertaintyBudgetTest` sudah mengadu KEDUA lembar pH ke workbook aslinya sejak lama, dan docblock-nya sudah membedakan kedua termometernya dengan benar. Sapuan yang melewatkannya cacat sendiri: `grep -lі` yang diketik memakai huruf `і` Kiril, jadi diam-diam memulangkan nol berkas. **Pelajarannya bukan soal pH** — sapuan yang memulangkan "tidak ada" wajib dibuktikan dulu bisa memulangkan "ada", karena hasil nol dari perintah yang rusak kelihatan persis seperti temuan. Yang TERSISA sebagai celah nyata dan ditutup `PhMeterMasterTest` (4 test / 36 asersi) cuma dua: `k` eksak + `U` lembar IMTE-WQ-129 (di sana `k` cuma dipatok ±5e-3 dan `U` tidak diperiksa sama sekali), dan lantai CMC dua arah — lembar lama WAJIB tetap menembus CMC di pH 4 & pH 7, lembar baru WAJIB tetap ketutup di tiga. Yang tetap berdiri dari temuan awal: termometer standarnya memang beda benda (U95 0,5 lawan 0,72 °C) dan `ci_suhu`/`u_perbedaan_suhu`/`ci_perbedaan_suhu` IDENTIK di kedua workbook, jadi cuma `UTemperature` yang ikut perangkat. Konstantanya sengaja **tidak** ditukar (K28). Sapuan lanjutan: ketujuh `*CapabilitySeeder` ber-`u_temperature` diadu ke kepala sheet masternya — **ketujuhnya cocok**, jadi kelas cacat ini tidak menyebar ke alat lain. Yang dikonfirmasi BENAR dan dibiarkan: Flowmeter `0528_Rev.4` (profil ikut lampiran akreditasi, master sudah Rev.6 yang belum diakreditasi — §16 pertanyaan flowmeter), Thermocouple `0529_Rev.2` (master men-VLOOKUP indeks 2 → metode TITS `0502_Rev.3`; sudah tercatat `pertanyaan-lab-suhu-3alat.md` §1), Timbangan `0505-Rev.7` yang bertanda hubung sendirian di antara 30+ IK ber-garis bawah, dan `SIDIK-FM-CAL-2403_Rev. 0` yang muncul di banyak master karena dia formulir SERTIFIKAT bersama, bukan lembar kerja. Keempat tabel CMC master yang eksplisit (Conductivity, Refractometer, Turbidimeter, pH) cocok persis dengan lampiran LK-285-IDN |
| G16 | **Data pelanggan disapu + riwayat git ditulis ulang** — §27 & K27 | **BERES** (10 Sep 2026) — dua pekerjaan yang saling mengunci. **(1) Sanitasi:** 81 berkas, commit `c0645f6`, empat gelombang — dan tiap gelombang menemukan yang tidak terlihat dari sebelumnya, termasuk **enam nama pelanggan yang tidak ada di daftar `.gitignore`** (jadi daftar itu sendiri tidak lengkap) dan `Puskesad` yang dieja panjang. Celah yang bisa membatalkan semuanya dalam sekali jalan ikut ditutup: dua generator menyalin sel identitas pelanggan langsung ke `database/data/*.json` yang ter-commit. **(2) Rewrite:** 686 commit, 91 branch. Jejaknya empat bentuk, bukan satu — 440 trailer `Co-Authored-By`, 164 `Claude-Session`, **143 commit ber-AUTHOR Claude** (ini yang menentukan daftar Contributors, dan `--message-callback` tidak menyentuhnya), 137 deskripsi PR (tidak ada di git sama sekali), dan 37 branch `claude/*` (yang paling kelihatan). Gerbang sebelum push: tree `main` sebelum/sesudah diadu dan **identik byte-per-byte** — nol byte kode berubah. Branch **diganti nama, bukan dihapus**, karena 32 dari 37 bukan leluhur `main`. Tag ikut dipindah — tanpa itu seluruh riwayat lama tetap terjangkau lewat tag. Hasil: Contributors tinggal dua orang. **Temuan sampingan yang lebih mendesak dari pekerjaannya sendiri:** `~/.claude/settings.json` menyimpan Personal Access Token GitHub polos — dilaporkan, dicabut, dihapus |
| G17 | Varian metode kedua **Flowmeter Gravimetri (ISO 4185)** untuk alat ke-27 & ke-28 — §27 | **BERES di server** (10 Sep 2026) — bukan alat ke-29: dua workbook master baru mengukur alat, besaran, dan pita CMC yang SAMA dengan varian UFM, dengan metode yang sama sekali lain. Yang dibangun sumbu `varian_metode` di dua profil yang sudah ada, presedennya TimbanganProfile / TITS / TIDS. Rumusnya dibuktikan di Python SEBELUM PHP: **107 pengaduan sel-demi-sel, nol beda** pada 5·10⁻⁶ — termasuk tabel densitas yang ternyata BUKAN rumus melainkan piknometer 50,3139 ml di empat suhu plus interpolasi linier. Delapan penyimpangan master dibetulkan dengan arah yang ditegakkan test, sepuluh ditiru + diangkat jadi 23 pertanyaan lab. Yang paling menentukan: koreksi timer yang dihitung lalu dibuang **membalik TANDA** deviasi Flowrate titik 2 (+0,0299 → −0,0012 Lpm), dan lantai CMC yang tidak pernah dipasang membuat keempat titik terbit di bawah pita — titik 3 mengklaim ketidakpastian sebelas kali lebih baik dari yang diakui KAN. **Nol kolom baru** di `raw_measurements`. Satu bug LAMA ikut ketemu: `peringatanSesi()` memulangkan deret string sementara `CalibrationValidator` menuntut `['kode','pesan']`, jadi endpoint `/validasi` pulang **500** untuk sesi UFM mana pun yang geometri pipanya kosong — hidup diam-diam sejak 8 Sep karena kedua sesi contoh selalu punya geometri pipa. **Sisi mobile BELUM** — `docs/perintah-frontend-flowmeter-gravimetri.md` §6 memasang syaratnya: sapuan mock registry dulu, baru cabang varian |
| G18 | **Alur verifikasi lembar kerja & peran Super Admin** — §35 | **PRD DITULIS** (17 Sep 2026), nol baris kode. Yang menentukan ukurannya: sebagian besar kerangkanya SUDAH ADA — alur `draft`→`menunggu_approval`→`disetujui`/`perlu_revisi`, aksi tolak berikut `catatan_revisi`, jalur teknisi mengerjakan ulang, tujuh kelas `Notification`, dan pengirim push FCM. Yang benar-benar baru cuma enam: penandaan per titik (tabel `tanda_revisi`, isi lembar TIDAK dihapus), suntingan pemeriksa berikut jejaknya, peran `super_admin` dihidupkan, pencatatan akses lintas-organisasi, revisi sertifikat bernomor, dan notifikasi sertifikat diunduh. Dua keputusan diambil pemilik proyek SESUDAH risikonya disebutkan dan itu tertulis di §35: super admin menembus `organization_id` (ISO/IEC 17025 §4.2 — karena itu tiap akses lintas-lab wajib tercatat), dan edit sesudah sertifikat terbit menembus kebekuan `uncertainty_calculations` (karena itu tiap edit melahirkan revisi bernomor, bukan menimpa). Prasyarat di luar urutan sudah **SELESAI 23 Sep 2026**: `super_admin` kini bisa login, buka panel, dan membaca seluruh rute `GET` — menulis masih ditahan sampai K4 turun, dan lintas organisasi belum dibuka. Delapan pertanyaan terbuka di `docs/pertanyaan-lab-alur-verifikasi.md` |
| G19 | **Titik ukur sesi** — tambah/ubah/nonaktifkan titik, sinkron lintas perangkat — §55 | **Sisi API selesai di branch `feat/titik-ukur-sesi`** (22 Okt 2026, belum push): pilot Timer/Timbangan/Micrometer/Tekanan + 8 lembar jalur datar, `TitikUkurSesiTest` 12 test. **Gate MySQL belum. Sisi HP BELUM** — kontrak `docs/perintah-frontend-titik-ukur-sesi.md`. Lima pertanyaan terbuka di §55 |

### Yang sudah ADA sebelum pekerjaan ini dimulai

Supaya tidak dibangun ulang:

- Alur berjenjang 2 langkah di HP **sudah jalan** — kategori Suhu sudah menampilkan 11 alat,
  termasuk TITS dan TIDS.
- `lokasi` (lab/onsite), tabel `rooms`, `room_id` & `lokasi_nama` di sesi, endpoint CRUD ruangan,
  layar master ruangan di HP. `lokasi_nama` baru terpasang di 2 profil waktu permintaan 2 dimulai.
- Status `draft` + filter `?status=draft` + tombol Simpan Draf di setiap halaman lembar kerja.
- Seluruh backend OCR (lihat perm. 7).
- `AppMotion` + `TampilMasuk` — animasi sudah ada dan sudah dijaga test. Aturannya sengaja:
  bagian tanpa tabel dianimasikan, bagian bertabel polos (60 kotak angka jadi berat).
- Baris CMC TIDS **sudah ter-seed**: 3 rentang (0,86 / 1,4 / 3,1 °C).

### Jebakan yang sudah terbukti — jangan diulang

- **Sapuan yang memulangkan "tidak ada" wajib dibuktikan bisa memulangkan "ada".**
  Audit 9 Sep 2026 (§26) sempat menyimpulkan pH tidak punya test yang mengadu
  budgetnya ke master. Testnya ada — `UncertaintyBudgetTest`, dan malah untuk
  KEDUA lembar pH. Yang salah sapuannya: `grep -lі` diketik dengan huruf **і
  Kiril**, `grep` menolak opsinya, `xargs` memulangkan nol berkas, dan keluaran
  kosongnya kebaca persis seperti temuan. Bentuk kegagalan ini berbahaya karena
  **hasil nol dari perintah rusak tidak bisa dibedakan dari hasil nol yang
  benar**, dan yang kedua terasa jauh lebih memuaskan buat ditulis. Sebelum
  memercayai sapuan negatif: jalankan dengan pola yang PASTI ada dan lihat dia
  memulangkan sesuatu, atau periksa exit code-nya — bukan cuma keluarannya.

- **`sertifikat:bangun-ulang` TIDAK punya penjaga penandatangan.** Tombol
  "Cetak ulang PDF" di panel menolak sertifikat yang penandatangan bekunya beda
  dari yang berlaku sekarang (lihat `CetakUlangSertifikat`); perintah artisan-nya
  tidak. Lebih jauh: dia menyusun ulang snapshot, dan `footer.penandatangan`
  diambil dari **setelan organisasi yang berlaku saat itu**
  (`CertificateSnapshotBuilder` baris 446). Jadi sertifikat yang dulu
  ditandatangani orang lain akan diam-diam berganti nama jadi penandatangan
  sekarang — dokumen menyatakan seseorang menandatangani sesuatu yang tidak
  pernah dia tandatangani, dan nol error muncul. Periksa dulu sebelum
  menjalankannya di server.

- **Mengeluarkan field dari `fieldAdmin()` ikut menghapusnya dari daftar yang DISIMPAN.**
  `$opsional` di `atributDariRequest()` dibuka dengan `...fieldAdmin()`, jadi field yang
  dikeluarkan dari sana (biar teknisi boleh mengisinya) justru berhenti pernah ditulis ke
  database. Gejalanya persis seperti field yang dibuang: lolos validasi, respons 200, nilainya
  tidak pernah sampai. Jebakan ini **sudah tertulis** di komentar `thermohygro_standard_id` tepat
  di baris itu — dan `calibration_method_id` tetap terperosok ke lubang yang sama, satu baris di
  bawah peringatannya.

- **Saringan yang benar bisa melahirkan jalan buntu.** Menyaring dropdown alat ke lembar yang
  sedang dibuka menutup satu kelas kesalahan senyap (sesi dihitung pakai aturan alat lain), tapi
  membuat kategori yang belum punya alat mustahil dipakai — dropdown mati, tombol kirim menahan.
  Tiap saringan yang bisa menghasilkan **himpunan kosong** wajib punya jalan keluar di layar yang
  sama; menyuruh orang keluar ke menu lain dan menebak parameternya bukan jalan keluar.

- **Penjaga yang mengikat kode ke dokumen terkendali cuma boleh digeser sama pemilik lab, bukan
  sama yang lagi ngoding.** `TidsLembarKerjaTest` dulu menjaga urutan bagian *"ngikut urutan
  kertasnya dibaca dari atas"*. Menyeragamkan tata letak antar-lembar terdengar seperti kerapian
  murni, padahal dia memindahkan kotak relatif terhadap `SIDIK-FM-CAL-0506 Rev.4` — jadi waktu
  penjaganya merah, yang dibatalkan perubahannya, dan pilihannya diangkat ke pemilik lab.
  Pemilik memutuskan seragam (26 Agt 2026), dan baru sesudah itu penjaganya diganti — berikut
  alasan barunya, bukan dihapus. Yang bikin ini aman: kertas dan lembar cetaknya nggak ikut
  berubah, cuma urutan baca di layar. Kalau penjaga semacam itu merah dan nggak ada keputusan
  pemilik yang menyertainya, yang salah perubahannya — bukan penjaganya.

- **Mesin diberi PREMIS yang salah, lalu hasilnya dipercaya.** Pemeriksa
  `pembacaan_bukan_kelipatan_resolusi` berdiri di atas satu premis: angka yang dicatat dibaca di
  layar alat, dan layar itu punya satu daya baca tetap. Buat TITS premisnya nggak berlaku —
  alatnya pindah rentang (0,01 di bawah ~500 °C, 0,1 di atasnya), dan `equipments.resolusi` cuma
  satu skalar. Hasilnya 25 tuduhan salah ketik per sesi atas angka yang disalin apa adanya dari
  master lab. Sama persis dengan baris Suhu Ruang yang diadu ke rentang chamber: penggaris yang
  salah nggak menghasilkan error, dia menghasilkan **kebenaran yang dibalik** — angka yang benar
  diteriakin, yang salah lolos.

- **Peringatan palsu yang selalu muncul itu kerusakan, bukan kerapian.** Dia melatih admin
  menekan "SETUJUI TETAP" tanpa membaca, dan begitu itu jadi kebiasaan, peringatan yang benar
  ikut tenggelam. Di sesi Inkubator yang ditolak, satu-satunya temuan yang beneran menahan
  sertifikat berdiri di antara 24 baris yang menunjuk arah salah.

- **"Nggak dikirim" nggak boleh berarti "kosongkan".** `standard_id` & `tanggal_terima` ada di
  blok yang selalu ditulis, jadi tiap simpan ulang yang nggak membawanya menghapus isinya —
  tanpa error, dan yang menghapus bukan orang yang mengisi. Tetangganya sudah dilindungi sejak
  lama lengkap dengan komentarnya; dua kolom ini cuma nggak ikut. Buat lab terakreditasi,
  ketertelusuran yang hilang senyap itu temuan audit.

- **Satu `first()` yang menerima dua kunci sekaligus memilih diam-diam.** `$s->nama === $k ||
  $s->serial_number === $k` di dalam satu `first()` bikin yang menang cuma yang ID-nya terkecil.
  Di lab ini dua baris master berbagi seri `23P1005` — sensor RTD dan kalibrator Yokogawa yang
  menempel padanya — jadi baris Yokogawa di lembar tertaut ke dokumen sensor. Merknya kebetulan
  sama, jadi angkanya nggak salah; yang salah nomor sertifikat & ketertelusurannya. Prioritaskan
  kunci yang lebih spesifik, jangan gabungkan dalam satu lolos.

- **Penanda yang menempel ke POSISI, bukan ke nilai.** `titik_ke` dan indeks baris itu posisi,
  dan posisinya geser tiap bentuk lembar berubah — lembar generik Conductivity menyusut begitu
  alatnya dipilih. Kode sel revisi karena itu dikunci ke **titik ukur**, dan penandanya
  **disusun ulang tiap `_bangunTitik()`** jalan. Tanpa yang kedua, teknisi membuka lembar
  revisi tanpa satu pun kotak merah padahal admin sudah menandai — lalu kembali ke jalan aman:
  mengosongkan tabel dan mengetik ulang semuanya. Persis yang mau dicegah.

- **Satu kunci pilihan untuk banyak temuan sejenis.** `LembarTolak` mengunci pilihan ke
  `t.kode`, sementara kode mesinnya memang sama untuk temuan sejenis —
  `pembacaan_di_luar_rentang` muncul sekali per pembacaan. Empat baris di layar menyala-mati
  bersamaan. Selama yang disumbang cuma prosa itu cuma berisik; begitu temuan menyumbang
  **kode sel**, admin yang mau menandai satu kotak diam-diam menandai empat — dan tiga di
  antaranya angka yang justru sudah benar.

- **Kotak teks terisi, nilai di baliknya belum.** `BarisSensorState.pembacaan` (dan
  `BarisDeretState.nilai`) baru terisi sesudah `bacaUlang()`. Memulihkan grid dengan hanya
  menulis `TextEditingController.text` menghasilkan layar penuh angka yang oleh
  `sensorTerisi`, lencana Sensor Acuan, dan daftar peringatan dibaca sebagai **kosong** —
  sampai teknisi mengetuk satu sel. Payloadnya sendiri selamat (`toSubmission` memanggil
  `bacaUlang`), jadi yang rusak cuma apa yang dilihat orang: teknisi diberitahu "belum ada
  termokopel yang diisi" sambil menatap grid yang penuh.

- **Kode sel cuma jujur kalau menunjuk TEPAT SATU baris.** Matriks Autoklaf menaruh delapan
  baris besaran (`Temp. Disk 1`, `Indikator Pressure`, …) dengan `titik_ukur` **nol semua**.
  Satu kode yang cuma menyebut titik akan menunjuk delapan kotak sekaligus. Validator
  menghitung penghuni tiap (tahap, titik ukur, pengulangan) lebih dulu dan **tidak
  mengeluarkan kode sama sekali** kalau lebih dari satu — temuannya tetap muncul, yang hilang
  cuma kemampuan mengetuknya jadi penanda.

- **Jatuh diam-diam ke profil pH.** Nama alat yang tidak cocok memulangkan profil pH tanpa error;
  teknisi mengisi lembar pH untuk alat lain. Ejaan TIDS yang mengikat:
  `Temperatur Indikator dengan Sensor` — "Temperatur" bukan "Temperature", "dengan" huruf kecil.
- **Daftar yang ditulis tangan menyusut diam-diam waktu barang barunya nambah.** Data provider
  `CetakLembarKerjaOcrTest::alat()` mendaftar 7 kode alat. Waktu S3 dijawab dan 9 berkas geometri
  baru mendarat, daftarnya tetap 7 — jadi 17 lembar bisa dipindai sementara cuma 7 yang dijaga,
  dan yang 10 justru yang paling baru. Nol test merah, karena test yang tidak pernah dijalankan
  tidak pernah gagal. Sekarang providernya `glob` dari berkas yang benar-benar ada, plus
  `test_tiap_profil_punya_berkas_geometrinya_sendiri` yang menjaga arah sebaliknya.
- **Golden PNG cuma sah di macOS, dan ambangnya beda 150×.** `test/flutter_test_config.dart` di
  repo mobile: ambang **0,1% di macOS**, **15% di luar macOS**. `periksa-pr.yml` jalan di ubuntu,
  jadi memang buta terhadap pergeseran layout. Sebuah screenshot yang bergeser 7,14% lolos PR,
  mendarat di `main`, lalu **mematikan lima rilis desktop beruntun** — dan karena job `terbitkan`
  menunggu `build`, halaman unduh Firebase ikut beku ~23 jam. Dibereskan di PR #102: rilis
  desktop tidak lagi digerbangi golden, gerbangnya pindah ke job `Golden (macOS)` waktu PR.
  Konsekuensi yang menempel: **`--update-goldens` hanya boleh dijalankan di macOS**, dengan
  Flutter versi yang sama persis dengan CI (`3.44.6`), dan hanya berkas yang memang berubah yang
  di-commit — sisanya dikembalikan.
- **`git fetch <branch>` TIDAK memajukan branch lokal.** Dia cuma menulis `FETCH_HEAD`. Dan
  `git checkout <branch>` waktu kita memang sudah berada di branch itu menjawab `Already on
  '<branch>'` lalu tidak melakukan apa pun. Gabungan keduanya menghasilkan pohon kerja yang
  **masih tertinggal padahal kelihatan baru saja disegarkan** — tanpa satu pun peringatan.

  Ini memakan tiga putaran waktu memperbarui golden Chlorin (25 Agt 2026). Urutan
  `git fetch origin <branch>` → `git checkout <branch>` → `flutter test --update-goldens`
  merender **kode lama**, lalu menulisnya sebagai golden "baru". Yang lahir bukan error:
  sebuah PNG yang kelihatan sudah diperbarui tapi memotret tampilan sebelum perubahan.
  CI menolaknya dengan selisih **7,15%** — praktis sama dengan 7,14% milik golden lama.

  Tanda pengenalnya ada di ukuran berkas. Render ulang yang benar menggeser ukurannya jauh;
  yang salah cuma meng-encode ulang gambar yang sama:

  | | ukuran | selisih |
  |---|---|---|
  | render dari pohon basi | 234.478 → 234.567 | **+89 B** — bohong |
  | render dari pohon benar | 234.478 → 233.606 | **−872 B** — sah |

  Jadi sebelum commit golden, jalankan `git diff --stat`: pergeseran puluhan byte berarti
  pohonnya salah, bukan golden-nya. Yang memajukan branch lokal itu `git pull`, atau
  `git checkout -B <branch> origin/main` kalau memang mau menimpanya.
- **Dua repo ini punya branch bernama sama (`claude/hai-kp62fs`).** Jadi `git push origin
  claude/hai-kp62fs` yang dijalankan dari repo yang keliru **berhasil** — dia mendorong branch
  repo itu, dan yang keluar `Everything up-to-date`. Persis seperti push yang sukses, padahal
  yang mau didorong ada di repo sebelah dan tidak ke mana-mana. Pastikan `pwd` dulu; kalau
  ragu, `git log --oneline -1` menunjukkan repo mana yang sedang dipegang.
- **Nama alat pelanggan TIDAK pernah byte-exact — jangan pernah mencocokkannya dengan `=`.**
  `CalibrationProfileRegistry::cocokkanNama()` sengaja menerima kunci yang **nempel di tengah**
  nama ("Turbidimeter Hach", "pH Meter Mettler Toledo", "Water Bath"), mengabaikan besar-kecil
  huruf, dan mencoba kunci terpanjang duluan. Itu satu-satunya tempat aturannya hidup, dan
  docblock-nya sudah mewanti: *"kalau aturannya mau diubah, ubah di `cocokkanNama` — jangan bikin
  salinan ketiga."*

  Godaannya besar karena `WHERE nama_alat_kemampuan = ?` kelihatan jauh lebih sederhana. Yang
  terjadi kalau dituruti: alat pelanggan yang **sah dan terdaftar** hilang dari daftar pilih,
  teknisi mengira belum ada, lalu menambah duplikat — dan duplikat itu **tidak punya baris CMC**,
  jadi sesinya jatuh ke jalur generik dan U95-nya terbit lebih kecil daripada yang diakreditasi.
  Alatnya ada, tidak muncul, dan tidak ada satu pun error di sepanjang jalur itu.

  Dijaga `DaftarAlatPerLembarTest::test_alat_berejaan_alias_tetap_muncul` — dibuktikan merah
  dengan mengganti penyaringnya jadi perbandingan teks: "Turbidimeter Hach" langsung hilang total
  dari hasil.
- **Kotak yang mendeklarasikan sumbernya tapi tidak ada yang mengisi.** `$this->field(...)`
  memberi `pilihan` nilai bawaan `[]`. Jadi sebuah kotak bisa lahir lengkap dengan
  `sumber: 'master_thermohygro'` tanpa satu pun kode yang benar-benar mengisinya — dan itu
  **bukan error di mana pun**. Layar teknisi menggambar dropdown dari daftar yang dibawa bentuk,
  daftar kosong bikin dia jatuh ke cabang teks mati, dan sesinya tetap tersimpan dengan
  `thermohygro_standard_id` **null**.

  Kejadian di **7 dari 17 lembar** sekaligus — TITS, TIDS, dan kelima Enclosure — dan seperti
  biasa yang bolong justru yang paling baru. Akibatnya bukan kosmetik: koreksi kondisi lingkungan
  berikut U95-nya tidak menempel ke unit mana pun, kelas kesalahan yang sama dengan Env. Condition
  tiga alat yang meleset 10 Agustus 2026.

  TIDS bahkan punya jalur cadangan yang **juga** mati, dan yang ini lebih halus karena kelihatan
  bekerja: `baris_thermohygro` di kop terisi, labelnya benar, tapi dicocokkan ke koleksi
  `whereNull('parameter_kondisi')` milik `tautkanStandar()` — saringan untuk KALIBRATOR. Karena
  `ThermohygroSeeder` **selalu** mengisi kolom itu, keempat barisnya mustahil ketemu dan selalu
  pulang `terdaftar: false` dengan `standard_id` null.

  Dijaga sekarang oleh `ThermohygroSemuaLembarTest` (dropdown wajib berisi, tiap pilihan wajib
  menunjuk baris `standards` nyata yang memang thermohygro) dan
  `SemuaProfilLembarKerjaTest::test_tiap_sumber_master_punya_golongan_dan_alasan` — tiap
  `sumber: master_*` wajib digolongkan **diisi profil** atau **ditarik aplikasi**, berikut
  alasannya. Sumber master ke-5 tidak bisa lahir tanpa yang menulisnya memutuskan siapa
  yang mengisinya.
- **Grup Inlab/Insitu thermohygro memang BEDA per lembar — jangan diseragamkan.** Yang
  menentukan cetakan formulirnya, bukan tempat unitnya diparkir. `ConductivityProfile` dan
  `TidsProfile` menaruh TH-7 di **Insitu** mengikuti `SIDIK-FM-CAL-0510_Rev.5` dan kop TIDS,
  sementara lembar lain menaruhnya di **Inlab**, dan `thermohygro-lab.json` mencatat
  penempatannya `Inlab (Lab. Gaya)`. Ketiganya benar untuk konteksnya masing-masing —
  `standard_id` yang tersimpan sama persis, yang beda cuma di bawah judul mana kotaknya muncul.
  Menyeragamkannya ke satu daftar global akan membuat kop dan dropdown di lembar yang sama
  saling bertentangan. `ThermohygroSemuaLembarTest` sengaja cuma mengunci **keanggotaan**
  ketujuh unit, bukan grupnya.
- **Tahap build yang butuh `vendor/` jangan bikin `composer install` kedua.** Tahap aset Docker
  butuh `vendor/filament` (tema Filament v4/v5 mengimpor CSS-nya dari sana), padahal
  `.dockerignore` membuang `vendor` dari konteks build. Jawaban pertamanya — tahap composer
  terpisah di atas image `composer:2`, sengaja **bukan** menyalin dari tahap PHP supaya
  "resolusi platform tidak berubah diam-diam" — justru yang meledak di deploy pertama
  (26 Agt 2026, commit `3d02d73`):

  ```
  filament/support v5.6.8 requires ext-intl * -> it is missing from your system.
  ```

  Image resmi PHP **tidak pernah** membundel `intl`: dia butuh ICU dan harus dipasang eksplisit,
  dan `composer:2` tidak membutuhkannya untuk kerjanya sendiri. Tahap PHP di Dockerfile sudah
  memasangnya sejak lama lewat `install-php-extensions` — jadi satu-satunya tahap yang platformnya
  benar justru yang dihindari. Alasan yang ditulis waktu itu terbalik.

  Yang penting dipegang: kalau sebuah tahap build butuh isi `vendor/`, **ambil dari tahap yang
  memang menerbitkan `vendor/` itu**, jangan pasang ulang di image lain. Resolusi kedua bukan cuma
  mubazir — dia berjalan di atas platform yang berbeda dari yang benar-benar dikirim. Sekarang
  Dockerfile punya tahap `php-dasar` yang jadi dasar image akhir sekaligus sumber
  `vendor/filament`, dan `composer install` cuma jalan sekali per build.

  Cara membuktikannya tanpa Docker (sandbox tidak punya daemon): salin `composer.json` +
  `composer.lock` ke direktori lain, sisipkan `"platform-overrides": {"ext-intl": false}` ke
  **lock**-nya — bukan ke `composer.json`, karena `install` membaca override dari lock — lalu
  jalankan perintah yang sama persis dengan yang di Dockerfile.
- **Kotak yang menjanjikan pencocokan di docblock, tapi pencocoknya tidak pernah ditulis.**
  `EnclosureProfileBase::STANDARD_TERCETAK` punya kunci `cocok` berikut docblock yang menyatakan
  dia "dipakai mencocokkan ke baris master standar lewat nama ATAU nomor seri". Pencocoknya
  **tidak pernah ada**. Lembar Enclosure mengirim baris standar apa adanya — cuma `label` +
  `cocok`, tanpa `standard_id` — sementara `TitsProfile` memanggil `tautkanStandar()` dan
  karenanya jalan.

  Bandingkan satu baris:

  ```
  TitsProfile.php:682          return $this->tautkanStandarTitik($this->tautkanStandar(...));
  EnclosureProfileBase.php:730 return $this->isiPilihanThermohygro($bentuk);
  ```

  Jatuhnya beruntun dan senyap: HP membaca `json['standard_id']` → null → sesi tersimpan tanpa
  standar → `merkKalibrator(null)` → null → `syaratKurang()` → `semuaBelum()` → **SELURUH titik
  dicap belum dihitung**. Yang sampai ke admin bukan "standarnya belum dipilih", tapi
  `titik_kosong` plus `titik_tidak_terhitung` di tiap titik — enam peringatan dari satu sebab,
  dan sebabnya yang paling tidak kelihatan di antara semuanya. Kelima lembar Enclosure kena
  sekaligus karena mewarisi kelas yang sama. Dilaporkan pemilik lab 26 Agt 2026 sebagai sesi
  Inkubator yang di-reject.

  **`EnclosureSesiTest` hijau selama itu** karena dia menyuapkan `'standard_id' => $standar->id`
  langsung ke payload, diambil sendiri dari database — tidak pernah lewat `bentukLembarKerja()`.
  Test membuktikan kalkulatornya benar sambil membiarkan jalur yang dilewati manusia putus.
  Ini kelas kegagalan yang sama dengan template OCR 7 → 17: penjaga yang menguji dari sisi
  yang salah.

  Dijaga sekarang oleh `EnclosureStandarTertautTest` — dibuktikan merah dengan mematikan
  panggilan `tautkanStandar()`: **0 dari 11 lulus**.

  Dua hal ikutan yang ketemu waktu memperbaikinya:
  - Baris Recorder **cuma bisa tertaut lewat nomor seri**. Kertas nyetak "Graptech GL840-SDWV",
    master menulis "Graphtech GL840" — beda huruf DAN beda model. Kalau pencocokan seri suatu
    saat dibuang "biar sederhana", seluruh sesi Recorder diam-diam berhenti terhitung.
  - **Yokogawa CA 150 tidak tercetak di kertas Rev.3** padahal dia kalibrator enclosure yang
    paling kepakai (master olah datanya sendiri bernama `..._Constant_Yokogawa.xlsm`).
    Ditambahkan mengikuti `FORM VALIDASI rev. 11` (24 Mei 2024: *"Remove std. Victor / Add std
    kalibrator yokogawa"*). Victor sengaja TIDAK dibuang walau rev. 11 memintanya — kertas yang
    dipegang teknisi masih memuatnya, dan dia tampil sebagai baris `terdaftar: false`.
- ~~**Enclosure tidak punya `equipment_id`**~~ — sudah dibereskan di `dfe8ef8`; bagian
  `identitas_alat` sekarang membawanya, dan 15 test di `EnclosureKepalaLembarTest` merah kalau
  hilang lagi.
- **Titik di kode kolom = "nilai turunan".** `FieldLembarKerja.turunan` membacanya dari
  `kode.contains('.')`, dan kolom turunan tidak diberi kotak isian sama sekali. Jadi
  `dimensi.panjang` tampil di layar tapi **tidak bisa diketik**, tanpa satu pun error. Kolom yang
  diketik teknisi pakai garis bawah (`dimensi_panjang`), yang dihitung saja yang pakai titik
  (`dimensi.volume`).
- **Baris "Suhu Ruang"** di grid Enclosure sudah diisi teknisi tapi dibuang sebelum dikirim —
  backend belum punya tempat menampungnya.
- **`php artisan test -d "DB_CONNECTION=mysql"` DIABAIKAN.** `phpunit.xml` memaksa
  `sqlite::memory:` lewat `<env>`, dan cuma environment variable yang menimpanya:
  `DB_CONNECTION=mysql DB_DATABASE=sidik_test php artisan test`. Dengan flag `-d`
  test-nya tetap jalan di SQLite dan **tetap hijau** — jadi "sudah diverifikasi di
  MySQL" bisa jadi klaim palsu tanpa satu pun tanda. Buktikan dengan test kecil yang
  mencetak `DB::connection()->getDriverName()`.
- **Verifikasi di MySQL lokal MENYEMBUNYIKAN test yang kurang `RefreshDatabase`.** Kebalikan dari
  jebakan di atas, dan sama-sama bikin "sudah diverifikasi" jadi klaim yang meleset. Database
  MySQL lokal (`sidik_test`) **awet** — tabelnya masih ada dari run sebelumnya. Jadi test yang
  menyentuh database tanpa trait `RefreshDatabase` tetap **hijau di lokal**, karena tabelnya
  kebetulan ada. CI jalan di `sqlite::memory:` yang benar-benar kosong untuk test semacam itu,
  dan di sana yang keluar `no such table`.

  Kejadian 25 Agt 2026: `EnclosureProfileBase::bentukLembarKerja()` mulai membaca master
  `standards` (buat mengisi dropdown thermohygro). `Tests\Unit\EnclosureProfilTest` memanggilnya
  tanpa `RefreshDatabase` — **1.874 test hijau di MySQL lokal**, lalu **5 error di CI**.

  Jadi kalau perubahannya membuat kode yang tadinya bebas-database jadi menyentuh database,
  jalankan **dua-duanya**: `php artisan test` (SQLite, sama dengan CI) *dan*
  `DB_CONNECTION=mysql DB_DATABASE=sidik_test php artisan test`. Yang satu menangkap presisi
  desimal & FK, yang satu lagi menangkap tabel yang belum dimigrasi.
- **SQLite menyembunyikan FK.** `PRAGMA foreign_keys` diabaikan di dalam transaksi,
  dan `RefreshDatabase` membungkus tiap test dalam transaksi — jadi FK komposit
  antar-lab tidak pernah benar-benar diuji di SQLite.
- **Test yang menyandar ke rentang AUTO_INCREMENT merah cuma waktu suite PENUH jalan di
  MySQL.** `RefreshDatabase` di MySQL memigrasi sekali lalu membungkus tiap test dalam
  transaksi. Rollback mengembalikan barisnya, tapi **counter AUTO_INCREMENT-nya tidak ikut
  balik** — dan tiap tabel naik dengan laju berbeda tergantung berapa baris yang dibikin
  test-test *sebelumnya*. Jadi dua tabel yang id-nya berdekatan di awal suite melar berjauhan
  makin ke belakang.

  `IdPelangganDiDaftarArsipTest::test_id_folder_yang_dikirim_ke_rute_pelanggan_membuka_pt_lain`
  berdiri di atas premis "id FOLDER yang dikirim ke rute pelanggan membuka PT LAIN yang ADA" —
  premis yang cuma berlaku selama rentang `folders` dan `customers` bertumpang tindih. Kelasnya
  hijau 6/6 sendirian; dijalankan sesudah `GlobalSearchTest` (yang bikin Customer tanpa bikin
  Folder, jadi `customers.AUTO_INCREMENT` = 23 sementara `folders.AUTO_INCREMENT` = 17) rutenya
  balas 404, `continue` melewatinya, dan assert-nya merah **tanpa satu pun kode produksi yang
  rusak**. CI tidak pernah melihatnya: `phpunit.xml` jalan di `sqlite::memory:`, yang dibangun
  ulang tiap test sehingga id-nya selalu balik ke 1 dan premisnya selalu kebetulan berlaku.

  **Sudah dibereskan** (28 Agt 2026), dengan membetulkan test-nya — endpoint-nya memang sudah
  benar. Dua hal yang dikerjakan, dan dua-duanya perlu:

  1. Id folder **dipatok** ke id pelanggan urutan kebalik (`forceCreate(['id' => ...])`, karena
     `id` sengaja di luar `#[Fillable]` milik `Folder`), diturunkan dari id pelanggan yang
     benar-benar terbentuk — bukan angka harfiah, jadi kebal terhadap pergeseran counter.
  2. `continue` waktu bukan-200 diganti `assertOk()`. Yang bikin ini bertahan lama bukan
     404-nya, tapi **404 yang dilewat diam-diam**: setup yang bubar kelihatan persis seperti
     "tidak ada yang tertukar".

  Aturan umumnya: kalau sebuah test perlu id dari dua tabel saling menabrak (atau saling
  menghindar), **patok id-nya dari nilai yang dibaca saat itu juga** — jangan pernah berharap
  AUTO_INCREMENT-nya berdekatan, dan jangan `continue` melewati respons tak terduga di dalam
  loop yang menghitung. Sekaligus: `phpunit.mysql.xml` sudah mewanti "seeder/test yang mematok
  `id => 1` putus FK-nya di MySQL saja" — mematok **angka harfiah** memang salah; yang benar
  mematok dari id yang barusan terbentuk.
- **`flutter analyze` mengedit `analysis_options.yaml` sendiri** ("Upgrading analysis_options.yaml
  to exclude build and platform directories"). Selalu keluarkan dari commit.
- **`flutter test` hijau bukan bukti UI hilang** — sebagian besar test pindai menguji layanan
  langsung, tidak lewat tombol.
- **AUTO_INCREMENT MySQL nggak ikut di-rollback, jadi test yang menyandar ke "dua id berdekatan"
  merah CUMA di suite penuh.** `RefreshDatabase` di MySQL memigrasi sekali lalu membungkus tiap
  test dalam transaksi — rollback-nya mengembalikan barisnya, tapi **counter AUTO_INCREMENT-nya
  nggak ikut balik**. Tiap tabel naik dengan laju berbeda, tergantung berapa baris yang dibikin
  test-test sebelumnya, jadi `customers` dan `folders` **melar berjauhan** makin ke belakang suite.

  `IdPelangganDiDaftarArsipTest::test_id_folder_yang_dikirim_ke_rute_pelanggan_membuka_pt_lain`
  berdiri di atas premis "id folder yang dikirim ke rute pelanggan membuka PT LAIN yang ada" —
  dan premis itu cuma berlaku selama dua rentang id-nya masih bertumpang tindih. Begitu melar,
  rute pelanggannya balas 404, `continue` melewatinya, `$tertukar` tetap 0, dan
  `assertGreaterThan(0, ...)` merah. Yang merah **penjaganya, bukan kodenya**.

  Dibuktikan 28 Agt 2026 di HEAD bersih (`03a4d1c`, nol kode TIDS): kelasnya **sendirian → 6/6
  hijau**; didahului satu kelas lain yang bikin Customer tanpa Folder (`GlobalSearchTest`) →
  **test yang sama merah**, dengan `folders` berhenti di 17 dan `customers` di 23. Di suite penuh
  MySQL dia merah baik di HEAD bersih (2.257 test, 1 gagal) maupun di cabang TIDS (2.268 test,
  1 gagal) — kegagalannya itu-itu juga, jadi **bukan regresi**.

  CI hijau karena jalan di `sqlite::memory:`: di sana `RefreshDatabase` membangun ulang
  database-nya, id-nya balik ke 1 tiap test, dan premisnya selalu kebetulan berlaku. Jadi ini
  gerbang MySQL lokal doang. Kalau mau dibereskan, yang dibetulkan **test-nya** — patok id-nya
  eksplisit atau bandingkan lewat nama, jangan menyandar ke rentang id — bukan endpoint-nya.
| G18 | Alat baru **Anak Timbangan (OIML R111)** — §29 | **BERES di server** (10 Sep 2026) — alat ke-29, kelompok Massa, **di luar lampiran akreditasi** (kertasnya sendiri menyebut Non KAN). Rumusnya dibuktikan di Python SEBELUM PHP: **1033 pengaduan sel-demi-sel, nol beda** pada 5·10⁻⁶, ditegakkan `AnakTimbanganMasterTest` (12 test / 1011 asersi). **Nol kolom baru**. Tiga kerusakan rujukan dibetulkan dengan ARAH yang ditegakkan test — yang terbesar kolom koreksi apung yang memakai massa keping PERTAMA untuk dua belas keping lain, meleset sampai 2,58 mg pada keping bertoleransi 0,10 mg. Temuan terbesar justru bukan itu: sel berlabel `Rata-rata STDev` ternyata berisi SIMPANGAN BAKU dari enam simpangan baku harian, lebih kecil dari keterulangan hari mana pun — kalau lab menjawab yang dimaksud gabungan harian, **U95 seluruh sertifikat naik ~1,9x**. Ditiru karena `FORM VALIDASI` mencatatnya sebagai perubahan metode yang sengaja & sudah divalidasi. Enam gerbang penerbitan dipasang; master sendiri menerbitkan `#VALUE!` di lima dari dua puluh baris dan satu keping 10 g sebagai 5,500163 g (meleset 45 %). Kertas Rev.0 dibaca lebih dulu dan menyumbang empat temuan yang tidak ada di workbook. 23 pertanyaan lab. **Sisi mobile BELUM** — `docs/perintah-frontend-anak-timbangan.md` §5 memasang lima butirnya |
| G19 | **Sertifikat Flowmeter tercetak dalam satuan hitung, bukan satuan alat pelanggan** — cacat di dalam G14/G17 | **BERES di server** (17 Sep 2026) — bukan alat baru: satu cacat cetak yang hidup diam-diam sejak alat ke-27 & ke-28 mendarat. Mesin hitungnya sengaja dipindah ke L (Totalizer) / Lpm (Flowrate) supaya satu mesin melayani semua satuan, dan `uncertainty_calculations` menyimpan angka yang SUDAH dikonversi. Yang tidak pernah terjadi: membaliknya lagi waktu mencetak. Alat yang layarnya menunjukkan **3,0 m3/h terbit dengan 50,0 Lpm** di kolom Unit Under Test. `FlowmeterCalculator::konversiBalik()` ditulis untuk ini sejak awal — docblock-nya bahkan menyebut *"Dipakai jalur SERTIFIKAT"* dan menghitung selisih 16,7x-nya — lalu **nol pemanggil**. Master membagi balik dengan faktor yang sama (`SERTIFIKAT!E26 = 'PERHITUNGAN FC'!D63 / DATABASE!$S$22`). **Kenapa tidak ketahuan:** dua sesi contohnya bersatuan `L` dan `LPM`, dua-duanya faktor 1,0 — nol test yang pernah melewati jalur konversi sama sekali. Dan angkanya sendiri tidak pernah terlihat ganjil, karena **kolom satuannya ikut berubah**: tabelnya konsisten dengan dirinya sendiri, cuma tidak dengan alat yang dikalibrasi, tidak dengan kop sertifikat (yang membaca `raw_measurements.satuan` dan sudah menulis `m3/h`), dan tidak dengan jumlah desimalnya (yang lahir dari `equipments.resolusi`, juga bersatuan alat). Satu dokumen, dua satuan untuk besaran yang sama. **Bentuknya:** hook baru `CalibrationProfile::cetakDalamSatuanAlat()` yang memulangkan CLOSURE, bukan faktor — satuan berbasis massa butuh densitas, dan densitas dibaca PER TITIK. Bawaannya `null`, jadi profil lain nol tersentuh. Densitasnya diambil dari sumber yang SAMA yang dipakai waktu menghitung: UFM membaca `flow_densitas_uut` yang diketik teknisi, gravimetri memanggil `FlowmeterGravimetriCalculator::densitasTerkoreksi()` — fungsinya, bukan salinannya, yang karena itu dijadikan publik. **Yang sengaja tidak berubah:** sesi bersatuan `L`/`LPM` nol pergeseran (hook-nya memulangkan `null` untuk faktor identitas, bukan closure identitas, supaya ejaan `Lpm` tidak diam-diam jadi `LPM`), sertifikat yang sudah terbit nol pergeseran (snapshot dibekukan waktu terbit — ada test yang menguncinya), dan bentuk JSON snapshot nol kunci berubah, jadi **sisi mobile nol pekerjaan** (dia sudah membaca `hasil[].satuan` per baris). Titik yang bahan baliknya HILANG sesudah hitungannya tersimpan **memblokir sertifikatnya** dengan pesan yang menyebut nomor titiknya — bukan diam-diam mencetak angka hitung berlabel `kg/h`; `GenerateCertificate` menangkapnya, menyetempel sertifikatnya `gagal`, dan mengirim pesannya ke admin. Dijaga `FlowmeterSatuanSertifikatTest` (7 test / 64 asersi), dan penjaganya **dibuktikan menahan**: hook-nya dimatikan → 5 dari 7 merah; labelnya dibiarkan pindah tapi angkanya tidak → 3 merah lagi. Kontraknya ditulis di `docs/perintah-frontend-flowmeter.md` §0.1 |
| G20 | Alat baru **Volumetric Glassware** (enam alat lampiran, dua keluarga) — §36 | **BERES di server** (22 Sep 2026) — V20 dan budget diadu ke kedua workbook dari masukan mentah, angka cetak sertifikat master (V20, Correction, U95 0,003 & 0,34) terbukti lewat jalur HP → simpan → validator → hitung ulang. Nol kolom baru. 13 pertanyaan lab. **Sisi mobile BELUM** — `docs/perintah-frontend-volumetric.md` |
| G21 | Alat baru **kelompok Gaya**: Mesin UTM & Load Cell — §37 | **BERES di server** (24 Sep 2026) — alat ke-40 & ke-41, kelompok besaran baru. Rumusnya dibuktikan di Python lawan ketiga workbook SEBELUM PHP, dan hasil yang menentukan: **mesin GUM yang sudah ada mereproduksi master persis**, termasuk pemotongan `v_eff` ke bawah — nol mesin agregasi kedua. CMC diadu ke lampiran akreditasi, cocok persis, sekaligus menggugurkan satu dari enam temuan panduan (G9). **Nol kolom baru**: dua blok tingkat-sesi (preload & misalignment) masuk `spesifikasi_alat`, dua belas bacaan per titik memakai sumbu `peran_sensor` yang sudah ada. Kedua alat berbagi satu kelas induk `GayaProfile`, jadi sisi HP **satu layar untuk dua alat**. Satu penyimpangan master DISENGAJA: workbook Load Cell memakai `Y` di kolom `Standard Value` cuma pada cabang satuan kN sementara lima cabang lain dan penjaganya masih `Z` — suntingan yang berhenti di tengah, yang kalau ditiru bikin angka tercetak berubah arti tergantung satuan tampilan; sistem memakai `Y` untuk semua satuan dan menulis selisihnya di jejak audit sesi. **Proving Ring SENGAJA ditunda** (G11): koreksi standarnya hilang di semua titik karena `ISERROR` menelan `VLOOKUP` yang gagal jadi sel kosong yang dibaca nol — kelas kesalahan yang AGENTS.md larang ditiru, dan konsekuensinya (sertifikat Proving Ring yang sudah terbit tidak memuat koreksi standar) perlu diketahui lab lebih dulu. 12 pertanyaan lab. **Gerbangnya menangkap dua kekeliruan sendiri sebelum satu pun sertifikat gaya terbit**, dua-duanya tanpa error: kolom `Standard Value` & `Unit Under Test` TERTUKAR dan yang satu 102x terlalu besar (titik 100 kgf tercetak `10193,7`) karena `nilaiStandarDariKoreksi()` belum dinyalakan — preseden Waktu & Frekuensi yang terlewat; dan sesi contoh UTM titik 300 kgf kehilangan satu pembacaan `300,2` sehingga rata-ratanya meleset 0,0084 kgf — pada satu desimal angka cetaknya SAMA, jadi yang menangkapnya asersi nilai penuh 5x10⁻⁶, bukan pemeriksaan angka cetak. Penjaga barunya mengadu **snapshot sertifikat** (bukan kolom mentah) untuk keenam belas titik kedua alat, plus satu asersi hubungan: `Correction` wajib sama dengan `Standard Value − UUT`. **Sisi mobile BELUM** — `docs/perintah-frontend-gaya.md`. **25 Sep 2026: jalur simpan dari HP dibetulkan** (§37c) — tabel Preload menimpa seluruh blok Gaya, bacaan UP/DOWN Proving Ring tidak pernah dibaca, dan beban keterulangan Timbangan yang diketik hilang; dijaga `KontrakLembarSemuaAlatTest` yang menyapu semua profil |
| G22 | Semua lembar kerja jadi **dua halaman** (persiapan \| pengukuran) — §37d | **BERES di server** (26 Sep 2026) — satu aturan `CalibrationProfile::susunDuaHalaman()` di endpoint lembar kerja & generator mock, diturunkan dari isi bagian; 39 lembar yang tadinya satu gulungan kini dua halaman, Gaya tidak diubah. Dijaga `LembarKerjaDuaHalamanTest` (ke-42 profil lewat endpoint: tepat [1, 2], standar di 1, tabel & penutup di 2, isi bagian lain tidak berubah). Generator mock kini SELALU SQLite in-memory yang di-seed — tidak pernah membaca produksi. **Sisi mobile**: grid Enclosure pindah ke halaman terakhir, mock & test disesuaikan — PR mobile |
| G23 | **Arsip: folder perusahaan kosong & cari tidak menyaring** — §37e | **BERES di server** (26 Sep 2026) — daftar akar Arsip yang dibuka admin membuatkan folder akar untuk tiap PT yang belum punya; `?search=` jadi alias `?q=`. Dijaga `FolderTiapPelangganTest`. Nama pelanggan asli ikut dibuang dari `storage/app/few_shot/README.md`. **Sisi mobile BELUM**: parser Arsip membuang baris sertifikat & unggahan, tombol tulis tampil untuk semua peran, jalur unggah belum ada — diserahkan ke pengerja UI |
| G24 | **Revisi & pembatalan sertifikat** — §38 | **DIKERJAKAN** (1 Okt 2026, branch `feat/revisi-koreksi-sertifikat`) — revisi `-Rn` bersnapshot salinan, batal final + jadwal alat (D3), penyaring nomor `-R`, halaman QR digantikan/dibatalkan + nama disamarkan, status di aplikasi pelanggan. Dua penyimpangan disengaja di §38.7. Mobile lab & pelanggan di PR masing-masing |
| G25 | Alat baru **Tekanan** (Pressure/Vacuum/Differential) & **Piston Volume** (Piston Pipette, Dispensett, Buret Digital) — §39 | **SERVER DIKERJAKAN** (28 Sep 2026, branch `feat/tekanan-piston-volume`) — enam profil, dua kalkulator, rekonsiliasi 962 + 274 sel master; acuan sha256 + log metode append-only + versi rumus terstempel & diadu validator + harness uji paralel (§39a). Sesi yang memicu T-1/T-2/T-11 (dan piston G-2/G-7/G-8 bila terpicu) DITAHAN menunggu TM — P-1/P-2/P-11, V-7/V-11/V-12. Mobile: fixture generator, cabang mock, dan selisih `M_i − M_{i−1}` di tabel kumulatif SUDAH. Sisa: suite penuh SQLite+MySQL, sertifikat arsip dari lab (§39a butir 5), OCR-3 menunggu persetujuan |
| G26 | **Paket 29 Sep**: gerbang pengesahan, pelacakan, penugasan, API data pelanggan, sinkron antar-perangkat — §40 | **TERKIRIM** (30 Sep 2026) — API PR #203 di-merge & terdeploy (merge commit `0783148`; `/api/health` `deploy.versi` cocok), berisi patch paket (Slice A–F) + siaran realtime dari ketiga controller baru. Mobile lab PR #183 (menyerap #184 sentence case dan #185 penyamaran nama pelanggan) terbit sebagai rilis **v1.0.620**. Sakelar `GERBANG_PENGESAHAN` & `PEMISAHAN_WEWENANG_MEMBLOKIR` tetap mati; K4 wajib dijawab sebelum gerbang dinyalakan (§40.3). Aplikasi pelanggan di repo baru `sidik-pelanggan-mobile`. Sisa: golden mobile, Firebase pelanggan; stabilisasi tes & throttle di §40.6 |
| G27 | **Permintaan kalibrasi dari pelanggan** + preferensi notifikasi + penyaring `/equipments` & `/certificates` + restyle halaman verifikasi — §41 | **DIKERJAKAN** (30 Sep 2026, branch `feat/permintaan-kalibrasi`, PR menunggu tinjauan) — empat tabel additive, 8 rute pelanggan + 6 rute lab, penerimaan melahirkan Order/OrderItem/Equipment utuh-atau-tidak-sama-sekali. Kontrak: `docs/perintah-frontend-permintaan.md`. **TERKIRIM** (API #205, `7063b53`). Sisa "belum"-nya pindah ke G28 |
| G28 | **Koreksi data pelanggan, foto pelat nama, resi & jadwal teknisi, ringkasan email mingguan** — §42 | **DIKERJAKAN** (1 Okt 2026, branch `feat/revisi-koreksi-sertifikat`, satu PR bersama G24) — tiga tabel/kolom additive (`koreksi_pelanggan`, `foto_pelanggan`, kolom resi/jadwal, `equipments.catatan_pelanggan`), 12 rute pelanggan + 7 rute lab, semua rute ber-ID ikut `IsolasiPerusahaanTest`. Kontrak: `docs/perintah-frontend-revisi-koreksi.md`. K42-1..11 default aman, belum ditanyakan |
| G29 | **Paket pra-rilis 30 Sep — Gelombang 1 tanpa keputusan** (B04, B06, B08, B12) — §43 | **DIKERJAKAN** (1 Okt 2026, branch `fix/g1-wewenang-tanpa-keputusan`) — tarik-pengajuan hanya pengaju (403), akun non-aktif 401 + token dicabut, reject bersyarat 409, saring tahap pelacakan sebelum paginasi. Lima test penjaga merah→hijau. **TERKIRIM** (API #209, `bfc1c1f`). **Lanjutan 2 Okt** (branch `fix/g1-pemisahan-wewenang`): K-30-03 = blokir → B01, B02, B03 + `sahkan` tanpa mode peringatan, sakelar dicabut (§43.1b). Sisa G1 menunggu K-30-04/05/10/16 (§43.2). **Lanjutan 2 Okt sore** (branch `test/simulasi-lab-serentak`): simulasi lab serentak + deadlock nomor sesi ditutup (§43.3), **LIVE `3eff913`**. **3 Okt** (branch `fix/penomoran-pelanggan-serentak`): deadlock nomor permintaan & order ikut ditutup, **LIVE `f6e3666`**. Batas login jadi per akun + IP (branch `fix/batas-login-per-akun`) |
| G30 | **Super admin semua aksi tulis + Order Number wajib** (K-49-14) — §51 | **DIKERJAKAN** (15 Okt 2026, branch `feat/super-admin-semua-aksi`) — super admin lolos tiap rute tulis admin/teknisi lewat `EnsureUserHasRole::lolosTulisSuperAdmin()`, cabang "admin boleh X" pindah ke `User::punyaHakAdmin()`, pemisahan wewenang tetap memblokir (approve & sahkan), `approve()` + panel menolak sesi tanpa Order Number (`422 nomor_order_wajib`). Panel tetap baca saja untuk super admin. **Sebagian dibalik §52 (K-50-01/02/07).** Kontrak HP: `docs/perintah-frontend-super-admin-order.md`. Gate MySQL penuh belum |
| G31 | **Revisi 15 Okt: Tolak & pengesahan dicabut, No. Sertifikat diketik, tarik sertifikat, edit admin + bandingkan** (K-50-01/02/03/04/07/13) — §52 | **DIKERJAKAN** (15 Okt 2026, branch `feat/super-admin-semua-aksi`, G1 API) — migrasi additive (`input_asli`, enum `ditarik`), `PemisahanWewenang` dipersempit, `kalibrasi:pindahkan-pengesahan`. Kontrak HP: `docs/perintah-frontend-revisi-1510.md`. Gate MySQL penuh belum |
| G30 | **Studio Data Acuan** ("Excel kedua" di panel desktop, CR-48) — §48 | **P0 SELESAI** (8 Okt 2026, branch `feat/studio-data-acuan`). Paket dokumen, katalog 32 paket, alat bantu, dan prompt dipasang di `docs/studio-data-acuan/`. Validator LULUS terhadap blob git: 15.738 sel, nol drift. Manifest workbook Micrometer ada. K-48-01..07 = default. Belum ada kode. P1–P10 dan prompt per alat menunggu perintah. Toleransi uji pembanding (K-48-07) belum diisi Lab |
| G35 | **Huruf Sieve kembali sepadan master + gerbang rasio huruf semua profil** (SISA-PEKERJAAN P0-1) — §58 | **DIKERJAKAN** (13 Nov 2026, branch `fix/huruf-sieve-20261113`, belum commit). `FONT_MEDIAN_PT['sieve'] = 8.52`: huruf 7,1 -> 8,2 pt (0,96 x master), tetap satu halaman, nol angka hitung berubah. Gerbang baru di `SertifikatSemuaAlatSatuHalamanTest`: rasio huruf per profil (48) dikunci baseline dua arah `tests/Fixtures/sertifikat-huruf/baseline-huruf-master.json`, 0,90-1,10 x master, Thermohygro satu-satunya pengecualian. Tiap sesi dan `master_pt` terkunci (fixture + hash). Mutasi 28/28 terbunuh. Gate SQLite+MySQL penuh belum (CI) |
| G32 | **Sertifikat persis master — B3a / R9: desimal & faktor cakupan `k`** (K-50-15) | **DIKERJAKAN** (12 Nov 2026, branch `fix/sertifikat-desimal-k-persis-master-b3a`, belum commit). Hanya TAMPILAN CETAK, snapshot BARU saja: Timbangan memakai kode format sel `SERTIFIKAT` master per varian (`timbangan.format`, `TimbanganProfile::formatCetakMaster`; aturan `d+1` T14 dan LOP substitusi `13,66` dibatalkan, LOP kg `0.08`, substitusi `± 14`, gram kapasitas `25.000`); `k` Jangka Sorong & Height Gauge `0` (sel `General` di kolom sempit tampil `2`), Timer `0.000` + `k_tunggal = baris_pertama`; Viscometer Standard Value `79.90`. Penjaga: LOP/U95 tidak pernah tercetak `0`; gram `d-1` tidak memotong nilai uji. Angka hitung identik sebelum/sesudah (7 sesi, `uncertainty_calculations` baris-per-baris). Turbidimeter dan varian (R10) tidak disentuh. Pertanyaan lab: `docs/pertanyaan-lab-format-sertifikat.md` #8 (k `2` vs `2,09`/`1,98`), `docs/pertanyaan-lab-timbangan.md` T14 (format per neraca). **PERHATIAN:** `php artisan sertifikat:bangun-ulang --termasuk-terbit` membangun ulang snapshot sertifikat TERBIT dari kode yang berjalan, jadi teks cetak (desimal timbangan, `k` jangka/height/timer, `79.90`) ikut berubah di dokumen yang sudah di tangan pelanggan. JANGAN dijalankan tanpa meninjau keluaran dry-run (bawaannya dry-run) dan tanpa `--oleh`/`--alasan` yang sengaja. Gate MySQL penuh belum dijalankan. |
| G36 | **Beranda "Jejak" pelanggan: hitungan `ringkasan` pasti (`alat_berlaku`, `alat_belum_pernah`, `paket_siap_diambil`, `sertifikat_baru_7_hari`), `sedang_dikerjakan.garis_waktu` per alat, dan tahap terkunci (`TahapPaketTerkunciTest`)** — §59 | **DIKERJAKAN** (14 Nov 2026, branch `feat/api-beranda-ringkasan-20261114`, belum commit). Additive murni: nol migrasi/rute/kolom, field lama tidak berubah. `alat_berlaku` = `status_alat` `terkalibrasi` + `mendekati_jadwal` (keputusan pemilik 14 Nov 2026; teks `kebutuhan-api-pelanggan.md` di repo mobile perlu ikut diubah, lihat §59). Isi bukti & mutasi di §59. Kontrak: `docs/kontrak-api-pelanggan.md` §15, HP: `docs/perintah-frontend-pelacakan-pelanggan.md` §6. Gate MySQL/SQLite penuh belum (CI) |
| G33 | **Kata cari `q` tidak peduli pemisah** — aplikasi Pelanggan (`/sertifikat`, `/alat`, `/paket`) dan arsip Lab (nomor seri, `.`/`_`) — §56 | **DIKERJAKAN** (13 Nov 2026, branch `feat/api-cari-longgar-20261113`, belum commit). `PolaCari` baru + nol migrasi/kolom/indeks/rute/field respons. Kata yang hanya tanda baca kini dijawab daftar kosong (dulu `%` menampilkan semuanya). Mutasi 30/30 terbunuh. Gate SQLite+MySQL penuh belum (CI). Kontrak untuk aplikasi Pelanggan: `docs/kontrak-api-pelanggan.md` §13 |
| G34 | **Pelacakan alat untuk pelanggan** — order tak boleh memuat alat pelanggan lain, item tercampur disembunyikan di `/paket` `/paket/{id}` `/beranda`, `equipment_id` + `sedang_dikerjakan`, notifikasi tahap (`pelanggan.tahap_alat`, saklar baru) — §57 | **DIKERJAKAN** (13 Nov 2026, branch `feat/api-pelacakan-pelanggan-20261113`, belum commit). Satu migrasi additive (kolom saklar `tahap_alat`). Merah dulu terhadap kode lama (66 tes: 35 lulus, 23 gagal, 8 error) lalu hijau 66/66; MySQL lokal 121/121; mutasi 35/35 terbunuh. **Putaran 2 (13 Nov): `calibration_sessions.order_item_id` tidak ditulis jalur mana pun -> sesi BARU kini otomatis tertaut ke item order aktif alatnya (bagian F; sesi lama tidak di-backfill, ada kueri sensus)**, tes antrean-sesudah-commit, kabar fisik tahan galat, default migrasi; 19 mutan baru terbunuh. **Putaran 3 (13 Nov, keputusan pemilik): penautan tidak pernah menggagalkan pembuatan sesi; ditautkan HANYA bila tepat satu kandidat (ambigu = tidak, semua kandidat dicatat); kabar tahap TURUNAN bawaan MATI (`KABAR_TAHAP_TURUNAN`, tahap fisik dan sertifikat terbit tetap); tidak ada pindah/lepas tautan dan tautan susulan = keterbatasan dikenal; 25 mutan terbunuh.** `diserahkan_kepada` tetap tampil, perlu konfirmasi lab. Kontrak HP: `docs/perintah-frontend-pelacakan-pelanggan.md`. Gate MySQL/SQLite penuh belum |
| G37 | **Sertifikat satu halaman: gerbang PRA-APPROVE + skenario terburuk semua profil** (audit 16 Nov D3, paket PK-6) | **DIKERJAKAN** (17 Nov 2026, branch `feat/sertifikat-satu-halaman-pra-approve`, belum merge). Dulu sesi yang sertifikatnya tak muat satu halaman disetujui lebih dulu (nomor yang diketik terpakai), baru job penerbitan gagal-final. Sekarang `approve()` API dan tombol Setujui panel memanggil `PraPeriksaSatuHalaman`: sertifikat sementara (tidak disimpan) dirakit `CertificateSnapshotBuilder` yang sama, vonisnya `SertifikatSatuHalaman::terbuktiTidakMuat()` = "`isi()` pasti melempar?" (satu render mode terpadat bila muat; seluruh tangga hanya bila tidak) — tidak ada hitungan tinggi baru. Ditolak → `422 sertifikat_lebih_satu_halaman`, status sesi & nomor tidak berubah, tidak ada job. Gagal terbuka (galat render, gerbang lain memegang kunci). **GERBANG BAWAAN MATI (opt-in, keputusan orkestrator 17 Nov 2026)**: ongkosnya satu render dompdf di request approve (lokal median 2 s, tak-muat sampai 17 s) dan belum terukur di produksi (0,1 CPU, 512 MB, klien mobile menunggu approve 60 s). Mati = `approve()` persis seperti sebelum PK-6 (tanpa render tambahan; dijaga tes). Menyalakan = pemilik menyetel env Render `SERTIFIKAT_PRA_APPROVE_SATU_HALAMAN=true`; kunci sengaja belum didaftarkan di `render.yaml`/`.env.example`; SARAN: ukur satu approve di produksi lebih dulu. Tata letak, huruf, dan jalur terbit tidak berubah. **Skenario terburuk** (`SertifikatSkenarioTerburukTest`, baris terbesar skema + nama 2 baris + alamat 3 baris + lokasi onsite beralamat) — **TEMUAN, keputusan pemilik**: 7 profil meluap — Anak Timbangan (muat 33 keping, server menerima 40), Bath/Furnace/Inkubator/Refrigerator (muat 5 set point, template master 6), Jangka Sorong (muat 20 baris; sesi contoh 25 baris pun meluap dengan header panjang), Spektrofotometer (sesi contoh 24 baris meluap dengan header panjang); Oven dan Timbangan muat dengan jarak 0 baris. Tidak diakali dengan mengecilkan huruf. Pilihan: terima (gerbang menolak dengan pesan jelas — SESUDAH gerbang dinyalakan; selama mati sesi itu disetujui lalu `gagal` di job), batasi jumlah titik per profil di server, atau tingkat pemadatan baru (mengubah tata letak). Kontrak: `docs/kontrak-api.md` §5 approve. Gate MySQL penuh belum (CI) |
| G38 | **Paket CRUD: kategori alat, arsip draf, edit/batal penugasan** — §61 | **DIKERJAKAN** (18 Nov 2026, branch `feat/crud-kategori-penugasan-arsip-draf`, belum push). Kontrak `docs/perintah-frontend-crud-lengkap.md`; dua migrasi additive (`equipment_categories.nonaktif_pada`, `calibration_sessions.deleted_at`); lima kunci `/me/permissions` baru; test terarah SQLite hijau, **gerbang MySQL & suite penuh belum**. Aplikasi belum memakainya. K11 dijawab bawaan (arsipkan, bukan hapus) |
| G39 | **Penahanan penerbitan sertifikat per jenis alat** (keputusan pemilik 18 Nov 2026, menunggu Technical Manager) | **DIKERJAKAN** (18 Nov 2026, branch `feat/tahan-penerbitan-profil`, belum push). Tujuh jenis alat tidak bisa disetujui: Timbangan varian kg (TM-1), Proving Ring (TM-4), Bath (TM-8), Picnometer (TM-7) lewat daftar `config/sertifikat.php` `profil_ditahan`, dan Tekanan x3 (TM-3) lewat hook log metode yang SUDAH ada (bersyarat, SPMK tidak). Satu hook `CalibrationProfile::penahanTerbit()`, tiga pintu: `approve()` API, tombol Setujui panel (`422 profil_ditahan`, status & nomor tidak berubah, jejak audit `penerbitan_ditahan`), dan job `GenerateCertificate` (sertifikat `gagal`, sesi tetap `disetujui`, yang sudah `terbit` tidak disentuh). Pengisian, pratinjau, dan hitung tidak ditahan; angka tidak berubah. Field aditif `penerbitan_ditahan` di respons sesi dan `GET /categories/{kode}`. Nol migrasi. Melepas = hapus satu entri config lewat PR kecil (bukan env). Kontrak HP: `docs/perintah-frontend-tahan-profil.md`; cara kerja & pelepasan: `docs/tahan-penerbitan-profil.md`. Gate MySQL penuh belum |
