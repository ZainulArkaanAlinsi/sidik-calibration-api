<?php

namespace App\Http\Resources;

use App\Models\Equipment;
use App\Services\TahapPaket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bentuknya dikunci sama docs/kontrak-api.md (repo mobile).
 *
 * @mixin Equipment
 */
class EquipmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'diubah_pada' => $this->updated_at?->toIso8601String(),
            'nama_alat' => $this->nama_alat,
            'serial_number' => $this->serial_number,
            'kategori' => $this->category?->kode,
            'merk' => $this->merk,
            'pelanggan' => [
                'id' => $this->customer?->id,
                'nama' => $this->customer?->nama,
                // Bagian OWNER di lembar kerja minta Name DAN Address, dua-duanya
                // keisi otomatis begitu teknisi milih alat. Tanpa alamat di sini
                // mobile kepaksa nembak /api/customers cuma buat satu baris —
                // dan itu endpoint admin, teknisi bakal kena 403.
                'alamat' => $this->customer?->alamat,
            ],
            'tanggal_kalibrasi_terakhir' => $this->tanggal_kalibrasi_terakhir?->toDateString(),
            'tanggal_jatuh_tempo' => $this->tanggal_jatuh_tempo?->toDateString(),
            // `overdue` dihitung dari tanggal jatuh tempo, bukan disimpen di DB.
            'status' => $this->statusUntukApi(),

            // Tambahan di luar kontrak (superset, aman buat mobile) — dibutuhin
            // waktu masuk fitur kalibrasi & perhitungan ketidakpastian.
            'model' => $this->model,
            'no_identifikasi' => $this->no_identifikasi,
            'range_min' => $this->range_min,
            'range_max' => $this->range_max,
            'satuan' => $this->satuan,
            // Versi siap-tempel dari range_min/max/satuan, buat form Order yang
            // butuh rentangnya sebagai satu baris ("0–14 pH"). Dihitung di sini,
            // BUKAN kolom baru — datanya udah ada, yang belum cuma bentuknya.
            'rentang_ukur' => $this->rentangUkur(),
            'resolusi' => $this->resolusi,

            // Band resolusi/satuan PER TITIK. Sempat cuma hidup di kolom DB &
            // panel Filament, jadi mobile nggak pernah nerima angka yang
            // nentuin satuan tiap baris lembar kerja, jumlah desimal
            // sertifikat, dan style sertifikat Conductivity
            // (`ConductivityProfile::styleSertifikat()`) — form alat di HP cuma
            // bisa nampilin `resolusi` tunggal, yang buat alat bersatuan campur
            // nggak mewakili apa-apa.
            'resolusi_rentang' => $this->resolusi_rentang,
            'toleransi' => $this->toleransi,
            'lokasi' => $this->lokasi,
            // Catatan LAB (bukan `catatan_pelanggan`). `EquipmentRequest` menerimanya,
            // tapi resource tidak pernah mengirimnya balik, jadi layar edit alat di
            // mobile selalu kosong. Resource ini internal; tidak dipakai /pelanggan/v1.
            'catatan' => $this->catatan,
            'nama_alat_kemampuan' => $this->nama_alat_kemampuan,

            // Status per alat (ADITIF): sesi kalibrasi terakhir alat ini. Kunci
            // ini HANYA ada kalau pemanggilnya memuat `sesiTerakhir` lewat
            // `SesiTerakhirAlat` (`/equipments` dan `/studio/equipments`); di
            // tempat lain Resource ini dipakai bersarang (mis. `OrderItemResource`)
            // dan memuatnya akan menambah kueri per baris. `null` = belum ada
            // sesi (atau, untuk teknisi, belum ada sesi MILIKNYA).
            'sesi_terakhir' => $this->when(
                $this->resource->relationLoaded('sesiTerakhir'),
                fn (): ?array => $this->sesiTerakhirUntukApi(),
            ),
        ];
    }

    /**
     * Tahapnya DITURUNKAN `TahapPaket` (delapan tahap yang sama dengan
     * pelacakan paket), bukan tahap baru. `status` = status mentah sesi
     * (`draft`, `menunggu_approval`, …).
     *
     * @return array{id: int, status: string, tahap: string, tahap_label: string, diperbarui_pada: ?string}|null
     */
    private function sesiTerakhirUntukApi(): ?array
    {
        $sesi = $this->resource->getRelation('sesiTerakhir');

        if ($sesi === null) {
            return null;
        }

        $tahap = app(TahapPaket::class)->untukSesi($sesi);

        return [
            'id' => $sesi->id,
            'status' => $sesi->status,
            'tahap' => $tahap,
            'tahap_label' => TahapPaket::LABEL_INTERNAL[$tahap] ?? $tahap,
            'diperbarui_pada' => $sesi->updated_at?->toIso8601String(),
        ];
    }

    /**
     * "0–14 pH". Pakai en dash (–), bukan hyphen, karena ini rentang — dan itu
     * kebaca lebih jelas waktu satuannya sendiri mengandung minus (mis. °C).
     *
     * Balikin `null` kalau salah satu batasnya kosong: lebih baik field-nya
     * nggak ada daripada nampilin "0– pH" di form Order.
     */
    private function rentangUkur(): ?string
    {
        if ($this->range_min === null || $this->range_max === null) {
            return null;
        }

        // Angkanya dirapiin biar `0.00` nggak kebaca beda dari `0` — kolomnya
        // decimal, jadi tanpa ini rentangnya nampil "0.00000000–14.00000000".
        $rapi = fn ($angka): string => rtrim(rtrim(number_format((float) $angka, 8, '.', ''), '0'), '.') ?: '0';

        $rentang = $rapi($this->range_min).'–'.$rapi($this->range_max);

        return $this->satuan ? $rentang.' '.$this->satuan : $rentang;
    }
}
