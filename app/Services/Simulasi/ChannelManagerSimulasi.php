<?php

namespace App\Services\Simulasi;

use App\Support\Simulasi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Collection;

/**
 * Notifikasi antre (`ShouldQueue`) untuk penerima SIMULASI dikirim langsung,
 * bukan lewat antrean `default`. Worker produksi memproses satu job lalu
 * restart (`--max-jobs=1`); ratusan job notifikasi palsu akan menunda PDF
 * sertifikat asli. Kanal luar (push, surel) tetap dibatalkan oleh
 * `SimulasiServiceProvider`, jadi yang tersisa hanya baris kanal `database`.
 * Penerima asli tidak berubah: tetap diantrekan seperti biasa.
 */
class ChannelManagerSimulasi extends ChannelManager
{
    public function send($notifiables, $notification)
    {
        if (! $notification instanceof ShouldQueue || Simulasi::organisasiId() === null) {
            parent::send($notifiables, $notification);

            return;
        }

        $daftar = $notifiables instanceof Collection || is_array($notifiables)
            ? collect($notifiables)
            : collect([$notifiables]);

        [$sim, $asli] = $daftar->partition(fn ($penerima) => is_object($penerima) && Simulasi::adalahPenerima($penerima));

        if ($sim->isNotEmpty()) {
            parent::sendNow($this->bentukAsal($notifiables, $sim), $notification);
        }

        if ($asli->isNotEmpty()) {
            parent::send($this->bentukAsal($notifiables, $asli), $notification);
        }
    }

    /** Pertahankan Eloquent Collection supaya `NotificationSender` memuat relasi seperti semula. */
    private function bentukAsal(mixed $asal, Collection $bagian): mixed
    {
        return $asal instanceof EloquentCollection ? new EloquentCollection($bagian->values()->all()) : $bagian->values();
    }
}
