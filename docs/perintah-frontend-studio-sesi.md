# Studio: sesi & sertifikat (11 Des 2026)

Gerbang: token ability `studio` + `super_admin` aktif. Controller dan aturan SAMA dengan Lab
(`CalibrationController`, `CertificateController`); organisasi lain 404; token Studio tetap ditolak di `/api/calibrations*`.

| Aksi | Rute | Catatan |
|---|---|---|
| Daftar sesi | `GET /studio/sesi` | `q`, `status`, `equipment_id`, `customer_id`, `dari`, `sampai`, `per_page` (maks 50) |
| Detail, validasi, bandingkan, riwayat, perhitungan | `GET /studio/sesi/{id}[/validasi\|/bandingkan\|/riwayat-persetujuan\|/perhitungan]` | |
| Koreksi pembacaan / field sesi | `PUT /studio/sesi/{id}` (badan = `PUT /calibrations/{id}`) | `alasan_koreksi` wajib (min 10) bila angka berubah; lama -> baru di `audit_logs`. Autoklaf: `PUT /studio/sesi/autoclave/{id}` |
| Field administratif | `PATCH /studio/sesi/{id}/admin` | |
| Konfirmasi hasil pindai | `POST /studio/sesi/{id}/measurements/verify` | |
| Setujui | `POST /studio/sesi/{id}/approve` | `nomor_sertifikat` wajib, `abaikan_peringatan`, `berlaku_sampai`; pemisahan wewenang tetap (422) |
| Daftar/detail sertifikat | `GET /studio/sertifikat[/{id}]`, unduh `GET /studio/sertifikat/{id}/unduh` | |
| Revisi | `POST /studio/sertifikat/{id}/revisi` | sama dengan Lab |
| Batalkan | `POST /studio/sertifikat/{id}/batalkan` | `alasan` |
| Tarik (buka kembali sesi) | `POST /studio/sertifikat/{id}/tarik` | `alasan` (min 10) + `password` pelaku |
| Terbit ulang yang gagal | `POST /studio/sertifikat/{id}/retry` | |
| Ubah nomor | `POST /studio/sertifikat/{id}/nomor` | `nomor`, `alasan`; hanya status `gagal` (belum terbit); aturan `NomorSertifikat` |
| Cetak ulang PDF | `POST /studio/sertifikat/{id}/cetak-ulang` | `alasan`; snapshot beku, angka tidak berubah |

Tidak ada endpoint Lab untuk "kembalikan ke teknisi" (dicabut K-50-01) maupun menarik pengajuan (K-50-07); karena itu tidak ada di Studio.
