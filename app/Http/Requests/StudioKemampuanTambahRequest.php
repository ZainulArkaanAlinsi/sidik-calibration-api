<?php

namespace App\Http\Requests;

use App\Support\AlasanAksi;
use Illuminate\Validation\Validator;

/**
 * `POST /api/studio/kemampuan` — super admin Studio menambah baris kemampuan (CMC).
 *
 * Satu pintu dengan rute lab: aturan nama alat (rapikan spasi, tidak kembar dalam
 * kategori + organisasi tanpa peduli huruf besar-kecil, kategori milik organisasi
 * pemanggil) DIWARISI dari `KemampuanKalibrasiRequest`, tidak disalin. Bedanya,
 * kategorinya datang dari body (`kategori_kode`), dan Studio boleh mengisi angka CMC
 * (aturan angkanya sama dengan `PUT /studio/kemampuan/{id}`), selalu dengan alasan.
 */
class StudioKemampuanTambahRequest extends KemampuanKalibrasiRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return parent::rules() + [
            'kategori_kode' => ['required', 'string', 'max:100'],
            'alasan' => ['required', 'string', 'min:3', 'max:'.AlasanAksi::MAKS],
            'ketidakpastian_terbaik' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:999999999999'],
            'faktor_cakupan' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:10'],
            'satuan_ketidakpastian' => ['sometimes', 'nullable', 'string', 'max:50'],
            'range_min' => ['sometimes', 'nullable', 'numeric', 'min:-999999999999', 'max:999999999999'],
            'range_max' => ['sometimes', 'nullable', 'numeric', 'min:-999999999999', 'max:999999999999'],
            'range_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'metode' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $min = $this->input('range_min');
            $maks = $this->input('range_max');

            if ($min !== null && $maks === null) {
                $v->errors()->add('range_max', 'Batas atas wajib diisi bila batas bawah diisi.');
            } elseif ($min !== null && $maks !== null && is_numeric($min) && is_numeric($maks) && (float) $min >= (float) $maks) {
                $v->errors()->add('range_max', 'Batas atas harus lebih besar dari batas bawah.');
            }

            if ($this->filled('ketidakpastian_terbaik') && ! $this->filled('satuan_ketidakpastian')) {
                $v->errors()->add('satuan_ketidakpastian', 'Satuan ketidakpastian wajib diisi bila ketidakpastian terbaik diisi.');
            }
        });
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return parent::messages() + [
            'alasan.required' => 'Alasan wajib diisi.',
            'alasan.min' => 'Alasan minimal 3 karakter.',
            'kategori_kode.required' => 'Kategori wajib diisi.',
        ];
    }
}
