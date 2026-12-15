<?php

namespace App\Services\Studio\Workbook;

use App\Models\Equipment;
use App\Models\WorkbookMaster;
use App\Models\WorkbookMasterLembar;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\ProfilLembarTurunan;

/**
 * Profil untuk jenis alat yang HANYA ada sebagai workbook master di Studio
 * (`WorkbookMaster` ber-`kode_profil` dan `keluarga` null) — keputusan pemilik
 * 14 Des 2026: alat baru cukup dengan menjatuhkan master Excel-nya, tanpa kode.
 *
 * ## Yang dikerjakan
 *
 * Satu-satunya yang diturunkan dari workbook adalah BENTUK lembar kerja
 * ([bentukLembarKerja], dari sheet INPUT lewat [TemplatDariInput]) supaya jenis
 * itu muncul di `GET /worksheet-templates`. Ia selalu ditandai `sumber =
 * workbook` dan `perlu_dicek = true`: turunannya heuristik.
 *
 * ## Yang TIDAK dikerjakan
 *
 * Tidak ada perhitungan resmi baru. Turunan [ProfilGenerik], jadi sesi jenis ini
 * dihitung persis seperti alat tanpa profil: jalur CMC generik (`komponenBudget`
 * = null), rumus `gum-generik`, dan `instanceof ProfilGenerik` tetap benar —
 * lembar kerja server (`GET /calibrations/lembar-kerja`) menjawab 200 dengan lembar
 * turunan ini (`perlu_dicek = true`), bukan 422 "pakai form generik" (pengecualian
 * di `CalibrationController::lembarKerja`). Sesi tidak diblokir.
 *
 * Tidak masuk `CalibrationProfileRegistry::daftarProfil()`; dimasukkan dinamis
 * per organisasi oleh `PenyediaProfilWorkbook`, supaya sapuan 48 profil, indeks
 * ejaan, dan paket acuan tidak berubah.
 */
class ProfilWorkbook extends ProfilGenerik implements ProfilLembarTurunan
{
    /** @var array<int, array<string, mixed>> */
    private array $bentuk = [];

    public function __construct(
        private readonly string $kunciJenis,
        private readonly string $label,
        private readonly int $workbookId,
    ) {}

    public function kode(): string
    {
        return $this->kunciJenis;
    }

    public function namaAlatKemampuan(): string
    {
        return $this->label;
    }

    /** @return list<string> */
    public function aliasNama(): array
    {
        return [$this->kunciJenis];
    }

    public function workbookId(): int
    {
        return $this->workbookId;
    }

    /**
     * @return array<string, mixed>
     */
    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        return $this->bentuk[(int) $untukAdmin] ??= $this->susun($untukAdmin);
    }

    /** @return array<string, mixed> */
    private function susun(bool $untukAdmin): array
    {
        $turunan = $this->turunan();
        $dasar = [
            'kode_dokumen' => null,
            'judul' => $this->label,
            'satuan' => $turunan['satuan'] ?? null,
            'sumber' => 'workbook',
            'perlu_dicek' => true,
            'untuk' => $untukAdmin ? 'admin' : 'teknisi',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Lembar ini diturunkan otomatis dari workbook master dan BELUM diperiksa lab — '
                .'cek titik ukur dan jumlah pengulangan terhadap kertas sebelum dipakai.',
        ];

        if ($turunan === null) {
            return $dasar + ['jumlah_pengulangan' => null, 'bagian' => []];
        }

        $jumlah = count($turunan['kolom_pembacaan']);

        return $dasar + [
            'jumlah_pengulangan' => $jumlah,
            'asal_workbook' => [
                'workbook_id' => $this->workbookId,
                'baris' => [$turunan['baris_awal'], $turunan['baris_akhir']],
                'kolom_titik' => $turunan['kolom_titik'],
                'kolom_pembacaan' => $turunan['kolom_pembacaan'],
                'dipotong' => $turunan['dipotong'],
            ],
            'bagian' => [[
                'kode' => 'hasil_workbook',
                'judul' => 'Data kalibrasi',
                'halaman' => 1,
                'tabel' => [[
                    'grup' => 'hasil',
                    'tahap' => 'sesudah_adjustment',
                    'judul' => 'Data dari sheet INPUT workbook (perlu dicek)',
                    'satuan' => $turunan['satuan'],
                    'baris' => array_map(
                        static fn (float $titik): array => ['titik_ukur' => $titik, 'label' => null, 'satuan' => $turunan['satuan']],
                        $turunan['titik'],
                    ),
                    'pengulangan' => range(1, $jumlah),
                    'sumbu_pengulangan' => 'kolom',
                    'kolom' => [['kode' => 'pembacaan', 'label' => 'Pembacaan', 'satuan' => $turunan['satuan']]],
                ]],
            ]],
        ];
    }

    /** @return array<string, mixed>|null */
    private function turunan(): ?array
    {
        $daftar = WorkbookMasterLembar::query()
            ->where('workbook_master_id', $this->workbookId)
            ->orderBy('urutan')
            ->get(['id', 'nama']);

        foreach ($daftar as $baris) {
            if (TemplatDariInput::cocokNamaLembar((string) $baris->nama)) {
                $lembar = WorkbookMasterLembar::query()->find($baris->id);

                try {
                    return $lembar === null ? null : TemplatDariInput::turunkan($lembar->daftarSel());
                } catch (\JsonException) {
                    // Sel rusak: lembar kosong bertanda perlu_dicek, bukan 500.
                    return null;
                }
            }
        }

        return null;
    }

    public static function dari(WorkbookMaster $w): self
    {
        return new self((string) $w->kunci_jenis, (string) $w->nama, (int) $w->id);
    }
}
