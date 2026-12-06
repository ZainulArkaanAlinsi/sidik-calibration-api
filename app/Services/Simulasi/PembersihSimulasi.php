<?php

namespace App\Services\Simulasi;

use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Support\Simulasi;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Menghapus data organisasi SIMULASI, urutan aman-FK (anak dulu).
 *
 * Batas yang mengikat:
 * - Setiap DELETE dibatasi `organization_id` organisasi simulasi yang
 *   terverifikasi (nama `SIMULASI` + penanda `settings`), atau id induk yang
 *   dikumpulkan dari organisasi itu. Tidak ada DELETE tanpa batas.
 * - `audit_logs` TIDAK disentuh (append-only, kontrak 5 Des 2026). Karena
 *   `audit_logs.organization_id` → `organizations` ber-`cascadeOnDelete`, baris
 *   `organizations` SIMULASI dan akun `users`-nya juga TIDAK dihapus: menghapus
 *   organisasi berarti menghapus log-nya lewat FK, dan menghapus akun mengubah
 *   `audit_logs.changed_by` jadi NULL. Akun dimatikan (`nonaktif`, sandi acak
 *   yang tidak diketahui siapa pun, token dicabut) — tidak bisa masuk lagi.
 * - Data acuan (paket acuan, formula, metode, workbook) milik organisasi
 *   simulasi tidak dihapus: sebagian append-only (trigger DB) dan tidak
 *   dibuat oleh simulasi.
 */
class PembersihSimulasi
{
    /**
     * @return array<string, mixed>
     */
    public function jalankan(bool $kosongan): array
    {
        $org = Simulasi::organisasi();

        if ($org === null) {
            return ['kosongan' => $kosongan, 'organisasi' => null, 'baris' => [], 'total' => 0];
        }

        $orgId = (int) $org->getKey();
        $langkah = $this->langkah($orgId);
        $hitung = [];

        foreach ($langkah as $nama => $query) {
            $hitung[$nama] = $query()->count();
        }

        $aktif = DB::table('users')->where('organization_id', $orgId)->where('status', User::STATUS_AKTIF)->count();
        $jobBerjalan = $this->jobSertifikatBerjalan($orgId);

        if ($kosongan) {
            return [
                'kosongan' => true,
                'organisasi' => $orgId,
                'job_sertifikat_berjalan' => $jobBerjalan,
                'baris' => $hitung,
                'total' => array_sum($hitung),
                'akun_dimatikan' => $aktif,
                'tidak_dihapus' => ['audit_logs', 'organizations (baris SIMULASI, dihapus lunak)', 'users (dimatikan)'],
            ];
        }

        // Job sertifikat simulasi yang sedang diproses / masih di antrean yang
        // dibaca worker: menghapus barisnya sekarang membuat job itu menulis ke
        // sertifikat yang hilang. Pemanggil diminta menunggu (409).
        if ($jobBerjalan > 0) {
            throw new SimulasiSibuk("Masih ada {$jobBerjalan} job sertifikat simulasi yang berjalan/antre di antrean worker. Tunggu lalu ulangi.");
        }

        $berkas = $this->berkas($orgId);
        $dihapus = [];

        DB::transaction(function () use ($langkah, $orgId, &$dihapus): void {
            foreach ($langkah as $nama => $query) {
                $dihapus[$nama] = $this->hapus($nama, $query);
            }

            DB::table('users')->where('organization_id', $orgId)->update([
                'status' => User::STATUS_NONAKTIF,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'updated_at' => now(),
            ]);
        });

        $berkasTerhapus = 0;

        foreach ($berkas as $path) {
            try {
                if (Storage::disk('arsip')->delete($path)) {
                    $berkasTerhapus++;
                }
            } catch (Throwable $e) {
                Log::warning('Berkas simulasi gagal dihapus.', ['galat' => $e->getMessage()]);
            }
        }

        // Organisasi dihapus LUNAK (hanya `deleted_at`): hapus keras akan ikut
        // menghapus `audit_logs`-nya lewat FK berantai. Hilang dari hitungan
        // organisasi aktif; `siapkan` memulihkannya.
        Organization::tanpaAudit(fn () => $org->delete());
        Simulasi::lupakan();

        AuditLog::query()->create([
            'organization_id' => $orgId,
            'entity_type' => 'simulasi',
            'entity_id' => $orgId,
            'action' => AuditLog::ACTION_DIHAPUS,
            'new_data' => ['baris' => $dihapus, 'berkas' => $berkasTerhapus, 'akun_dimatikan' => $aktif],
            'note' => 'bersihkan',
        ]);

        return [
            'kosongan' => false,
            'organisasi' => $orgId,
            'baris' => $dihapus,
            'total' => array_sum($dihapus),
            'akun_dimatikan' => $aktif,
            'berkas_dihapus' => $berkasTerhapus,
        ];
    }

    /**
     * Urutan hapus (anak → induk). Tiap entri closure yang memulangkan query
     * yang SUDAH dibatasi organisasi simulasi.
     *
     * @return array<string, Closure(): Builder>
     */
    private function langkah(int $orgId): array
    {
        $pengguna = fn () => DB::table('users')->where('organization_id', $orgId)->select('id');
        $sesi = fn () => DB::table('calibration_sessions')->where('organization_id', $orgId)->select('id');
        $morfPengguna = (new User)->getMorphClass();

        $langkah = [];

        // Job sertifikat simulasi yang diparkir (`Simulasi::ANTREAN`, tidak dibaca
        // worker produksi). Semua isi antrean itu milik simulasi.
        if (config('queue.default') === 'database' && Schema::hasTable('jobs')) {
            $langkah['jobs'] = fn () => DB::table('jobs')->where('queue', Simulasi::ANTREAN);
        }

        return $langkah + [
            'personal_access_tokens' => fn () => DB::table('personal_access_tokens')
                ->where('tokenable_type', $morfPengguna)->whereIn('tokenable_id', $pengguna()),
            'notifications' => fn () => DB::table('notifications')
                ->where('notifiable_type', $morfPengguna)->whereIn('notifiable_id', $pengguna()),
            'device_tokens' => fn () => DB::table('device_tokens')->whereIn('user_id', $pengguna()),
            'otp_pelanggan' => fn () => DB::table('otp_pelanggan')->whereIn('user_id', $pengguna()),
            'persetujuan_dokumen' => fn () => DB::table('persetujuan_dokumen')->whereIn('user_id', $pengguna()),
            'riwayat_tersembunyi' => fn () => DB::table('riwayat_tersembunyi')->whereIn('calibration_session_id', $sesi()),
            'worksheet_extraction_logs' => fn () => DB::table('worksheet_extraction_logs')->whereIn('calibration_session_id', $sesi()),
            'dokumen_bacaan_nilai' => fn () => DB::table('dokumen_bacaan_nilai')
                ->whereIn('dokumen_bacaan_id', DB::table('dokumen_bacaan')->where('organization_id', $orgId)->select('id')),
            'dokumen_bacaan' => fn () => DB::table('dokumen_bacaan')->where('organization_id', $orgId),
            'worksheet_scan_cells' => fn () => DB::table('worksheet_scan_cells')
                ->whereIn('worksheet_scan_id', DB::table('worksheet_scans')->where('organization_id', $orgId)->select('id')),
            'worksheet_scans' => fn () => DB::table('worksheet_scans')->where('organization_id', $orgId),
            'certificate_email_logs' => fn () => DB::table('certificate_email_logs')->where('organization_id', $orgId),
            'koreksi_pelanggan' => fn () => DB::table('koreksi_pelanggan')->where('organization_id', $orgId),
            'foto_pelanggan' => fn () => DB::table('foto_pelanggan')->where('organization_id', $orgId),
            'folder_files' => fn () => DB::table('folder_files')->where('organization_id', $orgId),
            'folders' => fn () => DB::table('folders')->where('organization_id', $orgId),
            'certificates' => fn () => DB::table('certificates')->where('organization_id', $orgId),
            'uncertainty_calculations' => fn () => DB::table('uncertainty_calculations')->whereIn('calibration_session_id', $sesi()),
            'raw_measurements' => fn () => DB::table('raw_measurements')->whereIn('calibration_session_id', $sesi()),
            'calibration_session_standard' => fn () => DB::table('calibration_session_standard')->whereIn('calibration_session_id', $sesi()),
            'calibration_sessions' => fn () => DB::table('calibration_sessions')->where('organization_id', $orgId),
            'pesan_permintaan' => fn () => DB::table('pesan_permintaan')
                ->whereIn('permintaan_kalibrasi_id', DB::table('permintaan_kalibrasi')->where('organization_id', $orgId)->select('id')),
            'permintaan_kalibrasi_item' => fn () => DB::table('permintaan_kalibrasi_item')
                ->whereIn('permintaan_kalibrasi_id', DB::table('permintaan_kalibrasi')->where('organization_id', $orgId)->select('id')),
            'permintaan_kalibrasi' => fn () => DB::table('permintaan_kalibrasi')->where('organization_id', $orgId),
            'penugasan_item' => fn () => DB::table('penugasan_item')
                ->whereIn('penugasan_id', DB::table('penugasan')->where('organization_id', $orgId)->select('id')),
            'penugasan_teknisi' => fn () => DB::table('penugasan_teknisi')
                ->whereIn('penugasan_id', DB::table('penugasan')->where('organization_id', $orgId)->select('id')),
            'penugasan' => fn () => DB::table('penugasan')->where('organization_id', $orgId),
            'order_items' => fn () => DB::table('order_items')
                ->whereIn('order_id', DB::table('orders')->where('organization_id', $orgId)->select('id')),
            'orders' => fn () => DB::table('orders')->where('organization_id', $orgId),
            'kode_akses_alat' => fn () => DB::table('kode_akses_alat')->where('organization_id', $orgId),
            'equipments' => fn () => DB::table('equipments')->where('organization_id', $orgId),
            'preferensi_notifikasi_anggota' => fn () => DB::table('preferensi_notifikasi_anggota')
                ->whereIn('customer_member_id', DB::table('customer_members')->where('organization_id', $orgId)->select('id')),
            'customer_members' => fn () => DB::table('customer_members')->where('organization_id', $orgId),
            'undangan_pelanggan' => fn () => DB::table('undangan_pelanggan')->where('organization_id', $orgId),
            'pengajuan_akun_pelanggan' => fn () => DB::table('pengajuan_akun_pelanggan')->where('organization_id', $orgId),
            'customers' => fn () => DB::table('customers')->where('organization_id', $orgId),
            'standards' => fn () => DB::table('standards')->where('organization_id', $orgId)->where('serial_number', 'like', 'SIM-%'),
            'rooms' => fn () => DB::table('rooms')->where('organization_id', $orgId),
            'equipment_categories' => fn () => DB::table('equipment_categories')->where('organization_id', $orgId)->where('kode', 'like', 'sim-%')
                ->whereNotIn('id', DB::table('calibration_capabilities')->where('organization_id', $orgId)->select('equipment_category_id')),
        ];
    }

    /**
     * Hapus per potongan id (MySQL tidak menerima DELETE … WHERE id IN (SELECT
     * dari tabel yang sama), dan potongan menjaga transaksi tetap kecil).
     * Tabel yang punya rujukan diri (`certificates.revision_of`,
     * `folders.parent_id`) dihapus dari id terbesar dulu: revisi/anak lahir
     * sesudah induknya.
     *
     * @param  Closure(): Builder  $query
     */
    private function hapus(string $tabel, Closure $query): int
    {
        $punyaId = ! in_array($tabel, ['calibration_session_standard', 'penugasan_teknisi'], true);

        // Yang dilaporkan jumlah baris yang HILANG dari cakupan, bukan hasil
        // `delete()`: anak `folders` ikut terhapus lewat FK berantai dan tidak
        // dihitung `delete()`, padahal angka kosongan menghitungnya.
        $awal = $query()->count();

        if (! $punyaId) {
            $query()->delete();

            return $awal - $query()->count();
        }

        while (true) {
            $id = $query()->orderByDesc('id')->limit(500)->pluck('id')->all();

            if ($id === []) {
                return $awal;
            }

            if ($tabel === 'certificates') {
                // Revisi menunjuk induknya; lepaskan dulu rujukan di antara baris simulasi sendiri.
                DB::table('certificates')->whereIn('id', $id)->update(['revision_of' => null]);
            }

            DB::table($tabel)->whereIn('id', $id)->delete();
        }
    }

    /**
     * Job sertifikat milik sesi simulasi yang sedang dipegang worker
     * (`reserved_at` terisi) atau antre di antrean SELAIN antrean parkir
     * simulasi. Hanya untuk antrean `database`; antrean lain tidak bisa diintip.
     */
    public function jobSertifikatBerjalan(int $orgId): int
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            return 0;
        }

        $sesi = DB::table('calibration_sessions')->where('organization_id', $orgId)->pluck('id')->flip();
        $jumlah = 0;

        $calon = DB::table('jobs')
            ->where(fn ($q) => $q->where('queue', '!=', Simulasi::ANTREAN)->orWhereNotNull('reserved_at'))
            ->where(fn ($q) => $q->where('payload', 'like', '%GenerateCertificate%')->orWhere('payload', 'like', '%ReviseCertificate%'))
            ->get(['payload']);

        foreach ($calon as $job) {
            $perintah = (string) (json_decode((string) $job->payload, true)['data']['command'] ?? '');

            if (preg_match('/calibrationSessionId";i:(\d+)/', $perintah, $m) && $sesi->has((int) $m[1])) {
                $jumlah++;
            }
        }

        return $jumlah;
    }

    /** @return list<string> */
    private function berkas(int $orgId): array
    {
        $sertifikat = DB::table('certificates')->where('organization_id', $orgId)->get(['pdf_path', 'xlsx_path']);
        $unggahan = DB::table('folder_files')->where('organization_id', $orgId)->whereNotNull('path')->pluck('path');

        return $sertifikat->flatMap(fn ($b) => [$b->pdf_path, $b->xlsx_path])
            ->merge($unggahan)
            ->filter(fn ($p) => is_string($p) && $p !== '')
            ->unique()
            ->values()
            ->all();
    }
}
