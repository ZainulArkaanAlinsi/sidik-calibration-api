<?php

namespace App\Notifications;

use App\Models\User;

/**
 * Akun baru (pelanggan lewat Google, atau karyawan lab lewat `POST /daftar`)
 * menunggu persetujuan — dikirim ke admin dan super admin organisasinya.
 *
 * Keputusan pemilik 5 Des 2026 (docs/perintah-frontend-akun-mandiri.md). Isinya
 * hanya nama dan jenis akun: push mendarat di layar kunci, jadi email pendaftar
 * tidak ikut. Rinciannya dibaca lewat `GET /api/akun-menunggu`.
 */
class AkunBaruMenunggu extends NotifikasiSistem
{
    public function __construct(
        private readonly int $userId,
        private readonly string $nama,
        private readonly string $jenis,
    ) {}

    public static function dari(User $akun): self
    {
        return new self(
            (int) $akun->getKey(),
            (string) ($akun->name ?: 'Tanpa nama'),
            $akun->role === User::ROLE_PELANGGAN ? 'pelanggan' : 'lab',
        );
    }

    /**
     * Kontrak aplikasi Lab (PR #272): deep link `tujuan` = `akun_menunggu` persis (tanpa
     * `:id`), di push DAN di baris database, supaya layar daftar Akun menunggu yang dibuka.
     */
    public const TUJUAN = 'akun_menunggu';

    /** @return array{judul: string, isi: string, data: array<string, string>} */
    public function toPush(object $notifiable): array
    {
        $isi = parent::toPush($notifiable);
        $isi['data']['tujuan'] = self::TUJUAN;

        return $isi;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return parent::toDatabase($notifiable) + ['tujuan' => self::TUJUAN];
    }

    protected function judul(): string
    {
        return 'Akun baru menunggu persetujuan';
    }

    protected function isi(): string
    {
        $jenis = $this->jenis === 'pelanggan' ? 'pelanggan' : 'karyawan lab';

        return "{$this->nama} mendaftar sebagai {$jenis}. Tinjau di daftar Akun menunggu.";
    }

    protected function kategori(): string
    {
        return 'akun_menunggu';
    }

    /** @return array<string, mixed> */
    protected function tautan(): array
    {
        return ['tipe' => 'akun_menunggu', 'id' => $this->userId];
    }

    protected function ikon(): string
    {
        return 'heroicon-o-user-plus';
    }

    protected function warna(): string
    {
        return 'warning';
    }
}
