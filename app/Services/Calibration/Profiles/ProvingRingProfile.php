<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\GayaCalculator;
use App\Services\Calibration\TabelStandarGaya;
use App\Support\GayaMentah as M;
use App\Support\TataLetakSertifikat;
use Illuminate\Support\Carbon;

/**
 * Proving Ring — alat gaya ketiga, dan yang paling TIDAK sebangun dua lainnya.
 *
 * ## Empat hal yang membuatnya tidak bisa menumpang rantai UTM & Load Cell
 *
 * 1. **Yang dibaca bukan gaya.** Cincin bajanya melendut dan lendutannya
 *    dibaca sebagai jumlah DIVISI pada dial (`237`, `726`, …), bukan kgf atau
 *    kN. Jadi tidak ada konversi satuan sama sekali di sisi alat.
 *
 * 2. **Keluarannya FAKTOR, bukan koreksi.** Yang dicetak sertifikat
 *    `Calibration Factor = Z / J` — berapa kN per satu divisi. `Standar −
 *    UUT` tidak punya arti di sini: dua besaran yang berbeda, dan
 *    mengurangkannya menghasilkan angka yang kelihatan wajar tanpa punya
 *    makna apa pun.
 *
 * 3. **Enam pembacaan, bukan dua belas.** UP 3× lalu DOWN 3×, karena baja
 *    punya histeresis — bacaan saat beban NAIK berbeda dari saat TURUN. Tidak
 *    ada empat posisi; yang diuji bukan kesejajaran piringan.
 *
 * 4. **Koreksi suhunya faktor RUANGAN, bukan koreksi termal kalibrator.**
 *    `G52 = 1 + 0,00027 × (23 − suhu ruangan)`, acuannya 23 °C dipatok di
 *    rumus, dan dipakai DUA kali: pada pembacaan alat (`J`) dan pada nilai
 *    standar (`Y`).
 *
 *    Koreksi termal terhadap suhu sertifikat kalibrator — yang menggigit di
 *    UTM — di sini ADA di rumusnya tapi tidak pernah bekerja: lembar Proving
 *    Ring tidak punya field "actual temperature of standard" yang dipunyai
 *    lembar UTM, jadi pengurangnya nol dan `Z` sama persis dengan `Y` di
 *    kesembilan barisnya. Itu mengoreksi dugaan G6 soal "koreksi suhu ganda":
 *    ganda di rumus, tunggal pada hasilnya.
 *
 * ## Yang direplikasi walau ganjil, dan yang TIDAK
 *
 * **Direplikasi:** budget cuma menjumlahkan ENAM dari delapan komponennya —
 * zero error dan misalignment dihitung tapi tidak masuk. Terbukti dari angka,
 * bukan ditafsir: jumlah master cocok NOL BEDA dengan jumlah enam komponen
 * pertama, dan selisih terhadap delapan komponen persis suku misalignment.
 * Itu G8; keduanya tetap disimpan di jejak audit supaya kontribusinya yang
 * hilang kebaca tanpa membuka kode.
 *
 * **TIDAK direplikasi:** `IFERROR(…,"")` yang membuat sel kosong dibaca nol.
 * Master mencari koreksi standar lewat `VLOOKUP` yang gagal di setiap baris,
 * lalu menelannya jadi string kosong yang ikut dijumlahkan sebagai nol
 * (`Y = (B + W) × G52`). AGENTS.md §Aturan yang Lahir dari Kesalahan Nyata
 * melarang meniru pola itu.
 *
 * Yang perlu diketahui, dan ini mengoreksi dugaan awal: dengan standar yang
 * disebut workbook — **Load Cell 3000 kN** — pencarian yang BENAR pun
 * memulangkan nol, karena satu-satunya baris tabel di bawah 300 kN adalah
 * baris nol. Jadi angkanya kebetulan sama; yang berbeda cuma sekarang
 * keadaannya KEBACA. Titik 0,29 kN yang mengambil koreksi dari baris 0 kN
 * sementara baris berikutnya 300 kN akan menerbitkan temuan, bukan diam.
 *
 * Masalah sebenarnya bukan `ISERROR`-nya, melainkan alat 500 kgf (4,905 kN)
 * yang dikalibrasi dengan standar 3000 kN — titik terkalibrasi terendahnya 61×
 * kapasitas alat. Itu G11 & G14, dan lab yang memutuskan.
 */
class ProvingRingProfile extends GayaProfile
{
    /** Isian Force Type induknya — tidak tercetak di kertas 0521. */
    private const KODE_TIPE_BEBAN = 'spesifikasi_alat.gaya.tipe_beban';

    public const KODE = 'proving_ring';

    /**
     * Saklar pita CMC (TM-4 / G14), `database/data/parameter-keputusan-metode.json`.
     * Bawaan `master` sejak 4 Des 2026 (keputusan pemilik, lepas tahan):
     *
     *  - `master`: lantai CMC dipilih dari STANDAR seperti
     *    `PERHITUNGAN U95%!AC22 =IF(Z3="Load Cell 5 kN",DATABASE!S6,DATABASE!S5)`:
     *    standar 5 kN = pita terkecil lampiran (S6, 0-500 kgf), standar lain = pita
     *    terbesar (S5, 10-88 kN). Budget tidak berubah.
     *  - `lampiran`: pita yang batas atasnya terdekat ke kapasitas ALAT
     *    ([GayaProfile::cmcKn], perilaku kode sampai 4 Des 2026).
     *  - `beban_alat`: komponen Daya Baca Standar relatif ke kapasitas ALAT, bukan ke
     *    kapasitas standar (`N11 = ((K6/Z4)*100)/2` dengan Z4 diganti K4), lantai CMC
     *    seperti `lampiran`. Usulan konfirmasi ahli (PARITAS-PR328).
     */
    public const PARAMETER_PITA_CMC = 'proving_ring.pita_cmc';

    /**
     * Hasil tersimpan basi (temuan 1 TINJAU-PR329): baris yang dihitung dengan pita CMC selain pilihan yang berlaku
     * sekarang ditahan sampai sesi dihitung ulang. Baris sebelum 4 Des 2026 tidak punya `gaya_budget.pita_cmc` dan
     * selalu memakai pita lampiran (perilaku kode lama), jadi dibaca `lampiran`.
     */
    public function penahanTerbit(CalibrationSession $sesi): array
    {
        return [
            ...parent::penahanTerbit($sesi),
            ...$this->butirHasilBasiSaklar(
                $sesi,
                self::PARAMETER_PITA_CMC,
                static function (array $jejak): ?string {
                    $budget = $jejak['gaya_budget'] ?? null;

                    return is_array($budget) ? (string) ($budget['pita_cmc'] ?? 'lampiran') : null;
                },
            ),
        ];
    }

    /** Sama dengan dua alat gaya lain: tiga load cell standar lab. */
    public const STANDARD_TERCETAK = UtmProfile::STANDARD_TERCETAK;

    public const THERMOHYGRO_TERCETAK = UtmProfile::THERMOHYGRO_TERCETAK;

    public function kode(): string
    {
        return self::KODE;
    }

    /** Sama persis dengan baris lampiran akreditasi LK-285-IDN. */
    public function namaAlatKemampuan(): string
    {
        return 'Proving Ring';
    }

    /** @return array<int, string> */
    public function aliasNama(): array
    {
        return [
            'Cincin Uji',
            'Proving Ring Analog',
            'Load Ring',
        ];
    }

    public function kodeFormula(): string
    {
        return 'GAYA-PROVING-RING';
    }

    public function sumberDrift(): string
    {
        return 'proving_ring';
    }

    /**
     * Enam: UP 3× + DOWN 3×.
     *
     * Bukan kelengkapan administratif — divisor pengulangan di budget-nya akar
     * 6, dan master membuktikannya: RSD terbesar 0,23062625 dibagi akar 6
     * memberi 0,09415277 persis seperti yang tercatat.
     */
    public function jumlahBacaanWajib(): int
    {
        return M::REPLIKAT * 2;
    }

    /** Beban naik lalu turun — lihat [GayaProfile::peranBacaan]. */
    public function peranBacaan(): array
    {
        return [M::PERAN_UP, M::PERAN_DOWN];
    }

    /**
     * Sertifikat mencetak `Z` — sesudah KEDUA koreksi suhu.
     *
     * Kolom `Standard Value` master mengambil `Z` di semua baris kecuali baris
     * data PERTAMA, yang memakai `Y`. Di titik nol keduanya nol, jadi tidak ada
     * percabangan untuknya; lihat G12.
     */
    public function pakaiKoreksiTermalDiSertifikat(): bool
    {
        return true;
    }

    /**
     * Dari kolom `Calibration Method` sertifikat masternya.
     *
     * Nomor IK-nya SAMA dengan Load Cell (`0514`) — dua alat berbagi satu
     * instruksi kerja, dan itu masuk akal karena keduanya transduser gaya.
     * Revisinya yang beda: workbook menyebut Rev.5, sementara lembar kerja
     * Load Cell yang ada kertasnya menyebut Rev.3. Lembar kerja Proving Ring
     * sendiri BELUM ketemu, jadi yang dipakai satu-satunya sumber yang ada.
     */
    public function kodeMetodeIk(): string
    {
        return 'SIDIK-IK-CAL-0514_Rev.5';
    }

    /**
     * Nomor formulir dari kertasnya sendiri, bukan tebakan dari deret.
     *
     * Sampai 9 Okt 2026 ini `null`: sapuan `SIDIK-FM-` di workbook master
     * `Gaya_Proving_Ring/` memang memulangkan NOL. Buktinya datang dari sumber
     * kedua — `worksheet_alat_calibration/SIDIK-FM-CAL-0521_Rev.3 - LEMBAR
     * KERJA PROFING RING.pdf`, kaki halamannya `Rev: 3` / `SIDIK-FM-CAL-0521`
     * (pola yang sama dengan UTM 0519 & Load Cell 0520).
     */
    protected function kodeDokumen(): ?string
    {
        return 'SIDIK-FM-CAL-0521_Rev.3';
    }

    /** Judul kertas 0521 (salah ketik "Profing" tidak disalin). */
    protected function judulLembar(): string
    {
        return 'Calibration Worksheet - Proving Ring';
    }

    protected function sumberMaster(): string
    {
        return 'Master Olah Data Gaya — Proving Ring (.xlsm, PERHITUNGAN FC & PERHITUNGAN U95%)';
    }

    protected function catatanPengisian(): string
    {
        return 'Tiap titik beban diisi ENAM kali: UP tiga kali lalu DOWN tiga kali. Arahnya bukan '
            .'pengulangan biasa — cincin baja punya histeresis, jadi bacaan saat beban NAIK memang '
            .'berbeda dari saat TURUN, dan perbedaannya itu yang diukur. Pembacaan diisi dalam '
            .'DIVISI dial, bukan kgf. Preload dan empat pengukuran misalignment diisi sekali per sesi.';
    }

    /** Master mencetak `Calibration Factor`, bukan `Correction`. */
    public function judulKolomKoreksi(): string
    {
        return 'Calibration Factor';
    }

    /** Sebarannya RSD (dibagi rata-rata pembacaan), bukan RRPE (dibagi beban). */
    public function judulKolomSebaran(): ?string
    {
        return 'Repeatability';
    }

    public function judulKolomUut(): string
    {
        return 'Unit Under Test (1 Div)';
    }

    /**
     * Kolom UUT jumlah DIVISI dial — bukan gaya.
     *
     * Ikut dibagi faktor kgf, `237,49` divisi tercetak `24.209` dan berlabel
     * kgf. Angka yang tidak berarti apa-apa, di kolom yang kelihatan wajar.
     */
    public function uutIkutSatuanAlat(): bool
    {
        return false;
    }

    /**
     * Dua desimal untuk kolom gaya.
     *
     * Dial 25 mm beresolusi 0,002 mm berarti 12.500 divisi untuk 500 kgf —
     * satu divisi ≈ 0,04 kgf. Dua desimal memuat itu; tiga mengaku ketelitian
     * yang dialnya tidak punya.
     */
    public function desimalSertifikat(): ?int
    {
        return 2;
    }

    public function desimalU95(): ?int
    {
        return 2;
    }

    public function desimalFaktorCakupan(): ?int
    {
        return 0;
    }

    /**
     * LIMA desimal untuk kolom faktor kalibrasi, bukan dua.
     *
     * Faktornya berorde 0,126 kgf/Div. Di dua desimal yang dipakai kolom gaya
     * di sebelahnya dia jadi `0,13` — kehilangan tiga angka penting, dan
     * faktor kalibrasi justru satu-satunya angka yang dipakai pelanggan untuk
     * mengubah bacaan dialnya jadi gaya.
     */
    public function desimalKolomKoreksi(): ?int
    {
        return 5;
    }

    /**
     * Kolom `Standard Value` dari `titik_ukur`, BUKAN `rata_rata + koreksi`.
     *
     * Induk ([GayaProfile::nilaiStandarDariKoreksi]) benar untuk UTM & Load
     * Cell, tapi di sini `rata_rata` = pembacaan dial dalam DIVISI dan
     * `koreksi` = faktor kN/Div — jumlahnya tidak bermakna dan tercetak
     * `24209,46` untuk titik 30 kgf. `titik_ukur` Proving Ring sudah
     * menyimpan Z (kN, [hitungPerGrup]); dibagi faktor satuan seperti master
     * `162!E23` = `'PERHITUNGAN FC'!Z31 / DATABASE!S23` = 29,99919.
     */
    public function nilaiStandarDariKoreksi(): bool
    {
        return false;
    }

    // ---- Bentuk lembar SERTIFIKAT (K-50-15) --------------------------------

    /**
     * Kolom & baris satuan master `162!E20:V21`: `Standard Value` (`kgf`) ·
     * `Unit Under Test` (`(1 Division x 0.002 mm)`, `L21`) · `Calibration
     * Factor` (`kgf / Div`, `S21:T21`) · `Repeatability` (`%`).
     *
     * `L21` di master teks ketikan (`INPUT DATA!J16`); di sini disusun dari
     * resolusi dial sesi supaya dial 0,01 mm tidak tercetak "x 0.002 mm".
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        $satuan = M::blokSesi($sesi->spesifikasi_alat)['satuan'] ?? null;
        $resolusi = $this->angkaDial($sesi, 'resolusi_dial_mm');

        return [
            ...parent::tataLetakSertifikat($sesi),
            'kolom_hasil' => [
                ['kolom' => 'standar'],
                [
                    'kolom' => 'uut',
                    'judul' => 'Unit Under Test',
                    'satuan' => $resolusi === null ? '(1 Division)' : '(1 Division x '.$resolusi.' mm)',
                ],
                ['kolom' => 'koreksi', 'satuan' => $satuan === null ? '' : $satuan.' / Div'],
                ['kolom' => 'sebaran'],
            ],
        ];
    }

    /**
     * Format sel master `162` (K-50-15): Standard Value `0.00` (`E23:E31`),
     * UUT `0` (`L23:L31`, divisi), Calibration Factor `0.0` (`Q23:Q31`),
     * Repeatability `0.0` (`V23:V31`), U95 `0.0` (`P38`), `k` `0` (`U39`).
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        return ['standar' => '0.00', 'uut' => '0', 'koreksi' => '0.0', 'sebaran' => '0.0', 'u95' => '0.0', 'k' => '0'];
    }

    /** Lembar `162` tidak punya baris `Type of Force`. */
    protected function cetakTipeGayaSertifikat(): bool
    {
        return false;
    }

    /** `162!E42` "Units used:" (huruf kecil, beda dari UTM & Load Cell). */
    protected function judulSatuanSertifikat(): string
    {
        return 'Units used:';
    }

    /**
     * Urutan master `162`: `Dial Spesification` di bawah kepala (`B14:X16`),
     * lalu sesudah kalimat `k`: `Mean of Calibration Factor` (`E40:N40`) dan
     * `Units used:` (`E42:I44`).
     *
     * Dial Spesification: `Serial Number` = seri alat (`INPUT DATA!K13` =
     * `E13`), `Range & Res.` dari kapasitas & resolusi dial sesi. Merk & Type
     * dial belum punya kotak isian (ditunda W2/W3), jadi tercetak `-` seperti
     * sel master yang tidak diisi (`162!J15`) — bukan tebakan.
     *
     * Mean of Calibration Factor = `AVERAGE(Q23:U37)` master: rata-rata faktor
     * kalibrasi TERCETAK (titik nol `-` dan baris kosong tidak ikut), dari
     * `koreksi` tersimpan yang sama dengan kolom tabel, dalam satuan cetak
     * yang sama ([cetakDalamSatuanAlat]). Format `0.00` (`L40`).
     *
     * @return list<array<string, mixed>>
     */
    public function catatanSertifikat(CalibrationSession $sesi): array
    {
        $blok = M::blokSesi($sesi->spesifikasi_alat);
        $satuan = $blok['satuan'] ?? null;
        $kapasitas = $this->angkaDial($sesi, 'kapasitas_dial_mm');
        $resolusi = $this->angkaDial($sesi, 'resolusi_dial_mm');
        $seri = $sesi->alat_serial_number ?: $sesi->equipment?->serial_number;

        $rentang = $kapasitas === null && $resolusi === null
            ? '-'
            : ($kapasitas ?? '-').' mm / '.($resolusi ?? '-').' mm';

        $dial = [
            'posisi' => TataLetakSertifikat::POSISI_SESUDAH_KEPALA,
            'judul' => 'Dial Spesification :',
            'tabel' => [
                ['Manufacture', ':', '-', 'Serial Number', ':', filled($seri) ? (string) $seri : '-'],
                ['Type', ':', '-', 'Range & Res.', ':', $rentang],
            ],
        ];

        $rataFaktor = $this->rataFaktorTercetak($sesi);
        $rata = $rataFaktor === null || $satuan === null ? [] : [[
            'posisi' => TataLetakSertifikat::POSISI_BAWAH_HASIL,
            'baris' => ['Mean of Calibration Factor = '.TataLetakSertifikat::formatAngka($rataFaktor, '0.00').' '.$satuan.' / Div'],
        ]];

        // Induk: tanpa Type of Force & legenda RRPE (lihat dua hook di atas),
        // jadi isinya tinggal blok `Units used:` — dicetak SESUDAH Mean.
        return [$dial, ...$rata, ...parent::catatanSertifikat($sesi)];
    }

    /**
     * Rata-rata faktor kalibrasi yang TERCETAK, satuan cetak; `null` kalau
     * tidak ada satu pun.
     */
    private function rataFaktorTercetak(CalibrationSession $sesi): ?float
    {
        $cetak = $this->cetakDalamSatuanAlat($sesi);

        if ($cetak === null) {
            return null;
        }

        $faktor = [];

        foreach ($sesi->uncertaintyCalculations as $t) {
            $rantai = is_array($t->type_b_components) ? ($t->type_b_components['gaya_rantai'] ?? null) : null;

            // Titik nol: faktor tidak terdefinisi, master mencetak `-` dan
            // AVERAGE melewatinya. Sama dengan `koreksi_kosong` snapshot.
            if (is_array($rantai) && array_key_exists('CF_faktor_kn_per_divisi', $rantai) && $rantai['CF_faktor_kn_per_divisi'] === null) {
                continue;
            }

            $nilai = ($cetak['ubah'])((float) $t->koreksi, (int) $t->titik_ke);

            if ($nilai !== null) {
                $faktor[] = $this->tandaKoreksiSertifikat() * $nilai;
            }
        }

        return $faktor === [] ? null : array_sum($faktor) / count($faktor);
    }

    /** Angka dial dari blok sesi, ditulis seperti diisi (`General`); `null` kalau kosong. */
    private function angkaDial(CalibrationSession $sesi, string $kunci): ?string
    {
        $nilai = $sesi->spesifikasi_alat[M::KUNCI_SESI][$kunci] ?? null;

        return is_numeric($nilai) && (float) $nilai > 0.0
            ? TataLetakSertifikat::formatAngka((float) $nilai, 'General')
            : null;
    }

    /** Sama dengan dua alat gaya lain — lihat docblock `UtmProfile`. */
    public function bentukPindaiFoto(): array
    {
        return [
            'kolom_suhu' => false,
            'standar_di_baris' => false,
            'didukung' => false,
            'lokal' => true,
        ];
    }

    /**
     * Identitas alat + SPESIFIKASI DIAL.
     *
     * Dua kotak terakhir tidak ada di alat gaya lain, dan bukan kelengkapan
     * administratif: komponen `daya baca alat` di budget lahir dari
     * `resolusi_dial / kapasitas_dial`, bukan dari resolusi gaya. Kosong,
     * komponen itu jadi nol dan U95 yang tercetak lebih kecil dari yang
     * seharusnya.
     *
     * `resolusi_uut` induknya TIDAK dipakai Proving Ring — yang dibaca dial,
     * bukan gaya — jadi kotaknya diganti, bukan ditambahi.
     *
     * @return array<string, mixed>
     */
    protected function bagianIdentitasAlat(): array
    {
        $bagian = parent::bagianIdentitasAlat();

        // `tipe_beban` ikut disaring dari sini: kertas 0521 tidak punya baris
        // Force Type. Kotaknya tidak hilang — pindah ke blok "Di luar kertas"
        // ([bagianMisalignment]) dengan kode yang sama.
        $bagian['field'] = array_values(array_filter(
            $bagian['field'],
            static fn (array $f): bool => ! in_array($f['kode'] ?? null, [
                'spesifikasi_alat.gaya.resolusi_uut',
                self::KODE_TIPE_BEBAN,
            ], true),
        ));

        // Blok "Spec of Dial Indicator" kertas 0521. Merk/Type/No. Seri/Divisi
        // dial belum punya kotak (kunci data baru — ditunda W2/W3).
        $bagian['field'][] = $this->field(
            'spesifikasi_alat.gaya.kapasitas_dial_mm',
            'Spec of Dial Indicator — Range Dial (mm)',
            'angka',
        );
        $bagian['field'][] = $this->field(
            'spesifikasi_alat.gaya.resolusi_dial_mm',
            'Spec of Dial Indicator — Resolusi Dial (mm)',
            'angka',
        );

        return $bagian;
    }

    /**
     * Blok "Di luar kertas" induknya, ditambah Force Type — kertas 0521 tidak
     * mencetak baris itu, tapi kotaknya tetap ada (kode tidak berubah).
     *
     * @return array<string, mixed>
     */
    protected function bagianMisalignment(): array
    {
        $bagian = parent::bagianMisalignment();
        $tipeBeban = collect(parent::bagianIdentitasAlat()['field'])->firstWhere('kode', self::KODE_TIPE_BEBAN);

        if ($tipeBeban !== null) {
            array_unshift($bagian['field'], [...$tipeBeban, 'di_luar_kertas' => true]);
        }

        return $bagian;
    }

    /**
     * DUA tabel, bukan empat: UP lalu DOWN.
     *
     * Arahnya bukan label kosmetik. Cincin baja punya histeresis — bacaan saat
     * beban NAIK berbeda dari saat TURUN pada beban yang sama — dan itulah yang
     * diukur. Digabung jadi satu tabel enam kolom, arah tiap bacaan hilang dari
     * baris mentahnya, dan lembar yang dibuka ulang tidak tahu angka mana milik
     * kotak mana.
     *
     * `offset_kunci` beda per tabel supaya HP tidak berbagi kotak isian, sama
     * pola dengan empat tabel posisi di induknya.
     *
     * @return array<string, mixed>
     */
    protected function bagianMeasurement(): array
    {
        $baris = static fn (): array => array_map(
            static fn (int $n): array => [
                'nomor' => $n,
                // `null` membuka kotak Nominal untuk diketik: titik bebannya
                // ditentukan teknisi sesuai kapasitas cincin.
                'titik_ukur' => null,
                'label' => 'Titik '.$n,
            ],
            // Kertas 0521 mencetak 15 baris kosong di Data Result.
            range(1, 15),
        );

        $tabel = static fn (string $peran, int $offset, string $judul): array => [
            'tahap' => 'sesudah_adjustment',
            'grup' => $peran,
            'offset_kunci' => $offset,
            'judul' => $judul,
            // Kepala kertas 0521: "Standard ( )" di kiri, "UUT Reading ( )"
            // berjajar. Kertasnya SATU tabel bernomor 1–6; lembar ini masih
            // dua tabel UP/DOWN × 3 — penyatuannya ditunda (W2/W3).
            'judul_nilai' => 'Standard',
            'judul_pengulangan' => 'Replikat ke',
            'titik_bisa_diubah' => false,
            'simpan_ke' => 'measurements[].'.$peran,
            'baris' => $baris(),
            'kolom' => [
                // DIVISI, bukan gaya. Label yang menyebut satuan gaya di sini
                // membuat teknisi mengetik kgf ke kotak yang dihitung sebagai
                // divisi — dan angkanya tetap masuk akal sampai sertifikatnya
                // terbit.
                ['kode' => 'pembacaan', 'label' => 'UUT Reading (Div)', 'tipe' => 'angka'],
            ],
            'pengulangan' => range(1, M::REPLIKAT),
        ];

        return [
            'kode' => 'hasil',
            'halaman' => 2,
            'judul' => 'Data Result',
            // Tampilan saja: satu kartu per titik beban, UP & DOWN berdampingan
            // di layar lebar — lihat `GayaProfile` (6 Okt 2026).
            'tampilan' => 'kartu_per_set_point',
            'kartu_sejajar' => true,
            'nominal_berbintang' => false,
            'field' => [],
            'tabel' => [
                $tabel(M::PERAN_UP, 1000, 'a. Beban NAIK (UP)'),
                $tabel(M::PERAN_DOWN, 2000, 'b. Beban TURUN (DOWN)'),
            ],
        ];
    }

    /**
     * Rantai Proving Ring, dari enam bacaan divisi sampai faktor kalibrasi.
     *
     * Ditulis penuh, bukan memanggil induknya, karena yang berbeda bukan satu
     * langkah melainkan seluruh sumbunya: pembacaannya divisi, keluarannya
     * faktor, budget-nya enam komponen, dan koreksi suhunya dua lapis.
     *
     * @param  list<array<string, mixed>>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array<string, mixed>>}
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        $konteksSesi = $titik[0]['konteks'] ?? [];
        $blok = M::blokSesi($konteksSesi['spesifikasi_alat'] ?? null);

        if ($blok === null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(static fn (array $t): array => [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => 'Sesi gaya belum punya blok `spesifikasi_alat.'.M::KUNCI_SESI.'` yang lengkap.',
                ], $titik),
            ];
        }

        $penghalang = $this->penghalangSesi($blok, $konteksSesi);

        if ($penghalang !== null) {
            return [
                'hitungan' => [],
                'belum_dihitung' => array_map(static fn (array $t): array => [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => $penghalang,
                ], $titik),
            ];
        }

        $temuanSesi = $this->temuanSesi($blok, $konteksSesi, $titik);

        $arah = $blok['tipe_beban'] ?? M::ARAH_PUSH;
        $standarGaya = TabelStandarGaya::standar((string) $blok['standar']);
        $suhuSertifikat = $blok['suhu_sertifikat_standar']
            ?? (float) ($standarGaya['suhu_sertifikat'] ?? 0.0);

        $suhuRuang = self::rataSuhuRuang(
            $konteksSesi['suhu_awal'] ?? null,
            $konteksSesi['suhu_akhir'] ?? null,
        ) ?? (float) $suhuSertifikat;

        $hasilTitik = [];
        $belumDihitung = [];

        foreach ($titik as $t) {
            $k = $t['konteks'] ?? [];
            $bacaan = array_map('floatval', $k['bacaan'] ?? []);
            $nominal = (float) ($t['titik_ukur'] ?? 0);

            if ($bacaan === []) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => 'Titik ini belum punya satu pun pembacaan.',
                ];

                continue;
            }

            if (count($bacaan) !== $this->jumlahBacaanWajib()) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Titik %s baru terisi %d dari %d pembacaan (UP %d + DOWN %d). Divisor '
                        .'pengulangan di budget mengasumsikan %d bacaan.',
                        $nominal,
                        count($bacaan),
                        $this->jumlahBacaanWajib(),
                        M::REPLIKAT,
                        M::REPLIKAT,
                        $this->jumlahBacaanWajib(),
                    ),
                ];

                continue;
            }

            // Set point DALAM kN. Nominalnya diketik teknisi dalam satuan alat
            // (kgf), dan konversinya dilakukan sekali di sini — bukan di
            // kalkulator, yang sengaja menerima kN supaya rantainya tidak
            // punya dua tempat yang bisa salah satuan.
            $setPointKn = GayaCalculator::keKn($nominal, (string) $blok['satuan']);

            // Dua argumen suhu terakhir SENGAJA sama, jadi koreksi termalnya
            // tepat 1 dan `Z = Y`.
            //
            // Itu yang dilakukan master, dan sebabnya bukan kebetulan: lembar
            // Proving Ring TIDAK punya field "actual temperature of standard"
            // yang dipunyai lembar UTM. Pengurangnya kosong, hasilnya nol, dan
            // `Z` sama persis dengan `Y` di kesembilan barisnya — diperiksa
            // satu per satu, bukan disimpulkan dari satu baris.
            //
            // Jadi "koreksi suhu ganda" yang dicatat G6 memang ADA di rumusnya
            // tapi tidak pernah menggigit di workbook ini. Yang benar-benar
            // bekerja cuma faktor ruangan `G52`. Kalau suatu saat lab menambah
            // field itu, yang berubah satu argumen di sini.
            $h = GayaCalculator::hitungTitikProvingRing(
                $setPointKn,
                $bacaan,
                (string) $blok['standar'],
                (string) $arah,
                (float) $suhuRuang,
                (float) $suhuSertifikat,
                (float) $suhuSertifikat,
            );

            if ($h['W'] === null) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => implode(' ', $h['temuan']),
                ];

                continue;
            }

            $h['titik_ke'] = (int) $t['titik_ke'];
            $h['nominal'] = $nominal;
            $h['jumlah_bacaan'] = count($bacaan);
            $hasilTitik[] = $h;
        }

        if ($hasilTitik === []) {
            return ['hitungan' => [], 'belum_dihitung' => $belumDihitung];
        }

        // RSD terbesar antar titik. Titik yang RSD-nya null (dial tidak
        // bergerak) TIDAK ikut — memasukkannya sebagai nol menurunkan budget
        // justru waktu datanya paling meragukan.
        $rsdMaks = 0.0;
        foreach ($hasilTitik as $h) {
            if ($h['L'] !== null) {
                $rsdMaks = max($rsdMaks, (float) $h['L']);
            }
        }

        $rentangKn = GayaCalculator::keKn(
            (float) ($blok['kapasitas'] ?? 0),
            (string) $blok['satuan'],
        );

        $pitaCmc = app(ParameterKeputusanMetode::class)->nilai(self::PARAMETER_PITA_CMC);

        // `beban_alat`: resolusi standar dibagi kapasitas ALAT (kN), bukan kapasitas
        // standar. Hanya argumen budget yang berubah; `$blok` sesi tetap utuh.
        $blokBudget = $pitaCmc === 'beban_alat'
            ? [...$blok, 'kapasitas_standar' => $rentangKn]
            : $blok;

        $budget = GayaCalculator::komponenBudgetProvingRing(
            $blokBudget,
            $rsdMaks,
            $rentangKn,
            (float) ($standarGaya['u95_persen'] ?? 0.0),
            TabelStandarGaya::drift((string) $blok['standar'], (string) $arah, $this->sumberDrift()),
        );

        // Cuma yang `dijumlahkan` yang masuk agregasi. Dua sisanya dihitung
        // dan disimpan di jejak audit — lihat docblock kelas, butir G8.
        $agregat = $this->gum()->agregasiBudget($budget['dijumlahkan']);

        $uPersen = (float) $agregat['ketidakpastian_diperluas'];
        $uKn = $rentangKn > 0.0 ? $uPersen / 100 * $rentangKn : 0.0;
        $cmcKn = $pitaCmc === 'master'
            ? $this->cmcKnPitaStandar($equipment, $blok, (string) $arah)
            : $this->cmcKn($equipment, $blok, (string) $arah);
        $u95 = max($uKn, $cmcKn ?? 0.0);

        $sekarang = Carbon::now();
        $hitungan = [];
        $typeA = 0.0;

        foreach ($budget['dijumlahkan'] as $komponen) {
            if (($komponen['sumber'] ?? null) === 'pengulangan') {
                $typeA = (float) $komponen['u'];
            }
        }

        $uc = (float) $agregat['ketidakpastian_gabungan'];

        foreach ($hasilTitik as $h) {
            $hitungan[] = [
                'titik_ke' => $h['titik_ke'],
                // NILAI ACUAN, dalam kN — inilah yang dicetak di kolom
                // `Standard Value`. Buat dua puluh satu alat lain `titik_ukur`
                // memang berarti itu; Proving Ring ikut arti yang sama, bukan
                // menyimpan nominal yang tidak pernah dicetak.
                'titik_ukur' => $h['Z'],
                // Kolom `Unit Under Test`: rata-rata pembacaan DIAL sesudah
                // koreksi ruangan, dalam DIVISI. Tidak ikut konversi satuan —
                // lihat [uutIkutSatuanAlat].
                'rata_rata' => $h['J'],
                // Kolom ketiga: FAKTOR, bukan koreksi. `error` diisi lawan
                // tandanya semata-mata untuk memenuhi kesepakatan repo
                // (`koreksi = -error`) yang ditegakkan validator; di alat ini
                // dia tidak punya arti fisik, dan itu ditulis di sini supaya
                // tidak dibaca sebagai "seberapa meleset".
                // Titik nol TIDAK punya faktor kalibrasi — pembaginya nol,
                // dan master mencetaknya `-`, bukan `0`. Kolomnya `NOT NULL`
                // di database, jadi yang tersimpan penampung `0.0`.
                //
                // Yang menentukan apa yang DICETAK bukan angka penampung itu,
                // melainkan `CF_faktor_kn_per_divisi` di jejak audit yang tetap
                // `null`. `CertificateSnapshotBuilder` membacanya dan mencetak
                // `-`. Tanpa pemisahan itu, sertifikat menerbitkan "0 kgf per
                // divisi" — pernyataan yang salah dan kelihatan wajar, persis
                // kelas kesalahan yang dilarang AGENTS.md.
                'error' => $h['CF'] === null ? 0.0 : -$h['CF'],
                'koreksi' => $h['CF'] ?? 0.0,
                'standar_deviasi' => $h['K'],
                'jumlah_pengulangan' => $h['jumlah_bacaan'],
                'type_a' => $typeA,
                'type_b_components' => $this->jejakAuditProvingRing(
                    $h, $budget, $agregat, $uKn, $cmcKn, $u95, (string) $arah, $blok, $temuanSesi, $pitaCmc,
                ),
                'type_b' => sqrt(max(0.0, $uc ** 2 - $typeA ** 2)),
                'ketidakpastian_gabungan' => $uc,
                'faktor_cakupan_k' => $agregat['faktor_cakupan_k'],
                'derajat_kebebasan_efektif' => $agregat['derajat_kebebasan_efektif'],
                'ketidakpastian_diperluas' => $u95,
                'toleransi' => null,
                'keputusan' => null,
                'metode' => $this->kodeMetodeIk(),
                'calculated_at' => $sekarang,
            ];
        }

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $belumDihitung];
    }

    /**
     * Lantai CMC pilihan `master` saklar [PARAMETER_PITA_CMC]: pita dipilih dari
     * STANDAR, bukan dari kapasitas alat. Meniru
     * `PERHITUNGAN U95%!AC22 =IF(Z3="Load Cell 5 kN",DATABASE!S6,DATABASE!S5)`:
     * `S6` = pita terkecil lampiran (Proving Ring 0-500 kgf), `S5` = pita terbesar
     * (10-88 kN). Pita disaring arah sama dengan [GayaProfile::cmcKn]. `null` bila
     * lampiran tidak punya pita sama sekali (lantai tidak dipakai, seperti cmcKn).
     *
     * @param  array<string, mixed>  $blok
     */
    private function cmcKnPitaStandar(Equipment $equipment, array $blok, string $arah): ?float
    {
        $arahLampiran = $arah === M::ARAH_PULL ? 'Tarik' : 'Tekan';
        $pita = [];

        foreach ($this->pitaKemampuan($equipment) as $p) {
            if ($p->ketidakpastian_terbaik === null || $p->range_max === null) {
                continue;
            }

            if ($p->parameter !== null && $p->parameter !== $arahLampiran) {
                continue;
            }

            $faktorPita = TabelStandarGaya::faktorSatuan((string) $p->satuan);

            if ($faktorPita === null) {
                continue;
            }

            $pita[] = [
                'max_kn' => (float) $p->range_max * $faktorPita,
                'u_kn' => (float) $p->ketidakpastian_terbaik * (TabelStandarGaya::faktorSatuan((string) $p->satuan_ketidakpastian) ?? 1.0),
            ];
        }

        if ($pita === []) {
            return null;
        }

        usort($pita, static fn (array $a, array $b): int => $a['max_kn'] <=> $b['max_kn']);

        return ($blok['standar'] ?? null) === '5kN' ? $pita[0]['u_kn'] : $pita[count($pita) - 1]['u_kn'];
    }

    /**
     * @param  array<string, mixed>  $h
     * @param  array{dijumlahkan: list<array<string, mixed>>, di_luar_jumlah: list<array<string, mixed>>}  $budget
     * @param  array<string, mixed>  $agregat
     * @param  array<string, mixed>  $blok
     * @param  list<string>  $temuanSesi
     * @return array<string, mixed>
     */
    private function jejakAuditProvingRing(
        array $h,
        array $budget,
        array $agregat,
        float $uKn,
        ?float $cmcKn,
        float $u95,
        string $arah,
        array $blok,
        array $temuanSesi,
        string $pitaCmc,
    ): array {
        return [
            'komponen' => $budget['dijumlahkan'],
            // Dua komponen yang DIHITUNG tapi tidak ikut dijumlahkan master.
            // Disimpan lengkap supaya orang yang menyetujui sesi bisa melihat
            // kontribusi yang hilang tanpa membuka kode — itu yang diminta
            // AGENTS.md §Olah data butir 4.
            'komponen_di_luar_jumlah' => $budget['di_luar_jumlah'],
            'gaya_rantai' => [
                'B_set_point_kn' => $h['B'],
                'J_rata_divisi' => $h['J'],
                'K_stdev_divisi' => $h['K'],
                'L_rsd_persen' => $h['L'],
                'W_koreksi_standar_kn' => $h['W'],
                'Y_terkoreksi_kn' => $h['Y'],
                'Z_terkoreksi_termal_kn' => $h['Z'],
                'CF_faktor_kn_per_divisi' => $h['CF'],
                'set_point_standar_kn' => $h['set_point_standar_kn'],
            ],
            'gaya_budget' => [
                'u_persen' => $agregat['ketidakpastian_diperluas'],
                'u_kn' => $uKn,
                'cmc_kn' => $cmcKn,
                'u95_kn' => $u95,
                'lantai_cmc_menang' => $cmcKn !== null && $cmcKn > $uKn,
                // Saklar `proving_ring.pita_cmc` yang dipakai titik ini; baris jejak
                // parameternya (nilai, penetapan, beda dari master) ada di `komponen`.
                'pita_cmc' => $pitaCmc,
            ],
            'gaya_standar' => [
                'kunci' => $blok['standar'],
                'arah' => $arah,
                'sumber_drift' => $this->sumberDrift(),
                'drift_semua_workbook' => TabelStandarGaya::driftSemuaSumber(
                    (string) $blok['standar'],
                    $arah,
                ),
            ],
            'penyimpangan_master' => [
                'enam_dari_delapan_komponen' => 'Master cuma menjumlahkan ENAM dari delapan komponen '
                    .'budget-nya: zero error dan misalignment dihitung tapi berada di luar '
                    .'penjumlahannya. Terbukti dari angka — jumlah master cocok NOL BEDA dengan enam '
                    .'komponen pertama. Direplikasi apa adanya; keduanya tersimpan di '
                    .'`komponen_di_luar_jumlah` di atas. Pertanyaan lab bernomor G8.',
                'koreksi_standar_tidak_ditelan' => 'Master mencari koreksi standar lewat VLOOKUP yang gagal '
                    .'di setiap baris lalu menelannya jadi sel kosong yang dibaca NOL. Di sini pencariannya '
                    .'dijalankan sungguhan. Dengan standar yang disebut workbook (3000 kN) hasilnya kebetulan '
                    .'sama — nol — karena satu-satunya baris di bawah 300 kN adalah baris nol; bedanya '
                    .'sekarang keadaannya kebaca sebagai temuan, bukan diam. Pertanyaan lab bernomor G11.',
                'koreksi_suhu_ganda' => 'Rantai ini memakai DUA koreksi suhu: faktor ruangan '
                    .'1 + 0,00027 x (23 - T_ruangan) dan koreksi termal terhadap suhu sertifikat '
                    .'kalibrator. Ditiru apa adanya; pertanyaan lab bernomor G6.',
                'drift_tidak_dibagi_divisor' => 'Master mengambil U drift langsung jadi ui tanpa dibagi '
                    .'akar 3, padahal kolom divisornya terisi — di KETIGA workbook. Pertanyaan lab G3.',
            ],
            'temuan' => $h['temuan'],
            'temuan_sesi' => $temuanSesi,
            // Jejak saklar `proving_ring.pita_cmc` (nilai, nomor penetapan, beda dari
            // master), AGENTS.md §Olah data butir 4.
            'parameter_metode' => $this->jejakParameterMetode(),
        ];
    }
}
