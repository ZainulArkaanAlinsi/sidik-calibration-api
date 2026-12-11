<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Standar/thermohygro yang dibuat otomatis dari data master (arahan pemilik 11 Des 2026:
 * data master yang kurang TIDAK boleh menahan lembar kerja/sertifikat). Baris itu ditandai
 * `perlu_dilengkapi = true` + `sumber = 'master'` supaya Studio menampilkannya sebagai
 * "Standar dari master — lengkapi"; menyuntingnya membersihkan tanda.
 *
 * Baris lama: default false / null — tidak ada yang berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Satu kolom per `Schema::table` (aman di TiDB).
        Schema::table('standards', function (Blueprint $table) {
            $table->boolean('perlu_dilengkapi')->default(false)->after('parameter_kondisi');
        });

        Schema::table('standards', function (Blueprint $table) {
            $table->string('sumber', 32)->nullable()->after('perlu_dilengkapi');
        });
    }

    public function down(): void
    {
        Schema::table('standards', function (Blueprint $table) {
            $table->dropColumn('sumber');
        });

        Schema::table('standards', function (Blueprint $table) {
            $table->dropColumn('perlu_dilengkapi');
        });
    }
};
