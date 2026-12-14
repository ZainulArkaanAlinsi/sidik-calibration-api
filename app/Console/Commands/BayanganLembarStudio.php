<?php

namespace App\Console\Commands;

use App\Models\CalibrationSession;
use App\Services\LembarHitung\BayanganLembar;
use Illuminate\Console\Command;

/**
 * Lembar Hitung fase bayangan: adu workbook master ke hasil profil PHP per sesi.
 * Baca saja — tidak menulis apa pun ke DB.
 */
class BayanganLembarStudio extends Command
{
    protected $signature = 'studio:bayangan-lembar
        {kode_profil : Saat ini hanya micrometer}
        {--sesi=* : id atau nomor sesi (bawaan: semua sesi Micrometer)}
        {--json : Keluarkan laporan lengkap sebagai JSON}';

    protected $description = 'Adu Lembar Hitung Studio (bayangan) ke hasil profil PHP, tanpa mengubah apa pun';

    public function handle(BayanganLembar $bayangan): int
    {
        $kode = (string) $this->argument('kode_profil');

        if ($kode !== 'micrometer') {
            $this->error('Baru micrometer yang punya Lembar Hitung bayangan.');

            return self::FAILURE;
        }

        ini_set('memory_limit', '1024M');
        $pilih = array_map('strval', (array) $this->option('sesi'));

        $sesi = CalibrationSession::query()
            ->with(['equipment', 'rawMeasurements.standard'])
            ->when(
                $pilih !== [],
                fn ($q) => $q->where(fn ($w) => $w->whereIn('nomor_sesi', $pilih)->orWhereIn('id', array_filter($pilih, 'ctype_digit'))),
                fn ($q) => $q->whereHas('rawMeasurements', fn ($r) => $r->where('peran_sensor', 'mikro_pembacaan')),
            )
            ->orderBy('id')
            ->get()
            ->filter(fn (CalibrationSession $s): bool => $bayangan->cocok($s, $kode));

        if ($sesi->isEmpty()) {
            $this->error('Tidak ada sesi Micrometer yang cocok.');

            return self::FAILURE;
        }

        $laporan = $sesi->map(fn (CalibrationSession $s): array => $bayangan->laporan($s, 600.0))->values()->all();

        if ($this->option('json')) {
            $this->line((string) json_encode($laporan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        } else {
            foreach ($laporan as $l) {
                $this->line("Sesi {$l['sesi_id']} ({$l['nomor_sesi']}): {$l['status']}".(isset($l['alasan']) ? " — {$l['alasan']}" : ''));

                foreach ($l['selisih'] as $s) {
                    $this->line(sprintf(
                        '  [%s] %s %s: php=%s lembar=%s (%s)',
                        $s['status'],
                        $s['titik_ke'] === null ? 'sesi' : "titik {$s['titik_ke']}",
                        $s['kolom'],
                        var_export($s['php'], true),
                        var_export($s['lembar'], true),
                        $s['penyimpangan'] ?? $s['jenis'],
                    ));
                }
            }
        }

        return collect($laporan)->contains('status', 'gagal') ? self::FAILURE : self::SUCCESS;
    }
}
