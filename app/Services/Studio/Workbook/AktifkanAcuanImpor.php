<?php

namespace App\Services\Studio\Workbook;

use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\AlurVersiAcuanDitolak;
use Throwable;

/**
 * Impor Studio satu langkah: draf data acuan yang LAHIR dari impor langsung
 * diaktifkan lewat jalur SIMPAN LANGSUNG yang sama dengan
 * `POST /api/studio/data-acuan/versi/{v}/simpan-langsung` (keputusan pemilik
 * 9 Des 2026, docs/permintaan-user-7.md §63): simulasi dampak dijalankan,
 * lalu `AlurVersiAcuan::simpanLangsung` (ajukan + sahkan oleh satu orang,
 * pelaku = pengunggah, log acuan bertanda `satu_orang_keputusan_pemilik_2026-12-09`).
 *
 * Syarat §63 TIDAK dilonggarkan: bila simulasi menunjukkan butir yang wajib
 * diakui manusia (angka cetak terbit bergeser, daun bersama antar varian/paket
 * berubah, sesi gagal), draf TIDAK diaktifkan diam-diam dan tidak ada
 * pengakuan yang dikarang — respons memuat `simulasi_id` + `wajib_diakui`
 * supaya Studio meneruskan ke `simpan-langsung` dengan pengakuan dari orang.
 * Gagal apa pun di sini tidak membatalkan impor (draf tetap ada).
 *
 * Sertifikat/sesi lama tidak berubah: versi lama hanya dipensiunkan, sesi
 * memegang versi stempelnya.
 */
final class AktifkanAcuanImpor
{
    public function __construct(private readonly AlurVersiAcuan $alur) {}

    /**
     * @param  array<string, mixed>  $acuan  `ringkasan['acuan']` hasil impor
     * @return array<string, mixed> `$acuan` + kunci `aktivasi`
     */
    public function jalankan(array $acuan, User $pelaku, string $alasan): array
    {
        $status = (string) ($acuan['status'] ?? '');

        if (! in_array($status, ['draf_dibuat', 'draf_sudah_ada'], true) || empty($acuan['versi_id'])) {
            return $acuan + ['aktivasi' => ['status' => 'tidak_perlu']];
        }

        $versi = PaketAcuanVersi::query()->find((int) $acuan['versi_id']);

        if ($versi === null || $versi->status !== PaketAcuanVersi::STATUS_DRAF) {
            return $acuan + ['aktivasi' => ['status' => 'tidak_perlu']];
        }

        try {
            $sim = $this->alur->simulasikan($versi, $pelaku);
            $wajib = AlurVersiAcuan::butirWajibDiakui($sim);

            if ($wajib !== []) {
                return $acuan + ['aktivasi' => [
                    'status' => 'perlu_tinjau',
                    'simulasi_id' => $sim->id,
                    'wajib_diakui' => $wajib,
                ]];
            }

            $aktif = $this->alur->simpanLangsung(
                $versi,
                $pelaku,
                (int) $sim->id,
                mb_substr('Impor master Studio satu langkah: '.$alasan, 0, 2000),
            );
        } catch (AlurVersiAcuanDitolak $e) {
            return $acuan + ['aktivasi' => ['status' => 'ditolak', 'kode' => $e->kode, 'message' => $e->getMessage()]];
        } catch (Throwable $e) {
            report($e);

            return $acuan + ['aktivasi' => ['status' => 'gagal', 'message' => 'Simulasi/aktivasi gagal; draf tetap ada, aktifkan lewat simpan-langsung.']];
        }

        return $acuan + ['aktivasi' => [
            'status' => 'aktif',
            'nomor_versi' => $aktif->nomor_versi,
            'berlaku_mulai' => $aktif->berlaku_mulai?->toDateString(),
            'simulasi_id' => $sim->id,
        ]];
    }
}
