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
use App\Support\JsonKanonik;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Siapkan DRAF versi data acuan suhu (`tids`, `kalibrator_suhu`, `suhu_3alat`) yang memuat angka budget yang dulu
 * konstanta kode calculator (keputusan pemilik 4 Des 2026: data standar suhu bisa diubah dari Studio, tidak ada
 * nilai yang dikunci di kode). Pola dan batasnya sama dengan `acuan:draf-standar-enclosure`.
 *
 * Isi draf = isi versi yang berlaku hari ini (atau berkas JSON bila belum ada versi) + kunci yang BELUM ada, disalin
 * dari berkas JSON. Kunci yang sudah ada di versi berlaku TIDAK ditimpa. Nilai di berkas = konstanta kode lama persis,
 * jadi draf ini tidak menggeser satu angka pun; gunanya membuat nilainya kelihatan dan bisa disunting di Studio.
 *
 * Yang TIDAK dilakukan: membuat versi aktif (aktivasi tetap lewat simulasi, ajukan, sahkan super_admin lain), membuat
 * paket (lahir dari `acuan:impor-awal`). Idempoten: tidak ada kunci yang kurang, atau draf/versi berisi sama sudah ada
 * = tidak menulis.
 */
class DrafAcuanSuhu extends Command
{
    protected $signature = 'acuan:draf-acuan-suhu
        {--organisasi= : Batasi ke satu organization_id; kosong = semua organisasi}
        {--dry-run : Hanya baca — laporkan apa yang AKAN ditulis}';

    protected $description = 'Siapkan DRAF paket acuan suhu (tids, kalibrator_suhu, suhu_3alat) berisi angka budget yang dulu konstanta kode; aktivasi lewat Studio';

    /**
     * Paket => [berkas JSON, jalur (pemisah `/`) yang dipindah dari kode ke data acuan].
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const PAKET = [
        'tids' => ['tabel-standar-tids.json', ['budget_tetap']],
        'kalibrator_suhu' => ['tabel-kalibrator-suhu.json', ['konstanta']],
        'suhu_3alat' => ['tabel-master-suhu-3alat.json', [
            'thermocouple/stabilitas_cold_junction',
            'thermocouple/ac_pick_up',
            'thermometer_glass/resolusi_standar_bawaan',
        ]],
    ];

    public function handle(PenentuVersiAcuan $penentu): int
    {
        $kering = (bool) $this->option('dry-run');
        $organisasi = Organization::query()
            ->when($this->option('organisasi'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->get();

        foreach ($organisasi as $org) {
            foreach (self::PAKET as $kode => [$berkas, $jalurDaftar]) {
                $paket = PaketAcuan::query()->where('organization_id', $org->id)->where('kode_profil', $kode)->first();

                if ($paket === null) {
                    $this->warn("Organisasi #{$org->id}: paket {$kode} belum ada; jalankan `acuan:impor-awal {$kode}` dulu.");

                    continue;
                }

                $isiBerkas = self::isiBerkas($berkas);
                $dasar = $penentu->untukProfil($org->id, $kode, now());
                $isiDasar = $dasar?->isiTerurai() ?? $isiBerkas;
                $isi = self::lengkapi($isiDasar, $isiBerkas, $jalurDaftar);
                $berubah = DrafAcuanMaster::selisih($isiDasar, $isi);

                if ($berubah === []) {
                    $this->info("Organisasi #{$org->id}: {$kode} sudah memuat semua kunci; tidak ada yang ditulis.");

                    continue;
                }

                $kanonik = JsonKanonik::serialisasi($isi);
                $sha = JsonKanonik::sha256($kanonik);
                $kembar = $paket->versi()
                    ->where('jenis', PaketAcuanVersi::JENIS_DATA)
                    ->whereIn('status', [PaketAcuanVersi::STATUS_DRAF, PaketAcuanVersi::STATUS_DIAJUKAN, PaketAcuanVersi::STATUS_TERJADWAL, PaketAcuanVersi::STATUS_AKTIF])
                    ->get()
                    ->first(static fn (PaketAcuanVersi $v): bool => hash_equals(PenentuVersiAcuan::sha256($v), $sha));

                if ($kembar !== null) {
                    $this->info("Organisasi #{$org->id}: {$kode} versi dengan isi sama sudah ada (#{$kembar->id}, {$kembar->status}); tidak ada yang ditulis.");

                    continue;
                }

                if ($kering) {
                    $this->info("Organisasi #{$org->id}: AKAN membuat draf {$kode} (".count($berubah).' sel baru).');

                    continue;
                }

                $versi = DB::transaction(function () use ($paket, $kanonik, $sha, $dasar, $berubah, $berkas, $kode): PaketAcuanVersi {
                    $nomor = 1 + (int) $paket->versi()->where('jenis', PaketAcuanVersi::JENIS_DATA)->lockForUpdate()->max('nomor_versi');
                    $labelDasar = $dasar ? 'versi berlaku '.PenentuVersiAcuan::label($dasar) : "berkas database/data/{$berkas}";

                    $versi = PaketAcuanVersi::create([
                        'paket_acuan_id' => $paket->id,
                        'organization_id' => $paket->organization_id,
                        'jenis' => PaketAcuanVersi::JENIS_DATA,
                        'nomor_versi' => $nomor,
                        'status' => PaketAcuanVersi::STATUS_DRAF,
                        'isi' => $kanonik,
                        'skema_versi' => $paket->skema_versi,
                        'dasar_versi_id' => $dasar?->id,
                        'alasan' => 'Angka budget suhu yang dulu konstanta kode dipindah ke data acuan (keputusan pemilik 4 Des 2026). '
                            .'Nilai sama persis dengan konstanta lama; angka sertifikat tidak berubah.',
                        'rujukan' => [
                            ['jenis' => 'berkas', 'nilai' => "database/data/{$berkas}", 'catatan' => 'isi draf sha256 '.$sha],
                            ['jenis' => 'dasar', 'nilai' => $labelDasar, 'catatan' => 'kunci yang sudah ada tidak ditimpa'],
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
                            'alasan' => 'Konstanta kode dipindah ke data acuan (4 Des 2026), nilai sama',
                            'user_id' => null,
                        ]);
                    }

                    AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_DRAF, null,
                        "Draf {$kode}: konstanta kode dipindah ke data acuan, dari perintah acuan:draf-acuan-suhu.",
                        sumber: ['perintah' => 'acuan:draf-acuan-suhu', 'berkas' => "database/data/{$berkas}", 'isi_sha256' => $sha, 'dasar' => $labelDasar],
                        rincian: ['sel_berubah' => count($berubah)],
                    );

                    return $versi;
                });

                $this->info("Organisasi #{$org->id}: draf {$kode} #{$versi->id} (v{$versi->nomor_versi}) dibuat, ".count($berubah).' sel baru. Aktivasi lewat Studio.');
            }
        }

        return self::SUCCESS;
    }

    /**
     * `$dasar` + tiap `$jalur` yang belum ada di sana, disalin dari `$berkas`. Kunci yang sudah ada tidak ditimpa.
     *
     * @param  array<array-key, mixed>  $dasar
     * @param  array<array-key, mixed>  $berkas
     * @param  list<string>  $jalurDaftar
     * @return array<array-key, mixed>
     */
    public static function lengkapi(array $dasar, array $berkas, array $jalurDaftar): array
    {
        foreach ($jalurDaftar as $jalur) {
            $segmen = explode('/', $jalur);
            $sumber = $berkas;

            foreach ($segmen as $s) {
                $sumber = is_array($sumber) && array_key_exists($s, $sumber) ? $sumber[$s] : null;
            }

            if ($sumber === null) {
                continue;
            }

            $tujuan = &$dasar;

            foreach ($segmen as $i => $s) {
                if ($i === count($segmen) - 1) {
                    if (! is_array($tujuan) || ! array_key_exists($s, $tujuan)) {
                        $tujuan[$s] = $sumber;
                    } elseif (is_array($tujuan[$s]) && is_array($sumber)) {
                        $tujuan[$s] = array_replace_recursive($sumber, $tujuan[$s]);
                    }

                    break;
                }

                if (! isset($tujuan[$s]) || ! is_array($tujuan[$s])) {
                    $tujuan[$s] = [];
                }

                $tujuan = &$tujuan[$s];
            }

            unset($tujuan);
        }

        return $dasar;
    }

    /** @return array<array-key, mixed> */
    private static function isiBerkas(string $berkas): array
    {
        return json_decode((string) file_get_contents(database_path('data/'.$berkas)), true, 512, JSON_THROW_ON_ERROR);
    }
}
