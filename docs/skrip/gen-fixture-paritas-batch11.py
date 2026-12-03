"""Bangun fixture paritas batch 11: Timer/Stopwatch, Proving Ring, Timbangan (tiga varian + revisi gram 29 Mei 2026),
dan Picnometer (turunan workbook Fixed Volumetric Glassware 2026).

Bahan uji PARITAS aplikasi-lawan-Excel (`tests/Feature/Paritas/Paritas{TimerStopwatch,ProvingRing,Timbangan,
Picnometer}Test.php`): MASUKAN yang diketik di workbook dan NILAI tiap tahap hitungan Excel, masing-masing dengan alamat
sel sumbernya (`SHEET!SEL`), disalin apa adanya dari nilai-cache workbook. Keluarannya BUKAN keluaran PHP dan tidak
boleh disunting dengan tangan. Pembantu (`buka`, `Sumber`, `teks_excel`, `rel`) diimpor dari
`gen-fixture-paritas-viscometer.py`; graf preseden (`Graf`, `daftar_tutupan`, `cek_dinamis`) dari
`gen-fixture-paritas-batch10.py`. Kedua berkas itu tidak diubah.

## Picnometer: alat TURUNAN tanpa sampel sendiri

Tidak ada workbook atau sampel Picnometer di laptop. Workbook `(NEW) Master Olah Data_Fixed Volumetric
Glassware_2026.xlsm` memuat Picnometer sebagai pilihan jenis (`INPUT DATA!E6` = 4, tabel `Type_Alat`, `Index_picno`,
`CMC_picno`); sampelnya Pipet Volume 1 mL. Caranya sama dengan batch 10:

1. Rantai Fixed 2026 sampel (massa, suhu, densitas, V20, delapan komponen, uc, veff, k, U) disalin dan
   direkonstruksi dari sel dasar (berhenti bila selisih relatif > 1e-11; k 1e-9).
2. TUTUPAN KETERGANTUNGAN `INPUT DATA!E6` dan `E15` dari graf preseden statis: hanya sel di tutupan yang berubah
   bila jenis diganti. Uji pelacak: massa isi ulangan 1 (`INPUT DATA!H34`) wajib sampai ke U (`I48`) dan `Q22`.
3. SKENARIO jenis Picnometer: nilai `B49`, `J49`, `J50`, `Q22` dengan EMULASI rumus master atas nilai-cache sel di
   luar tutupan. BUKAN hitung ulang Excel. Skenario kendali (jenis dan kapasitas sampel) wajib sama dengan cache.

## Aturan keras

- Sandi workbook HANYA dari env `SIDIK_MASTER_SANDI` (lewat `buka`), dibuka di memori; tidak ada salinan terbuka-kunci
  di disk; sandi tidak dicetak dan tidak ditulis.
- Fixture tidak memuat nama/alamat pelanggan, merk/seri alat pelanggan, nomor sertifikat/order, tanggal, atau nama
  teknisi: hanya sel angka, teks satuan/jenis/label standar, dan teks rumus yang disebut di bawah.
- Teks cetak = EMULASI tampilan Excel (`teks_excel`) untuk format `0`/`0.0…`. Format `General` dicatat apa adanya
  tanpa teks: tampilannya bergantung lebar kolom dan tidak dapat diemulasi dari berkas.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch11.py "C:\\Users\\<user>\\Downloads"

Dependensi: msoffcrypto-tool, openpyxl, scipy.
"""
import hashlib
import importlib.util
import json
import math
import os
import re
import sys

BASE = os.path.dirname(os.path.abspath(__file__))


def _muat(nama, berkas):
    spec = importlib.util.spec_from_file_location(nama, os.path.join(BASE, berkas))
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


_g = _muat('gen_visko', 'gen-fixture-paritas-viscometer.py')
_b10 = _muat('gen_b10', 'gen-fixture-paritas-batch10.py')
buka, Sumber, teks_excel, rel, SandiTidakAda = _g.buka, _g.Sumber, _g.teks_excel, _g.rel, _g.SandiTidakAda
Graf, daftar_tutupan, cek_dinamis, alamat = _b10.Graf, _b10.daftar_tutupan, _b10.cek_dinamis, _b10.alamat


def teks_excel_b11(nilai, fmt):
    """`teks_excel` tanpa minus pada nilai negatif yang membulat ke nol.

    Bukti: hitung ulang Excel 16 (build 20326, COM `Range.Text`) penjaga angka PR #328
    (`_agents_workspace/paritas-pr328/matriks-pr328.md` §1): `SERTIFIKAT!L29`, `L30` (kg)
    dan `L33` (gram) tampil `0.00` / `0.0000`, bukan `-0.00`; sel uji -0,0003 berformat
    `0.00` juga tampil `0.00`. Pembantu bersama `teks_excel` tidak diubah di sini (dipakai
    generator batch lain); temuan itu dilaporkan terpisah.
    """
    teks = teks_excel(nilai, fmt)
    if teks.startswith('-') and not any(c in '123456789' for c in teks):
        return teks[1:]
    return teks

AKAR = os.path.dirname(os.path.dirname(BASE))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')

TOL = 1e-11
TOL_K = 1e-9

ECS = 'EXEL CALIBRATION SIDIK'
BERKAS = {
    'timer': os.path.join(ECS, 'Master Olda_Timer dan Stopwatch.xlsm'),
    'timer_salinan': os.path.join(ECS, 'Master Olda_Timer dan Stopwatch.xlsm1'),
    'proving_ring': os.path.join(ECS, 'Master Olah Data_Gaya_Profing Ring.xlsm'),
    'timbangan_kg': '(New) Master Olda Timbangan kg.xlsm',
    'timbangan_gram': '(New) Master Olda Timbangan gram.xlsm',
    'timbangan_gram_29mei': os.path.join(ECS, '(New) Master Olda Timbangan gram.xlsm2.xlsm'),
    'timbangan_sub': '(TERBARU) Master Olda Timbangan Subtitusi 291025.xlsm',
    'fixed_2026': '(NEW) Master Olah Data_Fixed Volumetric Glassware_2026.xlsm',
}


def sha256(path):
    with open(path, 'rb') as f:
        return hashlib.sha256(f.read()).hexdigest()


def cetak(s, sheet, sel):
    """Sel cetak: nilai, format, dan teks Excel (emulasi) bila formatnya `0`/`0.0…`; `General` tanpa teks."""
    fmt = s.format(sheet, sel)
    v = s.n(sheet, sel, wajib=False)
    mentah = s.nilai(sheet, sel)
    teks = None
    if v is not None and re.fullmatch(r'0(?:\.0+)?', fmt or ''):
        teks = teks_excel_b11(v, fmt)
    return {
        'sel': f'{sheet}!{sel}', 'nilai': v, 'format': fmt, 'teks': teks,
        'galat': mentah if isinstance(mentah, str) and mentah.startswith('#') else None,
        # Nilai negatif yang membulat ke nol: Excel 16 menampilkannya TANPA minus (lihat teks_excel_b11).
        'nol_bertanda_minus': bool(v is not None and teks is not None and v < 0
                                   and not any(c in '123456789' for c in teks)),
    }


def periksa(nama, daftar):
    """daftar: [(label, hitung, cache, pakai_k)]. Berhenti bila rekonstruksi menyimpang."""
    maks, maks_k = 0.0, 0.0
    for label, a, b, pakai_k in daftar:
        r = rel(a, b) if not (abs(b) < 1e-300 and abs(a) < 1e-12) else 0.0
        if pakai_k:
            maks_k = max(maks_k, r)
            if r > TOL_K:
                raise SystemExit(f'BERHENTI {nama}: {label} rekonstruksi {a!r} lawan cache {b!r} (rel {r:.3e}).')
        else:
            maks = max(maks, r)
            if r > TOL:
                raise SystemExit(f'BERHENTI {nama}: {label} rekonstruksi {a!r} lawan cache {b!r} (rel {r:.3e}).')
    return {'selisih_relatif_maks': maks, 'selisih_relatif_maks_k': maks_k}


def tinv(df):
    from scipy import stats
    return float(stats.t.ppf(0.975, int(df)))


# ---------------------------------------------------------------------------------------------- Timer / Stopwatch

P, U = 'PERHITUNGAN', 'PERHITUNGAN U95%'
BARIS_TIMER = [20, 34, 48, 62, 76, 90, 104, 118, 132, 146]
KOL_STD, KOL_UUT = ('C', 'D', 'F', 'G'), ('H', 'I', 'J', 'K')


def ms(bagian):
    return bagian[0] * 3600000 + bagian[1] * 60000 + bagian[2] * 1000 + bagian[3]


def timer(folder):
    path = os.path.join(folder, BERKAS['timer'])
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)

    titik = []
    for ke, r in enumerate(BARIS_TIMER, start=1):
        std = [[s.n(P, f'{c}{r + 4 + i}', wajib=False) or 0.0 for c in KOL_STD] for i in range(3)]
        uut = [[s.n(P, f'{c}{r + 4 + i}', wajib=False) or 0.0 for c in KOL_UUT] for i in range(3)]
        baris_sert = 18 + ke
        titik.append({
            'titik_ke': ke,
            'set_point_menit': s.sel(P, f'G{r + 1}', wajib=False),
            'standar_bagian': {'sel': [f'{P}!{c}{r + 4 + i}' for i in range(3) for c in KOL_STD], 'nilai': std},
            'uut_bagian': {'sel': [f'{P}!{c}{r + 4 + i}' for i in range(3) for c in KOL_UUT], 'nilai': uut},
            'standar_ms': [ms(x) for x in std],
            'uut_ms': [ms(x) for x in uut],
            'titik_hantu': all(x == 0 for b in std + uut for x in b),
            'nominal_standar_detik': s.sel(P, f'G{r + 8}', wajib=False),
            'koreksi_standar_ms': s.sel(P, f'G{r + 9}', wajib=False),
            'std_terkoreksi_bagian': [s.sel(P, f'{c}{r + 10}', wajib=False) for c in KOL_STD],
            'uut_rata_bagian': [s.sel(P, f'{c}{r + 10}', wajib=False) for c in KOL_UUT],
            'stdev_maks_ms': s.sel(P, f'L{r + 11}', wajib=False),
            'koreksi_ms': s.sel(P, f'G{r + 12}', wajib=False),
            'sertifikat': {
                'standar': [cetak(s, 'SERTIFIKAT', f'{c}{baris_sert}') for c in ('E', 'H', 'J', 'L')],
                'uut': [cetak(s, 'SERTIFIKAT', f'{c}{baris_sert}') for c in ('O', 'P', 'Q', 'R')],
                'koreksi': [cetak(s, 'SERTIFIKAT', f'{c}{baris_sert}') for c in ('S', 'U', 'V', 'W')],
                'rumus_standar_E': s.rumus('SERTIFIKAT', f'E{baris_sert}'),
                'rumus_koreksi_W': s.rumus('SERTIFIKAT', f'W{baris_sert}'),
            },
        })

    # Rekonstruksi titik berisi: rata-rata, koreksi, standar terkoreksi (kolom ms + offset J/M/S).
    cek = []
    for t, r in zip(titik, BARIS_TIMER):
        if t['titik_hantu']:
            continue
        # Dari kolom milidetik saja (jam/menit/detik tidak berubah antar-ulangan di sampel): total ms ~1e6 kehilangan
        # digit di penjumlahan, jadi rekonstruksi memakai kolom yang sama dengan rumus master.
        kor = t['koreksi_standar_ms']['nilai']
        rs_ms = sum(b[3] for b in t['standar_bagian']['nilai']) / 3
        ru_ms = sum(b[3] for b in t['uut_bagian']['nilai']) / 3
        jms_beda = (sum(ms([b[0], b[1], b[2], 0.0]) for b in t['standar_bagian']['nilai'])
                    - sum(ms([b[0], b[1], b[2], 0.0]) for b in t['uut_bagian']['nilai'])) / 3
        cek.append((f'titik {t["titik_ke"]} koreksi', rs_ms + kor - ru_ms + jms_beda, t['koreksi_ms']['nilai'], False))
        cek.append((f'titik {t["titik_ke"]} std terkoreksi ms', rs_ms + kor, t['std_terkoreksi_bagian'][3]['nilai'], False))

    budget = {
        'resolusi_uut_detik': s.sel(P, 'E9'),
        'ui': {k: s.sel(U, f'U{b}') for k, b in [('sertifikat', 8), ('resolusi', 9), ('drift', 10), ('pengulangan', 11),
                                               ('hrtb', 12), ('hrtsd', 13)]},
        'uc': s.sel(U, 'AC15'), 'veff': s.sel(U, 'AC16'), 'k': s.sel(U, 'AC17'), 'U': s.sel(U, 'AC18'),
        'cmc': s.sel(U, 'AC19'), 'u95_sertifikat': s.sel(U, 'AC20'),
        'rumus_k': s.rumus(U, 'AC17'), 'rumus_u95': s.rumus(U, 'AC20'),
    }
    uc = math.sqrt(sum(budget['ui'][k]['nilai'] ** 2 for k in budget['ui']))
    cek.append(('uc', uc, budget['uc']['nilai'], False))
    cek.append(('U = k uc', uc * budget['k']['nilai'], budget['U']['nilai'], False))
    cek.append(('U95 = MAX(U; CMC)', max(budget['U']['nilai'], budget['cmc']['nilai']), budget['u95_sertifikat']['nilai'], False))
    rekon = periksa('timer', cek)

    # Blok Set Point 2..10 di lembar U95: catat sel galat (#REF!) kolom AC, bukti master hanya menghitung SP1.
    galat = []
    for row in wv[U].iter_rows(min_col=29, max_col=29):
        c = row[0]
        if isinstance(c.value, str) and c.value.startswith('#'):
            galat.append({'sel': f'{U}!{c.coordinate}', 'galat': c.value})

    # Salinan `.xlsm1` di folder yang sama: hash lain. Bandingkan sel cetak yang diadu.
    salinan = {'berkas': BERKAS['timer_salinan'], 'sha256': None, 'sel_cetak_beda': None}
    p2 = os.path.join(folder, BERKAS['timer_salinan'])
    if os.path.exists(p2):
        sha2, wf2, wv2 = buka(p2)
        s2 = Sumber(wf2, wv2)
        beda = []
        for r in range(19, 29):
            for c in 'EHJLOPQRSUVW':
                if s.nilai('SERTIFIKAT', f'{c}{r}') != s2.nilai('SERTIFIKAT', f'{c}{r}'):
                    beda.append(f'SERTIFIKAT!{c}{r}')
        for sel in ('X19', 'V29'):
            if s.nilai('SERTIFIKAT', sel) != s2.nilai('SERTIFIKAT', sel):
                beda.append(f'SERTIFIKAT!{sel}')
        salinan = {'berkas': BERKAS['timer_salinan'], 'sha256': sha2, 'sel_cetak_beda': beda}

    return {
        'workbook': {'berkas': BERKAS['timer'], 'sha256': sha},
        'salinan_lain': salinan,
        'titik': titik,
        'budget_set_point_1': budget,
        'galat_kolom_ac_lembar_u95': galat,
        'sertifikat': {
            'u95': cetak(s, 'SERTIFIKAT', 'X19'),
            'rumus_u95': s.rumus('SERTIFIKAT', 'X19'),
            'u95_baris_lain_berumus': [f'SERTIFIKAT!X{r}' for r in range(20, 29) if s.rumus('SERTIFIKAT', f'X{r}')],
            'k': cetak(s, 'SERTIFIKAT', 'V29'),
            'rumus_k': s.rumus('SERTIFIKAT', 'V29'),
            'satuan_u95': s.teks('SERTIFIKAT', 'X18'),
        },
        'rekonstruksi': rekon,
    }


# ---------------------------------------------------------------------------------------------- Proving Ring

FC, ID = 'PERHITUNGAN FC', 'INPUT DATA'
BARIS_PR = list(range(30, 40))


def proving_ring(folder):
    path = os.path.join(folder, BERKAS['proving_ring'])
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)

    titik = []
    for i, r in enumerate(BARIS_PR):
        rs = 22 + i
        titik.append({
            'titik_ke': i + 1,
            'nominal_kgf': s.sel(ID, f'B{38 + i}'),
            'B_kn': s.sel(FC, f'B{r}'),
            'bacaan': s.deret(ID, [f'{c}{38 + i}' for c in ('C', 'D', 'F', 'G', 'H', 'I')]),
            'J': s.sel(FC, f'J{r}'), 'K': s.sel(FC, f'K{r}'), 'L': s.sel(FC, f'L{r}', wajib=False),
            'V': s.sel(FC, f'V{r}'), 'W': s.sel(FC, f'W{r}'), 'Y': s.sel(FC, f'Y{r}'), 'Z': s.sel(FC, f'Z{r}'),
            'AA': s.opsional(FC, f'AA{r}'),
            'sertifikat': {
                'E_standar_kgf': cetak(s, 'SERTIFIKAT', f'E{rs}'),
                'L_uut_div': cetak(s, 'SERTIFIKAT', f'L{rs}'),
                'Q_faktor': cetak(s, 'SERTIFIKAT', f'Q{rs}') if s.n('SERTIFIKAT', f'Q{rs}', wajib=False) is not None
                else {'sel': f'SERTIFIKAT!Q{rs}', 'nilai': None, 'mentah': s.nilai('SERTIFIKAT', f'Q{rs}')},
                'V_rsd': cetak(s, 'SERTIFIKAT', f'V{rs}') if s.n('SERTIFIKAT', f'V{rs}', wajib=False) is not None
                else {'sel': f'SERTIFIKAT!V{rs}', 'nilai': None, 'mentah': s.nilai('SERTIFIKAT', f'V{rs}')},
            },
        })

    masukan = {
        'satuan_G15': s.teks(ID, 'G15'),
        'kapasitas_E15': s.sel(ID, 'E15'),
        'resolusi_E16': s.sel(ID, 'E16'),
        'kapasitas_dial_mm_K14': s.sel(ID, 'K14'),
        'resolusi_dial_mm_K15': s.sel(ID, 'K15'),
        'kode_standar_Q23': s.sel(ID, 'Q23'),
        'standar_Z16': s.teks(ID, 'Z16'),
        'suhu_sertifikat_standar_G5': s.sel(ID, 'G5'),
        'suhu_ruang_awal_E21': s.sel(ID, 'E21'),
        'suhu_ruang_akhir_F21': s.sel(ID, 'F21'),
        'preload_zero': s.deret(ID, ['C30', 'D30', 'F30']),
        'preload_max': s.deret(ID, ['C31', 'D31', 'F31']),
        'misalignment_mm': s.deret('Misalignment', ['C3', 'C4', 'C5', 'C6']),
    }
    dasar = {
        'faktor_ruangan_G52': s.sel(FC, 'G52'), 'rumus_G52': s.rumus(FC, 'G52'),
        'kapasitas_kn_K4': s.sel(U, 'K4'), 'resolusi_standar_kn_K6': s.sel(U, 'K6'),
        'kapasitas_standar_teks_Z4': s.teks(U, 'Z4'),
        'faktor_kgf_S23': s.sel('DATABASE', 'S23'),
        'pita_cmc_S5_kn': s.sel('DATABASE', 'S5'), 'label_S5': s.teks('DATABASE', 'R5'),
        'pita_cmc_S6_kn': s.sel('DATABASE', 'S6'), 'label_S6': s.teks('DATABASE', 'R6'), 'rumus_S6': s.rumus('DATABASE', 'S6'),
        'rsd_maks_L48': s.sel(FC, 'L48'), 'zero_maks_C48': s.sel(FC, 'C48'), 'beban_maks_C49': s.sel(FC, 'C49'),
        'rata_faktor_G53': s.sel(FC, 'G53'),
    }
    nama = ['sertifikat', 'daya_baca_uut', 'daya_baca_standar', 'temperature', 'drift', 'pengulangan', 'zero_error', 'misalignment']
    budget = {
        'baris': [{'nama': n, 'N': s.sel(U, f'N{9 + i}'), 'U': s.sel(U, f'U{9 + i}'), 'Z': s.sel(U, f'Z{9 + i}'),
                   'AC': s.sel(U, f'AC{9 + i}'), 'S_vi': s.sel(U, f'S{9 + i}')} for i, n in enumerate(nama)],
        'jumlah_AC17': s.sel(U, 'AC17'), 'rumus_AC17': s.rumus(U, 'AC17'),
        'uc_AC18': s.sel(U, 'AC18'), 'veff_AC19': s.sel(U, 'AC19'), 'k_AC20': s.sel(U, 'AC20'),
        'U_persen_AC21': s.sel(U, 'AC21'), 'U_kn_AH21': s.sel(U, 'AH21'),
        'cmc_kn_AC22': s.sel(U, 'AC22'), 'rumus_AC22': s.rumus(U, 'AC22'),
        'cmc_persen_AH22': s.sel(U, 'AH22'), 'U95_persen_AC23': s.sel(U, 'AC23'), 'U95_kn_AH23': s.sel(U, 'AH23'),
    }
    sert = {
        'u95_kgf_P38': cetak(s, 'SERTIFIKAT', 'P38'),
        'k_U39': cetak(s, 'SERTIFIKAT', 'U39'),
        'rata_faktor_L40': cetak(s, 'SERTIFIKAT', 'L40'),
        'satuan_S38': s.teks('SERTIFIKAT', 'S38'),
    }

    cek = []
    g52 = 1 + 0.00027 * (23 - (masukan['suhu_ruang_awal_E21']['nilai'] + masukan['suhu_ruang_akhir_F21']['nilai']) / 2)
    cek.append(('G52', g52, dasar['faktor_ruangan_G52']['nilai'], False))
    for t in titik[1:]:
        b = t['bacaan']['nilai']
        j = sum(b) / 6 * g52
        m = sum(b) / 6
        sd = math.sqrt(sum((x - m) ** 2 for x in b) / 5)
        cek += [(f't{t["titik_ke"]} J', j, t['J']['nilai'], False), (f't{t["titik_ke"]} K', sd, t['K']['nilai'], False),
                (f't{t["titik_ke"]} L', sd / j * 100, t['L']['nilai'], False),
                (f't{t["titik_ke"]} Y', (t['B_kn']['nilai'] + t['W']['nilai']) * g52, t['Y']['nilai'], False),
                (f't{t["titik_ke"]} AA', t['Z']['nilai'] / t['J']['nilai'], t['AA']['nilai'], False),
                (f't{t["titik_ke"]} E kgf', t['Z']['nilai'] / dasar['faktor_kgf_S23']['nilai'], t['sertifikat']['E_standar_kgf']['nilai'], False)]
    jumlah6 = sum(budget['baris'][i]['AC']['nilai'] for i in range(6))
    cek.append(('AC17 = enam komponen', jumlah6, budget['jumlah_AC17']['nilai'], False))
    uc = math.sqrt(jumlah6)
    cek.append(('uc', uc, budget['uc_AC18']['nilai'], False))
    k = tinv(budget['veff_AC19']['nilai'])
    cek.append(('k', k, budget['k_AC20']['nilai'], True))
    cek.append(('U95 kgf = MAX(U; CMC) / S23', max(budget['U_kn_AH21']['nilai'], budget['cmc_kn_AC22']['nilai']) / dasar['faktor_kgf_S23']['nilai'],
                sert['u95_kgf_P38']['nilai'], False))
    rekon = periksa('proving_ring', cek)

    return {'workbook': {'berkas': BERKAS['proving_ring'], 'sha256': sha}, 'masukan': masukan, 'dasar': dasar,
            'titik': titik, 'budget': budget, 'sertifikat': sert, 'rekonstruksi': rekon}


# ---------------------------------------------------------------------------------------------- Timbangan

S = 'SERTIFIKAT'
UK, UW = 'PERHITUNGAN U95% - Correction', 'PERHITUNGAN U95%-Weighing'

PETA_TIMBANGAN = {
    'kg': {'lop': 'O46', 'hys_beban': 'N45', 'hys_batas': 'U45', 'repeat_baris': (19, 20)},
    'gram': {'lop': 'M46', 'hys_beban': 'L45', 'hys_batas': 'R45', 'repeat_baris': (19, 20)},
    'sub': {'lop': 'O46', 'hys_beban': 'N45', 'hys_batas': 'U45', 'repeat_baris': (19, 20)},
}
BERKAS_VARIAN = {'kg': 'timbangan_kg', 'gram': 'timbangan_gram', 'gram_29mei': 'timbangan_gram_29mei', 'sub': 'timbangan_sub'}


def timbangan_satu(folder, kunci):
    path = os.path.join(folder, BERKAS[BERKAS_VARIAN[kunci]])
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)
    peta = PETA_TIMBANGAN['gram' if kunci.startswith('gram') else kunci]

    akurasi = [{
        'titik_ke': i + 1,
        'standar': cetak(s, S, f'C{28 + i}'),
        'koreksi': cetak(s, S, f'L{28 + i}'),
        'u95': cetak(s, S, f'U{28 + i}'),
        'rumus_u95': s.rumus(S, f'U{28 + i}'),
    } for i in range(10)]
    penimbangan = []
    for i in range(5):
        penimbangan.append({'titik_ke': i + 1, 'nominal': cetak(s, S, f'C{49 + i}'), 'u95': cetak(s, S, f'H{49 + i}')})
    for i in range(5):
        penimbangan.append({'titik_ke': i + 6, 'nominal': cetak(s, S, f'O{49 + i}'), 'u95': cetak(s, S, f'W{49 + i}')})
    keterulangan = [{
        'beban': cetak(s, S, f'I{r}'), 'stdev': cetak(s, S, f'L{r}'), 'maks_beda': cetak(s, S, f'W{r}'),
    } for r in peta['repeat_baris']]

    return {
        'workbook': {'berkas': BERKAS[BERKAS_VARIAN[kunci]], 'sha256': sha},
        'resolusi_M12': s.sel(S, 'M12', wajib=False) if s.n(S, 'M12', wajib=False) is not None else None,
        'format_resolusi_M12': s.format(S, 'M12'),
        'keterulangan': keterulangan,
        'tare_L23': cetak(s, S, 'L23'),
        'akurasi': akurasi,
        'eksentrisitas': {'beban_F40': cetak(s, S, 'F40'), 'maks_W42': cetak(s, S, 'W42'),
                          'selisih': [cetak(s, S, f'{c}42') for c in ('G', 'J', 'M', 'P', 'S')]},
        'histeresis': {'beban': cetak(s, S, peta['hys_beban']), 'batas': cetak(s, S, peta['hys_batas'])},
        'lop': cetak(s, S, peta['lop']),
        'penimbangan': penimbangan,
        'k_Y54': {**cetak(s, S, 'Y54'), 'rumus': s.rumus(S, 'Y54')},
    }


def timbangan(folder):
    out = {kunci: timbangan_satu(folder, kunci) for kunci in BERKAS_VARIAN}
    # Revisi gram 29 Mei 2026 lawan gram lama: daftar sel cetak yang nilainya berbeda.
    lama, baru = out['gram'], out['gram_29mei']
    beda = []

    def jalan(a, b):
        if isinstance(a, dict) and 'sel' in a and 'nilai' in a and isinstance(a['sel'], str):
            if a['nilai'] != b['nilai'] or a.get('teks') != b.get('teks'):
                beda.append({'sel': a['sel'], 'lama': a['nilai'], 'baru': b['nilai'],
                             'teks_lama': a.get('teks'), 'teks_baru': b.get('teks')})
            return
        if isinstance(a, dict):
            for k in a:
                if k in b and k != 'workbook':
                    jalan(a[k], b[k])
        elif isinstance(a, list):
            for x, y in zip(a, b):
                jalan(x, y)

    jalan(lama, baru)
    out['beda_gram_29mei_lawan_lama'] = beda
    return out


# ---------------------------------------------------------------------------------------------- Picnometer (Fixed 2026)

KOL3 = ['H', 'J', 'L']


def picnometer(folder):
    path = os.path.join(folder, BERKAS['fixed_2026'])
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)
    graf = Graf(wf)
    n = lambda sh, sel: s.n(sh, sel)  # noqa: E731

    # --- rantai sampel (Pipet Volume 1 mL) dan rekonstruksinya
    g16, g17, g19 = n(P, 'G16'), n(P, 'G17'), n(P, 'G19')
    rho_udara = ((0.34848 * g19) - (0.009 * g17) * math.exp(0.061 * g16)) / (g16 + 273.15) / 1000
    t39 = [n(P, f'{c}39') for c in KOL3]
    massa = [n(P, f'{c}29') for c in KOL3]
    rho_air = []
    for t in t39:
        b43, b44, b45 = (t + (-3.983035)) ** 2, t + 301.797, 522528.9 * (t + 69.34881)
        rho_air.append(0.99997495 * (1 - (b43 * b44) / b45))
    n29, n35, n45 = sum(massa) / 3, sum(t39) / 3, sum(rho_air) / 3
    o35, p35 = max(t39), min(t39)
    rho_at, gamma = n(P, 'H58'), n(P, 'H59')
    v20_ulangan = [m * (1 / (ra - rho_udara) * (1 - (rho_udara / rho_at) * (1 - (gamma * (t - 20)))))
                   for m, ra, t in zip(massa, rho_air, t39)]
    rv = sum(v20_ulangan) / 3
    n47 = math.sqrt(sum((v - rv) ** 2 for v in v20_ulangan) / 2)
    v20 = n29 * (1 / (n45 - rho_udara) * (1 - (rho_udara / rho_at) * (1 - (gamma * (n35 - 20)))))

    r3, r4, r5, r6, r7, r8 = n29, rho_udara, n45, rho_at, n35, gamma
    c20 = math.sqrt((n(U, 'C13') / math.sqrt(3)) ** 2 + (n(U, 'C17') / math.sqrt(10)) ** 2)
    h25 = math.sqrt((n(U, 'H13') / 2) ** 2 + (n(U, 'H17') / 2) ** 2 + ((o35 - p35) / (2 * math.sqrt(3))) ** 2)
    b32 = (0.05 * (3.14 * n(U, 'B29') ** 2 / 4)) / 1000
    faktor = 1 - (r8 * (r7 - 20))
    ci_rho = r3 * ((r6 - r5) / (r6 * ((r5 - r4) ** 2))) * faktor
    d = [c20, 0.1 * r4, 0.05 / 1000, 0.1 * r6, h25, 0.1 * r8, b32, n47 / math.sqrt(3)]
    bagi = [2.0, math.sqrt(3), 2.0, math.sqrt(3), 2.0, math.sqrt(3), math.sqrt(3), 1.0]
    vi = [n(U, f'F{36 + i}') for i in range(8)]
    ci = [((r6 - r4) / (r6 * (r5 - r4))) * faktor, ci_rho, -ci_rho, r3 * r4 / (r6 ** 2 * (r5 - r4)) * faktor,
          (-r3 * r8 * (r6 - r4) * (r7 - 20) / (r6 * (r5 - r4))), (r3 * (r6 - r4)) / (r6 * (r5 - r4)), 1.0, 1.0]
    uici = [a / bg * c for a, bg, c in zip(d, bagi, ci)]
    j = [x ** 2 for x in uici]
    kk = [(x ** 2) / v for x, v in zip(j, vi)]
    uc = math.sqrt(sum(j))
    veff_master = uc ** 4 / kk[-1]   # K4: master membagi baris TERAKHIR (K43), bukan jumlah (K44)
    k_master = tinv(veff_master)
    cek = [('rho_udara', rho_udara, n(P, 'H57'), False), ('N29', n29, n(P, 'N29'), False), ('N35', n35, n(P, 'N35'), False),
           ('N45', n45, n(P, 'N45'), False), ('V20 H60', v20, n(P, 'H60'), False), ('N47', n47, n(P, 'N47'), False),
           ('C20', c20, n(U, 'C20'), False), ('H25', h25, n(U, 'H25'), False), ('B32', b32, n(U, 'B32'), False),
           ('uc I45', uc, n(U, 'I45'), False), ('veff I46 (K43)', veff_master, n(U, 'I46'), False),
           ('k I47', k_master, n(U, 'I47'), True), ('U I48', uc * k_master, n(U, 'I48'), True)]
    cek += [(f'uici I{36 + i}', uici[i], n(U, f'I{36 + i}'), False) for i in range(8)]
    rekon = periksa('fixed_2026', cek)

    # --- tutupan jenis & kapasitas
    akar_jenis, akar_kap = f'{ID}!E6', f'{ID}!E15'
    t_jenis, t_kap = graf.tutupan([akar_jenis]), graf.tutupan([akar_kap])
    tutup = t_jenis | t_kap
    pelacak = graf.tutupan([f'{ID}!H34'])
    for kx in [(U, 'I48'), (U, 'J50'), (S, 'Q22'), (S, 'N21')]:
        if kx not in pelacak:
            raise SystemExit(f'BERHENTI: pelacak tidak sampai ke {alamat(kx)}.')
    dinamis = cek_dinamis(graf, tutup, [akar_jenis, akar_kap])
    # Sel angka rantai di luar tutupan: V20, budget, uc, U.
    for kx in [(P, 'H60'), (U, 'I45'), (U, 'I46'), (U, 'I47'), (U, 'I48')] + [(U, f'I{36 + i}') for i in range(8)]:
        if kx in tutup:
            raise SystemExit(f'BERHENTI: {alamat(kx)} ada di tutupan jenis/kapasitas; emulasi CMC saja tidak cukup.')

    # --- tabel pilihan & CMC Picnometer
    sh, sel = graf.rentang_nama('Type_Alat')
    kol = sorted({x[1].rstrip('0123456789') for x in sel}, key=_b10.ci)
    type_alat = []
    for b in sorted({int(re.search(r'\d+', x[1]).group(0)) for x in sel}):
        no, nm = wv[sh][f'{kol[0]}{b}'].value, wv[sh][f'{kol[1]}{b}'].value
        if _b10.angka(no) is None:
            continue
        type_alat.append({'sel_no': f'{sh}!{kol[0]}{b}', 'no': int(no), 'sel_nama': f'{sh}!{kol[1]}{b}', 'nama': nm})
    b49, j49 = graf.rumus[(U, 'B49')], graf.rumus[(U, 'J49')]
    if 'INDEX(Index_picno,MATCH(MIN(ABS(Index_picno-C33)),ABS(Index_picno-C33),0))' not in b49 \
            or 'VLOOKUP(B49,CMC_picno,2,0)' not in j49:
        raise SystemExit('BERHENTI: bentuk cabang Picnometer B49/J49 berubah.')

    def tabel(nama_index, nama_cmc):
        shi, seli = graf.rentang_nama(nama_index)
        shc, selc = graf.rentang_nama(nama_cmc)
        kolc = sorted({x[1].rstrip('0123456789') for x in selc}, key=_b10.ci)
        index = [{'sel': f'{shi}!{x}', 'nilai': _b10.angka(wv[shi][x].value)} for _, x in seli]
        cmc = []
        for b in sorted({int(re.search(r'\d+', x[1]).group(0)) for x in selc}):
            nm, c = wv[shc][f'{kolc[0]}{b}'].value, wv[shc][f'{kolc[1]}{b}'].value
            cmc.append({'sel_nominal': f'{shc}!{kolc[0]}{b}', 'nominal': _b10.angka(nm), 'sel_cmc': f'{shc}!{kolc[1]}{b}', 'cmc': _b10.angka(c)})
        return {'nama_index': nama_index, 'rentang_index': graf.nama[nama_index], 'nama_cmc': nama_cmc,
                'rentang_cmc': graf.nama[nama_cmc], 'index': index, 'cmc': cmc}

    t_picno = tabel('Index_picno', 'CMC_picno')
    t_pv = tabel('Index_pipetvolume', 'CMC_pipetvolume')
    i48 = n(U, 'I48')
    fmt_q22 = wf[S]['Q22'].number_format

    def emulasi(t, kap):
        jarak = [abs((x['nilai'] or 0.0) - kap) for x in t['index']]
        i = jarak.index(min(jarak))
        b = t['index'][i]['nilai']
        b_eff = 0.0 if b is None else b
        hasil = {'b49': {'sel_terpilih': t['index'][i]['sel'], 'nilai': b_eff, 'kosong': b is None}}
        cocok = [r for r in t['cmc'] if r['nominal'] is not None and r['nominal'] == b_eff]
        if not cocok:
            hasil.update({'j49': {'nilai': None, 'galat': '#N/A'}, 'j50': {'nilai': None, 'galat': '#N/A'},
                          'q22': {'nilai': None, 'galat': '#N/A', 'teks': '#N/A'}})
            return hasil
        cmc = cocok[0]['cmc']
        j50 = max(i48, cmc)
        hasil.update({'j49': {'sel_tabel': cocok[0]['sel_cmc'], 'nilai': cmc, 'galat': None},
                      'j50': {'nilai': j50, 'galat': None, 'pemenang': 'I48' if i48 >= cmc else 'J49'},
                      'q22': {'nilai': j50, 'galat': None, 'teks': teks_excel_b11(j50, fmt_q22)}})
        return hasil

    jenis_cache, kap_cache = s.teks(ID, 'Y15')['nilai'], n(ID, 'E15')
    if jenis_cache != 'Pipet Volume':
        raise SystemExit(f'BERHENTI: jenis sampel {jenis_cache!r}, bukan Pipet Volume.')
    kendali = emulasi(t_pv, kap_cache)
    for nm, sl in [('b49', 'B49'), ('j49', 'J49'), ('j50', 'J50')]:
        if kendali[nm]['nilai'] != _b10.angka(wv[U][sl].value):
            raise SystemExit(f'BERHENTI: emulasi kendali {sl} = {kendali[nm]["nilai"]!r}, cache {wv[U][sl].value!r}.')
    if kendali['q22']['nilai'] != n(S, 'Q22'):
        raise SystemExit('BERHENTI: emulasi kendali Q22 beda dari cache.')
    no_picno = next(t['no'] for t in type_alat if t['nama'] == 'Picnometer')
    skenario = [{'jenis': 'Picnometer', 'no_type_alat': no_picno, 'kapasitas_ml': kap, **emulasi(t_picno, kap)}
                for kap in [1.0, 10.0, 25.0, 37.5, 50.0, 75.0, 100.0, 150.0]]

    def sl(sh, x):
        return s.sel(sh, x)

    return {
        'workbook': {'berkas': BERKAS['fixed_2026'], 'sha256': sha},
        'alat': {
            'no_type_alat_E6': sl(ID, 'E6'), 'jenis_Y15': s.teks(ID, 'Y15'), 'kapasitas_E15': sl(ID, 'E15'),
            'kelas_I16': s.teks(ID, 'I16'), 'toleransi_I17': sl(ID, 'I17'), 'neraca_Y19': s.teks(ID, 'Y19'),
            'suhu_acuan_E16': sl(ID, 'E16'),
        },
        'masukan': {
            'kosong_g': s.deret(ID, ['H33', 'J33', 'L33']), 'isi_g': s.deret(ID, ['H34', 'J34', 'L34']),
            'suhu_air_c': s.deret(ID, ['H39', 'J39', 'L39']),
            'suhu_ruang': s.deret(ID, ['E22', 'F22']), 'kelembaban': s.deret(ID, ['E23', 'F23']),
            'tekanan': s.deret(ID, ['E25', 'F25']),
        },
        'hitung': {
            'massa_rata_N29': sl(P, 'N29'), 'suhu_terkoreksi': s.deret(P, ['H39', 'J39', 'L39']),
            'suhu_rata_N35': sl(P, 'N35'), 'suhu_maks_O35': sl(P, 'O35'), 'suhu_min_P35': sl(P, 'P35'),
            'rumus_H40': s.rumus(P, 'H40'), 'rho_air': s.deret(P, ['H45', 'J45', 'L45']), 'rho_air_N45': sl(P, 'N45'),
            'v20_ulangan': s.deret(P, ['H46', 'J46', 'L46']), 'stdev_v20_N47': sl(P, 'N47'),
            'rho_udara_H57': sl(P, 'H57'), 'rho_at_H58': sl(P, 'H58'), 'gamma_H59': sl(P, 'H59'),
            'v20_H60': sl(P, 'H60'), 'deviasi_H61': sl(P, 'H61'),
        },
        'budget': {
            'resolusi_neraca_C13': sl(U, 'C13'), 'stdev_neraca_C17': sl(U, 'C17'), 'u_massa_C20': sl(U, 'C20'),
            'u95_termometer_H13': sl(U, 'H13'), 'u95_sensor_H17': sl(U, 'H17'), 'u_suhu_H25': sl(U, 'H25'),
            'diameter_B29': sl(U, 'B29'), 'u_meniskus_B32': sl(U, 'B32'),
            'baris': [{'nama': f'baris_{36 + i}', 'D': sl(U, f'D{36 + i}'), 'E': sl(U, f'E{36 + i}'), 'F_vi': sl(U, f'F{36 + i}'),
                       'H_ci': sl(U, f'H{36 + i}'), 'I_uici': sl(U, f'I{36 + i}'), 'K': sl(U, f'K{36 + i}')} for i in range(8)],
            'K44_jumlah': sl(U, 'K44'), 'uc_I45': sl(U, 'I45'), 'veff_I46': sl(U, 'I46'), 'rumus_I46': s.rumus(U, 'I46'),
            'k_I47': sl(U, 'I47'), 'U_I48': sl(U, 'I48'),
        },
        'sertifikat': {'nominal_E21': cetak(s, S, 'E21'), 'v20_N21': cetak(s, S, 'N21'), 'koreksi_S21': cetak(s, S, 'S21'),
                       'u95_Q22': cetak(s, S, 'Q22'), 'k_V23': cetak(s, S, 'V23')},
        'graf': {
            'jumlah_rumus': len(graf.rumus), 'rumus_dinamis_per_lembar': dinamis,
            'akar': {'jenis': akar_jenis, 'kapasitas': akar_kap},
            'tutupan': {'jenis': daftar_tutupan(graf, t_jenis), 'kapasitas': daftar_tutupan(graf, t_kap)},
            'pelacak': {'akar': f'{ID}!H34', 'jumlah_dependen': len(pelacak)},
        },
        'type_alat': type_alat,
        'rumus': {'B49': b49, 'J49': j49, 'J50': graf.rumus[(U, 'J50')], 'Q22': graf.rumus[(S, 'Q22')]},
        'tabel': {'Picnometer': t_picno, 'Pipet Volume': t_pv},
        'cache': {'b49': sl(U, 'B49'), 'j49': sl(U, 'J49'), 'j50': sl(U, 'J50'), 'i48': sl(U, 'I48')},
        'kendali': {'jenis': 'Pipet Volume', 'kapasitas_ml': kap_cache, **kendali},
        'skenario': skenario,
        'rekonstruksi': {**rekon, 'catatan': 'veff master = uc^4 / K43 (baris terakhir), bukan K44 (jumlah): K4'},
    }


# ---------------------------------------------------------------------------------------------- main

KEPALA = {
    '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-batch11.py',
    '_catatan': 'Disalin dari nilai-cache workbook master (alamat sel di tiap nilai). Tanpa nama/alamat pelanggan, merk/seri '
                'alat pelanggan, nomor sertifikat, nomor order, tanggal, atau nama teknisi. Teks cetak = emulasi tampilan '
                'Excel untuk format 0/0.0..; format General tanpa teks. Jangan disunting dengan tangan.',
}


def tulis(nama, isi):
    with open(os.path.join(KELUAR, nama), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**KEPALA, 'workbook': isi}, f, ensure_ascii=False, indent=2)
        f.write('\n')


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    folder = sys.argv[1]
    pilih = set(sys.argv[2:]) or {'timer', 'proving_ring', 'timbangan', 'picnometer'}
    try:
        if 'timer' in pilih:
            tulis('timer-stopwatch.json', timer(folder))
        if 'proving_ring' in pilih:
            tulis('proving-ring.json', proving_ring(folder))
        if 'timbangan' in pilih:
            tulis('timbangan.json', timbangan(folder))
        if 'picnometer' in pilih:
            tulis('batch11-picnometer.json', picnometer(folder))
    except SandiTidakAda as e:
        raise SystemExit(f'BERHENTI: variabel lingkungan {e} tidak ada.')
    print('selesai:', sorted(pilih))


if __name__ == '__main__':
    main()
