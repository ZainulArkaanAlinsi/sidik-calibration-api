<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanSuntingan;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Studio\PetaSel\DrafAcuanMaster;
use App\Support\JsonKanonik;
use App\Support\Simulasi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Samakan DB dengan JSON sebelum `DATA_ACUAN_SUMBER` pindah ke `db` (rollout tahap 3; keputusan pemilik 10-11 Des 2026).
 *
 * Paket yang versi 1-nya (hasil `acuan:impor-awal`) ketinggalan dari berkas JSON (mis. JSON berubah di #336 sesudah
 * v1 diimpor) diberi versi BARU berisi JSON hari ini lewat mekanisme yang sama dengan Studio: draf -> simulasi ->
 * simpan langsung oleh satu super_admin (`AlurVersiAcuan::simpanLangsung`, jalur satu orang 9 Des 2026). Versi lama
 * TIDAK dihapus dan TIDAK ditimpa — dipensiunkan oleh alur sahkan; jejak audit: `paket_acuan_log`, `disahkan_oleh`,
 * `disahkan_pada`, `catatan_keputusan` = alasan.
 *
 * Aman diulang dan sengaja SEMPIT supaya tidak pernah menimpa suntingan Studio:
 *  - hanya paket yang SATU-SATUNYA versi berlakunya adalah v1 hasil impor (rujukan `berkas_repo`, sha cocok);
 *    begitu ada versi lain yang aktif/diajukan/terjadwal/pensiun, paket itu dilewati — Studio yang berwenang;
 *  - v1 sama dengan JSON -> tidak menulis apa pun;
 *  - simulasi yang menunjukkan SATU saja sesi berubah angka/cetak/vonis atau gagal = BERHENTI, draf ditinggal, galat.
 *    Perintah ini hanya boleh membuat versi yang tidak menggeser angka siapa pun. Butir pengakuan sisa (data dipakai
 *    bersama varian/paket lain) hanya soal cakupan dan diakui otomatis dengan bukti simulasi tersebut.
 *
 * Pemutus: `--oleh=<id|email>` / env `ACUAN_SAMAKAN_OLEH`; kosong = satu-satunya super_admin aktif organisasi itu.
 */
class SamakanAcuanDenganJson extends Command
{
    public const ALASAN = 'samakan DB dengan JSON sebelum beralih ke sumber db, keputusan pemilik 10-11 Des';

    protected $signature = 'acuan:samakan-dengan-json
        {--organisasi= : Batasi ke satu organization_id; kosong = semua organisasi}
        {--oleh= : Pemutus (id atau email super_admin); kosong = env ACUAN_SAMAKAN_OLEH, lalu satu-satunya super_admin aktif}
        {--dry-run : Hanya baca — laporkan paket yang AKAN diberi versi baru}';

    protected $description = 'Beri versi baru (disahkan lewat alur Studio) pada paket acuan yang v1 impornya ketinggalan dari JSON — idempoten, tidak menimpa';

    /** @var array<string, int> */
    private array $hitung = ['sama' => 0, 'dibuat' => 0, 'dilewati' => 0, 'galat' => 0];

    public function handle(CalibrationProfileRegistry $registry, AlurVersiAcuan $alur): int
    {
        $kering = (bool) $this->option('dry-run');
        $this->hitung = ['sama' => 0, 'dibuat' => 0, 'dilewati' => 0, 'galat' => 0];

        $organisasi = Simulasi::kecualikan(Organization::query(), 'organizations.id')
            ->when($this->option('organisasi'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->get();

        foreach ($organisasi as $org) {
            foreach ($registry->paketAcuan() as $kode => $profil) {
                try {
                    $this->satu($alur, $org, (string) $kode, $profil->skemaAcuan(), $kering);
                } catch (Throwable $e) {
                    $this->error("[{$kode}] organisasi #{$org->id}: GALAT ".$e::class.': '.$e->getMessage().' — tidak ada yang ditimpa.');
                    $this->hitung['galat']++;
                }
            }
        }

        $this->line('');
        $this->line('RINGKASAN'.($kering ? ' (DRY-RUN)' : '').": sama {$this->hitung['sama']}, versi baru {$this->hitung['dibuat']}, "
            ."dilewati {$this->hitung['dilewati']}, galat {$this->hitung['galat']}");

        return $this->hitung['galat'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param array{sumber_json: string, skema_versi: int} $skema */
    private function satu(AlurVersiAcuan $alur, Organization $org, string $kode, array $skema, bool $kering): void
    {
        $label = "[{$kode}] organisasi #{$org->id}";
        $paket = PaketAcuan::query()->where('organization_id', $org->id)->where('kode_profil', $kode)->first();

        if ($paket === null) {
            $this->warn("{$label}: paket belum ada (jalankan acuan:impor-awal) — dilewati.");
            $this->hitung['dilewati']++;

            return;
        }

        $berkas = 'database/data/'.$skema['sumber_json'];
        $kanonik = JsonKanonik::dariTeks((string) file_get_contents(database_path('data/'.$skema['sumber_json'])));
        $sha = JsonKanonik::sha256($kanonik);

        $versi = $paket->versi()->where('jenis', PaketAcuanVersi::JENIS_DATA)->orderBy('nomor_versi')->get();
        $berlaku = $versi->filter(fn (PaketAcuanVersi $v): bool => in_array($v->status, [
            PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_DIAJUKAN, PaketAcuanVersi::STATUS_TERJADWAL, PaketAcuanVersi::STATUS_PENSIUN,
        ], true))->values();

        // Sudah ada versi aktif yang isinya sama persis dengan JSON (mis. jalan kedua): selesai.
        if ($berlaku->contains(fn (PaketAcuanVersi $v): bool => $v->status === PaketAcuanVersi::STATUS_AKTIF && hash_equals(PenentuVersiAcuan::sha256($v), $sha))
            && $berlaku->count() === 1) {
            $this->info("{$label}: versi {$berlaku->first()->nomor_versi} aktif sudah sama dengan JSON (sha256 {$sha}).");
            $this->hitung['sama']++;

            return;
        }

        $v1 = $berlaku->first();

        // Hanya paket yang belum pernah disentuh Studio: satu-satunya versi berlaku = v1 hasil impor.
        if ($berlaku->count() !== 1 || $v1->nomor_versi !== 1 || $v1->status !== PaketAcuanVersi::STATUS_AKTIF
            || ($v1->rujukan[0]['jenis'] ?? null) !== 'berkas_repo'
            || ! hash_equals(JsonKanonik::sha256((string) $v1->isi), PenentuVersiAcuan::sha256($v1))) {
            $ada = $berlaku->map(fn (PaketAcuanVersi $v): string => "v{$v->nomor_versi} {$v->status}")->implode(', ');
            $this->warn("{$label}: bukan v1-hasil-impor yang tunggal ({$ada}) — Studio yang berwenang, dilewati.");
            $this->hitung['dilewati']++;

            return;
        }

        if (hash_equals(PenentuVersiAcuan::sha256($v1), $sha)) {
            $this->info("{$label}: v1 sama dengan JSON (sha256 {$sha}).");
            $this->hitung['sama']++;

            return;
        }

        $this->line("{$label}: v1 (sha256 ".substr(PenentuVersiAcuan::sha256($v1), 0, 12).') beda dari JSON (sha256 '.substr($sha, 0, 12).').');

        if ($kering) {
            $this->info("{$label}: [DRY-RUN] AKAN dibuat versi baru dari {$berkas}, disahkan lewat simpan langsung.");
            $this->hitung['dibuat']++;

            return;
        }

        $oleh = $this->pemutus($org);

        // Draf sama persis yang tertinggal dari percobaan sebelumnya dipakai ulang, bukan digandakan.
        $draf = $versi->first(fn (PaketAcuanVersi $v): bool => $v->status === PaketAcuanVersi::STATUS_DRAF
            && hash_equals(PenentuVersiAcuan::sha256($v), $sha));
        $draf ??= $this->buatDraf($paket, $v1, $kanonik, $sha, $berkas, $oleh);

        $sim = $alur->simulasikan($draf, $oleh);
        // Jaminan inti: tidak ada angka yang bergeser. Satu saja sesi berubah/cetak berubah/vonis berubah/gagal = berhenti.
        $geser = array_filter(
            array_intersect_key($sim->ringkasan ?? [], array_flip(['sesi_berubah', 'cetak_berubah', 'terbit_cetak_berubah', 'vonis_berubah', 'sesi_gagal'])),
            static fn ($n): bool => (int) $n > 0,
        );

        if ($geser !== []) {
            $this->error("{$label}: simulasi versi #{$draf->id} menunjukkan angka bergeser (".json_encode($geser).'). '
                .'Draf ditinggal, TIDAK disahkan; putuskan manual di Studio.');
            $this->hitung['galat']++;

            return;
        }

        // Butir sisa hanya soal CAKUPAN (data dipakai bersama varian/paket lain), bukan angka: diakui dengan bukti simulasi.
        $akui = 'Simulasi: 0 sesi berubah angka, cetak, maupun vonis; isi sama dengan berkas JSON yang dipakai hari ini. '.self::ALASAN.'.';
        $pengakuan = array_fill_keys(AlurVersiAcuan::butirWajibDiakui($sim), $akui);

        $baru = $alur->simpanLangsung($draf, $oleh, (int) $sim->id, self::ALASAN, $pengakuan);
        $this->info("{$label}: versi #{$baru->id} (v{$baru->nomor_versi}) AKTIF mulai {$baru->berlaku_mulai?->toDateString()}, "
            ."disahkan {$oleh->email}; v1 dipensiunkan, tidak dihapus.");
        $this->hitung['dibuat']++;
    }

    private function buatDraf(PaketAcuan $paket, PaketAcuanVersi $v1, string $kanonik, string $sha, string $berkas, User $oleh): PaketAcuanVersi
    {
        return DB::transaction(function () use ($paket, $v1, $kanonik, $sha, $berkas, $oleh): PaketAcuanVersi {
            $nomor = 1 + (int) $paket->versi()->where('jenis', PaketAcuanVersi::JENIS_DATA)->lockForUpdate()->max('nomor_versi');
            $selisih = DrafAcuanMaster::selisih($v1->isiTerurai(), json_decode($kanonik, true, 512, JSON_THROW_ON_ERROR));

            $versi = PaketAcuanVersi::create([
                'paket_acuan_id' => $paket->id,
                'organization_id' => $paket->organization_id,
                'jenis' => PaketAcuanVersi::JENIS_DATA,
                'nomor_versi' => $nomor,
                'status' => PaketAcuanVersi::STATUS_DRAF,
                'isi' => $kanonik,
                'isi_sha256' => $sha,
                'skema_versi' => $paket->skema_versi,
                'dasar_versi_id' => $v1->id,
                'dibuat_oleh' => $oleh->id,
                'alasan' => self::ALASAN,
                'rujukan' => [[
                    'jenis' => 'berkas_repo',
                    'nilai' => $berkas,
                    'catatan' => $sha,
                ]],
            ]);

            foreach ($selisih as $jalur => [$lama, $baru]) {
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
                    'alasan' => self::ALASAN,
                    'user_id' => null,
                ]);
            }

            AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_DRAF, $oleh->id, self::ALASAN,
                sumber: ['perintah' => 'acuan:samakan-dengan-json', 'berkas' => $berkas, 'isi_sha256' => $sha, 'dasar' => 'v1 #'.$v1->id],
                rincian: ['sel_berubah' => count($selisih)],
            );

            return $versi;
        });
    }

    private function pemutus(Organization $org): User
    {
        $oleh = trim((string) ($this->option('oleh') ?: config('acuan.samakan_oleh', '')));

        $q = User::query()->where('role', User::ROLE_SUPER_ADMIN)->where('status', User::STATUS_AKTIF);

        if ($oleh !== '') {
            $user = (clone $q)->where(ctype_digit($oleh) ? 'id' : 'email', ctype_digit($oleh) ? (int) $oleh : $oleh)->first();

            return $user ?? throw new \RuntimeException("Pemutus '{$oleh}' bukan super_admin aktif.");
        }

        $kandidat = (clone $q)->where('organization_id', $org->id)->get();

        if ($kandidat->count() !== 1) {
            throw new \RuntimeException('Pemutus tidak jelas: ada '.$kandidat->count().' super_admin aktif di organisasi #'.$org->id
                .'; isi --oleh atau ACUAN_SAMAKAN_OLEH.');
        }

        return $kandidat->first();
    }
}
