<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Studio\PayloadSesiStudio;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Koreksi lembar multi-sensor dari Studio (12 Des 2026): `GET/PUT /api/studio/sesi/{id}/payload`
 * memakai CalibrationRequest + CalibrationController::update yang SAMA dengan Lab.
 *
 * Bukti kesetaraan: untuk SETIAP profil yang punya sesi contoh seeder, muatan diambil lalu
 * dikirim tanpa ubahan; hasil hitung (titik + hasil + keputusan) harus sama byte per byte.
 */
class StudioPayloadSesiTest extends TestCase
{
    use MasukSebagaiAkunStudio;
    use RefreshDatabase;

    private Organization $lab;

    private User $sa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);
        Storage::fake('local');
        Storage::fake('arsip');
        $this->seed(DatabaseSeeder::class);
        $this->lab = Organization::query()->orderBy('id')->firstOrFail();
        DB::table('standards')->update(['berlaku_sampai' => now()->addYear()->toDateString()]);
        $this->sa = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'sa-payload@lab.test');
    }

    /** Sesi seeder bisa sudah `disetujui`; penjaga model menolak memundurkannya, jadi lewat DB langsung. */
    private function jadikanMenunggu(CalibrationSession $sesi): void
    {
        DB::table('calibration_sessions')->where('id', $sesi->id)->update(['status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL]);
        $sesi->refresh();
    }

    /** @return array<string, mixed> */
    private function hasil(CalibrationSession $sesi): array
    {
        $r = $this->studio($this->sa, 'GET', "/api/studio/sesi/{$sesi->id}")->assertOk();

        return [
            'titik' => $r->json('data.titik'),
            'hasil' => $r->json('data.hasil'),
            'keputusan' => $r->json('data.hasil.keputusan'),
        ];
    }

    /** Satu sesi contoh per profil (sesi pertama yang punya baris mentah). @return array<string, CalibrationSession> */
    private function sesiPerProfil(): array
    {
        $registry = app(CalibrationProfileRegistry::class);
        $hasil = [];

        foreach (CalibrationSession::with('equipment.category')->where(fn ($q) => $q->has('rawMeasurements')->orWhereNotNull('hasil_autoclave'))->orderBy('id')->get() as $s) {
            $kode = $registry->untukAlat($s->equipment)->kode();
            $hasil[$kode] ??= $s;
        }

        return $hasil;
    }

    public function test_bolak_balik_muatan_tanpa_ubahan_menghasilkan_hitungan_identik_untuk_semua_profil(): void
    {
        $sesiList = $this->sesiPerProfil();
        $this->assertGreaterThan(30, count($sesiList), 'profil bersesi contoh terlalu sedikit');

        $gagal = [];
        $diuji = [];

        foreach ($sesiList as $kode => $asal) {
            Cache::flush(); // pagar laju 60/menit per pengguna
            $this->jadikanMenunggu($asal);

            // Sesi pembanding LAHIR dari jalur Lab (POST /calibrations dengan muatan dari sesi contoh),
            // bukan dari seeder: seeder menulis presisi penuh, jalur Lab membulatkan ke kolom decimal.
            $bahan = $this->studio($this->sa, 'GET', "/api/studio/sesi/{$asal->id}/payload");

            if ($bahan->status() !== 200) {
                $gagal[$kode] = 'GET asal '.$bahan->status();

                continue;
            }

            $this->app['auth']->forgetGuards();
            $buat = $this->actingAs($this->sa)->postJson(
                $bahan->json('data.jenis') === 'autoclave' ? '/api/calibrations/autoclave' : '/api/calibrations',
                [...$bahan->json('data.payload'), 'status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL, 'client_request_id' => (string) Str::uuid()],
            );
            $this->app['auth']->forgetGuards();

            if ($buat->status() !== 201) {
                $gagal[$kode] = 'POST Lab '.$buat->status().' '.substr(json_encode($buat->json('errors') ?? $buat->json('message')), 0, 250);

                continue;
            }

            $sesi = CalibrationSession::query()->findOrFail($buat->json('data.id'));
            $awal = $this->hasil($sesi);

            $muatan = $this->studio($this->sa, 'GET', "/api/studio/sesi/{$sesi->id}/payload");
            $badan = ['payload' => $muatan->json('data.payload'), 'alasan' => 'bolak-balik uji kesetaraan'];
            $put1 = $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", $badan);

            if ($put1->status() !== 200) {
                $gagal[$kode] = 'PUT1 '.$put1->status().' '.substr(json_encode($put1->json('errors') ?? $put1->json('message')), 0, 250);

                continue;
            }

            $sesudah1 = $this->hasil($sesi);

            // Inti kesetaraan: simpan tanpa ubahan tidak menggeser satu angka pun.
            if (json_encode($sesudah1) !== json_encode($awal)) {
                $gagal[$kode] = 'hasil berubah: '.substr(json_encode(PayloadSesiStudio::bedaDaun($awal, $sesudah1)), 0, 500);

                continue;
            }

            // Simpan kedua dari muatan yang diambil ulang: muatan dan hasil stabil.
            $muatan2 = $this->studio($this->sa, 'GET', "/api/studio/sesi/{$sesi->id}/payload")->json('data.payload');
            $put2 = $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", ['payload' => $muatan2, 'alasan' => 'bolak-balik uji kedua']);
            $muatan3 = $this->studio($this->sa, 'GET', "/api/studio/sesi/{$sesi->id}/payload")->json('data.payload');

            if ($put2->status() !== 200 || $muatan3 !== $muatan2 || json_encode($this->hasil($sesi)) !== json_encode($awal)) {
                $gagal[$kode] = 'tidak stabil pada simpan kedua: '.substr(json_encode(PayloadSesiStudio::bedaDaun($muatan2, $muatan3)), 0, 300);
            }

            $diuji[] = $kode;
        }

        fwrite(STDERR, "\nPROFIL BOLAK-BALIK OK (".count($diuji).'): '.implode(',', $diuji)."\n");
        $this->assertSame([], $gagal, 'profil gagal bolak-balik: '.json_encode($gagal, JSON_PRETTY_PRINT));
        $this->assertGreaterThan(30, count($diuji));
    }

    public function test_koreksi_satu_pembacaan_sama_dengan_put_lab_dan_tercatat_lama_baru_beralasan(): void
    {
        $sesiList = $this->sesiPerProfil();
        $dipilih = array_intersect_key($sesiList, array_flip(['timbangan', 'pressure_gauge', 'hydrometer']));
        $this->assertCount(3, $dipilih);

        foreach ($dipilih as $kode => $sesi) {
            $this->jadikanMenunggu($sesi);
            $payload = $this->studio($this->sa, 'GET', "/api/studio/sesi/{$sesi->id}/payload")->json('data.payload');

            // Ubah satu pembacaan: daun numerik pertama di measurements[0].
            $path = $this->daunPembacaan($payload['measurements'][0]);
            $this->assertNotNull($path, $kode);
            $baru = $payload;
            $nilaiLama = data_get($baru['measurements'][0], $path);
            data_set($baru['measurements'][0], $path, $nilaiLama + 0.37);

            // Jalur Studio.
            $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", ['payload' => $baru, 'alasan' => 'angka kertas dibaca keliru'])->assertOk();
            $studio = $this->hasil($sesi);

            // Jalur Lab (PUT /calibrations/{id}) dengan muatan yang sama, dimulai dari keadaan awal.
            $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", ['payload' => $payload, 'alasan' => 'kembalikan ke awal uji'])->assertOk();
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->sa)->putJson("/api/calibrations/{$sesi->id}", [...$baru, 'alasan_koreksi' => 'angka kertas dibaca keliru'])->assertOk();
            $this->app['auth']->forgetGuards();
            $lab = $this->hasil($sesi);

            $this->assertSame(json_encode($lab), json_encode($studio), "profil {$kode}: hasil Studio != hasil Lab");
            $this->assertNotSame(json_encode($this->hasilDari($payload, $sesi)), json_encode($studio), "profil {$kode}: angka tidak berubah?");

            $audit = AuditLog::query()->where('entity_id', $sesi->id)->where('note', 'like', 'Studio, koreksi lembar: angka kertas%')->latest('id')->first();
            $this->assertNotNull($audit, $kode);
            $this->assertEqualsWithDelta($nilaiLama, current($audit->old_data['nilai']), 1e-9);
            $this->assertEqualsWithDelta($nilaiLama + 0.37, current($audit->new_data['nilai']), 1e-9);
            $this->assertStringContainsString('measurements.0.', array_key_first($audit->old_data['nilai']));
        }
    }

    public function test_alasan_wajib_dan_sesi_disetujui_tetap_terkunci_dan_lab_lain_404(): void
    {
        $sesi = array_values($this->sesiPerProfil())[0];
        $this->jadikanMenunggu($sesi);
        $payload = $this->studio($this->sa, 'GET', "/api/studio/sesi/{$sesi->id}/payload")->json('data.payload');

        $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", ['payload' => $payload])->assertStatus(422);
        $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", ['payload' => $payload, 'alasan' => 'pendek'])->assertStatus(422);

        DB::table('calibration_sessions')->where('id', $sesi->id)->update(['status' => CalibrationSession::STATUS_DISETUJUI]);
        $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", ['payload' => $payload, 'alasan' => 'coba ubah yang terbit'])->assertStatus(422);

        $lain = Organization::factory()->create();
        $asing = $this->akunLab($lain, User::ROLE_SUPER_ADMIN, 'sa-lain@lab.test');
        $this->studio($asing, 'GET', "/api/studio/sesi/{$sesi->id}/payload")->assertNotFound();
    }

    /** Hasil sesi bila dikirim `$payload` (dipakai membandingkan "sebelum"). */
    private function hasilDari(array $payload, CalibrationSession $sesi): array
    {
        $this->studio($this->sa, 'PUT', "/api/studio/sesi/{$sesi->id}/payload", ['payload' => $payload, 'alasan' => 'pulihkan untuk pembanding'])->assertOk();
        $h = $this->hasil($sesi);

        return $h;
    }

    /** Path bertitik ke daun numerik pembacaan pertama dalam satu titik. */
    private function daunPembacaan(array $titik): ?string
    {
        foreach (['pembacaan', 'm', 'z1', 'standar', 'uut', 'tekanan_up', 'hydro_massa'] as $kunci) {
            $v = $titik[$kunci] ?? null;

            if (is_array($v) && isset($v[0]) && is_numeric($v[0])) {
                return $kunci.'.0';
            }

            if (is_numeric($v)) {
                return $kunci;
            }
        }

        return null;
    }
}
