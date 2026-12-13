<?php

namespace Tests\Feature;

use App\Console\Commands\SiapkanHitungStudio;
use App\Models\Organization;
use App\Models\WorkbookMaster;
use App\Services\Studio\Hitung\ModelHitung;
use App\Services\Studio\Hitung\PenjalankanSiapkanHitung;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Support\MemoriContainer;
use App\Support\RingkasanSiapkanHitung;
use App\Support\SandiMasterEnv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * `studio:siapkan-hitung --hanya-usang`: penanda revisi bangun cache, pemilihan yang usang,
 * penghitung percobaan (penjaga loop crash), lewati bersandi tanpa sandi, dan field health.
 */
class StudioSiapkanHitungUsangTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private WorkbookMaster $wb;

    /** @var list<int> */
    private array $dipanggil = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        SumberModelHitung::lupakan();
        @unlink(RingkasanSiapkanHitung::path());
        $this->siapkanFolderUji();
        $lab = Organization::factory()->create();
        $this->artisan('studio:impor-workbook', ['--xlsm' => [$this->buatXlsxHitung()], '--organisasi' => (string) $lab->id, '--oleh' => $this->olehLab($lab)])
            ->expectsOutputToContain('baru 1')
            ->assertSuccessful();
        $this->wb = WorkbookMaster::query()->sole();
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        @unlink(RingkasanSiapkanHitung::path());
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    public function test_penanda_rev_ikut_larik_dan_cache_lama_tanpa_rev_tetap_terbaca(): void
    {
        [$model] = app(SumberModelHitung::class)->ambil($this->wb);
        $larik = $model->keLarik();

        $this->assertSame(ModelHitung::REVISI_BANGUN, $larik['rev']);
        $this->assertSame(ModelHitung::VERSI, $larik['versi'], 'VERSI tidak boleh naik (cache bersandi tak bisa dibangun ulang).');
        $this->assertFalse(ModelHitung::usang($larik));

        unset($larik['rev']);
        $this->assertTrue(ModelHitung::usang($larik));
        $this->assertTrue(ModelHitung::usang(['rev' => ModelHitung::REVISI_BANGUN - 1]));
        $lama = ModelHitung::dariLarik($larik);
        $this->assertNotNull($lama, 'cache lama tanpa rev harus tetap termuat');
        $this->assertSame($model->lembar, $lama->lembar);
    }

    public function test_status_cache_tidak_ada_usang_terkini_dan_penanda_ditulis_ulang(): void
    {
        $sumber = app(SumberModelHitung::class);
        $sha = $this->wb->sha256;
        $disk = Storage::disk('local');

        $this->assertSame(SumberModelHitung::CACHE_TERKINI, $sumber->statusCache($sha));
        $this->assertFalse($sumber->perluDibangun($this->wb));

        // Cache lama (tanpa penanda .rev, isi tanpa rev) = usang bila dibuka.
        $this->jadikanCacheLama();
        $this->assertSame(SumberModelHitung::CACHE_BELUM_PASTI, $sumber->statusCache($sha));
        $this->assertSame(SumberModelHitung::CACHE_USANG, $sumber->statusCache($sha, true));
        $this->assertTrue($sumber->perluDibangun($this->wb, true));
        $this->assertFalse($disk->exists(SumberModelHitung::jalurRev($sha)));

        // Cache baru tapi penanda hilang: dibuka -> terkini, penanda ditulis (cek berikutnya murah).
        app(SumberModelHitung::class)->simpan($sha, app(SumberModelHitung::class)->ambil($this->wb)[0]);
        $disk->delete(SumberModelHitung::jalurRev($sha));
        $this->assertSame(SumberModelHitung::CACHE_TERKINI, $sumber->statusCache($sha, true));
        $this->assertTrue($disk->exists(SumberModelHitung::jalurRev($sha)));

        $disk->delete(SumberModelHitung::jalur($sha));
        $this->assertSame(SumberModelHitung::CACHE_TIDAK_ADA, $sumber->statusCache($sha));
        $this->assertTrue($sumber->perluDibangun($this->wb));
    }

    public function test_hanya_usang_melewati_yang_terkini_dan_memproses_yang_usang(): void
    {
        $this->penjalanPalsu(0);

        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame([], $this->dipanggil, 'cache terkini tidak boleh memicu proses anak');
        $this->assertSame(['ada' => true, 'usang' => 0, 'siap' => 1, 'gagal' => 0], $this->cacah());

        $this->jadikanCacheLama();
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame([(int) $this->wb->id], $this->dipanggil);
        $this->assertSame(['ada' => true, 'usang' => 0, 'siap' => 1, 'gagal' => 0], $this->cacah());
        $this->assertFalse(Storage::disk('local')->exists(SumberModelHitung::jalurCoba($this->wb->sha256)), 'sukses menghapus penghitung');
    }

    public function test_penghitung_percobaan_melewati_workbook_setelah_dua_kali_gagal(): void
    {
        $this->penjalanPalsu(255);
        $this->jadikanCacheLama();
        $coba = SumberModelHitung::jalurCoba($this->wb->sha256);

        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame('1', trim((string) Storage::disk('local')->get($coba)));
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame('2', trim((string) Storage::disk('local')->get($coba)));
        $this->assertSame([(int) $this->wb->id, (int) $this->wb->id], $this->dipanggil);
        $this->assertSame(['ada' => true, 'usang' => 0, 'siap' => 0, 'gagal' => 1], $this->cacah());

        // Percobaan ke-3 tidak terjadi.
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->expectsOutputToContain('dilewati')->assertSuccessful();
        $this->assertCount(2, $this->dipanggil);
        $this->assertSame(1, $this->cacah()['gagal']);
    }

    public function test_alasan_gagal_dicatat_dan_dilaporkan_health_tanpa_pesan_bebas(): void
    {
        $this->jadikanCacheLama();
        $this->app->bind(PenjalankanSiapkanHitung::class, fn () => new class extends PenjalankanSiapkanHitung
        {
            public function jalankan(int $workbookId, ?callable $keLog = null): int
            {
                $keLog('PHP Fatal error:  Allowed memory size of 88080384 bytes exhausted at /app/rahasia/jalur.php:12');

                return 255;
            }
        });

        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame('memori', Storage::disk('local')->get(SumberModelHitung::jalurAlasan($this->wb->sha256)));
        $this->getJson('/api/health')->assertOk()->assertJsonPath('studio_hitung.gagal', 1)
            ->assertJsonPath('studio_hitung.alasan', ['memori' => 1]);

        // Run berikutnya melewati (sudah 2 percobaan) tapi alasannya tetap terbaca.
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->expectsOutputToContain('(memori)')->assertSuccessful();
        $this->getJson('/api/health')->assertJsonPath('studio_hitung.alasan', ['memori' => 1]);
        $this->assertStringNotContainsString('rahasia', json_encode($this->getJson('/api/health')->json('studio_hitung')));
    }

    public function test_alasan_gagal_diklasifikasi_dari_keluaran_anak(): void
    {
        $this->assertSame('berkas_rusak', SiapkanHitungStudio::alasanGagal(['#7: membangun', '#7: berkas_rusak'], 1));
        $this->assertSame('waktu', SiapkanHitungStudio::alasanGagal(['PHP Fatal error:  Maximum execution time of 30 seconds exceeded'], 255));
        $this->assertSame('memori', SiapkanHitungStudio::alasanGagal(['PHP Fatal error:  Out of memory (allocated 90177536) (tried to allocate 20480 bytes)'], 255));
        $this->assertSame('galat_runtimeexception', SiapkanHitungStudio::alasanGagal(['In Foo.php line 3:', '  [RuntimeException] isi /app/x'], 1));
        $this->assertSame('kode_keluar_137', SiapkanHitungStudio::alasanGagal([], 137));
        $this->assertSame('anak_tidak_jalan', SiapkanHitungStudio::alasanGagal([], -1));
    }

    public function test_penghitung_generasi_lama_tidak_memblokir_percobaan_baru(): void
    {
        $this->penjalanPalsu(0);
        $this->jadikanCacheLama();
        Storage::disk('local')->put(SumberModelHitung::FOLDER.'/.coba-'.$this->wb->sha256, '2');

        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame([(int) $this->wb->id], $this->dipanggil);
        $this->assertSame(['ada' => true, 'usang' => 0, 'siap' => 1, 'gagal' => 0], $this->cacah());
    }

    public function test_anak_mati_di_tengah_membuat_semua_anak_memakai_batas_bawah(): void
    {
        $dilihat = new \ArrayObject;
        $this->jadikanCacheLama();
        $this->app->singleton(PenjalankanSiapkanHitung::class, fn () => new class($dilihat) extends PenjalankanSiapkanHitung
        {
            public function __construct(private readonly \ArrayObject $dilihat) {}

            public function jalankan(int $workbookId, ?callable $keLog = null): int
            {
                $this->dilihat[] = $this->paksaBatasMb;
                $this->batasTerakhirMb = $this->paksaBatasMb ?? 174;

                return 0;
            }
        });

        // Run normal: tidak dipaksa.
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame([null], $dilihat->getArrayCopy());
        $this->getJson('/api/health')->assertJsonPath('studio_hitung.batas_anak_mb', 174);
        $this->assertFalse(Storage::disk('local')->exists(SumberModelHitung::jalurMatiTengah()));

        // Penghitung tanpa alasan = container mati di tengah anak sebelumnya.
        $this->jadikanCacheLama();
        Storage::disk('local')->put(SumberModelHitung::jalurCoba($this->wb->sha256), '1');
        $this->app->forgetInstance(PenjalankanSiapkanHitung::class);
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->expectsOutputToContain('mode aman')->assertSuccessful();
        $this->assertSame([null, MemoriContainer::BATAS_BAWAH_MB], $dilihat->getArrayCopy());
        $this->assertTrue(Storage::disk('local')->exists(SumberModelHitung::jalurMatiTengah()));
        $this->getJson('/api/health')->assertJsonPath('studio_hitung.batas_anak_mb', MemoriContainer::BATAS_BAWAH_MB);

        // Penandanya awet: boot berikutnya tetap aman walau penghitungnya sudah bersih.
        $this->jadikanCacheLama();
        $this->app->forgetInstance(PenjalankanSiapkanHitung::class);
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame([null, MemoriContainer::BATAS_BAWAH_MB, MemoriContainer::BATAS_BAWAH_MB], $dilihat->getArrayCopy());
    }

    public function test_langkah_entrypoint_rencana_mulai_catat_tutup_sama_dengan_loop_php(): void
    {
        $id = (int) $this->wb->id;
        $sha = $this->wb->sha256;
        $disk = Storage::disk('local');
        $berkas = tempnam(sys_get_temp_dir(), 'anak');
        $this->jadikanCacheLama();

        $this->artisan('studio:siapkan-hitung', ['--rencana' => true])->expectsOutput("BANGUN {$id}")->assertSuccessful();
        $this->assertSame(['ada' => true, 'usang' => 1, 'siap' => 0, 'gagal' => 0], $this->cacah());
        $this->assertFalse($disk->exists(SumberModelHitung::jalurCoba($sha)), 'rencana tidak menyentuh penghitung');

        // Percobaan 1 gagal memori: penghitung tetap, belum dihitung gagal.
        $this->artisan('studio:siapkan-hitung', ['--mulai' => (string) $id])->expectsOutput('BATAS auto')->assertSuccessful();
        $this->assertSame('1', $disk->get(SumberModelHitung::jalurCoba($sha)));
        file_put_contents($berkas, "batas memori anak: 140M\nPHP Fatal error:  Allowed memory size of 146800640 bytes exhausted\n");
        $this->artisan('studio:siapkan-hitung', ['--catat' => (string) $id, '--kode' => '255', '--keluaran' => $berkas])->assertSuccessful();
        $this->assertSame('memori', $disk->get(SumberModelHitung::jalurAlasan($sha)));
        $this->assertSame(['ada' => true, 'usang' => 1, 'siap' => 0, 'gagal' => 0], $this->cacah());

        // Percobaan 2 berhasil: penghitung & alasan dihapus, puncak dan batas terbaca di health.
        $this->artisan('studio:siapkan-hitung', ['--mulai' => (string) $id])->expectsOutput('BATAS auto')->assertSuccessful();
        file_put_contents($berkas, "batas memori anak: 174M\n#{$id}: siap — 3 rumus, 2 lembar, puncak 61 MB.\n");
        $this->artisan('studio:siapkan-hitung', ['--catat' => (string) $id, '--kode' => '0', '--keluaran' => $berkas])->assertSuccessful();
        $this->artisan('studio:siapkan-hitung', ['--tutup' => true])->expectsOutputToContain('siap 1')->assertSuccessful();
        @unlink($berkas);

        $this->assertFalse($disk->exists(SumberModelHitung::jalurCoba($sha)));
        $this->assertFalse($disk->exists(SumberModelHitung::jalurAlasan($sha)));
        $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('studio_hitung.siap', 1)
            ->assertJsonPath('studio_hitung.usang', 0)
            ->assertJsonPath('studio_hitung.selesai', true)
            ->assertJsonPath('studio_hitung.batas_anak_mb', 174)
            ->assertJsonPath('studio_hitung.puncak_anak_mb', 61);
    }

    public function test_langkah_mulai_mencetak_batas_bawah_di_mode_aman(): void
    {
        $this->jadikanCacheLama();
        Storage::disk('local')->put(SumberModelHitung::jalurMatiTengah(), '1');

        $this->artisan('studio:siapkan-hitung', ['--mulai' => (string) $this->wb->id])
            ->expectsOutput('BATAS '.MemoriContainer::BATAS_BAWAH_MB)->assertSuccessful();
    }

    public function test_batas_auto_diukur_anak_dari_cgroup(): void
    {
        $akar = sys_get_temp_dir().'/cgroup-fitur-'.bin2hex(random_bytes(4));
        mkdir($akar);
        file_put_contents($akar.'/memory.max', (string) (512 * 1024 * 1024));
        file_put_contents($akar.'/memory.current', (string) (240 * 1024 * 1024));
        $this->app->instance(MemoriContainer::class, new MemoriContainer($akar));

        $this->assertSame('144M', SiapkanHitungStudio::batasAnak('auto'));
        $this->assertSame(SiapkanHitungStudio::BATAS_MEMORI_BOOT, SiapkanHitungStudio::batasAnak('otomatis'));
        @unlink($akar.'/memory.max');
        @unlink($akar.'/memory.current');
        @rmdir($akar);
    }

    public function test_puncak_dan_batas_dibaca_dari_keluaran_anak(): void
    {
        $this->assertSame(61, SiapkanHitungStudio::puncakMb(['#7: membangun', '#7: siap — 3 rumus, 2 lembar, puncak 61 MB.']));
        $this->assertNull(SiapkanHitungStudio::puncakMb(['#7: siap — 3 rumus, 2 lembar.']));
        $this->assertSame(174, SiapkanHitungStudio::batasDariKeluaran(['batas memori anak: 174M', 'x']));
        $this->assertNull(SiapkanHitungStudio::batasDariKeluaran(['batas memori anak: -1']));
    }

    public function test_penghitung_ditulis_sebelum_anak_jalan(): void
    {
        $sha = $this->wb->sha256;
        $dilihat = new \ArrayObject;
        $this->jadikanCacheLama();
        $this->app->bind(PenjalankanSiapkanHitung::class, fn () => new class(function () use ($sha, $dilihat): void {
            $dilihat['coba'] = trim((string) Storage::disk('local')->get(SumberModelHitung::jalurCoba($sha)));
        }) extends PenjalankanSiapkanHitung
        {

            public function __construct(private readonly \Closure $cek) {}

            public function jalankan(int $workbookId, ?callable $keLog = null): int
            {
                ($this->cek)();

                return 255;
            }
        });

        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])->assertSuccessful();
        $this->assertSame('1', $dilihat['coba'] ?? null, 'OOM kill di tengah anak harus tetap meninggalkan jejak percobaan');
    }

    public function test_anak_satu_workbook_membangun_yang_usang_dan_melapor_terkini(): void
    {
        $this->jadikanCacheLama();
        $this->artisan('studio:siapkan-hitung', ['workbook' => [(string) $this->wb->id], '--proses-satu' => true])->assertExitCode(0);
        $this->assertSame(SumberModelHitung::CACHE_TERKINI, app(SumberModelHitung::class)->statusCache($this->wb->sha256));

        $this->artisan('studio:siapkan-hitung', ['workbook' => [(string) $this->wb->id], '--proses-satu' => true])->assertExitCode(3);
    }

    public function test_workbook_bersandi_tanpa_sandi_dilewati_tanpa_percobaan_dan_tanpa_cetak_sandi(): void
    {
        Storage::fake('local');
        WorkbookMaster::query()->delete();
        putenv('SIDIK_MASTER_SANDI='.self::SANDI_UJI);

        try {
            $lab = Organization::query()->first();
            $this->artisan('studio:impor-workbook', ['--xlsm' => [$this->buatXlsm()], '--organisasi' => (string) $lab->id, '--oleh' => $this->olehLab($lab)])
                ->expectsOutputToContain('baru 1')
                ->assertSuccessful();
        } finally {
            putenv('SIDIK_MASTER_SANDI');
        }

        $bersandi = WorkbookMaster::query()->sole();
        $this->assertTrue(SumberModelHitung::berkasBersandi($bersandi));
        $disk = Storage::disk('local');
        $disk->delete(SumberModelHitung::jalur($bersandi->sha256));
        $disk->delete(SumberModelHitung::jalurRev($bersandi->sha256));

        // Anak: tanpa env sandi -> kode 4, tidak ada cache baru, tidak ada sandi di keluaran.
        $this->assertNull(SandiMasterEnv::baca());
        $this->artisan('studio:siapkan-hitung', ['workbook' => [(string) $bersandi->id], '--proses-satu' => true])
            ->doesntExpectOutputToContain(self::SANDI_UJI)
            ->assertExitCode(4);
        $this->assertFalse($disk->exists(SumberModelHitung::jalur($bersandi->sha256)));

        // Induk: cache tidak ada (pasti usang) + tanpa sandi -> tidak memicu anak, tidak ada percobaan dicatat.
        $this->penjalanPalsu(0);
        $this->artisan('studio:siapkan-hitung', ['--hanya-usang' => true])
            ->expectsOutputToContain('sandi master tidak tersedia')
            ->doesntExpectOutputToContain(self::SANDI_UJI)
            ->assertSuccessful();
        $this->assertSame([], $this->dipanggil);
        $this->assertFalse($disk->exists(SumberModelHitung::jalurCoba($bersandi->sha256)));
        $this->assertSame(['ada' => true, 'usang' => 1, 'siap' => 0, 'gagal' => 0], $this->cacah());
    }

    public function test_health_melaporkan_cacah_tanpa_rahasia_atau_nama(): void
    {
        $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('studio_hitung.ada', false)
            ->assertJsonPath('studio_hitung.usang', null);

        RingkasanSiapkanHitung::tulis(['usang' => 2, 'siap' => 5, 'gagal' => 1], true);
        $res = $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('studio_hitung.ada', true)
            ->assertJsonPath('studio_hitung.usang', 2)
            ->assertJsonPath('studio_hitung.siap', 5)
            ->assertJsonPath('studio_hitung.gagal', 1)
            ->assertJsonPath('studio_hitung.selesai', true);
        $this->assertSame(['ada', 'usang', 'siap', 'gagal', 'selesai', 'diperbarui'], array_keys($res->json('studio_hitung')));
    }

    public function test_batas_memori_mode_boot_di_bawah_jatah_container(): void
    {
        $byte = (int) SiapkanHitungStudio::BATAS_MEMORI_BOOT * 1024 * 1024;
        $this->assertGreaterThan(0, $byte);
        $this->assertLessThanOrEqual(256 * 1024 * 1024, $byte);
    }

    /** @return array{ada: bool, usang: int|null, siap: int|null, gagal: int|null} */
    private function cacah(): array
    {
        $h = RingkasanSiapkanHitung::untukHealth();

        return ['ada' => $h['ada'], 'usang' => $h['usang'], 'siap' => $h['siap'], 'gagal' => $h['gagal']];
    }

    /** Ganti proses anak dengan pencatat yang mengembalikan `$kode`. */
    private function penjalanPalsu(int $kode): void
    {
        $uji = $this;
        $this->app->bind(PenjalankanSiapkanHitung::class, fn () => new class($uji, $kode) extends PenjalankanSiapkanHitung
        {
            public function __construct(private readonly StudioSiapkanHitungUsangTest $uji, private readonly int $kode) {}

            public function jalankan(int $workbookId, ?callable $keLog = null): int
            {
                $this->uji->catat($workbookId);

                return $this->kode;
            }
        });
    }

    public function catat(int $id): void
    {
        $this->dipanggil[] = $id;
    }

    /** Ubah cache jadi bentuk SEBELUM penanda: isi tanpa `rev`, tanpa berkas `.rev`. */
    private function jadikanCacheLama(): void
    {
        $sha = $this->wb->sha256;
        $disk = Storage::disk('local');
        $muatan = unserialize(gzinflate(Crypt::decryptString((string) $disk->get(SumberModelHitung::jalur($sha)))), ['allowed_classes' => false]);
        unset($muatan['model']['rev']);
        $disk->put(SumberModelHitung::jalur($sha), Crypt::encryptString((string) gzdeflate(serialize($muatan), 6)));
        $disk->delete(SumberModelHitung::jalurRev($sha));
        SumberModelHitung::lupakan();
    }
}
