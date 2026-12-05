<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Blok `surel` di `GET /api/health` (keputusan pemilik 5 Des 2026: lupa sandi harus
 * jalan). Hanya nama transport + lengkap/tidaknya konfigurasi — host, user, sandi,
 * kunci, dan alamat pengirim tidak pernah keluar.
 */
class HealthSurelTest extends TestCase
{
    private const RAHASIA = 'sandi-smtp-rahasia-123';

    public function test_log_atau_array_tidak_siap(): void
    {
        foreach (['log', 'array'] as $mailer) {
            config(['mail.default' => $mailer, 'mail.from.address' => 'lab@ptsidik.test']);

            $this->getJson('/api/health')
                ->assertJsonPath('surel.driver', $mailer)
                ->assertJsonPath('surel.siap', false);
        }
    }

    public function test_smtp_lengkap_siap_tanpa_membocorkan_isi_konfigurasi(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.rahasia.test',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'pengguna-rahasia',
            'mail.mailers.smtp.password' => self::RAHASIA,
            'mail.from.address' => 'lab@ptsidik.test',
        ]);

        $balasan = $this->getJson('/api/health')
            ->assertJsonPath('surel', ['driver' => 'smtp', 'siap' => true]);

        foreach (['smtp.rahasia.test', 'pengguna-rahasia', self::RAHASIA, 'lab@ptsidik.test'] as $rahasia) {
            $this->assertStringNotContainsString($rahasia, $balasan->getContent());
        }
    }

    public function test_smtp_tanpa_sandi_atau_pengirim_bawaan_tidak_siap(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.rahasia.test',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'pengguna',
            'mail.mailers.smtp.password' => null,
            'mail.from.address' => 'lab@ptsidik.test',
        ]);
        $this->getJson('/api/health')->assertJsonPath('surel.siap', false);

        config(['mail.mailers.smtp.password' => 'ada', 'mail.from.address' => 'hello@example.com']);
        $this->getJson('/api/health')->assertJsonPath('surel.siap', false);
    }
}
