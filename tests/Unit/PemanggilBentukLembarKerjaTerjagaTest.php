<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Penjaga: setiap berkas di app/ (di luar kelas profil sendiri) yang memanggil `bentukLembarKerja(` dan MELAYANI
 * pengguna wajib menerapkan perubahan lembar dari Studio (`PerubahanLembarKerja`), atau tercatat di daftar izin di
 * bawah beserta alasannya. Berkas baru yang lupa menerapkannya membuat label/judul/ulangan Studio tidak sampai ke
 * kamera, templat, atau HP tanpa error apa pun.
 */
class PemanggilBentukLembarKerjaTerjagaTest extends TestCase
{
    /** @var array<string, string> jalur relatif app/ => alasan boleh tanpa PerubahanLembarKerja */
    private const DIIZINKAN = [
        'Console/Commands/BuatRangkaGeometriOcr.php' => 'perintah tooling: geometri formulir cetak dari bentuk asli',
        'Console/Commands/CetakLembarKerjaOcr.php' => 'perintah tooling: cetak lembar dari bentuk asli',
        'Console/Commands/UjiProfilKalibrasi.php' => 'perintah tooling: sapu profil, tidak melayani pengguna',
        'Services/Simulasi/AlurUji.php' => 'simulasi: hanya butuh struktur field, bukan label',
        'Services/Calibration/StandarProfilTertaut.php' => 'tautan standar per profil: memakai kode/kolom, bukan label',
    ];

    public function test_pemanggil_yang_melayani_pengguna_menerapkan_perubahan_lembar_atau_diizinkan(): void
    {
        $akar = dirname(__DIR__, 2).'/app';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($akar, \FilesystemIterator::SKIP_DOTS));
        $pelanggar = [];
        $ditemukan = 0;

        foreach ($iterator as $berkas) {
            if (! str_ends_with((string) $berkas, '.php')) {
                continue;
            }
            $rel = str_replace('\\', '/', substr((string) $berkas, strlen($akar) + 1));
            if (str_starts_with($rel, 'Services/Calibration/Profiles/')) {
                continue; // kelas profil: pendefinisi dan pemanggil dirinya sendiri
            }
            $isi = self::kodeTanpaKomentar((string) file_get_contents((string) $berkas));
            if (preg_match('/(->|::)bentukLembarKerja\(/', $isi) !== 1) {
                continue;
            }
            $ditemukan++;
            if (isset(self::DIIZINKAN[$rel]) || str_contains($isi, 'PerubahanLembarKerja')) {
                continue;
            }
            $pelanggar[] = $rel;
        }

        $this->assertGreaterThan(5, $ditemukan, 'pemindai harus menemukan pemanggil (jalur berubah?)');
        $this->assertSame([], $pelanggar, 'Memanggil bentukLembarKerja( tanpa menerapkan PerubahanLembarKerja dan tanpa daftar izin: '.implode(', ', $pelanggar));
    }

    public function test_daftar_izin_tidak_berisi_berkas_yang_sudah_tidak_ada_atau_tidak_memanggil(): void
    {
        $akar = dirname(__DIR__, 2).'/app/';

        foreach (array_keys(self::DIIZINKAN) as $rel) {
            $this->assertFileExists($akar.$rel, "{$rel} sudah tidak ada: hapus dari daftar izin");
            $this->assertSame(1, preg_match('/(->|::)bentukLembarKerja\(/', self::kodeTanpaKomentar((string) file_get_contents($akar.$rel))), "{$rel} tidak lagi memanggil bentukLembarKerja(: hapus dari daftar izin");
        }
    }

    /** Kode tanpa komentar: sebutan di docblock bukan pemanggilan. */
    private static function kodeTanpaKomentar(string $sumber): string
    {
        $kode = '';
        foreach (token_get_all($sumber) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $kode .= is_array($t) ? $t[1] : $t;
        }

        return $kode;
    }
}
