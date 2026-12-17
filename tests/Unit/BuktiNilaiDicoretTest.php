<?php

namespace Tests\Unit;

use App\Services\Visual\BuktiNilai;
use App\Services\Visual\PembacaSemantik;
use Tests\TestCase;

/** Nilai pengganti dari coretan dipakai; teks yang dicoret hanya bukti (`dicoret_teks`), tidak pernah jadi nilai. */
class BuktiNilaiDicoretTest extends TestCase
{
    public function test_teks_dicoret_disimpan_sebagai_bukti_bukan_nilai(): void
    {
        $b = BuktiNilai::periksa(['raw' => '25,1', 'st' => 'dicoret_diganti', 'cf' => 0.9, 'bb' => [1, 1, 2, 2], 'sv' => '25,6'], 'angka');
        $this->assertSame('25,1', $b['raw_text']);
        $this->assertSame(25.1, $b['nilai']);
        $this->assertSame('25,6', $b['dicoret_teks']);
        $this->assertTrue($b['ragu']);
        $this->assertContains('dicoret_diganti', $b['alasan']);
    }

    public function test_tanpa_sv_atau_tanpa_status_dicoret_tidak_ada_bukti_tambahan(): void
    {
        $a = BuktiNilai::periksa(['raw' => '25,1', 'st' => 'terbaca', 'cf' => 0.9, 'bb' => [1, 1, 2, 2]], 'angka');
        $b = BuktiNilai::periksa(['raw' => '25,1', 'st' => 'terbaca', 'cf' => 0.9, 'bb' => [1, 1, 2, 2], 'sv' => '25,6'], 'angka');
        $this->assertArrayNotHasKey('dicoret_teks', $a);
        $this->assertArrayNotHasKey('dicoret_teks', $b);
    }

    public function test_dua_nilai_dalam_satu_raw_tidak_menjadi_angka(): void
    {
        $b = BuktiNilai::periksa(['raw' => '0,3 0,0', 'st' => 'terbaca', 'cf' => 0.9, 'bb' => [1, 1, 2, 2]], 'angka');
        $this->assertNull($b['nilai']);
        $this->assertTrue($b['ragu']);
    }

    public function test_instruksi_memuat_aturan_pemisah_dan_coretan(): void
    {
        $skema = ['profil' => 'x', 'field' => [], 'tabel' => []];
        $teks = PembacaSemantik::instruksiSistem($skema);
        $this->assertStringContainsString('DECIMAL SEPARATOR', $teks);
        $this->assertStringContainsString('STRIKE-OUT CHECK', $teks);
        $this->assertArrayHasKey('sv', PembacaSemantik::skemaJawaban()['properties']['f']['items']['properties']);
    }
}
