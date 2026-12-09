<?php

namespace App\Console\Commands;

use App\Models\Standard;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\StandarProfilTertaut;
use Illuminate\Console\Command;

/**
 * Isi `standar_profil` dari lembar bawaan tiap profil (konstanta
 * `STANDARD_TERCETAK` + pencocokan nama-dulu-serial-belakangan), supaya
 * tautan standar ↔ alat jadi DATA yang bisa disunting di Studio tanpa
 * mengubah apa pun yang dilihat teknisi hari ini (keputusan pemilik 9 Des 2026).
 *
 * Default DRY-RUN; menulis hanya dengan `--jalankan` (docs/aturan-akses-database.md
 * butir 4). Idempoten: kode profil yang sudah punya baris dilewati.
 */
class SemaiStandarProfil extends Command
{
    protected $signature = 'standar-profil:semai
        {--jalankan : Tulis ke tabel. Tanpa flag ini hanya dry-run}
        {--org= : Batasi ke satu organization_id}
        {--kode= : Batasi ke satu kode profil}';

    protected $description = 'Semai tabel standar_profil dari lembar bawaan tiap profil alat';

    public function handle(CalibrationProfileRegistry $registry, StandarProfilTertaut $tertaut): int
    {
        $tulis = (bool) $this->option('jalankan');
        $orgs = Standard::query()
            ->when($this->option('org') !== null, fn ($q) => $q->where('organization_id', (int) $this->option('org')))
            ->distinct()->orderBy('organization_id')->pluck('organization_id');

        $baris = [];
        $total = 0;

        foreach ($orgs as $org) {
            foreach ($registry->semua() as $profil) {
                if ($this->option('kode') !== null && $profil->kode() !== $this->option('kode')) {
                    continue;
                }

                $n = $tertaut->semai($profil, (int) $org, $tulis);
                $baris[] = [$org, $profil->kode(), $n === null ? 'lembar tidak tersusun' : ($n === 0 ? 'lewati (kosong/sudah ada)' : $n)];
                $total += (int) $n;
            }
        }

        $this->table(['organization_id', 'kode profil', 'baris'], $baris);
        $tulis
            ? $this->info("Ditulis: {$total} baris.")
            : $this->warn("DRY-RUN: {$total} baris akan ditulis. Jalankan ulang dengan --jalankan.");

        return self::SUCCESS;
    }
}
