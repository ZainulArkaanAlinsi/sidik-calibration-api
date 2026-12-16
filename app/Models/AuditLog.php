<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris jejak perubahan data (Keputusan 4).
 *
 * **Baris audit itu tulis-sekali.** Update & delete ditolak di level model, bukan
 * cuma "nggak disediain endpoint-nya": riwayat yang bisa diubah berhenti jadi
 * bukti, dan yang paling mungkin ngubahnya justru orang yang mau nutupin sesuatu.
 * Kalau ada kode yang nyoba, dia dapat exception — bukan diam-diam berhasil.
 *
 * @mixin IdeHelperAuditLog
 */
#[Fillable([
    'organization_id', 'entity_type', 'entity_id', 'action',
    'old_data', 'new_data', 'changed_by', 'note',
])]
class AuditLog extends Model
{
    public const ACTION_DIBIKIN = 'dibikin';

    public const ACTION_DIUBAH = 'diubah';

    public const ACTION_DIHAPUS = 'dihapus';

    public const ACTION_DIPULIHKAN = 'dipulihkan';

    /**
     * Aksi paket CRUD 18 Nov 2026. Kolom `action` itu `string(20)` (migrasi
     * `2026_07_27_100000`): keempatnya sengaja pendek, dan
     * `BatasPanjangAuditCrudTest` memeriksa panjangnya terhadap angka di
     * migrasi, bukan terhadap ingatan.
     *
     * - `diarsipkan`: draf lembar kerja diarsipkan (`new_data.alasan`, `note`).
     * - `dinonaktifkan` / `diaktifkan`: kategori alat.
     * - `dibatalkan`: penugasan dibatalkan (`new_data.alasan`, `note`).
     *
     * Pemulihan draf memakai `ACTION_DIPULIHKAN` yang sudah ada.
     */
    public const ACTION_DIARSIPKAN = 'diarsipkan';

    public const ACTION_DINONAKTIFKAN = 'dinonaktifkan';

    public const ACTION_DIAKTIFKAN = 'diaktifkan';

    public const ACTION_DIBATALKAN = 'dibatalkan';

    /**
     * Penugasan ditutup / dibuka lagi (QA ronde 2-B). Panjangnya (12 dan 11
     * karakter) dijaga `BatasPanjangAuditCrudTest` terhadap `audit_logs.action`.
     *
     * - `diselesaikan`: penugasan `aktif` → `selesai` (`new_data.persen_tuntas`, `note`).
     * - `dibuka_lagi`: penugasan `selesai` → `aktif` (`new_data.alasan`, `note`).
     */
    public const ACTION_DISELESAIKAN = 'diselesaikan';

    public const ACTION_DIBUKA_LAGI = 'dibuka_lagi';

    /**
     * Membaca — satu-satunya aksi di sini yang TIDAK mengubah apa pun.
     *
     * Dipakai `App\Support\JejakLintasOrganisasi` buat akses super admin yang
     * menembus `organization_id`. Pembacaan biasa nggak dicatat dan jangan
     * dibikin dicatat: yang bikin baris ini layak disimpan justru karena dia
     * melewati batas kerahasiaan antar pelanggan (ISO/IEC 17025 klausul 4.2),
     * bukan karena ada orang membuka layar.
     */
    public const ACTION_DIBACA = 'dibaca';

    /**
     * Percobaan membuka baris milik lab lain — ditolak 404.
     *
     * Bukan perubahan data: `new_data` memuat konteks request (method, path,
     * role, ip). Dicatat di riwayat lab PEMANGGIL, bukan lab pemilik data —
     * lihat `PenjagaOrganisasi::catat()`. 16 karakter: kolom `action` itu
     * `string(20)`, dan `akses_lintas_organisasi` (23) terpotong diam-diam di
     * MySQL sampai filter riwayat berhenti cocok.
     */
    public const ACTION_AKSES_LINTAS_LAB = 'akses_lintas_lab';

    /**
     * PDF sertifikat diunduh pemiliknya dari aplikasi pelanggan. `new_data`
     * memuat `customer_id`; `changed_by` = akun pelanggan yang mengunduh.
     * Menjawab "sertifikatnya sudah sampai belum?" tanpa menyisir log email.
     * 17 karakter — muat di `string(20)`.
     */
    public const ACTION_DIUNDUH_PELANGGAN = 'diunduh_pelanggan';

    /**
     * Berkas Excel asli master diunduh dari Studio (`GET /studio/workbook/{id}/berkas`).
     * `new_data`: sha256, ukuran, perlu_sandi — tanpa isi berkas. 14 karakter.
     */
    public const ACTION_BERKAS_DIUNDUH = 'berkas_diunduh';

    /**
     * Menu "Master Excel" Studio dibuka sesudah sandi akun pelakunya terverifikasi
     * (`POST /studio/kunci-master-excel`). Tanpa sandi apa pun di `new_data`. 19 karakter.
     */
    public const ACTION_MASTER_EXCEL_DIBUKA = 'master_excel_dibuka';

    /**
     * Kode undangan DITUKAR di akun pelanggan yang SUDAH ada (12 Nov 2026).
     *
     * Entitasnya `users` (akun yang kena), `changed_by` = akun itu sendiri
     * (sandinya terbukti), `old_data`/`new_data` memuat jumlah perusahaan
     * aktifnya sebelum/sesudah. Tidak menyimpan sandi atau kode. 16 karakter
     * — muat di `string(20)`.
     */
    public const ACTION_UNDANGAN_DITUKAR = 'undangan_ditukar';

    /**
     * Penukaran undangan di akun pelanggan yang sudah ada DITOLAK setelah
     * kodenya sah: sandi salah, organisasi beda, atau akun tidak aktif.
     * `new_data.alasan` menyebut yang mana; `changed_by` kosong karena
     * pelakunya tidak terbukti siapa pun. Kegagalan kode TIDAK dicatat di
     * sini — itu bukan urusan akun mana pun. 16 karakter.
     */
    public const ACTION_UNDANGAN_DITOLAK = 'undangan_ditolak';

    /**
     * Anggota perusahaan pelanggan DICABUT oleh admin lab / super admin (18 Nov
     * 2026). Entitasnya `customer_members`; `changed_by` = akun lab yang
     * menekan (tidak pernah menyamar), `new_data` memuat `peran_pelaku` dan
     * `alasan`. Baris `diubah` otomatis dari `Diaudit` tetap ada — baris ini
     * menambahkan yang tidak bisa diturunkan dari diff kolom: siapa dengan
     * peran apa, dan KENAPA. 15 karakter — muat di `string(20)`.
     */
    public const ACTION_ANGGOTA_DICABUT = 'anggota_dicabut';

    /**
     * Alat (beserta sertifikat yang menempel lewat alat itu) dipindahkan antar PT
     * pelanggan oleh admin lab / super admin (18 Nov 2026). Entitasnya `customers`
     * = PT ASAL; `new_data` memuat PT asal & tujuan, id alat, jumlah sertifikat,
     * `peran_pelaku`, `alasan`. Baris `diubah` otomatis per alat (`customer_id`
     * lama → baru) tetap ditulis `Diaudit`. 16 karakter — muat di `string(20)`.
     */
    public const ACTION_ALAT_DIPINDAH_PT = 'alat_dipindah_pt';

    /**
     * Akun internal lab dinonaktifkan / diaktifkan kembali oleh super admin
     * (18 Nov 2026). Entitasnya `users`; isi seperti [ACTION_ANGGOTA_DICABUT].
     * 18 dan 15 karakter — muat di `string(20)`.
     */
    public const ACTION_AKUN_DINONAKTIFKAN = 'akun_dinonaktifkan';

    public const ACTION_AKUN_DIAKTIFKAN = 'akun_diaktifkan';

    /**
     * Akun mandiri (keputusan pemilik 5 Des 2026): lahir lewat `POST /daftar` (lab) atau
     * `POST /pelanggan/v1/masuk/google` (pelanggan), lalu disetujui/ditolak lewat
     * `/akun-menunggu`. Entitasnya `users`; `new_data` memuat `jalur`, `role`, dan
     * (saat diputus) `customer_id`/`alasan`/`peran_pelaku`. 16, 14, dan 12 karakter —
     * muat di `string(20)`.
     */
    public const ACTION_AKUN_DIDAFTARKAN = 'akun_didaftarkan';

    public const ACTION_AKUN_DISETUJUI = 'akun_disetujui';

    public const ACTION_AKUN_DITOLAK = 'akun_ditolak';

    /**
     * Percobaan menyetujui/menerbitkan sertifikat DITOLAK karena jenis alatnya
     * ditahan menunggu keputusan Technical Manager (`PenahananProfil`). Entitasnya
     * sesi; `new_data` memuat `pintu` (approve_api / approve_panel / job_terbit),
     * `profil`, `rujukan_tm`, `alasan`. Status sesi tidak berubah, jadi baris
     * `diubah` otomatis tidak ada. 18 karakter — muat di `string(20)`.
     */
    public const ACTION_PENERBITAN_DITAHAN = 'penerbitan_ditahan';

    /**
     * Super admin mematikan / menyalakan satu fitur opsional lewat
     * `PUT /organization/fitur` (paket OPS-KODE butir 3). Entitasnya
     * `organizations`; `old_data`/`new_data` memuat daftar `fitur_nonaktif`
     * lama dan baru, dan `new_data` juga `fitur`, `peran_pelaku`, `alasan`.
     * 15 dan 16 karakter — muat di `string(20)`.
     */
    public const ACTION_FITUR_DIMATIKAN = 'fitur_dimatikan';

    public const ACTION_FITUR_DINYALAKAN = 'fitur_dinyalakan';

    /**
     * Perubahan dari Sidik Studio: setelan seluruh-server / teks notifikasi
     * (`setelan_diubah`, 15 karakter) dan versi rumus kalibrasi (`rumus_diubah`, 12).
     * `new_data` memuat `bagian`, `alasan`, `peran_pelaku`; `old_data` nilai sebelumnya.
     * Muat di `string(20)`.
     */
    public const ACTION_SETELAN_DIUBAH = 'setelan_diubah';

    public const ACTION_RUMUS_DIUBAH = 'rumus_diubah';

    /**
     * OCR awan (Google Vision) dihentikan untuk SATU lembar karena kegagalan Google berulang
     * (`POST /ocr/halaman`, batas `GOOGLE_VISION_MAKS_GAGAL_PER_SESI`). Entitasnya
     * `ocr_cloud_sesi`; `entity_id` = id sesi kerja; `new_data` memuat `batas` dan `sebab`
     * (kalimat tetap atau status HTTP + kode status Google beserta jumlahnya, tanpa pesan
     * Google). Sinyal bagi admin bahwa konfigurasi (kredensial, izin API Vision, jaringan
     * server) kemungkinan salah. 14 karakter, muat di `string(20)`. Tidak masuk `actions()`
     * (penyaring CRUD), seperti aksi khusus lainnya.
     */
    public const ACTION_OCR_DIHENTIKAN = 'ocr_dihentikan';

    /**
     * Awalan `note` baris koreksi pembacaan oleh admin (`catatKoreksiPembacaan`).
     *
     * Satu konstanta, dua pemakai: yang MENULIS jejak koreksi, dan
     * `PemisahanWewenang` yang MEMBACANYA untuk mengenali admin yang ikut
     * mengubah angka sesi. Kalau kalimatnya diubah di satu tempat saja,
     * pencocokannya berhenti diam-diam dan penyunting lolos menyetujui.
     */
    public const CATATAN_KOREKSI_PEMBACAAN = 'Koreksi pembacaan oleh Master Data: ';

    /**
     * Panjang kolom `note` (`string(500)`) dalam KARAKTER. MySQL menegakkannya
     * (SQLite tidak — di situlah galat 22001 "Data too long" lolos dari tes
     * lokal), dan `utf8mb4` menghitung karakter, bukan byte.
     */
    public const NOTE_MAKS = 500;

    /**
     * Rapikan teks catatan supaya SELALU muat di kolom `note`.
     *
     * Dipakai tempat yang menyusun `note` dari isian pengguna (alasan sampai 500
     * karakter + awalan, nama PT sampai 255): yang terlalu panjang dipotong dan
     * ditutup "…". Pemotongnya `mb_substr` (karakter, bukan byte) supaya huruf
     * bertanda atau emoji tidak terbelah di tengah. Teks LENGKAP tetap ada di
     * `new_data` (kolom JSON) — jadi ringkasan di sini tidak menghilangkan bukti.
     */
    public static function catatan(string $teks): string
    {
        if (mb_strlen($teks) <= self::NOTE_MAKS) {
            return $teks;
        }

        return mb_substr($teks, 0, self::NOTE_MAKS - 1).'…';
    }

    /** @return list<string> */
    public static function actions(): array
    {
        return [
            self::ACTION_DIBIKIN,
            self::ACTION_DIUBAH,
            self::ACTION_DIHAPUS,
            self::ACTION_DIPULIHKAN,
            self::ACTION_DIARSIPKAN,
            self::ACTION_DINONAKTIFKAN,
            self::ACTION_DIAKTIFKAN,
            self::ACTION_DIBATALKAN,
            self::ACTION_DISELESAIKAN,
            self::ACTION_DIBUKA_LAGI,
        ];
    }

    /** Nggak ada `updated_at` — barisnya nggak pernah diubah. */
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'old_data' => 'array',
            'new_data' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new \RuntimeException(
                'Baris audit nggak boleh diubah. Riwayat yang bisa diedit berhenti jadi bukti.',
            );
        });

        static::deleting(function (): never {
            throw new \RuntimeException(
                'Baris audit nggak boleh dihapus. Kalau perlu dibatasi umurnya, itu urusan '
                .'kebijakan retensi terjadwal, bukan tombol hapus.',
            );
        });
    }

    /** @return BelongsTo<User, $this> */
    public function pelaku(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
