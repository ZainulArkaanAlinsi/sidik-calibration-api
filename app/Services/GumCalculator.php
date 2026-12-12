<?php

namespace App\Services;

use App\Models\CalibrationCapability;
use App\Models\Equipment;
use App\Models\Standard;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Support\SnapshotCmc;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Perhitungan ketidakpastian ngikutin JCGM 100:2008 (GUM):
 * Type A + Type B → gabungan (u_c) → diperluas (U = k · u_c).
 *
 * Keputusan PASS/FAIL pakai *guarded acceptance* (ILAC-G8): alat baru lulus
 * kalau |error| DITAMBAH U masih masuk toleransi — bukan cuma |error| <=
 * toleransi. Bedanya kelihatan pas error mepet batas: alat yang errornya 0.047
 * dari toleransi 0.05 itu "lulus" versi simple acceptance, padahal ketidakpastian
 * pengukurannya sendiri udah nyebrang batas. Keputusan lab, 14 Jul.
 *
 * Semua angka di sini DISIMPAN ke `uncertainty_calculations`, nggak dihitung
 * ulang tiap dibaca — sertifikat 5 tahun lalu harus tetap nunjukin angka yang
 * sama walaupun rumusnya udah berubah.
 */
class GumCalculator
{
    /**
     * Faktor cakupan dikunci 2 (tingkat kepercayaan ~95%), ngikutin lampiran
     * akreditasi LK-285-IDN — bukan diambil dari tabel-t per sesi. Derajat
     * kebebasan efektif tetap dihitung & disimpen buat jejak audit.
     */
    public const FAKTOR_CAKUPAN = 2.0;

    /** Type A butuh sebaran; satu pembacaan doang nggak punya standar deviasi. */
    public const MIN_PENGULANGAN = 2;

    /**
     * Batas atas derajat kebebasan efektif yang boleh disimpen.
     *
     * Kolom `uncertainty_calculations.derajat_kebebasan_efektif` itu
     * decimal(20,8) — bagian bulatnya cuma 12 digit. v_eff di atas itu bikin
     * MySQL nolak baris (`SQLSTATE[22003] Out of range`) dan pengiriman lembar
     * kerjanya balik HTTP 500. Sumber utamanya udah ditutup di
     * [standarDeviasiSampel], tapi penjaganya ditaruh di sini JUGA karena yang
     * dipertaruhkan bukan angkanya: kalau ada satu jalur budget lain yang
     * ngasih penyebut Welch-Satterthwaite mendekati nol, yang ilang itu
     * kerjaan teknisi di lapangan, bukan sekadar satu kolom audit.
     *
     * Nilai ini nggak ngubah `k` sama sekali: t(0,975; v) buat v ≥ 1e6 udah
     * sama dengan t(0,975; ∞) = 1,95996 sampai 10+ digit. Jadi v_eff yang
     * kepotong artinya "praktis tak hingga", persis kayak sebelumnya.
     */
    private const MAKS_V_EFF = 999_999_999_999.0;

    /**
     * Batas geser titik ukur dari titik nominal kemampuan (CMC) sebelum
     * dianggap BUKAN titik yang sama. Nilai sertifikat buffer/standar asli
     * di data pH cuma geser 0.009-0.021 dari nominalnya (3.99 vs 4, 6.9889
     * vs 7, 9.9789 vs 10) — 0.1 ngasih margin ~5x dari itu, jauh di bawah
     * jarak antar titik nominal (min. 3, buat pH 4 ke 7). Lihat
     * kemampuanUntukTitik(): titik ukur beneran BEDA (mis. 3.5) TIDAK boleh
     * ikut kepasangin CMC titik nominal terdekat cuma karena round()-nya
     * kebetulan sama.
     */
    private const MAX_DRIFT_TITIK_TUNGGAL = 0.1;

    /**
     * Batas geser RELATIF, dipakai bareng [MAX_DRIFT_TITIK_TUNGGAL] lewat
     * `max()` — lihat alasannya di `kemampuanUntukTitik()`.
     *
     * 0,5% itu ~3x geseran koreksi suhu terbesar yang beneran kejadian di data
     * (111 → 111,193568 = 0,17%), dan masih ratusan kali lebih sempit dari
     * jarak antar titik CMC mana pun.
     */
    private const DRIFT_RELATIF_TITIK = 0.005;

    /**
     * Cache kemampuan kalibrasi per `organization_id:equipment_category_id`,
     * seumur hidup instance ini (satu request lewat DI, lihat
     * CalibrationController) — bukan cache lintas-request.
     *
     * Organisasinya IKUT jadi kunci, bukan cuma kategorinya. Isi cache-nya
     * sekarang hasil saringan per lab (lihat [kemampuanUntukTitik]), jadi kunci
     * yang cuma kategori bikin daftar kandidat lab pertama kepakai lagi buat
     * alat lab kedua di request yang sama — persis kebocoran yang saringannya
     * mau tutup, cuma pindah ke lapisan cache.
     *
     * @var array<string, Collection<int, CalibrationCapability>>
     */
    private array $kemampuanPerKategori = [];

    /**
     * Registry profil kalibrasi — nyediain DAFTAR komponen budget per jenis
     * alat. Opsional biar `new GumCalculator` di test lama tetap jalan; kalau
     * nggak dikasih, dibikin sendiri (konstruktornya cuma daftar profil,
     * nggak nyentuh DB).
     */
    private readonly CalibrationProfileRegistry $registry;

    public function __construct(?CalibrationProfileRegistry $registry = null)
    {
        $this->registry = $registry ?? new CalibrationProfileRegistry;
    }

    /**
     * Hitung satu titik ukur. Balikannya siap di-insert ke `uncertainty_calculations`.
     *
     * @param  list<float>  $pembacaan  hasil pengulangan di titik ini
     * @param  array<string, mixed>  $konteksTitik  data per titik yang cuma dimengerti
     *                                              profil alatnya — buat Viscometer
     *                                              `spindle`, `rpm`, `tk`. Lihat
     *                                              `CalibrationProfile::toleransiTitik()`.
     * @return array<string, mixed>
     */
    public function hitungTitik(
        int $titikKe,
        float $titikUkur,
        array $pembacaan,
        Equipment $equipment,
        Standard $standard,
        ?float $suhuLarutan = null,
        ?float $suhuRuang = null,
        array $konteksTitik = [],
    ): array {
        // Nilai acuan yang dipakai itu nilai larutan PADA SUHU PENGUKURAN, bukan
        // angka nominal yang tercetak di botol.
        //
        // pH larutan buffer berubah sama suhu, dan sertifikat buffer-nya ngasih
        // kurvanya (kuadratik, disimpen di `standards.koefisien_suhu`). Buffer
        // "10.01" yang diukur pada 25,3 °C nilai benernya 9,9451681 — selisih
        // 0,065 pH dari nominalnya. Toleransi alat pH biasanya 0,2, jadi salah
        // di sini makan sepertiga anggaran toleransi dan bisa bikin alat yang
        // seharusnya FAIL kelihatan PASS (atau sebaliknya).
        //
        // Sebelum ini `titik_ukur` dipakai apa adanya dari yang diketik teknisi,
        // dan yang diketik teknisi itu nominal botol — jadi kolom "Correction"
        // di sertifikat kegeser sebesar koreksi suhu yang nggak pernah kepakai.
        // Dibandingin lembar olah data manual lab, tiga titik pH mismatch di
        // koreksi (-0,0038 vs -0,0096 · -0,0232 vs +0,0004 · -0,0554 vs +0,0094),
        // dua di antaranya sampai kebalik tanda.
        //
        // `?? $titikUkur` bikin ini aman buat semua yang bukan pH: standar tanpa
        // `koefisien_suhu` (atau titik tanpa suhu larutan) balik ke perilaku lama
        // persis, karena `nilaiPadaSuhu()` balikin null.
        $profil = $this->registry->untukAlat($equipment);

        // Titik yang punya lebih dari satu satuan dihitung di satuan KANONIK-nya,
        // baru hasilnya diturunkan lagi di ujung method ini.
        //
        // Semua yang di bawah — nilai acuan dari polinomial botol, U botol,
        // resolusi alat, pencocokan baris CMC — ditulis dengan anggapan titik &
        // pembacaan sesatuan. Menaikkan dua-duanya di sini bikin anggapan itu
        // benar lagi tanpa satu pun dari mereka perlu tahu soal satuan ganda.
        //
        // Lihat `CalibrationProfile::faktorKanonik()`. `1.0` buat semua alat
        // lain, dan `$kanonik === 1.0` bikin seluruh blok skala ini nggak
        // ngapa-ngapain — perilaku empat alat lain persis kayak sebelumnya.
        $kanonik = $profil->faktorKanonik($titikUkur, $equipment);

        if ($kanonik !== 1.0) {
            $titikUkur *= $kanonik;
            $pembacaan = array_map(static fn (float $p): float => $p * $kanonik, $pembacaan);
        }

        // Nilai acuan dari polinomial botol selalu keluar di satuan native
        // botolnya — yang, sesudah penaikan di atas, sama dengan satuan kerja
        // kita sekarang.
        // Lewat profil: bawaannya `Standard::nilaiPadaSuhu()` persis (null -> nominal), dan
        // cuma Conductivity yang bisa menggantinya: parameter keputusan metode
        // `conductivity.nilai_acuan_larutan_1412`.
        $titikUkur = $profil->nilaiAcuanStandar($standard, $suhuLarutan, $titikUkur, $kanonik !== 1.0) ?? $titikUkur;

        $n = count($pembacaan);

        // Satu pembacaan nggak punya sebaran. `standarDeviasiSampel()` balikin
        // 0.0 di kasus itu, dan 0 di sini artinya "pengulangannya sempurna" —
        // sertifikatnya bakal ngeklaim ketidakpastian lebih bagus dari yang bisa
        // dibuktiin. Salah yang diam-diam, dan justru di angka yang paling
        // dipercaya orang.
        //
        // Jalur API udah nyaring ini duluan (`alasanBelumBisaDihitung()`, yang
        // ngasih tahu teknisi KENAPA titiknya belum keluar). Yang dijaga di sini
        // pemanggil BARU — job, import, jalur AI Vision — yang gampang lupa
        // nyaring dan nggak bakal ketahuan salahnya karena nggak ada yang error.
        //
        // Jumlah pengulangan bebas: 2, 3, 5, berapa pun. Yang nggak boleh cuma 1.
        if ($n < self::MIN_PENGULANGAN) {
            throw new \InvalidArgumentException(sprintf(
                'Titik ke-%d cuma punya %d pembacaan, minimal %d — standar deviasi nggak bisa dihitung dari satu angka.',
                $titikKe,
                $n,
                self::MIN_PENGULANGAN,
            ));
        }

        $rataRata = array_sum($pembacaan) / $n;

        // STDEV dihitung dari pembacaan MENTAH, SEBELUM normalisasi suhu di
        // bawah — dan urutan ini nggak boleh dibalik. Normalisasi refractometer
        // dipasang ke rata-rata pakai SATU suhu rata-rata, jadi dia nggak nambah
        // sebaran; kalau tiap pembacaan dikoreksi sendiri-sendiri pakai suhunya
        // masing-masing, satu repeat yang suhunya nyeleneh bikin STDEV bukan nol
        // dan seluruh budget-nya meleset dari master lab.
        $standarDeviasi = $this->standarDeviasiSampel($pembacaan, $rataRata);

        // Type A — sebaran hasil pengulangan itu sendiri. Tetap dihitung &
        // disimpen buat audit/QC walaupun jalur CMC di bawah nggak makai
        // angka ini buat ketidakpastian yang dilaporkan.
        $typeA = $standarDeviasi / sqrt($n);

        // `$profil` (diambil di atas) juga yang nentuin daftar komponen budget —
        // tiap alat punya bentuk budget beda, dan itu satu-satunya bagian
        // per-alat yang tersisa di sini. Aturan agregasi (Uc, Welch–Satterthwaite,
        // k, lantai CMC) tetap generik di bawah.

        // Pembacaan dinormalisasi ke suhu acuan alat. Cuma refractometer yang
        // ngelakuin sesuatu di sini (1,3362 @27 °C → 1,33935 @20 °C); profil
        // lain balikin angkanya apa adanya. Lihat
        // `CalibrationProfile::rataRataPadaSuhuAcuan()` soal kenapa ini beda
        // sisi dari `Standard::nilaiPadaSuhu()` di atas.
        //
        // Ditaruh SESUDAH STDEV & Type A, SEBELUM $error — biar nilai yang
        // ke-simpen sebagai `rata_rata` (dan kecetak di sertifikat sebagai
        // kolom "Unit Under Test") itu nilai terkoreksinya, dan `koreksi`
        // otomatis jadi `Standard − Corrected`.
        $rataRata = $profil->rataRataPadaSuhuAcuan($rataRata, $suhuLarutan, $equipment);

        $error = $rataRata - $titikUkur;

        // Batas keberterimaan: dari profil dulu, baru `equipments.toleransi`.
        //
        // Enam alat pertama balik `null` dari `toleransiTitik()` dan jatuh ke
        // kolom master alat persis kayak sebelumnya. Yang override cuma alat
        // yang batasnya beneran beda per titik — Viscometer, yang MPE-nya
        // lahir dari spindle & RPM titik itu (`ViscometerProfile`).
        //
        // Dihitung dari `$rataRata` yang SUDAH dinormalisasi suhu, karena itu
        // angka yang dipakai `$error` di atas — dua-duanya harus sebanding.
        //
        // Soal satuan: `$toleransi` sengaja NGGAK ikut diturunkan di ujung
        // method (lihat catatan di blok `$skala`), dan itu tetap benar buat
        // jalur baru ini — satu-satunya alat yang `faktorKanonik()`-nya bukan
        // 1.0 itu Conductivity, dan dia nggak override `toleransiTitik()`.
        // Buat alat yang override, kanonik == satuan laporan, jadi `$rataRata`
        // yang masuk ke sini memang sudah di satuan yang dipakai mbandingin.
        // `?? (float) $equipment->toleransi` yang lama nge-cast NULL jadi 0.0,
        // dan 0 di kolom ini kebaca sebagai "batas keberterimaannya nol cP" —
        // pernyataan yang salah, kesimpen di jejak audit sesi terakreditasi.
        // Yang benar NULL: alat ini belum punya batas buat titik ini.
        // Vonisnya sendiri udah bener dari dulu (lihat `keputusan()`), yang
        // salah cuma angka yang dilaporkannya.
        $toleransiAlat = $equipment->toleransi === null ? null : (float) $equipment->toleransi;
        $toleransi = $profil->toleransiTitik($titikUkur, $rataRata, $equipment, $konteksTitik)
            ?? $toleransiAlat;

        // Parameter keputusan metode `<alat>.vonis_pass_fail` = `tanpa_vonis`: workbook
        // master tidak punya sel toleransi maupun PASS/FAIL, jadi titik ini hanya
        // dilaporkan Correction dan U95-nya. Toleransi tidak ikut masuk ke budget
        // (`komponenBudget` dan tiga jalur hitung di bawah tidak menerimanya), jadi
        // u, U, k, error, dan koreksi tidak tersentuh; `keputusan()` di bawah
        // memulangkan null untuk toleransi kosong. Bawaan (`dengan_toleransi`) tidak
        // lewat sini sama sekali.
        if ($profil->tanpaVonisMetode()) {
            $toleransi = null;
        }

        $kemampuan = $this->kemampuanUntukTitik($equipment, $titikUkur);

        $komponen = $kemampuan !== null
            ? $profil->komponenBudget($kemampuan, $equipment, $standard, $titikUkur, $typeA, $n, $suhuRuang, $konteksTitik)
            : null;

        // Tiga jalur, dari yang paling lengkap ke yang paling menyederhanakan.
        // Yang dipilih ditentuin DATA yang tersedia, bukan jenis alatnya:
        // profil yang konstanta budgetnya udah diturunkan dapat budget penuh,
        // yang belum tetap jalan lewat jalur lama tanpa berubah perilaku.
        if ($komponen !== null && $kemampuan !== null) {
            $hasil = $this->hitungDariBudget(
                $komponen, $kemampuan, $typeA, $n, $profil->faktorCakupanTetap(),
                $profil->konstantaPendekatanTFaktorCakupan($titikUkur, $standard),
            );
        } elseif ($kemampuan !== null) {
            $hasil = $this->hitungDariKemampuan($kemampuan, $typeA, $n);
        } else {
            $hasil = $this->hitungDariStandarDanResolusi($typeA, $n, $equipment, $standard);
        }

        // Turun balik ke satuan yang DILAPORKAN. Buat titik bersatuan tunggal
        // `$skala` = 1.0 dan seluruh baris di bawah jadi identitas.
        //
        // Yang TIDAK ikut turun, dan alasannya:
        //  - `derajat_kebebasan_efektif` & `faktor_cakupan_k` — nirsatuan, dua-
        //    duanya rasio. Kalau ikut diskalakan, k bisa jatuh ke bawah 1 dan
        //    U95 mengecil diam-diam.
        //  - `toleransi` — datang dari alat pelanggan, jadi udah di satuan yang
        //    dilaporkan sejak awal. Menskalakannya bikin PASS/FAIL 1000× ketat.
        $skala = 1.0 / $kanonik;

        $error *= $skala;
        $hasil = $this->turunkanKeSatuanLaporan($hasil, $skala);

        // Jejak parameter keputusan metode: pilihan yang berlaku pada tanggal sesi
        // (nilai + versi penetapannya) ikut tersimpan di jejak titik ini, supaya
        // sertifikat lama bisa dihitung ulang persis. Ditambahkan SESUDAH penurunan
        // satuan: barisnya tanpa angka, jadi tak ada yang perlu diskalakan. Kosong
        // untuk profil tanpa parameter `hitung`.
        $jejakParameter = $profil->jejakParameterMetode();

        if ($jejakParameter !== [] && is_array($hasil['type_b_components'] ?? null)) {
            $hasil['type_b_components'] = [...$hasil['type_b_components'], ...$jejakParameter];
        }

        return [
            'standard_id' => $standard->id,
            'titik_ke' => $titikKe,
            'titik_ukur' => $titikUkur * $skala,
            'rata_rata' => $rataRata * $skala,
            'error' => $error,
            // Koreksi = lawan dari error: angka yang harus DITAMBAHKAN ke pembacaan
            // alat biar ketemu nilai benar. Ini yang dicetak di sertifikat, bukan error.
            'koreksi' => -$error,
            'standar_deviasi' => $standarDeviasi * $skala,
            'jumlah_pengulangan' => $n,
            'type_a' => $typeA * $skala,
            ...$hasil,
            'toleransi' => $toleransi,
            // Diadu SESUDAH semuanya turun — error, U95, dan toleransi harus
            // sesatuan waktu dibandingin.
            'keputusan' => $this->keputusan($error, $hasil['ketidakpastian_diperluas'], $toleransi),
            'calculated_at' => Carbon::now(),
        ];
    }

    /**
     * Turunin hasil hitung dari satuan kanonik ke satuan yang dilaporkan.
     *
     * ## Kenapa `u_baku` dan `ci` diperlakukan beda
     *
     * Konvensi GUM: `u` itu ketidakpastian INPUT-nya (dalam satuan input), `ci`
     * turunan parsial yang nerjemahin ke satuan besaran ukur, dan kontribusinya
     * `nilai = u · ci`. Jadi `nilai` SELALU bersatuan besaran ukur dan selalu
     * ikut turun.
     *
     * Yang bergantian itu `u` sama `ci`, dan `ci` sendiri penandanya:
     *
     *  - `ci = 1` berarti input-nya ADALAH besaran ukurnya (U botol, resolusi
     *    alat, pengulangan). Yang bersatuan `u`-nya → `u` yang turun.
     *  - `ci ≠ 1` berarti input-nya besaran LAIN (buat conductivity: suhu, `u`
     *    dalam %). Yang bersatuan `ci`-nya → `ci` yang turun.
     *
     * Kalau kebalik, `nilai` tetap benar tapi rincian audit yang dibaca orang
     * meleset 1000× — dan itu justru yang dilihat waktu ngecek angka.
     *
     * @param  array<string, mixed>  $hasil
     * @return array<string, mixed>
     */
    private function turunkanKeSatuanLaporan(array $hasil, float $skala): array
    {
        if ($skala === 1.0) {
            return $hasil;
        }

        foreach (['type_b', 'ketidakpastian_gabungan', 'ketidakpastian_diperluas'] as $kunci) {
            if (isset($hasil[$kunci])) {
                $hasil[$kunci] = (float) $hasil[$kunci] * $skala;
            }
        }

        if (! isset($hasil['type_b_components']) || ! is_array($hasil['type_b_components'])) {
            return $hasil;
        }

        $hasil['type_b_components'] = array_map(
            function (array $k) use ($skala): array {
                if (isset($k['nilai'])) {
                    $k['nilai'] = (float) $k['nilai'] * $skala;
                }

                $ci = isset($k['ci']) ? (float) $k['ci'] : 1.0;

                if (abs($ci - 1.0) < 1e-12) {
                    if (isset($k['u_baku'])) {
                        $k['u_baku'] = (float) $k['u_baku'] * $skala;
                    }
                } else {
                    $k['ci'] = $ci * $skala;
                }

                return $k;
            },
            $hasil['type_b_components'],
        );

        return $hasil;
    }

    /**
     * Jalur CMC: lab udah menyatakan ketidakpastian terbaiknya buat titik ini
     * di lampiran akreditasi. CMC dipakai sebagai **kontribusi lab + LANTAI**
     * yang dilaporkan — bukan sebagai angka jadi yang menggantikan sebaran ukur.
     *
     * ## Kenapa Type A WAJIB ikut
     *
     * Sampai 29 Juli 2026 method ini balikin CMC apa adanya dan Type A cuma
     * disimpen "buat QC". Akibatnya U95 di sertifikat SELALU sama persis buat
     * titik yang sama, berapa pun sebaran pembacaan teknisi — lima pembacaan
     * rapat dan lima pembacaan berantakan keluar angka identik.
     *
     * Itu bukan cuma bikin bingung; itu klaim yang salah. CMC adalah
     * ketidakpastian TERBAIK yang bisa dicapai lab pada kondisi optimal dengan
     * alat yang berperilaku normal (ILAC-P14). Dia nggak nyakup perilaku alat
     * PELANGGAN yang lagi dikalibrasi. Waktu pembacaan alat itu berserak jauh
     * lebih besar dari CMC — alat rusak, elektroda mau mati, larutan kotor —
     * ngelaporin ±CMC berarti nyatain presisi yang nggak pernah terjadi.
     *
     * Jadi: `u_c = sqrt(u_cmc² + u_A²)`, `U = k · u_c`, lalu **dilantai ke
     * CMC** supaya nggak pernah ngeklaim lebih baik dari kemampuan terakreditasi
     * lab. Sebaran yang rapat menghasilkan angka yang praktis sama kayak dulu;
     * yang berantakan sekarang kelihatan berantakan.
     *
     * @return array<string, mixed>
     */
    private function hitungDariKemampuan(
        CalibrationCapability $kemampuan,
        float $typeA,
        int $n,
    ): array {
        $k = $kemampuan->faktor_cakupan ?: self::FAKTOR_CAKUPAN;
        $cmcDiperluas = (float) $kemampuan->ketidakpastian_terbaik;
        $uCmc = $cmcDiperluas / $k;

        $gabungan = $this->akarJumlahKuadrat([$uCmc, $typeA]);

        // Lantai CMC: hasil hitung nggak boleh lebih kecil dari kemampuan
        // terakreditasi lab, walau pembacaannya kebetulan mulus banget.
        $diperluas = max($cmcDiperluas, $k * $gabungan);

        return [
            'type_b_components' => [[
                'sumber' => 'cmc_kemampuan_kalibrasi',
                'keterangan' => sprintf(
                    'CMC %s%s (U=%s %s, k=%s)',
                    $kemampuan->nama_alat,
                    $kemampuan->parameter ? " — {$kemampuan->parameter}" : '',
                    $cmcDiperluas,
                    $kemampuan->satuan_ketidakpastian,
                    $k,
                ),
                'distribusi' => 'normal',
                'nilai' => $uCmc,
            ]],
            'type_b' => $uCmc,
            'ketidakpastian_gabungan' => $gabungan,
            'faktor_cakupan_k' => $k,
            // Welch-Satterthwaite: cuma Type A yang punya derajat kebebasan
            // terbatas di sini; CMC dianggap tak-hingga (nilai tetap dari
            // akreditasi). Null kalau nggak ada pengulangan buat dihitung.
            'derajat_kebebasan_efektif' => $this->derajatKebebasanEfektif($gabungan, $typeA, $n),
            'ketidakpastian_diperluas' => $diperluas,
            // Nomor IK dari lampiran akreditasi — dicetak di sertifikat sebagai
            // "Calibration Method". Null kalau CMC ini nggak punya field metode.
            'metode' => $kemampuan->metode,
        ];
    }

    /**
     * Budget ketidakpastian PENUH gaya lampiran akreditasi (sheet
     * `PERHITUNGAN U95%`): komponennya dari PROFIL alat (lihat
     * `CalibrationProfile::komponenBudget`), digabung lewat `agregasiBudget`
     * (Welch-Satterthwaite + k t-student), lalu hasilnya dibandingin sama CMC —
     * yang DILAPORKAN yang LEBIH BESAR.
     *
     * Bedanya dari `hitungDariKemampuan`: yang itu nempel CMC apa adanya (buat
     * kemampuan yang budget-nya nggak dirinci). Yang ini beneran ngitung, jadi
     * sesi dengan suhu/pengulangan beda ngasih U yang beda — persis kayak
     * worksheet Excel-nya, cuma otomatis.
     *
     * DAFTAR komponennya milik profil (pH 5 komponen, Turbidimeter 4) — di sini
     * cuma agregasi & lantai CMC yang generik. Komponen pengulangan ditandai
     * `distribusi = 't-student'`; itu yang dipakai buat misahin Type A dari
     * Type B waktu ngitung `type_b`.
     *
     * @param  list<array{sumber: string, keterangan: string, distribusi: string, u: float, ci: float, vi: float}>  $komponen
     * @return array<string, mixed>
     */
    private function hitungDariBudget(
        array $komponen,
        CalibrationCapability $kemampuan,
        float $typeA,
        int $n,
        ?float $kTetap = null,
        ?float $konstantaPendekatanT = null,
    ): array {
        $agg = $this->agregasiBudget(array_map(
            fn (array $k): array => ['u' => $k['u'], 'ci' => $k['ci'], 'vi' => $k['vi']],
            $komponen,
        ), $konstantaPendekatanT === null ? $kTetap : null, $konstantaPendekatanT);

        // Aturan akreditasi: lab nggak boleh ngeklaim ketidakpastian lebih baik
        // dari CMC-nya. Kalau U hitung < CMC, yang dilaporkan CMC-nya.
        $cmc = (float) $kemampuan->ketidakpastian_terbaik;
        $uHitung = $agg['ketidakpastian_diperluas'];
        $uFinal = max($uHitung, $cmc);

        // Jejak audit lengkap: tiap komponen bawa u baku, ci, vi, dan uici-nya.
        $komponenAudit = array_map(fn (array $k): array => [
            'sumber' => $k['sumber'],
            'keterangan' => $k['keterangan'],
            'distribusi' => $k['distribusi'],
            'nilai' => $k['u'] * $k['ci'],
            'u_baku' => $k['u'],
            'ci' => $k['ci'],
            'vi' => $k['vi'],
        ], $komponen);

        // CMC 0 artinya baris kemampuannya sengaja nggak punya klaim
        // terakreditasi buat rentang itu (lihat `ViscometerCapabilitySeeder`
        // baris "di luar lingkup KAN"), BUKAN klaim nol. Jejak auditnya harus
        // bunyi begitu juga — "vs CMC 0.00000000" kebaca seperti lab ngeklaim
        // ketidakpastian sempurna, kebalikan dari yang dimaksud.
        $komponenAudit[] = [
            'sumber' => 'perbandingan_cmc',
            'keterangan' => $cmc > 0
                ? sprintf(
                    'U hitung %.8f vs CMC %.8f → dilaporkan %s',
                    $uHitung, $cmc, ($cmc > $uHitung) ? 'CMC' : 'hitung',
                )
                : sprintf(
                    'U hitung %.8f, tanpa lantai CMC (titik di luar rentang terakreditasi) → dilaporkan hitung',
                    $uHitung,
                ),
            'distribusi' => '-',
            'nilai' => $cmc,
        ];

        // type_b = RSS komponen Type B doang — semua yang BUKAN pengulangan
        // (Type A ditandai `distribusi = 't-student'`). Dulu di-slice 4 pertama
        // waktu budget selalu 5 komponen pH; sekarang jumlah komponen beda per
        // alat (Turbidimeter 4), jadi disaring by distribusi, bukan by posisi.
        $typeB = $this->akarJumlahKuadrat(
            array_map(
                fn (array $k): float => $k['u'] * $k['ci'],
                array_filter($komponen, fn (array $k): bool => $k['distribusi'] !== 't-student'),
            ),
        );

        return [
            'type_b_components' => $komponenAudit,
            'type_b' => $typeB,
            'ketidakpastian_gabungan' => $agg['ketidakpastian_gabungan'],
            'faktor_cakupan_k' => $agg['faktor_cakupan_k'],
            'derajat_kebebasan_efektif' => $agg['derajat_kebebasan_efektif'],
            'ketidakpastian_diperluas' => $uFinal,
            'metode' => $kemampuan->metode,
        ];
    }

    /**
     * Agregasi budget ketidakpastian gaya lampiran akreditasi (sheet
     * `PERHITUNGAN U95%` di workbook pH): tiap komponen bawa ketidakpastian baku
     * `u`, koefisien sensitivitas `ci`, dan derajat kebebasan `vi`.
     *
     *   uc     = √Σ(u·ci)²
     *   veff   = uc⁴ / Σ((u·ci)⁴ / vi)                (Welch–Satterthwaite)
     *   k      = t-student(97.5%, veff)               (CL 95% dua-sisi)
     *   U      = k · uc
     *
     * `k` DIHITUNG dari veff, bukan dikunci 2 — sertifikat pH asli pakai k dari
     * t-student (mis. 1.96857 buat veff 277.96). Beda tipis, tapi ikut ke angka
     * U yang dicetak.
     *
     * Kecuali alat yang masternya emang ngunci k: `$kTetap` diisi dari
     * `CalibrationProfile::faktorCakupanTetap()` dan menang atas t-student.
     * Sekarang cuma Viscometer (k=2, ikut `PERHITUNGAN U95%` & sertifikat
     * masternya).
     *
     * @param  list<array{u: float, ci: float, vi: float}>  $komponen
     * @param  ?float  $konstantaPendekatanT  pembilang pendekatan t workbook (V-3); null = tanpa
     * @return array{ketidakpastian_gabungan: float, derajat_kebebasan_efektif: float|null, faktor_cakupan_k: float, ketidakpastian_diperluas: float}
     */
    public function agregasiBudget(array $komponen, ?float $kTetap = null, ?float $konstantaPendekatanT = null): array
    {
        $uici = array_map(fn (array $k): float => $k['u'] * $k['ci'], $komponen);

        $jumlahKuadrat = array_sum(array_map(fn (float $x): float => $x ** 2, $uici));
        $gabungan = sqrt($jumlahKuadrat);

        // Penyebut Welch-Satterthwaite. Komponen ber-vi <= 0 (mis. tak hingga)
        // atau ber-uici 0 nggak nyumbang — dilewati biar nggak bagi nol.
        $penyebutWs = 0.0;
        foreach ($komponen as $i => $k) {
            if ($k['vi'] > 0 && $uici[$i] !== 0.0) {
                $penyebutWs += ($uici[$i] ** 4) / $k['vi'];
            }
        }

        $veff = $penyebutWs > 0.0
            ? min(($jumlahKuadrat ** 2) / $penyebutWs, self::MAKS_V_EFF)
            : null;

        // Derajat kebebasan DIPOTONG ke bawah sebelum dicari t-nya.
        //
        // GUM G.4.1: kalau v_eff bukan bilangan bulat, ambil bilangan bulat
        // TERDEKAT KE BAWAH. Motong ke bawah = derajat kebebasan lebih kecil =
        // `k` lebih besar = U lebih besar. Itu arah yang aman: ketidakpastian
        // yang dilaporkan nggak boleh lebih kecil dari yang bisa
        // dipertanggungjawabkan.
        //
        // Bedanya nyata, bukan di desimal ke-10. Waktu Type A dominan,
        // v_eff-nya kecil dan pemotongannya kerasa:
        //
        //   v_eff 4.92 -> tepat  t=2.5830 -> U=0.1266  (kecetak "0,13")
        //   v_eff 4.92 -> potong t=2.7764 -> U=0.1361  (kecetak "0,14")
        //
        // Dicek lawan lembar manual lab: KEEMPAT nilai k di situ (1.96856,
        // 1.97066, 1.97076, 2.77645) cocok persis sama versi DIPOTONG, dan
        // nggak ada satu pun yang cocok sama versi tepat. Jadi ini bukan
        // "ngikutin Excel" — lembar labnya sendiri yang ngikutin GUM.
        //
        // Minimal 1: v_eff di bawah 1 nggak punya arti fisik, dan t(0.975, 0)
        // itu tak hingga.
        // `$kTetap` menang atas t-student — dan `v_eff` tetap dihitung &
        // disimpan, karena jejak auditnya masih perlu nunjukin dari mana
        // angkanya datang walau bukan dia yang dipakai.
        // Pendekatan t workbook (opsional, hanya diisi profil yang memintanya): k = (C + v_eff x 1,9599999) / v_eff,
        // v_eff TANPA dipotong (Viscometer `PERHITUNGAN U95%!AC61`). `$kTetap` tetap menang.
        $kPendekatan = $konstantaPendekatanT !== null && $veff !== null
            ? ($konstantaPendekatanT + $veff * 1.9599999) / $veff
            : null;

        $k = $kTetap
            ?? $kPendekatan
            ?? ($veff !== null
                ? (new StudentTDistribution)->quantile(0.975, max(1.0, floor($veff)))
                : self::FAKTOR_CAKUPAN);

        return [
            'ketidakpastian_gabungan' => $gabungan,
            'derajat_kebebasan_efektif' => $veff,
            'faktor_cakupan_k' => $k,
            'ketidakpastian_diperluas' => $k * $gabungan,
        ];
    }

    /**
     * Jalur generik yang udah ada dari awal: Type B dari sertifikat standar +
     * resolusi alat, digabung sama Type A sesi ini lewat RSS.
     *
     * @return array<string, mixed>
     */
    private function hitungDariStandarDanResolusi(float $typeA, int $n, Equipment $equipment, Standard $standard): array
    {
        $komponenTypeB = $this->komponenTypeB($equipment, $standard);
        $typeB = $this->akarJumlahKuadrat(array_column($komponenTypeB, 'nilai'));

        $gabungan = $this->akarJumlahKuadrat([$typeA, $typeB]);
        $diperluas = self::FAKTOR_CAKUPAN * $gabungan;

        return [
            'type_b_components' => $komponenTypeB,
            'type_b' => $typeB,
            'ketidakpastian_gabungan' => $gabungan,
            'faktor_cakupan_k' => self::FAKTOR_CAKUPAN,
            'derajat_kebebasan_efektif' => $this->derajatKebebasanEfektif($gabungan, $typeA, $n),
            'ketidakpastian_diperluas' => $diperluas,
            // Jalur generik nggak nunjuk ke CMC spesifik, jadi nggak ada nomor IK.
            'metode' => null,
        ];
    }

    /**
     * Kemampuan kalibrasi (CMC) yang dideklarasikan lab buat titik ini, kalau
     * ada. WAJIB `equipment->nama_alat_kemampuan` keisi — itu yang nunjuk baris
     * `CalibrationCapability` mana yang beneran punya JENIS alat yang sama
     * (mis. "Vernier Caliper"), bukan cuma kategori yang sama. Tanpa link ini,
     * balik `null` (jalur generik) — TIDAK nebak dari kategori doang.
     *
     * Kenapa link ini wajib: satu `equipment_category_id` (mis. "Panjang")
     * nampung banyak JENIS alat berbeda (Sieve, Micrometer, Vernier Caliper)
     * yang rentangnya suka tumpang tindih. Match cuma dari kategori + rentang
     * angka doang bikin jangka sorong toleransi 0.05mm kepasangin CMC Sieve
     * 4mm gara-gara sama-sama "Panjang" dan sama-sama nyakup 50mm — bug nyata
     * yang kejadian pas fitur ini pertama kali dicoba digeneralisir. Begitu
     * `nama_alat_kemampuan` mastiin jenis alatnya, ambiguitas itu ilang, dan
     * dua macam kemampuan di bawah ini aman dicocokkan:
     *
     * - Titik tunggal PRESISI (`range_min == range_max`, non-null — lihat
     *   `PhMeterCapabilitySeeder`): satu CMC buat satu titik ukur spesifik
     *   (mis. buffer pH 4/7/10), dari perhitungan budget ketidakpastian
     *   sendiri (bukan dibulatkan). Dicocokkan ke titik BULAT karena nilai
     *   sertifikat buffer/standar asli suka geser dikit per lot (mis. pH 3.99
     *   bukan 4.00 persis) — tapi selisihnya wajib di bawah
     *   `MAX_DRIFT_TITIK_TUNGGAL`, bukan asal "titik bulatnya sama" (round(3.5)
     *   kebetulan == 4 bukan berarti 3.5 itu "buffer 4 yang geser"). Ini
     *   PRIORITAS PERTAMA — dicek duluan sebelum titik tunggal generik.
     * - Titik tunggal GENERIK (`range_min` kosong — konvensi
     *   `kemampuan-kalibrasi.json` / `CalibrationCapabilitySeeder`, dibulatkan
     *   3 desimal): fallback kalau nggak ada baris presisi buat titik yang
     *   sama. Tanpa prioritas ini, `nama_alat` yang punya DUA baris buat titik
     *   bulat yang sama (satu generik dari lampiran akreditasi, satu presisi
     *   dari perhitungan GUM sendiri — persis kasus "pH Meter") bakal ambigu:
     *   `first()` polos milih siapa aja yang duluan ke-insert, biasanya yang
     *   generik, dan baris presisinya jadi nggak pernah kepake — bug nyata
     *   yang kejadian pas `PhMeterCapabilitySeeder` pertama kali ditambahin.
     * - Rentang kontinyu (`range_min < range_max` beneran, mis. jangka sorong
     *   0-300mm): satu CMC berlaku buat SELURUH rentang itu, dicocokkan
     *   dengan titik ukur ASLI (nggak dibulatkan) jatuh di dalamnya. Titik
     *   tunggal (presisi maupun generik) diprioritaskan lebih dulu kalau
     *   dua-duanya somehow cocok.
     *
     * Kandidat kemampuan per kategori di-cache di instance ini — satu sesi
     * kalibrasi bisa punya banyak titik ukur (hitungTitik dipanggil berkali-
     * kali di request yang sama), dan semuanya nunjuk ke `equipment` yang
     * sama, jadi kategorinya juga sama. Tanpa cache ini query-nya nge-N+1
     * satu kali per titik.
     */
    private function kemampuanUntukTitik(Equipment $equipment, float $titikUkur): ?CalibrationCapability
    {
        if ($equipment->equipment_category_id === null || $equipment->nama_alat_kemampuan === null) {
            return null;
        }

        $kategoriId = $equipment->equipment_category_id;
        $organisasiAlat = $equipment->organization_id;

        // KUNCI ORGANISASI. Kandidat CMC dibatesin ke kemampuan milik lab yang
        // punya alatnya — bukan cuma se-kategori.
        //
        // Kepemilikan baris kemampuan ditulis di dua tempat yang dulu nggak
        // pernah didamaikan: `calibration_capabilities.organization_id` (dipakai
        // panel admin) dan `equipment_categories.organization_id` (dipakai
        // pencarian ini, yang cuma `where('equipment_category_id', ...)`). Satu
        // baris yang organisasinya beda dari organisasi kategorinya — bentuk
        // yang bisa lahir dari dropdown kategori panel yang dulu nggak disaring
        // — bikin rantai ini:
        //
        //  1. Baris milik lab A nangkring di kategori milik lab B.
        //  2. Teknisi lab B lihat namanya di `GET /categories/{kode}` dan
        //     nautin alat pelanggannya ke situ.
        //  3. Pencarian ini nemu baris lab A karena kategorinya cocok, dan
        //     `hitungDariKemampuan()` masang `ketidakpastian_terbaik` lab A
        //     sebagai LANTAI U95.
        //  4. Sertifikat lab B terbit dengan angka kemampuan lab A — kemampuan
        //     yang nggak pernah diakreditasi buat lab B.
        //
        // Nggak ada satu pun langkah yang ngelempar error, dan bedanya cuma
        // ketahuan kalau ada yang ngadu ke lampiran akreditasi baris per baris.
        //
        // Disaring ke organisasi ALAT (bukan ke organisasi kategorinya) karena
        // yang dipertaruhkan itu sertifikat siapa: sertifikat lab X cuma boleh
        // dilantai sama kemampuan yang lab X sendiri klaim. Efek sampingnya
        // disengaja — alat yang kategorinya kepunyaan lab lain (keadaan yang
        // sama rusaknya) sekarang jatuh ke jalur generik, dan jatuhnya nggak
        // senyap: `CalibrationValidator::periksaAlatTanpaCmc()` ngangkat
        // peringatan yang harus dilewatin admin secara sadar.
        //
        // Kunci cache ikut nyantumin organisasinya. Satu instance kalkulator
        // bisa dipakai buat lebih dari satu alat dalam satu request (jalur
        // hitung ulang & pratinjau), dan kunci yang cuma kategori bikin hasil
        // saringan lab pertama kepakai lagi buat lab kedua.
        // Alat tanpa organisasi TIDAK BOLEH lewat saringan ini diam-diam.
        //
        // `where('organization_id', null)` di SQL nggak cocok sama apa pun —
        // NULL nggak pernah sama dengan NULL. Jadi alat yang organisasinya
        // kosong bakal dapat NOL kandidat CMC, jatuh ke jalur generik, dan
        // sertifikatnya terbit dengan U95 yang LEBIH KECIL daripada yang
        // diakreditasi. Nggak ada satu pun error, dan bedanya cuma ketahuan
        // kalau ada yang ngadu angkanya ke lampiran akreditasi.
        //
        // Di produksi ini nggak mungkin kejadian — `equipment.organization_id`
        // wajib, dan migrasi 2026_08_24_100000 udah ngisi kolom kemampuan dari
        // kategorinya lalu ngunci NOT NULL. Justru karena itu, kalau sampai
        // nyampe sini dengan null, yang bener bukan "diam-diam nggak ketemu"
        // tapi berhenti keras: itu bug pemanggil, bukan keadaan sah.
        //
        // Ditulis eksplisit karena bentuk kegagalannya persis yang paling
        // sering lolos di repo ini — jalur yang berhasil, tapi angkanya salah.
        if ($organisasiAlat === null) {
            throw new \LogicException(
                'Alat #'.($equipment->id ?? '?').' nggak punya organization_id, '
                .'jadi kandidat CMC nggak bisa disaring per lab. Tanpa penjaga '
                .'ini sesinya bakal terbit tanpa lantai CMC tanpa error apa pun.',
            );
        }

        $kunci = $organisasiAlat.':'.$kategoriId;

        $ambilKemampuan = static fn () => CalibrationCapability::query()
            ->where('equipment_category_id', $kategoriId)
            ->milikOrganisasi($organisasiAlat)
            ->get();

        // Di lingkup snapshot CMC (`SnapshotCmc`) cache per-instance dilewati: baris yang di-hydrate di lingkup
        // itu membawa nilai snapshot sesi tertentu dan tidak boleh bocor ke sesi lain lewat cache.
        $semuaKemampuan = SnapshotCmc::aktif()
            ? $ambilKemampuan()
            : ($this->kemampuanPerKategori[$kunci] ??= $ambilKemampuan());

        $kandidat = $semuaKemampuan
            ->where('nama_alat', $equipment->nama_alat_kemampuan)
            // PENJAGA: baris yang nggak punya angka CMC dikeluarin dari
            // kandidat. JANGAN dihapus walau kelihatan mubazir.
            //
            // Sejak teknisi boleh nambah nama alat sendiri dari lapangan
            // (`POST /api/categories/{kode}/kemampuan`), tabel ini bisa berisi
            // baris yang cuma punya NAMA — `range_min`, `range_max`, dan
            // `ketidakpastian_terbaik` semuanya NULL. Tanpa saringan ini baris
            // kayak gitu MASIH ikut dicocokin, dan hasilnya bukan "nggak
            // ketemu" melainkan angka yang salah:
            //
            //  - Filter titik tunggal generik di bawah nyari `range_min ===
            //    null`, dan baris tanpa rentang lolos syarat itu.
            //  - `cocokTitikTunggal()` ngitung `abs($titikUkur - (float)
            //    $k->range_max)`, dan `(float) null` itu `0.0`. Jadi baris tanpa
            //    rentang berperilaku sebagai "kemampuan di titik 0" dan nyangkut
            //    ke tiap titik ukur dalam radius 0,1 dari nol — titik nol jangka
            //    sorong, 0 mg neraca, blank turbidimeter, semuanya titik yang
            //    beneran dikalibrasi.
            //  - Begitu nyangkut, `hitungDariKemampuan()` mbaca
            //    `ketidakpastian_terbaik` NULL sebagai `0.0`. Lantai CMC-nya
            //    jadi `max(0.0, k * u_gabungan)` alias nggak ada lantai, dan U95
            //    yang terbit LEBIH KECIL daripada yang diakreditasi lab.
            //
            // Nggak satu pun langkah di atas ngelempar error. Sertifikatnya
            // terbit normal, PASS/FAIL-nya kelihatan wajar, dan yang salah cuma
            // angka ketidakpastiannya — di dokumen yang nyatain dirinya
            // terakreditasi. Buat lab terakreditasi itu temuan audit, dan
            // rekonstruksinya baru mungkin kalau ada yang ngadu ke lampiran
            // LK-285-IDN baris per baris.
            //
            // Yang disaring cuma CMC **NULL**, bukan CMC nol. Dua-duanya
            // kelihatan "kosong" tapi artinya berlawanan: nol itu pernyataan
            // sadar "lab nggak punya klaim buat rentang ini" (baris keempat
            // `ViscometerCapabilitySeeder`, rentang 58021–95192 cP) yang justru
            // ADA supaya titik di luar lingkup tetap dapat budget empat
            // komponen. Nyaring `> 0` di sini bikin titik itu jatuh ke jalur
            // cadangan dua komponen dan `uc`-nya MENGECIL — persis kesalahan
            // yang penjaga ini mau cegah, cuma di alat yang lain. Lihat
            // `CalibrationCapability::punyaCmc()`.
            //
            // Dibuang di SINI (bukan di query DB) supaya cache per kategori
            // tetap berisi SEMUA baris — panel admin & respons `GET
            // /categories/{kode}` justru butuh lihat baris tanpa CMC biar bisa
            // dilengkapi. Yang nggak boleh cuma dia ikut nentuin angka.
            //
            // Jatuhnya ke jalur generik memang tetap terjadi, dan itu nggak
            // bisa dihindari — baris tanpa CMC emang nggak punya angka buat
            // dipakai. Yang bikin ini beda dari kondisi lama: sekarang jatuhnya
            // NGGAK SENYAP. `CalibrationValidator::periksaAlatTanpaCmc()`
            // ngangkat peringatan yang harus dilewatin admin secara sadar
            // sebelum sertifikatnya boleh terbit.
            ->filter(fn (CalibrationCapability $k): bool => $k->punyaCmc());

        // Dicocokin ke NILAI titik kemampuannya langsung (range_max), bukan ke
        // titik ukur yang dibulatkan ke integer. Versi lama pakai
        // `round($titikUkur)` — itu jebol buat titik pecahan di bawah 1: titik
        // 0,04 NTU dibulatin jadi 0, nggak match kemampuan 0,04, dan CMC-nya
        // nggak kepasang. Guard driftnya tetap: 3,5 nggak nyangkut ke buffer 4
        // (selisih 0,5 > 0,1), tapi buffer 10,01 tetap match titik 10 (0,01).
        // Ambang geser: yang lebih longgar antara batas MUTLAK (0,1) dan batas
        // RELATIF (0,5% dari nilai titik).
        //
        // Batas mutlak doang jebol di titik bernilai besar. Nilai acuan
        // conductivity 111 mS/cm digeser koreksi suhu jadi 111,193568 — meleset
        // 0,194 dari titik CMC-nya, lewat dari 0,1, jadi CMC-nya NGGAK kepasang
        // dan titiknya diam-diam jatuh ke jalur generik. Relatifnya cuma 0,17%.
        //
        // Dipakai `max()`, bukan diganti: buat semua titik bernilai kecil,
        // suku relatifnya lebih sempit dari 0,1, jadi ambangnya tetap 0,1
        // PERSIS kayak sebelumnya — pH (4/7/10), Chlorine (1,74/1,83),
        // Refractometer (1,3366) nggak berubah sama sekali. Yang melebar cuma
        // titik besar, dan di situ jarak antar titik CMC-nya ribuan kali lebih
        // lebar dari ambangnya (25 → 1412 → 111 mS/cm), jadi nggak ada yang
        // bisa nyangkut ke tetangga. Guard "yang paling dekat menang" di bawah
        // tetap jadi lapis kedua.
        $cocokTitikTunggal = fn (CalibrationCapability $k): bool => abs($titikUkur - (float) $k->range_max)
            <= max(self::MAX_DRIFT_TITIK_TUNGGAL, self::DRIFT_RELATIF_TITIK * abs((float) $k->range_max));

        // Yang PALING DEKAT, bukan yang ketemu duluan.
        //
        // Dulu `->first(...)`, dan itu jebol begitu dua titik kemampuan jaraknya
        // lebih rapat dari MAX_DRIFT_TITIK_TUNGGAL. Chlorin Meter titiknya 1,74
        // & 1,83 — cuma 0,09 apart, di bawah toleransi 0,1 — jadi titik 1,83
        // nyangkut ke kemampuan 1,74 dan kepasang CMC 0,091, padahal punya dia
        // 0,08. Diam-diam: nggak ada error, cuma angka ketidakpastian yang salah
        // di sertifikat. pH (4/7/10) & Turbidimeter (1/100/1000) nggak pernah
        // kena karena titiknya berjauhan.
        $terdekat = fn (Collection $c): ?CalibrationCapability => $c
            ->sortBy(fn (CalibrationCapability $k): float => abs($titikUkur - (float) $k->range_max))
            ->first();

        // Presisi dulu (range_min == range_max, non-null), baru generik
        // (range_min null) — lihat penjelasan di docblock method ini.
        $titikTunggal = $terdekat($kandidat->filter(
            fn (CalibrationCapability $k): bool => $k->range_min !== null
                && (float) $k->range_min === (float) $k->range_max
                && $cocokTitikTunggal($k),
        )) ?? $terdekat($kandidat->filter(
            fn (CalibrationCapability $k): bool => $k->range_min === null && $cocokTitikTunggal($k),
        ));

        if ($titikTunggal !== null) {
            return $titikTunggal;
        }

        return $kandidat->first(
            fn (CalibrationCapability $k): bool => $k->range_min !== null
                && $k->range_min < $k->range_max
                && $titikUkur >= $k->range_min
                && $titikUkur <= $k->range_max,
        );
    }

    /**
     * Guarded acceptance: pita jaga selebar U dipotong dari batas toleransi.
     *
     * `null` kalau alatnya NGGAK PUNYA batas toleransi — dan itu jawaban yang
     * benar, bukan data yang bolong. Nggak semua jenis alat divonis: master
     * Conductivity Meter, misalnya, nggak punya satu pun sel yang mbandingin
     * hasil sama batas keberterimaan, dan sertifikatnya cuma nyetak Correction
     * + U95% lalu berhenti.
     *
     * Sebelum ini `toleransi` yang kosong ke-cast jadi `0.0`, dan
     * `|error| + U <= 0` itu mustahil — jadi tiap alat tanpa toleransi divonis
     * **FAIL** diam-diam, di kolom yang paling dipercaya orang. Nggak ada alat
     * terseed yang kena (pH, Turbidimeter, Chlorine, Refractometer semuanya
     * punya toleransi), jadi ini nutup lubang sebelum keinjek, bukan mbenerin
     * angka yang udah terlanjur kecetak.
     */
    private function keputusan(float $error, float $diperluas, ?float $toleransi): ?string
    {
        if ($toleransi === null || $toleransi <= 0.0) {
            return null;
        }

        return abs($error) + $diperluas <= $toleransi ? 'PASS' : 'FAIL';
    }

    /**
     * Rincian komponen Type B, masing-masing udah dikonversi ke ketidakpastian
     * BAKU (u), bukan diperluas (U).
     *
     * Ini jebakan paling gampang kelewat: angka ketidakpastian di sertifikat
     * standar itu nilai DIPERLUAS (udah dikali k-nya sendiri, biasanya 2), jadi
     * harus dibagi balik sama k itu sebelum digabung. Kalau langsung dipakai
     * mentah, Type B jadi 2x lipat kegedean dan alat yang harusnya PASS ikut FAIL.
     *
     * @return list<array<string, mixed>>
     */
    private function komponenTypeB(Equipment $equipment, Standard $standard): array
    {
        $komponen = [];

        if ($standard->ketidakpastian !== null) {
            $k = $standard->faktor_cakupan ?: self::FAKTOR_CAKUPAN;

            $komponen[] = [
                'sumber' => 'ketidakpastian_standar',
                'keterangan' => sprintf(
                    'Sertifikat standar %s (U=%s %s, k=%s)',
                    $standard->nama,
                    $standard->ketidakpastian,
                    $standard->satuan_ketidakpastian ?? '',
                    $k,
                ),
                'distribusi' => 'normal',
                'nilai' => $standard->ketidakpastian / $k,
            ];
        }

        if ($equipment->resolusi) {
            // Distribusi persegi: nilai benar bisa di mana aja dalam ±setengah
            // resolusi, jadi setengah-lebarnya a = resolusi/2, dibagi akar 3.
            $komponen[] = [
                'sumber' => 'resolusi_alat',
                'keterangan' => sprintf('Resolusi alat %s %s', $equipment->resolusi, $equipment->satuan ?? ''),
                'distribusi' => 'persegi',
                'nilai' => ($equipment->resolusi / 2) / sqrt(3),
            ];
        }

        if ($standard->drift) {
            $komponen[] = [
                'sumber' => 'drift_standar',
                'keterangan' => sprintf('Drift standar %s per tahun', $standard->drift),
                'distribusi' => 'persegi',
                'nilai' => $standard->drift / sqrt(3),
            ];
        }

        return $komponen;
    }

    /**
     * Welch–Satterthwaite. Komponen Type B dianggap derajat kebebasannya tak
     * hingga (angkanya dari sertifikat standar, bukan dari pengulangan kita),
     * jadi cuma Type A yang nyumbang ke penyebut.
     *
     * `null` = tak hingga (nggak ada sebaran Type A yang bisa dihitung).
     */
    private function derajatKebebasanEfektif(float $gabungan, float $typeA, int $n): ?float
    {
        if ($typeA <= 0.0 || $n < 2) {
            return null;
        }

        return min($gabungan ** 4 / ($typeA ** 4 / ($n - 1)), self::MAKS_V_EFF);
    }

    /**
     * Standar deviasi SAMPEL (pembagi n-1), bukan populasi (pembagi n). Pembacaan
     * kita cuma contoh dari semua kemungkinan pembacaan, bukan seluruh populasinya.
     *
     * @param  list<float>  $pembacaan
     */
    private function standarDeviasiSampel(array $pembacaan, float $rataRata): float
    {
        $n = count($pembacaan);

        if ($n < 2) {
            return 0.0;
        }

        $jumlahKuadratSelisih = array_sum(
            array_map(fn (float $x): float => ($x - $rataRata) ** 2, $pembacaan),
        );

        $stdev = sqrt($jumlahKuadratSelisih / ($n - 1));

        // Pembacaan yang SEMUANYA sama persis harus ngasih stdev NOL BULAT,
        // bukan sisa pembulatan biner.
        //
        // Bukan kerapian: lima kali 1,74 mg/L (alat stabil, kejadian paling
        // biasa di lapangan) bikin `$rataRata` meleset satu bit dari 1,74,
        // dan stdev-nya keluar 2,48e-16 — bukan nol. Angka sekecil itu lolos
        // penjaga `typeA > 0` di [derajatKebebasanEfektif], terus dipangkat
        // empat di penyebut Welch-Satterthwaite sampai v_eff-nya 1,1e59.
        // Kolom `derajat_kebebasan_efektif` itu decimal(20,8) (maks ~1e12),
        // jadi MySQL nolak simpanannya dan SELURUH pengiriman lembar kerja
        // balik HTTP 500 — kerjaan teknisi ilang, tanpa satu pun pesan yang
        // nyebut sebabnya. Di SQLite (dipakai test) nggak kelihatan sama
        // sekali: tipenya longgar, angkanya masuk aja.
        //
        // Ambangnya RELATIF ke besaran pembacaannya, karena galat pembulatan
        // biner ikut membesar sama nilainya: 1e-12 dari 60000 cP beda jauh
        // dari 1e-12 dari 1,74 mg/L. Sebaran sebeneran yang sekecil ini
        // nggak ada artinya — resolusi alat terhalus di repo ini 1e-5.
        $skala = max(abs($rataRata), 1.0);

        return $stdev < $skala * 1e-12 ? 0.0 : $stdev;
    }

    /**
     * Gabung ketidakpastian: akar dari jumlah kuadrat. Ketidakpastian nggak
     * dijumlah lurus — komponennya saling bebas, jadi sebagiannya saling meniadakan.
     *
     * @param  list<float>  $nilai
     */
    private function akarJumlahKuadrat(array $nilai): float
    {
        return sqrt(array_sum(array_map(fn (float $u): float => $u ** 2, $nilai)));
    }
}
