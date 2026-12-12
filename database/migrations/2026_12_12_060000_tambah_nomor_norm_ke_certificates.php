<?php

use App\Services\Pencarian\NormalisasiNomor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor sertifikat ternormalisasi (`NormalisasiNomor::kunci`: huruf besar, tanpa `/ - spasi . _`)
 * supaya Telusuri bisa mencari awalan/persis lewat indeks `(organization_id, nomor_norm)`
 * tanpa `REPLACE` per baris. Diisi model `Certificate` saat menyimpan; baris lama diisi di sini.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Satu perubahan per `Schema::table` (aman di TiDB).
        Schema::table('certificates', function (Blueprint $table) {
            $table->string('nomor_norm', 191)->nullable()->after('nomor');
        });

        DB::table('certificates')->select('id', 'nomor')->orderBy('id')->chunkById(500, function ($baris): void {
            foreach ($baris as $b) {
                DB::table('certificates')->where('id', $b->id)->update(['nomor_norm' => NormalisasiNomor::kunci((string) $b->nomor)]);
            }
        });

        Schema::table('certificates', function (Blueprint $table) {
            $table->index(['organization_id', 'nomor_norm'], 'certificates_org_nomor_norm_index');
        });
    }

    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropIndex('certificates_org_nomor_norm_index');
        });

        Schema::table('certificates', function (Blueprint $table) {
            $table->dropColumn('nomor_norm');
        });
    }
};
