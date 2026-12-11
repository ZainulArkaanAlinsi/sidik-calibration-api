<?php

namespace Tests\Unit;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\Profiles\RefractometerProfile;
use Tests\TestCase;

/**
 * Keputusan pemilik 9 Des 2026: semua parameter metode disamakan dengan workbook master Excel, dicatat sebagai
 * penetapan registri (bukan mengubah `bawaan`) yang berlaku mulai 2026-12-10.
 *
 * Dibaca dari registri ASLI (tanpa penetapan uji): sesi bertanggal 2026-12-09 tetap bawaan kode, sesi bertanggal
 * 2026-12-10 memakai pilihan `setara_master = ya`.
 */
class PenetapanIkutMasterTest extends TestCase
{
    private const TANGGAL_KEPUTUSAN = '2026-12-09';

    private const BERLAKU = '2026-12-10';

    /**
     * Tidak ikut keputusan: pilihan master menirukan sel kosong (CMC) atau master sendiri bercabang dua (tanggal
     * terbit) sehingga tidak ada satu pilihan `ya`.
     *
     * @var list<string>
     */
    private const DILEWATI = [
        'sertifikat.tambah_hari.conductivity_meter',
        'sertifikat.tambah_hari.spectrophotometer',
        'sertifikat.tambah_hari.turbidimeter',
    ];

    /**
     * Master bercabang dua (kedua pilihan `sebagian`), pemilik memutuskan satu (9 Des 2026: polinomial 1413,0 pada 25 C).
     *
     * @var array<string, string>
     */
    private const DIPUTUSKAN_PEMILIK = [
        'conductivity.nilai_acuan_larutan_1412' => 'polinomial_suhu',
    ];

    /**
     * Penetapan pemilik SESUDAH paket 9 Des: pilihan master baru berlaku pada tanggal ini (bukan 10 Des), supaya sesi
     * bertanggal 10 Des yang sudah terbit tidak bergeser. Bawaan tetap sampai tanggal itu; sesudahnya pilihan master.
     * Timbangan gram revisi 29 Mei 2026 (B11-TB2): keputusan pemilik 11 Des 2026.
     *
     * @var array<string, string>
     */
    private const BERLAKU_SUSULAN = [
        'timbangan.revisi_gram_29mei' => '2026-12-11',
        'viscometer.nilai_larutan' => '2026-12-11',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        ParameterKeputusanMetode::lupakan();
    }

    protected function tearDown(): void
    {
        ParameterKeputusanMetode::lupakan();
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function registri(): array
    {
        return json_decode((string) file_get_contents(base_path(ParameterKeputusanMetode::BERKAS)), true, 512, JSON_THROW_ON_ERROR)['parameter'];
    }

    public function test_sesi_9_des_tetap_bawaan_dan_sesi_10_des_memakai_pilihan_master_untuk_seluruh_registri(): void
    {
        $gerbang = app(ParameterKeputusanMetode::class);
        $diputuskan = 0;

        foreach ($this->registri() as $p) {
            $master = array_values(array_filter($p['pilihan'], fn (array $o): bool => $o['setara_master'] === 'ya'));
            $kunci = $p['kunci'];

            // Bawaan tidak pernah diubah oleh keputusan ini (ph_meter tanggal terbit punya penetapan sendiri sejak 3 Des).
            if ($kunci !== 'sertifikat.tambah_hari.ph_meter') {
                $this->assertSame($p['bawaan'], $gerbang->putusan($kunci, '2026-12-09')->nilai, "{$kunci}: sesi 9 Des harus tetap bawaan");
                $this->assertTrue($gerbang->putusan($kunci, '2026-12-09')->bawaan, "{$kunci}: sesi 9 Des tanpa penetapan");
            }

            if (isset(self::BERLAKU_SUSULAN[$kunci])) {
                $this->assertSame($p['bawaan'], $gerbang->putusan($kunci, self::BERLAKU)->nilai, "{$kunci}: sesi 10 Des tetap bawaan");
                $this->assertSame($master[0]['kode'], $gerbang->putusan($kunci, self::BERLAKU_SUSULAN[$kunci])->nilai, "{$kunci}: pilihan master mulai tanggal susulan");
                $this->assertSame($master[0]['kode'], $gerbang->putusan($kunci, '2027-03-01')->nilai, "{$kunci}: tetap master sesudahnya");

                continue;
            }

            if (in_array($kunci, self::DILEWATI, true) || $master === []) {
                $this->assertSame(self::DIPUTUSKAN_PEMILIK[$kunci] ?? $p['bawaan'], $gerbang->putusan($kunci, self::BERLAKU)->nilai, "{$kunci}: dilewati, tidak berubah (kecuali diputuskan pemilik)");

                continue;
            }

            $this->assertSame($master[0]['kode'], $gerbang->putusan($kunci, self::BERLAKU)->nilai, "{$kunci}: sesi 10 Des harus pilihan master");
            $this->assertSame($master[0]['kode'], $gerbang->putusan($kunci, '2027-03-01')->nilai, "{$kunci}: tetap master sesudahnya");

            $keputusan = array_values(array_filter($p['penetapan'], fn (array $e): bool => $e['tanggal_keputusan'] === self::TANGGAL_KEPUTUSAN));

            if ($p['bawaan'] !== $master[0]['kode'] && $kunci !== 'sertifikat.tambah_hari.ph_meter') {
                $this->assertCount(1, $keputusan, "{$kunci}: satu penetapan keputusan 9 Des");
                $this->assertSame(self::BERLAKU, $keputusan[0]['berlaku_mulai']);
                // Dicatat jujur pada hari penetapan masuk registri (9 Des untuk batch #363, 10 Des untuk susulan paritas 48), tidak dimundurkan.
                $this->assertGreaterThanOrEqual(self::TANGGAL_KEPUTUSAN, $keputusan[0]['dicatat_pada']);
                $this->assertLessThanOrEqual(self::BERLAKU, $keputusan[0]['dicatat_pada']);
                $this->assertSame('Zainul Arkaan (Pemilik PT SIDIK)', $keputusan[0]['diputuskan_oleh']);
                // Rujukan boleh memuat tambahan (catatan paritas) sesudah bukti pilihan master.
                $this->assertStringStartsWith($master[0]['bukti'], $keputusan[0]['rujukan']);
                $diputuskan++;
            }
        }

        $this->assertSame(66, $diputuskan, 'jumlah penetapan keputusan 9 Des 2026 (63 batch #363 + 3 susulan paritas 48: flowmeter x2, jangka sorong)');
    }

    public function test_jejak_sesi_menyebut_bawaan_sebelum_dan_penetapan_sesudah_berlaku_mulai(): void
    {
        $gerbang = app(ParameterKeputusanMetode::class);

        $lama = $gerbang->untukTanggal('2026-12-09', fn (): array => $gerbang->barisJejakProfil('refractometer'));
        $baru = $gerbang->untukTanggal(self::BERLAKU, fn (): array => $gerbang->barisJejakProfil('refractometer'));

        $deviasiLama = collect($lama)->firstWhere('parameter', 'refractometer.sumber_deviasi_suhu');
        $deviasiBaru = collect($baru)->firstWhere('parameter', 'refractometer.sumber_deviasi_suhu');

        $this->assertSame('suhu_ruang', $deviasiLama['pilihan']);
        $this->assertSame(0, $deviasiLama['penetapan']);
        $this->assertSame('menunggu_tm', $deviasiLama['status'], 'jejak sesi lama tidak bergeser oleh penetapan yang belum berlaku');
        $this->assertStringContainsString('menunggu TM', $deviasiLama['keterangan']);

        $this->assertSame('baris_tetap_21c', $deviasiBaru['pilihan']);
        $this->assertSame(1, $deviasiBaru['penetapan']);
        $this->assertSame(self::BERLAKU, $deviasiBaru['berlaku_mulai']);
        $this->assertSame('diputuskan', $deviasiBaru['status']);
    }

    public function test_angka_refractometer_pada_suhu_ruang_23_c_bergeser_ke_sel_tetap_master_mulai_10_des(): void
    {
        $profil = new RefractometerProfile;
        $gerbang = app(ParameterKeputusanMetode::class);

        $hitung = function (float $suhuRuang) use ($profil): array {
            $kem = new CalibrationCapability(['nama_alat' => 'Refractometer', 'ketidakpastian_terbaik' => 6.2e-05, 'u_temperature' => sqrt((0.07 / 2) ** 2 + (0.036 / 2) ** 2)]);
            $alat = new Equipment(['satuan' => 'n20D', 'resolusi' => null]);
            $std = new Standard(['nama' => 'Refractometer Std Solution 1.33659 n20D', 'ketidakpastian' => 2.6e-05, 'faktor_cakupan' => 2]);

            return array_column($profil->komponenBudget($kem, $alat, $std, 1.33659, 0.0, 5, $suhuRuang), null, 'sumber')['perbedaan_suhu'];
        };

        $lama23 = $gerbang->untukTanggal('2026-12-09', fn (): array => $hitung(23.0));
        $lama21 = $gerbang->untukTanggal('2026-12-09', fn (): array => $hitung(21.0));
        $baru23 = $gerbang->untukTanggal(self::BERLAKU, fn (): array => $hitung(23.0));

        $this->assertNotEquals($lama21['u'], $lama23['u'], 'bawaan membaca suhu ruang sesi');
        $this->assertEquals($lama21['u'], $baru23['u'], 'master: sel tetap 21,0 C, suhu ruang tidak dibaca');
    }

    public function test_pilihan_master_tiga_alat_contoh_berlaku_mulai_10_des(): void
    {
        $gerbang = app(ParameterKeputusanMetode::class);

        $contoh = [
            'refractometer.sumber_deviasi_suhu' => ['suhu_ruang', 'baris_tetap_21c'],
            'height_gauge.pembagi_umur_drift' => ['hari_365', 'master_12'],
            'viscometer.k_pendekatan_t' => ['tetap_2', 'pendekatan_t_master'],
        ];

        foreach ($contoh as $kunci => [$sebelum, $sesudah]) {
            $this->assertSame($sebelum, $gerbang->nilai($kunci, '2026-12-09'), $kunci);
            $this->assertSame($sesudah, $gerbang->nilai($kunci, '2026-12-10'), $kunci);
        }
    }
}
