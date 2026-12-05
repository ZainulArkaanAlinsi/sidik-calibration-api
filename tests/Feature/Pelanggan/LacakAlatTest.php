<?php

namespace Tests\Feature\Pelanggan;

use App\Filament\Resources\Equipment\Pages\EditEquipment;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\CustomerMember;
use App\Models\Equipment;
use App\Models\KodeAksesAlat;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\User;
use App\Services\Pelanggan\PenerbitKodeAkses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\JalurPelanggan;
use Tests\TestCase;

/**
 * Lacak alat — keputusan pemilik 5 Des 2026: lacak TANPA login (4 Des) dicabut; sekarang
 * `GET /api/pelanggan/v1/lacak?q=` untuk pengguna pelanggan yang sudah masuk, hanya alat
 * perusahaannya sendiri. Kode akses dari admin (sisi lab) tetap, dan jadi salah satu kunci
 * pencarian. Kontrak: docs/perintah-frontend-akun-mandiri.md §Lacak.
 */
class LacakAlatTest extends TestCase
{
    use JalurPelanggan, RefreshDatabase;

    private const LACAK = '/api/pelanggan/v1/lacak';

    private const POLA_KODE = '/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{5}-[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{5}$/';

    private Customer $pt;

    private Equipment $alat;

    private User $admin;

    private User $anggota;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanJalurPelanggan();

        $this->admin = $this->adminLab();
        $this->pt = $this->perusahaan('PT Pemilik Alat');
        $this->pt->forceFill([
            'alamat' => 'Jl. Rahasia Sekali No. 7',
            'email' => 'rahasia@pemilik.test',
            'telepon' => '+62811999888',
        ])->save();
        $this->alat = Equipment::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nama_alat' => 'Alat Uji Lacak',
            'merk' => 'MerekX',
            'model' => 'TipeY',
            'serial_number' => 'SN-LACAK-001',
            'status' => Equipment::STATUS_AKTIF,
        ]);

        // Anggota aktif PT pemilik alat — satu-satunya yang boleh melacaknya.
        $this->anggota = $this->pelanggan();
        CustomerMember::create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'user_id' => $this->anggota->id,
            'peran' => CustomerMember::PERAN_STAF,
            'status' => CustomerMember::STATUS_AKTIF,
        ]);
    }

    private function buatKode(?User $oleh = null): string
    {
        $this->permintaanBaru();

        return $this->withHeaders($this->bearerInternal($oleh ?? $this->admin))
            ->postJson("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
            ->assertCreated()
            ->json('data.kode');
    }

    private function lacak(string $q, ?User $oleh = null)
    {
        $this->permintaanBaru();

        return $this->withHeaders($this->bearer($oleh ?? $this->anggota))
            ->getJson(self::LACAK.'?q='.urlencode($q));
    }

    /** @return list<int> */
    private function idDitemukan(string $q): array
    {
        return array_column($this->lacak($q)->assertOk()->json('data'), 'id');
    }

    private function sertifikat(Equipment $alat, array $isi = []): Certificate
    {
        $sesi = CalibrationSession::factory()->create([
            'organization_id' => $alat->organization_id,
            'equipment_id' => $alat->id,
            'tanggal_kalibrasi' => '2026-11-20',
        ]);

        return Certificate::factory()->create([
            'organization_id' => $alat->organization_id,
            'calibration_session_id' => $sesi->id,
            'berlaku_sampai' => '2027-11-20',
            ...$isi,
        ]);
    }

    // --- Sisi admin ----------------------------------------------------------

    public function test_admin_membuat_kode_yang_hanya_dipulangkan_sekali_dan_disimpan_sebagai_hash(): void
    {
        $this->permintaanBaru();
        $respons = $this->withHeaders($this->bearerInternal($this->admin))
            ->postJson("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
            ->assertCreated()
            ->assertJsonStructure(['data' => ['kode', 'akhiran', 'dibuat_pada']]);

        $kode = $respons->json('data.kode');
        $this->assertMatchesRegularExpression(self::POLA_KODE, $kode);
        $this->assertSame(substr(str_replace('-', '', $kode), -4), $respons->json('data.akhiran'));

        $baris = KodeAksesAlat::query()->sole();
        $this->assertSame(hash_hmac('sha256', str_replace('-', '', $kode), (string) config('app.key')), $baris->kode_hash);
        $this->assertNotSame(hash('sha256', str_replace('-', '', $kode)), $baris->kode_hash);
        $this->assertNull($baris->dicabut_pada);

        // Kode polos & hash tidak masuk audit.
        $audit = AuditLog::query()->where('action', PenerbitKodeAkses::AKSI_DIBUAT)->sole();
        $this->assertSame('equipments', $audit->entity_type);
        $this->assertSame($this->admin->id, $audit->changed_by);
        $isiAudit = json_encode($audit->new_data);
        $this->assertStringNotContainsString(str_replace('-', '', $kode), $isiAudit);
        $this->assertStringNotContainsString($baris->kode_hash, $isiAudit);

        // GET hanya status + akhiran.
        $this->permintaanBaru();
        $status = $this->withHeaders($this->bearerInternal($this->admin))
            ->getJson("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
            ->assertOk()
            ->assertJsonPath('data.aktif', true)
            ->assertJsonPath('data.akhiran', $baris->akhiran);
        $this->assertStringNotContainsString(str_replace('-', '', $kode), $status->getContent());
    }

    public function test_super_admin_boleh_membuat_kode(): void
    {
        $this->assertMatchesRegularExpression(self::POLA_KODE, $this->buatKode($this->adminLab(User::ROLE_SUPER_ADMIN)));
    }

    public function test_kode_baru_mencabut_kode_lama(): void
    {
        $lama = $this->buatKode();
        $baru = $this->buatKode();

        $this->assertNotSame($lama, $baru);
        $this->assertSame(1, KodeAksesAlat::query()->whereNull('dicabut_pada')->count());
        $this->assertSame([], $this->idDitemukan($lama));
        $this->assertSame([$this->alat->id], $this->idDitemukan($baru));
    }

    public function test_cabut_kode_204_dan_kode_tidak_berlaku_lagi(): void
    {
        $kode = $this->buatKode();

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($this->admin))
            ->deleteJson("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
            ->assertNoContent();

        $this->assertDatabaseHas('audit_logs', [
            'action' => PenerbitKodeAkses::AKSI_DICABUT,
            'entity_id' => $this->alat->id,
            'changed_by' => $this->admin->id,
        ]);
        $this->assertSame([], $this->idDitemukan($kode));

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($this->admin))
            ->getJson("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_peran_selain_admin_ditolak_403(): void
    {
        foreach ([User::ROLE_TEKNISI, User::ROLE_VIEWER] as $peran) {
            $user = $this->adminLab($peran);

            foreach (['getJson', 'postJson', 'deleteJson'] as $metode) {
                $this->permintaanBaru();
                $this->withHeaders($this->bearerInternal($user))
                    ->{$metode}("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
                    ->assertForbidden();
            }
        }

        // Token aplikasi pelanggan juga tidak masuk.
        $this->permintaanBaru();
        $this->withHeaders($this->bearer($this->anggota()))
            ->postJson("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
            ->assertForbidden();

        $this->assertSame(0, KodeAksesAlat::query()->count());
    }

    public function test_alat_lab_lain_dijawab_404(): void
    {
        $labLain = Organization::factory()->create();
        $alatLain = Equipment::factory()->create([
            'organization_id' => $labLain->id,
            'customer_id' => Customer::factory()->create(['organization_id' => $labLain->id])->id,
        ]);

        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($this->admin))
            ->postJson("/api/alat-pelanggan/{$alatLain->id}/kode-akses")
            ->assertNotFound();
    }

    public function test_aksi_panel_buat_dan_cabut_memakai_jalur_yang_sama(): void
    {
        Livewire::actingAs($this->admin)
            ->test(EditEquipment::class, ['record' => $this->alat->getKey()])
            ->assertActionVisible('buatKodeAkses')
            ->assertActionHidden('cabutKodeAkses')
            ->callAction('buatKodeAkses')
            ->assertNotified();

        $this->assertSame(1, KodeAksesAlat::query()->whereNull('dicabut_pada')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => PenerbitKodeAkses::AKSI_DIBUAT, 'changed_by' => $this->admin->id]);

        Livewire::actingAs($this->admin)
            ->test(EditEquipment::class, ['record' => $this->alat->getKey()])
            ->assertActionVisible('cabutKodeAkses')
            ->callAction('cabutKodeAkses');

        $this->assertSame(0, KodeAksesAlat::query()->whereNull('dicabut_pada')->count());
    }

    public function test_aksi_panel_tersembunyi_untuk_super_admin(): void
    {
        // Halaman ubah alat sudah 403 untuk super admin (panel baca saja); aksinya
        // juga dipagari `HakTulisPanel` kalau suatu hari halaman itu dibuka.
        $this->actingAs($this->adminLab(User::ROLE_SUPER_ADMIN))
            ->get(EditEquipment::getUrl(['record' => $this->alat->getKey()]))
            ->assertForbidden();
    }

    // --- Lacak (perlu login, keputusan pemilik 5 Des 2026) ---------------------

    public function test_lacak_lewat_kode_nomor_seri_dan_nomor_order_dengan_bentuk_daftar_alat(): void
    {
        $kode = $this->buatKode();
        $order = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/2026/12/0099',
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'equipment_id' => $this->alat->id]);
        CalibrationSession::factory()->create([
            'organization_id' => $this->alat->organization_id,
            'equipment_id' => $this->alat->id,
            'nomor_order' => 'PO-PELANGGAN-77',
        ]);

        // Kode dinormalisasi (huruf kecil, tanpa minus, spasi) seperti dulu.
        $kodeAcak = strtolower(str_replace('-', ' ', $kode));

        foreach ([$kode, $kodeAcak, 'SN-LACAK-001', 'sn lacak 001', 'ORD/2026/12/0099', 'PO-PELANGGAN-77'] as $q) {
            $this->assertSame([$this->alat->id], $this->idDitemukan($q), "q={$q}");
        }

        // Bentuk = `GET /alat` (kunci data & meta sama persis).
        $this->permintaanBaru();
        $daftar = $this->withHeaders($this->bearer($this->anggota))
            ->getJson('/api/pelanggan/v1/alat?q=SN-LACAK-001')->assertOk()->json();
        $lacak = $this->lacak('SN-LACAK-001')->assertOk()->json();
        $this->assertSame(array_keys($daftar['data'][0]), array_keys($lacak['data'][0]));
        $this->assertSame(array_keys($daftar['meta']), array_keys($lacak['meta']));
        $this->assertSame($daftar['data'][0], $lacak['data'][0]);
    }

    public function test_tidak_ada_hasil_200_dengan_daftar_kosong(): void
    {
        $this->lacak('TIDAK-ADA-123')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);

        // Kata yang hanya tanda baca tidak menjadi "semua alat".
        $this->lacak('%')->assertOk()->assertJsonPath('data', []);
    }

    public function test_q_wajib(): void
    {
        $this->permintaanBaru();
        $this->withHeaders($this->bearer($this->anggota))
            ->getJson(self::LACAK)
            ->assertStatus(422)
            ->assertJsonValidationErrors('q');
    }

    public function test_kode_dicabut_dan_order_dibatalkan_tidak_menemukan(): void
    {
        $kode = $this->buatKode();
        app(PenerbitKodeAkses::class)->cabut($this->alat, $this->admin);

        $batal = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/BATAL/1',
            'status' => Order::STATUS_DIBATALKAN,
        ]);
        OrderItem::factory()->create(['order_id' => $batal->id, 'equipment_id' => $this->alat->id]);

        $this->assertSame([], $this->idDitemukan($kode));
        $this->assertSame([], $this->idDitemukan('ORD/BATAL/1'));
    }

    /** Akun yang belum terhubung/aktif tidak pernah sampai ke data (ISO/IEC 17025 4.2). */
    public function test_tanpa_login_pending_dan_tanpa_perusahaan_ditolak(): void
    {
        $this->permintaanBaru();
        $this->getJson(self::LACAK.'?q=SN-LACAK-001')->assertUnauthorized();

        $pending = $this->pelanggan(User::STATUS_PENDING);
        $this->lacak('SN-LACAK-001', $pending)->assertForbidden();

        $tanpaPerusahaan = $this->pelanggan();
        $this->lacak('SN-LACAK-001', $tanpaPerusahaan)->assertNotFound();

        // Token aplikasi lab tidak masuk ke rute pelanggan.
        $this->permintaanBaru();
        $this->withHeaders($this->bearerInternal($this->admin))
            ->getJson(self::LACAK.'?q=SN-LACAK-001')
            ->assertForbidden();
    }

    public function test_lacak_publik_lama_dijawab_404(): void
    {
        $kode = $this->buatKode();

        $this->permintaanBaru();
        $this->postJson(self::LACAK, ['kode' => $kode])->assertNotFound();
        $this->postJson(self::LACAK, ['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'X'])->assertNotFound();
        $this->getJson('/api/pelanggan/v1/lacak/sertifikat/1/unduh?alat=1')->assertNotFound();
    }

    public function test_throttle_per_pengguna(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->lacak('SN-LACAK-001')->assertOk();
        }

        $this->lacak('SN-LACAK-001')->assertStatus(429)->assertJsonPath('kode', 'terlalu_sering');

        // Pengguna lain tidak ikut terkunci.
        $lain = $this->anggota();
        $this->lacak('SN-LACAK-001', $lain)->assertOk();
    }
}
