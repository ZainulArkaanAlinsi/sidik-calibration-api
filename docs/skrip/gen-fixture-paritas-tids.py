#!/usr/bin/env python3
"""Fixture PARITAS TIDS (Suhu, indikator dengan sensor): nilai-cache workbook master, per titik ukur.

Dua workbook master TIDS dibaca, satu fixture `tests/Fixtures/paritas/tids.json`:
  - `recorder`: Temperature Recorder (Graptech) + Thermocouple Type K, 4 titik (0..200 C), dryblock A.
  - `yokogawa`: Yokogawa + PRT PT100, 2 titik (0 dan 35 C), dryblock A.

Yang disalin (tiap nilai membawa alamat `SHEET!SEL`):
  tiap titik: nomor sensor (kolom B), lima pembacaan standar (D, F, G, H, I), rata-rata (J), STDEV (K), index tabel (P),
  koreksi meter (Q), koreksi sensor (R), nilai terkoreksi (S); lima pembacaan UUT, rata-rata dan STDEV-nya; STDEV standar
  terbesar (M23), index tertinggi (P37), set point terbesar (D56); kolom tabel koreksi dan U95 yang dipakai sesi;
  tiap baris budget (`PERHITUNGAN U95%` baris 24..35: nilai, pembagi, vi, ui, ci, ui*ci, kuadrat, pangkat empat per vi),
  jumlah, uc, v_eff, k, U, CMC, U95 dilaporkan; dan sel tercetak lembar `SERTIFIKAT` (nilai, format, teks tampilan Excel).

Aturan keras:
  - Sandi workbook HANYA dari env SIDIK_MASTER_SANDI; didekripsi di memori, tidak ditulis ke berkas mana pun,
    tidak dicetak. Tidak ada salinan terbuka-kunci di disk.
  - Fixture tanpa nama/alamat pelanggan, merk/seri alat yang dikalibrasi, nomor sertifikat, nomor order, tanggal,
    atau nama teknisi. Label teks sheet tidak disalin; hanya nama kelompok dropdown metode (jenis meter standar, tipe
    sensor, huruf dryblock) yang dipakai aplikasi sendiri.
  - Rantai direkonstruksi dari sel dasar dan harus sama dengan cache workbook (selisih relatif <= 1e-11, k <= 1e-9);
    kalau menyimpang generator BERHENTI. Jangan melonggarkan toleransi agar lolos.
  - Rumus master ditiru APA ADANYA di rekonstruksi, termasuk yang janggal: U95 meter recorder dari sel tetap `T30`,
    U95 sensor recorder literal 0,14, drift meter recorder dari `AM9`, jumlah kuadrat Yokogawa yang hanya sembilan baris
    (`SUM(AC24:AD32)`), inhomogenitas Yokogawa dari `MAX(L33:L34)`, VLOOKUP U95 sensor Yokogawa tanpa argumen keempat
    (pencocokan terdekat ke bawah), dan k polinomial.

Pakai (satu workbook per proses; dekripsi masing-masing lama, jangan digabung dalam satu perintah bila waktunya terbatas):
    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-tids.py "<folder berisi dua workbook>" recorder
    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-tids.py "<folder berisi dua workbook>" yokogawa
Tanpa kode, keduanya dibangun berurutan. Kode yang dijalankan menggantikan sampelnya di berkas keluaran; yang lain dibiarkan.

Dependensi: msoffcrypto-tool, openpyxl (scipy tidak dipakai; k master = polinomial di sel).
"""
import importlib.util
import json
import math
import os
import statistics
import sys

from openpyxl.utils import column_index_from_string, get_column_letter

BASE = os.path.dirname(os.path.abspath(__file__))
_spec = importlib.util.spec_from_file_location('gen_visko', os.path.join(BASE, 'gen-fixture-paritas-viscometer.py'))
_g = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_g)
buka, Sumber, rel, cetak, SandiTidakAda = _g.buka, _g.Sumber, _g.rel, _g.cetak, _g.SandiTidakAda

AKAR = os.path.dirname(os.path.dirname(BASE))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')
BERKAS_KELUAR = os.path.join(KELUAR, 'tids.json')
TOL = 1e-11
TOL_K = 1e-9

INP, FC, U95, SERT = 'INPUT DATA', 'PERHITUNGAN FC', 'PERHITUNGAN U95%', 'SERTIFIKAT'
DATABASE = 'DATABASE'
SQRT3 = math.sqrt(3.0)
KOLOM_BACA = ['D', 'F', 'G', 'H', 'I']
BARIS_STD = (23, 36)  # FC: standar, 14 baris
BARIS_UUT = (42, 55)  # FC: UUT, 14 baris
SERT_AWAL = 20

# Nilai sel budget: kolom O untuk baris yang N:O-nya digabung, kolom N untuk yang lain (alamat sel rumus di master).
KOLOM_NILAI = {24: 'O', 25: 'O', 26: 'N', 27: 'N', 28: 'N', 29: 'N', 30: 'N', 31: 'O', 32: 'O', 33: 'O', 34: 'O', 35: 'O'}
KUNCI_BARIS = {
    24: 'ketidakpastian_standar', 25: 'ketidakpastian_sensor', 26: 'inhomogenitas_termokopel', 27: 'drift_standar',
    28: 'drift_sensor', 29: 'daya_baca_uut', 30: 'keterulangan_pembacaan', 31: 'stabilitas_media',
    32: 'keseragaman_media', 33: 'self_heating_rtd', 34: 'interpolasi', 35: 'drift_uut',
}
NAMA_KOLOM = {'Q': 'pembagi', 'S': 'vi', 'U': 'ui', 'X': 'ci', 'Z': 'uici', 'AC': 'kuadrat', 'AG': 'pangkat4_per_vi'}

KONFIG = {
    'recorder': {
        'berkas': 'Master Olah Data_Suhu_TIDS - Recorder (Graptech).xlsm',
        'keluarga': 'recorder', 'sheet_std': 'Standar_Recorder',
        'baris_jumlah': (24, 35),
    },
    'yokogawa': {
        'berkas': 'Master Olah Data_Suhu_TIDS - Yokogawa K N.xlsm',
        'keluarga': 'yokogawa', 'sheet_std': 'STANDAR KALIBRATOR',
        'baris_jumlah': (24, 32),
    },
}


class Galat(Exception):
    pass


def k_master(v):
    """Polinomial `k` master (`PERHITUNGAN U95%!AC39`), bukan TINV; v_eff tidak dipotong."""
    return (1.95996 + 2.37356 / v + 2.818745 / v ** 2 + 2.546662 / v ** 3 + 1.761829 / v ** 4
            + 0.245458 / v ** 5 + 1.000764 / v ** 6)


def terdekat_pertama(daftar, x):
    """`INDEX(r, MATCH(MIN(ABS(r-x)), ABS(r-x), 0))` Excel: yang PERTAMA ketemu pada jarak minimum."""
    jarak = [abs(t - x) for t in daftar]
    return daftar[jarak.index(min(jarak))]


def kol(awal, n):
    """Huruf kolom ke-n (1 = kolom awal) dari rentang VLOOKUP yang dimulai di `awal`."""
    return get_column_letter(column_index_from_string(awal) + n - 1)


def cek(nama, a, b, batas, daftar):
    r = rel(a, b)
    daftar.append((nama, r))
    if r > batas:
        raise Galat(f'{nama}: rekonstruksi {a!r} vs cache {b!r}, selisih relatif {r:.3e} > {batas:.0e}')


def angka(v):
    return isinstance(v, (int, float)) and not isinstance(v, bool)


# --- pemilihan kolom tabel (rumus Q/R di `PERHITUNGAN FC`) -------------------------------------------------------

def n_recorder_meter(tipe, b):
    if tipe == 'Thermocouple Type N' and 3 <= b <= 12:
        return b
    if tipe == 'Thermocouple Type K' and 1 <= b <= 16:
        return 22 + b
    return None


def n_recorder_sensor(tipe, b):
    if tipe == 'Thermocouple Type N' and 3 <= b <= 12:
        return b
    if tipe == 'Thermocouple Type K' and 1 <= b <= 16:
        return 18 + b
    return None


N_YOKO_METER = {'Thermocouple Type N': 4, 'Thermocouple Type K': 3, 'PRT PT100': 2}


def n_yoko_sensor(tipe, b):
    if tipe == 'Thermocouple Type N' and 3 <= b <= 12:
        return 16 + b
    if tipe == 'Thermocouple Type K' and 1 <= b <= 16:
        return 2 + b
    if tipe == 'PRT PT100' and b == 17:
        return 2
    return None


class Tabel:
    """Satu kolom tabel master: daftar titik (kolom indeks) dan nilainya (kolom data), dibaca apa adanya."""

    def __init__(self, s, sheet, kolom_indeks, kolom_nilai, baris_awal, baris_akhir):
        self.sheet = sheet
        self.kolom_nilai = kolom_nilai
        self.baris = list(range(baris_awal, baris_akhir + 1))
        self.titik = [s.nilai(sheet, f'{kolom_indeks}{r}') for r in self.baris]
        self.sel_titik = [s.sel(sheet, f'{kolom_indeks}{r}') if angka(t) else None for r, t in zip(self.baris, self.titik)]
        self.sel_nilai = [s.opsional(sheet, f'{kolom_nilai}{r}') for r in self.baris]

    def indeks_tepat(self, x):
        """VLOOKUP(x, tabel, n, 0): baris PERTAMA yang indeksnya sama; None bila tidak ada (#N/A)."""
        for i, t in enumerate(self.titik):
            if angka(t) and t == x:
                return i
        return None

    def nilai_tepat(self, x, nama):
        i = self.indeks_tepat(x)
        if i is None:
            raise Galat(f'{nama}: titik {x} tidak ada di tabel {self.sheet}!{self.kolom_nilai}')
        sel = self.sel_nilai[i]
        if sel['galat'] is not None:
            raise Galat(f'{nama}: sel {sel["sel"]} berisi galat {sel["galat"]!r}')
        return (sel['nilai'] or 0.0), sel  # sel kosong terbaca 0 oleh VLOOKUP

    def nilai_terdekat_ke_bawah(self, x, nama):
        """VLOOKUP tanpa argumen keempat: baris terakhir yang indeksnya <= x (indeks terurut naik)."""
        kandidat = [i for i, t in enumerate(self.titik) if angka(t) and t <= x]
        if not kandidat:
            raise Galat(f'{nama}: titik {x} di bawah indeks pertama tabel')
        i = kandidat[-1]
        sel = self.sel_nilai[i]
        if sel['galat'] is not None:
            raise Galat(f'{nama}: sel {sel["sel"]} berisi galat {sel["galat"]!r}')
        return (sel['nilai'] or 0.0), sel, self.titik[i]

    def catatan(self):
        return {
            'kolom': self.kolom_nilai,
            'baris': [{'titik': st, 'nilai': sn} for st, sn in zip(self.sel_titik, self.sel_nilai) if st is not None],
        }


def satu(folder, kode):
    k = KONFIG[kode]
    keluarga = k['keluarga']
    sha, wf, wv = buka(os.path.join(folder, k['berkas']))
    s = Sumber(wf, wv)
    selisih = []
    selisih_k = []
    std = k['sheet_std']

    # Dropdown metode (bukan data pelanggan): jenis meter standar, tipe sensor, huruf dryblock.
    meter_teks = s.teks(FC, 'Q20')
    tipe_teks = s.teks(FC, 'S20')
    dryblock = s.teks(INP, 'X20')
    resolusi = s.sel(INP, 'E16')
    tipe = tipe_teks['nilai']
    if dryblock['nilai'] not in ('A', 'B'):
        raise Galat(f'dryblock {dryblock["nilai"]!r} bukan A/B')
    if keluarga == 'recorder' and meter_teks['nilai'] != 'Temperature Recorder':
        raise Galat(f'meter standar {meter_teks["nilai"]!r}, harapan Temperature Recorder')
    if keluarga == 'yokogawa' and meter_teks['nilai'] not in ('Yokogawa', 'Constant'):
        raise Galat(f'meter standar {meter_teks["nilai"]!r}, harapan Yokogawa/Constant')

    # --- tabel (daftar titik indeks) ---
    if keluarga == 'recorder':
        daftar_indeks = [s.n(std, f'B{r}') for r in range(9, 25)]  # B9:B24, tanpa 1200 (B25 ada di rentang VLOOKUP saja)
    else:
        daftar_indeks = [s.n(std, f'B{r}') for r in range(10, 28)]  # Index_Kalibrator = B10:B27

    cache_tabel = {}

    def tabel(nama, *argumen):
        if nama not in cache_tabel:
            cache_tabel[nama] = Tabel(s, *argumen)
        return cache_tabel[nama]

    def meter_koreksi(b, p):
        if keluarga == 'recorder':
            n = n_recorder_meter(tipe, b)
            if n is None:
                raise Galat(f'recorder: tipe {tipe!r} nomor sensor {b} tidak punya kolom koreksi meter')
            return tabel(('mk', n), std, 'B', kol('B', n), 9, 25), n
        n = N_YOKO_METER.get(tipe)
        if n is None:
            raise Galat(f'yokogawa: tipe {tipe!r} tidak punya kolom koreksi meter')
        awal = 'B' if meter_teks['nilai'] == 'Constant' else 'M'
        return tabel(('mk', n), std, awal, kol(awal, n), 10, 27), n

    def meter_u95(b):
        if keluarga == 'recorder':
            n = n_recorder_meter(tipe, b)
            return tabel(('mu', n), std, 'B', kol('B', n), 29, 44), n
        n = N_YOKO_METER[tipe]
        awal = 'B' if meter_teks['nilai'] == 'Constant' else 'M'
        return tabel(('mu', n), std, awal, kol(awal, n), 32, 49), n

    def sensor_koreksi(b):
        if keluarga == 'recorder':
            n = n_recorder_sensor(tipe, b)
            if n is None:
                raise Galat(f'recorder: tipe {tipe!r} nomor sensor {b} tidak punya kolom koreksi sensor')
            return tabel(('sk', n), std, 'B', kol('B', n), 52, 66), n
        n = n_yoko_sensor(tipe, b)
        if n is None:
            raise Galat(f'yokogawa: tipe {tipe!r} nomor sensor {b} tidak punya kolom koreksi sensor')
        return tabel(('sk', n), std, 'B', kol('B', n), 64, 78), n

    def sensor_u95(b):
        if keluarga == 'recorder':
            n = n_recorder_sensor(tipe, b)
            return tabel(('su', n), std, 'B', kol('B', n), 71, 85), n
        n = n_yoko_sensor(tipe, b)
        return tabel(('su', n), std, 'B', kol('B', n), 85, 99), n

    # --- titik ---
    titik = []
    stdev_standar = []
    index_per_titik = []
    nomor_sensor = []
    i = 0
    while BARIS_STD[0] + i <= BARIS_STD[1]:
        r = BARIS_STD[0] + i
        ru = BARIS_UUT[0] + i
        rata_nilai = s.nilai(FC, f'J{r}')
        if not angka(rata_nilai):
            break
        no_sensor = s.sel(FC, f'B{r}')
        b = int(no_sensor['nilai'])
        pembacaan = s.deret(FC, [f'{c}{r}' for c in KOLOM_BACA])
        rata = s.sel(FC, f'J{r}')
        stdev = s.sel(FC, f'K{r}')
        indeks = s.sel(FC, f'P{r}')
        koreksi_meter_sel = s.sel(FC, f'Q{r}')
        koreksi_sensor_sel = s.sel(FC, f'R{r}')
        terkoreksi = s.sel(FC, f'S{r}')

        nilai = pembacaan['nilai']
        cek(f'{kode} J{r}', sum(nilai) / len(nilai), rata['nilai'], TOL, selisih)
        cek(f'{kode} K{r}', statistics.stdev(nilai), stdev['nilai'], TOL, selisih)
        p = terdekat_pertama(daftar_indeks, rata['nilai'])
        cek(f'{kode} P{r}', p, indeks['nilai'], TOL, selisih)

        tm, n_meter = meter_koreksi(b, p)
        qm, _ = tm.nilai_tepat(p, f'{kode} Q{r}')
        cek(f'{kode} Q{r}', qm, koreksi_meter_sel['nilai'], TOL, selisih)
        ts, n_sensor = sensor_koreksi(b)
        rs, _ = ts.nilai_tepat(p, f'{kode} R{r}')
        cek(f'{kode} R{r}', rs, koreksi_sensor_sel['nilai'], TOL, selisih)
        cek(f'{kode} S{r}', rata['nilai'] + qm + rs, terkoreksi['nilai'], TOL, selisih)

        # Sisi UUT: tanpa koreksi apa pun. Titik ukur = set point di kolom B.
        titik_ukur = s.sel(FC, f'B{ru}')
        pembacaan_uut = s.deret(FC, [f'{c}{ru}' for c in KOLOM_BACA])
        rata_uut = s.sel(FC, f'J{ru}')
        stdev_uut = s.sel(FC, f'K{ru}')
        nilai_uut = pembacaan_uut['nilai']
        cek(f'{kode} J{ru}', sum(nilai_uut) / len(nilai_uut), rata_uut['nilai'], TOL, selisih)
        cek(f'{kode} K{ru}', statistics.stdev(nilai_uut), stdev_uut['nilai'], TOL, selisih)

        stdev_standar.append(stdev['nilai'])
        index_per_titik.append(indeks['nilai'])
        nomor_sensor.append(b)
        titik.append({
            'titik_ke': i + 1, 'baris_fc_standar': r, 'baris_fc_uut': ru, 'no_sensor': no_sensor,
            'kolom_tabel_meter': n_meter, 'kolom_tabel_sensor': n_sensor,
            'pembacaan_standar': pembacaan, 'rata_rata_standar': rata, 'stdev_standar': stdev, 'index': indeks,
            'koreksi_meter': koreksi_meter_sel, 'koreksi_sensor': koreksi_sensor_sel, 'standar_terkoreksi': terkoreksi,
            'titik_ukur': titik_ukur, 'pembacaan_uut': pembacaan_uut, 'rata_rata_uut': rata_uut, 'stdev_uut': stdev_uut,
        })
        i += 1

    jumlah_titik = len(titik)
    if jumlah_titik == 0:
        raise Galat(f'{kode}: tidak ada titik terisi di {FC}!J{BARIS_STD[0]}')
    # Baris berikutnya harus kosong di sisi standar maupun UUT (kalau tidak, hitungan titik di sini meleset).
    if BARIS_STD[0] + jumlah_titik <= BARIS_STD[1]:
        sisa = BARIS_STD[0] + jumlah_titik
        if angka(s.nilai(FC, f'J{sisa}')) or angka(s.nilai(FC, f'J{BARIS_UUT[0] + jumlah_titik}')):
            raise Galat(f'{kode}: baris FC setelah titik terakhir tidak kosong')

    # --- STDEV terbesar, index tertinggi, set point terbesar ---
    stdev_maks = s.sel(FC, 'M23')
    cek(f'{kode} M23', max(stdev_standar), stdev_maks['nilai'], TOL, selisih)
    index_maks = s.sel(FC, 'P37')
    cek(f'{kode} P37', max(index_per_titik), index_maks['nilai'], TOL, selisih)
    set_point_maks = s.sel(FC, 'D56')
    set_point = [t['titik_ukur']['nilai'] for t in titik]
    cek(f'{kode} D56', max(set_point), set_point_maks['nilai'], TOL, selisih)
    ke_stdev_maks = stdev_standar.index(max(stdev_standar))
    no_sensor_stdev_maks = nomor_sensor[ke_stdev_maks]

    # --- sumber nilai budget ---
    es_awal = s.sel(INP, 'N50')
    es_akhir = s.sel(INP, 'P50')
    es_selisih = s.sel(INP, 'P51')
    cek(f'{kode} P51', abs(es_awal['nilai'] - es_akhir['nilai']), es_selisih['nilai'], TOL, selisih)

    sel_dryblock = {
        'A': {'stabilitas': ('Variasi axial Dryblok A', 'G40'), 'keseragaman': ('Variasi axial Dryblok A', 'B35')},
        'B': {'stabilitas': ('Variasi axial Dryblok B', 'G45'), 'keseragaman': ('Variasi axial Dryblok B', 'C40')},
    }[dryblock['nilai']]
    stabilitas = s.sel(*sel_dryblock['stabilitas'])
    keseragaman = s.sel(*sel_dryblock['keseragaman'])
    interpolasi = s.sel(U95, 'O34')  # tautan luar `[n]Sheet2!$B$7`; yang dibaca nilai cache-nya

    tabel_meter_u95, n_mu = meter_u95(int(no_sensor_stdev_maks) if keluarga == 'recorder' else nomor_sensor[0])
    tabel_sensor_u95, n_su = sensor_u95(int(no_sensor_stdev_maks) if keluarga == 'recorder' else nomor_sensor[0])

    sumber_nilai = {}  # kunci -> (nilai harapan, sel sumber)
    if keluarga == 'recorder':
        t30 = s.sel(std, 'T30')
        am9 = s.sel(std, 'AM9')
        sumber_nilai[24] = (t30['nilai'], {'sumber_nilai': t30})
        sumber_nilai[25] = (0.14, {'sumber_nilai': None})  # literal di `O25`
        sumber_nilai[26] = (0.6, {'sumber_nilai': None})  # literal di `N26`
        sumber_nilai[27] = (am9['nilai'], {'sumber_nilai': am9})
        drift_baris = [r for r in range(15, 17) if s.nilai(std, f'AT{r}') == tipe]
        if len(drift_baris) != 1:
            raise Galat(f'tipe {tipe!r} tidak ada tepat satu kali di Standar_Recorder!AT15:AT16')
        drift_sensor = s.sel(std, f'AU{drift_baris[0]}')
        sumber_nilai[28] = (drift_sensor['nilai'], {'sumber_nilai': drift_sensor})
        drift_meter_baris = [r for r in range(8, 10) if s.nilai(std, f'AT{r}') == tipe]
        if len(drift_meter_baris) != 1:
            raise Galat(f'tipe {tipe!r} tidak ada tepat satu kali di Standar_Recorder!AT8:AT9')
        drift_meter_tabel = s.sel(std, f'AU{drift_meter_baris[0]}')
        inhomogenitas_kalibrator = None
    else:
        u24, sel24, titik24 = tabel_meter_u95.nilai_terdekat_ke_bawah(index_maks['nilai'], f'{kode} O24')
        if titik24 != index_maks['nilai']:
            raise Galat(f'{kode} O24: master memakai VLOOKUP tepat ({index_maks["nilai"]}), tapi tabel tidak punya titik itu')
        sumber_nilai[24] = (u24, {'sumber_nilai': sel24['sel']})
        # O25: VLOOKUP tanpa argumen keempat (terdekat ke bawah) atas `U95_Sensor`.
        u25, sel25, titik25 = tabel_sensor_u95.nilai_terdekat_ke_bawah(index_maks['nilai'], f'{kode} O25')
        sumber_nilai[25] = (u25, {'sumber_nilai': sel25['sel'], 'titik_tabel_terpilih': titik25})
        l33 = s.sel(INP, 'L33')
        l34 = s.sel(INP, 'L34')
        inhomogenitas_kalibrator = {'sel_titik': [l33['sel'], l34['sel']], 'nilai_titik': [l33['nilai'], l34['nilai']]}
        sumber_nilai[26] = (0.0025 * max(l33['nilai'], l34['nilai']) / 2.0, {'sumber_nilai': None})
        if meter_teks['nilai'] == 'Constant':
            baris_drift_meter, kolom_nama = range(6, 9), 'X'
        else:
            baris_drift_meter, kolom_nama = range(6, 9), 'Z'
        kolom_nilai_drift = kol(kolom_nama, 2)
        drift_m = [r for r in baris_drift_meter if s.nilai(std, f'{kolom_nama}{r}') == tipe]
        if len(drift_m) != 1:
            raise Galat(f'tipe {tipe!r} tidak ada tepat satu kali di {std}!{kolom_nama}6:{kolom_nama}8')
        drift_meter_tabel = s.sel(std, f'{kolom_nilai_drift}{drift_m[0]}')
        sumber_nilai[27] = (drift_meter_tabel['nilai'], {'sumber_nilai': drift_meter_tabel})
        drift_s = [r for r in range(12, 15) if s.nilai(std, f'X{r}') == tipe]
        if len(drift_s) != 1:
            raise Galat(f'tipe {tipe!r} tidak ada tepat satu kali di {std}!X12:X14')
        drift_sensor = s.sel(std, f'Y{drift_s[0]}')
        sumber_nilai[28] = (drift_sensor['nilai'], {'sumber_nilai': drift_sensor})
    sumber_nilai[29] = (resolusi['nilai'] / 2.0, {'sumber_nilai': None})
    sumber_nilai[30] = (stdev_maks['nilai'], {'sumber_nilai': None})
    sumber_nilai[31] = (stabilitas['nilai'], {'sumber_nilai': stabilitas})
    sumber_nilai[32] = (keseragaman['nilai'], {'sumber_nilai': keseragaman})
    sumber_nilai[33] = (0.0, {'sumber_nilai': None})
    sumber_nilai[34] = (interpolasi['nilai'], {'sumber_nilai': None})
    sumber_nilai[35] = (0.5 * es_selisih['nilai'], {'sumber_nilai': None})

    pembagi_harapan = {r: SQRT3 for r in range(24, 36)}
    pembagi_harapan.update({24: 2.0, 25: 2.0, 30: 5.0, 34: 1.0})
    vi_harapan = {24: 200.0, 25: 200.0, 26: 200.0 if keluarga == 'recorder' else 50.0, 29: 1000000.0, 30: 4.0}
    for r in (27, 28, 31, 32, 33, 34, 35):
        vi_harapan[r] = 50.0

    # --- budget ---
    baris_budget = []
    jumlah_ac = jumlah_ag = 0.0
    awal_jumlah, akhir_jumlah = k['baris_jumlah']
    for r in range(24, 36):
        kunci = KUNCI_BARIS[r]
        nilai_sel = s.sel(U95, f'{KOLOM_NILAI[r]}{r}')
        sel_kolom = {n: s.sel(U95, f'{c}{r}') for c, n in NAMA_KOLOM.items()}
        sel_kolom['nilai'] = nilai_sel
        harapan, tambahan = sumber_nilai[r]
        cek(f'{kode} {KOLOM_NILAI[r]}{r}', harapan, nilai_sel['nilai'], TOL, selisih)
        cek(f'{kode} Q{r}', pembagi_harapan[r], sel_kolom['pembagi']['nilai'], TOL, selisih)
        cek(f'{kode} S{r}', vi_harapan[r], sel_kolom['vi']['nilai'], TOL, selisih)
        cek(f'{kode} X{r}', 1.0, sel_kolom['ci']['nilai'], TOL, selisih)
        n_, q_, v_, x_ = nilai_sel['nilai'], sel_kolom['pembagi']['nilai'], sel_kolom['vi']['nilai'], sel_kolom['ci']['nilai']
        # Pengulangan = N / SQRT(Q) dengan Q = 5 (`U30 = N30/SQRT(Q30)`); baris lain N / Q.
        u_ = n_ / math.sqrt(q_) if r == 30 else n_ / q_
        cek(f'{kode} U{r}', u_, sel_kolom['ui']['nilai'], TOL, selisih)
        z_ = u_ * x_
        cek(f'{kode} Z{r}', z_, sel_kolom['uici']['nilai'], TOL, selisih)
        ac_ = z_ ** 2
        cek(f'{kode} AC{r}', ac_, sel_kolom['kuadrat']['nilai'], TOL, selisih)
        ag_ = ac_ ** 2 / v_
        cek(f'{kode} AG{r}', ag_, sel_kolom['pangkat4_per_vi']['nilai'], TOL, selisih)
        masuk_jumlah = awal_jumlah <= r <= akhir_jumlah
        if masuk_jumlah:
            jumlah_ac += ac_
            jumlah_ag += ag_
        baris_budget.append({'kunci': kunci, 'baris': r, 'masuk_jumlah_master': masuk_jumlah, **sel_kolom, **tambahan})

    ac_jumlah = s.sel(U95, 'AC36')
    ag_jumlah = s.sel(U95, 'AG36')
    uc = s.sel(U95, 'AC37')
    veff = s.sel(U95, 'AC38')
    k_sel = s.sel(U95, 'AC39')
    u_sel = s.sel(U95, 'AC40')
    cmc_sel = s.sel(U95, 'AC41')
    dilaporkan = s.sel(U95, 'AC42')

    cek(f'{kode} AC36', jumlah_ac, ac_jumlah['nilai'], TOL, selisih)
    cek(f'{kode} AG36', jumlah_ag, ag_jumlah['nilai'], TOL, selisih)
    uc_rek = math.sqrt(jumlah_ac)
    cek(f'{kode} AC37', uc_rek, uc['nilai'], TOL, selisih)
    veff_rek = uc_rek ** 4 / jumlah_ag
    cek(f'{kode} AC38', veff_rek, veff['nilai'], TOL, selisih)
    k_rek = k_master(veff_rek)
    cek(f'{kode} AC39', k_rek, k_sel['nilai'], TOL_K, selisih_k)
    cek(f'{kode} AC40', uc_rek * k_rek, u_sel['nilai'], TOL_K, selisih_k)

    # CMC per pita set point terbesar (`AC41`); celah 150-151 dan 400-401 jatuh ke "cek rentang" (teks).
    pita = {'rendah': s.sel(DATABASE, 'S5'), 'tengah': s.sel(DATABASE, 'S6'), 'tinggi': s.sel(DATABASE, 'S7')}
    sp = set_point_maks['nilai']
    if sp <= 150:
        cmc_rek, pita_dipakai = pita['rendah'], 'rendah'
    elif 151 < sp <= 400:
        cmc_rek, pita_dipakai = pita['tengah'], 'tengah'
    elif 401 < sp <= 600:
        cmc_rek, pita_dipakai = pita['tinggi'], 'tinggi'
    else:
        raise Galat(f'{kode}: set point terbesar {sp} jatuh di celah/ luar pita CMC master ("cek rentang")')
    cek(f'{kode} AC41', cmc_rek['nilai'], cmc_sel['nilai'], TOL, selisih)
    cek(f'{kode} AC42', max(u_sel['nilai'], cmc_sel['nilai']), dilaporkan['nilai'], TOL, selisih)

    # --- sertifikat tercetak ---
    cetak_titik = []
    for j, t in enumerate(titik):
        r = SERT_AWAL + j
        e = cetak(s, SERT, f'E{r}')
        uut = cetak(s, SERT, f'J{r}')
        kor = cetak(s, SERT, f'L{r}')
        cek(f'{kode} SERT E{r}', t['standar_terkoreksi']['nilai'], e['nilai'], TOL, selisih)
        cek(f'{kode} SERT J{r}', t['rata_rata_uut']['nilai'], uut['nilai'], TOL, selisih)
        if abs((e['nilai'] - uut['nilai']) - kor['nilai']) > 1e-12 * max(1.0, abs(kor['nilai'])):
            raise Galat(f'{kode} SERT L{r}: koreksi != E - J')
        cetak_titik.append({'titik_ke': j + 1, 'standar': e, 'uut': uut, 'koreksi': kor})
    sert_u95 = cetak(s, SERT, 'L34')
    sert_k = cetak(s, SERT, 'O35')
    cek(f'{kode} SERT L34', dilaporkan['nilai'], sert_u95['nilai'], TOL, selisih)
    cek(f'{kode} SERT O35', k_sel['nilai'], sert_k['nilai'], TOL, selisih)
    if not 1.0 < k_sel['nilai'] < 3.0:
        raise Galat(f'{kode}: k {k_sel["nilai"]} di luar kewajaran')

    # --- tabel yang dipakai sesi (per nomor sensor yang muncul), untuk pembanding sel-demi-sel ---
    kanal = []
    for b in sorted(set(nomor_sensor)):
        tm, n_m = meter_koreksi(b, 0)
        ts, n_s = sensor_koreksi(b)
        tmu, _ = meter_u95(b)
        tsu, _ = sensor_u95(b)
        kanal.append({
            'no_sensor': b, 'kolom_tabel_meter': n_m, 'kolom_tabel_sensor': n_s,
            'meter_koreksi': tm.catatan(), 'meter_u95': tmu.catatan(),
            'sensor_koreksi': ts.catatan(), 'sensor_u95': tsu.catatan(),
        })

    audit = s.audit()
    return {
        'berkas_sha256_12': sha[:12],
        'keluarga': keluarga, 'meter_standar': meter_teks, 'tipe_sensor': tipe_teks, 'dryblock': dryblock,
        'resolusi': resolusi, 'titik_es': {'awal': es_awal, 'akhir': es_akhir, 'selisih': es_selisih},
        'titik': titik,
        'stdev_maks': stdev_maks, 'index_maks': index_maks, 'set_point_maks': set_point_maks,
        'no_sensor_baris_stdev_maks': no_sensor_stdev_maks,
        'tabel': {'kanal': kanal, 'drift_meter_tabel': drift_meter_tabel, 'drift_sensor_tabel': drift_sensor},
        'inhomogenitas_kalibrator': inhomogenitas_kalibrator,
        'budget': {
            'baris': baris_budget, 'baris_dijumlah': [awal_jumlah, akhir_jumlah],
            'jumlah_kuadrat': ac_jumlah, 'jumlah_pangkat4_per_vi': ag_jumlah,
            'uc': uc, 'veff': veff, 'k': k_sel, 'u': u_sel, 'cmc': cmc_sel, 'pita_cmc': pita_dipakai,
            'pita_cmc_sel': pita, 'dilaporkan': dilaporkan,
        },
        'cetak': {'titik': cetak_titik, 'u95': sert_u95, 'k': sert_k},
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': max(v for _, v in selisih),
            'selisih_relatif_k_u_terhadap_cache': max(v for _, v in selisih_k),
            'jumlah_perbandingan': len(selisih) + len(selisih_k),
            'catatan': 'J, K, P (pencocokan pertama pada jarak minimum), Q, R, nilai terkoreksi, sisi UUT, STDEV maks, '
                       'index tertinggi, set point terbesar, setiap baris budget (nilai, pembagi, vi, ui, ci, ui*ci, kuadrat, '
                       'pangkat empat per vi), jumlah (hanya baris yang dijumlah master), uc, v_eff, k polinomial, U, pita CMC, '
                       'lantai CMC, dan sel tercetak SERTIFIKAT direkonstruksi dari sel dasar.',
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
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-tids.py',
        '_catatan': 'Disalin dari nilai-cache workbook master TIDS (Recorder dan Yokogawa; alamat sel di tiap nilai). '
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
