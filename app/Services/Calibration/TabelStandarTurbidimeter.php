<?php

namespace App\Services\Calibration;

use App\Services\Acuan\SumberAcuan;
use RuntimeException;

/**
 * Tiga titik standar turbidity + resolusi per titik (lapis 1), dibaca lewat [SumberAcuan] dari
 * `database/data/tabel-standar-turbidimeter.json`. Dulu konstanta `TurbidimeterProfile::TITIK`
 * (konstanta itu tetap ada sebagai pembanding paritas `AcuanTurbidimeterTest`, bukan sumber hitung).
 */
class TabelStandarTurbidimeter
{
    public const PAKET = 'turbidimeter';

    private const BERKAS = 'tabel-standar-turbidimeter.json';

    /**
     * @return list<array{nilai: float, resolusi: float, desimal: int}>
     */
    public static function titik(): array
    {
        $baris = self::isi()['titik'] ?? null;

        if (! is_array($baris) || $baris === [] || ! array_is_list($baris)) {
            throw new RuntimeException('Tabel turbidimeter tanpa titik.');
        }

        return array_map(static function (mixed $b): array {
            if (! is_array($b) || ! is_numeric($b['nilai'] ?? null) || ! is_numeric($b['resolusi'] ?? null) || ! is_numeric($b['desimal'] ?? null)) {
                throw new RuntimeException('Tabel turbidimeter: baris titik rusak.');
            }

            return ['nilai' => (float) $b['nilai'], 'resolusi' => (float) $b['resolusi'], 'desimal' => (int) $b['desimal']];
        }, $baris);
    }

    /** @return array<string, mixed> */
    private static function isi(): array
    {
        $berkas = database_path('data/'.self::BERKAS);

        if (! is_file($berkas)) {
            throw new RuntimeException("Tabel turbidimeter nggak ketemu: {$berkas}");
        }

        return app(SumberAcuan::class)->isi(self::PAKET, $berkas);
    }

    /**
     * Skema Studio Data Acuan paket `turbidimeter`: satu lembar daftar, urutan baris = urutan titik
     * (kolom resolusi_titik_1..3 di lembar kerja mengikuti posisi), jumlah baris tidak bisa ditambah.
     *
     * @return array{skema_versi: int, sumber_json: string, lembar: list<array<string, mixed>>}
     */
    public static function skemaAcuan(): array
    {
        $kolom = static fn (string $kode, string $label, string $tipe, ?string $satuan, ?string $asal): array => [
            'kode' => $kode, 'label' => $label, 'tipe' => $tipe, 'satuan' => $satuan, 'asal' => $asal, 'perlu_konfirmasi' => false,
        ];

        return [
            'skema_versi' => 1,
            'sumber_json' => self::BERKAS,
            'lembar' => [[
                'kode' => 'titik', 'label' => 'Titik standar & resolusi',
                'jalur' => 'titik', 'jenis' => 'daftar', 'kunci' => 'nilai',
                'kolom' => [
                    $kolom('nilai', 'Nilai larutan standar', 'desimal', 'NTU', 'DATABASE!S13:S15'),
                    $kolom('resolusi', 'Resolusi', 'desimal', 'NTU', 'INPUT DATA!E17:G17'),
                    $kolom('desimal', 'Angka di belakang koma', 'bulat', null, null),
                ],
                'boleh_tambah_baris' => false,
            ]],
        ];
    }
}
