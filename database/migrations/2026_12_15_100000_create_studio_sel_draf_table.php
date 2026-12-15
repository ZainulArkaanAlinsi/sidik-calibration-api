<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Draf bersama Studio: satu baris per perubahan sel (tambah saja), jadi jejak
     * siapa mengubah apa tetap ada. `id` = nomor revisi.
     */
    public function up(): void
    {
        Schema::create('studio_sel_draf', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignId('workbook_master_id')->constrained('workbook_master')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('lembar', 100);
            $t->string('sel', 12);
            $t->text('isi')->nullable();
            $t->timestamp('dibuat_pada');
            $t->timestamp('selesai_pada')->nullable();
            $t->foreignId('selesai_oleh')->nullable()->constrained('users')->nullOnDelete();

            $t->index(['workbook_master_id', 'selesai_pada', 'id'], 'studio_sel_draf_sinkron_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_sel_draf');
    }
};
