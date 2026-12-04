<?php

namespace Tests\Feature\Pelanggan;

use App\Filament\Resources\Equipment\Pages\EditEquipment;
use App\Http\Controllers\Pelanggan\LacakAlatController;
use App\Models\AuditLog;
use App\Models\CalibrationSession;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\KodeAksesAlat;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\User;
use App\Services\Pelanggan\PenerbitKodeAkses;
use App\Services\TahapPaket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\JalurPelanggan;
use Tests\TestCase;

/**
 * Lacak SATU alat dengan kode unik / nomor seri + nomor order (keputusan pemilik 4 Des 2026).
 * Kontrak: docs/perintah-frontend-lacak-alat.md.
 */
class LacakAlatKodeAksesTest extends TestCase
{
    use JalurPelanggan, RefreshDatabase;

    private const LACAK = '/api/pelanggan/v1/lacak';

    private const POLA_KODE = '/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{5}-[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{5}$/';

    private Customer $pt;

    private Equipment $alat;

    private User $admin;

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
    }

    private function buatKode(?User $oleh = null): string
    {
        $this->permintaanBaru();

        return $this->withHeaders($this->bearerInternal($oleh ?? $this->admin))
            ->postJson("/api/alat-pelanggan/{$this->alat->id}/kode-akses")
            ->assertCreated()
            ->json('data.kode');
    }

    private function lacak(array $body)
    {
        $this->permintaanBaru();

        return $this->postJson(self::LACAK, $body);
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
        $this->lacak(['kode' => $lama])->assertNotFound();
        $this->lacak(['kode' => $baru])->assertOk();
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
        $this->lacak(['kode' => $kode])->assertNotFound()->assertExactJson($this->jawaban404());

        // Percobaan memakai kode yang dicabut tercatat di riwayat alatnya.
        $this->assertDatabaseHas('audit_logs', [
            'action' => LacakAlatController::AKSI_LACAK_GAGAL,
            'entity_id' => $this->alat->id,
        ]);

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

    // --- Lacak publik --------------------------------------------------------

    public function test_lacak_dengan_kode_dinormalisasi_dan_bentuk_respons(): void
    {
        $kode = $this->buatKode();

        $order = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/2026/12/0042',
            'status' => Order::STATUS_DIPROSES,
        ]);
        $item = OrderItem::factory()->create(['order_id' => $order->id, 'equipment_id' => $this->alat->id]);
        CalibrationSession::factory()->create([
            'organization_id' => $this->alat->organization_id,
            'equipment_id' => $this->alat->id,
            'order_item_id' => $item->id,
            'status' => CalibrationSession::STATUS_MENUNGGU_PENGESAHAN,
        ]);
        $terbit = $this->sertifikat($this->alat, ['pdf_path' => 'sertifikat/lacak.pdf']);
        $this->sertifikat($this->alat, ['status' => Certificate::STATUS_MENUNGGU_GENERATE]);
        $alatLain = Equipment::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
        ]);
        $sertifikatLain = $this->sertifikat($alatLain);

        // huruf kecil, spasi, tanpa minus — tetap cocok.
        $masukan = strtolower(substr($kode, 0, 3).' '.str_replace('-', '', substr($kode, 3)));
        $respons = $this->lacak(['kode' => $masukan])->assertOk();

        $respons->assertExactJsonStructure(['data' => [
            'alat' => ['nama', 'merek', 'tipe', 'nomor_seri'],
            'perusahaan' => ['nama'],
            'order_terakhir' => ['nomor_order', 'tahap', 'tahap_label', 'diperbarui_pada'],
            'sertifikat' => ['*' => ['nomor', 'tanggal_kalibrasi', 'berlaku_sampai', 'status', 'url_unduh']],
        ]]);
        $respons->assertJsonPath('data.alat.nama', 'Alat Uji Lacak')
            ->assertJsonPath('data.alat.merek', 'MerekX')
            ->assertJsonPath('data.alat.tipe', 'TipeY')
            ->assertJsonPath('data.alat.nomor_seri', 'SN-LACAK-001')
            ->assertJsonPath('data.perusahaan.nama', 'PT Pemilik Alat')
            ->assertJsonPath('data.order_terakhir.nomor_order', 'ORD/2026/12/0042')
            // Pengesahan dilipat ke pemeriksaan, sama dengan /paket.
            ->assertJsonPath('data.order_terakhir.tahap', TahapPaket::MENUNGGU_PEMERIKSAAN)
            ->assertJsonPath('data.order_terakhir.tahap_label', TahapPaket::LABEL_PELANGGAN[TahapPaket::MENUNGGU_PEMERIKSAAN])
            ->assertJsonCount(1, 'data.sertifikat')
            ->assertJsonPath('data.sertifikat.0.nomor', $terbit->nomor)
            ->assertJsonPath('data.sertifikat.0.tanggal_kalibrasi', '2026-11-20')
            ->assertJsonPath('data.sertifikat.0.berlaku_sampai', '2027-11-20')
            ->assertJsonPath('data.sertifikat.0.status', Certificate::DOKUMEN_BERLAKU);

        $isi = $respons->getContent();
        $this->assertStringNotContainsString($sertifikatLain->nomor, $isi);

        // Tanpa PII / ID internal.
        foreach (['rahasia@pemilik.test', '+62811999888', 'Rahasia Sekali', $this->admin->email, '"id"', 'customer_id', 'user_id'] as $rahasia) {
            $this->assertStringNotContainsString($rahasia, $isi, "Respons lacak membocorkan `{$rahasia}`.");
        }

        $this->assertDatabaseHas('audit_logs', [
            'action' => LacakAlatController::AKSI_LACAK,
            'entity_id' => $this->alat->id,
            'changed_by' => null,
        ]);
    }

    public function test_kode_salah_dan_kode_dicabut_dijawab_404_seragam(): void
    {
        $kode = $this->buatKode();
        $salah = $this->lacak(['kode' => 'ABCDE-FGHJK'])->assertNotFound()->getContent();

        app(PenerbitKodeAkses::class)->cabut($this->alat, $this->admin);
        $dicabut = $this->lacak(['kode' => $kode])->assertNotFound()->getContent();

        $this->assertSame($salah, $dicabut);
        $this->assertSame($this->jawaban404(), json_decode($salah, true));
    }

    public function test_alat_terhapus_dijawab_404(): void
    {
        $kode = $this->buatKode();
        $this->alat->delete();

        $this->lacak(['kode' => $kode])->assertNotFound()->assertExactJson($this->jawaban404());
    }

    public function test_nomor_seri_dan_nomor_order_cocok(): void
    {
        $order = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/2026/12/0099',
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'equipment_id' => $this->alat->id]);

        $this->lacak(['nomor_seri' => ' SN-LACAK-001 ', 'nomor_order' => 'ORD/2026/12/0099'])
            ->assertOk()
            ->assertJsonPath('data.alat.nomor_seri', 'SN-LACAK-001');

        // Nomor order yang tercetak di sertifikat (sesi) juga diterima.
        CalibrationSession::factory()->create([
            'organization_id' => $this->alat->organization_id,
            'equipment_id' => $this->alat->id,
            'nomor_order' => 'PO-PELANGGAN-77',
        ]);
        $this->lacak(['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'PO-PELANGGAN-77'])->assertOk();
    }

    public function test_nomor_seri_dan_nomor_order_tidak_cocok_404(): void
    {
        $order = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/2026/12/0100',
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'equipment_id' => $this->alat->id]);

        // Order milik PT lain yang kebetulan memuat alat ini tidak dihitung.
        $ptLain = $this->perusahaan();
        $orderLain = Order::factory()->create([
            'organization_id' => $ptLain->organization_id,
            'customer_id' => $ptLain->id,
            'nomor' => 'ORD/2026/12/0101',
        ]);
        OrderItem::factory()->create(['order_id' => $orderLain->id, 'equipment_id' => $this->alat->id]);

        $this->lacak(['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'ORD/2026/12/9999'])
            ->assertNotFound()->assertExactJson($this->jawaban404());
        $this->lacak(['nomor_seri' => 'SN-SALAH', 'nomor_order' => 'ORD/2026/12/0100'])
            ->assertNotFound()->assertExactJson($this->jawaban404());
        $this->lacak(['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'ORD/2026/12/0101'])
            ->assertNotFound()->assertExactJson($this->jawaban404());
    }

    public function test_nomor_seri_saja_ditolak_422(): void
    {
        $this->lacak(['nomor_seri' => 'SN-LACAK-001'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nomor_order');
        $this->lacak([])->assertUnprocessable();
        $this->lacak(['kode' => ['array']])->assertUnprocessable();
    }

    public function test_throttle_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->lacak(['kode' => 'ABCDE-FGHJK'])->assertNotFound();
        }

        $this->lacak(['kode' => 'ABCDE-FGHJK'])
            ->assertStatus(429)
            ->assertJsonPath('kode', 'terlalu_sering');
    }

    public function test_ember_gagal_per_nomor_seri_lintas_ip_dan_reset_harian(): void
    {
        $order = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/2026/12/0200',
            'tanggal_masuk' => now()->subDays(3),
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'equipment_id' => $this->alat->id]);

        // 10 tebakan salah dari 10 IP berbeda (ember per IP tidak pernah penuh), bentuk seri beragam.
        for ($i = 0; $i < LacakAlatController::MAKS_GAGAL_PER_SERI; $i++) {
            $this->permintaanBaru();
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->postJson(self::LACAK, [
                    'nomor_seri' => $i % 2 === 0 ? 'SN-LACAK-001' : 'sn lacak 001',
                    'nomor_order' => "ORD/TEBAK/{$i}",
                ])
                ->assertNotFound();
        }

        // Ke-11, dari IP baru, pasangan BENAR: tetap 429 untuk seri ini.
        $this->permintaanBaru();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->postJson(self::LACAK, ['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'ORD/2026/12/0200'])
            ->assertStatus(429)
            ->assertJsonPath('kode', 'terlalu_sering');

        // Seri lain tidak ikut terkunci.
        $this->permintaanBaru();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.2'])
            ->postJson(self::LACAK, ['nomor_seri' => 'SN-LAIN-999', 'nomor_order' => 'ORD/2026/12/0200'])
            ->assertNotFound();

        // Hari berikutnya: ember kosong lagi.
        $this->travelTo(now()->addDay()->startOfDay()->addMinute());
        $this->permintaanBaru();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.3'])
            ->postJson(self::LACAK, ['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'ORD/2026/12/0200'])
            ->assertOk();
    }

    public function test_seri_order_hanya_order_dan_sesi_12_bulan_terakhir(): void
    {
        $lama = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/2025/10/0001',
            'tanggal_masuk' => now()->subMonths(13),
        ]);
        OrderItem::factory()->create(['order_id' => $lama->id, 'equipment_id' => $this->alat->id]);
        CalibrationSession::factory()->create([
            'organization_id' => $this->alat->organization_id,
            'equipment_id' => $this->alat->id,
            'nomor_order' => 'PO-LAMA-1',
            'tanggal_kalibrasi' => now()->subMonths(13)->toDateString(),
        ]);
        $baru = Order::factory()->create([
            'organization_id' => $this->pt->organization_id,
            'customer_id' => $this->pt->id,
            'nomor' => 'ORD/2026/11/0001',
            'tanggal_masuk' => now()->subMonths(11),
        ]);
        OrderItem::factory()->create(['order_id' => $baru->id, 'equipment_id' => $this->alat->id]);

        $this->lacak(['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'ORD/2025/10/0001'])
            ->assertNotFound()->assertExactJson($this->jawaban404());
        $this->lacak(['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'PO-LAMA-1'])
            ->assertNotFound()->assertExactJson($this->jawaban404());
        $this->lacak(['nomor_seri' => 'SN-LACAK-001', 'nomor_order' => 'ORD/2026/11/0001'])->assertOk();
    }

    /**
     * Render menambahkan IP klien di UJUNG KANAN X-Forwarded-For. Entri kiri buatan klien
     * tidak boleh memberi ember baru.
     */
    public function test_throttle_tidak_bisa_diakali_x_forwarded_for_palsu(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->permintaanBaru();
            $this->withHeaders(['X-Forwarded-For' => "1.1.1.{$i}, 203.0.113.9"])
                ->postJson(self::LACAK, ['kode' => 'ABCDE-FGHJK'])
                ->assertNotFound();
        }

        $this->permintaanBaru();
        $this->withHeaders(['X-Forwarded-For' => '8.8.8.8, 203.0.113.9'])
            ->postJson(self::LACAK, ['kode' => 'ABCDE-FGHJK'])
            ->assertStatus(429);

        // IP klien lain (entri kanan berbeda) punya ember sendiri.
        $this->permintaanBaru();
        $this->withHeaders(['X-Forwarded-For' => '203.0.113.10'])
            ->postJson(self::LACAK, ['kode' => 'ABCDE-FGHJK'])
            ->assertNotFound();
    }

    public function test_tautan_unduh_bertanda_tangan(): void
    {
        Storage::fake('arsip');
        Storage::disk('arsip')->put('sertifikat/lacak.pdf', '%PDF-1.4'.str_repeat('x', 5000)."\n%%EOF");
        $sertifikat = $this->sertifikat($this->alat, ['pdf_path' => 'sertifikat/lacak.pdf']);
        $kode = $this->buatKode();

        $url = $this->lacak(['kode' => $kode])->assertOk()->json('data.sertifikat.0.url_unduh');
        $this->assertNotNull($url);

        $this->permintaanBaru();
        $respons = $this->get($url)->assertOk();
        $this->assertStringStartsWith('%PDF', $respons->streamedContent());
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'certificates',
            'entity_id' => $sertifikat->id,
            'action' => AuditLog::ACTION_DIUNDUH_PELANGGAN,
            'changed_by' => null,
        ]);

        // Tanda tangan diubah / dibuang / parameter alat ditukar → 404 seragam.
        $this->permintaanBaru();
        $this->getJson($url.'0')->assertNotFound()->assertExactJson($this->jawaban404());
        $this->permintaanBaru();
        $this->getJson(strtok($url, '?'))->assertNotFound()->assertExactJson($this->jawaban404());
        $this->permintaanBaru();
        $this->getJson(str_replace('alat='.$this->alat->id, 'alat=999999', $url))->assertNotFound();

        // Kedaluwarsa sesudah 15 menit.
        $this->travel(LacakAlatController::MENIT_TAUTAN + 1)->minutes();
        $this->permintaanBaru();
        $this->getJson($url)->assertNotFound()->assertExactJson($this->jawaban404());
    }

    /** @return array<string, string> */
    private function jawaban404(): array
    {
        return [
            'kode' => 'tidak_ditemukan',
            'message' => 'Data alat tidak ditemukan. Periksa kembali kode atau nomor seri dan nomor order Anda.',
        ];
    }
}
