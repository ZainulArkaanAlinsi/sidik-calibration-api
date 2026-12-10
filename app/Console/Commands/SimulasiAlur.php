<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\User;
use App\Services\Simulasi\AlurUji;
use App\Services\Simulasi\PenyiapSimulasi;
use App\Support\Simulasi;
use Illuminate\Console\Command;

/**
 * Menjalankan tahap `alur` (uji alur penuh per profil alat) secara lokal: pembungkus tipis
 * di atas `AlurUji`, yang juga dipakai `POST /api/simulasi/siapkan` (tahap `alur`) dan
 * `POST /api/studio/uji/alur`.
 *
 *   php artisan simulasi:alur                 # organisasi SIMULASI, semua profil
 *   php artisan simulasi:alur --org=1         # organisasi lokal tertentu (mis. hasil seeder)
 *   php artisan simulasi:alur --profil=oven
 *
 * Tanpa `--org`, organisasi SIMULASI yang dipakai dan pengisi/penyetuju = akun teknisi/admin
 * SIMULASI (butuh tahap `akun` lebih dulu). Dengan `--org=<id>`: pengisi = teknisi aktif
 * pertama, penyetuju = admin aktif pertama organisasi itu.
 */
class SimulasiAlur extends Command
{
    protected $signature = 'simulasi:alur
        {--org= : id organisasi (bawaan: SIMULASI)}
        {--profil= : batasi ke satu kode profil}
        {--potongan=100 : jumlah profil per putaran}
        {--ulangi : coba lagi profil yang sebelumnya gagal}
        {--awalan=SIM : awalan nomor sertifikat (SIM/<profil>/001)}
        {--json= : tulis laporan JSON ke berkas ini}
        {--bersihkan : hapus data uji alur (PT DATA UJI, alat UJI-*, sertifikat UJI/*) di organisasi ini, lalu berhenti}';

    protected $description = 'Uji alur penuh per profil alat: lembar kerja → hitung → ajukan → setujui → nomor → PDF sertifikat';

    public function handle(AlurUji $alur, PenyiapSimulasi $penyiap): int
    {
        $org = $this->option('org') !== null
            ? Organization::query()->find((int) $this->option('org'))
            : Simulasi::organisasi();

        if ($org === null) {
            $this->components->error('Organisasi tidak ditemukan. Untuk SIMULASI jalankan tahap akun lebih dulu.');

            return self::FAILURE;
        }

        $teknisi = User::query()->where('organization_id', $org->id)->where('role', User::ROLE_TEKNISI)->where('status', User::STATUS_AKTIF)->orderBy('id')->first();
        $admin = User::query()->where('organization_id', $org->id)->where('role', User::ROLE_ADMIN)->where('status', User::STATUS_AKTIF)->orderBy('id')->first();

        if ($teknisi === null) {
            $this->components->error('Organisasi tidak punya teknisi aktif.');

            return self::FAILURE;
        }

        if ($this->option('bersihkan')) {
            $pelaku = $admin ?? $teknisi;
            $hasil = $alur->bersihkan($org, $pelaku);
            $this->components->info('Dihapus: '.json_encode($hasil['dihapus']));

            foreach ($hasil['dilewati'] as $baris) {
                $this->components->warn($baris);
            }

            return self::SUCCESS;
        }

        $this->components->info("Organisasi #{$org->id} {$org->nama}; pengisi {$teknisi->email}; penyetuju ".($admin?->email ?? '(tidak ada)'));

        do {
            $hasil = $alur->jalankan($org, $teknisi, $admin, [
                'potongan' => (int) $this->option('potongan'),
                'batas_detik' => 3600,
                'awalan_nomor' => (string) $this->option('awalan'),
                'profil' => $this->option('profil'),
                'ulangi_gagal' => (bool) $this->option('ulangi'),
            ], $teknisi);
        } while (! $hasil['selesai']);

        // Laporan akhir SEMUA profil (termasuk yang selesai di putaran sebelumnya), bukan hanya putaran ini.
        $semua = [];

        foreach ($alur->laporanTerakhir($org)['laporan'] as $l) {
            if ($this->option('profil') === null || $l['profil'] === $this->option('profil')) {
                $semua[$l['profil']] = $l;
            }
        }

        $baris = array_map(fn (array $l): array => [$l['profil'], $l['langkah'], $l['hasil'], mb_substr((string) $l['pesan'], 0, 110)], array_values($semua));
        $this->table(['Profil', 'Langkah', 'Hasil', 'Pesan'], $baris);

        $ok = count(array_filter($semua, fn (array $l): bool => $l['hasil'] === 'ok'));
        $this->line("OK {$ok} / ".count($semua));

        if ($this->option('json')) {
            file_put_contents((string) $this->option('json'), json_encode(array_values($semua), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $penyiap->catat((int) $org->id, 'simulasi:alur', ['ok' => $ok, 'total' => count($semua)]);

        return $ok === count($semua) ? self::SUCCESS : self::FAILURE;
    }
}
