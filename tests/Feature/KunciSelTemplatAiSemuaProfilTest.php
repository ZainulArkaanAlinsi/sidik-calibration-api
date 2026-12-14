<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\Organization;
use App\Services\Calibration\CalibrationProfileRegistry;
use App\Services\Ocr\TemplateLembarKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jalur AI (tanpa peta kertas) di mobile membangun kunci sel dari `tabel` templat bawaan:
 * `tabel_id|baris_ke|repeat_no|field_id`. Kunci itu HARUS sama persis dengan kunci `sel` yang
 * dipakai server (`TemplateLembarKerja::kunci()`) untuk SEMUA profil, kalau tidak angka mendarat
 * di sel yang salah atau ditolak saat simpan.
 */
class KunciSelTemplatAiSemuaProfilTest extends TestCase
{
    use RefreshDatabase;

    public function test_kunci_dari_tabel_sama_dengan_kunci_sel_server_untuk_setiap_profil(): void
    {
        $konteks = new Equipment(['organization_id' => Organization::factory()->createOne()->id]);
        $template = app(TemplateLembarKerja::class);
        $profil = app(CalibrationProfileRegistry::class)->semua();

        $this->assertNotEmpty($profil);

        foreach ($profil as $p) {
            $t = $template->dariProfil($p, $konteks);
            $dariTabel = [];

            foreach ($t['tabel'] as $tabel) {
                foreach ($tabel['baris'] as $baris) {
                    foreach ($tabel['kolom'] as $kolom) {
                        foreach ($tabel['pengulangan'] as $ulang) {
                            $dariTabel[] = $template->kunci($tabel['tabel_id'], (int) $baris['baris_ke'], (int) $ulang, (string) $kolom['field_id']);
                        }
                    }
                }
            }

            $server = array_keys($t['sel']);
            sort($dariTabel);
            sort($server);

            $this->assertNotEmpty($server, "{$p->kode()}: tanpa sel.");
            $this->assertSame($server, $dariTabel, "{$p->kode()}: kunci dari tabel beda dari kunci sel server.");
        }
    }
}
