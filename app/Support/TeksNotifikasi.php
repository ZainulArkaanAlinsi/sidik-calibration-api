<?php

namespace App\Support;

use App\Models\Organization;
use App\Notifications\AkunBaruMenunggu;
use App\Notifications\AlatJatuhTempo;
use App\Notifications\PenugasanBaru;
use App\Notifications\PenugasanDibatalkan;
use App\Notifications\PenugasanDibukaLagi;
use App\Notifications\PenugasanSelesai;
use App\Notifications\SertifikatGagal;
use App\Notifications\SertifikatTerbit;
use App\Notifications\SesiDisetujui;
use App\Notifications\SesiMenungguApproval;
use App\Notifications\StandarMauKadaluarsa;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Teks notifikasi yang bisa diubah dari Sidik Studio.
 *
 * Disimpan di `organizations.settings['teks_notifikasi'][<kategori>] = {judul?, isi?}`
 * (tanpa tabel baru; kunci ini tidak ada di `SETTINGS_API` jadi `PUT /organization`
 * biasa menolaknya). Tanpa override = teks bawaan di kelas notifikasi, tidak berubah.
 *
 * Teks boleh memuat `{variabel}`: nama properti konstruktor skalar kelas itu
 * (mis. `{nomorSesi}`), plus `{judul_asli}` / `{isi_asli}` = teks bawaan kode.
 * Variabel tak dikenal dibiarkan apa adanya. Hanya teks tampilan yang berubah:
 * kategori, tautan, dan penahan pengulangan tidak tersentuh.
 */
final class TeksNotifikasi
{
    public const KUNCI = 'teks_notifikasi';

    public const MAKS_JUDUL = 120;

    public const MAKS_ISI = 500;

    /** kategori => kelas. Kategori harus sama dengan `kategori()` kelasnya. */
    public const KATALOG = [
        'akun_menunggu' => AkunBaruMenunggu::class,
        'jatuh_tempo' => AlatJatuhTempo::class,
        'penugasan_baru' => PenugasanBaru::class,
        'penugasan_dibatalkan' => PenugasanDibatalkan::class,
        'penugasan_dibuka_lagi' => PenugasanDibukaLagi::class,
        'penugasan_selesai' => PenugasanSelesai::class,
        'sertifikat.gagal' => SertifikatGagal::class,
        'sertifikat_terbit' => SertifikatTerbit::class,
        'sesi_disetujui' => SesiDisetujui::class,
        'sesi_menunggu_approval' => SesiMenungguApproval::class,
        'standar.kadaluarsa' => StandarMauKadaluarsa::class,
    ];

    /** @return list<string> */
    public static function variabel(string $kategori): array
    {
        $kelas = self::KATALOG[$kategori] ?? null;
        $nama = [];
        $ctor = $kelas ? (new ReflectionClass($kelas))->getConstructor() : null;

        foreach ($ctor?->getParameters() ?? [] as $p) {
            $tipe = $p->getType();
            if ($tipe instanceof ReflectionNamedType && in_array($tipe->getName(), ['int', 'string', 'bool'], true)) {
                $nama[] = $p->getName();
            }
        }

        return [...$nama, 'judul_asli', 'isi_asli'];
    }

    /** @return array<string, array{judul?: string, isi?: string}> */
    public static function overrideDari(?Organization $org): array
    {
        $semua = $org?->settings[self::KUNCI] ?? [];

        return is_array($semua) ? $semua : [];
    }

    /**
     * Teks akhir: override (bila ada) dengan variabel terisi, selain itu bawaan.
     *
     * @param  array<string, scalar|null>  $variabel
     */
    public static function terapkan(?Organization $org, string $kategori, string $bagian, string $asli, array $variabel): string
    {
        $o = self::overrideDari($org)[$kategori][$bagian] ?? null;

        if (! is_string($o) || trim($o) === '') {
            return $asli;
        }

        $peta = [];
        foreach ($variabel as $k => $v) {
            $peta['{'.$k.'}'] = (string) $v;
        }
        $peta['{'.$bagian.'_asli}'] = $asli;
        // `{judul_asli}` dan `{isi_asli}` selalu tersedia di kedua bagian.
        $peta += ['{judul_asli}' => $asli, '{isi_asli}' => $asli];

        return strtr($o, $peta);
    }
}
