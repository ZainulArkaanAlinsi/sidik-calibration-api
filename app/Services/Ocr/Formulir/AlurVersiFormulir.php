<?php

namespace App\Services\Ocr\Formulir;

use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanSuntingan;
use App\Models\PaketAcuanVersi;
use App\Models\SimulasiAcuan;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\AlurVersiAcuanDitolak;
use App\Support\JsonKanonik;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

/**
 * Jalur versi formulir asli (Studio Formulir, 11 Des 2026) di atas tabel versi acuan yang sama
 * (`paket_acuan` + `paket_acuan_versi`, `jenis = bentuk`) dan log yang sama (`paket_acuan_log`,
 * `paket_acuan_suntingan`, `simulasi_acuan`).
 *
 *   draf ──ajukan──► diajukan ──aktifkan──► aktif | terjadwal (mulai > hari ini)
 *     │                 │                       └─ tarik ─► ditarik
 *     └──tolak──► dibuang └──tolak──► ditolak
 *
 * Kenapa bukan `AlurVersiAcuan` langsung: alur itu khusus `jenis = data` (menolak `bentuk`) dan
 * simulasinya menghitung ulang sesi kalibrasi — angka. Formulir tidak menyentuh satu angka pun, jadi
 * simulasinya di sini membandingkan BENTUK (titik/kotak) dan menghitung pindai/sesi yang terkait.
 * Yang dipakai ulang apa adanya: tabel, `JsonKanonik` + sha256, status & kosakata log, `catat()`,
 * pengunci paket → versi, dan `AlurVersiAcuanDitolak`.
 *
 * Versi yang sudah diajukan/aktif tidak pernah ditimpa: isi hanya berubah di `draf`.
 */
class AlurVersiFormulir
{
    public const SKEMA_VERSI = 1;

    public function __construct(
        private readonly SumberFormulir $sumber,
        private readonly ValidatorFormulir $validator,
        private readonly SimulasiFormulir $simulasi,
    ) {}

    // ─── paket & penyemaian ─────────────────────────────────────────────────

    /**
     * Pastikan paket formulir ada untuk organisasi: bila belum, semai versi 1 AKTIF dari berkas repo.
     * Idempoten, TIDAK PERNAH menimpa (paket yang sudah ada — bahkan soft delete — dilewati).
     *
     * @return array{0: PaketAcuan|null, 1: bool} [paket, baruDibuat]; paket null = berkas tidak ada/rusak
     */
    public function pastikanPaket(int $organisasiId, string $dasar, ?User $oleh = null): array
    {
        $ada = SumberFormulir::paket($organisasiId, $dasar);

        if ($ada !== null) {
            return [$ada, false];
        }

        $kanonik = $this->kanonikBerkas($dasar);

        if ($kanonik === null) {
            return [null, false];
        }

        $isi = json_decode($kanonik, true);

        try {
            $paket = DB::transaction(function () use ($organisasiId, $dasar, $oleh, $kanonik, $isi): PaketAcuan {
                $paket = PaketAcuan::create([
                    'organization_id' => $organisasiId,
                    'kode_profil' => SumberFormulir::kodePaket($dasar),
                    'nama' => 'Formulir '.($isi['peta']['kode_dokumen'] ?? $dasar),
                    'skema_versi' => self::SKEMA_VERSI,
                ]);
                $sha = JsonKanonik::sha256($kanonik);
                $berkas = 'database/ocr-templates/asli/'.$dasar.'.peta.json';

                $versi = PaketAcuanVersi::create([
                    'paket_acuan_id' => $paket->id,
                    'organization_id' => $organisasiId,
                    'jenis' => PaketAcuanVersi::JENIS_BENTUK,
                    'nomor_versi' => 1,
                    'status' => PaketAcuanVersi::STATUS_AKTIF,
                    'isi' => $kanonik,
                    'isi_sha256' => $sha,
                    'skema_versi' => self::SKEMA_VERSI,
                    'berlaku_mulai' => now()->toDateString(),
                    'alasan' => 'Semai awal dari berkas repo',
                    'rujukan' => [['jenis' => 'berkas_repo', 'nilai' => $berkas, 'catatan' => $sha]],
                    'dibuat_oleh' => $oleh?->id,
                    'disahkan_oleh' => $oleh?->id,
                    'disahkan_pada' => now(),
                ]);

                AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_AKTIF, $oleh?->id,
                    'Semai awal dari berkas repo (berkas = cadangan, DB = sumber).',
                    sumber: ['asal' => 'berkas_repo', 'berkas' => $berkas, 'isi_sha256' => $sha],
                );

                return $paket;
            });
        } catch (UniqueConstraintViolationException) {
            return [SumberFormulir::paket($organisasiId, $dasar), false];
        }

        $this->sumber->lupakan();

        return [$paket, true];
    }

    /**
     * Isi kanonik `{peta, draf}` dari berkas repo, diurai sebagai objek supaya `{}` tetap `{}`.
     */
    public function kanonikBerkas(string $dasar): ?string
    {
        if (preg_match('/^[A-Za-z0-9_.\-]+$/', $dasar) !== 1) {
            return null;
        }

        $jalurPeta = SumberFormulir::folderAsli().'/'.$dasar.'.peta.json';

        if (! is_file($jalurPeta)) {
            return null;
        }

        try {
            $peta = json_decode((string) file_get_contents($jalurPeta), false, 512, JSON_THROW_ON_ERROR);
            $jalurDraf = SumberFormulir::folderAsli().'/'.basename((string) ($peta->draf ?? ''));

            if (! is_file($jalurDraf)) {
                return null;
            }

            $draf = json_decode((string) file_get_contents($jalurDraf), false, 512, JSON_THROW_ON_ERROR);

            return JsonKanonik::serialisasi((object) ['peta' => $peta, 'draf' => $draf]);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Berkas repo berubah (mis. PR memperbaiki peta) sementara paket di DB masih PERSIS v1 hasil semai
     * yang tidak pernah disentuh Studio → v1 dipensiunkan dan versi baru (isi berkas hari ini) aktif.
     * Paket yang pernah disunting/punya versi lain TIDAK disentuh (Studio yang berwenang).
     *
     * @return bool true bila versi baru dibuat
     */
    public function sinkronkanBerkas(PaketAcuan $paket, ?User $oleh = null): bool
    {
        $dasar = SumberFormulir::dasarDariKode($paket->kode_profil);
        $kanonik = $dasar === null ? null : $this->kanonikBerkas($dasar);

        if ($kanonik === null) {
            return false;
        }

        $sha = JsonKanonik::sha256($kanonik);

        $dibuat = DB::transaction(function () use ($paket, $oleh, $kanonik, $sha, $dasar): bool {
            PaketAcuan::query()->whereKey($paket->id)->lockForUpdate()->first();
            $semua = PaketAcuanVersi::query()->where('paket_acuan_id', $paket->id)->where('jenis', PaketAcuanVersi::JENIS_BENTUK)->get();
            $v1 = $semua->first();

            if ($semua->count() !== 1 || $v1->nomor_versi !== 1 || $v1->status !== PaketAcuanVersi::STATUS_AKTIF
                || ($v1->rujukan[0]['jenis'] ?? null) !== 'berkas_repo'
                || ! hash_equals(JsonKanonik::sha256((string) $v1->isi), (string) $v1->isi_sha256)
                || hash_equals((string) $v1->isi_sha256, $sha)) {
                return false;
            }

            $alasan = 'Sinkron dengan berkas repo yang berubah sejak semai (paket belum pernah disentuh Studio).';
            $baru = PaketAcuanVersi::create([
                'paket_acuan_id' => $paket->id,
                'organization_id' => $paket->organization_id,
                'jenis' => PaketAcuanVersi::JENIS_BENTUK,
                'nomor_versi' => 2,
                'status' => PaketAcuanVersi::STATUS_AKTIF,
                'isi' => $kanonik,
                'isi_sha256' => $sha,
                'skema_versi' => self::SKEMA_VERSI,
                'dasar_versi_id' => $v1->id,
                'berlaku_mulai' => now()->toDateString(),
                'alasan' => $alasan,
                'rujukan' => [['jenis' => 'berkas_repo', 'nilai' => 'database/ocr-templates/asli/'.$dasar.'.peta.json', 'catatan' => $sha]],
                'dibuat_oleh' => $oleh?->id,
                'disahkan_oleh' => $oleh?->id,
                'disahkan_pada' => now(),
            ]);
            $v1->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => now()->toDateString()])->save();

            AlurVersiAcuan::catat($baru, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_AKTIF, $oleh?->id, $alasan,
                sumber: ['asal' => 'berkas_repo_sinkron', 'dasar_versi_id' => $v1->id, 'isi_sha256' => $sha]);
            AlurVersiAcuan::catat($v1, PaketAcuanLog::AKSI_PENSIUN, PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_PENSIUN, $oleh?->id, $alasan,
                rincian: ['digantikan_oleh' => $baru->id]);

            return true;
        });

        $this->sumber->lupakan();

        return $dibuat;
    }

    // ─── draf ───────────────────────────────────────────────────────────────

    /** Draf baru dari versi berlaku paket (menyemai paket dari berkas bila belum ada). */
    public function buatDraf(int $organisasiId, string $dasar, User $oleh, string $alasan): PaketAcuanVersi
    {
        [$paket] = $this->pastikanPaket($organisasiId, $dasar, $oleh);

        if ($paket === null) {
            throw new AlurVersiAcuanDitolak('formulir_tidak_ada', 'Formulir tidak ditemukan.', status: 404);
        }

        return DB::transaction(function () use ($paket, $oleh, $alasan): PaketAcuanVersi {
            PaketAcuan::query()->whereKey($paket->id)->lockForUpdate()->first();

            $ada = PaketAcuanVersi::query()->where('paket_acuan_id', $paket->id)
                ->where('jenis', PaketAcuanVersi::JENIS_BENTUK)->where('status', PaketAcuanVersi::STATUS_DRAF)->first();

            if ($ada !== null) {
                throw new AlurVersiAcuanDitolak('draf_sudah_ada', "Formulir ini sudah punya draf v{$ada->nomor_versi}; sunting draf itu atau buang dulu.", ['versi_id' => $ada->id], 409);
            }

            $dasar = $this->sumber->versiBerlaku((int) $paket->organization_id, $paket->kode_profil)
                ?? PaketAcuanVersi::query()->where('paket_acuan_id', $paket->id)->where('jenis', PaketAcuanVersi::JENIS_BENTUK)
                    ->orderByDesc('nomor_versi')->first();

            if ($dasar === null) {
                throw new AlurVersiAcuanDitolak('tidak_ada_versi_dasar', 'Formulir ini belum punya versi untuk dijadikan dasar draf.');
            }

            return $this->simpanDraf($paket, (string) $dasar->isi, $dasar, $oleh, $alasan);
        });
    }

    /**
     * Revisi kertas BARU dengan kode_dokumen baru: paket baru (kode_dokumen lama tetap terpilih),
     * draf v1 disalin dari formulir asal; geometrinya lalu diedit lewat draf itu.
     */
    public function revisiBaru(int $organisasiId, string $dasarAsal, string $kodeDokumen, User $oleh, string $alasan): PaketAcuanVersi
    {
        [$asal] = $this->pastikanPaket($organisasiId, $dasarAsal, $oleh);

        if ($asal === null) {
            throw new AlurVersiAcuanDitolak('formulir_tidak_ada', 'Formulir asal tidak ditemukan.', status: 404);
        }

        $versiAsal = $this->sumber->versiBerlaku($organisasiId, $asal->kode_profil);

        if ($versiAsal === null) {
            throw new AlurVersiAcuanDitolak('tidak_ada_versi_dasar', 'Formulir asal belum punya versi berlaku untuk disalin.');
        }

        $isi = $versiAsal->isiTerurai();
        $templateId = (string) ($isi['peta']['template_id'] ?? '');
        $kodeDokumen = trim($kodeDokumen);
        $isi['peta']['kode_dokumen'] = $kodeDokumen;
        $isi['peta']['terverifikasi'] = false;

        if (preg_match('/_Rev\.(\d+)$/i', $kodeDokumen, $m) === 1) {
            $isi['draf']['revisi_tercetak'] = $m[1];
        }

        $isi['draf']['terverifikasi'] = false;

        $galat = $this->validator->periksa($isi, $templateId);

        if ($galat !== []) {
            throw new AlurVersiAcuanDitolak('isi_tidak_sah', 'Kode dokumen tidak sah: '.$galat[0], ['galat' => $galat]);
        }

        $bakuKode = fn (string $k): string => mb_strtoupper((string) preg_replace('/\s+/u', '', $k));

        foreach ($this->sumber->petaUntukTemplate($templateId, $organisasiId) as $peta) {
            if ($bakuKode((string) ($peta['kode_dokumen'] ?? '')) === $bakuKode($kodeDokumen)) {
                throw new AlurVersiAcuanDitolak('kode_dokumen_sudah_ada', "Kode dokumen {$kodeDokumen} sudah dipakai formulir lain untuk alat ini; sunting formulir itu, bukan membuat revisi baru.", status: 409);
            }
        }

        $dasarBaru = $templateId.'-'.Str::slug((string) preg_replace('/^SIDIK-FM-CAL-/i', '', $kodeDokumen), '-');

        if (SumberFormulir::paket($organisasiId, $dasarBaru) !== null) {
            throw new AlurVersiAcuanDitolak('kode_dokumen_sudah_ada', "Formulir {$dasarBaru} sudah ada.", status: 409);
        }

        return DB::transaction(function () use ($organisasiId, $dasarBaru, $kodeDokumen, $isi, $versiAsal, $oleh, $alasan): PaketAcuanVersi {
            $paket = PaketAcuan::create([
                'organization_id' => $organisasiId,
                'kode_profil' => SumberFormulir::kodePaket($dasarBaru),
                'nama' => 'Formulir '.$kodeDokumen,
                'skema_versi' => self::SKEMA_VERSI,
            ]);

            [$kanonik] = SumberFormulir::kanonik($isi);

            return $this->simpanDraf($paket, $kanonik, $versiAsal, $oleh, $alasan, 'revisi_baru');
        });
    }

    private function simpanDraf(PaketAcuan $paket, string $kanonik, PaketAcuanVersi $dasar, User $oleh, string $alasan, string $asal = 'studio_formulir'): PaketAcuanVersi
    {
        $nomor = 1 + (int) PaketAcuanVersi::query()->where('paket_acuan_id', $paket->id)
            ->where('jenis', PaketAcuanVersi::JENIS_BENTUK)->lockForUpdate()->max('nomor_versi');
        $shaDasar = $dasar->isi_sha256 ?? JsonKanonik::sha256((string) $dasar->isi);

        $versi = PaketAcuanVersi::create([
            'paket_acuan_id' => $paket->id,
            'organization_id' => $paket->organization_id,
            'jenis' => PaketAcuanVersi::JENIS_BENTUK,
            'nomor_versi' => $nomor,
            'status' => PaketAcuanVersi::STATUS_DRAF,
            'isi' => $kanonik,
            'skema_versi' => self::SKEMA_VERSI,
            'dasar_versi_id' => $dasar->id,
            'alasan' => $alasan,
            'rujukan' => [['jenis' => 'dasar', 'nilai' => 'versi #'.$dasar->id.' (v'.$dasar->nomor_versi.')', 'catatan' => 'sha256 '.$shaDasar]],
            'dibuat_oleh' => $oleh->id,
        ]);

        AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_DRAF, $oleh->id, $alasan,
            sumber: ['asal' => $asal, 'dasar_versi_id' => $dasar->id, 'dasar_nomor' => $dasar->nomor_versi, 'isi_sha256' => $shaDasar]);

        return $versi;
    }

    // ─── sunting ────────────────────────────────────────────────────────────

    /**
     * Ganti isi draf (seluruhnya atau hasil satu jalur). `$baseSha` = sha256 isi yang dilihat klien;
     * beda dengan isi sekarang = 409 (ada penyunting lain). Isi baru WAJIB lolos `ValidatorFormulir`.
     *
     * @param  array<string, mixed>  $isiBaru
     * @param  array{jalur: string, aksi: string}|null  $ubah  keterangan untuk jejak (null = ganti seluruh isi)
     */
    public function gantiIsi(PaketAcuanVersi $versi, User $oleh, array $isiBaru, string $baseSha, string $alasan, ?array $ubah = null, mixed $lama = null, mixed $baru = null): PaketAcuanVersi
    {
        return DB::transaction(function () use ($versi, $oleh, $isiBaru, $baseSha, $alasan, $ubah, $lama, $baru): PaketAcuanVersi {
            $v = $this->kunci($versi);
            $this->pastikanStatus($v, [PaketAcuanVersi::STATUS_DRAF], 'Hanya draf yang bisa disunting.');

            $shaSekarang = JsonKanonik::sha256((string) $v->isi);

            if (! hash_equals($shaSekarang, $baseSha)) {
                throw new AlurVersiAcuanDitolak('isi_berubah', 'Draf ini berubah sejak kamu membukanya; muat ulang dulu.', ['isi_sha256' => $shaSekarang], 409);
            }

            $templateId = (string) (($v->isiTerurai()['peta']['template_id'] ?? ''));
            $galat = $this->validator->periksa($isiBaru, $templateId !== '' ? $templateId : null);

            if ($galat !== []) {
                throw new AlurVersiAcuanDitolak('isi_tidak_sah', 'Isi formulir tidak sah: '.$galat[0], ['galat' => $galat]);
            }

            [$kanonik, $shaBaru] = SumberFormulir::kanonik($isiBaru);

            if ($shaBaru === $shaSekarang) {
                return $v;
            }

            $v->forceFill(['isi' => $kanonik, 'lock_versi' => (int) $v->lock_versi + 1])->save();

            $jalur = $ubah['jalur'] ?? 'isi';
            $potong = static fn (mixed $n): ?string => $n === null ? null : mb_substr(json_encode($n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) ?: '', 0, 2000);
            $segmen = explode('/', $jalur);
            $kolom = (string) array_pop($segmen);

            PaketAcuanSuntingan::create([
                'paket_acuan_versi_id' => $v->id,
                'lembar' => mb_substr($segmen[0] ?? $kolom, 0, 64),
                'kunci_baris' => count($segmen) > 1 ? mb_substr(implode('/', array_slice($segmen, 1)), 0, 128) : null,
                'kolom' => mb_substr($kolom, 0, 64),
                'nilai_lama' => $ubah === null ? $shaSekarang : $potong($lama),
                'nilai_baru' => $ubah === null ? $shaBaru : $potong($baru),
                'sumber' => PaketAcuanSuntingan::SUMBER_KETIK,
                'alasan' => $alasan,
                'user_id' => $oleh->id,
            ]);

            AlurVersiAcuan::catat($v, PaketAcuanLog::AKSI_SUNTING, PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DRAF, $oleh->id, $alasan,
                rincian: ['jalur' => $jalur, 'aksi' => $ubah['aksi'] ?? 'ganti_isi', 'isi_sha256_lama' => $shaSekarang, 'isi_sha256_baru' => $shaBaru]);

            return $v;
        });
    }

    /**
     * Terapkan satu perubahan per-jalur ("peta/sel/3/x") pada salinan isi.
     *
     * @param  array<string, mixed>  $isi
     * @return array{0: array<string, mixed>, 1: mixed} [isi baru, nilai lama]
     */
    public static function terapkanJalur(array $isi, string $jalur, string $aksi, mixed $nilai): array
    {
        $segmen = array_values(array_filter(explode('/', $jalur), static fn (string $s): bool => $s !== ''));

        if ($segmen === [] || ! in_array($segmen[0], ['peta', 'draf'], true)) {
            throw new AlurVersiAcuanDitolak('jalur_tidak_sah', 'Jalur harus diawali "peta/" atau "draf/", mis. peta/sel/3/x.');
        }

        $lama = null;
        $ref = &$isi;

        foreach ($segmen as $i => $s) {
            $akhir = $i === count($segmen) - 1;

            if (! is_array($ref)) {
                throw new AlurVersiAcuanDitolak('jalur_tidak_ada', "Jalur {$jalur} tidak ada (bagian \"{$s}\").");
            }

            $kunci = array_is_list($ref) && $ref !== [] ? (ctype_digit($s) ? (int) $s : null) : $s;

            if ($akhir && $aksi === 'tambah') {
                if (! is_array($ref[$kunci] ?? null) || ($ref[$kunci] !== [] && ! array_is_list($ref[$kunci]))) {
                    throw new AlurVersiAcuanDitolak('jalur_tidak_sah', "\"tambah\" hanya untuk daftar; {$jalur} bukan daftar.");
                }

                $ref[$kunci][] = $nilai;

                return [$isi, null];
            }

            if ($akhir) {
                $daftar = array_is_list($ref) && $ref !== [];
                $ada = $kunci !== null && array_key_exists($kunci, $ref);

                // Objek boleh menerima kunci baru; elemen daftar harus sudah ada (pakai "tambah" untuk menambah).
                if ($kunci === null || (! $ada && ($aksi === 'hapus' || $daftar))) {
                    throw new AlurVersiAcuanDitolak('jalur_tidak_ada', "Jalur {$jalur} tidak ada.");
                }

                $lama = $ref[$kunci] ?? null;

                if ($aksi === 'hapus') {
                    if ($daftar) {
                        array_splice($ref, (int) $kunci, 1);
                    } else {
                        unset($ref[$kunci]);
                    }
                } else {
                    $ref[$kunci] = $nilai;
                }

                return [$isi, $lama];
            }

            if ($kunci === null || ! array_key_exists($kunci, $ref)) {
                throw new AlurVersiAcuanDitolak('jalur_tidak_ada', "Jalur {$jalur} tidak ada (bagian \"{$s}\").");
            }

            $ref = &$ref[$kunci];
        }

        return [$isi, $lama];
    }

    // ─── alur ───────────────────────────────────────────────────────────────

    public function ajukan(PaketAcuanVersi $versi, User $oleh, string $alasan): PaketAcuanVersi
    {
        return DB::transaction(function () use ($versi, $oleh, $alasan): PaketAcuanVersi {
            $v = $this->kunci($versi);
            $this->pastikanStatus($v, [PaketAcuanVersi::STATUS_DRAF], 'Hanya draf yang bisa diajukan.');
            $this->pastikanIsiSah($v);

            $v->forceFill([
                'status' => PaketAcuanVersi::STATUS_DIAJUKAN,
                'isi_sha256' => JsonKanonik::sha256((string) $v->isi),
                'alasan' => $alasan,
                'diajukan_oleh' => $oleh->id,
                'diajukan_pada' => now(),
                'lock_versi' => (int) $v->lock_versi + 1,
            ])->save();

            AlurVersiAcuan::catat($v, PaketAcuanLog::AKSI_AJUKAN, PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN, $oleh->id, $alasan);

            return $v;
        });
    }

    public function simulasikan(PaketAcuanVersi $versi, User $oleh): SimulasiAcuan
    {
        $v = $versi->fresh(['paketAcuan']) ?? $versi;
        $this->pastikanStatus($v, [PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN], 'Hanya draf atau versi diajukan yang bisa disimulasikan.');

        $mulai = now();
        $sha = JsonKanonik::sha256((string) $v->isi);
        $hasil = $this->simulasi->jalankan($v);

        return DB::transaction(function () use ($v, $oleh, $sha, $mulai, $hasil): SimulasiAcuan {
            $v = $this->kunci($v);
            $this->pastikanStatus($v, [PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN], 'Status versi berubah selama simulasi berjalan.');

            $sim = SimulasiAcuan::create([
                'paket_acuan_versi_id' => $v->id,
                'organization_id' => $v->organization_id,
                'isi_sha256_saat_jalan' => $sha,
                'status' => SimulasiAcuan::STATUS_SELESAI,
                'ringkasan' => $hasil['ringkasan'],
                'laporan' => json_encode($hasil['laporan'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'dijalankan_oleh' => $oleh->id,
                'mulai' => $mulai,
                'selesai' => now(),
            ]);

            $v->forceFill(['simulasi_terakhir_id' => $sim->id])->save();

            AlurVersiAcuan::catat($v, PaketAcuanLog::AKSI_SIMULASI, $v->status, $v->status, $oleh->id,
                rincian: ['simulasi_id' => $sim->id, 'ringkasan' => $hasil['ringkasan']]);

            return $sim;
        });
    }

    /** @return array{simulasi: ?SimulasiAcuan, status: string} belum_ada|kedaluwarsa|terbaru */
    public static function statusSimulasi(PaketAcuanVersi $versi): array
    {
        $sim = $versi->simulasi_terakhir_id === null ? null : SimulasiAcuan::query()
            ->where('id', $versi->simulasi_terakhir_id)->where('paket_acuan_versi_id', $versi->id)->first();

        return match (true) {
            $sim === null => ['simulasi' => null, 'status' => 'belum_ada'],
            ! hash_equals($sim->isi_sha256_saat_jalan, JsonKanonik::sha256((string) $versi->isi)) => ['simulasi' => $sim, 'status' => 'kedaluwarsa'],
            default => ['simulasi' => $sim, 'status' => 'terbaru'],
        };
    }

    /**
     * Butir yang wajib diakui (alasan tertulis min. 10 karakter) menurut simulasi.
     *
     * @return list<string>
     */
    public static function butirWajibDiakui(SimulasiAcuan $sim): array
    {
        $r = $sim->ringkasan ?? [];
        $wajib = [];

        if ((int) ($r['sel_dihapus'] ?? 0) > 0) {
            $wajib[] = 'sel_dihapus';
        }

        if ((int) ($r['siap_pindai_dasar'] ?? 0) === 1 && (int) ($r['siap_pindai_baru'] ?? 0) === 0) {
            $wajib[] = 'jadi_tidak_siap_pindai';
        }

        return $wajib;
    }

    /**
     * draf|diajukan → aktif (mulai hari ini) atau terjadwal (mulai nanti). Simulasi terbaru WAJIB ada
     * dan `simulasiId` harus yang terakhir. Untuk sesi/pindai BARU; yang sudah berstempel tetap membaca
     * versi stempelnya.
     *
     * @param  array<string, string>  $pengakuan  butir => alasan
     */
    public function aktifkan(PaketAcuanVersi $versi, User $oleh, string $berlakuMulai, int $simulasiId, string $alasan, array $pengakuan = []): PaketAcuanVersi
    {
        $hasil = DB::transaction(function () use ($versi, $oleh, $berlakuMulai, $simulasiId, $alasan, $pengakuan): PaketAcuanVersi {
            $v = $this->kunci($versi);
            $this->pastikanStatus($v, [PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN], 'Hanya draf atau versi diajukan yang bisa diaktifkan.');
            $this->pastikanIsiSah($v);

            $mulai = CarbonImmutable::createFromFormat('!Y-m-d', $berlakuMulai);

            if ($mulai === false || $mulai->lt(CarbonImmutable::today())) {
                throw new AlurVersiAcuanDitolak('berlaku_mulai_lampau', 'Tanggal berlaku tidak boleh sebelum hari ini.');
            }

            ['simulasi' => $sim, 'status' => $statusSim] = self::statusSimulasi($v);

            if ($sim === null) {
                throw new AlurVersiAcuanDitolak('simulasi_belum_ada', 'Jalankan simulasi dulu; versi tidak boleh aktif sebelum dampaknya ditinjau.');
            }

            if ($statusSim === 'kedaluwarsa') {
                throw new AlurVersiAcuanDitolak('simulasi_kedaluwarsa', 'Isi versi berubah sesudah simulasi terakhir; jalankan simulasi ulang.');
            }

            if ((int) $sim->id !== $simulasiId) {
                throw new AlurVersiAcuanDitolak('simulasi_tidak_cocok', 'Simulasi yang kamu tinjau bukan simulasi terakhir versi ini; muat ulang dampaknya dulu.', ['simulasi_terakhir_id' => $sim->id]);
            }

            $kurang = array_values(array_filter(
                self::butirWajibDiakui($sim),
                static fn (string $b): bool => mb_strlen(trim((string) ($pengakuan[$b] ?? ''))) < 10,
            ));

            if ($kurang !== []) {
                throw new AlurVersiAcuanDitolak('pengakuan_wajib', 'Simulasi menunjukkan hal yang wajib diakui dengan alasan (min. 10 karakter): '.implode(', ', $kurang).'.', ['butir' => $kurang]);
            }

            $lain = PaketAcuanVersi::query()->where('paket_acuan_id', $v->paket_acuan_id)
                ->where('jenis', PaketAcuanVersi::JENIS_BENTUK)
                ->whereIn('status', [PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_TERJADWAL])
                ->where('id', '!=', $v->id)->lockForUpdate()->get();

            foreach ($lain as $l) {
                if ($l->berlaku_mulai !== null && $l->berlaku_mulai->gt($mulai)) {
                    throw new AlurVersiAcuanDitolak('rentang_bentrok', 'Versi #'.$l->id.' (v'.$l->nomor_versi.') berlaku mulai '.$l->berlaku_mulai->toDateString().'; versi baru harus mulai pada atau sesudahnya.');
                }
            }

            $segera = $mulai->isSameDay(CarbonImmutable::today());
            $dipensiunkan = [];

            if ($v->status === PaketAcuanVersi::STATUS_DRAF) {
                $v->forceFill([
                    'status' => PaketAcuanVersi::STATUS_DIAJUKAN,
                    'isi_sha256' => JsonKanonik::sha256((string) $v->isi),
                    'diajukan_oleh' => $oleh->id,
                    'diajukan_pada' => now(),
                ])->save();
                AlurVersiAcuan::catat($v, PaketAcuanLog::AKSI_AJUKAN, PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN, $oleh->id, $alasan,
                    rincian: ['jalur' => AlurVersiAcuan::JALUR_SATU_ORANG]);
            }

            if ($segera) {
                foreach ($lain as $l) {
                    $sampai = $l->berlaku_mulai !== null && $l->berlaku_mulai->gte($mulai) ? $mulai : $mulai->subDay();
                    $l->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => $sampai->toDateString()])->save();
                    AlurVersiAcuan::catat($l, PaketAcuanLog::AKSI_PENSIUN, PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_PENSIUN, $oleh->id,
                        'Digantikan versi #'.$v->id.' (v'.$v->nomor_versi.') mulai '.$mulai->toDateString().'.',
                        rincian: ['digantikan_oleh' => $v->id, 'berlaku_sampai' => $sampai->toDateString()]);
                    $dipensiunkan[] = $l->id;
                }
            }

            $ke = $segera ? PaketAcuanVersi::STATUS_AKTIF : PaketAcuanVersi::STATUS_TERJADWAL;
            $dari = $v->status;

            $v->forceFill([
                'status' => $ke,
                'berlaku_mulai' => $mulai->toDateString(),
                'berlaku_sampai' => null,
                'disahkan_oleh' => $oleh->id,
                'disahkan_pada' => now(),
                'catatan_keputusan' => $alasan,
                'lock_versi' => (int) $v->lock_versi + 1,
            ])->save();

            AlurVersiAcuan::catat($v, PaketAcuanLog::AKSI_SAHKAN, $dari, $ke, $oleh->id, $alasan, rincian: [
                'berlaku_mulai' => $mulai->toDateString(),
                'simulasi_id' => $sim->id,
                'simulasi_isi_sha256' => $sim->isi_sha256_saat_jalan,
                'ringkasan_simulasi' => $sim->ringkasan,
                'pengakuan' => array_intersect_key($pengakuan, array_flip(self::butirWajibDiakui($sim))),
                'versi_dipensiunkan' => $dipensiunkan,
                'jalur' => AlurVersiAcuan::JALUR_SATU_ORANG,
            ]);

            return $v;
        });

        $this->sumber->lupakan();

        return $hasil;
    }

    /** draf → dibuang, diajukan → ditolak. */
    public function tolak(PaketAcuanVersi $versi, User $oleh, string $alasan): PaketAcuanVersi
    {
        return DB::transaction(function () use ($versi, $oleh, $alasan): PaketAcuanVersi {
            $v = $this->kunci($versi);
            $this->pastikanStatus($v, [PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN], 'Hanya draf atau versi diajukan yang bisa ditolak.');

            $dari = $v->status;
            $ke = $dari === PaketAcuanVersi::STATUS_DRAF ? PaketAcuanVersi::STATUS_DIBUANG : PaketAcuanVersi::STATUS_DITOLAK;

            $v->forceFill([
                'status' => $ke,
                'ditolak_oleh' => $oleh->id,
                'ditolak_pada' => now(),
                'catatan_keputusan' => $alasan,
                'lock_versi' => (int) $v->lock_versi + 1,
            ])->save();

            AlurVersiAcuan::catat($v, $ke === PaketAcuanVersi::STATUS_DIBUANG ? PaketAcuanLog::AKSI_BUANG : PaketAcuanLog::AKSI_TOLAK, $dari, $ke, $oleh->id, $alasan);

            return $v;
        });
    }

    /**
     * aktif|terjadwal → ditarik: formulir ini berhenti dilayani dari DB (berkas repo, bila ada, jadi
     * cadangannya; revisi yang hanya ada di DB berhenti terpilih). Versi tidak dihapus, pindai berstempel
     * tetap terbaca.
     */
    public function tarik(PaketAcuanVersi $versi, User $oleh, string $alasan): PaketAcuanVersi
    {
        $hasil = DB::transaction(function () use ($versi, $oleh, $alasan): PaketAcuanVersi {
            $v = $this->kunci($versi);
            $this->pastikanStatus($v, [PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_TERJADWAL], 'Hanya versi aktif atau terjadwal yang bisa ditarik.');

            $dari = $v->status;
            $v->forceFill([
                'status' => PaketAcuanVersi::STATUS_DITARIK,
                'berlaku_sampai' => now()->toDateString(),
                'ditolak_oleh' => $oleh->id,
                'ditolak_pada' => now(),
                'catatan_keputusan' => $alasan,
                'lock_versi' => (int) $v->lock_versi + 1,
            ])->save();

            AlurVersiAcuan::catat($v, PaketAcuanLog::AKSI_TOLAK, $dari, PaketAcuanVersi::STATUS_DITARIK, $oleh->id, $alasan, rincian: ['aksi' => 'tarik']);

            return $v;
        });

        $this->sumber->lupakan();

        return $hasil;
    }

    // ─── penunjang ──────────────────────────────────────────────────────────

    private function pastikanIsiSah(PaketAcuanVersi $v): void
    {
        try {
            $isi = $v->isiTerurai();
        } catch (\Throwable) {
            throw new AlurVersiAcuanDitolak('isi_tidak_sah', 'Isi versi tidak terbaca sebagai JSON.');
        }

        $galat = $this->validator->periksa($isi, (string) ($isi['peta']['template_id'] ?? '') ?: null);

        if ($galat !== []) {
            throw new AlurVersiAcuanDitolak('isi_tidak_sah', 'Isi formulir tidak sah: '.$galat[0], ['galat' => $galat]);
        }
    }

    /** Kunci paket dulu, baru versi — urutan yang sama dengan `AlurVersiAcuan`. */
    private function kunci(PaketAcuanVersi $versi): PaketAcuanVersi
    {
        $paketId = PaketAcuanVersi::query()->whereKey($versi->id)->value('paket_acuan_id');

        PaketAcuan::withTrashed()->whereKey($paketId)->lockForUpdate()->first();

        return PaketAcuanVersi::query()->with('paketAcuan')->lockForUpdate()->findOrFail($versi->id);
    }

    /** @param list<string> $boleh */
    private function pastikanStatus(PaketAcuanVersi $v, array $boleh, string $pesan): void
    {
        if ($v->jenis !== PaketAcuanVersi::JENIS_BENTUK) {
            throw new AlurVersiAcuanDitolak('jenis_tidak_didukung', 'Alur ini hanya untuk versi bentuk formulir.');
        }

        if (! in_array($v->status, $boleh, true)) {
            throw new AlurVersiAcuanDitolak('status_tidak_sesuai', $pesan.' Status sekarang: '.$v->status.'.', ['status' => $v->status]);
        }
    }
}
