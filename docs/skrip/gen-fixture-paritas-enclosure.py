#!/usr/bin/env python3
"""Fixture PARITAS Enclosure (Suhu): nilai-cache workbook master, per set point, per sensor.

Dua workbook master Enclosure dibaca, satu fixture `tests/Fixtures/paritas/enclosure.json`:
  - `yokogawa`: Constant/Yokogawa, Thermocouple Type N, 4 set point (15, 35, 75, 100 C).
  - `recorder`: Temperature Recorder, Thermocouple Type K, 3 set point (semuanya 67 C).

Yang disalin (tiap nilai membawa alamat `SHEET!SEL`):
  masukan lapangan (`INPUT DATA`), pembacaan setelah rantai master (`PERHITUNGAN FC`), index, koreksi meter dan
  sensor, nilai terkoreksi, spread, kestabilan (R41), keseragaman (R42), variasi keseluruhan (R43), indikator,
  tiap baris budget (`PERHITUNGAN U95%`: nilai, U95, pembagi, vi, ui, ci, ui*ci, kuadrat, pangkat empat per vi),
  uc, v_eff, k, U, CMC, dan U95 dilaporkan.

Aturan keras:
  - Sandi workbook HANYA dari env SIDIK_MASTER_SANDI; didekripsi di memori, tidak ditulis ke berkas mana pun,
    tidak dicetak. Tidak ada salinan terbuka-kunci di disk.
  - Fixture tanpa nama/alamat pelanggan, merk/seri alat yang dikalibrasi, nomor sertifikat, nomor order, tanggal,
    atau nama teknisi. Label teks sheet (nama alat, merk, pelanggan) TIDAK disalin; hanya nama kelompok dropdown
    metode (merk standar dan tipe termokopel) yang dipakai aplikasi sendiri.
  - Rantai direkonstruksi dari sel dasar dan harus sama dengan cache workbook (selisih relatif <= 1e-11, k <= 1e-9);
    kalau menyimpang generator BERHENTI. Jangan melonggarkan toleransi agar lolos.

Pakai:
    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-enclosure.py "<folder berisi dua workbook>"

Dependensi: msoffcrypto-tool, openpyxl (scipy tidak dipakai di sini; k master = polinomial di sel).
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
buka, Sumber, rel, SandiTidakAda = _g.buka, _g.Sumber, _g.rel, _g.SandiTidakAda

AKAR = os.path.dirname(os.path.dirname(BASE))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')
TOL = 1e-11
TOL_K = 1e-9

I, FC, U95 = 'INPUT DATA', 'PERHITUNGAN FC', 'PERHITUNGAN U95%'

KOMPONEN = [
    'ketidakpastian_kalibrator', 'ketidakpastian_sensor', 'resolusi_standar', 'drift_kalibrator', 'drift_sensor',
    'resolusi_alat', 'pengulangan_standar', 'pengulangan_indikator', 'efek_radiasi', 'efek_pembebanan', 'konduksi_panas',
]

# Kolom `INPUT DATA` yang dibaca master: D, F, H, I (K tidak pernah dirujuk). Peta rusak master: FC G dan FC H keduanya = INPUT H.
KOLOM_INPUT = ['D', 'F', 'H', 'I', 'K']

KONFIG = {
    'yokogawa': {
        'berkas': 'Master Olah Data_Suhu_Enclosure_Constant Yokogawa.xlsm',
        'merk': 'yokogawa', 'tipe_sensor': 'Type N', 'dropdown_merk': 'yokogawa', 'dropdown_tipe': 'type n',
        'fc_label': [21, 48, 77, 106], 'input_sp': [38, 60, 82, 104], 'u_kepala': [16, 42, 68, 94],
        'sensor_awal': 2, 'grid': 14, 'indikator': 16, 'stat': 19, 'stdev': 20,
        'k': {
            'baca': ['D', 'F', 'G', 'H', 'I'], 'rata': 'J', 'u95_sensor': 'L', 'u95_meter': None, 'index': 'M',
            'kor_meter': 'N', 'kor_sensor': 'O', 'terkoreksi': ['R', 'S', 'T', 'U', 'V'],
            'maks': 'W', 'min': 'X', 'spread': 'Y', 'rata_t': 'Z', 'kanal': None,
            'ind_u95_sensor': 'L', 'ind_u95_meter': None, 'ind_index': 'M',
        },
        'dev': {'maks': ('AC', 19), 'min': ('AC', 18), 'abs_min': ('AE', 18)}, 'dev_baris': 13, 'dev_awal': 3,
        'komp_awal': 7, 'jumlah_komp': 11,
        'hasil': {'jumlah': 18, 'uc': 19, 'veff': 20, 'k': 21, 'u': 22, 'cmc': 23, 'dilaporkan': 24},
    },
    'recorder': {
        'berkas': 'Master Olah Data_Suhu_Enclosure_Recorder.xlsm',
        'merk': 'recorder', 'tipe_sensor': 'Type K', 'dropdown_merk': 'recorder', 'dropdown_tipe': 'type k',
        'fc_label': [20, 48, 76], 'input_sp': [38, 60, 81], 'u_kepala': [20, 41, 62],
        'sensor_awal': 3, 'grid': 14, 'indikator': 17, 'stat': 20, 'stdev': 21,
        'k': {
            'baca': ['D', 'F', 'G', 'H', 'I'], 'rata': 'J', 'u95_sensor': 'N', 'u95_meter': 'O', 'index': 'P',
            'kor_meter': 'Q', 'kor_sensor': 'R', 'terkoreksi': ['U', 'V', 'W', 'X', 'Y'],
            'maks': 'Z', 'min': 'AA', 'spread': 'AB', 'rata_t': 'AC', 'kanal': 'C',
            'ind_u95_sensor': 'N', 'ind_u95_meter': 'O', 'ind_index': 'P',
        },
        'dev': {'maks': ('AF', 19), 'min': ('AF', 20), 'abs_min': ('AG', 20)}, 'dev_baris': 8, 'dev_awal': 4,
        'komp_awal': 3, 'jumlah_komp': 10,
        'hasil': {'jumlah': 13, 'uc': 14, 'veff': 15, 'k': 16, 'u': 17, 'cmc': 18, 'dilaporkan': 19},
    },
}


def angka(x):
    return float(x) if isinstance(x, (int, float)) and not isinstance(x, bool) else None


def probe(s, sheet, sel):
    """Baca tanpa mencatat di audit (hanya untuk menentukan baris mana yang berisi data)."""
    return s.wv[sheet][sel].value


def k_master(v):
    """Polinomial `k` master (`PERHITUNGAN U95%`), bukan TINV; v_eff tidak dipotong."""
    return (1.95996 + 2.37356 / v + 2.818745 / v ** 2 + 2.546662 / v ** 3 + 1.761829 / v ** 4
            + 0.245458 / v ** 5 + 1.000764 / v ** 6)


KOSONG = []


class Galat(Exception):
    pass


def cek(nama, a, b, batas, daftar):
    d = rel(a, b)
    daftar.append((nama, d))
    if d > batas:
        raise Galat(f'{nama}: rekonstruksi {a!r} vs cache {b!r} (selisih relatif {d:.3e} > {batas:.0e})')


def titik(s, c, idx, kode):
    k = c['k']
    L, sp, h = c['fc_label'][idx], c['input_sp'][idx], c['u_kepala'][idx]
    sel_rel, sel_k = [], []
    nama = f'{kode} titik {idx + 1}'

    setpoint = s.sel(I, f'C{sp}')

    # --- sensor ---
    sensor = []
    for i in range(c['grid']):
        fr = L + c['sensor_awal'] + i
        ir = sp + 2 + i
        if angka(probe(s, FC, f'B{fr}')) is None:
            continue  # baris kosong (`B=17` di INPUT DATA menghasilkan "" di FC)
        if any(angka(probe(s, I, f'{x}{ir}')) is None for x in KOLOM_INPUT):
            KOSONG.append((kode, idx + 1, ir, probe(s, FC, f'B{fr}')))
            continue  # nomor sensor ada tetapi pembacaan tidak diisi
        e = {
            'no': s.sel(FC, f'B{fr}'),
            'masukan': s.deret(I, [f'{x}{ir}' for x in KOLOM_INPUT]),
            'pembacaan_fc': s.deret(FC, [f'{x}{fr}' for x in k['baca']]),
            'rumus_pembacaan_fc': [s.rumus(FC, f'{x}{fr}') for x in k['baca']],
            'rumus_koreksi_meter': s.rumus(FC, f'{k["kor_meter"]}{fr}'),
            'rumus_koreksi_sensor': s.rumus(FC, f'{k["kor_sensor"]}{fr}'),
            'rata_rata_pembacaan': s.sel(FC, f'{k["rata"]}{fr}'),
            'u95_sensor': s.sel(FC, f'{k["u95_sensor"]}{fr}'),
            'index': s.sel(FC, f'{k["index"]}{fr}'),
            'koreksi_meter': s.sel(FC, f'{k["kor_meter"]}{fr}'),
            'koreksi_sensor': s.sel(FC, f'{k["kor_sensor"]}{fr}'),
            'terkoreksi': s.deret(FC, [f'{x}{fr}' for x in k['terkoreksi']]),
            'maks': s.sel(FC, f'{k["maks"]}{fr}'),
            'min': s.sel(FC, f'{k["min"]}{fr}'),
            'spread': s.sel(FC, f'{k["spread"]}{fr}'),
            'rata_rata_terkoreksi': s.sel(FC, f'{k["rata_t"]}{fr}'),
        }
        if k['u95_meter']:
            e['u95_meter'] = s.sel(FC, f'{k["u95_meter"]}{fr}')
        if k['kanal']:
            e['kanal_input'] = s.sel(I, f'L{ir}')
            e['kanal_teks'] = s.teks(FC, f'{k["kanal"]}{fr}')
        sensor.append(e)
    if not sensor:
        raise Galat(f'{nama}: tidak ada sensor berisi data')

    # peta kolom master: FC G dan FC H keduanya membaca INPUT H (K tidak dibaca)
    for e in sensor:
        mi = e['masukan']['nilai']
        peta = [mi[0], mi[1], mi[2], mi[2], mi[3]]
        if peta != e['pembacaan_fc']['nilai']:
            raise Galat(f'{nama} sensor {e["no"]["nilai"]}: pembacaan FC bukan [D,F,H,H,I] dari INPUT DATA')
        cek(f'{nama} J', sum(peta) / 5, e['rata_rata_pembacaan']['nilai'], TOL, sel_rel)
        t = [x + e['koreksi_meter']['nilai'] + e['koreksi_sensor']['nilai'] for x in peta]
        for j in range(5):
            cek(f'{nama} terkoreksi{j}', t[j], e['terkoreksi']['nilai'][j], TOL, sel_rel)
        cek(f'{nama} maks', max(t), e['maks']['nilai'], TOL, sel_rel)
        cek(f'{nama} min', min(t), e['min']['nilai'], TOL, sel_rel)
        cek(f'{nama} spread', max(t) - min(t), e['spread']['nilai'], TOL, sel_rel)
        cek(f'{nama} rata terkoreksi', sum(t) / 5, e['rata_rata_terkoreksi']['nilai'], TOL, sel_rel)

    # --- indikator ---
    ir_ = L + c['indikator']
    ind = {
        'pembacaan': s.deret(FC, [f'{x}{ir_}' for x in k['baca']]),
        'rata_rata': s.opsional(FC, f'J{ir_}'),
        'u95_sensor': s.opsional(FC, f'{k["ind_u95_sensor"]}{ir_}'),
        'index': s.opsional(FC, f'{k["ind_index"]}{ir_}'),
    }
    if k['ind_u95_meter']:
        ind['u95_meter'] = s.opsional(FC, f'{k["ind_u95_meter"]}{ir_}')
    if ind['rata_rata']['nilai'] is not None:
        cek(f'{nama} J indikator', sum(ind['pembacaan']['nilai']) / 5, ind['rata_rata']['nilai'], TOL, sel_rel)

    # --- statistik (kolom R) ---
    so = L + c['stat']
    stat = {
        'rata_rata_indikator': s.sel(FC, f'R{so}'),
        'kestabilan_r41': s.sel(FC, f'R{so + 1}'),
        'keseragaman_r42': s.sel(FC, f'R{so + 2}'),
        'variasi_keseluruhan_r43': s.sel(FC, f'R{so + 3}'),
        'stdev_indikator': s.sel(FC, f'D{L + c["stdev"]}'),
    }
    dev = {n: s.sel(FC, f'{kol}{L + off}') for n, (kol, off) in c['dev'].items()}

    cek(f'{nama} R40', sum(ind['pembacaan']['nilai']) / 5, stat['rata_rata_indikator']['nilai'], TOL, sel_rel)
    cek(f'{nama} D41', statistics.stdev(ind['pembacaan']['nilai']), stat['stdev_indikator']['nilai'], TOL, sel_rel) \
        if stat['stdev_indikator']['nilai'] != 0 else None
    cek(f'{nama} R41', 0.5 * max(e['spread']['nilai'] for e in sensor), stat['kestabilan_r41']['nilai'], TOL, sel_rel)
    semua = [x for e in sensor for x in e['terkoreksi']['nilai']]
    cek(f'{nama} R43', max(semua) - min(semua), stat['variasi_keseluruhan_r43']['nilai'], TOL, sel_rel)
    # keseragaman: deviasi tiap pembacaan sensor non-acuan terhadap pembacaan acuan yang sebersesuaian; acuan = sensor pertama
    acuan = sensor[0]['terkoreksi']['nilai']
    devs = [sensor[i]['terkoreksi']['nilai'][j] - acuan[j]
            for i in range(1, min(len(sensor), c['dev_baris'] + 1)) for j in range(5)]
    if devs:
        cek(f'{nama} dev maks', max(devs), dev['maks']['nilai'], TOL, sel_rel)
        cek(f'{nama} dev min', min(devs), dev['min']['nilai'], TOL, sel_rel)
        cek(f'{nama} R42', max(abs(min(devs)), max(devs)), stat['keseragaman_r42']['nilai'], TOL, sel_rel)

    # --- budget ---
    ka = c['komp_awal']
    nkom = c['jumlah_komp']
    nama_komp = [n for n in KOMPONEN if not (n == 'konduksi_panas' and nkom == 10)]
    budget = []
    ag_ada, ac_semua, ag_semua = [], [], []
    for n_i, nm in enumerate(nama_komp):
        r = h + ka + n_i
        b = {
            'komponen': nm,
            'nilai_n': s.opsional(U95, f'N{r}'), 'u95_langsung_o': s.opsional(U95, f'O{r}'),
            'pembagi_q': s.sel(U95, f'Q{r}'), 'vi': s.sel(U95, f'S{r}'), 'ui': s.sel(U95, f'U{r}'),
            'ci': s.sel(U95, f'X{r}'), 'ui_ci': s.sel(U95, f'Z{r}'), 'kuadrat': s.sel(U95, f'AC{r}'),
            'pangkat4_per_vi': s.opsional(U95, f'AG{r}'),
        }
        rumus = {kol: s.rumus(U95, f'{kol}{r}') for kol in ('N', 'O', 'Q', 'S', 'U')}
        b['rumus'] = {kol: v for kol, v in rumus.items() if v}
        for kol in ('N', 'O'):
            for key in ('nilai_n', 'u95_langsung_o'):
                if b[key]['galat'] is not None:
                    raise Galat(f'{nama} {nm}: {b[key]["sel"]} berisi galat Excel {b[key]["galat"]!r}')
        dasar = b['nilai_n']['nilai'] if b['nilai_n']['nilai'] is not None else b['u95_langsung_o']['nilai']
        if dasar is None:
            raise Galat(f'{nama} {nm}: baris tanpa nilai N maupun O')
        q, ui = b['pembagi_q']['nilai'], b['ui']['nilai']
        bentuk = 'dasar_per_q'
        if rel(dasar / q, ui) > TOL:
            if rel(dasar / math.sqrt(q), ui) <= TOL:
                bentuk = 'dasar_per_akar_q'
            else:
                raise Galat(f'{nama} {nm}: ui master ({ui!r}) bukan dasar/Q maupun dasar/akar(Q) (dasar {dasar!r}, Q {q!r})')
        b['bentuk_ui'] = bentuk
        ui_ci = ui * b['ci']['nilai']
        cek(f'{nama} {nm} ui*ci', ui_ci, b['ui_ci']['nilai'], TOL, sel_rel)
        cek(f'{nama} {nm} kuadrat', ui_ci ** 2, b['kuadrat']['nilai'], TOL, sel_rel)
        ac_semua.append(b['kuadrat']['nilai'])
        ag = b['pangkat4_per_vi']['nilai']
        ag_semua.append(b['kuadrat']['nilai'] ** 2 / b['vi']['nilai'])
        if ag is not None:
            cek(f'{nama} {nm} AG', b['kuadrat']['nilai'] ** 2 / b['vi']['nilai'], ag, TOL, sel_rel)
            ag_ada.append(ag)
        budget.append(b)

    ho = c['hasil']
    jumlah = s.sel(U95, f'AC{h + ho["jumlah"]}')
    uc = s.sel(U95, f'AC{h + ho["uc"]}')
    veff = s.sel(U95, f'AC{h + ho["veff"]}')
    kk = s.sel(U95, f'AC{h + ho["k"]}')
    u = s.sel(U95, f'AC{h + ho["u"]}')
    cmc = s.sel(U95, f'AC{h + ho["cmc"]}')
    lapor = s.sel(U95, f'AC{h + ho["dilaporkan"]}')

    cek(f'{nama} jumlah', sum(ac_semua), jumlah['nilai'], TOL, sel_rel)
    cek(f'{nama} uc', math.sqrt(jumlah['nilai']), uc['nilai'], TOL, sel_rel)
    cek(f'{nama} veff', uc['nilai'] ** 4 / sum(ag_ada), veff['nilai'], TOL, sel_rel)
    cek(f'{nama} k', k_master(veff['nilai']), kk['nilai'], TOL_K, sel_k)
    cek(f'{nama} U', kk['nilai'] * uc['nilai'], u['nilai'], TOL_K, sel_k)
    cek(f'{nama} dilaporkan', max(u['nilai'], cmc['nilai']), lapor['nilai'], TOL_K, sel_k)

    veff_semua = uc['nilai'] ** 4 / sum(ag_semua)
    return {
        'nomor': idx + 1,
        'setpoint': setpoint,
        'sensor': sensor,
        'indikator': ind,
        'statistik': stat,
        'deviasi_keseragaman': dev,
        'budget': budget,
        'jumlah_ui_ci_kuadrat': jumlah, 'uc': uc, 'veff': veff, 'k': kk, 'u': u, 'cmc': cmc, 'dilaporkan': lapor,
        'rumus_k': s.rumus(U95, f'AC{h + ho["k"]}'),
        'baris_ag_kosong': [b['komponen'] for b in budget if b['pangkat4_per_vi']['nilai'] is None],
        # hitung ulang Python, BUKAN sel Excel: v_eff bila semua baris ikut penyebut
        'veff_semua_baris_hitung_ulang': veff_semua,
    }, sel_rel, sel_k


def satu(folder, kode):
    c = KONFIG[kode]
    sha, wf, wv = buka(os.path.join(folder, c['berkas']))
    s = Sumber(wf, wv)

    # kelompok dropdown metode (merk standar, tipe termokopel): dipakai aplikasi sendiri, bukan data pelanggan
    drop_merk, drop_tipe = s.teks(I, 'X12'), s.teks(I, 'X13')
    if c['dropdown_merk'] not in (drop_merk['nilai'] or '').lower() or c['dropdown_tipe'] not in (drop_tipe['nilai'] or '').lower():
        raise SystemExit(f'BERHENTI {kode}: dropdown metode di INPUT DATA!X12/X13 tidak sesuai dugaan.')

    titiks, sel_rel, sel_k = [], [], []
    try:
        for idx in range(len(c['fc_label'])):
            t, r1, r2 = titik(s, c, idx, kode)
            titiks.append(t)
            sel_rel += r1
            sel_k += r2
    except Galat as e:
        raise SystemExit(f'BERHENTI {kode}: {e}\nPembacaan rumus yang harus diperiksa, bukan fixture.')

    out = {
        'berkas_sha256_12': sha[:12],
        'merk_standar': c['merk'],
        'tipe_sensor': c['tipe_sensor'],
        'dropdown_metode': {'merk_standar': drop_merk, 'tipe_sensor': drop_tipe},
        'titik': titiks,
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': max(d for _, d in sel_rel),
            'selisih_relatif_k_u_terhadap_cache': max(d for _, d in sel_k),
            'jumlah_perbandingan': len(sel_rel) + len(sel_k),
            'catatan': 'tiap sensor dihitung ulang dari pembacaan INPUT DATA lewat peta kolom master [D,F,H,H,I]: rata-rata, '
                       'terkoreksi = pembacaan + koreksi meter + koreksi sensor, maks/min/spread/rata-rata; R41 = 0,5 maks spread; '
                       'R42 dari deviasi sensor non-acuan terhadap acuan (sensor pertama); R43 = maks - min; D41 = STDEV sampel; '
                       'tiap baris budget ui, ui*ci, kuadrat, pangkat empat per vi; uc, v_eff (baris dengan AG kosong tidak ikut), '
                       'k = polinomial master (v_eff tidak dipotong), U, MAX(U; CMC)',
        },
    }
    out['audit_sel'] = s.audit()
    jumlah_konstanta = len(out['audit_sel']['sel_konstanta'])
    del out['audit_sel']['sel_konstanta']
    out['audit_sel']['jumlah_konstanta'] = jumlah_konstanta
    return out


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    os.makedirs(KELUAR, exist_ok=True)
    try:
        sampel = {kode: satu(sys.argv[1], kode) for kode in KONFIG}
    except SandiTidakAda as e:
        raise SystemExit(f'BERHENTI: variabel lingkungan {e} tidak ada.')
    kepala = {
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-enclosure.py',
        '_catatan': 'Disalin dari nilai-cache workbook master Enclosure (Constant/Yokogawa dan Recorder; alamat sel di tiap nilai). '
                    'Tanpa nama/alamat pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi. '
                    'Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, 'enclosure.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, 'sampel': sampel}, f, ensure_ascii=False, indent=2)
        f.write('\n')
    print('selesai:', KELUAR)
    print('baris bernomor tanpa pembacaan (dilewati):', KOSONG)
    for kode, v in sampel.items():
        r = v['rekonstruksi']
        sensor = sum(len(t['sensor']) for t in v['titik'])
        print(kode, 'titik', len(v['titik']), 'sensor', sensor, 'perbandingan', r['jumlah_perbandingan'],
              'rekonstruksi', f"{r['selisih_relatif_maks_terhadap_cache']:.2e}",
              'k/U', f"{r['selisih_relatif_k_u_terhadap_cache']:.2e}", 'sha12', v['berkas_sha256_12'])


if __name__ == '__main__':
    main()
