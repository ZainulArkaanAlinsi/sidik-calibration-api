"""Bangun tests/Fixtures/paritas/piston-volume-fixed.json dari workbook master Piston Volume Fixed.

Bahan uji PARITAS aplikasi-lawan-Excel untuk keluarga Fixed (`tests/Feature/Paritas/ParitasPistonVolumeFixedTest.php`):
satu Piston Pipette 10 mL, titik tunggal, sepuluh pemindahan, timbangan Analytical Balance. MASUKAN yang diketik dan
NILAI tiap tahap hitungan Excel, masing-masing dengan alamat sel sumbernya (`SHEET!SEL`), disalin apa adanya dari
nilai-cache workbook. Keluarannya BUKAN keluaran PHP dan tidak boleh disunting dengan tangan.

Pembantu (`buka`, `Sumber`, `cetak`, `rel`) diimpor dari `gen-fixture-paritas-viscometer.py` (berkas itu tidak
diubah).

## Aturan keras

- Sandi workbook HANYA dari variabel lingkungan `SIDIK_MASTER_SANDI` (dibaca lewat `os.environ` di `buka`),
  dibuka di memori. Tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak dan tidak ditulis.
- Fixture TIDAK memuat nama/alamat pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, maupun
  nama teknisi: hanya sel angka dan label jenis yang disebut di bawah yang dibaca.
- Angka acuan = nilai-cache sel. Rekonstruksi rantai dari sel dasar (massa per pemindahan, ρ udara, suhu
  terkoreksi, ρ air Tanaka, V20, tujuh komponen, uc, v_eff, k, U, lantai CMC) hanya untuk memastikan pembacaan
  kami atas rumus benar. Selisih relatif terbesar dicatat di fixture; di atas 1e-11 (k: 1e-9, karena TINV vs
  scipy) skrip berhenti.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-piston-volume-fixed.py <folder-Downloads>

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
    'PF-10': 'Master Olah Data_Fixed Piston Volume.xlsm',
}

BARIS_M = range(33, 44)  # INPUT DATA!H33:H43 = M0..M10 (massa kumulatif)
BARIS_BUDGET = range(36, 43)  # PERHITUNGAN U95%!36..42 = tujuh komponen


def stdev(x):
    """STDEV Excel: simpangan baku sampel (pembagi n-1)."""
    n = len(x)
    m = sum(x) / n
    return math.sqrt(sum((v - m) ** 2 for v in x) / (n - 1))


def tanaka(s, z):
    a1, a2, a3, a4, a5 = (s.n(P, f'Q{b}') for b in range(53, 58))
    return a5 * (1 - (((z + a1) ** 2) * (z + a2)) / (a3 * (z + a4))) / 1000


def rantai(s):
    """Hitung ulang rantai Fixed dari sel dasar. Kembalikan {nama: (hasil kami, cache)}."""
    n = lambda sh, sel: s.n(sh, sel)  # noqa: E731
    g15, g16, g18 = n(P, 'G15'), n(P, 'G16'), n(P, 'G18')
    rho_udara = ((0.34848 * g18) - (0.009 * g16) * math.exp(0.061 * g15)) / (g15 + 273.15) / 1000

    kum = [n(I, f'H{b}') for b in BARIS_M]
    m = [kum[i + 1] - kum[i] for i in range(10)]
    m_rata, m_stdev = sum(m) / len(m), stdev(m)

    meter, sensor = n(P, 'H50'), n(P, 'H51')
    t1, t2 = n(P, 'H46') + meter + sensor, n(P, 'H47') + meter + sensor
    r1, r2 = tanaka(s, t1), tanaka(s, t2)
    rho_air, t_rata = (r1 + r2) / 2, (t1 + t2) / 2
    rho_at, gamma = n(P, 'H61'), n(P, 'H62')
    v20 = m_rata * (1 / (rho_air - rho_udara)) * (1 - (rho_udara / rho_at)) * (1 - (gamma * (t_rata - 20)))

    hasil = {
        'rho_udara': (rho_udara, n(P, 'H60')),
        **{f'm_{i + 1}': (m[i], n(P, f'H{28 + i}')) for i in range(10)},
        'm_rata': (m_rata, n(P, 'H39')), 'm_stdev': (m_stdev, n(P, 'H40')),
        't1': (t1, n(P, 'H52')), 't2': (t2, n(P, 'H53')), 't_rata': (t_rata, n(P, 'H54')),
        'rho_air_1': (r1, n(P, 'L46')), 'rho_air_2': (r2, n(P, 'L47')), 'rho_air': (rho_air, n(P, 'L48')),
        'v20': (v20, n(P, 'H63')),
    }

    # Budget (PERHITUNGAN U95%): J3..J8 = m̄, ρ udara, ρ air, ρAT, t, γ.
    j3, j4, j5, j6, j7, j8 = m_rata, rho_udara, rho_air, n(U, 'J6'), t_rata, gamma
    u_massa = math.sqrt((n(DB, 'AD13') / math.sqrt(3)) ** 2 + (m_stdev / 2) ** 2 + (n(DB, 'AB13') / 2) ** 2)
    h15, h19 = n(U, 'H13') / n(U, 'H14'), n(U, 'H17') / n(U, 'H18')
    h23 = (max(t1, t2) - min(t1, t2)) / (2 * math.sqrt(3))
    h25 = math.sqrt(h15 ** 2 + h19 ** 2 + h23 ** 2)
    q59 = math.sqrt(((1 / 1000000) / 2) ** 2 + (max(r1, r2) - min(r1, r2)) ** 2)

    muai = 1 - (j8 * (j7 - 20))
    d = [u_massa, 0.1 * j4, q59, 0.1 * j6, h25, 0.1 * j8, n(U, 'D42')]
    divisor = [n(U, f'E{b}') for b in BARIS_BUDGET]
    vi = [n(U, f'F{b}') for b in BARIS_BUDGET]
    ci = [
        ((j6 - j4) / (j6 * (j5 - j4))) * muai,
        j3 * ((j6 - j5) / (j6 * ((j5 - j4) ** 2))) * muai,
        ((j5 - j4) - j3 * (j6 - j4) / (j6 * (j5 - j4))) * muai,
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
        'u_massa': (u_massa, n(U, 'F30')), 'h25': (h25, n(U, 'H25')), 'q59': (q59, n(P, 'Q59')),
        **{f'ci_{36 + i}': (ci[i], n(U, f'H{36 + i}')) for i in range(7)},
        **{f'uici_{36 + i}': (uici[i], n(U, f'I{36 + i}')) for i in range(7)},
        'uc': (uc, n(U, 'I44')), 'veff': (veff, n(U, 'I45')),
        'u': (u, n(U, 'I47')), 'u_cetak': (max(u, n(U, 'J48')), n(U, 'J49')),
        '_k': (k, n(U, 'I46')),
    })
    return hasil


def satu(sumber_dir, kode):
    path = os.path.join(sumber_dir, BERKAS[kode])
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)

    r = rantai(s)
    # k (TINV Excel vs scipy pada derajat bebas dipotong) beda sampai ~3e-11 relatif; U dan U cetak mewarisinya.
    bergantung_k = ('_k', 'u', 'u_cetak')
    selisih = max(rel(a, b) for nama, (a, b) in r.items() if nama not in bergantung_k)
    selisih_k = max(rel(*r[nama]) for nama in bergantung_k)
    if selisih > TOL or selisih_k > TOL_K:
        raise SystemExit(f'BERHENTI {kode}: rekonstruksi menyimpang dari cache (rantai {selisih:.3e}, k {selisih_k:.3e}); '
                         'pembacaan rumus yang harus diperiksa, bukan fixture.')

    # Sel sertifikat harus sama dengan sel yang dirujuk (Q22 = U95% J49, V23 = k I46, N21 = V20, S21 = N21 − E21).
    sambungan = max(
        rel(s.n(S, 'Q22'), s.n(U, 'J49')), rel(s.n(S, 'V23'), s.n(U, 'I46')),
        rel(s.n(S, 'N21'), s.n(P, 'H63')), rel(s.n(S, 'S21'), s.n(S, 'N21') - s.n(S, 'E21')),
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
            'kapasitas_diketik_ml': s.sel(I, 'E14'),
            'kapasitas_ml': s.sel(I, 'E15'),
            'satuan': s.teks(I, 'G15'),
            'suhu_dasar_c': s.sel(I, 'E16'),
            'kelas': s.teks(I, 'I16'),
            'neraca': s.teks(I, 'Y19'),
        },
        'masukan_diketik': {
            'suhu_ruang_awal_akhir_c': s.deret(I, ['E21', 'F21']),
            'kelembaban_awal_akhir_pct': s.deret(I, ['E22', 'F22']),
            'tekanan_awal_akhir_hpa': s.deret(I, ['E24', 'F24']),
            'termohigrometer': s.teks(I, 'E23'),
            # M1..M10 diketik lab sebagai rumus `=massa sebelumnya + pemindahan`; yang dibaca nilai hasilnya.
            'massa_kumulatif_g': s.deret(I, [f'H{b}' for b in BARIS_M]),
            'jenis_sel_kumulatif': [s.jenis(I, f'H{b}') for b in BARIS_M],
            'suhu_air_awal_akhir_c': s.deret(I, ['H49', 'H50']),
        },
        'titik': {
            'nominal': s.sel(P, 'F25'),
            'massa_pemindahan_g': s.deret(P, [f'H{b}' for b in range(28, 38)]),
            'massa_rata_rata_g': s.sel(P, 'H39'),
            'stdev_massa_g': s.sel(P, 'H40'),
            'suhu_air_baca_rata_rata_c': s.sel(P, 'H48'),
            'suhu_indeks_c': s.sel(P, 'H49'),
            'koreksi_meter_c': s.sel(P, 'H50'),
            'koreksi_sensor_c': s.sel(P, 'H51'),
            'suhu_air_terkoreksi_c': s.deret(P, ['H52', 'H53']),
            'suhu_rata_rata_c': s.sel(P, 'H54'),
            'rho_air_ulangan': s.deret(P, ['L46', 'L47']),
            'rho_air_rata_rata': s.sel(P, 'L48'),
            'v20': s.sel(P, 'H63'),
            'deviasi': {'sel': f'{S}!S21', 'nilai': s.n(S, 'S21')},
        },
        'lingkungan': {
            **{
                p: {
                    'average': s.sel(P, f'G{b}'), 'indexed_value': s.sel(P, f'H{b}'), 'koreksi': s.sel(P, f'I{b}'),
                    'delta': s.sel(P, f'L{b}'), 'u95_std_th': s.sel(P, f'N{b}'), 'u95_sertifikat': s.sel(P, f'P{b}'),
                    'rumus_u95_std_th': s.rumus(P, f'N{b}'),
                }
                for p, b in (('suhu', 15), ('kelembaban', 16), ('tekanan', 18))
            },
            # Kolom "Uncertainty ±" tekanan di tabel Thermobarometer (`DATABASE!N32`), yang `N18` seharusnya baca.
            'u95_tekanan_database_n32': s.sel(DB, 'N32'),
        },
        'hitung': {
            'rho_udara': s.sel(P, 'H60'),
            'rho_anak_timbangan': s.sel(P, 'H61'),
            'gamma': s.sel(P, 'H62'),
            'suhu_maks_c': s.sel(P, 'J41'),
            'suhu_min_c': s.sel(P, 'J42'),
            'delta_rho_air': s.sel(P, 'L40'),
            'u_rho_air_q59': s.sel(P, 'Q59'),
            'jenis_sel_rho_anak_timbangan': s.jenis(P, 'H61'),
            'jenis_sel_gamma': s.jenis(P, 'H62'),
        },
        'budget': {
            'masukan': {
                'massa_j3': s.sel(U, 'J3'), 'rho_udara_j4': s.sel(U, 'J4'), 'rho_air_j5': s.sel(U, 'J5'),
                'rho_anak_timbangan_j6': s.sel(U, 'J6'), 'suhu_air_j7': s.sel(U, 'J7'), 'gamma_j8': s.sel(U, 'J8'),
            },
            'neraca': {
                'resolusi_g': s.sel(DB, 'AD13'), 'u95_neraca_g': s.sel(DB, 'AB13'),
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
            'nominal': cetak(s, S, 'E21'),
            'v20': cetak(s, S, 'N21'),
            'koreksi': cetak(s, S, 'S21'),
            'u95': cetak(s, S, 'Q22'),
            'k': cetak(s, S, 'V23'),
            'suhu_ruang': cetak(s, S, 'U11'),
            'kelembaban': cetak(s, S, 'U12'),
            'tekanan': cetak(s, S, 'U13'),
            'u95_suhu_ruang': cetak(s, S, 'X11'),
            'u95_kelembaban': cetak(s, S, 'X12'),
            'u95_tekanan': cetak(s, S, 'X13'),
        },
        # Blok MPE/PASS tersembunyi di luar area cetak (`SERTIFIKAT!AC6:AF12`): tidak tercetak, tidak jadi vonis aplikasi.
        'mpe_tersembunyi': {
            'mpe_ul': s.sel(S, 'AE10'),
            'koreksi_mutlak_ul': s.sel(S, 'AE11'),
            'status': s.teks(S, 'AD12'),
        },
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': selisih,
            'selisih_relatif_k_u_terhadap_cache': selisih_k,
            'selisih_relatif_sel_sertifikat': sambungan,
            'catatan': 'rantai dihitung ulang dari sel dasar (massa per pemindahan, ρ udara, suhu terkoreksi, ρ air Tanaka, '
                       'V20, tujuh komponen, uc, v_eff, k = TINV, U, MAX(U; CMC)); k pakai scipy.stats.t.ppf(0.975, floor(v_eff))',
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
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-piston-volume-fixed.py',
        '_catatan': 'Disalin dari nilai-cache workbook master Piston Volume Fixed (alamat sel di tiap nilai). Tanpa nama/alamat '
                    'pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi. '
                    'Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, 'piston-volume-fixed.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, 'sampel': sampel}, f, ensure_ascii=False, indent=2)
        f.write('\n')
    print('selesai:', KELUAR)
    for kode, v in sampel.items():
        print(kode, 'rekonstruksi', f"{v['rekonstruksi']['selisih_relatif_maks_terhadap_cache']:.2e}",
              'k', f"{v['rekonstruksi']['selisih_relatif_k_u_terhadap_cache']:.2e}",
              'sertifikat', f"{v['rekonstruksi']['selisih_relatif_sel_sertifikat']:.2e}")


if __name__ == '__main__':
    main()
