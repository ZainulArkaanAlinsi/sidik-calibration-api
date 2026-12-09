<?php

namespace Tests\Support;

use App\Services\Acuan\ParameterKeputusanMetode;

/**
 * Menyimulasikan jawaban Manajer Teknis tanpa menyentuh registri append-only:
 * isi berkas asli ditambah SATU penetapan, dipakai lewat
 * `ParameterKeputusanMetode::pakai()` (divalidasi sama ketat dengan berkasnya).
 */
trait PenetapanParameterUji
{
    /**
     * Pakai registri asli tetapi dengan penetapan `$kunci` dikosongkan: tes yang menguji MESIN penetapan (DB, Studio)
     * dengan satu parameter butuh titik awal tanpa penetapan, padahal keputusan pemilik 9 Des 2026 sudah mengisinya.
     */
    protected function registriTanpaPenetapan(string ...$kunci): void
    {
        $isi = json_decode((string) file_get_contents(base_path(ParameterKeputusanMetode::BERKAS)), true, 512, JSON_THROW_ON_ERROR);

        foreach ($isi['parameter'] as &$p) {
            if (in_array($p['kunci'], $kunci, true)) {
                $p['penetapan'] = [];
            }
        }

        unset($p);

        ParameterKeputusanMetode::pakai($isi);
    }

    protected function pakaiPenetapan(string $kunci, string $nilai, string $berlakuMulai = '2026-12-01'): void
    {
        $isi = json_decode((string) file_get_contents(base_path(ParameterKeputusanMetode::BERKAS)), true, 512, JSON_THROW_ON_ERROR);

        foreach ($isi['parameter'] as &$p) {
            if ($p['kunci'] === $kunci) {
                // Mulai dari registri tanpa penetapan: uji mensimulasikan satu jawaban TM di atas bawaan kode,
                // bukan di atas penetapan nyata (keputusan pemilik 9 Des 2026 mengisi hampir semua parameter).
                $p['penetapan'] = [];
                $p['penetapan'][] = [
                    'nomor' => count($p['penetapan']) + 1,
                    'berlaku_mulai' => $berlakuMulai,
                    'dicatat_pada' => $berlakuMulai,
                    'tanggal_keputusan' => $berlakuMulai,
                    'nilai' => $nilai,
                    'diputuskan_oleh' => 'Manajer Teknis (uji, bukan keputusan nyata)',
                    'alasan' => 'simulasi jawaban TM untuk menguji pilihan non-bawaan',
                    'rujukan' => 'tes otomatis, bukan lembar centang',
                ];
            }
        }

        unset($p);

        ParameterKeputusanMetode::pakai($isi);
    }

    /**
     * Beberapa penetapan sekaligus (satu pemakaian registri), `kunci => nilai`. Jalankan hitungan di dalam
     * `ParameterKeputusanMetode::untukTanggal('2026-12-08', ...)` supaya penetapan berlaku.
     *
     * @param  array<string, string>  $pilihan
     */
    protected function pakaiPenetapanBanyak(array $pilihan, string $berlakuMulai = '2026-12-01'): void
    {
        $isi = json_decode((string) file_get_contents(base_path(ParameterKeputusanMetode::BERKAS)), true, 512, JSON_THROW_ON_ERROR);

        foreach ($isi['parameter'] as &$p) {
            if (isset($pilihan[$p['kunci']])) {
                $p['penetapan'] = [];
                $p['penetapan'][] = [
                    'nomor' => count($p['penetapan']) + 1,
                    'berlaku_mulai' => $berlakuMulai,
                    'dicatat_pada' => $berlakuMulai,
                    'tanggal_keputusan' => $berlakuMulai,
                    'nilai' => $pilihan[$p['kunci']],
                    'diputuskan_oleh' => 'Manajer Teknis (uji, bukan keputusan nyata)',
                    'alasan' => 'simulasi jawaban TM untuk menguji pilihan non-bawaan',
                    'rujukan' => 'tes otomatis, bukan lembar centang',
                ];
            }
        }

        unset($p);

        ParameterKeputusanMetode::pakai($isi);
    }
}
