<?php

namespace App\Support;

use App\Models\WorksheetExtractionLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Jejak jalur pindai Gemini (`POST /api/v1/pindai-lembar`) untuk pemilik yang "buta" (4 Des 2026:
 * foto dipotret di APK tetapi tidak ada satu pun baris pindai di log Render). Semua di sini TANPA PII:
 * hanya hitungan dan waktu.
 *
 *  - [lingkup]: baris `worksheet_extraction_logs` milik jalur ini (tabel dipakai bersama);
 *  - [catatHttp]: counter status HTTP per hari di cache, diisi middleware `CatatPindaiLembar` supaya
 *    401/403/413/422/429 yang terjadi SEBELUM controller juga terhitung;
 *  - [ringkas]: blok `pindai` di `GET /api/health` publik.
 */
class JejakPindaiLembar
{
    public const PATH = 'api/v1/pindai-lembar';

    /** Status HTTP yang dihitung terpisah; selain ini masuk `lain`. */
    private const STATUS_HTTP = [200, 401, 403, 413, 419, 422, 429, 500, 502, 503];

    /**
     * Baris jalur ini: tanpa sesi kerja, `ukuran_gambar_byte` terisi (jalur LLM lama tidak mengisinya),
     * dan model bukan Google Vision (`google-vision:*`, yang juga mengisi ukuran).
     *
     * @return Builder<WorksheetExtractionLog>
     */
    public static function lingkup(): Builder
    {
        return WorksheetExtractionLog::query()
            ->whereNull('calibration_session_id')
            ->whereNotNull('ukuran_gambar_byte')
            ->where('model', 'not like', 'google-vision%');
    }

    /** Status DB -> status yang dibaca pemilik di log/health. */
    public static function statusBaku(string $status, ?string $sebab): string
    {
        return match (true) {
            $status === 'sukses' && $sebab !== null => 'satu_run_gagal',
            $status === 'sukses' => 'gemini_ok',
            $status === 'dimatikan' => 'nonaktif',
            default => $status,
        };
    }

    /** Tidak pernah melempar: jejak tidak boleh mengubah jawaban. */
    public static function catatHttp(int $status): void
    {
        try {
            $kode = in_array($status, self::STATUS_HTTP, true) ? (string) $status : 'lain';
            $kunci = self::kunciHttp($kode);
            Cache::add($kunci, 0, now()->addDays(2));
            Cache::increment($kunci);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Blok `pindai` untuk `/api/health`. Hitungan saja (tanpa user, email, isi, atau hash), hari ini
     * menurut zona waktu aplikasi. Gagal membaca = `null`, health tetap menjawab.
     *
     * @return array<string, mixed>|null
     */
    public static function ringkas(): ?array
    {
        // `/api/health` is public and unthrottled: cache the summary briefly so
        // repeated hits cost one query batch per 30 s, not one per request.
        try {
            // Cache holds plain arrays only: the cache store refuses to unserialize
            // objects (`serializable_classes` = false), so stdClass would come back
            // as __PHP_Incomplete_Class. Cast to objects after reading.
            $ringkas = Cache::remember('pindai-lembar:ringkas', 30, fn () => self::hitungRingkas());
        } catch (Throwable) {
            $ringkas = self::hitungRingkas();
        }

        return self::jadikanObjek($ringkas);
    }

    /**
     * Empty maps must serialize as JSON `{}`, not `[]`.
     *
     * @param  array<string, mixed>|null  $ringkas
     * @return array<string, mixed>|null
     */
    private static function jadikanObjek(?array $ringkas): ?array
    {
        if (! is_array($ringkas['hari_ini'] ?? null)) {
            return $ringkas;
        }
        foreach (['per_status', 'http'] as $k) {
            if (is_array($ringkas['hari_ini'][$k] ?? null)) {
                $ringkas['hari_ini'][$k] = (object) $ringkas['hari_ini'][$k];
            }
        }

        return $ringkas;
    }

    private static function hitungRingkas(): ?array
    {
        try {
            $mulai = now()->startOfDay();
            $perStatus = [];
            foreach (self::lingkup()->where('created_at', '>=', $mulai)->get(['status', 'error']) as $baris) {
                $s = self::statusBaku((string) $baris->status, $baris->error);
                $perStatus[$s] = ($perStatus[$s] ?? 0) + 1;
            }
            ksort($perStatus);

            $http = [];
            foreach ([...array_map('strval', self::STATUS_HTTP), 'lain'] as $kode) {
                $n = (int) Cache::get(self::kunciHttp($kode), 0);
                if ($n > 0) {
                    $http[$kode] = $n;
                }
            }

            $terakhir = self::lingkup()->latest('id')->value('created_at');

            return [
                'hari_ini' => [
                    'total' => array_sum($perStatus),
                    'per_status' => $perStatus,
                    'http' => $http,
                ],
                'terakhir_pada' => $terakhir === null ? null : Carbon::parse($terakhir)->toIso8601String(),
            ];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function kunciHttp(string $kode): string
    {
        return 'pindai-lembar:http:'.now()->format('Y-m-d').':'.$kode;
    }
}
