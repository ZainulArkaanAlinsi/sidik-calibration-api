<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\TabelStandarFlowmeter;
use App\Services\Calibration\TabelStandarFlowmeterGravimetri;
use App\Support\FlowmeterMentah;
use App\Support\JsonKanonik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\Concerns\SesiDataAcuan;
use Tests\TestCase;

/**
 * 11 Des 2026 - tabel gravimetri Flowmeter pindah ke data acuan (kunci `gravimetri` paket `flowmeter`).
 *
 * Bukti: (1) keluaran publik tabel IDENTIK antara berkas, DB tanpa lingkup, dan versi 1 hasil impor;
 * (2) versi lama TANPA kunci `gravimetri` jatuh ke berkas mandiri — angka sesi lama tidak bergeser;
 * (3) sesi gravimetri utuh via `POST /api/calibrations`: hasil sumber db = hasil sumber json, dan versi
 * baru yang aktif mengubah sesi BARU saja.
 */
class AcuanFlowmeterGravimetriTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase, SesiDataAcuan;

    private const TANGGAL = '2026-12-10';

    private int $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanAcuan();
        $this->org = (int) $this->teknisi->organization_id;
        $this->artisan('acuan:impor-awal', ['profil' => 'flowmeter', '--organisasi' => $this->org])->assertSuccessful();
    }

    private function versiFlowmeter(): PaketAcuanVersi
    {
        $paket = PaketAcuan::query()->where('organization_id', $this->org)->where('kode_profil', 'flowmeter')->sole();

        return $paket->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->sole()->setRelation('paketAcuan', $paket);
    }

    /** Peta dengan urutan kunci seragam (versi DB dikanonikkan: kunci objek terurut byte). */
    private static function rapikan(mixed $nilai): mixed
    {
        if (! is_array($nilai)) {
            return $nilai;
        }

        $nilai = array_map(self::rapikan(...), $nilai);
        array_is_list($nilai) ? null : ksort($nilai);

        return $nilai;
    }

    /** @return array<string, mixed> semua keluaran publik tabel gravimetri */
    private function semuaKeluaran(): array
    {
        $t = new TabelStandarFlowmeterGravimetri;
        $hasil = [
            'kalibrator' => $t->kalibratorSuhu(), 'sensor' => $t->sensorSuhu(), 'timer' => $t->timer(),
            'densitas_meta' => $t->densitasAirMeta(), 'konstanta' => $t->konstanta(),
        ];

        foreach ([TabelStandarFlowmeter::MODE_TOTALIZER, TabelStandarFlowmeter::MODE_FLOWRATE] as $m) {
            $hasil[$m]['semua'] = $t->semuaTimbangan($m);
            $hasil[$m]['kode_9'] = $t->timbangan($m, 9);

            foreach ([1, 2, 3, 4] as $k) {
                foreach ([0.5, 3.0, 27.0, 139.87, 500.0, 2485.9, 9999.0] as $massa) {
                    $hasil[$m][$k][(string) $massa] = [$t->cocokTerdekat($m, $k, $massa), $t->dalamJangkauan($m, $k, $massa)];
                }
                $hasil[$m][$k]['rentang'] = $t->rentangPakai($m, $k);
            }
        }

        foreach ([19.0, 20.0, 25.5, 33.3, 50.5, 50.6] as $suhu) {
            $hasil['suhu'][(string) $suhu] = [$t->densitasAir($suhu), $t->koreksiSuhu($suhu)];
        }

        foreach ([0.2, 1.0, 7.5, 60.0] as $menit) {
            $hasil['timer_titik'][(string) $menit] = $t->koreksiTimer($menit);
        }

        return self::rapikan($hasil);
    }

    public function test_bagian_gravimetri_di_paket_sama_dengan_berkas_mandiri(): void
    {
        $mandiri = json_decode((string) file_get_contents(database_path('data/'.TabelStandarFlowmeterGravimetri::BERKAS)), true);
        $paket = json_decode((string) file_get_contents(database_path('data/'.TabelStandarFlowmeterGravimetri::BERKAS_PAKET)), true);

        foreach (['_sumber', '_metode', '_penyimpangan'] as $meta) {
            $this->assertSame($mandiri[$meta], $paket['_gravimetri'.$meta], $meta);
            unset($mandiri[$meta]);
        }

        $this->assertSame(JsonKanonik::serialisasi($mandiri), JsonKanonik::serialisasi($paket['gravimetri']));
    }

    public function test_keluaran_tabel_identik_berkas_db_tanpa_lingkup_dan_versi_1(): void
    {
        config(['acuan.sumber' => 'json']);
        SumberAcuan::lupakanCache();
        $berkas = $this->semuaKeluaran();
        $this->assertNotEmpty($berkas['konstanta']);
        $this->assertNotNull($berkas['totalizer'][1]['rentang']);

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
        $sumber = app(SumberAcuan::class);
        $this->assertNull($sumber->versiDalamLingkup('flowmeter'));
        $dbTanpaLingkup = $this->semuaKeluaran();

        $v1 = $this->versiFlowmeter();
        $this->assertArrayHasKey('gravimetri', $v1->isiTerurai(), 'versi 1 hasil impor memuat kunci gravimetri');
        $denganVersi = $sumber->denganVersi($v1, fn (): array => $this->semuaKeluaran());

        $this->assertSame($berkas, $dbTanpaLingkup);
        $this->assertSame($berkas, $denganVersi);
    }

    public function test_versi_lama_tanpa_kunci_gravimetri_jatuh_ke_berkas_mandiri(): void
    {
        config(['acuan.sumber' => 'json']);
        SumberAcuan::lupakanCache();
        $berkas = $this->semuaKeluaran();

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
        $v1 = $this->versiFlowmeter();
        $isi = $v1->isiTerurai();
        unset($isi['gravimetri'], $isi['_gravimetri_sumber'], $isi['_gravimetri_metode'], $isi['_gravimetri_penyimpangan']);
        $kanonik = JsonKanonik::serialisasi($isi);
        $lama = PaketAcuanVersi::create([
            'paket_acuan_id' => $v1->paket_acuan_id, 'organization_id' => $this->org, 'jenis' => PaketAcuanVersi::JENIS_DATA,
            'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_PENSIUN, 'isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik),
            'skema_versi' => $v1->skema_versi, 'dasar_versi_id' => $v1->id, 'berlaku_mulai' => '2020-01-01', 'berlaku_sampai' => '2020-12-31',
        ])->setRelation('paketAcuan', $v1->paketAcuan);

        $this->assertArrayNotHasKey('gravimetri', $lama->isiTerurai());
        $this->assertSame($berkas, app(SumberAcuan::class)->denganVersi($lama, fn (): array => $this->semuaKeluaran()));
    }

    /** @return array<string, mixed> */
    private function payloadGravimetri(): array
    {
        $contoh = CalibrationSession::where('nomor_sesi', 'DEMO-FM-TOT-001')->firstOrFail();

        return [
            'equipment_id' => Equipment::where('serial_number', 'FM-TOT-DEMO-01')->firstOrFail()->id,
            'standard_id' => $contoh->standard_id,
            'thermohygro_standard_id' => $contoh->thermohygro_standard_id,
            'tanggal_kalibrasi' => self::TANGGAL,
            'suhu_awal' => 25.7, 'suhu_akhir' => 25.8, 'kelembaban_awal' => 41, 'kelembaban_akhir' => 40,
            'spesifikasi_alat' => ['flowmeter' => [
                'mode' => FlowmeterMentah::MODE_TOTALIZER, 'varian_metode' => 'gravimetri', 'kode_timbangan' => 1,
                'satuan' => 'L', 'kapasitas' => 9999, 'resolusi' => 0.01, 'jenis_fluida' => 'Air',
            ]],
            'measurements' => [[
                'titik_ukur' => 0,
                'flow_uut_pembacaan' => [[140.11], [140.12], [140.09]],
                'flow_berat_isi' => [139.9, 139.8, 139.9],
                'flow_berat_kosong' => [0.0, 0.0, 0.0],
                'flow_suhu_awal' => [25.5, 25.5, 25.5],
                'flow_suhu_akhir' => [25.4, 25.4, 25.4],
            ]],
        ];
    }

    public function test_sesi_gravimetri_sumber_db_sama_dengan_sumber_json_dan_versi_aktif_mengubah_sesi_baru(): void
    {
        $payload = $this->payloadGravimetri();

        config(['acuan.sumber' => 'json']);
        SumberAcuan::lupakanCache();
        $idJson = $this->simpanSesi($payload);
        $json = $this->angkaSesi($idJson);
        $this->assertNotEmpty($json);
        $this->assertSame([null], array_unique($this->stempelSesi($idJson)), 'sumber json tidak menstempel');

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
        $v1 = $this->versiFlowmeter();
        $idDb = $this->simpanSesi($payload);
        $this->assertSame([$v1->id], array_unique($this->stempelSesi($idDb)), 'sesi db distempel versi 1 flowmeter');
        $this->assertSame($json, $this->angkaSesi($idDb), 'db (v1) = json: byte-identik');

        // Versi 2 aktif: U95 timbangan 1 Totalizer diperbesar 10x lewat isi paket.
        $isi = $v1->isiTerurai();
        $isi['gravimetri']['timbangan']['totalizer']['1']['u95_kg'] *= 10;
        $kanonik = JsonKanonik::serialisasi($isi);
        $v1->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => '2026-12-04'])->save();
        $v2 = PaketAcuanVersi::create([
            'paket_acuan_id' => $v1->paket_acuan_id, 'organization_id' => $this->org, 'jenis' => PaketAcuanVersi::JENIS_DATA,
            'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_AKTIF, 'isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik),
            'skema_versi' => $v1->skema_versi, 'dasar_versi_id' => $v1->id, 'berlaku_mulai' => '2026-12-05', 'alasan' => 'uji ubah sekali',
        ]);

        $idBaru = $this->simpanSesi($payload);
        $this->assertSame([$v2->id], array_unique($this->stempelSesi($idBaru)));
        $this->assertNotSame($json[0]['ketidakpastian_diperluas'], $this->angkaSesi($idBaru)[0]['ketidakpastian_diperluas'], 'versi aktif mengubah sesi baru');
        $this->assertSame($json[0]['rata_rata'], $this->angkaSesi($idBaru)[0]['rata_rata']);
        $this->assertSame($json, $this->angkaSesi($idDb), 'sesi lama tidak bergeser');
    }

    public function test_studio_bisa_menyunting_sel_gravimetri_di_draf_dari_versi_lama_tanpa_kunci(): void
    {
        // Versi berlaku = versi seperti di produksi sekarang: disahkan SEBELUM kunci `gravimetri` ada.
        $v1 = $this->versiFlowmeter();
        $isi = $v1->isiTerurai();
        unset($isi['gravimetri'], $isi['_gravimetri_sumber'], $isi['_gravimetri_metode'], $isi['_gravimetri_penyimpangan']);
        $kanonik = JsonKanonik::serialisasi($isi);
        $v1->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => '2026-12-04'])->save();
        PaketAcuanVersi::create([
            'paket_acuan_id' => $v1->paket_acuan_id, 'organization_id' => $this->org, 'jenis' => PaketAcuanVersi::JENIS_DATA,
            'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_AKTIF, 'isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik),
            'skema_versi' => $v1->skema_versi, 'dasar_versi_id' => $v1->id, 'berlaku_mulai' => '2026-12-05',
        ]);

        $akun = $this->akunLab($this->teknisi->organization, User::ROLE_SUPER_ADMIN, 'penyunting-grav@sidik.test');
        $r = $this->studio($akun, 'POST', '/api/studio/data-acuan/paket/flowmeter/draf', ['alasan' => 'uji sel gravimetri'])->assertCreated();
        $v = PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'));

        // Draf dilengkapi dari berkas seed: nilainya sama dengan cadangan yang dipakai hitungan versi lama.
        $seed = json_decode((string) file_get_contents(database_path('data/'.TabelStandarFlowmeterGravimetri::BERKAS_PAKET)), true);
        $this->assertSame(JsonKanonik::serialisasi($seed['gravimetri']), JsonKanonik::serialisasi($v->isiTerurai()['gravimetri']));

        $this->studio($akun, 'PUT', "/api/studio/data-acuan/versi/{$v->id}/sel", [
            'lembar' => 'grav_timbangan_totalizer_1', 'kunci_baris' => null, 'kolom' => 'u95_kg', 'nilai' => 0.123,
            'alasan' => 'uji sel gravimetri', 'base_isi_sha256' => JsonKanonik::sha256((string) $v->fresh()->isi),
        ])->assertOk();

        $this->assertSame(0.123, $v->fresh()->isiTerurai()['gravimetri']['timbangan']['totalizer']['1']['u95_kg']);
    }
}
