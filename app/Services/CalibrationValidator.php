<?php

namespace App\Services;

use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\PaketAcuanVersi;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Models\UncertaintyCalculation;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\AutoclaveProfile;
use App\Services\Calibration\TitikUkurSesi;
use App\Support\AnakTimbanganMentah;
use App\Support\Angka;
use App\Support\DialIndicatorMentah;
use App\Support\FlowmeterMentah;
use App\Support\GayaMentah;
use App\Support\GridSensorMentah;
use App\Support\HeightGaugeMentah;
use App\Support\HydrometerMentah;
use App\Support\JangkaSorongMentah;
use App\Support\KodeSelRevisi;
use App\Support\LogMetodeTekananPiston;
use App\Support\MicrometerMentah;
use App\Support\PasanganStandarUutMentah;
use App\Support\PistonVolumeMentah;
use App\Support\SieveMentah;
use App\Support\SnapshotCmc;
use App\Support\StandarKedaluwarsa;
use App\Support\TekananMentah;
use App\Support\TimbanganMentah;
use App\Support\VolumetricGlasswareMentah;
use App\Support\WaktuMentah;
use Illuminate\Support\Collection;

/**
 * Pemeriksaan ulang sebelum sertifikat diterbitin (spesifikasi poin 11).
 *
 * Angka di sertifikat NGGAK boleh cuma disalin dari apa yang tersimpan waktu
 * teknisi submit. Sistem ngitung ULANG dari pembacaan mentah, terus ngadu
 * hasilnya sama yang tersimpan. Kalau beda, ada yang berubah di antaranya —
 * data alat diedit, standar diganti, atau barisnya disentuh langsung di DB.
 * Itu justru kasus yang paling berbahaya buat dokumen resmi, dan paling nggak
 * mungkin ketahuan dengan dilihat mata.
 *
 * Tiga tingkat temuan, karena nggak semuanya sama beratnya:
 *
 * - `error`      — sertifikat NGGAK BOLEH terbit. Datanya rusak/nggak lengkap
 *                  sampai keputusan PASS/FAIL nggak bisa dipertanggungjawabkan.
 * - `peringatan` — angka hasil hitung ulang beda dari yang tersimpan. Admin
 *                  boleh lanjut, tapi harus sadar & eksplisit (`abaikan_peringatan`).
 * - `info`       — kolom administratif sertifikat masih kosong. Nggak nahan
 *                  penerbitan; cuma bikin sertifikatnya ada strip.
 */
class CalibrationValidator
{
    public const ERROR = 'error';

    public const PERINGATAN = 'peringatan';

    /**
     * Berapa kali lipat CMC sebelum U95 dianggap mustahil.
     *
     * 10x sengaja longgar. Alat pelanggan yang bener-bener nggak stabil bisa
     * keluar 2–3x CMC, dan itu temuan yang sah — bukan sesuatu yang pantas
     * ditahan. Yang dicari di sini salah ketik, dan salah ketik satu digit
     * biasanya ngasih puluhan sampai ratusan kali lipat.
     */
    private const FAKTOR_U95_MELEDAK = 10.0;

    public const INFO = 'info';

    /** Peringatan: paket acuan tanpa versi berlaku, hitungan jatuh ke berkas JSON (G2 12 Des 2026). */
    public const KODE_ACUAN_FALLBACK_JSON = 'acuan_fallback_json';

    /**
     * Kode ERROR untuk sesi yang SENGAJA ditahan menunggu keputusan metode
     * Technical Manager (`CalibrationProfile::penahanTerbit()`). Tetap ERROR —
     * tidak ada "setujui tetap" — tapi `kalibrasi:sapu-sesi` melaporkannya
     * sebagai DITAHAN, bukan sesi rusak: datanya sehat, keputusannya yang
     * belum ada.
     */
    public const MENUNGGU_KEPUTUSAN_TM = 'menunggu_keputusan_tm';

    /**
     * Batas panjang judul peringatan sebelum dipotong.
     *
     * Judul notifikasi Filament satu baris; lewat dari ini dia terpotong sendiri
     * oleh tata letaknya, dan yang hilang justru ekor kalimat — bagian yang
     * paling sering memuat satuan dan rentangnya.
     */
    private const PANJANG_JUDUL = 120;

    /**
     * Lantai jatah kalimat, dipakai kalau ekornya makan hampir semua jatah.
     *
     * Tanpa lantai ini judulnya bisa jadi "… (+N titik lain yang sama)" — nol
     * kata soal APA yang salah, yang justru isi utamanya.
     */
    private const PANJANG_JUDUL_MINIMUM = 40;

    public function __construct(
        private readonly GumCalculator $gum,
        private readonly CalibrationProfileRegistry $profil,
    ) {}

    /**
     * @return array{
     *     valid: bool,
     *     boleh_terbit: bool,
     *     temuan: list<array<string, mixed>>,
     *     ringkasan: array<string, int>,
     * }
     */
    public function periksa(CalibrationSession $sesi): array
    {
        $sesi->loadMissing([
            'equipment', 'teknisi', 'standard', 'standarDicek',
            'rawMeasurements', 'uncertaintyCalculations.standard',
        ]);

        // Autoklaf nggak lewat model titik ukur — hasilnya snapshot JSON yang
        // deterministik & udah diadu presisi penuh ke master. Cek berbasis titik
        // (kelengkapan hitung, pembacaan mustahil, per-titik, U95-vs-CMC,
        // keputusan) nggak berlaku; yang relevan cuma kondisi lingkungan &
        // kelengkapan snapshot.
        //
        // `periksaAlatTanpaCmc` ikut TERTINGGAL di cabang non-Autoklaf, dan itu
        // bukan kelalaian: lantai CMC Autoklaf nggak datang dari
        // `calibration_capabilities` sama sekali, dia dibaca
        // `AutoclaveInputBuilder` dari `config/autoclave.php`. Jadi baris
        // kemampuan yang belum lengkap nggak ngubah satu angka pun di sesi
        // Autoklaf, dan mesangin peringatan di situ cuma bikin tiap sesi
        // Autoklaf minta konfirmasi buat sesuatu yang nggak ngaruh — persis
        // cara peringatan berhenti dibaca orang.
        $temuan = $sesi->adalahAutoclave()
            ? $this->periksaAutoclave($sesi)
            : $this->periksaTitikDiLingkupAcuan($sesi);

        $ringkasan = [
            self::ERROR => 0,
            self::PERINGATAN => 0,
            self::INFO => 0,
        ];

        foreach ($temuan as $t) {
            $ringkasan[$t['tingkat']]++;
        }

        return [
            // `valid` = nggak ada temuan sama sekali di luar info.
            'valid' => $ringkasan[self::ERROR] === 0 && $ringkasan[self::PERINGATAN] === 0,
            // `boleh_terbit` = nggak ada yang fatal. Peringatan masih bisa
            // dilewatin admin secara sadar.
            'boleh_terbit' => $ringkasan[self::ERROR] === 0,
            'temuan' => $temuan,
            'ringkasan' => $ringkasan,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function periksaKelengkapanHitung(CalibrationSession $sesi): array
    {
        $temuan = [];

        if ($sesi->uncertaintyCalculations->isEmpty()) {
            $temuan[] = $this->temuan(
                self::ERROR,
                'titik_kosong',
                'Sesi ini nggak punya satu pun titik hasil hitung — nggak ada yang bisa disertifikasi.',
            );
        }

        // Toleransi kosong cuma jadi temuan kalau alatnya MEMANG divonis
        // PASS/FAIL. Ada jenis alat yang nggak — Conductivity Meter nggak punya
        // satu pun batas keberterimaan di seluruh master-nya, dan sertifikatnya
        // berhenti di `Correction` + `U95%`. Buat alat kayak gitu, `toleransi`
        // NULL itu jawaban yang benar, dan nahan penerbitannya berarti minta
        // orang ngarang kriteria kelulusan biar lembarnya bisa lewat.
        $profilAlat = $sesi->equipment !== null
            ? $this->profil->untukAlat($sesi->equipment)
            : null;

        // Alat yang batasnya lahir PER TITIK juga lewat — `equipments.toleransi`
        // NULL di situ bukan data kurang, tapi bentuk yang bener.
        //
        // Viscometer: MPE-nya `TK x SMC x 10000 / RPM x 0,013`, beda tiap titik
        // karena spindle & RPM-nya beda (4,14 / 22,08 / 1921,84 cP dalam SATU
        // sesi). Nggak ada satu angka yang bisa ditaruh di kolom alat tanpa
        // ngarang. `CalibrationController::alasanBelumBisaDihitung()` udah
        // ngerti itu lewat `toleransiDariKolomAlat()`; penjaga di sini belum,
        // jadi sesinya kehitung & kesimpen rapi lalu MENTOK di approve —
        // `boleh_terbit: false`, sertifikat nggak pernah terbit, dan alasannya
        // nunjuk kolom yang emang sengaja dikosongin.
        //
        // Yang tetap ditahan: profil per titik yang ternyata NGGAK ngasih
        // toleransi ke satu titik pun. Itu beneran vonis tanpa dasar.
        $toleransiPerTitik = $profilAlat?->toleransiDariKolomAlat() === false;

        $adaToleransiTitik = $sesi->uncertaintyCalculations
            ->contains(fn ($t): bool => $t->toleransi !== null);

        $toleransiKosong = $sesi->equipment === null
            || ($toleransiPerTitik
                ? ! $adaToleransiTitik
                : $sesi->equipment->toleransi === null && $profilAlat?->punyaToleransi() !== false);

        if ($toleransiKosong) {
            $temuan[] = $this->temuan(
                self::ERROR,
                'toleransi_kosong',
                $toleransiPerTitik
                    ? 'Nggak ada satu titik pun yang punya batas MPE, jadi keputusan PASS/FAIL nggak punya dasar.'
                    : 'Alat belum punya nilai toleransi, jadi keputusan PASS/FAIL nggak punya dasar.',
            );
        }

        // Titik yang datanya kecatat di lembar kerja tapi nggak kehitung —
        // pembacaannya kurang dari 2, standarnya belum dipilih, atau alatnya
        // belum punya toleransi. Titik ini NGGAK bakal muncul di sertifikat,
        // dan admin harus tau itu sebelum nerbitin, bukan sesudah pelanggan
        // nanya kenapa barisnya kurang.
        $titikMentah = $sesi->rawMeasurements
            ->where('tahap', 'sesudah_adjustment')
            ->pluck('titik_ke')
            ->unique();
        $titikTerhitung = $sesi->uncertaintyCalculations->pluck('titik_ke')->unique();

        // Sebab yang disebut harus yang BENERAN berlaku buat lembar ini.
        //
        // Dulu kalimatnya menyodorkan tiga tebakan yang sama buat semua alat,
        // termasuk "toleransi alat kosong". Buat lembar yang memang SENGAJA
        // tanpa toleransi sebab itu mustahil, dan menyebutnya mengarahkan orang
        // mengisi kolom yang sengaja dikosongkan. Mengisi kolom itu pernah
        // mematikan seluruh sesi Conductivity.
        //
        // Yang dimaksud "lembar tanpa toleransi" TIDAK ditulis sebagai daftar
        // di sini, dan itu disengaja. Versi sebelumnya menulisnya — "kelima
        // Enclosure, TITS, Autoklaf, DO, Gas Detector, Conductivity, Spectro" —
        // dan daftar itu langsung basi begitu Thermocouple, Termometer Gelas,
        // dan Thermohygrometer mendarat: sebelas nama buat lima belas lembar,
        // TIDS pun sudah kelewat sejak sebelum itu. Kodenya sendiri nggak
        // pernah salah — dia nanya `punyaToleransi()`, jadi lembar ke-21 ikut
        // kesapu tanpa ada yang perlu ingat. Yang basi cuma prosanya, dan prosa
        // yang basi di sebelah kode yang benar bikin pembaca berikutnya ngira
        // penjaganya yang bolong.
        //
        // Yang berlaku: profil dengan `punyaToleransi() === false`. Buat tahu
        // isinya hari ini, tanya registry-nya, jangan cari daftar di prosa:
        //
        //   collect(app(CalibrationProfileRegistry::class)->semua())
        //       ->reject->punyaToleransi()->map->kode()
        //
        // Bukti bahwa predikat ini yang bener: 15 baris di atas, pemeriksa
        // `toleransi_kosong` sudah TIDAK menyala buat lembar-lembar itu. Dua
        // tempat di satu fungsi yang sama pernah beda bunyi — yang satu diam,
        // yang satu tetap menyebutnya.
        //
        // @see PeringatanPalsuTest::test_sebab_toleransi_disaring_dari_registry_bukan_daftar_tulis_tangan
        //      — nyapu tiap sesi ter-seed, harapannya diturunkan dari profilnya
        //      masing-masing, dan digigit dua arah.
        //
        // Ambang pengulangannya juga beda per lembar: GUM minta 2, grid
        // Enclosure minta 4 per sensor. Ditanya ke profilnya, bukan dipatok.
        $sebab = ['pengulangan kurang dari '.($profilAlat?->minPengulanganPerTitik() ?? GumCalculator::MIN_PENGULANGAN)];
        $sebab[] = 'standar acuan belum kebaca';

        if ($profilAlat === null || $profilAlat->punyaToleransi()) {
            $sebab[] = 'toleransi alat kosong';
        }

        // Titik yang SENGAJA dinonaktifkan (titik sesi) memang tidak dihitung —
        // itu keputusan tercatat, bukan data kurang.
        $setTitik = TitikUkurSesi::dariSesi($sesi);
        $titikNonaktif = $sesi->rawMeasurements
            ->filter(fn ($m): bool => TitikUkurSesi::nonaktif($setTitik, $m->titik_ukur))
            ->pluck('titik_ke')
            ->unique();

        foreach ($titikMentah->diff($titikTerhitung)->diff($titikNonaktif)->sort() as $ke) {
            $temuan[] = $this->temuan(
                self::PERINGATAN,
                'titik_tidak_terhitung',
                "Titik ke-{$ke} ada pembacaannya tapi nggak kehitung — datanya belum cukup, atau ditahan penjaga profil alat. "
                    .'Kemungkinan sebab: '.implode(', ', $sebab).'. '
                    // Daftar di atas tebakan umum, bukan hasil memeriksa titik ini.
                    // Micrometer dengan pra-evaluasi identik ditahan penjaga profil
                    // padahal pengulangan 10 dan standarnya terbaca; alasan sebenarnya
                    // hanya dicatat di `belum_dihitung`.
                    .'Daftar ini cuma tebakan umum: alasan pastinya (mis. pra-evaluasi Micrometer yang identik) ada di '
                    .'`belum_dihitung` pada respons simpan atau pratinjau. '
                    .'Titik ini nggak akan muncul di sertifikat.',
                ['titik_ke' => (int) $ke],
            );
        }

        if ($sesi->rawMeasurements->where('is_verified', false)->isNotEmpty()) {
            $temuan[] = $this->temuan(
                self::ERROR,
                'ocr_belum_diverifikasi',
                'Masih ada pembacaan hasil OCR yang belum dikonfirmasi teknisi.',
            );
        }

        // Standar yang sertifikatnya kadaluarsa bikin ketertelusuran putus —
        // temuan asesor, dan sertifikatnya bisa ditarik.
        //
        // DUA ukuran, dan dua-duanya ERROR:
        //
        //  - kedaluwarsa pada TANGGAL KALIBRASI sesi — yang menentukan sah
        //    tidaknya pengukuran itu (ISO/IEC 17025 6.4/6.5). Sebelum 8 Okt
        //    2026 tidak diperiksa sama sekali: tujuh workbook Volumetric Rev.7
        //    dihitung dengan termometer standar yang sudah lewat 56 hari, dan
        //    sistem diam.
        //  - kedaluwarsa HARI INI — aturan lama, dipertahankan (tidak
        //    dilonggarkan): menerbitkan sertifikat yang menunjuk standar yang
        //    hari ini sudah tidak berlaku tetap ditahan.
        $tanggalKalibrasi = $sesi->tanggal_kalibrasi;

        // Saklar `standar.tahan_kedaluwarsa` (keputusan pemilik 11 Des 2026): bawaan MATI = standar
        // kedaluwarsa tidak menahan, cuma PERINGATAN `standar_kedaluwarsa` (nama + tanggal berlaku).
        // Nyala = dua cabang ERROR di bawah, persis perilaku lama.
        $tahan = StandarKedaluwarsa::menahan($tanggalKalibrasi);

        foreach ($this->standarTerpakai($sesi) as $standar) {
            if (! $tahan) {
                $lewatDiTanggal = $tanggalKalibrasi !== null && ! $standar->berlakuPada($tanggalKalibrasi);

                if ($lewatDiTanggal || ! $standar->masihBerlaku()) {
                    $acuan = ($lewatDiTanggal ? $tanggalKalibrasi : now())->copy();
                    $p = StandarKedaluwarsa::peringatan(
                        (string) $standar->nama,
                        (string) $standar->berlaku_sampai?->format('d/m/Y'),
                        $acuan->format('d/m/Y'),
                    );
                    $temuan[] = $this->temuan(
                        self::PERINGATAN,
                        $p['kode'],
                        $p['pesan'],
                        [
                            'standard_id' => $standar->id,
                            'nama' => $standar->nama,
                            'berlaku_sampai' => $standar->berlaku_sampai?->toDateString(),
                            'tanggal_kalibrasi' => $tanggalKalibrasi?->toDateString(),
                        ],
                    );
                }

                continue;
            }

            if ($tanggalKalibrasi !== null && ! $standar->berlakuPada($tanggalKalibrasi)) {
                $temuan[] = $this->temuan(
                    self::ERROR,
                    'standar_kadaluarsa',
                    "Sertifikat standar \"{$standar->nama}\" berlaku sampai "
                        .$standar->berlaku_sampai?->format('d/m/Y').', sedangkan sesi ini dikalibrasi '
                        .$tanggalKalibrasi->format('d/m/Y').' — kedaluwarsa pada tanggal kalibrasi.',
                    ['standard_id' => $standar->id, 'tanggal_kalibrasi' => $tanggalKalibrasi->toDateString()],
                );
            } elseif (! $standar->masihBerlaku()) {
                $temuan[] = $this->temuan(
                    self::ERROR,
                    'standar_kadaluarsa',
                    "Sertifikat standar \"{$standar->nama}\" udah lewat masa berlaku "
                        .$standar->berlaku_sampai?->format('d/m/Y').'.',
                    ['standard_id' => $standar->id],
                );
            }
        }

        return $temuan;
    }

    /**
     * Pembacaan yang **alatnya sendiri nggak mungkin nampilin** — bukan
     * pembacaan yang "kelihatan aneh".
     *
     * ## Kenapa cuma yang mustahil, bukan yang mencurigakan
     *
     * 6 Agt 2026 sesi chlorine kesimpen dengan pembacaan 1,90 buat standar 1,83,
     * padahal kertas labnya 1,86 — salah ketik satu digit yang nembus sampai
     * sertifikat terbit. Yang pertama dicoba: nyalain peringatan kalau
     * |error| + U mepet ke toleransi. Diadu ke data nyata, ambangnya gugur:
     *
     *     Turbidimeter master, titik 1.000 NTU  → rasio 0,958
     *     pH master 012-CAL-524, titik 10,01    → rasio 0,811
     *     Chlorine 1,90 (yang salah)            → rasio 1,000
     *     Chlorine 1,86 (yang benar)            → rasio 0,733
     *
     * Ambang mana pun yang nangkep si 1,90 ikut nyalain peringatan di dua
     * SERTIFIKAT MASTER yang benar. Alasannya sederhana: 1,90 buat standar 1,83
     * itu meleset 3,8% — angka yang sama sekali wajar buat alat bertoleransi
     * 8%. Nggak ada ambang yang bisa misahin salah ketik dari penyimpangan
     * beneran, karena emang nggak beda. Yang bisa mbedain cuma orang yang
     * mbandingin ke lembar kerjanya.
     *
     * Jadi yang diperiksa di sini cuma yang OBJEKTIF salah, dan dua-duanya
     * nggak nyala satu kali pun di data master ketiga alat:
     *
     *  1. **Di luar rentang ukur alat** — nangkep koma kegeser (18,6 buat alat
     *     0–4 mg/L).
     *  2. **Bukan kelipatan resolusi** — nangkep digit kelebihan (1,867 di alat
     *     yang layarnya cuma bisa nampilin dua desimal). Alatnya nggak bisa
     *     nampilin angka itu, jadi nggak mungkin itu yang dibaca teknisi.
     *
     * Dua-duanya PERINGATAN, bukan error: admin tetap boleh lanjut kalau dia
     * yakin (mis. alat rusak yang beneran nampilin di luar rentang), asal sadar.
     *
     * Tahap `sebelum_adjustment` ikut diperiksa. Dia nggak masuk hitungan
     * sertifikat, tapi tetap kecetak di lembar kerja yang diarsip — dan salah
     * ketik di situ sama nyasarnya buat orang yang baca arsipnya nanti.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaPembacaanMustahil(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        if ($alat === null) {
            return [];
        }

        $profil = $this->profil->untukAlat($alat);
        $satuan = $alat->satuan ?? '';
        $temuan = [];

        // Berapa baris yang menempati tiap (tahap, titik ukur, pengulangan).
        //
        // Kode sel cuma jujur kalau tripel itu nunjuk TEPAT SATU baris. Di
        // matriks Autoklaf nggak: delapan baris besaran (`Temp. Disk 1`,
        // `Indikator Pressure`, dst.) semuanya ber-`titik_ukur` nol, jadi satu
        // kode bakal nunjuk delapan kotak sekaligus — dan yang kesorot merah
        // jadi angka yang justru sudah benar.
        //
        // Yang kembar nggak dikasih kode sama sekali. Temuannya tetap muncul
        // dengan prosa yang menyebut posisinya; yang hilang cuma kemampuan
        // ngetuknya jadi penanda.
        $penghuni = [];

        foreach ($sesi->rawMeasurements as $m) {
            if ($m->peran_sensor !== null) {
                continue;
            }

            $kunci = sprintf('%s|%s|%d', $m->tahap, (float) $m->titik_ukur, (int) $m->pembacaan_ke);
            $penghuni[$kunci] = ($penghuni[$kunci] ?? 0) + 1;
        }

        $setTitik = TitikUkurSesi::dariSesi($sesi);

        foreach ($sesi->rawMeasurements->sortBy(['titik_ke', 'pembacaan_ke']) as $m) {
            /** @var RawMeasurement $m */
            $nilai = $m->pembacaan === null ? null : (float) $m->pembacaan;

            // Titik nonaktif tidak dihitung dan tidak dicetak; pembacaannya
            // tinggal arsip — sering justru dinonaktifkan KARENA aneh.
            if ($nilai === null || TitikUkurSesi::nonaktif($setTitik, $m->titik_ukur)) {
                continue;
            }

            $ke = (int) $m->titik_ke;
            $ulang = (int) $m->pembacaan_ke;
            // Baris GRID wajib nyebut PERANNYA. Satu set point Enclosure isinya
            // 9 termokopel + Indikator + Suhu Ruang, dan tanpa ini kesebelasnya
            // berlabel sama persis: "Titik ke-1 Repeat 1" — sepuluh sampai
            // sebelas pesan identik byte per byte buat satu sel.
            //
            // Perannya bukan hiasan: begitu ketahuan itu baris Suhu Ruang,
            // arti peringatannya berubah total. Admin yang nggak bisa tahu baris
            // mana yang dimaksud nggak punya cara mengembalikannya ke teknisi
            // dengan jelas.
            $peran = match ($m->peran_sensor) {
                'termokopel' => ' Termokopel no. '.($m->sensor_ke ?? '?'),
                'indikator' => ' Indikator',
                'suhu_ruang' => ' Suhu Ruang',
                default => '',
            };

            $di = "Titik ke-{$ke}{$peran} Repeat {$ulang}";

            // Kode SEL buat temuan di baris ini — supaya penolakan admin bisa
            // menandai satu kotak, bukan seluruh tabel. Lihat [KodeSelRevisi].
            //
            // `titik_ke` sengaja TIDAK dipakai buat kodenya walau sudah ada di
            // atas: itu posisi baris, dan posisinya geser tiap bentuk lembar
            // berubah. Penanda yang menempel ke posisi bakal berpindah ke angka
            // lain tanpa satu pun error.
            //
            // Baris GRID (Enclosure) belum punya kode sel: selnya berkoordinat
            // (sensor, repeat), bukan (titik, kolom, repeat), jadi kode kolom
            // datar bakal nunjuk kotak yang salah. Sampai bentuknya ada,
            // temuannya tetap muncul dengan prosa yang menyebut posisinya —
            // cuma nggak bisa diketuk jadi penanda.
            $tripel = sprintf('%s|%s|%d', $m->tahap, (float) $m->titik_ukur, $ulang);

            $kodeSel = $m->peran_sensor !== null || ($penghuni[$tripel] ?? 0) !== 1
                ? null
                : KodeSelRevisi::buat(
                    (string) $m->tahap,
                    (float) $m->titik_ukur,
                    'pembacaan',
                    $ulang,
                );

            // Dibandingin dalam SATUAN ALAT, bukan satuan yang kecatat di baris
            // pembacaan. Buat alat yang lembarnya satu satuan (hampir semuanya)
            // ini nggak ngubah angkanya sama sekali; buat Conductivity Meter —
            // yang nyampur µS/cm & mS/cm dalam satu lembar — ini yang bikin
            // 1413 µS/cm nggak lagi ke-flag "di luar rentang 0–100 mS/cm".
            $nilaiAlat = $profil->nilaiDalamSatuanAlat($nilai, $m->satuan, $alat);
            $titikAlat = $profil->titikDalamSatuanAlat((float) $m->titik_ukur, $m->satuan, $alat);

            // Pembacaan yang DEKAT ke titik yang lagi dikalibrasi dilewat,
            // walau titiknya sendiri di luar rentang terdaftar alat.
            //
            // Aturan ini ada buat nangkep SALAH KETIK ("komanya kegeser"), dan
            // pembacaan di titik yang emang lagi diukur menurut definisi bukan
            // salah ketik — itu justru angka yang diharapkan.
            //
            // Kasus nyatanya Conductivity: larutan standarnya 111 mS/cm
            // sementara rentang alat kecatat 0–100 mS/cm (masternya sendiri
            // nulis `Rentang Ukur 0-100` lalu ngalibrasi di 111). Tiap approve
            // ngeluarin 4 peringatan yang selalu bisa diabaikan — dan itu yang
            // bahaya: admin belajar nekan "SETUJUI TETAP" tanpa baca, lalu
            // peringatan yang beneran penting ikut tenggelam.
            //
            // Yang meleset jauh TETAP kena: 1106,7 atau 11,067 di titik 111
            // masih ke-flag. Kalau titik standarnya sendiri emang di luar
            // kemampuan alat, itu pertanyaan ke master alat — bukan sesuatu
            // yang pantas diteriakin per pembacaan.
            // Baris SUHU RUANG diadu ke pita ruang lab, bukan ke rentang ukur
            // chamber. Dia suhu ruangan tempat alatnya berdiri (~25 °C), bukan
            // pengukuran alat — dan sudah dinyatakan tiga kali oleh kode
            // Enclosure sendiri: "tercatat, bukan terhitung".
            //
            // Sebelum ini dia lolos ke pemeriksaan di bawah, dan penggarisnya
            // salah ke DUA arah sekaligus.
            //
            // Rentang di tabel berikut CONTOH jenis chamber, BUKAN data alat
            // yang terdaftar. Perlu ditulis begini karena pernah kebaca sebagai
            // data, lalu jadi butir terbuka "rentang inkubator 30–300 perlu
            // dicek ke spesifikasi unit fisiknya" yang menghuni daftar
            // permintaan — padahal inkubator di database ini 15–100 sejak
            // commit pertamanya, dan 30–300 itu punya `Oven Memmert UN55` di
            // `DemoDataSeeder` yang nol sesi.
            //
            //   Inkubator 30–300     → 20 peringatan palsu per sesi
            //   Furnace 300–1000     → 20, SELALU (25 °C nggak akan pernah masuk)
            //   Refrigerator −20–10  → 20, SELALU
            //
            // Dua alat enclosure yang BENERAN terdaftar nggak kena satu pun:
            // Incubator INCUCELL 15–100 dan Oven Memmert UN260 0–300 — 25 °C
            // masuk dua-duanya. Jadi yang ditutup di sini bukan kebakaran yang
            // lagi menyala melainkan penggaris yang salah, dan dia mulai
            // menyala di hari lab mendaftarkan furnace atau refrigerator —
            // dua-duanya pekerjaan enclosure biasa.
            //
            // dan pemeriksaannya TERBALIK: 24,6 °C yang benar diteriakin,
            // sementara 121 °C (salah salin satu baris) dan 246 °C (koma
            // kegeser) lolos tanpa suara — dua-duanya kebetulan masuk 30–300.
            //
            // Peringatan palsu yang selalu muncul melatih admin menekan
            // "SETUJUI TETAP" tanpa membaca, lalu peringatan yang benar-benar
            // penting ikut tenggelam. Pitanya sama dengan yang sudah dipakai
            // jalur OCR autoklaf — satu angka, satu tempat.
            if ($m->peran_sensor === 'suhu_ruang') {
                $pita = AutoclaveProfile::PITA_SUHU_RUANG;

                if ($nilai < $pita['min'] || $nilai > $pita['maks']) {
                    $temuan[] = $this->temuan(
                        self::PERINGATAN,
                        'suhu_ruang_di_luar_pita',
                        "{$di}: suhu ruang {$nilai} °C di luar pita ruang kerja "
                            ."({$pita['min']}–{$pita['maks']} °C). "
                            .'Kemungkinan besar salah salin dari baris lain, atau komanya kegeser.',
                        ['titik_ke' => $ke, 'pembacaan_ke' => $ulang, 'nilai' => $nilai, 'kode_sel' => $kodeSel],
                    );
                }

                continue;
            }

            // Pembacaan yang BESARANNYA bukan besaran alat itu dilewati
            // seluruh penjaga di bawah — rentang maupun kelipatan resolusi.
            //
            // Dua penjaga itu sama-sama mengadu angka yang diketik ke kolom
            // `equipments` (`range_min..range_max`, `resolusi`), dan itu benar
            // selama yang diketik memang besaran yang sama. Hydrometer alat
            // pertama yang bukan begitu: rentangnya **g/ml** (0,600-0,650),
            // sementara yang dipungut kertasnya **gram** (21,27) dan **°C**
            // (20,6). Densitasnya lahir belakangan dari metode Cuckow, tidak
            // pernah diketik siapa pun.
            //
            // Tanpa pengecualian ini, sesi yang angkanya sama persis dengan
            // master memuntahkan 18 peringatan sekaligus — SEMUA pembacaannya —
            // berbunyi "pembacaan 21.2727 g/ml jauh di luar rentang ukur alat
            // (0.6-0.65 g/ml), kemungkinan besar komanya kegeser". Satuannya
            // pun ikut salah tercetak.
            //
            // Alasannya sama persis dengan pengecualian `suhu_ruang` dan
            // `termokopel` di atas, dan sudah ditulis di sana: peringatan palsu
            // yang SELALU muncul melatih admin menekan "SETUJUI TETAP" tanpa
            // membaca, lalu peringatan yang benar-benar penting ikut tenggelam.
            // Bedanya, di sini palsunya bukan satu-dua baris tapi semuanya.
            //
            // Yang hilang dari perlindungan, dan apa gantinya. Melewatkan kedua
            // deret ini MENCABUT penjaga "koma kegeser" yang dipunyai tiga
            // puluh dua alat lain — `diLuarRentang` cuma punya satu pemanggil,
            // yaitu blok di bawah ini. Diukur waktu review: satu koma kegeser
            // di kolom Weight (21,2727 → 2,12727 g) menerbitkan densitas
            // 0,468497 g/ml buat tanda skala 0,610 — mustahil, skalanya cuma
            // 0,600-0,650 — dan sesinya lolos `valid = true` tanpa satu pun
            // temuan.
            //
            // Gantinya BUKAN di sini, karena di sini yang tersedia cuma angka
            // mentahnya: penggantinya `HydrometerProfile::
            // peringatanKoreksiTidakMasukAkal()`, yang mengadu DENSITAS TERBIT
            // ke lebar skala alat. Itu satu-satunya tempat perbandingan itu
            // bisa dilakukan, karena densitasnya baru ada sesudah rantai Cuckow
            // jalan. Jangan melonggarkan pengecualian di bawah tanpa memeriksa
            // gerbang itu masih hidup.
            if (in_array($m->peran_sensor, HydrometerMentah::PERAN_BUKAN_BESARAN_ALAT, true)) {
                continue;
            }

            // Volumetric sama persis: yang tercatat berat (g) dan suhu air
            // (°C), rentang alatnya mL. Tanpa ini tiap pembacaan sesi yang
            // benar dilaporkan "di luar rentang ukur" — peringatan palsu yang
            // melatih admin menekan "setujui tetap" tanpa membaca.
            if (in_array($m->peran_sensor, VolumetricGlasswareMentah::PERAN_BUKAN_BESARAN_ALAT, true)) {
                continue;
            }

            // Gaya: yang tercatat pembacaan UUT dalam satuan mesinnya (kgf/kN),
            // dibaca dari empat posisi. Rentang alatnya sendiri bisa ditulis
            // dalam satuan lain, jadi tanpa pengecualian ini tiap pembacaan sesi
            // yang benar dilaporkan "di luar rentang ukur" — dan peringatan
            // palsu melatih admin menekan "setujui tetap" tanpa membaca.
            if (in_array($m->peran_sensor, GayaMentah::PERAN_BUKAN_BESARAN_ALAT, true)) {
                continue;
            }

            // Piston volume: yang tercatat massa kumulatif (g) & suhu air (°C),
            // rentang alatnya ml. Alasannya sama dengan Volumetric di atas.
            if (in_array($m->peran_sensor, PistonVolumeMentah::PERAN_BUKAN_BESARAN_ALAT, true)) {
                continue;
            }

            // Micrometer: nominal keping balok ukur (`mikro_balok`) adalah
            // standar yang ditumpuk, bukan pembacaan UUT. Tanpa pengecualian ini
            // tiap sesi wajar dilaporkan "pembacaan 14 mm jauh di luar rentang
            // ukur alat (25–50 mm)" — peringatan palsu yang melatih admin
            // menekan "setujui tetap" tanpa membaca. Yang tetap diadu hanya
            // `mikro_pembacaan` (penunjukan mikrometer yang sebenarnya).
            if (in_array($m->peran_sensor, MicrometerMentah::PERAN_BUKAN_BESARAN_ALAT, true)) {
                continue;
            }

            if ($this->diLuarRentang($nilaiAlat, $alat)
                && ! $this->dekatTitikStandar($nilaiAlat, $titikAlat)) {
                $temuan[] = $this->temuan(
                    self::PERINGATAN,
                    'pembacaan_di_luar_rentang',
                    "{$di}: pembacaan {$nilai} {$satuan} jauh di luar rentang ukur alat "
                        ."({$alat->range_min}–{$alat->range_max} {$satuan}). "
                        .'Kemungkinan besar komanya kegeser waktu ngetik.',
                    ['titik_ke' => $ke, 'pembacaan_ke' => $ulang, 'nilai' => $nilai, 'kode_sel' => $kodeSel],
                );

                continue;
            }

            // Pembacaan TERMOKOPEL enclosure dilewati: angkanya dibaca di layar
            // KALIBRATOR/recorder, bukan di layar alat yang dikalibrasi, jadi
            // `equipments.resolusi` (daya baca indikator enclosure, 0,1 °C) itu
            // penggaris yang salah. Data master asli memang berpresisi 0,01 °C,
            // jadi tanpa pengecualian ini tiap sesi enclosure memuntahkan
            // belasan peringatan palsu — dan peringatan palsu yang selalu muncul
            // justru melatih admin menekan "setujui tetap" tanpa membaca.
            //
            // Baris `indikator` TIDAK dilewati: itu memang pembacaan layar alat,
            // jadi kelipatan resolusinya tetap wajib masuk akal.
            if ($m->peran_sensor === 'termokopel') {
                continue;
            }

            // Lembar yang daya bacanya nggak bisa diwakili satu angka nggak
            // diadu ke sini sama sekali. Lihat [CalibrationProfile::
            // pembacaanDiadukeResolusi].
            if (! $profil->pembacaanDiadukeResolusi()) {
                continue;
            }

            // Resolusi bisa beda per titik (Turbidimeter: 0,01 / 0,1 / 1 NTU),
            // jadi ditanya ke profilnya dulu — bukan langsung pakai satu angka
            // di master alat.
            $resolusi = $profil->resolusiTitik((float) $m->titik_ukur)
                ?? ($alat->resolusi === null ? null : (float) $alat->resolusi);

            if ($resolusi === null || $resolusi <= 0) {
                continue;
            }

            if (! $this->kelipatanDari($nilai, $resolusi)) {
                $temuan[] = $this->temuan(
                    self::PERINGATAN,
                    'pembacaan_bukan_kelipatan_resolusi',
                    "{$di}: pembacaan {$nilai} {$satuan} bukan kelipatan resolusi alat "
                        ."({$resolusi} {$satuan}), jadi layarnya nggak mungkin nunjukin angka itu. "
                        .'Kemungkinan besar kelebihan digit waktu ngetik.',
                    ['titik_ke' => $ke, 'pembacaan_ke' => $ulang, 'nilai' => $nilai, 'resolusi' => $resolusi, 'kode_sel' => $kodeSel],
                );
            }
        }

        return $temuan;
    }

    /**
     * Di luar rentang ukur, **dikasih pita jaga selebar toleransi alat**.
     *
     * Batas mentahnya nggak bisa dipakai apa adanya. Titik kalibrasi teratas
     * itu justru duduk PERSIS di batas rentang, jadi pembacaan yang normal pun
     * lewat sedikit: master Turbidimeter (`Master Data TurbidiMeter_CSV`) nyatet
     * 1001 NTU di titik 1.000 NTU sementara rentang alatnya 0–1000, dan itu
     * angka asli yang kecetak di sertifikat lab (UUT 1.000,6). Tanpa pita jaga,
     * empat dari lima pembacaan di titik teratas ke-flag tiap sesi Turbidimeter
     * — persis jenis temuan yang bikin orang berhenti baca temuan.
     *
     * Toleransi alat dipakai sebagai lebar pitanya karena itu ukuran "masih
     * masuk akal buat alat ini" yang sudah dipegang lab, bukan angka baru yang
     * dikarang di sini. Chlorine rentang 0–4 toleransi 0,15: pembacaan 18,6
     * (koma kegeser dari 1,86) tetap ketangkep, 4,1 nggak.
     */
    /**
     * Batas kelembaban yang MASUK AKAL buat ruang lab. Bukan batas alat —
     * higrometer bisa baca 0–100 — tapi batas ruangan berpendingin yang lagi
     * dipakai kerja. Di luar ini hampir pasti salah ketik.
     *
     * Publik karena pindai formulir asli memakai rentang yang SAMA untuk isian
     * Env. (`PemrosesScanLembarKerja::aturanIsian()`) — satu sumber, bukan salinan.
     */
    public const KELEMBABAN_MIN = 20.0;

    public const KELEMBABAN_MAKS = 90.0;

    /**
     * Pergeseran kelembaban selama satu sesi. Ruangan bisa naik-turun beberapa
     * persen; puluhan persen artinya salah satu dari dua angkanya salah ketik.
     */
    private const DELTA_KELEMBABAN_WAJAR = 20.0;

    /**
     * Pembacaan thermohygro yang ruangannya nggak mungkin segitu.
     *
     * Sesi Turbidimeter `KAL/2026/08/0021` (8 Agt 2026) kesimpen
     * `kelembaban_awal = 2`. Dua persen RH itu lebih kering dari gurun — jelas
     * `52` yang kepencet jadi `2`. Yang bikin mahal bukan salah ketiknya, tapi
     * sistemnya nerima tanpa sepatah kata: Δ jadi 53, dan sertifikatnya kecetak
     * `%RH: 28% ± 53%` — ketidakpastian dua kali lipat nilainya sendiri, di
     * dokumen terakreditasi.
     *
     * Rumus U95%-nya sendiri bener (`√(4,8² + 53²)`), dan itu justru intinya:
     * masukan ngawur nggak bikin hitungannya meledak, cuma bikin hasilnya
     * ngawur dengan rapi. Jadi yang mesti nangkep validator, bukan rumusnya.
     *
     * ## Kenapa naik dari PERINGATAN ke ERROR
     *
     * Awalnya peringatan, alasannya masuk akal: admin yang mutusin, dan sesi
     * insitu di gudang tanpa AC beneran bisa lembab ekstrem.
     *
     * Yang nggak diperhitungkan: peringatan yang bisa diabaikan itu, ternyata,
     * diabaikan. Disisir ke MySQL produksi 14 Agt 2026 — DUA sertifikat sudah
     * beredar dengan angka yang persis diperingatkan di sini:
     *
     *     CAL/2026/08/0022  (KAL/2026/08/0025)  %RH: 28% ± 53,2%
     *     CAL/2026/08/0027  (KAL/2026/08/0031)  %RH: 27% ± 53,2%
     *
     * Ketidakpastian dua kali lipat nilainya sendiri, di dokumen terakreditasi.
     * Peringatannya nyala di dua-duanya dan tetap di-"SETUJUI TETAP".
     *
     * Jadi batasnya digeser ke tempat yang beda: rentang [KELEMBABAN_MIN] –
     * [KELEMBABAN_MAKS] itu 20–90 %RH, dan di luar itu bukan "ruangan yang
     * ekstrem" — itu angka yang nggak bisa dibaca thermohygro mana pun di
     * ruangan berpenghuni. Gudang tanpa AC paling parah masih di dalam rentang.
     * Yang di luar rentang cuma dua kemungkinan: salah ketik, atau alatnya
     * rusak. Dua-duanya nggak pantas jadi sertifikat.
     *
     * Delta yang ekstrem TETAP peringatan: dua angka yang sama-sama masuk
     * rentang tapi jauh (30 → 80) beneran bisa kejadian di sesi panjang.
     *
     * Cara mbenerin sesi yang ketahan: ralat angkanya di lembar kerja. Kalau
     * angkanya emang segitu, yang mesti dicek thermohygro-nya — bukan
     * sertifikatnya yang dipaksa keluar.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Pemeriksaan khusus sesi Autoklaf. Nggak ada titik ukur buat diadu; yang
     * dijaga: snapshot hasilnya ada isinya, dan kondisi lingkungan masih masuk
     * akal (dipakai bersama alat lain). Snapshot-nya sendiri deterministik —
     * dihitung server dari data ukur + tabel kalibrator, bukan diketik.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaAutoclave(CalibrationSession $sesi): array
    {
        $temuan = $this->periksaKondisiLingkunganMustahil($sesi);

        $hasil = $sesi->hasil_autoclave;
        $adaSuhu = is_array($hasil) && ! empty($hasil['suhu']['sensor'] ?? []);
        $adaTekanan = is_array($hasil) && ! empty($hasil['tekanan'] ?? []);

        // "Blok suhu nggak dikirim" dan "blok suhu dikirim tapi kosong total"
        // BUKAN dua kondisi yang sama, walaupun `$adaSuhu` bernilai `false` di
        // dua-duanya.
        //
        // Yang pertama sah: sesi tekanan-saja itu skenario nyata, dan blok
        // suhunya di-null-in `AutoclaveCalculator::hitung()`. Yang kedua berarti
        // teknisi bermaksud mengukur suhu dan hasilnya raib — dan sebelum ini
        // sesi seperti itu lolos tanpa peringatan APA PUN selama blok tekanannya
        // berisi data valid, karena penjagaannya `! $adaSuhu && ! $adaTekanan`.
        //
        // Sekarang jalur masuknya sudah ditutup (`pastikanAdaBacaanSuhu()` +
        // penjagaan kalkulator), jadi ini menjaga BARIS LAMA yang terlanjur
        // tersimpan sebelum perbaikan itu — dan jalur mana pun yang suatu hari
        // menulis `hasil_autoclave` tanpa lewat keduanya.
        $suhuKosongPadahalAda = is_array($hasil)
            && array_key_exists('suhu', $hasil)
            && is_array($hasil['suhu'])
            && ! $adaSuhu;

        // Set point tekanan di luar jangkauan tabel kalibrator: koreksi & U95
        // standarnya DIPINJAM dari baris terdekat. Ditandai kalkulator, dan
        // wajib kelihatan sebelum sertifikat disetujui — siklus 121 °C berjalan
        // di ~1,12 bar sementara tabelnya mulai 1,5 bar, jadi ini bukan kasus
        // langka melainkan kemungkinan mayoritas sesi tekanan.
        $ekstrapolasi = $hasil['tekanan']['ekstrapolasi_tekanan'] ?? null;

        if (is_array($ekstrapolasi)) {
            // INFO, bukan PERINGATAN, dan itu keputusan sadar: siklus 121 °C
            // SELALU berjalan di bawah batas tabel, jadi peringatan di sini
            // bakal menyala di hampir setiap sesi tekanan — dan peringatan yang
            // selalu menyala melatih admin menekan "setujui tetap" tanpa
            // membaca, persis pola yang sudah menggigit repo ini. Yang salah
            // bukan datanya melainkan jangkauan tabel kalibratornya; itu
            // pekerjaan lab, dan jejaknya wajib ada di tiap sesi sampai selesai.
            $temuan[] = $this->temuan(
                self::INFO,
                'autoclave_tekanan_ekstrapolasi',
                sprintf(
                    'Set point tekanan %s bar di luar tabel kalibrator (%s–%s bar), jadi koreksi & U95 '
                    .'standarnya dipinjam dari baris %s bar — bukan diukur di titik itu. Angkanya tetap '
                    .'dicetak, tapi ketertelusurannya cuma sekuat pinjaman itu. Minta lab memperluas '
                    .'tabel kalibrator tekanan sampai titik yang benar-benar dipakai.',
                    rtrim(rtrim(number_format((float) ($ekstrapolasi['set_bar'] ?? 0.0), 3, ',', ''), '0'), ','),
                    rtrim(rtrim(number_format((float) ($ekstrapolasi['tabel_min_bar'] ?? 0.0), 3, ',', ''), '0'), ','),
                    rtrim(rtrim(number_format((float) ($ekstrapolasi['tabel_maks_bar'] ?? 0.0), 3, ',', ''), '0'), ','),
                    rtrim(rtrim(number_format((float) ($ekstrapolasi['index_bar'] ?? 0.0), 3, ',', ''), '0'), ','),
                ),
            );
        }

        if ($suhuKosongPadahalAda) {
            $temuan[] = $this->temuan(
                self::ERROR,
                'autoclave_suhu_kosong',
                'Blok suhu sesi ini ada tapi nol sensor — Kestabilan, Keseragaman & Variasi '
                    .'kecatat 0 padahal nggak ada yang diukur. Ukur ulang suhunya, atau buang '
                    .'blok suhunya kalau sesi ini emang cuma tekanan.',
            );
        }

        if (! $adaSuhu && ! $adaTekanan) {
            $temuan[] = $this->temuan(
                self::ERROR,
                'autoclave_kosong',
                'Sesi Autoklaf ini nggak punya hasil suhu maupun tekanan — nggak ada yang bisa disertifikasi.',
            );
        }

        if ($adaTekanan) {
            $temuan = [...$temuan, ...$this->periksaKoreksiTekananMustahil($hasil['tekanan'])];
        }

        return $temuan;
    }

    /**
     * Koreksi tekanan yang kejauhan dari set point — hampir selalu salah satuan.
     *
     * Baris `Pembacaan Standar` itu hasil unduh Pressure Disk Logger dan
     * SELALU dalam Bar (lihat `AutoclaveProfile::tabelPindai`), sementara
     * `uut_setting` & `resolusi_alat` ngikut satuan display alatnya (Bar/MPa/
     * kPa/...). Jadi lembar yang set point-nya 0,11 MPa harus dipasangin
     * pembacaan standar 1,12 Bar — bukan 0,112.
     *
     * Salah ngisi di situ NGGAK bikin error apa pun: hitungannya jalan mulus,
     * cuma hasilnya lewat. Diuji 20 Agu 2026 — 0,112 diketik di baris Bar
     * bikin koreksi keluar −0,0988 MPa padahal semestinya +0,002 MPa (meleset
     * 50 kali), validasinya nol temuan, dan sertifikatnya terbit.
     *
     * Ambangnya 25 % dari set point: salah satuan MPa↔Bar ngasih ~90 %, jadi
     * ketangkep telak, sementara autoklaf yang beneran ngaco pun jarang
     * meleset seperempat set point-nya (0,275 Bar di 1,1 Bar ≈ 4 psi).
     * PERINGATAN, bukan error — kalau alatnya emang serusak itu, admin tinggal
     * lanjut pakai `abaikan_peringatan`.
     *
     * @param  array<string, mixed>  $tekanan
     * @return list<array<string, mixed>>
     */
    private function periksaKoreksiTekananMustahil(array $tekanan): array
    {
        $setPointBar = (float) ($tekanan['uut_setting_bar'] ?? 0.0);
        $koreksiBar = (float) ($tekanan['koreksi_bar'] ?? 0.0);

        if ($setPointBar <= 0.0 || abs($koreksiBar) <= abs($setPointBar) * 0.25) {
            return [];
        }

        $satuan = (string) ($tekanan['satuan'] ?? 'Bar');

        return [$this->temuan(
            self::PERINGATAN,
            'koreksi_tekanan_mustahil',
            sprintf(
                'Koreksi tekanan %s Bar itu %d%% dari set point %s Bar — kejauhan buat autoklaf yang jalan. '
                .'Paling sering sebabnya baris "Pembacaan Standar" keisi dalam %s, padahal baris itu selalu Bar '
                .'(hasil unduh Pressure Disk Logger). Cocokin dulu ke lembar kerjanya sebelum sertifikatnya terbit.',
                rtrim(rtrim(number_format($koreksiBar, 4, ',', '.'), '0'), ','),
                (int) round(abs($koreksiBar) / abs($setPointBar) * 100),
                rtrim(rtrim(number_format($setPointBar, 4, ',', '.'), '0'), ','),
                $satuan,
            ),
            [
                'koreksi_bar' => $koreksiBar,
                'uut_setting_bar' => $setPointBar,
                'satuan_display' => $satuan,
            ],
        )];
    }

    private function periksaKondisiLingkunganMustahil(CalibrationSession $sesi): array
    {
        $temuan = [];

        foreach (['awal' => $sesi->kelembaban_awal, 'akhir' => $sesi->kelembaban_akhir] as $kapan => $nilai) {
            if ($nilai === null) {
                continue;
            }

            $nilai = (float) $nilai;

            if ($nilai >= self::KELEMBABAN_MIN && $nilai <= self::KELEMBABAN_MAKS) {
                continue;
            }

            $temuan[] = $this->temuan(
                self::ERROR,
                'kelembaban_mustahil',
                "Kelembaban {$kapan} kecatat {$nilai} %RH — di luar rentang wajar ruang lab ("
                .self::KELEMBABAN_MIN.'–'.self::KELEMBABAN_MAKS.' %RH). '
                .'Ralat angkanya di lembar kerja; kalau pembacaannya emang segitu, '
                .'thermohygro-nya yang mesti dicek.',
                ['kolom' => "kelembaban_{$kapan}", 'nilai' => $nilai],
            );
        }

        // Dicek terpisah dari batas di atas: dua angka yang sama-sama masuk
        // rentang masih bisa mustahil kalau jaraknya kejauhan (30 → 80).
        // Δ ini yang langsung masuk U95%, jadi dampaknya paling kelihatan.
        if ($sesi->kelembaban_awal !== null && $sesi->kelembaban_akhir !== null) {
            $delta = abs((float) $sesi->kelembaban_akhir - (float) $sesi->kelembaban_awal);

            if ($delta > self::DELTA_KELEMBABAN_WAJAR) {
                $temuan[] = $this->temuan(
                    self::PERINGATAN,
                    'delta_kelembaban_ekstrem',
                    "Kelembaban bergeser {$delta} %RH selama sesi ini — angka segitu langsung "
                    .'kebawa ke U95% kondisi lingkungan. Pastikan dua-duanya kecatat bener.',
                    [
                        'kolom' => 'kelembaban_akhir',
                        'awal' => (float) $sesi->kelembaban_awal,
                        'akhir' => (float) $sesi->kelembaban_akhir,
                        'delta' => $delta,
                    ],
                );
            }
        }

        return $temuan;
    }

    private function diLuarRentang(float $nilai, Equipment $alat): bool
    {
        return self::diLuarRentangAlat($nilai, $alat);
    }

    /**
     * Aturan rentang yang SAMA untuk pemeriksa pembacaan dan untuk nominal
     * titik sesi (`TitikUkurSesi`) — satu definisi, supaya titik yang diterima
     * waktu disimpan tidak berubah jadi "di luar rentang" waktu disetujui.
     */
    public static function diLuarRentangAlat(float $nilai, Equipment $alat): bool
    {
        if ($alat->range_min === null || $alat->range_max === null) {
            return false;
        }

        $pita = $alat->toleransi === null ? 0.0 : abs((float) $alat->toleransi);

        return $nilai < (float) $alat->range_min - $pita
            || $nilai > (float) $alat->range_max + $pita;
    }

    /**
     * `1.86` kelipatan `0.01`? Dihitung lewat pembulatan, bukan `fmod` — `fmod`
     * di floating point balikin sisa 0,00999999… buat angka yang jelas-jelas
     * pas, jadi tiap pembacaan bakal ke-flag.
     *
     * Toleransinya diikat ke besar angkanya (bukan epsilon tetap) supaya
     * pembacaan 1.001 NTU nggak kena cuma gara-gara galat representasi double.
     */
    private function kelipatanDari(float $nilai, float $resolusi): bool
    {
        $kelipatan = round($nilai / $resolusi);
        $selisih = abs($nilai - $kelipatan * $resolusi);

        return $selisih <= max(1e-9, 1e-6 * abs($nilai));
    }

    /**
     * Hitung ulang tiap titik dari pembacaan mentah, terus adu sama yang
     * tersimpan.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaTiapTitik(CalibrationSession $sesi): array
    {
        $temuan = [];
        $alat = $sesi->equipment;

        // Titik dikumpulin dulu, hitung ulangnya belakangan — lihat
        // [bandingkanHitungUlang].
        $siapHitung = [];

        // Cuma pembacaan SESUDAH adjustment yang masuk hitungan — as-found itu
        // dokumentasi kondisi awal alat, bukan dasar sertifikat.
        $pembacaanPerTitik = $sesi->rawMeasurements
            ->where('tahap', 'sesudah_adjustment')
            ->groupBy('titik_ke');

        // Suhu ruang MENTAH (awal+akhir)/2, sama persis kayak yang dipakai waktu
        // sesi ini pertama dihitung di `CalibrationController::susunPengukuran()`.
        // Wajib dikirim ke `hitungTitik()` di bawah: tanpa ini budget
        // Refractometer jatuh ke jalur CMC waktu hitung ulang, dan tiap
        // sertifikat refractometer ke-flag `ketidakpastian_beda` padahal angka
        // tersimpannya benar.
        $suhuRuangTerisi = array_values(array_filter(
            [$sesi->suhu_awal, $sesi->suhu_akhir],
            fn ($s): bool => $s !== null,
        ));
        $suhuRuang = $suhuRuangTerisi === []
            ? null
            : array_sum(array_map('floatval', $suhuRuangTerisi)) / count($suhuRuangTerisi);

        foreach ($sesi->uncertaintyCalculations->sortBy('titik_ke') as $titik) {
            /** @var UncertaintyCalculation $titik */
            $ke = (int) $titik->titik_ke;

            // Correction wajib = kebalikan error, apa pun yang kejadian di
            // hitungan ketidakpastian. Ini rumus mati, nggak ada toleransinya.
            if (! $this->samaDengan((float) $titik->koreksi, -(float) $titik->error)) {
                $temuan[] = $this->temuan(
                    self::ERROR,
                    'koreksi_tidak_konsisten',
                    "Titik ke-{$ke}: Correction ({$titik->koreksi}) nggak sama dengan kebalikan error ({$titik->error}).",
                    ['titik_ke' => $ke],
                );
            }

            $pembacaan = $pembacaanPerTitik->get($ke);

            if ($pembacaan === null || $pembacaan->isEmpty()) {
                $temuan[] = $this->temuan(
                    self::PERINGATAN,
                    'pembacaan_mentah_hilang',
                    "Titik ke-{$ke}: pembacaan mentahnya nggak ada, jadi angkanya nggak bisa dihitung ulang.",
                    ['titik_ke' => $ke],
                );

                continue;
            }

            if ($alat === null) {
                continue;
            }

            $standar = $titik->standard ?? $sesi->standard;

            // Anak Timbangan tidak punya standar acuan PER TITIK: neraca dan
            // keping standarnya datang dari centang "Standard yang Digunakan"
            // dan blok sesi, bukan `standard_id`. Menuntutnya di sini membuat
            // SETIAP sesi AT dari HP memunculkan satu peringatan per keping DAN
            // melewati hitung ulang sama sekali — sesi produksi KAL/2026/10/0003
            // (7 Okt 2026) pulang dengan dua belas peringatan palsu.
            //
            // Volumetric Glassware sama: rumusnya tidak membaca `Standard` per
            // titik sama sekali — neraca & termometer datang dari blok sesi dan
            // tabel standar metode. Lembarnya juga tidak punya kotak
            // `standard_id`, jadi tiap sesi dari HP dulu memunculkan
            // `standar_titik_hilang` dan hitung ulangnya DILEWATI (simulasi 7
            // workbook Rev.7, 8 Okt 2026: 7 dari 7). Masa berlaku standarnya
            // diperiksa di `periksaKelengkapanHitung()`.
            $profilAlat = $this->profil->untukAlat($alat);
            $tanpaStandarTitik = $profilAlat->butuhBlokAnakTimbangan() || $profilAlat->butuhBlokVolumetric();

            if (! $standar instanceof Standard && ! $tanpaStandarTitik) {
                $temuan[] = $this->temuan(
                    self::PERINGATAN,
                    'standar_titik_hilang',
                    "Titik ke-{$ke}: standar acuannya nggak ketemu, hitung ulang dilewati.",
                    ['titik_ke' => $ke],
                );

                continue;
            }

            if ($standar instanceof Standard) {
                $temuan = [...$temuan, ...$this->periksaKoreksiSuhu(
                    $ke,
                    $standar,
                    $pembacaan,
                    $this->profil->untukAlat($alat)->standarBerkurvaSuhu(),
                )];
            }

            $siapHitung[] = [
                'titik_ke' => $ke,
                // Setpoint MENTAH dari baris pembacaan, bukan `titik_ukur` hasil
                // hitung.
                //
                // Buat sebagian besar alat keduanya sama, tapi tidak semuanya:
                // TITS & Enclosure menyimpan `uncertainty_calculations.titik_ukur`
                // sebagai kolom `Standard Reading` sertifikat — setpoint yang
                // SUDAH ditambah koreksi kalibrator. Dipakai balik sebagai
                // setpoint, koreksinya keterapan DUA KALI dan hitung ulang selalu
                // meleset sebesar FC, lalu dilaporkan sebagai "data berubah
                // sesudah submit" padahal tidak ada yang berubah.
                //
                // Yang mereproduksi hitungan aslinya angka yang dulu diketik
                // teknisi — dan itu yang tersimpan di `raw_measurements`.
                'titik_ukur' => (float) ($pembacaan->first()?->titik_ukur ?? $titik->titik_ukur),
                'pembacaan' => $pembacaan->sortBy('pembacaan_ke')
                    ->map(fn (RawMeasurement $m): float => (float) $m->pembacaan)
                    ->values()
                    ->all(),
                'standard' => $standar,
                // Suhu larutan yang kecatat di pembacaan, biar hitung ulang di
                // sini nurunin nilai acuan dengan cara yang SAMA kayak waktu
                // disimpen. Kalau nggak dikirim, pemeriksaan ini nerima
                // `titik_ukur` tersimpan apa adanya — dan `titik_ukur` yang
                // nggak cocok kurva suhu buffernya nggak akan pernah ketangkep.
                'suhu_larutan' => $this->suhuLarutanRataRata($pembacaan),
                // Dibaca balik dari baris pembacaan & `spesifikasi_alat` sesi,
                // bukan dikarang: hitung ulang harus dapat batas keberterimaan
                // yang SAMA kayak waktu sesi ini disimpen. Tanpa ini tiap sesi
                // Viscometer ke-flag beda vonis padahal angkanya benar — persis
                // lubang yang dulu bikin semua sertifikat Refractometer
                // ke-flag `ketidakpastian_beda`.
                'konteks' => [
                    'spindle' => $pembacaan->first()?->spindle,
                    'rpm' => $pembacaan->first()?->rpm,
                    'tk' => $sesi->spesifikasi_alat['model_visco'] ?? null,
                    // Δ kondisi lingkungan, dibaca balik dari kolom awal/akhir
                    // sesi — alasannya sama kayak `spindle`/`rpm` di atas:
                    // hitung ulang harus dapat komponen budget yang SAMA kayak
                    // waktu sesi ini disimpen. Tanpa ini tiap sesi Gas Detector
                    // ke-flag `ketidakpastian_beda` padahal angkanya benar.
                    'delta_suhu' => $this->deltaKondisi($sesi->suhu_awal, $sesi->suhu_akhir),
                    'delta_tekanan' => $this->deltaKondisi($sesi->tekanan_awal, $sesi->tekanan_akhir),
                    // Mode & tipe sensor TITS, dibaca balik dari kolom sesi —
                    // alasannya sama: hitung ulang harus dapat ARAH koreksi &
                    // tabel kalibrator yang SAMA kayak waktu sesi ini disimpan.
                    // Tanpa ini tiap sesi TITS ke-flag `ketidakpastian_beda`
                    // padahal angkanya benar.
                    'mode_tits' => $sesi->mode_kalibrasi,
                    'tipe_sensor' => $sesi->tipe_sensor,
                    // Grid enclosure, disusun ulang dari baris mentah yang
                    // tersimpan (`sensor_ke`/`peran_sensor`/`channel`). Alasannya
                    // sama seperti di atas — bedanya di sini pembacaannya BUKAN
                    // satu deret datar, jadi tanpa rekonstruksi ini profil
                    // enclosure nggak punya bahan apa pun buat menghitung ulang.
                    // Kosong buat sepuluh alat lain, dan profilnya nggak
                    // pernah menengoknya.
                    ...GridSensorMentah::dari($pembacaan),
                    // Pasangan standar/UUT ketiga alat suhu, disusun ulang dari
                    // `peran_sensor`/`sensor_ke`/`satuan`. Alasannya sama
                    // seperti grid enclosure di atas — bedanya ini sudah
                    // TERBUKTI menggigit: tanpa kunci-kunci ini setiap titik
                    // Thermocouple, Termometer Gelas, dan Thermohygro pulang
                    // sebagai `hitung_ulang_gagal`, padahal datanya lengkap di
                    // database. Kosong buat lima belas alat lain.
                    ...PasanganStandarUutMentah::dari($pembacaan),
                    // Empat pembacaan + slot nominal satu titik akurasi
                    // Timbangan, disusun ulang dari `peran_sensor`/`sensor_ke`.
                    // Alasannya sama seperti dua baris di atas — dan ini
                    // kejadian KETUJUH dengan pola yang sama, jadi ditulis
                    // bareng profilnya alih-alih ditemukan belakangan lewat
                    // `hitung_ulang_gagal` di tiap titik. Kosong buat dua puluh
                    // alat lain.
                    ...TimbanganMentah::dari($pembacaan),
                    // Dua deret waktu satu titik Timer/Stopwatch, disusun ulang
                    // dari `peran_sensor`/`sensor_ke`. Alasannya sama seperti
                    // tiga baris di atas — dan ini kejadian KEDELAPAN dengan
                    // pola yang sama. Kosong buat dua puluh tiga alat lain.
                    ...WaktuMentah::dari($pembacaan),
                    // Tumpukan balok ukur + deret pembacaan satu titik
                    // Micrometer, disusun ulang dari `peran_sensor`/`sensor_ke`.
                    // Alasannya sama seperti empat baris di atas — dan ini
                    // kejadian KESEMBILAN dengan pola yang sama. Kosong buat dua
                    // puluh empat alat lain.
                    ...MicrometerMentah::dari($pembacaan),
                    // Slot nominal Caliper Checker + deret pembacaan satu titik
                    // Height Gauge, disusun ulang dari `peran_sensor`/`sensor_ke`.
                    // Alasannya sama seperti lima baris di atas — dan ini
                    // kejadian KESEPULUH dengan pola yang sama. Kosong buat dua
                    // puluh lima alat lain.
                    ...HeightGaugeMentah::dari($pembacaan),
                    // Deret UUT + deret standar + suhu air + densitas satu
                    // titik Flowmeter, disusun ulang dari
                    // `peran_sensor`/`pembacaan_ke`/`sensor_ke`. Alasannya sama
                    // seperti enam baris di atas — dan ini kejadian KESEBELAS
                    // dengan pola yang sama. Kosong buat dua puluh enam alat
                    // lain.
                    //
                    // Satu hal yang BEDA dari sepuluh sebelumnya: deret UUT-nya
                    // bersarang pada mode `flowrate` (`pembacaan_ke` = ulangan,
                    // `sensor_ke` = durasi). Diratakan, simpangan bakunya
                    // berubah dari sebaran antar-DURASI jadi sebaran
                    // antar-ULANGAN, dan komponen ke-9 keluar jauh lebih besar
                    // tanpa satu pun error.
                    ...FlowmeterMentah::dari($pembacaan),
                    // Empat penimbangan ABBA satu keping Anak Timbangan,
                    // disusun ulang dari `peran_sensor`/`pembacaan_ke`.
                    // Alasannya sama seperti tujuh baris di atas — dan ini
                    // kejadian KEDUA BELAS dengan pola yang sama. Kosong buat
                    // dua puluh tujuh alat lain.
                    //
                    // Satu hal yang BEDA dari sebelas sebelumnya: keempat
                    // perannya punya TANDA yang berbeda di `de = (T1 − S1 − S2
                    // + T2)/2`. Diratakan jadi satu deret, urutan baris dari
                    // database yang menentukan mana S mana T — dan sesi yang
                    // barisnya kebetulan pulang terbalik menghasilkan koreksi
                    // keping yang BERLAWANAN ARAH, tanpa satu pun error.
                    ...AnakTimbanganMentah::dari($pembacaan),
                    // Tumpukan balok ukur + penunjukan UP/DOWN satu titik Dial
                    // Indicator — kejadian KETIGA BELAS dengan pola yang sama.
                    ...DialIndicatorMentah::dari($pembacaan),
                    // Opening Sieve Mesh & tiga tabel Jangka Sorong — kejadian
                    // ke-14 & ke-15. `titik_ke` Jangka Sorong dipisah per tabel
                    // (1.., 101.., 201..), jadi satu kelompok tidak memuat dua tabel.
                    ...SieveMentah::dari($pembacaan),
                    ...JangkaSorongMentah::dari($pembacaan),
                    // Deret massa + deret suhu air satu titik Hydrometer —
                    // kejadian ke-16 dengan pola yang sama, dan yang paling
                    // mahal kalau lolos: di alat ini TIDAK ADA satu pun angka
                    // di sertifikat yang pernah diketik manusia, jadi densitas
                    // yang salah tidak punya pembanding sekilas di lembar
                    // kertas. Kosong buat tiga puluh dua alat lain.
                    ...HydrometerMentah::dari($pembacaan),
                    // Tiga deret satu titik Volumetric Glassware (berat kosong,
                    // berat isi, suhu air) — kejadian ke-17. Sama mahalnya
                    // dengan Hydrometer: V20 yang terbit tidak pernah diketik
                    // siapa pun. Kosong buat alat lain.
                    ...VolumetricGlasswareMentah::dari($pembacaan),
                    // Dua belas bacaan satu titik Gaya (empat posisi x tiga
                    // replikat) — kejadian ke-18. Disambung DI SINI dan di
                    // `HitungUlangSesi`; alat baru yang cuma tersambung ke salah
                    // satunya lolos tanpa error, dan itu sudah menggigit tujuh
                    // kali. Kosong buat alat lain.
                    ...GayaMentah::dari($pembacaan),
                    // Deret UP & DOWN satu titik Tekanan — kejadian ke-19, dan
                    // disambung DI SINI dan di `HitungUlangSesi` sekaligus.
                    // Kuncinya sendiri (`tekanan_up`/`tekanan_down`), bukan
                    // `bacaan` milik Gaya: dua jalur yang berbagi kunci di
                    // spread yang sama saling menimpa tanpa error.
                    ...TekananMentah::dari($pembacaan),
                    // Sebelas massa kumulatif + dua suhu air satu titik Piston
                    // Volume — kejadian ke-20, disambung di sini DAN di
                    // `HitungUlangSesi`.
                    ...PistonVolumeMentah::dari($pembacaan),
                    // Tiga kolom SESI (bukan per titik) yang ikut nentuin
                    // budget: dryblock/oilbath yang dicentang, cara pencelupan,
                    // dan pembacaan uji titik es. Dibaca balik dari sesinya,
                    // bukan dikarang — hitung ulang harus dapat komponen yang
                    // SAMA kayak waktu sesi ini disimpan.
                    'alat_bantu' => $sesi->alat_bantu,
                    'tipe_pencelupan' => $sesi->tipe_pencelupan,
                    'titik_es' => $sesi->titik_es ?? [],
                    // Lembar TIDS menaruh dryblock-nya di sini, bukan di kolom
                    // `alat_bantu`. Ketinggalan = pemeriksa hitung ulang bilang
                    // sesi TIDS yang benar itu salah.
                    'spesifikasi_alat' => $sesi->spesifikasi_alat ?? [],
                    // Titik nol umur drift standar Micrometer. Dibaca balik
                    // dari sesinya, bukan `now()`: master memakai `NOW()` dan
                    // karena itu U95 sesi yang sama tidak pernah terulang —
                    // keempat workbook-nya disimpan selang dua menit dan umur
                    // driftnya beda. Diabaikan profil lain.
                    'tanggal_kalibrasi' => $sesi->tanggal_kalibrasi,
                    // Rata-rata suhu ruangan MENTAH. Micrometer menurunkan suhu
                    // balok ukur & suhu UUT dari sini alih-alih memintanya
                    // terpisah — di keempat workbook masternya ketiganya memang
                    // angka yang sama. Diabaikan profil lain.
                    'suhu_ruang_rata' => MicrometerMentah::rataSuhuRuang($sesi->suhu_awal, $sesi->suhu_akhir),
                    // Kondisi lingkungan MENTAH, empat ujungnya terpisah.
                    // Hydrometer butuh keenamnya: densitas udara lahir dari
                    // suhu + kelembaban + TEKANAN, dan komponen `Air
                    // Temperature` budget-nya memakai |akhir − awal| suhu
                    // ruangan — dua-duanya tidak bisa diturunkan dari
                    // `suhu_ruang_rata` yang cuma membawa rata-ratanya.
                    // Diabaikan profil lain.
                    'suhu_awal' => $sesi->suhu_awal,
                    'suhu_akhir' => $sesi->suhu_akhir,
                    'kelembaban_awal' => $sesi->kelembaban_awal,
                    'kelembaban_akhir' => $sesi->kelembaban_akhir,
                    'tekanan_awal' => $sesi->tekanan_awal,
                    'tekanan_akhir' => $sesi->tekanan_akhir,
                ],
                'tersimpan' => $titik,
            ];
        }

        if ($alat !== null && $siapHitung !== []) {
            $temuan = [...$temuan, ...$this->bandingkanHitungUlang($siapHitung, $alat, $suhuRuang)];
        }

        return $temuan;
    }

    /**
     * Dua setengah pasang yang bikin nilai acuan diam-diam salah.
     *
     * Nilai acuan yang bener itu nilai larutan PADA SUHU PENGUKURAN, diturunin
     * dari kurva di sertifikat standarnya. Itu butuh DUA bahan: kurvanya ada di
     * master standar, dan suhu larutannya dicatat teknisi. Kalau salah satu
     * hilang, `GumCalculator` balik ke nilai nominal — dan itu **sengaja**,
     * karena teknisi di lapangan nggak boleh keblokir gara-gara satu kolom.
     *
     * Masalahnya, sampai sekarang nggak ada satu pun yang ngasih tau. Sertifikat
     * tetap terbit rapi, angkanya masuk akal, nol error di mana pun — padahal
     * kolom Correction meleset sebesar koreksi suhu yang nggak pernah kepakai.
     * Di titik pH 10 itu 0,065 pH pada alat bertoleransi 0,2: sepertiga
     * anggaran toleransi, cukup buat mbalik keputusan PASS/FAIL.
     *
     * Jadi dua-duanya PERINGATAN, bukan error: yang berubah cuma kegagalannya
     * jadi kelihatan sebelum admin menyetujui, bukan sesudah pelanggan nanya.
     *
     * ## Kenapa nggak nyalain peringatan buat semua standar tanpa kurva
     *
     * Standar panjang, massa, dan tekanan emang nggak punya kurva suhu dan
     * nggak butuh — nyalain peringatan buat mereka bikin tiap sesi non-pH
     * kebanjiran temuan yang nggak ada tindak lanjutnya, dan temuan yang selalu
     * muncul itu berhenti dibaca orang.
     *
     * Yang dipakai: **suhu larutan yang KECATAT** sebagai tanda bahwa suhu
     * memang relevan buat pengukuran ini. Teknisi yang repot nyatat suhu tiap
     * pembacaan lagi ngerjain alat yang suhunya ngaruh — dan kalau standarnya
     * ternyata nggak punya kurva, angka yang dia catat itu kebuang percuma.
     *
     * TAPI tanda itu nggak cukup sendirian. Turbidimeter & chlorine juga nyatet
     * suhu larutan — bukan buat ngoreksi nilai acuan, tapi karena suhunya masuk
     * budget ketidakpastian. Standarnya emang dibaca nominal, `koefisien_suhu`
     * NULL-nya disengaja. Tanpa saringan kedua, tiap sertifikat dua alat itu
     * ke-flag `valid: false` gara-gara perilaku yang justru diharapkan — persis
     * yang kejadian di sesi 7 & 11–13. Makanya profil alatnya ikut ditanya lewat
     * [$standarBerkurvaSuhu]; peringatan ini cuma buat standar yang MESTINYA
     * berkurva tapi datanya belum diisi.
     *
     * @param  Collection<int, RawMeasurement>  $pembacaan
     * @param  bool  $standarBerkurvaSuhu  dari `CalibrationProfile::standarBerkurvaSuhu()`
     * @return list<array<string, mixed>>
     */
    private function periksaKoreksiSuhu(
        int $ke,
        Standard $standar,
        $pembacaan,
        bool $standarBerkurvaSuhu = true,
    ): array {
        $suhu = $this->suhuLarutanRataRata($pembacaan);
        $punyaKurva = $standar->nilaiPadaSuhu(25.0) !== null;

        // Jenis alat yang standarnya emang nggak berkurva: NULL itu jawaban yang
        // benar, nggak ada yang perlu dilaporin.
        if (! $standarBerkurvaSuhu && ! $punyaKurva) {
            return [];
        }

        if ($punyaKurva && $suhu === null) {
            return [$this->temuan(
                self::PERINGATAN,
                'suhu_larutan_tidak_dicatat',
                "Titik ke-{$ke}: standar acuannya ({$standar->nama}) punya kurva suhu, tapi suhu "
                .'larutannya nggak dicatat. Nilai acuan kepaksa pakai angka nominal, jadi Correction '
                .'bisa meleset sebesar koreksi suhunya.',
                ['titik_ke' => $ke, 'standard_id' => $standar->id],
            )];
        }

        if (! $punyaKurva && $suhu !== null) {
            return [$this->temuan(
                self::PERINGATAN,
                'standar_tanpa_kurva_suhu',
                "Titik ke-{$ke}: suhu larutan kecatat ({$suhu} °C), tapi standar acuannya "
                ."({$standar->nama}) belum punya kurva suhu di master. Angka suhunya nggak kepakai "
                .'dan nilai acuan tetap pakai nominal.',
                ['titik_ke' => $ke, 'standard_id' => $standar->id, 'suhu' => $suhu],
            )];
        }

        return [];
    }

    /**
     * Suhu larutan rata-rata dari pembacaan yang beneran ikut dihitung.
     *
     * Null kalau nggak ada satu pun yang kecatat — bukan 0, karena 0 °C itu suhu
     * yang sah dan bakal bikin nilai buffer diturunin dari ujung kurva yang
     * salah, bukan dilewati.
     *
     * @param  Collection<int, RawMeasurement>  $pembacaan
     */
    private function suhuLarutanRataRata($pembacaan): ?float
    {
        $suhu = $pembacaan
            ->map(fn (RawMeasurement $m): ?float => $m->suhu === null ? null : (float) $m->suhu)
            ->filter(fn (?float $s): bool => $s !== null)
            ->values();

        return $suhu->isEmpty() ? null : (float) $suhu->avg();
    }

    /**
     * Pergeseran satu parameter kondisi lingkungan: |akhir − awal|. Kembar
     * `CalibrationController::deltaKondisi()` — dua jalur yang mesti dapat
     * komponen budget Gas Detector yang sama.
     */
    private function deltaKondisi(?float $awal, ?float $akhir): ?float
    {
        if ($awal === null || $akhir === null) {
            return null;
        }

        return abs($akhir - $awal);
    }

    /**
     * Hitung ulang SEMUA titik sekaligus, baru diadu satu-satu.
     *
     * Sekaligus, bukan satu per satu, karena ada alat yang ketidakpastiannya
     * lahir per KELOMPOK titik. `GumCalculator::hitungTitik()` cuma lihat satu
     * titik, jadi buat alat begitu dia mustahil ngasilin angka yang sama kayak
     * waktu sesinya disimpen — dan bedanya kecetak sebagai peringatan di tiap
     * approve.
     *
     * Kejadian nyatanya Spectrophotometer (sesi `KAL/2026/08/0050`, 14 Agt 2026):
     * SEMBILAN titik, DELAPAN ke-flag `hitung_ulang_beda` — titik 1 "tersimpan
     * 0,432557, hitung ulang 0,100167" — padahal angka tersimpannya persis sama
     * kayak master. Yang beda cuma jalannya: `CalibrationController` nyimpen
     * lewat `CalibrationProfile::hitungPerGrup()` (budget per kelompok filter,
     * dari STDEV terbesar kelompok itu), validator ngitung ulang per titik. Jadi
     * tiap sesi Spectrophotometer cuma bisa disetujui dengan
     * `abaikan_peringatan: true` — dan begitu tombol "SETUJUI TETAP" jadi
     * kebiasaan, peringatan yang beneran penting ikut ketelan.
     *
     * Makanya di sini jalurnya disamain dengan jalur simpan: tanya profilnya
     * dulu. Profil yang nggak butuh balikin `null` dan pemeriksaan ini jatuh ke
     * jalur per-titik, persis kayak sebelumnya.
     *
     * @param  list<array{titik_ke: int, titik_ukur: float, pembacaan: list<float>, standard: Standard, suhu_larutan: float|null, konteks: array<string, mixed>, tersimpan: UncertaintyCalculation}>  $siapHitung
     * @return list<array<string, mixed>>
     */
    private function bandingkanHitungUlang(array $siapHitung, Equipment $alat, ?float $suhuRuang): array
    {
        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup(
            array_map(
                static fn (array $t): array => [
                    'titik_ke' => $t['titik_ke'],
                    'titik_ukur' => $t['titik_ukur'],
                    'pembacaan' => $t['pembacaan'],
                    'standard' => $t['standard'],
                    'suhu_larutan' => $t['suhu_larutan'],
                    // `konteks` WAJIB ikut. Profil ber-budget-kelompok baca mode
                    // & tipe sensor dari sini; tanpa itu `hitungPerGrup()`
                    // menolak menghitung dan SETIAP titik pulang sebagai "nggak
                    // bisa dihitung ulang".
                    //
                    // Efeknya bukan satu peringatan yang kelewat, tapi kebalikan
                    // dari maksud pemeriksaan ini: tiap sesi TITS & Enclosure
                    // selalu memunculkan `hitung_ulang_gagal` di semua titik,
                    // jadi admin belajar menekan "setujui tetap" secara refleks —
                    // pola yang persis bikin dua sertifikat salah lolos di
                    // insiden yang didokumentasikan di kelas ini. Perbandingan
                    // yang selalu gagal nggak bisa lagi membedakan data yang
                    // beneran berubah dari derau.
                    'konteks' => $t['konteks'] ?? [],
                ],
                $siapHitung,
            ),
            $alat,
        );

        $temuan = [];

        if ($perGrup === null) {
            foreach ($siapHitung as $t) {
                $temuan = [...$temuan, ...$this->bandingkanTitik(
                    $t['titik_ke'],
                    $t['tersimpan'],
                    $this->gum->hitungTitik(
                        $t['titik_ke'],
                        $t['titik_ukur'],
                        $t['pembacaan'],
                        $alat,
                        $t['standard'],
                        $t['suhu_larutan'],
                        $suhuRuang,
                        $t['konteks'] ?? [],
                    ),
                )];
            }

            return $temuan;
        }

        $hitungan = collect($perGrup['hitungan'])->keyBy('titik_ke');
        $alasan = collect($perGrup['belum_dihitung'])->keyBy('titik_ke');

        foreach ($siapHitung as $t) {
            $ke = $t['titik_ke'];
            $ulang = $hitungan->get($ke);

            // Titik yang PUNYA baris hasil hitung tapi sekarang nggak bisa
            // dihitung ulang itu temuan sendiri, bukan sesuatu yang boleh
            // didiemin: berarti masternya berubah sesudah sesi disimpen.
            if ($ulang === null) {
                $temuan[] = $this->temuan(
                    self::PERINGATAN,
                    'hitung_ulang_gagal',
                    "Titik ke-{$ke}: angkanya tersimpan, tapi sekarang nggak bisa dihitung ulang. "
                        .($alasan->get($ke)['alasan'] ?? 'Alasannya nggak dilaporin profil alat.'),
                    ['titik_ke' => $ke],
                );

                continue;
            }

            $temuan = [...$temuan, ...$this->bandingkanTitik($ke, $t['tersimpan'], $ulang)];
        }

        return $temuan;
    }

    /**
     * @param  array<string, mixed>  $ulang
     * @return list<array<string, mixed>>
     */
    private function bandingkanTitik(int $ke, UncertaintyCalculation $tersimpan, array $ulang): array
    {
        $temuan = [];

        $dibandingkan = [
            'rata_rata' => 'Unit Under Test',
            'koreksi' => 'Correction',
            'ketidakpastian_diperluas' => 'U95%',
        ];

        foreach ($dibandingkan as $kolom => $label) {
            $lama = (float) $tersimpan->{$kolom};
            $baru = (float) $ulang[$kolom];

            if ($this->samaDengan($lama, $baru)) {
                continue;
            }

            $temuan[] = $this->temuan(
                self::PERINGATAN,
                'hitung_ulang_beda',
                "Titik ke-{$ke}: {$label} tersimpan ".Angka::idRingkas($lama, 6)
                    .', hasil hitung ulang '.Angka::idRingkas($baru, 6)
                    .'. Biasanya karena data alat/standar berubah sesudah sesi disubmit.',
                ['titik_ke' => $ke, 'kolom' => $kolom, 'tersimpan' => $lama, 'hitung_ulang' => $baru],
            );
        }

        if ($tersimpan->keputusan !== $ulang['keputusan']) {
            $temuan[] = $this->temuan(
                self::PERINGATAN,
                'keputusan_titik_beda',
                "Titik ke-{$ke}: keputusan tersimpan {$tersimpan->keputusan}, hitung ulang {$ulang['keputusan']}.",
                ['titik_ke' => $ke],
            );
        }

        return $temuan;
    }

    /**
     * U95 yang MELEDAK jauh di atas CMC — hampir selalu satu angka salah ketik.
     *
     * ## Kenapa ini penjagaan, bukan sekadar peringatan
     *
     * CMC itu ketidakpastian TERBAIK yang diakreditasi lab buat besaran itu.
     * Sesi normal keluar di sekitar CMC — kadang sedikit di atasnya kalau alat
     * pelanggannya nggak stabil, dan itu justru temuan kalibrasi yang berharga.
     *
     * Tapi U95 belasan sampai ratusan kali CMC bukan "alatnya jelek": itu
     * aritmetika yang bener di atas angka yang salah. Kejadian nyata
     * `CAL/2026/08/0043`: satu pembacaan Didynium diketik `783,52` — `738,52`
     * dengan digit 3 & 8 ketuker. Satu digit, dan U95 kelompoknya lompat dari
     * 0,40 nm ke 84,84 nm, 212x CMC-nya. Sertifikatnya tetap terbit, dan angka
     * itu nyampe pelanggan sebagai klaim ketidakpastian resmi.
     *
     * Nggak ada satu pun penjagaan lama yang nangkep:
     *  - `pembacaan_di_luar_rentang` — 783,52 masih di dalam 200–700 nm... eh,
     *    di luar, tapi titik 738,5 sendiri juga di luar, jadi dia kena
     *    pengecualian `dekatTitikStandar`;
     *  - `bukan_kelipatan_resolusi` — 783,52 kelipatan 0,01, lolos;
     *  - vonis PASS/FAIL — alat ini emang nggak divonis.
     *
     * ## Kenapa ERROR, bukan peringatan
     *
     * Peringatan bisa di-"SETUJUI TETAP". Sertifikat terakreditasi yang
     * ngeklaim ketidakpastian 212x kemampuan lab itu dokumen yang salah, dan
     * yang mbetulin harus balik ke lembar kerjanya — bukan mengakui klaim yang
     * nggak bisa dipertanggungjawabkan.
     *
     * Ambangnya longgar sengaja ([FAKTOR_U95_MELEDAK]): yang dicari salah
     * ketik, bukan alat pelanggan yang kurang stabil.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaU95MeledakDariCmc(CalibrationSession $sesi): array
    {
        $temuan = [];

        foreach ($sesi->uncertaintyCalculations->sortBy('titik_ke') as $titik) {
            /** @var UncertaintyCalculation $titik */
            $cmc = $this->cmcTitik($titik);

            if ($cmc === null || $cmc <= 0) {
                continue;
            }

            $u95 = (float) $titik->ketidakpastian_diperluas;

            if ($u95 <= $cmc * self::FAKTOR_U95_MELEDAK) {
                continue;
            }

            $temuan[] = $this->temuan(
                self::ERROR,
                'u95_meledak_dari_cmc',
                sprintf(
                    'Titik ke-%d: U95 %s jauh di atas CMC lab (%s) — %.0fx lipat. '
                    .'Hampir selalu ada satu pembacaan yang salah ketik; cek lembar kerjanya, '
                    .'jangan diterbitkan dengan angka ini.',
                    (int) $titik->titik_ke,
                    Angka::idRingkas($u95, 4),
                    Angka::idRingkas($cmc, 4),
                    $u95 / $cmc,
                ),
                [
                    'titik_ke' => (int) $titik->titik_ke,
                    'u95' => $u95,
                    'cmc' => $cmc,
                ],
            );
        }

        return $temuan;
    }

    /**
     * Sesi ini dikerjakan pakai nama alat yang BELUM punya rentang CMC.
     *
     * ## Kenapa penjagaan ini ada — tolong baca sebelum menghapusnya
     *
     * Teknisi sekarang boleh nambah nama alat sendiri dari lapangan lewat
     * `POST /api/categories/{kode}/kemampuan`, dan nama itu langsung kepakai
     * tanpa nunggu admin. Itu keputusan pemilik proyek dan memang benar:
     * teknisi nggak boleh kejebak nunggu master data buat bisa kerja.
     *
     * Tapi baris baru itu cuma punya NAMA. Nggak ada rentang, nggak ada angka
     * ketidakpastian terbaik. Dan yang nentuin angka ketidakpastian di
     * sertifikat itu pencocokan titik ukur ke baris CMC
     * (`GumCalculator::kemampuanUntukTitik()`). Baris tanpa rentang nggak akan
     * pernah cocok — jadi seluruh titik di sesi ini jatuh ke jalur generik
     * (Type A dari pengulangan + Type B dari sertifikat standar & resolusi),
     * TANPA lantai CMC.
     *
     * Akibatnya satu kalimat: **U yang terbit bisa lebih KECIL daripada yang
     * diakreditasi lab, dan nggak ada satu pun error di mana pun.** Sesi
     * tersimpan normal, PASS/FAIL-nya wajar, sertifikatnya rapi, angkanya
     * malah kelihatan "bagus". Buat lab terakreditasi, sertifikat yang
     * ngeklaim ketidakpastian lebih baik dari ruang lingkupnya itu temuan
     * audit — dan satu-satunya cara nemuinnya kalau nggak ada penjagaan ini
     * adalah ngadu tiap sertifikat ke lampiran LK-285-IDN baris per baris.
     *
     * ## Kenapa PERINGATAN, bukan ERROR, dan bukan juga diam
     *
     * Tiga pilihan, dan dua di antaranya salah:
     *
     *  - **Diam** (perilaku tanpa penjagaan ini) — yang paling berbahaya.
     *    Kesalahan yang nggak ninggalin jejak itu kesalahan yang nggak pernah
     *    diperbaiki.
     *  - **ERROR** (nahan penerbitan) — kelihatan paling aman, tapi artinya
     *    teknisi yang nambah nama alat jam 2 siang di lokasi pelanggan bikin
     *    sertifikatnya mentok sampai ada admin yang ngisi CMC. Itu balik lagi
     *    ke "teknisi kejebak nunggu master data", cuma pindah tempat mentoknya.
     *  - **PERINGATAN** — sesinya jalan terus, tapi admin nggak bisa nyetujuin
     *    tanpa lihat temuannya dulu: `approve` (API maupun panel) nolak selama
     *    `abaikan_peringatan` belum dicentang. Jadi yang terjadi bukan
     *    "kelewat", tapi "diputuskan orang, sadar, dan kecatat".
     *
     * Ini juga alasan temuannya nggak diturunin jadi INFO: INFO nggak nahan
     * apa-apa, dan tumpukan INFO itu hal pertama yang berhenti dibaca orang.
     *
     * Baris yang `$baris`-nya KOSONG ikut kena, bukan dilewat: alat yang
     * `nama_alat_kemampuan`-nya nunjuk ke nama yang nggak ada barisnya sama
     * sekali (nama dihapus admin, salah ketik waktu impor) jatuh ke jalur
     * generik dengan cara yang persis sama senyapnya.
     *
     * `ketidakpastian_terbaik = 0` TIDAK kena — nol itu pernyataan sadar "lab
     * nggak punya klaim CMC buat rentang ini" dan barisnya tetap dipakai
     * ngitung budget penuh. Lihat `CalibrationCapability::punyaCmc()`.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaAlatTanpaCmc(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        // Alat yang emang NGGAK ditautkan ke kemampuan mana pun bukan urusan
        // penjagaan ini. Itu keadaan lama yang sah & sengaja (lihat migrasi
        // `2026_07_18_171904`): kalibrasinya jalan lewat Type A+B generik, dan
        // nggak ada yang pernah ngeklaim sebaliknya. Yang dijaga di sini kasus
        // yang BEDA — alat yang KELIHATANNYA punya kemampuan terdaftar padahal
        // angkanya belum ada.
        if ($alat === null || $alat->nama_alat_kemampuan === null || $alat->equipment_category_id === null) {
            return [];
        }

        // Disaring ke organisasi alatnya, PERSIS kayak
        // `GumCalculator::kemampuanUntukTitik()`.
        //
        // Kalau dua daftar ini beda isinya, penjagaannya malah kebalik: baris
        // milik lab lain yang nyangkut di kategori yang sama bikin pemeriksaan
        // ini bilang "tautannya sah, ada CMC-nya" sementara mesin hitung —
        // yang nyaring per organisasi — nggak nemu apa-apa dan jatuh ke jalur
        // generik. Hasilnya sesi tanpa lantai CMC yang justru NGGAK diperingatin,
        // alias lubang yang sama persis kayak sebelum peringatan ini ada.
        $baris = CalibrationCapability::query()
            ->where('equipment_category_id', $alat->equipment_category_id)
            ->where('nama_alat', $alat->nama_alat_kemampuan)
            ->milikOrganisasi($alat->organization_id)
            ->get();

        // Cukup SATU baris punya CMC buat bikin tautannya sah — sisanya
        // (parameter/rentang lain yang belum keisi) urusan pencocokan titik,
        // bukan urusan tautan alatnya.
        if ($baris->contains(fn (CalibrationCapability $k): bool => $k->punyaCmc())) {
            return [];
        }

        $nama = (string) $alat->nama_alat_kemampuan;

        $asal = $baris->isEmpty()
            ? 'nama ini nggak punya satu pun baris kemampuan di kategorinya'
            : sprintf(
                'barisnya ada (%d, sumber: %s) tapi rentang & CMC-nya masih kosong',
                $baris->count(),
                $baris->pluck('sumber')->filter()->unique()->sort()->implode(', ') ?: '—',
            );

        return [$this->temuan(
            self::PERINGATAN,
            'alat_tanpa_cmc',
            sprintf(
                'Alat ini ditautkan ke kemampuan "%s", tapi %s. Semua titik di sesi ini dihitung lewat '
                .'jalur generik (Type A + Type B) TANPA lantai CMC — jadi U95 yang terbit bisa lebih kecil '
                .'daripada kemampuan terbaik yang diakreditasi lab. Sertifikatnya boleh terbit, tapi '
                .'angkanya JANGAN diklaim sebagai hasil di ruang lingkup akreditasi sampai rentang & '
                .'ketidakpastian terbaiknya dilengkapi di Master Data > Kemampuan Kalibrasi.',
                $nama,
                $asal,
            ),
            [
                'nama_alat_kemampuan' => $nama,
                'jumlah_baris' => $baris->count(),
                'sumber' => $baris->pluck('sumber')->filter()->unique()->values()->all(),
            ],
        )];
    }

    /**
     * CMC yang dipakai waktu titik ini dihitung, dibaca dari jejak auditnya
     * sendiri — bukan dicari ulang ke master.
     *
     * Dibaca dari `type_b_components` karena di situ angkanya BEKU: kalau
     * baris CMC di master diubah sesudah sesinya dihitung, yang dibandingkan
     * tetap angka yang beneran dipakai. Ngitung ulang di sini bikin sesi lama
     * ke-flag gara-gara master yang berubah.
     */
    private function cmcTitik(UncertaintyCalculation $titik): ?float
    {
        foreach ($titik->type_b_components ?? [] as $k) {
            if (! is_array($k)) {
                continue;
            }

            // `perbandingan_cmc` (jalur per titik) & `cmc` (jalur per kelompok)
            // sama-sama nyimpen angkanya di `nilai`.
            if (in_array($k['sumber'] ?? null, ['perbandingan_cmc', 'lantai_cmc', 'cmc'], true)) {
                return isset($k['nilai']) ? (float) $k['nilai'] : null;
            }
        }

        return null;
    }

    /**
     * Keputusan sesi = keputusan titik terburuk. Satu titik FAIL bikin seluruh
     * sesi FAIL — kalau tersimpannya PASS padahal ada titik FAIL, itu bukan
     * beda angka, itu sertifikat yang isinya salah.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaKeputusanSesi(CalibrationSession $sesi): array
    {
        if ($sesi->uncertaintyCalculations->isEmpty()) {
            return [];
        }

        // Alat yang emang nggak divonis nggak punya "keputusan yang seharusnya"
        // — sesinya `null`, titik-titiknya `null`, dan itu konsisten. Tanpa
        // pengaman ini, tiap sesi Conductivity ke-flag "keputusan sesi salah,
        // seharusnya PASS" dan nggak akan pernah bisa terbit.
        if ($sesi->equipment !== null
            && $this->profil->untukAlat($sesi->equipment)->punyaToleransi() === false) {
            return [];
        }

        // Aturan yang SAMA PERSIS dengan yang dipakai controller waktu
        // menyimpan — dulu di sini cuma `contains FAIL ? FAIL : PASS`, jadi
        // sesi yang SEMUA titiknya nggak divonis dituntut ber-keputusan PASS.
        // Kejadiannya nyata: Viscometer yang spindle & RPM-nya belum diisi
        // nggak punya MPE di satu titik pun, jadi keputusannya null di
        // mana-mana — dan sesi seperti itu ke-flag `keputusan_sesi_salah`
        // padahal justru itu yang benar.
        $seharusnya = CalibrationSession::keputusanDariTitik($sesi->uncertaintyCalculations);

        if ($sesi->keputusan === null && $seharusnya === null) {
            return [];
        }

        if ($sesi->keputusan === $seharusnya) {
            return [];
        }

        return [$this->temuan(
            self::ERROR,
            'keputusan_sesi_salah',
            "Keputusan sesi tersimpan {$sesi->keputusan}, padahal dari titik-titiknya seharusnya {$seharusnya}.",
        )];
    }

    /**
     * Kolom sertifikat yang kosong. Nggak nahan penerbitan — cuma ngasih tau
     * admin duluan, sebelum pelanggan yang nemu stripnya.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaKelengkapanSertifikat(CalibrationSession $sesi): array
    {
        $wajibDilihat = [
            'nomor_order' => [filled($sesi->nomor_order), 'Order Number belum diisi.'],
            'tanggal_terima' => [$sesi->tanggal_terima !== null, 'Received Date belum diisi.'],
            'calibration_method' => [
                $sesi->calibration_method_id !== null
                    || $sesi->uncertaintyCalculations->contains(fn ($t) => filled($t->metode)),
                'Calibration Method belum dipilih.',
            ],
            'owner_address' => [
                filled($sesi->equipment?->customer?->alamat),
                'Alamat pemilik alat (Address) belum diisi di data pelanggan.',
            ],
            'env_condition' => [
                $sesi->suhu_ruang !== null && $sesi->kelembaban !== null,
                'Kondisi lingkungan (suhu/kelembaban) belum lengkap.',
            ],
            'serial_number' => [
                filled($sesi->equipment?->serial_number),
                'Serial Number alat belum diisi.',
            ],
        ];

        $temuan = [];

        foreach ($wajibDilihat as $kode => [$terisi, $pesan]) {
            if (! $terisi) {
                $temuan[] = $this->temuan(self::INFO, $kode, $pesan);
            }
        }

        return $temuan;
    }

    /**
     * Standar hitungan + standar sesi, ditambah standar yang profilnya
     * nyatakan ikut dipakai (`CalibrationProfile::standarTambahanSesi()` —
     * kosong untuk alat yang tidak menimpanya, jadi pemeriksaan alat lain
     * tidak berubah).
     *
     * @return list<Standard>
     */
    private function standarTerpakai(CalibrationSession $sesi): array
    {
        $tambahan = $sesi->equipment !== null
            ? array_column($this->profil->untukAlat($sesi->equipment)->standarTambahanSesi($sesi), 'standar')
            : [];

        return $sesi->uncertaintyCalculations
            ->pluck('standard')
            ->filter()
            ->when($sesi->standard, fn ($c) => $c->push($sesi->standard))
            ->concat($tambahan)
            ->unique('id')
            ->values()
            ->all();
    }

    /**
     * Banding float dengan toleransi RELATIF. Angka kalibrasi rentangnya jauh
     * (pH 0–14 sampai panjang 0–300 mm), jadi ambang mutlak yang sama nggak
     * masuk akal buat dua-duanya. `1e-6` relatif itu jauh lebih halus daripada
     * resolusi alat mana pun, tapi cukup longgar buat noise pembulatan
     * penyimpanan desimal(20,8).
     */
    private function samaDengan(float $a, float $b): bool
    {
        return abs($a - $b) <= max(1e-8, 1e-6 * max(abs($a), abs($b)));
    }

    /**
     * Judul yang menyebut sebab peringatan yang BENERAN nyala.
     *
     * ## Kenapa ini ada
     *
     * Dua pintu approve — endpoint API dan tombol di panel — dulu sama-sama
     * memasang satu kalimat tetap: *"Hasil hitung ulang beda dari yang
     * tersimpan."* Padahal cabang yang memunculkannya nyala buat **lima belas**
     * kode peringatan, dan `hitung_ulang_beda` cuma salah satunya. Sesi yang
     * ketahan gara-gara standar acuannya nggak ketemu, atau suhu ruang di luar
     * pita, tetap dilaporkan sebagai selisih hitung ulang.
     *
     * Yang rusak bukan tata bahasanya. Admin yang membaca "hitung ulang beda"
     * lalu membuka datanya dan menemukan hitung ulangnya baik-baik saja belajar
     * satu hal: peringatan di sistem ini bohong. Sesudah itu `abaikan_peringatan`
     * ditekan tanpa dibaca — termasuk waktu peringatannya benar. Itu jebakan
     * yang sama yang sudah tertulis di `AGENTS.md`: peringatan palsu melatih
     * admin menyetujui tanpa membaca.
     *
     * ## Kenapa TIDAK pakai peta kode → label
     *
     * Peta semacam itu daftar kedua yang wajib ikut berubah tiap ada kode
     * peringatan baru — dan kalau ketinggalan, dia gagal SUNYI: kodenya nggak
     * ketemu, labelnya jatuh ke teks bawaan, dan yang muncul kalimat umum lagi.
     * Persis jenis kegagalan yang mau ditutup fungsi ini.
     *
     * Jadi judulnya dirakit dari temuannya sendiri — `pesan` yang sudah ditulis
     * manusia di tempat peringatannya lahir. Kode peringatan baru ikut terbawa
     * tanpa menyentuh berkas ini.
     *
     * @param  array<string, mixed>  $hasil  keluaran [periksa()]
     */
    public static function judulPeringatan(array $hasil): string
    {
        $peringatan = array_values(array_filter(
            $hasil['temuan'] ?? [],
            fn (array $t): bool => ($t['tingkat'] ?? null) === self::PERINGATAN,
        ));

        // Dipanggil di cabang yang syaratnya `! valid`, jadi seharusnya nggak
        // pernah kosong. Kalau toh kosong, yang dipilih kalimat yang nggak
        // menuduh apa pun — bukan menebak sebab.
        if ($peringatan === []) {
            return 'Ada peringatan di sesi ini yang perlu diperiksa dulu.';
        }

        $kode = array_unique(array_column($peringatan, 'kode'));
        $jumlah = count($peringatan);

        // Lebih dari satu JENIS: nggak ada satu kalimat yang jujur mewakili
        // semuanya, jadi yang disebut cacahnya dan detailnya diserahkan ke
        // badan pesan (panel) atau payload `validasi` (API) yang memang memuat
        // seluruh temuan.
        if (count($kode) > 1) {
            return sprintf(
                'Ada %d peringatan dari %d hal berbeda di sesi ini.',
                $jumlah,
                count($kode),
            );
        }

        // Satu jenis di banyak titik: kalimat pertamanya sudah mewakili, tinggal
        // disebut berapa titik lain yang kena hal yang sama. Tanpa ini admin
        // membaca "Titik ke-3" dan mengira cuma satu titik yang bermasalah.
        $ekor = $jumlah > 1
            ? sprintf(' (+%d titik lain yang sama)', $jumlah - 1)
            : '';

        // Ekornya dipotong dari jatah DULUAN, bukan ditempel sesudah kalimatnya
        // dipangkas. Temuan review, dan dia benar: menempel belakangan bikin
        // judulnya lewat batas, dan yang keguntingnya tata letak justru ekor itu
        // sendiri — cacahnya hilang, tinggal kalimat yang kelihatan seperti satu
        // titik doang. Persis salah baca yang mau dicegah ekornya.
        return self::kalimatPertama(
            (string) $peringatan[0]['pesan'],
            self::PANJANG_JUDUL - mb_strlen($ekor),
        ).$ekor;
    }

    /**
     * Kalimat pertama sebuah pesan temuan, dipotong kalau lewat `$batas`.
     *
     * `$batas` dikirim pemanggilnya, bukan dibaca dari [PANJANG_JUDUL] langsung:
     * yang berhak atas sisa jatahnya cuma pemanggil, karena dia yang tahu ada
     * ekor "(+N titik lain)" yang mau ditempel sesudah ini.
     *
     * Pemisahnya titik-lalu-spasi, BUKAN titik saja: angka di pesan peringatan
     * lewat [Angka::idRingkas] yang memakai titik sebagai pemisah ribuan
     * (`1.234,5`), jadi memecah pada titik saja bikin judul terpenggal di
     * tengah angka.
     */
    private static function kalimatPertama(string $pesan, int $batas): string
    {
        $pesan = trim(preg_replace('/\s+/', ' ', $pesan) ?? $pesan);

        $potong = preg_split('/(?<=\.)\s+/', $pesan, 2);
        $kalimat = $potong[0] ?? $pesan;

        // Jatah nggak boleh nol atau minus: ekor yang panjangnya nggak wajar
        // bakal bikin `mb_substr` balik string kosong, dan judulnya jadi cuma
        // "…" tanpa satu kata pun.
        $batas = max(self::PANJANG_JUDUL_MINIMUM, $batas);

        if (mb_strlen($kalimat) <= $batas) {
            return $kalimat;
        }

        // Dipotong di batas kata biar nggak berhenti di tengah satuan atau
        // angka — judul yang putus di "0–10" kebaca seperti rentang lain.
        $pendek = mb_substr($kalimat, 0, $batas);
        $spasi = mb_strrpos($pendek, ' ');

        return rtrim($spasi !== false ? mb_substr($pendek, 0, $spasi) : $pendek, ' ,;:.').'…';
    }

    /**
     * @param  array<string, mixed>  $konteks
     * @return array<string, mixed>
     */
    private function temuan(string $tingkat, string $kode, string $pesan, array $konteks = []): array
    {
        return [
            'tingkat' => $tingkat,
            'kode' => $kode,
            'pesan' => $pesan,
            ...($konteks === [] ? [] : ['konteks' => $konteks]),
        ];
    }

    /**
     * Peringatan khas alat, diserahin ke profilnya lewat
     * `CalibrationProfile::peringatanSesi()`.
     *
     * Validator ini sengaja nggak tau nama alat mana pun — kalau nggak, tiap
     * alat baru (lab mau sampai 48) nambah satu `if` di sini, dan dalam lima
     * alat aja udah nggak kebaca. Alat yang nggak punya peringatan khusus
     * balikin `[]` dan nggak ngaruh apa-apa.
     *
     * Semuanya PERINGATAN, bukan error: yang dilaporin di sini hal yang mungkin
     * benar tapi perlu dilihat orang — approve tetap bisa dilanjutkan secara
     * sadar lewat `abaikan_peringatan`.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaPeringatanProfil(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        if ($alat === null) {
            return [];
        }

        $profil = app(CalibrationProfileRegistry::class)->untukAlat($alat);

        return array_map(
            fn (array $p): array => $this->temuan(self::PERINGATAN, $p['kode'], $p['pesan']),
            $profil->peringatanSesi($sesi),
        );
    }

    /**
     * Pengulangan per titik di bawah batas Instruksi Kerja alatnya
     * (`CalibrationProfile::minPengulanganIK()` — Micrometer 5, Timer/Stopwatch
     * 3; profil lain tidak punya penegakan tambahan dan balik `[]`).
     *
     * Tingkatnya bergantung pada nasib sesinya, dan itu bukan kerapian:
     *
     *  - **Belum terbit** (draf, menunggu approval, perlu revisi) → ERROR.
     *    Draf tetap boleh disimpan setengah jadi — teknisi mengisi bertahap —
     *    tapi sertifikat TIDAK terbit sebelum pembacaannya lengkap. Pesan
     *    menyebut titik, jumlah terisi, dan batasnya.
     *  - **Sudah disetujui** → INFO. Sertifikatnya sudah di tangan pelanggan
     *    dan hitungan tersimpannya tidak boleh berubah; yang dilaporkan cuma
     *    bahwa sesi ini terbit sebelum batas ditegakkan. Tidak ada yang
     *    dihapus, tidak ada status yang mundur, `boleh_terbit` tidak ikut
     *    berubah (sapuan `kalibrasi:sapu-sesi` tidak menyebutnya rusak).
     *
     * Titik yang sengaja dinonaktifkan tidak ikut; titik tanpa satu pun
     * pembacaan juga tidak (itu `titik_tidak_terhitung`).
     *
     * @return list<array<string, mixed>>
     */
    private function periksaPengulanganMinimumIK(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        if ($alat === null) {
            return [];
        }

        $profil = $this->profil->untukAlat($alat);
        $kurang = $profil->titikDiBawahPengulanganIK($sesi);

        if ($kurang === []) {
            return [];
        }

        $minimum = $profil->minPengulanganIK();
        $sudahTerbit = $sesi->status === CalibrationSession::STATUS_DISETUJUI;

        $rincian = implode(', ', array_map(
            static fn (array $t): string => 'titik ke-'.$t['titik_ke']
                .($t['titik_ukur'] !== null ? ' ('.Angka::idRingkas($t['titik_ukur'], 6).')' : '')
                .' = '.$t['terisi'].' pembacaan',
            $kurang,
        ));

        $pesan = sprintf(
            'Pengulangan di bawah batas Instruksi Kerja: minimal %d pembacaan per titik, tapi %s. ',
            $minimum,
            $rincian,
        );

        $pesan .= $sudahTerbit
            ? 'Sesi ini sudah disetujui sebelum batas ditegakkan — hitungannya tidak diubah, dicatat saja '
                .'sebagai temuan mutu.'
            : 'Lengkapi pembacaan di lembar kerja sebelum disetujui; sertifikat tidak diterbitkan dari '
                .'pengulangan yang kurang dari Instruksi Kerja.';

        return [$this->temuan(
            $sudahTerbit ? self::INFO : self::ERROR,
            'pengulangan_kurang_dari_ik',
            $pesan,
            ['minimum' => $minimum, 'titik' => $kurang],
        )];
    }

    /**
     * Keputusan metode yang belum diambil Technical Manager, diserahkan ke
     * profilnya lewat `CalibrationProfile::penahanTerbit()` — validator ini
     * tetap tidak tahu nama alat mana pun.
     *
     * ERROR, bukan peringatan: angkanya dihitung dua versi, dan yang mana yang
     * sah belum diputuskan. Pesannya memuat KEDUA angka berdampingan.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaPenahanProfil(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        if ($alat === null) {
            return [];
        }

        return array_map(
            fn (array $p): array => $this->temuan(
                self::ERROR,
                self::MENUNGGU_KEPUTUSAN_TM,
                $p['pesan'],
                ['penyimpangan' => $p['penyimpangan'], ...$p['konteks']],
            ),
            $this->profil->untukAlat($alat)->penahanTerbit($sesi),
        );
    }

    /**
     * Seluruh pemeriksaan sesi bertitik, dijalankan di lingkup versi data
     * acuan yang SAMA dengan yang menghitung hasil tersimpan.
     *
     * Hitung ulang dari mentah ([periksaTiapTitik]) dan peringatan profil
     * (pita CMC Micrometer) membaca tabel acuan; kalau keduanya membaca versi
     * lain dari yang menghitung angka tersimpan, sesi berstempel v1 yang
     * diperiksa sesudah v2 aktif memunculkan selisih palsu di tiap titik.
     * Aturan versinya satu dengan `kalibrasi:hitung-ulang`
     * (`PenentuVersiAcuan::untukSesiTersimpan`): stempel menang selama masih
     * aktif/pensiun, selain itu versi yang berlaku pada tanggal sesi.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaTitikDiLingkupAcuan(CalibrationSession $sesi): array
    {
        $acuan = app(PenentuVersiAcuan::class);
        $pilihan = $acuan->untukSesiTersimpan($sesi);

        // CMC kemampuan diputar dari snapshot sesi (bila ada) supaya sesi lama yang CMC-nya kemudian diubah di
        // Studio tidak memunculkan selisih palsu; tanpa snapshot memakai CMC sekarang seperti sebelumnya.
        $temuan = SnapshotCmc::putar($sesi->cmc_snapshot, fn (): array => $acuan->jalankanDengan($pilihan['versi'], fn (): array => [
            ...$this->periksaAlatTanpaCmc($sesi),
            ...$this->periksaKelengkapanHitung($sesi),
            ...$this->periksaPengulanganMinimumIK($sesi),
            ...$this->periksaPembacaanMustahil($sesi),
            ...$this->periksaKondisiLingkunganMustahil($sesi),
            ...$this->periksaTiapTitik($sesi),
            ...$this->periksaU95MeledakDariCmc($sesi),
            ...$this->periksaKeputusanSesi($sesi),
            ...$this->periksaKelengkapanSertifikat($sesi),
            ...$this->periksaPeringatanProfil($sesi),
            ...$this->periksaVersiRumus($sesi),
            ...$this->periksaPenahanProfil($sesi),
            ...$this->periksaTitikSesiDiLuarCmc($sesi),
        ], $sesi)['hasil'])['hasil'];

        return [...$temuan, ...$this->periksaVersiAcuan($sesi, $pilihan)];
    }

    /**
     * Titik sesi (`TitikUkurSesi`) yang AKTIF tapi nominalnya di luar cakupan
     * CMC lampiran akreditasi LK-285-IDN untuk alat ini.
     *
     * - tanpa `justifikasi_cmc` → ERROR: sertifikat tidak terbit sampai titiknya
     *   dinonaktifkan atau dijustifikasi;
     * - dengan justifikasi → PERINGATAN: admin melanjutkan secara sadar
     *   (`abaikan_peringatan`), dan alasannya terbaca di jejak titik.
     *
     * Hanya sesi yang punya set titik. Sesi lama tanpa set tidak berubah
     * perilakunya.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaTitikSesiDiLuarCmc(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;
        $set = TitikUkurSesi::dariSesi($sesi);

        if ($alat === null || $set === null) {
            return [];
        }

        $profil = $this->profil->untukAlat($alat);
        $temuan = [];

        foreach (TitikUkurSesi::diLuarCmc($set, $profil, $alat, (array) ($sesi->spesifikasi_alat ?? [])) as $t) {
            $cakupan = collect($t['cakupan'])
                ->map(fn (array $r): string => TitikUkurSesi::angka($r['min']).'–'.TitikUkurSesi::angka($r['maks']))
                ->implode(', ');
            $justifikasi = $t['justifikasi_cmc'] ?? null;

            $temuan[] = $this->temuan(
                $justifikasi === null ? self::ERROR : self::PERINGATAN,
                'titik_di_luar_cmc',
                sprintf(
                    'Titik %s di luar cakupan CMC lampiran akreditasi (%s %s). %s',
                    TitikUkurSesi::label($t),
                    $cakupan,
                    $t['satuan'] ?? '',
                    $justifikasi === null
                        ? 'Nonaktifkan titiknya atau isi justifikasinya sebelum sertifikat bisa terbit.'
                        : 'Justifikasi: '.$justifikasi,
                ),
                ['titik_id' => $t['id'], 'nominal' => $t['nominal'], 'cakupan' => $t['cakupan']],
            );
        }

        return $temuan;
    }

    /**
     * Stempel versi data acuan (`paket_acuan_versi_id`) di hasil tersimpan.
     *
     * - `versi_acuan_ditarik` (PERINGATAN): angka sesi ini dihitung dengan
     *   versi yang sudah DITARIK. Pemeriksaan di atas sudah menghitung ulang
     *   dengan versi yang berlaku, jadi selisihnya (kalau ada) ikut terlapor
     *   per titik; jalan keluarnya `kalibrasi:hitung-ulang`.
     * - `versi_acuan_tanpa_stempel` (INFO): hasil tersimpan tanpa stempel
     *   padahal sesi ini punya versi berlaku — dihitung dari berkas JSON
     *   (mis. disimpan sebelum sumber dipindah ke `db`). Bukan penahan:
     *   pemeriksaan di atas sudah mengadu angkanya ke versi itu.
     *
     * Belum ada ERROR di P1; penahan terbit karena versi ditarik
     * (`menunggu_keputusan_tm`, FR-19) lahir bersama alur tariknya.
     *
     * @param  array{versi: ?PaketAcuanVersi, stempel: ?PaketAcuanVersi, alasan: string}  $pilihan
     * @return list<array<string, mixed>>
     */
    private function periksaVersiAcuan(CalibrationSession $sesi, array $pilihan): array
    {
        $stempel = $pilihan['stempel'];

        if ($stempel?->status === PaketAcuanVersi::STATUS_DITARIK) {
            return [$this->temuan(
                self::PERINGATAN,
                'versi_acuan_ditarik',
                sprintf(
                    'Hasil hitung sesi ini dihitung dengan data acuan versi %s yang sudah DITARIK%s. '
                    .'Hitung ulang sesinya (`php artisan kalibrasi:hitung-ulang %s`) supaya angkanya memakai versi yang berlaku.',
                    PenentuVersiAcuan::label($stempel),
                    filled($stempel->catatan_keputusan) ? ' (alasan: '.$stempel->catatan_keputusan.')' : '',
                    $sesi->nomor_sesi ?? $sesi->getKey(),
                ),
                [
                    'paket_acuan_versi_id' => $stempel->getKey(),
                    'versi_berlaku_id' => $pilihan['versi']?->getKey(),
                ],
            )];
        }

        // Sumber `db`, profil punya paket acuan, tetapi tidak ada versi berlaku pada tanggal sesi: angka dihitung
        // dari berkas JSON (`SumberAcuan::isi`). Dulu cuma log; sekarang penyetuju melihatnya. Angka tidak berubah.
        $alat = $sesi->loadMissing('equipment')->equipment;

        if (
            config('acuan.sumber') === 'db'
            && $pilihan['versi'] === null
            && $alat !== null
            && $this->profil->untukAlat($alat)->skemaAcuan() !== null
        ) {
            return [$this->temuan(
                self::PERINGATAN,
                self::KODE_ACUAN_FALLBACK_JSON,
                sprintf(
                    'Paket data acuan "%s" tidak punya versi yang berlaku pada tanggal kalibrasi sesi ini, jadi '
                    .'angkanya dihitung dari berkas JSON bawaan, bukan dari data acuan di Studio. Aktifkan versi '
                    .'paket itu di Studio (Data Acuan) bila sunting Studio seharusnya berlaku, lalu hitung ulang sesinya.',
                    $this->profil->untukAlat($alat)->kodePaketAcuan(),
                ),
                ['paket' => $this->profil->untukAlat($alat)->kodePaketAcuan(), 'alasan' => $pilihan['alasan']],
            )];
        }

        $tanpaStempel = $sesi->uncertaintyCalculations->isNotEmpty()
            && $sesi->uncertaintyCalculations->every(fn (UncertaintyCalculation $u): bool => $u->paket_acuan_versi_id === null);

        if ($tanpaStempel && $pilihan['versi'] !== null) {
            return [$this->temuan(
                self::INFO,
                'versi_acuan_tanpa_stempel',
                sprintf(
                    'Hasil hitung sesi ini tersimpan tanpa stempel versi data acuan (dihitung dari berkas JSON), '
                    .'padahal pada tanggal kalibrasinya berlaku versi %s. Pemeriksaan ini sudah mengadu angkanya '
                    .'ke versi itu; hitung ulang sesinya untuk menstempelnya.',
                    PenentuVersiAcuan::label($pilihan['versi']),
                ),
                ['versi_berlaku_id' => $pilihan['versi']->getKey()],
            )];
        }

        return [];
    }

    /**
     * Versi rumus yang MENGHITUNG tiap baris (jejak
     * `type_b_components.versi_rumus`) wajib sama dengan versi rumus yang
     * DISTEMPELKAN (`formula_version_id` → `parameter.versi_rumus`).
     *
     * Cuma untuk profil yang tercatat di log metode (`versiRumus()` tidak
     * null) — tiga puluhan profil lain tidak punya log itu, jadi tidak ada yang
     * bisa diadu.
     *
     * ERROR, bukan peringatan. Angkanya sendiri tidak salah; yang rusak
     * ketertelusurannya — sertifikat yang mengaku dihitung dengan aturan yang
     * tidak dipakai (ISO/IEC 17025 7.2.1.5). Tidak ada yang bisa "dilihat lalu
     * disetujui tetap": jalan keluarnya menerbitkan versi formula yang membawa
     * versi itu, lalu menghitung ulang sesinya.
     *
     * @return list<array<string, mixed>>
     */
    private function periksaVersiRumus(CalibrationSession $sesi): array
    {
        $alat = $sesi->equipment;

        if ($alat === null || $this->profil->untukAlat($alat)->versiRumus() === null) {
            return [];
        }

        $sesi->loadMissing('uncertaintyCalculations.formulaVersion');
        $pasangan = [];

        foreach ($sesi->uncertaintyCalculations as $u) {
            $dihitung = $u->type_b_components['versi_rumus']['versi'] ?? null;
            $distempel = $u->formulaVersion?->parameter['versi_rumus'] ?? null;

            if ($dihitung !== $distempel) {
                $pasangan[($dihitung ?? '-').'|'.($distempel ?? '-')] = [$dihitung, $distempel];
            }
        }

        // PERINGATAN, bukan ERROR (11 Des 2026, keputusan pemilik "sistem ikut Excel, tidak menahan"):
        // ketidaksepadanan catatan versi tidak mengubah satu angka pun dan tidak boleh menahan
        // sesi baru, sesi lama, maupun penerbitan. Admin diberi tahu dan melanjutkan secara sadar.
        return array_map(fn (array $p): array => $this->temuan(
            self::PERINGATAN,
            'versi_rumus_tidak_sepadan',
            sprintf(
                'Hasil hitung sesi ini dihitung dengan versi rumus %s, tapi versi formula yang distempelkan mencatat %s. '
                .'Angkanya tidak berubah, tetapi sertifikat bisa mengaku dihitung dengan aturan yang tidak dipakai. Terbitkan versi formula baru '
                .'yang membawa `versi_rumus` itu (catatan perubahannya di %s), lalu hitung ulang sesinya.',
                $p[0] ?? '(tidak tercatat di jejak)',
                $p[1] ?? '(tanpa versi_rumus)',
                LogMetodeTekananPiston::BERKAS,
            ),
            ['dihitung' => $p[0], 'distempel' => $p[1]],
        ), array_values($pasangan));
    }

    /**
     * Sedekat apa (RELATIF) pembacaan boleh meleset dari titik yang lagi
     * dikalibrasi dan masih dianggap "ya emang segitu".
     *
     * 10% longgar buat pembacaan wajar (110,67 di titik 111 = meleset 0,3%),
     * tapi masih jauh lebih ketat daripada salah ketik geser koma, yang selalu
     * meleset ordebesaran: 1106,7 meleset 897%, 11,067 meleset 90%.
     */
    private const TOLERANSI_DEKAT_TITIK = 0.1;

    private function dekatTitikStandar(float $nilai, float $titik): bool
    {
        if ($titik == 0.0) {
            return false;
        }

        return abs($nilai - $titik) / abs($titik) <= self::TOLERANSI_DEKAT_TITIK;
    }
}
