<?php

namespace App\Http\Controllers\Api;

use App\Events\PerubahanDataOrganisasi;
use App\Http\Controllers\Controller;
use App\Http\Requests\AutoclaveStoreRequest;
use App\Http\Requests\CalibrationRequest;
use App\Http\Requests\DaftarSesiRequest;
use App\Http\Resources\CalibrationResource;
use App\Http\Resources\CalibrationRingkasResource;
use App\Jobs\GenerateCertificate;
use App\Models\AuditLog;
use App\Models\CalibrationCapability;
use App\Models\CalibrationSession;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\PaketAcuanVersi;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Models\UncertaintyCalculation;
use App\Models\User;
use App\Notifications\SesiDisetujui;
use App\Notifications\SesiMenungguApproval;
use App\Rules\PenunjukanWaktu;
use App\Services\Acuan\PenentuVersiAcuan;
use App\Services\Calibration\AutoclaveCalculator;
use App\Services\Calibration\AutoclaveInputBuilder;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\AnakTimbanganProfile;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\GayaProfile;
use App\Services\Calibration\Profiles\HydrometerProfile;
use App\Services\Calibration\Profiles\JangkaSorongProfile;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\ProfilLembarTurunan;
use App\Services\Calibration\TabelStandarHeightGauge;
use App\Services\Calibration\TabelStandarHydrometer;
use App\Services\Calibration\TabelStandarMicrometer;
use App\Services\Calibration\TabelStandarSieve;
use App\Services\Calibration\TitikUkurSesi;
use App\Services\Calibration\VolumetricGlasswareCalculator;
use App\Services\CalibrationValidator;
use App\Services\DaftarSesiKalibrasi;
use App\Services\FolderOrganizer;
use App\Services\GumCalculator;
use App\Services\KondisiLingkungan;
use App\Services\NomorSertifikat;
use App\Services\PemisahanWewenang;
use App\Services\PenahananProfil;
use App\Services\PenautanSesiKeOrder;
use App\Services\PenjagaOrganisasi;
use App\Services\PerhitunganBuilder;
use App\Services\PraPeriksaSatuHalaman;
use App\Services\RumusKalibrasi;
use App\Services\Studio\LembarKerja\PerubahanLembarKerja;
use App\Services\TarikSertifikat;
use App\Support\AlasanHitunganKosong;
use App\Support\AnakTimbanganMentah;
use App\Support\BandingkanLembar;
use App\Support\DialIndicatorMentah;
use App\Support\FlowmeterMentah;
use App\Support\GayaMentah;
use App\Support\GerbangSelFoto;
use App\Support\HeightGaugeMentah;
use App\Support\HydrometerMentah;
use App\Support\JangkaSorongMentah;
use App\Support\MicrometerMentah;
use App\Support\PistonVolumeMentah;
use App\Support\PresisiPenuh;
use App\Support\RiwayatPersetujuanSesi;
use App\Support\SieveMentah;
use App\Support\Simulasi;
use App\Support\SnapshotCmc;
use App\Support\StandarDicentang;
use App\Support\TekananMentah;
use App\Support\TeksPembacaan;
use App\Support\TimbanganMentah;
// Relasi tiruan di `preview()` HARUS Eloquent Collection, bukan Support Collection:
// `loadMissing('uncertaintyCalculations.standard')` di PerhitunganBuilder butuh
// method `load()` yang cuma ada di Eloquent Collection.
use App\Support\VolumetricGlasswareMentah;
use App\Support\WaktuMentah;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sesi kalibrasi: draft → menunggu_approval → disetujui / perlu_revisi.
 *
 * Data dari input manual dan dari hasil scan kamera masuk ke endpoint yang SAMA —
 * bedanya cuma `input_method`, buat statistik, bukan buat logic beda. Nggak ada
 * endpoint terpisah buat OCR.
 */
class CalibrationController extends Controller
{
    public function __construct(
        private readonly GumCalculator $gum,
        private readonly CalibrationValidator $validator,
        private readonly KondisiLingkungan $kondisi,
        private readonly FolderOrganizer $folder,
        private readonly CalibrationProfileRegistry $profil,
        private readonly AutoclaveCalculator $autoclave,
        private readonly AutoclaveInputBuilder $perakitAutoclave,
        private readonly PemisahanWewenang $pemisahan,
    ) {}

    /**
     * Hasil [standarTurunan] yang sudah dihitung. `false` = belum pernah
     * dihitung; `null` = sudah dihitung dan memang nggak ada.
     *
     * Dibedakan begitu karena "nggak ada kalibrator yang bisa diturunkan" itu
     * jawaban yang sah dan mahal buat dihitung ulang — dua penggunanya
     * (`susunPengukuran` & `atributDariRequest`) WAJIB dapat jawaban yang sama,
     * kalau nggak `raw_measurements` menunjuk kalibrator yang beda dari kolom
     * sesinya.
     */
    private Standard|null|false $standarTurunan = false;

    /**
     * `belum_dihitung` dari penyusunan pengukuran request ini — bentuk yang
     * SAMA dengan `data.belum_dihitung` di `POST /calibrations/preview`.
     *
     * Dikirim balik di `meta` jawaban simpan (`store`/`update`). Tanpa ini
     * sesi yang tersimpan dengan nol baris hitungan (mis. alat berkemampuan
     * "Pipet Ukur" dengan satu titik) pulang 201 tanpa satu kalimat pun, dan
     * teknisi baru tahu waktu admin gagal menyetujui.
     *
     * @var list<array{titik_ke: int, alasan: string}>
     */
    private array $belumDihitungTerakhir = [];

    /**
     * Set titik ukur sesi yang BERLAKU untuk request ini (`TitikUkurSesi`):
     * kiriman yang sudah lolos validasi, atau yang tersimpan kalau tidak
     * dikirim. `null` = sesi tanpa set — perilaku lama, tidak ada saringan.
     *
     * @var array<string, mixed>|null
     */
    private ?array $titikSesiEfektif = null;

    /** @var array{berubah: bool, ringkasan: list<string>, lama: ?array<string, mixed>} */
    private array $titikSesiPerubahan = ['berubah' => false, 'ringkasan' => [], 'lama' => null];

    /**
     * Relasi yang selalu dibutuhin CalibrationResource.
     *
     * `reviewer` ikut karena resource-nya nampilin "Checked by" — tanpa dimuat di
     * sini, daftar sesi jadi satu query tambahan per baris.
     */
    private const RELASI = [
        'equipment.customer', 'teknisi', 'reviewer', 'standard', 'thermohygro', 'standarDicek',
        'calibrationMethod', 'room', 'uncertaintyCalculations.standard', 'certificate',
        // `CalibrationResource` membaca `$this->organization` untuk desimal
        // tiap sesi. Tanpa dimuat di sini, satu halaman daftar = 16 query
        // `organizations` (diukur di produksi 15 Sep 2026) di server 0,1 CPU.
        'organization',
        // Gerbang terbit Enclosure (`penerbitan_ditahan` di resource) membaca
        // baris termokopel mentah. Tanpa dimuat di sini, tiap sesi Enclosure di
        // daftar = query sendiri (temuan tinjauan PR #326).
        'pembacaanTahanTerbit.standard',
    ];

    /**
     * Presisi kolom `raw_measurements` & `uncertainty_calculations`.
     *
     * Angka dibulatin di sini SEBELUM masuk DB, biar `POST /calibrations/preview`
     * (yang nggak lewat DB) dan sesi tersimpan ngasih angka yang sama. Kalau
     * presisi kolomnya diubah di migrasi, ubah di sini juga —
     * `CalibrationPreviewTest::test_angka_preview_identik_sama_angka_yang_tersimpan`
     * yang bakal ngasih tahu kalau kelewat.
     */
    private const DESIMAL_PEMBACAAN = 8;   // decimal(20, 8)

    private const DESIMAL_SUHU = 2;        // decimal(8, 2)

    // `k` bukan konstanta 2 lagi: sejak budget penuh jalan dia dihitung dari
    // t-student pada derajat kebebasan efektif (mis. 1.97065259 buat veff
    // 223.13). Dibulatkan 2 desimal, yang kesimpen jadi 1.97 — dan siapa pun
    // yang ngalikan `k × u_c` dari baris itu dapat angka yang beda dari `U`
    // yang beneran dilaporkan. Kolomnya udah dinaikin ke decimal(12,8).
    private const DESIMAL_K = 8;           // faktor_cakupan_k: decimal(12, 8)

    /**
     * Daftar sesi (Riwayat, antrean, draf).
     *
     * Parameter TAMBAHAN, semuanya opsional (`DaftarSesiRequest`): `q` (pencarian
     * terpadu `CariDokumenLab` -- nomor sesi/sertifikat/order, nomor seri, nama
     * alat/PT), `dari`/`sampai` (tanggal kalibrasi), `customer_id`, `per_page`
     * (maks 50), dan `bentuk=ringan` (resource tanpa relasi berat). Tanpa satu
     * pun dari mereka respons dan urutannya tidak berubah.
     *
     * Urutan SELALU diakhiri `id` menurun (unik), sehingga memuat halaman demi
     * halaman tidak menggandakan atau melewatkan baris; saat `q` diisi, yang
     * paling cocok (persis, lalu awalan) mendahului.
     */
    public function index(DaftarSesiRequest $request, DaftarSesiKalibrasi $daftar): AnonymousResourceCollection
    {
        $user = $request->user();

        // `?diarsipkan=1`: daftar draf yang diarsipkan (Master Data saja).
        // Dilepas ke controllernya sendiri supaya daftar biasa -- yang
        // bentuknya dikunci kontrak -- tidak tersentuh sama sekali.
        if ($request->boolean('diarsipkan')) {
            return app(ArsipDrafSesiController::class)->daftar($request, $daftar);
        }

        $sesi = CalibrationSession::query()
            ->with($request->ringan() ? DaftarSesiKalibrasi::relasiRingan() : self::RELASI)
            // `tersembunyi` = akun YANG LOGIN pernah menyembunyikan sesi ini dari
            // Riwayat-nya (§47). Satu subquery EXISTS di query yang sama, bukan
            // query per baris. Daftarnya sengaja TIDAK disaring: HP yang memilih
            // menampilkan atau tidak, dan sesinya tetap ada untuk akun lain.
            ->withExists(['penyembunyi as tersembunyi' => fn ($q) => $q->where('users.id', $user->id)])
            ->where('organization_id', $user->organization_id)
            // Teknisi SELALU cuma lihat sesi miliknya sendiri — nggak peduli query
            // param-nya diisi apa. Kalau `mine` dipercaya apa adanya, teknisi
            // tinggal ngirim `mine=false` buat ngintip kerjaan orang lain.
            // Buat admin & viewer, `mine=true` baru berfungsi sebagai filter.
            ->when(
                $user->role === User::ROLE_TEKNISI || $request->boolean('mine'),
                fn ($query) => $query->where('teknisi_id', $user->id),
            )
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when(
                $request->filled('equipment_id'),
                fn ($query) => $query->where('equipment_id', $request->integer('equipment_id')),
            )
            // `?perlu_cek_tm=1`: sesi yang punya titik bertanda "perlu dicek TM" (4 Des 2026, kolom terindeks
            // `uncertainty_calculations.perlu_cek_tm`; `=0` = tanpa titik bertanda).
            ->when(
                $request->filled('perlu_cek_tm'),
                fn ($query) => $request->boolean('perlu_cek_tm')
                    ? $query->whereHas('uncertaintyCalculations', fn ($q) => $q->where('perlu_cek_tm', true))
                    : $query->whereDoesntHave('uncertaintyCalculations', fn ($q) => $q->where('perlu_cek_tm', true)),
            )
            // Sebelum `latest('id')`: peringkat pencarian harus mendahului urutan.
            ->tap(fn ($query) => $daftar->terapkan($query, $user->organization_id, $request->validated()))
            ->latest('id')
            ->paginate($request->perHalaman())
            ->withQueryString();

        return $request->ringan()
            ? CalibrationRingkasResource::collection($sesi)
            : CalibrationResource::collection($sesi);
    }

    /**
     * Bentuk baku Lembar Kerja pH Meter (SIDIK-FM-CAL-0509_Rev.4) — susunan
     * bagian, kolom, jumlah pengulangan, dan mana yang keisi otomatis.
     *
     * Dipakai layar input teknisi biar tampilannya persis kertas yang mereka
     * pakai selama ini, dan biar nggak ada tebak-tebakan kolom mana yang harus
     * diisi. Jawabannya: nggak ada yang wajib — semua boleh dikosongin dan
     * lembar kerjanya tetap bisa dikirim.
     *
     * Bentuknya beda per role: teknisi dapat PERSIS kolom di lembar kerja,
     * admin dapat itu plus kolom administratif (spesifikasi poin 1 & 12A).
     *
     * Bentuknya juga beda per JENIS ALAT: `?instrumen=Turbidimeter` (atau
     * `?profil=turbidimeter`) milih profilnya. Default pH — mobile lama yang
     * belum ngirim param tetap dapat lembar pH persis kayak sebelumnya.
     */
    public function lembarKerja(Request $request, CalibrationProfileRegistry $registry): JsonResponse
    {
        $request->validate([
            // Berapa KOTAK pengulangan yang digambar. Nggak dikirim = pakai
            // bawaan profilnya (5, ngikut form kertas).
            'pengulangan' => [
                'sometimes', 'integer',
                'between:'.CalibrationProfile::MIN_KOLOM_PENGULANGAN.','.CalibrationProfile::MAKS_KOLOM_PENGULANGAN,
            ],
            // Alat yang bakal dikalibrasi, kalau layar udah tahu.
            //
            // Bikin lembarnya ngikut ALAT PELANGGAN, bukan cuma jenis alatnya:
            // conductivity meter nampilin µS/cm atau mS/cm sendiri-sendiri per
            // titik, dan sertifikatnya wajib ikut yang tampil di layar alatnya
            // (arahan lab 11 Agt 2026). Tanpa param ini lembarnya tetap keluar
            // — cuma pakai satuan bawaan profil, dan layar yang harus nawarin
            // dua varian buat dipilih.
            'equipment_id' => [
                'sometimes', 'integer',
                Rule::exists('equipments', 'id')
                    ->where('organization_id', $request->user()->organization_id)
                    ->whereNull('deleted_at'),
            ],
        ], [
            'pengulangan.between' => 'Kolom pengulangan cuma boleh '
                .CalibrationProfile::MIN_KOLOM_PENGULANGAN.'–'.CalibrationProfile::MAKS_KOLOM_PENGULANGAN
                .'. Di bawah 2 standar deviasi nggak bisa dihitung.',
        ]);

        $alat = $request->filled('equipment_id')
            ? Equipment::find($request->integer('equipment_id'))
            : null;

        // Alat yang dikirim MENANG buat milih profil — dia lebih spesifik
        // daripada nama jenis alat yang diketik pemanggil.
        $kode = (string) $request->string('profil', '');
        $profil = ($alat !== null ? $registry->untukAlat($alat) : null)
            ?? ($kode !== '' ? $registry->untukKode($kode, $request->user()->organization_id) : null);

        // Kode profil yang DIKIRIM tetapi tidak dikenal, tanpa alat dan tanpa nama
        // instrumen sebagai cadangan, dulu jatuh diam-diam ke lembar pH (S-5, uji
        // kontrak): teknisi yang memegang kode usang mengisi lembar yang salah tanpa
        // tanda apa pun. Sekarang 422, sejalan dengan `GET /equipments?profil=`.
        // Klien lama yang mengirim `instrumen` (atau `equipment_id`) tidak terpengaruh.
        if ($profil === null && $kode !== '' && ! $request->filled('instrumen')) {
            return response()->json([
                'message' => 'Kode profil "'.$kode.'" nggak dikenal server. Perbarui aplikasi atau pilih jenis alat dari daftar.',
                'kode' => 'profil_tidak_dikenal',
            ], 422);
        }

        $profil ??= $registry->untukNamaAlat((string) $request->string('instrumen', 'pH Meter'), $request->user()->organization_id);

        // Alatnya nggak punya lembar khusus — ditolak dengan alasan, BUKAN
        // dikasih lembar pH.
        //
        // Sampai perbaikan routing profil (24 Agt 2026) `untukNamaAlat()`
        // jatuh ke pH buat nama apa pun yang nggak dikenali, jadi
        // `?equipment_id=` sebuah Buret mulangin lembar buffer 4/7/10 dengan
        // status 200. Teknisi ngisi tiga titik pH buat buret, sesinya kekirim,
        // dan nggak ada satu pun error di sepanjang jalur itu. Padahal
        // `GET /api/categories/{kode}` buat alat yang sama udah lama jawab
        // `profil: null` alias "pakai form generik" — dua jawaban yang saling
        // bertentangan dari server yang sama.
        // Jenis berbasis workbook Studio (ProfilLembarTurunan) JUGA ProfilGenerik, tapi punya
        // lembar turunan sheet INPUT-nya: dilayani, bukan ditolak.
        if ($profil instanceof ProfilGenerik && ! $profil instanceof ProfilLembarTurunan) {
            return response()->json([
                'message' => 'Alat ini nggak punya lembar kerja khusus di server — pakai form generik. '
                    .'Kalau mestinya punya, betulin "Jenis alat" di data Alat biar cocok sama daftar '
                    .'kemampuan kalibrasi.',
            ], 422);
        }

        // Batas bawah pengulangan menurut Instruksi Kerja alat ini (Micrometer 5,
        // Timer/Stopwatch 3). `between:2,10` di atas cuma batas UMUM — belum
        // tahu profilnya — jadi pemeriksaan per profil baru bisa di sini, sesudah
        // profil dipilih. Bentuk galatnya sama dengan galat validasi di atas
        // (422 + `errors.pengulangan`); tanpa `?pengulangan=` tidak ada yang
        // berubah — bawaan lembarnya sudah sama dengan batas IK.
        $minIK = $profil->minPengulanganIK();

        if ($request->filled('pengulangan') && $request->integer('pengulangan') < $minIK) {
            throw ValidationException::withMessages([
                'pengulangan' => "Lembar {$profil->namaAlatKemampuan()} minimal {$minIK} kolom pengulangan "
                    .'(Instruksi Kerja) — di bawah itu sertifikatnya tidak bisa diterbitkan.',
            ]);
        }

        // Alat pelanggan belum dipilih, tapi ORGANISASINYA sudah pasti: lembar
        // ini dilayani buat lab si pemanggil. Alat semu di bawah cuma pembawa
        // `organization_id`.
        //
        // Bukan kerapian — ini lubang lintas-lab. `masterStandarTertaut()` &
        // `masterThermohygro()` menyaring organisasi lewat `$equipment`, dan
        // `null` berarti TANPA saringan. Terukur sebelum ini ada: teknisi lab 1
        // memanggil endpoint ini tanpa `equipment_id` dan lembarnya memuat
        // nomor sertifikat, ketertelusuran, dan serial kalibrator milik lab 2 —
        // plus dropdown "Environmental Meter Used" yang menawarkan
        // `standard_id` lab 2 sebagai pilihan yang bisa diklik. Yang kepilih
        // masuk ke sesi, koreksi kondisi lingkungannya dibaca dari sertifikat
        // lab itu, dan angkanya kecetak di sertifikat lab ini.
        //
        // Sengaja TIDAK disimpan dan TIDAK ikut memilih profil: pemilihan
        // profil di atas sudah selesai memakai `$alat` yang sebenarnya.
        $konteksAlat = $alat ?? new Equipment([
            'organization_id' => $request->user()->organization_id,
        ]);

        // Data acuan berversi (Studio Data Acuan FR-21). Lembarnya DIBANGUN di
        // lingkup versi yang berlaku hari ini — versi yang sama yang akan
        // menghitung sesi yang diisi dari lembar ini — supaya nominal titik
        // pra-cetak di layar tidak berasal dari berkas JSON sementara
        // hitungannya dari versi DB. Tanpa versi (sumber `json`, profil tanpa
        // `skemaAcuan()`, atau belum ada versi berlaku) tidak ada lingkup dan
        // perilakunya persis seperti sebelum Studio.
        $versiAcuan = $this->versiAcuanLembar($request, $profil);

        ['hasil' => $bentuk] = app(PenentuVersiAcuan::class)->jalankanDengan($versiAcuan, function () use ($request, $profil, $alat, $konteksAlat): array|JsonResponse {
            $bentuk = $profil->bentukLembarKerja(
                untukAdmin: $request->user()->punyaHakAdmin(),
                equipment: $konteksAlat,
            );

            // Standar acuan per alat sebagai data (9 Des 2026): tanpa baris
            // tautan untuk profil ini bentuknya tidak berubah sama sekali.
            $bentuk = $profil->terapkanStandarProfil($bentuk, $konteksAlat);

            // Teks tampilan yang diatur dari Studio "Lembar kerja alat" (lapis 3): judul, label, satuan
            // tampilan, jumlah ulangan. `kode` field/bagian tidak pernah berubah, jadi payload sesi dan
            // hitung aman. Berlaku untuk lembar yang dibuka SESUDAH disimpan; sesi lama tidak menarik ulang
            // bentuknya. Studio meminta bentuk `asli` lewat atribut request (jalur yang sama, tanpa perubahan).
            $perubahanLembar = $request->attributes->get(PerubahanLembarKerja::ATTR_LEWATI)
                ? []
                : app(PerubahanLembarKerja::class)->aktif((int) $request->user()->organization_id, $profil->kode());
            $bentuk = PerubahanLembarKerja::terapkan($bentuk, $perubahanLembar);

            // Alat udah ditunjuk tapi lembarnya MASIH nyodorin dua varian satuan
            // buat titik yang sama — artinya master alatnya belum bilang varian
            // mana yang dipakai, dan yang bakal milih jadinya teknisi.
            //
            // Itu keputusan yang bukan haknya. Varian satuan nentuin style
            // sertifikat, dan salah pilih bikin nilai acuannya meleset 1000×:
            // 1413 di baris `1,412 mS/cm` keluar Correction -1411,588 (sesi 53,
            // 12 Agt 2026). Waktu alatnya masih sedikit, orang lab hafal mana yang
            // benar; begitu alatnya banyak, nggak ada yang tau.
            //
            // Dicek dari BENTUKNYA — ada baris yang saling `eksklusif_dengan` —
            // bukan dari nama profil, jadi profil baru yang punya varian ikut
            // kejaga tanpa nyentuh baris ini.
            if ($alat !== null && self::adaVarianBelumDitentukan($bentuk)) {
                return response()->json([
                    'message' => 'Alat ini punya titik dengan dua varian satuan, dan master alatnya belum '
                        .'nyebut yang mana. Isi "Resolusi per titik" di data Alat dulu — satuan yang kepakai '
                        .'itu properti alat pelanggan, bukan pilihan teknisi di lapangan.',
                ], 422);
            }

            // Pilihan eksplisit menang; tanpa itu bawaan lembar HP profilnya
            // (Anak Timbangan: 3, keputusan 20 Okt 2026), atau bentuk apa adanya.
            $pengulangan = $request->filled('pengulangan')
                ? $request->integer('pengulangan')
                : ($this->pengulanganTersimpan($perubahanLembar, $profil, $konteksAlat) ?? $profil->pengulanganLembarBawaan());

            if ($pengulangan !== null) {
                $bentuk = CalibrationProfile::setelKolomPengulangan($bentuk, $pengulangan, $profil->minPengulanganIK());
            }

            // Dua halaman — persiapan | pengukuran — buat SEMUA lembar (permintaan
            // pemilik proyek 25 Sep 2026). Satu aturan di satu tempat; generator
            // mock HP memanggil fungsi yang sama supaya mock tidak menyimpang.
            $bentuk = CalibrationProfile::susunDuaHalaman($bentuk);

            // Bekal buat BIKIN ALAT BARU langsung dari lembar ini.
            //
            // Kenapa perlu: sejak dropdown "Pilih alat" disaring ke lembar yang
            // lagi dibuka, kategori yang belum punya satu alat pun jadi BUNTU —
            // dropdown-nya mati ("Belum ada alat."), dan tombol kirim nahan sesi
            // yang alatnya belum dipilih. Lembar Bath persis begitu: bisa dibuka,
            // bisa dibaca, nggak bisa dipakai.
            //
            // Jalan keluarnya nggak boleh "buka menu Master Alat, tebak
            // kategorinya, balik lagi ke sini". Kategori & nama kemampuan itu
            // properti LEMBAR, dan server yang tahu — jadi server yang mengirimnya,
            // dan HP tinggal membuka form yang dua kotak teratasnya sudah terisi.
            //
            // Ditaruh di sini, bukan di tiap `bentukLembarKerja()`, supaya ketujuh
            // belas lembar dapat bekal yang sama tanpa satu pun profil perlu
            // disentuh — termasuk profil ke-18.
            $bentuk['alat_baru'] = self::bekalAlatBaru($profil, $request->user()->organization_id);

            // Bentuk kertasnya buat pindai foto ikut dikirim, biar mobile tinggal
            // meneruskan apa adanya ke endpoint ekstraksi — nggak perlu hafal alat
            // mana yang kertasnya beda, dan nggak ada daftar kedua yang bisa basi.
            $bentuk['pindai_foto'] = $profil->bentukPindaiFoto();

            // Titik ukur sesi (§55): batas yang ditegakkan server + set bawaan
            // yang dipakai HP untuk membangun set pertama sebuah sesi.
            // `$konteksAlat`, bukan `$alat`: tanpa alat, bentuk lembar disusun
            // dengan organisasi pemanggil (lihat penjelasan di atas).
            $bentuk['batas_titik'] = PerubahanLembarKerja::bawaanPengulangan(
                $profil->batasTitik($konteksAlat, []),
                $this->pengulanganTersimpan($perubahanLembar, $profil, $konteksAlat),
            );
            $bentuk['titik_sesi_bawaan'] = $profil->titikSesiBawaan($konteksAlat, []);

            return $bentuk;
        });

        // Penolakan dari dalam penyusun lembar (alat tanpa varian, dst.).
        if ($bentuk instanceof JsonResponse) {
            return $bentuk;
        }

        // `null` untuk profil yang data acuannya belum berversi — kuncinya
        // tetap ada supaya bentuk respons seragam di semua lembar.
        $bentuk['versi_acuan'] = $profil->skemaAcuan() === null ? null : [
            'paket' => $profil->kodePaketAcuan(),
            'data' => $versiAcuan === null ? null : [
                'nomor' => (int) $versiAcuan->nomor_versi,
                'sha256' => PenentuVersiAcuan::sha256($versiAcuan),
            ],
            // Versi bentuk lembar (lapis 3) lahir di P6.
            'bentuk' => null,
        ];

        return $this->responsLembarKerja($request, $bentuk);
    }

    /**
     * Versi data acuan yang berlaku HARI INI untuk lembar profil ini di lab
     * pemanggil — `null` bila profilnya tanpa `skemaAcuan()`, sumbernya bukan
     * `db`, atau belum ada versi berlaku (tanpa fallback, `PenentuVersiAcuan`).
     */
    private function versiAcuanLembar(Request $request, CalibrationProfile $profil): ?PaketAcuanVersi
    {
        if ($profil->skemaAcuan() === null || config('acuan.sumber') !== 'db') {
            return null;
        }

        return app(PenentuVersiAcuan::class)->untukProfil(
            (int) $request->user()->organization_id,
            $profil->kodePaketAcuan(),
            now(),
        );
    }

    /**
     * Respons lembar kerja ber-`ETag` (FR-21): sha256 atas badan JSON FINAL,
     * jadi otomatis beda per peran, alat, jumlah pengulangan, versi acuan,
     * dan isi master lab yang ikut tercetak. `If-None-Match` yang cocok →
     * `304` tanpa badan. `private, no-cache`: klien boleh menyimpan, tapi
     * wajib bertanya ulang tiap kali — versi acuan bisa berganti hari ini.
     *
     * @param  array<string, mixed>  $bentuk
     */
    /**
     * Jumlah ulangan dari Studio, dijepit ke rentang `batas_titik` yang AKTIF sekarang (kode profil bisa
     * berubah sesudah nilai disimpan). Di luar rentang: pakai batas terdekat dan catat debug. Profil yang
     * tidak (lagi) menyatakan rentang: nilai tersimpan diabaikan.
     *
     * @param  array<string, mixed>  $perubahanLembar
     */
    private function pengulanganTersimpan(array $perubahanLembar, CalibrationProfile $profil, Equipment $konteksAlat): ?int
    {
        return app(PerubahanLembarKerja::class)->pengulanganTerjepit($perubahanLembar, $profil, $konteksAlat);
    }

    private function responsLembarKerja(Request $request, array $bentuk): JsonResponse
    {
        $respons = response()->json(['data' => $bentuk]);

        $respons->setEtag(hash('sha256', (string) $respons->getContent()));
        $respons->headers->set('Cache-Control', 'private, no-cache');
        $respons->isNotModified($request);

        return $respons;
    }

    /**
     * Bentuk lembar masih nyisain dua baris yang saling meniadakan?
     *
     * `eksklusif_dengan` nunjuk ke titik ukur pasangannya. Kalau dua-duanya
     * masih ada di bentuk yang UDAH disusutin ke alat, penyusutannya nggak
     * kejadian — master alatnya nggak punya keterangan buat milih.
     *
     * @param  array<string, mixed>  $bentuk
     */
    private static function adaVarianBelumDitentukan(array $bentuk): bool
    {
        $titik = [];
        $pasangan = [];

        foreach ($bentuk['bagian'] ?? [] as $bagian) {
            foreach ($bagian['tabel'] ?? [] as $tabel) {
                foreach ($tabel['baris'] ?? [] as $baris) {
                    $titik[(string) (float) $baris['titik_ukur']] = true;

                    if (($baris['eksklusif_dengan'] ?? null) !== null) {
                        $pasangan[] = (string) (float) $baris['eksklusif_dengan'];
                    }
                }
            }
        }

        foreach ($pasangan as $p) {
            if (isset($titik[$p])) {
                return true;
            }
        }

        return false;
    }

    public function store(CalibrationRequest $request): JsonResponse
    {
        $clientRequestId = $request->input('client_request_id');

        // Retry sesudah sinyal putus — alasannya lengkap di `replay()`.
        if (($replay = $this->replay($request, $clientRequestId)) !== null) {
            return $replay;
        }

        // "Tahan sampai dicek": kirim final dengan sel foto yang belum dicek → 422.
        if (($tahan = GerbangSelFoto::periksa($request)) !== null) {
            return response()->json($tahan, 422);
        }

        $this->siapkanTitikSesi($request, null, periksaRevisi: false);

        try {
            $sesi = DB::transaction(function () use ($request, $clientRequestId): CalibrationSession {
                // Duluan sebelum pengukurannya disusun: `isiUlangPengukuran` muter
                // GUM pakai alat yang dibaca ulang dari DB, jadi satuannya mesti
                // udah kesimpen kalau nggak mau hasil hitungnya ikut satuan lama.
                $this->simpanSatuanAlat($request);

                $tautan = $this->tautanOrderSesiBaru($request);

                $sesi = CalibrationSession::create([
                    ...$this->atributDenganTitikSesi($request, null),
                    'organization_id' => $request->user()->organization_id,
                    'teknisi_id' => $request->user()->id,
                    'client_request_id' => $clientRequestId,
                    'nomor_sesi' => $this->nomorSesiBerikutnya($request->user()->organization_id),
                    'status' => CalibrationSession::STATUS_DRAFT,
                    'order_item_id' => $tautan['order_item_id'],
                ]);
                app(PenautanSesiKeOrder::class)->catat($sesi, $tautan);

                return $this->isiUlangPengukuran($sesi, $request);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Kiriman ulang yang berbarengan dengan kiriman pertamanya: HP kena
            // timeout lalu mengirim lagi selagi yang pertama masih diproses.
            // `replay()` di atas belum melihat baris yang pertama, lalu yang
            // pertama commit dan unique index `(organization_id,
            // client_request_id)` menolak yang ini. Datanya sudah benar; yang
            // dulu salah jawabannya — 500 untuk kiriman yang sebenarnya sudah
            // tersimpan. Dijaga `ChaosSimpanLembarKerjaTest`.
            if (($replay = $this->replay($request, $clientRequestId)) !== null) {
                return $replay;
            }

            throw $e;
        }

        $this->catatPerubahanTitikSesi($sesi);
        $this->siarkan($sesi, 'dibuat');

        return response()->json([
            'data' => new CalibrationResource($sesi),
            'meta' => [
                'belum_dihitung' => $this->belumDihitungTerakhir,
                // Revisi titik sesi terbaru — HP butuh untuk kiriman berikutnya.
                'titik_sesi' => $this->titikSesiEfektif === null ? null : $this->kontrakTitikSesi($sesi),
            ],
        ], 201);
    }

    /**
     * Simpan sesi Autoklaf (`POST /calibrations/autoclave`).
     *
     * Bentuk data Autoklaf nggak muat di `raw_measurements`/`uncertainty_calculations`
     * (titik ukur + pengulangan), jadi hasilnya dibekukan utuh sebagai snapshot
     * JSON `hasil_autoclave`. Sisanya — nomor sesi, kondisi lingkungan,
     * notifikasi admin, arsip folder, replay `client_request_id` — dipakai ulang
     * PERSIS kayak `store()`, biar sesi Autoklaf hidup di riwayat/approval yang
     * sama tanpa jalur kedua yang bisa basi.
     */
    public function simpanAutoclave(AutoclaveStoreRequest $request): JsonResponse
    {
        $clientRequestId = $request->input('client_request_id');

        if (($replay = $this->replay($request, $clientRequestId)) !== null) {
            return $replay;
        }

        // "Tahan sampai dicek" (sama dengan `store()`): sel foto belum dicek → 422.
        if (($tahan = GerbangSelFoto::periksa($request)) !== null) {
            return response()->json($tahan, 422);
        }

        $snapshot = $this->snapshotAutoclave($request);

        $sesi = DB::transaction(function () use ($request, $clientRequestId, $snapshot): CalibrationSession {
            $tautan = $this->tautanOrderSesiBaru($request);

            $sesi = CalibrationSession::create([
                ...$this->atributDariRequest($request),
                'organization_id' => $request->user()->organization_id,
                'teknisi_id' => $request->user()->id,
                'client_request_id' => $clientRequestId,
                'nomor_sesi' => $this->nomorSesiBerikutnya($request->user()->organization_id),
                ...$this->statusKirimanAutoclave($request),
                // Autoklaf nggak divonis PASS/FAIL (AutoclaveProfile::punyaToleransi=false).
                'keputusan' => null,
                'hasil_autoclave' => $snapshot,
                'order_item_id' => $tautan['order_item_id'],
            ]);
            app(PenautanSesiKeOrder::class)->catat($sesi, $tautan);

            // Kondisi lingkungan yang DICETAK di sertifikat: dihitung dari
            // pembacaan awal/akhir + koreksi sertifikat thermohygro, sama persis
            // kayak alat lain.
            if ($sesi->submitted_at !== null) {
                $this->bekukanInputAsli($sesi);
            }

            $this->kondisi->terapkan($sesi);

            return $sesi->fresh()->load(self::RELASI);
        });

        $this->sesudahSimpanAutoclave($sesi, 'dibuat');

        return response()->json(['data' => new CalibrationResource($sesi)], 201);
    }

    /**
     * Perbarui sesi Autoklaf yang SUDAH ada (`PUT /calibrations/autoclave/{id}`).
     *
     * Teknisi yang membuka lagi draft Autoklaf-nya lalu menyimpan cuma punya
     * `POST`, dan `POST` selalu melahirkan sesi baru — draft dobel. Ini
     * pasangannya: body SAMA PERSIS (`AutoclaveStoreRequest`), snapshot dihitung
     * lewat jalur yang SAMA ([snapshotAutoclave]), dan sesi yang lama yang ditimpa.
     *
     * Penjaganya identik `update()`: pemilik atau admin (teknisi lain 404 lewat
     * [pastikanBolehLihat]), status lewat [penolakanStatusUbah], dan admin yang
     * mengganti angka lembar yang sudah dikirim wajib menulis alasan — tanpa itu
     * admin bisa mengubah pembacaan lalu menyetujuinya sendiri tanpa
     * `PemisahanWewenang` tahu.
     *
     * Tambahan di luar `update()`: sesi `menunggu_approval` tidak bisa disimpan
     * balik jadi draft (422), sunting admin atas sesi yang antre tidak menggeser
     * `submitted_at`, dan kiriman tanpa satu bacaan pun untuk lembar yang sudah
     * berisi ditolak (422) — pembacaan lama tetap utuh.
     *
     * `nomor_sesi`, `teknisi_id`, `organization_id`, `client_request_id` tidak
     * disentuh. `replay()` sengaja tidak dipanggil: PUT menunjuk sesinya lewat
     * URL, bukan lewat `client_request_id`.
     *
     * Nilai lama `hasil_autoclave` (termasuk `lembar`) tidak hilang: `Diaudit`
     * menyimpan nilai lama & barunya di `audit_logs` pada update yang sama.
     */
    public function perbaruiAutoclave(AutoclaveStoreRequest $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanBolehLihat($request, $calibration);

        abort_if(
            $calibration->teknisi_id !== $request->user()->id && ! $request->user()->punyaHakAdmin(),
            403,
            'Cuma teknisi yang ngerjain sesi ini yang boleh ngubahnya.',
        );

        // "Tahan sampai dicek" (sama dengan `store()`): sel foto belum dicek → 422.
        if (($tahan = GerbangSelFoto::periksa($request)) !== null) {
            return response()->json($tahan, 422);
        }

        $snapshot = $this->snapshotAutoclave($request);

        $sesi = DB::transaction(function () use ($request, $calibration, $snapshot): CalibrationSession {
            // Dikunci, lalu status & jenisnya dibaca dari baris yang terkunci —
            // bukan dari model rute — supaya approve yang balapan dengan simpan
            // ini nggak bikin sesi `disetujui` tertimpa.
            $sesi = CalibrationSession::query()
                ->whereKey($calibration->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $sesi->adalahAutoclave()) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Sesi ini bukan sesi Autoklaf — simpan lewat PUT /calibrations/{id}, bukan jalur Autoklaf.',
                ], 422));
            }

            if (($penolakan = $this->penolakanStatusUbah($sesi, $request->user())) !== null) {
                throw new HttpResponseException(response()->json(['message' => $penolakan], 422));
            }

            $status = $this->statusKirimanAutoclave($request);

            // Sesi yang sedang ANTRE approval nggak mundur jadi draft lewat
            // simpan: dia hilang diam-diam dari antrean admin. Mengembalikan
            // lembar tidak ada lagi (Tolak dicabut, K-50-01): Master Data
            // mengoreksi lembarnya sendiri. (Yang bisa
            // sampai sini dengan status itu cuma admin — teknisi sudah ditolak
            // `penolakanStatusUbah`.) `perlu_revisi` → draft TETAP boleh, sama
            // kayak `update()`: teknisi yang merevisi lembar yang dikembalikan
            // perlu Simpan Draf, dan antrean draft offline mengirimnya begitu.
            if (
                $status['status'] === CalibrationSession::STATUS_DRAFT
                && $sesi->status === CalibrationSession::STATUS_MENUNGGU_APPROVAL
            ) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Lembar ini sedang menunggu approval, jadi nggak bisa disimpan balik jadi draft. '
                        .'Simpan tanpa `status: draft` — Master Data mengoreksi lembarnya langsung, tidak lagi mengembalikannya ke teknisi.',
                ], 422));
            }

            // Sunting admin atas sesi yang sedang antre bukan pengiriman baru —
            // waktu kirimnya dipertahankan. Kirim ulang dari `perlu_revisi` /
            // `draft` memang pengiriman baru dan diisi `now()`, sama kayak
            // `update()`.
            if (
                $status['submitted_at'] !== null
                && $sesi->status === CalibrationSession::STATUS_MENUNGGU_APPROVAL
                && $sesi->submitted_at !== null
            ) {
                $status['submitted_at'] = $sesi->submitted_at;
            }

            $lembarLama = $sesi->hasil_autoclave['lembar'] ?? [];

            // Kiriman tanpa satu bacaan pun untuk lembar yang SUDAH berisi bacaan
            // ditolak, bukan dituruti — padanan penjaga "tabel kosong" di
            // `isiUlangPengukuran()`. Antrean draft offline yang mengirim form
            // yang belum termuat ulang bakal menimpa seluruh lembar dengan 200.
            if (! self::lembarAutoclaveBerisiBacaan($request->dataUkur()) && self::lembarAutoclaveBerisiBacaan($lembarLama)) {
                throw ValidationException::withMessages([
                    'lembar' => 'Lembar Autoklaf yang dikirim nggak berisi satu bacaan pun, padahal lembar ini sudah '
                        .'punya bacaan — nggak ada yang dihapus. Muat ulang lembarnya dulu, lalu simpan lagi.',
                ]);
            }

            $catatanKoreksi = $this->catatanKoreksiAutoclave($sesi, $request, $lembarLama);

            // Asli teknisi dibekukan sebelum `hasil_autoclave` ditimpa (K-50-01).
            if ($sesi->submitted_at !== null) {
                $this->bekukanInputAsli($sesi);
            }

            $sesi->update([
                ...$this->atributDariRequest($request),
                ...$status,
                'keputusan' => null,
                'hasil_autoclave' => $snapshot,
                // Sama kayak `update()` (lewat `tutupPengisian()`): catatan &
                // tanda kolom revisi dibuang HANYA kalau lembarnya dikirim
                // ulang. Simpan Draf atas lembar `perlu_revisi` membiarkannya —
                // teknisi yang masih membetulkan butuh teguran itu di layarnya
                // (keputusan pemilik proyek 15 Okt 2026).
                ...self::bersihkanCatatanRevisi($status['status']),
            ]);

            if ($status['status'] !== CalibrationSession::STATUS_DRAFT) {
                $this->bekukanInputAsli($sesi);
            }

            if ($catatanKoreksi !== null) {
                // Jejak koreksi (lama → baru + alasan), dibaca `bandingkan()`.
                // Ditulis di transaksi yang sama: koreksi tanpa jejaknya nggak
                // boleh ada.
                AuditLog::create([
                    'organization_id' => $sesi->organization_id,
                    'entity_type' => $sesi->getTable(),
                    'entity_id' => $sesi->getKey(),
                    'action' => AuditLog::ACTION_DIUBAH,
                    'old_data' => ['lembar' => $lembarLama],
                    'new_data' => ['lembar' => $request->dataUkur()],
                    'changed_by' => Auth::id(),
                    'note' => $catatanKoreksi,
                ]);
            }

            $this->kondisi->terapkan($sesi);

            return $sesi->fresh()->load(self::RELASI);
        });

        $this->sesudahSimpanAutoclave($sesi, 'diubah');

        return response()->json([
            'data' => new CalibrationResource($sesi),
            // Autoklaf nggak lewat titik GUM, jadi nggak pernah ada titik yang
            // "belum dihitung". Kuncinya tetap ada supaya bentuk jawabannya sama
            // dengan `PUT /calibrations/{id}`.
            'meta' => ['belum_dihitung' => []],
        ]);
    }

    /**
     * Snapshot `hasil_autoclave` dari kiriman — satu jalur buat POST dan PUT.
     *
     * @return array<string, mixed>
     */
    private function snapshotAutoclave(AutoclaveStoreRequest $request): array
    {
        // Tanggal kalibrasi sesi menentukan penetapan saklar parameter_metode (sama dengan preview).
        $hasil = $this->autoclave->hitung($this->perakitAutoclave->dari($request->dataUkur()), $request->input('tanggal_kalibrasi'));

        // Hasil olah data + LEMBAR MENTAHNYA. Kalkulator cuma balikin
        // angka olahan, jadi tanpa `lembar` yang ditulis teknisi
        // (termasuk baris kertas Indikator Pressure, Tekanan atm awal,
        // dan jam tiap kolom) hilang begitu sesi terkirim — nggak ada
        // yang bisa ngadu ulang sertifikat ke kertasnya.
        return [
            ...$hasil,
            'lembar' => $request->dataUkur(),
            // Tebakan mesin per sel, kalau ada. Disimpan SEBELAH
            // `lembar`, bukan di dalamnya: `lembar` itu yang diumpankan
            // ke kalkulator waktu sesi dihitung ulang, dan kunci asing
            // di situ nggak punya tempat.
            //
            // Autoklaf nggak pernah menulis `raw_measurements` — hasil
            // ukurnya cuma snapshot JSON ini — jadi tanpa blok ini
            // akurasi kameranya nggak punya sumber sama sekali. Yang
            // membacanya `ocr:akurasi-kamera`.
            ...($request->bacaanMesin() === [] ? [] : ['ocr' => $request->bacaanMesin()]),
        ];
    }

    /**
     * Status & `submitted_at` kiriman Autoklaf. `status: draft` = simpan dulu
     * (`submitted_at` null); selain itu — termasuk tidak dikirim — masuk antrean
     * approval.
     *
     * @return array{status: string, submitted_at: Carbon|null}
     */
    private function statusKirimanAutoclave(AutoclaveStoreRequest $request): array
    {
        $status = $request->string('status', CalibrationSession::STATUS_MENUNGGU_APPROVAL)->value();

        return [
            'status' => $status,
            'submitted_at' => $status === CalibrationSession::STATUS_DRAFT ? null : now(),
        ];
    }

    /**
     * Efek samping SESUDAH commit simpan Autoklaf (POST & PUT): kabar admin
     * (cuma kalau masuk antrean approval — lihat [kabarinAdmin]), siaran
     * realtime, dan arsip lembar ke folder PT kalau sudah dikirim.
     */
    private function sesudahSimpanAutoclave(CalibrationSession $sesi, string $aksi): void
    {
        $this->kabarinAdmin($sesi);
        $this->siarkan($sesi, $aksi);

        if ($sesi->submitted_at !== null) {
            try {
                $this->folder->tautkanLembarKerja($sesi);
            } catch (\Throwable $e) {
                Log::warning('Lembar kerja Autoklaf gagal ditaut ke folder PT.', [
                    'calibration_session_id' => $sesi->id,
                    'pesan' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Catatan koreksi kalau ADMIN mengganti angka lembar Autoklaf yang sudah
     * dikirim teknisi (`menunggu_approval`); null kalau bukan koreksi.
     *
     * Padanan cabang koreksi di `update()`. Yang diadu `lembar` (data ukur),
     * bukan hasil olahannya, dan sesudah dibakukan ([bakukanLembarAutoclave]) —
     * JSON yang balik dari MySQL bisa beda urutan kunci & beda tipe angka
     * (`121` lawan `121.0`), dan beda semacam itu bukan koreksi.
     *
     * @param  array<string, mixed>  $lembarLama
     *
     * @throws ValidationException kalau koreksinya tanpa `alasan_koreksi`
     */
    private function catatanKoreksiAutoclave(CalibrationSession $sesi, AutoclaveStoreRequest $request, array $lembarLama): ?string
    {
        $koreksi = $request->user()->punyaHakAdmin()
            && $sesi->status === CalibrationSession::STATUS_MENUNGGU_APPROVAL
            && $lembarLama !== []
            && self::bakukanLembarAutoclave($lembarLama) !== self::bakukanLembarAutoclave($request->dataUkur());

        return $koreksi
            ? AuditLog::CATATAN_KOREKSI_PEMBACAAN.$this->alasanKoreksiWajib($request)
            : null;
    }

    /**
     * Ada satu pun angka di baris bacaan matriks Autoklaf? Barisnya sama dengan
     * yang punya cermin `ocr.*` di `AutoclaveStoreRequest`: tiga disk suhu,
     * indikator, suhu ruang, Indikator Pressure, dan pembacaan standar tekanan.
     * Setelan (set point, satuan, display, resolusi) bukan bacaan.
     *
     * @param  array<string, mixed>  $lembar
     */
    private static function lembarAutoclaveBerisiBacaan(array $lembar): bool
    {
        $suhu = is_array($lembar['suhu'] ?? null) ? $lembar['suhu'] : [];
        $tekanan = is_array($lembar['tekanan'] ?? null) ? $lembar['tekanan'] : [];

        $baris = [
            ...array_values(is_array($suhu['disk'] ?? null) ? $suhu['disk'] : []),
            $suhu['indikator'] ?? [],
            $suhu['suhu_ruang'] ?? [],
            $tekanan['indikator_pressure'] ?? [],
            $tekanan['pembacaan_standar'] ?? [],
        ];

        foreach ($baris as $deret) {
            foreach ((array) $deret as $nilai) {
                if ($nilai !== null && $nilai !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /** Urutan kunci peta disamakan & angka jadi float, supaya yang diadu cuma isinya. */
    private static function bakukanLembarAutoclave(mixed $nilai): mixed
    {
        if (is_array($nilai)) {
            $baku = array_map(self::bakukanLembarAutoclave(...), $nilai);

            if (! array_is_list($baku)) {
                ksort($baku);
            }

            return $baku;
        }

        return is_int($nilai) || is_float($nilai) || (is_string($nilai) && is_numeric($nilai))
            ? (float) $nilai
            : $nilai;
    }

    /**
     * Hitung tanpa nyimpen — buat "hitung sambil ngetik" di lembar kerja
     * (docs/permintaan-worksheet-ph.md §4).
     *
     * Body-nya SAMA PERSIS kayak `POST /calibrations`, jadi mobile nggak perlu
     * bikin payload kedua: kirim draft yang sedang diisi, dapat angkanya, ulangi.
     *
     * Kenapa harus di backend padahal cuma buat dilihat sekilas: kalau HP yang
     * ngitung Average/Correction/STDEV sendiri, angka di layar bisa beda tipis
     * dari yang nanti tercetak di sertifikat (pembulatan, urutan operasi, nilai
     * buffer pada suhu). Buat lab terakreditasi, dua angka beda buat satu
     * pengukuran itu temuan audit. Jadi yang ngitung tetap satu mesin.
     *
     * NGGAK NYIMPEN APA-APA:
     * - nggak ada baris `calibration_sessions` / `raw_measurements` / `uncertainty_calculations`
     * - nggak makan nomor sesi (`nomor_sesi` di-generate cuma waktu `store`)
     * - nggak nyalain notifikasi & nggak nyiarin sinyal realtime
     * - `client_request_id` diabaikan — preview bukan submit, jadi nggak ada
     *   yang perlu di-idempoten-in
     */
    public function preview(CalibrationRequest $request, PerhitunganBuilder $builder): JsonResponse
    {
        // Sesi TIRUAN, sengaja nggak pernah disimpen. Relasinya diisi di memori
        // (setRelation) supaya PerhitunganBuilder & KondisiLingkungan bisa jalan
        // di atasnya — dua-duanya cuma baca atribut & koleksi, nggak nyentuh DB
        // buat itu. Kalau relasinya nggak diisi duluan, `loadMissing` di
        // PerhitunganBuilder bakal query `calibration_session_id IS NULL` dan
        // nimpa hasil hitung kita sama koleksi kosong.
        //
        // Dibuat SEBELUM pengukurannya disusun: versi data acuan yang jadi
        // lingkup hitungan dicari dari alat & tanggal sesi ini, persis seperti
        // sesi yang nanti disimpan `store()` — lihat [susunDiLingkupAcuan].
        // Set titik kiriman ikut menyaring hitungan preview — fungsi yang SAMA
        // dengan simpan. Tanpa revisi: preview tidak menulis apa pun.
        $this->siapkanTitikSesi($request, null, periksaRevisi: false);

        $sesi = new CalibrationSession([
            ...$this->atributDariRequest($request),
            'organization_id' => $request->user()->organization_id,
            'teknisi_id' => $request->user()->id,
            'status' => CalibrationSession::STATUS_DRAFT,
        ]);

        $susunan = $this->susunDiLingkupAcuan($sesi, $request)['hasil'];

        $sesi->setRelation('rawMeasurements', new EloquentCollection(array_map(
            fn (array $baris): RawMeasurement => new RawMeasurement($baris),
            $susunan['mentah'],
        )));

        $sesi->setRelation('uncertaintyCalculations', new EloquentCollection(array_map(
            fn (array $hitungan): UncertaintyCalculation => new UncertaintyCalculation($hitungan),
            $susunan['hitungan'],
        )));

        $titik = $sesi->uncertaintyCalculations->sortBy('titik_ke')->values();

        // Keputusan sesi kalau dikirim sekarang — aturan yang sama persis kayak
        // `tutupPengisian()`, lewat helper yang sama supaya nggak bisa geser
        // sendiri-sendiri.
        $sesi->keputusan = self::keputusanSesi($titik);

        $perhitungan = $builder->bangun($sesi);

        return response()->json([
            'data' => [
                'keputusan' => $sesi->keputusan,
                // `hasil` & `titik` SENGAJA sama arti + sama bentuk kayak di
                // GET /calibrations/{id} — dua-duanya lewat helper yang sama di
                // CalibrationResource, jadi parser mobile bisa dipakai ulang
                // apa adanya. Jangan diisi hal lain di sini.
                'hasil' => CalibrationResource::petakanHasil($sesi->titikPenentu(), $sesi->keputusan),
                'titik' => $titik
                    // Alat & organisasi ikut dikirim biar `desimal` per titik
                    // ikut kehitung di sini juga — kalau nggak, layar preview
                    // nampilin desimal beda dari sesi tersimpan buat alat yang
                    // resolusinya berubah per rentang (Turbidimeter).
                    ->map(fn (UncertaintyCalculation $t): array => CalibrationResource::petakanTitik(
                        $t,
                        $sesi->equipment,
                        $sesi->organization,
                        // Sesi TIRUAN ini membawa `spesifikasi_alat` dari
                        // request — desimal per keping Anak Timbangan (neraca
                        // dari centang) lahir dari situ, sama dengan sesi
                        // tersimpan.
                        $sesi,
                    ))
                    ->all(),
                // Dua tabel lembar kerja (Before/After adjustment) lengkap sama
                // baris Average, Correction, STDEV, dan MAX STDEV — ini yang
                // diminta worksheet §4 buat "hitung sambil ngetik".
                //
                // Namanya BUKAN `hasil` walau isinya `data.hasil`-nya
                // GET /calibrations/{id}/perhitungan: di sesi tersimpan, key
                // `hasil` artinya ringkasan titik penentu. Satu nama dua arti
                // itu jebakan; jadi di sini dinamain apa adanya.
                'lembar_perhitungan' => $perhitungan['hasil'],
                'kondisi_lingkungan' => $perhitungan['kondisi_lingkungan'],
                // Titik yang belum keluar angkanya + alasannya. Tanpa ini, titik
                // yang ilang dari `titik` kelihatan kayak bug di mata teknisi.
                'belum_dihitung' => $susunan['belum_dihitung'],
            ],
        ]);
    }

    public function show(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanBolehLihat($request, $calibration);

        // rawMeasurements cuma dimuat di detail (bukan list) — buat nampilin
        // status verifikasi tiap pembacaan. Lihat CalibrationResource.
        $calibration->load([...self::RELASI, 'rawMeasurements']);

        return response()->json([
            'data' => new CalibrationResource($calibration),
            // Kontrak titik ukur sesi (§55): batas lembar + set tersimpan +
            // titik aktif yang di luar cakupan CMC. Di `meta`, bukan di
            // Resource, karena butuh bentuk lembar — terlalu mahal untuk daftar.
            'meta' => ['titik_sesi' => $this->kontrakTitikSesi($calibration)],
        ]);
    }

    /**
     * Sembunyikan sesi dari layar Riwayat AKUN INI saja (§47, keputusan pemilik
     * 8 Okt 2026).
     *
     * Cuma menulis satu baris preferensi di `riwayat_tersembunyi` — sesi,
     * pembacaan, sertifikat, dan audit tidak disentuh, dan akun lain tetap
     * melihat sesinya. Siapa yang boleh menyembunyikan = siapa yang bisa
     * melihat sesi itu di `index`: organisasi sama, teknisi cuma sesinya
     * sendiri; selain itu 404.
     *
     * Idempoten: menyembunyikan yang sudah tersembunyi tetap 200, tanpa baris
     * kembar (UNIQUE `user_id`+`calibration_session_id`).
     */
    public function sembunyikan(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanBolehLihat($request, $calibration);

        try {
            $calibration->penyembunyi()->syncWithoutDetaching([$request->user()->id]);
        } catch (UniqueConstraintViolationException) {
            // Dua ketukan yang balapan: yang kalah menabrak indeks unik, padahal
            // hasil yang dia minta sudah berlaku. Bukan galat buat pemanggil.
        }

        return response()->json(['data' => ['id' => $calibration->id, 'tersembunyi' => true]]);
    }

    /** Kebalikan [sembunyikan]: tampilkan lagi di Riwayat akun ini. Idempoten. */
    public function tampilkan(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanBolehLihat($request, $calibration);

        $calibration->penyembunyi()->detach($request->user()->id);

        return response()->json(['data' => ['id' => $calibration->id, 'tersembunyi' => false]]);
    }

    /**
     * Teknisi ngerjain ulang sesi yang ditolak admin (`perlu_revisi`) atau
     * nerusin draft-nya. Semua titik & hasil hitung lama dibuang, diganti yang baru.
     *
     * Sesi yang udah `disetujui` NGGAK bisa diubah — sertifikatnya udah terbit,
     * dan angka di sertifikat yang udah dipegang pelanggan nggak boleh berubah
     * diam-diam. Kalau ada yang salah, terbitin revisi sertifikat, bukan edit sesi.
     */
    public function update(CalibrationRequest $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanBolehLihat($request, $calibration);

        abort_if(
            $calibration->teknisi_id !== $request->user()->id && ! $request->user()->punyaHakAdmin(),
            403,
            'Cuma teknisi yang ngerjain sesi ini yang boleh ngubahnya.',
        );

        // Admin boleh ngedit lembar yang UDAH disubmit teknisi (`menunggu_approval`),
        // teknisi nggak.
        //
        // Sebelum ini status itu ngunci semua orang, jadi admin yang nemu satu
        // angka keliru waktu review cuma punya satu jalan: Tolak — lembar
        // balik ke teknisi, teknisi benerin, submit ulang, admin review lagi.
        // Buat salah ketik satu digit, itu muter-muter dan bikin lembar bolak-balik
        // cuma buat perbaikan yang admin sendiri udah tahu benernya.
        //
        // Yang dibuka CUMA jendela statusnya. Isi yang boleh diubah tetap lewat
        // `CalibrationRequest` + `atributDariRequest()` yang sama persis kayak
        // jalur teknisi — termasuk field administratif, yang emang cuma kebuka
        // buat admin. Nggak ada kolom yang lolos validasi cuma gara-gara yang
        // ngirim admin.
        //
        // `disetujui` tetap terkunci buat SEMUA orang, admin sekalipun:
        // sertifikatnya udah terbit dan udah kekirim ke pelanggan. Ngubahnya
        // lewat jalur terbitkan-ulang, bukan lewat sini.
        if (($penolakan = $this->penolakanStatusUbah($calibration, $request->user())) !== null) {
            return response()->json(['message' => $penolakan], 422);
        }

        // "Tahan sampai dicek": sama seperti `store()`.
        if (($tahan = GerbangSelFoto::periksa($request)) !== null) {
            return response()->json($tahan, 422);
        }

        // Koreksi angka yang SUDAH dikirim teknisi wajib menyebut alasannya, dan
        // nilai lamanya disimpan sebelum ditimpa — lihat [catatKoreksiPembacaan].
        //
        // Cuma berlaku buat ADMIN yang menyunting sesi terkirim: teknisi yang
        // masih memperbaiki draft-nya sendiri tidak sedang mengoreksi data orang
        // lain, dan mewajibkan alasan di situ cuma melatih orang mengetik "ok".
        // Yang memicu syarat ini ANGKANYA yang berubah, bukan tombol simpannya.
        // Admin yang membetulkan nomor seri lalu mengirim ulang lembar yang
        // sama tidak sedang mengoreksi pengukuran siapa pun — memintainya
        // alasan cuma melatih orang mengetik "ok" supaya lolos, dan jejak yang
        // isinya "ok" lebih buruk daripada jejak yang kosong.
        // Titik ukur sesi DULUAN: penyaringnya ikut menentukan hasil susunan
        // yang dipakai mendeteksi koreksi di bawah. 409 kalau revisinya basi.
        // Ini pemeriksaan awal; yang mengikat diulang di dalam transaksi atas
        // baris yang DIKUNCI (lihat di bawah).
        $this->siapkanTitikSesi($request, $calibration, periksaRevisi: true);

        $pembacaanLama = $this->potretPembacaan($calibration);

        // `$pembacaanLama !== []` bagian dari syaratnya, bukan penjagaan
        // teknis: sesi yang belum punya satu pun pembacaan berarti tidak ada
        // angka teknisi yang sedang diganti — yang terjadi pengisian pertama,
        // dan menuntut alasan koreksi di situ salah alamat.
        //
        // Disusun di lingkup versi data acuan yang SAMA dengan yang nanti
        // menyimpan (alat & tanggal dari payload ini): baris balok ukur dan
        // nominal Micrometer ikut tabel acuan, jadi menyusunnya dari sumber
        // lain bisa melaporkan "berubah" untuk angka yang tidak disentuh.
        $koreksiTerkirim = $request->user()->punyaHakAdmin()
            && $calibration->status === CalibrationSession::STATUS_MENUNGGU_APPROVAL
            && $request->has('measurements')
            && $pembacaanLama !== []
            && $this->potretDariSusunan($this->susunDiLingkupAcuan(
                new CalibrationSession([
                    ...$this->atributDariRequest($request),
                    'organization_id' => $calibration->organization_id,
                ]),
                $request,
            )['hasil']['mentah']) !== $pembacaanLama;

        $catatanJejak = null;

        if ($koreksiTerkirim) {
            // Awalannya konstanta: `PemisahanWewenang` mencocokkannya untuk
            // mengenali admin yang ikut mengubah angka sesi ini.
            $catatanJejak = AuditLog::CATATAN_KOREKSI_PEMBACAAN.$this->alasanKoreksiWajib($request);
        } elseif (
            // Revisi teknisi atas lembar yang DIKEMBALIKAN admin. Beda dari
            // draft: angka-angka ini sudah pernah disubmit dan dibaca admin, jadi
            // yang lama wajib tetap bisa ditelusuri (ISO/IEC 17025 klausul
            // 7.5.2). Alasannya TIDAK diminta — `catatan_revisi` admin yang
            // mengembalikan lembarnya sudah menjelaskan kenapa angkanya berubah,
            // dan alasan paksaan cuma melatih orang mengetik "ok". Draft yang
            // belum pernah disubmit tetap tidak dijejak. Dijaga
            // `ChaosSimpanLembarKerjaTest`.
            $calibration->status === CalibrationSession::STATUS_PERLU_REVISI
            && $request->has('measurements')
            && $pembacaanLama !== []
        ) {
            $catatanJejak = 'Revisi pembacaan sesudah lembar dikembalikan. Catatan revisi: '
                .($calibration->catatan_revisi ?: '-');
        }

        if ($catatanJejak === null) {
            $pembacaanLama = [];
        }

        $sesi = DB::transaction(function () use ($request, $calibration): CalibrationSession {
            // Revisi titik sesi diperiksa ATOMIK: baris sesi dikunci, set
            // tersimpan dibaca dari baris terkunci itu, baru diterapkan. Dua
            // perangkat yang menyimpan berbarengan tidak bisa sama-sama lolos
            // dengan revisi yang sama — yang kedua menunggu kunci lalu 409.
            $terkunci = CalibrationSession::whereKey($calibration->getKey())->lockForUpdate()->firstOrFail();
            $this->siapkanTitikSesi($request, $terkunci, periksaRevisi: true);

            // Sama kayak `store`: sebelum pengukurannya disusun ulang. Teknisi
            // yang sadar salah pilih satuan lalu ngerevisi sesinya mesti bikin
            // hitungannya ikut berubah, bukan cuma labelnya.
            $this->simpanSatuanAlat($request);

            // `catatan_revisi`/`revisi_field` TIDAK dibuang di sini, tapi di
            // `tutupPengisian()` — satu-satunya tempat status kiriman diputus.
            // Dulu dibuang di tiap simpan, termasuk Simpan Draf atas lembar
            // `perlu_revisi`, jadi teguran admin hilang sebelum teknisi selesai
            // membetulkannya (keputusan pemilik proyek 15 Okt 2026).
            $calibration->update($this->atributDenganTitikSesi($request, $terkunci));

            return $this->isiUlangPengukuran($calibration, $request);
        });

        $this->catatKoreksiPembacaan($sesi, $pembacaanLama, $catatanJejak);
        $this->catatPerubahanTitikSesi($sesi);

        $this->siarkan($sesi, 'diubah');

        return response()->json([
            'data' => new CalibrationResource($sesi),
            'meta' => [
                'belum_dihitung' => $this->belumDihitungTerakhir,
                // Revisi titik sesi terbaru — HP butuh untuk kiriman berikutnya.
                'titik_sesi' => $this->titikSesiEfektif === null ? null : $this->kontrakTitikSesi($sesi),
            ],
        ]);
    }

    /**
     * Pesan 422 kalau [$pengubah] tidak boleh mengubah sesi pada status ini;
     * null kalau boleh. Alasan aturannya ditulis di `update()`.
     *
     * Satu fungsi buat `update()` dan `perbaruiAutoclave()`: penjaga status yang
     * disalin cuma dijaga ingatan, dan yang lupa ikut berubah membuka sesi
     * `disetujui` di satu jalur saja.
     */
    private function penolakanStatusUbah(CalibrationSession $sesi, User $pengubah): ?string
    {
        $statusBolehDiubah = [
            CalibrationSession::STATUS_DRAFT,
            CalibrationSession::STATUS_PERLU_REVISI,
        ];

        if ($pengubah->punyaHakAdmin()) {
            $statusBolehDiubah[] = CalibrationSession::STATUS_MENUNGGU_APPROVAL;
        }

        if (in_array($sesi->status, $statusBolehDiubah, true)) {
            return null;
        }

        return $sesi->status === CalibrationSession::STATUS_DISETUJUI
            ? 'Sesi yang udah disetujui nggak bisa diubah — sertifikatnya udah terbit.'
            : 'Sesi yang lagi nunggu approval nggak bisa diubah teknisi. Minta admin yang ngedit, atau minta lembarnya dibalikin dulu.';
    }

    /**
     * `alasan_koreksi` yang wajib menyertai koreksi admin atas angka yang sudah
     * dikirim teknisi. Dipakai `update()` dan `perbaruiAutoclave()`.
     *
     * @throws ValidationException
     */
    private function alasanKoreksiWajib(Request $request): string
    {
        return (string) Validator::make($request->all(), [
            'alasan_koreksi' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'alasan_koreksi.required' => 'Alasan koreksi wajib diisi — angka yang diganti admin harus '
                .'bisa dijelaskan ke asesor, bukan cuma berubah.',
            'alasan_koreksi.min' => 'Alasan koreksi terlalu pendek; tulis apa yang salah dan dari mana '
                .'angka benarnya.',
        ])->validate()['alasan_koreksi'];
    }

    /**
     * Pembacaan mentah sesi ini apa adanya — buat dibandingkan sesudah ditimpa.
     *
     * Diurutkan supaya perbandingannya soal ISI, bukan urutan baris dari
     * database: dua potret yang sama isinya tapi beda urutan bikin tiap
     * penyimpanan admin melahirkan baris audit palsu, dan jejak yang penuh
     * perubahan-yang-bukan-perubahan berhenti dibaca orang.
     *
     * @return list<array<string, mixed>>
     */
    private function potretPembacaan(CalibrationSession $sesi): array
    {
        return $sesi->rawMeasurements()
            ->reorder()
            ->orderBy('titik_ke')
            ->orderBy('peran_sensor')
            ->orderBy('tahap')
            ->orderBy('pembacaan_ke')
            ->orderBy('id')
            ->get(['titik_ke', 'pembacaan_ke', 'sensor_ke', 'peran_sensor', 'tahap', 'titik_ukur', 'pembacaan', 'satuan'])
            ->map(static fn ($b): array => (array) $b->getAttributes())
            ->pipe(fn ($baris): array => $this->potretDariSusunan($baris->all()));
    }

    /**
     * Bentuk potret yang SAMA dari baris hasil [susunPengukuran] — dipakai
     * untuk mengadu payload ke yang tersimpan SEBELUM satu baris pun ditulis.
     *
     * Dua sumbernya beda bentuk (model database lawan array payload), jadi
     * dinormalkan di satu tempat: kalau normalisasinya kembar, yang terjadi
     * bukan error melainkan perbandingan yang selalu bilang "berubah", dan
     * tiap penyimpanan admin melahirkan permintaan alasan yang tidak perlu.
     *
     * @param  list<array<string, mixed>>  $baris
     * @return list<array<string, mixed>>
     */
    private function potretDariSusunan(array $baris): array
    {
        $potret = array_map(static fn (array $b): array => [
            'titik_ke' => (int) ($b['titik_ke'] ?? 0),
            'pembacaan_ke' => (int) ($b['pembacaan_ke'] ?? 0),
            'sensor_ke' => isset($b['sensor_ke']) ? (int) $b['sensor_ke'] : null,
            'peran_sensor' => $b['peran_sensor'] ?? null,
            'tahap' => $b['tahap'] ?? null,
            'titik_ukur' => isset($b['titik_ukur']) ? (float) $b['titik_ukur'] : null,
            'pembacaan' => isset($b['pembacaan']) ? (float) $b['pembacaan'] : null,
            'satuan' => $b['satuan'] ?? null,
        ], $baris);

        usort($potret, static fn (array $a, array $b): int => [
            $a['titik_ke'], (string) $a['peran_sensor'], (string) $a['tahap'], $a['pembacaan_ke'],
        ] <=> [
            $b['titik_ke'], (string) $b['peran_sensor'], (string) $b['tahap'], $b['pembacaan_ke'],
        ]);

        return $potret;
    }

    /**
     * Simpan nilai LAMA dan nilai BARU pembacaan yang dikoreksi admin, atau
     * yang direvisi teknisi sesudah lembarnya dikembalikan.
     *
     * ## Kenapa ini wajib ada
     *
     * `isiUlangPengukuran()` MENGHAPUS baris mentah lalu menulisnya kembali —
     * itu benar buat teknisi yang masih mengisi draft-nya sendiri, tapi
     * artinya angka yang sudah pernah disubmit lenyap tanpa bekas begitu
     * diganti. ISO/IEC 17025
     * klausul 7.5.2 menuntut data asli MAUPUN hasil perubahan sama-sama
     * tersimpan, dan AGENTS.md §Peran butir 5 menuliskannya lebih keras lagi:
     * nilai yang diisi teknisi tidak pernah dihapus; koreksi menyimpan nilai
     * lama DAN nilai baru beserta alasannya.
     *
     * Sebelum ini yang tercatat cuma "admin mengubah sesi" — siapa dan kapan,
     * tanpa apa yang berubah. Jejak seperti itu tidak bisa menjawab pertanyaan
     * yang justru ditanyakan asesor: angka yang tercetak ini dulunya berapa.
     *
     * Baris audit cuma ditulis kalau pembacaannya BENAR-BENAR berubah. Admin
     * yang membetulkan nomor seri alat lalu menyimpan tidak mengubah satu pun
     * angka, dan baris audit yang mengaku ada koreksi di situ menyesatkan.
     *
     * @param  list<array<string, mixed>>  $lama
     */
    private function catatKoreksiPembacaan(CalibrationSession $sesi, array $lama, ?string $catatan): void
    {
        if ($catatan === null || $lama === []) {
            return;
        }

        $baru = $this->potretPembacaan($sesi);

        if ($lama === $baru) {
            return;
        }

        AuditLog::create([
            'organization_id' => $sesi->organization_id,
            // Entitasnya SESI, bukan `raw_measurements`: baris mentahnya sudah
            // dihapus dan yang baru punya id lain, jadi id baris tidak menunjuk
            // apa pun yang bisa dibuka lagi. Yang kekal identitas sesinya.
            'entity_type' => $sesi->getTable(),
            'entity_id' => $sesi->getKey(),
            'action' => AuditLog::ACTION_DIUBAH,
            'old_data' => ['pembacaan' => $lama],
            'new_data' => ['pembacaan' => $baru],
            'changed_by' => Auth::id(),
            'note' => $catatan,
        ]);
    }

    /**
     * Admin doang (dijaga `role:admin` di routes).
     *
     * Sebelum disetujui, sistem NGITUNG ULANG semua angka dari pembacaan mentah
     * & ngadu sama yang tersimpan (spesifikasi poin 11). Temuan fatal nahan
     * approve tanpa syarat; peringatan nahan sekali, dan admin harus lanjut
     * secara sadar dengan `abaikan_peringatan: true`.
     */
    public function approve(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanSatuOrganisasi($request, $calibration);

        if ($calibration->status !== CalibrationSession::STATUS_MENUNGGU_APPROVAL) {
            return response()->json([
                'message' => 'Cuma sesi yang statusnya `menunggu_approval` yang bisa disetujui.',
            ], 422);
        }

        // Jenis alat yang penerbitannya ditahan menunggu keputusan Technical
        // Manager (`config/sertifikat.php` `profil_ditahan`). Paling awal dan
        // tanpa syarat lain: tidak ada pemeriksa, nomor, atau "setujui tetap"
        // yang menembusnya. Status sesi tidak berubah, nomor yang diketik belum
        // terpakai, tidak ada job. Pengisian, pratinjau, dan hitung tidak lewat
        // sini dan tetap jalan. Panel dan job penerbitan memakai aturan yang
        // SAMA (`PenahananProfil`).
        $penahan = app(PenahananProfil::class);
        $ditahan = $penahan->periksa($calibration);

        if ($ditahan !== null) {
            $penahan->catat($calibration, $request->user(), $ditahan, PenahananProfil::PINTU_APPROVE_API);

            return response()->json($ditahan, 422);
        }

        // Angka hasil OCR yang belum dikonfirmasi manusia nggak boleh ikut
        // disertifikasi — itu inti "kamera mempercepat, bukan menggantikan
        // verifikasi". Teknisi verifikasi dulu lewat endpoint measurements/verify.
        // Dicek duluan (di luar validator) supaya pesannya spesifik & langsung
        // nunjuk ke tindakan yang harus dilakuin.
        if ($calibration->rawMeasurements()->where('is_verified', false)->exists()) {
            return response()->json([
                'message' => 'Masih ada pembacaan hasil pindai (AI Vision) yang belum diverifikasi. Verifikasi dulu sebelum disetujui.',
            ], 422);
        }

        // Pemisahan wewenang (temuan B01, keputusan K-30-03 1 Okt 2026: blokir,
        // tanpa pengecualian, semua peran; dipersempit K-50-02). Pengisi lembar
        // atau yang mengonfirmasi hasil pindai tidak boleh juga menyetujuinya
        // (mengoreksi pembacaan TIDAK lagi memblokir). Tanpa ini satu admin
        // bisa mengisi lalu menerbitkan sertifikat berlogo akreditasi
        // sendirian. Diperiksa sebelum validasi supaya pesannya menunjuk ke
        // tindakan yang benar: minta orang lain. Teks `message` spesifik per
        // penyebab (`PemisahanWewenang::pesanPersetujuan()`); `kode` & 422 tetap.
        $wewenang = $this->pemisahan->periksaPersetujuan($calibration, $request->user());

        if (! $wewenang['bersih']) {
            return response()->json([
                'message' => PemisahanWewenang::pesanPersetujuan($wewenang),
                'kode' => 'pemisahan_wewenang',
                'wewenang' => $wewenang,
            ], 422);
        }

        // Order Number wajib sebelum disetujui (K-49-14, 15 Okt 2026). Nomor itu
        // tercetak di sertifikat dan diisi Master Data/super admin, bukan
        // teknisi — sesi yang sampai di sini tanpa nomor berarti pemeriksa
        // belum melengkapi Data administrasi. Ditahan di sini, sebelum validator
        // berat jalan, supaya pesannya menunjuk tindakan yang benar. Panel
        // memakai penjaga yang sama (`nomorOrderKosong()`).
        if ($calibration->nomorOrderKosong()) {
            return response()->json([
                'message' => CalibrationSession::PESAN_NOMOR_ORDER_WAJIB,
                'kode' => CalibrationSession::KODE_NOMOR_ORDER_WAJIB,
                // Bentuk galat validasi Laravel, supaya form yang sudah membaca
                // `errors.<kolom>` langsung menyorot kotak Order Number.
                'errors' => ['nomor_order' => [CalibrationSession::PESAN_NOMOR_ORDER_WAJIB]],
            ], 422);
        }

        // No. Sertifikat diketik Master Data/super admin saat Setujui (K-50-04,
        // K-50-13) — penomoran otomatis tinggal untuk data lama & seeder. Dicek
        // SEBELUM validator berat jalan, dan sebelum status berubah: nomor yang
        // salah/bentrok tidak boleh menghabiskan persetujuan. Pengecualian: sesi
        // yang sertifikatnya ditarik (K-50-03) terbit ulang otomatis sebagai
        // `<nomor>-R<n>`, jadi tidak ada nomor yang diketik.
        $dasarTarikan = TarikSertifikat::yangDitarik($calibration);
        $nomorSertifikat = null;

        if ($dasarTarikan === null) {
            $galatNomor = NomorSertifikat::periksa($calibration->organization_id, $request->input('nomor_sertifikat'));

            if ($galatNomor !== null) {
                return response()->json([
                    'message' => $galatNomor['pesan'],
                    'kode' => $galatNomor['kode'],
                    'errors' => ['nomor_sertifikat' => [$galatNomor['pesan']]],
                    ...(isset($galatNomor['sertifikat']) ? ['sertifikat' => $galatNomor['sertifikat']] : []),
                ], 422);
            }

            $nomorSertifikat = trim((string) $request->input('nomor_sertifikat'));
        }

        // Masa berlaku sertifikat itu keputusan admin, bukan angka mati di kode:
        // interval kalibrasi beda-beda per jenis alat & permintaan pelanggan.
        // Kalau nggak dikirim, dipakai default masa berlaku organisasi.
        //
        // `after:tanggal kalibrasi` bukan `after:today` — sertifikat yang
        // berlakunya habis sebelum atau pas hari alat dikerjain itu nggak masuk
        // akal, dan `max` 10 tahun nahan salah ketik tahun (2035 → 2350).
        $data = $request->validate([
            'berlaku_sampai' => [
                'sometimes', 'nullable', 'date',
                'after:'.($calibration->tanggal_kalibrasi?->toDateString() ?? 'today'),
                'before_or_equal:'.now()->addYears(10)->toDateString(),
            ],
        ], [
            'berlaku_sampai.after' => 'Masa berlaku harus sesudah tanggal kalibrasi.',
            'berlaku_sampai.before_or_equal' => 'Masa berlaku kejauhan — maksimal 10 tahun dari sekarang.',
        ]);

        $periksa = $this->validator->periksa($calibration);
        $abaikan = $request->boolean('abaikan_peringatan');

        if (! $periksa['boleh_terbit']) {
            return response()->json([
                'message' => 'Ada masalah di data sesi ini yang bikin sertifikatnya nggak bisa diterbitin.',
                'validasi' => $periksa,
            ], 422);
        }

        if (! $periksa['valid'] && ! $abaikan) {
            // Judulnya diambil dari peringatan yang BENERAN nyala, bukan
            // kalimat tetap. Dulu di sini tertulis "Hasil hitung ulang beda
            // dari yang tersimpan" untuk kelima belas kode peringatan —
            // alasannya di [CalibrationValidator::judulPeringatan].
            return response()->json([
                'message' => CalibrationValidator::judulPeringatan($periksa).' Periksa dulu; '
                    .'kalau memang mau lanjut, kirim ulang dengan `abaikan_peringatan: true`.',
                'butuh_konfirmasi' => true,
                'validasi' => $periksa,
            ], 422);
        }

        // Gerbang satu halaman, PALING AKHIR di antara semua pemeriksaan (render
        // dompdf itu yang paling mahal) dan SEBELUM status berubah: sertifikat
        // yang terbukti tidak muat satu halaman tidak boleh menghabiskan
        // persetujuan dan nomor yang diketik admin, lalu gagal-final di job.
        // Aturannya `SertifikatSatuHalaman` — fungsi jalur terbit — bukan hitungan
        // baru; lihat `PraPeriksaSatuHalaman`. Panel memakai gerbang yang sama.
        $tidakMuat = app(PraPeriksaSatuHalaman::class)
            ->periksa($calibration, $request->user(), $nomorSertifikat, $dasarTarikan);

        if ($tidakMuat !== null) {
            return response()->json($tidakMuat, 422);
        }

        // Sesi FAIL tetap boleh disetujui — hasil FAIL itu temuan yang sah dan
        // sertifikatnya tetap terbit (isinya "tidak laik pakai"). Yang beda cuma
        // keputusannya, bukan boleh/nggaknya terbit.
        //
        // Pengesahan DICABUT (K-50-07, 15 Okt 2026): approve() menerbitkan
        // langsung — tidak ada status `menunggu_pengesahan` baru.
        //
        // Transisinya BERSYARAT (`where status = menunggu_approval`), bukan
        // `update()` polos: dua klik "Setujui" yang berdekatan sama-sama lolos
        // pemeriksaan awal. Yang kalah balapan mendapat 0 baris terpengaruh dan
        // berhenti, jadi `GenerateCertificate` cuma dipanggil sekali.
        $kolomPersetujuan = array_flip(['status', 'reviewed_by', 'reviewed_at', 'catatan_revisi', 'revisi_field']);
        $sebelumDisetujui = array_intersect_key($calibration->getAttributes(), $kolomPersetujuan);

        $berlakuSampaiDiminta = filled($data['berlaku_sampai'] ?? null)
            ? Carbon::parse($data['berlaku_sampai'])->toDateString()
            : null;

        // Nomor dipesan di transaksi yang SAMA dengan perubahan status: nomor
        // yang bentrok dengan persetujuan lain yang bersamaan membatalkan
        // seluruhnya (sesi tetap menunggu_approval), bukan baru ketahuan di job.
        $galatPesan = null;

        try {
            $berhasilDisetujui = DB::transaction(function () use ($calibration, $request, $nomorSertifikat, $berlakuSampaiDiminta, &$galatPesan): int {
                $baris = CalibrationSession::whereKey($calibration->id)
                    ->where('status', CalibrationSession::STATUS_MENUNGGU_APPROVAL)
                    ->update([
                        'status' => CalibrationSession::STATUS_DISETUJUI,
                        'reviewed_by' => $request->user()->id,
                        'reviewed_at' => now(),
                        'catatan_revisi' => null,
                        'revisi_field' => null,
                        'updated_at' => now(),
                    ]);

                if ($baris === 1 && $nomorSertifikat !== null) {
                    $galatPesan = NomorSertifikat::pesan($calibration, $request->user()->id, $berlakuSampaiDiminta, $nomorSertifikat);

                    if ($galatPesan !== null) {
                        throw new \RuntimeException($galatPesan['kode']);
                    }
                }

                return $baris;
            });
        } catch (\RuntimeException $e) {
            if ($galatPesan === null) {
                throw $e;
            }

            return response()->json([
                'message' => $galatPesan['pesan'],
                'kode' => $galatPesan['kode'],
                'errors' => ['nomor_sertifikat' => [$galatPesan['pesan']]],
                ...(isset($galatPesan['sertifikat']) ? ['sertifikat' => $galatPesan['sertifikat']] : []),
            ], 422);
        }

        if ($berhasilDisetujui === 0) {
            return response()->json([
                'message' => 'Sesi ini barusan sudah disetujui lewat permintaan lain — '
                    .'sertifikatnya nggak dibikin dua kali. Muat ulang halamannya.',
            ], 409);
        }

        $calibration->refresh();

        // UPDATE bersyarat di atas lewat query builder, dan query builder tidak
        // memicu event model — `Diaudit` tidak pernah tahu. Dicatat dengan bentuk
        // yang sama dengan `Diaudit::perubahanAudit()`: hanya kolom yang berubah.
        // Dijaga `ChaosTerbitSertifikatTest`.
        $sesudahDisetujui = array_intersect_key($calibration->getAttributes(), $kolomPersetujuan);
        $kolomBerubah = array_keys(array_filter(
            $sesudahDisetujui,
            fn (mixed $nilai, string $kolom): bool => $nilai != ($sebelumDisetujui[$kolom] ?? null),
            ARRAY_FILTER_USE_BOTH,
        ));
        $calibration->catatAudit(
            AuditLog::ACTION_DIUBAH,
            array_intersect_key($sebelumDisetujui, array_flip($kolomBerubah)),
            array_intersect_key($sesudahDisetujui, array_flip($kolomBerubah)),
        );

        $job = new GenerateCertificate(
            $calibration->id,
            $request->user()->id,
            $berlakuSampaiDiminta,
            $nomorSertifikat,
            $dasarTarikan?->id,
        );

        // Status sesi SUDAH di-commit `disetujui` di atas. Antrean yang menolak
        // job di sini dulu meninggalkan sesi disetujui tanpa baris sertifikat dan
        // tanpa tombol retry. Baris `gagal` yang ditinggalkan `tinggalkanJalanPulih`
        // memunculkan tombol "Terbitkan ulang" lagi. Dijaga `ChaosTerbitSertifikatTest`.
        $gagalAntre = null;

        try {
            // Uji alur penuh (Studio): render PDF SEKALI, di request ini — bukan antre lalu
            // dirender ulang oleh tahap uji. Di luar uji alur: perilaku tidak berubah.
            if (Simulasi::ujiAlurBerjalan()) {
                dispatch_sync($job);
            } else {
                dispatch($job);
            }
        } catch (\Throwable $e) {
            report($e);
            $gagalAntre = $e;
            $job->tinggalkanJalanPulih($e);
        }

        // Render PDF bisa makan puluhan detik di CPU kecil Render. Menjalankannya
        // di request approve membuat mobile melewati batas waktu walau sesi sudah
        // sah disetujui. Kontrak mobile menerima `certificate_id: null` sampai
        // job selesai.

        $segar = $calibration->fresh()->load(self::RELASI);
        $this->kabarinTeknisi($segar, SesiDisetujui::dariSesi($segar));

        $this->siarkan($segar, 'disetujui');

        if ($gagalAntre !== null) {
            return response()->json([
                'message' => 'Sesi sudah disetujui, tapi penerbitan sertifikatnya gagal dimulai. '
                    .'Buka sertifikatnya lalu tekan "Terbitkan ulang".',
                'data' => new CalibrationResource($segar),
                'validasi' => $periksa,
            ], 503);
        }

        return response()->json([
            'data' => new CalibrationResource($segar),
            'validasi' => $periksa,
        ]);
    }

    /**
     * Lembar PERHITUNGAN — tampilan sisi admin dari lembar kerja yang dikirim
     * teknisi. Identitas alat & customer, perhitungan kondisi lingkungan, dan
     * tabel hasil sebelum/sesudah adjustment lengkap dengan Average, Correction,
     * dan STDEV.
     *
     * Admin doang: teknisi ngisi lembar kerja, admin yang ngolah. Angkanya
     * TURUNAN semua — nggak ada yang diketik ulang di sini.
     */
    public function perhitungan(Request $request, CalibrationSession $calibration, PerhitunganBuilder $builder): JsonResponse
    {
        $this->pastikanSatuOrganisasi($request, $calibration);

        return response()->json(['data' => $builder->bangun($calibration)]);
    }

    /**
     * Hasil pemeriksaan tanpa nyetujuin apa-apa — buat tombol "Periksa" di
     * panel admin, biar admin bisa lihat temuannya sebelum mutusin.
     */
    public function validasi(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanSatuOrganisasi($request, $calibration);

        return response()->json(['data' => [
            ...$this->validator->periksa($calibration),
            // Versi data acuan dari stempel hasil tersimpan (Studio Data Acuan
            // B4); `null` = tanpa stempel / tidak seragam.
            'paket_acuan_versi' => app(PenentuVersiAcuan::class)->ringkasanStempel($calibration),
        ]]);
    }

    /**
     * Field administratif sertifikat — admin doang (spesifikasi poin 1 & 12A).
     *
     * Dipisah dari `update()` karena beda aturannya: `update()` cuma boleh buat
     * sesi draft/perlu_revisi dan bakal ngitung ulang seluruh pengukuran, sedang
     * yang ini cuma nyentuh kolom administratif dan tetap boleh dipakai waktu
     * sesi udah nunggu approval. Sesi yang udah DISETUJUI tetap dikunci —
     * sertifikatnya udah terbit.
     */
    public function updateAdminFields(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanSatuOrganisasi($request, $calibration);

        if ($calibration->status === CalibrationSession::STATUS_DISETUJUI) {
            return response()->json([
                'message' => 'Sesi yang udah disetujui nggak bisa diubah — sertifikatnya udah terbit.',
            ], 422);
        }

        $organizationId = $request->user()->organization_id;

        $data = $request->validate([
            'nomor_order' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tanggal_terima' => ['sometimes', 'nullable', 'date', 'before_or_equal:'.$calibration->tanggal_kalibrasi?->toDateString()],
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
            'room_id' => [
                'sometimes', 'nullable',
                Rule::exists('rooms', 'id')
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at'),
            ],
            'suhu_ruang' => ['sometimes', 'nullable', 'numeric'],
            'suhu_ketidakpastian' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'kelembaban' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'kelembaban_ketidakpastian' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        $calibration->update($data);

        // Admin baru milih thermohygro-nya di sini — koreksi & U95% kondisi
        // lingkungan baru bisa dihitung sekarang.
        $this->kondisi->terapkan($calibration->fresh()->load('thermohygro'));

        return response()->json([
            'data' => new CalibrationResource($calibration->fresh()->load(self::RELASI)),
        ]);
    }

    // `reject()` DICABUT (K-50-01, 15 Okt 2026). Master Data tidak lagi
    // mengembalikan lembar ke teknisi: dia mengoreksinya sendiri lewat
    // `update()` / `perbaruiAutoclave()` (alasan wajib, jejak lama -> baru,
    // asli teknisi tetap di `input_asli`) lalu menyetujui. Sesi lama yang
    // sudah `perlu_revisi` tetap bisa dikirim ulang teknisi.

    /**
     * Riwayat persetujuan sesi: tiap penolakan (alasan, kolom yang ditandai,
     * siapa, kapan), pengajuan ulang, persetujuan — dari `audit_logs`, lihat
     * [RiwayatPersetujuanSesi].
     *
     * Hanya admin & super admin (keputusan pemilik proyek 6 Okt 2026); rutenya
     * di grup `role:admin`. Sesi lab lain dijawab 404 seperti rute sesi lain.
     */
    public function riwayatPersetujuan(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanSatuOrganisasi($request, $calibration);

        return response()->json([
            'data' => RiwayatPersetujuanSesi::untuk($calibration),
        ]);
    }

    /**
     * Upload foto display alat buat pembacaan hasil OCR. Balikin `photo_path`
     * yang lalu dirujuk di payload `measurements[].ocr[].photo_path` waktu submit.
     * Dipisah dari submit biar submit-nya tetap JSON murni & fotonya bisa dicicil.
     *
     * Disk `local` (privat) — foto ini bukti audit, bukan konsumsi publik.
     */
    public function uploadPhoto(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], [
            'photo.required' => 'Fotonya wajib ada.',
            'photo.image' => 'File-nya harus berupa gambar.',
            'photo.max' => 'Foto maksimal 8 MB.',
        ]);

        $path = $request->file('photo')->store('measurements', 'arsip');

        // Kalau nulisnya gagal, `false` bakal dikirim balik sebagai
        // `photo_path` dan mobile nyimpennya ke pembacaan — jadi sesi kalibrasi
        // bawa rujukan foto yang nggak pernah ada. Lebih baik teknisi tahu
        // sekarang, waktu alatnya masih di meja.
        if ($path === false) {
            return response()->json(['message' => 'Foto gagal disimpan. Coba unggah lagi.'], 500);
        }

        return response()->json(['data' => ['photo_path' => $path]], 201);
    }

    /**
     * Konfirmasi pembacaan hasil OCR: tandain `is_verified = true`. Tanpa ini,
     * sesi yang ada pembacaan OCR-nya nggak bisa di-approve (lihat `approve`).
     *
     * `measurement_ids` opsional — kalau dikirim, cuma baris itu yang diverifikasi
     * (teknisi ngonfirmasi satu-satu); kalau kosong, semua pembacaan sesi ini
     * yang belum terverifikasi langsung ditandai (teknisi udah nyocokin semua).
     *
     * Ini murni "iya, angkanya udah bener" — kalau OCR salah baca, teknisi
     * betulin lewat PUT /calibrations/{id} (angka baru masuk sebagai manual).
     */
    public function verifyMeasurements(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanBolehLihat($request, $calibration);

        abort_if(
            $calibration->teknisi_id !== $request->user()->id && ! $request->user()->punyaHakAdmin(),
            403,
            'Cuma teknisi yang ngerjain sesi ini yang boleh verifikasi pembacaannya.',
        );

        // Konfirmasi hanya berarti sebelum sesinya diputus. Sesudah disetujui
        // atau diajukan, angka itu sudah dipakai menerbitkan (atau sedang
        // menunggu pengesah); "mengonfirmasi" sesudahnya cuma menulis jejak
        // yang urutannya terbalik (temuan B03, paket 30 Sep).
        $bolehDikonfirmasi = [
            CalibrationSession::STATUS_DRAFT,
            CalibrationSession::STATUS_PERLU_REVISI,
            CalibrationSession::STATUS_MENUNGGU_APPROVAL,
        ];

        if (! in_array($calibration->status, $bolehDikonfirmasi, true)) {
            return response()->json([
                'message' => 'Pembacaan cuma bisa dikonfirmasi selama sesi belum disetujui atau diajukan.',
            ], 422);
        }

        $data = $request->validate([
            'measurement_ids' => ['sometimes', 'array'],
            'measurement_ids.*' => ['integer'],
        ]);

        $query = $calibration->rawMeasurements()->where('is_verified', false);

        if (! empty($data['measurement_ids'])) {
            $query->whereIn('id', $data['measurement_ids']);
        }

        $idTerkonfirmasi = (clone $query)->pluck('id')->all();

        // Siapa & kapan, bukan cuma boolean: aturan "hasil pindai wajib
        // dikonfirmasi manusia" baru bisa dibuktikan ke asesor kalau orangnya
        // tercatat. `verified_by` juga dibaca `PemisahanWewenang` — yang
        // mengonfirmasi angka tidak boleh menyetujui sesinya sendiri.
        $jumlah = $query->update([
            'is_verified' => true,
            'verified_by' => $request->user()->id,
            'verified_at' => now(),
        ]);

        // `update()` lewat query builder tidak memicu event model, jadi
        // jejaknya ditulis tangan di riwayat sesi.
        if ($jumlah > 0) {
            $calibration->catatAudit(
                AuditLog::ACTION_DIUBAH,
                null,
                ['pembacaan_terkonfirmasi' => $idTerkonfirmasi],
                'Konfirmasi '.$jumlah.' pembacaan hasil pindai.',
            );
        }

        return response()->json([
            'data' => new CalibrationResource($calibration->fresh()->load([...self::RELASI, 'rawMeasurements'])),
            'meta' => ['diverifikasi' => $jumlah],
        ]);
    }

    /**
     * Bekukan isian teknisi ke `input_asli` — TULIS-SEKALI (`whereNull`), tidak
     * pernah ditimpa. Dipanggil saat kirim pertama dan sebelum jalur
     * hapus-tulis-ulang (`isiUlangPengukuran`, `hasil_autoclave`), supaya
     * koreksi Master Data tidak bisa menghilangkan angka asli teknisi
     * (ISO/IEC 17025 §7.5.2, AGENTS.md §Peran butir 5).
     */
    private function bekukanInputAsli(CalibrationSession $sesi): void
    {
        $sudah = DB::table('calibration_sessions')->where('id', $sesi->getKey())->value('input_asli');

        if ($sudah !== null) {
            return;
        }

        $payload = $sesi->adalahAutoclave()
            ? ['jenis' => 'autoclave', 'lembar' => $sesi->hasil_autoclave['lembar'] ?? []]
            : ['jenis' => 'pembacaan', 'pembacaan' => $this->potretPembacaan($sesi)];

        if (($payload['lembar'] ?? $payload['pembacaan']) === []) {
            return;
        }

        $payload['dibekukan_pada'] = now()->toIso8601String();
        $payload['dibekukan_oleh'] = Auth::id();

        DB::table('calibration_sessions')
            ->where('id', $sesi->getKey())
            ->whereNull('input_asli')
            ->update(['input_asli' => json_encode($payload)]);
    }

    /**
     * `GET /calibrations/{c}/bandingkan` — isian asli teknisi lawan keadaan
     * sekarang, per sel, beserta siapa/kapan/alasan perubahannya (K-50-01).
     * Admin & super admin (grup `role:admin`).
     */
    public function bandingkan(Request $request, CalibrationSession $calibration): JsonResponse
    {
        $this->pastikanSatuOrganisasi($request, $calibration);

        $sekarang = $calibration->adalahAutoclave()
            ? ['jenis' => 'autoclave', 'lembar' => $calibration->hasil_autoclave['lembar'] ?? []]
            : ['jenis' => 'pembacaan', 'pembacaan' => $this->potretPembacaan($calibration)];

        $jejak = AuditLog::query()
            ->where('entity_type', $calibration->getTable())
            ->where('entity_id', $calibration->getKey())
            ->where('action', AuditLog::ACTION_DIUBAH)
            ->with('pelaku:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => [
                'sesi_id' => $calibration->id,
                'status' => $calibration->status,
                'asli_dibekukan_pada' => $calibration->input_asli['dibekukan_pada'] ?? null,
                ...BandingkanLembar::susun($calibration->input_asli, $sekarang, $jejak),
            ],
        ]);
    }

    /**
     * Simpen pembacaan mentah + hasil hitung GUM-nya. Dipakai waktu bikin sesi
     * baru dan waktu revisi — makanya yang lama dihapus dulu, biar nggak numpuk.
     */
    private function isiUlangPengukuran(CalibrationSession $sesi, CalibrationRequest $request): CalibrationSession
    {
        $this->simpanUsageCheck($sesi, $request);

        // Payload tanpa kunci `measurements` sama sekali = teknisi cuma nyimpen
        // bagian header lembar kerja. Yang udah kecatat jangan dihapus.
        if (! $request->has('measurements')) {
            return $this->tutupPengisian($sesi, $request, $sesi->uncertaintyCalculations()->get());
        }

        // Disusun DULU, baru yang lama dihapus. `susunPengukuran` tidak
        // membaca baris sesi ini sama sekali (jalur koreksi admin di `update()`
        // sudah memanggilnya sebelum transaksi), jadi urutannya tidak mengubah
        // hasil hitung.
        //
        // `$versiAcuan` = versi data acuan yang BENAR-BENAR jadi lingkup
        // hitungan ini (null = berkas JSON), dan itu yang distempel di bawah —
        // tidak dicari ulang.
        // CMC kemampuan yang dibaca hitungan ini direkam (`SnapshotCmc`) dan ditulis ke sesi di bawah, supaya
        // hitung ulang sesi ini kelak tidak ikut bergeser bila CMC di Studio diubah. Sesi yang masih
        // draf/menunggu approval yang disimpan ulang memakai CMC SEKARANG dan merekam ulang.
        ['hasil' => ['hasil' => $susunan, 'versi' => $versiAcuan], 'snapshot' => $snapshotCmc] = SnapshotCmc::rekam(
            fn (): array => $this->susunDiLingkupAcuan($sesi, $request),
        );
        $this->belumDihitungTerakhir = $susunan['belum_dihitung'];

        // Kiriman yang menghasilkan NOL baris untuk sesi yang sudah punya
        // pembacaan ditolak, bukan dituruti. Dulu `measurements: []` — tabel di
        // HP gagal dimuat, atau ter-reset — menghapus seluruh pembacaan secara
        // permanen dengan jawaban 200 (`raw_measurements` tidak punya
        // SoftDeletes). Diukur dari HASIL susunan, bukan dari isi array:
        // Sieve dan alat berblok lain memang mengirim `measurements: []`
        // dengan datanya di `spesifikasi_alat`. Dijaga `ChaosSimpanLembarKerjaTest`.
        if ($susunan['mentah'] === [] && $sesi->rawMeasurements()->exists()) {
            // Lembar Volumetric: kiriman yang TIDAK kosong tapi tidak satu
            // titik pun lengkap (mis. enam kotak suhu yang baru terisi
            // sebagian) — "tabel kosong, muat ulang" menyuruh teknisi membuang
            // isiannya. Alasan per titik yang dipakai: kotak mana yang kurang.
            $alasan = $sesi->equipment !== null && $this->profil->untukAlat($sesi->equipment)->butuhBlokVolumetric()
                ? array_column($susunan['belum_dihitung'], 'alasan')
                : [];

            throw ValidationException::withMessages([
                'measurements' => $alasan !== []
                    ? 'Belum ada titik yang lengkap untuk disimpan — pembacaan yang tersimpan tetap utuh, nggak ada '
                        .'yang dihapus. '.implode(' ', $alasan)
                    : 'Tabel pembacaan yang dikirim kosong, padahal lembar ini sudah punya pembacaan — '
                        .'nggak ada yang dihapus. Muat ulang lembarnya dulu. Kalau cuma mau menyimpan bagian atas '
                        .'lembar, kirim tanpa kunci `measurements`.',
            ]);
        }

        // Titik ukur sesi: tiap baris jatuh ke titik terdaftar, dan pembacaan
        // titik nonaktif tidak berubah/hilang. Dicek SEBELUM baris lama
        // dihapus — penolakan di sini tidak menyentuh apa pun.
        TitikUkurSesi::periksaSusunan(
            $this->titikSesiEfektif,
            $susunan['mentah'],
            $sesi->rawMeasurements()->get(),
            bekukanNonaktif: ! $sesi->wasRecentlyCreated,
            batas: $this->batasTitikSesi($request, $sesi),
        );

        // Isian ASLI teknisi dibekukan SEBELUM dihapus-tulis-ulang (K-50-01).
        // Sesi yang sudah pernah dikirim (admin mengoreksi, atau sesi lama
        // `perlu_revisi`) tidak boleh kehilangan keadaan kirim pertamanya.
        if ($sesi->submitted_at !== null) {
            $this->bekukanInputAsli($sesi);
        }

        $sesi->rawMeasurements()->delete();
        $sesi->uncertaintyCalculations()->delete();

        $susunan['mentah'] = TeksPembacaan::tempel($susunan['mentah'], (array) $request->input('measurements', []));

        foreach ($susunan['mentah'] as $baris) {
            $sesi->rawMeasurements()->create($baris);
        }

        // Stempel versi rumus yang berlaku di TANGGAL KALIBRASI sesi ini
        // (Keputusan 5). Ini yang bikin hasil hitung lama tetap bisa dijelasin
        // sesudah rumusnya diubah: tanpa stempel, nggak ada cara tahu sertifikat
        // mana dihitung pakai aturan yang mana.
        //
        // Dihitung SEKALI di luar loop — semua titik di satu sesi pakai versi yang
        // sama, dan manggilnya per titik cuma nambah query tanpa nambah informasi.
        $versiRumus = app(RumusKalibrasi::class)->versiUntukSesi($sesi);

        foreach ($susunan['hitungan'] as $hitungan) {
            $sesi->uncertaintyCalculations()->create([
                ...$hitungan,
                'formula_version_id' => $versiRumus?->id,
                'paket_acuan_versi_id' => $versiAcuan?->id,
            ]);
        }

        SnapshotCmc::simpan($sesi, $snapshotCmc);

        return $this->tutupPengisian($sesi, $request, $sesi->uncertaintyCalculations()->get());
    }

    /**
     * [susunPengukuran] di lingkup versi data acuan yang berlaku untuk `$sesi`
     * (`PenentuVersiAcuan::jalankan`, Studio Data Acuan FR-20) — satu pintu
     * untuk `store`, `update`, dan `preview`, supaya preview menghitung dengan
     * data acuan yang sama dengan yang nanti tersimpan.
     *
     * `versi` null = dihitung dari berkas JSON (sumber bukan `db`, profil alat
     * belum punya data acuan berversi, atau belum ada versi berlaku pada
     * tanggal sesi).
     *
     * @return array{hasil: array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}, versi: ?PaketAcuanVersi}
     */
    private function susunDiLingkupAcuan(CalibrationSession $sesi, CalibrationRequest $request): array
    {
        $hasil = app(PenentuVersiAcuan::class)->jalankan($sesi, fn (): array => $this->susunPengukuran($request));
        // Nol hitungan tanpa satu alasan pun tidak boleh sampai ke klien (kegagalan senyap).
        $hasil['hasil'] = AlasanHitunganKosong::lengkapi($hasil['hasil']);

        return $hasil;
    }

    /**
     * Susun pembacaan mentah + hasil hitung GUM dari payload — TANPA nyentuh DB.
     *
     * Dipisah dari penyimpanan supaya `POST /calibrations/preview` bisa mutar
     * perhitungan yang SAMA PERSIS tanpa nyimpen apa-apa. Kalau logikanya disalin
     * jadi dua, angka preview bisa diam-diam beda dari angka yang tersimpan —
     * dan buat lab terakreditasi, dua angka beda buat satu pengukuran itu temuan.
     * Satu-satunya cara mencegahnya: satu fungsi, dua pemakai.
     *
     * @return array{
     *     mentah: list<array<string, mixed>>,
     *     hitungan: list<array<string, mixed>>,
     *     belum_dihitung: list<array{titik_ke: int, alasan: string}>,
     * }
     */
    /**
     * Satuan yang dipilih teknisi di "7. Satuan Refracto", atau null kalau
     * lembar kerjanya emang nggak punya kolom itu.
     *
     * String kosong dianggap **nggak milih**, bukan "kosongin satuan alatnya".
     * Lembar kerja boleh dikirim setengah jadi dari lapangan — itu aturan yang
     * nggak berubah sejak awal — dan kolom yang dilewat nggak boleh diam-diam
     * ngehapus data master yang udah bener.
     */
    private function satuanPilihan(CalibrationRequest $request): ?string
    {
        $satuan = trim((string) $request->input('equipment_satuan', ''));

        return $satuan === '' ? null : $satuan;
    }

    /**
     * Tempelin satuan pilihan ke objek alat, **tanpa nyimpen**.
     *
     * Sengaja dipisah dari [simpanSatuanAlat]: yang ini jalan juga di
     * `preview`, yang nggak boleh nyentuh DB sama sekali.
     */
    private function tempelSatuanPilihan(CalibrationRequest $request, Equipment $alat): void
    {
        $satuan = $this->satuanPilihan($request);

        if ($satuan !== null) {
            $alat->satuan = $satuan;
        }
    }

    /**
     * Simpen satuan pilihan teknisi ke data master alat (`equipments.satuan`).
     *
     * Ini satu-satunya jalur di controller ini yang nulis ke luar sesi, jadi
     * dipagerin tiga lapis: `equipment_id` udah divalidasi ada DI ORGANISASI
     * si pengirim (lihat CalibrationRequest), kolomnya cuma dikirim mobile buat
     * lembar yang punya "7. Satuan Refracto", dan nilai yang sama persis nggak
     * bikin tulisan baru.
     *
     * Kenapa ke master alat dan bukan ke sesi: `RefractometerProfile::satuan()`
     * bacanya `equipments.satuan`, dan lewat situ juga sertifikat, budget CMC,
     * & hitung ulang di kemudian hari ngambil satuannya. Nyimpen di sesi doang
     * bikin sesi ini bener tapi semua yang mbaca alatnya masih salah.
     */
    private function simpanSatuanAlat(CalibrationRequest $request): void
    {
        $satuan = $this->satuanPilihan($request);

        if ($satuan === null) {
            return;
        }

        $alat = Equipment::find($request->integer('equipment_id'));

        if ($alat === null || $alat->satuan === $satuan) {
            return;
        }

        $alat->update(['satuan' => $satuan]);
    }

    private function susunPengukuran(CalibrationRequest $request): array
    {
        $alat = Equipment::findOrFail($request->integer('equipment_id'));

        // Satuan pilihan teknisi ditempelin ke objek alat SEBELUM apa pun
        // dihitung — di memori doang, penyimpanannya urusan `simpanSatuanAlat()`.
        //
        // Ditaruh di sini, bukan cuma di `store`, supaya `POST
        // /calibrations/preview` ikut kena. Preview & sesi tersimpan wajib
        // ngeluarin angka yang sama persis; kalau satuannya cuma nempel waktu
        // nyimpen, teknisi mindahin alatnya ke °Brix, ngintip preview, dapat
        // angka yang dihitung pakai koefisien n20D, terus sertifikatnya keluar
        // beda. Buat lab terakreditasi, dua angka beda buat satu pengukuran itu
        // temuan audit.
        $this->tempelSatuanPilihan($request, $alat);

        $standarDefault = $request->filled('standard_id')
            ? Standard::findOrFail($request->integer('standard_id'))
            : $this->standarTurunan($request);

        // Enclosure: tiap titik GRID (9 termokopel × 5 + Indikator), bukan satu
        // deret pembacaan datar. Jalur terpisah supaya loop per-titik di bawah
        // — yang dipakai sepuluh alat lain — nggak perlu tahu soal grid.
        if ($this->profil->untukAlat($alat)->butuhGridSensor()) {
            return $this->susunGridEnclosure($request, $alat, $standarDefault);
        }

        // Thermocouple / Termometer Gelas / Thermohygrometer: tiap titik DUA
        // deret pembacaan (standar & UUT), bukan satu deret yang diadu ke nilai
        // nominal standar. Jalur terpisah dengan alasan yang sama seperti
        // enclosure — loop per-titik di bawah cuma punya tempat buat satu deret,
        // dan deret yang nggak kebagian tempat justru sisi kiri kolom
        // `Correction`. Lihat ProfilSuhuPasangan.
        if ($this->profil->untukAlat($alat)->butuhPasanganStandarUut()) {
            return $this->susunPasanganStandarUut($request, $alat, $standarDefault);
        }

        // Timbangan: satu titik akurasi itu EMPAT pembacaan (z1, m, m', z2)
        // plus sampai enam nominal anak timbangan — bukan satu deret. Jalur
        // terpisah dengan alasan yang sama seperti dua di atas: loop per-titik
        // di bawah cuma punya tempat buat satu deret, dan tiga dari empat
        // pembacaan tiap titik bakal hilang tanpa error — termasuk kedua
        // pembacaan NOL yang jadi sisi kiri kolom `Correction`.
        if ($this->profil->untukAlat($alat)->butuhBlokTimbangan()) {
            return $this->susunBlokTimbangan($request, $alat, $standarDefault);
        }

        // Timer/Stopwatch: tiap titik DUA deret waktu (stopwatch standar & alat
        // pelanggan yang ditekan berbarengan), dan tiap ulangan dikirim sebagai
        // empat kotak jam/menit/detik/milidetik. Alasan jalur terpisahnya sama
        // dengan tiga di atas — dan di sini deret yang nggak kebagian tempat
        // justru sisi kanan kolom `Correction`.
        if ($this->profil->untukAlat($alat)->butuhBlokWaktu()) {
            return $this->susunBlokWaktu($request, $alat, $standarDefault);
        }

        // Micrometer: satu titik itu TUMPUKAN balok ukur (sampai tiga keping
        // di-wringing) plus deret pembacaan alat — dua hal yang beda, bukan
        // satu deret. Alasan jalur terpisahnya sama dengan empat di atas: loop
        // per-titik di bawah cuma punya tempat buat satu deret, dan nominal
        // balok ukur yang ikut masuk ke situ menggeser rata-rata pembacaan
        // tanpa satu pun error.
        if ($this->profil->untukAlat($alat)->butuhBlokMicrometer()) {
            return $this->susunBlokMicrometer($request, $alat, $standarDefault);
        }

        // Height Gauge: satu titik itu SLOT NOMINAL Caliper Checker plus deret
        // pembacaan alat — dua hal yang beda, bukan satu deret. Alasan jalur
        // terpisahnya sama dengan lima di atas.
        //
        // Bedanya dari Micrometer, dan kenapa cabangnya sendiri: di sana satu
        // titik bisa berisi tiga keping balok ukur yang di-wringing, di sini
        // satu nominal Caliper Checker per titik — dan kosakata
        // `peran_sensor`-nya lain (`hg_*`, bukan `mikro_*`). Dipaksa lewat
        // cabang Micrometer, barisnya tersimpan dengan peran alat lain dan
        // jalur hitung ulang memulangkan deret kosong tanpa satu pun error.
        if ($this->profil->untukAlat($alat)->butuhBlokHeightGauge()) {
            return $this->susunBlokHeightGauge($request, $alat, $standarDefault);
        }

        // Flowmeter: satu titik berisi LIMA deret dengan arti yang beda —
        // pembacaan UUT, pembacaan standar, suhu air awal & akhir, dan densitas
        // fluida. Alasan jalur terpisahnya sama dengan enam di atas.
        //
        // Bedanya dari jalur pasangan standar/UUT, dan kenapa cabangnya
        // sendiri: di sana dua deret datar, di sini deret UUT-nya BERSARANG
        // pada mode `flowrate` (satu ulangan berisi tiga durasi). Dipaksa lewat
        // cabang pasangan, ketiga durasi itu tersimpan sebagai tiga ulangan
        // terpisah — simpangan bakunya berubah dari sebaran antar-durasi jadi
        // sebaran antar-ulangan, dan komponen budget ke-9 keluar jauh lebih
        // besar tanpa satu pun error.
        if ($this->profil->untukAlat($alat)->butuhBlokFlowmeter()) {
            return $this->susunBlokFlowmeter($request, $alat, $standarDefault);
        }

        // Anak Timbangan: satu titik itu EMPAT penimbangan ber-peran ABBA
        // (standar, UUT, UUT, standar), bukan satu deret. Alasan jalur
        // terpisahnya sama dengan tujuh di atas — dan di sini yang hilang bukan
        // sebagian angka melainkan TANDA-nya: `de = (T1 − S1 − S2 + T2)/2`
        // memberi tanda berbeda ke tiap suku, jadi deret datar yang kehilangan
        // perannya bisa membalikkan arah koreksi kepingnya.
        //
        // Dipaksa lewat cabang pasangan standar/UUT pun tidak selamat:
        // kosakatanya cuma `standar`/`uut`, jadi T2 mendarat sebagai ulangan
        // kedua `uut` dan S2 sebagai ulangan kedua `standar`.
        if ($this->profil->untukAlat($alat)->butuhBlokAnakTimbangan()) {
            return $this->susunBlokAnakTimbangan($request, $alat, $standarDefault);
        }

        // Dial Indicator: satu titik itu TUMPUKAN balok ukur kiriman teknisi
        // plus enam penunjukan UP/DOWN. Alasan jalur terpisahnya sama dengan
        // delapan di atas; bedanya dari Micrometer, tumpukannya DATANG dari HP
        // (`measurements.*.nominal`), bukan dipatok server per pita kertas.
        if ($this->profil->untukAlat($alat)->butuhBlokDialIndicator()) {
            return $this->susunBlokDialIndicator($request, $alat, $standarDefault);
        }

        // Jangka Sorong: SATU `measurements[i]` membawa baris ke-i dari TIGA
        // tabel (Outside, Inside, Depth) — HP menggabung tabel ber-kunci-bernama
        // per posisi. Lewat cabang lain, dua dari tiga deret per baris tidak
        // punya tempat dan hilang tanpa error.
        if ($this->profil->untukAlat($alat)->butuhBlokJangkaSorong()) {
            return $this->susunBlokJangkaSorong($request, $alat, $standarDefault);
        }

        // Sieve Mesh: sampai 100 opening × (warp, weft, Ø kawat) lewat
        // `spesifikasi_alat.sieve.opening`, BUKAN `measurements[]` — loop
        // per-titik di bawah tidak akan pernah melihat satu angka pun.
        if ($this->profil->untukAlat($alat)->butuhBlokSieve()) {
            return $this->susunBlokSieve($request, $alat, $standarDefault);
        }

        // Hydrometer: satu titik skala membawa DUA deret dengan arti yang beda
        // — tiga kali timbang (gram) dan tiga kali baca suhu air (°C). Alasan
        // jalur terpisahnya sama dengan sepuluh di atas: loop per-titik di
        // bawah cuma punya tempat buat satu deret.
        //
        // Bedanya dari jalur pasangan standar/UUT, dan kenapa cabangnya
        // sendiri: di sana deret kedua pembacaan alat PEMBANDING dalam besaran
        // yang sama, di sini deret kedua besaran lain sama sekali dan masuk ke
        // rumus di tempat yang berbeda. Dipaksa lewat cabang pasangan, suhu air
        // tersimpan sebagai "pembacaan standar" — dan rumus Cuckow yang
        // membacanya tetap memulangkan densitas ber-orde wajar, jadi
        // sertifikatnya terbit rapi dan salah.
        if ($this->profil->untukAlat($alat)->butuhBlokHydrometer()) {
            return $this->susunBlokHydrometer($request, $alat, $standarDefault);
        }

        // Volumetric Glassware (enam alat, dua keluarga): satu titik membawa
        // TIGA deret — berat kosong, berat berisi air (gram), dan suhu air
        // (°C). Alasan cabangnya sama dengan Hydrometer: loop per-titik di
        // bawah cuma punya tempat buat satu deret.
        if ($this->profil->untukAlat($alat)->butuhBlokVolumetric()) {
            return $this->susunBlokVolumetric($request, $alat, $standarDefault);
        }

        // Gaya (UTM & Load Cell): satu titik membawa EMPAT deret posisi. Alasan
        // cabangnya sama dengan dua di atas, tapi yang hilang kalau dipaksa
        // lewat jalur datar lebih mahal: bukan cuma tiga deret, melainkan
        // sebaran ANTAR POSISI — satu-satunya alasan mesin uji diputar empat
        // kali, dan satu dari delapan komponen budget-nya.
        if ($this->profil->untukAlat($alat)->butuhBlokGaya()) {
            return $this->susunBlokGaya($request, $alat, $standarDefault);
        }

        // Tekanan (Pressure/Vacuum/Differential): satu titik membawa DUA deret
        // — tiga bacaan standar UP dan tiga DOWN. Dipaksa lewat jalur datar,
        // arahnya hilang, dan histeresis per pengulangan yang tercetak di
        // sertifikat tidak bisa disusun sama sekali.
        if ($this->profil->untukAlat($alat)->butuhBlokTekanan()) {
            return $this->susunBlokTekanan($request, $alat, $standarDefault);
        }

        // Piston Volume: satu titik = sebelas massa kumulatif + dua suhu air.
        if ($this->profil->untukAlat($alat)->butuhBlokPiston()) {
            return $this->susunBlokPiston($request, $alat, $standarDefault);
        }

        // Rata-rata suhu ruang MENTAH — (awal + akhir) / 2, SEBELUM koreksi
        // sertifikat thermohygro. Cuma Refractometer yang makai (komponen budget
        // "Pengaruh Perbedaan Temperature"), dan master Excel-nya emang ngambil
        // yang mentah: 20,9 & 21,2 → 21,05 → baris tabel 21,0. Kalau dipakein
        // `suhu_ruang` yang udah dikoreksi (21,96) hasilnya turun satu baris
        // lebih dan U95-nya meleset.
        $suhuRuangTerisi = array_values(array_filter(
            [$request->input('suhu_awal'), $request->input('suhu_akhir')],
            fn ($s): bool => $s !== null && $s !== '',
        ));
        $suhuRuang = $suhuRuangTerisi === []
            ? null
            : array_sum(array_map('floatval', $suhuRuangTerisi)) / count($suhuRuangTerisi);

        // PERGESERAN ruangan selama kerja (|akhir − awal|), bukan rata-ratanya.
        // Cuma Gas Detector yang mbukanya: budget-nya pakai Δ sebagai `u`
        // komponen suhu & tekanan — lihat `GasDetectorProfile::komponenBudget()`.
        // Null kalau salah satu ujungnya belum diisi; Δ dari satu pembacaan
        // nggak punya arti.
        $deltaSuhu = $this->deltaKondisi($request->input('suhu_awal'), $request->input('suhu_akhir'));
        $deltaTekanan = $this->deltaKondisi($request->input('tekanan_awal'), $request->input('tekanan_akhir'));

        // Sebagian kategori alat (mis. pH) butuh standar beda per titik ukur
        // (buffer 4/7/10) — dimuat sekaligus di sini biar nggak query per titik.
        $standarPerTitik = Standard::whereIn(
            'id',
            array_filter(array_column($request->input('measurements', []), 'standard_id')),
        )->get()->keyBy('id');

        // Angka yang datang dari KAMERA (AI Vision — atau OCR versi lama) butuh
        // verifikasi manusia, walau metadata per-pembacaan (foto/skor) nggak
        // dikirim. Metadata cuma nambah jejak audit; yang nentuin "perlu
        // diverifikasi" ya asal-kamera-nya.
        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        // Nilai yang disimpen di kolom input_source: kalau metodenya bukan
        // kamera tapi ada metadata per-pembacaan (app lama), anggap 'ocr'.
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';
        $satuanDefault = $alat->satuan;

        // Model viscometer, satu per sesi — nentuin TK (Torque Constant) yang
        // masuk rumus Fullscale. Dikirim di `spesifikasi_alat`, sama tempatnya
        // kayak rentang & resolusi versi teknisi. Null buat enam alat lain, dan
        // profil mereka nggak pernah nengok `$konteks` sama sekali.
        $modelVisco = $request->input('spesifikasi_alat.model_visco');
        // Mode kalibrasi & tipe sensor, satu per sesi — cuma TITS yang mbukanya.
        // Dua-duanya nentuin ANGKA, bukan catatan: mode nentuin arah perhitungan
        // koreksi (Standard dan UUT bertukar sisi), tipe sensor nentuin tabel
        // koreksi kalibrator, drift, dan baris CMC mana yang dipakai. Lihat
        // `TitsProfile::hitungPerGrup()`.
        $modeKalibrasi = $request->input('mode_kalibrasi');
        $tipeSensor = $request->input('tipe_sensor');
        // Spindle & RPM per titik. Jalur utamanya per baris pengukuran
        // (`measurements[i].spindle`) — itu yang cocok sama tempat nyimpennya,
        // `raw_measurements`. Yang di `spesifikasi_alat` jalur cadangan: bentuk
        // lembar kerja nulisnya sebagai isian bernomor (`spindle_titik_1`)
        // karena kepala lembar CETAK nggak bisa nggambar field ber-wildcard,
        // jadi HP yang ngikutin bentuk lembar apa adanya bakal ngirim lewat
        // situ. Dua-duanya diterima; yang per baris menang.
        $spesifikasi = (array) $request->input('spesifikasi_alat', []);

        $mentah = [];
        $hitungan = [];
        $belumDihitung = [];
        // Titik yang lolos saringan `alasanBelumBisaDihitung()`, ditampung dulu
        // — lihat alasannya di bawah loop.
        $siapHitung = [];

        // Baris yang NGGAK nyumbang satu pun pembacaan — titik yang di-hide di
        // lembar kerja, atau yang barisnya emang dikosongin karena alat
        // pelanggan nggak punya titik itu — dibuang SEBELUM penomoran, bukan
        // sesudah.
        //
        // Dulu dia tetap kekirim dan tetap makan satu slot `$index`, jadi tiap
        // titik sesudahnya kegeser satu: titik 25 µS/cm yang mestinya `titik_ke`
        // 1 kesimpen sebagai 2. `PerhitunganBuilder` nyari standar pakai
        // `keyBy('titik_ke')` dan sertifikatnya nyetak baris per `titik_ke`,
        // jadi geseran itu mendarat langsung di dokumen — angka titik pertama
        // nongol di baris kedua, persis kayak kasus salah-petak hasil foto.
        //
        // `pembacaan_sebelum` ikut diitung: baris yang cuma punya as-found tetap
        // titik yang nyata, cuma belum bisa dihitung.
        $titikTerpakai = array_values(array_filter(
            $request->input('measurements', []),
            static fn (array $titik): bool => array_filter(
                [...array_values($titik['pembacaan'] ?? []), ...array_values($titik['pembacaan_sebelum'] ?? [])],
                static fn ($nilai): bool => $nilai !== null && $nilai !== '',
            ) !== [],
        ));

        foreach ($titikTerpakai as $index => $titik) {
            $titikKe = $index + 1;
            $satuan = $titik['satuan'] ?? $satuanDefault;
            $spindle = $titik['spindle'] ?? ($spesifikasi['spindle_titik_'.$titikKe] ?? null);
            $rpm = $titik['rpm'] ?? ($spesifikasi['rpm_titik_'.$titikKe] ?? null);
            // Metadata OCR sejajar per-index sama pembacaan — boleh nggak ada
            // (input manual). Divalidasi panjangnya di CalibrationRequest.
            $ocr = array_values($titik['ocr'] ?? []);
            $suhu = array_values($titik['suhu'] ?? []);

            // Dihitung SEBELUM barisnya disusun, karena tiap baris mentah ikut
            // nyimpen standarnya sendiri sekarang. Dulu ini di bawah — waktu
            // standar cuma dipakai buat ngitung, urutannya nggak penting.
            //
            // CalibrationRequest udah validasi standard_id per titik itu ada &
            // masih berlaku — kalau sampe nggak ketemu di sini (standar
            // dihapus di antara validasi & baris ini, atau endpoint lain
            // manggil susunPengukuran tanpa lewat CalibrationRequest),
            // gagal keras. Diam-diam pakai standar default sesi bakal nyimpen
            // hasil hitung yang ngaku dihitung pakai standar yang salah.
            $standarTitik = $standarDefault;

            if (isset($titik['standard_id'])) {
                $standarTitik = $standarPerTitik->get($titik['standard_id']);

                abort_if(
                    $standarTitik === null,
                    422,
                    "Standar acuan titik ke-{$titikKe} nggak ketemu — mungkin baru dihapus.",
                );
            }

            // Centang standar milik BARIS ini, bukan standar default sesi.
            //
            // Bedanya penting waktu lembarnya dibuka lagi: `$standarDefault`
            // kepasang ke semua titik, jadi kalau dia yang disimpen, teknisi
            // bakal lihat semua baris kecentang padahal dia belum milih apa
            // pun per titik.
            $standarBaris = isset($titik['standard_id']) ? $standarTitik?->id : null;

            $pembacaanTerisi = [];
            // Suhu larutan, disaring sejajar sama `$pembacaanTerisi` — bukan
            // seluruh kolom suhu. Rata-ratanya dipakai buat nurunin nilai buffer
            // pada suhu pengukuran, jadi dia harus ngikut baris yang beneran
            // ikut dihitung; baris yang pembacaannya kosong nggak boleh nyeret
            // suhunya ke rata-rata.
            $suhuTerisi = [];

            // Sel kosong di lembar kerja tetap kekirim (sebagai null) supaya
            // nomor pengulangannya nggak geser. Yang disimpen cuma yang keisi.
            foreach (array_values($titik['pembacaan'] ?? []) as $urutan => $nilai) {
                if ($nilai === null || $nilai === '') {
                    continue;
                }

                if (($suhu[$urutan] ?? null) !== null && $suhu[$urutan] !== '') {
                    $suhuTerisi[] = (float) $suhu[$urutan];
                }

                $meta = $ocr[$urutan] ?? null;
                $dariKamera = $meta !== null || $sesiKamera;

                $pembacaan = $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN);
                $pembacaanTerisi[] = $pembacaan;

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => $titik['titik_ukur'],
                    'standard_id' => $standarBaris,
                    'pembacaan' => $pembacaan,
                    'suhu' => $this->bulatkanKolom($suhu[$urutan] ?? null, self::DESIMAL_SUHU),
                    'satuan' => $satuan,
                    // Spindle & RPM milik TITIK, ditulis di tiap barisnya —
                    // pola yang sama kayak `titik_ukur` & `standard_id`. Null
                    // buat semua alat selain Viscometer. Lihat migrasi
                    // 2026_08_18_100000.
                    'spindle' => $spindle,
                    'rpm' => $rpm,
                    'input_source' => $dariKamera ? $sumberKamera : 'manual',
                    'photo_path' => $meta['photo_path'] ?? null,
                    'ocr_confidence' => $meta['confidence'] ?? null,
                    'ocr_raw_text' => $meta['raw_text'] ?? null,
                    // Input manual: yang ngetik manusianya sendiri, langsung
                    // terverifikasi. Hasil AI Vision: kamera cuma mempercepat
                    // input — angkanya WAJIB dikonfirmasi manusia (endpoint
                    // verify) dulu sebelum sesi bisa disetujui.
                    'is_verified' => ! $dariKamera,
                ];
            }

            // As-found (sebelum adjustment) — dokumentasi kondisi alat doang,
            // TIDAK ikut GumCalculator::hitungTitik() di bawah. Selalu manual
            // (belum ada jalur OCR buat state ini) & langsung terverifikasi.
            $suhuSebelum = array_values($titik['suhu_sebelum'] ?? []);

            foreach (array_values($titik['pembacaan_sebelum'] ?? []) as $urutan => $nilai) {
                if ($nilai === null || $nilai === '') {
                    continue;
                }

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    'tahap' => 'sebelum_adjustment',
                    'titik_ukur' => $titik['titik_ukur'],
                    'standard_id' => $standarBaris,
                    'pembacaan' => $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN),
                    'suhu' => $this->bulatkanKolom($suhuSebelum[$urutan] ?? null, self::DESIMAL_SUHU),
                    'satuan' => $satuan,
                    'spindle' => $spindle,
                    'rpm' => $rpm,
                    'input_source' => 'manual',
                    'is_verified' => true,
                ];
            }

            // Titik yang datanya belum cukup TETAP disimpen mentah, cuma nggak
            // dihitung. Ini yang bikin lembar kerja setengah jadi boleh dikirim
            // dari lapangan tanpa maksa sistem ngarang angka: yang nahan bukan
            // tombol kirim, tapi penerbitan sertifikatnya (CalibrationValidator).
            $alasan = $this->alasanBelumBisaDihitung($pembacaanTerisi, $alat, $standarTitik);

            if ($alasan !== null) {
                $belumDihitung[] = ['titik_ke' => $titikKe, 'alasan' => $alasan];

                continue;
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => (float) $titik['titik_ukur'],
                'pembacaan' => $pembacaanTerisi,
                'standard' => $standarTitik,
                // Suhu larutan rata-rata titik ini. Null kalau teknisi nggak
                // ngisi kolom suhu — `hitungTitik()` bakal balik ke nilai
                // nominal yang diketik, sama kayak perilaku sebelumnya.
                'suhu_larutan' => $suhuTerisi === [] ? null : array_sum($suhuTerisi) / count($suhuTerisi),
                // Data per titik yang cuma dimengerti profil alatnya. Isinya
                // dioper apa adanya ke `CalibrationProfile::toleransiTitik()`;
                // profil yang nggak butuh nggak pernah bukanya.
                'konteks' => [
                    'spindle' => $spindle,
                    'rpm' => $rpm,
                    'tk' => $modelVisco,
                    'delta_suhu' => $deltaSuhu,
                    'delta_tekanan' => $deltaTekanan,
                    'mode_tits' => $modeKalibrasi,
                    'tipe_sensor' => $tipeSensor,
                    // Blok tingkat-sesi, dioper apa adanya — Turbidimeter &
                    // Conductivity membaca `resolusi_titik_N` dari sini.
                    // Jalur hitung ulang (`HitungUlangSesi`) sudah mengirimnya
                    // sejak lembar TIDS; tanpa baris ini kedua jalur memberi
                    // budget yang berbeda untuk sesi yang sama.
                    'spesifikasi_alat' => (array) $request->input('spesifikasi_alat', []),
                    // Jenis alat berbasis workbook: versi Lembar Hitung dipilih menurut
                    // tanggal kalibrasi, sama seperti jalur hitung ulang (SiapHitungSesi).
                    ...($this->profil->untukAlat($alat) instanceof ProfilLembarTurunan
                        ? ['tanggal_kalibrasi' => $request->input('tanggal_kalibrasi')]
                        : []),
                ],
            ];
        }

        // Hitungnya baru dikerjain SESUDAH semua titik terkumpul, karena ada
        // alat yang satu titiknya nggak bisa dihitung sendirian: master
        // Spectrophotometer nyusun satu budget per kelompok filter dari STDEV
        // TERBESAR di kelompok itu, jadi tiap titik butuh tahu tetangganya.
        //
        // Profil yang nggak butuh itu balikin null dari `hitungPerGrup()` dan
        // jatuh ke jalur per-titik di bawah — perilakunya persis kayak sebelum
        // hook ini ada.
        // Titik sesi nonaktif keluar SEBELUM dihitung — pembacaannya tetap
        // tersimpan di `$mentah`, cuma tidak ikut rumus (TitikUkurSesi).
        [$siapHitung, $nonaktif] = $this->saringTitikAktif($siapHitung);
        $belumDihitung = [...$belumDihitung, ...$nonaktif];

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        if ($perGrup !== null) {
            $hitungan = $perGrup['hitungan'];
            $belumDihitung = [...$belumDihitung, ...$perGrup['belum_dihitung']];
        } else {
            foreach ($siapHitung as $t) {
                $hitungan[] = $this->gum->hitungTitik(
                    $t['titik_ke'],
                    $t['titik_ukur'],
                    $t['pembacaan'],
                    $alat,
                    $t['standard'],
                    $t['suhu_larutan'],
                    $suhuRuang,
                    $t['konteks'],
                );
            }
        }

        $hitungan = array_map(fn (array $h): array => $this->bulatkanHitungan($h), $hitungan);

        usort($belumDihitung, static fn (array $a, array $b): int => $a['titik_ke'] <=> $b['titik_ke']);

        return ['mentah' => $mentah, 'hitungan' => $hitungan, 'belum_dihitung' => $belumDihitung];
    }

    /**
     * Susun pengukuran ENCLOSURE — tiap titik GRID (9 termokopel × 5 pengulangan
     * + Indikator enclosure), disimpan ke `raw_measurements` dengan sumbu
     * `sensor_ke`/`peran_sensor`, dan dihitung lewat `hitungPerGrup`.
     *
     * Bentuk `measurements[i]`:
     *   - `titik_ukur`   : set point (°C)
     *   - `sensor_grid`  : list `{no, channel?, pembacaan: [..]}` (9 termokopel)
     *   - `indikator`    : list pembacaan Indikator enclosure
     *
     * `tipe_sensor` (Type N/Type K) sesi-level; merk kalibrator dari `standards`.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunGridEnclosure(CalibrationRequest $request, Equipment $alat, ?Standard $standarDefault): array
    {
        $tipeSensor = $request->input('tipe_sensor');
        $mentah = [];
        $siapHitung = [];
        $belumDihitung = [];

        // Angka yang datang dari KAMERA wajib dikonfirmasi manusia sebelum sesi
        // bisa disetujui — sama aturannya dengan sepuluh alat lain (lihat
        // `approve()` yang menolak sesi ber-`is_verified` false).
        //
        // Sebelumnya jalur grid selalu menulis `manual` + `is_verified` true
        // apa pun `input_method`-nya, jadi gerbang verifikasi itu diam-diam
        // nggak pernah aktif buat enclosure. Grid 9×5 justru bentuk lembar yang
        // paling mungkin diisi lewat pemindaian, jadi ini bukan kasus teoretis.
        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        // Nilai yang disimpan di `input_source` kalau metodenya bukan kamera
        // tapi barisnya bawa metadata OCR — persis aturan jalur umum (:1169).
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';

        /*
         * Asal-kamera dihitung PER BARIS, bukan per sesi.
         *
         * Sebelum ini grid cuma punya SATU pintu (`input_method`), dan itu
         * sudah ditulis sebagai kelemahan di `docs/catatan-cabut-ui-pindai.md`
         * §1b. Begitu tiap baris membawa tebakan mesinnya sendiri, baris yang
         * BENERAN dari kamera bisa dikenali walau sesinya tercatat manual —
         * dan baris itulah yang wajib nunggu mata teknisi.
         *
         * Tanpa metadata, hasilnya sama persis dengan perilaku lama.
         */
        $asalKamera = static fn (?array $meta) => $sesiKamera || $meta !== null;

        $terisi = static fn ($v): bool => $v !== null && $v !== '';

        // Set point dianggap terpakai kalau ADA isinya — dari termokopel,
        // dari baris Indikator, MAUPUN dari baris Suhu Ruang.
        //
        // Dulu cuma termokopel yang dicek, dan itu membuang set point yang
        // teknisinya baru sempat mengisi Indikator: `store()`/`update()` sudah
        // menghapus `raw_measurements` lama SEBELUM menyusun yang baru, jadi
        // pembacaan Indikator-nya hilang permanen — bukan sekadar nggak
        // kehitung. Lembar setengah jadi harus tetap bisa disimpan.
        //
        // Suhu Ruang ikut di gerbang ini karena bahayanya PERSIS sama, walau
        // angkanya sendiri nggak ikut ngitung apa pun. Kalau dia nggak dihitung
        // sebagai "ada isinya", set point yang baru terisi baris itu doang
        // kebuang di sini — dan yang kebuang bukan cuma yang barusan dikirim,
        // tapi juga baris lama yang sudah telanjur dihapus di atas.
        $titikTerpakai = array_values(array_filter(
            $request->input('measurements', []),
            static fn (array $t): bool => collect($t['sensor_grid'] ?? [])
                ->flatMap(static fn (array $s): array => array_values($s['pembacaan'] ?? []))
                ->contains($terisi)
                || collect($t['indikator'] ?? [])->contains($terisi)
                || collect($t['suhu_ruang'] ?? [])->contains($terisi),
        ));

        foreach ($titikTerpakai as $index => $titik) {
            $titikKe = $index + 1;
            $setpoint = (float) $titik['titik_ukur'];

            $sensorGrid = [];

            foreach (array_values($titik['sensor_grid'] ?? []) as $sensor) {
                $no = (int) ($sensor['no'] ?? 0);
                $kanal = isset($sensor['channel']) ? (int) $sensor['channel'] : null;

                $terisi = [];
                // Sejajar indeks sama `pembacaan` baris ini — bukan sama
                // seluruh set point. Lihat `measurements.*.sensor_grid.*.ocr`.
                $ocrSensor = array_values($sensor['ocr'] ?? []);

                foreach (array_values($sensor['pembacaan'] ?? []) as $urutan => $nilai) {
                    if ($nilai === null || $nilai === '') {
                        continue;
                    }

                    $meta = $ocrSensor[$urutan] ?? null;
                    $dariKamera = $asalKamera($meta);

                    $pembacaan = $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN);
                    $terisi[] = $pembacaan;

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $no,
                        'peran_sensor' => 'termokopel',
                        // Kanal recorder ikut disimpan: koreksi meter recorder
                        // dibaca per kanal, jadi tanpa ini sesi tersimpan nggak
                        // bisa dihitung ulang.
                        'channel' => $kanal,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $setpoint,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => $pembacaan,
                        'satuan' => $alat->satuan,
                        'input_source' => $dariKamera ? $sumberKamera : 'manual',
                        'ocr_confidence' => $meta['confidence'] ?? null,
                        'ocr_raw_text' => $meta['raw_text'] ?? null,
                        'is_verified' => ! $dariKamera,
                    ];
                }

                if ($terisi !== []) {
                    $sensorGrid[] = ['no' => $no, 'channel' => $kanal, 'pembacaan' => $terisi];
                }
            }

            // Indikator enclosure — satu kanal, sensor_ke null.
            $indikator = [];
            $ocrIndikator = array_values($titik['indikator_ocr'] ?? []);

            foreach (array_values($titik['indikator'] ?? []) as $urutan => $nilai) {
                if ($nilai === null || $nilai === '') {
                    continue;
                }

                $meta = $ocrIndikator[$urutan] ?? null;
                $dariKamera = $asalKamera($meta);

                $pembacaan = $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN);
                $indikator[] = $pembacaan;

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    'sensor_ke' => null,
                    'peran_sensor' => 'indikator',
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => $setpoint,
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => $pembacaan,
                    'satuan' => $alat->satuan,
                    'input_source' => $dariKamera ? $sumberKamera : 'manual',
                    'ocr_confidence' => $meta['confidence'] ?? null,
                    'ocr_raw_text' => $meta['raw_text'] ?? null,
                    'is_verified' => ! $dariKamera,
                ];
            }

            // Baris Suhu Ruang — dicatat mentah, berhenti di situ.
            $ocrSuhuRuang = array_values($titik['suhu_ruang_ocr'] ?? []);

            foreach (array_values($titik['suhu_ruang'] ?? []) as $urutan => $nilai) {
                if ($nilai === null || $nilai === '') {
                    continue;
                }

                $meta = $ocrSuhuRuang[$urutan] ?? null;
                $dariKamera = $asalKamera($meta);

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    'sensor_ke' => null,
                    'peran_sensor' => 'suhu_ruang',
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => $setpoint,
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN),
                    'satuan' => $alat->satuan,
                    'input_source' => $dariKamera ? $sumberKamera : 'manual',
                    'ocr_confidence' => $meta['confidence'] ?? null,
                    'ocr_raw_text' => $meta['raw_text'] ?? null,
                    'is_verified' => ! $dariKamera,
                ];
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $setpoint,
                'pembacaan' => [],
                'standard' => $standarDefault,
                // `suhu_ruang` SENGAJA nggak ikut ke sini. `konteks` itu yang
                // dibaca kalkulator, dan baris ini nol konsumen di master —
                // memasukkannya berarti mengarang pengaruh yang di kertas
                // aslinya nggak ada. Dia berhenti di `$mentah`, dan itu memang
                // seluruh tugasnya: tercatat, bukan terhitung.
                'konteks' => [
                    'tipe_sensor' => $tipeSensor,
                    'sensor_grid' => $sensorGrid,
                    'indikator' => $indikator,
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            // Dibulatkan ke presisi kolom `uncertainty_calculations` SEBELUM
            // dipulangkan — sama seperti jalur per-titik. Tanpa ini `preview`
            // memulangkan angka presisi penuh sementara yang tersimpan sudah
            // dibulatkan kolom `decimal`, dan dua angka beda untuk satu
            // pengukuran itu temuan audit buat lab terakreditasi.
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => [...$belumDihitung, ...($perGrup['belum_dihitung'] ?? [])],
        ];
    }

    /**
     * Susun pengukuran alat ber-PASANGAN deret — Thermocouple, Termometer
     * Gelas, Thermohygrometer.
     *
     * Bentuk `measurements[i]`:
     *   - `titik_ukur`  : set point (°C / %RH)
     *   - `standar`     : list 5 pembacaan probe standar
     *   - `uut`         : list 5 pembacaan UUT
     *   - `no_probe`    : No. Termokopel baris ini (Thermocouple; opsional)
     *   - `parameter`   : `suhu` / `kelembaban` (Thermohygro; default `suhu`)
     *
     * Dua deret disimpan ke `raw_measurements` lewat sumbu `peran_sensor` yang
     * sudah ada sejak enclosure — `standar` / `uut`. Nomor probe menumpang
     * `sensor_ke`, kolom yang artinya memang "pembacaan ini milik sensor yang
     * mana"; jadi tidak ada kolom baru sama sekali di tabel pengukuran.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    /**
     * Jalur simpan lembar **Timbangan** — tujuh blok, dan cuma satu di
     * antaranya yang jadi baris titik di sertifikat.
     *
     * ## Yang masuk `raw_measurements`, dan yang tidak
     *
     * Blok **Accuracy** per titik: empat pembacaan (`z1`, `m`, `m_aksen`,
     * `z2`) plus sampai enam nominal anak timbangan, dibedakan lewat
     * `peran_sensor` — sumbu yang sudah ada sejak Enclosure. **Nol kolom baru.**
     *
     * Lima blok tingkat-SESI (Repeatability, Loading Influence, Hysterisis,
     * Scale Observation, Effect of Tare) masuk `spesifikasi_alat`: kelimanya
     * satu per sesi, bukan per titik, jadi tidak punya `titik_ke` sama sekali.
     * Memaksakan `titik_ke = 0` bikin jalur hitung ulang — yang mengelompokkan
     * baris per `titik_ke` — melihatnya sebagai titik hantu, dan tiap sesi
     * Timbangan bakal melaporkan satu titik gagal yang tidak pernah ada di
     * sertifikatnya. Batas yang menempel di pilihan ini ditulis di
     * `App\Support\TimbanganMentah`.
     *
     * ## Nominal disimpan sebagai baris, bukan JSON
     *
     * Enam slot Mass 1..6 punya `sensor_ke`-nya sendiri karena **urutannya
     * mengikat**: slot pertama dapat `ci` = 10 di varian substitusi dan jadi
     * satu-satunya sumber `u` standar. Ditumpuk jadi JSON, urutan itu cuma
     * dijamin oleh kebiasaan; sebagai baris ber-`sensor_ke` dia bisa diurut
     * ulang dan diaudit satu per satu.
     *
     * @return array{mentah: list<array<string, mixed>>, siap_hitung: list<array<string, mixed>>, belum_dihitung: list<array<string, mixed>>}
     */
    /**
     * Empat pembacaan satu titik Timbangan, dari kunci bernama ATAU dari deret
     * `pembacaan` menurut posisinya.
     *
     * ## Kenapa ada dua jalan masuk
     *
     * Kunci bernama (`z1`, `m`, `m_aksen`, `z2`) itu bentuk kontraknya, dan
     * itu yang dipakai seeder & test. Tapi HP menggambar keempatnya sebagai
     * **empat kolom pengulangan** — bentuk yang sudah dipakai dua puluh lembar
     * lain — dan jalur kirim generiknya memulangkan satu deret `pembacaan`
     * berisi empat angka, urut seperti kolomnya.
     *
     * Menyuruh HP menamai keempatnya berarti menaruh kosakata Timbangan
     * (`m_aksen`) di layar yang menggambar dua puluh lembar; urutan kolomnya
     * sendiri sudah dipatok bentuk lembar (`pengulangan_arah`: z, m, m', z'),
     * jadi posisi sudah cukup untuk memetakannya di sini.
     *
     * Yang bernama MENANG kalau ada. Deret yang lebih pendek dari empat
     * mengisi sebanyak yang ada — teknisi yang baru sempat mengisi dua kotak
     * tidak boleh kehilangan dua-duanya.
     *
     * @param  array<string, mixed>  $titik
     * @return array<string, mixed>
     */
    private static function bacaanTimbangan(array $titik): array
    {
        $deret = array_values((array) ($titik['pembacaan'] ?? []));
        $hasil = [];

        foreach (TimbanganMentah::PERAN_PEMBACAAN as $i => $peran) {
            $hasil[$peran] = $titik[$peran] ?? ($deret[$i] ?? null);
        }

        return $hasil;
    }

    private function susunBlokTimbangan(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $dariKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberInput = $dariKamera ? $metodeInput : 'manual';

        $adaIsinya = static fn ($v): bool => $v !== null && $v !== '';
        $satuan = (string) ($alat->satuan ?? 'kg');

        // Titik dianggap terpakai kalau SALAH SATU dari empat pembacaannya ada
        // isinya. Kalau cuma `m` yang dicek, titik yang teknisinya baru sempat
        // mengisi kolom nol akan kebuang — dan yang kebuang bukan cuma yang
        // barusan dikirim, tapi juga baris lama yang sudah telanjur dihapus
        // `store()`/`update()` sebelum penyusunan ini jalan. Kelas kegagalan
        // yang persis sama sudah kejadian di jalur pasangan standar/UUT.
        $titikTerpakai = array_values(array_filter(
            (array) $request->input('measurements', []),
            static function (array $t) use ($adaIsinya): bool {
                foreach (self::bacaanTimbangan($t) as $nilai) {
                    if ($adaIsinya($nilai)) {
                        return true;
                    }
                }

                return collect($t['nominal'] ?? [])->contains($adaIsinya);
            },
        ));

        foreach ($titikTerpakai as $index => $titik) {
            $titikKe = $index + 1;

            // `titik_ukur` diisi JUMLAH NOMINAL, bukan massa konvensionalnya.
            // Yang konvensional lahir dari tabel anak timbangan waktu dihitung,
            // dan tabelnya bisa berubah begitu keping dikalibrasi ulang —
            // menyimpannya di sini bikin dua angka yang mengaku mewakili hal
            // yang sama, dan yang satu diam-diam basi.
            $nominal = array_values(array_filter(
                (array) ($titik['nominal'] ?? []),
                $adaIsinya,
            ));

            $titikUkur = array_sum(array_map('floatval', $nominal));

            foreach ($nominal as $slot => $nilai) {
                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $slot + 1,
                    'sensor_ke' => $slot + 1,
                    'peran_sensor' => TimbanganMentah::PERAN_NOMINAL,
                    'titik_ukur' => $titikUkur,
                    'pembacaan' => (float) $nilai,
                    'satuan' => $satuan,
                    'standard_id' => $standarDefault?->id,
                    'input_source' => $sumberInput,
                    'is_verified' => ! $dariKamera,
                ];
            }

            $baca = [];
            $terbaca = self::bacaanTimbangan($titik);

            foreach (TimbanganMentah::PERAN_PEMBACAAN as $peran) {
                if (! $adaIsinya($terbaca[$peran] ?? null)) {
                    continue;
                }

                $baca[$peran] = (float) $terbaca[$peran];

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => 1,
                    'sensor_ke' => null,
                    'peran_sensor' => $peran,
                    'titik_ukur' => $titikUkur,
                    'pembacaan' => (float) $terbaca[$peran],
                    'satuan' => $satuan,
                    'standard_id' => $standarDefault?->id,
                    'input_source' => $sumberInput,
                    'is_verified' => ! $dariKamera,
                ];
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $titikUkur,
                // Kosong, dan itu disengaja: bentuk ini nggak punya deret datar.
                // Meratakan empat pembacaan yang artinya beda-beda jadi satu
                // deret bikin `pembacaan` campur aduk antara nol & berbeban.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'standard_id' => $standarDefault?->id,
                'satuan' => $satuan,
                'suhu' => null,
                'konteks' => [
                    'nominal' => array_map('floatval', $nominal),
                    ...$baca,
                    'spesifikasi_alat' => (array) $request->input('spesifikasi_alat', []),
                ],
            ];
        }

        // Titik sesi nonaktif keluar SEBELUM dihitung (TitikUkurSesi).
        [$siapHitung, $nonaktif] = $this->saringTitikAktif($siapHitung);
        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);
        $perGrup['belum_dihitung'] = [...($perGrup['belum_dihitung'] ?? []), ...$nonaktif];

        return [
            'mentah' => $mentah,
            // Dibulatkan ke presisi kolom `uncertainty_calculations` SEBELUM
            // dipulangkan — sama seperti dua jalur lain. Tanpa ini `preview`
            // memulangkan angka presisi penuh sementara yang tersimpan sudah
            // dibulatkan kolom `decimal`, dan dua angka beda untuk satu
            // pengukuran itu temuan audit buat lab terakreditasi.
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    /**
     * Susun pengukuran lembar **Timer/Stopwatch**: dua deret waktu per titik.
     *
     * Tiap ulangan boleh dikirim dua bentuk, dan dua-duanya diterima:
     *
     *  - **objek** `{jam, menit, detik, milidetik}` — bentuk yang dipakai HP,
     *    sepadan dengan empat kotak `J M S 0.001S` di lembar masternya; dan
     *  - **angka** — total milidetik, buat pemanggil yang sudah menjumlahkan
     *    sendiri (mis. seeder & test).
     *
     * Yang disimpan selalu satu angka: total milidetik. Pemisahan jam/menit/
     * detik cuma cara stopwatch menampilkan waktu, bukan empat besaran yang
     * berbeda — dan menyimpannya terpisah berarti empat baris `raw_measurements`
     * per ulangan yang tidak satu pun berdiri sendiri.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array<string, mixed>>}
     */
    private function susunBlokWaktu(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';
        // Asal-kamera per BARIS — aturan & alasannya sama dengan jalur lain.
        $asalKamera = static fn (?array $meta) => $sesiKamera || $meta !== null;

        $adaIsinya = static fn ($v): bool => $v !== null && $v !== '' && $v !== [];

        // Set point dianggap terpakai kalau SALAH SATU sisinya ada isinya.
        // Kalau cuma satu sisi yang dicek, set point yang teknisinya baru sempat
        // mengisi sisi standar akan kebuang — berikut baris lamanya yang sudah
        // telanjur dihapus `store()`/`update()` sebelum penyusunan ini jalan.
        $titikTerpakai = array_values(array_filter(
            (array) $request->input('measurements', []),
            static fn (array $t): bool => collect($t['standar'] ?? [])->contains($adaIsinya)
                || collect($t['uut'] ?? [])->contains($adaIsinya),
        ));

        foreach ($titikTerpakai as $index => $titik) {
            $titikKe = $index + 1;
            $setpoint = (float) $titik['titik_ukur'];
            $deret = [];

            foreach ([WaktuMentah::PERAN_STANDAR => 'standar', WaktuMentah::PERAN_UUT => 'uut'] as $peran => $kunci) {
                $terisi = [];
                $ocrPeran = array_values((array) ($titik[$kunci.'_ocr'] ?? []));

                foreach (array_values((array) ($titik[$kunci] ?? [])) as $urutan => $nilai) {
                    $ms = $this->waktuKeMilidetik($nilai);

                    if ($ms === null) {
                        continue;
                    }

                    $meta = $ocrPeran[$urutan] ?? null;
                    $dariKamera = $asalKamera($meta);
                    $tebakanMs = $this->tebakanWaktuKeMilidetik($meta, $nilai);

                    $terisi[] = $ms;

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        // Nomor ULANGAN, bukan nomor sensor. `WaktuMentah`
                        // memasangkan standar ke-i dengan UUT ke-i lewat kolom
                        // ini, dan pasangan yang tertukar menggeser koreksi
                        // tanpa satu pun error.
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $setpoint,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => $ms,
                        // Yang tersimpan milidetik; kolom sertifikatnya detik.
                        // Satuannya ditulis apa adanya supaya angka mentahnya
                        // bisa diadu langsung ke sel workbook waktu ada sengketa.
                        'satuan' => WaktuMentah::SATUAN,
                        'input_source' => $dariKamera ? $sumberKamera : 'manual',
                        /*
                         * Yang disimpan penunjukan hasil SUSUN, bukan teks satu
                         * kotak — karena yang diukur memang penunjukannya, dan
                         * itu yang jadi `pembacaan`. Disusun pakai
                         * `waktuKeMilidetik` yang SAMA dengan nilai finalnya,
                         * jadi yang diadu nanti benar-benar "penunjukan yang
                         * dilihat kamera" lawan "penunjukan yang dikirim
                         * teknisi" — bukan dua besaran yang beda.
                         *
                         * Konsekuensi yang ditanggung sadar: teks mentah
                         * per-kotaknya nggak ikut tersimpan. Kolomnya cuma
                         * satu, dan menyimpan salah satu kotak berarti memilih
                         * satu dari empat tanpa alasan.
                         */
                        'ocr_raw_text' => $tebakanMs === null ? null : (string) $tebakanMs,
                        'ocr_confidence' => $this->keyakinanTerlemah($meta),
                        'is_verified' => ! $dariKamera,
                    ];
                }

                $deret[$peran] = $terisi;
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $setpoint,
                // Jalur datar TIDAK dipakai alat ini; dikosongkan supaya kalau
                // suatu saat ada yang membacanya, yang keluar kosong — bukan
                // separuh data yang kelihatan lengkap.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    WaktuMentah::PERAN_STANDAR => $deret[WaktuMentah::PERAN_STANDAR],
                    WaktuMentah::PERAN_UUT => $deret[WaktuMentah::PERAN_UUT],
                    'spesifikasi_alat' => (array) $request->input('spesifikasi_alat', []),
                ],
            ];
        }

        // Titik sesi nonaktif keluar SEBELUM dihitung (TitikUkurSesi).
        [$siapHitung, $nonaktif] = $this->saringTitikAktif($siapHitung);
        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);
        $perGrup['belum_dihitung'] = [...($perGrup['belum_dihitung'] ?? []), ...$nonaktif];

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    /**
     * Susun sesi **Micrometer**: sebelas titik ber-nominal PRA-CETAK, lima
     * pembacaan tiap titik.
     *
     * ## Tumpukan balok ukur DITURUNKAN, bukan dikirim HP
     *
     * Kertas lembar kerja (`SIDIK-FM-CAL-0522.{A,B,C,D}_Rev.1`) cuma mencetak
     * nominal totalnya; tumpukan keping yang membentuknya ditentukan Instruksi
     * Kerja. Jadi yang dikirim HP cuma pembacaannya, dan tumpukannya diambil
     * dari varian di sini lalu ikut disimpan ke `raw_measurements`.
     *
     * Disimpan, bukan dibaca ulang dari tabel waktu menghitung: kalau set balok
     * ukur lab berganti tahun depan, sesi lama harus tetap menghitung ulang
     * dengan keping yang BENAR-BENAR dipakai waktu itu. Alasan yang sama
     * dengan snapshot sertifikat.
     *
     * ## Satuan dikonversi SEKALI, di sini
     *
     * Yang tersimpan selalu milimeter, walau alatnya berskala inch. Master
     * menyimpan penunjukan dalam satuan alat lalu mengalikannya 25,4 di dalam
     * rumus, dan itulah yang melahirkan sesi 0-25 mm yang koreksinya terbit
     * −61 mm. Nominal balok ukur TIDAK ikut dikonversi — sertifikatnya memang
     * selalu mm.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokMicrometer(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];
        $belumDipetakan = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';
        $asalKamera = static fn (?array $meta) => $sesiKamera || $meta !== null;

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = (array) ($spek[MicrometerMentah::KUNCI_SESI] ?? []);

        // Satuan ALAT, dipakai buat mengubah penunjukan ke mm SAAT DIHITUNG —
        // bukan saat disimpan. Yang tersimpan angka mentah yang diketik
        // teknisi, dan `raw_measurements.satuan` menyebutkan satuannya.
        // Alasannya di [MicrometerMentah::keMm]: mengonversi di ujung masuk
        // tidak idempoten, dan jalur draft mengalikannya lagi tiap simpan.
        $satuanAlat = (string) ($blok['satuan'] ?? 'mm');

        $tabel = new TabelStandarMicrometer;
        $varian = $tabel->pitaCmc((float) ($blok['kapasitas_mm'] ?? $alat->range_max ?? 0));

        $suhuRata = MicrometerMentah::rataSuhuRuang(
            $request->input('suhu_awal'),
            $request->input('suhu_akhir'),
        );

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;
            $bawaan = $varian['titik'][$index] ?? null;

            // Titik di luar sebelas baris kertas dibuang — bukan disimpan
            // sebagai titik ke-12 yang tidak punya nominal. Bentuk lembar
            // mengunci barisnya (`titik_bisa_diubah = false`), jadi kelebihan
            // baris cuma bisa datang dari payload yang salah bentuk.
            if ($bawaan === null) {
                continue;
            }

            $nominalCetak = (float) $bawaan['nominal_cetak_mm'];

            // Baris dipetakan lewat POSISI, dan itu cuma benar selama HP
            // mengirim kesebelas barisnya utuh dan berurutan. Hari ini memang
            // begitu (`TitikState.siapKirim` true buat tiap baris ber-set
            // point, termasuk yang belum disentuh), tapi itu jaminan yang
            // hidup di repo LAIN.
            //
            // Kalau suatu saat HP membuang baris kosong, seluruh baris
            // sesudahnya bergeser satu: pembacaan yang diambil di 35,3 mm
            // tersimpan sebagai titik 31,0 mm, koreksinya meleset ~4 mm, dan
            // tidak ada satu pun error di kedua sisi. Sertifikatnya terbit
            // dengan angka yang kelihatan wajar di nominal yang salah.
            //
            // Jadi `titik_ukur` kiriman HP dipakai sebagai PEMERIKSA: dia tidak
            // menentukan nominalnya (varian tetap yang menang — lihat
            // `test_nominal_dari_varian_menang_atas_yang_dikirim_hp`), tapi
            // kalau dia menunjuk baris yang berbeda jauh, pemetaannya sudah
            // salah dan titiknya ditolak dengan alasan yang kebaca.
            //
            // Ambangnya longgar (0,05 mm) supaya pembulatan HP tidak pernah
            // menolak titik yang benar: dua nominal pra-cetak yang paling
            // berdekatan pun terpisah 1,7 mm.
            $dikirim = $titik['titik_ukur'] ?? null;

            if (is_numeric($dikirim) && abs((float) $dikirim - $nominalCetak) > 0.05) {
                $belumDipetakan[] = [
                    'titik_ke' => $titikKe,
                    'alasan' => sprintf(
                        'Baris ke-%d mengirim nominal %s mm, tapi baris itu di kertas %s mm. '
                        .'Urutan baris tidak cocok dengan lembarnya — titik tidak disimpan '
                        .'supaya pembacaannya tidak mendarat di nominal yang salah.',
                        $titikKe,
                        rtrim(rtrim(number_format((float) $dikirim, 4, ',', '.'), '0'), ','),
                        rtrim(rtrim(number_format($nominalCetak, 4, ',', '.'), '0'), ','),
                    ),
                ];

                continue;
            }
            $tumpukan = array_map('floatval', $bawaan['tumpukan_mm']);

            // Titik NOL (nominal 0,0 mm — rahang tertutup, baris pertama varian A)
            // tersimpan di tabel varian dengan tumpukan KOSONG, dan tumpukan
            // kosong terbaca "tidak ada keping sama sekali": titiknya ditolak
            // dengan alasan "nominal tidak ada di tabel standar" dan lenyap dari
            // sertifikat. `MicrometerCalculator::totalNominal()` sudah menyatakan
            // nominal 0 sah (total nol), jadi titik nol dikirim sebagai SATU slot
            // bernilai 0 — dan tersimpan sebagai baris balok ber-pembacaan 0, supaya
            // jalur hitung ulang menyusun titik yang sama.
            if ($tumpukan === [] && $nominalCetak === 0.0) {
                $tumpukan = [0.0];
            }

            $pembacaan = [];

            // Kunci `pembacaan`/`ocr` yang DATAR, sama seperti dua puluh empat
            // lembar lain — bukan kosakata `mikro_*` sendiri.
            //
            // `mikro_pembacaan` sempat dipakai di sini, dan itu tidak pernah
            // menerima satu angka pun: HP menyusun tabel satu-kolom lewat jalur
            // datarnya (`TitikState.toSubmission()` membaca kolom `pembacaan`),
            // jadi seluruh isian teknisi mendarat di `pembacaan` sementara sisi
            // ini menengok kunci yang tidak pernah ada. Yang tersimpan NOL baris
            // dan nol hitungan, tanpa satu pun error di kedua sisi. Ketahuan
            // waktu payload HP-nya diadu ke sini, bukan waktu ada test merah.
            //
            // `mikro_pembacaan` tetap hidup sebagai `peran_sensor` di
            // `raw_measurements` — di situ dia memang membedakan deret
            // pembacaan dari nominal balok ukur.
            $ocrPeran = array_values((array) ($titik['ocr'] ?? []));

            foreach (array_values((array) ($titik['pembacaan'] ?? [])) as $urutan => $nilai) {
                if (! is_numeric($nilai)) {
                    continue;
                }

                $meta = $ocrPeran[$urutan] ?? null;
                $dariKamera = $asalKamera($meta);
                // Yang DIHITUNG mm; yang DISIMPAN mentah + satuannya.
                $pembacaan[] = MicrometerMentah::keMm($nilai, $satuanAlat);

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    'sensor_ke' => $urutan + 1,
                    'peran_sensor' => MicrometerMentah::PERAN_PEMBACAAN,
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => $nominalCetak,
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => (float) $nilai,
                    'satuan' => $satuanAlat,
                    'input_source' => $dariKamera ? $sumberKamera : 'manual',
                    'ocr_raw_text' => $meta['raw_text'] ?? null,
                    'ocr_confidence' => $this->keyakinanTerlemah($meta),
                    'is_verified' => ! $dariKamera,
                ];
            }

            // Titik yang belum diisi sama sekali tidak menyimpan tumpukannya
            // juga: baris balok ukur tanpa satu pun pembacaan melahirkan titik
            // yang "ada" di database tapi tidak punya angka, dan itu tercetak
            // di sertifikat sebagai baris kosong yang kelihatan seperti data
            // hilang.
            if ($pembacaan === []) {
                continue;
            }

            foreach ($tumpukan as $urutan => $nominal) {
                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    'sensor_ke' => $urutan + 1,
                    'peran_sensor' => MicrometerMentah::PERAN_BALOK,
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => $nominalCetak,
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => $nominal,
                    'satuan' => MicrometerMentah::SATUAN_BALOK,
                    // Diturunkan server dari varian kertas, bukan diketik
                    // teknisi maupun dibaca kamera.
                    'input_source' => 'manual',
                    'is_verified' => true,
                ];
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $nominalCetak,
                // Jalur datar TIDAK dipakai alat ini; dikosongkan supaya kalau
                // suatu saat ada yang membacanya, yang keluar kosong — bukan
                // separuh data yang kelihatan lengkap.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    MicrometerMentah::PERAN_BALOK => $tumpukan,
                    MicrometerMentah::PERAN_PEMBACAAN => $pembacaan,
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                    'suhu_ruang_rata' => $suhuRata,
                ],
            ];
        }

        // Titik sesi nonaktif keluar SEBELUM dihitung (TitikUkurSesi).
        [$siapHitung, $nonaktif] = $this->saringTitikAktif($siapHitung);
        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);
        $perGrup['belum_dihitung'] = [...($perGrup['belum_dihitung'] ?? []), ...$nonaktif];

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => [...$belumDipetakan, ...($perGrup['belum_dihitung'] ?? [])],
        ];
    }

    /**
     * Susun sesi **Height Gauge**: sepuluh titik ber-nominal PRA-CETAK, tiga
     * pembacaan tiap titik.
     *
     * ## Nominal Caliper Checker DITURUNKAN, bukan dikirim HP
     *
     * Kesepuluh nominalnya ditentukan Instruksi Kerja dan sama persis dengan
     * sepuluh baris tabel Outside `Std_CaliperCek`. Jadi yang dikirim HP cuma
     * pembacaannya, dan nominalnya diambil dari tabel di sini lalu ikut
     * disimpan ke `raw_measurements`.
     *
     * Disimpan, bukan dibaca ulang dari tabel waktu menghitung: kalau lab
     * mengirim sertifikat Caliper Checker baru tahun depan, sesi lama harus
     * tetap menghitung ulang dengan nominal yang BENAR-BENAR dipakai waktu itu.
     * Alasan yang sama dengan snapshot sertifikat.
     *
     * ## Satuan TIDAK dikonversi di sini
     *
     * Yang tersimpan angka MENTAH yang diketik teknisi, berikut satuannya di
     * `raw_measurements.satuan`; yang mengubahnya ke mm
     * [HeightGaugeMentah::keMm] waktu dipakai menghitung. Mengonversi di ujung
     * masuk tidak idempoten, dan jalur draft mengalikannya lagi tiap simpan —
     * bug nyata yang sudah terjadi di Micrometer (1 inch jadi 645,16 mm pada
     * simpanan kedua). Slot nominal memang selalu mm dan disimpan begitu.
     *
     * ## Dua blok tingkat-SESI lewat jalur lain
     *
     * Paralelisme dan blok Evaluation TIDAK disusun di sini — keduanya bukan
     * titik ukur. Mereka ikut apa adanya lewat `spesifikasi_alat` ke `konteks`,
     * dan `CalibrationRequest` yang meratakan bentuk tabel HP-nya. Memaksanya
     * jadi `titik_ke` melahirkan titik hantu yang selalu gagal hitung ulang.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokHeightGauge(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];
        $belumDipetakan = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';
        $asalKamera = static fn (?array $meta) => $sesiKamera || $meta !== null;

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = (array) ($spek[HeightGaugeMentah::KUNCI_SESI] ?? []);

        // Satuan ALAT, dipakai buat mengubah penunjukan ke mm SAAT DIHITUNG —
        // bukan saat disimpan. Lihat docblock.
        $satuanAlat = (string) ($blok['satuan'] ?? 'mm');

        $nominalCetak = (new TabelStandarHeightGauge)->titikPraCetak();

        $suhuRata = HeightGaugeMentah::rataSuhuRuang(
            $request->input('suhu_awal'),
            $request->input('suhu_akhir'),
        );

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;
            $bawaan = $nominalCetak[$index] ?? null;

            // Titik di luar sepuluh baris lembar dibuang — bukan disimpan
            // sebagai titik ke-11 yang tidak punya nominal. Bentuk lembar
            // mengunci barisnya (`titik_bisa_diubah = false`), jadi kelebihan
            // baris cuma bisa datang dari payload yang salah bentuk.
            if ($bawaan === null) {
                continue;
            }

            // Baris dipetakan lewat POSISI, dan itu cuma benar selama HP
            // mengirim kesepuluh barisnya utuh dan berurutan. Kalau suatu saat
            // HP membuang baris kosong, seluruh baris sesudahnya bergeser satu:
            // pembacaan yang diambil di 300 mm tersimpan sebagai titik 200 mm,
            // koreksinya meleset ~100 mm, dan tidak ada satu pun error di kedua
            // sisi.
            //
            // Jadi `titik_ukur` kiriman HP dipakai sebagai PEMERIKSA: dia tidak
            // menentukan nominalnya (tabel standar tetap yang menang), tapi
            // kalau dia menunjuk baris yang berbeda jauh, pemetaannya sudah
            // salah dan titiknya ditolak dengan alasan yang kebaca.
            //
            // Ambangnya longgar (0,05 mm) supaya pembulatan HP tidak pernah
            // menolak titik yang benar: dua nominal pra-cetak yang paling
            // berdekatan pun terpisah 25 mm.
            $dikirim = $titik['titik_ukur'] ?? null;

            if (is_numeric($dikirim) && abs((float) $dikirim - $bawaan) > 0.05) {
                $belumDipetakan[] = [
                    'titik_ke' => $titikKe,
                    'alasan' => sprintf(
                        'Baris ke-%d mengirim nominal %s mm, tapi baris itu di lembar %s mm. '
                        .'Urutan baris tidak cocok dengan lembarnya — titik tidak disimpan '
                        .'supaya pembacaannya tidak mendarat di nominal yang salah.',
                        $titikKe,
                        rtrim(rtrim(number_format((float) $dikirim, 4, ',', '.'), '0'), ','),
                        rtrim(rtrim(number_format($bawaan, 4, ',', '.'), '0'), ','),
                    ),
                ];

                continue;
            }

            $pembacaan = [];

            // Kunci `pembacaan`/`ocr` yang DATAR, sama seperti dua puluh lima
            // lembar lain — bukan kosakata `hg_*` sendiri. HP menyusun tabel
            // satu-kolom lewat jalur datarnya (`TitikState.toSubmission()`
            // membaca kolom `pembacaan`), jadi sisi yang menengok kosakata
            // sendiri tidak akan pernah menerima satu angka pun — dan yang
            // tersimpan NOL baris, tanpa satu pun error di kedua sisi. Sudah
            // kejadian di Micrometer.
            //
            // `hg_pembacaan` tetap hidup sebagai `peran_sensor` di
            // `raw_measurements` — di situ dia memang membedakan deret
            // pembacaan dari slot nominal.
            $ocrPeran = array_values((array) ($titik['ocr'] ?? []));

            foreach (array_values((array) ($titik['pembacaan'] ?? [])) as $urutan => $nilai) {
                if (! is_numeric($nilai)) {
                    continue;
                }

                $meta = $ocrPeran[$urutan] ?? null;
                $dariKamera = $asalKamera($meta);
                // Yang DIHITUNG mm; yang DISIMPAN mentah + satuannya.
                $pembacaan[] = HeightGaugeMentah::keMm($nilai, $satuanAlat);

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    'sensor_ke' => $urutan + 1,
                    'peran_sensor' => HeightGaugeMentah::PERAN_PEMBACAAN,
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => $bawaan,
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => (float) $nilai,
                    'satuan' => $satuanAlat,
                    'input_source' => $dariKamera ? $sumberKamera : 'manual',
                    'ocr_raw_text' => $meta['raw_text'] ?? null,
                    'ocr_confidence' => $this->keyakinanTerlemah($meta),
                    'is_verified' => ! $dariKamera,
                ];
            }

            // Titik yang belum diisi sama sekali tidak menyimpan nominalnya
            // juga: baris nominal tanpa satu pun pembacaan melahirkan titik yang
            // "ada" di database tapi tidak punya angka, dan itu tercetak di
            // sertifikat sebagai baris kosong yang kelihatan seperti data hilang.
            if ($pembacaan === []) {
                continue;
            }

            $mentah[] = [
                'titik_ke' => $titikKe,
                'pembacaan_ke' => 1,
                'sensor_ke' => 1,
                'peran_sensor' => HeightGaugeMentah::PERAN_NOMINAL,
                'tahap' => 'sesudah_adjustment',
                'titik_ukur' => $bawaan,
                'standard_id' => $standarDefault?->id,
                'pembacaan' => $bawaan,
                // SELALU mm — nominalnya nilai sertifikat Caliper Checker, dan
                // sertifikat itu terbit dalam mm apa pun skala alat pelanggan.
                'satuan' => HeightGaugeMentah::SATUAN_NOMINAL,
                // Diturunkan server dari tabel standar, bukan diketik teknisi
                // maupun dibaca kamera.
                'input_source' => 'manual',
                'is_verified' => true,
            ];

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $bawaan,
                // Jalur datar TIDAK dipakai alat ini; dikosongkan supaya kalau
                // suatu saat ada yang membacanya, yang keluar kosong — bukan
                // separuh data yang kelihatan lengkap.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    HeightGaugeMentah::PERAN_NOMINAL => [$bawaan],
                    HeightGaugeMentah::PERAN_PEMBACAAN => $pembacaan,
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                    'suhu_ruang_rata' => $suhuRata,
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => [...$belumDipetakan, ...($perGrup['belum_dihitung'] ?? [])],
        ];
    }

    /**
     * Lembar **Dial Indicator** — tumpukan balok ukur + enam penunjukan per
     * titik; blok Evaluation lewat `spesifikasi_alat`.
     *
     * Yang tersimpan angka MENTAH + satuannya (`DialIndicatorMentah::keMm` yang
     * mengonversi saat dihitung); keping balok selalu mm. Titik yang tidak
     * diisi sama sekali dilewati tanpa menggeser nomor titik sesudahnya — nomor
     * titik = posisi baris, supaya baris 7 di layar tetap titik 7 di sertifikat.
     *
     * Keping di luar daftar Gauge Block terkalibrasi TETAP disimpan (teknisi
     * bisa membetulkannya lewat draft), tapi titiknya pulang di `belum_dihitung`
     * dengan alasan yang menyebut kepingnya — lihat `DialIndicatorCalculator`.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    /**
     * Lembar GAYA: empat tabel posisi yang barisnya SINKRON.
     *
     * HP mengirimnya lewat `simpan_ke` bernama (`measurements[].gaya_pos_0`
     * dan seterusnya), jadi keempat deret sampai ke sini TERPISAH — dan itu
     * memang yang dibutuhkan: `peran_sensor` per baris mentah adalah satu-satunya
     * tempat posisi itu tersimpan, dan `GayaMentah::dari()` membacanya balik
     * waktu sesi dihitung ulang.
     *
     * ## Yang digabung, dan yang TIDAK
     *
     * Untuk budget, keduabelas bacaan satu titik digabung jadi satu deret:
     * rata-rata, simpangan baku, RSD, dan RRPE semuanya lahir dari dua belas
     * angka itu bersama-sama. Jadi urutan posisinya tidak mengubah angka.
     *
     * Yang TIDAK boleh digabung: penyimpanannya. Baris mentah tetap membawa
     * `peran_sensor` posisinya masing-masing, karena tanpa itu lembar yang
     * dibuka ulang tidak tahu angka mana milik kotak mana — dan teknisi yang
     * mengoreksi satu bacaan mengoreksi kotak yang salah.
     *
     * `sensor_ke` menyimpan nomor REPLIKAT (1..3), bukan nomor kotak global.
     * Bersama `peran_sensor` itu sudah menentukan kotaknya secara unik, dan
     * angka yang kecil lebih mudah dibaca waktu baris mentahnya diperiksa
     * manusia.
     */
    /**
     * Lembar TEKANAN: dua tabel (UP & DOWN) yang barisnya SINKRON.
     *
     * HP mengirim lewat `simpan_ke` bernama (`measurements[].tekanan_up` /
     * `measurements[].tekanan_down`), dan keduanya disimpan TERPISAH per
     * `peran_sensor` — arah adalah satu-satunya tempat pasangan UP/DOWN
     * tersimpan, dan histeresis per pengulangan (`up[i] − down[i]`) tercetak di
     * sertifikat. `sensor_ke` = nomor pengulangan 1..3, supaya pasangan ke-i
     * tetap pasangan ke-i waktu dibaca balik `TekananMentah::dari()`.
     *
     * Titik yang tidak diisi sama sekali dilewati tanpa menggeser nomor titik
     * sesudahnya — nomor titik = posisi baris.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokTekanan(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = (array) ($spek[TekananMentah::KUNCI_SESI] ?? []);
        $satuan = (string) ($blok['satuan'] ?? ($alat->satuan ?? ''));

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;
            $nominal = $titik['titik_ukur'] ?? null;
            $deret = [TekananMentah::PERAN_UP => [], TekananMentah::PERAN_DOWN => []];

            foreach (TekananMentah::PERAN_SEMUA as $peran) {
                foreach (array_values((array) ($titik[$peran] ?? [])) as $urutan => $nilai) {
                    if (! is_numeric($nilai)) {
                        continue;
                    }

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $nominal === null ? null : (float) $nominal,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => (float) $nilai,
                        'satuan' => $satuan,
                        'input_source' => $sesiKamera ? $metodeInput : 'manual',
                        'is_verified' => ! $sesiKamera,
                    ];

                    $deret[$peran][] = (float) $nilai;
                }
            }

            if ($deret[TekananMentah::PERAN_UP] === [] && $deret[TekananMentah::PERAN_DOWN] === []) {
                continue;
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $nominal === null ? null : (float) $nominal,
                'pembacaan' => [],
                'standard' => $standarDefault,
                'konteks' => [
                    TekananMentah::KONTEKS_UP => $deret[TekananMentah::PERAN_UP],
                    TekananMentah::KONTEKS_DOWN => $deret[TekananMentah::PERAN_DOWN],
                    'spesifikasi_alat' => $spek,
                    'suhu_awal' => $request->input('suhu_awal'),
                    'suhu_akhir' => $request->input('suhu_akhir'),
                ],
            ];
        }

        // Titik sesi nonaktif keluar SEBELUM dihitung (TitikUkurSesi).
        [$siapHitung, $nonaktif] = $this->saringTitikAktif($siapHitung);
        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);
        $perGrup['belum_dihitung'] = [...($perGrup['belum_dihitung'] ?? []), ...$nonaktif];

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    /**
     * Lembar PISTON VOLUME: tabel massa kumulatif (M0..M10) dan tabel suhu air
     * yang barisnya sinkron — baris ke-n keduanya titik yang sama (1 untuk
     * volume tetap; MIN/MID/MAX graduated).
     *
     * `sensor_ke` kumulatif = indeks M (0..10), BUKAN nomor kotak 1..11:
     * `PistonVolumeMentah::dari()` mengurutkan balik per `sensor_ke`, dan M0
     * yang tersimpan sebagai 1 menggeser seluruh selisih satu langkah.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokPiston(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $spek = (array) $request->input('spesifikasi_alat', []);
        $satuanAlat = (string) (($spek[PistonVolumeMentah::KUNCI_SESI]['satuan'] ?? null) ?: ($alat->satuan ?? 'ml'));

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;
            $nominal = $titik['titik_ukur'] ?? null;
            $deret = [PistonVolumeMentah::PERAN_KUMULATIF => [], PistonVolumeMentah::PERAN_SUHU_AIR => []];

            foreach ([PistonVolumeMentah::PERAN_KUMULATIF => [0, 'g'], PistonVolumeMentah::PERAN_SUHU_AIR => [1, '°C']] as $peran => [$awal, $satuan]) {
                foreach (array_values((array) ($titik[$peran] ?? [])) as $urutan => $nilai) {
                    if (! is_numeric($nilai)) {
                        continue;
                    }

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + $awal,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $nominal === null ? null : (float) $nominal,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => (float) $nilai,
                        'satuan' => $satuan,
                        'input_source' => $sesiKamera ? $metodeInput : 'manual',
                        'is_verified' => ! $sesiKamera,
                    ];

                    // Kumulatif berkunci indeks M, sama dengan `sensor_ke` di
                    // atas dan dengan `PistonVolumeMentah::dari()`: kotak kosong
                    // harus tetap kelihatan sebagai celah, bukan dirapatkan.
                    if ($peran === PistonVolumeMentah::PERAN_KUMULATIF) {
                        $deret[$peran][$urutan] = (float) $nilai;
                    } else {
                        $deret[$peran][] = (float) $nilai;
                    }
                }
            }

            if ($deret[PistonVolumeMentah::PERAN_KUMULATIF] === [] && $deret[PistonVolumeMentah::PERAN_SUHU_AIR] === []) {
                continue;
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $nominal === null ? null : (float) $nominal,
                'pembacaan' => [],
                'standard' => $standarDefault,
                'konteks' => [
                    PistonVolumeMentah::KONTEKS_KUMULATIF => $deret[PistonVolumeMentah::PERAN_KUMULATIF],
                    PistonVolumeMentah::KONTEKS_SUHU_AIR => $deret[PistonVolumeMentah::PERAN_SUHU_AIR],
                    'spesifikasi_alat' => $spek,
                    'satuan_alat' => $satuanAlat,
                    'suhu_awal' => $request->input('suhu_awal'),
                    'suhu_akhir' => $request->input('suhu_akhir'),
                    'kelembaban_awal' => $request->input('kelembaban_awal'),
                    'kelembaban_akhir' => $request->input('kelembaban_akhir'),
                    'tekanan_awal' => $request->input('tekanan_awal'),
                    'tekanan_akhir' => $request->input('tekanan_akhir'),
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    private function susunBlokGaya(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = (array) ($spek[GayaMentah::KUNCI_SESI] ?? []);
        $satuan = (string) ($blok['satuan'] ?? ($alat->satuan ?? ''));

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;
            $nominal = $titik['titik_ukur'] ?? null;
            $semuaBacaan = [];

            // Deret milik PROFIL alatnya: empat posisi untuk UTM/Load Cell,
            // UP/DOWN untuk Proving Ring. Dulu `PERAN_POSISI` untuk ketiganya,
            // jadi Proving Ring tersimpan tanpa satu bacaan pun. Dijaga
            // `GayaDariHpTest`.
            $profilGaya = $this->profil->untukAlat($alat);
            $peranBacaan = $profilGaya instanceof GayaProfile
                ? $profilGaya->peranBacaan()
                : GayaMentah::PERAN_POSISI;

            foreach ($peranBacaan as $peran) {
                foreach (array_values((array) ($titik[$peran] ?? [])) as $urutan => $nilai) {
                    if (! is_numeric($nilai)) {
                        continue;
                    }

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $nominal === null ? null : (float) $nominal,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => (float) $nilai,
                        'satuan' => $satuan,
                        'input_source' => $sesiKamera ? $metodeInput : 'manual',
                        'is_verified' => ! $sesiKamera,
                    ];

                    $semuaBacaan[] = (float) $nilai;
                }
            }

            if ($semuaBacaan === []) {
                continue;
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $nominal === null ? null : (float) $nominal,
                // Jalur datar TIDAK dipakai alat ini.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'konteks' => [
                    'bacaan' => $semuaBacaan,
                    'spesifikasi_alat' => $spek,
                    'suhu_awal' => $request->input('suhu_awal'),
                    'suhu_akhir' => $request->input('suhu_akhir'),
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    private function susunBlokDialIndicator(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = (array) ($spek[DialIndicatorMentah::KUNCI_SESI] ?? []);
        $satuanAlat = (string) ($blok['satuan'] ?? 'mm');

        $suhuRata = DialIndicatorMentah::rataSuhuRuang(
            $request->input('suhu_awal'),
            $request->input('suhu_akhir'),
        );

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;
            $keping = DialIndicatorMentah::deretAngka($titik['nominal'] ?? []);
            $ocr = array_values((array) ($titik['ocr'] ?? []));
            $pembacaan = [];

            foreach (array_values((array) ($titik['pembacaan'] ?? [])) as $urutan => $nilai) {
                if (! is_numeric($nilai)) {
                    continue;
                }

                $meta = $ocr[$urutan] ?? null;
                $dariKamera = $sesiKamera || $meta !== null;
                $pembacaan[] = DialIndicatorMentah::keMm($nilai, $satuanAlat);

                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $urutan + 1,
                    // Posisi kotak (1..3 UP, 4..6 DOWN) — dipertahankan walau
                    // ada kotak kosong di tengah, supaya arahnya tetap terbaca.
                    'sensor_ke' => $urutan + 1,
                    'peran_sensor' => DialIndicatorMentah::PERAN_PEMBACAAN,
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => array_sum($keping),
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => (float) $nilai,
                    'satuan' => $satuanAlat,
                    'input_source' => $dariKamera ? $sumberKamera : 'manual',
                    'ocr_raw_text' => $meta['raw_text'] ?? null,
                    'ocr_confidence' => $this->keyakinanTerlemah($meta),
                    'is_verified' => ! $dariKamera,
                ];
            }

            if ($pembacaan === [] && $keping === []) {
                continue;
            }

            foreach ($keping as $slot => $nominal) {
                $mentah[] = [
                    'titik_ke' => $titikKe,
                    'pembacaan_ke' => $slot + 1,
                    'sensor_ke' => $slot + 1,
                    'peran_sensor' => DialIndicatorMentah::PERAN_BALOK,
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => array_sum($keping),
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => $nominal,
                    'satuan' => DialIndicatorMentah::SATUAN_BALOK,
                    'input_source' => 'manual',
                    'is_verified' => true,
                ];
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => array_sum($keping),
                // Jalur datar TIDAK dipakai alat ini — lihat `susunBlokHeightGauge`.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    DialIndicatorMentah::PERAN_BALOK => $keping,
                    DialIndicatorMentah::PERAN_PEMBACAAN => $pembacaan,
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                    'suhu_ruang_rata' => $suhuRata,
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    /**
     * Lembar **Jangka Sorong** — tiga tabel titik per baris payload, plus blok
     * tingkat-sesi (kedua Evaluation, kesejajaran) lewat `spesifikasi_alat`.
     *
     * Nominal tiap baris diturunkan server dari `JangkaSorongProfile::barisPraCetak()`
     * — satu sumber dengan bentuk lembarnya — dan DISIMPAN ke `raw_measurements`,
     * supaya sesi lama menghitung ulang dengan nominal yang benar-benar dipakai.
     * Satuan tidak dikonversi di sini (tidak idempoten di jalur draft).
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokJangkaSorong(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];
        $belumDipetakan = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberInput = $sesiKamera ? $metodeInput : 'manual';

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = (array) ($spek[JangkaSorongMentah::KUNCI_SESI] ?? []);
        $satuanAlat = (string) ($blok['satuan'] ?? 'mm');

        $profil = $this->profil->untukAlat($alat);
        $praCetak = [];

        foreach (JangkaSorongMentah::GRUP as $grup) {
            $praCetak[$grup] = $profil instanceof JangkaSorongProfile ? $profil->barisPraCetak($grup) : [];
        }

        $suhuRata = JangkaSorongMentah::rataSuhuRuang(
            $request->input('suhu_awal'),
            $request->input('suhu_akhir'),
        );

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            foreach (JangkaSorongMentah::GRUP as $grup) {
                $baris = $praCetak[$grup][$index] ?? null;
                $deret = $titik['js_'.$grup] ?? null;

                // Baris di luar lembar dibuang — `titik_bisa_diubah = false`.
                if (! is_array($deret) || $baris === null) {
                    continue;
                }

                $titikKe = JangkaSorongMentah::OFFSET_TITIK[$grup] + $index + 1;
                $nominal = $baris['nominal'];
                $titikUkur = array_sum($nominal);

                // `titik_ukur` kiriman HP = baris OUTSIDE (tabel pertama), jadi dia
                // cuma memeriksa pemetaan Outside — pembacaan yang mendarat di
                // nominal yang salah ditolak, bukan disimpan.
                if ($grup === 'outside' && is_numeric($titik['titik_ukur'] ?? null)
                    && abs((float) $titik['titik_ukur'] - $titikUkur) > 0.05) {
                    $belumDipetakan[] = [
                        'titik_ke' => $titikKe,
                        'alasan' => sprintf(
                            'Baris ke-%d mengirim nominal %s mm, tapi baris itu di tabel Outside %s mm. '
                            .'Urutan baris tidak cocok dengan lembarnya — titik tidak disimpan.',
                            $index + 1, (string) $titik['titik_ukur'], (string) $titikUkur,
                        ),
                    ];

                    continue;
                }

                $pembacaan = [];

                foreach (array_values($deret) as $urutan => $nilai) {
                    if (! is_numeric($nilai)) {
                        continue;
                    }

                    $pembacaan[] = JangkaSorongMentah::keMm($nilai, $satuanAlat);
                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => JangkaSorongMentah::peranPembacaan($grup),
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $titikUkur,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => (float) $nilai,
                        'satuan' => $satuanAlat,
                        'input_source' => $sumberInput,
                        'is_verified' => ! $sesiKamera,
                    ];
                }

                // Baris tanpa pembacaan tidak menyimpan nominalnya — caliper
                // 150 mm memang cuma memakai sebagian baris pra-cetak.
                if ($pembacaan === []) {
                    continue;
                }

                foreach ($nominal as $slot => $n) {
                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $slot + 1,
                        'sensor_ke' => $slot + 1,
                        'peran_sensor' => JangkaSorongMentah::peranNominal($grup),
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $titikUkur,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => $n,
                        'satuan' => JangkaSorongMentah::SATUAN_NOMINAL,
                        'input_source' => 'manual',
                        'is_verified' => true,
                    ];
                }

                $siapHitung[] = [
                    'titik_ke' => $titikKe,
                    'titik_ukur' => $titikUkur,
                    'pembacaan' => [],
                    'standard' => $standarDefault,
                    'suhu_larutan' => null,
                    'konteks' => [
                        JangkaSorongMentah::KONTEKS_GRUP => $grup,
                        JangkaSorongMentah::KONTEKS_NOMINAL => $nominal,
                        JangkaSorongMentah::KONTEKS_PEMBACAAN => $pembacaan,
                        'spesifikasi_alat' => $spek,
                        'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                        'suhu_ruang_rata' => $suhuRata,
                    ],
                ];
            }
        }

        $perGrup = $profil->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => [...$belumDipetakan, ...($perGrup['belum_dihitung'] ?? [])],
        ];
    }

    /**
     * Susun sesi **Hydrometer**: tiap titik skala DUA deret — tiga kali timbang
     * (gram) dan tiga kali baca suhu air (°C).
     *
     * ## Yang disimpan angka MENTAH, bukan yang sudah dikonversi
     *
     * `titik_ukur` ikut satuan densitas yang dipilih teknisi (`g/ml` atau
     * `kg/m3`) dan disimpan apa adanya, berikut satuannya di
     * `raw_measurements.satuan`. Yang mengubahnya ke g/ml
     * [HydrometerMentah::keGramPerMl] waktu dipakai menghitung.
     *
     * Alasannya sama dengan [MicrometerMentah::keMm]: mengonversi di ujung
     * masuk TIDAK idempoten. Teknisi menyimpan draft dalam kg/m3 (1000 →
     * tersimpan 1), membuka lagi lembarnya, menyimpan lagi — HP mengirim
     * kembali angka yang dia terima, jadi dikali 0,001 lagi. Nol error di
     * seluruh jalur, dan titik skalanya mengecil seribu kali tiap simpan.
     *
     * ## Titik BISA ditambah teknisi
     *
     * Beda dari Micrometer & Height Gauge yang nominalnya dipatok kertas:
     * kertas hydrometer membiarkan `Point of Calibration` kosong untuk diisi,
     * jadi tidak ada nominal pra-cetak yang bisa dipakai memeriksa pemetaan
     * baris. Yang menjaganya di sini sinkronisasi dua tabel: titik yang
     * mengirim massa tanpa suhu (atau sebaliknya) DITOLAK, bukan dihitung
     * separuh.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokHydrometer(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];
        $belumDipetakan = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberInput = $sesiKamera ? $metodeInput : 'manual';

        $spek = (array) $request->input('spesifikasi_alat', []);
        $deret = [
            HydrometerMentah::PERAN_MASSA => HydrometerMentah::SATUAN_MASSA,
            HydrometerMentah::PERAN_SUHU => '°C',
        ];

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;

            // Lembar master menyediakan LIMA kolom `Point of Calibration`
            // (`'INPUT DATA'!G40:K40`), dan budget ketidakpastiannya disusun
            // satu blok per kolom — sheet `NILAI U95%` memang berhenti di lima
            // blok. Titik ke-6 dan seterusnya tidak punya blok budget di
            // master mana pun, jadi ditolak dengan alasan yang kebaca alih-alih
            // diterbitkan dengan budget yang dikarang.
            //
            // Ditegakkan DI SINI, bukan lewat kunci bentuk lembar: kontrak
            // lembar kerja HP tidak punya batas jumlah titik, dan mengirimkan
            // kunci yang tidak dibaca klien berarti batasnya cuma ada di atas
            // kertas.
            if ($titikKe > HydrometerProfile::TITIK_MAKS) {
                $belumDipetakan[] = [
                    'titik_ke' => $titikKe,
                    'alasan' => sprintf(
                        'Lembar Hydrometer paling banyak %d titik skala — lembar master cuma punya %d '
                        .'blok budget ketidakpastian. Titik ke-%d tidak disimpan.',
                        HydrometerProfile::TITIK_MAKS,
                        HydrometerProfile::TITIK_MAKS,
                        $titikKe,
                    ),
                ];

                continue;
            }

            $terkumpul = [];

            foreach ($deret as $peran => $satuan) {
                $terkumpul[$peran] = array_values(array_filter(
                    (array) ($titik[$peran] ?? []),
                    static fn ($x): bool => is_numeric($x),
                ));
            }

            // Baris yang sama sekali kosong dilewati tanpa suara — teknisi
            // memang boleh menyisakan kolom `Point of Calibration` yang belum
            // dipakai, dan lembar ini menyediakan lima.
            if ($terkumpul[HydrometerMentah::PERAN_MASSA] === []
                && $terkumpul[HydrometerMentah::PERAN_SUHU] === []) {
                continue;
            }

            $n = TabelStandarHydrometer::PENGULANGAN;

            // Dua tabel yang TIDAK sinkron ditolak di sini, sebelum satu baris
            // pun tersimpan. Menyimpan yang terisi saja berarti sesi tersimpan
            // membawa titik yang massanya ada dan suhunya tidak — dan jalur
            // hitung ulang cuma bisa melaporkannya sebagai "belum dihitung",
            // setiap kali, selamanya.
            if (count($terkumpul[HydrometerMentah::PERAN_MASSA]) !== $n
                || count($terkumpul[HydrometerMentah::PERAN_SUHU]) !== $n) {
                $belumDipetakan[] = [
                    'titik_ke' => $titikKe,
                    'alasan' => sprintf(
                        'Titik ke-%d butuh tepat %d kali timbang DAN %d kali baca suhu; yang terkirim '
                        .'%d massa & %d suhu. Kedua tabel lembar Hydrometer harus sinkron kolom per '
                        .'kolom — titik tidak disimpan supaya tidak ada densitas yang lahir dari '
                        .'separuh data.',
                        $titikKe, $n, $n,
                        count($terkumpul[HydrometerMentah::PERAN_MASSA]),
                        count($terkumpul[HydrometerMentah::PERAN_SUHU]),
                    ),
                ];

                continue;
            }

            $titikUkur = (float) ($titik['titik_ukur'] ?? 0.0);

            foreach ($terkumpul as $peran => $nilai) {
                foreach ($nilai as $urutan => $angka) {
                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $titikUkur,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => (float) $angka,
                        'satuan' => $deret[$peran],
                        'input_source' => $sumberInput,
                        'is_verified' => ! $sesiKamera,
                    ];
                }
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $titikUkur,
                // Jalur datar TIDAK dipakai alat ini; dikosongkan supaya kalau
                // suatu saat ada yang membacanya, yang keluar kosong — bukan
                // separuh data yang kelihatan lengkap.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    HydrometerMentah::KONTEKS_MASSA => array_map(
                        'floatval',
                        $terkumpul[HydrometerMentah::PERAN_MASSA],
                    ),
                    HydrometerMentah::KONTEKS_SUHU => array_map(
                        'floatval',
                        $terkumpul[HydrometerMentah::PERAN_SUHU],
                    ),
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                    // Kondisi lingkungan ikut konteks, bukan dibaca dari relasi
                    // sesi: jalur simpan belum punya sesi tersimpan waktu ini
                    // jalan, dan profil yang menengok relasi cuma benar di jalur
                    // hitung ulang. Tekanan WAJIB — densitas udara lahir darinya.
                    'suhu_awal' => $request->input('suhu_awal'),
                    'suhu_akhir' => $request->input('suhu_akhir'),
                    'kelembaban_awal' => $request->input('kelembaban_awal'),
                    'kelembaban_akhir' => $request->input('kelembaban_akhir'),
                    'tekanan_awal' => $request->input('tekanan_awal'),
                    'tekanan_akhir' => $request->input('tekanan_akhir'),
                ],
            ];
        }

        // Satuan densitasnya TIDAK dibaca di sini: titik skala dikonversi ke
        // g/ml di dalam profil (`HydrometerProfile::hitungPerGrup()`), dari
        // `spesifikasi_alat.hydrometer.satuan_densitas` yang ikut tersimpan di
        // sesi. Yang masuk `raw_measurements` tetap angka mentah yang diketik
        // teknisi.
        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => [...$belumDipetakan, ...($perGrup['belum_dihitung'] ?? [])],
        ];
    }

    /**
     * Susun sesi **Volumetric Glassware**: tiap titik TIGA deret × tiga
     * ulangan — berat wadah kosong (g), berat wadah berisi air (g), dan suhu
     * air suling (°C). Satu jalur untuk keenam alat; beda keluarga (Fixed satu
     * titik, Graduated sampai lima) cuma di batas titik dan di profilnya.
     *
     * Yang disimpan angka MENTAH yang diketik teknisi. Koreksi suhu, densitas,
     * dan V20 lahir di profil — idempoten di jalur draft, dan jalur hitung
     * ulang (`VolumetricGlasswareMentah`) membaca baris yang sama persis.
     *
     * Tiga tabel yang tidak sinkron (deret yang bukan tepat tiga angka)
     * DITOLAK sebelum satu baris pun tersimpan — menyimpan separuhnya
     * melahirkan titik yang selamanya "belum dihitung" di jalur hitung ulang.
     * Pengecualian: suhu air Labu Ukur & Pipet Volume (Rev.7) boleh enam —
     * awal & akhir tiap ulangan, `sensor_ke` 1..6 — asal keenam kotaknya terisi.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokVolumetric(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $profil = $this->profil->untukAlat($alat);
        $batas = VolumetricGlasswareCalculator::TITIK_MAKS[$profil->keluarga()];
        $n = VolumetricGlasswareMentah::PENGULANGAN;
        // Suhu air: 3, atau 6 (awal & akhir tiap ulangan) untuk profil Rev.7.
        $nSuhu = $profil->jumlahBacaanSuhuDiterima();

        $mentah = [];
        $siapHitung = [];
        $belumDipetakan = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberInput = $sesiKamera ? $metodeInput : 'manual';

        $spek = (array) $request->input('spesifikasi_alat', []);
        $deret = [
            VolumetricGlasswareMentah::PERAN_KOSONG => VolumetricGlasswareMentah::SATUAN_MASSA,
            VolumetricGlasswareMentah::PERAN_ISI => VolumetricGlasswareMentah::SATUAN_MASSA,
            VolumetricGlasswareMentah::PERAN_SUHU => VolumetricGlasswareMentah::SATUAN_SUHU,
        ];

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;

            $terkumpul = [];
            foreach ($deret as $peran => $satuan) {
                $terkumpul[$peran] = array_values(array_filter(
                    (array) ($titik[$peran] ?? []),
                    static fn ($x): bool => is_numeric($x),
                ));
            }

            // Baris yang seluruhnya kosong dilewati tanpa suara — lembar
            // Graduated menyediakan lima titik, dan titik 4–5 boleh tidak dipakai.
            if (array_merge(...array_values($terkumpul)) === []) {
                continue;
            }

            // Batas ditegakkan DI SINI: kontrak lembar kerja HP tidak punya
            // batas jumlah titik. Fixed = satu nominal; Graduated = lima kolom
            // `Point` di `INPUT DATA` master.
            if ($titikKe > $batas) {
                $belumDipetakan[] = [
                    'titik_ke' => $titikKe,
                    'alasan' => sprintf(
                        'Lembar %s paling banyak %d titik. Titik ke-%d tidak disimpan.',
                        $profil->namaAlatKemampuan(), $batas, $titikKe,
                    ),
                ];

                continue;
            }

            // Enam kotak suhu (lembar Rev.7) ditafsir per POSISI, bukan
            // dirapatkan: kotak null dibuang di atas, jadi [X1 awal, X1 akhir,
            // X2 awal, null, null, null] akan terbaca sebagai tiga ulangan
            // yang salah tempat — tanpa error. Awal saja (kotak 1, 3, 5) = satu
            // bacaan per ulangan, jalur tiga bacaan lama.
            $kotakSuhu = (array) ($titik[VolumetricGlasswareMentah::PERAN_SUHU] ?? []);
            $kurangSuhu = [];
            if (count($kotakSuhu) === VolumetricGlasswareCalculator::BACAAN_SUHU_AWAL_AKHIR
                && in_array(VolumetricGlasswareCalculator::BACAAN_SUHU_AWAL_AKHIR, $nSuhu, true)) {
                $tafsir = VolumetricGlasswareMentah::tafsirKotakSuhu($kotakSuhu);
                $terkumpul[VolumetricGlasswareMentah::PERAN_SUHU] = $tafsir['bacaan'];
                $kurangSuhu = $tafsir['kurang'];
            }

            $jumlah = array_map('count', $terkumpul);
            $jumlahSuhu = $jumlah[VolumetricGlasswareMentah::PERAN_SUHU];

            if ($kurangSuhu !== []) {
                $belumDipetakan[] = [
                    'titik_ke' => $titikKe,
                    'alasan' => sprintf(
                        'Titik ke-%d: suhu air %s belum diisi — lengkapi keenam kotak, atau isi kotak Awal '
                        .'saja (X1, X2, X3 Awal) untuk satu bacaan per ulangan. Titik tidak disimpan supaya '
                        .'tidak ada volume yang lahir dari separuh data.',
                        $titikKe, implode(', ', $kurangSuhu),
                    ),
                ];

                continue;
            }

            if ($jumlah[VolumetricGlasswareMentah::PERAN_KOSONG] !== $n
                || $jumlah[VolumetricGlasswareMentah::PERAN_ISI] !== $n
                || ! in_array($jumlahSuhu, $nSuhu, true)) {
                $belumDipetakan[] = [
                    'titik_ke' => $titikKe,
                    'alasan' => sprintf(
                        'Titik ke-%d butuh tepat %d berat kosong, %d berat isi, DAN %s suhu; yang terkirim '
                        .'%d, %d, dan %d. Ketiga tabel harus sinkron kolom per kolom — titik tidak disimpan '
                        .'supaya tidak ada volume yang lahir dari separuh data.',
                        $titikKe, $n, $n,
                        count($nSuhu) === 1 ? (string) $nSuhu[0] : implode(' atau ', $nSuhu).' (enam = awal & akhir tiap ulangan)',
                        $jumlah[VolumetricGlasswareMentah::PERAN_KOSONG],
                        $jumlah[VolumetricGlasswareMentah::PERAN_ISI],
                        $jumlahSuhu,
                    ),
                ];

                continue;
            }

            $titikUkur = (float) ($titik['titik_ukur'] ?? 0.0);

            foreach ($terkumpul as $peran => $nilai) {
                foreach ($nilai as $urutan => $angka) {
                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $titikUkur,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => (float) $angka,
                        'satuan' => $deret[$peran],
                        'input_source' => $sumberInput,
                        'is_verified' => ! $sesiKamera,
                    ];
                }
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $titikUkur,
                // Jalur datar TIDAK dipakai alat ini — lihat susunBlokHydrometer.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    VolumetricGlasswareMentah::KONTEKS_KOSONG => array_map('floatval', $terkumpul[VolumetricGlasswareMentah::PERAN_KOSONG]),
                    VolumetricGlasswareMentah::KONTEKS_ISI => array_map('floatval', $terkumpul[VolumetricGlasswareMentah::PERAN_ISI]),
                    VolumetricGlasswareMentah::KONTEKS_SUHU => array_map('floatval', $terkumpul[VolumetricGlasswareMentah::PERAN_SUHU]),
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                    // Dari request, bukan relasi sesi — sesinya belum tersimpan
                    // waktu jalur ini jalan. Tekanan WAJIB: densitas udara.
                    'suhu_awal' => $request->input('suhu_awal'),
                    'suhu_akhir' => $request->input('suhu_akhir'),
                    'kelembaban_awal' => $request->input('kelembaban_awal'),
                    'kelembaban_akhir' => $request->input('kelembaban_akhir'),
                    'tekanan_awal' => $request->input('tekanan_awal'),
                    'tekanan_akhir' => $request->input('tekanan_akhir'),
                ],
            ];
        }

        // Graduated: budget-nya SATU untuk semua titik (MAX massa, MAX ρ air,
        // rata-rata semua suhu). Titik yang ditolak di atas berarti budget
        // dari titik sisanya — U yang tercetak bergantung pada titik mana yang
        // kebetulan diketik benar. Seluruh titik ditahan; mentahnya tetap
        // tersimpan supaya teknisi tinggal melengkapi yang kurang.
        if ($profil->keluarga() === VolumetricGlasswareCalculator::KELUARGA_GRADUATED && $belumDipetakan !== []) {
            return [
                'mentah' => $mentah,
                'hitungan' => [],
                'belum_dihitung' => [
                    ...$belumDipetakan,
                    ...array_map(static fn (array $t): array => [
                        'titik_ke' => $t['titik_ke'],
                        'alasan' => sprintf(
                            'Titik ke-%d ditahan: budget alat berskala satu untuk semua titik, dan titik lain '
                            .'di sesi ini ditolak.', $t['titik_ke'],
                        ),
                    ], $siapHitung),
                ],
            ];
        }

        $perGrup = $profil->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => [...$belumDipetakan, ...($perGrup['belum_dihitung'] ?? [])],
        ];
    }

    /**
     * Lembar **Sieve Mesh** — opening dari `spesifikasi_alat.sieve.opening`
     * (sudah diratakan `CalibrationRequest::bakukanBlokSieve()` jadi
     * `[{no, warp, weft, kawat}]`) ditulis jadi tiga grup `raw_measurements`.
     *
     * Satuan tidak dikonversi di sini (tidak idempoten di jalur draft). Nomor
     * opening dari posisinya, bukan urutan terisi: opening yang kosong dilewati
     * TANPA menggeser nomor sesudahnya — opening 1..6 sumber komponen
     * pengulangan, dan lembar yang opening ke-3-nya kosong wajib ditahan dengan
     * alasan kebaca, bukan diam-diam memakai opening ke-7.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokSieve(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $metodeInput = (string) $request->string('input_method', 'manual');
        $dariKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = SieveMentah::blokSesi($spek);
        $satuan = $blok['satuan'] ?? 'mm';

        // `titik_ukur` baris = nominal PARAMETER, sama dengan `SieveSeeder`:
        // warp/weft = ukuran sieve, kawat = Ø preferred Tabel MPE.
        $mpe = ($blok['nominal'] ?? null) !== null
            ? (new TabelStandarSieve)->barisMpe((float) $blok['nominal'], $satuan)
            : null;
        $nominalPeran = [
            SieveMentah::PERAN_WARP => (float) ($mpe['ukuran_mm'] ?? $blok['nominal'] ?? 0),
            SieveMentah::PERAN_WEFT => (float) ($mpe['ukuran_mm'] ?? $blok['nominal'] ?? 0),
            SieveMentah::PERAN_KAWAT => is_numeric($mpe['kawat_preferred_mm'] ?? null)
                ? (float) $mpe['kawat_preferred_mm']
                : (float) ($blok['nominal'] ?? 0),
        ];

        $deret = array_fill_keys(SieveMentah::PERAN_URUT, []);
        $mentahOpening = (array) (($spek[SieveMentah::KUNCI_SESI] ?? [])['opening'] ?? []);

        foreach ($mentahOpening as $urutan => $o) {
            if (! is_array($o)) {
                continue;
            }

            $no = is_numeric($o['no'] ?? null) ? (int) $o['no'] : $urutan + 1;

            foreach (SieveMentah::PARAMETER as $peran => $parameter) {
                $nilai = $o[$parameter] ?? null;

                if (! is_numeric($nilai)) {
                    continue;
                }

                $deret[$peran][$no] = SieveMentah::keMm($nilai, $satuan);

                $mentah[] = [
                    'titik_ke' => SieveMentah::titikKe($peran),
                    'pembacaan_ke' => $no,
                    'sensor_ke' => $no,
                    'peran_sensor' => $peran,
                    'tahap' => 'sesudah_adjustment',
                    'titik_ukur' => $nominalPeran[$peran],
                    'standard_id' => $standarDefault?->id,
                    'pembacaan' => (float) $nilai,
                    'satuan' => $satuan,
                    'input_source' => $dariKamera ? $metodeInput : 'manual',
                    'is_verified' => ! $dariKamera,
                ];
            }
        }

        $suhuRata = SieveMentah::rataSuhuRuang($request->input('suhu_awal'), $request->input('suhu_akhir'));
        $siapHitung = [];

        foreach (SieveMentah::PERAN_URUT as $peran) {
            // Parameter tanpa satu opening pun tetap dioper: yang menolaknya
            // kalkulator, dengan alasan kebaca — bukan hilang diam-diam.
            $siapHitung[] = [
                'titik_ke' => SieveMentah::titikKe($peran),
                'titik_ukur' => $nominalPeran[$peran],
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    $peran => $deret[$peran],
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                    'suhu_ruang_rata' => $suhuRata,
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    /**
     * Lembar **Flowmeter** — lima deret per titik, plus blok geometri pipa
     * tingkat-sesi.
     *
     * ## Kenapa nilainya DISIMPAN MENTAH
     *
     * Pembacaan disimpan dalam satuan yang diketik teknisi (`m3`, `usg`,
     * `kg/h`, …), dan konversinya baru terjadi di TEMPAT PAKAI
     * (`FlowmeterCalculator::konversi()`). Mengalikan di sini lalu menyimpan
     * hasilnya TIDAK idempoten: jalur draft membuat HP mengirim kembali angka
     * yang dia terima, jadi faktornya kena dua kali dan pembacaan `10 m3` jadi
     * `10.000.000 L` pada simpan kedua. Sudah terbukti di Micrometer.
     *
     * ## Sumbu penyimpanannya
     *
     * `pembacaan_ke` = ULANGAN, `sensor_ke` = DURASI. Pada mode `totalizer`
     * satu ulangan cuma punya satu angka, jadi `sensor_ke` ikut nomor
     * ulangannya. Pada `flowrate` satu ulangan berisi tiga durasi, dan urutan
     * itulah yang menentukan komponen budget ke-9 — lihat
     * `FlowmeterMentah::deretBersarang()`.
     *
     * @return array{mentah: list<array<string, mixed>>, hitungan: list<array<string, mixed>>, belum_dihitung: list<array{titik_ke: int, alasan: string}>}
     */
    private function susunBlokFlowmeter(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';
        $asalKamera = static fn (?array $meta) => $sesiKamera || $meta !== null;
        $adaIsinya = static fn ($v): bool => $v !== null && $v !== '';

        $spek = (array) $request->input('spesifikasi_alat', []);
        $blok = (array) ($spek[FlowmeterMentah::KUNCI_SESI] ?? []);
        $satuanAlat = (string) ($blok['satuan'] ?? '');

        // Deret datar dipetakan seragam: kunci payload = `grup` tabel di
        // bentuk lembar, jadi bentuk lembar dan jalur simpan tidak bisa
        // berselisih diam-diam.
        //
        // Tiga yang terakhir milik varian GRAVIMETRI. Dulu daftar ini cuma
        // memuat empat yang pertama, jadi `flow_berat_isi`/`flow_berat_kosong`/
        // `flow_waktu_menit` yang dikirim HP dibuang tanpa error dan titiknya
        // berhenti di "yang ada 3 dan 0 penimbangan" — dijaga
        // `AlurPenuhFlowmeterGravimetriTest`.
        $deretDatar = [
            FlowmeterMentah::PERAN_STD => $satuanAlat,
            FlowmeterMentah::PERAN_SUHU_AWAL => '°C',
            FlowmeterMentah::PERAN_SUHU_AKHIR => '°C',
            FlowmeterMentah::PERAN_DENSITAS => 'kg/L',
            FlowmeterMentah::PERAN_BERAT_ISI => 'kg',
            FlowmeterMentah::PERAN_BERAT_KOSONG => 'kg',
            FlowmeterMentah::PERAN_WAKTU => 'menit',
        ];

        foreach (array_values((array) $request->input('measurements', [])) as $index => $titik) {
            $titikKe = $index + 1;

            // Satu ulangan bisa berupa ANGKA (totalizer) atau LIST durasi
            // (flowrate). Dua-duanya diterima di sini dan dinormalkan jadi
            // list, supaya satu jalur simpan melayani kedua mode — bentuk
            // lembarnya yang sudah memisahkan keduanya lewat jumlah kolom.
            $uutMentah = array_values((array) ($titik[FlowmeterMentah::PERAN_UUT] ?? []));
            $ocrUut = array_values((array) ($titik[FlowmeterMentah::PERAN_UUT.'_ocr'] ?? []));

            $uut = [];

            foreach ($uutMentah as $ulangan => $isi) {
                $durasi = is_array($isi) ? array_values($isi) : [$isi];
                $terisi = [];

                foreach ($durasi as $ke => $nilai) {
                    if (! $adaIsinya($nilai) || ! is_numeric($nilai)) {
                        continue;
                    }

                    $meta = (is_array($ocrUut[$ulangan] ?? null) && is_array($isi))
                        ? ($ocrUut[$ulangan][$ke] ?? null)
                        : ($ocrUut[$ulangan] ?? null);
                    $dariKamera = $asalKamera($meta);
                    $angka = $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN);
                    $terisi[] = $angka;

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $ulangan + 1,
                        // Durasi ke-berapa dalam ulangan ITU. Pada totalizer
                        // cuma ada satu, jadi dia ikut nomor ulangannya —
                        // `deretBersarang()` mengurut pakai kunci ini, dan
                        // nilai yang sama untuk semua baris membuat urutannya
                        // tidak ditentukan.
                        'sensor_ke' => is_array($isi) ? $ke + 1 : $ulangan + 1,
                        'peran_sensor' => FlowmeterMentah::PERAN_UUT,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => is_numeric($titik['titik_ukur'] ?? null) ? (float) $titik['titik_ukur'] : 0.0,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => $angka,
                        'satuan' => $satuanAlat,
                        'input_source' => $dariKamera ? $sumberKamera : 'manual',
                        'ocr_raw_text' => $meta['raw_text'] ?? null,
                        'ocr_confidence' => $this->keyakinanTerlemah($meta),
                        'is_verified' => ! $dariKamera,
                    ];
                }

                if ($terisi !== []) {
                    $uut[] = $terisi;
                }
            }

            $konteks = [FlowmeterMentah::PERAN_UUT => $uut];

            foreach ($deretDatar as $peran => $satuan) {
                $ocrPeran = array_values((array) ($titik[$peran.'_ocr'] ?? []));
                $nilaiPeran = [];

                foreach (array_values((array) ($titik[$peran] ?? [])) as $urutan => $nilai) {
                    if (! $adaIsinya($nilai) || ! is_numeric($nilai)) {
                        continue;
                    }

                    $meta = $ocrPeran[$urutan] ?? null;
                    $dariKamera = $asalKamera($meta);
                    $angka = $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN);
                    $nilaiPeran[] = $angka;

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => is_numeric($titik['titik_ukur'] ?? null) ? (float) $titik['titik_ukur'] : 0.0,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => $angka,
                        'satuan' => $satuan,
                        'input_source' => $dariKamera ? $sumberKamera : 'manual',
                        'ocr_raw_text' => $meta['raw_text'] ?? null,
                        'ocr_confidence' => $this->keyakinanTerlemah($meta),
                        'is_verified' => ! $dariKamera,
                    ];
                }

                $konteks[$peran] = $nilaiPeran;
            }

            // Titik yang KEDUA sisinya kosong dilewati sepenuhnya — termasuk
            // baris suhu & densitasnya. Titik yang cuma punya suhu tanpa satu
            // pun pembacaan lahir sebagai baris kosong di sertifikat, yang
            // terbaca seperti data hilang.
            if ($uut === []
                && $konteks[FlowmeterMentah::PERAN_STD] === []
                && $konteks[FlowmeterMentah::PERAN_BERAT_ISI] === []) {
                $mentah = array_values(array_filter(
                    $mentah,
                    static fn (array $m): bool => $m['titik_ke'] !== $titikKe,
                ));

                continue;
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => is_numeric($titik['titik_ukur'] ?? null) ? (float) $titik['titik_ukur'] : 0.0,
                // Jalur datar TIDAK dipakai alat ini; dikosongkan supaya kalau
                // suatu saat ada yang membacanya, yang keluar kosong — bukan
                // separuh data yang kelihatan lengkap.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    ...$konteks,
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    /**
     * Anak Timbangan — empat deret ber-peran ABBA per titik.
     *
     * Bentuk payload yang dikirim HP, satu entri per KEPING (bukan per peran):
     *
     * ```json
     * { "titik_ukur": 100, "at_s1": [100.0, 100.0, 100.0],
     *   "at_t1": [99.9999, 99.9999, 99.9999],
     *   "at_t2": [99.9999, 99.9999, 99.9999],
     *   "at_s2": [100.0, 100.0, 100.0] }
     * ```
     *
     * Keempat kunci itu `grup` tabel di bentuk lembar, jadi bentuk lembar dan
     * jalur simpan tidak bisa berselisih diam-diam — pola yang sama dipakai
     * [susunBlokFlowmeter].
     *
     * ## Titik kosong dibuang SEBELUM penomoran
     *
     * `titik_ke` lahir dari urutan entri yang TERPAKAI, bukan dari indeks
     * payload. Kertasnya punya sepuluh baris keping dan satu set anak timbangan
     * jarang mengisi kesepuluhnya; baris yang dilewati tapi tetap memakan satu
     * slot menggeser seluruh titik sesudahnya, dan geseran itu mendarat
     * langsung di sertifikat karena `PerhitunganBuilder` mencetak baris per
     * `titik_ke`.
     *
     * ## Nominal nol TIDAK membuang titiknya
     *
     * Saringannya melihat ada-tidaknya PEMBACAAN, bukan besar nominalnya.
     * Keping 0,001 g itu titik yang sah, dan `empty()` atas nominal kecil
     * adalah kelas kesalahan yang sama dengan membaca sel kosong sebagai nol.
     *
     * ## Pembacaannya TIDAK dibulatkan
     *
     * Berbeda dari enam jalur blok lain, yang melewatkan tiap angka ke
     * `bulatkanKolom()`. Lembar ini bekerja di skala miligram pada pembacaan
     * bernilai ratusan gram: `100,0000` lawan `99,9999` itu selisih 0,1 mg, dan
     * justru selisih itulah yang sedang diukur. Dibulatkan ke desimal pembacaan
     * umum, seluruh `de` sesi ini jadi nol.
     */
    private function susunBlokAnakTimbangan(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];

        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';
        $asalKamera = static fn (?array $meta): bool => $sesiKamera || $meta !== null;
        $adaIsinya = static fn ($v): bool => $v !== null && $v !== '';

        $spek = (array) $request->input('spesifikasi_alat', []);

        // Label satuan baris mentah = satuan yang DIKETIK teknisi (g/kg), bukan
        // satuan hitungan. Angkanya tersimpan apa adanya; tanpa ini bacaan kg
        // tampil berlabel `g` di layar periksa admin (tinjauan 7 Okt 2026).
        $satuanKetik = AnakTimbanganMentah::blokSesi($spek)['satuan'] ?? AnakTimbanganProfile::SATUAN;

        foreach (array_values((array) $request->input('measurements', [])) as $titik) {
            $konteks = [AnakTimbanganMentah::KUNCI_DERET => []];
            $barisTitik = [];
            $adaPembacaan = false;
            $nominal = is_numeric($titik['titik_ukur'] ?? null) ? (float) $titik['titik_ukur'] : 0.0;

            foreach (AnakTimbanganMentah::PERAN_URUT as $peran) {
                $ocrPeran = array_values((array) ($titik[$peran.'_ocr'] ?? []));
                $nilaiPeran = [];

                foreach (array_values((array) ($titik[$peran] ?? [])) as $urutan => $nilai) {
                    if (! $adaIsinya($nilai) || ! is_numeric($nilai)) {
                        continue;
                    }

                    $meta = is_array($ocrPeran[$urutan] ?? null) ? $ocrPeran[$urutan] : null;
                    $dariKamera = $asalKamera($meta);
                    $angka = (float) $nilai;
                    $nilaiPeran[] = $angka;

                    // `titik_ke` sengaja belum diisi — nomornya baru pasti
                    // sesudah titiknya dinyatakan terpakai, lihat docblock.
                    $barisTitik[] = [
                        'pembacaan_ke' => $urutan + 1,
                        'sensor_ke' => $urutan + 1,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $nominal,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => $angka,
                        'satuan' => $satuanKetik,
                        'input_source' => $dariKamera ? $sumberKamera : 'manual',
                        'ocr_raw_text' => $meta['raw_text'] ?? null,
                        'ocr_confidence' => $this->keyakinanTerlemah($meta),
                        'is_verified' => ! $dariKamera,
                    ];
                }

                // Bentuknya HARUS sama dengan yang dipulangkan
                // `AnakTimbanganMentah::dari()` di jalur hitung ulang: deret
                // apa adanya di bawah `at_deret` (jejak audit), dan
                // RATA-RATANYA di bawah nama perannya. `hitungSesi()` membaca
                // yang kedua dan mensyaratkannya numerik — deret mentah yang
                // dikirim ke situ terbaca sebagai "peran ini belum diisi", dan
                // seluruh titik ditolak walau angkanya lengkap.
                $konteks[AnakTimbanganMentah::KUNCI_DERET][$peran] = $nilaiPeran;
                $konteks[$peran] = AnakTimbanganMentah::rataDeret($nilaiPeran);

                if ($nilaiPeran !== []) {
                    $adaPembacaan = true;
                }
            }

            // Keping yang tidak disentuh sama sekali tidak jadi titik. Yang
            // baru terisi SEBAGIAN tetap jadi titik — `hitungSesi()` yang
            // menolaknya nanti dengan alasan yang kebaca ("Titik 3 belum punya
            // pembacaan at_t2"), dan alasan itu jauh lebih berguna buat teknisi
            // daripada baris yang hilang diam-diam.
            if (! $adaPembacaan) {
                continue;
            }

            $titikKe = count($siapHitung) + 1;

            foreach ($barisTitik as $baris) {
                $mentah[] = ['titik_ke' => $titikKe, ...$baris];
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $nominal,
                // Jalur datar TIDAK dipakai alat ini; dikosongkan supaya kalau
                // suatu saat ada yang membacanya, yang keluar kosong — bukan
                // separuh data yang kelihatan lengkap.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    ...$konteks,
                    'spesifikasi_alat' => $spek,
                    'tanggal_kalibrasi' => $request->input('tanggal_kalibrasi'),
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => $perGrup['belum_dihitung'] ?? [],
        ];
    }

    /**
     * Satu penunjukan stopwatch → total milidetik, atau `null` kalau kotaknya
     * kosong seluruhnya.
     *
     * `null` (bukan 0) untuk yang kosong: nol itu penunjukan yang SAH, dan
     * memperlakukan kotak kosong sebagai nol persis kesalahan yang membuat
     * lima titik kosong di master melahirkan koreksi 30 ms yang tercetak
     * seperti titik sungguhan.
     */
    private function waktuKeMilidetik(mixed $nilai): ?float
    {
        if (is_numeric($nilai)) {
            return (float) $nilai;
        }

        if (! is_array($nilai)) {
            return null;
        }

        // Daftar kotaknya dari [PenunjukanWaktu::KOTAK], BUKAN disalin: aturan
        // validasi dan konversi ini harus sepakat kotak mana yang sah. Dua
        // daftar terpisah berarti kotak yang ditambah di satu sisi diterima
        // validator tapi diam-diam dibuang di sini — waktunya meleset persis
        // sebesar kotak itu, tanpa satu pun error.
        $terisi = array_filter(
            array_map(static fn (string $k): mixed => $nilai[$k] ?? null, PenunjukanWaktu::KOTAK),
            static fn ($v): bool => $v !== null && $v !== '',
        );

        if ($terisi === []) {
            return null;
        }

        // Kotak keempat boleh `milidetik` atau `sentidetik` — satuannya dari
        // NAMA kotaknya, dan rumusnya cuma hidup di satu tempat.
        return WaktuMentah::kotakKeMilidetik($nilai);
    }

    /**
     * Susun penunjukan yang DILIHAT KAMERA dari tebakan per kotak.
     *
     * ## Kenapa disusun, bukan disimpan mentah per kotak
     *
     * Satu penunjukan stopwatch ditulis di empat kotak, tapi yang tersimpan
     * SATU baris `raw_measurements` dalam milidetik. Yang mau diukur karena itu
     * penunjukannya — dan penunjukan yang dilihat kamera cuma bisa dibandingkan
     * dengan penunjukan yang dikirim teknisi kalau dua-duanya disusun dengan
     * cara yang sama. Karena itu jalurnya `waktuKeMilidetik` yang SAMA, bukan
     * salinan aturannya.
     *
     * ## Tiga hal yang bikin balik `null`, dan semuanya disengaja
     *
     *  1. **Bentuknya bukan objek per kotak.** Lembar satu-kolom lewat jalur
     *     lain; tebakan datar di sini berarti bentuknya salah alamat.
     *  2. **Ada kotak berisi yang NGGAK ketebak.** Menyusun dari sebagian kotak
     *     berarti mencampur tebakan mesin dengan ketikan teknisi jadi satu
     *     angka yang nggak pernah dilihat siapa pun.
     *  3. **Tebakannya bukan angka.** `(int) '1S'` di PHP itu `1` — diam, dan
     *     salah. Yang nggak lolos `is_numeric` ditolak di sini, bukan dibiarkan
     *     jatuh ke pembulatan yang kelihatan wajar.
     *
     * @param  array<string, mixed>|null  $meta  tebakan per kotak
     * @param  mixed  $nilaiFinal  penunjukan yang dikirim teknisi
     */
    private function tebakanWaktuKeMilidetik(?array $meta, mixed $nilaiFinal): ?float
    {
        if ($meta === null || ! is_array($nilaiFinal)) {
            return null;
        }

        $teks = [];

        foreach (PenunjukanWaktu::KOTAK as $kotak) {
            $final = $nilaiFinal[$kotak] ?? null;
            $adaFinal = $final !== null && $final !== '';
            $tebakan = $meta[$kotak]['raw_text'] ?? null;

            if ($tebakan === null || $tebakan === '') {
                // Kotak yang final-nya kosong memang nggak perlu ditebak.
                if ($adaFinal) {
                    return null;
                }

                continue;
            }

            $angka = str_replace(',', '.', trim((string) $tebakan));

            if (! is_numeric($angka)) {
                return null;
            }

            $teks[$kotak] = $angka;
        }

        return $teks === [] ? null : $this->waktuKeMilidetik($teks);
    }

    /**
     * Keyakinan satu penunjukan = keyakinan kotak TERLEMAH.
     *
     * Satu kotak salah bikin seluruh penunjukan salah, jadi yang menentukan
     * kotak yang paling nggak diyakini — bukan rata-ratanya, yang bikin tiga
     * kotak yakin menutupi satu kotak ragu.
     *
     * `null` kalau nggak ada satu pun kotak yang melaporkan skor. Yang nggak
     * diketahui tetap nggak diisi angka karangan.
     *
     * @param  array<string, mixed>|null  $meta
     */
    private function keyakinanTerlemah(?array $meta): ?float
    {
        if ($meta === null) {
            return null;
        }

        $skor = [];

        foreach (PenunjukanWaktu::KOTAK as $kotak) {
            $nilai = $meta[$kotak]['confidence'] ?? null;

            if (is_numeric($nilai)) {
                $skor[] = (float) $nilai;
            }
        }

        return $skor === [] ? null : min($skor);
    }

    private function susunPasanganStandarUut(
        CalibrationRequest $request,
        Equipment $alat,
        ?Standard $standarDefault,
    ): array {
        $mentah = [];
        $siapHitung = [];
        $belumDihitung = [];

        // Angka dari KAMERA wajib dikonfirmasi manusia sebelum sesi bisa
        // disetujui — aturan yang sama dengan sembilan belas alat lain.
        $metodeInput = (string) $request->string('input_method', 'manual');
        $sesiKamera = in_array($metodeInput, ['ocr', 'ai_vision'], true);
        $sumberKamera = $sesiKamera ? $metodeInput : 'ocr';
        // Asal-kamera dihitung PER BARIS begitu barisnya membawa tebakan
        // mesinnya sendiri — aturan & alasannya sama persis dengan
        // `susunGridEnclosure`. Tanpa metadata, hasilnya identik dengan
        // perilaku lama.
        $asalKamera = static fn (?array $meta) => $sesiKamera || $meta !== null;

        $adaIsinya = static fn ($v): bool => $v !== null && $v !== '';

        // Deret DATAR (`pembacaan`) dipindahkan ke `uut` kalau dua deret
        // pasangannya nggak ada sama sekali.
        //
        // Ini kompatibilitas APK, bukan kenyamanan. Lembar TIDS hidup berbulan-
        // bulan dengan `simpan_ke: measurements[].pembacaan` di tabel UUT-nya
        // dan `null` di tabel standar — jadi APK yang sudah terpasang mengirim
        // deret UUT-nya lewat `pembacaan`. Begitu lembar ini pindah ke jalur
        // pasangan (28 Agt 2026), payload lama itu berhenti punya `standar`
        // maupun `uut`, dan saringan di bawah membuangnya BULAT-BULAT: sesi
        // terkirim `201 Created`, nol baris `raw_measurements`, tanpa satu pun
        // error. Kerja lapangan hilang diam-diam — kelas kegagalan yang persis
        // sama dengan yang bikin tabel standar TIDS nggak pernah nyampe server.
        //
        // Aman buat tiga lembar pasangan yang lain: mereka lahir langsung di
        // jalur ini, jadi nggak pernah ada payload datar buat mereka. Kalau
        // toh ada, angkanya tersimpan sebagai deret UUT — bukan hilang.
        $measurements = array_map(
            static function (array $t) use ($adaIsinya): array {
                $punyaPasangan = collect($t['standar'] ?? [])->contains($adaIsinya)
                    || collect($t['uut'] ?? [])->contains($adaIsinya);

                if ($punyaPasangan || ! collect($t['pembacaan'] ?? [])->contains($adaIsinya)) {
                    return $t;
                }

                // Tebakan mesinnya ikut pindah sisi. Kalau nggak, deret
                // `uut` punya angka tapi tebakannya nyangkut di kunci yang
                // nggak pernah dibaca — dan hilangnya nggak ngasih gejala.
                return [
                    ...$t,
                    'uut' => array_values((array) $t['pembacaan']),
                    'uut_ocr' => array_values((array) ($t['ocr'] ?? [])),
                ];
            },
            (array) $request->input('measurements', []),
        );

        // Set point dianggap terpakai kalau SALAH SATU sisinya ada isinya.
        // Kalau cuma sisi UUT yang dicek, set point yang teknisinya baru sempat
        // mengisi deret standar akan kebuang — dan yang kebuang bukan cuma yang
        // barusan dikirim, tapi juga baris lama yang sudah telanjur dihapus
        // `store()`/`update()` sebelum penyusunan ini jalan.
        $titikTerpakai = array_values(array_filter(
            $measurements,
            static fn (array $t): bool => collect($t['standar'] ?? [])->contains($adaIsinya)
                || collect($t['uut'] ?? [])->contains($adaIsinya),
        ));

        $titikEs = array_values(array_filter(
            (array) $request->input('titik_es', []),
            $adaIsinya,
        ));

        foreach ($titikTerpakai as $index => $titik) {
            $titikKe = $index + 1;
            $setpoint = (float) $titik['titik_ukur'];
            $noProbe = isset($titik['no_probe']) ? (int) $titik['no_probe'] : null;
            $parameter = (string) ($titik['parameter'] ?? 'suhu');
            $satuan = $parameter === 'kelembaban' ? '%RH' : $alat->satuan;

            $deret = [];

            foreach (['standar', 'uut'] as $peran) {
                $terisi = [];
                // Sejajar indeks sama deret sisinya sendiri. Sisi standar &
                // sisi UUT punya tebakan yang beda, dan menukarnya bikin
                // kolom `Correction` bergeser tanpa satu pun error.
                $ocrPeran = array_values($titik[$peran.'_ocr'] ?? []);

                foreach (array_values($titik[$peran] ?? []) as $urutan => $nilai) {
                    if (! $adaIsinya($nilai)) {
                        continue;
                    }

                    $meta = $ocrPeran[$urutan] ?? null;
                    $dariKamera = $asalKamera($meta);

                    $pembacaan = $this->bulatkanKolom($nilai, self::DESIMAL_PEMBACAAN);
                    $terisi[] = $pembacaan;

                    $mentah[] = [
                        'titik_ke' => $titikKe,
                        'pembacaan_ke' => $urutan + 1,
                        // Nomor probe cuma menempel ke sisi STANDAR — sisi UUT
                        // memakai probe bawaan alat pelanggan, yang justru
                        // sedang diukur penyimpangannya.
                        'sensor_ke' => $peran === 'standar' ? $noProbe : null,
                        'peran_sensor' => $peran,
                        'tahap' => 'sesudah_adjustment',
                        'titik_ukur' => $setpoint,
                        'standard_id' => $standarDefault?->id,
                        'pembacaan' => $pembacaan,
                        'satuan' => $satuan,
                        'input_source' => $dariKamera ? $sumberKamera : 'manual',
                        'ocr_confidence' => $meta['confidence'] ?? null,
                        'ocr_raw_text' => $meta['raw_text'] ?? null,
                        'is_verified' => ! $dariKamera,
                    ];
                }

                $deret[$peran] = $terisi;
            }

            $siapHitung[] = [
                'titik_ke' => $titikKe,
                'titik_ukur' => $setpoint,
                // Jalur datar TIDAK dipakai alat ini; dikosongkan supaya kalau
                // suatu saat ada yang membacanya, yang keluar kosong — bukan
                // separuh data yang kelihatan lengkap.
                'pembacaan' => [],
                'standard' => $standarDefault,
                'suhu_larutan' => null,
                'konteks' => [
                    'standar' => $deret['standar'],
                    'uut' => $deret['uut'],
                    'no_probe' => $noProbe,
                    'parameter' => $parameter,
                    'tipe_sensor' => $request->input('tipe_sensor'),
                    'alat_bantu' => $request->input('alat_bantu'),
                    'tipe_pencelupan' => $request->input('tipe_pencelupan'),
                    'titik_es' => $titikEs,
                    // Peta bebas `spesifikasi_alat` ikut dioper UTUH.
                    //
                    // Bukan kelengkapan: lembar TIDS menaruh dryblock-nya di
                    // `spesifikasi_alat.dryblock` (nilai `isotech`/`techne`)
                    // sejak sebelum jalur pasangan ini ada, sementara lembar
                    // Thermocouple memakai kolom `alat_bantu` (`A`/`B`). Dua
                    // ejaan untuk satu pilihan, dan yang menentukan APK mana
                    // yang mengirim. Tanpa peta ini, sesi TIDS dari APK lama
                    // sampai ke `hitungPerGrup()` tanpa dryblock — dan dryblock
                    // yang hilang bukan kolom kosong, dia dua komponen budget
                    // yang nggak punya angka.
                    'spesifikasi_alat' => (array) $request->input('spesifikasi_alat', []),
                ],
            ];
        }

        $perGrup = $this->profil->untukAlat($alat)->hitungPerGrup($siapHitung, $alat);

        return [
            'mentah' => $mentah,
            'hitungan' => array_map(
                fn (array $h): array => $this->bulatkanHitungan($h),
                $perGrup['hitungan'] ?? [],
            ),
            'belum_dihitung' => [...$belumDihitung, ...($perGrup['belum_dihitung'] ?? [])],
        ];
    }

    /**
     * Bulatin hasil GUM ke presisi kolom `uncertainty_calculations`.
     *
     * Dilakuin SEBELUM insert, bukan cuma buat preview — supaya dua jalurnya
     * dapat angka yang sama karena dihitung sama, bukan karena dicocokin
     * belakangan. Sebelumnya pembulatan ini dikerjain MySQL diam-diam waktu
     * INSERT, jadi sesi tersimpan balikin `0.03` sementara preview (yang nggak
     * lewat DB) balikin `0.03000000000000025`.
     *
     * `type_b_components` sengaja NGGAK disentuh: kolomnya JSON, jadi DB nyimpen
     * apa adanya tanpa pembulatan.
     *
     * @param  array<string, mixed>  $hitungan
     * @return array<string, mixed>
     */
    private function bulatkanHitungan(array $hitungan): array
    {
        // Float asli kolom yang DICETAK dibekukan di jejak SEBELUM dibulatkan:
        // sesudah `round(…, 8)` sisa biner yang menentukan arah titik seri
        // (`0,7549999999999955` → master `0,75`, bukan `0,76`) sudah tidak ada.
        // Kolom tetap dibulatkan seperti biasa, jadi pratinjau = tersimpan.
        // Lihat [PresisiPenuh].
        $jejak = PresisiPenuh::sisipkan($hitungan['type_b_components'] ?? null, $hitungan);

        if ($jejak !== null) {
            $hitungan['type_b_components'] = $jejak;
        }

        // decimal(20, 8) — semua besaran hasil hitung.
        $delapanDesimal = [
            'titik_ukur', 'rata_rata', 'error', 'koreksi', 'standar_deviasi',
            'type_a', 'type_b', 'ketidakpastian_gabungan', 'derajat_kebebasan_efektif',
            'ketidakpastian_diperluas', 'toleransi',
        ];

        foreach ($delapanDesimal as $field) {
            if (isset($hitungan[$field])) {
                $hitungan[$field] = round((float) $hitungan[$field], self::DESIMAL_PEMBACAAN);
            }
        }

        // decimal(5, 2) — beda dari yang lain, gampang kelewat.
        if (isset($hitungan['faktor_cakupan_k'])) {
            $hitungan['faktor_cakupan_k'] = round((float) $hitungan['faktor_cakupan_k'], self::DESIMAL_K);
        }

        return $hitungan;
    }

    /**
     * Bulatin ke presisi kolomnya di `raw_measurements`.
     *
     * MySQL yang bulatin sendiri waktu INSERT, jadi jalur simpan (yang baca ulang
     * dari DB) selalu dapat angka yang udah dibulatkan. Preview nggak lewat DB,
     * jadi kalau nggak dibulatin di sini angkanya bisa beda tipis dari yang
     * tersimpan. Paling kerasa di `suhu`: cuma 2 desimal, dan buat pH nilai itu
     * masuk ke `Standard::nilaiPadaSuhu()` — jadi ngaruh ke nilai standarnya.
     */
    private function bulatkanKolom(mixed $nilai, int $desimal): ?float
    {
        return $nilai === null || $nilai === '' ? null : round((float) $nilai, $desimal);
    }

    /**
     * Pergeseran satu parameter kondisi lingkungan selama kerja: |akhir − awal|.
     *
     * Rumus yang sama persis kayak `KondisiLingkungan::hitung()` — dan sengaja
     * sama, karena angka yang dipakai budget Gas Detector harus angka yang
     * dicetak di baris Δ lembar perhitungan, bukan turunan lain yang kebetulan
     * mirip.
     *
     * `null` kalau salah satu ujungnya kosong: Δ dari satu pembacaan nggak bisa
     * bilang ruangannya bergeser apa nggak, dan 0 di situ kebaca sebagai
     * "ruangannya nggak bergerak sama sekali" — pernyataan yang nggak ada
     * buktinya.
     */
    private function deltaKondisi(mixed $awal, mixed $akhir): ?float
    {
        if ($awal === null || $awal === '' || $akhir === null || $akhir === '') {
            return null;
        }

        return abs((float) $akhir - (float) $awal);
    }

    /**
     * Syarat minimal biar satu titik bisa dihitung ketidakpastiannya. Balikin
     * `null` kalau udah memenuhi, atau alasannya kalau belum.
     *
     * - Pengulangan minimal 2: standar deviasi (Type A) nggak ada artinya dari
     *   satu angka.
     * - Standar acuan harus ada: ketidakpastiannya komponen Type B terbesar.
     * - Toleransi alat harus ada — TAPI cuma buat alat yang emang divonis
     *   PASS/FAIL. Conductivity Meter nggak: `punyaToleransi()` false, dan
     *   `toleransi` NULL di situ artinya "emang nggak ada", bukan "belum
     *   diisi". `CalibrationValidator::periksaKelengkapanHitung()` udah kasih
     *   pengecualian itu dan `GumCalculator::keputusan()` udah balikin null
     *   waktu toleransinya <= 0, cuma gerbang di sini yang kelewat — jadi tiap
     *   titik Conductivity divonis "belum bisa dihitung", sesinya keluar tanpa
     *   satu pun hasil hitung, dan di admin muncul sebagai `titik_kosong` yang
     *   MEMBLOKIR penerbitan. Selama `equipments.toleransi` alat itu masih
     *   keisi `0.0` bug-nya kependem; begitu diberesin jadi NULL (yang benar),
     *   semua sesi Conductivity mati.
     *
     * Alasannya dikembaliin sebagai teks (bukan cuma bool) supaya
     * `POST /calibrations/preview` bisa ngasih tahu teknisi KENAPA satu titik
     * belum keluar angkanya. Tanpa itu, titik yang ilang dari hasil kelihatan
     * kayak bug — padahal cuma kurang satu pembacaan.
     *
     * @param  list<float>  $pembacaan
     */
    private function alasanBelumBisaDihitung(array $pembacaan, Equipment $alat, ?Standard $standar): ?string
    {
        $jumlah = count($pembacaan);

        return match (true) {
            $jumlah < GumCalculator::MIN_PENGULANGAN => sprintf(
                'Baru %d pembacaan terisi, minimal %d — standar deviasi nggak bisa dihitung dari satu angka.',
                $jumlah,
                GumCalculator::MIN_PENGULANGAN,
            ),
            $standar === null => 'Standar acuan belum dipilih buat titik ini.',
            // `toleransiDariKolomAlat()` yang mutusin kolom ini wajib keisi
            // atau nggak. Viscometer balik false: batasnya MPE per titik, jadi
            // kolom alatnya memang NULL dan sesinya tetap harus bisa dihitung.
            $alat->toleransi === null
                && $this->profil->untukAlat($alat)->punyaToleransi()
                && $this->profil->untukAlat($alat)->toleransiDariKolomAlat() => 'Toleransi alat masih kosong — isi dulu lewat data Alat, tanpa itu PASS/FAIL nggak ada dasarnya.',
            default => null,
        };
    }

    /**
     * Kategori & nama kemampuan buat alat baru yang cocok dengan lembar ini.
     *
     * Diambil dari master kemampuan kalibrasi (`calibration_capabilities`),
     * bukan dipetakan di sini: nama kemampuan itu satu-satunya kunci yang
     * dipakai registry buat memilih profil, dan daftar tandingan di controller
     * pasti ketinggalan begitu alat baru masuk.
     *
     * `kategori` bisa null kalau lab belum mendaftarkan kemampuan itu. Bukan
     * error: HP tetap membuka form alat dengan nama kemampuan terisi, teknisi
     * memilih kategorinya sendiri — lebih baik satu dropdown yang harus diisi
     * daripada lembar yang buntu.
     *
     * @return array{kategori: string|null, nama_alat_kemampuan: string}
     */
    private static function bekalAlatBaru(CalibrationProfile $profil, int $organizationId): array
    {
        $nama = $profil->namaAlatKemampuan();

        $kategori = CalibrationCapability::query()
            ->where('nama_alat', $nama)
            ->where(fn ($q) => $q->where('organization_id', $organizationId)->orWhereNull('organization_id'))
            ->with('category:id,kode')
            ->first()?->category?->kode;

        return [
            'kategori' => $kategori,
            'nama_alat_kemampuan' => $nama,
        ];
    }

    /**
     * Standar acuan sesi yang DITURUNKAN dari baris yang dicentang teknisi.
     *
     * Cuma dipakai kalau payloadnya nggak bawa `standard_id` sama sekali —
     * pilihan eksplisit teknisi selalu menang.
     *
     * Kenapa perlu: lembar ENCLOSURE nggak punya kotak "standar acuan" sama
     * sekali. Yang ada cuma kolom centang "Dipakai", dan sampai sebelum ini
     * centangan itu mendarat di tabel pivot yang nggak pernah dibaca jalur
     * hitung. Hasilnya tiap sesi Enclosure berakhir NOL TITIK — dengan pesan
     * yang justru berbunyi "belum kebaca dari standar yang dicentang", yaitu
     * menyalahkan kotak yang sudah dicentang teknisi.
     *
     * Profil yang mutusin, bukan controller: yang tahu baris mana di antara
     * belasan centangan itu kalibratornya cuma profilnya. Sepuluh lembar
     * bertabel datar balikin null dan jalurnya nggak berubah sama sekali.
     *
     * Baris centangnya dibaca dari PAYLOAD kalau dikirim, dari pivot tersimpan
     * kalau nggak — supaya simpan-ulang kepala lembar (yang memang nggak bawa
     * `standar_dicek`) nggak kehilangan kalibratornya.
     */
    private function standarTurunan(Request $request): ?Standard
    {
        // Dihitung SEKALI per request: `susunPengukuran()` dan
        // `atributDariRequest()` dua-duanya butuh jawaban yang sama, dan dua
        // jawaban berbeda buat satu sesi berarti `raw_measurements` menunjuk
        // kalibrator yang beda dari kolom sesinya.
        if ($this->standarTurunan !== false) {
            return $this->standarTurunan;
        }

        $this->standarTurunan = null;

        $alat = Equipment::find($request->integer('equipment_id'));

        if ($alat === null) {
            return null;
        }

        $profil = $this->profil->untukAlat($alat);

        // Lembar yang memilih standarnya lewat blok `spesifikasi_alat` (neraca
        // Labu Ukur & Pipet Volume) — `null` untuk semua lembar lain, dan
        // jalurnya jatuh ke centang di bawah persis seperti sebelumnya. Cuma
        // dibaca kalau bloknya DIKIRIM: simpan-ulang kepala lembar tanpa blok
        // tidak boleh mengosongkan standar yang sudah tertaut.
        if ($request->has('spesifikasi_alat')
            && ($dariBlok = $profil->standarSesiDariSpesifikasi((array) $request->input('spesifikasi_alat', []), $alat)) !== null) {
            return $this->standarTurunan = $dariBlok;
        }

        // Sumbernya satu pintu dengan `CalibrationRequest`, yang menolak kiriman
        // kalau turunan di bawah ini mustahil — lihat `StandarDicentang`.
        $dicentang = StandarDicentang::dari($request, $alat);

        return $this->standarTurunan = $dicentang->isEmpty()
            ? null
            : $profil->standarSesiDariCentang($dicentang);
    }

    /**
     * Kolom "Usage Check" di lembar kerja. Nggak dikirim = nggak diapa-apain,
     * biar simpan-header doang nggak ngehapus centang yang udah ada.
     */
    private function simpanUsageCheck(CalibrationSession $sesi, CalibrationRequest $request): void
    {
        if (! $request->has('standar_dicek')) {
            return;
        }

        $pivot = [];

        foreach ((array) $request->input('standar_dicek', []) as $baris) {
            $pivot[(int) $baris['standard_id']] = [
                'dipakai' => (bool) ($baris['dipakai'] ?? true),
                'keterangan' => $baris['keterangan'] ?? null,
            ];
        }

        $sesi->standarDicek()->sync($pivot);
    }

    /**
     * Keputusan sesi dari keputusan titik-titiknya. Satu pintu buat
     * `tutupPengisian()` dan `preview()` — dua tempat itu wajib sepakat, kalau
     * nggak, angka yang dilihat teknisi sebelum kirim beda dari yang kesimpen.
     *
     * Tiga keadaan, bukan dua:
     *
     *  - **`null` kalau belum ada titik yang kehitung.** Lembar setengah jadi
     *    nggak punya hasil, dan nulis "PASS" di situ jauh lebih berbahaya
     *    daripada ngosongin.
     *  - **`FAIL` kalau ADA satu titik yang FAIL.**
     *  - **`null` kalau semua titiknya nggak divonis.** Ini yang dulu kelewat:
     *    Conductivity & Spectrophotometer nggak punya satu pun batas
     *    keberterimaan di master-nya, jadi `GumCalculator::keputusan()` balikin
     *    null buat SETIAP titik — dan `default => 'PASS'` di sini nyetempel
     *    sesinya LULUS. Sesi spektro yang dikirim dari HP kebaca "PASS" di
     *    daftar riwayat, di antrean approval, dan di ringkasan sertifikat,
     *    padahal nggak ada satu pun kriteria kelulusan yang pernah diperiksa.
     *    Kelas kekeliruan yang sama persis kayak `keputusan` per titik yang
     *    dulu di-parse `== 'FAIL' ? fail : pass` di sisi mobile.
     *
     * `CalibrationValidator::periksaKeputusanSesi()` udah lama ngelewatin alat
     * `punyaToleransi() === false` — jadi yang salah cuma stempelnya di sini,
     * dan pemeriksaan admin nggak akan nolak sesi yang keputusannya null.
     *
     * @param  Collection<int, UncertaintyCalculation>  $titik
     */
    private static function keputusanSesi($titik): ?string
    {
        // Aturannya tinggal di `CalibrationSession` — tiga pemakai (controller
        // ini, validator, seeder) harus memutuskan dengan cara yang sama, dan
        // dulu dua di antaranya beda bunyi.
        return CalibrationSession::keputusanDariTitik($titik);
    }

    /**
     * `catatan_revisi` & `revisi_field` yang dibuang untuk status hasil simpan
     * [$status] — dipakai `tutupPengisian()` dan `perbaruiAutoclave()`, dua
     * tempat yang memutus status kiriman, supaya aturannya satu.
     *
     * Dibuang HANYA saat lembar masuk antrean approval (`menunggu_approval`):
     * teguran admin sudah dijawab, dan tanda kolomnya ikut dibuang — dulu cuma
     * catatannya yang hilang, garis merah `revisi_field` nempel terus di lembar
     * yang sudah dibetulkan, bahkan sesudah disetujui.
     *
     * Simpan Draf atas lembar `perlu_revisi` (hasilnya `draft`) MEMBIARKAN
     * keduanya: teknisi yang belum selesai membetulkan masih perlu membaca
     * teguran & melihat kolom yang ditandai. Sebelum 15 Okt 2026 keduanya
     * dibuang di tiap simpan, termasuk draft (keputusan pemilik proyek).
     *
     * Sunting admin atas sesi yang sedang antre juga lewat cabang "dibuang",
     * tapi tidak ada yang hilang: catatan cuma ditulis `reject()`, yang
     * sekaligus memindahkan sesinya ke `perlu_revisi`, dan lembar
     * `perlu_revisi`/`draft` cuma kembali ke antrean lewat cabang ini.
     *
     * @return array<string, null>
     */
    private static function bersihkanCatatanRevisi(string $status): array
    {
        return $status === CalibrationSession::STATUS_MENUNGGU_APPROVAL
            ? ['catatan_revisi' => null, 'revisi_field' => null]
            : [];
    }

    /**
     * Tutup pengisian: tentuin keputusan sesi & statusnya.
     *
     * @param  Collection<int, UncertaintyCalculation>  $titik
     */
    private function tutupPengisian(
        CalibrationSession $sesi,
        CalibrationRequest $request,
        $titik,
    ): CalibrationSession {
        $draft = $request->string('status')->value() === CalibrationSession::STATUS_DRAFT;
        $status = $request->string('status', CalibrationSession::STATUS_MENUNGGU_APPROVAL);

        $sesi->update([
            'keputusan' => self::keputusanSesi($titik),
            'status' => $status,
            'submitted_at' => $draft ? null : now(),
            ...self::bersihkanCatatanRevisi($status->value()),
        ]);

        // Kirim pertama: isian teknisi dibekukan (tulis-sekali, additive).
        if (! $draft) {
            $this->bekukanInputAsli($sesi);
        }

        // Kondisi lingkungan yang dicetak di sertifikat dihitung ulang tiap
        // sesi disimpen — biar nggak pernah ketinggalan dari pembacaan
        // awal/akhir yang barusan diubah.
        $this->kondisi->terapkan($sesi);

        $segar = $sesi->fresh()->load(self::RELASI);

        // Draft nggak ngabarin siapa-siapa — belum masuk antrean approval.
        $this->kabarinAdmin($segar);

        // Lembar yang UDAH dikirim diarsip ke folder PT-nya. Draft nggak:
        // dia masih diisi, dan folder PT bukan tempat naruh pekerjaan
        // setengah jalan.
        //
        // Ditaruh di sini, bukan di store()/update() masing-masing, karena
        // ini satu-satunya tempat status & `submitted_at` diputusin — dua
        // pemanggil itu lewat sini semua, termasuk kirim ulang sesudah revisi.
        //
        // Kegagalannya ditelan on purpose: pengarsipan itu turunan, bukan
        // syarat sahnya lembar kerja. Kalau folder-nya gagal dibikin, lembarnya
        // tetap kekirim dan tetap masuk antrean approval — teknisi nggak
        // kehilangan kerjaannya gara-gara urusan rak berkas.
        if ($segar->submitted_at !== null) {
            try {
                $this->folder->tautkanLembarKerja($segar);
            } catch (\Throwable $e) {
                Log::warning('Lembar kerja gagal ditaut ke folder PT.', [
                    'calibration_session_id' => $segar->id,
                    'pesan' => $e->getMessage(),
                ]);
            }
        }

        return $segar;
    }

    /**
     * Atribut sesi yang datang dari payload teknisi/admin. Dipakai `store()`
     * sama `update()` biar dua-duanya nggak bisa beda perlakuan.
     *
     * Field administratif cuma ditulis kalau BENERAN dikirim. Kalau nggak,
     * revisi dari teknisi bakal ngosongin nomor order yang udah diisi admin —
     * padahal payload teknisi emang nggak pernah bawa field itu.
     *
     * @return array<string, mixed>
     */
    private function atributDariRequest(Request $request): array
    {
        $atribut = [
            'equipment_id' => $request->integer('equipment_id'),
            'input_method' => $request->string('input_method', 'manual'),
            'lokasi' => $request->string('lokasi', 'lab'),
            'tanggal_kalibrasi' => $request->date('tanggal_kalibrasi'),
            // Angka yang DICETAK di sertifikat. Biasanya nggak dikirim mobile —
            // dihitung dari pembacaan awal/akhir + koreksi sertifikat
            // thermohygro sesudah sesi disimpen (lihat KondisiLingkungan).
            'suhu_ruang' => $request->input('suhu_ruang'),
            'kelembaban' => $request->input('kelembaban'),
        ];

        $opsional = [
            ...CalibrationSession::fieldAdmin(),
            // Disebut EKSPLISIT, bukan ikut `fieldAdmin()`. Dulu dia nebeng di
            // sana; waktu dikeluarkan (biar teknisi bisa ngisi "6. Thermohygro
            // used"), dia ikut hilang dari daftar yang disimpan — kolomnya lolos
            // validasi tapi nggak pernah nyampe database. Gejalanya persis
            // kayak field yang dibuang: teknisi ngisi, hasilnya null.
            'thermohygro_standard_id',
            // `calibration_method_id` kena jebakan yang SAMA PERSIS, dan
            // jebakannya sudah tertulis di komentar tepat di atas ini.
            //
            // Waktu dia dikeluarkan dari `fieldAdmin()` (biar teknisi bisa
            // memilih metodenya), dia ikut hilang dari `$opsional` — karena
            // `$opsional` dibuka dengan `...fieldAdmin()`. Gejalanya persis
            // seperti field yang dibuang: kolomnya lolos validasi, respons 200,
            // dan nilainya nggak pernah nyampe database.
            'calibration_method_id',
            'room_id', 'suhu_awal', 'suhu_akhir', 'kelembaban_awal', 'kelembaban_akhir',
            // Tekanan udara (hPa) — parameter lingkungan KETIGA. Disebut di
            // sini sejak 18 Sep 2026; sebelumnya kolomnya ada di database tapi
            // tidak pernah terisi dari jalur ini, jadi Gas Detector
            // membacanya langsung dari request dan sesi tersimpannya kehilangan
            // angka itu. Hydrometer tidak bisa hidup begitu: densitas udaranya
            // lahir dari tekanan, dan tanpa nilai tersimpan tiap titik pulang
            // `hitung_ulang_gagal` di setiap approve.
            'tekanan_awal', 'tekanan_akhir',
            'waktu_awal', 'waktu_akhir', 'catatan_teknisi',
            // Identitas alat & pemilik versi teknisi (lembar kerja poin 3-5 &
            // OWNER 1-2). Ikut `$opsional`, bukan blok wajib di atas: yang
            // nggak dikirim TIDAK ditimpa null — teknisi bisa nyimpen draft
            // bertahap tanpa ngosongin yang udah dia isi sebelumnya.
            'alat_model', 'alat_serial_number', 'alat_merk', 'pemilik_nama', 'pemilik_alamat',
            'spesifikasi_alat', 'lokasi_nama',
            // Mode kalibrasi & tipe sensor (TITS). Ikut `$opsional` dengan
            // alasan yang sama: sepuluh alat lain nggak pernah ngirimnya, dan
            // yang nggak dikirim nggak boleh nimpa isian sebelumnya.
            'mode_kalibrasi', 'tipe_sensor',
            // Alat bantu, tipe pencelupan & uji titik es (alat ke-18..20). Ikut
            // `$opsional` dengan alasan yang sama seperti dua baris di atas:
            // tujuh belas alat lain nggak pernah mengirimnya, dan "nggak
            // dikirim" nggak boleh berarti "kosongkan" — ketiganya nentuin
            // ANGKA, jadi yang hilang diam-diam bukan kolom kosong di layar
            // melainkan komponen budget yang berubah tanpa ada yang tahu.
            'alat_bantu', 'tipe_pencelupan', 'titik_es',
        ];

        foreach ($opsional as $field) {
            if ($request->has($field)) {
                $atribut[$field] = $request->input($field);
            }
        }

        // `standard_id` & `tanggal_terima` CUMA ditulis kalau benar-benar
        // dikirim — dua-duanya dulu ada di blok wajib di atas, dan di situ
        // "nggak dikirim" berarti "kosongkan".
        //
        // Akibatnya: sekali sesi disimpan ulang oleh siapa pun tanpa membawa
        // kolom itu — simpan draft, revisi kepala lembar, admin membetulkan
        // nomor order — catatan ketertelusurannya HILANG diam-diam. Sudah
        // direproduksi di MySQL: sesi Oven #15, standar 46 jadi NULL sesudah
        // satu kali simpan kepala lembar, tanpa satu pun error. Yang menghapus
        // bukan orang yang mengisi. Untuk lab terakreditasi itu temuan audit.
        //
        // `tanggal_terima` kena hal yang sama, dan yang mengisinya justru admin
        // — jadi tiap kali teknisi menyimpan revisi, tanggal terima yang sudah
        // benar terhapus dan muncul lagi sebagai temuan di layar approval.
        //
        // Tetangganya (`thermohygro_standard_id`, centang usage check,
        // pembacaan) sudah dilindungi dari kelas kegagalan ini sejak lama,
        // lengkap dengan komentarnya. Dua kolom ini cuma nggak ikut.
        //
        // Kalau memang perlu dikosongkan, kirim nilai kosong secara EKSPLISIT
        // — "nggak dikirim" nggak boleh lagi berarti "hapus".
        if ($request->has('standard_id')) {
            $atribut['standard_id'] = $request->filled('standard_id')
                ? $request->integer('standard_id')
                : null;
        } elseif (($turunan = $this->standarTurunan($request)) !== null) {
            // Diturunkan dari baris yang dicentang teknisi (lembar Enclosure
            // nggak punya kotak `standard_id` sama sekali). Ditulis ke kolom
            // sesi juga, bukan cuma nempel di `raw_measurements`: ketertelusuran
            // sesi itu yang dibaca sertifikat & audit.
            $atribut['standard_id'] = $turunan->id;
        }

        if ($request->has('tanggal_terima')) {
            $atribut['tanggal_terima'] = $request->date('tanggal_terima');
        }

        return $atribut;
    }

    /**
     * Tetapkan [titikSesiEfektif] untuk request ini (`TitikUkurSesi::terapkan`).
     *
     * @throws ValidationException
     * @throws HttpResponseException 409
     */
    private function siapkanTitikSesi(CalibrationRequest $request, ?CalibrationSession $sesi, bool $periksaRevisi): void
    {
        $tersimpan = TitikUkurSesi::dariSesi($sesi);
        $kiriman = $request->has(TitikUkurSesi::KUNCI) ? $request->input(TitikUkurSesi::KUNCI) : null;

        if ($kiriman === null) {
            $this->titikSesiEfektif = $tersimpan;
            $this->titikSesiPerubahan = ['berubah' => false, 'ringkasan' => [], 'lama' => $tersimpan];

            return;
        }

        $alat = $this->alatTitikSesi($request, $sesi);
        $spesifikasi = $request->has('spesifikasi_alat')
            ? (array) $request->input('spesifikasi_alat', [])
            : (array) ($sesi?->spesifikasi_alat ?? []);
        $mentahLama = $sesi?->rawMeasurements()->get();

        $hasil = TitikUkurSesi::terapkan(
            (array) $kiriman,
            $tersimpan,
            $this->profil->untukAlat($alat),
            $alat,
            $spesifikasi,
            $request->user(),
            $periksaRevisi,
            $mentahLama,
        );

        // Perubahan set wajib bersama tabel pembacaannya: tanpa itu hasil hitung
        // tersimpan masih memuat titik yang baru dinonaktifkan.
        if ($hasil['berubah'] && ! $request->has('measurements') && ($mentahLama?->isNotEmpty() ?? false)) {
            throw ValidationException::withMessages(['measurements' => 'Perubahan titik ukur sesi wajib dikirim '
                .'bersama tabel pembacaannya (`measurements`), supaya hasil hitung ikut disusun ulang dari titik aktif.']);
        }

        $this->titikSesiEfektif = $hasil['set'];
        $this->titikSesiPerubahan = ['berubah' => $hasil['berubah'], 'ringkasan' => $hasil['ringkasan'], 'lama' => $tersimpan];
    }

    /**
     * Alat untuk titik sesi: `equipment_id` kiriman, atau alat sesi kalau tidak
     * dikirim — sama dengan `CalibrationRequest::alatRequest()`.
     */
    private function alatTitikSesi(CalibrationRequest $request, ?CalibrationSession $sesi): Equipment
    {
        $alat = $request->filled('equipment_id')
            ? Equipment::find($request->integer('equipment_id'))
            : $sesi?->equipment;

        if (! $alat instanceof Equipment) {
            throw ValidationException::withMessages(['equipment_id' => 'Alat sesi tidak ditemukan.']);
        }

        return $alat;
    }

    /**
     * `batasTitik()` profil untuk set yang berlaku — dipakai aturan titik
     * pertama di `TitikUkurSesi::periksaSusunan()`. `null` kalau tanpa set.
     *
     * @return array<string, mixed>|null
     */
    private function batasTitikSesi(CalibrationRequest $request, CalibrationSession $sesi): ?array
    {
        if ($this->titikSesiEfektif === null) {
            return null;
        }

        $alat = $this->alatTitikSesi($request, $sesi);

        return $this->profil->untukAlat($alat)->batasTitik($alat, (array) $request->input('spesifikasi_alat', $sesi->spesifikasi_alat ?? []));
    }

    /**
     * [atributDariRequest] + set titik efektif di `spesifikasi_alat`. Kalau
     * request tidak membawa `spesifikasi_alat`, isi tersimpan dipakai sebagai
     * dasar — supaya menulis set titik tidak menghapus blok sesi lain.
     *
     * @return array<string, mixed>
     */
    private function atributDenganTitikSesi(Request $request, ?CalibrationSession $sesi): array
    {
        $atribut = $this->atributDariRequest($request);

        if ($this->titikSesiEfektif === null) {
            return $atribut;
        }

        $spek = array_key_exists('spesifikasi_alat', $atribut)
            ? (array) ($atribut['spesifikasi_alat'] ?? [])
            : (array) ($sesi?->spesifikasi_alat ?? []);
        $spek[TitikUkurSesi::KUNCI] = $this->titikSesiEfektif;
        $atribut['spesifikasi_alat'] = $spek;

        return $atribut;
    }

    /**
     * Jejak perubahan titik: lama → baru + alasan per titik, satu baris
     * `audit_logs` (AGENTS.md §Peran butir 5). `Diaudit` sesi sudah mencatat
     * `spesifikasi_alat` mentah; baris ini yang terbaca manusia.
     */
    private function catatPerubahanTitikSesi(CalibrationSession $sesi): void
    {
        if (! $this->titikSesiPerubahan['berubah']) {
            return;
        }

        $sesi->catatAudit(
            AuditLog::ACTION_DIUBAH,
            [TitikUkurSesi::KUNCI => $this->titikSesiPerubahan['lama']],
            [TitikUkurSesi::KUNCI => $this->titikSesiEfektif],
            TitikUkurSesi::CATATAN_AUDIT.implode('; ', $this->titikSesiPerubahan['ringkasan']),
        );
    }

    /**
     * Keluarkan titik nonaktif dari masukan hitung — lihat
     * `TitikUkurSesi::saringSiapHitung()`.
     *
     * @param  list<array<string, mixed>>  $siapHitung
     * @return array{0: list<array<string, mixed>>, 1: list<array{titik_ke: int, alasan: string}>}
     */
    private function saringTitikAktif(array $siapHitung): array
    {
        return TitikUkurSesi::saringSiapHitung($siapHitung, $this->titikSesiEfektif);
    }

    /** @return array<string, mixed>|null */
    private function kontrakTitikSesi(CalibrationSession $sesi): ?array
    {
        $alat = $sesi->equipment;

        if ($alat === null || $sesi->adalahAutoclave()) {
            return null;
        }

        $profil = $this->profil->untukAlat($alat);
        $spek = (array) ($sesi->spesifikasi_alat ?? []);
        $set = TitikUkurSesi::dariSpesifikasi($spek);

        return [
            'batas' => $profil->batasTitik($alat, $spek),
            'set' => $set,
            'bawaan' => $set === null ? $profil->titikSesiBawaan($alat, $spek) : null,
            'di_luar_cmc' => array_column(TitikUkurSesi::diLuarCmc($set, $profil, $alat, $spek), 'id'),
        ];
    }

    /**
     * Sinyal realtime ke channel organisasi biar HP & panel desktop nge-refresh
     * data yang sama barengan (spec poin 12D). Cuma sinyal — isi datanya tetap
     * ditarik lewat REST biasa.
     */
    private function siarkan(CalibrationSession $sesi, string $aksi): void
    {
        // `PerubahanDataOrganisasi` itu ShouldBroadcastNow — SINKRON. Artinya
        // kalau server Reverb-nya lagi mati, yang error bukan cuma siarannya:
        // exception-nya naik sampai ke respons, dan teknisi yang lembar
        // kerjanya UDAH kesimpen dapat HTTP 500.
        //
        // Siaran itu cuma pemicu refresh layar yang lagi kebuka. Kehilangan
        // satu siaran artinya admin baru lihat sesinya pas nge-refresh
        // sendiri; kehilangan pengiriman lembar kerja artinya teknisi ngetik
        // ulang semuanya dari lapangan. Nggak sebanding.
        try {
            PerubahanDataOrganisasi::dispatch($sesi->organization_id, 'kalibrasi', $aksi, $sesi->id);
        } catch (\Throwable $e) {
            Log::warning('Siaran perubahan sesi gagal.', [
                'calibration_session_id' => $sesi->id,
                'aksi' => $aksi,
                'pesan' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Kabarin teknisi yang ngerjain sesi. Admin yang ngerjain sesinya sendiri
     * nggak perlu dikabarin soal tindakannya sendiri.
     */
    private function kabarinTeknisi(CalibrationSession $sesi, object $notifikasi): void
    {
        $teknisi = $sesi->teknisi;

        if ($teknisi === null || $teknisi->id === request()->user()?->id) {
            return;
        }

        $this->kirimKabar($sesi, fn () => $teknisi->notify($notifikasi));
    }

    /** Kabarin semua admin aktif kalau ada sesi baru masuk antrean approval. */
    private function kabarinAdmin(CalibrationSession $sesi): void
    {
        if ($sesi->status !== CalibrationSession::STATUS_MENUNGGU_APPROVAL) {
            return;
        }

        $admin = User::query()
            ->where('organization_id', $sesi->organization_id)
            ->where('role', User::ROLE_ADMIN)
            ->where('status', User::STATUS_AKTIF)
            ->where('id', '!=', $sesi->teknisi_id)
            ->get();

        $notifikasi = SesiMenungguApproval::dariSesi($sesi);

        foreach ($admin as $user) {
            $this->kirimKabar($sesi, fn () => $user->notify($notifikasi));
        }
    }

    /**
     * Kirim satu notifikasi tanpa pernah bikin request pemanggilnya gagal.
     *
     * Notifikasi itu KABAR soal pekerjaan yang UDAH selesai & kesimpen —
     * dipanggil sesudah transaksinya commit. Jadi kalau pengirimannya meledak,
     * yang bener bukan ngasih 500 ke teknisi: kerjaannya udah aman di DB, tapi
     * layarnya bilang gagal, dan yang kejadian berikutnya teknisi ngirim ulang
     * lembar yang sama.
     *
     * Bukan skenario karangan. Migrasi `device_tokens` ketinggalan jalan di
     * satu mesin (20 Agu 2026) dan `SaluranPush` — yang query tabel itu tanpa
     * penjaga — bikin SETIAP pengiriman lembar kerja balik HTTP 500, sembilan
     * alat sekaligus, cuma gara-gara saluran push yang belum siap.
     *
     * Sejajar sama `folder->tautkanLembarKerja()` beberapa baris di atas:
     * pekerjaan sampingan sesudah commit, gagalnya dicatat, alurnya jalan
     * terus.
     */
    private function kirimKabar(CalibrationSession $sesi, callable $kirim): void
    {
        try {
            $kirim();
        } catch (\Throwable $e) {
            Log::warning('Notifikasi sesi gagal dikirim.', [
                'calibration_session_id' => $sesi->id,
                'pesan' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nomor sesi urut per organisasi per bulan: KAL/2026/07/0001.
     *
     * Baris organisasi dikunci DULU — tanpa itu kiriman serentak deadlock (500).
     * Alasannya di `Organization::kunciUntukPenomoran()`.
     */
    private function nomorSesiBerikutnya(int $organizationId): string
    {
        Organization::kunciUntukPenomoran($organizationId);

        $prefix = sprintf('KAL/%s/', now()->format('Y/m'));

        // `withTrashed()`: draf yang diarsipkan masih memegang nomornya (indeks
        // unik DB tidak mengabaikan soft delete), dan nomor yang pernah terbit
        // tidak dipakai ulang.
        $urutanTerakhir = CalibrationSession::withTrashed()
            ->where('organization_id', $organizationId)
            ->where('nomor_sesi', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderByDesc('nomor_sesi')
            ->value('nomor_sesi');

        $urutan = $urutanTerakhir ? ((int) substr($urutanTerakhir, -4)) + 1 : 1;

        return $prefix.str_pad((string) $urutan, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Teknisi cuma boleh buka sesi miliknya sendiri. Tanpa ini, `GET /calibrations`
     * udah difilter tapi `GET /calibrations/{id}` masih bocor — tinggal tebak ID.
     */
    /**
     * Cabang replay: kiriman yang `client_request_id`-nya sudah pernah masuk.
     *
     * Teknisi di lapangan submit, sinyal putus pas nunggu respons (padahal
     * request-nya sudah sampai ke server), mobile menganggapnya gagal dan retry
     * begitu koneksi balik. Tanpa ini, retry-nya bikin sesi dobel buat satu
     * kejadian kalibrasi yang sama. `client_request_id` di-scope ke organisasi,
     * sama seperti constraint DB-nya.
     *
     * ## Kenapa `pastikanBolehLihat()` dipanggil di sini
     *
     * Cabang ini memulangkan `CalibrationResource` LENGKAP, dan dulu dia
     * satu-satunya jalur baca `CalibrationSession` di controller ini yang lolos
     * dari aturan "teknisi cuma lihat sesi miliknya sendiri". Pemeriksaannya
     * cuma `organization_id + client_request_id`.
     *
     * Yang perlu ditulis jujur: ini **bukan lubang yang terbuka**. Menembusnya
     * menuntut menebak `client_request_id` orang lain, dan itu tidak mungkin —
     * mobile membangkitkannya dengan `Random.secure()`, UUIDv4 penuh (122 bit),
     * dan `grep -rn client_request_id app/Http/Resources/` nol hasil: nilainya
     * tidak pernah dikembalikan ke klien mana pun, jadi tidak ada tempat untuk
     * mengintipnya.
     *
     * Diperbaiki karena dia satu-satunya pengecualian dari pola yang konsisten
     * di seluruh controller — dan pengecualian yang tidak punya alasan tertulis
     * itu yang biasanya disalin ke tempat berikutnya.
     *
     * ## Kenapa dijadikan satu fungsi
     *
     * Dua pemanggilnya (`store()` & `simpanAutoclave()`) dulu memuat blok yang
     * sama persis, disalin. Penjagaan yang disalin cuma dijaga ingatan; yang
     * ketiga nanti lahir tanpa penjagaannya lagi.
     */
    /**
     * Item order yang ditautkan ke sesi BARU: yang dikirim klien (sudah divalidasi
     * `ItemOrderMilikAlat`) atau pilihan otomatis. Aturan lengkap di `PenautanSesiKeOrder`.
     *
     * @return array{order_item_id: int|null, catatan: string|null}
     */
    private function tautanOrderSesiBaru(Request $request): array
    {
        return app(PenautanSesiKeOrder::class)->tentukan(
            (int) $request->user()->organization_id,
            $request->integer('equipment_id'),
            $request->filled('order_item_id') ? $request->integer('order_item_id') : null,
        );
    }

    private function replay(Request $request, ?string $clientRequestId): ?JsonResponse
    {
        if ($clientRequestId === null) {
            return null;
        }

        // `withTrashed()`: kiriman ulang untuk draf yang SUDAH diarsipkan tetap
        // dijawab sebagai replay -- tanpa ini, indeks unik
        // `(organization_id, client_request_id)` menolak insert-nya dan HP
        // dapat 500 untuk kiriman yang sebenarnya sudah tersimpan.
        $existing = CalibrationSession::withTrashed()
            ->where('organization_id', $request->user()->organization_id)
            ->where('client_request_id', $clientRequestId)
            ->first();

        if ($existing === null) {
            return null;
        }

        $this->pastikanBolehLihat($request, $existing);

        return response()->json([
            'data' => new CalibrationResource($existing->load(self::RELASI)),
        ], 200);
    }

    private function pastikanBolehLihat(Request $request, CalibrationSession $sesi): void
    {
        $this->pastikanSatuOrganisasi($request, $sesi);

        $user = $request->user();

        abort_if(
            $user->role === User::ROLE_TEKNISI && $sesi->teknisi_id !== $user->id,
            404,
        );
    }

    /** Jaring pengaman multi-tenant: PT lain nggak boleh bisa baca sesi kita. */
    private function pastikanSatuOrganisasi(Request $request, CalibrationSession $sesi): void
    {
        // Diteruskan ke PenjagaOrganisasi: satu tempat yang memutuskan dan
        // satu tempat yang MENCATAT percobaannya. Perilaku dari luar identik
        // (404 yang sama); yang ditambahkan cuma jejaknya di audit_logs.
        PenjagaOrganisasi::pastikanSatu($request, $sesi);
    }
}
