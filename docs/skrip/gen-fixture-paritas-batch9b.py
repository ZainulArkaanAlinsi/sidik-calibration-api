"""Bangun tests/Fixtures/paritas/{flowmeter-totalizer,flowmeter-flowrate,anak-timbangan}.json dari workbook master (batch paritas 9B).

Bahan uji PARITAS aplikasi-lawan-Excel (`tests/Feature/Paritas/`): MASUKAN yang
diketik di workbook dan NILAI tiap tahap hitungan Excel, masing-masing dengan
alamat sel sumbernya (`SHEET!SEL`), disalin apa adanya dari nilai-cache workbook.
Keluarannya BUKAN keluaran PHP dan tidak boleh disunting dengan tangan.
Berdampingan dengan `gen-fixture-paritas-batch7.py`/`-batch8.py`; berkas itu tidak
diubah, helper-nya sengaja disalin supaya generator ini berdiri sendiri.

## Aturan keras

- Sandi workbook HANYA dari variabel lingkungan `SIDIK_MASTER_SANDI`, dibaca ke
  memori. Tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak, tidak
  ditulis ke fixture, dan tidak dimasukkan ke pesan galat (hanya tipe galat).
- Fixture TIDAK memuat nama/alamat pelanggan, nomor sertifikat, nomor order,
  nomor seri alat, maupun nama teknisi: skrip hanya membaca sel angka (dan
  beberapa sel teks teknis: satuan, label pita, rumus sel) yang disebut di bawah.
- Angka acuan = nilai-cache sel. Angka yang BUKAN cache ada dua jenis, keduanya
  diberi nama jelas di fixture: (1) `rekonstruksi` — rantai master dihitung ulang
  dari sel dasar (termasuk dua cacatnya) lalu diadu ke cache, dipakai memastikan
  pembacaan kami atas rumus benar; (2) `hitung_ulang` — rantai yang SAMA tetapi
  dengan tiga keputusan aplikasi (B9B-1, B9B-2, B9B-3), dipakai mengunci perilaku
  aplikasi di butir yang SELISIH. Tidak satu pun angka dikarang: semua turunan
  dari sel master dengan rumus yang tertulis di docstring fungsi terkait.
- Sebelum menulis, skrip menghitung ulang tiap tahap dari sel hulunya dan
  membandingkannya ke nilai-cache. Selisih relatif (lantai penyebut 0,1) di atas
  1e-11 membuat skrip berhenti: berarti pembacaannya (bukan workbook) yang salah.
  Yang memakai k (k, U, U95) dibatasi 1e-9 karena TINV Excel iteratif dan scipy
  `t.ppf` menyimpang ~1e-11 relatif.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch9b.py <folder-Downloads> [flowmeter_totalizer] [flowmeter_flowrate] [anak_timbangan]

`<folder-Downloads>` berisi `EXEL CALIBRATION SIDIK\\` dengan workbook Flowmeter
Ultrasonic Totalizer dan Flowrate (nama di `BERKAS`). Dependensi: msoffcrypto-tool,
openpyxl, scipy.
"""
import hashlib
import io
import json
import math
import os
import re
import statistics
import sys
import warnings
from decimal import ROUND_HALF_UP, Decimal

warnings.filterwarnings('ignore')

AKAR = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')

TOL_REKONSTRUKSI = 1e-11
# Sama dengan TOL_K_REL di MenegakkanParitas: TINV Excel iteratif, scipy eksak.
TOL_REKONSTRUKSI_K = 1e-9

BERKAS = {
    'flowmeter_totalizer': 'EXEL CALIBRATION SIDIK/1.3 Master Olah Data Flowmeter_Ultrasonic Totalizer (1000-1900L) 2026.xlsm',
    'flowmeter_flowrate': 'EXEL CALIBRATION SIDIK/Master olda Ultrasonic Flowrate (100-300 lpm) 2026.xlsm',
}
KELUARAN = {
    'flowmeter_totalizer': 'flowmeter-totalizer.json',
    'flowmeter_flowrate': 'flowmeter-flowrate.json',
    'anak_timbangan': 'anak-timbangan.json',
}

IN, FC, UB, DB, SE, SK = 'INPUT DATA', 'PERHITUNGAN FC', 'PERHITUNGAN U95%', 'DATABASE', 'SERTIFIKAT', 'STANDAR KALIBRATOR'


class SandiTidakAda(Exception):
    pass


def buka(path):
    """(sha256 berkas asli, wb rumus, wb nilai-cache). Dekripsi hanya di memori."""
    import msoffcrypto
    import openpyxl

    raw = open(path, 'rb').read()
    sha = hashlib.sha256(raw).hexdigest()
    ofc = msoffcrypto.OfficeFile(io.BytesIO(raw))
    data = raw
    if ofc.is_encrypted():
        sandi = os.environ.get('SIDIK_MASTER_SANDI')
        if not sandi:
            raise SandiTidakAda('SIDIK_MASTER_SANDI')
        out = io.BytesIO()
        try:
            ofc.load_key(password=sandi)
            ofc.decrypt(out)
        finally:
            sandi = None
        data = out.getvalue()
    return (
        sha,
        openpyxl.load_workbook(io.BytesIO(data), data_only=False),
        openpyxl.load_workbook(io.BytesIO(data), data_only=True),
    )


def angka(x):
    return float(x) if isinstance(x, (int, float)) and not isinstance(x, bool) else None


class Sumber:
    """Pembaca sel yang mencatat alamatnya. Tiap nilai keluar sebagai {sel, nilai}."""

    def __init__(self, wf, wv):
        self.wf, self.wv = wf, wv

    def nilai(self, sheet, sel):
        return self.wv[sheet][sel].value

    def n(self, sheet, sel, wajib=True):
        v = angka(self.nilai(sheet, sel))
        if v is None and wajib:
            raise ValueError(f'{sheet}!{sel} bukan angka: {type(self.nilai(sheet, sel)).__name__}')
        return v

    def sel(self, sheet, sel):
        return {'sel': f'{sheet}!{sel}', 'nilai': self.n(sheet, sel)}

    def teks(self, sheet, sel):
        v = self.nilai(sheet, sel)
        if not isinstance(v, str):
            raise ValueError(f'{sheet}!{sel} bukan teks: {type(v).__name__}')
        return {'sel': f'{sheet}!{sel}', 'nilai': v}

    def deret(self, sheet, sels):
        return {'sel': [f'{sheet}!{x}' for x in sels], 'nilai': [self.n(sheet, x) for x in sels]}

    def matriks(self, sheet, baris):
        """`baris` = list of list alamat sel -> {sel: [[...]], nilai: [[...]]}."""
        return {
            'sel': [[f'{sheet}!{x}' for x in b] for b in baris],
            'nilai': [[self.n(sheet, x) for x in b] for b in baris],
        }

    def format(self, sheet, sel):
        return self.wf[sheet][sel].number_format

    def rumus(self, sheet, sel):
        """Teks rumus sel (diawali `=`), atau None bila sel berisi konstanta/kosong.

        Rumus array (CSE) dibaca openpyxl sebagai objek `ArrayFormula`, bukan `str`;
        teks rumusnya ada di `.text`.
        """
        from openpyxl.worksheet.formula import ArrayFormula

        v = self.wf[sheet][sel].value
        if isinstance(v, ArrayFormula):
            v = v.text
        return v if isinstance(v, str) and v.startswith('=') else None

    def opsi(self, sheet, sel):
        """Sel yang boleh berupa angka, teks, atau kosong; `rumus` True bila berisi rumus."""
        v = self.nilai(sheet, sel)
        return {
            'sel': f'{sheet}!{sel}',
            'nilai': angka(v),
            'teks': v if isinstance(v, str) else None,
            'rumus': self.rumus(sheet, sel) is not None,
        }


def teks_excel(nilai, fmt):
    """Teks yang ditampilkan Excel untuk `nilai` berformat `fmt` (0.000 / 0 / ...).

    Dibulatkan dulu ke 15 angka penting (presisi tampilan Excel), baru ke desimal
    format, setengah menjauhi nol. Tanda minus dipertahankan. Ini EMULASI, bukan
    teks yang dibaca dari render Excel.
    """
    m = re.fullmatch(r'0(?:\.(0+))?', fmt)
    if not m:
        raise ValueError(f'format sel tak dikenal: {fmt}')
    desimal = len(m.group(1) or '')
    d = Decimal(f'{abs(nilai):.14e}')
    q = d.quantize(Decimal(1).scaleb(-desimal), rounding=ROUND_HALF_UP)
    return ('-' if nilai < 0 else '') + f'{q:.{desimal}f}'


def cetak(s, sheet, sel):
    fmt = s.format(sheet, sel)
    v = s.n(sheet, sel)
    return {'sel': f'{sheet}!{sel}', 'nilai': v, 'format': fmt, 'teks': teks_excel(v, fmt)}


def tinv(p, df):
    """`TINV(p, df)` Excel: dua-sisi, derajat bebas dipotong ke bilangan bulat."""
    from scipy import stats

    return float(stats.t.ppf(1 - p / 2, math.floor(df)))


def ukur(a, b):
    """Selisih relatif dengan lantai penyebut 0,1: di bawah itu jadi batas mutlak 1e-12."""
    return abs(a - b) / max(abs(b), 0.1)


def galat_bila_lebih(nama, nilai, batas):
    if nilai > batas:
        raise SystemExit(f'BERHENTI: rekonstruksi {nama} meleset {nilai:.3e} > {batas:.0e} — pembacaan skrip yang salah.')
    return nilai


# ---------------------------------------------------------------------------------------------
# Flowmeter Ultrasonic (UFM): Totalizer dan Flowrate. Satu kode, dua peta sel.

def tanaka(t):
    """Densitas air (kg/L) rumus Tanaka — isi `PERHITUNGAN FC` baris densitas."""
    return 0.999974 * (1 - (((t - 3.983035) ** 2) * (t + 301.797)) / (522528.9 * (t + 69.34881)))


def kolom_sel(kol, r0, r1):
    return [f'{kol}{r}' for r in range(r0, r1 + 1)]


COMP_TOTALIZER = ['standar_ufm', 'resolusi_uut', 'suhu_fluida', 'pengulangan_standar',
                  'cross_sectional_area', 'velocity_profile', 'geometry_factor', 'drift_ufm']
COMP_FLOWRATE = ['standar_ufm', 'resolusi_uut', 'pengulangan_uut', 'suhu_fluida', 'pengulangan_standar',
                 'cross_sectional_area', 'velocity_profile', 'geometry_factor', 'drift_ufm']

# Peta sel per mode. `geo_offset`: baris blok geometri `PERHITUNGAN U95%` Flowrate satu baris di atas Totalizer.
PETA = {
    'totalizer': {
        'mode': 'totalizer',
        'komponen': COMP_TOTALIZER,
        'satuan_sel': 'G15', 'resolusi_sel': 'E16',
        'tabel_std': {'sheet': SK, 'baris': (10, 21), 'kol': ['D', 'E', 'F', 'G', 'H']},
        'geo_offset': 0,
        'k_cetak': 'Q26',
        'titik': [
            {
                'nama': 'titik1',
                'in_uut': [['D40'], ['D41'], ['D42']], 'in_std': kolom_sel('D', 51, 53),
                'in_awal': kolom_sel('D', 58, 60), 'in_akhir': kolom_sel('F', 58, 60),
                'uut_rata': 'D26', 'std_rata': 'D33', 'nearest': 'D34', 'koreksi': 'D35', 'simpel': 'D36',
                'stdev': 'D42', 'dens_awal': 'D59', 'dens_akhir': 'F59', 'dens_contoh': 'D56',
                'rho_ref': 'D64', 'rho_bersih': 'D65', 'std_terk': 'D66', 'deviasi': 'D67', 'rho_tambahan': [],
                'budget': 48, 'sums': 56, 'uc': 'J57', 'veff': 'J58', 'k': 'J59', 'U': 'J60', 'u95': 'K62',
                'sert': {'uut': 'D22', 'std': 'I22', 'koreksi': 'K22', 'u95_relatif': 'O22'},
            },
            {
                'nama': 'titik2',
                'in_uut': [['H40'], ['H41'], ['H42']], 'in_std': kolom_sel('H', 51, 53),
                'in_awal': kolom_sel('H', 58, 60), 'in_akhir': kolom_sel('I', 58, 60),
                'uut_rata': 'H26', 'std_rata': 'H33', 'nearest': 'H34', 'koreksi': 'H35', 'simpel': 'H36',
                'stdev': 'H42', 'dens_awal': 'H59', 'dens_akhir': 'I59', 'dens_contoh': 'H56',
                # `H64` = IFERROR(IF(AVERAGE(H44:K46)=0, AVERAGE(H59:K59), ...), AVERAGE(H59:K59)) mencaplok K59
                # (kolom titik 3), sedangkan `H65` = AVERAGE(H59:J59) bersih. Lihat B9B-2.
                'rho_ref': 'H64', 'rho_bersih': 'H65', 'std_terk': 'H66', 'deviasi': 'H67', 'rho_tambahan': ['K59'],
                'budget': 67, 'sums': 75, 'uc': 'J76', 'veff': 'J77', 'k': 'J78', 'U': 'J79', 'u95': 'K81',
                'sert': {'uut': 'D23', 'std': 'I23', 'koreksi': 'K23', 'u95_relatif': 'O23'},
            },
        ],
    },
    'flowrate': {
        'mode': 'flowrate',
        'komponen': COMP_FLOWRATE,
        'satuan_sel': 'G15', 'resolusi_sel': 'E16',
        'tabel_std': {'sheet': SK, 'baris': (10, 18), 'kol': ['Q', 'R', 'S', 'T', 'U']},
        'geo_offset': -1,
        'k_cetak': 'Q29',
        'titik': [
            {
                'nama': 'titik1',
                'in_uut': [['D38', 'E38', 'F38'], ['D39', 'E39', 'F39'], ['D40', 'E40', 'F40']],
                'in_std': kolom_sel('D', 49, 51),
                'in_awal': kolom_sel('D', 57, 59), 'in_akhir': kolom_sel('F', 57, 59),
                'rata_ulangan': ['H24', 'H25', 'H26'], 'sd_ulangan': ['Q24', 'Q25', 'Q26'], 'sd_maks': 'Q28',
                'uut_rata': 'D27', 'std_rata': 'D34', 'nearest': 'D35', 'koreksi': 'D36', 'simpel': 'D37',
                'stdev': 'D43', 'dens_awal': 'D60', 'dens_akhir': 'F60', 'dens_contoh': 'D57',
                'rho_ref': 'D65', 'rho_bersih': 'D66', 'std_terk': 'D67', 'deviasi': 'D68', 'rho_tambahan': [],
                'budget': 47, 'sums': 56, 'uc': 'J57', 'veff': 'J58', 'k': 'J59', 'U': 'J60', 'u95': 'K62',
                'sert': {'uut': 'E26', 'std': 'H26', 'koreksi': 'K26', 'u95_relatif': 'N26'},
            },
            {
                'nama': 'titik2',
                'in_uut': [['H38', 'I38', 'J38'], ['H39', 'I39', 'J39'], ['H40', 'I40', 'J40']],
                'in_std': kolom_sel('H', 49, 51),
                'in_awal': kolom_sel('H', 57, 59), 'in_akhir': kolom_sel('I', 57, 59),
                'rata_ulangan': ['L24', 'L25', 'L26'], 'sd_ulangan': ['R24', 'R25', 'R26'], 'sd_maks': 'R28',
                'uut_rata': 'I27', 'std_rata': 'I34', 'nearest': 'I35', 'koreksi': 'I36', 'simpel': 'I37',
                'stdev': 'I43', 'dens_awal': 'I60', 'dens_akhir': 'J60', 'dens_contoh': 'I57',
                'rho_ref': 'I65', 'rho_bersih': 'I66', 'std_terk': 'I67', 'deviasi': 'I68', 'rho_tambahan': [],
                'budget': 67, 'sums': 76, 'uc': 'J77', 'veff': 'J78', 'k': 'J79', 'U': 'J80', 'u95': 'K82',
                'sert': {'uut': 'E27', 'std': 'H27', 'koreksi': 'K27', 'u95_relatif': 'N27'},
            },
        ],
    },
}


def parse_pita(label):
    """`'10 - 78 L'` / `'190.6 - 519.4 Lpm'` -> (min, maks)."""
    m = re.match(r'\s*([\d.,]+)\s*-\s*([\d.,]+)', label)
    if not m:
        raise SystemExit(f'BERHENTI: label pita CMC tak terbaca: {label!r}')
    return float(m.group(1).replace(',', '.')), float(m.group(2).replace(',', '.'))


def geometri(s, peta):
    """Blok geometri `PERHITUNGAN U95%` (A dan u_A). Baris Flowrate = baris Totalizer + `geo_offset`."""
    o = peta['geo_offset']

    def a(kol, r):
        return f'{kol}{r + o}'

    g = {
        'u_caliper_mentah': s.sel(UB, a('D', 34)), 'u_caliper': s.sel(UB, a('D', 36)),
        'u_gauge_mentah': s.sel(UB, a('D', 38)), 'u_gauge': s.sel(UB, a('D', 40)),
        'pi': s.sel(UB, a('D', 41)),
        'tebal_rata': s.sel(UB, a('D', 42)), 'diameter_rata': s.sel(UB, a('D', 43)),
        'A': s.sel(UB, a('L', 35)), 'rumus_A': s.rumus(UB, a('L', 35)),
        'dA_per_d': s.sel(UB, a('L', 39)), 'u_dimensi': s.sel(UB, a('L', 40)),
        'u_A': s.sel(UB, a('L', 41)), 'rumus_u_A': s.rumus(UB, a('L', 41)),
        'pembagi_caliper': s.sel(UB, a('D', 35)), 'pembagi_gauge': s.sel(UB, a('D', 39)),
    }
    return g


def hitung_geometri(g, diameter, tebal):
    """A = (pi/4)(D - 2t)^2 ; u_A = (2A/(D-2t)) sqrt(u_cal^2 + 4 u_gauge^2) — rumus sel `L35`/`L39`/`L40`/`L41`."""
    d = sum(diameter) / len(diameter)
    t = sum(tebal) / len(tebal)
    pi = g['pi']['nilai']
    a = (pi / 4) * (d - 2 * t) ** 2
    da = (2 * a) / (d - 2 * t)
    ud = math.sqrt(g['u_caliper']['nilai'] ** 2 + 4 * g['u_gauge']['nilai'] ** 2)
    return {'tebal': t, 'diameter': d, 'A': a, 'dA_per_d': da, 'u_dimensi': ud, 'u_A': da * ud}


def pita_cmc(s):
    """Dua pita CMC `DATABASE!R5:S6` (label teks + persen of reading)."""
    hasil = []
    for baris in (5, 6):
        label = s.nilai(DB, f'R{baris}')
        if not isinstance(label, str):
            raise SystemExit(f'BERHENTI: {DB}!R{baris} bukan label teks pita.')
        lo, hi = parse_pita(label)
        hasil.append({
            'label': {'sel': f'{DB}!R{baris}', 'nilai': label},
            'persen': s.sel(DB, f'S{baris}'),
            'min': lo, 'maks': hi,
        })
    return hasil


def cari_pita(pita, uut):
    for p in pita:
        if p['min'] <= uut <= p['maks']:
            return p
    raise SystemExit(f'BERHENTI: UUT {uut} di luar kedua pita CMC.')


def baris_tabel(s, peta, nearest):
    t = peta['tabel_std']
    r0, r1 = t['baris']
    for r in range(r0, r1 + 1):
        v = s.n(t['sheet'], f"{t['kol'][0]}{r}", wajib=False)
        if v is not None and v == nearest:
            return r
    raise SystemExit(f'BERHENTI: standar terdekat {nearest} tidak ada di tabel standar.')


def hulu_titik(s, peta, tp, masukan_nilai):
    """Hitung ulang `PERHITUNGAN FC` dari masukan (rumus sel) dan kembalikan angkanya."""
    uut = masukan_nilai['uut']
    std = masukan_nilai['std']
    uut_flat = [x for b in uut for x in b]
    uut_rata = sum(uut_flat) / len(uut_flat)
    std_rata = sum(std) / len(std)
    if peta['mode'] == 'flowrate':
        rata_ul = [sum(b) / len(b) for b in uut]
        sd_ul = [statistics.stdev(b) for b in uut]
        sd_maks = max(sd_ul)
    else:
        rata_ul = [b[0] for b in uut]
        sd_ul = sd_maks = None
    return {
        'uut_rata': uut_rata, 'std_rata': std_rata, 'rata_ulangan': rata_ul, 'sd_ulangan': sd_ul, 'sd_maks': sd_maks,
        'selisih': [a - b for a, b in zip(std, rata_ul)],
    }


def rantai_komponen(h, e_ci_f_g):
    """(ui, ci, vi) per komponen -> agregat. Rumus sel J = H*I, K = J^2, L = K^2/G, uc = sqrt(sum K), veff = uc^4/sum L."""
    j = [e / f * ci for e, ci, f, _ in e_ci_f_g]
    kk = [x * x for x in j]
    ll = [k * k / g for k, (_, _, _, g) in zip(kk, e_ci_f_g)]
    uc = math.sqrt(sum(kk))
    veff = uc ** 4 / sum(ll)
    kfak = tinv(0.05, veff)
    return {'J': j, 'K': kk, 'L': ll, 'sum_J': sum(j), 'sum_K': sum(kk), 'sum_L': sum(ll),
            'uc': uc, 'veff': veff, 'k': kfak, 'U': uc * kfak}


def sel_cmc_kosong(s, tp):
    """Sel lain di dalam `MAX(...)` U95 sertifikat selain sel U: tempat CMC yang di master KOSONG (B9B-3)."""
    rumus = s.rumus(UB, tp['u95'])
    m = re.fullmatch(r'=MAX\(([A-Z]+)(\d+):([A-Z]+)(\d+)\)', rumus or '')
    if not m:
        raise SystemExit(f"BERHENTI: rumus U95 {UB}!{tp['u95']} bukan MAX(rentang): {rumus!r}")
    k0, r0, k1, r1 = m.group(1), int(m.group(2)), m.group(3), int(m.group(4))
    if len(k0) != 1 or len(k1) != 1:
        raise SystemExit(f'BERHENTI: rentang MAX kolom ganda tak didukung: {rumus}')
    hasil = []
    for kol in range(ord(k0), ord(k1) + 1):
        for r in range(r0, r1 + 1):
            sel = f'{chr(kol)}{r}'
            if sel != tp['U']:
                hasil.append(s.opsi(UB, sel))
    return hasil


def flowmeter(path, jenis):
    peta = PETA[jenis]
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)
    maks = 0.0

    # ---- konteks sesi
    satuan = s.teks(IN, peta['satuan_sel'])
    resolusi = s.sel(IN, peta['resolusi_sel'])
    pipa = s.deret(IN, ['E25', 'F25', 'G25'])
    tebal = s.deret(IN, ['E26', 'F26', 'G26'])
    g = geometri(s, peta)
    hg = hitung_geometri(g, pipa['nilai'], tebal['nilai'])
    for nama, ex, hit in (('tebal rata', g['tebal_rata']['nilai'], hg['tebal']), ('diameter rata', g['diameter_rata']['nilai'], hg['diameter']),
                          ('A', g['A']['nilai'], hg['A']), ('2A/(D-2t)', g['dA_per_d']['nilai'], hg['dA_per_d']),
                          ('u dimensi', g['u_dimensi']['nilai'], hg['u_dimensi']), ('u_A', g['u_A']['nilai'], hg['u_A'])):
        maks = max(maks, galat_bila_lebih(f'geometri {nama}', ukur(hit, ex), TOL_REKONSTRUKSI))

    # ---- suhu: sumber U95 kalibrator suhu dan Ut-water master
    suhu_u95 = {
        'yokogawa_u95': s.sel(UB, 'D24'), 'yokogawa_pembagi': s.sel(UB, 'D25'), 'yokogawa_u': s.sel(UB, 'D26'),
        'termokopel_u95': s.sel(UB, 'D28'), 'termokopel_pembagi': s.sel(UB, 'D29'), 'termokopel_u': s.sel(UB, 'D30'),
        'ut_water_selisih': s.opsi(UB, 'I24'), 'ut_water_pembagi': s.sel(UB, 'I25'), 'ut_water': s.sel(UB, 'I26'),
        'u_temperature': s.sel(UB, 'I28'),
        'rumus_ut_water_selisih': s.rumus(UB, 'I24'), 'rumus_u_temperature': s.rumus(UB, 'I28'),
    }
    ut_master = suhu_u95['ut_water_selisih']['nilai'] or 0.0
    u_temp_master = math.sqrt(suhu_u95['yokogawa_u']['nilai'] ** 2 + suhu_u95['termokopel_u']['nilai'] ** 2
                              + (ut_master / suhu_u95['ut_water_pembagi']['nilai']) ** 2)
    maks = max(maks, galat_bila_lebih('u_temperature master', ukur(u_temp_master, suhu_u95['u_temperature']['nilai']), TOL_REKONSTRUKSI))

    pita = pita_cmc(s)

    # ---- titik
    titik, semua_suhu = [], []
    mentah = []
    for tp in peta['titik']:
        masuk = {
            'uut': s.matriks(IN, tp['in_uut']),
            'std': s.deret(IN, tp['in_std']),
            'suhu_awal': s.deret(IN, tp['in_awal']),
            'suhu_akhir': s.deret(IN, tp['in_akhir']),
        }
        semua_suhu += masuk['suhu_awal']['nilai'] + masuk['suhu_akhir']['nilai']
        mentah.append(masuk)

    ut_water_app = (max(semua_suhu) - min(semua_suhu)) / (2 * math.sqrt(3))
    u_temp_app = math.sqrt(suhu_u95['yokogawa_u']['nilai'] ** 2 + suhu_u95['termokopel_u']['nilai'] ** 2 + ut_water_app ** 2)

    ulang_titik = []
    for tp, masuk in zip(peta['titik'], mentah):
        nilai = {k: v['nilai'] for k, v in masuk.items()}
        h = hulu_titik(s, peta, tp, nilai)

        hulu = {
            'uut_rata': s.sel(FC, tp['uut_rata']), 'std_rata': s.sel(FC, tp['std_rata']),
            'nearest': s.sel(FC, tp['nearest']), 'koreksi': s.sel(FC, tp['koreksi']),
            'std_terkoreksi_simpel': s.sel(FC, tp['simpel']), 'stdev_selisih': s.sel(FC, tp['stdev']),
            'dens_awal': s.sel(FC, tp['dens_awal']), 'dens_akhir': s.sel(FC, tp['dens_akhir']),
            'rho_ref': s.sel(FC, tp['rho_ref']), 'rho_bersih': s.sel(FC, tp['rho_bersih']),
            'std_terkoreksi': s.sel(FC, tp['std_terk']), 'deviasi': s.sel(FC, tp['deviasi']),
            'rumus_rho_ref': s.rumus(FC, tp['rho_ref']), 'rumus_rho_bersih': s.rumus(FC, tp['rho_bersih']),
            'rumus_std_terkoreksi': s.rumus(FC, tp['std_terk']), 'rumus_densitas_contoh': s.rumus(FC, tp['dens_contoh']),
            'rho_tambahan': [s.sel(FC, x) for x in tp['rho_tambahan']],
        }
        if peta['mode'] == 'flowrate':
            hulu['rata_ulangan'] = s.deret(FC, tp['rata_ulangan'])
            hulu['sd_ulangan'] = s.deret(FC, tp['sd_ulangan'])
            hulu['sd_maks'] = s.sel(FC, tp['sd_maks'])

        # rekonstruksi hulu
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} rata UUT", ukur(h['uut_rata'], hulu['uut_rata']['nilai']), TOL_REKONSTRUKSI))
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} rata standar", ukur(h['std_rata'], hulu['std_rata']['nilai']), TOL_REKONSTRUKSI))
        if peta['mode'] == 'flowrate':
            for i in range(3):
                maks = max(maks, galat_bila_lebih(f"{tp['nama']} rata ulangan {i}", ukur(h['rata_ulangan'][i], hulu['rata_ulangan']['nilai'][i]), TOL_REKONSTRUKSI))
                maks = max(maks, galat_bila_lebih(f"{tp['nama']} stdev ulangan {i}", ukur(h['sd_ulangan'][i], hulu['sd_ulangan']['nilai'][i]), TOL_REKONSTRUKSI))
            maks = max(maks, galat_bila_lebih(f"{tp['nama']} stdev maks", ukur(h['sd_maks'], hulu['sd_maks']['nilai']), TOL_REKONSTRUKSI))
        sd_selisih = statistics.stdev(h['selisih'])
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} stdev selisih", ukur(sd_selisih, hulu['stdev_selisih']['nilai']), TOL_REKONSTRUKSI))

        # baris tabel standar (nilai terdekat, koreksi, U)
        tbl = peta['tabel_std']
        r0, r1 = tbl['baris']
        kandidat = [s.n(tbl['sheet'], f"{tbl['kol'][0]}{r}", wajib=False) for r in range(r0, r1 + 1)]
        kandidat = [x for x in kandidat if x is not None]
        terdekat = min(kandidat, key=lambda x: abs(x - h['std_rata']))
        if terdekat != hulu['nearest']['nilai']:
            raise SystemExit(f"BERHENTI: {tp['nama']} standar terdekat {terdekat} != sel {hulu['nearest']['nilai']}.")
        rt = baris_tabel(s, peta, hulu['nearest']['nilai'])
        kt = tbl['kol']
        tabel = {
            'standard': s.sel(tbl['sheet'], f'{kt[0]}{rt}'), 'uut': s.sel(tbl['sheet'], f'{kt[1]}{rt}'),
            'koreksi': s.sel(tbl['sheet'], f'{kt[2]}{rt}'), 'persen_of_reading': s.sel(tbl['sheet'], f'{kt[3]}{rt}'),
            'u': s.sel(tbl['sheet'], f'{kt[4]}{rt}'),
        }
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} koreksi tabel", ukur(tabel['koreksi']['nilai'], hulu['koreksi']['nilai']), TOL_REKONSTRUKSI))
        simpel = h['std_rata'] + hulu['koreksi']['nilai']
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} std terkoreksi simpel", ukur(simpel, hulu['std_terkoreksi_simpel']['nilai']), TOL_REKONSTRUKSI))

        # densitas (Tanaka per suhu)
        d_awal = sum(tanaka(t) for t in nilai['suhu_awal']) / len(nilai['suhu_awal'])
        d_akhir = sum(tanaka(t) for t in nilai['suhu_akhir']) / len(nilai['suhu_akhir'])
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} densitas awal", ukur(d_awal, hulu['dens_awal']['nilai']), TOL_REKONSTRUKSI))
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} densitas akhir", ukur(d_akhir, hulu['dens_akhir']['nilai']), TOL_REKONSTRUKSI))
        rho_bersih = (hulu['dens_awal']['nilai'] + hulu['dens_akhir']['nilai']) / 2
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} rho bersih", ukur(rho_bersih, hulu['rho_bersih']['nilai']), TOL_REKONSTRUKSI))
        pembilang = [hulu['dens_awal']['nilai'], hulu['dens_akhir']['nilai']] + [x['nilai'] for x in hulu['rho_tambahan']]
        rho_ref_master = sum(pembilang) / len(pembilang)
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} rho ref master", ukur(rho_ref_master, hulu['rho_ref']['nilai']), TOL_REKONSTRUKSI))

        # std terkoreksi dan deviasi: master (rho_bersih / rho_ref) lawan aplikasi (rasio 1 karena densitas UUT kosong)
        std_terk_master = (rho_bersih / rho_ref_master) * h['std_rata'] + hulu['koreksi']['nilai']
        dev_master = std_terk_master - h['uut_rata']
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} std terkoreksi master", ukur(std_terk_master, hulu['std_terkoreksi']['nilai']), TOL_REKONSTRUKSI))
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} deviasi master", ukur(dev_master, hulu['deviasi']['nilai']), TOL_REKONSTRUKSI))
        std_terk_app = simpel
        dev_app = std_terk_app - h['uut_rata']

        # ---- budget: baca tiap baris, hitung ulang E dan I dari sel hulu (mode master), lalu mode aplikasi
        komp = []
        for i, nama in enumerate(peta['komponen']):
            r = tp['budget'] + i
            d = {'sumber': nama, 'baris': r}
            for kol in 'EFGHIJKL':
                d[kol] = s.sel(UB, f'{kol}{r}')
            d['rumus_E'] = s.rumus(UB, f'E{r}')
            d['rumus_I'] = s.rumus(UB, f'I{r}')
            komp.append(d)

        u_tab = tabel['u']['nilai']
        u_a = g['u_A']['nilai']
        a_luas = g['A']['nilai']

        def e_ci(nama, std_terk, rho, u_suhu):
            """(E, ci) komponen `nama` — rumus sel kolom E dan I master."""
            if nama == 'standar_ufm':
                return u_tab, 1.0
            if nama == 'resolusi_uut':
                return resolusi['nilai'] / 2, 1.0
            if nama == 'pengulangan_uut':
                return h['sd_maks'], 1.0
            if nama == 'suhu_fluida':
                return u_suhu, std_terk * 0.00021 / rho ** 2
            if nama == 'pengulangan_standar':
                return sd_selisih, 1.0
            if nama == 'cross_sectional_area':
                return u_a, simpel / a_luas
            if nama == 'velocity_profile':
                return 0.0011 * simpel, 1.0
            if nama == 'geometry_factor':
                return 0.003 * simpel, 1.0
            if nama == 'drift_ufm':
                return 0.01 * u_tab, 1.0
            raise SystemExit(f'komponen tak dikenal: {nama}')

        def susun(std_terk, rho, u_suhu):
            baris = []
            for d in komp:
                e, ci = e_ci(d['sumber'], std_terk, rho, u_suhu)
                baris.append((e, ci, d['F']['nilai'], d['G']['nilai']))
            return baris, rantai_komponen(h, baris)

        # master: Ut-water = 0 (sel kosong) dan std terkoreksi tercemar
        baris_m, agr_m = susun(std_terk_master, rho_bersih, u_temp_master)
        for d, (e, ci, f, gg) in zip(komp, baris_m):
            maks = max(maks, galat_bila_lebih(f"{tp['nama']} {d['sumber']} E", ukur(e, d['E']['nilai']), TOL_REKONSTRUKSI))
            maks = max(maks, galat_bila_lebih(f"{tp['nama']} {d['sumber']} ci", ukur(ci, d['I']['nilai']), TOL_REKONSTRUKSI))
        for kunci, sel_k in (('sum_J', 'J'), ('sum_K', 'K'), ('sum_L', 'L')):
            ag = s.sel(UB, f"{sel_k}{tp['sums']}")
            maks = max(maks, galat_bila_lebih(f"{tp['nama']} {kunci}", ukur(agr_m[kunci], ag['nilai']), TOL_REKONSTRUKSI))
        agregat = {
            'sum_J': s.sel(UB, f"J{tp['sums']}"), 'sum_K': s.sel(UB, f"K{tp['sums']}"), 'sum_L': s.sel(UB, f"L{tp['sums']}"),
            'uc': s.sel(UB, tp['uc']), 'veff': s.sel(UB, tp['veff']), 'k': s.sel(UB, tp['k']), 'U': s.sel(UB, tp['U']),
            'u95': s.sel(UB, tp['u95']), 'rumus_u95': s.rumus(UB, tp['u95']),
            'sel_cmc_kosong': sel_cmc_kosong(s, tp),
        }
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} uc", ukur(agr_m['uc'], agregat['uc']['nilai']), TOL_REKONSTRUKSI))
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} veff", ukur(agr_m['veff'], agregat['veff']['nilai']), TOL_REKONSTRUKSI))
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} k", abs(agr_m['k'] - agregat['k']['nilai']), TOL_REKONSTRUKSI_K))
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} U", ukur(agr_m['U'], agregat['U']['nilai']), TOL_REKONSTRUKSI_K))
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} U95 (tanpa CMC)", ukur(agr_m['U'], agregat['u95']['nilai']), TOL_REKONSTRUKSI_K))

        # sertifikat
        sert = {k: cetak(s, SE, v) for k, v in tp['sert'].items()}
        sert['rumus_u95_relatif'] = s.rumus(SE, tp['sert']['u95_relatif'])
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} koreksi cetak", ukur(sert['koreksi']['nilai'], hulu['deviasi']['nilai']), TOL_REKONSTRUKSI))
        persen_master = agr_m['U'] / h['uut_rata'] * 100
        maks = max(maks, galat_bila_lebih(f"{tp['nama']} %OR", ukur(persen_master, sert['u95_relatif']['nilai']), TOL_REKONSTRUKSI_K))

        # ---- hitung ulang dengan keputusan aplikasi (B9B-1 Ut-water, B9B-2 densitas bersih, B9B-3 lantai CMC)
        baris_a, agr_a = susun(std_terk_app, rho_bersih, u_temp_app)
        p = cari_pita(pita, h['uut_rata'])
        lantai = p['persen']['nilai'] / 100 * h['uut_rata']
        u95_a = max(agr_a['U'], lantai)
        persen_a = u95_a / h['uut_rata'] * 100
        fmt = {k: sert[k]['format'] for k in ('uut', 'std', 'koreksi', 'u95_relatif')}
        ulang = {
            'nama': tp['nama'],
            'std_terkoreksi': std_terk_app, 'deviasi': dev_app,
            'budget': [{'sumber': d['sumber'], 'u_mentah': e, 'pembagi': f, 'vi': gg, 'ci': ci, 'u': e / f}
                       for d, (e, ci, f, gg) in zip(komp, baris_a)],
            'uc': agr_a['uc'], 'veff': agr_a['veff'], 'k': agr_a['k'], 'U': agr_a['U'],
            'pita': {'label': p['label']['nilai'], 'persen': p['persen']['nilai']},
            'lantai_cmc': lantai, 'lantai_dipakai': u95_a > agr_a['U'], 'u95': u95_a, 'u95_persen_of_reading': persen_a,
            'cetak': {
                'uut': teks_excel(h['uut_rata'], fmt['uut']),
                'std': teks_excel(std_terk_app, fmt['std']),
                'koreksi': teks_excel(dev_app, fmt['koreksi']),
                'u95_relatif': teks_excel(persen_a, fmt['u95_relatif']),
                'k': teks_excel(agr_a['k'], sert_k_format(s, peta)),
            },
        }
        ulang_titik.append(ulang)

        titik.append({
            'nama': tp['nama'], 'masukan': masuk, 'hulu': hulu, 'tabel_standar': tabel,
            'budget': komp, 'agregat': agregat, 'sertifikat': sert,
        })

    k_cetak = cetak(s, SE, peta['k_cetak'])
    # k cetak = k titik 1 (docs/pertanyaan-lab-flowmeter.md bagian 14)
    maks = max(maks, galat_bila_lebih('k cetak', abs(k_cetak['nilai'] - titik[0]['agregat']['k']['nilai']), TOL_REKONSTRUKSI_K))

    # ---- satuan faktor cetak (S23 = 1) dan kode metode (teks teknis, tanpa identitas)
    cetak_info = {
        'faktor_satuan': s.sel(DB, 'S23' if jenis == 'totalizer' else 'S22'),
        'rumus_uut': s.rumus(SE, peta['titik'][0]['sert']['uut']),
        'rumus_std': s.rumus(SE, peta['titik'][0]['sert']['std']),
        # kode Instruksi Kerja yang tercetak di sertifikat master (B9B-M1: aplikasi mencetak kode lampiran Rev.4)
        'kode_metode': s.teks(SE, 'O12'),
    }

    hasil = {
        'sumber': {
            'berkas': os.path.basename(path),
            'sha256': sha,
            'dibuka': 'didekripsi di memori dengan sandi dari pemilik (SIDIK_MASTER_SANDI); tidak ada salinan terbuka-kunci',
        },
        'mode': peta['mode'],
        'konteks': {'satuan': satuan, 'resolusi': resolusi, 'diameter_pipa_mm': pipa, 'ketebalan_pipa_mm': tebal},
        'geometri': g,
        'suhu_u95': suhu_u95,
        'pita_cmc': pita,
        'titik': titik,
        'k_cetak': k_cetak,
        'cetak_info': cetak_info,
        'hitung_ulang': {
            'catatan': 'Rantai yang sama dengan rekonstruksi master, dengan tiga keputusan aplikasi: B9B-1 Ut-water = (maks-min)/(2 sqrt 3) '
                       'atas semua suhu titik yang dihitung (master: sel kosong -> 0); B9B-2 std terkoreksi tanpa rentang densitas yang '
                       'mencaplok kolom titik 3 (rasio densitas 1); B9B-3 U95 = max(U, CMC%*UUT/100) dengan pita DATABASE!S5:S6 '
                       '(master: CMC kosong, U95 = U). Dihitung dari sel master; BUKAN nilai master.',
            'ut_water': ut_water_app,
            'u_temperature': u_temp_app,
            'suhu_dipakai': semua_suhu,
            'titik': ulang_titik,
        },
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': maks,
            'catatan': 'geometri (A, u_A), u_temperature master, rata-rata, STDEV (selisih, ulangan), densitas Tanaka, rasio densitas master, '
                       'std terkoreksi master, E dan ci tiap komponen, J/K/L, uc, veff, k, U, U95 (tanpa lantai), %OR dihitung ulang dari sel hulunya dan '
                       'dibandingkan ke nilai-cache (master apa adanya, termasuk Ut-water = 0 dan rentang densitas tercemar). k dan U dibatasi 1e-9.',
        },
    }
    print(f'{jenis}: ok, {len(titik)} titik x {len(peta["komponen"])} komponen, rekonstruksi maks {maks:.2e}')
    return hasil


def sert_k_format(s, peta):
    return s.format(SE, peta['k_cetak'])


GENERATOR = {
    'flowmeter_totalizer': lambda path: flowmeter(path, 'totalizer'),
    'flowmeter_flowrate': lambda path: flowmeter(path, 'flowrate'),
}


def tulis(nama, kunci, isi):
    kepala = {
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-batch9b.py',
        '_catatan': 'Disalin dari nilai-cache workbook master (alamat sel di tiap nilai). Tanpa nama/alamat pelanggan, '
                    'nomor seri, nomor sertifikat, nomor order, atau nama teknisi. Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, nama), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, kunci: isi}, f, ensure_ascii=False, indent=2)
        f.write('\n')


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    sumber = sys.argv[1]
    pilihan = sys.argv[2:] or list(GENERATOR)
    os.makedirs(KELUAR, exist_ok=True)
    try:
        for kunci in pilihan:
            tulis(KELUARAN[kunci], 'workbook', GENERATOR[kunci](os.path.join(sumber, BERKAS[kunci])))
    except SandiTidakAda as e:
        raise SystemExit(f'BERHENTI: variabel lingkungan {e} tidak ada.')
    print('selesai:', KELUAR)


if __name__ == '__main__':
    main()
