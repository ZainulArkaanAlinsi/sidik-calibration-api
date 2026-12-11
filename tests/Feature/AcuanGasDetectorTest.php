<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\Profiles\GasDetectorProfile;
use App\Services\Calibration\TabelStandarGasDetector;
use App\Support\JsonKanonik;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 11 Des 2026 - empat gas uji Gas Detector pindah dari konstanta `GasDetectorProfile::GAS` ke data acuan
 * (paket `gas_detector`). Bukti: JSON seed = konstanta (bit per bit); semua keluaran profil identik di tiga jalur
 * (berkas, DB tanpa lingkup, versi 1); versi aktif baru yang dipilih penentu versi mengubah keluaran jalur
 * hitung/lembar sesi BARU, versi 1 (sesi lama) tidak.
 * Paritas sesi utuh ada di `ParitasGasDetectorTest` / `GasDetectorSesiTest` (jalur berkas).
 */
class AcuanGasDetectorTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        SumberAcuan::lupakanCache();
        $this->org = Organization::factory()->create();
        $this->artisan('acuan:impor-awal', ['profil' => 'gas_detector', '--organisasi' => $this->org->id])->assertSuccessful();
    }

    private function v1(): PaketAcuanVersi
    {
        $paket = PaketAcuan::query()->where('organization_id', $this->org->id)->where('kode_profil', 'gas_detector')->sole();

        return $paket->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->sole()->setRelation('paketAcuan', $paket);
    }

    private static function teks(mixed $x): string
    {
        $lama = ini_set('serialize_precision', '-1');

        try {
            return json_encode($x, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        } finally {
            ini_set('serialize_precision', (string) $lama);
        }
    }

    /** @return array<string, mixed> */
    private function keluaran(): array
    {
        $p = new GasDetectorProfile;

        return [
            'gas' => TabelStandarGasDetector::gas(),
            'per_titik' => array_map(fn (float $t): mixed => [$p->gasUntukTitik($t), $p->resolusiTitik($t)], [0.0, 17.9, 25.0, 50.0, 101.0, 102.0, 5000.0]),
            'lembar' => $p->bentukLembarKerja(),
            'standar' => $p->standarPerTitik(),
        ];
    }

    public function test_json_seed_sama_dengan_konstanta_bit_per_bit(): void
    {
        $berkas = json_decode((string) file_get_contents(database_path('data/tabel-standar-gas-detector.json')), true);

        $this->assertSame(self::teks(GasDetectorProfile::GAS), self::teks($berkas['gas']));
    }

    public function test_keluaran_identik_berkas_db_tanpa_lingkup_dan_versi_1(): void
    {
        config(['acuan.sumber' => 'json']);
        SumberAcuan::lupakanCache();
        $berkas = self::teks($this->keluaran());
        $this->assertSame(self::teks(GasDetectorProfile::GAS), self::teks(TabelStandarGasDetector::gas()));

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
        $this->assertSame($berkas, self::teks($this->keluaran()));
        $this->assertSame($berkas, self::teks(app(SumberAcuan::class)->denganVersi($this->v1(), fn (): array => $this->keluaran())));
    }

    public function test_versi_aktif_baru_mengubah_keluaran_sesi_baru_bukan_sesi_lama(): void
    {
        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
        $v1 = $this->v1();
        $sebelum = self::teks($this->keluaran());

        // v2 aktif: resolusi CO 1 -> 5 ppm.
        $isi = $v1->isiTerurai();
        $this->assertSame('CO', $isi['gas'][0]['kode']);
        $isi['gas'][0]['resolusi'] = 5.0;
        $kanonik = JsonKanonik::serialisasi($isi);
        $v1->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => '2026-12-04'])->save();
        PaketAcuanVersi::create([
            'paket_acuan_id' => $v1->paket_acuan_id, 'organization_id' => $this->org->id, 'jenis' => PaketAcuanVersi::JENIS_DATA,
            'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_AKTIF, 'isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik),
            'skema_versi' => $v1->skema_versi, 'dasar_versi_id' => $v1->id, 'berlaku_mulai' => '2026-12-05', 'alasan' => 'uji',
        ]);

        $penentu = app(PenentuVersiAcuan::class);
        $baru = $penentu->untukProfil($this->org->id, 'gas_detector', new DateTimeImmutable('2026-12-10'));
        $lama = $penentu->untukProfil($this->org->id, 'gas_detector', new DateTimeImmutable('2026-06-01'));
        $this->assertSame(2, $baru->nomor_versi);
        $this->assertSame($v1->id, $lama->id);

        $sumber = app(SumberAcuan::class);
        $p = new GasDetectorProfile;
        $this->assertSame(5.0, $sumber->denganVersi($baru, fn (): float => $p->resolusiTitik(101.0)));
        $this->assertSame(1.0, $sumber->denganVersi($lama, fn (): float => $p->resolusiTitik(101.0)), 'sesi lama tetap v1');
        $this->assertSame($sebelum, self::teks($sumber->denganVersi($lama, fn (): array => $this->keluaran())));
        $this->assertNotSame($sebelum, self::teks($sumber->denganVersi($baru, fn (): array => $this->keluaran())));
        $this->assertSame(1.0, $p->resolusiTitik(101.0), 'tanpa lingkup (berkas) tidak berubah');
    }
}
