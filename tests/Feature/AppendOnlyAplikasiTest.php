<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PaketAcuanLog;
use App\Models\ParameterMetodePenetapan;
use App\Models\ParameterMetodePenetapanJejak;
use App\Models\SimulasiAcuan;
use App\Support\PenjagaAppendOnlyApp;
use App\Support\TriggerAppendOnlyAcuan;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Penjaga append-only di tingkat APLIKASI (trait `AppendOnly` + builder), wajib
 * karena TiDB tidak punya trigger. Setiap tabel: update & delete lewat instance
 * dan lewat `Model::query()` massal ditolak; operasi sah tetap jalan. Yang
 * sengaja TIDAK diuji di sini: `DB::table()` (hanya trigger yang menahannya;
 * lihat `PenetapanMetodeAppendOnlyDbTest` dan `AlurVersiAcuanTest`).
 */
class AppendOnlyAplikasiTest extends TestCase
{
    use RefreshDatabase;

    private int $nomor = 0;

    private function org(): Organization
    {
        return Organization::factory()->create();
    }

    private function versi(Organization $org): int
    {
        $paket = DB::table('paket_acuan')->insertGetId([
            'organization_id' => $org->id, 'kode_profil' => 'uji', 'nama' => 'Uji', 'skema_versi' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return (int) DB::table('paket_acuan_versi')->insertGetId([
            'paket_acuan_id' => $paket, 'organization_id' => $org->id, 'jenis' => 'data', 'nomor_versi' => 1,
            'status' => 'draf', 'isi' => '{}', 'skema_versi' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function penetapan(string $status = 'menunggu_tm'): ParameterMetodePenetapan
    {
        return ParameterMetodePenetapan::query()->create([
            'kunci' => 'uji.kunci', 'nomor' => ++$this->nomor, 'nilai' => 'semua_titik', 'berlaku_mulai' => '2030-06-10',
            'dicatat_pada' => '2030-01-01 08:00:00', 'status' => $status, 'catatan' => 'uji',
        ]);
    }

    private function jejak(ParameterMetodePenetapan $p): ParameterMetodePenetapanJejak
    {
        return ParameterMetodePenetapanJejak::query()->create([
            'penetapan_id' => $p->id, 'dari_status' => null, 'ke_status' => 'menunggu_tm',
            'oleh_email' => 'a@sidik.test', 'terjadi_pada' => '2030-01-01 08:00:00', 'catatan' => 'dicatat',
        ]);
    }

    private function assertTerjaga(Closure $aksi, string $label): void
    {
        try {
            $aksi();
            $this->fail("{$label}: lolos, padahal harus ditolak penjaga aplikasi");
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_log_acuan_tidak_bisa_diubah_atau_dihapus_dan_boleh_ditambah(): void
    {
        $org = $this->org();
        $versi = $this->versi($org);
        $log = PaketAcuanLog::query()->create(['organization_id' => $org->id, 'paket_acuan_versi_id' => $versi, 'aksi' => 'dibuat']);

        $this->assertTerjaga(fn () => $log->update(['alasan' => 'x']), 'log: update instance');
        $this->assertTerjaga(fn () => $log->delete(), 'log: delete instance');
        $this->assertTerjaga(fn () => PaketAcuanLog::query()->update(['alasan' => 'x']), 'log: update massal');
        $this->assertTerjaga(fn () => PaketAcuanLog::query()->where('id', $log->id)->delete(), 'log: delete massal');
        $this->assertTerjaga(fn () => PaketAcuanLog::query()->where('id', $log->id)->increment('id'), 'log: increment');
        $this->assertTerjaga(fn () => PaketAcuanLog::query()->touch(), 'log: touch');
        $this->assertTerjaga(fn () => PaketAcuanLog::query()->truncate(), 'log: truncate');
        $this->assertTerjaga(fn () => PaketAcuanLog::query()->upsert([['id' => $log->id, 'aksi' => 'z']], ['id'], ['aksi']), 'log: upsert');
        $this->assertTerjaga(fn () => PaketAcuanLog::destroy($log->id), 'log: destroy');

        PaketAcuanLog::query()->create(['organization_id' => $org->id, 'paket_acuan_versi_id' => $versi, 'aksi' => 'ajukan']);
        $this->assertSame(['dibuat', 'ajukan'], PaketAcuanLog::query()->orderBy('id')->pluck('aksi')->all());
        $this->assertNull($log->fresh()->alasan);
    }

    public function test_simulasi_acuan_tidak_bisa_diubah_atau_dihapus_dan_boleh_ditambah(): void
    {
        $org = $this->org();
        $versi = $this->versi($org);
        $buat = fn (): SimulasiAcuan => SimulasiAcuan::query()->create([
            'paket_acuan_versi_id' => $versi, 'organization_id' => $org->id, 'isi_sha256_saat_jalan' => str_repeat('a', 64),
            'status' => SimulasiAcuan::STATUS_SELESAI, 'laporan' => '{}',
        ]);
        $sim = $buat();

        $this->assertTerjaga(fn () => $sim->update(['status' => 'gagal']), 'simulasi: update instance');
        $this->assertTerjaga(fn () => $sim->delete(), 'simulasi: delete instance');
        $this->assertTerjaga(fn () => SimulasiAcuan::query()->update(['status' => 'gagal']), 'simulasi: update massal');
        $this->assertTerjaga(fn () => SimulasiAcuan::query()->delete(), 'simulasi: delete massal');
        $this->assertTerjaga(fn () => SimulasiAcuan::query()->forceDelete(), 'simulasi: forceDelete');

        $buat();
        $this->assertSame(2, SimulasiAcuan::query()->count());
        $this->assertSame('selesai', $sim->fresh()->status);
    }

    public function test_jejak_penetapan_tulis_sekali(): void
    {
        $p = $this->penetapan();
        $jejak = $this->jejak($p);

        $this->assertTerjaga(fn () => $jejak->update(['catatan' => 'x']), 'jejak: update instance');
        $this->assertTerjaga(fn () => $jejak->delete(), 'jejak: delete instance');
        $this->assertTerjaga(fn () => ParameterMetodePenetapanJejak::query()->update(['catatan' => 'x']), 'jejak: update massal');
        $this->assertTerjaga(fn () => ParameterMetodePenetapanJejak::query()->delete(), 'jejak: delete massal');
        $this->assertTerjaga(fn () => $p->jejak()->delete(), 'jejak: delete lewat relasi');

        $this->jejak($p);
        $this->assertSame(2, $p->jejak()->count());
    }

    public function test_penetapan_isi_dan_hapus_dijaga_tetapi_transisi_status_sah_lolos(): void
    {
        $p = $this->penetapan();

        $this->assertTerjaga(fn () => $p->update(['nilai' => 'lain']), 'penetapan: nilai instance');
        $this->assertTerjaga(fn () => $p->delete(), 'penetapan: delete instance');
        $this->assertTerjaga(fn () => ParameterMetodePenetapan::query()->update(['nilai' => 'lain']), 'penetapan: nilai massal');
        $this->assertTerjaga(fn () => ParameterMetodePenetapan::query()->update(['catatan' => 'lain', 'status' => 'disetujui']), 'penetapan: status sah + catatan');
        $this->assertTerjaga(fn () => ParameterMetodePenetapan::query()->delete(), 'penetapan: delete massal');

        $p->refresh(); // atribut kotor sisa percobaan yang ditolak
        // menunggu_tm -> disetujui (+ keputusan), lewat instance dan lewat massal.
        $p->status = 'disetujui';
        $p->keputusan_oleh = 'MT uji';
        $p->tanggal_keputusan = '2030-01-02';
        $p->save();
        $this->assertSame('disetujui', $p->fresh()->status);

        $q = $this->penetapan();
        $this->assertSame(1, ParameterMetodePenetapan::query()->whereKey($q->id)->update([
            'status' => 'disetujui', 'keputusan_oleh' => 'MT uji', 'tanggal_keputusan' => '2030-01-02',
        ]));

        // disetujui -> ditarik: keputusan tetap tercatat.
        $p->status = 'ditarik';
        $p->save();
        $this->assertSame('MT uji', $p->fresh()->keputusan_oleh);
    }

    public function test_keputusan_dibekukan_dan_ditarik_status_akhir(): void
    {
        $disetujui = $this->penetapan();
        $disetujui->forceFill(['status' => 'disetujui', 'keputusan_oleh' => 'MT', 'tanggal_keputusan' => '2030-01-02'])->save();

        $this->assertTerjaga(fn () => $disetujui->update(['keputusan_oleh' => 'orang lain']), 'beku: instance');
        $disetujui->refresh();
        $this->assertTerjaga(
            fn () => ParameterMetodePenetapan::query()->whereKey($disetujui->id)->update(['tanggal_keputusan' => '2030-02-02']),
            'beku: massal',
        );

        $disetujui->refresh();
        $disetujui->update(['status' => 'ditarik']);
        $this->assertTerjaga(fn () => $disetujui->update(['status' => 'disetujui']), 'ditarik: instance kembali');
        $disetujui->refresh();
        $this->assertTerjaga(
            fn () => ParameterMetodePenetapan::query()->whereKey($disetujui->id)->update(['status' => 'menunggu_tm']),
            'ditarik: massal kembali',
        );
        $this->assertSame('ditarik', $disetujui->fresh()->status);

        // menunggu_tm -> ditarik langsung sah.
        $baru = $this->penetapan();
        $this->assertSame(1, ParameterMetodePenetapan::query()->whereKey($baru->id)->update(['status' => 'ditarik']));
    }

    public function test_health_melaporkan_penjaga_aplikasi_aktif_dan_tidak_merah_tanpa_trigger(): void
    {
        $this->assertTrue(PenjagaAppendOnlyApp::aktif());

        // Keadaan TiDB: trigger tidak ada, `append_only_db=false`.
        Cache::put(TriggerAppendOnlyAcuan::KUNCI_CACHE, false, now()->addMinutes(5));

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('append_only_db', false)
            ->assertJsonPath('append_only_app', true);
    }

    public function test_deteksi_tidb_false_di_sqlite_dan_pasang_tetap_jalan(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Deteksi SQLite saja; MySQL asli bukan TiDB dicek lewat tidb() di bawah.');
        }

        $this->assertFalse(TriggerAppendOnlyAcuan::tidb());
        $this->assertCount(4, TriggerAppendOnlyAcuan::pasang());
    }

    public function test_mysql_asli_bukan_tidb(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Khusus MySQL/MariaDB.');
        }

        $this->assertFalse(TriggerAppendOnlyAcuan::tidb());
    }
}
