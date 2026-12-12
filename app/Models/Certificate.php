<?php

namespace App\Models;

use App\Models\Concerns\Diaudit;
use App\Services\Pencarian\NormalisasiNomor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @mixin IdeHelperCertificate
 */
#[Fillable([
    'organization_id', 'calibration_session_id', 'issued_by', 'revision_of', 'revisi_ke', 'nomor', 'qr_token',
    'qr_payload', 'snapshot', 'validasi', 'pdf_path', 'xlsx_path', 'diterbitkan_pada',
    'berlaku_sampai', 'status', 'alasan_revisi', 'catatan_pelanggan',
    'dibatalkan_pada', 'dibatalkan_oleh', 'alasan_pembatalan',
    'ditarik_pada', 'ditarik_oleh', 'alasan_ditarik',
])]
class Certificate extends Model
{
    use Diaudit, HasFactory;

    public const STATUS_MENUNGGU_GENERATE = 'menunggu_generate';

    public const STATUS_TERBIT = 'terbit';

    public const STATUS_GAGAL = 'gagal';

    /** Final (K38-3). PDF-nya tetap diarsip untuk lab, tidak untuk pelanggan & QR. */
    public const STATUS_DIBATALKAN = 'dibatalkan';

    /**
     * Ditarik kembali ke lembar kerja (K-50-03). Bukan final seperti `dibatalkan`:
     * sesinya kembali ke `menunggu_approval` dan, sesudah disetujui lagi, terbit
     * ulang sebagai `<nomor>-R<n>` yang menggantikan baris ini. Baris, PDF, dan
     * QR-nya tetap ada; PDF-nya tidak diberikan lagi ke publik.
     */
    public const STATUS_DITARIK = 'ditarik';

    /**
     * Status revisi yang MENGGANTIKAN pendahulunya.
     *
     * `dibatalkan` ikut karena pembatalan revisi tidak menghidupkan pendahulu
     * (K38-2): X yang sudah digantikan X′ tetap digantikan walau X′ lalu
     * dibatalkan. `menunggu_generate` & `gagal` TIDAK ikut — revisi yang belum
     * pernah jadi dokumen tidak boleh mematikan sertifikat asalnya, kalau
     * begitu alatnya kehilangan jadwal gara-gara dokumen yang tidak pernah ada.
     */
    public const STATUS_PENGGANTI = [self::STATUS_TERBIT, self::STATUS_DIBATALKAN];

    /** Label dokumen yang dibaca manusia (lab & pelanggan). */
    public const DOKUMEN_BERLAKU = 'berlaku';

    public const DOKUMEN_DIGANTIKAN = 'digantikan';

    public const DOKUMEN_DIBATALKAN = 'dibatalkan';

    public const DOKUMEN_BELUM_TERBIT = 'belum_terbit';

    public const DOKUMEN_DITARIK = 'ditarik';

    /** Isi `nomor_norm` (bahan pencarian berindeks) tiap kali `nomor` ditulis. */
    protected static function booted(): void
    {
        static::saving(function (self $c): void {
            if ($c->isDirty('nomor') || $c->nomor_norm === null) {
                $c->nomor_norm = NormalisasiNomor::kunci((string) $c->nomor);
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'diterbitkan_pada' => 'date',
            'berlaku_sampai' => 'date',
            'dibatalkan_pada' => 'datetime',
            'ditarik_pada' => 'datetime',
            'revisi_ke' => 'integer',
            'snapshot' => 'array',
            'validasi' => 'array',
        ];
    }

    /**
     * Baris yang BELUM digantikan revisi yang sah. Satu definisi untuk semua
     * pintu (jadwal alat, daftar pelanggan, halaman QR) — kalau tiap pintu
     * menulis versinya sendiri, suatu hari satu pintu bilang "berlaku" untuk
     * dokumen yang pintu lain bilang "digantikan".
     *
     * @param  Builder<Certificate>  $query
     */
    public function scopeBelumDigantikan(Builder $query): void
    {
        $tabel = $this->getTable();

        $query->whereNotExists(fn (QueryBuilder $pengganti) => $pengganti
            ->selectRaw('1')
            ->from($tabel.' as pengganti')
            ->whereColumn('pengganti.revision_of', $tabel.'.id')
            ->whereIn('pengganti.status', self::STATUS_PENGGANTI));
    }

    /**
     * Revisi (terbit/dibatalkan) yang MENENTUKAN STATUS baris ini — yang
     * membuatnya `digantikan` — atau null.
     *
     * Ini jawaban untuk "apakah baris ini sudah digantikan?", BUKAN untuk
     * "siapa penggantinya yang berlaku?" (itu `penggantiSah()`): revisi yang
     * dibatalkan tetap membuat pendahulunya `digantikan` (K38-2), tapi ia
     * bukan dokumen yang berlaku sehingga tidak boleh ditunjuk sebagai
     * pengganti.
     */
    public function revisiPenentuStatus(): ?self
    {
        return self::query()
            ->where('revision_of', $this->getKey())
            ->whereIn('status', self::STATUS_PENGGANTI)
            ->latest('id')
            ->first();
    }

    /**
     * Revisi yang dihitung sebagai PENGGANTI SAH: hanya yang `terbit`. Revisi
     * yang dibatalkan (juga yang masih diantre atau gagal) bukan dokumen yang
     * berlaku, jadi tidak ada yang bisa ditunjuk sebagai "yang berlaku
     * sekarang" — sama dengan `SertifikatPelangganResource::digantikan_oleh`.
     * Statusnya tetap `digantikan` lewat `revisiPenentuStatus()`.
     */
    public function penggantiSah(): ?self
    {
        return self::yangSah($this->revisiPenentuStatus());
    }

    /**
     * Saring satu revisi yang sudah dipegang pemanggil (tanpa query lagi):
     * hanya `terbit` yang lolos sebagai pengganti sah.
     */
    public static function yangSah(?self $revisi): ?self
    {
        return $revisi?->status === self::STATUS_TERBIT ? $revisi : null;
    }

    /**
     * `berlaku` · `digantikan` · `dibatalkan` · `belum_terbit`.
     *
     * `dibatalkan` menang atas `digantikan`: pembatalan ditolak untuk baris
     * yang punya revisi, jadi dua-duanya tidak mungkin bersamaan — tapi kalau
     * datanya pernah begitu, label yang paling keras yang ditampilkan.
     */
    public function statusDokumen(): string
    {
        return self::labelDokumen((string) $this->status, $this->revisiPenentuStatus()?->status);
    }

    /**
     * Versi tanpa query untuk layar daftar: pemanggil sudah memegang status
     * revisi terakhirnya (relasi `revisiTerakhir` yang dimuat sekali).
     * Rantai revisi linear — satu sertifikat paling banyak punya satu revisi —
     * jadi revisi terakhir adalah SATU-SATUNYA revisinya.
     */
    public static function labelDokumen(string $status, ?string $statusRevisi): string
    {
        return match (true) {
            $status === self::STATUS_DIBATALKAN => self::DOKUMEN_DIBATALKAN,
            $status === self::STATUS_DITARIK => self::DOKUMEN_DITARIK,
            $status !== self::STATUS_TERBIT => self::DOKUMEN_BELUM_TERBIT,
            in_array($statusRevisi, self::STATUS_PENGGANTI, true) => self::DOKUMEN_DIGANTIKAN,
            default => self::DOKUMEN_BERLAKU,
        };
    }

    /**
     * Revisi & pembatalan cuma untuk dokumen yang `terbit` dan belum punya
     * revisi APA PUN — termasuk yang masih diantre atau gagal dirender. Revisi
     * yang gagal diterbitkan ulang lewat tombol retry-nya, bukan ditumpuk revisi
     * kedua; dan membatalkan X sementara X′ masih dirender menghasilkan X yang
     * sekaligus "dibatalkan" dan "digantikan".
     */
    public function bisaDiubahStatusnya(): bool
    {
        return $this->status === self::STATUS_TERBIT
            && ! self::query()->where('revision_of', $this->getKey())->exists();
    }

    /** `CAL/2026/09/0011-R2` → `CAL/2026/09/0011`. */
    public static function nomorDasar(string $nomor): string
    {
        return (string) preg_replace('/-R\d+$/', '', $nomor);
    }

    /**
     * Siapa yang tanda tangan sertifikat ini (fase-2 §3c).
     *
     * Dibaca dari `snapshot`, **bukan** live dari pengaturan organisasi. Bedanya
     * penting: snapshot itu yang beneran kecetak di PDF, dan pengaturannya bisa
     * berubah kapan aja. Kalau dibaca live, sertifikat lama bakal nampilin penanda
     * tangan yang BEDA dari yang ada di PDF-nya sendiri — dan yang lihat nggak punya
     * cara buat tahu mana yang bener. Sertifikat terbit itu dokumen terkendali.
     *
     * Ditaruh di model, bukan di resource, karena dipakai di DUA bentuk respons
     * (`CertificateResource` & objek embed di `CalibrationResource`) — disalin dua
     * kali berarti suatu saat yang satu diubah dan yang lain ketinggalan.
     *
     * `ttd_url` yang diminta di §3c sengaja NGGAK ADA: gambarnya di disk privat,
     * karena URL tanda tangan yang bisa diakses siapa pun berarti siapa pun bisa
     * nempelin ke dokumen palsu.
     *
     * @return array{nama: string|null, jabatan: string|null}|null
     */
    public function penandaTangan(): ?array
    {
        $footer = $this->snapshot['footer'] ?? null;

        if (! filled($footer)) {
            return null;
        }

        return [
            'nama' => $footer['penandatangan'] ?? null,
            'jabatan' => $footer['jabatan'] ?? null,
        ];
    }

    /**
     * Nama file yang aman dipakai di disk & header unduhan. `nomor` ada
     * slash-nya (`CAL/2026/07/0001`) — kalau dipakai apa adanya, itu bikin
     * subdirektori, bukan nama file.
     */
    public function namaFile(string $ekstensi): string
    {
        $nomor = str_replace(['/', '\\'], '-', (string) ($this->nomor ?? $this->qr_token));

        return "Sertifikat-{$nomor}.{$ekstensi}";
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<CalibrationSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(CalibrationSession::class, 'calibration_session_id');
    }

    /** Sertifikat asal yang direvisi sama sertifikat ini. */
    /** @return BelongsTo<Certificate, $this> */
    public function revisionOf(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'revision_of');
    }

    /**
     * Revisi TERBARU atas sertifikat ini, status apa pun — dipakai layar lab
     * supaya revisi yang masih dirender ikut kelihatan.
     *
     * @return HasOne<Certificate, $this>
     */
    public function revisiTerakhir(): HasOne
    {
        return $this->hasOne(Certificate::class, 'revision_of')->latestOfMany();
    }

    /** @return BelongsTo<User, $this> */
    public function penarik(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditarik_oleh');
    }

    /** @return BelongsTo<User, $this> */
    public function pembatal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibatalkan_oleh');
    }

    /**
     * Koreksi dari pelanggan yang masih menunggu lab (§42) — satu per
     * sertifikat, dijaga `AlurKoreksi`.
     *
     * @return HasOne<KoreksiPelanggan, $this>
     */
    public function koreksiMenunggu(): HasOne
    {
        return $this->hasOne(KoreksiPelanggan::class, 'certificate_id')
            ->where('status', KoreksiPelanggan::STATUS_MENUNGGU);
    }
}
