<?php

use App\Services\Pelanggan\PengingatJatuhTempoPelanggan;
use App\Services\Pelanggan\RingkasanMingguan;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tiap pagi kabarin admin soal alat yang lewat/mendekati jatuh tempo.
// Butuh `php artisan schedule:work` (dev) atau cron ke `schedule:run` (prod).
Schedule::command('alat:cek-jatuh-tempo')->dailyAt('07:00');

// Sertifikat standar acuan yang mendekati/udah habis. Dipisah 5 menit dari yang
// di atas biar dua notifikasi nggak nyampe di detik yang sama dan salah satunya
// ketimbun di lonceng. Pengulangannya ditahan `PenjagaNotifikasiUlang` — isi yang
// sama nggak diulang seminggu, tapi begitu ada standar yang statusnya berubah,
// dikabarin saat itu juga.
Schedule::command('standar:cek-kadaluarsa')->dailyAt('07:05');

// Alarm jatuh tempo ke HP PELANGGAN (slice E). Berselang dari dua pengingat di
// atas karena ketiganya menembak FCM, dan kuota kirim per menit lebih mudah
// terlampaui kalau ratusan pesan berangkat di detik yang sama.
// `withoutOverlapping` wajib: scheduler yang dipicu dua kali (deploy di jam yang
// sama, dua container) membuat dua proses membaca masa tenang yang belum
// ditulis proses satunya, dan pelanggan menerima dua notifikasi identik.
Artisan::command('pelanggan:cek-jatuh-tempo', function (PengingatJatuhTempoPelanggan $pengingat) {
    $hasil = $pengingat->jalankan();
    $this->info(sprintf(
        '%d lab diproses, %d pelanggan dikabari, %d dilewat.',
        count($hasil),
        array_sum(array_column($hasil, 'pelanggan_dikabarin')),
        array_sum(array_column($hasil, 'pelanggan_dilewat')),
    ));
})->purpose('Kabari HP pelanggan soal alat yang jatuh tempo (tangga H-30/H-7/H-1/+7)');
Schedule::command('pelanggan:cek-jatuh-tempo')->dailyAt('07:10')->withoutOverlapping();

// Ringkasan email mingguan ke anggota pelanggan yang menyalakan saklarnya
// (§42 B7). Senin 07.15 — sesudah pengingat harian, supaya isi jatuh tempo di
// email sama dengan yang baru saja dikabarkan ke HP. Diam total selama
// FITUR_PELANGGAN mati. `--kosongan` menghitung tanpa mengirim.
Artisan::command('pelanggan:ringkasan-mingguan {--kosongan : hitung saja, jangan kirim}', function (RingkasanMingguan $ringkasan) {
    $hasil = $ringkasan->jalankan((bool) $this->option('kosongan'));

    if ($hasil['dilewati'] !== null) {
        $this->warn("Dilewati: {$hasil['dilewati']}.");

        return;
    }

    $this->info(sprintf(
        '%d perusahaan berlangganan, %d email %s, %d tanpa isi, %d sudah dikirim minggu ini, %d gagal.',
        $hasil['perusahaan'],
        $hasil['dikirim'],
        $this->option('kosongan') ? 'akan dikirim' : 'dikirim',
        $hasil['kosong'],
        $hasil['sudah'],
        $hasil['gagal'],
    ));
})->purpose('Kirim ringkasan email mingguan ke pelanggan yang berlangganan');
Schedule::command('pelanggan:ringkasan-mingguan')->weeklyOn(1, '07:15')->withoutOverlapping();

// Buang citra pindai lembar kerja yang lewat batas retensi `config/ocr.php`.
// Jam 02:30 karena dia menyentuh disk & menghapus berkas: dijalankan waktu
// tidak ada teknisi yang lagi memindai, dan jauh dari dua pengingat pagi di
// atas supaya kegagalannya tidak tertimbun di antara notifikasi.
//
// `withoutOverlapping`: satu lab bisa punya puluhan ribu pindai, dan jalan
// dua kali berbarengan berarti dua proses menghapus berkas yang sama —
// yang kedua melihat berkas hilang dan melaporkannya sebagai anomali.
Schedule::command('ocr:bersihkan-citra')->dailyAt('02:30')->withoutOverlapping();

// Sertifikat yang tersangkut di `menunggu_generate` tanpa PDF didorong ulang.
//
// Ini penutup satu-satunya untuk kegagalan yang tidak berbunyi: kalau worker
// antrean mati, approve tetap 200 OK tapi sertifikatnya berhenti selamanya —
// dan `CertificateController::retry()` menolak apa pun yang bukan `gagal`, jadi
// admin tidak punya tombol untuk memulihkannya. 21 Sep 2026 ada 9 baris
// produksi dalam keadaan itu, `failed_jobs` nol.
//
// Sepuluh menit, bukan tiap menit: perintahnya sendiri baru menganggap sebuah
// sertifikat tersangkut sesudah diam 15 menit, jadi memeriksa lebih sering cuma
// menambah query tanpa mempercepat pemulihan apa pun.
Schedule::command('sertifikat:sapu-tertunda')->everyTenMinutes()->withoutOverlapping();

// Sidik Studio S1b: sisa temp `.xlsm` TERDEKRIPSI dari impor workbook yang mati
// di tengah jalan (kill/timeout — jalur yang tidak sempat menjalankan `finally`
// maupun shutdown handler). Isinya seluruh workbook termasuk sheet DATABASE,
// jadi tidak boleh menunggu sampai ada yang ingat. Tiap jam; yang dihapus hanya
// sisa berumur > 60 menit, jadi impor yang sedang berjalan tidak tersentuh.
Schedule::command('studio:sapu-temp-workbook')->hourly()->withoutOverlapping();

// Cadangan database (`db:cadangkan`): dump terenkripsi ke disk `arsip` (R2).
// 02:00 WIB. Container gratis tidur dan jadwal itu bisa terlewat, jadi
// tangkapan basi tiap 30 menit menjalankannya bila cadangan sukses terakhir
// lebih tua dari 26 jam (murni baca cache bila masih segar). Kuncinya di
// dalam perintah (Cache::lock), `withoutOverlapping` hanya lapis kedua.
//
// Keluaran gagalnya dicatat ke log: tanpa ini jadwal membuang stdout/stderr ke
// `/dev/null` dan Render hanya menampilkan "failed with exit code [255]" tanpa
// alasan (10-13 Des 2026: cadangan gagal ~60 jam tanpa satu petunjuk pun).
$catatGagalCadangan = static function (Stringable $output): void {
    Log::error('db:cadangkan gagal', ['keluaran' => Str::limit(trim((string) $output), 3000)]);
};
Schedule::command('db:cadangkan')->dailyAt('02:00')->timezone('Asia/Jakarta')->withoutOverlapping(120)
    ->onFailureWithOutput($catatGagalCadangan);
Schedule::command('db:cadangkan --jika-basi')->everyThirtyMinutes()->withoutOverlapping(120)
    ->onFailureWithOutput($catatGagalCadangan);
