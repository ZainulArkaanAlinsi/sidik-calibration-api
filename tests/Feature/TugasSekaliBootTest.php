<?php

namespace Tests\Feature;

use App\Console\Commands\PenandaTugasBoot;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Tugas sekali-jalan di `docker/entrypoint.sh` hanya jalan bila versi deploy berubah.
 * Blok antara penanda `# >>> tugas-sekali` dan `# <<< tugas-sekali` dijalankan di `sh`
 * dengan `php` palsu yang mencatat panggilan dan menyimpan penanda di berkas.
 */
class TugasSekaliBootTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! $this->shAda()) {
            $this->markTestSkipped('sh tidak tersedia.');
        }
        $this->dir = sys_get_temp_dir().'/sekali-'.uniqid();
        mkdir($this->dir.'/bin', 0777, true);

        $blok = $this->blokEntrypoint();
        file_put_contents($this->dir.'/blok.sh', "tahap() { :; }\n".$blok);

        // php palsu: catat; `boot:penanda` memakai berkas penanda; GAGAL_PERINTAH = nama yang keluar 1.
        $fake = <<<'SH'
#!/bin/sh
shift # "artisan"
echo "$@" >> "$LOG"
case "$1" in
  boot:penanda)
    aksi="$2"; kunci="${3#--kunci=}"
    if [ "$aksi" = cek ]; then [ -f "$PENANDA" ] && [ "$(cat "$PENANDA")" = "$kunci" ]; exit $?; fi
    printf '%s' "$kunci" > "$PENANDA"; exit 0;;
esac
[ "$1" = "$GAGAL_PERINTAH" ] && exit 1
exit 0
SH;
        file_put_contents($this->dir.'/bin/date', "#!/bin/sh\necho \"\${FAKE_TGL:-2026-12-14}\"\n");
        chmod($this->dir.'/bin/date', 0755);
        file_put_contents($this->dir.'/bin/php', str_replace("\r", '', $fake));
        chmod($this->dir.'/bin/php', 0755);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            foreach (glob($this->dir.'/{,bin/}*', GLOB_BRACE) as $f) {
                @is_file($f) && @unlink($f);
            }
            @rmdir($this->dir.'/bin');
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function test_boot_pertama_jalan_kedua_sama_sha_dilewati_sha_baru_jalan_lagi(): void
    {
        $this->boot('aaa');
        $this->assertSame(1, $this->hitung('formulir:impor-awal'));
        $this->assertSame(1, $this->hitung('kemampuan:pastikan'));
        $this->assertSame(2, $this->hitung('direktori:impor-lokal'));
        $this->assertFileExists($this->dir.'/penanda');

        $this->boot('aaa');
        $this->assertSame(1, $this->hitung('formulir:impor-awal'), 'boot kedua, SHA sama, harus dilewati');
        $this->assertSame(1, $this->hitung('kemampuan:pastikan'));

        $this->boot('bbb');
        $this->assertSame(2, $this->hitung('formulir:impor-awal'), 'SHA baru harus jalan lagi');
        $this->assertSame(4, $this->hitung('direktori:impor-lokal'));
    }

    public function test_hari_baru_dengan_sha_sama_menjalankan_tugas_lagi(): void
    {
        $this->boot('ddd', '', '2026-12-14');
        $this->boot('ddd', '', '2026-12-14');
        $this->assertSame(1, $this->hitung('kemampuan:pastikan'));

        $this->boot('ddd', '', '2026-12-15');
        $this->assertSame(2, $this->hitung('kemampuan:pastikan'));
    }

    public function test_tugas_gagal_tidak_menulis_penanda_dan_boot_berikutnya_mengulang(): void
    {
        $this->boot('ccc', 'formulir:impor-awal');
        $this->assertFileDoesNotExist($this->dir.'/penanda');

        $this->boot('ccc');
        $this->assertSame(2, $this->hitung('formulir:impor-awal'));
        $this->assertFileExists($this->dir.'/penanda');
    }

    public function test_tanpa_sha_selalu_jalan_dan_tidak_menulis_penanda(): void
    {
        $this->boot('');
        $this->boot('');
        $this->assertSame(2, $this->hitung('kemampuan:pastikan'));
        $this->assertFileDoesNotExist($this->dir.'/penanda');
    }

    public function test_perintah_penanda_cek_dan_tandai(): void
    {
        Cache::forget(PenandaTugasBoot::CACHE_KEY);
        $this->artisan('boot:penanda cek --kunci=x')->assertExitCode(1);
        $this->artisan('boot:penanda tandai --kunci=x')->assertExitCode(0);
        $this->artisan('boot:penanda cek --kunci=x')->assertExitCode(0);
        $this->artisan('boot:penanda cek --kunci=y')->assertExitCode(1);
        $this->artisan('boot:penanda tandai --kunci=')->assertExitCode(1);
        $this->artisan('boot:penanda cek --kunci=')->assertExitCode(1);
    }

    private function boot(string $sha, string $gagal = '', string $tgl = '2026-12-14'): void
    {
        $p = new Process(['sh', '-c', '. '.escapeshellarg($this->dir.'/blok.sh')], null, [
            'PATH' => $this->dir.'/bin:'.getenv('PATH'),
            'LOG' => $this->dir.'/log',
            'PENANDA' => $this->dir.'/penanda',
            'RENDER_GIT_COMMIT' => $sha,
            'APP_COMMIT' => '',
            'GAGAL_PERINTAH' => $gagal,
            'DATA_ACUAN_SUMBER' => 'db',
            'FAKE_TGL' => $tgl,
        ]);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
    }

    private function hitung(string $perintah): int
    {
        $log = is_file($this->dir.'/log') ? file($this->dir.'/log', FILE_IGNORE_NEW_LINES) : [];

        return count(array_filter($log, fn ($l) => str_starts_with($l, $perintah)));
    }

    private function blokEntrypoint(): string
    {
        $isi = (string) file_get_contents(base_path('docker/entrypoint.sh'));
        $this->assertSame(1, preg_match('/^# >>> tugas-sekali\n(.*?)^# <<< tugas-sekali$/ms', $isi, $m));

        return $m[1];
    }

    private function shAda(): bool
    {
        $p = new Process(['sh', '-c', 'exit 0']);
        try {
            $p->run();

            return $p->isSuccessful();
        } catch (\Throwable) {
            return false;
        }
    }
}
