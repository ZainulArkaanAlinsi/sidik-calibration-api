<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WorksheetExtractionLog;
use App\Services\Visual\PembacaLembarGemini;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/**
 * `POST /api/v1/pindai-lembar` — foto lembar tulisan tangan dibaca Gemini lewat server.
 *
 * Gemini SELALU di-fake (`Http::fake`): tes ini tidak memanggil layanan sungguhan dan tidak
 * membuktikan apa pun tentang akurasi baca tulisan tangan (belum terukur: butuh foto nyata
 * berlabel manusia). Yang dibuktikan: bentuk permintaan ke Gemini, pemetaan kontrak (kosong /
 * coretan / ragu), gerbang kunci, galat 502, validasi berkas, izin peran, dan foto yang tidak
 * tersimpan.
 */
class PindaiLembarGeminiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pindai-lembar';

    private const KUNCI = 'kunci-uji-rahasia-123';

    private User $teknisi;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.api_key' => self::KUNCI,
            'services.gemini.pindai_model' => 'gemini-3.6-flash',
            // Mode banyak panggilan (1-pass dimatikan): berkas ini menguji jalur semantik/baca ulang/baca ganda lama.
            'services.gemini.pindai_satu_pass' => false,
            'services.gemini.base_url' => 'https://generativelanguage.googleapis.com',
            'services.gemini.pindai_timeout' => 30,
            'services.gemini.kuota_harian' => 150,
            'services.gemini.pindai_thinking' => 'minimal',
            'services.gemini.pindai_maks_token' => 8192,
            // Tes jalur dasar memakai satu panggilan; baca ganda diuji tersendiri di bawah.
            'services.gemini.baca_ganda' => false,
            // Lapisan semantik (kunci tambahan) diuji di PindaiLembarSemantikTest; kontrak lama diuji tanpanya.
            'services.gemini.pindai_semantik' => false,
        ]);
        Cache::flush();

        $org = Organization::factory()->create();
        $this->teknisi = User::factory()->create(['role' => User::ROLE_TEKNISI, 'organization_id' => $org->id]);
    }

    /** Jawaban RINGKAS model (kunci satu huruf, sel = kode string). */
    private function isiModel(): array
    {
        return [
            'a' => 'pH Meter',
            't' => 'LK-PH rev 2',
            'i' => [
                ['No. Seri', ' SN-0012 '],
                ['Tanggal', ''],
                ['Teknisi', '~Budi'],
                ['', 'tanpa label'],
            ],
            'tb' => [[
                'j' => 'Pembacaan',
                'k' => ['Titik', 'Bacaan 1', 'Bacaan 2', 'Bacaan 3'],
                'b' => [
                    ['4,01', 'x>4.02', '', 'x>'],
                    ['~', '~7,0', '~x>10,5', 'l0,O1'],
                    // Bentuk asing dari model: null, angka JSON, objek -> tidak terbaca (ragu), bukan kosong.
                    [null, 10.0, ['x' => 1]],
                ],
            ]],
        ];
    }

    /** @param  array<string, mixed>|null  $isi */
    private function balasanGemini(?array $isi = null, string $finish = 'STOP'): array
    {
        return [
            'candidates' => [[
                'content' => ['role' => 'model', 'parts' => [['text' => json_encode($isi ?? $this->isiModel())]]],
                'finishReason' => $finish,
            ]],
            'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 340, 'thoughtsTokenCount' => 60, 'totalTokenCount' => 1600],
        ];
    }

    /** Tiap foto bawaan BEDA isinya (ukuran beda), supaya cache hasil per sha256 tidak ikut campur. */
    private int $nomorFoto = 0;

    private function foto(): UploadedFile
    {
        return UploadedFile::fake()->image('lembar.jpg', 800 + ++$this->nomorFoto, 1100);
    }

    private function kirim(?User $user = null, array $payload = []): TestResponse
    {
        return $this->actingAs(($user ?? $this->teknisi)->fresh())->post(self::URL, array_merge([
            'foto' => $this->foto(),
        ], $payload), ['Accept' => 'application/json']);
    }

    public function test_sukses_bentuk_kontrak_dan_permintaan_ke_gemini_benar(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        $res = $this->kirim(payload: ['petunjuk_alat' => 'pH Meter'])->assertOk();

        $res->assertJsonStructure(['data' => [
            'nama_alat', 'judul',
            'identitas' => [['label', 'nilai', 'ragu']],
            'tabel' => [['judul', 'kolom', 'baris']],
            'model', 'durasi_ms', 'token_masuk', 'token_keluar',
        ]]);
        $this->assertSame(1200, $res->json('data.token_masuk'));
        // Token berpikir ditagih sebagai keluaran: 340 + 60.
        $this->assertSame(400, $res->json('data.token_keluar'));
        $this->assertSame('pH Meter', $res->json('data.nama_alat'));
        $this->assertSame('gemini-3.6-flash', $res->json('data.model'));
        $this->assertIsInt($res->json('data.durasi_ms'));
        // Identitas: spasi ujung dibuang, string kosong = null, baris tanpa label dibuang.
        $this->assertSame([
            ['label' => 'No. Seri', 'nilai' => 'SN-0012', 'ragu' => false],
            ['label' => 'Tanggal', 'nilai' => null, 'ragu' => false],
            ['label' => 'Teknisi', 'nilai' => 'Budi', 'ragu' => true],
        ], $res->json('data.identitas'));
        $this->assertSame('LK-PH rev 2', $res->json('data.judul'));
        $this->assertSame(['Titik', 'Bacaan 1', 'Bacaan 2', 'Bacaan 3'], $res->json('data.tabel.0.kolom'));

        Http::assertSentCount(1);
        Http::assertSent(function (PermintaanHttp $r): bool {
            $body = $r->data();

            return str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/v1beta/models/gemini-3.6-flash:generateContent')
                // Kunci lewat header, BUKAN query string.
                && $r->header('x-goog-api-key')[0] === self::KUNCI
                && ! str_contains($r->url(), self::KUNCI)
                && $body['contents'][0]['parts'][0]['inline_data']['mime_type'] === 'image/jpeg'
                && base64_decode($body['contents'][0]['parts'][0]['inline_data']['data'], true) !== false
                && str_contains($body['contents'][0]['parts'][1]['text'], 'pH Meter')
                && $body['generationConfig']['responseMimeType'] === 'application/json'
                && $body['generationConfig']['responseJsonSchema'] === PembacaLembarGemini::skema()
                && $body['generationConfig']['thinkingConfig'] === ['thinkingLevel' => 'minimal']
                && $body['generationConfig']['maxOutputTokens'] === 8192
                && ! isset($body['generationConfig']['temperature']);
        });
    }

    public function test_pemetaan_sel_kosong_coretan_dan_ragu(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        $baris = $this->kirim()->assertOk()->json('data.tabel.0.baris');

        $this->assertSame([
            // Teks apa adanya: koma tetap koma.
            ['teks' => '4,01', 'kosong' => false, 'dicoret' => false, 'ragu' => false],
            ['teks' => '4.02', 'kosong' => false, 'dicoret' => true, 'ragu' => false],
            ['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => false],
            ['teks' => null, 'kosong' => false, 'dicoret' => true, 'ragu' => false],
        ], $baris[0]);
        $this->assertSame([
            ['teks' => null, 'kosong' => false, 'dicoret' => false, 'ragu' => true],
            ['teks' => '7,0', 'kosong' => false, 'dicoret' => false, 'ragu' => true],
            ['teks' => '10,5', 'kosong' => false, 'dicoret' => true, 'ragu' => true],
            // Huruf tidak diganti jadi digit.
            ['teks' => 'l0,O1', 'kosong' => false, 'dicoret' => false, 'ragu' => false],
        ], $baris[1]);
        $tidakTerbaca = ['teks' => null, 'kosong' => false, 'dicoret' => false, 'ragu' => true];
        $this->assertSame([$tidakTerbaca, $tidakTerbaca, $tidakTerbaca], $baris[2]);
    }

    /**
     * Invarian kontrak untuk kode sel acak: sel kosong selalu teks null; sel tanpa teks yang
     * tidak kosong dan tidak dicoret selalu ragu; teks yang keluar selalu substring kode aslinya
     * (tidak ada karakter yang dikarang atau diganti).
     */
    public function test_invarian_ekspansi_sel_untuk_kode_acak(): void
    {
        mt_srand(20261204);
        $potongan = ['', ' ', '~', 'x>', 'x', '>', '4', ',', '.', '0', 'O', 'l', '-', '~x>'];
        for ($i = 0; $i < 2000; $i++) {
            $kode = '';
            for ($n = mt_rand(0, 6); $n > 0; $n--) {
                $kode .= $potongan[mt_rand(0, count($potongan) - 1)];
            }
            $sel = PembacaLembarGemini::sel($kode);

            $this->assertSame(['teks', 'kosong', 'dicoret', 'ragu'], array_keys($sel), $kode);
            if ($sel['kosong']) {
                $this->assertNull($sel['teks'], $kode);
                $this->assertSame('', trim($kode), $kode);
            }
            if ($sel['teks'] === null && ! $sel['kosong'] && ! $sel['dicoret']) {
                $this->assertTrue($sel['ragu'], $kode);
            }
            if ($sel['teks'] !== null) {
                // Penanda tidak pernah lolos ke teks.
                $this->assertStringNotContainsString('~', $sel['teks'], $kode);
                $this->assertStringNotContainsString('x>', $sel['teks'], $kode);
            }
            if (! $sel['ragu'] && ! $sel['dicoret'] && ! $sel['kosong']) {
                // Nilai yang tampak yakin dan bersih = kode aslinya persis (selain spasi ujung).
                $this->assertSame(trim($kode), $sel['teks'], $kode);
            }
        }
    }

    public function test_penanda_urutan_apa_pun_dan_sisa_penanda_berarti_ragu(): void
    {
        $sel = fn (string $k): array => PembacaLembarGemini::sel($k);
        $dicoretRagu = ['teks' => '4,02', 'kosong' => false, 'dicoret' => true, 'ragu' => true];

        $this->assertSame($dicoretRagu, $sel('~x>4,02'));
        $this->assertSame($dicoretRagu, $sel('x>~4,02'));
        $this->assertSame($dicoretRagu, $sel('x> ~ 4,02'));
        $this->assertSame(['teks' => null, 'kosong' => false, 'dicoret' => true, 'ragu' => true], $sel('x>~'));
        // Penanda tersisa di tengah/akhir: dibuang dari teks, ragu.
        $this->assertSame(['teks' => '4,01', 'kosong' => false, 'dicoret' => false, 'ragu' => true], $sel('4~,01'));
        $this->assertSame(['teks' => '45', 'kosong' => false, 'dicoret' => false, 'ragu' => true], $sel('4x>5'));
        $this->assertSame(['teks' => '4,02', 'kosong' => false, 'dicoret' => true, 'ragu' => true], $sel('x>4,02~'));
        // Buang berulang: `x~>1` -> `x>1` -> `1`.
        $this->assertSame(['teks' => '1', 'kosong' => false, 'dicoret' => false, 'ragu' => true], $sel('x~>1'));

        $identitas = PembacaLembarGemini::rapikan(['i' => [
            ['Seri', 'x>SN-2'],
            ['Tanggal', 'x>'],
            ['Teknisi', 'x>~Budi'],
            ['Ruang', '~x>R1'],
            ['Catatan', 'A~B'],
            ['PT', 'PT Uji'],
        ]])['identitas'];
        $this->assertSame([
            ['label' => 'Seri', 'nilai' => 'SN-2', 'ragu' => true],
            ['label' => 'Tanggal', 'nilai' => null, 'ragu' => true],
            ['label' => 'Teknisi', 'nilai' => 'Budi', 'ragu' => true],
            ['label' => 'Ruang', 'nilai' => 'R1', 'ragu' => true],
            ['label' => 'Catatan', 'nilai' => 'AB', 'ragu' => true],
            ['label' => 'PT', 'nilai' => 'PT Uji', 'ragu' => false],
        ], $identitas);
    }

    public function test_kotak_centang_dilaporkan_hanya_bila_ada_dan_tanda_lain_tidak_pernah_centang(): void
    {
        // Tanpa kotak: kunci `centang` tidak muncul (kontrak lama utuh).
        $this->assertArrayNotHasKey('centang', PembacaLembarGemini::rapikan(['i' => [], 'tb' => []]));

        $d = PembacaLembarGemini::rapikan(['c' => [
            ['1. Filter Std. Holmium', 'v'],
            ['2. Filter Std. Didynium', ''],
            ['3. Filter Std. Linearity', '~'],
            ['TH-2', 'ya'],
            ['', 'v'],
        ], 'i' => [], 'tb' => []]);

        $this->assertSame([
            ['label' => '1. Filter Std. Holmium', 'dicentang' => true, 'ragu' => false],
            ['label' => '2. Filter Std. Didynium', 'dicentang' => false, 'ragu' => false],
            ['label' => '3. Filter Std. Linearity', 'dicentang' => null, 'ragu' => true],
            ['label' => 'TH-2', 'dicentang' => null, 'ragu' => true],
        ], $d['centang']);
        $this->assertArrayHasKey('c', PembacaLembarGemini::skema()['properties']);
        $this->assertContains('c', PembacaLembarGemini::skema()['required']);
    }

    public function test_dua_bacaan_beda_pendapat_soal_centang_tidak_pernah_mencentang(): void
    {
        $a = PembacaLembarGemini::rapikan(['c' => [['Std A', 'v'], ['Std B', 'v'], ['Std C', '']], 'i' => [], 'tb' => []]);
        $b = PembacaLembarGemini::rapikan(['c' => [['Std A', 'v'], ['Std B', ''], ['Std C', '']], 'i' => [], 'tb' => []]);
        $g = PembacaLembarGemini::gabung($a, $b);

        $this->assertSame(['label' => 'Std A', 'dicentang' => true, 'ragu' => false], $g['centang'][0]);
        $this->assertSame(['label' => 'Std B', 'dicentang' => null, 'ragu' => true], $g['centang'][1]);
        $this->assertSame(['label' => 'Std C', 'dicentang' => false, 'ragu' => false], $g['centang'][2]);
        // Satu bacaan saja (tanpa pembanding): centang yang ada ditandai ragu.
        $satu = PembacaLembarGemini::tandaiRaguSemua($a);
        $this->assertTrue($satu['centang'][0]['ragu']);
        $this->assertFalse($satu['centang'][2]['ragu']);
    }

    public function test_cache_gagal_menambah_hitungan_dianggap_kuota_habis(): void
    {
        config(['services.gemini.kuota_harian' => 5]);
        Cache::shouldReceive('add')->andReturn(true);
        Cache::shouldReceive('increment')->once()->andReturn(false);

        $this->assertFalse(app(PembacaLembarGemini::class)->ambilJatahHarian());
    }

    public function test_slot_paralel_penuh_langsung_503_tanpa_gemini_dan_tanpa_memotong_kuota(): void
    {
        config(['services.gemini.maks_paralel' => 2, 'services.gemini.kuota_harian' => 1]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $ttl = app(PembacaLembarGemini::class)->ttlSlot();
        // TTL lock >= batas waktu + 5 (di sini dua percobaan + jeda + koneksi + cadangan).
        $this->assertGreaterThanOrEqual(30 + 5, $ttl);

        // Dua panggilan lain sedang berjalan (dipegang pemilik lain).
        $a = Cache::lock('pindai-lembar-gemini:slot:0', $ttl);
        $b = Cache::lock('pindai-lembar-gemini:slot:1', $ttl);
        $this->assertTrue($a->get());
        $this->assertTrue($b->get());

        $mulai = microtime(true);
        $this->kirim()->assertStatus(503)->assertJsonPath('kode', 'pembaca_awan_tidak_aktif');
        // Tidak menunggu slot.
        $this->assertLessThan(5, microtime(true) - $mulai);
        Http::assertNothingSent();
        $this->assertSame('slot_penuh', WorksheetExtractionLog::query()->latest('id')->value('status'));

        // Satu slot lepas: panggilan berikutnya jalan, dan kuota (1) belum terpotong oleh yang ditolak.
        $a->release();
        $this->kirim()->assertOk();
        Http::assertSentCount(1);
        $b->release();
    }

    public function test_slot_dilepas_sesudah_sukses_dan_sesudah_gagal(): void
    {
        config(['services.gemini.maks_paralel' => 1]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->balasanGemini())
            ->push(['error' => ['message' => 'bad']], 400)
            ->push($this->balasanGemini()),
        ]);

        $this->kirim()->assertOk();
        $this->kirim()->assertStatus(502);
        // Satu slot saja: kalau yang gagal tidak melepasnya, ini 503.
        $this->kirim()->assertOk();

        $lock = Cache::lock('pindai-lembar-gemini:slot:0', 10);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_foto_sama_tidak_dibayar_dua_kali(): void
    {
        config(['services.gemini.kuota_harian' => 1]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        // Simpan objeknya: berkas fake hidup selama objeknya hidup.
        $asli = $this->foto();
        $isi = (string) file_get_contents($asli->getRealPath());
        $foto = fn (): UploadedFile => UploadedFile::fake()->createWithContent('lembar.jpg', $isi);

        $pertama = $this->kirim(payload: ['foto' => $foto()])->assertOk();
        $kedua = $this->kirim(payload: ['foto' => $foto()])->assertOk();

        // Gemini sekali, kuota (1) tidak terpotong oleh hit cache, isi jawaban sama.
        Http::assertSentCount(1);
        $this->assertSame($pertama->json('data.tabel'), $kedua->json('data.tabel'));
        $this->assertSame(1200, $pertama->json('data.token_masuk'));
        $this->assertSame(0, $kedua->json('data.token_masuk'));
        $this->assertSame(0, $kedua->json('data.token_keluar'));
        $this->assertSame(['sukses', 'cache'], WorksheetExtractionLog::query()->orderBy('id')->pluck('status')->all());

        // Petunjuk lain = prompt lain = bukan hit; kuota 1 sudah terpakai -> 503.
        $this->kirim(payload: ['foto' => $foto(), 'petunjuk_alat' => 'Termometer'])->assertStatus(503);

        // Model lain = bukan hit.
        config(['services.gemini.pindai_model' => 'gemini-3.5-flash-lite', 'services.gemini.kuota_harian' => 5]);
        $this->kirim(payload: ['foto' => $foto()])->assertOk();
        Http::assertSentCount(2);

        // Yang tersimpan hanya JSON hasil, bukan foto.
        $kunci = app(PembacaLembarGemini::class)->kunciHasil($isi, null);
        $tersimpan = Cache::get($kunci);
        $this->assertSame(['data', 'model'], array_keys($tersimpan));
        $this->assertStringNotContainsString(base64_encode($isi), json_encode($tersimpan));
        $this->assertStringNotContainsString($isi, json_encode($tersimpan));

        // Kedaluwarsa 30 menit.
        $this->travel(31)->minutes();
        $this->assertNull(app(PembacaLembarGemini::class)->hasilTersimpan($kunci));
    }

    /** @param  list<list<string>>  $baris */
    private function balasanTabel(array $baris, array $identitas = [['Seri', 'SN-1']], string $alat = 'UV-Vis'): array
    {
        return $this->balasanGemini(['a' => $alat, 't' => 'LK', 'i' => $identitas, 'tb' => [['j' => '', 'k' => ['A', 'B'], 'b' => $baris]]]);
    }

    private function fakeDuaRun(mixed $run1, mixed $run2): void
    {
        $urutan = [$run1, $run2];
        $ke = 0;
        Http::fake(function () use (&$urutan, &$ke) {
            $r = $urutan[$ke++ % 2];
            if ($r instanceof \Throwable) {
                throw $r;
            }

            return Http::response($r[0], $r[1]);
        });
    }

    public function test_baca_ganda_sama_tidak_ragu_dan_dua_panggilan_paralel(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $b = $this->balasanTabel([['0.0', '1,5'], ['', 'x>2']]);
        $this->fakeDuaRun([$b, 200], [$b, 200]);

        $res = $this->kirim()->assertOk();

        Http::assertSentCount(2);
        $this->assertSame([
            [['teks' => '0.0', 'kosong' => false, 'dicoret' => false, 'ragu' => false], ['teks' => '1,5', 'kosong' => false, 'dicoret' => false, 'ragu' => false]],
            [['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => false], ['teks' => '2', 'kosong' => false, 'dicoret' => true, 'ragu' => false]],
        ], $res->json('data.tabel.0.baris'));
        $this->assertSame([['label' => 'Seri', 'nilai' => 'SN-1', 'ragu' => false]], $res->json('data.identitas'));
        // Token dijumlah dari dua panggilan: (1200, 340+60) x 2.
        $this->assertSame(2400, $res->json('data.token_masuk'));
        $this->assertSame(800, $res->json('data.token_keluar'));
        // Kuota dihitung per PANGGILAN HTTP ke Gemini (dua run = dua jatah), bukan per foto.
        $this->assertSame(2, Cache::get('pindai-lembar-gemini:kuota:'.now()->format('Y-m-d')));
    }

    public function test_baca_ganda_beda_jadi_ragu_teks_dari_run_1(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $this->fakeDuaRun(
            [$this->balasanTabel([['0.0', ''], ['7', 'x>2']], [['Seri', 'SN-1'], ['Tgl', '']], 'UV-Vis'), 200],
            [$this->balasanTabel([['6.0', '3'], ['7', '2']], [['Seri', 'SN-7'], ['Tgl', '1/12']], 'UV Vis'), 200],
        );

        $res = $this->kirim()->assertOk();

        $this->assertSame([
            // Beda teks: run 1, ragu (kasus nyata c064: 0.0 vs 6.0).
            [['teks' => '0.0', 'kosong' => false, 'dicoret' => false, 'ragu' => true],
                // Satu kosong, satu berisi: null, ragu.
                ['teks' => null, 'kosong' => false, 'dicoret' => false, 'ragu' => true]],
            [['teks' => '7', 'kosong' => false, 'dicoret' => false, 'ragu' => false],
                // Coretan hanya terlihat di satu run: ragu.
                ['teks' => '2', 'kosong' => false, 'dicoret' => true, 'ragu' => true]],
        ], $res->json('data.tabel.0.baris'));
        $this->assertSame([
            ['label' => 'Seri', 'nilai' => 'SN-1', 'ragu' => true],
            ['label' => 'Tgl', 'nilai' => null, 'ragu' => true],
        ], $res->json('data.identitas'));
        $this->assertSame('UV-Vis', $res->json('data.nama_alat'));
    }

    public function test_baca_ganda_struktur_beda_pakai_run_1_dan_sel_tanpa_pasangan_ragu(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $this->fakeDuaRun(
            [$this->balasanTabel([['1', '2'], ['3', ''], ['5', '6']], [['Seri', 'A'], ['Seri', 'B']]), 200],
            [$this->balasanTabel([['1'], ['3', '']], [['Seri', 'A']]), 200],
        );

        $res = $this->kirim()->assertOk();
        $baris = $res->json('data.tabel.0.baris');

        $this->assertCount(3, $baris);
        $this->assertFalse($baris[0][0]['ragu']);
        // Kolom tanpa pasangan.
        $this->assertSame(['teks' => '2', 'kosong' => false, 'dicoret' => false, 'ragu' => true], $baris[0][1]);
        $this->assertFalse($baris[1][0]['ragu']);
        $this->assertSame(['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => false], $baris[1][1]);
        // Baris tanpa pasangan: semua ragu, isi tetap run 1 (tidak dikarang).
        $this->assertSame([
            ['teks' => '5', 'kosong' => false, 'dicoret' => false, 'ragu' => true],
            ['teks' => '6', 'kosong' => false, 'dicoret' => false, 'ragu' => true],
        ], $baris[2]);
        // Label kembar: dipasangkan per urutan kemunculan; kemunculan kedua tanpa pasangan = ragu.
        $this->assertSame([
            ['label' => 'Seri', 'nilai' => 'A', 'ragu' => false],
            ['label' => 'Seri', 'nilai' => 'B', 'ragu' => true],
        ], $res->json('data.identitas'));

        // Tabel tanpa pasangan sama sekali.
        $gabung = PembacaLembarGemini::gabung(
            ['nama_alat' => null, 'judul' => null, 'identitas' => [], 'tabel' => [['judul' => null, 'kolom' => [], 'baris' => [[PembacaLembarGemini::sel('')]]]]],
            ['nama_alat' => null, 'judul' => null, 'identitas' => [], 'tabel' => []],
        );
        // Sel kosong tanpa pasangan tetap kosong apa adanya (hanya sel berisi yang ditandai).
        $this->assertSame(['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => false], $gabung['tabel'][0]['baris'][0][0]);
    }

    /**
     * Kontrak `rapikan` dari jawaban ringkas, untuk fixture gabung.
     *
     * @param  list<array{0: string, 1: list<list<string>>}>  $tabel
     * @return array<string, mixed>
     */
    private function bacaan(array $tabel): array
    {
        return PembacaLembarGemini::rapikan(['a' => 'UV-Vis', 't' => 'LK', 'i' => [], 'tb' => array_map(
            fn (array $t): array => ['j' => $t[0], 'k' => [], 'b' => $t[1]],
            $tabel,
        )]);
    }

    /** @return list<array<string, mixed>> */
    private function semuaSel(array $data): array
    {
        $sel = [];
        foreach ($data['tabel'] as $t) {
            foreach ($t['baris'] as $b) {
                foreach ($b as $s) {
                    $sel[] = $s;
                }
            }
        }

        return $sel;
    }

    /**
     * Regresi uji nyata UV-Vis (4 Des 2026): dua run memecah tabel berbeda dan menggeser baris judul,
     * lalu gabung per indeks menandai 42-148 sel BENAR sebagai ragu. Run 2 di sini: tabel pertama
     * dipecah dua dengan baris sub-judul ekstra, kolom nomor hilang di tabel kedua, dan SATU sel beda.
     */
    public function test_regresi_tabel_dipecah_dan_sub_judul_ekstra_hanya_sel_beda_yang_ragu(): void
    {
        $run1 = $this->bacaan([
            ['Panjang gelombang', [
                ['1', '200', '0.0', ''],
                ['2', '300', '0.512', '0.513'],
                ['3', '400', '1.003', '1.004'],
                ['4', '500', '0.250', ''],
                ['5', '600', '0.0', '0.0'],
            ]],
            ['Absorbansi', [
                ['Std 1'],
                ['1', '0.101', '0.102'],
                ['2', '0.205', '0.206'],
                ['3', '0.311', '0.312'],
            ]],
        ]);
        $run2 = $this->bacaan([
            ['Panjang gelombang', [
                ['1', '200', '0.0', ''],
                ['2', '300', '0.512', '0.513'],
            ]],
            ['', [
                ['(lanjutan)'],
                ['3', '400', '1.003', '1.004'],
                ['4', '500', '0.250', ''],
                ['5', '600', '0.0', '0.0'],
            ]],
            ['Absorbansi', [
                ['Std 1'],
                ['0.101', '0.102'],
                ['0.205', '0.208'],
                ['0.311', '0.312'],
            ]],
        ]);

        $gabung = PembacaLembarGemini::gabung($run1, $run2);

        // Kerangka run 1 utuh.
        $this->assertCount(2, $gabung['tabel']);
        $this->assertCount(5, $gabung['tabel'][0]['baris']);
        $this->assertSame('0.206', $gabung['tabel'][1]['baris'][2][2]['teks']);
        // Hanya satu sel ragu: 0.206 lawan 0.208.
        $ragu = array_values(array_filter($this->semuaSel($gabung), fn (array $s): bool => $s['ragu']));
        $this->assertSame([['teks' => '0.206', 'kosong' => false, 'dicoret' => false, 'ragu' => true]], $ragu);

        // Dua run sepakat (walau tabelnya dipecah beda): nol ragu.
        $sepakat = $run2;
        $sepakat['tabel'][2]['baris'][2][1] = PembacaLembarGemini::sel('0.206');
        $this->assertSame([], array_values(array_filter(
            $this->semuaSel(PembacaLembarGemini::gabung($run1, $sepakat)),
            fn (array $s): bool => $s['ragu'],
        )));
    }

    public function test_properti_pecahan_tabel_acak_nol_ragu_dan_satu_beda_satu_ragu(): void
    {
        mt_srand(4122026);
        for ($ulang = 0; $ulang < 200; $ulang++) {
            $baris = [];
            for ($n = mt_rand(3, 25); $n > 0; $n--) {
                $baris[] = [(string) (count($baris) + 1), sprintf('%d,%03d', mt_rand(0, 9), mt_rand(0, 999)), mt_rand(0, 4) === 0 ? '' : sprintf('%d.%02d', mt_rand(0, 9), mt_rand(0, 99))];
            }
            // Run 1: satu tabel. Run 2: dipecah acak + sub-judul disisipkan acak.
            $run1 = $this->bacaan([['T', $baris]]);
            $pecahan = [];
            $kini = [];
            foreach ($baris as $b) {
                if ($kini !== [] && mt_rand(0, 5) === 0) {
                    $pecahan[] = ['', $kini];
                    $kini = mt_rand(0, 1) === 0 ? [['(lanjutan)']] : [];
                }
                $kini[] = $b;
            }
            $pecahan[] = ['', $kini];
            $run2 = $this->bacaan($pecahan);

            $ragu = fn (array $d): int => count(array_filter($this->semuaSel($d), fn (array $s): bool => $s['ragu']));
            $this->assertSame(0, $ragu(PembacaLembarGemini::gabung($run1, $run2)), "ulang {$ulang}");

            // Satu nilai di run 2 diubah: tepat satu sel ragu, teks tetap run 1.
            $t = mt_rand(0, count($run2['tabel']) - 1);
            $kandidat = array_keys(array_filter($run2['tabel'][$t]['baris'], fn (array $b): bool => count($b) === 3));
            if ($kandidat === []) {
                continue;
            }
            $j = $kandidat[array_rand($kandidat)];
            $run2['tabel'][$t]['baris'][$j][1] = PembacaLembarGemini::sel('X'.$run2['tabel'][$t]['baris'][$j][1]['teks']);
            $gabung = PembacaLembarGemini::gabung($run1, $run2);
            $this->assertSame(1, $ragu($gabung), "ulang {$ulang} beda");
        }
    }

    public function test_regresi_baris_beda_isi_di_antara_jangkar_tetap_dipasangkan(): void
    {
        // Baris tengah gagal ambang kemiripan (semua nilai beda), tetapi diapit baris yang cocok:
        // dipasangkan per posisi supaya perbedaannya ditandai, bukan diam.
        $run1 = $this->bacaan([['', [['1', '0.10'], ['2', '0.0', ''], ['3', '0.30']]]]);
        $run2 = $this->bacaan([['', [['1', '0.10'], ['9', '6.0', '0.7'], ['3', '0.30']]]]);

        $baris = PembacaLembarGemini::gabung($run1, $run2)['tabel'][0]['baris'];

        $this->assertFalse($baris[0][1]['ragu']);
        $this->assertSame(['teks' => '0.0', 'kosong' => false, 'dicoret' => false, 'ragu' => true], $baris[1][1]);
        // Kosong di run 1, berisi di run 2: tidak terverifikasi.
        $this->assertSame(['teks' => null, 'kosong' => false, 'dicoret' => false, 'ragu' => true], $baris[1][2]);
        $this->assertFalse($baris[2][1]['ragu']);
    }

    public function test_baca_ganda_satu_gagal_pakai_yang_sukses_semua_sel_berisi_ragu(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $this->fakeDuaRun(
            new ConnectionException('cURL error 28: Operation timed out'),
            [$this->balasanTabel([['0.0', '']]), 200],
        );

        $res = $this->kirim()->assertOk();

        $this->assertSame([
            ['teks' => '0.0', 'kosong' => false, 'dicoret' => false, 'ragu' => true],
            ['teks' => null, 'kosong' => true, 'dicoret' => false, 'ragu' => false],
        ], $res->json('data.tabel.0.baris.0'));
        $this->assertSame([['label' => 'Seri', 'nilai' => 'SN-1', 'ragu' => true]], $res->json('data.identitas'));
        // Token hanya dari run yang memulangkannya.
        $this->assertSame(1200, $res->json('data.token_masuk'));
        $log = WorksheetExtractionLog::sole();
        $this->assertSame('sukses', $log->status);
        $this->assertSame('satu_run_gagal:koneksi', $log->error);
    }

    public function test_baca_ganda_dua_gagal_502(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $this->fakeDuaRun([['error' => ['message' => 'bad']], 400], new ConnectionException('timeout'));

        $this->kirim()->assertStatus(502)->assertJsonPath('kode', 'pembaca_awan_gagal');

        $this->assertSame('gagal', WorksheetExtractionLog::sole()->status);
    }

    public function test_baca_ganda_hasil_gabungan_yang_masuk_cache_dan_satu_slot(): void
    {
        config(['services.gemini.baca_ganda' => true, 'services.gemini.maks_paralel' => 1]);
        $this->fakeDuaRun(
            [$this->balasanTabel([['0.0', '1']]), 200],
            [$this->balasanTabel([['6.0', '1']]), 200],
        );
        $asli = $this->foto();
        $isi = (string) file_get_contents($asli->getRealPath());

        // Satu slot cukup untuk dua run (satu foto = satu slot).
        $this->kirim(payload: ['foto' => UploadedFile::fake()->createWithContent('a.jpg', $isi)])->assertOk();
        $kedua = $this->kirim(payload: ['foto' => UploadedFile::fake()->createWithContent('a.jpg', $isi)])->assertOk();

        Http::assertSentCount(2);
        $this->assertTrue($kedua->json('data.tabel.0.baris.0.0.ragu'));
        $this->assertFalse($kedua->json('data.tabel.0.baris.0.1.ragu'));
    }

    public function test_env_baca_ganda_bawaan_hidup_dan_hanya_nilai_mati_yang_mematikan(): void
    {
        $kasus = [[null, true], ['', true], ['true', true], ['1', true], ['false', false], ['0', false], ['off', false], ['NO', false]];
        foreach ($kasus as [$nilai, $harap]) {
            foreach (['_ENV', '_SERVER'] as $w) {
                if ($nilai === null) {
                    unset($GLOBALS[$w]['GEMINI_BACA_GANDA']);
                } else {
                    $GLOBALS[$w]['GEMINI_BACA_GANDA'] = $nilai;
                }
            }
            $nilai === null ? putenv('GEMINI_BACA_GANDA') : putenv('GEMINI_BACA_GANDA='.$nilai);
            $this->assertSame($harap, (require config_path('services.php'))['gemini']['baca_ganda'], var_export($nilai, true));
        }
        foreach (['_ENV', '_SERVER'] as $w) {
            unset($GLOBALS[$w]['GEMINI_BACA_GANDA']);
        }
        putenv('GEMINI_BACA_GANDA');
    }

    public function test_baca_ganda_mati_satu_panggilan(): void
    {
        config(['services.gemini.baca_ganda' => false]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanTabel([['0.0', '1']]))]);

        $res = $this->kirim()->assertOk();

        Http::assertSentCount(1);
        $this->assertFalse($res->json('data.tabel.0.baris.0.0.ragu'));
        $this->assertSame(1200, $res->json('data.token_masuk'));
    }

    public function test_kuota_harian_habis_503_tanpa_memanggil_gemini_dan_pulih_besok(): void
    {
        config(['services.gemini.kuota_harian' => 2]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $this->travelTo(now()->setTime(10, 0));

        $this->kirim()->assertOk();
        $this->kirim()->assertOk();
        $this->kirim()->assertStatus(503)->assertJsonPath('kode', 'pembaca_awan_tidak_aktif');
        Http::assertSentCount(2);
        $this->assertSame('kuota_habis', WorksheetExtractionLog::query()->latest('id')->value('status'));

        $this->travel(1)->days();
        $this->kirim()->assertOk();
        Http::assertSentCount(3);
    }

    public function test_kuota_nol_menolak_semua(): void
    {
        config(['services.gemini.kuota_harian' => 0]);
        Http::fake();

        $this->kirim()->assertStatus(503)->assertJsonPath('kode', 'pembaca_awan_tidak_aktif');
        Http::assertNothingSent();
    }

    /**
     * GAGAL TERTUTUP (peninjau PR #330): fitur berbayar ini MATI sampai pemilik menyetel
     * `GEMINI_KUOTA_HARIAN` ke angka > 0 setelah billing berbayar aktif. Env 0, kosong, tidak
     * disetel, atau bukan angka = 0 = 503 tanpa menyentuh Gemini walau kuncinya terisi.
     */
    public function test_env_kuota_nol_kosong_atau_tidak_disetel_adalah_sakelar_mati(): void
    {
        $baca = function (?string $nilai): int {
            $lama = [$_ENV['GEMINI_KUOTA_HARIAN'] ?? null, $_SERVER['GEMINI_KUOTA_HARIAN'] ?? null, getenv('GEMINI_KUOTA_HARIAN')];
            try {
                foreach (['_ENV', '_SERVER'] as $wadah) {
                    if ($nilai === null) {
                        unset($GLOBALS[$wadah]['GEMINI_KUOTA_HARIAN']);
                    } else {
                        $GLOBALS[$wadah]['GEMINI_KUOTA_HARIAN'] = $nilai;
                    }
                }
                $nilai === null ? putenv('GEMINI_KUOTA_HARIAN') : putenv('GEMINI_KUOTA_HARIAN='.$nilai);

                return (require config_path('services.php'))['gemini']['kuota_harian'];
            } finally {
                foreach (['_ENV' => $lama[0], '_SERVER' => $lama[1]] as $wadah => $v) {
                    if ($v === null) {
                        unset($GLOBALS[$wadah]['GEMINI_KUOTA_HARIAN']);
                    } else {
                        $GLOBALS[$wadah]['GEMINI_KUOTA_HARIAN'] = $v;
                    }
                }
                $lama[2] === false ? putenv('GEMINI_KUOTA_HARIAN') : putenv('GEMINI_KUOTA_HARIAN='.$lama[2]);
            }
        };

        $this->assertSame(0, $baca('0'));
        $this->assertSame(0, $baca(''));
        $this->assertSame(0, $baca(null));
        $this->assertSame(0, $baca('banyak'));
        // Hanya angka > 0 yang menyalakan.
        $this->assertSame(40, $baca('40'));

        // Nilai env 0 dipakai apa adanya: kunci terisi, tetap 503 tanpa panggilan.
        config(['services.gemini.kuota_harian' => $baca('0')]);
        Http::fake();

        for ($i = 0; $i < 3; $i++) {
            $this->kirim()->assertStatus(503)->assertExactJson([
                'message' => 'Jatah pembacaan awan hari ini sudah habis. Foto dibaca di HP.',
                'kode' => 'pembaca_awan_tidak_aktif',
            ]);
        }

        Http::assertNothingSent();
        $this->assertSame(['kuota_habis'], WorksheetExtractionLog::query()->distinct()->pluck('status')->all());
    }

    public function test_thinking_bisa_dikosongkan_untuk_model_yang_menolak_minimal(): void
    {
        config(['services.gemini.pindai_thinking' => '', 'services.gemini.pindai_model' => 'gemini-3.8-flash']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        $this->kirim()->assertOk()->assertJsonPath('data.model', 'gemini-3.8-flash');

        Http::assertSent(fn (PermintaanHttp $r): bool => ! isset($r->data()['generationConfig']['thinkingConfig'])
            && str_contains($r->url(), 'gemini-3.8-flash:generateContent'));
    }

    public function test_pembaca_tidak_memasang_batas_waktu_di_cli_tanpa_batas(): void
    {
        // Regresi CI: set_time_limit(180) di CLI memasang batas ke SELURUH proses PHPUnit.
        $sebelum = ini_get('max_execution_time');
        $this->assertSame('0', (string) $sebelum, 'prasyarat: CLI tanpa batas waktu');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $this->kirim()->assertOk();
        $this->assertSame('0', (string) ini_get('max_execution_time'));
    }

    public function test_kunci_kosong_503_dan_gemini_tidak_dipanggil(): void
    {
        config(['services.gemini.api_key' => '']);
        Http::fake();

        $this->kirim()->assertStatus(503)->assertJsonPath('kode', 'pembaca_awan_tidak_aktif');

        Http::assertNothingSent();
    }

    public function test_waktu_habis_502(): void
    {
        $percobaan = 0;
        Http::fake(function () use (&$percobaan) {
            $percobaan++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->kirim()->assertStatus(502)->assertJsonPath('kode', 'pembaca_awan_gagal');

        // Waktu habis TIDAK dicoba ulang (hanya 429/5xx): total tetap di bawah batas klien 75 s.
        $this->assertSame(1, $percobaan);

        $log = WorksheetExtractionLog::sole();
        $this->assertSame('gagal', $log->status);
        $this->assertSame('koneksi', $log->error);
    }

    public function test_galat_gemini_dicoba_ulang_sekali_lalu_502(): void
    {
        Sleep::fake();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'overloaded']], 503)]);

        $this->kirim()->assertStatus(502)->assertJsonPath('kode', 'pembaca_awan_gagal');

        Http::assertSentCount(2);
        $this->assertSame('http_503', WorksheetExtractionLog::sole()->error);
    }

    public function test_galat_400_tidak_dicoba_ulang(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'bad']], 400)]);

        $this->kirim()->assertStatus(502);

        Http::assertSentCount(1);
    }

    public function test_jawaban_terpotong_atau_bukan_json_200_kosong_dengan_alasan(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->balasanGemini(finish: 'MAX_TOKENS'))
            ->push(['candidates' => [['content' => ['parts' => [['text' => '{"a": "pH']]], 'finishReason' => 'STOP']]])
            ->push(['candidates' => [['content' => ['parts' => [['text' => '[1,2]']]], 'finishReason' => 'STOP']]]),
        ]);

        // Keputusan pemilik 15 Des 2026: isi jawaban rusak BUKAN galat server (foto apa pun tidak 5xx); sel kosong + alasan.
        foreach (range(1, 3) as $_) {
            $this->kirim()->assertOk()->assertJsonPath('data.alasan_kosong', 'jawaban_tak_terbaca')->assertJsonPath('data.tabel', []);
        }

        $this->assertSame(
            ['selesai_max_tokens', 'jawaban_bukan_skema', 'jawaban_bukan_skema'],
            WorksheetExtractionLog::query()->orderBy('id')->pluck('error')->all(),
        );
    }

    public function test_validasi_berkas_422(): void
    {
        Http::fake();

        // Tanpa foto.
        $this->actingAs($this->teknisi)->postJson(self::URL, [])->assertStatus(422)->assertJsonValidationErrors('foto');
        // Nama .jpg tetapi isinya teks: MIME dibaca dari isi.
        // `UploadedFile::fake()` menebak MIME dari NAMA, jadi pakai UploadedFile sungguhan (finfo atas isi,
        // sama dengan jalur produksi) dan klien yang berbohong lewat nama + header `image/jpeg`.
        $jalur = tempnam(sys_get_temp_dir(), 'pindai');
        file_put_contents($jalur, 'bukan gambar sama sekali');
        $palsu = new UploadedFile($jalur, 'lembar.jpg', 'image/jpeg', null, true);
        $this->assertSame('text/plain', $palsu->getMimeType());
        $this->kirim(payload: ['foto' => $palsu])->assertStatus(422)->assertJsonValidationErrors('foto');
        @unlink($jalur);
        // PDF.
        $this->kirim(payload: ['foto' => UploadedFile::fake()->create('lembar.pdf', 100, 'application/pdf')])
            ->assertStatus(422)->assertJsonValidationErrors('foto');
        // Lebih dari 8 MB.
        $this->kirim(payload: ['foto' => UploadedFile::fake()->image('besar.jpg')->size(8193)])
            ->assertStatus(422)->assertJsonValidationErrors('foto');
        // Petunjuk terlalu panjang.
        $this->kirim(payload: ['petunjuk_alat' => str_repeat('a', 121)])
            ->assertStatus(422)->assertJsonValidationErrors('petunjuk_alat');

        Http::assertNothingSent();
    }

    public function test_png_dan_webp_diterima(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        $this->kirim(payload: ['foto' => UploadedFile::fake()->image('lembar.png')])->assertOk();
        if (function_exists('imagewebp')) {
            $this->kirim(payload: ['foto' => UploadedFile::fake()->image('lembar.webp')])->assertOk();
        }

        Http::assertSent(fn (PermintaanHttp $r): bool => $r->data()['contents'][0]['parts'][0]['inline_data']['mime_type'] === 'image/png');
    }

    public function test_izin_peran(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $org = $this->teknisi->organization_id;

        $this->post(self::URL, [], ['Accept' => 'application/json'])->assertStatus(401);

        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER, 'organization_id' => $org]);
        $this->kirim($viewer)->assertStatus(403);
        $pelanggan = User::factory()->create(['role' => User::ROLE_PELANGGAN, 'organization_id' => $org]);
        $this->kirim($pelanggan)->assertStatus(403);
        Http::assertNothingSent();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'organization_id' => $org]);
        $this->kirim($admin)->assertOk();
        $this->kirim()->assertOk();
    }

    public function test_batas_laju_10_per_menit_per_akun(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        for ($i = 0; $i < 10; $i++) {
            $this->kirim()->assertOk();
        }
        $this->kirim()->assertStatus(429)->assertJsonPath('kode', 'terlalu_sering');
    }

    public function test_foto_tidak_tersimpan_dan_log_tanpa_isi(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $logPindai = $this->tangkapLogPindai();

        $foto = UploadedFile::fake()->image('lembar.jpg', 800, 1100);
        $jalurSementara = $foto->getRealPath();
        $this->assertFileExists($jalurSementara);

        $this->kirim(payload: ['foto' => $foto])->assertOk();

        // Berkas sementara dihapus, tidak ada yang ditulis ke disk aplikasi.
        $this->assertFileDoesNotExist($jalurSementara);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());

        // Jejak DB: metadata saja.
        $log = WorksheetExtractionLog::sole();
        $this->assertSame('sukses', $log->status);
        $this->assertSame('gemini-3.6-flash', $log->model);
        $this->assertNull($log->raw_model_response);
        $this->assertNull($log->extracted);
        $this->assertNull($log->calibration_session_id);
        $this->assertSame(1200, $log->input_tokens);
        $this->assertSame(400, $log->output_tokens);
        $this->assertGreaterThan(0, $log->ukuran_gambar_byte);

        // Log server (channel `pindai`): satu baris info dari controller + satu baris HTTP dari middleware,
        // metadata saja, tanpa kunci, isi hasil, atau gambar.
        $this->assertSame(['pindai-lembar-gemini', 'pindai-lembar-http'], array_map(fn ($r) => $r->message, $logPindai->getRecords()));
        $rekaman = $logPindai->getRecords()[0];
        $this->assertSame('INFO', $rekaman->level->getName());
        $this->assertSame(
            ['status', 'model', 'sebab', 'sebab_semantik', 'durasi_ms', 'token_masuk', 'token_keluar', 'jumlah_panggilan', 'satu_pass', 'jumlah_sel', 'jumlah_sel_ragu',
                // Hitungan harian panggilan Gemini per jenis (angka saja).
                'panggilan_hari', 'panggilan_utama_hari', 'panggilan_semantik_hari', 'panggilan_baca_ulang_hari', 'kuota_harian', 'panggilan_bulan', 'kuota_bulanan',
                'user_id'],
            array_keys($rekaman->context),
        );
        $this->assertSame('gemini_ok', $rekaman->context['status']);
        $this->assertSame(1, $rekaman->context['jumlah_panggilan']);
        $this->assertSame(1200, $rekaman->context['token_masuk']);
        $this->assertSame(400, $rekaman->context['token_keluar']);
        // Fixture: 3 baris (4 + 4 + 3 sel); ragu: baris 2 ada 3, baris 3 ada 3.
        $this->assertSame(11, $rekaman->context['jumlah_sel']);
        $this->assertSame(6, $rekaman->context['jumlah_sel_ragu']);
        $this->assertSame($this->teknisi->id, $rekaman->context['user_id']);
        $teks = $rekaman->message.json_encode($rekaman->context);
        $this->assertStringNotContainsString(self::KUNCI, $teks);
        $this->assertStringNotContainsString('4,01', $teks);
        $this->assertStringNotContainsString('SN-0012', $teks);
        $this->assertStringNotContainsString($this->teknisi->email, $teks);
    }

    /** Ganti handler channel `pindai` dengan TestHandler supaya baris log bisa diperiksa. */
    private function tangkapLogPindai(): TestHandler
    {
        config(['logging.channels.pindai' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug']]);
        Log::forgetChannel('pindai');

        return Log::channel('pindai')->getLogger()->getHandlers()[0];
    }

    public function test_channel_log_pindai_stderr_level_info_tidak_ikut_log_level(): void
    {
        // Produksi: LOG_LEVEL=warning di stderr. Channel `pindai` harus tetap info dan ke stderr.
        $kanal = (require config_path('logging.php'))['channels']['pindai'];
        $this->assertSame('php://stderr', $kanal['handler_with']['stream']);
        $this->assertSame(StreamHandler::class, $kanal['handler']);
        $this->assertSame('info', $kanal['level']);
    }

    public function test_status_log_per_jalur(): void
    {
        $log = $this->tangkapLogPindai();
        $status = function () use ($log): string {
            $r = array_values(array_filter($log->getRecords(), fn ($x) => $x->message === 'pindai-lembar-gemini'));

            return $r === [] ? '' : $r[array_key_last($r)]->context['status'];
        };

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $this->kirim()->assertOk();
        $this->assertSame('gemini_ok', $status());

        config(['services.gemini.kuota_harian' => 0]);
        $this->kirim()->assertStatus(503);
        $this->assertSame('kuota_habis', $status());

        config(['services.gemini.kuota_harian' => 150]);
        $slot = Cache::lock('pindai-lembar-gemini:slot:0', 60);
        $slot->get();
        config(['services.gemini.maks_paralel' => 1]);
        $this->kirim()->assertStatus(503);
        $this->assertSame('slot_penuh', $status());
        $slot->release();

        config(['services.gemini.api_key' => '']);
        $this->kirim()->assertStatus(503);
        $this->assertSame('nonaktif', $status());

        config(['services.gemini.api_key' => self::KUNCI]);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->kirim()->assertStatus(502);
        $this->assertSame('gagal', $status());

        config(['services.gemini.baca_ganda' => true]);
        // Stub Http::fake bertumpuk (yang pertama menang): mulai dari factory baru.
        Http::swap(new HttpFactory);
        $this->fakeDuaRun(new ConnectionException('timeout'), [$this->balasanTabel([['1', '2']]), 200]);
        $this->kirim()->assertOk();
        $this->assertSame('satu_run_gagal', $status());
        $this->assertSame('satu_run_gagal:koneksi', collect($log->getRecords())->where('message', 'pindai-lembar-gemini')->last()->context['sebab']);
    }

    public function test_model_pindai_terpisah_dari_gemini_model(): void
    {
        $baca = function (?string $pindai, ?string $umum): string {
            foreach (['GEMINI_PINDAI_MODEL' => $pindai, 'GEMINI_MODEL' => $umum] as $k => $v) {
                foreach (['_ENV', '_SERVER'] as $w) {
                    if ($v === null) {
                        unset($GLOBALS[$w][$k]);
                    } else {
                        $GLOBALS[$w][$k] = $v;
                    }
                }
                $v === null ? putenv($k) : putenv($k.'='.$v);
            }

            return (require config_path('services.php'))['gemini']['pindai_model'];
        };

        try {
            $this->assertSame('gemini-3.5-flash-lite', $baca(null, 'gemini-3.6-flash'));
            $this->assertSame('gemini-3.5-flash-lite', $baca('', 'gemini-3.6-flash'));
            $this->assertSame('gemini-3.6-flash', $baca('gemini-3.6-flash', 'gemini-9'));
        } finally {
            $baca(null, null);
        }

        // Endpoint memakai model pindai, bukan GEMINI_MODEL.
        config(['services.gemini.model' => 'model-vision-lain', 'services.gemini.pindai_model' => 'gemini-3.5-flash-lite']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $this->kirim()->assertOk()->assertJsonPath('data.model', 'gemini-3.5-flash-lite');
        Http::assertSent(fn (PermintaanHttp $r): bool => str_contains($r->url(), '/models/gemini-3.5-flash-lite:generateContent'));
    }

    public function test_bawaan_maks_paralel_satu(): void
    {
        foreach (['_ENV', '_SERVER'] as $w) {
            unset($GLOBALS[$w]['GEMINI_MAKS_PARALEL']);
        }
        putenv('GEMINI_MAKS_PARALEL');
        $this->assertSame(1, (require config_path('services.php'))['gemini']['maks_paralel']);
    }

    public function test_baca_ganda_run_kena_429_dicoba_ulang_sebelum_dianggap_gagal(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $baik = $this->balasanTabel([['0.0', '1']]);
        $panggilan = 0;
        Http::fake(function () use (&$panggilan, $baik) {
            // Panggilan ke-2 (salah satu run) kena 429 sekali, ulangannya sukses.
            return ++$panggilan === 2
                ? Http::response(['error' => ['message' => 'quota']], 429)
                : Http::response($baik, 200);
        });

        $res = $this->kirim()->assertOk();

        $this->assertSame(3, $panggilan);
        // Dua run sukses dan sepakat: tidak ada tanda "satu run gagal" (semua ragu).
        $this->assertFalse($res->json('data.tabel.0.baris.0.0.ragu'));
        $this->assertNull(WorksheetExtractionLog::sole()->error);
    }

    public function test_jejak_khusus_super_admin_30_terakhir_tanpa_isi_dan_satu_organisasi(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);
        $this->kirim()->assertOk();
        // Baris jalur lain tidak ikut: Google Vision dan jalur LLM lama (tanpa ukuran).
        WorksheetExtractionLog::create(['user_id' => $this->teknisi->id, 'model' => 'google-vision:DOCUMENT_TEXT_DETECTION', 'status' => 'sukses', 'ukuran_gambar_byte' => 10]);
        WorksheetExtractionLog::create(['user_id' => $this->teknisi->id, 'model' => 'gemini-3.6-flash', 'status' => 'sukses']);
        // Organisasi lain tidak ikut.
        $lain = User::factory()->create(['role' => User::ROLE_TEKNISI, 'organization_id' => Organization::factory()->create()->id]);
        WorksheetExtractionLog::create(['user_id' => $lain->id, 'model' => 'gemini-3.5-flash-lite', 'status' => 'sukses', 'ukuran_gambar_byte' => 10]);
        for ($i = 0; $i < 35; $i++) {
            WorksheetExtractionLog::create(['user_id' => $this->teknisi->id, 'model' => 'gemini-3.5-flash-lite', 'status' => 'kuota_habis', 'ukuran_gambar_byte' => 10]);
        }

        $sa = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'organization_id' => $this->teknisi->organization_id]);
        $res = $this->actingAs($sa)->getJson('/api/v1/pindai-lembar/jejak')->assertOk();

        $this->assertCount(30, $res->json('data'));
        $this->assertSame(['waktu', 'status', 'sebab', 'model', 'durasi_ms', 'token_masuk', 'token_keluar'], array_keys($res->json('data.0')));
        $this->assertSame(['kuota_habis'], array_values(array_unique(array_column($res->json('data'), 'status'))));

        // 35 baris kuota_habis disisihkan: baris sukses jalur ini terlihat, jalur lain tidak.
        WorksheetExtractionLog::query()->where('status', 'kuota_habis')->delete();
        $data = $this->actingAs($sa)->getJson('/api/v1/pindai-lembar/jejak')->assertOk()->json('data');
        $this->assertCount(1, $data);
        $this->assertSame(['sukses', 'gemini-3.6-flash', 1200, 400], [$data[0]['status'], $data[0]['model'], $data[0]['token_masuk'], $data[0]['token_keluar']]);

        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $u = User::factory()->create(['role' => $peran, 'organization_id' => $this->teknisi->organization_id]);
            $this->actingAs($u)->getJson('/api/v1/pindai-lembar/jejak')->assertStatus(403);
        }
    }

    public function test_middleware_global_mencatat_penolakan_sebelum_controller_dan_health_menghitungnya(): void
    {
        $log = $this->tangkapLogPindai();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        // 401: tanpa token, controller tidak pernah jalan.
        $this->post(self::URL, ['foto' => $this->foto()], ['Accept' => 'application/json'])->assertStatus(401);

        $baris = collect($log->getRecords())->firstWhere('message', 'pindai-lembar-http');
        $this->assertNotNull($baris, 'Penolakan 401 harus tercatat di channel pindai.');
        $this->assertSame('INFO', $baris->level->getName());
        $this->assertSame(['metode', 'status_http', 'durasi_ms', 'content_length', 'terautentikasi'], array_keys($baris->context));
        $this->assertSame(401, $baris->context['status_http']);
        $this->assertFalse($baris->context['terautentikasi']);

        // Path lain (termasuk /jejak) tidak tercatat oleh middleware.
        $this->getJson('/api/v1/pindai-lembar/jejak')->assertStatus(401);
        $this->assertCount(1, collect($log->getRecords())->where('message', 'pindai-lembar-http'));

        $this->kirim()->assertOk();
        $ok = collect($log->getRecords())->where('message', 'pindai-lembar-http')->last();
        $this->assertSame(200, $ok->context['status_http']);
        $this->assertTrue($ok->context['terautentikasi']);

        $pindai = $this->getJson('/api/health')->json('pindai');
        $this->assertSame(1, $pindai['hari_ini']['total']);
        $this->assertSame(['gemini_ok' => 1], $pindai['hari_ini']['per_status']);
        $this->assertSame(['200' => 1, '401' => 1], $pindai['hari_ini']['http']);
        $this->assertNotNull($pindai['terakhir_pada']);
        $json = json_encode($pindai);
        $this->assertStringNotContainsString($this->teknisi->email, $json);
        $this->assertStringNotContainsString('user', $json);
    }

    public function test_health_pindai_kosong_tanpa_percobaan(): void
    {
        $pindai = $this->getJson('/api/health')->json('pindai');
        $this->assertSame(0, $pindai['hari_ini']['total']);
        $this->assertSame([], $pindai['hari_ini']['per_status']);
        $this->assertNull($pindai['terakhir_pada']);
    }

    public function test_health_pindai_dari_cache_tidak_rusak_jadi_incomplete_class(): void
    {
        // Production cache stores serialize values and refuse objects
        // (`serializable_classes` = false). A cached stdClass came back as
        // __PHP_Incomplete_Class in /api/health on 4 Dec 2026.
        config(['cache.default' => 'array', 'cache.stores.array.serialize' => true, 'cache.serializable_classes' => false]);
        Cache::forgetDriver('array');

        $pertama = $this->getJson('/api/health')->json('pindai');
        $kedua = $this->getJson('/api/health')->content();

        $this->assertSame(0, $pertama['hari_ini']['total']);
        $this->assertStringNotContainsString('__PHP_Incomplete_Class', $kedua);
        $this->assertStringContainsString('"per_status":{}', $kedua);
    }

    public function test_validasi_gagal_422_dicatat_dengan_sebab_tanpa_nilai(): void
    {
        $log = $this->tangkapLogPindai();
        Http::fake();

        $this->kirim(null, ['foto' => UploadedFile::fake()->create('lembar.pdf', 10, 'application/pdf')])->assertStatus(422);
        $this->kirim(null, ['foto' => UploadedFile::fake()->image('besar.jpg', 10, 10)->size(9000)])->assertStatus(422)
            ->assertJsonPath('errors.foto.0', 'Foto maksimal 8 MB.');

        $gagal = collect($log->getRecords())->where('message', 'pindai-lembar-gemini')->values();
        $this->assertCount(2, $gagal);
        $this->assertSame('validasi_gagal', $gagal[0]->context['status']);
        $this->assertStringContainsString('foto.mimetypes', $gagal[0]->context['sebab']);
        $this->assertStringContainsString('foto.max', $gagal[1]->context['sebab']);
        $this->assertSame(['status', 'sebab', 'ukuran_byte', 'user_id'], array_keys($gagal[1]->context));
        $this->assertSame($this->teknisi->id, $gagal[1]->context['user_id']);
        $this->assertStringNotContainsString('besar.jpg', json_encode($gagal->all()));
        Http::assertNothingSent();
        // Middleware juga mencatat dua 422.
        $this->assertSame(['422' => 2], $this->getJson('/api/health')->json('pindai.hari_ini.http'));
    }

    // ---- kuota BULANAN (kolam utama) + kuota harian sebagai penjaga lonjakan

    public function test_kuota_bulanan_habis_503_sama_seperti_harian_tanpa_memanggil_gemini(): void
    {
        config(['services.gemini.kuota_bulanan' => 2, 'services.gemini.kuota_harian' => 0]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        $this->kirim()->assertOk();
        $this->kirim()->assertOk();
        $this->kirim()->assertStatus(503)->assertJsonPath('kode', 'pembaca_awan_tidak_aktif');
        Http::assertSentCount(2);
        $this->assertSame('kuota_habis', WorksheetExtractionLog::query()->latest('id')->value('status'));
        $h = app(PembacaLembarGemini::class)->hitunganHarian();
        $this->assertSame(2, $h['panggilan_bulan']);
        $this->assertSame(2, $h['kuota_bulanan']);
    }

    public function test_bulanan_aktif_harian_nol_berarti_tanpa_batas_harian(): void
    {
        config(['services.gemini.kuota_bulanan' => 5, 'services.gemini.kuota_harian' => 0]);
        $pembaca = app(PembacaLembarGemini::class);

        $this->assertTrue($pembaca->ambilJatah(5, ['utama' => 5]));
        $this->assertFalse($pembaca->ambilJatah(1, ['utama' => 1]));
        $this->assertSame(5, $pembaca->hitunganHarian()['panggilan_bulan']);
        $this->assertSame(5, $pembaca->hitunganHarian()['panggilan_hari']);
    }

    public function test_penjaga_lonjakan_harian_menolak_walau_bulanan_longgar_dan_mengembalikan_bulanan(): void
    {
        config(['services.gemini.kuota_bulanan' => 100, 'services.gemini.kuota_harian' => 2]);
        $pembaca = app(PembacaLembarGemini::class);
        $this->travelTo(now()->setDay(10)->setTime(10, 0));

        $this->assertTrue($pembaca->ambilJatah(2, ['utama' => 2]));
        $this->assertFalse($pembaca->ambilJatah(1, ['utama' => 1]));
        $h = $pembaca->hitunganHarian();
        $this->assertSame(2, $h['panggilan_hari']);
        $this->assertSame(2, $h['panggilan_bulan'], 'Penolakan harian harus mengembalikan jatah bulanan.');

        // Hari berikutnya (bulan sama): harian pulih, bulanan terus berjalan.
        $this->travel(1)->days();
        $this->assertTrue($pembaca->ambilJatah(2, ['utama' => 2]));
        $this->assertSame(4, $pembaca->hitunganHarian()['panggilan_bulan']);
    }

    public function test_bulanan_menolak_mengembalikan_hitungan_harian(): void
    {
        config(['services.gemini.kuota_bulanan' => 3, 'services.gemini.kuota_harian' => 50]);
        $pembaca = app(PembacaLembarGemini::class);

        $this->assertTrue($pembaca->ambilJatah(2, ['utama' => 2]));
        $this->assertFalse($pembaca->ambilJatah(2, ['utama' => 2]));
        $h = $pembaca->hitunganHarian();
        $this->assertSame(2, $h['panggilan_bulan']);
        $this->assertSame(2, $h['panggilan_hari']);
        $this->assertSame(2, $h['panggilan_utama_hari']);
    }

    public function test_ganti_bulan_membuka_kolam_baru(): void
    {
        config(['services.gemini.kuota_bulanan' => 2, 'services.gemini.kuota_harian' => 0]);
        $pembaca = app(PembacaLembarGemini::class);
        $this->travelTo(now()->setDate(2026, 12, 30)->setTime(10, 0));

        $this->assertTrue($pembaca->ambilJatah(2, ['utama' => 2]));
        $this->assertFalse($pembaca->ambilJatah(1, ['utama' => 1]));

        $this->travelTo(now()->setDate(2027, 1, 2)->setTime(10, 0));
        $this->assertSame(0, $pembaca->hitunganHarian()['panggilan_bulan']);
        $this->assertTrue($pembaca->ambilJatah(2, ['utama' => 2]));
    }

    public function test_bulanan_dan_harian_nol_semuanya_mati(): void
    {
        config(['services.gemini.kuota_bulanan' => 0, 'services.gemini.kuota_harian' => 0]);
        Http::fake();

        $this->assertFalse(app(PembacaLembarGemini::class)->ambilJatah(1, ['utama' => 1]));
        $this->kirim()->assertStatus(503)->assertJsonPath('kode', 'pembaca_awan_tidak_aktif');
        Http::assertNothingSent();
    }

    public function test_bulanan_nol_perilaku_lama_harian_saja(): void
    {
        config(['services.gemini.kuota_bulanan' => 0, 'services.gemini.kuota_harian' => 1]);
        $pembaca = app(PembacaLembarGemini::class);

        $this->assertTrue($pembaca->ambilJatah(1, ['utama' => 1]));
        $this->assertFalse($pembaca->ambilJatah(1, ['utama' => 1]));
        $this->assertSame(0, $pembaca->hitunganHarian()['panggilan_bulan']);
    }

    public function test_baca_ganda_turun_ke_baca_tunggal_saat_sisa_kolam_bulanan_satu(): void
    {
        config(['services.gemini.kuota_bulanan' => 3, 'services.gemini.kuota_harian' => 0, 'services.gemini.baca_ganda' => true]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->balasanGemini())]);

        $this->kirim()->assertOk();   // ganda: 2 panggilan
        $this->kirim()->assertOk();   // sisa 1: baca tunggal, bukan 503
        Http::assertSentCount(3);
        $this->assertSame(3, app(PembacaLembarGemini::class)->hitunganHarian()['panggilan_bulan']);
        $this->kirim()->assertStatus(503);
        Http::assertSentCount(3);
    }

    public function test_baca_ganda_tanpa_bulanan_tetap_gagal_bila_sisa_satu(): void
    {
        config(['services.gemini.kuota_bulanan' => 0, 'services.gemini.kuota_harian' => 1, 'services.gemini.baca_ganda' => true]);
        Http::fake();

        $this->assertNull(app(PembacaLembarGemini::class)->reservasiUtama(false));
        $this->assertSame(0, app(PembacaLembarGemini::class)->hitunganHarian()['panggilan_hari']);
    }

    /**
     * Produksi 11 Des 2026 (water bath, 114 sel): model menjawab nol sel ragu. Bentuk respons nyata
     * dipakai sebagai dasar; satu sel dirusak seperti salah baca tulisan tangan.
     */
    public function test_bentuk_aneh_di_kolom_angka_ditandai_ragu_tanpa_mengubah_teks(): void
    {
        $nyata = json_decode((string) file_get_contents(base_path('tests/Fixtures/pindai-waterbath-11des-tabel.json')), true);
        $data = ['nama_alat' => null, 'judul' => null, 'identitas' => [], 'tabel' => $nyata['tabel']];

        // Data asli: seragam satu desimal -> tidak ada tanda palsu.
        $semua = $this->semuaSel(PembacaLembarGemini::tandaiBentukAneh($data));
        $this->assertCount(102 + 12, $semua);
        $this->assertSame(0, count(array_filter($semua, fn (array $s): bool => $s['ragu'])));

        // Huruf O di tengah angka tetap ragu. Jumlah desimal yang beda dari kolom ("50", "50.12" di
        // kolom satu desimal) TIDAK ragu: keputusan pemilik 15 Des 2026, angka berapa pun diterima.
        $data['tabel'][1]['baris'][2][2]['teks'] = '50';
        $data['tabel'][1]['baris'][3][3]['teks'] = '5O.2';
        $data['tabel'][1]['baris'][4][1]['teks'] = '50.12';
        $hasil = PembacaLembarGemini::tandaiBentukAneh($data);
        $b = $hasil['tabel'][1]['baris'];

        $this->assertFalse($b[2][2]['ragu']);
        $this->assertTrue($b[3][3]['ragu']);
        $this->assertFalse($b[4][1]['ragu']);
        $this->assertSame('5O.2', $b[3][3]['teks']);
        $this->assertSame('50.12', $b[4][1]['teks']);
        $this->assertFalse($b[1][1]['ragu']);
        $this->assertSame(1, count(array_filter($this->semuaSel($hasil), fn (array $s): bool => $s['ragu'])));
    }

    public function test_kolom_pendek_atau_sel_kosong_tidak_ditandai_dan_sel_kosong_tetap_kosong(): void
    {
        $sel = fn (?string $t): array => ['teks' => $t, 'kosong' => $t === null, 'dicoret' => false, 'ragu' => false];
        $data = ['tabel' => [['judul' => null, 'kolom' => ['a'], 'baris' => [[$sel('1.0')], [$sel('2')], [$sel(null)], [$sel('3.55')]]]]];
        $hasil = PembacaLembarGemini::tandaiBentukAneh($data);
        $this->assertSame($data, $hasil, 'kolom < 5 sel berisi tidak dinilai');
    }

    public function test_prompt_meminta_semua_baris_pilihan_centang_dan_ragu_untuk_digit_ambigu(): void
    {
        $rf = new \ReflectionMethod(PembacaLembarGemini::class, 'instruksiSistem');
        $teks = (string) $rf->invoke(app(PembacaLembarGemini::class));
        $this->assertStringContainsString('EVERY row that has any handwriting', $teks);
        $this->assertStringContainsString('baik/tidak baik', $teks);
        $this->assertStringContainsString('1/7', $teks);
        $this->assertStringContainsString('check box AND every printed choice option', json_encode(PembacaLembarGemini::skema()));
    }

    public function test_prompt_memaksa_blok_lingkungan_berlabel_tetap_dan_header_kecil_dibaca_penuh(): void
    {
        $rf = new \ReflectionMethod(PembacaLembarGemini::class, 'instruksiSistem');
        $teks = (string) $rf->invoke(app(PembacaLembarGemini::class));
        // Label tetap: pemeta mobile mengenali suhu/kelembaban + awal/akhir dari label ini. Label polos
        // "First"/"End" dan satuan sebagai nilai pernah membuat blok lingkungan tidak terbaca (11 Des 2026).
        foreach (['Temperature First', 'Temperature End', 'Humidity First', 'Humidity End'] as $label) {
            $this->assertStringContainsString('["'.$label.'", v]', $teks);
        }
        $this->assertStringContainsString('never the unit', $teks);
        $this->assertStringContainsString('SMALL handwriting', $teks);
    }

    public function test_centang_dari_respons_nyata_dan_tanda_ceklis_simbol(): void
    {
        $nyata = json_decode((string) file_get_contents(base_path('tests/Fixtures/pindai-waterbath-11des-tabel.json')), true);
        $c = [];
        foreach ($nyata['centang'] as $k) {
            $c[] = [$k['label'], $k['dicentang'] ? 'v' : ''];
        }
        $c[] = ['Kondisi alat: Baik', '✓'];
        $c[] = ['Kondisi alat: Tidak baik', ''];
        $hasil = PembacaLembarGemini::rapikan(['c' => $c, 'i' => [], 'tb' => []])['centang'];

        $this->assertTrue($hasil[0]['dicentang']);
        $this->assertFalse($hasil[1]['dicentang']);
        $this->assertSame(['label' => 'Kondisi alat: Baik', 'dicentang' => true, 'ragu' => false], $hasil[8]);
        $this->assertFalse($hasil[9]['dicentang']);
    }

    public function test_notasi_ilmiah_tidak_ditandai_dan_satuan_menempel_hanya_di_kolom_angka_murni(): void
    {
        $sel = fn (string $t): array => ['teks' => $t, 'kosong' => false, 'dicoret' => false, 'ragu' => false];
        $kolom = fn (array $nilai): array => ['tabel' => [['judul' => null, 'kolom' => ['v'], 'baris' => array_map(fn (string $t): array => [$sel($t)], $nilai)]]];
        $ragu = fn (array $d): array => array_map(fn (array $b): bool => $b[0]['ragu'], $d['tabel'][0]['baris']);

        // Notasi ilmiah di kolom bermantissa beda-beda: tidak ada tanda.
        $d = PembacaLembarGemini::tandaiBentukAneh($kolom(['1.5E-3', '2e-4', '3.25E-3', '4.0E-3', '5E-3', '6.1e-3']));
        $this->assertSame([false, false, false, false, false, false], $ragu($d));

        // Dicampur dengan angka biasa 1 desimal: ilmiah tetap tidak ditandai.
        $d = PembacaLembarGemini::tandaiBentukAneh($kolom(['1.1', '2.2', '3.3', '4.4', '1.5E-3', '5.5']));
        $this->assertFalse($d['tabel'][0]['baris'][4][0]['ragu']);

        // Satuan menempel di kolom angka murni: ditandai, teks tidak berubah.
        $d = PembacaLembarGemini::tandaiBentukAneh($kolom(['50.1', '50.2', '50.1C', '50.3', '50.0', '50.1']));
        $this->assertTrue($d['tabel'][0]['baris'][2][0]['ragu']);
        $this->assertSame('50.1C', $d['tabel'][0]['baris'][2][0]['teks']);

        // Kolom yang juga memuat teks lain (label): tidak dinilai.
        $d = PembacaLembarGemini::tandaiBentukAneh($kolom(['50.1', '50.2', '50.1C', 'n/a', '50.0', '50.1', 'Indikator']));
        $this->assertSame([false, false, false, false, false, false, false], $ragu($d));
    }
}
