<?php

namespace App\Services\Simulasi;

use App\Models\User;
use App\Support\Simulasi;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\TransientToken;
use RuntimeException;

/**
 * Menjalankan satu permintaan API di dalam proses yang sama, sebagai akun
 * simulasi — supaya sesi contoh lahir lewat controller, validasi, hitungan,
 * dan penomoran yang PERSIS sama dengan aplikasi, bukan tiruan di seeder.
 *
 * Tanpa token tersimpan: pengguna dipasang ke guard `sanctum` dengan
 * `TransientToken` (cara yang sama dengan `actingAs` di test), lalu guard dan
 * instans `request` dikembalikan sesudahnya.
 *
 * Hanya menerima akun organisasi SIMULASI — pagar terakhir supaya alat ini
 * tidak pernah bisa bertindak atas nama orang sungguhan.
 */
class PemanggilApiInternal
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function kirim(User $user, string $metode, string $uri, array $data = []): array
    {
        if (! Simulasi::adalahPengguna($user) || ! Simulasi::adalahAlamat($user->email)) {
            throw new RuntimeException('PemanggilApiInternal hanya boleh dipakai akun simulasi.');
        }

        return $this->jalankan($user, $metode, $uri, $data);
    }

    /**
     * Sama dengan [kirim], untuk akun lab SUNGGUHAN yang menjalankan uji alur penuh
     * (`POST /api/studio/uji/alur`, data uji di PT "DATA UJI" milik lab pemanggil).
     * Pagarnya diganti: akunnya harus aktif dan milik organisasi yang diuji — tidak
     * pernah akun organisasi lain.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function kirimDiOrganisasi(User $user, int $organisasiId, string $metode, string $uri, array $data = []): array
    {
        if ((int) $user->organization_id !== $organisasiId || $user->status !== User::STATUS_AKTIF) {
            throw new RuntimeException('Akun uji alur harus aktif dan milik organisasi yang diuji.');
        }

        return $this->jalankan($user, $metode, $uri, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function jalankan(User $user, string $metode, string $uri, array $data): array
    {
        $app = app();
        $asal = $app->make('request');

        $permintaan = Request::create($uri, $metode, server: [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $asal->ip() ?? '127.0.0.1',
        ], content: (string) json_encode($data));

        Auth::forgetGuards();
        Auth::guard('sanctum')->setUser($user->withAccessToken(new TransientToken));

        try {
            $respons = $app->make(Kernel::class)->handle($permintaan);
        } finally {
            $app->instance('request', $asal);
            Facade::clearResolvedInstance('request');
            Auth::forgetGuards();
        }

        $isi = json_decode((string) $respons->getContent(), true);

        return [$respons->getStatusCode(), is_array($isi) ? $isi : []];
    }
}
