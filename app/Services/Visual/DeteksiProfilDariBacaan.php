<?php

namespace App\Services\Visual;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Ocr\Formulir\SumberFormulir;

/**
 * Memilih profil kalibrasi dari APA YANG TERBACA di foto (pass utama Gemini): kode form di kepala/kaki
 * kertas (`judul`) dan nama alat (`nama_alat`). Hanya MEMILIH profil; tidak mengarang atau mengubah nilai sel.
 *
 * Urutan (kode form `SIDIK-FM-CAL-xxxx` berubah-ubah, jadi dicocokkan ke peta formulir yang ada, tidak dipatok):
 *  1. kode form di `judul` (atau `nama_alat`) → peta formulir asli yang `kode_dokumen`-nya sama (tanpa `_Rev.n`)
 *     → `template_id` = kode profil. Kode form dipakai bersama beberapa alat (mis. 0528) → disempitkan nama alat;
 *     tetap lebih dari satu = tidak dipilih (tidak menebak);
 *  2. nama alat lewat aturan registry yang SAMA dengan penghitung (`kodeProfilDariNama`);
 *  3. tidak ketemu: null.
 */
class DeteksiProfilDariBacaan
{
    public const SUMBER_KODE_FORM = 'kode_form';

    public const SUMBER_NAMA = 'nama';

    public function __construct(
        private readonly CalibrationProfileRegistry $registry,
        private readonly SumberFormulir $sumber,
    ) {}

    /**
     * @return array{kode: string|null, sumber: string|null}
     */
    public function deteksi(?string $namaAlat, ?string $judul): array
    {
        $kodeDariNama = $this->dariNama($namaAlat);

        $kandidat = $this->kandidatDariKodeForm((string) $judul);
        if ($kandidat === []) {
            // Kode form kadang tercetak di baris nama alat, bukan judul.
            $kandidat = $this->kandidatDariKodeForm((string) $namaAlat);
        }
        if (count($kandidat) === 1) {
            return ['kode' => $kandidat[0], 'sumber' => self::SUMBER_KODE_FORM];
        }
        if (count($kandidat) > 1 && $kodeDariNama !== null && in_array($kodeDariNama, $kandidat, true)) {
            return ['kode' => $kodeDariNama, 'sumber' => self::SUMBER_KODE_FORM];
        }

        if ($kodeDariNama !== null) {
            return ['kode' => $kodeDariNama, 'sumber' => self::SUMBER_NAMA];
        }

        return ['kode' => null, 'sumber' => null];
    }

    private function dariNama(?string $nama): ?string
    {
        $nama = trim((string) $nama);

        return $nama === '' ? null : $this->registry->kodeProfilDariNama($nama);
    }

    /**
     * Kode profil yang punya peta formulir dengan kode form yang terbaca di teks.
     *
     * @return list<string>
     */
    private function kandidatDariKodeForm(string $teks): array
    {
        $kode = self::kodeFormDariTeks($teks);
        if ($kode === null) {
            return [];
        }

        $hasil = [];
        foreach ($this->registry->semua() as $profil) {
            foreach ($this->sumber->petaUntukTemplate($profil->kode(), null) as $peta) {
                if (self::tanpaRevisi((string) ($peta['kode_dokumen'] ?? '')) === $kode) {
                    $hasil[] = $profil->kode();

                    break;
                }
            }
        }

        return $hasil;
    }

    /**
     * `SIDIK-FM-CAL-0508.A_Rev.4`, `FM-CAL-0522 . B`, `sidik fm cal 0508A` → `SIDIK-FM-CAL-0508.A` (bakunya),
     * atau null bila tidak ada kode form. Revisi diabaikan; huruf varian dipertahankan (0508 ≠ 0508.A).
     */
    public static function kodeFormDariTeks(string $teks): ?string
    {
        if (preg_match('/FM[\s\-_]*CAL[\s\-_]*(\d{4})(?:\s*\.?\s*([A-Z])(?![A-Z]))?/iu', $teks, $m) !== 1) {
            return null;
        }

        return 'SIDIK-FM-CAL-'.$m[1].(isset($m[2]) && $m[2] !== '' ? '.'.mb_strtoupper($m[2]) : '');
    }

    private static function tanpaRevisi(string $kodeDokumen): string
    {
        $baku = mb_strtoupper((string) preg_replace('/\s+/u', '', $kodeDokumen));

        return (string) preg_replace('/_REV\..*$/u', '', $baku);
    }
}
