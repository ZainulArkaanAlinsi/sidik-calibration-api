<?php

namespace App\Services\Standar;

use App\Models\Organization;
use App\Models\Standard;
use Database\Seeders\ThermohygroSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Standar/thermohygro menurut NAMA — tidak boleh menahan lembar kerja atau sertifikat
 * (arahan pemilik 11 Des 2026: sistem menyesuaikan diri ke Excel lab; yang kurang dilengkapi
 * belakangan lewat Studio).
 *
 * Rantai (berhenti di yang pertama ketemu):
 *  a. nama persis di organisasi;
 *  b. nama yang sama setelah dinormalkan (huruf besar-kecil, spasi, tanda baca) bila tepat satu baris, lalu serial persis bila tepat satu baris;
 *  c. nilai master: baris standar di organisasi master (`kalibrasi.organisasi_master_id`, hasil
 *     seeder dari workbook master), lalu berkas data master (`thermohygro-lab.json`,
 *     `kalibrasi-ph-meter.json`, dan `standar-master.json` = salinan baris standar seeder, dibuat
 *     `docs/skrip/gen-standar-master.php`) — angka yang sama dengan yang dipakai Excel. Berkas
 *     terakhir itu yang menolong saat lab pemanggil ADALAH organisasi master dan baris seeder tidak
 *     tertanam di sana (produksi: uji alur hanya lulus untuk alat yang standarnya sudah diketik lab);
 *  d. salin nilai master itu jadi baris di organisasi, `perlu_dilengkapi = true`, `sumber = 'master'`.
 *     Idempoten: satu baris per nama+organisasi, juga saat dipanggil bersamaan (kunci baris organisasi).
 *
 * Tidak ada nilai master → `null`. Itu satu-satunya penahan: angkanya memang tidak bisa dihitung
 * dan tidak boleh dikarang.
 *
 * Menyalin tidak mengubah sesi/sertifikat lama; baris disunting manusia → tanda dibersihkan
 * (`Standard::booted`).
 */
class PenyediaStandarMaster
{
    public function cari(int $organisasiId, string $nama): ?Standard
    {
        $nama = trim($nama);

        if ($nama === '') {
            return null;
        }

        $ada = $this->cariDiOrganisasi($organisasiId, $nama);

        if ($ada !== null) {
            return $ada;
        }

        $nilai = $this->nilaiMaster($organisasiId, $nama);

        if ($nilai === null) {
            return null;
        }

        return DB::transaction(function () use ($organisasiId, $nama, $nilai): Standard {
            // Kunci baris organisasi: dua permintaan bersamaan untuk nama yang sama antre di sini,
            // yang kedua melihat baris buatan yang pertama pada pengecekan ulang.
            Organization::query()->whereKey($organisasiId)->lockForUpdate()->first();

            $ada = $this->cariDiOrganisasi($organisasiId, $nama);

            if ($ada !== null) {
                return $ada;
            }

            $baris = new Standard($nilai);
            $baris->organization_id = $organisasiId;
            $baris->perlu_dilengkapi = true;
            $baris->sumber = Standard::SUMBER_MASTER;
            $baris->save();

            return $baris;
        });
    }

    public static function normalkan(string $teks): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($teks));
    }

    private function cariDiOrganisasi(int $organisasiId, string $nama): ?Standard
    {
        $semua = Standard::query()->where('organization_id', $organisasiId)->orderBy('id')->get();

        // Nama persis: baris TERAKHIR menang (semantik lama `keyBy('nama')`).
        $persis = $semua->where('nama', $nama)->last();

        if ($persis !== null) {
            return $persis;
        }

        // Normalisasi hanya bila TEPAT satu baris yang kuncinya sama; ambigu = ditolak (jatuh ke master).
        $kunci = self::normalkan($nama);

        if ($kunci !== '') {
            $cocok = $semua->filter(fn (Standard $s): bool => self::normalkan((string) $s->nama) === $kunci);

            if ($cocok->count() === 1) {
                return $cocok->first();
            }

            if ($cocok->count() > 1) {
                return null;
            }
        }

        // Serial dengan serial (persis, dipangkas), hanya bila tepat satu baris.
        $serial = $semua->filter(fn (Standard $s): bool => $s->serial_number !== null && trim($s->serial_number) !== '' && trim($s->serial_number) === $nama);

        return $serial->count() === 1 ? $serial->first() : null;
    }

    /**
     * Nilai master untuk nama itu, siap jadi atribut `Standard` (tanpa organisasi/tanda).
     *
     * @return array<string, mixed>|null
     */
    private function nilaiMaster(int $organisasiId, string $nama): ?array
    {
        $master = (int) config('kalibrasi.organisasi_master_id', 1);

        if ($master > 0 && $master !== $organisasiId) {
            $baris = $this->cariDiOrganisasi($master, $nama);

            if ($baris !== null) {
                return collect($baris->only([
                    'nama', 'merk', 'model', 'serial_number', 'no_sertifikat', 'tertelusur_ke', 'berlaku_sampai',
                    'ketidakpastian', 'satuan_ketidakpastian', 'faktor_cakupan', 'drift', 'koefisien_suhu', 'parameter_kondisi',
                ]))->all();
            }
        }

        return $this->dariBerkasMaster($nama);
    }

    /** @return array<string, mixed>|null */
    private function dariBerkasMaster(string $nama): ?array
    {
        $kunci = self::normalkan($nama);

        foreach ($this->baca('thermohygro-lab.json')['thermohygro'] ?? [] as $th) {
            if (self::normalkan((string) $th['nama']) === $kunci || trim((string) ($th['serial_number'] ?? '')) === $nama) {
                return [
                    'nama' => $th['nama'],
                    'serial_number' => $th['serial_number'] ?? null,
                    'no_sertifikat' => $th['tertelusur_ke'] ?? null,
                    'tertelusur_ke' => $th['tertelusur_ke'] ?? null,
                    'berlaku_sampai' => $th['berlaku_sampai'] ?? null,
                    'faktor_cakupan' => 2,
                    // Sama dengan ThermohygroSeeder: kelima titik kalibrasi, bukan satu.
                    'parameter_kondisi' => (new ThermohygroSeeder)->parameterKondisi($th),
                ];
            }
        }

        foreach ($this->baca('kalibrasi-ph-meter.json')['standards'] ?? [] as $s) {
            if (self::normalkan((string) $s['nama']) === $kunci || trim((string) ($s['serial_number'] ?? '')) === $nama) {
                return [
                    'nama' => $s['nama'],
                    'merk' => $s['merk'] ?? null,
                    'model' => $s['model'] ?? null,
                    'serial_number' => $s['serial_number'] ?? null,
                    'no_sertifikat' => $s['serial_number'] ?? null,
                    'tertelusur_ke' => $s['tertelusur_ke'] ?? null,
                    'berlaku_sampai' => $s['berlaku_sampai'] ?? null,
                    'ketidakpastian' => $s['ketidakpastian'] ?? null,
                    'satuan_ketidakpastian' => $s['satuan_ketidakpastian'] ?? null,
                    'faktor_cakupan' => $s['faktor_cakupan'] ?? 2,
                    'koefisien_suhu' => $s['koefisien_suhu'] ?? null,
                ];
            }
        }

        return $this->dariSalinanSeeder($nama, $kunci);
    }

    /**
     * `standar-master.json`: kolom isi standar seeder, apa adanya. Nama (dinormalkan) menang; serial hanya
     * dipakai bila tepat satu baris yang cocok.
     *
     * @return array<string, mixed>|null
     */
    private function dariSalinanSeeder(string $nama, string $kunci): ?array
    {
        $semua = (array) ($this->baca('standar-master.json')['standards'] ?? []);

        $cocok = array_values(array_filter($semua, fn (array $s): bool => self::normalkan((string) $s['nama']) === $kunci));

        if ($cocok === []) {
            $cocok = array_values(array_filter($semua, fn (array $s): bool => trim((string) ($s['serial_number'] ?? '')) === $nama));

            if (count($cocok) !== 1) {
                return null;
            }
        }

        return array_intersect_key((array) $cocok[0], array_flip([
            'nama', 'merk', 'model', 'serial_number', 'no_sertifikat', 'tertelusur_ke', 'berlaku_sampai',
            'ketidakpastian', 'satuan_ketidakpastian', 'faktor_cakupan', 'drift', 'koefisien_suhu', 'parameter_kondisi',
        ]));
    }

    /** @return array<string, mixed> */
    private function baca(string $berkas): array
    {
        $path = database_path('data/'.$berkas);

        return is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : [];
    }
}
