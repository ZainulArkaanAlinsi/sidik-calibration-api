<?php

namespace App\Services\LembarHitung;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\RawMeasurement;
use App\Models\WorkbookMaster;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\TabelStandarMicrometer;
use App\Services\GumCalculator;
use App\Services\Studio\Workbook\ProfilWorkbook;
use App\Support\MicrometerMentah;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Lembar Hitung sebagai hitungan RESMI (fase 2). Berlaku hanya bila versi rumus
 * pada tanggal kalibrasi ber-`sumber = database` dengan mesin `lembar_hitung`;
 * tanpa versi itu profil PHP jalan seperti biasa.
 *
 * Angka hasil profil PHP ditimpa angka lembar. Kalau lembar gagal, titiknya
 * TIDAK dihitung — tidak pernah diam-diam jatuh ke angka PHP.
 */
class LembarResmi
{
    public const MESIN = 'lembar_hitung';

    /** `false` = paksa profil PHP; versi = paksa versi itu (gerbang); `null` = ikut database. */
    private static FormulaVersion|false|null $paksa = null;

    public function __construct(private readonly PenghitungLembar $lembar) {}

    /** Jalankan dengan sumber hitung dipaksa, untuk gerbang dan bayangan. */
    public static function dengan(FormulaVersion|false $paksa, \Closure $jalankan): mixed
    {
        $sebelum = self::$paksa;
        self::$paksa = $paksa;

        try {
            return $jalankan();
        } finally {
            self::$paksa = $sebelum;
        }
    }

    public function versi(Equipment $alat, \DateTimeInterface $tanggal, CalibrationProfile $profil): ?FormulaVersion
    {
        if (self::$paksa !== null) {
            return self::$paksa === false ? null : self::$paksa;
        }

        if ($alat->organization_id === null) {
            return null;
        }

        $formula = Formula::query()
            ->where('organization_id', $alat->organization_id)
            // Jenis workbook: kode formula lembar-nya sendiri, bukan `gum-generik` bersama.
            ->where('kode', $profil instanceof ProfilWorkbook ? $profil->kodeFormulaLembar() : $profil->kodeFormula())
            ->first();

        if ($formula === null) {
            return null;
        }

        // Aturan pilih yang sama dengan stempel `RumusKalibrasi::versiUntukProfil()`.
        $versi = $formula->versiPadaTanggal(Carbon::instance($tanggal)->toDateString()) ?? $formula->versiAktif();

        return $versi?->sumber === FormulaVersion::SUMBER_DATABASE && ($versi->ekspresi['mesin'] ?? null) === self::MESIN
            ? $versi
            : null;
    }

    public static function sidikPengikat(string $kodeProfil): string
    {
        // Akhir baris dinormalkan: checkout Windows tidak boleh mengubah sidik.
        return hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents(database_path("data/lembar-hitung/{$kodeProfil}.json"))));
    }

    /**
     * @param  array<string, mixed>  $hasil  keluaran `MicrometerCalculator::hitungSesi()`
     * @param  array<string, mixed>  $konteks  konteks tingkat sesi
     * @param  list<array{titik_ke: int, nominal: list<float>, pembacaan: list<float>}>  $masukan  dalam mm
     * @param  array{kapasitas_mm: float, resolusi_mm: float, pra_evaluasi: list<float>}  $blok
     * @return array<string, mixed>
     *
     * @throws GagalLembar
     */
    public function timpa(array $hasil, Equipment $alat, array $konteks, array $masukan, array $blok, \DateTimeInterface $tanggal, FormulaVersion $versi): array
    {
        if (self::sidikPengikat('micrometer') !== ($versi->ekspresi['pengikat_sha256'] ?? null)) {
            throw new GagalLembar('pengikat_berubah', 'Pengikat sel berubah sejak versi rumus ini diaktifkan. Aktifkan versi baru.');
        }

        try {
            $lembar = $this->hitungLembar($alat, $konteks, $masukan, $tanggal, $versi);
        } catch (AcuanBedaDariWorkbook $e) {
            // Tabel standar workbook != versi data acuan sesi: lembar tidak dipakai, profil PHP (versi DB) yang menghitung.
            return $hasil + ['lembar_dilewati' => $e->getMessage(), 'lembar_dilewati_selisih' => $e->selisih];
        }
        $angka = static function (mixed $v, string $nama): float {
            if (! is_int($v) && ! is_float($v)) {
                throw new GagalLembar('keluaran_kosong', "Lembar tidak menghasilkan angka untuk {$nama}.");
            }

            return (float) $v;
        };
        $asli = $hasil;

        foreach ($hasil['titik'] as $i => $t) {
            $l = $lembar['titik'][$t['titik_ke']] ?? null;

            if ($l === null) {
                throw new GagalLembar('titik_hilang', "Lembar tidak menghitung titik {$t['titik_ke']}.");
            }

            $hasil['titik'][$i] = [
                ...$t,
                'total_nominal' => $angka($l['titik_ukur'], 'titik ukur'),
                'standar_terkoreksi' => $angka($l['titik_ukur'], 'titik ukur'),
                'rata_rata' => $angka($l['rata_rata'], 'rata-rata'),
                'koreksi' => $angka($l['koreksi'], 'koreksi'),
                'simpangan_baku' => $angka($l['standar_deviasi'], 'simpangan baku'),
                'jumlah_pengulangan' => (int) $l['jumlah_pengulangan'],
            ];
        }

        $kuadratB = 0.0;

        foreach ($hasil['budget'] as $i => $k) {
            $b = $lembar['budget'][$k['sumber']] ?? [];
            $hasil['budget'][$i] = [
                ...$k,
                'u' => $angka($b['u_baku'] ?? null, "u {$k['sumber']}"),
                'ci' => $angka($b['ci'] ?? null, "ci {$k['sumber']}"),
                'vi' => $angka($b['vi'] ?? null, "vi {$k['sumber']}"),
            ];

            if ($k['sumber'] !== 'pengulangan') {
                $kuadratB += $angka($b['kontribusi'] ?? null, "uici {$k['sumber']}") ** 2;
            }
        }

        $s = $lembar['sesi'];
        // Sel U95 sertifikat bersatuan alat; budget bersatuan µm.
        $u95 = $angka($s['u95_sertifikat'], 'U95 sertifikat') * $lembar['faktor_ke_mm'] * 1000;

        $hasil['ketidakpastian_gabungan'] = $angka($s['ketidakpastian_gabungan'], 'uc');
        $hasil['derajat_kebebasan_efektif'] = $angka($s['derajat_kebebasan_efektif'], 'veff');
        $hasil['faktor_cakupan_k'] = $angka($s['faktor_cakupan_k'], 'k');
        $hasil['ketidakpastian_diperluas'] = $angka($s['u95_hitung'], 'U95');
        $hasil['u95_sertifikat'] = $u95;
        $hasil['type_b'] = sqrt($kuadratB);
        // Pra-evaluasi identik ikut master (terbit). Kurang dari dua bacaan itu
        // data hilang, tetap ditahan.
        $hasil['boleh_terbit'] = count($blok['pra_evaluasi']) >= 2 && $blok['resolusi_mm'] > 0.0;
        $hasil['ditolak'] = array_values(array_filter($hasil['ditolak'], static fn (array $d): bool => (int) $d['titik_ke'] !== 0));

        $gum = (new GumCalculator)->agregasiBudget(array_map(
            static fn (array $k): array => ['u' => $k['u'], 'ci' => $k['ci'], 'vi' => $k['vi']],
            $hasil['budget'],
        ));
        $lantai = $hasil['pita_cmc']['u95_um'] ?? null;
        $u95Gum = $lantai === null ? $gum['ketidakpastian_diperluas'] : max($gum['ketidakpastian_diperluas'], (float) $lantai);

        $hasil['lembar'] = [
            'versi' => (int) $versi->nomor_versi,
            'workbook_sha256' => $lembar['workbook']['sha256'],
            'agregasi_beda_dari_gum' => ! (BayanganLembar::sama($gum['ketidakpastian_gabungan'], $hasil['ketidakpastian_gabungan'])
                && BayanganLembar::sama((float) $gum['faktor_cakupan_k'], $hasil['faktor_cakupan_k'])
                && BayanganLembar::sama($u95Gum, $u95)),
            'u95_gum_um' => $u95Gum,
            'u95_lembar_um' => $u95,
            'u95_php_um' => $asli['boleh_terbit'] ? $asli['u95_sertifikat'] : null,
            'pra_evaluasi_identik' => count($blok['pra_evaluasi']) >= 2 && max($blok['pra_evaluasi']) === min($blok['pra_evaluasi']),
        ];

        return $hasil;
    }

    /** @return array<string, mixed> */
    private function hitungLembar(Equipment $alat, array $konteks, array $masukan, \DateTimeInterface $tanggal, FormulaVersion $versi): array
    {
        // Sebelum sertifikat balok, master memberi umur drift negatif. Keputusan
        // pemilik: drift 0, jadi tanggal acuan dijepit ke tanggal sertifikat.
        $sertifikat = (new TabelStandarMicrometer)->standar()['tanggal_kalibrasi'];
        $tanggalHitung = max(Carbon::instance($tanggal)->toDateString(), Carbon::parse($sertifikat)->toDateString());
        $suhu = $konteks['suhu_ruang_rata'] ?? null;

        $kunci = 'lembar:'.hash('sha256', serialize([
            $versi->id, $versi->ekspresi, $alat->organization_id, (string) $alat->range_max,
            $konteks['spesifikasi_alat'] ?? null, $suhu, $tanggalHitung, $masukan,
            // Master diganti/diarsipkan atau mesin hitung berubah = hitung ulang.
            WorkbookMaster::query()->where('organization_id', $alat->organization_id)->where('kode_profil', 'micrometer')
                ->where('aktif', true)->whereNull('diarsipkan_pada')->orderBy('id')->pluck('sha256', 'id')->all(),
            getenv('RENDER_GIT_COMMIT'),
            // Isi data acuan yang berlaku untuk sesi ini: disunting = hitung ulang + periksa lagi.
            app(SumberAcuan::class)->isi('micrometer', database_path('data/tabel-standar-micrometer.json')),
        ]));

        if (is_array($ada = Cache::get($kunci))) {
            return $ada;
        }

        $baris = [];

        foreach ($masukan as $m) {
            foreach ([MicrometerMentah::PERAN_BALOK => $m['nominal'], MicrometerMentah::PERAN_PEMBACAAN => $m['pembacaan']] as $peran => $deret) {
                foreach (array_values($deret) as $i => $nilai) {
                    $baris[] = (new RawMeasurement)->forceFill([
                        'titik_ke' => $m['titik_ke'], 'peran_sensor' => $peran, 'sensor_ke' => $i + 1,
                        'pembacaan' => $nilai, 'satuan' => 'mm', 'tahap' => 'sesudah_adjustment',
                    ]);
                }
            }
        }

        // Sesi di memori: tidak pernah disimpan. Kolom yang tidak memengaruhi
        // angka (kelembapan, thermohygro, tanggal terima) dibiarkan kosong.
        $sesi = (new CalibrationSession)->forceFill([
            'organization_id' => $alat->organization_id,
            'spesifikasi_alat' => $konteks['spesifikasi_alat'] ?? [],
            'tanggal_kalibrasi' => $tanggalHitung,
            'suhu_awal' => $suhu,
            'suhu_akhir' => $suhu,
        ]);
        $sesi->setRelation('equipment', $alat);
        $sesi->setRelation('rawMeasurements', (new RawMeasurement)->newCollection($baris));

        $this->siapkanMemori();
        $hasil = $this->lembar->hitung($sesi, 'micrometer', app()->runningInConsole() ? 600.0 : 50.0);

        $disahkan = $versi->ekspresi['workbook'][$hasil['varian']]['sha256'] ?? null;

        if ($disahkan !== $hasil['workbook']['sha256']) {
            throw new GagalLembar('workbook_berubah', "Workbook master varian {$hasil['varian']} berbeda dari yang disahkan di versi rumus ini. Aktifkan versi baru.");
        }

        Cache::put($kunci, $hasil, now()->addDay());

        return $hasil;
    }

    private function siapkanMemori(): void
    {
        $batas = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($batas > 0 && $batas < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
    }
}
