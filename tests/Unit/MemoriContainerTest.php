<?php

namespace Tests\Unit;

use App\Console\Commands\SiapkanHitungStudio;
use App\Support\MemoriContainer;
use PHPUnit\Framework\TestCase;

class MemoriContainerTest extends TestCase
{
    private string $akar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->akar = sys_get_temp_dir().'/cgroup-uji-'.bin2hex(random_bytes(6));
        mkdir($this->akar.'/memory', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['memory.max', 'memory.current', 'memory.stat', 'memory/memory.limit_in_bytes', 'memory/memory.usage_in_bytes', 'memory/memory.stat'] as $b) {
            @unlink($this->akar.'/'.$b);
        }
        @rmdir($this->akar.'/memory');
        @rmdir($this->akar);
        parent::tearDown();
    }

    private function tulis(string $berkas, string $isi): void
    {
        file_put_contents($this->akar.'/'.$berkas, $isi);
    }

    private const MB = 1024 * 1024;

    public function test_cgroup_v2_sisa_dikurangi_cadangan_dengan_cache_tidak_aktif(): void
    {
        // Render 512 MB, diam ~220 MB, 10 MB cache berkas tidak aktif.
        $this->tulis('memory.max', (string) (512 * self::MB)."\n");
        $this->tulis('memory.current', (string) (220 * self::MB)."\n");
        $this->tulis('memory.stat', "anon 1000\ninactive_file ".(10 * self::MB)."\nactive_file 5\n");

        $m = new MemoriContainer($this->akar);
        $this->assertSame(302 * self::MB, $m->sisaByte());
        $this->assertSame(302 - 128, $m->batasAnakMb());
    }

    public function test_cgroup_v1_dipakai_bila_v2_tidak_ada(): void
    {
        $this->tulis('memory/memory.limit_in_bytes', (string) (512 * self::MB));
        $this->tulis('memory/memory.usage_in_bytes', (string) (300 * self::MB));
        $this->tulis('memory/memory.stat', 'total_inactive_file '.(16 * self::MB));

        $this->assertSame(228 - 128, (new MemoriContainer($this->akar))->batasAnakMb());
    }

    public function test_tidak_terbaca_atau_tanpa_batas_kembali_ke_batas_lama(): void
    {
        $this->assertNull((new MemoriContainer($this->akar))->sisaByte());
        $this->assertSame(84, (new MemoriContainer($this->akar))->batasAnakMb());

        $this->tulis('memory.max', "max\n");
        $this->tulis('memory.current', (string) (100 * self::MB));
        $this->assertNull((new MemoriContainer($this->akar))->sisaByte());
        $this->assertSame(84, (new MemoriContainer($this->akar))->batasAnakMb());

        $this->tulis('memory.max', 'rusak');
        $this->assertSame(84, (new MemoriContainer($this->akar))->batasAnakMb());
    }

    public function test_dijepit_ke_batas_bawah_dan_atas(): void
    {
        $this->tulis('memory.max', (string) (512 * self::MB));
        $this->tulis('memory.current', (string) (480 * self::MB));
        $this->assertSame(MemoriContainer::BATAS_BAWAH_MB, (new MemoriContainer($this->akar))->batasAnakMb());

        $this->tulis('memory.max', (string) (4096 * self::MB));
        $this->tulis('memory.current', (string) (100 * self::MB));
        $this->assertSame(MemoriContainer::BATAS_ATAS_MB, (new MemoriContainer($this->akar))->batasAnakMb());
    }

    public function test_opsi_batas_anak_hanya_menerima_mb_dalam_rentang(): void
    {
        $this->assertSame('174M', SiapkanHitungStudio::batasAnak('174'));
        $this->assertSame('84M', SiapkanHitungStudio::batasAnak('84'));
        $this->assertSame('288M', SiapkanHitungStudio::batasAnak('288'));
        foreach ([null, '', '83', '289', '-1', '1G', '9999', '128M', false] as $salah) {
            $this->assertSame(SiapkanHitungStudio::BATAS_MEMORI_BOOT, SiapkanHitungStudio::batasAnak($salah));
        }
    }
}
