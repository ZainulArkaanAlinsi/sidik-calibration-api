<?php

namespace App\Services\Studio;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sidik Studio dipakai SEMUA super admin AKTIF sebuah lab (keputusan pemilik 9 Des
 * 2026, menggantikan K-50-12 "satu akun `STUDIO_AKUN`"). Satu-satunya tempat yang
 * menjawab "siapa boleh memegang token Studio" dan "token ini token Studio?", dipakai
 * login, gerbang rute, dan aturan sel terkunci — supaya tiga tempat itu tidak bisa
 * berbeda pendapat. Env `STUDIO_AKUN` tidak lagi dibaca keputusan akses.
 */
final class AkunStudio
{
    public const ABILITY = 'studio';

    /**
     * Akun ini BOLEH memegang token Studio? Peran `super_admin` dan status aktif
     * (pelanggan, admin, teknisi, viewer, akun nonaktif/pending: tidak). Diperiksa tiap
     * request, jadi peran dicabut atau akun dinonaktifkan = Studio tertutup seketika.
     * Isolasi lab tetap lewat `organization_id` di tiap controller.
     */
    public static function cocok(?User $user): bool
    {
        return $user !== null
            && $user->status === User::STATUS_AKTIF
            && $user->role === User::ROLE_SUPER_ADMIN;
    }

    /**
     * Token Sanctum yang SUNGGUHAN memuat ability `studio`.
     *
     * Wildcard `['*']` (token lab lama) dan `TransientToken` (sesi panel)
     * sengaja TIDAK dihitung walau `can('studio')` meloloskan keduanya — token
     * lab tidak pernah boleh membuka Studio. Pembedanya: token Studio TIDAK
     * memuat `internal` (wildcard memuat semuanya), sehingga token yang
     * dikeluarkan login Studio tidak pernah ikut membuka rute lab.
     */
    /**
     * Boleh MASUK Studio untuk kerja bareng (keputusan pemilik 15 Des 2026): semua akun
     * lab aktif yang bisa mengubah. Hak penuh tetap `cocok()` = super admin saja.
     */
    public static function bisaMasuk(?User $user): bool
    {
        return $user !== null
            && $user->status === User::STATUS_AKTIF
            && in_array($user->role, [User::ROLE_ADMIN, User::ROLE_TEKNISI, User::ROLE_SUPER_ADMIN], true);
    }

    public static function tokenStudio(mixed $token): bool
    {
        if (! $token instanceof PersonalAccessToken) {
            return false;
        }

        return $token->can(self::ABILITY) && ! $token->can('internal');
    }

    /** Akun Studio yang sedang memegang token Studio — dasar "hak penuh" (sel terkunci, dst.). */
    public static function hakPenuh(?User $user): bool
    {
        return $user !== null
            && self::cocok($user)
            && self::tokenStudio($user->currentAccessToken());
    }
}
