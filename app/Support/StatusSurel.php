<?php

namespace App\Support;

/**
 * Blok `surel` di `GET /api/health` (keputusan pemilik 5 Des 2026: lupa sandi harus
 * benar-benar jalan). Menjawab "email lupa sandi/OTP benar-benar terkirim atau tidak"
 * tanpa login dan tanpa dashboard Render.
 *
 * `driver` = transport mailer bawaan (`MAIL_MAILER`) — nama status, bukan rahasia.
 * `siap` = konfigurasinya LENGKAP untuk benar-benar mengirim. Yang TIDAK pernah keluar:
 * host, port, user, sandi, kunci API, alamat pengirim. Nol koneksi ke server surel —
 * endpoint publik ini tidak bisa dipakai membuka sambungan SMTP.
 *
 * `log`/`array` → `siap: false`: email "berhasil" tapi hanya tertulis ke log. Itu
 * persis penyebab dua percobaan lupa sandi gagal 7 Sep 2026 (AGENTS.md).
 */
final class StatusSurel
{
    /** @return array{driver: string, siap: bool} */
    public static function blok(): array
    {
        $nama = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$nama}.transport", $nama);

        return ['driver' => $transport, 'siap' => self::siap($nama) && self::pengirimSah()];
    }

    private static function siap(string $mailer, int $kedalaman = 0): bool
    {
        if ($kedalaman > 2) {
            return false;
        }

        $konfig = (array) config("mail.mailers.{$mailer}", []);
        $transport = (string) ($konfig['transport'] ?? $mailer);

        return match ($transport) {
            'smtp' => filled($konfig['url'] ?? null)
                || (filled($konfig['host'] ?? null) && filled($konfig['port'] ?? null)
                    && filled($konfig['username'] ?? null) && filled($konfig['password'] ?? null)),
            'sendmail' => filled($konfig['path'] ?? null),
            'ses', 'ses-v2' => filled(config('services.ses.key')) && filled(config('services.ses.secret')),
            'postmark' => filled(config('services.postmark.key')) || filled(config('services.postmark.token')),
            'resend' => filled(config('services.resend.key')),
            'mailgun' => filled(config('services.mailgun.secret')) && filled(config('services.mailgun.domain')),
            // Siap bila SALAH SATU anggota yang bukan log/array siap.
            'failover', 'roundrobin' => collect((array) ($konfig['mailers'] ?? []))
                ->contains(fn ($anggota) => self::siap((string) $anggota, $kedalaman + 1)),
            default => false, // log, array, dan transport tak dikenal
        };
    }

    /** Alamat pengirim bawaan Laravel (`hello@example.com`) ditolak kebanyakan server surel. */
    private static function pengirimSah(): bool
    {
        $dari = (string) config('mail.from.address');

        return filter_var($dari, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with($dari, '@example.com');
    }
}
