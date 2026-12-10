<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Rules\SandiMuatBcrypt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Pulihkan sandi lewat environment saat boot — buat hosting tanpa shell
 * (Render Free), di mana `akun:reset-sandi` tidak bisa dijalankan.
 *
 * Aturan boot (seperti `akun:admin`): semua salah-setel DILAPORKAN lalu
 * pulang SUKSES, karena boot tidak boleh mati gara-gara variabel salah ketik.
 * Pengecualian tak terduga dibiarkan jatuh.
 *
 * Idempoten: bila sandi di environment sudah cocok dengan hash akun, tidak ada
 * yang berubah dan token TIDAK dicabut lagi — jadi variabel yang lupa dihapus
 * tidak mengusir sesi tiap restart. Role dan status tidak disentuh. Sandi
 * tidak pernah dicetak, di-log, atau masuk audit.
 */
class PulihkanSandiEnv extends Command
{
    public const JALUR = 'env PULIHKAN_SANDI';

    protected $signature = 'akun:pulihkan-sandi-env';

    protected $description = 'Setel sandi satu akun dari PULIHKAN_SANDI_LOGIN/PULIHKAN_SANDI_BARU (boot, idempoten).';

    public function handle(): int
    {
        $login = trim((string) config('seeding.pulihkan_sandi.login'));
        $sandi = (string) config('seeding.pulihkan_sandi.sandi');

        if ($login === '' || $sandi === '') {
            $this->info('Pemulihan sandi: tidak disetel.');

            return self::SUCCESS;
        }

        $akun = $this->cariAkun($login);

        if ($akun === null) {
            $this->warn('Pemulihan sandi: akun tidak ditemukan. Tidak ada yang diubah.');
            Log::warning('akun:pulihkan-sandi-env: akun tidak ditemukan untuk login yang disetel; tidak ada yang diubah.');

            return self::SUCCESS;
        }

        if ($akun->organization_id === null) {
            $this->warn('Pemulihan sandi: akun tanpa organisasi, audit tidak bisa ditulis. Tidak diubah.');
            Log::warning('akun:pulihkan-sandi-env: akun tanpa organisasi; tidak diubah.');

            return self::SUCCESS;
        }

        if (Hash::check($sandi, (string) $akun->password)) {
            $this->info('Pemulihan sandi: sudah sesuai, tidak diubah.');

            return self::SUCCESS;
        }

        // Aturan SAMA dengan `GantiSandiSendiriRequest`.
        $validator = Validator::make(['sandi' => $sandi], [
            'sandi' => ['required', 'string', new SandiMuatBcrypt, Password::min(10)->uncompromised()],
        ]);

        if ($validator->fails()) {
            $alasan = $validator->errors()->first('sandi');
            $this->warn("Pemulihan sandi: sandi baru ditolak ({$alasan}) Tidak ada yang diubah.");
            Log::warning("akun:pulihkan-sandi-env: sandi baru ditolak ({$alasan}) Tidak ada yang diubah.");

            return self::SUCCESS;
        }

        $dicabut = DB::transaction(function () use ($akun, $sandi): int {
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

        $this->info("Pemulihan sandi: sandi akun #{$akun->id} disetel; {$dicabut} sesi dicabut. Hapus variabel PULIHKAN_SANDI_* sekarang.");

        return self::SUCCESS;
    }

    private function cariAkun(string $login): ?User
    {
        $kueri = str_contains($login, '@')
            ? User::query()->whereRaw('LOWER(email) = ?', [Str::lower($login)])
            : User::query()->where('employee_id', $login);

        $hasil = $kueri->limit(2)->get();

        return $hasil->count() === 1 ? $hasil->first() : null;
    }
}
