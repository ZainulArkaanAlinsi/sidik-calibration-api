<?php

namespace App\Providers;

use App\Jobs\GenerateCertificate;
use App\Services\Simulasi\ChannelManagerSimulasi;
use App\Support\Simulasi;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Mime\Address;

/**
 * Pagar simulasi produksi (kontrak 5 Des 2026: "Notifikasi push, email, dan
 * Gemini tidak boleh terpicu untuk data simulasi").
 *
 * Tiga pagar, semuanya di SATU pintu bersama, bukan di tiap pemanggil:
 *
 * 1. Notifikasi: saluran selain `database` (push FCM, mail, broadcast, dst.)
 *    dibatalkan untuk penerima simulasi. Lonceng di aplikasi tetap terisi supaya
 *    beban uji beban tetap realistis; yang keluar server tidak.
 * 2. Surel langsung (`Mail::to()`): dibatalkan bila salah satu penerimanya
 *    beralamat `@simulasi.invalid`.
 * 3. HTTP keluar (Gemini, Anthropic, Vision, Places, FCM, ...): selama permintaan
 *    yang sedang berjalan dikirim akun simulasi, TIDAK ada panggilan keluar —
 *    klien HTTP menerima 503 buatan, dan pemanggilnya menempuh jalur "layanan
 *    sedang tidak tersedia" yang sudah ada.
 *
 * Pagar menyala selalu, bukan hanya saat `SIMULASI_TOKEN` terisi: data simulasi
 * bisa tertinggal sesudah token dicabut, dan pengingat terjadwal tetap
 * menyapunya.
 */
class SimulasiServiceProvider extends ServiceProvider
{
    /**
     * Satu-satunya saluran notifikasi yang tetap jalan untuk penerima simulasi.
     * `broadcast` ikut dibatalkan: `BroadcastNotificationCreated` diantrekan ke
     * `default` dan akan menunda PDF sertifikat asli di worker produksi.
     */
    private const SALURAN_DALAM = ['database'];

    public function boot(): void
    {
        // Menggantikan manajer notifikasi bawaan (lihat ChannelManagerSimulasi).
        // Diganti di boot(), sesudah semua provider (termasuk
        // NotificationServiceProvider kerangka) mendaftar. Repo ini tidak
        // mendaftarkan kanal kustom lewat `Notification::extend`, jadi tidak ada
        // driver yang hilang.
        $this->app->singleton(ChannelManager::class, fn ($app) => new ChannelManagerSimulasi($app));
        Notification::clearResolvedInstance(ChannelManager::class);

        Event::listen(NotificationSending::class, function (NotificationSending $event): ?bool {
            // Uji alur: tidak ada kabar apa pun ke admin sungguhan, termasuk kanal dalam-aplikasi.
            if (Simulasi::ujiAlurBerjalan()) {
                return false;
            }

            if (in_array($event->channel, self::SALURAN_DALAM, true)) {
                return null;
            }

            return Simulasi::adalahPenerima($event->notifiable) ? false : null;
        });

        Event::listen(MessageSending::class, function (MessageSending $event): ?bool {
            if (Simulasi::ujiAlurBerjalan()) {
                return false;
            }

            $penerima = [
                ...$event->message->getTo(),
                ...$event->message->getCc(),
                ...$event->message->getBcc(),
            ];

            foreach ($penerima as $alamat) {
                if ($alamat instanceof Address && Simulasi::adalahAlamat($alamat->getAddress())) {
                    return false;
                }
            }

            return null;
        });

        // `HttpFactory` singleton (FoundationServiceProvider) — instans yang sama
        // dipakai facade `Http` dan yang disuntikkan ke `FcmPengirimPush`.
        $this->app->make(HttpFactory::class)->globalMiddleware(
            static fn (callable $lanjut) => static function (RequestInterface $permintaan, array $opsi) use ($lanjut) {
                if (! Simulasi::permintaanDariSimulasi()) {
                    return $lanjut($permintaan, $opsi);
                }

                Log::info('Panggilan HTTP keluar ditahan: permintaan dari akun simulasi.', [
                    'host' => $permintaan->getUri()->getHost(),
                ]);

                return Create::promiseFor(new Psr7Response(503, ['Content-Type' => 'application/json'], '{"error":"simulasi: panggilan luar ditahan"}'));
            },
        );

        // Antrean `database`/lainnya: job tidak pernah dijalankan worker produksi,
        // jadi baris sertifikatnya ditandai menunggu saat job diparkir.
        Event::listen(JobQueued::class, function (JobQueued $event): void {
            if ($event->queue === Simulasi::ANTREAN && $event->job instanceof GenerateCertificate) {
                Simulasi::parkirSertifikat($event->job->calibrationSessionId);
            }
        });

        RateLimiter::for('simulasi-render', fn () => Limit::perMinute(max(1, (int) config('simulasi.render_per_menit', 6))));

        RateLimiter::for('simulasi', fn (Request $request) => Limit::perMinute(30)->by('simulasi|'.$request->ip()));
    }
}
