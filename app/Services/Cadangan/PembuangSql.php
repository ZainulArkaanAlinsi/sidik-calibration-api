<?php

namespace App\Services\Cadangan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use RuntimeException;

/**
 * Dump logis seluruh database ke berkas .sql.gz, murni PHP (image produksi
 * tidak punya mysqldump).
 *
 * Memori tetap rendah: baris dibaca per potongan (kunci-urut pada PK tunggal,
 * OFFSET selain itu) dan langsung ditulis ke aliran gzip. Tidak ada yang
 * dikumpulkan di memori. Nilai biner/tidak-UTF-8 ditulis sebagai literal heks.
 *
 * Satu transaksi membungkus pembacaan supaya MySQL (REPEATABLE READ) memberi
 * gambar konsisten lintas tabel.
 *
 * Tidak dibawa: trigger dan view (trigger append-only dipasang ulang oleh
 * `acuan:pasang-trigger`; TiDB tidak mendukung trigger).
 */
final class PembuangSql
{
    public const VERSI = 1;

    private const BARIS_AWAL = 500;

    private const BYTE_INSERT_MAKS = 1_000_000;

    private const BYTE_POTONGAN_MAKS = 4_000_000;

    public function __construct(private readonly ?string $koneksi = null) {}

    /**
     * @param  list<string>  $tanpaData  tabel yang hanya dibawa strukturnya
     * @param  list<string>|null  $hanya  batasi ke tabel ini (uji); null = semua
     * @return array{tabel: int, baris: int, per_tabel: array<string,int>}
     */
    public function buang(string $tujuanGz, array $tanpaData = [], ?array $hanya = null): array
    {
        $db = DB::connection($this->koneksi);
        $dialek = $this->dialek($db->getDriverName());
        $pdo = $db->getPdo();
        $skema = Schema::connection($this->koneksi);

        $gz = gzopen($tujuanGz, 'wb6');
        if ($gz === false) {
            throw new RuntimeException('Tidak bisa membuat berkas dump sementara.');
        }

        $tulis = static function (string $s) use ($gz): void {
            if (gzwrite($gz, $s) === false) {
                throw new RuntimeException('Gagal menulis berkas dump (disk penuh?).');
            }
        };

        try {
            $nama = array_map(fn ($t) => $t['name'], $skema->getTables());
            sort($nama);
            if ($hanya !== null) {
                $nama = array_values(array_intersect($nama, $hanya));
            }

            if ($dialek === 'mysql') {
                $db->statement("SET time_zone='+00:00'");
            }

            $tulis('-- sidik db:cadangkan v'.self::VERSI."\n");
            $tulis("-- dialek: {$dialek}\n");
            $tulis('-- dibuat: '.gmdate('c')."\n");
            $tulis('-- tabel: '.count($nama)."\n");
            foreach ($this->kepala($dialek) as $s) {
                $tulis($s.";\n");
            }

            $db->beginTransaction();

            $perTabel = [];
            $total = 0;
            foreach ($nama as $tabel) {
                $this->tulisStruktur($db, $dialek, $tabel, $tulis);
                $n = in_array($tabel, $tanpaData, true)
                    ? 0
                    : $this->tulisData($db, $pdo, $skema, $tabel, $tulis);
                $perTabel[$tabel] = $n;
                $total += $n;
                $tulis("-- baris: {$tabel}={$n}\n");
                if ($dialek === 'sqlite') {
                    $this->tulisIndeksSqlite($pdo, $tabel, $tulis);
                }
            }

            $db->rollBack();

            foreach ($this->ekor($dialek) as $s) {
                $tulis($s.";\n");
            }
            $tulis('-- akhir: tabel='.count($nama)." baris={$total}\n");
        } finally {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
            gzclose($gz);
        }

        return ['tabel' => count($nama), 'baris' => $total, 'per_tabel' => $perTabel];
    }

    public static function dialek(string $driver): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => 'mysql',
            'sqlite' => 'sqlite',
            default => throw new RuntimeException("Driver database '{$driver}' belum didukung pencadangan."),
        };
    }

    /** @return list<string> */
    private function kepala(string $dialek): array
    {
        return $dialek === 'mysql'
            ? ['SET NAMES utf8mb4', 'SET FOREIGN_KEY_CHECKS=0', 'SET UNIQUE_CHECKS=0',
                "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'", "SET TIME_ZONE='+00:00'"]
            : ['PRAGMA foreign_keys=OFF'];
    }

    /** @return list<string> */
    private function ekor(string $dialek): array
    {
        return $dialek === 'mysql'
            ? ['SET FOREIGN_KEY_CHECKS=1', 'SET UNIQUE_CHECKS=1']
            : ['PRAGMA foreign_keys=ON'];
    }

    private function tulisStruktur($db, string $dialek, string $tabel, \Closure $tulis): void
    {
        $g = $db->getQueryGrammar();

        if ($dialek === 'mysql') {
            $baris = $db->selectOne('SHOW CREATE TABLE '.$g->wrap($tabel));
            $sql = ((array) $baris)['Create Table'] ?? null;
        } else {
            $sql = $db->selectOne("SELECT sql FROM sqlite_master WHERE type='table' AND name=?", [$tabel])?->sql;
        }

        if (! is_string($sql) || $sql === '') {
            throw new RuntimeException("Struktur tabel '{$tabel}' tidak terbaca.");
        }

        $tulis('DROP TABLE IF EXISTS '.$g->wrap($tabel).";\n");
        $tulis($sql.";\n");
    }

    private function tulisIndeksSqlite(PDO $pdo, string $tabel, \Closure $tulis): void
    {
        $st = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name=? AND sql IS NOT NULL ORDER BY name");
        $st->execute([$tabel]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sql) {
            $tulis($sql.";\n");
        }
    }

    private function tulisData($db, PDO $pdo, $skema, string $tabel, \Closure $tulis): int
    {
        $g = $db->getQueryGrammar();

        // Kolom generated tidak boleh ikut INSERT.
        $kolom = [];
        foreach ($skema->getColumns($tabel) as $k) {
            if (empty($k['generation'])) {
                $kolom[] = $k['name'];
            }
        }
        if ($kolom === []) {
            return 0;
        }

        $pk = [];
        foreach ($skema->getIndexes($tabel) as $idx) {
            if (! empty($idx['primary'])) {
                $pk = $idx['columns'];
            }
        }
        $kunciTunggal = count($pk) === 1 && in_array($pk[0], $kolom, true) ? $pk[0] : null;

        $daftar = implode(',', array_map(fn ($c) => $g->wrap($c), $kolom));
        $awalInsert = 'INSERT INTO '.$g->wrap($tabel)." ({$daftar}) VALUES\n";
        $urut = $pk !== [] ? ' ORDER BY '.implode(',', array_map(fn ($c) => $g->wrap($c), $pk)) : '';

        // Tanpa PK: OFFSET tanpa urutan stabil bisa menggandakan/menghilangkan
        // baris, jadi satu query tanpa penomoran halaman, dibaca baris per baris
        // (MySQL: tanpa buffer, supaya hasilnya tidak masuk memori).
        if ($pk === []) {
            $mysql = $db->getDriverName() !== 'sqlite';
            if ($mysql) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }
            $jumlah = 0;
            $buf = [];
            $bufByte = 0;
            try {
                $st = $pdo->prepare("SELECT {$daftar} FROM ".$g->wrap($tabel));
                $st->execute();
                while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
                    $tuple = '('.implode(',', array_map(fn ($v) => $this->nilai($pdo, $v), $row)).')';
                    $buf[] = $tuple;
                    $bufByte += strlen($tuple);
                    $jumlah++;
                    if ($bufByte >= self::BYTE_INSERT_MAKS) {
                        $tulis($awalInsert.implode(",\n", $buf).";\n");
                        $buf = [];
                        $bufByte = 0;
                    }
                }
                $st->closeCursor();
                if ($buf !== []) {
                    $tulis($awalInsert.implode(",\n", $buf).";\n");
                }
            } finally {
                if ($mysql) {
                    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                }
            }

            return $jumlah;
        }

        $batas = self::BARIS_AWAL;
        $terakhir = null;
        $offset = 0;
        $jumlah = 0;
        $idxPk = $kunciTunggal !== null ? array_search($kunciTunggal, $kolom, true) : false;
        $mysql = $db->getDriverName() !== 'sqlite';

        while (true) {
            $batasPakai = $batas;
            $n = 0;
            $byte = 0;
            $buf = [];
            $bufByte = 0;

            // Baris dibaca satu per satu TANPA buffer (MySQL). Dengan buffer, mysqlnd memuat
            // seluruh potongan ke memori PHP saat execute(); 500 baris JSON besar pernah
            // menghabiskan memory_limit 128M dan cadangan gagal tiap jalan (13 Des 2026).
            if ($mysql) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }
            try {
                if ($kunciTunggal !== null) {
                    $sql = "SELECT {$daftar} FROM ".$g->wrap($tabel)
                        .($terakhir !== null ? ' WHERE '.$g->wrap($kunciTunggal).' > ?' : '')
                        .$urut." LIMIT {$batas}";
                    $st = $pdo->prepare($sql);
                    $st->execute($terakhir !== null ? [$terakhir] : []);
                } else {
                    $st = $pdo->prepare("SELECT {$daftar} FROM ".$g->wrap($tabel).$urut." LIMIT {$batas} OFFSET {$offset}");
                    $st->execute();
                }

                while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
                    $n++;
                    if ($idxPk !== false) {
                        $terakhir = $row[$idxPk];
                    }
                    $tuple = '('.implode(',', array_map(fn ($v) => $this->nilai($pdo, $v), $row)).')';
                    $buf[] = $tuple;
                    $bufByte += strlen($tuple);
                    $byte += strlen($tuple);
                    if ($bufByte >= self::BYTE_INSERT_MAKS) {
                        $tulis($awalInsert.implode(",\n", $buf).";\n");
                        $buf = [];
                        $bufByte = 0;
                    }
                }
                $st->closeCursor();
                if ($buf !== []) {
                    $tulis($awalInsert.implode(",\n", $buf).";\n");
                }
            } finally {
                if ($mysql) {
                    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                }
            }

            if ($n === 0) {
                break;
            }

            $jumlah += $n;
            $offset += $n;
            $buf = null;

            // Baris besar (BLOB/JSON) → potongan berikutnya diperkecil.
            if ($byte > self::BYTE_POTONGAN_MAKS && $batas > 10) {
                $batas = max(10, intdiv($batas, 2));
            }
            if ($n < $batasPakai) {
                break;
            }
        }

        return $jumlah;
    }

    private function nilai(PDO $pdo, mixed $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return is_finite($v) ? var_export($v, true) : 'NULL';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_resource($v)) {
            $v = stream_get_contents($v);
        }

        $v = (string) $v;
        if ($v === '') {
            return "''";
        }
        if (str_contains($v, "\0") || ! mb_check_encoding($v, 'UTF-8')) {
            return "X'".strtoupper(bin2hex($v))."'";
        }

        return $pdo->quote($v);
    }
}
