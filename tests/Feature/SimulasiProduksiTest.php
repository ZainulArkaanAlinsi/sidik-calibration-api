<?php

namespace Tests\Feature;

use App\Filament\Resources\CalibrationSessions\CalibrationSessionResource;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Jobs\GenerateCertificate;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use App\Notifications\SesiMenungguApproval;
use App\Services\Push\PengirimPush;
use App\Services\Simulasi\PenyiapSimulasi;
use App\Support\JejakLintasOrganisasi;
use App\Support\Simulasi;
use Filament\Facades\Filament;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Simulasi produksi (kontrak 5 Des 2026, `KONTRAK-AKUN-DAN-SIMULASI.md`
 * §Simulasi produksi): pintu mati bawaan, data palsu hanya di organisasi
 * SIMULASI, pembersih tidak pernah menyentuh baris di luarnya, dan push /
 * surel / panggilan AI luar tidak pernah terpicu untuk data simulasi.
 */
class SimulasiProduksiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-uji-simulasi-yang-cukup-panjang';

    private const JUMLAH_KECIL = [
        'super_admin' => 1, 'admin' => 2, 'teknisi' => 3, 'pelanggan' => 3, 'alat' => 25, 'sesi' => 20,
    ];

    private Organization $orgAsli;

    private User $adminAsli;

    private User $teknisiAsli;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('arsip');
        Simulasi::lupakan();

        // Lab sungguhan, berisi data: sesi disetujui + sertifikat terbit.
        $this->orgAsli = Organization::factory()->create();
        $this->adminAsli = User::factory()->admin()->create();
        $this->teknisiAsli = User::factory()->create();
        $pelanggan = Customer::factory()->create(['nama' => 'PT Maju Jaya']);
        $kategori = EquipmentCategory::factory()->create(['kode' => 'panjang', 'nama' => 'Panjang']);
        $alat = Equipment::factory()->create([
            'nama_alat' => 'Mistar Baja Mitutoyo',
            'customer_id' => $pelanggan->id,
            'equipment_category_id' => $kategori->id,
            'satuan' => 'mm', 'resolusi' => 0.01, 'toleransi' => 0.05,
        ]);
        $standar = Standard::factory()->create();

        $this->actingAs($this->teknisiAsli)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
            'input_method' => 'manual',
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'suhu_ruang' => 23.5,
            'kelembaban' => 55.0,
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => [50.02, 50.01, 50.03]]],
        ])->assertCreated();

        $sesi = CalibrationSession::query()->latest('id')->firstOrFail();
        $this->denganOrderNumber($sesi->id)->actingAs($this->adminAsli)
            ->postJson("/api/calibrations/{$sesi->id}/approve", ['nomor_sertifikat' => 'CAL/ASLI/0001'])
            ->assertOk();

        // Keluar dari akun lab asli supaya permintaan simulasi berikutnya tamu.
        $this->app['auth']->forgetGuards();
    }

    private function simulasi(string $metode, string $uri, array $data = [], ?string $token = self::TOKEN)
    {
        $kepala = $token === null ? [] : ['X-Simulasi-Token' => $token];

        return $this->json($metode, $uri, $data, $kepala);
    }

    private function nyalakan(): void
    {
        config(['simulasi.token' => self::TOKEN]);
    }

    /** @return array<string, mixed> */
    private function siapkanSemua(): array
    {
        $this->nyalakan();

        $akun = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH_KECIL])
            ->assertOk()->json('data');

        do {
            $alat = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'alat', 'potongan' => 10, ...self::JUMLAH_KECIL])
                ->assertOk()->json('data');
        } while (! $alat['selesai']);

        do {
            $sesi = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'sesi', 'potongan' => 8, ...self::JUMLAH_KECIL])
                ->assertOk()->json('data');
            $this->assertSame([], $sesi['gagal'], json_encode($sesi['gagal']));
        } while (! $sesi['selesai']);

        return $akun;
    }

    /**
     * Isi seluruh tabel, kecuali baris yang memang milik simulasi dan tabel
     * mesin (cache/antrean). Dipakai untuk membuktikan pembersih tidak
     * menyentuh satu bit pun di luar organisasi SIMULASI.
     *
     * @return array<string, string>
     */
    private function potretDataAsli(?int $simId): array
    {
        $lewati = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];
        // Lintas driver (SQLite lokal, MySQL di CI): jangan pakai sqlite_master/pragma.
        $tabel = collect(Schema::getTables(Schema::getCurrentSchemaListing()))
            ->pluck('name')->reject(fn ($t) => in_array($t, $lewati, true) || str_starts_with((string) $t, 'sqlite_'));

        $potret = [];

        foreach ($tabel as $t) {
            $kolom = Schema::getColumnListing($t);
            $q = DB::table($t);

            if ($simId !== null && in_array('organization_id', $kolom, true)) {
                $q->where(fn ($w) => $w->where('organization_id', '!=', $simId)->orWhereNull('organization_id'));
            }

            if ($simId !== null && $t === 'organizations') {
                $q->where('id', '!=', $simId);
            }

            if (in_array('id', $kolom, true)) {
                $q->orderBy('id');
            }

            $potret[$t] = md5(json_encode($q->get()->all()));
        }

        return $potret;
    }

    public function test_pintu_mati_bawaan_semua_rute_404(): void
    {
        config(['simulasi.token' => '']);

        $this->simulasi('GET', '/api/simulasi/status')->assertNotFound();
        $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun'])->assertNotFound();
        $this->simulasi('POST', '/api/simulasi/bersihkan')->assertNotFound();
        $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun'], token: '')->assertNotFound();
        $this->assertNull(Simulasi::organisasi());
    }

    public function test_ulangi_gagal_tanpa_profil_ditolak_supaya_antrean_tidak_macet(): void
    {
        $this->nyalakan();

        $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'alur', 'ulangi_gagal' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('profil');
    }

    public function test_token_salah_404_dan_token_benar_masuk(): void
    {
        $this->nyalakan();

        $this->simulasi('GET', '/api/simulasi/status', token: 'salah')->assertNotFound();
        $this->simulasi('GET', '/api/simulasi/status', token: null)->assertNotFound();
        $this->simulasi('GET', '/api/simulasi/status')->assertOk()->assertJsonPath('data.organisasi', null);
    }

    public function test_siapkan_idempoten_sandi_sekali_dan_semua_akun_bertanda_simulasi(): void
    {
        $akun = $this->siapkanSemua();
        $sandi = $akun['sandi'];
        $this->assertIsString($sandi);
        $this->assertGreaterThanOrEqual(16, strlen($sandi));

        $simId = Simulasi::organisasi()->id;
        $this->assertNotSame($this->orgAsli->id, $simId);

        $pengguna = User::query()->where('organization_id', $simId)->get();
        // 1 SA + 2 admin + 3 teknisi + 1 persona demo (SIM-Zainul Arkaan) + pelanggan (2 + 1 + 2)
        $this->assertCount(12, $pengguna);
        $this->assertTrue($pengguna->every(fn (User $u) => str_ends_with($u->email, '@simulasi.invalid') && str_starts_with($u->name, 'SIM-')));
        $this->assertSame(1, $pengguna->where('role', User::ROLE_SUPER_ADMIN)->count());
        $this->assertSame(25, Equipment::query()->where('organization_id', $simId)->count());
        $this->assertSame(20, CalibrationSession::query()->where('organization_id', $simId)->count());

        // Panggilan ulang: tidak ada baris kembar, sandi tidak dikirim ulang.
        $ulang = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH_KECIL])->assertOk()->json('data');
        $this->assertNull($ulang['sandi']);
        $this->assertSame(0, $ulang['akun_baru']);
        $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'alat', ...self::JUMLAH_KECIL])->assertOk()->assertJsonPath('data.alat', 25);
        $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'sesi', ...self::JUMLAH_KECIL])->assertOk()->assertJsonPath('data.sesi_baru', 0);
        $this->assertSame(12, User::query()->where('organization_id', $simId)->count());

        // Sandi yang dikembalikan sungguh bisa dipakai masuk lewat jalur biasa.
        $this->postJson('/api/login', ['identifier' => 'teknisi001@simulasi.invalid', 'password' => $sandi])
            ->assertOk()->assertJsonStructure(['data' => ['token']]);
    }

    /**
     * Produksi (0,1 CPU, DB jauh) menabrak batas 30 detik PHP waktu tahap akun jalan sekali jalan.
     * Tahap itu sekarang berhenti di anggaran waktu dan dipanggil lagi sampai `selesai`.
     */
    public function test_tahap_akun_bertahap_anggaran_habis_lalu_dilanjutkan_dengan_sandi_yang_sama(): void
    {
        $this->nyalakan();
        config(['simulasi.batas_detik' => 0]);

        $habis = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH_KECIL])
            ->assertOk()->json('data');

        $this->assertFalse($habis['selesai'], 'anggaran 0 detik tidak boleh dilaporkan selesai');
        $this->assertSame(0, $habis['akun_baru']);

        config(['simulasi.batas_detik' => 12]);

        $penuh = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH_KECIL])
            ->assertOk()->json('data');

        $this->assertTrue($penuh['selesai']);
        $this->assertNotNull($penuh['sandi'], 'belum ada akun, jadi panggilan ini yang menyetel sandi');
        $this->assertSame(12, $penuh['akun_baru']);

        // Panggilan lanjutan tidak membuat akun kembar dan tidak menyetel ulang sandi.
        $ulang = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH_KECIL])
            ->assertOk()->json('data');
        $this->assertTrue($ulang['selesai']);
        $this->assertNull($ulang['sandi']);
        $this->assertSame(0, $ulang['akun_baru']);

        // Semua akun berbagi satu hash sandi, dan sandinya bisa dipakai masuk.
        $simId = (int) Organization::query()->where('nama', 'SIMULASI')->value('id');
        $this->assertCount(1, User::query()->where('organization_id', $simId)->pluck('password')->unique());
        $this->postJson('/api/login', ['identifier' => 'teknisi001@simulasi.invalid', 'password' => $penuh['sandi']])
            ->assertOk()->assertJsonStructure(['data' => ['token']]);
    }

    public function test_sesi_contoh_lewat_api_asli_dengan_status_beragam_dan_nomor_per_organisasi(): void
    {
        // Mode parkir (saklar `simulasi.render_pdf` mati); mode render diuji di SimulasiRenderPdfTest.
        config(['simulasi.render_pdf' => false]);

        $this->siapkanSemua();
        $simId = Simulasi::organisasi()->id;

        $status = CalibrationSession::query()->where('organization_id', $simId)->pluck('status')->countBy()->all();
        $this->assertSame(4, $status[CalibrationSession::STATUS_DRAFT] ?? 0);
        $this->assertSame(11, $status[CalibrationSession::STATUS_MENUNGGU_APPROVAL] ?? 0);
        $this->assertSame(5, $status[CalibrationSession::STATUS_DISETUJUI] ?? 0);

        // Sesi lahir dengan pembacaan + hasil hitung (jalur controller asli).
        $sesi = CalibrationSession::query()->where('organization_id', $simId)->where('status', CalibrationSession::STATUS_DISETUJUI)->firstOrFail();
        $this->assertGreaterThan(0, $sesi->rawMeasurements()->count());
        $this->assertGreaterThan(0, DB::table('uncertainty_calculations')->where('calibration_session_id', $sesi->id)->count());

        $sertifikat = Certificate::query()->where('organization_id', $simId)->pluck('nomor');
        $this->assertCount(5, $sertifikat);
        $this->assertTrue($sertifikat->every(fn ($n) => str_starts_with($n, 'SIM/CAL/')));
        // Tidak pernah dirender: tetap menunggu, tanpa berkas PDF.
        $this->assertSame(0, Certificate::query()->where('organization_id', $simId)
            ->where(fn ($q) => $q->where('status', '!=', Certificate::STATUS_MENUNGGU_GENERATE)->orWhereNotNull('pdf_path'))->count());

        // Urutan organisasi asli tidak termakan: sesi asli berikutnya tetap nomor 2.
        $alatAsli = Equipment::query()->where('organization_id', $this->orgAsli->id)->firstOrFail();
        $this->actingAs($this->teknisiAsli)->postJson('/api/calibrations', [
            ...PenyiapSimulasi::muatanSesi($alatAsli->id, Standard::query()->where('organization_id', $this->orgAsli->id)->value('id'), 1),
        ])->assertCreated()->assertJsonPath('data.nomor_sesi', sprintf('KAL/%s/0002', now()->format('Y/m')));
    }

    public function test_bersihkan_kosongan_dulu_lalu_hapus_tanpa_menyentuh_data_asli(): void
    {
        $sebelum = $this->potretDataAsli(null);
        $auditAsli = DB::table('audit_logs')->where('organization_id', $this->orgAsli->id)->count();

        $this->siapkanSemua();
        $simId = Simulasi::organisasi()->id;
        $auditSim = DB::table('audit_logs')->where('organization_id', $simId)->count();
        $this->assertGreaterThan(0, $auditSim);

        $kosongan = $this->simulasi('POST', '/api/simulasi/bersihkan?kosongan=1')->assertOk()->json('data');
        $this->assertTrue($kosongan['kosongan']);
        $this->assertSame(25, $kosongan['baris']['equipments']);
        $this->assertSame(20, $kosongan['baris']['calibration_sessions']);
        $this->assertSame(25, Equipment::query()->where('organization_id', $simId)->count(), 'kosongan tidak boleh menghapus');

        $hasil = $this->simulasi('POST', '/api/simulasi/bersihkan')->assertOk()->json('data');
        $this->assertFalse($hasil['kosongan']);
        $this->assertSame($kosongan['baris'], $hasil['baris']);

        foreach (['equipments', 'calibration_sessions', 'certificates', 'customers', 'customer_members', 'raw_measurements'] as $t) {
            $q = DB::table($t);
            $t === 'raw_measurements'
                ? $q->whereIn('calibration_session_id', DB::table('calibration_sessions')->where('organization_id', $simId)->select('id'))
                : $q->where('organization_id', $simId);
            $this->assertSame(0, $q->count(), "{$t} simulasi tersisa");
        }

        // Data asli: identik byte demi byte dengan sebelum simulasi.
        $this->assertSame($sebelum, $this->potretDataAsli($simId));
        $this->assertSame($auditAsli, DB::table('audit_logs')->where('organization_id', $this->orgAsli->id)->count());

        // audit_logs simulasi tetap (append-only), organisasi tetap ada sebagai jangkarnya.
        $this->assertGreaterThanOrEqual($auditSim, DB::table('audit_logs')->where('organization_id', $simId)->count());
        $this->assertNotNull(Simulasi::organisasi());
        // Baris organisasi dihapus LUNAK (FK berantai ke audit_logs tidak terpicu).
        $this->assertSoftDeleted('organizations', ['id' => $simId]);

        // Akun simulasi mati: tidak bisa masuk dengan sandi lama.
        $this->assertSame(0, User::query()->where('organization_id', $simId)->where('status', User::STATUS_AKTIF)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->count() - DB::table('personal_access_tokens')
            ->whereNotIn('tokenable_id', User::query()->where('organization_id', $simId)->select('id'))->count());

        // Siapkan lagi sesudah bersih: hidup kembali tanpa kembar.
        $ulang = $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH_KECIL])->assertOk()->json('data');
        $this->assertSame(0, $ulang['akun_baru']);
        $this->assertSame(12, User::query()->where('organization_id', $simId)->where('status', User::STATUS_AKTIF)->count());
    }

    public function test_limiter_hanya_dilewati_akun_simulasi_bertoken_sah_dan_login_tetap_dijaga(): void
    {
        $this->siapkanSemua();
        RateLimiter::for('uji-simulasi', fn (Request $request) => Limit::perMinute(2)->by('uji-simulasi|'.$request->ip().'|'.$request->header('X-Skenario')));
        Route::middleware(['api', 'auth:sanctum', 'throttle:uji-simulasi'])->get('/api/_uji-throttle', fn () => response()->json(['ok' => true]));

        $sim = User::query()->where('email', 'teknisi001@simulasi.invalid')->firstOrFail();
        $asli = User::factory()->create(['organization_id' => $this->orgAsli->id, 'role' => User::ROLE_TEKNISI]);
        $tembak = function (User $user, ?string $token): array {
            $skenario = uniqid('', true);
            $kode = [];
            for ($i = 0; $i < 4; $i++) {
                Sanctum::actingAs($user, ['*']);
                $kode[] = $this->getJson('/api/_uji-throttle', ['X-Skenario' => $skenario] + ($token === null ? [] : ['X-Simulasi-Token' => $token]))->status();
            }

            return $kode;
        };

        // Akun SIMULASI + token sah: limiter dilewati.
        $this->assertSame([200, 200, 200, 200], $tembak($sim, self::TOKEN));
        // Akun SIMULASI tanpa token / token salah: limiter berlaku.
        $this->assertSame([200, 200, 429, 429], $tembak($sim, null));
        $this->assertSame([200, 200, 429, 429], $tembak($sim, self::TOKEN.'x'));
        // Akun ASLI walau membawa token sah: limiter berlaku.
        $this->assertSame([200, 200, 429, 429], $tembak($asli, self::TOKEN));
        // Token server kosong: tidak ada yang dilewatkan.
        config(['simulasi.token' => '']);
        $this->assertSame([200, 200, 429, 429], $tembak($sim, self::TOKEN));
        config(['simulasi.token' => self::TOKEN]);

        // Limiter masuk tetap aktif untuk akun SIMULASI bertoken: 10/menit per akun+IP.
        Auth::forgetGuards();
        $kodeMasuk = [];
        for ($i = 0; $i < 11; $i++) {
            $kodeMasuk[] = $this->postJson('/api/login', ['identifier' => 'teknisi001@simulasi.invalid', 'password' => 'salah-sekali'], ['X-Simulasi-Token' => self::TOKEN])->status();
        }
        $this->assertSame(429, end($kodeMasuk));
        $this->assertNotContains(429, array_slice($kodeMasuk, 0, 10));
    }

    public function test_token_pendek_dianggap_mati(): void
    {
        config(['simulasi.token' => str_repeat('a', 31)]);

        $this->simulasi('GET', '/api/simulasi/status', token: str_repeat('a', 31))->assertNotFound();
    }

    public function test_job_sertifikat_simulasi_tidak_pernah_masuk_antrean_default(): void
    {
        // Mode parkir (saklar `simulasi.render_pdf` mati); mode render diuji di SimulasiRenderPdfTest.
        config(['simulasi.render_pdf' => false]);

        Queue::fake();

        $this->siapkanSemua();

        Queue::assertPushedOn(Simulasi::ANTREAN, GenerateCertificate::class);
        Queue::assertPushed(GenerateCertificate::class, PenyiapSimulasi::MAKS_DISETUJUI);
        Queue::assertNotPushed(GenerateCertificate::class, fn (GenerateCertificate $job) => $job->queue !== Simulasi::ANTREAN);

        // Kontrol: sertifikat lab asli tetap di antrean bawaan.
        $this->assertNull((new GenerateCertificate(CalibrationSession::query()->where('organization_id', $this->orgAsli->id)->value('id')))->queue);
    }

    public function test_bersihkan_409_selama_job_sertifikat_simulasi_masih_di_antrean_worker(): void
    {
        // Mode parkir (saklar `simulasi.render_pdf` mati); mode render diuji di SimulasiRenderPdfTest.
        config(['simulasi.render_pdf' => false]);

        // Antrean sungguhan (`database`, seperti produksi): job SIM diparkir di
        // antrean `simulasi`, tidak satu pun di `default`, sertifikat menunggu.
        config(['queue.default' => 'database']);
        $this->siapkanSemua();
        $simId = Simulasi::organisasi()->id;
        $this->assertSame(PenyiapSimulasi::MAKS_DISETUJUI, DB::table('jobs')->where('queue', Simulasi::ANTREAN)->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', '!=', Simulasi::ANTREAN)->count());
        $this->assertSame(PenyiapSimulasi::MAKS_DISETUJUI, Certificate::query()->where('organization_id', $simId)
            ->where('status', Certificate::STATUS_MENUNGGU_GENERATE)->whereNull('pdf_path')->count());

        // Job & sertifikat SIMULASI yang diparkir menua selamanya; health produksi
        // tidak boleh menyebutnya antrean macet / sertifikat menggantung.
        $this->travel(3)->days();
        $sehat = $this->getJson('/api/health')->json('kesehatan');
        $this->assertSame(0, $sehat['antrean']['menunggu']);
        $this->assertSame(0, $sehat['sertifikat_tertunda']);
        $this->assertNotContains('antrean_macet', $sehat['alasan']);
        $this->assertNotContains('sertifikat_menggantung', $sehat['alasan']);
        $this->travelBack();

        $sesiId = (int) CalibrationSession::query()->where('organization_id', $simId)->value('id');
        $muatan = fn (string $antrean) => [
            'queue' => $antrean,
            'payload' => json_encode(['displayName' => GenerateCertificate::class, 'data' => ['command' => serialize(new GenerateCertificate($sesiId))]]),
            'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time(),
        ];
        $jobDefault = DB::table('jobs')->insertGetId($muatan('default'));
        DB::table('jobs')->insert($muatan(Simulasi::ANTREAN));

        $this->simulasi('POST', '/api/simulasi/bersihkan?kosongan=1')->assertOk()->assertJsonPath('data.job_sertifikat_berjalan', 1);
        $this->simulasi('POST', '/api/simulasi/bersihkan')->assertStatus(409)->assertJsonPath('kode', 'simulasi_sibuk');
        $this->assertGreaterThan(0, Equipment::query()->where('organization_id', $simId)->count(), '409 tidak boleh menghapus apa pun');

        DB::table('jobs')->where('id', $jobDefault)->delete();
        $this->simulasi('POST', '/api/simulasi/bersihkan')->assertOk()->assertJsonPath('data.baris.jobs', PenyiapSimulasi::MAKS_DISETUJUI + 1);
        $this->assertSame(0, DB::table('jobs')->where('queue', Simulasi::ANTREAN)->count());
    }

    public function test_organisasi_simulasi_tidak_dihitung_lab_kedua_dan_tidak_tampil_di_panel_super_admin(): void
    {
        $this->siapkanSemua();
        $simId = Simulasi::organisasi()->id;
        $this->assertGreaterThan(0, CalibrationSession::query()->where('organization_id', $simId)->count());

        $saAsli = User::factory()->create(['organization_id' => $this->orgAsli->id, 'role' => User::ROLE_SUPER_ADMIN]);
        $this->actingAs($saAsli);
        JejakLintasOrganisasi::lupakan();
        $auditAwal = DB::table('audit_logs')->where('entity_type', 'akses_lintas_organisasi')->count();

        $baris = CalibrationSessionResource::getEloquentQuery()->get();
        $this->assertSame(0, $baris->where('organization_id', $simId)->count(), 'baris SIM- tidak boleh tercampur di panel');
        $this->assertGreaterThan(0, $baris->count());
        $this->assertSame(0, EquipmentResource::getEloquentQuery()->where('equipments.organization_id', $simId)->count());

        // Satu lab asli + SIMULASI = tetap "satu lab": tidak ada jejak lintas organisasi.
        $this->assertSame($auditAwal, DB::table('audit_logs')->where('entity_type', 'akses_lintas_organisasi')->count());

        // Kontrol: lab kedua SUNGGUHAN tetap memicu pencatatan.
        Organization::factory()->create(['nama' => 'Lab Kedua Asli']);
        JejakLintasOrganisasi::lupakan();
        CalibrationSessionResource::getEloquentQuery();
        $this->assertSame($auditAwal + 1, DB::table('audit_logs')->where('entity_type', 'akses_lintas_organisasi')->count());
    }

    public function test_super_admin_simulasi_tidak_bisa_masuk_panel_lintas_organisasi(): void
    {
        $this->nyalakan();
        $this->simulasi('POST', '/api/simulasi/siapkan', ['tahap' => 'akun', ...self::JUMLAH_KECIL])->assertOk();

        $panel = Filament::getPanel('admin');
        $saSim = User::query()->where('email', 'sa001@simulasi.invalid')->firstOrFail();
        $this->assertSame(User::ROLE_SUPER_ADMIN, $saSim->role);
        $this->assertFalse($saSim->canAccessPanel($panel));
        $this->assertTrue($this->adminAsli->canAccessPanel($panel));
    }

    public function test_push_dan_surel_tidak_terkirim_untuk_penerima_simulasi(): void
    {
        $this->siapkanSemua();
        $simId = Simulasi::organisasi()->id;

        $pengirim = new class implements PengirimPush
        {
            public int $terkirim = 0;

            public function kirim(DeviceToken $perangkat, string $judul, string $isi, array $data = []): bool
            {
                $this->terkirim++;

                return true;
            }

            public function tokenMati(): bool
            {
                return false;
            }
        };
        $this->app->instance(PengirimPush::class, $pengirim);
        // Saluran yang sudah terbentuk (setUp mengirim notifikasi) memegang pengirim lama.
        $this->app->make(ChannelManager::class)->forgetDrivers();

        $adminSim = User::query()->where('organization_id', $simId)->where('role', User::ROLE_ADMIN)->firstOrFail();
        DeviceToken::query()->create(['user_id' => $adminSim->id, 'token' => 'tok-sim', 'platform' => 'android', 'aplikasi' => DeviceToken::aplikasiUntuk($adminSim)]);
        DeviceToken::query()->create(['user_id' => $this->adminAsli->id, 'token' => 'tok-asli', 'platform' => 'android', 'aplikasi' => DeviceToken::aplikasiUntuk($this->adminAsli)]);

        $sesi = CalibrationSession::query()->where('organization_id', $simId)->firstOrFail();
        $loncengAwal = $adminSim->notifications()->count();
        $adminSim->notify(SesiMenungguApproval::dariSesi($sesi));
        $this->assertSame(0, $pengirim->terkirim, 'push ke akun simulasi harus ditahan');
        // Lonceng (database) tetap terisi supaya bebannya realistis.
        $this->assertSame($loncengAwal + 1, $adminSim->notifications()->count());

        // Kontrol: penerima asli tetap dapat push — pagarnya tidak menahan semua orang.
        $this->adminAsli->notify(SesiMenungguApproval::dariSesi($sesi));
        $this->assertSame(1, $pengirim->terkirim, 'push ke akun asli harus tetap jalan');

        Mail::raw('uji', fn ($m) => $m->to('admin001@simulasi.invalid'));
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
        Mail::raw('uji', fn ($m) => $m->to('orang@contoh.test'));
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages(), 'surel ke alamat asli harus tetap jalan');
    }

    public function test_panggilan_http_keluar_ditahan_untuk_permintaan_akun_simulasi(): void
    {
        $this->siapkanSemua();
        $simId = Simulasi::organisasi()->id;
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $teknisiSim = User::query()->where('organization_id', $simId)->where('role', User::ROLE_TEKNISI)->firstOrFail();
        $this->actingAs($teknisiSim, 'sanctum');
        $this->assertTrue(Simulasi::permintaanDariSimulasi());
        $this->assertSame(503, Http::post('https://generativelanguage.googleapis.com/v1beta/models/x:generateContent')->status());
        Http::assertNothingSent();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->teknisiAsli, 'sanctum');
        $this->assertFalse(Simulasi::permintaanDariSimulasi());
        $this->assertSame(200, Http::post('https://generativelanguage.googleapis.com/v1beta/models/x:generateContent')->status());
    }
}
