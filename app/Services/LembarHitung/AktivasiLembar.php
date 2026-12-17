<?php

namespace App\Services\LembarHitung;

use App\Models\CalibrationSession;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\RumusKalibrasi;
use App\Support\SiapHitungSesi;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Gerbang paritas + aktivasi Lembar Hitung sebagai hitungan resmi satu lab.
 * Dipakai bersama `studio:aktifkan-lembar` dan `POST /api/studio/aktifkan-lembar`.
 * Tanpa `$jalankan` tidak menulis apa pun.
 *
 * Hasil: ['status' => 'dry_run'|'ditulis'|'ditolak', 'kode' => ?string, 'pesan' => string,
 * 'baris' => list<string> (log mentah), 'varian' => [...], 'sesi' => [...], 'lolos' => ?bool, 'versi' => ?array].
 */
class AktivasiLembar
{
    public function __construct(
        private readonly BayanganLembar $bayangan,
        private readonly PenghitungLembar $penghitung,
        private readonly CalibrationProfileRegistry $registry,
        private readonly RumusKalibrasi $rumus,
        private readonly GerbangLembarWorkbook $gerbang,
        private readonly PenentuVersiAcuan $acuan,
    ) {}

    /** @return array<string, mixed> */
    public function jalankan(string $kode, int $organisasi, User $oleh, ?Carbon $mulai = null, bool $matikan = false, bool $tulis = false): array
    {
        $mulai = ($mulai ?? now())->copy()->startOfDay();

        if (! $oleh->isSuperAdmin() || (int) $oleh->organization_id !== $organisasi) {
            return $this->tolak('bukan_super_admin', 'Hanya super admin lab ini yang boleh mengaktifkan.');
        }

        // Mundur berarti hitung-ulang menimpa sesi yang sudah terbit.
        if ($mulai->lt(now()->startOfDay())) {
            return $this->tolak('mulai_lampau', 'Tanggal mulai tidak boleh tanggal lampau.');
        }

        return $kode === 'micrometer'
            ? $this->micrometer($kode, $organisasi, $oleh, $mulai, $matikan, $tulis)
            : $this->workbook($kode, $organisasi, $oleh, $mulai, $matikan, $tulis);
    }

    /** @var array{diadu?: int, dilewati?: int} sesi diadu vs sesi memakai PHP, terisi gerbang micrometer */
    private array $ringkasan = [];

    /** @return array<string, mixed> */
    private function micrometer(string $kode, int $organisasi, User $oleh, Carbon $mulai, bool $matikan, bool $tulis): array
    {
        $this->ringkasan = [];
        $profil = $this->registry->untukKode($kode);
        $baris = [];
        $varianLaporan = [];
        $sesiLaporan = [];
        $ekspresi = null;
        $lolos = null;

        if (! $matikan) {
            ini_set('memory_limit', '1024M');
            $workbook = [];

            foreach ($this->penghitung->masterPerVarian($organisasi, $kode) as $varian => $wb) {
                $workbook[$varian] = ['id' => (int) $wb->id, 'sha256' => (string) $wb->sha256];
                $varianLaporan[] = ['varian' => $varian, 'workbook_id' => (int) $wb->id, 'nama' => (string) $wb->nama];
                $baris[] = "Varian {$varian}: workbook #{$wb->id} {$wb->nama}";
            }

            $kurang = array_diff(['A', 'B', 'C', 'D'], array_keys($workbook));

            if ($kurang !== []) {
                return $this->tolak('master_kurang', 'Master belum ada (atau ganda) untuk varian '.implode(', ', $kurang).'.', $baris, $varianLaporan);
            }

            $ekspresi = [
                'mesin' => LembarResmi::MESIN,
                'pengikat_sha256' => LembarResmi::sidikPengikat($kode),
                'workbook' => $workbook,
            ];
            $calon = new FormulaVersion(['nomor_versi' => 0, 'ekspresi' => $ekspresi]);
            $sesi = CalibrationSession::query()
                ->where('organization_id', $organisasi)
                ->with(['equipment', 'rawMeasurements.standard'])
                ->whereHas('rawMeasurements', fn ($r) => $r->where('peran_sensor', 'mikro_pembacaan'))
                ->orderBy('id')
                ->get()
                ->filter(fn (CalibrationSession $s): bool => $this->bayangan->cocok($s, $kode));

            // Tanpa satu sesi pun tidak ada yang membuktikan paritas di lab ini.
            if ($sesi->isEmpty()) {
                return $this->tolak('tanpa_sesi', 'Gerbang paritas: lab ini belum punya sesi Micrometer untuk diadu.', $baris, $varianLaporan);
            }

            $gagal = 0;
            $diadu = 0;
            $dilewati = 0;

            foreach ($sesi as $s) {
                $l = $this->bayangan->laporan($s, 600.0);
                $penyimpangan = $l['penyimpangan_tercatat'] ?? [];
                $baris[] = "Sesi {$s->id}: {$l['status']}".(isset($l['alasan']) ? " — {$l['alasan']}" : '')
                    .($penyimpangan === [] ? '' : ' ('.implode(', ', $penyimpangan).')');
                // Jalur resmi (masukan yang sama dengan simpan) ikut diuji, bukan hanya bayangannya.
                $resmi = $l['status'] === 'lolos' ? $this->aduResmi($s, $profil, $calon, $penyimpangan === []) : null;

                if ($resmi !== null) {
                    $baris[] = "Sesi {$s->id}: jalur resmi {$resmi}";
                }

                $lulus = $l['status'] === 'lolos' && $resmi === null;
                $fallback = (bool) ($l['fallback_php'] ?? false);
                $diadu += $l['status'] === 'lolos' && ! $fallback && ($l['titik_dibandingkan'] ?? 0) > 0 ? 1 : 0;
                $dilewati += $fallback ? 1 : 0;
                $gagal += $lulus ? 0 : 1;
                $sesiLaporan[] = [
                    'sesi_id' => (int) $s->id,
                    'status' => (string) $l['status'],
                    'alasan' => $l['alasan'] ?? null,
                    'penyimpangan_tercatat' => $penyimpangan,
                    'jalur_resmi' => $resmi,
                    'lolos' => $lulus,
                    'fallback_php' => $fallback,
                ];
            }

            $baris[] = "Sesi diadu lembar-vs-PHP: {$diadu}; sesi memakai PHP karena data acuan beda dari workbook: {$dilewati}.";

            $lolos = $gagal === 0;

            if (! $lolos) {
                return $this->tolak('paritas_gagal', "Gerbang paritas: {$gagal} sesi gagal.", $baris, $varianLaporan, $sesiLaporan, false);
            }

            // Lolos tanpa satu pun sesi diadu = paritas kosong, bukan bukti.
            if ($diadu === 0) {
                $this->ringkasan = ['diadu' => $diadu, 'dilewati' => $dilewati];

                return $this->tolak('paritas_kosong', "Tidak ada sesi yang bisa diadu: semua sesi memakai data acuan yang beda dari workbook ({$dilewati} sesi memakai PHP, 0 sesi diadu).", $baris, $varianLaporan, $sesiLaporan, false);
            }

            $this->ringkasan = ['diadu' => $diadu, 'dilewati' => $dilewati];
        }

        if (! $tulis) {
            return $this->hasil('dry_run', null, 'Dry-run: tidak ada yang ditulis. Jalankan untuk mengaktifkan.', $baris, $varianLaporan, $sesiLaporan, $lolos);
        }

        Auth::setUser($oleh);
        $formula = $this->rumus->formulaUntukProfil($organisasi, $profil);

        $versi = DB::transaction(function () use ($formula, $mulai, $ekspresi, $oleh): ?FormulaVersion {
            $nomor = FormulaVersion::nomorBerikutnya($formula->id);
            $aktif = Formula::query()->findOrFail($formula->id)->versions()
                ->where('status', FormulaVersion::STATUS_AKTIF)->orderBy('effective_from')->lockForUpdate()->get();
            $lama = $aktif->last();

            // Mematikan di hari yang sama boleh: rentang versi lama jadi kosong,
            // barisnya tetap ada untuk stempel yang sudah menunjuknya.
            if ($lama !== null && ($lama->effective_from->gt($mulai) || ($ekspresi !== null && $lama->effective_from->equalTo($mulai)))) {
                return null;
            }

            if ($lama !== null) {
                $lama->effective_until = $mulai->copy()->subDay();
                $lama->save();
            }

            return $formula->versions()->create([
                'organization_id' => $formula->organization_id,
                'nomor_versi' => $nomor,
                'sumber' => $ekspresi === null ? FormulaVersion::SUMBER_KODE : FormulaVersion::SUMBER_DATABASE,
                'parameter' => $lama?->parameter,
                'ekspresi' => $ekspresi,
                'status' => FormulaVersion::STATUS_AKTIF,
                'effective_from' => $mulai->toDateString(),
                'effective_until' => null,
                'catatan' => $ekspresi === null
                    ? 'Kembali ke hitungan kode program.'
                    : 'Lembar Hitung workbook master; agregasi GumCalculator jadi pengawas.',
                'created_by' => $oleh->id,
            ]);
        });

        if ($versi === null) {
            return $this->tolak('sudah_aktif', 'Sudah ada versi aktif yang mulai pada/sesudah tanggal mulai.', $baris, $varianLaporan, $sesiLaporan, $lolos);
        }

        $hasil = $this->hasil('ditulis', null, "Versi {$versi->nomor_versi} ({$versi->sumber}) berlaku mulai {$mulai->toDateString()}.", $baris, $varianLaporan, $sesiLaporan, $lolos);
        $hasil['versi'] = ['nomor' => (int) $versi->nomor_versi, 'sumber' => (string) $versi->sumber, 'berlaku_mulai' => $mulai->toDateString(), 'dibuat_oleh' => (int) $oleh->id];

        return $hasil;
    }

    /**
     * Jenis alat berbasis workbook (tanpa profil PHP): gerbang paritas terhadap nilai Excel
     * tersimpan di master, lalu aktif langsung (tanpa pengesah kedua; 15 Des 2026).
     *
     * @return array<string, mixed>
     */
    private function workbook(string $kunci, int $organisasi, User $oleh, Carbon $mulai, bool $matikan, bool $tulis): array
    {
        $wb = WorkbookMaster::query()
            ->where('organization_id', $organisasi)
            ->where('kunci_jenis', $kunci)
            ->where('aktif', true)
            ->whereNull('diarsipkan_pada')
            ->first();

        if ($wb === null || ! GerbangLembarWorkbook::berlaku($wb)) {
            return $this->tolak('master_tidak_ada', "Tidak ada workbook master aktif ber-kunci '{$kunci}' (xlsm, tanpa profil kode/keluarga) di lab ini.");
        }

        ini_set('memory_limit', '1024M');
        Auth::setUser($oleh);
        $varian = [['varian' => $kunci, 'workbook_id' => (int) $wb->id, 'nama' => (string) $wb->nama]];

        if ($matikan) {
            if (! $tulis) {
                return $this->hasil('dry_run', null, 'Dry-run: tidak ada yang ditulis. Jalankan untuk mengaktifkan.', [], $varian, [], null);
            }

            $ada = $this->gerbang->matikanBilaAda($wb, (int) $oleh->id, $mulai);

            return $this->hasil('ditulis', null, $ada ? 'Lembar dimatikan; kembali ke gum-generik.' : 'Tidak ada versi lembar aktif yang bisa dimatikan.', [], $varian, [], null);
        }

        $laporan = $this->gerbang->periksa($wb, 600.0);
        $r = $laporan['ringkasan'];
        $baris = [sprintf('Titik: %d · sel dibandingkan: %d · beda: %d · sel rusak (ikut Excel): %d · bergantung waktu (dilewati): %d · dilewati mesin: %d',
            $r['titik'] ?? 0, $r['sel_dibandingkan'] ?? 0, $r['sel_beda'] ?? 0, $r['sel_rusak'] ?? 0, $r['sel_bergantung_waktu'] ?? 0, $r['sel_dilewati_mesin'] ?? 0)];

        foreach (array_slice($r['contoh_beda'] ?? [], 0, 10) as $c) {
            $baris[] = "  {$c['sel']}: Excel={$c['cache']} hitung={$c['hitung']}";
        }

        if (! $laporan['lolos']) {
            // Hasil tercatat juga bila menulis (catatan workbook), tanpa menahan sesi.
            if ($tulis) {
                $this->gerbang->terapkan($wb, (int) $oleh->id, $laporan, $mulai, true);
            }

            return $this->tolak('paritas_gagal', "Gerbang paritas gagal ({$laporan['kode']}): {$laporan['alasan']}", $baris, $varian, [], false);
        }

        if (! $tulis) {
            return $this->hasil('dry_run', null, 'Dry-run: gerbang lolos, tidak ada yang ditulis. Jalankan untuk mengaktifkan.', $baris, $varian, [], true);
        }

        $h = $this->gerbang->terapkan($wb, (int) $oleh->id, $laporan, $mulai, true);
        $hasil = $this->hasil('ditulis', null, "Versi {$h['versi']} berlaku mulai {$h['berlaku_mulai']}.", $baris, $varian, [], true);
        $hasil['versi'] = ['nomor' => $h['versi'], 'berlaku_mulai' => $h['berlaku_mulai'], 'dibuat_oleh' => (int) $oleh->id];

        return $hasil;
    }

    /** `null` = jalur resmi beres; selain itu alasannya. */
    private function aduResmi(CalibrationSession $sesi, CalibrationProfile $profil, FormulaVersion $calon, bool $harusSama): ?string
    {
        $siap = SiapHitungSesi::dari($sesi);
        // Versi data acuan yang sama dengan jalur simpan (`DATA_ACUAN_SUMBER=db`); tanpa lingkup berkas JSON.
        $versi = $this->acuan->untukSesiTersimpan($sesi)['versi'];
        $hitung = fn (): ?array => $this->acuan->jalankanDengan($versi, fn (): ?array => $profil->hitungPerGrup($siap, $sesi->equipment), $sesi)['hasil'];
        $php = LembarResmi::dengan(false, $hitung);
        $lembar = LembarResmi::dengan($calon, $hitung);

        foreach ($lembar['belum_dihitung'] ?? [] as $b) {
            if (str_starts_with((string) $b['alasan'], 'Lembar Hitung gagal')) {
                return $b['alasan'];
            }
        }

        if (! $harusSama) {
            return null;
        }

        $angka = static fn (array $hasil): array => array_map(static fn (array $h): array => [
            $h['titik_ke'], round($h['titik_ukur'], 8), round($h['koreksi'], 8), round($h['ketidakpastian_diperluas'], 8),
        ], $hasil['hitungan'] ?? []);

        return $angka($php) === $angka($lembar) ? null : 'beda dengan profil PHP';
    }

    /** @return array<string, mixed> */
    private function tolak(string $kode, string $pesan, array $baris = [], array $varian = [], array $sesi = [], ?bool $lolos = null): array
    {
        return $this->hasil('ditolak', $kode, $pesan, $baris, $varian, $sesi, $lolos);
    }

    /** @return array<string, mixed> */
    private function hasil(string $status, ?string $kode, string $pesan, array $baris, array $varian, array $sesi, ?bool $lolos): array
    {
        return [
            'status' => $status,
            'kode' => $kode,
            'pesan' => $pesan,
            'lolos' => $lolos,
            'varian' => $varian,
            'sesi' => $sesi,
            'versi' => null,
            'baris' => $baris,
            'diadu' => $this->ringkasan['diadu'] ?? null,
            'dilewati' => $this->ringkasan['dilewati'] ?? null,
        ];
    }
}
