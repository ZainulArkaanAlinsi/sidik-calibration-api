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
     * @param  array{usang: int, siap: int, gagal: int, alasan?: array<string, int>, batas_anak_mb?: int|null, puncak_anak_mb?: int|null}  $cacah  `alasan` = cacah per kode sebab gagal (tanpa nama/id); `batas_anak_mb` = memory_limit anak terakhir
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
            ...(empty($cacah['alasan']) ? [] : ['alasan' => $cacah['alasan']]),
            ...(empty($cacah['batas_anak_mb']) ? [] : ['batas_anak_mb' => (int) $cacah['batas_anak_mb']]),
            ...(empty($cacah['puncak_anak_mb']) ? [] : ['puncak_anak_mb' => (int) $cacah['puncak_anak_mb']]),
        ], JSON_THROW_ON_ERROR);

        @file_put_contents($path, $isi, LOCK_EX);
    }

    /**
     * @return array{ada: bool, usang: int|null, siap: int|null, gagal: int|null, selesai?: bool, diperbarui?: string, alasan?: array<string, int>, batas_anak_mb?: int, puncak_anak_mb?: int}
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
            ...self::alasan($d['alasan'] ?? null),
            ...(is_int($d['batas_anak_mb'] ?? null) && $d['batas_anak_mb'] > 0 ? ['batas_anak_mb' => $d['batas_anak_mb']] : []),
            ...(is_int($d['puncak_anak_mb'] ?? null) && $d['puncak_anak_mb'] > 0 ? ['puncak_anak_mb' => $d['puncak_anak_mb']] : []),
        ];
    }

    /**
     * Cacah tersimpan untuk langkah induk berikutnya (entrypoint menjalankan tiap langkah sebagai proses sendiri).
     *
     * @return array{usang: int, siap: int, gagal: int, alasan: array<string, int>, batas_anak_mb: int|null, puncak_anak_mb: int|null}
     */
    public static function bacaCacah(?string $path = null): array
    {
        $h = self::untukHealth($path);

        return [
            'usang' => (int) ($h['usang'] ?? 0),
            'siap' => (int) ($h['siap'] ?? 0),
            'gagal' => (int) ($h['gagal'] ?? 0),
            'alasan' => $h['alasan'] ?? [],
            'batas_anak_mb' => $h['batas_anak_mb'] ?? null,
            'puncak_anak_mb' => $h['puncak_anak_mb'] ?? null,
        ];
    }

    /**
     * Cacah per kode sebab gagal, hanya bila ada. Kunci disaring ulang `[a-z0-9_]` (berkas bisa ditulis versi lain).
     *
     * @return array{alasan?: array<string, int>}
     */
    private static function alasan(mixed $a): array
    {
        if (! is_array($a)) {
            return [];
        }

        $hasil = [];

        foreach ($a as $k => $n) {
            if (is_string($k) && preg_match('/^[a-z0-9_]{1,48}$/', $k) === 1 && is_int($n) && $n > 0) {
                $hasil[$k] = $n;
            }
        }

        return $hasil === [] ? [] : ['alasan' => $hasil];
    }
}
