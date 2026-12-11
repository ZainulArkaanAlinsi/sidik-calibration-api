<?php

namespace Tests\Feature\Paritas;

use App\Models\Equipment;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\Profiles\TimerStopwatchProfile;
use App\Services\Calibration\WaktuCalculator;
use App\Support\WaktuMentah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MenegakkanParitas;
use Tests\Support\PenetapanParameterUji;
use Tests\TestCase;

/**
 * Timer/Stopwatch persis master di lapis profil (`hitungPerGrup`, jalur yang sama dengan pratinjau, simpan, dan hitung
 * ulang): U95 tercetak titik 2-5 = `SERTIFIKAT!X19`, uc/v_eff `#REF!` tanpa angka, penanda `galat_excel` di jejak.
 * Perhitungan per titik diuji di `ParitasTimerStopwatchTest`.
 */
#[Group('paritas')]
class ParitasTimerStopwatchPersisMasterTest extends TestCase
{
    use MenegakkanParitas;
    use PenetapanParameterUji;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function wb(): array
    {
        return self::fixtureParitas('timer-stopwatch')['workbook'];
    }

    /** @return list<array<string, mixed>> */
    private static function titikBerisi(): array
    {
        return array_values(array_filter(self::wb()['titik'], static fn (array $t): bool => ! $t['titik_hantu']));
    }

    /**
     * Cetak titik 2-5 persis master (lewat profil): `SERTIFIKAT!X19` satu kotak = U95 Set Point 1 (`AC20`),
     * `k` `V29` = Set Point 1; baris jejak memuat penanda `galat_excel` dan komponen pengulangan `#REF!`.
     */
    public function test_titik_2_sampai_5_cetak_u95_set_point_1_dan_jejak_memuat_galat(): void
    {
        $this->pakaiPenetapan(WaktuCalculator::PARAMETER_TITIK_RUSAK, 'persis_master', '2000-01-01');
        $alat = Equipment::factory()->create(['satuan' => 's', 'resolusi' => self::nilai(self::wb()['budget_set_point_1']['resolusi_uut_detik'])]);

        $titik = array_map(static fn (array $t): array => [
            'titik_ke' => $t['titik_ke'],
            'titik_ukur' => self::nilai($t['set_point_menit']) * 60,
            'pembacaan' => [],
            'standard' => null,
            'konteks' => [WaktuMentah::PERAN_STANDAR => $t['standar_ms'], WaktuMentah::PERAN_UUT => $t['uut_ms']],
        ], self::titikBerisi());

        $hasil = app(ParameterKeputusanMetode::class)->untukTanggal('2026-12-11', fn (): array => (new TimerStopwatchProfile)->hitungPerGrup($titik, $alat));
        $this->assertSame([], $hasil['belum_dihitung']);
        $this->assertCount(5, $hasil['hitungan']);

        // Tanpa baris kemampuan (CMC) di DB uji, U95 Set Point 1 = U hitung budget Set Point 1 (sudah dibuktikan = AC18
        // di ParitasTimerStopwatchTest). Yang diuji di sini: SEMUA titik mencetak U95 Set Point 1 (`SERTIFIKAT!X19 = AC20`).
        $u95SetPoint1 = (float) collect($hasil['hitungan'])->firstWhere('titik_ke', 1)['ketidakpastian_diperluas'];
        foreach ($hasil['hitungan'] as $baris) {
            $ke = $baris['titik_ke'];
            $this->assertSame($u95SetPoint1, (float) $baris['ketidakpastian_diperluas'], "titik {$ke} U95 tercetak = Set Point 1 (X19)");

            if ($ke === 1) {
                $this->assertNotNull($baris['ketidakpastian_gabungan']);
                $this->assertNotNull($baris['faktor_cakupan_k']);

                continue;
            }

            $this->assertNull($baris['ketidakpastian_gabungan'], "titik {$ke}: uc `#REF!` tanpa angka");
            $this->assertNull($baris['derajat_kebebasan_efektif']);
            $komp = collect($baris['type_b_components'])->keyBy('sumber');
            $this->assertSame('#REF!', $komp['galat_excel']['galat'], "titik {$ke} penanda tampak di jejak");
            $this->assertSame('#REF!', $komp['pengulangan_pembacaan']['galat']);
            $this->assertNull($komp['pengulangan_pembacaan']['u_baku']);
        }
    }
}
