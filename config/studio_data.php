<?php

use App\Models\CalibrationMethod;
use App\Models\EquipmentCategory;
use App\Models\Room;

/*
| Daftar tabel yang boleh disunting lewat editor data generik Sidik Studio
| (`/api/studio/data/*`, 11 Des 2026, arahan pemilik: Studio mengubah SEMUANYA).
|
| Aturan tetap, berlaku untuk semua tabel di sini (ditegakkan `StudioDataController`):
| - hanya `super_admin` bertoken `studio`, hanya baris organisasi pemilik token;
| - HANYA kolom di `kolom` yang boleh ditulis; kolom lain (id, organization_id,
|   deleted_at, rahasia, snapshot sertifikat) ditolak 422, bukan diabaikan diam-diam;
| - hapus = hapus-lunak (model wajib SoftDeletes) + alasan wajib;
| - tiap tulis: baris `audit_logs` dari model (`Diaudit`) + satu baris catatan alasan;
| - tiap tulis menaikkan `konfigurasi_versi` (tabel harus terdaftar di `KonfigurasiVersi`).
|
| Menambah tabel = menambah satu entri di sini + (kalau ber-organisasi) di
| `KonfigurasiVersi::TABEL_ORGANISASI`. Yang TIDAK boleh masuk daftar ini: tabel
| rahasia (users.password, token, sandi), snapshot sertifikat terbit
| (revisi lewat alur sertifikat), `formula_versions` / `paket_acuan_versi`
| (alur versi + simulasi + pengesahan), `audit_logs` (append-only).
|
| `kolom` => [nama => aturan validasi]; `wajib` = kolom wajib saat buat;
| `relasi` = kolom penunjuk ke tabel lain yang HARUS milik organisasi yang sama.
| Kode ganda dijawab 422 `data_ganda` (indeks unik DB, termasuk baris terhapus-lunak).
*/
return [
    'equipment_categories' => [
        'label' => 'Kategori alat',
        'model' => EquipmentCategory::class,
        'kolom' => [
            'kode' => ['string', 'max:255'],
            'nama' => ['string', 'max:255'],
            'worksheet_schema' => ['nullable', 'array'],
        ],
        'wajib' => ['kode', 'nama'],
    ],
    'rooms' => [
        'label' => 'Ruangan lab',
        'model' => Room::class,
        'kolom' => [
            'kode' => ['string', 'max:255'],
            'nama' => ['string', 'max:255'],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'suhu_min' => ['nullable', 'numeric'],
            'suhu_max' => ['nullable', 'numeric'],
            'kelembaban_min' => ['nullable', 'numeric', 'between:0,100'],
            'kelembaban_max' => ['nullable', 'numeric', 'between:0,100'],
            'keterangan' => ['nullable', 'string', 'max:1000'],
            'aktif' => ['boolean'],
        ],
        'wajib' => ['kode', 'nama'],
    ],
    'calibration_methods' => [
        'label' => 'Metode kalibrasi',
        'model' => CalibrationMethod::class,
        'kolom' => [
            'equipment_category_id' => ['nullable', 'integer'],
            'kode' => ['string', 'max:255'],
            'revisi' => ['nullable', 'string', 'max:50'],
            'nama' => ['nullable', 'string', 'max:255'],
            'berlaku_mulai' => ['nullable', 'date'],
            'aktif' => ['boolean'],
            'keterangan' => ['nullable', 'string', 'max:1000'],
        ],
        'wajib' => ['kode'],
        'relasi' => ['equipment_category_id' => 'equipment_categories'],
    ],
];
