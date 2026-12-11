<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Http\Resources\CertificateResource;
use App\Models\AuditLog;
use App\Models\Certificate;
use App\Services\CetakUlangSertifikat;
use App\Services\NomorSertifikat;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio: dua aksi sertifikat yang di Lab belum punya pintu API sendiri
 * (11 Des 2026, keputusan pemilik "semua bisa disunting dari Studio").
 *
 * Revisi, batalkan, tarik, terbitkan ulang yang gagal, daftar, dan detail memakai
 * `CertificateController` yang SAMA (rute di grup Studio). Di sini hanya:
 *
 * - `ubahNomor`: nomor hanya boleh diganti selagi sertifikat BELUM terbit
 *   (`gagal`). Aturannya `NomorSertifikat::periksa()` yang sama dengan approve
 *   (unik per lab, tanpa akhiran -R<n>). Sertifikat terbit tidak ditimpa: nomornya
 *   tercetak di PDF dan QR yang dipegang pelanggan; jalannya revisi, atau tarik
 *   lalu setujui ulang dengan nomor baru.
 * - `cetakUlang`: render ulang PDF dari snapshot beku lewat `CetakUlangSertifikat`
 *   (penjaga penandatangan-beda tetap berlaku). Angka dan nomor tidak berubah.
 *
 * Alasan wajib dan tercatat di `audit_logs`. Gerbang: `studio` + `role:super_admin`.
 */
class StudioSertifikatController extends Controller
{
    public function ubahNomor(Request $request, Certificate $certificate): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $certificate);

        $alasan = AlasanAksi::baca($request);

        if ($certificate->status !== Certificate::STATUS_GAGAL) {
            return response()->json([
                'message' => 'Nomor hanya bisa diganti selagi sertifikat belum terbit. '
                    .'Untuk yang sudah terbit, buat revisi atau tarik lalu setujui ulang dengan nomor baru.',
                'kode' => 'nomor_sertifikat_terkunci',
            ], 422);
        }

        $galat = NomorSertifikat::periksa($certificate->organization_id, $request->input('nomor'));

        if ($galat !== null) {
            return response()->json([
                'message' => $galat['pesan'],
                'kode' => $galat['kode'],
                'errors' => ['nomor' => [$galat['pesan']]],
            ], 422);
        }

        $lama = $certificate->nomor;
        $baru = trim((string) $request->input('nomor'));

        $certificate->update(['nomor' => $baru]);
        $certificate->catatAudit(AuditLog::ACTION_DIUBAH, ['nomor' => $lama], ['nomor' => $baru], 'Studio, ubah nomor sertifikat: '.$alasan);

        return response()->json(['data' => new CertificateResource($certificate->fresh())]);
    }

    public function cetakUlang(Request $request, Certificate $certificate, CetakUlangSertifikat $cetak): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $certificate);

        $alasan = AlasanAksi::baca($request);

        $hasil = $cetak->jalankan([$certificate]);

        if ($hasil['ditolak'] !== []) {
            return response()->json([
                'message' => 'PDF belum bisa dicetak ulang: '.$hasil['ditolak'][0]['alasan'].'.',
                'kode' => 'cetak_ulang_ditolak',
            ], 422);
        }

        $certificate->catatAudit(AuditLog::ACTION_DIUBAH, null, ['pdf' => 'dicetak ulang dari snapshot'], 'Studio, cetak ulang PDF: '.$alasan);

        return response()->json(['data' => new CertificateResource($certificate->fresh())]);
    }
}
