<?php

namespace Tests\Unit;

use App\Support\AlasanHitunganKosong;
use PHPUnit\Framework\TestCase;

class AlasanHitunganKosongTest extends TestCase
{
    public function test_nol_hitungan_tanpa_alasan_diberi_alasan_per_titik(): void
    {
        $r = AlasanHitunganKosong::lengkapi([
            'mentah' => [['titik_ke' => 2], ['titik_ke' => 1], ['titik_ke' => 2]],
            'hitungan' => [], 'belum_dihitung' => [],
        ]);

        $this->assertSame([1, 2], array_column($r['belum_dihitung'], 'titik_ke'));
        $this->assertNotSame('', $r['belum_dihitung'][0]['alasan']);
    }

    public function test_susunan_lain_tidak_disentuh(): void
    {
        $dengan = ['mentah' => [['titik_ke' => 1]], 'hitungan' => [['titik_ke' => 1]], 'belum_dihitung' => []];
        $this->assertSame($dengan, AlasanHitunganKosong::lengkapi($dengan));

        $bersalasan = ['mentah' => [['titik_ke' => 1]], 'hitungan' => [], 'belum_dihitung' => [['titik_ke' => 1, 'alasan' => 'x']]];
        $this->assertSame($bersalasan, AlasanHitunganKosong::lengkapi($bersalasan));

        $kosong = ['mentah' => [], 'hitungan' => [], 'belum_dihitung' => []];
        $this->assertSame($kosong, AlasanHitunganKosong::lengkapi($kosong));
    }
}
