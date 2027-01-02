<?php

namespace App\Console\Commands;

use App\Services\Visual\Evaluasi\JalurEvaluasi;
use App\Services\Visual\PembacaAwanGagal;
use App\Services\Visual\PembacaLembarGemini;
use Illuminate\Console\Command;

/**
 * Evaluasi pembaca foto lembar kerja pada lembar SINTETIS berlabel.
 *
 *  - tanpa `--live`: jawaban model disimulasikan dari label (tanpa jaringan/kunci); mengukur pipeline server;
 *  - `--live`: foto sintetis dikirim ke Gemini (biaya nyata) HANYA bila `GEMINI_API_KEY` ada di env. Kunci tidak
 *    pernah dicetak. Angka live adalah akurasi pada tulisan "sintetis", BUKAN pada tulisan tangan teknisi.
 */
class PindaiEvaluasi extends Command
{
    protected $signature = 'pindai:evaluasi {--n=10 : jumlah lembar (maks 30 untuk --live)} {--seed=1 : benih awal} {--live : panggil Gemini sungguhan}';

    protected $description = 'Evaluasi pembaca foto lembar kerja pada lembar sintetis berlabel (akurasi sel + halusinasi)';

    public function handle(JalurEvaluasi $jalur, PembacaLembarGemini $pembaca): int
    {
        $n = max(1, (int) $this->option('n'));
        $seed = (int) $this->option('seed');
        $live = (bool) $this->option('live');

        if ($live) {
            if (! $pembaca->aktif()) {
                $this->error('GEMINI_API_KEY tidak ada di env: evaluasi live dibatalkan (tidak ada panggilan dikirim).');

                return self::FAILURE;
            }
            if (! $pembaca->semantikAktif()) {
                $this->error('Lapisan semantik mati (GEMINI_PINDAI_SEMANTIK / Studio pindai_semantik): evaluasi live dibatalkan (tidak ada panggilan dikirim).');

                return self::FAILURE;
            }
            $n = min($n, 30);
            $this->warn("Mode LIVE: {$n} lembar sintetis dikirim ke Gemini (biaya nyata).");
        }

        $total = ['jumlah' => 0, 'berisi' => 0, 'benar' => 0, 'salah' => 0, 'salah_diam' => 0, 'hilang' => 0, 'kosong' => 0, 'kosong_benar' => 0, 'halusinasi' => 0, 'halusinasi_diam' => 0];
        $token = ['masuk' => 0, 'keluar' => 0];
        $gagal = 0;
        $tidakTerbaca = 0;
        $rincian = [];
        for ($i = 0; $i < $n; $i++) {
            try {
                $h = $live ? $jalur->live($seed + $i, $pembaca) : $jalur->simulasi($seed + $i);
            } catch (PembacaAwanGagal $e) {
                $gagal++;

                continue;
            }
            $token['masuk'] += (int) ($h['token_masuk'] ?? 0);
            $token['keluar'] += (int) ($h['token_keluar'] ?? 0);
            // Lembar tanpa bacaan semantik tetap dibayar, tapi tidak boleh masuk akurasi (dulu jadi 0% tanpa galat).
            if (! ($h['semantik_terbaca'] ?? true)) {
                $tidakTerbaca++;

                continue;
            }
            foreach (array_keys($total) as $k) {
                $total[$k] += $h[$k];
            }
            // Hanya sel keliru yang dicetak; `lembar` = benih, untuk membuat ulang lembar yang sama.
            foreach ($h['rincian'] ?? [] as $r) {
                if (! in_array($r['hasil'], ['benar', 'kosong_benar'], true)) {
                    $rincian[] = ['lembar' => $seed + $i] + $r;
                }
            }
        }

        $this->table(['metrik', 'nilai'], [
            ['lembar terbaca', ($n - $gagal - $tidakTerbaca).' / '.$n],
            ['lembar gagal (galat Gemini)', $gagal],
            ['lembar tanpa bacaan semantik', $tidakTerbaca],
            ['sel berlabel isi', $total['berisi']],
            ['akurasi sel (benar / berisi)', $total['berisi'] > 0 ? round(100 * $total['benar'] / $total['berisi'], 1).'%' : '-'],
            ['salah (nilai keluar beda)', $total['salah']],
            ['salah tanpa ragu', $total['salah_diam']],
            ['hilang (isi tidak terbaca)', $total['hilang']],
            ['sel berlabel kosong', $total['kosong']],
            ['HALUSINASI (ada nilai, label kosong atau tanpa pasangan)', $total['halusinasi']],
            ['halusinasi tanpa ragu', $total['halusinasi_diam']],
            ['token masuk / keluar', $token['masuk'].' / '.$token['keluar']],
        ]);
        if ($rincian !== []) {
            $this->table(['lembar', 'sel', 'hasil', 'label', 'keluar'], array_map(
                fn (array $r): array => [$r['lembar'], $r['sel'], $r['hasil'], $r['label'] ?? '-', $r['keluar'] ?? '-'],
                $rincian,
            ));
        }
        $this->line('Catatan: lembar sintetis, bukan tulisan tangan teknisi; akurasi dunia nyata belum terukur.');

        if ($live && $gagal + $tidakTerbaca > 0) {
            $this->error("Hasil TIDAK lengkap: {$gagal} lembar gagal dan {$tidakTerbaca} tanpa bacaan semantik dari {$n}. Angka di atas hanya dari lembar yang terbaca.");

            return self::FAILURE;
        }

        // Jawaban diam-diam salah (salah atau halusinasi, tanpa ragu) menggagalkan exit di kedua mode.
        // Simulasi menjawab dari label, jadi galat di sana berarti pipa rusak.
        if ($total['salah_diam'] + $total['halusinasi_diam'] > 0) {
            $this->error("Ada jawaban diam-diam salah: {$total['salah_diam']} salah tanpa ragu, {$total['halusinasi_diam']} halusinasi tanpa ragu.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
