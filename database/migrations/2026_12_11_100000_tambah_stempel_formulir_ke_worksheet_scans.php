<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stempel revisi formulir pada pindai lembar kerja (Studio Formulir, 11 Des 2026).
 *
 * `formulir_versi_id` = `paket_acuan_versi.id` versi bentuk formulir yang MEMBACA pindai itu,
 * `formulir_sha256` = `isi_sha256` versi tersebut saat dipakai. Keduanya NULLABLE dan tanpa
 * foreign key: baris lama (dan pindai yang dibaca dari berkas repo, bukan versi Studio) tetap
 * NULL dan dibaca persis seperti sebelumnya. Tanpa FK supaya aman di TiDB/MySQL dan supaya
 * versi tidak pernah menahan penghapusan apa pun; versi acuan memang tidak dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worksheet_scans', function (Blueprint $table) {
            $table->unsignedBigInteger('formulir_versi_id')->nullable()->after('template_versi');
            $table->char('formulir_sha256', 64)->nullable()->after('formulir_versi_id');
        });
    }

    public function down(): void
    {
        Schema::table('worksheet_scans', function (Blueprint $table) {
            $table->dropColumn(['formulir_versi_id', 'formulir_sha256']);
        });
    }
};
