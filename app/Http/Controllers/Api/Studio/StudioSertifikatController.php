<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Http\Resources\CertificateResource;
use App\Models\AuditLog;
use App\Models\Certificate;
use App\Services\CetakUlangSertifikat;
use App\Services\NomorSertifikat;
use App\Services\PenjagaOrganisasi;
use App\Services\RevisiSertifikat;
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
 * - `formEdit` / `sunting` ("Edit sertifikat", 12 Des 2026): salah ketik pada sertifikat YANG SUDAH TERBIT
 *   diperbaiki dari sertifikatnya, sekali simpan. Di balik layar tetap REVISI (`RevisiSertifikat`, nomor
 *   `<nomor>-R<n>`, PDF dirender ulang, yang lama jadi `digantikan`), karena sertifikat terbit tidak
 *   ditimpa (ISO/IEC 17025 7.8.8). Jejak lama -> baru, pelaku, waktu, dan alasan masuk `audit_logs`.
 *   Aplikasi pelanggan membaca sertifikat terakhir yang terbit, jadi otomatis ikut berubah.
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

    /** Nilai yang sekarang tercetak, untuk mengisi formulir "Edit sertifikat". */
    public function formEdit(Request $request, Certificate $certificate): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $certificate);

        return response()->json(['data' => [
            'id' => $certificate->id,
            'status' => $certificate->status,
            'bisa_diedit' => $certificate->bisaDiubahStatusnya(),
            'nomor' => $certificate->nomor,
            'nomor_dasar' => Certificate::nomorDasar((string) $certificate->nomor),
            'tercetak' => RevisiSertifikat::dataCetak($certificate),
            'catatan' => $certificate->catatan_pelanggan,
        ]]);
    }

    /**
     * Satu klik Simpan: bandingkan dengan yang tercetak, buat revisi, jejak lama -> baru.
     * Alasan boleh kosong (diisi bawaan); jejaknya tetap lengkap.
     */
    public function sunting(Request $request, Certificate $certificate, RevisiSertifikat $revisi): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $certificate);

        $data = $request->validate([
            'nomor' => ['sometimes', 'nullable', 'string', 'max:100'],
            'pemilik' => ['sometimes', 'required', 'string', 'max:255'],
            'alamat' => ['sometimes', 'nullable', 'string', 'max:500'],
            'merk' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tipe' => ['sometimes', 'nullable', 'string', 'max:255'],
            'nomor_seri' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lokasi_kalibrasi' => ['sometimes', 'nullable', 'string', 'max:255'],
            'catatan' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'alasan' => ['nullable', 'string', 'max:2000'],
        ]);

        $lama = RevisiSertifikat::dataCetak($certificate);
        $perubahan = array_intersect_key($data, array_flip(['pemilik', 'alamat', 'merk', 'tipe', 'nomor_seri', 'lokasi_kalibrasi']));
        $alasan = filled($data['alasan'] ?? null) ? trim((string) $data['alasan']) : 'Koreksi penulisan dari Studio (Edit sertifikat).';
        $nomorLama = (string) $certificate->nomor;
        $catatan = $data['catatan'] ?? null;

        $baru = $revisi->terbitkan(
            $certificate,
            $perubahan,
            $alasan,
            filled($catatan) ? trim((string) $catatan) : null,
            $request->user(),
            $data['nomor'] ?? null,
            true,
        );

        $berubah = $lama === null ? [] : RevisiSertifikat::yangBerubah($lama, $perubahan);
        $sebelum = ['nomor' => $nomorLama] + array_intersect_key($lama ?? [], $berubah);
        $sesudah = ['nomor' => $baru->nomor] + $berubah;
        $catat = 'Studio, edit sertifikat '.$nomorLama.' -> '.$baru->nomor.': '.$alasan;

        // Dua sisi: yang lama tahu siapa penggantinya, yang baru tahu apa yang berubah dari yang lama.
        $baru->catatAudit(AuditLog::ACTION_DIUBAH, $sebelum, $sesudah, $catat);
        $certificate->catatAudit(AuditLog::ACTION_DIUBAH, $sebelum, $sesudah, $catat);

        return response()->json([
            'message' => "Perubahan disimpan sebagai {$baru->nomor}. PDF-nya sedang dirender.",
            'data' => new CertificateResource($baru->fresh()),
        ], 202);
    }
}
