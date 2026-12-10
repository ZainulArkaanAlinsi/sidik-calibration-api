<?php

namespace Tests\Unit;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\JangkaSorongCalculator;
use App\Services\Calibration\TabelStandarJangkaSorong;
use DateTimeImmutable;
use Tests\TestCase;

/**
 * P-13 (paritas 48 profil, 10 Des 2026): lantai CMC Jangka Sorong jadi saklar `jangka_sorong.lantai_cmc`.
 *
 * Master tidak menyambungkan lantai (`U!AA20`, `AA39`, `AA59` kosong, `AA21 = MAX(AA19:AA20)/T23`); penetapan
 * pemilik 9 Des 2026 = `master` untuk sesi >= 2026-12-10, sesi lama tetap `pita_akreditasi`.
 *
 * Sampel master (`database/data/sesi-master-jangka-sorong.json`) punya U 0,019 sampai 0,033 mm, di atas CMC 0,015,
 * jadi lantai aslinya tidak mengikat. Supaya yang diuji MEKANISMENYA (bukan kebetulan angka), pita CMC diganti
 * tabel uji yang CMC-nya 0,5 mm (jauh di atas U): lantai yang terpasang mengangkat U95 ke 0,5, saklar `master`
 * membiarkan U95 = U.
 */
class JangkaSorongLantaiCmcSaklarTest extends TestCase
{
    public const CMC_UJI = 0.5;

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return array{array<string, list<array<string, mixed>>>, array<string, mixed>} */
    private function masukan(): array
    {
        $f = json_decode((string) file_get_contents(database_path('data/sesi-master-jangka-sorong.json')), true);
        $titik = [];

        foreach (['outside' => 0, 'inside' => 100, 'depth' => 200] as $grup => $awal) {
            $titik[$grup] = array_map(static fn (array $t): array => [
                'titik_ke' => $awal + (int) $t['urutan'],
                'nominal' => $t['nominal_mm'],
                'pembacaan' => $t['pembacaan_mm'],
            ], $f[$grup]);
        }

        $m = $f['_sesi'];

        return [$titik, [
            'kapasitas_mm' => 150.0,
            'resolusi_mm' => (float) $m['resolusi_mm'],
            'tanggal_kalibrasi' => new DateTimeImmutable($f['_acuan_master']['now_master']),
            'pra_evaluasi_outside' => $f['pra_evaluasi_outside_mm'],
            'pra_evaluasi_inside' => $f['pra_evaluasi_inside_mm'],
            'suhu_ruang_rata_c' => ($m['suhu_awal'] + $m['suhu_akhir']) / 2,
            'kesejajaran' => [],
        ]];
    }

    /** @return array<string, mixed> */
    private function hitung(string $tanggal): array
    {
        [$titik, $konteks] = $this->masukan();
        $kalk = new JangkaSorongCalculator;

        // Pita CMC uji: 0,5 mm untuk kapasitas <= 300 mm (U sampel jauh di bawahnya).
        $tabel = new class extends TabelStandarJangkaSorong
        {
            public function pitaCmc(float $kapasitasMm): ?array
            {
                return $kapasitasMm > 0.0 && $kapasitasMm <= 300.0
                    ? ['label' => 'CMC uji', 'kapasitas_maks_mm' => 300.0, 'u95_mm' => JangkaSorongLantaiCmcSaklarTest::CMC_UJI]
                    : null;
            }
        };
        (new \ReflectionProperty($kalk, 'tabel'))->setValue($kalk, $tabel);

        return app(ParameterKeputusanMetode::class)->untukTanggal($tanggal, fn (): array => $kalk->hitungSesi($titik, $konteks));
    }

    public function test_sesi_lama_tetap_memasang_lantai_cmc(): void
    {
        $hasil = $this->hitung('2026-12-09');

        foreach ($hasil['grup'] as $grup => $g) {
            $this->assertLessThan(self::CMC_UJI, $g['ketidakpastian_diperluas'], "{$grup}: U di bawah CMC uji");
            $this->assertSame(self::CMC_UJI, $g['u95_sertifikat'], "{$grup}: sesi 9 Des: U95 = lantai CMC");
        }
    }

    public function test_sesi_10_des_ikut_master_tanpa_lantai(): void
    {
        $hasil = $this->hitung('2026-12-10');

        foreach ($hasil['grup'] as $grup => $g) {
            $this->assertSame($g['ketidakpastian_diperluas'], $g['u95_sertifikat'], "{$grup}: sesi 10 Des: U95 = U (tanpa lantai, = master AA21)");
            $this->assertLessThan(self::CMC_UJI, $g['u95_sertifikat']);
        }

        // Pita tetap dilaporkan (jejak audit `perbandingan_cmc` tidak hilang).
        $this->assertSame(self::CMC_UJI, $hasil['pita_cmc']['u95_mm']);
    }

    public function test_tm_bisa_mengembalikan_lantai_lewat_penetapan(): void
    {
        $isi = json_decode((string) file_get_contents(base_path(ParameterKeputusanMetode::BERKAS)), true, 512, JSON_THROW_ON_ERROR);

        foreach ($isi['parameter'] as &$p) {
            if ($p['kunci'] === 'jangka_sorong.lantai_cmc') {
                $p['penetapan'][] = [
                    'nomor' => 2, 'berlaku_mulai' => '2026-12-11', 'dicatat_pada' => '2026-12-10', 'tanggal_keputusan' => '2026-12-10',
                    'nilai' => 'pita_akreditasi', 'diputuskan_oleh' => 'Manajer Teknis (uji, bukan keputusan nyata)',
                    'alasan' => 'simulasi: lantai dikembalikan demi lingkup akreditasi', 'rujukan' => 'tes otomatis, bukan lembar centang',
                ];
            }
        }

        unset($p);
        ParameterKeputusanMetode::pakai($isi);

        foreach ($this->hitung('2026-12-11')['grup'] as $grup => $g) {
            $this->assertSame(self::CMC_UJI, $g['u95_sertifikat'], "{$grup}: lantai kembali setelah TM membalik saklar");
        }
    }
}
