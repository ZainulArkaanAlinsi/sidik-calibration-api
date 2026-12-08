<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AturanUkurAutoclave;
use App\Rules\AngkaTerhingga;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Payload preview olah data Autoklaf. Sengaja longgar — teknisi boleh ngirim
 * separuh data (cuma suhu, atau cuma tekanan). Yang wajib cuma set point +
 * minimal satu blok terisi; kelengkapan sisanya dijaga di controller/kalkulator.
 *
 * Tabel koreksi kalibrator & CMC TIDAK diterima dari sini — itu kebenaran
 * server (`config/autoclave.php`), bukan angka yang boleh dikirim klien.
 */
class AutoclaveCalculationRequest extends FormRequest
{
    use AturanUkurAutoclave;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        // Sama dengan jalur simpan (`AutoclaveStoreRequest`): tiap angka dijaga
        // dari INF/NAN dan dibatasi ke kolom. Dulu preview menjawab 500 untuk
        // `1e400` dan 200 untuk `suhu_awal: INF` sementara SIMPAN menjawab 422
        // (R2-8, QA ronde 2) — teknisi melihat angka di layar lalu kirimannya mental.
        return AngkaTerhingga::pasangDiSemua(AngkaTerhingga::batasiRentang([
            // Kondisi ruang: tidak dipakai kalkulator preview, tetapi dikirim klien
            // dan diperiksa jalur simpan dengan batas yang sama.
            'suhu_awal' => ['sometimes', 'nullable', 'numeric', 'between:-50,150'],
            'suhu_akhir' => ['sometimes', 'nullable', 'numeric', 'between:-50,150'],
            'kelembaban_awal' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'kelembaban_akhir' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],

            // Opsional: tanggal kalibrasi sesi memilih penetapan saklar `parameter_metode` yang berlaku
            // (sama dengan jalur simpan). Tanpa tanggal = bawaan kode.
            'tanggal_kalibrasi' => ['sometimes', 'nullable', 'date'],

            'set_point' => ['required', 'numeric', 'min:0'],

            // ---- Suhu ----
            'suhu' => ['sometimes', 'array'],
            'suhu.disk' => ['sometimes', 'array', 'max:3'],
            'suhu.disk.*' => ['array'],
            'suhu.disk.*.*' => ['nullable', 'numeric'],
            'suhu.indikator' => ['sometimes', 'array'],
            'suhu.indikator.*' => ['nullable', 'numeric'],
            'suhu.suhu_ruang' => ['sometimes', 'array'],
            'suhu.suhu_ruang.*' => ['nullable', 'numeric'],
            // `gt:0`, bukan `min:0` — nol di sini bukan "belum diisi".
            //
            // Angkanya jadi komponen budget di `EnclosureCalculator`
            // (`u = (resolusi_alat / 2) / sqrt(3)`), jadi nol MENGHAPUS komponen
            // daya-baca alat dari budget dan bikin U95 yang tercetak lebih kecil
            // dari yang seharusnya — sertifikat yang mengklaim ketidakpastian
            // lebih baik daripada yang alatnya sanggup.
            //
            // Yang belum diisi itu `null`/absen, dan itu tetap sah: cadangan dari
            // `config/autoclave.php` (master INPUT DATA E16/H16, dua-duanya
            // positif) yang dipakai lewat `??` di `AutoclaveInputBuilder`.
            // Dijaga `ResolusiAlatAutoklafNolDitolakTest`.
            'suhu.resolusi_alat' => ['sometimes', 'nullable', 'numeric', 'gt:0'],

            // Baris "Time" di kertas — jam pengambilan tiap kolom (02:00:00,
            // 04:00:00, ...). Nggak ikut ngitung, tapi tetap disimpan: tanpa
            // jamnya, lima kolom angka nggak bisa diadu balik ke rekaman disk.
            'waktu' => ['sometimes', 'array'],
            'waktu.*' => ['nullable', 'date_format:H:i,H:i:s'],

            // ---- Tekanan ----
            'tekanan' => ['sometimes', 'array'],
            'tekanan.uut_setting' => ['sometimes', 'nullable', 'numeric'],
            // Baris "Indikator Pressure (…...)" di kertas — bacaan manometer
            // autoklaf per titik waktu.
            'tekanan.indikator_pressure' => ['sometimes', 'array'],
            'tekanan.indikator_pressure.*' => ['nullable', 'numeric'],
            'tekanan.satuan' => ['sometimes', 'string', 'in:Bar,MPa,kPa,Psi,kg/cm2,inHg,mmHg,Pa'],
            'tekanan.display' => ['sometimes', 'string', 'in:Digital,Analog 1,Analog 2,Analog 3'],
            'tekanan.resolusi_alat' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            // Angka Pressure Disk Logger nggak ada di kertas — teknisi ngisinya
            // sesudah disk-nya diunduh. Jadi blok tekanan boleh kekirim tanpa
            // baris ini; yang kesimpan tetap utuh, cuma olah data tekanannya
            // nunggu angkanya lengkap.
            'tekanan.pembacaan_standar' => ['sometimes', 'array'],
            'tekanan.pembacaan_standar.*' => ['nullable', 'numeric'],
            // Kertas nyediain LIMA kolom buat baris ini; payload lama ngirim
            // satu angka. Dua-duanya diterima supaya klien lama nggak patah.
            'tekanan.tekanan_atm_awal' => ['sometimes', 'nullable', $this->angkaAtauDeretAngka()],
        ]));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'suhu.resolusi_alat.gt' => 'Resolusi alat harus lebih besar dari nol.',
            'tekanan.resolusi_alat.gt' => 'Resolusi alat harus lebih besar dari nol.',
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->pastikanAdaBacaanUut($validator),
            fn (Validator $validator) => $this->pastikanAdaBacaanSuhu($validator),
        ];
    }
}
