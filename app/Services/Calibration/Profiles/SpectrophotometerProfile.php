<?php

namespace App\Services\Calibration\Profiles;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Formula;
use App\Models\Standard;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\SpectrophotometerCalculator;
use App\Services\Calibration\TabelStandarSpectrophotometer;
use App\Services\GumCalculator;
use App\Support\Regresi;
use Illuminate\Support\Carbon;

/**
 * Profil Visible/UV-Vis Spectrophotometer (alat ke-6). Formulir
 * `SIDIK-FM-CAL-0511_Rev.5`, metode `SIDIK-IK-CAL-0508_Rev.4` (DATABASE row 8),
 * master `Master Olah Data_Spectrofotometer.xlsm`.
 *
 * ## Yang bikin alat ini beda dari lima sebelumnya
 *
 * Lembarnya punya TIGA kelompok pengukuran, dan tiap kelompok punya SATU U95
 * bersama — bukan satu U95 per titik:
 *
 *   1. `holmium`            10 titik panjang gelombang, Filter Standard 1, satuan nm
 *   2. `didynium`            9 titik panjang gelombang, Filter Standard 2, satuan nm
 *   3. `akurasi_transmitan`  5 titik %T pada λ 560 nm,  Filter Standard 3, satuan %T
 *
 * Karena itu profil ini nge-override [hitungPerGrup] dan MENGGANTIKAN jalur
 * per-titik `GumCalculator::hitungTitik()` seluruhnya. [komponenBudget] sengaja
 * balik `null`: kalau suatu hari jalur per-titik kepanggil buat alat ini, dia
 * jangan diam-diam ngarang budget sendiri.
 *
 * Satuannya juga campur dalam satu lembar (nm & %T), kayak Conductivity — jadi
 * [satuanTitik], [resolusiTitik], dan [desimalTitik] semuanya jawab per titik.
 *
 * ## SRE: TIDAK diimplementasikan, dan itu keputusan sadar
 *
 * Master punya blok keempat, `%Transmitan (SRE)` — Stray Radiant Energy. Blok
 * itu **rusak di sumbernya** dan nggak ada satu pun angka yang bisa dipercaya:
 *
 *  - `SERTIFIKAT!C57` = `='[3]Input Data Mentah'!#REF!` → `#REF!`, dan `O57`
 *    (koreksinya) ikut `#REF!`. Jadi nilai standar SRE-nya sudah hilang dari
 *    workbook-nya sendiri.
 *  - `PERHITUNGAN U95%!AA65` & `AA66` = `#DIV/0!` — AVERAGE atas rentang kosong.
 *  - Baris keterulangannya dipatok `E67 = 0` (nol mati, bukan hasil hitung).
 *  - `k`-nya bukan t-student tapi rumus tempel
 *    `=((2,35746*1,099)+(veff*1,9599999))/veff` yang nggak ada padanannya di GUM.
 *  - `K75 = J74` — "CMC"-nya nunjuk balik ke U hitungnya sendiri, jadi
 *    `MAX(J74,K75)` selalu benar secara aritmetika dan nggak ngecek apa-apa.
 *  - `SERTIFIKAT!M58` = `='[3]CMC SPECTRO UD'!I85` — external reference yang
 *    filenya nggak ada.
 *
 * Mengarang penggantinya berarti nyetak angka ketidakpastian bikinan di
 * sertifikat terakreditasi. Jadi SRE muncul di lembar kerja sebagai bagian
 * BERSTATUS `sumber_belum_ada` yang nggak nerima input, dan nggak pernah masuk
 * hitungan mana pun. Begitu lab nyediain lembar SRE yang sah (nilai standar +
 * ketidakpastian standarnya), tinggal tambah satu kelompok di [TITIK] + satu
 * baris CMC di seeder-nya.
 *
 * ## Cetakan Rev.5 vs master: empat selisih yang MENUNGGU LAB
 *
 * Cetakan aslinya (`SIDIK-FM-CAL-0511_Rev.5`, diperiksa 13 Agt 2026) nggak
 * sepenuhnya cocok sama master yang jadi acuan hitungan. Yang cuma soal
 * penamaan/tata letak sudah disamakan ke kertas. Empat sisanya NGGAK dibetulin
 * sepihak, karena semuanya mengubah angka yang kecetak di sertifikat:
 *
 *  1. **Titik Holmium: 10 di master, 9 di kertas.** Kertas nggak punya 279,6 nm.
 *     Ngebuang satu titik = satu baris sertifikat hilang, dan U95 kelompoknya
 *     ikut geser (STDEV terbesar bisa jatuh di titik itu).
 *  2. **Nilai standar Holmium & Didynium beda tipis** — mis. kertas 287,4 /
 *     333,6 / 360,6 vs master 287,7 / 334,0 / 360,9; Didynium 478 vs 475,2.
 *     Selisihnya jauh lebih besar dari [TOLERANSI_TITIK] (0,05 nm), jadi ini
 *     bukan pembulatan: salah satunya nilai sertifikat filter yang lebih tua.
 *  3. **Nilai standar %T beda** — kertas 0,0 / 10,0 / 20,2 / 30,5 / 100,0 vs
 *     master 0,0 / 9,9 / 20,0 / 30,1 / 100,0. Nilai standar itu pembagi koreksi,
 *     jadi angka mana yang benar langsung nentuin isi kolom Correction.
 *  4. **Pengulangan blok %T: 6 di master, 3 kotak di kertas** — lihat
 *     [PENGULANGAN_TRANSMITAN].
 *
 * Yang dipakai sistem sekarang: ANGKA MASTER, karena cuma itu yang bisa diadu
 * ke sertifikat yang sudah beredar. Begitu lab menyatakan revisi mana yang
 * berlaku, yang diganti cuma isi [TITIK].
 *
 * @see SpectrophotometerCalculator soal penyimpangan
 *      master yang sengaja ditiru (pembagi 3^0,25 & jangkauan SUM blok %T).
 * @see docs/handoff-backend-spectrophotometer.md
 */
class SpectrophotometerProfile extends CalibrationProfile
{
    /** Kunci registri `parameter-keputusan-metode.json` (butir TM spectrophotometer#15). */
    public const PARAMETER_MAX_STDEV_HOLMIUM = 'spectrophotometer.max_stdev_holmium';

    /**
     * Kode FORMULIR lembar kerjanya, bukan kode metodenya.
     *
     * Sebelumnya di sini terisi `SIDIK-IK-CAL-0508_Rev.4` — itu nomor instruksi
     * kerja (IK), sementara `kode_dokumen` di bentuk lembar kerja dipakai
     * sebagai identitas FORMULIR (FM), sama kayak lima profil lain
     * (`SIDIK-FM-CAL-0509/0510/0523/0530/0531`). Nomor formulir yang benar
     * kebaca dari cetakan aslinya, `SIDIK-FM-CAL-0511_Rev.5 - LEMBAR KERJA
     * SPECTROFOTOMETER.pdf` (footer kanan bawah + `Revise : 5`), yang baru masuk
     * 13 Agt 2026. Kasusnya persis kayak Conductivity di commit 02d3dcb.
     */
    public const KODE_DOKUMEN = 'SIDIK-FM-CAL-0511_Rev.5';

    /**
     * Metode kalibrasinya — TERCETAK di lembar kerja ("2. Calibration Methode :
     * SIDIK-IK-CAL-0508"), jadi teknisi memang melihatnya di kertas. Sengaja
     * dipisah dari [KODE_DOKUMEN] biar dua nomor yang beda jenis nggak saling
     * menimpa lagi.
     *
     * Ini juga nomor yang dipakai baris CMC di `kemampuan-kalibrasi.json`
     * ("SIDIK-IK-CAL-0508_Rev.4; SNSU PK.F-01:2020"), jadi seeder kemampuan
     * nunjuk ke sini — bukan ke nomor formulirnya.
     */
    public const KODE_METODE = 'SIDIK-IK-CAL-0508_Rev.4';

    /**
     * Kolom pengulangan bawaan tabel panjang gelombang (X1..X3). Blok %T pakai
     * [PENGULANGAN_TRANSMITAN] — lihat di sana kenapa beda.
     */
    public const JUMLAH_PENGULANGAN = 3;

    /**
     * Blok %T di master dirata-ratakan dari ENAM pembacaan per nilai standar —
     * `PERHITUNGAN` mematoknya eksplisit (`F47 = SQRT(6)`, `G47 = 6-1`). Jadi
     * enam kolom, bukan tiga.
     *
     * **Cetakan Rev.5 cuma menggambar SATU baris `X1 X2 X3` untuk seluruh blok
     * %T** — jadi kertas dan master nggak sepakat, dan ini nggak dibetulin
     * sepihak. Angka 6 dipertahankan karena dia yang masuk hitungan: nurunin ke
     * 3 mengubah `n` dan `vi`, artinya U95 blok %T di sertifikat ikut berubah
     * dan sesi master nggak bisa direproduksi lagi. Yang mana yang berlaku itu
     * keputusan lab — lihat "Cetakan Rev.5 vs master" di dokumentasi kelas ini.
     *
     * Rumusnya sendiri tetap ngikut berapa kotak yang BENERAN diisi — teknisi
     * yang cuma ngisi tiga tetap dapat n=3 & vi=2, bukan angka master yang
     * dipaksakan.
     */
    public const PENGULANGAN_TRANSMITAN = 6;

    public const SATUAN_PANJANG_GELOMBANG = 'nm';

    public const SATUAN_TRANSMITAN = '%T';

    /**
     * Satu-satunya definisi R² yang dikenal sistem: `RSQ(Standard %T, UUT %T)`
     * atas seluruh titik blok %T.
     *
     * Dipilih karena cuma pasangan ini yang punya arti fisika buat linieritas
     * fotometrik — sumbu X nilai benar filternya, sumbu Y yang dibaca alat.
     * Ini juga yang jadi bawaan sekarang; lihat [koefisienDeterminasi].
     */
    public const R2_RSQ_STANDAR_UUT = 'rsq_standar_uut';

    /**
     * Sedekat apa `titik_ukur` boleh meleset dari nilai [TITIK] dan masih
     * dianggap titik yang sama.
     *
     * Ketat (0,05 nm = 5× resolusi alat), BUKAN relatif kayak
     * [CalibrationProfile::TOLERANSI_PASANGAN_TITIK] yang 2%. Alasannya konkret:
     * 2% dari 536,3 nm itu ±10,7 nm, dan titik Didynium 529,7 masuk ke dalam
     * jendela itu — jadi baris Didynium bakal kepasangin Filter Standard 1
     * (Holmium) dan U95 kelompok yang salah kecetak di sertifikat. Standar
     * spektro nggak punya kurva suhu, jadi nilainya nggak pernah bergeser dan
     * jendela seketat ini aman.
     */
    private const TOLERANSI_TITIK = 0.05;

    /**
     * Judul tabel seperti TERCETAK di kertas Rev.5 — cuma buat layar & lembar
     * cetak.
     *
     * Sengaja dipisah dari `TITIK[...]['judul']`: yang itu dipakai
     * [remarkTitik] sebagai kolom "Remark" SERTIFIKAT (`SERTIFIKAT!C17`, `C32`,
     * `C46`), dan sertifikat tidak boleh ikut berubah karena layar mengikuti
     * kertas. "Didiynium" di kertas salah ketik — tidak disalin.
     */
    private const JUDUL_KERTAS = [
        SpectrophotometerCalculator::GRUP_HOLMIUM => 'Wavelength (nm) - Holmium',
        SpectrophotometerCalculator::GRUP_DIDYNIUM => 'Wavelength (nm) - Didynium',
        SpectrophotometerCalculator::GRUP_TRANSMITAN => 'Neutral Filter (%T)',
    ];

    /**
     * Titik ukur tercetak, per kelompok. Nilai panjang gelombang dari
     * `STANDAR_KALIBRATOR!J5:J14` (Holmium) & `J18:J26` (Didynium); nilai %T
     * dari `K29:K31` ditambah dua titik acuan yang diketik langsung di
     * `INPUT DATA!G66` (0 %T = berkas ditutup) dan `G74` (100 %T = berkas
     * terbuka) — dua-duanya bukan filter, makanya nggak ada di master standar.
     *
     * Resolusi dari `INPUT DATA!G16` (0,01 nm) & `E16` (0,001 %T).
     *
     * `judul_nilai`, `pengulangan_per_baris`, `kolom_tetap`, dan `catatan`
     * NIRU LEMBAR CETAKNYA, bukan hiasan: teknisi ngisi sambil ngeliat kertas
     * yang sama, jadi urutan & kepala kolom di layar wajib sebaris sama di
     * kertas. `pengulangan_per_baris` yang ngasih tau layar motong barisnya di
     * mana — bukan ditebak dari jumlah kolom.
     *
     * Angka `nilai` di sini SEMUANYA dari master, dan buat tiga blok ini nggak
     * sama persis sama yang tercetak di Rev.5 — lihat "Cetakan Rev.5 vs master"
     * di dokumentasi kelas sebelum mengubahnya.
     *
     * `pita_cetak` cuma soal LEMBAR CETAK siap pindai: dua blok panjang
     * gelombang digambar berdampingan (pita 1), blok %T sendirian di bawahnya
     * (pita 2). Ditumpuk bertiga, 24 barisnya cuma kebagian sel setinggi 4,3 mm
     * — nggak ada tulisan tangan yang muat. Layar nggak memakai angka ini.
     *
     * @var array<string, array{judul: string, judul_nilai: string, satuan: string, resolusi: float, desimal: int, standar: list<string>, parameter_cmc: string, pengulangan: int, pengulangan_per_baris: int, pita_cetak: int, kolom_tetap: ?array{label: string, nilai: string}, catatan: ?string, nilai: list<float>}>
     */
    public const TITIK = [
        SpectrophotometerCalculator::GRUP_HOLMIUM => [
            'judul' => 'Wave Length ( λ ) - Filter Holmium',
            'judul_nilai' => 'Std. Value (λ1)',
            'kolom_tetap' => null,
            'catatan' => null,
            'satuan' => self::SATUAN_PANJANG_GELOMBANG,
            'resolusi' => 0.01,
            'desimal' => 2,
            'standar' => ['Filter Standard 1'],
            'parameter_cmc' => 'panjang gelombang (nm)-Holmium',
            'pengulangan' => self::JUMLAH_PENGULANGAN,
            'pengulangan_per_baris' => self::JUMLAH_PENGULANGAN,
            'pita_cetak' => 1,
            'nilai' => [279.6, 287.7, 334.0, 360.9, 418.6, 445.8, 453.6, 460.0, 536.3, 637.9],
        ],
        SpectrophotometerCalculator::GRUP_DIDYNIUM => [
            'judul' => 'Wave Length ( λ ) - Filter Didynium',
            'judul_nilai' => 'Std. Value (λ1)',
            'kolom_tetap' => null,
            // Tercetak persis begini di bawah tabel Didynium.
            'catatan' => '*) Measured at 25°C and with spectral bandwidth 1 nm.',
            'satuan' => self::SATUAN_PANJANG_GELOMBANG,
            'resolusi' => 0.01,
            'desimal' => 2,
            'standar' => ['Filter Standard 2'],
            'parameter_cmc' => 'panjang gelombang (nm)-Didynium',
            'pengulangan' => self::JUMLAH_PENGULANGAN,
            'pengulangan_per_baris' => self::JUMLAH_PENGULANGAN,
            // Sepita sama Holmium: dua blok 3 kolom muat berdampingan.
            'pita_cetak' => 1,
            'nilai' => [475.2, 513.7, 529.7, 572.7, 585.7, 684.9, 738.5, 748.0, 806.1],
        ],
        SpectrophotometerCalculator::GRUP_TRANSMITAN => [
            'judul' => 'Accuracy %T and Linierity at λ = 560nm',
            'judul_nilai' => 'Std. Value',
            // Kolom kiri yang di kertas kegabung buat SELURUH tabel: panjang
            // gelombang tempat %T diukur.
            'kolom_tetap' => ['label' => 'λ (nm)', 'nilai' => '560'],
            'catatan' => null,
            'satuan' => self::SATUAN_TRANSMITAN,
            'resolusi' => 0.001,
            'desimal' => 3,
            'standar' => ['Filter Standard 3'],
            'parameter_cmc' => 'akurasi (%T)',
            'pengulangan' => self::PENGULANGAN_TRANSMITAN,
            // 6 kotak dipotong jadi 2 baris X1..X3 di layar. Kertas Rev.5 cuma
            // nggambar satu barisnya — lihat [PENGULANGAN_TRANSMITAN].
            'pengulangan_per_baris' => self::JUMLAH_PENGULANGAN,
            // Sendirian sepita: 6 kolomnya butuh selebar kertas.
            'pita_cetak' => 2,
            'nilai' => [0.0, 9.9, 20.0, 30.1, 100.0],
        ],
    ];

    /**
     * Baris tabel STANDARD di lembar kerja — tiga filter yang dipilih lewat
     * `INPUT DATA!X16/X17/X18` lalu di-VLOOKUP ke `Standar_Kalibrator`.
     *
     * @var list<array{label: string, cocok: list<string>}>
     */
    public const STANDARD_TERCETAK = [
        ['label' => 'Filter Standard 1 (Holmium Oxide)', 'cocok' => ['Filter Standard 1', 'SPG080982.A']],
        ['label' => 'Filter Standard 2 (Didynium)', 'cocok' => ['Filter Standard 2', 'SPG080982.B']],
        ['label' => 'Filter Standard 3 (Neutral Gas Filter 1,2,3)', 'cocok' => ['Filter Standard 3', 'SPG080982.C']],
    ];

    /**
     * Sama daftarnya kayak profil lain — TH-1..TH-7, dikelompokkan Insitu vs
     * Inlab. Sesi master pakai TH-2 (`INPUT DATA!E23 = 2`).
     *
     * Cetakan Rev.5 cuma NYETAK EMPAT kotak: TH-2, TH-6, TH-7 di kolom
     * "Insitu:" dan TH-4 di kolom "Inlab:". Itu ditandai `di_kertas` per unit —
     * bukan dipakai buat mempersempit daftarnya. Mempersempit persis itu yang
     * pernah dicoba dan gagal: sertifikat pH master `012-CAL-524` memakai TH-3,
     * TH-3 nggak ada di daftar yang dipersempit, dan teknisi jadi terpaksa milih
     * unit lain — Env. Condition tiga alat meleset dari master pada 10 Agt 2026
     * bukan karena salah hitung, tapi karena tabel koreksi unit yang salah.
     * Lihat [LembarKerjaTemplate::THERMOHYGRO_TERCETAK].
     *
     * `grup` juga TETAP ngikut master unitnya, bukan kolom di kertas: cetakan
     * Rev.5 naruh TH-7 di bawah "Insitu:" padahal di lima lembar lain TH-7 itu
     * unit Inlab. Yang bener unit mana yang beneran dibawa — itu yang tau
     * teknisinya, dan `grup` cuma judul kelompok di layar.
     *
     * @var list<array{label: string, grup: string, di_kertas: bool}>
     */
    public const THERMOHYGRO_TERCETAK = [
        ['label' => 'TH-1', 'grup' => 'Inlab', 'di_kertas' => false],
        ['label' => 'TH-3', 'grup' => 'Inlab', 'di_kertas' => false],
        ['label' => 'TH-4', 'grup' => 'Inlab', 'di_kertas' => true],
        ['label' => 'TH-5', 'grup' => 'Inlab', 'di_kertas' => false],
        ['label' => 'TH-7', 'grup' => 'Inlab', 'di_kertas' => true],
        ['label' => 'TH-2', 'grup' => 'Insitu', 'di_kertas' => true],
        ['label' => 'TH-6', 'grup' => 'Insitu', 'di_kertas' => true],
    ];

    /**
     * Dibikin malas, bukan di konstruktor — lihat alasan rantai muter di
     * [SpectrophotometerCalculator].
     */
    private ?SpectrophotometerCalculator $kalkulator = null;

    public function kode(): string
    {
        return 'spectrophotometer';
    }

    /** Lapis 1: tabel celah Spectral Bandwidth (`tabel-standar-spectrophotometer.json`). */
    public function skemaAcuan(): ?array
    {
        return TabelStandarSpectrophotometer::skemaAcuan();
    }

    public function namaAlatKemampuan(): string
    {
        return 'Spectrophotometer';
    }

    /**
     * TIGA ejaan, dan ketiganya beneran ada di data lab: master Excel &
     * `DATABASE.csv` nulis "Spectrophotometer" (itu [namaAlatKemampuan], dan
     * itu yang diseed `SpectrophotometerCapabilitySeeder`),
     * `kemampuan-kalibrasi.json` no. 47 nulis "Spektrofotometer" (tiga baris
     * CMC yang nggak dipakai jalur hitung, tapi KARTUNYA tetap muncul di
     * picker), dan alat pelanggannya sendiri terdaftar "Visible
     * Spectrofotometer". Ketiganya satu alat yang sama.
     *
     * @return list<string>
     */
    public function aliasNama(): array
    {
        return ['Spektrofotometer', 'Spectrofotometer'];
    }

    public function kodeFormula(): string
    {
        return Formula::KODE_GUM_SPECTRO;
    }

    public function besaran(): string
    {
        return 'spektrofotometri';
    }

    /**
     * Kelompok yang menaungi satu titik ukur, atau `null` kalau titiknya nggak
     * dikenal sama sekali.
     */
    public function grupTitik(float $titikUkur): ?string
    {
        foreach (self::TITIK as $grup => $blok) {
            foreach ($blok['nilai'] as $nilai) {
                if (abs($nilai - $titikUkur) <= self::TOLERANSI_TITIK) {
                    return $grup;
                }
            }
        }

        return null;
    }

    /** Resolusi alat DI TITIK ini: 0,01 nm buat panjang gelombang, 0,001 %T buat transmitan. */
    public function resolusiTitik(float $titikUkur): ?float
    {
        $grup = $this->grupTitik($titikUkur);

        return $grup === null ? null : self::TITIK[$grup]['resolusi'];
    }

    /**
     * Tiga angka MAX STDEV (Holmium, Didynium, %T) untuk lembar PERHITUNGAN — butir TM
     * spectrophotometer#43. Memakai `SpectrophotometerCalculator::hitungTitik()` dan
     * `stdevMaksKelompok()`, yaitu method yang sama dengan jalur budget ([hitungSatuGrup]),
     * plus pengecualian titik dari parameter keputusan yang sama ([spekStdevMaks]); jadi tidak
     * ada rumus kedua. Method ini TIDAK menyaring titik: yang dikirim pemanggil yang dihitung.
     * `PerhitunganBuilder` mengirim titik tabel "After Adjustment" yang aktif saja (tahap dan
     * penyaring titik nonaktif sama dengan masukan budget), jadi angka di layar sama dengan
     * Type A kelompok itu hanya untuk masukan seperti itu.
     *
     * Titik yang pembacaannya kurang dari dua dilewati (STDEV sampel tidak ada dari satu angka;
     * master memberi `#DIV/0!`). Kelompok tanpa titik: `max_stdev` null (layar: strip). Tanpa
     * satu pun titik terhitung di ketiga kelompok: null (layar: tidak mencetak daftar).
     *
     * Dua perbedaan dari master yang diketahui, tidak mengubah angka hitung:
     * (a) Tampilan: layar memakai presisi penuh (7 desimal), sedangkan master memformat sel
     *     `0.00`; selisihnya di tampilan, bukan di nilai.
     * (b) Bawaan `semua_titik` (parameter `spectrophotometer.max_stdev_holmium`) menyertakan
     *     titik 279,6 nm. Itu berbeda dari master M36 hanya bila STDEV di 279,6 nm adalah yang
     *     terbesar di kelompok Holmium. Opsi `tanpa_titik_pertama` sudah ada dan menunggu
     *     keputusan Manajer Teknis (spectrophotometer#15); bawaannya tidak diubah di sini.
     *
     * @param  list<array<string, mixed>>  $titikTabel
     * @return list<array{grup: string, judul: string, satuan: string, max_stdev: ?float, jumlah_titik: int, dikecualikan_nm: list<float>}>|null
     */
    public function maxStdevPerKelompok(array $titikTabel): ?array
    {
        $kalkulator = $this->kalkulator ??= new SpectrophotometerCalculator;

        $perGrup = [];

        foreach ($titikTabel as $t) {
            $nominal = (float) $t['standard_nominal'];
            $grup = $this->grupTitik($nominal);
            $nilai = array_map(
                static fn (array $p): float => (float) $p['nilai'],
                (array) ($t['pembacaan'] ?? []),
            );

            if ($grup === null || count($nilai) < GumCalculator::MIN_PENGULANGAN) {
                continue;
            }

            $perGrup[$grup][] = $kalkulator->hitungTitik((int) $t['titik_ke'], $nominal, $nilai);
        }

        // Tidak ada satu titik pun yang terhitung: tidak ada daftar, bukan tiga baris strip.
        if ($perGrup === []) {
            return null;
        }

        $baris = [];

        foreach (self::TITIK as $grup => $blok) {
            $hasilTitik = $perGrup[$grup] ?? [];
            $maks = $hasilTitik === []
                ? null
                : $kalkulator->stdevMaksKelompok($hasilTitik, (array) ($this->spekStdevMaks($grup)['stdev_maks_kecualikan_nm'] ?? []));

            $baris[] = [
                'grup' => $grup,
                'judul' => $blok['judul'],
                'satuan' => $blok['satuan'],
                'max_stdev' => $maks['maks'] ?? null,
                'jumlah_titik' => count($hasilTitik),
                'dikecualikan_nm' => array_map(
                    static fn (array $t): float => (float) $t['titik_ukur'],
                    $maks['dikecualikan'] ?? [],
                ),
            ];
        }

        return $baris;
    }

    public function desimalTitik(float $titikUkur): ?int
    {
        $grup = $this->grupTitik($titikUkur);

        return $grup === null ? null : self::TITIK[$grup]['desimal'];
    }

    /**
     * Satuan DI TITIK ini. Wajib per titik: satu lembar Spectrophotometer
     * nyampur nm & %T, jadi `equipments.satuan` yang tunggal nggak bisa jawab.
     */
    public function satuanTitik(float $titikUkur, ?Equipment $equipment = null): ?string
    {
        $grup = $this->grupTitik($titikUkur);

        return $grup === null ? null : self::TITIK[$grup]['satuan'];
    }

    /**
     * Kolom "Remark" di sertifikat — judul kelompoknya. Ini yang misahin tiga
     * blok hasil di dokumen, persis kayak tiga subjudul di `SERTIFIKAT!C17`,
     * `C32`, dan `C46`.
     */
    public function remarkTitik(float $titikUkur): ?string
    {
        $grup = $this->grupTitik($titikUkur);

        return $grup === null ? null : self::TITIK[$grup]['judul'];
    }

    /**
     * Kolom `R2` di blok %T — SATU-SATUNYA blok yang punya kolom itu di master
     * (`SERTIFIKAT!R47`). Dua blok panjang gelombang nggak, jadi kelompok
     * Holmium & Didynium selalu balik `null` dan kolomnya nggak kecetak di
     * tabel mereka.
     *
     * ## Kenapa sempat MATI, dan kenapa sekarang nyala
     *
     * Angka R² di master `0,9359`, sementara sertifikat cetak yang beredar
     * nulis `1`. Dua-duanya nggak bisa dilahirkan dari data blok ini: RSQ atas
     * seluruh titiknya ngasih 0,999922. Rumus aslinya nggak bisa dibaca karena
     * workbook-nya terenkripsi, dan penyisiran 7 transformasi × 7 transformasi
     * × semua subset titik nggak nemu satu pun kandidat yang masuk akal secara
     * fisika. Selama itu kolomnya nggak dicetak sama sekali.
     *
     * Yang mbukain bukan rumusnya, tapi FORMAT SELNYA: sel R² diformat nol
     * desimal. `0,9359` kecetak `1`, dan 0,999922 juga kecetak `1`. Jadi dua
     * kandidat yang belum bisa dibedain itu nyetak angka yang SAMA — nyalain
     * kolomnya nggak bisa bikin sertifikat ngeklaim linieritas yang beda dari
     * dokumen lab, apa pun jawaban labnya nanti.
     *
     * Pertanyaan "0,9359 itu dari mana" tetap dicatat & tetap dikirim ke lab;
     * yang berubah cuma statusnya — dia nggak lagi ngalangin. Riwayat
     * lengkapnya: `docs/pertanyaan-lab-r2-spektro.md`. Sakelarnya tetap
     * `config('kalibrasi.r2_spektro')`, sekarang bawaannya
     * [R2_RSQ_STANDAR_UUT].
     *
     * @param  list<array{standard_value: float|null, unit_under_test: float|null}>  $baris
     */
    public function koefisienDeterminasi(array $baris): ?float
    {
        if ($baris === []) {
            return null;
        }

        $standar = $baris[0]['standard_value'] ?? null;

        if ($standar === null || $this->grupTitik((float) $standar) !== SpectrophotometerCalculator::GRUP_TRANSMITAN) {
            return null;
        }

        // Definisi yang nggak dikenal (salah ketik di `.env`) diperlakukan sama
        // kayak mati. Sertifikat terakreditasi nggak boleh berubah isi gara-gara
        // typo yang nggak ada yang review.
        if (config('kalibrasi.r2_spektro') !== self::R2_RSQ_STANDAR_UUT) {
            return null;
        }

        // Titik yang salah satu kolomnya kosong dibuang BERPASANGAN, bukan
        // diisi nol: `0` di kolom UUT itu pembacaan yang sah di blok ini (titik
        // 0 %T = berkas ditutup), jadi nol pengganti data kosong nggak bisa
        // dibedain dari nol yang beneran diukur.
        $x = [];
        $y = [];

        foreach ($baris as $b) {
            if ($b['standard_value'] === null || $b['unit_under_test'] === null) {
                continue;
            }

            $x[] = (float) $b['standard_value'];
            $y[] = (float) $b['unit_under_test'];
        }

        return Regresi::koefisienDeterminasi($x, $y);
    }

    /**
     * Filter standar dibaca NOMINAL apa adanya — nilai panjang gelombang
     * puncak Holmium/Didynium itu sifat bahan, bukan larutan yang bergeser
     * ikut suhu. Master pun nggak punya satu pun sel koreksi suhu buat nilai
     * standarnya (yang ada cuma catatan `*) Measured at 25°C`).
     */
    public function standarBerkurvaSuhu(): bool
    {
        return false;
    }

    /**
     * Kertas lembar ini melanggar dua anggapan lembar pH sekaligus.
     *
     *  - Tiap sel cuma SATU angka. Nggak ada kolom °C di tabel mana pun; suhu
     *    ruangnya dicatat sekali di blok `Env. Condition` di kepala lembar.
     *  - Standarnya turun ke bawah (279,6 nm … 637,9 nm berdiri di kiri tiap
     *    baris) sementara Repeat X1..X3 berjajar ke kanan.
     *
     * Sebelum ini dua-duanya nggak pernah disebut ke pembaca foto, jadi model
     * dikasih prompt "tiap sel isinya dua angka" plus skema yang MEWAJIBKAN
     * `suhu` — buat kertas yang nggak punya kolom suhu. Yang keluar bukan
     * error: modelnya ngarang suhu atau memampatkan tiga Repeat jadi satu
     * baris, dan di HP kelihatannya cuma "gagal baca, isi manual".
     */
    public function bentukPindaiFoto(): array
    {
        // `didukung` & `lokal` disebut EKSPLISIT, bukan diwarisi bawaan.
        //
        // Dua kunci ini sempat dihilangkan dari sini, dan nilainya diam-diam
        // datang dari bawaan gabungan di `WorksheetExtractionController`. Itu
        // berarti gerbang yang menentukan foto lembar ini boleh keluar HP atau
        // nggak diputuskan di CONTROLLER, bukan di profil yang tahu kertasnya.
        // Waktu bawaan itu diturunkan buat menutup lubang lain, jalur foto
        // lembar ini ikut mati tanpa ada yang berniat begitu.
        return [
            'kolom_suhu' => false,
            'standar_di_baris' => true,
            'didukung' => true,
            'lokal' => true,
        ];
    }

    /**
     * Master Spectrophotometer nggak punya SATU PUN sel yang mbandingin hasil
     * sama batas keberterimaan — sheet `SERTIFIKAT` cuma nyetak Standard / UUT
     * / Correction / U95% lalu berhenti. Sama kayak Conductivity: `toleransi`
     * NULL di sini artinya "emang nggak ada", bukan "belum diisi".
     */
    /**
     * Master nyetak `Uncertainty U95% = ± 0,50 %T` — DUA desimal, sementara
     * kolom UUT & Correction di blok yang sama pakai tiga (`9,665`).
     *
     * Sama juga di dua blok panjang gelombang: `0,43 nm` & `0,40 nm`, dua
     * desimal, ngikut desimal titiknya yang emang 2. Yang beda cuma blok %T.
     */
    public function desimalU95(): ?int
    {
        return 2;
    }

    /**
     * Tabel CALIBRATION REPORT ditulis **satu desimal** — ketiga bloknya.
     *
     * Ini beda dari resolusi alatnya (0,01 nm & 0,001 %T), dan bedanya disengaja
     * lab: sel `SERTIFIKAT!C19:Q52` diformat 1 desimal, jadi yang tercetak
     * `333,7` walau selnya nyimpen `333,74`, dan `9,7` walau selnya nyimpen
     * `9,665`. Diadu langsung ke workbook master 14 Agt 2026.
     *
     * Sistem sebelumnya nurunin desimal dari resolusi (2 buat nm, 3 buat %T) —
     * aturan umum yang bener buat lembar kerja, tapi salah buat sertifikat:
     * yang keluar `333,74` & `9,665`, dua digit lebih panjang daripada dokumen
     * yang dipegang pelanggan buat alat yang sama.
     *
     * Yang IKUT resolusi cuma jalur input (lembar kerja & pembacaan mentah);
     * `TITIK[...]['desimal']` nggak berubah, jadi teknisi tetap ngetik 0,001 %T.
     */
    public function desimalSertifikat(): ?int
    {
        return 1;
    }

    /**
     * Master nyetak `3` · `2` · `2`, bukan `3,18` · `2,36` · `2,01` — selnya
     * diformat 0 desimal. Lihat [CalibrationProfile::desimalFaktorCakupan].
     */
    public function desimalFaktorCakupan(): ?int
    {
        return 0;
    }

    /**
     * `UUT (nm)`, bukan `Unit Under Test (nm)` — dan konsisten begitu di
     * ketiga blok master (`SERTIFIKAT!L18`, `L33`, `L47`). Lima alat lain tetap
     * panjang. Lihat [CalibrationProfile::judulKolomUut].
     */
    public function judulKolomUut(): string
    {
        return 'UUT';
    }

    /**
     * `Standard (nm)` (`170!C18`), bukan `Standard Value` — bawaan bersama
     * sejak K-50-15. Lihat [CalibrationProfile::judulKolomStandar].
     */
    public function judulKolomStandar(): string
    {
        return 'Standard';
    }

    /**
     * Satuan ditulis DI judul kolom (`170!C18` `Standard (nm)`, `J18`
     * `UUT (nm)`), bukan di baris sendiri seperti mayoritas master — lembar ini
     * tidak punya baris satuan (`170!C19` langsung angka `279.6`). Sisanya
     * ikut bentuk bersama.
     *
     * @return array<string, mixed>
     */
    public function tataLetakSertifikat(CalibrationSession $sesi): array
    {
        return [
            ...parent::tataLetakSertifikat($sesi),
            'satuan_baris_sendiri' => false,
            // B1 / R7: dua baris Capacity/Graduation (nm, %T).
            'kapasitas_master' => ['graduasi' => 'baris'],
        ];
    }

    /**
     * Capacity/Graduation master `SERTIFIKAT!F12:K13` (dua baris):
     * `200-700 nm / 0.01 nm` (`INPUT DATA!G14`/`G16`) dan `0-100 %T / 0.001 %T`
     * (`E14`/`E16`). Dibaca dari isian teknisi di blok `spesifikasi_alat`
     * (`rentang_ukur_panjang_gelombang`, `resolusi_panjang_gelombang`,
     * `rentang_ukur_transmitan`, `resolusi_transmitan`) — tepat sel yang sama
     * di master. Salah satu dari keempatnya kosong = bentuk lama
     * (`CertificateSnapshotBuilder::kapasitasGraduasi`), tidak ditebak.
     *
     * @return list<string>|null
     */
    public function kapasitasBarisMaster(CalibrationSession $sesi): ?array
    {
        $spek = is_array($sesi->spesifikasi_alat) ? $sesi->spesifikasi_alat : [];
        $kunci = [
            'rentang_ukur_panjang_gelombang', 'resolusi_panjang_gelombang',
            'rentang_ukur_transmitan', 'resolusi_transmitan',
        ];

        foreach ($kunci as $k) {
            if (! is_scalar($spek[$k] ?? null) || trim((string) $spek[$k]) === '') {
                return null;
            }
        }

        return [
            $this->barisKapasitas((string) $spek['rentang_ukur_panjang_gelombang'], self::SATUAN_PANJANG_GELOMBANG, (string) $spek['resolusi_panjang_gelombang']),
            $this->barisKapasitas((string) $spek['rentang_ukur_transmitan'], self::SATUAN_TRANSMITAN, (string) $spek['resolusi_transmitan']),
        ];
    }

    /**
     * Kolom Standard Value nulis `334,0` · `460,0` · `748,0` · `100,0` di
     * master — nol di belakang DIPERTAHANKAN, beda dari Turbidimeter.
     */
    public function nolBelakangStandarDibuang(): bool
    {
        return false;
    }

    /**
     * Format sel lembar SERTIFIKAT master (K-50-15) dari `format_sertifikat`
     * peta sel: Standard/UUT/Correction `0.0` di ketiga blok (`C19:O52`),
     * U95 `0.00` (`M29`/`M43`/`M53`), k `0` (`Q30`/`Q44`/`Q54`) — sama dengan
     * [desimalSertifikat], [desimalU95], [desimalFaktorCakupan] dan
     * [nolBelakangStandarDibuang] di atas. Hanya cetak.
     *
     * @return array<string, string>
     */
    public function formatKolomSertifikat(CalibrationSession $sesi, float $titikUkur, ?string $satuan = null): array
    {
        return $this->formatSertifikatMaster(null, $titikUkur);
    }

    /**
     * Koreksi negatif yang membulat ke nol dicetak TANPA minus, ngikut master.
     *
     * Buktinya di blok %T: titik 0 %T koreksinya -0,000666… dan titik 100 %T
     * koreksinya -0,002666… — dua-duanya negatif, dua-duanya tercetak `0,0` di
     * `SERTIFIKAT!Q48` & `Q52`. Sama kayak Conductivity, beda dari
     * Turbidimeter/pH/Chlorine yang nyetak `-0,0`.
     */
    public function tandaNolDicetak(): bool
    {
        return false;
    }

    public function punyaToleransi(): bool
    {
        return false;
    }

    /**
     * @return list<array{titik: float, standar: list<string>}>
     */
    public function standarPerTitik(): array
    {
        $pasangan = [];

        foreach (self::TITIK as $blok) {
            foreach ($blok['nilai'] as $nilai) {
                $pasangan[] = ['titik' => $nilai, 'standar' => $blok['standar']];
            }
        }

        return $pasangan;
    }

    /**
     * SENGAJA `null`. Alat ini nggak punya budget per titik — U95-nya lahir
     * per KELOMPOK lewat [hitungPerGrup]. Balik `null` bikin
     * `GumCalculator::hitungTitik()` jatuh ke jalur CMC apa adanya kalau suatu
     * saat kepanggil buat alat ini, bukan nyusun budget karangan yang
     * kelihatan sah.
     */
    public function komponenBudget(
        CalibrationCapability $kemampuan,
        Equipment $equipment,
        Standard $standard,
        float $titikUkur,
        float $typeA,
        int $n,
        ?float $suhuRuang = null,
        array $konteksTitik = [],
    ): ?array {
        return null;
    }

    /**
     * Hitung seluruh sesi per KELOMPOK — pengganti jalur per-titik buat alat ini.
     *
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>, standard: Standard}>  $titik
     * @return array{hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    public function hitungPerGrup(array $titik, Equipment $equipment): ?array
    {
        if ($titik === []) {
            return ['hitungan' => [], 'belum_dihitung' => []];
        }

        $kemampuan = $this->kemampuanPerGrup($equipment);

        $perGrup = [];
        $belumDihitung = [];

        foreach ($titik as $t) {
            $grup = $this->grupTitik((float) $t['titik_ukur']);

            // Titik yang nggak dikenal DIBUANG dengan alasan yang kebaca, bukan
            // dipaksa masuk kelompok terdekat. Salah kelompok = U95 kelompok
            // lain kecetak di sertifikat, dan itu nggak keliatan salah.
            if ($grup === null) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'Nilai standar %s nggak ada di daftar titik Spectrophotometer (Holmium/Didynium/%%T) — '
                        .'nggak bisa ditentukan masuk kelompok mana, jadi U95-nya nggak dihitung.',
                        $t['titik_ukur'],
                    ),
                ];

                continue;
            }

            if (! isset($kemampuan[$grup])) {
                $belumDihitung[] = [
                    'titik_ke' => (int) $t['titik_ke'],
                    'alasan' => sprintf(
                        'CMC buat "%s" belum ada di master kemampuan kalibrasi — jalankan '
                        .'SpectrophotometerCapabilitySeeder dulu.',
                        self::TITIK[$grup]['parameter_cmc'],
                    ),
                ];

                continue;
            }

            $perGrup[$grup][] = $t;
        }

        $hitungan = [];

        foreach ($perGrup as $grup => $anggota) {
            foreach ($this->hitungSatuGrup($grup, $anggota, $kemampuan[$grup]) as $baris) {
                $hitungan[] = $baris;
            }
        }

        usort($hitungan, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);
        usort($belumDihitung, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['hitungan' => $hitungan, 'belum_dihitung' => $belumDihitung];
    }

    /**
     * Satu kelompok → baris `uncertainty_calculations` buat tiap titiknya.
     *
     * Semua titik satu kelompok bawa uc / veff / k / U95 yang SAMA — itu memang
     * yang dicetak sertifikatnya (satu baris `Uncertainty U95% = ± …` per blok,
     * bukan per titik). Yang beda per titik cuma rata-rata, koreksi, STDEV, dan
     * Type A-nya sendiri.
     *
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>, standard: Standard}>  $anggota
     * @return list<array<string, mixed>>
     */
    private function hitungSatuGrup(string $grup, array $anggota, CalibrationCapability $kemampuan): array
    {
        $blok = self::TITIK[$grup];
        $standar = $anggota[0]['standard'];

        $hasil = ($this->kalkulator ??= new SpectrophotometerCalculator)->hitungGrup(
            array_map(static fn (array $t): array => [
                'titik_ke' => (int) $t['titik_ke'],
                'titik_ukur' => (float) $t['titik_ukur'],
                'pembacaan' => $t['pembacaan'],
            ], $anggota),
            [
                'grup' => $grup,
                'satuan' => $blok['satuan'],
                'nama_standar' => (string) $standar->nama,
                'u_standar' => (float) ($standar->ketidakpastian ?? 0.0),
                'k_standar' => (float) ($standar->faktor_cakupan ?: 2.0),
                'resolusi' => $blok['resolusi'],
                'cmc' => (float) $kemampuan->ketidakpastian_terbaik,
                // Parameter keputusan metode: titik yang tidak ikut MAX STDEV. Kosong
                // (bawaan) = semua titik, persis perilaku sebelum parameter ada.
                ...$this->spekStdevMaks($grup),
            ],
        );

        $audit = $this->jejakAudit($hasil, $kemampuan);

        // RSS komponen Type B doang — yang IKUT dijumlah master DAN bukan
        // pengulangan. Aturannya identik sama `GumCalculator::hitungDariBudget()`
        // biar dua jalur ini nggak beda arti buat kolom yang sama.
        $typeB = sqrt(array_sum(array_map(
            static fn (array $k): float => ($k['u'] * $k['ci']) ** 2,
            array_filter(
                $hasil['budget'],
                static fn (array $k): bool => $k['disertakan'] && $k['distribusi'] !== 't-student',
            ),
        )));

        $sekarang = Carbon::now();

        return array_map(static fn (array $t): array => [
            'standard_id' => $standar->id,
            'titik_ke' => $t['titik_ke'],
            'titik_ukur' => $t['titik_ukur'],
            'rata_rata' => $t['rata_rata'],
            'error' => $t['error'],
            'koreksi' => $t['koreksi'],
            'standar_deviasi' => $t['standar_deviasi'],
            'jumlah_pengulangan' => $t['jumlah_pengulangan'],
            'type_a' => $t['type_a'],
            'type_b_components' => $audit,
            'type_b' => $typeB,
            'ketidakpastian_gabungan' => $hasil['ketidakpastian_gabungan'],
            'faktor_cakupan_k' => $hasil['faktor_cakupan_k'],
            'derajat_kebebasan_efektif' => $hasil['derajat_kebebasan_efektif'],
            'ketidakpastian_diperluas' => $hasil['u95_sertifikat'],
            // Spectrophotometer nggak divonis PASS/FAIL — lihat [punyaToleransi].
            'toleransi' => null,
            'keputusan' => null,
            'metode' => $kemampuan->metode,
            'calculated_at' => $sekarang,
        ], $hasil['titik']);
    }

    /**
     * `stdev_maks_kecualikan_nm` untuk satu kelompok, dari parameter keputusan
     * metode `spectrophotometer.max_stdev_holmium`. Hanya kelompok Holmium yang
     * punya pengecualian di workbook (`PERHITUNGAN!M36 =MAX(M27:M35)`; M49 dan M67
     * memuat semua titik). Pilihan bawaan `semua_titik` tidak menambah kunci apa pun.
     *
     * @return array<string, list<float>>
     */
    private function spekStdevMaks(string $grup): array
    {
        if ($grup !== SpectrophotometerCalculator::GRUP_HOLMIUM) {
            return [];
        }

        $putusan = app(ParameterKeputusanMetode::class)->putusan(self::PARAMETER_MAX_STDEV_HOLMIUM);

        return $putusan->nilai === 'tanpa_titik_pertama'
            ? ['stdev_maks_kecualikan_nm' => [(float) $putusan->data['titik_dikecualikan_nm']]]
            : [];
    }

    /**
     * Rincian budget buat kolom `type_b_components`, bentuknya sama persis
     * kayak yang dikeluarin `GumCalculator::hitungDariBudget()` supaya layar
     * & lembar perhitungan nggak perlu tau alat ini beda.
     *
     * @param  array<string, mixed>  $hasil
     * @return list<array<string, mixed>>
     */
    private function jejakAudit(array $hasil, CalibrationCapability $kemampuan): array
    {
        $audit = array_map(static fn (array $k): array => [
            'sumber' => $k['sumber'],
            'keterangan' => $k['keterangan'],
            'distribusi' => $k['distribusi'],
            'nilai' => $k['u'] * $k['ci'],
            'u_baku' => $k['u'],
            'ci' => $k['ci'],
            'vi' => $k['vi'],
            // Ditulis eksplisit, termasuk waktu `true`: pembaca jejak audit
            // harus bisa lihat komponen mana yang IKUT tanpa hafal kuirk master.
            'disertakan' => $k['disertakan'],
            'alasan_dikecualikan' => $k['alasan_dikecualikan'] ?? null,
        ], $hasil['budget']);

        foreach ($hasil['catatan_audit'] as $catatan) {
            $audit[] = [
                'sumber' => $catatan['kode'],
                'keterangan' => $catatan['pesan'],
                'distribusi' => '-',
                'nilai' => $catatan['nilai'] ?? $catatan['ketidakpastian_diperluas'] ?? $hasil['cmc'],
            ];
        }

        // Jejak parameter keputusan metode (nilai + versi penetapan): sesudah baris
        // budget dan catatan audit, sebelum `titik_luar_rentang_cmc` di bawah (baris
        // itu, bila ada, bergeser satu posisi; konsumen mencari lewat `sumber`,
        // bukan lewat indeks).
        foreach ($this->jejakParameterMetode() as $baris) {
            $audit[] = $baris;
        }

        // Titik di luar rentang CMC yang diakreditasi TETAP dihitung & dicetak
        // (master pun begitu: baris Holmium 279,6 nm ada di sertifikat padahal
        // CMC-nya dinyatakan 283–641 nm), tapi faktanya dicatat — kalau nggak,
        // nggak ada yang tau sertifikatnya ngeklaim di luar ruang lingkup.
        $luar = array_values(array_filter(
            $hasil['titik'],
            static fn (array $t): bool => $t['titik_ukur'] < (float) $kemampuan->range_min
                || $t['titik_ukur'] > (float) $kemampuan->range_max,
        ));

        if ($luar !== []) {
            $audit[] = [
                'sumber' => 'titik_luar_rentang_cmc',
                'keterangan' => sprintf(
                    'Titik %s di luar rentang CMC terakreditasi %s–%s %s ("%s"). '
                    .'Ikut master: tetap dihitung & dicetak, lantai CMC tetap dipakai.',
                    implode(', ', array_column($luar, 'titik_ukur')),
                    $kemampuan->range_min, $kemampuan->range_max,
                    $kemampuan->satuan ?? '', $kemampuan->parameter ?? '',
                ),
                'distribusi' => '-',
                'nilai' => (float) $kemampuan->ketidakpastian_terbaik,
            ];
        }

        return $audit;
    }

    /**
     * Baris CMC per kelompok, dicocokin lewat `calibration_capabilities.parameter`
     * — BUKAN lewat rentang angka.
     *
     * Rentangnya nggak bisa jadi kunci: Holmium 283–641 nm dan Didynium 474–810
     * nm tumpang tindih 167 nm, jadi titik 536,3 nm cocok ke dua-duanya dan
     * `GumCalculator::kemampuanUntukTitik()` (yang milih `range_max` terdekat)
     * bakal milih salah satunya secara kebetulan. Yang nentuin kelompok itu
     * FILTER yang dipakai, dan itu diketahui dari [TITIK], bukan dari angkanya.
     *
     * @return array<string, CalibrationCapability>
     */
    private function kemampuanPerGrup(Equipment $equipment): array
    {
        $parameter = array_column(self::TITIK, 'parameter_cmc');

        $master = CalibrationCapability::query()
            ->where('nama_alat', $this->namaAlatKemampuan())
            ->when(
                $equipment->equipment_category_id !== null,
                fn ($q) => $q->where('equipment_category_id', $equipment->equipment_category_id),
            )
            // Organisasi disaring juga, bukan cuma kategori. `organization_id`
            // di baris kemampuan bisa BEDA dari organisasi kategorinya (baris
            // milik lab A yang nangkring di kategori lab B), dan baris kayak
            // gitu lolos saringan kategori bulat-bulat — lalu angka CMC lab A
            // kepasang di sertifikat lab B.
            ->when(
                $equipment->organization_id !== null,
                fn ($q) => $q->milikOrganisasi($equipment->organization_id),
            )
            ->whereIn('parameter', $parameter)
            ->get()
            ->keyBy('parameter');

        $hasil = [];

        foreach (self::TITIK as $grup => $blok) {
            $cocok = $master->get($blok['parameter_cmc']);

            if ($cocok !== null) {
                $hasil[$grup] = $cocok;
            }
        }

        return $hasil;
    }

    /**
     * @return array<string, mixed>
     */
    public function bentukLembarKerja(bool $untukAdmin = false, ?Equipment $equipment = null): array
    {
        $bentuk = $this->bentukLengkap();
        $bentuk = $this->tautkanStandar($bentuk, $equipment);
        $bentuk = $this->tautkanStandarSpektro($bentuk, $equipment);
        $bentuk = $this->isiPilihanThermohygro($bentuk, $equipment);

        if ($untukAdmin) {
            $bentuk['bagian'][] = $this->bagianAdmin();
            $bentuk['untuk'] = 'admin';

            return $bentuk;
        }

        $bentuk['untuk'] = 'teknisi';
        $bentuk['bagian'] = array_map(
            fn (array $bagian): array => [
                ...$bagian,
                'field' => array_values(array_filter(
                    $bagian['field'] ?? [],
                    fn (array $field): bool => ! $field['hanya_admin'],
                )),
            ],
            $bentuk['bagian'],
        );

        return $bentuk;
    }

    /**
     * @return array<string, mixed>
     */
    private function bentukLengkap(): array
    {
        return [
            'kode_dokumen' => self::KODE_DOKUMEN,
            // Tercetak di kertas sebagai "2. Calibration Methode :
            // SIDIK-IK-CAL-0508" — teknisi melihatnya, tapi nggak mengisinya.
            // `calibration_method_id` tetap `hanya_admin` karena yang dipilih
            // admin itu BARIS master metode, bukan teks ini.
            'kode_metode' => self::KODE_METODE,
            // Persis judul di kepala cetakan Rev.5, termasuk "UV/VIS"-nya.
            'judul' => 'Calibration Worksheet - UV/VIS Spectrophotometer',
            'jumlah_pengulangan' => self::JUMLAH_PENGULANGAN,
            'larutan_standar' => array_merge(...array_map(
                static fn (array $blok): array => $blok['nilai'],
                array_values(self::TITIK),
            )),
            // Satuan lembar ini CAMPUR — tiap tabel & tiap baris bawa satuannya
            // sendiri. Kunci ini diisi satuan blok pertama cuma buat pemakai
            // lama yang belum baca per baris.
            'satuan' => self::SATUAN_PANJANG_GELOMBANG,
            'satuan_campuran' => [self::SATUAN_PANJANG_GELOMBANG, self::SATUAN_TRANSMITAN],
            'satuan_suhu' => '°C',
            'semua_kolom_opsional' => true,
            'catatan_pengisian' => 'Kolom yang belum bisa diisi di lapangan boleh dikosongin — '
                .'lembar kerja tetap bisa dikirim. Tiap kelompok (Holmium / Didynium / %T) punya '
                .'SATU U95 bersama yang dihitung dari STDEV terbesar di kelompok itu, jadi titik '
                .'yang kosong ngurangin dasar hitungnya.',
            'bagian' => [
                [
                    'kode' => 'identitas_alat',
                    'halaman' => 1,
                    'judul' => 'EQUIPMENT IDENTITY AND CUSTOMER DATA',
                    'field' => [
                        $this->field('tanggal_terima', 'Received Date', 'tanggal'),
                        $this->field('tanggal_kalibrasi', 'Calibration Date', 'tanggal'),
                        $this->field('equipment_id', 'Equipment', 'pilihan', sumber: 'master_alat'),
                        $this->field('equipment.nama_alat', '1. Name', 'teks', sumber: 'otomatis'),
                        // DIKETIK TEKNISI, bukan ditarik dari master alat.
                        //
                        // Alat ini punya DUA skala — `0–100 %T` dan
                        // `200–700 nm`, resolusi `0,001 %T` dan `0,01 nm` —
                        // sementara `equipments` cuma punya satu `satuan` +
                        // satu pasang range. Apa pun yang dipilih otomatis dari
                        // situ pasti salah separuh, dan salahnya kecetak di
                        // sertifikat sebagai Capacity/Graduation.
                        //
                        // Dua kolom yang LABEL-nya sama digambar sebaris sama
                        // layar, persis lembar cetaknya.
                        $this->field('spesifikasi_alat.rentang_ukur_transmitan', '2. Range', 'teks', satuan: self::SATUAN_TRANSMITAN),
                        $this->field('spesifikasi_alat.rentang_ukur_panjang_gelombang', '2. Range', 'teks', satuan: self::SATUAN_PANJANG_GELOMBANG),
                        $this->field('spesifikasi_alat.resolusi_transmitan', '3. Sensitivity/Resolusi', 'teks', satuan: self::SATUAN_TRANSMITAN),
                        $this->field('spesifikasi_alat.resolusi_panjang_gelombang', '3. Sensitivity/Resolusi', 'teks', satuan: self::SATUAN_PANJANG_GELOMBANG),
                        $this->field('alat_model', '4. Type/Model', 'teks'),
                        $this->field('alat_serial_number', '5. Serial Number', 'teks'),
                        $this->field('alat_merk', '6. Manufacture', 'teks'),
                        // Kapasitas maksimum NGGAK ada kotaknya di cetakan
                        // Rev.5 — yang tercetak cuma Range & Sensitivity. Tetap
                        // disodorkan karena workbook masternya minta
                        // (`INPUT_DATA` baris "Kapasitas Max. : 100 %T"), tapi
                        // ditandai supaya layar bisa naruh di luar blok yang
                        // niru kertas. Nggak nyentuh sertifikat: Capacity/
                        // Graduation di sertifikat dibaca dari `equipments`
                        // (CertificateSnapshotBuilder::kapasitasGraduasi()),
                        // bukan dari sini.
                        $this->field(
                            'spesifikasi_alat.kapasitas_maks_transmitan',
                            'Kapasitas Max.',
                            'teks',
                            satuan: self::SATUAN_TRANSMITAN,
                            diKertas: false,
                        ),
                        // "Thermohygro used" di Rev.5 ada di kepala lembar,
                        // sebaris sama Received/Calibration Date — BUKAN nomor 6
                        // blok EQUIPMENT (nomor 6 di kertas itu Manufacture).
                        // Makanya labelnya nggak lagi bernomor.
                        $this->field(
                            'thermohygro_standard_id',
                            'Thermohygro used',
                            'pilihan',
                            sumber: 'master_thermohygro',
                        ),
                    ],
                ],
                [
                    'kode' => 'pemilik',
                    'halaman' => 1,
                    'judul' => 'OWNER',
                    'field' => [
                        $this->field('pemilik_nama', '1. Name', 'teks'),
                        $this->field('pemilik_alamat', '2. Address', 'teks_panjang'),
                    ],
                ],
                [
                    'kode' => 'usage_check',
                    'halaman' => 1,
                    'judul' => 'Standar Used',
                    'baris' => self::STANDARD_TERCETAK,
                    'field' => [
                        $this->field('standar_dicek.*.dipakai', 'Usage Check', 'centang'),
                        $this->field('standar_dicek.*.keterangan', 'Keterangan', 'teks'),
                    ],
                ],
                [
                    'kode' => 'data_kalibrasi',
                    'halaman' => 1,
                    'judul' => 'CALIBRATION DATA',
                    'field' => [
                        $this->field('lokasi', '1. Location', 'pilihan', pilihan: [
                            ['nilai' => 'lab', 'label' => 'Inlab'],
                            ['nilai' => 'onsite', 'label' => 'Insitu'],
                        ]),
                        // Kalibrasi di tempat pelanggan ditulis `Insitu
                        // (PT. Niaga Contoh)` di sertifikat. Nama tempatnya DIKETIK
                        // teknisi, bukan disalin dari pelanggan pemilik alat:
                        // satu kunjungan bisa dikerjakan di pabrik lain milik
                        // grup yang sama, dan yang sah di dokumen adalah tempat
                        // alatnya beneran diukur.
                        $this->field('lokasi_nama', 'Nama Tempat (Insitu)', 'teks', tampilKalau: self::TAMPIL_KALAU_INSITU),
                        $this->field('teknisi.kode', 'Technician ID', 'teks', sumber: 'otomatis'),
                        $this->field(
                            'room_id',
                            'Ruangan (Inlab)',
                            'pilihan',
                            sumber: 'master_ruangan',
                            tampilKalau: self::TAMPIL_KALAU_INLAB,
                        ),
                        $this->field(
                            'calibration_method_id',
                            '2. Calibration Methode',
                            'pilihan',
                            sumber: 'master_metode',
                        ),
                    ],
                ],
                [
                    'kode' => 'hasil',
                    'halaman' => 1,
                    'judul' => 'CALIBRATION RESULT',
                    'field' => [
                        // Urutannya niru tabel Env. Condition di kertas:
                        // Time | Temperature | Humidity, dua baris First & End.
                        // `waktu_*` bertipe `waktu` (jam:menit) — tipe baru,
                        // cuma lembar ini yang punya kolomnya. Lihat migrasi
                        // 2026_08_13_170000.
                        $this->field('waktu_awal', 'Env. Condition — First', 'waktu'),
                        $this->field('suhu_awal', 'Env. Condition — First', 'angka', satuan: '°C'),
                        $this->field('kelembaban_awal', 'Env. Condition — First', 'angka', satuan: '%RH'),
                        $this->field('waktu_akhir', 'Env. Condition — End', 'waktu'),
                        $this->field('suhu_akhir', 'Env. Condition — End', 'angka', satuan: '°C'),
                        $this->field('kelembaban_akhir', 'Env. Condition — End', 'angka', satuan: '%RH'),
                    ],
                    'tabel' => array_map(
                        fn (string $grup): array => $this->tabelGrup($grup),
                        array_keys(self::TITIK),
                    ),
                ],
                [
                    // Bagian ini SENGAJA nggak punya field input. Lihat catatan
                    // SRE di dokumentasi kelas: sumber angkanya `#REF!` di
                    // master, jadi nggak ada yang sah buat diisi.
                    'kode' => 'sre',
                    'halaman' => 1,
                    'judul' => 'SRE (Stray Radiant Energy)',
                    'status' => 'sumber_belum_ada',
                    // Cetakan Rev.5 juga nggak punya blok ini: yang ada cuma
                    // "1. Wave Length Calibration" dan "2. Absorbans or
                    // Transmitan Calibration". Jadi nggak ada kertas yang bisa
                    // diisi, DAN nggak ada angka master yang sah.
                    'di_kertas' => false,
                    'catatan' => 'Belum diimplementasikan, dan nggak ada kotaknya di cetakan '
                        .'SIDIK-FM-CAL-0511_Rev.5 (CALIBRATION RESULT cuma punya "1. Wave Length '
                        .'Calibration" & "2. Absorbans or Transmitan Calibration"). Di master, nilai '
                        .'standar SRE hilang (SERTIFIKAT!C57 & O57 = #REF!), budget-nya #DIV/0! '
                        .'(PERHITUNGAN U95%!AA65-AA66), faktor cakupannya bukan t-student, dan CMC-nya '
                        .'nunjuk balik ke hasil hitungnya sendiri. Backend nggak nyetak angka SRE sampai '
                        .'lab nyediakan lembar sumber yang sah.',
                    'field' => [],
                ],
                [
                    'kode' => 'penutup',
                    'halaman' => 1,
                    'judul' => 'Catatan & Tanda Tangan',
                    'field' => [
                        $this->field('catatan_teknisi', 'Catatan', 'teks_panjang'),
                        $this->field('teknisi.nama', 'Calibrated by', 'teks', sumber: 'otomatis'),
                        $this->field('reviewer.nama', 'Checked by', 'teks', sumber: 'otomatis'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bagianAdmin(): array
    {
        return [
            'kode' => 'administratif',
            'halaman' => 1,
            'judul' => 'Data Administratif (Admin)',
            'field' => [
                $this->field('nomor_order', 'Order Number', 'teks', hanyaAdmin: true),
                $this->field('certificate.nomor', 'Certificate Number', 'teks', sumber: 'otomatis', hanyaAdmin: true),
                $this->field('suhu_ketidakpastian', 'U95% Suhu', 'angka', sumber: 'otomatis', satuan: '°C', hanyaAdmin: true),
                $this->field('kelembaban_ketidakpastian', 'U95% Kelembaban', 'angka', sumber: 'otomatis', satuan: '%RH', hanyaAdmin: true),
            ],
        ];
    }

    /**
     * Satu tabel hasil per kelompok. `tahap` dipakai sebagai IDENTITAS TABEL di
     * layar, dan buat Spectrophotometer isinya kode kelompok — bukan
     * before/after adjustment. Alat ini nggak punya tahap adjustment: master-nya
     * cuma sekali baca per titik.
     *
     * @return array<string, mixed>
     */
    private function tabelGrup(string $grup): array
    {
        $blok = self::TITIK[$grup];

        return [
            'tahap' => 'sesudah_adjustment',
            'grup' => $grup,
            'judul' => self::JUDUL_KERTAS[$grup],
            'satuan' => $blok['satuan'],
            // Bentuk tabel seperti di lembar cetak — lihat catatan di [TITIK].
            //
            // Blok %T NGGAK punya kolom "No." di kertas: kolom kirinya dipakai
            // `λ (nm)` yang kegabung buat seluruh tabel.
            'nomor_baris' => $blok['kolom_tetap'] === null,
            'judul_nilai' => $blok['judul_nilai'],
            'judul_pengulangan' => 'Measurement Result',
            'prefiks_pengulangan' => 'X',
            'pengulangan_per_baris' => $blok['pengulangan_per_baris'],
            // Cuma dipakai perintah yang menggambar kertasnya — lihat [TITIK].
            'pita_cetak' => $blok['pita_cetak'],
            'kolom_tetap' => $blok['kolom_tetap'],
            'catatan' => $blok['catatan'],
            'baris' => array_map(
                fn (float $nilai): array => [
                    'titik_ukur' => $nilai,
                    // Label ditulis kayak di KERTAS: satu desimal, koma —
                    // `279,6` & `0,0`, bukan `279.60` & `0.000`. Yang dua/tiga
                    // desimal itu resolusi PEMBACAAN alatnya (`desimal` di
                    // bawah), bukan cara nilai standarnya tercetak.
                    'label' => number_format($nilai, 1, ',', ''),
                    'resolusi' => $blok['resolusi'],
                    'desimal' => $blok['desimal'],
                    'satuan' => $blok['satuan'],
                ],
                $blok['nilai'],
            ),
            'kolom' => [
                [
                    'kode' => 'pembacaan',
                    'label' => $blok['satuan'],
                    'tipe' => 'angka',
                    'satuan' => $blok['satuan'],
                ],
            ],
            'pengulangan' => range(1, $blok['pengulangan']),
        ];
    }

    /**
     * Stempel `standard_id` ke tiap baris tabel hasil.
     *
     * Nulis sendiri, nggak makai [CalibrationProfile::tautkanStandarTitik],
     * karena toleransi pasangan di sana RELATIF 2% dan itu jebol buat alat ini
     * — lihat alasannya di [TOLERANSI_TITIK].
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    private function tautkanStandarSpektro(array $bentuk, ?Equipment $equipment = null): array
    {
        $master = $this->masterStandarTertaut($equipment);

        foreach ($bentuk['bagian'] as $i => $bagian) {
            foreach ($bagian['tabel'] ?? [] as $j => $tabel) {
                $nama = self::TITIK[$tabel['grup']]['standar'];

                $standar = $this->cocokkanStandar($master, $nama);

                foreach ($tabel['baris'] as $k => $baris) {
                    $bentuk['bagian'][$i]['tabel'][$j]['baris'][$k] = [
                        ...$baris,
                        'standard_id' => $standar?->id,
                        'standard_nama' => $standar?->nama,
                    ];
                }
            }
        }

        return $bentuk;
    }

    /**
     * Cocokin baris STANDARD tercetak ke master `standards` lab (nama/serial).
     *
     * @param  array<string, mixed>  $bentuk
     * @return array<string, mixed>
     */
    private function tautkanStandar(array $bentuk, ?Equipment $equipment = null): array
    {
        $master = $this->masterStandarTertaut($equipment);

        foreach ($bentuk['bagian'] as $i => $bagian) {
            if (($bagian['kode'] ?? null) !== 'usage_check') {
                continue;
            }

            $bentuk['bagian'][$i]['baris'] = array_map(
                function (array $baris) use ($master): array {
                    $cocok = $this->cocokkanStandar($master, $baris['cocok']);

                    return [
                        'label' => $baris['label'],
                        'standard_id' => $cocok?->id,
                        'serial_number' => $cocok?->serial_number,
                        'no_sertifikat' => $cocok?->no_sertifikat,
                        'tertelusur_ke' => $cocok?->tertelusur_ke,
                        'terdaftar' => $cocok !== null,
                    ];
                },
                $bentuk['bagian'][$i]['baris'],
            );
        }

        return $bentuk;
    }

    /**
     * Override, dan sebabnya URUTAN KUNCI.
     *
     * Lembar ini menandai field yang tidak tercetak di kertas lewat
     * `di_kertas`, dan di keluarannya kunci itu duduk SEBELUM `tampil_kalau`.
     * Jalur `$ekstra` milik [CalibrationProfile::field] menyebar isinya paling
     * belakang, jadi memakainya menggeser urutan kunci — dan bentuk field ini
     * ikut tercetak ke bentuk lembar yang dibandingkan utuh oleh test.
     *
     * `$diKertas` ditaruh paling belakang di TANDA TANGAN (bukan di keluaran)
     * supaya sejalan dengan induknya; semua pemanggilnya memakai argumen
     * bernama, jadi urutan parameter tidak menyentuh satu pun pemanggil.
     */
    /**
     * @param  list<array<string, string>>  $pilihan
     * @return array<string, mixed>
     */
    protected function field(
        string $kode,
        string $label,
        string $tipe,
        ?string $sumber = null,
        ?string $satuan = null,
        array $pilihan = [],
        bool $hanyaAdmin = false,
        ?array $tampilKalau = null,
        array $ekstra = [],
        bool $diKertas = true,
    ): array {
        return [
            'kode' => $kode,
            'label' => $label,
            'tipe' => $tipe,
            'wajib' => false,
            'sumber' => $sumber,
            'satuan' => $satuan,
            'pilihan' => $pilihan,
            'hanya_admin' => $hanyaAdmin,
            // false = kotaknya NGGAK ada di cetakan SIDIK-FM-CAL-0511_Rev.5.
            // Bukan buat disembunyikan — buat dibedakan, biar teknisi yang
            // ngisi sambil ngeliat kertas nggak nyari kotak yang nggak ada di
            // tangannya.
            'di_kertas' => $diKertas,
            'tampil_kalau' => $tampilKalau,
        ];
    }

    /** Master Spectrophotometer: `PERHITUNGAN!G14` format `General` → `21,61`. */
    public function desimalSuhuEnv(): ?int
    {
        // K-50-15, pemilik 20 Okt 2026 ("ikut master semua"): sel lembar
        // SERTIFIKAT `170!S11` berformat `0.0` (21.6), bukan General.
        return 1;
    }

    /** Master Spectrophotometer: `PERHITUNGAN!G15` format `General` → `56,5`. */
    public function desimalKelembabanEnv(): ?int
    {
        // `170!S12` berformat `0` (57). Lihat [desimalSuhuEnv].
        return 0;
    }
}
