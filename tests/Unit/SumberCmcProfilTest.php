<?php

namespace Tests\Unit;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\SumberCmc;
use ReflectionClass;
use Tests\TestCase;

/**
 * Setiap profil registry WAJIB punya klasifikasi sumber lantai CMC, dan klasifikasinya
 * dicocokkan ke KODE profil — bukan dipercaya begitu saja. Tanpa ini Studio (Kemampuan CMC)
 * bisa mengizinkan sunting yang diam-diam tidak berpengaruh pada profil baru.
 */
class SumberCmcProfilTest extends TestCase
{
    /** @return list<CalibrationProfile> */
    private function semua(): array
    {
        return [...app(CalibrationProfileRegistry::class)->semua(), new ProfilGenerik];
    }

    /** Sumber PHP profil + semua induknya sampai (tanpa) kelas dasar. */
    private function kodeHirarki(CalibrationProfile $p): string
    {
        $src = '';
        for ($c = new ReflectionClass($p); $c && $c->getName() !== CalibrationProfile::class; $c = $c->getParentClass()) {
            $src .= file_get_contents((string) $c->getFileName());
        }

        return $src;
    }

    private function menimpaHitungPerGrup(CalibrationProfile $p): bool
    {
        for ($c = new ReflectionClass($p); $c && $c->getName() !== CalibrationProfile::class; $c = $c->getParentClass()) {
            if ($c->hasMethod('hitungPerGrup') && $c->getMethod('hitungPerGrup')->getDeclaringClass()->getName() === $c->getName()) {
                return true;
            }
        }

        return false;
    }

    public function test_setiap_profil_registry_terklasifikasi_dengan_nilai_sah(): void
    {
        $profil = $this->semua();
        $this->assertGreaterThanOrEqual(48, count($profil));

        foreach ($profil as $p) {
            $this->assertContains($p->sumberCmc(), SumberCmc::nilaiSah(), "Profil {$p->kode()} tidak terklasifikasi sah.");
        }
    }

    public function test_peta_tidak_memuat_kode_yatim(): void
    {
        $kode = array_map(fn (CalibrationProfile $p): string => $p->kode(), $this->semua());

        $this->assertSame([], array_values(array_diff(array_keys(SumberCmc::PETA), $kode)),
            'SumberCmc::PETA memuat kode profil yang tidak ada di registry.');
    }

    public function test_klasifikasi_cocok_dengan_kode_profil(): void
    {
        foreach ($this->semua() as $p) {
            $membacaDb = str_contains($this->kodeHirarki($p), 'ketidakpastian_terbaik');

            switch ($p->sumberCmc()) {
                case SumberCmc::KEMAMPUAN:
                    // Membaca baris DB sendiri, atau jatuh ke jalur generik GumCalculator (tanpa hitungPerGrup).
                    $this->assertTrue(
                        $membacaDb || ! $this->menimpaHitungPerGrup($p),
                        "{$p->kode()} ditandai 'kemampuan' tapi kodenya tidak membaca baris kemampuan.",
                    );
                    break;
                case SumberCmc::ACUAN:
                    $this->assertFalse($membacaDb, "{$p->kode()} ditandai 'acuan' tapi kodenya membaca ketidakpastian_terbaik DB.");
                    $this->assertNotNull($p->skemaAcuan(), "{$p->kode()} ditandai 'acuan' tapi tidak punya skema Data Acuan.");
                    $this->assertMatchesRegularExpression('/cmc/i', (string) json_encode($p->skemaAcuan()),
                        "{$p->kode()} ditandai 'acuan' tapi skema acuannya tidak memuat CMC.");
                    break;
                case SumberCmc::TIDAK_ADA:
                    $this->assertFalse($membacaDb, "{$p->kode()} ditandai 'tidak_ada' tapi kodenya membaca ketidakpastian_terbaik DB.");
                    break;
            }
        }
    }

    public function test_jumlah_per_sumber_terdokumentasi(): void
    {
        $hitung = array_count_values(array_map(fn (CalibrationProfile $p): string => $p->sumberCmc(), $this->semua()));

        $this->assertSame(36, $hitung[SumberCmc::KEMAMPUAN]);
        $this->assertSame(11, $hitung[SumberCmc::ACUAN]);
        $this->assertSame(2, $hitung[SumberCmc::TIDAK_ADA]);
    }

    public function test_profil_tak_terklasifikasi_gagal_keras(): void
    {
        $this->expectException(\LogicException::class);

        SumberCmc::untuk(new class extends ProfilGenerik
        {
            public function kode(): string
            {
                return 'profil_baru_belum_diklasifikasi';
            }
        });
    }
}
