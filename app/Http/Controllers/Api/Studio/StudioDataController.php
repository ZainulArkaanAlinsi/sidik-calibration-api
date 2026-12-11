<?php

namespace App\Http\Controllers\Api\Studio;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\PenjagaOrganisasi;
use App\Support\AlasanAksi;
use App\Support\KonkurensiOptimistik;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Editor data generik Sidik Studio: `/api/studio/data/*` (11 Des 2026).
 * Daftar tabel dan aturannya di `config/studio_data.php`; di luar daftar = 404.
 *
 * Gerbang: `studio` + `role:super_admin` (routes). Selalu lab pemilik token.
 * Hapus = hapus-lunak + alasan. Tiap tulis: audit model (`Diaudit`) + satu baris
 * alasan di `audit_logs`. `konfigurasi_versi` naik sendiri karena dihitung dari
 * `updated_at`/`deleted_at` tabelnya (lihat `KonfigurasiVersi`).
 */
class StudioDataController extends Controller
{
    private const DILINDUNGI = ['id', 'organization_id', 'created_at', 'updated_at', 'deleted_at'];

    public function daftar(): JsonResponse
    {
        $data = [];
        foreach (config('studio_data') as $nama => $c) {
            $data[] = [
                'tabel' => $nama,
                'label' => $c['label'],
                'kolom' => array_keys($c['kolom']),
                'wajib' => $c['wajib'],
            ];
        }

        return response()->json(['data' => $data]);
    }

    public function index(Request $request, string $tabelData): JsonResponse
    {
        $c = $this->konfigurasi($tabelData);
        $q = $this->kueri($request, $c);

        if (is_string($cari = $request->query('cari')) && $cari !== '') {
            $kolomTeks = array_values(array_filter(
                array_keys($c['kolom']),
                fn ($k) => in_array('string', $c['kolom'][$k], true),
            ));
            $q->where(function ($w) use ($kolomTeks, $cari) {
                foreach ($kolomTeks as $k) {
                    $w->orWhere($k, 'like', '%'.addcslashes($cari, '%_\\').'%');
                }
            });
        }
        foreach ((array) $request->query('filter', []) as $k => $v) {
            if (is_string($k) && array_key_exists($k, $c['kolom']) && is_scalar($v)) {
                $q->where($k, $v);
            }
        }

        $hal = $q->orderBy('id')->paginate(min(max((int) $request->query('per_halaman', 50), 1), 200));

        return response()->json([
            'data' => collect($hal->items())->map(fn (Model $m) => $this->baris($m, $c))->all(),
            'meta' => ['current_page' => $hal->currentPage(), 'last_page' => $hal->lastPage(), 'total' => $hal->total(), 'per_page' => $hal->perPage()],
        ]);
    }

    public function show(Request $request, string $tabelData, int $barisData): JsonResponse
    {
        $c = $this->konfigurasi($tabelData);

        return response()->json(['data' => $this->baris($this->cari($request, $c, $barisData), $c)]);
    }

    public function store(Request $request, string $tabelData): JsonResponse
    {
        $c = $this->konfigurasi($tabelData);
        $isi = $this->validasi($request, $c, true);
        $isi['organization_id'] = (int) $request->user()->organization_id;
        $alasan = AlasanAksi::baca($request);

        $baris = $this->simpan($c, function () use ($c, $isi) {
            $m = (new $c['model'])->forceFill($isi);
            $m->save();

            return $m;
        });
        $this->catatAlasan($request, $baris, 'dibikin_studio', null, $isi, $alasan);

        return response()->json(['data' => $this->baris($baris, $c)], 201);
    }

    public function update(Request $request, string $tabelData, int $barisData): JsonResponse
    {
        $c = $this->konfigurasi($tabelData);
        $baris = $this->cari($request, $c, $barisData);
        $isi = $this->validasi($request, $c, false);
        $alasan = AlasanAksi::baca($request);

        $lama = array_intersect_key($baris->getAttributes(), $isi);
        $this->simpan($c, function () use ($request, $baris, $isi, $tabelData) {
            KonkurensiOptimistik::periksa($request, $baris, 'studio_data.'.$tabelData);
            $baris->forceFill($isi)->save();

            return $baris;
        });
        $this->catatAlasan($request, $baris, 'diubah_studio', $lama, $isi, $alasan);

        return response()->json(['data' => $this->baris($baris->refresh(), $c)]);
    }

    public function destroy(Request $request, string $tabelData, int $barisData): JsonResponse
    {
        $c = $this->konfigurasi($tabelData);
        $baris = $this->cari($request, $c, $barisData);
        $alasan = AlasanAksi::baca($request);

        $baris->delete();
        $this->catatAlasan($request, $baris, 'dihapus_studio', null, null, $alasan);

        return response()->json(['message' => 'Data dihapus.', 'data' => ['id' => $barisData, 'dihapus' => true]]);
    }

    /** @return array<string, mixed> */
    private function konfigurasi(string $tabel): array
    {
        $c = config('studio_data.'.$tabel);
        abort_unless(is_array($c), 404);

        return $c;
    }

    private function kueri(Request $request, array $c)
    {
        return $c['model']::query()->where('organization_id', (int) $request->user()->organization_id);
    }

    private function cari(Request $request, array $c, int $id): Model
    {
        // Cari TANPA saringan organisasi dulu supaya baris lab lain tercatat lewat penjaga (404 sama).
        $baris = $c['model']::query()->findOrFail($id);
        PenjagaOrganisasi::pastikanSatu($request, $baris);

        return $baris;
    }

    /** @return array<string, mixed> */
    private function baris(Model $m, array $c): array
    {
        return ['id' => $m->getKey()] + $m->only(array_keys($c['kolom']))
            + ['diubah_pada' => $m->updated_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function validasi(Request $request, array $c, bool $buat): array
    {
        $dikirim = $request->except(['alasan', 'diubah_pada']);
        $asing = array_diff(array_map('strval', array_keys($dikirim)), array_keys($c['kolom']));
        if ($asing !== []) {
            $tolak = array_values(array_intersect($asing, self::DILINDUNGI)) ?: array_values($asing);
            throw ValidationException::withMessages([
                'kolom' => ['Kolom tidak boleh diubah: '.implode(', ', $tolak).'.'],
            ]);
        }

        $aturan = [];
        foreach ($c['kolom'] as $k => $a) {
            $kolomWajib = in_array($k, $c['wajib'], true);
            $awal = $buat ? ($kolomWajib ? ['required'] : ['sometimes']) : ['sometimes'];
            if (! $buat && $kolomWajib) {
                $awal[] = 'filled';
            }
            if (isset($c['relasi'][$k])) {
                $a = ['nullable', 'integer', Rule::exists($c['relasi'][$k], 'id')
                    ->where('organization_id', (int) $request->user()->organization_id)
                    ->whereNull('deleted_at')];
            }
            $aturan[$k] = [...$awal, ...$a];
        }

        return Validator::make($dikirim, $aturan)->validate();
    }

    private function simpan(array $c, callable $aksi): Model
    {
        try {
            return DB::transaction($aksi);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['kode' => ['Data ganda: kode itu sudah dipakai (termasuk baris yang pernah dihapus).']]);
        }
    }

    private function catatAlasan(Request $request, Model $baris, string $aksi, ?array $lama, ?array $baru, ?string $alasan): void
    {
        AuditLog::create([
            'organization_id' => (int) $request->user()->organization_id,
            'entity_type' => $baris->getTable(),
            'entity_id' => $baris->getKey(),
            'action' => $aksi,
            'old_data' => $lama,
            'new_data' => $baru === null ? null : array_diff_key($baru, ['organization_id' => 1]),
            'changed_by' => $request->user()->id,
            'note' => 'Studio data: '.$alasan,
        ]);
    }
}
