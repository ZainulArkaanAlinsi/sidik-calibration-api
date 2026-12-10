# Studio — uji alur penuh per profil alat

Keputusan pemilik 10 Des 2026. Satu tombol di Studio yang membuktikan, untuk SETIAP profil alat,
bahwa lembar kerja → hitung → ajukan → setujui → nomor sertifikat manual (§50) → PDF sertifikat
berjalan, dan menunjukkan persis di langkah mana ia putus.

Data uji berada di lab PEMANGGIL, di bawah satu PT bernama **DATA UJI** (alamatnya berisi
keterangan "data sintetis"), satu alat "UJI <kode profil>" per profil, nomor sertifikat
`UJI/<kode profil>/001`. Nomor ini diketik manual, jadi urutan nomor asli lab tidak tersentuh.

## Rute (gerbang `studio`, token super admin)

`POST /api/studio/uji/alur` — jatah ketat (6/menit/akun), karena tiap panggilan merender PDF.

Body (semua opsional): `potongan` 1–5 (bawaan 1 profil per panggilan), `profil` (satu kode),
`ulangi_gagal` (coba lagi profil yang sebelumnya gagal).

Respons `data`: `selesai`, `diproses`, `sisa`, `butuh_akun_kedua`, `laporan[]`, `ringkasan`.
Panggil lagi sampai `selesai: true`. Idempoten: panggilan ulang melanjutkan, tidak menggandakan.

`GET /api/studio/uji/alur` — laporan terakhir per profil + `ringkasan {total, ok, gagal, belum}`.

Baris laporan: `{profil, nama, langkah, hasil, pesan, sesi_id, sertifikat_id}`.
`langkah` ∈ `isi | hitung | ajukan | setujui | nomor | pdf | ok` = langkah tempat berhenti
(`ok` = semuanya lolos). `hasil` ∈ `ok | gagal | menunggu_akun_kedua | belum`.

## Aturan

- Hanya organisasi pemanggil. Tidak ada PT, alat, sesi, atau sertifikat lain yang disentuh.
- Pengisi lembar = pemanggil. Penyetuju = admin/super admin AKTIF lain di lab itu. Bila tidak ada,
  langkah `setujui` dilaporkan `menunggu_akun_kedua` — tidak dipalsukan.
- Selama uji berjalan push, surel, dan panggilan HTTP luar ditahan. Lonceng dalam aplikasi untuk
  admin lab tetap terisi (itu catatan nyata dari sesi uji).
- Tiap tulisan tercatat di `audit_logs` dengan pelaku = pemanggil (`entity_type = uji_alur`).
- Angka dibaca dari `database/uji-alur/<profil>.json` (sesi contoh master). Standar dan thermohygro
  dicari di lab menurut NAMA; yang tidak ketemu dilaporkan di langkah `isi`.
- Tahap `alur` di `POST /api/simulasi/siapkan` memakai logika yang sama di organisasi SIMULASI;
  `php artisan simulasi:alur [--org=] [--profil=]` menjalankannya lokal.
