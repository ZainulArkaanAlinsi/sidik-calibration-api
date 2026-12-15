<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\CalibrationCapability;
use App\Models\EquipmentCategory;
use App\Services\Acuan\ParameterKeputusanMetode;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\PenahananProfil;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CategoryController extends Controller
{
    /**
     * Saringan buat `with('capabilities')` — kategorinya udah disaring per
     * organisasi, tapi ISI kategorinya harus disaring lagi. Bukan mubazir.
     *
     * Kepemilikan baris kemampuan ditulis di dua tempat:
     * `calibration_capabilities.organization_id` dan
     * `equipment_categories.organization_id`. Relasi `capabilities` itu
     * `hasMany` lewat `equipment_category_id` DOANG, jadi begitu ada satu baris
     * yang organisasinya beda dari organisasi kategorinya — bentuk yang bisa
     * lahir dari panel admin sebelum dropdown kategorinya disaring — baris lab
     * lain ikut kebawa ke sini, lengkap dengan angka CMC-nya. Yang kelihatan di
     * HP teknisi: nama alat + ketidakpastian terbaik milik lab sebelah, tanpa
     * satu pun tanda kalau itu bukan punya labnya.
     *
     * Sesudah itu akibatnya nggak berhenti di layar: nama tadi lolos validasi
     * `nama_alat_kemampuan`, alatnya ketautan, dan angka CMC lab sebelah jadi
     * lantai U95 di sertifikat lab ini.
     *
     * Penjaga di `CalibrationCapability::save()` nutup pintu LAHIRNYA baris
     * kayak gitu, tapi nggak nyentuh baris yang udah terlanjur ada di produksi
     * sebelum penjaganya dipasang. Saringan ini yang ngurus itu.
     *
     * @return Closure(HasMany<CalibrationCapability, EquipmentCategory>): void
     */
    private function hanyaMilikOrganisasi(?int $organizationId): Closure
    {
        return fn (HasMany $relasi) => $relasi->milikOrganisasi($organizationId);
    }

    /**
     * Buat dropdown kategori di mobile.
     *
     * Default HANYA kategori aktif: dropdown form baru (alat, penugasan) tidak
     * boleh menawarkan yang sudah dinonaktifkan. `?termasuk_nonaktif=1` untuk
     * layar kelola kategori -- hanya berlaku bagi Master Data / super admin;
     * peran lain mengirimnya pun tetap hanya melihat yang aktif.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $organizationId = $request->user()->organization_id;
        $sertakanNonaktif = $request->boolean('termasuk_nonaktif') && $request->user()->punyaHakAdmin();

        $categories = EquipmentCategory::query()
            ->with(['capabilities' => $this->hanyaMilikOrganisasi($organizationId)])
            ->withCount('equipments')
            ->where('organization_id', $organizationId)
            ->when(! $sertakanNonaktif, fn ($q) => $q->aktif())
            ->orderBy('nama')
            ->get();

        return CategoryResource::collection($categories);
    }

    /**
     * Detail 1 kategori + SEMUA rentang kemampuannya (CMC). Ini yang dipakai buat
     * validasi rentang alat & nyiapin worksheet — bukan ringkasan di /categories.
     */
    public function show(Request $request, string $kode, CalibrationProfileRegistry $registry): JsonResponse
    {
        $organizationId = $request->user()->organization_id;

        $category = EquipmentCategory::query()
            ->with(['capabilities' => $this->hanyaMilikOrganisasi($organizationId)])
            ->where('organization_id', $organizationId)
            ->where('kode', $kode)
            ->firstOrFail();

        return response()->json([
            'data' => [
                // `id`, `aktif`, `nonaktif_pada`: additive (paket CRUD 18 Nov
                // 2026). Kategori NONAKTIF tetap 200 di sini -- alat lamanya
                // masih perlu CMC-nya.
                'id' => $category->id,
                'kode' => $category->kode,
                'nama' => $category->nama,
                'aktif' => $category->aktif(),
                'nonaktif_pada' => $category->nonaktif_pada?->toIso8601String(),
                'kemampuan' => $category->capabilities->map(fn ($c) => [
                    'nama_alat' => $c->nama_alat,
                    'parameter' => $c->parameter,
                    'range_min' => $c->range_min,
                    'range_max' => $c->range_max,
                    // Teks asli kalau batas bawahnya non-numerik, contoh "ambient".
                    'range_note' => $c->range_note,
                    'satuan' => $c->satuan,
                    'ketidakpastian_terbaik' => $c->ketidakpastian_terbaik,
                    'satuan_ketidakpastian' => $c->satuan_ketidakpastian,
                    'faktor_cakupan' => $c->faktor_cakupan,
                    'metode' => $c->metode,
                    // Asal baris ini: `akreditasi` (salinan lampiran
                    // LK-285-IDN), `admin`, atau `teknisi`.
                    'sumber' => $c->sumber,
                    // PENANDA yang nggak boleh dibuang dari kontrak ini.
                    //
                    // Sejak teknisi boleh nambah nama alat sendiri dari
                    // lapangan, daftar ini bisa berisi baris yang cuma punya
                    // NAMA — tanpa rentang, tanpa angka ketidakpastian terbaik.
                    // Dari luar dia kelihatan persis sama kayak baris lampiran
                    // akreditasi, dan itu masalahnya: alat yang dikalibrasi
                    // pakai nama itu dihitung lewat jalur generik TANPA lantai
                    // CMC, jadi U95 yang terbit bisa lebih kecil daripada yang
                    // diakreditasi lab — tanpa satu pun error di mana pun.
                    //
                    // Jadi barisnya nandain dirinya sendiri di sini, biar layar
                    // teknisi bisa ngasih tau sebelum alatnya dipilih, bukan
                    // sesudah sertifikatnya kekirim ke pelanggan.
                    'tanpa_cmc' => $c->tanpaCmc(),
                    'alasan_tanpa_cmc' => $c->alasanTanpaCmc(),
                    // Kode lembar kerja khusus buat jenis alat ini, atau null
                    // kalau dia pakai form generik.
                    //
                    // Dulu pemetaan nama->lembar ini HARDCODED di APK (map
                    // `_profilKhusus`, 26 ejaan). Artinya tiap kali admin
                    // nambah nama alat baru, alat itu MUSTAHIL dapat lembar
                    // yang bener sampai ada rilis mobile — tabel
                    // penerjemahnya nangkring di HP orang, bukan di server
                    // yang punya datanya. Sekarang server yang jawab, dan
                    // ejaannya hidup di `aliasNama()` tiap profil.
                    //
                    // null di sini BUKAN kegagalan: itu jawaban "pakai form
                    // generik". Registry-nya sengaja nggak jatuh ke pH —
                    // lihat `CalibrationProfileRegistry::kodeProfilDariNama()`.
                    'profil' => $registry->kodeProfilDariNama((string) $c->nama_alat, $organizationId),
                    // Penerbitan sertifikat jenis alat ini ditahan menunggu
                    // keputusan Technical Manager? Aditif. Dikirim di sini supaya
                    // layar teknisi tahu SEBELUM mengirim lembar (yang ditahan
                    // cuma penerbitan; mengisi, pratinjau, dan hitung tetap jalan).
                    // `varian` terisi bila hanya sebagian varian yang ditahan
                    // (Timbangan: `["kg"]`). Aturannya satu: `PenahananProfil`.
                    'penerbitan_ditahan' => PenahananProfil::ringkasanProfil(
                        $registry->kodeProfilDariNama((string) $c->nama_alat, $organizationId),
                    ),

                    // Apakah jenis alat ini DIVONIS PASS/FAIL — dan ini bukan
                    // hiasan: form Tambah Alat mewajibkan `toleransi` buat
                    // SEMUA alat, dengan alasan "alat tanpa toleransi nggak
                    // bisa dikalibrasi".
                    //
                    // Alasan itu keliru buat 15 dari 20 profil. Conductivity,
                    // Spectro, Autoklaf, DO, Gas Detector, TITS, TIDS, kelima
                    // Enclosure, dan ketiga alat suhu memang NGGAK punya batas
                    // keberterimaan di masternya — sertifikatnya berhenti di
                    // `U95%`. Validator di sini pun sengaja melewatinya (lihat
                    // `CalibrationValidator::periksaKelengkapanHitung()`), jadi
                    // 422 yang ditakutkan form itu nggak pernah datang.
                    //
                    // Akibat nyatanya: teknisi yang mendaftarkan Thermocouple
                    // dipaksa MENGARANG angka toleransi — mengarang kriteria
                    // kelulusan buat alat yang nggak divonis. Mengisi kolom itu
                    // pernah mematikan seluruh sesi Conductivity.
                    //
                    // Dijawab server, bukan dipetakan di HP: daftarnya lahir
                    // dari registry, jadi profil ke-21 ikut kejawab tanpa rilis
                    // APK baru — alasan yang sama persis dengan `profil` di
                    // atas.
                    //
                    // `true` juga buat nama alat yang nggak dikenal profil mana
                    // pun (jalur generik): di situ toleransi memang penentu
                    // PASS/FAIL-nya.
                    //
                    // Untuk pH, Turbidimeter, Chlorine, dan Refractometer jawabannya
                    // mengikuti saklar `<alat>.vonis_pass_fail` PADA TANGGAL HARI INI
                    // (lingkup `ParameterKeputusanMetode::untukTanggal`): begitu
                    // `tanpa_vonis` berlaku, form Alat berhenti mewajibkan toleransi
                    // yang memang tidak dipakai lagi. Sesi bertanggal lama tetap
                    // dihitung menurut tanggalnya sendiri; ini hanya jawaban form.
                    'punya_toleransi' => app(ParameterKeputusanMetode::class)->untukTanggal(
                        now(),
                        fn (): bool => $registry
                            ->untukNamaAlat((string) $c->nama_alat, $organizationId)
                            ->punyaToleransi(),
                    ),
                ]),
            ],
        ]);
    }
}
