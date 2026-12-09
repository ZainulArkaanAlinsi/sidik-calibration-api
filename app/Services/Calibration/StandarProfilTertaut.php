<?php

namespace App\Services\Calibration;

use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\StandarProfil;
use App\Models\User;
use App\Services\Calibration\Profiles\CalibrationProfile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Standar acuan per alat sebagai DATA (keputusan pemilik 9 Des 2026).
 *
 * Tabel `standar_profil` (N:N standar ↔ profil) menentukan baris "Standard
 * Used" (`usage_check`) di lembar kerja. Aturannya:
 *
 *  - Kode profil TANPA baris di tabel → lembar apa adanya dari profil
 *    (konstanta `STANDARD_TERCETAK` + pencocokan nama-dulu-serial-belakangan).
 *    Jadi tabel kosong = perilaku persis sebelum fitur ini.
 *  - Kode profil DENGAN baris → hanya standar yang tertaut yang tampil, urut
 *    menurut `urutan`. Baris tercetak yang memang tidak ada di master
 *    (`terdaftar:false`) tetap dikirim: kertasnya memang memuatnya.
 *
 * Ini lapis tampilan/ketertelusuran lembar. TIDAK menyentuh rumus, nilai
 * antara, atau angka sertifikat yang sudah beku di sesi.
 */
class StandarProfilTertaut
{
    /**
     * @param  array<string, mixed>  $bentuk  hasil `bentukLembarKerja()`
     * @return array<string, mixed>
     */
    public function terapkan(array $bentuk, ?int $organisasiId, string $kodeProfil): array
    {
        if ($organisasiId === null) {
            return $bentuk;
        }

        $tautan = $this->tautan($organisasiId, $kodeProfil);

        if ($tautan->isEmpty()) {
            return $bentuk;
        }

        $master = Standard::query()
            ->whereNull('parameter_kondisi')
            ->where('organization_id', $organisasiId)
            ->whereIn('id', $tautan->pluck('standard_id')->all())
            ->get(['id', 'nama', 'merk', 'serial_number', 'no_sertifikat', 'tertelusur_ke'])
            ->keyBy('id');

        foreach ($bentuk['bagian'] ?? [] as $i => $bagian) {
            if (($bagian['kode'] ?? null) !== 'usage_check') {
                continue;
            }

            $bentuk['bagian'][$i]['baris'] = $this->susunBaris($bagian['baris'] ?? [], $tautan->keyBy('standard_id'), $master);
        }

        return $bentuk;
    }

    /**
     * @param  list<array<string, mixed>>  $baris
     * @param  Collection<int, StandarProfil>  $tautan  per standard_id
     * @param  Collection<int, Standard>  $master  per id
     * @return list<array<string, mixed>>
     */
    private function susunBaris(array $baris, Collection $tautan, Collection $master): array
    {
        $entri = [];
        $terpakai = [];

        foreach ($baris as $i => $b) {
            $id = $b['standard_id'] ?? null;

            if ($id === null) {
                $entri[] = [$i, $b];

                continue;
            }

            $t = $tautan->get($id);

            if ($t === null) {
                continue;
            }

            // Baris kedua yang menunjuk standar yang sama tetap di urutan aslinya.
            $kunci = isset($terpakai[$id]) ? $i : (int) $t->urutan;
            $terpakai[$id] = true;

            if ($t->label_cetak !== null) {
                $b['label_cetak'] = $t->label_cetak;
            }

            $entri[] = [$kunci, $b];
        }

        $contoh = $baris[0] ?? array_fill_keys(['label', 'standard_id', 'serial_number', 'no_sertifikat', 'tertelusur_ke', 'terdaftar'], null);

        $hilang = $tautan->keys()->reject(fn ($id) => isset($terpakai[$id]) || $master->has($id))->all();
        $namaHilang = $hilang === [] ? collect() : Standard::withTrashed()->whereIn('id', $hilang)->pluck('nama', 'id');
        $labelAda = array_map(static fn (array $b): string => mb_strtolower((string) ($b['label'] ?? '')), $baris);

        foreach ($tautan as $id => $t) {
            if (isset($terpakai[$id])) {
                continue;
            }

            if ($t->hanya_cetak) {
                continue; // hanya sertifikat; bukan baris lembar kerja
            }

            if (! $master->has($id)) {
                // Standar tertaut yang kemudian dihapus / jadi thermohygro tidak boleh
                // lenyap diam-diam: tampil seperti baris tercetak yang tidak terdaftar.
                $nama = (string) ($namaHilang[$id] ?? ('Standar #'.$id));

                if (in_array(mb_strtolower($nama), $labelAda, true)) {
                    continue; // baris bawaan yang sama sudah tampil sebagai terdaftar:false
                }

                $kosong = [];
                foreach (array_keys($contoh) as $k) {
                    $kosong[$k] = match ($k) {
                        'label' => $nama,
                        'label_cetak' => $t->label_cetak,
                        'terdaftar' => false,
                        default => null,
                    };
                }

                $entri[] = [(int) $t->urutan, $kosong];

                continue;
            }

            $s = $master->get($id);
            $isi = [
                'label' => $s->nama,
                'label_cetak' => $t->label_cetak,
                'standard_id' => $s->id,
                'merk' => $s->merk,
                'serial_number' => $s->serial_number,
                'no_sertifikat' => $s->no_sertifikat,
                'tertelusur_ke' => $s->tertelusur_ke,
                'terdaftar' => true,
            ];
            $baru = [];

            foreach (array_keys($contoh) as $k) {
                if (array_key_exists($k, $isi)) {
                    $baru[$k] = $isi[$k];
                }
            }

            if ($t->label_cetak !== null) {
                $baru['label_cetak'] = $t->label_cetak;
            }

            $entri[] = [(int) $t->urutan, $baru];
        }

        // `usort` stabil di PHP 8: kunci sama = urutan masuk.
        usort($entri, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(static fn (array $e): array => $e[1], $entri);
    }

    /**
     * Sertifikat mengikuti daftar tertaut (keputusan pemilik 9 Des 2026): bila
     * `standar_profil` punya baris untuk (organisasi, profil), hanya standar
     * tertaut yang tercetak; urutan cetak TIDAK diubah (urutan di tabel milik
     * lembar kerja; menyalinnya ke sertifikat menggeser sertifikat yang disemai)
     * dan `label_cetak` adalah teks kertas lembar, bukan nama standar. Tanpa baris =
     * daftar apa adanya (sertifikat identik). `$kecualiId` = standar yang dipakai
     * rumus profil (`standarTambahanSesi`): tidak pernah disembunyikan dari
     * ketertelusuran; pemanggil mengisinya dengan semua standar yang masuk angka sesi
     * (titik, standar sesi, centang dipakai, tambahan), jadi yang tersaring hanya standar
     * cetak-saja. Hanya dipanggil saat membangun snapshot BARU; snapshot terbit beku.
     *
     * @param  Collection<int, Standard>  $standar
     * @param  callable(): list<int>  $kecualiId
     * @return Collection<int, Standard>
     */
    public function saringCetak(Collection $standar, ?int $organisasiId, string $kodeProfil, callable $kecualiId): Collection
    {
        if ($organisasiId === null) {
            return $standar;
        }

        $tertaut = StandarProfil::query()
            ->where('organization_id', $organisasiId)
            ->where('kode_profil', $kodeProfil)
            ->pluck('standard_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($tertaut === []) {
            return $standar;
        }

        $kecuali = $kecualiId();

        return $standar
            ->filter(static fn (Standard $s): bool => in_array($s->id, $tertaut, true) || in_array($s->id, $kecuali, true))
            ->values();
    }

    /**
     * Id standar (lab ini, belum terhapus) yang dipakai sesi tersimpan alat berprofil ini.
     *
     * @return list<int>
     */
    private function standarDipakaiSesi(int $organisasiId, CalibrationProfile $profil): array
    {
        $registry = app(CalibrationProfileRegistry::class);
        $alatId = Equipment::query()->where('organization_id', $organisasiId)->get()
            ->filter(fn (Equipment $e): bool => $registry->untukAlat($e)->kode() === $profil->kode())
            ->pluck('id');

        if ($alatId->isEmpty()) {
            return [];
        }

        $id = [];

        CalibrationSession::query()
            ->where('organization_id', $organisasiId)
            ->whereIn('equipment_id', $alatId->all())
            ->with(['uncertaintyCalculations', 'standarDicek'])
            ->orderBy('id')
            ->each(function (CalibrationSession $sesi) use (&$id): void {
                $id[] = $sesi->standard_id;
                foreach ($sesi->uncertaintyCalculations as $u) {
                    $id[] = $u->standard_id;
                }
                foreach ($sesi->standarDicek as $d) {
                    if ($d->pivot->dipakai) {
                        $id[] = $d->id;
                    }
                }
            });

        $id = array_values(array_unique(array_map('intval', array_filter($id))));

        return $id === [] ? [] : Standard::query()->where('organization_id', $organisasiId)->whereIn('id', $id)->orderBy('id')->pluck('id')->map(fn ($i): int => (int) $i)->all();
    }

    /** @return Collection<int, StandarProfil> */
    public function tautan(int $organisasiId, string $kodeProfil): Collection
    {
        return StandarProfil::query()
            ->where('organization_id', $organisasiId)
            ->where('kode_profil', $kodeProfil)
            ->orderBy('urutan')
            ->orderBy('id')
            ->get();
    }

    /**
     * Standar yang DITAUTKAN lembar bawaan profil ini — pola cocok yang sama
     * dengan jalur lembar, dibaca dari bentuknya (bukan ditulis ulang).
     *
     * @param  array<string, mixed>  $bentuk  bentuk TANPA penerapan tautan
     * @return list<array{standard_id: int, label: string, label_cetak: ?string, urutan: int, hanya_cetak?: bool}>
     */
    public function turunanDariBentuk(array $bentuk): array
    {
        $hasil = [];
        $lihat = [];

        foreach ($bentuk['bagian'] ?? [] as $bagian) {
            if (($bagian['kode'] ?? null) !== 'usage_check') {
                continue;
            }

            foreach ($bagian['baris'] ?? [] as $i => $b) {
                $id = $b['standard_id'] ?? null;

                if ($id === null || isset($lihat[$id])) {
                    continue;
                }

                $lihat[$id] = true;
                $hasil[] = [
                    'standard_id' => (int) $id,
                    'label' => (string) ($b['label'] ?? ''),
                    'label_cetak' => isset($b['label_cetak']) ? (string) $b['label_cetak'] : null,
                    'urutan' => (int) $i,
                ];
            }
        }

        return $hasil;
    }

    /** Bentuk lembar profil TANPA tautan tabel, dengan konteks organisasi (null bila tak tersusun). */
    public function bentukBawaan(CalibrationProfile $profil, int $organisasiId): ?array
    {
        try {
            return $profil->bentukLembarKerja(false, new Equipment(['organization_id' => $organisasiId]));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Isi tabel dari lembar bawaan profil (idempoten: kode yang sudah punya
     * baris dilewati). Pulang jumlah baris yang ditulis (atau yang AKAN ditulis
     * bila `$tulis` false); `null` = lembar tidak tersusun / tanpa `usage_check`.
     */
    public function semai(CalibrationProfile $profil, int $organisasiId, bool $tulis): ?int
    {
        if (StandarProfil::query()->where('organization_id', $organisasiId)->where('kode_profil', $profil->kode())->exists()) {
            return 0;
        }

        $bentuk = $this->bentukBawaan($profil, $organisasiId);

        if ($bentuk === null) {
            return null;
        }

        $turunan = $this->turunanDariBentuk($bentuk);
        $ada = array_column($turunan, 'standard_id');
        $urutan = $turunan === [] ? 0 : max(array_column($turunan, 'urutan')) + 1;

        // Standar yang master SELALU cetak di sertifikat (StandarCetakMaster) tapi bukan
        // baris lembar: ikut disemai `hanya_cetak` supaya sertifikat tak berubah saat
        // sertifikat mulai mengikuti daftar tertaut.
        foreach ($profil->standarCetakUntukSemai($organisasiId) as $s) {
            if (! in_array($s->id, $ada, true)) {
                $ada[] = $s->id;
                $turunan[] = ['standard_id' => (int) $s->id, 'label' => $s->nama, 'label_cetak' => null, 'urutan' => $urutan++, 'hanya_cetak' => true];
            }
        }

        // Standar yang sudah dipakai sesi tersimpan alat-alat profil ini (titik, standar
        // sesi, centang): sertifikat sesi itu mencetaknya, jadi disemai `hanya_cetak`.
        foreach ($this->standarDipakaiSesi($organisasiId, $profil) as $id) {
            if (! in_array($id, $ada, true)) {
                $ada[] = $id;
                $turunan[] = ['standard_id' => $id, 'label' => '', 'label_cetak' => null, 'urutan' => $urutan++, 'hanya_cetak' => true];
            }
        }

        if ($tulis) {
            foreach ($turunan as $t) {
                StandarProfil::query()->create([
                    'organization_id' => $organisasiId,
                    'standard_id' => $t['standard_id'],
                    'kode_profil' => $profil->kode(),
                    'label_cetak' => $t['label_cetak'],
                    'urutan' => $t['urutan'],
                    'hanya_cetak' => $t['hanya_cetak'] ?? false,
                ]);
            }
        }

        return count($turunan);
    }

    /**
     * Daftar tertaut SEKARANG untuk tampilan Studio.
     *
     * @return array{sumber: string, standar: list<array<string, mixed>>, baris_tidak_terdaftar: list<array<string, mixed>>}
     */
    public function lihat(CalibrationProfile $profil, int $organisasiId): array
    {
        $tautan = $this->tautan($organisasiId, $profil->kode());
        $tidakTerdaftar = [];

        if ($tautan->isEmpty()) {
            $bentuk = $this->bentukBawaan($profil, $organisasiId);
            $daftar = collect($bentuk === null ? [] : $this->turunanDariBentuk($bentuk));

            foreach ($bentuk['bagian'] ?? [] as $bagian) {
                if (($bagian['kode'] ?? null) === 'usage_check') {
                    foreach ($bagian['baris'] ?? [] as $b) {
                        if (($b['standard_id'] ?? null) === null) {
                            $tidakTerdaftar[] = ['label' => $b['label'] ?? null, 'label_cetak' => $b['label_cetak'] ?? null];
                        }
                    }
                }
            }

            $sumber = 'bawaan';
        } else {
            $daftar = $tautan->map(static fn (StandarProfil $t): array => [
                'standard_id' => (int) $t->standard_id,
                'label' => '',
                'label_cetak' => $t->label_cetak,
                'urutan' => (int) $t->urutan,
                'hanya_cetak' => (bool) $t->hanya_cetak,
            ]);
            $sumber = 'tabel';
        }

        $standar = Standard::withTrashed()
            ->where('organization_id', $organisasiId)
            ->whereIn('id', $daftar->pluck('standard_id')->all())
            ->get()
            ->keyBy('id');

        return [
            'sumber' => $sumber,
            'standar' => $daftar->map(static function (array $d) use ($standar): array {
                $s = $standar->get($d['standard_id']);

                return [
                    'standard_id' => $d['standard_id'],
                    'nama' => $s?->nama,
                    'merk' => $s?->merk,
                    'model' => $s?->model,
                    'serial_number' => $s?->serial_number,
                    'no_sertifikat' => $s?->no_sertifikat,
                    'tertelusur_ke' => $s?->tertelusur_ke,
                    'berlaku_sampai' => $s?->berlaku_sampai?->toDateString(),
                    'masih_berlaku' => $s?->masihBerlaku(),
                    'label' => $d['label'] !== '' ? $d['label'] : $s?->nama,
                    'label_cetak' => $d['label_cetak'],
                    'urutan' => $d['urutan'],
                    'hanya_cetak' => $d['hanya_cetak'] ?? false,
                    'dihapus' => $s?->trashed() ?? true,
                    'bukan_acuan' => $s !== null && $s->parameter_kondisi !== null,
                ];
            })->values()->all(),
            'baris_tidak_terdaftar' => $tidakTerdaftar,
        ];
    }

    /**
     * Tetapkan daftar tertaut (menggantikan seluruhnya; daftar kosong = kembali
     * ke bawaan profil). Satu simpan = satu baris `audit_logs` berisi daftar
     * sebelum & sesudah, pelaku, dan alasan. Berlaku langsung untuk lembar
     * BARU; sesi yang sudah tersimpan tidak disentuh (standar dibekukan di sesi).
     *
     * @param  list<array{standard_id: int, label_cetak?: ?string, urutan?: ?int, hanya_cetak?: bool}>  $daftar
     */
    public function tetapkan(User $oleh, CalibrationProfile $profil, array $daftar, string $alasan): void
    {
        $org = (int) $oleh->organization_id;
        $kode = $profil->kode();

        DB::transaction(function () use ($oleh, $org, $kode, $daftar, $alasan): void {
            // Serialkan PUT bersamaan untuk lab ini: kunci baris organisasi (kunci baris
            // tautan saja tidak menahan insert bila belum ada baris) lalu baris tautannya.
            Organization::query()->whereKey($org)->lockForUpdate()->first();
            StandarProfil::query()->where('organization_id', $org)->where('kode_profil', $kode)->lockForUpdate()->get();

            $lama = $this->tautan($org, $kode);
            $sebelum = $this->potret($lama);

            $keep = [];

            foreach (array_values($daftar) as $n => $d) {
                $keep[] = (int) $d['standard_id'];

                StandarProfil::query()->updateOrCreate(
                    ['organization_id' => $org, 'standard_id' => (int) $d['standard_id'], 'kode_profil' => $kode],
                    ['label_cetak' => $d['label_cetak'] ?? null, 'urutan' => $d['urutan'] ?? $n, 'hanya_cetak' => (bool) ($d['hanya_cetak'] ?? false)],
                );
            }

            StandarProfil::query()
                ->where('organization_id', $org)
                ->where('kode_profil', $kode)
                ->whereNotIn('standard_id', $keep)
                ->delete();

            AuditLog::create([
                'organization_id' => $org,
                'entity_type' => 'standar_profil',
                'entity_id' => $org,
                'action' => AuditLog::ACTION_DIUBAH,
                'old_data' => ['kode_profil' => $kode, 'sumber' => $lama->isEmpty() ? 'bawaan' : 'tabel', 'standar' => $sebelum],
                'new_data' => ['kode_profil' => $kode, 'sumber' => $daftar === [] ? 'bawaan' : 'tabel', 'standar' => $this->potret($this->tautan($org, $kode))],
                'changed_by' => $oleh->id,
                'note' => $alasan,
            ]);
        });
    }

    /**
     * @param  Collection<int, StandarProfil>  $tautan
     * @return list<array{standard_id: int, label_cetak: ?string, urutan: int}>
     */
    private function potret(Collection $tautan): array
    {
        return $tautan->map(static fn (StandarProfil $t): array => [
            'standard_id' => (int) $t->standard_id,
            'label_cetak' => $t->label_cetak,
            'urutan' => (int) $t->urutan,
            'hanya_cetak' => (bool) $t->hanya_cetak,
        ])->values()->all();
    }
}
