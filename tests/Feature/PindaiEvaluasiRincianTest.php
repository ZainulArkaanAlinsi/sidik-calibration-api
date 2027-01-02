<?php

namespace Tests\Feature;

use App\Services\Visual\Evaluasi\JalurEvaluasi;
use Illuminate\Support\Facades\Artisan;
use Mockery\MockInterface;
use Tests\TestCase;

class PindaiEvaluasiRincianTest extends TestCase
{
    /** Hanya sel keliru yang dicetak, beserta nomor lembarnya. Sel benar dan kosong_benar tidak ikut. */
    public function test_cetak_hanya_sel_keliru_beserta_nomor_lembarnya(): void
    {
        $this->mock(JalurEvaluasi::class, function (MockInterface $m): void {
            $m->shouldReceive('simulasi')->andReturn([
                'jumlah' => 3, 'berisi' => 1, 'benar' => 1, 'salah' => 0, 'salah_diam' => 0,
                'hilang' => 0, 'kosong' => 2, 'kosong_benar' => 1, 'halusinasi' => 1, 'halusinasi_diam' => 0,
                'semantik_terbaca' => true, 'token_masuk' => 0, 'token_keluar' => 0,
                'rincian' => [
                    ['sel' => 'kolom@1#1', 'hasil' => 'benar', 'label' => '1,5', 'keluar' => '1,5'],
                    ['sel' => 'kolom@2#1', 'hasil' => 'kosong_benar', 'label' => null, 'keluar' => null],
                    ['sel' => 'bidang:keterangan', 'hasil' => 'halusinasi', 'label' => null, 'keluar' => 'XYZ-777'],
                ],
            ]);
        });

        // Dua lembar (--n=2): seed 7 menjadi lembar 7, seed 8 menjadi lembar 8.
        // expectsOutputToContain memasang tiap teks sebagai ekspektasi tulis terpisah; dua teks di baris
        // tabel yang sama tidak bisa dipenuhi bersamaan. Karena itu keluaran dibaca utuh lalu diperiksa.
        $kode = Artisan::call('pindai:evaluasi', ['--n' => 2, '--seed' => 7]);
        $keluaran = Artisan::output();

        $this->assertSame(0, $kode);
        $this->assertMatchesRegularExpression('/\|\s*7\s*\|\s*bidang:keterangan\s*\|\s*halusinasi\s*\|\s*-\s*\|\s*XYZ-777\s*\|/', $keluaran);
        $this->assertMatchesRegularExpression('/\|\s*8\s*\|\s*bidang:keterangan\s*\|\s*halusinasi\s*\|\s*-\s*\|\s*XYZ-777\s*\|/', $keluaran);
        $this->assertStringNotContainsString('kolom@1#1', $keluaran);
        $this->assertStringNotContainsString('kolom@2#1', $keluaran);
    }
}
