<?php

namespace App\Http\Controllers\Pelanggan;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Equipment;
use App\Models\KodeAksesAlat;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Pelanggan\KabarTahapAlat;
use App\Services\Pelanggan\PenerbitKodeAkses;
use App\Services\Pelanggan\UnduhPdfSertifikat;
use App\Services\TahapPaket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lacak SATU alat tanpa login (keputusan pemilik 4 Des 2026).
 *
 * Kontrak: docs/perintah-frontend-lacak-alat.md. Dua cara membuka:
 *
 * - `{kode}` dari admin (`kode_akses_alat`, dicocokkan lewat `PenerbitKodeAkses::hash`), atau
 * - `{nomor_seri, nomor_order}` BERSAMA. Nomor seri saja ditolak 422: nomor seri tercetak di
 *   badan alat dan bisa ditebak/dilihat orang lain; nomor order hanya dipegang pelanggan.
 *
 * Semua kegagalan (kode salah/dicabut, pasangan tidak cocok, alat terhapus) dijawab SATU bentuk
 * 404 `{kode: tidak_ditemukan}` supaya jawaban tidak membedakan "pernah ada" dari "tidak ada".
 *
 * Yang TIDAK pernah keluar: ID internal (alat, perusahaan, pengguna, sertifikat selain di tautan
 * bertanda tangan), email, telepon, alamat, nama teknisi/penyetuju.
 */
class LacakAlatController extends Controller
{
    /** Masa berlaku `url_unduh`. */
    public const MENIT_TAUTAN = 15;

    /** 12 karakter — muat di `audit_logs.action`. */
    public const AKSI_LACAK = 'lacak_publik';

    /** 18 karakter. */
    public const AKSI_LACAK_GAGAL = 'lacak_publik_gagal';

    /** Percobaan seri+order GAGAL per nomor seri per hari kalender (semua IP digabung). */
    public const MAKS_GAGAL_PER_SERI = 10;

    /** Order/sesi yang lebih tua dari ini tidak bisa membuka alat lewat seri+order. */
    public const BULAN_ORDER = 12;

    public function __construct(
        private readonly KabarTahapAlat $kabarTahap,
    ) {}

    public function lacak(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kode' => ['nullable', 'string', 'max:40'],
            'nomor_seri' => ['nullable', 'string', 'max:120', 'required_without:kode'],
            'nomor_order' => ['nullable', 'string', 'max:120', 'required_with:nomor_seri', 'required_without:kode'],
        ], [
            'nomor_seri.required_without' => 'Masukkan kode akses alat, atau nomor seri beserta nomor order.',
            'nomor_order.required_with' => 'Nomor seri saja tidak cukup. Masukkan juga nomor order dari tanda terima.',
            'nomor_order.required_without' => 'Masukkan kode akses alat, atau nomor seri beserta nomor order.',
        ]);

        $kode = filled($data['kode'] ?? null) ? PenerbitKodeAkses::normalisasi($data['kode']) : null;

        if ($kode !== null) {
            $cara = 'kode';
            $alat = $this->dariKode($kode);
        } else {
            $cara = 'seri_order';
            $seri = trim((string) $data['nomor_seri']);
            $ember = $this->emberSeri($seri);

            // Ember GLOBAL per nomor seri, di atas ember per IP: menahan penebakan nomor order
            // untuk satu alat dari banyak IP. Penuh = 429 untuk semua pemanggil seri itu sampai
            // pergantian hari (termasuk pasangan yang benar) -- jawabannya sama untuk seri yang
            // ada maupun tidak, jadi tidak membocorkan keberadaan alat.
            if (RateLimiter::tooManyAttempts($ember, self::MAKS_GAGAL_PER_SERI)) {
                return response()->json([
                    'kode' => 'terlalu_sering',
                    'message' => 'Terlalu banyak percobaan untuk nomor seri ini. Coba lagi besok atau minta kode akses ke lab.',
                ], 429);
            }

            $alat = $this->dariSeriOrder($seri, trim((string) $data['nomor_order']));

            if ($alat === null) {
                // Reset otomatis harian: kunci membawa tanggal, dan umurnya habis di tengah malam.
                RateLimiter::hit($ember, max(1, (int) now()->diffInSeconds(now()->endOfDay())) + 1);
            }
        }

        if ($alat === null) {
            return $this->tidakDitemukan($request, $cara, $kode);
        }

        AuditLog::create([
            'organization_id' => $alat->organization_id,
            'entity_type' => $alat->getTable(),
            'entity_id' => $alat->getKey(),
            'action' => self::AKSI_LACAK,
            'old_data' => null,
            'new_data' => ['cara' => $cara, 'ip_hash' => $this->ipHash($request)],
            'changed_by' => null,
            'note' => 'Lacak alat tanpa login berhasil',
        ]);

        return response()->json(['data' => $this->ringkasan($alat)]);
    }

    /**
     * Unduh PDF lewat tautan bertanda tangan dari [lacak]. Tanda tangan diperiksa DI SINI (bukan
     * middleware `signed`, yang menjawab 403): tanda tangan salah/kedaluwarsa dijawab 404 seragam,
     * sama seperti rute pelanggan ber-ID lain (`IsolasiPerusahaanTest`, BR-02).
     */
    public function unduh(Request $request, UnduhPdfSertifikat $unduh, string $sertifikat): StreamedResponse|JsonResponse
    {
        if (! URL::hasValidSignature($request) || ! ctype_digit((string) $request->query('alat'))) {
            return $this->jawaban404();
        }

        $baris = Certificate::query()
            ->whereKey($sertifikat)
            ->whereIn('status', [Certificate::STATUS_TERBIT, Certificate::STATUS_DIBATALKAN])
            ->whereHas('session', fn (Builder $s) => $s->where('equipment_id', (int) $request->query('alat')))
            ->with('session:id,equipment_id')
            ->first();

        $alat = $baris === null ? null : Equipment::query()->find($baris->session?->equipment_id);

        if ($baris === null || $alat === null || $alat->organization_id !== $baris->organization_id) {
            return $this->jawaban404();
        }

        return $unduh->kirim(
            $baris,
            null,
            ['customer_id' => $alat->customer_id, 'jalur' => 'lacak_alat'],
            'Diunduh lewat tautan lacak alat (tanpa login)',
        );
    }

    private function dariKode(string $kode): ?Equipment
    {
        $baris = KodeAksesAlat::query()
            ->where('kode_hash', PenerbitKodeAkses::hash($kode))
            ->first();

        if ($baris === null) {
            return null;
        }

        if ($baris->dicabut_pada !== null) {
            // Kode dicabut: barisnya diketahui, jadi percobaan tercatat di riwayat alatnya.
            AuditLog::create([
                'organization_id' => $baris->organization_id,
                'entity_type' => (new Equipment)->getTable(),
                'entity_id' => $baris->equipment_id,
                'action' => self::AKSI_LACAK_GAGAL,
                'old_data' => null,
                'new_data' => ['cara' => 'kode', 'alasan' => 'kode_dicabut', 'akhiran' => $baris->akhiran],
                'changed_by' => null,
                'note' => 'Lacak alat memakai kode yang sudah dicabut',
            ]);

            return null;
        }

        return $this->alatPelanggan()->whereKey($baris->equipment_id)->first();
    }

    /**
     * Alat yang nomor serinya cocok DAN pernah masuk order bernomor itu milik perusahaan pemilik
     * alat. Nomor order = `orders.nomor` (paket) atau `calibration_sessions.nomor_order` (yang
     * tercetak di sertifikat), sama dengan pencarian `/sertifikat?q=`. Lebih dari satu alat cocok
     * dianggap tidak ditemukan: jawaban tidak boleh memilih secara acak.
     */
    private function dariSeriOrder(string $seri, string $order): ?Equipment
    {
        if ($seri === '' || $order === '') {
            return null;
        }

        $batas = now()->subMonths(self::BULAN_ORDER);

        $kandidat = $this->alatPelanggan()
            ->where('serial_number', $seri)
            ->where(fn (Builder $q) => $q
                ->whereExists(fn ($sub) => $sub->selectRaw('1')
                    ->from('order_items')
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->whereColumn('order_items.equipment_id', 'equipments.id')
                    ->whereColumn('orders.customer_id', 'equipments.customer_id')
                    ->whereColumn('orders.organization_id', 'equipments.organization_id')
                    ->where('orders.status', '!=', Order::STATUS_DIBATALKAN)
                    ->where('orders.nomor', $order)
                    // Hanya order 12 bulan terakhir (tanpa tanggal masuk: tanggal barisnya).
                    ->where(fn ($t) => $t->where('orders.tanggal_masuk', '>=', $batas->toDateString())
                        ->orWhere(fn ($n) => $n->whereNull('orders.tanggal_masuk')
                            ->where('orders.created_at', '>=', $batas))))
                ->orWhereHas('calibrationSessions', fn (Builder $s) => $s->where('nomor_order', $order)
                    ->where(fn (Builder $t) => $t->where('tanggal_kalibrasi', '>=', $batas->toDateString())
                        ->orWhere(fn (Builder $n) => $n->whereNull('tanggal_kalibrasi')
                            ->where('created_at', '>=', $batas)))))
            ->limit(2)
            ->get();

        return $kandidat->count() === 1 ? $kandidat->first() : null;
    }

    /** @return Builder<Equipment> */
    private function alatPelanggan(): Builder
    {
        return Equipment::query()->whereNotNull('customer_id')->with('customer:id,nama');
    }

    /** @return array<string, mixed> */
    private function ringkasan(Equipment $alat): array
    {
        return [
            'alat' => [
                'nama' => $alat->nama_alat,
                'merek' => $alat->merk,
                'tipe' => $alat->model,
                'nomor_seri' => $alat->serial_number,
            ],
            'perusahaan' => ['nama' => $alat->customer?->nama],
            'order_terakhir' => $this->orderTerakhir($alat),
            'sertifikat' => $this->sertifikat($alat),
        ];
    }

    /** @return array{nomor_order: string, tahap: string, tahap_label: string, diperbarui_pada: string|null}|null */
    private function orderTerakhir(Equipment $alat): ?array
    {
        $item = OrderItem::query()
            ->select('order_items.*')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.equipment_id', $alat->getKey())
            ->where('orders.customer_id', $alat->customer_id)
            ->where('orders.organization_id', $alat->organization_id)
            ->where('orders.status', '!=', Order::STATUS_DIBATALKAN)
            ->orderByDesc('orders.tanggal_masuk')
            ->orderByDesc('orders.id')
            ->orderByDesc('order_items.id')
            ->with(['order:id,nomor', 'sesiTerakhir', 'sesiTerakhir.certificate'])
            ->first();

        if ($item === null) {
            return null;
        }

        // Tahap yang DILIHAT pelanggan — satu fungsi dengan kabar tahap & `/paket`.
        $tahap = $this->kabarTahap->tahapTampil($item);

        /** @var CalibrationSession|null $sesi */
        $sesi = $item->sesiTerakhir;
        $waktu = collect([
            $item->updated_at,
            $item->tahap_fisik_pada,
            $sesi?->updated_at,
            $sesi?->certificate?->updated_at,
        ])->filter()->map(fn ($w) => Carbon::parse($w))->max();

        return [
            'nomor_order' => (string) $item->order->nomor,
            'tahap' => $tahap,
            'tahap_label' => TahapPaket::LABEL_PELANGGAN[$tahap] ?? $tahap,
            'diperbarui_pada' => $waktu?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function sertifikat(Equipment $alat): array
    {
        $kedaluwarsa = now()->addMinutes(self::MENIT_TAUTAN);

        return Certificate::query()
            ->where('status', Certificate::STATUS_TERBIT)
            ->where('organization_id', $alat->organization_id)
            ->whereHas('session', fn (Builder $s) => $s->where('equipment_id', $alat->getKey()))
            ->with(['session:id,equipment_id,tanggal_kalibrasi', 'revisiTerakhir'])
            ->orderByDesc('diterbitkan_pada')
            ->orderByDesc('id')
            ->get()
            ->map(function (Certificate $c) use ($alat, $kedaluwarsa): array {
                $revisi = $c->revisiTerakhir;
                $statusRevisi = $revisi !== null && in_array($revisi->status, Certificate::STATUS_PENGGANTI, true)
                    ? $revisi->status
                    : null;
                $header = (array) ($c->snapshot['header'] ?? []);

                return [
                    'nomor' => $c->nomor,
                    'tanggal_kalibrasi' => $c->session?->tanggal_kalibrasi?->toDateString()
                        ?? ($header['calibration_date'] ?? null),
                    'berlaku_sampai' => $c->berlaku_sampai?->toDateString(),
                    // `berlaku` / `digantikan` — definisi yang sama dengan `SertifikatPelangganResource`.
                    'status' => Certificate::labelDokumen((string) $c->status, $statusRevisi) === Certificate::DOKUMEN_DIGANTIKAN
                        ? Certificate::DOKUMEN_DIGANTIKAN
                        : Certificate::DOKUMEN_BERLAKU,
                    'url_unduh' => filled($c->pdf_path)
                        ? URL::temporarySignedRoute(
                            'pelanggan.lacak.sertifikat.unduh',
                            $kedaluwarsa,
                            ['sertifikat' => $c->getKey(), 'alat' => $alat->getKey()],
                        )
                        : null,
                ];
            })
            ->values()
            ->all();
    }

    private function tidakDitemukan(Request $request, string $cara, ?string $kode): JsonResponse
    {
        // Tanpa organisasi yang diketahui, `audit_logs` (organization_id wajib) tidak bisa dipakai;
        // kegagalan dicatat ke log server. Kode polos tidak pernah ditulis — cukup 4 simbol akhirnya.
        Log::info('lacak_publik_gagal', [
            'cara' => $cara,
            'akhiran' => $kode !== null ? substr($kode, -4) : null,
            'ip_hash' => $this->ipHash($request),
        ]);

        return $this->jawaban404();
    }

    private function jawaban404(): JsonResponse
    {
        return response()->json([
            'kode' => 'tidak_ditemukan',
            'message' => 'Data alat tidak ditemukan. Periksa kembali kode atau nomor seri dan nomor order Anda.',
        ], 404);
    }

    /** Kunci ember gagal per nomor seri: bentuk normal (huruf besar, tanpa spasi/minus), per tanggal. */
    private function emberSeri(string $seri): string
    {
        return 'pelanggan-lacak-seri|'.now()->toDateString().'|'
            .hash('sha256', PenerbitKodeAkses::normalisasi($seri));
    }

    /** IP tidak disimpan polos; sha256 terpotong cukup untuk mengenali pola banjir. */
    private function ipHash(Request $request): string
    {
        return substr(hash('sha256', (string) $request->ip()), 0, 16);
    }
}
