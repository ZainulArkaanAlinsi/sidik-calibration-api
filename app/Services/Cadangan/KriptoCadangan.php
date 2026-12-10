<?php

namespace App\Services\Cadangan;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Enkripsi berkas cadangan per potongan 1 MiB dengan Encrypter Laravel
 * (AES + MAC). Satu potongan = satu baris teks; memori ~ beberapa MiB berapa
 * pun ukuran berkas.
 *
 * Tiap potongan membawa nomor urut dan penanda terakhir DI DALAM isi
 * terenkripsi, jadi potongan yang ditukar, dihapus, atau berkas yang dipotong
 * terdeteksi saat dekripsi.
 */
final class KriptoCadangan
{
    public const KEPALA = "SIDIKCADANGAN1\n";

    private const BLOK = 1_048_576;

    public static function enkripsier(?string $kunciKhusus = null): Encrypter
    {
        $kunci = ($kunciKhusus !== null && $kunciKhusus !== '') ? $kunciKhusus : (string) config('app.key');
        if (str_starts_with($kunci, 'base64:')) {
            $kunci = base64_decode(substr($kunci, 7), true) ?: '';
        }
        $cipher = (string) config('app.cipher', 'AES-256-CBC');

        if ($kunci === '' || ! Encrypter::supported($kunci, $cipher)) {
            throw new RuntimeException('Kunci enkripsi cadangan (CADANGAN_KUNCI/APP_KEY) kosong atau tidak valid.');
        }

        return new Encrypter($kunci, $cipher);
    }

    public static function enkripsi(string $dari, string $ke, Encrypter $e): void
    {
        $in = fopen($dari, 'rb');
        $out = fopen($ke, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException('Tidak bisa membuka berkas untuk enkripsi.');
        }

        try {
            fwrite($out, self::KEPALA);
            $i = 0;
            $sekarang = (string) fread($in, self::BLOK);
            do {
                $berikut = (string) fread($in, self::BLOK);
                $akhir = $berikut === '';
                $baris = $e->encrypt(pack('NC', $i, $akhir ? 1 : 0).$sekarang, false)."\n";
                if (fwrite($out, $baris) === false) {
                    throw new RuntimeException('Gagal menulis berkas terenkripsi (disk penuh?).');
                }
                $i++;
                $sekarang = $berikut;
            } while (! $akhir);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    public static function dekripsi(string $dari, string $ke, Encrypter $e): void
    {
        $in = fopen($dari, 'rb');
        $out = fopen($ke, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException('Tidak bisa membuka berkas untuk dekripsi.');
        }

        try {
            if (fgets($in) !== self::KEPALA) {
                throw new RuntimeException('Bukan berkas cadangan terenkripsi Sidik.');
            }
            $i = 0;
            $selesai = false;
            while (($baris = fgets($in)) !== false) {
                if ($selesai) {
                    throw new RuntimeException('Cadangan rusak: ada data sesudah potongan terakhir.');
                }
                try {
                    $isi = $e->decrypt(rtrim($baris, "\n"), false);
                } catch (DecryptException) {
                    throw new RuntimeException('Dekripsi gagal: kunci salah atau berkas rusak.');
                }
                $kepala = unpack('Nurut/Cakhir', substr($isi, 0, 5));
                if ($kepala['urut'] !== $i) {
                    throw new RuntimeException('Cadangan rusak: urutan potongan tidak sesuai.');
                }
                fwrite($out, substr($isi, 5));
                $selesai = $kepala['akhir'] === 1;
                $i++;
            }
            if (! $selesai) {
                throw new RuntimeException('Cadangan terpotong: potongan terakhir tidak ada.');
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }
}
