<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\Profiles\MicrometerProfile;
use App\Services\Calibration\Profiles\ProfilGenerik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio P1 — ubah/hapus angka CMC (`/api/studio/kemampuan`).
 * Kontrak: `docs/perintah-frontend-studio-pengguna.md` §Kemampuan.
 */
class StudioKemampuanApiTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    private EquipmentCategory $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
        $this->kategori = EquipmentCategory::factory()->create([
            'organization_id' => $this->lab->id, 'kode' => 'panjang', 'nama' => 'Panjang',
        ]);
    }

    private function kemampuan(array $atribut = [], ?EquipmentCategory $kat = null): CalibrationCapability
    {
        $kat ??= $this->kategori;

        return CalibrationCapability::factory()->create([
            'organization_id' => $kat->organization_id,
            'equipment_category_id' => $kat->id,
            'nama_alat' => 'Vernier Caliper',
            'range_min' => 0, 'range_max' => 100,
            'ketidakpastian_terbaik' => 0.05, 'satuan_ketidakpastian' => 'mm', 'faktor_cakupan' => 2,
            ...$atribut,
        ]);
    }

    /** Baris buatan admin (bukan salinan lampiran): tak butuh konfirmasi. */
    private function kemampuanAdmin(array $atribut = []): CalibrationCapability
    {
        $k = $this->kemampuan($atribut);
        $k->sumber = CalibrationCapability::SUMBER_ADMIN;
        CalibrationCapability::tanpaAudit(fn () => $k->save());

        return $k->fresh();
    }

    /** Jumlah baris audit hasil aksi Studio (diubah/dihapus); `dibikin` dari factory tidak dihitung. */
    private function jejakTulis(): int
    {
        return AuditLog::where('entity_type', 'calibration_capabilities')
            ->whereIn('action', [AuditLog::ACTION_DIUBAH, AuditLog::ACTION_DIHAPUS])->count();
    }

    /** Angka tersimpan sebuah sesi (uncertainty_calculations), untuk dibandingkan utuh. */
    private function snapshotHitung(int $sesiId): string
    {
        return json_encode(DB::table('uncertainty_calculations')
            ->where('calibration_session_id', $sesiId)->orderBy('id')->get()->all());
    }

    private function adaRiwayat(CalibrationCapability $k): CalibrationSession
    {
        $pt = Customer::factory()->create(['organization_id' => $k->organization_id]);
        $alat = Equipment::factory()->create([
            'organization_id' => $k->organization_id, 'customer_id' => $pt->id,
            'equipment_category_id' => $k->equipment_category_id, 'nama_alat_kemampuan' => $k->nama_alat,
        ]);

        return CalibrationSession::factory()->create([
            'organization_id' => $k->organization_id, 'equipment_id' => $alat->id,
        ]);
    }

    public function test_ubah_angka_menulis_audit_lama_baru_pelaku_dan_alasan(): void
    {
        $k = $this->kemampuanAdmin();

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'ketidakpastian_terbaik' => 0.08, 'range_max' => 150, 'metode' => 'IK-99',
            'alasan' => 'Revisi lampiran 2026',
        ])->assertOk()->assertJsonPath('data.ketidakpastian_terbaik', 0.08);

        $k->refresh();
        $this->assertSame(0.08, $k->ketidakpastian_terbaik);
        $this->assertSame(150.0, $k->range_max);
        $this->assertSame('IK-99', $k->metode);

        // Tepat SATU baris audit (audit otomatis model dimatikan), lengkap.
        $baris = AuditLog::query()->where('entity_type', 'calibration_capabilities')
            ->where('entity_id', $k->id)->where('action', AuditLog::ACTION_DIUBAH)->get();
        $this->assertCount(1, $baris);
        $a = $baris->first();
        $this->assertSame($this->pemilik->id, $a->changed_by);
        $this->assertSame($this->lab->id, $a->organization_id);
        $this->assertEquals(0.05, $a->old_data['ketidakpastian_terbaik']);
        $this->assertEquals(0.08, $a->new_data['ketidakpastian_terbaik']);
        $this->assertEquals(100, $a->old_data['range_max']);
        $this->assertEquals(150, $a->new_data['range_max']);
        $this->assertSame('super_admin', $a->new_data['peran_pelaku']);
        $this->assertSame('Revisi lampiran 2026', $a->new_data['alasan']);
    }

    public function test_validasi_angka_dan_alasan_wajib(): void
    {
        $k = $this->kemampuanAdmin();
        $url = "/api/studio/kemampuan/{$k->id}";

        $this->studio($this->pemilik, 'PUT', $url, ['ketidakpastian_terbaik' => 0.1])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');

        foreach ([
            ['ketidakpastian_terbaik' => 0, 'x' => 'ketidakpastian_terbaik'],
            ['ketidakpastian_terbaik' => -1, 'x' => 'ketidakpastian_terbaik'],
            ['ketidakpastian_terbaik' => 'abc', 'x' => 'ketidakpastian_terbaik'],
            ['ketidakpastian_terbaik' => null, 'x' => 'ketidakpastian_terbaik'],
            ['faktor_cakupan' => 0.5, 'x' => 'faktor_cakupan'],
            ['faktor_cakupan' => 11, 'x' => 'faktor_cakupan'],
            ['range_min' => 100, 'range_max' => 50, 'x' => 'range_max'],
            ['range_min' => 50, 'range_max' => 50, 'x' => 'range_max'],
            ['range_min' => 5, 'range_max' => null, 'x' => 'range_max'],
        ] as $kasus) {
            $kolom = $kasus['x'];
            unset($kasus['x']);

            $this->studio($this->pemilik, 'PUT', $url, $kasus + ['alasan' => 'uji validasi'])
                ->assertStatus(422)->assertJsonValidationErrors($kolom);
        }

        $k->refresh();
        $this->assertSame(0.05, $k->ketidakpastian_terbaik);
        $this->assertSame(0.0, $k->range_min);
        $this->assertSame(100.0, $k->range_max);
        $this->assertSame(0, $this->jejakTulis());
    }

    public function test_tanpa_perubahan_tidak_menulis_audit(): void
    {
        $k = $this->kemampuanAdmin();

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'ketidakpastian_terbaik' => 0.05, 'alasan' => 'kirim ulang sama',
        ])->assertOk()->assertJsonPath('message', 'Tidak ada perubahan.');

        $this->assertSame(0, $this->jejakTulis());
    }

    public function test_baris_lampiran_akreditasi_butuh_konfirmasi_dan_k_tetap_2(): void
    {
        $k = $this->kemampuan(); // sumber akreditasi (bawaan factory)
        $this->assertTrue($k->dariAkreditasi());
        $url = "/api/studio/kemampuan/{$k->id}";

        $this->studio($this->pemilik, 'PUT', $url, ['ketidakpastian_terbaik' => 0.2, 'alasan' => 'uji'])
            ->assertStatus(422)->assertJsonPath('kode', 'konfirmasi_lampiran_wajib');
        $this->assertSame(0.05, $k->fresh()->ketidakpastian_terbaik);

        $this->studio($this->pemilik, 'PUT', $url, [
            'faktor_cakupan' => 3, 'konfirmasi_lampiran' => true, 'alasan' => 'uji',
        ])->assertStatus(422)->assertJsonValidationErrors('faktor_cakupan');

        $this->studio($this->pemilik, 'PUT', $url, [
            'ketidakpastian_terbaik' => 0.2, 'konfirmasi_lampiran' => true, 'alasan' => 'Lampiran revisi 2026',
        ])->assertOk();
        $this->assertSame(0.2, $k->fresh()->ketidakpastian_terbaik);

        // Kolom bebas-lampiran (metode) tidak butuh konfirmasi.
        $this->studio($this->pemilik, 'PUT', $url, ['metode' => 'IK-01', 'alasan' => 'uji'])->assertOk();
    }

    public function test_sertifikat_terbit_tidak_berubah_angka_tersimpan_utuh(): void
    {
        $k = $this->kemampuanAdmin();
        $sesi = $this->adaRiwayat($k);
        DB::table('uncertainty_calculations')->insert([
            'calibration_session_id' => $sesi->id, 'titik_ke' => 1, 'titik_ukur' => 10, 'rata_rata' => 10.01,
            'error' => 0.01, 'koreksi' => -0.01, 'jumlah_pengulangan' => 3, 'type_a' => 0.001, 'type_b' => 0.002,
            'ketidakpastian_gabungan' => 0.0025, 'faktor_cakupan_k' => 2, 'ketidakpastian_diperluas' => 0.05,
            'keputusan' => 'PASS', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sebelum = $this->snapshotHitung($sesi->id);

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'ketidakpastian_terbaik' => 0.5, 'alasan' => 'uji tidak menyentuh riwayat',
        ])->assertOk();

        $this->assertSame($sebelum, $this->snapshotHitung($sesi->id));
        $this->assertNotSame('[]', $sebelum);
    }

    public function test_hapus_409_bila_ada_riwayat_dan_hapus_lunak_beralasan_bila_tidak(): void
    {
        $dipakai = $this->kemampuanAdmin();
        $this->adaRiwayat($dipakai);

        $this->studio($this->pemilik, 'DELETE', "/api/studio/kemampuan/{$dipakai->id}", ['alasan' => 'uji hapus'])
            ->assertStatus(409)
            ->assertJsonPath('kode', 'kemampuan_dipakai_riwayat')
            ->assertJsonPath('jumlah_sesi', 1);
        $this->assertNull($dipakai->fresh()->deleted_at);

        $bebas = $this->kemampuanAdmin(['nama_alat' => 'Micrometer']);
        $this->studio($this->pemilik, 'DELETE', "/api/studio/kemampuan/{$bebas->id}", [])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');

        $this->studio($this->pemilik, 'DELETE', "/api/studio/kemampuan/{$bebas->id}", ['alasan' => 'Salah entri'])
            ->assertOk();
        $this->assertSoftDeleted('calibration_capabilities', ['id' => $bebas->id]);

        $a = AuditLog::query()->where('entity_id', $bebas->id)->where('action', AuditLog::ACTION_DIHAPUS)->sole();
        $this->assertSame('Micrometer', $a->old_data['nama_alat']);
        $this->assertSame('Salah entri', $a->new_data['alasan']);
        $this->assertSame('super_admin', $a->new_data['peran_pelaku']);
        $this->assertSame($this->pemilik->id, $a->changed_by);
    }

    public function test_hapus_baris_akreditasi_butuh_konfirmasi(): void
    {
        $k = $this->kemampuan(['nama_alat' => 'Sieve']);

        $this->studio($this->pemilik, 'DELETE', "/api/studio/kemampuan/{$k->id}", ['alasan' => 'uji'])
            ->assertStatus(422)->assertJsonPath('kode', 'konfirmasi_lampiran_wajib');
        $this->assertNull($k->fresh()->deleted_at);

        $this->studio($this->pemilik, 'DELETE', "/api/studio/kemampuan/{$k->id}", [
            'alasan' => 'Lampiran dicabut', 'konfirmasi_lampiran' => true,
        ])->assertOk();
    }

    public function test_isolasi_lab_404_dan_daftar_hanya_lab_sendiri(): void
    {
        $katLain = EquipmentCategory::factory()->create(['organization_id' => $this->labLain->id, 'kode' => 'massa', 'nama' => 'Massa']);
        $milik = $this->kemampuanAdmin();
        $asing = $this->kemampuan(['nama_alat' => 'Neraca'], $katLain);

        $id = collect($this->studio($this->pemilik, 'GET', '/api/studio/kemampuan')->assertOk()->json('data'))
            ->pluck('id')->all();
        $this->assertSame([$milik->id], $id);

        $this->studio($this->pemilik, 'GET', "/api/studio/kemampuan/{$asing->id}")->assertNotFound();
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$asing->id}", [
            'ketidakpastian_terbaik' => 9, 'alasan' => 'uji lintas lab',
        ])->assertNotFound();
        $this->studio($this->pemilik, 'DELETE', "/api/studio/kemampuan/{$asing->id}", ['alasan' => 'uji lintas lab'])
            ->assertNotFound();

        $asing->refresh();
        $this->assertSame(0.05, $asing->ketidakpastian_terbaik);
        $this->assertNull($asing->deleted_at);
        $this->assertSame(0, AuditLog::where('entity_type', 'calibration_capabilities')
            ->whereIn('action', [AuditLog::ACTION_DIUBAH, AuditLog::ACTION_DIHAPUS])->count());
    }

    public function test_tambah_kemampuan_201_di_lab_sendiri_dengan_audit_dan_sumber_admin(): void
    {
        $r = $this->studio($this->pemilik, 'POST', '/api/studio/kemampuan', [
            'kategori_kode' => 'panjang', 'nama_alat' => '  Mikrometer   Luar ', 'parameter' => 'Panjang',
            'satuan' => 'mm', 'range_min' => 0, 'range_max' => 25,
            'ketidakpastian_terbaik' => 0.002, 'satuan_ketidakpastian' => 'mm', 'faktor_cakupan' => 2,
            'metode' => 'IK-01', 'alasan' => 'Lampiran revisi 2026',
            // tidak boleh datang dari klien:
            'sumber' => 'akreditasi', 'organization_id' => $this->labLain->id,
        ])->assertCreated()
            ->assertJsonPath('data.nama_alat', 'Mikrometer Luar')
            ->assertJsonPath('data.kategori_kode', 'panjang')
            ->assertJsonPath('data.sumber', 'admin')
            ->assertJsonPath('data.tanpa_cmc', false)
            ->assertJsonPath('data.dari_akreditasi', false);

        $id = $r->json('data.id');
        $k = CalibrationCapability::findOrFail($id);
        $this->assertSame($this->lab->id, $k->organization_id);

        $baris = AuditLog::query()->where('entity_type', 'calibration_capabilities')->where('entity_id', $id)->get();
        $this->assertCount(1, $baris);
        $this->assertSame(AuditLog::ACTION_DIBIKIN, $baris->first()->action);
        $this->assertSame($this->pemilik->id, $baris->first()->changed_by);
        $this->assertSame('Lampiran revisi 2026', $baris->first()->new_data['alasan']);
        $this->assertSame('super_admin', $baris->first()->new_data['peran_pelaku']);
    }

    public function test_tambah_kemampuan_hanya_nama_boleh_tanpa_cmc(): void
    {
        $this->studio($this->pemilik, 'POST', '/api/studio/kemampuan', [
            'kategori_kode' => 'panjang', 'nama_alat' => 'Jangka Sorong Baru', 'alasan' => 'Alat baru',
        ])->assertCreated()->assertJsonPath('data.tanpa_cmc', true);
    }

    public function test_tambah_kemampuan_validasi_422(): void
    {
        $this->kemampuan(['nama_alat' => 'Vernier Caliper']);
        $url = '/api/studio/kemampuan';
        $dasar = ['kategori_kode' => 'panjang', 'nama_alat' => 'Alat X', 'alasan' => 'uji'];

        $this->studio($this->pemilik, 'POST', $url, [])->assertStatus(422)
            ->assertJsonValidationErrors(['kategori_kode', 'nama_alat', 'alasan']);
        $this->studio($this->pemilik, 'POST', $url, ['nama_alat' => 'Alat X', 'kategori_kode' => 'panjang'])
            ->assertStatus(422)->assertJsonValidationErrors(['alasan']);
        // nama kembar (tak peduli huruf besar-kecil) -- aturan diwarisi dari rute lab
        $this->studio($this->pemilik, 'POST', $url, [...$dasar, 'nama_alat' => 'vernier caliper'])
            ->assertStatus(422)->assertJsonValidationErrors(['nama_alat']);
        $this->studio($this->pemilik, 'POST', $url, [...$dasar, 'kategori_kode' => 'tidak-ada'])
            ->assertStatus(422)->assertJsonValidationErrors(['kategori_kode']);
        $this->studio($this->pemilik, 'POST', $url, [...$dasar, 'ketidakpastian_terbaik' => 0, 'satuan_ketidakpastian' => 'mm'])
            ->assertStatus(422)->assertJsonValidationErrors(['ketidakpastian_terbaik']);
        $this->studio($this->pemilik, 'POST', $url, [...$dasar, 'ketidakpastian_terbaik' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['satuan_ketidakpastian']);
        $this->studio($this->pemilik, 'POST', $url, [...$dasar, 'faktor_cakupan' => 11])
            ->assertStatus(422)->assertJsonValidationErrors(['faktor_cakupan']);
        $this->studio($this->pemilik, 'POST', $url, [...$dasar, 'range_min' => 5, 'range_max' => 5])
            ->assertStatus(422)->assertJsonValidationErrors(['range_max']);

        $this->assertSame(1, CalibrationCapability::count());
    }

    public function test_tambah_kemampuan_ditolak_untuk_selain_super_admin_dan_token_lab(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $pengguna = $this->akunLab($this->lab, $peran, "tambah-{$peran}@sidik.test");
            $this->studio($pengguna, 'POST', '/api/studio/kemampuan', [
                'kategori_kode' => 'panjang', 'nama_alat' => 'Alat X', 'alasan' => 'uji',
            ])->assertForbidden();
        }

        // Token lab biasa (ability `internal`) bukan token Studio.
        $this->app['auth']->forgetGuards();
        $tokenLab = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;
        $this->withToken($tokenLab)->postJson('/api/studio/kemampuan', [
            'kategori_kode' => 'panjang', 'nama_alat' => 'Alat X', 'alasan' => 'uji',
        ])->assertForbidden();

        $this->assertSame(0, CalibrationCapability::count());
    }

    public function test_tambah_kemampuan_tidak_menembus_lab_lain(): void
    {
        EquipmentCategory::factory()->create([
            'organization_id' => $this->labLain->id, 'kode' => 'massa', 'nama' => 'Massa',
        ]);

        // Kategori lab lain tidak terlihat dari lab ini.
        $this->studio($this->pemilik, 'POST', '/api/studio/kemampuan', [
            'kategori_kode' => 'massa', 'nama_alat' => 'Timbangan', 'alasan' => 'uji',
        ])->assertStatus(422)->assertJsonValidationErrors(['kategori_kode']);
        $this->assertSame(0, CalibrationCapability::count());

        // Nama yang sama di lab lain bukan kembar.
        $katLain = EquipmentCategory::query()->where('organization_id', $this->labLain->id)->first();
        $this->kemampuan(['nama_alat' => 'Vernier Caliper'], $katLain);
        $this->studio($this->pemilik, 'POST', '/api/studio/kemampuan', [
            'kategori_kode' => 'panjang', 'nama_alat' => 'Vernier Caliper', 'alasan' => 'uji',
        ])->assertCreated();
    }

    public function test_peran_selain_super_admin_403_dan_token_studio_tetap_403_di_rute_lab(): void
    {
        $k = $this->kemampuanAdmin();

        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $pengguna = $this->akunLab($this->lab, $peran, "{$peran}@sidik.test");

            foreach ([$k->id, 99999999] as $id) {
                $this->studio($pengguna, 'PUT', "/api/studio/kemampuan/{$id}", ['ketidakpastian_terbaik' => 9, 'alasan' => 'x'])->assertForbidden();
                $this->studio($pengguna, 'DELETE', "/api/studio/kemampuan/{$id}", ['alasan' => 'x'])->assertForbidden();
                $this->studio($pengguna, 'GET', "/api/studio/kemampuan/{$id}")->assertForbidden();
            }
            $this->studio($pengguna, 'GET', '/api/studio/kemampuan')->assertForbidden();
        }

        $this->assertSame(0.05, $k->fresh()->ketidakpastian_terbaik);

        $this->studio($this->pemilik, 'GET', '/api/categories/panjang')
            ->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');
        $this->studio($this->pemilik, 'POST', '/api/categories/panjang/kemampuan', ['nama_alat' => 'Baru'])
            ->assertForbidden()->assertJsonPath('kode', 'bukan_aplikasi_ini');
    }

    public function test_rute_kemampuan_bergerbang_studio_super_admin_dan_throttle(): void
    {
        $ditemukan = [];

        foreach (Route::getRoutes()->getRoutes() as $rute) {
            if (! str_starts_with($rute->uri(), 'api/studio/kemampuan')) {
                continue;
            }

            $mw = $rute->gatherMiddleware();
            $this->assertContains('studio', $mw);
            $this->assertContains('role:super_admin', $mw);
            $this->assertNotContains('aplikasi:internal', $mw);
            $this->assertNotEmpty(array_filter($mw, fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:studio-')));

            foreach ($rute->methods() as $m) {
                if ($m !== 'HEAD') {
                    $ditemukan[] = $m.' '.$rute->uri();
                }
            }
        }

        sort($ditemukan);
        $this->assertSame([
            'DELETE api/studio/kemampuan/{capability}',
            'GET api/studio/kemampuan',
            'GET api/studio/kemampuan/{capability}',
            'POST api/studio/kemampuan',
            'PUT api/studio/kemampuan/{capability}',
        ], $ditemukan);
    }

    // --- Identitas (kategori_kode, nama_alat, parameter) lewat PUT — 10 Des 2026 ---

    public function test_ubah_tiap_kolom_identitas_menulis_audit_lama_baru(): void
    {
        $massa = EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'massa', 'nama' => 'Massa']);
        $k = $this->kemampuanAdmin(['nama_alat' => 'Alat Uji Lokal']);

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'nama_alat' => '  Jangka   Sorong ', 'alasan' => 'Samakan nama dengan lampiran',
        ])->assertOk()->assertJsonPath('data.nama_alat', 'Jangka Sorong');

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'parameter' => 'Luar', 'alasan' => 'Pisah per besaran',
        ])->assertOk()->assertJsonPath('data.parameter', 'Luar');

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'kategori_kode' => 'massa', 'alasan' => 'Salah kategori',
        ])->assertOk()->assertJsonPath('data.kategori_kode', 'massa');

        $k->refresh();
        $this->assertSame('Jangka Sorong', $k->nama_alat);
        $this->assertSame('Luar', $k->parameter);
        $this->assertSame($massa->id, $k->equipment_category_id);

        $a = AuditLog::where('entity_type', 'calibration_capabilities')->where('entity_id', $k->id)
            ->where('action', AuditLog::ACTION_DIUBAH)->orderBy('id')->get();
        $this->assertCount(3, $a);
        $this->assertSame('Alat Uji Lokal', $a[0]->old_data['nama_alat']);
        $this->assertSame('Jangka Sorong', $a[0]->new_data['nama_alat']);
        $this->assertNull($a[1]->old_data['parameter']);
        $this->assertSame('Luar', $a[1]->new_data['parameter']);
        $this->assertSame('panjang', $a[2]->old_data['kategori_kode']);
        $this->assertSame('massa', $a[2]->new_data['kategori_kode']);
        $this->assertSame('Salah kategori', $a[2]->new_data['alasan']);
    }

    public function test_identitas_kembar_422_dan_alasan_tetap_wajib(): void
    {
        $k = $this->kemampuanAdmin();
        $lain = $this->kemampuanAdmin(['nama_alat' => 'Micrometer']);

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$lain->id}", [
            'nama_alat' => 'vernier  caliper', 'alasan' => 'uji kembar',
        ])->assertStatus(422)->assertJsonValidationErrors('nama_alat');
        $this->assertSame('Micrometer', $lain->fresh()->nama_alat);

        // Mengirim ulang nama sendiri bukan kembar.
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'nama_alat' => 'Vernier Caliper', 'ketidakpastian_terbaik' => 0.06, 'alasan' => 'nama sama',
        ])->assertOk();

        // Pindah kategori ke yang sudah punya nama sama.
        $massa = EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'massa']);
        $this->kemampuan(['nama_alat' => 'Micrometer'], $massa);
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$lain->id}", [
            'kategori_kode' => 'massa', 'alasan' => 'uji pindah',
        ])->assertStatus(422)->assertJsonValidationErrors('nama_alat');

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['nama_alat' => 'Baru'])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['nama_alat' => '   ', 'alasan' => 'kosong'])
            ->assertStatus(422)->assertJsonValidationErrors('nama_alat');
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['kategori_kode' => 'tidak-ada', 'alasan' => 'x kat'])
            ->assertStatus(422)->assertJsonValidationErrors('kategori_kode');
    }

    public function test_identitas_lab_lain_404_dan_bukan_super_admin_403(): void
    {
        $katLain = EquipmentCategory::factory()->create(['organization_id' => $this->labLain->id, 'kode' => 'massa']);
        $asing = $this->kemampuan(['nama_alat' => 'Neraca'], $katLain);
        $k = $this->kemampuanAdmin();

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$asing->id}", [
            'nama_alat' => 'Dicuri', 'alasan' => 'lintas lab',
        ])->assertNotFound();
        $this->assertSame('Neraca', $asing->fresh()->nama_alat);

        // Kategori milik lab lain tidak bisa dipakai sebagai tujuan.
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'kategori_kode' => 'massa', 'alasan' => 'tujuan asing',
        ])->assertStatus(422);
        $this->assertSame($this->kategori->id, $k->fresh()->equipment_category_id);

        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');
        $this->studio($admin, 'PUT', "/api/studio/kemampuan/{$k->id}", ['nama_alat' => 'X', 'alasan' => 'tanpa hak'])
            ->assertForbidden();
        $this->assertSame('Vernier Caliper', $k->fresh()->nama_alat);
    }

    public function test_ganti_nama_mengikutkan_alat_dan_pencocokan_cmc_tetap_jalan(): void
    {
        $k = $this->kemampuanAdmin(['nama_alat' => 'Alat Uji Lokal', 'satuan' => 'mm']);
        $sesi = $this->adaRiwayat($k);
        $sesi->forceFill(['status' => CalibrationSession::STATUS_DRAFT])->save();
        $alat = $sesi->equipment->fresh();
        $alat->forceFill(['satuan' => 'mm'])->save();
        $profil = new ProfilGenerik;

        $this->assertSame([['min' => 0.0, 'maks' => 100.0]], $profil->cakupanCmcTitik($alat->fresh()));

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'nama_alat' => 'Alat Uji Baru', 'alasan' => 'Ganti nama',
        ])->assertOk()->assertJsonPath('dampak.sesi_belum_disetujui', 1)
            ->assertJsonPath('alat_ikut_diganti', 1);

        $alat->refresh();
        $this->assertSame('Alat Uji Baru', $alat->nama_alat_kemampuan);
        $this->assertSame([['min' => 0.0, 'maks' => 100.0]], $profil->cakupanCmcTitik($alat));

        $audit = AuditLog::where('entity_type', 'calibration_capabilities')->where('entity_id', $k->id)
            ->where('action', AuditLog::ACTION_DIUBAH)->firstOrFail();
        $this->assertSame(1, $audit->new_data['alat_ikut_diganti']);
    }

    public function test_ganti_nama_atau_kategori_yang_memutus_pencocokan_ditolak_dan_tidak_menyentuh_apa_pun(): void
    {
        $k = $this->kemampuanAdmin(['nama_alat' => 'Alat Uji Lokal']);
        $this->adaRiwayat($k);
        $saudara = $this->kemampuanAdmin(['nama_alat' => 'Alat Uji Lokal', 'parameter' => 'Dalam', 'range_min' => 0, 'range_max' => 50]);
        $massa = EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'massa']);

        // Baris saudara (nama sama) masih dipakai alat.
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['nama_alat' => 'Lain', 'alasan' => 'uji saudara'])
            ->assertStatus(422)->assertJsonPath('kode', 'kemampuan_nama_dipakai_baris_lain');

        $saudara->delete();
        $jejakAwal = $this->jejakTulis();

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['kategori_kode' => 'massa', 'alasan' => 'uji pindah'])
            ->assertStatus(422)->assertJsonPath('kode', 'kemampuan_kategori_dipakai_alat');

        // Nama baru yang dikenali profil lain memindahkan profil hitung alat.
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['nama_alat' => 'pH Meter', 'alasan' => 'uji profil'])
            ->assertStatus(422)->assertJsonPath('kode', 'kemampuan_nama_ganti_profil');

        $this->assertSame('Alat Uji Lokal', $k->fresh()->nama_alat);
        $this->assertSame($this->kategori->id, $k->fresh()->equipment_category_id);
        $this->assertSame('Alat Uji Lokal', Equipment::first()->nama_alat_kemampuan);
        $this->assertSame($jejakAwal, $this->jejakTulis());
    }

    public function test_sertifikat_terbit_tidak_berubah_saat_identitas_diganti(): void
    {
        $k = $this->kemampuanAdmin(['nama_alat' => 'Alat Uji Lokal']);
        $sesi = $this->adaRiwayat($k);
        $sertifikat = Certificate::factory()->create(['organization_id' => $this->lab->id, 'calibration_session_id' => $sesi->id]);
        DB::table('calibration_sessions')->where('id', $sesi->id)->update(['status' => CalibrationSession::STATUS_DISETUJUI]);
        DB::table('uncertainty_calculations')->insert([
            'calibration_session_id' => $sesi->id, 'titik_ke' => 1, 'titik_ukur' => 10, 'rata_rata' => 10, 'error' => 0, 'koreksi' => 0, 'jumlah_pengulangan' => 3, 'type_a' => 0.01, 'type_b' => 0.02, 'ketidakpastian_gabungan' => 0.06, 'ketidakpastian_diperluas' => 0.123456, 'keputusan' => 'PASS',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $hitungSebelum = $this->snapshotHitung($sesi->id);
        $sertSebelum = json_encode(DB::table('certificates')->where('id', $sertifikat->id)->first());
        $sesiSebelum = json_encode(DB::table('calibration_sessions')->where('id', $sesi->id)->first());

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", [
            'nama_alat' => 'Alat Uji Baru', 'parameter' => 'Luar', 'alasan' => 'Ganti identitas',
        ])->assertOk();

        $this->assertSame($hitungSebelum, $this->snapshotHitung($sesi->id));
        $this->assertSame($sertSebelum, json_encode(DB::table('certificates')->where('id', $sertifikat->id)->first()));
        $this->assertSame($sesiSebelum, json_encode(DB::table('calibration_sessions')->where('id', $sesi->id)->first()));
    }

    public function test_nama_kanonik_profil_tidak_bisa_diganti_walau_tanpa_alat_atau_ke_alias(): void
    {
        $k = $this->kemampuanAdmin(); // 'Vernier Caliper' = nama kanonik JangkaSorongProfile
        $massa = EquipmentCategory::factory()->create(['organization_id' => $this->lab->id, 'kode' => 'massa']);

        foreach ([['nama_alat' => 'Jangka Sorong'], ['nama_alat' => 'Autoclave'], ['kategori_kode' => 'massa']] as $isi) {
            $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", $isi + ['alasan' => 'uji kanonik'])
                ->assertStatus(422)->assertJsonPath('kode', 'kemampuan_nama_kanonik');
        }

        $this->assertSame('Vernier Caliper', $k->fresh()->nama_alat);
        $this->assertSame($this->kategori->id, $k->fresh()->equipment_category_id);
        $this->assertSame(0, $this->jejakTulis());

        // Parameter dan angka tetap boleh diubah.
        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['parameter' => 'Luar', 'alasan' => 'uji ok'])->assertOk();
    }

    public function test_ganti_nama_non_kanonik_tanpa_alat_ok_dan_kemampuan_sesi_tetap_menemukan_baris(): void
    {
        $k = $this->kemampuanAdmin(['nama_alat' => 'Alat Uji Lokal']);

        $this->studio($this->pemilik, 'PUT', "/api/studio/kemampuan/{$k->id}", ['nama_alat' => 'Alat Uji Baru', 'alasan' => 'tanpa alat'])
            ->assertOk()->assertJsonPath('data.nama_alat', 'Alat Uji Baru');

        // Baris kanonik (Micrometer) di kategori yang sama tetap ditemukan lookup rumus.
        $mikro = $this->kemampuanAdmin(['nama_alat' => 'Micrometer']);
        $alat = Equipment::factory()->create([
            'organization_id' => $this->lab->id, 'equipment_category_id' => $this->kategori->id, 'nama_alat_kemampuan' => 'Micrometer',
        ]);
        $cari = new class extends MicrometerProfile
        {
            public function cari(Equipment $e): ?CalibrationCapability
            {
                return $this->kemampuanSesi($e);
            }
        };
        $this->assertSame($mikro->id, $cari->cari($alat)?->id);
    }
}
