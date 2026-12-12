<?php

namespace App\Support;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Snapshot CMC jalur KEMAMPUAN (`calibration_capabilities`) yang dipakai hitungan satu sesi.
 *
 * Jalur acuan berversi (sesi distempel `paket_acuan_versi_id`); baris kemampuan sunting-langsung dari Studio dan
 * tidak berversi, jadi hitung ulang sesi LAMA membaca CMC sekarang dan bisa menggeser angka yang sudah terbit
 * (aturan pemilik: sesi & sertifikat lama tidak boleh berubah). Cara kerja, tanpa menyentuh puluhan titik baca:
 *
 *  - [rekam]: selama hitungan jalan, tiap baris `CalibrationCapability` yang di-hydrate dicatat (atribut mentah).
 *    Hasilnya ditulis ke `calibration_sessions.cmc_snapshot` oleh jalur simpan (`simpan`).
 *  - [putar]: hitung ulang sesi yang punya snapshot; tiap baris yang di-hydrate DITIMPA atributnya dengan isi
 *    snapshot. Baris yang dibaca tetapi tidak ada di snapshot (baris baru / berubah rentang) = `utuh` false;
 *    pemanggil yang menulis (hitung ulang) wajib berhenti, tidak menulis angka campuran.
 *
 * Sesi tanpa snapshot (sebelum kolomnya ada) TIDAK dikarang dari CMC hari ini: snapshot null = "tanpa snapshot".
 */
final class SnapshotCmc
{
    public const VERSI = 1;

    /** @var array<int, array<string, mixed>>|null id => atribut mentah, selama [rekam] */
    private static ?array $rekaman = null;

    /** @var array<int, array<string, mixed>>|null id => atribut snapshot, selama [putar] */
    private static ?array $putar = null;

    /** @var array<int, true> */
    private static array $terbaca = [];

    /** Dipanggil event `retrieved` model kemampuan. */
    public static function saatDibaca(CalibrationCapability $k): void
    {
        $id = (int) $k->getKey();

        if (self::$rekaman !== null) {
            self::$rekaman[$id] = Arr::except($k->getAttributes(), ['created_at', 'updated_at', 'deleted_at']);
        }

        if (self::$putar !== null) {
            self::$terbaca[$id] = true;

            if (isset(self::$putar[$id])) {
                $k->setRawAttributes([...$k->getAttributes(), ...self::$putar[$id]], true);
            }
        }
    }

    /** Ada lingkup rekam/putar yang berjalan (cache baca kemampuan per-instance tidak boleh dipakai). */
    public static function aktif(): bool
    {
        return self::$rekaman !== null || self::$putar !== null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $hitung
     * @return array{hasil: T, snapshot: ?array<string, mixed>}
     */
    public static function rekam(callable $hitung): array
    {
        $lama = self::$rekaman;
        self::$rekaman = [];

        try {
            $hasil = $hitung();
            $baris = self::$rekaman;
        } finally {
            self::$rekaman = $lama;
        }

        return [
            'hasil' => $hasil,
            'snapshot' => $baris === [] ? null : [
                'versi' => self::VERSI,
                'direkam_pada' => now()->toIso8601String(),
                'baris' => array_values(array_map(
                    static fn (int $id, array $a): array => [...$a, 'id' => $id],
                    array_keys($baris),
                    $baris,
                )),
            ],
        ];
    }

    /**
     * Jalankan `$hitung` dengan baris kemampuan dari `$snapshot`. `$snapshot` null/kosong = tanpa lingkup
     * (`utuh` = null, hitungan memakai CMC sekarang).
     *
     * @template T
     *
     * @param  array<string, mixed>|null  $snapshot
     * @param  callable(): T  $hitung
     * @return array{hasil: T, utuh: ?bool, tidak_ada_di_snapshot: list<int>}
     */
    public static function putar(?array $snapshot, callable $hitung): array
    {
        $peta = [];

        foreach ((array) ($snapshot['baris'] ?? []) as $baris) {
            if (is_array($baris) && isset($baris['id'])) {
                $peta[(int) $baris['id']] = $baris;
            }
        }

        if ($peta === []) {
            return ['hasil' => $hitung(), 'utuh' => null, 'tidak_ada_di_snapshot' => []];
        }

        $lamaPutar = self::$putar;
        $lamaTerbaca = self::$terbaca;
        self::$putar = $peta;
        self::$terbaca = [];

        try {
            $hasil = $hitung();
            $luar = array_values(array_diff(array_keys(self::$terbaca), array_keys($peta)));
        } finally {
            self::$putar = $lamaPutar;
            self::$terbaca = $lamaTerbaca;
        }

        return ['hasil' => $hasil, 'utuh' => $luar === [], 'tidak_ada_di_snapshot' => $luar];
    }

    /**
     * Tulis snapshot ke sesi. Lewat query langsung: ini metadata server, bukan perubahan data sesi yang perlu
     * jejak audit per simpan (angka hasilnya sendiri sudah dijejak). Snapshot null (hitungan tidak membaca
     * kemampuan sama sekali) mengosongkan snapshot lama yang kini tidak berlaku.
     *
     * @param  array<string, mixed>|null  $snapshot
     */
    public static function simpan(CalibrationSession $sesi, ?array $snapshot): void
    {
        if (! $sesi->exists || ($snapshot === null && $sesi->cmc_snapshot === null)) {
            return;
        }

        DB::table('calibration_sessions')->where('id', $sesi->getKey())
            ->update(['cmc_snapshot' => $snapshot === null ? null : json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        $sesi->setAttribute('cmc_snapshot', $snapshot);
        $sesi->syncOriginalAttribute('cmc_snapshot');
    }
}
