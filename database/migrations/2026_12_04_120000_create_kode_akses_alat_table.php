<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kode akses lacak SATU alat (keputusan pemilik 4 Des 2026).
 *
 * Pelanggan memasukkan kode yang diberikan admin untuk melihat status dan sertifikat satu alat
 * tanpa login (`POST /api/pelanggan/v1/lacak`). Kontrak: docs/perintah-frontend-lacak-alat.md.
 *
 * - `kode_hash` = sha256 dari kode yang sudah dinormalisasi; kode polos TIDAK pernah disimpan.
 *   SHA-256 tanpa garam (bukan bcrypt) karena kodenya dicari langsung lewat hash — tidak ada
 *   kunci kedua (mis. email) untuk menyempitkan kandidat seperti `undangan_pelanggan`.
 * - `akhiran` = 4 karakter terakhir, cuma untuk dikenali admin ("kode …ABCD").
 * - Satu kode aktif per alat (`dicabut_pada` null); membuat kode baru mencabut yang lama.
 *   Ditegakkan di `App\Services\Pelanggan\PenerbitKodeAkses` (transaksi + kunci baris alat).
 * - `organization_id` ikut disimpan (konvensi multi-tenant repo), walau bisa diturunkan dari alat.
 *
 * Murni additive (AGENTS.md §Modul Pelanggan poin 6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kode_akses_alat', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipments')->cascadeOnDelete();
            $table->char('kode_hash', 64)->unique();
            $table->char('akhiran', 4);
            $table->foreignId('dibuat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dicabut_pada')->nullable();
            $table->timestamps();

            $table->index(['equipment_id', 'dicabut_pada'], 'kode_akses_alat_aktif_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kode_akses_alat');
    }
};
