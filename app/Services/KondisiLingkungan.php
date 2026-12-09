<?php

namespace App\Services;

use App\Models\CalibrationSession;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;

/**
 * Blok "PERHITUNGAN KONDISI LINGKUNGAN" di lembar olah data lab.
 *
 * Teknisi cuma nyatet dua angka per parameter — pembacaan thermohygro di AWAL
 * dan di AKHIR kerja. Sisanya dihitung:
 *
 *   Average          = (Awal + Akhir) / 2
 *   Δ                = |Akhir − Awal|          ← seberapa jauh ruangan bergeser
 *   Correction (C)   = dari sertifikat thermohygro (bukan dihitung di sini)
 *   Nilai terkoreksi = Average + C             ← ini yang dicetak di sertifikat
 *   U95% Sertifikat  = akar(U95%_stdTH² + Δ²)
 *
 * Rumus U95%-nya itu yang bikin pergeseran ruangan ikut kebawa: kalau suhu
 * bergerak 3 °C selama kalibrasi, ketidakpastian yang dilaporkan naik, bukan
 * pura-pura tetap. Angka ini dicocokin sama lembar olah data asli PT Sidik
 * (Master Olah Data_pH) dan hasilnya sama persis sampai belasan desimal —
 * lihat `PerhitunganTest`.
 */
class KondisiLingkungan
{
    /**
     * @return array{
     *     awal: float|null, akhir: float|null, average: float|null,
     *     indexed_value: float|null, correction: float|null, delta: float|null,
     *     u95_std_th: float|null, u95_sertifikat: float|null,
     *     nilai_terkoreksi: float|null, satuan: string,
     * }|null
     */
    public function hitung(CalibrationSession $sesi, string $parameter): ?array
    {
        [$awal, $akhir, $satuan] = match ($parameter) {
            'suhu' => [$sesi->suhu_awal, $sesi->suhu_akhir, '°C'],
            'kelembaban' => [$sesi->kelembaban_awal, $sesi->kelembaban_akhir, '%RH'],
            // Parameter ketiga, cuma dicatat alat yang pembacaannya kegeser
            // tekanan barometrik — sejauh ini Gas Detector. Alat lain nggak
            // ngisi kolomnya dan `hitung()` balik null buat mereka.
            'tekanan' => [$sesi->tekanan_awal, $sesi->tekanan_akhir, 'hPa'],
            default => [null, null, ''],
        };

        // P-23 (saklar `turbidimeter.rh_awal` = `akhir_dua_kali`): master Turbidimeter
        // `PERHITUNGAN!E15 = F15 = 'INPUT DATA'!$F$23` memakai RH AKHIR untuk awal DAN akhir,
        // jadi rata-rata = akhir dan delta = 0. Bawaan: kedua isian dipakai.
        if ($parameter === 'kelembaban' && $akhir !== null && $this->kodeProfil($sesi) === 'turbidimeter'
            && app(ParameterKeputusanMetode::class)->nilai('turbidimeter.rh_awal', $sesi->tanggal_kalibrasi) === 'akhir_dua_kali') {
            $awal = $akhir;
        }

        // Belum ada satu pun pembacaan → nggak ada yang bisa dihitung. Balikin
        // null, bukan nol: "belum diukur" beda dari "diukur, hasilnya nol".
        $terisi = array_values(array_filter([$awal, $akhir], fn ($n): bool => $n !== null));

        if ($terisi === []) {
            return null;
        }

        $average = array_sum($terisi) / count($terisi);
        // Δ cuma ada artinya kalau DUA-DUANYA keukur. Satu pembacaan doang
        // nggak bisa bilang ruangannya bergeser apa nggak.
        $delta = ($awal !== null && $akhir !== null) ? abs($akhir - $awal) : null;

        // Titik koreksi dipilih menurut RATA-RATA pembacaan, bukan titik
        // pertama yang kebetulan kesimpen. Lihat `Standard::parameterKondisi`.
        $sertifikat = $sesi->thermohygro?->parameterKondisi(
            $parameter,
            $average,
            $this->aturanTitik($sesi),
            $akhir,
        );
        $correction = $sertifikat['correction'] ?? null;
        $u95StdTh = $sertifikat['u95'] ?? null;

        // P-21 (saklar `refractometer.u95_rh_thermohygro` = `per_unit`): master Refractometer
        // `PERHITUNGAN!O15` = VLOOKUP per UNIT thermohygro (baris pertama unit), bukan per titik RH.
        if ($parameter === 'kelembaban' && $this->kodeProfil($sesi) === 'refractometer'
            && app(ParameterKeputusanMetode::class)->nilai('refractometer.u95_rh_thermohygro', $sesi->tanggal_kalibrasi) === 'per_unit') {
            $u95StdTh = $sesi->thermohygro?->u95BarisPertama($parameter) ?? $u95StdTh;
        }

        // PVF-1 (saklar `piston_pipette.u95_tekanan_env` = `kolom_kelembaban`): master Piston
        // Pipette `PERHITUNGAN!N18 = DATABASE!J32` membaca kolom U95 KELEMBABAN untuk baris
        // tekanan (salin-tempel dari `N16`); bawaan = kolom tekanan (`DATABASE!N32`).
        if ($parameter === 'tekanan' && $this->kodeProfil($sesi) === 'piston_pipette'
            && app(ParameterKeputusanMetode::class)->nilai('piston_pipette.u95_tekanan_env', $sesi->tanggal_kalibrasi) === 'kolom_kelembaban') {
            $u95StdTh = $sesi->thermohygro?->u95BarisPertama('kelembaban') ?? $u95StdTh;
        }

        return [
            'awal' => $awal,
            'akhir' => $akhir,
            'average' => $average,
            'indexed_value' => $sertifikat['indexed_value'] ?? null,
            'correction' => $correction,
            'delta' => $delta,
            'u95_std_th' => $u95StdTh,
            'u95_sertifikat' => $this->u95Sertifikat($u95StdTh, $delta),
            // Yang dicetak di "Env. Condition" sertifikat. Tanpa data koreksi
            // dari sertifikat thermohygro, yang dilaporkan pembacaan apa adanya.
            'nilai_terkoreksi' => $average + ($correction ?? 0.0),
            'satuan' => $satuan,
        ];
    }

    /**
     * Terapin hasil hitungan ke kolom yang dicetak di sertifikat. Dipanggil tiap
     * kali sesi disimpen, biar `suhu_ruang` & ketidakpastiannya nggak pernah
     * ketinggalan dari pembacaan awal/akhir yang baru diubah.
     */
    public function terapkan(CalibrationSession $sesi): void
    {
        $suhu = $this->hitung($sesi, 'suhu');
        $kelembaban = $this->hitung($sesi, 'kelembaban');
        $tekanan = $this->hitung($sesi, 'tekanan');

        $sesi->update(array_filter([
            'suhu_ruang' => $suhu['nilai_terkoreksi'] ?? null,
            'suhu_ketidakpastian' => $suhu['u95_sertifikat'] ?? null,
            'kelembaban' => $kelembaban['nilai_terkoreksi'] ?? null,
            'kelembaban_ketidakpastian' => $kelembaban['u95_sertifikat'] ?? null,
            'tekanan_udara' => $tekanan['nilai_terkoreksi'] ?? null,
            'tekanan_ketidakpastian' => $tekanan['u95_sertifikat'] ?? null,
        ], fn ($nilai): bool => $nilai !== null));
    }

    /**
     * Aturan pemilihan titik koreksi thermohygro. Bawaan (semua alat) = kolom
     * instrumen terdekat ke rata-rata. Gas Detector (B9A-4) dan Viscometer (V-7) punya saklar
     * `gas_detector.titik_koreksi_thermohygro` / `viscometer.titik_koreksi_thermohygro`: `master` = kolom standar
     * terdekat ke pembacaan akhir (suhu, RH), seperti `PERHITUNGAN!H19/H20`.
     */
    private function aturanTitik(CalibrationSession $sesi): string
    {
        $kunci = match ($this->kodeProfil($sesi)) {
            'gas_detector' => 'gas_detector.titik_koreksi_thermohygro',
            'viscometer' => 'viscometer.titik_koreksi_thermohygro',
            default => null,
        };

        if ($kunci === null) {
            return Standard::ATURAN_TITIK_INSTRUMEN_RATA2;
        }

        $pilihan = app(ParameterKeputusanMetode::class)->nilai($kunci, $sesi->tanggal_kalibrasi);

        return $pilihan === 'master' ? Standard::ATURAN_TITIK_STANDAR_AKHIR : Standard::ATURAN_TITIK_INSTRUMEN_RATA2;
    }

    private function kodeProfil(CalibrationSession $sesi): ?string
    {
        $alat = $sesi->equipment;

        return $alat === null ? null : app(CalibrationProfileRegistry::class)->untukAlat($alat)->kode();
    }

    /**
     * Ketidakpastian yang dilaporkan = ketidakpastian alat ukurnya sendiri,
     * digabung sama pergeseran ruangan selama kerja (akar jumlah kuadrat).
     */
    private function u95Sertifikat(?float $u95StdTh, ?float $delta): ?float
    {
        if ($u95StdTh === null) {
            return null;
        }

        return sqrt($u95StdTh ** 2 + ($delta ?? 0.0) ** 2);
    }
}
