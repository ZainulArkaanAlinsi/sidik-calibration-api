<?php

namespace App\Support;

use App\Models\CalibrationSession;
use Illuminate\Http\Request;

/**
 * Gerbang "Tahan sampai dicek" di sisi server (keputusan pemilik, Des 2026).
 *
 * Kirim final (`status` selain `draft`) ditolak 422 `sel_foto_belum_dicek`
 * selama masih ada sel hasil BACAAN FOTO yang belum dikonfirmasi teknisi.
 * Mobile sudah menahan tombolnya; ini menutup jalan APK lama dan panggilan
 * API langsung.
 *
 * Sumber keputusannya cuma `cek_bacaan.perlu_cek` yang dikirim HP
 * (`LembarKerjaState.ringkasanCekBacaan()`): daftar kunci sel hasil kamera yang
 * MASIH "perlu dicek". Sel yang bukan hasil foto tidak pernah masuk daftar itu.
 *
 * `cek_bacaan.sudah_dicek_massal` (HP: sel yang dikonfirmasi lewat tombol
 * "Semua benar") hanya jejak audit di payload: tidak dibaca di sini dan tidak
 * pernah membuka gerbang; sel ragu tetap harus keluar dari `perlu_cek`.
 *
 * Kompatibel mundur, dengan sengaja longgar di bentuk:
 * - tanpa `cek_bacaan`, atau bentuknya tidak dikenal → lolos (isian tangan /
 *   APK lama); tidak pernah menebak asal-usul sel dari `ocr` per baris;
 * - `status: draft` → selalu lolos (Simpan Draf tetap boleh);
 * - hanya entri `perlu_cek` bertipe string/angka yang dihitung.
 *
 * Sel yatim — kunci sel foto yang titik petanya tidak ada di `measurements`
 * (titik dihapus/digeser sesudah foto dibaca) — TETAP menahan dan ditandai
 * `tanpa_titik: true`; angkanya tidak punya tempat untuk dikoreksi teknisi
 * lewat tabel, jadi harus dibuang/dibaca ulang, bukan lolos diam-diam.
 */
final class GerbangSelFoto
{
    public const KODE = 'sel_foto_belum_dicek';

    /**
     * @return array{message: string, kode: string, jumlah: int, sel: list<array{kunci: string, jenis: string, tanpa_titik: bool}>}|null
     *                                                                                                                                   null = lolos
     */
    public static function periksa(Request $request): ?array
    {
        if ($request->input('status') === CalibrationSession::STATUS_DRAFT) {
            return null;
        }

        $cek = $request->input('cek_bacaan');
        $perlu = is_array($cek) ? ($cek['perlu_cek'] ?? null) : null;

        if (! is_array($perlu) || $perlu === []) {
            return null;
        }

        $titikAda = self::titikUkurAda($request);
        $sel = [];

        foreach ($perlu as $kunci) {
            if (! is_string($kunci) && ! is_int($kunci)) {
                continue;
            }

            $kunci = trim((string) $kunci);

            if ($kunci === '' || isset($sel[$kunci])) {
                continue;
            }

            $bagian = explode('|', $kunci);
            $jenis = in_array($bagian[0], ['tabel', 'matriks', 'isian', 'grid'], true) ? $bagian[0] : 'lain';

            // Hanya `tabel|<titik>|…` yang menunjuk titik ukur; kunci lain tidak
            // punya kunci peta, jadi tidak bisa disebut yatim.
            $tanpaTitik = $jenis === 'tabel'
                && isset($bagian[1])
                && is_numeric($bagian[1])
                && ! isset($titikAda[self::kunciTitik((float) $bagian[1])]);

            $sel[$kunci] = ['kunci' => $kunci, 'jenis' => $jenis, 'tanpa_titik' => $tanpaTitik];
        }

        if ($sel === []) {
            return null;
        }

        $sel = array_values($sel);

        return [
            'message' => sprintf(
                '%d sel hasil foto belum dicek. Cek dan konfirmasi tiap sel dulu, baru kirim final '
                .'(atau simpan sebagai draf).',
                count($sel),
            ),
            'kode' => self::KODE,
            'jumlah' => count($sel),
            'sel' => $sel,
        ];
    }

    /** @return array<string, true> */
    private static function titikUkurAda(Request $request): array
    {
        $ada = [];

        foreach ((array) $request->input('measurements', []) as $titik) {
            if (is_array($titik) && isset($titik['titik_ukur']) && is_numeric($titik['titik_ukur'])) {
                $ada[self::kunciTitik((float) $titik['titik_ukur'])] = true;
            }
        }

        return $ada;
    }

    private static function kunciTitik(float $nilai): string
    {
        return rtrim(rtrim(number_format($nilai, 8, '.', ''), '0'), '.');
    }
}
