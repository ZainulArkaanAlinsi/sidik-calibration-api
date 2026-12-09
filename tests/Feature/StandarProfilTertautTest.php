<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\StandarProfil;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\StandarProfilTertaut;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Standar acuan per alat sebagai data (`standar_profil`, keputusan pemilik 9 Des 2026).
 * Kontrak: `docs/perintah-frontend-studio-standar-alat.md`.
 */
class StandarProfilTertautTest extends TestCase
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
            $m = new ReflectionMethod($p, 'standardTercetak');

            return $m->invoke($p);
        }

        return [];
    }

    /** Daftarkan di master lab satu standar per baris tercetak (kecuali tiap baris ke-5: sengaja tak terdaftar). */
    private function daftarkanStandar(Organization $org): void
    {
        $sudah = [];
        $n = 0;

        foreach (app(CalibrationProfileRegistry::class)->semua() as $p) {
            foreach ($this->barisKonstanta($p) as $b) {
                $nama = $b['cocok'][0] ?? $b['nama'] ?? null;

                if ($nama === null || isset($sudah[$nama]) || ++$n % 5 === 0) {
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

    /** @return array<string, mixed> */
    private function usageCheck(array $bentuk): array
    {
        return array_values(array_filter($bentuk['bagian'] ?? [], fn ($b) => ($b['kode'] ?? null) === 'usage_check'));
    }

    public function test_semai_menghasilkan_lembar_identik_untuk_semua_profil(): void
    {
        $this->daftarkanStandar($this->lab);
        $this->daftarkanStandar($this->labLain);
        $alat = new Equipment(['organization_id' => $this->lab->id]);
        $tertaut = app(StandarProfilTertaut::class);

        $punyaUsageCheck = 0;
        $dibandingkan = 0;

        foreach (app(CalibrationProfileRegistry::class)->semua() as $p) {
            try {
                $sebelum = $p->bentukLembarKerja(false, $alat);
            } catch (\Throwable) {
                continue; // ProfilGenerik dsb.: memang tak menyusun lembar.
            }

            $this->assertLessThanOrEqual(1, count($this->usageCheck($sebelum)), "{$p->kode()}: lebih dari satu usage_check");

            $n = $tertaut->semai($p, $this->lab->id, true);
            $sesudah = $p->terapkanStandarProfil($sebelum, $alat);

            $this->assertSame($sebelum, $sesudah, "{$p->kode()}: lembar berubah setelah penyemaian");
            $dibandingkan++;

            if ($this->usageCheck($sebelum) !== []) {
                $punyaUsageCheck++;
            }

            $this->assertSame(
                $n,
                StandarProfil::query()->where('organization_id', $this->lab->id)->where('kode_profil', $p->kode())->count(),
                "{$p->kode()}: jumlah baris tabel",
            );
        }

        $this->assertGreaterThan(10, $dibandingkan);
        $this->assertGreaterThan(5, $punyaUsageCheck);
        $this->assertGreaterThan(0, StandarProfil::query()->count());
        // Lab lain tak tersentuh.
        $this->assertSame(0, StandarProfil::query()->where('organization_id', $this->labLain->id)->count());
    }

    public function test_semai_idempoten_dan_dry_run_tidak_menulis(): void
    {
        $this->daftarkanStandar($this->lab);

        $this->artisan('standar-profil:semai')->assertSuccessful();
        $this->assertSame(0, StandarProfil::query()->count());

        $this->artisan('standar-profil:semai', ['--jalankan' => true])->assertSuccessful();
        $jumlah = StandarProfil::query()->count();
        $this->assertGreaterThan(0, $jumlah);

        $this->artisan('standar-profil:semai', ['--jalankan' => true])->assertSuccessful();
        $this->assertSame($jumlah, StandarProfil::query()->count());
    }

    /** Profil sampel: punya usage_check dengan >= 2 standar terdaftar. */
    private function profilSampel(): CalibrationProfile
    {
        $alat = new Equipment(['organization_id' => $this->lab->id]);

        foreach (app(CalibrationProfileRegistry::class)->semua() as $p) {
            try {
                $uc = $this->usageCheck($p->bentukLembarKerja(false, $alat));
            } catch (\Throwable) {
                continue;
            }

            $terdaftar = $uc === [] ? [] : array_filter($uc[0]['baris'], fn ($b) => ($b['standard_id'] ?? null) !== null);

            if (count($terdaftar) >= 2) {
                return $p;
            }
        }

        $this->fail('Tidak ada profil sampel.');
    }

    public function test_lembar_kerja_http_tidak_berubah_sebelum_dan_sesudah_semai(): void
    {
        $this->daftarkanStandar($this->lab);
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');
        $kunjungi = fn (string $nama) => $this->actingAs($teknisi)
            ->getJson('/api/calibrations/lembar-kerja?instrumen='.urlencode($nama))->assertOk()->json();

        $sampel = [$this->profilSampel()];
        foreach (app(CalibrationProfileRegistry::class)->semua() as $p) {
            if (count($sampel) < 4 && $p->kode() !== $sampel[0]->kode() && $this->barisKonstanta($p) !== []) {
                $sampel[] = $p;
            }
        }

        $sebelum = [];
        foreach ($sampel as $p) {
            $sebelum[$p->kode()] = $kunjungi($p->namaAlatKemampuan());
        }

        $this->artisan('standar-profil:semai', ['--jalankan' => true])->assertSuccessful();

        foreach ($sampel as $p) {
            $this->assertSame($sebelum[$p->kode()], $kunjungi($p->namaAlatKemampuan()), "{$p->kode()}: respons lembar berubah");
        }
    }

    public function test_put_menetapkan_urutan_label_dan_berlaku_langsung_di_lembar(): void
    {
        $this->daftarkanStandar($this->lab);
        $p = $this->profilSampel();
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');

        $detail = $this->studio($this->pemilik, 'GET', "/api/studio/alat-standar/{$p->kode()}")->assertOk();
        $this->assertSame('bawaan', $detail->json('data.sumber'));
        $ids = array_column($detail->json('data.standar'), 'standard_id');
        $this->assertGreaterThanOrEqual(2, count($ids));

        // Balik urutan, dan beri label cetak pada yang pertama.
        $baru = array_reverse($ids);
        $r = $this->studio($this->pemilik, 'PUT', "/api/studio/alat-standar/{$p->kode()}/standar", [
            'standar' => array_map(fn ($id, $i) => ['standard_id' => $id, 'urutan' => $i, 'label_cetak' => $i === 0 ? 'Tulisan Kertas' : null], $baru, array_keys($baru)),
            'alasan' => 'Penyesuaian standar lab untuk alat ini',
        ])->assertOk();
        $this->assertSame('tabel', $r->json('data.sumber'));
        $this->assertSame($baru, array_column($r->json('data.standar'), 'standard_id'));

        $lembar = $this->actingAs($teknisi)->getJson('/api/calibrations/lembar-kerja?instrumen='.urlencode($p->namaAlatKemampuan()))->assertOk()->json();
        $uc = $this->usageCheck($lembar['data']);
        $terdaftar = array_values(array_filter($uc[0]['baris'], fn ($b) => $b['standard_id'] !== null));
        $this->assertSame($baru, array_column($terdaftar, 'standard_id'));
        $this->assertSame('Tulisan Kertas', $terdaftar[0]['label_cetak']);

        // Audit: pelaku, alasan, sebelum/sesudah.
        $audit = AuditLog::query()->where('entity_type', 'standar_profil')->latest('id')->firstOrFail();
        $this->assertSame($this->pemilik->id, (int) $audit->changed_by);
        $this->assertSame('Penyesuaian standar lab untuk alat ini', $audit->note);
        $this->assertSame('bawaan', $audit->old_data['sumber']);
        $this->assertCount(count($baru), $audit->new_data['standar']);

        // Daftar kosong = kembali ke bawaan.
        $this->studio($this->pemilik, 'PUT', "/api/studio/alat-standar/{$p->kode()}/standar", ['standar' => [], 'alasan' => 'Kembali ke bawaan profil'])
            ->assertOk()->assertJsonPath('data.sumber', 'bawaan');
        $this->assertSame(0, StandarProfil::query()->where('kode_profil', $p->kode())->count());
    }

    public function test_satu_standar_melayani_banyak_alat(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Std Bersama', 'parameter_kondisi' => null]);

        foreach (['conductivity_meter', 'ph_meter'] as $kode) {
            $this->studio($this->pemilik, 'PUT', "/api/studio/alat-standar/{$kode}/standar", [
                'standar' => [['standard_id' => $s->id]], 'alasan' => 'Standar dipakai bersama',
            ])->assertOk();
        }

        $this->assertSame(2, StandarProfil::query()->where('standard_id', $s->id)->count());
        $this->studio($this->pemilik, 'GET', '/api/studio/alat-standar')->assertOk()
            ->assertJsonFragment(['kode' => 'ph_meter', 'sumber' => 'tabel', 'jumlah_standar' => 1]);
    }

    public function test_detail_dan_daftar_memuat_paket_acuan_dan_identitas(): void
    {
        $this->daftarkanStandar($this->lab);
        $r = $this->studio($this->pemilik, 'GET', '/api/studio/alat-standar')->assertOk();
        $this->assertNotEmpty($r->json('data'));
        $this->assertArrayHasKey('kode_paket_acuan', $r->json('data.0'));

        $this->artisan('acuan:impor-awal', ['profil' => 'micrometer', '--organisasi' => $this->lab->id])->assertSuccessful();
        $d = $this->studio($this->pemilik, 'GET', '/api/studio/alat-standar/micrometer')->assertOk();
        $this->assertNotNull($d->json('data.paket_acuan.versi_aktif_id'));
        $this->assertSame('micrometer', $d->json('data.kode_paket_acuan'));

        if ($d->json('data.standar') !== []) {
            $this->assertArrayHasKey('no_sertifikat', $d->json('data.standar.0'));
            $this->assertArrayHasKey('berlaku_sampai', $d->json('data.standar.0'));
        }
    }

    public function test_isolasi_lab_lain_dan_peran(): void
    {
        $asing = Standard::factory()->create(['organization_id' => $this->labLain->id, 'nama' => 'Std Lab Lain', 'parameter_kondisi' => null]);
        $this->studio($this->pemilik, 'PUT', '/api/studio/alat-standar/conductivity_meter/standar', [
            'standar' => [['standard_id' => $asing->id]], 'alasan' => 'Mencoba standar lab lain',
        ])->assertNotFound();
        $this->assertSame(0, StandarProfil::query()->count());

        $this->studio($this->pemilik, 'GET', '/api/studio/alat-standar/tidak_ada')->assertNotFound();

        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');
        $this->studio($admin, 'GET', '/api/studio/alat-standar')->assertForbidden();
        $this->studio($admin, 'PUT', '/api/studio/alat-standar/conductivity_meter/standar', ['standar' => [], 'alasan' => 'Admin tidak boleh'])->assertForbidden();
    }

    public function test_thermohygro_dan_validasi_ditolak(): void
    {
        $th = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'TH-9', 'parameter_kondisi' => ['suhu' => []]]);
        $this->studio($this->pemilik, 'PUT', '/api/studio/alat-standar/conductivity_meter/standar', [
            'standar' => [['standard_id' => $th->id]], 'alasan' => 'Thermohygro bukan acuan',
        ])->assertStatus(422)->assertJsonPath('kode', 'standar_bukan_acuan');

        $this->studio($this->pemilik, 'PUT', '/api/studio/alat-standar/conductivity_meter/standar', ['standar' => []])->assertStatus(422);
    }

    public function test_ubah_identitas_standar_berlaku_langsung_dan_terjejak(): void
    {
        $this->daftarkanStandar($this->lab);
        $p = $this->profilSampel();
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');
        $id = $this->studio($this->pemilik, 'GET', "/api/studio/alat-standar/{$p->kode()}")->json('data.standar.0.standard_id');

        $this->studio($this->pemilik, 'PUT', "/api/studio/standards/{$id}", ['no_sertifikat' => 'BARU/2026/001'])->assertOk();

        $lembar = $this->actingAs($teknisi)->getJson('/api/calibrations/lembar-kerja?instrumen='.urlencode($p->namaAlatKemampuan()))->assertOk()->json();
        $baris = collect($this->usageCheck($lembar['data'])[0]['baris'])->firstWhere('standard_id', $id);
        $this->assertSame('BARU/2026/001', $baris['no_sertifikat']);

        $this->assertTrue(AuditLog::query()->where('entity_type', 'standards')->where('entity_id', $id)->where('action', 'diubah')->where('changed_by', $this->pemilik->id)->exists());
    }

    public function test_standar_tertaut_yang_dihapus_tetap_tampil_sebagai_tidak_terdaftar(): void
    {
        $this->daftarkanStandar($this->lab);
        $p = $this->profilSampel();
        $teknisi = $this->akunLab($this->lab, User::ROLE_TEKNISI, 'teknisi@sidik.test');
        $ids = array_column($this->studio($this->pemilik, 'GET', "/api/studio/alat-standar/{$p->kode()}")->json('data.standar'), 'standard_id');

        $this->studio($this->pemilik, 'PUT', "/api/studio/alat-standar/{$p->kode()}/standar", [
            'standar' => array_map(fn ($id) => ['standard_id' => $id], $ids), 'alasan' => 'Tautkan semua standar bawaan',
        ])->assertOk();

        $hapus = $ids[0];
        $nama = Standard::findOrFail($hapus)->nama;
        Standard::findOrFail($hapus)->delete();

        $lembar = $this->actingAs($teknisi)->getJson('/api/calibrations/lembar-kerja?instrumen='.urlencode($p->namaAlatKemampuan()))->assertOk()->json();
        $baris = $this->usageCheck($lembar['data'])[0]['baris'];
        $this->assertNotContains($hapus, array_column($baris, 'standard_id'));
        $this->assertContains(false, array_column($baris, 'terdaftar'));
        $this->assertGreaterThanOrEqual(count($ids), count($baris));

        $detail = $this->studio($this->pemilik, 'GET', "/api/studio/alat-standar/{$p->kode()}")->assertOk();
        $this->assertTrue(collect($detail->json('data.standar'))->firstWhere('standard_id', $hapus)['dihapus']);
        $this->assertNotSame('', $nama);
    }

    public function test_standar_tertaut_yang_jadi_thermohygro_tidak_lenyap(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Std Berubah', 'parameter_kondisi' => null]);
        $this->studio($this->pemilik, 'PUT', '/api/studio/alat-standar/conductivity_meter/standar', [
            'standar' => [['standard_id' => $s->id]], 'alasan' => 'Tautkan standar uji',
        ])->assertOk();
        $s->update(['parameter_kondisi' => ['suhu' => []]]);

        $bentuk = ['bagian' => [['kode' => 'usage_check', 'baris' => [['label' => 'X', 'standard_id' => null, 'terdaftar' => false]]]]];
        $hasil = app(StandarProfilTertaut::class)->terapkan($bentuk, $this->lab->id, 'conductivity_meter');
        $labels = array_column($hasil['bagian'][0]['baris'], 'label');
        $this->assertContains('Std Berubah', $labels);
        $this->assertContains(false, array_column($hasil['bagian'][0]['baris'], 'terdaftar'));

        $detail = $this->studio($this->pemilik, 'GET', '/api/studio/alat-standar/conductivity_meter')->assertOk();
        $this->assertTrue($detail->json('data.standar.0.bukan_acuan'));
    }

    public function test_put_berurutan_dua_kali_aman(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Std A', 'parameter_kondisi' => null]);
        $uri = '/api/studio/alat-standar/conductivity_meter/standar';
        $badan = ['standar' => [['standard_id' => $s->id]], 'alasan' => 'Simpan berurutan dua kali'];

        $this->studio($this->pemilik, 'PUT', $uri, $badan)->assertOk();
        $this->studio($this->pemilik, 'PUT', $uri, $badan)->assertOk();
        $this->assertSame(1, StandarProfil::query()->count());
    }

    public function test_bentrok_unik_saat_simpan_jadi_409_bukan_500(): void
    {
        $s = Standard::factory()->create(['organization_id' => $this->lab->id, 'nama' => 'Std A', 'parameter_kondisi' => null]);

        // Dipasang SEBELUM request pertama: instance controller di-cache per rute.
        $palsu = \Mockery::mock(StandarProfilTertaut::class)->makePartial();
        $palsu->shouldReceive('tetapkan')->andThrow(new UniqueConstraintViolationException('sqlite', 'insert', [], new \Exception('dup')));
        $this->app->instance(StandarProfilTertaut::class, $palsu);

        $this->studio($this->pemilik, 'PUT', '/api/studio/alat-standar/conductivity_meter/standar', [
            'standar' => [['standard_id' => $s->id]], 'alasan' => 'Simpan bentrok unik',
        ])->assertStatus(409)->assertJsonPath('kode', 'bentrok_simpan');
    }
}
