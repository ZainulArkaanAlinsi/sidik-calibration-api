<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda "perlu dicek TM" per titik hasil hitung (keputusan pemilik 4 Des 2026, lepas tahan tahap 2).
 *
 * Sertifikat Tekanan, Piston, dan Bath kini terbit dengan pilihan metode paling aman (U95 terbesar); titik yang
 * angkanya bergantung pada pertanyaan TM yang belum dijawab ditandai supaya Studio bisa menyaring dan menampilkannya.
 * Rinciannya ada di jejak `type_b_components` (kunci `penanda_metode`), tetapi menyaring lewat SQL-JSON-path dilarang
 * AGENTS.md, jadi bendera ringkasnya kolom sungguhan. Diisi `UncertaintyCalculation::save()` dari jejak.
 *
 * Murni additive: default `false`, baris lama tidak berubah (baris lama Tekanan/Piston/Bath ditahan sebagai hasil
 * basi sampai dihitung ulang, dan hitung ulang menulis baris baru yang mengisi kolom ini).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uncertainty_calculations', function (Blueprint $table) {
            if (! Schema::hasColumn('uncertainty_calculations', 'perlu_cek_tm')) {
                $table->boolean('perlu_cek_tm')->default(false)->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('uncertainty_calculations', function (Blueprint $table) {
            if (Schema::hasColumn('uncertainty_calculations', 'perlu_cek_tm')) {
                $table->dropIndex(['perlu_cek_tm']);
                $table->dropColumn('perlu_cek_tm');
            }
        });
    }
};
