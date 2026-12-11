<?php

namespace App\Services\Simulasi;

use App\Models\CalibrationSession;
use App\Models\RawMeasurement;
use App\Support\JangkaSorongMentah;
use App\Support\SieveMentah;
use Illuminate\Support\Collection;

/**
 * Pembacaan mentah sebuah sesi contoh (seeder, dari workbook master) -> muatan
 * `POST /api/calibrations` yang membentuk baris mentah yang sama.
 *
 * Dipakai SEKALI, saat membuat berkas bahan uji alur penuh
 * (`php artisan simulasi:fixture-alur`, hasilnya `database/uji-alur/<profil>.json`).
 * Saat tahap `alur` jalan, yang dibaca berkas itu — bukan sesi seeder, karena
 * produksi tidak punya sesi contoh. Angkanya angka master: alat yang sama, titik
 * yang sama, jadi masuk rentang dan pita CMC alatnya dengan sendirinya.
 *
 * Kebalikan dari `CalibrationController::susunPengukuran()` — tiap keluarga
 * alat punya bentuk muatan sendiri. Kebenarannya dibuktikan di
 * `simulasi:fixture-alur --verifikasi` (muatan dikirim ke `preview`, jumlah
 * titik terhitungnya diadu ke sesi asal), bukan dari membaca kode ini.
 */
final class PayloadDariSesi
{
    /** Peran yang namanya sama dengan kunci muatan, dikirim apa adanya sebagai deret. */
    private const PERAN_LANGSUNG = [
        'tekanan_up', 'tekanan_down',
        'piston_kumulatif', 'piston_suhu_air',
        'gaya_pos_0', 'gaya_pos_90', 'gaya_pos_180', 'gaya_pos_270', 'gaya_up', 'gaya_down',
        'hydro_massa', 'hydro_suhu',
        'vol_kosong', 'vol_isi', 'vol_suhu',
        'flow_uut_pembacaan', 'flow_std_pembacaan', 'flow_suhu_awal', 'flow_suhu_akhir', 'flow_densitas',
        'flow_berat_isi', 'flow_berat_kosong', 'flow_waktu',
        'at_s1', 'at_t1', 'at_t2', 'at_s2',
    ];

    /** Studio butuh ID standar per titik (nama bisa kembar); bahan uji alur tetap hanya memakai nama. */
    private static bool $denganId = false;

    /**
     * Sama dengan [dari], tetapi tiap titik membawa `standard_id` sebelah `standar_nama`.
     *
     * @return array{sesi: array<string, mixed>, measurements: list<array<string, mixed>>}
     */
    public static function dariDenganId(CalibrationSession $sesi): array
    {
        self::$denganId = true;

        try {
            return self::dari($sesi);
        } finally {
            self::$denganId = false;
        }
    }

    /** @return array<string, mixed> */
    private static function standar(?RawMeasurement $baris): array
    {
        $hasil = ['standar_nama' => $baris?->standard?->nama];

        if (self::$denganId && $baris?->standard_id !== null) {
            $hasil['standard_id'] = (int) $baris->standard_id;
        }

        return $hasil;
    }

    /**
     * @return array{sesi: array<string, mixed>, measurements: list<array<string, mixed>>}
     */
    public static function dari(CalibrationSession $sesi): array
    {
        $sesi->loadMissing(['rawMeasurements.standard', 'standard', 'thermohygro']);

        $baris = $sesi->rawMeasurements->sortBy([['titik_ke', 'asc'], ['pembacaan_ke', 'asc'], ['sensor_ke', 'asc']])->values();
        $sesudah = $baris->where('tahap', 'sesudah_adjustment')->values();
        $sebelum = $baris->where('tahap', 'sebelum_adjustment')->values();

        $perans = $sesudah->pluck('peran_sensor')->filter()->unique()->values()->all();

        $measurements = match (true) {
            in_array('termokopel', $perans, true) => self::grid($sesudah),
            in_array('z1', $perans, true) => self::timbangan($sesudah),
            in_array('waktu_standar', $perans, true) => self::deretBernama($sesudah, ['waktu_standar' => 'standar', 'waktu_uut' => 'uut']),
            in_array('mikro_pembacaan', $perans, true) => self::deretTunggal($sesudah, 'mikro_pembacaan'),
            in_array('hg_pembacaan', $perans, true) => self::deretTunggal($sesudah, 'hg_pembacaan'),
            in_array('di_pembacaan', $perans, true) => self::dial($sesudah),
            in_array('js_outside_pembacaan', $perans, true) => self::jangkaSorong($sesudah),
            in_array('sieve_warp', $perans, true) => [],
            in_array('standar', $perans, true) => self::deretBernama($sesudah, ['standar' => 'standar', 'uut' => 'uut']),
            array_intersect($perans, self::PERAN_LANGSUNG) !== [] => self::deretBernama(
                $sesudah,
                array_combine(self::PERAN_LANGSUNG, self::PERAN_LANGSUNG),
            ),
            default => self::generik($sesudah, $sebelum),
        };

        $kepala = self::kepala($sesi);

        if (in_array('sieve_warp', $perans, true)) {
            $kepala['spesifikasi_alat'] = self::tanamOpeningSieve($kepala['spesifikasi_alat'] ?? [], $sesudah);
        }

        return [
            'sesi' => $kepala,
            'measurements' => $measurements,
        ];
    }

    /**
     * Sieve membawa semua pembacaannya di `spesifikasi_alat.sieve.opening`
     * (satu elemen per opening: no, warp, weft, kawat), bukan di `measurements`.
     *
     * @param  array<string, mixed>  $spek
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @return array<string, mixed>
     */
    private static function tanamOpeningSieve(array $spek, Collection $sesudah): array
    {
        $opening = [];

        foreach (SieveMentah::PARAMETER as $peran => $parameter) {
            foreach ($sesudah->where('peran_sensor', $peran) as $b) {
                $no = (int) $b->pembacaan_ke;
                $opening[$no]['no'] = $no;
                $opening[$no][$parameter] = self::angka($b->pembacaan);
            }
        }

        ksort($opening);
        $spek[SieveMentah::KUNCI_SESI]['opening'] = array_values($opening);

        return $spek;
    }

    /** @return array<string, mixed> */
    public static function kepalaDari(CalibrationSession $sesi): array
    {
        $sesi->loadMissing(['standard', 'thermohygro']);

        return self::kepala($sesi);
    }

    /** @return array<string, mixed> */
    private static function kepala(CalibrationSession $sesi): array
    {
        $kepala = [
            'standar_nama' => $sesi->standard?->nama,
            'thermohygro_nama' => $sesi->thermohygro?->nama,
            'hari_sebelum_terima' => $sesi->tanggal_terima !== null && $sesi->tanggal_kalibrasi !== null
                ? max(0, (int) $sesi->tanggal_terima->diffInDays($sesi->tanggal_kalibrasi, false))
                : 0,
        ];

        foreach ([
            'lokasi', 'suhu_awal', 'suhu_akhir', 'kelembaban_awal', 'kelembaban_akhir', 'tekanan_awal', 'tekanan_akhir',
            'alat_merk', 'alat_model', 'alat_serial_number', 'spesifikasi_alat', 'mode_kalibrasi', 'tipe_sensor',
            'alat_bantu', 'tipe_pencelupan', 'titik_es', 'catatan_teknisi',
        ] as $kolom) {
            $nilai = $sesi->{$kolom};

            if ($nilai !== null && $nilai !== '' && $nilai !== []) {
                $kepala[$kolom] = $nilai;
            }
        }

        return $kepala;
    }

    /**
     * @param  Collection<int, RawMeasurement>  $baris
     * @return list<mixed>
     */
    private static function deret(Collection $baris, string $kolom = 'pembacaan'): array
    {
        $hasil = [];

        foreach ($baris->sortBy('pembacaan_ke') as $b) {
            $hasil[(int) $b->pembacaan_ke - 1] = self::angka($b->{$kolom});
        }

        ksort($hasil);

        return array_values($hasil);
    }

    private static function angka(mixed $nilai): mixed
    {
        return is_numeric($nilai) ? (float) $nilai : $nilai;
    }

    /**
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @param  Collection<int, RawMeasurement>  $sebelum
     * @return list<array<string, mixed>>
     */
    private static function generik(Collection $sesudah, Collection $sebelum): array
    {
        $hasil = [];
        $sebelumPerTitik = $sebelum->groupBy('titik_ke');

        foreach ($sesudah->groupBy('titik_ke') as $titikKe => $b) {
            $pertama = $b->first();
            $titik = [
                'titik_ukur' => self::angka($pertama->titik_ukur),
                ...self::standar($pertama),
                'satuan' => $pertama->satuan,
                'pembacaan' => self::deret($b),
            ];

            if ($b->contains(fn ($r) => $r->suhu !== null)) {
                $titik['suhu'] = self::deret($b, 'suhu');
            }

            if ($pertama->spindle !== null) {
                $titik['spindle'] = $pertama->spindle;
            }

            if ($pertama->rpm !== null) {
                $titik['rpm'] = self::angka($pertama->rpm);
            }

            $lama = $sebelumPerTitik->get($titikKe);

            if ($lama !== null && $lama->isNotEmpty()) {
                $titik['pembacaan_sebelum'] = self::deret($lama);

                if ($lama->contains(fn ($r) => $r->suhu !== null)) {
                    $titik['suhu_sebelum'] = self::deret($lama, 'suhu');
                }
            }

            $hasil[] = $titik;
        }

        return $hasil;
    }

    /**
     * Peran -> kunci muatan, satu deret per peran. Deret ber-ulangan bersarang
     * (Flowrate: `sensor_ke` = durasi dalam satu ulangan) dibentuk jadi larik dalam larik.
     *
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @param  array<string, string>  $peta
     * @return list<array<string, mixed>>
     */
    private static function deretBernama(Collection $sesudah, array $peta): array
    {
        $hasil = [];

        foreach ($sesudah->groupBy('titik_ke') as $b) {
            $pertama = $b->first();
            $titik = [
                'titik_ukur' => self::angka($pertama->titik_ukur),
                ...self::standar($pertama),
            ];

            if ($pertama->satuan === '%RH') {
                $titik['parameter'] = 'kelembaban';
            }

            foreach ($peta as $peran => $kunci) {
                $r = $b->where('peran_sensor', $peran)->values();

                if ($r->isEmpty()) {
                    continue;
                }

                $bersarang = $r->groupBy('pembacaan_ke')->contains(fn ($g) => $g->count() > 1);

                $titik[$kunci] = $bersarang
                    ? $r->groupBy('pembacaan_ke')->sortKeys()
                        ->map(fn ($g) => $g->sortBy('sensor_ke')->map(fn ($x) => self::angka($x->pembacaan))->values()->all())
                        ->values()->all()
                    : self::deret($r);

                if ($peran === 'standar' && $r->first()->sensor_ke !== null) {
                    $titik['no_probe'] = (int) $r->first()->sensor_ke;
                }
            }

            $hasil[] = $titik;
        }

        return $hasil;
    }

    /**
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @return list<array<string, mixed>>
     */
    private static function deretTunggal(Collection $sesudah, string $peran): array
    {
        $hasil = [];

        foreach ($sesudah->groupBy('titik_ke') as $b) {
            $hasil[] = [
                'titik_ukur' => self::angka($b->first()->titik_ukur),
                ...self::standar($b->first()),
                'pembacaan' => self::deret($b->where('peran_sensor', $peran)->values()),
            ];
        }

        return $hasil;
    }

    /**
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @return list<array<string, mixed>>
     */
    private static function dial(Collection $sesudah): array
    {
        $hasil = [];

        foreach ($sesudah->groupBy('titik_ke') as $b) {
            $hasil[] = [
                'titik_ukur' => self::angka($b->first()->titik_ukur),
                ...self::standar($b->first()),
                'nominal' => self::deret($b->where('peran_sensor', 'di_balok')->values()),
                'pembacaan' => self::deret($b->where('peran_sensor', 'di_pembacaan')->values()),
            ];
        }

        return $hasil;
    }

    /**
     * Tiga tabel (Outside/Inside/Depth) digabung per urutan baris; `titik_ke`
     * tiap grup dimulai dari offsetnya (`JangkaSorongMentah::OFFSET_TITIK`).
     *
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @return list<array<string, mixed>>
     */
    private static function jangkaSorong(Collection $sesudah): array
    {
        $baris = [];

        foreach (['outside', 'inside', 'depth'] as $grup) {
            $r = $sesudah->where('peran_sensor', JangkaSorongMentah::peranPembacaan($grup));

            foreach ($r->groupBy('titik_ke') as $titikKe => $b) {
                $i = (int) $titikKe - JangkaSorongMentah::OFFSET_TITIK[$grup] - 1;
                $baris[$i]['js_'.$grup] = self::deret($b);
                $baris[$i]['titik_ukur'] ??= self::angka($b->first()->titik_ukur);
                $baris[$i] += self::standar($b->first());

                if ($grup === 'outside') {
                    $baris[$i]['titik_ukur'] = self::angka($b->first()->titik_ukur);
                }
            }
        }

        ksort($baris);

        return array_values($baris);
    }

    /**
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @return list<array<string, mixed>>
     */
    private static function timbangan(Collection $sesudah): array
    {
        $hasil = [];

        foreach ($sesudah->groupBy('titik_ke') as $b) {
            $titik = [
                'titik_ukur' => self::angka($b->first()->titik_ukur),
                ...self::standar($b->first()),
                'nominal' => self::deret($b->where('peran_sensor', 'nominal')->values()),
            ];

            foreach (['z1', 'm', 'm_aksen', 'z2'] as $peran) {
                $r = $b->firstWhere('peran_sensor', $peran);

                if ($r !== null) {
                    $titik[$peran] = self::angka($r->pembacaan);
                }
            }

            $hasil[] = $titik;
        }

        return $hasil;
    }

    /**
     * @param  Collection<int, RawMeasurement>  $sesudah
     * @return list<array<string, mixed>>
     */
    private static function grid(Collection $sesudah): array
    {
        $hasil = [];

        foreach ($sesudah->groupBy('titik_ke') as $b) {
            $grid = [];

            foreach ($b->where('peran_sensor', 'termokopel')->groupBy('sensor_ke')->sortKeys() as $no => $g) {
                $grid[] = [
                    'no' => (int) $no,
                    'channel' => $g->first()->channel,
                    'pembacaan' => self::deret($g),
                ];
            }

            $hasil[] = [
                'titik_ukur' => self::angka($b->first()->titik_ukur),
                ...self::standar($b->first()),
                'sensor_grid' => $grid,
                'indikator' => self::deret($b->where('peran_sensor', 'indikator')->values()),
                'suhu_ruang' => self::deret($b->where('peran_sensor', 'suhu_ruang')->values()),
            ];
        }

        return $hasil;
    }
}
