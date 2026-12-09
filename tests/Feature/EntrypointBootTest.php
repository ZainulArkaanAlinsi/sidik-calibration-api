<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Yang dijalankan `docker/entrypoint.sh` di boot harus benar-benar ada.
 *
 * ## Kenapa dijaga dari sini
 *
 * Semua di entrypoint jalan SEBELUM server menerima request, di dalam jendela
 * health check Render yang cuma 15 menit. Nama perintah yang salah ketik di
 * situ tidak menghasilkan apa pun sampai deploy — lalu gagal di tempat yang
 * paling mahal, pada container yang belum melayani siapa-siapa.
 *
 * Dan sebagian di antaranya TIDAK punya jalur lain: paket gratis Render tidak
 * menyediakan shell sama sekali ("Shell is not supported for free compute
 * plans"), jadi impor direktori dan bangun ulang sertifikat cuma bisa lewat
 * boot. Kalau baris itu diam-diam mati, tidak ada tempat lain buat
 * menjalankannya.
 */
class EntrypointBootTest extends TestCase
{
    private const ENTRYPOINT = 'docker/entrypoint.sh';

    /**
     * Tiap `php artisan <x>` di entrypoint harus perintah yang benar-benar ada.
     *
     * Menjaga LEBIH dari satu saklar: yang diperiksa seluruh isi berkasnya,
     * jadi perintah apa pun yang ditambahkan ke jalur boot nanti ikut terjaga
     * tanpa test baru.
     */
    public function test_semua_perintah_artisan_di_entrypoint_beneran_terdaftar(): void
    {
        $terdaftar = array_keys(Artisan::all());
        $dipakai = $this->perintahArtisanDiEntrypoint();

        $this->assertNotEmpty($dipakai, 'Nggak nemu satu pun `php artisan` di entrypoint — regex-nya yang rusak.');

        foreach ($dipakai as $perintah) {
            $this->assertContains(
                $perintah,
                $terdaftar,
                "docker/entrypoint.sh manggil `php artisan {$perintah}`, tapi perintah itu "
                .'nggak terdaftar. Salah ketik di sini baru ketahuan waktu deploy, di dalam '
                .'jendela health check Render yang cuma 15 menit.',
            );
        }
    }

    /**
     * Saklar boot wajib ada di `.env.example` DAN `render.yaml`.
     *
     * Aturan proyek (AGENTS.md §9), dan lahir dari kejadian nyata: key yang
     * cuma ada di salah satunya bikin pemasangan baru jatuh ke bawaan diam-diam
     * — tanpa error, dan tanpa cara memeriksanya dari luar.
     */
    public function test_saklar_boot_terdaftar_di_env_example_dan_blueprint(): void
    {
        $envExample = (string) file_get_contents(base_path('.env.example'));
        $blueprint = (string) file_get_contents(base_path('render.yaml'));

        foreach (['SEED_ON_BOOT', 'BANGUN_ULANG_ON_BOOT', 'ACUAN_IMPOR_AWAL_ON_BOOT'] as $key) {
            // Diadu ke BARIS PENUGASANNYA, bukan ke kemunculan namanya.
            //
            // Temuan review: versi pertama memakai `assertStringContainsString`,
            // dan komentar penjelas di atas baris itu — yang ditulis di commit
            // yang sama — sudah cukup memuaskannya. Penugasannya bisa dihapus
            // dan test tetap hijau.
            $this->assertMatchesRegularExpression(
                '/^'.preg_quote($key, '/').'=/m',
                $envExample,
                "{$key} nggak punya baris penugasan di .env.example — kesebut di "
                .'komentar doang nggak bikin dia kebaca siapa pun.',
            );

            $this->assertStringContainsString(
                "key: {$key}",
                $blueprint,
                "{$key} nggak ada di render.yaml — pemasangan lewat blueprint bakal "
                .'kehilangan saklarnya tanpa satu pun error.',
            );
        }

        // `sync: false` DIWAJIBKAN, dan cuma buat saklar bangun ulang.
        //
        // Bedanya bukan gaya penulisan. `value:` artinya BLUEPRINT yang
        // menentukan, jadi deploy berikutnya menyinkronkan nilainya dan
        // mematikan saklar yang baru saja dinyalakan lewat dashboard — persis
        // kejadian 1 Sep 2026 waktu ARSIP_DRIVER ketimpa balik ke `local`, dan
        // produksi diam-diam kembali menulis ke disk yang kehapus tiap deploy.
        //
        // Di sini akibatnya lebih halus tapi arahnya sama: saklar yang mati
        // duluan berarti sertifikat yang sudah terbit TIDAK ikut dibangun ulang,
        // dan deploy-nya kelihatan berhasil.
        //
        // SEED_ON_BOOT sengaja TIDAK ikut dijaga di sini. Dia memang
        // `value: "false"` di blueprint, dan itu bukan kelalaian yang mau
        // dibetulkan sambil lalu: arah timpanya aman (mati = seeder nggak
        // jalan), sementara di sini arah timpanya merugikan. Kalau suatu saat
        // mau diseragamkan, itu perubahan tersendiri dengan alasannya sendiri.
        $this->assertMatchesRegularExpression(
            '/-\s*key:\s*BANGUN_ULANG_ON_BOOT\s*\n\s*sync:\s*false/',
            $blueprint,
            'BANGUN_ULANG_ON_BOOT di render.yaml nggak `sync: false`. Dengan `value:`, '
            .'deploy berikutnya nimpa balik saklar yang baru disetel lewat dashboard, '
            .'dan sertifikat lama diam-diam nggak ikut dibangun ulang.',
        );
    }

    /**
     * Bangun ulang sertifikat HARUS digerbangi saklar, bukan jalan tiap boot.
     *
     * Perintahnya menulis ulang setiap berkas PDF tiap kali jalan. Dibiarkan
     * tanpa gerbang, tiap kali Render membangunkan service yang ketiduran
     * ongkosnya dibayar lagi — diambil dari jendela health check yang sama.
     */
    public function test_bangun_ulang_digerbangi_saklarnya(): void
    {
        $isi = (string) file_get_contents(base_path(self::ENTRYPOINT));

        $posisiGerbang = strpos($isi, 'if [ "${BANGUN_ULANG_ON_BOOT}" = "true" ]');
        $this->assertNotFalse($posisiGerbang, 'Gerbang BANGUN_ULANG_ON_BOOT hilang dari entrypoint.');

        // Isi blok `if … fi`-nya, bukan "apa pun yang muncul sesudah gerbang".
        //
        // Temuan review: versi pertama cuma membandingkan posisi, jadi blok
        // `if` KOSONG yang diikuti perintah tak berpagar tetap lolos — bentuk
        // yang justru paling gampang lahir dari penyuntingan yang salah.
        $posisiTutup = strpos($isi, "\nfi\n", $posisiGerbang);
        $this->assertNotFalse($posisiTutup, 'Blok gerbangnya nggak pernah ditutup `fi`.');

        $this->assertStringContainsString(
            'php artisan sertifikat:bangun-ulang',
            substr($isi, $posisiGerbang, $posisiTutup - $posisiGerbang),
            'Bangun ulang jalan DI LUAR gerbangnya — tiap boot, termasuk tiap Render '
            .'membangunkan service yang ketiduran, bakal nulis ulang semua PDF.',
        );
    }

    /**
     * Dry-run acuan di boot: hanya-baca, di latar belakang, tidak menjatuhkan
     * boot, dan tidak pernah memanggil impor sungguhan dari hook ini.
     */
    public function test_dry_run_acuan_di_boot_latar_belakang_dan_selalu_dry_run(): void
    {
        $isi = (string) file_get_contents(base_path(self::ENTRYPOINT));

        $this->assertSame(1, preg_match(
            '/^[ \t]*\(\s*php artisan acuan:impor-awal --dry-run --ringkasan-json=\S+[^\n]*\|\|\s*true\s*\)\s*&\s*$/m',
            $isi,
        ), 'dry-run acuan harus --dry-run, ber-ringkasan-json, `|| true`, dan di latar belakang `&`.');

        // Semua pemanggilan `acuan:impor-awal` di luar gerbang saklar wajib --dry-run.
        preg_match_all('/^[ \t(]*php artisan acuan:impor-awal(?! --dry-run)[^\n]*$/m', $isi, $lain);
        $this->assertCount(1, $lain[0], 'hanya impor sungguhan di bawah gerbang saklar yang boleh tanpa --dry-run');
        $this->assertStringContainsString('STATUS_IMPOR_ACUAN', $lain[0][0]);
    }

    /**
     * Impor awal data acuan: digerbangi saklar, tidak menjatuhkan boot, dan
     * bawaannya MATI di `.env.example` maupun blueprint.
     *
     * Perintahnya menulis ke database produksi (baris paket + versi 1) dan
     * tidak punya jalur lain di paket gratis Render, jadi tiga hal ini yang
     * dijaga: tidak jalan tiap boot, galatnya tidak mematikan SELURUH server
     * (`set -e` di kepala berkas), dan tidak ada yang mengirimkannya sudah
     * menyala.
     */
    public function test_impor_awal_acuan_digerbangi_tidak_menjatuhkan_boot_dan_bawaannya_mati(): void
    {
        $isi = (string) file_get_contents(base_path(self::ENTRYPOINT));

        $posisiGerbang = strpos($isi, 'if [ "${ACUAN_IMPOR_AWAL_ON_BOOT}" = "true" ]');
        $this->assertNotFalse($posisiGerbang, 'Gerbang ACUAN_IMPOR_AWAL_ON_BOOT hilang dari entrypoint.');

        // Isi blok `if … fi` terluar (tutupnya di kolom 0; `fi` bersarang
        // diindentasi), bukan "apa pun sesudah gerbang".
        $posisiTutup = strpos($isi, "\nfi\n", $posisiGerbang);
        $this->assertNotFalse($posisiTutup, 'Blok gerbang impor awal acuan nggak pernah ditutup `fi`.');

        $blok = substr($isi, $posisiGerbang, $posisiTutup - $posisiGerbang);

        $this->assertMatchesRegularExpression(
            '/^[ \t]*php artisan acuan:impor-awal\s*\|\|\s*STATUS_IMPOR_ACUAN=\$\?\s*$/m',
            $blok,
            'acuan:impor-awal harus DI DALAM gerbangnya dan ditangkap `|| STATUS=$?` — tanpa itu '
            .'galat impor mematikan boot lewat `set -e`, atau perintahnya jalan tiap boot.',
        );

        $this->assertStringContainsString(
            'dikembalikan ke false',
            $blok,
            'Peringatan keras "kembalikan saklar ke false" hilang dari blok impor awal acuan.',
        );

        // Bawaan MATI di kedua tempat. Nilai `true` yang terkirim berarti
        // tulis ke produksi di deploy berikutnya tanpa ada yang menyalakannya.
        $this->assertMatchesRegularExpression(
            '/^ACUAN_IMPOR_AWAL_ON_BOOT=false\s*$/m',
            (string) file_get_contents(base_path('.env.example')),
            '.env.example harus mematok ACUAN_IMPOR_AWAL_ON_BOOT=false.',
        );

        $this->assertMatchesRegularExpression(
            '/-\s*key:\s*ACUAN_IMPOR_AWAL_ON_BOOT\s*\n\s*value:\s*"false"/',
            (string) file_get_contents(base_path('render.yaml')),
            'render.yaml harus mematok ACUAN_IMPOR_AWAL_ON_BOOT `value: "false"` (bukan sync: false, bukan true).',
        );
    }

    /**
     * Worker antrean wajib mati sesudah tiap job (`--max-jobs=1`).
     *
     * 8 Okt 2026: tujuh sertifikat disetujui berturut-turut, dan job kedua di
     * proses worker yang sama selalu kehabisan memori 128 MB di
     * `TandaTanganTebal` — sisa dompdf dari job pertama tidak dilepas. Satu
     * sertifikat berhenti di `gagal`. Bendera ini yang menutupnya, dan
     * menghapusnya tidak memunculkan error apa pun sampai lab menyetujui dua
     * sesi berdekatan lagi.
     */
    public function test_worker_antrean_mati_sesudah_tiap_job(): void
    {
        preg_match_all(
            '/^[ \t]*php artisan queue:work\b(.*)$/m',
            (string) file_get_contents(base_path(self::ENTRYPOINT)),
            $cocok,
        );

        $this->assertNotEmpty($cocok[1], 'Baris `php artisan queue:work` hilang dari entrypoint.');

        foreach ($cocok[1] as $argumen) {
            $this->assertMatchesRegularExpression(
                '/(^|\s)--max-jobs=1(\s|$)/',
                $argumen,
                'Worker antrean di entrypoint tidak memakai --max-jobs=1 — job sertifikat '
                .'kedua di proses yang sama kehabisan memori 128 MB.',
            );
        }
    }

    /**
     * Nama perintah `php artisan <x>` yang muncul di entrypoint.
     *
     * @return list<string>
     */
    private function perintahArtisanDiEntrypoint(): array
    {
        preg_match_all(
            '/php artisan ([a-z][a-z0-9:_-]*)/',
            (string) file_get_contents(base_path(self::ENTRYPOINT)),
            $cocok,
        );

        return array_values(array_unique($cocok[1]));
    }
}
