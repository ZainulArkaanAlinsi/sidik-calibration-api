<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationSession;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\VolumetricGlasswareCalculator as V;

/**
 * Keluarga **Fixed** (satu tanda) — workbook `Fixed_Volumetric_Glassware_2026`,
 * kertas `SIDIK-FM-CAL-0513_Rev.4` "Lembar Kerja Volumetrik Tunggal".
 *
 * Satu titik (nominal = kapasitas), budget per titik. Yang membedakannya dari
 * Graduated — ditiru apa adanya, pertanyaan lab no. 5, 9, 10:
 *
 *  - u timbang = resolusi neraca ÷ √3
 *  - u densitas air 5·10⁻⁵ g/mL
 *  - meniskus dari tabel diameter ISO 4787 lewat toleransi kelas
 *  - ci muai bertanda +
 *
 * U95 dicetak 4 desimal (contoh master: Pipet Volume 1 mL → 0,003 = CMC).
 */
abstract class FixedVolumetricGlasswareProfile extends VolumetricGlasswareProfile
{
    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0513_Rev.4';

    /** Saklar VF-1: `tetap_143` (bawaan) | `per_alat_rev7` (format sel salinan workbook Rev.7). */
    public const PARAMETER_FORMAT_CETAK = 'volumetrik_fixed.format_cetak';

    public function keluarga(): string
    {
        return V::KELUARGA_FIXED;
    }

    protected function kodeDokumen(): string
    {
        return self::KODE_DOKUMEN;
    }

    protected function judulLembar(): string
    {
        return 'Calibration Worksheet - One Mark Volumetric Glassware';
    }

    /** Kertas Fixed mencetak Resolution "-" — alat bertanda satu tidak punya skala. */
    protected function fieldKeluarga(string $kunci): array
    {
        return [];
    }

    public function desimalU95(): ?int
    {
        return 4;
    }

    /**
     * Format sel lembar `SERTIFIKAT` master Fixed (Studio id 143, K-50-15):
     * `E21` Nominal Value `0.0`, `N21` Actual Volume & `S21` Correction
     * `0.0000`, `Q22` U95 `0.0000`, `V23` k `0`. Berlaku untuk ketiga alat
     * keluarga ini (Labu Ukur, Pipet Volume, Picnometer). Hook desimal
     * (`desimalSertifikat` 4, [desimalU95] 4) sama dengan format ini, jadi
     * layar HP, peringatan angka cetak, dan sertifikat sepakat; format per
     * nominal salinan workbook Rev.7 per alat tidak dipakai lagi (K-50-15,
     * master menang). Hanya cetak; nilai snapshot tetap presisi penuh.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        // VF-1 (saklar `volumetrik_fixed.format_cetak`): `per_alat_rev7` = format sel
        // `SERTIFIKAT!E21/N21/S21/Q22/V23` salinan Rev.7 per alat (hanya cetak). Nominal yang
        // tidak punya sampel master jatuh ke format tetap.
        if (app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_FORMAT_CETAK, $sesi->tanggal_kalibrasi) === 'per_alat_rev7') {
            $rev7 = $this->formatPerAlatRev7($titikUkur);

            if ($rev7 !== null) {
                return $rev7;
            }
        }

        return ['standar' => '0.0', 'uut' => '0.0000', 'koreksi' => '0.0000', 'u95' => '0.0000', 'k' => '0'];
    }

    /**
     * Format sel master Rev.7 per alat; `null` = tidak ada sampel master (pakai format tetap).
     *
     * @return array<string, string>|null
     */
    protected function formatPerAlatRev7(float $titikUkur): ?array
    {
        return null;
    }

    /**
     * Alat bertanda satu: nominal = kapasitas (`SERTIFIKAT!E17 = INPUT DATA!E15`),
     * jadi kotak Capacity yang dibiarkan kosong tidak menahan sesi.
     */
    protected function kapasitasUntukCmc(array $blok, array $masukan): ?float
    {
        return $blok['kapasitas_ml'] ?? ($masukan[0]['nominal'] ?? null);
    }

    /**
     * K4 — `Veff` master membagi dengan baris TERAKHIR budget (`K43`), bukan
     * jumlahnya (`K44`). Yang terbit memakai jumlahnya; angka master ditulis
     * di sini supaya selisihnya terbaca tanpa membuka kode.
     */
    protected function catatanAudit(array $h, float $uHitung): array
    {
        $catatan = $this->catatanRev7($h);
        $veffMaster = $h['pembanding_master']['veff_dibagi_baris_akhir'] ?? null;

        if ($veffMaster === null) {
            return $catatan;
        }

        return [...$catatan, [
            'kode' => 'volumetric_veff_dibagi_jumlah',
            'pesan' => sprintf(
                'Derajat kebebasan efektif dihitung %.12g (Welch–Satterthwaite, penyebut = JUMLAH '
                .'(ui·ci)⁴/vi seluruh komponen). Workbook Fixed `PERHITUNGAN U95%%!K45` membagi dengan '
                .'`K43` — baris terakhir saja — sehingga menulis %.12g dan k-nya mendekati 1,96. '
                .'Kerusakan salin-tempel (docs/pertanyaan-lab-volumetric.md no. 1); dihitung benar, '
                .'k %.12g, U hitung %.12g mL — lebih besar dari angka master.',
                $h['agregat']['derajat_kebebasan_efektif'],
                $veffMaster,
                $h['agregat']['faktor_cakupan_k'],
                $uHitung,
            ),
            'nilai' => $veffMaster,
        ]];
    }

    /**
     * Catatan audit profil yang mengikuti workbook Rev.7 (`parameterRev7()`):
     * keterulangan yang tidak masuk budget, sakelar suhu densitas air
     * (butir D), dan — hanya sesi enam bacaan suhu — rentang suhu `O35` yang
     * melewatkan `M39`. Kosong untuk profil yang tidak memakai Rev.7.
     *
     * @param  array<string, mixed>  $h
     * @return list<array{kode: string, pesan: string, nilai: float|null}>
     */
    private function catatanRev7(array $h): array
    {
        $r = $h['pembanding_master']['rev7'] ?? null;

        if ($r === null) {
            return [];
        }

        $pakaiMaster = $r['suhu_densitas_air'] === V::SUHU_DENSITAS_AIR_MASTER;

        $catatan = [
            [
                'kode' => 'volumetric_rev7_keterulangan_tidak_masuk_budget',
                'pesan' => sprintf(
                    'Keterulangan (stdev V20 per ulangan ÷ √3 = %.12g mL, ν = 2) TIDAK masuk budget: workbook '
                    .'Rev.7 `PERHITUNGAN U95%%!I36:I42` hanya tujuh komponen. Kalau dimasukkan, U hitung %.12g mL. '
                    .'Ditiru sesuai keputusan pemilik 8 Okt 2026 (docs/pertanyaan-lab-volumetric.md no. 20).',
                    $r['u_keterulangan'],
                    $r['u95_dengan_keterulangan'],
                ),
                'nilai' => $r['u95_dengan_keterulangan'],
            ],
            [
                'kode' => 'volumetric_rev7_suhu_densitas_air',
                'pesan' => $pakaiMaster
                    ? sprintf(
                        'ρ air ulangan 1 & 2 dihitung pada 25,5 °C, meniru angka mati `PERHITUNGAN!H40`/`J40` '
                        .'workbook Rev.7 (hanya `L40` berumus) — keputusan pemilik 8 Okt 2026: angka ikut '
                        .'workbook, dengan peringatan bila suhu terukur menggeser angka cetak. Dari suhu '
                        .'terkoreksi tiap ulangan: V20 %.12g mL (selisih %.12g mL), U hitung %.12g mL. '
                        .'Pertanyaan lab no. 14.',
                        $r['v20_lain'], $r['v20_lain'] - $h['v20'], $r['u95_lain'],
                    )
                    : sprintf(
                        'ρ air tiap ulangan dihitung dari suhu terkoreksinya. Workbook Rev.7 `PERHITUNGAN!H40`/`J40` '
                        .'berisi angka mati 25,5 °C (hanya `L40` berumus); kalau ditiru: V20 %.12g mL (selisih '
                        .'%.12g mL), U hitung %.12g mL. Sakelar dipasang `ukur` (bawaan keputusan pemilik '
                        .'8 Okt 2026 adalah `master`); pertanyaan lab no. 14.',
                        $r['v20_lain'], $r['v20_lain'] - $h['v20'], $r['u95_lain'],
                    ),
                'nilai' => $r['v20_lain'],
            ],
        ];

        // Hanya sesi enam bacaan suhu (awal & akhir per ulangan): tiga bacaan
        // tidak punya `M39` yang terlewat, jadi catatan sesi tiga bacaan tetap.
        if (isset($r['rentang_suhu_dengan_m39'])) {
            $catatan[] = [
                'kode' => 'volumetric_rev7_rentang_suhu_o35_tanpa_m39',
                'pesan' => sprintf(
                    'Rentang suhu air u suhu = %.12g °C, meniru workbook Rev.7 `PERHITUNGAN U95%%!H21 = O35 − P35`: '
                    .'`PERHITUNGAN!O35 = MAX(H39:L39)` hanya lima bacaan terkoreksi pertama — bacaan AKHIR '
                    .'ulangan 3 (`M39`) tidak ikut — sedangkan `P35 = MIN(H39:M39)` keenamnya. U hitung yang '
                    .'dipakai %.12g mL; kalau `M39` ikut: rentang %.12g °C, U hitung %.12g mL. Ditiru sesuai '
                    .'keputusan pemilik 8 Okt 2026 (workbook lab acuan, kejanggalan ditiru lalu diangkat jadi '
                    .'pertanyaan lab — docs/pertanyaan-lab-volumetric.md no. 15), dengan peringatan bila angka '
                    .'cetak U95 bergeser, pola 25,5 °C (no. 14).',
                    $r['rentang_suhu_o35'], $h['agregat']['ketidakpastian_diperluas'],
                    $r['rentang_suhu_dengan_m39'], $r['u95_rentang_dengan_m39'],
                ),
                'nilai' => $r['u95_rentang_dengan_m39'],
            ];
        }

        return $catatan;
    }
}
