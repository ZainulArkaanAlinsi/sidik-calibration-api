<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\LembarKerjaTemplate;

/**
 * Profil pH Meter — alat pertama, dan acuan bentuk buat semua alat lain.
 *
 * Lembar kerjanya SENGAJA didelegasikan ke `LembarKerjaTemplate` yang lama,
 * bukan disalin ke sini: bentuk pH itu udah kepakai di lapangan & dicover test
 * (`LembarKerjaTest`), jadi mindahin 440 baris cuma nambah risiko tanpa manfaat.
 * Profil yang butuh bentuk BEDA (Turbidimeter, dst) nulis bentuknya sendiri.
 *
 * Budget ketidakpastiannya (5 komponen) DIPINDAH ke sini dari
 * `GumCalculator::hitungDariBudgetPenuh()` yang lama — biar bentuk budget jadi
 * milik profil, dan `GumCalculator` cukup punya agregatornya yang generik.
 */
class PhMeterProfile extends CalibrationProfile
{
    /**
     * Nomor Instruksi Kerja alat ini — `DATABASE` baris 6 (pH Meter).
     *
     * Dicetak di kolom `Calibration Method` sertifikat lewat
     * [CalibrationProfile::kodeMetode]. Dinyatakan di sini, BUKAN dicocokkan
     * dari nama alat: cadangan pencocokan nama mencari "jenis pengukuran" di
     * dalam nama alat, dan meleset begitu pelanggan menamai alatnya di luar
     * kosakata master — yang terbit kolom kosong atau nomor tanpa revisi, di
     * dokumen terakreditasi.
     */
    public const KODE_METODE = 'SIDIK-IK-CAL-0506_Rev.6';

    /** Saklar P-6/J1: `kemampuan` (bawaan) | `constant` (master `IMTE-WQ-129`). */
    public const PARAMETER_U_TEMPERATURE = 'ph_meter.u_temperature';

    public function __construct(private readonly LembarKerjaTemplate $template = new LembarKerjaTemplate) {}

    public function kode(): string
    {
        return 'ph_meter';
    }

    /**
     * Saklar vonis pH Meter: `ph_meter.vonis_pass_fail`. Pilihan `tanpa_vonis`
     * mengosongkan toleransi titik, jadi hasilnya hanya Correction dan U95 seperti
     * workbook master. Bawaan `dengan_toleransi` = perilaku kode sebelum saklar.
     */
    protected function kunciParameterVonis(): ?string
    {
        return 'ph_meter.vonis_pass_fail';
    }

    public function namaAlatKemampuan(): string
    {
        return 'pH Meter';
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_PH;
    }

    public function besaran(): string
    {
        return 'ph';
    }

    /**
     * @return array<string, mixed>
     */
    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        return $this->tautkanStandarTitik($this->template->phMeter($untukAdmin, $equipment), $equipment);
    }

    /**
     * Tiga baris tabel hasil (4,00 / 7,00 / 10,01) sama tiga buffer tercetak di
     * `LembarKerjaTemplate::STANDARD_TERCETAK`. Urutannya emang sejajar, tapi
     * ditulis eksplisit — pasangan yang cuma "kebetulan sejajar" bakal diam-diam
     * ketuker begitu ada yang nyisipin satu baris.
     *
     * @return list<array{titik: float, standar: list<string>}>
     */
    public function standarPerTitik(): array
    {
        return [
            ['titik' => 4.00, 'standar' => ['pH Buffer Solution 4']],
            ['titik' => 7.00, 'standar' => ['pH Buffer Solution 7']],
            ['titik' => 10.01, 'standar' => ['pH Buffer Solution 10']],
        ];
    }

    /**
     * Budget 5 komponen gaya lampiran akreditasi pH (sheet `PERHITUNGAN U95%`
     * di workbook pH). Balik `null` kalau konstanta budgetnya belum lengkap —
     * `GumCalculator` bakal jatuh ke jalur CMC/generik, sama persis kayak dulu.
     *
     * @return list<array{sumber: string, keterangan: string, distribusi: string, u: float, ci: float, vi: float}>|null
     */
    public function komponenBudget(
        CalibrationCapability $kemampuan,
        Equipment $equipment,
        Standard $standard,
        float $titikUkur,
        float $typeA,
        int $n,
        ?float $suhuRuang = null,
        array $konteksTitik = [],
    ): ?array {
        if (! $kemampuan->punyaBudgetPenuh()) {
            return null;
        }

        $sqrt3 = sqrt(3);
        $kStandar = $standard->faktor_cakupan ?: 2.0;

        // P-6 / J1 (saklar `ph_meter.u_temperature`): `kemampuan` (bawaan) = UTemperature dari
        // kemampuan terseed (termometer Yokogawa U95 0,72); `constant` = termometer Constant
        // U95 0,5 seperti workbook `IMTE-WQ-129` (`PERHITUNGAN U95%!M13`).
        $putusanUTemp = app(ParameterKeputusanMetode::class)->putusan(self::PARAMETER_U_TEMPERATURE);
        $uTemperature = $putusanUTemp->nilai === 'constant' && isset($putusanUTemp->data['u_temperature'])
            ? (float) $putusanUTemp->data['u_temperature']
            : (float) $kemampuan->u_temperature;

        return [
            [
                'sumber' => 'ketidakpastian_standar',
                'keterangan' => sprintf(
                    'Sertifikat kalibrator %s (U=%s %s, k=%s)',
                    $standard->nama, $standard->ketidakpastian, $standard->satuan_ketidakpastian ?? '', $kStandar,
                ),
                'distribusi' => 'normal',
                'u' => ($standard->ketidakpastian ?? 0.0) / $kStandar,
                'ci' => 1.0,
                'vi' => 200,
            ],
            [
                'sumber' => 'resolusi_alat',
                'keterangan' => sprintf('Daya baca alat %s %s', $equipment->resolusi, $equipment->satuan ?? ''),
                'distribusi' => 'persegi',
                'u' => ((float) $equipment->resolusi / 2.0) / $sqrt3,
                'ci' => 1.0,
                'vi' => 1_000_000,
            ],
            [
                'sumber' => 'ketidakpastian_temperature',
                'keterangan' => sprintf(
                    'UTemperature %s °C (÷k=2), ci %s',
                    $uTemperature, $kemampuan->ci_suhu,
                ),
                'distribusi' => 'normal',
                'u' => $uTemperature / 2.0,
                'ci' => (float) $kemampuan->ci_suhu,
                'vi' => 200,
            ],
            [
                'sumber' => 'pengaruh_perbedaan_suhu',
                'keterangan' => sprintf(
                    'Pengaruh perbedaan suhu U=%s (÷√3), ci %s',
                    $kemampuan->u_perbedaan_suhu, $kemampuan->ci_perbedaan_suhu,
                ),
                'distribusi' => 'persegi',
                'u' => (float) $kemampuan->u_perbedaan_suhu / $sqrt3,
                'ci' => (float) $kemampuan->ci_perbedaan_suhu,
                'vi' => 50,
            ],
            [
                'sumber' => 'pengulangan_pembacaan',
                'keterangan' => sprintf('Pengulangan %d pembacaan (Type A)', $n),
                'distribusi' => 't-student',
                'u' => $typeA,
                'ci' => 1.0,
                'vi' => max($n - 1, 1),
            ],
        ];
    }

    /** Master pH: sel T format `0.0` → `21,0`. */
    public function desimalSuhuEnv(): ?int
    {
        return 1;
    }

    /** Master pH: sel %RH format `General` → `51,95` (nggak dipangkas). */
    public function desimalKelembabanEnv(): ?int
    {
        return null;
    }

    /**
     * U95 dicetak PER TITIK, bukan satu angka buat seluruh tabel.
     *
     * Permintaan pemilik lab (Pak Rohman, 3 Sep 2026) buat kelompok
     * `instrumen-analitik`. Diukur dulu sebelum disetel — U95 tiap titik di
     * sesi contoh: 0,023 / 0,021 / 0,031 pH.
     *
     * Di dua desimal cetaknya jadi 0,02 / 0,02 / 0,03 — titik ketiga hilang
     * kalau diringkas.
     *
     * Faktor cakupannya SENGAJA nggak ikut dikunci ([faktorCakupanTetap] tetap
     * `null`): `k` di sini lahir per titik juga, jadi judul kolom `k=2` bakal
     * jadi pernyataan yang salah. Yang tercetak `U95% (±)`, dan `k`-nya
     * dilaporkan lengkap di kalimat di bawah tabel — preseden Gas Detector.
     *
     * Sertifikat yang SUDAH terbit nggak ikut berubah sendiri: bentuk cetaknya
     * dibekukan ke `snapshot['u95_per_titik']` waktu terbit.
     */
    public function u95PerTitik(): bool
    {
        return true;
    }
}
