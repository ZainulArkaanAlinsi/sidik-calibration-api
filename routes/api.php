<?php

use App\Http\Controllers\Api\Admin\AkunMenungguController;
use App\Http\Controllers\Api\Admin\OcrCloudStatusController;
use App\Http\Controllers\Api\Admin\PelangganAlatController;
use App\Http\Controllers\Api\Admin\PelangganIkatanGoogleController;
use App\Http\Controllers\Api\Admin\PelangganKeanggotaanController;
use App\Http\Controllers\Api\Admin\PemindahanAlatController;
use App\Http\Controllers\Api\Admin\PengajuanAkunController;
use App\Http\Controllers\Api\ArsipDrafSesiController;
use App\Http\Controllers\Api\ArsipGarisWaktuController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AutoclaveController;
use App\Http\Controllers\Api\CalibrationController;
use App\Http\Controllers\Api\CalibrationMethodController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DaftarLabController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DataAcuanAlurController;
use App\Http\Controllers\Api\DataAcuanController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\DokumenGenerikController;
use App\Http\Controllers\Api\EquipmentController;
use App\Http\Controllers\Api\FolderController;
use App\Http\Controllers\Api\FolderFileController;
use App\Http\Controllers\Api\FormulaController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\JatuhTempoAlatController;
use App\Http\Controllers\Api\KategoriKelolaController;
use App\Http\Controllers\Api\KemampuanKalibrasiController;
use App\Http\Controllers\Api\KodeAksesAlatController;
use App\Http\Controllers\Api\LaporanController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OcrHalamanController;
use App\Http\Controllers\Api\OcrSelAwanController;
use App\Http\Controllers\Api\OcrSelUnggahController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\OrganizationFiturController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PelacakanController;
use App\Http\Controllers\Api\PemulihanDataController;
use App\Http\Controllers\Api\PenugasanController;
use App\Http\Controllers\Api\PindaiLembarController;
use App\Http\Controllers\Api\ReminderController;
use App\Http\Controllers\Api\RiwayatSertifikatAlatController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\SimulasiController;
use App\Http\Controllers\Api\StandardController;
use App\Http\Controllers\Api\Studio\AktifkanLembarController;
use App\Http\Controllers\Api\Studio\BayanganLembarController;
use App\Http\Controllers\Api\Studio\BukaExcelTerkunciController;
use App\Http\Controllers\Api\Studio\HitungWorkbookController;
use App\Http\Controllers\Api\Studio\ImporWorkbookController;
use App\Http\Controllers\Api\Studio\KunciMasterExcelController;
use App\Http\Controllers\Api\Studio\ParameterMetodeController;
use App\Http\Controllers\Api\Studio\RingkasanStudioController;
use App\Http\Controllers\Api\Studio\StudioAcuanSuntingController;
use App\Http\Controllers\Api\Studio\StudioAlatStandarController;
use App\Http\Controllers\Api\Studio\StudioBarengController;
use App\Http\Controllers\Api\Studio\StudioDataController;
use App\Http\Controllers\Api\Studio\StudioFormulirController;
use App\Http\Controllers\Api\Studio\StudioKemampuanController;
use App\Http\Controllers\Api\Studio\StudioLembarKerjaController;
use App\Http\Controllers\Api\Studio\StudioPayloadSesiController;
use App\Http\Controllers\Api\Studio\StudioSertifikatController;
use App\Http\Controllers\Api\Studio\StudioSesiController;
use App\Http\Controllers\Api\Studio\StudioStandarGantiController;
use App\Http\Controllers\Api\Studio\StudioUjiAlurController;
use App\Http\Controllers\Api\Studio\WorkbookController;
use App\Http\Controllers\Api\StudioRumusController;
use App\Http\Controllers\Api\StudioSetelanController;
use App\Http\Controllers\Api\TechnicianController;
use App\Http\Controllers\Api\TelusuriSertifikatController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Controllers\Api\VersiAplikasiController;
use App\Http\Controllers\Api\WorksheetExtractionController;
use App\Http\Controllers\Api\WorksheetScanController;
use App\Http\Middleware\PintuSimulasi;
use App\Services\Cadangan\StatusCadangan;
use App\Services\Direktori\DirektoriLokalDb;
use App\Services\Direktori\DirektoriPerusahaan;
use App\Services\Direktori\PilihanDriver;
use App\Services\Pelanggan\PengingatJatuhTempoPelanggan;
use App\Support\JejakPindaiLembar;
use App\Support\KesehatanLayanan;
use App\Support\PenjagaAppendOnlyApp;
use App\Support\RingkasanAcuanDryRun;
use App\Support\RingkasanSiapkanHitung;
use App\Support\StatusSurel;
use App\Support\TriggerAppendOnlyAcuan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Laravel\Reverb\ReverbServiceProvider;

/*
|--------------------------------------------------------------------------
| Publik (tanpa auth)
|--------------------------------------------------------------------------
| Semuanya dibatesin per menit per IP — nahan brute force & spam.
*/

// Dipakai mobile buat mastiin sambungan ke API jalan.
Route::get('/health', fn (DirektoriPerusahaan $direktori, KesehatanLayanan $kesehatan) => response()->json([
    // `ok` hanya kalau blok `kesehatan` di bawah tidak menemukan masalah;
    // selain itu `degraded` (503 untuk db/penyimpanan). Pemantau uptime membaca
    // kode status DAN kata kunci `"status":"ok"`, jadi kata itu tidak boleh
    // muncul di tempat lain di respons ini. Lihat App\Support\KesehatanLayanan.
    'status' => $kesehatan->status(),
    'app' => config('app.name'),
    'time' => now()->utc()->toIso8601ZuluString(),

    // Setelan yang nggak bisa diperiksa dari luar tanpa login, padahal
    // pertanyaannya sering: "key-nya udah kebaca server belum?"
    //
    // Tanpa ini jawabannya cuma bisa didapat dengan membuka aplikasi, login
    // sebagai teknisi, dan menekan tombol cari — atau membuka dashboard
    // penyedia hosting. Dua-duanya butuh orang yang megang akunnya, dan itu
    // bikin pertanyaan sepele ("sudah nyampe belum?") jadi bolak-balik yang
    // panjang tiap kali setelannya diubah.
    //
    // Yang dilaporkan cuma ADA/TIDAK-nya, dan itu batas yang disengaja:
    //  - Nilainya sendiri nggak pernah ikut. Nggak juga panjangnya.
    //  - NOL request ke penyedia. `tersedia()` cuma membaca config, jadi
    //    endpoint publik ini nggak bisa dipakai orang buat menghabiskan kuota
    //    berbayar lab — itu yang bikin dia aman dibiarkan tanpa auth.
    //
    // `driver` & `bisa_ditagih` ditambah 2 Sep 2026, dan sebabnya nyata:
    // `disetel` SENDIRIAN nggak bisa menjawab pertanyaan yang paling mahal.
    // Dia `true` buat `osm` MAUPUN `auto` — yang pertama gratis, yang kedua
    // menembak Google duluan. Waktu bawaan direktori dipindah ke OSM, nilainya
    // sempat tertinggal di `auto` selama sehari dan nggak ada satu pun cara
    // memeriksanya dari luar; yang menemukan akhirnya tagihan Google Cloud,
    // bukan endpoint ini.
    //
    // Yang dilaporkan driver EFEKTIF, bukan isi `.env` apa adanya: `osmm` yang
    // salah ketik jatuh ke `osm`, dan yang membaca perlu tahu yang jalan yang
    // mana — bukan yang diketik. Lihat [PilihanDriver].
    //
    // Batasnya nggak berubah: nama driver itu STATUS, bukan rahasia. Key-nya
    // tetap nggak pernah ikut, dan tetap nol request ke penyedia.
    'direktori_perusahaan' => [
        'disetel' => $direktori->tersedia(),
        'driver' => PilihanDriver::sekarang(),
        'bisa_ditagih' => PilihanDriver::bisaDitagih(PilihanDriver::sekarang()),

        // Lapis direktori LOKAL, dilaporkan terpisah dari `driver`.
        //
        // Sengaja tidak dilebur ke `driver`: pertanyaan yang dijawab `driver`
        // itu "lab ini sedang ditagih atau nggak", dan lapis lokal nggak
        // mengubah jawabannya — dia nol jaringan, nol kuota. Meleburnya bikin
        // `bisa_ditagih` kehilangan artinya.
        //
        // Tapi dia WAJIB kelihatan, karena dia menjawab pertanyaan lain yang
        // sama seringnya: "kenapa PT ini ketemu di HP saya tapi nggak di HP
        // teman saya" — jawabannya hampir selalu impornya belum jalan di
        // container ini. Tanpa `baris`, satu-satunya cara memeriksanya masuk ke
        // database produksi.
        // Satu query, bukan `exists()` + `count()`. Endpoint ini publik tanpa
        // auth dan dibatasi per menit per IP — menggandakan kerja database di
        // jalur yang siapa pun boleh ketuk itu ongkos yang nggak dibeli
        // apa-apa, karena `aktif` bisa diturunkan dari angkanya.
        'lokal' => (fn (int $baris) => ['aktif' => $baris > 0, 'baris' => $baris])(
            // Lewat driver, BUKAN query model langsung: di sana kegagalan baca
            // ditelan jadi 0. Kalau health mengintip tabelnya sendiri,
            // pemasangan yang migrasinya belum jalan bikin endpoint ini
            // membalas 500 — endpoint yang justru dipakai buat mendiagnosis
            // kenapa pemasangannya belum benar.
            DirektoriLokalDb::jumlah(),
        ),
    ],

    // Empat pertanyaan yang selama ini cuma bisa dijawab dari dashboard
    // penyedia hosting — dan karena itu selalu jadi bolak-balik.
    //
    // Batasnya SAMA dengan `direktori_perusahaan` di atas: yang dilaporkan
    // status, bukan nilai. Nol request ke penyedia, nol rahasia, aman
    // dibiarkan tanpa auth.
    //
    // `versi` — commit yang BENERAN jalan di container ini. Sesudah deploy,
    // "udah naik belum?" cuma bisa dijawab dengan membuka dashboard Render dan
    // mencocokkan SHA-nya. Repo ini publik, jadi SHA-nya bukan rahasia; yang
    // dibeli: satu `curl` menjawab pertanyaan yang tadinya butuh akun.
    //
    // `arsip.awet` — false artinya berkas (PDF sertifikat, tanda tangan, kop)
    // tinggal di disk container yang KEHAPUS TIAP DEPLOY. PDF-nya masih bisa
    // dibangun ulang dari snapshot (lihat App\Services\BerkasPdfSertifikat),
    // tapi gambar tanda tangan & kop tidak punya sumber beku — sekali hilang,
    // hilang. Selama ini false, dan nggak ada yang bisa melihatnya dari luar.
    //
    // `seed_saat_boot` — true artinya seeder menulis ulang seluruh sesi contoh
    // TIAP container nyala. Dokumennya bilang "nyalain sekali pas deploy
    // pertama, terus matiin"; kalau tidak pernah dimatikan, tiap deploy
    // membayar ongkosnya lagi — menit yang diambil dari jendela health check
    // Render yang cuma 15 menit, dan itu tersangka utama deploy yang timeout.
    //
    // `bangun_ulang_saat_boot` — saudara kembar `seed_saat_boot`, dan sampai
    // sekarang cuma satu dari keduanya yang kelihatan dari luar. Sifatnya sama
    // persis: `sync: false`, disetel lewat dashboard, kerja berat tiap boot.
    // Yang berbeda cuma frekuensinya — dia dinyalakan tiap deploy yang
    // mengubah bentuk snapshot, jadi peluang lupa mematikannya jauh lebih
    // besar. Dokumennya menyuruh tiga langkah (nyalakan → baca deploy log →
    // balikin ke `false`), dan langkah ketiga yang paling gampang terlupa.
    // Lupanya senyap: tiap deploy berikutnya membangun ulang SELURUH
    // sertifikat yang sudah terbit lagi, memakan menit dari jendela health
    // check yang sama.
    //
    // Keempatnya dibaca lewat `config()`, BUKAN `env()` langsung — lihat
    // config/deploy.php buat alasannya. Singkatnya: entrypoint memanggil
    // `config:cache` sebelum server nyala, dan sesudah itu `env()` di luar
    // berkas config berhenti membaca `.env`.
    'deploy' => [
        // Lingkungan yang BENAR-BENAR jalan di container ini.
        //
        // Prasyarat M0-04 (staging terpisah), dan sengaja mendarat SEBELUM
        // service kedua dibuat — penjaganya harus ada sebelum yang dijaga.
        // Begitu ada dua service, ini satu-satunya cara membedakan staging dari
        // produksi DARI LUAR. Tanpa itu, service staging yang salah menunjuk
        // database produksi tidak memunculkan error apa pun; yang menemukannya
        // baru data yang telanjur salah tempat.
        //
        // Yang dilaporkan cuma NAMA lingkungannya — batas yang sama dengan tiga
        // blok tetangganya. `APP_KEY`, `APP_DEBUG`, dan sisa `config/app.php`
        // TIDAK pernah ikut, dan itu bukan kehati-hatian yang kebetulan:
        // endpoint ini publik tanpa auth, dan `APP_DEBUG` di sini justru memberi
        // tahu penyerang kapan halaman errornya bakal memuntahkan isi konfigurasi.
        //
        // Lewat `config()`, bukan `env()` — entrypoint memanggil `config:cache`
        // sebelum server nyala, dan sesudah itu `env()` di luar berkas config
        // berhenti membaca `.env`. Alasan lengkapnya di config/deploy.php.
        'lingkungan' => (string) config('app.env'),
        'versi' => config('deploy.versi'),
        'arsip' => ['awet' => config('filesystems.disks.arsip.driver') !== 'local'],
        'seed_saat_boot' => config('deploy.seed_saat_boot'),
        'bangun_ulang_saat_boot' => config('deploy.bangun_ulang_saat_boot'),
    ],

    // Hasil `acuan:impor-awal --dry-run` yang dijalankan entrypoint saat boot
    // (hanya-baca; paket gratis Render tanpa shell). Dibaca dari satu berkas
    // kecil — nol query database. Isinya status per paket, bukan data; berkas
    // hilang/rusak → `ada: false`. Lihat App\Support\RingkasanAcuanDryRun.
    'acuan_dry_run' => RingkasanAcuanDryRun::untukHealth(),

    // Cacah cache model hitung Studio (`studio:siapkan-hitung --hanya-usang` di boot): usang / siap / gagal.
    // Hanya angka, dari satu berkas kecil — tanpa nama workbook atau rahasia.
    'studio_hitung' => RingkasanSiapkanHitung::untukHealth(),

    // Cadangan database harian (`db:cadangkan`): status terakhir saja. Tidak
    // memengaruhi `status` di atas (cadangan telat tidak boleh membuat pemantau
    // uptime memadamkan layanan); `ok` false = telat > 30 jam atau belum pernah.
    // Tanpa sha, jalur, atau kunci.
    'cadangan' => StatusCadangan::untukHealth(),

    // Modul pelanggan — saklar yang paling mahal kalau nilainya berubah tanpa
    // ada yang tahu, dan sampai 19 Sep 2026 satu-satunya cara memeriksanya
    // membuka dashboard Render.
    //
    // ## Kenapa ini bukan kerapian
    //
    // `render.yaml` menulis `FITUR_PELANGGAN` dengan `value: "false"`, dan itu
    // GAMPANG disalahbaca sebagai kunci. Bukan: `value:` cuma berarti blueprint
    // menyinkronkan nilainya tiap kali dia dibaca — yaitu tiap deploy. Di
    // ANTARA dua deploy, nilainya bisa digeser dari dashboard dan langsung
    // berlaku; deploy berikutnya menimpanya balik tanpa satu pun peringatan.
    //
    // Dua arah, dua-duanya senyap:
    //  - dinyalakan buat uji coba lalu lupa -> `/api/pelanggan/v1` terbuka ke
    //    internet sampai deploy berikutnya, padahal modulnya belum lewat
    //    tinjauan keamanan M6-01;
    //  - dinyalakan waktu rilis M7 lalu ketimpa deploy -> modulnya mati
    //    diam-diam dan yang ketahuan cuma dari keluhan pengguna.
    //
    // Preseden persisnya `ARSIP_DRIVER`, 1 Sep 2026: digeser ke `s3` di
    // dashboard, deploy berikutnya menimpanya balik ke `local`, dan yang
    // menemukan justru satu huruf berubah di endpoint INI. Lihat render.yaml
    // §ARSIP_DRIVER.
    //
    // Batasnya sama dengan tiga blok di atas: yang dilaporkan STATUS, bukan
    // nilai. Nol rahasia — ini boolean fitur, bukan kredensial — dan nol
    // request ke mana pun. Dibaca lewat `config()`, bukan `env()`, karena
    // entrypoint memanggil `config:cache` sebelum server nyala.
    //
    // `maintenance` ikut karena sifatnya sama persis: disetel lewat dashboard,
    // mematikan sisi pelanggan sendirian tanpa menyentuh app internal, dan
    // nggak punya satu pun cara diperiksa dari luar.
    'pelanggan' => [
        'fitur' => (bool) config('pelanggan.fitur'),
        'maintenance' => (bool) config('pelanggan.maintenance'),
    ],

    // Realtime sync — pertanyaan yang selama ini nggak bisa dijawab dari luar
    // SAMA SEKALI, dan degradasinya senyap.
    //
    // `laravel/reverb` terpasang di `composer.json`, tapi `render.yaml` nggak
    // punya satu pun `BROADCAST_CONNECTION` atau `REVERB_*`. Jadi produksi
    // jatuh ke bawaan `log`: event broadcast ditulis ke berkas log dan nggak
    // pernah nyampe ke klien. Nggak ada error, nggak ada yang gagal — pengguna
    // cuma nggak pernah lihat pembaruan sampai dia menarik data manual.
    //
    // Itu bentuk kegagalan yang paling mahal dilacak: fiturnya ada di kode,
    // ada di dokumen, dan "kelihatan" terpasang. Satu-satunya cara memeriksanya
    // sebelum ini adalah masuk ke dashboard Render dan membaca env var-nya.
    //
    // Batasnya SAMA dengan dua blok di atas: yang dilaporkan status, bukan
    // nilai. Nama driver itu status; `REVERB_APP_SECRET` nggak pernah ikut,
    // nggak juga panjangnya. Nol request ke mana pun.
    //
    // Ini TIDAK menyalakan realtime-nya. Menyalakannya butuh jawaban
    // infrastruktur yang bukan urusan kode — apakah plan Render yang dipakai
    // sanggup menahan satu proses WebSocket panjang lagi di container yang
    // sama. Lihat `docs/pertanyaan-lab-audit-2026-09.md` T3. Yang dibeli blok
    // ini: keadaannya berhenti tak terlihat.
    'realtime' => (function (): array {
        $driver = (string) config('broadcasting.default');

        return [
            // Driver EFEKTIF, bukan isi `.env` apa adanya — alasan yang sama
            // dengan `direktori_perusahaan.driver` di atas.
            'driver' => $driver,

            // `log` dan `null` dua-duanya berarti "nggak nyampe klien". Yang
            // pertama nulis ke berkas log, yang kedua buang diam-diam.
            'nyala' => ! in_array($driver, ['log', 'null'], true),

            // Dipisah dari `nyala` karena dua-duanya bisa salah sendiri-sendiri:
            // driver `reverb` tanpa paketnya bikin `/api/broadcasting/auth`
            // gagal dengan `Class not found`, dan paket terpasang tanpa driver
            // itu keadaan hari ini.
            'paket_terpasang' => class_exists(ReverbServiceProvider::class),
        ];
    })(),

    // Kesiapan push FCM — pertanyaan "HP yang aplikasinya ketutup bakal dapat
    // notifikasi atau nggak" yang selama ini cuma terjawab dari dashboard Render
    // atau dari keluhan teknisi. Kegagalannya senyap: `AppServiceProvider` diam-
    // diam jatuh ke `PengirimPushMati` kalau salah satu setelan kurang, dan
    // notifikasi tetap masuk lonceng, jadi nggak ada yang kelihatan rusak.
    //
    // HANYA tiga boolean. Jalur berkas, `client_email`, `project_id`, dan materi
    // kunci TIDAK pernah ikut — di respons maupun di log — karena endpoint ini
    // publik tanpa auth dan berkas itu kunci server. Nol request ke Google;
    // yang dikerjakan satu `is_file` + satu pembacaan kecil dari disk lokal.
    //
    // Gagal baca (tak ada, izin, JSON rusak, bentuk salah) = false, tanpa
    // melempar: health yang dipakai buat mendiagnosis nggak boleh ikut 500
    // gara-gara setelan yang sedang didiagnosis.
    //
    // `is_file` dulu (bukan langsung `file_get_contents`) karena itu gerbang yang
    // SAMA dengan `AppServiceProvider` buat memilih pengirim asli, dan karena dia
    // menolak `http://`/`ftp://` — nilai `FCM_CREDENTIALS` nggak boleh bikin
    // endpoint publik ini membuka koneksi keluar.
    'push' => (function (): array {
        $projectId = config('services.fcm.project_id');
        $proyekTerisi = is_string($projectId) && trim($projectId) !== '';

        // Satu kata dari daftar TERTUTUP (`ok` atau salah satu alasan gagal) —
        // bukan pesan bebas, supaya tidak ada jalur/isi berkas yang ikut keluar
        // lewat endpoint publik ini. Boolean di bawah diturunkan darinya, jadi
        // keduanya tidak bisa berbeda cerita.
        $alasanKredensial = (function () use ($projectId): string {
            $jalur = config('services.fcm.credentials');

            if (! is_string($jalur) || trim($jalur) === '') {
                return 'env_kosong';
            }

            try {
                if (! is_file($jalur)) {
                    return 'berkas_tidak_ada';
                }

                // Service account Google ~2,4 KB; 64 KB cukup longgar dan menjaga
                // endpoint publik ini nggak membaca berkas besar yang salah tunjuk.
                $isi = @file_get_contents($jalur, false, null, 0, 65536);
            } catch (Throwable) {
                return 'berkas_tidak_terbaca';
            }

            if (! is_string($isi)) {
                return 'berkas_tidak_terbaca';
            }

            $berkas = json_decode($isi, true);

            if (! is_array($berkas)) {
                return 'bukan_json';
            }

            if (($berkas['type'] ?? null) !== 'service_account') {
                return 'bukan_service_account';
            }

            foreach (['client_email', 'private_key'] as $kunci) {
                if (! is_string($berkas[$kunci] ?? null) || trim($berkas[$kunci]) === '') {
                    return 'kunci_tidak_lengkap';
                }
            }

            // Berkas milik proyek Firebase lain mengirim ke URL proyek ini dan
            // ditolak 403 — "kredensial terbaca" tapi push tetap nggak jalan.
            return ! isset($berkas['project_id']) || $berkas['project_id'] === $projectId
                ? 'ok'
                : 'proyek_beda';
        })();
        $kredensialTerbaca = $alasanKredensial === 'ok';

        return [
            'siap' => $proyekTerisi && $kredensialTerbaca,
            'proyek_terisi' => $proyekTerisi,
            'kredensial_terbaca' => $kredensialTerbaca,
            // Aditif: kenapa `kredensial_terbaca` false. Hanya kata dari daftar
            // tertutup di atas (env_kosong, berkas_tidak_ada, berkas_tidak_terbaca,
            // bukan_json, bukan_service_account, kunci_tidak_lengkap, proyek_beda).
            'kredensial_alasan' => $alasanKredensial,
        ];
    })(),

    // Status sumber acuan dari config yang sudah dimuat (termasuk config:cache).
    // Hanya nama sumber; tidak membocorkan isi paket atau mengubah rollout.
    'data_acuan' => [
        'sumber' => (string) config('acuan.sumber'),
    ],

    // Lapis DATABASE append-only `paket_acuan_log` & `simulasi_acuan` (§54):
    // true hanya bila keempat trigger ada. MySQL ber-binlog tanpa SUPER /
    // `log_bin_trust_function_creators=1` menolak `CREATE TRIGGER` (1419) dan
    // migrasinya sengaja tidak gagal — tanpa ini celahnya senyap. Penjaga
    // model tetap jalan apa pun nilainya. Satu query, dicache 5 menit; galat
    // baca dijawab false. Pemasang ulang: `php artisan acuan:pasang-trigger`.
    //
    // Dibungkus try/catch karena pembacaan cache-nya di luar penjagaan: dengan
    // `CACHE_STORE=database` (produksi) database mati melempar dari sini dan
    // seluruh endpoint jadi 500 — padahal justru saat itu `kesehatan.db` harus
    // sempat menjawab 503 yang terkendali.
    'append_only_db' => (function (): bool {
        try {
            return TriggerAppendOnlyAcuan::terpasangTercache();
        } catch (Throwable) {
            return false;
        }
    })(),

    // Lapis APLIKASI append-only (trait `AppendOnly` + `AppendOnlyBuilder` pada
    // keempat model acuan/penetapan): true hanya bila semua model terjaga.
    // Ini yang menjaga di TiDB, yang tidak punya trigger — di sana
    // `append_only_db=false` WAJAR dan tidak memengaruhi `status`/`kesehatan`
    // (keduanya dihitung dari `KesehatanLayanan`, tanpa membaca trigger).
    'append_only_app' => PenjagaAppendOnlyApp::aktif(),

    // Versi PHP yang benar-benar jalan — supaya status tambalan keamanan PHP
    // (mis. CVE-2026-109618/109619, butuh >= 8.4.27) bisa dicek tanpa Shell.
    'php_versi' => PHP_VERSION,

    // Melaporkan konfigurasi PHP worker yang menjawab, bukan jaminan: tulis raw
    // memaksa -1 sendiri (AngkaFloatEksak); bagian lain tetap membaca setelan server.
    'json_float_shortest' => ini_get('serialize_precision') === '-1',

    // Kesehatan operasional: database, disk arsip, antrean, sertifikat
    // menggantung (paket OPS-KODE). Aditif — kunci di atas tidak berubah.
    // Hanya kata dari daftar tertutup dan angka; tidak ada nama tabel, jalur,
    // atau pesan galat. Lihat App\Support\KesehatanLayanan dan
    // config/kesehatan.php (ambang).
    'kesehatan' => $kesehatan->blok(),
    // Jalur pindai Gemini: hitungan hari ini + waktu terakhir, TANPA PII (4 Des 2026). Lihat JejakPindaiLembar.
    'pindai' => JejakPindaiLembar::ringkas(),
    // Mailer untuk lupa sandi lab & OTP pelanggan (5 Des 2026): nama transport + lengkap
    // tidaknya konfigurasi. Tanpa host/user/sandi/kunci. Lihat App\Support\StatusSurel.
    'surel' => StatusSurel::blok(),
], $kesehatan->kodeHttp()));

// Limiter-nya BERNAMA (didaftarin di AppServiceProvider), bukan `throttle:5,1`.
// Kalau pakai yang angka, semua endpoint publik berbagi satu jatah per IP —
// salah password beberapa kali bikin /forgot-password ikut kena 429.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

// TIDAK ADA `/register`. Keputusan pemilik 5 Des 2026 (menggantikan "Akun Lahir dari
// Undangan" 18 Sep): karyawan lab boleh mendaftar sendiri lewat `POST /daftar`, akunnya
// `pending` sampai admin/super admin menyetujui dan memilih perannya
// (`/akun-menunggu`). Lihat AGENTS.md §Akun Mandiri dan docs/perintah-frontend-akun-mandiri.md.
Route::post('/daftar', DaftarLabController::class)->middleware('throttle:daftar-lab');
Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-reset');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset');

// Versi aplikasi mobile terbaru. TANPA auth, dan itu disengaja: layar yang
// paling butuh tahu "aplikasimu ketinggalan" justru layar LOGIN — dikunci
// token, teknisi yang aplikasinya terlalu lama nggak akan pernah lihat
// pemberitahuannya. Lihat docblock controllernya.
Route::get('/app/versi-terbaru', VersiAplikasiController::class)
    ->middleware('throttle:versi-aplikasi');

// Verifikasi QR sertifikat — buat orang luar, tanpa auth (versi JSON-nya;
// versi halaman webnya ada di routes/web.php).
Route::get('/verify/{qr_token}', [VerificationController::class, 'show'])->middleware('throttle:verifikasi-json');

// Simulasi produksi (keputusan pemilik 5 Des 2026). MATI bawaan: tanpa
// `SIMULASI_TOKEN` atau dengan header `X-Simulasi-Token` yang salah, ketiganya 404.
// Data palsu di organisasi `SIMULASI` saja. Lihat PintuSimulasi & SimulasiController.
Route::prefix('simulasi')->middleware([PintuSimulasi::class, 'throttle:simulasi'])->group(function () {
    Route::get('/status', [SimulasiController::class, 'status']);
    Route::post('/siapkan', [SimulasiController::class, 'siapkan']);
    Route::post('/bersihkan', [SimulasiController::class, 'bersihkan']);
});

// Kerja bareng (15 Des 2026): admin, teknisi, dan super admin. Rute lain tetap super admin.
Route::middleware(['auth:sanctum', 'studio:bersama'])->prefix('studio')->group(function () {
    Route::get('/me', [StudioSesiController::class, 'me']);
    // Ganti sandi akun Studio sendiri (9 Des 2026): `AuthController::gantiSandi` +
    // `GantiSandiSendiriRequest` yang SAMA dengan `/api/me/ganti-sandi` (aturan sandi,
    // `sandi_lama_salah`, token lain dicabut, audit lewat `Diaudit`). Ember sendiri.
    Route::post('/me/ganti-sandi', [AuthController::class, 'gantiSandi'])
        ->middleware('throttle:studio-ganti-sandi');
    Route::post('/logout', [StudioSesiController::class, 'keluar']);

    Route::prefix('workbook')->middleware('throttle:studio-baca')->group(function () {
        Route::get('/', [WorkbookController::class, 'index']);
        Route::get('/{workbook}', [WorkbookController::class, 'show']);
        // K-49-13: semua versi (aktif + riwayat) di jenis workbook ini — baca saja.
        Route::get('/{workbook}/riwayat', [WorkbookController::class, 'riwayat']);
        Route::get('/{workbook}/lembar/{lembarWorkbook}', [WorkbookController::class, 'lembar']);
        // Tahap C: byte gambar lembar (PNG/JPEG; lain → 415).
        Route::get('/{workbook}/gambar/{gambar}', [WorkbookController::class, 'gambar']);
    });

    // Berkas Excel ASLI master (byte-persis) untuk penambal sel di Studio. Berkasnya
    // berat → ember `studio-impor`, bukan `studio-baca`. Didaftarkan di luar grup
    // `workbook` di atas supaya tidak ikut jatah baca.
    Route::get('/workbook/{workbook}/berkas', [WorkbookController::class, 'berkas'])
        ->middleware('throttle:studio-impor');
    // Sama, tapi berkas bersandi pemilik didekripsi di server: sandi lewat badan POST
    // (bukan URL, supaya tidak masuk log akses). Jatah `studio-impor` yang sama.
    Route::post('/workbook/{workbook}/berkas', [WorkbookController::class, 'berkasDekripsi'])
        ->middleware('throttle:studio-impor');

    // Satu draf bersama per workbook: sel yang diubah + siapa sedang di mana.
    Route::post('/workbook/{workbook}/bareng', [StudioBarengController::class, 'sinkron'])
        ->middleware('throttle:studio-bareng');
    // Menutup draf sesudah disahkan atau dibuang: super admin saja (dicek di controller).
    Route::delete('/workbook/{workbook}/bareng', [StudioBarengController::class, 'selesai'])
        ->middleware('throttle:studio-kelola-tulis');
});

/*
|--------------------------------------------------------------------------
| Sidik Studio — semua super admin AKTIF (K-50-12, diubah 9 Des 2026)
|--------------------------------------------------------------------------
|
| Studio dipakai SEMUA `super_admin` aktif sebuah lab (keputusan pemilik 9 Des 2026;
| `STUDIO_AKUN` tidak lagi dibaca). Login lewat `POST /login` dengan
| `X-Klien: sidik-studio` menerbitkan token ber-ability `studio` hanya untuk akun itu;
| gerbang `studio` (`PastikanAkunStudio`) menuntut token itu DAN pemilik token
| `super_admin` aktif di tiap request. Hak penuh: semua izin `workbook.*`,
| sel terkunci boleh disunting. Karena itu rute-rute ini TIDAK memakai
| `aplikasi:internal`/`role:` — token lab (`internal`, wildcard, sesi panel) dan
| akun lab non-super-admin dijawab 403, dan sebaliknya token `studio`
| ditolak `aplikasi:internal` di semua rute lab. (Satu-satunya `role:` di grup
| ini: blok `equipments`, `role:super_admin` — lihat komentarnya.) Klien Studio memakai
| `/studio/me` dan `/studio/logout` sebagai ganti `/me`, `/me/permissions`,
| dan `/logout`.
|
| Workbook lab lain tetap 404 (`PenjagaOrganisasi`): hak penuh bukan lintas lab.
| Dijaga `StudioBanyakAkunTest`, `StudioImporApiTest`, dan sapuan rute.
|
*/
Route::middleware(['auth:sanctum', 'studio'])->prefix('studio')->group(function () {

    // Unggah master (Render tanpa shell). Didaftarkan SEBELUM `/{workbook}`
    // supaya "impor" tidak terbaca sebagai id. Dua ember jatah: `studio-impor`
    // (per menit) — berkasnya berat, jadi jauh lebih kecil dari baca.
    Route::post('/workbook/impor', ImporWorkbookController::class)
        ->middleware('throttle:studio-impor');

    // Gerbang menu "Master Excel" (16 Des 2026): sandi AKUN pelaku diverifikasi ulang tiap
    // menu dibuka. Ember sendiri 5/menit per akun. Super admin saja.
    Route::post('/kunci-master-excel', KunciMasterExcelController::class)
        ->middleware(['role:super_admin', 'throttle:studio-kunci-master']);
    // Buka berkas Excel bersandi untuk browser: didekripsi di server, byte polos dikembalikan,
    // tidak ada yang disimpan. Super admin saja; sandi berkas dipakai sekali.
    Route::post('/excel/buka-terkunci', BukaExcelTerkunciController::class)
        ->middleware(['role:super_admin', 'throttle:studio-buka-terkunci']);

    // "Workbook Alat", mode Asli Excel (izin `workbook.lihat`). Workbook lab
    // lain dan lembar yang bukan milik workbook di URL → 404 di controller.
    // Parameter lembar sengaja `{lembarWorkbook}`, bukan `{lembar}`: nama itu
    // sudah dipakai data-acuan untuk KODE skema (string), dan sapuan rute
    // mengisi parameter per nama.
    // Unduh PDF sertifikat untuk layar "Uji alur" Studio (10 Des 2026). Rute
    // `/api/certificates/{id}/download` menolak token Studio (`bukan_aplikasi_ini`),
    // jadi Studio memakai pintu sendiri yang memanggil `CertificateController::download`
    // yang SAMA (penjaga organisasi + status + bangun-ulang PDF identik). Baca saja.
    Route::get('/sertifikat/{certificate}/unduh', [CertificateController::class, 'download'])
        ->middleware(['role:super_admin', 'throttle:studio-baca']);

    // Lembar Hitung fase bayangan: adu workbook master ke profil PHP satu sesi. Baca saja.
    Route::get('/bayangan-lembar/{calibration}', BayanganLembarController::class)
        ->middleware(['role:super_admin', 'throttle:studio-baca']);

    // Aktivasi Lembar Hitung dari Studio (Render tanpa shell; padanan `studio:aktifkan-lembar`).
    // Bawaan dry-run; `jalankan: true` menulis. Lab pemanggil saja, tanpa pengesah kedua (15 Des 2026).
    Route::post('/aktifkan-lembar', AktifkanLembarController::class)
        ->middleware(['role:super_admin', 'throttle:studio-aktifkan-lembar']);

    // Satu jenis alat = satu workbook UTAMA (11 Des 2026). Tulis: ember jatah
    // `studio-kelola-tulis`, `alasan` wajib, jejak audit lewat model.
    Route::post('/workbook/{workbook}/utama', [WorkbookController::class, 'jadikanUtama'])
        ->middleware('throttle:studio-kelola-tulis');

    // Tahap C: hitung ulang "bagaimana jika" (stateless; tidak menulis data lab).
    Route::post('/workbook/{workbook}/hitung', HitungWorkbookController::class)
        ->middleware('throttle:studio-hitung');

    // Studio Tahap 1 (25 Nov 2026): keputusan metode Lembar Centang ditetapkan dari
    // Studio, bukan PR kode. Registri parameter GLOBAL (satu lab), jadi tak ada
    // `organization_id` di sini. Tiga rute POST memakai ember jatah tulis sendiri
    // (`studio-parameter-tulis`); yang menentukan angka hanya penetapan `disetujui`.
    // `{penetapan}` sengaja angka biasa (bukan route-model-binding): 404 seragam
    // datang dari controller/handler, bukan dari binding yang bisa membocorkan beda
    // "tidak ada" lawan "bukan milikmu".
    Route::prefix('parameter-metode')->group(function () {
        Route::get('/', [ParameterMetodeController::class, 'index'])
            ->middleware('throttle:studio-baca');

        Route::middleware('throttle:studio-parameter-tulis')->group(function () {
            // Tanpa `where()` pada `{kunci}`: kunci tak dikenal dijawab 404 oleh controller,
            // dan gerbang `studio` harus jalan lebih dulu (403) untuk kunci apa pun.
            Route::post('/{kunci}/penetapan', [ParameterMetodeController::class, 'catat']);
            Route::post('/penetapan/{penetapan}/setujui', [ParameterMetodeController::class, 'setujui'])
                ->where('penetapan', '[0-9]{1,18}');
            Route::post('/penetapan/{penetapan}/tarik', [ParameterMetodeController::class, 'tarik'])
                ->where('penetapan', '[0-9]{1,18}');
        });
    });

    // Studio mengelola ALAT (26 Nov 2026) — daftar, detail, tambah, ubah, hapus-lunak.
    // Rute lab `/api/equipments` tetap ber-`aplikasi:internal` dan menolak token
    // `studio` (403 `bukan_aplikasi_ini`); itu TIDAK dilonggarkan. Jalur ini rute
    // BARU di grup Studio, memakai ulang controller + `EquipmentRequest` lab, jadi
    // aturan validasi, penyaring `organization_id`, 404 lintas-lab (`PenjagaOrganisasi`),
    // soft delete, dan jejak `audit_logs` (trait `Diaudit`) sama persis dengan Lab.
    //
    // Gerbang tambahan HANYA di blok ini: `role:super_admin`. `studio` (di atas)
    // menerima akun lab berperan apa pun; alat dibatasi super admin. Urutan
    // prioritas middleware menaruh `studio` lalu `role:` DI DEPAN route-model-
    // binding, jadi peran lain mendapat 403 seragam untuk ID ada/tidak ada.
    // Tulis memakai ember jatah sendiri (`studio-alat-tulis`); rute tulis alat di
    // Lab tidak ber-throttle, tetapi Studio token-nya satu akun dan kliennya
    // bisa mengimpor massal.
    Route::prefix('equipments')->middleware('role:super_admin')->group(function () {
        Route::get('/', [EquipmentController::class, 'index'])
            ->middleware('throttle:studio-baca');
        Route::get('/{equipment}', [EquipmentController::class, 'show'])
            ->middleware('throttle:studio-baca');

        Route::middleware('throttle:studio-alat-tulis')->group(function () {
            Route::post('/', [EquipmentController::class, 'store']);
            // `sometimes` di `EquipmentRequest`: PATCH parsial didukung, PUT idem.
            Route::match(['put', 'patch'], '/{equipment}', [EquipmentController::class, 'update']);
            // Soft delete (`Equipment` memakai `SoftDeletes`): baris tetap ada.
            Route::delete('/{equipment}', [EquipmentController::class, 'destroy']);
        });
    });

    // Studio P1 pengelolaan (6 Des 2026) — pengganti panel Filament untuk pengguna,
    // akun menunggu, pelanggan, dan kemampuan (CMC). Pola SAMA dengan `equipments`
    // di atas: rute lab (`aplikasi:internal`) tetap menolak token `studio`
    // (403 `bukan_aplikasi_ini`) dan TIDAK dilonggarkan; ini rute BARU yang
    // memakai ulang controller + request lab, jadi validasi, penyaring
    // `organization_id`, 404 lintas-lab, pemisahan wewenang, dan jejak audit
    // sama persis. Gerbang: `studio` (di atas) + `role:super_admin` — keduanya
    // jalan SEBELUM route-model-binding, jadi ID ada/tidak ada sama-sama 403 untuk
    // peran lain. Aksi tercatat sebagai `super_admin` (peran akun yang login).
    // Tulis memakai ember jatah sendiri (`studio-kelola-tulis`); rute tulis yang
    // sudah punya jatah di Lab memakai jatah yang sama itu juga.
    // Kontrak: docs/perintah-frontend-studio-pengguna.md.
    Route::middleware('role:super_admin')->group(function () {
        // Angka lencana Beranda dalam satu request (cache 30 dtk per organisasi); pengganti 9 GET paralel.
        Route::get('/ringkasan', RingkasanStudioController::class)
            ->middleware('throttle:studio-baca');

        // Pengguna lab. `storeStudio` membuat akun semua peran lab (admin/teknisi/viewer; keputusan 9 Des).
        // Aturan Lab (`POST /api/users`) tetap admin saja.
        Route::prefix('users')->group(function () {
            Route::get('/', [UserController::class, 'index'])
                ->middleware('throttle:studio-baca');

            Route::post('/', [UserController::class, 'storeStudio'])
                ->middleware(['throttle:akun-lab-buat', 'throttle:studio-kelola-tulis']);
            Route::put('/{user}', [UserController::class, 'update'])
                ->middleware('throttle:studio-kelola-tulis');
            Route::post('/{user}/nonaktifkan', [UserController::class, 'nonaktifkan'])
                ->middleware(['throttle:akun-lab-status', 'throttle:studio-kelola-tulis']);
            Route::post('/{user}/aktifkan', [UserController::class, 'aktifkan'])
                ->middleware(['throttle:akun-lab-status', 'throttle:studio-kelola-tulis']);
            Route::post('/{user}/approve', [UserController::class, 'approve'])
                ->middleware('throttle:studio-kelola-tulis');
            Route::post('/{user}/reject', [UserController::class, 'reject'])
                ->middleware('throttle:studio-kelola-tulis');
            Route::post('/{user}/reset-password', [UserController::class, 'resetPassword'])
                ->middleware('throttle:studio-kelola-tulis');
        });

        // Akun mandiri yang menunggu persetujuan (lab + pelanggan).
        // DUA PINTU, SENGAJA: `/api/akun-menunggu` (grup lab, `aplikasi:internal,studio` +
        // `role:admin`) menerima token Studio sejak #339 dan dibiarkan; jalur `/studio/akun-menunggu`
        // ini lebih sempit (super_admin saja) dan yang dipakai klien Studio. Kontrak yang sama.
        Route::prefix('akun-menunggu')->group(function () {
            Route::get('/', [AkunMenungguController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::post('/{user}/setujui', [AkunMenungguController::class, 'setujui'])
                ->middleware('throttle:akun-menunggu-putus');
            Route::post('/{user}/tolak', [AkunMenungguController::class, 'tolak'])
                ->middleware('throttle:akun-menunggu-putus');
        });

        // Pengajuan akun pelanggan (alur lama).
        Route::prefix('admin/pengajuan-akun')->group(function () {
            Route::get('/', [PengajuanAkunController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::post('/{pengajuan}/setujui', [PengajuanAkunController::class, 'setujui'])
                ->middleware('throttle:pelanggan-putus-pengajuan');
            Route::post('/{pengajuan}/tolak', [PengajuanAkunController::class, 'tolak'])
                ->middleware('throttle:pelanggan-putus-pengajuan');
        });

        // Pelanggan (PT). Hapus = hapus-lunak; ditolak 422 bila masih punya alat (aturan Lab).
        Route::prefix('customers')->group(function () {
            Route::get('/', [CustomerController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::get('/{customer}', [CustomerController::class, 'show'])
                ->middleware('throttle:studio-baca');

            Route::middleware('throttle:studio-kelola-tulis')->group(function () {
                Route::post('/', [CustomerController::class, 'store']);
                Route::put('/{customer}', [CustomerController::class, 'update']);
                Route::delete('/{customer}', [CustomerController::class, 'destroy']);
                // `{id}` bukan model binding: binding tidak melihat baris terhapus.
                Route::post('/{id}/pulihkan', [PemulihanDataController::class, 'pulihkan'])
                    ->whereNumber('id')
                    ->defaults('entitas', 'customers');
            });
        });

        // Standar acuan lab (alat standar, sertifikat, kedaluwarsa). Hapus = hapus-lunak:
        // sesi lama tetap menunjuk standar ini (ketertelusuran), dan sertifikat terbit
        // tidak berubah walau angkanya disunting (aturan Lab di `StandardController`).
        Route::prefix('standards')->group(function () {
            Route::get('/', [StandardController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::get('/{standard}', [StandardController::class, 'show'])
                ->middleware('throttle:studio-baca');

            Route::middleware('throttle:studio-kelola-tulis')->group(function () {
                Route::post('/', [StandardController::class, 'store']);
                Route::put('/{standard}', [StandardController::class, 'update']);
                Route::delete('/{standard}', [StandardController::class, 'destroy']);
                // Ganti standar (11 Des 2026): baris baru + semua tautan alat pindah + yang lama
                // dipensiunkan; riwayat sesi/sertifikat tetap menunjuk yang lama.
                Route::post('/{standard}/ganti', [StudioStandarGantiController::class, 'ganti']);
                // `{id}` bukan model binding: binding tidak melihat baris terhapus.
                Route::post('/{id}/pulihkan', [PemulihanDataController::class, 'pulihkan'])
                    ->whereNumber('id')
                    ->defaults('entitas', 'standards');
            });
        });

        // Kemampuan kalibrasi (CMC) — lapis 1 AGENTS.md §Olah data. Struktur
        // perhitungan tidak disentuh; sertifikat terbit tidak berubah.
        Route::prefix('kemampuan')->group(function () {
            Route::get('/', [StudioKemampuanController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::get('/{capability}', [StudioKemampuanController::class, 'show'])
                ->middleware('throttle:studio-baca');

            Route::middleware('throttle:studio-kemampuan-tulis')->group(function () {
                Route::post('/', [StudioKemampuanController::class, 'store']);
                Route::put('/{capability}', [StudioKemampuanController::class, 'update']);
                Route::delete('/{capability}', [StudioKemampuanController::class, 'destroy']);
            });
        });

        // Sunting sel Data Acuan (7 Des 2026) — lapis 1 AGENTS.md §Olah data. Membuat
        // draf dan menyunting selnya. Alur ajukan/simulasi/tolak/aktifkan (9 Des 2026)
        // memakai `DataAcuanAlurController` yang SAMA dengan rute lab (satu pintu):
        // `AlurVersiAcuan`, sandi konfirmasi, dan jejak `paket_acuan_log` berlaku persis sama.
        // Sejak 15 Des 2026 (keputusan pemilik) BR-08 (`pengesah_ikut_menyunting`), syarat
        // simulasi, dan butir pengakuan DICABUT: satu akun menyimpan = aktif; simulasi hanya info.
        // BACA lewat `/api/data-acuan/*` yang sudah menerima token Studio.
        // Kontrak: docs/perintah-frontend-studio-acuan.md.
        Route::prefix('data-acuan')->group(function () {
            Route::get('/versi/{versi}/hash', [StudioAcuanSuntingController::class, 'hash'])
                ->middleware('throttle:studio-baca');

            // Simpan langsung (keputusan pemilik 9 Des 2026, dilonggarkan 15 Des 2026): simpan = berlaku
            // SEKARANG oleh satu orang; simulasi (`POST versi/{v}/simulasi`) hanya info. Rute `aktifkan`
            // di bawah tetap untuk baris lama `diajukan`.
            // Kontrak: docs/perintah-frontend-studio-standar-alat.md.
            Route::post('/versi/{versi}/simpan-langsung', [StudioAcuanSuntingController::class, 'simpanLangsung'])
                ->middleware('throttle:data-acuan-tulis');

            // "Kembalikan ke setelan awal": draf dari isi target -> simulasi -> simpan langsung, satu langkah.
            // Berat seperti simulasi, jadi ember `studio-acuan-simulasi`.
            Route::post('/paket/{kode}/pulihkan', [StudioAcuanSuntingController::class, 'pulihkan'])
                ->middleware('throttle:studio-acuan-simulasi');

            Route::middleware('throttle:studio-acuan-tulis')->group(function () {
                Route::post('/paket/{kode}/draf', [StudioAcuanSuntingController::class, 'buatDraf']);
                Route::put('/versi/{versi}/sel', [StudioAcuanSuntingController::class, 'sunting']);
                Route::delete('/versi/{versi}', [StudioAcuanSuntingController::class, 'buang']);
            });

            Route::post('/versi/{versi}/ajukan', [DataAcuanAlurController::class, 'ajukan'])
                ->middleware('throttle:studio-acuan-alur');
            Route::post('/versi/{versi}/simulasi', [DataAcuanAlurController::class, 'simulasikan'])
                ->middleware('throttle:studio-acuan-simulasi');
            Route::post('/versi/{versi}/tolak', [DataAcuanAlurController::class, 'tolak'])
                ->middleware('throttle:studio-acuan-alur');
            Route::post('/versi/{versi}/aktifkan', [DataAcuanAlurController::class, 'sahkan'])
                ->middleware('throttle:studio-acuan-alur');
        });

        // Studio "Lembar kerja alat" (16 Des 2026): lembar seperti di HP, teks tampilannya bisa diubah
        // (judul, label, satuan-tampilan, jumlah ulangan bila profil mengizinkan). Simpan = berlaku langsung
        // untuk sesi baru; versi lama tetap (riwayat). Kontrak: docs/kontrak-api.md.
        Route::prefix('lembar-kerja')->group(function () {
            $profil = StudioLembarKerjaController::POLA_PROFIL;

            Route::get('/', [StudioLembarKerjaController::class, 'index'])->middleware('throttle:studio-baca');
            Route::get('/{profil}', [StudioLembarKerjaController::class, 'show'])->where('profil', $profil)->middleware('throttle:studio-baca');
            Route::get('/{profil}/riwayat', [StudioLembarKerjaController::class, 'riwayat'])->where('profil', $profil)->middleware('throttle:studio-baca');
            Route::put('/{profil}', [StudioLembarKerjaController::class, 'simpan'])->where('profil', $profil)->middleware('throttle:studio-lembar-tulis');
            Route::post('/{profil}/kembalikan', [StudioLembarKerjaController::class, 'kembalikan'])->where('profil', $profil)->middleware('throttle:studio-lembar-tulis');
        });

        // Studio Formulir (11 Des 2026): revisi lembar kerja asli (peta + draf) sebagai versi di tabel
        // versi acuan (`jenis = bentuk`), tanpa update aplikasi. Alur draf -> ajukan -> simulasi ->
        // aktifkan satu orang (jalur keputusan pemilik 9 Des); versi lama tetap terbaca lewat stempel.
        // Kontrak: docs/perintah-frontend-studio-formulir.md.
        Route::prefix('formulir')->group(function () {
            $dasar = StudioFormulirController::polaDasar();

            Route::get('/', [StudioFormulirController::class, 'index'])->middleware('throttle:studio-baca');
            Route::get('/versi/{versiFormulir}', [StudioFormulirController::class, 'versi'])->middleware('throttle:studio-baca');
            Route::get('/versi/{versiFormulir}/riwayat', [StudioFormulirController::class, 'riwayat'])->middleware('throttle:studio-baca');
            Route::get('/{dasar}', [StudioFormulirController::class, 'show'])->where('dasar', $dasar)->middleware('throttle:studio-baca');

            Route::middleware('throttle:studio-acuan-tulis')->group(function () use ($dasar) {
                Route::post('/revisi-baru', [StudioFormulirController::class, 'revisiBaru']);
                Route::post('/{dasar}/draf', [StudioFormulirController::class, 'buatDraf'])->where('dasar', $dasar);
                Route::post('/versi/{versiFormulir}/validasi', [StudioFormulirController::class, 'validasi']);
                Route::put('/versi/{versiFormulir}/isi', [StudioFormulirController::class, 'ganti']);
                Route::put('/versi/{versiFormulir}/jalur', [StudioFormulirController::class, 'jalur']);
            });

            Route::middleware('throttle:studio-acuan-alur')->group(function () {
                Route::post('/versi/{versiFormulir}/ajukan', [StudioFormulirController::class, 'ajukan']);
                Route::post('/versi/{versiFormulir}/tolak', [StudioFormulirController::class, 'tolak']);
                Route::post('/versi/{versiFormulir}/tarik', [StudioFormulirController::class, 'tarik']);
                Route::post('/versi/{versiFormulir}/aktifkan', [StudioFormulirController::class, 'aktifkan']);
            });
            Route::post('/versi/{versiFormulir}/simulasi', [StudioFormulirController::class, 'simulasi'])
                ->middleware('throttle:studio-acuan-simulasi');
        });

        // Standar acuan per alat sebagai data (9 Des 2026), N:N standar ↔ profil alat.
        // Berlaku langsung untuk lembar baru; sesi/sertifikat lama tidak berubah.
        // Kontrak: docs/perintah-frontend-studio-standar-alat.md.
        Route::prefix('alat-standar')->group(function () {
            Route::get('/', [StudioAlatStandarController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::get('/{kode}', [StudioAlatStandarController::class, 'show'])
                ->middleware('throttle:studio-baca');
            Route::put('/{kode}/standar', [StudioAlatStandarController::class, 'tetapkan'])
                ->middleware('throttle:studio-standar-alat-tulis');
        });

        // Uji alur penuh per profil alat (10 Des 2026): data uji di PT "DATA UJI" lab pemanggil,
        // lembar kerja sampai PDF sertifikat `UJI/<profil>/001`. Aksi berat (render PDF) → ember
        // jatah sendiri yang ketat. Kontrak: docs/perintah-frontend-studio-uji-alur.md.
        Route::prefix('uji')->group(function () {
            Route::get('/alur', [StudioUjiAlurController::class, 'laporan'])
                ->middleware('throttle:studio-baca');
            Route::post('/alur', [StudioUjiAlurController::class, 'jalankan'])
                ->middleware('throttle:studio-uji-alur');
            Route::delete('/alur', [StudioUjiAlurController::class, 'bersihkan'])
                ->middleware('throttle:studio-uji-alur');
        });

        // Sesi & sertifikat dari Studio (11 Des 2026, keputusan pemilik: semua bisa disunting dari
        // Studio). Rute BARU yang memakai ulang controller + request + service Lab (`CalibrationController`,
        // `CertificateController`), jadi koreksi pembacaan (alasan_koreksi wajib, lama -> baru di
        // `audit_logs`, `input_asli`), hitung ulang, approve (pemisahan wewenang, Order Number, nomor
        // sertifikat, validator), revisi, batalkan, tarik (alasan + sandi) dan terbit ulang sama persis.
        // Satu-satunya beda dengan Lab: gerbangnya `studio` + `role:super_admin`, dan token Studio tetap
        // ditolak di rute Lab. Tidak ada rumus yang disentuh. Penjaga organisasi (404 lintas lab) ada di
        // controller yang sama. `{calibration}`/`{certificate}` memakai nama parameter controller Lab.
        Route::prefix('sesi')->group(function () {
            Route::get('/', [CalibrationController::class, 'index'])
                ->middleware('throttle:studio-baca');

            // Dua segmen sesudah `sesi/`, jadi tidak pernah tertangkap `{calibration}`.
            Route::put('/autoclave/{calibration}', [CalibrationController::class, 'perbaruiAutoclave'])
                ->middleware('throttle:studio-kelola-tulis');

            Route::middleware('throttle:studio-baca')->group(function () {
                Route::get('/{calibration}', [CalibrationController::class, 'show']);
                Route::get('/{calibration}/validasi', [CalibrationController::class, 'validasi']);
                Route::get('/{calibration}/bandingkan', [CalibrationController::class, 'bandingkan']);
                Route::get('/{calibration}/riwayat-persetujuan', [CalibrationController::class, 'riwayatPersetujuan']);
                Route::get('/{calibration}/perhitungan', [CalibrationController::class, 'perhitungan']);
                Route::get('/{calibration}/payload', [StudioPayloadSesiController::class, 'tampil']);
            });

            Route::middleware('throttle:studio-kelola-tulis')->group(function () {
                Route::put('/{calibration}', [CalibrationController::class, 'update']);
                Route::put('/{calibration}/payload', [StudioPayloadSesiController::class, 'perbarui']);
                Route::patch('/{calibration}/admin', [CalibrationController::class, 'updateAdminFields']);
                Route::post('/{calibration}/measurements/verify', [CalibrationController::class, 'verifyMeasurements']);
                Route::post('/{calibration}/approve', [CalibrationController::class, 'approve']);
            });
        });

        Route::prefix('sertifikat')->group(function () {
            Route::get('/', [CertificateController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::get('/{certificate}', [CertificateController::class, 'show'])
                ->middleware('throttle:studio-baca');

            Route::get('/{certificate}/edit', [StudioSertifikatController::class, 'formEdit'])
                ->middleware('throttle:studio-baca');

            Route::middleware('throttle:studio-kelola-tulis')->group(function () {
                Route::post('/{certificate}/revisi', [CertificateController::class, 'revisi']);
                Route::post('/{certificate}/batalkan', [CertificateController::class, 'batalkan']);
                Route::post('/{certificate}/tarik', [CertificateController::class, 'tarik']);
                Route::post('/{certificate}/retry', [CertificateController::class, 'retry']);
                Route::post('/{certificate}/edit', [StudioSertifikatController::class, 'sunting']);
                Route::post('/{certificate}/nomor', [StudioSertifikatController::class, 'ubahNomor']);
                Route::post('/{certificate}/cetak-ulang', [StudioSertifikatController::class, 'cetakUlang']);
            });
        });

        // Editor data generik (11 Des 2026): tabel di `config/studio_data.php` saja, kolom
        // di daftar saja, hapus-lunak + alasan, audit, `konfigurasi_versi` naik sendiri.
        // Param `tabelData`/`barisData`: lihat catatan di SapuRuteIsolasiOrganisasiTest.
        Route::prefix('data')->group(function () {
            Route::get('/', [StudioDataController::class, 'daftar'])
                ->middleware('throttle:studio-baca');
            Route::get('/{tabelData}', [StudioDataController::class, 'index'])
                ->middleware('throttle:studio-baca');
            Route::get('/{tabelData}/{barisData}', [StudioDataController::class, 'show'])
                ->whereNumber('barisData')
                ->middleware('throttle:studio-baca');
            Route::middleware('throttle:studio-kelola-tulis')->group(function () {
                Route::post('/{tabelData}', [StudioDataController::class, 'store']);
                Route::patch('/{tabelData}/{barisData}', [StudioDataController::class, 'update'])
                    ->whereNumber('barisData');
                Route::delete('/{tabelData}/{barisData}', [StudioDataController::class, 'destroy'])
                    ->whereNumber('barisData');
            });
        });

        // Profil/pengaturan organisasi (9 Des 2026): `OrganizationController` lab dipakai
        // apa adanya (validasi, patch `settings` per kunci, audit `Diaudit`). Selalu lab
        // pemilik token. Kontrak: docs/perintah-frontend-studio-organisasi.md.
        Route::prefix('organisasi')->group(function () {
            Route::get('/', [OrganizationController::class, 'show'])
                ->middleware('throttle:studio-baca');
            Route::middleware('throttle:studio-kelola-tulis')->group(function () {
                Route::put('/', [OrganizationController::class, 'update']);
                Route::post('/logo', [OrganizationController::class, 'uploadLogo']);
                Route::delete('/logo', [OrganizationController::class, 'deleteLogo']);
            });
        });

        // Saklar fitur lab (7 Des 2026): controller lab dipakai ulang apa adanya
        // (`OrganizationFiturController`). Tanpa parameter organisasi: yang dibaca/diubah
        // SELALU lab pemilik token. PUT menetapkan daftar fitur yang MATI (menggantikan
        // seluruhnya) + alasan, dan menulis audit seperti rute lab.
        // Kontrak: docs/perintah-frontend-studio-fitur.md.
        Route::prefix('fitur')->group(function () {
            Route::get('/', [OrganizationFiturController::class, 'show'])
                ->middleware('throttle:studio-baca');
            Route::put('/', [OrganizationFiturController::class, 'update'])
                ->middleware(['throttle:fitur-saklar', 'throttle:studio-kelola-tulis']);
        });

        // Rumus kalibrasi berversi (11 Des 2026): `FormulaController` lab dipakai ulang;
        // versi baru draf, atau langsung aktif bila `langsung_aktif=true` (15 Des 2026, tanpa orang kedua); rollback = salin jadi draf.
        // Semua aksi tulis wajib `alasan` dan menulis audit `rumus_diubah`.
        Route::prefix('rumus')->group(function () {
            Route::get('/', [StudioRumusController::class, 'index'])->middleware('throttle:studio-baca');
            Route::get('/{formula}/versi', [StudioRumusController::class, 'versions'])->middleware('throttle:studio-baca');
            Route::middleware('throttle:studio-rumus-tulis')->group(function () {
                Route::post('/{formula}/versi', [StudioRumusController::class, 'store']);
                Route::patch('/versi/{formulaVersion}', [StudioRumusController::class, 'update']);
                Route::post('/versi/{formulaVersion}/simulasi', [StudioRumusController::class, 'simulasi']);
                Route::post('/versi/{formulaVersion}/setujui', [StudioRumusController::class, 'setujui']);
                Route::post('/versi/{formulaVersion}/pulihkan', [StudioRumusController::class, 'pulihkan']);
            });
        });

        // Setelan seluruh-server + teks notifikasi (11 Des 2026). Lihat `StudioSetelanController`.
        Route::prefix('setelan')->group(function () {
            Route::get('/', [StudioSetelanController::class, 'show'])->middleware('throttle:studio-baca');
            Route::middleware('throttle:studio-rumus-tulis')->group(function () {
                Route::put('/gemini', [StudioSetelanController::class, 'gemini']);
                Route::put('/versi', [StudioSetelanController::class, 'versi']);
                Route::put('/notifikasi', [StudioSetelanController::class, 'notifikasi']);
            });
        });
    });
});

/*
| Studio Data Acuan (CR-48) — BACA saja di P1 (izin `data-acuan.lihat`).
| Semua role lab; teknisi cuma melihat versi `aktif` (draf, banding, dan
| riwayat sel → 404), dan itu disaring di controller, bukan dengan
| menyembunyikan tombol. Paket dicari per organisasi pemanggil + kode
| profil; versi lab lain → 404. Rute tulis lahir di P2 bersama izinnya.
|
| `aplikasi:internal,studio`: layar Data Acuan juga dipakai Sidik Studio, jadi
| token `studio` (super admin aktif saja, diperiksa tiap request) boleh MEMBACA
| di sini, organisasi sendiri. Grup ini cuma GET; rute tulis data-acuan nanti
| tetap di grup `aplikasi:internal` biasa (token Studio ditolak).
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal,studio', 'role:admin,teknisi,viewer'])
    ->prefix('data-acuan')->group(function () {
        Route::get('/paket', [DataAcuanController::class, 'daftarPaket']);
        Route::get('/paket/{kode}', [DataAcuanController::class, 'paket']);
        Route::get('/paket/{kode}/berlaku', [DataAcuanController::class, 'berlaku']);
        Route::get('/paket/{kode}/versi', [DataAcuanController::class, 'garisWaktu']);
        Route::get('/versi/{versi}', [DataAcuanController::class, 'versi']);
        Route::get('/versi/{versi}/banding/{pembanding}', [DataAcuanController::class, 'banding']);
        // Kunci baris boleh bergaris miring (satuan Flowmeter 'm3/h', konversi Tekanan 'kg/cm2',
        // pembagi '1/2'); klien mengirimnya ter-encode (%2F) dan path didekode sebelum dicocokkan.
        Route::get('/versi/{versi}/sel/{lembar}/{kunci}/{kolom}/riwayat', [DataAcuanController::class, 'riwayatSel'])
            ->where('kunci', '.+');
        // Alur versi (T2.2/T2.3) — baca. Teknisi → 404 di controller.
        Route::get('/paket/{kode}/alur', [DataAcuanAlurController::class, 'daftar']);
        Route::get('/versi/{versi}/simulasi', [DataAcuanAlurController::class, 'simulasi']);
    });

/*
| Alur versi data acuan lapis 1 — TULIS (AGENTS.md §Olah data butir 3; Studio
| Data Acuan T2.2/T2.3, 02-SRS §3/§4). `aplikasi:internal` saja: token Studio
| (satu akun) ditolak, karena pengesahan butuh orang KEDUA (BR-08) dan satu
| akun tidak bisa memberinya. Ajukan/simulasi/tolak: Master Data (admin) +
| super admin lewat `lolosTulisSuperAdmin`. Aktifkan (= "sahkan" 02-SRS):
| super admin saja. Path-nya `/aktifkan`, bukan `/sahkan`: kata itu milik pengesahan
| SESI yang dicabut K-50-07 dan dijaga `PengesahanDicabutTest` (koordinator 22 Okt).
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:admin'])
    ->prefix('data-acuan')->group(function () {
        Route::post('/versi/{versi}/ajukan', [DataAcuanAlurController::class, 'ajukan'])
            ->middleware('throttle:data-acuan-tulis');
        Route::post('/versi/{versi}/simulasi', [DataAcuanAlurController::class, 'simulasikan'])
            ->middleware('throttle:data-acuan-simulasi');
        Route::post('/versi/{versi}/tolak', [DataAcuanAlurController::class, 'tolak'])
            ->middleware('throttle:data-acuan-tulis');
    });

Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:super_admin'])
    ->prefix('data-acuan')->group(function () {
        Route::post('/versi/{versi}/aktifkan', [DataAcuanAlurController::class, 'sahkan'])
            ->middleware('throttle:data-acuan-tulis');
    });

// Jejak jalur pindai Gemini (`POST /api/v1/pindai-lembar`) untuk SUPER ADMIN saja: 30 percobaan terakhir
// (waktu, status, sebab, model, durasi, token), tanpa isi. Supaya pemilik bisa memastikan foto benar-benar
// dibaca Gemini tanpa membuka log Render.
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:super_admin', 'throttle:pindai-jejak'])
    ->get('/v1/pindai-lembar/jejak', [PindaiLembarController::class, 'jejak']);

/*
| Pengelolaan akun internal oleh SUPER ADMIN saja (18 Nov 2026) — menggantikan
| layar Pengguna di panel web. Menambah akun admin dan memutus/memulihkan akses
| akun internal itu hak pengendali, bukan meja depan: admin tetap memegang
| `PUT /users/{user}` yang lama, tidak diperluas. Kontrak:
| docs/perintah-frontend-super-admin.md §4.
|
| Grup SENDIRI di luar grup `role:admin,teknisi,viewer` di bawah, sama seperti
| `data-acuan/…/aktifkan` di atas: `MatriksIzin` menyilang SEMUA `role:` yang
| menempel di sebuah rute, jadi rute super-admin-saja yang bersarang di grup
| luar itu akan dilaporkan tidak boleh untuk siapa pun. Role yang dibolehkan
| satu-satunya `super_admin` — `EnsureUserHasRole::lolosSuperAdmin()` tidak
| meloloskan admin ke sini, dan `super_admin` tidak pernah lahir dari rute ini.
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:super_admin'])
    ->prefix('users')->group(function () {
        Route::post('/', [UserController::class, 'store'])
            ->middleware('throttle:akun-lab-buat');
        Route::post('/{user}/nonaktifkan', [UserController::class, 'nonaktifkan'])
            ->middleware('throttle:akun-lab-status');
        Route::post('/{user}/aktifkan', [UserController::class, 'aktifkan'])
            ->middleware('throttle:akun-lab-status');
    });

/*
| Saklar fitur lab oleh SUPER ADMIN (paket OPS-KODE butir 3): mematikan fitur
| opsional tanpa deploy dan tanpa menyentuh env Render. Daftar fiturnya tertutup
| (`App\Support\FiturSaklar::DAFTAR`) dan TIDAK pernah memuat pengisian, hitung,
| persetujuan, atau penerbitan. Tanpa parameter organisasi: yang diubah selalu
| lab pemanggil. Grup sendiri dengan alasan yang sama dengan `users` di atas
| (`MatriksIzin` menyilang semua `role:` yang menempel di sebuah rute). Admin
| tidak punya jalan ke sini, dan `PUT /organization` tidak bisa menyentuh
| kuncinya. Kontrak: docs/perintah-frontend-saklar-fitur.md.
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:super_admin'])
    ->prefix('organization/fitur')->group(function () {
        Route::get('/', [OrganizationFiturController::class, 'show']);
        Route::put('/', [OrganizationFiturController::class, 'update'])
            ->middleware('throttle:fitur-saklar');
    });

/*
|--------------------------------------------------------------------------
| Butuh login
|--------------------------------------------------------------------------
|
| Throttle di blok ini pakai limiter BERNAMA, sama alasannya dengan blok
| publik di atas — dan angka jatahnya ada di `AppServiceProvider::rateLimiters()`,
| bukan di baris rutenya. Sengaja: `throttle:20,1` yang kelihatan jelas di sini
| ternyata TIDAK memisahkan jatah per endpoint. Buat request yang sudah login
| Laravel menyusun kuncinya dari id user saja — nama route-nya nggak ikut — jadi
| kedua belas endpoint di bawah menabung ke SATU ember dengan batas beda-beda,
| dan yang jatahnya kecil habis gara-gara yang jatahnya besar. Lihat docblock
| `rateLimiters()` dan `JatahThrottleTerpisahPerEndpointTest`.
|
*/

// `role:admin,teknisi,viewer` DI GRUP LUAR — deny by default.
//
// Sebelum ini, satu-satunya penjagaan buat sebagian besar rute GET di dalam sini
// cuma penyaringan `organization_id` di controller. Itu cukup selama semua orang
// yang punya akun memang orang lab. Begitu role `pelanggan` lahir dan akun
// pelanggan duduk di organisasi PT Sidik, PT A bisa membaca alat & sertifikat
// PT B lewat rute internal ini — kerahasiaan antar pelanggan, ISO/IEC 17025
// klausul 4.2.
//
// Ditutup SEKARANG, sebelum role-nya ada, supaya celahnya nggak pernah sempat
// terbuka. Grup `role:admin,teknisi` dan `role:admin` yang bersarang di bawah
// TIDAK berubah — dua gerbang bertumpuk artinya dua-duanya harus lolos, jadi
// yang admin-only tetap admin-only.
//
// `aplikasi:internal` ditambahkan di depan `role:` (M1-03). Role menjawab
// "orang ini siapa"; ability token menjawab "token ini dikeluarkan buat
// aplikasi mana" — dan dua aplikasi Android yang memakai satu backend butuh
// dua-duanya. Urutannya disengaja: token dari aplikasi yang salah ditolak
// sebelum rolenya sempat diperiksa.
//
// Token teknisi yang SUDAH BEREDAR tetap jalan: abilitynya `['*']` (default
// `createToken`), dan Sanctum meloloskan wildcard. Lihat docblock
// `PastikanAplikasi` soal kapan itu berhenti berlaku.
//
// Dijaga `RuteInternalMenolakRoleLainTest`, yang membaca daftar rute sendiri:
// rute baru yang lupa dipagari bikin test itu merah, bukan lolos diam-diam.
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:admin,teknisi,viewer'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    // Izin pemanggil buat nyembunyiin tombol yang bakal ditolak (fase-2 §1).
    // Jawabannya diturunkan dari middleware `role:` di rute-rute di bawah, jadi
    // nggak bisa beda dari penjagaan yang beneran jalan. Lihat `MatriksIzin`.
    Route::get('/me/permissions', [AuthController::class, 'permissions']);
    // Ganti sandi SENDIRI — semua peran internal (admin, teknisi, viewer, dan
    // super_admin lewat `lolosTulisSuperAdmin`, karena rute ini menerima
    // admin/teknisi). Bukan izin di `MatriksIzin::PETA`: tiap akun yang sudah
    // masuk berhak atas sandinya sendiri, jadi tidak ada tombol yang perlu
    // disembunyikan. Throttle sempit per akun (`ganti-sandi-lab`).
    Route::post('/me/ganti-sandi', [AuthController::class, 'gantiSandi'])
        ->middleware('throttle:ganti-sandi-lab');
    Route::post('/logout', [AuthController::class, 'logout']);

    // Otorisasi channel privat buat realtime sync (Echo authEndpoint di mobile &
    // desktop → /api/broadcasting/auth, pakai token Sanctum). Lihat routes/channels.php.
    Route::post('/broadcasting/auth', fn (Request $request) => Broadcast::auth($request));
    // Token Sanctum nggak kadaluarsa sendiri — ini caranya matiin sesi di HP
    // yang ilang.
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);

    Route::get('/dashboard', [DashboardController::class, 'index']);
    // Grafik tren rentang bebas (permintaan-endpoint.md §2). Angkanya dari service
    // yang SAMA dengan `grafik_pekerjaan` di `/dashboard`, biar dua grafik nggak
    // bisa beda buat bulan yang sama. Didaftarin SESUDAH `/dashboard` — beda path,
    // nggak bentrok.
    Route::get('/dashboard/tren', [DashboardController::class, 'tren']);

    // Notifikasi — ikonnya pindah ke atas layar & punya halaman sendiri
    // (spesifikasi poin 4). Semua role: tiap orang cuma dapat notifikasinya sendiri.
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);

    // Perangkat yang boleh dikirimi push. Cuma nutup satu celah yang websocket
    // nggak bisa: HP dengan aplikasi ketutup total. `DELETE` dipanggil waktu
    // logout — HP yang dipakai gantian nggak boleh terus nerima notifikasi
    // kerja orang sebelumnya di layar kuncinya.
    Route::post('/device-tokens', [DeviceTokenController::class, 'store']);
    Route::delete('/device-tokens', [DeviceTokenController::class, 'destroy']);

    // Folder Manager (spesifikasi poin 3 & 7). Bacanya semua role — menunya ada
    // di navbar bawah teknisi; isinya disaring per-role di controller.
    // Alias `/arsip/*` yang dipanggil mobile (docs/permintaan-backend-2026-07-24.md §2).
    // Folder akar = per-PT, jadi daftar "perusahaan" = index tanpa parent_id.
    Route::get('/arsip/perusahaan', [FolderController::class, 'index']);
    // Tap PT → buka folder akarnya, dibikin kalau belum ada (find-or-create).
    // Inti Folder Manager: tanpa ini, PT yang belum pernah punya sertifikat
    // mentok 404 padahal PT-nya ada. Balikannya bentuk `show`.
    // {customer} = id PELANGGAN, bukan id folder — lihat kontrak-api.md §8.
    Route::get('/arsip/perusahaan/{customer}/folder', [FolderController::class, 'folderPelanggan']);
    Route::get('/arsip/folders/{folder}', [FolderController::class, 'show']);
    // Arsip satu pintu (K-50-06): aksi berguna Folder Manager dipindah ke
    // `/arsip/*` — daftar & unduh berkas. `/folders*` & `/folder-files*` lama
    // sudah DIPENSIUNKAN (K-50-10, revisi 15 Okt); tabelnya tetap.
    Route::get('/arsip/berkas', [FolderFileController::class, 'index']);
    Route::get('/arsip/berkas/{folderFile}/unduh', [FolderFileController::class, 'download'])
        ->name('arsip.berkas.unduh');
    // Garis waktu arsip (hari/pekan/bulan/tahun menurut tanggal terbit) --
    // TAMPILAN, bukan folder. Teknisi cuma sertifikat sesinya sendiri.
    Route::get('/arsip/garis-waktu', ArsipGarisWaktuController::class)
        ->middleware('throttle:arsip-garis-waktu');

    // Metode kalibrasi (IK) — bacanya semua role buat dropdown & tampilan detail.
    Route::get('/calibration-methods', [CalibrationMethodController::class, 'index']);
    Route::get('/calibration-methods/{calibrationMethod}', [CalibrationMethodController::class, 'show']);

    // Baca data alat & kategori: semua role, termasuk viewer.
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/{kode}', [CategoryController::class, 'show']);
    Route::get('/equipments', [EquipmentController::class, 'index']);
    Route::get('/equipments/{equipment}', [EquipmentController::class, 'show']);
    // Riwayat sertifikat satu alat, tahun ke tahun (paginasi kursor, limit ≤ 50).
    // Semua peran internal; teknisi hanya sertifikat dari sesinya sendiri — ditegakkan
    // di query (`RiwayatSertifikatAlat`), sama dengan `GET /certificates`.
    Route::get('/equipments/{equipment}/sertifikat', RiwayatSertifikatAlatController::class)
        ->middleware('throttle:riwayat-sertifikat-alat');

    // Dropdown pelanggan — SEMUA role, read-only, cuma id/nama/alamat.
    //
    // Kepisah dari `/customers` yang admin-only: `POST /equipments` boleh dipakai
    // teknisi dan `pelanggan_id` itu wajib, jadi tanpa ini form Tambah Alat mentok
    // total di akun teknisi (dropdown 403 → alat nggak bisa disimpen).
    //
    // WAJIB didaftarin SEBELUM blok `role:admin` di bawah, biar "lookup" nggak
    // kebaca sebagai `{customer}` di `GET /customers/{customer}`.
    Route::get('/customers/lookup', [CustomerController::class, 'lookup']);

    // Standar acuan milik lab — buat dropdown "Standar Acuan" di layar kalibrasi.
    Route::get('/standards', [StandardController::class, 'index']);
    Route::get('/standards/{standard}', [StandardController::class, 'show']);

    // Ruangan lab: bacanya semua role — teknisi butuh buat dropdown "Ruangan"
    // waktu ngisi sesi. Nulisnya admin doang, di blok bawah.
    Route::get('/rooms', [RoomController::class, 'index']);
    Route::get('/rooms/{room}', [RoomController::class, 'show']);

    // Laporan kalibrasi berpenyaring + export (spesifikasi poin 08, fase-2 §5).
    // Semua role boleh; teknisi cuma dapat pekerjaannya sendiri (di service).
    // `/export` didaftarin SEBELUM yang tanpa suffix biar urutannya jelas.
    Route::get('/laporan/kalibrasi/export', [LaporanController::class, 'export'])
        // Bikin file (PDF/Excel) dari sampai 5000 baris — jauh lebih berat dari
        // baca biasa, jadi jatahnya dipisah & lebih sedikit.
        ->middleware('throttle:laporan-export');
    Route::get('/laporan/kalibrasi', [LaporanController::class, 'kalibrasi']);

    // Bentuk baku lembar kerja (SIDIK-FM-CAL-0509_Rev.4) buat layar input
    // teknisi. Didaftarin SEBELUM `/calibrations/{calibration}` biar
    // "lembar-kerja" nggak kebaca sebagai id sesi.
    Route::get('/calibrations/lembar-kerja', [CalibrationController::class, 'lembarKerja']);

    // Order kalibrasi: bacanya semua role — teknisi butuh lihat alat apa aja
    // yang masuk dan harus dikerjain. Nulisnya admin doang (meja penerimaan),
    // di blok bawah.
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);

    // Baca sesi kalibrasi: semua role — tapi teknisi cuma dapat sesi miliknya
    // sendiri. Penyaringnya di controller, bukan di query param dari mobile.
    Route::get('/calibrations', [CalibrationController::class, 'index']);
    Route::get('/calibrations/{calibration}', [CalibrationController::class, 'show']);
    // Sembunyikan / tampilkan lagi sesi di layar Riwayat AKUN INI (§47, 8 Okt
    // 2026). Preferensi tampilan per akun — sesi, sertifikat, dan audit tidak
    // berubah. Grupnya SAMA dengan baca daftar di atas, jadi siapa pun yang
    // melihat sesinya di Riwayat boleh menyembunyikannya; teknisi tetap cuma
    // sesinya sendiri (dijaga di controller). Super admin ikut boleh sejak
    // K-49-14 (`EnsureUserHasRole::lolosTulisSuperAdmin`).
    Route::post('/calibrations/{calibration}/sembunyikan', [CalibrationController::class, 'sembunyikan'])
        ->middleware('throttle:riwayat-sembunyikan');
    Route::delete('/calibrations/{calibration}/sembunyikan', [CalibrationController::class, 'tampilkan'])
        ->middleware('throttle:riwayat-sembunyikan');

    // Sertifikat terbit: semua role bisa lihat & unduh — teknisi cuma miliknya
    // sendiri (scope di controller). PDF-nya di disk privat, cuma bisa lewat sini.
    Route::get('/certificates', [CertificateController::class, 'index']);
    // "Telusuri No. Sertifikat" (K-50-05): cari server-side lewat nomor,
    // termasuk revisi `-R<n>`. Satu organisasi; teknisi cuma sesinya sendiri.
    Route::get('/sertifikat/telusuri', [TelusuriSertifikatController::class, 'index'])
        ->middleware('throttle:sertifikat-telusuri');
    // Rekap banyak sertifikat — didaftarin SEBELUM `/certificates/{certificate}`
    // biar "export" nggak kebaca sebagai id sertifikat.
    Route::get('/certificates/export/excel', [CertificateController::class, 'exportRekap'])
        ->middleware('role:admin');
    Route::get('/certificates/{certificate}', [CertificateController::class, 'show']);
    Route::get('/certificates/{certificate}/download', [CertificateController::class, 'download'])
        ->name('certificates.download');
    // Export Excel & gambar QR per sertifikat (spesifikasi poin 10 & 13).
    Route::get('/certificates/{certificate}/excel', [CertificateController::class, 'exportExcel'])
        ->name('certificates.excel');
    Route::get('/certificates/{certificate}/qr', [CertificateController::class, 'qr'])
        ->name('certificates.qr');

    // Antrean pengesahan DICABUT (K-50-07, 15 Okt 2026): tidak ada pengesahan.

    // Pelacakan paket (poin 1 & 7). Baca: semua role lab — teknisi juga perlu
    // tahu alat mana yang sudah diambil pelanggan. Tahapnya DITURUNKAN dari
    // status sesi & sertifikat, lihat `TahapPaket`.
    Route::get('/pelacakan', [PelacakanController::class, 'index']);
    Route::get('/pelacakan/{order}', [PelacakanController::class, 'show']);

    // Penugasan (poin 8). Teknisi cuma dapat punyanya — disaring di controller,
    // bukan dengan menyembunyikan tab di mobile.
    Route::get('/penugasan', [PenugasanController::class, 'index']);
    Route::get('/penugasan/{penugasan}', [PenugasanController::class, 'show']);
    // "Dia udah tau belum?" — waktu PERTAMA teknisi membuka tugasnya.
    Route::post('/penugasan/{penugasan}/dilihat', [PenugasanController::class, 'tandaiDilihat'])
        ->middleware('throttle:penugasan-tulis');

    // Nulis data alat & sesi kalibrasi: admin & teknisi (+ super admin sejak
    // K-49-14, lewat middleware). Viewer ditolak 403.
    Route::middleware('role:admin,teknisi')->group(function () {
        // Teknisi melaporkan jumlah tuntas satu baris penugasan. Viewer tidak.
        Route::patch('/penugasan/item/{penugasanItem}', [PenugasanController::class, 'laporProgres'])
            ->middleware('throttle:penugasan-tulis');

        Route::post('/equipments', [EquipmentController::class, 'store']);
        Route::put('/equipments/{equipment}', [EquipmentController::class, 'update']);
        // `DELETE /equipments/{equipment}` pindah ke blok `role:admin` di bawah
        // (keputusan pemilik proyek 20 Okt 2026): teknisi tetap menambah &
        // mengubah alat dari lembar, tapi menghapus milik Master Data.

        // Nama alat baru buat master kemampuan kalibrasi, langsung dari HP.
        //
        // Ditaruh di blok `role:admin,teknisi` (bukan `role:admin` bareng master
        // data lain) karena itu SELURUH gunanya: teknisi yang ketemu alat yang
        // namanya belum kedaftar harus bisa lanjut kerja tanpa nunggu admin.
        // Yang dibikin cuma NAMA-nya — angka CMC nggak bisa diisi lewat sini
        // sama sekali (lihat `KemampuanKalibrasiRequest`), jadi teknisi nggak
        // bisa, sengaja atau nggak, ngubah angka yang kecetak di sertifikat
        // terakreditasi.
        Route::post('/categories/{kode}/kemampuan', [KemampuanKalibrasiController::class, 'store']);

        // PT baru dari lapangan, alasannya persis sama dengan rute di atas:
        // `pelanggan_id` itu WAJIB di `POST /equipments`, jadi pelanggan yang
        // belum kedaftar bikin kerjaan teknisi berhenti total sampai ada admin
        // yang buka laptop. Yang bisa diisi lewat sini cuma nama & alamat —
        // kontak & seluruh pengelolaan pelanggan tetap di `role:admin`.
        Route::post('/customers/cepat', [CustomerController::class, 'cepat']);

        // Cari nama & alamat PT di direktori LUAR, buat ngisi rute di atas.
        //
        // Di-throttle karena endpoint di baliknya ditagih PER REQUEST ke pihak
        // ketiga. Batas ini penjaga terakhir, bukan yang utama — yang utama
        // jeda ketik di sisi HP dan kuota di konsol penyedianya. Tapi klien yang
        // salah tulis (atau APK lama yang nggak punya jeda) bisa menghabiskan
        // tagihan lab dalam hitungan menit, dan itu nggak boleh cuma dijaga di
        // sisi yang nggak kita kendalikan.
        Route::get('/customers/direktori', [CustomerController::class, 'direktori'])
            ->middleware('throttle:direktori-luar');

        Route::post('/calibrations', [CalibrationController::class, 'store']);
        // Hitung tanpa nyimpen — "hitung sambil ngetik" di lembar kerja
        // (docs/permintaan-worksheet-ph.md §4). Body sama persis kayak POST
        // /calibrations. Throttle-nya longgar karena ini dipanggil tiap teknisi
        // selesai ngisi satu baris, bukan sekali per sesi — tapi tetap ada
        // batasnya, soalnya tiap panggilan mutar perhitungan GUM penuh.
        Route::post('/calibrations/preview', [CalibrationController::class, 'preview'])
            ->middleware('throttle:pratinjau-hitung');
        // Olah data Autoklaf (bentuk data beda — 3 disk suhu + 1 titik tekanan).
        // Tabel kalibrator & CMC dari server; body cuma data ukur teknisi.
        Route::post('/calibrations/autoclave/preview', [AutoclaveController::class, 'preview'])
            ->middleware('throttle:pratinjau-autoclave');
        // Simpan sesi Autoklaf (snapshot hasil di kolom JSON, bukan titik ukur).
        // Masuk riwayat/approval yang sama kayak alat lain.
        Route::post('/calibrations/autoclave', [CalibrationController::class, 'simpanAutoclave']);
        // Nerusin draft Autoklaf / ngirim ulang revisinya ke sesi yang SAMA. Tanpa
        // ini tiap simpan ulang lewat POST di atas melahirkan sesi baru — draft
        // dobel. Body sama persis kayak POST. Dua segmen sesudah `calibrations/`,
        // jadi nggak pernah ketangkap `PUT /calibrations/{calibration}` di bawah.
        Route::put('/calibrations/autoclave/{calibration}', [CalibrationController::class, 'perbaruiAutoclave']);
        // Buat ngerjain ulang sesi yang ditolak admin, atau nerusin draft.
        Route::put('/calibrations/{calibration}', [CalibrationController::class, 'update']);

        // Upload foto display alat → balikin photo_path.
        Route::post('/calibrations/photos', [CalibrationController::class, 'uploadPhoto']);

        // AI Vision: foto tabel lembar kerja → { baris: [...] } + skor keyakinan
        // per sel. Hasilnya buat dikonfirmasi teknisi, BUKAN langsung disimpen —
        // submit final tetap lewat POST/PUT /calibrations.
        //
        // JALUR CADANGAN, bukan jalur utama lagi. Aplikasi mobile pindah ke
        // pindai lokal di bawah dan nggak pernah manggil endpoint ini lagi.
        // Dimatikan lewat `VISION_AKTIF=false` — dia mengirim foto lembar kerja
        // pelanggan ke layanan pihak ketiga, jadi lab harus bisa menutupnya
        // tanpa nunggu rilis. Path ngikut SPEC-vision-prompt.md §8.
        Route::post('/raw-measurements/extract-from-photo', [WorksheetExtractionController::class, 'extract'])
            ->middleware('throttle:ekstrak-foto');

        // OCR TEMPLATE LOKAL — jalur pindai UTAMA. Tanpa AI pihak ketiga & tanpa
        // biaya per foto: ANGKANYA dibaca di HP, yang nyampe sini teks per sel +
        // mutu foto + geometri, plus citra lembar yang udah diratakan (dipakai
        // layar koreksi buat nampilin tulisan aslinya). Jadi citranya memang
        // keluar HP — retensinya `config/ocr.php`. Sama kayak jalur AI Vision, hasilnya usulan: submit
        // final tetap lewat POST/PUT /calibrations.
        //
        // Saklar fitur `pindai_lembar` (Super Admin, tanpa deploy; paket OPS-KODE
        // butir 3): ketujuh rute di bawah menjawab 503 `fitur_dimatikan` selama
        // dimatikan. Pengisian manual (`POST/PUT /calibrations`) TIDAK ikut —
        // pindai hanya usulan, dan lembar tetap bisa diisi tangan.
        Route::middleware('fitur:pindai_lembar')->group(function () {
            Route::get('/worksheet-templates', [WorksheetScanController::class, 'templates']);
            Route::get('/worksheet-templates/{kode}', [WorksheetScanController::class, 'template']);
            // Throttle lebih longgar dari AI Vision: nggak ada biaya per panggilan,
            // dan teknisi wajar ngulang motret beberapa kali sampai lembarnya kebaca.
            Route::post('/worksheet-scans', [WorksheetScanController::class, 'store'])
                ->middleware('throttle:pindai-lembar');
            Route::get('/worksheet-scans/{worksheetScan}', [WorksheetScanController::class, 'show']);
            // Potongan citra per sel — dipanggil sekali per sel yang dicek teknisi,
            // jadi batasnya jauh lebih tinggi dari endpoint lain.
            Route::get('/worksheet-scans/{worksheetScan}/sel/{kunci}/crop', [WorksheetScanController::class, 'crop'])
                ->middleware('throttle:pindai-crop')
                ->where('kunci', '[A-Za-z0-9_|\-\.]+');
            Route::post('/worksheet-scans/{worksheetScan}/koreksi', [WorksheetScanController::class, 'koreksi']);
            // OCR awan atas POTONGAN SEL ANGKA hasil pindai (Google Vision, 25 Nov 2026). Server memotong
            // sendiri dari citra tersimpan; hanya sel angka yang keluar dari server (bukan foto utuh,
            // bukan identitas, bukan tanda tangan). Tiga gerbang: grup `pindai_lembar`, saklar
            // `ocr_cloud_sel`, dan env `GOOGLE_VISION_AKTIF` (bawaan mati, dicek di controller).
            // Hanya USULAN: tidak mengubah nilai sel. Jalur foto utuh (`POST /ocr/halaman`) tidak berubah.
            Route::post('/worksheet-scans/{worksheetScan}/ocr-awan', [OcrSelAwanController::class, 'baca'])
                ->middleware(['fitur:ocr_cloud_sel', 'throttle:ocr-sel-awan']);
            // Sama dengan di atas, tetapi untuk aplikasi Lab yang TIDAK punya hasil pindai di server (foto utuh
            // tidak keluar dari HP, K-50-11): HP memotong sendiri dan mengunggah HANYA potongan sel angka.
            // Gerbang dan saklar sama (`pindai_lembar`, `ocr_cloud_sel`, `GOOGLE_VISION_AKTIF`); limiter sendiri.
            // Kunci sel dicocokkan ke templat server dan hanya baris `angka` yang lolos. Tidak ada yang disimpan.
            Route::post('/ocr/sel-awan', [OcrSelUnggahController::class, 'baca'])
                ->middleware(['fitur:ocr_cloud_sel', 'throttle:ocr-sel-unggah']);
        });

        // BACA DOKUMEN GENERIK — lembar APA PUN, termasuk yang belum punya
        // profil dan geometri. Jawaban buat lembar baru, biar jawabannya bukan
        // "template nggak dikenal".
        //
        // Nempel di saklar `VISION_AKTIF` yang SAMA dengan AI Vision di atas,
        // dan itu disengaja: endpoint ini mengirim SELURUH HALAMAN ke layanan
        // pihak ketiga — lebih luas dari jalur AI Vision yang cuma mengirim
        // foto tabel. Saklar kedua berarti lab yang sudah menutup pengiriman
        // foto tetap mengirim lewat sini tanpa sadar.
        //
        // Throttle seketat AI Vision: ada biaya per panggilan, dan gambarnya
        // lebih besar.
        Route::post('/dokumen/baca', [DokumenGenerikController::class, 'baca'])
            ->middleware('throttle:dokumen-baca');
        // OCR AWAN (Google Cloud Vision, DOCUMENT_TEXT_DETECTION) untuk SATU
        // foto halaman: teks mentah + kotak + keyakinan, tanpa memutuskan nilai
        // sel. Keputusan pemilik 23 Nov 2026. Bukan LLM, jadi TIDAK menumpang
        // `VISION_AKTIF`: gerbangnya `GOOGLE_VISION_AKTIF` (bawaan MATI) dan
        // kill switch Super Admin `ocr_cloud`. Ada biaya per panggilan, jadi
        // limiternya sempit (lihat AppServiceProvider).
        Route::post('/ocr/halaman', [OcrHalamanController::class, 'baca'])
            ->middleware(['fitur:ocr_cloud', 'throttle:ocr-halaman']);
        // PINDAI LEMBAR TULISAN TANGAN lewat Gemini (keputusan pemilik 4 Des 2026; ML Kit di HP gagal
        // membaca tulisan tangan). Kunci hanya di server; `GEMINI_API_KEY` kosong = 503 dan HP kembali
        // ke ML Kit. Foto tidak disimpan; hasil USULAN. Kontrak: docs/perintah-frontend-pindai-lembar-gemini.md.
        Route::post('/v1/pindai-lembar', [PindaiLembarController::class, 'baca'])
            ->middleware('throttle:pindai-lembar-awan');
        // Buka ulang & koreksi hasil baca. Dua-duanya nggak manggil AI, jadi
        // batasnya jauh lebih longgar dari `baca` — layar review wajar dibuka
        // berkali-kali sambil teknisi mencocokkan angka sama kertasnya.
        Route::get('/dokumen/bacaan/{dokumenBacaan}', [DokumenGenerikController::class, 'show'])
            ->middleware('throttle:dokumen-bacaan');
        Route::post('/dokumen/bacaan/{dokumenBacaan}/koreksi', [DokumenGenerikController::class, 'koreksi'])
            ->middleware('throttle:dokumen-koreksi');

        // Konfirmasi pembacaan hasil pindai (is_verified) — syarat sebelum approve.
        Route::post(
            '/calibrations/{calibration}/measurements/verify',
            [CalibrationController::class, 'verifyMeasurements'],
        );
    });

    // Approval kalibrasi & master data: admin (+ super admin sejak K-49-14,
    // lewat `EnsureUserHasRole::lolosTulisSuperAdmin`).
    Route::middleware('role:admin')->group(function () {
        // Hapus alat: admin (+ super admin lewat K-49-14) saja — teknisi 403
        // sejak keputusan pemilik proyek 20 Okt 2026. Dijaga `RoleAccessTest`.
        Route::delete('/equipments/{equipment}', [EquipmentController::class, 'destroy']);

        // Pulihkan data master yang terhapus (BUG-5 & BUG-7, 18 Nov 2026):
        // `POST /{rooms|calibration-methods|standards|equipments|customers}/{id}/pulihkan`.
        // Admin & super admin saja — sama dengan yang boleh menghapusnya. `{id}`
        // bukan model binding karena binding tidak melihat baris terhapus;
        // controller yang mencari `withTrashed()` dan menjaga lab pemiliknya.
        foreach (array_keys(PemulihanDataController::ENTITAS) as $entitas) {
            Route::post("/{$entitas}/{id}/pulihkan", [PemulihanDataController::class, 'pulihkan'])
                ->whereNumber('id')
                ->defaults('entitas', $entitas);
        }

        // Status OCR awan (Google Vision) untuk admin: konfigurasi dan hitungan kegagalan 24 jam.
        // BUKAN bagian `GET /health` (publik) dan TIDAK di belakang `fitur:ocr_cloud`: admin harus
        // tetap bisa melihatnya saat fitur dimatikan. Lihat OcrCloudStatusController.
        Route::get('/admin/ocr-cloud', OcrCloudStatusController::class);

        /*
         * --- Modul pelanggan, sisi LAB (03-SDD §7.3) -----------------------
         *
         * Sengaja di SINI, bukan di routes/api_pelanggan.php: pemanggilnya
         * aplikasi internal dengan token ber-ability `internal`, dan menaruhnya
         * di berkas pelanggan bikin dia ikut 503 waktu `FITUR_PELANGGAN=false`
         * — padahal antrean yang telanjur berisi tetap harus bisa diputus.
         */
        Route::get('/admin/pengajuan-akun', [PengajuanAkunController::class, 'index']);
        Route::post('/admin/pengajuan-akun/{pengajuan}/setujui', [PengajuanAkunController::class, 'setujui'])
            ->middleware('throttle:pelanggan-putus-pengajuan');
        Route::post('/admin/pengajuan-akun/{pengajuan}/tolak', [PengajuanAkunController::class, 'tolak'])
            ->middleware('throttle:pelanggan-putus-pengajuan');

        Route::post('/customers/{customer}/undangan', [PelangganKeanggotaanController::class, 'undang'])
            ->middleware('throttle:pelanggan-undang');
        Route::delete('/customers/{customer}/undangan/{undangan}', [PelangganKeanggotaanController::class, 'batalkanUndangan']);
        Route::patch('/customers/{customer}/pic-admin', [PelangganKeanggotaanController::class, 'picAdmin']);

        // Lepas ikatan "Masuk dengan Google" akun pelanggan (4 Des 2026). Alasan
        // wajib, diaudit. Admin & super admin (lewat `lolosTulisSuperAdmin`).
        Route::delete('/pelanggan-akun/{user}/ikatan-google', PelangganIkatanGoogleController::class);

        // Layar "Anggota & Undangan" admin lab (18 Nov 2026, menggantikan panel
        // web). Daftar + cabut anggota: admin DAN super admin (lewat
        // `lolosTulisSuperAdmin`); cabutnya satu pintu dengan jalur PIC utama
        // (`Keanggotaan::nonaktifkan`). Kontrak: docs/perintah-frontend-super-admin.md.
        Route::get('/customers/{customer}/anggota', [PelangganKeanggotaanController::class, 'anggota']);
        // Tab "Alat" di detail Pelanggan: daftar ringkas, paginasi KURSOR (limit ≤ 50).
        // `GET /equipments?customer_id=` tetap ada; ini menambah jumlah & sertifikat terbaru.
        Route::get('/customers/{customer}/alat', [PelangganAlatController::class, 'index'])
            ->middleware('throttle:alat-pelanggan-lab');
        // Pindahkan alat (+ sertifikat yang menempel lewat alat) ke PT lain di lab yang
        // sama. `dry_run` = pratinjau tanpa menulis; eksekusi butuh `konfirmasi` + `alasan`.
        Route::post('/customers/{customer}/pindahkan-alat', PemindahanAlatController::class)
            ->middleware('throttle:pindah-alat-pelanggan');
        Route::post('/customers/{customer}/anggota/{anggota}/nonaktifkan', [PelangganKeanggotaanController::class, 'cabutAnggota'])
            ->middleware('throttle:pelanggan-cabut-anggota');

        // Sesi FAIL tetap boleh di-approve — sertifikatnya terbit dengan hasil
        // "tidak laik pakai". Yang beda keputusannya, bukan boleh/nggaknya terbit.
        Route::post('/calibrations/{calibration}/approve', [CalibrationController::class, 'approve']);
        // `POST /calibrations/{calibration}/reject` DICABUT (K-50-01, 15 Okt
        // 2026): Master Data tidak lagi mengembalikan lembar ke teknisi — dia
        // mengoreksinya sendiri lewat `PUT` (alasan wajib, jejak lama → baru)
        // lalu menyetujui. Sesi lama `perlu_revisi` tetap bisa dikirim teknisi.
        // `tarik-pengajuan`, `sahkan`, `kembalikan-dari-pengesahan` DICABUT
        // (K-50-07, 15 Okt 2026): approve() menerbitkan langsung.

        // Hitung ulang & periksa tanpa nyetujuin (spesifikasi poin 11) — buat
        // tombol "Periksa" sebelum admin mutusin.
        Route::get('/calibrations/{calibration}/validasi', [CalibrationController::class, 'validasi']);

        // Riwayat persetujuan (tiap penolakan + alasannya, pengajuan ulang,
        // persetujuan) dari audit_logs. Admin & super admin saja — keputusan
        // pemilik proyek 6 Okt 2026; super admin lewat lolosBacaSuperAdmin (GET).
        // Asli teknisi lawan sekarang, per sel (K-50-01). Admin & super admin.
        Route::get('/calibrations/{calibration}/bandingkan', [CalibrationController::class, 'bandingkan']);
        Route::get('/calibrations/{calibration}/riwayat-persetujuan', [CalibrationController::class, 'riwayatPersetujuan']);

        // Lembar PERHITUNGAN: tampilan admin dari lembar kerja teknisi.
        Route::get('/calibrations/{calibration}/perhitungan', [CalibrationController::class, 'perhitungan']);

        // Field administratif sertifikat (Order Number, IK, thermohygro, dst) —
        // dihapus dari layar teknisi, diisi di sini (spesifikasi poin 1 & 12A).
        Route::patch('/calibrations/{calibration}/admin', [CalibrationController::class, 'updateAdminFields']);

        // Terbitin ulang sertifikat yang generate-nya gagal. Penerbitan = admin,
        // sejalan sama approve. Ini yang nyalain tombol retry di mobile.
        Route::post('/certificates/{certificate}/retry', [CertificateController::class, 'retry']);
        // Revisi & pembatalan (§38). Admin & super admin (K-49-14, lewat
        // `lolosTulisSuperAdmin`). Tidak ada hapus permanen.
        // Ubah jatuh tempo alat (K-50-08): jadwal saja → langsung; tanggal tercetak
        // di sertifikat → revisi -R<n>. Jawabannya menyebut `jalur`.
        Route::post('/equipments/{equipment}/jatuh-tempo', [JatuhTempoAlatController::class, 'ubah'])
            ->middleware('throttle:sertifikat-ubah');
        Route::post('/certificates/{certificate}/revisi', [CertificateController::class, 'revisi'])
            ->middleware('throttle:sertifikat-ubah');
        Route::post('/certificates/{certificate}/batalkan', [CertificateController::class, 'batalkan'])
            ->middleware('throttle:sertifikat-ubah');
        // Tarik sertifikat terbit ke lembar kerja (K-50-03): alasan + konfirmasi
        // sandi. Sesi kembali ke `menunggu_approval`; terbit ulang `<nomor>-R<n>`.
        Route::post('/certificates/{certificate}/tarik', [CertificateController::class, 'tarik'])
            ->middleware('throttle:sertifikat-ubah');
        // Kirim sertifikat ke email pelanggan (fase-2 §3d). Di backend, bukan
        // mobile, karena dua hal: alamat pengirim harus domain lab, dan
        // pengirimannya wajib tercatat buat audit. Throttle-nya ketat — ini ngirim
        // dokumen resmi ke luar, bukan baca data.
        //
        // Saklar fitur `kirim_email_sertifikat` (Super Admin, tanpa deploy): mati =
        // 503 `fitur_dimatikan`. Unduh, penerbitan, dan pencatatan WhatsApp tidak
        // ikut; riwayat surel (GET) tetap terbaca.
        Route::post('/certificates/{certificate}/kirim-email', [CertificateController::class, 'kirimEmail'])
            ->middleware(['throttle:sertifikat-kirim-email', 'fitur:kirim_email_sertifikat']);
        // Catat pengiriman lewat WhatsApp. Pesannya sendiri dikirim dari HP
        // admin (buka WhatsApp lewat `wa.me`), BUKAN dari server — makanya
        // endpoint-nya cuma nyatet, nggak ngirim.
        //
        // Kenapa tetap dicatat padahal servernya nggak ngirim: pertanyaan yang
        // muncul waktu pelanggan ngaku nggak nerima itu "kapan dikirim, ke
        // nomor mana, sama siapa" — dan itu nggak bisa dijawab kalau jejaknya
        // cuma ada di HP satu orang.
        Route::post('/certificates/{certificate}/catat-whatsapp', [CertificateController::class, 'catatWhatsapp'])
            ->middleware('throttle:sertifikat-catat-whatsapp');
        Route::get('/certificates/{certificate}/riwayat-email', [CertificateController::class, 'riwayatEmail']);

        Route::get('/organization', [OrganizationController::class, 'show']);
        Route::put('/organization', [OrganizationController::class, 'update']);
        // Logo yang dicetak di kop sertifikat (fase-2 §3a). Multipart, field
        // `logo`. Disimpen di disk publik — GenerateCertificate udah baca dari
        // situ, dan logo PT itu identitas yang memang dipajang.
        Route::post('/organization/logo', [OrganizationController::class, 'uploadLogo']);
        Route::delete('/organization/logo', [OrganizationController::class, 'deleteLogo']);

        // Tanda tangan penanda tangan sertifikat (fase-2 §3c). Admin doang —
        // teknisi & viewer nggak boleh nyentuh sama sekali.
        //
        // File-nya di disk PRIVAT (beda dari logo): gambar tanda tangan yang URL-nya
        // bisa diakses siapa pun berarti siapa pun bisa nempelin ke dokumen palsu.
        // Makanya pratinjaunya lewat endpoint yang ngecek hak akses, bukan URL storage.
        Route::post('/organization/tanda-tangan', [OrganizationController::class, 'uploadTandaTangan']);
        Route::get('/organization/tanda-tangan', [OrganizationController::class, 'previewTandaTangan']);
        Route::delete('/organization/tanda-tangan', [OrganizationController::class, 'deleteTandaTangan']);
        // Posisi & ukuran cetaknya — ini yang bakal dipakai UI drag-and-drop.
        // Disimpen SEKALI di tingkat template, bukan per sertifikat: sertifikat yang
        // udah terbit itu dokumen terkendali dan nggak boleh bisa diedit.
        Route::patch('/organization/tanda-tangan/posisi', [OrganizationController::class, 'updatePosisiTandaTangan']);

        // Pemicu MANUAL pengingat jatuh tempo (spec poin 6). Otomatisnya jalan
        // tiap pagi lewat scheduler (routes/console.php). Ambang H- diatur di
        // organization.settings.reminder_hari_sebelum (default 30 hari).
        Route::post('/reminders/jatuh-tempo', [ReminderController::class, 'jatuhTempo']);
        // Pemicu manual pengingat ke HP PELANGGAN (slice E). Tangganya `===`,
        // jadi "menunggu besok" bukan cara menguji H-7 — ini yang dipakai admin
        // waktu uji lapangan dengan satu alat yang tanggalnya disetel tangan.
        Route::post('/reminders/jatuh-tempo-pelanggan', fn (Request $request) => response()->json([
            'data' => app(PengingatJatuhTempoPelanggan::class)->untukOrganisasi($request->user()->organization),
        ]))->middleware('throttle:laporan-export');

        // Standar acuan: bacanya semua role (di atas), nulisnya admin doang —
        // salah ngetik ketidakpastian di sini bikin SEMUA sertifikat yang pakai
        // standar itu ikut salah.
        Route::post('/standards', [StandardController::class, 'store']);
        Route::put('/standards/{standard}', [StandardController::class, 'update']);
        Route::delete('/standards/{standard}', [StandardController::class, 'destroy']);

        Route::apiResource('customers', CustomerController::class)->except(['show']);
        Route::get('/customers/{customer}', [CustomerController::class, 'show']);

        // Ruangan: bacanya udah didaftarin di atas buat semua role, di sini
        // tinggal yang nulis.
        Route::apiResource('rooms', RoomController::class)->only(['store', 'update', 'destroy']);

        // Order: bacanya udah didaftarin di atas buat semua role, di sini
        // tinggal yang nulis — pencatatan alat masuk itu kerjaan meja depan.
        Route::apiResource('orders', OrderController::class)->only(['store', 'update', 'destroy']);
        // Bagi-bagi kerjaan ke teknisi tanpa ngirim ulang seluruh order —
        // aksinya sering, payload `PUT` lengkap kemahalan buat ini.
        Route::post('/orders/{order}/penugasan', [OrderController::class, 'penugasan']);

        // Permintaan, koreksi, dan foto pelanggan DICABUT (K-50-09, 16 Okt 2026):
        // aplikasi pelanggan hanya membaca. Tabelnya tetap ada (tanpa drop).

        // Master data teknisi. Beda sama /users yang ngurusin approval akun:
        // yang ini khusus akun role `teknisi` dan bawa jumlah kalibrasinya,
        // buat layar "Data Teknisi" di mobile.
        Route::apiResource('technicians', TechnicianController::class);

        // Master data Instruksi Kerja — "Calibration Method" di sertifikat.
        Route::post('/calibration-methods', [CalibrationMethodController::class, 'store']);
        Route::put('/calibration-methods/{calibrationMethod}', [CalibrationMethodController::class, 'update']);
        Route::delete('/calibration-methods/{calibrationMethod}', [CalibrationMethodController::class, 'destroy']);

        // Folder Manager: yang nulis admin doang. Bacanya udah didaftarin di atas.
        // Alias `/arsip/*` (docs/permintaan-backend-2026-07-24.md §2) — handler sama.
        //
        // `store` sempat kelewat di sini sementara `update` & `destroy` didaftar.
        // Akibatnya tombol "bikin folder" di layar Arsip mobile
        // (`ApiArsipService.bikinFolder` nembak `POST /api/arsip/folders`) balik
        // 404 — satu-satunya cara nambah folder arsip mati, sementara ganti nama
        // dan hapus jalan normal. Ketimpangan itu yang bikin gejalanya kebaca
        // kayak bug mobile, bukan rute yang hilang.
        Route::post('/arsip/folders', [FolderController::class, 'store']);
        Route::put('/arsip/folders/{folder}', [FolderController::class, 'update']);
        Route::delete('/arsip/folders/{folder}', [FolderController::class, 'destroy']);
        // Pindahin folder ke induk lain. Kepisah dari `update()` yang cuma rename:
        // yang ini nyentuh struktur pohonnya, dan struktur yang rusak bikin folder
        // ilang dari layar tanpa kehapus. Folder sistem ditolak — lihat handler-nya.
        Route::put('/arsip/folders/{folder}/pindah', [FolderController::class, 'pindah']);
        // Pindahin berkas sertifikat, dikunci pakai id SESI KALIBRASI (bukan id
        // folder_files) — itu yang dipegang mobile di layar arsip.
        Route::put('/arsip/berkas/{calibration}/pindah', [FolderFileController::class, 'pindahBerkasSesi']);
        // Ganti nama berkas lewat pintu Arsip (rute `/folder-files/*` lama sudah dihapus).
        Route::put('/arsip/berkas/{folderFile}', [FolderFileController::class, 'update']);
        Route::post('/arsip/berkas', [FolderFileController::class, 'store']);
        Route::delete('/arsip/berkas/{folderFile}', [FolderFileController::class, 'destroy']);

        // Import Excel buat masa transisi (spesifikasi poin 12C).
        Route::get('/imports/format', [ImportController::class, 'format']);
        Route::post('/imports/excel', [ImportController::class, 'excel']);

        // Rumus kalibrasi berversi (Keputusan 5). Admin doang — salah ngetik di
        // sini ngubah angka yang masuk sertifikat terakreditasi.
        Route::get('/formulas', [FormulaController::class, 'index']);
        Route::get('/formulas/{formula}/versions', [FormulaController::class, 'versions']);
        // "Sesi tanggal 26 Mei dihitung pakai aturan yang mana?" — pertanyaan yang
        // bikin fitur ini ada, dan beda dari "aturan apa yang dipakai sekarang".
        Route::get('/formulas/{formula}/versi-berlaku', [FormulaController::class, 'versiPadaTanggal']);
        // Terbitin versi baru = bikin versinya + tutup rentang versi sebelumnya,
        // dalam SATU transaksi. Kalau dipisah, ada jeda di mana dua versi
        // sama-sama berlaku buat satu tanggal.
        Route::post('/formulas/{formula}/versions', [FormulaController::class, 'storeVersion']);
        Route::patch('/formula-versions/{formulaVersion}', [FormulaController::class, 'updateVersion']);

        // Riwayat perubahan data (Keputusan 4) — baca-saja, admin doang.
        // Nggak ada POST/PUT/DELETE: baris audit lahir dari perubahan datanya
        // sendiri (trait `Diaudit`), bukan dari request. Riwayat yang bisa ditulis
        // tangan berhenti jadi bukti.
        // `/export` didaftarin SEBELUM yang tanpa suffix biar urutannya jelas.
        Route::get('/audit-logs/export', [AuditLogController::class, 'export'])
            ->middleware('throttle:audit-export');
        Route::get('/audit-logs', [AuditLogController::class, 'index']);

        Route::get('/users', [UserController::class, 'index']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::post('/users/{user}/approve', [UserController::class, 'approve']);
        Route::post('/users/{user}/reject', [UserController::class, 'reject']);
        // Buat kasus yang /forgot-password nggak bisa tolong: emailnya salah ketik.
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword']);
    });
});

/*
| Wewenang tulis super admin: sejak K-49-14 (15 Okt 2026) lewat
| `EnsureUserHasRole::lolosTulisSuperAdmin()`. Grup `role:super_admin` untuk
| `sahkan`/`kembalikan-dari-pengesahan` DICABUT bersama pengesahan (K-50-07).
| `PemisahanWewenang` tetap memblokir super admin dari menyetujui sesi yang
| ikut dia isi (K-30-03).
*/
// Dikerjakan admin (meja depan) DAN super admin (pengendali). Grup saudara
// ini lahir 29 Sep, sebelum K-49-14 membuka tulis lewat middleware; dibiarkan
// berdiri karena perilakunya sama dan memindahkannya cuma mengubah diff.
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:admin,super_admin'])->group(function () {
    // Serah terima alat — peristiwa fisik di meja depan.
    Route::post('/pelacakan/item/{orderItem}/tahap-fisik', [PelacakanController::class, 'tandaiTahapFisik'])
        ->middleware('throttle:pelacakan-tahap');
    // Membagi pekerjaan ke teknisi, personal atau grup.
    Route::post('/penugasan', [PenugasanController::class, 'store'])
        ->middleware('throttle:penugasan-tulis');
});

/*
| Paket CRUD 18 Nov 2026 (docs/perintah-frontend-crud-lengkap.md): kategori alat,
| arsip draf lembar kerja, dan edit/batal penugasan. Satu blok di ujung berkas
| (bukan diselipkan di grup yang sudah ada) supaya diff-nya terpisah dan mudah
| di-rebase. Gerbang: grup luar yang sama dengan semua rute internal
| (`aplikasi:internal` + `role:admin,teknisi,viewer`), lalu `role:` yang lebih
| sempit per kelompok. Super admin lewat `EnsureUserHasRole::lolosTulisSuperAdmin`
| (K-49-14) karena rute-rute ini menerima `admin`/`teknisi`.
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:admin,teknisi,viewer'])->group(function () {
    // Arsip draf: pembuatnya (teknisi) atau Master Data. Teknisi cuma drafnya
    // sendiri -- dijaga di controller (404, bukan 403). `withTrashed()` supaya
    // draf yang SUDAH diarsipkan tetap terbaca (retry idempoten -> 200, bukan
    // 404 yang tak bisa dibedakan dari "tidak ada").
    Route::middleware('role:admin,teknisi')->group(function () {
        Route::post('/calibrations/{calibration}/arsipkan', [ArsipDrafSesiController::class, 'arsipkan'])
            ->withTrashed()
            ->middleware('throttle:sesi-arsip');
    });

    Route::middleware('role:admin')->group(function () {
        Route::post('/calibrations/{calibration}/pulihkan', [ArsipDrafSesiController::class, 'pulihkan'])
            ->withTrashed()
            ->middleware('throttle:sesi-arsip');

        // Kelola kategori alat. Bacanya tetap `GET /categories` (semua role).
        Route::post('/categories', [KategoriKelolaController::class, 'store'])
            ->middleware('throttle:kategori-tulis');
        Route::put('/categories/{kode}', [KategoriKelolaController::class, 'update'])
            ->middleware('throttle:kategori-tulis');
        Route::post('/categories/{kode}/nonaktifkan', [KategoriKelolaController::class, 'nonaktifkan'])
            ->middleware('throttle:kategori-tulis');
        Route::post('/categories/{kode}/aktifkan', [KategoriKelolaController::class, 'aktifkan'])
            ->middleware('throttle:kategori-tulis');
        Route::delete('/categories/{kode}', [KategoriKelolaController::class, 'destroy'])
            ->middleware('throttle:kategori-tulis');

        // Edit & batal penugasan (membuatnya: `POST /penugasan`, grup saudara
        // di atas). Teknisi tetap hanya melaporkan progres.
        Route::put('/penugasan/{penugasan}', [PenugasanController::class, 'update'])
            ->middleware('throttle:penugasan-tulis');
        Route::post('/penugasan/{penugasan}/batalkan', [PenugasanController::class, 'batalkan'])
            ->middleware('throttle:penugasan-tulis');
        // Menutup penugasan yang sudah tuntas (`persen_tuntas` 100). Sebelum
        // QA ronde 2-B tidak ada jalan ke `selesai` sama sekali (R2-2).
        Route::post('/penugasan/{penugasan}/selesaikan', [PenugasanController::class, 'selesaikan'])
            ->middleware('throttle:penugasan-tulis');
    });
});

/*
| Membuka lagi penugasan `selesai`: SUPER ADMIN saja (QA ronde 2-B, R2-2) --
| pesan di `PATCH /penugasan/item/{i}` menjanjikannya ("Minta super admin
| membukanya lagi"). Grup SENDIRI di luar grup `role:admin,teknisi,viewer`,
| alasan yang sama dengan `users/…/nonaktifkan` di atas: `MatriksIzin` menyilang
| SEMUA `role:` yang menempel di sebuah rute, jadi rute super-admin-saja yang
| bersarang di grup luar itu dilaporkan tidak boleh untuk siapa pun. Admin dan
| teknisi mendapat 403 seragam untuk ID mana pun (peran diperiksa sebelum binding).
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:super_admin'])
    ->prefix('penugasan')->group(function () {
        Route::post('/{penugasan}/buka-lagi', [PenugasanController::class, 'bukaLagi'])
            ->middleware('throttle:penugasan-tulis');
    });

/*
| Kode akses lacak SATU alat (keputusan pemilik 4 Des 2026). Admin & super admin, lab sendiri.
| Kode polos hanya dipulangkan sekali oleh POST; GET memberi status + akhiran saja.
| Kontrak: docs/perintah-frontend-lacak-alat.md.
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal', 'role:admin,super_admin'])
    ->prefix('alat-pelanggan/{alat}/kode-akses')->group(function () {
        Route::get('/', [KodeAksesAlatController::class, 'show']);
        Route::post('/', [KodeAksesAlatController::class, 'store'])->middleware('throttle:kode-akses-alat');
        Route::delete('/', [KodeAksesAlatController::class, 'destroy'])->middleware('throttle:kode-akses-alat');
    });

/*
| Akun mandiri yang menunggu persetujuan (keputusan pemilik 5 Des 2026): akun lab dari
| `POST /daftar` dan akun pelanggan dari `POST /pelanggan/v1/masuk/google`. Admin & super
| admin (lewat `EnsureUserHasRole::lolosTulisSuperAdmin`), organisasi sendiri. Token
| aplikasi lab ATAU Studio — daftar ini nanti dikelola dari Sidik Studio.
| Kontrak: docs/perintah-frontend-akun-mandiri.md.
*/
Route::middleware(['auth:sanctum', 'aplikasi:internal,studio', 'role:admin'])
    ->prefix('akun-menunggu')->group(function () {
        Route::get('/', [AkunMenungguController::class, 'index']);
        Route::post('/{user}/setujui', [AkunMenungguController::class, 'setujui'])->middleware('throttle:akun-menunggu-putus');
        Route::post('/{user}/tolak', [AkunMenungguController::class, 'tolak'])->middleware('throttle:akun-menunggu-putus');
    });
