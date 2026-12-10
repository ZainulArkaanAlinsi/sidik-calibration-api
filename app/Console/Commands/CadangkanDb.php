<?php

namespace App\Console\Commands;

use App\Services\Cadangan\LayananCadangan;
use App\Services\Cadangan\StatusCadangan;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cadangan logis seluruh database ke disk `arsip` (R2, privat), terenkripsi.
 *
 *   php artisan db:cadangkan                    # dump + unggah + retensi
 *   php artisan db:cadangkan --jika-basi        # hanya bila sukses terakhir > 26 jam (dipakai scheduler)
 *   php artisan db:cadangkan --koneksi=produksi --berkas=C:\tmp\sidik.sql.gz.enc   # lokal, tanpa unggah
 */
class CadangkanDb extends Command
{
    protected $signature = 'db:cadangkan
        {--jika-basi : Lewati bila cadangan sukses terakhir masih segar}
        {--koneksi= : Koneksi sumber (bawaan: koneksi default)}
        {--berkas= : Tulis ke berkas lokal ini saja (tanpa unggah, retensi, atau catatan status)}
        {--tanpa-enkripsi : Hanya bersama --berkas: gzip polos}
        {--izinkan-lokal : Izinkan unggah ke disk tidak awet (hanya uji/lokal)}';

    protected $description = 'Cadangan logis database (skema+data) ke disk arsip, terenkripsi, dengan retensi 30 harian + 12 bulanan';

    public function handle(LayananCadangan $layanan): int
    {
        $berkas = $this->option('berkas');
        $koneksi = $this->option('koneksi') ?: null;

        if ($this->option('tanpa-enkripsi') && ! $berkas) {
            $this->error('--tanpa-enkripsi hanya boleh bersama --berkas.');

            return self::FAILURE;
        }

        if ($this->option('jika-basi') && ! $berkas) {
            if (! StatusCadangan::basi()) {
                $this->info('Cadangan terakhir masih segar; dilewati.');

                return self::SUCCESS;
            }
            if (StatusCadangan::sedangJedaGagal()) {
                $this->warn('Percobaan terakhir gagal belum lama; menunggu jeda.');

                return self::SUCCESS;
            }
        }

        if ($this->option('izinkan-lokal')) {
            config(['cadangan.izinkan_lokal' => true]);
        }

        $kunci = Cache::lock('cadangan-db', 7200);
        if (! $kunci->get()) {
            $this->warn('Cadangan lain sedang berjalan; dilewati.');

            return self::SUCCESS;
        }

        try {
            if ($berkas) {
                $r = $layanan->buatKeBerkas((string) $berkas, $koneksi, ! $this->option('tanpa-enkripsi'));
                $this->info(sprintf('Tertulis ke berkas lokal: %d tabel, %d baris, %d byte, sha256 %s.', $r['tabel'], $r['baris'], $r['ukuran'], $r['sha256']));
            } else {
                $r = $layanan->buatDanUnggah($koneksi);
                StatusCadangan::catatSukses([
                    'ukuran' => $r['ukuran'], 'sha256' => $r['sha256'], 'tabel' => $r['tabel'],
                    'baris' => $r['baris'], 'terenkripsi' => $r['terenkripsi'],
                ]);
                $this->info(sprintf('Cadangan terunggah: %s (%d tabel, %d baris, %d byte, sha256 %s).', $r['kunci'], $r['tabel'], $r['baris'], $r['ukuran'], $r['sha256']));

                $ret = $layanan->terapkanRetensi();
                $this->info("Retensi: {$ret['dihapus']} berkas dihapus, {$ret['disimpan']} salinan disimpan.");
            }
            $this->line(sprintf('Memori puncak: %.1f MB.', memory_get_peak_usage(true) / 1048576));

            return self::SUCCESS;
        } catch (Throwable $e) {
            if (! $berkas) {
                StatusCadangan::catatGagal($e::class);
            }
            // Pesan QueryException memuat SQL (bisa berisi data); cukup nama kelasnya.
            $this->error('Cadangan gagal: '.$e::class.($e instanceof QueryException ? '' : ' - '.mb_substr($e->getMessage(), 0, 160)));

            return self::FAILURE;
        } finally {
            $kunci->release();
        }
    }
}
