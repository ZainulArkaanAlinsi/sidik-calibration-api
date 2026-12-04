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
