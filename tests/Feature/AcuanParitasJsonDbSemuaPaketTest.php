<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gerbang rollout `DATA_ACUAN_SUMBER=db`: untuk SEMUA paket yang punya skemaAcuan(),
 * isi yang dibaca `SumberAcuan::isi()` dari versi 1 hasil `acuan:impor-awal` sama
 * dengan isi yang dibacanya dari berkas JSON, daun demi daun, nilai DAN tipe
 * (float dibandingkan lewat teks round-trip `serialize_precision=-1` = bit-per-bit).
 * Paket tanpa versi berlaku jatuh ke berkas (bukan galat, bukan kosong).
 */
class AcuanParitasJsonDbSemuaPaketTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['acuan.sumber' => 'db']);
        SumberAcuan::lupakanCache();
    }

    /** Urutkan kunci objek (urutan kunci memang dikanonikkan), pertahankan urutan list. */
    private static function normal(mixed $x): mixed
    {
        if (! is_array($x)) {
            return $x;
        }

        $x = array_map(self::normal(...), $x);

        if (! array_is_list($x)) {
            ksort($x, SORT_STRING);
        }

        return $x;
    }

    private static function teks(mixed $x): string
    {
        $lama = ini_set('serialize_precision', '-1');

        try {
            return json_encode(self::normal($x), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        } finally {
            ini_set('serialize_precision', (string) $lama);
        }
    }

    public function test_semua_paket_isi_db_identik_dengan_berkas_dan_tanpa_versi_jatuh_ke_berkas(): void
    {
        $paket = app(CalibrationProfileRegistry::class)->paketAcuan();
        $this->assertGreaterThanOrEqual(25, count($paket));

        $sumber = app(SumberAcuan::class);

        // 1. Organisasi tanpa paket: dalam lingkup tak ada versi -> berkas, tidak galat, tidak kosong.
        foreach ($paket as $kode => $profil) {
            $berkas = $profil->skemaAcuan()['sumber_json'];
            $this->assertNull($sumber->versiDalamLingkup($kode));
            $this->assertNotSame([], $sumber->isi($kode, database_path('data/'.$berkas)), "{$kode}: fallback berkas kosong");
        }

        // 2. Impor awal lalu adu per paket.
        $organisasi = Organization::factory()->create();
        $this->artisan('acuan:impor-awal', ['--organisasi' => $organisasi->id])->assertSuccessful();

        $this->assertSame(count($paket), PaketAcuan::query()->count());

        $dibandingkan = 0;

        foreach ($paket as $kode => $profil) {
            $berkas = database_path('data/'.$profil->skemaAcuan()['sumber_json']);
            $lewatBerkas = $sumber->isi($kode, $berkas);

            $versi = PaketAcuanVersi::query()
                ->whereHas('paketAcuan', fn ($q) => $q->where('kode_profil', $kode))
                ->sole();

            $lewatDb = $sumber->denganVersi($versi, fn () => $sumber->isi($kode, $berkas));

            $this->assertSame(self::teks($lewatBerkas), self::teks($lewatDb), "paket {$kode}: isi DB beda dari berkas");
            $this->assertSame(
                self::teks(json_decode((string) file_get_contents($berkas), true, flags: JSON_THROW_ON_ERROR)),
                self::teks($lewatDb),
                "paket {$kode}: isi DB beda dari JSON mentah",
            );
            $dibandingkan++;
        }

        fwrite(STDERR, "\nPARITAS ISI: {$dibandingkan} paket identik\n");
        $this->assertSame(count($paket), $dibandingkan);
    }
}
