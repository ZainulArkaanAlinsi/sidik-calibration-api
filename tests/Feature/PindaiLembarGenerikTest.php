<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\RawMeasurement;
use App\Models\Standard;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pemetaan semantik BERBASIS DAFTAR FIELD (keputusan pemilik 15 Des 2026): model memetakan tiap nilai tertulis ke id
 * field menurut MAKNA, bukan menurut geometri tabel. Gemini selalu di-fake (`Http::fake`); ini membuktikan pipa
 * server, BUKAN akurasi baca tulisan tangan.
 *
 * Yang dijaga: (a) semua profil + jenis workbook sintetis: tiap field bertulisan terisi, tanpa `ragu` untuk nilai
 * jelas; (b) Anak Timbangan selang-seling ABBA; (c) "25,50" tetap "25,50" pindai -> simpan -> GET;
 * (d) kontrak lama utuh; (e) foto APA PUN tidak membuat 5xx / exception.
 */
class PindaiLembarGenerikTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pindai-lembar';

    private User $teknisi;

    private int $nomorFoto = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.api_key' => 'kunci-uji',
            'services.gemini.pindai_model' => 'gemini-3.5-flash-lite',
            'services.gemini.pindai_model_standar' => 'gemini-3.8-flash',
            'services.gemini.pindai_eskalasi' => true,
            'services.gemini.pindai_langsung_standar' => [],
            'services.gemini.pindai_eskalasi_min_terpetakan' => 0.8,
            'services.gemini.pindai_eskalasi_maks_ragu' => 0.2,
            'services.gemini.kuota_harian' => 100000,
            'services.gemini.kuota_bulanan' => 100000,
            'services.gemini.baca_ganda' => false,
            'services.gemini.pindai_semantik' => true,
            'services.gemini.pindai_baca_ulang' => true,
            'services.gemini.maks_paralel' => 3,
        ]);
        Cache::flush();
        $org = Organization::factory()->create();
        $this->teknisi = User::factory()->create(['role' => User::ROLE_TEKNISI, 'organization_id' => $org->id]);
    }

    /** @return array<string, array{0: string}> */
    public static function kodeProfil(): array
    {
        $hasil = [];
        foreach ((new CalibrationProfileRegistry)->semua() as $profil) {
            $hasil[$profil->kode()] = [$profil->kode()];
        }

        return $hasil;
    }

    private function balasan(array $isi): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($isi)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]];
    }

    private function kirim(array $payload = []): TestResponse
    {
        return $this->actingAs($this->teknisi->fresh())->post(self::URL, array_merge([
            'foto' => UploadedFile::fake()->image('lembar.jpg', 800 + ++$this->nomorFoto, 1100),
        ], $payload), ['Accept' => 'application/json']);
    }

    private function fakeGemini(array|string|null $semantik, ?array $lama = null, int $statusSemantik = 200): void
    {
        $lama ??= ['a' => '', 't' => '', 'i' => [], 'tb' => []];
        Http::fake(function (PermintaanHttp $r) use ($semantik, $lama, $statusSemantik) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                if (is_string($semantik)) {
                    return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $semantik]]], 'finishReason' => 'STOP']]]);
                }

                return $semantik === null ? Http::response('', $statusSemantik) : Http::response($this->balasan($semantik));
            }
            if (str_contains($sistem, 'small crop')) {
                return Http::response($this->balasan(['r' => []]));
            }

            return Http::response($this->balasan($lama));
        });
    }

    /** Jawaban model palsu: SETIAP id slot + tiap field bertulisan, teks berekor nol ("12,50"). */
    private function jawabanPenuh(array $skema): array
    {
        $f = [];
        $no = 0;
        foreach ($skema['field'] as $fd) {
            $raw = match ($fd['tipe']) {
                'angka' => '1'.(++$no).',50',
                // Field pilihan hanya menerima salah satu opsi yang tercetak persis.
                'pilihan' => $fd['opsi'][0]['label'],
                default => 'Teks '.(++$no),
            };
            $f[] = ['k' => $fd['key'], 'raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [10, 10, 40, 90]];
        }
        foreach (PembacaSemantik::rencanaSlot($skema) as $s) {
            $f[] = ['k' => $s['id'], 'raw' => (10 + (++$no % 80)).',50', 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [100, 100, 130, 180]];
        }

        return ['bk' => false, 'a' => '', 't' => '', 'f' => $f, 'tb' => []];
    }

    // ---- (a) sapuan semua profil

    #[DataProvider('kodeProfil')]
    public function test_setiap_profil_semua_field_bertulisan_terisi_tanpa_ragu(string $kode): void
    {
        $profil = app(CalibrationProfileRegistry::class)->untukKode($kode);
        $skema = app(SkemaLembarPindai::class)->dariProfil($profil);
        $this->assertNotNull($skema, $kode);
        $slot = PembacaSemantik::rencanaSlot($skema);
        $jawaban = $this->jawabanPenuh($skema);

        $semantik = PembacaSemantik::olah($jawaban, $skema, $profil);

        $this->assertSame([], $semantik['tak_terpetakan'], $kode);
        $this->assertCount(count($skema['field']), $semantik['bidang'], $kode);
        $jumlahSel = array_sum(array_map(fn (array $t): int => count($t['sel']), $semantik['tabel']));
        $this->assertSame(count($slot), $jumlahSel, "{$kode}: setiap slot bertulisan harus terisi");
        foreach ($semantik['bidang'] as $k => $b) {
            $this->assertFalse($b['ragu'], "{$kode}/{$k}: nilai jelas tidak boleh ragu: ".json_encode($b['alasan']));
            $this->assertSame($b['raw_text'], $b['teks_mentah']);
        }
        foreach ($semantik['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                // Kolom nominal (nominal tercetak per baris) SELALU ragu dengan satu-satunya alasan `nominal_dari_kertas` (konfirmasi teknisi); lainnya tidak.
                if ($s['kolom'] === 'nominal') {
                    $this->assertTrue($s['ragu']);
                    $this->assertSame(['nominal_dari_kertas'], $s['alasan'], "{$kode}/{$t['key']}");
                } else {
                    $this->assertFalse($s['ragu'], "{$kode}/{$t['key']}: nilai jelas tidak boleh ragu: ".json_encode($s['alasan']));
                }
                $this->assertStringEndsWith(',50', $s['teks_mentah']);
                $this->assertNotNull($s['nilai']);
            }
        }
    }

    public function test_jenis_workbook_sintetis_lewat_daftar_field_tanpa_profil(): void
    {
        $daftar = [
            ['kunci' => 'wb_nama', 'label' => 'Nama alat', 'tipe' => 'teks'],
            ['kunci' => 'wb_s1_t60', 'label' => 'Standar 1', 'satuan' => 'g', 'tipe' => 'angka', 'titik' => '60', 'peran' => 'standar', 'pengulangan' => '1'],
            ['kunci' => 'wb_t1_t60', 'label' => 'UUT 1', 'satuan' => 'g', 'tipe' => 'angka', 'titik' => '60', 'peran' => 'uut', 'pengulangan' => '1'],
            ['kunci' => 'wb_t2_t60', 'label' => 'UUT 2', 'satuan' => 'g', 'tipe' => 'angka', 'titik' => '60', 'peran' => 'uut', 'pengulangan' => '2'],
        ];
        $this->fakeGemini(['bk' => false, 'a' => '', 't' => '', 'tb' => [], 'f' => [
            ['k' => 'wb_nama', 'raw' => 'Neraca X', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [10, 10, 40, 90]],
            ['k' => 'wb_s1_t60', 'raw' => '60,0001', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [100, 100, 130, 180]],
            ['k' => 'wb_t2_t60', 'raw' => '60,0020', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [100, 200, 130, 280]],
            ['k' => 'tidak_ada', 'raw' => '1', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [1, 1, 2, 2]],
        ]]);

        $res = $this->kirim(['daftar_field' => json_encode($daftar)])->assertOk();

        $sem = $res->json('data.semantik');
        $this->assertSame('Neraca X', $sem['bidang']['wb_nama']['raw_text']);
        $this->assertSame('60,0001', $sem['bidang']['wb_s1_t60']['teks_mentah']);
        $this->assertSame('60,0020', $sem['bidang']['wb_t2_t60']['teks_mentah']);
        $this->assertArrayNotHasKey('wb_t1_t60', $sem['bidang'], 'field tanpa tulisan tidak dikarang');
        foreach ($sem['bidang'] as $b) {
            $this->assertFalse($b['ragu']);
        }
        $this->assertSame('tidak_ada', $sem['tak_terpetakan'][0]['teks']);
    }

    public function test_daftar_field_boleh_array_form_dan_butir_rusak_dibuang(): void
    {
        $this->fakeGemini(['bk' => false, 'a' => '', 't' => '', 'tb' => [], 'f' => []]);
        $res = $this->kirim(['daftar_field' => [['kunci' => 'a1', 'label' => 'A'], 'rusak', ['label' => 'tanpa kunci'], ['kunci' => 'a1']]])->assertOk();
        $this->assertSame([], $res->json('data.semantik.bidang'));
    }

    // ---- (b) Anak Timbangan, ABBA selang-seling

    public function test_anak_timbangan_abba_semua_slot_terisi_tanpa_ragu(): void
    {
        $profil = app(CalibrationProfileRegistry::class)->untukKode('anak_timbangan');
        $skema = app(SkemaLembarPindai::class)->dariProfil($profil);
        $this->assertNotNull($skema);
        $slot = PembacaSemantik::rencanaSlot($skema);
        $this->assertGreaterThan(20, count($slot), 'skema Anak Timbangan harus punya banyak slot');

        // Model memetakan menurut makna: urutan jawaban mengikuti kertas ABBA (S1,T1,T2,S2), bukan urutan skema.
        $jawaban = $this->jawabanPenuh($skema);
        $abba = [];
        foreach (array_chunk($jawaban['f'], 4) as $i => $blok) {
            $abba = [...$abba, ...($i % 2 === 0 ? $blok : array_reverse($blok))];
        }
        $jawaban['f'] = $abba;
        $this->fakeGemini($jawaban);

        $res = $this->kirim(['kode_profil' => 'anak_timbangan'])->assertOk();

        $sem = $res->json('data.semantik');
        $jumlah = array_sum(array_map(fn (array $t): int => count($t['sel']), $sem['tabel']));
        $this->assertSame(count($slot), $jumlah);
        $this->assertCount(count($skema['field']), $sem['bidang']);
        $ragu = 0;
        foreach ($sem['tabel'] as $t) {
            foreach ($t['sel'] as $s) {
                $ragu += $s['ragu'] ? 1 : 0;
            }
        }
        $this->assertSame(0, $ragu);
    }

    // ---- (c) teks asli ujung ke ujung

    public function test_dua_puluh_lima_koma_lima_puluh_tetap_utuh_di_jawaban_pindai(): void
    {
        $this->fakeGemini(['bk' => false, 'a' => '', 't' => '', 'tb' => [], 'f' => [
            ['k' => 'f1', 'raw' => '25,50', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [1, 1, 20, 20]],
        ]]);
        $res = $this->kirim(['daftar_field' => [['kunci' => 'f1', 'label' => 'Suhu', 'tipe' => 'angka']]])->assertOk();

        $b = $res->json('data.semantik.bidang.f1');
        $this->assertSame('25,50', $b['raw_text']);
        $this->assertSame('25,50', $b['teks_mentah']);
        $this->assertEqualsWithDelta(25.5, $b['nilai'], 1e-12);
        $this->assertFalse($b['ragu']);
    }

    public function test_nilai_terbaca_tanpa_kotak_tetap_dipakai_dan_tidak_ragu(): void
    {
        $this->fakeGemini(['bk' => false, 'a' => '', 't' => '', 'tb' => [], 'f' => [
            ['k' => 'f1', 'raw' => '7,00', 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => []],
        ]]);
        $b = $this->kirim(['daftar_field' => [['kunci' => 'f1', 'label' => 'pH', 'tipe' => 'angka']]])->assertOk()->json('data.semantik.bidang.f1');

        $this->assertSame('7,00', $b['raw_text']);
        $this->assertFalse($b['ragu']);
    }

    public function test_ragu_hanya_untuk_keterbacaan(): void
    {
        $this->fakeGemini(['bk' => false, 'a' => '', 't' => '', 'tb' => [], 'f' => [
            ['k' => 'f1', 'raw' => '7,00', 'st' => 'terbaca', 'cf' => 0.2, 'cr' => false, 'bb' => [1, 1, 5, 5]],
            ['k' => 'f2', 'raw' => '', 'st' => 'tak_terbaca', 'cf' => 0.3, 'cr' => false, 'bb' => [1, 1, 5, 5]],
            ['k' => 'f3', 'raw' => '8,10', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => true, 'bb' => [1, 1, 5, 5]],
            ['k' => 'f4', 'raw' => '123,456789', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [1, 1, 5, 5]],
        ]]);
        $daftar = array_map(fn (string $k): array => ['kunci' => $k, 'label' => $k, 'tipe' => 'angka'], ['f1', 'f2', 'f3', 'f4']);
        $b = $this->kirim(['daftar_field' => $daftar])->assertOk()->json('data.semantik.bidang');

        $this->assertTrue($b['f1']['ragu']);
        $this->assertTrue($b['f2']['ragu']);
        $this->assertTrue($b['f3']['ragu']);
        $this->assertFalse($b['f4']['ragu'], 'jumlah desimal bukan alasan ragu');
    }

    public function test_pembacaan_teks_dikembalikan_di_get_sesi_dengan_nol_di_belakang(): void
    {
        // Jalur simpan sesungguhnya: `ocr[].raw_text` -> raw_measurements.ocr_raw_text -> GET sesi `pembacaan_teks`.
        $kategori = EquipmentCategory::factory()->create(['kode' => 'panjang']);
        $alat = Equipment::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => $kategori->id,
            'satuan' => 'mm', 'resolusi' => 0.01, 'toleransi' => 0.05,
        ]);
        $standar = Standard::factory()->create();

        $id = $this->actingAs($this->teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => $standar->id,
            'input_method' => 'ocr',
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [[
                'titik_ukur' => 50.0,
                'satuan' => 'mm',
                'pembacaan' => [50.5, 50.02],
                'ocr' => [['confidence' => 0.97, 'raw_text' => '50,50'], ['confidence' => 0.9, 'raw_text' => '5O.O2']],
            ]],
        ])->assertCreated()->json('data.id');

        $baris = $this->actingAs($this->teknisi)->getJson('/api/calibrations/'.$id)->assertOk()->json('data.pembacaan_mentah');
        $this->assertNotNull($baris, 'respons GET sesi memuat pembacaan_mentah');
        $teks = array_column(array_values(array_filter($baris, fn (array $b): bool => ($b['tahap'] ?? 'sesudah_adjustment') === 'sesudah_adjustment')), 'pembacaan_teks');
        $this->assertContains('50,50', $teks, 'teks asli dengan nol di belakang tetap utuh');
        $this->assertNotContains('5O.O2', $teks, 'tebakan mesin yang dikoreksi bukan teks pembacaan');
    }

    /** @param  array<string, mixed>  $titik */
    private function simpanTitik(array $titik, string $metode = 'manual'): int
    {
        $kategori = EquipmentCategory::query()->where('kode', 'panjang')->first() ?? EquipmentCategory::factory()->create(['kode' => 'panjang']);
        $alat = Equipment::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'equipment_category_id' => $kategori->id,
            'satuan' => 'mm', 'resolusi' => 0.01, 'toleransi' => 0.05,
        ]);

        return $this->actingAs($this->teknisi)->postJson('/api/calibrations', [
            'equipment_id' => $alat->id,
            'standard_id' => Standard::factory()->create()->id,
            'input_method' => $metode,
            'tanggal_kalibrasi' => now()->subDay()->toIso8601ZuluString(),
            'measurements' => [['titik_ukur' => 50.0, 'satuan' => 'mm'] + $titik],
        ])->assertCreated()->json('data.id');
    }

    private function pembacaanMentah(int $id): array
    {
        return $this->actingAs($this->teknisi)->getJson('/api/calibrations/'.$id)->assertOk()->json('data.pembacaan_mentah');
    }

    public function test_ketikan_manual_nol_di_belakang_koma_tersimpan_dan_kembali_di_get(): void
    {
        $id = $this->simpanTitik(['pembacaan' => [25.5, 50.02, 7.0], 'pembacaan_teks' => ['25,50', '50.02', '7,00']]);

        $baris = $this->pembacaanMentah($id);
        $teks = array_column(array_filter($baris, fn (array $b): bool => $b['tahap'] === 'sesudah_adjustment'), 'pembacaan_teks');
        sort($teks);
        $this->assertSame(['25,50', '50.02', '7,00'], $teks);
        $row = RawMeasurement::where('calibration_session_id', $id)->where('pembacaan_ke', 1)->first();
        $this->assertSame('25,50', $row->pembacaan_teks);
        $this->assertEqualsWithDelta(25.5, $row->pembacaan, 1e-12, 'hitungan tetap memakai angka');
        $this->assertNull($row->ocr_raw_text, 'ketikan manual tidak mengisi tebakan mesin');
    }

    public function test_teks_tak_sama_dengan_angka_diabaikan_tanpa_menolak_request(): void
    {
        $id = $this->simpanTitik(['pembacaan' => [25.5, 30.0, 8.0], 'pembacaan_teks' => ['25,6', 'abc', ['x']]]);

        foreach ($this->pembacaanMentah($id) as $b) {
            $this->assertNull($b['pembacaan_teks']);
        }
        // Bentuk bukan daftar juga tidak menolak.
        $this->simpanTitik(['pembacaan' => [1.5], 'pembacaan_teks' => 'bukan daftar']);
    }

    public function test_teks_dikonfirmasi_tidak_menimpa_tebakan_mesin(): void
    {
        $id = $this->simpanTitik([
            'pembacaan' => [50.02],
            'pembacaan_teks' => ['50,020'],
            'ocr' => [['confidence' => 0.9, 'raw_text' => '5O.O2']],
        ], 'ocr');

        $row = RawMeasurement::where('calibration_session_id', $id)->firstOrFail();
        $this->assertSame('5O.O2', $row->ocr_raw_text);
        $this->assertSame('50,020', $row->pembacaan_teks);
        $this->assertSame('50,020', $this->pembacaanMentah($id)[0]['pembacaan_teks']);
    }

    // ---- (d) kontrak lama

    public function test_tanpa_daftar_field_dan_profil_kontrak_lama_persis(): void
    {
        $this->fakeGemini(null, ['a' => 'pH Meter', 't' => 'LK', 'i' => [['No. Seri', 'SN-1']], 'tb' => [['j' => 'P', 'k' => ['T'], 'b' => [['4,00']]]]]);
        $res = $this->kirim()->assertOk();

        $this->assertSame('pH Meter', $res->json('data.nama_alat'));
        $this->assertNull($res->json('data.semantik'));
        $this->assertNull($res->json('data.bukan_lembar'));
        $this->assertNull($res->json('data.alasan_kosong'));
    }

    // ---- (e) foto apa pun: nol 5xx

    public function test_foto_bukan_lembar_200_sel_kosong_dengan_penanda(): void
    {
        $this->fakeGemini(
            ['bk' => true, 'a' => '', 't' => '', 'f' => [], 'tb' => []],
            ['bk' => true, 'a' => 'kucing', 't' => '', 'i' => [['x', 'y']], 'tb' => [['j' => 'karangan', 'k' => ['a'], 'b' => [['1,0']]]]],
        );
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertTrue($res->json('data.bukan_lembar'));
        $this->assertSame('bukan_lembar_kerja', $res->json('data.alasan_kosong'));
        $this->assertSame([], $res->json('data.tabel'));
        $this->assertSame([], $res->json('data.identitas'));
        $this->assertSame([], $res->json('data.semantik.tabel'));
        $this->assertSame([], $res->json('data.semantik.bidang'));
        $baca = collect(Http::recorded())->filter(fn ($p) => str_contains((string) ($p[0]->data()['system_instruction']['parts'][0]['text'] ?? ''), 'small crop'))->count();
        $this->assertSame(0, $baca, 'tanpa baca ulang untuk foto bukan lembar');
    }

    public function test_foto_bukan_lembar_tanpa_profil_juga_200(): void
    {
        $this->fakeGemini(null, ['bk' => true, 'a' => '', 't' => '', 'i' => [['x', 'y']], 'tb' => [['j' => 'k', 'k' => ['a'], 'b' => [['1']]]]]);
        $res = $this->kirim()->assertOk();

        $this->assertTrue($res->json('data.bukan_lembar'));
        $this->assertSame([], $res->json('data.tabel'));
    }

    public function test_lembar_jenis_lain_dari_profil_diminta_mengembalikan_deteksi_dan_pemetaan(): void
    {
        $pemetaan = ['bk' => false, 'a' => 'Anak Timbangan', 't' => '', 'tb' => [], 'f' => [
            ['k' => 'suhu_awal', 'raw' => '25,50', 'st' => 'terbaca', 'cf' => 0.9, 'cr' => false, 'bb' => [1, 1, 5, 5]],
        ]];
        $this->fakeGemini($pemetaan, ['a' => 'Anak Timbangan', 't' => '', 'i' => [], 'tb' => []]);
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertSame('anak_timbangan', $res->json('data.kode_profil_terdeteksi'));
        $this->assertTrue($res->json('data.profil_beda'));
        $this->assertSame('anak_timbangan', $res->json('data.daftar_field_terdeteksi.profil'));
        $this->assertNotEmpty($res->json('data.daftar_field_terdeteksi.tabel'));
        $this->assertSame('25,50', $res->json('data.semantik.bidang.suhu_awal.teks_mentah'));
    }

    /** @return array<string, array{0: array<string, mixed>|string|null, 1: array<string, mixed>}> */
    public static function jawabanRusak(): array
    {
        $lamaBaik = ['a' => 'pH Meter', 't' => '', 'i' => [], 'tb' => []];

        return [
            'semantik JSON rusak' => ['{"f":[{"k":', $lamaBaik],
            'semantik bukan skema' => [['hal_lain' => 1], $lamaBaik],
            'semantik tipe aneh' => [['bk' => 'ya', 'a' => 5, 't' => [], 'f' => 'x', 'tb' => 7], $lamaBaik],
            'semantik butir aneh' => [['bk' => false, 'a' => '', 't' => '', 'f' => [null, 3, 'a', ['k' => []], ['k' => '#1', 'raw' => [], 'st' => 5, 'cf' => 'x', 'bb' => 'y']], 'tb' => [null, ['k' => [], 'c' => 'x'], ['k' => 'x', 'c' => [null, ['c' => 1]]]]], $lamaBaik],
            'semantik kosong 200' => [['candidates' => []], $lamaBaik],
            'semantik 400' => [null, $lamaBaik],
            'lama rusak' => [['bk' => false, 'a' => '', 't' => '', 'f' => [], 'tb' => []], ['i' => 'x', 'tb' => 'y']],
        ];
    }

    #[DataProvider('jawabanRusak')]
    public function test_jawaban_rusak_tidak_5xx_dan_kontrak_utuh(array|string|null $semantik, array $lama): void
    {
        $this->fakeGemini($semantik, $lama);
        $res = $this->kirim(['kode_profil' => 'ph_meter']);

        $this->assertLessThan(500, $res->getStatusCode(), (string) $res->getContent());
        $res->assertOk();
        $this->assertIsArray($res->json('data.tabel'));
        $this->assertIsArray($res->json('data.identitas'));
    }

    public function test_semua_jawaban_gemini_kosong_atau_rusak_200_dengan_alasan(): void
    {
        Http::fake(fn () => Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'bukan json']]], 'finishReason' => 'STOP']]]));
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertSame('jawaban_tak_terbaca', $res->json('data.alasan_kosong'));
        $this->assertSame([], $res->json('data.tabel'));
    }

    public function test_gemini_tidak_terhubung_tetap_502_kontrak_lama(): void
    {
        Http::fake(fn () => Http::response('', 400));
        $this->kirim(['kode_profil' => 'ph_meter'])->assertStatus(502)->assertJsonPath('kode', 'pembaca_awan_gagal');
    }

    public function test_kode_profil_tak_dikenal_dan_daftar_field_ngawur_tidak_meledak(): void
    {
        $this->fakeGemini(['bk' => false, 'a' => '', 't' => '', 'f' => [], 'tb' => []]);
        foreach ([
            ['kode_profil' => 'tidak_ada_profil_ini'],
            ['kode_profil' => 'ph_meter', 'daftar_field' => '{bukan json'],
            ['daftar_field' => '[[[["x"]]]]'],
            ['daftar_field' => [['kunci' => ['a'], 'label' => ['b']]]],
            ['petunjuk_alat' => 'Workbook Aneh 9000', 'daftar_field' => [['kunci' => 'k', 'label' => 'K', 'tipe' => 'aneh']]],
        ] as $payload) {
            $res = $this->kirim($payload);
            $this->assertLessThan(500, $res->getStatusCode(), json_encode($payload).' => '.$res->getContent());
        }
    }

    /**
     * Matriks: profil diminta x jawaban model dari profil LAIN (sampel tetap). Nol 5xx, nol exception.
     */
    public function test_matriks_profil_diminta_kali_jawaban_profil_lain_tidak_5xx(): void
    {
        $sampel = ['ph_meter', 'anak_timbangan', 'timbangan', 'thermometer_glass'];
        $registry = app(CalibrationProfileRegistry::class);
        $pembangun = app(SkemaLembarPindai::class);
        foreach ($sampel as $diminta) {
            foreach ($sampel as $dijawab) {
                $profilLain = $registry->untukKode($dijawab);
                if ($profilLain === null || $registry->untukKode($diminta) === null) {
                    continue;
                }
                $skemaLain = $pembangun->dariProfil($profilLain);
                $this->assertNotNull($skemaLain, $dijawab);
                Cache::flush();
                $this->fakeGemini($this->jawabanPenuh($skemaLain) + [], ['a' => $dijawab, 't' => '', 'i' => [], 'tb' => []]);
                $res = $this->kirim(['kode_profil' => $diminta]);
                $this->assertSame(200, $res->getStatusCode(), "{$diminta} x {$dijawab}: ".$res->getContent());
            }
        }
    }

    // ---- 1-pass + hybrid (lite -> standar)

    /** @return list<string> model dari URL tiap permintaan Gemini yang terkirim, berurutan */
    private function modelTerkirim(): array
    {
        $hasil = [];
        foreach (Http::recorded() as [$r]) {
            if (preg_match('#/models/([^:/]+):generateContent#', $r->url(), $m) === 1) {
                $hasil[] = $m[1];
            }
        }

        return $hasil;
    }

    /** Fake per MODEL: lite menjawab `$lite`, standar menjawab `$standar` (array = JSON, string = teks mentah, null = HTTP 400). */
    private function fakePerModel(array|string|null $lite, array|string|null $standar): void
    {
        $jawab = fn (array|string|null $isi) => is_string($isi)
            ? Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $isi]]], 'finishReason' => 'STOP']]])
            : ($isi === null ? Http::response('', 400) : Http::response($this->balasan($isi)));
        Http::fake(function (PermintaanHttp $r) use ($lite, $standar, $jawab) {
            return str_contains($r->url(), 'gemini-3.8-flash') ? $jawab($standar) : $jawab($lite);
        });
    }

    private function jawabanDari(array $skema, int $cadaTerpetakan = 100, bool $ragu = false): array
    {
        $j = $this->jawabanPenuh($skema);
        if ($ragu) {
            foreach ($j['f'] as $i => $e) {
                $j['f'][$i]['cf'] = 0.1;
            }
        }
        // `cadaTerpetakan` < 100: sebagian entri memakai id yang tidak ada (nilai tertulis yang tak menemukan field).
        $jumlahSalah = (int) round(count($j['f']) * (100 - $cadaTerpetakan) / 100);
        for ($i = 0; $i < $jumlahSalah; $i++) {
            $j['f'][$i]['k'] = '#999999'.$i;
        }

        return $j;
    }

    private function skemaPh(): array
    {
        return app(SkemaLembarPindai::class)->dariProfil(app(CalibrationProfileRegistry::class)->untukKode('ph_meter'));
    }

    public function test_bawaan_lite_bagus_tepat_satu_panggilan_dan_badan_memuat_daftar_field(): void
    {
        $skema = $this->skemaPh();
        $this->fakePerModel($this->jawabanDari($skema), null);

        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertSame(['gemini-3.5-flash-lite'], $this->modelTerkirim());
        $res->assertJsonPath('data.model', 'gemini-3.5-flash-lite');
        $badan = collect(Http::recorded())->map(fn ($p) => $p[0]->data())->first();
        $sistem = $badan['system_instruction']['parts'][0]['text'];
        foreach ($skema['field'] as $f) {
            $this->assertStringContainsString($f['key'], $sistem);
        }
        $this->assertStringContainsString('#1 column', $sistem, 'daftar id slot tabel ada di prompt');
        $this->assertSame('minimal', $badan['generationConfig']['thinkingConfig']['thinkingLevel'], 'lite: serendah yang diizinkan');
        $this->assertNotEmpty($res->json('data.semantik.tabel'));
        $this->assertNotEmpty($res->json('data.tabel'), 'kontrak lama tersusun dari jawaban yang sama');
    }

    public function test_lite_buruk_terpetakan_rendah_eskalasi_ke_standar_dan_hasil_standar_dipakai(): void
    {
        $skema = $this->skemaPh();
        $bagus = $this->jawabanDari($skema);
        $this->fakePerModel($this->jawabanDari($skema, 50), $bagus);

        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertSame(['gemini-3.5-flash-lite', 'gemini-3.8-flash'], $this->modelTerkirim());
        $res->assertJsonPath('data.model', 'gemini-3.8-flash');
        $this->assertSame([], $res->json('data.semantik.tak_terpetakan'), 'hasil standar yang dipakai');
        $level = collect(Http::recorded())->map(fn ($p) => $p[0]->data()['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null)->all();
        $this->assertSame(['minimal', 'low'], $level, '3.8-flash menolak minimal: serendah yang sah = low');
    }

    public function test_lite_ragu_tinggi_eskalasi(): void
    {
        $skema = $this->skemaPh();
        $this->fakePerModel($this->jawabanDari($skema, 100, true), $this->jawabanDari($skema));

        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertSame(['gemini-3.5-flash-lite', 'gemini-3.8-flash'], $this->modelTerkirim());
    }

    public function test_lite_rusak_eskalasi_tanpa_5xx_dan_standar_rusak_juga_tetap_200(): void
    {
        $skema = $this->skemaPh();
        $this->fakePerModel('{"f":[{"k":', $this->jawabanDari($skema));
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->assertJsonPath('data.model', 'gemini-3.8-flash');
        $this->assertSame(['gemini-3.5-flash-lite', 'gemini-3.8-flash'], $this->modelTerkirim());

        Cache::flush();
        Http::swap(new Factory);
        $this->fakePerModel('{"f":[{"k":', 'bukan json');
        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->assertSame('jawaban_tak_terbaca', $res->json('data.alasan_kosong'));
    }

    public function test_override_jenis_langsung_ke_standar_tanpa_lite(): void
    {
        config(['services.gemini.pindai_langsung_standar' => ['ph_meter']]);
        $this->fakePerModel(null, $this->jawabanDari($this->skemaPh()));

        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk()->assertJsonPath('data.model', 'gemini-3.8-flash');

        $this->assertSame(['gemini-3.8-flash'], $this->modelTerkirim());
    }

    public function test_jenis_tereskalasi_dua_kali_berturut_turut_diingat_langsung_standar(): void
    {
        $skema = $this->skemaPh();
        $this->fakePerModel($this->jawabanDari($skema, 50), $this->jawabanDari($skema));
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->assertCount(4, $this->modelTerkirim());

        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertSame(['gemini-3.5-flash-lite', 'gemini-3.8-flash', 'gemini-3.5-flash-lite', 'gemini-3.8-flash', 'gemini-3.8-flash'], $this->modelTerkirim());
    }

    public function test_eskalasi_dihitung_ke_kuota_dan_tanpa_kuota_hasil_lite_dipertahankan(): void
    {
        $skema = $this->skemaPh();
        config(['services.gemini.kuota_harian' => 1, 'services.gemini.kuota_bulanan' => 0]);
        $this->fakePerModel($this->jawabanDari($skema, 50), $this->jawabanDari($skema));

        $res = $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        // Kuota harian 1 habis di panggilan lite: eskalasi dibatalkan, hasil lite tetap dikembalikan (bukan 5xx).
        $this->assertSame(['gemini-3.5-flash-lite'], $this->modelTerkirim());
        $res->assertJsonPath('data.model', 'gemini-3.5-flash-lite');
    }

    public function test_log_mencatat_model_eskalasi_alasan_dan_token_per_panggilan(): void
    {
        config(['logging.channels.pindai' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug']]);
        Log::forgetChannel('pindai');
        $log = Log::channel('pindai')->getLogger()->getHandlers()[0];
        $skema = $this->skemaPh();
        $this->fakePerModel($this->jawabanDari($skema, 50), $this->jawabanDari($skema));

        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $konteks = collect($log->getRecords())->where('message', 'pindai-lembar-gemini')->last()->context;
        $this->assertSame('gemini-3.8-flash', $konteks['model']);
        $this->assertSame('gemini-3.5-flash-lite', $konteks['model_awal']);
        $this->assertTrue($konteks['eskalasi']);
        $this->assertSame('terpetakan_rendah', $konteks['alasan_eskalasi']);
        $this->assertSame(2, $konteks['jumlah_panggilan']);
        $this->assertCount(2, $konteks['panggilan_rinci']);
        $this->assertSame(['model', 'token_masuk', 'token_keluar', 'sebab'], array_keys($konteks['panggilan_rinci'][0]));
        $this->assertSame(2000, $konteks['token_masuk']);
    }

    public function test_flag_lama_tiga_panggilan_tidak_menang_atas_satu_pass(): void
    {
        config(['services.gemini.baca_ganda' => true, 'services.gemini.pindai_semantik' => true, 'services.gemini.pindai_baca_ulang' => true]);
        $this->fakePerModel($this->jawabanDari($this->skemaPh()), null);

        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();

        $this->assertCount(1, $this->modelTerkirim());
    }

    public function test_thinking_env_minimal_diturunkan_ke_low_untuk_model_standar_saja(): void
    {
        config(['services.gemini.pindai_thinking' => 'minimal']);
        $skema = $this->skemaPh();
        $this->fakePerModel($this->jawabanDari($skema, 50), $this->jawabanDari($skema));
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $level = collect(Http::recorded())->map(fn ($p) => $p[0]->data()['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null)->all();
        $this->assertSame(['minimal', 'low'], $level);

        config(['services.gemini.pindai_thinking' => 'medium']);
        Cache::flush();
        Http::swap(new Factory);
        $this->fakePerModel($this->jawabanDari($skema), null);
        $this->kirim(['kode_profil' => 'ph_meter'])->assertOk();
        $this->assertSame('medium', Http::recorded()->first()[0]->data()['generationConfig']['thinkingConfig']['thinkingLevel']);
    }
}
