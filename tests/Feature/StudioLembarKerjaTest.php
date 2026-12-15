<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\ProfilLembarTurunan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio "Lembar kerja alat" (16 Des 2026): lembar seperti di HP, teks tampilannya bisa diubah dari Studio.
 * Data sintetis. Bentuk HP dibaca dari `GET /api/calibrations/lembar-kerja` sebagai teknisi.
 */
class StudioLembarKerjaTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    private User $teknisi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
        $this->teknisi = User::factory()->create(['organization_id' => $this->lab->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
    }

    /** @return array<string, mixed> bentuk yang diterima teknisi di HP (lab ini, atau lab lain) */
    private function hp(string $profil, ?User $teknisi = null): array
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($teknisi ?? $this->teknisi, 'sanctum')
            ->getJson('/api/calibrations/lembar-kerja?profil='.$profil)
            ->assertOk()->json('data');
    }

    private function simpan(string $profil, array $perubahan, ?string $catatan = null, ?User $oleh = null): TestResponse
    {
        return $this->studio($oleh ?? $this->pemilik, 'PUT', "/api/studio/lembar-kerja/{$profil}", [
            'perubahan' => $perubahan, 'catatan' => $catatan,
        ]);
    }

    /** @return list<string> */
    private function kodeField(array $bentuk): array
    {
        $kode = [];

        foreach ($bentuk['bagian'] as $b) {
            foreach ($b['field'] as $f) {
                $kode[] = $b['kode'].'/'.$f['kode'];
            }
        }

        return $kode;
    }

    /** @return array{0: string, 1: string} [kode field, label] pertama bertipe teks di bagian pertama */
    private function fieldPertama(array $bentuk): array
    {
        $f = $bentuk['bagian'][0]['field'][0];

        return [$f['kode'], $f['label']];
    }

    public function test_daftar_memuat_semua_profil_berlembar_urut_nama(): void
    {
        $r = $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja')->assertOk();
        $data = $r->json('data');
        $harapan = collect(app(CalibrationProfileRegistry::class)->semuaUntukOrganisasi($this->lab->id))
            ->reject(fn ($p) => $p instanceof ProfilGenerik && ! ($p instanceof ProfilLembarTurunan))
            ->map(fn ($p) => $p->kode())->sort()->values()->all();

        $this->assertGreaterThanOrEqual(48, count($data));
        $this->assertSame($harapan, collect($data)->pluck('profil')->sort()->values()->all());

        foreach ($data as $baris) {
            $this->assertSame(['profil', 'nama', 'kode_dokumen', 'jumlah_perubahan', 'diubah_pada', 'diubah_oleh'], array_keys($baris));
            $this->assertSame(0, $baris['jumlah_perubahan']);
            $this->assertNull($baris['diubah_pada']);
            $this->assertArrayHasKey('kode_dokumen', $baris);
        }

        $nama = array_column($data, 'nama');
        $urut = $nama;
        usort($urut, 'strcasecmp');
        $this->assertSame($urut, $nama);
    }

    public function test_sapu_semua_profil_detail_200_dan_bentuk_sama_dengan_hp_tanpa_perubahan(): void
    {
        $daftar = $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja')->json('data');
        $bisaUlang = [];

        foreach ($daftar as $baris) {
            $kode = $baris['profil'];
            $r = $this->studio($this->pemilik, 'GET', "/api/studio/lembar-kerja/{$kode}");
            $r->assertOk();
            $d = $r->json('data');

            $this->assertSame($this->hp($kode), $d['bentuk'], "{$kode}: bentuk Studio harus sama dengan bentuk HP.");
            $this->assertSame($d['bentuk'], $d['asli'], "{$kode}: tanpa perubahan, asli = bentuk.");
            $this->assertSame([], $d['perubahan'], $kode);
            $this->assertNull($d['versi'], $kode);
            $this->assertSame([], $this->kodeFieldTerkunciHilang($d), "{$kode}: semua field harus terkunci.");
            $this->assertFalse($d['bisa_diubah']['titik'], $kode);
            $this->assertIsBool($d['bisa_diubah']['pengulangan'], $kode);

            if ($d['bisa_diubah']['pengulangan']) {
                $bisaUlang[] = $kode;
            }
        }

        // Profil yang menyatakan rentang ulangan di `batas_titik`; menambah/mengurangi daftar ini = keputusan sadar.
        sort($bisaUlang);
        $this->assertSame(['chlorine_meter', 'do_meter', 'gas_detector', 'ph_meter', 'refractometer', 'timer_stopwatch', 'turbidimeter', 'viscometer'], $bisaUlang);
    }

    /** @return list<string> */
    private function kodeFieldTerkunciHilang(array $d): array
    {
        $ada = [];

        foreach ($d['bentuk']['bagian'] as $b) {
            foreach ($b['field'] as $f) {
                $ada[] = $f['kode'];
            }
        }

        return array_values(array_diff($ada, $d['bisa_diubah']['field_terkunci']));
    }

    public function test_simpan_judul_bagian_label_satuan_berlaku_ke_hp_tanpa_mengubah_kode(): void
    {
        $sebelum = $this->hp('ph_meter');
        [$kodeField, $labelAsli] = $this->fieldPertama($sebelum);
        $kodeBagian = $sebelum['bagian'][1]['kode'];

        $r = $this->simpan('ph_meter', [
            'judul' => '  Lembar pH Baru ',
            'bagian' => [$kodeBagian => ['judul' => 'Pemilik Alat']],
            'field' => [
                $kodeField => ['label' => 'Tanggal Diterima', 'satuan' => 'tgl'],
                'equipment.nama_alat' => ['label' => 'Nama alat'],
            ],
        ], 'Uji ubah teks')->assertOk();

        $this->assertSame(1, $r->json('data.versi'));
        $this->assertSame('Lembar pH Baru', $r->json('data.perubahan.judul'));

        $hp = $this->hp('ph_meter');
        $this->assertSame('Lembar pH Baru', $hp['judul']);
        $this->assertSame('Pemilik Alat', $hp['bagian'][1]['judul']);
        $this->assertSame('Tanggal Diterima', $hp['bagian'][0]['field'][0]['label']);
        $this->assertSame('tgl', $hp['bagian'][0]['field'][0]['satuan']);
        $this->assertSame($r->json('data.bentuk'), $hp);

        // Id tidak berubah, struktur lain identik: payload sesi dan hitung aman.
        $this->assertSame($this->kodeField($sebelum), $this->kodeField($hp));
        $this->assertSame(array_column($sebelum['bagian'], 'kode'), array_column($hp['bagian'], 'kode'));
        $this->assertSame(array_column($sebelum['bagian'], 'tabel'), array_column($hp['bagian'], 'tabel'));
        $this->assertSame($sebelum['batas_titik'], $hp['batas_titik']);
        $this->assertSame($sebelum['kode_dokumen'], $hp['kode_dokumen']);
        $this->assertSame($labelAsli, $r->json('data.asli.bagian.0.field.0.label'));

        $daftar = collect($this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja')->json('data'))->firstWhere('profil', 'ph_meter');
        $this->assertSame(5, $daftar['jumlah_perubahan']);
        $this->assertNotNull($daftar['diubah_pada']);
        $this->assertSame($this->pemilik->name, $daftar['diubah_oleh']);

        // Lembar lain tidak ikut berubah.
        $this->assertSame(1, collect($this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja')->json('data'))->where('jumlah_perubahan', '>', 0)->count());
    }

    public function test_nilai_sama_dengan_asli_tidak_dihitung_sebagai_perubahan(): void
    {
        $asli = $this->hp('ph_meter');
        [$kodeField, $label] = $this->fieldPertama($asli);

        $r = $this->simpan('ph_meter', ['judul' => $asli['judul'], 'field' => [$kodeField => ['label' => $label]]])->assertOk();

        $this->assertSame([], $r->json('data.perubahan'));
        $this->assertSame($asli, $this->hp('ph_meter'));
    }

    public function test_jumlah_pengulangan_hanya_untuk_profil_yang_menyatakannya(): void
    {
        $d = $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja/ph_meter')->json('data.bisa_diubah');
        $this->assertTrue($d['pengulangan']);
        $this->assertSame(2, $d['pengulangan_min']);
        $this->assertSame(10, $d['pengulangan_maks']);

        $this->simpan('ph_meter', ['jumlah_pengulangan' => 7])->assertOk();
        $hp = $this->hp('ph_meter');
        $tabel = collect($hp['bagian'])->pluck('tabel')->flatten(1)->filter()->first();
        $this->assertCount(7, $tabel['pengulangan']);

        // Pilihan eksplisit HP menang atas perubahan Studio.
        $this->app['auth']->forgetGuards();
        $tiga = $this->actingAs($this->teknisi, 'sanctum')->getJson('/api/calibrations/lembar-kerja?profil=ph_meter&pengulangan=3')->json('data');
        $this->assertCount(3, collect($tiga['bagian'])->pluck('tabel')->flatten(1)->filter()->first()['pengulangan']);

        $this->simpan('ph_meter', ['jumlah_pengulangan' => 11])->assertUnprocessable()->assertJsonValidationErrors(['perubahan.jumlah_pengulangan']);
        $this->simpan('ph_meter', ['jumlah_pengulangan' => 1])->assertUnprocessable();
        $this->simpan('ph_meter', ['jumlah_pengulangan' => '5'])->assertUnprocessable();

        // Pressure gauge menetapkan 3 ulangan (min = maks): tidak diizinkan. Micrometer tidak menyatakan rentang.
        foreach (['pressure_gauge', 'micrometer'] as $kode) {
            $b = $this->studio($this->pemilik, 'GET', "/api/studio/lembar-kerja/{$kode}")->json('data.bisa_diubah');
            $this->assertFalse($b['pengulangan'], $kode);
            $this->assertNull($b['pengulangan_min'], $kode);
            $this->simpan($kode, ['jumlah_pengulangan' => 4])->assertUnprocessable()->assertJsonValidationErrors(['perubahan.jumlah_pengulangan']);
        }
    }

    public function test_sapu_pengulangan_valid_tampil_di_hp_untuk_tiap_profil_yang_mengizinkan(): void
    {
        $diuji = 0;

        foreach ($this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja')->json('data') as $baris) {
            $kode = $baris['profil'];
            $bisa = $this->studio($this->pemilik, 'GET', "/api/studio/lembar-kerja/{$kode}")->json('data.bisa_diubah');

            if (! $bisa['pengulangan']) {
                continue;
            }

            foreach ([$bisa['pengulangan_min'] + 1, $bisa['pengulangan_maks']] as $n) {
                $this->simpan($kode, ['jumlah_pengulangan' => $n])->assertOk();

                $tabel = collect($this->hp($kode)['bagian'])->pluck('tabel')->flatten(1)->filter()->all();
                $this->assertNotEmpty($tabel, $kode);

                foreach ($tabel as $t) {
                    $this->assertCount($n, $t['pengulangan'], "{$kode}: HP harus menampilkan {$n} ulangan.");
                }
            }

            $diuji++;
        }

        $this->assertSame(8, $diuji);
    }

    public function test_nilai_tersimpan_di_luar_rentang_aktif_dijepit_dan_pilihan_hp_menang(): void
    {
        $this->simpan('ph_meter', ['jumlah_pengulangan' => 10])->assertOk();
        DB::table('paket_acuan_versi')->where('organization_id', $this->lab->id)
            ->update(['isi' => DB::raw("REPLACE(isi, '\"jumlah_pengulangan\":10', '\"jumlah_pengulangan\":99')")]);

        $hitung = fn (array $hp): int => count(collect($hp['bagian'])->pluck('tabel')->flatten(1)->filter()->first()['pengulangan']);
        $this->assertSame(10, $hitung($this->hp('ph_meter')));

        $this->app['auth']->forgetGuards();
        $tiga = $this->actingAs($this->teknisi, 'sanctum')->getJson('/api/calibrations/lembar-kerja?profil=ph_meter&pengulangan=3')->json('data');
        $this->assertSame(3, $hitung($tiga));
    }

    public function test_kasus_422(): void
    {
        $asli = $this->hp('ph_meter');
        [$kodeField] = $this->fieldPertama($asli);

        $kasus = [
            'label kosong' => [['field' => [$kodeField => ['label' => '   ']]], "perubahan.field.{$kodeField}.label"],
            'judul kosong' => [['judul' => ''], 'perubahan.judul'],
            'judul bukan teks' => [['judul' => ['x']], 'perubahan.judul'],
            'judul kepanjangan' => [['judul' => str_repeat('a', 201)], 'perubahan.judul'],
            'bagian tak ada' => [['bagian' => ['tidak_ada' => ['judul' => 'x']]], 'perubahan.bagian.tidak_ada'],
            'bagian kunci lain' => [['bagian' => [$asli['bagian'][0]['kode'] => ['halaman' => 3]]], 'perubahan.bagian.'.$asli['bagian'][0]['kode']],
            'field tak ada' => [['field' => ['tidak_ada' => ['label' => 'x']]], 'perubahan.field.tidak_ada'],
            'titik tak diizinkan' => [['titik' => ['hasil' => ['4.00', '7.00']]], 'perubahan.titik'],
            'kunci atas tak dikenal' => [['tabel' => []], 'perubahan.tabel'],
            'field dihapus (terkunci)' => [['field' => [$kodeField => ['hapus' => true]]], "perubahan.field.{$kodeField}.hapus"],
            'field disembunyikan (terkunci)' => [['field' => [$kodeField => ['sembunyi' => true]]], "perubahan.field.{$kodeField}.sembunyi"],
            'kode field diganti' => [['field' => [$kodeField => ['kode' => 'baru']]], "perubahan.field.{$kodeField}.kode"],
            'satuan kepanjangan' => [['field' => [$kodeField => ['satuan' => str_repeat('s', 41)]]], "perubahan.field.{$kodeField}.satuan"],
            'field berupa daftar' => [['field' => [['label' => 'x']]], 'perubahan.field'],
        ];

        foreach ($kasus as $nama => [$perubahan, $kunci]) {
            $r = $this->simpan('ph_meter', $perubahan);
            $r->assertUnprocessable();
            $this->assertArrayHasKey($kunci, $r->json('errors') ?? [], "{$nama}: galat harus menunjuk {$kunci}.");
        }

        $this->assertStringContainsString('terkunci', $this->simpan('ph_meter', ['field' => [$kodeField => ['hapus' => true]]])->json('errors')["perubahan.field.{$kodeField}.hapus"][0]);
        $this->studio($this->pemilik, 'PUT', '/api/studio/lembar-kerja/ph_meter', [])->assertUnprocessable();
        $this->studio($this->pemilik, 'PUT', '/api/studio/lembar-kerja/ph_meter', ['perubahan' => 'x'])->assertUnprocessable();

        // Tidak ada yang tersimpan dari semua penolakan itu.
        $this->assertSame(0, PaketAcuanVersi::query()->where('organization_id', $this->lab->id)->count());
        $this->assertSame($asli, $this->hp('ph_meter'));

        $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja/tidak_ada')->assertNotFound();
        $this->studio($this->pemilik, 'PUT', '/api/studio/lembar-kerja/tidak_ada', ['perubahan' => []])->assertNotFound();
        $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja/tidak_ada/riwayat')->assertNotFound();
        $this->studio($this->pemilik, 'POST', '/api/studio/lembar-kerja/tidak_ada/kembalikan', ['versi' => null])->assertNotFound();
    }

    public function test_riwayat_dan_kembalikan_menyimpan_semua_versi(): void
    {
        $asli = $this->hp('ph_meter');
        [$kodeField, $labelAsli] = $this->fieldPertama($asli);

        $this->simpan('ph_meter', ['field' => [$kodeField => ['label' => 'Label A']]], 'Pertama')->assertOk()->assertJsonPath('data.versi', 1);
        $this->simpan('ph_meter', ['judul' => 'Judul B', 'field' => [$kodeField => ['label' => 'Label B']]], 'Kedua')->assertOk()->assertJsonPath('data.versi', 2);

        $riwayat = $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja/ph_meter/riwayat')->assertOk()->json('data');
        $this->assertSame([2, 1], array_column($riwayat, 'versi'));
        $this->assertSame('Kedua', $riwayat[0]['catatan']);
        $this->assertSame($this->pemilik->name, $riwayat[0]['diubah_oleh']);
        $this->assertNotNull($riwayat[0]['diubah_pada']);
        $this->assertContains('Label isian "'.$labelAsli.'": "Label A" menjadi "Label B"', $riwayat[0]['ringkas']);
        $this->assertContains('Judul lembar: "'.$asli['judul'].'" menjadi "Judul B"', $riwayat[0]['ringkas']);
        $this->assertContains('Label isian "'.$labelAsli.'": "'.$labelAsli.'" menjadi "Label A"', $riwayat[1]['ringkas']);

        // Kembali ke versi 1 = versi 3 berisi perubahan versi 1; versi lama tidak ditimpa.
        $r = $this->studio($this->pemilik, 'POST', '/api/studio/lembar-kerja/ph_meter/kembalikan', ['versi' => 1])->assertOk();
        $this->assertSame(3, $r->json('data.versi'));
        $this->assertSame('Label A', $this->hp('ph_meter')['bagian'][0]['field'][0]['label']);
        $this->assertSame($asli['judul'], $this->hp('ph_meter')['judul']);

        // Kembali ke asli.
        $this->studio($this->pemilik, 'POST', '/api/studio/lembar-kerja/ph_meter/kembalikan', ['versi' => null])->assertOk()->assertJsonPath('data.versi', 4);
        $this->assertSame($asli, $this->hp('ph_meter'));

        $paket = PaketAcuan::query()->where('organization_id', $this->lab->id)->where('kode_profil', 'lembar.ph_meter')->firstOrFail();
        $versi = PaketAcuanVersi::query()->where('paket_acuan_id', $paket->id)->orderBy('nomor_versi')->get();
        $this->assertSame([1, 2, 3, 4], $versi->pluck('nomor_versi')->all());
        $this->assertSame(['pensiun', 'pensiun', 'pensiun', 'aktif'], $versi->pluck('status')->all());
        $this->assertSame(['bentuk'], $versi->pluck('jenis')->unique()->all());
        $this->assertSame(1, $versi->where('status', 'aktif')->count());
        $this->assertSame(PaketAcuanVersi::JENIS_BENTUK, $versi[0]->jenis);

        // Isi versi lama utuh (hash cocok isinya).
        foreach ($versi as $v) {
            $this->assertSame(hash('sha256', (string) $v->isi), $v->isi_sha256);
        }

        // Jejak: siapa, kapan, catatan, sebelum/sesudah.
        $log = PaketAcuanLog::query()->where('paket_acuan_versi_id', $versi[1]->id)->where('aksi', PaketAcuanLog::AKSI_DIBUAT)->firstOrFail();
        $this->assertSame($this->pemilik->id, $log->user_id);
        $this->assertSame('Kedua', $log->alasan);
        $this->assertSame('Label A', $log->rincian['sebelum']['field'][$kodeField]['label']);
        $this->assertSame('Label B', $log->rincian['sesudah']['field'][$kodeField]['label']);
        $this->assertNotNull($log->created_at);
        $this->assertSame(3, PaketAcuanLog::query()->whereIn('paket_acuan_versi_id', $versi->pluck('id'))->where('aksi', PaketAcuanLog::AKSI_PENSIUN)->count());

        $this->studio($this->pemilik, 'POST', '/api/studio/lembar-kerja/ph_meter/kembalikan', ['versi' => 99])->assertUnprocessable();
        $this->studio($this->pemilik, 'POST', '/api/studio/lembar-kerja/ph_meter/kembalikan', [])->assertUnprocessable();
        $this->studio($this->pemilik, 'POST', '/api/studio/lembar-kerja/ph_meter/kembalikan', ['versi' => 'x'])->assertUnprocessable();
    }

    public function test_hanya_super_admin_studio(): void
    {
        $admin = $this->akunLab($this->lab, User::ROLE_ADMIN, 'admin@sidik.test');

        foreach ([['GET', ''], ['GET', '/ph_meter'], ['GET', '/ph_meter/riwayat'], ['PUT', '/ph_meter'], ['POST', '/ph_meter/kembalikan']] as [$metode, $jalur]) {
            $this->studio($admin, $metode, '/api/studio/lembar-kerja'.$jalur, ['perubahan' => [], 'versi' => null])->assertForbidden();
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->teknisi, 'sanctum')->json($metode, '/api/studio/lembar-kerja'.$jalur, ['perubahan' => []])->assertForbidden();
        }

        $this->assertSame(0, PaketAcuanVersi::query()->count());
    }

    public function test_tanpa_login_ditolak(): void
    {
        $this->getJson('/api/studio/lembar-kerja')->assertUnauthorized();
        $this->putJson('/api/studio/lembar-kerja/ph_meter', ['perubahan' => []])->assertUnauthorized();
    }

    public function test_isolasi_organisasi(): void
    {
        $pemilikLain = $this->akunLab($this->labLain, User::ROLE_SUPER_ADMIN, 'lain@sidik.test');
        $teknisiLain = User::factory()->create(['organization_id' => $this->labLain->id, 'role' => User::ROLE_TEKNISI, 'status' => User::STATUS_AKTIF]);
        $asli = $this->hp('ph_meter');

        $this->simpan('ph_meter', ['judul' => 'Milik Lab Lain'], 'lain', $pemilikLain)->assertOk();

        // Lab ini tidak melihat perubahan lab lain: HP, detail, daftar, riwayat.
        $this->assertSame($asli, $this->hp('ph_meter'));
        $this->assertSame('Milik Lab Lain', $this->hp('ph_meter', $teknisiLain)['judul']);
        $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja/ph_meter')->assertJsonPath('data.versi', null);
        $this->assertSame([], $this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja/ph_meter/riwayat')->json('data'));
        $this->assertSame(0, collect($this->studio($this->pemilik, 'GET', '/api/studio/lembar-kerja')->json('data'))->sum('jumlah_perubahan'));

        // Kembalikan ke nomor versi lab lain ditolak; tidak ada yang tertulis di lab ini.
        $this->studio($this->pemilik, 'POST', '/api/studio/lembar-kerja/ph_meter/kembalikan', ['versi' => 1])->assertUnprocessable();
        $this->assertSame(0, PaketAcuanVersi::query()->where('organization_id', $this->lab->id)->count());
        $this->assertSame(1, PaketAcuanVersi::query()->where('organization_id', $this->labLain->id)->count());
    }
}
