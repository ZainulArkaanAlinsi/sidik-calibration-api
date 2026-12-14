<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Penanda "tugas sekali-jalan boot sudah selesai untuk versi deploy ini".
 *
 *   php artisan boot:penanda cek   --kunci=<sha|saklar>   (0 = sudah, lewati; 1 = belum, jalankan)
 *   php artisan boot:penanda tandai --kunci=<sha|saklar>
 *
 * Disimpan di cache store default (`database` di produksi) — disk container Render free
 * sementara, jadi berkas penanda tidak akan bertahan melewati tidur/bangun. Kalau cache
 * terhapus atau database direset, penanda ikut hilang dan tugasnya jalan lagi (aman: idempoten).
 * Kunci kosong tidak pernah dianggap sudah dikerjakan.
 */
class PenandaTugasBoot extends Command
{
    public const CACHE_KEY = 'boot.tugas_sekali.kunci';

    protected $signature = 'boot:penanda {aksi : cek|tandai} {--kunci= : versi deploy + saklar boot}';

    protected $description = 'Cek/tandai tugas sekali-jalan boot per versi deploy (docker/entrypoint.sh)';

    public function handle(): int
    {
        $kunci = trim((string) $this->option('kunci'));
        $aksi = (string) $this->argument('aksi');

        if ($aksi === 'cek') {
            return $kunci !== '' && Cache::get(self::CACHE_KEY) === $kunci ? self::SUCCESS : self::FAILURE;
        }

        if ($aksi === 'tandai') {
            if ($kunci === '') {
                return self::FAILURE;
            }
            Cache::forever(self::CACHE_KEY, $kunci);

            return self::SUCCESS;
        }

        $this->error('Aksi harus cek atau tandai.');

        return self::INVALID;
    }
}
