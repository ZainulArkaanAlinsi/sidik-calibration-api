<?php

namespace App\Services\Pelanggan;

use App\Models\AuditLog;
use App\Models\Certificate;
use App\Services\BerkasPdfSertifikat;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kirim PDF sertifikat ke PELANGGAN, plus jejak unduhnya — dipakai `GET /sertifikat/{id}/unduh`
 * (anggota yang login). Pintu kedua, `GET /lacak/sertifikat/{id}/unduh` (tautan bertanda tangan
 * tanpa login, 4 Des 2026), DICABUT keputusan pemilik 5 Des 2026. Kepemilikan diperiksa PEMANGGIL.
 */
class UnduhPdfSertifikat
{
    public function __construct(private readonly BerkasPdfSertifikat $berkas) {}

    /** @param  array<string, mixed>  $jejak  isi `new_data` baris audit */
    public function kirim(Certificate $baris, ?int $pelaku, array $jejak, string $catatan): StreamedResponse
    {
        // 410, bukan 404: barisnya ada & milik dia, tapi PDF batal tidak boleh
        // beredar lagi sebagai dokumen sah (§38.2).
        abort_if(
            $baris->status === Certificate::STATUS_DIBATALKAN,
            410,
            'Sertifikat ini sudah dibatalkan lab, jadi PDF-nya tidak bisa diunduh lagi.',
        );

        abort_unless(filled($baris->pdf_path), 404, 'Sertifikat ini belum punya PDF yang bisa diunduh.');

        $path = $this->berkas->pastikanAda($baris);

        abort_unless($path !== null, 404, 'Berkas PDF sertifikat ini tidak ditemukan.');

        AuditLog::create([
            'organization_id' => $baris->organization_id,
            'entity_type' => $baris->getTable(),
            'entity_id' => $baris->id,
            'action' => AuditLog::ACTION_DIUNDUH_PELANGGAN,
            'old_data' => null,
            'new_data' => $jejak,
            'changed_by' => $pelaku,
            'note' => $catatan,
        ]);

        return Storage::disk('arsip')->download($path, $baris->namaFile('pdf'));
    }
}
