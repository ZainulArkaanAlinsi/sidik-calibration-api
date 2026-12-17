<?php

namespace Tests\Feature;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresi dari eval LOKAL 17 Des 2026 dengan Gemini asli (gemini-3.5-flash-lite) atas foto SINTETIS. Tanpa jaringan: jawaban mentah model
 * yang tersimpan di `tests/Fixtures/pindai/eval-lokal-17des/` dilewatkan ke pengolah server SAAT INI. Sintetis, belum terukur pada foto asli.
 *
 * Dua sebab generik yang ditemukan (bukan per-form):
 *  1. Foto dulu (profil belum diketahui model): satu tabel cetak berkolom per jenis (Rahang Luar / Dalam / Kedalaman) dijawab
 *     dengan SATU kunci tabel (`outside`); semua kolom menumpuk di sana dan nilai kolom lain hilang/salah tempat.
 *  2. Sel di "tb" yang kolomnya berisi id slot ("#1") dianggap judul kolom tak dikenal, jadi seluruh sel jatuh ke tak terpetakan.
 */
class PindaiEvalLokalTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function jawaban(string $nama): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/pindai/eval-lokal-17des/'.$nama.'.json')), true)['jawaban'];
    }

    private function skema(string $kode): array
    {
        return app(SkemaLembarPindai::class)->dariProfil(app(CalibrationProfileRegistry::class)->untukKode($kode));
    }

    /** @return array<string, array<string, string>> tabel => ["{titik}|{n}" => raw] */
    private function peta(array $sem): array
    {
        $out = [];
        foreach ($sem['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                $out[$t['key']][($s['titik_teks'] ?? '').'|'.$s['pengulangan']] = $s['raw_text'];
            }
        }

        return $out;
    }

    private const JANGKA_SORONG = [
        'outside' => ['10,00|1' => '10,02', '50,00|1' => '50,02', '100,00|1' => '100,04', '150,00|1' => '150,05'],
        'inside' => ['10,00|1' => '10,01', '50,00|1' => '50,03', '100,00|1' => '100,03', '150,00|1' => '150,06'],
        'depth' => ['10,00|1' => '10,02', '50,00|1' => '50,01', '150,00|1' => '-0,02'],
    ];

    public function test_foto_dulu_satu_kunci_tabel_untuk_tiga_kolom_dipilah_per_tabel_menurut_judul_kolom(): void
    {
        $skema = $this->skema('jangka_sorong');
        $sem = PembacaSemantik::olah($this->jawaban('05_jangka_sorong_foto_dulu'), $skema);
        $peta = $this->peta($sem);

        foreach (self::JANGKA_SORONG as $tabel => $diharap) {
            foreach ($diharap as $posisi => $raw) {
                $this->assertSame($raw, $peta[$tabel][$posisi] ?? null, "$tabel $posisi");
            }
            $this->assertCount(count($diharap), $peta[$tabel], "tak ada sel asing di $tabel");
        }
        $this->assertArrayNotHasKey('sel_tak_terpetakan', $sem);
    }

    public function test_jawaban_sesi_yang_sudah_terpisah_per_tabel_tidak_berubah(): void
    {
        $skema = $this->skema('jangka_sorong');
        $peta = $this->peta(PembacaSemantik::olah($this->jawaban('05_jangka_sorong_sesi'), $skema));

        foreach (self::JANGKA_SORONG as $tabel => $diharap) {
            foreach ($diharap as $posisi => $raw) {
                $this->assertSame($raw, $peta[$tabel][$posisi] ?? null, "$tabel $posisi");
            }
        }
    }

    public function test_sel_tb_berisi_id_slot_diperlakukan_seperti_jawaban_id(): void
    {
        $skema = $this->skema('thermohygro');
        $rencana = PembacaSemantik::rencanaSlot($skema);
        $slot = $rencana[0];
        $jawaban = ['bk' => false, 'a' => '', 't' => '', 'f' => [], 'tb' => [[
            'k' => '', 'j' => 'Cetak', 'h' => ['Suhu'],
            'c' => [['c' => $slot['id'], 'h' => 'Suhu Std', 'r' => '20', 'n' => 1, 'ri' => 1, 'raw' => '20,0', 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [1, 1, 2, 2]]],
        ]]];

        $sem = PembacaSemantik::olah($jawaban, $skema);
        $nilai = [];
        foreach ($sem['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                $nilai[] = $s['raw_text'];
            }
        }

        $this->assertSame(['20,0'], $nilai);
        $this->assertArrayNotHasKey('sel_tak_terpetakan', $sem);
    }

    public function test_id_slot_ganda_di_tb_tidak_ada_nilai_yang_hilang_diam_diam(): void
    {
        // Foto dulu autoklaf: model memakai id yang SAMA ("#1", "#26") di setiap baris. Tidak ada yang dipilih diam-diam:
        // satu mengisi slot (ragu, duplikat) dan sisanya tetap tampak di sel_tak_terpetakan dengan teks persis.
        $jawaban = $this->jawaban('09_autoklaf_foto_dulu');
        $tertulis = [];
        foreach ($jawaban['tb'][0]['c'] as $c) {
            $tertulis[] = $c['raw'];
        }
        $sem = PembacaSemantik::olah($jawaban, $this->skema('autoclave'));

        $terlihat = [];
        foreach ($sem['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                $terlihat[] = $s['raw_text'];
                $this->assertTrue($s['ragu'], 'id ganda wajib ragu');
            }
        }
        foreach ($sem['sel_tak_terpetakan'] ?? [] as $s) {
            $terlihat[] = $s['teks_mentah'];
        }

        sort($tertulis);
        sort($terlihat);
        $this->assertSame($tertulis, $terlihat);
    }
}
