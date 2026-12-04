<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\UncertaintyCalculation;
use App\Services\Calibration\CalibrationProfileRegistry;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DIFERENSIAL lepas tahan tahap 2 (4 Des 2026): hasil hitung tersimpan SEMUA sesi contoh seeder di luar profil yang
 * dilepas (Tekanan x3, Piston x4, Bath) sama dengan kode sebelum PR ini.
 *
 * Rekaman dibuat dari `origin/main` 30fb9749 dengan `SIDIK_REKAM_DIFERENSIAL=<path>` (menulis `<path>` dan
 * `<path>.angka`): tiap sesi = sha256 seluruh kolom baris `uncertainty_calculations` (urut `titik_ke`), kecuali id,
 * kunci sesi, cap waktu, dan kolom baru `perlu_cek_tm`. Dua tingkat:
 *
 * - `tepat` (`lepas-tahan-2-diferensial.json`): SQLite saja. Seluruh angka pada presisi kolomnya (`%.8F`, double
 *   di JSON `%.14G`) dan seluruh teks apa adanya.
 * - `angka` (`lepas-tahan-2-diferensial.angka.json`): SEMUA mesin. Per sesi: sha256 KERANGKA (seluruh kolom dan isi
 *   JSON dengan setiap angka, termasuk angka di dalam teks keterangan, diganti `#`) yang harus sama persis, plus
 *   kolom angka hasil (`titik_ukur` sampai `ketidakpastian_diperluas`) yang harus sama dalam
 *   |selisih| <= 2e-8 + 1e-7·|nilai|.
 *
 * Kenapa MySQL tidak bisa memakai `tepat`: angka acuan yang disimpan `decimal` (mis. U standar suhu) dibaca balik
 * MySQL sebagai teks 8 desimal sedangkan SQLite memulangkan float penuh, jadi seeder MENGHITUNG dari masukan yang
 * berbeda di digit ke-9 (diamati 4 Des 2026: keterangan "UTemperature 0.36124783736377" di SQLite lawan
 * "0.36124784" di MySQL; `ci` 5,1008194635764 lawan 5,1008195008, relatif 7e-9). Hasilnya juga beda antara MySQL
 * lokal 8.0.44 (Windows) dan MySQL CI 8.0.46 (Linux) pada sesi 001-CAL-126 jangka sorong, yang tidak disentuh PR
 * ini. Pembulatan apa pun (8 desimal, 6 angka penting) tetap bisa jatuh di sisi berbeda (0,0210819 lawan
 * 0,0210818), jadi tingkat `angka` memakai toleransi, bukan hash. Perubahan rumus nyata menggeser angka jauh di atas
 * toleransi itu; teks dan struktur jejak tetap dijaga persis lewat kerangka.
 */
class LepasTahanTahap2DiferensialTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE_TEPAT = 'tests/Fixtures/lepas-tahan-2-diferensial.json';

    private const FIXTURE_ANGKA = 'tests/Fixtures/lepas-tahan-2-diferensial.angka.json';

    /** Kolom angka hasil yang dibandingkan dengan toleransi di tingkat `angka`. */
    private const KOLOM_ANGKA = [
        'titik_ukur', 'rata_rata', 'error', 'koreksi', 'standar_deviasi', 'type_a', 'type_b',
        'ketidakpastian_gabungan', 'faktor_cakupan_k', 'derajat_kebebasan_efektif', 'ketidakpastian_diperluas',
    ];

    private const DILEPAS = [
        'pressure_gauge', 'vacuum_gauge', 'differential_pressure',
        'piston_volume', 'piston_pipette', 'buret_digital', 'dispensett',
        'bath',
    ];

    private const ABAIKAN = ['id', 'calibration_session_id', 'created_at', 'updated_at', 'calculated_at', 'perlu_cek_tm'];

    /** @return array{tepat: array<string, string>, angka: array<string, array{kerangka: string, angka: list<array<string, ?float>>}>} */
    private function jalankan(): array
    {
        $this->seed(DatabaseSeeder::class);
        $registry = app(CalibrationProfileRegistry::class);
        $hasil = ['tepat' => [], 'angka' => []];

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

            $kunci = $sesi->nomor_sesi.'|'.$kode;
            $hasil['tepat'][$kunci] = hash('sha256', json_encode(array_map(static function (array $kolom): array {
                $kolom = array_map(static fn (mixed $v): mixed => self::normal($v, false), $kolom);
                // Urutan kolom ikut mesin: migrasi `->after()` diabaikan SQLite (kolom baru di ekor).
                ksort($kolom, SORT_STRING);

                return $kolom;
            }, $baris), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

            $hasil['angka'][$kunci] = [
                'kerangka' => hash('sha256', json_encode(array_map(static function (array $kolom): array {
                    $kolom = array_map(static fn (mixed $v): mixed => self::normal($v, true), $kolom);
                    ksort($kolom, SORT_STRING);

                    return $kolom;
                }, $baris), JSON_THROW_ON_ERROR)),
                'angka' => array_map(static fn (array $kolom): array => array_map(
                    static fn (string $k): ?float => $kolom[$k] === null ? null : (float) $kolom[$k],
                    array_combine(self::KOLOM_ANGKA, self::KOLOM_ANGKA),
                ), $baris),
            ];
        }

        ksort($hasil['tepat']);
        ksort($hasil['angka']);

        return $hasil;
    }

    /**
     * Bentuk simpanan yang bergantung mesin database dinormalkan:
     * - angka kolom `decimal(20,8)`: SQLite float penuh, MySQL teks 8 desimal. `tepat` = `%.8F` (presisi kolom),
     *   `+ 0.0` membuang nol negatif (`-0.00000000` SQLite lawan `0.00000000` MySQL).
     * - kolom JSON (`type_b_components`): MySQL menyusun ulang kunci objek, menambah spasi, dan double di dalamnya bisa
     *   bergeser satu ulp (PHP 0,014433756729740645, MySQL 0,014433756729740644). Didekode, kunci objek diurutkan.
     * - `$kasar` (kerangka tingkat `angka`): setiap angka (kolom, nilai JSON, angka di dalam teks) diganti `#`.
     */
    private static function normal(mixed $nilai, bool $kasar): mixed
    {
        if (is_int($nilai) || is_float($nilai) || (is_string($nilai) && is_numeric($nilai))) {
            return $kasar ? '#' : sprintf('%.8F', (float) $nilai + 0.0);
        }

        if (is_string($nilai) && in_array($nilai[0] ?? '', ['{', '['], true)) {
            $data = json_decode($nilai, true, 512, JSON_THROW_ON_ERROR);
            self::normalJson($data, $kasar);

            return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        }

        return is_string($nilai) && $kasar ? self::teksKasar($nilai) : $nilai;
    }

    private static function normalJson(mixed &$data, bool $kasar): void
    {
        if (is_float($data) || (is_int($data) && $kasar)) {
            $data = $kasar ? '#' : sprintf('%.14G', $data);

            return;
        }

        if (is_string($data) && $kasar) {
            $data = self::teksKasar($data);

            return;
        }

        if (! is_array($data)) {
            return;
        }

        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        foreach ($data as &$anak) {
            self::normalJson($anak, $kasar);
        }
    }

    private static function teksKasar(string $teks): string
    {
        return (string) preg_replace_callback(
            '/-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/',
            static fn (): string => '#',
            $teks,
        );
    }

    public function test_hasil_sesi_contoh_di_luar_profil_dilepas_sama_dengan_kode_lama(): void
    {
        ini_set('serialize_precision', '-1');
        $baru = $this->jalankan();

        $rekam = getenv('SIDIK_REKAM_DIFERENSIAL');
        if (is_string($rekam) && $rekam !== '') {
            file_put_contents($rekam, json_encode($baru['tepat'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
            file_put_contents($rekam.'.angka', json_encode($baru['angka'], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestSkipped("Rekaman ditulis ke {$rekam}(.angka).");
        }

        $angka = json_decode((string) file_get_contents(base_path(self::FIXTURE_ANGKA)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($angka), array_keys($baru['angka']), 'himpunan sesi contoh sama');
        $this->assertGreaterThan(20, count($angka), 'terlalu sedikit sesi yang diadu');

        foreach ($angka as $kasus => $lama) {
            $kini = $baru['angka'][$kasus];
            $this->assertSame($lama['kerangka'], $kini['kerangka'], "{$kasus}: struktur/teks jejak berubah");
            $this->assertCount(count($lama['angka']), $kini['angka'], "{$kasus}: jumlah baris berubah");

            foreach ($lama['angka'] as $i => $kolom) {
                foreach ($kolom as $k => $v) {
                    $w = $kini['angka'][$i][$k];
                    $this->assertSame($v === null, $w === null, "{$kasus} #{$i} {$k}: null berubah");
                    if ($v !== null) {
                        $this->assertEqualsWithDelta((float) $v, $w, 2e-8 + 1e-7 * abs((float) $v), "{$kasus} #{$i} {$k}: hasil hitung tersimpan berubah");
                    }
                }
            }
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            $tepat = json_decode((string) file_get_contents(base_path(self::FIXTURE_TEPAT)), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(array_keys($tepat), array_keys($baru['tepat']));

            foreach ($tepat as $kasus => $hash) {
                $this->assertSame($hash, $baru['tepat'][$kasus], "{$kasus}: hasil hitung tersimpan berubah (tepat)");
            }
        }
    }
}
