<?php

namespace App\Console\Commands;

use App\Models\WorkbookMaster;
use App\Services\Studio\Hitung\GagalHitung;
use App\Services\Studio\Hitung\PenjalankanSiapkanHitung;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\GagalBacaWorkbook;
use App\Support\MemoriContainer;
use App\Support\RingkasanSiapkanHitung;
use App\Support\SandiMasterEnv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Bangun ulang model hitung `/hitung` (Studio tahap C) dari berkas asli yang
 * tersimpan — dipakai bila cache-nya tersapu atau kunci aplikasi berganti.
 *
 *   php artisan studio:siapkan-hitung 12 15        # id workbook
 *   php artisan studio:siapkan-hitung --semua      # semua workbook xlsm/xlsx
 *
 * Berkas tanpa sandi (`.enc`) tidak butuh apa-apa. Berkas bersandi pemilik
 * meminta sandi SEKALI (prompt tersembunyi, tidak dicetak/dilog/disimpan),
 * dipakai untuk semua berkas bersandi di daftar.
 *
 * `--hanya-usang` (satu proses induk; entrypoint menjalankan langkah yang sama satu per satu: `--rencana`,
 * `--mulai`, `--catat`, `--tutup`, lihat `docker/entrypoint.sh`): hanya workbook yang cache-nya
 * tidak ada / `rev` < `ModelHitung::REVISI_BANGUN`. Tiap workbook di proses php TERPISAH (`--proses-satu`,
 * memori dilepas OS). Penjaga loop crash: sebelum tiap workbook, penghitung `studio-hitung/.coba-{sha256}` di
 * disk awet ditulis; sesudah 2 percobaan tak selesai (mis. OOM kill) workbook dilewati. Sandi hanya dari env
 * (`SIDIK_MASTER_SANDI`), tidak pernah ditanyakan; tanpa sandi, workbook bersandi dilewati. Idempoten.
 */
class SiapkanHitungStudio extends Command
{
    protected $signature = 'studio:siapkan-hitung
        {workbook?* : Id workbook}
        {--semua : Semua workbook bersumber xlsm/xlsx}
        {--hanya-usang : Hanya cache yang tidak ada/usang; tiap workbook di proses terpisah; tanpa prompt sandi}
        {--proses-satu : (internal) satu workbook untuk --hanya-usang; kode keluar 0 dibangun, 3 sudah terkini, 4 perlu sandi}
        {--batas-memori= : (internal) memory_limit anak dalam MB, dihitung induk dari sisa memori container}
        {--rencana : (entrypoint) tulis ringkasan awal dan cetak baris `BANGUN <id>` untuk yang perlu dibangun}
        {--mulai= : (entrypoint) naikkan penghitung percobaan workbook ini, cetak `BATAS <mb>` untuk anak}
        {--catat= : (entrypoint) catat hasil anak workbook ini; butuh --kode dan --keluaran}
        {--kode= : (entrypoint) kode keluar anak untuk --catat}
        {--keluaran= : (entrypoint) berkas keluaran anak untuk --catat}
        {--tutup : (entrypoint) tandai ringkasan selesai}';

    protected $description = 'Bangun ulang model hitung Lembar Hitung Studio dari berkas asli tersimpan';

    public const MAKS_COBA = 2;

    public const BATAS_MEMORI_BOOT = '84M';

    public function handle(SumberModelHitung $sumber): int
    {
        // Mode boot: batas PHP jauh di bawah jatah container (512 MB, dibagi FrankenPHP + queue worker), supaya
        // kehabisan memori jadi galat PHP (penghitung percobaan jalan), bukan OOM kill yang me-restart container.
        // Terukur 11 Des 2026: 3 master terbesar puncaknya 67-68 MB (model + graf + serialize + enkripsi);
        // 84M = puncak +20% = batas induk dan batas bawah anak. 13 Des 2026 ke-62 workbook bersandi gagal di 84M,
        // jadi anak memakai `--batas-memori` dari induk (sisa memori container, `MemoriContainer`). Yang butuh
        // lebih tetap gagal bersih dan dilewati sesudah 2 percobaan.
        // (Test berjalan di proses PHPUnit yang sudah memakai >84 MB; batas tidak dipasang di sana.)
        if (! $this->laravel->runningUnitTests()) {
            ini_set('memory_limit', match (true) {
                (bool) $this->option('proses-satu') => self::batasAnak($this->option('batas-memori')),
                $this->option('hanya-usang') || $this->langkahEntrypoint() => self::BATAS_MEMORI_BOOT,
                default => '1500M',
            });
        }

        if ($this->option('proses-satu')) {
            return $this->prosesSatu($sumber);
        }

        if ($this->option('hanya-usang')) {
            return $this->hanyaUsang($sumber);
        }

        if ($this->langkahEntrypoint()) {
            return $this->langkah($sumber);
        }

        $query = WorkbookMaster::query()->where('sumber', WorkbookMaster::SUMBER_XLSM)->orderBy('id');
        $id = array_map('intval', (array) $this->argument('workbook'));

        if (! $this->option('semua')) {
            if ($id === []) {
                $this->error('Sebutkan id workbook, atau --semua.');

                return self::FAILURE;
            }

            $query->whereIn('id', $id);
        }

        $daftar = $query->get();
        $perluSandi = $daftar->contains(static fn (WorkbookMaster $w): bool => $w->berkasAsliTersimpan()
            && ! str_ends_with((string) $w->berkas_path, '.enc')
            && Storage::disk((string) $w->berkas_disk)->exists((string) $w->berkas_path)
            && SumberModelHitung::berkasBersandi($w));
        $sandi = $perluSandi ? (SandiMasterEnv::baca() ?? (string) $this->secret('Sandi workbook (tidak ditampilkan, tidak disimpan)')) : null;
        $gagal = 0;

        try {
            foreach ($daftar as $w) {
                try {
                    [$model, $graf] = $sumber->siapkan($w, $sandi);
                    $puncak = intdiv(memory_get_peak_usage(true), 1024 * 1024);
                    $this->line("#{$w->id}: siap — ".count($graf->rumus).' rumus, '.count($model->lembar)." lembar, puncak {$puncak} MB.");
                } catch (GagalHitung $e) {
                    $gagal++;
                    $this->error("#{$w->id}: {$e->kode}");
                } catch (GagalBacaWorkbook $e) {
                    $gagal++;
                    $this->error("#{$w->id}: {$e->kode}");
                }
            }
        } finally {
            unset($sandi);
        }

        return $gagal > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function langkahEntrypoint(): bool
    {
        return $this->option('rencana') || $this->option('tutup') || $this->option('mulai') !== null || $this->option('catat') !== null;
    }

    /** Satu langkah induk sebagai proses pendek (lihat `docker/entrypoint.sh`, `studio_siapkan_hitung`). */
    private function langkah(SumberModelHitung $sumber): int
    {
        if ($this->option('rencana')) {
            foreach ($this->rencana($sumber) as $id) {
                $this->line("BANGUN {$id}");
            }

            return self::SUCCESS;
        }

        if ($this->option('mulai') !== null) {
            $paksa = $this->mulai((int) $this->option('mulai'));
            $this->line('BATAS '.($paksa ?? 'auto'));

            return self::SUCCESS;
        }

        if ($this->option('catat') !== null) {
            $berkas = (string) $this->option('keluaran');
            $baris = $berkas !== '' && is_file($berkas) ? (file($berkas, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
            $baris = array_slice($baris, -200);
            $this->catat((int) $this->option('catat'), (int) $this->option('kode'), $baris, self::batasDariKeluaran($baris));

            return self::SUCCESS;
        }

        $this->tutup();

        return self::SUCCESS;
    }

    /** `memory_limit` anak dari `--batas-memori` (MB); di luar [batas bawah, batas atas] = batas boot. */
    public static function batasAnak(mixed $opsi): string
    {
        // `auto`: anak mengukur sendiri sisa memori container (induk shell sudah keluar, jadi angkanya jujur).
        $mb = match (true) {
            $opsi === 'auto' => app(MemoriContainer::class)->batasAnakMb(),
            is_string($opsi) && ctype_digit($opsi) => (int) $opsi,
            default => 0,
        };

        return $mb >= MemoriContainer::BATAS_BAWAH_MB && $mb <= MemoriContainer::BATAS_ATAS_MB ? $mb.'M' : self::BATAS_MEMORI_BOOT;
    }

    /** Anak proses: satu workbook. 0 dibangun, 3 sudah terkini, 4 perlu sandi (tidak ada), 1 gagal. */
    private function prosesSatu(SumberModelHitung $sumber): int
    {
        if (! $this->laravel->runningUnitTests()) {
            $this->line('batas memori anak: '.ini_get('memory_limit'));
        }

        $w = WorkbookMaster::query()->where('sumber', WorkbookMaster::SUMBER_XLSM)->find((int) ($this->argument('workbook')[0] ?? 0));

        if ($w === null || ! $w->berkasAsliTersimpan()) {
            $this->error('workbook tidak ada / tanpa berkas asli.');

            return self::FAILURE;
        }

        if (! $sumber->perluDibangun($w, true)) {
            $this->line("#{$w->id}: cache sudah terkini.");

            return 3;
        }

        $sandi = SandiMasterEnv::baca();

        if ($sandi === null && SumberModelHitung::berkasBersandi($w)) {
            $this->line("#{$w->id}: dilewati — berkas bersandi pemilik, sandi master tidak tersedia.");

            return 4;
        }

        try {
            [$model, $graf] = $sumber->siapkan($w, $sandi);
            $puncak = intdiv(memory_get_peak_usage(true), 1024 * 1024);
            $this->line("#{$w->id}: siap — ".count($graf->rumus).' rumus, '.count($model->lembar)." lembar, puncak {$puncak} MB.");

            return self::SUCCESS;
        } catch (GagalHitung|GagalBacaWorkbook $e) {
            $this->error("#{$w->id}: {$e->kode}");

            return self::FAILURE;
        } finally {
            unset($sandi);
        }
    }

    /**
     * Induk dalam satu proses PHP: rencana, lalu tiap workbook mulai -> anak -> catat, lalu tutup. Langkah yang
     * SAMA dijalankan entrypoint satu per satu sebagai proses pendek (`--rencana`, `--mulai`, `--catat`,
     * `--tutup`), supaya tidak ada induk Laravel yang ikut memakan memori container selama anak jalan.
     */
    private function hanyaUsang(SumberModelHitung $sumber): int
    {
        $penjalan = app(PenjalankanSiapkanHitung::class);

        foreach ($this->rencana($sumber) as $id) {
            $penjalan->paksaBatasMb = $this->mulai($id);
            $keluaran = [];

            try {
                $kode = $penjalan->jalankan($id, function (string $baris) use (&$keluaran): void {
                    $keluaran[] = $baris;
                    $this->line('  '.$baris);
                });
            } catch (Throwable $e) {
                $kode = -1;
                $this->error("#{$id}: proses anak gagal dijalankan (".$e::class.').');
            }

            $this->catat($id, $kode, $keluaran, $penjalan->batasTerakhirMb);
        }

        $this->tutup();

        return self::SUCCESS;
    }

    /**
     * Pilih yang perlu dibangun dan hitung sisanya (terkini = siap, 2 percobaan = gagal, bersandi tanpa sandi =
     * dilewati). Tidak menyentuh penghitung percobaan. Entrypoint membaca baris `BANGUN <id>`.
     *
     * @return list<int>
     */
    private function rencana(SumberModelHitung $sumber): array
    {
        $disk = Storage::disk(SumberModelHitung::disk());
        $adaSandi = SandiMasterEnv::baca() !== null;
        $daftar = WorkbookMaster::query()->where('sumber', WorkbookMaster::SUMBER_XLSM)->orderBy('id')->get()
            ->filter(static fn (WorkbookMaster $w): bool => $w->berkasAsliTersimpan());
        $cacah = ['usang' => $daftar->count(), 'siap' => 0, 'gagal' => 0, 'alasan' => []];
        $aman = $disk->exists(SumberModelHitung::jalurMatiTengah());
        $bangun = [];

        if ($aman) {
            $this->line('mode aman: ada anak yang mati di tengah, batas memori anak '.MemoriContainer::BATAS_BAWAH_MB.'M.');
        }

        foreach ($daftar as $w) {
            $keadaan = $sumber->statusCache($w->sha256);

            if ($keadaan === SumberModelHitung::CACHE_TERKINI) {
                $cacah['siap']++;
                $cacah['usang']--;

                continue;
            }

            $jalurCoba = SumberModelHitung::jalurCoba($w->sha256);
            $coba = $disk->exists($jalurCoba) ? (int) trim((string) $disk->get($jalurCoba)) : 0;

            // Penghitung tanpa alasan = percobaan sebelumnya tidak sempat dicatat (container mati di tengah anak).
            if ($coba > 0 && ! $aman && ! $disk->exists(SumberModelHitung::jalurAlasan($w->sha256))) {
                $disk->put(SumberModelHitung::jalurMatiTengah(), (string) $w->id);
                $aman = true;
                $this->line('mode aman: ada anak yang mati di tengah, batas memori anak '.MemoriContainer::BATAS_BAWAH_MB.'M.');
            }

            if ($coba >= self::MAKS_COBA) {
                $alasan = $disk->exists(SumberModelHitung::jalurAlasan($w->sha256))
                    ? self::kodeAman((string) $disk->get(SumberModelHitung::jalurAlasan($w->sha256)))
                    : 'tidak_tercatat';
                $this->line("#{$w->id}: dilewati — {$coba} percobaan sebelumnya tidak selesai ({$alasan}).");
                $cacah['alasan'][$alasan] = ($cacah['alasan'][$alasan] ?? 0) + 1;
                $cacah['gagal']++;
                $cacah['usang']--;

                continue;
            }

            if (! $adaSandi && $keadaan !== SumberModelHitung::CACHE_BELUM_PASTI && SumberModelHitung::berkasBersandi($w)) {
                $this->line("#{$w->id}: dilewati — cache usang, berkas bersandi pemilik, sandi master tidak tersedia.");

                continue;
            }

            $bangun[] = (int) $w->id;
        }

        RingkasanSiapkanHitung::tulis($cacah, false);

        return $bangun;
    }

    /**
     * Naikkan penghitung percobaan SEBELUM anak jalan (container yang mati di tengah tetap meninggalkan jejak).
     * Mengembalikan batas memori paksa (mode aman) atau null = dihitung dari sisa memori container.
     */
    private function mulai(int $id): ?int
    {
        $w = WorkbookMaster::query()->findOrFail($id);
        $disk = Storage::disk(SumberModelHitung::disk());
        $jalurCoba = SumberModelHitung::jalurCoba($w->sha256);
        $coba = ($disk->exists($jalurCoba) ? (int) trim((string) $disk->get($jalurCoba)) : 0) + 1;
        $disk->put($jalurCoba, (string) $coba);
        $this->line("#{$w->id}: membangun (percobaan {$coba}/".self::MAKS_COBA.').');

        return $disk->exists(SumberModelHitung::jalurMatiTengah()) ? MemoriContainer::BATAS_BAWAH_MB : null;
    }

    /** @param  list<string>  $keluaran  keluaran anak (tanpa rahasia), hanya dibaca untuk kode sebab & puncak memori */
    private function catat(int $id, int $kode, array $keluaran, ?int $batasMb): void
    {
        $w = WorkbookMaster::query()->findOrFail($id);
        $disk = Storage::disk(SumberModelHitung::disk());
        $jalurCoba = SumberModelHitung::jalurCoba($w->sha256);
        $coba = $disk->exists($jalurCoba) ? (int) trim((string) $disk->get($jalurCoba)) : 1;
        $cacah = RingkasanSiapkanHitung::bacaCacah();
        $cacah['batas_anak_mb'] = $batasMb;

        if ($kode === 0 || $kode === 3) {
            $disk->delete([$jalurCoba, SumberModelHitung::jalurAlasan($w->sha256)]);
            $cacah['siap']++;
            $cacah['usang']--;
            $puncak = self::puncakMb($keluaran);

            if ($puncak !== null) {
                $cacah['puncak_anak_mb'] = max($puncak, (int) ($cacah['puncak_anak_mb'] ?? 0));
            }
        } elseif ($kode === 4) {
            $disk->delete($jalurCoba);
        } else {
            $alasan = self::alasanGagal($keluaran, $kode);
            $disk->put(SumberModelHitung::jalurAlasan($w->sha256), $alasan);
            $this->error("#{$w->id}: kode keluar {$kode} ({$alasan}); penghitung percobaan dipertahankan.");
            // Log aplikasi = log Render: satu-satunya jalan melihat sebabnya tanpa shell (paket gratis).
            Log::warning('studio:siapkan-hitung gagal', ['workbook' => (int) $w->id, 'percobaan' => $coba, 'kode_keluar' => $kode, 'alasan' => $alasan, 'batas_mb' => $batasMb]);

            if ($coba >= self::MAKS_COBA) {
                $cacah['alasan'][$alasan] = ($cacah['alasan'][$alasan] ?? 0) + 1;
                $cacah['gagal']++;
                $cacah['usang']--;
            }
        }

        RingkasanSiapkanHitung::tulis($cacah, false);
    }

    private function tutup(): void
    {
        $cacah = RingkasanSiapkanHitung::bacaCacah();
        RingkasanSiapkanHitung::tulis($cacah, true);
        $this->line("selesai — siap {$cacah['siap']}, usang {$cacah['usang']}, gagal {$cacah['gagal']}.");
    }

    /** Batas memori yang benar-benar dipakai anak, dari baris `batas memori anak: NM` yang dicetaknya. */
    public static function batasDariKeluaran(array $keluaran): ?int
    {
        foreach ($keluaran as $baris) {
            if (preg_match('/^batas memori anak: (\d{2,4})M$/', trim($baris), $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /** Puncak memori anak (MB) dari baris `#id: siap — ..., puncak N MB.`; null bila tidak ada. */
    public static function puncakMb(array $keluaran): ?int
    {
        foreach (array_reverse($keluaran) as $baris) {
            if (preg_match('/^#\d+: siap — .*puncak (\d{1,5}) MB\.$/u', trim($baris), $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /**
     * Kode pendek sebab gagal dari keluaran anak, tanpa pesan bebas (pesan bisa memuat path/isi). Urutan: fatal
     * PHP yang dikenal, lalu baris `#id: kode` dari GagalHitung/GagalBacaWorkbook, lalu nama kelas galat.
     *
     * @param  list<string>  $keluaran
     */
    public static function alasanGagal(array $keluaran, int $kode): string
    {
        foreach (array_reverse($keluaran) as $baris) {
            if (str_contains($baris, 'Allowed memory size') || str_contains($baris, 'Out of memory')) {
                return 'memori';
            }
            if (str_contains($baris, 'Maximum execution time')) {
                return 'waktu';
            }
            if (preg_match('/^#\d+: ([a-z][a-z0-9_]{0,39})$/', trim($baris), $m) === 1) {
                return $m[1];
            }
        }

        foreach (array_reverse($keluaran) as $baris) {
            if (preg_match('/\b([A-Z][A-Za-z]{2,60}(?:Exception|Error))\b/', $baris, $m) === 1) {
                return 'galat_'.self::kodeAman(strtolower($m[1]));
            }
        }

        return $kode === -1 ? 'anak_tidak_jalan' : 'kode_keluar_'.$kode;
    }

    /** Hanya `[a-z0-9_]`, maks 48 huruf. */
    private static function kodeAman(string $teks): string
    {
        $k = substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower(trim($teks))), 0, 48);

        return $k === '' ? 'tidak_tercatat' : $k;
    }
}
