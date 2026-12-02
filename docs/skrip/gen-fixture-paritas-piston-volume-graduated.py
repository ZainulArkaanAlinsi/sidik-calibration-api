"""Bangun tests/Fixtures/paritas/piston-volume-graduated.json dari workbook master Piston Volume Graduated.

Bahan uji PARITAS aplikasi-lawan-Excel untuk keluarga Graduated (`tests/Feature/Paritas/ParitasPistonVolumeGraduatedTest.php`):
satu Buret Digital hand driven 50 mL, tiga titik (MIN/MID/MAX = 2/4/10 mL), sepuluh pemindahan per titik, neraca
Electronic Balance Fujitsu. MASUKAN yang diketik dan NILAI tiap tahap hitungan Excel, masing-masing dengan alamat sel
sumbernya (`SHEET!SEL`), disalin apa adanya dari nilai-cache workbook. Keluarannya BUKAN keluaran PHP dan tidak boleh
disunting dengan tangan.

Pembantu (`buka`, `Sumber`, `cetak`, `rel`) diimpor dari `gen-fixture-paritas-viscometer.py` (berkas itu tidak
diubah). Bentuk fixture sengaja sejajar dengan `gen-fixture-paritas-piston-volume-fixed.py`.

## Aturan keras

- Sandi workbook HANYA dari variabel lingkungan `SIDIK_MASTER_SANDI` (dibaca lewat `os.environ` di `buka`),
  dibuka di memori. Tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak dan tidak ditulis.
- Fixture TIDAK memuat nama/alamat pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, maupun
  nama teknisi: hanya sel angka dan label jenis yang disebut di bawah yang dibaca. Sel identitas di `INPUT DATA`
  tidak dibaca sama sekali.
- Angka acuan = nilai-cache sel. Rekonstruksi rantai dari sel dasar (massa per pemindahan, rho udara, suhu
  terkoreksi, rho air Tanaka, V20, tujuh komponen, uc, v_eff, k, U, lantai CMC) hanya untuk memastikan pembacaan
  kami atas rumus benar. Selisih relatif terbesar dicatat di fixture; di atas 1e-11 (k: 1e-9, karena TINV vs
  scipy) skrip berhenti.
- Rekonstruksi tidak meniru cabang tara-ulang m4/m7 (G-2, G-8) dan kolom `+ME`: skrip berhenti bila sampel
  memicu salah satunya, supaya angka cache tidak diam-diam berasal dari cabang yang tidak diuji.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-piston-volume-graduated.py <folder-Downloads>

Dependensi: msoffcrypto-tool, openpyxl, scipy (hanya untuk TINV pada rekonstruksi).
"""
import importlib.util
import json
import math
import os
import sys

BASE = os.path.dirname(os.path.abspath(__file__))
_spec = importlib.util.spec_from_file_location('gen_visko', os.path.join(BASE, 'gen-fixture-paritas-viscometer.py'))
_g = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_g)
buka, Sumber, cetak, rel, SandiTidakAda = _g.buka, _g.Sumber, _g.cetak, _g.rel, _g.SandiTidakAda

AKAR = os.path.dirname(os.path.dirname(BASE))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')

TOL = 1e-11
TOL_K = 1e-9

I, P, U, S, DB = 'INPUT DATA', 'PERHITUNGAN', 'PERHITUNGAN U95%', 'SERTIFIKAT', 'DATABASE'

BERKAS = {
    'PG-50': 'Master Olah Data_Graduated Piston Volume.xlsm',
}

# (label, kolom di INPUT DATA dan PERHITUNGAN, baris di SERTIFIKAT)
TITIK = (('MIN', 'H', 21), ('MID', 'J', 22), ('MAX', 'L', 23))
BARIS_KUM = range(34, 45)  # INPUT DATA!H34:H44 = M0..M10 (massa kumulatif)
BARIS_PINDAH = range(42, 52)  # PERHITUNGAN!H42:H51 = m1..m10
BARIS_BUDGET = range(36, 43)  # PERHITUNGAN U95%!36..42 = tujuh komponen
NERACA = 'Electronic Balance Fujitsu'  # dipakai `DATABASE!AD15` (resolusi) dan `AB15` (U95)


def stdev(x):
    """STDEV Excel: simpangan baku sampel (pembagi n-1)."""
    n = len(x)
    m = sum(x) / n
    return math.sqrt(sum((v - m) ** 2 for v in x) / (n - 1))


def tanaka(s, z):
    a1, a2, a3, a4, a5 = (s.n(P, f'G{b}') for b in range(74, 79))
    return a5 * (1 - (((z + a1) ** 2) * (z + a2)) / (a3 * (z + a4))) / 1000


def periksa_cabang_tidak_dipakai(s):
    """Hentikan skrip bila sampel memicu tara-ulang (G-2/G-8) atau mengisi kolom `+ME`."""
    if any(s.nilai(P, f'{kol}52') is not None for _, kol, _ in TITIK):
        raise SystemExit('BERHENTI: kolom +ME (PERHITUNGAN!H52/J52/L52) terisi; rekonstruksi tidak memodelkannya.')
    ml = s.nilai(I, 'G15') == 'ml'
    m10 = {kol: s.n(I, f'{kol}44') for _, kol, _ in TITIK}
    # Ambang master: MIN 20 untuk m7 dan 200 untuk m4; MID dan MAX 200 untuk keduanya.
    if ml and (m10['H'] > 20 or m10['J'] > 200 or m10['L'] > 200):
        raise SystemExit('BERHENTI: sampel memicu cabang tara-ulang master (G-2/G-8); rekonstruksi tidak memodelkannya.')


def rantai(s):
    """Hitung ulang rantai Graduated dari sel dasar. Kembalikan {nama: (hasil kami, cache)}."""
    n = lambda sh, sel: s.n(sh, sel)  # noqa: E731
    g16, g17, g19 = n(P, 'G16'), n(P, 'G17'), n(P, 'G19')
    rho_udara = ((0.34848 * g19) - (0.009 * g17) * math.exp(0.061 * g16)) / (g16 + 273.15) / 1000
    rho_b, alfa = n(P, 'H100'), n(P, 'H101')

    hasil = {'rho_udara': (rho_udara, n(P, 'H99'))}
    t_semua, rho_semua, titik = [], [], {}

    for label, kol, _ in TITIK:
        kum = [n(I, f'{kol}{b}') for b in BARIS_KUM]
        m = [kum[i + 1] - kum[i] for i in range(10)]
        m_rata, m_stdev = sum(m) / len(m), stdev(m)

        meter, sensor = n(P, f'{kol}63'), n(P, f'{kol}64')
        t1, t2 = n(P, f'{kol}59') + meter + sensor, n(P, f'{kol}60') + meter + sensor
        r1, r2 = tanaka(s, t1), tanaka(s, t2)
        t_rata, rho_air = (t1 + t2) / 2, (r1 + r2) / 2
        v20 = (m_rata / rho_b) * ((rho_b - rho_udara) / (rho_air - rho_udara)) * (1 - (alfa * (t_rata - 20)))

        t_semua += [t1, t2]
        rho_semua += [r1, r2]
        titik[label] = {'m_rata': m_rata, 'm_stdev': m_stdev, 't_rata': t_rata, 'rho_air': rho_air, 'v20': v20}
        hasil.update({
            **{f'{label}_m_{i + 1}': (m[i], n(P, f'{kol}{BARIS_PINDAH[i]}')) for i in range(10)},
            f'{label}_m_rata': (m_rata, n(P, f'{kol}53')), f'{label}_m_stdev': (m_stdev, n(P, f'{kol}54')),
            f'{label}_t1': (t1, n(P, f'{kol}65')), f'{label}_t2': (t2, n(P, f'{kol}66')),
            f'{label}_t_rata': (t_rata, n(P, f'{kol}67')),
            f'{label}_rho_air_1': (r1, n(P, f'{kol}83')), f'{label}_rho_air_2': (r2, n(P, f'{kol}84')),
            f'{label}_rho_air': (rho_air, n(P, f'{kol}85')),
            f'{label}_v20': (v20, n(P, f'{kol}102')),
        })

    maks_stdev = max(t['m_stdev'] for t in titik.values())
    delta_rho = max(rho_semua) - min(rho_semua)
    h87 = delta_rho / 1.73
    p86 = n(P, 'P86')
    # Master: `(SQRT(P86^2)+(H87^2))` — kurung salah tempat (G-9, V-9); ditiru apa adanya.
    p87 = math.sqrt(p86 ** 2) + h87 ** 2

    # Budget (PERHITUNGAN U95%): J3 dari titik MAX; J5 dan J7 dari titik MIN; J4, J6, J8 sama untuk semua titik.
    j3, j4, j5 = titik['MAX']['m_rata'], rho_udara, titik['MIN']['rho_air']
    j6, j7, j8 = n(P, 'L100'), titik['MIN']['t_rata'], n(P, 'H101')

    res_neraca, u95_neraca = n(DB, 'AD15'), n(DB, 'AB15')
    u_massa = math.sqrt((res_neraca / math.sqrt(3)) ** 2 + (maks_stdev / 2) ** 2 + (u95_neraca / 2) ** 2)
    h15, h19 = n(U, 'H13') / n(U, 'H14'), n(U, 'H17') / n(U, 'H18')
    h21 = max(t_semua) - min(t_semua)
    h23 = h21 / (2 * math.sqrt(3))
    h25 = math.sqrt(h15 ** 2 + h19 ** 2 + h23 ** 2)

    muai = 1 - (j8 * (j7 - 20))
    d = [u_massa, 0.1 * j4, p87, 0.1 * j6, h25, 0.1 * j8, n(U, 'D42')]
    divisor = [n(U, f'E{b}') for b in BARIS_BUDGET]
    vi = [n(U, f'F{b}') for b in BARIS_BUDGET]
    ci = [
        ((j6 - j4) / (j6 * (j5 - j4))) * muai,
        j3 * ((j6 - j5) / (j6 * ((j5 - j4) ** 2))) * muai,
        ((j5 - j4) - j3 * ((j6 - j4)) / (j6 * ((j5 - j4)))) * muai,
        j3 * j4 / (j6 ** 2 * (j5 - j4)) * muai,
        (-j3 * j8 * (j6 - j4) * (j7 - 20) / (j6 * (j5 - j4))),
        -(j3 * (j6 - j4)) / (j6 * (j5 - j4)),
        1.0,
    ]
    uici = [x / dv * c for x, dv, c in zip(d, divisor, ci)]
    kuadrat = [x ** 2 for x in uici]
    uc = math.sqrt(sum(kuadrat))
    veff = (uc ** 4) / sum((x ** 2) / v for x, v in zip(kuadrat, vi))
    from scipy import stats
    k = float(stats.t.ppf(0.975, int(veff)))
    u = uc * k

    hasil.update({
        'maks_stdev': (maks_stdev, n(P, 'O54')),
        'delta_rho_air': (delta_rho, n(P, 'H86')), 'h87': (h87, n(P, 'H87')), 'p87': (p87, n(P, 'P87')),
        'suhu_maks': (max(t_semua), n(P, 'N67')), 'suhu_min': (min(t_semua), n(P, 'O67')),
        'j3': (j3, n(U, 'J3')), 'j4': (j4, n(U, 'J4')), 'j5': (j5, n(U, 'J5')), 'j7': (j7, n(U, 'J7')),
        'u_massa': (u_massa, n(U, 'F30')), 'h21': (h21, n(U, 'H21')), 'h25': (h25, n(U, 'H25')),
        **{f'ci_{36 + i}': (ci[i], n(U, f'H{36 + i}')) for i in range(7)},
        **{f'uici_{36 + i}': (uici[i], n(U, f'I{36 + i}')) for i in range(7)},
        'uc': (uc, n(U, 'I44')), 'veff': (veff, n(U, 'I45')),
        'u': (u, n(U, 'I47')), 'u_cetak': (max(u, n(U, 'J48')), n(U, 'J49')),
        '_k': (k, n(U, 'I46')),
    })
    return hasil


def titik_dari_sel(s, label, kol):
    return {
        'label': s.teks(P, f'{kol}57'),
        'nominal': s.sel(P, f'{kol}58'),
        'massa_kumulatif_g': s.deret(I, [f'{kol}{b}' for b in BARIS_KUM]),
        'massa_pemindahan_g': s.deret(P, [f'{kol}{b}' for b in BARIS_PINDAH]),
        'massa_rata_rata_g': s.sel(P, f'{kol}53'),
        'stdev_massa_g': s.sel(P, f'{kol}54'),
        'suhu_air_baca_c': s.deret(I, [f'{kol}50', f'{kol}51']),
        'suhu_air_baca_rata_rata_c': s.sel(P, f'{kol}61'),
        'suhu_indeks_c': s.sel(P, f'{kol}62'),
        'koreksi_meter_c': s.sel(P, f'{kol}63'),
        'koreksi_sensor_c': s.sel(P, f'{kol}64'),
        'suhu_air_terkoreksi_c': s.deret(P, [f'{kol}65', f'{kol}66']),
        'suhu_rata_rata_c': s.sel(P, f'{kol}67'),
        'rho_air_ulangan': s.deret(P, [f'{kol}83', f'{kol}84']),
        'rho_air_rata_rata': s.sel(P, f'{kol}85'),
        'v20': s.sel(P, f'{kol}102'),
        'deviasi_ml': s.sel(P, f'{kol}103'),
        'deviasi_ul': s.sel(P, f'{kol}104'),
        'mpe_tersembunyi': mpe_tersembunyi(s, label),
    }


# Blok MPE/PASS tersembunyi di luar area cetak (`SERTIFIKAT!AC6:AM26`), per titik:
# (nominal ml, indeks pita, MPE, |koreksi| µl, status). Tidak tercetak, tidak jadi vonis aplikasi.
SEL_MPE = {
    'MIN': ('AE8', 'AM9', 'AE10', 'AE11', 'AD12'),
    'MID': ('AE16', 'AM17', 'AE18', 'AE19', 'AD20'),
    'MAX': ('AE22', 'AM23', 'AE24', 'AE25', 'AD26'),
}


def mpe_tersembunyi(s, label):
    nominal, indeks, mpe, koreksi, status = SEL_MPE[label]
    return {
        'nominal_ml': s.sel(S, nominal),
        'indeks': s.sel(S, indeks),
        'mpe_ul': s.opsional(S, mpe),
        'rumus_mpe': s.rumus(S, mpe),
        'koreksi_mutlak_ul': s.sel(S, koreksi),
        'status': s.opsional(S, status),
    }


def satu(sumber_dir, kode):
    path = os.path.join(sumber_dir, BERKAS[kode])
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)

    if s.nilai(I, 'Y19') != NERACA:
        raise SystemExit(f'BERHENTI {kode}: neraca bukan {NERACA}; rekonstruksi memakai sel DATABASE neraca itu.')
    periksa_cabang_tidak_dipakai(s)

    r = rantai(s)
    # k (TINV Excel vs scipy pada derajat bebas dipotong) beda sampai ~3e-11 relatif; U dan U cetak mewarisinya.
    bergantung_k = ('_k', 'u', 'u_cetak')
    selisih = max(rel(a, b) for nama, (a, b) in r.items() if nama not in bergantung_k)
    selisih_k = max(rel(*r[nama]) for nama in bergantung_k)
    if selisih > TOL or selisih_k > TOL_K:
        raise SystemExit(f'BERHENTI {kode}: rekonstruksi menyimpang dari cache (rantai {selisih:.3e}, k {selisih_k:.3e}); '
                         'pembacaan rumus yang harus diperiksa, bukan fixture.')

    # Sel sertifikat harus sama dengan sel yang dirujuk (Q24 = U95% J49, V25 = k I46, N = V20, E = nominal, S = N − E).
    sambungan = max(
        rel(s.n(S, 'Q24'), s.n(U, 'J49')), rel(s.n(S, 'V25'), s.n(U, 'I46')),
        *(max(
            rel(s.n(S, f'N{b}'), s.n(P, f'{kol}102')), rel(s.n(S, f'E{b}'), s.n(P, f'{kol}26')),
            rel(s.n(S, f'S{b}'), s.n(S, f'N{b}') - s.n(S, f'E{b}')),
        ) for _, kol, b in TITIK),
    )
    if sambungan > TOL:
        raise SystemExit(f'BERHENTI {kode}: sel SERTIFIKAT tidak sama dengan sel yang dirujuknya ({sambungan:.3e}).')

    out = {
        'berkas_sha256_12': sha[:12],
        'alat': {
            'jenis_kode': s.sel(I, 'E5'),
            'sub_jenis_kode': s.sel(I, 'E6'),
            'jenis': s.teks(I, 'Y15'),
            'pemindahan': s.teks(I, 'Y23'),
            'rentang_ukur_diketik_ml': s.sel(I, 'E14'),
            'kapasitas_ml': s.sel(I, 'E15'),
            'satuan': s.teks(I, 'G15'),
            'resolusi_ml': s.sel(I, 'E16'),
            'suhu_dasar_c': s.sel(I, 'E17'),
            'kelas': s.teks(I, 'I17'),
            'neraca': s.teks(I, 'Y19'),
        },
        'masukan_diketik': {
            'suhu_ruang_awal_akhir_c': s.deret(I, ['E22', 'F22']),
            'kelembaban_awal_akhir_pct': s.deret(I, ['E23', 'F23']),
            'tekanan_awal_akhir_hpa': s.deret(I, ['E25', 'F25']),
            'termohigrometer': s.teks(I, 'E24'),
        },
        'titik': [titik_dari_sel(s, label, kol) for label, kol, _ in TITIK],
        'lingkungan': {
            **{
                p: {
                    'average': s.sel(P, f'G{b}'), 'indexed_value': s.sel(P, f'H{b}'), 'koreksi': s.sel(P, f'I{b}'),
                    'delta': s.sel(P, f'L{b}'), 'u95_std_th': s.sel(P, f'N{b}'), 'u95_sertifikat': s.sel(P, f'P{b}'),
                    'rumus_indeks': s.rumus(P, f'H{b}'), 'rumus_u95_std_th': s.rumus(P, f'N{b}'),
                }
                for p, b in (('suhu', 16), ('kelembaban', 17), ('tekanan', 19))
            },
            # Tabel indeks tekanan Thermobarometer Lutron yang dibaca `H19`: indeks (`K`) dan koreksinya (`M`).
            'tabel_tekanan_indeks_hpa': s.deret(DB, [f'K{b}' for b in range(32, 41)]),
            'tabel_tekanan_koreksi_hpa': s.deret(DB, [f'M{b}' for b in range(32, 41)]),
        },
        'hitung': {
            'rho_udara': s.sel(P, 'H99'),
            'rho_anak_timbangan': s.sel(P, 'H100'),
            'gamma': s.sel(P, 'H101'),
            'suhu_maks_c': s.sel(P, 'N67'),
            'suhu_min_c': s.sel(P, 'O67'),
            'maks_stdev_g': s.sel(P, 'O54'),
            'delta_rho_air': s.sel(P, 'H86'),
            'u_rho_air_h87': s.sel(P, 'H87'),
            'u_tanaka_p86': s.sel(P, 'P86'),
            'u_rho_air_p87': s.sel(P, 'P87'),
            'rumus_p87': s.rumus(P, 'P87'),
            'jenis_sel_rho_anak_timbangan': s.jenis(P, 'H100'),
            'jenis_sel_gamma': s.jenis(P, 'H101'),
            # Rumus m4/m7 titik MIN/MID/MAX (G-2, G-8): sampel tidak memicu cabang tara-ulang (diperiksa di atas).
            'rumus_m4': {label: s.rumus(P, f'{kol}45') for label, kol, _ in TITIK},
            'rumus_m7': {label: s.rumus(P, f'{kol}48') for label, kol, _ in TITIK},
            # Kolom koreksi massa `+ME` (label `PERHITUNGAN!F52`): kosong di sampel, diperiksa di atas.
            'sel_me_kosong': [f'{P}!{kol}52' for _, kol, _ in TITIK],
        },
        'budget': {
            'masukan': {
                'massa_j3': s.sel(U, 'J3'), 'rho_udara_j4': s.sel(U, 'J4'), 'rho_air_j5': s.sel(U, 'J5'),
                'rho_anak_timbangan_j6': s.sel(U, 'J6'), 'suhu_air_j7': s.sel(U, 'J7'), 'gamma_j8': s.sel(U, 'J8'),
            },
            'neraca': {
                'resolusi_g': s.sel(DB, 'AD15'), 'u95_neraca_g': s.sel(DB, 'AB15'),
                'u_resolusi_g': s.sel(U, 'F27'), 'u_stdev_g': s.sel(U, 'F28'), 'u_timbang_g': s.sel(U, 'F29'),
                'u_massa_g': s.sel(U, 'F30'),
            },
            'suhu': {
                'u95_termometer': s.sel(U, 'H13'), 'u_termometer': s.sel(U, 'H15'), 'u95_sensor': s.sel(U, 'H17'),
                'u_sensor': s.sel(U, 'H19'), 'rentang_c': s.sel(U, 'H21'), 'u_rentang': s.sel(U, 'H23'),
                'u_suhu_c': s.sel(U, 'H25'),
            },
            'baris': [
                {
                    'nama': s.teks(U, f'A{b}'), 'distribusi': s.teks(U, f'C{b}'),
                    'u_diperluas': s.sel(U, f'D{b}'), 'pembagi': s.sel(U, f'E{b}'),
                    'vi': s.sel(U, f'F{b}'), 'ui': s.sel(U, f'G{b}'), 'ci': s.sel(U, f'H{b}'),
                    'uici': s.sel(U, f'I{b}'), 'uici_kuadrat': s.sel(U, f'J{b}'), 'uici_pangkat4_per_vi': s.sel(U, f'K{b}'),
                    'jenis_d': s.jenis(U, f'D{b}'), 'jenis_e': s.jenis(U, f'E{b}'), 'jenis_h': s.jenis(U, f'H{b}'),
                }
                for b in BARIS_BUDGET
            ],
            'jumlah_uici': s.sel(U, 'I43'),
            'jumlah_uici_kuadrat': s.sel(U, 'J43'),
            'jumlah_k': s.sel(U, 'K43'),
            'uc': s.sel(U, 'I44'),
            'veff': s.sel(U, 'I45'),
            'k': s.sel(U, 'I46'),
            'u': s.sel(U, 'I47'),
            'cmc': s.sel(U, 'J48'),
            'u_cetak': s.sel(U, 'J49'),
            'label_koreksi_rumus': s.teks(U, 'D6'),
        },
        'sertifikat': {
            'nominal': [cetak(s, S, f'E{b}') for _, _, b in TITIK],
            'v20': [cetak(s, S, f'N{b}') for _, _, b in TITIK],
            'koreksi': [cetak(s, S, f'S{b}') for _, _, b in TITIK],
            'u95': cetak(s, S, 'Q24'),
            'k': cetak(s, S, 'V25'),
            'suhu_ruang': cetak(s, S, 'U11'),
            'kelembaban': cetak(s, S, 'U12'),
            'tekanan': cetak(s, S, 'U13'),
            'u95_suhu_ruang': cetak(s, S, 'X11'),
            'u95_kelembaban': cetak(s, S, 'X12'),
            'u95_tekanan': cetak(s, S, 'X13'),
        },
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': selisih,
            'selisih_relatif_k_u_terhadap_cache': selisih_k,
            'selisih_relatif_sel_sertifikat': sambungan,
            'catatan': 'rantai dihitung ulang dari sel dasar (massa per pemindahan, rho udara, suhu terkoreksi, rho air Tanaka, '
                       'V20 tiga titik, tujuh komponen, uc, v_eff, k = TINV, U, MAX(U; CMC)); k pakai '
                       'scipy.stats.t.ppf(0.975, floor(v_eff))',
        },
    }
    out['audit_sel'] = s.audit()
    # Daftar teknis, tidak dipakai tes: cukup jumlah dan sel array.
    jumlah_konstanta = len(out['audit_sel']['sel_konstanta'])
    del out['audit_sel']['sel_konstanta']
    out['audit_sel']['jumlah_konstanta'] = jumlah_konstanta
    return out


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    os.makedirs(KELUAR, exist_ok=True)
    try:
        sampel = {kode: satu(sys.argv[1], kode) for kode in BERKAS}
    except SandiTidakAda as e:
        raise SystemExit(f'BERHENTI: variabel lingkungan {e} tidak ada.')
    kepala = {
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-piston-volume-graduated.py',
        '_catatan': 'Disalin dari nilai-cache workbook master Piston Volume Graduated (alamat sel di tiap nilai). Tanpa nama/alamat '
                    'pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi. '
                    'Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, 'piston-volume-graduated.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, 'sampel': sampel}, f, ensure_ascii=False, indent=2)
        f.write('\n')
    print('selesai:', KELUAR)
    for kode, v in sampel.items():
        print(kode, 'rekonstruksi', f"{v['rekonstruksi']['selisih_relatif_maks_terhadap_cache']:.2e}",
              'k', f"{v['rekonstruksi']['selisih_relatif_k_u_terhadap_cache']:.2e}",
              'sertifikat', f"{v['rekonstruksi']['selisih_relatif_sel_sertifikat']:.2e}")


if __name__ == '__main__':
    main()
