<?php

namespace Tests\Concerns;

use App\Models\PaketAcuanVersi;
use App\Services\Acuan\SumberAcuan;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Support\JsonKanonik;
use ReflectionProperty;

/**
 * Uji paritas JSON vs DB: bila `DATA_ACUAN_SUMBER=db`, tiap tes di `tests/Feature/Paritas/`
 * memasang, untuk SETIAP paket ber-skemaAcuan, versi data yang isinya persis yang akan
 * ditulis `acuan:impor-awal` (`JsonKanonik::dariTeks(berkas)`) sebagai lingkup `SumberAcuan`.
 * Versinya dibangun di memori (tanpa DB), jadi jalan juga di tes yang tidak memakai
 * RefreshDatabase. Jalur impor ke tabel sungguhan dibuktikan terpisah oleh
 * `AcuanParitasJsonDbSemuaPaketTest` dan `ImporAwalAcuanTest`.
 *
 * Tanpa pemasangan ini tes paritas yang memanggil `Calculator::hitungSesi()` langsung
 * tidak pernah masuk `denganVersi()` dan `SumberAcuan::isi()` jatuh ke berkas, jadi
 * "lulus dengan sumber db" tidak membuktikan apa pun (dibuktikan dengan probe di
 * `isiVersi()`). Dengan json (bawaan) trait ini tidak melakukan apa pun.
 */
trait AcuanDariDbUntukParitas
{
    protected function pasangAcuanDbUntukParitas(): void
    {
        if (config('acuan.sumber') !== 'db' || ! str_contains(static::class, '\\Paritas\\')) {
            return;
        }

        SumberAcuan::lupakanCache();

        $lingkup = [];

        foreach (app(CalibrationProfileRegistry::class)->paketAcuan() as $kode => $profil) {
            $berkas = database_path('data/'.$profil->skemaAcuan()['sumber_json']);
            $kanonik = JsonKanonik::dariTeks((string) file_get_contents($berkas));

            $versi = new PaketAcuanVersi;
            $versi->forceFill([
                'jenis' => PaketAcuanVersi::JENIS_DATA,
                'nomor_versi' => 1,
                'status' => PaketAcuanVersi::STATUS_AKTIF,
                'isi' => $kanonik,
                'isi_sha256' => JsonKanonik::sha256($kanonik),
            ]);

            $lingkup[$kode] = [$versi];
        }

        $prop = new ReflectionProperty(SumberAcuan::class, 'lingkup');
        $prop->setValue(app(SumberAcuan::class), $lingkup);
    }
}
