<?php

namespace App\Support;

use App\Services\Acuan\ParameterKeputusanMetode;
use DateTimeInterface;
use RuntimeException;

/**
 * Saklar "Tahan standar kedaluwarsa" (keputusan pemilik 11 Des 2026).
 *
 * Standar yang sertifikatnya sudah lewat tanggal berlaku TIDAK menahan perhitungan
 * maupun sertifikat; hasilnya diberi peringatan [KODE_PERINGATAN] dan lab
 * memperpanjang tanggalnya di Studio (Data Acuan untuk tabel acuan, Standar untuk
 * `standards.berlaku_sampai`). Pilihan `tahan` mengembalikan perilaku lama.
 *
 * Satu pintu untuk semua penjaga kedaluwarsa (validator, request, Sieve, Piston Volume)
 * supaya satu saklar menentukan semuanya.
 */
final class StandarKedaluwarsa
{
    public const KUNCI = 'standar.tahan_kedaluwarsa';

    public const PILIHAN_TAHAN = 'tahan';

    public const KODE_PERINGATAN = 'standar_kedaluwarsa';

    /** Apakah standar kedaluwarsa harus MENAHAN pada tanggal kalibrasi ini (`null` = hari ini). */
    public static function menahan(DateTimeInterface|string|null $tanggal = null): bool
    {
        $registri = app(ParameterKeputusanMetode::class);

        try {
            return $registri->nilai(self::KUNCI, $tanggal) === self::PILIHAN_TAHAN;
        } catch (RuntimeException) {
            // Tanggal kiriman klien yang bukan Y-m-d: biar validasi `date` yang menjawabnya, bukan 500 di sini.
            return $registri->nilai(self::KUNCI) === self::PILIHAN_TAHAN;
        }
    }

    /**
     * @return array{kode: string, pesan: string}
     */
    public static function peringatan(string $nama, string $berlakuSampai, string $tanggalKalibrasi): array
    {
        return [
            'kode' => self::KODE_PERINGATAN,
            'pesan' => sprintf(
                'Standar "%s" berlaku sampai %s, sedangkan sesi ini dikalibrasi %s — kedaluwarsa pada tanggal kalibrasi. '
                .'Perhitungan dan sertifikat tetap jalan (saklar "Tahan standar kedaluwarsa" mati); perpanjang atau koreksi '
                .'tanggal sertifikat standar ini di Studio supaya peringatan hilang.',
                $nama, $berlakuSampai, $tanggalKalibrasi,
            ),
        ];
    }
}
