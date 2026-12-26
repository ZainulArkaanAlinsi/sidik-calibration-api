<?php

namespace App\Models;

use App\Models\Concerns\Diaudit;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * @mixin IdeHelperCalibrationSession
 */
#[Fillable([
    'organization_id', 'equipment_id', 'order_item_id', 'teknisi_id', 'client_request_id', 'standard_id', 'reviewed_by',
    'calibration_method_id', 'thermohygro_standard_id',
    'nomor_sesi', 'nomor_order', 'input_method', 'status', 'keputusan', 'tanggal_kalibrasi',
    'tanggal_terima', 'lokasi', 'lokasi_nama', 'room_id', 'suhu_ruang', 'suhu_ketidakpastian', 'kelembaban',
    'kelembaban_ketidakpastian', 'suhu_awal', 'suhu_akhir', 'kelembaban_awal', 'kelembaban_akhir',
    // Parameter kondisi lingkungan KETIGA, cuma dipakai Gas Detector — lihat
    // migrasi 2026_08_20_100000.
    'tekanan_awal', 'tekanan_akhir', 'tekanan_udara', 'tekanan_ketidakpastian',
    // Kolom `Time` di tabel Env. Condition — lihat migrasi 2026_08_13_170000.
    'waktu_awal', 'waktu_akhir',
    'catatan_revisi', 'revisi_field', 'catatan_teknisi', 'submitted_at', 'reviewed_at',
    // Identitas alat & pemilik seperti yang DICATAT TEKNISI di lembar kerja —
    // bukan salinan master. Lihat migrasi 2026_07_29_120000.
    'alat_model', 'alat_serial_number', 'alat_merk', 'pemilik_nama', 'pemilik_alamat',
    // Rentang ukur / kapasitas / resolusi versi teknisi — lihat migrasi
    // 2026_08_13_100000.
    'spesifikasi_alat',
    // Snapshot hasil olah data Autoklaf (JSON) — alat ke-8 nggak lewat
    // raw_measurements/uncertainty_calculations. Lihat migrasi 2026_08_19_120000.
    'hasil_autoclave',
    // Mode kalibrasi (measure/source) & tipe sensor termokopel — dua-duanya
    // nentuin ANGKA di sesi TITS, dan dua-duanya milik sesi bukan alat. Lihat
    // migrasi 2026_08_21_100000.
    'mode_kalibrasi', 'tipe_sensor',
    // Alat bantu (dryblock A/B, oilbath satu/dua), tipe pencelupan termometer
    // gelas, dan tiga pembacaan uji titik es — tiganya nentuin ANGKA di sesi
    // alat ke-18..20. Lihat migrasi 2026_08_26_120000.
    'alat_bantu', 'tipe_pencelupan', 'titik_es',
])]
class CalibrationSession extends Model
{
    /**
     * `SoftDeletes` HANYA dipakai arsip draf (`ArsipDrafSesiController`): draf
     * yang diarsipkan hilang dari semua kueri biasa, dan pembacaan mentah
     * serta hasil hitungnya tidak dihapus. Arsip ditulis lewat query builder
     * bersyarat + `catatAudit()` (alasan di jejak), bukan `$sesi->delete()`.
     *
     * Konsekuensi yang HARUS diingat penulis kueri baru: pembangkit nomor
     * (`nomorSesiBerikutnya`) dan pencarian replay `client_request_id`
     * memakai `withTrashed()` -- nomor sesi yang pernah terbit tidak dipakai
     * ulang, dan indeks unik tetap memegang baris yang terarsip.
     */
    use Diaudit, HasFactory, SoftDeletes;

    /** Metadata server; tidak ikut `toArray()`/JSON model mana pun. */
    protected $hidden = ['cmc_snapshot'];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_MENUNGGU_APPROVAL = 'menunggu_approval';

    /**
     * Admin sudah memeriksa dan mengajukan; pengesah belum mengesahkan
     * (gerbang pengesahan, keputusan 26 Sep 2026).
     *
     * Status ini yang membuat "masih bisa dibalik" bisa dijanjikan tanpa
     * melanggar ISO/IEC 17025 §7.8.8: di sini BELUM ADA sertifikat, belum ada
     * nomor yang terpakai, belum ada PDF yang keluar. Begitu pindah ke
     * `DISETUJUI`, pintu itu tertutup permanen.
     */
    public const STATUS_MENUNGGU_PENGESAHAN = 'menunggu_pengesahan';

    public const STATUS_DISETUJUI = 'disetujui';

    public const STATUS_PERLU_REVISI = 'perlu_revisi';

    /**
     * Sesi disetujui yang SUDAH punya sertifikat tidak bisa diturunkan lagi
     * lewat Eloquent.
     *
     * ## Kegagalan yang ditutup penjagaan ini
     *
     * Dua puluh enam seeder menanam sesi contohnya dengan
     * `CalibrationSession::updateOrCreate(['organization_id','nomor_sesi'], [… 'status' =>
     * STATUS_MENUNGGU_APPROVAL …])`. Pola itu nggak membedakan baris contoh yang
     * belum disentuh dari baris yang sudah maju — dan di produksi bedanya mahal:
     *
     * 1. 7 Sep 2026 seeder menanam enam sesi contoh.
     * 2. 15–18 Sep keenamnya DISETUJUI lewat panel, dan approval mengalokasikan
     *    nomor sertifikat resmi `CAL/2026/09/0011`–`0017`.
     * 3. 18 Sep 12:55 seeder dijalankan ulang. `updateOrCreate` menimpa balik
     *    `status` ke `menunggu_approval`; `reviewed_by`/`reviewed_at` nggak ikut
     *    ditulis seeder jadi tetap tertinggal — barisnya jadi mustahil: pernah
     *    ditinjau, tapi statusnya menunggu ditinjau.
     * 4. `SapuSertifikatTertunda` cuma menyapu sesi `disetujui`, jadi keenam
     *    sertifikatnya berhenti di `menunggu_generate` SELAMANYA, memegang nomor
     *    resmi yang nggak pernah terbit.
     *
     * Nol error muncul di keempat langkah itu.
     *
     * ## Kenapa di model, bukan di seeder
     *
     * Menambal 26 seeder berarti seeder ke-27 bisa lupa — dan lupanya nggak
     * menghasilkan error, cuma satu baris produksi yang diam-diam mundur. Di
     * sini satu aturan menjaga SEMUA penulis Eloquent sekaligus.
     *
     * ## Kenapa menahan kolomnya, bukan melempar
     *
     * Melempar membatalkan seluruh `db:seed` di tengah jalan dan meninggalkan
     * seed separuh jadi — mengganti satu masalah dengan yang lebih berantakan.
     * Yang ditahan CUMA kolom `status`; atribut lain di penulisan yang sama
     * tetap tersimpan, dan penurunannya dicatat ke log berikut nomor sesi &
     * nomor sertifikatnya supaya kebaca siapa yang mencoba.
     *
     * Jalur approve di `CalibrationController` memakai query builder
     * (`whereKey()->update()`), yang memang TIDAK lewat sini — dan itu nggak
     * apa-apa: dia cuma menggerakkan status NAIK ke `disetujui`.
     *
     * Dijaga `SesiDisetujuiTidakBisaDimundurkanTest`.
     */
    /**
     * Dilonggarkan HANYA oleh `TarikSertifikat` (K-50-03): sesi `disetujui`
     * yang sertifikatnya ditarik boleh kembali ke `menunggu_approval`. Bendera
     * ini tidak boleh dinyalakan di tempat lain — lihat `tanpaPenjagaMundur()`.
     */
    private static bool $izinkanMundur = false;

    /**
     * Jalankan [$aksi] dengan penjaga penurunan status dimatikan, lalu NYALAKAN
     * lagi apa pun hasilnya. Satu-satunya pemanggil: `App\Services\TarikSertifikat`.
     *
     * @template T
     *
     * @param  callable(): T  $aksi
     * @return T
     */
    public static function tanpaPenjagaMundur(callable $aksi): mixed
    {
        self::$izinkanMundur = true;

        try {
            return $aksi();
        } finally {
            self::$izinkanMundur = false;
        }
    }

    protected static function booted(): void
    {
        static::updating(function (self $sesi): void {
            if (self::$izinkanMundur || ! $sesi->isDirty('status')) {
                return;
            }

            if ($sesi->getOriginal('status') !== self::STATUS_DISETUJUI) {
                return;
            }

            // Syaratnya SEMPIT: cuma sesi yang sudah punya baris sertifikat.
            //
            // Tanpa batas ini penjagaannya kelewat lebar dan memecahkan hal yang
            // sah: di dalam SATU kali `db:seed`, seeder menulis ulang barisnya
            // sendiri — ada sesi yang lahir `disetujui` lalu dikoreksi jadi
            // `draft` oleh penulisan berikutnya di seed yang sama. Menahan
            // koreksi itu bikin `BekalAlatBaruTest` nggak menemukan satu pun
            // sesi draft, jatuh ke sesi disetujui, lalu 422.
            //
            // Dan memang bukan itu kerugiannya. Sesi disetujui yang belum punya
            // sertifikat turun status nggak menelantarkan apa pun; yang mahal
            // penurunan yang meninggalkan sertifikat memegang NOMOR RESMI tanpa
            // ada lagi yang akan menyelesaikannya.
            $nomorSertifikat = $sesi->certificate()->value('nomor');

            if ($nomorSertifikat === null) {
                return;
            }

            Log::warning('Penurunan status sesi yang sudah disetujui ditahan.', [
                'sesi_id' => $sesi->getKey(),
                'nomor_sesi' => $sesi->getOriginal('nomor_sesi'),
                'status_diminta' => $sesi->getAttribute('status'),
                'nomor_sertifikat' => $nomorSertifikat,
            ]);

            // Dikembalikan ke nilai asli SEBELUM `getDirty()` dibaca
            // `performUpdate()`, jadi kolomnya nggak ikut terkirim ke database.
            $sesi->setAttribute('status', self::STATUS_DISETUJUI);
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'tanggal_kalibrasi' => 'date',
            'tanggal_terima' => 'date',
            // Kode kolom yang diminta admin dibetulin waktu nolak.
            'revisi_field' => 'array',
            // Kunci → nilai apa adanya yang diketik teknisi, mis.
            // `rentang_ukur_transmitan` → `0-100`. Kuncinya ditentuin bentuk
            // lembar kerja, bukan dikarang HP.
            'spesifikasi_alat' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            // Gerbang pengesahan. Tanpa cast, antrean pengesahan memanggil
            // diffInDays() di atas string dan meledak di layar super admin.
            'diajukan_pada' => 'datetime',
            'disahkan_pada' => 'datetime',
            'berlaku_sampai_diminta' => 'date',
            'suhu_ruang' => 'float',
            'suhu_ketidakpastian' => 'float',
            'kelembaban' => 'float',
            'kelembaban_ketidakpastian' => 'float',
            'suhu_awal' => 'float',
            'suhu_akhir' => 'float',
            'kelembaban_awal' => 'float',
            'kelembaban_akhir' => 'float',
            'tekanan_awal' => 'float',
            'tekanan_akhir' => 'float',
            'tekanan_udara' => 'float',
            'tekanan_ketidakpastian' => 'float',
            // Snapshot hasil olah data Autoklaf (Section A/B/C + budget + input).
            'hasil_autoclave' => 'array',
            // Isian asli teknisi, tulis-sekali (K-50-01). Tidak fillable.
            'input_asli' => 'array',
            // Tiga pembacaan uji titik es termometer gelas — yang dipakai
            // rentangnya (Tmax − Tmin), dihitung ulang tiap kali, bukan
            // disimpan jadi.
            'titik_es' => 'array',
            // Snapshot baris CMC kemampuan yang dipakai hitungan (`App\Support\SnapshotCmc`); null = sesi lama.
            'cmc_snapshot' => 'array',
        ];
    }

    /** Sesi Autoklaf — hasilnya di `hasil_autoclave`, bukan di titik ukur. */
    public function adalahAutoclave(): bool
    {
        return $this->hasil_autoclave !== null;
    }

    /** Kolom `Time` baris `First` di Env. Condition. */
    protected function waktuAwal(): Attribute
    {
        return self::jam();
    }

    /** Kolom `Time` baris `End` di Env. Condition. */
    protected function waktuAkhir(): Attribute
    {
        return self::jam();
    }

    /**
     * Jam lembar kerja: DISIMPAN `H:i:s`, DIBACA `H:i`.
     *
     * Normalisasinya bukan kerapian, tapi syarat biar hasilnya sama di dua mesin
     * database yang dipakai proyek ini. Kolom `time` MySQL selalu memulangkan
     * `08:30:00`, sementara SQLite (yang dipakai test) memulangkan persis apa
     * yang ditulis — `08:30` kalau itu yang dikirim HP. Tanpa normalisasi, test
     * hijau di SQLite dan responsnya beda bentuk di produksi.
     *
     * `H:i` yang dibaca balik ngikut kertasnya: kolom `Time` di lembar kerja
     * ditulis jam:menit, detiknya nggak pernah ada.
     */
    private static function jam(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $nilai): ?string => $nilai === null || $nilai === ''
                ? null
                : substr($nilai, 0, 5),
            // Nilai ngawur sengaja dibiarkan melempar, bukan diam-diam jadi
            // null: jam yang hilang tanpa suara lebih susah ketahuan daripada
            // sesi yang gagal disimpan.
            set: static fn (?string $nilai): ?string => $nilai === null || trim($nilai) === ''
                ? null
                : Carbon::parse(trim($nilai))->format('H:i:s'),
        );
    }

    /**
     * Field administratif — dihapus dari layar teknisi (spesifikasi poin 1) dan
     * dibuang dari payload-nya sama `CalibrationRequest`.
     *
     * Isinya: Order Number, Calibration Method, plus ketidakpastian kondisi
     * ruang (angka ± di Env. Condition — datangnya dari sertifikat thermohygro,
     * bukan dari yang dilihat teknisi di lapangan).
     *
     * `tanggal_terima`, `suhu_ruang`, `kelembaban`, dan `room_id` SENGAJA nggak
     * di sini: itu fakta lapangan yang cuma teknisi yang tau, dan spesifikasi
     * nggak nyuruh dihapus dari layar teknisi.
     *
     * **`thermohygro_standard_id` DIKELUARKAN 29 Juli 2026.** Awalnya masuk
     * sini ngikut spesifikasi poin 1, tapi di praktiknya salah: unit thermohygro
     * mana yang kepakai itu fakta lapangan — teknisi yang bawa TH-2 ke lokasi
     * pelanggan atau makai TH-4 di lab, dan admin nggak punya cara tau selain
     * nanya. Selama field ini administratif, kiriman teknisi buat kolom
     * "6. Thermohygro used" dibuang diam-diam sama `prepareForValidation()` —
     * kolomnya keisi di HP, nyampe server jadi null.
     *
     * @return array<int, string>
     */
    public static function fieldAdmin(): array
    {
        // `calibration_method_id` KELUAR dari daftar ini (26 Agt 2026).
        //
        // Metode kalibrasi itu keputusan lapangan: teknisi yang tahu alatnya
        // dikalibrasi dengan metode mana, dan buat alat yang BARU didaftarkan
        // dari lembar kerja, nggak ada admin yang bisa mengisinya lebih dulu.
        // Selama dia di sini, `CalibrationRequest::prepareForValidation()`
        // membuangnya dari tiap kiriman teknisi — DIAM-DIAM, karena memang
        // sengaja dibuang bukan ditolak. Teknisi memilih metodenya, menekan
        // kirim, dan kolomnya sampai di admin dalam keadaan kosong.
        //
        // Yang TETAP admin-only: nomor order (nomor administratif lab) dan dua
        // kolom ketidakpastian kondisi lingkungan (dihitung dari sertifikat
        // thermohygro, bukan diketik siapa pun).
        return [
            'nomor_order',
            'suhu_ketidakpastian', 'kelembaban_ketidakpastian',
        ];
    }

    /** Kode 422 waktu sesi disetujui tanpa Order Number (K-49-14). Dibaca aplikasi — jaga stabil. */
    public const KODE_NOMOR_ORDER_WAJIB = 'nomor_order_wajib';

    public const PESAN_NOMOR_ORDER_WAJIB = 'Order Number belum diisi. Master Data (atau super admin) wajib '
        .'mengisinya di Data administrasi sebelum sesi disetujui — nomor itu tercetak di sertifikat.';

    /**
     * Order Number kosong atau cuma spasi?
     *
     * Satu penjaga untuk dua pintu persetujuan — `CalibrationController::approve()`
     * dan tombol Setujui panel — supaya tidak ada pintu yang meloloskan sesi
     * tanpa Order Number sementara pintu lain menahannya. Nilainya diisi Master
     * Data atau super admin (teknisi dibuang di `prepareForValidation()`), jadi
     * sesi yang kosong berarti pemeriksa belum melengkapinya, bukan teknisi lalai.
     */
    public function nomorOrderKosong(): bool
    {
        return trim((string) $this->nomor_order) === '';
    }

    /**
     * Titik ukur yang NENTUIN hasil sesi: yang marginnya paling mepet ke batas
     * toleransi (|error| + U terbesar).
     *
     * Sesi punya banyak titik, tapi sertifikat cuma nampilin satu keputusan —
     * dan keputusannya digerakin sama titik terburuk. Satu titik FAIL bikin
     * seluruh sesi FAIL, walaupun titik lainnya lolos semua.
     */
    /**
     * Ringkasan status sertifikat SEMUA standar yang kepakai di sesi ini —
     * jadi banner merah di kepala lembar kerja ("ONE OR MORE STANDARD EXPIRED").
     *
     * Yang dihitung: standar default sesi, thermohygro, standar per titik ukur
     * (buffer pH 4/7/10 masing-masing punya sertifikat sendiri), dan baris Usage
     * Check. Diambil dari relasi yang UDAH dimuat — jangan nambah query di sini,
     * ini kepanggil buat tiap baris di daftar sesi.
     *
     * Yang dilaporin status TERBURUK: satu standar kadaluarsa udah cukup bikin
     * seluruh sesi nggak bisa diterbitin, jadi banner-nya nggak boleh kalem cuma
     * karena standar lain masih valid.
     *
     * @return array{ringkasan: string, pesan: string|null, standar: list<array{id: int, nama: string|null, status: string, hari_menuju_kadaluarsa: int|null}>}
     */
    public function statusStandar(int $ambangHari): array
    {
        $semua = collect([$this->standard, $this->thermohygro])
            ->concat($this->uncertaintyCalculations->pluck('standard'))
            ->concat($this->relationLoaded('standarDicek') ? $this->standarDicek : [])
            // Saringnya per tipe, bukan `filter()` polos. Yang masuk ke sini
            // harus `Standard` — `map(fn (Standard $s))` di bawah bertipe keras,
            // jadi satu isian nyeleneh bikin SELURUH daftar sesi mati 500, bukan
            // cuma barisnya. Pernah kejadian: kolom teks lama `thermohygro`
            // nutupin relasi senama, dibersihin migrasi 2026_07_29_090000.
            ->filter(fn (mixed $s): bool => $s instanceof Standard)
            // Standar yang sama bisa nongol dari dua jalur (mis. standar default
            // sesi juga kepakai di titik pertama) — cukup dihitung sekali.
            ->unique('id')
            ->values();

        $rincian = $semua
            ->map(fn (Standard $s): array => [
                'id' => $s->id,
                'nama' => $s->nama,
                'status' => $s->statusKalibrasi($ambangHari),
                'hari_menuju_kadaluarsa' => $s->hariMenujuKadaluarsa(),
            ])
            ->all();

        $status = array_column($rincian, 'status');

        $ringkasan = match (true) {
            in_array(Standard::STATUS_EXPIRED, $status, true) => Standard::STATUS_EXPIRED,
            in_array(Standard::STATUS_WARNING, $status, true) => Standard::STATUS_WARNING,
            default => Standard::STATUS_VALID,
        };

        return [
            'ringkasan' => $ringkasan,
            // Teks banner udah siap tampil — mobile jangan nyusun sendiri, biar
            // kalimatnya sama sama yang tercetak di lembar kerja. `null` = nggak
            // ada banner sama sekali (semua standar aman).
            'pesan' => match ($ringkasan) {
                Standard::STATUS_EXPIRED => 'ONE OR MORE STANDARD EXPIRED',
                Standard::STATUS_WARNING => 'ONE OR MORE STANDARD NEAR EXPIRY',
                default => null,
            },
            'standar' => $rincian,
        ];
    }

    public function titikPenentu(): ?UncertaintyCalculation
    {
        return $this->uncertaintyCalculations
            ->sortByDesc(fn (UncertaintyCalculation $titik): float => abs($titik->error) + $titik->ketidakpastian_diperluas)
            ->first();
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Equipment, $this> */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /**
     * Alat yang diterima lewat order, kalau sesinya emang lahir dari order.
     * Nullable: sesi lama (sebelum ada entitas order) dan sesi dadakan yang
     * dibikin teknisi langsung nggak punya ini.
     *
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function teknisi(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teknisi_id');
    }

    /**
     * Admin yang memeriksa & mengajukan (approve/reject).
     *
     * BUKAN penandatangan sertifikat, dan bukan pengesahnya — itu
     * `penandatangan()` dan `pengesah()`. Komentar di sini pernah menyebutnya
     * "penandatangan sertifikat", dan itu benar sampai gerbang pengesahan
     * 26 Sep 2026 memisahkan ketiganya. Jangan disatukan lagi: yang memeriksa
     * angka, yang mengesahkan dokumen, dan yang namanya tercetak di kertas
     * adalah tiga peran berbeda, dan pemisahan itu yang diperiksa asesor
     * (ISO/IEC 17025 §6.2).
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Admin yang mengajukan sertifikat ini untuk disahkan. */
    public function pengaju(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diajukan_oleh');
    }

    /**
     * Yang MENGESAHKAN — kolom yang ditunjuk auditor kalau bertanya "siapa yang
     * mengesahkan dokumen ini". Berdiri sendiri, tidak pernah ditimpa
     * `reviewed_by` yang tertimpa lagi kalau sesinya dikembalikan lalu diajukan
     * ulang.
     */
    public function pengesah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disahkan_oleh');
    }

    /**
     * Yang namanya TERCETAK di kotak tanda tangan. Null = pakai
     * `organizations.settings.penandatangan_nama`, persis seperti sebelumnya.
     */
    public function penandatangan(): BelongsTo
    {
        return $this->belongsTo(User::class, 'penandatangan_user_id');
    }

    /**
     * `withTrashed()` itu WAJIB di sini, bukan pemanis.
     *
     * Standar yang dipensiunin di-soft-delete. Tanpa ini, sesi kalibrasi dari
     * tahun lalu bakal balikin `standar_acuan: null` begitu standarnya dihapus —
     * ketertelusurannya ilang, padahal itu justru yang dicari asesor waktu audit.
     *
     * Dipanggil sebagai statement, bukan dirantai: `withTrashed()` nyetel
     * query relasinya di tempat, tapi tipe baliknya `Builder` (lewat `@mixin`
     * di `Relation`), bukan `BelongsTo`. Dirantai bikin nilai balik method ini
     * bohong sama tipe yang dideklarasi.
     *
     * @return BelongsTo<Standard, $this>
     */
    public function standard(): BelongsTo
    {
        $relasi = $this->belongsTo(Standard::class);
        $relasi->withTrashed();

        return $relasi;
    }

    /** Ruangan lab tempat sesi dikerjain — "Calibration Location" di sertifikat. */
    /** @return BelongsTo<Room, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * Thermohygro yang dipakai nyatet kondisi ruang. `withTrashed()` dengan
     * alasan yang sama kayak `standard()`: ketertelusuran sertifikat lama.
     *
     * @return BelongsTo<Standard, $this>
     */
    public function thermohygro(): BelongsTo
    {
        $relasi = $this->belongsTo(Standard::class, 'thermohygro_standard_id');
        $relasi->withTrashed();

        return $relasi;
    }

    /**
     * IK yang dipakai. `withTrashed()` — revisi IK yang dipensiunin tetap harus
     * kebaca di sertifikat yang diterbitin waktu revisi itu masih berlaku.
     *
     * @return BelongsTo<CalibrationMethod, $this>
     */
    public function calibrationMethod(): BelongsTo
    {
        $relasi = $this->belongsTo(CalibrationMethod::class, 'calibration_method_id');
        $relasi->withTrashed();

        return $relasi;
    }

    /**
     * Kolom "Usage Check" di lembar kerja: standar mana aja yang dicentang
     * teknisi. `withoutGlobalScope(SoftDeletingScope::class)` dengan alasan yang
     * sama kayak `standard()` — standar yang udah dipensiunin tetap harus
     * kebaca di lembar kerja & sertifikat lama.
     *
     * @return BelongsToMany<Standard, $this>
     */
    public function standarDicek(): BelongsToMany
    {
        // Urutannya DIPATOK, alasannya sama dengan [uncertaintyCalculations]:
        // standar "Usage Check" ikut masuk tabel ketertelusuran sertifikat, di
        // ekor daftar yang lahir dari titik ukur. Diurutkan `standards.id` —
        // urutan standar itu didaftarkan di master lab, yang stabil dan tidak
        // ikut berubah waktu barisnya di-update.
        return $this->belongsToMany(Standard::class, 'calibration_session_standard')
            ->withPivot(['dipakai', 'keterangan'])
            ->withTimestamps()
            ->withoutGlobalScope(SoftDeletingScope::class)
            ->orderBy('standards.id');
    }

    /**
     * Akun yang menyembunyikan sesi ini dari layar Riwayat-nya sendiri (§47,
     * keputusan pemilik 8 Okt 2026). Preferensi tampilan per akun — sesi,
     * pembacaan, sertifikat, dan audit tidak berubah, dan akun lain tetap
     * melihatnya. Dibaca lewat `withExists` di `CalibrationController::index()`.
     *
     * @return BelongsToMany<User, $this>
     */
    public function penyembunyi(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'riwayat_tersembunyi', 'calibration_session_id', 'user_id')
            ->withTimestamps();
    }

    /**
     * @return HasMany<RawMeasurement, $this>
     *
     * Urutannya DIPATOK, lihat alasan panjangnya di [uncertaintyCalculations].
     * Yang kena di sini `snapshot['satuan']`, yang diambil dari
     * `rawMeasurements->first()?->satuan`: tanpa urutan pasti, "baris pertama"
     * itu baris mana pun yang kebetulan dikembalikan database.
     */
    /**
     * Baris termokopel (`sesudah_adjustment`) yang dibaca gerbang terbit
     * Enclosure (`EnclosureProfileBase::penahanTerbit()`).
     *
     * Relasi TERPISAH dari [rawMeasurements] karena dua alasan: (1)
     * `CalibrationResource` menampilkan `pembacaan_mentah` begitu
     * `rawMeasurements` termuat, jadi memuatnya demi gerbang menggembungkan
     * respons daftar; (2) relasi ini di-eager-load bersama daftar sesi (satu
     * query untuk satu halaman, bukan satu per sesi) dan cuma memuat baris
     * termokopel, bukan seluruh pembacaan semua alat.
     */
    public function pembacaanTahanTerbit(): HasMany
    {
        return $this->hasMany(RawMeasurement::class)
            ->where('tahap', 'sesudah_adjustment')
            ->where('peran_sensor', 'termokopel')
            ->orderBy('titik_ke')
            ->orderBy('pembacaan_ke')
            ->orderBy('id');
    }

    public function rawMeasurements(): HasMany
    {
        return $this->hasMany(RawMeasurement::class)
            ->orderBy('titik_ke')
            ->orderBy('pembacaan_ke')
            ->orderBy('id');
    }

    /**
     * @return HasMany<UncertaintyCalculation, $this>
     *
     * ## Kenapa urutannya dipatok
     *
     * SQL tidak menjamin urutan baris tanpa `ORDER BY` — dan MySQL memang
     * memakai kebebasan itu; urutannya bisa bergeser sesudah `UPDATE`.
     *
     * Itu bocor ke dokumen yang sudah terbit. `CertificateSnapshotBuilder::
     * standarDigunakan()` membaca relasi ini apa adanya, dan hasilnya dicetak
     * apa adanya jadi tabel "Standards Used" di sertifikat terakreditasi. 3 Sep
     * 2026, dua kali `sertifikat:bangun-ulang` berturut-turut di MySQL yang sama
     * dengan kode yang sama memberi hasil beda-beda: tiga sertifikat berpindah
     * antara "berubah" dan "nggak berubah" tiap jalan, dan tiap jalan menulis
     * ulang PDF-nya. Dibuktikan dengan membalik urutan koleksinya: snapshot-nya
     * ikut berubah, cuma di kunci `standar_digunakan`.
     *
     * Nol error muncul, dan 2.938 test tetap hijau — karena test jalan di
     * SQLite, yang urutannya kebetulan stabil. Produksi MySQL, tidak.
     *
     * `titik_ke` yang di depan itu pilihan pemilik lab: tabel ketertelusuran
     * mengikuti urutan titik ukur, sama seperti lembar kerjanya. `id` cuma
     * pemecah seri — alat yang satu titiknya punya beberapa baris (Chlorine
     * Free/Total, Spectrophotometer tiga blok) butuh itu supaya `sortBy`
     * yang stabil tidak jatuh balik ke urutan database.
     */
    public function uncertaintyCalculations(): HasMany
    {
        return $this->hasMany(UncertaintyCalculation::class)
            ->orderBy('titik_ke')
            ->orderBy('id');
    }

    /**
     * Keputusan SESI yang seharusnya, diturunkan dari keputusan titik-titiknya.
     *
     * Aturannya cuma empat baris, tapi tiga pemakainya dulu tahu sendiri-
     * sendiri dan dua di antaranya sempat beda bunyi:
     *
     *  - `CalibrationController` waktu menyimpan sesi,
     *  - `CalibrationValidator` waktu memeriksa sesi tersimpan,
     *  - seeder yang menyusun sesi contoh tanpa lewat API.
     *
     * Validator sempat cuma `contains FAIL ? FAIL : PASS`, jadi sesi yang SEMUA
     * titiknya tidak divonis dituntut ber-keputusan `PASS` — padahal tidak ada
     * satu pun kriteria kelulusan yang pernah diperiksa. Itu kelas kekeliruan
     * yang sama dengan `default => PASS` yang dulu menstempel sesi
     * Conductivity & Spectrophotometer lulus.
     *
     * Empat kemungkinannya:
     *
     *  - **`null` kalau belum ada titik yang kehitung.** Lembar setengah jadi
     *    nggak punya hasil, dan nulis "PASS" di situ jauh lebih berbahaya
     *    daripada ngosongin.
     *  - **`FAIL` kalau ADA satu titik yang FAIL.** Satu titik jatuh bikin
     *    seluruh sesi jatuh.
     *  - **`null` kalau SEMUA titiknya nggak divonis.** Alat tanpa batas
     *    keberterimaan (Autoklaf, DO Meter, Gas Detector), atau Viscometer yang
     *    spindle & RPM-nya belum diisi sehingga MPE-nya nggak bisa dihitung.
     *  - **`PASS`** buat sisanya.
     *
     * @param  Collection<int, UncertaintyCalculation>  $titik
     */
    public static function keputusanDariTitik($titik): ?string
    {
        return match (true) {
            $titik->isEmpty() => null,
            $titik->contains('keputusan', 'FAIL') => 'FAIL',
            $titik->every(fn (UncertaintyCalculation $t): bool => $t->keputusan === null) => null,
            default => 'PASS',
        };
    }

    /**
     * Sertifikat ASLI sesi ini — revisinya (`revision_of` terisi) tidak ikut.
     *
     * Sejak revisi ada (1 Okt 2026, §38), satu sesi bisa punya beberapa baris
     * sertifikat. `hasOne` tanpa saringan ini memulangkan baris mana pun yang
     * kebetulan pertama, dan `GenerateCertificate::handle()` yang
     * `updateOrCreate` lewat relasi ini bakal MENIMPA nomor & token revisi
     * dengan milik sertifikat asli. Revisi terbaru dibaca lewat
     * `Certificate::revisiTerakhir()`.
     *
     * @return HasOne<Certificate, $this>
     */
    public function certificate(): HasOne
    {
        return $this->hasOne(Certificate::class)->whereNull('revision_of');
    }
}
