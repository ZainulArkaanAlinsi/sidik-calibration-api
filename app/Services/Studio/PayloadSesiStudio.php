<?php

namespace App\Services\Studio;

use App\Models\CalibrationSession;
use App\Services\Simulasi\PayloadDariSesi;

/**
 * Isi sebuah sesi tersimpan -> muatan `PUT /api/calibrations/{id}` yang dikirim aplikasi Lab
 * (12 Des 2026, keputusan pemilik: Studio bisa mengoreksi SEMUA jenis lembar).
 *
 * Tidak ada jalur hitung baru. Pembalik baris mentah -> `measurements[]` per keluarga alat
 * sudah ada (`PayloadDariSesi`, kebalikan `CalibrationController::susunPengukuran()`); kelas
 * ini hanya menambah kepala sesi dengan ID (bukan nama) dan status, supaya muatannya bisa
 * dikirim apa adanya ke `CalibrationController::update()` lewat `CalibrationRequest` yang sama.
 * Kesetaraannya dibuktikan `StudioPayloadSesiTest` (ambil muatan -> kirim tanpa ubah ->
 * hasil hitung identik) untuk semua profil yang punya bahan uji.
 *
 * Nilai angka dikembalikan apa adanya dari kolom `decimal` (tanpa pembulatan).
 */
final class PayloadSesiStudio
{
    /** Kolom kepala yang boleh null (dikirim null supaya bisa diisi dari editor). */
    private const KEPALA_BOLEH_NULL = [
        'standard_id', 'thermohygro_standard_id', 'tanggal_terima', 'lokasi_nama', 'room_id',
        'calibration_method_id', 'nomor_order', 'suhu_awal', 'suhu_akhir', 'kelembaban_awal',
        'kelembaban_akhir', 'tekanan_awal', 'tekanan_akhir', 'waktu_awal', 'waktu_akhir',
        'catatan_teknisi', 'alat_model', 'alat_serial_number', 'alat_merk', 'pemilik_nama',
        'pemilik_alamat', 'mode_kalibrasi', 'tipe_sensor', 'alat_bantu', 'tipe_pencelupan',
    ];

    /** Kolom kepala yang dikirim hanya bila terisi. */
    private const KEPALA_BILA_ADA = ['spesifikasi_alat', 'titik_es'];

    /**
     * @return array<string, mixed>
     */
    public static function dari(CalibrationSession $sesi): array
    {
        $sesi->loadMissing(['rawMeasurements.standard']);

        $muatan = [
            'equipment_id' => $sesi->equipment_id,
            'input_method' => $sesi->input_method,
            'lokasi' => $sesi->lokasi,
            'tanggal_kalibrasi' => $sesi->tanggal_kalibrasi?->toDateString(),
        ];

        foreach (self::KEPALA_BOLEH_NULL as $kolom) {
            $nilai = $kolom === 'tanggal_terima'
                ? $sesi->tanggal_terima?->toDateString()
                : $sesi->{$kolom};
            $muatan[$kolom] = $nilai === '' ? null : $nilai;
        }

        foreach (self::KEPALA_BILA_ADA as $kolom) {
            $nilai = $sesi->{$kolom};

            if ($nilai !== null && $nilai !== []) {
                $muatan[$kolom] = $nilai;
            }
        }

        // `perlu_revisi` tidak boleh dikirim ulang sebagai status (aturan Lab: draft atau
        // menunggu_approval); tanpa `status`, Lab memperlakukannya sebagai kirim ulang.
        if (in_array($sesi->status, [CalibrationSession::STATUS_DRAFT, CalibrationSession::STATUS_MENUNGGU_APPROVAL], true)) {
            $muatan['status'] = $sesi->status;
        }

        if ($sesi->adalahAutoclave()) {
            return [...$muatan, ...(array) ($sesi->hasil_autoclave['lembar'] ?? [])];
        }

        $bahan = PayloadDariSesi::dariDenganId($sesi);

        // Sieve menanam opening di `spesifikasi_alat.sieve.opening`.
        if (isset($bahan['sesi']['spesifikasi_alat'])) {
            $muatan['spesifikasi_alat'] = $bahan['sesi']['spesifikasi_alat'];
        }

        $titik = [];

        foreach ($bahan['measurements'] as $m) {
            unset($m['standar_nama']);
            $titik[] = $m;
        }

        $muatan['measurements'] = $titik;

        return $muatan;
    }

    /**
     * Daun yang beda antara dua muatan: path bertitik -> nilai.
     * Angka dibandingkan sebagai angka (`50.10` == `50.1`), selain itu apa adanya.
     *
     * @param  array<string, mixed>  $lama
     * @param  array<string, mixed>  $baru
     * @return array{lama: array<string, mixed>, baru: array<string, mixed>}
     */
    public static function bedaDaun(array $lama, array $baru): array
    {
        $a = self::ratakan($lama);
        $b = self::ratakan($baru);
        $hasil = ['lama' => [], 'baru' => []];

        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $path) {
            $x = $a[$path] ?? null;
            $y = $b[$path] ?? null;

            if (is_numeric($x) && is_numeric($y) && (float) $x === (float) $y) {
                continue;
            }

            if ($x === $y) {
                continue;
            }

            $hasil['lama'][$path] = $x;
            $hasil['baru'][$path] = $y;
        }

        return $hasil;
    }

    /**
     * @param  array<mixed>  $pohon
     * @return array<string, mixed>
     */
    private static function ratakan(array $pohon, string $awalan = ''): array
    {
        $rata = [];

        foreach ($pohon as $kunci => $nilai) {
            $path = $awalan === '' ? (string) $kunci : $awalan.'.'.$kunci;

            if (is_array($nilai) && $nilai !== []) {
                $rata += self::ratakan($nilai, $path);
            } else {
                $rata[$path] = is_array($nilai) ? null : $nilai;
            }
        }

        return $rata;
    }
}
