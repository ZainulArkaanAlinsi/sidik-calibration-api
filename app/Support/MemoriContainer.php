<?php

namespace App\Support;

/**
 * Sisa memori container dari cgroup (v2, lalu v1), untuk menentukan `memory_limit` proses anak
 * `studio:siapkan-hitung --proses-satu`.
 *
 * Kenapa tidak angka tetap: 13 Des 2026 di Render (512 MB) ke-62 workbook bersandi gagal di batas tetap
 * 84M (56 `memori`, 6 `kode_keluar_255`), padahal container baru memakai ~220 MB saat diam. Batas yang
 * dihitung dari sisa memori SAAT anak dijalankan memakai ruang yang benar-benar ada, dan tetap menyisakan
 * cadangan untuk FrankenPHP, queue worker, dan memori libxml yang tidak dihitung `memory_limit` PHP.
 *
 * Cache berkas tidak aktif (`inactive_file`) dihitung sebagai sisa karena kernel bisa mengambilnya kembali.
 * Tidak terbaca (lokal, Windows, cgroup tanpa batas) = batas bawah, yaitu perilaku lama.
 */
final class MemoriContainer
{
    /**
     * Ruang yang selalu disisakan untuk proses lain di container. Terukur 14 Des 2026 (loop shell, cadangan 128 MB):
     * container memuncak 351 dari 512 MB dengan anak 123M, puncak anak 120 MB, jadi ~160 MB tidak pernah terpakai.
     * 96 MB: puncak perkiraan ~385 MB, sisa >120 MB untuk request FrankenPHP.
     */
    public const CADANGAN_BYTE = 96 * 1024 * 1024;

    /** Batas bawah = batas lama yang terukur cukup untuk master `.enc` terbesar (11 Des 2026). */
    public const BATAS_BAWAH_MB = 84;

    public const BATAS_ATAS_MB = 288;

    /** Batas cgroup di atas ini dianggap "tanpa batas" (v1 menulis ~9,2e18). */
    private const TANPA_BATAS_BYTE = 64 * 1024 * 1024 * 1024;

    public function __construct(private readonly string $akar = '/sys/fs/cgroup') {}

    /** Sisa byte container (batas - pakai + cache berkas tidak aktif); null bila tidak terbaca atau tanpa batas. */
    public function sisaByte(): ?int
    {
        $sumber = [
            ['memory.max', 'memory.current', 'memory.stat', 'inactive_file'],
            ['memory/memory.limit_in_bytes', 'memory/memory.usage_in_bytes', 'memory/memory.stat', 'total_inactive_file'],
        ];

        foreach ($sumber as [$berkasBatas, $berkasPakai, $berkasStat, $kunciCache]) {
            $batas = $this->bacaAngka($berkasBatas);
            $pakai = $this->bacaAngka($berkasPakai);

            if ($batas === null || $pakai === null) {
                continue;
            }

            if ($batas <= 0 || $batas >= self::TANPA_BATAS_BYTE) {
                return null;
            }

            return max(0, $batas - $pakai + ($this->bacaStat($berkasStat, $kunciCache) ?? 0));
        }

        return null;
    }

    /** `memory_limit` anak dalam MB: sisa dikurangi cadangan, dijepit ke [BATAS_BAWAH_MB, BATAS_ATAS_MB]. */
    public function batasAnakMb(): int
    {
        $sisa = $this->sisaByte();

        if ($sisa === null) {
            return self::BATAS_BAWAH_MB;
        }

        $mb = intdiv(max(0, $sisa - self::CADANGAN_BYTE), 1024 * 1024);

        return max(self::BATAS_BAWAH_MB, min(self::BATAS_ATAS_MB, $mb));
    }

    private function bacaAngka(string $berkas): ?int
    {
        $isi = @file_get_contents($this->akar.'/'.$berkas);

        if (! is_string($isi)) {
            return null;
        }

        $isi = trim($isi);

        // v2 menulis `max` untuk tanpa batas.
        if ($isi === 'max') {
            return PHP_INT_MAX;
        }

        return ctype_digit($isi) ? (int) $isi : null;
    }

    private function bacaStat(string $berkas, string $kunci): ?int
    {
        $isi = @file_get_contents($this->akar.'/'.$berkas);

        if (! is_string($isi)) {
            return null;
        }

        return preg_match('/^'.preg_quote($kunci, '/').' (\d+)$/m', $isi, $m) === 1 ? (int) $m[1] : null;
    }
}
