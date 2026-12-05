<?php

namespace App\Http\Requests;

use App\Rules\SandiMuatBcrypt;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /api/daftar` — karyawan lab mendaftar sendiri (keputusan pemilik 5 Des 2026).
 *
 * Email/ID pegawai yang SUDAH terdaftar sengaja tidak divalidasi `unique` di sini:
 * pesan "sudah terdaftar" membuka daftar akun ke siapa pun dari internet.
 * Controller menjawab 201 yang sama tanpa membuat akun (lihat `DaftarLabController`).
 */
class DaftarLabRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed', new SandiMuatBcrypt],
            'employee_id' => ['sometimes', 'nullable', 'string', 'max:50'],
            'departemen' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'password.required' => 'Sandi wajib diisi.',
            'password.min' => 'Sandi minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi sandi tidak sama.',
        ];
    }
}
