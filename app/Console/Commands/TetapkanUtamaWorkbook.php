<?php

namespace App\Console\Commands;

use App\Services\Studio\Workbook\UtamaWorkbook;
use Illuminate\Console\Command;

/**
 * Menata ulang workbook UTAMA per jenis alat (11 Des 2026) — pintu yang sama
 * dengan isi awal migrasi (`UtamaWorkbook::tataAwal`), idempoten: jenis yang
 * sudah punya tepat satu utama tidak diubah kecuali `--pilih` menunjuk lain.
 * Tidak menghapus apa pun; ini penataan data, tanpa baris audit per workbook
 * (pilihan satuan sesudah rilis lewat `POST /api/studio/workbook/{id}/utama`,
 * yang beralasan dan tercatat).
 *
 *   php artisan studio:tetapkan-utama --kering
 *   php artisan studio:tetapkan-utama --pilih=volumetric="PV 3" --pilih=micrometer="0-25"
 *
 * `--pilih=<jenis>=<potongan nama>`: workbook aktif jenis itu yang namanya memuat potongan.
 */
class TetapkanUtamaWorkbook extends Command
{
    protected $signature = 'studio:tetapkan-utama
        {--pilih=* : jenis=potongan-nama, menimpa pilihan otomatis}
        {--kering : Tampilkan pilihan tanpa menyimpan}';

    protected $description = 'Tetapkan workbook utama per jenis alat (yang terbaru; bisa ditimpa --pilih)';

    public function handle(): int
    {
        $pilihan = [];

        foreach ((array) $this->option('pilih') as $p) {
            $bagian = explode('=', (string) $p, 2);

            if (count($bagian) !== 2 || trim($bagian[0]) === '' || trim($bagian[1]) === '') {
                $this->error("--pilih '{$p}' tidak sah; bentuknya jenis=potongan-nama.");

                return self::FAILURE;
            }

            $pilihan[trim($bagian[0])] = trim($bagian[1]);
        }

        $kering = (bool) $this->option('kering');
        $laporan = UtamaWorkbook::tataAwal($pilihan, $kering);

        $this->table(
            ['lab', 'jenis alat', 'jumlah', 'utama (id)', 'nama', 'berubah'],
            array_map(static fn (array $r): array => [$r['organisasi'], $r['grup'], $r['jumlah'], $r['id'], $r['nama'], $r['diubah'] ? 'ya' : '-'], $laporan),
        );
        $this->info($kering ? 'KERING: tidak ada yang disimpan.' : 'Tersimpan.');

        return self::SUCCESS;
    }
}
