<?php

namespace App\Support;

use App\Models\Organization;

/**
 * Setelan seluruh-server yang bisa diubah dari Sidik Studio tanpa deploy.
 *
 * ## Penyimpanan
 *
 * Tanpa tabel baru: `organizations.settings['setelan_studio']` milik organisasi
 * PERTAMA (`orderBy('id')`, konvensi yang sama dengan halaman publik). Kuota Gemini
 * dan versi minimum aplikasi berlaku untuk seluruh server, bukan per lab, dan
 * Studio hanya punya satu akun. Kunci ini TIDAK ada di `SETTINGS_API`
 * `OrganizationController`, jadi `PUT /organization` biasa menolaknya.
 *
 * ## Urutan nilai
 *
 * override Studio (bila ada) > env (`config/services.php`) > bawaan kode.
 * Tidak ada override = perilaku persis seperti sebelum fitur ini.
 *
 * ## Batas biaya (keputusan pemilik 11 Des 2026)
 *
 * [GEMINI_BULANAN_MAKS] = 270 panggilan Gemini per bulan (~Rp20rb). Batas ini
 * dijepit di SINI, pada nilai efektif apa pun sumbernya (env maupun Studio), dan
 * dipakai `PembacaLembarGemini`. Menaikkannya butuh PR kode, bukan klik di Studio.
 * Kuota harian dijepit ke angka yang sama.
 */
final class SetelanStudio
{
    public const KUNCI = 'setelan_studio';

    /** Batas keras panggilan Gemini per bulan. JANGAN dinaikkan tanpa keputusan pemilik. */
    public const GEMINI_BULANAN_MAKS = 270;

    /** Kunci setelan Gemini yang boleh dioverride. */
    public const GEMINI_ANGKA = ['kuota_bulanan', 'kuota_harian'];

    public const GEMINI_BOOL = ['baca_ganda', 'pindai_semantik', 'pindai_baca_ulang'];

    /** Env yang jadi bawaan tiap kunci (untuk label di Studio). */
    public const GEMINI_ENV = [
        'kuota_bulanan' => 'GEMINI_KUOTA_BULANAN',
        'kuota_harian' => 'GEMINI_KUOTA_HARIAN',
        'baca_ganda' => 'GEMINI_BACA_GANDA',
        'pindai_semantik' => 'GEMINI_PINDAI_SEMANTIK',
        'pindai_baca_ulang' => 'GEMINI_PINDAI_BACA_ULANG',
    ];

    public static function pangkal(): ?Organization
    {
        return Organization::query()->orderBy('id')->first();
    }

    /** @return array<string, mixed> seluruh override (kosong = tidak ada). */
    public static function semua(?Organization $pangkal = null): array
    {
        // Galat membaca DB (tabel belum ada, koneksi putus) = tanpa override: bawaan env tetap jalan.
        try {
            $pangkal ??= self::pangkal();
        } catch (\Throwable) {
            return [];
        }
        $nilai = $pangkal?->settings[self::KUNCI] ?? [];

        return is_array($nilai) ? $nilai : [];
    }

    /**
     * Override Gemini mentah (tanpa env, tanpa jepit); null = tidak ada override.
     */
    public static function overrideGemini(string $kunci): int|bool|null
    {
        $g = self::semua()['gemini'] ?? null;
        if (! is_array($g) || ! array_key_exists($kunci, $g)) {
            return null;
        }

        $v = $g[$kunci];

        if (in_array($kunci, self::GEMINI_ANGKA, true)) {
            return is_int($v) ? max(0, $v) : null;
        }

        return is_bool($v) ? $v : null;
    }

    /** Kuota bulanan efektif: override > env, DIJEPIT ke [GEMINI_BULANAN_MAKS]. */
    public static function kuotaBulanan(): int
    {
        $nilai = self::overrideGemini('kuota_bulanan');
        $nilai = is_int($nilai) ? $nilai : (int) config('services.gemini.kuota_bulanan', 0);

        return min(self::GEMINI_BULANAN_MAKS, max(0, $nilai));
    }

    /** Kuota harian efektif: override > env; dijepit ke batas bulanan keras. */
    public static function kuotaHarian(): int
    {
        $nilai = self::overrideGemini('kuota_harian');
        $nilai = is_int($nilai) ? $nilai : (int) config('services.gemini.kuota_harian', 0);

        return min(self::GEMINI_BULANAN_MAKS, max(0, $nilai));
    }

    /** Saklar boolean Gemini efektif: override > env (config). */
    public static function geminiNyala(string $kunci, bool $bawaan = true): bool
    {
        $nilai = self::overrideGemini($kunci);

        return is_bool($nilai)
            ? $nilai
            : filter_var(config('services.gemini.'.$kunci, $bawaan), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Versi minimum / wajib update untuk satu aplikasi (`lab` | `studio`).
     * Bawaan: tanpa minimum, tidak wajib (perilaku lama).
     *
     * @return array{versi_minimum: ?string, wajib_update: bool}
     */
    public static function versiAplikasi(string $aplikasi): array
    {
        $v = self::semua()['versi'][$aplikasi] ?? [];
        $v = is_array($v) ? $v : [];
        $min = $v['versi_minimum'] ?? null;

        return [
            'versi_minimum' => is_string($min) && $min !== '' ? $min : null,
            'wajib_update' => ($v['wajib_update'] ?? false) === true,
        ];
    }
}
