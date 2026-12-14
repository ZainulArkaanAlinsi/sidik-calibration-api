<?php

namespace Tests\Concerns;

use App\Models\Certificate;
use App\Models\Organization;
use App\Models\User;
use App\Services\Acuan\SumberAcuan;
use App\Support\Simulasi;
use Database\Seeders\OrganizationSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * Bahan bersama `UjiAlurSemuaProfilBagian{1,2,3}Test`: Studio "Uji alur" untuk SETIAP bahan uji
 * `database/uji-alur/*.json` (14 Des 2026), dibagi tiga berkas supaya shard CI bisa menyebarnya.
 *
 * Keadaan awal = lab produksi BARU: organisasi 1 (lab pemilik, sekaligus organisasi master) hanya berisi
 * yang ditanam boot (`kemampuan:pastikan`), TANPA standar satu pun dan TANPA data demo; sumber data acuan
 * `db` (render.yaml) dengan versi 1 dari `acuan:impor-awal`. Standar/thermohygro yang belum ada dibuatkan
 * dari nilai master (`PenyediaStandarMaster`, arahan pemilik 11 Des 2026: sistem mengikuti Excel, tidak menahan).
 *
 * Tidak ada penyetelan diam-diam: tanggal berlaku standar tidak dimajukan, rumus/CMC/pembulatan tidak disentuh.
 * Gagal berarti produksi gagal di langkah yang sama; pesan gagalnya memuat langkah + alasan server persis
 * seperti kolom laporan Studio.
 */
trait UjiAlurSatuProfil
{
    use MasukSebagaiAkunStudio;

    /**
     * Bagian ke-`$bagian` (0-based) dari `$jumlah` bagian, bergantian menurut urutan kode profil.
     *
     * @return array<string, array{0: string}>
     */
    protected static function bahanUjiBagian(int $bagian, int $jumlah): array
    {
        $kode = [];

        foreach (glob(dirname(__DIR__, 2).'/database/uji-alur/*.json') ?: [] as $berkas) {
            $kode[] = basename($berkas, '.json');
        }

        sort($kode);

        $daftar = [];

        foreach ($kode as $i => $k) {
            if ($i % $jumlah === $bagian) {
                $daftar[$k] = [$k];
            }
        }

        return $daftar;
    }

    protected function siapkanLabProduksiBaru(): void
    {
        Storage::fake('local');
        Storage::fake('arsip');
        Simulasi::lupakan();

        $this->seed(OrganizationSeeder::class);
        $this->artisan('kemampuan:pastikan')->assertSuccessful();

        SumberAcuan::lupakanCache();
        $this->artisan('acuan:impor-awal')->assertSuccessful();
        config(['acuan.sumber' => 'db']);
    }

    protected function ujiAlurSatuProfil(string $kode): void
    {
        $lab = Organization::query()->orderBy('id')->firstOrFail();
        $pengisi = $this->akunLab($lab, User::ROLE_SUPER_ADMIN, 'sa-uji@lab.test');
        $this->akunLab($lab, User::ROLE_ADMIN, 'admin-kedua@lab.test');

        $r = $this->studio($pengisi, 'POST', '/api/studio/uji/alur', ['profil' => $kode]);
        $r->assertOk();

        $l = $r->json('data.laporan.0');
        $this->assertSame($kode, $l['profil'] ?? null, 'laporan bukan untuk profil yang diminta');
        $this->assertSame('ok', $l['langkah'], "berhenti di langkah {$l['langkah']}: ".($l['pesan'] ?? ''));

        $sertifikat = Certificate::query()->findOrFail($l['sertifikat_id']);
        $this->assertSame("UJI/{$kode}/001", $sertifikat->nomor);
        $this->assertSame(Certificate::STATUS_TERBIT, $sertifikat->status);
        Storage::disk('arsip')->assertExists($sertifikat->pdf_path);
    }
}
