<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\PeriksaSesiSebelumPersiapan;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Standard;
use App\Rules\AngkaTerhingga;
use App\Rules\ItemOrderMilikAlat;
use App\Rules\PenunjukanWaktu;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\AnakTimbanganProfile;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\MicrometerProfile;
use App\Services\Calibration\Profiles\VolumetricGlasswareProfile;
use App\Services\Calibration\TabelKalibratorSuhu;
use App\Services\Calibration\TabelStandarAnakTimbangan;
use App\Services\Calibration\TabelStandarTekanan;
use App\Services\Calibration\TekananCalculator;
use App\Services\Calibration\TitikUkurSesi;
use App\Services\Calibration\VolumetricGlasswareCalculator;
use App\Support\AnakTimbanganMentah;
use App\Support\AngkaDesimal;
use App\Support\DialIndicatorMentah;
use App\Support\FlowmeterMentah;
use App\Support\GayaMentah as M;
use App\Support\HydrometerMentah;
use App\Support\MicrometerMentah;
use App\Support\PistonVolumeMentah;
use App\Support\StandarDicentang;
use App\Support\StandarKedaluwarsa;
use App\Support\TekananMentah;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class CalibrationRequest extends FormRequest
{
    use PeriksaSesiSebelumPersiapan;

    /**
     * `PUT /calibrations/{sesi}`: kepemilikan sesi diperiksa SEBELUM badan
     * disentuh (R2-5, QA ronde 2) — sesi lab lain dijawab 404, bukan 422
     * tentang field kosong. Pemeriksaannya sendiri ada di
     * `PeriksaSesiSebelumPersiapan::validateResolved()`, bukan di sini:
     * `prepareForValidation()` berjalan SEBELUM `authorize()` dan bisa menjawab
     * 422/galat lebih dulu untuk badan yang aneh (QA ronde 2-B). `POST
     * /calibrations` dan `/preview` tidak punya sesi di rutenya, jadi tidak
     * tersentuh.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Batas total sel grid enclosure (termokopel + Indikator) satu request.
     *
     * Longgar 10x dari sesi terbesar yang masuk akal (6 set point × 9 termokopel
     * × 5 = 270); gunanya menutup beban tulis, bukan membatasi metrologi.
     * Lihat alasannya di `withValidator()`.
     */
    public const MAKS_SEL_GRID = 3000;

    /**
     * Pita wajar tekanan udara ruangan `tekanan_awal`/`tekanan_akhir`, hPa —
     * alasannya di aturan kedua kolom itu di [rules]. Publik karena pindai
     * formulir asli memakai pita yang sama untuk isian tekanan
     * (`PemrosesScanLembarKerja::aturanIsian()`), bukan salinan angkanya.
     */
    public const TEKANAN_MIN_HPA = 300;

    public const TEKANAN_MAKS_HPA = 1100;

    /**
     * Buang field administratif dari kiriman non-admin (spesifikasi poin 1).
     * "Admin" di sini = `punyaHakAdmin()`: admin dan super admin (K-49-14)
     * sama-sama mengisi Order Number; teknisi & viewer tidak.
     *
     * DIBUANG, bukan ditolak 422: layar teknisi versi lama masih ngirim
     * `nomor_order`, dan bikin mobile lama gagal submit di lapangan itu
     * kerugian yang jauh lebih besar daripada nolak satu field yang emang
     * bakal diisi ulang admin. Yang penting nilainya nggak nyampe DB.
     */
    protected function prepareForValidation(): void
    {
        $this->tolakPayloadTerlaluBesar();
        $this->bakukanTitikSesi();
        $this->bakukanKomaDesimal();
        $this->bakukanKeterulanganTimbangan();
        $this->bakukanPraEvaluasiMicrometer();
        $this->bakukanBlokHeightGauge();
        $this->bakukanBlokFlowmeter();
        $this->bakukanBlokDialIndicator();
        $this->bakukanBlokSieve();
        $this->bakukanBlokGaya();
        $this->bakukanBlokAnakTimbangan();
        $this->turunkanKolomDariCentang();
        $this->bakukanTogglHydrometer();
        $this->bakukanBlokHydrometer();

        if ($this->user()?->punyaHakAdmin()) {
            return;
        }

        $this->replace(Arr::except($this->all(), CalibrationSession::fieldAdmin()));
    }

    /** Titik (baris `measurements[]`) terbanyak dalam satu sesi — batas yang sama dengan aturan `max` di `rules()`. */
    private const MAKS_TITIK = 60;

    /** Nilai mutlak terbesar yang muat di kolom `decimal(20,8)`: 12 digit sebelum koma. */
    private const BATAS_DECIMAL = 999999999999;

    /**
     * Tolak payload yang jumlah titik/pembacaannya melewati batas SEBELUM
     * aturan validasi diperluas (BUG-11 uji E2E-QA, 18 Nov 2026).
     *
     * Aturan `measurements` sudah `max:60` dan `measurements.*.pembacaan`
     * sudah berbatas, tapi Laravel memperluas ratusan aturan `measurements.*…`
     * ke SETIAP elemen data lebih dulu, baru menjalankan `max`. Dengan 10.000
     * titik, perluasan itu saja menggantung request lebih dari dua menit lalu
     * 500 (batas waktu PHP) — satu teknisi bisa memenuhi worker produksi.
     * Jadi ukuran dicek di sini, murah, dan dijawab 422.
     */
    private function tolakPayloadTerlaluBesar(): void
    {
        $titik = $this->input('measurements');

        if (! is_array($titik)) {
            return;
        }

        if (count($titik) > self::MAKS_TITIK) {
            throw ValidationException::withMessages([
                'measurements' => 'Satu sesi maksimal '.self::MAKS_TITIK.' titik ukur.',
            ]);
        }

        foreach ($titik as $i => $baris) {
            $pembacaan = is_array($baris) ? ($baris['pembacaan'] ?? null) : null;

            if (is_array($pembacaan) && count($pembacaan) > CalibrationProfile::MAKS_KOLOM_PENGULANGAN) {
                throw ValidationException::withMessages([
                    "measurements.{$i}.pembacaan" => 'Satu titik maksimal '
                        .CalibrationProfile::MAKS_KOLOM_PENGULANGAN.' pembacaan.',
                ]);
            }
        }
    }

    /**
     * Titik ukur sesi milik SERVER (`TitikUkurSesi`).
     *
     * Salinan `spesifikasi_alat.titik_sesi` yang ikut terkirim klien DIBUANG:
     * `spesifikasi_alat` disimpan utuh-timpa, jadi tanpa ini perangkat yang
     * membawa salinan basi diam-diam menimpa set yang baru diubah perangkat
     * lain — melewati penjaga revisi. Perubahan hanya lewat kunci
     * `titik_sesi` di badan. Nominal berkoma (`0,5`) dibakukan seperti
     * pembacaan.
     */
    private function bakukanTitikSesi(): void
    {
        $spek = $this->input('spesifikasi_alat');

        if (is_array($spek) && array_key_exists(TitikUkurSesi::KUNCI, $spek)) {
            unset($spek[TitikUkurSesi::KUNCI]);
            $this->merge(['spesifikasi_alat' => $spek]);
        }

        $set = $this->input(TitikUkurSesi::KUNCI);

        if (is_array($set) && is_array($set['titik'] ?? null)) {
            foreach ($set['titik'] as $i => $t) {
                if (is_array($t) && array_key_exists('nominal', $t)) {
                    $set['titik'][$i]['nominal'] = AngkaDesimal::bakukan($t['nominal']);
                }
            }

            $this->merge([TitikUkurSesi::KUNCI => $set]);
        }
    }

    /**
     * `diameter_stem` bentuk-TABEL dari HP diratakan SEBELUM aturan `size:3`
     * menyentuhnya.
     *
     * ## Kegagalan yang ditutup
     *
     * Tabel "Diameter Stem" menyatakan `simpan_ke:
     * spesifikasi_alat.hydrometer.diameter_stem`, dan buat tiap tabel semacam
     * itu HP SELALU merakit cerminan tabelnya, bukan deret datar
     * (`LembarKerjaState._tanamTabelSpesifikasi()`:
     * `induk[jalur.last] = {'baris': isi}`). Jadi yang sampai ke sini:
     *
     *     {"baris": [{"titik_ukur": null, "pembacaan": [0.708, 0.710, 0.709]}]}
     *
     * Aturannya justru yang paling ketat di seluruh blok ini — `array` +
     * `size:3` + `.*` `required|numeric|gt:0` — jadi bentuk itu ditolak **422**
     * dengan tiga pesan sekaligus:
     *
     *     ... diameter stem field must contain 3 items.
     *     ... diameter_stem.baris field must be a number.
     *     ... diameter_stem.baris field must be greater than 0.
     *
     * Artinya TIDAK ADA satu pun sesi Hydrometer yang bisa dikirim dari
     * aplikasi. Dan itu tidak ketahuan satu test pun, karena seeder dan seluruh
     * `HydrometerSesiTest` mengirim bentuk DATAR yang memang lolos — bentuk
     * yang tidak pernah dipakai HP.
     *
     * ## Kenapa diratakan di sini, bukan aturannya yang dilonggarkan
     *
     * Jangka Sorong memilih jalan sebaliknya (`array`, `max:20`, tanpa `.*`)
     * dan mengandalkan perataan waktu baca. Itu sah, tapi di sini `size:3`
     * bukan kerapian: selisih terbesar-terkecil ketiga ukuran jadi komponen
     * ketidakpastian `Stem Diameter`, dan dua ukuran membuat komponen itu tidak
     * sah. Melonggarkan aturannya berarti sesi dengan dua ukuran lolos validasi
     * lalu terbit dengan budget yang cacat. Diratakan dulu, aturannya tetap
     * ketat, dan keduanya mengadu bentuk yang sama.
     *
     * Perataannya memakai `HydrometerMentah::ratakan()` — SATU implementasi
     * yang sama dengan yang dipakai jalur baca, bukan salinan kedua.
     */
    private function bakukanBlokHydrometer(): void
    {
        $spek = (array) $this->input('spesifikasi_alat', []);
        $blok = $spek[HydrometerMentah::KUNCI_SESI] ?? null;

        if (! is_array($blok) || ! array_key_exists('diameter_stem', $blok)) {
            return;
        }

        $rata = HydrometerMentah::ratakan($blok['diameter_stem']);

        // Kosong dijadikan `null`, BUKAN dibiarkan apa adanya.
        //
        // HP SELALU menanam kunci ini begitu tabelnya ada — `isi` berisi satu
        // baris walau seluruh selnya kosong — jadi yang datang waktu teknisi
        // belum mengukur diameter stem itu
        // `{"baris":[{"titik_ukur":1,"pembacaan":[null,null,null]}]}`, bukan
        // ketiadaan kunci. Dibiarkan, bentuk tabelnya lolos dari perataan lalu
        // dihantam `size:3` + `.*` — tepat tiga pesan galat yang method ini ada
        // untuk mencegahnya, cuma pindah ke kasus "belum diisi".
        //
        // `nullable` TIDAK menolong di situ: dia membebaskan nilai `null`, bukan
        // array. Jadi normalisasinya harus sampai `null`.
        //
        // Yang menjaga sesi tanpa diameter stem tetap tidak terbit diam-diam
        // bukan aturan request, melainkan `hydrometer_diameter_stem_tidak_tiga`
        // di `HydrometerProfile::peringatanSesi()` — dan itu memang tempatnya:
        // "belum diukur" pertanyaan buat admin yang menyetujui, bukan galat
        // bentuk payload.
        if ($rata === []) {
            $blok['diameter_stem'] = null;
            $spek[HydrometerMentah::KUNCI_SESI] = $blok;
            $this->merge(['spesifikasi_alat' => $spek]);

            return;
        }

        $blok['diameter_stem'] = $rata;
        $spek[HydrometerMentah::KUNCI_SESI] = $blok;

        $this->merge(['spesifikasi_alat' => $spek]);
    }

    /**
     * Boolean asli `pakai_beban_tambahan` dijadikan `'ya'`/`'tidak'` SEBELUM
     * aturan `in:` menyentuhnya.
     *
     * ## Kenapa perlu, padahal `in:ya,tidak,true,false,1,0` kelihatan sudah muat
     *
     * Aturan `in` membandingkan nilai yang sudah di-STRING-kan, dan di PHP
     * `(string) false` itu **string kosong**, bukan `'false'`. Jadi:
     *
     *   - `true`  → `'1'`     → lolos
     *   - `false` → `''`      → **DITOLAK 422**
     *
     * Asimetris, dan asimetrisnya jatuh persis di sisi yang paling dipakai:
     * `false` itu varian TANPA sinker — variannya master `1.800-2.000`. Klien
     * yang mengirim boleh jujur (seeder, test, klien non-HP; docblock
     * `HydrometerMentah::pakaiBebanTambahan()` menjanjikan boolean diterima)
     * kena 422 buat satu-satunya nilai yang berarti "tidak", dengan pesan yang
     * menyebut daftar yang jelas-jelas memuat `false`.
     *
     * Dibakukan di sini, bukan dengan melonggarkan aturannya jadi menerima
     * string kosong: string kosong bukan jawaban yang sah buat pertanyaan yang
     * menentukan rumus mana yang dipakai, dan menerimanya berarti kotak yang
     * dikosongkan diam-diam terbaca "tidak".
     */
    private function bakukanTogglHydrometer(): void
    {
        $nilai = $this->input('spesifikasi_alat.hydrometer.pakai_beban_tambahan');

        if (! is_bool($nilai)) {
            return;
        }

        $this->merge([
            'spesifikasi_alat' => array_replace_recursive(
                (array) $this->input('spesifikasi_alat', []),
                ['hydrometer' => ['pakai_beban_tambahan' => $nilai ? 'ya' : 'tidak']],
            ),
        ]);
    }

    /**
     * Ubah blok keterulangan bentuk-TABEL dari HP jadi bentuk baku
     * `{mid, maks}` yang dibaca kalkulator.
     *
     * ## Kenapa dua bentuk, dan kenapa yang menerjemahkan di sini
     *
     * Tabel Repeatability lembar Timbangan isinya besaran tingkat-SESI, jadi
     * dia menyatakan `simpan_ke: spesifikasi_alat.keterulangan` dan HP
     * mengirimkannya sebagai **cerminan tabel yang digambarnya**:
     *
     *     keterulangan.baris[] = { titik_ukur, <kode kolom>: [nilai per ulangan] }
     *
     * Bentuk itu tidak menyebut "mid" maupun "maks" — dan memang tidak boleh:
     * kalau HP yang menamai slotnya, nama itu jadi daftar yang ditulis tangan
     * di layar, persis pola yang sudah bikin lembar lain ketinggalan diam-diam
     * waktu bentuknya berubah. Yang tahu bahwa baris pertama Middle Capacity
     * dan kolom `zero` itu `zi` adalah profil alatnya, di sisi ini.
     *
     * Bentuk baku `{mid: {nominal, zi, mi}, maks: {...}}` dibiarkan apa adanya
     * — itu yang tersimpan di sesi-sesi contoh, yang dibaca
     * `TimbanganCalculator`, dan yang diadu `TimbanganMasterTest` ke master.
     * Jadi jalur ini murni penerjemah, bukan bentuk ketiga.
     *
     * Diletakkan di `prepareForValidation()` supaya yang TERSIMPAN sudah baku:
     * jalur hitung ulang (`kalibrasi:hitung-ulang`) membaca
     * `calibration_sessions.spesifikasi_alat` apa adanya, jadi bentuk mentah
     * yang lolos ke DB bakal menghitung nol keterulangan di setiap sesi —
     * tanpa error, cuma `Sr` yang diam-diam jatuh ke lantai resolusi.
     */
    private function bakukanKeterulanganTimbangan(): void
    {
        // `tabel.baris` = bentuk sejak 25 Sep 2026 (tabel punya sub-kunci
        // sendiri, lihat `TimbanganProfile`); `baris` = bentuk sebelumnya,
        // tetap diterima.
        $baris = $this->input('spesifikasi_alat.keterulangan.tabel.baris')
            ?? $this->input('spesifikasi_alat.keterulangan.baris');

        if (! is_array($baris) || $baris === []) {
            return;
        }

        // Urutan baris = urutan di kertas: Middle dulu, Maximum kedua. Itu
        // urutan yang dikirim `bagianKeterulangan()`, dan HP menggambar tabel
        // mengikuti `baris` apa adanya.
        $slot = ['mid', 'maks'];
        $baku = [];

        foreach (array_values($baris) as $i => $b) {
            if (! isset($slot[$i]) || ! is_array($b)) {
                continue;
            }

            // Beban yang DIKETIK teknisi di kotak "beban yang dipakai" menang
            // atas nominal bawaan baris (setengah & penuh kapasitas alat). Dulu
            // kotak itu tertimpa tabelnya di HP dan tidak pernah sampai sini.
            $diketik = AngkaDesimal::bakukan(
                $this->input("spesifikasi_alat.keterulangan.{$slot[$i]}.nominal"),
            );

            $baku[$slot[$i]] = [
                'nominal' => is_numeric($diketik) ? (float) $diketik : ($b['titik_ukur'] ?? null),
                // `zero` & `pembacaan` itu kode KOLOM yang dikirim bentuknya;
                // `zi` & `mi` nama yang dipakai master. Dipetakan di sini,
                // satu-satunya tempat kedua kosakata itu bertemu.
                'zi' => array_values((array) ($b['zero'] ?? [])),
                'mi' => array_values((array) ($b['pembacaan'] ?? [])),
            ];

            /*
             * Tebakan mesin ikut diterjemahkan, dan ini BUKAN kelengkapan.
             *
             * Penerjemah ini membuang kunci yang nggak dikenalnya. Jadi tanpa
             * dua baris di bawah, tebakan kamera lembar Timbangan mendarat di
             * HP, terkirim ke server, lalu hilang TANPA JEJAK tepat di sini —
             * dan `ocr:akurasi-kamera` bakal melaporkan nol sel Timbangan,
             * yang kebaca sebagai "kameranya bagus" padahal artinya nol data.
             *
             * Cuma ditulis kalau memang ada isinya: sesi yang seluruhnya
             * diketik tangan nggak boleh menyimpan kunci kosong di blok yang
             * dibaca kalkulator.
             */
            foreach (['zi' => 'zero_ocr', 'mi' => 'pembacaan_ocr'] as $nama => $kunci) {
                $tebakan = array_values((array) ($b[$kunci] ?? []));

                if (array_filter($tebakan, static fn ($v): bool => $v !== null) !== []) {
                    $baku[$slot[$i]][$nama.'_ocr'] = $tebakan;
                }
            }
        }

        if ($baku === []) {
            return;
        }

        $spek = (array) $this->input('spesifikasi_alat', []);
        $spek['keterulangan'] = $baku;

        $this->merge(['spesifikasi_alat' => $spek]);
    }

    /**
     * Ratakan baris `Evaluasi` ke deret angka, dan konversikan satuannya ke mm.
     *
     * ## 1. Bentuknya — kenapa ada dua
     *
     * Tabel `Evaluasi` menyatakan
     * `simpan_ke: spesifikasi_alat.micrometer.pra_evaluasi`, dan HP mengirim
     * SETIAP tabel ber-`simpan_ke` sebagai cerminan tabel yang digambarnya —
     * sama seperti Repeatability Timbangan di atas:
     *
     *     pra_evaluasi = { baris: [ { titik_ukur, pembacaan: [10 angka] } ] }
     *
     * (Kode kolomnya `pembacaan`, sama seperti dua puluh empat lembar
     * lain.) Yang dibaca [MicrometerMentah::blokSesi] deret angka DATAR. Tanpa
     * perataan ini bentuk HP kena aturan
     * `spesifikasi_alat.micrometer.pra_evaluasi.* => numeric` dan pulang
     * **422** — jadi kegagalannya memang kelihatan, tapi yang gagal SETIAP
     * sesi Micrometer dari HP, dengan keluhan yang menunjuk sepuluh angka yang
     * sudah benar diisi teknisi.
     *
     * ## 2. Satuannya — dan kenapa dikonversi di KEDUA bentuk
     *
     * Pembacaan baris Evaluasi diketik dalam satuan ALAT, persis seperti lima
     * pembacaan tiap titik — dan yang itu dikonversi
     * `CalibrationController::susunBlokMicrometer()`. Blok ini lewat jalur lain
     * (`spesifikasi_alat` ikut apa adanya ke `konteks`), jadi konversinya harus
     * terjadi di sini.
     *
     * Deret datar ikut dikonversi, bukan dilewati. Melewatkannya bikin dua
     * bentuk yang membawa angka SAMA berarti beda — nested dibaca satuan alat,
     * datar dibaca mm — dan tidak ada satu pun error yang membedakannya. Satuan
     * itu sifat SESI-nya, bukan sifat pembungkus payload-nya.
     *
     * Akibat kalau ini luput: simpangan bakunya ~25× terlalu kecil pada sesi
     * `inch`, komponen pengulangan nyaris hilang dari budget, dan U95 mendarat
     * di lantai CMC — **kelihatan wajar**. Persis rantai yang bikin master lab
     * menerbitkan 0,735 µm di bawah pitanya sendiri.
     *
     * Yang TIDAK lewat sini: sesi contoh ter-seed. Seeder menulis langsung ke
     * `calibration_sessions`, sudah dalam mm, tanpa menyentuh FormRequest —
     * jadi `MicrometerMasterTest` tetap mengadu angka master apa adanya.
     *
     * Diletakkan di `prepareForValidation()` dengan alasan yang sama seperti
     * Timbangan: yang TERSIMPAN harus sudah baku, karena
     * `kalibrasi:hitung-ulang` membaca `spesifikasi_alat` apa adanya.
     */
    private function bakukanPraEvaluasiMicrometer(): void
    {
        $pra = $this->input('spesifikasi_alat.micrometer.pra_evaluasi');

        if (! is_array($pra) || $pra === []) {
            return;
        }

        // Bentuk tabel HP diratakan; deret datar dipakai apa adanya. Kode
        // kolomnya `pembacaan`, dari `MicrometerProfile::bagianEvaluasi()`.
        // Kertasnya cuma punya satu baris, tapi baris kedua dan seterusnya
        // (kalau kertas revisi berikutnya menambahnya) ikut disambung — bukan
        // dibuang diam-diam.
        $mentah = isset($pra['baris'])
            ? array_merge(...array_map(
                static fn ($b): array => array_values((array) (is_array($b) ? ($b['pembacaan'] ?? []) : [])),
                array_values((array) $pra['baris']) ?: [[]],
            ))
            : array_values($pra);

        $nilai = self::bersihkanDeretTabel($mentah);

        $spek = (array) $this->input('spesifikasi_alat', []);

        // Diratakan saja — TIDAK dikonversi. Satuannya sudah ikut di blok yang
        // sama (`spesifikasi_alat.micrometer.satuan`), dan yang mengubahnya ke
        // mm `MicrometerMentah::blokSesi()` waktu dipakai menghitung.
        //
        // Versi pertama mengalikan di sini, dan itu tidak idempoten: teknisi
        // yang menyimpan draft lalu membukanya lagi mengirimkan kembali angka
        // yang sudah dikonversi (HP tidak punya konversi balik), jadi tiap
        // simpan mengalikannya 25,4 lagi. Terbukti sampai 1290,32 mm untuk
        // pembacaan 2 inch pada simpanan kedua. Lihat [MicrometerMentah::keMm].
        $spek['micrometer']['pra_evaluasi'] = $nilai;

        $this->merge(['spesifikasi_alat' => $spek]);
    }

    /**
     * Ratakan DUA tabel tingkat-sesi lembar Height Gauge jadi deret angka.
     *
     * ## Kenapa dua, dan kenapa keduanya lewat sini
     *
     * Tabel `Paralelisme` dan `Evaluation` sama-sama menyatakan `simpan_ke:
     * spesifikasi_alat.height_gauge.*`, dan HP mengirim SETIAP tabel
     * ber-`simpan_ke` sebagai cerminan tabel yang digambarnya:
     *
     *     paralelisme = { baris: [ { titik_ukur, pembacaan: [3 angka] } ] }
     *
     * Yang dibaca [\App\Support\HeightGaugeMentah::blokSesi] deret angka
     * DATAR. Tanpa perataan ini bentuk HP kena aturan
     * `spesifikasi_alat.height_gauge.paralelisme.* => numeric` dan pulang
     * **422** — jadi kegagalannya memang kelihatan, tapi yang gagal SETIAP
     * sesi Height Gauge dari HP, dengan keluhan yang menunjuk angka yang sudah
     * benar diisi teknisi.
     *
     * ## Diratakan saja — TIDAK dikonversi
     *
     * Satuannya sudah ikut di blok yang sama
     * (`spesifikasi_alat.height_gauge.satuan`), dan yang mengubah pra-evaluasi
     * ke mm `HeightGaugeMentah::blokSesi()` waktu dipakai menghitung.
     *
     * Mengalikan di sini tidak idempoten: teknisi yang menyimpan draft lalu
     * membukanya lagi mengirimkan kembali angka yang sudah dikonversi (HP tidak
     * punya konversi balik), jadi tiap simpan mengalikannya 25,4 lagi. Terbukti
     * sampai 1290,32 mm untuk pembacaan 2 inch pada simpanan kedua di
     * Micrometer.
     *
     * Paralelisme memang TIDAK pernah dikonversi di mana pun — dia dibaca pada
     * Dial Indicator standar dan selalu mm; lihat `HeightGaugeMentah::blokSesi`.
     *
     * Diletakkan di `prepareForValidation()` dengan alasan yang sama seperti
     * dua saudaranya: yang TERSIMPAN harus sudah baku, karena
     * `kalibrasi:hitung-ulang` membaca `spesifikasi_alat` apa adanya.
     */
    private function bakukanBlokHeightGauge(): void
    {
        $spek = (array) $this->input('spesifikasi_alat', []);
        $blok = $spek['height_gauge'] ?? null;

        if (! is_array($blok)) {
            return;
        }

        $berubah = false;

        foreach (['paralelisme', 'pra_evaluasi'] as $kunci) {
            $nilai = $blok[$kunci] ?? null;

            if (! is_array($nilai) || $nilai === []) {
                continue;
            }

            // Bentuk tabel HP diratakan; deret datar dipakai apa adanya. Kode
            // kolomnya `pembacaan`, dari `HeightGaugeProfile::bagianEvaluasi()`
            // dan `bagianParalelisme()`. Kertasnya cuma punya satu baris, tapi
            // baris kedua dan seterusnya (kalau revisi berikutnya menambahnya)
            // ikut disambung — bukan dibuang diam-diam.
            $spek['height_gauge'][$kunci] = self::ratakanDeretTabel($nilai);
            $berubah = true;
        }

        if ($berubah) {
            $this->merge(['spesifikasi_alat' => $spek]);
        }
    }

    /**
     * Terima angka berkoma desimal (`"19,06"`) di kotak angka yang diketik
     * teknisi — pembacaan, nominal, titik ukur, dan kondisi ruangan.
     *
     * HP kita sudah membakukannya sendiri, jadi ini penjaga lapis kedua, bukan
     * satu-satunya. Tanpa dia `"19,06"` dari klien lain ditolak `numeric` (422)
     * — kelihatan, tapi teknisi di lokasi tidak tahu kenapa angka yang benar
     * ditolak. Bentuk ambigu (`1.234,5`) SENGAJA dibiarkan ditolak; lihat
     * [AngkaDesimal].
     */
    private function bakukanKomaDesimal(): void
    {
        $ganti = [];

        // Tekanan ikut: dia kotak angka yang diketik teknisi persis seperti
        // suhu & kelembaban, dan lembar Hydrometer WAJIB mengisinya (densitas
        // udara lahir dari situ). Tanpa dia `"933,15"` dari klien lain ditolak
        // `numeric` dan teknisi tidak tahu kenapa.
        foreach ([
            'suhu_awal', 'suhu_akhir', 'kelembaban_awal', 'kelembaban_akhir',
            'tekanan_awal', 'tekanan_akhir',
        ] as $kunci) {
            if ($this->has($kunci)) {
                $ganti[$kunci] = AngkaDesimal::bakukan($this->input($kunci));
            }
        }

        $titik = $this->input('measurements');

        if (is_array($titik)) {
            foreach ($titik as $i => $t) {
                if (! is_array($t)) {
                    continue;
                }

                foreach ([
                    'titik_ukur', 'pembacaan', 'nominal',
                    'js_outside', 'js_inside', 'js_depth',
                    'hydro_massa', 'hydro_suhu',
                    'vol_kosong', 'vol_isi', 'vol_suhu',
                    // Empat deret posisi lembar gaya. Ikut ke sini, bukan ke
                    // `bakukanBlokGaya()`, karena dia bagian dari `measurements`
                    // — dan pembacaan gaya ditulis sampai empat desimal
                    // (`300,3006`), jadi koma yang lolos bukan cuma ditolak
                    // `numeric`, dia menggeser angkanya ratusan kali.
                    ...M::PERAN_POSISI,
                    // Dua deret lembar tekanan. `"99,6"` wajib tersimpan
                    // `99.6` — bukan `996`, bukan `99`.
                    ...TekananMentah::PERAN_SEMUA,
                    // Massa kumulatif piston ditulis empat desimal (`10,0768`).
                    ...PistonVolumeMentah::PERAN_SEMUA,
                ] as $kunci) {
                    if (array_key_exists($kunci, $t)) {
                        $titik[$i][$kunci] = AngkaDesimal::bakukanDalam($t[$kunci]);
                    }
                }
            }

            $ganti['measurements'] = $titik;
        }

        // Kotak angka blok sesi TEKANAN. Resolusi `0,1` yang lolos tanpa
        // dibakukan ditolak `numeric`; yang lebih buruk, beda tinggi `0,18` m
        // SPMK masuk koreksi setiap bacaan standar.
        $blokTekanan = $this->input('spesifikasi_alat.'.TekananMentah::KUNCI_SESI);

        if (is_array($blokTekanan)) {
            foreach (['resolusi', 'kapasitas', 'tinggi_standar', 'tinggi_uut', 'beda_tinggi'] as $kunci) {
                if (array_key_exists($kunci, $blokTekanan)) {
                    $blokTekanan[$kunci] = AngkaDesimal::bakukan($blokTekanan[$kunci]);
                }
            }

            $spek = (array) ($ganti['spesifikasi_alat'] ?? $this->input('spesifikasi_alat', []));
            $spek[TekananMentah::KUNCI_SESI] = $blokTekanan;
            $ganti['spesifikasi_alat'] = $spek;
        }

        $blokPiston = $this->input('spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI);

        if (is_array($blokPiston)) {
            if (array_key_exists('kapasitas', $blokPiston)) {
                $blokPiston['kapasitas'] = AngkaDesimal::bakukan($blokPiston['kapasitas']);
            }

            if (isset($blokPiston['penguapan']) && is_array($blokPiston['penguapan'])) {
                $blokPiston['penguapan'] = AngkaDesimal::bakukanDalam($blokPiston['penguapan']);
            }

            $spek = (array) ($ganti['spesifikasi_alat'] ?? $this->input('spesifikasi_alat', []));
            $spek[PistonVolumeMentah::KUNCI_SESI] = $blokPiston;
            $ganti['spesifikasi_alat'] = $spek;
        }

        if ($ganti !== []) {
            $this->merge($ganti);
        }
    }

    /**
     * Bakukan blok tingkat-sesi **Dial Indicator** dan tumpukan balok ukur per
     * titiknya.
     *
     * Tiga bentuk yang datang dari HP diubah di sini, sebelum aturan dibaca:
     *
     *  1. Tabel Evaluasi (`simpan_ke`) datang sebagai cerminan tabel → deret datar.
     *  2. Balok ukur Evaluasi field `daftar_angka` bisa datang sebagai TEKS
     *     `14+11` → `[14, 11]`. Koma di dalamnya koma desimal (`2,5+1,3`).
     *  3. `measurements.*.nominal` teks tumpukan → deret, dan `titik_ukur` baris
     *     yang kosong (lembarnya tidak memberi nominal cetak) diisi jumlah
     *     kepingnya — tanpa itu aturan `titik_ukur required` menolak SELURUH sesi.
     *
     * Tidak mengonversi satuan — lihat `DialIndicatorMentah::keMm`.
     */
    private function bakukanBlokDialIndicator(): void
    {
        $spek = (array) $this->input('spesifikasi_alat', []);
        $blok = $spek[DialIndicatorMentah::KUNCI_SESI] ?? null;

        if (! is_array($blok)) {
            return;
        }

        if (is_array($blok['pra_evaluasi'] ?? null)) {
            $blok['pra_evaluasi'] = self::ratakanDeretTabel(AngkaDesimal::bakukanDalam($blok['pra_evaluasi']));
        }

        if (array_key_exists('balok_pra_evaluasi', $blok)) {
            $blok['balok_pra_evaluasi'] = DialIndicatorMentah::deretAngka($blok['balok_pra_evaluasi']);
        }

        foreach (['kapasitas_mm', 'resolusi_mm'] as $kunci) {
            if (array_key_exists($kunci, $blok)) {
                $blok[$kunci] = AngkaDesimal::bakukan($blok[$kunci]);
            }
        }

        $spek[DialIndicatorMentah::KUNCI_SESI] = $blok;
        $ganti = ['spesifikasi_alat' => $spek];

        $titik = $this->input('measurements');

        if (is_array($titik)) {
            foreach ($titik as $i => $t) {
                if (! is_array($t) || ! array_key_exists('nominal', $t)) {
                    continue;
                }

                $keping = DialIndicatorMentah::deretAngka($t['nominal']);
                $titik[$i]['nominal'] = $keping;

                if (! is_numeric($t['titik_ukur'] ?? null)) {
                    $titik[$i]['titik_ukur'] = array_sum($keping);
                }
            }

            $ganti['measurements'] = $titik;
        }

        $this->merge($ganti);
    }

    /**
     * Ratakan dua tabel lembar **Sieve Mesh** yang dikirim HP sebagai cerminan
     * tabel:
     *
     *     opening = { baris: [ { titik_ukur: 1, warp: [19.06], weft: [18.94], kawat: [3.34] }, … ] }
     *     frame   = { baris: [ { titik_ukur: null, diameter: [200], tinggi: [68.52] }, … ] }
     *
     * jadi `opening = [ {no, warp, weft, kawat} ]` dan `frame = [ {diameter, tinggi} ]`.
     *
     * Baris opening yang ketiga kolomnya kosong DIBUANG, tapi nomor sesudahnya
     * TIDAK bergeser — `no` dari `titik_ukur` baris (nomor opening), jatuh ke
     * posisi baris kalau kosong. Tidak dikonversi satuan (tidak idempoten).
     */
    /**
     * Blok sesi GAYA: preload, misalignment, kapasitas, resolusi.
     *
     * ## Kenapa ini perlu, dan kenapa ketiadaannya tidak pernah error
     *
     * Keempat deret di blok ini tidak pernah lewat aturan `numeric` — dia
     * masuk sebagai bagian dari `spesifikasi_alat` yang bebas bentuk, lalu
     * `GayaMentah::blokSesi()` melemparkannya ke `(float)`. Dan
     * `(float) "8,237"` di PHP bukan galat melainkan **8.0**.
     *
     * Jadi misalignment `8,237` yang diketik di keyboard HP Indonesia mendarat
     * sebagai `8`, simpangan bakunya runtuh, dan komponen misalignment di
     * budget mengecil — U95 yang tercetak lebih kecil dari yang seharusnya,
     * tanpa satu pun pesan galat di jalan mana pun.
     *
     * Panduan §8.4 memintanya eksplisit: normalisasi di Flutter DAN di
     * Laravel. HP kita memang sudah melakukannya; ini penjaga lapis kedua,
     * karena server tidak boleh bertumpu pada satu klien.
     */
    private function bakukanBlokGaya(): void
    {
        $spek = (array) $this->input('spesifikasi_alat', []);
        $blok = $spek[M::KUNCI_SESI] ?? null;

        if (! is_array($blok)) {
            return;
        }

        // Tabel Preload dari HP datang sebagai cerminan tabelnya
        // (`preload.baris[] = {titik_ukur, pembacaan: [...]}`) — baris pertama
        // Zero, kedua Max Capacity, urutan yang dikirim
        // `GayaProfile::bagianStandarDanPreload()`. Diterjemahkan di sini ke
        // kunci yang dibaca `GayaMentah::blokSesi()`; bentuk tabelnya IKUT
        // disimpan supaya draft yang dibuka ulang tetap punya preload-nya.
        // Kunci bernama yang sudah dikirim menang — sama seperti keterulangan
        // Timbangan. Tanpa terjemahan ini preload bentuk HP diabaikan dan U95
        // terbit lebih kecil dari seharusnya (`GayaDariHpTest`).
        $barisPreload = $blok['preload']['baris'] ?? null;

        if (is_array($barisPreload)) {
            foreach (['preload_zero' => 0, 'preload_max' => 1] as $kunci => $i) {
                $deret = $barisPreload[$i]['pembacaan'] ?? null;

                if (! array_key_exists($kunci, $blok) && is_array($deret)) {
                    $blok[$kunci] = array_values($deret);
                }
            }
        }

        foreach (['preload_zero', 'preload_max', 'misalignment', 'preload'] as $kunci) {
            if (array_key_exists($kunci, $blok)) {
                $blok[$kunci] = AngkaDesimal::bakukanDalam($blok[$kunci]);
            }
        }

        foreach ([
            'kapasitas', 'resolusi_uut', 'resolusi_standar',
            'kapasitas_standar', 'suhu_sertifikat_standar',
            // Dua kotak dial Proving Ring — komponen daya baca budget lahir
            // dari sini, dan `(float) "0,002"` di PHP itu 0.0.
            'kapasitas_dial_mm', 'resolusi_dial_mm',
        ] as $kunci) {
            if (array_key_exists($kunci, $blok)) {
                $blok[$kunci] = AngkaDesimal::bakukan($blok[$kunci]);
            }
        }

        $spek[M::KUNCI_SESI] = $blok;

        $this->merge(['spesifikasi_alat' => $spek]);
    }

    /**
     * Koma desimal di blok sesi Anak Timbangan dibakukan sebelum disimpan.
     *
     * Kotak kondisi ruangan dan kapasitas neraca dikirim HP sebagai teks apa
     * adanya. Sesi produksi pertama tersimpan dengan `"22,1"` dan `"936,9"`, lalu
     * seluruh kepingnya ditolak karena kondisi ruangan terbaca kosong. Jalur baca
     * (`AnakTimbanganMentah::blokSesi()`) sudah memaafkannya untuk baris lama;
     * yang di sini menjaga baris BARU tersimpan bersih, sama seperti blok alat
     * lain. Kunci teks (kelas, neraca, identitas keping) sengaja tidak disentuh —
     * penanda keping `"1,2"` itu label, bukan angka.
     */
    private function bakukanBlokAnakTimbangan(): void
    {
        $spek = (array) $this->input('spesifikasi_alat', []);
        $blok = $spek[AnakTimbanganMentah::KUNCI_SESI] ?? null;
        $alat = $this->alatAnakTimbangan();

        // Penanda per keping & neraca dari centang cuma milik lembar Anak
        // Timbangan. Lembar deret-bernama lain (Flowmeter, Hydrometer) ikut
        // mengirim kunci per baris dari jalur HP yang sama; tanpa saringan ini
        // sesi mereka mendapat blok `anak_timbangan` yang tidak pernah diisi.
        ['identitas' => $identitas, 'bintang' => $bintang] = $alat !== null
            ? $this->perKepingDariBaris()
            : ['identitas' => null, 'bintang' => null];
        $neraca = $alat !== null ? $this->neracaDariCentang($alat) : null;

        if (! is_array($blok) && $identitas === null && $bintang === null && $neraca === null) {
            return;
        }

        $blok = is_array($blok) ? $blok : [];

        // No. Seri keping dan bintang nominal dikirim HP per BARIS
        // (`measurements[i].no_identitas` / `.bintang`), tapi disimpan per
        // `titik_ke` — nomor yang baru lahir sesudah baris tanpa bacaan dibuang.
        // Diterjemahkan di sini dengan aturan penomoran yang SAMA dengan
        // `CalibrationController::susunBlokAnakTimbangan()`; kalau keduanya
        // berselisih, penanda keping lain yang menempel di titik itu.
        if ($identitas !== null) {
            $blok['identitas'] = $identitas;
        }

        if ($bintang !== null) {
            $blok['bintang'] = $bintang;
        }

        // Neraca dari CENTANG "Standard yang Digunakan" — cara kertas memilihnya.
        // Menang atas isian `timbangan` lama: dua sumber yang tidak terhubung
        // pernah membuat teknisi mencentang satu neraca sementara hitungan
        // memakai neraca lain dari dropdown.
        //
        // Boleh LEBIH DARI SATU (7 Okt 2026): kertas di lapangan mencentang
        // Semi Micro, Analytical, dan Fujitsu sekaligus untuk set 1 g–500 g,
        // karena keping 500 g tidak muat di neraca 80 g. Tiap keping lalu
        // ditimbang di neraca tercentang terkecil yang sanggup memikulnya
        // (`AnakTimbanganCalculator::pilihNeraca()`). `timbangan` tetap diisi
        // kalau cuma satu, supaya pembaca lama tidak berubah.
        if ($neraca !== null) {
            $blok['timbangan_daftar'] = $neraca;
            $blok['timbangan'] = count($neraca) === 1 ? $neraca[0] : null;
        }

        foreach ([
            'kapasitas_g', 'kapasitas_min_g',
            'suhu_awal', 'suhu_akhir',
            'kelembaban_awal', 'kelembaban_akhir',
            'tekanan_awal', 'tekanan_akhir',
        ] as $kunci) {
            if (array_key_exists($kunci, $blok)) {
                $blok[$kunci] = AngkaDesimal::bakukan($blok[$kunci]);
            }
        }

        $spek[AnakTimbanganMentah::KUNCI_SESI] = $blok;

        $this->merge(['spesifikasi_alat' => $spek]);
    }

    /**
     * Nama-nama neraca (kunci tabel standar) dari centang "Standard yang
     * Digunakan", atau `null` kalau bukan lembar Anak Timbangan atau tidak ada
     * neraca tercentang. Boleh lebih dari satu — lihat [bakukanBlokAnakTimbangan].
     *
     * Dicocokkan lewat NOMOR SERI (`TabelStandarAnakTimbangan::timbanganDariSeri`),
     * bukan nama.
     *
     * @return list<string>|null
     */
    private function neracaDariCentang(Equipment $alat): ?array
    {
        if (! $this->has('standar_dicek')) {
            return null;
        }

        $neraca = StandarDicentang::dari($this, $alat)
            ->map(fn (Standard $s): ?array => TabelStandarAnakTimbangan::timbanganDariSeri($s->serial_number))
            ->filter()
            ->pluck('nama')
            ->map(fn ($nama): string => (string) $nama)
            ->unique()
            ->values()
            ->all();

        return $neraca === [] ? null : $neraca;
    }

    /**
     * Alat request ini kalau profilnya Anak Timbangan, selain itu `null`.
     *
     * `equipment_id` dari body (simpan baru), atau alat sesi di rute (ubah).
     */
    private function alatAnakTimbangan(): ?Equipment
    {
        $alat = $this->alatRequest();

        return $alat !== null
            && app(CalibrationProfileRegistry::class)->untukAlat($alat) instanceof AnakTimbanganProfile
            ? $alat
            : null;
    }

    /**
     * Alat request ini: `equipment_id` dari body (simpan baru), atau alat sesi
     * di rute (ubah). `null` kalau tidak ada keduanya.
     */
    private function alatRequest(): ?Equipment
    {
        $sesi = $this->route('calibration');
        $alat = $this->filled('equipment_id')
            ? Equipment::find($this->integer('equipment_id'))
            : ($sesi instanceof CalibrationSession ? $sesi->equipment : null);

        return $alat instanceof Equipment ? $alat : null;
    }

    /**
     * Kolom `spesifikasi_alat` yang lahir dari centang Standard Used —
     * `CalibrationProfile::kolomDariCentang()` (load cell gaya, timbangan
     * piston). Tepat SATU baris dikenali = nilainya ditulis, menang atas
     * isian dropdown lama. Nol = isian lama dibiarkan (draft dan APK lama).
     * Lebih dari satu = dibiarkan juga; kirimannya ditolak validasi lewat
     * `masalahKolomDariCentang()`.
     */
    private function turunkanKolomDariCentang(): void
    {
        if (! $this->has('standar_dicek') || ($alat = $this->alatRequest()) === null) {
            return;
        }

        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);

        if ($profil->kolomDariCentang() === []) {
            return;
        }

        $spek = (array) $this->input('spesifikasi_alat', []);
        $berubah = false;

        foreach ($profil->nilaiDariCentang(StandarDicentang::dari($this, $alat)) as $jalur => $nilai) {
            if (count($nilai) === 1) {
                data_set($spek, $jalur, $nilai[0]);
                $berubah = true;
            }
        }

        if ($berubah) {
            $this->merge(['spesifikasi_alat' => $spek]);
        }
    }

    /**
     * Penanda per KEPING dari `measurements[]`, sudah dipetakan ke `titik_ke`:
     * `identitas` (No. Seri keping, `no_identitas`) dan `bintang` (nominal
     * `20*`, `bintang`). Masing-masing `null` kalau tidak satu baris pun membawa
     * kuncinya (klien lama — yang sudah tersimpan dibiarkan).
     *
     * Baris dihitung sebagai keping kalau salah satu peran ABBA-nya punya angka,
     * persis saringan `$adaPembacaan` di jalur simpan. Penanda di baris yang
     * tidak jadi keping dibuang bersama barisnya.
     *
     * @return array{identitas: array<int, string>|null, bintang: array<int, true>|null}
     */
    /**
     * Jumlah baris `measurements[]` yang punya angka di salah satu peran ABBA —
     * aturan "baris = keping" yang sama dengan [perKepingDariBaris].
     */
    private function jumlahKepingTerisi(): int
    {
        $jumlah = 0;

        foreach ((array) $this->input('measurements', []) as $b) {
            if (! is_array($b)) {
                continue;
            }

            foreach (AnakTimbanganMentah::PERAN_URUT as $peran) {
                foreach ((array) ($b[$peran] ?? []) as $nilai) {
                    if ($nilai !== null && $nilai !== '' && is_numeric($nilai)) {
                        $jumlah++;

                        continue 3;
                    }
                }
            }
        }

        return $jumlah;
    }

    private function perKepingDariBaris(): array
    {
        $baris = array_values((array) $this->input('measurements', []));
        $adaKunci = false;
        $adaKunciBintang = false;
        $hasil = [];
        $bintang = [];
        $titikKe = 0;

        foreach ($baris as $b) {
            if (! is_array($b)) {
                continue;
            }

            $adaKunci = $adaKunci || array_key_exists('no_identitas', $b);
            $adaKunciBintang = $adaKunciBintang || array_key_exists('bintang', $b);

            $adaPembacaan = false;
            foreach (AnakTimbanganMentah::PERAN_URUT as $peran) {
                foreach ((array) ($b[$peran] ?? []) as $nilai) {
                    if ($nilai !== null && $nilai !== '' && is_numeric($nilai)) {
                        $adaPembacaan = true;
                        break 2;
                    }
                }
            }

            if (! $adaPembacaan) {
                continue;
            }

            $titikKe++;
            $penanda = is_string($b['no_identitas'] ?? null) ? trim($b['no_identitas']) : '';

            if ($penanda !== '') {
                $hasil[$titikKe] = $penanda;
            }

            if (filter_var($b['bintang'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $bintang[$titikKe] = true;
            }
        }

        return [
            'identitas' => $adaKunci ? $hasil : null,
            'bintang' => $adaKunciBintang ? $bintang : null,
        ];
    }

    private function bakukanBlokSieve(): void
    {
        $spek = (array) $this->input('spesifikasi_alat', []);
        $blok = $spek['sieve'] ?? null;

        if (! is_array($blok)) {
            return;
        }

        $pertama = static fn (mixed $v): mixed => AngkaDesimal::bakukan(
            is_array($v) ? (array_values($v)[0] ?? null) : $v,
        );

        foreach (['nominal', 'jumlah_opening_total'] as $kunci) {
            if (array_key_exists($kunci, $blok)) {
                $blok[$kunci] = AngkaDesimal::bakukan($blok[$kunci]);
            }
        }

        if (isset($blok['opening']['baris']) && is_array($blok['opening']['baris'])) {
            $rata = [];

            foreach (array_values($blok['opening']['baris']) as $i => $b) {
                $b = (array) $b;
                $isi = [
                    'no' => is_numeric($b['titik_ukur'] ?? null) && (int) $b['titik_ukur'] > 0
                        ? (int) $b['titik_ukur']
                        : $i + 1,
                    'warp' => $pertama($b['warp'] ?? null),
                    'weft' => $pertama($b['weft'] ?? null),
                    'kawat' => $pertama($b['kawat'] ?? null),
                ];

                if ($isi['warp'] === null && $isi['weft'] === null && $isi['kawat'] === null) {
                    continue;
                }

                $rata[] = $isi;
            }

            $blok['opening'] = $rata;
        } elseif (is_array($blok['opening'] ?? null)) {
            $blok['opening'] = AngkaDesimal::bakukanDalam($blok['opening']);
        }

        if (isset($blok['frame']['baris']) && is_array($blok['frame']['baris'])) {
            $blok['frame'] = array_values(array_map(static fn ($b): array => [
                'diameter' => $pertama(((array) $b)['diameter'] ?? null),
                'tinggi' => $pertama(((array) $b)['tinggi'] ?? null),
            ], $blok['frame']['baris']));
        }

        $spek['sieve'] = $blok;
        $this->merge(['spesifikasi_alat' => $spek]);
    }

    /**
     * Ratakan deret tabel bentuk HP jadi deret angka datar.
     *
     * Bentuk yang datang dari `simpan_ke: 'spesifikasi_alat.…'`:
     *
     *     ['baris' => [['pembacaan' => [50.81, 50.82, 50.81]]]]
     *
     * Deret yang SUDAH datar dipakai apa adanya — jalur seeder & test lama
     * mengirimnya begitu, dan keduanya harus tetap jalan.
     *
     * Baris kedua dan seterusnya ikut DISAMBUNG, bukan dibuang: kertas yang ada
     * sekarang cuma punya satu baris, tapi revisi berikutnya yang menambahnya
     * tidak boleh kehilangan angkanya diam-diam.
     *
     * Yang bukan angka dilewati, bukan dibaca nol — satu kotak kosong yang
     * dipaksa `0.0` di antara tiga pembacaan diameter menarik rata-ratanya
     * turun sepertiga, dan `u_A` yang lahir dari situ salah tanpa satu pun
     * error.
     *
     * @param  array<int|string, mixed>  $nilai
     * @return list<float>
     */
    private static function ratakanDeretTabel(array $nilai): array
    {
        $mentah = isset($nilai['baris'])
            ? array_merge(...array_map(
                static fn ($b): array => array_values((array) (is_array($b) ? ($b['pembacaan'] ?? []) : [])),
                array_values((array) $nilai['baris']) ?: [[]],
            ))
            : array_values($nilai);

        return self::bersihkanDeretTabel($mentah);
    }

    /**
     * Buang kotak KOSONG dari deret hasil perataan tabel, dan jadikan yang angka
     * sebagai float. Isian yang BUKAN angka (`"NaN"`, `"Infinity"`, `"abc"`) TIDAK
     * dibuang diam-diam: dulu `is_numeric()` menyaringnya keluar sebelum validasi,
     * jadi `pra_evaluasi: ["NaN"]` diterima 201 dengan pembacaannya hilang (R2-8,
     * QA ronde 2). Sekarang ia tetap di deret dan ditolak aturan `numeric` (422).
     * Koma desimal (`"19,06"`) dibakukan lebih dulu, sama seperti kotak angka lain.
     *
     * @param  array<int, mixed>  $mentah
     * @return list<mixed>
     */
    private static function bersihkanDeretTabel(array $mentah): array
    {
        $hasil = [];

        foreach ($mentah as $v) {
            if ($v === null || (is_string($v) && trim($v) === '')) {
                continue;
            }

            $v = AngkaDesimal::bakukan($v);
            $hasil[] = is_numeric($v) ? (float) $v : $v;
        }

        return $hasil;
    }

    /**
     * Ratakan blok tingkat-sesi **Flowmeter** yang datang dari lembar HP.
     *
     * Dua tabel geometri pipa (`pipa_diameter`, `pipa_ketebalan`) menyatakan
     * tujuannya `spesifikasi_alat.flowmeter.…`, jadi HP mengirimnya sebagai
     * bentuk tabel bersarang. `FlowmeterMentah::blokSesi()` menunggu deret
     * angka datar.
     *
     * Tanpa perataan ini `deretAngka()` di sana memulangkan `[]` untuk
     * keduanya, `geometriPipa()` balik `null`, dan SETIAP titik diblokir dengan
     * alasan "diameter dan ketebalan pipa belum terisi" — padahal teknisi sudah
     * mengisinya. Alasannya kebaca, jadi ini bukan kegagalan sunyi; tapi dia
     * menahan sesi yang datanya lengkap.
     */
    private function bakukanBlokFlowmeter(): void
    {
        $spek = (array) $this->input('spesifikasi_alat', []);
        $blok = $spek['flowmeter'] ?? null;

        if (! is_array($blok)) {
            return;
        }

        $berubah = false;

        foreach (['diameter_pipa_mm', 'ketebalan_pipa_mm'] as $kunci) {
            $nilai = $blok[$kunci] ?? null;

            if (! is_array($nilai) || $nilai === []) {
                continue;
            }

            $spek['flowmeter'][$kunci] = self::ratakanDeretTabel($nilai);
            $berubah = true;
        }

        if ($berubah) {
            $this->merge(['spesifikasi_alat' => $spek]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    /**
     * Lembar alat yang dikirim ini dibaca per BLOK WAKTU (Timer/Stopwatch)?
     *
     * Dipanggil dari `rules()`, jadi `equipment_id` belum tervalidasi: yang
     * belum bisa dipastikan dijawab `false` — bentuk objeknya ditolak, persis
     * perilaku sebelum aturan ini ada. Menolak kiriman yang sah lebih baik
     * daripada menerima kiriman yang pembacaannya bakal dibuang diam-diam.
     */
    private function lembarBerblokWaktu(): bool
    {
        $id = $this->input('equipment_id');

        if (! is_numeric($id)) {
            return false;
        }

        $alat = Equipment::query()
            ->where('organization_id', $this->user()->organization_id)
            ->find((int) $id);

        return $alat !== null
            && app(CalibrationProfileRegistry::class)->untukAlat($alat)->butuhBlokWaktu();
    }

    /**
     * Aturan jumlah kotak `vol_suhu` per titik untuk alat request ini.
     *
     * Labu Ukur & Pipet Volume (workbook Rev.7) menerima 3 ATAU 6 — enam =
     * awal & akhir tiap ulangan, urut X1 awal, X1 akhir, X2 awal, X2 akhir,
     * X3 awal, X3 akhir (`INPUT DATA!H39:M39`). Sumbernya satu:
     * `VolumetricGlasswareProfile::jumlahBacaanSuhuDiterima()`, yang juga
     * dibaca jalur simpan dan kalkulator.
     *
     * Dipanggil dari `rules()`, jadi `equipment_id` belum tervalidasi: alat
     * yang belum bisa dipastikan (tidak ada, milik lab lain, bukan
     * Volumetric) dijawab `size:3` — persis aturan sebelum ini ada.
     */
    private function aturanJumlahSuhuVolumetric(): string|\Closure
    {
        $diterima = [VolumetricGlasswareCalculator::PENGULANGAN];
        $id = $this->input('equipment_id');

        if (is_numeric($id)) {
            $alat = Equipment::query()
                ->where('organization_id', $this->user()->organization_id)
                ->find((int) $id);
            $profil = $alat === null ? null : app(CalibrationProfileRegistry::class)->untukAlat($alat);

            if ($profil instanceof VolumetricGlasswareProfile) {
                $diterima = $profil->jumlahBacaanSuhuDiterima();
            }
        }

        if ($diterima === [VolumetricGlasswareCalculator::PENGULANGAN]) {
            return 'size:'.VolumetricGlasswareCalculator::PENGULANGAN;
        }

        return function (string $atribut, mixed $nilai, \Closure $gagal) use ($diterima): void {
            if (is_array($nilai) && ! in_array(count($nilai), $diterima, true)) {
                $gagal(sprintf(
                    'Suhu air diisi %s kotak per titik: tiga (satu per ulangan) atau enam (awal & akhir tiap '
                    .'ulangan, urut X1 awal, X1 akhir, X2 awal, X2 akhir, X3 awal, X3 akhir). Yang terkirim %d.',
                    implode(' atau ', $diterima),
                    count($nilai),
                ));
            }
        };
    }

    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        // Bentuk objek {jam,menit,detik,milidetik} cuma sah di lembar yang
        // memang dibaca per BLOK WAKTU. Dibuka buat semua alat, lembar
        // Thermocouple yang mengirim bentuk itu diterima 200 lalu pembacaannya
        // dibuang diam-diam — teknisi kehilangan seluruh lembarnya tanpa satu
        // pun pesan. Lihat docblock `PenunjukanWaktu`.
        $bolehObjekWaktu = $this->lembarBerblokWaktu();

        $aturan = [
            'equipment_id' => [
                'required',
                Rule::exists('equipments', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],

            // Item order alat ini, bila klien sudah tahu. Tanpa ini server memilih sendiri
            // (`PenautanSesiKeOrder`). Hanya dibaca saat membuat sesi (POST).
            ...($this->isMethod('POST')
                ? ['order_item_id' => ['sometimes', 'nullable', 'integer', new ItemOrderMilikAlat($organizationId)]]
                : []),

            // "7. Satuan Refracto" — satu-satunya kolom lembar kerja yang nulis
            // balik ke DATA MASTER alat (`equipments.satuan`), bukan ke sesinya.
            //
            // Bukan kemewahan: satu refractometer fisik bisa dipindah antara
            // skala n20D & °Brix, dan RefractometerProfile milih koefisien suhu
            // (0,00045/°C vs 0,07/°C) sama komponen CMC dari kolom itu. Teknisi
            // yang mindahin skalanya di lapangan tapi nggak bisa nyatetnya bikin
            // pembacaan °Brix dikoreksi pakai koefisien n20D — meleset 155 kali,
            // tanpa satu pun error.
            //
            // Mobile cuma ngirim ini buat lembar yang PUNYA kolomnya, jadi sesi
            // pH/Turbidimeter/Chlorine nggak pernah nyentuh satuan alatnya.
            'equipment_satuan' => ['sometimes', 'nullable', 'string', 'max:50'],
            // Ketidakpastian standar acuan itu komponen Type B terbesar. DULUNYA
            // wajib — sekarang boleh kosong, ngikutin lembar kerja: teknisi di
            // lapangan boleh ngirim lembar yang belum lengkap. Konsekuensinya
            // titik tanpa standar NGGAK dihitung ketidakpastiannya (lihat
            // CalibrationController::isiUlangPengukuran), dan sertifikatnya
            // ketahan di validasi admin — bukan angka ngasal yang terbit.
            'standard_id' => [
                'nullable',
                Rule::exists('standards', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
            // Draft boleh disimpen sebelum tanggalnya kepikiran; begitu dikirim
            // buat approval, tanggal kalibrasi wajib ada — itu identitas
            // pekerjaannya, bukan detail tambahan.
            'tanggal_kalibrasi' => [
                $this->disimpanSebagaiDraft() ? 'nullable' : 'required',
                'date', 'before_or_equal:today',
            ],
            // Cuma nyampe sini kalau yang ngirim admin — kiriman teknisi udah
            // dibuang di prepareForValidation().
            'nomor_order' => ['sometimes', 'nullable', 'string', 'max:100'],
            'calibration_method_id' => [
                'sometimes', 'nullable',
                Rule::exists('calibration_methods', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
            'thermohygro_standard_id' => [
                'sometimes', 'nullable',
                Rule::exists('standards', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
            'suhu_ketidakpastian' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'kelembaban_ketidakpastian' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // Tanggal alat diterima dari customer — logisnya nggak setelah
            // tanggal kalibrasinya sendiri.
            'tanggal_terima' => ['sometimes', 'nullable', 'date', 'before_or_equal:tanggal_kalibrasi'],

            // UUID yang mobile generate sekali per submission — kalau request-nya
            // di-retry (mis. sinyal putus pas nunggu respons) dengan key yang
            // sama, backend balikin sesi yang udah ada, bukan bikin dobel.
            // Opsional & backward-compatible: mobile lama yang belum kirim ini
            // tetap jalan seperti biasa (lihat CalibrationController::store()).
            'client_request_id' => ['sometimes', 'nullable', 'uuid'],
            // `ocr` disimpen buat kompatibilitas app lama; sumber baru dari
            // kamera adalah `ai_vision` (Claude Vision di server, ganti OCR).
            'input_method' => ['sometimes', Rule::in(['manual', 'ocr', 'ai_vision'])],
            'lokasi' => ['sometimes', Rule::in(['lab', 'onsite'])],
            // Nama tempat buat sesi `onsite` — yang tercetak `Insitu (PT. Niaga Contoh)`.
            'lokasi_nama' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Ruangan lab tempat sesi dikerjain — jadi "Calibration Location"
            // di sertifikat. Kosong buat sesi onsite.
            'room_id' => [
                'sometimes', 'nullable',
                Rule::exists('rooms', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
            'suhu_ruang' => ['nullable', 'numeric', 'between:-50,150'],
            'kelembaban' => ['nullable', 'numeric', 'between:0,100'],
            // "Env. Condition" di lembar kerja dicatat dua kali: awal & akhir
            // kerja. Semua opsional — thermohygro-nya nggak selalu ada di
            // lokasi pelanggan.
            'suhu_awal' => ['sometimes', 'nullable', 'numeric', 'between:-50,150'],
            'suhu_akhir' => ['sometimes', 'nullable', 'numeric', 'between:-50,150'],
            'kelembaban_awal' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'kelembaban_akhir' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            // Tekanan udara ruangan, parameter lingkungan KETIGA (kolomnya ada
            // sejak migrasi 2026_08_20_100000, satuannya **hPa**).
            //
            // Sampai 18 Sep 2026 dia tidak punya aturan sama sekali: Gas
            // Detector cuma membacanya dari request untuk komponen budgetnya,
            // jadi angkanya tidak pernah sampai database dan hitung ulang sesi
            // Gas Detector kehilangan Δ tekanan tanpa satu pun error. Hydrometer
            // tidak bisa hidup begitu — densitas udaranya lahir dari tekanan,
            // dan tanpa nilai tersimpan tiap titik pulang "belum dihitung" di
            // setiap approve.
            //
            // Batas 300-1100 hPa: 300 di bawah tekanan puncak Everest, 1100 di
            // atas rekor permukaan laut tertinggi yang pernah tercatat. Yang
            // dijaga salah satuan — kPa (93,3) dan Pa (93315) dua-duanya jatuh
            // di luar pita dan keduanya menggeser densitas udara ~10× tanpa
            // gejala.
            'tekanan_awal' => ['sometimes', 'nullable', 'numeric', 'between:'.self::TEKANAN_MIN_HPA.','.self::TEKANAN_MAKS_HPA],
            'tekanan_akhir' => ['sometimes', 'nullable', 'numeric', 'between:'.self::TEKANAN_MIN_HPA.','.self::TEKANAN_MAKS_HPA],
            // Kolom `Time` di tabel yang sama (lembar Spectrophotometer
            // SIDIK-FM-CAL-0511_Rev.5). `H:i:s` ikut diterima karena itu bentuk
            // yang dipulangkan kolom `time` MySQL — draft yang dibuka lagi lalu
            // dikirim balik apa adanya nggak boleh ditolak.
            'waktu_awal' => ['sometimes', 'nullable', 'date_format:H:i,H:i:s'],
            'waktu_akhir' => ['sometimes', 'nullable', 'date_format:H:i,H:i:s'],
            // Kolom "Catatan:" di lembar kerja.
            'catatan_teknisi' => ['sometimes', 'nullable', 'string', 'max:2000'],

            // Identitas alat & pemilik yang DIKETIK TEKNISI dari badan alat /
            // surat jalan (lembar kerja poin 3-5 & OWNER 1-2). Bukan field
            // admin: yang megang alat fisiknya teknisi. Semuanya opsional —
            // lembar kerja boleh dikirim belum lengkap.
            'alat_model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'alat_serial_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'alat_merk' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Rentang ukur / kapasitas / resolusi yang DIBACA teknisi dari
            // badan alat. Kuncinya datang dari bentuk lembar kerja; nilainya
            // teks apa adanya (`0-100`, `0,001`) karena yang tercetak di
            // sertifikat juga teks, bukan hasil hitung.
            'spesifikasi_alat' => ['sometimes', 'nullable', 'array'],
            // Kebanyakan kunci di sini teks pendek. TIGA kunci milik lembar
            // Timbangan isinya BLOK — keterulangan (2 kapasitas × 10
            // pengulangan × 2 angka), eksentrisitas (5 posisi), histeresis
            // (2 deret × 8). Ketiganya besaran tingkat-SESI yang nggak punya
            // `titik_ke`, jadi nggak bisa lewat `measurements`.
            //
            // Aturan `string|max:64` yang lama nolak ketiganya dengan 422 —
            // dan yang ketolak bukan cuma bloknya, tapi SELURUH sesi. Ketangkap
            // `TimbanganSesiTest` waktu jalur simpannya pertama kali diadu ke
            // endpoint beneran; sebelum itu jalur simpan Timbangan mustahil
            // dipakai dari HP tanpa satu pun test merah.
            'spesifikasi_alat.*' => ['nullable', $this->spekBolehBerbentukBlok()],
            // Batas ukuran tiap blok — bukan metrologi, tapi beban. Tanpa ini
            // satu request bisa nitip array sebesar apa pun ke kolom JSON.
            'spesifikasi_alat.keterulangan' => ['sometimes', 'nullable', 'array', 'max:4'],
            'spesifikasi_alat.eksentrisitas' => ['sometimes', 'nullable', 'array', 'max:4'],
            'spesifikasi_alat.histeresis' => ['sometimes', 'nullable', 'array', 'max:4'],
            // Dua blok CATATAN — tidak dibaca kalkulator mana pun, tapi tetap
            // wajib punya tempat: teknisi mengisinya dari kertas, dan isian
            // yang tidak punya tempat simpan hilang tanpa satu pun error.
            // Batasnya menghitung kunci TINGKAT ATAS: `scale_observation` punya
            // TIGA — dua tahap (`sebelum_adjustment`, `sesudah_adjustment`)
            // plus `sd_tahun_lalu` yang berdiri sendiri di bawahnya di kertas.
            // `effect_of_tare` lima kotak datar.
            //
            // Sempat `max:2` sesudah kotak SD ditambah, dan akibatnya bukan
            // kotak itu yang ditolak melainkan SELURUH sesi — 422 buat semua
            // yang kebetulan mengisinya.
            'spesifikasi_alat.scale_observation' => ['sometimes', 'nullable', 'array', 'max:3'],
            'spesifikasi_alat.effect_of_tare' => ['sometimes', 'nullable', 'array', 'max:5'],
            // Blok Micrometer: empat kunci tingkat atas (satuan, kapasitas,
            // resolusi, deret pra-evaluasi). Batasnya dilonggarkan ke 12 supaya
            // kunci kelima yang menyusul tidak menolak SELURUH sesi —
            // kesalahan yang sudah kejadian pada `scale_observation`.
            'spesifikasi_alat.micrometer' => ['sometimes', 'nullable', 'array', 'max:12'],
            'spesifikasi_alat.micrometer.pra_evaluasi' => ['sometimes', 'nullable', 'array', 'max:20'],
            'spesifikasi_alat.micrometer.pra_evaluasi.*' => ['nullable', 'numeric'],
            // Satuan alat MEMILIH faktor konversi ke mm, jadi nilainya dibatasi
            // ke daftar yang dikenal — bukan teks bebas. Satuan yang tidak
            // dikenal jatuh ke faktor 1,0 dan angkanya salah diam-diam.
            'spesifikasi_alat.micrometer.satuan' => ['sometimes', 'nullable', 'string', 'in:mm,inch,µm'],
            'spesifikasi_alat.micrometer.kapasitas_mm' => ['sometimes', 'nullable', 'numeric'],
            'spesifikasi_alat.micrometer.resolusi_mm' => ['sometimes', 'nullable', 'numeric'],
            // Note sertifikat (Tahap B2): kondisi muka ukur, dua pilihan.
            // Kotak Class/Permitted Error sertifikat piston/dispensett/buret digital (Tahap B2).
            'spesifikasi_alat.piston.kelas_toleransi' => ['sometimes', 'nullable', 'string', 'max:40'],
            'spesifikasi_alat.micrometer.kerataan_muka_ukur' => ['sometimes', 'nullable', 'string', 'in:baik,buruk'],
            'spesifikasi_alat.micrometer.kesejajaran_muka_ukur' => ['sometimes', 'nullable', 'string', 'in:baik,buruk'],
            // Blok Height Gauge: enam kunci tingkat atas (satuan, kapasitas,
            // resolusi, paralelisme, blok Evaluation, kerataan muka ukur).
            // Batasnya dilonggarkan ke 12 dengan alasan yang sama seperti
            // `micrometer`: kunci ketujuh yang menyusul tidak boleh menolak
            // SELURUH sesi.
            // Blok Flowmeter: sebelas kunci tingkat atas. Tanpa aturan ini
            // `spesifikasi_alat.*` jatuh ke penjaga "harus teks, bukan objek"
            // dan SELURUH sesi Flowmeter dari HP ditolak 422 — teknisi nggak
            // bisa mengirim lembar yang datanya lengkap.
            //
            // Batasnya 16, bukan 11: kunci berikutnya yang menyusul (liner,
            // path configuration lanjutan) nggak boleh menolak seluruh sesi.
            // Alasannya sama seperti `micrometer` & `height_gauge`.
            'spesifikasi_alat.flowmeter' => ['sometimes', 'nullable', 'array', 'max:16'],
            // `mode` yang menentukan budgetnya 8 komponen atau 9. Dibatasi ke
            // dua yang sah — mode yang nggak dikenal bikin
            // `FlowmeterMentah::blokSesi()` balik null dan seluruh titiknya
            // pulang "belum dihitung", sementara mode yang SALAH menerbitkan
            // budget generasi yang keliru tanpa satu pun penanda.
            'spesifikasi_alat.flowmeter.mode' => ['sometimes', 'nullable', 'string', 'in:totalizer,flowrate'],
            // Satuan MENGALIKAN seluruh pembacaan (`m3/h` vs `LPM` beda
            // 16,67x). Daftarnya gabungan kedua varian; yang nggak cocok dengan
            // mode-nya ditolak di `TabelStandarFlowmeter::faktorSatuan()`
            // dengan alasan yang kebaca.
            'spesifikasi_alat.flowmeter.satuan' => [
                'sometimes', 'nullable', 'string',
                'in:L,m3,usg,ml,kg,LPM,m3/h,usg/min,m3/min,kg/h,kg/min',
            ],
            'spesifikasi_alat.flowmeter.volume_pipa_l' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'spesifikasi_alat.flowmeter.kapasitas' => ['sometimes', 'nullable', 'numeric'],
            'spesifikasi_alat.flowmeter.resolusi' => ['sometimes', 'nullable', 'numeric'],
            // Geometri pipa: dari keduanya lahir `u_A`, dan salah satunya
            // kosong bikin DUA komponen budget lenyap sekaligus. Bentuk tabel
            // bersarang dari HP sudah diratakan `bakukanBlokFlowmeter()`
            // sebelum sampai sini.
            'spesifikasi_alat.flowmeter.diameter_pipa_mm' => ['sometimes', 'nullable', 'array', 'max:10'],
            'spesifikasi_alat.flowmeter.diameter_pipa_mm.*' => ['nullable', 'numeric'],
            'spesifikasi_alat.flowmeter.ketebalan_pipa_mm' => ['sometimes', 'nullable', 'array', 'max:10'],
            'spesifikasi_alat.flowmeter.ketebalan_pipa_mm.*' => ['nullable', 'numeric'],
            'spesifikasi_alat.flowmeter.material_pipa' => ['sometimes', 'nullable', 'string', 'max:120'],
            'spesifikasi_alat.flowmeter.jenis_fluida' => ['sometimes', 'nullable', 'string', 'max:120'],
            // SATU pilihan, bukan tiga centang — tiga boolean yang saling
            // meniadakan nggak bisa divalidasi, dan kertasnya sendiri mencetak
            // ketiganya berdampingan.
            'spesifikasi_alat.flowmeter.path_configuration' => ['sometimes', 'nullable', 'string', 'in:Z,V,W'],
            'spesifikasi_alat.flowmeter.liner_material' => ['sometimes', 'nullable', 'string', 'max:120'],
            'spesifikasi_alat.flowmeter.liner_ketebalan_mm' => ['sometimes', 'nullable', 'numeric'],
            // Blok Dial Indicator: satuan, kapasitas, resolusi, Evaluation, dan
            // balok ukurnya. Seluruh budget lahir dari sini — tanpa tempat simpan
            // yang sah, blok dari HP jatuh ke penjaga "harus teks" dan sesinya 422.
            'spesifikasi_alat.dial_indicator' => ['sometimes', 'nullable', 'array', 'max:12'],
            'spesifikasi_alat.dial_indicator.satuan' => ['sometimes', 'nullable', 'string', 'in:mm,inch,µm'],
            'spesifikasi_alat.dial_indicator.kapasitas_mm' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.dial_indicator.resolusi_mm' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.dial_indicator.pra_evaluasi' => ['sometimes', 'nullable', 'array', 'max:20'],
            'spesifikasi_alat.dial_indicator.pra_evaluasi.*' => ['nullable', 'numeric'],
            'spesifikasi_alat.dial_indicator.balok_pra_evaluasi' => ['sometimes', 'nullable', 'array', 'max:6'],
            'spesifikasi_alat.dial_indicator.balok_pra_evaluasi.*' => ['nullable', 'numeric', 'gt:0'],
            // Blok Sieve Mesh — tanpa ini seluruh sesi dari HP ditolak 422.
            'spesifikasi_alat.sieve' => ['sometimes', 'nullable', 'array', 'max:12'],
            'spesifikasi_alat.sieve.tipe' => ['sometimes', 'nullable', 'string', 'in:compliance,inspection,calibration'],
            'spesifikasi_alat.sieve.satuan' => ['sometimes', 'nullable', 'string', 'in:mm,inch,µm'],
            'spesifikasi_alat.sieve.nominal' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.sieve.standar_dipakai' => ['sometimes', 'nullable', 'string', 'in:caliper,mikroskop'],
            'spesifikasi_alat.sieve.jumlah_opening_total' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            // 100 opening = batas atas ASTM E11 untuk sampel per sieve. `distinct`:
            // dua baris bernomor sama saling menimpa di deret per nomor opening.
            'spesifikasi_alat.sieve.opening' => ['sometimes', 'nullable', 'array', 'max:100'],
            'spesifikasi_alat.sieve.opening.*.no' => ['required_with:spesifikasi_alat.sieve.opening', 'integer', 'min:1', 'max:100', 'distinct'],
            'spesifikasi_alat.sieve.opening.*.warp' => ['nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.sieve.opening.*.weft' => ['nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.sieve.opening.*.kawat' => ['nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.sieve.frame' => ['sometimes', 'nullable', 'array', 'max:10'],
            'spesifikasi_alat.sieve.frame.*.diameter' => ['nullable', 'numeric'],
            'spesifikasi_alat.sieve.frame.*.tinggi' => ['nullable', 'numeric'],
            // Blok Jangka Sorong. Tiga tabel tingkat-sesi boleh datang datar ATAU
            // cerminan tabel HP (`{baris: [...]}`) — `JangkaSorongMentah::blokSesi()`
            // membaca keduanya, jadi di sini cukup `array`.
            'spesifikasi_alat.jangka_sorong' => ['sometimes', 'nullable', 'array', 'max:12'],
            'spesifikasi_alat.jangka_sorong.pra_evaluasi_outside' => ['sometimes', 'nullable', 'array', 'max:20'],
            'spesifikasi_alat.jangka_sorong.pra_evaluasi_inside' => ['sometimes', 'nullable', 'array', 'max:20'],
            'spesifikasi_alat.jangka_sorong.kesejajaran' => ['sometimes', 'nullable', 'array', 'max:10'],
            // mm & inch saja — `Satuan_Caliper` master tidak punya µm.
            'spesifikasi_alat.jangka_sorong.satuan' => ['sometimes', 'nullable', 'string', 'in:mm,inch'],
            'spesifikasi_alat.jangka_sorong.kapasitas_mm' => ['sometimes', 'nullable', 'numeric'],
            'spesifikasi_alat.jangka_sorong.resolusi_mm' => ['sometimes', 'nullable', 'numeric'],
            'spesifikasi_alat.jangka_sorong.kerataan_muka_ukur' => ['sometimes', 'nullable', 'string', 'in:baik,buruk'],
            // Deret titik tiga tabel — nominalnya TIDAK diterima dari HP (dipatok
            // `JangkaSorongProfile::barisPraCetak()`).
            'measurements.*.js_outside' => ['sometimes', 'nullable', 'array', 'max:10'],
            'measurements.*.js_outside.*' => ['nullable', 'numeric'],
            'measurements.*.js_inside' => ['sometimes', 'nullable', 'array', 'max:10'],
            'measurements.*.js_inside.*' => ['nullable', 'numeric'],
            'measurements.*.js_depth' => ['sometimes', 'nullable', 'array', 'max:10'],
            'measurements.*.js_depth.*' => ['nullable', 'numeric'],
            // --- Hydrometer (lampiran LK-285-IDN no. 25) -------------------
            //
            // Semua angkanya punya aturan `numeric` sendiri, bukan cuma
            // `array`: massa 4 desimal & suhu 1 desimal masuk rumus Cuckow, dan
            // string yang lolos ke situ dibaca `(float)` jadi 0 tanpa satu pun
            // error — densitasnya tetap terbit.
            'spesifikasi_alat.hydrometer' => ['sometimes', 'nullable', 'array', 'max:12'],
            // Toggle varian rumus. BUKAN disimpulkan dari `beban_tambahan`
            // kosong: itu tidak bisa membedakan "tidak perlu sinker" dari "lupa
            // mengisi sinker", dan yang kedua terbit dengan rumus yang salah.
            // `ya`/`tidak` (dropdown lembar kerja HP) atau boolean asli
            // (seeder, test, klien lain). Bukan teks bebas: lihat
            // `HydrometerMentah::pakaiBebanTambahan()`.
            'spesifikasi_alat.hydrometer.pakai_beban_tambahan' => [
                'sometimes', 'nullable', 'in:ya,tidak,true,false,1,0',
            ],
            'spesifikasi_alat.hydrometer.beban_tambahan' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.hydrometer.massa_udara' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.hydrometer.tegangan_permukaan' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.hydrometer.satuan_tegangan' => ['sometimes', 'nullable', 'string', 'in:dyne/cm,mN/m,N/m'],
            // `tr` DIBATASI ke daftar yang lazim tertera di hydrometer
            // (`PERHITUNGAN!AE39` master). Teks bebas berisiko salah ketik yang
            // menggeser seluruh koreksi tanpa gejala.
            'spesifikasi_alat.hydrometer.suhu_acuan_alat' => ['sometimes', 'nullable', 'numeric', 'in:15,20,27.5'],
            'spesifikasi_alat.hydrometer.suhu_acuan_faktor' => ['sometimes', 'nullable', 'numeric'],
            // TEPAT tiga ukuran — `D_max − D_min` jadi komponen ketidakpastian,
            // dan dua ukuran membuat komponen itu tidak sah.
            'spesifikasi_alat.hydrometer.diameter_stem' => ['sometimes', 'nullable', 'array', 'size:3'],
            'spesifikasi_alat.hydrometer.diameter_stem.*' => ['required', 'numeric', 'gt:0'],
            'spesifikasi_alat.hydrometer.resolusi' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.hydrometer.satuan_densitas' => ['sometimes', 'nullable', 'string', 'in:g/ml,kg/m3'],
            // Dua deret per titik, TEPAT tiga ulangan masing-masing. Pembagi
            // (√3) dan derajat kebebasan (n−1 = 2) komponen pertama budget
            // mengandaikan n = 3; empat ulangan lolos diam-diam dengan pembagi
            // yang salah.
            // `nullable` di dalam deret, SEJAJAR dengan jalur datar
            // `measurements.*.pembacaan.*` — bukan `required`.
            //
            // HP mengirim sel yang belum diisi sebagai `null` DI POSISINYA
            // (`deret.any((x) => x != null)`), supaya kolom ke-3 yang kosong
            // tidak menggeser kolom ke-4 naik. Dengan `required`, teknisi yang
            // baru menimbang dua kali — neracanya belum stabil — kena **422**
            // berbunyi "measurements.0.hydro_massa.2 field is required", nama
            // yang tidak ada di kertas kerjanya, dan draftnya tidak bisa
            // disimpan sampai ketiga kolomnya lengkap.
            //
            // Yang menahan titik separuh-jadi tetap ada dan jauh lebih kebaca:
            // gerbang di `CalibrationController::susunBlokHydrometer()` yang
            // berbunyi "Titik ke-N butuh tepat 3 kali timbang DAN 3 kali baca
            // suhu; yang terkirim X massa & Y suhu", dan menaruh titiknya di
            // `belum_dipetakan` alih-alih menolak seluruh kiriman. Dengan
            // `required`, cabang ramah itu TIDAK PERNAH tercapai dari HP.
            //
            // `size:3` di deretnya tetap: yang dijaga di situ POSISI kolomnya,
            // bukan keterisiannya.
            'measurements.*.hydro_massa' => ['sometimes', 'nullable', 'array', 'size:3'],
            'measurements.*.hydro_massa.*' => ['nullable', 'numeric'],
            'measurements.*.hydro_suhu' => ['sometimes', 'nullable', 'array', 'size:3'],
            'measurements.*.hydro_suhu.*' => ['nullable', 'numeric'],
            // Flowmeter: dulu tanpa aturan sama sekali (`KontrakLembarSemuaAlatTest`).
            // Sengaja LONGGAR — cuma "harus deret": Flowrate mengirim deret
            // BERSARANG (ulangan × durasi, lihat `FlowmeterMentah`), dan
            // aturan isi yang terlalu ketat mematahkan lembar yang sudah jalan.
            ...array_fill_keys(array_map(
                static fn (string $peran): string => "measurements.*.{$peran}",
                [
                    FlowmeterMentah::PERAN_UUT, FlowmeterMentah::PERAN_STD,
                    FlowmeterMentah::PERAN_SUHU_AWAL, FlowmeterMentah::PERAN_SUHU_AKHIR,
                    FlowmeterMentah::PERAN_DENSITAS, FlowmeterMentah::PERAN_BERAT_ISI,
                    FlowmeterMentah::PERAN_BERAT_KOSONG, FlowmeterMentah::PERAN_WAKTU,
                ],
            ), ['sometimes', 'nullable', 'array']),
            // --- Volumetric Glassware (lampiran no. 13, 17-21) -------------
            //
            // Tiga deret per titik, TEPAT tiga ulangan — pembagi √3 dan
            // derajat kebebasan komponen keterulangan mengandaikan n = 3.
            // `nullable` di dalam deret dengan alasan yang sama seperti
            // Hydrometer di atas: HP mengirim sel kosong sebagai `null` di
            // posisinya, dan draft yang belum lengkap harus tetap tersimpan.
            // Deret yang tidak lengkap DITOLAK di `susunBlokVolumetric()`
            // dengan alasan yang kebaca, bukan dengan 422.
            // Empat deret posisi lembar GAYA. `size:3` bukan kelonggaran:
            // tiap posisi TEPAT tiga replikat, dan empat posisi x tiga = dua
            // belas yang diasumsikan divisor pengulangan di budget. Jumlah yang
            // lain ditolak di sini supaya pesannya menyebut kotak mana, bukan
            // baru ketahuan waktu dihitung sebagai "titik belum lengkap".
            'measurements.*.gaya_pos_0' => ['sometimes', 'nullable', 'array', 'size:'.M::REPLIKAT],
            'measurements.*.gaya_pos_0.*' => ['nullable', 'numeric'],
            'measurements.*.gaya_pos_90' => ['sometimes', 'nullable', 'array', 'size:'.M::REPLIKAT],
            'measurements.*.gaya_pos_90.*' => ['nullable', 'numeric'],
            'measurements.*.gaya_pos_180' => ['sometimes', 'nullable', 'array', 'size:'.M::REPLIKAT],
            'measurements.*.gaya_pos_180.*' => ['nullable', 'numeric'],
            'measurements.*.gaya_pos_270' => ['sometimes', 'nullable', 'array', 'size:'.M::REPLIKAT],
            'measurements.*.gaya_pos_270.*' => ['nullable', 'numeric'],
            // Proving Ring: beban naik & turun. Dulu tanpa aturan sama sekali —
            // deretnya lolos tanpa pemeriksaan bentuk. Dijaga
            // `KontrakLembarSemuaAlatTest`.
            'measurements.*.'.M::PERAN_UP => ['sometimes', 'nullable', 'array', 'size:'.M::REPLIKAT],
            'measurements.*.'.M::PERAN_UP.'.*' => ['nullable', 'numeric'],
            'measurements.*.'.M::PERAN_DOWN => ['sometimes', 'nullable', 'array', 'size:'.M::REPLIKAT],
            'measurements.*.'.M::PERAN_DOWN.'.*' => ['nullable', 'numeric'],
            // Tekanan: tepat tiga bacaan standar per arah. Kurang dari itu tidak
            // ditolak DI SINI (draft boleh setengah jadi) — profilnya menahan
            // titiknya dengan alasan yang kebaca. Lebih dari tiga ditolak: tidak
            // ada kotak keempat di kertas FM-0507.
            'measurements.*.'.TekananMentah::PERAN_UP => ['sometimes', 'nullable', 'array', 'max:'.TekananCalculator::PENGULANGAN],
            'measurements.*.'.TekananMentah::PERAN_UP.'.*' => ['nullable', 'numeric'],
            'measurements.*.'.TekananMentah::PERAN_DOWN => ['sometimes', 'nullable', 'array', 'max:'.TekananCalculator::PENGULANGAN],
            'measurements.*.'.TekananMentah::PERAN_DOWN.'.*' => ['nullable', 'numeric'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI => ['sometimes', 'nullable', 'array', 'max:12'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.varian' => [
                'sometimes', 'nullable', 'string', 'in:'.implode(',', TabelStandarTekanan::VARIAN),
            ],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.satuan' => ['sometimes', 'nullable', 'string', 'max:10'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.tampilan' => [
                'sometimes', 'nullable', 'string', 'in:'.TekananMentah::TAMPILAN_ANALOG.','.TekananMentah::TAMPILAN_DIGITAL,
            ],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.rasio_jarum' => [
                'sometimes', 'nullable', 'string', 'in:'.implode(',', TekananMentah::RASIO_JARUM),
            ],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.resolusi' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.kapasitas' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.media' => ['sometimes', 'nullable', 'integer', 'in:1,2,3'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.tinggi_standar' => ['sometimes', 'nullable', 'numeric'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.tinggi_uut' => ['sometimes', 'nullable', 'numeric'],
            'spesifikasi_alat.'.TekananMentah::KUNCI_SESI.'.beda_tinggi' => ['sometimes', 'nullable', 'numeric'],
            // Piston volume: sebelas massa kumulatif (M0..M10) & dua suhu air
            // per titik. Lebih dari itu tidak punya kotak di kertas FM-0528/0529.
            'measurements.*.'.PistonVolumeMentah::PERAN_KUMULATIF => ['sometimes', 'nullable', 'array', 'max:11'],
            'measurements.*.'.PistonVolumeMentah::PERAN_KUMULATIF.'.*' => ['nullable', 'numeric', 'gte:0'],
            'measurements.*.'.PistonVolumeMentah::PERAN_SUHU_AIR => ['sometimes', 'nullable', 'array', 'max:2'],
            'measurements.*.'.PistonVolumeMentah::PERAN_SUHU_AIR.'.*' => ['nullable', 'numeric'],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI => ['sometimes', 'nullable', 'array', 'max:8'],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI.'.keluarga' => ['sometimes', 'nullable', 'string', 'in:fixed,graduated'],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI.'.satuan' => ['sometimes', 'nullable', 'string', 'in:ml,µl'],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI.'.sub_jenis' => [
                'sometimes', 'nullable', 'string', 'in:single_stroke,multi_stroke,motor_driven,hand_driven',
            ],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI.'.kapasitas' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI.'.timbangan' => ['sometimes', 'nullable', 'string', 'max:60'],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI.'.penguapan' => ['sometimes', 'nullable', 'array', 'max:3'],
            'spesifikasi_alat.'.PistonVolumeMentah::KUNCI_SESI.'.penguapan.*' => ['nullable', 'numeric'],
            'measurements.*.vol_kosong' => ['sometimes', 'nullable', 'array', 'size:3'],
            'measurements.*.vol_kosong.*' => ['nullable', 'numeric', 'gte:0'],
            'measurements.*.vol_isi' => ['sometimes', 'nullable', 'array', 'size:3'],
            'measurements.*.vol_isi.*' => ['nullable', 'numeric', 'gt:0'],
            // Suhu air: tepat 3 (satu per ulangan) — kecuali Labu Ukur & Pipet
            // Volume (workbook Rev.7) yang juga menerima 6: awal & akhir tiap
            // ulangan, `INPUT DATA!H39:M39`. Profil lain tetap `size:3` persis.
            'measurements.*.vol_suhu' => ['sometimes', 'nullable', 'array', $this->aturanJumlahSuhuVolumetric()],
            'measurements.*.vol_suhu.*' => ['nullable', 'numeric'],
            'spesifikasi_alat.volumetric' => ['sometimes', 'nullable', 'array', 'max:8'],
            // Kelas DIBATASI A/B: cuma dua itu yang punya γ di master, dan γ
            // yang salah menggeser seluruh V20 tanpa error.
            'spesifikasi_alat.volumetric.kelas' => ['sometimes', 'nullable', 'string', 'in:A,B,a,b'],
            'spesifikasi_alat.volumetric.toleransi_ml' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.volumetric.resolusi_ml' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'spesifikasi_alat.volumetric.kapasitas_ml' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            // Nama neraca dicocokkan ke tabel PER KELUARGA di profil — neraca
            // yang bukan milik lembarnya ditahan di sana dengan alasan kebaca.
            'spesifikasi_alat.volumetric.neraca' => ['sometimes', 'nullable', 'string', 'max:100'],
            'spesifikasi_alat.height_gauge' => ['sometimes', 'nullable', 'array', 'max:12'],
            'spesifikasi_alat.height_gauge.pra_evaluasi' => ['sometimes', 'nullable', 'array', 'max:20'],
            'spesifikasi_alat.height_gauge.pra_evaluasi.*' => ['nullable', 'numeric'],
            'spesifikasi_alat.height_gauge.paralelisme' => ['sometimes', 'nullable', 'array', 'max:10'],
            'spesifikasi_alat.height_gauge.paralelisme.*' => ['nullable', 'numeric'],
            // Satuan alat MEMILIH faktor konversi ke mm, jadi nilainya dibatasi
            // ke daftar yang dikenal — bukan teks bebas. Satuan yang tidak
            // dikenal jatuh ke faktor 1,0 dan angkanya salah diam-diam, dan di
            // alat ini tidak ada lantai CMC yang menahannya.
            'spesifikasi_alat.height_gauge.satuan' => ['sometimes', 'nullable', 'string', 'in:mm,inch,µm'],
            'spesifikasi_alat.height_gauge.kapasitas_mm' => ['sometimes', 'nullable', 'numeric'],
            'spesifikasi_alat.height_gauge.resolusi_mm' => ['sometimes', 'nullable', 'numeric'],
            // SATU pilihan, bukan dua centang — master mencentang `Good` dan
            // `Not Good` sekaligus di sesi contohnya, dan tidak ada satu pun sel
            // yang memprotes. Dua boolean yang saling meniadakan tidak bisa
            // divalidasi; yang ini bisa.
            'spesifikasi_alat.height_gauge.kerataan_muka_ukur' => ['sometimes', 'nullable', 'string', 'in:baik,buruk'],
            // Slot nominal Caliper Checker TIDAK diterima dari HP: nominalnya
            // dipatok Instruksi Kerja dan diturunkan server dari tabel standar —
            // lihat `CalibrationController::susunBlokHeightGauge()`. Menerimanya
            // dari luar berarti membuka jalan buat sesi yang nominalnya berbeda
            // dari yang tercetak di lembarnya sendiri.
            // Deret pembacaan per titik. Tumpukan balok ukurnya TIDAK diterima
            // dari HP: nominalnya dipatok kertas dan tumpukannya diturunkan
            // server dari varian — lihat
            // `CalibrationController::susunBlokMicrometer()`. Menerimanya dari
            // luar berarti membuka jalan buat sesi yang balok ukurnya berbeda
            // dari yang tercetak di lembarnya sendiri.
            // Tidak ada aturan `measurements.*.mikro_pembacaan` di sini, dan itu
            // disengaja: tabel `Data Kalibrasi` satu kolom, jadi HP mengirimnya
            // lewat jalur DATAR `measurements.*.pembacaan` yang sudah punya
            // aturannya sendiri di bawah. Kosakata `mikro_*` cuma hidup sebagai
            // `peran_sensor` di `raw_measurements`.
            // Mode kalibrasi & tipe sensor — cuma TITS yang mengirimnya, dan
            // dua-duanya nentuin ANGKA (arah koreksi & tabel kalibrator mana
            // yang dibaca), jadi nilainya dibatasi ke daftar yang dikenal
            // ketimbang diterima sebagai teks bebas. Tetap opsional: sepuluh
            // alat lain nggak punya kolom ini.
            'mode_kalibrasi' => ['sometimes', 'nullable', Rule::in([
                TabelKalibratorSuhu::MODE_MEASURE,
                TabelKalibratorSuhu::MODE_SOURCE,
            ])],
            'tipe_sensor' => ['sometimes', 'nullable', Rule::in(TabelKalibratorSuhu::TIPE_SENSOR)],
            // Alat bantu (dryblock `A`/`B` buat Thermocouple, oilbath
            // `satu`/`dua` buat Termometer Gelas). Nilainya nentuin DUA
            // komponen budget, jadi dibatasi ke daftar yang dikenal — teks
            // bebas di sini berarti sesi tersimpan dengan alat bantu yang nggak
            // punya tabel, dan itu baru ketahuan waktu dihitung.
            'alat_bantu' => ['sometimes', 'nullable', Rule::in(['A', 'B', 'satu', 'dua'])],
            // Tipe pencelupan termometer gelas — tercetak di sertifikat.
            'tipe_pencelupan' => ['sometimes', 'nullable', 'string', 'max:30'],
            // Uji titik es termometer gelas: tiga pembacaan, yang dipakai
            // RENTANGNYA. `max:10` longgar supaya lab yang membaca lebih dari
            // tiga kali nggak ditolak.
            'titik_es' => ['sometimes', 'nullable', 'array', 'max:10'],
            'titik_es.*' => ['nullable', 'numeric'],
            'pemilik_nama' => ['sometimes', 'nullable', 'string', 'max:255'],
            'pemilik_alamat' => ['sometimes', 'nullable', 'string', 'max:1000'],

            // Kolom "Usage Check": standar mana aja yang dicentang teknisi.
            //
            // `max:40` sama dengan batas `sensor_grid`, dan alasannya sama: tiap
            // elemen memicu satu query `exists` di baris berikutnya, jadi tanpa
            // batas, jumlah query dan waktu validasi ditentukan pengirim.
            // Lembar terpanjang di sistem ini mencetak ENAM baris standar, jadi
            // 40 itu kelonggaran, bukan patokan.
            'standar_dicek' => ['sometimes', 'array', 'max:40'],
            'standar_dicek.*.standard_id' => [
                'required',
                Rule::exists('standards', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
            'standar_dicek.*.dipakai' => ['sometimes', 'boolean'],
            'standar_dicek.*.keterangan' => ['sometimes', 'nullable', 'string', 'max:255'],

            // Teknisi boleh nyimpen dulu sebagai draft & nerusin nanti. Kalau
            // nggak dikirim, sesi langsung masuk antrean approval admin.
            'status' => ['sometimes', Rule::in([
                CalibrationSession::STATUS_DRAFT,
                CalibrationSession::STATUS_MENUNGGU_APPROVAL,
            ])],

            // Lembar kerja boleh dikirim walau belum penuh — kolom yang belum
            // keisi tetap lolos. Yang dijaga BUKAN kelengkapan formulirnya, tapi
            // penerbitan sertifikatnya: titik yang datanya kurang nggak dihitung,
            // dan sertifikat cuma bisa terbit sesudah lolos pemeriksaan admin
            // (lihat CalibrationValidator). Jadi teknisi nggak pernah keblokir
            // di lapangan, tapi angka setengah jadi juga nggak pernah nyampe
            // dokumen resmi.
            // Dibatasi 60 titik. Alat paling panjang di sistem ini memakai 9–18
            // titik, jadi 60 longgar sekali buat pemakaian nyata — gunanya
            // menutup beban, bukan membatasi metrologi.
            //
            // Tanpa batas, satu request bisa menulis puluhan ribu baris
            // `raw_measurements` satu per satu di dalam SATU transaksi. Enclosure
            // yang bikin ini kerasa: tiap titiknya grid (sensor × pengulangan),
            // jadi jumlah barisnya perkalian TIGA sisi, bukan dua. Produksi
            // jalan di satu proses 512 MB yang dipakai semua organisasi.
            // Titik ukur sesi (§55). Bentuknya saja di sini; batas per lembar,
            // rentang alat, revisi, dan larangan menghapus ditegakkan
            // `TitikUkurSesi::terapkan()` karena butuh profil & set tersimpan.
            'titik_sesi' => ['sometimes', 'nullable', 'array'],
            'titik_sesi.revisi' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'titik_sesi.titik' => ['required_with:titik_sesi', 'array', 'max:'.TitikUkurSesi::MAKS_TOTAL],
            'titik_sesi.titik.*' => ['array'],
            'titik_sesi.titik.*.nominal' => ['required', 'numeric'],
            'titik_sesi.pengulangan' => ['sometimes', 'nullable', 'array'],
            'measurements' => ['sometimes', 'array', 'max:'.self::MAKS_TITIK],
            // Batas kolom `decimal(20,8)` — tanpa ini 1e308 lolos `numeric`, lalu
            // INSERT gagal "Out of range value" → 500 (BUG-10 uji E2E-QA).
            'measurements.*.titik_ukur' => ['required', 'numeric', 'between:'.-self::BATAS_DECIMAL.','.self::BATAS_DECIMAL],
            'measurements.*.satuan' => ['sometimes', 'nullable', 'string', 'max:50'],
            // Batasnya `MAKS_KOLOM_PENGULANGAN` — jumlah kolom pengulangan
            // TERBANYAK yang boleh digambar lembar mana pun (lihat
            // `bentukLembarKerja()`), jadi kiriman yang sah nggak mungkin
            // melebihinya; lembar terpanjang di test cuma memakai enam.
            //
            // Sebelumnya sumbu ini SATU-SATUNYA yang nggak berbatas, padahal
            // dia yang paling banyak menulis `raw_measurements` di jalur datar:
            // satu elemen = satu baris. `measurements` dibatasi 60 justru
            // dengan alasan itu, dan batas itu jadi nggak ada artinya kalau tiap
            // titiknya boleh membawa deret sepanjang apa pun.
            'measurements.*.pembacaan' => [
                'sometimes', 'nullable', 'array',
                'max:'.CalibrationProfile::MAKS_KOLOM_PENGULANGAN,
            ],
            // Sel kosong di lembar kerja dikirim sebagai null — diterima, terus
            // disaring waktu ngitung.
            'measurements.*.pembacaan.*' => ['nullable', 'numeric', 'between:'.-self::BATAS_DECIMAL.','.self::BATAS_DECIMAL],
            // GRID sensor — cuma enclosure yang ngirim. Tiap set point punya 9
            // termokopel (`no` 1..N, `channel` opsional buat kalibrator
            // Recorder) masing-masing 5 pembacaan, plus baris `indikator`
            // enclosure. Sepuluh alat lain nggak nyentuh field ini.
            // Dibatasi 40 sensor per set point: master pakai 9, recorder paling
            // banyak 20 kanal. Batas ini bukan soal metrologi tapi soal beban —
            // tiap sensor jadi 5 baris `raw_measurements`, jadi grid tanpa batas
            // bikin satu request nulis puluhan ribu baris.
            'measurements.*.sensor_grid' => ['sometimes', 'nullable', 'array', 'max:40'],
            // CATATAN: TANPA `distinct` — sengaja. Larangan nomor kembar ada di
            // `withValidator()`, dicek per set point.
            //
            // `distinct` pada wildcard bertingkat membandingkan SELURUH atribut
            // hasil ekspansi aturan ini, bukan cuma yang satu `sensor_grid`.
            // Jadi grid normal (sensor 3..11 di TIAP set point) ditolak 422 —
            // padahal memakai termokopel yang sama di beberapa set point itu
            // justru cara alat ini dipakai. Yang benar-benar terlarang cuma dua
            // baris bernomor sama dalam SATU set point: satu termokopel fisik
            // kehitung dua kali dan menggeser U95, keseragaman, & kestabilan.
            'measurements.*.sensor_grid.*.no' => ['required_with:measurements.*.sensor_grid', 'integer', 'min:1', 'max:99'],
            // Recorder GL840 punya CH1..CH20 — di luar itu pasti salah ketik,
            // dan kanal yang nggak ada bikin koreksi meter-nya nggak ketemu.
            'measurements.*.sensor_grid.*.channel' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'measurements.*.sensor_grid.*.pembacaan' => ['sometimes', 'nullable', 'array', 'max:20'],
            'measurements.*.sensor_grid.*.pembacaan.*' => ['nullable', 'numeric'],
            /*
             * Tebakan mesin per pembacaan grid, SEJAJAR INDEKS sama `pembacaan`
             * di baris yang sama.
             *
             * Kenapa perlu: teknisi mengoreksi angka hasil foto di kotak yang
             * sama, jadi tanpa ini tebakan mesinnya tertimpa dan akurasi jalur
             * kamera nggak bisa dihitung — termasuk HIJAU PALSU, satu-satunya
             * kegagalan yang nggak ada yang lihat sampai sertifikatnya terbit.
             *
             * `photo_path` nggak ada di sini, beda dari `measurements.*.ocr`:
             * jalur foto grid nggak mengunggah citranya ke server sama sekali.
             */
            'measurements.*.sensor_grid.*.ocr' => ['sometimes', 'nullable', 'array', 'max:20'],
            'measurements.*.sensor_grid.*.ocr.*' => ['nullable', 'array'],
            'measurements.*.sensor_grid.*.ocr.*.raw_text' => ['nullable', 'string', 'max:255'],
            'measurements.*.sensor_grid.*.ocr.*.confidence' => ['nullable', 'numeric', 'between:0,1'],
            'measurements.*.indikator' => ['sometimes', 'nullable', 'array', 'max:20'],
            'measurements.*.indikator.*' => ['nullable', 'numeric'],
            /*
             * Padanan `sensor_grid.*.ocr` buat dua baris yang bentuknya DERET
             * ANGKA POLOS, bukan objek — jadi tebakannya nggak bisa dititipkan
             * di dalam barisnya sendiri dan harus jadi kunci sebelah.
             *
             * Namanya sengaja beda (`_ocr`) supaya nggak ada yang mengira ini
             * deret angka biasa dan menjumlahkannya.
             */
            'measurements.*.indikator_ocr' => ['sometimes', 'nullable', 'array', 'max:20'],
            'measurements.*.indikator_ocr.*' => ['nullable', 'array'],
            'measurements.*.indikator_ocr.*.raw_text' => ['nullable', 'string', 'max:255'],
            'measurements.*.indikator_ocr.*.confidence' => ['nullable', 'numeric', 'between:0,1'],
            // Alat ber-PASANGAN deret — keempat profil yang
            // `butuhPasanganStandarUut()`-nya menyala (Thermocouple, Termometer
            // Gelas, Thermohygrometer, TIDS): tiap titik dibaca dua kali — sisi
            // standar & sisi UUT. Dua-duanya opsional supaya lembar setengah
            // jadi tetap bisa dikirim dari lapangan.
            //
            // Daftarnya disebut lewat predikatnya, bukan cuma dieja: TIDS
            // menyusul 28 Agt dan ejaan di komentar ini ketinggalan berminggu-
            // minggu tanpa satu pun test merah — aturannya memang berlaku tanpa
            // syarat, jadi yang basi cuma keterangannya.
            'measurements.*.standar' => ['sometimes', 'nullable', 'array', 'max:20'],
            // BUKAN `numeric`: kolom ini dipakai DUA bentuk lembar — angka
            // biasa (ketiga alat suhu berpasangan) dan objek empat kotak
            // {jam,menit,detik,milidetik} (Timer/Stopwatch). Lihat docblock
            // `PenunjukanWaktu` buat kegagalan yang ditutupnya: bentuk kedua
            // dulu SELALU ditolak 422, jadi lembar Timer mustahil dikirim.
            'measurements.*.standar.*' => ['nullable', new PenunjukanWaktu($bolehObjekWaktu)],
            'measurements.*.uut' => ['sometimes', 'nullable', 'array', 'max:20'],
            'measurements.*.uut.*' => ['nullable', new PenunjukanWaktu($bolehObjekWaktu)],
            /*
             * Tebakan mesin per sisi, SEJAJAR INDEKS sama deret sisinya sendiri.
             *
             * Dua sisi dipisah karena sisi standar & sisi UUT punya tebakan yang
             * beda, dan menukarnya bikin kolom `Correction` — selisih dua sisi
             * itu — bergeser tanpa satu pun error.
             *
             * BENTUKNYA IKUT DERET NILAINYA, persis seperti
             * `measurements.*.standar.*` di atas yang dijaga `PenunjukanWaktu`:
             *
             *  - lembar satu kolom (ketiga alat suhu) → satu tebakan per
             *    ulangan: `{raw_text, confidence}`;
             *  - lembar Timer/Stopwatch → satu penunjukan ditulis di EMPAT
             *    kotak, jadi tebakannya juga per kotak:
             *    `{jam: {raw_text, …}, menit: {…}, …}`.
             *
             * Dua bentuk, satu sumber kebenaran: `lembarBerblokWaktu()` yang
             * sama menentukan keduanya. Kalau dipisah jadi dua penanda,
             * lembar yang berubah bentuk bakal lolos di satu sisi dan ditolak
             * di sisi lain.
             */
            ...$this->aturanTebakanPasangan($bolehObjekWaktu),
            // No. Termokopel: probe standar mana yang dicelup di baris ini.
            // Batas 28 = jumlah kolom tabel koreksi probe (RTD + TCK-01..16 +
            // TCN3..12); nomor di luar itu nggak menunjuk probe mana pun.
            'measurements.*.no_probe' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:28'],
            // Lembar TIMBANGAN — sampai enam nominal anak timbangan per titik
            // (slot Mass 1..6 master) plus empat pembacaan yang artinya
            // berbeda-beda: nol sebelum beban, dua pembacaan berbeban, nol
            // sesudah. Dua puluh alat lain nggak nyentuh field ini.
            //
            // `max:6` bukan angka karangan: master menyediakan persis enam
            // slot, dan slot ketujuh nggak punya baris drift di budget — jadi
            // kepingnya bakal ikut ke massa total tapi ketidakpastiannya
            // hilang, tanpa error.
            'measurements.*.nominal' => ['sometimes', 'nullable', 'array', 'max:6'],
            'measurements.*.nominal.*' => ['nullable', 'numeric', 'min:0'],
            'measurements.*.z1' => ['sometimes', 'nullable', 'numeric'],
            'measurements.*.m' => ['sometimes', 'nullable', 'numeric'],
            'measurements.*.m_aksen' => ['sometimes', 'nullable', 'numeric'],
            'measurements.*.z2' => ['sometimes', 'nullable', 'numeric'],
            // Lembar ANAK TIMBANGAN — empat deret ber-peran ABBA per keping,
            // tiga pembacaan tiap deret (`X1 X2 X3` di kertas Rev.0).
            //
            // `max:20` bukan `max:3`: kertasnya minta tiga, workbook master
            // memakai satu, dan teknisi boleh menambah ulangan. Batas longgar di
            // sini menahan payload yang absurd, BUKAN menegakkan jumlah ulangan
            // — yang begitu urusan profil, dan penolakannya di sana berbunyi
            // kalimat yang kebaca alih-alih 422 yang bikin lembar lapangan
            // nggak bisa dikirim sama sekali.
            //
            // `min:0` SENGAJA TIDAK dipasang, beda dari `nominal` Timbangan di
            // atas: yang dikirim di sini penunjukan neraca, dan neraca bisa
            // menunjuk negatif waktu tarenya belum disetel. Menolaknya di
            // validator berarti teknisi kehilangan seluruh lembar gara-gara satu
            // penunjukan yang justru ingin dia catat.
            //
            // Didaftarkan lewat `PERAN_URUT`, bukan diketik empat kali: daftar
            // peran itu SATU sumber (`AnakTimbanganMentah`), dan peran yang
            // ditambah di sana tapi kelupaan di sini lolos tanpa validasi.
            ...array_merge(...array_map(static fn (string $peran): array => [
                'measurements.*.'.$peran => ['sometimes', 'nullable', 'array', 'max:20'],
                'measurements.*.'.$peran.'.*' => ['nullable', 'numeric'],
                'measurements.*.'.$peran.'_ocr' => ['sometimes', 'nullable', 'array', 'max:20'],
                'measurements.*.'.$peran.'_ocr.*' => ['nullable', 'array'],
                'measurements.*.'.$peran.'_ocr.*.raw_text' => ['nullable', 'string', 'max:255'],
                'measurements.*.'.$peran.'_ocr.*.confidence' => ['nullable', 'numeric', 'between:0,1'],
            ], AnakTimbanganMentah::PERAN_URUT)),
            // Thermohygro: satu lembar memuat dua parameter, dan baris tabelnya
            // yang membedakan — bukan alatnya.
            'measurements.*.parameter' => ['sometimes', 'nullable', Rule::in(['suhu', 'kelembaban'])],
            // Baris "Suhu Ruang" di grid — DICATAT, tapi nggak ikut ngitung.
            //
            // Di master dia beneran nggak punya konsumen: nol rumus membacanya,
            // dan di master Recorder rumus ringkasannya bahkan salah baris
            // (nunjuk baris Indikator) sampai keluar 67 °C padahal suhu ruang
            // aslinya 24,6 °C. Selisih 43 °C yang nggak pernah ketahuan siapa
            // pun — cuma mungkin kalau angkanya emang nggak pernah dipakai.
            //
            // Jadi kenapa diterima? Karena barisnya ADA di kertas dan teknisi
            // MENULISNYA di lapangan. Sebelum ini angkanya dibuang diam-diam di
            // HP, dan "diketik lalu lenyap" itu yang paling jelek dari tiga
            // pilihan: kertas dan basis data jadi beda tanpa satu pun jejak.
            //
            // Yang HIDUP dan kecetak di sertifikat itu `suhu_awal`/`suhu_akhir`
            // di blok Kondisi Lingkungan — beda hal, nama saja yang mirip.
            'measurements.*.suhu_ruang' => ['sometimes', 'nullable', 'array', 'max:20'],
            'measurements.*.suhu_ruang.*' => ['nullable', 'numeric'],
            // Baris Suhu Ruang nggak ikut menghitung apa pun, tapi teknisi
            // TETAP memotretnya — jadi tebakan mesinnya tetap bahan ukur yang
            // sah. Membuangnya berarti diam-diam mengecilkan sampel.
            'measurements.*.suhu_ruang_ocr' => ['sometimes', 'nullable', 'array', 'max:20'],
            'measurements.*.suhu_ruang_ocr.*' => ['nullable', 'array'],
            'measurements.*.suhu_ruang_ocr.*.raw_text' => ['nullable', 'string', 'max:255'],
            'measurements.*.suhu_ruang_ocr.*.confidence' => ['nullable', 'numeric', 'between:0,1'],
            // Suhu larutan per pembacaan, sejajar per-index sama `pembacaan`.
            'measurements.*.suhu' => ['sometimes', 'nullable', 'array'],
            'measurements.*.suhu.*' => ['nullable', 'numeric'],
            // As-found (sebelum alat di-adjustment) — murni dokumentasi kondisi
            // alat, TIDAK ikut hitungan GUM.
            'measurements.*.pembacaan_sebelum' => ['sometimes', 'nullable', 'array'],
            'measurements.*.pembacaan_sebelum.*' => ['nullable', 'numeric'],
            'measurements.*.suhu_sebelum' => ['sometimes', 'nullable', 'array'],
            'measurements.*.suhu_sebelum.*' => ['nullable', 'numeric'],
            // Spindle & kecepatan putar titik ini — cuma Viscometer yang
            // ngisi. Dua-duanya nentuin Fullscale, jadi ikut nentuin batas
            // keberterimaan (MPE) titik itu; lihat ViscometerProfile.
            //
            // Kode spindle-nya divalidasi APA ADANYA di sini (string pendek),
            // bukan diadu ke daftar Tabel D-1: alat yang spindle-nya nggak ada
            // di daftar tetap boleh dicatat apa adanya, dan yang nolak ngitung
            // MPE-nya nanti profilnya — dengan alasan yang kebaca, bukan 422
            // yang bikin lembar kerja lapangan nggak bisa dikirim sama sekali.
            'measurements.*.spindle' => ['sometimes', 'nullable', 'string', 'max:32'],
            // `gt:0` bukan `min:0`: RPM nol bikin Fullscale bagi nol. Brookfield
            // DV2T bisa serendah 0,01 rpm, jadi jangan dipaksa bulat.
            'measurements.*.rpm' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            // Sebagian kategori alat (mis. pH) butuh standar BEDA per titik ukur
            // (buffer 4/7/10) — kosong berarti titik ini ikut `standard_id` sesi.
            'measurements.*.standard_id' => [
                'sometimes', 'nullable',
                Rule::exists('standards', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],

            // Metadata OCR — opsional, sejajar sama `pembacaan` (index ke-i punya
            // pembacaan[i] + ocr[i]). OCR jalan di mobile; backend cuma nyimpen
            // fotonya, skor keyakinan, & teks mentahnya buat jejak audit. Pembacaan
            // yang datang lewat OCR mulai belum terverifikasi (lihat controller).
            'measurements.*.ocr' => ['sometimes', 'array'],
            'measurements.*.ocr.*.photo_path' => [
                'nullable', 'string',
                // Wajib nunjuk ke hasil upload /calibrations/photos — cegah path
                // sembarangan (path traversal) nyelip ke DB.
                'regex:/^measurements\/[A-Za-z0-9]+\.(jpg|jpeg|png|webp)$/',
            ],
            'measurements.*.ocr.*.confidence' => ['nullable', 'numeric', 'between:0,1'],
            'measurements.*.ocr.*.raw_text' => ['nullable', 'string', 'max:255'],
        ];

        // Tiap aturan ber-`numeric` ikut dijaga dari INF/NAN, dan penjagaannya
        // dipasang DI SINI — bukan diketik satu per satu di 26 baris di atas.
        //
        // Alasannya bukan kerapian: aturan ke-27 yang ditambahkan besok akan
        // otomatis ikut terjaga, sementara daftar yang diketik tangan adalah
        // daftar yang pasti kelupaan. Lihat docblock `AngkaTerhingga` buat
        // kegagalan yang ditutupnya (HTTP 500 + jejak tumpukan bocor).
        //
        // Urutan pemasangannya (tepat sesudah `numeric`, didahului `bail`) dan
        // alasannya ada di `AngkaTerhingga::pasangDiSemua()`: aturan batas yang
        // dibaca sebelum ini melempar `NumberFormatException` pada `1e400`.
        // Rentang kolom (`decimal(20,8)`) untuk aturan `numeric` yang belum punya batas
        // sendiri — termasuk angka bersarang `spesifikasi_alat.*`. Tanpa ini `1e300`
        // (terhingga, jadi lolos penjaga INF) meledak jadi 500 di hitungan atau
        // tersimpan di kolom JSON (R2-8, QA ronde 2). Aturan yang sudah punya
        // `between`/`max` (suhu -50..150, kelembaban 0..100, ...) tidak disentuh.
        return AngkaTerhingga::pasangDiSemua(AngkaTerhingga::batasiRentang($aturan));
    }

    /**
     * Kunci `spesifikasi_alat` yang isinya BLOK, bukan teks pendek.
     *
     * Lima yang pertama milik lembar Timbangan, yang keenam milik Micrometer.
     * Ditulis sebagai daftar tertutup, bukan "terima array apa saja": kolomnya
     * JSON tanpa skema, jadi tanpa daftar ini satu kunci salah ketik dari HP
     * mendarat diam-diam dan baru ketahuan waktu ada yang mencari isinya.
     *
     * Tiga yang pertama MENGGERAKKAN ANGKA (Sr/Sres & LOP, komponen
     * Eccentricity, angka Hysterisis). Dua berikutnya cuma dicatat — tapi
     * tetap masuk daftar ini, karena tanpa tempat simpan yang sah kesepuluh
     * kotak Scale Observation dan kelima kotak Effect of Tare diketik teknisi
     * lalu hilang waktu tombol kirim ditekan.
     *
     * `micrometer` menggerakkan angka paling banyak di antara semuanya: SELURUH
     * budget lembar itu lahir dari situ — pengulangan (pra-evaluasi), suhu,
     * kapasitas (yang memilih pita CMC), dan resolusi. Tanpa tempat simpan yang
     * sah, tiap sesi Micrometer pulang tanpa satu pun titik terhitung.
     */
    private const SPEK_BERBENTUK_BLOK = [
        'keterulangan',
        // Gaya — satuan, standar, arah beban, preload, dan misalignment.
        // Tanpa baris ini blok dari HP jatuh ke penjaga "harus teks, bukan
        // objek" dan SELURUH sesi ditolak 422, persis kasus Volumetric
        // Glassware di bawah. Gejalanya menyesatkan: yang disebut `gaya`,
        // padahal yang salah bukan isinya melainkan ketiadaan baris ini.
        M::KUNCI_SESI,
        // Volumetric Glassware — kelas, toleransi, resolusi, kapasitas, dan
        // neraca. Tanpa baris ini blok dari HP jatuh ke penjaga "harus teks,
        // bukan objek" dan SELURUH sesi ditolak 422 — kasus yang sama dengan
        // Anak Timbangan di bawah.
        'volumetric',
        'eksentrisitas',
        'histeresis',
        'scale_observation',
        'effect_of_tare',
        'micrometer',
        // Height Gauge menggerakkan angka sebanyak `micrometer`, dan satu hal
        // lagi: paralelisme, yang bukan angka budget melainkan VONIS kelulusan
        // yang tercetak di kaki sertifikat. Tanpa tempat simpan yang sah,
        // ketiga pembacaan paralelisme dan sepuluh pembacaan blok Evaluation
        // diketik teknisi lalu hilang waktu tombol kirim ditekan.
        'height_gauge',
        // Anak Timbangan — dan di sini yang hilang tanpa tempat simpan yang sah
        // bukan sebagian angka, melainkan SELURUH sesinya: kelas OIML, neraca,
        // dan keenam ujung kondisi ruangan adalah prasyarat tingkat-sesi di
        // `AnakTimbanganCalculator::hitungSesi()`, jadi satu pun yang tidak
        // sampai membuat `boleh_terbit` false dengan semua titik ditolak.
        //
        // Sebelum baris ini ada, blok dari HP jatuh ke penjaga "harus teks,
        // bukan objek" dan sesinya ditolak 422 sebelum satu pun angka dibaca.
        // Tidak ada test yang menangkapnya karena `AnakTimbanganSeeder` menulis
        // sesi contohnya langsung ke database, melewati validator ini.
        'anak_timbangan',
        // Dial Indicator — Evaluation, balok ukurnya, kapasitas (yang memilih
        // pita CMC), dan resolusi. Tanpa tempat simpan yang sah, sesi dari HP
        // ditolak 422 sebelum satu angka pun dibaca.
        'dial_indicator',
        // Sieve Mesh & Jangka Sorong — alasannya sama: seeder menulis langsung ke
        // DB dan tidak pernah memperlihatkan 422 dari HP (preseden Anak Timbangan).
        'sieve',
        'jangka_sorong',
    ];

    /**
     * Aturan `spesifikasi_alat.*`: teks pendek buat kunci biasa, array buat
     * ketiga kunci blok.
     *
     * Nggak bisa ditulis sebagai dua baris aturan terpisah — Laravel MENGGABUNG
     * aturan wildcard dengan aturan kunci spesifik, jadi `string` dan `array`
     * berlaku bersamaan dan dua-duanya nggak akan pernah lolos.
     */
    /**
     * Aturan `standar_ocr` / `uut_ocr`, bentuknya ikut deret nilainya.
     *
     * @return array<string, array<int, mixed>>
     */
    private function aturanTebakanPasangan(bool $bolehObjekWaktu): array
    {
        $aturan = [];

        foreach (['standar', 'uut'] as $sisi) {
            $akar = "measurements.*.{$sisi}_ocr";
            // Lembar berblok waktu menaruh tebakannya SATU TINGKAT lebih dalam
            // — per kotak, bukan per ulangan.
            $daun = $bolehObjekWaktu ? $akar.'.*.*' : $akar.'.*';

            $aturan[$akar] = ['sometimes', 'nullable', 'array', 'max:20'];
            $aturan[$akar.'.*'] = ['nullable', 'array'];

            if ($bolehObjekWaktu) {
                // Cuma keempat kotak yang sah. Kunci lain berarti bentuknya
                // bergeser, dan tebakan yang mendarat di kotak yang nggak ada
                // bakal hilang tanpa gejala.
                $aturan[$akar.'.*.*'] = ['nullable', 'array'];
                $aturan[$akar.'.*'][] = function (string $atribut, mixed $nilai, \Closure $gagal): void {
                    if (! is_array($nilai)) {
                        return;
                    }

                    $asing = array_diff(array_keys($nilai), PenunjukanWaktu::KOTAK);

                    if ($asing !== []) {
                        $gagal("Tebakan mesin di `{$atribut}` memuat kotak yang nggak dikenal: ".implode(', ', $asing).'.');
                    }
                };
            }

            $aturan[$daun.'.raw_text'] = ['nullable', 'string', 'max:255'];
            $aturan[$daun.'.confidence'] = ['nullable', 'numeric', 'between:0,1'];
        }

        return $aturan;
    }

    private function spekBolehBerbentukBlok(): \Closure
    {
        return function (string $atribut, mixed $nilai, \Closure $gagal): void {
            $kunci = (string) mb_substr($atribut, (int) mb_strrpos($atribut, '.') + 1);

            if (in_array($kunci, self::SPEK_BERBENTUK_BLOK, true)) {
                if (! is_array($nilai)) {
                    $gagal("Blok `{$kunci}` di spesifikasi alat harus berbentuk objek, bukan teks.");
                }

                return;
            }

            if (is_array($nilai)) {
                $gagal("Kolom `{$kunci}` di spesifikasi alat harus teks, bukan objek.");

                return;
            }

            if (mb_strlen((string) $nilai) > 64) {
                $gagal("Kolom `{$kunci}` di spesifikasi alat kepanjangan (maksimal 64 karakter).");
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'equipment_id.required' => 'Alat yang mau dikalibrasi wajib diisi.',
            'equipment_id.exists' => 'Alat itu nggak ada.',
            'standard_id.exists' => 'Standar acuan itu nggak ada.',
            'tanggal_kalibrasi.required' => 'Tanggal kalibrasi wajib diisi sebelum lembar kerja dikirim.',
            'tanggal_kalibrasi.before_or_equal' => 'Tanggal kalibrasi nggak boleh di masa depan.',
            'kelembaban.between' => 'Kelembaban itu persen, jadi cuma boleh 0–100.',
            // Bukan "larutan standar": itu istilah lembar pH/Conductivity. Flowmeter,
            // Enclosure, dan alat lain juga lewat sini dan tidak punya larutan.
            'measurements.*.titik_ukur.required' => 'Tiap baris hasil wajib punya titik ukur — nilai yang dikalibrasi di baris itu '
                .'(larutan standar pada pH/Conductivity, set point pada suhu, angka titik pada alat lain).',
        ];
    }

    /**
     * Lembar kerja yang lagi disimpen sebagai draft, belum dikirim ke admin.
     * Kolom wajibnya lebih longgar — draft itu memang catatan setengah jadi.
     */
    private function disimpanSebagaiDraft(): bool
    {
        return $this->input('status') === CalibrationSession::STATUS_DRAFT;
    }

    /**
     * Cek yang nggak bisa diomongin pakai aturan validasi biasa, karena butuh
     * baca isi baris DB-nya dulu.
     */
    public function withValidator(Validator $validator): void
    {
        // Angka bersarang di blok `spesifikasi_alat` yang strukturnya bebas
        // (keterulangan, eksentrisitas, histeresis, ... tidak punya aturan
        // `numeric` per kunci): tak terhingga, di luar kolom, atau `"NaN"` ditolak
        // 422 — dulu 500 saat dihitung, atau TERSIMPAN sebagai nol (R2-8).
        $validator->after(function (Validator $validator): void {
            $spek = $this->input('spesifikasi_alat');

            if (! is_array($spek)) {
                return;
            }

            foreach (AngkaTerhingga::temuanPohon($spek, 'spesifikasi_alat') as $atribut => $pesan) {
                if (! $validator->errors()->has($atribut)) {
                    $validator->errors()->add($atribut, $pesan);
                }
            }
        });

        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Toleransi alat yang kosong SENGAJA nggak ditolak di sini, walaupun
            // tanpa itu PASS/FAIL nggak bisa diputuskan. Itu data master yang
            // cuma admin yang bisa benerin — nolak di sini bikin teknisi
            // mentok di lapangan tanpa bisa ngapa-ngapain. Yang kejadian:
            // titiknya disimpen mentah tanpa dihitung, dan penerbitan
            // sertifikatnya ketahan `CalibrationValidator` sampai admin ngisi
            // toleransinya.

            // Batas TOTAL sel grid seluruh request — bukan cuma per set point.
            //
            // Batas per-lapis (`measurements` 60 × `sensor_grid` 40 ×
            // `pembacaan` 20) itu perkalian, jadi masing-masing terlihat wajar
            // sementara hasil kalinya 48.000 baris `raw_measurements` yang
            // ditulis satu per satu di dalam SATU transaksi, di satu proses
            // 512 MB yang dipakai semua organisasi. Nggak ada sesi nyata yang
            // mendekati itu: master paling besar 6 set point × 9 termokopel × 5
            // = 270, dan 20 kanal recorder × 60 set point × 20 pembacaan pun
            // masih 24.000 — jauh di atas kebutuhan lapangan.
            //
            // Ditaruh di sini, bukan jadi aturan per-field, karena yang dijaga
            // hasil kali tiga sisi — nggak ada satu field pun yang bisa
            // menyatakannya sendiri.
            $selGrid = 0;

            foreach ((array) $this->input('measurements', []) as $i => $titik) {
                // Nomor termokopel kembar DALAM SATU set point — satu termokopel
                // fisik kehitung dua kali dan menggeser U95, keseragaman, &
                // kestabilan.
                //
                // Dicek di sini, bukan lewat aturan `distinct`: pada wildcard
                // bertingkat `distinct` membandingkan seluruh set point sekaligus,
                // jadi grid normal yang memakai sensor 3..11 di TIAP set point
                // ikut ditolak. Yang dilarang cuma kembar di dalam satu grid.
                $nomor = array_column((array) ($titik['sensor_grid'] ?? []), 'no');
                $kembar = array_values(array_unique(array_diff_assoc($nomor, array_unique($nomor))));

                if ($kembar !== []) {
                    $validator->errors()->add("measurements.$i.sensor_grid", sprintf(
                        'Nomor termokopel %s muncul lebih dari sekali di set point ini. Satu termokopel cuma '
                        .'boleh sekali per set point — nomor yang sama di set point LAIN nggak masalah.',
                        implode(', ', $kembar),
                    ));
                }

                foreach ((array) ($titik['sensor_grid'] ?? []) as $sensor) {
                    $selGrid += count((array) ($sensor['pembacaan'] ?? []));
                }

                $selGrid += count((array) ($titik['indikator'] ?? []));
            }

            if ($selGrid > self::MAKS_SEL_GRID) {
                $validator->errors()->add('measurements', sprintf(
                    'Total pembacaan grid %s sel, melewati batas %s sel per request. Kirim set point-nya '
                    .'bertahap (satu request per beberapa set point) — sesinya tetap satu.',
                    number_format($selGrid, 0, ',', '.'),
                    number_format(self::MAKS_SEL_GRID, 0, ',', '.'),
                ));
            }

            // Semua standar yang kesebut (sesi + per-titik) dimuat sekaligus di
            // sini, dipakai buat dua-duanya di bawah — biar nggak query
            // Standard berkali-kali buat baris yang sama.
            $idPerTitik = array_column($this->input('measurements', []), 'standard_id');

            /** @var Collection<int, Standard> $standarById */
            $standarById = Standard::query()
                ->whereIn('id', array_filter([$this->integer('standard_id'), ...$idPerTitik]))
                ->get()
                ->keyBy('id');

            $standar = $standarById->get($this->integer('standard_id'));

            // Standar yang sertifikatnya udah lewat masa berlaku nggak boleh
            // jadi acuan — ketertelusurannya putus, dan itu temuan asesor.
            // Saklar `standar.tahan_kedaluwarsa` (11 Des 2026): bawaan mati = standar kedaluwarsa tidak
            // menahan; peringatannya keluar dari CalibrationValidator saat sesi diperiksa.
            $tahanKedaluwarsa = StandarKedaluwarsa::menahan($this->input('tanggal_kalibrasi'));

            if ($tahanKedaluwarsa && $standar && ! $standar->masihBerlaku()) {
                $validator->errors()->add(
                    'standard_id',
                    'Sertifikat standar acuan ini udah kadaluarsa, jadi nggak boleh dipakai kalibrasi.',
                );
            }

            // Sama kayak standar_id sesi: standar per-titik yang di-override juga
            // wajib masih berlaku.
            foreach ((array) $this->input('measurements', []) as $i => $titik) {
                $standardIdTitik = $titik['standard_id'] ?? null;
                if ($standardIdTitik === null) {
                    continue;
                }

                $standarTitik = $standarById->get($standardIdTitik);

                if ($tahanKedaluwarsa && $standarTitik && ! $standarTitik->masihBerlaku()) {
                    $validator->errors()->add(
                        "measurements.$i.standard_id",
                        'Sertifikat standar acuan titik ini udah kadaluarsa, jadi nggak boleh dipakai kalibrasi.',
                    );
                }
            }

            // Centangan "Dipakai" yang mustahil diturunkan jadi standar sesi
            // (mis. dua kalibrator Enclosure). Cuma KIRIMAN yang ditolak — draft
            // itu catatan setengah jadi — dan cuma kalau `standard_id` tidak
            // dikirim, karena pilihan eksplisit selalu menang atas turunan.
            // Sumbernya `StandarDicentang`, pintu yang sama dengan jalur hitung,
            // supaya yang lolos di sini memang terhitung di sana.
            if (! $this->disimpanSebagaiDraft() && ! $this->filled('standard_id')
                && ($alat = Equipment::find($this->integer('equipment_id'))) !== null) {
                $masalah = app(CalibrationProfileRegistry::class)->untukAlat($alat)
                    ->masalahCentangStandar(StandarDicentang::dari($this, $alat));

                if ($masalah !== null) {
                    $validator->errors()->add('standar_dicek', $masalah);
                }
            }

            // Dua load cell / dua timbangan tercentang: kolom turunannya
            // mustahil dipilih. Diperiksa terlepas dari `standard_id` — yang
            // diturunkan di sini kolom `spesifikasi_alat`, bukan standar sesi.
            if (! $this->disimpanSebagaiDraft() && $this->has('standar_dicek')
                && ($alat = $this->alatRequest()) !== null) {
                $masalah = app(CalibrationProfileRegistry::class)->untukAlat($alat)
                    ->masalahKolomDariCentang(StandarDicentang::dari($this, $alat));

                if ($masalah !== null) {
                    $validator->errors()->add('standar_dicek', $masalah);
                }
            }

            // Sertifikat wajib pas satu halaman (aturan pemilik): Anak
            // Timbangan muat sampai BATAS_KEPING_SATU_HALAMAN keping. HP
            // berhenti menambah baris di angka yang sama; ini penjaga sisi
            // server untuk klien yang tidak tahu batasnya. Draft dibiarkan.
            if (! $this->disimpanSebagaiDraft() && $this->alatAnakTimbangan() !== null) {
                $terisi = $this->jumlahKepingTerisi();

                if ($terisi > AnakTimbanganProfile::BATAS_KEPING_SATU_HALAMAN) {
                    $validator->errors()->add('measurements', sprintf(
                        'Satu sesi Anak Timbangan maksimal %d keping supaya sertifikatnya pas satu halaman; '
                        .'yang terisi %d. Pecah jadi dua sesi.',
                        AnakTimbanganProfile::BATAS_KEPING_SATU_HALAMAN,
                        $terisi,
                    ));
                }
            }

            // Kalau ada metadata OCR: jumlahnya wajib sama persis dengan pembacaan
            // (dipetakan per-index), dan tiap foto yang dirujuk beneran ada di disk.
            foreach ((array) $this->input('measurements', []) as $i => $titik) {
                if (! isset($titik['ocr'])) {
                    continue;
                }

                $ocr = array_values((array) $titik['ocr']);
                $pembacaan = (array) ($titik['pembacaan'] ?? []);

                if (count($ocr) !== count($pembacaan)) {
                    $validator->errors()->add(
                        "measurements.$i.ocr",
                        'Jumlah data OCR harus sama dengan jumlah pembacaan di titik ini.',
                    );

                    continue;
                }

                foreach ($ocr as $j => $meta) {
                    $path = $meta['photo_path'] ?? null;
                    if ($path !== null && ! Storage::disk('arsip')->exists($path)) {
                        $validator->errors()->add(
                            "measurements.$i.ocr.$j.photo_path",
                            'Foto yang dirujuk nggak ketemu — upload dulu lewat /calibrations/photos.',
                        );
                    }
                }
            }
        });
    }
}
