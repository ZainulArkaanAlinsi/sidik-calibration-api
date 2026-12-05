<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DaftarLabRequest;
use App\Models\Organization;
use App\Models\User;
use App\Services\AkunMenunggu;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * `POST /api/daftar` — karyawan lab baru mendaftar sendiri.
 *
 * Keputusan pemilik 5 Des 2026 (menggantikan "tidak ada `/register`" 18 Sep 2026):
 * akunnya lahir `status=pending`, `role=teknisi`, di organisasi lab tunggal
 * (`Organization::min('id')`). Belum bisa masuk (`POST /login` → 403
 * `akun_menunggu_persetujuan`) sampai admin/super admin menyetujui dan memilih
 * perannya di `/api/akun-menunggu/{user}/setujui`.
 *
 * Balasan SELALU `201 {status: menunggu_persetujuan}` — juga untuk email atau ID
 * pegawai yang sudah terdaftar (tidak ada akun kedua yang dibuat). Dengan begitu
 * endpoint publik ini tidak bisa dipakai menyisir siapa yang punya akun.
 * Throttle `daftar-lab`: 5/jam per IP.
 */
class DaftarLabController extends Controller
{
    public function __invoke(DaftarLabRequest $request, AkunMenunggu $akunMenunggu): JsonResponse
    {
        $data = $request->validated();
        $email = mb_strtolower(trim((string) $data['email']));
        $idPegawai = filled($data['employee_id'] ?? null) ? trim((string) $data['employee_id']) : null;

        $sudahAda = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->when($idPegawai !== null, fn ($q) => $q->orWhere('employee_id', $idPegawai))
            ->exists();

        $organisasi = Organization::query()->min('id');

        // Samakan waktu jawab: bcrypt dijalankan juga untuk email yang sudah ada,
        // supaya lama jawaban tidak membedakan email terdaftar dari yang baru.
        if ($sudahAda) {
            Hash::make((string) $data['password']);
        }

        if (! $sudahAda && $organisasi !== null) {
            try {
                $akun = User::tanpaAudit(fn () => User::query()->create([
                    'organization_id' => (int) $organisasi,
                    'name' => trim((string) $data['name']),
                    'email' => $email,
                    'employee_id' => $idPegawai,
                    'department' => filled($data['departemen'] ?? null) ? trim((string) $data['departemen']) : null,
                    'password' => Hash::make((string) $data['password']),
                    'role' => User::ROLE_TEKNISI,
                    'status' => User::STATUS_PENDING,
                ]));

                $akunMenunggu->catatPendaftaran($akun, AkunMenunggu::JALUR_DAFTAR_LAB);
            } catch (UniqueConstraintViolationException) {
                // Kalah balapan dengan pendaftaran yang sama: jawabannya tetap seragam.
                Log::info('Daftar lab: email/ID pegawai kembar (balapan), tidak dibuat akun kedua.');
            }
        } elseif ($organisasi === null) {
            Log::error('Daftar lab ditolak: belum ada organisasi lab.');

            return response()->json([
                'kode' => 'layanan_belum_siap',
                'message' => 'Pendaftaran belum bisa dipakai. Hubungi admin lab.',
            ], 503);
        }

        return response()->json([
            'status' => 'menunggu_persetujuan',
            'message' => 'Pendaftaran diterima. Akun bisa dipakai setelah disetujui admin lab.',
        ], 201);
    }
}
