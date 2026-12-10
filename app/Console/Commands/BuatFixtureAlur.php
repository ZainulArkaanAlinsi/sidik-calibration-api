<?php

namespace App\Console\Commands;

use App\Models\CalibrationSession;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Simulasi\AlurUji;
use App\Services\Simulasi\PayloadDariSesi;
use App\Services\Simulasi\PemanggilApiInternal;
use Database\Seeders\AutoclaveSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Membuat `database/uji-alur/<profil>.json`: bahan bacaan uji alur penuh
 * (`AlurUji`), dari sesi contoh seeder (angka workbook master).
 *
 * Alat pengembang, bukan alat produksi: jalankan di database yang sudah di-seed
 * (`migrate --seed`), commit hasilnya. `--verifikasi` mengirim tiap muatan ke
 * `POST /api/calibrations/preview` (tidak menulis apa pun) dan mengadu jumlah titik
 * terhitung ke sesi asalnya — itu yang membuktikan pembalik muatan benar.
 */
class BuatFixtureAlur extends Command
{
    protected $signature = 'simulasi:fixture-alur {--profil= : satu kode profil} {--verifikasi : adu ke endpoint preview}';

    protected $description = 'Bangun bahan uji alur penuh per profil dari sesi contoh seeder';

    /** Profil tanpa sesi contoh sendiri meminjam sesi saudaranya (mesin hitung enclosure sama). */
    private const PINJAM = ['furnace' => 'oven', 'bath' => 'inkubator', 'refrigerator' => 'inkubator'];

    public function handle(CalibrationProfileRegistry $registry, AlurUji $alur, PemanggilApiInternal $api): int
    {
        @mkdir(base_path('database/uji-alur'), 0777, true);
        $gagal = 0;

        foreach ($registry->semua() as $profil) {
            if ($this->option('profil') && $this->option('profil') !== $profil->kode()) {
                continue;
            }

            $sumber = self::PINJAM[$profil->kode()] ?? $profil->kode();
            $sesi = null;

            if ($profil->kode() === 'autoclave') {
                $this->fixtureAutoklaf($profil);

                continue;
            }

            foreach (CalibrationSession::with('equipment.category')->has('rawMeasurements')->orderBy('id')->get() as $s) {
                if ($registry->untukAlat($s->equipment)->kode() === $sumber) {
                    $sesi = $s;
                    break;
                }
            }

            if ($sesi === null) {
                $this->warn("{$profil->kode()}: tidak ada sesi contoh bersama baris mentah — dilewati.");
                $gagal++;

                continue;
            }

            $bahan = PayloadDariSesi::dari($sesi);
            $a = $sesi->equipment;
            $fx = [
                'profil' => $profil->kode(),
                'sumber_sesi' => $sesi->nomor_sesi,
                'alat' => [
                    'nama_alat_kemampuan' => $profil->namaAlatKemampuan(),
                    'merk' => $a->merk, 'model' => $a->model, 'range_min' => $a->range_min, 'range_max' => $a->range_max,
                    'satuan' => $a->satuan, 'resolusi' => $a->resolusi, 'resolusi_rentang' => $a->resolusi_rentang,
                    'toleransi' => $a->toleransi, 'lokasi' => $a->lokasi,
                ],
                'kategori' => ['kode' => $a->category?->kode, 'nama' => $a->category?->nama],
                'sesi' => $bahan['sesi'],
                'measurements' => $bahan['measurements'],
            ];

            file_put_contents(
                base_path('database/uji-alur/'.$profil->kode().'.json'),
                json_encode($fx, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n",
            );

            if (! $this->option('verifikasi')) {
                $this->line("{$profil->kode()}: ditulis dari sesi {$sesi->nomor_sesi}");

                continue;
            }

            $this->line($this->verifikasi($profil, $sesi, $fx, $alur, $api) ?: ($gagal++ ? '' : ''));
        }

        return $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Autoklaf tidak punya baris mentah (hasilnya satu snapshot); masukannya diambil dari data ukur
     * master di `AutoclaveSeeder::dataUkur()` — bentuknya persis muatan `POST /calibrations/autoclave`.
     */
    private function fixtureAutoklaf($profil): void
    {
        $sesi = CalibrationSession::with('equipment.category', 'thermohygro')->whereNotNull('hasil_autoclave')->orderBy('id')->first();

        if ($sesi === null) {
            $this->warn('autoclave: tidak ada sesi contoh — dilewati.');

            return;
        }

        $metode = new \ReflectionMethod(AutoclaveSeeder::class, 'dataUkur');
        $data = $metode->invoke(new AutoclaveSeeder);
        $kepala = PayloadDariSesi::kepalaDari($sesi);
        $a = $sesi->equipment;

        file_put_contents(base_path('database/uji-alur/autoclave.json'), json_encode([
            'profil' => 'autoclave',
            'sumber_sesi' => $sesi->nomor_sesi.' + AutoclaveSeeder::dataUkur()',
            'alat' => [
                'nama_alat_kemampuan' => $profil->namaAlatKemampuan(),
                'merk' => $a->merk, 'model' => $a->model, 'range_min' => $a->range_min, 'range_max' => $a->range_max,
                'satuan' => $a->satuan, 'resolusi' => $a->resolusi, 'resolusi_rentang' => $a->resolusi_rentang,
                'toleransi' => $a->toleransi, 'lokasi' => $a->lokasi,
            ],
            'kategori' => ['kode' => $a->category?->kode, 'nama' => $a->category?->nama],
            'sesi' => $kepala,
            'autoclave' => $data,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n");

        $this->line('autoclave: ditulis dari AutoclaveSeeder::dataUkur()');
    }

    /** @param array<string, mixed> $fx */
    private function verifikasi($profil, CalibrationSession $sesi, array $fx, AlurUji $alur, PemanggilApiInternal $api): string
    {
        try {
            $org = $sesi->organization;
            $muatan = $alur->muatan($org, $profil, $fx, $sesi->equipment, $sesi->equipment->customer);

            if (is_string($muatan)) {
                return "{$profil->kode()}: GAGAL muatan — {$muatan}";
            }

            $user = User::where('organization_id', $org->id)->where('status', 'aktif')->orderBy('id')->first();
            [$kode, $isi] = $api->kirimDiOrganisasi($user, (int) $org->id, 'POST', '/api/calibrations/preview', $muatan);

            if ($kode !== 200) {
                return "{$profil->kode()}: GAGAL preview HTTP {$kode} ".substr(json_encode($isi['errors'] ?? $isi['message'] ?? $isi), 0, 300);
            }

            $titik = count($isi['data']['titik'] ?? []);
            $asal = DB::table('uncertainty_calculations')->where('calibration_session_id', $sesi->id)->count();
            $belum = count($isi['data']['belum_dihitung'] ?? []);

            return $titik === $asal && $belum === 0
                ? "{$profil->kode()}: OK {$titik}/{$asal} titik"
                : "{$profil->kode()}: BEDA preview {$titik} titik vs asal {$asal}, belum_dihitung {$belum}";
        } catch (Throwable $e) {
            return "{$profil->kode()}: GAGAL ".class_basename($e).': '.substr($e->getMessage(), 0, 200);
        }
    }
}
