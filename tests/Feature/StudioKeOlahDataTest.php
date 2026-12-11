<?php

namespace Tests\Feature;

use App\Models\PaketAcuanVersi;
use App\Models\Standard;
use App\Models\User;
use App\Support\JsonKanonik;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MasukSebagaiAkunStudio;
use Tests\Concerns\SesiDataAcuan;
use Tests\TestCase;

/**
 * 11 Des 2026 - bukti ujung ke ujung: apa yang diubah lewat API Studio sampai ke olah data Lab?
 *
 * Jalur: draf -> sunting sel -> ajukan -> simulasi -> aktifkan (token `studio`, dua super admin),
 * lalu sesi BARU disimpan lewat `POST /api/calibrations` (jalur resmi Lab). Sesi lama dan
 * `kalibrasi:hitung-ulang` pada sesi lama harus tetap v1.
 *
 * Angka harapan (hitung tangan, bukan keluaran kode): balok 19,0 mm v1 = 19,00011, v2 = 19,00211,
 * selisih tepat +0,00200 mm. Titik 25,0 = 6+19 mm (varian B), jadi `koreksi` titik itu naik
 * 0,00200 x (1 + alpha*dtheta) ~ 0,0020000 (faktor termal ~1e-5 relatif, di bawah toleransi).
 * Titik 31,0 = 14+17 mm tidak memakai balok 19 -> tidak berubah.
 */
class StudioKeOlahDataTest extends TestCase
{
    use MasukSebagaiAkunStudio, RefreshDatabase, SesiDataAcuan;

    private const ALASAN = 'Rekalibrasi balok ukur, sertifikat baru';

    private User $pemilik;

    private User $penyunting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanAcuan();
        $lab = $this->teknisi->organization;
        $this->pemilik = $this->akunLab($lab, User::ROLE_SUPER_ADMIN, 'pemilik@sidik.test');
        $this->penyunting = $this->akunLab($lab, User::ROLE_SUPER_ADMIN, 'penyunting@sidik.test');
    }

    private function buatDrafBalok19(float $nilai): PaketAcuanVersi
    {
        return $this->buatDrafSel('balok_ukur', '19.0', 'nilai_terkoreksi_mm', $nilai);
    }

    private function buatDrafSel(string $lembar, string $kunci, string $kolom, float $nilai): PaketAcuanVersi
    {
        $r = $this->studio($this->penyunting, 'POST', '/api/studio/data-acuan/paket/micrometer/draf', ['alasan' => self::ALASAN])->assertCreated();
        $v = PaketAcuanVersi::query()->findOrFail($r->json('data.versi_id'));
        $this->studio($this->penyunting, 'PUT', "/api/studio/data-acuan/versi/{$v->id}/sel", [
            'lembar' => $lembar, 'kunci_baris' => $kunci, 'kolom' => $kolom,
            'nilai' => $nilai, 'alasan' => self::ALASAN, 'base_isi_sha256' => JsonKanonik::sha256((string) $v->fresh()->isi),
            'konfirmasi_kolom' => true,
        ])->assertOk();

        return $v->fresh();
    }

    private function aktifkanLewatStudio(PaketAcuanVersi $v): void
    {
        $this->studio($this->penyunting, 'POST', "/api/studio/data-acuan/versi/{$v->id}/ajukan", ['alasan' => self::ALASAN])->assertOk();
        $sim = $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/simulasi")->assertCreated();
        $pengakuan = [];
        foreach ($sim->json('data.wajib_diakui') as $butir) {
            $pengakuan[$butir] = 'Dampak sudah ditinjau dan diterima pemilik.';
        }
        $this->studio($this->pemilik, 'POST', "/api/studio/data-acuan/versi/{$v->id}/aktifkan", [
            'berlaku_mulai' => now()->toDateString(), 'password' => 'sandi-akun-studio-1', 'pengakuan' => $pengakuan,
        ])->assertOk()->assertJsonPath('data.status', 'aktif');
    }

    private function hitungUlang(int $id): void
    {
        $this->artisan('kalibrasi:hitung-ulang', ['sesi' => [$id]])->assertSuccessful();
    }

    public function test_sunting_acuan_lewat_studio_mengubah_sesi_baru_dan_tidak_menyentuh_sesi_lama(): void
    {
        $payload = $this->payloadMicrometer(['tanggal_kalibrasi' => now()->toDateString()]);

        // Sesi A: disimpan SEBELUM perubahan (distempel v1). Baseline hitung-ulang penuh.
        $idA = $this->simpanSesi($payload);
        $aSimpan = $this->angkaSesi($idA); // dibulatkan kolom simpan; pembanding sesi baru yang juga lewat simpan
        $this->hitungUlang($idA);
        $a = $this->angkaSesi($idA); // presisi penuh; pembanding hitung-ulang
        $this->assertSame([$this->v1->id, $this->v1->id, $this->v1->id], $this->stempelSesi($idA));
        $balokV1 = $this->v1->isiTerurai()['balok_ukur']['19.0'];
        $this->assertEqualsWithDelta(19.00011, $balokV1, 1e-9);

        // Draf disunting tapi BELUM berlaku: sesi baru tetap v1 (draf tidak menghitung apa pun).
        $v2 = $this->buatDrafBalok19(19.00211);
        $idDraf = $this->simpanSesi($payload);
        $this->assertSame([$this->v1->id, $this->v1->id, $this->v1->id], $this->stempelSesi($idDraf));
        $this->assertSame($aSimpan[0]['koreksi'], $this->angkaSesi($idDraf)[0]['koreksi']);

        // Ajukan -> simulasi -> aktifkan lewat Studio.
        $this->aktifkanLewatStudio($v2);

        // Sesi B: payload identik, disimpan sesudah aktif -> v2, angka titik 25,0 bergeser +0,00200.
        $idB = $this->simpanSesi($payload);
        $b = $this->angkaSesi($idB);
        $this->assertSame([$v2->id, $v2->id, $v2->id], $this->stempelSesi($idB));
        $this->assertEqualsWithDelta(0.00200, (float) $b[0]['koreksi'] - (float) $aSimpan[0]['koreksi'], 2e-6, 'titik 25,0 (6+19 mm) bergeser sebesar selisih balok 19 mm');
        $this->assertNotSame($aSimpan[0]['koreksi'], $b[0]['koreksi']);
        // Titik 31,0 = 14+17 mm tidak memakai balok 19 mm.
        $this->assertSame($aSimpan[2]['koreksi'], $b[2]['koreksi']);

        // Sesi A: hasil tersimpan beku (v1) dan hitung-ulang memakai stempel v1, bukan v2 aktif.
        $this->assertSame([$this->v1->id, $this->v1->id, $this->v1->id], $this->stempelSesi($idA));
        $this->hitungUlang($idA);
        $this->assertSame($a, $this->angkaSesi($idA));
        $this->assertSame([$this->v1->id, $this->v1->id, $this->v1->id], $this->stempelSesi($idA));
    }

    /**
     * Baris CMC (pita 25-50 mm, `DATABASE!T6`) disunting lewat Studio: lantai U95 sesi BARU naik.
     *
     * Hitung tangan: pita B v1 = 0,87 um = 0,00087 mm. U95 sesi A = max(U_hitung, 0,00087); lantai v1 TIDAK mengikat
     * (U_hitung 0,00090467 mm > 0,00087), jadi angka A adalah hitungan murni. Pita B jadi 1,20 um = 0,00120 mm >
     * U_hitung, maka sesi B: U95 = max(U_hitung, 0,00120) = 0,00120 mm, selisih = 0,00120 - U_A tiap titik.
     * Koreksi/rata-rata tidak bergeser (CMC hanya melantai U). Sesi A tetap bernilai A sesudah hitung-ulang (stempel v1).
     */
    public function test_sunting_baris_cmc_lewat_studio_menaikkan_lantai_u95_sesi_baru_dan_tidak_menyentuh_sesi_lama(): void
    {
        $payload = $this->payloadMicrometer(['tanggal_kalibrasi' => now()->toDateString()]);
        $this->assertSame('B', $this->v1->isiTerurai()['cmc'][1]['kode']);
        $this->assertEqualsWithDelta(0.87, $this->v1->isiTerurai()['cmc'][1]['u95_um'], 1e-12, 'pita B v1 = DATABASE!T6');

        $idA = $this->simpanSesi($payload);
        $a = $this->angkaSesi($idA);
        $this->hitungUlang($idA);
        $aPenuh = $this->angkaSesi($idA);

        foreach ($a as $i => $t) {
            $u = (float) $t['ketidakpastian_diperluas'];
            $this->assertGreaterThan(0.00087, $u, "titik {$i}: lantai v1 tidak mengikat");
            $this->assertLessThan(0.00120, $u, "titik {$i}: prasyarat lantai baru mengikat");
        }

        $v2 = $this->buatDrafSel('pita_cmc', 'B', 'u95_um', 1.20);
        $this->aktifkanLewatStudio($v2);

        $idB = $this->simpanSesi($payload);
        $b = $this->angkaSesi($idB);
        $this->assertSame([$v2->id, $v2->id, $v2->id], $this->stempelSesi($idB));

        foreach ($b as $i => $t) {
            $this->assertEqualsWithDelta(0.00120, (float) $t['ketidakpastian_diperluas'], 1e-9, "titik {$i}: lantai baru 1,20 um = 0,00120 mm");
            $this->assertEqualsWithDelta(
                0.00120 - (float) $a[$i]['ketidakpastian_diperluas'],
                (float) $t['ketidakpastian_diperluas'] - (float) $a[$i]['ketidakpastian_diperluas'],
                1e-9,
            );
            $this->assertSame($a[$i]['koreksi'], $t['koreksi'], "titik {$i}: CMC tidak menggeser koreksi");
            $this->assertSame($a[$i]['rata_rata'], $t['rata_rata'], "titik {$i}: CMC tidak menggeser rata-rata");
        }

        $this->assertSame([$this->v1->id, $this->v1->id, $this->v1->id], $this->stempelSesi($idA));
        $this->hitungUlang($idA);
        $this->assertSame($aPenuh, $this->angkaSesi($idA), 'sesi lama utuh (hitung-ulang memakai stempel v1)');
        $this->assertSame([$this->v1->id, $this->v1->id, $this->v1->id], $this->stempelSesi($idA));
    }

    public function test_dengan_sumber_json_perubahan_studio_tidak_sampai_ke_hitungan(): void
    {
        $payload = $this->payloadMicrometer(['tanggal_kalibrasi' => now()->toDateString()]);
        $idA = $this->simpanSesi($payload);
        $a = $this->angkaSesi($idA);

        $v2 = $this->buatDrafBalok19(19.00211);
        $this->aktifkanLewatStudio($v2);

        config(['acuan.sumber' => 'json']);
        $idJ = $this->simpanSesi($payload);
        $this->assertSame([null, null, null], $this->stempelSesi($idJ));
        $this->assertSame($a[0]['koreksi'], $this->angkaSesi($idJ)[0]['koreksi'], 'sumber=json mengabaikan versi aktif v2');
    }

    public function test_sunting_standar_lewat_studio_tidak_mengubah_angka_hanya_identitas(): void
    {
        $payload = $this->payloadBerstandarUji();
        $idA = $this->simpanSesi($payload);
        $a = $this->angkaSesi($idA);

        $std = Standard::query()->findOrFail($payload['standard_id']);
        $this->studio($this->pemilik, 'PUT', "/api/studio/standards/{$std->id}", ['no_sertifikat' => 'UJI-STUDIO-001'])->assertOk();
        $this->assertSame('UJI-STUDIO-001', $std->fresh()->no_sertifikat);

        $idB = $this->simpanSesi($payload);
        $this->assertSame($a[0]['koreksi'], $this->angkaSesi($idB)[0]['koreksi']);
        $this->assertSame($a[0]['ketidakpastian_diperluas'], $this->angkaSesi($idB)[0]['ketidakpastian_diperluas']);
    }

    private function payloadBerstandarUji(): array
    {
        return $this->payloadMicrometer([
            'tanggal_kalibrasi' => now()->toDateString(),
            'standard_id' => Standard::query()->where('organization_id', $this->teknisi->organization_id)
                ->where('nama', 'Gauge Block Standard')->valueOrFail('id'),
        ]);
    }
}
