<?php

namespace Tests\Feature;

use App\Console\Commands\PulihkanDb;
use App\Services\Cadangan\KriptoCadangan;
use App\Services\Cadangan\LayananCadangan;
use App\Services\Cadangan\StatusCadangan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * `db:cadangkan` / `db:pulihkan`: unggah terenkripsi + sidecar, kunci,
 * tangkapan basi, retensi (hanya di bawah cadangan/db/), blok health, dan
 * penjaga pemulihan. Disk `arsip` palsu; tidak ada jaringan.
 */
class CadanganDbPerintahTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('arsip');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'cadangan.kunci' => null, 'cadangan.izinkan_lokal' => true]);
        Cache::flush();
    }

    /** @return list<string> */
    private function berkasDump(): array
    {
        return array_values(array_filter(
            Storage::disk('arsip')->allFiles('cadangan/db'),
            fn ($f) => str_ends_with($f, '.sql.gz.enc'),
        ));
    }

    public function test_cadangan_terunggah_terenkripsi_dengan_sidecar_dan_status(): void
    {
        $this->artisan('db:cadangkan')->assertExitCode(0);

        $dump = $this->berkasDump();
        $this->assertCount(1, $dump);
        $this->assertMatchesRegularExpression('~^cadangan/db/\d{4}/\d{2}/sidik-\d{8}-\d{6}\.sql\.gz\.enc$~', $dump[0]);

        $disk = Storage::disk('arsip');
        $sidecar = $disk->get($dump[0].'.sha256');
        $this->assertStringStartsWith(hash('sha256', $disk->get($dump[0])).'  ', $sidecar);

        // Terenkripsi: isi mentah bukan gzip dan tidak memuat SQL terbaca.
        $mentah = $disk->get($dump[0]);
        $this->assertStringStartsWith(KriptoCadangan::KEPALA, $mentah);
        $this->assertStringNotContainsString('CREATE TABLE', $mentah);

        // Dekripsi → gzip → dump utuh dengan penutup.
        $tmp = tempnam(sys_get_temp_dir(), 'uji');
        $tmpGz = $tmp.'.gz';
        file_put_contents($tmp, $mentah);
        KriptoCadangan::dekripsi($tmp, $tmpGz, KriptoCadangan::enkripsier());
        $sql = gzdecode(file_get_contents($tmpGz));
        @unlink($tmp);
        @unlink($tmpGz);
        $this->assertStringStartsWith('-- sidik db:cadangkan', $sql);
        $this->assertStringContainsString('CREATE TABLE', $sql);
        $this->assertStringContainsString('-- baris: migrations=', $sql);
        $this->assertMatchesRegularExpression('/-- akhir: tabel=\d+ baris=\d+\n$/', $sql);

        $s = StatusCadangan::sukses();
        $this->assertSame(strlen($mentah), $s['ukuran']);
        $this->assertGreaterThan(10, $s['tabel']);
    }

    public function test_kunci_salah_gagal_didekripsi(): void
    {
        $this->artisan('db:cadangkan')->assertExitCode(0);
        $tmp = tempnam(sys_get_temp_dir(), 'uji');
        file_put_contents($tmp, Storage::disk('arsip')->get($this->berkasDump()[0]));
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('kunci salah');
            KriptoCadangan::dekripsi($tmp, $tmp.'.out', KriptoCadangan::enkripsier());
        } finally {
            @unlink($tmp);
            @unlink($tmp.'.out');
        }
    }

    public function test_cadangan_cadangan_khusus_memakai_cadangan_kunci(): void
    {
        $kunciKhusus = 'base64:'.base64_encode(random_bytes(32));
        config(['cadangan.kunci' => $kunciKhusus]);
        $this->artisan('db:cadangkan')->assertExitCode(0);

        $tmp = tempnam(sys_get_temp_dir(), 'uji');
        file_put_contents($tmp, Storage::disk('arsip')->get($this->berkasDump()[0]));
        KriptoCadangan::dekripsi($tmp, $tmp.'.out', KriptoCadangan::enkripsier($kunciKhusus));
        $this->assertFileExists($tmp.'.out');
        @unlink($tmp);
        @unlink($tmp.'.out');
    }

    public function test_kunci_dipegang_perintah_kedua_dilewati(): void
    {
        $kunci = Cache::lock('cadangan-db', 60);
        $this->assertTrue($kunci->get());

        $this->artisan('db:cadangkan')->expectsOutputToContain('sedang berjalan')->assertExitCode(0);
        $this->assertSame([], $this->berkasDump());
        $this->assertNull(StatusCadangan::sukses());

        $kunci->release();
        $this->artisan('db:cadangkan')->assertExitCode(0);
        $this->assertCount(1, $this->berkasDump());
        // Kunci dilepas sesudah selesai.
        $lagi = Cache::lock('cadangan-db', 5);
        $this->assertTrue($lagi->get());
        $lagi->release();
    }

    public function test_tangkapan_basi_hanya_jalan_bila_lebih_tua_dari_26_jam(): void
    {
        Carbon::setTestNow('2026-12-10 02:00:00');
        $this->artisan('db:cadangkan --jika-basi')->assertExitCode(0); // belum pernah → jalan
        $this->assertCount(1, $this->berkasDump());

        Carbon::setTestNow('2026-12-11 02:00:00'); // 24 jam: masih segar
        $this->artisan('db:cadangkan --jika-basi')->expectsOutputToContain('masih segar')->assertExitCode(0);
        $this->assertCount(1, $this->berkasDump());

        Carbon::setTestNow('2026-12-11 04:30:00'); // 26,5 jam: basi
        $this->artisan('db:cadangkan --jika-basi')->assertExitCode(0);
        $this->assertCount(2, $this->berkasDump());
    }

    public function test_gagal_dicatat_dan_tangkapan_basi_menunggu_jeda(): void
    {
        config(['cadangan.disk' => 'tidak_ada']);
        $this->artisan('db:cadangkan --jika-basi')->assertExitCode(1);
        $this->assertTrue(StatusCadangan::sedangJedaGagal());
        $this->artisan('db:cadangkan --jika-basi')->expectsOutputToContain('menunggu jeda')->assertExitCode(0);
        $this->assertNull(StatusCadangan::sukses());
    }

    public function test_retensi_hanya_menghapus_berkas_lama_di_bawah_cadangan_db(): void
    {
        config(['cadangan.simpan_harian' => 3, 'cadangan.simpan_bulanan' => 2]);
        $disk = Storage::disk('arsip');
        $buat = function (string $stempel) use ($disk): void {
            $d = substr($stempel, 0, 4).'/'.substr($stempel, 4, 2);
            $disk->put("cadangan/db/{$d}/sidik-{$stempel}.sql.gz.enc", 'x');
            $disk->put("cadangan/db/{$d}/sidik-{$stempel}.sql.gz.enc.sha256", 'x');
        };
        foreach (['20261210-140000', '20261210-020000', '20261209-020000', '20261208-020000',
            '20261207-020000', '20261130-020000', '20261015-020000', '20260901-020000'] as $s) {
            $buat($s);
        }
        // Bukan milik retensi: harus selamat.
        $disk->put('cadangan/db/catatan.txt', 'x');
        $disk->put('cadangan/db/2026/12/sidik-bukan-cadangan.txt', 'x');
        $disk->put('cadangan/lain/sidik-20200101-000000.sql.gz.enc', 'x');
        $disk->put('certificates/a.pdf', 'x');

        $hasil = (new LayananCadangan)->terapkanRetensi();

        // Hari: 10 (14:00), 9, 8. Bulan: 2026-12 (sudah), 2026-11 (30 Nov).
        $ada = fn ($s) => $disk->exists('cadangan/db/'.substr($s, 0, 4).'/'.substr($s, 4, 2)."/sidik-{$s}.sql.gz.enc");
        $this->assertTrue($ada('20261210-140000'));
        $this->assertTrue($ada('20261209-020000'));
        $this->assertTrue($ada('20261208-020000'));
        $this->assertTrue($ada('20261130-020000'));
        $this->assertFalse($ada('20261210-020000'));
        $this->assertFalse($ada('20261207-020000'));
        $this->assertFalse($ada('20261015-020000'));
        $this->assertFalse($ada('20260901-020000'));
        $this->assertFalse($disk->exists('cadangan/db/2026/10/sidik-20261015-020000.sql.gz.enc.sha256'));
        $this->assertTrue($disk->exists('cadangan/db/2026/11/sidik-20261130-020000.sql.gz.enc.sha256'));

        $this->assertTrue($disk->exists('cadangan/db/catatan.txt'));
        $this->assertTrue($disk->exists('cadangan/db/2026/12/sidik-bukan-cadangan.txt'));
        $this->assertTrue($disk->exists('cadangan/lain/sidik-20200101-000000.sql.gz.enc'));
        $this->assertTrue($disk->exists('certificates/a.pdf'));
        $this->assertSame(8, $hasil['dihapus']);
        $this->assertSame(4, $hasil['disimpan']);
    }

    public function test_health_menampilkan_status_cadangan_tanpa_rahasia(): void
    {
        $kosong = $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('cadangan', ['terakhir' => null, 'ukuran' => null, 'umur_jam' => null, 'awet' => false, 'ok' => false]);

        Carbon::setTestNow(Carbon::parse('2026-12-10 02:00:00', 'UTC'));
        $this->artisan('db:cadangkan')->assertExitCode(0);
        // Disk dianggap awet (R2) mulai di sini; instans fake tetap dipakai.
        config(['filesystems.disks.arsip.driver' => 's3']);
        Carbon::setTestNow(Carbon::parse('2026-12-10 05:30:00', 'UTC'));

        $res = $this->getJson('/api/health')->assertOk();
        $res->assertJsonPath('cadangan.ok', true)
            ->assertJsonPath('cadangan.umur_jam', 3.5)
            ->assertJsonPath('cadangan.terakhir', '2026-12-10T02:00:00Z');
        $blok = $res->json('cadangan');
        $this->assertSame(['terakhir', 'ukuran', 'umur_jam', 'awet', 'ok'], array_keys($blok));
        $this->assertGreaterThan(0, $blok['ukuran']);
        $this->assertStringNotContainsString(StatusCadangan::sukses()['sha256'], $res->getContent());
        $this->assertStringNotContainsString('cadangan/db', $res->getContent());
        $this->assertStringNotContainsString(config('app.key'), $res->getContent());

        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'UTC')); // 34 jam
        $this->getJson('/api/health')->assertJsonPath('cadangan.ok', false);
    }

    public function test_cadangan_ditolak_bila_disk_tidak_awet_tanpa_izin(): void
    {
        config(['cadangan.izinkan_lokal' => false]); // Storage::fake = driver local
        $this->artisan('db:cadangkan')->expectsOutputToContain('tidak awet')->assertExitCode(1);
        $this->assertSame([], $this->berkasDump());
        $this->assertNull(StatusCadangan::sukses());

        // --izinkan-lokal membukanya (uji/lokal).
        $this->artisan('db:cadangkan --izinkan-lokal')->assertExitCode(0);
        $this->assertCount(1, $this->berkasDump());
    }

    public function test_health_tidak_ok_bila_disk_tidak_awet_walau_cadangan_segar(): void
    {
        $this->artisan('db:cadangkan')->assertExitCode(0); // izinkan_lokal di setUp
        $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('cadangan.awet', false)
            ->assertJsonPath('cadangan.ok', false);

        config(['filesystems.disks.arsip.driver' => 's3']);
        $this->getJson('/api/health')->assertJsonPath('cadangan.awet', true)->assertJsonPath('cadangan.ok', true);
    }

    public function test_pulihkan_menolak_koneksi_default_tanpa_paksa(): void
    {
        $this->artisan('db:pulihkan', ['berkas' => 'tidak-dipakai', '--koneksi' => config('database.default')])
            ->expectsOutputToContain('default/produksi')
            ->assertExitCode(1);
    }

    public function test_pulihkan_menolak_koneksi_lain_yang_menunjuk_database_default(): void
    {
        $kon = ['driver' => 'mysql', 'host' => 'db.contoh', 'port' => '3306', 'database' => 'sidik'];
        config([
            'database.connections.prod_a' => $kon,
            'database.connections.alias_prod' => $kon,
            'database.connections.lain_db' => ['database' => 'lain'] + $kon,
            'database.connections.lain_host' => ['host' => 'db.lain'] + $kon,
        ]);

        $cek = new \ReflectionMethod(PulihkanDb::class, 'samaDenganDefault');
        $perintah = new PulihkanDb;

        $this->assertTrue($cek->invoke($perintah, 'prod_a', 'prod_a'));
        $this->assertTrue($cek->invoke($perintah, 'alias_prod', 'prod_a'), 'alias ke database yang sama harus dianggap produksi');
        $this->assertFalse($cek->invoke($perintah, 'lain_db', 'prod_a'));
        $this->assertFalse($cek->invoke($perintah, 'lain_host', 'prod_a'));
    }

    public function test_pulihkan_butuh_tujuan_eksplisit(): void
    {
        $this->artisan('db:pulihkan', ['berkas' => 'x'])->expectsOutputToContain('Sebutkan tujuan')->assertExitCode(1);
    }

    public function test_pulihkan_penuh_ke_koneksi_lain_dan_bandingkan_baris(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Tujuan terpisah hanya tersedia di SQLite; bolak-balik MySQL ada di CadanganDbBolakBalikTest.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'uji');
        @unlink($tmp);
        $berkas = $tmp.'.sql.gz.enc';
        config(['database.connections.pulih' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        try {
            $this->artisan('db:cadangkan', ['--berkas' => $berkas])->assertExitCode(0);
            $this->assertSame([], $this->berkasDump(), '--berkas tidak boleh mengunggah');
            $this->assertNull(StatusCadangan::sukses(), '--berkas tidak boleh mengubah status');

            $this->artisan('db:pulihkan', ['berkas' => $berkas, '--koneksi' => 'pulih'])
                ->expectsOutputToContain('semua jumlah baris sama')->assertExitCode(0);

            // Tujuan sudah berisi tabel → harus --timpa.
            $this->artisan('db:pulihkan', ['berkas' => $berkas, '--koneksi' => 'pulih'])
                ->expectsOutputToContain('--timpa')->assertExitCode(1);
            $this->artisan('db:pulihkan', ['berkas' => $berkas, '--koneksi' => 'pulih', '--timpa' => true])
                ->assertExitCode(0);

            $a = DB::table('migrations')->count();
            $this->assertGreaterThan(0, $a);
            $this->assertSame($a, DB::connection('pulih')->table('migrations')->count());
        } finally {
            @unlink($berkas);
        }
    }

    public function test_pulihkan_dari_arsip_memeriksa_sha256(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Lihat test sebelumnya.');
        }
        config(['database.connections.pulih' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->artisan('db:cadangkan')->assertExitCode(0);
        $kunci = $this->berkasDump()[0];

        $this->artisan('db:pulihkan', ['berkas' => $kunci, '--koneksi' => 'pulih', '--dari-arsip' => true])
            ->expectsOutputToContain('sha256 cocok')->assertExitCode(0);

        // Rusak satu byte di bucket → ditolak.
        $disk = Storage::disk('arsip');
        $disk->put($kunci, $disk->get($kunci).'x');
        config(['database.connections.pulih2' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->artisan('db:pulihkan', ['berkas' => $kunci, '--koneksi' => 'pulih2', '--dari-arsip' => true])
            ->expectsOutputToContain('sha256')->assertExitCode(1);

        // Di luar cadangan/db/ ditolak.
        $this->artisan('db:pulihkan', ['berkas' => 'certificates/a.pdf', '--koneksi' => 'pulih2', '--dari-arsip' => true])
            ->assertExitCode(1);
    }

    /**
     * 10-13 Des 2026: produksi hanya mencatat "failed with exit code [255]" selama ~60 jam karena
     * keluaran jadwal dibuang ke /dev/null. Keluaran gagal kini dicatat ke log.
     */
    public function test_keluaran_jadwal_cadangan_yang_gagal_dicatat_ke_log(): void
    {
        $acara = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'db:cadangkan'))
            ->values();

        $this->assertCount(2, $acara);

        foreach ($acara as $e) {
            $this->assertNotSame('/dev/null', $e->output);
            file_put_contents($e->output, "PHP Fatal error:  Allowed memory size exhausted\n");

            Log::shouldReceive('error')->once()
                ->withArgs(fn ($pesan, $konteks) => $pesan === 'db:cadangkan gagal'
                    && str_contains($konteks['keluaran'], 'Allowed memory size exhausted'));

            $e->finish(app(), 255);
            @unlink($e->output);
        }
    }
}
