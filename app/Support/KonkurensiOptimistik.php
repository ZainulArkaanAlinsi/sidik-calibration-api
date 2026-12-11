<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Penjaga tulis-bersamaan (optimistic concurrency) untuk jalur yang sebelumnya
 * "yang terakhir menang": klien mengirim `diubah_pada` (updated_at baris yang
 * terakhir dilihatnya); bila baris sudah berubah sejak itu, simpan ditolak 409
 * dengan bentuk yang sama dengan `StudioAcuanSuntingController`
 * (`message`, `kode`, nilai terbaru).
 *
 * Aman untuk pemakaian biasa: klien lama yang TIDAK mengirim `diubah_pada`
 * tetap boleh menulis (hanya dicatat di log). Panggil di DALAM transaksi supaya
 * baris terkunci (`lockForUpdate`) selama pemeriksaan dan simpan.
 */
final class KonkurensiOptimistik
{
    public const KUNCI = 'diubah_pada';

    public static function periksa(Request $request, Model $baris, string $jalur): void
    {
        $dikirim = $request->input(self::KUNCI);

        if (! is_string($dikirim) || trim($dikirim) === '') {
            Log::info('konkurensi.tanpa_diubah_pada', ['jalur' => $jalur, 'id' => $baris->getKey(), 'user_id' => $request->user()?->id]);

            return;
        }

        try {
            $dilihat = Carbon::parse($dikirim)->getTimestamp();
        } catch (\Throwable) {
            self::tolak('diubah_pada tidak valid.', 'diubah_pada_tidak_valid', null, 422);
        }

        $sekarang = $baris->newQuery()->whereKey($baris->getKey())->lockForUpdate()->value('updated_at');

        if ($sekarang === null) {
            return;
        }

        $sekarang = Carbon::parse($sekarang);

        if ($sekarang->getTimestamp() !== $dilihat) {
            self::tolak(
                'Data sudah diubah orang lain sejak kamu memuatnya. Muat ulang, lalu ulangi perubahanmu.',
                'data_berubah',
                $sekarang->toIso8601String(),
            );
        }
    }

    private static function tolak(string $pesan, string $kode, ?string $terbaru, int $status = 409): never
    {
        throw new HttpResponseException(response()->json([
            'message' => $pesan,
            'kode' => $kode,
            'diubah_pada_terbaru' => $terbaru,
        ], $status));
    }
}
