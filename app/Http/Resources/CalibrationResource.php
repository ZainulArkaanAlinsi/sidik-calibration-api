<?php

namespace App\Http\Resources;

use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Equipment;
use App\Models\Organization;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Models\UncertaintyCalculation;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\VolumetricGlasswareProfile;
use App\Services\Calibration\VolumetricGlasswareCalculator;
use App\Services\PenahananProfil;
use App\Support\Angka;
use App\Support\PenandaMetode;
use App\Support\PresisiPenuh;
use App\Support\VolumetricGlasswareMentah;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bentuknya dikunci sama docs/kontrak-api.md bagian 4 (repo mobile).
 *
 * @mixin CalibrationSession
 */
class CalibrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $penentu = $this->titikPenentu();

        return [
            'id' => $this->id,
            'nomor_sesi' => $this->nomor_sesi,
            'nomor_order' => $this->nomor_order,
            // Berapa desimal angka di `titik[]` mesti ditulis, biar layar mobile
            // membulatkan persis sama dengan yang bakal kecetak di sertifikat.
            // Tanpa ini mobile kepaksa nebak dari `equipment.resolusi` — cocok
            // buat kasus biasa, tapi meleset kalau organisasi nyetel timpaan yang
            // mobile nggak tau ada.
            //
            // Nilainya HIDUP (dihitung sekarang), beda dari `desimal` di
            // CertificateResource yang beku dari snapshot. Di sesi belum ada
            // sertifikat buat dibaca, dan angkanya masih boleh berubah sampai
            // sertifikatnya terbit.
            //
            // Timpaan profil alat menang di sini, SAMA kayak di
            // `CertificateSnapshotBuilder` — kalau nggak, sesi Refractometer
            // kebaca 4 desimal di layar tapi kecetak 5 di PDF-nya.
            'desimal' => self::desimalAlat(
                $this->resource->equipment,
                $this->organization ?? $request->user()?->organization,
                $this->equipment?->resolusi !== null ? (float) $this->equipment->resolusi : null,
            ),
            'equipment' => [
                'id' => $this->equipment?->id,
                'nama_alat' => $this->equipment?->nama_alat,
                // Nama JENIS alat menurut lampiran akreditasi, plus kode profil
                // yang sudah diresolusi dari situ.
                //
                // `nama_alat` itu nama alat PELANGGAN dan bentuknya bebas —
                // "Temperature Calibrator", "Visible Spectrofotometer",
                // "Turbidimeter Hach". Mobile selama ini menebak jenis lembar
                // kerja dari string itu, dan tebakan yang meleset jatuh ke
                // formulir pH tanpa satu pun error muncul. Untuk TITS tebakan
                // itu SELALU meleset: kedua alat di master bernama
                // "Temperature Calibrator" dan "Temperature Recorder
                // Controller", nol kemiripan dengan "Temperature Indicator
                // tanpa Sensor" yang jadi kunci pencocokan profilnya.
                //
                // `profil` dikirim sudah jadi, bukan cuma namanya: registry di
                // sini yang berhak memutuskan alat ini profil apa, dan tabel
                // nama tandingan di sisi mobile pasti ketinggalan tiap kali
                // alat baru masuk.
                'nama_alat_kemampuan' => $this->equipment?->nama_alat_kemampuan,
                'profil' => $this->resource->equipment !== null
                    ? self::profil($this->resource->equipment)?->kode()
                    : null,
                'serial_number' => $this->equipment?->serial_number,
            ],

            // Penerbitan sertifikat jenis alat ini ditahan menunggu keputusan
            // Technical Manager? Aditif (kunci baru; klien lama mengabaikannya).
            // Yang ditahan CUMA penerbitan: lembar tetap bisa diisi, dipratinjau,
            // dan dihitung. `approve()` dijawab 422 `profil_ditahan` selama
            // `ditahan: true`. Aturannya satu: `PenahananProfil`.
            'penerbitan_ditahan' => app(PenahananProfil::class)->ringkasan(
                $this->resource,
                $this->resource->equipment !== null ? self::profil($this->resource->equipment) : null,
            ),

            // Identitas alat & pemilik VERSI TEKNISI (lembar kerja poin 3-5 &
            // OWNER 1-2). Wajib ikut di respons, bukan cuma tersimpan: waktu
            // sesi dikembalikan buat revisi, mobile ngisi ulang formulirnya dari
            // sini. Tanpa ini kolomnya balik kosong dan teknisi ngetik ulang
            // semuanya cuma buat mbenerin satu hal yang diminta admin.
            'alat_model' => $this->alat_model,
            'alat_serial_number' => $this->alat_serial_number,
            'alat_merk' => $this->alat_merk,
            // Dipulangin apa adanya biar draft yang dibuka lagi keisi persis
            // kayak waktu ditinggal.
            'spesifikasi_alat' => $this->spesifikasi_alat,
            // Mode kalibrasi & tipe sensor (TITS). Null buat sepuluh alat lain.
            // Wajib dipulangin: dua-duanya nentuin JUDUL KOLOM tabel hasil yang
            // bertukar sisi antar mode — draft yang dibuka lagi tanpa ini bakal
            // nampilin "Standard Indication" di kolom yang isinya bacaan UUT.
            'mode_kalibrasi' => $this->mode_kalibrasi,
            'tipe_sensor' => $this->tipe_sensor,
            // Alat bantu, tipe pencelupan & uji titik es (alat ke-18..20). Null
            // buat tujuh belas alat lain.
            //
            // Wajib dipulangin dengan alasan yang sama seperti `sensor_ke` grid
            // Enclosure: sesi yang dikembalikan admin harus pulang UTUH. Tanpa
            // ketiganya, teknisi membuka lembar revisi dengan dryblock kosong,
            // tipe pencelupan kosong, dan uji titik es kosong — lalu mengisinya
            // ulang dari ingatan, atau (lebih sering) memilih yang pertama di
            // daftar. Dua di antaranya nentuin komponen budget, jadi yang
            // berubah diam-diam bukan tampilan melainkan U95-nya.
            'alat_bantu' => $this->alat_bantu,
            // Nama unit-nya ikut, bukan cuma kodenya, dan itu buat pembaca yang
            // BEDA dari tiga baris di atas. Yang di atas melayani lembar kerja
            // yang dibuka lagi: dropdown-nya butuh `nilai`, dan nama tiap
            // pilihan sudah ada di daftar `pilihan` yang datang bareng
            // templatenya. Layar detail admin nggak memuat template itu, jadi
            // di sana `A` tetap `A`.
            //
            // Petanya nggak disalin ke HP karena daftarnya bertambah begitu lab
            // beli dryblock baru — dan yang membaca layar ini justru orang yang
            // lagi memutuskan menerbitkan sertifikat. Lihat
            // `CalibrationProfile::labelAlatBantu()`.
            'alat_bantu_label' => $this->resource->equipment !== null
                ? self::profil($this->resource->equipment)?->labelAlatBantu($this->alat_bantu)
                : null,
            'tipe_pencelupan' => $this->tipe_pencelupan,
            'titik_es' => $this->titik_es,
            'pemilik_nama' => $this->pemilik_nama,
            'pemilik_alamat' => $this->pemilik_alamat,
            // Pelanggan pemilik alat — dipakai layar antrean approval buat
            // ngelompokkin kiriman per PT. Admin mikirnya per perusahaan
            // ("beresin punya Maju Jaya dulu"), bukan per teknisi.
            //
            // `pemilik_nama` isian teknisi menang, sama kayak di sertifikat —
            // biar nama yang dilihat admin di antrean sama dengan yang bakal
            // kecetak. Kalau beda, admin mikir itu dua PT.
            'pelanggan' => [
                'id' => $this->equipment?->customer?->id,
                'nama' => $this->pemilik_nama ?: $this->equipment?->customer?->nama,
            ],
            'teknisi' => [
                'id' => $this->teknisi?->id,
                'nama' => $this->teknisi?->name,
                // ID pegawai buat login (SDK-0002). BUKAN yang dicetak di kolom
                // "Technician ID" lembar kerja — itu `kode_teknisi` di bawah.
                'employee_id' => $this->teknisi?->employee_id,
                // Kolom "Technician ID" di lembar kerja & sertifikat isinya kode
                // pendek (`DR`), bukan nama panjang atau ID pegawai. Kalau
                // `kode_teknisi` belum diisi, jatuh ke inisial nama — lebih baik
                // inisial daripada kolom kosong di dokumen resmi.
                'kode_teknisi' => $this->teknisi?->kodeTeknisi(),
                'department' => $this->teknisi?->department,
            ],

            // "Checked by" di lembar kerja — admin yang approve/reject sesi ini.
            // Orang yang sama nanti jadi penanda tangan sertifikat.
            'reviewer' => $this->reviewer ? [
                'id' => $this->reviewer->id,
                'nama' => $this->reviewer->name,
                'kode_teknisi' => $this->reviewer->kodeTeknisi(),
            ] : null,
            // Tanggal POLOS (`2024-05-26`), jangan dibalikin ke ISO — kolomnya cast
            // `date` dan di zona Jakarta ISO-nya mundur sehari. Lihat komentar
            // panjangnya di `LaporanKalibrasiResource`.
            'tanggal_kalibrasi' => $this->tanggal_kalibrasi?->toDateString(),
            'tanggal_terima' => $this->tanggal_terima?->toDateString(),

            // JAM-nya ikut, dan ini SENGAJA beda perlakuan dari dua tanggal di
            // atas: yang di atas kolom `date` (nggak punya jam sama sekali),
            // yang di bawah `datetime` — titik waktu beneran.
            //
            // Kenapa perlu: admin nggak bisa mbedain mana kiriman terbaru waktu
            // beberapa sesi masuk di HARI yang sama. Yang kelihatan cuma
            // `10 Agt 2026` tiga kali, padahal urutannya yang menentukan mana
            // yang mesti diperiksa duluan.
            //
            // ISO 8601 penuh (UTC), bukan string yang udah diformat — biar
            // mobile yang mutusin tampilannya, dan zona waktunya nggak ketebak
            // dua kali. Beda dari `tanggal_kalibrasi` yang justru HARUS polos.
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),

            'status' => $this->status,
            'input_method' => $this->input_method,

            // Akun yang login menyembunyikan sesi ini dari Riwayat-nya (§47).
            // Cuma terisi di `GET /calibrations` (lewat `withExists`); endpoint
            // lain tidak memuatnya dan selalu `false` — bukan berarti tidak
            // tersembunyi, cuma tidak dibaca di sana.
            'tersembunyi' => array_key_exists('tersembunyi', $this->resource->getAttributes())
                && (bool) $this->resource->getAttribute('tersembunyi'),

            // Snapshot hasil olah data Autoklaf (Section A/B/C + budget), kalau
            // sesi ini Autoklaf. Alat lain nggak punya ini (null) — hasilnya di
            // `hasil`/`titik`. Layar detail Autoklaf baca dari sini.
            'hasil_autoclave' => $this->hasil_autoclave,

            // Sesi bisa punya banyak titik ukur, tapi kontrak minta SATU objek
            // `hasil`. Yang dikirim adalah titik penentu — yang paling mepet ke
            // batas toleransi. Rincian tiap titik ada di `titik` di bawah.
            'hasil' => self::petakanHasil($penentu, $this->keputusan),

            'catatan_revisi' => $this->catatan_revisi,
            // Kode kolom yang diminta admin dibetulin. Layar teknisi nyorot
            // persis kolom ini, jadi dia nggak perlu nyisir formulir nyari
            // mana yang salah. Null = ditolak tanpa nunjuk kolom tertentu.
            'revisi_field' => $this->revisi_field ?? [],
            'certificate_id' => $this->certificate?->id,

            // Tambahan di luar kontrak (superset, aman diabaikan mobile) —
            // dibutuhin buat nampilin worksheet & rincian ketidakpastian.

            // Sertifikat sesi ini, kalau udah terbit. `pdf_url` siap-pakai biar
            // layar detail sesi bisa langsung nawarin unduh tanpa nyusun URL
            // sendiri dari `certificate_id`. null selama belum `terbit`.
            'sertifikat' => $this->certificate ? [
                'id' => $this->certificate->id,
                'nomor' => $this->certificate->nomor,
                'status' => $this->certificate->status,
                'pdf_url' => $this->certificate->status === Certificate::STATUS_TERBIT
                    ? route('certificates.download', $this->certificate)
                    : null,
                // "Issuance Date" di sertifikat — beda dari `tanggal_kalibrasi`
                // (kalibrasi 26 Mei, sertifikat terbit 30 Mei).
                'diterbitkan_pada' => $this->certificate->diterbitkan_pada?->toDateString(),
                'berlaku_sampai' => $this->certificate->berlaku_sampai?->toDateString(),
                // QR buat layar sertifikat. `qr_payload` udah berupa URL siap
                // di-render jadi QR (`.../verify/{token}`) — mobile nggak perlu
                // nyusun URL-nya sendiri, jadi domainnya nggak bisa salah.
                'qr_token' => $this->certificate->qr_token,
                'qr_payload' => $this->certificate->qr_payload,
                // Penanda tangan yang kecetak di PDF ini (fase-2 §3c). Beku dari
                // snapshot — lihat `Certificate::penandaTangan()`.
                'penanda_tangan' => $this->certificate->penandaTangan(),
            ] : null,

            'suhu_ruang' => $this->suhu_ruang,
            'suhu_ketidakpastian' => $this->suhu_ketidakpastian,
            'kelembaban' => $this->kelembaban,
            'kelembaban_ketidakpastian' => $this->kelembaban_ketidakpastian,
            // Parameter kondisi KETIGA, cuma terisi buat Gas Detector: sensor
            // elektrokimianya membaca tekanan parsial, jadi konsentrasi yang
            // ditampilkan bergerak mengikuti tekanan ruangan.
            //
            // Ikut di sini karena kolomnya pernah lahir TANPA baris ini —
            // tersimpan, dipakai kalkulator, tapi tidak pernah pulang. Yang
            // rusak diam-diam: sesi yang di-reject lalu dibuka lagi kehilangan
            // angka yang sudah diketik teknisi, dan kotak "U95% Tekanan" di
            // blok admin kosong sementara dua saudaranya terisi.
            //
            // Sembilan alat lain memulangkan `null` — dan itu bukan 0. Nol hPa
            // itu ruang hampa; "tidak diukur" tidak boleh kelihatan seperti
            // pembacaan yang sah.
            'tekanan_udara' => $this->tekanan_udara,
            'tekanan_ketidakpastian' => $this->tekanan_ketidakpastian,
            // "Env. Condition" di lembar kerja: dicatat di awal & akhir kerja.
            'suhu_awal' => $this->suhu_awal,
            'suhu_akhir' => $this->suhu_akhir,
            'kelembaban_awal' => $this->kelembaban_awal,
            'kelembaban_akhir' => $this->kelembaban_akhir,
            'tekanan_awal' => $this->tekanan_awal,
            'tekanan_akhir' => $this->tekanan_akhir,
            // Kolom `Time` di tabel Env. Condition, selalu `H:i` (lihat
            // CalibrationSession::jam()).
            'waktu_awal' => $this->waktu_awal,
            'waktu_akhir' => $this->waktu_akhir,
            'catatan_teknisi' => $this->catatan_teknisi,
            'lokasi' => $this->lokasi,
            'lokasi_nama' => $this->lokasi_nama,
            'ruangan' => $this->room ? [
                'id' => $this->room->id,
                'kode' => $this->room->kode,
                'nama' => $this->room->nama,
            ] : null,
            'standar_acuan' => self::petakanStandar($this->standard),

            // Banner merah di kepala lembar kerja ("ONE OR MORE STANDARD EXPIRED")
            // + badge per standar. Statusnya TERBURUK dari semua standar sesi ini:
            // satu yang kadaluarsa udah cukup nahan penerbitan sertifikat, jadi
            // banner-nya nggak boleh kalem cuma karena yang lain masih valid.
            'status_standar' => $this->statusStandar(
                $request->user()?->organization?->ambangPeringatanHari()
                    ?? Organization::DEFAULT_AMBANG_HARI,
            ),

            // Field administratif — diisi admin, dihapus dari layar teknisi
            // (spesifikasi poin 1). Tetap dikirim ke semua role: layar teknisi
            // yang milih nggak nampilin, bukan API yang nyembunyiin. Yang
            // dijaga backend itu siapa yang boleh NGUBAH (lihat
            // CalibrationRequest::prepareForValidation).
            'metode_kalibrasi' => $this->calibrationMethod ? [
                'id' => $this->calibrationMethod->id,
                'kode' => $this->calibrationMethod->kodeLengkap(),
                'nama' => $this->calibrationMethod->nama,
            ] : null,
            'thermohygro' => $this->thermohygro ? [
                'id' => $this->thermohygro->id,
                'nama' => $this->thermohygro->nama,
                'serial_number' => $this->thermohygro->serial_number,
            ] : null,

            // Kolom "Usage Check" di lembar kerja.
            'standar_dicek' => $this->whenLoaded(
                'standarDicek',
                fn () => $this->standarDicek
                    ->map(fn (Standard $s): array => [
                        'standard_id' => $s->id,
                        'nama' => $s->nama,
                        'serial_number' => $s->serial_number,
                        'dipakai' => (bool) $s->pivot->dipakai,
                        'keterangan' => $s->pivot->keterangan,
                    ])
                    ->values(),
            ),
            // `?ringkas=1` dipakai layar DAFTAR di HP/laptop, yang tidak pernah
            // membaca `titik` — detailnya diambil segar dari `/calibrations/{id}`.
            // Diukur di produksi 15 Sep 2026: `titik` = 22,9 KB dari ~26 KB per
            // sesi, dan satu halaman daftar makan 3,7 s di server 0,1 CPU.
            // Ditarik berkala dari beberapa perangkat, antreannya melewati batas
            // tunggu aplikasi dan tombol kirim jadi "Server nggak nyaut".
            // Tanpa parameter ini bentuknya tetap utuh, untuk pemanggil lain.
            'titik' => $this->when(
                ! $request->boolean('ringkas'),
                fn () => $this->uncertaintyCalculations
                    ->sortBy('titik_ke')
                    ->values()
                    ->map(fn (UncertaintyCalculation $titik): array => self::petakanTitik(
                        $titik,
                        $this->equipment,
                        $this->organization ?? $request->user()?->organization,
                        $this->resource,
                    )),
            ),

            // Status verifikasi pembacaan — cuma ikut waktu detail sesi dibuka
            // (whenLoaded), biar daftar sesi nggak kebanjiran baris pembacaan.
            // Mobile pakai ini buat tau baris OCR mana yang masih perlu
            // dikonfirmasi, walau device-nya beda dari yang nginput.
            'perlu_verifikasi' => $this->whenLoaded(
                'rawMeasurements',
                fn (): bool => $this->rawMeasurements->contains('is_verified', false),
            ),
            'pembacaan_mentah' => $this->whenLoaded(
                'rawMeasurements',
                fn () => $this->rawMeasurements
                    ->sortBy([['titik_ke', 'asc'], ['pembacaan_ke', 'asc']])
                    ->values()
                    ->map(fn (RawMeasurement $m): array => [
                        'id' => $m->id,
                        'titik_ke' => $m->titik_ke,
                        // Nilai titiknya, bukan cuma nomor barisnya. Lembar
                        // kerja di HP nyusun ulang tabelnya per TITIK UKUR —
                        // `titik_ke` itu posisi, dan posisi bisa geser begitu
                        // bentuk lembarnya berubah (varian satuan Conductivity
                        // nyusut sesudah alatnya dipilih). Tanpa kolom ini,
                        // teknisi yang mbuka draft-nya lagi nggak punya cara
                        // naruh angka balik ke baris yang benar.
                        'titik_ukur' => $m->titik_ukur,
                        // Centang standar acuan baris ini. Null = teknisi
                        // belum milih, dan itu sah buat draft.
                        'standard_id' => $m->standard_id,
                        // Nomor KOTAK di lembar, bukan selalu nomor simpan: sesi
                        // Labu Ukur/PV tiga suhu disajikan di X1/X2/X3 Awal
                        // (kotak 1, 3, 5) lembar enam kotak — lihat
                        // `kotakSajianSuhu()`. Barisnya sendiri tidak diubah.
                        'pembacaan_ke' => $this->kotakSajianSuhu()[$m->id] ?? $m->pembacaan_ke,
                        'tahap' => $m->tahap,
                        'pembacaan' => $m->pembacaan,
                        // Suhu larutan waktu pembacaan diambil — kolom °C di
                        // sebelah kolom pH di lembar kerja.
                        'suhu' => $m->suhu,
                        // Koordinat GRID buat lembar Enclosure. Tanpa dua kunci
                        // ini, sesi Enclosure yang dikembalikan admin pulang
                        // dengan grid KOSONG.
                        //
                        // Sepuluh lembar bertabel datar pulih benar sejak lama:
                        // `terapkanPembacaan()` di HP mencocokkan per titik ukur
                        // lalu menaruh angkanya di kolom `pembacaan`/`suhu`.
                        // Lembar Enclosure nggak punya kolom itu — angkanya
                        // duduk di sel (sensor ke-N, repeat ke-M) di dalam grid
                        // termokopel, dan yang membedakan baris satu dari yang
                        // lain justru `sensor_ke`.
                        //
                        // Baris grid-nya SUDAH tersimpan lengkap sejak ingest
                        // (`sensor_ke` + `peran_sensor` ditulis di
                        // `CalibrationController`), cuma nggak pernah ikut
                        // pulang. Jadi teknisi yang lembarnya dikembalikan
                        // mengetik ulang 9 termokopel x 5 repeat x tiap set
                        // point — 180 sel buat sesi Inkubator 4 set point, dan
                        // yang diketik ulang termasuk angka yang sudah benar.
                        //
                        // `peran_sensor` ikut karena grid nggak cuma termokopel:
                        // baris Suhu Ruang duduk di tabel yang sama dengan peran
                        // yang beda, dan menaruhnya di kotak termokopel bikin
                        // angka mendarat di sel yang salah — persis kegagalan
                        // yang paling mahal di produk ini.
                        'sensor_ke' => $m->sensor_ke,
                        'peran_sensor' => $m->peran_sensor,
                        // Satuan pembacaan ini. Kelihatan berlebihan buat 19
                        // alat bersatuan seragam — dan memang di sana dia cuma
                        // mengulang `equipment.satuan`.
                        //
                        // Yang butuh Thermohygrometer: satu lembar, dua
                        // besaran, dan set point `50` ada di DUA-duanya (50 °C
                        // di blok suhu, 50 %RH di blok kelembapan). Waktu sesi
                        // yang dikembalikan admin dipulihkan, angka saja nggak
                        // cukup buat tahu baris mana yang dimaksud — dan yang
                        // salah tempat bukan sel kosong melainkan angka yang
                        // kelihatan wajar di blok yang salah.
                        'satuan' => $m->satuan,
                        // Nomor kanal recorder, alasannya sama persis dan
                        // akibatnya lebih senyap.
                        //
                        // Koreksi meter Recorder (GL840) dibaca PER KANAL, bukan
                        // per tipe sensor — makanya `channel` disimpan waktu
                        // ingest. Sesi Recorder yang pulang tanpa kanal bikin
                        // teknisi diteriakin "Channel wajib diisi" buat kesembilan
                        // termokopel, dan dia mengetik ulang nomor yang sudah
                        // benar dari kertas. Yang lebih bahaya: kalau dia
                        // mengetiknya salah, nggak ada yang error — koreksi kanal
                        // lain yang kepakai, dan sertifikatnya terbit dengan angka
                        // yang kelihatan wajar.
                        'channel' => $m->channel,
                        'input_source' => $m->input_source,
                        'is_verified' => $m->is_verified,
                        'photo_path' => $m->photo_path,
                        'ocr_confidence' => $m->ocr_confidence,
                        'ocr_raw_text' => $m->ocr_raw_text,
                        // Teks asli pembacaan persis seperti tertulis ("25,50" bukan "25,5"): HANYA bila teks yang dikirim
                        // aplikasi (`ocr[].raw_text`) memang angka yang sama dengan `pembacaan`; tebakan mesin yang
                        // dikoreksi teknisi (mis. "5O.O2" -> 50,02) bukan teks pembacaan dan tidak ikut. Additive;
                        // hitungan tetap memakai angka `pembacaan`.
                        // Teks yang dikonfirmasi/diketik teknisi (kolom `pembacaan_teks`); baris lama: cadangan dari teks OCR bila angkanya sama.
                        'pembacaan_teks' => $m->pembacaan_teks ?? self::teksPembacaan($m->ocr_raw_text, $m->pembacaan),
                    ]),
            ),
        ];
    }

    /**
     * Ringkasan satu sesi: titik PENENTU (yang paling mepet batas toleransi) +
     * keputusan sesi. Kontrak minta satu objek `hasil`, walau sesinya punya
     * banyak titik ukur — rinciannya ada di `titik`.
     *
     * Dipisah jadi static supaya `POST /calibrations/preview` bisa balikin key
     * `hasil` dengan ARTI YANG SAMA. Ini penting: bentuk yang sama tapi arti beda
     * di endpoint berbeda itu jebakan paling mahal buat sisi frontend.
     *
     * @return array<string, mixed>|null
     */
    public static function petakanHasil(?UncertaintyCalculation $penentu, ?string $keputusanSesi): ?array
    {
        if ($penentu === null) {
            return null;
        }

        return [
            'rata_rata' => $penentu->rata_rata,
            'error' => $penentu->error,
            'ketidakpastian_gabungan' => $penentu->ketidakpastian_gabungan,
            'faktor_cakupan_k' => $penentu->faktor_cakupan_k,
            'ketidakpastian_diperluas' => $penentu->ketidakpastian_diperluas,
            'keputusan' => $keputusanSesi,
        ];
    }

    /**
     * Bentuk satu titik hasil hitung GUM.
     *
     * Dipisah jadi static supaya `POST /calibrations/preview` bisa balikin bentuk
     * yang SAMA PERSIS tanpa nyalin daftar fieldnya. Preview jalan di atas objek
     * `UncertaintyCalculation` yang belum disimpen, jadi jangan sentuh `$titik->id`
     * atau apa pun yang cuma ada sesudah insert.
     *
     * @return array<string, mixed>
     */
    public static function petakanTitik(
        UncertaintyCalculation $titik,
        ?Equipment $alat = null,
        ?Organization $organisasi = null,
        ?CalibrationSession $sesi = null,
    ): array {
        $profil = $alat !== null ? self::profil($alat) : null;
        $titikUkur = (float) $titik->titik_ukur;
        // Satuan angka yang DITULIS layar — label `satuan` di bawah. Layar
        // menulis angka hitungan apa adanya (tanpa `cetakDalamSatuanAlat()`),
        // jadi desimal ber-sesi ditanyakan dalam satuan ini: sesi Anak
        // Timbangan kg dicetak kg di sertifikat tapi tampil gram di sini, dan
        // resolusi 0,01 g = 5 desimal kg = 2 desimal g.
        $satuan = $profil?->satuanTitik($titikUkur, $alat);
        // Hook per baris lewat varian ber-SESI — rantai yang sama dengan
        // `CertificateSnapshotBuilder`. Tanpa sesi (pemanggil lama) jatuh ke
        // hook per titik biasa; bawaan varian ber-sesi pun memanggil itu.
        $desimalTitik = $sesi !== null && $profil !== null
            ? $profil->desimalSertifikatTitikSesi($sesi, $titikUkur, $satuan)
            : $profil?->desimalSertifikatTitik($titikUkur);
        $desimalU95Titik = $sesi !== null && $profil !== null
            ? $profil->desimalU95TitikSesi($sesi, $titikUkur, $satuan)
            : $profil?->desimalU95Titik($titikUkur);

        return [
            'titik_ke' => $titik->titik_ke,
            'titik_ukur' => $titik->titik_ukur,
            // Standar acuan yang dipakai NGITUNG titik ini.
            //
            // Sesi yang dikirim sebelum `raw_measurements.standard_id` ada
            // cuma nyimpen pilihan standarnya di sini. Buat sesi lama yang
            // dibalikin admin, ini satu-satunya sumber buat mulangin centangnya
            // ke lembar kerja teknisi.
            'standard_id' => $titik->standard_id,
            // Desimal KHUSUS titik ini — nol kalau alatnya nggak dikirim.
            //
            // Alat yang resolusinya berubah per rentang (Turbidimeter: 0,01 di
            // bawah 10 NTU, 0,1 di 10–100, 1 di atas itu) nggak bisa diwakili
            // satu angka `desimal` di level sesi. Waktu dipaksa satu, titik
            // 100 NTU kecetak `101,00` — dua digit yang alatnya nggak bisa
            // tampilkan, dan di sertifikat terakreditasi itu ngaku-ngaku
            // ketelitian. Excel master lab nulisnya `101`.
            //
            // `desimal` di level sesi TETAP dikirim buat kompatibilitas; mobile
            // versi lama yang belum baca field ini jalan seperti biasa.
            //
            // Alat yang resolusinya SERAGAM tetap kirim `null` dan ikut
            // `desimal` level sesi — kecuali profilnya nyatain angka sendiri
            // (Refractometer 5), yang di level sesi belum tentu kebaca mobile
            // versi lama.
            // Per BARIS dulu, baru per alat — RANTAI YANG SAMA PERSIS dengan
            // `CertificateSnapshotBuilder`. Dulu hook per barisnya dilewat di
            // sini, jadi layar dan PDF-nya menulis angka yang berbeda dari data
            // yang sama: Viscometer `2607.59.W` tercetak `2709,8` di sertifikat
            // tapi tampil `2709,80` di layar — satu angka penting yang alatnya
            // nggak punya. Persis kebalikan dari yang dijanjikan catatan
            // `desimal_u95` & `tanda_nol` di bawah.
            'desimal' => $desimalTitik
                ?? ($alat?->resolusi_rentang
                    ? self::desimalAlat($alat, $organisasi, $alat->resolusiPada($titikUkur))
                    : $profil?->desimalSertifikat()),
            // Desimal KHUSUS kolom U95%, yang buat sebagian alat BEDA dari
            // kolom di sebelahnya: master Spectrophotometer nulis `0,43 nm`
            // (dua desimal) sementara Standard/UUT/Correction di tabel yang
            // sama cuma satu (`333,7`).
            //
            // Ikut dikirim ke sini dengan alasan yang sama kayak `tanda_nol` di
            // bawah: layar riwayat & approval nampilin tabel Calibration Report
            // yang SAMA kayak PDF-nya. Tanpa field ini layar nulis U95 `0,4`
            // sementara sertifikatnya `0,43` — dan yang kena duluan justru
            // teknisi yang lagi ngecek hasilnya sendiri sebelum minta approve.
            //
            // `null` buat lima alat lain — mobile jatuh ke `desimal` kayak
            // biasa, jadi perilakunya nggak berubah.
            // Per baris dulu juga: master Gas Detector memformat U95 keempat
            // gasnya `0.0` · `0.0` · `0.0` · `0.00`, dan `U95` oksigen 0,887
            // runtuh jadi `0,9` kalau dipukul rata satu desimal.
            'desimal_u95' => $desimalU95Titik ?? $profil?->desimalU95(),
            // Satuan DI TITIK INI, buat alat yang nyampur satuan dalam satu
            // lembar (Conductivity: 25 & 1412 µS/cm, 111 mS/cm).
            //
            // Sebelumnya cuma `desimal` yang per titik, satuannya nggak ikut —
            // jadi layar detail, approval, & sertifikat nggak punya cara nulis
            // `25 µS/cm` vs `111 mS/cm` selain nebak dari besar angkanya.
            // Bentuk lembar kerja udah lama ngirim `baris[].satuan`; yang
            // ketinggalan jalur hasil.
            //
            // `null` buat alat bersatuan seragam — mobile jatuh ke
            // `equipment.satuan` kayak biasa, jadi pH/Turbidimeter/Chlorine/
            // Refractometer nggak berubah perilakunya.
            'satuan' => $satuan,
            // Koreksi negatif yang membulat ke nol dicetak `-0,0` atau `0,0` —
            // beda per alat, dibaca dari master masing-masing (lihat
            // `CalibrationProfile::tandaNolDicetak()`).
            //
            // Ikut dikirim ke sini, bukan cuma ke snapshot sertifikat: layar
            // riwayat & approval di HP nampilin tabel Calibration Report yang
            // SAMA, dan kalau angkanya beda dari PDF-nya, yang ketahuan duluan
            // justru teknisi yang lagi mriksa hasilnya sendiri.
            // Dengan sesi: pilihan parameter keputusan metode pada tanggal sesi
            // (`tandaNolDicetakUntukSesi`), sama dengan yang dibekukan snapshot.
            'tanda_nol' => $profil !== null
                ? ($sesi !== null ? $profil->tandaNolDicetakUntukSesi($sesi) : $profil->tandaNolDicetak())
                : true,
            // Keterangan/kelompok titik ini — kolom "Remark" di sertifikat.
            // Chlorine misahin `Free Chlorine` dari `Total Chlorine`;
            // Spectrophotometer misahin tiga blok filter yang tiap kelompoknya
            // punya SATU U95 bersama.
            //
            // Dulu cuma dibekukan ke snapshot sertifikat, jadi layar riwayat &
            // approval kepaksa nebak kelompok tiap titik dari besar angkanya.
            // Buat spektro tebakan itu SALAH: rentang Holmium (283–641 nm) dan
            // Didynium (474–810 nm) tumpang tindih 167 nm, jadi titik yang
            // paling gampang ketuker justru yang nggak bisa dibedain dari
            // angkanya.
            //
            // `null` buat alat yang titiknya nggak punya keterangan — layar
            // ngosongin kolomnya, persis kayak sertifikat.
            'remark' => $alat !== null
                ? self::profil($alat)?->remarkTitikKe((int) $titik->titik_ke, (float) $titik->titik_ukur)
                : null,
            'rata_rata' => $titik->rata_rata,
            'error' => $titik->error,
            'koreksi' => $titik->koreksi,
            'standar_deviasi' => $titik->standar_deviasi,
            'jumlah_pengulangan' => $titik->jumlah_pengulangan,
            'type_a' => $titik->type_a,
            'type_b' => $titik->type_b,
            // Urutan key dinormalisasi, JANGAN dikirim apa adanya.
            //
            // Kolomnya JSON, dan MySQL nyimpen JSON dalam format biner yang
            // ngurutin ulang key-nya — jadi baris yang udah lewat DB balik dengan
            // urutan beda dari yang baru dihitung di memori (SQLite nyimpen apa
            // adanya, makanya ini nggak kelihatan di test). Efeknya: respons
            // endpoint yang sama bisa beda urutan key tergantung driver, dan
            // urutan di kontrak-api.md jadi nggak bisa dipegang.
            //
            // Buat konsumen JSON biasa (Dart Map) urutan nggak ngaruh, tapi ini
            // bikin `POST /calibrations/preview` mustahil byte-identik sama sesi
            // tersimpan — padahal itu justru jaminan yang dijual endpoint itu.
            'type_b_components' => array_map(fn (array $k): array => [
                'sumber' => $k['sumber'] ?? null,
                'keterangan' => $k['keterangan'] ?? null,
                'distribusi' => $k['distribusi'] ?? null,
                'nilai' => $k['nilai'] ?? null,
            ], PresisiPenuh::tanpaKunci($titik->type_b_components ?? [])),
            'ketidakpastian_gabungan' => $titik->ketidakpastian_gabungan,
            'faktor_cakupan_k' => $titik->faktor_cakupan_k,
            // Derajat kebebasan efektif (Welch–Satterthwaite) — angka yang
            // NENTUIN k lewat `TINV(0,05; veff)`. Dikirim biar layar detail
            // bisa nunjukin rantai hitungnya utuh: tanpa veff, `k = 3,18`
            // muncul tanpa asal-usul dan nggak ada yang bisa ngecek ulang.
            'derajat_kebebasan_efektif' => $titik->derajat_kebebasan_efektif === null
                ? null
                : (float) $titik->derajat_kebebasan_efektif,
            'ketidakpastian_diperluas' => $titik->ketidakpastian_diperluas,
            'toleransi' => $titik->toleransi,
            'keputusan' => $titik->keputusan,
            'metode' => $titik->metode,
            // Lepas tahan 4 Des 2026: titik yang angkanya memakai pilihan bawaan konservatif untuk pertanyaan TM yang
            // belum dijawab. Rinciannya di `penanda_metode` (null bila titik tanpa penanda).
            'perlu_cek_tm' => PenandaMetode::perluCekTm($titik->type_b_components),
            'penanda_metode' => PenandaMetode::baca($titik->type_b_components),
            // Titik yang standarnya beda dari standar default sesi (mis.
            // buffer pH 4/7/10) nampilin punyanya sendiri di sini.
            'standar_acuan' => self::petakanStandar($titik->standard),
        ];
    }

    /**
     * Standar acuan yang di-embed — dipakai di level sesi DAN di tiap titik.
     *
     * Isinya empat kolom tabel "Standard used" di sertifikat: Name, Merk/Type,
     * Serial Number, Traceable to. Sebelumnya cuma `nama` + `no_sertifikat`, jadi
     * layar pencocokan sertifikat kepaksa nembak `GET /standards/{id}` lagi cuma
     * buat ngisi dua kolom.
     *
     * Dipisah jadi static supaya level sesi & per-titik nggak bisa beda bentuk —
     * pernah kejadian dua-duanya disalin lalu cuma satu yang diperbarui.
     *
     * @return array<string, mixed>|null
     */
    public static function petakanStandar(?Standard $standar): ?array
    {
        if ($standar === null) {
            return null;
        }

        return [
            'id' => $standar->id,
            'nama' => $standar->nama,
            'no_sertifikat' => $standar->no_sertifikat,
            'merk' => $standar->merk,
            'model' => $standar->model,
            // Kolom "Merk/Type" di sertifikat itu satu kolom, dua data. Digabung
            // di sini — bukan di mobile — biar dua klien nggak bikin dua gaya
            // penulisan buat kolom yang sama di dokumen resmi. Yang kosong
            // dilewat, jadi nggak ada "Supelco/" atau "/Merck" yang menggantung.
            'merk_type' => collect([$standar->merk, $standar->model])
                ->filter(fn (?string $bagian): bool => filled($bagian))
                ->implode('/') ?: null,
            'serial_number' => $standar->serial_number,
            'tertelusur_ke' => $standar->tertelusur_ke,
        ];
    }

    /**
     * Berapa desimal angka sesi ditulis — aturan yang SAMA PERSIS dipakai
     * `CertificateSnapshotBuilder::bangun()`.
     *
     * Dipisah jadi satu tempat karena pernah kepisah: builder ngikutin timpaan
     * profil alat, resource ini nggak. Akibatnya sesi Refractometer `2211.11.R`
     * kebaca `desimal: 4` lewat API — `0,00053` runtuh jadi `0,0005` di layar —
     * sementara PDF-nya bener nyetak 5 desimal. Angka yang sama, dua tampilan,
     * dan yang salah justru yang dipegang teknisi waktu ngecek.
     */
    private static function desimalAlat(?Equipment $alat, ?Organization $organisasi, ?float $resolusi): ?int
    {
        $timpaan = $alat !== null ? self::profil($alat)?->desimalSertifikat() : null;

        if ($timpaan !== null) {
            return $timpaan;
        }

        return $organisasi
            ? $organisasi->desimalSertifikat($resolusi)
            : ($resolusi !== null ? Angka::desimalDariResolusi($resolusi) : null);
    }

    private static function profil(Equipment $alat): ?CalibrationProfile
    {
        return app(CalibrationProfileRegistry::class)->untukAlat($alat);
    }

    /** @var array<int, int>|null */
    private ?array $kotakSajianSuhu = null;

    /**
     * Baris suhu air yang disajikan di kotak lain dari nomor simpannya: id
     * baris → nomor kotak (1-based).
     *
     * Hanya lembar Volumetric yang menyediakan enam kotak suhu (Labu Ukur &
     * Pipet Volume, workbook Rev.7). Titik yang tersimpan dengan TIGA suhu
     * (sesi lama, atau kiriman Awal saja) disajikan di X1/X2/X3 Awal — tanpa
     * ini HP menaruhnya di X1 Awal, X1 Akhir, X2 Awal (`pembacaan_ke − 1`).
     * Dihitung sekali per sesi.
     *
     * @return array<int, int>
     */
    private function kotakSajianSuhu(): array
    {
        if ($this->kotakSajianSuhu !== null) {
            return $this->kotakSajianSuhu;
        }

        $alat = $this->resource->equipment;
        $profil = $alat !== null ? self::profil($alat) : null;

        return $this->kotakSajianSuhu = $profil instanceof VolumetricGlasswareProfile
            && in_array(VolumetricGlasswareCalculator::BACAAN_SUHU_AWAL_AKHIR, $profil->jumlahBacaanSuhuDiterima(), true)
                ? VolumetricGlasswareMentah::kotakSajianSuhuTigaBacaan($this->rawMeasurements)
                : [];
    }

    /** Teks angka murni yang bernilai sama dengan `$pembacaan` (koma = titik), atau null. Teks tidak pernah diubah. */
    private static function teksPembacaan(?string $teks, mixed $pembacaan): ?string
    {
        if ($teks === null || $pembacaan === null || preg_match('/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/', trim($teks)) !== 1) {
            return null;
        }

        return abs((float) str_replace(',', '.', trim($teks)) - (float) $pembacaan) < 1e-7 ? trim($teks) : null;
    }
}
