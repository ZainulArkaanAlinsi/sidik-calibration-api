<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\IdentitasKlien;
use App\Http\Requests\GantiSandiSendiriRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\MatriksIzin;
use App\Services\Studio\AkunStudio;
use App\Support\FiturSaklar;
use App\Support\KonfigurasiVersi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $identifier = $credentials['identifier'];

        // Ada '@' → anggap email, kalau nggak → ID pegawai.
        $field = Str::contains($identifier, '@') ? 'email' : 'employee_id';

        $user = User::where($field, $identifier)->first();

        // Pesan errornya sengaja disamain buat akun nggak ada & password salah,
        // biar orang luar nggak bisa nebak-nebak ID/email mana yang kedaftar.
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'ID pegawai / email atau password salah.'], 401);
        }

        // Benteng aslinya ada di sini, bukan di UI — orang bisa nembak API
        // langsung pakai curl tanpa lewat app.
        // `kode` stabil (keputusan pemilik 5 Des 2026, akun mandiri lewat `POST /daftar`):
        // aplikasi bercabang pada kode ini, bukan pada kalimatnya.
        if ($user->status === User::STATUS_PENDING) {
            return response()->json([
                'kode' => 'akun_menunggu_persetujuan',
                'message' => 'Akun kamu belum disetujui admin. Tunggu konfirmasi dulu ya.',
            ], 403);
        }

        if ($user->status === User::STATUS_NONAKTIF) {
            return response()->json(['message' => 'Akun ini nonaktif. Hubungi admin.'], 403);
        }

        // Akun pelanggan ditolak di pintu internal (REQ-AUTH-07).
        //
        // Diperiksa SESUDAH sandinya cocok, bukan sebelum: kalau dicek duluan,
        // balasan buat email pelanggan jadi beda dari balasan buat email yang
        // nggak terdaftar, dan orang luar bisa memakai perbedaan itu buat
        // menyisir email mana yang punya akun di sini.
        //
        // Pesannya menyebut nama aplikasinya. Tanpa itu, PIC yang kebetulan
        // memasang aplikasi teknisi mentok di layar galat tanpa tahu harus ke
        // mana — dan yang dia lakukan berikutnya menelepon lab.
        //
        // `super_admin` DULU ikut ditolak di sini, dan itu dicabut Fase 2.
        //
        // Penolakannya menyuruh dia "pakai panel admin di peramban" sementara
        // `User::canAccessPanel()` cuma nerima `ROLE_ADMIN` — petunjuk ke pintu
        // yang ikut terkunci. Dua-duanya dibuka bareng: panel lewat
        // `canAccessPanel()`, aplikasi lewat sini.
        //
        // Sejak K-49-14 (15 Okt 2026) token ini juga MENULIS seperti admin &
        // teknisi di organisasinya sendiri — `EnsureUserHasRole::lolosSuperAdmin()`.
        // Pemisahan wewenang (K-30-03) tetap memblokirnya dari menyetujui atau
        // mengesahkan sesi yang ikut dia isi. APK lama yang memetakan role
        // asing ke `viewer` tetap tampil read-only dan nggak ada yang crash.
        if ($user->role === User::ROLE_PELANGGAN) {
            return response()->json([
                'kode' => 'bukan_akun_internal',
                'message' => 'Akun ini terdaftar sebagai akun pelanggan. Silakan masuk lewat aplikasi SIDIK Pelanggan.',
            ], 403);
        }

        // K-50-12 — login dari klien Sidik Studio (`X-Klien: sidik-studio`):
        // HANYA super admin aktif yang dapat token, dan tokennya ber-ability
        // `studio` saja (tidak memuat `internal`, jadi mati di semua rute lab;
        // sebaliknya token lab tidak membuka Studio). Diperiksa SESUDAH sandi
        // cocok, pesan sama untuk "bukan akun Studio" dan peran selain super admin.
        // Aplikasi lapangan (tanpa header itu) tidak tersentuh.
        if (IdentitasKlien::dariStudio($request)) {
            if (! AkunStudio::bisaMasuk($user)) {
                return response()->json([
                    'kode' => 'bukan_akun_studio',
                    'message' => 'Akun ini tidak punya akses ke Sidik Studio.',
                ], 403);
            }

            return response()->json([
                'data' => [
                    'token' => $user->createToken('studio', [AkunStudio::ABILITY])->plainTextToken,
                    'user' => new UserResource($user),
                ],
            ]);
        }

        return response()->json([
            'data' => [
                // Ability `internal` — dibaca middleware `aplikasi:internal`.
                // Sebelum ini tokennya `['*']` (default Sanctum), yang lolos
                // gerbang aplikasi mana pun. Token lama tetap diterima; lihat
                // `PastikanAplikasi` soal kapan itu berhenti.
                'token' => $user->createToken('mobile', ['internal'])->plainTextToken,
                'user' => new UserResource($user),
            ],
        ]);
    }
    /*
     * TIDAK ADA `register()`.
     *
     * Pendaftaran mandiri orang lab dicabut: akun teknisi/admin/viewer dibuat
     * admin lewat panel (Filament `CreateUser`), bukan lewat form publik.
     * Alasannya di AGENTS.md §Akun Lahir dari Undangan.
     *
     * Yang lama tidak pernah memberi akses langsung — statusnya `pending` dan
     * admin tetap harus menyetujui. Yang dicabut bukan lubang aksesnya,
     * melainkan dua hal lain: antrean persetujuan yang bisa dibanjiri siapa pun
     * dari internet, dan pemohon yang mengarang `employee_id` lalu lolos karena
     * admin sedang buru-buru. Keduanya hilang begitu tidak ada pintu publik.
     */

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => new UserResource($request->user())]);
    }

    /**
     * Izin pemanggil, buat nyembunyiin tombol yang bakal ditolak (fase-2 §1).
     *
     * Dijawab dari middleware `role:` di rute yang beneran terdaftar, BUKAN dari
     * daftar tulis tangan — lihat `MatriksIzin`. Yang bikin bug sebelumnya:
     * aturannya di-hardcode di mobile, jadi tiap backend ganti aturan mobile ikut
     * basi diam-diam.
     *
     * Ini alat buat TAMPILAN, bukan penjagaan. Penjagaannya tetap di middleware;
     * kalau mobile ngeyel manggil, tetap `403`.
     */
    public function permissions(Request $request, MatriksIzin $matriks): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $matriks->untuk($user) + [
            // Fitur opsional yang sedang dimatikan Super Admin untuk lab ini
            // (`PUT /organization/fitur`), supaya tombolnya bisa disembunyikan.
            // Aditif; urut sesuai daftar resmi. Penjagaannya tetap di server:
            // rute fitur itu menjawab 503 `fitur_dimatikan`.
            'fitur_nonaktif' => FiturSaklar::nonaktif($user->organization),
            // Stempel buram: berubah bila konfigurasi lab/izin berubah.
            'konfigurasi_versi' => KonfigurasiVersi::untuk($user),
        ]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Berhasil logout.']);
    }

    /**
     * Ganti sandi SENDIRI — semua peran internal, termasuk `viewer` dan
     * `super_admin` (mengganti sandi sendiri bukan "menulis data lab").
     *
     * Pola `Pelanggan\SayaController::gantiSandi()`, dengan tiga beda yang
     * disengaja:
     *
     * 1. **Throttle sempit per akun** (`ganti-sandi-lab`, di rute): jalur ini
     *    menerima tebakan sandi lama dari siapa pun yang memegang token.
     * 2. **Jejak audit lewat model, bukan tulisan tangan.** `User` memakai
     *    `Diaudit`, jadi `save()` di bawah otomatis menulis satu baris
     *    `audit_logs` (`users`, `diubah`, `changed_by` = pemanggil) dengan
     *    kolom `password` disensor di nilai lama DAN baru — tidak ada sandi,
     *    polos maupun hash, di jejak. Tidak ada `catatAudit()` kedua di sini:
     *    dua baris untuk satu peristiwa membuat jejaknya terbaca seperti dua
     *    pergantian.
     * 3. **Hanya kolom `password` yang disentuh.** `role`, `status`, dan
     *    `organization_id` tidak ikut — `forceFill` satu kunci, bukan
     *    `update($request->validated())`.
     *
     * Token yang sedang dipakai DIPERTAHANKAN dan token lain dicabut
     * (termasuk token Sidik Studio akun yang sama): orang yang mengganti sandi
     * hampir selalu curiga ada sesi lain, dan mengusir sesinya sendiri terbaca
     * seperti kegagalan, bukan keberhasilan.
     */
    public function gantiSandi(GantiSandiSendiriRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        if (! Hash::check($data['sandi_lama'], (string) $user->password)) {
            return response()->json([
                'kode' => 'sandi_lama_salah',
                'message' => 'Sandi lama tidak cocok.',
            ], 422);
        }

        $sekarang = $user->currentAccessToken();
        $idSekarang = $sekarang instanceof PersonalAccessToken ? $sekarang->getKey() : null;

        $dicabut = DB::transaction(function () use ($user, $data, $idSekarang): int {
            $user->forceFill(['password' => Hash::make($data['sandi'])])->save();

            return $user->tokens()
                ->when($idSekarang !== null, fn ($kueri) => $kueri->whereKeyNot($idSekarang))
                ->delete();
        });

        return response()->json([
            'message' => 'Sandi berhasil diganti.',
            'data' => ['sesi_dicabut' => $dicabut],
        ]);
    }

    /**
     * Cabut SEMUA token, termasuk yang lagi dipakai sekarang.
     *
     * Ini jawabannya kalau HP teknisi ilang: token Sanctum nggak kadaluarsa
     * sendiri, jadi tanpa endpoint ini sesi di HP yang ilang bakal hidup selamanya.
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $jumlah = $request->user()->tokens()->count();
        $request->user()->tokens()->delete();

        return response()->json([
            'message' => 'Berhasil keluar dari semua perangkat.',
            'data' => ['sesi_dicabut' => $jumlah],
        ]);
    }
}
