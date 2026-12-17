<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\LembarHitung\AktivasiLembar;
use Carbon\Carbon;
use Illuminate\Console\Command;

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

    public function handle(AktivasiLembar $aktivasi): int
    {
        $organisasi = (int) $this->option('organisasi');
        $siapa = (string) $this->option('oleh');
        $oleh = User::query()
            ->where('organization_id', $organisasi)
            ->where(ctype_digit($siapa) ? 'id' : 'email', $siapa)
            ->first();

        if ($oleh === null) {
            $this->error('--oleh wajib super admin di --organisasi.');

            return self::FAILURE;
        }

        $hasil = $aktivasi->jalankan(
            (string) $this->argument('kode_profil'),
            $organisasi,
            $oleh,
            Carbon::parse($this->option('mulai') ?: now()),
            (bool) $this->option('matikan'),
            (bool) $this->option('jalankan'),
        );

        foreach ($hasil['baris'] as $baris) {
            $this->line($baris);
        }

        if ($hasil['status'] === 'ditolak') {
            $this->error($hasil['pesan']);

            return self::FAILURE;
        }

        $this->info($hasil['pesan']);

        return self::SUCCESS;
    }
}
