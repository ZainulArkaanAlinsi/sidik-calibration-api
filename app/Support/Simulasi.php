<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
            ->first(fn (Organization $org) => self::adalahOrganisasi($org));
    }

    /**
     * Antrean khusus job sertifikat simulasi. Worker produksi hanya membaca
     * `default`, jadi job di sini tidak pernah merender PDF dan tidak pernah
     * menyerobot antrean sertifikat sungguhan (satu worker, ±45 s per PDF).
     */
    public const ANTREAN = 'simulasi';

    public static function organisasiId(): ?int
    {
        // Hanya hasil KETEMU yang diingat. Hasil kosong dicari ulang: worker
        // berumur panjang yang pernah melihat "belum ada" tidak boleh terus
        // menganggap organisasi simulasi tidak ada sesudah `siapkan`.
        if (! self::$sudahDicari) {
            self::$organisasiId = self::organisasi()?->getKey();
            self::$sudahDicari = self::$organisasiId !== null;
        }

        return self::$organisasiId;
    }

    public static function adalahOrganisasi(?Organization $org): bool
    {
        return $org !== null
            && $org->nama === self::NAMA_ORGANISASI
            && (bool) (($org->settings ?? [])[self::KUNCI_PENANDA] ?? false);
    }

    /**
     * Baris sertifikat sesi simulasi yang dipesan `NomorSertifikat::pesan()`
     * (status `gagal`, tanpa PDF) ditandai `menunggu_generate`: memang menunggu
     * dan tidak pernah dirender, jadi tidak memunculkan tombol "Terbitkan ulang".
     */
    public static function parkirSertifikat(int $calibrationSessionId): void
    {
        if (! self::sesi($calibrationSessionId)) {
            return;
        }

        DB::table('certificates')
            ->where('calibration_session_id', $calibrationSessionId)
            ->where('status', 'gagal')
            ->whereNull('pdf_path')
            ->update(['status' => 'menunggu_generate', 'updated_at' => now()]);
    }

    /**
     * Sertifikat sesi simulasi ini dirender jadi PDF? Saklar `simulasi.render_pdf`
     * (bawaan nyala) dan batas subset `simulasi.render_maks` (0 = semua; PDF yang
     * sudah ada dihitung, jadi percobaan ulang sertifikat yang sama tetap boleh).
     */
    public static function renderPdf(int $calibrationSessionId): bool
    {
        if (! config('simulasi.render_pdf', true)) {
            return false;
        }

        $maks = (int) config('simulasi.render_maks', 0);

        if ($maks <= 0) {
            return true;
        }

        $id = self::organisasiId();
        $sudah = DB::table('certificates')->where('organization_id', $id)->whereNotNull('pdf_path')->count();
        $miliknya = DB::table('certificates')->where('calibration_session_id', $calibrationSessionId)->whereNotNull('pdf_path')->exists();

        return $miliknya || $sudah < $maks;
    }

    /** Sesi kalibrasi ini milik organisasi simulasi? */
    public static function sesi(int $calibrationSessionId): bool
    {
        $id = self::organisasiId();

        return $id !== null && (int) DB::table('calibration_sessions')->where('id', $calibrationSessionId)->value('organization_id') === $id;
    }

    /**
     * Saring baris organisasi simulasi dari sebuah kueri (kolom `organization_id`
     * atau `organizations.id`). Tanpa organisasi simulasi: kueri tidak diubah.
     *
     * @template T of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  T  $kueri
     * @return T
     */
    public static function kecualikan($kueri, string $kolom)
    {
        $id = self::organisasiId();

        if ($id === null) {
            return $kueri;
        }

        return $kueri->where(fn ($q) => $q->where($kolom, '!=', $id)->orWhereNull($kolom));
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

    /**
     * Uji alur penuh sedang berjalan (`App\Services\Simulasi\AlurUji`): semua yang
     * keluar server (push, surel, HTTP luar) ditahan, TERMASUK untuk akun lab
     * sungguhan yang menjadi pengisi/penyetuju data uji. Bersifat per proses dan
     * hanya menyala selama blok [dalamUjiAlur].
     */
    private static bool $ujiAlurBerjalan = false;

    /**
     * @template T
     *
     * @param  callable(): T  $kerja
     * @return T
     */
    public static function dalamUjiAlur(callable $kerja): mixed
    {
        $sebelum = self::$ujiAlurBerjalan;
        self::$ujiAlurBerjalan = true;

        try {
            return $kerja();
        } finally {
            self::$ujiAlurBerjalan = $sebelum;
        }
    }

    public static function ujiAlurBerjalan(): bool
    {
        return self::$ujiAlurBerjalan;
    }

    /** Permintaan HTTP yang sedang berjalan dikirim akun simulasi? */
    public static function permintaanDariSimulasi(): bool
    {
        if (self::$ujiAlurBerjalan) {
            return true;
        }

        if (! app()->bound('request')) {
            return false;
        }

        $user = request()->user() ?? Auth::guard('sanctum')->user();

        return $user instanceof User && self::adalahPengguna($user);
    }
}
