<?php

namespace Tests\Feature;

use App\Models\CalibrationSession;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\Standard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * "Tahan sampai dicek" di server: kirim final ditolak 422 `sel_foto_belum_dicek`
 * selama `cek_bacaan.perlu_cek` (dikirim HP) masih berisi sel hasil foto.
 */
class GerbangSelFotoTest extends TestCase
{
    use RefreshDatabase;

    private User $teknisi;

    private Equipment $alat;

    private Standard $standar;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Organization::factory()->create();

        $this->teknisi = User::factory()->create();
        // Shard-order safe: another test in the same shard may leave a 'panjang' category behind.
        $kategori = EquipmentCategory::query()->where('kode', 'panjang')->first()
            ?? EquipmentCategory::factory()->create(['kode' => 'panjang', 'nama' => 'Panjang']);
        $this->alat = Equipment::factory()->create([
            'nama_alat' => 'Mistar Baja Mitutoyo',
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => $kategori->id,
            'satuan' => 'mm',
            'resolusi' => 0.01,
            'toleransi' => 0.05,
        ]);
        $this->standar = Standard::factory()->create();
    }

    /** @param array<string, mixed> $ubah */
    private function payload(array $ubah = []): array
    {
        return [
            'equipment_id' => $this->alat->id,
            'standard_id' => $this->standar->id,
            'input_method' => 'ocr',
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'suhu_ruang' => 23.5,
            'kelembaban' => 55.0,
            'measurements' => [
                ['titik_ukur' => 50.0, 'satuan' => 'mm', 'pembacaan' => [50.02, 50.01, 50.03]],
            ],
            ...$ubah,
        ];
    }

    private function kirim(array $ubah): TestResponse
    {
        return $this->actingAs($this->teknisi)->postJson('/api/calibrations', $this->payload($ubah));
    }

    public function test_semua_sel_foto_sudah_dicek_lolos(): void
    {
        $this->kirim(['cek_bacaan' => [
            'perlu_cek' => [],
            'sudah_dicek' => ['tabel|50.0|akhir|pembacaan|0', 'isian|pemilik_nama'],
        ]])->assertCreated()->assertJsonPath('data.status', 'menunggu_approval');
    }

    public function test_satu_sel_belum_dicek_ditolak_dengan_daftar_sel(): void
    {
        $r = $this->kirim(['cek_bacaan' => [
            'perlu_cek' => ['tabel|50.0|akhir|pembacaan|1', 'isian|pemilik_nama'],
            'sudah_dicek' => ['tabel|50.0|akhir|pembacaan|0'],
        ]]);

        $r->assertStatus(422)
            ->assertJsonPath('kode', 'sel_foto_belum_dicek')
            ->assertJsonPath('jumlah', 2)
            ->assertJsonPath('sel.0.kunci', 'tabel|50.0|akhir|pembacaan|1')
            ->assertJsonPath('sel.0.jenis', 'tabel')
            ->assertJsonPath('sel.0.tanpa_titik', false)
            ->assertJsonPath('sel.1.kunci', 'isian|pemilik_nama');

        $this->assertSame(0, CalibrationSession::count(), 'Kiriman yang ditahan tidak boleh menyimpan apa pun.');
    }

    public function test_draf_dengan_sel_belum_dicek_tetap_boleh_disimpan(): void
    {
        $this->kirim([
            'status' => 'draft',
            'cek_bacaan' => ['perlu_cek' => ['tabel|50.0|akhir|pembacaan|1'], 'sudah_dicek' => []],
        ])->assertCreated()->assertJsonPath('data.status', 'draft');
    }

    public function test_tanpa_metadata_foto_atau_bentuk_tak_dikenal_lolos(): void
    {
        // Isian tangan / APK lama: kunci tidak ada.
        $this->kirim(['input_method' => 'manual'])->assertCreated();

        // Bentuk tak dikenal tidak boleh memblokir.
        foreach ([
            'teks',
            ['perlu_cek' => 'tabel|50.0|x|y|0'],
            ['perlu_cek' => [['kunci' => 'x'], null, '']],
            ['sudah_dicek' => ['a']],
            [],
        ] as $bentuk) {
            $this->kirim(['cek_bacaan' => $bentuk])->assertCreated();
        }
    }

    public function test_konfirmasi_massal_semua_benar_diterima_dan_sel_ragu_tetap_menahan(): void
    {
        $massal = ['tabel|50.0|akhir|pembacaan|0', 'tabel|50.0|akhir|pembacaan|1'];

        // HP menekan "Semua benar": sel yakin pindah ke sudah_dicek (+ jejak
        // sudah_dicek_massal); tidak ada yang tersisa di perlu_cek -> lolos.
        $this->kirim(['cek_bacaan' => [
            'perlu_cek' => [],
            'sudah_dicek' => [...$massal, 'tabel|50.0|akhir|pembacaan|2'],
            'sudah_dicek_massal' => $massal,
        ]])->assertCreated();

        // Sel ragu belum dicek tetap menahan walau sel lain dikonfirmasi massal.
        $this->kirim(['cek_bacaan' => [
            'perlu_cek' => ['tabel|50.0|akhir|pembacaan|2'],
            'sudah_dicek' => $massal,
            'sudah_dicek_massal' => $massal,
        ]])->assertStatus(422)
            ->assertJsonPath('kode', 'sel_foto_belum_dicek')
            ->assertJsonPath('jumlah', 1)
            ->assertJsonPath('sel.0.kunci', 'tabel|50.0|akhir|pembacaan|2');

        // `sudah_dicek_massal` hanya jejak: tidak pernah membuka gerbang sendiri.
        $this->kirim(['cek_bacaan' => [
            'perlu_cek' => ['tabel|50.0|akhir|pembacaan|0'],
            'sudah_dicek' => [],
            'sudah_dicek_massal' => ['tabel|50.0|akhir|pembacaan|0'],
        ]])->assertStatus(422)->assertJsonPath('kode', 'sel_foto_belum_dicek');
    }

    public function test_sel_yatim_tanpa_titik_peta_tetap_menahan_dan_ditandai(): void
    {
        $this->kirim(['cek_bacaan' => [
            'perlu_cek' => ['tabel|99.0|akhir|pembacaan|0'],
            'sudah_dicek' => [],
        ]])->assertStatus(422)
            ->assertJsonPath('kode', 'sel_foto_belum_dicek')
            ->assertJsonPath('sel.0.kunci', 'tabel|99.0|akhir|pembacaan|0')
            ->assertJsonPath('sel.0.tanpa_titik', true);
    }

    public function test_pembaruan_draf_jadi_kiriman_final_juga_ditahan(): void
    {
        $id = $this->kirim(['status' => 'draft'])->assertCreated()->json('data.id');

        $this->actingAs($this->teknisi)
            ->putJson("/api/calibrations/$id", $this->payload([
                'cek_bacaan' => ['perlu_cek' => ['tabel|50.0|akhir|pembacaan|2'], 'sudah_dicek' => []],
            ]))
            ->assertStatus(422)
            ->assertJsonPath('kode', 'sel_foto_belum_dicek');

        $this->assertSame('draft', CalibrationSession::findOrFail($id)->status);

        $this->actingAs($this->teknisi)
            ->putJson("/api/calibrations/$id", $this->payload([
                'cek_bacaan' => ['perlu_cek' => [], 'sudah_dicek' => ['tabel|50.0|akhir|pembacaan|2']],
            ]))
            ->assertOk();
    }

    public function test_jalur_autoklaf_juga_ditahan_dan_lolos_bila_semua_dicek(): void
    {
        $alat = Equipment::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => EquipmentCategory::factory()->create(['kode' => 'autoklaf-uji', 'nama' => 'Autoklaf Uji'])->id,
            'nama_alat' => 'Autoclave',
            'nama_alat_kemampuan' => 'Autoklaf',
        ]);

        $badan = [
            'equipment_id' => $alat->id,
            'tanggal_kalibrasi' => now()->subDay()->toDateString(),
            'suhu_awal' => 24.4,
            'suhu_akhir' => 24.5,
            'kelembaban_awal' => 55,
            'kelembaban_akhir' => 56,
            'set_point' => 121.0,
            'suhu' => [
                'disk' => [
                    [121.27, 121.26, 121.26, 121.26, 121.28],
                    [121.30, 121.26, 121.26, 121.25, 121.25],
                    [121.26, 121.26, 121.28, 121.35, 121.28],
                ],
                'indikator' => [121, 121, 121, 121, 121],
                'suhu_ruang' => [25, 25, 25, 25, 25],
            ],
            'tekanan' => [
                'uut_setting' => 0.112,
                'satuan' => 'MPa',
                'display' => 'Digital',
                'pembacaan_standar' => [1.233, 1.231, 1.225, 1.224, 1.242],
            ],
        ];

        $this->actingAs($this->teknisi)
            ->postJson('/api/calibrations/autoclave', $badan + [
                'cek_bacaan' => ['perlu_cek' => ['matriks|suhu.disk.0'], 'sudah_dicek' => []],
            ])
            ->assertStatus(422)
            ->assertJsonPath('kode', 'sel_foto_belum_dicek')
            ->assertJsonPath('sel.0.jenis', 'matriks');

        $this->actingAs($this->teknisi)
            ->postJson('/api/calibrations/autoclave', $badan + [
                'cek_bacaan' => ['perlu_cek' => [], 'sudah_dicek' => ['matriks|suhu.disk.0']],
            ])
            ->assertCreated();
    }
}
