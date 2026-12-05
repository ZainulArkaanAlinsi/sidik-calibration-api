<?php

namespace App\Services\Pelanggan;

use App\Exceptions\Pelanggan\AksiPelangganDitolak;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use stdClass;

/**
 * Verifikasi Firebase ID token untuk "Masuk dengan Google" (keputusan pemilik
 * 4 Des 2026) — tanpa Firebase Admin SDK.
 *
 * Aturannya mengikuti dokumen resmi "Verify ID tokens using a third-party JWT
 * library": header `alg` RS256 dengan `kid` yang ada di daftar kunci publik
 * securetoken; `aud` = project; `iss` = `https://securetoken.google.com/<project>`;
 * `exp` di depan, `iat` dan `auth_time` di belakang; `sub` tidak kosong.
 * Ditambah dua syarat lab: `email_verified` harus `true` dan
 * `firebase.sign_in_provider` harus `google.com` — token dari penyedia lain
 * (anonim, email/sandi Firebase) tidak membuktikan apa pun soal email.
 *
 * Yang dikembalikan HANYA uid, email (huruf kecil), dan nama tampilan Google
 * (`name`, boleh kosong — dipakai saat akun pelanggan baru dibuat, keputusan
 * pemilik 5 Des 2026). Token dan klaim lain tidak pernah ditulis ke log.
 */
class VerifikasiTokenFirebase
{
    private const KUNCI_CACHE = 'firebase-auth|kunci-publik';

    /** Dipakai bila Google tidak mengirim `Cache-Control: max-age`. */
    private const TTL_BAWAAN_DETIK = 3600;

    /** Jarak minimum antar-pengambilan ulang kunci karena `kid` tak dikenal. */
    private const JEDA_SEGARKAN_DETIK = 300;

    /** Kunci sudah diambil dari Google di request ini (cache kosong) — jangan ambil dua kali. */
    private bool $baruDiambil = false;

    /**
     * @return array{uid: string, email: string, nama: string}
     *
     * @throws AksiPelangganDitolak 401 `token_google_tidak_sah` atau 503 `masuk_google_tidak_tersedia`
     */
    public function verifikasi(string $idToken): array
    {
        $project = trim((string) config('services.firebase_auth.project_id'));

        if ($project === '') {
            throw $this->tidakTersedia();
        }

        $kunci = $this->kunciPublik();
        $kid = $this->kidDariHeader($idToken);

        // Google merotasi kunci; `kid` yang belum ada di cache bisa berarti
        // kunci baru. Ambil ulang SEKALI, dan paling sering sekali per 5 menit
        // (kunci cache tidak dilepas, jadi umurnya yang membatasi) supaya token
        // ber-kid sampah tidak bisa dipakai membanjiri Google dari server ini.
        if ($kid !== null && ! isset($kunci[$kid]) && ! $this->baruDiambil && Cache::lock(self::KUNCI_CACHE.'|segarkan', self::JEDA_SEGARKAN_DETIK)->get()) {
            $kunci = $this->kunciDari($this->ambilKunci());
        }

        $toleransi = max(0, (int) config('services.firebase_auth.toleransi_detik', 60));
        $sekarang = now()->getTimestamp();

        $leewayLama = JWT::$leeway;
        $timestampLama = JWT::$timestamp;
        JWT::$leeway = $toleransi;
        JWT::$timestamp = $sekarang;

        try {
            $header = new stdClass;
            $klaim = JWT::decode($idToken, $kunci, $header);
        } catch (\Throwable $e) {
            throw $this->tidakSah('tanda_tangan_atau_waktu', $e);
        } finally {
            JWT::$leeway = $leewayLama;
            JWT::$timestamp = $timestampLama;
        }

        if (($header->alg ?? null) !== 'RS256') {
            throw $this->tidakSah('alg');
        }

        if (($klaim->aud ?? null) !== $project) {
            throw $this->tidakSah('aud');
        }

        if (($klaim->iss ?? null) !== 'https://securetoken.google.com/'.$project) {
            throw $this->tidakSah('iss');
        }

        // php-jwt hanya memeriksa exp/iat bila klaimnya ADA; Firebase wajib punya.
        foreach (['exp', 'iat', 'auth_time'] as $nama) {
            if (! isset($klaim->{$nama}) || ! is_numeric($klaim->{$nama})) {
                throw $this->tidakSah($nama);
            }
        }

        if ((int) $klaim->exp <= $sekarang - $toleransi) {
            throw $this->tidakSah('exp');
        }

        if ((int) $klaim->iat > $sekarang + $toleransi || (int) $klaim->auth_time > $sekarang + $toleransi) {
            throw $this->tidakSah('iat');
        }

        $uid = $klaim->sub ?? null;

        if (! is_string($uid) || trim($uid) === '' || strlen($uid) > 128) {
            throw $this->tidakSah('sub');
        }

        if (($klaim->firebase->sign_in_provider ?? null) !== 'google.com') {
            throw $this->tidakSah('penyedia');
        }

        if (($klaim->email_verified ?? null) !== true) {
            throw new AksiPelangganDitolak(
                'email_google_belum_terverifikasi',
                'Email akun Google ini belum terverifikasi. Gunakan akun Google lain atau masuk dengan email dan sandi.',
                403,
            );
        }

        $email = $klaim->email ?? null;

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw $this->tidakSah('email');
        }

        $nama = is_string($klaim->name ?? null) ? trim(mb_substr($klaim->name, 0, 255)) : '';

        return ['uid' => $uid, 'email' => mb_strtolower(trim($email)), 'nama' => $nama];
    }

    /**
     * Kunci publik securetoken, di-cache selama `max-age` dari Google.
     *
     * @return array<string, Key>
     */
    private function kunciPublik(): array
    {
        $sertifikat = Cache::get(self::KUNCI_CACHE);

        if (! is_array($sertifikat) || $sertifikat === []) {
            $sertifikat = $this->ambilKunci();
            $this->baruDiambil = true;
        }

        return $this->kunciDari($sertifikat);
    }

    /**
     * @param  array<mixed>  $sertifikat
     * @return array<string, Key>
     */
    private function kunciDari(array $sertifikat): array
    {
        $kunci = [];

        foreach ($sertifikat as $kid => $pem) {
            if (is_string($kid) && is_string($pem) && $pem !== '') {
                $kunci[$kid] = new Key($pem, 'RS256');
            }
        }

        if ($kunci === []) {
            throw $this->tidakTersedia();
        }

        return $kunci;
    }

    /** @return array<string, string> */
    private function ambilKunci(): array
    {
        try {
            $balasan = Http::timeout(10)->acceptJson()->get((string) config('services.firebase_auth.url_kunci'));
        } catch (\Throwable $e) {
            Log::warning('Gagal mengambil kunci publik Firebase Auth.', ['galat' => $e::class]);

            throw $this->tidakTersedia();
        }

        $isi = $balasan->json();

        if (! $balasan->successful() || ! is_array($isi) || $isi === []) {
            Log::warning('Kunci publik Firebase Auth tidak terbaca.', ['status' => $balasan->status()]);

            throw $this->tidakTersedia();
        }

        $ttl = self::TTL_BAWAAN_DETIK;

        if (preg_match('/max-age=(\d+)/i', (string) $balasan->header('Cache-Control'), $cocok) === 1) {
            $ttl = (int) $cocok[1];
        }

        if ($ttl > 0) {
            Cache::put(self::KUNCI_CACHE, $isi, $ttl);
        }

        return $isi;
    }

    /** `kid` dari header JWT tanpa memverifikasi apa pun; `null` bila tak terbaca. */
    private function kidDariHeader(string $idToken): ?string
    {
        $bagian = explode('.', $idToken, 2);
        $json = base64_decode(strtr($bagian[0], '-_', '+/'), true);
        $header = $json === false ? null : json_decode($json, true);

        return is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : null;
    }

    private function tidakSah(string $alasan, ?\Throwable $e = null): AksiPelangganDitolak
    {
        // Alasan teknis hanya ke log (tanpa token/email), balasan ke klien satu
        // kalimat: membedakan "aud salah" dari "kedaluwarsa" tidak menolong
        // pengguna dan membantu orang yang sedang menyusun token palsu.
        Log::info('Token Google pelanggan ditolak.', ['alasan' => $alasan, 'galat' => $e !== null ? $e::class : null]);

        return new AksiPelangganDitolak(
            'token_google_tidak_sah',
            'Masuk dengan Google gagal. Silakan coba lagi.',
            401,
        );
    }

    private function tidakTersedia(): AksiPelangganDitolak
    {
        return new AksiPelangganDitolak(
            'masuk_google_tidak_tersedia',
            'Masuk dengan Google sedang tidak tersedia. Silakan masuk dengan email dan sandi.',
            503,
        );
    }
}
