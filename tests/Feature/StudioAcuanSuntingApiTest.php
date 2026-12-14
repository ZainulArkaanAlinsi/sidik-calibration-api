<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanSuntingan;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\SumberAcuan;
use App\Support\JsonKanonik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\TestCase;

/**
 * Studio — sunting sel Data Acuan (`/api/studio/data-acuan/*`, 7 Des 2026).
 * Kontrak: `docs/perintah-frontend-studio-acuan.md`.
 */
class StudioAcuanSuntingApiTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase;

    private const ALASAN = 'Rekalibrasi standar, sertifikat baru';

    private Organization $lab;

    private Organization $labLain;

    private User $pemilik;

    private PaketAcuanVersi $v1;

    protected function setUp(): void
    {
        parent::setUp();
        SumberAcuan::lupakanCache();

        $this->lab = Organization::factory()->create();
        $this->labLain = Organization::factory()->create();
        $this->pemilik = $this->akunLab($this->lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');

        $this->v1 = $this->impor($this->lab, 'micrometer');
    }

    private function impor(Organization $org, string $kode): PaketAcuanVersi
    {
        $this->artisan('acuan:impor-awal', ['profil' => $kode, '--organisasi' => $org->id])->assertSuccessful();

        return PaketAcuanVersi::query()
            ->where('organization_id', $org->id)
            ->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', $kode))
            ->where('nomor_versi', 1)->firstOrFail();
    }

    private function buatDraf(string $kode = 'micrometer', ?User $oleh = null): PaketAcuanVersi
    {
        $r = $this->studio($oleh ?? $this->pemilik, 'POST', "/api/studio/data-acuan/paket/{$kode}/draf", ['alasan' => self::ALASAN]);
        $r->assertCreated();

        return PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'));
    }

    private function hash(PaketAcuanVersi $v): string
    {
        return JsonKanonik::sha256((string) $v->fresh()->isi);
    }

    /** @param  array<string, mixed>  $ganti */
    private function sunting(PaketAcuanVersi $v, array $ganti = []): TestResponse
    {
        return $this->studio($this->pemilik, 'PUT', "/api/studio/data-acuan/versi/{$v->id}/sel", [
            'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um',
            'nilai' => 0.123, 'alasan' => self::ALASAN, 'base_isi_sha256' => $this->hash($v),
            ...$ganti,
        ]);
    }

    /** PUT dengan badan JSON mentah (angka persis seperti diketik klien). */
    private function suntingMentah(PaketAcuanVersi $v, string $literalNilai, array $ganti = []): TestResponse
    {
        $this->studio($this->pemilik, 'GET', "/api/studio/data-acuan/versi/{$v->id}/hash"); // memastikan token ada
        $this->app['auth']->forgetGuards();

        $badan = array_merge([
            'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um',
            'alasan' => self::ALASAN, 'base_isi_sha256' => $this->hash($v),
        ], $ganti);
        $mentah = substr(json_encode($badan), 0, -1).',"nilai":'.$literalNilai.'}';

        return $this->call(
            'PUT', "/api/studio/data-acuan/versi/{$v->id}/sel", [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenStudio[$this->pemilik->id], 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_KLIEN' => 'sidik-studio', 'HTTP_X_VERSI_KLIEN' => '1.0.0'],
            $mentah,
        );
    }

    // ─── buat draf ───────────────────────────────────────────────────────────

    public function test_buat_draf_menyalin_versi_berlaku_dan_mencatat_log(): void
    {
        $isiV1 = (string) $this->v1->isi;

        $r = $this->studio($this->pemilik, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draf')
            ->assertJsonPath('data.nomor', 2)
            ->assertJsonPath('data.dasar_versi_id', $this->v1->id);

        $draf = PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'));
        $this->assertSame(PaketAcuanVersi::STATUS_DRAF, $draf->status);
        $this->assertSame(PaketAcuanVersi::JENIS_DATA, $draf->jenis);
        $this->assertSame($isiV1, (string) $draf->isi);
        $this->assertNull($draf->isi_sha256);
        $this->assertSame(JsonKanonik::sha256($isiV1), $r->json('data.isi_sha256'));
        $this->assertSame($this->pemilik->id, $draf->dibuat_oleh);
        $this->assertSame($isiV1, (string) $this->v1->fresh()->isi);
        $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $this->v1->fresh()->status);

        $log = PaketAcuanLog::query()->where('paket_acuan_versi_id', $draf->id)->sole();
        $this->assertSame(PaketAcuanLog::AKSI_DIBUAT, $log->aksi);
        $this->assertSame($this->pemilik->id, $log->user_id);
        $this->assertSame(self::ALASAN, $log->alasan);
    }

    public function test_draf_kedua_ditolak_409_dengan_id_draf_yang_ada(): void
    {
        $draf = $this->buatDraf();

        $this->studio($this->pemilik, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])
            ->assertStatus(409)
            ->assertJsonPath('kode', 'draf_sudah_ada')
            ->assertJsonPath('versi_id', $draf->id);

        $this->assertSame(1, PaketAcuanVersi::query()->where('status', 'draf')->count());
    }

    public function test_buat_draf_validasi_dan_paket_tak_dikenal(): void
    {
        $this->studio($this->pemilik, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');
        $this->studio($this->pemilik, 'POST', '/api/studio/data-acuan/paket/tidak-ada/draf', ['alasan' => self::ALASAN])
            ->assertNotFound();
        $this->assertSame(0, PaketAcuanVersi::query()->where('status', 'draf')->count());
    }

    // ─── sunting sel ─────────────────────────────────────────────────────────

    public function test_sunting_sel_menulis_satu_sel_suntingan_dan_log(): void
    {
        $draf = $this->buatDraf();
        $sebelum = json_decode((string) $draf->isi, true);
        $hashSebelum = $this->hash($draf);
        $lama = $sebelum['konstanta']['wringing_um'];

        $r = $this->sunting($draf)->assertOk()
            ->assertJsonPath('data.versi_id', $draf->id)
            ->assertJsonPath('data.sel.lembar', 'konstanta')
            ->assertJsonPath('data.sel.kunci_baris', '0')
            ->assertJsonPath('data.sel.kolom', 'wringing_um')
            ->assertJsonPath('data.sel.nilai_baru', 0.123);
        $this->assertEquals($lama, $r->json('data.sel.nilai_lama'));

        $draf->refresh();
        $sesudah = json_decode((string) $draf->isi, true);
        $this->assertSame(0.123, $sesudah['konstanta']['wringing_um']);

        // Selain satu sel itu, isi persis sama.
        $diharap = $sebelum;
        $diharap['konstanta']['wringing_um'] = 0.123;
        $this->assertSame($diharap, $sesudah);
        $this->assertSame(JsonKanonik::dariTeks((string) $draf->isi), (string) $draf->isi);

        $this->assertNotSame($hashSebelum, $r->json('data.isi_sha256'));
        $this->assertSame($this->hash($draf), $r->json('data.isi_sha256'));
        $this->assertNull($draf->isi_sha256);

        $s = PaketAcuanSuntingan::query()->where('paket_acuan_versi_id', $draf->id)->sole();
        $this->assertSame($this->pemilik->id, $s->user_id);
        $this->assertSame('ketik', $s->sumber);
        $this->assertSame(['konstanta', '0', 'wringing_um'], [$s->lembar, $s->kunci_baris, $s->kolom]);
        $this->assertSame(JsonKanonik::serialisasi($lama), $s->nilai_lama);
        $this->assertSame('0.123', $s->nilai_baru);
        $this->assertSame(self::ALASAN, $s->alasan);

        $log = PaketAcuanLog::query()->where('paket_acuan_versi_id', $draf->id)->where('aksi', PaketAcuanLog::AKSI_SUNTING)->sole();
        $this->assertSame($this->pemilik->id, $log->user_id);
        $this->assertSame('draf', $log->status_dari);
        $this->assertSame('draf', $log->status_ke);
        $this->assertSame($hashSebelum, $log->rincian['isi_sha256_sebelum']);
        $this->assertSame($r->json('data.isi_sha256'), $log->rincian['isi_sha256_sesudah']);

        // Versi berlaku tidak tersentuh.
        $this->assertSame(PaketAcuanVersi::STATUS_AKTIF, $this->v1->fresh()->status);
        $this->assertSame($sebelum, json_decode((string) $this->v1->fresh()->isi, true));
    }

    public function test_riwayat_sel_menampilkan_suntingan_kunci_objek_dan_kunci_baris(): void
    {
        $draf = $this->buatDraf();
        $this->sunting($draf)->assertOk();

        // Lembar `objek`: kunci '0'.
        $r = $this->studio($this->pemilik, 'GET', "/api/data-acuan/versi/{$draf->id}/sel/konstanta/0/wringing_um/riwayat")->assertOk();
        $this->assertCount(1, $r->json('data.suntingan'));
        $this->assertSame('0.123', $r->json('data.suntingan.0.nilai_baru'));
        $this->assertSame($this->pemilik->id, $r->json('data.suntingan.0.user.id'));
        $this->assertSame(0.123, $r->json('data.nilai'));

        // Lembar `baris`: kunci = nominal_mm.
        $isi = json_decode((string) $draf->fresh()->isi, true);
        $nominal = (string) array_key_first($isi['balok_ukur']);
        $this->sunting($draf, [
            'lembar' => 'balok_ukur', 'kunci_baris' => $nominal, 'kolom' => 'nilai_terkoreksi_mm',
            'nilai' => 19.00123, 'base_isi_sha256' => $this->hash($draf),
        ])->assertOk()->assertJsonPath('data.sel.kunci_baris', $nominal);

        $r = $this->studio($this->pemilik, 'GET', "/api/data-acuan/versi/{$draf->id}/sel/balok_ukur/".rawurlencode($nominal).'/nilai_terkoreksi_mm/riwayat')->assertOk();
        $this->assertCount(1, $r->json('data.suntingan'));
        $this->assertSame('19.00123', $r->json('data.suntingan.0.nilai_baru'));
        $this->assertSame(19.00123, $r->json('data.nilai'));
    }

    public function test_riwayat_sel_kunci_bergaris_miring_round_trip(): void
    {
        $this->impor($this->lab, 'flowmeter');
        $draf = $this->buatDraf('flowmeter');

        $this->sunting($draf, [
            'lembar' => 'satuan_flowrate', 'kunci_baris' => 'm3/h', 'kolom' => 'faktor', 'nilai' => 1.5,
        ])->assertOk()->assertJsonPath('data.sel.kunci_baris', 'm3/h');

        $r = $this->studio($this->pemilik, 'GET', "/api/data-acuan/versi/{$draf->id}/sel/satuan_flowrate/".rawurlencode('m3/h').'/faktor/riwayat')->assertOk();
        $this->assertCount(1, $r->json('data.suntingan'));
        $this->assertSame('1.5', $r->json('data.suntingan.0.nilai_baru'));
        $this->assertSame(1.5, $r->json('data.nilai'));
    }

    public function test_cas_hash_basi_ditolak_409_dengan_hash_terbaru(): void
    {
        $draf = $this->buatDraf();
        $basi = $this->hash($draf);
        $this->sunting($draf)->assertOk();
        $terbaru = $this->hash($draf);

        $this->sunting($draf, ['nilai' => 0.5, 'base_isi_sha256' => $basi])
            ->assertStatus(409)
            ->assertJsonPath('kode', 'draf_berubah')
            ->assertJsonPath('hash_terbaru', $terbaru);

        $this->assertSame($terbaru, $this->hash($draf));
        $this->assertSame(1, PaketAcuanSuntingan::query()->count());
    }

    /**
     * 13 Des 2026: sel bolong (master `#REF!` → kunci tidak tertulis) di kolom opsional
     * skema bisa DIISI lewat Studio; sel lain tidak ikut bergeser, kolom wajib tetap ditolak.
     */
    public function test_sel_bolong_kolom_opsional_bisa_diisi_tanpa_menggeser_sel_lain(): void
    {
        $this->impor($this->lab, 'suhu_3alat');
        $draf = $this->buatDraf('suhu_3alat');
        $baris = fn (PaketAcuanVersi $v) => collect(json_decode((string) $v->fresh()->isi, true)['thermometer_glass']['koreksi_kalibrator']['constant'])
            ->keyBy(fn ($r) => (string) $r['titik']);
        $sebelum = $baris($draf);
        $this->assertArrayNotHasKey('RTD', $sebelum['25']);

        $this->studio($this->pemilik, 'PUT', "/api/studio/data-acuan/versi/{$draf->id}/sel", [
            'lembar' => 'thermometer_glass_koreksi_kalibrator_constant', 'kunci_baris' => '25', 'kolom' => 'RTD',
            'nilai' => 0.1, 'alasan' => self::ALASAN, 'base_isi_sha256' => $this->hash($draf),
        ])->assertOk();

        $sesudah = $baris($draf);
        $this->assertSame(0.1, $sesudah['25']['RTD']);
        $harap = $sebelum->all();
        $harap['25']['RTD'] = 0.1;
        ksort($harap['25']);
        $nyata = $sesudah->all();
        ksort($nyata['25']);
        $this->assertSame($harap, $nyata);

        // Kolom kunci tetap tidak bisa disentuh; baris yang tidak ada tetap ditolak.
        $this->studio($this->pemilik, 'PUT', "/api/studio/data-acuan/versi/{$draf->id}/sel", [
            'lembar' => 'thermometer_glass_koreksi_kalibrator_constant', 'kunci_baris' => '33', 'kolom' => 'RTD',
            'nilai' => 0.1, 'alasan' => self::ALASAN, 'base_isi_sha256' => $this->hash($draf),
        ])->assertStatus(422)->assertJsonPath('kode', 'sel_tidak_ada');
    }

    public function test_sel_di_luar_skema_ditolak_422_tanpa_menulis(): void
    {
        $draf = $this->buatDraf();
        $hash = $this->hash($draf);
        $kodePita = (string) json_decode((string) $draf->isi, true)['cmc'][0]['kode'];

        foreach ([
            ['lembar' => 'tidak_ada', 'kode' => 'sel_di_luar_skema'],
            ['kolom' => 'tidak_ada', 'kode' => 'sel_di_luar_skema'],
            ['kunci_baris' => '999999', 'lembar' => 'balok_ukur', 'kolom' => 'nilai_terkoreksi_mm', 'kode' => 'sel_tidak_ada'],
            ['lembar' => 'balok_ukur', 'kunci_baris' => null, 'kolom' => 'nilai_terkoreksi_mm', 'kode' => 'sel_di_luar_skema'],
            ['lembar' => 'balok_ukur', 'kunci_baris' => '1', 'kolom' => 'nominal_mm', 'kode' => 'kolom_kunci_tidak_boleh'],
            ['lembar' => 'pita_cmc', 'kunci_baris' => $kodePita, 'kolom' => 'balok_pra_evaluasi_mm', 'kode' => 'sel_bukan_skalar'],
        ] as $kasus) {
            $kode = $kasus['kode'];
            unset($kasus['kode']);

            $this->sunting($draf, $kasus)->assertStatus(422)->assertJsonPath('kode', $kode);
        }

        $this->assertSame($hash, $this->hash($draf));
        $this->assertSame(0, PaketAcuanSuntingan::query()->count());
    }

    public function test_nilai_tak_sah_ditolak_422(): void
    {
        $draf = $this->buatDraf();
        $hash = $this->hash($draf);

        foreach ([
            'null', '"abc"', '"1.5"', 'true', '[1]', '{"a":1}', '"NaN"', '"INF"',
            '1e999', '-1e999',
        ] as $literal) {
            $this->suntingMentah($draf, $literal)->assertStatus(422);
        }

        // Presisi: digit yang tak muat float64 tidak boleh terbulat diam-diam.
        $this->suntingMentah($draf, '0.12345678901234567890123')
            ->assertStatus(422)->assertJsonPath('kode', 'presisi_hilang');
        $this->suntingMentah($draf, '18446744073709551616')
            ->assertStatus(422)->assertJsonPath('kode', 'presisi_hilang');

        // Teks pada kolom tanggal, bulat bukan bulat, tanggal ngawur.
        $this->sunting($draf, ['lembar' => 'standar', 'kolom' => 'tanggal_kalibrasi', 'nilai' => '2026-02-30'])
            ->assertStatus(422);
        $this->sunting($draf, ['lembar' => 'standar', 'kolom' => 'tanggal_kalibrasi', 'nilai' => 20260101])
            ->assertStatus(422);
        $this->sunting($draf, ['kolom' => 'vi_type_b', 'nilai' => 200.5, 'konfirmasi_kolom' => true])
            ->assertStatus(422)->assertJsonPath('kode', 'nilai_tidak_valid');

        $this->assertSame($hash, $this->hash($draf));
        $this->assertSame(0, PaketAcuanSuntingan::query()->count());
    }

    public function test_angka_presisi_penuh_diterima_persis_dan_tipe_float_dipertahankan(): void
    {
        $draf = $this->buatDraf();
        $lama = json_decode((string) $draf->isi, true)['konstanta']['wringing_um'];

        $this->suntingMentah($draf, '2.50014')->assertOk();
        $this->assertSame(2.50014, json_decode((string) $draf->fresh()->isi, true)['konstanta']['wringing_um']);
        $this->assertStringContainsString('"wringing_um":2.50014', (string) $draf->fresh()->isi);

        // Klien JS mengirim 3.0 sebagai `3`; sel float tetap float.
        $this->assertIsFloat($lama);
        $this->suntingMentah($draf, '3')->assertOk();
        $this->assertSame(3.0, json_decode((string) $draf->fresh()->isi, true)['konstanta']['wringing_um']);
        $this->assertStringContainsString('"wringing_um":3.0', (string) $draf->fresh()->isi);

        $this->suntingMentah($draf, '3.0')->assertStatus(422)->assertJsonPath('kode', 'nilai_sama');
    }

    public function test_kolom_perlu_konfirmasi_menuntut_konfirmasi_kolom(): void
    {
        $draf = $this->buatDraf();

        $this->sunting($draf, ['kolom' => 'vi_type_b', 'nilai' => 150])
            ->assertStatus(422)->assertJsonPath('kode', 'konfirmasi_kolom_wajib');
        $this->sunting($draf, ['kolom' => 'vi_type_b', 'nilai' => 150, 'konfirmasi_kolom' => true])->assertOk();
        $this->assertSame(150, json_decode((string) $draf->fresh()->isi, true)['konstanta']['vi_type_b']);
    }

    public function test_validasi_badan(): void
    {
        $draf = $this->buatDraf();

        $this->sunting($draf, ['alasan' => 'x'])->assertStatus(422)->assertJsonValidationErrors('alasan');
        $this->sunting($draf, ['base_isi_sha256' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('base_isi_sha256');

        $r = $this->studio($this->pemilik, 'PUT', "/api/studio/data-acuan/versi/{$draf->id}/sel", [
            'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um', 'alasan' => self::ALASAN,
            'base_isi_sha256' => $this->hash($draf),
        ]);
        $r->assertStatus(422)->assertJsonValidationErrors('nilai');
    }

    public function test_status_bukan_draf_ditolak_dan_isi_tak_berubah(): void
    {
        $isi = (string) $this->v1->isi;

        $this->sunting($this->v1, ['base_isi_sha256' => JsonKanonik::sha256($isi)])
            ->assertStatus(409)->assertJsonPath('kode', 'bukan_draf')->assertJsonPath('rincian.status', 'aktif');

        $draf = $this->buatDraf();
        $this->sunting($draf)->assertOk();
        app(AlurVersiAcuan::class)->ajukan($draf->fresh(), $this->pemilik, 'Diajukan untuk diuji, alasan panjang.');
        $isiDiajukan = (string) $draf->fresh()->isi;

        $this->sunting($draf, ['nilai' => 0.9])->assertStatus(409)->assertJsonPath('kode', 'bukan_draf');

        $this->assertSame($isi, (string) $this->v1->fresh()->isi);
        $this->assertSame($isiDiajukan, (string) $draf->fresh()->isi);
        $this->assertSame(1, PaketAcuanSuntingan::query()->count());
    }

    // ─── buang & hash ────────────────────────────────────────────────────────

    public function test_buang_draf_lewat_alur_lalu_boleh_buat_draf_baru(): void
    {
        $draf = $this->buatDraf();

        $this->studio($this->pemilik, 'DELETE', "/api/studio/data-acuan/versi/{$draf->id}", ['alasan' => 'x'])
            ->assertStatus(422);
        $this->studio($this->pemilik, 'DELETE', "/api/studio/data-acuan/versi/{$draf->id}", ['alasan' => 'Salah paket, dibuang'])
            ->assertOk()->assertJsonPath('data.status', 'dibuang');

        $this->assertSame('dibuang', $draf->fresh()->status);
        $log = PaketAcuanLog::query()->where('paket_acuan_versi_id', $draf->id)->where('aksi', PaketAcuanLog::AKSI_BUANG)->sole();
        $this->assertSame($this->pemilik->id, $log->user_id);

        $this->sunting($draf)->assertStatus(409)->assertJsonPath('kode', 'bukan_draf');
        $this->studio($this->pemilik, 'DELETE', "/api/studio/data-acuan/versi/{$draf->id}", ['alasan' => 'Sekali lagi dibuang'])
            ->assertStatus(409);

        // Versi berlaku & diajukan tidak bisa dibuang lewat rute ini.
        $this->studio($this->pemilik, 'DELETE', "/api/studio/data-acuan/versi/{$this->v1->id}", ['alasan' => 'Coba buang aktif'])
            ->assertStatus(409)->assertJsonPath('kode', 'bukan_draf');
        $this->assertSame('aktif', $this->v1->fresh()->status);

        $this->buatDraf();
    }

    public function test_hash_route_sama_dengan_hash_isi(): void
    {
        $draf = $this->buatDraf();
        $this->sunting($draf)->assertOk();

        $this->studio($this->pemilik, 'GET', "/api/studio/data-acuan/versi/{$draf->id}/hash")
            ->assertOk()
            ->assertJsonPath('data.isi_sha256', $this->hash($draf))
            ->assertJsonPath('data.status', 'draf');
    }

    // ─── batas lab, peran, token ─────────────────────────────────────────────

    public function test_lab_lain_dijawab_404_untuk_semua_rute(): void
    {
        $draf = $this->buatDraf();
        $hash = $this->hash($draf);
        $penyerang = $this->akunLab($this->labLain, User::ROLE_SUPER_ADMIN, 'penyerang@sidik.test');
        $this->impor($this->labLain, 'micrometer');

        $this->studio($penyerang, 'PUT', "/api/studio/data-acuan/versi/{$draf->id}/sel", [
            'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um', 'nilai' => 9.9,
            'alasan' => self::ALASAN, 'base_isi_sha256' => $hash,
        ])->assertNotFound();
        $this->studio($penyerang, 'DELETE', "/api/studio/data-acuan/versi/{$draf->id}", ['alasan' => 'Coba buang punya lab lain'])->assertNotFound();
        $this->studio($penyerang, 'GET', "/api/studio/data-acuan/versi/{$draf->id}/hash")->assertNotFound();

        // Paket lab lain: draf dibuat untuk paket MILIK penyerang, bukan milik lab pemilik.
        $r = $this->studio($penyerang, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])->assertCreated();
        $this->assertSame($this->labLain->id, PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'))->organization_id);

        $this->assertSame($hash, $this->hash($draf));
        $this->assertSame('draf', $draf->fresh()->status);
    }

    public function test_paket_lab_lain_404_bila_lab_sendiri_tak_punya(): void
    {
        $penyerang = $this->akunLab($this->labLain, User::ROLE_SUPER_ADMIN, 'penyerang@sidik.test');

        $this->studio($penyerang, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])->assertNotFound();
        $this->assertSame(0, PaketAcuanVersi::query()->where('status', 'draf')->count());
    }

    public function test_admin_teknisi_viewer_ditolak_403_sebelum_binding(): void
    {
        $draf = $this->buatDraf();
        $hash = $this->hash($draf);

        foreach ([User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $akun = $this->akunLab($this->lab, $peran, "{$peran}@sidik.test");

            foreach ([$draf->id, 987654] as $id) {
                $this->studio($akun, 'PUT', "/api/studio/data-acuan/versi/{$id}/sel", [
                    'lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um', 'nilai' => 9.9,
                    'alasan' => self::ALASAN, 'base_isi_sha256' => $hash,
                ])->assertForbidden();
                $this->studio($akun, 'DELETE', "/api/studio/data-acuan/versi/{$id}", ['alasan' => 'Coba buang tanpa hak'])->assertForbidden();
                $this->studio($akun, 'GET', "/api/studio/data-acuan/versi/{$id}/hash")->assertForbidden();
            }

            $this->studio($akun, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])->assertForbidden();
            $this->studio($akun, 'POST', '/api/studio/data-acuan/paket/tidak-ada/draf', ['alasan' => self::ALASAN])->assertForbidden();
        }

        $this->assertSame($hash, $this->hash($draf));
        $this->assertSame('draf', $draf->fresh()->status);
    }

    public function test_token_lab_internal_ditolak_di_rute_studio(): void
    {
        $draf = $this->buatDraf();
        $token = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;

        foreach ([
            ['POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN]],
            ['PUT', "/api/studio/data-acuan/versi/{$draf->id}/sel", ['lembar' => 'konstanta', 'kunci_baris' => null, 'kolom' => 'wringing_um', 'nilai' => 1.5, 'alasan' => self::ALASAN, 'base_isi_sha256' => $this->hash($draf)]],
            ['DELETE', "/api/studio/data-acuan/versi/{$draf->id}", ['alasan' => 'Coba buang lewat token lab']],
            ['GET', "/api/studio/data-acuan/versi/{$draf->id}/hash", []],
        ] as [$metode, $uri, $badan]) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->json($metode, $uri, $badan)->assertForbidden();
        }

        $this->assertSame('draf', $draf->fresh()->status);
        $this->assertSame(0, PaketAcuanSuntingan::query()->count());
    }

    public function test_token_studio_tetap_ditolak_di_rute_tulis_lama(): void
    {
        $draf = $this->buatDraf();

        $this->studio($this->pemilik, 'POST', "/api/data-acuan/versi/{$draf->id}/ajukan", ['alasan' => 'Diajukan lewat token Studio'])->assertForbidden();
        $this->studio($this->pemilik, 'POST', "/api/data-acuan/versi/{$draf->id}/simulasi")->assertForbidden();
        $this->studio($this->pemilik, 'POST', "/api/data-acuan/versi/{$draf->id}/tolak", ['alasan' => 'Ditolak lewat token Studio'])->assertForbidden();
        $this->studio($this->pemilik, 'POST', "/api/data-acuan/versi/{$draf->id}/aktifkan", ['berlaku_mulai' => now()->toDateString(), 'password' => 'sandi-akun-studio-1'])->assertForbidden();

        $this->assertSame('draf', $draf->fresh()->status);
    }

    public function test_penyunting_boleh_mengaktifkan_versi_yang_disuntingnya_sendiri(): void
    {
        $draf = $this->buatDraf();
        $this->sunting($draf)->assertOk();

        // Pintu lab (token internal): orang yang sama mengajukan, lalu mengaktifkan (15 Des 2026: boleh).
        $token = $this->pemilik->createToken('lab', ['internal'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/data-acuan/versi/{$draf->id}/ajukan", ['alasan' => 'Diajukan oleh penyunting sendiri'])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/data-acuan/versi/{$draf->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(), 'password' => 'sandi-akun-studio-1',
        ])->assertOk()->assertJsonPath('data.status', 'aktif');

        $this->assertSame('aktif', $draf->fresh()->status);
        $this->assertSame($this->pemilik->id, $draf->fresh()->disahkan_oleh);
        $this->assertSame('pensiun', $this->v1->fresh()->status);
    }

    public function test_paket_tetap_milik_organisasi_dan_tidak_ada_versi_baru_selain_draf(): void
    {
        $this->assertSame(1, PaketAcuan::query()->where('organization_id', $this->lab->id)->count());
        $draf = $this->buatDraf();
        $this->sunting($draf)->assertOk();

        $this->assertSame(
            ['aktif', 'draf'],
            PaketAcuanVersi::query()->where('organization_id', $this->lab->id)->orderBy('nomor_versi')->pluck('status')->all(),
        );
    }
}
