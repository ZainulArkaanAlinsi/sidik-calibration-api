<?php

namespace Tests\Feature;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `mikro_balok`, `di_balok`, `hg_nominal` adalah NAMA PERAN penyimpanan `raw_measurements` (tumpukan balok ukur / slot nominal),
 * bukan kolom yang tercetak di kertas. Yang perlu dibaca kamera hanya apa yang diketik tangan:
 *  - Dial Indicator: kolom "Nominal Balok Ukur" kosong di kertas, diketik teknisi (`kolom_baris.nominal`) -> sudah jadi
 *    kolom sasaran `nominal` (sekali per baris); aplikasi yang mengubahnya jadi baris `di_balok`.
 *  - Micrometer dan Height Gauge: nominal PRA-CETAK dan dipatok server (titik_ukur baris), tidak ada tulisan tangan untuk dibaca,
 *    jadi tidak ada kolom sasaran. Menambahkannya akan membuat kamera mengisi standar dari tebakan.
 */
class PindaiSkemaBalokTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function skema(string $kode): array
    {
        $profil = app(CalibrationProfileRegistry::class)->untukKode($kode);
        $this->assertNotNull($profil);
        $skema = app(SkemaLembarPindai::class)->dariProfil($profil);
        $this->assertNotNull($skema);

        return $skema;
    }

    /** @return list<string> */
    private function semuaKunci(array $skema): array
    {
        $kunci = array_column($skema['field'], 'key');
        foreach ($skema['tabel'] as $t) {
            $kunci[] = $t['key'];
            array_push($kunci, ...array_column($t['kolom'], 'key'));
        }

        return $kunci;
    }

    public function test_dial_indicator_nominal_yang_diketik_teknisi_sudah_menjadi_kolom_sasaran_sekali_per_baris(): void
    {
        $skema = $this->skema('dial_indicator');
        $tabel = collect($skema['tabel'])->first(fn (array $t): bool => in_array('nominal', array_column($t['kolom'], 'key'), true));

        $this->assertNotNull($tabel, 'kolom nominal Dial Indicator harus terbaca kamera');
        $nominal = collect($tabel['kolom'])->firstWhere('key', 'nominal');
        $this->assertTrue($nominal['sekali']);
        $this->assertSame('teks', $nominal['tipe'], 'daftar keping "2,5+1,3" tidak diparse jadi angka tunggal');
    }

    public function test_micrometer_dan_height_gauge_nominal_pra_cetak_bukan_sasaran_baca(): void
    {
        foreach (['micrometer', 'height_gauge'] as $kode) {
            $skema = $this->skema($kode);
            $kunci = $this->semuaKunci($skema);

            $this->assertNotContains('nominal', $kunci, $kode);
            foreach (['mikro_balok', 'hg_nominal', 'di_balok'] as $peran) {
                $this->assertNotContains($peran, $kunci, $kode);
            }
        }

        // Height Gauge: titik pra-cetak (25/50/100 ...) datang dari profil, bukan dari foto.
        $hg = collect($this->skema('height_gauge')['tabel'])->firstWhere('key', 'hg_pembacaan');
        $this->assertSame([25.0, 50.0, 100.0], array_map('floatval', array_slice(array_column($hg['titik'], 'titik_ukur'), 0, 3)));

        // Micrometer: baris berurutan ("Titik N"); nominal balok per baris dipatok server menurut varian kertas, bukan dibaca.
        $mik = collect($this->skema('micrometer')['tabel'])->firstWhere('key', 'mikro_pembacaan');
        $this->assertSame([null, null, null], array_slice(array_column($mik['titik'], 'titik_ukur'), 0, 3));
    }
}
