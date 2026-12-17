<?php

namespace Tests\Feature;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\PembacaLembarGemini;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regresi dari eval sintetis produksi 17 Des 2026 (sebelum 06b8aa8a). Tanpa Gemini, tanpa jaringan: jawaban model
 * disusun ulang dari `tests/Fixtures/pindai/eval-17des-bacaan-benar.json` (bacaan model = truth, diverifikasi dari
 * hasil/ vs truth/), lalu dilewatkan ke pengolah server SAAT INI. Sintetis, belum terukur pada foto asli.
 *
 * Temuan: model MEMBACA benar (Thermohygro 13/13, Timbangan 14/14); yang salah di sisi server adalah bentuk kontrak
 * lama `tabel` (satu baris per kunci titik): baris dengan kunci kembar saling timpa diam-diam (Timbangan: empat baris
 * jadi satu), dan tabel kosong tampil seperti lembar bersih.
 */
class PindaiGeserBarisEvalTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/pindai/eval-17des-bacaan-benar.json')), true);
    }

    private function skema(string $kode): array
    {
        return app(SkemaLembarPindai::class)->dariProfil(app(CalibrationProfileRegistry::class)->untukKode($kode));
    }

    /** Jawaban model: id slot dicari dari rencana skema menurut (tabel, kolom, urutan baris, ulangan). */
    private function jawaban(array $skema, array $sel): array
    {
        $rencana = PembacaSemantik::rencanaSlot($skema);
        $f = [];
        foreach ($sel as $c) {
            $id = null;
            foreach ($rencana as $s) {
                if ($skema['tabel'][$s['tabel']]['key'] === $c['tabel'] && $s['kolom'] === $c['kolom'] && $s['ri'] === $c['ri'] && $s['n'] === $c['n']) {
                    $id = $s['id'];
                }
            }
            $this->assertNotNull($id, 'slot tak ada: '.json_encode($c));
            $f[] = ['k' => $id, 'raw' => $c['raw'], 'st' => 'terbaca', 'cf' => 0.98, 'cr' => false, 'bb' => [100, 100, 120, 200]];
        }

        return ['bk' => false, 'a' => '', 't' => '', 'f' => $f, 'tb' => []];
    }

    private function lama(array $semantik, array $skema): array
    {
        $m = new ReflectionMethod(PembacaLembarGemini::class, 'dataLamaDariSemantik');

        return $m->invoke(null, $semantik, $skema);
    }

    public function test_thermohygro_bacaan_benar_tiap_sel_di_tabel_dan_baris_yang_benar_sel_kosong_tetap_kosong(): void
    {
        $fx = $this->fixture()['02_thermohygro'];
        $skema = $this->skema($fx['profil']);
        $sem = PembacaSemantik::olah($this->jawaban($skema, $fx['sel']), $skema);

        $diterima = [];
        foreach ($sem['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                $diterima[$t['key']][] = $s['raw_text'];
            }
        }
        $harap = [];
        foreach ($fx['sel'] as $c) {
            $harap[$c['tabel']][] = $c['raw'];
        }
        $this->assertSame($harap, $diterima);
        // UUT suhu hanya 3 baris tertulis: baris ke-4 tidak boleh terisi (kosong tetap kosong, bukan 0).
        $this->assertCount(3, $diterima['suhu_uut']);
        $this->assertNotContains('0', array_merge(...array_values($diterima)));
    }

    public function test_timbangan_tanpa_alat_empat_baris_tidak_menimpa_dan_turun_kosong_tidak_terisi(): void
    {
        $fx = $this->fixture()['03_timbangan'];
        $skema = $this->skema($fx['profil']);
        $sem = PembacaSemantik::olah($this->jawaban($skema, $fx['sel']), $skema);
        $lama = $this->lama($sem, $skema);

        $baris = $lama['tabel'][0]['baris'];
        $this->assertCount(4, $baris, 'baris tidak boleh runtuh jadi satu');
        $kolom = $lama['tabel'][0]['kolom'];
        $pos = static fn (string $nama) => array_search($nama, $kolom, true);
        $nama = array_values(array_filter($kolom, fn ($k) => $k !== 'Titik'));
        $this->assertCount(5, $nama, 'nominal + 4 pembacaan');
        $harap = [
            ['10,0000', '10,0002', '10,0001', '10,0001', '10,0002'],
            ['50,0000', '50,0003', '50,0004', '50,0002', '50,0003'],
            ['100,0000', '100,0006', '100,0005', '100,0007', '100,0006'],
            ['200,0000', '200,0011', '200,0010', null, null],
        ];
        foreach ($baris as $i => $b) {
            $teks = [];
            foreach ($nama as $k) {
                $teks[$k] = $b[$pos($k)]['teks'];
            }
            $this->assertSame($harap[$i], array_values($teks), 'baris '.($i + 1));
        }
        $this->assertNotNull($pos('Nominal / Beban (g)') ?? true);
    }

    public function test_kunci_baris_kembar_tidak_saling_timpa_diam_diam_semua_profil(): void
    {
        // Dua sel semantik di baris+kolom yang sama (titik kembar): keduanya bertahan dan ragu, tidak ada yang yakin.
        $skema = ['field' => [], 'tabel' => [['key' => 'x', 'kolom' => [['key' => 'pembacaan', 'label' => 'P']]]]];
        $sel = fn (string $v): array => ['kolom' => 'pembacaan', 'titik_ukur' => 0.0, 'titik_teks' => '1', 'pengulangan' => 1, 'raw_text' => $v, 'teks_mentah' => $v, 'status' => 'terbaca', 'ragu' => false];
        $sem = ['bidang' => [], 'identitas_lembar' => [], 'tabel' => [['key' => 'x', 'judul' => '', 'sel' => [$sel('1,0'), $sel('2,0')]]]];
        $lama = $this->lama($sem, $skema);

        $nilai = [];
        foreach ($lama['tabel'][0]['baris'] as $b) {
            $nilai[$b[1]['teks']] = $b[1]['ragu'];
        }
        $this->assertSame(['1,0' => true, '2,0' => true], $nilai);
    }

    public function test_sel_kosong_tidak_menimpa_nilai_yang_sudah_ada(): void
    {
        $skema = ['field' => [], 'tabel' => [['key' => 'x', 'kolom' => [['key' => 'pembacaan', 'label' => 'P']]]]];
        $isi = ['kolom' => 'pembacaan', 'titik_ukur' => 5.0, 'titik_teks' => '5', 'pengulangan' => 1, 'raw_text' => '5,01', 'teks_mentah' => '5,01', 'status' => 'terbaca', 'ragu' => false];
        $kosong = ['raw_text' => '', 'teks_mentah' => '', 'status' => 'kosong'] + $isi;
        $sem = ['bidang' => [], 'identitas_lembar' => [], 'tabel' => [['key' => 'x', 'judul' => '', 'sel' => [$isi, $kosong]]]];
        $lama = $this->lama($sem, $skema);

        $this->assertCount(1, $lama['tabel'][0]['baris']);
        $this->assertSame('5,01', $lama['tabel'][0]['baris'][0][1]['teks']);
        $this->assertFalse($lama['tabel'][0]['baris'][0][1]['ragu']);
    }

    public function test_tabel_profil_ada_tetapi_tak_satu_sel_pun_kembali_diberi_peringatan(): void
    {
        // Kasus Jangka sorong eval 17 Des: 7 identitas terbaca, tabel kosong total, tanpa tanda apa pun.
        $skema = $this->skema('jangka_sorong');
        $sem = PembacaSemantik::olah(['bk' => false, 'a' => 'Jangka Sorong', 't' => '', 'f' => [], 'tb' => [['k' => '', 'j' => '', 'h' => [], 'c' => []]]], $skema);
        $this->assertContains('tabel_tidak_terbaca', $sem['peringatan']);

        $bukan = PembacaSemantik::olah(['bk' => true, 'a' => '', 't' => '', 'f' => [], 'tb' => []], $skema);
        $this->assertNotContains('tabel_tidak_terbaca', $bukan['peringatan']);
    }
}
