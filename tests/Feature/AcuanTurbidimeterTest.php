<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Models\Standard;
use App\Models\UncertaintyCalculation;
use App\Models\User;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\Profiles\TurbidimeterProfile;
use App\Services\Calibration\TabelStandarTurbidimeter;
use App\Support\JsonKanonik;
use Database\Seeders\TurbidimeterCapabilitySeeder;
use Database\Seeders\TurbidimeterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MenyiapkanAlatAnalitik;
use Tests\TestCase;

/**
 * 11 Des 2026 - titik standar + resolusi Turbidimeter pindah dari konstanta `TurbidimeterProfile::TITIK`
 * ke data acuan (paket `turbidimeter`). Bukti: JSON seed = konstanta (bit per bit), tabel identik di tiga
 * jalur (berkas, DB tanpa lingkup, versi 1), sesi db = sesi json, dan versi aktif baru mengubah sesi BARU saja.
 */
class AcuanTurbidimeterTest extends TestCase
{
    use MenyiapkanAlatAnalitik, RefreshDatabase;

    private User $teknisi;

    protected function setUp(): void
    {
        parent::setUp();
        SumberAcuan::lupakanCache();
        $this->siapkanAnalitik([TurbidimeterCapabilitySeeder::class, TurbidimeterSeeder::class]);
        $this->teknisi = User::factory()->create(['organization_id' => 1]);
        $this->artisan('acuan:impor-awal', ['profil' => 'turbidimeter', '--organisasi' => 1])->assertSuccessful();
    }

    private function versi(): PaketAcuanVersi
    {
        $paket = PaketAcuan::query()->where('organization_id', 1)->where('kode_profil', 'turbidimeter')->sole();

        return $paket->versi()->where('status', PaketAcuanVersi::STATUS_AKTIF)->sole()->setRelation('paketAcuan', $paket);
    }

    private static function teks(mixed $x): string
    {
        $lama = ini_set('serialize_precision', '-1');

        try {
            return json_encode($x, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } finally {
            ini_set('serialize_precision', (string) $lama);
        }
    }

    /** @return array<string, mixed> */
    private function keluaranProfil(): array
    {
        $p = new TurbidimeterProfile;

        return [
            'titik' => TabelStandarTurbidimeter::titik(),
            'resolusi' => array_map(fn (float $t): array => [$p->resolusiTitik($t), $p->desimalTitik($t)], [0.5, 1.0, 60.0, 100.0, 999.8, 1000.0, 5000.0]),
            'fields' => $p->bentukLembarKerja(),
        ];
    }

    public function test_json_seed_sama_dengan_konstanta_bit_per_bit(): void
    {
        $berkas = json_decode((string) file_get_contents(database_path('data/tabel-standar-turbidimeter.json')), true);

        $this->assertSame(self::teks(TurbidimeterProfile::TITIK), self::teks($berkas['titik']));
    }

    public function test_tabel_dan_bentuk_lembar_identik_berkas_db_tanpa_lingkup_dan_versi_1(): void
    {
        config(['acuan.sumber' => 'json']);
        SumberAcuan::lupakanCache();
        $berkas = self::teks($this->keluaranProfil());
        $this->assertSame(self::teks(TurbidimeterProfile::TITIK), self::teks(TabelStandarTurbidimeter::titik()));

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
        $this->assertSame($berkas, self::teks($this->keluaranProfil()));
        $this->assertSame($berkas, self::teks(app(SumberAcuan::class)->denganVersi($this->versi(), fn (): array => $this->keluaranProfil())));
    }

    private function alat(): Equipment
    {
        return tap($this->alatAnalitik('Turbidimeter', 'NTU', 0.01), fn (Equipment $a) => $a->update(['toleransi' => 1.0]));
    }

    /** @return array<string, mixed> */
    private function badan(Equipment $alat): array
    {
        $std = Standard::where('organization_id', 1)->where('nama', 'Turbidity Standard 100 NTU')->firstOrFail();

        return [
            'equipment_id' => $alat->id, 'standard_id' => $std->id, 'tanggal_kalibrasi' => '2026-12-10',
            'suhu_awal' => 25.0, 'suhu_akhir' => 25.2, 'kelembaban_awal' => 55, 'kelembaban_akhir' => 56,
            'measurements' => [[
                'titik_ukur' => 100, 'standard_id' => $std->id,
                'pembacaan_sebelum' => [99.8, 99.9, 100.1, 99.9, 100.0], 'pembacaan' => [99.8, 99.9, 100.1, 99.9, 100.0],
            ]],
        ];
    }

    private function simpan(Equipment $alat): int
    {
        return (int) $this->actingAs($this->teknisi)->postJson('/api/calibrations', $this->badan($alat))->assertCreated()->json('data.id');
    }

    /** @return array{list<array<string, mixed>>, list<int|null>} */
    private function hasil(int $id): array
    {
        $baris = UncertaintyCalculation::query()->where('calibration_session_id', $id)->orderBy('titik_ke')->get();

        return [
            $baris->map(fn (UncertaintyCalculation $u): array => [
                ...$u->only(['rata_rata', 'error', 'koreksi', 'type_a', 'type_b', 'ketidakpastian_gabungan', 'derajat_kebebasan_efektif', 'ketidakpastian_diperluas']),
                'komponen' => $u->type_b_components,
            ])->all(),
            $baris->map(fn (UncertaintyCalculation $u): ?int => $u->paket_acuan_versi_id === null ? null : (int) $u->paket_acuan_versi_id)->all(),
        ];
    }

    public function test_sesi_db_sama_dengan_json_dan_versi_aktif_mengubah_sesi_baru_saja(): void
    {
        $alat = $this->alat();

        config(['acuan.sumber' => 'json']);
        [$json, $stempelJson] = $this->hasil($this->simpan($alat));
        $this->assertNotEmpty($json);
        $this->assertSame([null], array_unique($stempelJson));

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
        $v1 = $this->versi();
        $idDb = $this->simpan($alat);
        [$db, $stempelDb] = $this->hasil($idDb);
        $this->assertSame([$v1->id], array_unique($stempelDb));
        $this->assertSame($json, $db, 'db (v1) = json');

        // v2 aktif: resolusi titik 100 NTU dari 0,1 jadi 10 -> komponen resolusi di budget berubah.
        $isi = $v1->isiTerurai();
        $this->assertSame(100.0, $isi['titik'][1]['nilai']);
        $isi['titik'][1]['resolusi'] = 10.0;
        $kanonik = JsonKanonik::serialisasi($isi);
        $v1->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => '2026-12-04'])->save();
        $v2 = PaketAcuanVersi::create([
            'paket_acuan_id' => $v1->paket_acuan_id, 'organization_id' => 1, 'jenis' => PaketAcuanVersi::JENIS_DATA,
            'nomor_versi' => 2, 'status' => PaketAcuanVersi::STATUS_AKTIF, 'isi' => $kanonik, 'isi_sha256' => JsonKanonik::sha256($kanonik),
            'skema_versi' => $v1->skema_versi, 'dasar_versi_id' => $v1->id, 'berlaku_mulai' => '2026-12-05', 'alasan' => 'uji',
        ]);

        [$baru, $stempelBaru] = $this->hasil($this->simpan($alat));
        $this->assertSame([$v2->id], array_unique($stempelBaru));
        $this->assertNotSame($json[0]['ketidakpastian_diperluas'], $baru[0]['ketidakpastian_diperluas'], 'versi aktif mengubah sesi baru');
        $this->assertNotSame($json[0]['komponen'], $baru[0]['komponen'], 'komponen resolusi berubah');
        $this->assertSame($json[0]['rata_rata'], $baru[0]['rata_rata']);
        $this->assertSame($json, $this->hasil($idDb)[0], 'sesi lama tidak bergeser');
    }
}
