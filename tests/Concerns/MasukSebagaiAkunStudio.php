<?php

namespace Tests\Concerns;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

/**
 * Bantu test rute `/api/studio/*`: akun lab + request dengan token `studio`
 * sungguhan (tanpa ability `internal`), persis token login Sidik Studio.
 */
trait MasukSebagaiAkunStudio
{
    /** @var array<int, string> token Studio per id user */
    private array $tokenStudio = [];

    /** @param array<string, mixed> $atribut */
    private function akunLab(Organization $lab, string $peran, string $email, array $atribut = []): User
    {
        return User::factory()->create([
            'organization_id' => $lab->id,
            'role' => $peran,
            'status' => User::STATUS_AKTIF,
            'email' => $email,
            'password' => Hash::make('sandi-akun-studio-1'),
            ...$atribut,
        ]);
    }

    /** Request dengan token `studio` milik `$pengguna`; `STUDIO_AKUN` disetel ke emailnya. */
    private function studio(User $pengguna, string $metode, string $uri, array $data = []): TestResponse
    {
        config(['studio.akun' => strtolower((string) $pengguna->email)]);
        $this->tokenStudio[$pengguna->id] ??= $pengguna->createToken('studio', ['studio'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokenStudio[$pengguna->id])
            ->json($metode, $uri, $data, ['X-Klien' => 'sidik-studio', 'X-Versi-Klien' => '1.0.0']);
    }
}
