<?php

use App\Services\Studio\Workbook\UtamaWorkbook;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: satu jenis alat = satu workbook UTAMA (keputusan pemilik 11 Des 2026).
 * `utama` true|NULL seperti `aktif` (NULL = bukan utama / versi lain). Tanpa
 * indeks unik: jenis alat diturunkan dari `kunci_jenis` (tidak ada kolomnya),
 * "satu utama" dijaga `UtamaWorkbook` di dalam transaksi + kunci baris.
 * Nullable tanpa FK/indeks — aman di TiDB. Isi awal: yang terbaru per jenis
 * (`UtamaWorkbook::tataAwal`); pilihan manual lewat `studio:tetapkan-utama`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workbook_master', function (Blueprint $table) {
            $table->boolean('utama')->nullable()->after('aktif');
        });

        UtamaWorkbook::tataAwal();
    }

    public function down(): void
    {
        Schema::table('workbook_master', function (Blueprint $table) {
            $table->dropColumn('utama');
        });
    }
};
