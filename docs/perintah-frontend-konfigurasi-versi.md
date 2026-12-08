# Perintah frontend: `konfigurasi_versi`

`GET /me/permissions` kini menjawab tambahan `data.konfigurasi_versi` (string buram, <= 64 karakter). Field lain tidak berubah. `/me` dan login tidak ikut: keduanya tidak mengembalikan `fitur_nonaktif`.

## Arti
Nilainya berubah bila salah satu ini berubah untuk organisasi pengguna: `settings` organisasi (termasuk `fitur_nonaktif`), standar, alat, kategori alat, kemampuan/CMC, pelanggan, paket data acuan versi aktif, parameter metode berstatus `disetujui` (global), serta role/status/updated_at pengguna itu sendiri. Penghapusan (soft delete) juga mengubahnya. Perubahan organisasi lain tidak berpengaruh.

## Kapan klien memakainya
1. Simpan nilai terakhir di memori. Panggil `/me/permissions` saat app dibuka kembali (onResume) dan saat membuka layar kalibrasi.
2. Bila nilainya BEDA dari yang tersimpan: invalidate izin/fitur, daftar standar, kategori + detail kategori (CMC), alat, dan pelanggan, lalu simpan nilai baru.
3. Bila sama: tidak perlu ambil ulang apa pun.
4. Jangan menafsirkan isinya; hanya bandingkan sama/beda. Format bisa berganti tanpa pemberitahuan.

Perubahan yang tidak memengaruhi angka (parameter `menunggu_tm`) tidak mengubah nilai.
