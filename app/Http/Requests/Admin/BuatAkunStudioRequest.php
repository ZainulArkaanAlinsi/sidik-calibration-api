<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * `POST /api/studio/users` — super admin (token Studio) menambah akun lab.
 *
 * Keputusan pemilik 9 Des 2026: di Studio super admin boleh semua aksi, jadi
 * peran yang boleh dicetak = SEMUA peran lab (`User::roles()`: admin, teknisi,
 * viewer). Aturan Lab (`BuatAkunAdminRequest`, `POST /api/users`: admin saja)
 * sengaja TIDAK diubah.
 *
 * Tetap tidak bisa lewat sini: `super_admin` (hanya `php artisan
 * akun:super-admin`) dan `pelanggan` (lahir dari undangan). Keduanya di luar
 * `User::roles()`, jadi daftar ini tidak melebar sendiri kalau role internal baru
 * ditambah ke `rolesInternal()`.
 */
class BuatAkunStudioRequest extends BuatAkunAdminRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'role' => ['required', 'string', Rule::in(User::roles())],
        ]);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'role.in' => 'Peran harus salah satu dari: admin, teknisi, viewer.',
        ]);
    }
}
