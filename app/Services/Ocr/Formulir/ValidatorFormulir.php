<?php

namespace App\Services\Ocr\Formulir;

/**
 * Pemeriksa bentuk isi versi formulir (`{peta, draf}`) sebelum disimpan Studio.
 *
 * Menolak yang PASTI salah (kunci wajib hilang, tipe salah, koordinat di luar 0..1, kotak
 * kembar/berukuran nol, kunci sel kembar), dengan pesan Indonesia yang menyebut jalurnya.
 * Tidak menebak dan tidak memperbaiki: yang tidak dikenali dibiarkan (peta nyata membawa
 * `_catatan`, `_cara`, `abaikan`, dll). Tidak menyentuh perhitungan apa pun.
 *
 * Toleransi tepi kotak draf: hasil skrip PDF kadang melewati 1,0 sepersekian (pembulatan).
 */
final class ValidatorFormulir
{
    public const MAKS_GALAT = 50;

    private const TOLERANSI = 0.01;

    /** @var list<string> */
    private array $galat = [];

    /**
     * @param  array<string, mixed>  $isi
     * @return list<string> kosong = sah
     */
    public function periksa(array $isi, ?string $templateIdWajib = null): array
    {
        $this->galat = [];

        $peta = $isi['peta'] ?? null;
        $draf = $isi['draf'] ?? null;

        if (! is_array($peta) || array_is_list($peta) && $peta !== []) {
            $this->tambah('isi.peta', 'harus berupa objek (peta pemetaan titik → kunci).');
        }

        if (! is_array($draf) || array_is_list($draf) && $draf !== []) {
            $this->tambah('isi.draf', 'harus berupa objek (draf kotak formulir).');
        }

        if ($this->galat === []) {
            $this->peta($peta, $templateIdWajib);
            $this->draf($draf);
        }

        return array_slice($this->galat, 0, self::MAKS_GALAT);
    }

    /** @param array<string, mixed> $peta */
    private function peta(array $peta, ?string $templateIdWajib): void
    {
        $templateId = $peta['template_id'] ?? null;

        if (! is_string($templateId) || preg_match('/^[a-z0-9_]+$/', $templateId) !== 1) {
            $this->tambah('peta.template_id', 'wajib teks huruf kecil/angka/garis bawah (kode profil alat).');
        } elseif ($templateIdWajib !== null && $templateId !== $templateIdWajib) {
            $this->tambah('peta.template_id', "tidak boleh diubah (harus \"{$templateIdWajib}\", diisi \"{$templateId}\").");
        }

        $kode = $peta['kode_dokumen'] ?? null;

        if (! is_string($kode) || preg_match('/^SIDIK-FM-CAL-[0-9A-Za-z.]+(_Rev\.\d+)?$/', trim($kode)) !== 1 || mb_strlen($kode) > 40) {
            $this->tambah('peta.kode_dokumen', 'wajib berbentuk SIDIK-FM-CAL-<nomor>[_Rev.<n>] (maks 40 karakter), mis. SIDIK-FM-CAL-0541_Rev.1.');
        }

        if (! is_string($peta['draf'] ?? null) || $peta['draf'] === '') {
            $this->tambah('peta.draf', 'wajib teks nama draf.');
        }

        if (isset($peta['sumber_sha256']) && (! is_string($peta['sumber_sha256']) || preg_match('/^[0-9a-f]{64}$/', $peta['sumber_sha256']) !== 1)) {
            $this->tambah('peta.sumber_sha256', 'harus 64 karakter heksadesimal huruf kecil.');
        }

        foreach (['terverifikasi', 'perlu_konfirmasi_lab', 'revisi_tercetak'] as $kunciBool) {
            if (array_key_exists($kunciBool, $peta) && ! is_bool($peta[$kunciBool])) {
                $this->tambah("peta.{$kunciBool}", 'harus benar/salah (true/false).');
            }
        }

        $this->daftarTitik($peta, 'sel', ['kunci'], function (array $e, string $jalur): void {
            $bagian = explode('|', (string) $e['kunci']);

            if (count($bagian) !== 4 || in_array('', $bagian, true)) {
                $this->tambah($jalur.'.kunci', 'harus berbentuk tabel|baris|pengulangan|field (empat bagian dipisah "|"), diisi "'.$e['kunci'].'".');
            }

            $this->enum($e, $jalur.'.sumber_kotak', ['sel', 'isian']);
        }, kembar: 'kunci');
        $this->daftarTitik($peta, 'isian', ['kode'], function (array $e, string $jalur): void {
            if (isset($e['tahap']) && (! is_int($e['tahap']) || $e['tahap'] < 1)) {
                $this->tambah($jalur.'.tahap', 'harus bilangan bulat >= 1.');
            }

            $this->enum($e, $jalur.'.sumber_kotak', ['sel', 'isian']);
        });
        $this->daftarTitik($peta, 'centang', ['kode'], function (array $e, string $jalur): void {
            if (isset($e['baris_ke']) && (! is_int($e['baris_ke']) || $e['baris_ke'] < 1)) {
                $this->tambah($jalur.'.baris_ke', 'harus bilangan bulat >= 1.');
            }
        });
    }

    /** @param array<string, mixed> $draf */
    private function draf(array $draf): void
    {
        if (! is_string($draf['kode_dokumen'] ?? null) || $draf['kode_dokumen'] === '') {
            $this->tambah('draf.kode_dokumen', 'wajib teks (kode FM yang tercetak di kaki kertas).');
        }

        $ukuran = $draf['sumber']['ukuran_pt'] ?? null;

        if (! is_array($ukuran) || ! $this->angka($ukuran['w'] ?? null) || ! $this->angka($ukuran['h'] ?? null) || $ukuran['w'] <= 0 || $ukuran['h'] <= 0) {
            $this->tambah('draf.sumber.ukuran_pt', 'wajib berisi w dan h (angka > 0, dalam pt).');
        }

        if (array_key_exists('terverifikasi', $draf) && ! is_bool($draf['terverifikasi'])) {
            $this->tambah('draf.terverifikasi', 'harus benar/salah (true/false).');
        }

        if (($draf['koordinat'] ?? null) !== 'ternormal_0_1') {
            $this->tambah('draf.koordinat', 'harus "ternormal_0_1" (koordinat 0..1 terhadap halaman).');
        }

        foreach (['sel', 'kotak_centang', 'isian_berlabel', 'jangkar_teks'] as $daftar) {
            if (! is_array($draf[$daftar] ?? null) || ! array_is_list($draf[$daftar])) {
                $this->tambah("draf.{$daftar}", 'harus berupa daftar (boleh kosong).');

                continue;
            }

            foreach ($draf[$daftar] as $i => $kotak) {
                $this->kotak($kotak, "draf.{$daftar}[{$i}]");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $peta
     * @param  list<string>  $wajib
     */
    private function daftarTitik(array $peta, string $nama, array $wajib, callable $tambahan, ?string $kembar = null): void
    {
        if (! is_array($peta[$nama] ?? null) || ! array_is_list($peta[$nama])) {
            $this->tambah("peta.{$nama}", 'harus berupa daftar (boleh kosong).');

            return;
        }

        $sudah = [];

        foreach ($peta[$nama] as $i => $e) {
            $jalur = "peta.{$nama}[{$i}]";

            if (! is_array($e)) {
                $this->tambah($jalur, 'harus berupa objek.');

                continue;
            }

            foreach ($wajib as $k) {
                if (! is_string($e[$k] ?? null) || trim($e[$k]) === '') {
                    $this->tambah("{$jalur}.{$k}", 'wajib teks tidak kosong.');
                }
            }

            foreach (['x', 'y'] as $sumbu) {
                if (! $this->angka($e[$sumbu] ?? null) || $e[$sumbu] < 0 || $e[$sumbu] > 1) {
                    $this->tambah("{$jalur}.{$sumbu}", 'wajib angka antara 0 dan 1 (titik tengah ternormal).');
                }
            }

            if ($kembar !== null && is_string($e[$kembar] ?? null)) {
                if (isset($sudah[$e[$kembar]])) {
                    $this->tambah("{$jalur}.{$kembar}", "\"{$e[$kembar]}\" sudah dipakai di {$nama}[{$sudah[$e[$kembar]]}] — satu kunci hanya boleh punya satu titik.");
                }

                $sudah[$e[$kembar]] = $i;
            }

            $tambahan($e, $jalur);
        }
    }

    private function kotak(mixed $k, string $jalur): void
    {
        if (! is_array($k)) {
            $this->tambah($jalur, 'harus berupa objek kotak {x, y, w, h}.');

            return;
        }

        foreach (['x', 'y', 'w', 'h'] as $s) {
            if (! $this->angka($k[$s] ?? null)) {
                $this->tambah("{$jalur}.{$s}", 'wajib angka.');

                return;
            }
        }

        if ($k['x'] < 0 || $k['y'] < 0 || $k['w'] <= 0 || $k['h'] <= 0) {
            $this->tambah($jalur, 'kotak harus berukuran positif dan berawal di 0 atau lebih (x, y >= 0; w, h > 0).');
        } elseif (1 + self::TOLERANSI < $k['x'] + $k['w'] || 1 + self::TOLERANSI < $k['y'] + $k['h']) {
            $this->tambah($jalur, 'kotak keluar dari halaman (x+w dan y+h tidak boleh melebihi 1).');
        }
    }

    /**
     * @param  array<string, mixed>  $e
     * @param  list<string>  $boleh
     */
    private function enum(array $e, string $jalur, array $boleh): void
    {
        $kunci = substr($jalur, (int) strrpos($jalur, '.') + 1);

        if (isset($e[$kunci]) && ! in_array($e[$kunci], $boleh, true)) {
            $this->tambah($jalur, 'hanya boleh '.implode(' atau ', $boleh).'.');
        }
    }

    private function angka(mixed $n): bool
    {
        return (is_int($n) || is_float($n)) && is_finite((float) $n);
    }

    private function tambah(string $jalur, string $pesan): void
    {
        $this->galat[] = "{$jalur}: {$pesan}";
    }
}
