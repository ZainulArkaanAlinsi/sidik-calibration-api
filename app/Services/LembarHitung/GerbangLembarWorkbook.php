<?php

namespace App\Services\LembarHitung;

use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\WorkbookMaster;
use App\Services\RumusKalibrasi;
use App\Services\Studio\Hitung\GagalHitung;
use App\Services\Studio\Hitung\GrafDependensi;
use App\Services\Studio\Hitung\HitungWorkbook;
use App\Services\Studio\Hitung\MesinHitung;
use App\Services\Studio\Hitung\ModelHitung;
use App\Services\Studio\Hitung\SumberModelHitung;
use App\Services\Studio\Workbook\ProfilWorkbook;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Throwable;

/**
 * Gerbang paritas + aktivasi Lembar Hitung untuk jenis alat berbasis workbook
 * (tanpa profil PHP). Keputusan pemilik 15 Des 2026:
 *
 *  - Pembanding = nilai Excel TERSIMPAN (cache) di workbook master itu sendiri:
 *    input contoh di sheet master → output tersimpan. Tidak ada profil PHP.
 *  - Tidak ada pengesah orang kedua: lolos = langsung berlaku (`created_by` =
 *    pengimpor); tidak lolos = TIDAK menahan sesi, jenis tetap `gum-generik`,
 *    alasannya dicatat terbaca di `catatan` workbook (Diaudit) dan ringkasan impor.
 *  - Persis Excel: sel rusak (#REF!, #NAME?) tidak diperbaiki. Yang tidak boleh:
 *    sel hasil yang tak terhitung menjadi 0 — itu titik `belum_dihitung`.
 *
 * Yang dibuktikan gerbang: (1) mesin hitung mereproduksi nilai tersimpan SEMUA
 * rumus workbook (kecuali yang bergantung NOW()/TODAY(), dihitung terpisah);
 * (2) lewat jalur produksi yang sama (tulis sel masukan dari "sesi" berisi data
 * contoh sheet INPUT → baca kolom hasil) angkanya sama dengan nilai tersimpan.
 * Yang TIDAK dibuktikan: bahwa kolom yang dikenali dari judulnya memang yang
 * dimaksud lab — itu sebabnya jenis ini tetap `perlu_dicek`.
 */
final class GerbangLembarWorkbook
{
    /** Selisih relatif yang dianggap sama; mesin dan Excel sama-sama IEEE, selisihnya ULP. */
    public const TOLERANSI_RELATIF = 1e-9;

    /** Lantai absolut sangat kecil: nilai kecil (U dalam µm) tetap diuji ketat. */
    public const LANTAI_ABSOLUT = 1e-15;

    private const GALAT_EXCEL = ['#NULL!', '#DIV/0!', '#VALUE!', '#REF!', '#NAME?', '#NUM!', '#N/A', '#SPILL!', '#CALC!', '#GETTING_DATA'];

    public function __construct(
        private readonly SumberModelHitung $sumber,
        private readonly MesinHitung $mesin,
        private readonly HitungLembarWorkbook $hitung,
        private readonly RumusKalibrasi $rumus,
    ) {}

    /** Jenis ini berhak Lembar Hitung workbook? (aktif, tanpa profil kode/keluarga, xlsm dengan berkas asli.) */
    public static function berlaku(WorkbookMaster $wb): bool
    {
        return $wb->aktif === true
            && $wb->diarsipkan_pada === null
            && $wb->kode_profil === null
            && $wb->keluarga === null
            && $wb->kunci_jenis !== null
            && $wb->sumber === WorkbookMaster::SUMBER_XLSM
            && $wb->berkasAsliTersimpan();
    }

    /**
     * Gerbang paritas. Tidak menulis apa pun.
     *
     * @return array<string, mixed> `lolos`, `kode`, `alasan`, `pengikat`, `ringkasan`
     */
    public function periksa(WorkbookMaster $wb, float $batasDetik): array
    {
        try {
            [$model, $graf] = $this->sumber->ambil($wb);
        } catch (GagalHitung $e) {
            return $this->gagal($e->kode, $e->getMessage());
        }

        try {
            $pengikat = PengikatWorkbook::turunkan($model, $graf);
            $ringkasan = ['titik' => count($pengikat['masukan']['baris'])];
            $tenggat = microtime(true) + $batasDetik;

            try {
                $hasil = $this->mesin->hitung($model, $graf, [], HitungWorkbook::serialWaktu(null), true, $tenggat);
            } catch (GagalHitung $e) {
                throw new GagalLembar($e->kode, $e->getMessage());
            }

            $waktu = array_fill_keys($graf->volatil, true) + ($graf->volatil === [] ? [] : $graf->penutupan($graf->volatil));
            $sisa = $this->hitung->sisaCache($graf, $hasil, []);
            $banding = $this->bandingkanSemua($model, $hasil->nilai, $hasil->galat, $waktu, $sisa);
            $ringkasan += $banding['ringkasan'];
            $ringkasan['definisi_sel'] = $this->definisi($model, $pengikat);

            $this->periksaKeluaran($pengikat, $waktu, $hasil->galat, $sisa);
            $selModel = $this->hitung->selModel($model);
            $ringkasan['sel_beda_jalur'] = $this->ujiJalur($model, $graf, $pengikat, $selModel, $tenggat - microtime(true));

            $beda = $banding['ringkasan']['sel_beda'] + count($ringkasan['sel_beda_jalur']);

            if ($beda > 0) {
                return $this->gagal('paritas_beda', "{$beda} sel hasil hitung berbeda dari nilai Excel tersimpan di master.", $pengikat, $ringkasan + ['contoh_beda' => $banding['contoh']]);
            }

            return ['lolos' => true, 'kode' => null, 'alasan' => null, 'pengikat' => $pengikat, 'ringkasan' => $ringkasan];
        } catch (GagalLembar $e) {
            return $this->gagal($e->kode, $e->getMessage(), $pengikat ?? null, $ringkasan ?? []);
        }
    }

    /**
     * Dipanggil impor: gerbang → aktif (lolos) atau catatan (tidak lolos). Tidak
     * pernah melempar — impor tidak boleh gagal karena gerbang.
     *
     * @return array<string, mixed>|null null = jenis ini tidak berhak Lembar Hitung
     */
    public function jalankanDariImpor(WorkbookMaster $wb, ?int $oleh): ?array
    {
        if (! self::berlaku($wb)) {
            return null;
        }

        try {
            return $this->terapkan($wb, $oleh, $this->periksa($wb, app()->runningInConsole() ? 600.0 : 50.0), Carbon::now()->startOfDay(), true);
        } catch (Throwable $e) {
            $laporan = $this->gagal('gerbang_tak_berjalan', 'Gerbang paritas tidak berjalan: '.mb_substr($e->getMessage(), 0, 160));

            try {
                $this->catat($wb, $laporan, null);
            } catch (Throwable) {
                // Catatan gagal tidak boleh menggagalkan impor.
            }

            return ['status' => 'tidak_lolos', 'kode' => $laporan['kode'], 'alasan' => $laporan['alasan']];
        }
    }

    /**
     * Terapkan hasil gerbang. `$tulis=false` = dry-run (tanpa menulis).
     *
     * @param  array<string, mixed>  $laporan
     * @return array<string, mixed>
     */
    public function terapkan(WorkbookMaster $wb, ?int $oleh, array $laporan, Carbon $mulai, bool $tulis): array
    {
        $ringkas = ['kode' => $laporan['kode'], 'alasan' => $laporan['alasan'], 'ringkasan' => $laporan['ringkasan']];
        $profil = ProfilWorkbook::dari($wb);

        if (! $laporan['lolos']) {
            if (! $tulis) {
                return ['status' => 'tidak_lolos'] + $ringkas;
            }

            // Versi lembar yang masih berlaku untuk jenis ini dimatikan: master sudah berganti
            // dan yang baru belum terbukti. Sesi tidak ditahan; kembali ke gum-generik.
            $dimatikan = $this->matikanBilaAda($wb, $oleh, $mulai);
            $this->catat($wb, $laporan, null, $dimatikan);

            return ['status' => 'tidak_lolos', 'lembar_dimatikan' => $dimatikan] + $ringkas;
        }

        if (! $tulis) {
            return ['status' => 'lolos_belum_ditulis'] + $ringkas;
        }

        $versi = $this->tulisVersi($wb, $profil, $oleh, $laporan, $mulai);
        $this->catat($wb, $laporan, $versi);

        return ['status' => 'aktif', 'versi' => (int) $versi->nomor_versi, 'berlaku_mulai' => $versi->effective_from->toDateString()] + $ringkas;
    }

    /** Matikan: versi `kode` baru mulai `$mulai` bila ada versi lembar aktif. Hasil: ada yang dimatikan? */
    public function matikanBilaAda(WorkbookMaster $wb, ?int $oleh, Carbon $mulai): bool
    {
        $profil = ProfilWorkbook::dari($wb);
        $formula = Formula::query()
            ->where('organization_id', $wb->organization_id)
            ->where('kode', $profil->kodeFormulaLembar())
            ->first();

        if ($formula === null) {
            return false;
        }

        $aktif = $formula->versions()->where('status', FormulaVersion::STATUS_AKTIF)->orderBy('effective_from')->get();
        $lama = $aktif->last();

        if ($lama === null || $lama->sumber !== FormulaVersion::SUMBER_DATABASE || $lama->effective_until !== null) {
            return false;
        }

        return DB::transaction(function () use ($formula, $lama, $oleh, $mulai): bool {
            // Hari yang sama boleh: rentang versi lama jadi kosong, barisnya tetap untuk stempel.
            if ($lama->effective_from->gt($mulai)) {
                return false;
            }

            $nomor = FormulaVersion::nomorBerikutnya($formula->id);
            $lama->effective_until = $mulai->copy()->subDay();
            $lama->save();

            $formula->versions()->create([
                'organization_id' => $formula->organization_id,
                'nomor_versi' => $nomor,
                'sumber' => FormulaVersion::SUMBER_KODE,
                'parameter' => $lama->parameter,
                'ekspresi' => null,
                'status' => FormulaVersion::STATUS_AKTIF,
                'effective_from' => $mulai->toDateString(),
                'effective_until' => null,
                'catatan' => 'Kembali ke hitungan generik: gerbang paritas workbook baru tidak lolos.',
                'created_by' => $oleh,
            ]);

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $laporan
     */
    private function tulisVersi(WorkbookMaster $wb, ProfilWorkbook $profil, ?int $oleh, array $laporan, Carbon $mulai): FormulaVersion
    {
        $formula = $this->rumus->formulaUntukProfil((int) $wb->organization_id, $profil->untukLembar());
        $ekspresi = [
            'mesin' => LembarResmi::MESIN,
            'jenis' => 'workbook',
            'kunci_jenis' => (string) $wb->kunci_jenis,
            'pengikat' => $laporan['pengikat'],
            'pengikat_sha256' => PengikatWorkbook::sidik($laporan['pengikat']),
            'workbook' => ['id' => (int) $wb->id, 'sha256' => (string) $wb->sha256],
            'paritas' => ['pembanding' => 'nilai_excel_tersimpan', 'ringkasan' => $laporan['ringkasan']],
        ];

        return DB::transaction(function () use ($formula, $mulai, $ekspresi, $oleh, $wb): FormulaVersion {
            $nomor = FormulaVersion::nomorBerikutnya($formula->id);
            $lama = Formula::query()->findOrFail($formula->id)->versions()
                ->where('status', FormulaVersion::STATUS_AKTIF)->orderBy('effective_from')->get()->last();

            // Versi yang mulai di hari yang sama/sesudahnya tidak ditimpa: versi baru menyusul besok.
            if ($lama !== null && $lama->effective_from->gte($mulai)) {
                $mulai = $lama->effective_from->copy()->addDay();
            }

            if ($lama !== null && $lama->effective_until === null) {
                $lama->effective_until = $mulai->copy()->subDay();
                $lama->save();
            }

            return $formula->versions()->create([
                'organization_id' => $formula->organization_id,
                'nomor_versi' => $nomor,
                'sumber' => FormulaVersion::SUMBER_DATABASE,
                'parameter' => $lama?->parameter,
                'ekspresi' => $ekspresi,
                'status' => FormulaVersion::STATUS_AKTIF,
                'effective_from' => $mulai->toDateString(),
                'effective_until' => null,
                'catatan' => 'Lembar Hitung workbook "'.$wb->nama.'" (#'.$wb->id.'): lolos gerbang paritas terhadap nilai Excel tersimpan; '
                    .'berlaku langsung oleh pengimpor (tanpa pengesah kedua, keputusan 15 Des 2026). Agregasi GumCalculator jadi pengawas.',
                'created_by' => $oleh,
            ]);
        });
    }

    /**
     * Catatan terbaca di workbook (Diaudit: sebelum → sesudah tercatat).
     *
     * @param  array<string, mixed>  $laporan
     */
    private function catat(WorkbookMaster $wb, array $laporan, ?FormulaVersion $versi, bool $dimatikan = false): void
    {
        $r = $laporan['ringkasan'] ?? [];
        $teks = $laporan['lolos']
            ? sprintf('Lembar Hitung: gerbang paritas LOLOS (%d sel dibandingkan dengan nilai Excel tersimpan, %d sel rusak ikut Excel, %d bergantung waktu dilewati); berlaku mulai %s (versi %d).',
                (int) ($r['sel_dibandingkan'] ?? 0), (int) ($r['sel_rusak'] ?? 0), (int) ($r['sel_bergantung_waktu'] ?? 0),
                $versi?->effective_from?->toDateString() ?? '-', (int) $versi?->nomor_versi)
            : sprintf('PERINGATAN Lembar Hitung: gerbang paritas TIDAK LOLOS (%s: %s). Jenis ini tetap dihitung gum-generik%s.',
                $laporan['kode'], $laporan['alasan'], $dimatikan ? '; versi lembar sebelumnya dimatikan' : '');

        if ($laporan['lolos'] && isset($r['definisi_sel']['koreksi'])) {
            $teks .= ' Definisi kolom koreksi — '.$r['definisi_sel']['koreksi'].'.';
        }

        if (! $laporan['lolos'] && ($r['contoh_beda'] ?? []) !== []) {
            $teks .= ' Contoh: '.implode('; ', array_map(
                static fn (array $c): string => "{$c['sel']} Excel={$c['cache']} hitung={$c['hitung']}",
                array_slice($r['contoh_beda'], 0, 3),
            )).'.';
        }

        $wb->catatan = trim((string) $wb->catatan.' '.$teks);
        $wb->save();
    }

    /**
     * @param  array<string, mixed>  $nilai
     * @param  array<string, string>  $galat
     * @param  array<string, true>  $waktu
     * @param  array<string, true>  $sisa
     * @return array{ringkasan: array<string, int>, contoh: list<array<string, mixed>>}
     */
    private function bandingkanSemua(ModelHitung $model, array $nilai, array $galat, array $waktu, array $sisa): array
    {
        $r = ['sel_dibandingkan' => 0, 'sel_beda' => 0, 'sel_rusak' => 0, 'sel_bergantung_waktu' => 0, 'sel_dilewati_mesin' => 0, 'sel_tanpa_cache' => 0];
        $contoh = [];

        foreach ($model->lembar as $l) {
            foreach ($l['sel'] as $alamat => $s) {
                if ($s[0] !== DataType::TYPE_FORMULA) {
                    continue;
                }

                $kunci = ModelHitung::kunci($l['judul'], (string) $alamat);
                $cache = $s[2];

                if (is_string($cache) && in_array($cache, self::GALAT_EXCEL, true)) {
                    $r['sel_rusak']++;
                }

                if (isset($waktu[$kunci])) {
                    $r['sel_bergantung_waktu']++;

                    continue;
                }

                if (isset($galat[$kunci]) || isset($sisa[$kunci])) {
                    $r['sel_dilewati_mesin']++;

                    continue;
                }

                if ($cache === null) {
                    $r['sel_tanpa_cache']++;

                    continue;
                }

                $r['sel_dibandingkan']++;

                if (! self::sama($cache, $nilai[$kunci] ?? null)) {
                    $r['sel_beda']++;

                    if (count($contoh) < 10) {
                        $contoh[] = ['sel' => $kunci, 'cache' => self::teks($cache), 'hitung' => self::teks($nilai[$kunci] ?? null)];
                    }
                }
            }
        }

        return ['ringkasan' => $r, 'contoh' => $contoh];
    }

    /**
     * @param  array<string, mixed>  $pengikat
     * @param  array<string, true>  $waktu
     * @param  array<string, string>  $galat
     * @param  array<string, true>  $sisa
     *
     * @throws GagalLembar
     */
    private function periksaKeluaran(array $pengikat, array $waktu, array $galat, array $sisa): void
    {
        $k = $pengikat['keluaran'];

        for ($n = 0; $n < count($pengikat['masukan']['baris']); $n++) {
            foreach ($k['kolom'] as $bidang => $kolom) {
                $kunci = ModelHitung::kunci($k['lembar'], $kolom.($k['baris_awal'] + $n));

                if (isset($waktu[$kunci])) {
                    throw new GagalLembar('keluaran_bergantung_waktu', "Sel hasil {$kunci} bergantung NOW()/TODAY(); nilai tersimpannya tidak bisa dipakai membuktikan paritas.");
                }

                if (isset($galat[$kunci]) || isset($sisa[$kunci])) {
                    throw new GagalLembar('keluaran_tak_terhitung', "Mesin hitung tidak bisa menghitung sel hasil {$kunci} ({$bidang}).");
                }
            }
        }
    }

    /**
     * Jalur produksi dengan "sesi" berisi data contoh sheet INPUT; hasilnya diadu ke nilai tersimpan kolom hasil.
     *
     * @param  array<string, mixed>  $pengikat
     * @param  array<string, array{0: string, 1: mixed}>  $sel
     * @return list<string> sel yang beda
     *
     * @throws GagalLembar
     */
    private function ujiJalur(ModelHitung $model, GrafDependensi $graf, array $pengikat, array $sel, float $sisaDetik): array
    {
        $in = $pengikat['masukan'];
        $titik = [];

        foreach ($in['baris'] as $n => $b) {
            $ukur = $sel[ModelHitung::kunci($in['lembar'], $in['kolom_titik'].$b)][1] ?? null;
            $baca = [];

            foreach ($in['kolom_pembacaan'] as $kolom) {
                $v = $sel[ModelHitung::kunci($in['lembar'], $kolom.$b)] ?? null;

                if ($v !== null && $v[0] === DataType::TYPE_NUMERIC && is_numeric($v[1])) {
                    $baca[] = (float) $v[1];
                }
            }

            $titik[] = ['titik_ke' => $n + 1, 'titik_ukur' => (float) $ukur, 'pembacaan' => $baca];
        }

        $hasil = $this->hitung->hitungModel($model, $graf, $pengikat, $titik, null, max($sisaDetik, 5.0));
        $k = $pengikat['keluaran'];
        $beda = [];

        foreach ($hasil['titik'] as $ke => $h) {
            $sheet = $model->lembar[array_search($k['lembar'], array_column($model->lembar, 'judul'), true)]['sel'];

            if ($h['galat'] !== null) {
                // Sel hasil rusak di master (cache #REF! dst.) memang tak terhitung: ikut Excel, bukan beda.
                $rusak = false;

                foreach ($k['kolom'] as $kolom) {
                    $c = $sheet[$kolom.($k['baris_awal'] + $ke - 1)][2] ?? null;
                    $rusak = $rusak || (is_string($c) && in_array($c, self::GALAT_EXCEL, true));
                }

                if (! $rusak) {
                    $beda[] = "titik {$ke}: {$h['galat']}";
                }

                continue;
            }

            foreach ($k['kolom'] as $bidang => $kolom) {
                $alamat = $kolom.($k['baris_awal'] + $ke - 1);
                $cache = $sheet[$alamat][2] ?? null;

                if (! self::sama($cache, $h[$bidang] ?? null)) {
                    $beda[] = "{$k['lembar']}!{$alamat}";
                }
            }
        }

        return $beda;
    }

    /**
     * Rumus sel hasil baris pertama tiap kolom terikat, supaya definisi "koreksi", "error", U95 terbaca
     * di ringkasan gerbang (judul kolom saja bisa ambigu: koreksi = titik − rata-rata, atau sebaliknya).
     *
     * @param  array<string, mixed>  $pengikat
     * @return array<string, string>
     */
    private function definisi(ModelHitung $model, array $pengikat): array
    {
        $k = $pengikat['keluaran'];
        $sheet = $model->lembar[array_search($k['lembar'], array_column($model->lembar, 'judul'), true)]['sel'];
        $hasil = [];

        foreach ($k['kolom'] as $bidang => $kolom) {
            $alamat = $kolom.$k['baris_awal'];
            $hasil[$bidang] = "{$k['lembar']}!{$alamat}: ".(string) ($sheet[$alamat][1] ?? '');
        }

        return $hasil;
    }

    /** @return array<string, mixed> */
    private function gagal(string $kode, string $alasan, ?array $pengikat = null, array $ringkasan = []): array
    {
        return ['lolos' => false, 'kode' => $kode, 'alasan' => $alasan, 'pengikat' => $pengikat, 'ringkasan' => $ringkasan];
    }

    private static function sama(mixed $cache, mixed $hitung): bool
    {
        if ((is_int($cache) || is_float($cache)) && (is_int($hitung) || is_float($hitung))) {
            $a = (float) $cache;
            $b = (float) $hitung;

            return abs($a - $b) <= max(self::TOLERANSI_RELATIF * max(abs($a), abs($b)), self::LANTAI_ABSOLUT);
        }

        if (($cache === null || $cache === '') && ($hitung === null || $hitung === '')) {
            return true;
        }

        return $cache === $hitung;
    }

    private static function teks(mixed $v): string
    {
        return is_scalar($v) ? (string) (is_bool($v) ? ($v ? 'TRUE' : 'FALSE') : $v) : (string) json_encode($v);
    }
}
