<?php

namespace App\Services\Ocr\Formulir;

use App\Models\PaketAcuan;
use App\Models\PaketAcuanVersi;
use App\Services\Ocr\TemplateLembarKerja;
use App\Support\JsonKanonik;
use JsonException;

/**
 * Dari mana formulir asli (peta + draf) dibaca: versi AKTIF di database (Studio Formulir),
 * dengan berkas repo `database/ocr-templates/asli/` sebagai cadangan.
 *
 * Satu formulir = satu paket `paket_acuan` berkode `formulir.{dasar}` ({dasar} = nama berkas peta
 * tanpa `.peta.json`, mis. `formulir.anak_timbangan-0541`), versinya `jenis = bentuk`. `isi` =
 * `{"peta": {...}, "draf": {...}}` — peta DAN draf yang dirujuknya satu paket, supaya satu versi
 * lengkap dan bisa dibaca ulang kapan pun walau berkas repo berubah.
 *
 * Aturan baca (per organisasi):
 *  - dasar yang punya versi aktif/terjadwal-yang-sudah-berlaku di DB → DB menang;
 *  - dasar tanpa versi berlaku (belum diimpor, atau semua versinya draf/ditarik) → berkas repo;
 *  - dasar yang HANYA ada di DB (revisi baru dengan kode_dokumen baru) → ikut, selama `template_id`
 *    isinya cocok. Semua revisi tetap terpilih lewat `FormulirAsli::pilihPeta` (kode_dokumen).
 *
 * Kelas ini didaftarkan `scoped` (lihat AppServiceProvider): cache per permintaan, tidak lintas.
 */
class SumberFormulir
{
    public const AWALAN = 'formulir.';

    /** Kunci penanda di array peta hasil baca; tidak pernah ditulis ke berkas/DB. */
    public const PENANDA = '__formulir';

    /** @var array<int, array<string, array{id: int, sha: ?string, nomor: int}>> */
    private array $metaAktif = [];

    /** @var array<int, array{peta: array<string, mixed>, draf: array<string, mixed>}|null> */
    private array $isiMemo = [];

    public static function kodePaket(string $dasar): string
    {
        return self::AWALAN.$dasar;
    }

    public static function dasarDariKode(string $kodePaket): ?string
    {
        return str_starts_with($kodePaket, self::AWALAN) ? substr($kodePaket, strlen(self::AWALAN)) : null;
    }

    public static function folderAsli(): string
    {
        return TemplateLembarKerja::folderTemplate().'/asli';
    }

    /** Lupakan cache (dipanggil setelah versi diaktifkan/ditarik di permintaan yang sama). */
    public function lupakan(): void
    {
        $this->metaAktif = [];
        $this->isiMemo = [];
    }

    /**
     * Dasar semua berkas peta yang ada di repo.
     *
     * @return list<string>
     */
    public function dasarBerkas(): array
    {
        $daftar = [];

        foreach (glob(self::folderAsli().'/*.peta.json') ?: [] as $jalur) {
            $daftar[] = basename($jalur, '.peta.json');
        }

        sort($daftar, SORT_NATURAL);

        return $daftar;
    }

    /**
     * Peta berkas repo untuk satu dasar (tanpa drafnya).
     *
     * @return array<string, mixed>|null
     */
    public function petaBerkas(string $dasar): ?array
    {
        if (preg_match('/^[A-Za-z0-9_.\-]+$/', $dasar) !== 1) {
            return null;
        }

        $jalur = self::folderAsli().'/'.$dasar.'.peta.json';

        if (! is_file($jalur)) {
            return null;
        }

        $peta = json_decode((string) file_get_contents($jalur), true);

        return is_array($peta) ? $peta : null;
    }

    /**
     * Peta + draf berkas repo sebagai bundel isi paket, atau null (peta/draf tidak terbaca).
     *
     * @return array{peta: array<string, mixed>, draf: array<string, mixed>}|null
     */
    public function bundelBerkas(string $dasar): ?array
    {
        $peta = $this->petaBerkas($dasar);

        if ($peta === null || ! is_string($peta['draf'] ?? null)) {
            return null;
        }

        $jalurDraf = self::folderAsli().'/'.basename($peta['draf']);

        if (! is_file($jalurDraf)) {
            return null;
        }

        $draf = json_decode((string) file_get_contents($jalurDraf), true);

        return is_array($draf) ? ['peta' => $peta, 'draf' => $draf] : null;
    }

    /**
     * Semua peta milik satu template untuk organisasi ini (DB menang, berkas cadangan).
     *
     * Tiap peta membawa `PENANDA` = `['versi_id' => ?int, 'sha' => ?string, 'draf' => ?array]`;
     * `draf` terisi bila berasal dari DB (berkas: drafnya dibaca `FormulirAsli::muatDraf`).
     *
     * @return list<array<string, mixed>>
     */
    public function petaUntukTemplate(string $templateId, ?int $organisasiId): array
    {
        $hasil = [];
        $dipakai = [];
        $meta = $organisasiId === null ? [] : $this->meta($organisasiId);

        foreach ($this->dasarBerkas() as $dasar) {
            if (! str_starts_with($dasar, $templateId.'-')) {
                continue;
            }

            $db = isset($meta[self::kodePaket($dasar)]) ? $this->isi($meta[self::kodePaket($dasar)]['id']) : null;

            if ($db !== null && ($db['peta']['template_id'] ?? null) === $templateId) {
                $hasil[$dasar] = $this->bungkus($db, $meta[self::kodePaket($dasar)]);
                $dipakai[$dasar] = true;

                continue;
            }

            $peta = $this->petaBerkas($dasar);

            if ($peta !== null && ($peta['template_id'] ?? null) === $templateId && is_string($peta['draf'] ?? null)) {
                $peta[self::PENANDA] = ['versi_id' => null, 'sha' => null, 'draf' => null];
                $hasil[$dasar] = $peta;
            }
        }

        foreach ($meta as $kodePaket => $m) {
            $dasar = self::dasarDariKode($kodePaket);

            if ($dasar === null || isset($dipakai[$dasar]) || isset($hasil[$dasar]) || ! str_starts_with($dasar, $templateId.'-')) {
                continue;
            }

            $db = $this->isi($m['id']);

            if ($db !== null && ($db['peta']['template_id'] ?? null) === $templateId) {
                $hasil[$dasar] = $this->bungkus($db, $m);
            }
        }

        uksort($hasil, static fn (string $a, string $b): int => strnatcmp($a, $b));

        return array_values($hasil);
    }

    /**
     * Peta dari SATU versi tertentu (stempel pindai/sesi lama), selama milik organisasi itu,
     * berjenis bentuk, dan template-nya cocok. Status versi tidak dilihat: versi pensiun/ditarik
     * tetap terbaca — itu gunanya stempel.
     *
     * @return array<string, mixed>|null
     */
    public function petaDariVersi(int $versiId, ?int $organisasiId, string $templateId): ?array
    {
        if ($organisasiId === null) {
            return null;
        }

        $versi = PaketAcuanVersi::query()
            ->select(['id', 'organization_id', 'jenis', 'isi_sha256'])
            ->whereKey($versiId)
            ->where('organization_id', $organisasiId)
            ->where('jenis', PaketAcuanVersi::JENIS_BENTUK)
            ->first();

        if ($versi === null) {
            return null;
        }

        $isi = $this->isi($versiId);

        if ($isi === null || ($isi['peta']['template_id'] ?? null) !== $templateId) {
            return null;
        }

        return $this->bungkus($isi, ['id' => $versiId, 'sha' => $versi->isi_sha256, 'nomor' => 0]);
    }

    /**
     * Versi yang berlaku sekarang untuk satu paket (aktif, atau terjadwal yang tanggalnya sudah tiba).
     */
    public function versiBerlaku(int $organisasiId, string $kodePaket): ?PaketAcuanVersi
    {
        $m = $this->meta($organisasiId)[$kodePaket] ?? null;

        return $m === null ? null : PaketAcuanVersi::query()->find($m['id']);
    }

    /**
     * @param  array{peta: array<string, mixed>, draf: array<string, mixed>}  $isi
     * @param  array{id: int, sha: ?string, nomor: int}  $meta
     * @return array<string, mixed>
     */
    private function bungkus(array $isi, array $meta): array
    {
        $peta = $isi['peta'];
        $peta[self::PENANDA] = [
            'versi_id' => $meta['id'],
            'sha' => $meta['sha'],
            'draf' => $isi['draf'],
        ];

        return $peta;
    }

    /**
     * Metadata versi berlaku per kode paket untuk satu organisasi — satu query tanpa kolom `isi`.
     *
     * @return array<string, array{id: int, sha: ?string, nomor: int}>
     */
    private function meta(int $organisasiId): array
    {
        if (isset($this->metaAktif[$organisasiId])) {
            return $this->metaAktif[$organisasiId];
        }

        $baris = PaketAcuanVersi::query()
            ->join('paket_acuan', 'paket_acuan.id', '=', 'paket_acuan_versi.paket_acuan_id')
            ->where('paket_acuan_versi.organization_id', $organisasiId)
            ->where('paket_acuan_versi.jenis', PaketAcuanVersi::JENIS_BENTUK)
            ->whereIn('paket_acuan_versi.status', [PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_TERJADWAL])
            ->whereDate('paket_acuan_versi.berlaku_mulai', '<=', now()->toDateString())
            ->whereNull('paket_acuan.deleted_at')
            ->where('paket_acuan.kode_profil', 'like', self::AWALAN.'%')
            ->orderBy('paket_acuan_versi.berlaku_mulai')
            ->orderBy('paket_acuan_versi.nomor_versi')
            ->get(['paket_acuan_versi.id', 'paket_acuan_versi.isi_sha256', 'paket_acuan_versi.nomor_versi', 'paket_acuan.kode_profil']);

        $hasil = [];

        foreach ($baris as $b) {
            // Urut menaik: yang terakhir (mulai terbaru, nomor terbesar) menimpa.
            $hasil[(string) $b->kode_profil] = [
                'id' => (int) $b->id,
                'sha' => $b->isi_sha256,
                'nomor' => (int) $b->nomor_versi,
            ];
        }

        return $this->metaAktif[$organisasiId] = $hasil;
    }

    /**
     * Isi satu versi sebagai `{peta, draf}`; null bila isinya rusak (jatuh ke berkas, bukan angka karangan).
     *
     * @return array{peta: array<string, mixed>, draf: array<string, mixed>}|null
     */
    private function isi(int $versiId): ?array
    {
        if (array_key_exists($versiId, $this->isiMemo)) {
            return $this->isiMemo[$versiId];
        }

        $teks = PaketAcuanVersi::query()->whereKey($versiId)->value('isi');

        try {
            $isi = is_string($teks) ? json_decode($teks, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $isi = null;
        }

        $sah = is_array($isi) && is_array($isi['peta'] ?? null) && is_array($isi['draf'] ?? null);

        return $this->isiMemo[$versiId] = $sah ? ['peta' => $isi['peta'], 'draf' => $isi['draf']] : null;
    }

    /** Byte kanonik + sha256 sebuah bundel. @return array{0: string, 1: string} */
    public static function kanonik(array $bundel): array
    {
        $kanonik = JsonKanonik::serialisasi($bundel);

        return [$kanonik, JsonKanonik::sha256($kanonik)];
    }

    /** Paket formulir milik organisasi (termasuk yang soft delete) — null bila belum ada. */
    public static function paket(int $organisasiId, string $dasar): ?PaketAcuan
    {
        return PaketAcuan::withTrashed()
            ->where('organization_id', $organisasiId)
            ->where('kode_profil', self::kodePaket($dasar))
            ->first();
    }
}
