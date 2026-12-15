<?php

namespace App\Services\Studio\LembarKerja;

use App\Http\Controllers\Api\CalibrationController;
use App\Models\Equipment;
use App\Models\PaketAcuan;
use App\Models\PaketAcuanLog;
use App\Models\PaketAcuanVersi;
use App\Models\User;
use App\Services\Acuan\AlurVersiAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Calibration\Profiles\CalibrationProfile;
use App\Services\Calibration\Profiles\ProfilGenerik;
use App\Services\Calibration\ProfilLembarTurunan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Studio "Lembar kerja alat": lihat lembar persis seperti di HP, ubah teks tampilannya, riwayat, kembalikan.
 *
 * `bentuk` dan `asli` dibangun lewat `CalibrationController::lembarKerja` yang SAMA dengan jalur HP
 * (pemanggil dianggap teknisi lab itu), jadi Studio tidak punya salinan aturan penyusun lembar yang bisa
 * menyimpang. Simpan = langsung berlaku untuk sesi baru (keputusan 15 Des 2026, tanpa pengesah kedua);
 * tiap simpan = versi baru, versi lama pensiun dan tetap terbaca (riwayat), dengan jejak di `paket_acuan_log`.
 */
final class LembarKerjaStudio
{
    private const MAKS_TEKS = 200;

    private const MAKS_SATUAN = 40;

    private const KUNCI_ATAS = ['judul', 'bagian', 'field', 'titik', 'jumlah_pengulangan'];

    public function __construct(
        private readonly CalibrationProfileRegistry $registry,
        private readonly PerubahanLembarKerja $perubahan,
    ) {}

    public function profil(int $organisasiId, string $kode): ?CalibrationProfile
    {
        $profil = $this->registry->untukKode($kode, $organisasiId);

        if ($profil === null || ! $this->punyaLembar($profil)) {
            return null;
        }

        return $profil;
    }

    /** Lembar kerja khusus ada: profil generik murni (tanpa lembar) tidak masuk daftar. */
    private function punyaLembar(CalibrationProfile $profil): bool
    {
        return ! ($profil instanceof ProfilGenerik) || $profil instanceof ProfilLembarTurunan;
    }

    /** @return list<array<string, mixed>> */
    public function daftar(int $organisasiId): array
    {
        $aktif = $this->perubahan->aktifSemua($organisasiId);
        $konteks = new Equipment(['organization_id' => $organisasiId]);
        $data = [];

        foreach ($this->registry->semuaUntukOrganisasi($organisasiId) as $profil) {
            if (! $this->punyaLembar($profil)) {
                continue;
            }

            $versi = $aktif[$profil->kode()] ?? null;
            $dasar = $profil->bentukLembarKerja(false, $konteks);

            $data[] = [
                'profil' => $profil->kode(),
                'nama' => $profil->namaAlatKemampuan(),
                'kode_dokumen' => $dasar['kode_dokumen'] ?? null,
                'jumlah_perubahan' => $versi === null ? 0 : PerubahanLembarKerja::hitung(PerubahanLembarKerja::perubahanDariVersi($versi)),
                'diubah_pada' => $versi?->disahkan_pada?->toIso8601String(),
                'diubah_oleh' => $versi === null ? null : $this->namaPengguna($versi->disahkan_oleh),
            ];
        }

        usort($data, fn (array $a, array $b): int => strcasecmp((string) $a['nama'], (string) $b['nama']));

        return $data;
    }

    /** @return array<string, mixed> */
    public function detail(User $pemilik, CalibrationProfile $profil): array
    {
        $org = (int) $pemilik->organization_id;
        $versi = $this->perubahan->versiAktif($org, $profil->kode());
        $asli = $this->bentukHp($pemilik, $profil, denganPerubahan: false);

        return [
            'profil' => $profil->kode(),
            'nama' => $profil->namaAlatKemampuan(),
            'bentuk' => $this->bentukHp($pemilik, $profil, denganPerubahan: true),
            'asli' => $asli,
            'perubahan' => $versi === null ? (object) [] : (object) PerubahanLembarKerja::perubahanDariVersi($versi),
            'bisa_diubah' => $this->bisaDiubah($asli),
            'versi' => $versi?->nomor_versi,
        ];
    }

    /**
     * Bentuk yang diterima teknisi di HP. Pemanggil Studio (super_admin) diperlakukan sebagai teknisi
     * (objek sementara, tidak disimpan) supaya bidang `hanya_admin` tidak ikut tampil.
     *
     * @return array<string, mixed>
     */
    private function bentukHp(User $pemilik, CalibrationProfile $profil, bool $denganPerubahan): array
    {
        $teknisi = (new User)->forceFill($pemilik->getAttributes());
        $teknisi->exists = true;
        $teknisi->role = User::ROLE_TEKNISI;

        $request = Request::create('/api/calibrations/lembar-kerja', 'GET', ['profil' => $profil->kode()]);
        $request->setUserResolver(fn () => $teknisi);
        $request->attributes->set(PerubahanLembarKerja::ATTR_LEWATI, ! $denganPerubahan);

        $respons = app(CalibrationController::class)->lembarKerja($request, $this->registry);

        abort_unless($respons instanceof JsonResponse && $respons->getStatusCode() === 200, 404, 'Alat ini tidak punya lembar kerja.');

        return $respons->getData(true)['data'];
    }

    /**
     * Apa yang boleh diubah Studio untuk profil ini.
     *
     * - `field_terkunci`: SEMUA field. Belum ada bukti per-field bahwa sebuah field tidak dipakai hitung,
     *   jadi tak satu pun boleh dihapus/disembunyikan (Studio hanya mengubah teks tampilan).
     * - `titik`: selalu `false`. Nominal titik dipatok profil (tabel standar, CMC, `standarPerTitik`);
     *   variasi titik sesi sudah punya jalurnya sendiri (`batas_titik`, bagian 55) dan bukan hak lembar.
     * - `pengulangan`: `true` hanya bila SEMUA tabel di `batas_titik` menyatakan rentang pengulangan
     *   (min < maks) yang ditegakkan server. Profil tanpa pernyataan itu: `false` (ragu = false).
     *
     * @param  array<string, mixed>  $asli
     * @return array<string, mixed>
     */
    public function bisaDiubah(array $asli): array
    {
        $terkunci = [];

        foreach ($asli['bagian'] ?? [] as $bagian) {
            foreach ($bagian['field'] ?? [] as $field) {
                $terkunci[] = $field['kode'];
            }
        }

        $min = null;
        $maks = null;
        $batas = $asli['batas_titik'] ?? [];
        $tabel = ($batas['didukung'] ?? false) ? ($batas['tabel'] ?? []) : [];
        $bisa = $tabel !== [];

        foreach ($tabel as $t) {
            $p = $t['pengulangan'] ?? null;

            if (! is_array($p) || ! isset($p['min'], $p['maks']) || (int) $p['min'] >= (int) $p['maks']) {
                $bisa = false;

                break;
            }

            $min = max($min ?? 0, (int) $p['min']);
            $maks = min($maks ?? PHP_INT_MAX, (int) $p['maks']);
        }

        $bisa = $bisa && $min !== null && $min < $maks;

        return [
            'field_terkunci' => $terkunci,
            'titik' => false,
            'pengulangan' => $bisa,
            'pengulangan_min' => $bisa ? $min : null,
            'pengulangan_maks' => $bisa ? $maks : null,
        ];
    }

    /**
     * Simpan seluruh set perubahan (menggantikan yang lama) sebagai versi aktif baru.
     *
     * @param  array<string, mixed>  $diminta
     * @return array<string, mixed> detail baru
     */
    public function simpan(User $pemilik, CalibrationProfile $profil, array $diminta, ?string $catatan): array
    {
        $asli = $this->bentukHp($pemilik, $profil, denganPerubahan: false);
        $baru = $this->validasi($diminta, $asli, $this->bisaDiubah($asli));

        $this->tulisVersi($pemilik, $profil, $baru, $asli, $catatan, null);

        return $this->detail($pemilik, $profil);
    }

    /** @return array<string, mixed> detail baru */
    public function kembalikan(User $pemilik, CalibrationProfile $profil, ?int $nomorVersi): array
    {
        $org = (int) $pemilik->organization_id;
        $asli = $this->bentukHp($pemilik, $profil, denganPerubahan: false);
        $target = [];
        $catatan = 'Dikembalikan ke bentuk asli.';

        if ($nomorVersi !== null) {
            $versi = $this->versiPaket($org, $profil->kode())->where('nomor_versi', $nomorVersi)->first();

            if ($versi === null) {
                throw ValidationException::withMessages(['versi' => 'Versi '.$nomorVersi.' tidak ada untuk lembar ini.']);
            }

            $target = PerubahanLembarKerja::perubahanDariVersi($versi);
            $catatan = 'Dikembalikan ke versi '.$nomorVersi.'.';
        }

        $this->tulisVersi($pemilik, $profil, $target, $asli, $catatan, $nomorVersi);

        return $this->detail($pemilik, $profil);
    }

    /** @return list<array<string, mixed>> */
    public function riwayat(int $organisasiId, CalibrationProfile $profil): array
    {
        return $this->versiPaket($organisasiId, $profil->kode())
            ->orderByDesc('nomor_versi')
            ->get()
            ->map(fn (PaketAcuanVersi $v): array => [
                'versi' => $v->nomor_versi,
                'diubah_pada' => $v->disahkan_pada?->toIso8601String(),
                'diubah_oleh' => $this->namaPengguna($v->disahkan_oleh),
                'catatan' => $v->alasan,
                'ringkas' => array_values($v->isiTerurai()['ringkas'] ?? []),
            ])->all();
    }

    /** @return Builder<PaketAcuanVersi> */
    private function versiPaket(int $organisasiId, string $kodeProfil)
    {
        return PaketAcuanVersi::query()
            ->select('paket_acuan_versi.*')
            ->join('paket_acuan', 'paket_acuan.id', '=', 'paket_acuan_versi.paket_acuan_id')
            ->where('paket_acuan.organization_id', $organisasiId)
            ->where('paket_acuan.kode_profil', PerubahanLembarKerja::kodePaket($kodeProfil))
            ->where('paket_acuan_versi.jenis', PaketAcuanVersi::JENIS_BENTUK);
    }

    /**
     * @param  array<string, mixed>  $diminta
     * @param  array<string, mixed>  $asli
     * @param  array<string, mixed>  $bisa
     * @return array<string, mixed> perubahan ternormalisasi (hanya yang beda dari asli)
     */
    private function validasi(array $diminta, array $asli, array $bisa): array
    {
        $galat = [];
        $hasil = [];

        foreach (array_keys($diminta) as $kunci) {
            if (! in_array($kunci, self::KUNCI_ATAS, true)) {
                $galat['perubahan.'.$kunci] = 'Bagian "'.$kunci.'" tidak bisa diubah.';
            }
        }

        if (array_key_exists('judul', $diminta)) {
            $judul = $this->teks($diminta['judul'], self::MAKS_TEKS);

            if ($judul === null) {
                $galat['perubahan.judul'] = 'Judul lembar tidak boleh kosong (maksimal '.self::MAKS_TEKS.' huruf).';
            } elseif ($judul !== (string) ($asli['judul'] ?? '')) {
                $hasil['judul'] = $judul;
            }
        }

        $bagianAsli = [];
        $fieldAsli = [];

        foreach ($asli['bagian'] ?? [] as $b) {
            $bagianAsli[$b['kode']] = $b;

            foreach ($b['field'] ?? [] as $f) {
                $fieldAsli[$f['kode']] = $f;
            }
        }

        foreach ($this->peta($diminta, 'bagian', $galat) as $kode => $isi) {
            $kunci = 'perubahan.bagian.'.$kode;

            if (! isset($bagianAsli[$kode])) {
                $galat[$kunci] = 'Bagian "'.$kode.'" tidak ada di lembar ini.';

                continue;
            }

            if (! is_array($isi) || array_diff(array_keys($isi), ['judul']) !== []) {
                $galat[$kunci] = 'Bagian hanya bisa diubah judulnya.';

                continue;
            }

            if (array_key_exists('judul', $isi)) {
                $judul = $this->teks($isi['judul'], self::MAKS_TEKS);

                if ($judul === null) {
                    $galat[$kunci.'.judul'] = 'Judul bagian tidak boleh kosong (maksimal '.self::MAKS_TEKS.' huruf).';
                } elseif ($judul !== (string) ($bagianAsli[$kode]['judul'] ?? '')) {
                    $hasil['bagian'][$kode] = ['judul' => $judul];
                }
            }
        }

        $terkunci = array_flip($bisa['field_terkunci']);

        foreach ($this->peta($diminta, 'field', $galat) as $kode => $isi) {
            $kunci = 'perubahan.field.'.$kode;

            if (! isset($fieldAsli[$kode])) {
                $galat[$kunci] = 'Isian "'.$kode.'" tidak ada di lembar ini.';

                continue;
            }

            if (! is_array($isi)) {
                $galat[$kunci] = 'Isian hanya bisa diubah label dan satuannya.';

                continue;
            }

            foreach (array_diff(array_keys($isi), ['label', 'satuan']) as $lain) {
                $galat[$kunci.'.'.$lain] = isset($terkunci[$kode]) && in_array($lain, ['hapus', 'sembunyi', 'tampil', 'tipe', 'wajib', 'kode'], true)
                    ? 'Isian ini dipakai hitung dan terkunci: tidak bisa dihapus, disembunyikan, atau diubah jenisnya.'
                    : 'Isian hanya bisa diubah label dan satuannya.';
            }

            if (array_key_exists('label', $isi)) {
                $label = $this->teks($isi['label'], self::MAKS_TEKS);

                if ($label === null) {
                    $galat[$kunci.'.label'] = 'Label tidak boleh kosong (maksimal '.self::MAKS_TEKS.' huruf).';
                } elseif ($label !== (string) ($fieldAsli[$kode]['label'] ?? '')) {
                    $hasil['field'][$kode]['label'] = $label;
                }
            }

            if (array_key_exists('satuan', $isi)) {
                $satuan = $isi['satuan'];

                if ($satuan !== null && (! is_string($satuan) || mb_strlen(trim($satuan)) > self::MAKS_SATUAN)) {
                    $galat[$kunci.'.satuan'] = 'Satuan maksimal '.self::MAKS_SATUAN.' huruf.';
                } else {
                    $satuan = $satuan === null || trim($satuan) === '' ? null : trim($satuan);

                    if ($satuan !== ($fieldAsli[$kode]['satuan'] ?? null)) {
                        $hasil['field'][$kode]['satuan'] = $satuan;
                    }
                }
            }
        }

        if (array_key_exists('titik', $diminta) && ! $bisa['titik']) {
            $galat['perubahan.titik'] = 'Lembar ini tidak mengizinkan perubahan titik ukur.';
        } elseif (array_key_exists('titik', $diminta)) {
            $galat['perubahan.titik'] = 'Perubahan titik ukur belum didukung.';
        }

        if (array_key_exists('jumlah_pengulangan', $diminta)) {
            $n = $diminta['jumlah_pengulangan'];

            if (! $bisa['pengulangan']) {
                $galat['perubahan.jumlah_pengulangan'] = 'Lembar ini tidak mengizinkan perubahan jumlah ulangan.';
            } elseif (! is_int($n) || $n < $bisa['pengulangan_min'] || $n > $bisa['pengulangan_maks']) {
                $galat['perubahan.jumlah_pengulangan'] = 'Jumlah ulangan harus bilangan bulat '.$bisa['pengulangan_min'].'–'.$bisa['pengulangan_maks'].'.';
            } elseif ($n !== (int) ($asli['jumlah_pengulangan'] ?? $n)) {
                $hasil['jumlah_pengulangan'] = $n;
            }
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }

        return $hasil;
    }

    /**
     * @param  array<string, mixed>  $diminta
     * @param  array<string, string>  $galat
     * @return array<string, mixed>
     */
    private function peta(array $diminta, string $kunci, array &$galat): array
    {
        if (! array_key_exists($kunci, $diminta)) {
            return [];
        }

        if (! is_array($diminta[$kunci]) || ($diminta[$kunci] !== [] && array_is_list($diminta[$kunci]))) {
            $galat['perubahan.'.$kunci] = 'Bentuknya harus objek berkunci.';

            return [];
        }

        return $diminta[$kunci];
    }

    private function teks(mixed $nilai, int $maks): ?string
    {
        if (! is_string($nilai)) {
            return null;
        }

        $nilai = trim($nilai);

        return $nilai === '' || mb_strlen($nilai) > $maks ? null : $nilai;
    }

    /**
     * @param  array<string, mixed>  $baru
     * @param  array<string, mixed>  $asli
     */
    private function tulisVersi(User $pemilik, CalibrationProfile $profil, array $baru, array $asli, ?string $catatan, ?int $dariVersi): PaketAcuanVersi
    {
        $org = (int) $pemilik->organization_id;
        $paket = $this->pastikanPaket($org, $profil);

        return DB::transaction(function () use ($paket, $org, $pemilik, $profil, $baru, $asli, $catatan, $dariVersi): PaketAcuanVersi {
            // Kunci paket dulu: dua simpan bersamaan tidak boleh sama-sama jadi `aktif`.
            PaketAcuan::query()->whereKey($paket->id)->lockForUpdate()->first();

            $lama = PaketAcuanVersi::query()->where('paket_acuan_id', $paket->id)
                ->where('jenis', PaketAcuanVersi::JENIS_BENTUK)
                ->where('status', PaketAcuanVersi::STATUS_AKTIF)->lockForUpdate()->get();
            $sebelum = $lama->isEmpty() ? [] : PerubahanLembarKerja::perubahanDariVersi($lama->sortByDesc('nomor_versi')->first());
            $nomor = 1 + (int) PaketAcuanVersi::query()->where('paket_acuan_id', $paket->id)
                ->where('jenis', PaketAcuanVersi::JENIS_BENTUK)->max('nomor_versi');
            $ringkas = $this->ringkas($sebelum, $baru, $asli);
            $kanonik = PerubahanLembarKerja::kanonik([
                'perubahan' => $baru,
                'ringkas' => $ringkas,
                'catatan' => $catatan,
            ]);

            foreach ($lama as $l) {
                $l->forceFill(['status' => PaketAcuanVersi::STATUS_PENSIUN, 'berlaku_sampai' => now()->toDateString()])->save();
                AlurVersiAcuan::catat($l, PaketAcuanLog::AKSI_PENSIUN, PaketAcuanVersi::STATUS_AKTIF, PaketAcuanVersi::STATUS_PENSIUN, $pemilik->id,
                    'Digantikan lembar kerja versi '.$nomor.'.', rincian: ['digantikan_oleh_versi' => $nomor]);
            }

            $versi = PaketAcuanVersi::create([
                'paket_acuan_id' => $paket->id,
                'organization_id' => $org,
                'jenis' => PaketAcuanVersi::JENIS_BENTUK,
                'nomor_versi' => $nomor,
                'status' => PaketAcuanVersi::STATUS_AKTIF,
                'isi' => $kanonik,
                'isi_sha256' => hash('sha256', $kanonik),
                'skema_versi' => PerubahanLembarKerja::SKEMA_VERSI,
                'dasar_versi_id' => $lama->sortByDesc('nomor_versi')->first()?->id,
                'berlaku_mulai' => now()->toDateString(),
                'alasan' => $catatan,
                'dibuat_oleh' => $pemilik->id,
                'disahkan_oleh' => $pemilik->id,
                'disahkan_pada' => now(),
            ]);

            AlurVersiAcuan::catat($versi, PaketAcuanLog::AKSI_DIBUAT, null, PaketAcuanVersi::STATUS_AKTIF, $pemilik->id,
                $catatan ?? 'Lembar kerja diubah dari Studio.',
                sumber: ['asal' => 'studio_lembar_kerja', 'profil' => $profil->kode(), 'dari_versi' => $dariVersi],
                rincian: ['ringkas' => $ringkas, 'sebelum' => $sebelum, 'sesudah' => $baru],
            );

            return $versi;
        });
    }

    private function pastikanPaket(int $org, CalibrationProfile $profil): PaketAcuan
    {
        $kode = PerubahanLembarKerja::kodePaket($profil->kode());
        $cari = fn (): ?PaketAcuan => PaketAcuan::query()->where('organization_id', $org)->where('kode_profil', $kode)->first();

        if (($ada = $cari()) !== null) {
            return $ada;
        }

        try {
            return PaketAcuan::create([
                'organization_id' => $org,
                'kode_profil' => $kode,
                'nama' => 'Lembar kerja '.$profil->namaAlatKemampuan(),
                'skema_versi' => PerubahanLembarKerja::SKEMA_VERSI,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $cari() ?? throw new \RuntimeException('Paket lembar kerja tidak bisa dibuat.');
        }
    }

    /**
     * Kalimat pendek tentang apa yang berubah dibanding versi aktif sebelumnya; ditulis dengan teks asli
     * yang terbaca orang, bukan id teknis.
     *
     * @param  array<string, mixed>  $sebelum
     * @param  array<string, mixed>  $baru
     * @param  array<string, mixed>  $asli
     * @return list<string>
     */
    private function ringkas(array $sebelum, array $baru, array $asli): array
    {
        $baris = [];
        $q = fn (mixed $v): string => $v === null ? '(kosong)' : '"'.$v.'"';

        if (($sebelum['judul'] ?? null) !== ($baru['judul'] ?? null)) {
            $baris[] = isset($baru['judul'])
                ? 'Judul lembar: '.$q($sebelum['judul'] ?? $asli['judul'] ?? null).' menjadi '.$q($baru['judul'])
                : 'Judul lembar dikembalikan ke asli: '.$q($asli['judul'] ?? null);
        }

        foreach ($asli['bagian'] ?? [] as $b) {
            $lama = $sebelum['bagian'][$b['kode']]['judul'] ?? null;
            $baruJudul = $baru['bagian'][$b['kode']]['judul'] ?? null;

            if ($lama !== $baruJudul) {
                $baris[] = $baruJudul === null
                    ? 'Judul bagian dikembalikan ke asli: '.$q($b['judul'] ?? null)
                    : 'Judul bagian '.$q($b['judul'] ?? null).' menjadi '.$q($baruJudul);
            }

            foreach ($b['field'] ?? [] as $f) {
                foreach (['label' => 'Label', 'satuan' => 'Satuan'] as $kolom => $nama) {
                    $ada = fn (array $p): bool => isset($p['field'][$f['kode']]) && array_key_exists($kolom, $p['field'][$f['kode']]);
                    $nilaiLama = $ada($sebelum) ? $sebelum['field'][$f['kode']][$kolom] : ($f[$kolom] ?? null);
                    $nilaiBaru = $ada($baru) ? $baru['field'][$f['kode']][$kolom] : ($f[$kolom] ?? null);

                    if ($nilaiLama !== $nilaiBaru) {
                        $baris[] = $nama.' isian '.$q($f['label'] ?? null).': '.$q($nilaiLama).' menjadi '.$q($nilaiBaru);
                    }
                }
            }
        }

        if (($sebelum['jumlah_pengulangan'] ?? null) !== ($baru['jumlah_pengulangan'] ?? null)) {
            $baris[] = 'Jumlah ulangan: '.($sebelum['jumlah_pengulangan'] ?? $asli['jumlah_pengulangan'] ?? '?').' menjadi '.($baru['jumlah_pengulangan'] ?? $asli['jumlah_pengulangan'] ?? '?');
        }

        return $baris === [] ? ['Tidak ada perubahan teks.'] : $baris;
    }

    private function namaPengguna(?int $id): ?string
    {
        return $id === null ? null : User::query()->whereKey($id)->value('name');
    }
}
