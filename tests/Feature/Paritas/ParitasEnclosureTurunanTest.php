<?php

namespace Tests\Feature\Paritas;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Standard;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\Enclosure\BathProfile;
use App\Services\Calibration\Profiles\Enclosure\EnclosureProfileBase;
use App\Services\Calibration\Profiles\Enclosure\FurnaceProfile;
use App\Services\Calibration\Profiles\Enclosure\InkubatorProfile;
use App\Services\Calibration\Profiles\Enclosure\OvenProfile;
use App\Services\Calibration\Profiles\Enclosure\RefrigeratorProfile;
use App\Support\Angka;
use App\Support\PenandaMetode;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\TestCase;

/**
 * PARITAS batch 10: Furnace, Bath, Refrigerator (`EnclosureProfileBase`) lawan kedua workbook master Enclosure
 * (Constant Yokogawa dan Recorder). Tidak ada workbook atau sampel master sendiri untuk ketiganya; kedua workbook
 * memilih jenis enclosure lewat `INPUT DATA!E5` (indeks `Tipe_Enclosure`). Oven dan Inkubator ikut sebagai kendali
 * (jenis sampel kedua workbook).
 *
 * Fixture `tests/Fixtures/paritas/batch10-enclosure-turunan.json`, dibangun `docs/skrip/gen-fixture-paritas-batch10.py`:
 * tutupan ketergantungan statis `INPUT DATA!E5` (hanya label `X7`/`U..`, CMC `VLOOKUP($U$21,CMC_Enclosure,2,0)`,
 * U95 dilaporkan `MAX(U..:CMC..)`, dan sel cetak `SERTIFIKAT!U25..`), tabel `Tipe_Enclosure` dan `CMC_Enclosure`,
 * dan skenario per jenis: U95 dilaporkan dan teks cetaknya dengan EMULASI rumus master (teks rumus dikunci di fixture)
 * atas nilai-cache. Bukan hitung ulang Excel; skenario kendali sama dengan cache.
 *
 * Masukan per set point: pembacaan jalur A sampel `tests/Fixtures/paritas/enclosure.json` (workbook yang sama, sha256
 * sama), yang rantai hitungnya sudah diadu di `ParitasEnclosureTest` (ENC-1 sampai ENC-4).
 *
 * Titik panggil: `EnclosureProfileBase::hitungPerGrup()` (preview, simpan, `CalibrationValidator`, `HitungUlangSesi`),
 * CMC dari `calibration_capabilities` hasil `DatabaseSeeder`, standar dari seeder.
 *
 * Nomor butir di `docs/paritas-batch10.md`: B10-3 (SELISIH, Bath Yokogawa: U hitung di atas CMC 1,2, selisih ENC-2
 * dan ENC-4 sampai ke U95).
 */
#[Group('paritas')]
class ParitasEnclosureTurunanTest extends TestCase
{
    use MenegakkanParitas;
    use RefreshDatabase;

    /**
     * U hitung aplikasi Bath, workbook Yokogawa SP1-SP4 (jalur A), diukur 3 Des 2026. SP3 memuat ENC-2 (U95 kalibrator
     * 0,12, master `O75` drift 0,0175); SP1, SP2, SP4 hanya ENC-4.
     */
    private const U_APLIKASI_BATH_YOKOGAWA = [1.22369024061458, 1.22227916115035, 1.24483636993643, 1.22893573036353];

    private const STANDAR = [
        'yokogawa' => 'Temperature Calibrator Yokogawa CA 150 Handy Cal',
        'recorder' => 'Temperature Recorder Graphtech GL840',
    ];

    /** @return array<string, mixed> */
    private static function f(string $kode): array
    {
        return self::fixtureParitas('batch10-enclosure-turunan')['workbook'][$kode];
    }

    /** @return array<string, mixed> sampel jalur A */
    private static function sampel(string $kode): array
    {
        return self::fixtureParitas('enclosure')['sampel'][$kode];
    }

    /** @return array<string, array{string, int, class-string}> nama lampiran, nomor Tipe_Enclosure, kelas profil */
    public static function jenis(): array
    {
        return [
            'Furnace' => ['Furnace', 2, FurnaceProfile::class],
            'Bath' => ['Bath', 3, BathProfile::class],
            'Refrigerator' => ['Refrigerator', 5, RefrigeratorProfile::class],
            'Oven (kendali)' => ['Oven', 1, OvenProfile::class],
            'Inkubator (kendali)' => ['Inkubator', 4, InkubatorProfile::class],
        ];
    }

    /** @return array<string, array{string}> */
    public static function workbook(): array
    {
        return ['yokogawa' => ['yokogawa'], 'recorder' => ['recorder']];
    }

    private function alat(string $nama, string $kode): Equipment
    {
        $kategori = EquipmentCategory::where('organization_id', 1)->where('nama', 'Suhu dan Kelembapan')->firstOrFail();

        return Equipment::factory()->create([
            'organization_id' => 1,
            'equipment_category_id' => $kategori->id,
            'nama_alat' => $nama,
            'nama_alat_kemampuan' => $nama,
            'satuan' => '°C',
            'resolusi' => $this->resolusiAlat($kode),
        ]);
    }

    /** Resolusi alat sampel = 2 x `nilai_n` baris budget `resolusi_alat` (sama dengan `ParitasEnclosureTest`). */
    private function resolusiAlat(string $kode): float
    {
        foreach (self::sampel($kode)['titik'][0]['budget'] as $b) {
            if ($b['komponen'] === 'resolusi_alat') {
                return 2 * self::nilai($b['nilai_n']);
            }
        }

        $this->fail("{$kode}: baris resolusi_alat tidak ada");
    }

    /**
     * Semua set point sampel `$kode` lewat jalur produksi profil `$nama`.
     *
     * @return list<array<string, mixed>>
     */
    private function hitungProduksi(string $nama, string $kode): array
    {
        $w = self::sampel($kode);
        $alat = $this->alat($nama, $kode);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);
        $standar = Standard::where('organization_id', 1)->where('nama', self::STANDAR[$kode])->firstOrFail();

        $titik = [];
        foreach ($w['titik'] as $i => $t) {
            $titik[] = [
                'titik_ke' => $i + 1,
                'titik_ukur' => self::nilai($t['setpoint']),
                'pembacaan' => [],
                'standard' => $standar,
                'konteks' => [
                    'tipe_sensor' => $w['tipe_sensor'],
                    'sensor_grid' => array_map(static function (array $s): array {
                        $e = ['no' => (int) self::nilai($s['no']), 'pembacaan' => $s['pembacaan_fc']['nilai']];
                        if (isset($s['kanal_input'])) {
                            $e['channel'] = (int) self::nilai($s['kanal_input']);
                        }

                        return $e;
                    }, $t['sensor']),
                    'indikator' => $t['indikator']['pembacaan']['nilai'],
                ],
            ];
        }

        $hasil = $profil->hitungPerGrup($titik, $alat);

        $this->assertSame([], $hasil['belum_dihitung'], "{$nama} {$kode}: semua set point dihitung");
        $this->assertCount(count($w['titik']), $hasil['hitungan']);

        return $hasil['hitungan'];
    }

    /** @return array<string, mixed> */
    private static function konteks(array $h): array
    {
        return collect($h['type_b_components'])->firstWhere('sumber', 'konteks_sesi');
    }

    /** @return array<string, mixed> skenario master untuk nomor `Tipe_Enclosure` */
    private static function skenario(string $kode, int $no): array
    {
        return collect(self::f($kode)['skenario'])->firstWhere('no', $no);
    }

    /** Teks U95 tercetak aplikasi: pintu yang sama dengan `pdf.blade.php` blok enclosure (`$nE`, kolom `u95`). */
    private static function teksU95(EnclosureProfileBase $profil, string $kode, float $u95): string
    {
        $desimal = $profil->formatCetakSertifikat($kode === 'recorder' ? 'recorder' : 'yokogawa')['desimal']['u95'];

        return self::keTitik(Angka::hasil($u95, (int) $desimal, tandaNol: true));
    }

    // ------------------------------------------------------------------ bukti tutupan

    /**
     * Ganti jenis enclosure hanya menyentuh label, CMC, U95 dilaporkan, dan sel cetak U95; sel U hitung tiap set point
     * di luar tutupan, dan pelacak dari pembacaan sensor (`INPUT DATA!D40`) sampai ke U dan U95 SP1. OFFSET hanya di
     * lembar tersembunyi `Interpolasi` dan tidak di tutupan (generator berhenti bila argumen statisnya di tutupan).
     */
    #[DataProvider('workbook')]
    public function test_ganti_jenis_hanya_menyentuh_cmc_u95_dilaporkan_dan_label(string $kode): void
    {
        $f = self::f($kode);
        $w = self::sampel($kode);

        $this->assertSame($w['berkas_sha256_12'], substr($f['workbook']['sha256'], 0, 12), "{$kode}: workbook = sampel enclosure.json");
        $this->assertSame(['Interpolasi'], array_keys($f['rumus_dinamis_per_lembar']), "{$kode}: OFFSET hanya di Interpolasi");
        $this->assertSame([], $f['referensi_kolom_utuh']);
        $this->assertSame('=_xlfn.IFNA(VLOOKUP(E5,Tipe_Enclosure,2,0),"")', $f['rumus_x7']);

        $tutupan = array_column($f['tutupan'], 'sel');
        foreach ($f['tutupan'] as $t) {
            $this->assertMatchesRegularExpression(
                '/^(=_xlfn\.IFNA\(VLOOKUP\(E5,Tipe_Enclosure,2,0\),""\)|=VLOOKUP\(\$U\$21,CMC_Enclosure,2,0\)|=MAX\(AC\d+:AI\d+\)|=\'PERHITUNGAN U95%\'!AC\d+|=\'INPUT DATA\'!X7|=U\d+)$/',
                $t['rumus'],
                "{$kode}: {$t['sel']} berbentuk label, CMC, MAX, atau rujukan langsung",
            );
            $this->assertMatchesRegularExpression('/^(INPUT DATA!X7|PERHITUNGAN U95%!(AC|U)\d+|SERTIFIKAT!U\d+)$/', $t['sel']);
        }

        foreach ($f['set_point'] as $i => $b) {
            $this->assertNotContains($b['u']['sel'], $tutupan, "{$kode} SP".($i + 1).': U hitung tidak bergantung pada jenis');
            $this->assertContains($b['cmc']['sel'], $tutupan);
            $this->assertContains($b['dilaporkan']['sel'], $tutupan);
            $this->assertContains($b['cetak']['sel'], $tutupan);
            // Sel U = sel U fixture enclosure.json, nilai sama.
            $this->assertSame($w['titik'][$i]['u']['sel'], $b['u']['sel']);
            $this->assertSame($w['titik'][$i]['u']['nilai'], $b['u']['nilai']);
            $this->assertSame($w['titik'][$i]['cmc']['sel'], $b['cmc']['sel']);
            $this->assertSame($w['titik'][$i]['dilaporkan']['sel'], $b['dilaporkan']['sel']);
        }
        $this->assertSame(
            [$f['set_point'][0]['u']['sel'], $f['set_point'][0]['dilaporkan']['sel'], $f['set_point'][0]['cetak']['sel']],
            $f['pelacak']['memuat'],
        );
    }

    /**
     * `CMC_Enclosure` kedua master (Yokogawa `DATABASE!R5:S10`, Recorder di fixture) = `calibration_capabilities` hasil
     * seeder produksi (`ketidakpastian_terbaik` baris `nama_alat`), untuk kelima jenis; kedua master sepakat. Profil
     * terpilih dari registry, dan nama `Tipe_Enclosure` kedua master (Recorder berspasi di belakang: `Oven `, `Bath `)
     * sama dengan nama lampiran profil setelah spasi dibuang.
     */
    #[DataProvider('jenis')]
    public function test_profil_terpilih_dan_cmc_master_sama_dengan_kemampuan_seeder(string $nama, int $no, string $kelas): void
    {
        $this->seed(DatabaseSeeder::class);

        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($nama, 'yokogawa'));
        $this->assertInstanceOf($kelas, $profil);
        $this->assertSame($nama, $profil->namaAlatKemampuan());
        foreach (['yokogawa', 'recorder'] as $kode) {
            $this->assertSame($nama, trim((string) collect(self::f($kode)['tipe_enclosure']['baris'])->firstWhere('no', $no)['nama']), "{$kode}: Tipe_Enclosure no. {$no}");
        }

        $kategori = EquipmentCategory::where('organization_id', 1)->where('nama', 'Suhu dan Kelembapan')->firstOrFail();
        $baris = CalibrationCapability::where('equipment_category_id', $kategori->id)->where('nama_alat', $nama)->get();

        $this->assertCount(1, $baris, "{$nama}: satu baris kemampuan");

        foreach (['yokogawa', 'recorder'] as $kode) {
            $master = collect(self::f($kode)['cmc_enclosure']['baris'])->first(static fn (array $r): bool => trim((string) $r['nama']) === $nama);
            $this->assertNotNull($master, "{$kode}: {$nama} ada di CMC_Enclosure");
            $this->assertSamaExcel(['sel' => $master['sel_cmc'], 'nilai' => $master['cmc']], (float) $baris[0]->ketidakpastian_terbaik, "{$kode}: CMC {$nama}");
            $this->assertSame($master['cmc'], self::skenario($kode, $no)['cmc'], "{$kode}: skenario no. {$no} membaca baris {$nama}");
        }
    }

    /**
     * Per jenis, kedua workbook, tiap set point: CMC yang dipakai aplikasi (jejak `konteks_sesi`) = CMC skenario
     * master; bila lantai CMC menang di kedua sisi, U95 tersimpan = CMC persis dan teks cetak sama dengan teks master
     * (format sel master `0.0`). Bila U hitung menang (Bath Yokogawa): B10-3.
     */
    #[DataProvider('jenis')]
    public function test_skenario_cmc_dan_u95_dilaporkan_sama_master_saat_lantai_cmc_menang(string $nama, int $no, string $kelas): void
    {
        $this->seed(DatabaseSeeder::class);
        $dibandingkan = 0;

        foreach (['yokogawa', 'recorder'] as $kode) {
            $sk = self::skenario($kode, $no);
            $hitungan = $this->hitungProduksi($nama, $kode);
            $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat($nama, $kode));

            foreach ($hitungan as $i => $h) {
                $tahap = "{$nama} {$kode} SP".($i + 1);
                $ks = self::konteks($h);
                $m = $sk['set_point'][$i];

                $this->assertSame($nama, $ks['enclosure'], "{$tahap}: enclosure di jejak");
                $this->assertSame($sk['cmc'], (float) $ks['cmc'], "{$tahap}: CMC = CMC_Enclosure master");

                if ($m['pemenang'] !== 'CMC') {
                    continue; // B10-3
                }

                $this->assertSame('cmc', $ks['sumber_u95'], "{$tahap}: lantai CMC menang di aplikasi juga");
                $this->assertSame($m['dilaporkan'], (float) $h['ketidakpastian_diperluas'], "{$tahap}: U95 dilaporkan = MAX master");
                $this->assertSame($m['teks'], self::teksU95($profil, $kode, (float) $h['ketidakpastian_diperluas']), "{$tahap}: teks cetak U95");
                $dibandingkan++;
            }
        }

        $this->assertGreaterThan(0, $dibandingkan, "{$nama}: minimal satu set point lantai CMC");
    }

    // ------------------------------------------------------------------ selisih

    /**
     * SELISIH B10-3 — Bath, workbook Yokogawa. CMC Bath 1,2 °C lebih ketat dari U hitung keempat set point sampel
     * (master 1,2223 sampai 1,2289), jadi U hitung yang dilaporkan di kedua sisi dan selisih ENC-4 (k polinomial lawan
     * kuantil eksak, semua set point) serta ENC-2 (SP3, U95 kalibrator membaca tabel drift) tidak lagi tertutup lantai
     * CMC. Teks cetak (format `0.0`) tetap `1.2` di kedua sisi pada sampel ini. Workbook Recorder: U hitung 1,17 di
     * bawah 1,2, lantai menang, tanpa selisih. Penerbitan Bath ditahan konfigurasi (TM-8).
     */
    #[Group('menunggu-keputusan-tm')]
    public function test_selisih_b10_3_bath_yokogawa_u_hitung_di_atas_cmc_enc2_enc4_sampai_ke_u95(): void
    {
        $this->seed(DatabaseSeeder::class);
        $sk = self::skenario('yokogawa', 3);
        $hitungan = $this->hitungProduksi('Bath', 'yokogawa');
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($this->alat('Bath', 'yokogawa'));

        // Lepas tahan tahap 2 (keputusan pemilik 4 Des 2026): Bath tidak lagi ditahan config; saklar
        // `bath.radiasi_pembebanan` bawaan `terbesar`, dan di sampel ini aturan jenis lain yang lebih besar menang,
        // jadi U95 aplikasi di bawah tetap angka yang sama. Titiknya bertanda perlu dicek TM.
        $this->assertArrayNotHasKey('bath', config('sertifikat.profil_ditahan'), 'Bath dilepas 4 Des 2026 (TM-8)');

        foreach ($hitungan as $i => $h) {
            $tahap = 'Bath yokogawa SP'.($i + 1);
            $m = $sk['set_point'][$i];
            $u = (float) $h['ketidakpastian_diperluas'];

            $this->assertSame('U', $m['pemenang'], "{$tahap}: master melaporkan U hitung");
            $this->assertSame(self::f('yokogawa')['set_point'][$i]['u']['nilai'], $m['dilaporkan'], "{$tahap}: dilaporkan master = U master");
            $this->assertSame('hitung', self::konteks($h)['sumber_u95'], "{$tahap}: aplikasi juga melaporkan U hitung");
            $penanda = PenandaMetode::baca($h['type_b_components']);
            $this->assertSame('terbesar', $penanda['pilihan'], "{$tahap}: bawaan saklar Bath");
            $this->assertSame('aturan_jenis_lain', $penanda['sumber_u95'], "{$tahap}: aturan jenis lain lebih besar");
            $this->assertTrue($penanda['perlu_cek_tm'], "{$tahap}: bertanda perlu dicek TM");
            $this->assertGreaterThan(1.2, $u);

            // Sisi aplikasi dikunci ke nilai persis (batas presisi float), bukan hanya pita.
            $this->assertSamaHitungUlang(self::U_APLIKASI_BATH_YOKOGAWA[$i], $u, "{$tahap}: U95 aplikasi persis", rel: 1e-12, mutlak: 0.0);
            $rel = abs($u - $m['dilaporkan']) / $m['dilaporkan'];
            if ($i === 2) {
                // ENC-2: U kalibrator 0,12 lawan 0,0175 master; U aplikasi 1,8 % lebih besar.
                $this->assertGreaterThan(1e-2, $rel, "{$tahap}: ENC-2 sampai ke U95");
                $this->assertLessThan(3e-2, $rel);
            } else {
                // ENC-4: k polinomial master lawan kuantil eksak, ~1,6e-6 relatif.
                $this->assertGreaterThan(1e-7, $rel, "{$tahap}: ENC-4 sampai ke U95");
                $this->assertLessThan(1e-5, $rel);
            }

            $this->assertSame('1.2', $m['teks'], "{$tahap}: teks master");
            $this->assertSame($m['teks'], self::teksU95($profil, 'yokogawa', $u), "{$tahap}: teks cetak sama pada sampel ini");
        }

        foreach (self::skenario('recorder', 3)['set_point'] as $i => $m) {
            $this->assertSame('CMC', $m['pemenang'], 'recorder SP'.($i + 1).': lantai 1,2 menang');
        }
    }

    // ------------------------------------------------------------------ batas rentang (3 Des 2026)

    /**
     * SP1 sampel `$kode` digeser utuh ke `$target` °C (pembacaan sensor dan Indikator ditambah selisih yang sama,
     * sebaran tidak berubah), tipe sensor `$tipe`, lewat `hitungPerGrup()` profil `$nama`.
     *
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function hasilDigeser(string $nama, string $kode, string $tipe, float $target): array
    {
        $w = self::sampel($kode);
        $t = $w['titik'][0];
        $geser = $target - self::nilai($t['setpoint']);
        $alat = $this->alat($nama, $kode);
        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);
        $standar = Standard::where('organization_id', 1)->where('nama', self::STANDAR[$kode])->firstOrFail();

        return $profil->hitungPerGrup([[
            'titik_ke' => 1,
            'titik_ukur' => $target,
            'pembacaan' => [],
            'standard' => $standar,
            'konteks' => [
                'tipe_sensor' => $tipe,
                'sensor_grid' => array_map(static function (array $s) use ($geser): array {
                    $e = ['no' => (int) self::nilai($s['no']), 'pembacaan' => array_map(static fn ($v): float => (float) $v + $geser, $s['pembacaan_fc']['nilai'])];
                    if (isset($s['kanal_input'])) {
                        $e['channel'] = (int) self::nilai($s['kanal_input']);
                    }

                    return $e;
                }, $t['sensor']),
                'indikator' => array_map(static fn ($v): float => (float) $v + $geser, $t['indikator']['pembacaan']['nilai']),
            ],
        ]], $alat);
    }

    /**
     * Titik di luar rentang tabel sensor/kalibrator (`database/data/tabel-kalibrator-enclosure.json`) tidak lagi
     * memakai nilai titik tepi diam-diam, dan Furnace di atas 500 °C serta Refrigerator di bawah 0 °C ditahan
     * (keputusan pemilik 3 Des 2026). Rentang dari JSON: sensor Yokogawa Type K koreksi 0-500 / U95 0-400 °C,
     * Type N -20-1000 °C; sensor Recorder Type K 0-400 °C. Kasus "dihitung" adalah batas yang masih di dalam rentang.
     */
    public function test_batas_rentang_furnace_refrigerator_dan_tabel_sensor(): void
    {
        $this->seed(DatabaseSeeder::class);

        $kasus = [
            // nama, workbook, tipe, set point, null = dihitung | potongan alasan
            ['Furnace', 'yokogawa', 'Type N', 500.0, null],
            // Lepas tahan 4 Des 2026 (keputusan pemilik): aturan suhu Furnace > 500 °C / Refrigerator < 0 °C (#326)
            // dicabut; Type N mengikuti master (tabel -20 sampai 1000 °C) dan dihitung.
            ['Furnace', 'yokogawa', 'Type N', 600.0, null],
            ['Furnace', 'yokogawa', 'Type N', 1000.0, null],
            ['Furnace', 'yokogawa', 'Type K', 400.0, null],
            ['Furnace', 'yokogawa', 'Type K', 500.0, 'U95 sensor di luar tabel (titik 500 °C; tabel 0 sampai 400 °C)'],
            ['Furnace', 'recorder', 'Type K', 400.0, null],
            ['Furnace', 'recorder', 'Type K', 500.0, 'koreksi sensor di luar tabel (titik 500 °C; tabel 0 sampai 400 °C)'],
            ['Refrigerator', 'recorder', 'Type K', 0.0, null],
            ['Refrigerator', 'yokogawa', 'Type N', 0.0, null],
            ['Refrigerator', 'recorder', 'Type K', -20.0, 'koreksi sensor di luar tabel (titik -20 °C; tabel 0 sampai 400 °C)'],
            ['Refrigerator', 'yokogawa', 'Type N', -20.0, null],
            // Aturan tabel berdiri sendiri (bukan hanya aturan tahan profil): Inkubator Recorder di -20 °C.
            ['Inkubator', 'recorder', 'Type K', -20.0, 'koreksi sensor di luar tabel (titik -20 °C; tabel 0 sampai 400 °C)'],
        ];

        foreach ($kasus as [$nama, $kode, $tipe, $sp, $alasan]) {
            $label = "{$nama} {$kode} {$tipe} {$sp} °C";
            $hasil = $this->hasilDigeser($nama, $kode, $tipe, $sp);

            if ($alasan === null) {
                $this->assertSame([], $hasil['belum_dihitung'], "{$label}: dihitung");
                $this->assertCount(1, $hasil['hitungan'], $label);

                continue;
            }

            $this->assertSame([], $hasil['hitungan'], "{$label}: tidak ada baris hitungan");
            $this->assertCount(1, $hasil['belum_dihitung'], $label);
            $this->assertStringContainsString($alasan, $hasil['belum_dihitung'][0]['alasan'], $label);
        }
    }
}
