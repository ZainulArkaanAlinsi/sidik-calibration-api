<?php

namespace Tests;

use App\Models\CalibrationSession;
use App\Models\User;
use App\Services\Acuan\ParameterKeputusanMetode;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use Concerns\AcuanDariDbUntukParitas;

    protected function setUp(): void
    {
        parent::setUp();

        // Pembaca parameter keputusan metode tanpa tanggal/lingkup memakai hari ini di produksi; di tes dipatok ke 2000-01-01
        // (sebelum semua penetapan = perilaku bawaan lama) supaya tes yang memanggil kalkulator langsung deterministik.
        ParameterKeputusanMetode::tanggalTanpaLingkupUntukUji('2000-01-01');

        // Mesin dev menyimpan sandi master di env; test harus tetap lewat prompt/fixture sendiri.
        putenv('SIDIK_MASTER_SANDI');

        // Livewire menyimpan status "sudah merender komponen" di properti STATIS (SupportAutoInjectedAssets),
        // yang hidup melewati pergantian aplikasi antar-test. Test yang menyentuh panel Filament (mis.
        // SuperAdminAksesTest) meninggalkannya true, lalu GET halaman biasa di test berikutnya disuntiki
        // blok "Livewire Styles/Scripts" di request PERTAMA saja (request kedua kosong karena singleton
        // FrontendAssets sudah menandainya) — kebocoran urutan, bukan bug halamannya. `flushState()` adalah
        // kait resmi Livewire (dipakai Livewire::test) untuk mengosongkan semuanya.
        if ($this->app->bound('livewire')) {
            $this->app->make('livewire')->flushState();
        }

        // Alat uji waktu: `SIDIK_UJI_HARI_INI=2026-12-11 php artisan test --filter=...` membekukan "sekarang" supaya
        // tes yang bertanggal relatif (now()/today()) terbukti tidak bergantung pada hari jalannya. Dipakai sesudah
        // keputusan pemilik 9 Des 2026 (penetapan ikut master berlaku mulai 2026-12-10). Kosong = jam asli.
        if (($hariUji = getenv('SIDIK_UJI_HARI_INI')) !== false && $hariUji !== '') {
            Carbon::setTestNow($hariUji.' 09:00:00');
        }

        // Alamat penyedia AI dipatok ke alamat resminya, apa pun isi shell-nya.
        //
        // `env()` bukan cuma baca `.env`: variabel yang udah ada di lingkungan
        // shell menang duluan. Sebagian alat baris perintah (termasuk CLI
        // Claude) nyetel `ANTHROPIC_BASE_URL` ke proxy lokal
        // `http://127.0.0.1:8787` buat dirinya sendiri, dan begitu test
        // dijalanin dari terminal yang sama, `Http::fake(['api.anthropic.com/*'
        // => ...])` nggak kena — yang ditembak host lain, beneran lewat
        // jaringan.
        //
        // Gejalanya nyesatin total: sepuluh test di WorksheetExtractionTest
        // gagal 422 "Layanan AI menolak permintaan", persis kayak ada logika
        // penolakan yang rusak, padahal yang kejadian cuma permintaannya lolos
        // dari fake. Dan gagalnya cuma di mesin yang kebetulan punya variabel
        // itu, jadi orang berikutnya bakal ngeliat suite hijau dan mengira
        // temuan sebelumnya salah.
        //
        // Ditaruh di `Config`, bukan di `<env>` phpunit.xml, karena `<env>`
        // nggak bisa ngalahin nilai yang udah nangkring di `$_SERVER`.
        Config::set('services.anthropic.base_url', 'https://api.anthropic.com');
        Config::set('services.gemini.base_url', 'https://generativelanguage.googleapis.com');

        // Disk `local` dipalsuin buat SEMUA test, bukan per berkas.
        //
        // phpunit.xml nyetel `QUEUE_CONNECTION=sync`, jadi `GenerateCertificate`
        // jalan langsung di tengah test dan nulis PDF beneran ke
        // `storage/app/private/certificates/`. Nama berkasnya `qr_token` acak,
        // jadi nggak ada yang ketimpa — tiap kali suite jalan, folder itu numpuk
        // ~99 PDF (@1,3 MB) dan nggak pernah dibersihin. Kekumpul 8.647 berkas /
        // 11 GB sebelum ketahuan.
        //
        // Empat belas berkas test kena, sebagian udah manggil
        // `Storage::fake('local')` sendiri dan sebagian belum. Nambal satu-satu
        // cuma nunda masalahnya: test sertifikat berikutnya yang ditulis orang
        // lain bakal bocor lagi kecuali dia inget manggil fake-nya. Ditaruh di
        // sini biar bocornya nggak bisa balik.
        //
        // `Storage::fake()` ngarahin disk ke folder sementara dan ngosongin
        // isinya tiap test, jadi test yang emang baca-balik PDF-nya tetap jalan
        // — yang beda cuma tempat nulisnya.
        Storage::fake('local');

        // Disk `arsip` ikut dipalsuin, bukan cuma `local`.
        //
        // Di produksi dua-duanya bisa nunjuk ke tempat yang sama (selama
        // ARSIP_DRIVER masih `local`), tapi `Storage::fake()` NGGAK begitu: dia
        // ngeganti disk yang disebut dengan folder sementara sendiri. Kelewat
        // satu, berkas yang ditulis test bocor ke storage/app/private beneran —
        // persis kebocoran yang komentar di atas ada buat mencegahnya.
        Storage::fake('arsip');

        // Vite dimatikan buat SEMUA test.
        //
        // Sejak panel admin punya tema kustom (`->viteTheme(...)`, 26 Agt 2026),
        // Filament menuntut `public/build/manifest.json` waktu merender halaman
        // panel mana pun. Manifest itu hasil `npm run build`, dan test nggak
        // pernah — dan nggak boleh — bergantung pada aset yang sudah dibangun:
        // CI cuma menyiapkan PHP, nggak ada Node di sana.
        //
        // Tanpa baris ini, lima test di `FilamentAccessTest` jatuh ke 500
        // `ViteManifestNotFoundException`. Bentuk gagalnya nyesatin — kelihatan
        // seperti halaman panelnya yang rusak, padahal yang kurang cuma berkas
        // build.
        //
        // Yang HILANG karena ini: nggak ada test yang lagi memeriksa aset
        // beneran kebangun. Penjaganya pindah ke tempat yang lebih tepat —
        // `npm run build` di tahap `aset` Dockerfile, yang gagal keras waktu
        // build kalau temanya nggak bisa dikompilasi.
        $this->withoutVite();

        $this->pasangAcuanDbUntukParitas();
    }

    /**
     * Bertindak sebagai AKUN STUDIO (K-50-12): `STUDIO_AKUN` disetel ke email
     * user ini dan tokennya hanya berability `studio` (tanpa `internal`) --
     * persis token yang diterbitkan login Studio. Rute `/api/studio/*` hanya
     * menerima ini; `actingAs()` biasa (sesi/token lab) dijawab 403.
     */
    protected function sebagaiStudio(User $user): static
    {
        config(['studio.akun' => strtolower((string) $user->email)]);
        Sanctum::actingAs($user, ['studio']);

        return $this;
    }

    /**
     * Bertindak sebagai admin pemeriksa yang TIDAK ikut mengisi sesi ini.
     *
     * Sejak K-30-03 (1 Okt 2026) pengisi lembar tidak bisa menyetujui sesinya
     * sendiri. Sesi contoh dari seeder diisi admin seeder, jadi test sertifikat
     * yang dulu menyetujuinya dengan admin yang sama sekarang lewat orang kedua
     * di organisasi yang sama — persis yang harus terjadi di lab.
     */
    protected function sebagaiPemeriksaLain(CalibrationSession $sesi): static
    {
        $pemeriksa = User::query()
            ->where('organization_id', $sesi->organization_id)
            ->where('role', User::ROLE_ADMIN)
            ->where('status', User::STATUS_AKTIF)
            ->whereKeyNot($sesi->teknisi_id)
            ->first()
            ?? User::factory()->admin()->create([
                'organization_id' => $sesi->organization_id,
                'status' => User::STATUS_AKTIF,
            ]);

        return $this->actingAs($pemeriksa);
    }

    /**
     * Sesi yang DIKEMBALIKAN ke teknisi seperti sebelum Tolak dicabut (K-50-01).
     *
     * `POST /calibrations/{c}/reject` sudah tidak ada, tapi sesi `perlu_revisi`
     * lama masih ada di data produksi dan teknisi masih harus bisa mengirimnya
     * ulang. Test jalur lama itu menanam keadaannya langsung lewat model (jadi
     * jejak audit status `menunggu_approval` -> `perlu_revisi` tetap tercatat,
     * persis yang dibaca `RiwayatPersetujuanSesi`), bukan lewat rute yang dicabut.
     *
     * @param  array<int, string>|null  $kolom
     */
    protected function sesiPerluRevisiLama(
        CalibrationSession|int|string $sesi,
        string $catatan,
        ?array $kolom = null,
        ?User $oleh = null,
    ): CalibrationSession {
        // Selalu dibaca segar: instance milik test bisa basi (status lama), dan
        // audit mencatat status asal dari instance yang di-update.
        $model = CalibrationSession::query()->findOrFail($sesi instanceof CalibrationSession ? $sesi->getKey() : $sesi);

        if ($oleh !== null) {
            $this->actingAs($oleh, 'sanctum');
        }

        $model->update([
            'status' => CalibrationSession::STATUS_PERLU_REVISI,
            'reviewed_by' => $oleh?->id,
            'reviewed_at' => now(),
            'catatan_revisi' => $catatan,
            'revisi_field' => $kolom === null || $kolom === [] ? null : array_values($kolom),
        ]);

        return $model->fresh();
    }

    /**
     * No. Sertifikat unik untuk body `approve` (K-50-04, 15 Okt 2026).
     *
     * Sejak itu `approve()` menolak body tanpa `nomor_sertifikat` (422), dan
     * penomoran otomatis tinggal untuk data lama & seeder. Test yang tidak
     * sedang menguji penomoran menyisipkan nilai unik dari sini; penomoran
     * sendiri dijaga `NomorSertifikatApproveTest`.
     */
    protected function nomorUji(): string
    {
        static $urut = 0;

        return 'UJI/'.str_pad((string) ++$urut, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Order Number diisi Master Data sebelum sesi disetujui.
     *
     * Sejak K-49-14 (15 Okt 2026) `approve()` menolak sesi tanpa Order Number
     * (`422 nomor_order_wajib`), sementara kiriman teknisi untuk kolom itu
     * dibuang server — jadi sesi yang dibuat lewat API teknisi atau seeder
     * contoh selalu kosong. Test yang tidak sedang menguji Order Number
     * memanggil ini sebelum approve, persis langkah Master Data di lab.
     *
     * Cuma mengisi yang KOSONG (nilai yang sengaja disetel test tidak
     * ditimpa), dan lewat query builder tanpa `updated_at` supaya jejak audit
     * & stempel waktu yang diuji test tidak bertambah. Yang menguji Order
     * Number sendiri: `SuperAdminSemuaAksiTest`.
     */
    protected function denganOrderNumber(int|string $sesiId): static
    {
        DB::table('calibration_sessions')
            ->where('id', $sesiId)
            ->where(fn ($q) => $q->whereNull('nomor_order')->orWhere('nomor_order', ''))
            ->update(['nomor_order' => 'ORD/UJI/'.$sesiId]);

        return $this;
    }
}
