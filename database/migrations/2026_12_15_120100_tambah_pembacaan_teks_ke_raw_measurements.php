<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Teks pembacaan persis seperti dikonfirmasi/diketik teknisi ("25,50", bukan 25.5).
 *
 * `pembacaan` decimal/float membuang nol di belakang koma, dan `ocr_raw_text` sudah dipakai untuk TEBAKAN MESIN
 * (dibandingkan dengan angka akhir oleh `ocr:akurasi-kamera`), jadi teks yang dikonfirmasi tidak boleh menimpanya.
 * Kolom ini hanya untuk tampilan ulang; perhitungan tetap memakai angka. Additive, NULL untuk baris lama (teks
 * aslinya tidak pernah disimpan, dan menebaknya lebih buruk daripada mengakuinya kosong).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_measurements', function (Blueprint $table): void {
            $table->string('pembacaan_teks', 64)->nullable()->after('ocr_raw_text');
        });
    }

    public function down(): void
    {
        Schema::table('raw_measurements', function (Blueprint $table): void {
            $table->dropColumn('pembacaan_teks');
        });
    }
};
