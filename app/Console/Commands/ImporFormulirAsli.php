<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Ocr\Formulir\AlurVersiFormulir;
use App\Services\Ocr\Formulir\SumberFormulir;
use App\Support\Simulasi;
use Illuminate\Console\Command;
use Throwable;

/**
 * Semai formulir asli (peta + draf di `database/ocr-templates/asli/`) ke paket versi Studio Formulir
 * — idempoten, tidak pernah menimpa. Berkas repo tetap cadangan.
 *
 *  - Paket belum ada → dibuat dengan versi 1 AKTIF (isi = berkas hari ini).
 *  - Paket ada dan masih PERSIS v1 semai yang tak pernah disentuh, sementara berkas berubah → versi baru
 *    aktif (v1 pensiun, tidak dihapus).
 *  - Paket yang pernah disentuh Studio (versi lain/suntingan) → dilewati.
 */
class ImporFormulirAsli extends Command
{
    protected $signature = 'formulir:impor-awal
        {--organisasi= : Batasi ke satu organization_id; kosong = semua organisasi}
        {--dry-run : Hanya baca — laporkan yang AKAN dibuat}';

    protected $description = 'Semai paket formulir asli dari berkas repo ke DB (Studio Formulir) — idempoten, tidak menimpa suntingan Studio';

    public function handle(AlurVersiFormulir $alur, SumberFormulir $sumber): int
    {
        $kering = (bool) $this->option('dry-run');
        $hitung = ['dibuat' => 0, 'sinkron' => 0, 'sama' => 0, 'galat' => 0];
        $organisasi = Simulasi::kecualikan(Organization::query(), 'organizations.id')
            ->when($this->option('organisasi'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')->get();

        foreach ($organisasi as $org) {
            foreach ($sumber->dasarBerkas() as $dasar) {
                try {
                    $ada = SumberFormulir::paket((int) $org->id, $dasar);

                    if ($kering) {
                        $ada === null ? $hitung['dibuat']++ : $hitung['sama']++;

                        continue;
                    }

                    if ($ada === null) {
                        [$paket, $baru] = $alur->pastikanPaket((int) $org->id, $dasar);

                        if ($paket === null) {
                            $this->error("[{$dasar}] organisasi #{$org->id}: berkas peta/draf tidak terbaca — dilewati.");
                            $hitung['galat']++;
                        } else {
                            $baru ? $hitung['dibuat']++ : $hitung['sama']++;
                        }

                        continue;
                    }

                    $alur->sinkronkanBerkas($ada) ? $hitung['sinkron']++ : $hitung['sama']++;
                } catch (Throwable $e) {
                    $this->error("[{$dasar}] organisasi #{$org->id}: GALAT ".$e::class.': '.$e->getMessage());
                    $hitung['galat']++;
                }
            }
        }

        $this->line('RINGKASAN'.($kering ? ' (DRY-RUN)' : '').": dibuat {$hitung['dibuat']}, disinkronkan {$hitung['sinkron']}, tetap {$hitung['sama']}, galat {$hitung['galat']}");

        return $hitung['galat'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
