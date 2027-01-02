<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\BacaUlangNilai;
use App\Services\Visual\Evaluasi\JalurEvaluasi;
use App\Services\Visual\Evaluasi\PembuatLembarSintetis;
use App\Services\Visual\Evaluasi\PenilaiPindai;
use App\Services\Visual\PembacaLembarGemini;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Lapisan semantik `POST /api/v1/pindai-lembar` (kunci tambahan `semantik`) + harness evaluasi sintetis.
 * Gemini SELALU di-fake; tidak ada panggilan jaringan dan tidak ada kunci sungguhan.
 * Akurasi pada lembar sintetis BUKAN akurasi tulisan tangan teknisi (belum terukur).
 */
class PindaiLembarSemantikTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pindai-lembar';

    private User $teknisi;

    private int $nomorFoto = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.api_key' => 'kunci-uji',
            'services.gemini.pindai_model' => 'gemini-3.6-flash',
            // Mode banyak panggilan (1-pass dimatikan): berkas ini menguji jalur semantik/baca ulang/baca ganda lama.
            'services.gemini.pindai_satu_pass' => false,
            'services.gemini.kuota_harian' => 150,
            'services.gemini.baca_ganda' => false,
            'services.gemini.pindai_semantik' => true,
            'services.gemini.pindai_baca_ulang' => true,
            'services.gemini.maks_paralel' => 3,
        ]);
        Cache::flush();
        $org = Organization::factory()->create();
        $this->teknisi = User::factory()->create(['role' => User::ROLE_TEKNISI, 'organization_id' => $org->id]);
    }

    private function skemaPh(): array
    {
        $registry = app(CalibrationProfileRegistry::class);

        return app(SkemaLembarPindai::class)->dariProfil($registry->untukKode('ph_meter'));
    }

    // ---- jejak: kenapa lapisan semantik kosong (kode pendek, tanpa isi)

    private function tangkapLogPindai(): TestHandler
    {
        config(['logging.channels.pindai' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug']]);
        Log::forgetChannel('pindai');

        return Log::channel('pindai')->getLogger()->getHandlers()[0];
    }

    /** @return array<string, mixed> konteks baris log `pindai-lembar-gemini` terakhir */
    private function konteksLogTerakhir(TestHandler $log): array
    {
        $baris = array_values(array_filter($log->getRecords(), fn ($r): bool => $r->message === 'pindai-lembar-gemini'));
        $this->assertNotSame([], $baris);

        return $baris[array_key_last($baris)]->context;
    }

    private function fakeSemantikDengan(mixed $balasanSemantik): void
    {
        Http::fake(function (PermintaanHttp $r) use ($balasanSemantik) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                return $balasanSemantik;
            }
            if (str_contains($sistem, 'small crop')) {
                return Http::response($this->balasan(['r' => []]));
            }

            return Http::response($this->balasan($this->jawabanLama()));
        });
    }

    public function test_log_memuat_sebab_semantik_null_bila_berhasil(): void
    {
        $log = $this->tangkapLogPindai();
        $this->fakeGemini($this->jawabanSemantik(), []);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $konteks = $this->konteksLogTerakhir($log);
        $this->assertArrayHasKey('sebab_semantik', $konteks);
        $this->assertNull($konteks['sebab_semantik']);
    }

    /** @return array<string, array{0: string, 1: array{0: int, 1: array<string, mixed>|string}}> kode sebab => [status HTTP, isi] */
    public static function kegagalanSemantik(): array
    {
        return [
            'http_400' => ['http_400', [400, '']],
            'max_tokens' => ['max_tokens', [200, ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"f":[']]], 'finishReason' => 'MAX_TOKENS']]]]],
            'jawaban_bukan_skema' => ['jawaban_bukan_skema', [200, ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"isi_rahasia_xyz":"skema"}']]], 'finishReason' => 'STOP']]]]],
        ];
    }

    /**
     * @param  array{0: int, 1: array<string, mixed>|string}  $balasan
     */
    #[DataProvider('kegagalanSemantik')]
    public function test_log_memuat_kode_sebab_semantik_per_jenis_kegagalan_tanpa_isi(string $harap, array $balasan): void
    {
        $log = $this->tangkapLogPindai();
        $this->fakeSemantikDengan(Http::response($balasan[1], $balasan[0]));
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertNull($res->json('data.semantik'));
        $konteks = $this->konteksLogTerakhir($log);
        $this->assertSame($harap, $konteks['sebab_semantik']);
        // Kode pendek, bukan isi jawaban.
        $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,40}$/', $konteks['sebab_semantik']);
        $this->assertStringNotContainsString('rahasia_xyz', json_encode($konteks));
    }

    public function test_log_sebab_semantik_profil_tak_terdeteksi_pada_deteksi_dari_foto(): void
    {
        $log = $this->tangkapLogPindai();
        Http::fake(fn () => Http::response($this->balasan(['a' => 'Alat Tak Dikenal Sama Sekali', 't' => 'Judul Asing', 'i' => [], 'tb' => []])));
        $this->kirim()->assertOk();

        $this->assertSame('profil_tak_terdeteksi', $this->konteksLogTerakhir($log)['sebab_semantik']);
    }

    public function test_nomor_baris_tercetak_di_sel_pertama_tabel_lama_tidak_ditandai_ragu(): void
    {
        $lama = ['a' => 'pH Meter', 't' => 'LK-PH', 'i' => [], 'tb' => [[
            'j' => 'Pembacaan', 'k' => ['No', 'Bacaan 1'], 'b' => [['2', '7,02'], ['3', '9,99']],
        ]]];
        Http::fake(function (PermintaanHttp $r) use ($lama) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                return Http::response($this->balasan($this->jawabanSemantik()));
            }

            return Http::response($this->balasan($sistem !== '' && str_contains($sistem, 'small crop') ? ['r' => []] : $lama));
        });
        $tabel = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data.tabel.0.baris');

        // Label "2" / "3" (nomor baris) bukan nilai yang perlu cocok; angka bacaan yang tak ada di bacaan semantik tetap ragu.
        $this->assertFalse($tabel[0][0]['ragu']);
        $this->assertFalse($tabel[1][0]['ragu']);
        $this->assertFalse($tabel[0][1]['ragu']);
        $this->assertTrue($tabel[1][1]['ragu']);
    }

    public function test_anggaran_token_semantik_naik_menurut_jumlah_sel_dan_dibatasi(): void
    {
        $maks = [];
        foreach (['ph_meter', 'jangka_sorong'] as $kode) {
            Cache::flush();
            $this->fakeGemini($this->jawabanSemantik(), []);
            $this->kirim(['kode_profil' => $kode])->assertOk();
            Http::assertSent(function (PermintaanHttp $r) use ($kode, &$maks): bool {
                if (str_contains((string) ($r->data()['system_instruction']['parts'][0]['text'] ?? ''), 'TARGET SCHEMA')) {
                    $maks[$kode] = $r->data()['generationConfig']['maxOutputTokens'];
                }

                return true;
            });
        }
        $this->assertGreaterThanOrEqual(16384, $maks['ph_meter']);
        $this->assertGreaterThan($maks['ph_meter'], $maks['jangka_sorong']);
        $this->assertLessThanOrEqual(65536, $maks['jangka_sorong']);
    }

    public function test_max_tokens_pada_semantik_tetap_memulangkan_bacaan_utama_tanpa_semantik(): void
    {
        $log = $this->tangkapLogPindai();
        $this->fakeSemantikDengan(Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"f":[{"k":"suhu']]], 'finishReason' => 'MAX_TOKENS']]]));
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertNull($res->json('data.semantik'));
        $this->assertNotEmpty($res->json('data.tabel'));
        $this->assertSame('max_tokens', $this->konteksLogTerakhir($log)['sebab_semantik']);
    }

    // ---- skema dari profil

    public function test_semantik_gagal_tidak_disimpan_foto_sama_mencoba_lagi(): void
    {
        $foto = fn () => ['foto' => UploadedFile::fake()->image('sama.jpg', 777, 1099), 'kode_profil' => 'ph_meter'];
        $semantikSehat = false;
        Http::fake(function (PermintaanHttp $r) use (&$semantikSehat) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                return $semantikSehat ? Http::response($this->balasan($this->jawabanSemantik())) : Http::response('', 400);
            }
            if (str_contains($sistem, 'small crop')) {
                return Http::response($this->balasan(['r' => []]));
            }

            return Http::response($this->balasan($this->jawabanLama()));
        });
        $kirimSama = fn () => $this->actingAs($this->teknisi->fresh())->post(self::URL, $foto(), ['Accept' => 'application/json'])->assertOk();

        $this->assertNull($kirimSama()->json('data.semantik'));
        $this->assertSame(1, $this->panggilan()['semantik']);

        // Foto SAMA diambil ulang: langkah semantik wajib dicoba lagi (hasil kosong tidak masuk cache).
        $semantikSehat = true;
        $this->assertNotNull($kirimSama()->json('data.semantik'));
        $this->assertSame(2, $this->panggilan()['semantik']);

        // Hasil LENGKAP tetap di-cache: kali ketiga tidak memanggil Gemini lagi.
        $this->assertNotNull($kirimSama()->json('data.semantik'));
        $this->assertSame(2, $this->panggilan()['semantik']);
    }

    public function test_panggilan_semantik_tidak_diulang_saat_5xx(): void
    {
        Http::fake(function (PermintaanHttp $r) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');

            return str_contains($sistem, 'TARGET SCHEMA') ? Http::response('', 503) : Http::response($this->balasan($this->jawabanLama()));
        });
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->assertNull($res->json('data.semantik'));
        // 503 pada semantik: tepat SATU panggilan (tanpa coba ulang): batas terburuk satu batas waktu, tanpa tagihan ganda.
        $this->assertSame(1, $this->panggilan()['semantik']);
    }

    public function test_tabel_kembar_dibedakan_dan_lembar_grid_punya_tabel_sasaran(): void
    {
        $registry = app(CalibrationProfileRegistry::class);
        $pembangun = app(SkemaLembarPindai::class);

        // Thermohygro: empat tabel satu tahap -> kunci unik (grup), judul kembar dibedakan satuan.
        $th = $pembangun->dariProfil($registry->untukKode('thermohygro'));
        $kunci = array_column($th['tabel'], 'key');
        $this->assertCount(4, array_unique($kunci));
        $this->assertContains('kelembaban_standar', $kunci);
        $this->assertCount(4, array_unique(array_column($th['tabel'], 'judul')));

        // Bath: tanpa `tabel`, sasaran dibangun dari grid sensor profil (tanpa titik karangan).
        $bath = $pembangun->dariProfil($registry->untukKode('bath'));
        $grid = array_column($bath['tabel'], null, 'key')['grid'];
        $this->assertSame('Termokopel 1', $grid['titik'][0]['label']);
        $this->assertSame('Suhu Ruang', end($grid['titik'])['label']);
        $this->assertNull($grid['titik'][0]['titik_ukur']);
        $this->assertSame([1, 2, 3, 4, 5], $grid['pengulangan']);
    }

    public function test_skema_dibangun_dari_definisi_lembar_profil(): void
    {
        $skema = $this->skemaPh();

        $this->assertSame('ph_meter', $skema['profil']);
        $field = array_column($skema['field'], null, 'key');
        // Field yang diketik teknisi masuk; administratif / otomatis / master tidak.
        $this->assertArrayHasKey('suhu_awal', $field);
        $this->assertSame('°C', $field['suhu_awal']['satuan']);
        $this->assertContains('suhu awal', $field['suhu_awal']['sinonim']);
        foreach (['nomor_order', 'certificate.nomor', 'equipment_id', 'equipment.nama_alat', 'teknisi.nama'] as $tidak) {
            $this->assertArrayNotHasKey($tidak, $field);
        }

        $tabel = array_column($skema['tabel'], null, 'key');
        $this->assertSame(['sebelum_adjustment', 'sesudah_adjustment'], array_keys($tabel));
        $t = $tabel['sebelum_adjustment'];
        $this->assertSame(['pembacaan', 'suhu'], array_column($t['kolom'], 'key'));
        $this->assertSame([4.0, 7.0, 10.01], array_column($t['titik'], 'titik_ukur'));
        $this->assertSame([1, 2, 3, 4, 5], $t['pengulangan']);
        $this->assertContains('hasil ukur', $t['kolom'][0]['sinonim']);
    }

    // ---- kontrak controller

    /**
     * Jawaban ringkas lama. Teks sel sengaja memuat nilai yang juga dibaca jalur semantik: dua bacaan penuh
     * yang SEPAKAT tidak memicu baca ulang.
     *
     * @return array<string, mixed>
     */
    private function jawabanLama(): array
    {
        return ['a' => 'pH Meter', 't' => 'LK-PH', 'i' => [['No. Seri', 'SN-1']], 'tb' => [[
            'j' => 'Pembacaan', 'k' => ['Titik', 'Bacaan 1'], 'b' => [['4,00', '4,01'], ['7,00', '7,02', '25,0'], ['', '25,4']],
        ]]];
    }

    /**
     * Kolom di kertas ditukar (suhu dulu), baris titik terbalik: pemetaan wajib tetap lewat kunci skema.
     *
     * @param  float  $cf  keyakinan dua sel pH (rendah = perlu baca ulang)
     */
    private function jawabanSemantik(float $cf = 0.95): array
    {
        $sel = fn (string $c, string $h, string $r, int $n, string $raw, string $st = 'terbaca', float $yakin = 0.95): array => [
            'c' => $c, 'h' => $h, 'r' => $r, 'n' => $n, 'raw' => $raw, 'st' => $st, 'cf' => $yakin, 'bb' => $raw === '' ? [] : [300, 200, 340, 280],
        ];

        return [
            'f' => [['k' => 'suhu_awal', 'raw' => '25,4', 'st' => 'terbaca', 'cf' => 0.9, 'bb' => [100, 300, 130, 420]]],
            'tb' => [['k' => 'sebelum_adjustment', 'j' => 'Before', 'h' => ['Temp 1', 'pH 1', 'Titik'], 'c' => [
                $sel('suhu', 'Temp 1', '7,00', 1, '25,0'),
                $sel('pembacaan', 'pH 1', '7,00', 1, '7,02', 'terbaca', $cf),
                $sel('pembacaan', 'pH 1', '4,00', 1, '4,01', 'terbaca', $cf),
                $sel('pembacaan', 'pH 2', '4,00', 2, '', 'kosong'),
            ]]],
        ];
    }

    private function balasan(array $isi): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($isi)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]];
    }

    /**
     * Fake yang membedakan tiga jenis panggilan dari isi permintaannya.
     *
     * @param  array<int, string>|null  $bacaUlang  id => teks; null = panggilan baca ulang gagal (500)
     */
    private function fakeGemini(?array $semantik, ?array $bacaUlang): void
    {
        Http::fake(function (PermintaanHttp $r) use ($semantik, $bacaUlang) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                // 400 (bukan 5xx): tidak memicu coba ulang HTTP, jadi hitungan panggilan tetap satu.
                return $semantik === null ? Http::response('', 400) : Http::response($this->balasan($semantik));
            }
            if (str_contains($sistem, 'small crop')) {
                return $bacaUlang === null ? Http::response('', 500)
                    : Http::response($this->balasan(['r' => array_map(fn (int $i, string $t): array => ['i' => $i, 't' => $t], array_keys($bacaUlang), $bacaUlang)]));
            }

            return Http::response($this->balasan($this->jawabanLama()));
        });
    }

    /** @return array{utama: int, semantik: int, baca_ulang: int} jumlah panggilan HTTP per jenis yang benar-benar terkirim */
    private function panggilan(): array
    {
        $h = ['utama' => 0, 'semantik' => 0, 'baca_ulang' => 0];
        foreach (Http::recorded() as [$r]) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            $h[str_contains($sistem, 'TARGET SCHEMA') ? 'semantik' : (str_contains($sistem, 'small crop') ? 'baca_ulang' : 'utama')]++;
        }

        return $h;
    }

    private function kirim(array $payload = []): TestResponse
    {
        return $this->actingAs($this->teknisi->fresh())->post(self::URL, array_merge([
            'foto' => UploadedFile::fake()->image('lembar.jpg', 800 + ++$this->nomorFoto, 1100),
        ], $payload), ['Accept' => 'application/json']);
    }

    public function test_kunci_lama_tidak_berubah_dan_semantik_ditambahkan_per_kunci_skema(): void
    {
        $this->fakeGemini($this->jawabanSemantik(), []);
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $data = $res->json('data');
        // Kunci kontrak lama utuh.
        $this->assertSame('pH Meter', $data['nama_alat']);
        $this->assertSame([['label' => 'No. Seri', 'nilai' => 'SN-1', 'ragu' => false]], $data['identitas']);
        $this->assertSame(['Titik', 'Bacaan 1'], $data['tabel'][0]['kolom']);
        $c = fn (?string $t): array => ['teks' => $t, 'kosong' => $t === null, 'dicoret' => false, 'ragu' => false];
        $this->assertSame([
            [$c('4,00'), $c('4,01')],
            [$c('7,00'), $c('7,02'), $c('25,0')],
            [$c(null), $c('25,4')],
        ], $data['tabel'][0]['baris']);
        foreach (['model', 'durasi_ms', 'token_masuk', 'token_keluar'] as $k) {
            $this->assertArrayHasKey($k, $data);
        }

        // Kunci tambahan: pemetaan lewat kunci skema, bukan bentuk tabel.
        $sem = $data['semantik'];
        $this->assertSame('ph_meter', $sem['profil']);
        $this->assertSame('25,4', $sem['bidang']['suhu_awal']['raw_text']);
        $sel = $sem['tabel'][0]['sel'];
        $this->assertSame('sebelum_adjustment', $sem['tabel'][0]['key']);
        $this->assertEquals(['suhu', 7.0, 25.0], [$sel[0]['kolom'], $sel[0]['titik_ukur'], $sel[0]['nilai']]);
        $this->assertEquals(['pembacaan', 4.0, 4.01], [$sel[2]['kolom'], $sel[2]['titik_ukur'], $sel[2]['nilai']]);
        $this->assertSame(['kosong', null], [$sel[3]['status'], $sel[3]['nilai']]);
        $this->assertFalse($sel[2]['ragu']);
        // Dua bacaan penuh sepakat dan yakin: TIDAK ada baca ulang. Token = 2 panggilan x 1000.
        $this->assertSame('selesai', $sem['baca_ulang']);
        $this->assertSame(2000, $data['token_masuk']);
    }

    // ---- biaya: jumlah panggilan Gemini per foto

    public function test_terbaik_dua_panggilan_foto_penuh_tanpa_baca_ulang(): void
    {
        $this->fakeGemini($this->jawabanSemantik(), []);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->assertSame(['utama' => 1, 'semantik' => 1, 'baca_ulang' => 0], $this->panggilan());
        Http::assertSentCount(2);
    }

    public function test_semantik_menggantikan_baca_ganda_jadi_tetap_dua_panggilan_penuh_seperti_main(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $this->fakeGemini($this->jawabanSemantik(), []);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        // Bukan 3: tidak ada run kedua yang diulang.
        $this->assertSame(['utama' => 1, 'semantik' => 1, 'baca_ulang' => 0], $this->panggilan());
    }

    public function test_tipikal_satu_baca_ulang_batch_hanya_untuk_nilai_yang_perlu(): void
    {
        // Dua sel pH yakin rendah (0,3) -> dua potongan, SATU panggilan; sel lain tidak dibaca ulang.
        $this->fakeGemini($this->jawabanSemantik(0.3), [1 => '7,02', 2 => '4,01']);
        $sem = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data.semantik');

        $this->assertSame(['utama' => 1, 'semantik' => 1, 'baca_ulang' => 1], $this->panggilan());
        Http::assertSent(function (PermintaanHttp $r): bool {
            if (! str_contains((string) ($r->data()['system_instruction']['parts'][0]['text'] ?? ''), 'small crop')) {
                return false;
            }
            $gambar = array_filter($r->data()['contents'][0]['parts'], fn (array $p): bool => isset($p['inline_data']));

            return count($gambar) === 2 && $r->url() !== '' && str_contains($r->url(), 'gemini-3.6-flash')
                && ($r->data()['generationConfig']['thinkingConfig'] ?? null) === ['thinkingLevel' => 'minimal']
                && $r->data()['generationConfig']['maxOutputTokens'] < 1000;
        });
        // Sepakat dengan bacaan pertama: nilai tetap, tetap ragu karena keyakinan rendah.
        $this->assertSame('selesai', $sem['baca_ulang']);
        $this->assertSame('7,02', $sem['tabel'][0]['sel'][1]['baca_ulang']);
    }

    public function test_nilai_tak_disepakati_dua_bacaan_penuh_atau_dicoret_ikut_dibaca_ulang(): void
    {
        $semantik = $this->jawabanSemantik();
        // Bacaan semantik 7,07 tidak ada di bacaan penuh pertama (7,02) -> tidak sepakat -> dibaca ulang.
        $semantik['tb'][0]['c'][1]['raw'] = '7,07';
        $this->fakeGemini($semantik, [1 => '7,02']);
        $sem = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data.semantik');

        $this->assertSame(1, $this->panggilan()['baca_ulang']);
        $sel = $sem['tabel'][0]['sel'][1];
        $this->assertContains('beda_bacaan_penuh', $sel['alasan']);
        $this->assertContains('baca_ulang_beda', $sel['alasan']);
        $this->assertSame(7.07, $sel['nilai']);
    }

    public function test_semantik_gagal_dengan_baca_ganda_tidak_menambah_panggilan_dan_semua_ragu(): void
    {
        config(['services.gemini.baca_ganda' => true]);
        $this->fakeGemini(null, []);
        $data = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data');

        $this->assertSame(['utama' => 1, 'semantik' => 1, 'baca_ulang' => 0], $this->panggilan());
        $this->assertNull($data['semantik']);
        $this->assertTrue($data['tabel'][0]['baris'][0][1]['ragu']);
    }

    public function test_tanpa_semantik_baca_ganda_lama_tetap_dua_panggilan(): void
    {
        config(['services.gemini.baca_ganda' => true, 'services.gemini.pindai_semantik' => false]);
        $this->fakeGemini($this->jawabanSemantik(), []);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->assertSame(['utama' => 2, 'semantik' => 0, 'baca_ulang' => 0], $this->panggilan());
    }

    // ---- kuota per panggilan HTTP

    public function test_kuota_dihitung_per_panggilan_http_bukan_per_foto_dan_dirinci_per_jenis(): void
    {
        config(['services.gemini.kuota_harian' => 10]);
        $this->fakeGemini($this->jawabanSemantik(0.3), [1 => '7,02', 2 => '4,01']);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertSame([
            'panggilan_hari' => 3, 'panggilan_utama_hari' => 1, 'panggilan_semantik_hari' => 1,
            'panggilan_baca_ulang_hari' => 1, 'kuota_harian' => 10, 'panggilan_bulan' => 0, 'kuota_bulanan' => 0,
        ], app(PembacaLembarGemini::class)->hitunganHarian());
    }

    public function test_baca_ganda_tanpa_semantik_memakan_dua_jatah(): void
    {
        config(['services.gemini.kuota_harian' => 10, 'services.gemini.baca_ganda' => true, 'services.gemini.pindai_semantik' => false]);
        $this->fakeGemini(null, null);
        $this->kirim()->assertOk();
        $this->assertSame(2, app(PembacaLembarGemini::class)->hitunganHarian()['panggilan_hari']);
    }

    public function test_jatah_kurang_untuk_semantik_turun_ke_perilaku_lama_bukan_500(): void
    {
        // Sisa 1: semantik (butuh 2) ditolak; jalur lama (baca ganda mati = 1 panggilan) masih muat.
        config(['services.gemini.kuota_harian' => 1]);
        $this->fakeGemini($this->jawabanSemantik(), []);
        $data = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data');

        $this->assertArrayNotHasKey('semantik', $data);
        $this->assertSame(['utama' => 1, 'semantik' => 0, 'baca_ulang' => 0], $this->panggilan());
        $this->assertSame(1, app(PembacaLembarGemini::class)->hitunganHarian()['panggilan_hari']);
    }

    public function test_kuota_habis_untuk_baca_ulang_turun_mulus_nilai_ragu_dan_tanpa_panggilan_ketiga(): void
    {
        config(['services.gemini.kuota_harian' => 2]);
        $this->fakeGemini($this->jawabanSemantik(0.3), [1 => '7,02', 2 => '4,01']);
        $sem = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data.semantik');

        $this->assertSame(['utama' => 1, 'semantik' => 1, 'baca_ulang' => 0], $this->panggilan());
        $this->assertSame('gagal', $sem['baca_ulang']);
        $this->assertTrue($sem['tabel'][0]['sel'][1]['ragu']);
        $this->assertEquals(7.02, $sem['tabel'][0]['sel'][1]['nilai']);
        $this->assertSame(2, app(PembacaLembarGemini::class)->hitunganHarian()['panggilan_hari']);
    }

    public function test_kuota_habis_total_503_tanpa_panggilan_dan_jatah_tidak_bocor(): void
    {
        config(['services.gemini.kuota_harian' => 2]);
        $this->fakeGemini($this->jawabanSemantik(), []);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->kirim(['kode_profil' => 'ph_meter'])->assertStatus(503)->assertJsonPath('kode', 'pembaca_awan_tidak_aktif');
        Http::assertSentCount(2);
        // Yang ditolak tidak menambah hitungan.
        $this->assertSame(2, app(PembacaLembarGemini::class)->hitunganHarian()['panggilan_hari']);
    }

    // ---- cache hasil

    public function test_foto_sama_dikirim_ulang_tidak_dibayar_dua_kali(): void
    {
        config(['services.gemini.kuota_harian' => 10]);
        $this->fakeGemini($this->jawabanSemantik(0.3), [1 => '7,02', 2 => '4,01']);
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $kirim = fn () => $this->actingAs($this->teknisi->fresh())->post(self::URL, [
            'foto' => UploadedFile::fake()->createWithContent('sama.png', $png), 'kode_profil' => 'ph_meter',
        ], ['Accept' => 'application/json']);

        $a = $kirim()->assertOk();
        $this->assertSame(3, $this->jumlahHttp());
        $b = $kirim()->assertOk();

        $this->assertSame(3, $this->jumlahHttp(), 'foto sama + profil sama + mode sama tidak boleh memanggil Gemini lagi');
        $this->assertSame(3, app(PembacaLembarGemini::class)->hitunganHarian()['panggilan_hari']);
        $this->assertSame($a->json('data.semantik'), $b->json('data.semantik'));
        $this->assertSame(0, $b->json('data.token_masuk'));

        // Mode beda (tanpa profil) = isi jawaban beda = kunci beda.
        $this->actingAs($this->teknisi->fresh())->post(self::URL, ['foto' => UploadedFile::fake()->createWithContent('sama.png', $png)], ['Accept' => 'application/json'])->assertOk();
        $this->assertGreaterThan(3, $this->jumlahHttp());
    }

    private function jumlahHttp(): int
    {
        return count(Http::recorded());
    }

    public function test_tanpa_profil_dikenal_responsnya_persis_kontrak_lama_tanpa_kunci_semantik(): void
    {
        $this->fakeGemini(null, null);
        $data = $this->kirim(['petunjuk_alat' => 'Alat Tak Dikenal XYZ'])->assertOk()->json('data');
        $this->assertArrayNotHasKey('semantik', $data);
        Http::assertSentCount(1);
    }

    public function test_semantik_dimatikan_lewat_config_tidak_menambah_panggilan(): void
    {
        config(['services.gemini.pindai_semantik' => false]);
        $this->fakeGemini($this->jawabanSemantik(), []);
        $data = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data');
        $this->assertArrayNotHasKey('semantik', $data);
        Http::assertSentCount(1);
    }

    public function test_panggilan_semantik_gagal_menjatuhkan_hanya_lapisan_ini(): void
    {
        $this->fakeGemini(null, []);
        $data = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data');
        $this->assertNull($data['semantik']);
        $this->assertSame('pH Meter', $data['nama_alat']);
        $this->assertCount(3, $data['tabel'][0]['baris']);
    }

    public function test_baca_ulang_beda_atau_tak_dijawab_menandai_ragu_tanpa_mengubah_nilai(): void
    {
        // Dua sel pH perlu baca ulang: id 1 (7,02) dibaca ulang 1,02; id 2 (4,01) tidak dijawab.
        $this->fakeGemini($this->jawabanSemantik(0.3), [1 => '1,02']);
        $sem = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data.semantik');
        $sel = $sem['tabel'][0]['sel'];

        $this->assertFalse($sem['bidang']['suhu_awal']['ragu']);
        $this->assertTrue($sel[1]['ragu']);
        $this->assertEqualsWithDelta(7.02, $sel[1]['nilai'], 1e-12);
        $this->assertSame('1,02', $sel[1]['baca_ulang']);
        $this->assertContains('baca_ulang_beda', $sel[1]['alasan']);
        $this->assertContains('baca_ulang_tidak_ada', $sel[2]['alasan']);
    }

    public function test_baca_ulang_gagal_total_menandai_nilai_yang_perlu_ragu_nilai_tetap(): void
    {
        $this->fakeGemini($this->jawabanSemantik(0.3), null);
        $sem = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data.semantik');
        $this->assertSame('gagal', $sem['baca_ulang']);
        $this->assertTrue($sem['tabel'][0]['sel'][2]['ragu']);
        $this->assertEqualsWithDelta(4.01, $sem['tabel'][0]['sel'][2]['nilai'], 1e-12);
    }

    public function test_baca_ulang_dimatikan_tidak_ada_panggilan_ketiga(): void
    {
        config(['services.gemini.pindai_baca_ulang' => false]);
        $this->fakeGemini($this->jawabanSemantik(0.3), []);
        $sem = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->json('data.semantik');
        Http::assertSentCount(2);
        $this->assertSame('tidak_aktif', $sem['baca_ulang']);
    }

    public function test_permintaan_semantik_membawa_skema_suhu_nol_dan_potongan_dikirim_sebagai_jpeg(): void
    {
        $this->fakeGemini($this->jawabanSemantik(0.3), [1 => '7,02', 2 => '4,01']);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        Http::assertSent(function (PermintaanHttp $r): bool {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (! str_contains($sistem, 'TARGET SCHEMA')) {
                return false;
            }

            return str_contains($sistem, 'pembacaan = "pH"')
                && str_contains($sistem, 'also printed as:')
                && str_contains($sistem, 'LIST OF FIELDS')
                && $r->data()['generationConfig']['temperature'] === 0
                && isset($r->data()['generationConfig']['responseJsonSchema']['properties']['tb'])
                && $r->header('x-goog-api-key')[0] === 'kunci-uji';
        });
        Http::assertSent(fn (PermintaanHttp $r): bool => str_contains((string) ($r->data()['system_instruction']['parts'][0]['text'] ?? ''), 'small crop')
            && ($r->data()['contents'][0]['parts'][1]['inline_data']['mime_type'] ?? null) === 'image/jpeg'
            && $r->data()['generationConfig']['temperature'] === 0);
    }

    // ---- harness sintetis

    public function test_lembar_sintetis_valid_bbox_dalam_gambar_dan_tata_letak_berubah_antar_benih(): void
    {
        $pembuat = app(PembuatLembarSintetis::class);
        $urutanKolom = [];
        foreach (range(1, 8) as $benih) {
            $l = $pembuat->buat($benih);
            $img = imagecreatefromstring($l['png']);
            $this->assertNotFalse($img);
            $urutanKolom[] = implode('|', $l['tata']['kolom']);
            foreach ($l['label']['sel'] as $s) {
                if ($s['raw'] === null) {
                    $this->assertNull($s['bbox']);

                    continue;
                }
                [$y0, $x0, $y1, $x1] = $s['bbox'];
                $this->assertTrue($y1 > $y0 && $x1 > $x0, "benih {$benih}");
                $this->assertNotNull(BacaUlangNilai::potong($l['png'], ['x0' => $x0 / 1000, 'y0' => $y0 / 1000, 'x1' => $x1 / 1000, 'y1' => $y1 / 1000]));
            }
        }
        $this->assertGreaterThan(3, count(array_unique($urutanKolom)), 'tata letak harus bervariasi');
        // Deterministik per benih.
        $this->assertSame($pembuat->buat(5)['label'], $pembuat->buat(5)['label']);
    }

    public function test_harness_pembaca_jujur_akurasi_penuh_dan_nol_halusinasi_di_semua_tata_letak(): void
    {
        $jalur = app(JalurEvaluasi::class);
        $berisi = 0;
        $kosong = 0;
        foreach (range(1, 15) as $benih) {
            $h = $jalur->simulasi($benih);
            $this->assertSame([], $h['rincian'], "benih {$benih}: ".json_encode($h['rincian']));
            $this->assertSame(0, $h['halusinasi']);
            $this->assertEqualsWithDelta(1.0, $h['akurasi'], 1e-12);
            $berisi += $h['berisi'];
            $kosong += $h['kosong'];
        }
        // Set uji memang memuat sel berisi, kosong, dan koreksi (bukan lulus karena kosong semua).
        $this->assertGreaterThan(100, $berisi);
        $this->assertGreaterThan(5, $kosong);
    }

    public function test_harness_halusinasi_disuntikkan_tidak_pernah_lolos_tanpa_ragu(): void
    {
        $jalur = app(JalurEvaluasi::class);
        $halusinasi = 0;
        foreach (range(1, 15) as $benih) {
            $h = $jalur->simulasi($benih, ['halusinasi']);
            $halusinasi += $h['halusinasi'];
            $this->assertSame(0, $h['halusinasi_diam'], "benih {$benih}");
        }
        // Penilai memang melihat halusinasinya (suntikan bekerja), baca ulang yang menandainya ragu.
        $this->assertGreaterThan(0, $halusinasi);
    }

    public function test_harness_salah_baca_disuntikkan_selalu_ditandai_ragu(): void
    {
        $jalur = app(JalurEvaluasi::class);
        $salah = 0;
        foreach (range(1, 15) as $benih) {
            $h = $jalur->simulasi($benih, ['salah_baca']);
            $this->assertSame(0, $h['salah_diam'], "benih {$benih}: ".json_encode($h['rincian']));
            $salah += $h['salah'];
        }
        // Penilai melihat salah-bacanya (suntikan bekerja); baca ulang + silang bacaan yang menandainya ragu.
        $this->assertGreaterThan(0, $salah);
    }

    public function test_harness_semua_kesalahan_sekaligus_tak_ada_yang_lolos_tanpa_ragu(): void
    {
        $jalur = app(JalurEvaluasi::class);
        $salah = 0;
        $hilang = 0;
        foreach (range(1, 15) as $benih) {
            $h = $jalur->simulasi($benih, ['salah_baca', 'tanpa_bbox', 'bukan_angka']);
            $this->assertSame(0, $h['salah_diam'], "benih {$benih}: ".json_encode($h['rincian']));
            $this->assertSame(0, $h['halusinasi_diam']);
            $salah += $h['salah'];
            $hilang += $h['hilang'];
        }
        $this->assertGreaterThan(0, $salah);
        // Nilai tanpa bbox / bukan angka murni tidak terisi (hilang), bukan diisi sembarang.
        $this->assertGreaterThan(0, $hilang);
    }

    public function test_harness_nilai_tanpa_bbox_atau_bukan_angka_tidak_terisi(): void
    {
        $jalur = app(JalurEvaluasi::class);
        $hilang = 0;
        foreach (range(1, 15) as $benih) {
            $h = $jalur->simulasi($benih, ['tanpa_bbox', 'bukan_angka']);
            $this->assertSame(0, $h['salah'], "benih {$benih}: ".json_encode($h['rincian']));
            $this->assertSame(0, $h['halusinasi']);
            $hilang += $h['hilang'];
        }
        // Nilai tanpa bbox / bukan angka murni tidak terisi (hilang), bukan diisi sembarang.
        $this->assertGreaterThan(0, $hilang);
    }

    public function test_perintah_evaluasi_live_tanpa_kunci_berhenti_tanpa_panggilan(): void
    {
        config(['services.gemini.api_key' => '']);
        Http::fake();
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_live_berhenti_sebelum_gemini_bila_skema_profil_tak_terbangun(): void
    {
        // Database belum termigrasi: skema profil null. Dulu live() tetap mengirim ke Gemini tanpa bagian semantik
        // sehingga akurasinya 0% tanpa galat. Sekarang harus berhenti sebelum panggilan pertama.
        $this->mock(SkemaLembarPindai::class, fn ($m) => $m->shouldReceive('dariProfil')->andReturnNull());
        Http::fake();

        $galat = null;
        try {
            app(JalurEvaluasi::class)->live(1, app(PembacaLembarGemini::class));
        } catch (\Throwable $e) {
            $galat = $e;
        }

        $this->assertNotNull($galat, 'live() harus melempar galat bila skema profil null.');
        $this->assertInstanceOf(\RuntimeException::class, $galat);
        $this->assertStringContainsString('Skema profil tidak terbangun', $galat->getMessage());
        Http::assertNothingSent();
    }

    public function test_perintah_evaluasi_simulasi_berhasil_tanpa_jaringan(): void
    {
        Http::fake();
        $this->artisan('pindai:evaluasi', ['--n' => 3])->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_perintah_evaluasi_live_dengan_semantik_mati_berhenti_sebelum_gemini(): void
    {
        // Tanpa lapisan semantik tidak ada yang dinilai. Dulu panggilan utama tetap dikirim dan hasilnya 0% tanpa galat.
        config(['services.gemini.pindai_semantik' => false]);
        $this->fakeGemini($this->jawabanSemantik(), []);
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_live_semantik_gagal_mode_banyak_panggilan_tidak_lolos_sebagai_nol_persen(): void
    {
        // Utama terbaca, semantik HTTP 400. Dulu data.semantik null, semua sel "hilang", akurasi 0% dengan exit 0.
        $this->fakeGemini(null, null);
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])->assertFailed();
    }

    public function test_live_gagal_mode_satu_pass_tidak_lolos_sebagai_nol_persen(): void
    {
        // Jalur 1-pass (bawaan produksi): galat Gemini menjadi PembacaAwanGagal, dulu dihitung gagal tanpa membuat exit gagal.
        config(['services.gemini.pindai_satu_pass' => true]);
        Http::fake(['*' => Http::response('', 400)]);
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])->assertFailed();
    }

    public function test_live_satu_pass_jawaban_rusak_tidak_lolos_sebagai_nol_persen(): void
    {
        // 1-pass, Gemini menjawab 200 tapi isinya bukan JSON. Dulu jawabanKosong -> semantik null -> 0% dengan exit 0.
        config(['services.gemini.pindai_satu_pass' => true]);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"a": ']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]])]);
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])
            ->expectsOutputToContain('0 lembar gagal dan 1 tanpa bacaan semantik')
            ->assertFailed();
    }

    public function test_perintah_evaluasi_live_skema_tak_terbangun_berhenti_tanpa_panggilan_gemini(): void
    {
        // Database belum termigrasi: live() melempar RuntimeException sebelum panggilan pertama. Command tidak menangkapnya,
        // jadi galat naik sebagai exception dan CLI keluar non-0 (bukan 0% diam-diam). Tes ini mengunci perilaku HEAD.
        $this->mock(SkemaLembarPindai::class, fn ($m) => $m->shouldReceive('dariProfil')->andReturnNull());
        Http::fake();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Skema profil tidak terbangun');
        try {
            $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])->run();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_live_semantik_tanpa_sel_cocok_label_tidak_lolos_sebagai_nol_persen(): void
    {
        // Semantik terbentuk (bukan null), tetapi tidak ada satu pun sel yang cocok dengan label: semua sel berisi "hilang".
        // Dulu bacaan seperti ini masuk akurasi sebagai 0% dengan exit 0. Sekarang lembar dihitung "tidak terbaca" dan exit gagal.
        $this->fakeGemini([
            'f' => [],
            'tb' => [['k' => 'tabel_tak_dikenal', 'j' => 'Tabel Lain', 'h' => ['Kolom Asing'], 'c' => [
                ['c' => 'kolom_asing', 'h' => 'Kolom Asing', 'r' => '1', 'n' => 1, 'raw' => '12,3', 'st' => 'terbaca', 'cf' => 0.95, 'bb' => [300, 200, 340, 280]],
            ]]],
        ], []);
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])
            ->expectsOutputToContain('1 tanpa bacaan semantik')
            ->assertFailed();
    }

    public function test_perintah_evaluasi_simulasi_salah_tanpa_ragu_membuat_exit_gagal(): void
    {
        // Nilai keluar beda dari label tanpa ditandai ragu = jawaban diam-diam salah. Exit gagal walau halusinasi nol.
        $this->mock(JalurEvaluasi::class, fn ($m) => $m->shouldReceive('simulasi')->once()->andReturn($this->metrikSimulasi(salah: 1, salahDiam: 1)));
        $this->artisan('pindai:evaluasi', ['--n' => 1])
            ->expectsOutputToContain('1 salah tanpa ragu')
            ->assertFailed();
    }

    public function test_perintah_evaluasi_simulasi_salah_yang_ditandai_ragu_tetap_lolos(): void
    {
        // Jawaban salah yang model tandai ragu tidak menggagalkan exit: ketidakyakinannya sudah tercatat.
        $this->mock(JalurEvaluasi::class, fn ($m) => $m->shouldReceive('simulasi')->once()->andReturn($this->metrikSimulasi(salah: 1, salahDiam: 0)));
        $this->artisan('pindai:evaluasi', ['--n' => 1])->assertSuccessful();
    }

    /**
     * Hasil satu lembar dalam bentuk [JalurEvaluasi::simulasi]: tiga sel berisi, satu kosong; `salah` sel berisi beda dari label.
     *
     * @return array<string, mixed>
     */
    private function metrikSimulasi(int $salah, int $salahDiam, int $halusinasiDiam = 0): array
    {
        return [
            'jumlah' => 4, 'berisi' => 3, 'benar' => 3 - $salah, 'salah' => $salah, 'salah_diam' => $salahDiam,
            'hilang' => 0, 'kosong' => 1, 'kosong_benar' => 1 - $halusinasiDiam, 'halusinasi' => $halusinasiDiam, 'halusinasi_diam' => $halusinasiDiam,
            'akurasi' => round(100 * (3 - $salah) / 3, 1), 'rincian' => [], 'semantik' => [], 'tata' => [],
        ];
    }

    public function test_perintah_evaluasi_simulasi_halusinasi_tanpa_ragu_membuat_exit_gagal(): void
    {
        // Nilai di sel berlabel kosong tanpa ditandai ragu = jawaban diam-diam salah, sama beratnya dengan salah tanpa ragu.
        $this->mock(JalurEvaluasi::class, fn ($m) => $m->shouldReceive('simulasi')->once()->andReturn($this->metrikSimulasi(salah: 0, salahDiam: 0, halusinasiDiam: 1)));
        $this->artisan('pindai:evaluasi', ['--n' => 1])
            ->expectsOutputToContain('1 halusinasi tanpa ragu')
            ->assertFailed();
    }

    public function test_perintah_evaluasi_live_salah_tanpa_ragu_membuat_exit_gagal_walau_lembar_terbaca(): void
    {
        // Gerbang salah_diam berlaku juga di --live: lembar yang terbaca tetap gagal bila ada jawaban diam-diam salah.
        $this->mock(JalurEvaluasi::class, fn ($m) => $m->shouldReceive('live')->once()->andReturn(
            $this->metrikSimulasi(salah: 1, salahDiam: 1) + ['semantik_terbaca' => true, 'token_masuk' => 0, 'token_keluar' => 0],
        ));
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1])
            ->expectsOutputToContain('1 salah tanpa ragu')
            ->assertFailed();
    }

    public function test_penilai_keluaran_tanpa_sel_label_dihitung_halusinasi(): void
    {
        // Label hanya punya satu sel berisi. Keluaran menambah nilai di pengulangan 5, di tabel lain, dan di bidang yang
        // tidak ada di label. Dulu ketiganya tidak pernah dinilai, jadi lembar seperti ini lolos dengan exit 0.
        $label = ['profil' => 'ph_meter', 'tabel' => 'sebelum_adjustment', 'bidang' => [], 'sel' => [
            ['kolom' => 'pembacaan', 'titik' => 4.0, 'n' => 1, 'raw' => '4,01', 'bbox' => null],
        ]];
        $sel = fn (int $n, string $teks): array => [
            'kolom' => 'pembacaan', 'titik_ukur' => 4.0, 'pengulangan' => $n, 'raw_text' => $teks, 'nilai' => (float) str_replace(',', '.', $teks), 'ragu' => false,
        ];
        $semantik = [
            'tabel' => [
                ['key' => 'sebelum_adjustment', 'sel' => [$sel(1, '4,01'), $sel(5, '9,99')]],
                ['key' => 'sesudah_adjustment', 'sel' => [$sel(1, '4,00')]],
            ],
            'bidang' => ['suhu_awal' => ['raw_text' => '25,0', 'nilai' => 25.0, 'ragu' => false]],
        ];

        $h = PenilaiPindai::nilai($label, $semantik);

        $this->assertSame(1, $h['benar']);
        $this->assertSame(3, $h['halusinasi']);
        $this->assertSame(3, $h['halusinasi_diam']);
    }

    public function test_penilai_keluaran_tanpa_sel_label_yang_ditandai_ragu_bukan_halusinasi_diam(): void
    {
        $label = ['profil' => 'ph_meter', 'tabel' => 'sebelum_adjustment', 'bidang' => [], 'sel' => []];
        $semantik = ['tabel' => [['key' => 'sebelum_adjustment', 'sel' => [
            ['kolom' => 'pembacaan', 'titik_ukur' => 4.0, 'pengulangan' => 1, 'raw_text' => '4,01', 'nilai' => 4.01, 'ragu' => true],
        ]]], 'bidang' => []];

        $h = PenilaiPindai::nilai($label, $semantik);

        $this->assertSame(1, $h['halusinasi']);
        $this->assertSame(0, $h['halusinasi_diam']);
    }

    public function test_penilai_jawaban_ganda_untuk_satu_sel_kelebihannya_dihitung_halusinasi(): void
    {
        // Satu sel label dijawab dua kali. Satu jawaban ikut dinilai; jawaban kelebihan tidak boleh hilang tanpa jejak.
        $label = ['profil' => 'ph_meter', 'tabel' => 'sebelum_adjustment', 'bidang' => [], 'sel' => [
            ['kolom' => 'pembacaan', 'titik' => 4.0, 'n' => 1, 'raw' => '4,01', 'bbox' => null],
        ]];
        $sel = ['kolom' => 'pembacaan', 'titik_ukur' => 4.0, 'pengulangan' => 1, 'raw_text' => '4,01', 'nilai' => 4.01, 'ragu' => false];
        $semantik = ['tabel' => [['key' => 'sebelum_adjustment', 'sel' => [$sel, $sel]]], 'bidang' => []];

        $h = PenilaiPindai::nilai($label, $semantik);

        $this->assertSame(1, $h['benar']);
        $this->assertSame(1, $h['halusinasi']);
        $this->assertSame(1, $h['halusinasi_diam']);
    }

    public function test_live_hanya_bidang_terjawab_tanpa_sel_tabel_tidak_dihitung_terbaca(): void
    {
        // Dulu jawaban bidang saja (suhu_awal) membuat lembar "terbaca" walau seluruh tabel kosong: lembar masuk akurasi
        // sebagai hampir 0% dengan exit 0. Sekarang lembar yang punya sel tabel berisi wajib menjawab minimal satu sel tabel.
        ['benih' => $benih, 'label' => $label] = $this->benihBerisiSuhuDanTabel();
        $this->fakeGemini(['f' => [['k' => 'suhu_awal', 'raw' => (string) $label['bidang']['suhu_awal']['raw'], 'st' => 'terbaca', 'cf' => 0.95, 'bb' => [100, 300, 130, 420]]], 'tb' => []], []);
        $this->artisan('pindai:evaluasi', ['--live' => true, '--n' => 1, '--seed' => $benih])
            ->expectsOutputToContain('1 tanpa bacaan semantik')
            ->assertFailed();
    }

    /**
     * Benih pertama (dari 1) yang label-nya punya suhu awal DAN minimal satu sel tabel berisi.
     *
     * @return array{benih: int, label: array<string, mixed>}
     */
    private function benihBerisiSuhuDanTabel(): array
    {
        $pembuat = app(PembuatLembarSintetis::class);
        for ($benih = 1; $benih <= 20; $benih++) {
            $label = $pembuat->buat($benih)['label'];
            $adaSel = false;
            foreach ($label['sel'] as $s) {
                $adaSel = $adaSel || $s['raw'] !== null;
            }
            if ($label['bidang']['suhu_awal']['raw'] !== null && $adaSel) {
                return ['benih' => $benih, 'label' => $label];
            }
        }

        throw new \RuntimeException('Tidak ada benih 1-20 dengan suhu awal dan sel tabel terisi.');
    }
}
