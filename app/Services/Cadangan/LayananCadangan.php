<?php

namespace App\Services\Cadangan;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Cadangan: dump -> enkripsi -> unggah (+ sidecar sha256) -> retensi.
 * Penguncian dan pencatatan status dilakukan pemanggil (`db:cadangkan`).
 */
final class LayananCadangan
{
    private const POLA = '~^(?<dir>.+)/(?<dasar>sidik-(?<tgl>\d{8})-\d{6})\.sql\.gz(?:\.enc)?(?:\.sha256)?$~';

    /**
     * @return array{kunci: string, ukuran: int, sha256: string, tabel: int, baris: int, terenkripsi: bool, per_tabel: array<string,int>}
     */
    public function buatDanUnggah(?string $koneksi = null): array
    {
        if (! StatusCadangan::diskAwet() && ! config('cadangan.izinkan_lokal')) {
            throw new RuntimeException('Disk cadangan tidak awet (ARSIP_DRIVER=local): berkas hilang tiap deploy. Setel ARSIP_DRIVER=s3 (R2), atau pakai --izinkan-lokal hanya untuk uji/lokal.');
        }
        $disk = Storage::disk((string) config('cadangan.disk'));
        $tmp = $this->tmp();
        $tmpEnc = $tmp.'.enc';

        try {
            $enkripsier = KriptoCadangan::enkripsier(config('cadangan.kunci'));
            $hasil = (new PembuangSql($koneksi))->buang($tmp, (array) config('cadangan.tanpa_data'));

            KriptoCadangan::enkripsi($tmp, $tmpEnc, $enkripsier);
            $sumber = $tmpEnc;
            $ekstensi = '.sql.gz.enc';

            $sha = hash_file('sha256', $sumber);
            $ukuran = (int) filesize($sumber);
            $waktu = Carbon::now('Asia/Jakarta');
            $dasar = trim((string) config('cadangan.awalan'), '/').'/'.$waktu->format('Y/m').'/sidik-'.$waktu->format('Ymd-His');
            $kunci = $dasar.$ekstensi;

            $h = fopen($sumber, 'rb');
            try {
                if (! $disk->writeStream($kunci, $h)) {
                    throw new RuntimeException('Unggah ke disk arsip gagal.');
                }
            } finally {
                if (is_resource($h)) {
                    fclose($h);
                }
            }

            if ($disk->size($kunci) !== $ukuran) {
                $disk->delete($kunci);
                throw new RuntimeException('Ukuran berkas di disk arsip tidak sama dengan yang diunggah.');
            }
            $disk->put($kunci.'.sha256', $sha.'  '.basename($kunci)."\n");

            return [
                'kunci' => $kunci, 'ukuran' => $ukuran, 'sha256' => $sha,
                'tabel' => $hasil['tabel'], 'baris' => $hasil['baris'],
                'terenkripsi' => true, 'per_tabel' => $hasil['per_tabel'],
            ];
        } finally {
            @unlink($tmp);
            @unlink($tmpEnc);
        }
    }

    /**
     * Tulis cadangan ke berkas lokal tanpa unggah/retensi/status (migrasi).
     *
     * @return array{ukuran: int, sha256: string, tabel: int, baris: int, terenkripsi: bool}
     */
    public function buatKeBerkas(string $tujuan, ?string $koneksi, bool $enkripsi): array
    {
        $tmp = $this->tmp();
        try {
            $hasil = (new PembuangSql($koneksi))->buang($tmp, (array) config('cadangan.tanpa_data'));
            if ($enkripsi) {
                KriptoCadangan::enkripsi($tmp, $tujuan, KriptoCadangan::enkripsier(config('cadangan.kunci')));
            } elseif (! @copy($tmp, $tujuan)) {
                throw new RuntimeException('Tidak bisa menulis ke berkas tujuan.');
            }

            return ['ukuran' => (int) filesize($tujuan), 'sha256' => hash_file('sha256', $tujuan),
                'tabel' => $hasil['tabel'], 'baris' => $hasil['baris'], 'terenkripsi' => $enkripsi];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Simpan salinan terbaru tiap hari (N hari terakhir yang punya cadangan)
     * dan terbaru tiap bulan (N bulan terakhir). Hanya menyentuh berkas
     * bernama `sidik-YYYYMMDD-HHMMSS.sql.gz[.enc][.sha256]` di bawah awalan.
     *
     * @return array{dihapus: int, disimpan: int}
     */
    public function terapkanRetensi(): array
    {
        $disk = Storage::disk((string) config('cadangan.disk'));
        $awalan = trim((string) config('cadangan.awalan'), '/');

        /** @var array<string, list<string>> $kelompok dasar => berkas */
        $kelompok = [];
        foreach ($disk->allFiles($awalan) as $berkas) {
            if (str_starts_with($berkas, $awalan.'/') && preg_match(self::POLA, $berkas, $m)) {
                $kelompok[$m['dir'].'/'.$m['dasar']][] = $berkas;
            }
        }

        // Urut dari terbaru berdasarkan nama dasar (tanggal-jam).
        uksort($kelompok, fn ($a, $b) => strcmp(basename($b), basename($a)));

        $simpanHari = $simpanBulan = $pakai = [];
        foreach (array_keys($kelompok) as $dasar) {
            $tgl = substr(basename($dasar), 6, 8);
            $bln = substr($tgl, 0, 6);
            if (! isset($simpanHari[$tgl]) && count($simpanHari) < (int) config('cadangan.simpan_harian')) {
                $simpanHari[$tgl] = true;
                $pakai[$dasar] = true;
            }
            if (! isset($simpanBulan[$bln]) && count($simpanBulan) < (int) config('cadangan.simpan_bulanan')) {
                $simpanBulan[$bln] = true;
                $pakai[$dasar] = true;
            }
        }

        $hapus = 0;
        foreach ($kelompok as $dasar => $berkas) {
            if (isset($pakai[$dasar])) {
                continue;
            }
            foreach ($berkas as $b) {
                if ($disk->delete($b)) {
                    $hapus++;
                }
            }
        }

        return ['dihapus' => $hapus, 'disimpan' => count($pakai)];
    }

    private function tmp(): string
    {
        $p = tempnam(sys_get_temp_dir(), 'sidikdb');
        if ($p === false) {
            throw new RuntimeException('Tidak bisa membuat berkas sementara.');
        }

        return $p;
    }
}
