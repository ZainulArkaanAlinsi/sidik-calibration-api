<?php

namespace Tests\Feature;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regresi dari eval LOKAL 17 Des 2026 (Gemini asli atas foto SINTETIS, satu foto per jenis lembar). Tanpa jaringan: jawaban mentah model
 * yang tersimpan di `tests/Fixtures/pindai/eval-lokal-17des-semua-profil/` dilewatkan ke pengolah server SAAT INI, lalu setiap sel yang
 * dulu benar (dan setiap sel kosong) harus tetap sama. Sintetis, belum terukur pada foto asli.
 */
class PindaiEvalSemuaProfilFixtureTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function berkas(): array
    {
        $hasil = [];
        foreach (glob(__DIR__.'/../Fixtures/pindai/eval-lokal-17des-semua-profil/*.json') ?: [] as $p) {
            $hasil[basename($p, '.json')] = [basename($p, '.json')];
        }

        return $hasil;
    }

    #[DataProvider('berkas')]
    public function test_sel_yang_dulu_benar_tetap_sama_dan_sel_kosong_tetap_kosong(string $nama): void
    {
        $fx = json_decode((string) file_get_contents(base_path('tests/Fixtures/pindai/eval-lokal-17des-semua-profil/'.$nama.'.json')), true);
        $pembangun = app(SkemaLembarPindai::class);
        $profil = null;
        if (is_string($fx['kode_profil'])) {
            $profil = app(CalibrationProfileRegistry::class)->untukKode($fx['kode_profil']);
            $skema = $pembangun->dariProfil($profil);
        } else {
            $skema = $pembangun->dariDaftarField(SkemaLembarPindai::bersihkanDaftarField($fx['daftar_field']));
        }
        $this->assertNotNull($skema, $nama);

        $sem = PembacaSemantik::olah($fx['jawaban'], $skema, $profil);

        foreach ($fx['harapan']['f'] as $kunci => $teks) {
            $this->assertSame($teks ?? '', trim((string) ($sem['bidang'][$kunci]['raw_text'] ?? '')), "{$nama} field {$kunci}");
        }
        $tabel = [];
        foreach ($sem['tabel'] as $t) {
            $tabel[$t['key']] = $t['sel'];
        }
        foreach ($fx['harapan']['t'] as [$kunciTabel, $label, $kolom, $n, $teks]) {
            $sel = null;
            foreach ($tabel[$kunciTabel] ?? [] as $s) {
                if (($s['titik_teks'] ?? null) === $label && $s['kolom'] === $kolom && (int) ($s['pengulangan'] ?? 0) === (int) $n) {
                    $sel = $s;
                    break;
                }
            }
            $this->assertSame($teks ?? '', trim((string) ($sel['raw_text'] ?? '')), "{$nama} {$kunciTabel}/{$label}/{$kolom}/{$n}");
        }
    }
}
