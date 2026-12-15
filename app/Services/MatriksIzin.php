<?php

namespace App\Services;

use App\Http\Middleware\EnsureUserHasRole;
use App\Models\User;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/**
 * Matriks izin per role (fase-2 §1) — sumbernya RUTE, bukan daftar tulis tangan.
 *
 * Yang diminta mobile: satu daftar resmi "endpoint × role × boleh/nggak", supaya
 * tombol yang bakal ditolak bisa disembunyiin, bukan dipajang lalu kena `403`.
 * Yang jadi masalah sebelumnya: aturannya ditebak dari `403` yang kejadian di
 * lapangan, dan di mobile di-hardcode (`role.bisaInput`) — tiap backend ganti
 * aturan, mobile ikut basi diam-diam.
 *
 * Makanya kelas ini **nggak nyimpen boolean sama sekali**. Yang disimpen cuma
 * PEMETAAN nama izin → (method, uri). Boleh/nggaknya dibaca langsung dari
 * middleware `role:` di rute yang beneran terdaftar. Jadi begitu ada yang
 * mindahin rute masuk/keluar blok `role:admin`, jawaban endpoint ini ikut
 * berubah di request berikutnya — nggak ada yang perlu diinget buat diupdate.
 *
 * Kalau rute yang dipetakan ilang atau ganti path, `MeIzinTest` gagal. Itu
 * sengaja: lebih baik test merah daripada endpoint yang bilang "boleh" buat
 * sesuatu yang udah nggak ada.
 */
class MatriksIzin
{
    /**
     * Nama izin → rute yang jadi penentunya.
     *
     * Nama izinnya buat konsumsi UI, jadi dijaga STABIL — jangan diganti-ganti,
     * mobile nyimpen ini di kode. Yang boleh berubah bebas itu rutenya.
     *
     * Satu izin = satu rute yang paling mewakili aksinya di layar. Nggak semua
     * rute dipetakan: `PUT`/`DELETE` yang izinnya selalu sama dengan `POST`-nya
     * digabung jadi satu nama `*.kelola`, biar mobile nggak perlu ngecek lima
     * kunci buat nyalain satu tombol.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const PETA = [
        // --- alat
        'alat.lihat' => ['GET', 'api/equipments'],
        'alat.tambah' => ['POST', 'api/equipments'],
        'alat.ubah' => ['PUT', 'api/equipments/{equipment}'],
        'alat.ubah-jatuh-tempo' => ['POST', 'api/equipments/{equipment}/jatuh-tempo'],
        'alat.hapus' => ['DELETE', 'api/equipments/{equipment}'],

        // --- kalibrasi
        'kalibrasi.lihat' => ['GET', 'api/calibrations'],
        'kalibrasi.buat' => ['POST', 'api/calibrations'],
        'kalibrasi.ubah' => ['PUT', 'api/calibrations/{calibration}'],
        'kalibrasi.hitung-preview' => ['POST', 'api/calibrations/preview'],
        'kalibrasi.pindai-foto' => ['POST', 'api/raw-measurements/extract-from-photo'],
        'kalibrasi.verifikasi-pindai' => ['POST', 'api/calibrations/{calibration}/measurements/verify'],
        'kalibrasi.periksa' => ['GET', 'api/calibrations/{calibration}/validasi'],
        'kalibrasi.lembar-perhitungan' => ['GET', 'api/calibrations/{calibration}/perhitungan'],
        'kalibrasi.setujui' => ['POST', 'api/calibrations/{calibration}/approve'],

        // --- pelacakan & penugasan
        'sertifikat.telusuri' => ['GET', 'api/sertifikat/telusuri'],
        'pelacakan.lihat' => ['GET', 'api/pelacakan'],
        'pelacakan.serah-terima' => ['POST', 'api/pelacakan/item/{orderItem}/tahap-fisik'],
        'penugasan.lihat' => ['GET', 'api/penugasan'],
        'penugasan.buat' => ['POST', 'api/penugasan'],
        'penugasan.lapor-progres' => ['PATCH', 'api/penugasan/item/{penugasanItem}'],
        // Paket CRUD 18 Nov 2026 (docs/perintah-frontend-crud-lengkap.md §1).
        'penugasan.ubah' => ['PUT', 'api/penugasan/{penugasan}'],
        'penugasan.batalkan' => ['POST', 'api/penugasan/{penugasan}/batalkan'],
        // QA ronde 2-B (R2-2): tutup penugasan yang tuntas (admin & super admin)
        // dan buka lagi yang selesai (SUPER ADMIN saja, grup `role:super_admin`).
        'penugasan.selesaikan' => ['POST', 'api/penugasan/{penugasan}/selesaikan'],
        'penugasan.buka-lagi' => ['POST', 'api/penugasan/{penugasan}/buka-lagi'],
        'kalibrasi.arsipkan' => ['POST', 'api/calibrations/{calibration}/arsipkan'],
        'kalibrasi.pulihkan' => ['POST', 'api/calibrations/{calibration}/pulihkan'],
        'kalibrasi.ubah-field-admin' => ['PATCH', 'api/calibrations/{calibration}/admin'],
        'kalibrasi.bandingkan' => ['GET', 'api/calibrations/{calibration}/bandingkan'],

        // --- sertifikat
        'sertifikat.lihat' => ['GET', 'api/certificates'],
        'sertifikat.unduh' => ['GET', 'api/certificates/{certificate}/download'],
        'sertifikat.rekap-excel' => ['GET', 'api/certificates/export/excel'],
        'sertifikat.terbitkan-ulang' => ['POST', 'api/certificates/{certificate}/retry'],
        'sertifikat.tarik' => ['POST', 'api/certificates/{certificate}/tarik'],
        'sertifikat.kirim' => ['POST', 'api/certificates/{certificate}/kirim-email'],

        // --- laporan
        'laporan.lihat' => ['GET', 'api/laporan/kalibrasi'],
        'laporan.export' => ['GET', 'api/laporan/kalibrasi/export'],

        // --- arsip / Folder Manager
        'arsip.lihat' => ['GET', 'api/arsip/perusahaan'],
        'arsip.folder.kelola' => ['POST', 'api/arsip/folders'],
        'arsip.berkas.unduh' => ['GET', 'api/arsip/berkas/{folderFile}/unduh'],
        'arsip.berkas.kelola' => ['POST', 'api/arsip/berkas'],

        // --- master data
        'pelanggan.dropdown' => ['GET', 'api/customers/lookup'],
        'pelanggan.kelola' => ['POST', 'api/customers'],

        // --- modul pelanggan, sisi lab (M1-05)
        //
        // Dipetakan supaya app internal bisa menyembunyikan menu "Pengajuan
        // Akun" dari teknisi & viewer, bukan memajangnya lalu kena 403.
        // Alasannya sama dengan seluruh daftar ini: aturan yang di-hardcode di
        // mobile basi diam-diam tiap kali gerbang di server berubah.
        'pengajuan-akun.lihat' => ['GET', 'api/admin/pengajuan-akun'],
        'pengajuan-akun.putuskan' => ['POST', 'api/admin/pengajuan-akun/{pengajuan}/setujui'],
        'anggota-pelanggan.undang' => ['POST', 'api/customers/{customer}/undangan'],
        'anggota-pelanggan.pic-admin' => ['PATCH', 'api/customers/{customer}/pic-admin'],
        // Layar "Anggota & Undangan" admin lab (18 Nov 2026): lihat daftar dan
        // cabut anggota. Admin DAN super admin; teknisi/viewer tidak.
        'anggota-pelanggan.lihat' => ['GET', 'api/customers/{customer}/anggota'],
        'anggota-pelanggan.cabut' => ['POST', 'api/customers/{customer}/anggota/{anggota}/nonaktifkan'],
        // Melacak alat satu pelanggan dari detail Pelanggan (admin & super admin),
        // dan riwayat sertifikat satu alat (SEMUA peran internal; teknisi dibatasi
        // ke sesinya sendiri di query, bukan di sini — lihat `LINGKUP_SENDIRI`).
        'pelanggan.alat-lihat' => ['GET', 'api/customers/{customer}/alat'],
        // Memindahkan alat (+ sertifikatnya) ke PT lain — admin & super admin.
        'pelanggan.pindah-alat' => ['POST', 'api/customers/{customer}/pindahkan-alat'],
        'alat.riwayat-sertifikat' => ['GET', 'api/equipments/{equipment}/sertifikat'],
        'standar.lihat' => ['GET', 'api/standards'],
        'standar.kelola' => ['POST', 'api/standards'],
        'ruangan.lihat' => ['GET', 'api/rooms'],
        'ruangan.kelola' => ['POST', 'api/rooms'],
        'metode.lihat' => ['GET', 'api/calibration-methods'],
        'metode.kelola' => ['POST', 'api/calibration-methods'],
        'kategori.lihat' => ['GET', 'api/categories'],
        // `*.kelola` = POST/PUT/DELETE/nonaktifkan/aktifkan sekaligus (semuanya
        // satu gerbang `role:admin`), paket CRUD 18 Nov 2026.
        'kategori.kelola' => ['POST', 'api/categories'],
        // Beda dari `*.kelola` master data lain yang admin-only: yang ini
        // TEKNISI juga boleh. Dipetakan biar tombol "+ nama alat baru" di layar
        // pilih-alat nggak perlu ditebak dari role yang di-hardcode di APK —
        // pelajaran yang sama kayak `role.bisaInput` dulu.
        'kategori.kemampuan.tambah' => ['POST', 'api/categories/{kode}/kemampuan'],
        'teknisi.kelola' => ['GET', 'api/technicians'],

        // --- data acuan (Studio Data Acuan, CR-48). Baca saja di P1; izin
        // tulis (`sunting`/`impor`/`ajukan`/`sahkan`, `bentuk-lembar.sunting`)
        // lahir bersama rutenya. Semua role lab boleh membuka — teknisi cuma
        // melihat versi `aktif`, dan itu disaring di `DataAcuanController`,
        // bukan di sini.
        'data-acuan.lihat' => ['GET', 'api/data-acuan/paket'],
        // Alur versi lapis 1 (T2.3, 22 Okt 2026): ajukan & simulasi = Master
        // Data + super admin; aktifkan ("sahkan" 02-SRS §4) = super admin saja. Pemisahan
        // wewenang (BR-08) diperiksa server per versi, bukan di peta ini.
        'data-acuan.ajukan' => ['POST', 'api/data-acuan/versi/{versi}/ajukan'],
        'data-acuan.simulasi' => ['POST', 'api/data-acuan/versi/{versi}/simulasi'],
        'data-acuan.aktifkan' => ['POST', 'api/data-acuan/versi/{versi}/aktifkan'],

        // --- organisasi & pengguna
        'organisasi.lihat' => ['GET', 'api/organization'],
        'organisasi.ubah' => ['PUT', 'api/organization'],
        // SUPER ADMIN saja (paket OPS-KODE): menetapkan fitur opsional yang
        // dimatikan tanpa deploy. Grup `role:super_admin` sendiri di rutenya.
        'fitur.atur' => ['PUT', 'api/organization/fitur'],
        'organisasi.logo' => ['POST', 'api/organization/logo'],
        'tanda-tangan.kelola' => ['POST', 'api/organization/tanda-tangan'],
        'pengguna.kelola' => ['GET', 'api/users'],
        'pengguna.setujui' => ['POST', 'api/users/{user}/approve'],
        // SUPER ADMIN saja (18 Nov 2026) — grup `role:super_admin` sendiri di
        // rutenya. `ubah-status` mewakili nonaktifkan DAN aktifkan: izinnya sama,
        // jadi satu kunci cukup (aturan "*.kelola" di atas).
        'pengguna.buat-admin' => ['POST', 'api/users'],
        'pengguna.ubah-status' => ['POST', 'api/users/{user}/nonaktifkan'],
        // Riwayat perubahan data (12 Nov 2026). Izin TERSENDIRI untuk
        // `GET /audit-logs*` (daftar + `/export`): sebelumnya aplikasi harus
        // menebaknya dari `pengguna.kelola` (sama-sama admin-only), dan tebakan
        // itu putus diam-diam begitu salah satu rutenya pindah blok. Siapa yang
        // boleh TIDAK berubah — dibaca dari `role:admin` di rutenya: admin dan
        // super_admin (aturan baca), bukan teknisi/viewer.
        'audit.lihat' => ['GET', 'api/audit-logs'],

        // --- lain-lain
        'impor.excel' => ['POST', 'api/imports/excel'],
        'pengingat.kirim' => ['POST', 'api/reminders/jatuh-tempo'],
        'dashboard.lihat' => ['GET', 'api/dashboard'],
        'notifikasi.lihat' => ['GET', 'api/notifications'],
    ];

    /**
     * Izin Sidik Studio (K-50-12) — SATU akun, hak penuh, jadi tidak dibaca dari
     * `role:` seperti `PETA`. Rute-rutenya di grup `studio` (bukan `role:`):
     * lab mana pun, termasuk super admin, mendapat 403 di sana, jadi izin ini
     * sengaja TIDAK ada di `PETA` (yang menjawab `/me/permissions` aplikasi lab).
     * `untukStudio()` hanya menyebut izin yang rutenya benar-benar terdaftar
     * DAN ber-gerbang `studio`; `MeIzinTest` mengunci kesesuaiannya.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const PETA_STUDIO = [
        'workbook.lihat' => ['GET', 'api/studio/workbook'],
        'workbook.hitung' => ['POST', 'api/studio/workbook/{workbook}/hitung'],
        'workbook.impor' => ['POST', 'api/studio/workbook/impor'],
        // Bukan rute: aturan di server (`ProteksiLembar::bolehMelewati`) — sel
        // terkunci di lembar terproteksi boleh disunting di simulasi /hitung.
        'workbook.sel-terkunci.sunting' => ['POST', 'api/studio/workbook/{workbook}/hitung'],
        // Layar Data Acuan di Studio: rute BACA lab yang membuka diri untuk token
        // `studio` lewat `aplikasi:internal,studio`.
        'data-acuan.lihat' => ['GET', 'api/data-acuan/paket'],
    ];

    /**
     * Bagian data yang dibatesin ke milik sendiri buat role tertentu.
     *
     * Ini BUKAN soal boleh/nggak — teknisi boleh buka `/calibrations`, cuma
     * isinya disaring ke pekerjaannya sendiri. Dipisah dari `boleh` karena kalau
     * digabung, mobile nggak bisa bedain "tombolnya disembunyiin" dari "layarnya
     * kebuka tapi datanya lebih sedikit".
     *
     * Nilainya nggak bisa diturunkan dari middleware (penyaringnya di controller),
     * jadi dikunci test yang beneran manggil endpoint-nya pakai dua akun teknisi.
     *
     * @var list<string>
     */
    public const LINGKUP_SENDIRI = ['kalibrasi', 'sertifikat', 'laporan', 'dashboard'];

    /**
     * @return array{role: string, boleh: list<string>, batasan: array<string, string>}
     */
    public function untuk(User $user): array
    {
        return [
            'role' => $user->role,
            'boleh' => $this->bolehUntuk($user->role),
            'batasan' => $this->batasanUntuk($user->role),
        ];
    }

    /**
     * Izin akun Studio (hak penuh). Akun yang memegang token `studio` sudah
     * lolos `PastikanAkunStudio`; di sini tinggal menyebut apa yang tersedia.
     *
     * @return array{role: string, boleh: list<string>, batasan: array<string, string>}
     */
    public function untukStudio(bool $penuh = true): array
    {
        $boleh = [];

        foreach (self::PETA_STUDIO as $izin => [$method, $uri]) {
            $rute = $this->cariRute($method, $uri);

            $mw = $rute?->gatherMiddleware() ?? [];

            $sah = in_array('studio:bersama', $mw, true)
                || ($penuh && (in_array('studio', $mw, true) || in_array('aplikasi:internal,studio', $mw, true)));

            if ($rute !== null && $sah) {
                $boleh[] = $izin;
            }
        }

        return ['role' => 'studio', 'boleh' => $boleh, 'batasan' => []];
    }

    /**
     * Izin yang berlaku buat satu role — dibaca dari middleware rutenya.
     *
     * @return list<string>
     */
    public function bolehUntuk(string $role): array
    {
        $boleh = [];

        foreach (self::PETA as $izin => [$method, $uri]) {
            $rute = $this->cariRute($method, $uri);

            // Rute yang nggak ketemu SENGAJA nggak dianggap "boleh". Kalau
            // dianggap boleh, peta yang basi bikin mobile nyalain tombol buat
            // endpoint yang udah nggak ada — kegagalan yang lebih membingungkan
            // daripada tombolnya ilang. `MeIzinTest` yang nangkep ini duluan.
            if (! $rute) {
                continue;
            }

            $roleYangBoleh = $this->roleYangBoleh($rute);

            // null = nggak ada middleware `role:` → semua role yang udah login.
            // Super admin jarang ditulis di `role:` — lolosnya dari aturan baca
            // (GET/HEAD) dan aturan tulis K-49-14 (rute admin/teknisi) di
            // `EnsureUserHasRole`. Aturan itu DIPANGGIL di sini, bukan ditiru:
            // salinan kedua bisa berbeda diam-diam, dan bedanya baru ketahuan
            // sebagai tombol yang nyala lalu ditolak 403 — persis kegagalan
            // yang kelas ini ada buat mencegahnya.
            if ($roleYangBoleh === null
                || in_array($role, $roleYangBoleh, true)
                || EnsureUserHasRole::lolosSuperAdmin($role, $method, $roleYangBoleh)
            ) {
                $boleh[] = $izin;
            }
        }

        return $boleh;
    }

    /**
     * @return array<string, string> `sendiri` = cuma datanya sendiri, `semua` = se-lab
     */
    public function batasanUntuk(string $role): array
    {
        $sendiri = $role === User::ROLE_TEKNISI;

        return array_combine(
            self::LINGKUP_SENDIRI,
            array_fill(0, count(self::LINGKUP_SENDIRI), $sendiri ? 'sendiri' : 'semua'),
        );
    }

    /** Rute yang dipetakan tapi nggak ada di router — dipakai test buat nangkep peta basi. */
    public function petaYangNgawur(): array
    {
        $ngawur = [];

        foreach (self::PETA as $izin => [$method, $uri]) {
            if (! $this->cariRute($method, $uri)) {
                $ngawur[$izin] = "{$method} {$uri}";
            }
        }

        return $ngawur;
    }

    private function cariRute(string $method, string $uri): ?Route
    {
        foreach (Router::getRoutes() as $rute) {
            if ($rute->uri() === $uri && in_array($method, $rute->methods(), true)) {
                return $rute;
            }
        }

        return null;
    }

    /**
     * Role yang dibolehin middleware `role:` di rute ini. `null` = nggak dibatesin.
     *
     * DIIRIS dari SEMUA `role:` yang nempel di rute, bukan diambil yang pertama
     * ketemu. Itu bukan kerapian — itu yang beneran terjadi waktu request jalan:
     * middleware ditumpuk, dan tiap gerbang harus lolos.
     *
     * Sejak grup luar `auth:sanctum` dipagari `role:admin,teknisi,viewer`
     * (M0-06), hampir tiap rute punya DUA `role:`. Yang pertama selalu gerbang
     * luar yang longgar itu. Kalau yang dipulangkan cuma yang pertama, endpoint
     * ini bakal bilang viewer boleh approve sertifikat — dan tombolnya nyala di
     * HP orang yang bakal ditolak 403 waktu menekannya.
     *
     * Persis kegagalan yang kelas ini ada buat mencegahnya: mobile berhenti
     * nebak aturan dari 403 yang kejadian di lapangan. Jawaban yang salah di
     * sini lebih buruk daripada nggak ada jawaban sama sekali.
     *
     * @return list<string>|null
     */
    private function roleYangBoleh(Route $rute): ?array
    {
        $hasil = null;

        foreach ($rute->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_starts_with($middleware, 'role:')) {
                continue;
            }

            $role = array_values(array_filter(explode(',', substr($middleware, 5))));

            $hasil = $hasil === null
                ? $role
                : array_values(array_intersect($hasil, $role));
        }

        return $hasil;
    }
}
