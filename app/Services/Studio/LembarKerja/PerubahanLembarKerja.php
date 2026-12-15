<?php

namespace App\Services\Studio\LembarKerja;

use App\Models\PaketAcuanVersi;
use App\Support\JsonKanonik;
use Illuminate\Support\Facades\DB;

/**
 * Perubahan bentuk lembar kerja (lapis 3) yang diatur dari Studio, dibaca jalur HP.
 *
 * Disimpan sebagai versi `jenis = bentuk` pada paket `lembar.<kode profil>` di tabel versi acuan
 * (pola yang sama dengan Studio Formulir), tanpa kolom/tabel baru. Isi versi = objek kanonik
 * `{perubahan, ringkas, catatan}`. Satu versi `aktif` per paket; versi lama `pensiun` dan tetap terbaca.
 *
 * Yang boleh diubah hanya TAMPILAN: judul lembar, judul bagian, label dan satuan-tampilan field,
 * jumlah ulangan (hanya profil yang menyatakannya di `batas_titik`). `kode` field/bagian tidak
 * pernah berubah, jadi payload sesi dan jalur hitung tidak ikut bergeser. Id yang sudah tidak ada
 * di bentuk diabaikan saat diterapkan (bentuk bisa berubah lewat PR kode setelah perubahan disimpan).
 */
final class PerubahanLembarKerja
{
    public const AWALAN = 'lembar.';

    /** Atribut request: bangun bentuk TANPA perubahan (dipakai Studio untuk menampilkan `asli`). */
    public const ATTR_LEWATI = 'lembar_tanpa_perubahan';

    public const SKEMA_VERSI = 1;

    public static function kodePaket(string $kodeProfil): string
    {
        return self::AWALAN.$kodeProfil;
    }

    /**
     * Perubahan aktif lab ini untuk satu profil, `[]` bila belum ada.
     *
     * @return array<string, mixed>
     */
    public function aktif(int $organisasiId, string $kodeProfil): array
    {
        $versi = $this->versiAktif($organisasiId, $kodeProfil);

        return $versi === null ? [] : self::perubahanDariVersi($versi);
    }

    public function versiAktif(int $organisasiId, string $kodeProfil): ?PaketAcuanVersi
    {
        return PaketAcuanVersi::query()
            ->select('paket_acuan_versi.*')
            ->join('paket_acuan', 'paket_acuan.id', '=', 'paket_acuan_versi.paket_acuan_id')
            ->where('paket_acuan.organization_id', $organisasiId)
            ->where('paket_acuan.kode_profil', self::kodePaket($kodeProfil))
            ->whereNull('paket_acuan.deleted_at')
            ->where('paket_acuan_versi.jenis', PaketAcuanVersi::JENIS_BENTUK)
            ->where('paket_acuan_versi.status', PaketAcuanVersi::STATUS_AKTIF)
            ->orderByDesc('paket_acuan_versi.nomor_versi')
            ->first();
    }

    /**
     * Cacah profil yang punya perubahan aktif: kode profil => versi aktif (satu query untuk daftar).
     *
     * @return array<string, PaketAcuanVersi>
     */
    public function aktifSemua(int $organisasiId): array
    {
        $hasil = [];

        $baris = PaketAcuanVersi::query()
            ->select('paket_acuan_versi.*', DB::raw('paket_acuan.kode_profil as kode_paket'))
            ->join('paket_acuan', 'paket_acuan.id', '=', 'paket_acuan_versi.paket_acuan_id')
            ->where('paket_acuan.organization_id', $organisasiId)
            ->where('paket_acuan.kode_profil', 'like', self::AWALAN.'%')
            ->whereNull('paket_acuan.deleted_at')
            ->where('paket_acuan_versi.jenis', PaketAcuanVersi::JENIS_BENTUK)
            ->where('paket_acuan_versi.status', PaketAcuanVersi::STATUS_AKTIF)
            ->orderBy('paket_acuan_versi.nomor_versi')
            ->get();

        foreach ($baris as $v) {
            $hasil[substr((string) $v->getAttribute('kode_paket'), strlen(self::AWALAN))] = $v;
        }

        return $hasil;
    }

    /** @return array<string, mixed> */
    public static function perubahanDariVersi(PaketAcuanVersi $versi): array
    {
        $perubahan = $versi->isiTerurai()['perubahan'] ?? [];

        return is_array($perubahan) ? $perubahan : [];
    }

    /** Jumlah butir yang diubah (judul 1, tiap bagian 1, tiap label/satuan 1, ulangan 1). */
    public static function hitung(array $perubahan): int
    {
        $n = isset($perubahan['judul']) ? 1 : 0;
        $n += count($perubahan['bagian'] ?? []);

        foreach ($perubahan['field'] ?? [] as $f) {
            $n += count($f);
        }

        return $n + (isset($perubahan['jumlah_pengulangan']) ? 1 : 0);
    }

    /**
     * Terapkan ke bentuk lembar. Hanya menyentuh teks tampilan; urutan dan `kode` tidak berubah.
     *
     * @param  array<string, mixed>  $bentuk
     * @param  array<string, mixed>  $perubahan
     * @return array<string, mixed>
     */
    public static function terapkan(array $bentuk, array $perubahan): array
    {
        if ($perubahan === []) {
            return $bentuk;
        }

        if (isset($perubahan['judul'])) {
            $bentuk['judul'] = $perubahan['judul'];
        }

        foreach ($bentuk['bagian'] ?? [] as $i => $bagian) {
            $judul = $perubahan['bagian'][$bagian['kode'] ?? '']['judul'] ?? null;

            if ($judul !== null) {
                $bentuk['bagian'][$i]['judul'] = $judul;
            }

            foreach ($bagian['field'] ?? [] as $j => $field) {
                $p = $perubahan['field'][$field['kode'] ?? ''] ?? null;

                if (! is_array($p)) {
                    continue;
                }

                if (isset($p['label'])) {
                    $bentuk['bagian'][$i]['field'][$j]['label'] = $p['label'];
                }

                if (array_key_exists('satuan', $p)) {
                    $bentuk['bagian'][$i]['field'][$j]['satuan'] = $p['satuan'];
                }
            }
        }

        return $bentuk;
    }

    /**
     * Rentang ulangan yang DITEGAKKAN profil (`batas_titik`): semua tabel harus menyatakan min < maks.
     * `null` = profil tidak menyatakannya (ulangan tidak boleh diubah dari Studio).
     *
     * @param  array<string, mixed>  $batas
     * @return array{min: int, maks: int}|null
     */
    public static function rentangPengulangan(array $batas): ?array
    {
        $tabel = ($batas['didukung'] ?? false) ? ($batas['tabel'] ?? []) : [];
        $min = 0;
        $maks = PHP_INT_MAX;

        if ($tabel === []) {
            return null;
        }

        foreach ($tabel as $t) {
            $p = $t['pengulangan'] ?? null;

            if (! is_array($p) || ! isset($p['min'], $p['maks']) || (int) $p['min'] >= (int) $p['maks']) {
                return null;
            }

            $min = max($min, (int) $p['min']);
            $maks = min($maks, (int) $p['maks']);
        }

        return $min < $maks ? ['min' => $min, 'maks' => $maks] : null;
    }

    /** @param  array<string, mixed>  $isi */
    public static function kanonik(array $isi): string
    {
        return JsonKanonik::serialisasi($isi);
    }
}
