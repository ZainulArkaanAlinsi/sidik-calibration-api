<?php

namespace App\Services\Simulasi;

use App\Jobs\GenerateCertificate;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Standar\PenyediaStandarMaster;
use App\Support\Simulasi;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Uji ALUR PENUH, satu sesi per profil alat: lembar kerja terisi → hitung → ajukan →
 * setujui → nomor sertifikat manual (§50) → PDF sertifikat dirender lewat job aslinya.
 *
 * Dipanggil dua pintu, logikanya SATU:
 *  - tahap `alur` simulasi produksi (`PenyiapSimulasi`, organisasi `SIMULASI`);
 *  - `POST /api/studio/uji/alur` (super admin, organisasi PEMANGGIL, PT "DATA UJI").
 *
 * Semua langkah memakai rute API yang sama dengan aplikasi (`PemanggilApiInternal`), bukan
 * tulis langsung. Satu-satunya yang ditulis langsung: PT "DATA UJI" dan satu alat per profil
 * ("UJI <profil>") — keduanya lewat Eloquent (jejak audit `Diaudit`, pelaku = pemanggil).
 *
 * Bahan bacaan tiap profil: `database/uji-alur/<profil>.json`, dibuat
 * `simulasi:fixture-alur` dari sesi contoh master (angka master, jadi di dalam rentang dan
 * pita CMC alatnya). Standar & thermohygro dicari di organisasi sasaran menurut NAMA; yang
 * tidak ada dibuatkan dari nilai master (`PenyediaStandarMaster`: persis → normalisasi → master → buat otomatis,
 * ditandai `perlu_dilengkapi`); hanya yang tanpa nilai master menahan langkah `isi`, dengan pesan yang menyebut
 * namanya (tidak dikarang).
 *
 * Idempoten: sesi dikenali lewat `client_request_id` deterministik; panggilan ulang
 * melanjutkan dari langkah terakhir yang tercapai dan tidak pernah menggandakan apa pun.
 */
class AlurUji
{
    public const NAMA_PELANGGAN = 'DATA UJI';

    public const CATATAN_PELANGGAN = 'DATA UJI — data sintetis uji alur penuh (lembar kerja sampai PDF sertifikat). Bukan pelanggan sungguhan.';

    public const CATATAN_AUDIT = 'uji:alur';

    public const LANGKAH = ['isi', 'hitung', 'ajukan', 'setujui', 'nomor', 'pdf', 'ok'];

    /** Batas waktu PHP satu profil (detik) selama uji alur; render PDF di request bisa melewati 30 detik. */
    public const BATAS_DETIK_PER_PROFIL = 180;

    public function __construct(
        private readonly PemanggilApiInternal $api,
        private readonly CalibrationProfileRegistry $registry,
    ) {}

    /**
     * @param  array{potongan?: int, batas_detik?: float, awalan_nomor?: string, profil?: ?string, ulangi_gagal?: bool}  $opsi
     * @return array<string, mixed>
     */
    public function jalankan(Organization $org, User $pengisi, ?User $penyetuju, array $opsi = [], ?User $pelaku = null): array
    {
        $pelaku ??= $pengisi;

        foreach ([$pengisi, $penyetuju] as $akun) {
            if ($akun !== null && (int) $akun->organization_id !== (int) $org->id) {
                throw new RuntimeException('Akun uji alur harus milik organisasi yang diuji.');
            }
        }

        if ($penyetuju !== null && $penyetuju->id === $pengisi->id) {
            // Pemisahan wewenang: satu akun tidak boleh mengisi DAN menyetujui sesi yang sama.
            $penyetuju = null;
        }

        $potongan = max(1, (int) ($opsi['potongan'] ?? config('simulasi.potongan.alur', 2)));
        $batas = microtime(true) + (float) ($opsi['batas_detik'] ?? config('simulasi.batas_detik', 12));
        $awalan = (string) ($opsi['awalan_nomor'] ?? 'UJI');
        $filter = $opsi['profil'] ?? null;
        $ulangi = (bool) ($opsi['ulangi_gagal'] ?? false);

        return Simulasi::dalamUjiAlur(function () use ($org, $pengisi, $penyetuju, $pelaku, $potongan, $batas, $awalan, $filter, $ulangi): array {
            $semua = collect($this->registry->semua())
                ->values()
                ->filter(fn (CalibrationProfile $p): bool => $filter === null || $p->kode() === $filter);

            $sebelum = $this->terakhirPerProfil($org);

            // Antrean: profil yang belum pernah dicoba dulu, baru yang gagal (hanya bila diminta).
            $antre = $semua->filter(function (CalibrationProfile $p) use ($org, $sebelum, $ulangi): bool {
                $keadaan = $this->keadaan($org, $p);

                if ($keadaan === 'ok') {
                    return false;
                }

                $pernahGagal = isset($sebelum[$p->kode()]) && $sebelum[$p->kode()]['hasil'] !== 'ok';

                return ! $pernahGagal || $ulangi;
            })->values();

            $laporan = [];

            foreach ($antre as $profil) {
                if (count($laporan) >= $potongan || (microtime(true) >= $batas && $laporan !== [])) {
                    break;
                }

                $laporan[] = $this->satuProfil($org, $profil, $pengisi, $penyetuju, $pelaku, $awalan);
            }

            $sisa = $antre->count() - count($laporan);

            $this->catat($org, $pelaku, 'diubah', [
                'laporan' => $laporan,
                'selesai' => $sisa === 0,
                'pengisi' => $pengisi->id,
                'penyetuju' => $penyetuju?->id,
            ]);

            return [
                'tahap' => 'alur',
                'selesai' => $sisa === 0,
                'diproses' => count($laporan),
                'sisa' => $sisa,
                'butuh_akun_kedua' => $penyetuju === null,
                'laporan' => $laporan,
                'ringkasan' => $this->ringkasan($org, $semua->all()),
            ];
        });
    }

    /**
     * Laporan terakhir per profil: keadaan DB sekarang + pesan dari percobaan terakhir.
     *
     * @return array<string, mixed>
     */
    public function laporanTerakhir(Organization $org): array
    {
        $profil = $this->registry->semua();
        $terakhir = $this->terakhirPerProfil($org);
        $baris = [];

        foreach ($profil as $p) {
            $baris[] = $terakhir[$p->kode()] ?? $this->barisKeadaan($org, $p);
        }

        return [
            'ringkasan' => $this->ringkasan($org, $profil),
            'laporan' => $baris,
        ];
    }

    /**
     * @param  list<CalibrationProfile>  $profil
     * @return array<string, int>
     */
    private function ringkasan(Organization $org, array $profil): array
    {
        $r = ['total' => count($profil), 'ok' => 0, 'gagal' => 0, 'belum' => 0];
        $terakhir = $this->terakhirPerProfil($org);

        foreach ($profil as $p) {
            if ($this->keadaan($org, $p) === 'ok') {
                $r['ok']++;
            } elseif (isset($terakhir[$p->kode()])) {
                $r['gagal']++;
            } else {
                $r['belum']++;
            }
        }

        return $r;
    }

    /** @return 'ok'|'sebagian'|null */
    private function keadaan(Organization $org, CalibrationProfile $profil): ?string
    {
        $sesi = $this->cariSesi($org, $profil);

        if ($sesi === null) {
            return null;
        }

        $sertifikat = Certificate::query()->where('calibration_session_id', $sesi->id)->first();

        return $sertifikat !== null && $sertifikat->status === Certificate::STATUS_TERBIT && $this->pdfAda($sertifikat)
            ? 'ok'
            : 'sebagian';
    }

    /** @return array<string, mixed> */
    private function barisKeadaan(Organization $org, CalibrationProfile $profil): array
    {
        $sesi = $this->cariSesi($org, $profil);
        $sertifikat = $sesi === null ? null : Certificate::query()->where('calibration_session_id', $sesi->id)->first();
        $ok = $this->keadaan($org, $profil) === 'ok';

        return [
            'profil' => $profil->kode(),
            'nama' => $profil->namaAlatKemampuan(),
            'langkah' => $ok ? 'ok' : ($sesi === null ? 'isi' : 'ajukan'),
            'hasil' => $ok ? 'ok' : 'belum',
            'pesan' => $ok ? null : ($sesi === null ? 'belum dicoba' : "sesi {$sesi->status}"),
            'sesi_id' => $sesi?->id,
            'sertifikat_id' => $sertifikat?->id,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function terakhirPerProfil(Organization $org): array
    {
        $hasil = [];

        $baris = AuditLog::query()
            ->where('organization_id', $org->id)
            ->where('entity_type', 'uji_alur')
            ->where('note', self::CATATAN_AUDIT)
            ->orderByDesc('id')
            ->limit(300)
            ->get(['id', 'new_data']);

        foreach ($baris as $b) {
            foreach ((array) ($b->new_data['laporan'] ?? []) as $l) {
                $kode = $l['profil'] ?? null;

                if ($kode !== null && ! isset($hasil[$kode])) {
                    $hasil[$kode] = $l;
                }
            }
        }

        return $hasil;
    }

    /** @return array<string, mixed> */
    private function satuProfil(Organization $org, CalibrationProfile $profil, User $pengisi, ?User $penyetuju, User $pelaku, string $awalan): array
    {
        $laporan = [
            'profil' => $profil->kode(),
            'nama' => $profil->namaAlatKemampuan(),
            'langkah' => 'isi',
            'hasil' => 'gagal',
            'pesan' => null,
            'sesi_id' => null,
            'sertifikat_id' => null,
        ];

        // Uji alur merender PDF sertifikat DI DALAM request (approve sinkron + dorongan ulang
        // `dispatch_sync`), bukan di worker antrean seperti sertifikat asli. Di produksi (0,1 CPU)
        // lembar yang panjang (Spectrophotometer, Bath, Inkubator, Refrigerator, Thermohygro)
        // butuh lebih dari 30 detik: timeout PHP itu fatal, tidak tertangkap `catch`, dan jawabannya
        // 500 tanpa laporan (13 Des 2026). Batasnya hanya DINAIKKAN per profil, tidak pernah
        // diturunkan: CLI (0 = tanpa batas) dan test tidak tersentuh.
        $batasSekarang = (int) ini_get('max_execution_time');

        if ($batasSekarang > 0 && $batasSekarang < self::BATAS_DETIK_PER_PROFIL) {
            set_time_limit(self::BATAS_DETIK_PER_PROFIL);
        }

        try {
            return $this->jalankanLangkah($org, $profil, $pengisi, $penyetuju, $pelaku, $awalan, $laporan);
        } catch (Throwable $e) {
            report($e);
            $laporan['hasil'] = 'gagal';
            $laporan['pesan'] = class_basename($e).': '.Str::limit($e->getMessage(), 300);

            return $laporan;
        }
    }

    /**
     * @param  array<string, mixed>  $laporan
     * @return array<string, mixed>
     */
    private function jalankanLangkah(Organization $org, CalibrationProfile $profil, User $pengisi, ?User $penyetuju, User $pelaku, string $awalan, array $laporan): array
    {
        $fx = $this->bacaBahan($profil);

        if ($fx === null) {
            $laporan['pesan'] = "Bahan uji database/uji-alur/{$profil->kode()}.json tidak ada (belum ada sesi contoh master untuk profil ini).";

            return $laporan;
        }

        $pt = $this->pastikanPelanggan($org, $pelaku);
        $alat = $this->pastikanAlat($org, $profil, $pt, $fx, $pelaku);
        $cri = $this->uuidSesi($org->id, $profil);
        $sesi = $this->cariSesi($org, $profil);

        // `cariSesi` sengaja ikut membaca sesi terarsip dan tidak menyaring teknisi (kunci replay
        // `client_request_id`). API asli menjawab 404 generik untuk keduanya: draf terarsip tidak
        // terikat rute, dan teknisi lain tidak boleh melihat draf orang lain. Tanpa pemeriksaan
        // di sini laporan cuma berbunyi "Data yang dicari nggak ketemu." tanpa alasan.
        if ($sesi !== null && $sesi->trashed()) {
            $laporan['sesi_id'] = $sesi->id;
            $laporan['pesan'] = "Draf sesi #{$sesi->id} terarsip ({$sesi->deleted_at}); pulihkan dulu sebelum diuji ulang.";

            return $laporan;
        }

        if ($sesi !== null && (int) $sesi->teknisi_id !== (int) $pengisi->id) {
            // Draf dibuat akun pengisi run sebelumnya: lanjutkan sebagai pemiliknya, seperti teknisi
            // asli yang meneruskan drafnya sendiri.
            $pemilik = User::query()->whereKey($sesi->teknisi_id)
                ->where('organization_id', $org->id)
                ->where('status', User::STATUS_AKTIF)
                ->first();

            if ($pemilik === null) {
                $laporan['sesi_id'] = $sesi->id;
                $laporan['pesan'] = "Draf sesi #{$sesi->id} milik akun #{$sesi->teknisi_id} yang tidak aktif atau di luar organisasi; draf tidak bisa diteruskan.";

                return $laporan;
            }

            $pengisi = $pemilik;

            if ($penyetuju !== null && $penyetuju->id === $pengisi->id) {
                $penyetuju = null;
            }
        }

        // Autoklaf punya pintu simpan sendiri (`/calibrations/autoclave`): hasilnya satu snapshot,
        // bukan baris mentah + hitungan per titik.
        $autoklaf = $profil->kode() === 'autoclave';
        $uriBuat = $autoklaf ? '/api/calibrations/autoclave' : '/api/calibrations';

        // 1. isi + 2. hitung ---------------------------------------------------------------
        if ($sesi === null) {
            $muatan = $this->muatan($org, $profil, $fx, $alat, $pt);

            if (is_string($muatan)) {
                $laporan['pesan'] = $muatan;

                return $laporan;
            }

            [$kode, $isi] = $this->kirim($org, $pengisi, 'POST', $uriBuat, [
                ...$muatan, 'client_request_id' => $cri, 'status' => CalibrationSession::STATUS_DRAFT,
            ]);

            if ($kode !== 201 && $kode !== 200) {
                $laporan['pesan'] = $this->pesanGalat($kode, $isi);

                return $laporan;
            }

            $sesi = $this->cariSesi($org, $profil);
        }

        $laporan['sesi_id'] = $sesi->id;

        if ($sesi->status === CalibrationSession::STATUS_DRAFT) {
            $jumlahHitung = $autoklaf ? (int) (! empty($sesi->hasil_autoclave)) : $sesi->uncertaintyCalculations()->count();
            $jumlahTitik = $autoklaf ? $jumlahHitung : $sesi->rawMeasurements()->distinct()->count('titik_ke');
            $alasanServer = '';

            // Draf yang tersimpan tanpa satu hitungan pun (mis. CMC/standar belum lengkap waktu pertama
            // dikirim) tidak boleh macet selamanya: datanya sekarang bisa sudah lengkap, jadi lembarnya
            // dikirim ulang dan dihitung dari data yang berlaku SEKARANG. Pembacaan teknisi tidak diubah
            // (muatannya bahan uji yang sama); yang berubah hanya hitungannya.
            if (! $autoklaf && $jumlahHitung === 0 && $jumlahTitik > 0) {
                $muatan = $this->muatan($org, $profil, $fx, $alat, $pt);

                if (is_string($muatan)) {
                    $laporan['langkah'] = 'hitung';
                    $laporan['pesan'] = $muatan;

                    return $laporan;
                }

                [$kode, $isi] = $this->kirim($org, $pengisi, 'PUT', "/api/calibrations/{$sesi->id}", [
                    ...$muatan, 'status' => CalibrationSession::STATUS_DRAFT,
                ]);

                if ($kode !== 200) {
                    $laporan['langkah'] = 'hitung';
                    $laporan['pesan'] = 'Hitung ulang draf: '.$this->pesanGalat($kode, $isi);

                    return $laporan;
                }

                $alasanServer = $this->alasanDariMeta($isi);
                $sesi->refresh();
                $jumlahHitung = $sesi->uncertaintyCalculations()->count();
                $jumlahTitik = $sesi->rawMeasurements()->distinct()->count('titik_ke');
            }

            if ($jumlahHitung === 0 || (! $autoklaf && $sesi->rawMeasurements()->count() === 0)) {
                $laporan['langkah'] = $jumlahTitik === 0 ? 'isi' : 'hitung';
                $laporan['pesan'] = $jumlahTitik === 0
                    ? 'Tidak satu pun pembacaan tersimpan dari lembar yang dikirim.'
                    : 'Pembacaan tersimpan tetapi tidak satu pun titik terhitung. '
                        .($alasanServer !== '' ? $alasanServer : $this->alasanBelumDihitung($org, $profil, $fx, $alat, $pt, $pengisi));

                return $laporan;
            }

            // 3. ajukan ---------------------------------------------------------------------
            $muatan = $this->muatan($org, $profil, $fx, $alat, $pt);

            if (is_string($muatan)) {
                $laporan['langkah'] = 'ajukan';
                $laporan['pesan'] = $muatan;

                return $laporan;
            }

            [$kode, $isi] = $this->kirim($org, $pengisi, 'PUT', $autoklaf ? "/api/calibrations/autoclave/{$sesi->id}" : "/api/calibrations/{$sesi->id}", [
                ...$muatan, 'status' => CalibrationSession::STATUS_MENUNGGU_APPROVAL,
            ]);

            if ($kode !== 200) {
                $laporan['langkah'] = 'ajukan';
                $laporan['pesan'] = $this->pesanGalat($kode, $isi);

                return $laporan;
            }

            $sesi->refresh();
        }

        // 4. setujui ------------------------------------------------------------------------
        $nomor = sprintf('%s/%s/001', $awalan, $profil->kode());

        if ($sesi->status === CalibrationSession::STATUS_MENUNGGU_APPROVAL) {
            if ($penyetuju === null) {
                $laporan['langkah'] = 'setujui';
                $laporan['hasil'] = 'menunggu_akun_kedua';
                $laporan['pesan'] = 'Perlu akun admin/super admin AKTIF kedua di organisasi ini untuk menyetujui (pemisahan wewenang: pengisi tidak boleh menyetujui). Tidak dipalsukan.';

                return $laporan;
            }

            [$kode, $isi] = $this->kirim($org, $penyetuju, 'PATCH', "/api/calibrations/{$sesi->id}/admin", [
                'nomor_order' => sprintf('%s-ORD-%s', $awalan, strtoupper($profil->kode())),
            ]);

            if ($kode !== 200) {
                $laporan['langkah'] = 'setujui';
                $laporan['pesan'] = 'Isi Order Number: '.$this->pesanGalat($kode, $isi);

                return $laporan;
            }

            [$kode, $isi] = $this->kirim($org, $penyetuju, 'POST', "/api/calibrations/{$sesi->id}/approve", [
                'nomor_sertifikat' => $nomor,
            ]);

            // Peringatan validasi (di luar lingkup akreditasi, resolusi, dst.) menahan Setujui sampai admin
            // menyatakan lanjut (`abaikan_peringatan`) — persis perilaku tombol "Setujui tetap" di aplikasi.
            // Peringatannya DICATAT di laporan, tidak disembunyikan. Masalah yang menghalangi terbit
            // (`boleh_terbit` false) tidak ikut diabaikan.
            if ($kode === 422 && ($isi['butuh_konfirmasi'] ?? false) === true) {
                $laporan['peringatan'] = collect((array) ($isi['validasi']['temuan'] ?? []))
                    ->map(fn (array $t): string => Str::limit(((string) ($t['kode'] ?? '')).': '.((string) ($t['pesan'] ?? $t['judul'] ?? '')), 160))
                    ->take(8)->values()->all();

                [$kode, $isi] = $this->kirim($org, $penyetuju, 'POST', "/api/calibrations/{$sesi->id}/approve", [
                    'nomor_sertifikat' => $nomor,
                    'abaikan_peringatan' => true,
                ]);
            }

            if ($kode !== 200) {
                $laporan['langkah'] = ($isi['kode'] ?? '') !== '' && str_starts_with((string) $isi['kode'], 'nomor_sertifikat') ? 'nomor' : 'setujui';
                $laporan['pesan'] = $this->pesanGalat($kode, $isi);

                return $laporan;
            }

            $sesi->refresh();
        }

        if ($sesi->status !== CalibrationSession::STATUS_DISETUJUI) {
            $laporan['langkah'] = 'setujui';
            $laporan['pesan'] = "Sesi berstatus {$sesi->status}, bukan disetujui.";

            return $laporan;
        }

        // 5. nomor ---------------------------------------------------------------------------
        $sertifikat = Certificate::query()->where('calibration_session_id', $sesi->id)->first();
        $laporan['sertifikat_id'] = $sertifikat?->id;

        if ($sertifikat === null || $sertifikat->nomor !== $nomor) {
            $laporan['langkah'] = 'nomor';
            $laporan['pesan'] = 'Nomor sertifikat manual tidak tercatat di baris sertifikat (diharapkan '.$nomor.', ada '.($sertifikat?->nomor ?? 'tidak ada baris').').';

            return $laporan;
        }

        // 6. pdf ------------------------------------------------------------------------------
        // Job penerbitan dijalankan SEKALI oleh approve() (sinkron selama uji alur berjalan, lihat
        // CalibrationController::approve); tahap ini tidak merender ulang, hanya memeriksa hasilnya.
        $sertifikat->refresh();

        // Lanjutan (resume): sesi sudah `disetujui` dari percobaan sebelumnya, tetapi render PDF-nya mati di
        // tengah (timeout PHP = fatal, job tidak sempat menandai apa pun) dan barisnya tersangkut
        // `menunggu_generate`/`gagal`. approve() tidak dipanggil lagi, jadi tanpa dorongan ini PDF-nya
        // tidak akan pernah dicoba lagi. Job memakai ulang nomor & token barisnya (tidak menghabiskan nomor).
        if ($sertifikat->status !== Certificate::STATUS_TERBIT || ! $this->pdfAda($sertifikat)) {
            if (in_array($sertifikat->status, [Certificate::STATUS_MENUNGGU_GENERATE, Certificate::STATUS_GAGAL], true)) {
                dispatch_sync(new GenerateCertificate(
                    $sesi->id,
                    $sertifikat->issued_by,
                    $sertifikat->berlaku_sampai?->format('Y-m-d'),
                    $sertifikat->nomor,
                ));
                $sertifikat->refresh();
            }
        }

        if ($sertifikat->status !== Certificate::STATUS_TERBIT || ! $this->pdfAda($sertifikat)) {
            $laporan['langkah'] = 'pdf';
            $laporan['pesan'] = 'PDF belum terbit (status sertifikat '.$sertifikat->status.')'
                .($sertifikat->catatan_gagal ?? $sertifikat->alasan_gagal ?? null ? ': '.Str::limit((string) ($sertifikat->catatan_gagal ?? $sertifikat->alasan_gagal), 250) : '.');

            return $laporan;
        }

        $laporan['langkah'] = 'ok';
        $laporan['hasil'] = 'ok';
        $laporan['pesan'] = "Sertifikat {$nomor} terbit".(isset($laporan['peringatan']) ? ' (dengan '.count($laporan['peringatan']).' peringatan validasi yang diabaikan admin).' : '.');

        return $laporan;
    }

    /**
     * Hapus HANYA data uji alur di organisasi ini: pelanggan "DATA UJI", alat berserial `UJI-*`
     * miliknya, sesi alat itu, sertifikat bernomor `UJI/…` beserta berkasnya. Alat yang punya
     * sertifikat bernomor lain dilewati (tidak disentuh). Tidak menyentuh pelanggan/alat/sesi
     * lain. Tercatat di `audit_logs`.
     *
     * @return array{dihapus: array<string,int>, dilewati: list<string>}
     */
    public function bersihkan(Organization $org, User $pelaku): array
    {
        $pt = Customer::withTrashed()->where('organization_id', $org->id)->where('nama', self::NAMA_PELANGGAN)->first();
        $hitung = ['sertifikat' => 0, 'berkas_pdf' => 0, 'sesi' => 0, 'alat' => 0, 'pelanggan' => 0];
        $lewati = [];

        if ($pt === null) {
            $this->catat($org, $pelaku, 'uji_alur_dibersihkan', ['dihapus' => $hitung, 'dilewati' => []]);

            return ['dihapus' => $hitung, 'dilewati' => []];
        }

        $alatList = Equipment::withTrashed()->where('organization_id', $org->id)->where('customer_id', $pt->id)->where('serial_number', 'like', 'UJI-%')->get();

        DB::transaction(function () use ($org, $alatList, &$hitung, &$lewati): void {
            foreach ($alatList as $alat) {
                $sesiIds = CalibrationSession::withTrashed()->where('organization_id', $org->id)->where('equipment_id', $alat->id)->pluck('id')->all();
                $sert = $sesiIds === [] ? collect() : Certificate::query()->where('organization_id', $org->id)->whereIn('calibration_session_id', $sesiIds)->get();

                if ($sert->contains(fn (Certificate $c): bool => ! str_starts_with((string) $c->nomor, 'UJI/'))) {
                    $lewati[] = "alat {$alat->serial_number}: punya sertifikat bernomor bukan UJI/ — dilewati";

                    continue;
                }

                foreach ($sert as $c) {
                    foreach (array_filter([$c->pdf_path, $c->xlsx_path]) as $berkas) {
                        if (Storage::disk('arsip')->delete($berkas)) {
                            $hitung['berkas_pdf']++;
                        }
                    }
                    $this->hapusAnak('certificate_id', [$c->id]);
                    DB::table('certificates')->where('id', $c->id)->delete();
                    $hitung['sertifikat']++;
                }

                if ($sesiIds !== []) {
                    $this->hapusAnak('calibration_session_id', $sesiIds);
                    $hitung['sesi'] += DB::table('calibration_sessions')->whereIn('id', $sesiIds)->delete();
                }

                DB::table('equipments')->where('id', $alat->id)->delete();
                $hitung['alat']++;
            }
        });

        $sisa = DB::table('equipments')->where('customer_id', $pt->id)->exists()
            || DB::table('calibration_sessions')->whereIn('equipment_id', DB::table('equipments')->where('customer_id', $pt->id)->select('id'))->exists();

        if (! $sisa) {
            DB::table('customers')->where('id', $pt->id)->delete();
            $hitung['pelanggan'] = 1;
        } else {
            $lewati[] = 'pelanggan DATA UJI masih punya alat/sesi lain — tidak dihapus';
        }

        $this->catat($org, $pelaku, 'uji_alur_dibersihkan', ['dihapus' => $hitung, 'dilewati' => $lewati]);

        return ['dihapus' => $hitung, 'dilewati' => $lewati];
    }

    /** @param list<int> $ids */
    private function hapusAnak(string $kolom, array $ids): void
    {
        foreach (Schema::getTables() as $tabel) {
            $nama = $tabel['name'];

            if (in_array($nama, ['audit_logs', 'certificates', 'calibration_sessions', 'migrations'], true) || ! Schema::hasColumn($nama, $kolom)) {
                continue;
            }

            DB::table($nama)->whereIn($kolom, $ids)->delete();
        }
    }

    private function pdfAda(Certificate $sertifikat): bool
    {
        return $sertifikat->pdf_path !== null && Storage::disk('arsip')->exists($sertifikat->pdf_path);
    }

    /** @return array<string, mixed>|null */
    private function bacaBahan(CalibrationProfile $profil): ?array
    {
        $berkas = base_path('database/uji-alur/'.$profil->kode().'.json');

        if (! is_file($berkas)) {
            return null;
        }

        $isi = json_decode((string) file_get_contents($berkas), true);

        return is_array($isi) ? $isi : null;
    }

    /**
     * Muatan `POST/PUT /api/calibrations` dari bahan uji; nama standar dipetakan ke id di
     * organisasi sasaran. String = alasan gagal (standar tidak ditemukan).
     *
     * @param  array<string, mixed>  $fx
     * @return array<string, mixed>|string
     */
    public function muatan(Organization $org, CalibrationProfile $profil, array $fx, Equipment $alat, Customer $pt): array|string
    {
        $penyedia = app(PenyediaStandarMaster::class);
        $diperoleh = [];
        $sesi = (array) ($fx['sesi'] ?? []);
        $hilang = [];

        $cari = function (?string $nama) use ($penyedia, $org, &$diperoleh, &$hilang): ?int {
            if ($nama === null || $nama === '') {
                return null;
            }

            // Rantai nama persis → normalisasi → nilai master → buat otomatis (ditandai `perlu_dilengkapi`).
            $s = $diperoleh[$nama] ??= $penyedia->cari($org->id, $nama);

            if ($s === null) {
                $hilang[$nama] = true;

                return null;
            }

            return (int) $s->id;
        };

        $measurements = [];
        $butuhSuhu = $this->lembarPunyaKolomSuhu($profil, $alat);

        foreach ((array) ($fx['measurements'] ?? []) as $m) {
            $nama = $m['standar_nama'] ?? null;
            unset($m['standar_nama']);

            // Standar ber-kurva suhu (buffer pH, dst.) menuntut suhu larutan tiap pembacaan di approve.
            // Sesi master tidak menyimpannya; suhu uji sintetis 25,0 °C — suhu acuan tabel standar.
            if ($butuhSuhu && isset($m['pembacaan']) && ! isset($m['suhu'])) {
                $m['suhu'] = array_fill(0, count($m['pembacaan']), 25.0);
            }

            if ($nama !== null && ($id = $cari($nama)) !== null) {
                $m['standard_id'] = $id;
            }

            $measurements[] = $m;
        }

        $standarSesi = $cari($sesi['standar_nama'] ?? null);
        $thermohygro = $cari($sesi['thermohygro_nama'] ?? null);

        if ($hilang !== []) {
            return 'Standar/thermohygro berikut tidak ada di organisasi ini dan tidak punya nilai master untuk dibuatkan (tidak dikarang): '
                .implode('; ', array_keys($hilang)).'.';
        }

        // Tanggal kalibrasi = HARI INI: versi data acuan yang baru diisi lewat Studio berlaku
        // mulai hari disimpan (tidak berlaku mundur), jadi uji "isi sementara lalu kembalikan"
        // hanya terbaca oleh sesi bertanggal hari ini. Dulu mundur 2 hari, dan sesi terus
        // memakai versi lama (13 Des 2026, Thermometer Glass).
        $muatan = [
            'equipment_id' => $alat->id,
            'input_method' => 'manual',
            'lokasi' => $sesi['lokasi'] ?? 'lab',
            'tanggal_kalibrasi' => now()->toDateString(),
            'tanggal_terima' => now()->subDays((int) ($sesi['hari_sebelum_terima'] ?? 0))->toDateString(),
            'pemilik_nama' => $pt->nama,
            'pemilik_alamat' => $pt->alamat,
            'measurements' => $measurements,
        ];

        foreach (['suhu_awal', 'suhu_akhir', 'kelembaban_awal', 'kelembaban_akhir', 'tekanan_awal', 'tekanan_akhir',
            'alat_merk', 'alat_model', 'spesifikasi_alat', 'mode_kalibrasi', 'tipe_sensor', 'alat_bantu', 'tipe_pencelupan', 'titik_es'] as $k) {
            if (array_key_exists($k, $sesi)) {
                $muatan[$k] = $sesi[$k];
            }
        }

        $muatan['alat_serial_number'] = $alat->serial_number;

        if ($standarSesi !== null) {
            $muatan['standard_id'] = $standarSesi;
        }

        if ($thermohygro !== null) {
            $muatan['thermohygro_standard_id'] = $thermohygro;
        }

        // Autoklaf: data ukur (set point, suhu disk/indikator, tekanan, waktu) menggantikan `measurements`.
        if (isset($fx['autoclave'])) {
            unset($muatan['measurements']);
            $muatan = [...$muatan, ...(array) $fx['autoclave']];
        }

        return $muatan;
    }

    /**
     * Alasan yang diberikan server untuk titik yang tidak terhitung — dari endpoint `preview`
     * (tidak menulis apa pun), supaya laporan menyebut sebabnya, bukan hanya "nol titik".
     *
     * @param  array<string, mixed>  $fx
     */
    private function alasanBelumDihitung(Organization $org, CalibrationProfile $profil, array $fx, Equipment $alat, Customer $pt, User $pengisi): string
    {
        $muatan = $this->muatan($org, $profil, $fx, $alat, $pt);

        if (is_string($muatan)) {
            return $muatan;
        }

        [$kode, $isi] = $this->kirim($org, $pengisi, 'POST', '/api/calibrations/preview', $muatan);

        if ($kode !== 200) {
            return $this->pesanGalat($kode, $isi);
        }

        $alasan = collect((array) ($isi['data']['belum_dihitung'] ?? []))->pluck('alasan')->unique()->implode(' | ');

        return Str::limit($alasan !== '' ? $alasan : 'Pratinjau tidak menahan titik mana pun (hasil hitung draf tersimpan tidak sinkron dengan data sekarang).', 380);
    }

    /** @param array<string, mixed> $isi */
    private function alasanDariMeta(array $isi): string
    {
        $alasan = collect((array) ($isi['meta']['belum_dihitung'] ?? []))->pluck('alasan')->filter()->unique()->implode(' | ');

        return Str::limit($alasan, 380);
    }

    private function lembarPunyaKolomSuhu(CalibrationProfile $profil, Equipment $alat): bool
    {
        foreach ((array) ($profil->bentukLembarKerja(false, $alat)['bagian'] ?? []) as $bagian) {
            foreach ((array) ($bagian['tabel'] ?? []) as $tabel) {
                if (($tabel['tahap'] ?? null) === 'sesudah_adjustment'
                    && in_array('suhu', array_column((array) ($tabel['kolom'] ?? []), 'kode'), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function pastikanPelanggan(Organization $org, User $pelaku): Customer
    {
        return $this->sebagai($pelaku, function () use ($org): Customer {
            $pt = Customer::query()->where('organization_id', $org->id)->where('nama', self::NAMA_PELANGGAN)->first();

            if ($pt !== null) {
                return $pt;
            }

            return Customer::query()->create([
                'organization_id' => $org->id,
                'nama' => self::NAMA_PELANGGAN,
                'alamat' => self::CATATAN_PELANGGAN,
            ]);
        });
    }

    /** @param array<string, mixed> $fx */
    private function pastikanAlat(Organization $org, CalibrationProfile $profil, Customer $pt, array $fx, User $pelaku): Equipment
    {
        return $this->sebagai($pelaku, function () use ($org, $profil, $pt, $fx): Equipment {
            $seri = 'UJI-'.strtoupper($profil->kode());
            $alat = Equipment::withTrashed()->where('organization_id', $org->id)->where('serial_number', $seri)->first();

            if ($alat !== null) {
                return $alat;
            }

            $kat = (array) ($fx['kategori'] ?? []);
            $kategori = EquipmentCategory::query()->where('organization_id', $org->id)->where('kode', $kat['kode'] ?? 'uji-'.$profil->kode())->first()
                ?? EquipmentCategory::query()->create([
                    'organization_id' => $org->id,
                    'kode' => $kat['kode'] ?? 'uji-'.$profil->kode(),
                    'nama' => $kat['nama'] ?? 'Uji '.$profil->namaAlatKemampuan(),
                ]);

            $spek = (array) ($fx['alat'] ?? []);

            return Equipment::query()->create([
                ...array_intersect_key($spek, array_flip([
                    'merk', 'model', 'range_min', 'range_max', 'satuan', 'resolusi', 'resolusi_rentang', 'toleransi', 'lokasi',
                ])),
                'organization_id' => $org->id,
                'customer_id' => $pt->id,
                'equipment_category_id' => $kategori->id,
                'nama_alat' => 'UJI '.$profil->kode(),
                'nama_alat_kemampuan' => $spek['nama_alat_kemampuan'] ?? $profil->namaAlatKemampuan(),
                'serial_number' => $seri,
                'status' => Equipment::STATUS_AKTIF,
                'catatan' => self::CATATAN_PELANGGAN,
            ]);
        });
    }

    /**
     * Auth::user dipasang selama blok berjalan supaya `Diaudit` mencatat pemanggil
     * (bukan kosong) sebagai pelaku tulis langsung.
     *
     * @template T
     *
     * @param  callable(): T  $kerja
     * @return T
     */
    private function sebagai(User $pelaku, callable $kerja): mixed
    {
        $sebelum = Auth::user();
        Auth::setUser($pelaku);

        try {
            return $kerja();
        } finally {
            if ($sebelum !== null) {
                Auth::setUser($sebelum);
            }
        }
    }

    private function cariSesi(Organization $org, CalibrationProfile $profil): ?CalibrationSession
    {
        return CalibrationSession::withTrashed()
            ->where('organization_id', $org->id)
            ->where('client_request_id', $this->uuidSesi($org->id, $profil))
            ->first();
    }

    /** UUID v4 sah, deterministik per organisasi + profil (awalan `51a1`, beda dari tahap `sesi`). */
    private function uuidSesi(int $orgId, CalibrationProfile $profil): string
    {
        $urutan = 0;

        foreach ($this->registry->semua() as $i => $p) {
            if ($p->kode() === $profil->kode()) {
                $urutan = $i + 1;
            }
        }

        return sprintf('51a1%04x-0000-4000-8000-%012d', $orgId % 0xFFFF, $urutan);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function kirim(Organization $org, User $akun, string $metode, string $uri, array $data): array
    {
        return $this->api->kirimDiOrganisasi($akun, (int) $org->id, $metode, $uri, $data);
    }

    /** @param array<string, mixed> $isi */
    private function pesanGalat(int $kode, array $isi): string
    {
        $pesan = (string) ($isi['message'] ?? '');
        $rinci = [];

        foreach ((array) ($isi['errors'] ?? []) as $kolom => $daftar) {
            $rinci[] = $kolom.': '.implode(' ', (array) $daftar);
        }

        return Str::limit("HTTP {$kode} ".($isi['kode'] ?? '').' '.$pesan.($rinci !== [] ? ' ['.implode(' | ', array_slice($rinci, 0, 3)).']' : ''), 450);
    }

    /** @param array<string, mixed> $data */
    private function catat(Organization $org, User $pelaku, string $aksi, array $data): void
    {
        AuditLog::query()->create([
            'organization_id' => $org->id,
            'entity_type' => 'uji_alur',
            'entity_id' => $org->id,
            'action' => $aksi,
            'new_data' => $data,
            'changed_by' => $pelaku->id,
            'note' => self::CATATAN_AUDIT,
        ]);
    }
}
