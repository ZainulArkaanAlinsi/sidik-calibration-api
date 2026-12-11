<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\StandarProfil;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Support\KonfigurasiVersi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Standar dikelola penuh dari Studio dan berlaku SEKARANG di app lab (11 Des 2026):
 * CRUD + gerbang super_admin, GANTI standar (tautan alat ikut pindah, yang lama
 * dipensiunkan, riwayat tetap), dan `konfigurasi_versi` yang berubah supaya HP/Windows
 * menarik ulang tanpa update app. Tidak menyentuh rumus.
 */
class StudioStandarSegeraTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
    }

    /** @return list<array<string, mixed>> */
    private function barisKonstanta(CalibrationProfile $p): array
    {
        $kelas = $p::class;

        if (defined($kelas.'::STANDARD_TERCETAK')) {
            return constant($kelas.'::STANDARD_TERCETAK');
        }

        if (method_exists($p, 'standardTercetak')) {
            return (new ReflectionMethod($p, 'standardTercetak'))->invoke($p);
        }

        return [];
    }

    private function daftarkanStandar(Organization $org): void
    {
        $sudah = [];

        foreach (app(CalibrationProfileRegistry::class)->semua() as $p) {
            foreach ($this->barisKonstanta($p) as $b) {
                $nama = $b['cocok'][0] ?? $b['nama'] ?? null;

                if ($nama === null || isset($sudah[$nama])) {
                    continue;
                }

                $sudah[$nama] = true;
                Standard::factory()->create([
                    'organization_id' => $org->id,
                    'nama' => $nama,
                    'serial_number' => 'SN-'.crc32($nama),
                    'parameter_kondisi' => null,
                ]);
            }
        }
    }

    /** Profil yang daftar bawaannya memuat >= 2 standar terdaftar. */
    private function profilSampel(): CalibrationProfile
    {
        $alat = new Equipment(['organization_id' => $this->lab->id]);

        foreach (app(CalibrationProfileRegistry::class)->semua() as $p) {
            try {
                $bentuk = $p->bentukLembarKerja(false, $alat);
            } catch (\Throwable) {
                continue;
            }

            $uc = array_values(array_filter($bentuk['bagian'] ?? [], fn ($b) => ($b['kode'] ?? null) === 'usage_check'));
            $terdaftar = $uc === [] ? [] : array_filter($uc[0]['baris'], fn ($b) => ($b['standard_id'] ?? null) !== null);

            if (count($terdaftar) >= 2) {
                return $p;
            }
        }

        $this->fail('Tidak ada profil sampel.');
    }

    private function kodeProfilApaSaja(): string
    {
        return array_values(app(CalibrationProfileRegistry::class)->semua())[0]->kode();
    }

    /** @return list<int> */
    private function idTertaut(CalibrationProfile $p): array
    {
        return collect($this->studio($this->pemilik, 'GET', "/api/studio/alat-standar/{$p->kode()}")->assertOk()->json('data.standar'))
            ->pluck('standard_id')->all();
    }

    private function versi(User $u): string
    {
        return KonfigurasiVersi::untuk($u->fresh());
    }

    public function test_crud_standar_di_studio_hanya_super_admin(): void
    {
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');
        $s = Standard::factory()->create(['organization_id' => $this->lab->id]);

        foreach ([$admin, $teknisi] as $u) {
            $this->studio($u, 'POST', '/api/studio/standards', ['nama' => 'X'])->assertForbidden();
            $this->studio($u, 'PUT', "/api/studio/standards/{$s->id}", ['nama' => 'X'])->assertForbidden();
            $this->studio($u, 'DELETE', "/api/studio/standards/{$s->id}")->assertForbidden();
            $this->studio($u, 'POST', "/api/studio/standards/{$s->id}/ganti", ['nama' => 'X', 'alasan' => 'alasan cukup panjang'])->assertForbidden();
        }

        $id = $this->studio($this->pemilik, 'POST', '/api/studio/standards', ['nama' => 'Standar Baru', 'serial_number' => 'ABC-1', 'berlaku_sampai' => '2028-01-01'])
            ->assertCreated()->json('data.id');
        $this->studio($this->pemilik, 'PUT', "/api/studio/standards/{$id}", ['berlaku_sampai' => '2029-02-02'])->assertOk()
            ->assertJsonPath('data.berlaku_sampai', '2029-02-02');
        $this->studio($this->pemilik, 'DELETE', "/api/studio/standards/{$id}")->assertOk();
        $this->assertSoftDeleted('standards', ['id' => $id]);
        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$id}/pulihkan")->assertOk();
        $this->assertNotSoftDeleted('standards', ['id' => $id]);
    }

    public function test_standar_lab_lain_404_di_ganti_dan_tidak_berubah(): void
    {
        $asing = Standard::factory()->create(['organization_id' => $this->labLain->id, 'nama' => 'Milik Lab Lain']);

        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$asing->id}/ganti", ['nama' => 'Curian', 'alasan' => 'alasan cukup panjang'])->assertNotFound();
        $this->assertNotSoftDeleted('standards', ['id' => $asing->id]);
        $this->assertSame(1, Standard::query()->where('organization_id', $this->labLain->id)->count());
    }

    public function test_ganti_butuh_alasan_dan_tidak_menulis_bila_ditolak(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id]);

        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$s->id}/ganti", ['nama' => 'Baru'])->assertUnprocessable();
        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$s->id}/ganti", ['nama' => 'Baru', 'alasan' => 'pendek'])->assertUnprocessable();

        $this->assertNotSoftDeleted('standards', ['id' => $s->id]);
        $this->assertSame(1, Standard::query()->where('organization_id', $this->lab->id)->count());
    }

    public function test_ganti_memindahkan_tautan_tabel_dan_bawaan_serta_memensiunkan_yang_lama(): void
    {
        $this->daftarkanStandar($this->lab);
        $p = $this->profilSampel();

        // Keadaan awal: daftar bawaan (belum ada baris tabel).
        $this->assertSame('bawaan', $this->studio($this->pemilik, 'GET', "/api/studio/alat-standar/{$p->kode()}")->json('data.sumber'));
        $awal = $this->idTertaut($p);
        $lama = $awal[0];
        $nama = Standard::query()->findOrFail($lama)->nama;
        $versiSebelum = $this->versi($this->pemilik);
        $this->travel(5)->seconds();

        $r = $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$lama}/ganti", [
            'nama' => $nama, 'no_sertifikat' => 'BARU/2026/777', 'berlaku_sampai' => '2028-06-30', 'alasan' => 'kalibrasi ulang 2026',
        ])->assertCreated();

        $baru = $r->json('data.baru.id');
        $this->assertNotSame($lama, $baru);
        $this->assertSame('BARU/2026/777', $r->json('data.baru.no_sertifikat'));
        $this->assertContains($p->kode(), $r->json('data.profil_dipindah'));
        $this->assertSoftDeleted('standards', ['id' => $lama]);

        // Daftar alat: yang baru menggantikan yang lama di tempat yang sama; sisanya tak berubah.
        $setelah = $this->idTertaut($p);
        $this->assertSame(array_map(fn ($i) => $i === $lama ? $baru : $i, $awal), $setelah);
        $this->assertSame('tabel', $this->studio($this->pemilik, 'GET', "/api/studio/alat-standar/{$p->kode()}")->json('data.sumber'));

        // Jejak audit: ganti + tautan alat, dengan pelaku dan alasan.
        $this->assertTrue(AuditLog::query()->where('entity_type', 'standards')->where('entity_id', $lama)->where('changed_by', $this->pemilik->id)->where('note', 'kalibrasi ulang 2026')->exists());
        $this->assertTrue(AuditLog::query()->where('entity_type', 'standar_profil')->where('changed_by', $this->pemilik->id)->where('note', 'like', '%Ganti standar%')->exists());

        // HP/Windows: versi konfigurasi berubah, jadi daftar standar ditarik ulang tanpa update app.
        $this->assertNotSame($versiSebelum, $this->versi($this->pemilik));
    }

    public function test_pensiunkan_lama_false_membiarkan_kedua_standar_aktif(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Unit A']);

        $r = $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$s->id}/ganti", ['nama' => 'Unit B', 'serial_number' => 'UNIT-B-1', 'alasan' => 'unit cadangan masuk', 'pensiunkan_lama' => false])->assertCreated();

        $this->assertFalse($r->json('data.lama_dipensiunkan'));
        $this->assertNotSoftDeleted('standards', ['id' => $s->id]);
        $this->assertNotSoftDeleted('standards', ['id' => $r->json('data.baru.id')]);
    }

    public function test_serial_sama_dengan_yang_lama_boleh_karena_yang_lama_dipensiunkan(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id, 'serial_number' => 'SER-001']);

        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$s->id}/ganti", ['nama' => 'Sama', 'serial_number' => 'SER-001', 'alasan' => 'sertifikat diperbarui'])->assertCreated();

        $lain = Standard::factory()->create(['organization_id' => $this->lab->id, 'serial_number' => 'SER-002']);
        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$s->id}/ganti", ['nama' => 'Lagi', 'serial_number' => 'SER-002', 'alasan' => 'bentrok serial lain'])->assertNotFound();
        $this->assertNotSoftDeleted('standards', ['id' => $lain->id]);
    }

    public function test_tanpa_pensiun_serial_sama_dengan_standar_aktif_ditolak(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id, 'serial_number' => 'SER-9']);
        $url = "/api/studio/standards/{$s->id}/ganti";

        // Serial disalin dari yang lama (tidak dikirim) maupun dikirim sama: ditolak, tak ada yang tersimpan.
        $this->studio($this->pemilik, 'POST', $url, ['nama' => 'B', 'alasan' => 'unit cadangan masuk', 'pensiunkan_lama' => false])
            ->assertUnprocessable()->assertJsonPath('kode', 'serial_bentrok');
        $this->studio($this->pemilik, 'POST', $url, ['nama' => 'B', 'serial_number' => 'SER-9', 'alasan' => 'unit cadangan masuk', 'pensiunkan_lama' => false])
            ->assertUnprocessable();
        $this->assertSame(1, Standard::query()->where('organization_id', $this->lab->id)->count());

        // Serial berbeda: boleh.
        $this->studio($this->pemilik, 'POST', $url, ['nama' => 'B', 'serial_number' => 'SER-10', 'alasan' => 'unit cadangan masuk', 'pensiunkan_lama' => false])
            ->assertCreated();
    }

    public function test_thermohygro_baru_ditolak_bila_standar_lama_tertaut_ke_alat(): void
    {
        $this->daftarkanStandar($this->lab);
        $p = $this->profilSampel();
        $lama = $this->idTertaut($p)[0];

        $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$lama}/ganti", [
            'nama' => 'TH-X', 'alasan' => 'salah jenis standar',
            'parameter_kondisi' => ['suhu' => ['indexed_value' => 20, 'correction' => -0.1, 'u95' => 0.5]],
        ])->assertUnprocessable()->assertJsonPath('kode', 'standar_bukan_acuan');

        $this->assertNotSoftDeleted('standards', ['id' => $lama]);
        $this->assertSame(0, StandarProfil::query()->count());
    }

    public function test_put_alat_standar_mengubah_versi_konfigurasi_walau_hanya_tukar_tautan(): void
    {
        $a = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Std A']);
        $b = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Std B']);
        $kode = $this->kodeProfilApaSaja();
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');

        $this->studio($this->pemilik, 'PUT', "/api/studio/alat-standar/{$kode}/standar", ['standar' => [['standard_id' => $a->id]], 'alasan' => 'tautkan standar A'])->assertOk();
        $v1 = $this->versi($teknisi);
        $this->assertSame($v1, $this->versi($teknisi), 'stabil tanpa perubahan');
        $this->travel(5)->seconds();

        // Jumlah baris sama (1), hanya isinya yang ditukar.
        $this->studio($this->pemilik, 'PUT', "/api/studio/alat-standar/{$kode}/standar", ['standar' => [['standard_id' => $b->id]], 'alasan' => 'tukar ke standar B'])->assertOk();
        $v2 = $this->versi($teknisi);
        $this->assertNotSame($v1, $v2);
        $this->travel(5)->seconds();

        $this->studio($this->pemilik, 'PUT', "/api/studio/alat-standar/{$kode}/standar", ['standar' => [], 'alasan' => 'kembali ke bawaan'])->assertOk();
        $this->assertNotSame($v2, $this->versi($teknisi));
    }

    public function test_versi_konfigurasi_lab_lain_tidak_ikut_bergeser(): void
    {
        $adminLain = $this->akunLab($this->labLain, User::ROLE_ADMIN, 'lain@sidik.test');
        $v = $this->versi($adminLain);
        $this->travel(5)->seconds();

        $s = Standard::factory()->create(['organization_id' => $this->lab->id]);
        $this->studio($this->pemilik, 'PUT', '/api/studio/alat-standar/'.$this->kodeProfilApaSaja().'/standar', ['standar' => [['standard_id' => $s->id]], 'alasan' => 'hanya lab ini'])->assertOk();

        $this->assertSame($v, $this->versi($adminLain));
    }

    public function test_sesi_lama_tetap_memegang_standar_lama_dan_angkanya_beku_setelah_ganti(): void
    {
        $lama = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Gauge Block Set Grade 0', 'ketidakpastian' => 0.0004]);
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');
        $alat = Equipment::factory()->create([
            'organization_id' => $this->lab->id,
            'customer_id' => Customer::factory()->create(['organization_id' => $this->lab->id])->id,
            'equipment_category_id' => EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'panjang'])->id,
            'satuan' => 'mm', 'resolusi' => 0.01, 'toleransi' => 0.05,
        ]);

        $this->actingAs($teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $lama->id,
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => [50.02, 50.01, 50.03]]],
        ])->assertCreated();

        $sesi = CalibrationSession::latest('id')->firstOrFail();
        $u = $sesi->uncertaintyCalculations()->value('ketidakpastian_diperluas');

        $baru = $this->studio($this->pemilik, 'POST', "/api/studio/standards/{$lama->id}/ganti", [
            'nama' => 'Gauge Block Set Grade 0', 'ketidakpastian' => 0.05, 'alasan' => 'kalibrasi ulang tahunan',
        ])->assertCreated()->json('data.baru.id');

        // Sesi lama: tetap standar lama (walau sudah dipensiunkan) dan angka beku.
        $this->actingAs($teknisi)->getJson("/api/calibrations/{$sesi->id}")->assertOk()
            ->assertJsonPath('data.standar_acuan.id', $lama->id);
        $this->assertSame($lama->id, $sesi->fresh()->standard_id);
        $this->assertEqualsWithDelta($u, $sesi->fresh()->uncertaintyCalculations()->value('ketidakpastian_diperluas'), 1e-12);

        // Dropdown lab: hanya yang baru.
        $ids = collect($this->actingAs($teknisi)->getJson('/api/standards')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$baru], $ids);

        // Sesi BARU boleh memakai yang baru.
        $this->actingAs($teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $baru,
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => [50.02, 50.01, 50.03]]],
        ])->assertCreated();
    }
}
