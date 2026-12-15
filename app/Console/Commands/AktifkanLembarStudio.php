<?php

namespace App\Console\Commands;

use App\Models\CalibrationSession;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Models\WorkbookMaster;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\LembarHitung\BayanganLembar;
use App\Services\LembarHitung\GerbangLembarWorkbook;
use App\Services\LembarHitung\LembarResmi;
use App\Services\LembarHitung\PenghitungLembar;
use App\Services\RumusKalibrasi;
use App\Support\SiapHitungSesi;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Gerbang paritas + aktivasi Lembar Hitung sebagai hitungan resmi satu lab.
 * Tanpa `--jalankan` tidak menulis apa pun.
 */
class AktifkanLembarStudio extends Command
{
    protected $signature = 'studio:aktifkan-lembar
        {kode_profil : `micrometer`, atau kunci_jenis workbook tanpa profil kode (mis. tanpa-profil:alat-baru)}
        {--organisasi= : organization_id}
        {--oleh= : id/email super admin lab itu}
        {--mulai= : Berlaku untuk tanggal kalibrasi mulai tanggal ini (bawaan hari ini)}
        {--matikan : Kembali ke hitungan kode mulai --mulai}
        {--jalankan : Tulis versi rumus}';

    protected $description = 'Aktifkan (atau matikan) Lembar Hitung sebagai hitungan resmi, setelah gerbang paritas';

    public function handle(
        BayanganLembar $bayangan,
        PenghitungLembar $penghitung,
        CalibrationProfileRegistry $registry,
        RumusKalibrasi $rumus,
    ): int {
        $kode = (string) $this->argument('kode_profil');

        if ($kode !== 'micrometer') {
            return $this->handleWorkbook($kode, app(GerbangLembarWorkbook::class));
        }

        $organisasi = (int) $this->option('organisasi');
        $siapa = (string) $this->option('oleh');
        $oleh = User::query()
            ->where('organization_id', $organisasi)
            ->where(ctype_digit($siapa) ? 'id' : 'email', $siapa)
            ->first();

        if ($oleh === null || ! $oleh->isSuperAdmin()) {
            return $this->tolak('--oleh wajib super admin di --organisasi.');
        }

        $mulai = Carbon::parse($this->option('mulai') ?: now())->startOfDay();

        // Mundur berarti hitung-ulang menimpa sesi yang sudah terbit.
        if ($mulai->lt(now()->startOfDay())) {
            return $this->tolak('--mulai tidak boleh tanggal lampau.');
        }
        $profil = $registry->untukKode($kode);

        if ($this->option('matikan')) {
            $ekspresi = null;
        } else {
            ini_set('memory_limit', '1024M');
            $workbook = [];

            foreach ($penghitung->masterPerVarian($organisasi, $kode) as $varian => $wb) {
                $workbook[$varian] = ['id' => (int) $wb->id, 'sha256' => (string) $wb->sha256];
                $this->line("Varian {$varian}: workbook #{$wb->id} {$wb->nama}");
            }

            $kurang = array_diff(['A', 'B', 'C', 'D'], array_keys($workbook));

            if ($kurang !== []) {
                return $this->tolak('Master belum ada (atau ganda) untuk varian '.implode(', ', $kurang).'.');
            }

            // Lembar memakai tabel balok dari workbook, bukan versi data acuan.
            if (config('acuan.sumber') === 'db') {
                return $this->tolak('DATA_ACUAN_SUMBER=db belum didukung Lembar Hitung.');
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
                ->filter(fn (CalibrationSession $s): bool => $bayangan->cocok($s, $kode));

            // Tanpa satu sesi pun tidak ada yang membuktikan paritas di lab ini.
            if ($sesi->isEmpty()) {
                return $this->tolak('Gerbang paritas: lab ini belum punya sesi Micrometer untuk diadu.');
            }

            $gagal = 0;

            foreach ($sesi as $s) {
                $l = $bayangan->laporan($s, 600.0);
                $this->line("Sesi {$s->id}: {$l['status']}".(isset($l['alasan']) ? " — {$l['alasan']}" : '')
                    .(($l['penyimpangan_tercatat'] ?? []) === [] ? '' : ' ('.implode(', ', $l['penyimpangan_tercatat']).')'));
                // Jalur resmi (masukan yang sama dengan simpan) ikut diuji, bukan hanya bayangannya.
                $resmi = $l['status'] === 'lolos' ? $this->aduResmi($s, $profil, $calon, ($l['penyimpangan_tercatat'] ?? []) === []) : null;

                if ($resmi !== null) {
                    $this->line("Sesi {$s->id}: jalur resmi {$resmi}");
                }

                $gagal += $l['status'] === 'lolos' && $resmi === null ? 0 : 1;
            }

            if ($gagal > 0) {
                return $this->tolak("Gerbang paritas: {$gagal} sesi gagal.");
            }
        }

        if (! $this->option('jalankan')) {
            $this->info('Dry-run: tidak ada yang ditulis. Ulangi dengan --jalankan.');

            return self::SUCCESS;
        }

        $pengaktifLama = Formula::query()->where('organization_id', $organisasi)->where('kode', $profil->kodeFormula())->first()
            ?->versions()->where('sumber', FormulaVersion::SUMBER_DATABASE)->orderByDesc('nomor_versi')->value('created_by');

        // Versi lanjutan disahkan orang lain (AGENTS.md §Olah data lapis 2).
        if ($ekspresi !== null && $pengaktifLama !== null && (int) $pengaktifLama === (int) $oleh->id) {
            return $this->tolak('Versi lembar berikutnya wajib disahkan super admin lain.');
        }

        Auth::setUser($oleh);
        $formula = $rumus->formulaUntukProfil($organisasi, $profil);

        $versi = DB::transaction(function () use ($formula, $mulai, $ekspresi, $oleh): ?FormulaVersion {
            $nomor = FormulaVersion::nomorBerikutnya($formula->id);
            $aktif = Formula::query()->findOrFail($formula->id)->versions()
                ->where('status', FormulaVersion::STATUS_AKTIF)->orderBy('effective_from')->get();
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
            return $this->tolak('Sudah ada versi aktif yang mulai pada/sesudah --mulai.');
        }

        $this->info("Versi {$versi->nomor_versi} ({$versi->sumber}) berlaku mulai {$mulai->toDateString()}.");

        return self::SUCCESS;
    }

    /**
     * Jenis alat berbasis workbook (tanpa profil PHP): gerbang paritas terhadap nilai Excel
     * tersimpan di master, lalu aktif langsung (tanpa pengesah kedua; 15 Des 2026).
     * Tanpa `--jalankan` tidak menulis apa pun. `--matikan` = kembali ke gum-generik.
     */
    private function handleWorkbook(string $kunci, GerbangLembarWorkbook $gerbang): int
    {
        $organisasi = (int) $this->option('organisasi');
        $siapa = (string) $this->option('oleh');
        $oleh = User::query()
            ->where('organization_id', $organisasi)
            ->where(ctype_digit($siapa) ? 'id' : 'email', $siapa)
            ->first();

        if ($oleh === null || ! $oleh->isSuperAdmin()) {
            return $this->tolak('--oleh wajib super admin di --organisasi.');
        }

        $mulai = Carbon::parse($this->option('mulai') ?: now())->startOfDay();

        if ($mulai->lt(now()->startOfDay())) {
            return $this->tolak('--mulai tidak boleh tanggal lampau.');
        }

        $wb = WorkbookMaster::query()
            ->where('organization_id', $organisasi)
            ->where('kunci_jenis', $kunci)
            ->where('aktif', true)
            ->whereNull('diarsipkan_pada')
            ->first();

        if ($wb === null || ! GerbangLembarWorkbook::berlaku($wb)) {
            return $this->tolak("Tidak ada workbook master aktif ber-kunci '{$kunci}' (xlsm, tanpa profil kode/keluarga) di lab ini.");
        }

        ini_set('memory_limit', '1024M');
        Auth::setUser($oleh);

        if ($this->option('matikan')) {
            if (! $this->option('jalankan')) {
                $this->info('Dry-run: tidak ada yang ditulis. Ulangi dengan --jalankan.');

                return self::SUCCESS;
            }

            $this->info($gerbang->matikanBilaAda($wb, (int) $oleh->id, $mulai) ? 'Lembar dimatikan; kembali ke gum-generik.' : 'Tidak ada versi lembar aktif yang bisa dimatikan.');

            return self::SUCCESS;
        }

        $laporan = $gerbang->periksa($wb, 600.0);
        $r = $laporan['ringkasan'];
        $this->line(sprintf('Titik: %d · sel dibandingkan: %d · beda: %d · sel rusak (ikut Excel): %d · bergantung waktu (dilewati): %d · dilewati mesin: %d',
            $r['titik'] ?? 0, $r['sel_dibandingkan'] ?? 0, $r['sel_beda'] ?? 0, $r['sel_rusak'] ?? 0, $r['sel_bergantung_waktu'] ?? 0, $r['sel_dilewati_mesin'] ?? 0));

        foreach (array_slice($r['contoh_beda'] ?? [], 0, 10) as $c) {
            $this->line("  {$c['sel']}: Excel={$c['cache']} hitung={$c['hitung']}");
        }

        if (! $laporan['lolos']) {
            // Hasil tercatat juga bila --jalankan (catatan workbook), tanpa menahan sesi.
            if ($this->option('jalankan')) {
                $gerbang->terapkan($wb, (int) $oleh->id, $laporan, $mulai, true);
            }

            return $this->tolak("Gerbang paritas gagal ({$laporan['kode']}): {$laporan['alasan']}");
        }

        if (! $this->option('jalankan')) {
            $this->info('Dry-run: gerbang lolos, tidak ada yang ditulis. Ulangi dengan --jalankan.');

            return self::SUCCESS;
        }

        $hasil = $gerbang->terapkan($wb, (int) $oleh->id, $laporan, $mulai, true);
        $this->info("Versi {$hasil['versi']} berlaku mulai {$hasil['berlaku_mulai']}.");

        return self::SUCCESS;
    }

    /** `null` = jalur resmi beres; selain itu alasannya. */
    private function aduResmi(CalibrationSession $sesi, CalibrationProfile $profil, FormulaVersion $calon, bool $harusSama): ?string
    {
        $siap = SiapHitungSesi::dari($sesi);
        $hitung = static fn (): ?array => $profil->hitungPerGrup($siap, $sesi->equipment);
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

    private function tolak(string $pesan): int
    {
        $this->error($pesan);

        return self::FAILURE;
    }
}
