<?php

namespace App\Services\Visual\Evaluasi;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\BacaUlangNilai;
use App\Services\Visual\PembacaLembarGemini;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;

/**
 * Menjalankan satu lembar sintetis lewat pipeline server dan menilainya. Dua mode:
 *  - [simulasi]: jawaban model dibuat dari label ([SimulasiModel]) dengan kesalahan suntikan; TANPA jaringan, TANPA kunci;
 *  - [live]: foto dikirim ke Gemini lewat [PembacaLembarGemini] (hanya dari perintah `pindai:evaluasi --live`).
 */
class JalurEvaluasi
{
    public function __construct(
        private readonly PembuatLembarSintetis $pembuat,
        private readonly SkemaLembarPindai $skema,
        private readonly CalibrationProfileRegistry $registry,
    ) {}

    /**
     * @param  list<string>  $salah  kesalahan suntikan model ([SimulasiModel])
     * @return array<string, mixed> hasil [PenilaiPindai::nilai] + `semantik`
     */
    public function simulasi(int $benih, array $salah = [], array $opsi = []): array
    {
        $lembar = $this->pembuat->buat($benih, $opsi);
        $profil = $this->registry->untukKode($lembar['label']['profil']);
        $skema = $this->skema->dariProfil($profil) ?? throw new \RuntimeException('Skema profil tidak terbangun (butuh database yang termigrasi).');
        $jawab = SimulasiModel::jawab($lembar['label'], $lembar['tata'], $salah);
        $semantik = PembacaSemantik::olah($jawab, $skema, $profil);

        // Bacaan penuh kedua (jalur ringkas lama), disimulasikan sebagai pembaca jujur dari label: nilai semantik yang
        // tidak disepakati ditandai, lalu hanya yang ragu dibaca ulang (sama dengan jalur produksi).
        $semantik = PembacaSemantik::silangkan($semantik, SimulasiModel::barisPenuh($lembar['label'], $lembar['tata']));

        $daftar = BacaUlangNilai::daftar($semantik);
        $semantik = BacaUlangNilai::gabung($semantik, $daftar, SimulasiModel::bacaanKedua($lembar['label'], $semantik, $daftar));

        return PenilaiPindai::nilai($lembar['label'], $semantik) + ['semantik' => $semantik, 'tata' => $lembar['tata']];
    }

    /**
     * Pembacaan SUNGGUHAN ke Gemini (biaya nyata). Pemanggil wajib sudah memastikan kunci ada.
     * Melempar RuntimeException bila skema profil tidak terbangun, sebelum panggilan pertama ke Gemini.
     *
     * @return array<string, mixed>
     */
    public function live(int $benih, PembacaLembarGemini $pembaca, array $opsi = []): array
    {
        $lembar = $this->pembuat->buat($benih, $opsi);
        $profil = $this->registry->untukKode($lembar['label']['profil']);
        $skema = $this->skema->dariProfil($profil) ?? throw new \RuntimeException('Skema profil tidak terbangun (butuh database yang termigrasi).');
        $hasil = $pembaca->baca($lembar['png'], 'image/png', null, $skema, $profil);
        $semantik = $hasil['data']['semantik'] ?? null;
        $semantik = is_array($semantik) ? $semantik : null;
        $metrik = PenilaiPindai::nilai($lembar['label'], $semantik ?? ['tabel' => [], 'bidang' => []]);

        return $metrik
            + ['semantik_terbaca' => $this->semantikTerbaca($semantik, $metrik), 'token_masuk' => $hasil['input_tokens'], 'token_keluar' => $hasil['output_tokens'], 'tata' => $lembar['tata']];
    }

    /**
     * Menentukan apakah bacaan semantik satu lembar boleh masuk akurasi. Lembar yang tidak terbaca tetap dibayar, tapi tidak dinilai.
     *
     * @param  array<string, mixed>|null  $semantik  `data.semantik` dari pembaca; null = gagal atau jawaban rusak
     * @param  array<string, mixed>  $metrik  hasil [PenilaiPindai::nilai] untuk lembar yang sama
     */
    private function semantikTerbaca(?array $semantik, array $metrik): bool
    {
        // Terbaca = ada bacaan DAN model menjawab minimal satu sel tabel berisi (bidang saja tidak cukup).
        // Lembar tanpa sel tabel berisi memakai bidang: satu jawaban berisi cukup. Bacaan tanpa jawaban sama sekali
        // tidak dihitung 0%: ditandai tidak terbaca (exit gagal).
        if ($semantik === null) {
            return false;
        }
        if ($metrik['berisi_tabel'] > 0) {
            return $metrik['hilang_tabel'] < $metrik['berisi_tabel'];
        }

        return $metrik['berisi'] === 0 || $metrik['hilang'] < $metrik['berisi'];
    }
}
