<?php

namespace App\Services\Simulasi;

use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\CustomerMember;
use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Support\Simulasi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Menanam data palsu organisasi `SIMULASI`, bertahap (`tahap`) dan berpotongan
 * (`potongan`) supaya satu request tetap pendek di server 0,1 CPU.
 *
 * Urutan pemanggilan: `akun` → `alat` (berulang sampai `selesai`) → `sesi`
 * (berulang sampai `selesai`). Tiap tahap idempoten: baris yang sudah ada
 * (dikenali lewat email / nomor seri / `client_request_id`) dilewati, tidak
 * ditimpa — `CalibrationSession::booted()` dan penomoran tetap utuh.
 *
 * Akun, PT, dan alat ditulis langsung (query builder) tanpa `Diaudit`: itu
 * pola seeder (`Diaudit::tanpaAudit`), supaya 1.500 alat palsu tidak menjadi
 * 1.500 baris `audit_logs` yang tidak bisa dihapus. Sebagai gantinya tiap
 * panggilan mencatat SATU baris ringkasan di `audit_logs` organisasi simulasi.
 *
 * Sesi TIDAK ditulis langsung: dibuat dan disetujui lewat rute API yang sama
 * dengan aplikasi (`PemanggilApiInternal`), jadi nomor sesi, hitungan GUM,
 * nomor sertifikat, dan job sertifikat menempuh jalur produksi yang asli —
 * dan semua penomorannya per organisasi (`organization_id`), jadi urutan
 * organisasi asli tidak tersentuh.
 */
class PenyiapSimulasi
{
    public const TAHAP = ['akun', 'alat', 'sesi'];

    /** Satu alat generik dari tiap 10 — dipakai sesi contoh dan uji beban. */
    private const NAMA_ALAT_GENERIK = 'SIM-Mistar Baja';

    private const KATEGORI_GENERIK = 'sim-panjang';

    /**
     * Batas sesi contoh yang disetujui `siapkan`. Sertifikatnya tidak pernah
     * dirender (antrean `Simulasi::ANTREAN`), tetapi tetap dibatasi kecil:
     * cukup untuk layar daftar/unduh pelanggan, bukan untuk mengisi antrean.
     */
    public const MAKS_DISETUJUI = 5;

    public function __construct(
        private readonly PemanggilApiInternal $api,
        private readonly CalibrationProfileRegistry $registry,
    ) {}

    /**
     * @param  array<string, int>  $jumlah
     * @return array<string, mixed>
     */
    public function jalankan(string $tahap, array $jumlah, int $potongan, bool $aturUlangSandi): array
    {
        return match ($tahap) {
            'akun' => $this->akun($jumlah, $aturUlangSandi),
            'alat' => $this->alat($jumlah, $potongan),
            'sesi' => $this->sesi($jumlah, $potongan),
            default => throw new RuntimeException("Tahap tidak dikenal: {$tahap}"),
        };
    }

    public function organisasi(): Organization
    {
        $org = Simulasi::organisasi();

        if ($org === null) {
            $org = Organization::tanpaAudit(fn () => Organization::query()->create([
                'nama' => Simulasi::NAMA_ORGANISASI,
                'alamat' => 'Data palsu uji beban — bukan laboratorium sungguhan',
                'email' => 'lab@'.Simulasi::DOMAIN,
                'settings' => [Simulasi::KUNCI_PENANDA => true],
            ]));
            Simulasi::lupakan();
        }

        if ($org->trashed()) {
            Organization::tanpaAudit(fn () => $org->restore());
        }

        return $org;
    }

    /**
     * @param  array<string, int>  $jumlah
     * @return array<string, mixed>
     */
    private function akun(array $jumlah, bool $aturUlangSandi): array
    {
        $org = $this->organisasi();
        $sandi = null;
        $hash = null;

        $adaAkun = DB::table('users')->where('organization_id', $org->id)->exists();

        if (! $adaAkun || $aturUlangSandi) {
            $sandi = Str::password(20, symbols: false);
            $hash = Hash::make($sandi);
        }

        $sekarang = now();
        $dibuat = 0;

        DB::transaction(function () use ($org, $jumlah, $hash, $sekarang, &$dibuat): void {
            $this->pastikanReferensi($org->id, $sekarang);

            foreach ([
                User::ROLE_SUPER_ADMIN => ['sa', $jumlah['super_admin']],
                User::ROLE_ADMIN => ['admin', $jumlah['admin']],
                User::ROLE_TEKNISI => ['teknisi', $jumlah['teknisi']],
            ] as $role => [$awal, $n]) {
                for ($i = 1; $i <= $n; $i++) {
                    $nomor = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
                    $dibuat += $this->pastikanAkun($org->id, "{$awal}{$nomor}@".Simulasi::DOMAIN, Simulasi::AWALAN.ucfirst($awal)." {$nomor}", $role, Simulasi::AWALAN.strtoupper($awal).$nomor, $hash, $sekarang);
                }
            }

            for ($c = 1; $c <= $jumlah['pelanggan']; $c++) {
                $nomor = str_pad((string) $c, 3, '0', STR_PAD_LEFT);
                $nama = Simulasi::AWALAN."PT Pelanggan {$nomor}";
                $customerId = DB::table('customers')->where('organization_id', $org->id)->where('nama', $nama)->value('id');

                if ($customerId === null) {
                    $customerId = DB::table('customers')->insertGetId([
                        'organization_id' => $org->id,
                        'nama' => $nama,
                        'nama_normal' => Str::lower($nama),
                        'alamat' => 'Jl. Simulasi No. '.$c,
                        'email' => "pt{$nomor}@".Simulasi::DOMAIN,
                        'sumber' => 'admin',
                        'created_at' => $sekarang,
                        'updated_at' => $sekarang,
                    ]);
                }

                // 1–2 akun pelanggan per PT (PT ganjil dapat dua).
                $anggota = $c % 2 === 1 ? 2 : 1;

                for ($a = 1; $a <= $anggota; $a++) {
                    $email = "pelanggan{$nomor}-{$a}@".Simulasi::DOMAIN;
                    $dibuat += $this->pastikanAkun($org->id, $email, Simulasi::AWALAN."Pelanggan {$nomor}-{$a}", User::ROLE_PELANGGAN, null, $hash, $sekarang);
                    $userId = (int) DB::table('users')->where('email', $email)->value('id');

                    if (! DB::table('customer_members')->where('customer_id', $customerId)->where('user_id', $userId)->exists()) {
                        DB::table('customer_members')->insert([
                            'organization_id' => $org->id,
                            'customer_id' => $customerId,
                            'user_id' => $userId,
                            'peran' => $a === 1 ? CustomerMember::PERAN_PIC_UTAMA : 'staf',
                            'status' => CustomerMember::STATUS_AKTIF,
                            'created_at' => $sekarang,
                            'updated_at' => $sekarang,
                        ]);
                    }
                }
            }
        });

        $this->catat($org->id, 'siapkan:akun', ['akun_baru' => $dibuat, 'sandi_diatur' => $hash !== null]);

        return [
            'tahap' => 'akun',
            'selesai' => true,
            'akun_baru' => $dibuat,
            // Sandi SATU untuk semua akun simulasi, hanya dikembalikan saat
            // dibuat/diatur ulang. Tidak disimpan di mana pun selain hash-nya.
            'sandi' => $sandi,
            'catatan' => $sandi === null
                ? 'Akun sudah ada; sandi tidak dikirim ulang. Pakai atur_ulang_sandi=1 untuk sandi baru.'
                : 'Simpan sandi ini sekarang. Tidak akan ditampilkan lagi.',
            'akun' => $this->ringkasanAkun($org->id),
        ];
    }

    private function pastikanAkun(int $orgId, string $email, string $nama, string $role, ?string $employeeId, ?string $hash, mixed $sekarang): int
    {
        $ada = DB::table('users')->where('email', $email)->first(['id', 'organization_id']);

        if ($ada !== null) {
            if ((int) $ada->organization_id !== $orgId) {
                throw new RuntimeException("Email simulasi {$email} dipakai akun di luar organisasi SIMULASI; berhenti.");
            }

            // Hidupkan lagi akun yang dimatikan `bersihkan`, dan pasang sandi baru bila diminta.
            DB::table('users')->where('id', $ada->id)->update(array_filter([
                'status' => User::STATUS_AKTIF,
                'password' => $hash,
                'updated_at' => $sekarang,
            ], fn ($v) => $v !== null));

            return 0;
        }

        if ($employeeId !== null && DB::table('users')->where('employee_id', $employeeId)->exists()) {
            $employeeId = null;
        }

        DB::table('users')->insert([
            'organization_id' => $orgId,
            'name' => $nama,
            'email' => $email,
            'email_verified_at' => $sekarang,
            'password' => $hash ?? Hash::make(Str::password(32)),
            'role' => $role,
            'status' => User::STATUS_AKTIF,
            'employee_id' => $employeeId,
            'department' => $role === User::ROLE_PELANGGAN ? null : 'Simulasi',
            'created_at' => $sekarang,
            'updated_at' => $sekarang,
        ]);

        return 1;
    }

    /** Kategori per profil + kategori generik + satu standar acuan (gauge block). */
    private function pastikanReferensi(int $orgId, mixed $sekarang): void
    {
        $kategori = [self::KATEGORI_GENERIK => 'SIM-Panjang'];

        foreach ($this->registry->semua() as $profil) {
            $kategori['sim-'.$profil->kode()] = Simulasi::AWALAN.$profil->namaAlatKemampuan();
        }

        foreach ($kategori as $kode => $nama) {
            if (! DB::table('equipment_categories')->where('organization_id', $orgId)->where('kode', $kode)->exists()) {
                DB::table('equipment_categories')->insert([
                    'organization_id' => $orgId,
                    'kode' => $kode,
                    'nama' => $nama,
                    'created_at' => $sekarang,
                    'updated_at' => $sekarang,
                ]);
            }
        }

        if (! DB::table('standards')->where('organization_id', $orgId)->where('serial_number', 'SIM-STD-001')->exists()) {
            DB::table('standards')->insert([
                'organization_id' => $orgId,
                'nama' => 'SIM-Gauge Block Set Grade 0',
                'merk' => 'Simulasi',
                'serial_number' => 'SIM-STD-001',
                'no_sertifikat' => 'SIM/STD/001',
                'tertelusur_ke' => 'SIMULASI',
                'berlaku_sampai' => now()->addYears(2)->toDateString(),
                'ketidakpastian' => 0.0004,
                'satuan_ketidakpastian' => 'mm',
                'faktor_cakupan' => 2,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ]);
        }
    }

    /**
     * @param  array<string, int>  $jumlah
     * @return array<string, mixed>
     */
    private function alat(array $jumlah, int $potongan): array
    {
        $org = $this->wajibAdaAkun();
        $target = $jumlah['alat'];
        $sudah = DB::table('equipments')->where('organization_id', $org->id)->count();

        if ($sudah >= $target) {
            return ['tahap' => 'alat', 'selesai' => true, 'alat' => $sudah, 'target' => $target];
        }

        $pelanggan = DB::table('customers')->where('organization_id', $org->id)->orderBy('id')->pluck('id')->all();
        $kategori = DB::table('equipment_categories')->where('organization_id', $org->id)->pluck('id', 'kode')->all();
        $profil = $this->registry->semua();

        if ($pelanggan === []) {
            throw new RuntimeException('Belum ada PT simulasi; jalankan tahap akun dulu.');
        }

        $sekarang = now();
        $baris = [];
        $nomorAda = DB::table('equipments')->where('organization_id', $org->id)->pluck('serial_number')->flip();

        for ($e = 1; $e <= $target && count($baris) < $potongan; $e++) {
            $seri = sprintf('SIM-EQ-%05d', $e);

            if ($nomorAda->has($seri)) {
                continue;
            }

            $generik = $e % 10 === 1;
            $p = $generik ? null : $profil[$e % count($profil)];

            $baris[] = [
                'organization_id' => $org->id,
                // Alat generik (yang dipakai sesi & sertifikat) disebar ke SEMUA PT, bukan hanya PT bernomor ganjil.
                'customer_id' => $pelanggan[($generik ? intdiv($e, 10) : $e) % count($pelanggan)],
                'equipment_category_id' => $kategori[$generik ? self::KATEGORI_GENERIK : 'sim-'.$p->kode()],
                'nama_alat' => $generik ? self::NAMA_ALAT_GENERIK : $p->namaAlatKemampuan(),
                'nama_alat_kemampuan' => $generik ? null : $p->namaAlatKemampuan(),
                'merk' => 'Simulasi',
                'model' => 'SIM-'.($e % 7 + 1),
                'serial_number' => $seri,
                'satuan' => $generik ? 'mm' : null,
                'resolusi' => $generik ? 0.01 : null,
                'toleransi' => $generik ? 0.05 : null,
                'range_min' => $generik ? 0 : null,
                'range_max' => $generik ? 300 : null,
                'status' => 'aktif',
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ];
        }

        foreach (array_chunk($baris, 100) as $potong) {
            DB::table('equipments')->insert($potong);
        }

        $total = $sudah + count($baris);
        $this->catat($org->id, 'siapkan:alat', ['alat_baru' => count($baris), 'total' => $total]);

        return ['tahap' => 'alat', 'selesai' => $total >= $target, 'alat_baru' => count($baris), 'alat' => $total, 'target' => $target];
    }

    /**
     * Sesi contoh lewat API asli. Pembagian status (deterministik per nomor):
     * 20% draf, sisanya menunggu persetujuan, dan paling banyak
     * `MAKS_DISETUJUI` yang disetujui (sertifikatnya diparkir, tidak dirender).
     *
     * @param  array<string, int>  $jumlah
     * @return array<string, mixed>
     */
    private function sesi(array $jumlah, int $potongan): array
    {
        $org = $this->wajibAdaAkun();
        $target = $jumlah['sesi'];

        $teknisi = User::query()->where('organization_id', $org->id)->where('role', User::ROLE_TEKNISI)->where('status', User::STATUS_AKTIF)->orderBy('id')->get()->values();
        $admin = User::query()->where('organization_id', $org->id)->where('role', User::ROLE_ADMIN)->where('status', User::STATUS_AKTIF)->orderBy('id')->get()->values();
        $alat = DB::table('equipments')->where('organization_id', $org->id)->where('nama_alat', self::NAMA_ALAT_GENERIK)->orderBy('id')->pluck('id')->all();
        $standar = (int) DB::table('standards')->where('organization_id', $org->id)->where('serial_number', 'SIM-STD-001')->value('id');

        if ($teknisi->isEmpty() || $admin->isEmpty() || $alat === []) {
            throw new RuntimeException('Akun/alat simulasi belum lengkap; jalankan tahap akun dan alat dulu.');
        }

        $dibuat = 0;
        $disetujui = 0;
        $gagal = [];

        // Anggaran waktu per panggilan: berhenti lebih awal dan biarkan pemanggil
        // memanggil lagi, supaya request tidak menabrak `max_execution_time`.
        $batas = microtime(true) + (float) config('simulasi.batas_detik', 12);

        for ($s = 1; $s <= $target && $dibuat < $potongan && microtime(true) < $batas; $s++) {
            $kunci = $this->uuidSesi($org->id, $s);
            $bagian = $s % 20;
            $ada = CalibrationSession::withTrashed()->where('organization_id', $org->id)->where('client_request_id', $kunci)->first(['id', 'status']);

            if ($ada === null) {
                [$kode, $isi] = $this->api->kirim($teknisi[$s % $teknisi->count()], 'POST', '/api/calibrations', [
                    ...self::muatanSesi($alat[$s % count($alat)], $standar, $s),
                    'client_request_id' => $kunci,
                    'status' => $bagian < 4 ? CalibrationSession::STATUS_DRAFT : CalibrationSession::STATUS_MENUNGGU_APPROVAL,
                ]);

                if ($kode !== 201) {
                    $gagal[] = ['sesi_ke' => $s, 'kode' => $kode, 'pesan' => mb_substr((string) ($isi['message'] ?? ''), 0, 200)];

                    break;
                }

                $dibuat++;
                $sesiId = (int) ($isi['data']['id'] ?? 0);
                $status = (string) ($isi['data']['status'] ?? '');
            } else {
                $sesiId = (int) $ada->id;
                $status = (string) $ada->status;
            }

            // Seperempat disetujui — termasuk sesi yang lahir di panggilan
            // sebelumnya tetapi persetujuannya terpotong anggaran waktu.
            if ($bagian < 15 || $status !== CalibrationSession::STATUS_MENUNGGU_APPROVAL
                || DB::table('certificates')->where('organization_id', $org->id)->count() >= self::MAKS_DISETUJUI) {
                continue;
            }

            $penyetuju = $admin[$s % $admin->count()];
            // Alur Master Data yang asli: isi Order Number di data administrasi, lalu setujui.
            [$kodeSetuju, $isiSetuju] = $this->api->kirim($penyetuju, 'PATCH', "/api/calibrations/{$sesiId}/admin", [
                'nomor_order' => sprintf('SIM-ORD-%05d', $s),
            ]);

            if ($kodeSetuju === 200) {
                [$kodeSetuju, $isiSetuju] = $this->api->kirim($penyetuju, 'POST', "/api/calibrations/{$sesiId}/approve", [
                    'nomor_sertifikat' => sprintf('SIM/CAL/%s/%04d', now()->format('Y'), $s),
                ]);
            }

            if ($kodeSetuju === 200) {
                $disetujui++;
            } else {
                $gagal[] = ['sesi_ke' => $s, 'kode' => $kodeSetuju, 'pesan' => mb_substr((string) ($isiSetuju['message'] ?? ''), 0, 200)];

                break;
            }
        }

        $total = CalibrationSession::withTrashed()->where('organization_id', $org->id)->where('client_request_id', 'like', $this->awalanUuid($org->id).'%')->count();
        $this->catat($org->id, 'siapkan:sesi', ['sesi_baru' => $dibuat, 'disetujui' => $disetujui, 'gagal' => count($gagal)]);

        return [
            'tahap' => 'sesi',
            'selesai' => ($total >= $target && $s > $target) || $gagal !== [],
            'sesi_baru' => $dibuat,
            'disetujui_baru' => $disetujui,
            'sesi' => $total,
            'target' => $target,
            'gagal' => $gagal,
        ];
    }

    /**
     * Pembacaan realistis alat panjang generik: 3 titik × 3–5 pengulangan,
     * simpangan ± beberapa resolusi. Deterministik per nomor sesi.
     *
     * @return array<string, mixed>
     */
    public static function muatanSesi(int $equipmentId, int $standardId, int $benih): array
    {
        mt_srand($benih);
        $titik = [];

        foreach ([10.0, 100.0, 250.0] as $nominal) {
            $n = mt_rand(3, 5);
            $bacaan = [];

            for ($i = 0; $i < $n; $i++) {
                $bacaan[] = round($nominal + mt_rand(-3, 4) * 0.01, 2);
            }

            $titik[] = ['titik_ukur' => $nominal, 'satuan' => 'mm', 'pembacaan' => $bacaan];
        }

        mt_srand();

        return [
            'equipment_id' => $equipmentId,
            'standard_id' => $standardId,
            'input_method' => 'manual',
            'tanggal_kalibrasi' => now()->subDays($benih % 25 + 1)->toIso8601ZuluString(),
            'suhu_ruang' => 23.0 + ($benih % 5) * 0.3,
            'kelembaban' => 50.0 + ($benih % 9),
            'measurements' => $titik,
        ];
    }

    /** `client_request_id` deterministik (UUID v4 berbentuk sah) per organisasi + nomor. */
    private function uuidSesi(int $orgId, int $s): string
    {
        return $this->awalanUuid($orgId).sprintf('%012d', $s);
    }

    private function awalanUuid(int $orgId): string
    {
        // xxxxxxxx-xxxx-4xxx-8xxx-  (sah untuk aturan `uuid` Laravel)
        return sprintf('51a0%04x-0000-4000-8000-', $orgId % 0xFFFF);
    }

    private function wajibAdaAkun(): Organization
    {
        $org = Simulasi::organisasi();

        if ($org === null || ! DB::table('users')->where('organization_id', $org->id)->exists()) {
            throw new RuntimeException('Organisasi SIMULASI belum disiapkan; jalankan tahap akun dulu.');
        }

        return $org;
    }

    /** @return array<string, int> */
    public function ringkasanAkun(int $orgId): array
    {
        return DB::table('users')->where('organization_id', $orgId)->where('status', User::STATUS_AKTIF)
            ->selectRaw('role, count(*) as n')->groupBy('role')->pluck('n', 'role')
            ->map(fn ($n) => (int) $n)->all();
    }

    /** @param  array<string, mixed>  $data */
    public function catat(int $orgId, string $catatan, array $data): void
    {
        AuditLog::query()->create([
            'organization_id' => $orgId,
            'entity_type' => 'simulasi',
            'entity_id' => $orgId,
            'action' => AuditLog::ACTION_DIUBAH,
            'new_data' => $data,
            'note' => $catatan,
        ]);
    }
}
