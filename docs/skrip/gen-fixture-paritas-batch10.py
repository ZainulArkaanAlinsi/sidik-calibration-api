"""Bangun fixture paritas batch 10: profil TURUNAN tanpa workbook sendiri.

Lima profil di registry tidak punya sampel master sendiri, tetapi workbook master keluarganya memuat pilihan jenis
alatnya:

- `BuretProfile`, `PipetUkurProfile` (turunan `GraduatedVolumetricGlasswareProfile`): workbook Graduated Volumetric
  Glassware 2026, pilihan `INPUT DATA!E6` (indeks `Type_Alat`) dan kapasitas `INPUT DATA!E15`.
- `FurnaceProfile`, `BathProfile`, `RefrigeratorProfile` (turunan `EnclosureProfileBase`): workbook Enclosure Constant
  Yokogawa dan Enclosure Recorder, pilihan `INPUT DATA!E5` (indeks `Tipe_Enclosure`).

Yang dibangun skrip ini, per workbook:

1. TUTUPAN KETERGANTUNGAN (forward closure) sel pilihan jenis dan kapasitas: semua sel rumus yang nilainya bisa berubah
   bila sel itu diubah, dari graf preseden statis seluruh rumus workbook (rujukan sel, rentang, lintas lembar, nama
   terdefinisi; tautan luar `[n]` dan nama `#REF!` dilewati). Ini bukti bahwa ganti jenis alat HANYA menyentuh sel di
   tutupan itu (CMC, U95 dilaporkan, label), dan seluruh rantai hitung lain (V20, budget, uc, U; sebaran suhu, budget
   enclosure) sama dengan sampel master yang sudah diadu di batch sebelumnya. Uji pelacak: tutupan sel masukan massa /
   pembacaan sensor wajib memuat sel U master (bukti pengurai benar-benar mengikuti rantai). Rumus OFFSET/INDIRECT
   dicatat; argumen statisnya tidak boleh berada di tutupan.
2. TABEL master yang dibaca sel di tutupan (`CMC_buret`, `CMC_pipetukur`, `CMC_gelasukur`, `Index_*`, `Type_Alat`,
   `Tipe_Enclosure`, `CMC_Enclosure`), dengan alamat sel.
3. SKENARIO: nilai sel tutupan bila pilihan jenis (dan kapasitas) diganti, dihitung dengan EMULASI rumus master yang
   teksnya dikunci di fixture (`INDEX/MATCH(MIN(ABS()))`, `VLOOKUP(...,0)`, `MAX`, rujukan langsung) atas nilai-cache
   sel di luar tutupan. BUKAN hasil hitung ulang Excel. Skenario kendali (jenis dan kapasitas sampel) wajib sama dengan
   nilai-cache; bila tidak, skrip berhenti.

## Aturan keras

- Sandi workbook HANYA dari env `SIDIK_MASTER_SANDI` (lewat `buka` dari gen-fixture-paritas-viscometer.py), dibuka di
  memori; tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak dan tidak ditulis.
- Fixture tidak memuat nama/alamat pelanggan, merk/seri alat, nomor sertifikat/order, tanggal, atau nama teknisi. Teks
  yang ditulis hanya teks rumus sel di tutupan dan label jenis alat dari tabel DATABASE.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch10.py "C:\\Users\\<user>\\Downloads"

Workbook Graduated dicari di folder itu, dua Enclosure di subfolder `suhu`. Dependensi: msoffcrypto-tool, openpyxl.
"""
import hashlib
import importlib.util
import json
import math
import os
import re
import sys

from openpyxl.utils import column_index_from_string as ci
from openpyxl.utils import get_column_letter as gl

BASE = os.path.dirname(os.path.abspath(__file__))
_spec = importlib.util.spec_from_file_location('gen_visko', os.path.join(BASE, 'gen-fixture-paritas-viscometer.py'))
_g = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_g)
buka, teks_excel = _g.buka, _g.teks_excel

AKAR = os.path.dirname(os.path.dirname(BASE))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')

BERKAS_GRADUATED = '(New) Master Olah Data_Graduated Volumetric Glassware _ 2026.xlsm'
BERKAS_ENCLOSURE = {
    'yokogawa': os.path.join('suhu', 'Master Olah Data_Suhu_Enclosure_Constant Yokogawa.xlsm'),
    'recorder': os.path.join('suhu', 'Master Olah Data_Suhu_Enclosure_Recorder.xlsm'),
}

# ---------------------------------------------------------------------------------------------- graf preseden

_STR = re.compile(r'"(?:[^"]|"")*"')
_REF = re.compile(
    r"(?<![A-Za-z0-9_\.\]])(?:(?:'((?:[^']|'')+)'|([A-Za-z_][A-Za-z0-9_\.]*))!)?"
    r"\$?([A-Z]{1,3})\$?(\d+)(?::\$?([A-Z]{1,3})\$?(\d+))?(?![A-Za-z0-9_\(])"
)
_NAMA = re.compile(r"(?<![A-Za-z0-9_\.!'\$])([A-Za-z_][A-Za-z0-9_\.]*)(?![A-Za-z0-9_\(!])")
_KOLOM_UTUH = re.compile(r"(?<![A-Za-z0-9_])\$?[A-Z]{1,3}:\$?[A-Z]{1,3}(?![0-9A-Za-z])")
_DINAMIS = re.compile(r'\b(INDIRECT|OFFSET)\s*\(', re.I)


def rumus_sel(c):
    v = getattr(c.value, 'text', c.value)
    return v if isinstance(v, str) and v.startswith('=') else None


def _rentang(sheet, c1, r1, c2, r2):
    return [(sheet, f'{gl(c)}{r}') for c in range(ci(c1), ci(c2) + 1) for r in range(int(r1), int(r2) + 1)]


def _rujukan_nama(teks):
    m = re.fullmatch(
        r"(?:'((?:[^']|'')+)'|([A-Za-z_][A-Za-z0-9_\.]*))!\$?([A-Z]{1,3})\$?(\d+)(?::\$?([A-Z]{1,3})\$?(\d+))?",
        teks.strip(),
    )
    if not m:
        return None
    sh = (m.group(1) or m.group(2)).replace("''", "'")
    return sh, _rentang(sh, m.group(3), m.group(4), m.group(5) or m.group(3), m.group(6) or m.group(4))


class Graf:
    """Graf preseden statis seluruh rumus workbook."""

    def __init__(self, wf):
        self.wf = wf
        self.nama = {n: d.attr_text for n, d in wf.defined_names.items()}
        self.rumus, self.dependen, self.dinamis, self.kolom_utuh = {}, {}, {}, []
        self.preseden = {}
        for ws in wf.worksheets:
            for row in ws.iter_rows():
                for c in row:
                    f = rumus_sel(c)
                    if f is None:
                        continue
                    kunci = (ws.title, c.coordinate)
                    self.rumus[kunci] = f
                    pre = self._preseden(ws.title, f, kunci)
                    self.preseden[kunci] = pre
                    for p in pre:
                        self.dependen.setdefault(p, set()).add(kunci)

    def _preseden(self, sheet, f, kunci):
        f2 = _STR.sub('""', f)
        if _DINAMIS.search(f2):
            self.dinamis.setdefault(sheet, []).append(kunci)
        if _KOLOM_UTUH.search(f2):
            self.kolom_utuh.append(f'{sheet}!{kunci[1]}')
        out = set()
        for m in _REF.finditer(f2):
            sh = m.group(1) or m.group(2)
            if sh is not None:
                sh = sh.replace("''", "'")
                if sh.startswith('['):
                    continue
            else:
                sh = sheet
            if sh not in self.wf.sheetnames:
                continue
            out.update(_rentang(sh, m.group(3), m.group(4), m.group(5) or m.group(3), m.group(6) or m.group(4)))
        for m in _NAMA.finditer(_REF.sub(' ', f2)):
            t = self.nama.get(m.group(1))
            if t is None or '[' in t or '#REF' in t:
                continue
            for bagian in t.split(','):
                r = _rujukan_nama(bagian)
                if r:
                    out.update(r[1])
        return out

    def tutupan(self, akar):
        dilihat, antre = set(), [tuple(a.split('!')) for a in akar]
        while antre:
            x = antre.pop()
            for d in self.dependen.get(x, ()):
                if d not in dilihat:
                    dilihat.add(d)
                    antre.append(d)
        return dilihat

    def rentang_nama(self, nama):
        sh, sel = _rujukan_nama(self.nama[nama])
        return sh, sel


def alamat(k):
    return f'{k[0]}!{k[1]}'


def daftar_tutupan(graf, tutup):
    return [{'sel': alamat(k), 'rumus': graf.rumus[k]} for k in sorted(tutup, key=lambda k: (k[0], ci(re.match(r'[A-Z]+', k[1]).group(0)), int(re.search(r'\d+', k[1]).group(0))))]


def cek_dinamis(graf, tutup, akar):
    """OFFSET/INDIRECT: sel itu dan preseden statisnya tidak boleh di tutupan, dan tidak boleh di jalur ke sel U."""
    catatan = {}
    for sheet, sel in graf.dinamis.items():
        for k in sel:
            if k in tutup or graf.preseden[k] & (tutup | {tuple(a.split('!')) for a in akar}):
                raise SystemExit(f'BERHENTI: rumus dinamis {alamat(k)} bergantung pada sel pilihan; tutupan statis tidak cukup.')
        catatan[sheet] = len(sel)
    return catatan


# ---------------------------------------------------------------------------------------------- pembaca nilai

class Nilai:
    def __init__(self, wv):
        self.wv = wv

    def __call__(self, sheet, sel):
        return self.wv[sheet][sel].value


def angka(v):
    return float(v) if isinstance(v, (int, float)) and not isinstance(v, bool) else None


def sha256(path):
    with open(path, 'rb') as f:
        return hashlib.sha256(f.read()).hexdigest()


# ---------------------------------------------------------------------------------------------- Graduated

U95G = 'PERHITUNGAN U95%'


def graduated(folder):
    path = os.path.join(folder, BERKAS_GRADUATED)
    sha, wf, wv = buka(path)
    v = Nilai(wv)
    graf = Graf(wf)

    akar_jenis, akar_kap = 'INPUT DATA!E6', 'INPUT DATA!E15'
    t_jenis, t_kap = graf.tutupan([akar_jenis]), graf.tutupan([akar_kap])
    tutup = t_jenis | t_kap

    harap = {
        (U95G, 'B49'), (U95G, 'J49'), (U95G, 'J50'), (U95G, 'F33'), (U95G, 'C33'), ('INPUT DATA', 'Y15'),
        ('PERHITUNGAN', 'E8'), ('SERTIFIKAT', 'F11'), ('SERTIFIKAT', 'Q26'),
    }
    if tutup != harap:
        raise SystemExit(f'BERHENTI: tutupan Graduated berubah: {sorted(alamat(k) for k in tutup ^ harap)}')
    # `PERHITUNGAN!E8` (kapasitas) tidak punya dependen rumus: dicek ulang.
    if graf.dependen.get(('PERHITUNGAN', 'E8')):
        raise SystemExit('BERHENTI: PERHITUNGAN!E8 punya dependen.')

    # Uji pelacak: massa isi titik 1 ulangan 1 (INPUT DATA!H38) harus sampai ke U master (I48) dan U95 (J50).
    pelacak = graf.tutupan(['INPUT DATA!H38'])
    for k in [(U95G, 'I48'), (U95G, 'J50'), ('SERTIFIKAT', 'Q26')]:
        if k not in pelacak:
            raise SystemExit(f'BERHENTI: pelacak tidak sampai ke {alamat(k)}.')

    dinamis = cek_dinamis(graf, tutup, [akar_jenis, akar_kap])

    # Tabel pilihan jenis dan CMC.
    sh, sel = graf.rentang_nama('Type_Alat')
    type_alat = []
    kol = sorted({s[1].rstrip('0123456789') for s in sel}, key=ci)
    baris = sorted({int(re.search(r'\d+', s[1]).group(0)) for s in sel})
    for b in baris:
        no, nama = v(sh, f'{kol[0]}{b}'), v(sh, f'{kol[1]}{b}')
        if no is None:
            continue
        type_alat.append({'sel_no': f'{sh}!{kol[0]}{b}', 'no': int(no), 'sel_nama': f'{sh}!{kol[1]}{b}', 'nama': nama})

    b49, j49 = graf.rumus[(U95G, 'B49')], graf.rumus[(U95G, 'J49')]
    nama_index = dict(re.findall(r'F33="([^"]+)",INDEX\((\w+),', b49))
    nama_cmc = dict(re.findall(r'F33="([^"]+)",VLOOKUP\(B49,(\w+),2,0\)', j49))
    if set(nama_index) != set(nama_cmc) or set(nama_index) != {t['nama'] for t in type_alat}:
        raise SystemExit('BERHENTI: cabang IF B49/J49 tidak sama dengan Type_Alat.')
    for jenis, nama in nama_index.items():
        if f'INDEX({nama},MATCH(MIN(ABS({nama}-C33)),ABS({nama}-C33),0))' not in b49:
            raise SystemExit(f'BERHENTI: bentuk B49 untuk {jenis} tidak dikenal.')

    tabel = {}
    for jenis in ['Gelas Ukur', 'Buret', 'Pipet Ukur']:
        shi, seli = graf.rentang_nama(nama_index[jenis])
        shc, selc = graf.rentang_nama(nama_cmc[jenis])
        kolc = sorted({s[1].rstrip('0123456789') for s in selc}, key=ci)
        index = [{'sel': f'{shi}!{s}', 'nilai': angka(v(shi, s))} for _, s in seli]
        cmc = []
        for b in sorted({int(re.search(r'\d+', s[1]).group(0)) for s in selc}):
            n, c = v(shc, f'{kolc[0]}{b}'), v(shc, f'{kolc[1]}{b}')
            cmc.append({'sel_nominal': f'{shc}!{kolc[0]}{b}', 'nominal': angka(n), 'sel_cmc': f'{shc}!{kolc[1]}{b}', 'cmc': angka(c)})
        tabel[jenis] = {
            'nama_index': nama_index[jenis], 'rentang_index': graf.nama[nama_index[jenis]],
            'nama_cmc': nama_cmc[jenis], 'rentang_cmc': graf.nama[nama_cmc[jenis]],
            'index': index, 'cmc': cmc,
        }

    i48 = v(U95G, 'I48')
    fmt_q26 = wf['SERTIFIKAT']['Q26'].number_format

    def emulasi(jenis, kapasitas):
        t = tabel[jenis]
        # Sel kosong di rentang Index dibaca 0 oleh aritmetika array Excel (ABS(kosong - C33) = C33).
        jarak = [abs((x['nilai'] or 0.0) - kapasitas) for x in t['index']]
        i = jarak.index(min(jarak))
        b = t['index'][i]['nilai']
        hasil = {'b49': {'sel_terpilih': t['index'][i]['sel'], 'nilai': b, 'kosong': b is None}}
        cocok = [r for r in t['cmc'] if b is not None and r['nominal'] is not None and r['nominal'] == b]
        if not cocok:
            hasil.update({'j49': {'nilai': None, 'galat': '#N/A'}, 'j50': {'nilai': None, 'galat': '#N/A'},
                          'q26': {'nilai': None, 'galat': '#N/A', 'teks': '#N/A'}})
            return hasil
        cmc = cocok[0]['cmc']
        j50 = max(i48, cmc)
        hasil.update({
            'j49': {'sel_tabel': cocok[0]['sel_cmc'], 'nilai': cmc, 'galat': None},
            'j50': {'nilai': j50, 'galat': None, 'pemenang': 'I48' if i48 >= cmc else 'J49'},
            'q26': {'nilai': j50, 'galat': None, 'teks': teks_excel(j50, fmt_q26)},
        })
        return hasil

    # Kendali: jenis dan kapasitas sampel = nilai-cache.
    jenis_cache, kap_cache = v('INPUT DATA', 'Y15'), angka(v('INPUT DATA', 'E15'))
    k = emulasi(jenis_cache, kap_cache)
    for nama, sel in [('b49', 'B49'), ('j49', 'J49'), ('j50', 'J50')]:
        if k[nama]['nilai'] != angka(v(U95G, sel)):
            raise SystemExit(f'BERHENTI: emulasi kendali {sel} = {k[nama]["nilai"]!r}, cache {v(U95G, sel)!r}.')
    if k['q26']['nilai'] != angka(v('SERTIFIKAT', 'Q26')):
        raise SystemExit('BERHENTI: emulasi kendali Q26 beda dari cache.')

    kapasitas = {
        'Buret': [25.0, 50.0, 30.0, 37.5, 40.0, 100.0, 10.0],
        'Pipet Ukur': [1.0, 2.0, 5.0, 10.0, 25.0, 1.5, 3.5, 7.5, 50.0],
    }
    skenario = []
    for jenis, daftar in kapasitas.items():
        no = next(t['no'] for t in type_alat if t['nama'] == jenis)
        for kap in daftar:
            skenario.append({'jenis': jenis, 'no_type_alat': no, 'kapasitas_ml': kap, **emulasi(jenis, kap)})

    return {
        'workbook': {'berkas': BERKAS_GRADUATED, 'sha256': sha},
        'jumlah_rumus': len(graf.rumus),
        'rumus_dinamis_per_lembar': dinamis,
        'referensi_kolom_utuh': graf.kolom_utuh,
        'akar': {'jenis': akar_jenis, 'kapasitas': akar_kap},
        'tutupan': {'jenis': daftar_tutupan(graf, t_jenis), 'kapasitas': daftar_tutupan(graf, t_kap)},
        'pelacak': {'akar': 'INPUT DATA!H38', 'jumlah_dependen': len(pelacak),
                    'memuat': [alamat(x) for x in [(U95G, 'I48'), (U95G, 'J50'), ('SERTIFIKAT', 'Q26')]]},
        'type_alat': type_alat,
        'rumus': {'B49': b49, 'J49': j49, 'J50': graf.rumus[(U95G, 'J50')], 'Q26': graf.rumus[('SERTIFIKAT', 'Q26')],
                  'Y15': graf.rumus[('INPUT DATA', 'Y15')]},
        'tabel': tabel,
        'cache': {
            'jenis': {'sel': 'INPUT DATA!Y15', 'nilai': jenis_cache},
            'no_type_alat': {'sel': akar_jenis, 'nilai': angka(v('INPUT DATA', 'E6'))},
            'kapasitas_ml': {'sel': akar_kap, 'nilai': kap_cache},
            'b49': {'sel': f'{U95G}!B49', 'nilai': angka(v(U95G, 'B49'))},
            'i48': {'sel': f'{U95G}!I48', 'nilai': i48},
            'j49': {'sel': f'{U95G}!J49', 'nilai': angka(v(U95G, 'J49'))},
            'j50': {'sel': f'{U95G}!J50', 'nilai': angka(v(U95G, 'J50'))},
            'q26': {'sel': 'SERTIFIKAT!Q26', 'nilai': angka(v('SERTIFIKAT', 'Q26')), 'format': fmt_q26,
                    'teks': teks_excel(angka(v('SERTIFIKAT', 'Q26')), fmt_q26)},
        },
        'skenario': skenario,
    }


# ---------------------------------------------------------------------------------------------- Enclosure

U95E = 'PERHITUNGAN U95%'

# Blok set point yang dipakai sampel (sama dengan tests/Fixtures/paritas/enclosure.json): sel U, CMC, dilaporkan, cetak.
BLOK = {
    'yokogawa': [('AC38', 'AC39', 'AC40', 'U25'), ('AC64', 'AC65', 'AC66', 'U27'), ('AC90', 'AC91', 'AC92', 'U29'),
                 ('AC116', 'AC117', 'AC118', 'U31')],
    'recorder': [('AC37', 'AC38', 'AC39', 'U25'), ('AC58', 'AC59', 'AC60', 'U27'), ('AC79', 'AC80', 'AC81', 'U29')],
}
# Set point kosong di sampel (#DIV/0!), di tutupan tetapi tidak diadu.
BLOK_KOSONG = {'yokogawa': [('AC143', 'AC144', 'U33'), ('AC169', 'AC170', 'U35')], 'recorder': []}


def enclosure(folder, kode):
    path = os.path.join(folder, BERKAS_ENCLOSURE[kode])
    sha, wf, wv = buka(path)
    v = Nilai(wv)
    graf = Graf(wf)

    akar = 'INPUT DATA!E5'
    tutup = graf.tutupan([akar])

    harap = {('INPUT DATA', 'X7')}
    for u, c, d, s in BLOK[kode]:
        harap |= {(U95E, c), (U95E, d), ('SERTIFIKAT', s)}
    for c, d, s in BLOK_KOSONG[kode]:
        harap |= {(U95E, c), (U95E, d), ('SERTIFIKAT', s)}
    label = {k for k in tutup if k[0] == U95E and re.fullmatch(r'U\d+', k[1])}
    for k in label:
        if not re.fullmatch(r"=(?:'INPUT DATA'!X7|U\d+)", graf.rumus[k]):
            raise SystemExit(f'BERHENTI: sel label {alamat(k)} bukan rujukan langsung.')
    if tutup != harap | label:
        raise SystemExit(f'BERHENTI: tutupan Enclosure {kode} berubah: {sorted(alamat(k) for k in tutup ^ (harap | label))}')
    # Label hanya dibaca label lain atau rumus CMC (`$U$21`); tidak ada angka lain yang bergantung padanya.
    for k in label:
        for d in graf.dependen.get(k, ()):
            if d not in label and not (k == (U95E, 'U21') and graf.rumus[d] == '=VLOOKUP($U$21,CMC_Enclosure,2,0)'):
                raise SystemExit(f'BERHENTI: label {alamat(k)} dibaca {alamat(d)}.')

    # Uji pelacak: pembacaan sensor pertama SP1 (INPUT DATA!D40) harus sampai ke U dan U95 dilaporkan SP1.
    u1, _, d1, s1 = BLOK[kode][0]
    pelacak = graf.tutupan(['INPUT DATA!D40'])
    for k in [(U95E, u1), (U95E, d1), ('SERTIFIKAT', s1)]:
        if k not in pelacak:
            raise SystemExit(f'BERHENTI: pelacak {kode} tidak sampai ke {alamat(k)}.')

    dinamis = cek_dinamis(graf, tutup, [akar])

    x7 = graf.rumus[('INPUT DATA', 'X7')]
    if x7 != '=_xlfn.IFNA(VLOOKUP(E5,Tipe_Enclosure,2,0),"")':
        raise SystemExit(f'BERHENTI: rumus X7 {kode} berubah.')
    sh_t, sel_t = graf.rentang_nama('Tipe_Enclosure')
    sh_c, sel_c = graf.rentang_nama('CMC_Enclosure')
    kol_t = sorted({s[1].rstrip('0123456789') for s in sel_t}, key=ci)
    kol_c = sorted({s[1].rstrip('0123456789') for s in sel_c}, key=ci)
    tipe = []
    for b in sorted({int(re.search(r'\d+', s[1]).group(0)) for s in sel_t}):
        no, nama = v(sh_t, f'{kol_t[0]}{b}'), v(sh_t, f'{kol_t[1]}{b}')
        if angka(no) is None:
            continue
        tipe.append({'sel_no': f'{sh_t}!{kol_t[0]}{b}', 'no': int(no), 'sel_nama': f'{sh_t}!{kol_t[1]}{b}', 'nama': nama})
    cmc = []
    for b in sorted({int(re.search(r'\d+', s[1]).group(0)) for s in sel_c}):
        nama, nilai = v(sh_c, f'{kol_c[0]}{b}'), v(sh_c, f'{kol_c[1]}{b}')
        if nama is None:
            continue
        cmc.append({'sel_nama': f'{sh_c}!{kol_c[0]}{b}', 'nama': nama, 'sel_cmc': f'{sh_c}!{kol_c[1]}{b}', 'cmc': angka(nilai)})

    blok = []
    for i, (u, c, d, s) in enumerate(BLOK[kode]):
        if graf.rumus[(U95E, c)] != '=VLOOKUP($U$21,CMC_Enclosure,2,0)':
            raise SystemExit(f'BERHENTI: rumus CMC {c} {kode} berubah.')
        m = re.fullmatch(r'=MAX\(([A-Z]+)(\d+):([A-Z]+)(\d+)\)', graf.rumus[(U95E, d)])
        if not m:
            raise SystemExit(f'BERHENTI: rumus dilaporkan {d} {kode} bukan MAX(rentang).')
        rentang = _rentang(U95E, *m.groups())
        if (U95E, u) not in rentang or (U95E, c) not in rentang:
            raise SystemExit(f'BERHENTI: rentang MAX {d} tidak memuat U dan CMC.')
        lain = [{'sel': alamat(k), 'nilai': angka(v(*k))} for k in rentang if k != (U95E, c) and angka(v(*k)) is not None]
        if [x['sel'] for x in lain] != [f'{U95E}!{u}']:
            raise SystemExit(f'BERHENTI: rentang MAX {d} memuat angka selain U: {lain}')
        if graf.rumus[('SERTIFIKAT', s)] != f"='{U95E}'!{d}":
            raise SystemExit(f'BERHENTI: SERTIFIKAT!{s} bukan rujukan langsung ke {d}.')
        fmt = wf['SERTIFIKAT'][s].number_format
        blok.append({
            'set_point_ke': i + 1,
            'u': {'sel': f'{U95E}!{u}', 'nilai': angka(v(U95E, u))},
            'cmc': {'sel': f'{U95E}!{c}', 'nilai': angka(v(U95E, c)), 'rumus': graf.rumus[(U95E, c)]},
            'dilaporkan': {'sel': f'{U95E}!{d}', 'nilai': angka(v(U95E, d)), 'rumus': graf.rumus[(U95E, d)]},
            'cetak': {'sel': f'SERTIFIKAT!{s}', 'nilai': angka(v('SERTIFIKAT', s)), 'format': fmt,
                      'teks': teks_excel(angka(v('SERTIFIKAT', s)), fmt)},
        })

    def emulasi(no):
        cocok = [t for t in tipe if t['no'] == no]
        nama = cocok[0]['nama'] if cocok else ''
        baris = [r for r in cmc if isinstance(r['nama'], str) and r['nama'].lower() == str(nama).lower()]
        hasil = {'no': no, 'x7': nama, 'baris_cmc': baris[0]['sel_cmc'] if baris else None,
                 'cmc': baris[0]['cmc'] if baris else None, 'set_point': []}
        for b in blok:
            if not baris:
                hasil['set_point'].append({'dilaporkan': None, 'galat': '#N/A', 'teks': '#N/A'})
                continue
            d = max(b['u']['nilai'], baris[0]['cmc'])
            hasil['set_point'].append({'dilaporkan': d, 'galat': None,
                                       'pemenang': 'U' if b['u']['nilai'] >= baris[0]['cmc'] else 'CMC',
                                       'teks': teks_excel(d, b['cetak']['format'])})
        return hasil

    e5 = int(v('INPUT DATA', 'E5'))
    kendali = emulasi(e5)
    for b, h in zip(blok, kendali['set_point']):
        if h['dilaporkan'] != b['dilaporkan']['nilai'] or kendali['cmc'] != b['cmc']['nilai'] or h['teks'] != b['cetak']['teks']:
            raise SystemExit(f'BERHENTI: emulasi kendali {kode} SP{b["set_point_ke"]} beda dari cache.')
    if kendali['x7'] != v('INPUT DATA', 'X7'):
        raise SystemExit(f'BERHENTI: emulasi kendali X7 {kode} beda dari cache.')

    return {
        'workbook': {'berkas': BERKAS_ENCLOSURE[kode].replace(os.sep, '/'), 'sha256': sha},
        'jumlah_rumus': len(graf.rumus),
        'rumus_dinamis_per_lembar': dinamis,
        'referensi_kolom_utuh': graf.kolom_utuh,
        'akar': akar,
        'tutupan': daftar_tutupan(graf, tutup),
        'pelacak': {'akar': 'INPUT DATA!D40', 'jumlah_dependen': len(pelacak),
                    'memuat': [alamat(x) for x in [(U95E, u1), (U95E, d1), ('SERTIFIKAT', s1)]]},
        'rumus_x7': x7,
        'tipe_enclosure': {'rentang': graf.nama['Tipe_Enclosure'], 'baris': tipe},
        'cmc_enclosure': {'rentang': graf.nama['CMC_Enclosure'], 'baris': cmc},
        'cache': {'e5': {'sel': akar, 'nilai': e5}, 'x7': {'sel': 'INPUT DATA!X7', 'nilai': v('INPUT DATA', 'X7')}},
        'set_point': blok,
        'skenario': [emulasi(t['no']) for t in tipe],
    }


def tulis(nama, isi):
    kepala = {
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-batch10.py',
        '_catatan': 'Tutupan ketergantungan, tabel, dan nilai-cache dari workbook master (alamat sel di tiap nilai); '
                    'nilai skenario = EMULASI rumus master yang teksnya dikunci di sini, bukan hitung ulang Excel. '
                    'Tanpa nama/alamat pelanggan, nomor seri, nomor sertifikat/order, atau nama teknisi. '
                    'Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, nama), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, **isi}, f, ensure_ascii=False, indent=2)
        f.write('\n')


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    folder = sys.argv[1]
    pilih = set(sys.argv[2:]) or {'graduated', 'enclosure'}
    if 'graduated' in pilih:
        tulis('batch10-graduated-turunan.json', graduated(folder))
        print('tulis batch10-graduated-turunan.json')
    if 'enclosure' in pilih:
        tulis('batch10-enclosure-turunan.json', {'workbook': {k: enclosure(folder, k) for k in ['yokogawa', 'recorder']}})
        print('tulis batch10-enclosure-turunan.json')


if __name__ == '__main__':
    main()
