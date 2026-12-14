<?php

namespace Tests\Feature;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\BacaUlangNilai;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Penjaga lintas-alat lapisan semantik pindai: SETIAP profil terdaftar harus bisa membangun skema sasaran,
 * instruksi sistem, dan skema jawaban, lalu mengolah jawaban semantik minimal yang sah tanpa galat.
 *
 * Kenapa ada: `SkemaLembarPindai::dariProfil` menelan semua galat dan mengembalikan null, dan `olahSemantik`
 * menjatuhkan lapisan semantik diam-diam. Satu profil yang rusak berarti kamera "tidak bisa mengambil data"
 * hanya di alat itu, tanpa error di mana pun. Daftar profil dibaca dari registry, jadi alat baru ikut tersapu
 * tanpa menambah apa pun di sini. Bentuk jawaban dibangun dari skema profil itu sendiri (kunci, kolom, titik),
 * bukan dari angka nyata: tes ini membuktikan pipa, bukan akurasi baca.
 */
class PindaiSemuaProfilTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function kodeProfil(): array
    {
        $hasil = [];
        foreach ((new CalibrationProfileRegistry)->semua() as $profil) {
            $hasil[$profil->kode()] = [$profil->kode()];
        }

        return $hasil;
    }

    public function test_registry_memuat_banyak_profil_supaya_penyapuan_tidak_kosong(): void
    {
        $this->assertGreaterThan(40, count(self::kodeProfil()));
    }

    #[DataProvider('kodeProfil')]
    public function test_profil_membangun_skema_instruksi_dan_menolah_jawaban_minimal(string $kode): void
    {
        $profil = app(CalibrationProfileRegistry::class)->untukKode($kode);
        $this->assertNotNull($profil, $kode);

        // Tanpa penelan galat `dariProfil`: lembar kerja profil harus bisa dibangun.
        $bentuk = $profil->bentukLembarKerja(false, null);
        $this->assertIsArray($bentuk, $kode);

        $skema = app(SkemaLembarPindai::class)->dariProfil($profil);
        $this->assertNotNull($skema, "{$kode}: profil tidak punya sasaran pindai (kamera tanpa lapisan semantik)");
        $this->assertSame($kode, $skema['profil']);

        $instruksi = PembacaSemantik::instruksiSistem($skema);
        $this->assertStringContainsString('TARGET SCHEMA', $instruksi);
        foreach ($skema['field'] as $f) {
            $this->assertStringContainsString($f['key'], $instruksi);
        }
        foreach ($skema['tabel'] as $t) {
            $this->assertStringContainsString('TABLE '.$t['key'], $instruksi);
        }

        // Skema jawaban harus bisa jadi JSON (dikirim apa adanya ke Gemini sebagai responseJsonSchema).
        $skemaJawaban = PembacaSemantik::skemaJawaban();
        $this->assertNotFalse(json_encode($skemaJawaban), $kode);
        $this->assertNotFalse(json_encode($skema), $kode);

        $jawaban = $this->jawabanMinimal($skema);
        $semantik = PembacaSemantik::olah($jawaban, $skema, $profil);

        $this->assertSame(PembacaSemantik::VERSI, $semantik['versi']);
        $this->assertSame($kode, $semantik['profil']);
        $this->assertSame([], $semantik['tak_terpetakan'], "{$kode}: jawaban yang dibangun dari skema harus terpetakan");
        $this->assertCount(count($jawaban['f']), $semantik['bidang']);
        foreach ($semantik['tabel'] as $i => $t) {
            $this->assertCount(count($jawaban['tb'][$i]['c']), $t['sel'], $kode);
        }

        // Dua bacaan penuh yang sama persis tidak boleh menandai apa pun ragu karena beda-bacaan.
        $semantik = PembacaSemantik::silangkan($semantik, self::barisDariJawaban($jawaban));
        foreach ($semantik['bidang'] as $kunci => $b) {
            $this->assertNotContains('beda_bacaan_penuh', $b['alasan'], "{$kode}: bidang {$kunci}");
        }
        foreach ($semantik['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                $this->assertNotContains('beda_bacaan_penuh', $s['alasan'], "{$kode}: sel {$s['kolom']}");
            }
        }

        // Jalur baca ulang tidak melempar pada struktur apa pun yang dibangun profil.
        $daftar = BacaUlangNilai::daftar($semantik, true);
        $hasil = BacaUlangNilai::gabung($semantik, $daftar, []);
        $this->assertSame('selesai', $hasil['baca_ulang']);
    }

    /**
     * Satu jawaban sah menurut skema profil: semua field angka/teks/tanggal dan, per tabel, satu sel tiap
     * kolom pada baris pertama pengulangan pertama. Nilai karangan untuk uji pipa saja.
     *
     * @param  array<string, mixed>  $skema
     * @return array<string, mixed>
     */
    private function jawabanMinimal(array $skema): array
    {
        $butir = fn (string $raw): array => ['raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [100, 100, 140, 200]];
        $nilai = fn (string $tipe): string => match ($tipe) {
            'tanggal' => '12/03/2026',
            'teks' => 'ABC',
            default => '12.5',
        };

        $f = [];
        foreach ($skema['field'] as $field) {
            $f[] = ['k' => $field['key']] + $butir($nilai($field['tipe']));
        }

        $tb = [];
        foreach ($skema['tabel'] as $t) {
            $c = [];
            $titik = $t['titik'][0] ?? null;
            foreach ($t['kolom'] as $kolom) {
                $c[] = [
                    'c' => $kolom['key'],
                    'h' => $kolom['label'],
                    'r' => $titik === null ? '' : (string) ($titik['titik_ukur'] ?? $titik['label']),
                    'n' => $t['pengulangan'][0] ?? 0,
                    'ri' => $titik === null ? 0 : 1,
                ] + $butir($nilai($kolom['tipe']));
            }
            $tb[] = ['k' => $t['key'], 'j' => $t['judul'], 'h' => array_column($t['kolom'], 'label'), 'c' => $c];
        }

        return ['f' => $f, 'tb' => $tb];
    }

    /**
     * Bacaan penuh pertama yang sama persis dengan jawaban semantik: satu baris teks berisi semua field, lalu satu baris per tabel (titik + semua nilainya).
     *
     * @param  array<string, mixed>  $jawaban
     * @return list<list<string>>
     */
    private static function barisDariJawaban(array $jawaban): array
    {
        $baris = [array_map(fn (array $f): string => $f['raw'], $jawaban['f'])];
        foreach ($jawaban['tb'] as $t) {
            $baris[] = array_values(array_filter(
                [$t['c'][0]['r'] ?? '', ...array_column($t['c'], 'raw')],
                fn (string $s): bool => $s !== '',
            ));
        }

        return $baris;
    }
}
