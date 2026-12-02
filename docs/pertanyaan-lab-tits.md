# Pertanyaan ke Lab — TITS (Temperature Indikator Tanpa Sensor)

Status: menunggu jawaban · Dibuat 21 Agustus 2026 · Sumber:
`Master Olah Data_Suhu_TITS fungsi Measure utk UUT.xlsm` (sesi 01-CAL-625,
PT Sistem Dirgantara Inovasi Teknologi, Graphtech GL840, 8 Mei 2025) dan
`Master Olah Data_Suhu_TITS fungsi Source utk UUT.xlsm` (sesi 0159-CAL-626,
PT Turbin Contoh Nusantara, Siemens Simatic IPC477FE, 10 Juni 2026)

Backend TITS (alat ke-11) sudah jalan penuh. Kedua mode diadu ke workbook
sampai digit terakhir — `Tests\Unit\TitsBudgetTest` &
`Tests\Feature\TitsSesiTest`, hijau di SQLite maupun MySQL. Sembilan hal di
bawah **tidak** bisa diputuskan dari berkas yang ada, dan semuanya sudah diberi
keputusan sementara supaya pekerjaan tidak berhenti.

**Pembaruan 23 Agu 2026** — nomor **9** ditambahkan dari audit ulang. Isinya
membatalkan satu baris di daftar "tidak ditanyakan" versi sebelumnya: sel
nol-berpasangan di tabel kalibrator ternyata **terjangkau** sesi nyata (Type N
@ 1000 °C, batas atas rentang akreditasinya), bukan cuma titik ekstrem 1400/1700.

> **Ada versi gabungan.** Beberapa pertanyaan di dokumen ini muncul juga di alat
> suhu satunya (pembagi akar-ganda, `v_eff`, nomor formulir, desimal `k`).
> Buat dikirim ke lab, pakai **`docs/pertanyaan-lab-suhu.md`** — di situ yang
> kembar sudah digabung jadi satu pertanyaan. Berkas ini tetap jadi rujukan
> teknisnya (nomor sel, rumus, angka pembanding).

---

## 1. Pembagi AC Pick Up: label `rect.` tapi selnya √(√3)

Komponen "Pengaruh AC Pick Up" ditandai distribusi `rect.` di kolom K — dan
distribusi persegi pembaginya √3. Selnya bilang lain:

```
Q22 = SQRT(3)          ← kolom "Divisor", sampai sini benar
U22 = N22/SQRT(Q22)    ← akar DIAMBIL LAGI dari divisor yang sudah berupa akar
```

Jadi pembagi efektifnya `3^0,25 ≈ 1,3161`, bukan `1,7321`. Baris tepat di atas
dan di bawahnya menulis `U = N/Q` yang benar dengan `Q` yang sama-sama
`SQRT(3)`. Kejanggalan ini muncul **identik di kedua workbook**.

**Yang dipakai sekarang:** angka sel (√(√3)) — itu yang mereproduksi `Uc` kedua
sesi. Tiap sesi mencetak catatan audit yang menyebutkan hasil versi
dibetulkannya.

**Dampak kalau dibetulkan ke √3:** `u` komponen ini turun dari 0,1520 ke
0,1155, dan U95 sesi measure contoh turun **0,8534 → 0,8351 °C**. Masih di atas
CMC 0,83, jadi angka yang tercetak di sertifikat ikut berubah — bukan kosmetik.

**Yang ditanyakan:** yang mana yang dimaksud — pembaginya, atau labelnya? Kalau
seharusnya √3, yang diganti satu konstanta
(`TitsCalculator::PEMBAGI_AC_PICKUP`).

## 2. `v_eff` tidak dipotong ke bawah sebelum dicari `k`-nya

Master menghitung `k` lewat aproksimasi polinomial atas `v_eff` pecahan apa
adanya (`AC27 = 1.95996 + 2.37356/v + …`). Sepuluh alat lain di sistem ini
memotong `v_eff` ke bawah dulu, sesuai **GUM G.4.1**, dan pilihan itu dulu
diverifikasi cocok dengan lembar manual pH lab.

Selisihnya nyata waktu `v_eff` kecil — sesi measure contoh `v_eff` 6,5068:

| cara | `k` | U95 | tercetak |
|---|---|---|---|
| apa adanya (master TITS) | 2,4015 | 0,8533 | **0,85** |
| dipotong ke 6 (GUM G.4.1, sepuluh alat lain) | 2,4469 | 0,8694 | **0,87** |

**Yang dipakai sekarang:** cara master TITS, supaya U95-nya sama dengan
sertifikat 01-CAL-625 yang sudah diserahkan ke pelanggan. Tiap sesi mencetak
catatan audit `v_eff_tidak_dipotong` yang menyebutkan angka versi satunya.

**Yang ditanyakan:** apakah dua master TITS ini memang sengaja beda cara dari
lembar pH, atau ini yang perlu diseragamkan? Kalau diseragamkan, yang diganti
satu konstanta (`TitsCalculator::FLOOR_V_EFF`).

## 3. Budget mode Source punya DUA komponen drift, satu di antaranya sel mati

Sheet `PERHITUNGAN U95%` workbook Source memuat:

- baris 20 — `Ketidakpastian Baku Drift Temp. Kalibrator`, lookup normal ke
  tabel drift menurut merk & tipe sensor (Type S → 0,056);
- baris 22 — `Drift`, isinya `='STANDAR KALIBRATOR'!Y8` dengan `ci = 2`.

`Y8` itu **alamat mutlak** ke drift *Constant Type N* (0,38), padahal sesi itu
memakai *Yokogawa Type S*. Sel itu tidak ikut berubah kalau tipe sensornya
diganti — dia bukan lookup. Workbook Measure tidak punya baris ini sama sekali.

**Yang dipakai sekarang:** ikut disertakan, karena itu yang mereproduksi
`Uc = 0,5761` master. Tiap sesi source mencetak catatan audit
`drift_referensi_mati`.

**Dampak kalau dibuang:** `Uc` turun 0,5761 → 0,3733 dan U95 hitung 1,1377 →
±0,75. Untuk sesi contoh **U95 yang dilaporkan tidak berubah** (1,2 — lantai
CMC menang di kedua versi), tapi untuk sesi lain bisa berubah.

**Yang ditanyakan:** apakah baris 22 memang komponen tersendiri (kalau ya, dari
mana angkanya dan kenapa `ci = 2`), atau sisa salin-tempel yang seharusnya
tidak ada?

## 4. Drift kalibrator dibagi 2 di Measure, tidak di Source

Komponen yang sama, dua perlakuan:

```
Measure  N20 = VLOOKUP(K17, Tabel_Drift_Victor, 2, 0) / 2
Source   N20 = VLOOKUP(K17, Tabel_Drift_Yokogawa, 2, 0)
```

**Yang dipakai sekarang:** ikut masing-masing workbook.

**Yang ditanyakan:** apakah pembagian 2 di mode Measure itu konversi dari
"drift ± setengah rentang" (dan karenanya mode Source yang kurang), atau
sebaliknya?

Catatan tambahan: nama range di workbook Measure `Tabel_Drift_Victor` menunjuk
ke kolom **Yokogawa** (`STANDAR KALIBRATOR!Z7:AA14`). Nama "Victor" itu
peninggalan kalibrator lama; isinya benar. Sementara `Tabel_Drift_Yokogawa` di
workbook Source menunjuk ke **workbook luar** (`[4]STANDAR KALIBRATOR!AK7:AL9`)
yang tidak ikut dikirim — nilai tersimpannya kebetulan sama dengan kolom
lokalnya, jadi yang dipakai kolom lokal.

## 5. `u` kalibrator diambil beda cara di dua mode

```
Measure  O19 = MAX('STANDAR KALIBRATOR'!P32:P49)     ← MAX seluruh rentang
Source   O19 = VLOOKUP(R17, U95_source, …)           ← U95 di titik index TERTINGGI sesi
           R17 = 'PERHITUNGAN FC'!P41 = MAX(P23:P40)
```

Mode Measure konservatif (ambil U95 terburuk di seluruh tabel), mode Source
tidak (ambil U95 di ujung atas sesi). Untuk sesi contoh: Measure memakai 0,36
(dari titik 1200 °C, padahal sesinya berhenti di 1000), Source memakai 0,56
(titik 1200 °C, dan sesinya memang sampai situ).

**Yang dipakai sekarang:** ikut masing-masing workbook.

**Yang ditanyakan:** mana yang jadi aturan lab?

## 6. Titik yang jatuh TEPAT di tengah dua titik tabel

Setpoint 1100 °C di sesi Source berjarak sama (100 °C) ke titik tabel 1000 dan
1200. Rumus masternya `INDEX(…, MATCH(MIN(ABS(…)), …, 0))` semestinya
mengembalikan yang **pertama** ketemu, yaitu 1000 (koreksi −0,15). Hasil yang
tersimpan di selnya **1200** (koreksi −0,20), dan itu yang tercetak di
sertifikat 0159-CAL-626.

**Yang dipakai sekarang:** hasilnya, bukan rumusnya — pada seri, titik yang
lebih tinggi menang. Itu satu-satunya kasus yang tampak seri di kedua workbook.

**Koreksi 2 Des 2026 (paritas TITS, `docs/paritas-tits.md` TITS-4).** Penjelasan
seri di atas keliru untuk sampel ini. Titik 7 Source mengindeks tabel dari
**rata-rata pembacaan** (`PERHITUNGAN FC!P35` memakai `J35` = 1103,85), bukan dari
set point 1100. 1103,85 berjarak 103,85 ke 1000 dan 96,15 ke 1200, jadi 1200
menang tanpa seri. Aplikasi mengindeks dari set point dan menyelesaikan seri ke
titik tertinggi, sehingga hasil sampel ini sama karena kebetulan. Bedanya muncul
bila rata-rata pembacaan dan set point jatuh di sisi berbeda dari titik tengah
tabel (angka rekaan: set point 1100, rata-rata 1096 → master 1000, koreksi −0,15;
aplikasi 1200, −0,20). Workbook Measure mengindeks dari set point (`B`).
Tambahan untuk (a): apakah mode Source memang sengaja mengindeks dari
rata-rata pembacaan?

**Yang ditanyakan:** (a) mana yang benar untuk kasus seri, dan (b) apakah untuk
setpoint yang jauh dari titik tabel sebaiknya **diinterpolasi** saja? Sekarang
koreksi titik tabel dipakai utuh tanpa interpolasi, dan sistem cuma memunculkan
peringatan kalau jaraknya lebih dari 50 °C.

## 7. Kolom U95 `Type K` Yokogawa di workbook Source berisi angka negatif

`STANDAR KALIBRATOR!O35:O47` (tabel **U95**, kolom O = Yokogawa Type K) berisi
**13 dari 16 baris bernilai negatif** — dari −0,0025 di titik 25 °C sampai −0,31 di
1200 °C. Itu
persis deret **koreksi** dari tabel di atasnya, tersalin ke kolom yang salah.
U95 tidak bisa negatif.

**Yang dipakai sekarang:** ditolak. Sesi Type K mode Source tidak akan menyusun
komponen "sertifikat kalibrator", mencetak catatan audit `komponen_tanpa_data`,
dan jatuh ke lantai CMC.

**Yang diminta:** kolom U95 Type K Yokogawa untuk fungsi Source yang benar.

## 8. Tiga hal kecil

**(a) Nomor formulir lembar kerja belum ada.** Satu-satunya nomor formulir di
seluruh berkas `SIDIK-FM-CAL-2403_Rev. 0` di footer sheet `SERTIFIKAT` — itu
formulir sertifikat, dipakai bersama semua alat. `kode_dokumen` lembar kerja
dikosongkan (null); mohon nomor formulir lembar kerja TITS-nya.

**(b) `k` dicetak nol desimal di sertifikat.** `SERTIFIKAT!O30` berformat `0`,
jadi `k = 2,40` tercetak `2`. Pembaca sertifikat tidak punya cara membedakannya
dari `k = 2` yang sebenarnya. Ditiru apa adanya; mohon konfirmasi apakah
formatnya yang perlu diperbaiki (satu konstanta:
`TitsProfile::desimalFaktorCakupan()`).

**(c) Rentang RLK sensor resistif beda antara dua dokumen.** Lampiran
akreditasi menulis **−20…800 °C**, `DATABASE!T11` master Excel menulis
**−10…800 °C**. Yang dipakai lampiran (dokumen yang mengikat lab). Mohon
konfirmasi mana yang berlaku.

## 9. Sel `koreksi = 0` DAN `U95 = 0` berpasangan — termasuk di titik yang terpakai

Beberapa baris tabel kalibrator berisi **nol di kolom koreksi dan nol di kolom
U95 sekaligus**. Nol berpasangan begitu tidak mungkin jadi hasil pengukuran:
U95 nol berarti standarnya tanpa ketidakpastian sama sekali. Itu sel kosong yang
diisi nol waktu master dibuat.

Baris yang begitu, di kalibrator **`constant`**:

| tipe sensor | titik | isi sel |
|---|---|---|
| Type N | **1000 °C**, 1200 °C | koreksi 0 **dan** U95 0 |
| Type K | 1200 °C | koreksi 0 **dan** U95 0 |
| Type S | 1400 °C, 1700 °C | koreksi 0 **dan** U95 0 |
| RTD | −100 °C | koreksi 0 **dan** U95 0 |
| Type N | 1400 °C, 1700 °C | koreksi 0, kolom U95 **kosong** |

Isinya sama persis di workbook Measure maupun Source.

**Dokumen ini sebelumnya menyebut hal itu tidak berdampak karena "tidak ada sesi
yang mencapai titik-titik itu". Itu keliru, dan ini koreksinya.**
Type N **1000 °C** adalah **batas atas rentang akreditasi Type N** — bukan titik
ekstrem yang tak terjangkau, justru titik uji paling wajar untuk tipe itu.

Rantai kegagalannya lengkap dan diam:

1. sesi Type N mode **Source** mengambil U95 kalibrator di titik index
   TERTINGGI sesi (pertanyaan #5), yang mendarat tepat di sel nol itu;
2. komponen "sertifikat kalibrator" jadi **0** — dan karena komponennya ADA
   (cuma bernilai nol), catatan audit `komponen_tanpa_data` **tidak** bunyi;
3. jarak ke titik tabel juga nol, jadi peringatan `tits_titik_jauh_dari_tabel`
   **tidak** bunyi;
4. U95 sesi turun sekitar **17 %**, dan turunnya lolos di bawah lantai CMC.

Tidak ada satu pun angka yang terlihat janggal di sertifikat yang terbit.

Ada juga **empat baris "setengah"** — `koreksi = 0` tapi kolom U95-nya KOSONG,
semuanya `constant` Type N di **1400 °C & 1700 °C**. Sekilas terlihat seperti
"koreksinya memang nol, U95-nya belum diisi", tapi rentang akreditasi Type N
berhenti di 1000 °C: 1400 & 1700 itu wilayah Type S/B. Koreksi nol di titik yang
tipe sensornya sendiri tidak dipakai itu sel kosong, bukan pengukuran.

**Yang dipakai sekarang:** baris ber-nol-berpasangan **dan** baris ber-koreksi-nol-
tanpa-U95 dua-duanya **dibuang** dari tabel — sikap yang sama seperti pada U95
negatif (#7) dan `#REF!`. Pencarian titik terdekat lalu jatuh ke titik VALID
berikutnya (mis. Type N 1000 → memakai baris 900), dan itu tercermin di
keterangan komponennya.

Koreksi nol yang PUNYA U95 tetap dipakai apa adanya — aturannya soal sel kosong,
bukan soal angka nol. Contohnya Yokogawa Type N @300 °C (koreksi 0,0, U95 0,31)
yang memang terbaca normal.

**Yang diminta:** koreksi & U95 kalibrator `constant` yang sebenarnya untuk
titik-titik di tabel atas — terutama **Type N @ 1000 °C**. Kalau memang
kalibratornya tidak pernah disertifikasi di titik itu, konfirmasi bahwa jatuh ke
titik valid terdekat itu perlakuan yang benar (alternatifnya: menolak sesi yang
titik tertingginya melewati titik sertifikat terakhir).

Dan untuk keempat baris 1400/1700: konfirmasi bahwa itu memang sel kosong, bukan
"koreksi nol yang terukur tapi U95-nya lupa diisi". Kalau ternyata pengukuran,
yang perlu diubah cuma satu cabang di `TabelKalibratorSuhu::baris()` —
`Tests\Unit\TitsBudgetTest::test_koreksi_nol_tanpa_u95_juga_ditolak` mengunci
keputusan yang sekarang supaya perubahannya tidak bisa lewat diam-diam.

---

## Yang TIDAK ditanyakan karena sudah jelas

- Sel `#REF!` (kolom Type B & Type S Yokogawa dari titik 600 ke atas) dibuang
  jadi kosong, bukan dibaca 0.
- Lab belum punya klaim CMC untuk **Type B** — lampiran akreditasi cuma memuat
  Type K/J/T/N/R/S dan Resistance sensor. Sesi Type B boleh disimpan tapi tidak
  menghasilkan U95.
