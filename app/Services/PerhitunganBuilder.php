<?php

namespace App\Services;

use App\Models\CalibrationSession;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\TitikUkurSesi;
use Illuminate\Support\Collection;

/**
 * Lembar PERHITUNGAN — tampilan sisi ADMIN dari satu sesi kalibrasi.
 *
 * Bentuknya ngikutin sheet "PERHITUNGAN" di `Master Olah Data_pH for trial.xlsm`
 * yang selama ini dipakai lab: identitas alat & customer, blok perhitungan
 * kondisi lingkungan, lalu dua tabel hasil (sebelum & sesudah adjustment) yang
 * masing-masing ditutup baris Average, Correction, dan STDEV.
 *
 * Yang penting dipahami: SEMUA angka di sini TURUNAN dari lembar kerja teknisi.
 * Nggak ada satu pun yang diketik ulang admin. Teknisi ngisi pembacaan + suhu
 * larutan, sisanya dihitung — itu inti "Excel diganti Admin Panel": hasilnya
 * sama persis, tapi nggak ada lagi salin-tempel antar sheet.
 *
 * DUA HAL YANG GAMPANG KEBALIK, jadi ditulis di sini:
 *
 * 1. `Correction` di lembar PERHITUNGAN = Average − Standard (error alatnya).
 *    `Correction` di SERTIFIKAT = Standard − Average (angka yang harus
 *    ditambahkan ke pembacaan). Dua-duanya bener, tandanya kebalikan. Jangan
 *    dipakai silang.
 * 2. Nilai `Standard` di sini BUKAN nilai nominal buffer (4,00), tapi nilai
 *    buffer pada SUHU LARUTAN saat itu (4,0092252 di 22,2 °C) — dihitung dari
 *    persamaan di sertifikat buffer. Makanya tabel sebelum & sesudah
 *    adjustment bisa punya nilai standar yang beda dikit: suhunya beda.
 */
class PerhitunganBuilder
{
    public function __construct(
        private readonly KondisiLingkungan $kondisi,
        private readonly CalibrationProfileRegistry $registry = new CalibrationProfileRegistry,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function bangun(CalibrationSession $sesi): array
    {
        $sesi->loadMissing([
            'equipment.customer', 'teknisi', 'standard', 'thermohygro',
            'rawMeasurements', 'uncertaintyCalculations.standard',
        ]);

        $profil = $sesi->equipment !== null
            ? $this->registry->untukAlat($sesi->equipment)
            : $this->registry->default();

        return [
            'nomor_sesi' => $sesi->nomor_sesi,
            'identitas_alat' => $this->identitasAlat($sesi),
            'identitas_customer' => $this->identitasCustomer($sesi),
            'kondisi_lingkungan' => [
                'suhu' => $this->kondisi->hitung($sesi, 'suhu'),
                'kelembaban' => $this->kondisi->hitung($sesi, 'kelembaban'),
                'thermohygro' => $sesi->thermohygro?->nama,
                'thermohygro_serial' => $sesi->thermohygro?->serial_number,
            ],
            'hasil' => [
                $this->tabel($sesi, 'sebelum_adjustment', 'Before Adjustment Reading', $profil),
                $this->tabel($sesi, 'sesudah_adjustment', 'After Adjustment Reading', $profil),
            ],
            // Versi data acuan yang MENGHITUNG angka di atas, dibaca dari
            // stempel `uncertainty_calculations.paket_acuan_versi_id` (Studio
            // Data Acuan FR-20). `null` = tanpa stempel / tidak seragam —
            // tidak ditebak dari tanggal.
            'paket_acuan_versi' => app(PenentuVersiAcuan::class)->ringkasanStempel($sesi),
        ];
    }

    /** @return array<string, mixed> */
    private function identitasAlat(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        return [
            'nama_alat' => $alat?->nama_alat,
            'merk' => $alat?->merk,
            'type' => $alat?->model,
            'no_seri' => $alat?->serial_number,
            'rentang_ukur' => $alat && ($alat->range_min !== null || $alat->range_max !== null)
                ? ($alat->range_min ?? 0).'-'.($alat->range_max ?? 0)
                : null,
            'kapasitas_max' => $alat?->range_max !== null ? (float) $alat->range_max : null,
            'resolusi' => $alat?->resolusi !== null ? (float) $alat->resolusi : null,
            'satuan' => $alat?->satuan,
        ];
    }

    /** @return array<string, mixed> */
    private function identitasCustomer(CalibrationSession $sesi): array
    {
        return [
            'nama' => $sesi->equipment?->customer?->nama,
            'alamat' => $sesi->equipment?->customer?->alamat,
            'tanggal_terima' => $sesi->tanggal_terima?->toDateString(),
            'tanggal_kalibrasi' => $sesi->tanggal_kalibrasi?->toDateString(),
        ];
    }

    /**
     * Satu tabel hasil (sebelum / sesudah adjustment), lengkap dengan baris
     * Average, Correction, STDEV, dan MAX STDEV.
     *
     * @return array<string, mixed>
     */
    private function tabel(CalibrationSession $sesi, string $tahap, string $judul, CalibrationProfile $profil): array
    {
        // Baris nominal standar (keping balok ukur, slot Caliper Checker) hidup di
        // sumbu yang sama dengan pembacaan UUT; kalau ikut dirata-rata, layar ini
        // menampilkan Average/Correction/STDEV yang salah walau sertifikatnya
        // benar. Profil yang menyimpan baris seperti itu menyebutnya sendiri.
        $bukanPembacaan = $profil->peranBukanPembacaan();

        /** @var Collection<int, Collection<int, RawMeasurement>> $perTitik */
        $perTitik = $sesi->rawMeasurements
            ->where('tahap', $tahap)
            ->reject(static fn (RawMeasurement $m): bool => $bukanPembacaan !== []
                && in_array((string) $m->peran_sensor, $bukanPembacaan, true))
            ->sortBy([['titik_ke', 'asc'], ['pembacaan_ke', 'asc']])
            ->groupBy('titik_ke');

        $standarPerTitik = $sesi->uncertaintyCalculations->keyBy('titik_ke');

        $titik = $perTitik
            ->map(function (Collection $pembacaan, int|string $titikKe) use ($sesi, $standarPerTitik, $profil, $bukanPembacaan): array {
                $nilai = $pembacaan->map(fn (RawMeasurement $m): float => (float) $m->pembacaan)->values();
                $suhu = $pembacaan
                    ->map(fn (RawMeasurement $m): ?float => $m->suhu !== null ? (float) $m->suhu : null)
                    ->filter(fn (?float $s): bool => $s !== null)
                    ->values();

                $rataSuhu = $suhu->isNotEmpty() ? $suhu->avg() : null;
                $rataNilai = $nilai->isNotEmpty() ? $nilai->avg() : null;

                // Standar yang bener-bener dipakai buat titik ini. Kalau
                // hitungannya udah jalan, ambil standar dari situ — biar lembar
                // perhitungan nggak bisa beda sama angka yang tersimpan.
                $standar = $standarPerTitik->get((int) $titikKe)?->standard ?? $sesi->standard;

                $nilaiStandar = $this->nilaiStandar($standar, $rataSuhu, $pembacaan->first(), $profil, $sesi);

                // Alat ber-standar tumpukan keping: nilai standar titik ini adalah
                // JUMLAH nilai terkoreksi keping yang sudah dihitung dan disimpan
                // (`uncertainty_calculations.titik_ukur`), bukan nominal cetaknya.
                if ($bukanPembacaan !== []) {
                    $tersimpan = $standarPerTitik->get((int) $titikKe)?->titik_ukur;
                    $nilaiStandar = $tersimpan !== null ? (float) $tersimpan : $nilaiStandar;
                }

                $titikUkur = (float) $pembacaan->first()->titik_ukur;

                // Pembacaan yang udah dinormalisasi ke suhu acuan alat. Buat pH/
                // Turbidimeter/Chlorine ini sama persis sama `average` (profilnya
                // balikin angkanya apa adanya); buat Refractometer inilah kolom
                // "Corrected Value" di sheet `PERHITUNGAN` — dan ini juga yang
                // dipakai ngitung Correction, bukan `average` yang mentah.
                $rataTerkoreksi = ($rataNilai !== null && $sesi->equipment !== null)
                    ? $profil->rataRataPadaSuhuAcuan($rataNilai, $rataSuhu, $sesi->equipment)
                    : $rataNilai;

                return [
                    'titik_ke' => (int) $titikKe,
                    'standard' => $nilaiStandar,
                    'standard_nominal' => $titikUkur,
                    'standard_dari_suhu' => $standar?->nilaiPadaSuhu($rataSuhu) !== null,
                    'satuan' => $pembacaan->first()->satuan,
                    // Resolusi per titik (Turbidimeter). null buat alat resolusi
                    // seragam — layar jatuh ke resolusi alat. Ini yang bikin
                    // lembar perhitungan nampilin "4,60" bukan "4,6".
                    //
                    // Lewat varian ber-SESI: pembacaan Anak Timbangan ditulis
                    // sebanyak desimal resolusi neraca yang menimbang keping
                    // itu (format kolom `INPUT DATA` master), dan neracanya
                    // dipilih dari centang sesi. Bawaannya `desimalTitik()`.
                    'desimal' => $profil->desimalTitikSesi($sesi, $titikUkur),
                    'resolusi' => $profil->resolusiTitik($titikUkur),
                    'pembacaan' => $pembacaan
                        ->map(fn (RawMeasurement $m): array => [
                            'repeat' => (int) $m->pembacaan_ke,
                            'nilai' => (float) $m->pembacaan,
                            'suhu' => $m->suhu !== null ? (float) $m->suhu : null,
                        ])
                        ->values()
                        ->all(),
                    // `average` = Observed Value (mentah, apa adanya dari
                    // teknisi). `average_dikoreksi_suhu` = Corrected Value.
                    // Dua-duanya dikirim karena sheet lab nampilin dua-duanya
                    // bersebelahan, dan teknisi perlu lihat pembacaan aslinya
                    // buat ngecek dia nggak salah ketik.
                    'average' => $rataNilai,
                    'average_dikoreksi_suhu' => $rataTerkoreksi,
                    'average_suhu' => $rataSuhu,
                    // Lihat catatan tanda di docblock kelas: di lembar ini
                    // Correction = Average − Standard.
                    'correction' => ($rataTerkoreksi !== null && $nilaiStandar !== null)
                        ? $rataTerkoreksi - $nilaiStandar
                        : null,
                    'stdev' => $this->stdevSampel($nilai->all()),
                ];
            })
            ->values();

        return [
            'tahap' => $tahap,
            'judul' => $judul,
            'titik' => $titik->all(),
            // MAX STDEV per kelompok titik (Spectrophotometer). `max_stdev` di bawah tetap ada dan
            // tidak berubah. null = tidak ada daftar: tabel "Before", alat tanpa kelompok, atau tidak
            // ada titik aktif. Lihat [maxStdevKelompok] untuk apa yang dijamin dan apa yang tidak.
            'max_stdev_kelompok' => $this->maxStdevKelompok($sesi, $tahap, $profil, $titik->all()),
            // MAX STDEV dipakai lab sebagai penanda cepat titik mana yang
            // pembacaannya paling nggak stabil.
            'max_stdev' => $titik->pluck('stdev')->filter(fn (?float $s): bool => $s !== null)->max(),
        ];
    }

    /**
     * MAX STDEV per kelompok titik untuk alat yang budget-nya per kelompok (Spectrophotometer).
     *
     * Daftar ini DITURUNKAN dengan aturan yang sama dengan masukan Type A budget, supaya angka di
     * layar bisa dibaca sebagai angka budget:
     * - hanya tabel "After Adjustment" (`sesudah_adjustment`); budget tidak pernah memakai as-found
     *   (`SiapHitungSesi::dari()`), jadi tabel "Before" tidak punya daftar (null);
     * - titik sesi yang dinonaktifkan teknisi dikeluarkan lewat `TitikUkurSesi::saringSiapHitung()`,
     *   fungsi yang sama dengan jalur budget (`SiapHitungSesi.php` baris akhir);
     * - dibuka di lingkup tanggal kalibrasi sesi, seperti `PenentuVersiAcuan::jalankanDengan()` di
     *   jalur hitung: titik yang dikecualikan parameter keputusan metode harus sama dengan yang
     *   dipakai budget.
     *
     * Yang TIDAK dijamin: ini bukan hasil `SiapHitungSesi` itu sendiri. Daftarnya dibangun dari baris
     * tabel lembar ini, jadi titik yang pembacaannya kurang dari dua dilewati (master memberi
     * `#DIV/0!`), dan angkanya tampil dengan presisi penuh sedangkan master memformat `0.00`.
     * Tidak ada angka hitung yang ditulis atau diubah di sini.
     *
     * @param  list<array<string, mixed>>  $titik  baris tabel hasil `tabel()`
     * @return list<array<string, mixed>>|null null = tidak ada daftar (Before, alat tanpa kelompok, atau tanpa titik aktif)
     */
    private function maxStdevKelompok(CalibrationSession $sesi, string $tahap, CalibrationProfile $profil, array $titik): ?array
    {
        if ($tahap !== 'sesudah_adjustment' || $titik === []) {
            return null;
        }

        $masukan = array_map(
            static fn (array $t): array => ['titik_ke' => $t['titik_ke'], 'titik_ukur' => $t['standard_nominal']],
            $titik,
        );
        $aktif = array_flip(array_map(
            static fn (array $t): int => (int) $t['titik_ke'],
            TitikUkurSesi::saringSiapHitung($masukan, TitikUkurSesi::dariSesi($sesi))[0],
        ));
        $titikAktif = array_values(array_filter(
            $titik,
            static fn (array $t): bool => isset($aktif[(int) $t['titik_ke']]),
        ));

        if ($titikAktif === []) {
            return null;
        }

        return app(ParameterKeputusanMetode::class)->untukTanggal(
            $sesi->tanggal_kalibrasi ?? now(),
            fn (): ?array => $profil->maxStdevPerKelompok($titikAktif),
        );
    }

    /**
     * Nilai standar di titik ini. Prioritas persamaan suhu dari sertifikat
     * buffer; kalau standarnya nggak punya (atau suhu larutan nggak dicatat),
     * jatuh ke nilai nominal yang diisi teknisi.
     */
    private function nilaiStandar(?Standard $standar, ?float $rataSuhu, ?RawMeasurement $contoh, CalibrationProfile $profil, CalibrationSession $sesi): ?float
    {
        $nominal = $contoh !== null ? (float) $contoh->titik_ukur : null;
        $dariKurva = null;

        if ($standar !== null) {
            // Lewat profil dan di lingkup tanggal sesi, sama dengan jalur hitung
            // (`GumCalculator::hitungTitik`): lembar perhitungan tidak boleh menampilkan
            // nilai acuan yang berbeda dari yang dipakai menghitung. Bawaannya
            // `Standard::nilaiPadaSuhu()` persis seperti sebelum parameter keputusan metode.
            $faktor = $nominal !== null && $sesi->equipment !== null
                ? $profil->faktorKanonik($nominal, $sesi->equipment)
                : 1.0;
            $kanonik = $nominal !== null ? $nominal * $faktor : 0.0;

            $dariKurva = app(ParameterKeputusanMetode::class)->untukTanggal(
                $sesi->tanggal_kalibrasi,
                fn (): ?float => $profil->nilaiAcuanStandar($standar, $rataSuhu, $kanonik, $faktor !== 1.0),
            );
        }

        return $dariKurva ?? $nominal;
    }

    /**
     * Standar deviasi SAMPEL (pembagi n−1) — sama persis sama fungsi STDEV di
     * Excel yang dipakai lembar aslinya, dan sama sama `GumCalculator`.
     *
     * @param  list<float>  $nilai
     */
    private function stdevSampel(array $nilai): ?float
    {
        $n = count($nilai);

        if ($n < 2) {
            return $n === 1 ? 0.0 : null;
        }

        $rata = array_sum($nilai) / $n;
        $jumlah = array_sum(array_map(fn (float $x): float => ($x - $rata) ** 2, $nilai));

        return sqrt($jumlah / ($n - 1));
    }
}
