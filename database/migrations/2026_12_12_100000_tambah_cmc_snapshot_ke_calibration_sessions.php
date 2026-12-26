<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot CMC (jalur KEMAMPUAN, `calibration_capabilities`) yang dipakai hitungan sesi.
 *
 * Jalur acuan sudah berversi (sesi menyimpan stempel `paket_acuan_versi_id`); jalur kemampuan tidak,
 * jadi `kalibrasi:hitung-ulang` pada sesi lama membaca CMC SEKARANG dan bisa menggeser angka sesi/sertifikat
 * yang sudah terbit. Kolom ini menyimpan baris kemampuan yang dibaca hitungan, diisi tiap kali sesi dihitung
 * (simpan/ubah lembar, sebelum disetujui). Lihat `App\Support\SnapshotCmc`.
 *
 * Nullable tanpa default dan TANPA backfill: sesi yang sudah ada tidak berubah satu baris pun dan tetap
 * "tanpa snapshot" (tidak ada nilai yang dikarang dari CMC hari ini).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calibration_sessions', function (Blueprint $table): void {
            $table->json('cmc_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('calibration_sessions', function (Blueprint $table): void {
            $table->dropColumn('cmc_snapshot');
        });
    }
};
