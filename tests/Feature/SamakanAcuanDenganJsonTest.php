<?php

namespace Tests\Feature;

use App\Console\Commands\DrafAcuanSuhu;
use App\Console\Commands\SamakanAcuanDenganJson;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\TabelStandarTids;
use App\Support\JsonKanonik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rollout `DATA_ACUAN_SUMBER=db` tanpa menggeser angka: `acuan:samakan-dengan-json` memberi versi baru pada paket yang
 * v1 impornya ketinggalan dari JSON (kasus nyata: #336 menambah kunci budget suhu sesudah v1 diimpor), dan bukti bahwa
 * suntingan Studio (versi disahkan baru) benar-benar mengubah angka hitung di mode db.
 */
class SamakanAcuanDenganJsonTest extends TestCase
{
    use RefreshDatabase;

    /** Paket yang JSON-nya bertambah kunci di #336 => kunci yang dicabut untuk meniru v1 lama. */
    private const BERGESER = [
        'kalibrator_suhu' => ['konstanta'],
        'tids' => ['budget_tetap'],
        'suhu_3alat' => ['thermometer_glass/resolusi_standar_bawaan'],
    ];

    private Organization $org;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();

        $this->org = Organization::factory()->create();
        $this->pemilik = User::factory()->create(['organization_id' => $this->org->id, 'role' => User::ROLE_SUPER_ADMIN]);
        $this->artisan('acuan:impor-awal', ['--organisasi' => $this->org->id])->assertSuccessful();
    }

    private function berkas(string $kode): array
    {
        $profil = app(CalibrationProfileRegistry::class)->paketAcuan()[$kode];

        return json_decode((string) file_get_contents(database_path('data/'.$profil->skemaAcuan()['sumber_json'])), true);
    }

    /** Jadikan v1 paket ini seperti v1 lama: JSON tanpa kunci-kunci yang ditambah #336. */
    private function jadikanV1Lama(string $kode, array $jalurDicabut): void
    {
        $isi = $this->berkas($kode);

        foreach ($jalurDicabut as $jalur) {
            $segmen = explode('/', $jalur);
            $akhir = array_pop($segmen);
            $ref = &$isi;

            foreach ($segmen as $s) {
                $ref = &$ref[$s];
            }

            unset($ref[$akhir], $ref);
        }

        $kanonik = JsonKanonik::serialisasi($isi);
        $paket = PaketAcuan::query()->where('organization_id', $this->org->id)->where('kode_profil', $kode)->sole();
        $paket->versi()->update(['isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik)]);
    }

    private function semuaDbSamaJson(): void
    {
        foreach (app(CalibrationProfileRegistry::class)->paketAcuan() as $kode => $profil) {
            $v = app(PenentuVersiAcuan::class)->untukProfil($this->org->id, $kode, now());
            $this->assertNotNull($v, $kode);
            $this->assertSame(
                JsonKanonik::sha256(JsonKanonik::serialisasi($this->berkas($kode))),
                PenentuVersiAcuan::sha256($v),
                "paket {$kode}: DB berlaku beda dari JSON",
            );
        }
    }

    public function test_paket_bergeser_diberi_v2_disahkan_pemilik_dan_semua_paket_sama_dengan_json(): void
    {
        foreach (self::BERGESER as $kode => $jalur) {
            $this->jadikanV1Lama($kode, $jalur);
        }

        $jumlahVersiSebelum = PaketAcuanVersi::query()->count();

        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();

        $this->assertSame($jumlahVersiSebelum + 3, PaketAcuanVersi::query()->count(), 'tepat 3 versi baru, tidak ada yang dihapus');

        foreach (array_keys(self::BERGESER) as $kode) {
            $paket = PaketAcuan::query()->where('organization_id', $this->org->id)->where('kode_profil', $kode)->sole();
            $v1 = $paket->versi()->where('nomor_versi', 1)->sole();
            $v2 = $paket->versi()->where('nomor_versi', 2)->sole();

            $this->assertSame(PaketAcuanVersi::STATUS_PENSIUN, $v1->status, "{$kode} v1 dipensiunkan, bukan dihapus");
            $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $v2->status);
            $this->assertSame($this->pemilik->id, (int) $v2->disahkan_oleh);
            $this->assertNotNull($v2->disahkan_pada);
            $this->assertSame(SamakanAcuanDenganJson::ALASAN, $v2->catatan_keputusan);
            $this->assertSame($v1->id, (int) $v2->dasar_versi_id);
            $this->assertTrue(PaketAcuanLog::query()->where('paket_acuan_versi_id', $v2->id)->where('aksi', PaketAcuanLog::AKSI_SAHKAN)->where('user_id', $this->pemilik->id)->exists());
            $this->assertTrue(PaketAcuanLog::query()->where('paket_acuan_versi_id', $v1->id)->where('aksi', PaketAcuanLog::AKSI_PENSIUN)->exists());
        }

        $this->semuaDbSamaJson();

        // Idempoten: jalan kedua tidak menulis apa pun.
        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();
        $this->assertSame($jumlahVersiSebelum + 3, PaketAcuanVersi::query()->count());
    }

    public function test_sesi_draf_kosong_tidak_menghalangi_pengaktifan_dan_tetap_idempoten(): void
    {
        $this->jadikanV1Lama('suhu_3alat', self::BERGESER['suhu_3alat']);
        $alat = Equipment::factory()->create(['organization_id' => $this->org->id, 'nama_alat' => 'Thermocouple']);
        $this->assertSame('suhu_3alat', app(CalibrationProfileRegistry::class)->untukAlat($alat)->kodePaketAcuan());
        CalibrationSession::factory()->create([
            'organization_id' => $this->org->id,
            'equipment_id' => $alat->id,
            'status' => CalibrationSession::STATUS_DRAFT,
        ]);

        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();

        $paket = PaketAcuan::query()->where('organization_id', $this->org->id)->where('kode_profil', 'suhu_3alat')->sole();
        $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $paket->versi()->where('nomor_versi', 2)->sole()->status);
        $jumlah = PaketAcuanVersi::query()->count();

        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();
        $this->assertSame($jumlah, PaketAcuanVersi::query()->count());
    }

    public function test_tanpa_pergeseran_tidak_menulis_apa_pun(): void
    {
        $sebelum = PaketAcuanVersi::query()->count();
        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();
        $this->assertSame($sebelum, PaketAcuanVersi::query()->count());
        $this->semuaDbSamaJson();
    }

    public function test_v1_lama_tanpa_kunci_baru_tetap_menghitung_angka_yang_sama_lewat_cadangan_berkas(): void
    {
        $this->jadikanV1Lama('tids', self::BERGESER['tids']);
        $v1 = PaketAcuanVersi::query()->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', 'tids'))->sole();
        $tabel = new TabelStandarTids;
        $jalur = ['recorder/u95_meter', 'recorder/inhomogenitas', 'kalibrator/koef_inhomogenitas', 'interpolasi', 'self_heating_rtd'];

        SumberAcuan::lupakanCache();
        config(['acuan.sumber' => 'json']);
        $json = array_map($tabel->budgetTetap(...), $jalur);

        SumberAcuan::lupakanCache();
        config(['acuan.sumber' => 'db']);
        $db = app(SumberAcuan::class)->denganVersi($v1, fn () => array_map($tabel->budgetTetap(...), $jalur));

        $this->assertSame($json, $db);
    }

    public function test_v1_lama_ketiga_paket_suhu_memberi_nilai_sama_dengan_json_untuk_semua_jalur_yang_dipindah(): void
    {
        $sumber = app(SumberAcuan::class);

        foreach (DrafAcuanSuhu::PAKET as $kode => [$berkas, $jalurDaftar]) {
            $this->jadikanV1Lama($kode, self::BERGESER[$kode]);
            $v1 = PaketAcuanVersi::query()->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', $kode))->sole();
            $path = database_path('data/'.$berkas);

            foreach ($jalurDaftar as $jalur) {
                config(['acuan.sumber' => 'json']);
                SumberAcuan::lupakanCache();
                $json = $sumber->nilai($kode, $path, $jalur);
                $this->assertNotNull($json, "{$kode} {$jalur} ada di JSON");

                config(['acuan.sumber' => 'db']);
                SumberAcuan::lupakanCache();
                $db = $sumber->denganVersi($v1, fn () => $sumber->nilai($kode, $path, $jalur));

                $this->assertSame(json_encode($json), json_encode($db), "{$kode} {$jalur}: v1 lama + cadangan berkas harus sama dengan JSON");
            }
        }
    }

    public function test_paket_yang_sudah_disentuh_studio_tidak_ditimpa(): void
    {
        $this->jadikanV1Lama('tids', self::BERGESER['tids']);
        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();

        // Studio mengubah angka: versi baru disahkan (v3). Jalan berikutnya tidak boleh "menyamakan" kembali ke JSON.
        $this->sunting('tids', 0.91);
        $sebelum = PaketAcuanVersi::query()->count();

        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();

        $this->assertSame($sebelum, PaketAcuanVersi::query()->count());
        $this->assertSame(0.91, $this->u95Meter());
    }

    public function test_suntingan_studio_versi_baru_disahkan_mengubah_angka_hitung_di_mode_db(): void
    {
        $this->artisan('acuan:samakan-dengan-json')->assertSuccessful();
        $asli = $this->u95Meter();
        $this->assertSame(0.83, $asli);

        $this->sunting('tids', 0.91);

        $this->assertSame(0.91, $this->u95Meter(), 'mode db: angka hitung mengikuti versi hasil suntingan Studio');

        config(['acuan.sumber' => 'json']);
        SumberAcuan::lupakanCache();
        $this->assertSame($asli, $this->u95Meter(), 'mode json: tetap dari berkas (pembanding)');
    }

    /** Angka hitung `recorder/u95_meter` untuk sesi bertanggal hari ini, lewat jalur penentu versi yang sama dengan hitung. */
    private function u95Meter(): float
    {
        SumberAcuan::lupakanCache();
        $penentu = app(PenentuVersiAcuan::class);
        $versi = $penentu->untukProfil($this->org->id, 'tids', now());

        return $penentu->jalankanDengan($versi, fn (): float => (new TabelStandarTids)->budgetTetap('recorder/u95_meter'))['hasil'];
    }

    /** Alur Studio: draf dari versi berlaku -> simulasi -> simpan langsung super_admin. */
    private function sunting(string $kode, float $u95Meter): void
    {
        $dasar = app(PenentuVersiAcuan::class)->untukProfil($this->org->id, $kode, now());
        $isi = $dasar->isiTerurai();
        $isi['budget_tetap']['recorder']['u95_meter'] = $u95Meter;
        $kanonik = JsonKanonik::serialisasi($isi);

        $draf = PaketAcuanVersi::create([
            'paket_acuan_id' => $dasar->paket_acuan_id,
            'organization_id' => $this->org->id,
            'jenis' => PaketAcuanVersi::JENIS_DATA,
            'nomor_versi' => 1 + (int) PaketAcuanVersi::query()->where('paket_acuan_id', $dasar->paket_acuan_id)->max('nomor_versi'),
            'status' => PaketAcuanVersi::STATUS_DRAF,
            'isi' => $kanonik,
            'isi_sha256' => JsonKanonik::sha256($kanonik),
            'skema_versi' => $dasar->skema_versi,
            'dasar_versi_id' => $dasar->id,
            'dibuat_oleh' => $this->pemilik->id,
            'alasan' => 'uji suntingan Studio',
        ]);

        $alur = app(AlurVersiAcuan::class);
        $sim = $alur->simulasikan($draf, $this->pemilik);
        $alur->simpanLangsung($draf, $this->pemilik, (int) $sim->id, 'uji suntingan Studio mengubah angka', [
            AlurVersiAcuan::AKUI_TERBIT => 'uji: angka sengaja berubah',
            AlurVersiAcuan::AKUI_BERSAMA => 'uji: angka sengaja berubah',
            AlurVersiAcuan::AKUI_BERSAMA_PAKET => 'uji: angka sengaja berubah',
            AlurVersiAcuan::AKUI_SESI_GAGAL => 'uji: angka sengaja berubah',
        ]);
    }
}
