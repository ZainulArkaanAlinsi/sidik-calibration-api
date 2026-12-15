<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Keputusan pemilik 15 Des 2026: di lembar kerja semua alat, kotak alat standar yang
 * dipakai ("Standar Used", seperti bagian input data di Excel) tidak boleh berjudul
 * "Standard" saja, karena itu nama kolom angka acuan.
 */
class JudulKotakStandarTest extends TestCase
{
    public function test_tidak_ada_kotak_berjudul_standard_saja(): void
    {
        $polos = [];

        foreach (File::allFiles(app_path('Services')) as $berkas) {
            if (preg_match("/'judul'\\s*=>\\s*'(standard|standar)'/i", $berkas->getContents())) {
                $polos[] = $berkas->getRelativePathname();
            }
        }

        $this->assertSame([], $polos, 'Pakai judul "Standar Used" untuk kotak alat standar.');
    }
}
