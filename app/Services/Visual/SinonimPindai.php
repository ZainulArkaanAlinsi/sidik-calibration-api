<?php

namespace App\Services\Visual;

/**
 * Daftar sinonim judul kolom / label field untuk pembaca foto lembar kerja.
 *
 * Sumber: `database/data/pindai-sinonim.json` (atau berkas lain lewat
 * `services.gemini.pindai_sinonim_path`, supaya nanti bisa diganti data dari Studio tanpa
 * mengubah kode). Dipakai dua tempat: (1) prompt, supaya model memetakan kolom menurut MAKNA
 * judulnya; (2) pencocokan cadangan di server bila model menjawab judul tercetak tanpa kunci
 * skema. Tidak pernah dipakai untuk mengubah NILAI sel.
 */
class SinonimPindai
{
    /** @return array{kolom: array<string, list<string>>, field: array<string, list<string>>, tabel: array<string, list<string>>} */
    public function muat(): array
    {
        $jalur = trim((string) config('services.gemini.pindai_sinonim_path', ''));
        $jalur = $jalur !== '' ? $jalur : base_path('database/data/pindai-sinonim.json');
        $json = is_file($jalur) ? json_decode((string) file_get_contents($jalur), true) : null;
        $json = is_array($json) ? $json : [];

        return [
            'kolom' => self::bersihkan($json['kolom'] ?? null),
            'field' => self::bersihkan($json['field'] ?? null),
            // Sebutan TABEL di kertas per kunci tabel skema (mis. `outside` = "Rahang Luar"): satu tabel cetak bisa membawa
            // beberapa tabel skema sebagai kolomnya.
            'tabel' => self::bersihkan($json['tabel'] ?? null),
        ];
    }

    /** @return list<string> */
    public function untuk(string $jenis, string $kunci): array
    {
        return $this->muat()[$jenis][$kunci] ?? [];
    }

    public static function normalisasi(string $teks): string
    {
        $teks = mb_strtolower(trim(str_replace('_', ' ', $teks)));
        $teks = (string) preg_replace('/\s+/u', ' ', $teks);

        return rtrim($teks, " :.\t");
    }

    /**
     * Cocokkan judul tercetak ke SATU kandidat (kunci, label, atau sinonimnya sama persis setelah
     * dinormalkan). Lebih dari satu kandidat cocok = ambigu = null; tidak ada tebakan.
     *
     * @param  list<array{key: string, label?: string, sinonim?: list<string>}>  $kandidat
     */
    public static function cocokkan(string $teks, array $kandidat): ?string
    {
        $n = self::normalisasi($teks);
        if ($n === '') {
            return null;
        }
        $hasil = self::cari($n, $kandidat);
        if ($hasil === null) {
            // Judul bernomor pengulangan ("Reading 2", "pH #3"): cocokkan tanpa nomornya.
            $tanpaNomor = rtrim((string) preg_replace('/[\s#]*\d+$/u', '', $n));
            $hasil = $tanpaNomor !== $n && $tanpaNomor !== '' ? self::cari($tanpaNomor, $kandidat) : null;
        }

        return $hasil;
    }

    /** @param  list<array{key: string, label?: string, sinonim?: list<string>}>  $kandidat */
    private static function cari(string $n, array $kandidat): ?string
    {
        $cocok = [];
        foreach ($kandidat as $k) {
            $nama = array_merge([$k['key'], $k['label'] ?? ''], $k['sinonim'] ?? []);
            foreach ($nama as $kata) {
                if (is_string($kata) && $kata !== '' && self::normalisasi($kata) === $n) {
                    $cocok[$k['key']] = true;
                    break;
                }
            }
        }

        return count($cocok) === 1 ? (string) array_key_first($cocok) : null;
    }

    /** @return array<string, list<string>> */
    private static function bersihkan(mixed $peta): array
    {
        $hasil = [];
        foreach (is_array($peta) ? $peta : [] as $kunci => $daftar) {
            if (is_string($kunci) && is_array($daftar)) {
                $hasil[$kunci] = array_values(array_filter($daftar, 'is_string'));
            }
        }

        return $hasil;
    }
}
