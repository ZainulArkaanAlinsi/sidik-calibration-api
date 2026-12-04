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
 * dilepas (Tekanan x3, Piston x4, Bath) identik byte demi byte dengan kode sebelum PR ini.
 *
 * Rekaman `tests/Fixtures/lepas-tahan-2-diferensial.json` dibuat dari `origin/main` 30fb9749 dengan
 * `SIDIK_REKAM_DIFERENSIAL=<path>`: tiap sesi = sha256 seluruh kolom baris `uncertainty_calculations` (urut
 * `titik_ke`), kecuali id, kunci sesi, cap waktu, dan kolom baru `perlu_cek_tm`, sesudah bentuk simpanan yang
 * bergantung mesin database dinormalkan ([normal]); rekaman awal dari SQLite gagal di MySQL di semua sesi.
 */
class LepasTahanTahap2DiferensialTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Satu rekaman per mesin database. Kolom `decimal(20,8)` disimpan SQLite sebagai float penuh dan dibulatkan
     * MySQL (diamati: `ketidakpastian_gabungan` sesi 2405.32.A.NK 4,11487330 di SQLite `%.8F` lawan 4,11487331 di MySQL), jadi satu hash
     * untuk dua mesin tidak mungkin tanpa membuang digit. Kedua rekaman dibuat dari kode yang sama (30fb9749).
     */
    private const FIXTURE = [
        'sqlite' => 'tests/Fixtures/lepas-tahan-2-diferensial.json',
        'mysql' => 'tests/Fixtures/lepas-tahan-2-diferensial.mysql.json',
    ];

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
                ->map(static function (UncertaintyCalculation $b): array {
                    $kolom = array_map(self::normal(...), array_diff_key($b->getAttributes(), array_flip(self::ABAIKAN)));
                    // Urutan kolom ikut mesin: migrasi `->after()` diabaikan SQLite (kolom baru di ekor).
                    ksort($kolom, SORT_STRING);

                    return $kolom;
                })
                ->all();

            $hasil[$sesi->nomor_sesi.'|'.$kode] = hash('sha256', json_encode($baris, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        }

        ksort($hasil);

        return $hasil;
    }

    /**
     * Bentuk simpanan yang bergantung mesin database dinormalkan, isinya tidak:
     * - angka (kolom `decimal(20,8)`): SQLite menyimpan float penuh, MySQL membulatkan ke 8 desimal dan memulangkan
     *   teks `0.00000000`. Keduanya dibandingkan sebagai `%.8F`, yaitu presisi kolomnya.
     * - kolom JSON (`type_b_components`): MySQL menyusun ulang kunci objek, menambah spasi, dan double di dalamnya bisa
     *   bergeser satu ulp (diamati 4 Des 2026, jangka sorong 001-CAL-126: PHP menulis 0,014433756729740645, MySQL
     *   memulangkan 0,014433756729740644; itu dua double berbeda, dan hash CI beda dengan hash MySQL lokal). Didekode,
     *   kunci objek diurutkan, double dibandingkan pada 14 angka penting (`%.14G`, jauh di atas 1 ulp, jauh di bawah
     *   digit mana pun yang tercetak).
     */
    private static function normal(mixed $nilai): mixed
    {
        if (is_int($nilai) || is_float($nilai) || (is_string($nilai) && is_numeric($nilai))) {
            // `+ 0.0` membuang nol negatif (`-0.00000000` di SQLite lawan `0.00000000` di MySQL).
            return sprintf('%.8F', (float) $nilai + 0.0);
        }

        if (is_string($nilai) && ($nilai[0] ?? '') !== '' && in_array($nilai[0], ['{', '['], true)) {
            $data = json_decode($nilai, true, 512, JSON_THROW_ON_ERROR);
            self::urutkanKunci($data);

            return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        }

        return $nilai;
    }

    private static function urutkanKunci(mixed &$data): void
    {
        if (is_float($data)) {
            $data = sprintf('%.14G', $data);

            return;
        }

        if (! is_array($data)) {
            return;
        }

        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        foreach ($data as &$anak) {
            self::urutkanKunci($anak);
        }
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

        $lama = json_decode((string) file_get_contents(base_path(self::FIXTURE[DB::connection()->getDriverName()])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(array_keys($lama), array_keys($baru), 'himpunan sesi contoh sama');
        $this->assertGreaterThan(20, count($baru), 'terlalu sedikit sesi yang diadu');

        foreach ($lama as $kasus => $hash) {
            $this->assertSame($hash, $baru[$kasus], "{$kasus}: hasil hitung tersimpan berubah");
        }
    }
}
