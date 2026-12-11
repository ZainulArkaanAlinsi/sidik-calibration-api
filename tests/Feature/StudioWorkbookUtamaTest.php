<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Studio\Workbook\JenisWorkbook;
use App\Services\Studio\Workbook\UtamaWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * 11 Des 2026 (pemilik): satu jenis alat = satu workbook UTAMA; yang lain jadi
 * "versi lain", tidak dihapus. Dikunci: isi awal deterministik (petunjuk nama →
 * versi → waktu → id), impor terbaru jadi utama, daftar membawa `utama` +
 * `kelompok`, "jadikan utama" beralasan + diaudit + hanya super admin Studio,
 * arsip utama menaikkan penggantinya.
 */
class StudioWorkbookUtamaTest extends TestCase
{
    use RefreshDatabase;
    use WorkbookUji;

    private Organization $lab;

    private User $sa;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->siapkanFolderUji();
        $this->lab = Organization::factory()->create();
        $this->sa = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF]);
    }

    protected function tearDown(): void
    {
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    private function wb(string $nama, string $kunci, array $lebih = [], ?Organization $org = null): WorkbookMaster
    {
        return WorkbookMaster::create($lebih + [
            'organization_id' => ($org ?? $this->lab)->id,
            'kode_profil' => null,
            'keluarga' => null,
            'kunci_jenis' => $kunci,
            'aktif' => true,
            'nama' => $nama,
            'sumber' => 'xlsm',
            'sha256' => hash('sha256', $nama.$kunci.microtime()),
            'ukuran' => 1,
            'jumlah_lembar' => 1,
            'catatan' => null,
        ]);
    }

    private function utamaIds(): array
    {
        return WorkbookMaster::query()->where('utama', true)->orderBy('id')->pluck('id')->all();
    }

    public function test_isi_awal_memilih_petunjuk_nama_lalu_id_terbesar_dan_idempoten(): void
    {
        $gram = $this->wb('(New) Master Olda Timbangan gram', 'timbangan:timbangan-gram');
        $kg = $this->wb('(New) Master Olda Timbangan kg', 'timbangan:timbangan-kg');
        $sub = $this->wb('(TERBARU) Master Olda Timbangan Subtitusi 291025', 'timbangan:timbangan-subtitusi-291025');
        $this->wb('Master Olah Data_Viscometer', 'viscometer:viscometer');
        $visc = $this->wb('5. Viscometer 86068360 terbaru ', 'viscometer:viscometer-86068360');
        $m1 = $this->wb('Master Olah Data_Micrometer 0-25mm', 'micrometer:micrometer-0-25mm');
        $m2 = $this->wb('Master Olah Data_Micrometer 25-50mm', 'micrometer:micrometer-25-50mm');
        $tunggal = $this->wb('Autoclave', 'autoclave:autoclave');
        $riwayat = $this->wb('Micrometer lama', 'micrometer:micrometer-0-25mm', ['aktif' => false]);
        $arsip = $this->wb('Micrometer arsip', 'micrometer:micrometer-100mm', ['diarsipkan_pada' => now(), 'aktif' => false]);

        $laporan = UtamaWorkbook::tataAwal();

        $this->assertSame([$sub->id, $visc->id, $m2->id, $tunggal->id], $this->utamaIds());
        $this->assertCount(4, $laporan);
        $this->assertNotContains($gram->id, $this->utamaIds());
        $this->assertNotContains($kg->id, $this->utamaIds());
        $this->assertNotContains($m1->id, $this->utamaIds());
        $this->assertFalse($riwayat->refresh()->utama);
        $this->assertFalse($arsip->refresh()->utama);

        // Idempoten + kering tidak menulis.
        UtamaWorkbook::tataAwal();
        $this->assertSame([$sub->id, $visc->id, $m2->id, $tunggal->id], $this->utamaIds());

        $this->artisan('studio:tetapkan-utama', ['--pilih' => ['micrometer=0-25'], '--kering' => true])->assertSuccessful();
        $this->assertSame([$sub->id, $visc->id, $m2->id, $tunggal->id], $this->utamaIds());

        $this->artisan('studio:tetapkan-utama', ['--pilih' => ['micrometer=0-25']])->assertSuccessful();
        $this->assertSame([$sub->id, $visc->id, $m1->id, $tunggal->id], $this->utamaIds());
    }

    public function test_impor_aktif_baru_jadi_utama_dan_utama_lama_jadi_versi_lain(): void
    {
        $this->artisan('studio:impor-workbook', ['--csv' => true, '--akar' => $this->buatAkarCsv(), '--organisasi' => (string) $this->lab->id, '--oleh' => $this->olehLab($this->lab)])->assertSuccessful();

        $mikro = WorkbookMaster::query()->where('nama', 'Master_Olah_Data_Micrometer_0-25mm')->sole();
        $fixed = WorkbookMaster::query()->where('nama', 'like', '%Fixed_Volumetric%')->sole();
        $this->assertTrue($mikro->utama);
        $this->assertTrue($fixed->utama);

        $lain = $this->wb('Micrometer 25-50', 'micrometer:micrometer-25-50mm');
        app(UtamaWorkbook::class)->dariImpor($lain);

        $this->assertTrue($lain->refresh()->utama);
        $this->assertFalse($mikro->refresh()->utama);
        $this->assertTrue($mikro->aktif, 'versi lain tetap aktif, tidak dihapus');
        $this->assertTrue($fixed->refresh()->utama, 'jenis lain tidak tersentuh');
    }

    public function test_daftar_membawa_utama_dan_kelompok(): void
    {
        $a = $this->wb('Micrometer 0-25', 'micrometer:micrometer-0-25mm', ['utama' => true]);
        $b = $this->wb('Micrometer 25-50', 'micrometer:micrometer-25-50mm');
        $c = $this->wb('Viscometer', 'viscometer:viscometer', ['utama' => true]);

        $r = $this->sebagaiStudio($this->sa)->getJson('/api/studio/workbook')->assertOk();

        $this->assertSame(
            [
                ['grup' => 'micrometer', 'utama_id' => $a->id, 'lain_ids' => [$b->id]],
                ['grup' => 'viscometer', 'utama_id' => $c->id, 'lain_ids' => []],
            ],
            $r->json('kelompok'),
        );
        $baris = collect($r->json('data'))->keyBy('id');
        $this->assertTrue($baris[$a->id]['utama']);
        $this->assertFalse($baris[$b->id]['utama']);
        $this->assertSame('micrometer', $baris[$b->id]['grup']);
    }

    public function test_jadikan_utama_menukar_mencatat_audit_dan_wajib_alasan(): void
    {
        $a = $this->wb('Micrometer 0-25', 'micrometer:micrometer-0-25mm', ['utama' => true]);
        $b = $this->wb('Micrometer 25-50', 'micrometer:micrometer-25-50mm');

        $this->sebagaiStudio($this->sa)->postJson("/api/studio/workbook/{$b->id}/utama", [])->assertStatus(422);
        $this->assertSame([$a->id], $this->utamaIds());

        $this->app['auth']->forgetGuards();
        $this->sebagaiStudio($this->sa)->postJson("/api/studio/workbook/{$b->id}/utama", ['alasan' => 'rentang ini yang dipakai lab'])
            ->assertOk()->assertJsonPath('data.utama', true);

        $this->assertSame([$b->id], $this->utamaIds());
        $this->assertTrue($a->refresh()->aktif);
        $this->assertStringContainsString('rentang ini yang dipakai lab', (string) $b->refresh()->catatan);

        $log = AuditLog::query()->where('entity_id', $b->id)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->sa->id, (int) $log->changed_by);
        $this->assertStringContainsString('utama', json_encode($log->new_data));
        $this->assertNotNull(AuditLog::query()->where('entity_id', $a->id)->latest('id')->first());
    }

    public function test_jadikan_utama_menolak_riwayat_arsip_lab_lain_dan_peran_lain(): void
    {
        $a = $this->wb('Micrometer 0-25', 'micrometer:micrometer-0-25mm', ['utama' => true]);
        $riwayat = $this->wb('Micrometer lama', 'micrometer:micrometer-0-25mm', ['aktif' => false]);
        $arsip = $this->wb('Micrometer arsip', 'micrometer:micrometer-100mm', ['aktif' => false, 'diarsipkan_pada' => now()]);
        $lain = Organization::factory()->create();
        $asing = $this->wb('Asing', 'micrometer:micrometer-0-25mm', [], $lain);

        $api = fn (int $id) => $this->sebagaiStudio($this->sa)->postJson("/api/studio/workbook/{$id}/utama", ['alasan' => 'uji coba']);

        $api($riwayat->id)->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $api($arsip->id)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $api($asing->id)->assertNotFound();
        $this->app['auth']->forgetGuards();

        $admin = User::factory()->admin()->create(['organization_id' => $this->lab->id]);
        $this->actingAs($admin)->postJson("/api/studio/workbook/{$riwayat->id}/utama", ['alasan' => 'uji coba'])->assertForbidden();

        $this->assertSame([$a->id], $this->utamaIds());
    }

    public function test_arsip_utama_menaikkan_yang_terbaru_dan_aktifkan_versi_lain_memindahkan_utama(): void
    {
        $a = $this->wb('Micrometer 0-25', 'micrometer:micrometer-0-25mm', ['utama' => true]);
        $b = $this->wb('Micrometer 25-50', 'micrometer:micrometer-25-50mm');
        $c = $this->wb('Micrometer 50-75', 'micrometer:micrometer-50-75mm');
        $jenis = app(JenisWorkbook::class);

        $jenis->arsipkan($a, 'uji');
        $this->assertSame([$c->id], $this->utamaIds());

        $lama = $this->wb('Micrometer 50-75 lama', 'micrometer:micrometer-50-75mm', ['aktif' => false]);
        $jenis->aktifkan($lama, null, 'kembali ke versi lama');
        $this->assertSame([$lama->id], $this->utamaIds(), 'utama lama jadi riwayat → yang diaktifkan naik');
        $this->assertTrue($b->refresh()->aktif);
        $this->assertFalse($b->utama);
    }
}
