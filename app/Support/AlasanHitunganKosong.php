<?php

namespace App\Support;

/**
 * Susunan pengukuran yang menyimpan pembacaan tetapi tidak menghasilkan satu hitungan pun DAN tidak
 * menyebut titik mana pun yang tertahan = kegagalan senyap (simulasi produksi 11 Des 2026: "tidak satu
 * pun titik terhitung" tanpa alasan). Server wajib selalu menyebut alasannya; kalau profil tidak
 * menyebutnya, setiap titik yang punya pembacaan dilaporkan dengan alasan umum yang jujur.
 */
final class AlasanHitunganKosong
{
    /**
     * @param  array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}  $susunan
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    public static function lengkapi(array $susunan): array
    {
        if ($susunan['mentah'] === [] || $susunan['hitungan'] !== [] || $susunan['belum_dihitung'] !== []) {
            return $susunan;
        }

        $titik = collect($susunan['mentah'])->pluck('titik_ke')->filter(fn ($t) => $t !== null)->unique()->sort()->values();

        $susunan['belum_dihitung'] = $titik->map(fn ($t): array => [
            'titik_ke' => (int) $t,
            'alasan' => 'Pembacaan tersimpan tetapi profil alat ini tidak menghasilkan hitungan dan tidak menyebut '
                .'penyebabnya (data pendukung seperti standar, CMC, atau tabel acuan belum lengkap, atau isian titik belum cukup). '
                .'Periksa standar yang dipilih dan baris kemampuan kalibrasi alat ini.',
        ])->all();

        return $susunan;
    }
}
