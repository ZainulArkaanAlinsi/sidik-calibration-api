<?php

namespace App\Services\Calibration;

use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\GumCalculator;

/**
 * Mesin hitung **Timer/Stopwatch**.
 *
 * ## Bentuk satu titik
 *
 * Berbeda dari kelompok Putaran, di sini KEDUA sisi dibaca: teknisi menekan
 * stopwatch standar dan alat pelanggan berbarengan, tiga kali, di satu set
 * point. Master menyimpan tiap pembacaan sebagai empat kolom (jam, menit,
 * detik, milidetik) untuk masing-masing sisi — delapan angka per ulangan.
 *
 * Di sini tiap pembacaan disimpan sebagai SATU angka: total milidetik. Itu
 * bukan penyederhanaan yang menghilangkan sesuatu — pemisahan jam/menit/detik
 * cuma cara master menampung penunjukan stopwatch, dan
 * [WaktuMentah::keMilidetik] menyusunnya balik kapan pun perlu dicetak.
 *
 *     nilai benar = rata-rata standar + koreksi sertifikat standar
 *     koreksi     = nilai benar − rata-rata UUT       (yang dicetak sertifikat)
 *
 * ### Simpangan baku: satu deret, bukan delapan kolom
 *
 * Master menghitung simpangan baku per KOLOM lalu mengambil yang terbesar
 * (`L31 = MAX(C31:K31)`). Di sini dihitung dari total milidetik. Untuk seluruh
 * data master hasilnya sama persis — jam/menit/detik tidak pernah berubah
 * antar-ulangan sehingga simpangan bakunya nol dan yang tersisa cuma kolom
 * milidetik. Bedanya baru muncul kalau satu ulangan melewati batas detik
 * (mis. 59,9 s lawan 60,1 s): master akan memecah ragamnya ke dua kolom dan
 * MENGECILKAN simpangan bakunya, sedangkan total milidetik menangkapnya utuh.
 * Arah yang benar, dan arah yang aman.
 *
 * ## Penyimpangan master yang TIDAK ditiru
 *
 *  1. **`uHRTB` cuma dua operator.** `N23 = MAX(N21:N22)` hanya mencakup DT dan
 *     AW, sementara sel sebelahnya `P23 = MAX(P19:P22)` mencakup keempatnya.
 *     Ketimpangan dua sel bersebelahan itu yang menjadikannya kerusakan
 *     salin-tempel, bukan pilihan metode: 0,0191 → 0,0351 detik.
 *  2. **Drift cuma 4 dari 13 titik.** Kolom `K` di sheet `Drift Stopwatch`
 *     berrumus di empat baris saja: 298 → 322 ms.
 *  3. **Titik hantu.** Set point 6–10 di master kosong seluruhnya, dan sel
 *     kosong yang dibaca nol tetap melahirkan `CORRECTION = 30 ms` — angka yang
 *     tercetak persis seperti titik sungguhan. Diblokir di sini.
 *
 * Kedua yang pertama menaikkan U95; keduanya ditegakkan arahnya oleh test.
 *
 * ## Yang DITIRU meski janggal
 *
 * Hanya Set Point 1 di master yang benar-benar menghitung — Set Point 2–5
 * semuanya `#REF!`, memakai penjumlahan yang memotong dua komponen human
 * reaction (`SUM(AC28:AC31)` alih-alih enam komponen), dan tiga di antaranya
 * memakai `k = 2` yang diketik tangan alih-alih `TINV`. Yang ditiru adalah Set
 * Point 1 — satu-satunya yang utuh — dan enam komponennya diberlakukan untuk
 * SEMUA titik. Lihat `docs/pertanyaan-lab-waktu-frekuensi.md` §5.
 */
class WaktuCalculator
{
    /**
     * Saklar Studio B11-T1 (W-1): `lengkap` (BAWAAN, perilaku produksi) memakai seluruh baris drift dan keempat
     * operator reaksi; `master` = Excel (`K26 = MAX(K12:K25)` hanya 4 baris berrumus; `N23 = MAX(N21:N22)` hanya
     * dua operator terakhir).
     */
    public const PARAMETER_TABEL_DRIFT_REAKSI = 'timer_stopwatch.tabel_drift_reaksi';

    /**
     * Saklar sel rusak master (keputusan pemilik 11 Des 2026: persis Excel termasuk sel rusak). `hitung_benar` (bawaan
     * kode, sesi lama): titik hantu ditolak, tiap titik punya budget sendiri. `persis_master`: titik hantu (set point
     * 0, pembacaan nol) dihitung seperti `PERHITUNGAN!G98:G158` (nominal 5 detik, koreksi 30 ms), dan Set Point 2
     * dan seterusnya membawa penanda `#REF!` (`PERHITUNGAN U95%!AC31:AC94`) tanpa uc, v_eff, U.
     */
    public const PARAMETER_TITIK_RUSAK = 'timer_stopwatch.titik_rusak_master';

    /**
     * Sel `PERHITUNGAN U95%` yang `#REF!` per Set Point: komponen pengulangan (`Z`-kuadrat), uc, v_eff, k (hanya
     * Set Point 3 yang memakai `TINV`; 2, 4, 5 mengetik k = 2) dan U. Set Point 6 dst tidak punya blok budget.
     *
     * @var array<int, array{ulang: string, jumlah: string, uc: string, veff: string, k: string|null, u: string}>
     */
    private const SEL_GALAT_MASTER = [
        2 => ['ulang' => 'AC31', 'jumlah' => 'AC34', 'uc' => 'AC35', 'veff' => 'AC36', 'k' => null, 'u' => 'AC38'],
        3 => ['ulang' => 'AC51', 'jumlah' => 'AC54', 'uc' => 'AC55', 'veff' => 'AC56', 'k' => 'AC57', 'u' => 'AC58'],
        4 => ['ulang' => 'AC71', 'jumlah' => 'AC72', 'uc' => 'AC73', 'veff' => 'AC74', 'k' => null, 'u' => 'AC76'],
        5 => ['ulang' => 'AC89', 'jumlah' => 'AC90', 'uc' => 'AC91', 'veff' => 'AC92', 'k' => null, 'u' => 'AC94'],
    ];

    private function persisMaster(): bool
    {
        return app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_TITIK_RUSAK) === 'persis_master';
    }

    /**
     * Penanda galat Excel untuk Set Point `$titikKe` (>= 2) pada pilihan `persis_master`; `null` untuk Set Point 1.
     *
     * @return array<string, mixed>|null
     */
    private function galatMaster(int $titikKe): ?array
    {
        if ($titikKe < 2) {
            return null;
        }

        $sheet = 'PERHITUNGAN U95%';
        $sel = self::SEL_GALAT_MASTER[$titikKe] ?? null;

        if ($sel === null) {
            return ['kode' => null, 'tanpa_blok_master' => true, 'sheet' => $sheet, 'k_diketik' => null, 'sel' => []];
        }

        return [
            'kode' => '#REF!',
            'tanpa_blok_master' => false,
            'sheet' => $sheet,
            // Master mengetik k = 2 (AC37/AC75/AC93) di Set Point 2, 4, 5; Set Point 3 `TINV(0.05, #REF!)` = `#REF!`.
            'k_diketik' => $sel['k'] === null ? 2.0 : null,
            'sel' => $sel,
        ];
    }

    /**
     * Titik hantu persis master: set point 0 dan pembacaan kosong/nol membaca nominal terendah (5 detik) dengan
     * koreksi standar 30 ms, jadi Correction = 30 ms (`SERTIFIKAT!L24:W28`, `PERHITUNGAN!G98:G102`). Tanpa blok budget.
     *
     * @param  list<float>  $standar
     * @param  list<float>  $uut
     * @return array{hasil: array<string, mixed>|null, budget: list<array<string, mixed>>, alasan: string|null}
     */
    private function titikHantuMaster(array $titik, array $standar, array $uut): array
    {
        $pita = $this->tabel->sertifikat();
        $nominal = (float) $pita[0]['nominal_detik'];
        $koreksiStdMs = $this->tabel->koreksiMs($nominal);
        $n = count($standar);
        $rataStandar = $n === 0 ? 0.0 : array_sum($standar) / $n;
        $rataUut = $n === 0 ? 0.0 : array_sum($uut) / $n;
        $terkoreksiMs = $rataStandar + (float) $koreksiStdMs;
        $koreksiMs = $terkoreksiMs - $rataUut;
        $sd = $n < 2 ? 0.0 : max($this->standarDeviasi($standar, $rataStandar), $this->standarDeviasi($uut, $rataUut));

        return [
            'hasil' => [
                'titik_ke' => (int) $titik['titik_ke'],
                'titik_ukur' => (float) $titik['titik_ukur'],
                'nominal_standar' => $nominal,
                'koreksi_standar_ms' => $koreksiStdMs,
                'rata_rata' => $rataUut / 1000.0,
                'rata_rata_standar' => $rataStandar / 1000.0,
                'nilai_terkoreksi' => $terkoreksiMs / 1000.0,
                'koreksi' => $koreksiMs / 1000.0,
                'error' => -$koreksiMs / 1000.0,
                'standar_deviasi' => $sd / 1000.0,
                'jumlah_pengulangan' => $n,
                'type_a' => $n < 1 ? 0.0 : ($sd / 1000.0) / sqrt($n),
                'ketidakpastian_gabungan' => null,
                'derajat_kebebasan_efektif' => null,
                'faktor_cakupan_k' => null,
                'ketidakpastian_diperluas' => null,
                'u95_sertifikat' => null,
                'type_b' => 0.0,
                'titik_hantu_master' => true,
                'galat_excel' => $this->galatMaster(max((int) $titik['titik_ke'], 6)),
            ],
            'budget' => [],
            'alasan' => null,
        ];
    }

    private function tabelLengkap(): bool
    {
        return app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_TABEL_DRIFT_REAKSI) !== 'master';
    }

    public function __construct(
        private readonly TabelStandarWaktu $tabel = new TabelStandarWaktu,
        private ?GumCalculator $gum = null,
    ) {}

    /**
     * Hitung satu titik Timer/Stopwatch berikut budget enam komponennya.
     *
     * Ketidakpastian lahir per TITIK di sini (tidak seperti Putaran yang per
     * blok tiga) karena master pun membuat satu blok `Set Point n` per titik.
     *
     * @param  array{titik_ke: int, titik_ukur: float, standar: list<float>, uut: list<float>}  $titik  waktu dalam MILIDETIK
     * @param  array{resolusi_uut_detik: float, cmc: float|null}  $konteks
     * @return array{hasil: array<string, mixed>|null, budget: list<array<string, mixed>>, alasan: string|null}
     */
    public function hitungTitik(array $titik, array $konteks): array
    {
        $setPointDetik = (float) $titik['titik_ukur'];
        $standar = $this->bersihkan($titik['standar']);
        $uut = $this->bersihkan($titik['uut']);

        if ($setPointDetik <= 0.0 && count($standar) === count($uut) && $this->persisMaster()) {
            return $this->titikHantuMaster($titik, $standar, $uut);
        }

        // Titik hantu — lihat docblock kelas. Set point nol, deret kosong, atau
        // sisi yang tidak seimbang semuanya diblokir dengan alasan yang kebaca.
        if ($setPointDetik <= 0.0 || count($standar) < 2 || count($uut) < 2) {
            return ['hasil' => null, 'budget' => [], 'alasan' => sprintf(
                'Titik %d belum bisa dihitung: set point %s detik, %d pembacaan standar, '
                .'%d pembacaan alat. Butuh set point > 0 dan minimal 2 pembacaan di kedua sisi.',
                $titik['titik_ke'], $setPointDetik, count($standar), count($uut),
            )];
        }

        if (count($standar) !== count($uut)) {
            return ['hasil' => null, 'budget' => [], 'alasan' => sprintf(
                'Titik %d punya %d pembacaan standar tapi %d pembacaan alat — tiap ulangan '
                .'harus punya pasangan, karena koreksinya selisih rata-rata keduanya.',
                $titik['titik_ke'], count($standar), count($uut),
            )];
        }

        $nominal = $this->tabel->nominalTerdekat($setPointDetik);
        $koreksiStdMs = $nominal === null ? null : $this->tabel->koreksiMs($nominal);

        if ($koreksiStdMs === null) {
            // Ditampung dulu — `end()` menerima REFERENSI. Alasan lengkapnya di
            // `PutaranCalculator`; cabang ini pun dulu nggak pernah punya jalan
            // masuk, jadi kesalahannya ikut nggak pernah kelihatan.
            $pita = $this->tabel->sertifikat();

            return ['hasil' => null, 'budget' => [], 'alasan' => sprintf(
                'Set point %s detik ada di luar jangkauan sertifikat kalibrator stopwatch '
                .'(%s–%s detik) — koreksi standarnya nggak ada, jadi titik ini nggak dihitung. '
                .'Kalibrasi di luar jangkauan itu keputusan manajer teknis, bukan angka yang '
                .'boleh ditebak dari baris terdekat.',
                $setPointDetik,
                $pita[0]['nominal_detik'] ?? '-',
                end($pita)['nominal_detik'] ?? '-',
            )];
        }

        $uSertifikat = $this->tabel->u95Sertifikat($nominal);

        if ($uSertifikat === null) {
            return ['hasil' => null, 'budget' => [], 'alasan' => sprintf(
                'Nominal %s detik ada DI BAWAH pita ketidakpastian pertama sertifikat '
                .'kalibrator stopwatch (5 detik) — U95-nya nggak punya sumber.',
                $nominal,
            )];
        }

        $n = count($standar);
        $rataStandar = array_sum($standar) / $n;
        $rataUut = array_sum($uut) / $n;
        $terkoreksiMs = $rataStandar + $koreksiStdMs;
        $koreksiMs = $terkoreksiMs - $rataUut;

        // Simpangan baku terbesar di antara kedua sisi — master mengambil MAX
        // lintas delapan kolomnya, dan kedua deret ini padanannya.
        $sd = max(
            $this->standarDeviasi($standar, $rataStandar),
            $this->standarDeviasi($uut, $rataUut),
        );

        $budget = $this->budget($uSertifikat, $sd / 1000.0, $n, (float) $konteks['resolusi_uut_detik']);

        $agregat = ($this->gum ??= new GumCalculator)->agregasiBudget(array_map(
            static fn (array $k): array => ['u' => $k['u'], 'ci' => $k['ci'], 'vi' => $k['vi']],
            $budget,
        ));

        $u95 = max($agregat['ketidakpastian_diperluas'], (float) ($konteks['cmc'] ?? 0.0));

        $typeB = sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter($budget, static fn (array $k): bool => $k['distribusi'] !== 't-student'),
        )));

        $galat = $this->persisMaster() ? $this->galatMaster((int) $titik['titik_ke']) : null;

        if ($galat !== null) {
            // Set Point 2 dan seterusnya di master: uc, v_eff, U `#REF!`; k diketik 2 (Set Point 3 `#REF!`).
            // Tidak ada angka karangan: kolom numerik dikosongkan, penandanya di `galat_excel`. U95 tercetak
            // satu kotak (`SERTIFIKAT!X19 = AC20`, Set Point 1) diisi pemanggil dari titik pertama.
            $agregat['ketidakpastian_gabungan'] = null;
            $agregat['derajat_kebebasan_efektif'] = null;
            $agregat['faktor_cakupan_k'] = $galat['k_diketik'];
            $agregat['ketidakpastian_diperluas'] = null;
            $u95 = null;
        }

        return [
            'hasil' => [
                'titik_ke' => (int) $titik['titik_ke'],
                'titik_ukur' => $setPointDetik,
                'nominal_standar' => $nominal,
                'koreksi_standar_ms' => $koreksiStdMs,
                // Kolom sertifikat bersatuan DETIK — master menyimpan mentahnya
                // dalam milidetik lalu membaginya 1000 waktu masuk budget.
                'rata_rata' => $rataUut / 1000.0,
                'rata_rata_standar' => $rataStandar / 1000.0,
                'nilai_terkoreksi' => $terkoreksiMs / 1000.0,
                'koreksi' => $koreksiMs / 1000.0,
                'error' => -$koreksiMs / 1000.0,
                'standar_deviasi' => $sd / 1000.0,
                'jumlah_pengulangan' => $n,
                'type_a' => ($sd / 1000.0) / sqrt($n),
                'ketidakpastian_gabungan' => $agregat['ketidakpastian_gabungan'],
                'derajat_kebebasan_efektif' => $agregat['derajat_kebebasan_efektif'],
                'faktor_cakupan_k' => $agregat['faktor_cakupan_k'],
                'ketidakpastian_diperluas' => $agregat['ketidakpastian_diperluas'],
                'u95_sertifikat' => $u95,
                'type_b' => $typeB,
                'galat_excel' => $galat,
            ],
            'budget' => $budget,
            'alasan' => null,
        ];
    }

    /**
     * Enam komponen budget, urutannya sama dengan blok `Set Point 1` master.
     *
     * @return list<array{sumber: string, keterangan: string, distribusi: string, u: float, ci: float, vi: float}>
     */
    private function budget(float $uSertifikat, float $sdDetik, int $n, float $resolusiUut): array
    {
        $sqrt3 = sqrt(3);
        $driftDetik = $this->tabel->driftMs($this->tabelLengkap()) / 1000.0;

        return [
            [
                'sumber' => 'ketidakpastian_standar',
                'keterangan' => sprintf(
                    'Sertifikat kalibrator stopwatch %s (U95=%s s, k=2)',
                    $this->tabel->standar()['seri'], $uSertifikat,
                ),
                'distribusi' => 'normal',
                'u' => $uSertifikat / 2.0,
                'ci' => 1.0,
                'vi' => 60.0,
            ],
            [
                'sumber' => 'resolusi_alat',
                'keterangan' => sprintf('Daya baca alat yang dikalibrasi %s s', $resolusiUut),
                'distribusi' => 'persegi',
                'u' => ($resolusiUut / 2.0) / $sqrt3,
                'ci' => 1.0,
                'vi' => 1_000_000.0,
            ],
            [
                'sumber' => 'drift_standar',
                'keterangan' => sprintf(
                    'Drift stopwatch standar (%s s dari %d sertifikat)',
                    $driftDetik, $this->tabel->jumlahSnapshotDrift(),
                ),
                'distribusi' => 'persegi',
                'u' => $driftDetik / $sqrt3,
                'ci' => 1.0,
                'vi' => 1_000_000.0,
            ],
            [
                'sumber' => 'pengulangan_pembacaan',
                'keterangan' => sprintf('Pengulangan %d pembacaan (Type A)', $n),
                'distribusi' => 't-student',
                'u' => $sdDetik / sqrt($n),
                'ci' => 1.0,
                'vi' => (float) max($n - 1, 1),
            ],
            [
                'sumber' => 'human_reaction_rata',
                'keterangan' => 'Waktu reaksi operator, rata-rata terbesar dari 4 operator (uHRTB)',
                'distribusi' => 'normal',
                'u' => $this->tabel->uHumanReactionRata($this->tabelLengkap()) / 2.0,
                'ci' => 1.0,
                'vi' => 60.0,
            ],
            [
                'sumber' => 'human_reaction_sebaran',
                'keterangan' => 'Waktu reaksi operator, simpangan baku terbesar dari 4 operator (uHRTSD)',
                'distribusi' => 'persegi',
                'u' => $this->tabel->uHumanReactionStdev() / $sqrt3,
                'ci' => 1.0,
                'vi' => 1_000_000.0,
            ],
        ];
    }

    /**
     * @param  list<mixed>  $nilai
     * @return list<float>
     */
    private function bersihkan(array $nilai): array
    {
        return array_map(
            static fn ($v): float => (float) $v,
            array_values(array_filter($nilai, static fn ($v): bool => is_numeric($v))),
        );
    }

    /** @param  list<float>  $nilai */
    private function standarDeviasi(array $nilai, float $rata): float
    {
        $n = count($nilai);

        if ($n < 2) {
            return 0.0;
        }

        return sqrt(array_sum(array_map(
            static fn (float $x): float => ($x - $rata) ** 2,
            $nilai,
        )) / ($n - 1));
    }
}
