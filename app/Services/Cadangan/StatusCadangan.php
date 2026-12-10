<?php

namespace App\Services\Cadangan;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Status cadangan terakhir, disimpan di cache (tanpa kedaluwarsa). Cache hilang
 * = status kosong = tangkapan basi menjalankan cadangan lagi; aman.
 */
final class StatusCadangan
{
    public const KUNCI_SUKSES = 'cadangan.db.sukses';

    public const KUNCI_GAGAL = 'cadangan.db.gagal';

    /** Sama dengan `deploy.arsip.awet` di /api/health: driver bukan `local`. */
    public static function diskAwet(): bool
    {
        return config('filesystems.disks.'.config('cadangan.disk').'.driver') !== 'local';
    }

    /** @param array{ukuran:int,sha256:string,tabel:int,baris:int,terenkripsi:bool} $rincian */
    public static function catatSukses(array $rincian): void
    {
        Cache::forever(self::KUNCI_SUKSES, ['waktu' => now()->utc()->toIso8601ZuluString()] + $rincian);
        Cache::forget(self::KUNCI_GAGAL);
    }

    public static function catatGagal(string $jenis): void
    {
        Cache::forever(self::KUNCI_GAGAL, ['waktu' => now()->utc()->toIso8601ZuluString(), 'jenis' => $jenis]);
    }

    /** @return array<string,mixed>|null */
    public static function sukses(): ?array
    {
        try {
            $v = Cache::get(self::KUNCI_SUKSES);
        } catch (Throwable) {
            return null;
        }

        return is_array($v) ? $v : null;
    }

    public static function umurJam(): ?float
    {
        $s = self::sukses();

        return isset($s['waktu']) ? round(Carbon::parse($s['waktu'])->diffInSeconds(now(), true) / 3600, 1) : null;
    }

    /** Basi = belum pernah sukses, atau lebih tua dari `basi_jam`. */
    public static function basi(): bool
    {
        $umur = self::umurJam();

        return $umur === null || $umur > (float) config('cadangan.basi_jam');
    }

    /** Gagal baru-baru ini → tangkapan basi menunggu dulu. */
    public static function sedangJedaGagal(): bool
    {
        try {
            $g = Cache::get(self::KUNCI_GAGAL);
        } catch (Throwable) {
            return false;
        }

        return is_array($g) && isset($g['waktu'])
            && Carbon::parse($g['waktu'])->diffInHours(now(), true) < (float) config('cadangan.jeda_ulang_gagal_jam');
    }

    /**
     * Blok `cadangan` di /api/health. Hanya status: tanpa sha, jalur, atau kunci.
     *
     * @return array{terakhir: ?string, ukuran: ?int, umur_jam: ?float, awet: bool, ok: bool}
     */
    public static function untukHealth(): array
    {
        $awet = self::diskAwet();
        $s = self::sukses();
        $umur = self::umurJam();

        return [
            'terakhir' => $s['waktu'] ?? null,
            'ukuran' => isset($s['ukuran']) ? (int) $s['ukuran'] : null,
            'umur_jam' => $umur,
            'awet' => $awet,
            'ok' => $awet && $umur !== null && $umur <= (float) config('cadangan.ok_maks_jam'),
        ];
    }
}
