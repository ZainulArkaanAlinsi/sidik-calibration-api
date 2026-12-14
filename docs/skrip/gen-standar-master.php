<?php

use App\Models\Standard;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

/**
 * Tulis `database/data/standar-master.json` — nilai master semua standar yang ditanam seeder
 * (organisasi 1), supaya `PenyediaStandarMaster` bisa membuatkan standar yang belum ada di lab
 * walau lab itu SENDIRI organisasi master (produksi: organisasi 1 = lab pemilik; baris standar
 * seeder tidak ikut tertanam di sana, jadi "salin dari organisasi master" tidak punya sumber).
 *
 * Tidak mengetik angka: database SQLite-memori dimigrasi, di-seed dengan `DatabaseSeeder`, lalu
 * baris `standards` organisasi 1 disalin apa adanya (13 kolom isi, yang sama dengan salinan
 * antar-organisasi di `PenyediaStandarMaster`). Nama kembar: baris TERAKHIR menang, sama dengan
 * pencarian nama persis di lab.
 *
 * Tanggal `berlaku_sampai`: seeder MEMANJANGKAN tanggal sertifikat yang sudah/hampir lewat
 * (`MemanjangkanMasaBerlaku`, `now()->addYear()`) — itu tanggal demo, bukan tanggal master. Maka
 * seeding dijalankan dengan jam beku 2024-01-01 (semua sertifikat asli masih jauh di depan, jadi
 * tanggal aslinya tertahan), dan baris yang tetap kena perpanjangan (`2025-01-01`, bukan tanggal
 * master) dikosongkan + dicetak. Kosong = "lengkapi di Studio"; baris dibuat `perlu_dilengkapi`.
 *
 * Jalankan dari akar repo API:
 *     php docs/skrip/gen-standar-master.php
 * Disegarkan bila seeder standar berubah; `StandarMasterSalinanSeederTest` merah bila basi.
 */
$_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = ':memory:';
$_ENV['DB_URL'] = $_SERVER['DB_URL'] = '';
$_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = 'array';
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
$_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
foreach (['DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'CACHE_STORE', 'APP_ENV', 'APP_KEY'] as $k) {
    putenv($k.'='.$_ENV[$k]);
}

require __DIR__.'/../../vendor/autoload.php';

$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

ini_set('serialize_precision', '-1');

const TANGGAL_BEKU = '2024-01-01';

Artisan::call('migrate:fresh', ['--force' => true]);
Carbon::setTestNow(Carbon::parse(TANGGAL_BEKU));
Artisan::call('db:seed', ['--force' => true]);
Carbon::setTestNow();

$kolom = [
    'nama', 'merk', 'model', 'serial_number', 'no_sertifikat', 'tertelusur_ke', 'berlaku_sampai',
    'ketidakpastian', 'satuan_ketidakpastian', 'faktor_cakupan', 'drift', 'koefisien_suhu', 'parameter_kondisi',
];

$perNama = [];

foreach (Standard::query()->where('organization_id', 1)->orderBy('id')->get() as $s) {
    $perNama[$s->nama] = $s->only($kolom);
}

ksort($perNama, SORT_STRING);

$kosongkan = [];
$daftar = [];

foreach ($perNama as $nama => $baris) {
    $tanggal = $baris['berlaku_sampai']?->toDateString();

    // Perpanjangan demo seeder (`now()->addYear()` pada jam beku) bukan tanggal master.
    if ($tanggal === '2025-01-01') {
        $kosongkan[] = $nama;
        $tanggal = null;
    }

    $baris['berlaku_sampai'] = $tanggal;
    $daftar[] = $baris;
}

$isi = [
    '_sumber' => 'Baris `standards` organisasi 1 hasil DatabaseSeeder (jam beku '.TANGGAL_BEKU.'); dibuat docs/skrip/gen-standar-master.php. Jangan disunting tangan.',
    '_catatan' => 'Nilai master untuk PenyediaStandarMaster saat lab tidak punya standar bernama itu. berlaku_sampai kosong = tanggal master tidak diketahui seeder (dilengkapi di Studio).',
    'standards' => $daftar,
];

$tujuan = __DIR__.'/../../database/data/standar-master.json';
file_put_contents($tujuan, json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

fwrite(STDERR, count($daftar)." standar ditulis ke database/data/standar-master.json\n");

if ($kosongkan !== []) {
    fwrite(STDERR, 'berlaku_sampai dikosongkan (hanya ada tanggal demo seeder): '.implode('; ', $kosongkan)."\n");
}
