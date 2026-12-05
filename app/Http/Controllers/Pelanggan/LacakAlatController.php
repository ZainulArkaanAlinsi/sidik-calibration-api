<?php

namespace App\Http\Controllers\Pelanggan;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Pelanggan\PenerbitKodeAkses;
use App\Services\Pencarian\PolaCari;
use App\Support\Pelanggan\Konteks;
use App\Support\Pelanggan\LingkupData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/pelanggan/v1/lacak?q=` — lacak alat milik perusahaan pengguna sendiri.
 *
 * Keputusan pemilik 5 Des 2026: lacak TANPA login (4 Des 2026, `POST /lacak` +
 * unduh bertanda tangan) dicabut. Sekarang rute ini di grup `pelanggan.aktif` +
 * `perusahaan`: akun `pending`, akun tanpa keanggotaan, dan token aplikasi lain
 * tidak pernah sampai ke sini, dan pencarian dimulai dari `LingkupData::alat()`
 * — `customer_id` dari `KonteksPerusahaan`, tidak pernah dari request.
 *
 * `q` dicocokkan ke tiga hal (salah satu cukup):
 * - nomor seri alat (longgar soal pemisah, sama dengan `GET /alat?q=`);
 * - nomor order: `orders.nomor` (paket, order perusahaan ini yang tidak dibatalkan)
 *   atau `calibration_sessions.nomor_order` (yang tercetak di sertifikat);
 * - kode akses alat dari admin (`kode_akses_alat`, belum dicabut).
 *
 * Bentuk respons = `GET /alat` (`AlatController::responsDaftar`). Tidak ada hasil =
 * 200 dengan `data: []`.
 */
class LacakAlatController extends Controller
{
    public function __invoke(Request $request, Konteks $konteks, AlatController $daftar): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ], [
            'q.required' => 'Masukkan nomor seri, nomor order, atau kode akses alat.',
        ]);

        $q = trim((string) $data['q']);
        $kata = PolaCari::like($q);
        $kodeHash = PenerbitKodeAkses::normalisasi($q) === '' ? null : PenerbitKodeAkses::hash($q);
        $lingkup = new LingkupData($konteks);

        $alat = $lingkup->alat()
            ->where(function (Builder $cari) use ($q, $kata, $kodeHash): void {
                if ($kata !== null) {
                    $cari->orWhere('serial_number', 'like', $kata);
                }

                $cari->orWhereExists(fn ($sub) => $sub->selectRaw('1')
                    ->from('order_items')
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->whereColumn('order_items.equipment_id', 'equipments.id')
                    ->whereColumn('orders.customer_id', 'equipments.customer_id')
                    ->whereColumn('orders.organization_id', 'equipments.organization_id')
                    ->where('orders.status', '!=', Order::STATUS_DIBATALKAN)
                    ->where('orders.nomor', $q))
                    ->orWhereHas('calibrationSessions', fn (Builder $s) => $s->where('nomor_order', $q));

                if ($kodeHash !== null) {
                    $cari->orWhereExists(fn ($sub) => $sub->selectRaw('1')
                        ->from('kode_akses_alat')
                        ->whereColumn('kode_akses_alat.equipment_id', 'equipments.id')
                        ->whereColumn('kode_akses_alat.organization_id', 'equipments.organization_id')
                        ->whereNull('kode_akses_alat.dicabut_pada')
                        ->where('kode_akses_alat.kode_hash', $kodeHash));
                }
            })
            ->orderBy('nama_alat')
            ->orderBy('id')
            ->paginate($data['per_page'] ?? 20);

        return $daftar->responsDaftar($request, $lingkup, $alat);
    }
}
