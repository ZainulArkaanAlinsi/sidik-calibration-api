<?php

namespace Tests\Unit;

use App\Services\Visual\PembacaLembarGemini;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Tests\TestCase;

/**
 * Salinan jawaban mentah model (alat evaluasi lokal) memuat tulisan lembar kerja: tidak boleh sampai ke disk produksi.
 */
class DumpJawabanMentahAmanTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dump-uji-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $b) {
            @unlink($b);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function dump(): void
    {
        $resp = new Response(new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
            'candidates' => [['content' => ['parts' => [['text' => '{"x":"Nama Fiktif"}']]]]],
        ])));
        $m = new \ReflectionMethod(PembacaLembarGemini::class, 'dumpJawabanMentah');
        $m->invoke(app(PembacaLembarGemini::class), $resp);
    }

    private function berkas(): array
    {
        return glob($this->dir.DIRECTORY_SEPARATOR.'*.json') ?: [];
    }

    public function test_tanpa_konfigurasi_tidak_menulis_apa_pun(): void
    {
        config(['services.gemini.pindai_dump_jawaban_dir' => '']);
        $this->dump();
        $this->assertFalse(is_dir($this->dir));
    }

    public function test_non_produksi_dengan_dir_menulis_berkas_unik(): void
    {
        config(['services.gemini.pindai_dump_jawaban_dir' => $this->dir]);
        $this->dump();
        $this->dump();
        $this->assertCount(2, $this->berkas());
        $this->assertStringContainsString('Nama Fiktif', (string) file_get_contents($this->berkas()[0]));
    }

    public function test_produksi_tidak_menulis_walau_dir_disetel(): void
    {
        $this->app['env'] = 'production';
        config(['services.gemini.pindai_dump_jawaban_dir' => $this->dir]);
        $this->dump();
        $this->assertFalse(is_dir($this->dir));
    }

    public function test_batas_jumlah_berkas(): void
    {
        config(['services.gemini.pindai_dump_jawaban_dir' => $this->dir, 'services.gemini.pindai_dump_jawaban_maks_berkas' => 2]);
        for ($i = 0; $i < 5; $i++) {
            $this->dump();
        }
        $this->assertCount(2, $this->berkas());
    }

    private function olahSemantik(): array
    {
        $resp = new Response(new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{"f":[],"tb":[]}']]]]],
        ])));
        $skema = ['profil' => 'uji', 'field' => [], 'tabel' => []];
        $m = new \ReflectionMethod(PembacaLembarGemini::class, 'olahSemantik');

        return $m->invoke(app(PembacaLembarGemini::class), $resp, $skema, null);
    }

    public function test_jawaban_mentah_di_respons_hanya_bila_env_menyala(): void
    {
        config(['services.gemini.pindai_sertakan_jawaban_mentah' => false]);
        $this->assertArrayNotHasKey('jawaban_mentah', $this->olahSemantik()['data']);

        config(['services.gemini.pindai_sertakan_jawaban_mentah' => true]);
        $this->assertSame('{"f":[],"tb":[]}', $this->olahSemantik()['data']['jawaban_mentah']);
    }
}
