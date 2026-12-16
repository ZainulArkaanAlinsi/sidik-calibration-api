<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * `POST /api/studio/kunci-master-excel` — gerbang menu "Master Excel" Studio (keputusan pemilik
 * 16 Des 2026): tiap menu dibuka, sandi AKUN pelaku diverifikasi ulang (`Hash::check`).
 *
 * Ini sandi akun milik pemanggil, BUKAN sandi master Excel (`SIDIK_MASTER_SANDI` tidak pernah
 * diterima dari klien). Sandi tidak dilog, tidak disimpan, tidak dikembalikan, dan tidak masuk
 * `audit_logs`. Percobaan dibatasi 5/menit per akun (`studio-kunci-master`).
 *
 * 200 `{ok: true}`; salah -> 422 `{kode: sandi_salah, message}`.
 */
class KunciMasterExcelController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sandi' => ['required', 'string', 'max:256'],
        ]);

        $user = $request->user();

        if (! $this->cocok($data['sandi'], (string) $user->password)) {
            return response()->json(['kode' => 'sandi_salah', 'message' => 'Sandi salah.'], 422);
        }

        AuditLog::create([
            'organization_id' => $user->organization_id,
            'entity_type' => $user->getTable(),
            'entity_id' => $user->id,
            'action' => AuditLog::ACTION_MASTER_EXCEL_DIBUKA,
            'old_data' => null,
            'new_data' => null,
            'changed_by' => $user->id,
            'note' => 'Menu Master Excel Studio dibuka (sandi akun diverifikasi).',
        ]);

        return response()->json(['ok' => true]);
    }

    private function cocok(#[SensitiveParameter] string $sandi, string $hash): bool
    {
        return $hash !== '' && Hash::check($sandi, $hash);
    }
}
