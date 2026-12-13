<?php

namespace App\Services\Simulasi;

use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\CustomerMember;
use App\Models\Organization;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Support\Simulasi;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Menanam data palsu organisasi `SIMULASI`, bertahap (`tahap`) dan berpotongan
 * (`potongan`) supaya satu request tetap pendek di server 0,1 CPU.
 *
 * Urutan pemanggilan: `akun` → `alat` (berulang sampai `selesai`) → `sesi`
 * (berulang sampai `selesai`) → `alur` (uji alur penuh per profil alat, berulang sampai
 * `selesai`; sertifikatnya DIRENDER sungguhan, lihat `AlurUji`). Tiap tahap idempoten: baris yang sudah ada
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
    public const TAHAP = ['akun', 'alat', 'sesi', 'alur'];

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
        private readonly AlurUji $alur,
    ) {}

    /**
     * @param  array<string, int>  $jumlah
     * @return array<string, mixed>
     */
    public function jalankan(string $tahap, array $jumlah, int $potongan, bool $aturUlangSandi, bool $ulangiGagal = false, ?string $filterProfil = null): array
    {
        return match ($tahap) {
            'akun' => $this->akun($jumlah, $aturUlangSandi),
            'alat' => $this->alat($jumlah, $potongan),
            'sesi' => $this->sesi($jumlah, $potongan),
            'alur' => $this->alur($potongan, $ulangiGagal, $filterProfil),
            default => throw new RuntimeException("Tahap tidak dikenal: {$tahap}"),
        };
    }

    /**
     * Laporan terakhir per profil tahap alur (keadaan DB sekarang + pesan percobaan
     * terakhir dari audit). Baca saja; tidak menjalankan ulang apa pun.
     *
     * @return array<string, mixed>
     */
    public function laporanAlur(Organization $org): array
    {
        return $this->alur->laporanTerakhir($org);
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
     * Tahap akun. Idempoten dan bertahap: satu panggilan berhenti di anggaran waktu
     * (`simulasi.batas_detik`) dan mengembalikan `selesai=false`; panggil lagi sampai `selesai`.
     * Sebelumnya semua dikerjakan dalam satu transaksi dengan ratusan query kecil ke database
     * jarak jauh, dan menabrak batas 30 detik PHP (rollback → tidak ada akun sama sekali).
     *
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

        // Akun baru pada panggilan lanjutan memakai hash bersama yang sudah ada, jadi
        // satu sandi tetap berlaku untuk semua akun simulasi.
        $hashBaru = $hash
            ?? DB::table('users')->where('organization_id', $org->id)->value('password')
            ?? Hash::make(Str::password(32));

        $sekarang = now();
        $batas = microtime(true) + (float) config('simulasi.batas_detik', 12);

        // Rencana lengkap diketahui di muka: satu pemeriksaan bentrok email lintas organisasi.
        $rencana = $this->rencanaAkun($jumlah);
        $bentrok = DB::table('users')->whereIn('email', array_column($rencana, 'email'))
            ->where('organization_id', '!=', $org->id)->value('email');

        if ($bentrok !== null) {
            throw new RuntimeException("Email simulasi {$bentrok} dipakai akun di luar organisasi SIMULASI; berhenti.");
        }

        // Hidupkan lagi akun yang dimatikan `bersihkan` (satu query), dan pasang sandi baru bila diminta.
        DB::table('users')->where('organization_id', $org->id)->where('status', '!=', User::STATUS_AKTIF)
            ->update(['status' => User::STATUS_AKTIF, 'updated_at' => $sekarang]);

        if ($hash !== null) {
            DB::table('users')->where('organization_id', $org->id)->update(['password' => $hash, 'updated_at' => $sekarang]);
        }

        $ada = DB::table('users')->where('organization_id', $org->id)->pluck('id', 'email')->all();
        $idPegawai = array_flip(DB::table('users')->where('employee_id', 'like', Simulasi::AWALAN.'%')->pluck('employee_id')->all());
        $selesai = ! $this->habisAnggaran($batas) && $this->pastikanReferensi($org->id, $sekarang, $batas);
        $dibuat = 0;

        if ($selesai) {
            $pt = DB::table('customers')->where('organization_id', $org->id)->pluck('id', 'nama')->all();
            $anggota = [];

            foreach (DB::table('customer_members')->where('organization_id', $org->id)->get(['customer_id', 'user_id']) as $m) {
                $anggota[$m->customer_id.':'.$m->user_id] = true;
            }

            foreach ($rencana as $r) {
                if ($this->habisAnggaran($batas)) {
                    $selesai = false;
                    break;
                }

                if ($r['pt'] !== null && ! isset($pt[$r['pt']['nama']])) {
                    $pt[$r['pt']['nama']] = DB::table('customers')->insertGetId([
                        'organization_id' => $org->id,
                        'nama' => $r['pt']['nama'],
                        'nama_normal' => Str::lower($r['pt']['nama']),
                        'alamat' => $r['pt']['alamat'],
                        'email' => $r['pt']['email'],
                        'sumber' => 'admin',
                        'created_at' => $sekarang,
                        'updated_at' => $sekarang,
                    ]);
                }

                if (! isset($ada[$r['email']])) {
                    $employeeId = $r['employee_id'];

                    if ($employeeId !== null && isset($idPegawai[$employeeId])) {
                        $employeeId = null;
                    }

                    $ada[$r['email']] = DB::table('users')->insertGetId([
                        'organization_id' => $org->id,
                        'name' => $r['nama'],
                        'email' => $r['email'],
                        'email_verified_at' => $sekarang,
                        'password' => $hashBaru,
                        'role' => $r['role'],
                        'status' => User::STATUS_AKTIF,
                        'employee_id' => $employeeId,
                        'department' => $r['role'] === User::ROLE_PELANGGAN ? null : 'Simulasi',
                        'created_at' => $sekarang,
                        'updated_at' => $sekarang,
                    ]);
                    $dibuat++;
                }

                if ($r['pt'] !== null) {
                    $kunci = $pt[$r['pt']['nama']].':'.$ada[$r['email']];

                    if (! isset($anggota[$kunci])) {
                        DB::table('customer_members')->insert([
                            'organization_id' => $org->id,
                            'customer_id' => $pt[$r['pt']['nama']],
                            'user_id' => $ada[$r['email']],
                            'peran' => $r['pt']['peran'],
                            'status' => CustomerMember::STATUS_AKTIF,
                            'created_at' => $sekarang,
                            'updated_at' => $sekarang,
                        ]);
                        $anggota[$kunci] = true;
                    }
                }
            }
        }

        $this->catat($org->id, 'siapkan:akun', ['akun_baru' => $dibuat, 'sandi_diatur' => $hash !== null, 'selesai' => $selesai]);

        return [
            'tahap' => 'akun',
            'selesai' => $selesai,
            'akun_baru' => $dibuat,
            // Sandi SATU untuk semua akun simulasi, hanya dikembalikan saat
            // dibuat/diatur ulang (panggilan pertama). Tidak disimpan selain hash-nya.
            'sandi' => $sandi,
            'catatan' => $sandi === null
                ? 'Sandi tidak dikirim ulang. Pakai atur_ulang_sandi=1 untuk sandi baru.'
                : 'Simpan sandi ini sekarang. Tidak akan ditampilkan lagi.',
            'akun' => $this->ringkasanAkun($org->id),
        ];
    }

    private function habisAnggaran(float $batas): bool
    {
        return microtime(true) >= $batas;
    }

    /**
     * Daftar akun yang harus ada, berurutan: peran lab dulu, lalu pelanggan per PT.
     *
     * @param  array<string, int>  $jumlah
     * @return list<array{email: string, nama: string, role: string, employee_id: ?string, pt: ?array{nama: string, alamat: string, email: string, peran: string}}>
     */
    private function rencanaAkun(array $jumlah): array
    {
        $rencana = [];

        foreach ([
            User::ROLE_SUPER_ADMIN => ['sa', $jumlah['super_admin']],
            User::ROLE_ADMIN => ['admin', $jumlah['admin']],
            User::ROLE_TEKNISI => ['teknisi', $jumlah['teknisi']],
        ] as $role => [$awal, $n]) {
            for ($i = 1; $i <= $n; $i++) {
                $nomor = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
                $rencana[] = [
                    'email' => "{$awal}{$nomor}@".Simulasi::DOMAIN,
                    'nama' => Simulasi::AWALAN.ucfirst($awal)." {$nomor}",
                    'role' => $role,
                    'employee_id' => Simulasi::AWALAN.strtoupper($awal).$nomor,
                    'pt' => null,
                ];
            }
        }

        // Persona demo bernama (keputusan pemilik 12 Des 2026): satu akun pelanggan
        // dengan nama yang pemilik kenali, supaya ia bisa login dan melihat alur utuh
        // Pelanggan -> sertifikat. Tetap BERTANDA simulasi: organisasi SIMULASI, email
        // @simulasi.invalid, dibersihkan `bersihkan` bersama baris simulasi lain.
        $rencana[] = [
            'email' => 'zainul.arkaan@'.Simulasi::DOMAIN,
            'nama' => Simulasi::AWALAN.'Zainul Arkaan',
            'role' => User::ROLE_PELANGGAN,
            'employee_id' => null,
            'pt' => [
                'nama' => Simulasi::AWALAN.'PT Karya Logam',
                'alamat' => 'Jl. Simulasi No. 1',
                'email' => 'karya.logam@'.Simulasi::DOMAIN,
                'peran' => CustomerMember::PERAN_PIC_UTAMA,
            ],
        ];

        for ($c = 1; $c <= $jumlah['pelanggan']; $c++) {
            $nomor = str_pad((string) $c, 3, '0', STR_PAD_LEFT);
            // 1–2 akun pelanggan per PT (PT ganjil dapat dua).
            $anggota = $c % 2 === 1 ? 2 : 1;

            for ($a = 1; $a <= $anggota; $a++) {
                $rencana[] = [
                    'email' => "pelanggan{$nomor}-{$a}@".Simulasi::DOMAIN,
                    'nama' => Simulasi::AWALAN."Pelanggan {$nomor}-{$a}",
                    'role' => User::ROLE_PELANGGAN,
                    'employee_id' => null,
                    'pt' => [
                        'nama' => Simulasi::AWALAN."PT Pelanggan {$nomor}",
                        'alamat' => 'Jl. Simulasi No. '.$c,
                        'email' => "pt{$nomor}@".Simulasi::DOMAIN,
                        'peran' => $a === 1 ? CustomerMember::PERAN_PIC_UTAMA : 'staf',
                    ],
                ];
            }
        }

        return $rencana;
    }

    /**
     * Kategori per profil + kategori generik + satu standar acuan (gauge block).
     * Mengembalikan false bila anggaran waktu habis sebelum semuanya ada.
     */
    private function pastikanReferensi(int $orgId, mixed $sekarang, float $batas): bool
    {
        $kategori = [self::KATEGORI_GENERIK => 'SIM-Panjang'];

        foreach ($this->registry->semua() as $profil) {
            $kategori['sim-'.$profil->kode()] = Simulasi::AWALAN.$profil->namaAlatKemampuan();
        }

        $ada = array_flip(DB::table('equipment_categories')->where('organization_id', $orgId)->pluck('kode')->all());
        $baru = [];

        foreach ($kategori as $kode => $nama) {
            if (! isset($ada[$kode])) {
                $baru[] = [
                    'organization_id' => $orgId,
                    'kode' => $kode,
                    'nama' => $nama,
                    'created_at' => $sekarang,
                    'updated_at' => $sekarang,
                ];
            }
        }

        // Satu INSERT untuk semua kategori yang belum ada.
        if ($baru !== []) {
            DB::table('equipment_categories')->insert($baru);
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

        return ! $this->habisAnggaran($batas);
    }

    /**
     * @param  array<string, int>  $jumlah
     * @return array<string, mixed>
     */
    private function alat(array $jumlah, int $potongan): array
    {
        $org = $this->wajibAdaAkun();
        $target = $jumlah['alat'];
        $acuan = $this->pastikanAcuan($org);
        $sudah = DB::table('equipments')->where('organization_id', $org->id)->count();

        if ($sudah >= $target) {
            return ['tahap' => 'alat', 'selesai' => true, 'alat' => $sudah, 'target' => $target, 'acuan' => $acuan];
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

        return ['tahap' => 'alat', 'selesai' => $total >= $target, 'alat_baru' => count($baris), 'alat' => $total, 'target' => $target, 'acuan' => $acuan];
    }

    /**
     * Data acuan versi 1 untuk organisasi SIMULASI (isi sama dengan `database/data/*.json`),
     * supaya suntingan Studio — termasuk "kembalikan ke setelan awal" — bisa diuji di sini
     * tanpa menyentuh lab sungguhan. Memakai `acuan:impor-awal --organisasi=<id>` (idempoten,
     * tidak pernah menimpa); perintah TANPA `--organisasi` tetap mengecualikan SIMULASI.
     * Log paket acuan yang tertinggal bersifat append-only; pemilik menerimanya (sama seperti
     * `audit_logs`). Cek murah dulu supaya panggilan `alat` berikutnya tidak mengulang impor.
     *
     * @return array{paket: int, dibuat: bool, galat: bool}
     */
    private function pastikanAcuan(Organization $org): array
    {
        $butuh = count($this->registry->paketAcuan());
        $ada = PaketAcuanVersi::query()
            ->where('organization_id', $org->id)
            ->where('jenis', PaketAcuanVersi::JENIS_DATA)
            ->where('nomor_versi', 1)
            ->count();

        if ($ada >= $butuh) {
            return ['paket' => $ada, 'dibuat' => false, 'galat' => false];
        }

        // Impor semua paket sekali per organisasi; jangan sampai terpotong batas web 30 s.
        if (! app()->runningInConsole()) {
            @set_time_limit(180);
        }

        $kode = Artisan::call('acuan:impor-awal', ['--organisasi' => (string) $org->id]);
        $sesudah = PaketAcuanVersi::query()
            ->where('organization_id', $org->id)
            ->where('jenis', PaketAcuanVersi::JENIS_DATA)
            ->where('nomor_versi', 1)
            ->count();

        $this->catat($org->id, 'siapkan:acuan', ['paket_baru' => $sesudah - $ada, 'total' => $sesudah, 'kode_keluar' => $kode]);

        return ['paket' => $sesudah, 'dibuat' => $sesudah > $ada, 'galat' => $kode !== 0];
    }

    /**
     * Tahap `alur`: satu sesi per profil alat dari lembar kerja sampai PDF sertifikat, di
     * organisasi SIMULASI. Pengisi = teknisi simulasi, penyetuju = admin simulasi (akun
     * berbeda — pemisahan wewenang). Standar & thermohygro dicari menurut nama; organisasi
     * SIMULASI hanya punya satu standar palsu, jadi profil yang butuh standar lain berhenti
     * di langkah `isi` dengan pesan yang menyebut namanya (itu hasil uji, bukan kegagalan tahap).
     *
     * @return array<string, mixed>
     */
    private function alur(int $potongan, bool $ulangiGagal = false, ?string $filterProfil = null): array
    {
        $org = $this->wajibAdaAkun();
        $aktif = fn (string $role) => User::query()->where('organization_id', $org->id)->where('role', $role)
            ->where('status', User::STATUS_AKTIF)->orderBy('id')->first();
        $teknisi = $aktif(User::ROLE_TEKNISI);
        $admin = $aktif(User::ROLE_ADMIN);

        if ($teknisi === null || $admin === null) {
            throw new RuntimeException('Akun teknisi/admin simulasi belum ada; jalankan tahap akun dulu.');
        }

        $hasil = $this->alur->jalankan($org, $teknisi, $admin, [
            'potongan' => $potongan,
            'awalan_nomor' => 'SIM',
            'ulangi_gagal' => $ulangiGagal,
            'profil' => $filterProfil,
        ], $teknisi);

        $this->catat($org->id, 'siapkan:alur', ['diproses' => $hasil['diproses'], 'sisa' => $hasil['sisa']]);

        return $hasil;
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

        // Satu query untuk semua sesi yang sudah ada. Sebelumnya satu query per sesi per panggilan:
        // di DB jauh, anggaran waktu habis untuk memindai sesi lama dan tidak ada sesi baru lahir.
        $sudahAda = CalibrationSession::withTrashed()
            ->where('organization_id', $org->id)
            ->where('client_request_id', 'like', $this->awalanUuid($org->id).'%')
            ->get(['id', 'status', 'client_request_id'])
            ->keyBy('client_request_id');
        $jumlahSertifikat = DB::table('certificates')->where('organization_id', $org->id)->count();

        for ($s = 1; $s <= $target && $dibuat < $potongan && microtime(true) < $batas; $s++) {
            $kunci = $this->uuidSesi($org->id, $s);
            $bagian = $s % 20;
            $ada = $sudahAda->get($kunci);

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
                || $jumlahSertifikat >= self::MAKS_DISETUJUI) {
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
                $jumlahSertifikat++;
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
