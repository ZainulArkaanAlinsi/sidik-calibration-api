<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Visual\PembacaSemantik;
use App\Services\Visual\SkemaLembarPindai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PermintaanHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Dua celah akurasi kamera (eval sintetis 17 Des 2026), Gemini selalu di-fake:
 *  1. Timbangan: tangga titik bergantung alat (`equipment_id`, additive); tanpa alat titik tidak boleh 0 semua;
 *     nominal tercetak ("Beban (g)") punya kolom sasaran.
 *  2. Jangka sorong: satu tabel cetak dengan kolom per jenis rahang harus masuk ke tabel profil (outside/inside/depth).
 */
class PindaiPakaiAlatTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pindai-lembar';

    private User $teknisi;

    private Organization $org;

    private int $nomorFoto = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.api_key' => 'kunci-uji',
            'services.gemini.pindai_model' => 'gemini-3.6-flash',
            'services.gemini.pindai_satu_pass' => false,
            'services.gemini.kuota_harian' => 150,
            'services.gemini.baca_ganda' => false,
            'services.gemini.pindai_semantik' => true,
            'services.gemini.pindai_baca_ulang' => false,
            'services.gemini.maks_paralel' => 3,
        ]);
        Cache::flush();
        $this->org = Organization::factory()->create();
        $this->teknisi = User::factory()->create(['role' => User::ROLE_TEKNISI, 'organization_id' => $this->org->id]);
    }

    private function skema(string $kode, ?Equipment $alat = null): array
    {
        return app(SkemaLembarPindai::class)->dariProfil(app(CalibrationProfileRegistry::class)->untukKode($kode), $this->org->id, $alat);
    }

    private function timbanganGram(float $rentang = 200, ?Organization $org = null): Equipment
    {
        return Equipment::factory()->create(['organization_id' => ($org ?? $this->org)->id, 'nama_alat' => 'Timbangan', 'nama_alat_kemampuan' => 'Timbangan (Elektronik, mekanik)', 'range_max' => $rentang, 'satuan' => 'g']);
    }

    // ---- 1. Timbangan

    public function test_timbangan_tanpa_alat_titik_tidak_dikarang_dan_nominal_tercetak_punya_kolom(): void
    {
        $akurasi = array_column($this->skema('timbangan')['tabel'], null, 'key')['akurasi'];

        // Dulu: sepuluh baris titik_ukur 0 (palsu, semua baris kembar). Sekarang: tanpa titik angka, hanya urutan.
        $this->assertSame(array_fill(0, 10, null), array_column($akurasi['titik'], 'titik_ukur'));
        $this->assertSame('Titik 1', $akurasi['titik'][0]['label']);
        $kolom = array_column($akurasi['kolom'], null, 'key');
        $this->assertArrayHasKey('nominal', $kolom);
        $this->assertContains('beban', $kolom['nominal']['sinonim']);
        $this->assertTrue($kolom['nominal']['sekali']);
        $this->assertArrayNotHasKey('kunci_cache', $this->skema('timbangan'));

        // Slot: nominal satu sel per baris (tanpa nomor ulang), pembacaan 4 sel per baris.
        $slot = PembacaSemantik::rencanaSlot($this->skema('timbangan'));
        $nominal = array_filter($slot, fn (array $s): bool => $s['kolom'] === 'nominal');
        $this->assertCount(10, $nominal);
        $this->assertSame([0], array_values(array_unique(array_column($nominal, 'n'))));
    }

    public function test_timbangan_dengan_alat_memakai_rentang_nyata_dan_kunci_cache_ikut_alat(): void
    {
        $skema = $this->skema('timbangan', $this->timbanganGram(200));
        $akurasi = array_column($skema['tabel'], null, 'key')['akurasi'];

        $this->assertEquals([20, 40, 60, 80, 100, 120, 140, 160, 180, 200], array_column($akurasi['titik'], 'titik_ukur'));
        $this->assertStringStartsWith('timbangan+eq:', $skema['kunci_cache']);
        // Rentang lain = bentuk lain = kunci lain; rentang sama = kunci sama.
        $this->assertNotSame($skema['kunci_cache'], $this->skema('timbangan', $this->timbanganGram(500))['kunci_cache']);
        $this->assertSame($skema['kunci_cache'], $this->skema('timbangan', $this->timbanganGram(200))['kunci_cache']);
    }

    public function test_profil_yang_bentuknya_tak_bergantung_alat_tidak_mengubah_kunci_cache(): void
    {
        $alat = Equipment::factory()->create(['organization_id' => $this->org->id]);

        $this->assertArrayNotHasKey('kunci_cache', $this->skema('ph_meter', $alat));
    }

    public function test_titik_tabel_tanpa_titik_bisa_diubah_di_semua_profil_tidak_berubah(): void
    {
        $periksa = 0;
        foreach (app(CalibrationProfileRegistry::class)->semua() as $profil) {
            $bentuk = $profil->bentukLembarKerja(false, null);
            $harap = [];
            foreach ((array) ($bentuk['bagian'] ?? []) as $bagian) {
                foreach ((array) ($bagian['tabel'] ?? []) as $t) {
                    if (is_array($t) && array_filter((array) ($t['kolom'] ?? []), fn ($k): bool => is_array($k) && is_string($k['kode'] ?? null)) !== []) {
                        $harap[] = ($t['titik_bisa_diubah'] ?? false) === true ? null : array_map(
                            fn ($b): ?float => is_array($b) && is_numeric($b['titik_ukur'] ?? null) ? (float) $b['titik_ukur'] : null,
                            array_values(array_filter((array) ($t['baris'] ?? []), 'is_array')),
                        );
                    }
                }
            }
            $skema = app(SkemaLembarPindai::class)->dariProfil($profil);
            if ($harap === [] || $skema === null) {
                continue;
            }
            $this->assertCount(count($harap), $skema['tabel'], $profil->kode());
            foreach ($harap as $i => $titik) {
                if ($titik !== null) {
                    $this->assertSame($titik, array_column($skema['tabel'][$i]['titik'], 'titik_ukur'), $profil->kode().' tabel '.$i);
                    $periksa++;
                }
            }
        }
        $this->assertGreaterThan(20, $periksa);
    }

    public function test_nominal_dari_kertas_selalu_ragu_dan_bacaan_biasa_tidak_ikut(): void
    {
        $skema = $this->skema('timbangan');
        $slot = collect(PembacaSemantik::rencanaSlot($skema));
        $id = fn (string $kolom, int $n): string => $slot->first(fn (array $s): bool => $s['tabel'] === 0 && $s['kolom'] === $kolom && $s['ri'] === 1 && $s['n'] === $n)['id'];
        $e = fn (string $k, string $raw): array => ['k' => $k, 'raw' => $raw, 'st' => 'terbaca', 'cf' => 0.99, 'cr' => false, 'bb' => [100, 100, 120, 200]];

        $hasil = PembacaSemantik::olah(['f' => [$e($id('nominal', 0), '500'), $e($id('pembacaan', 1), '500,0002')], 'tb' => [], 'a' => '', 't' => ''], $skema);

        $per = array_column($hasil['tabel'][0]['sel'], null, 'kolom');
        $this->assertTrue($per['nominal']['ragu']);
        $this->assertContains('nominal_dari_kertas', $per['nominal']['alasan']);
        $this->assertSame('500', $per['nominal']['raw_text']);
        $this->assertFalse($per['pembacaan']['ragu']);
    }

    public function test_sel_dari_judul_kolom_dicatat_dan_ragu_bila_bukan_sebutan_tepat(): void
    {
        $tb = fn (string $kolom): array => [['k' => '', 'j' => '', 'h' => [], 'c' => [$this->selTb($kolom, '10,00', '10,02')]]];
        $olah = fn (string $kolom): array => array_column(PembacaSemantik::olah(['f' => [], 'a' => '', 't' => '', 'tb' => $tb($kolom)], $this->skema('jangka_sorong'))['tabel'], 'sel', 'key')['outside'][0];

        $tepat = $olah('Rahang Luar');
        $this->assertContains('tabel_dari_judul_kolom', $tepat['catatan']);
        $this->assertFalse($tepat['ragu']);

        // "Rahang Luar 2" hanya cocok setelah nomor ujungnya dibuang: bukan sebutan tepat, jadi teknisi mengonfirmasi.
        $kira = $olah('Rahang Luar 2');
        $this->assertContains('tabel_dari_judul_kolom', $kira['catatan']);
        $this->assertTrue($kira['ragu']);
        $this->assertContains('tabel_dari_judul_kolom', $kira['alasan']);
        $this->assertSame('10,02', $kira['raw_text']);
    }

    public function test_nominal_tercetak_dan_bacaan_timbangan_terpetakan_per_baris(): void
    {
        $skema = $this->skema('timbangan');
        $id = fn (string $kolom, int $baris, int $n): string => collect(PembacaSemantik::rencanaSlot($skema))
            ->first(fn (array $s): bool => $s['tabel'] === 0 && $s['kolom'] === $kolom && $s['ri'] === $baris && $s['n'] === $n)['id'];
        $e = fn (string $k, string $raw): array => ['k' => $k, 'raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [100, 100, 120, 200]];

        $hasil = PembacaSemantik::olah(['f' => [
            $e($id('nominal', 1, 0), '10,0000'), $e($id('pembacaan', 1, 1), '10,0002'),
            $e($id('nominal', 2, 0), '50,0000'), $e($id('pembacaan', 2, 1), '50,0003'),
        ], 'tb' => [], 'a' => 'Timbangan', 't' => ''], $skema);

        $sel = $hasil['tabel'][0]['sel'];
        $this->assertSame([], $hasil['tak_terpetakan']);
        $this->assertSame(['10,0000', '10,0002', '50,0000', '50,0003'], array_column($sel, 'raw_text'));
        // Baris dibedakan urutan (bukan titik 0 kembar): tidak ada "duplikat".
        $this->assertSame([1, 1, 2, 2], array_column($sel, 'baris_ke'));
        foreach ($sel as $s) {
            $this->assertNotContains('duplikat', $s['alasan']);
            $this->assertNull($s['titik_ukur']);
        }
    }

    // ---- equipment_id di endpoint

    /** @return array<int, string> teks instruksi sistem tiap panggilan semantik yang terkirim */
    private function instruksiSemantik(): array
    {
        $daftar = [];
        foreach (Http::recorded() as [$r]) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');
            if (str_contains($sistem, 'TARGET SCHEMA')) {
                $daftar[] = $sistem;
            }
        }

        return $daftar;
    }

    private function fakeGemini(): void
    {
        $isi = fn (array $d): array => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode($d)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]];
        Http::fake(function (PermintaanHttp $r) use ($isi) {
            $sistem = (string) ($r->data()['system_instruction']['parts'][0]['text'] ?? '');

            return Http::response($isi(str_contains($sistem, 'TARGET SCHEMA')
                ? ['bk' => false, 'a' => 'Timbangan', 't' => '', 'f' => [], 'tb' => []]
                : ['a' => 'Timbangan', 't' => '', 'i' => [], 'tb' => []]));
        });
    }

    private function kirim(array $payload, string $nama = 'a'): TestResponse
    {
        return $this->actingAs($this->teknisi->fresh())->post(self::URL, array_merge([
            'foto' => UploadedFile::fake()->image($nama.'.jpg', 800 + ++$this->nomorFoto, 1100),
        ], $payload), ['Accept' => 'application/json']);
    }

    public function test_equipment_id_organisasi_sendiri_memberi_titik_nyata_ke_prompt(): void
    {
        $this->fakeGemini();
        $alat = $this->timbanganGram(200);

        $this->kirim(['kode_profil' => 'timbangan', 'equipment_id' => $alat->id])->assertOk();

        $prompt = implode("\n", $this->instruksiSemantik());
        $this->assertStringContainsString('(set point 20)', $prompt);
        $this->assertStringContainsString('(set point 200)', $prompt);
        $this->assertStringNotContainsString('(set point 0)', $prompt);
    }

    public function test_equipment_id_organisasi_lain_atau_tak_ada_diabaikan_sama_seperti_tanpa_id(): void
    {
        $this->fakeGemini();
        $asing = $this->timbanganGram(999, Organization::factory()->create());

        $tanpa = $this->kirim(['kode_profil' => 'timbangan'])->assertOk();
        $promptTanpa = $this->instruksiSemantik()[0];

        Http::fake();
        $this->fakeGemini();
        Cache::flush();
        $lain = $this->kirim(['kode_profil' => 'timbangan', 'equipment_id' => $asing->id])->assertOk();
        $tidakAda = $this->kirim(['kode_profil' => 'timbangan', 'equipment_id' => 987654])->assertOk();

        // Tidak 403/404 (bukan petunjuk keberadaan alat), dan prompt BYTE-SAMA dengan tanpa id: tak ada titik dari alat asing.
        $semua = $this->instruksiSemantik();
        $this->assertCount(2, $semua);
        $this->assertSame($promptTanpa, $semua[0]);
        $this->assertSame($promptTanpa, $semua[1]);
        $this->assertStringNotContainsString('(set point 999', $semua[0]);
        $this->assertSame(array_keys($tanpa->json('data')), array_keys($lain->json('data')));
        $this->assertSame(array_keys($tanpa->json('data')), array_keys($tidakAda->json('data')));
    }

    public function test_alat_beda_jenis_dari_profil_lembar_diabaikan_diam_diam(): void
    {
        $this->fakeGemini();
        // Timbangan 200 g, tetapi lembar yang difoto termometer gelas: bentuk termometer tidak boleh dibangun dari rentang timbangan.
        $alat = $this->timbanganGram(200);

        $this->kirim(['kode_profil' => 'thermometer_glass', 'equipment_id' => $alat->id])->assertOk();

        $this->assertStringNotContainsString('(set point 200)', implode("\n", $this->instruksiSemantik()));
    }

    public function test_alat_bukan_timbangan_tidak_membentuk_lembar_timbangan(): void
    {
        $this->fakeGemini();
        $bukan = Equipment::factory()->create(['organization_id' => $this->org->id, 'range_max' => 200, 'satuan' => 'g']);

        $this->kirim(['kode_profil' => 'timbangan'])->assertOk();
        $tanpa = $this->instruksiSemantik();
        Http::fake();
        $this->fakeGemini();
        Cache::flush();
        $this->kirim(['kode_profil' => 'timbangan', 'equipment_id' => $bukan->id])->assertOk();

        $this->assertSame($tanpa, $this->instruksiSemantik());
        $this->assertStringNotContainsString('(set point 200)', $this->instruksiSemantik()[0]);
    }

    public function test_equipment_id_bukan_bilangan_bulat_ditolak_validasi(): void
    {
        $this->fakeGemini();

        $this->kirim(['kode_profil' => 'timbangan', 'equipment_id' => 'abc'])->assertStatus(422);
    }

    public function test_hasil_cache_tidak_dibagi_antar_alat_beda_rentang(): void
    {
        $this->fakeGemini();
        $a = $this->timbanganGram(200);
        $b = $this->timbanganGram(500);
        $kirim = fn (Equipment $alat): TestResponse => $this->actingAs($this->teknisi->fresh())->post(self::URL, [
            'foto' => UploadedFile::fake()->image('sama.jpg', 900, 1200), 'kode_profil' => 'timbangan', 'equipment_id' => $alat->id,
        ], ['Accept' => 'application/json']);

        $kirim($a)->assertOk();
        $sebelum = count($this->instruksiSemantik());
        $kirim($b)->assertOk();

        $this->assertGreaterThan($sebelum, count($this->instruksiSemantik()), 'alat beda rentang harus dibaca ulang, bukan dari cache alat lain');
    }

    // ---- 2. Jangka sorong: satu tabel cetak, kolom per jenis rahang

    private function selTb(string $kolom, string $nominal, string $raw): array
    {
        return ['c' => '', 'h' => $kolom, 'r' => $nominal, 'n' => 1, 'ri' => 0, 'raw' => $raw, 'st' => 'terbaca', 'cf' => 0.95, 'cr' => false, 'bb' => [100, 100, 120, 200]];
    }

    public function test_jangka_sorong_prompt_memuat_sebutan_tabel_dan_aturan_nominal_tak_terdaftar(): void
    {
        $instruksi = PembacaSemantik::instruksiSistem($this->skema('jangka_sorong'));

        $this->assertStringContainsString('TABLE outside "Pengukuran Luar" also printed as: rahang luar', $instruksi);
        $this->assertStringContainsString('TABLE depth "Pengukuran Kedalaman (< 50 mm)" also printed as: kedalaman', $instruksi);
        $this->assertStringContainsString('NEVER skipped only because its row or set point is not listed', $instruksi);
    }

    public function test_jangka_sorong_tabel_cetak_tunggal_dipilah_ke_tabel_profil_per_kolom(): void
    {
        $skema = $this->skema('jangka_sorong');
        // Jawaban gaya lite: satu `tb` tanpa kunci/judul tabel, kolom = jenis rahang, nominal 10/50 (tidak ada di daftar titik profil).
        $hasil = PembacaSemantik::olah(['f' => [], 'a' => 'Jangka Sorong', 't' => '', 'tb' => [[
            'k' => '', 'j' => '', 'h' => ['Nominal (mm)', 'Rahang Luar', 'Rahang Dalam', 'Kedalaman'],
            'c' => [
                $this->selTb('Rahang Luar', '10,00', '10,02'), $this->selTb('Rahang Dalam', '10,00', '10,01'), $this->selTb('Kedalaman', '10,00', '10,02'),
                $this->selTb('Rahang Luar', '50,00', '50,02'), $this->selTb('Rahang Dalam', '50,00', '50,03'), $this->selTb('Kedalaman', '50,00', '50,01'),
            ],
        ]]], $skema);

        $this->assertNotSame([], $hasil['tabel']);
        $per = array_column($hasil['tabel'], 'sel', 'key');
        $this->assertSame(['10,02', '50,02'], array_column($per['outside'], 'raw_text'));
        $this->assertSame(['10,01', '50,03'], array_column($per['inside'], 'raw_text'));
        $this->assertSame(['10,02', '50,01'], array_column($per['depth'], 'raw_text'));
        $this->assertSame(['pembacaan', 'pembacaan'], array_column($per['outside'], 'kolom'));
        // Nominal tercetak dipertahankan apa adanya sebagai titik; yang tak ada di daftar profil ditandai (bukan dipaksa ke titik lain).
        $this->assertEquals([10.0, 50.0], array_column($per['outside'], 'titik_ukur'));
        $this->assertContains('titik_tak_dikenal', $per['outside'][0]['catatan']);
        $this->assertNotContains('tabel', array_column($hasil['tak_terpetakan'], 'jenis'));
        $this->assertArrayNotHasKey('sel_tak_terpetakan', $hasil);
    }

    public function test_sel_dengan_judul_kolom_tak_dikenal_tetap_tak_terpetakan_dan_tidak_hilang(): void
    {
        $hasil = PembacaSemantik::olah(['f' => [], 'a' => '', 't' => '', 'tb' => [[
            'k' => '', 'j' => '', 'h' => [], 'c' => [$this->selTb('Rahang Luar', '10,00', '10,02'), $this->selTb('Keterangan Aneh', '10,00', '99,99')],
        ]]], $this->skema('jangka_sorong'));

        $this->assertSame('10,02', array_column($hasil['tabel'], 'sel', 'key')['outside'][0]['raw_text']);
        $this->assertSame(['99,99'], array_column($hasil['sel_tak_terpetakan'], 'teks_mentah'));
    }
}
