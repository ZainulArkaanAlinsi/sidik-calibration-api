<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Organization;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\Standard;
use App\Models\StandarProfil;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\AktifkanAcuanImpor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SesiDataAcuan;
use Tests\Concerns\WorkbookUji;
use Tests\TestCase;

/**
 * Impor Studio satu langkah: deteksi alat otomatis, ganti master aktif (yang
 * lama jadi riwayat), data acuan turunan ikut diaktifkan lewat simpan langsung
 * (§63), tautan `standar_profil` yang disunting pemilik tidak ditimpa, sertifikat
 * lama tidak berubah.
 */
class StudioImporSatuLangkahTest extends TestCase
{
    use RefreshDatabase;
    use SesiDataAcuan;
    use WorkbookUji;

    private const URI = '/api/studio/workbook/impor';

    // Nama berkas yang dikenali PetaProfilWorkbook (ph_meter) dan belum punya peta sel.
    private const NAMA = 'Master Olah Data pH Meter.xlsx';

    private Organization $lab;

    private User $sa;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['studio.disk_berkas' => 'arsip']);
        SumberModelHitung::lupakan();
        $this->siapkanFolderUji();
        $this->lab = Organization::factory()->create();
        $this->sa = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_SUPER_ADMIN, 'status' => User::STATUS_AKTIF]);
    }

    protected function tearDown(): void
    {
        SumberModelHitung::lupakan();
        $this->bersihkanFolderUji();
        parent::tearDown();
    }

    public function test_deteksi_otomatis_tanpa_kunci_jenis_lalu_unggah_kedua_menggantikan_dan_lama_jadi_riwayat(): void
    {
        $a = $this->unggah($this->buatXlsxHitung(self::NAMA))->assertCreated()->json('data');

        $this->assertSame('ph_meter', $a['alat']['kode_profil']);
        $this->assertSame($a['kunci_jenis'], $a['alat']['kunci_jenis']);
        $this->assertTrue($a['alat']['jenis_baru']);
        $this->assertSame(1, $a['versi_baru']);
        $this->assertSame(['master' => 1, 'master_menjadi_riwayat' => 0, 'acuan_sel' => 0, 'acuan_versi_aktif' => 0, 'standar' => 0], $a['diperbarui']);

        // Nama sama, isi beda, TANPA kunci_jenis/gantikan -> jenis yang sama diganti.
        $b = $this->unggah($this->buatXlsm('Master Olah Data pH Meter.xlsm', 1000, null))->assertCreated()->json('data');

        $this->assertSame($a['kunci_jenis'], $b['kunci_jenis']);
        $this->assertFalse($b['alat']['jenis_baru']);
        $this->assertSame($a['id'], $b['menggantikan']);
        $this->assertSame(2, $b['versi_baru']);
        $this->assertSame(1, $b['diperbarui']['master_menjadi_riwayat']);

        $lama = WorkbookMaster::query()->findOrFail($a['id']);
        $this->assertFalse((bool) $lama->aktif, 'versi lama jadi riwayat, tidak dihapus');
        $this->assertSame((int) $b['id'], (int) $lama->digantikan_oleh_id);
        $this->assertSame(1, WorkbookMaster::query()->where('kunci_jenis', $a['kunci_jenis'])->where('aktif', true)->count());
    }

    public function test_master_tak_dikenal_tanpa_kunci_jenis_422_tidak_ditebak(): void
    {
        $r = $this->unggah($this->buatXlsxHitung('Lembar Hitung Uji.xlsx'))->assertStatus(422);

        $r->assertJsonPath('kode', 'jenis_tidak_dikenal');
        $this->assertStringContainsString('Tidak ditebak', (string) $r->json('message'));
        $this->assertSame(0, WorkbookMaster::query()->count());

        // Jalan keluar eksplisit tetap ada: jenis baru lewat kunci_jenis.
        $this->unggah($this->buatXlsxHitung('Lembar Hitung Uji.xlsx'), kunciJenis: 'uji:lembar-hitung')->assertCreated();
    }

    public function test_standar_profil_hasil_sunting_pemilik_tidak_ditimpa_impor_dan_sertifikat_lama_tetap(): void
    {
        $std = Standard::factory()->create(['organization_id' => $this->lab->id]);
        $tautan = StandarProfil::query()->create([
            'organization_id' => $this->lab->id, 'standard_id' => $std->id, 'kode_profil' => 'ph_meter',
            'label_cetak' => 'Disunting pemilik di Studio', 'urutan' => 3, 'hanya_cetak' => true,
        ]);
        $sert = Certificate::factory()->create(['organization_id' => $this->lab->id, 'status' => Certificate::STATUS_TERBIT, 'snapshot' => ['angka' => '12.345', 'footer' => 'lama']]);
        $sebelum = $sert->fresh()->getAttributes();

        $this->unggah($this->buatXlsxHitung(self::NAMA))->assertCreated();
        $this->unggah($this->buatXlsm('Master Olah Data pH Meter.xlsm', 1000, null))->assertCreated()->assertJsonPath('data.diperbarui.standar', 0);

        $this->assertSame(1, StandarProfil::query()->where('organization_id', $this->lab->id)->count());
        $this->assertSame(
            ['Disunting pemilik di Studio', 3, true],
            [$tautan->fresh()->label_cetak, $tautan->fresh()->urutan, $tautan->fresh()->hanya_cetak],
        );
        $this->assertSame($sebelum, $sert->fresh()->getAttributes(), 'sertifikat terbit tidak berubah oleh impor');
    }

    public function test_draf_acuan_dari_impor_langsung_aktif_lewat_simpan_langsung_dan_versi_lama_pensiun(): void
    {
        $this->siapkanAcuan();
        $org = Organization::query()->findOrFail($this->teknisi->organization_id);
        $sa = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_SUPER_ADMIN]);

        // Draf dari pintu Studio yang sama dengan hasil ekstraksi impor (isi = dasar v1).
        $this->actingAs($sa);
        $draf = PaketAcuanVersi::query()->create([
            'paket_acuan_id' => $this->v1->paket_acuan_id, 'organization_id' => $org->id,
            'jenis' => PaketAcuanVersi::JENIS_DATA, 'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_DRAF,
            'isi' => $this->v1->isi, 'skema_versi' => $this->v1->skema_versi, 'dasar_versi_id' => $this->v1->id,
            'alasan' => 'Diekstrak dari master Studio uji.', 'rujukan' => [], 'dibuat_oleh' => $sa->id,
        ]);
        AlurVersiAcuan::catat($draf, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_DRAF, $sa->id, 'uji');

        $hasil = app(AktifkanAcuanImpor::class)->jalankan(['status' => 'draf_dibuat', 'versi_id' => $draf->id, 'sel_berubah' => 0], $sa, 'Master Oktober');

        $this->assertSame('aktif', $hasil['aktivasi']['status']);
        $draf->refresh();
        $this->v1->refresh();
        $this->assertSame([PaketAcuanVersi::STATUS_AKTIF, $sa->id], [$draf->status, (int) $draf->disahkan_oleh]);
        $this->assertSame(PaketAcuanVersi::STATUS_PENSIUN, $this->v1->status, 'versi lama dipensiunkan, tidak ditimpa');

        $sah = PaketAcuanLog::query()->where('paket_acuan_versi_id', $draf->id)->where('aksi', PaketAcuanLog::AKSI_SAHKAN)->sole();
        $this->assertSame((int) $sa->id, (int) $sah->user_id);
        $this->assertSame(AlurVersiAcuan::JALUR_SATU_ORANG, $sah->rincian['jalur']);
    }

    private function unggah(string $jalur, ?string $kunciJenis = null): TestResponse
    {
        $isi = ['alasan' => 'Master baru dari lab', 'berkas' => new UploadedFile($jalur, basename($jalur), null, null, true)];

        if ($kunciJenis !== null) {
            $isi['kunci_jenis'] = $kunciJenis;
        }

        return $this->sebagaiStudio($this->sa)->withHeader('Accept', 'application/json')->post(self::URI, $isi);
    }
}
