<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanSuntingan;
use App\Models\PaketAcuanVersi;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Studio\PetaSel\DrafAcuanMaster;
use App\Support\DriftRekamanKalibrator;
use App\Support\JsonKanonik;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Siapkan DRAF versi data acuan `enclosure` berisi data standar 2026 (master Enclosure 12 Nov 2026).
 *
 * Isi draf = `database/data/tabel-kalibrator-enclosure-2026.json` (generator
 * `docs/skrip/gen-tabel-kalibrator-enclosure-2026.py`). Sebelum menulis, drift recorder di isi itu dihitung ulang dari
 * rekaman sertifikat antartahun (`DriftRekamanKalibrator`); beda = gagal, tidak ada yang ditulis.
 *
 * Yang TIDAK dilakukan perintah ini (sama dengan `DrafAcuanMaster`):
 * - Tidak pernah membuat versi aktif. Draf berlaku hanya sesudah alur versi Studio: simulasi, diajukan, disahkan
 *   super_admin yang bukan pembuat draf, dengan `berlaku_mulai` >= hari pengesahan. Karena itu sesi bertanggal
 *   sebelumnya (termasuk 2024) tetap dihitung versi lamanya.
 * - Tidak membuat paket. Paket `enclosure` lahir dari `acuan:impor-awal`.
 * - Idempoten: draf/diajukan dengan isi sama sudah ada, atau isi sama dengan versi berlaku = tidak menulis.
 */
class DrafStandarEnclosure extends Command
{
    protected $signature = 'acuan:draf-standar-enclosure
        {--organisasi= : Batasi ke satu organization_id; kosong = semua organisasi}
        {--dry-run : Hanya baca — laporkan apa yang AKAN ditulis}';

    protected $description = 'Siapkan DRAF paket acuan enclosure berisi data standar 2026 (master 12 Nov 2026); aktivasi tetap lewat Studio oleh super_admin';

    public const KODE_PROFIL = 'enclosure';

    public const BERKAS_ISI = 'tabel-kalibrator-enclosure-2026.json';

    public const BERKAS_REKAMAN_DRIFT = 'rekaman-drift-recorder-enclosure-2026.json';

    public function handle(PenentuVersiAcuan $penentu): int
    {
        try {
            $isi = self::isiTerperiksa();
        } catch (Throwable $e) {
            $this->error('Data standar 2026 tidak lolos pemeriksaan; draf tidak dibuat. '.$e->getMessage());

            return self::FAILURE;
        }

        $kanonik = JsonKanonik::serialisasi($isi);
        $sha = JsonKanonik::sha256($kanonik);
        $kering = (bool) $this->option('dry-run');
        $organisasi = Organization::query()
            ->when($this->option('organisasi'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->get();

        $gagal = false;

        foreach ($organisasi as $org) {
            $paket = PaketAcuan::query()->where('organization_id', $org->id)->where('kode_profil', self::KODE_PROFIL)->first();

            if ($paket === null) {
                $this->warn("Organisasi #{$org->id}: paket enclosure belum ada; jalankan `acuan:impor-awal enclosure` dulu.");

                continue;
            }

            // Pra-cek tanpa kunci (juga untuk --dry-run); cek yang mengikat diulang di dalam transaksi berkunci.
            $kembar = self::versiKembar($paket, $sha);

            if ($kembar !== null) {
                $this->info("Organisasi #{$org->id}: versi dengan isi sama sudah ada (#{$kembar->id}, {$kembar->status}); tidak ada yang ditulis.");

                continue;
            }

            $dasar = $penentu->untukProfil($org->id, self::KODE_PROFIL, now());
            $isiDasar = $dasar?->isiTerurai()
                ?? json_decode((string) file_get_contents(database_path('data/tabel-kalibrator-enclosure.json')), true, 512, JSON_THROW_ON_ERROR);
            $berubah = DrafAcuanMaster::selisih($isiDasar, $isi);

            if ($kering) {
                $this->info("Organisasi #{$org->id}: AKAN membuat draf (".count($berubah).' sel berubah dari '.($dasar ? PenentuVersiAcuan::label($dasar) : 'berkas JSON').').');

                continue;
            }

            try {
                $versi = DB::transaction(function () use ($paket, $kanonik, $sha, $dasar, $berubah): PaketAcuanVersi|string {
                    // Kunci baris paket: dua perintah bersamaan tidak bisa sama-sama lolos cek kembar lalu membuat dua draf.
                    PaketAcuan::query()->whereKey($paket->id)->lockForUpdate()->first();
                    $kembar = self::versiKembar($paket, $sha);
                    if ($kembar !== null) {
                        return "versi dengan isi sama sudah ada (#{$kembar->id}, {$kembar->status}); tidak ada yang ditulis.";
                    }

                    $nomor = 1 + (int) $paket->versi()->where('jenis', PaketAcuanVersi::JENIS_DATA)->lockForUpdate()->max('nomor_versi');
                    $labelDasar = $dasar ? 'versi berlaku '.PenentuVersiAcuan::label($dasar) : 'berkas database/data/tabel-kalibrator-enclosure.json';

                    $versi = PaketAcuanVersi::create([
                        'paket_acuan_id' => $paket->id,
                        'organization_id' => $paket->organization_id,
                        'jenis' => PaketAcuanVersi::JENIS_DATA,
                        'nomor_versi' => $nomor,
                        'status' => PaketAcuanVersi::STATUS_DRAF,
                        'isi' => $kanonik,
                        'skema_versi' => $paket->skema_versi,
                        'dasar_versi_id' => $dasar?->id,
                        'alasan' => 'Data standar enclosure 2026 (master 12 Nov 2026): koreksi/U95 kalibrator Yokogawa & Recorder, '
                            .'sensor termokopel, drift recorder dari rekaman sertifikat 2025-2026. Berlaku untuk sesi sesudah '
                            .'tanggal pengesahan saja; sesi sebelumnya tetap versi lama.',
                        'rujukan' => [
                            ['jenis' => 'workbook_master', 'nilai' => 'Master Olah Data_Suhu_Enclosure_Yokogawa.xlsm', 'catatan' => 'sha256 900e4b4e...; STANDAR KALIBRATOR (Constant sama dengan master lama)'],
                            ['jenis' => 'workbook_master', 'nilai' => 'Master Olah Data_Suhu_Enclosure_Recorder.xlsm2.xlsm', 'catatan' => 'sha256 23cfb9a9...; Standar_Kalibrator, Drift Rec TC Type K/N'],
                            ['jenis' => 'berkas', 'nilai' => 'database/data/'.self::BERKAS_ISI, 'catatan' => 'isi draf sha256 '.$sha.'; generator docs/skrip/gen-tabel-kalibrator-enclosure-2026.py'],
                            ['jenis' => 'berkas', 'nilai' => 'database/data/'.self::BERKAS_REKAMAN_DRIFT, 'catatan' => 'drift recorder = MAX(|MIN-MAX| lama,baru)/2 (Drift Rec TC Type K!W50 = 0,4; Type N!W59 = 0,25)'],
                            ['jenis' => 'dasar', 'nilai' => $labelDasar, 'catatan' => 'titik -20 °C recorder mengikuti konvensi berkas lama (keputusan lab terbuka)'],
                        ],
                    ]);

                    foreach ($berubah as $jalur => [$lama, $baru]) {
                        $segmen = explode('/', (string) $jalur);
                        $kolom = (string) array_pop($segmen);
                        $lembar = (string) (array_shift($segmen) ?? $kolom);

                        PaketAcuanSuntingan::create([
                            'paket_acuan_versi_id' => $versi->id,
                            'lembar' => mb_substr($lembar, 0, 64),
                            'kunci_baris' => $segmen === [] ? null : mb_substr(implode('/', $segmen), 0, 128),
                            'kolom' => mb_substr($kolom, 0, 64),
                            'nilai_lama' => $lama,
                            'nilai_baru' => $baru,
                            'sumber' => PaketAcuanSuntingan::SUMBER_IMPOR,
                            'alasan' => 'Data standar enclosure 2026 (master 12 Nov 2026)',
                            'user_id' => null,
                        ]);
                    }

                    AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_DRAF, null,
                        'Draf data standar enclosure 2026 dari perintah acuan:draf-standar-enclosure.',
                        sumber: [
                            'perintah' => 'acuan:draf-standar-enclosure',
                            'berkas' => 'database/data/'.self::BERKAS_ISI,
                            'isi_sha256' => $sha,
                            'dasar' => $labelDasar,
                        ],
                        rincian: ['sel_berubah' => count($berubah)],
                    );

                    return $versi;
                });
            } catch (Throwable $e) {
                $this->error("Organisasi #{$org->id}: draf gagal dibuat, tidak ada yang ditulis (transaksi dibatalkan). ".$e->getMessage());
                $gagal = true;

                continue;
            }

            if (is_string($versi)) {
                $this->info("Organisasi #{$org->id}: {$versi}");

                continue;
            }

            $this->info("Organisasi #{$org->id}: draf #{$versi->id} (v{$versi->nomor_versi}) dibuat, ".count($berubah).' sel berubah. Aktivasi lewat Studio (simulasi, ajukan, sahkan super_admin).');
        }

        return $gagal ? self::FAILURE : self::SUCCESS;
    }

    /** Versi draf/diajukan/terjadwal/aktif dengan isi kanonik yang sama, atau null. */
    private static function versiKembar(PaketAcuan $paket, string $sha): ?PaketAcuanVersi
    {
        return $paket->versi()
            ->where('jenis', PaketAcuanVersi::JENIS_DATA)
            ->whereIn('status', [PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN, PaketAcuanVersi::STATUS_TERJADWAL, PaketAcuanVersi::STATUS_AKTIF])
            ->get()
            ->first(static fn (PaketAcuanVersi $v): bool => hash_equals(PenentuVersiAcuan::sha256($v), $sha));
    }

    /**
     * Isi draf, sesudah drift recorder-nya terbukti sama dengan hasil aturan rekaman sertifikat.
     *
     * @return array<string, mixed>
     */
    public static function isiTerperiksa(): array
    {
        return self::periksa(
            json_decode((string) file_get_contents(database_path('data/'.self::BERKAS_ISI)), true, 512, JSON_THROW_ON_ERROR),
            json_decode((string) file_get_contents(database_path('data/'.self::BERKAS_REKAMAN_DRIFT)), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /** Tipe termokopel recorder yang wajib punya rekaman drift sertifikat (`Drift Rec TC Type K` dan `Type N`). */
    public const TIPE_DRIFT_WAJIB = ['Type K', 'Type N'];

    /**
     * @param  mixed  $isi  isi `BERKAS_ISI` terurai
     * @param  mixed  $rekaman  isi `BERKAS_REKAMAN_DRIFT` terurai
     * @return array<string, mixed>
     */
    public static function periksa(mixed $isi, mixed $rekaman): array
    {
        if (! is_array($isi) || ! isset($isi['meter'], $isi['sensor'], $isi['edisi_standar']['kode'])) {
            throw new RuntimeException(self::BERKAS_ISI.' rusak: kunci meter/sensor/edisi_standar tidak ada.');
        }

        foreach (self::TIPE_DRIFT_WAJIB as $tipe) {
            $pasangan = is_array($rekaman) ? ($rekaman['tipe'][$tipe]['pasangan'] ?? null) : null;
            if (! is_array($pasangan) || $pasangan === []) {
                throw new RuntimeException(self::BERKAS_REKAMAN_DRIFT." tidak memuat rekaman drift {$tipe}; drift recorder tidak bisa dibuktikan.");
            }
        }

        foreach ($rekaman['tipe'] as $tipe => $r) {
            $hitung = DriftRekamanKalibrator::drift($r['pasangan']);
            $tercatat = $isi['meter']['recorder']['drift'][$tipe] ?? null;

            if ($tercatat === null || ! isset($r['drift_master']) || abs($hitung - (float) $tercatat) > 1e-9 || abs($hitung - (float) $r['drift_master']) > 1e-9) {
                throw new RuntimeException("Drift recorder {$tipe}: aturan rekaman memberi {$hitung}, isi mencatat "
                    .json_encode($tercatat).', master '.($r['sel_hasil'] ?? '?').' = '.json_encode($r['drift_master'] ?? null).'. Draf tidak dibuat.');
            }
        }

        return $isi;
    }
}
