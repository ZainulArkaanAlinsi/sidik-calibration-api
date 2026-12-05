<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Penanda data simulasi produksi (keputusan pemilik 5 Des 2026).
 *
 * Satu tempat yang menjawab "baris/penerima/permintaan ini milik simulasi?",
 * dipakai pagar push, surel, dan layanan AI luar
 * (`App\Providers\SimulasiServiceProvider`) serta pembersih.
 *
 * Penandanya DUA dan sengaja berlapis: domain surel `.invalid` (RFC 2606, tidak
 * pernah terkirim) dan organisasi `SIMULASI` yang ditandai di `settings`.
 * Nama saja tidak cukup: organisasi asli bisa saja dinamai apa pun lewat panel,
 * jadi pembersih hanya percaya baris yang nama DAN penanda settings-nya cocok.
 */
final class Simulasi
{
    public const NAMA_ORGANISASI = 'SIMULASI';

    public const DOMAIN = 'simulasi.invalid';

    public const AWALAN = 'SIM-';

    /** Kunci di `organizations.settings` yang menandai organisasi simulasi. */
    public const KUNCI_PENANDA = 'simulasi_produksi';

    /** Hasil pencarian organisasi, disimpan per proses (worker hidup lama → `lupakan()`). */
    private static ?int $organisasiId = null;

    private static bool $sudahDicari = false;

    public static function aktif(): bool
    {
        return (string) config('simulasi.token', '') !== '';
    }

    public static function organisasi(): ?Organization
    {
        return Organization::withTrashed()
            ->where('nama', self::NAMA_ORGANISASI)
            ->get()
            ->first(fn (Organization $org) => (bool) (($org->settings ?? [])[self::KUNCI_PENANDA] ?? false));
    }

    public static function organisasiId(): ?int
    {
        if (! self::$sudahDicari) {
            self::$organisasiId = self::organisasi()?->getKey();
            self::$sudahDicari = true;
        }

        return self::$organisasiId;
    }

    public static function lupakan(): void
    {
        self::$organisasiId = null;
        self::$sudahDicari = false;
    }

    public static function adalahAlamat(?string $email): bool
    {
        return $email !== null && Str::endsWith(Str::lower(trim($email)), '@'.self::DOMAIN);
    }

    public static function adalahPengguna(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (self::adalahAlamat($user->email)) {
            return true;
        }

        $id = self::organisasiId();

        return $id !== null && (int) $user->organization_id === $id;
    }

    /**
     * Penerima notifikasi milik simulasi? Model apa pun yang punya `email`
     * ber-domain simulasi, pengguna organisasi simulasi, atau penerima anonim
     * (`Notification::route`) yang salah satu alamatnya simulasi.
     */
    public static function adalahPenerima(object $notifiable): bool
    {
        if ($notifiable instanceof User) {
            return self::adalahPengguna($notifiable);
        }

        if ($notifiable instanceof AnonymousNotifiable) {
            foreach ($notifiable->routes as $rute) {
                foreach ((array) $rute as $kunci => $nilai) {
                    if (self::adalahAlamat(is_string($kunci) ? $kunci : null) || self::adalahAlamat(is_string($nilai) ? $nilai : null)) {
                        return true;
                    }
                }
            }

            return false;
        }

        $email = data_get($notifiable, 'email');

        if (is_string($email) && self::adalahAlamat($email)) {
            return true;
        }

        $id = self::organisasiId();
        $org = data_get($notifiable, 'organization_id');

        return $id !== null && $org !== null && (int) $org === $id;
    }

    /** Permintaan HTTP yang sedang berjalan dikirim akun simulasi? */
    public static function permintaanDariSimulasi(): bool
    {
        if (! app()->bound('request')) {
            return false;
        }

        $user = request()->user() ?? Auth::guard('sanctum')->user();

        return $user instanceof User && self::adalahPengguna($user);
    }
}
