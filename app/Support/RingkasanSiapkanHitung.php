<?php

namespace App\Support;

use JsonException;

/**
 * Ringkasan `studio:siapkan-hitung --hanya-usang` (jalan di latar belakang saat boot) untuk `GET /api/health`.
 *
 * Paket gratis Render tanpa shell: ini satu-satunya cara melihat dari luar apakah cache model hitung
 * sudah terkini. Hanya cacah — tanpa nama workbook, id, sha, atau sandi. Satu berkas kecil, nol query.
 */
final class RingkasanSiapkanHitung
{
    public static function path(): string
    {
        return storage_path('app/studio-hitung-ringkasan.json');
    }

    /**
     * @param  array{usang: int, siap: int, gagal: int}  $cacah
     */
    public static function tulis(array $cacah, bool $selesai, ?string $path = null): void
    {
        $path ??= self::path();
        $isi = json_encode([
            'usang' => max(0, $cacah['usang']),
            'siap' => max(0, $cacah['siap']),
            'gagal' => max(0, $cacah['gagal']),
            'selesai' => $selesai,
            'diperbarui' => gmdate('c'),
        ], JSON_THROW_ON_ERROR);

        @file_put_contents($path, $isi, LOCK_EX);
    }

    /**
     * @return array{ada: bool, usang: int|null, siap: int|null, gagal: int|null, selesai?: bool, diperbarui?: string}
     */
    public static function untukHealth(?string $path = null): array
    {
        $path ??= self::path();
        $kosong = ['ada' => false, 'usang' => null, 'siap' => null, 'gagal' => null];

        if (! is_file($path)) {
            return $kosong;
        }

        try {
            $d = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $kosong;
        }

        if (! is_array($d)) {
            return $kosong;
        }

        return [
            'ada' => true,
            'usang' => (int) ($d['usang'] ?? 0),
            'siap' => (int) ($d['siap'] ?? 0),
            'gagal' => (int) ($d['gagal'] ?? 0),
            'selesai' => (bool) ($d['selesai'] ?? false),
            'diperbarui' => (string) ($d['diperbarui'] ?? ''),
        ];
    }
}
