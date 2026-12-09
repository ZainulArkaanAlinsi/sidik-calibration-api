<?php

namespace App\Support;

use JsonException;

/**
 * Hasil `acuan:impor-awal --dry-run --ringkasan-json=...` yang ditulis saat
 * boot container dan dibaca `GET /api/health`.
 *
 * Paket gratis Render tidak punya shell, jadi ini satu-satunya cara melihat
 * keadaan data acuan produksi dari luar. Isinya cuma status per paket
 * (profil, organization_id, status) — tanpa isi data, dan sha256 dipotong 12
 * karakter. Tanpa query database: hanya membaca satu berkas kecil.
 */
final class RingkasanAcuanDryRun
{
    public static function path(): string
    {
        return storage_path('app/acuan-dry-run.json');
    }

    /**
     * Blok kecil untuk /health. Berkas hilang/rusak → `['ada' => false]`.
     * Jangan memakai kata status "ok" di sini: pemantau uptime mencari
     * `"status":"ok"` di seluruh respons.
     *
     * @return array<string, mixed>
     */
    public static function untukHealth(?string $path = null): array
    {
        $path ??= self::path();

        if (! is_file($path)) {
            return ['ada' => false];
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['ada' => false];
        }

        if (! is_array($data) || ! isset($data['hitung']) || ! is_array($data['hitung'])) {
            return ['ada' => false];
        }

        $beda = [];
        foreach ((array) ($data['paket'] ?? []) as $p) {
            if (is_array($p) && in_array($p['status'] ?? null, ['beda', 'galat'], true)) {
                $beda[] = ($p['profil'] ?? '?').'#'.($p['organisasi_id'] ?? '?').':'.$p['status'];
            }
        }

        return [
            'ada' => true,
            'kode' => $data['kode'] ?? null,
            'selesai' => $data['selesai'] ?? null,
            'hitung' => $data['hitung'],
            'beda' => array_slice($beda, 0, 50),
        ];
    }
}
