<?php

namespace App\Services\Studio\Hitung;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Menjalankan SATU workbook `studio:siapkan-hitung` di proses php TERPISAH, supaya memori model/graf
 * yang besar dilepas OS tiap selesai (Render free 512 MB: OOM kill = container restart).
 *
 * Sandi master TIDAK lewat argumen CLI: proses anak mewarisi env `SIDIK_MASTER_SANDI` sendiri.
 * Dipisah jadi kelas supaya test bisa menggantinya (container binding).
 */
class PenjalankanSiapkanHitung
{
    /** @param  callable(string): void|null  $keLog  menerima baris keluaran anak (tanpa rahasia) */
    public function jalankan(int $workbookId, ?callable $keLog = null): int
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $proses = new Process([$php, 'artisan', 'studio:siapkan-hitung', (string) $workbookId, '--proses-satu', '--no-interaction'], base_path());
        $proses->setTimeout(1200);

        return $proses->run(static function (string $jenis, string $isi) use ($keLog): void {
            if ($keLog !== null) {
                foreach (preg_split('/\R/', trim($isi)) ?: [] as $baris) {
                    if ($baris !== '') {
                        $keLog($baris);
                    }
                }
            }
        });
    }
}
