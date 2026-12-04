<?php

namespace Tests\Unit;

use App\Console\Commands\DrafStandarEnclosure;
use App\Services\Calibration\Profiles\Enclosure\BathProfile;
use App\Support\DriftRekamanKalibrator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `database/data/tabel-kalibrator-enclosure-2026.json` dan `rekaman-drift-recorder-enclosure-2026.json` diadu sel
 * demi sel ke ekspor CSV master 12 Nov 2026 (`Project-PT-Sidik/.../Master_Olah_Data_Suhu_Enclosure_*_2026-11-12/`,
 * Excel COM read-only, nilai `Value2`). Alamat sel diambil dari `skemaAcuan()` profil enclosure (alamat yang sama
 * yang dipakai Studio), bukan disalin ulang di sini. Pembulatan: 10 angka penting, |x| < 1e-9 = 0 (sama dengan
 * `tabel-kalibrator-enclosure.json`, lihat `TabelKalibratorEnclosureCocokMasterTest` §2-§3).
 */
class DataStandarEnclosure2026Test extends TestCase
{
    private const DIR = 'Project-PT-Sidik/alat-alat-Pt-Sidik/suhu_&_kelembapan/';

    private const CSV = [
        'STANDAR KALIBRATOR' => self::DIR.'Master_Olah_Data_Suhu_Enclosure_Yokogawa_2026-11-12/STANDAR KALIBRATOR.csv',
        'Standar_Kalibrator' => self::DIR.'Master_Olah_Data_Suhu_Enclosure_Recorder_2026-11-12/Standar_Kalibrator.csv',
    ];

    private const DIR_DRIFT = self::DIR.'Master_Olah_Data_Suhu_Enclosure_Recorder_2026-11-12/';

    /** @return array<string, mixed> */
    private static function berkasData(string $berkas): array
    {
        return json_decode((string) file_get_contents(database_path('data/'.$berkas)), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<list<string>> */
    private static function csv(string $relatif): array
    {
        static $cache = [];

        if (! isset($cache[$relatif])) {
            $f = fopen(base_path($relatif), 'r');
            $baris = [];
            while (($r = fgetcsv($f, escape: '\\')) !== false) {
                $baris[] = $r;
            }
            fclose($f);
            $cache[$relatif] = $baris;
        }

        return $cache[$relatif];
    }

    private static function sel(string $relatif, string $alamat): string
    {
        [$kolom, $baris] = Coordinate::coordinateFromString($alamat);

        return trim(self::csv($relatif)[(int) $baris - 1][Coordinate::columnIndexFromString($kolom) - 1] ?? '');
    }

    private static function bulat(float $x): float
    {
        return abs($x) < 1e-9 ? 0.0 : (float) sprintf('%.10G', $x);
    }

    private static function kunciSuhu(string $s): string
    {
        $f = (float) $s;

        return $f == (int) $f ? (string) (int) $f : (string) $f;
    }

    public function test_setiap_nilai_tabel_2026_sama_dengan_sel_master_12_nov(): void
    {
        $isi = self::berkasData(DrafStandarEnclosure::BERKAS_ISI);
        $skema = (new BathProfile)->skemaAcuan();
        $dicek = 0;
        $ditahan = [];

        foreach ($skema['lembar'] as $lembar) {
            if (($lembar['kunci'] ?? null) !== 'titik') {
                continue;
            }

            [$asalKunci, $asalNilai] = [$lembar['kolom'][0]['asal'], $lembar['kolom'][1]['asal']];
            [$sheet, $rentangKunci] = explode('!', $asalKunci);
            [, $rentangNilai] = explode('!', $asalNilai);
            [$k0, $k1] = explode(':', $rentangKunci);
            [$n0] = explode(':', $rentangNilai);
            [$kolKunci, $b0] = Coordinate::coordinateFromString($k0);
            [, $b1] = Coordinate::coordinateFromString($k1);
            [$kolNilai] = Coordinate::coordinateFromString($n0);
            $tabel = data_get($isi, str_replace('/', '.', $lembar['jalur'])) ?? [];
            $diharapkan = [];

            for ($b = (int) $b0; $b <= (int) $b1; $b++) {
                $suhu = self::sel(self::CSV[$sheet], $kolKunci.$b);
                $nilai = self::sel(self::CSV[$sheet], $kolNilai.$b);

                if ($suhu === '' || $nilai === '' || str_contains($nilai, '#') || ! is_numeric($nilai)) {
                    continue;
                }

                $diharapkan[self::kunciSuhu($suhu)] = [self::bulat((float) $nilai), "{$sheet}!{$kolNilai}{$b}"];
            }

            foreach ($diharapkan as $suhu => [$nilai, $alamat]) {
                if (! array_key_exists($suhu, $tabel)) {
                    $ditahan[] = $lembar['jalur'].'/'.$suhu;

                    continue;
                }

                $this->assertSame($nilai, (float) $tabel[$suhu], "{$lembar['jalur']}/{$suhu} = {$alamat}");
                $dicek++;
            }

            $this->assertSame([], array_diff(array_map('strval', array_keys($tabel)), array_map('strval', array_keys($diharapkan))), "{$lembar['jalur']}: tidak ada titik karangan");
        }

        $this->assertGreaterThan(2500, $dicek);

        // Titik -20 °C yang ditahan = persis konvensi berkas lama (peta-sel/enclosure.json `tidak_dipetakan`).
        $this->assertCount(60, $ditahan);
        foreach ($ditahan as $jalur) {
            $this->assertMatchesRegularExpression('#^(meter/recorder/u95/Type [NK]/\d+|sensor/recorder/(koreksi|u95)/Type N/\d+)/-20$#', $jalur);
        }
    }

    public function test_drift_dan_edisi_tabel_2026_sama_dengan_sel_master(): void
    {
        $isi = self::berkasData(DrafStandarEnclosure::BERKAS_ISI);
        $rec = self::CSV['Standar_Kalibrator'];
        $cy = self::CSV['STANDAR KALIBRATOR'];

        $this->assertSame('master-2026-11-12', $isi['edisi_standar']['kode']);
        $this->assertSame(['Type N' => (float) self::sel($rec, 'AU8'), 'Type K' => (float) self::sel($rec, 'AU9')], $isi['meter']['recorder']['drift']);
        $this->assertSame([0.25, 0.4], [(float) self::sel($rec, 'AU8'), (float) self::sel($rec, 'AU9')]);
        $this->assertSame(['Type N' => (float) self::sel($rec, 'AU15'), 'Type K' => (float) self::sel($rec, 'AU16')], $isi['sensor']['recorder']['drift']);
        $this->assertSame(self::bulat((float) self::sel($cy, 'AA7')), $isi['meter']['yokogawa']['drift']['Type N']);
        $this->assertSame(self::bulat((float) self::sel($cy, 'AA8')), $isi['meter']['yokogawa']['drift']['Type K']);
    }

    public function test_aturan_drift_rekaman_sertifikat_menghasilkan_sel_master(): void
    {
        $rekaman = self::berkasData(DrafStandarEnclosure::BERKAS_REKAMAN_DRIFT);
        $isi = self::berkasData(DrafStandarEnclosure::BERKAS_ISI);
        $this->assertSame(['Type K', 'Type N'], array_keys($rekaman['tipe']));

        foreach ($rekaman['tipe'] as $tipe => $r) {
            $csv = self::DIR_DRIFT.$r['berkas'];

            foreach ($r['pasangan'] as $p) {
                // Nilai rekaman = sel lembar Drift (sertifikat lama & baru), satu per kanal C..V.
                foreach (['lama' => $p['sel_lama'], 'baru' => $p['sel_baru']] as $sisi => $rentang) {
                    [$awal] = explode(':', $rentang);
                    [, $baris] = Coordinate::coordinateFromString($awal);
                    for ($i = 0; $i < 20; $i++) {
                        $this->assertSame((float) self::sel($csv, Coordinate::stringFromColumnIndex(3 + $i).$baris), (float) $p[$sisi][$i], "{$tipe} {$p['titik']} {$sisi} CH".($i + 1));
                    }
                }

                // Sertifikat baru = tabel koreksi recorder 2026 yang dipakai hitungan (rumus lembar Drift merujuk Standar_Kalibrator).
                foreach ($p['baru'] as $i => $v) {
                    $this->assertEqualsWithDelta($v, $isi['meter']['recorder']['koreksi'][$tipe][(string) ($i + 1)][$p['titik']], 1e-9, "{$tipe} {$p['titik']} CH".($i + 1).' = koreksi 2026');
                }

                [, $barisBaru] = Coordinate::coordinateFromString(explode(':', $p['sel_baru'])[0]);
                $this->assertEqualsWithDelta((float) self::sel($csv, 'W'.$barisBaru), DriftRekamanKalibrator::selisih($p['lama'], $p['baru']), 1e-12, "{$tipe} W{$barisBaru}");
            }

            $this->assertEqualsWithDelta((float) self::sel($csv, $r['sel_hasil']), DriftRekamanKalibrator::drift($r['pasangan']), 1e-12, "{$tipe} {$r['sel_hasil']}");
            $this->assertSame($isi['meter']['recorder']['drift'][$tipe], DriftRekamanKalibrator::drift($r['pasangan']));
        }

        $this->assertSame(0.4, DriftRekamanKalibrator::drift($rekaman['tipe']['Type K']['pasangan']));
        $this->assertSame(0.25, DriftRekamanKalibrator::drift($rekaman['tipe']['Type N']['pasangan']));
        $this->assertSame($isi, DrafStandarEnclosure::isiTerperiksa());
    }

    /** @return array<string, array{\Closure(array<string, mixed>): array<string, mixed>, string}> */
    public static function rekamanRusak(): array
    {
        return [
            'Type N hilang' => [static function (array $r): array {
                unset($r['tipe']['Type N']);

                return $r;
            }, 'drift Type N'],
            'Type K tanpa pasangan' => [static function (array $r): array {
                $r['tipe']['Type K']['pasangan'] = [];

                return $r;
            }, 'drift Type K'],
            'drift master beda' => [static function (array $r): array {
                $r['tipe']['Type K']['drift_master'] = 0.5;

                return $r;
            }, 'Drift recorder Type K'],
        ];
    }

    #[DataProvider('rekamanRusak')]
    public function test_rekaman_drift_wajib_lengkap_dan_cocok(\Closure $rusak, string $pesan): void
    {
        $isi = self::berkasData(DrafStandarEnclosure::BERKAS_ISI);
        $rekaman = $rusak(self::berkasData(DrafStandarEnclosure::BERKAS_REKAMAN_DRIFT));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($pesan);
        DrafStandarEnclosure::periksa($isi, $rekaman);
    }
}
