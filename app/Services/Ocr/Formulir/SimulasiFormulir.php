<?php

namespace App\Services\Ocr\Formulir;

use App\Models\Equipment;
use App\Models\PaketAcuanVersi;
use App\Models\WorksheetScan;
use App\Services\Ocr\FormulirAsli;
use App\Support\JsonKanonik;

/**
 * Simulasi dampak sebuah versi formulir — TANPA menghitung angka kalibrasi apa pun.
 *
 * Membandingkan bentuk versi ini dengan versi yang berlaku sekarang (titik sel, isian, centang,
 * kotak draf), membangun template dari keduanya lewat jalur yang sama dengan yang melayani HP
 * (`FormulirAsli::cari` dengan stempel), lalu menghitung pindai/sesi yang terkait formulir ini:
 * yang berstempel versi lama TETAP membaca versi lamanya; yang tanpa stempel akan mengikuti
 * versi baru bila dibaca ulang.
 */
class SimulasiFormulir
{
    private const MAKS_RINCIAN = 200;

    public function __construct(private readonly FormulirAsli $formulirAsli) {}

    /**
     * @return array{ringkasan: array<string, int>, laporan: array<string, mixed>}
     */
    public function jalankan(PaketAcuanVersi $versi): array
    {
        $baru = $versi->isiTerurai();
        $templateId = (string) ($baru['peta']['template_id'] ?? '');
        $kodePaket = (string) $versi->paketAcuan?->kode_profil;
        $dasar = app(SumberFormulir::class)->versiBerlaku((int) $versi->organization_id, $kodePaket)
            ?? ($versi->dasar_versi_id === null ? null : PaketAcuanVersi::query()->find($versi->dasar_versi_id));
        $lama = $dasar?->isiTerurai();

        $selisih = $lama === null
            ? ['sel_ditambah' => [], 'sel_dihapus' => [], 'titik_bergeser' => [], 'isian_berubah' => [], 'centang_berubah' => [], 'kotak_draf_berubah' => []]
            : $this->bandingkan($lama, $baru);

        $kodeDrafLama = (string) ($lama['draf']['kode_dokumen'] ?? $baru['draf']['kode_dokumen'] ?? '');
        $pindai = WorksheetScan::query()
            ->where('organization_id', $versi->organization_id)
            ->where('template_id', $templateId)
            ->where('hasil->kode_dokumen', $kodeDrafLama);
        $total = (clone $pindai)->count();
        $berstempelDasar = $dasar === null ? 0 : (clone $pindai)->where('formulir_versi_id', $dasar->id)->count();
        $tanpaStempel = (clone $pindai)->whereNull('formulir_versi_id')->count();
        $sesi = (clone $pindai)->whereNotNull('calibration_session_id')->distinct()->count('calibration_session_id');

        $ringkasan = [
            'sel_ditambah' => count($selisih['sel_ditambah']),
            'sel_dihapus' => count($selisih['sel_dihapus']),
            'titik_bergeser' => count($selisih['titik_bergeser']),
            'isian_berubah' => count($selisih['isian_berubah']),
            'centang_berubah' => count($selisih['centang_berubah']),
            'kotak_draf_berubah' => count($selisih['kotak_draf_berubah']),
            'kode_dokumen_berubah' => (int) (($lama['peta']['kode_dokumen'] ?? null) !== ($baru['peta']['kode_dokumen'] ?? null)),
            'siap_pindai_dasar' => (int) $this->siap($templateId, (int) $versi->organization_id, $dasar?->id),
            'siap_pindai_baru' => (int) $this->siap($templateId, (int) $versi->organization_id, $versi->id),
            'pindai_terkait' => $total,
            'pindai_berstempel_dasar' => $berstempelDasar,
            'pindai_tanpa_stempel' => $tanpaStempel,
            'sesi_terkait' => $sesi,
        ];

        return [
            'ringkasan' => $ringkasan,
            'laporan' => [
                'dasar_versi_id' => $dasar?->id,
                'dasar_isi_sha256' => $dasar === null ? null : ($dasar->isi_sha256 ?? JsonKanonik::sha256((string) $dasar->isi)),
                'selisih' => array_map(static fn (array $d): array => array_slice($d, 0, self::MAKS_RINCIAN), $selisih),
                'catatan' => 'Pindai/sesi yang sudah berstempel versi tetap dibaca dengan versi stempelnya; versi baru berlaku untuk pembacaan baru.',
            ],
        ];
    }

    private function siap(string $templateId, int $organisasiId, ?int $versiId): bool
    {
        if ($versiId === null) {
            return false;
        }

        $hasil = $this->formulirAsli->cari($templateId, new Equipment(['organization_id' => $organisasiId]), null, null, $versiId);

        return is_array($hasil) && ($hasil['siap_pindai'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $lama
     * @param  array<string, mixed>  $baru
     * @return array<string, list<string>>
     */
    private function bandingkan(array $lama, array $baru): array
    {
        $sel = $this->selisihTitik($lama['peta']['sel'] ?? [], $baru['peta']['sel'] ?? [], static fn (array $e): string => (string) ($e['kunci'] ?? ''));
        $isian = $this->selisihTitik($lama['peta']['isian'] ?? [], $baru['peta']['isian'] ?? [], static fn (array $e): string => (string) ($e['kode'] ?? ''));
        $centang = $this->selisihTitik(
            $lama['peta']['centang'] ?? [],
            $baru['peta']['centang'] ?? [],
            static fn (array $e): string => ($e['kode'] ?? '').'|'.($e['baris_ke'] ?? '').'|'.($e['pilihan'] ?? ''),
        );

        $kotak = [];

        foreach (['sel', 'kotak_centang', 'isian_berlabel', 'jangkar_teks'] as $daftar) {
            $a = array_map(static fn ($k): string => JsonKanonik::serialisasi($k), $lama['draf'][$daftar] ?? []);
            $b = array_map(static fn ($k): string => JsonKanonik::serialisasi($k), $baru['draf'][$daftar] ?? []);

            foreach (array_diff($a, $b) as $k) {
                $kotak[] = "draf.{$daftar}: hilang/berubah ".mb_substr($k, 0, 120);
            }

            foreach (array_diff($b, $a) as $k) {
                $kotak[] = "draf.{$daftar}: baru/berubah ".mb_substr($k, 0, 120);
            }
        }

        return [
            'sel_ditambah' => $sel['tambah'],
            'sel_dihapus' => $sel['hapus'],
            'titik_bergeser' => $sel['geser'],
            'isian_berubah' => [...$isian['tambah'], ...$isian['hapus'], ...$isian['geser']],
            'centang_berubah' => [...$centang['tambah'], ...$centang['hapus'], ...$centang['geser']],
            'kotak_draf_berubah' => $kotak,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $a
     * @param  list<array<string, mixed>>  $b
     * @param  callable(array<string, mixed>): string  $kunci
     * @return array{tambah: list<string>, hapus: list<string>, geser: list<string>}
     */
    private function selisihTitik(array $a, array $b, callable $kunci): array
    {
        $petaA = [];
        $petaB = [];

        foreach ($a as $e) {
            $petaA[$kunci($e)] = $e;
        }

        foreach ($b as $e) {
            $petaB[$kunci($e)] = $e;
        }

        $hasil = ['tambah' => [], 'hapus' => [], 'geser' => []];

        foreach ($petaB as $k => $e) {
            if (! isset($petaA[$k])) {
                $hasil['tambah'][] = $k;
            } elseif (abs((float) ($e['x'] ?? 0) - (float) ($petaA[$k]['x'] ?? 0)) > 1e-9
                || abs((float) ($e['y'] ?? 0) - (float) ($petaA[$k]['y'] ?? 0)) > 1e-9
                || ($e['sumber_kotak'] ?? null) !== ($petaA[$k]['sumber_kotak'] ?? null)) {
                $hasil['geser'][] = $k;
            }
        }

        foreach (array_diff_key($petaA, $petaB) as $k => $_) {
            $hasil['hapus'][] = $k;
        }

        return $hasil;
    }
}
