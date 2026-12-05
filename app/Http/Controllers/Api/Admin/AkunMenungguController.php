<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Services\AkunMenunggu;
use App\Services\Pencarian\PolaCari;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * `/api/akun-menunggu` — admin & super admin memutuskan akun mandiri yang
 * menunggu persetujuan (keputusan pemilik 5 Des 2026). Kontrak:
 * docs/perintah-frontend-akun-mandiri.md.
 *
 * Hanya akun berstatus `pending` di organisasi pemanggil. Akun organisasi lain
 * dan akun yang tidak menunggu dijawab 404 (bukan 403), sama seperti rute
 * ber-ID lain. Status lama `pending_verifikasi`/`pending_email` tetap lewat
 * `/admin/pengajuan-akun`.
 */
class AkunMenungguController extends Controller
{
    public const JENIS = ['pelanggan', 'lab'];

    public function __construct(private readonly AkunMenunggu $akun) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'jenis' => ['sometimes', 'nullable', Rule::in(self::JENIS)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $halaman = User::query()
            ->where('organization_id', $request->user()->organization_id)
            ->where('status', User::STATUS_PENDING)
            ->where('role', '!=', User::ROLE_SUPER_ADMIN)
            ->when(($data['jenis'] ?? null) === 'pelanggan', fn (Builder $q) => $q->where('role', User::ROLE_PELANGGAN))
            ->when(($data['jenis'] ?? null) === 'lab', fn (Builder $q) => $q->where('role', '!=', User::ROLE_PELANGGAN))
            ->when(filled($data['q'] ?? null), function (Builder $q) use ($data): void {
                $kata = PolaCari::like((string) $data['q']);

                if ($kata === null) {
                    $q->whereRaw('1 = 0');

                    return;
                }

                $q->where(fn (Builder $cari) => $cari->where('name', 'like', $kata)->orWhere('email', 'like', $kata));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20);

        return response()->json([
            'data' => collect($halaman->items())->map(fn (User $u) => $this->bentuk($u))->values(),
            'meta' => [
                'total' => $halaman->total(),
                'per_page' => $halaman->perPage(),
                'current_page' => $halaman->currentPage(),
                'last_page' => $halaman->lastPage(),
            ],
        ]);
    }

    public function setujui(Request $request, User $user): JsonResponse
    {
        $this->pastikanMenunggu($request, $user);

        $pelanggan = $user->role === User::ROLE_PELANGGAN;

        $data = $request->validate(
            $pelanggan
                ? ['customer_id' => ['required', 'integer']]
                : ['role' => ['required', Rule::in(User::rolesAkunBaru())]],
            [
                'customer_id.required' => 'Pilih perusahaan untuk akun pelanggan ini.',
                'role.required' => 'Peran wajib dipilih.',
                'role.in' => 'Peran harus salah satu dari: '.implode(', ', User::rolesAkunBaru()).'.',
            ],
        );

        $perusahaan = null;

        if ($pelanggan) {
            // Perusahaan dicari DI DALAM organisasi pemanggil: ID milik lab lain = 422,
            // tidak pernah menghubungkan akun ke data organisasi lain.
            $perusahaan = Customer::query()
                ->where('organization_id', $request->user()->organization_id)
                ->whereKey((int) $data['customer_id'])
                ->first();

            if ($perusahaan === null) {
                return response()->json([
                    'message' => 'Perusahaan tidak ditemukan.',
                    'errors' => ['customer_id' => ['Perusahaan tidak ditemukan.']],
                ], 422);
            }
        }

        /** @var User $pelaku */
        $pelaku = $request->user();
        $hasil = $this->akun->setujui($user, $pelaku, $perusahaan, $data['role'] ?? null);

        return response()->json(['message' => 'Akun disetujui.', 'data' => $this->bentuk($hasil)]);
    }

    public function tolak(Request $request, User $user): JsonResponse
    {
        $this->pastikanMenunggu($request, $user);

        $alasan = AlasanAksi::baca($request, wajib: false);

        /** @var User $pelaku */
        $pelaku = $request->user();
        $hasil = $this->akun->tolak($user, $pelaku, $alasan);

        return response()->json(['message' => 'Akun ditolak.', 'data' => $this->bentuk($hasil)]);
    }

    private function pastikanMenunggu(Request $request, User $user): void
    {
        PenjagaOrganisasi::pastikanSatu($request, $user);
        abort_unless($user->status === User::STATUS_PENDING && $user->role !== User::ROLE_SUPER_ADMIN, 404);
    }

    /** @return array<string, mixed> */
    private function bentuk(User $u): array
    {
        // Nama kunci mengikuti kontrak aplikasi Lab (PR #272): `name`, `created_at`.
        return [
            'id' => $u->getKey(),
            'name' => $u->name,
            'email' => $u->email,
            'jenis' => $u->role === User::ROLE_PELANGGAN ? 'pelanggan' : 'lab',
            'employee_id' => $u->employee_id,
            'departemen' => $u->department,
            'created_at' => $u->created_at?->toIso8601String(),
            'role' => $u->role,
            'status' => $u->status,
            'lewat_google' => $u->firebase_uid !== null,
        ];
    }
}
