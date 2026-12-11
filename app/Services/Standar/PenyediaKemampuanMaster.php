<?php

namespace App\Services\Standar;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Services\Calibration\Profiles\CalibrationProfile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Baris CMC/kemampuan yang belum ada di organisasi tidak boleh menahan `hitung`
 * (arahan pemilik 11 Des 2026) — kembaran `PenyediaStandarMaster` untuk kemampuan kalibrasi.
 *
 * Bila organisasi alat punya NOL baris untuk profil (nama alat kemampuan), semua baris master
 * disalin dari organisasi master (`kalibrasi.organisasi_master_id`; isinya hasil seeder lampiran
 * akreditasi) dengan `sumber = 'master'` — tanda "lengkapi" di Studio; menyunting barisnya mengubah
 * sumber jadi `admin` (`CalibrationCapability::booted`). Idempoten (kunci baris organisasi).
 * Tanpa baris master → tidak ada yang dibuat dan profil melanjutkan seperti biasa.
 *
 * Hanya untuk profil yang sebelumnya menahan hitung tanpa CMC. Profil lain tetap jalan dengan
 * peringatan `alat_tanpa_cmc` dan tidak disentuh.
 */
class PenyediaKemampuanMaster
{
    /** @var list<string> */
    public const KODE_PROFIL = [
        'tits', 'tids', 'oven', 'furnace', 'bath', 'inkubator', 'refrigerator',
        'thermocouple', 'thermometer_glass', 'thermohygro', 'spectrophotometer',
    ];

    /** @var array<string, true> */
    private array $sudah = [];

    public function pastikan(Equipment $alat, CalibrationProfile $profil): int
    {
        $org = $alat->organization_id;

        if ($org === null || ! in_array($profil->kode(), self::KODE_PROFIL, true)) {
            return 0;
        }

        $nama = $profil->namaAlatKemampuan();
        $kunci = $org.'|'.$nama;

        if (isset($this->sudah[$kunci])) {
            return 0;
        }

        try {
            $dibuat = $this->salin((int) $org, $nama, $alat->equipment_category_id);

            // Hanya diingat bila memang ada yang dikerjakan/lengkap; master kosong dicek ulang (murah, satu query).
            if ($dibuat !== null) {
                $this->sudah[$kunci] = true;
            }

            return (int) $dibuat;
        } catch (Throwable $e) {
            // Gagal menyalin tidak boleh menjatuhkan hitung; profil jatuh ke perilaku tanpa CMC.
            report($e);

            return 0;
        }
    }

    private function salin(int $org, string $nama, ?int $kategoriAlat): ?int
    {
        $master = (int) config('kalibrasi.organisasi_master_id', 1);

        if ($master <= 0 || $master === $org) {
            return null;
        }

        $sumber = CalibrationCapability::query()->milikOrganisasi($master)->where('nama_alat', $nama)->with('category')->get();

        if ($sumber->isEmpty()) {
            return null;
        }

        // Hanya bila lab punya NOL baris untuk profil ini; lab yang sebagian terisi tidak pernah ditambal.
        if (CalibrationCapability::query()->milikOrganisasi($org)->where('nama_alat', $nama)->exists()) {
            return 0;
        }

        return DB::transaction(function () use ($org, $sumber, $kategoriAlat): int {
            Organization::query()->whereKey($org)->lockForUpdate()->first();

            $dibuat = 0;

            foreach ($sumber as $baris) {
                $kategori = EquipmentCategory::query()->where('organization_id', $org)
                    ->where('kode', $baris->category?->kode)->value('id') ?? $kategoriAlat;

                if ($kategori === null) {
                    continue;
                }

                $salinan = new CalibrationCapability($baris->only([
                    'nama_alat', 'parameter', 'range_min', 'range_max', 'range_note', 'satuan', 'ketidakpastian_terbaik',
                    'satuan_ketidakpastian', 'faktor_cakupan', 'metode', 'keterangan',
                    'u_temperature', 'ci_suhu', 'u_perbedaan_suhu', 'ci_perbedaan_suhu',
                ]));
                $salinan->organization_id = $org;
                $salinan->equipment_category_id = (int) $kategori;
                $salinan->sumber = CalibrationCapability::SUMBER_MASTER;
                $salinan->save();
                $dibuat++;
            }

            return $dibuat;
        });
    }
}
