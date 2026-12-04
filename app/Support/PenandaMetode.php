<?php

namespace App\Support;

/**
 * Penanda "perlu dicek TM" di hasil perhitungan (keputusan pemilik 4 Des 2026, lepas tahan tahap 2).
 *
 * Sertifikat tetap terbit dengan pilihan paling aman (U terbesar), tetapi titik yang angkanya bergantung pada
 * pilihan metode yang belum dijawab Technical Manager, atau pada data yang diragukan, menyimpan penanda di jejak
 * `uncertainty_calculations.type_b_components` dan kolom `perlu_cek_tm` (diisi dari jejak saat `save()`), supaya
 * Studio bisa menyaring dan menampilkan "perlu dicek TM". Penanda tidak mengubah angka apa pun.
 *
 * Bentuk jejak dua macam: objek (Tekanan, Piston: kunci [KUNCI]) atau daftar komponen (Enclosure: baris dengan
 * `sumber` = [KUNCI]). [baca] mengenali keduanya.
 */
final class PenandaMetode
{
    public const KUNCI = 'penanda_metode';

    /**
     * @param  string  $parameter  kunci saklar `parameter_metode`
     * @param  string  $pilihan  pilihan saklar yang dipakai menghitung baris ini
     * @param  string  $sumberU95  versi yang menentukan U95 tersimpan (mis. `master`, `benar`)
     * @param  list<string>  $alasan  kenapa titik ini perlu dicek TM; kosong = tidak perlu
     * @param  array<string, mixed>  $angka  angka pembanding (U95 tiap versi, dll.)
     * @return array<string, mixed>
     */
    public static function buat(string $parameter, string $pilihan, string $sumberU95, array $alasan, array $angka = []): array
    {
        return [
            'parameter' => $parameter,
            'pilihan' => $pilihan,
            'sumber_u95' => $sumberU95,
            'sumber_default' => $pilihan === 'terbesar' ? 'terbesar' : null,
            'perlu_cek_tm' => $alasan !== [],
            'ragu' => array_values($alasan),
            'angka' => $angka,
        ];
    }

    /**
     * Penanda dari jejak tersimpan, atau `null` bila baris itu tidak punya penanda.
     *
     * @return array<string, mixed>|null
     */
    public static function baca(mixed $jejak): ?array
    {
        if (! is_array($jejak)) {
            return null;
        }

        if (isset($jejak[self::KUNCI]) && is_array($jejak[self::KUNCI])) {
            return $jejak[self::KUNCI];
        }

        foreach ($jejak as $baris) {
            if (is_array($baris) && ($baris['sumber'] ?? null) === self::KUNCI && is_array($baris['penanda'] ?? null)) {
                return $baris['penanda'];
            }
        }

        return null;
    }

    /** Baris jejak berbentuk daftar komponen (Enclosure). */
    public static function barisDaftar(array $penanda): array
    {
        return [
            'sumber' => self::KUNCI,
            'keterangan' => $penanda['perlu_cek_tm']
                ? 'Perlu dicek TM: '.implode(' ', $penanda['ragu'])
                : 'Penanda metode: tidak perlu dicek TM.',
            'penanda' => $penanda,
        ];
    }

    public static function perluCekTm(mixed $jejak): bool
    {
        return (bool) (self::baca($jejak)['perlu_cek_tm'] ?? false);
    }
}
