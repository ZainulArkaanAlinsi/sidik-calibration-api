"""Bangun fixture NILAI ANTARA master Timbangan gram revisi 29 Mei 2026 (B11-TB2).

Keluaran: `tests/Fixtures/paritas/timbangan-gram-revisi-29mei.json`, dipakai
`tests/Feature/Paritas/ParitasTimbanganGramRevisiTest.php`. Isinya HANYA alamat sel (`SHEET!SEL`), teks rumus, dan
nilai-cache angka dari dua workbook (gram lama sha256 12 awal `ce1a3936a59d`, revisi `7b288cdbede9`); tidak ada nama
pelanggan, nomor sertifikat, atau tanggal. Keluaran BUKAN keluaran PHP dan tidak boleh disunting dengan tangan.

Aturan keras: sandi workbook HANYA dari env `SIDIK_MASTER_SANDI`, dibuka di memori (tidak ada salinan terbuka-kunci di
disk), tidak dicetak, tidak ditulis, tidak diteruskan sebagai argumen. Berkas master tidak disalin ke repo.

Pakai (dari akar repo):

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-timbangan-gram-revisi-29mei.py "C:\\Users\\<user>\\Downloads"

Dependensi: msoffcrypto-tool, openpyxl.
"""
import hashlib
import io
import json
import os
import re
import sys

import msoffcrypto
import openpyxl

LAMA = '(New) Master Olda Timbangan gram.xlsm'
REVISI = os.path.join('EXEL CALIBRATION SIDIK', '(New) Master Olda Timbangan gram.xlsm2.xlsm')
COR = 'PERHITUNGAN U95% - Correction'
WGH = 'PERHITUNGAN U95%-Weighing'
FC = 'PERHITUNGAN FC'
SERT = 'SERTIFIKAT'


def buka(jalur, data_only):
    sandi = os.environ.get('SIDIK_MASTER_SANDI')
    if not sandi:
        sys.exit('SIDIK_MASTER_SANDI tidak diset')
    with open(jalur, 'rb') as f:
        mentah = f.read()
    sha = hashlib.sha256(mentah).hexdigest()[:12]
    kantung = io.BytesIO()
    berkas = msoffcrypto.OfficeFile(io.BytesIO(mentah))
    try:
        berkas.load_key(password=sandi)
        berkas.decrypt(kantung)
    except Exception:
        kantung = io.BytesIO(mentah)
    return openpyxl.load_workbook(kantung, data_only=data_only, keep_vba=False), sha


def sel(ws, alamat):
    v = ws[alamat].value
    return None if v is None else (float(v) if isinstance(v, (int, float)) and not isinstance(v, bool) else v)


def baris_label(ws, kolom, pola):
    hasil = {}
    for r in range(1, ws.max_row + 1):
        v = ws[f'{kolom}{r}'].value
        if isinstance(v, str):
            m = re.fullmatch(pola, v.strip(), re.I)
            if m:
                hasil[int(m.group(1))] = r
    return hasil


def ambil(jalur):
    wv, sha = buka(jalur, True)
    wf, _ = buka(jalur, False)
    cor, corf = wv[COR], wf[COR]
    wgh = wv[WGH]
    fc = wv[FC]
    blok_cor = baris_label(cor, 'B', r'POINT\s+(\d+)')
    blok_wgh = baris_label(wgh, 'B', r'Point\s+(\d+)')
    titik = []
    for n in range(1, 11):
        a = blok_cor[n] - 2 + 2  # `B{a}` = "POINT n"; sel C{a} = titik ukur
        w = blok_wgh[n]
        titik.append({
            'titik_ke': n,
            'koreksi': {
                'titik_ukur': {'sel': f'{COR}!C{a}', 'nilai': sel(cor, f'C{a}')},
                'sr': {'sel': f'{COR}!N{a + 5}', 'nilai': sel(cor, f'N{a + 5}'), 'rumus': corf[f'N{a + 5}'].value},
                'sres': {'sel': f'{COR}!N{a + 6}', 'nilai': sel(cor, f'N{a + 6}')},
                'u_keterulangan': {'sel': f'{COR}!O{a + 16}', 'nilai': sel(cor, f'O{a + 16}')},
                'vi_keterulangan': {'sel': f'{COR}!M{a + 16}', 'nilai': sel(cor, f'M{a + 16}')},
                'u_pembulatan': {'sel': f'{COR}!O{a + 17}', 'nilai': sel(cor, f'O{a + 17}')},
                'u_standar': {'sel': f'{COR}!O{a + 9}', 'nilai': sel(cor, f'O{a + 9}')},
                'uc': {'sel': f'{COR}!R{a + 19}', 'nilai': sel(cor, f'R{a + 19}')},
                'veff': {'sel': f'{COR}!R{a + 20}', 'nilai': sel(cor, f'R{a + 20}')},
                'k': {'sel': f'{COR}!R{a + 21}', 'nilai': sel(cor, f'R{a + 21}')},
                'u_hitung': {'sel': f'{COR}!R{a + 22}', 'nilai': sel(cor, f'R{a + 22}')},
                'cmc': {'sel': f'{COR}!R{a + 23}', 'nilai': sel(cor, f'R{a + 23}')},
                'u95': {'sel': f'{COR}!R{a + 24}', 'nilai': sel(cor, f'R{a + 24}')},
            },
            'penimbangan': {
                'u_koreksi_masuk': {'sel': f'{WGH}!J{w + 4}', 'nilai': sel(wgh, f'J{w + 4}')},
                'k_koreksi_masuk': {'sel': f'{WGH}!K{w + 4}', 'nilai': sel(wgh, f'K{w + 4}')},
                'uc': {'sel': f'{WGH}!R{w + 6}', 'nilai': sel(wgh, f'R{w + 6}')},
                'veff': {'sel': f'{WGH}!R{w + 7}', 'nilai': sel(wgh, f'R{w + 7}')},
                'k': {'sel': f'{WGH}!R{w + 8}', 'nilai': sel(wgh, f'R{w + 8}')},
                'u_hitung': {'sel': f'{WGH}!R{w + 9}', 'nilai': sel(wgh, f'R{w + 9}')},
                'u95': {'sel': f'{WGH}!R{w + 11}', 'nilai': sel(wgh, f'R{w + 11}')},
            },
        })
    return sha, {
        'sha256_12': sha,
        'titik': titik,
        'keterulangan': {
            'stdev_middle': {'sel': f'{FC}!E109', 'nilai': sel(fc, 'E109')},
            'stdev_maximum': {'sel': f'{FC}!H109', 'nilai': sel(fc, 'H109')},
            'stdev_terbesar': {'sel': f'{FC}!H111', 'nilai': sel(fc, 'H111')},
            'nominal_middle': {'sel': f'{FC}!C96', 'nilai': sel(fc, 'C96')},
            'nominal_maximum': {'sel': f'{FC}!F96', 'nilai': sel(fc, 'F96')},
        },
        'lop': {
            'koreksi_maksimum': {'sel': f'{FC}!D92', 'nilai': sel(fc, 'D92')},
            'lop': {'sel': f'{SERT}!M46', 'nilai': sel(wv[SERT], 'M46')},
            'rumus': wf[FC]['D157'].value,
        },
        'rumus_kunci': {
            'N8': corf[f'N{blok_cor[1] + 5}'].value,
            'J19': corf[f'J{blok_cor[1] + 16}'].value,
            'J20': corf[f'J{blok_cor[1] + 17}'].value,
            'K20': corf[f'K{blok_cor[1] + 17}'].value,
            'E109': wf[FC]['E109'].value,
            'E99': wf[FC]['E99'].value,
        },
        'catatan_revisi': (wf['FORM VALIDASI']['E67'].value or None),
    }


def main():
    dasar = sys.argv[1]
    keluar = {'_catatan': 'Dibangkitkan docs/skrip/gen-fixture-timbangan-gram-revisi-29mei.py dari nilai-cache workbook; jangan disunting.'}
    for tag, rel in (('lama', LAMA), ('revisi_29mei', REVISI)):
        sha, isi = ambil(os.path.join(dasar, rel))
        keluar[tag] = isi
    jalur = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'tests', 'Fixtures', 'paritas',
                         'timbangan-gram-revisi-29mei.json')
    with open(jalur, 'w', encoding='utf8', newline='\n') as f:
        json.dump(keluar, f, ensure_ascii=False, indent=1)
        f.write('\n')
    print('ok', keluar['lama']['sha256_12'], keluar['revisi_29mei']['sha256_12'])


if __name__ == '__main__':
    main()
