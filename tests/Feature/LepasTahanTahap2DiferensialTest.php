<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\UncertaintyCalculation;
use App\Services\Calibration\CalibrationProfileRegistry;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DIFERENSIAL lepas tahan tahap 2 (4 Des 2026): hasil hitung tersimpan SEMUA sesi contoh seeder di luar profil yang
 * dilepas (Tekanan x3, Piston x4, Bath) identik byte demi byte dengan kode sebelum PR ini.
 *
 * Rekaman `tests/Fixtures/lepas-tahan-2-diferensial.json` dibuat dari `origin/main` 30fb9749 dengan
 * `SIDIK_REKAM_DIFERENSIAL=<path>`: tiap sesi = sha256 seluruh kolom baris `uncertainty_calculations` (urut
 * `titik_ke`), kecuali id, kunci sesi, cap waktu, dan kolom baru `perlu_cek_tm`.
 */
class LepasTahanTahap2DiferensialTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'tests/Fixtures/lepas-tahan-2-diferensial.json';

    private const DILEPAS = [
        'pressure_gauge', 'vacuum_gauge', 'differential_pressure',
        'piston_volume', 'piston_pipette', 'buret_digital', 'dispensett',
        'bath',
    ];

    private const ABAIKAN = ['id', 'calibration_session_id', 'created_at', 'updated_at', 'calculated_at', 'perlu_cek_tm'];

    /** @return array<string, string> nomor sesi -> hash */
    private function jalankan(): array
    {
        $this->seed(DatabaseSeeder::class);
        $registry = app(CalibrationProfileRegistry::class);
        $hasil = [];

        foreach (CalibrationSession::query()->with('equipment')->orderBy('nomor_sesi')->get() as $sesi) {
            $kode = $registry->untukAlat($sesi->equipment)?->kode();

            if ($kode === null || in_array($kode, self::DILEPAS, true)) {
                continue;
            }

            $baris = UncertaintyCalculation::query()
                ->where('calibration_session_id', $sesi->id)
                ->orderBy('titik_ke')
                ->get()
                ->map(static fn (UncertaintyCalculation $b): array => array_diff_key($b->getAttributes(), array_flip(self::ABAIKAN)))
                ->all();

            $hasil[$sesi->nomor_sesi.'|'.$kode] = hash('sha256', json_encode($baris, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        }

        ksort($hasil);

        return $hasil;
    }

    public function test_hasil_sesi_contoh_di_luar_profil_dilepas_identik_dengan_kode_lama(): void
    {
        ini_set('serialize_precision', '-1');
        $baru = $this->jalankan();

        $rekam = getenv('SIDIK_REKAM_DIFERENSIAL');
        if (is_string($rekam) && $rekam !== '') {
            file_put_contents($rekam, json_encode($baru, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestSkipped("Rekaman ditulis ke {$rekam}.");
        }

        $lama = json_decode((string) file_get_contents(base_path(self::FIXTURE)), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(array_keys($lama), array_keys($baru), 'himpunan sesi contoh sama');
        $this->assertGreaterThan(20, count($baru), 'terlalu sedikit sesi yang diadu');

        foreach ($lama as $kasus => $hash) {
            $this->assertSame($hash, $baru[$kasus], "{$kasus}: hasil hitung tersimpan berubah");
        }
    }
}
