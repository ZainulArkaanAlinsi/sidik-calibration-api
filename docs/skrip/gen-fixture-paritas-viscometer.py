"""Bangun tests/Fixtures/paritas/viscometer.json dari workbook master Viscometer.

Bahan uji PARITAS aplikasi-lawan-Excel untuk Viscometer (`tests/Feature/Paritas/ParitasViscometerTest.php`):
MASUKAN yang diketik di workbook dan NILAI tiap tahap hitungan Excel, masing-masing
dengan alamat sel sumbernya (`SHEET!SEL`), disalin apa adanya dari nilai-cache
workbook. Keluarannya BUKAN keluaran PHP dan tidak boleh disunting dengan tangan.
Helper disalin dari `gen-fixture-paritas-analitik-batch2.py` (berkas itu tidak diubah);
perbaikan: `Sumber.rumus` mengenali rumus array (`openpyxl.worksheet.formula.ArrayFormula`,
dibaca lewat `.text`), jadi sel seperti `PERHITUNGAN!H14` tercatat sebagai RUMUS, bukan konstanta.

## Aturan keras

- Sandi workbook HANYA dari variabel lingkungan `SIDIK_MASTER_SANDI`, dibaca ke
  memori. Tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak, tidak
  ditulis ke fixture, dan tidak dimasukkan ke pesan galat (hanya tipe galat).
- Fixture TIDAK memuat nama/alamat pelanggan, nomor sertifikat, nomor order,
  maupun nama teknisi: skrip hanya membaca sel angka/label alat yang disebut di bawah.
- Angka acuan = nilai-cache sel. Pengecualian, ditandai di fixture (`sumber`) dan dipakai
  HANYA untuk membuktikan penyebab satu selisih: (a) "skenario" = rumus sel dihitung ulang
  dengan satu masukan diganti nilai yang dipakai aplikasi; (b) rekonstruksi rantai dari sel
  dasar untuk memastikan pembacaan kami atas rumus benar.
- Sebelum menulis, skrip menghitung ulang interpolasi nilai standar dan rantai
  `PERHITUNGAN U95%` (komponen -> uc -> v_eff -> k -> U -> max(U; CMC)) dari sel dasarnya dan
  membandingkannya ke nilai-cache; selisih relatif terbesar dicatat di fixture
  (`rekonstruksi.selisih_relatif_maks_terhadap_cache`). Di atas 1e-11 skrip berhenti:
  berarti pembacaannya (bukan workbook) yang salah.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-viscometer.py <folder-Downloads>

`<folder-Downloads>` berisi `5. Viscometer 86068360 terbaru .xlsm`.
Dependensi: msoffcrypto-tool, openpyxl.
"""
import hashlib
import io
import json
import math
import os
import re
import sys
import warnings
from decimal import ROUND_HALF_UP, Decimal

warnings.filterwarnings('ignore')

AKAR = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')

TOL_REKONSTRUKSI = 1e-11
BERKAS = '5. Viscometer 86068360 terbaru .xlsm'

I, P, U, DB, S, TT = 'INPUT DATA', 'PERHITUNGAN', 'PERHITUNGAN U95%', 'DATABASE', 'SERTIFIKAT', 'Tabel Pengaruh Temperature'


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
        self.dipakai = set()

    def _catat(self, sheet, sel):
        self.dipakai.add((sheet, sel))

    def nilai(self, sheet, sel):
        self._catat(sheet, sel)
        return self.wv[sheet][sel].value

    def n(self, sheet, sel, wajib=True):
        v = angka(self.nilai(sheet, sel))
        if v is None and wajib:
            raise ValueError(f'{sheet}!{sel} bukan angka: {self.nilai(sheet, sel)!r}')
        return v

    def sel(self, sheet, sel, wajib=True):
        return {'sel': f'{sheet}!{sel}', 'nilai': self.n(sheet, sel, wajib)}

    def teks(self, sheet, sel):
        v = self.nilai(sheet, sel)
        return {'sel': f'{sheet}!{sel}', 'nilai': v if isinstance(v, str) else None}

    def opsional(self, sheet, sel):
        """Angka bila angka; bila sel berisi galat Excel (#DIV/0!, #N/A, ...) atau kosong, `galat` memuat teksnya."""
        v = self.nilai(sheet, sel)
        return {
            'sel': f'{sheet}!{sel}', 'nilai': angka(v),
            'galat': v if isinstance(v, str) else None,
        }

    def deret(self, sheet, sels):
        return {'sel': [f'{sheet}!{s}' for s in sels], 'nilai': [self.n(sheet, s) for s in sels]}

    def format(self, sheet, sel):
        return self.wf[sheet][sel].number_format

    def _mentah(self, sheet, sel):
        return self.wf[sheet][sel].value

    def rumus(self, sheet, sel):
        """Teks rumus sel. Rumus array (`ArrayFormula`) dibaca lewat `.text` dan tetap dihitung RUMUS."""
        self._catat(sheet, sel)
        v = self._mentah(sheet, sel)
        v = getattr(v, 'text', v)
        return v if isinstance(v, str) and v.startswith('=') else None

    def jenis(self, sheet, sel):
        """'array' | 'rumus' | 'konstanta' (sel kosong = konstanta)."""
        v = self._mentah(sheet, sel)
        if hasattr(v, 'text'):
            return 'array'
        return 'rumus' if isinstance(v, str) and v.startswith('=') else 'konstanta'

    def audit(self):
        """Seluruh sel yang dibaca, dipilah rumus / array / konstanta (bukti tidak ada rumus yang salah dicatat sebagai angka)."""
        per = {'rumus': [], 'array': [], 'konstanta': []}
        for sheet, sel in sorted(self.dipakai):
            per[self.jenis(sheet, sel)].append(f'{sheet}!{sel}')
        return {
            'jumlah_sel_dibaca': len(self.dipakai),
            'jumlah_rumus': len(per['rumus']),
            'sel_rumus_array': per['array'],
            'sel_konstanta': per['konstanta'],
        }


def teks_excel(nilai, fmt):
    """Teks yang ditampilkan Excel untuk `nilai` berformat `fmt` (0.000 / 0 / ...).

    Dibulatkan dulu ke 15 angka penting (presisi tampilan Excel), baru ke
    desimal format, setengah menjauhi nol. Tanda minus dipertahankan walau
    hasilnya nol (perilaku Excel). Ini EMULASI, bukan teks yang dibaca dari
    render Excel (lihat catatan P-5 di docs/paritas-micrometer-ph.md).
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
    teks = teks_excel(v, fmt)
    return {
        'sel': f'{sheet}!{sel}', 'nilai': v, 'format': fmt, 'teks': teks,
        # Nilai negatif yang membulat ke nol: Excel menampilkan `-0.00`.
        'nol_bertanda_minus': bool(v < 0 and not any(c in '123456789' for c in teks)),
    }


def rel(a, b):
    return abs(a - b) / max(abs(b), 1e-300) if b != 0 else abs(a - b)


# k master: dua bentuk. `tetap_2` = angka 2 diketik (blok 100 dan 1000 cP); `pendekatan_t` = rumus
# `((2.35746*1.099)+(veff*1.9599999))/veff` (blok 3000, 60000, 100000 cP) — bukan TINV.
K_PENDEKATAN_A = 2.35746 * 1.099
K_PENDEKATAN_B = 1.9599999


def k_master(mode, veff):
    if mode == 'tetap_2':
        return 2.0
    if mode == 'pendekatan_t':
        return (K_PENDEKATAN_A + veff * K_PENDEKATAN_B) / veff
    raise ValueError(mode)


def rantai(ui_ci_vi, mode):
    """uc, v_eff, k, U dari daftar (ui, ci, vi) — rumus sel `PERHITUNGAN U95%`."""
    aa = [(ui * ci) ** 2 for ui, ci, _ in ui_ci_vi]
    uc = math.sqrt(sum(aa))
    veff = uc ** 4 / sum(a ** 2 / vi for a, (_, _, vi) in zip(aa, ui_ci_vi))
    k = k_master(mode, veff)
    return {'uc': uc, 'veff': veff, 'k': k, 'u_hitung': uc * k}


KOL = dict(u='N', pembagi='Q', vi='S', ui='U', ci='X', uici='Z', kuadrat='AC', pangkat4='AG', agg='AC')
KOMP = ['ketidakpastian_standar', 'resolusi_alat', 'ketidakpastian_temperature', 'pengulangan_pembacaan']


def blok_budget(s, baris_awal, mode_k, ada_cmc=True):
    """Satu blok `PERHITUNGAN U95%` (satu titik): komponen + agregat, sel demi sel.

    Posisi baris agregat (relatif baris komponen pertama, n komponen):
    jumlah n, uc n+1, v_eff n+2, k n+3, U n+4, CMC n+5, U sertifikat n+6.
    Titik 3000 dan 100000 cP: sel CMC kosong (lab tidak mengklaim CMC di situ).
    """
    n = len(KOMP)
    komp = {}
    for j, nama in enumerate(KOMP):
        r = baris_awal + j
        komp[nama] = {
            'u_mentah': s.sel(U, f"{KOL['u']}{r}"), 'pembagi': s.sel(U, f"{KOL['pembagi']}{r}"),
            'vi': s.sel(U, f"{KOL['vi']}{r}"), 'ui': s.sel(U, f"{KOL['ui']}{r}"),
            'ci': s.sel(U, f"{KOL['ci']}{r}"), 'uici': s.sel(U, f"{KOL['uici']}{r}"),
            'uici_kuadrat': s.sel(U, f"{KOL['kuadrat']}{r}"), 'uici4_per_vi': s.sel(U, f"{KOL['pangkat4']}{r}"),
        }
    a = KOL['agg']
    agregat = {
        'jumlah_uici_kuadrat': s.sel(U, f'{a}{baris_awal + n}'),
        'sigma_uici4_per_vi': s.sel(U, f"{KOL['pangkat4']}{baris_awal + n}"),
        'uc': s.sel(U, f'{a}{baris_awal + n + 1}'),
        'veff': s.sel(U, f'{a}{baris_awal + n + 2}'),
        'k': s.sel(U, f'{a}{baris_awal + n + 3}'),
        'u_hitung': s.sel(U, f'{a}{baris_awal + n + 4}'),
        'cmc': s.sel(U, f'{a}{baris_awal + n + 5}') if ada_cmc else {'sel': f'{U}!{a}{baris_awal + n + 5}', 'nilai': None},
        'u_cetak': s.sel(U, f'{a}{baris_awal + n + 6}'),
        'mode_k': mode_k,
        'rumus_k': {'sel': f'{U}!{a}{baris_awal + n + 3}', 'rumus': s.rumus(U, f'{a}{baris_awal + n + 3}')},
    }
    rk = rantai([(komp[x]['ui']['nilai'], komp[x]['ci']['nilai'], komp[x]['vi']['nilai']) for x in KOMP], mode_k)
    cmc = agregat['cmc']['nilai'] or 0.0
    selisih = max(
        rel(rk['uc'], agregat['uc']['nilai']), rel(rk['veff'], agregat['veff']['nilai']),
        rel(rk['k'], agregat['k']['nilai']), rel(rk['u_hitung'], agregat['u_hitung']['nilai']),
        rel(max(rk['u_hitung'], cmc), agregat['u_cetak']['nilai']),
        # ui = U / pembagi; komponen pengulangan memakai SQRT(n) (sel menulis n = 5 lalu U/SQRT(Q)).
        max(min(rel(komp[x]['ui']['nilai'], komp[x]['u_mentah']['nilai'] / komp[x]['pembagi']['nilai']),
                rel(komp[x]['ui']['nilai'], komp[x]['u_mentah']['nilai'] / math.sqrt(komp[x]['pembagi']['nilai'])))
            for x in KOMP if komp[x]['pembagi']['nilai']),
    )
    return komp, agregat, selisih


def skenario(komp, agregat, mode_k, ganti, sumber):
    """Rumus sel `PERHITUNGAN U95%` dihitung ulang dengan komponen tertentu diganti.

    `ganti`: {nama_komponen: {'ui': ..., 'ci': ...}} (kunci yang diisi saja). Komponen lain
    memakai nilai-cache. Dipakai HANYA untuk membuktikan penyebab satu selisih.
    """
    daftar = []
    for x in KOMP:
        ui = ganti.get(x, {}).get('ui', komp[x]['ui']['nilai'])
        ci = ganti.get(x, {}).get('ci', komp[x]['ci']['nilai'])
        daftar.append((ui, ci, komp[x]['vi']['nilai']))
    r = rantai(daftar, mode_k)
    r['u_cetak'] = max(r['u_hitung'], agregat['cmc']['nilai'] or 0.0)
    r['ui_diganti'] = {x: g for x, g in ganti.items()}
    r['sumber'] = sumber
    return r


def interpolasi(suhu, titik_suhu, titik_nilai):
    """`FORECAST(x, OFFSET(y, MATCH(x, s, 1)-1, 0, 2), OFFSET(s, ...))`: garis lurus lewat dua titik yang mengapit x."""
    idx = max(i for i, t in enumerate(titik_suhu) if t <= suhu)
    x0, x1 = titik_suhu[idx], titik_suhu[idx + 1]
    y0, y1 = titik_nilai[idx], titik_nilai[idx + 1]
    return y0 + (suhu - x0) * (y1 - y0) / (x1 - x0)


def kondisi(s, awal, akhir, baris, kol, th_sel, sert):
    """Blok KONDISI LINGKUNGAN satu besaran (suhu atau RH), seperti sel PERHITUNGAN."""
    return {
        'masukan_diketik': {'awal': s.sel(I, awal), 'akhir': s.sel(I, akhir)},
        'excel_awal': s.sel(P, f"{kol['awal']}{baris}"),
        'excel_akhir': s.sel(P, f"{kol['akhir']}{baris}"),
        'average': s.sel(P, f"{kol['average']}{baris}"),
        'indexed_value': s.sel(P, f"{kol['indexed']}{baris}"),
        'rumus_indexed_value': {'sel': f"{P}!{kol['indexed']}{baris}", 'rumus': s.rumus(P, f"{kol['indexed']}{baris}"),
                                'jenis': s.jenis(P, f"{kol['indexed']}{baris}")},
        'koreksi': s.sel(P, f"{kol['koreksi']}{baris}"),
        'delta': s.sel(P, f"{kol['delta']}{baris}"),
        'u95_std_th': s.sel(P, f"{kol['u95_th']}{baris}"),
        'u95_sertifikat': s.sel(P, f"{kol['u95_sert']}{baris}"),
        'th_dipakai': s.teks(P, 'E16'),
        'nilai_cetak': s.sel(S, sert['nilai']), 'u95_cetak': s.sel(S, sert['u95']),
        'format_nilai_cetak': s.format(S, sert['nilai']), 'format_u95_cetak': s.format(S, sert['u95']),
    }


# Titik hidup (ada pembacaan): kolom INPUT DATA / PERHITUNGAN / blok U95% / baris SERTIFIKAT / MPE.
TITIK = [
    {'nama': '100 cP', 'nominal': 'G34', 'kb': 'G', 'ks': 'H', 'spindle': 'H42', 'rpm': 'G43', 'blok': 16, 'mode_k': 'tetap_2',
     'sert': 23, 'cmc': 'S5', 'ada_cmc': True, 'mpe': dict(tk='AC18', smc='AC19', fullscale='AD20', mpe='AD21'),
     'interp': dict(suhu='S24:S26', nilai='T24:T26', suhu_pakai='H29')},
    {'nama': '1000 cP', 'nominal': 'I34', 'kb': 'I', 'ks': 'J', 'spindle': 'J42', 'rpm': 'I43', 'blok': 35, 'mode_k': 'tetap_2',
     'sert': 24, 'cmc': 'S6', 'ada_cmc': True, 'mpe': dict(tk='AC25', smc='AC26', fullscale='AD27', mpe='AD38'),
     'interp': dict(suhu='W24:W26', nilai='X24:X26', suhu_pakai='J29')},
    {'nama': '3000 cP', 'nominal': 'K34', 'kb': 'K', 'ks': 'L', 'spindle': 'L42', 'rpm': 'K43', 'blok': 54, 'mode_k': 'pendekatan_t',
     'sert': 25, 'cmc': None, 'ada_cmc': False, 'mpe': dict(tk='AC42', smc='AC43', fullscale='AD44', mpe='AD45'),
     'interp': dict(suhu='S32:S34', nilai='T32:T34', suhu_pakai='L29')},
]


def sel_rentang(rng):
    """'S24:S26' -> ['S24', 'S25', 'S26'] (satu kolom)."""
    m = re.fullmatch(r'([A-Z]+)(\d+):([A-Z]+)(\d+)', rng)
    kol, a, b = m.group(1), int(m.group(2)), int(m.group(4))
    return [f'{kol}{r}' for r in range(a, b + 1)]


def viscometer(sumber_dir):
    sha, wf, wv = buka(os.path.join(sumber_dir, BERKAS))
    s = Sumber(wf, wv)
    maks = 0.0

    def cek(a, b):
        nonlocal maks
        maks = max(maks, rel(a, b))

    titik = []
    for t in TITIK:
        kb, ks = t['kb'], t['ks']
        komp, agg, sel_rk = blok_budget(s, t['blok'], t['mode_k'], t['ada_cmc'])
        maks = max(maks, sel_rk)

        suhu_sel = sel_rentang(t['interp']['suhu'])
        nilai_sel = sel_rentang(t['interp']['nilai'])
        tabel_suhu, tabel_nilai = s.deret(P, suhu_sel), s.deret(P, nilai_sel)
        suhu_interp = s.sel(P, t['interp']['suhu_pakai'])
        nilai_standar = s.sel(P, f'{kb}35')
        cek(interpolasi(suhu_interp['nilai'], tabel_suhu['nilai'], tabel_nilai['nilai']), nilai_standar['nilai'])
        # Sel tabel yang DIKETIK (bukan rumus) = tempelan, bukan salinan tabel `Tabel Pengaruh Temperature`.
        tempelan = [x for x in nilai_sel if s.jenis(P, x) == 'konstanta']

        baris = t['sert']
        mpe = {k: s.opsional(S, v) for k, v in t['mpe'].items()}
        entri = {
            'nama': t['nama'],
            'masukan': {
                'titik_ukur': s.sel(I, t['nominal']),
                'pembacaan_sesudah': s.deret(I, [f'{kb}{r}' for r in range(48, 53)]),
                'suhu_sesudah_c': s.deret(I, [f'{ks}{r}' for r in range(48, 53)]),
                'spindle_entri': s.opsional(I, t['spindle']),
                'rpm': s.opsional(I, t['rpm']),
            },
            'standar': {
                'nilai_standar': nilai_standar,
                'suhu_interpolasi_c': suhu_interp,
                'tabel_interpolasi': {'suhu_c': tabel_suhu, 'nilai_cp': tabel_nilai, 'sel_diketik_bukan_rumus': tempelan},
                'rata_rata_uut': s.sel(P, f'{kb}42'),
                'stdev_sampel': s.sel(P, f'{kb}44'),
                'koreksi_lembar_uut_minus_standar': s.sel(P, f'{kb}43'),
                'koreksi_cetak_standar_minus_uut': s.sel(S, f'O{baris}'),
            },
            'komponen': komp,
            'agregat': agg,
            'cmc_database': s.sel(DB, t['cmc']) if t['cmc'] else {'sel': None, 'nilai': None},
            'cetak': {
                'standar': cetak(s, S, f'C{baris}'), 'uut': cetak(s, S, f'I{baris}'),
                'koreksi': cetak(s, S, f'O{baris}'), 'u95': cetak(s, S, f'R{baris}'),
            },
            'mpe': mpe,
        }
        titik.append(entri)

    # ----- skenario: rumus sel dihitung ulang dengan satu masukan diganti nilai aplikasi -----
    t100, t1000, t3000 = titik
    # (1) Resolusi: master blok 1000 cP memakai INPUT DATA!E16 (diketik 1); aplikasi memakai resolusi alat (0,1).
    res_app = s.sel(U, 'K5')['nilai']
    t1000['dengan_resolusi_aplikasi'] = {
        'resolusi': res_app,
        **skenario(t1000['komponen'], t1000['agregat'], 'tetap_2',
                   {'resolusi_alat': {'ui': res_app * 0.5 / t1000['komponen']['resolusi_alat']['pembagi']['nilai']}},
                   f"rumus sel {U}!N36/U36: resolusi := {U}!K5 (0,1, resolusi alat di aplikasi) menggantikan {I}!E16 (1); komponen lain dari cache"),
    }
    # (2) u_persen larutan 100 cP: master N16 = 0,13 % x 99,65; aplikasi (master lama CSV) 0,17 %.
    u_persen_app = 0.17
    t100['dengan_u_persen_aplikasi'] = {
        'u_persen': u_persen_app,
        **skenario(t100['komponen'], t100['agregat'], 'tetap_2',
                   {'ketidakpastian_standar': {'ui': (u_persen_app / 100.0 * t100['masukan']['titik_ukur']['nilai'])
                                               / t100['komponen']['ketidakpastian_standar']['pembagi']['nilai']}},
                   'rumus sel PERHITUNGAN U95%!N16/U16: u_persen := 0,17 % (kolom u_persen master lama CSV di ViscometerSeeder) '
                   'menggantikan 0,13 % (Tabel Pengaruh Temperature!D41); komponen lain dari cache'),
    }
    # (3) k: master 3000 cP memakai pendekatan t-student (veff); aplikasi k=2 tetap (lampiran akreditasi LK-285-IDN).
    k2 = {**rantai([(t3000['komponen'][x]['ui']['nilai'], t3000['komponen'][x]['ci']['nilai'], t3000['komponen'][x]['vi']['nilai']) for x in KOMP], 'tetap_2')}
    t3000['dengan_k_dua'] = {**k2, 'u_cetak': k2['u_hitung'],
                             'sumber': f'rumus sel {U}!AC62 dengan AC61 := 2 (k tetap aplikasi); uc dan veff dari komponen cache'}
    # (4) nilai acuan 3000 cP: master memakai tabel DIKETIK (T33=3437, T34=1398); aplikasi memakai `Tabel Pengaruh
    #     Temperature` B91/B92 (3987, 1613), yang juga dipakai larutan 100 dan 1000 cP.
    tab_suhu = [s.n(TT, 'A90'), s.n(TT, 'A91'), s.n(TT, 'A92')]
    tab_nilai = [s.n(TT, 'B90'), s.n(TT, 'B91'), s.n(TT, 'B92')]
    std_resmi = interpolasi(t3000['standar']['suhu_interpolasi_c']['nilai'], tab_suhu, tab_nilai)
    t3000['dengan_tabel_resmi'] = {
        'tabel_suhu_c': {'sel': [f'{TT}!A90', f'{TT}!A91', f'{TT}!A92'], 'nilai': tab_suhu},
        'tabel_nilai_cp': {'sel': [f'{TT}!B90', f'{TT}!B91', f'{TT}!B92'], 'nilai': tab_nilai},
        'nilai_standar': std_resmi,
        'koreksi_standar_minus_uut': std_resmi - t3000['standar']['rata_rata_uut']['nilai'],
        'sumber': f'FORECAST sel {P}!K22 dengan T33/T34 := {TT}!B91/B92 (tabel resmi larutan 3000 cP)',
    }

    # ----- titik 60000 dan 100000 cP: master punya blok budget, tetapi tanpa pembacaan (hanya konstanta) -----
    tanpa_data = []
    for nama, nom, blok, sert, mpe_sel, cmc in [
        ('60000 cP', 'M34', 73, 26, dict(tk='AC51', smc='AC52', fullscale='AD53', mpe='AD54'), 'S7'),
        ('100000 cP', 'Q34', 92, 27, dict(tk='AC58', smc='AC59', fullscale='AD60', mpe='AD61'), None),
    ]:
        komp, agg, sel_rk = blok_budget(s, blok, 'pendekatan_t', ada_cmc=cmc is not None)
        maks = max(maks, sel_rk)
        tanpa_data.append({
            'nama': nama,
            'nominal': s.sel(I, nom),
            'komponen': komp, 'agregat': agg,
            'cmc_database': s.sel(DB, cmc) if cmc else {'sel': None, 'nilai': None},
            'cetak_u95': cetak(s, S, f'R{sert}'),
            'mpe': {k: s.opsional(S, v) for k, v in mpe_sel.items()},
            'rumus_ci_suhu': {'sel': f"{U}!X{blok + 2}", 'rumus': s.rumus(U, f'X{blok + 2}')},
        })

    kolom_env = dict(awal='E', akhir='F', average='G', indexed='H', koreksi='N', delta='M', u95_th='O', u95_sert='Q')
    kond = {
        'th': s.teks(I, 'AA10'),
        'suhu': kondisi(s, 'E22', 'F22', 14, kolom_env, None, sert={'nilai': 'T11', 'u95': 'W11'}),
        'kelembaban': kondisi(s, 'E23', 'F23', 15, kolom_env, None, sert={'nilai': 'T12', 'u95': 'W12'}),
        'rumus_u95_th_rh': {'sel': f'{P}!O15', 'rumus': s.rumus(P, 'O15')},
    }

    hasil = {
        'label': 'Viscometer (cP)',
        'berkas': BERKAS,
        'sha256_12': sha[:12],
        'masukan': {
            'alat': s.teks(I, 'E10'),
            'model_indeks': s.sel(I, 'J12'),
            'model_kode_badan': s.teks(I, 'AA57'),
            'model_kode_layar': s.teks(I, 'AA58'),
            'resolusi_diketik_blok_1000': s.sel(I, 'E16'),
            'suhu_ruang_c': {'awal': s.sel(I, 'E22'), 'akhir': s.sel(I, 'F22'), 'rata_rata': s.sel(I, 'H22')},
            'kelembaban': {'awal': s.sel(I, 'E23'), 'akhir': s.sel(I, 'F23')},
            'nominal_25c': {'100': s.sel(I, 'G34'), '1000': s.sel(I, 'I34'), '3000': s.sel(I, 'K34'),
                            '60000': s.sel(I, 'M34'), '100000': s.sel(I, 'Q34')},
        },
        'konstanta': {
            'resolusi_baca_blok_100': s.sel(U, 'K5'),
            'u95_termometer_c': s.sel(DB, 'V18'), 'u95_sensor_c': s.sel(DB, 'V19'),
            'pembagi_termometer_sensor': s.sel(U, 'Q11'),
            'u_temperature': s.sel(U, 'AE9'),
            'rumus_u_temperature': {'sel': f'{U}!AE9', 'rumus': s.rumus(U, 'AE9')},
            'rumus_ci_suhu_100': {'sel': f'{U}!X18', 'rumus': s.rumus(U, 'X18')},
            'rumus_ci_suhu_3000': {'sel': f'{U}!X56', 'rumus': s.rumus(U, 'X56')},
            'rumus_u_standar_100': {'sel': f'{U}!N16', 'rumus': s.rumus(U, 'N16')},
            'cmc': {'100': s.sel(DB, 'S5'), '1000': s.sel(DB, 'S6'), '60000': s.sel(DB, 'S7')},
            'k_cetak': cetak(s, S, 'U38'),
            'rumus_k_pendekatan': {'sel': f'{U}!AC61', 'rumus': s.rumus(U, 'AC61'),
                                   'a': K_PENDEKATAN_A, 'b': K_PENDEKATAN_B},
        },
        'titik': titik,
        'titik_tanpa_pembacaan': tanpa_data,
        'kondisi_lingkungan': kond,
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': maks,
            'catatan': 'interpolasi nilai standar (dua titik pengapit) dan komponen -> uc -> veff -> k (angka 2 / pendekatan t-student) '
                       '-> U -> max(U, CMC) dihitung ulang dari sel dasar',
        },
    }
    hasil['audit_sel'] = s.audit()
    if maks > TOL_REKONSTRUKSI:
        raise SystemExit(f'viscometer: rekonstruksi menyimpang dari cache ({maks:.3e}); berhenti.')
    print(f"viscometer: ok, rekonstruksi {maks:.2e}, {hasil['audit_sel']['jumlah_sel_dibaca']} sel "
          f"({hasil['audit_sel']['jumlah_rumus']} rumus, {len(hasil['audit_sel']['sel_rumus_array'])} array, "
          f"{len(hasil['audit_sel']['sel_konstanta'])} konstanta)")
    return hasil


def tulis(nama, kunci, isi):
    kepala = {
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-viscometer.py',
        '_catatan': 'Disalin dari nilai-cache workbook master (alamat sel di tiap nilai). Tanpa nama/alamat pelanggan, '
                    'nomor sertifikat, nomor order, atau nama teknisi. Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, nama), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, kunci: isi}, f, ensure_ascii=False, indent=2)
        f.write('\n')


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    os.makedirs(KELUAR, exist_ok=True)
    try:
        hasil = viscometer(sys.argv[1])
    except SandiTidakAda as e:
        raise SystemExit(f'BERHENTI: variabel lingkungan {e} tidak ada.')
    tulis('viscometer.json', 'workbook', hasil)
    print('selesai:', KELUAR)


if __name__ == '__main__':
    main()
