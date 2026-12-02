#!/usr/bin/env python3
"""Fixture PARITAS TITS (Suhu, indikator tanpa sensor): nilai-cache workbook master, per titik ukur.

Dua workbook master TITS dibaca, satu fixture `tests/Fixtures/paritas/tits.json`:
  - `measure`: kalibrator dalam fungsi Measure (UUT = sumber), Yokogawa, Thermocouple Type N, 9 titik (-20..1000 C).
  - `source`: kalibrator dalam fungsi Source, Yokogawa, Thermocouple Type S, 8 titik (0..1200 C).

Yang disalin (tiap nilai membawa alamat `SHEET!SEL`):
  tiap titik: setpoint, enam pembacaan (UP 3 + DOWN 3), rata-rata (J), STDEV (K), index tabel (P), koreksi kalibrator
  (Q), nilai terkoreksi (R pada Measure, N pada Source); STDEV terbesar (M23) dan index tertinggi (P41 / P39); kolom
  koreksi dan kolom U95 kalibrator dari `STANDAR KALIBRATOR` (tipe sensor yang dipakai sesi); tiap baris budget
  (`PERHITUNGAN U95%`: nilai, pembagi, vi, ui, ci, ui*ci, kuadrat, pangkat empat per vi), jumlah, uc, v_eff, k, U, CMC,
  U95 dilaporkan; dan sel tercetak lembar `SERTIFIKAT` (nilai, format, teks tampilan Excel).

Aturan keras:
  - Sandi workbook HANYA dari env SIDIK_MASTER_SANDI; didekripsi di memori, tidak ditulis ke berkas mana pun,
    tidak dicetak. Tidak ada salinan terbuka-kunci di disk.
  - Fixture tanpa nama/alamat pelanggan, merk/seri alat yang dikalibrasi, nomor sertifikat, nomor order, tanggal,
    atau nama teknisi. Label teks sheet tidak disalin; hanya nama kelompok dropdown metode (merk kalibrator, tipe
    termokopel, teks "Mode : ...") yang dipakai aplikasi sendiri.
  - Rantai direkonstruksi dari sel dasar dan harus sama dengan cache workbook (selisih relatif <= 1e-11, k <= 1e-9);
    kalau menyimpang generator BERHENTI. Jangan melonggarkan toleransi agar lolos.
  - Rumus master ditiru APA ADANYA di rekonstruksi, termasuk yang janggal: pembagi AC Pick Up akar-akar-3, k polinomial,
    index Source dari rata-rata pembacaan, `MAX(P23:P36)` Source, dan komponen Drift bernilai mati di Source.

Pakai (satu workbook per proses; dekripsi masing-masing lama, jangan digabung dalam satu perintah bila waktunya terbatas):
    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-tits.py "<folder berisi dua workbook>" measure
    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-tits.py "<folder berisi dua workbook>" source
Tanpa kode, keduanya dibangun berurutan. Kode yang dijalankan menggantikan sampelnya di berkas keluaran; yang lain dibiarkan.

Dependensi: msoffcrypto-tool, openpyxl (scipy tidak dipakai; k master = polinomial di sel).
"""
import importlib.util
import json
import math
import os
import statistics
import sys

BASE = os.path.dirname(os.path.abspath(__file__))
_spec = importlib.util.spec_from_file_location('gen_visko', os.path.join(BASE, 'gen-fixture-paritas-viscometer.py'))
_g = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_g)
buka, Sumber, rel, cetak, SandiTidakAda = _g.buka, _g.Sumber, _g.rel, _g.cetak, _g.SandiTidakAda

AKAR = os.path.dirname(os.path.dirname(BASE))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')
BERKAS_KELUAR = os.path.join(KELUAR, 'tits.json')
TOL = 1e-11
TOL_K = 1e-9

FC, U95, STD, SERT = 'PERHITUNGAN FC', 'PERHITUNGAN U95%', 'STANDAR KALIBRATOR', 'SERTIFIKAT'
SQRT3 = math.sqrt(3.0)

# Peta sel per workbook. Baris FC: titik ke-i di baris `fc_awal + 2*i` (UP) dan baris berikutnya (DOWN); kolom bacaan D, F, G.
KONFIG = {
    'measure': {
        'berkas': 'Master Olah Data_Suhu_TITS fungsi Measure utk UUT.xlsm',
        'mode': 'measure', 'jumlah_titik': 9, 'fc_awal': 23,
        'kolom_standar_terkoreksi': 'R', 'kolom_index_nilai': 'B',
        'stdev_maks': 'M23', 'index_maks': 'P41', 'rentang_index_maks': (23, 40),
        # Yokogawa Type N: kolom P di `Std_source` (B8:U27) dan di tabel U95 (B30:U49).
        'kolom_tabel': 'P', 'kolom_drift_nama': 'Z', 'kolom_drift_nilai': 'AA', 'drift_dibagi': 2.0,
        'budget': [
            ('ketidakpastian_standar', 19), ('drift_standar', 20), ('resolusi_alat', 21),
            ('ac_pick_up', 22), ('pengulangan_pembacaan', 23),
        ],
        'hasil': {'jumlah': 24, 'uc': 25, 'veff': 26, 'k': 27, 'u': 28, 'cmc': 29, 'dilaporkan': 30},
        'sert_awal': 20, 'sert_mode': 'E18', 'sert_u95': 'L29', 'sert_k': 'O30',
    },
    'source': {
        'berkas': 'Master Olah Data_Suhu_TITS fungsi Source utk UUT.xlsm',
        'mode': 'source', 'jumlah_titik': 8, 'fc_awal': 23,
        'kolom_standar_terkoreksi': 'N', 'kolom_index_nilai': 'J',
        'stdev_maks': 'M23', 'index_maks': 'P39', 'rentang_index_maks': (23, 36),
        # Yokogawa Type S: kolom T.
        'kolom_tabel': 'T', 'kolom_drift_nama': 'Z', 'kolom_drift_nilai': 'AA', 'drift_dibagi': 1.0,
        'budget': [
            ('ketidakpastian_standar', 19), ('drift_standar', 20), ('resolusi_alat', 21),
            ('drift_referensi_mati', 22), ('ac_pick_up', 23), ('pengulangan_pembacaan', 24),
        ],
        'hasil': {'jumlah': 25, 'uc': 26, 'veff': 27, 'k': 28, 'u': 29, 'cmc': 30, 'dilaporkan': 31},
        'sert_awal': 16, 'sert_mode': 'E14', 'sert_u95': 'L24', 'sert_k': 'O25',
    },
}

BARIS_TABEL_KOREKSI = range(10, 28)  # Index_Kalibrator = 'STANDAR KALIBRATOR'!B10:B27
BARIS_TABEL_U95 = range(32, 50)  # U95_source = 'STANDAR KALIBRATOR'!B30:U49 (judul di baris 30-31)
KOLOM_BACA = ['D', 'F', 'G']


class Galat(Exception):
    pass


def k_master(v):
    """Polinomial `k` master (`PERHITUNGAN U95%`), bukan TINV; v_eff tidak dipotong."""
    return (1.95996 + 2.37356 / v + 2.818745 / v ** 2 + 2.546662 / v ** 3 + 1.761829 / v ** 4
            + 0.245458 / v ** 5 + 1.000764 / v ** 6)


def terdekat_pertama(daftar, x):
    """`INDEX(r, MATCH(MIN(ABS(r-x)), ABS(r-x), 0))` Excel: yang PERTAMA ketemu pada jarak minimum."""
    jarak = [abs(t - x) for t in daftar]
    return daftar[jarak.index(min(jarak))]


def cek(nama, a, b, batas, daftar):
    r = rel(a, b)
    daftar.append((nama, r))
    if r > batas:
        raise Galat(f'{nama}: rekonstruksi {a!r} vs cache {b!r}, selisih relatif {r:.3e} > {batas:.0e}')


def satu(folder, kode):
    k = KONFIG[kode]
    sha, wf, wv = buka(os.path.join(folder, k['berkas']))
    s = Sumber(wf, wv)
    selisih = []
    selisih_k = []
    kol = k['kolom_tabel']

    # Dropdown metode (bukan data pelanggan): merk kalibrator dan tipe termokopel.
    merk = s.teks(FC, 'Q20')
    tipe = s.teks(FC, 'S20')
    resolusi = s.sel(U95, 'K15')

    # Tabel kalibrator (kolom tipe sensor ini): titik, koreksi, U95. Sel kosong atau galat Excel tercatat apa adanya.
    titik_tabel = [s.n(STD, f'B{r}') for r in BARIS_TABEL_KOREKSI]
    titik_u95 = [s.n(STD, f'B{r}') for r in BARIS_TABEL_U95]
    if titik_tabel != titik_u95:
        raise Galat('daftar titik tabel koreksi (B10:B27) berbeda dari tabel U95 (B32:B49)')
    tabel = []
    for r_k, r_u in zip(BARIS_TABEL_KOREKSI, BARIS_TABEL_U95):
        tabel.append({
            'titik': s.sel(STD, f'B{r_k}'),
            'koreksi': s.opsional(STD, f'{kol}{r_k}'),
            'u95': s.opsional(STD, f'{kol}{r_u}'),
        })

    def koreksi_di(indeks):
        """VLOOKUP(indeks, Std_source, kolom, 0): sel kosong terbaca 0; teks galat menghentikan generator."""
        baris = tabel[titik_tabel.index(indeks)]['koreksi']
        if baris['galat'] is not None:
            raise Galat(f'koreksi tabel di {indeks} berisi galat {baris["galat"]!r}')
        return baris['nilai'] or 0.0

    def u95_di(indeks):
        baris = tabel[titik_tabel.index(indeks)]['u95']
        if baris['galat'] is not None:
            raise Galat(f'U95 tabel di {indeks} berisi galat {baris["galat"]!r}')
        return baris['nilai'] or 0.0

    # --- titik ---
    titik = []
    index_per_titik = []
    stdev_per_titik = []
    kolom_std = k['kolom_standar_terkoreksi']
    for i in range(k['jumlah_titik']):
        r = k['fc_awal'] + 2 * i
        sel_baca = [f'{c}{r + d}' for d in (0, 1) for c in KOLOM_BACA]
        pembacaan = s.deret(FC, sel_baca)
        setpoint = s.sel(FC, f'B{r}')
        rata = s.sel(FC, f'J{r}')
        stdev = s.sel(FC, f'K{r}')
        indeks = s.sel(FC, f'P{r}')
        fc_koreksi = s.sel(FC, f'Q{r}')
        terkoreksi = s.sel(FC, f'{kolom_std}{r}')

        nilai = pembacaan['nilai']
        cek(f'{kode} J{r}', sum(nilai) / len(nilai), rata['nilai'], TOL, selisih)
        cek(f'{kode} K{r}', statistics.stdev(nilai), stdev['nilai'], TOL, selisih)
        # Measure: index dari SETPOINT (B). Source: index dari RATA-RATA pembacaan (J) — bukan setpoint.
        acuan_index = setpoint['nilai'] if k['kolom_index_nilai'] == 'B' else rata['nilai']
        p = terdekat_pertama(titik_tabel, acuan_index)
        cek(f'{kode} P{r}', p, indeks['nilai'], TOL, selisih)
        cek(f'{kode} Q{r}', koreksi_di(p), fc_koreksi['nilai'], TOL, selisih)
        if k['mode'] == 'measure':
            cek(f'{kode} {kolom_std}{r}', setpoint['nilai'] + fc_koreksi['nilai'], terkoreksi['nilai'], TOL, selisih)
        else:
            cek(f'{kode} {kolom_std}{r}', rata['nilai'] + fc_koreksi['nilai'], terkoreksi['nilai'], TOL, selisih)

        index_per_titik.append((r, indeks['nilai']))
        stdev_per_titik.append(stdev['nilai'])
        titik.append({
            'titik_ke': i + 1, 'baris_fc': r, 'setpoint': setpoint, 'pembacaan': pembacaan,
            'rata_rata': rata, 'stdev': stdev, 'index': indeks, 'koreksi_kalibrator': fc_koreksi,
            'standar_terkoreksi': terkoreksi,
        })

    # --- STDEV terbesar dan index tertinggi ---
    stdev_maks = s.sel(FC, k['stdev_maks'])
    cek(f'{kode} {k["stdev_maks"]}', max(stdev_per_titik), stdev_maks['nilai'], TOL, selisih)
    index_maks = s.sel(FC, k['index_maks'])
    awal, akhir = k['rentang_index_maks']
    dalam_rentang = [v for (r, v) in index_per_titik if awal <= r <= akhir]
    di_luar_rentang = [{'baris_fc': r, 'index': v} for (r, v) in index_per_titik if not (awal <= r <= akhir)]
    cek(f'{kode} {k["index_maks"]}', max(dalam_rentang), index_maks['nilai'], TOL, selisih)

    # --- budget ---
    h = k['hasil']
    nama_kolom = {'N': 'nilai', 'Q': 'pembagi', 'S': 'vi', 'U': 'ui', 'X': 'ci', 'Z': 'uici', 'AC': 'kuadrat', 'AG': 'pangkat4_per_vi'}
    baris_budget = []
    jumlah_ac = jumlah_ag = 0.0
    for kunci, r in k['budget']:
        sel_kolom = {n: s.sel(U95, f'{c}{r}') for c, n in nama_kolom.items() if not (c == 'N' and kunci == 'ketidakpastian_standar')}
        # Nilai baris sertifikat kalibrator ada di kolom O (N19:O19 digabung; sel isinya O19).
        if kunci == 'ketidakpastian_standar':
            sel_kolom['nilai'] = s.sel(U95, f'O{r}')
        n_ = sel_kolom['nilai']['nilai']
        q_ = sel_kolom['pembagi']['nilai']
        v_ = sel_kolom['vi']['nilai']
        x_ = sel_kolom['ci']['nilai']

        if kunci == 'ketidakpastian_standar':
            if k['mode'] == 'measure':
                kandidat = [b['u95']['nilai'] for b in tabel if b['u95']['nilai'] is not None]
                cek(f'{kode} O{r}', max(kandidat), n_, TOL, selisih)
            else:
                cek(f'{kode} O{r}', u95_di(index_maks['nilai']), n_, TOL, selisih)
            cek(f'{kode} Q{r}', 2.0, q_, TOL, selisih)
        elif kunci == 'drift_standar':
            nama_drift = None
            for rr in range(7, 15):
                if s.nilai(STD, f'{k["kolom_drift_nama"]}{rr}') == tipe['nilai']:
                    nama_drift = rr
                    break
            if nama_drift is None:
                raise Galat(f'tipe {tipe["nilai"]!r} tidak ada di tabel drift')
            drift = s.sel(STD, f'{k["kolom_drift_nilai"]}{nama_drift}')
            sel_kolom['drift_tabel'] = drift
            cek(f'{kode} N{r}', drift['nilai'] / k['drift_dibagi'], n_, TOL, selisih)
            cek(f'{kode} Q{r}', SQRT3, q_, TOL, selisih)
        elif kunci == 'resolusi_alat':
            cek(f'{kode} N{r}', resolusi['nilai'] / 2.0, n_, TOL, selisih)
            cek(f'{kode} Q{r}', SQRT3, q_, TOL, selisih)
        elif kunci == 'drift_referensi_mati':
            mati = s.sel(STD, 'Y8')
            sel_kolom['sumber_nilai'] = mati
            cek(f'{kode} N{r}', mati['nilai'], n_, TOL, selisih)
            cek(f'{kode} Q{r}', SQRT3, q_, TOL, selisih)
        elif kunci == 'ac_pick_up':
            cek(f'{kode} Q{r}', SQRT3, q_, TOL, selisih)
        elif kunci == 'pengulangan_pembacaan':
            cek(f'{kode} N{r}', stdev_maks['nilai'], n_, TOL, selisih)
            cek(f'{kode} Q{r}', 3.0, q_, TOL, selisih)
            cek(f'{kode} S{r}', q_ - 1.0, v_, TOL, selisih)

        # Master: AC Pick Up = N/SQRT(Q) dengan Q = SQRT(3) (akar DUA kali, janggal); Pengulangan = N/SQRT(Q) dengan
        # Q = 3 (= STDEV/akar n, wajar). Baris lain N/Q.
        u_ = n_ / math.sqrt(q_) if kunci in ('ac_pick_up', 'pengulangan_pembacaan') else n_ / q_
        cek(f'{kode} U{r}', u_, sel_kolom['ui']['nilai'], TOL, selisih)
        z_ = u_ * x_
        cek(f'{kode} Z{r}', z_, sel_kolom['uici']['nilai'], TOL, selisih)
        ac_ = z_ ** 2
        cek(f'{kode} AC{r}', ac_, sel_kolom['kuadrat']['nilai'], TOL, selisih)
        ag_ = ac_ ** 2 / v_
        cek(f'{kode} AG{r}', ag_, sel_kolom['pangkat4_per_vi']['nilai'], TOL, selisih)
        jumlah_ac += ac_
        jumlah_ag += ag_
        baris_budget.append({'kunci': kunci, 'baris': r, **sel_kolom})

    ac_jumlah = s.sel(U95, f'AC{h["jumlah"]}')
    ag_jumlah = s.sel(U95, f'AG{h["jumlah"]}')
    uc = s.sel(U95, f'AC{h["uc"]}')
    veff = s.sel(U95, f'AC{h["veff"]}')
    k_sel = s.sel(U95, f'AC{h["k"]}')
    u_sel = s.sel(U95, f'AC{h["u"]}')
    cmc = s.sel(U95, f'AC{h["cmc"]}')
    dilaporkan = s.sel(U95, f'AC{h["dilaporkan"]}')

    cek(f'{kode} AC{h["jumlah"]}', jumlah_ac, ac_jumlah['nilai'], TOL, selisih)
    cek(f'{kode} AG{h["jumlah"]}', jumlah_ag, ag_jumlah['nilai'], TOL, selisih)
    uc_rek = math.sqrt(jumlah_ac)
    cek(f'{kode} AC{h["uc"]}', uc_rek, uc['nilai'], TOL, selisih)
    veff_rek = uc_rek ** 4 / jumlah_ag
    cek(f'{kode} AC{h["veff"]}', veff_rek, veff['nilai'], TOL, selisih)
    k_rek = k_master(veff_rek)
    cek(f'{kode} AC{h["k"]}', k_rek, k_sel['nilai'], TOL_K, selisih_k)
    cek(f'{kode} AC{h["u"]}', uc_rek * k_rek, u_sel['nilai'], TOL_K, selisih_k)
    cek(f'{kode} AC{h["dilaporkan"]}', max(u_sel['nilai'], cmc['nilai']), dilaporkan['nilai'], TOL, selisih)

    # --- sertifikat tercetak ---
    cetak_titik = []
    for i in range(k['jumlah_titik']):
        r = k['sert_awal'] + i
        std = cetak(s, SERT, f'E{r}')
        uut = cetak(s, SERT, f'J{r}')
        kor = cetak(s, SERT, f'L{r}')
        cek(f'{kode} SERT E{r}', titik[i]['standar_terkoreksi']['nilai'], std['nilai'], TOL, selisih)
        asal_uut = titik[i]['rata_rata'] if k['mode'] == 'measure' else titik[i]['setpoint']
        cek(f'{kode} SERT J{r}', asal_uut['nilai'], uut['nilai'], TOL, selisih)
        if abs((std['nilai'] - uut['nilai']) - kor['nilai']) > 1e-12 * max(1.0, abs(kor['nilai'])):
            raise Galat(f'{kode} SERT L{r}: koreksi != E - J')
        cetak_titik.append({'titik_ke': i + 1, 'standar': std, 'uut': uut, 'koreksi': kor})
    sert_u95 = cetak(s, SERT, k['sert_u95'])
    sert_k = cetak(s, SERT, k['sert_k'])
    cek(f'{kode} SERT {k["sert_u95"]}', dilaporkan['nilai'], sert_u95['nilai'], TOL, selisih)
    cek(f'{kode} SERT {k["sert_k"]}', k_sel['nilai'], sert_k['nilai'], TOL, selisih)
    if not 1.0 < k_sel['nilai'] < 3.0:
        raise Galat(f'{kode}: k {k_sel["nilai"]} di luar kewajaran')
    sert_mode = s.teks(SERT, k['sert_mode'])

    audit = s.audit()
    return {
        'berkas_sha256_12': sha[:12],
        'mode': k['mode'], 'merk': merk, 'tipe_sensor': tipe, 'resolusi': resolusi,
        'titik': titik,
        'stdev_maks': stdev_maks, 'index_maks': index_maks,
        'rentang_index_maks': {
            'baris_fc': list(k['rentang_index_maks']),
            'index_di_luar_rentang': di_luar_rentang,
        },
        'tabel': {'kolom': kol, 'titik_baris_koreksi': list(BARIS_TABEL_KOREKSI), 'titik_baris_u95': list(BARIS_TABEL_U95), 'baris': tabel},
        'budget': {
            'baris': baris_budget, 'jumlah_kuadrat': ac_jumlah, 'jumlah_pangkat4_per_vi': ag_jumlah,
            'uc': uc, 'veff': veff, 'k': k_sel, 'u': u_sel, 'cmc': cmc, 'dilaporkan': dilaporkan,
        },
        'cetak': {'mode': sert_mode, 'titik': cetak_titik, 'u95': sert_u95, 'k': sert_k},
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': max(v for _, v in selisih),
            'selisih_relatif_k_u_terhadap_cache': max(v for _, v in selisih_k),
            'jumlah_perbandingan': len(selisih) + len(selisih_k),
            'catatan': 'J, K, P (pencocokan pertama pada jarak minimum), Q, nilai terkoreksi, STDEV maks, index tertinggi, '
                       'setiap baris budget (nilai, pembagi, ui, ui*ci, kuadrat, pangkat empat per vi), jumlah, uc, v_eff, '
                       'k polinomial, U, lantai CMC, dan sel tercetak SERTIFIKAT direkonstruksi dari sel dasar.',
        },
        'audit_sel': {
            'jumlah_sel_dibaca': audit['jumlah_sel_dibaca'], 'jumlah_rumus': audit['jumlah_rumus'],
            'sel_rumus_array': audit['sel_rumus_array'], 'jumlah_konstanta': len(audit['sel_konstanta']),
        },
    }


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    kode_diminta = sys.argv[2:] or list(KONFIG)
    for kode in kode_diminta:
        if kode not in KONFIG:
            raise SystemExit(f'BERHENTI: kode `{kode}` tidak dikenal; pilih dari {list(KONFIG)}.')
    os.makedirs(KELUAR, exist_ok=True)
    sampel = {}
    if os.path.exists(BERKAS_KELUAR):
        with open(BERKAS_KELUAR, encoding='utf-8') as f:
            sampel = json.load(f).get('sampel', {})
    try:
        for kode in kode_diminta:
            sampel[kode] = satu(sys.argv[1], kode)
    except SandiTidakAda as e:
        raise SystemExit(f'BERHENTI: variabel lingkungan {e} tidak ada.')
    except Galat as e:
        raise SystemExit(f'BERHENTI (rekonstruksi tidak cocok dengan cache workbook): {e}')
    urut = {kode: sampel[kode] for kode in KONFIG if kode in sampel}
    kepala = {
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-tits.py',
        '_catatan': 'Disalin dari nilai-cache workbook master TITS (fungsi Measure dan fungsi Source; alamat sel di tiap nilai). '
                    'Tanpa nama/alamat pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi. '
                    'Jangan disunting dengan tangan.',
    }
    with open(BERKAS_KELUAR, 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, 'sampel': urut}, f, ensure_ascii=False, indent=2)
        f.write('\n')
    print('selesai:', BERKAS_KELUAR)
    for kode in kode_diminta:
        v = sampel[kode]
        r = v['rekonstruksi']
        print(kode, 'titik', len(v['titik']), 'perbandingan', r['jumlah_perbandingan'],
              'rekonstruksi', f"{r['selisih_relatif_maks_terhadap_cache']:.2e}",
              'k/U', f"{r['selisih_relatif_k_u_terhadap_cache']:.2e}", 'sha12', v['berkas_sha256_12'])


if __name__ == '__main__':
    main()
