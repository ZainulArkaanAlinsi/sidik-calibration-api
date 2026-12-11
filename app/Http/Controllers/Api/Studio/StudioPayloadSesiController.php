<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Api\CalibrationController;
use App\Http\Controllers\Controller;
use App\Http\Requests\AutoclaveStoreRequest;
use App\Http\Requests\CalibrationRequest;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Services\PenjagaOrganisasi;
use App\Services\Studio\PayloadSesiStudio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Studio: koreksi lembar jenis APA PUN (multi-sensor, multi-tahap) lewat muatan penuh
 * (12 Des 2026, keputusan pemilik). Tanpa jalur hitung baru:
 *
 * - `GET  /studio/sesi/{id}/payload` : muatan sesi dalam bentuk yang dikirim aplikasi Lab.
 * - `PUT  /studio/sesi/{id}/payload` : `{payload, alasan}` divalidasi `CalibrationRequest`
 *   (atau `AutoclaveStoreRequest` untuk Autoklaf) dan disimpan `CalibrationController::update()`
 *   / `perbaruiAutoclave()` yang SAMA dengan `PUT /calibrations/{id}`, jadi aturan status
 *   (disetujui terkunci), alasan koreksi, jejak lama -> baru, hitung ulang, dan siaran identik.
 *   Tambahan di sini hanya satu baris audit: tiap nilai daun yang berubah (lama -> baru) + alasan.
 */
class StudioPayloadSesiController extends Controller
{
    public function tampil(Request $request, CalibrationSession $calibration): JsonResponse
    {
        PenjagaOrganisasi::pastikanSatu($request, $calibration);

        return response()->json([
            'data' => [
                'jenis' => $calibration->adalahAutoclave() ? 'autoclave' : 'pembacaan',
                'status' => $calibration->status,
                'payload' => PayloadSesiStudio::dari($calibration),
            ],
        ]);
    }

    public function perbarui(Request $request, CalibrationSession $calibration): Response
    {
        PenjagaOrganisasi::pastikanSatu($request, $calibration);

        $data = $request->validate([
            'payload' => ['required', 'array'],
            'alasan' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'alasan.required' => 'Alasan koreksi wajib diisi.',
            'alasan.min' => 'Alasan koreksi terlalu pendek; tulis apa yang salah dan dari mana angka benarnya.',
        ]);

        $alasan = trim($data['alasan']);
        $lama = PayloadSesiStudio::dari($calibration);
        $baru = $data['payload'];
        $autoklaf = $calibration->adalahAutoclave();

        // Request Lab yang SAMA, isinya diganti muatan. createFrom menyalin pengguna dan rute.
        $kelas = $autoklaf ? AutoclaveStoreRequest::class : CalibrationRequest::class;
        $sub = $kelas::createFrom($request);
        $sub->setMethod('PUT');
        $sub->setContainer(app())->setRedirector(app('redirect'));
        $sub->replace([...$baru, 'alasan_koreksi' => $alasan]);
        $sub->validateResolved();

        $kontroler = app(CalibrationController::class);
        $respons = $autoklaf
            ? $kontroler->perbaruiAutoclave($sub, $calibration)
            : $kontroler->update($sub, $calibration);

        if ($respons->getStatusCode() >= 200 && $respons->getStatusCode() < 300) {
            $beda = PayloadSesiStudio::bedaDaun($lama, $baru);

            if ($beda['lama'] !== []) {
                AuditLog::create([
                    'organization_id' => $calibration->organization_id,
                    'entity_type' => $calibration->getTable(),
                    'entity_id' => $calibration->getKey(),
                    'action' => AuditLog::ACTION_DIUBAH,
                    'old_data' => ['nilai' => $beda['lama']],
                    'new_data' => ['nilai' => $beda['baru']],
                    'changed_by' => $request->user()->id,
                    'note' => 'Studio, koreksi lembar: '.$alasan,
                ]);
            }
        }

        return $respons;
    }
}
