<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Masuk dengan Google" aplikasi pelanggan (keputusan pemilik 4 Des 2026).
 *
 * Additive saja (AGENTS.md §Modul Pelanggan butir 6): satu kolom nullable,
 * unik. Diisi pada masuk Google PERTAMA yang berhasil, sesudah email Google
 * cocok dengan akun pelanggan yang sudah ada. Unik supaya satu akun Google
 * tidak pernah terikat ke dua akun SIDIK. Baris lama tetap NULL dan tetap
 * masuk lewat email + sandi seperti biasa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('firebase_uid', 128)->nullable()->unique()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['firebase_uid']);
            $table->dropColumn('firebase_uid');
        });
    }
};
