<?php

namespace App\Services\Studio\Workbook;

use App\Models\WorkbookMaster;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Workbook UTAMA per jenis alat (keputusan pemilik 11 Des 2026): satu jenis
 * alat = satu workbook yang dipakai dan disunting; yang lain tidak dihapus,
 * hanya menjadi "versi lain" di bawahnya.
 *
 * Jenis alat = bagian depan `kunci_jenis` sebelum ":" (keluarga ?? kode_profil,
 * lihat `KunciJenisWorkbook`) — sama dengan pengelompokan yang dilihat pemilik
 * di daftar. Ini lapisan ATAS `aktif` (satu aktif per varian): `utama` hanya
 * memilih satu di antara master aktif sejenis, tidak mengubah `aktif`,
 * `kunci_jenis`, `versi`, maupun perhitungan apa pun.
 *
 * Kolom `utama` true|NULL (sama dengan `aktif`). Kandidat = aktif & tidak
 * diarsipkan. Terbaru = petunjuk nama ("terbaru" > "new/baru"), lalu `versi`
 * terbesar, lalu `created_at` terbaru, lalu id terbesar — deterministik.
 */
final class UtamaWorkbook
{
    public static function grup(?string $kunciJenis, ?string $kodeProfil = null): string
    {
        $kunci = (string) $kunciJenis;
        $depan = $kunci !== '' ? explode(':', $kunci, 2)[0] : '';

        return $depan !== '' ? $depan : ((string) $kodeProfil !== '' ? (string) $kodeProfil : 'tanpa-profil');
    }

    /** 2 = "terbaru", 1 = "new"/"baru", 0 = tanpa petunjuk. */
    public static function petunjukNama(string $nama): int
    {
        $token = preg_split('/[^a-z0-9]+/', mb_strtolower($nama, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return match (true) {
            in_array('terbaru', $token, true) => 2,
            in_array('new', $token, true), in_array('baru', $token, true) => 1,
            default => 0,
        };
    }

    /**
     * Urut terbaru-dulu. Elemen: objek dengan id, nama, versi, created_at (model atau baris DB).
     *
     * @param  iterable<object>  $baris
     * @return list<object>
     */
    public static function urutTerbaru(iterable $baris): array
    {
        $daftar = is_array($baris) ? $baris : iterator_to_array($baris, false);

        usort($daftar, static function (object $a, object $b): int {
            return [self::petunjukNama((string) $b->nama), (int) $b->versi, (string) $b->created_at, (int) $b->id]
                <=> [self::petunjukNama((string) $a->nama), (int) $a->versi, (string) $a->created_at, (int) $a->id];
        });

        return $daftar;
    }

    /**
     * Impor sukses: master baru yang AKTIF jadi utama jenisnya (yang terbaru
     * menang). Dipanggil di dalam transaksi impor, sesudah baris dibuat.
     */
    public function dariImpor(WorkbookMaster $baru): void
    {
        if (! $baru->aktif || $baru->diarsipkan_pada !== null) {
            return;
        }

        $this->tetapkan($baru, null);
    }

    /** Jadikan `$w` utama jenisnya, dicatat (Diaudit) dengan alasan. */
    public function jadikanUtama(WorkbookMaster $w, string $alasan): WorkbookMaster
    {
        return DB::transaction(function () use ($w, $alasan): WorkbookMaster {
            $w = WorkbookMaster::query()->whereKey($w->id)->lockForUpdate()->firstOrFail();

            if ($w->diarsipkan_pada !== null) {
                throw new RuntimeException('Workbook yang diarsipkan tidak bisa jadi utama.');
            }

            if (! $w->aktif) {
                throw new RuntimeException('Hanya workbook aktif yang bisa jadi utama; aktifkan versinya dulu.');
            }

            $this->tetapkan($w, $alasan);

            return $w->refresh();
        });
    }

    /**
     * Pastikan jenis `$grup` punya TEPAT satu utama di antara kandidatnya
     * (dipanggil setelah arsip/aktifkan/pindah jenis). Utama yang masih sah
     * dipertahankan; kalau tidak ada, yang terbaru naik.
     */
    public function rapikan(int $organisasiId, string $grup, ?string $alasan = null): void
    {
        $anggota = $this->anggota($organisasiId, $grup, kunci: true);
        $sah = $anggota->filter(static fn (WorkbookMaster $r): bool => $r->aktif && $r->diarsipkan_pada === null);
        $utama = $sah->filter(static fn (WorkbookMaster $r): bool => (bool) $r->utama);

        if ($sah->isEmpty()) {
            $this->lepasSemua($anggota, $alasan);

            return;
        }

        if ($utama->count() === 1 && $anggota->filter(static fn (WorkbookMaster $r): bool => (bool) $r->utama)->count() === 1) {
            return;
        }

        $pilih = self::urutTerbaru($utama->isNotEmpty() ? $utama : $sah)[0];
        $this->tetapkan($pilih, $alasan ?? 'Utama jenis dirapikan otomatis.');
    }

    /**
     * Isi awal (migrasi) dan perintah `studio:tetapkan-utama`: untuk tiap
     * (lab, jenis) tanpa tepat satu utama, pilih yang terbaru. `$pilihan`
     * = [grup => potongan nama] menimpa aturan otomatis. Lewat query builder
     * (tanpa audit): penataan data, bukan aksi pengguna.
     *
     * @param  array<string, string>  $pilihan
     * @return list<array{organisasi: int, grup: string, id: int, nama: string, jumlah: int, diubah: bool}>
     */
    public static function tataAwal(array $pilihan = [], bool $kering = false): array
    {
        $baris = DB::table('workbook_master')
            ->whereNull('diarsipkan_pada')
            ->where('aktif', true)
            ->get(['id', 'organization_id', 'kunci_jenis', 'kode_profil', 'nama', 'versi', 'created_at', 'utama']);

        $kelompok = [];
        foreach ($baris as $b) {
            $kelompok[$b->organization_id."\n".self::grup($b->kunci_jenis, $b->kode_profil)][] = $b;
        }

        $laporan = [];
        ksort($kelompok);

        foreach ($kelompok as $kunci => $anggota) {
            [$org, $grup] = explode("\n", $kunci, 2);
            $sudah = array_values(array_filter($anggota, static fn (object $b): bool => (bool) $b->utama));
            $pilih = null;

            if (isset($pilihan[$grup])) {
                foreach ($anggota as $b) {
                    if (mb_stripos((string) $b->nama, $pilihan[$grup]) !== false) {
                        $pilih = $b;
                        break;
                    }
                }
            }

            if ($pilih === null) {
                $pilih = count($sudah) === 1 ? $sudah[0] : self::urutTerbaru($sudah !== [] ? $sudah : $anggota)[0];
            }

            $diubah = count($sudah) !== 1 || (int) $sudah[0]->id !== (int) $pilih->id;

            if ($diubah && ! $kering) {
                DB::table('workbook_master')
                    ->where('organization_id', (int) $org)
                    ->whereIn('id', array_map(static fn (object $b): int => (int) $b->id, $anggota))
                    ->where('id', '!=', $pilih->id)
                    ->update(['utama' => null]);
                DB::table('workbook_master')->where('id', $pilih->id)->update(['utama' => true]);
            }

            $laporan[] = ['organisasi' => (int) $org, 'grup' => $grup, 'id' => (int) $pilih->id, 'nama' => (string) $pilih->nama, 'jumlah' => count($anggota), 'diubah' => $diubah];
        }

        return $laporan;
    }

    /** `$w` jadi satu-satunya utama jenisnya; utama lain dilepas (lewat model → audit). */
    private function tetapkan(WorkbookMaster $w, ?string $alasan): void
    {
        $grup = self::grup($w->kunci_jenis, $w->kode_profil);

        foreach ($this->anggota((int) $w->organization_id, $grup, kunci: true) as $r) {
            if ((int) $r->id === (int) $w->id || ! $r->utama) {
                continue;
            }

            $r->utama = false;
            $r->catatan = self::tambahCatatan($r->catatan, "Bukan lagi utama jenis {$grup}: #{$w->id} jadi utama".($alasan !== null ? ". Alasan: {$alasan}" : '.'));
            $r->save();
        }

        if (! $w->utama) {
            $w->utama = true;
            $w->catatan = self::tambahCatatan($w->catatan, "Jadi utama jenis {$grup}".($alasan !== null ? ". Alasan: {$alasan}" : ' (impor terbaru).'));
            $w->save();
        }
    }

    /** @param  Collection<int, WorkbookMaster>  $anggota */
    private function lepasSemua(Collection $anggota, ?string $alasan): void
    {
        foreach ($anggota as $r) {
            if ($r->utama) {
                $r->utama = false;
                $r->save();
            }
        }
    }

    /** @return Collection<int, WorkbookMaster> */
    private function anggota(int $organisasiId, string $grup, bool $kunci): Collection
    {
        $q = WorkbookMaster::query()
            ->where('organization_id', $organisasiId)
            ->where(static function ($w) use ($grup): void {
                $w->where('kunci_jenis', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $grup).':%')
                    ->orWhere('kunci_jenis', $grup);
            })
            ->orderBy('id');

        return ($kunci ? $q->lockForUpdate() : $q)->get();
    }

    private static function tambahCatatan(?string $catatan, string $baru): string
    {
        return trim(($catatan ?? '').' ['.now()->format('Y-m-d').'] '.$baru);
    }
}
