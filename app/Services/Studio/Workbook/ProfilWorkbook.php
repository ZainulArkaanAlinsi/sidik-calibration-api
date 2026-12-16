<?php

namespace App\Services\Studio\Workbook;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\WorkbookMaster;
use App\Models\WorkbookMasterLembar;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\ProfilLembarTurunan;
use App\Services\GumCalculator;
use App\Services\LembarHitung\GagalLembar;
use App\Services\LembarHitung\HitungLembarWorkbook;
use App\Services\LembarHitung\LembarResmi;
use App\Services\LembarHitung\PengikatWorkbook;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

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
 * ## Perhitungan
 *
 * Bawaan: turunan [ProfilGenerik], jadi sesi jenis ini dihitung persis seperti alat
 * tanpa profil (lihat di bawah). SETELAH jenis ini lolos gerbang paritas Lembar
 * Hitung (`GerbangLembarWorkbook`, nilai Excel tersimpan di master) dan versi rumus
 * `wb-…` aktif pada tanggal sesi, [hitungPerGrup] memakai rumus workbook itu
 * sendiri lewat `LembarResmi`/`HitungLembarWorkbook`. Tanpa versi berlaku
 * (gerbang gagal, sesi sebelum tanggal mulai) jalurnya tetap yang di bawah.
 *
 * Jalur bawaan: jalur CMC generik (`komponenBudget`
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
        private readonly ?int $organisasiId = null,
        private bool $paksaLembar = false,
    ) {}

    /** Formula yang SUDAH ada selamanya ada (tidak pernah dihapus), jadi jawaban `true` boleh diingat. */
    private bool $adaFormulaLembar = false;

    /** Kode formula Lembar Hitung jenis ini — stabil, ≤ 64 karakter, terpisah dari `gum-generik`. */
    public function kodeFormulaLembar(): string
    {
        return 'wb-'.substr(hash('sha256', $this->kunciJenis), 0, 20);
    }

    /**
     * Sebelum jenis ini punya Lembar Hitung (formulanya belum lahir), stempel
     * sesinya tetap `gum-generik` seperti dulu; sesudahnya `wb-…`.
     */
    public function kodeFormula(): string
    {
        if ($this->paksaLembar || $this->adaFormulaLembar) {
            return $this->kodeFormulaLembar();
        }

        if ($this->organisasiId !== null && Formula::query()
            ->where('organization_id', $this->organisasiId)
            ->where('kode', $this->kodeFormulaLembar())
            ->exists()) {
            $this->adaFormulaLembar = true;

            return $this->kodeFormulaLembar();
        }

        return parent::kodeFormula();
    }

    /** Salinan yang SELALU memakai kode formula Lembar Hitung (untuk membuat formulanya saat aktivasi). */
    public function untukLembar(): self
    {
        $salinan = clone $this;
        $salinan->paksaLembar = true;

        return $salinan;
    }

    public function organisasiId(): ?int
    {
        return $this->organisasiId;
    }

    public function kunciJenis(): string
    {
        return $this->kunciJenis;
    }

    /**
     * Hitung per kelompok HANYA bila Lembar Hitung jenis ini berlaku pada
     * tanggal sesi; selain itu `null` = jalur per-titik `gum-generik` seperti
     * sebelumnya (sesi lama dan sesi tanpa lembar tidak berubah).
     *
     * Satu pintu untuk simpan, pratinjau, `CalibrationValidator`, dan
     * `kalibrasi:hitung-ulang`. Lembar gagal = titik TIDAK dihitung dengan
     * alasan terbaca, tidak pernah jatuh diam-diam ke angka generik.
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return null;
        }

        $konteks = [];

        foreach ($titik as $t) {
            if (isset($t['konteks']['tanggal_kalibrasi'])) {
                $konteks = $t['konteks'];

                break;
            }
        }

        $tanggal = isset($konteks['tanggal_kalibrasi']) ? Carbon::parse($konteks['tanggal_kalibrasi']) : Carbon::now();
        $versi = app(LembarResmi::class)->versi($equipment, $tanggal, $this);

        if ($versi === null) {
            return null;
        }

        $tolak = static fn (string $alasan): array => [
            'hitungan' => [],
            'belum_dihitung' => array_map(static fn (array $t): array => [
                'titik_ke' => (int) $t['titik_ke'],
                'alasan' => 'Lembar Hitung gagal: '.$alasan,
            ], $titik),
        ];

        try {
            $pengikat = $versi->ekspresi['pengikat'] ?? null;

            if (! is_array($pengikat) || PengikatWorkbook::sidik($pengikat) !== ($versi->ekspresi['pengikat_sha256'] ?? null)) {
                throw new GagalLembar('pengikat_berubah', 'Pengikat sel versi rumus ini rusak atau berubah. Aktifkan versi baru.');
            }

            $wb = WorkbookMaster::query()
                ->where('organization_id', $equipment->organization_id)
                ->whereKey((int) ($versi->ekspresi['workbook']['id'] ?? 0))
                ->first();

            if ($wb === null || $wb->sha256 !== ($versi->ekspresi['workbook']['sha256'] ?? null)) {
                throw new GagalLembar('workbook_berubah', 'Workbook master yang disahkan di versi rumus ini tidak ada atau berbeda. Aktifkan versi baru.');
            }

            $lembar = app(HitungLembarWorkbook::class)->hitung(
                $wb,
                $pengikat,
                array_map(static fn (array $t): array => [
                    'titik_ke' => (int) $t['titik_ke'],
                    'titik_ukur' => (float) $t['titik_ukur'],
                    'pembacaan' => array_map('floatval', array_values($t['pembacaan'])),
                ], $titik),
                $tanggal,
                app()->runningInConsole() ? 600.0 : 50.0,
            );
        } catch (GagalLembar $e) {
            return $tolak($e->getMessage());
        }

        $adaSertifikat = SertifikatDariMaster::adaLembar((int) $wb->id);
        $hitungan = [];
        $belumDihitung = [];
        $sekarang = Carbon::now();

        foreach ($titik as $t) {
            $ke = (int) $t['titik_ke'];
            $l = $lembar['titik'][$ke] ?? ['galat' => 'Lembar tidak menghitung titik ini.'];

            if ($l['galat'] !== null) {
                $belumDihitung[] = ['titik_ke' => $ke, 'alasan' => 'Lembar Hitung: sel hasil tidak bisa dihitung — '.$l['galat']];

                continue;
            }

            $n = count($t['pembacaan']);
            $u95 = (float) $l['u95'];
            // Persis master: k dan u gabungan hanya ada bila kolomnya ada; tidak dikarang (U/2, k=2).
            $k = $l['k'] ?? null;
            $uc = $l['uc'] ?? null;
            $sd = $l['standar_deviasi'] ?? null;
            $catatan = [];

            if ($k === null) {
                $catatan[] = 'k tidak ada di master (dikosongkan)';
            }

            if ($uc === null) {
                $catatan[] = 'u gabungan tidak ada di master (dikosongkan)';
            }

            $catatan[] = $adaSertifikat
                ? 'sertifikat mengikuti sheet SERTIFIKAT master'
                : 'master tanpa sheet SERTIFIKAT: sertifikat memakai tata letak generik';

            // Type A/B bukan budget master: turunan informatif, hanya bila u gabungan dan simpangan baku ada.
            $typeA = null;
            $typeB = null;

            if ($uc !== null && $sd !== null && $n > 0) {
                $typeA = $sd / sqrt($n);
                $catatan[] = 'type A = s/√n (turunan, bukan budget master)';

                if ($uc >= $typeA) {
                    $typeB = sqrt($uc ** 2 - $typeA ** 2);
                    $catatan[] = 'type B = √(uc² − type A²) (turunan, bukan budget master)';
                } else {
                    $catatan[] = 'type B tidak dihitung: u gabungan master lebih kecil dari type A turunan';
                }
            } else {
                $catatan[] = 'type A/B tidak ada di master dan tidak diturunkan (butuh u gabungan dan simpangan baku)';
            }

            if (isset($l['error'])) {
                $error = $l['error'];
                $catatan[] = 'error dari kolom error master';
            } else {
                $error = -$l['koreksi'];
                $catatan[] = 'ASUMSI: master tidak punya kolom error, error = −koreksi';
            }

            $gum = $this->pengawas($t, $equipment, $konteks);
            $beda = $gum !== null && abs($gum['ketidakpastian_diperluas'] - $u95) > 1e-6 * max(1.0, abs($u95));
            $toleransi = $gum['toleransi'] ?? null;

            $hitungan[] = [
                'standard_id' => ($t['standard'] ?? null)?->id,
                'titik_ke' => $ke,
                'titik_ukur' => (float) $t['titik_ukur'],
                'rata_rata' => $l['rata_rata'],
                'error' => $error,
                'koreksi' => $l['koreksi'],
                'standar_deviasi' => $sd,
                'jumlah_pengulangan' => $n,
                'type_a' => $typeA,
                'type_b_components' => [[
                    'sumber' => LembarResmi::MESIN,
                    'keterangan' => sprintf(
                        'Dihitung Lembar Hitung versi %d (workbook %s, sha %s). U95 lembar %s, GumCalculator %s. Catatan: %s.',
                        (int) $versi->nomor_versi,
                        $lembar['workbook']['nama'],
                        substr($lembar['workbook']['sha256'], 0, 12),
                        $u95,
                        $gum === null ? 'tidak tersedia' : $gum['ketidakpastian_diperluas'],
                        implode('; ', $catatan),
                    ),
                    'catatan' => $catatan,
                    'k_ada_di_master' => $k !== null,
                    'uc_ada_di_master' => $uc !== null,
                    'error_dari_master' => isset($l['error']),
                    'agregasi_beda_dari_gum' => $beda,
                    'workbook_sha256' => $lembar['workbook']['sha256'],
                    'versi' => (int) $versi->nomor_versi,
                ]],
                'type_b' => $typeB,
                'ketidakpastian_gabungan' => $uc,
                'faktor_cakupan_k' => $k,
                'derajat_kebebasan_efektif' => $l['veff'] ?? null,
                'ketidakpastian_diperluas' => $u95,
                'toleransi' => $toleransi,
                // Aturan GumCalculator: |error| + U <= toleransi.
                'keputusan' => $toleransi === null || $toleransi <= 0 ? null : (abs($error) + $u95 <= $toleransi ? 'PASS' : 'FAIL'),
                'metode' => null,
                'calculated_at' => $sekarang,
            ];
        }

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);
        usort($belumDihitung, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $belumDihitung];
    }

    /**
     * Pengawas: agregasi GumCalculator (jalur generik) untuk titik yang sama.
     * Tidak tersedia (tanpa standar, tanpa CMC, dst.) = null, bukan galat.
     *
     * @param  array<string, mixed>  $t
     * @param  array<string, mixed>  $konteks
     * @return array<string, mixed>|null
     */
    private function pengawas(array $t, Equipment $alat, array $konteks): ?array
    {
        if (($t['standard'] ?? null) === null) {
            return null;
        }

        try {
            return app(GumCalculator::class)->hitungTitik(
                (int) $t['titik_ke'],
                (float) $t['titik_ukur'],
                array_map('floatval', array_values($t['pembacaan'])),
                $alat,
                $t['standard'],
                $t['suhu_larutan'] ?? null,
                isset($konteks['suhu_ruang_rata']) ? (float) $konteks['suhu_ruang_rata'] : null,
                $t['konteks'] ?? [],
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<array{kode: string, pesan: string}>
     */
    public function peringatanSesi(CalibrationSession $sesi): array
    {
        $jejak = collect($sesi->uncertaintyCalculations->first()?->type_b_components ?? [])
            ->firstWhere('sumber', LembarResmi::MESIN);

        if ($jejak !== null && ($jejak['agregasi_beda_dari_gum'] ?? false)) {
            return [[
                'kode' => 'agregasi_beda_dari_gum',
                'pesan' => 'U95 Lembar Hitung workbook berbeda dari GumCalculator (pengawas). Lihat jejak sesi.',
            ]];
        }

        return [];
    }

    // ---- Sertifikat = sheet SERTIFIKAT master (keputusan pemilik) ------------
    //
    // Label, urutan & judul kolom, number format sel data, dan sel rusak dibaca
    // dari sheet SERTIFIKAT workbook yang dipakai sesi ([SertifikatDariMaster]);
    // angkanya tetap dari `uncertainty_calculations`. Tanpa sheet itu (atau tabel
    // hasilnya tak dikenali) bentuknya generik seperti sebelumnya. Dibekukan ke
    // snapshot waktu terbit oleh `CertificateSnapshotBuilder`.

    /** @var array<int, array<string, mixed>> */
    private array $sertifikatMaster = [];

    /** @return array<string, mixed> */
    private function sertifikatMaster(CalibrationSession $sesi): array
    {
        $id = $this->workbookSesi($sesi);

        // Kunci menyertakan sha256 & updated_at berkas master: workbook yang
        // diganti/diperbarui tidak dilayani dari cache instance yang basi.
        $memo = app(MemoBerkasMaster::class);

        if (! isset($memo->berkas[$id])) {
            $berkas = WorkbookMaster::query()->whereKey($id)->first(['sha256', 'updated_at']);
            $memo->berkas[$id] = [(string) ($berkas?->sha256 ?? ''), (string) ($berkas?->updated_at?->getTimestamp() ?? '')];
        }

        $kunci = $id.'|'.$memo->berkas[$id][0].'|'.$memo->berkas[$id][1];

        return $this->sertifikatMaster[$kunci] ??= SertifikatDariMaster::baca($id);
    }

    /** Catat sekali per proses per kunci (bukan tiap sesi/render). */
    private function catatSekali(string $kunci, string $pesan, array $konteks): void
    {
        static $sudah = [];

        if (isset($sudah[$kunci])) {
            return;
        }

        $sudah[$kunci] = true;
        Log::debug($pesan, $konteks);
    }

    /** Workbook yang disahkan di versi rumus sesi; bila tak ada, workbook aktif jenis ini. */
    private function workbookSesi(CalibrationSession $sesi): int
    {
        $kunci = $sesi->getKey().'|'.$sesi->equipment_id.'|'.($sesi->tanggal_kalibrasi === null ? '' : Carbon::parse($sesi->tanggal_kalibrasi)->toDateString());

        return app(MemoBerkasMaster::class)->workbookSesi[$kunci] ??= $this->tentukanWorkbookSesi($sesi);
    }

    private function tentukanWorkbookSesi(CalibrationSession $sesi): int
    {
        $alat = $sesi->equipment;

        if ($alat === null || $sesi->tanggal_kalibrasi === null) {
            return $this->workbookId;
        }

        try {
            $id = (int) (app(LembarResmi::class)->versi($alat, Carbon::parse($sesi->tanggal_kalibrasi), $this)?->ekspresi['workbook']['id'] ?? 0);
        } catch (Throwable) {
            return $this->workbookId;
        }

        return $id > 0 && WorkbookMaster::query()->where('organization_id', $alat->organization_id)->whereKey($id)->exists()
            ? $id
            : $this->workbookId;
    }

    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        $dasar = parent::tataLetakSertifikat($sesi);
        $master = $this->sertifikatMaster($sesi);

        if ($master['status'] !== 'master') {
            $this->catatSekali('generik|'.$this->kunciJenis.'|'.$master['alasan'], 'sertifikat workbook: tata letak generik', ['kunci_jenis' => $this->kunciJenis, 'alasan' => $master['alasan']]);

            return $dasar;
        }

        if ($master['dilewati'] !== []) {
            $this->catatSekali('lewat|'.$this->kunciJenis.'|'.implode('|', $master['dilewati']), 'sertifikat workbook: sebagian master tidak ditiru', ['kunci_jenis' => $this->kunciJenis, 'dilewati' => $master['dilewati']]);
        }

        return [...$dasar, ...$master['tata_letak']];
    }

    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        $master = $this->sertifikatMaster($sesi);

        return $master['status'] === 'master'
            ? array_diff_key($master['format'], $master['rusak'])
            : parent::formatKolomSertifikat($sesi, $titikUkur, $satuan);
    }

    public function formatKolomSertifikatTitik(CalibrationSession $sesi, float $titikUkur, int $titikKe, ?string $satuan = null): array
    {
        $master = $this->sertifikatMaster($sesi);

        if ($master['status'] !== 'master') {
            return parent::formatKolomSertifikat($sesi, $titikUkur, $satuan);
        }

        // Baris titik ke-n memakai format baris data ke-n master; titik yang
        // lebih banyak dari baris master memakai baris master terakhir.
        $urut = $sesi->uncertaintyCalculations->pluck('titik_ke')->map(fn ($k): int => (int) $k)->unique()->sort()->values();
        $posisi = $urut->search($titikKe);
        $baris = $master['format_baris'] === [] ? [$master['format']] : $master['format_baris'];
        $format = $baris[min($posisi === false ? 0 : (int) $posisi, count($baris) - 1)];

        return array_diff_key($format, $master['rusak']);
    }

    public function kolomTambahanTitik(CalibrationSession $sesi, float $titikUkur, int $titikKe): array
    {
        $master = $this->sertifikatMaster($sesi);

        if ($master['status'] !== 'master') {
            return parent::kolomTambahanTitik($sesi, $titikUkur, $titikKe);
        }

        $nilai = [];

        foreach ($master['rusak'] as $kolom => $galat) {
            $nilai['master_'.$kolom] = $galat;
        }

        if ($master['kolom_k'] && ! isset($master['rusak']['k'])) {
            // k hanya dari hasil tersimpan; null = "—", tidak pernah dikarang.
            $k = $sesi->uncertaintyCalculations->firstWhere('titik_ke', $titikKe)?->faktor_cakupan_k;
            $nilai['k'] = $k === null ? null : (float) $k;
        }

        return $nilai;
    }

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
        return new self((string) $w->kunci_jenis, (string) $w->nama, (int) $w->id, $w->organization_id === null ? null : (int) $w->organization_id);
    }
}
