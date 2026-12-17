<?php

namespace App\Providers;

use App\Models\CalibrationSession;
use App\Observers\SesiKabarTahapAlat;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\PenyediaProfilTambahan;
use App\Services\Direktori\DirektoriBercache;
use App\Services\Direktori\DirektoriBerlapis;
use App\Services\Direktori\DirektoriLokalDb;
use App\Services\Direktori\DirektoriPerusahaan;
use App\Services\Direktori\GooglePlacesDirektori;
use App\Services\Direktori\NominatimDirektori;
use App\Services\Direktori\PilihanDriver;
use App\Services\Ocr\Formulir\SumberFormulir;
use App\Services\Push\FcmPengirimPush;
use App\Services\Push\PengirimPush;
use App\Services\Push\PengirimPushMati;
use App\Services\Standar\PenyediaKemampuanMaster;
use App\Services\Studio\Workbook\MemoBerkasMaster;
use App\Services\Studio\Workbook\PenyediaProfilWorkbook;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Pengirim push. BAWAANNYA yang diam — kredensial FCM cuma ada di
        // server yang beneran, sementara mesin developer, CI, dan test nggak
        // punya. Kalau bawaannya yang asli, tiap notifikasi di lingkungan itu
        // melempar, dan yang gagal bukan push-nya doang tapi seluruh aksi yang
        // memicunya: teknisi nyubmit sesi, admin menyetujui.
        //
        // Firebase di proyek ini statusnya sementara. Menggantinya nanti cukup
        // menukar satu baris ini — `via()`, tabel `device_tokens`, dan endpoint
        // pendaftarannya nggak ikut berubah.
        $this->app->bind(PengirimPush::class, function ($app): PengirimPush {
            $projectId = config('services.fcm.project_id');
            $kredensial = config('services.fcm.credentials');

            // KEDUANYA harus ada DAN berkasnya harus beneran ada. Setengah
            // disetel itu keadaan yang paling berbahaya: pengirim asli
            // terbentuk, tiap kirim gagal, dan yang kelihatan cuma "notifikasi
            // HP nggak masuk" tanpa satu error pun yang nunjuk ke sebabnya.
            if (! $projectId || ! $kredensial || ! is_file($kredensial)) {
                return new PengirimPushMati;
            }

            return new FcmPengirimPush(
                $app->make(HttpFactory::class),
                (string) $projectId,
                (string) $kredensial,
                (int) config('services.fcm.timeout', 10),
            );
        });

        // Direktori perusahaan luar. Beda dari push di atas, key yang kosong
        // TIDAK ditukar jadi implementasi diam: dia tetap kelas yang sama,
        // cuma `tersedia()`-nya false, dan controller yang mengubah itu jadi
        // kalimat "belum disetel" buat teknisi.
        //
        // Kenapa nggak dibikin `DirektoriMati` yang mulangin daftar kosong:
        // daftar kosong di layar kebaca "PT-nya nggak ada di direktori", dan
        // teknisi yang percaya itu mendaftarkan ulang perusahaan yang
        // sebenarnya ada — nambah kembar justru lewat fitur yang dipasang buat
        // menguranginya.
        $this->app->bind(DirektoriPerusahaan::class, function (): DirektoriPerusahaan {
            $timeout = (int) config('services.direktori_perusahaan.timeout', 8);

            // Tiap lapis dibungkus cache SENDIRI-SENDIRI, bukan hasil
            // berlapisnya. `DirektoriBerlapis::atribusi()` membaca lapis mana
            // yang menjawab `cari()` terakhir, jadi cache di luar bikin
            // cache-hit memulangkan atribusi `null` — layar berhenti memajang
            // "Powered by Google" tanpa satu pun error. Lihat DirektoriBercache.
            $google = fn (): DirektoriPerusahaan => new DirektoriBercache(
                new GooglePlacesDirektori(
                    config('services.direktori_perusahaan.key'),
                    $timeout,
                ),
            );

            $osm = fn (): DirektoriPerusahaan => new DirektoriBercache(
                new NominatimDirektori(
                    (string) config('services.direktori_perusahaan.user_agent'),
                    $timeout,
                ),
            );

            // Bawaannya `osm`, dan yang NGGAK DIKENALI jatuh ke situ juga —
            // bukan melempar. Salah ketik di `.env` mematikan pendaftaran
            // pelanggan di lapangan, dan itu hukuman yang jauh lebih besar
            // daripada kesalahannya.
            //
            // Kenapa jatuhnya ke OSM dan bukan ke berlapis seperti dulu: lapis
            // berlapis ikut membangun `GooglePlacesDirektori`, jadi satu huruf
            // yang meleset (`osmm`) diam-diam menyalakan lagi jalur yang
            // DITAGIH — persis yang disuruh berhenti. OSM memenuhi dua
            // syaratnya sekaligus: hidup tanpa key, dan nol tagihan.
            //
            // `auto` tetap ada, tapi sekarang harus DISEBUT. Yang didapat:
            // Google duluan — cakupan pabrik Indonesia jauh lebih tebal, dan
            // Text Search punya kuota bebas 5.000 panggilan/bulan — dengan OSM
            // di belakangnya supaya jalurnya nggak pernah mati total. Bayaran
            // yang ditukar: kalau kuota bulanannya lewat, tagihannya jalan.
            // Keputusan sebesar itu layak diketik sendiri, bukan diwarisi dari
            // pemasangan yang lupa menyetel apa-apa.
            // Terjemahan setelan -> driver dikerjakan [PilihanDriver], bukan
            // `match` di sini, karena `GET /api/health` MELAPORKAN hasil yang
            // sama. Dua salinan aturan yang sama cepat atau lambat berbeda,
            // dan yang terbit bukan sekadar laporan yang salah tapi laporan
            // yang dipercaya — health bilang "osm" sementara yang dibangun
            // jalur berbayar.
            $luar = match (PilihanDriver::sekarang()) {
                'google' => $google(),
                'auto' => new DirektoriBerlapis([$google(), $osm()]),
                default => $osm(),
            };

            // Direktori lokal SELALU jadi lapis pertama, apa pun setelan
            // drivernya — dan itu keputusan, bukan kelalaian.
            //
            // Kalau dia cuma nyala lewat nilai driver sendiri (`lokal`),
            // pemasangan yang tidak mengubah apa-apa TIDAK akan memakai data
            // yang sudah susah payah diimpor — padahal itu satu-satunya alasan
            // datanya ada. Bawaan yang mengabaikan isi database sendiri sama
            // buruknya dengan bawaan yang menagih diam-diam.
            //
            // Aman ditaruh di depan karena tiga hal:
            //  1. Nol jaringan, nol kuota, nol tagihan — tidak ada yang bisa
            //     dibuat lebih mahal olehnya.
            //  2. Nol hasil BUKAN jawaban akhir buat `DirektoriBerlapis` (butir
            //     2 aturannya), jadi PT yang tidak ada di sini tetap dicari ke
            //     luar. Cakupan tidak berkurang sedikit pun.
            //  3. Tabel kosong bikin `tersedia()` false, jadi pemasangan yang
            //     belum mengimpor apa-apa berperilaku SAMA PERSIS seperti
            //     sebelum fitur ini ada.
            //
            // Yang ikut didapat: pencarian yang ketemu di sini tidak pernah
            // sampai ke Google, jadi lapis ini justru MENGURANGI request
            // berbayar buat lab yang memilih `auto`.
            //
            // `PilihanDriver::sekarang()` sengaja tetap melaporkan driver LUAR
            // saja, karena yang dijawabnya pertanyaan "lab ini sedang ditagih
            // atau nggak". Keberadaan lapis lokal dilaporkan terpisah di
            // `GET /api/health` — lihat routes/api.php.
            $lokal = new DirektoriLokalDb;

            return $lokal->tersedia()
                ? new DirektoriBerlapis([$lokal, $luar])
                : $luar;
        });

        // Sumber data acuan: SINGLETON, bukan bind. Lingkup versi yang dibuka
        // `denganVersi()` hidup di instance ini, dan kelas `Tabel*` mengambilnya
        // lewat container di tengah hitungan. Instance baru per resolve berarti
        // lingkup yang dibuka pemanggil tidak pernah terlihat oleh tabelnya —
        // hitungan jalan dari JSON tanpa satu pun error. Lihat SumberAcuan.
        $this->app->singleton(SumberAcuan::class);
        $this->app->scoped(PenyediaKemampuanMaster::class);

        // Parameter keputusan metode: satu instance bersama, alasannya sama dengan SumberAcuan:
        // lingkup tanggal yang dibuka pintu hitung (`PenentuVersiAcuan`) hidup di instance ini
        // dan profil membacanya lewat container di tengah hitungan. `scoped`, bukan `singleton`:
        // instance ini juga menyimpan penetapan dari DB (dimuat sekali), dan `scoped` dilepas
        // di akhir tiap request/job antrean (Octane, `queue:work`), jadi proses berumur panjang
        // tidak menahan penetapan yang sudah berubah. Dalam satu request tetap SATU instance.
        $this->app->scoped(ParameterKeputusanMetode::class);
        // Studio Formulir: cache versi berlaku per permintaan (bukan lintas permintaan).
        $this->app->scoped(SumberFormulir::class);
        // Jenis alat berbasis workbook Studio: satu query per organisasi per request.
        $this->app->scoped(PenyediaProfilWorkbook::class);
        $this->app->scoped(MemoBerkasMaster::class);
        $this->app->alias(PenyediaProfilWorkbook::class, PenyediaProfilTambahan::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->rateLimiters();

        // Id di URL harus angka (BUG-13 uji E2E-QA, 18 Nov 2026). Tanpa batasan
        // ini `GET /equipments/1abc` jatuh ke model binding, dan MySQL/TiDB
        // membandingkan `id = '1abc'` sebagai `id = 1` → 200 untuk alat 1.
        // Terparameter, jadi bukan injeksi — tapi seharusnya 404. Satu pola
        // global per nama parameter model; rute di `api_pelanggan.php` memakai
        // nama lain (`alat`, `sertifikat`, …) dan tidak ikut.
        foreach ([
            'calibration', 'certificate', 'customer', 'equipment', 'user', 'standard',
            'order', 'room', 'calibrationMethod', 'folder', 'folderFile', 'worksheetScan',
            // R2-10 (QA ronde 2): `GET /penugasan/1abc` dulu 200 — rute penugasan
            // satu-satunya yang belum ikut.
            'penugasan', 'penugasanItem',
        ] as $parameter) {
            Route::pattern($parameter, '[0-9]+');
        }

        // Kabar perubahan tahap alat ke pelanggan (tahap turunan dari status sesi).
        // Sesi tanpa `order_item_id` berhenti di baris pertama observer.
        CalibrationSession::observe(SesiKabarTahapAlat::class);

        // Bawaan Laravel nunjuk ke route web `password.reset` yang nggak ada di
        // project API-only ini. Diganti deep link ke app Flutter — mobile daftarin
        // scheme `sidik://` biar link di email langsung buka layar reset.
        // Waktu dev MAIL_MAILER=log, jadi linknya nongol di storage/logs/laravel.log.
        ResetPassword::createUrlUsing(fn (object $notifiable, string $token) => sprintf(
            '%s?token=%s&email=%s',
            config('app.reset_password_url'),
            $token,
            urlencode($notifiable->getEmailForPasswordReset()),
        ));
    }

    /**
     * Jatah rate limit DIPISAH per endpoint.
     *
     * Kalau cuma pakai `throttle:5,1` bawaan, semua endpoint publik bakal berbagi
     * satu jatah: buat request tanpa login, Laravel bikin kuncinya dari
     * sha1(domain|ip) — nama route-nya nggak ikut. Akibatnya orang yang salah
     * password beberapa kali langsung kena 429 waktu mau minta reset password,
     * padahal dia belum pernah manggil endpoint itu sama sekali.
     *
     * Dengan limiter bernama, tiap endpoint punya ember sendiri.
     *
     * ## Yang SUDAH LOGIN kena bentuk cacat yang sama, lewat cabang yang lain
     *
     * Paragraf di atas berhenti di cabang tamu, dan itu setengah ceritanya.
     * `resolveRequestSignature()` punya DUA cabang, dan nama route tidak ikut
     * di kedua-duanya:
     *
     *     if ($user = $request->user()) return formatIdentifier($user->getAuthIdentifier());
     *     elseif ($route = $request->route()) return formatIdentifier($route->getDomain().'|'.$request->ip());
     *
     * Jadi `throttle:20,1` di dalam `auth:sanctum` menabung ke SATU counter per
     * user — dipakai bersama dua belas endpoint yang batasnya beda-beda, dari
     * 300/menit sampai 20/menit. Teknisi memindai satu lembar kerja (satu
     * panggilan `crop` PER SEL, jatahnya 300) menghabiskan counter itu, lalu
     * `extract-from-photo` (30) dan semua endpoint 20/menit ikut mati sampai
     * menitnya lewat. Yang muncul di HP-nya "Kebanyakan percobaan" — untuk
     * tombol yang belum pernah dia tekan.
     *
     * Jalur tamu juga masih menyisakan empat: halaman verifikasi QR dan tombol
     * unduhnya berbagi ember, jadi pelanggan yang membuka sertifikatnya sebelas
     * kali menemukan tombol unduhnya mati tanpa pernah menekannya.
     *
     * Angkanya TIDAK diubah satu pun di sini — yang diperbaiki cuma embernya.
     * Dijaga `JatahThrottleTerpisahPerEndpointTest`.
     *
     * ## Kenapa yang sudah login dikunci per ORANG, bukan per IP
     *
     * Sepuluh teknisi satu lab keluar lewat satu alamat IP. Kunci per-IP di
     * jalur yang sudah login berarti teknisi pertama yang sibuk mengunci
     * sembilan temannya — jatah yang benar per-orang jadi dibagi sepuluh tanpa
     * ada yang tahu sebabnya. Yang tamu tetap per-IP: di sana memang tidak ada
     * orang yang bisa dihitung.
     */
    private function rateLimiters(): void
    {
        $perMenit = fn (string $nama, int $jumlah) => RateLimiter::for(
            $nama,
            fn (Request $request) => Limit::perMinute($jumlah)
                ->by($nama.'|'.$request->ip())
                ->response(fn () => response()->json([
                    'message' => 'Kebanyakan percobaan. Tunggu sebentar, terus coba lagi.',
                ], 429)),
        );

        // Login dikunci per AKUN + IP, bukan per IP saja — keputusan pemilik
        // proyek, 3 Okt 2026. Satu lab keluar lewat satu IP publik kantor;
        // dengan kunci per-IP, orang ke-11 yang masuk dalam semenit ditolak 429
        // walau sandinya benar (dibuktikan simulasi S1b,
        // `tests/Simulasi/SimulasiLabSerentakTest.php`). Perlindungan tebak
        // sandi tetap ada: satu akun tetap cuma dapat 10 percobaan per menit
        // dari satu IP.
        //
        // Yang SENGAJA dilepas: satu IP sekarang bisa mencoba satu sandi ke
        // banyak akun (password spraying) sebanyak 10 per akun per menit,
        // bukan 10 total. Diterima karena akun internal cuma belasan.
        //
        // `identifier` dikecilkan & dipangkas: MySQL membandingkan email dan
        // ID pegawai tanpa peduli huruf besar, jadi tanpa itu `Admin@…` dan
        // `admin@…` jadi dua ember untuk akun yang sama.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)
            ->by('login|'.Str::lower(trim(self::teksMasukan($request->input('identifier')))).'|'.$request->ip())
            ->response(fn () => response()->json([
                'message' => 'Kebanyakan percobaan. Tunggu sebentar, terus coba lagi.',
            ], 429)));
        $perMenit('password-reset', 5);

        // `POST /daftar` karyawan lab (keputusan pemilik 5 Des 2026): publik dan tiap
        // panggilan sah menambah antrean admin, jadi 5/JAM per IP — angka di kontrak.
        RateLimiter::for('daftar-lab', fn (Request $request) => Limit::perHour(5)
            ->by('daftar-lab|'.$request->ip())
            ->response(fn () => response()->json([
                'kode' => 'terlalu_sering',
                'message' => 'Terlalu banyak pendaftaran dari jaringan ini. Coba lagi nanti.',
            ], 429)));

        // --- Modul pelanggan (02-SRS NFR-02) ---------------------------------
        //
        // Angkanya dari NFR-02, bukan dikarang: masuk 10/menit per IP, OTP 5 per
        // 15 menit per AKUN. Jatah `daftar` 5/jam ikut hilang bersama rutenya —
        // akun pelanggan sekarang lahir dari undangan, bukan pendaftaran
        // mandiri (AGENTS.md §Akun Lahir dari Undangan).
        //
        // Yang OTP dikunci per akun, bukan per IP, dan bedanya menentukan:
        // throttle per IP dilewati dengan ganti jaringan, sementara yang
        // menahan penebakan OTP justru harus menempel ke akun yang ditebak.
        // Penguncian kerasnya sendiri ada di baris `otp_pelanggan`
        // (`percobaan`, `dikunci_sampai`); limiter ini lapis pertamanya.

        // Bukan lewat `$perMenit`: balasan bawaannya tidak punya `kode`, dan
        // 03-SDD §7 mewajibkan tiap error non-422 di jalur pelanggan punya kode
        // stabil — aplikasi yang sudah terpasang bercabang pada kode itu, bukan
        // pada kalimat Indonesianya.
        //
        // Ini lapis per-IP. Penguncian per EMAIL sesudah 5 kegagalan
        // (REQ-AUTH-10) ada di `AuthPelangganController::masuk()`; dua-duanya
        // perlu karena yang satu menahan banjir dari satu jaringan dan yang
        // lain menahan penebakan satu akun dari banyak jaringan.
        RateLimiter::for('pelanggan-masuk', fn (Request $request) => Limit::perMinute(10)
            ->by('pelanggan-masuk|'.$request->ip())
            ->response(fn () => response()->json([
                'kode' => 'terlalu_sering',
                'message' => 'Terlalu banyak percobaan masuk. Tunggu sebentar, lalu coba lagi.',
            ], 429)));

        // Dua ember OTP yang TERPISAH, dan pemisahannya bukan kerapian.
        //
        // Waktu keduanya satu ember, dua hal patah sekaligus dan dua-duanya
        // ketahuan dari test, bukan dari teori:
        //
        // 1. Penyerang yang menebak kode ikut menghabiskan jatah "kirim ulang"
        //    milik korban — korban jadi tidak bisa minta kode baru gara-gara
        //    ditembaki orang lain.
        // 2. Sebaliknya, orang yang menekan "kirim ulang" tiga kali (karena
        //    emailnya belum sampai) menghabiskan jatah tebakannya sendiri, lalu
        //    kena 429 pada percobaan pertama kode yang benar.
        //
        // Yang MENEGAKKAN NFR-02 ("OTP 5/15 menit per akun") itu penguncian di
        // baris `otp_pelanggan` — `percobaan` + `dikunci_sampai`, lihat
        // `KodeOtp::periksa()`. Dia menghitung percobaan SALAH saja, menempel ke
        // akun, dan tersimpan di database jadi tidak hilang waktu cache dibuang.
        // Dua limiter di bawah pagar luarnya, bukan penggantinya — makanya
        // ambang `periksa` sengaja LEBIH LONGGAR dari 5: kalau lebih ketat, dia
        // menutupi kunci yang sebenarnya dan `otp_terkunci` tidak pernah
        // terbaca aplikasi.
        $emberOtp = fn (string $nama, int $menit, int $jumlah, string $pesan) => RateLimiter::for(
            $nama,
            fn (Request $request) => Limit::perMinutes($menit, $jumlah)
                ->by($nama.'|'.Str::lower(self::teksMasukan($request->input('email')) ?: (string) $request->ip()))
                ->response(fn () => response()->json(['kode' => 'terlalu_sering', 'message' => $pesan], 429)),
        );

        // MEMERIKSA kode. Kuncinya yang sebenarnya di database (5 salah).
        $emberOtp('pelanggan-otp-periksa', 15, 10, 'Terlalu banyak percobaan kode. Coba lagi beberapa menit lagi.');

        // MENGIRIM kode. Ini jalur yang bisa dipakai membanjiri email orang
        // lain, dan tidak ada penghitung di database yang menahannya — jadi
        // justru di sini embernya ketat.
        $emberOtp('pelanggan-otp-kirim', 15, 3, 'Terlalu banyak permintaan kode. Coba lagi beberapa menit lagi.');

        // Menukar kode undangan itu jalur TEBAKAN: kodenya 8 simbol dan tidak
        // ada penghitung di database yang menahannya (beda dari OTP, yang
        // punya `percobaan` di barisnya sendiri). Jadi embernya ketat, dan
        // dikunci per EMAIL — per IP dilewati cukup dengan ganti jaringan.
        $emberOtp('pelanggan-undangan-tukar', 15, 10, 'Terlalu banyak percobaan kode undangan. Coba lagi beberapa menit lagi.');

        // Ganti sandi BUKAN jalur OTP: dia sudah di balik token, jadi dikunci
        // per ORANG. Dikunci per IP bikin satu kantor di belakang satu NAT
        // saling menghabiskan jatah.
        RateLimiter::for('pelanggan-sandi', fn (Request $request) => Limit::perMinute(5)
            ->by('pelanggan-sandi|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn () => response()->json([
                'kode' => 'terlalu_sering',
                'message' => 'Terlalu banyak percobaan. Tunggu sebentar, lalu coba lagi.',
            ], 429)));

        // Jalur yang SUDAH LOGIN — dikunci per orang, bukan per IP.
        //
        // `?? $request->ip()` cuma jaring pengaman: rute-rute ini semuanya di
        // balik `auth:sanctum`, jadi `user()` tidak pernah null di sana. Kalau
        // suatu hari salah satunya dipindah ke luar, dia jatuh ke per-IP —
        // bukan ke satu ember global untuk semua orang.
        $perMenitPengguna = fn (string $nama, int $jumlah) => RateLimiter::for(
            $nama,
            fn (Request $request) => Limit::perMinute($jumlah)
                ->by($nama.'|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
                ->response(fn () => response()->json([
                    'message' => 'Kebanyakan percobaan. Tunggu sebentar, terus coba lagi.',
                ], 429)),
        );

        // Angkanya persis seperti sebelum perbaikan ini — lihat riwayat git
        // kalau ada yang perlu disetel ulang; menyetelnya di sini keputusan
        // terpisah, bukan bagian dari perbaikan embernya.
        // Sisi LAB modul pelanggan (M1-05). Dikunci per ADMIN, bukan per IP:
        // satu lab duduk di belakang satu IP kantor, jadi kunci per IP bikin
        // admin saling menghabiskan jatah waktu antrean sedang ramai.
        //
        // Angkanya longgar dengan sengaja — ini pagar terhadap skrip yang lepas
        // kendali, bukan terhadap admin yang memang sedang memproses antrean.
        $perMenitPengguna('pelanggan-putus-pengajuan', 30);
        $perMenitPengguna('pelanggan-undang', 20);

        // Kode akses lacak satu alat, sisi lab (4 Des 2026): buat/cabut per admin.
        $perMenitPengguna('kode-akses-alat', 20);

        // Memutus akun mandiri yang menunggu (5 Des 2026): per admin, longgar.
        $perMenitPengguna('akun-menunggu-putus', 30);

        // Lacak alat perusahaan sendiri, SUDAH LOGIN (keputusan pemilik 5 Des 2026; lacak
        // tanpa login 4 Des dicabut bersama ember per-IP dan ember unduh bertanda tangannya).
        // Per ORANG, longgar: ini kolom cari, bukan jalur tebakan.
        RateLimiter::for('pelanggan-lacak', fn (Request $request) => Limit::perMinute(30)
            ->by('pelanggan-lacak|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn () => response()->json([
                'kode' => 'terlalu_sering',
                'message' => 'Terlalu banyak pencarian. Tunggu sebentar, lalu coba lagi.',
            ], 429)));

        // Mencabut anggota perusahaan pelanggan dari aplikasi lab (18 Nov 2026,
        // menggantikan panel web). Memutus akses orang, jadi per akun dan longgar
        // buat admin yang memproses beberapa orang sekaligus.
        $perMenitPengguna('pelanggan-cabut-anggota', 30);

        // Tab "Alat" di detail Pelanggan dan riwayat sertifikat satu alat (kursor).
        // Baca, digulir dengan jempol: 60/menit per akun, ember terpisah supaya
        // menggulir riwayat tidak menghabiskan jatah daftar alat (dan sebaliknya).
        $perMenitPengguna('alat-pelanggan-lab', 60);
        $perMenitPengguna('riwayat-sertifikat-alat', 60);

        // Memindahkan alat (+ sertifikat) antar PT: aksi jarang, mengubah siapa yang
        // melihat dokumen terbit. 10/menit per akun, pratinjau ikut dihitung.
        $perMenitPengguna('pindah-alat-pelanggan', 10);

        // Akun internal lab oleh SUPER ADMIN (18 Nov 2026): menonaktifkan/mengaktifkan
        // memutus atau memulihkan akses orang (30/menit per akun, satu ember untuk
        // dua rute); MEMBUAT akun admin jarang dan menerima sandi awal di badan
        // permintaan, jadi jauh lebih ketat.
        $perMenitPengguna('akun-lab-status', 30);
        $perMenitPengguna('akun-lab-buat', 10);

        // Saklar fitur lab oleh Super Admin (paket OPS-KODE): aksi jarang yang
        // mengubah perilaku seluruh lab, jadi sempit. Hanya rute tulisnya.
        $perMenitPengguna('fitur-saklar', 20);

        // Sisi PELANGGAN: PIC utama mengundang anggotanya sendiri. Lebih ketat
        // dari jalur admin lab — tiap undangan mengirim email ke alamat yang
        // DIKETIK pemanggil, jadi ini jalur yang bisa dipakai membanjiri orang
        // lain, dan pemanggilnya bukan pegawai lab.
        $perMenitPengguna('pelanggan-undang-anggota', 5);

        // Ganti sandi SENDIRI akun lab (`POST /me/ganti-sandi`). Sempit: satu-satunya
        // rute lab yang menerima tebakan sandi lama dari pemegang token. 5/menit per
        // akun = angka yang sama dengan `pelanggan-sandi`. Ember sendiri supaya
        // tebakan yang gagal tidak memakan jatah tulis lain (dan sebaliknya).
        $perMenitPengguna('ganti-sandi-lab', 5);

        $perMenitPengguna('laporan-export', 20);
        $perMenitPengguna('pratinjau-hitung', 120);
        $perMenitPengguna('pratinjau-autoclave', 120);
        $perMenitPengguna('ekstrak-foto', 30);
        $perMenitPengguna('pindai-lembar', 60);
        $perMenitPengguna('pindai-crop', 300);
        $perMenitPengguna('dokumen-baca', 30);
        // OCR awan: ada biaya per panggilan dan satu foto halaman penuh, jadi
        // jauh lebih ketat dari `dokumen-baca`. Batas per lembar ada di
        // controller (dihitung dari log), ini hanya pagar kecepatan per akun.
        $perMenitPengguna('ocr-halaman', 6);
        // Jejak pindai (`GET /v1/pindai-lembar/jejak`, super_admin, baca saja).
        $perMenitPengguna('pindai-jejak', 30);
        // Pindai lembar tulisan tangan lewat Gemini (`POST /v1/pindai-lembar`): berbayar per panggilan,
        // 10/menit per akun (pemilik 4 Des 2026: hemat, tidak membuat server macet).
        // Jawaban 429 membawa `kode` supaya HP jatuh ke ML Kit, bukan buntu.
        RateLimiter::for('pindai-lembar-awan', fn (Request $request) => Limit::perMinute(10)
            ->by('pindai-lembar-awan|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn () => response()->json([
                'message' => 'Terlalu sering memindai lewat awan. Tunggu sebentar, atau baca di HP.',
                'kode' => 'terlalu_sering',
            ], 429)));
        // OCR awan atas potongan sel: satu permintaan = beberapa gambar (sampai 16 per panggilan Google),
        // jadi batasnya lebih ketat; jatah per lembar tetap dihitung dari log di controller.
        $perMenitPengguna('ocr-sel-awan', 4);
        // OCR awan atas potongan sel yang DIUNGGAH HP (`POST /ocr/sel-awan`). Ember sendiri, terpisah dari
        // `ocr-sel-awan`: dua jalur berbeda, jadi satu akun bisa memakai keduanya (paling banyak 8/menit
        // gabungan). Jawaban 429 membawa `kode` dan `fallback_manual` seperti semua galat jalur ini, supaya klien
        // jatuh ke pembaca di HP, bukan buntu.
        RateLimiter::for('ocr-sel-unggah', fn (Request $request) => Limit::perMinute(4)
            ->by('ocr-sel-unggah|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn () => response()->json([
                'message' => 'Terlalu sering membaca lewat awan. Tunggu sebentar, atau baca di HP.',
                'kode' => 'terlalu_sering',
                'fallback_manual' => true,
            ], 429)));
        $perMenitPengguna('dokumen-bacaan', 120);
        $perMenitPengguna('dokumen-koreksi', 120);
        $perMenitPengguna('sertifikat-kirim-email', 20);
        $perMenitPengguna('sertifikat-catat-whatsapp', 20);
        $perMenitPengguna('audit-export', 20);
        // Limiter `pengesahan` & `pengesahan-balik` dicabut bersama pengesahan (K-50-07).
        // Tulis alur pekerjaan lapangan (paket 29 Sep): pembagian tugas, laporan
        // progres, tanda "sudah dilihat", dan serah terima fisik alat. Lebih
        // longgar dari penerbitan karena teknisi melaporkan progres per baris
        // dan membuka banyak tugas berturut-turut; ember dipisah supaya
        // rentetan laporan progres tidak menghabiskan jatah serah terima meja
        // depan.
        $perMenitPengguna('penugasan-tulis', 60);
        $perMenitPengguna('pelacakan-tahap', 60);
        // Paket CRUD 18 Nov 2026. Kategori: aksi Master Data yang jarang dan
        // bernilai master (nama dipakai alat) -- sempit. Arsip draf: teknisi
        // membersihkan beberapa draf berturut-turut -- longgar; ember sendiri
        // supaya tidak memakan jatah tulis lain.
        $perMenitPengguna('kategori-tulis', 30);
        $perMenitPengguna('sesi-arsip', 60);
        // Telusuri No. Sertifikat (baca; diketik per huruf di HP).
        $perMenitPengguna('sertifikat-telusuri', 60);
        // Garis waktu arsip, sisi lab dan sisi pelanggan (ember terpisah). Baca;
        // satu ketukan = satu tingkat, dan pencarian `q` bisa diketik per huruf.
        $perMenitPengguna('arsip-garis-waktu', 60);
        $perMenitPengguna('pelanggan-garis-waktu', 60);
        // Sembunyikan/tampilkan sesi di Riwayat (§47). Cuma preferensi tampilan,
        // jadi longgar — orang yang merapikan daftarnya menekan banyak baris
        // berturut-turut. Ember sendiri supaya tidak memakan jatah tulis lain.
        $perMenitPengguna('riwayat-sembunyikan', 60);
        // Unduh PDF sertifikat dari app pelanggan. Tiap unduhan membaca berkas
        // dari disk arsip; 30 per menit longgar buat manusia yang mengunduh
        // satu-satu, dan menahan skrip yang menyedot seluruh arsip sekaligus.
        $perMenitPengguna('pelanggan-unduh', 30);
        // Tulis di modul permintaan kalibrasi (ajuan, batal, pesan) & saklar
        // notifikasi. Per pengguna: satu perusahaan di belakang satu IP kantor,
        // jadi kunci per IP bikin rekan sekantor saling menghabiskan jatah.
        $perMenitPengguna('pelanggan-permintaan-tulis', 30);
        $perMenitPengguna('pelanggan-preferensi', 30);
        // Sisi LAB: terima/tolak dan balas pesan. Longgar — admin yang memproses
        // antrean banyak sekaligus tetap aman; yang dijaga skrip yang lepas.
        $perMenitPengguna('permintaan-putus', 60);
        $perMenitPengguna('permintaan-pesan', 60);
        // Revisi & pembatalan sertifikat (§38). Revisi melahirkan nomor
        // `-R<n>` dan PDF baru; batal final. Ketat seperti pengesahan — dua
        // aksi ini mengubah status dokumen yang sudah di tangan pelanggan.
        $perMenitPengguna('sertifikat-ubah', 20);
        // Koreksi pelanggan sisi lab (terima/tolak) & jadwal/alat-tiba
        // permintaan — longgar seperti `permintaan-putus`.
        $perMenitPengguna('koreksi-putus', 60);
        // Sisi PELANGGAN: ajuan koreksi, ubah alat, unggah/hapus foto.
        // Foto dipisah — tiap unggahan menulis ke disk arsip.
        $perMenitPengguna('pelanggan-koreksi', 20);
        $perMenitPengguna('pelanggan-alat-tulis', 30);
        $perMenitPengguna('pelanggan-foto', 30);
        // Sidik Studio — baca Workbook Alat (S1b). Grid "Asli Excel" memuat sel
        // per halaman 500 baris saat digulir, jadi longgar; tiap halaman
        // mengurai JSON sel satu lembar, jadi tetap berpagar terhadap skrip
        // yang menyedot semua workbook sekaligus.
        $perMenitPengguna('studio-baca', 300);
        // Alur versi data acuan (T2.3): ajukan/tolak/sahkan — aksi jarang,
        // ketat. Simulasi menghitung ulang SEMUA sesi profil itu: lebih ketat.
        $perMenitPengguna('data-acuan-tulis', 20);
        $perMenitPengguna('data-acuan-simulasi', 6);
        // Studio Tahap 1 — catat/setujui/tarik penetapan keputusan metode: aksi jarang.
        $perMenitPengguna('studio-parameter-tulis', 20);
        // Studio — tambah/ubah/hapus-lunak ALAT (26 Nov 2026). Satu akun, tapi
        // klien bisa menambah alat berurutan dari lembar; longgar untuk itu,
        // tetap berpagar terhadap skrip. Limiter yang tak terdaftar = tanpa batas.
        $perMenitPengguna('studio-alat-tulis', 60);
        // Studio P1 pengelolaan (6 Des 2026): tulis pengguna & pelanggan lewat
        // `/studio/*`. Satu akun, aksi manual per baris — longgar tapi berpagar.
        // CMC lebih ketat: tiap tulisan mengubah angka yang dipakai sertifikat baru.
        $perMenitPengguna('studio-kelola-tulis', 60);
        $perMenitPengguna('studio-kemampuan-tulis', 20);
        // Rumus berversi + setelan Studio (11 Des 2026): ember sendiri supaya tidak menambah beban ember `studio-kelola-tulis`.
        $perMenitPengguna('studio-rumus-tulis', 60);
        // Uji alur penuh (10 Des 2026): tiap panggilan merender PDF sungguhan; ketat.
        $perMenitPengguna('studio-uji-alur', 6);
        // Studio Lembar kerja alat (16 Des 2026): simpan/kembalikan bentuk lembar; ember sendiri supaya tidak memakan jatah `studio-kelola-tulis`.
        $perMenitPengguna('studio-lembar-tulis', 30);
        // Standar acuan per alat (9 Des 2026): tiap simpan mengubah lembar kerja sesi BARU; aksi jarang.
        $perMenitPengguna('studio-standar-alat-tulis', 20);
        // Studio sunting sel Data Acuan: satu ketukan = satu sel; longgar untuk pengetikan beruntun, tetap berpagar.
        $perMenitPengguna('studio-acuan-tulis', 120);
        // Studio ganti sandi sendiri: tebakan sandi lama dibatasi per akun, ember terpisah dari app lab.
        $perMenitPengguna('studio-ganti-sandi', 5);
        // Gerbang menu "Master Excel" (16 Des 2026): tebakan sandi akun dibatasi per akun, ember sendiri.
        $perMenitPengguna('studio-kunci-master', 5);
        // Buka berkas Excel bersandi di browser (dekripsi di server, tanpa menyimpan): berat, ember sendiri.
        $perMenitPengguna('studio-buka-terkunci', 6);
        // Aktivasi Lembar Hitung: tiap panggilan mengadu semua sesi Micrometer lab (berat); ember sendiri.
        $perMenitPengguna('studio-aktifkan-lembar', 6);
        // Studio alur versi Data Acuan (ajukan/tolak/aktifkan; simulasi lebih berat) — ember sendiri
        // supaya sunting sel beruntun tidak menghabiskan jatah pengesahan, dan sebaliknya.
        $perMenitPengguna('studio-acuan-alur', 20);
        $perMenitPengguna('studio-acuan-simulasi', 6);
        // Studio tahap C — hitung ulang workbook (±0,5–3 s CPU & ±250 MB per
        // panggilan). Klien memanggil sesudah edit, bukan per ketukan.
        // Ember & kunci sama dengan `$perMenitPengguna`, tapi 429-nya MEMBAWA
        // header throttle Laravel (`Retry-After` detik, `X-RateLimit-*`) —
        // callback bersama di atas membuangnya, dan klien Studio perlu tahu
        // kapan boleh mencoba lagi (tinjau C #3/#6, kontrak §16).
        RateLimiter::for('studio-hitung', fn (Request $request) => Limit::perMinute(30)
            ->by('studio-hitung|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn (Request $request, array $header) => response()->json([
                'message' => 'Kebanyakan percobaan. Tunggu sebentar, terus coba lagi.',
            ], 429, $header)));
        // Studio — unggah master lewat API (K-50-12). Tiap impor membaca seluruh
        // workbook (ratusan MB RAM di container 512 MB bersama worker), jadi
        // ketat; ditambah kunci satu-impor-sekali-jalan di controller.
        // Sinkron kerja bareng: klien memanggil tiap beberapa detik.
        RateLimiter::for('studio-bareng', fn (Request $request) => Limit::perMinute(40)->by('studio-bareng|'.$request->user()?->id));
        RateLimiter::for('studio-impor', fn (Request $request) => Limit::perMinute(6)
            ->by('studio-impor|'.($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response(fn (Request $request, array $header) => response()->json([
                'message' => 'Kebanyakan unggahan. Tunggu sebentar, terus coba lagi.',
            ], 429, $header)));

        // Sisa jalur tamu di API — tetap per-IP, dan tetap membalas JSON.
        // Formulir hapus akun di halaman PUBLIK (REQ-PRV-03). Ketat: dia
        // mengirim email ke admin lab berdasarkan alamat yang diketik
        // pengunjung, jadi ini jalur yang bisa dipakai membanjiri kotak masuk
        // lab dari luar tanpa akun sama sekali.
        $perMenit('hapus-akun-web', 3);

        $perMenit('versi-aplikasi', 60);
        $perMenit('verifikasi-json', 30);

        // Dua halaman WEB publik (QR sertifikat discan orang luar pakai browser).
        //
        // Sengaja TANPA `->response()` JSON: yang membukanya browser, bukan
        // aplikasi kita. Tanpa callback, Laravel melempar
        // `ThrottleRequestsException` dan merendernya sebagai halaman 429 biasa
        // — persis perilaku sebelum perbaikan ini. Yang berubah cuma embernya.
        $perMenitTamuHalaman = fn (string $nama, int $jumlah) => RateLimiter::for(
            $nama,
            fn (Request $request) => Limit::perMinute($jumlah)->by($nama.'|'.$request->ip()),
        );

        $perMenitTamuHalaman('verifikasi-halaman', 30);
        $perMenitTamuHalaman('verifikasi-unduh', 10);

        // Direktori perusahaan luar — dihitung GLOBAL, bukan per-IP.
        //
        // Ini satu-satunya limiter di berkas ini yang begitu, dan sengaja.
        // Yang dijaga bukan pemakai kita, tapi KEWAJIBAN KITA ke penyedianya:
        // Nominatim itu layanan sukarela yang menuntut maksimal satu permintaan
        // per detik dari satu pemakai, dan yang dia hitung server ini —
        // bukan teknisi yang menekan tombolnya.
        //
        // Dibatasi per-IP seperti yang lain, sepuluh teknisi yang mencari
        // bareng jadi sepuluh permintaan sedetik, dan yang diblokir alamat IP
        // server lab — semua orang sekaligus, tanpa peringatan.
        //
        // 30/menit = satu per dua detik, separuh dari batasnya. Sisanya buat
        // gelombang pendek yang nggak terhindarkan.
        RateLimiter::for('direktori-luar', fn () => Limit::perMinute(30)
            ->by('direktori-luar')
            ->response(fn () => response()->json([
                'message' => 'Pencarian direktori lagi ramai. Tunggu sebentar, '
                    .'atau ketik nama & alamatnya manual.',
            ], 429)));
    }

    /**
     * Masukan untuk KUNCI limiter: teks apa adanya, atau '' kalau bukan teks.
     *
     * Limiter berjalan SEBELUM validasi, jadi `(string) $request->input(...)`
     * pada `{"identifier":["a"]}` melempar "Array to string conversion" → 500
     * di pintu publik (BUG-4 uji E2E-QA, 18 Nov 2026). Nilai yang bukan teks
     * tidak dicocokkan ke akun mana pun; validasi di belakangnya yang
     * menjawab 422.
     */
    private static function teksMasukan(mixed $nilai): string
    {
        return is_string($nilai) ? $nilai : '';
    }
}
