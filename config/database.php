<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        /*
         * Database produksi, dipakai DARI LAPTOP — bukan dari server.
         *
         * Render paket gratis tidak punya Shell, jadi perintah sekali-seumur-
         * hidup seperti `customers:impor` tidak bisa dijalankan di server.
         * Jalannya dari laptop admin, menembak database yang sama dengan yang
         * dipakai server.
         *
         * Alternatifnya — menukar `DB_*` di `.env` sebentar — pernah nyaris
         * dipakai dan ditolak: selama tertukar, SETIAP perintah artisan dari
         * laptop mengenai database asli, termasuk `migrate:fresh` yang tidak
         * sengaja, dan tidak ada yang mengingatkan kalau lupa dikembalikan.
         * Koneksi terpisah bikin mengenai produksi harus DISEBUTKAN.
         *
         * ## Kenapa tidak ada satu pun nilai bawaan di sini
         *
         * `mysql` di atas punya `env('DB_HOST', '127.0.0.1')`. Kalau pola itu
         * ditiru, `DB_PRODUKSI_HOST` yang lupa diisi berarti koneksi ini
         * diam-diam menunjuk MySQL laptop — dan impornya "berhasil", laporannya
         * hijau, tapi teknisi tidak melihat apa-apa. Itu persis kegagalan yang
         * koneksi ini ada untuk mencegahnya.
         *
         * Tanpa bawaan, `host` jadi null, dan `customers:impor` menolak jalan
         * dengan pesan yang menyebutkan kunci mana yang kosong.
         *
         * Kuncinya TIDAK ada di `render.yaml`, dan itu disengaja: server tidak
         * butuh jalur "ke produksi" dari dalam produksi.
         */
        'produksi' => [
            'driver' => 'mysql',
            'url' => env('DB_PRODUKSI_URL'),
            'host' => env('DB_PRODUKSI_HOST'),
            'port' => env('DB_PRODUKSI_PORT'),
            'database' => env('DB_PRODUKSI_DATABASE'),
            'username' => env('DB_PRODUKSI_USERNAME'),
            'password' => env('DB_PRODUKSI_PASSWORD', ''),
            'unix_socket' => '',
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                // Aiven menolak sambungan tanpa TLS. Di server, `entrypoint.sh`
                // membongkar `DB_SSL_CA_B64` jadi berkas lalu mengekspor
                // `MYSQL_ATTR_SSL_CA`; di laptop lebih sederhana menunjuk
                // berkas .pem-nya langsung.
                Mysql::ATTR_SSL_CA => env('DB_PRODUKSI_SSL_CA'),
            ]) : [],
        ],

        /*
         * TiDB Cloud — HANYA tujuan `db:pulihkan --koneksi=tidb` (migrasi dari
         * Aiven). Tanpa nilai bawaan, sama seperti `produksi`: variabel yang
         * lupa diisi harus gagal, bukan diam-diam menunjuk MySQL laptop.
         * TiDB Cloud mewajibkan TLS; DB_TIDB_SSL_CA menunjuk berkas CA
         * (di Linux biasanya /etc/ssl/certs/ca-certificates.crt).
         */
        'tidb' => [
            'driver' => 'mysql',
            'host' => env('DB_TIDB_HOST'),
            'port' => env('DB_TIDB_PORT', '4000'),
            'database' => env('DB_TIDB_DATABASE'),
            'username' => env('DB_TIDB_USERNAME'),
            'password' => env('DB_TIDB_PASSWORD', ''),
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('DB_TIDB_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
