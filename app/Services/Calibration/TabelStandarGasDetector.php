<?php

namespace App\Services\Calibration;

use App\Services\Acuan\SumberAcuan;
use RuntimeException;

/**
 * Empat gas uji Gas Detector (nilai botol, resolusi, desimal cetak, rentang, nama standar) — lapis 1, dibaca lewat
 * [SumberAcuan] dari `database/data/tabel-standar-gas-detector.json`. Dulu konstanta `GasDetectorProfile::GAS`
 * (konstanta itu tetap sebagai pembanding paritas `AcuanGasDetectorTest` dan dibaca `GasDetectorSeeder`).
 */
class TabelStandarGasDetector
{
    public const PAKET = 'gas_detector';

    private const BERKAS = 'tabel-standar-gas-detector.json';

    /**
     * @return list<array{kode: string, nilai: float, label: string, satuan: string, resolusi: float, desimal: int, desimal_sertifikat: int, desimal_u95: int, rentang: float, remark: string, standar: list<string>}>
     */
    public static function gas(): array
    {
        $baris = self::isi()['gas'] ?? null;

        if (! is_array($baris) || $baris === [] || ! array_is_list($baris)) {
            throw new RuntimeException('Tabel gas detector tanpa gas.');
        }

        return array_map(static function (mixed $b): array {
            foreach (['nilai', 'resolusi', 'desimal', 'desimal_sertifikat', 'desimal_u95', 'rentang'] as $k) {
                if (! is_array($b) || ! is_numeric($b[$k] ?? null)) {
                    throw new RuntimeException("Tabel gas detector: baris gas rusak ({$k}).");
                }
            }

            foreach (['kode', 'label', 'satuan', 'remark'] as $k) {
                if (! is_string($b[$k] ?? null)) {
                    throw new RuntimeException("Tabel gas detector: baris gas rusak ({$k}).");
                }
            }

            return [
                'kode' => $b['kode'],
                'nilai' => (float) $b['nilai'],
                'label' => $b['label'],
                'satuan' => $b['satuan'],
                'resolusi' => (float) $b['resolusi'],
                'desimal' => (int) $b['desimal'],
                'desimal_sertifikat' => (int) $b['desimal_sertifikat'],
                'desimal_u95' => (int) $b['desimal_u95'],
                'rentang' => (float) $b['rentang'],
                'remark' => $b['remark'],
                'standar' => array_values(array_map('strval', (array) ($b['standar'] ?? []))),
            ];
        }, $baris);
    }

    /** @return array<string, mixed> */
    private static function isi(): array
    {
        $berkas = database_path('data/'.self::BERKAS);

        if (! is_file($berkas)) {
            throw new RuntimeException("Tabel gas detector nggak ketemu: {$berkas}");
        }

        return app(SumberAcuan::class)->isi(self::PAKET, $berkas);
    }

    /**
     * Skema Studio Data Acuan paket `gas_detector`: satu lembar daftar, baris dikenali dari kode gas, jumlah baris
     * tetap (lembar kerja menyediakan satu blok per gas).
     *
     * @return array{skema_versi: int, sumber_json: string, lembar: list<array<string, mixed>>}
     */
    public static function skemaAcuan(): array
    {
        $kolom = static fn (string $kode, string $label, string $tipe, ?string $satuan = null): array => [
            'kode' => $kode, 'label' => $label, 'tipe' => $tipe, 'satuan' => $satuan, 'asal' => null, 'perlu_konfirmasi' => false,
        ];

        return [
            'skema_versi' => 1,
            'sumber_json' => self::BERKAS,
            'lembar' => [[
                'kode' => 'gas', 'label' => 'Gas uji',
                'jalur' => 'gas', 'jenis' => 'daftar', 'kunci' => 'kode',
                'kolom' => [
                    $kolom('kode', 'Kode gas', 'teks'),
                    $kolom('nilai', 'Nilai botol', 'desimal'),
                    $kolom('label', 'Label', 'teks'),
                    $kolom('satuan', 'Satuan', 'teks'),
                    $kolom('resolusi', 'Resolusi', 'desimal'),
                    $kolom('desimal', 'Desimal lembar', 'bulat'),
                    $kolom('desimal_sertifikat', 'Desimal sertifikat', 'bulat'),
                    $kolom('desimal_u95', 'Desimal U95', 'bulat'),
                    $kolom('rentang', 'Rentang ukur', 'desimal'),
                    $kolom('remark', 'Remark sertifikat', 'teks'),
                    $kolom('standar', 'Nama standar', 'daftar_teks'),
                ],
                'boleh_tambah_baris' => false,
            ]],
        ];
    }
}
