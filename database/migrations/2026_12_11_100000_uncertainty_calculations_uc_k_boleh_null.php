<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keputusan pemilik 11 Des 2026: persis Excel termasuk sel rusak. Set Point 2 dst Timer/Stopwatch di master
 * `#REF!` (uc, v_eff, U, k Set Point 3): kolom numerik tidak boleh diisi angka karangan, jadi `null` dengan
 * penanda di `type_b_components` (`galat_excel`). Hanya melonggarkan NOT NULL; baris lama tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('uncertainty_calculations')) {
            return;
        }

        Schema::table('uncertainty_calculations', function (Blueprint $table): void {
            $table->decimal('ketidakpastian_gabungan', 20, 8)->nullable()->comment('u_c; null = galat sel master (type_b_components.galat_excel)')->change();
            $table->decimal('faktor_cakupan_k', 12, 8)->nullable()->default(2)->change();
        });
    }

    public function down(): void
    {
        // Sengaja kosong: mengembalikan NOT NULL gagal bila sudah ada baris dengan penanda galat Excel.
    }
};
