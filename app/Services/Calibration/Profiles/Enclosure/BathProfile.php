<?php

namespace App\Services\Calibration\Profiles\Enclosure;

use App\Models\CalibrationSession;
use App\Services\Calibration\TabelKalibratorEnclosure;
use App\Support\PenandaMetode;

/**
 * Profil kalibrasi enclosure jenis Bath. Seluruh logika di
 * [EnclosureProfileBase]; anak ini cuma nyuplai identitasnya — kode stabil &
 * ejaan `nama_alat_kemampuan` yang PERSIS cocok dengan baris CMC
 * `database/data/kemampuan-kalibrasi.json` — dan saklar efek radiasi &
 * pembebanan jenisnya (lepas tahan TM-8, keputusan pemilik 4 Des 2026).
 */
class BathProfile extends EnclosureProfileBase
{
    public const KUNCI_RADIASI_PEMBEBANAN = 'bath.radiasi_pembebanan';

    public const RAGU_DATA_STANDAR_2026 = 'Data standar enclosure 2026 belum diisi di Studio; U95 master per baris belum bisa dihitung ulang (TM-8).';

    public function kode(): string
    {
        return 'bath';
    }

    public function namaAlatKemampuan(): string
    {
        return 'Bath';
    }

    protected function kunciRadiasiPembebanan(): ?string
    {
        return self::KUNCI_RADIASI_PEMBEBANAN;
    }

    /**
     * SP6 Yokogawa/Constant: master merujuk `'PERHITUNGAN FC'!$M$151`, diduga seharusnya `M180` (TM-8 / PK-3 Q4,
     * belum dijawab). Besaran sel itu belum terbukti dari master, jadi tidak dibuat saklar angka; titiknya diberi
     * penanda "perlu dicek TM".
     *
     * @return list<string>
     */
    protected function raguTambahan(string $merk, int $titikKe): array
    {
        // Data standar enclosure 2026 (sertifikat kalibrator/sensor terbaru) belum ada di tabel kalibrator: tanpa itu
        // U95 master per baris tidak bisa dihitung ulang, dan pada 7 dari 16 baris Yokogawa/Constant angka aturan nol
        // berada di bawah master. Tabel `tabel-kalibrator-enclosure.json` maupun paket acuan Studio tidak mencatat
        // tahun data standarnya, jadi alasan ini dipasang di setiap set point Bath sampai datanya diisi di Studio
        // (keputusan pemilik 4 Des 2026: tetap terbit dengan bawaan konservatif dan penanda terlihat).
        // Versi paket acuan dari `tabel-kalibrator-enclosure-2026.json` (perintah `acuan:draf-standar-enclosure`,
        // aktif lewat Studio) mencatat `edisi_standar`; selama versi itu yang dibaca, alasan ini tidak dipasang.
        $ragu = (new TabelKalibratorEnclosure)->edisiStandar() === null ? [self::RAGU_DATA_STANDAR_2026] : [];

        if ($titikKe === 6 && $merk !== TabelKalibratorEnclosure::MERK_BERKANAL) {
            $ragu[] = 'SP6 Yokogawa: master merujuk \'PERHITUNGAN FC\'!$M$151, diduga seharusnya M180 (TM-8); belum dijawab TM.';
        }

        return $ragu;
    }

    /**
     * Penahanan kelas dasar (tabel kosong, config) plus hasil tersimpan BASI saklar `bath.radiasi_pembebanan`:
     * baris tanpa penanda dihitung sebelum 4 Des 2026 dengan aturan jenis lain dan ditahan sampai sesi dihitung
     * ulang (yang menulis penanda dan memakai pilihan yang berlaku).
     */
    public function penahanTerbit(CalibrationSession $sesi): array
    {
        return [...parent::penahanTerbit($sesi), ...$this->butirHasilBasiSaklar(
            $sesi,
            self::KUNCI_RADIASI_PEMBEBANAN,
            static function (array $j): ?string {
                if ($j === [] || ! array_is_list($j)) {
                    return null;
                }

                return (string) (PenandaMetode::baca($j)['pilihan'] ?? 'aturan_jenis_lain');
            },
        )];
    }
}
