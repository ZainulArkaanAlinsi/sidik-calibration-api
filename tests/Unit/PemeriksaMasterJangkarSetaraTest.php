<?php

namespace Tests\Unit;

use App\Services\Studio\PetaSel\PemeriksaMaster;
use App\Services\Studio\PetaSel\PetaSel;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Jangkar boleh beda bentuk (angka/tanggal) tapi tidak beda isi. Fixture sintetis. */
class PemeriksaMasterJangkarSetaraTest extends TestCase
{
    /** @return list<string> masalah */
    private function periksa(string $diharap, array $sel): array
    {
        $indeks = ['L' => ['A1' => $sel + ['a' => 'A1', 'b' => 1, 'k' => 1, 't' => 's', 'n' => null]]];
        $masalah = [];
        $m = new ReflectionMethod(PemeriksaMaster::class, 'periksaJangkar');
        $m->invokeArgs(new PemeriksaMaster, [$indeks, 'L!A1', $diharap, &$masalah]);

        return $masalah;
    }

    public function test_angka_setara_nilai(): void
    {
        $this->assertSame([], $this->periksa('19', ['s' => '19.0', 't' => 'n', 'n' => 19.0]));
        $this->assertSame([], $this->periksa('19', ['s' => '19', 't' => 'n', 'n' => 19.0]));
        $this->assertNotSame([], $this->periksa('19', ['s' => '20.0', 't' => 'n', 'n' => 20.0]));
        $this->assertNotSame([], $this->periksa('19', ['s' => 'sembilan belas']));
    }

    public function test_tanggal_serial_iso_dan_teks_tampil_setara(): void
    {
        // 2019-05-13 = serial 43598
        $this->assertSame([], $this->periksa('2019-05-13T00:00:00', ['s' => '13-May-19', 't' => 'n', 'n' => 43598.0]));
        $this->assertSame([], $this->periksa('2019-05-13T00:00:00', ['s' => '13-May-19']));
        $this->assertSame([], $this->periksa('2019-05-13T00:00:00', ['s' => '13 May 2019']));
        $this->assertSame([], $this->periksa('2019-05-13T00:00:00', ['s' => '13 May 2019']));
        $this->assertSame([], $this->periksa('2019-05-13T00:00:00', ['s' => '43598', 't' => 'n', 'n' => 43598.0]));
        $this->assertNotSame([], $this->periksa('2019-05-13T00:00:00', ['s' => '14-May-19', 't' => 'n', 'n' => 43599.0]));
        $this->assertNotSame([], $this->periksa('2019-05-13T00:00:00', ['s' => 'Tanggal']));
    }

    public function test_teks_tetap_ketat(): void
    {
        $this->assertSame([], $this->periksa('Merk/Type', ['s' => '  Merk/Type ']));
        $this->assertNotSame([], $this->periksa('Merk/Type', ['s' => 'merk/type']));
        $this->assertNotSame([], $this->periksa('Termometer & Sensor Std.', ['s' => 'Electronic Balance Fujitsu']));
    }

    public function test_nama_dengan_ekstensi_ganda_tetap_dikenali_variannya(): void
    {
        $pola = ['gram' => '(^| )timbangan gram( |$)', 'kg' => '(^| )timbangan kg( |$)'];

        $this->assertSame('gram', PetaSel::varianDariPola($pola, '(New) Master Olda Timbangan gram.xlsm2.xlsm'));
        $this->assertSame('gram', PetaSel::varianDariPola($pola, '(New) Master Olda Timbangan gram.xlsm'));
        $this->assertSame('kg', PetaSel::varianDariPola($pola, 'Master Olda Timbangan kg.xlsm1'));
        $this->assertNull(PetaSel::varianDariPola($pola, 'Master Olda Timbangan lain.xlsm2.xlsm'));
    }
}
