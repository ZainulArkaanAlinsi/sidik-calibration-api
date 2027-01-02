# Perintah frontend: pindai lembar tulisan tangan lewat Gemini (server)

Keputusan pemilik 4 Des 2026. ML Kit di HP gagal membaca tulisan tangan, jadi aplikasi Lab
mengirim foto lembar kerja ke server, dan server yang meneruskannya ke Gemini API. **Kunci
Gemini hanya di server; aplikasi tidak pernah memegangnya.** Hasilnya USULAN: teknisi tetap
mengonfirmasi setiap nilai sebelum disimpan.

## Endpoint

`POST /api/v1/pindai-lembar`

- Auth: `Authorization: Bearer <token Sanctum aplikasi Lab>`.
- Peran: `admin`, `teknisi` (dan `super_admin` lewat aturan yang sama dengan rute tulis lain).
  `viewer` dan `pelanggan` = 403. Izin ditegakkan di server; menyembunyikan tombol bukan kontrol akses.
- Batas laju: 10 permintaan/menit per akun. Lewat dari itu = 429 `{"kode":"terlalu_sering"}`.
- Body `multipart/form-data`:

| Field | Wajib | Aturan |
|---|---|---|
| `foto` | ya | JPEG, PNG, atau WebP; maks 8 MB. Jenis dibaca dari ISI berkas, bukan nama/header. |
| `petunjuk_alat` | tidak | string ≤ 120 karakter, nama alat yang sudah dikenali di HP. Hanya konteks; `nama_alat` di jawaban tetap dari kertas. |

## Jawaban 200

```json
{"data":{
  "nama_alat": "string|null",
  "judul": "string|null",
  "identitas": [{"label": "string", "nilai": "string|null", "ragu": false}],
  "tabel": [{"judul": "string|null", "kolom": ["string"],
             "baris": [[{"teks": "string|null", "kosong": false, "dicoret": false, "ragu": false}]]}],
  "model": "string",
  "durasi_ms": 0,
  "token_masuk": 0,
  "token_keluar": 0
}}
```

`token_masuk` / `token_keluar` (int atau `null` bila Gemini tidak melaporkannya) untuk mengukur biaya
per foto. `token_keluar` = token jawaban + token berpikir (keduanya ditagih sebagai keluaran).
Foto yang SAMA persis (isi berkas + model + `petunjuk_alat`) dalam 30 menit dijawab dari cache server:
Gemini tidak dipanggil, kuota tidak terpotong, dan `token_masuk`/`token_keluar` = 0. Yang di-cache
hanya JSON hasil, bukan foto.
Tambahan field di luar kontrak awal; klien boleh mengabaikannya.

### Baca ganda (bawaan HIDUP, `GEMINI_BACA_GANDA`)

Keputusan pemilik 4 Des 2026, setelah satu run foto UV-Vis asli membaca `0.0` sebagai `6.0` tanpa ragu
(67/68 sel benar; run lain 68/68). Satu foto = dua panggilan Gemini PARALEL dengan prompt dan skema
yang sama, digabung per posisi (tabel ke-i, baris ke-j, kolom ke-k; identitas per label dan urutan):

- teks sama → teks itu (`ragu` hanya bila salah satu run sudah ragu);
- teks beda → `teks` dari run 1, `ragu: true`;
- satu run kosong, yang lain berisi → `teks: null`, `ragu: true`;
- struktur beda → kerangka run 1, sel tanpa pasangan posisi `ragu: true` (tidak ada yang dikarang);
- `nama_alat`/`judul` beda → run 1;
- satu panggilan gagal → hasil yang sukses, SEMUA sel/nilai berisi `ragu: true` (tidak terverifikasi);
  dua-duanya gagal → 502.

**Kontrak respons tidak berubah.** Biaya sekitar 2x per foto; kuota harian dan slot paralel tetap
dihitung per foto; `token_masuk`/`token_keluar` = jumlah dua panggilan; cache menyimpan hasil gabungan.
Waktu tunggu tidak bertambah (paralel).

### Aturan sel (ditegakkan server, bukan hanya prompt)

| Keadaan di kertas | `teks` | `kosong` | `dicoret` | `ragu` |
|---|---|---|---|---|
| Sel kosong | `null` | `true` | `false` | biasanya `false` |
| Angka dicoret lalu diganti | pengganti | `false` | `true` | sesuai keterbacaan |
| Coretan tanpa pengganti | `null` | `false` | `true` | sesuai keterbacaan |
| Tulisan tak jelas / tak terbaca | teks terbaca atau `null` | `false` | – | `true` |

Jaminan tambahan dari server:

- `kosong: true` selalu `teks: null`.
- Sel yang bukan kosong dan bukan coretan tetapi `teks: null` selalu `ragu: true`.
- Teks tidak diubah: koma/titik desimal, huruf, nol di depan/belakang apa adanya. Hanya spasi di
  ujung yang dibuang; string kosong menjadi `null`. Huruf tidak pernah diganti jadi digit.
- Jumlah sel per baris TIDAK dipaksa sama dengan jumlah `kolom` (server tidak mengarang sel).
  Klien wajib menangani baris yang lebih pendek/panjang: sel yang tidak ada = belum terbaca,
  tampilkan untuk diisi manual, jangan dianggap kosong.
- Baris `identitas` tanpa label dibuang.

Klien: sel `ragu` atau `dicoret` wajib ditonjolkan untuk dicek; tidak ada sel hasil awan yang
otomatis dianggap benar.

## Galat

| Status | Body | Tindakan klien |
|---|---|---|
| 422 | validasi Laravel (`errors.foto`, `errors.petunjuk_alat`) | perbaiki foto/isian |
| 503 | `{"kode":"pembaca_awan_tidak_aktif","message":…}` | `GEMINI_API_KEY` kosong, kuota harian belum dinyalakan (bawaan), kuota habis, ATAU semua slot panggilan bersamaan server sedang terpakai (`GEMINI_MAKS_PARALEL`, server tidak menunggu): fallback ke ML Kit. Di produksi ini jawaban normal sampai pemilik menyalakan fitur |
| 502 | `{"kode":"pembaca_awan_gagal","message":…}` | waktu habis / galat Gemini / jawaban tak sesuai skema: fallback ke ML Kit atau isi manual |
| 429 | `{"kode":"terlalu_sering",…}` | tunggu atau fallback ke ML Kit |
| 401/403 | standar | – |

Saran: perlakukan SEMUA 5xx sebagai "pakai ML Kit", dan pasang batas waktu klien **75 detik**.
Server: batas waktu per panggilan Gemini 30 s (`GEMINI_TIMEOUT`, dijepit maks 30 s untuk jalur ini),
coba ulang SATU kali hanya untuk 429/5xx dari Google (jeda 1 s), TIDAK untuk waktu habis. Terburuk
sekitar 65 s sebelum server menjawab 502.

## Jejak untuk pemilik

- Log Render (channel `pindai`, stderr, level info, tidak ikut `LOG_LEVEL=warning`): satu baris
  `pindai-lembar-gemini` per foto dengan `status` (`gemini_ok`, `satu_run_gagal`, `cache`, `kuota_habis`,
  `slot_penuh`, `nonaktif`, `gagal`), `model`, `sebab`, `durasi_ms`, `token_masuk`, `token_keluar`,
  `jumlah_sel`, `jumlah_sel_ragu`, `user_id`. Tanpa isi, gambar, atau email.
- `GET /api/v1/pindai-lembar/jejak` (super_admin saja): 30 percobaan terakhir di organisasinya,
  `{"data":[{"waktu","status","sebab","model","durasi_ms","token_masuk","token_keluar"}]}`.
- Baca ganda: run yang kena 429 dicoba ulang sekali setelah 1,5 s sebelum dianggap gagal.
- Validasi gagal (422) juga dicatat: `status: validasi_gagal`, `sebab` = aturan yang gagal
  (`foto.mimetypes`, `foto.max`, `foto.required`, ...), `ukuran_byte`, `user_id`. Tanpa nilai.
- Middleware global `CatatPindaiLembar` (hanya path `api/v1/pindai-lembar`): baris `pindai-lembar-http`
  untuk SETIAP permintaan, termasuk yang ditolak sebelum controller (401/403/413/429), berisi
  `metode`, `status_http`, `durasi_ms`, `content_length`, `terautentikasi` (bool).
- `GET /api/health` (publik, tanpa PII): blok `pindai` =
  `{"hari_ini":{"total","per_status":{"gemini_ok":n,...},"http":{"200":n,"401":n,...}},"terakhir_pada":iso8601|null}`.
  `per_status` dari `worksheet_extraction_logs` jalur ini; `http` dari counter cache harian middleware.
  Tidak ada baris `pindai-lembar-http` sama sekali saat foto dikirim = permintaan tidak sampai ke server ini.

## Privasi dan jejak

- Foto tidak disimpan ke disk permanen atau DB; berkas sementara unggahan dihapus setelah dibaca.
- Log server dan `worksheet_extraction_logs` hanya memuat model, status, sebab singkat, durasi,
  ukuran berkas, dan jumlah token. Tidak ada gambar, isi hasil baca, atau kunci.
- Foto dikirim ke Google (Gemini API). Syarat kerahasiaan pelanggan (ISO/IEC 17025 §4.2) tetap
  keputusan pemilik.

## Konfigurasi server (hemat biaya)

| Env | Bawaan | Arti |
|---|---|---|
| `GEMINI_API_KEY` | – | kosong = fitur mati (503) |
| `GEMINI_PINDAI_MODEL` | `gemini-3.5-flash-lite` | model KHUSUS jalur ini (uji nyata UV-Vis 68/68 di dua run, ~40% lebih murah dari 3.6-flash). `GEMINI_MODEL` hanya untuk jalur vision lain |
| `GEMINI_KUOTA_HARIAN` | **0 = mati** | panggilan/hari untuk SELURUH server (cache per tanggal, zona waktu aplikasi). Tidak disetel/kosong/0 = fitur mati (503). Pemilik menyetel angka > 0 setelah billing berbayar aktif. Cache gagal menghitung = dianggap habis (503) |
| `GEMINI_PINDAI_THINKING` | `minimal` | `thinkingLevel`. `gemini-3.8-flash`/Gemini 4 menolak `minimal`: setel `low` atau kosongkan |
| `GEMINI_PINDAI_MAKS_TOKEN` | 8192 | batas token keluaran termasuk berpikir; kepotong = 502 |
| `GEMINI_BACA_GANDA` | hidup | dua panggilan paralel per foto, digabung; hanya `false`/`0`/`off`/`no` yang mematikan |
| `GEMINI_MAKS_PARALEL` | 1 (produksi hanya 2 thread FrankenPHP; satu selalu untuk request biasa) | panggilan Gemini bersamaan untuk seluruh server (slot `Cache::lock`); penuh = 503 langsung |
| `GEMINI_TIMEOUT` | 30 (jalur ini) | detik per panggilan, dijepit 5..30 untuk jalur ini; jalur Gemini lain tetap bawaan 60 |

Server meminta Gemini menjawab dalam bentuk RINGKAS (kunci satu huruf, sel = kode string pendek:
`""` kosong, `~` ragu, `x>` dicoret+pengganti) lalu menyusun kontrak di atas di PHP. Bentuk ringkas
itu internal; kontrak ke aplikasi tidak berubah.

Panggilan memakai `generateContent` + `generationConfig.responseMimeType: application/json` +
`responseJsonSchema` + `thinkingConfig.thinkingLevel` (docs: https://aistudio.google.com/api-reference/generate-content/generate-content.md,
https://aistudio.google.com/docs/structured-output.md?generate-content=true, https://aistudio.google.com/docs/thinking.md?generate-content=true).

Kenapa `generateContent`, bukan Interactions API (GA di `v1`): Interactions **menyimpan interaksi
secara bawaan** (`store: true`, 55 hari di tier berbayar), padahal syarat jalur ini foto tidak disimpan;
`generateContent` tanpa status, masih didukung, dan sudah terbukti jalan di repo ini
(`WorksheetVisionExtractor`). Migrasi ke Interactions (dengan `store: false` wajib) bisa jadi tugas terpisah.

Akurasi baca tulisan tangan: **belum terukur** (butuh set foto nyata berlabel manusia).

## Lapisan semantik (kunci TAMBAHAN `semantik`) — pemetaan menurut kunci skema

Kelemahan lama: HP mencocokkan tabel awan ke lembar dengan BENTUK tabel yang persis sama, sehingga kertas yang
kolom/garis/urutannya berubah tidak terisi. Sekarang server memetakan kolom foto ke KUNCI SKEMA profil menurut
makna judulnya, dan HP cukup memakai kunci itu. Semua kunci lama (`nama_alat`, `judul`, `identitas`, `tabel`, ...) tetap
sama; `semantik` hanya ditambahkan.

**Permintaan (opsional, additif):** `kode_profil` (mis. `ph_meter`; kode profil lembar yang aktif). Tanpa itu server mencoba
mengenali profil dari `petunjuk_alat` dengan aturan pencocokan yang sama dengan penghitung; tidak dikenal = tanpa `semantik`.

**`equipment_id` (opsional, additif, 17 Des 2026).** Kirim id alat yang sedang dikalibrasi (field multipart/body `equipment_id`, bilangan bulat) BERSAMA `kode_profil`.
Wajib dikirim untuk **Timbangan**: tangga titik lembarnya dihitung dari rentang ukur alat; tanpa alat, baris Accuracy tidak punya angka titik (hanya "Titik 1..10",
`titik_ukur: null`, `baris_ke`) dan nominal tercetak dibaca apa adanya. Hanya alat milik organisasi pemanggil yang dipakai; id organisasi lain, id tak ada, atau tanpa id
dijawab SAMA (200, tanpa 403/404, tanpa petunjuk keberadaan alat). Bukan bilangan bulat = 422. Hasil cache memuat bentuk lembar alat, jadi dua alat dengan rentang berbeda tidak berbagi bacaan.

**Kolom `nominal` (tabel yang titiknya hanya saran, mis. Timbangan Accuracy).** `tabel[].sel[]` dengan `kolom: "nominal"` = nominal yang TERCETAK/TERTULIS di baris itu ("Beban (g)"),
`pengulangan: 0`, teks apa adanya (boleh `20+20+10`); aplikasi memakainya untuk mengisi kotak nominal baris, bukan menebak dari tangga. Sel kosong tetap kosong.

**Satu tabel cetak, beberapa tabel profil (Jangka Sorong: kolom Rahang Luar / Rahang Dalam / Kedalaman).** Sel dipilah menurut judul kolom ke `semantik.tabel[]` `outside` / `inside` / `depth`
(sebutan tabel di `database/data/pindai-sinonim.json` bagian `tabel`). Nominal yang tak ada di daftar titik profil tetap dibawa sebagai `titik_ukur` tercetak dengan `catatan: titik_tak_dikenal`
(bukan dipaksa ke titik lain).

**Jawaban `data.semantik`** (`null` bila lapisan ini gagal; kunci tidak ada bila profil tidak dikenal / dimatikan):

```
versi, profil, baca_ulang: selesai | gagal | tidak_aktif
bidang:  { <kunci field skema>: bukti }                       // mis. suhu_awal
tabel:   [ { key: <tahap skema>, judul, kolom_terpetakan: [{header, key|null}],
             sel: [ { kolom, titik_ukur|null, titik_teks, pengulangan, ...bukti, peringatan[] } ],
             peringatan: [urutan_titik_tidak_monoton | satuan_beda:<kolom>] } ]
tak_terpetakan: [{jenis: field|kolom|tabel, teks}]            // judul/field yang tidak dikenal; TIDAK ada nilai
peringatan: []
bukti = { raw_text|null, nilai|null, status, confidence|null, bbox{x0,y0,x1,y1}|null, ragu, alasan[], baca_ulang? }
status ∈ terbaca | kosong | dicoret_diganti | tak_terbaca        // bbox ternormalisasi 0..1
```

Aturan yang dijamin server: `nilai` hanya lahir dari `raw_text` berupa angka murni (digit, tanda, SATU pemisah desimal);
tanpa `raw_text`/`bbox` = `tak_terbaca` tanpa nilai; `kosong` tidak pernah punya nilai; teks tidak pernah dibulatkan/diubah.
`ragu` = keyakinan rendah, nilai hasil coretan, baca ulang dari potongan foto berbeda (`baca_ulang_beda`, bacaan pertama tetap
dipakai, bacaan kedua di `baca_ulang`), atau pemeriksaan kewajaran (`desimal_melebihi_resolusi`, `pencilan_pengulangan`,
`titik_tak_dikenal`, `duplikat`, `kolom_diragukan`). Server hanya menandai, tidak membetulkan.

Env (bawaan hidup; tiap satu menambah SATU panggilan Gemini per foto): `GEMINI_PINDAI_SEMANTIK`, `GEMINI_PINDAI_BACA_ULANG`
(`false`/`0`/`off`/`no` mematikan), `GEMINI_PINDAI_AMBANG_YAKIN` (0,6), `GEMINI_PINDAI_SINONIM_PATH` (berkas sinonim lain; bawaan
`database/data/pindai-sinonim.json`).

Evaluasi: `php artisan pindai:evaluasi --n=15` (simulasi, tanpa kunci) atau `--live` (Gemini sungguhan, hanya bila
`GEMINI_API_KEY` ada di env; maks 30 lembar). Lembar sintetis ≠ tulisan tangan teknisi: angka dunia nyata belum terukur. `--live` berhenti sebelum panggilan pertama bila lapisan semantik mati. Exit gagal di kedua mode bila ada jawaban diam-diam salah (salah tanpa ragu atau halusinasi tanpa ragu). `--live` juga gagal bila ada lembar gagal atau tanpa bacaan semantik (hasil tidak lengkap). Bacaan dianggap terbaca bila model menjawab minimal satu sel tabel berisi di label; jawaban bidang saja (mis. `suhu_awal`) tidak cukup. Lembar tanpa sel tabel berisi: satu bidang berisi yang terjawab sudah cukup; lembar tanpa isi sama sekali dianggap terbaca. Keluaran tabel atau bidang yang tidak punya pasangan di label (tabel lain, bidang selain `suhu_awal`, atau sel yang tidak tercetak di lembar sintetis) dihitung `halusinasi` bila berisi nilai. Nilai yang tidak terpetakan ke skema dicatat di `sel_tak_terpetakan` (teks persis) dan tidak ikut dinilai. Angka hanya dari lembar yang terbaca; lembar yang tidak terbaca tidak masuk angka, dan `--live` tetap gagal.

### Biaya lapisan semantik (netral terhadap baca ganda)

- Bila lapisan semantik hidup, panggilan semantik MENGGANTIKAN run kedua baca ganda: 2 panggilan foto penuh per foto (sama seperti
  baca ganda). Nilai yang tidak disepakati dua bacaan penuh ditandai `ragu` (`beda_bacaan_penuh`); kunci lama yang tampak angka tetapi
  tidak ada di bacaan semantik juga `ragu`. Semantik gagal = semua `ragu` (tanpa panggilan tambahan). Semantik mati = baca ganda lama.
- Baca ulang hanya untuk nilai yang `ragu` (keyakinan rendah, kewajaran, dicoret/diganti, tidak sepakat): SATU panggilan batch, model
  `GEMINI_PINDAI_MODEL`, berpikir minimal, token kecil. Tidak ada yang perlu = tidak ada panggilan.
- `GEMINI_KUOTA_HARIAN` dihitung per PANGGILAN HTTP (utama, semantik, baca ulang), bukan per foto. Jatah kurang untuk semantik = jalur lama;
  kuota habis untuk baca ulang = nilai yang perlu tetap `ragu`; habis total = 503 seperti dulu. Hitungan harian per jenis ada di log
  `pindai-lembar-gemini` (`panggilan_*_hari`, `kuota_harian`); percobaan ulang 429/5xx dalam satu panggilan tidak dihitung terpisah.
- Foto yang sama (isi + model + petunjuk + profil + mode) dalam 30 menit dijawab dari cache tanpa panggilan dan tanpa jatah.

## Auto-deteksi jenis alat (kamera bebas, tanpa `kode_profil`)

Sejak fitur ini, HP boleh foto lembar APA PUN tanpa memilih alat dulu: kirim `foto` TANPA
`kode_profil` dan TANPA `petunjuk_alat`. Server menjalankan pass utama (transkripsi), membaca
`nama_alat` dan `judul` (kode form) dari kertas, lalu memetakannya ke profil sendiri:
kode form (`FM-CAL-xxxx`, revisi diabaikan) → peta formulir → kode profil; bila gagal, fallback
nama/alias alat. Ketemu → pass semantik mengisi field seperti biasa.

Respons menambah dua kunci (additive, null-aman untuk klien lama):
- `kode_profil_terdeteksi`: string kode profil, atau `null` bila alat tak dikenali.
- `sumber_deteksi`: `kode_form` | `nama` | `petunjuk` | `null`.

Bila `kode_profil_terdeteksi` = `null`: respons hanya transkripsi mentah (`identitas`, `tabel`,
`centang`), tanpa `semantik`. HP boleh tampilkan review generik, jangan paksa isi field.

**Batas waktu klien (PENTING).** Jalur auto-deteksi berjalan SERIAL (utama lalu semantik), jadi
lebih lambat dari jalur profil-diketahui yang paralel — worst case ±146 s. Untuk request auto-deteksi
(tanpa `kode_profil`), SETEL timeout klien ≥ 150 s, bukan 75/130 s. Jalur dengan `kode_profil` dari HP
tetap paralel dan cepat seperti sebelumnya.
