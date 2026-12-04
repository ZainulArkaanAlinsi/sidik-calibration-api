<?php

namespace Tests\Unit;

use App\Services\Calibration\EnclosureCalculator;
use Tests\TestCase;

/**
 * DIFERENSIAL lepas tahan 4 Des 2026: `EnclosureCalculator::hitungSetpoint()` sesudah perubahan E26-1
 * (index tanpa baris tepat di tabel jadi `koreksi_hilang`) lawan rekaman kode SEBELUM perubahan.
 *
 * Rekaman `tests/Fixtures/lepas-tahan-enclosure-diferensial.json` dibuat dari `origin/main` 4b7f8b70 (kode
 * sebelum PR ini) dengan `SIDIK_REKAM_DIFERENSIAL=<path>`: grid golden `enclosure-golden.json` (Yokogawa SP1,
 * Recorder SP1) digeser ke 15 set point dari -20 sampai 1000 °C, Type N dan Type K, tiap keluaran di-hash
 * (sha256 JSON presisi penuh).
 *
 * Yang dijaga:
 *  - setiap kasus yang DIHITUNG (tanpa `koreksi_hilang`) di kode baru keluarannya IDENTIK byte demi byte
 *    dengan rekaman lama;
 *  - satu-satunya kasus yang berubah dari dihitung menjadi `koreksi_hilang` adalah index Recorder 10 °C
 *    (E26-1), dan kasus yang dulu sudah `koreksi_hilang` tetap begitu.
 */
class LepasTahanEnclosureDiferensialTest extends TestCase
{
    private const FIXTURE = 'tests/Fixtures/lepas-tahan-enclosure-diferensial.json';

    private const SET_POINT = [-20.0, 0.0, 5.0, 10.0, 15.0, 20.0, 25.0, 50.0, 75.0, 100.0, 200.0, 300.0, 500.0, 600.0, 1000.0];

    /** @return array<string, array{hash: string, hilang: bool, index: list<float>}> */
    private static function jalankan(): array
    {
        $golden = json_decode((string) file_get_contents(base_path('tests/Fixtures/enclosure-golden.json')), true);
        $hasil = [];

        foreach (['yokogawa', 'recorder'] as $kode) {
            $fix = $golden[$kode];
            $sp0 = $fix['setpoints'][0];

            foreach (['Type N', 'Type K'] as $tipe) {
                foreach (self::SET_POINT as $sp) {
                    $geser = $sp - (float) $sp0['setpoint'];
                    $sensor = array_map(static fn (array $s): array => [
                        'no' => $s['no'],
                        'channel' => $s['channel'] ?? null,
                        'pembacaan' => array_map(static fn ($v): float => (float) $v + $geser, $s['pembacaan']),
                    ], $sp0['sensors']);

                    // Type N lab mulai dari termokopel no. 3: nomori ulang supaya kasus Type N tidak
                    // seluruhnya `koreksi_hilang` karena nomor (sebab yang tidak sedang diuji).
                    if ($tipe === 'Type N') {
                        foreach ($sensor as $i => &$s) {
                            $s['no'] = $i + 3;
                        }
                        unset($s);
                    }

                    $keluar = (new EnclosureCalculator)->hitungSetpoint(
                        $sensor,
                        array_map(static fn ($v): float => (float) $v + $geser, $sp0['indikator']),
                        $sp,
                        ['merk' => $fix['merk'], 'tipe_sensor' => $tipe, 'cmc' => 1.5, 'resolusi_alat' => 0.1],
                        1,
                    );

                    $hasil["{$kode}|{$tipe}|{$sp}"] = [
                        'hash' => hash('sha256', json_encode($keluar, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
                        'hilang' => $keluar['koreksi_hilang'] !== [],
                        'index' => array_values(array_unique(array_map(
                            static fn (array $h): float => (float) $h['index'],
                            $keluar['sensor'] ?? $keluar['hasil_sensor'] ?? [],
                        ))),
                        'sebab' => array_values(array_unique(array_merge(...array_map(
                            static fn (array $h): array => $h['hilang'],
                            $keluar['koreksi_hilang'],
                        ) ?: [[]]))),
                    ];
                }
            }
        }

        return $hasil;
    }

    public function test_kasus_terhitung_identik_dan_yang_berubah_hanya_recorder_index_10(): void
    {
        ini_set('serialize_precision', '-1');
        $baru = self::jalankan();

        $rekam = getenv('SIDIK_REKAM_DIFERENSIAL');
        if (is_string($rekam) && $rekam !== '') {
            file_put_contents($rekam, json_encode($baru, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)."\n");
            $this->markTestSkipped("Rekaman ditulis ke {$rekam}.");
        }

        $lama = json_decode((string) file_get_contents(base_path(self::FIXTURE)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($lama), array_keys($baru));

        $identik = 0;
        $berubah = [];

        foreach ($baru as $kasus => $b) {
            $l = $lama[$kasus];

            if (! $b['hilang']) {
                $this->assertFalse($l['hilang'], "{$kasus}: dulu tidak terhitung, sekarang terhitung (tidak boleh ada).");
                $this->assertSame($l['hash'], $b['hash'], "{$kasus}: keluaran kasus terhitung berubah.");
                $identik++;

                continue;
            }

            if (! $l['hilang']) {
                $berubah[] = $kasus;
                $this->assertNotSame([], array_filter($b['sebab'], static fn (string $x): bool => str_contains($x, 'tidak punya baris index 10 °C')), $kasus);
            } else {
                // Dulu sudah tidak terhitung: sebab lamanya tetap ada (sebab baru boleh menambah).
                $this->assertSame([], array_diff($l['sebab'], $b['sebab']), "{$kasus}: sebab lama hilang.");
            }
        }

        $this->assertGreaterThan(20, $identik, 'Terlalu sedikit kasus terhitung yang diadu.');
        $this->assertNotSame([], $berubah, 'E26-1 harus mengubah kasus Recorder index 10 °C.');

        foreach ($berubah as $kasus) {
            $this->assertStringStartsWith('recorder|', $kasus);
        }
    }
}
