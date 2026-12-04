<?php

namespace App\Http\Requests\Pelanggan;

use Illuminate\Foundation\Http\FormRequest;

/** `POST /masuk/google` — Firebase ID token dari "Masuk dengan Google". */
class MasukGoogleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Firebase ID token biasanya ~1 KB; 4096 cukup longgar tanpa
            // membiarkan body raksasa sampai ke pengurai JWT.
            'id_token' => ['required', 'string', 'max:4096'],
            'nama_perangkat' => ['nullable', 'string', 'max:120'],
        ];
    }
}
