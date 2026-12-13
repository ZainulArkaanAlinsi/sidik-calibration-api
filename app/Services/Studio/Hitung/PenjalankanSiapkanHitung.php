<?php

namespace App\Services\Studio\Hitung;

use App\Support\MemoriContainer;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Menjalankan SATU workbook `studio:siapkan-hitung` di proses php TERPISAH, supaya memori model/graf
 * yang besar dilepas OS tiap selesai (Render free 512 MB: OOM kill = container restart).
 *
 * `memory_limit` anak dihitung dari sisa memori container saat anak dijalankan (`MemoriContainer`), lewat
 * `--batas-memori`; batas tetap 84M membuat ke-62 workbook bersandi gagal di produksi (13 Des 2026).
 *
 * Sandi master TIDAK lewat argumen CLI: proses anak mewarisi env `SIDIK_MASTER_SANDI` sendiri.
 * Dipisah jadi kelas supaya test bisa menggantinya (container binding).
 */
class PenjalankanSiapkanHitung
{
    /** Diisi induk sesudah ada anak yang mati di tengah (container di-OOM-kill): semua anak kembali ke batas bawah. */
    public ?int $paksaBatasMb = null;

    /** `memory_limit` (MB) anak terakhir yang dijalankan; dilaporkan di `/api/health` untuk memeriksa pembacaan cgroup. */
    public ?int $batasTerakhirMb = null;

    /** @param  callable(string): void|null  $keLog  menerima baris keluaran anak (tanpa rahasia) */
    public function jalankan(int $workbookId, ?callable $keLog = null): int
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $mb = $this->batasTerakhirMb = $this->paksaBatasMb ?? app(MemoriContainer::class)->batasAnakMb();

        if ($keLog !== null) {
            $keLog("batas memori anak: {$mb}M");
        }

        $proses = new Process([$php, 'artisan', 'studio:siapkan-hitung', (string) $workbookId, '--proses-satu', '--batas-memori='.$mb, '--no-interaction'], base_path());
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
