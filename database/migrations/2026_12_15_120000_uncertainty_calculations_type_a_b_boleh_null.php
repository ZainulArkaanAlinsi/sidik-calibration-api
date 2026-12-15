<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keputusan pemilik 15 Des 2026: Lembar Hitung jenis workbook persis master, tidak mengarang. Master yang tidak
 * merinci budget tidak punya type A/B; kolomnya `null` (turunan informatif hanya di `type_b_components`), bukan 0.
 * Pola sama dengan 2026_12_11_100000 (uc/k): hanya melonggarkan NOT NULL; baris lama tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('uncertainty_calculations')) {
            return;
        }

        Schema::table('uncertainty_calculations', function (Blueprint $table): void {
            $table->decimal('type_a', 20, 8)->nullable()->comment('u_a = s / akar(n); null = tidak ada di master')->change();
            $table->decimal('type_b', 20, 8)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Sengaja kosong: mengembalikan NOT NULL gagal bila sudah ada baris tanpa type A/B.
    }
};
