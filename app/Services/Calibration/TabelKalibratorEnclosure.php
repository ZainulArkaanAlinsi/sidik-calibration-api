<?php

namespace App\Services\Calibration;

use App\Services\Acuan\SumberAcuan;

/**
 * Tabel koreksi, U95, & drift kalibrator suhu untuk kalibrasi ENCLOSURE
 * (Oven/Furnace/Bath/Inkubator/Refrigerator), dibaca dari
 * `database/data/tabel-kalibrator-enclosure.json`.
 *
 * ## Kenapa berkas data, bukan konstanta
 *
 * Sama alasan dengan [TabelKalibratorSuhu]: isinya ratusan angka yang lahir dari
 * SERTIFIKAT kalibrator & sensor standar dan punya tanggal kedaluwarsa. Yang
 * memperbaruinya admin lab lewat berkas, bukan programmer lewat `git`.
 *
 * ## Tiga meter kalibrator, dua bentuk tabel
 *
 * Master enclosure ada DUA workbook. Yang pertama melayani **Constant** &
 * **Yokogawa** (koreksi kalibrator dilihat per tipe sensor & titik suhu). Yang
 * kedua **Recorder** (Graphtech GL840) — koreksinya per KANAL (CH1..CH20),
 * karena tiap kanal recorder punya sertifikat sendiri. Karena itu:
 *
 *   merk                 koreksi/u95 meter dilihat per
 *   constant / yokogawa  [tipe sensor][titik]
 *   recorder             [tipe sensor][kanal][titik]
 *
 * ## Tabel sensor terpisah dari tabel meter
 *
 * Termokopel yang ditaruh di dalam enclosure punya koreksi & U95 sendiri, per
 * NOMOR sensor (TCN3..TCN12 untuk Type N, TCK-01..TCK-16 untuk Type K) dan per
 * titik. Dua workbook punya tabel sensor yang isinya beda (sertifikat sensor
 * beda), jadi dikunci `yoko` (dipakai Constant & Yokogawa) vs `recorder`.
 *
 * ## Pencocokan titik: TERDEKAT, bukan interpolasi
 *
 * Master memakai `INDEX(Index_Kalibrator, MATCH(MIN(ABS(Index_Kalibrator −
 * rata_rata)), …))` — titik tabel yang paling dekat ke rata-rata pembacaan
 * sensor, tanpa interpolasi. `index()` mengembalikan titik tabel itu; koreksi,
 * U95, dst. dibaca di titik tersebut.
 *
 * @see EnclosureCalculator
 * @see docs/pertanyaan-lab-enclosure.md
 */
class TabelKalibratorEnclosure
{
    /** Merk kalibrator yang punya tabel. Kunci huruf kecil. */
    public const MERK = ['constant', 'yokogawa', 'recorder'];

    /** @var array<string, string> */
    public const MERK_TERCETAK = [
        'constant' => 'Constant',
        'yokogawa' => 'Yokogawa',
        'recorder' => 'Temperature Recorder',
    ];

    /**
     * Merk `recorder` memakai tabel koreksi/U95 meter yang dikunci per KANAL,
     * beda bentuk dari Constant/Yokogawa. Dipisah supaya pemanggil nggak perlu
     * hafal kuirk-nya.
     */
    public const MERK_BERKANAL = 'recorder';

    /**
     * Workbook mana yang tabel SENSOR-nya dipakai per merk kalibrator. Constant &
     * Yokogawa satu workbook (`yoko`), Recorder workbook sendiri.
     *
     * @var array<string, string>
     */
    private const WORKBOOK_SENSOR = [
        'constant' => 'yoko',
        'yokogawa' => 'yoko',
        'recorder' => 'recorder',
    ];

    /** Tipe sensor yang dipakai enclosure (lampiran akreditasi + master). */
    public const TIPE_SENSOR = ['Type N', 'Type K'];

    /** Workbook (kelompok tabel sensor + index) untuk merk ini. */
    public function workbook(string $merk): string
    {
        return self::WORKBOOK_SENSOR[$merk] ?? 'yoko';
    }

    /**
     * Titik tabel kalibrator TERDEKAT ke `$rataRata` — "index" master
     * (`M## = MATCH(MIN(ABS(Index_Kalibrator − J##)))`).
     *
     * Balik `null` kalau daftar index untuk workbook itu kosong.
     */
    public function index(string $merk, float $rataRata): ?float
    {
        $daftar = array_map('floatval', self::muat()['index_temps'][$this->workbook($merk)] ?? []);

        return $daftar === [] ? null : $this->titikTerdekat($daftar, $rataRata);
    }

    /**
     * Koreksi kalibrator (STD Meter) di titik `$index`.
     *
     * Untuk `recorder` WAJIB kasih `$kanal` (koreksi per kanal); untuk
     * Constant/Yokogawa `$kanal` diabaikan.
     */
    public function koreksiMeter(string $merk, string $tipeSensor, float $index, ?int $kanal = null): ?float
    {
        return $this->nilaiMeter($merk, 'koreksi', $tipeSensor, $index, $kanal);
    }

    /** U95 sertifikat kalibrator (STD Meter) di titik `$index`. Negatif ditolak. */
    public function u95Meter(string $merk, string $tipeSensor, float $index, ?int $kanal = null): ?float
    {
        $nilai = $this->nilaiMeter($merk, 'u95', $tipeSensor, $index, $kanal);

        return $nilai !== null && $nilai >= 0.0 ? $nilai : null;
    }

    /**
     * Kode edisi data standar yang sedang dibaca (`edisi_standar.kode`), mis. `master-2026-11-12` untuk versi
     * paket acuan dari `tabel-kalibrator-enclosure-2026.json`. `null` = berkas lama tanpa catatan edisi.
     */
    public function edisiStandar(): ?string
    {
        $kode = self::muat()['edisi_standar']['kode'] ?? null;

        return is_string($kode) && $kode !== '' ? $kode : null;
    }

    /** Ketidakpastian drift kalibrator meter untuk tipe sensor ini. */
    public function driftMeter(string $merk, string $tipeSensor): ?float
    {
        $nilai = self::muat()['meter'][$merk]['drift'][$tipeSensor] ?? null;

        return $nilai === null ? null : (float) $nilai;
    }

    /** Koreksi sensor/termokopel nomor `$sensorNo` di titik `$index`. */
    public function koreksiSensor(string $merk, string $tipeSensor, int $sensorNo, float $index): ?float
    {
        return $this->nilaiSensor($merk, 'koreksi', $tipeSensor, $sensorNo, $index);
    }

    /** U95 sensor/termokopel nomor `$sensorNo` di titik `$index`. Negatif ditolak. */
    public function u95Sensor(string $merk, string $tipeSensor, int $sensorNo, float $index): ?float
    {
        $nilai = $this->nilaiSensor($merk, 'u95', $tipeSensor, $sensorNo, $index);

        return $nilai !== null && $nilai >= 0.0 ? $nilai : null;
    }

    /** Ketidakpastian drift sensor/termokopel untuk tipe sensor ini. */
    public function driftSensor(string $merk, string $tipeSensor): ?float
    {
        $wb = $this->workbook($merk);
        $nilai = self::muat()['sensor'][$wb]['drift'][$tipeSensor] ?? null;

        return $nilai === null ? null : (float) $nilai;
    }

    /**
     * Nilai kolom `$kolom` (koreksi/u95) tabel METER, cabang berkanal vs tidak.
     */
    private function nilaiMeter(string $merk, string $kolom, string $tipeSensor, float $index, ?int $kanal): ?float
    {
        $tabel = $this->tabelMeter($merk, $kolom, $tipeSensor, $kanal);

        return $tabel === null ? null : $this->nilaiTitikTerdekat($tabel, $index);
    }

    /** Nilai kolom `$kolom` tabel SENSOR untuk nomor sensor `$sensorNo`. */
    private function nilaiSensor(string $merk, string $kolom, string $tipeSensor, int $sensorNo, float $index): ?float
    {
        $tabel = $this->tabelSensor($merk, $kolom, $tipeSensor, $sensorNo);

        return $tabel === null ? null : $this->nilaiTitikTerdekat($tabel, $index);
    }

    /**
     * Rentang titik (terkecil, terbesar) tabel METER kolom `$kolom` (koreksi/u95),
     * atau `null` bila tabelnya tidak ada (mis. Recorder tanpa kanal). Titik di
     * luar rentang ini tidak punya nilai — lihat [nilaiTitikTerdekat].
     *
     * @return array{0: float, 1: float}|null
     */
    public function rentangMeter(string $merk, string $kolom, string $tipeSensor, ?int $kanal = null): ?array
    {
        return self::rentang($this->tabelMeter($merk, $kolom, $tipeSensor, $kanal));
    }

    /**
     * Rentang titik tabel SENSOR nomor `$sensorNo` kolom `$kolom`, atau `null`
     * bila nomor itu tidak punya tabel.
     *
     * @return array{0: float, 1: float}|null
     */
    public function rentangSensor(string $merk, string $kolom, string $tipeSensor, int $sensorNo): ?array
    {
        return self::rentang($this->tabelSensor($merk, $kolom, $tipeSensor, $sensorNo));
    }

    /**
     * Apakah tabel METER kolom `$kolom` punya baris berisi TEPAT di titik
     * `$index`? `null` bila tabelnya tidak ada.
     *
     * Master membaca tabel ini dengan `VLOOKUP(index, …, 0)` (cocok persis):
     * index yang ada di `Index_Kalibrator` tetapi tidak punya baris di tabel
     * memberi `#N/A` → `IFNA(…,"")` → sel kosong, sementara [nilaiTitikTerdekat]
     * memakai baris terdekat. Temuan E26-1 (3 Des 2026): index Recorder 10 °C.
     */
    public function adaBarisMeter(string $merk, string $kolom, string $tipeSensor, float $index, ?int $kanal = null): ?bool
    {
        return self::adaBaris($this->tabelMeter($merk, $kolom, $tipeSensor, $kanal), $index);
    }

    /** Sama dengan [adaBarisMeter] untuk tabel SENSOR nomor `$sensorNo`. */
    public function adaBarisSensor(string $merk, string $kolom, string $tipeSensor, int $sensorNo, float $index): ?bool
    {
        return self::adaBaris($this->tabelSensor($merk, $kolom, $tipeSensor, $sensorNo), $index);
    }

    /** @param  array<string, float|null>|null  $peta */
    private static function adaBaris(?array $peta, float $index): ?bool
    {
        if ($peta === null) {
            return null;
        }

        foreach ($peta as $t => $v) {
            if ($v !== null && (float) $t === $index) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, float|null>|null */
    private function tabelMeter(string $merk, string $kolom, string $tipeSensor, ?int $kanal): ?array
    {
        $tabel = self::muat()['meter'][$merk][$kolom][$tipeSensor] ?? null;

        if (! is_array($tabel)) {
            return null;
        }

        if ($merk === self::MERK_BERKANAL) {
            if ($kanal === null) {
                return null;
            }

            $tabel = $tabel[(string) $kanal] ?? null;

            if (! is_array($tabel)) {
                return null;
            }
        }

        return $tabel;
    }

    /** @return array<string, float|null>|null */
    private function tabelSensor(string $merk, string $kolom, string $tipeSensor, int $sensorNo): ?array
    {
        $tabel = self::muat()['sensor'][$this->workbook($merk)][$kolom][$tipeSensor][(string) $sensorNo] ?? null;

        return is_array($tabel) ? $tabel : null;
    }

    /**
     * @param  array<string, float|null>|null  $peta
     * @return array{0: float, 1: float}|null
     */
    private static function rentang(?array $peta): ?array
    {
        $titik = [];

        foreach ($peta ?? [] as $t => $v) {
            if ($v !== null) {
                $titik[] = (float) $t;
            }
        }

        return $titik === [] ? null : [min($titik), max($titik)];
    }

    /**
     * Nilai di titik TERDEKAT dalam peta `titik(string) => nilai`.
     *
     * @param  array<string, float|null>  $peta
     */
    private function nilaiTitikTerdekat(array $peta, float $target): ?float
    {
        // Kunci ASLI disimpan berdampingan dengan nilai float-nya, bukan disusun
        // ulang dari float-nya sesudah pemenangnya ketemu.
        //
        // Susun ulang itu mengandaikan tiap kunci JSON berbentuk kanonis: `"100"`,
        // bukan `"100.0"` atau `" 100"`. Satu kunci non-kanonis — hasil regenerasi
        // tabel dari berkas master, atau suntingan tangan — bikin
        // `$peta[kunci($menang)]` nggak ketemu, dan `(float) null` itu **0,0**:
        // koreksi nol yang kelihatan sah, persis kasus yang paling ingin dicegah
        // di seluruh modul ini. Dengan indeks berdampingan, kunci apa pun aman.
        $titik = [];
        $nilai = [];

        foreach ($peta as $t => $v) {
            if ($v !== null) {
                $titik[] = (float) $t;
                $nilai[] = (float) $v;
            }
        }

        if ($titik === []) {
            return null;
        }

        // Di LUAR rentang tabel tidak ada nilai. Dulu titik tepi terdekat yang
        // dipakai diam-diam (Type K 600 °C membaca baris 500/400 °C, sensor
        // Recorder -20 °C membaca baris 0 °C) — padahal sertifikat sensornya
        // tidak pernah menyatakan apa pun di suhu itu. `null` di sini dibaca
        // pemanggil sebagai set point yang tidak boleh terbit. Di DALAM
        // rentang tidak ada yang berubah: titik terdekat tetap dipakai.
        if ($target < min($titik) || $target > max($titik)) {
            return null;
        }

        $menang = $this->titikTerdekat($titik, $target);
        $posisi = array_search($menang, $titik, true);

        return $posisi === false ? null : $nilai[$posisi];
    }

    /**
     * Titik tabel terdekat ke `$target`. Pada seri (jarak sama) yang menang titik
     * yang LEBIH RENDAH — beda dari TITS.
     *
     * Master enclosure memakai `INDEX(…, MATCH(MIN(ABS(Index − rata)), …, 0))`.
     * `MATCH(…, 0)` mengembalikan yang PERTAMA ketemu, dan `Index_Kalibrator`
     * urut menaik (…, 50, 100, …), jadi titik 75 yang tepat di tengah 50 & 100
     * mengambil 50 (yang di atas dalam daftar). Ketahuan di sesi Yokogawa SP3
     * (75 °C): koreksinya beda 0,0575 °C antara index 50 dan 100.
     *
     * @param  list<float>  $titik
     */
    private function titikTerdekat(array $titik, float $target): float
    {
        $menang = null;

        foreach ($titik as $t) {
            $jarak = abs($t - $target);

            if ($menang === null
                || $jarak < $menang['jarak']
                || ($jarak === $menang['jarak'] && $t < $menang['titik'])) {
                $menang = ['jarak' => $jarak, 'titik' => $t];
            }
        }

        return $menang['titik'];
    }

    /**
     * Isi berkas data, dibaca sekali per proses (konstanta lab, bukan status).
     *
     * @return array<string, mixed>
     */
    private static function muat(): array
    {
        $path = database_path('data/tabel-kalibrator-enclosure.json');

        if (! is_file($path)) {
            throw new \RuntimeException(
                "Tabel kalibrator enclosure nggak ketemu di {$path} — tanpa itu koreksi & U95 standar "
                .'nggak bisa dibaca dan sesi enclosure nggak boleh dihitung.',
            );
        }

        // Paket `enclosure`: cache di SumberAcuan, dikunci (versi, sha256) —
        // bukan statis di kelas ini.
        $isi = app(SumberAcuan::class)->isi('enclosure', $path);

        if (! is_array($isi) || ! isset($isi['meter'], $isi['sensor'])) {
            throw new \RuntimeException("Tabel kalibrator enclosure di {$path} rusak — kunci `meter`/`sensor` nggak ada.");
        }

        return $isi;
    }

    /** Dipakai test yang menukar berkas tabelnya. */
    public static function lupakan(): void
    {
        SumberAcuan::lupakanCache();
    }
}
