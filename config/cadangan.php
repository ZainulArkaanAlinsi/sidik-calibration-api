<?php

/*
 * Cadangan database harian (`db:cadangkan`) dan pemulihannya (`db:pulihkan`).
 *
 * Dibaca lewat config(), bukan env() langsung: entrypoint memanggil
 * `config:cache` sebelum server nyala, dan sesudah itu env() di luar berkas
 * config berhenti membaca environment.
 */
return [
    // Disk tujuan. `arsip` = R2 (privat) bila ARSIP_DRIVER=s3.
    'disk' => env('CADANGAN_DISK', 'arsip'),

    // Satu-satunya tempat perintah ini boleh menulis dan MENGHAPUS berkas.
    'awalan' => 'cadangan/db',

    // Kunci enkripsi terpisah (opsional). Format sama dengan APP_KEY
    // (`base64:...`). Kosong = pakai APP_KEY. Hilang kuncinya = cadangan tidak
    // bisa dibuka, jadi simpan salinan kuncinya di luar Render.
    'kunci' => env('CADANGAN_KUNCI'),

    // Retensi: salinan terbaru tiap hari untuk N hari terakhir yang punya
    // cadangan, ditambah salinan terbaru tiap bulan untuk N bulan terakhir.
    'simpan_harian' => 30,
    'simpan_bulanan' => 12,

    // Tangkapan basi: scheduler menjalankan ulang bila cadangan sukses terakhir
    // lebih tua dari ini (container gratis tidur, jadwal 02:00 bisa terlewat).
    'basi_jam' => 26,

    // Hanya uji/lokal: izinkan cadangan ke disk yang tidak awet (ARSIP_DRIVER=local).
    'izinkan_lokal' => false,

    // `ok` di /api/health.
    'ok_maks_jam' => 30,

    // Setelah gagal, tangkapan basi menunggu sekian jam sebelum mencoba lagi.
    'jeda_ulang_gagal_jam' => 3,

    // Tabel yang STRUKTURNYA dibawa tetapi isinya tidak (volatil: kunci dan
    // cache hidup di sini bila CACHE_STORE=database).
    'tanpa_data' => ['cache', 'cache_locks'],
];
