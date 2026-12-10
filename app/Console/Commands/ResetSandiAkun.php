<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Pulihkan akun yang sandinya lupa — jalur terakhir, dijalankan orang yang
 * memegang shell server (mis. Render Shell).
 *
 * Dibutuhkan karena `/forgot-password` bergantung pada email keluar (di
 * produksi bisa saja `MAIL_MAILER=log`), dan `akun:super-admin` sengaja
 * menolak email yang sudah ada.
 *
 * Yang disentuh HANYA sandi dan token: role, status, dan organisasi tidak
 * berubah. Sandi baru acak 32 karakter, dicetak SEKALI mentah ke layar, tidak
 * disimpan polos dan tidak masuk log maupun audit.
 *
 * Jejak audit: satu baris `audit_logs` (`users`, `diubah`, `changed_by` null
 * karena tidak ada pengguna login di command) bertanda `jalur`. Penulisan model
 * dibungkus `User::tanpaAudit()` lalu dicatat tangan SEKALI, supaya tidak ada
 * dua baris untuk satu peristiwa (pola `AuthController::gantiSandi`).
 */
class ResetSandiAkun extends Command
{
    public const JALUR = 'artisan akun:reset-sandi';

    protected $signature = 'akun:reset-sandi
        {login : email atau ID pegawai akun yang sandinya direset}
        {--force : lewati konfirmasi (buat shell non-interaktif)}';

    protected $description = 'Setel ulang sandi satu akun (sandi acak dicetak sekali) dan cabut semua tokennya.';

    public function handle(): int
    {
        $login = trim((string) $this->argument('login'));
        $akun = $this->cariAkun($login);

        if ($akun === null) {
            $this->error('Akun tidak ditemukan.');

            return self::FAILURE;
        }

        if ($akun->organization_id === null) {
            // Tanpa organisasi, audit tidak bisa ditulis — dan perubahan sandi
            // tanpa jejak lebih berbahaya daripada yang gagal.
            $this->error('Akun tidak punya organisasi, jejak audit tidak bisa ditulis. Tidak disentuh.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("  Nama      : {$akun->name}");
        $this->line("  Email     : {$akun->email}");
        $this->line("  Role      : {$akun->role}");
        $this->line("  Status    : {$akun->status}");
        $this->line('  Organisasi: '.($akun->organization?->name ?? '#'.$akun->organization_id));
        $this->newLine();

        if (! $this->option('force') && ! $this->confirm(
            'Setel ulang sandi akun ini dan cabut semua sesinya?',
            false,
        )) {
            $this->line('Dibatalkan. Tidak ada yang diubah.');

            return self::FAILURE;
        }

        $sandi = $this->buatSandi();

        $dicabut = DB::transaction(function () use ($akun, $sandi): int {
            // Cast `hashed` di model yang menge-hash.
            User::tanpaAudit(fn () => $akun->forceFill(['password' => $sandi])->save());

            $jumlah = $akun->tokens()->delete();

            $akun->catatAudit(
                AuditLog::ACTION_DIUBAH,
                ['password' => '[disensor]'],
                ['password' => '[disensor]', 'jalur' => self::JALUR, 'token_dicabut' => $jumlah],
                'Sandi disetel ulang lewat '.self::JALUR.'; semua token dicabut.',
            );

            return $jumlah;
        });

        $this->info("Sandi {$akun->email} disetel ulang; {$dicabut} sesi dicabut.");
        $this->cetakSandi($sandi);

        return self::SUCCESS;
    }

    /** Acak 32 karakter; sengaja bisa ditimpa agar test bisa memakai sandi deterministik. */
    protected function buatSandi(): string
    {
        return Str::password(32);
    }

    private function cariAkun(string $login): ?User
    {
        if ($login === '') {
            return null;
        }

        // Aturan yang sama dengan `AuthController`: ada '@' → email.
        $kueri = str_contains($login, '@')
            ? User::query()->whereRaw('LOWER(email) = ?', [Str::lower($login)])
            : User::query()->where('employee_id', $login);

        $hasil = $kueri->limit(2)->get();

        // Dua baris cocok = ambigu; jangan menebak akun mana.
        return $hasil->count() === 1 ? $hasil->first() : null;
    }

    private function cetakSandi(string $sandi): void
    {
        $this->newLine();
        $this->warn('Sandi baru — SALIN SEKARANG, cuma dicetak sekali:');
        // MENTAH: `line()` memakan `\` sebelum `<` (lihat BuatAkunSuperAdmin).
        $this->output->writeln('  '.$sandi, OutputInterface::OUTPUT_RAW);
        $this->warn('Ganti lewat aplikasi sesudah masuk.');
    }
}
