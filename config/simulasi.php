<?php

/*
|--------------------------------------------------------------------------
| Simulasi produksi (keputusan pemilik 5 Des 2026)
|--------------------------------------------------------------------------
|
| Uji beban LANGSUNG di produksi dengan data palsu di organisasi terpisah
| `SIMULASI`. Kontraknya: `sidik-dokumentasi/2026-12-05/KONTRAK-AKUN-DAN-SIMULASI.md`
| §Simulasi produksi.
|
| Pintu `/api/simulasi/*` MATI bawaan: token kosong = semua rutenya 404.
| Token diisi di dashboard Render (`sync: false`), tidak pernah di repo.
|
*/

return [
    'token' => (string) env('SIMULASI_TOKEN', ''),

    // Jumlah bawaan: kira-kira satu bulan sibuk untuk lab kecil.
    'bawaan' => [
        'super_admin' => 2,
        'admin' => 5,
        'teknisi' => 50,
        'pelanggan' => 40,
        'alat' => 1500,
        'sesi' => 300,
    ],

    // Ukuran potongan per panggilan, supaya satu request tetap jauh di bawah
    // batas waktu request di server 0,1 CPU.
    'potongan' => [
        'alat' => 300,
        'sesi' => 25,
        // Tahap `alur`: tiap profil menempuh hitung + setujui + render PDF (puluhan detik di 0,1 CPU).
        'alur' => 1,
    ],

    // Anggaran waktu tahap `sesi` per panggilan (detik). Sesi dibuat lewat
    // controller asli (GUM + penomoran), jadi satu sesi bisa ratusan milidetik
    // di 0,1 CPU; tahap berhenti di batas ini dan dipanggil lagi.
    'batas_detik' => 12,
];
