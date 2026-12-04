<?php

namespace Tests\Feature;

use App\Console\Commands\DrafAcuanSuhu;
use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\ThermometerGlassProfile;
use App\Services\Calibration\TabelKalibratorSuhu;
use App\Services\Calibration\TabelKalibratorSuhu3Alat;
use App\Services\Calibration\TabelStandarTids;
use App\Services\Calibration\ThermocoupleCalculator;
use App\Services\Calibration\TidsCalculator;
use App\Services\Calibration\TitsCalculator;
use App\Support\JsonKanonik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Data standar suhu yang dulu konstanta kode calculator (TIDS, TITS, Thermocouple, Thermometer Glass) pindah ke
 * versi data acuan (keputusan pemilik 4 Des 2026: bisa diubah dari Studio, tidak ada nilai yang dikunci di kode).
 *
 * Yang dibuktikan:
 *  1. nilai awal = konstanta lama persis, dan lima kasus kalkulator nyata (dari test paritas, direkam dengan KODE
 *     LAMA di `tests/Fixtures/acuan-suhu/golden-kalkulator-suhu.json`) memberi angka identik sampai bit;
 *  2. versi aktif lama yang belum punya kuncinya jatuh ke berkas JSON — angka tetap identik;
 *  3. `acuan:draf-acuan-suhu` melengkapi kunci tanpa mengubah angka, idempoten, tidak mengaktifkan;
 *  4. mengubah satu nilai di versi aktif mengubah hasil semua profil yang memakai paket itu, dan sesi bertanggal
 *     sebelum versi itu tetap di versi lama.
 */
class AcuanSuhuSemuaAlatTest extends TestCase
{
    use RefreshDatabase;

    private const PAKET = ['tids', 'kalibrator_suhu', 'suhu_3alat'];

    protected function setUp(): void
    {
        parent::setUp();
        SumberAcuan::lupakanCache();
    }

    protected function tearDown(): void
    {
        SumberAcuan::lupakanCache();
        parent::tearDown();
    }

    /** @return array<string, array<string, mixed>> */
    private static function kasus(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/acuan-suhu/golden-kalkulator-suhu.json')), true, 512, JSON_THROW_ON_ERROR)['kasus'];
    }

    /** @return array<string, mixed> */
    private static function hitung(array $k): array
    {
        $kalkulator = match ($k['kalkulator']) {
            'TidsCalculator' => new TidsCalculator,
            'TitsCalculator' => new TitsCalculator,
            'ThermocoupleCalculator' => new ThermocoupleCalculator,
        };

        return $kalkulator->hitungSesi($k['titik'], $k['spek']);
    }

    /** @return array<string, float> sumber budget => u */
    private static function u(array $hasil): array
    {
        return array_column(array_map(static fn (array $b): array => [$b['sumber'], $b['u']], $hasil['budget']), 1, 0);
    }

    private function assertIdentikKodeLama(string $konteks): void
    {
        foreach (self::kasus() as $nama => $k) {
            $hasil = self::hitung($k);
            $harapan = $k['harapan'];

            $this->assertSame($harapan['ketidakpastian_diperluas'], $hasil['ketidakpastian_diperluas'], "{$konteks} {$nama} U");
            $this->assertSame($harapan['ketidakpastian_gabungan'], $hasil['ketidakpastian_gabungan'], "{$konteks} {$nama} uc");
            $this->assertSame($harapan['faktor_cakupan_k'], $hasil['faktor_cakupan_k'], "{$konteks} {$nama} k");
            $this->assertSame(
                $harapan['budget'],
                array_map(static fn (array $b): array => [$b['sumber'], $b['u'], $b['disertakan'] ?? null], $hasil['budget']),
                "{$konteks} {$nama} budget per komponen",
            );
        }
    }

    private function organisasi(): Organization
    {
        $org = Organization::factory()->create();

        foreach (self::PAKET as $kode) {
            $this->artisan('acuan:impor-awal', ['profil' => $kode, '--organisasi' => $org->id])->assertSuccessful();
        }

        return $org;
    }

    private function paket(Organization $org, string $kode): PaketAcuan
    {
        return PaketAcuan::query()->where('organization_id', $org->id)->where('kode_profil', $kode)->firstOrFail();
    }

    /** Ubah isi versi (dan kunci sha-nya) — mensimulasikan isi yang tersimpan di DB. */
    private function setelIsi(PaketAcuanVersi $versi, array $isi): void
    {
        $kanonik = JsonKanonik::serialisasi($isi);
        $versi->forceFill(['isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik)])->save();
    }

    /** Versi aktif v1 dikurangi kunci yang dipindah — bentuk versi yang aktif sebelum perubahan ini. */
    private function buangKunciBaru(Organization $org): void
    {
        foreach (DrafAcuanSuhu::PAKET as $kode => [, $jalurDaftar]) {
            $v1 = $this->paket($org, $kode)->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->sole();
            $isi = $v1->isiTerurai();

            foreach ($jalurDaftar as $jalur) {
                $segmen = explode('/', $jalur);
                $akhir = array_pop($segmen);
                $tujuan = &$isi;
                foreach ($segmen as $s) {
                    $tujuan = &$tujuan[$s];
                }
                unset($tujuan[$akhir]);
                unset($tujuan);
            }

            $this->setelIsi($v1, $isi);
        }
    }

    /**
     * Jalankan `$aksi` dengan versi berlaku paket `$kode` pada `$tanggal` sebagai lingkup — pintu yang sama dengan
     * jalur simpan/preview (`PenentuVersiAcuan::jalankanDengan`).
     */
    private function dalamVersi(Organization $org, string $kode, string $tanggal, callable $aksi): mixed
    {
        $versi = app(PenentuVersiAcuan::class)->untukProfil($org->id, $kode, new \DateTimeImmutable($tanggal));
        $this->assertNotNull($versi, "{$kode} punya versi berlaku {$tanggal}");

        return app(PenentuVersiAcuan::class)->jalankanDengan($versi, $aksi)['hasil'];
    }

    private static function paketKasus(string $kalkulator): string
    {
        return ['TidsCalculator' => 'tids', 'TitsCalculator' => 'kalibrator_suhu', 'ThermocoupleCalculator' => 'suhu_3alat'][$kalkulator];
    }

    public function test_nilai_awal_data_acuan_sama_persis_dengan_konstanta_kode_lama(): void
    {
        $tids = new TabelStandarTids;
        $this->assertSame(0.83, $tids->budgetTetap('recorder/u95_meter'));
        $this->assertSame(0.6, $tids->budgetTetap('recorder/inhomogenitas'));
        $this->assertSame(0.0025, $tids->budgetTetap('kalibrator/koef_inhomogenitas'));
        $this->assertSame(0.19788162882115856, $tids->budgetTetap('interpolasi'));
        $this->assertSame(0.0, $tids->budgetTetap('self_heating_rtd'));

        $tits = new TabelKalibratorSuhu;
        $this->assertSame(0.2, $tits->konstanta('measure', 'ac_pick_up'));
        $this->assertSame(0.2, $tits->konstanta('source', 'ac_pick_up'));
        $this->assertSame(0.38, $tits->konstanta('source', 'drift_mati'));

        $tiga = new TabelKalibratorSuhu3Alat;
        $this->assertSame(0.1, $tiga->konstanta('thermocouple', 'stabilitas_cold_junction'));
        $this->assertSame(0.1, $tiga->konstanta('thermocouple', 'ac_pick_up'));
        $this->assertSame(0.1, $tiga->konstanta('thermometer_glass', 'resolusi_standar_bawaan'));

        $glass = new ReflectionMethod(ThermometerGlassProfile::class, 'resolusiStandar');
        $this->assertSame(0.1, $glass->invoke(new ThermometerGlassProfile, null), 'cadangan resolusi standar Glass = 0,1 lama');
    }

    public function test_kalkulator_suhu_identik_dengan_kode_lama_dari_berkas_json(): void
    {
        $this->assertIdentikKodeLama('json');
    }

    public function test_versi_aktif_tanpa_kunci_baru_jatuh_ke_berkas_angka_identik(): void
    {
        config(['acuan.sumber' => 'db']);
        $org = $this->organisasi();
        $this->buangKunciBaru($org);

        foreach (self::kasus() as $nama => $k) {
            $kode = self::paketKasus($k['kalkulator']);
            $hasil = $this->dalamVersi($org, $kode, '2026-12-10', static fn (): array => self::hitung($k));
            $this->assertSame($k['harapan']['ketidakpastian_diperluas'], $hasil['ketidakpastian_diperluas'], "{$nama} U, versi tanpa kunci");
            $this->assertSame($k['harapan']['budget'], array_map(static fn (array $b): array => [$b['sumber'], $b['u'], $b['disertakan'] ?? null], $hasil['budget']), "{$nama} budget, versi tanpa kunci");
        }

        $glass = new ReflectionMethod(ThermometerGlassProfile::class, 'resolusiStandar');
        $this->assertSame(0.1, $this->dalamVersi($org, 'suhu_3alat', '2026-12-10', static fn (): float => $glass->invoke(new ThermometerGlassProfile, null)));
    }

    public function test_perintah_draf_melengkapi_kunci_tanpa_mengubah_angka_dan_idempoten(): void
    {
        config(['acuan.sumber' => 'db']);
        $org = $this->organisasi();

        // v1 dari berkas baru sudah memuat semua kunci: tidak ada yang ditulis.
        $this->artisan('acuan:draf-acuan-suhu', ['--organisasi' => $org->id])->assertSuccessful();
        $this->assertSame(0, PaketAcuanVersi::query()->where('status', PaketAcuanVersi::STATUS_DRAF)->count());

        $this->buangKunciBaru($org);
        $this->artisan('acuan:draf-acuan-suhu', ['--organisasi' => $org->id, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, PaketAcuanVersi::query()->where('status', PaketAcuanVersi::STATUS_DRAF)->count(), 'dry-run tidak menulis');

        $this->artisan('acuan:draf-acuan-suhu', ['--organisasi' => $org->id])->assertSuccessful();

        foreach (DrafAcuanSuhu::PAKET as $kode => [$berkas]) {
            $draf = $this->paket($org, $kode)->versi()->where('status', PaketAcuanVersi::STATUS_DRAF)->sole();
            $berkasIsi = json_decode((string) file_get_contents(database_path('data/'.$berkas)), true);
            // Draf = berkas repo (v1 hanya kehilangan kunci baru): isi identik byte kanonik.
            $this->assertSame(JsonKanonik::serialisasi($berkasIsi), (string) $draf->isi, "{$kode}: draf = berkas");
            $this->assertNull($draf->berlaku_mulai);
            $this->assertSame(1, $this->paket($org, $kode)->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->count());
            $this->assertGreaterThan(0, $draf->suntingan()->count(), "{$kode}: jejak per sel");
        }

        $this->artisan('acuan:draf-acuan-suhu', ['--organisasi' => $org->id])->assertSuccessful();
        $this->assertSame(3, PaketAcuanVersi::query()->where('status', PaketAcuanVersi::STATUS_DRAF)->count(), 'jalan ulang tidak membuat draf kembar');

        // Tidak menimpa nilai yang sudah ada di versi berlaku.
        $dasar = ['budget_tetap' => ['interpolasi' => 0.5]];
        $this->assertSame(0.5, DrafAcuanSuhu::lengkapi($dasar, ['budget_tetap' => ['interpolasi' => 0.2, 'self_heating_rtd' => 0.0]], ['budget_tetap'])['budget_tetap']['interpolasi']);
    }

    /**
     * Aturan "ubah sekali berlaku semua alat": satu nilai di versi aktif paket → semua profil yang membaca paket itu
     * memakai versi yang sama dan angkanya berubah; sesi sebelum tanggal berlaku tetap versi lama.
     */
    public function test_ubah_satu_nilai_di_versi_aktif_mengubah_semua_profil_paket(): void
    {
        config(['acuan.sumber' => 'db']);
        $org = $this->organisasi();
        $ubah = [
            'tids' => ['budget_tetap/recorder/u95_meter' => 0.9, 'budget_tetap/recorder/inhomogenitas' => 0.7, 'budget_tetap/kalibrator/koef_inhomogenitas' => 0.005, 'budget_tetap/interpolasi' => 0.3, 'budget_tetap/self_heating_rtd' => 0.05],
            'kalibrator_suhu' => ['konstanta/measure/ac_pick_up' => 0.3, 'konstanta/source/ac_pick_up' => 0.25],
            'suhu_3alat' => ['thermocouple/stabilitas_cold_junction' => 0.2, 'thermocouple/ac_pick_up' => 0.15, 'thermometer_glass/resolusi_standar_bawaan' => 0.2],
        ];

        foreach ($ubah as $kode => $nilai) {
            $paket = $this->paket($org, $kode);
            $v1 = $paket->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->sole();
            $isi = $v1->isiTerurai();
            foreach ($nilai as $jalur => $baru) {
                $tujuan = &$isi;
                foreach (explode('/', $jalur) as $s) {
                    $tujuan = &$tujuan[$s];
                }
                $tujuan = $baru;
                unset($tujuan);
            }
            $v1->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => '2026-12-04'])->save();
            $kanonik = JsonKanonik::serialisasi($isi);
            PaketAcuanVersi::create([
                'paket_acuan_id' => $paket->id, 'organization_id' => $org->id, 'jenis' => PaketAcuanVersi::JENIS_DATA,
                'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_AKTIF, 'isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik),
                'skema_versi' => $paket->skema_versi, 'dasar_versi_id' => $v1->id, 'berlaku_mulai' => '2026-12-05', 'alasan' => 'uji ubah sekali',
            ]);

            // Semua profil yang memakai paket ini memilih versi yang SAMA (satu sumber, tidak ada salinan per alat).
            $profil = app(CalibrationProfileRegistry::class)->profilPaketAcuan($kode);
            $this->assertNotEmpty($profil);
            foreach ($profil as $p) {
                $this->assertSame(2, app(PenentuVersiAcuan::class)->untukProfil($org->id, $p->kodePaketAcuan(), new \DateTimeImmutable('2026-12-10'))?->nomor_versi, $p::class.' memakai v2');
                $this->assertSame(1, app(PenentuVersiAcuan::class)->untukProfil($org->id, $p->kodePaketAcuan(), new \DateTimeImmutable('2026-06-01'))?->nomor_versi, $p::class.' sesi lama tetap v1');
            }
        }
        $this->assertCount(3, app(CalibrationProfileRegistry::class)->profilPaketAcuan('suhu_3alat'), 'Thermocouple, Thermometer Glass, Thermohygro');

        $sqrt3 = sqrt(3.0);
        $harapanBaru = [
            'tids_recorder' => ['ketidakpastian_standar' => 0.9 / 2.0, 'inhomogenitas_termokopel' => 0.7 / $sqrt3, 'interpolasi' => 0.3, 'self_heating_rtd' => 0.05 / $sqrt3],
            'tids_yokogawa' => ['interpolasi' => 0.3, 'self_heating_rtd' => 0.05 / $sqrt3],
            'tits_measure' => ['ac_pick_up' => 0.3 / $sqrt3],
            'tits_source' => ['ac_pick_up' => 0.25 / $sqrt3],
            'thermocouple' => ['stabilitas_cold_junction' => 0.2 / $sqrt3, 'ac_pick_up' => 0.15 / $sqrt3],
        ];

        foreach (self::kasus() as $nama => $k) {
            $kode = self::paketKasus($k['kalkulator']);
            $lama = $this->dalamVersi($org, $kode, '2026-06-01', static fn (): array => self::hitung($k));
            $baru = $this->dalamVersi($org, $kode, '2026-12-10', static fn (): array => self::hitung($k));

            $this->assertSame($k['harapan']['ketidakpastian_diperluas'], $lama['ketidakpastian_diperluas'], "{$nama}: sesi lama tidak bergeser");
            $this->assertNotSame($lama['ketidakpastian_diperluas'], $baru['ketidakpastian_diperluas'], "{$nama}: U ikut versi baru");
            foreach ($harapanBaru[$nama] as $sumber => $u) {
                $this->assertEqualsWithDelta($u, self::u($baru)[$sumber], 1e-15, "{$nama} {$sumber} dari versi aktif");
            }
        }

        // Koefisien in-homogeneity Constant/Yokogawa: 0,25 % -> 0,5 % menggandakan komponennya.
        $yoko = self::kasus()['tids_yokogawa'];
        $uLama = self::u($this->dalamVersi($org, 'tids', '2026-06-01', static fn (): array => self::hitung($yoko)))['inhomogenitas_termokopel'];
        $uBaru = self::u($this->dalamVersi($org, 'tids', '2026-12-10', static fn (): array => self::hitung($yoko)))['inhomogenitas_termokopel'];
        $this->assertEqualsWithDelta(2.0 * $uLama, $uBaru, 1e-15);

        // Thermometer Glass (profil lain di paket suhu_3alat yang sama): cadangan resolusi standar ikut v2.
        $glass = new ReflectionMethod(ThermometerGlassProfile::class, 'resolusiStandar');
        $this->assertSame(0.2, $this->dalamVersi($org, 'suhu_3alat', '2026-12-10', static fn (): float => $glass->invoke(new ThermometerGlassProfile, null)));
        $this->assertSame(0.1, $this->dalamVersi($org, 'suhu_3alat', '2026-06-01', static fn (): float => $glass->invoke(new ThermometerGlassProfile, null)));
    }
}
