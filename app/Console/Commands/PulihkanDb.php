<?php

namespace App\Console\Commands;

use App\Services\Cadangan\KriptoCadangan;
use App\Services\Cadangan\PemulihSql;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Pdo\Mysql;
use Throwable;

/**
 * Pulihkan dump `db:cadangkan` ke koneksi TUJUAN (mis. TiDB).
 *
 *   php artisan db:pulihkan sidik.sql.gz.enc --koneksi=tidb
 *   php artisan db:pulihkan cadangan/db/2026/12/sidik-....sql.gz.enc --dari-arsip --koneksi=tidb
 *
 * Menolak koneksi default (produksi) tanpa --paksa, dan menolak target yang
 * sudah berisi tabel tanpa --timpa (dump memuat DROP TABLE).
 */
class PulihkanDb extends Command
{
    protected $signature = 'db:pulihkan {berkas : Jalur berkas .sql.gz[.enc] (atau kunci di disk arsip bila --dari-arsip)}
        {--koneksi= : Nama koneksi tujuan di config/database.php}
        {--host= : Tujuan ad hoc (MySQL): host}
        {--port=3306 : Tujuan ad hoc: port}
        {--basis-data= : Tujuan ad hoc: nama database}
        {--pengguna= : Tujuan ad hoc: pengguna}
        {--sandi-env= : Tujuan ad hoc: NAMA variabel lingkungan berisi sandi}
        {--ssl-ca= : Tujuan ad hoc: jalur CA TLS}
        {--dari-arsip : Ambil berkas dari disk arsip (R2)}
        {--timpa : Izinkan menimpa tabel yang sudah ada di tujuan}
        {--paksa : Izinkan koneksi default/produksi sebagai tujuan}';

    protected $description = 'Pulihkan cadangan database ke koneksi tujuan eksplisit, lalu bandingkan jumlah baris per tabel';

    public function handle(PemulihSql $pemulih): int
    {
        $tmp = [];
        try {
            $nama = $this->tentukanTujuan();
            if ($nama === null) {
                return self::FAILURE;
            }

            $default = (string) config('database.default');
            if ($this->samaDenganDefault($nama, $default) && ! $this->option('paksa')) {
                $this->error("Ditolak: '{$nama}' adalah database default/produksi. Pakai --paksa bila memang itu maksudnya.");

                return self::FAILURE;
            }

            $adaTabel = Schema::connection($nama)->getTables() !== [];
            if ($adaTabel && ! $this->option('timpa')) {
                $this->error('Ditolak: tujuan sudah berisi tabel. Dump memuat DROP TABLE; ulangi dengan --timpa bila disengaja.');

                return self::FAILURE;
            }

            $lokal = $this->siapkanBerkas((string) $this->argument('berkas'), $tmp);
            $gz = $lokal;
            if ($this->apakahTerenkripsi($lokal)) {
                $gz = $this->tmp($tmp);
                KriptoCadangan::dekripsi($lokal, $gz, KriptoCadangan::enkripsier(config('cadangan.kunci')));
            }

            $this->info("Memulihkan ke koneksi '{$nama}'...");
            $r = $pemulih->pulihkan($gz, $nama);
            $this->info("{$r['pernyataan']} pernyataan dijalankan.");

            $banding = $pemulih->bandingkan($nama, $r['diharapkan']);
            $rows = [];
            $beda = 0;
            foreach ($banding as $t => $b) {
                $rows[] = [$t, $b['diharapkan'], $b['hasil'], $b['sama'] ? 'ya' : 'BEDA'];
                $beda += $b['sama'] ? 0 : 1;
            }
            $this->table(['tabel', 'di dump', 'di tujuan', 'sama'], $rows);

            if ($beda > 0) {
                $this->error("{$beda} tabel jumlah barisnya berbeda.");

                return self::FAILURE;
            }
            $this->info(count($rows).' tabel, semua jumlah baris sama.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Pemulihan gagal: '.$e::class.' - '.mb_substr($e->getMessage(), 0, 200));

            return self::FAILURE;
        } finally {
            foreach ($tmp as $p) {
                @unlink($p);
            }
        }
    }

    private function tentukanTujuan(): ?string
    {
        if ($this->option('koneksi')) {
            $n = (string) $this->option('koneksi');
            if (config("database.connections.{$n}") === null) {
                $this->error("Koneksi '{$n}' tidak ada di config/database.php.");

                return null;
            }

            return $n;
        }

        if ($this->option('host')) {
            $sandiEnv = (string) $this->option('sandi-env');
            $sandi = $sandiEnv !== '' ? (string) getenv($sandiEnv) : '';
            config(['database.connections.pulih_adhoc' => [
                'driver' => 'mysql',
                'host' => $this->option('host'),
                'port' => $this->option('port'),
                'database' => $this->option('basis-data'),
                'username' => $this->option('pengguna'),
                'password' => $sandi,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'options' => $this->option('ssl-ca') ? [Mysql::ATTR_SSL_CA => $this->option('ssl-ca')] : [],
            ]]);

            return 'pulih_adhoc';
        }

        $this->error('Sebutkan tujuan: --koneksi=NAMA atau --host/--basis-data/--pengguna/--sandi-env.');

        return null;
    }

    /** Sama nama, atau menunjuk host+port+database yang sama dengan koneksi default. */
    private function samaDenganDefault(string $nama, string $default): bool
    {
        if ($nama === $default) {
            return true;
        }
        $a = (array) config("database.connections.{$nama}");
        $b = (array) config("database.connections.{$default}");
        if (($a['driver'] ?? null) === 'sqlite' || ($b['driver'] ?? null) === 'sqlite') {
            return ($a['driver'] ?? null) === ($b['driver'] ?? null)
                && (string) ($a['database'] ?? '') !== ':memory:'
                && (string) ($a['database'] ?? '') === (string) ($b['database'] ?? '');
        }

        return ($a['host'] ?? null) !== null
            && ($a['host'] ?? null) === ($b['host'] ?? null)
            && (string) ($a['port'] ?? '') === (string) ($b['port'] ?? '')
            && ($a['database'] ?? null) === ($b['database'] ?? null);
    }

    /** @param list<string> $tmp */
    private function siapkanBerkas(string $berkas, array &$tmp): string
    {
        if ($this->option('dari-arsip')) {
            $disk = Storage::disk((string) config('cadangan.disk'));
            $awalan = trim((string) config('cadangan.awalan'), '/').'/';
            if (! str_starts_with($berkas, $awalan) || ! $disk->exists($berkas)) {
                throw new \RuntimeException('Kunci tidak ada di bawah '.$awalan.' pada disk arsip.');
            }
            $lokal = $this->tmp($tmp);
            $in = $disk->readStream($berkas);
            $out = fopen($lokal, 'wb');
            stream_copy_to_stream($in, $out);
            fclose($out);
            fclose($in);
            $sha = $disk->exists($berkas.'.sha256') ? strtok((string) $disk->get($berkas.'.sha256'), ' ') : null;
        } else {
            if (! is_file($berkas)) {
                throw new \RuntimeException('Berkas tidak ditemukan.');
            }
            $lokal = $berkas;
            $sha = is_file($berkas.'.sha256') ? strtok((string) file_get_contents($berkas.'.sha256'), ' ') : null;
        }

        if ($sha !== null && $sha !== false) {
            if (! hash_equals(strtolower($sha), hash_file('sha256', $lokal))) {
                throw new \RuntimeException('sha256 berkas tidak cocok dengan sidecar; berkas rusak atau diubah.');
            }
            $this->info('sha256 cocok dengan sidecar.');
        }

        return $lokal;
    }

    private function apakahTerenkripsi(string $path): bool
    {
        $h = fopen($path, 'rb');
        $kepala = fread($h, strlen(KriptoCadangan::KEPALA));
        fclose($h);

        return $kepala === KriptoCadangan::KEPALA;
    }

    /** @param list<string> $tmp */
    private function tmp(array &$tmp): string
    {
        $p = tempnam(sys_get_temp_dir(), 'sidikpl');
        $tmp[] = $p;

        return $p;
    }
}
