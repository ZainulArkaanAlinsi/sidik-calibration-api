<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sumber data acuan (Studio Data Acuan)
    |--------------------------------------------------------------------------
    |
    | Dari mana tabel acuan lapis 1 (tabel standar, pita CMC, konstanta metode)
    | dibaca.
    |
    |   'json'  berkas `database/data/*.json` — bawaan kode dan kedua phpunit*.xml.
    |   'db'    versi `paket_acuan_versi` yang berlaku (Studio yang mengubahnya).
    |
    | Produksi: 'db' (dipatok di render.yaml sejak 11 Des 2026). Sebelum pindah,
    | `acuan:samakan-dengan-json` menyamakan paket yang v1-nya ketinggalan dari JSON
    | (lihat 07-Migrasi-Rollout.md §2b), jadi angka identik saat pindah. Dipatok
    | `value` di render.yaml supaya setelan dashboard tidak diam-diam mengganti sumber.
    |
    */

    'sumber' => env('DATA_ACUAN_SUMBER', 'json'),

    /*
     * Pemutus `acuan:samakan-dengan-json` (id atau email super_admin aktif). Kosong = satu-satunya
     * super_admin aktif organisasi itu; lebih dari satu = perintah berhenti dengan galat.
     */
    'samakan_oleh' => env('ACUAN_SAMAKAN_OLEH', ''),

];
