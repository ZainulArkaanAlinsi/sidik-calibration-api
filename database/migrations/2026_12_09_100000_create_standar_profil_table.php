<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Standar acuan per alat sebagai DATA (keputusan pemilik 9 Des 2026).
 *
 * Satu standar fisik boleh melayani banyak alat (N:N): satu baris = satu
 * standar tertaut ke satu profil alat (`kode_profil` = `CalibrationProfile::kode()`).
 * Tanpa baris untuk sebuah kode, lembar kerja jatuh ke konstanta
 * `STANDARD_TERCETAK` profil itu — jadi migrasi ini saja tidak mengubah angka
 * atau lembar apa pun. Penyemaian dari konstanta: `php artisan standar-profil:semai`.
 *
 * Nama index/foreign ditulis pendek (batas 64 karakter MySQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('standar_profil', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'sp_org_fk')
                ->cascadeOnDelete();
            $table->foreignId('standard_id')
                ->constrained('standards', 'id', 'sp_std_fk')
                ->cascadeOnDelete();
            $table->string('kode_profil', 64);
            // Tulisan di kertas lembar kerja bila beda dari nama standar (mis. "Victor 14+").
            $table->string('label_cetak')->nullable();
            $table->unsignedInteger('urutan')->default(0);
            // true = standar ikut tercetak di sertifikat (mis. termometer master) tapi tidak jadi baris lembar kerja.
            $table->boolean('hanya_cetak')->default(false);
            $table->timestamps();

            $table->unique(['organization_id', 'standard_id', 'kode_profil'], 'sp_org_std_kode_unik');
            $table->index(['organization_id', 'kode_profil', 'urutan'], 'sp_org_kode_urut_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('standar_profil');
    }
};
