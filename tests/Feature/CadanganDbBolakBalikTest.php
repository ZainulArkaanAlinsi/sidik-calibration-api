<?php

namespace Tests\Feature;

use App\Services\Cadangan\PembuangSql;
use App\Services\Cadangan\PemulihSql;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Dump lalu pulihkan: jumlah baris dan NILAI harus sama, termasuk JSON,
 * decimal, NULL, unicode, kutip/backslash/baris baru, dan biner.
 *
 * Tanpa RefreshDatabase dan hanya menyentuh tabel `zz_cad_*` supaya jalan di
 * SQLite maupun gerbang MySQL (DDL di MySQL meng-commit transaksi, jadi tabel
 * uji dibuat dan dibuang sendiri). SQLite: tujuan = koneksi sqlite lain yang
 * masih kosong. MySQL: tabel dibuang dari koneksi yang sama lalu dipulihkan.
 */
class CadanganDbBolakBalikTest extends TestCase
{
    private const TABEL = ['zz_cad_a', 'zz_cad_b', 'zz_cad_c', 'zz_cad_kosong', 'zz_cad_d'];

    private string $gz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gz = tempnam(sys_get_temp_dir(), 'ujicad');
        $this->bersihkan();
        $this->buatTabel();
    }

    protected function tearDown(): void
    {
        $this->bersihkan();
        @unlink($this->gz);
        parent::tearDown();
    }

    private function bersihkan(): void
    {
        foreach (self::TABEL as $t) {
            Schema::dropIfExists($t);
        }
    }

    private function buatTabel(): void
    {
        Schema::create('zz_cad_a', function (Blueprint $t) {
            $t->id();
            $t->string('judul');
            $t->json('data')->nullable();
            $t->decimal('harga', 20, 8)->nullable();
            $t->text('catatan')->nullable();
            $t->binary('bita')->nullable();
            $t->boolean('aktif')->default(true);
            $t->double('nisbah')->nullable();
        });
        Schema::create('zz_cad_b', function (Blueprint $t) {
            $t->unsignedInteger('x');
            $t->unsignedInteger('y');
            $t->string('isi')->nullable();
            $t->primary(['x', 'y']);
        });
        Schema::create('zz_cad_c', function (Blueprint $t) {
            $t->string('kode', 40)->primary();
            $t->string('nama')->nullable();
        });
        // Tanpa PK, termasuk baris kembar persis: harus ikut semua, tak ada yang ganda/hilang.
        Schema::create('zz_cad_d', function (Blueprint $t) {
            $t->string('nama');
            $t->integer('nilai')->nullable();
        });
        $d = [['nama' => 'kembar', 'nilai' => 1], ['nama' => 'kembar', 'nilai' => 1], ['nama' => "o'k\\", 'nilai' => null]];
        for ($i = 0; $i < 1100; $i++) {
            $d[] = ['nama' => "d{$i}", 'nilai' => $i];
        }
        foreach (array_chunk($d, 200) as $c) {
            DB::table('zz_cad_d')->insert($c);
        }
        Schema::create('zz_cad_kosong', function (Blueprint $t) {
            $t->id();
        });

        $aneh = "O'Brien; DROP TABLE x; -- \\ garis\nbaris \"dua\"\r\n`tik` 日本語 – ñ 😀";
        $baris = [[
            'judul' => $aneh,
            'data' => '{"a":[1,2,{"b":null}],"u":"é 😀","q":"it\'s"}',
            'harga' => '12345.12345678',
            'catatan' => null,
            'bita' => "\x00\xff\xfe'\\\";\n\x01",
            'aktif' => false,
            'nisbah' => 0.1 + 0.2,
        ], [
            'judul' => '',
            'data' => null,
            'harga' => '-0.00000001',
            'catatan' => '',
            'bita' => null,
            'aktif' => true,
            'nisbah' => null,
        ]];
        // > 500 baris supaya jalur potongan (keyset) terpakai.
        for ($i = 0; $i < 1300; $i++) {
            $baris[] = ['judul' => "baris {$i} ünï", 'data' => '[]', 'harga' => (string) ($i / 8),
                'catatan' => str_repeat('x', $i % 50), 'bita' => null, 'aktif' => true, 'nisbah' => $i * 1.5];
        }
        foreach (array_chunk($baris, 200) as $c) {
            DB::table('zz_cad_a')->insert($c);
        }

        // PK majemuk → jalur OFFSET.
        $b = [];
        for ($i = 0; $i < 700; $i++) {
            $b[] = ['x' => intdiv($i, 7), 'y' => $i % 7, 'isi' => $i % 3 === 0 ? null : "n'{$i}"];
        }
        foreach (array_chunk($b, 200) as $c) {
            DB::table('zz_cad_b')->insert($c);
        }

        DB::table('zz_cad_c')->insert([
            ['kode' => 'A-1', 'nama' => 'satu'], ['kode' => 'a-2', 'nama' => null], ['kode' => 'Ü-3', 'nama' => 'tiga'],
        ]);
    }

    private function ambil(string $koneksi, string $tabel, array $urut): array
    {
        $q = DB::connection($koneksi)->table($tabel);
        foreach ($urut as $k) {
            $q->orderBy($k);
        }

        return $q->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_dump_dan_pulihkan_menghasilkan_baris_dan_nilai_sama(): void
    {
        $asal = config('database.default');
        $sebelum = [
            'zz_cad_a' => $this->ambil($asal, 'zz_cad_a', ['id']),
            'zz_cad_b' => $this->ambil($asal, 'zz_cad_b', ['x', 'y']),
            'zz_cad_c' => $this->ambil($asal, 'zz_cad_c', ['kode']),
            'zz_cad_kosong' => [],
            'zz_cad_d' => $this->ambil($asal, 'zz_cad_d', ['nama', 'nilai']),
        ];

        $hasil = (new PembuangSql)->buang($this->gz, [], self::TABEL);
        $this->assertSame(5, $hasil['tabel']);
        $this->assertSame(1103, $hasil['per_tabel']['zz_cad_d']);
        $this->assertSame(1302, $hasil['per_tabel']['zz_cad_a']);
        $this->assertSame(700, $hasil['per_tabel']['zz_cad_b']);
        $this->assertSame(0, $hasil['per_tabel']['zz_cad_kosong']);

        if (DB::connection()->getDriverName() === 'sqlite') {
            config(['database.connections.pulih' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            $tujuan = 'pulih';
        } else {
            $this->bersihkan();
            $tujuan = $asal;
        }

        $pemulih = new PemulihSql;
        $r = $pemulih->pulihkan($this->gz, $tujuan);
        $banding = $pemulih->bandingkan($tujuan, $r['diharapkan']);
        foreach ($banding as $t => $b) {
            $this->assertTrue($b['sama'], "jumlah baris {$t} berbeda");
        }

        $this->assertSame($sebelum['zz_cad_a'], $this->ambil($tujuan, 'zz_cad_a', ['id']));
        $this->assertSame($sebelum['zz_cad_b'], $this->ambil($tujuan, 'zz_cad_b', ['x', 'y']));
        $this->assertSame($sebelum['zz_cad_c'], $this->ambil($tujuan, 'zz_cad_c', ['kode']));
        $this->assertEquals($sebelum['zz_cad_d'], $this->ambil($tujuan, 'zz_cad_d', ['nama', 'nilai']));
        $this->assertSame(1103, DB::connection($tujuan)->table('zz_cad_d')->count());

        // Nilai-nilai yang rawan, diperiksa langsung.
        $satu = DB::connection($tujuan)->table('zz_cad_a')->where('id', $sebelum['zz_cad_a'][0]['id'])->first();
        $this->assertStringContainsString("O'Brien; DROP TABLE x; -- \\ garis\nbaris", $satu->judul);
        $this->assertStringContainsString('😀', $satu->judul);
        $this->assertSame("\x00\xff\xfe'\\\";\n\x01", is_resource($satu->bita) ? stream_get_contents($satu->bita) : $satu->bita);
        $this->assertNull($satu->catatan);
        $dua = DB::connection($tujuan)->table('zz_cad_a')->where('id', $sebelum['zz_cad_a'][1]['id'])->first();
        $this->assertSame('', $dua->judul);
        $this->assertSame('', $dua->catatan);
        $this->assertNull($dua->data);
        $this->assertEquals(-0.00000001, (float) $dua->harga);
        $this->assertSame((float) $sebelum['zz_cad_a'][0]['nisbah'], (float) $satu->nisbah);
        $this->assertEquals(['a' => [1, 2, ['b' => null]], 'u' => 'é 😀', 'q' => "it's"], json_decode($satu->data, true));
    }

    /**
     * 13 Des 2026: produksi gagal mencadangkan karena satu potongan 500 baris JSON besar dimuat
     * utuh ke memori PHP (`Allowed memory size of 134217728 bytes exhausted`). Baris harus
     * dibaca satu per satu: ~90 MB data lewat dengan sisa memori hanya ~48 MB.
     */
    public function test_baris_besar_dibuang_tanpa_memuat_satu_potongan_utuh_ke_memori(): void
    {
        Schema::dropIfExists('zz_cad_besar');
        Schema::create('zz_cad_besar', function (Blueprint $t) {
            $t->id();
            $t->longText('isi');
        });
        $batasLama = ini_get('memory_limit');

        try {
            $isi = str_repeat('{"x":"'.str_repeat('a', 1000).'"},', 300);
            for ($i = 0; $i < 300; $i++) {
                DB::table('zz_cad_besar')->insert(['isi' => $isi]);
            }
            unset($isi);
            gc_collect_cycles();

            ini_set('memory_limit', (string) (memory_get_usage(true) + 48 * 1024 * 1024));
            $hasil = (new PembuangSql)->buang($this->gz, [], ['zz_cad_besar']);
            ini_set('memory_limit', $batasLama);

            $this->assertSame(300, $hasil['per_tabel']['zz_cad_besar']);
            $this->assertGreaterThan(300 * 300_000, strlen((string) gzdecode((string) file_get_contents($this->gz))));
        } finally {
            ini_set('memory_limit', $batasLama);
            Schema::dropIfExists('zz_cad_besar');
        }
    }

    public function test_dump_terpotong_ditolak_saat_pulihkan(): void
    {
        (new PembuangSql)->buang($this->gz, [], ['zz_cad_c']);
        $isi = gzdecode(file_get_contents($this->gz));
        $potong = substr($isi, 0, strpos($isi, '-- akhir:'));
        file_put_contents($this->gz, gzencode($potong));

        config(['database.connections.pulih' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Cukup di SQLite: yang diuji penguraian dump.');
        }

        $this->expectExceptionMessage('terpotong');
        (new PemulihSql)->pulihkan($this->gz, 'pulih');
    }
}
