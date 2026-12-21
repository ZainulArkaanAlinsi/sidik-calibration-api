<?php

namespace App\Services\Visual;

use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Ocr\Formulir\SumberFormulir;

/**
 * Mengenali JENIS lembar dari teks tercetak di kepala halaman (judul, nama alat, kode form), tanpa memanggil model apa pun.
 * Kandidat = profil terdaftar + jenis workbook Studio milik organisasi (`semuaUntukOrganisasi`), dicocokkan lewat
 * kode form (peta formulir) dan nama/alias profil. Hanya MEMILIH jenis; tidak pernah menyentuh nilai sel.
 *
 * Aturan keras: tepat SATU kandidat yang menang = `pasti`. Nol = `tidak_dikenal`. Lebih dari satu yang setara = `ragu`
 * dengan daftar kandidat; tidak ada tebakan.
 */
class IdentifikasiLembar
{
    public const PASTI = 'pasti';

    public const RAGU = 'ragu';

    public const TIDAK_DIKENAL = 'tidak_dikenal';

    public function __construct(
        private readonly CalibrationProfileRegistry $registry,
        private readonly SumberFormulir $sumber,
    ) {}

    /**
     * @param  list<string>  $teksAtas  baris/blok teks lain di kepala halaman (opsional)
     * @return array{status: string, kode: string|null, sumber: string|null, kandidat: list<array{kode: string, skor: int, alasan: list<string>}>, alasan: list<string>}
     */
    public function identifikasi(?string $namaAlat, ?string $judul, array $teksAtas = [], ?int $organisasiId = null): array
    {
        $namaAlat = trim((string) $namaAlat);
        $judul = trim((string) $judul);
        $teksAtas = array_values(array_filter(array_map(fn ($t): string => trim((string) $t), $teksAtas), fn (string $t): bool => $t !== ''));
        $profil = $this->semuaProfil($organisasiId);

        $dariKode = $this->kandidatKodeForm([$judul, $namaAlat, ...$teksAtas], $profil, $organisasiId);
        // Nama dicari di baris nama alat dulu; baru judul / teks kepala bila nama alat tidak membawa jenis apa pun.
        $dariNama = $this->kandidatNama([$namaAlat], $profil);
        if ($dariNama === []) {
            $dariNama = $this->kandidatNama([$judul, ...$teksAtas], $profil);
        }
        if ($dariNama === [] && $namaAlat !== '') {
            // Cadangan: aturan registry yang SAMA dengan penghitung (substring), satu kandidat paling banyak.
            $kodeRegistry = $this->registry->kodeProfilDariNama($namaAlat, $organisasiId);
            if ($kodeRegistry !== null) {
                $dariNama[$kodeRegistry] = ['skor' => 1, 'alasan' => ['nama_registry']];
            }
        }

        $alasan = [];
        $pilih = null;
        $sumber = null;

        if (count($dariKode) === 1) {
            $pilih = array_key_first($dariKode);
            $sumber = DeteksiProfilDariBacaan::SUMBER_KODE_FORM;
            $alasan[] = 'kode_form:'.$dariKode[$pilih]['kode_form'];
            if ($dariNama !== [] && ! isset($dariNama[$pilih])) {
                $alasan[] = 'nama_berbeda_diabaikan';
            }
            $kandidat = $dariKode;
        } elseif (count($dariKode) > 1) {
            // Kode form dipakai bersama beberapa alat: disempitkan oleh nama.
            $irisan = array_intersect_key($dariKode, $dariNama);
            if (count($irisan) === 1) {
                $pilih = array_key_first($irisan);
                $sumber = DeteksiProfilDariBacaan::SUMBER_KODE_FORM;
                $alasan[] = 'kode_form_dipakai_bersama_disempitkan_nama';
                $kandidat = $irisan;
            } else {
                $kandidat = $irisan !== [] ? $irisan : $dariKode;
                $alasan[] = 'kode_form_dipakai_bersama_tanpa_pembeda';
            }
        } elseif (count($dariNama) === 1) {
            $pilih = array_key_first($dariNama);
            $sumber = DeteksiProfilDariBacaan::SUMBER_NAMA;
            $alasan[] = 'nama_cocok_satu';
            $kandidat = $dariNama;
        } else {
            $kandidat = $dariNama;
            $alasan[] = $dariNama === [] ? 'tak_ada_kandidat' : 'nama_cocok_lebih_dari_satu';
        }

        $daftar = [];
        foreach ($kandidat as $kode => $info) {
            $daftar[] = ['kode' => (string) $kode, 'skor' => (int) $info['skor'], 'alasan' => $info['alasan']];
        }
        usort($daftar, fn (array $a, array $b): int => [$b['skor'], $a['kode']] <=> [$a['skor'], $b['kode']]);

        return [
            'status' => $pilih !== null ? self::PASTI : ($daftar === [] ? self::TIDAK_DIKENAL : self::RAGU),
            'kode' => $pilih !== null ? (string) $pilih : null,
            'sumber' => $sumber,
            'kandidat' => $daftar,
            'alasan' => $alasan,
        ];
    }

    /** @return list<CalibrationProfile> */
    private function semuaProfil(?int $organisasiId): array
    {
        return $this->registry->semuaUntukOrganisasi($organisasiId);
    }

    /**
     * @param  list<string>  $teks
     * @param  list<CalibrationProfile>  $profil
     * @return array<string, array{skor: int, alasan: list<string>, kode_form: string}>
     */
    private function kandidatKodeForm(array $teks, array $profil, ?int $organisasiId): array
    {
        $kodeForm = null;
        foreach ($teks as $t) {
            $kodeForm = DeteksiProfilDariBacaan::kodeFormDariTeks($t);
            if ($kodeForm !== null) {
                break;
            }
        }
        if ($kodeForm === null) {
            return [];
        }
        $hasil = [];
        foreach ($profil as $p) {
            foreach ($this->sumber->petaUntukTemplate($p->kode(), $organisasiId) as $peta) {
                $baku = mb_strtoupper((string) preg_replace('/\s+/u', '', (string) ($peta['kode_dokumen'] ?? '')));
                if ((string) preg_replace('/_REV\..*$/u', '', $baku) === $kodeForm) {
                    $hasil[$p->kode()] = ['skor' => 100, 'alasan' => ['kode_form'], 'kode_form' => $kodeForm];

                    break;
                }
            }
        }

        return $hasil;
    }

    /**
     * Profil yang nama/aliasnya tercetak (batas kata) di salah satu teks. Nama yang memuat nama LAIN yang lebih panjang
     * ("Pipet Ukur" memuat "pipet") hanya dihitung untuk yang terpanjang; nama yang ditolak profil (`namaBukanMilik`) dibuang.
     *
     * @param  list<string>  $teks
     * @param  list<CalibrationProfile>  $profil
     * @return array<string, array{skor: int, alasan: list<string>}>
     */
    private function kandidatNama(array $teks, array $profil): array
    {
        $cocok = [];
        foreach ($teks as $mentah) {
            $cari = SinonimPindai::normalisasi($mentah);
            if ($cari === '') {
                continue;
            }
            foreach ($profil as $p) {
                if ($this->ditolakProfil($p, $cari)) {
                    continue;
                }
                foreach ($this->ejaanProfil($p) as $ejaan) {
                    $kunci = SinonimPindai::normalisasi((string) $ejaan);
                    if ($kunci === '' || preg_match('/(?<![\p{L}\p{N}])'.preg_quote($kunci, '/').'(?![\p{L}\p{N}])/u', $cari) !== 1) {
                        continue;
                    }
                    $skor = mb_strlen($kunci) + ($kunci === $cari ? 50 : 0);
                    if (! isset($cocok[$p->kode()]) || $cocok[$p->kode()]['skor'] < $skor) {
                        $cocok[$p->kode()] = ['skor' => $skor, 'alasan' => ['nama:'.$kunci], 'kunci' => $kunci, 'cari' => $cari];
                    }
                }
            }
        }
        // Buang kandidat yang ejaannya hanya potongan dari ejaan kandidat LAIN pada teks yang sama.
        foreach ($cocok as $kode => $c) {
            foreach ($cocok as $lain => $d) {
                if ($kode !== $lain && $c['cari'] === $d['cari'] && $c['kunci'] !== $d['kunci'] && str_contains($d['kunci'], $c['kunci'])) {
                    unset($cocok[$kode]);

                    break;
                }
            }
        }

        return array_map(fn (array $c): array => ['skor' => $c['skor'], 'alasan' => $c['alasan']], $cocok);
    }

    /**
     * Nama, alias, dan (jenis workbook Studio, kode `kunci:varian`) nama varian yang dikenali `PenyediaProfilWorkbook::untukNama`.
     *
     * @return list<string>
     */
    private function ejaanProfil(CalibrationProfile $p): array
    {
        $ejaan = [$p->namaAlatKemampuan(), ...$p->aliasNama()];
        $kode = $p->kode();
        if (str_contains($kode, ':')) {
            $varian = (string) substr((string) strstr($kode, ':'), 1);
            if ($varian !== '') {
                $ejaan[] = $varian;
                $ejaan[] = str_replace('-', ' ', $varian);
            }
        }

        return $ejaan;
    }

    private function ditolakProfil(CalibrationProfile $p, string $cari): bool
    {
        foreach ($p->namaBukanMilik() as $nama) {
            $kunci = SinonimPindai::normalisasi((string) $nama);
            if ($kunci !== '' && str_contains($cari, $kunci)) {
                return true;
            }
        }

        return false;
    }
}
