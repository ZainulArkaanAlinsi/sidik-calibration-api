"""Bangun tests/Fixtures/paritas/volumetrik-graduated.json dari workbook master Volumetric Graduated (2026).

Bahan uji PARITAS aplikasi-lawan-Excel untuk keluarga Graduated (`tests/Feature/Paritas/ParitasVolumetrikGraduatedTest.php`):
satu Gelas Ukur 100 mL dengan tiga titik skala (10, 50, 100 mL; titik 4 dan 5 workbook kosong). MASUKAN yang
diketik dan NILAI tiap tahap hitungan Excel, masing-masing dengan alamat sel sumbernya (`SHEET!SEL`), disalin apa
adanya dari nilai-cache workbook. Keluarannya BUKAN keluaran PHP dan tidak boleh disunting dengan tangan.

Pembantu (`buka`, `Sumber`, `cetak`, `rel`) diimpor dari `gen-fixture-paritas-viscometer.py` (berkas itu tidak
diubah); `Sumber.rumus` mengenali rumus array (`ArrayFormula.text`).

## Aturan keras

- Sandi workbook HANYA dari variabel lingkungan `SIDIK_MASTER_SANDI` (dibaca lewat `os.environ` di `buka`),
  dibuka di memori. Tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak dan tidak ditulis.
- Fixture TIDAK memuat nama/alamat pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, maupun
  nama teknisi: hanya sel angka dan label jenis yang disebut di bawah yang dibaca.
- Angka acuan = nilai-cache sel. Rekonstruksi rantai dari sel dasar (ρ udara, suhu terkoreksi, ρ air, V20,
  keterulangan dengan lima nol hantu, MAX/rata-rata agregat, delapan komponen, uc, v_eff, k, U, lantai CMC)
  hanya untuk memastikan pembacaan kami atas rumus benar. Selisih relatif terbesar dicatat di fixture; di atas
  1e-11 (k: 1e-9, karena TINV vs scipy) skrip berhenti.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-volumetrik-graduated.py <folder-Downloads>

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

I, P, U, S = 'INPUT DATA', 'PERHITUNGAN', 'PERHITUNGAN U95%', 'SERTIFIKAT'

BERKAS = {
    'GU-100': '(New) Master Olah Data_Graduated Volumetric Glassware _ 2026.xlsm',
}

# Tiga titik terisi: kolom PERHITUNGAN/INPUT DATA (nominal, berat kosong, massa), kolom suhu INPUT DATA, baris sertifikat.
TITIK = [
    {'ke': 1, 'kol': 'H', 'kol_suhu': 'I', 'baris_suhu_z': 32, 'baris_sert': 21},
    {'ke': 2, 'kol': 'J', 'kol_suhu': 'K', 'baris_suhu_z': 35, 'baris_sert': 22},
    {'ke': 3, 'kol': 'L', 'kol_suhu': 'M', 'baris_suhu_z': 38, 'baris_sert': 23},
]
NOL_HANTU = 5  # `H55 = STDEV(IFERROR(H54:Q54,""))`: I54, K54, M54, O54, Q54 kosong dibaca 0 (N54, P54 galat jadi teks)

DIVISOR = [2.0, math.sqrt(3), 2.0, math.sqrt(3), 2.0, math.sqrt(3), 1.7320508075688772, 1.0]
VI = [18.0, 50.0, 60.0, 50.0, 60.0, 40.0, 50.0, 2.0]


def stdev(x):
    """STDEV Excel: simpangan baku sampel (pembagi n-1)."""
    n = len(x)
    m = sum(x) / n
    return math.sqrt(sum((v - m) ** 2 for v in x) / (n - 1))


def rantai(s):
    """Hitung ulang rantai Graduated dari sel dasar. Kembalikan {nama: (hasil kami, cache)}."""
    n = lambda sh, sel: s.n(sh, sel)  # noqa: E731
    g16, g17, g19 = n(P, 'G16'), n(P, 'G17'), n(P, 'G19')
    rho_udara = ((0.34848 * g19) - (0.009 * g17) * math.exp(0.061 * g16)) / (g16 + 273.15) / 1000
    rho_at, gamma = n(P, 'H87'), n(P, 'H88')

    hasil = {'rho_udara': (rho_udara, n(P, 'H86'))}
    massa_rata, rho_rata, stdev_v20, semua_suhu = [], [], [], []

    for t in TITIK:
        c, cs, b0 = t['kol'], t['kol_suhu'], t['baris_suhu_z']
        massa, suhu, rho, v20 = [], [], [], []
        for i in range(3):
            m = n(I, f'{c}{38 + i}') - n(I, f'{c}{33 + i}')
            baris = b0 + i
            z = n(I, f'{cs}{38 + i}') + n(P, f'X{baris}') + n(P, f'Y{baris}')
            r = 0.99997495 * (1 - (((z + (-3.983035)) ** 2) * (z + 301.797)) / (522528.9 * (z + 69.34881)))
            v = m * (1 / (r - rho_udara) * (1 - (rho_udara / rho_at) * (1 - (gamma * (z - 20)))))
            massa.append(m), suhu.append(z), rho.append(r), v20.append(v)
            hasil[f'z_{baris}'] = (z, n(P, f'Z{baris}'))
        rata = lambda x: sum(x) / len(x)  # noqa: E731
        massa_rata.append(rata(massa)), rho_rata.append(rata(rho)), stdev_v20.append(stdev(v20))
        semua_suhu += suhu
        k = t['ke']
        hasil.update({
            f'massa_rata_{k}': (rata(massa), n(P, f'{c}38')),
            f'stdev_massa_{k}': (stdev(massa), n(P, f'{c}39')),
            f'suhu_rata_{k}': (rata(suhu), n(P, f'{c}43')),
            f'rho_rata_{k}': (rata(rho), n(P, f'{c}48')),
            f'v20_{k}': (rata(v20), n(P, f'{c}53')),
            f'stdev_v20_{k}': (stdev(v20), n(P, f'{c}54')),
            f'deviasi_{k}': (rata(v20) - n(P, f'{c}26'), n(P, f'{c}90')),
        })

    r38, r85 = max(massa_rata), max(rho_rata)
    z47, z48, z49 = max(semua_suhu), min(semua_suhu), sum(semua_suhu) / len(semua_suhu)
    h55 = stdev(stdev_v20 + [0.0] * NOL_HANTU)
    hasil.update({
        'r38': (r38, n(P, 'R38')), 'r85': (r85, n(P, 'R85')),
        'z47': (z47, n(P, 'Z47')), 'z48': (z48, n(P, 'Z48')), 'z49': (z49, n(P, 'Z49')),
        'h55': (h55, n(P, 'H55')),
    })

    # Budget (PERHITUNGAN U95%): J3..J8 = R38, ρ udara, R85, ρAT, Z49, γ.
    j3, j4, j5, j6, j7, j8 = r38, rho_udara, r85, rho_at, z49, gamma
    c13, c17 = n(U, 'C13'), n(U, 'C17')
    c20 = math.sqrt((c13 / 2) ** 2 + (c17 / math.sqrt(n(U, 'C18'))) ** 2)
    h15, h19 = n(U, 'H13') / n(U, 'H14'), n(U, 'H17') / n(U, 'H18')
    h23 = (z47 - z48) / (2 * math.sqrt(3))
    h25 = math.sqrt(h15 ** 2 + h19 ** 2 + h23 ** 2)
    b28 = n(U, 'B27') / (2 * math.sqrt(3))

    faktor = 1 - (j8 * (j7 - 20))
    ci_rho = j3 * ((j6 - j5) / (j6 * ((j5 - j4) ** 2))) * faktor
    d = [c20, 0.1 * j4, n(U, 'D38'), 0.1 * j6, h25, 0.1 * j8, b28, h55 / math.sqrt(3)]
    ci = [
        ((j6 - j4) / (j6 * (j5 - j4))) * faktor,
        ci_rho,
        -ci_rho,
        j3 * j4 / (j6 ** 2 * (j5 - j4)) * faktor,
        (-j3 * j8 * (j6 - j4) * (j7 - 20) / (j6 * (j5 - j4))),
        -(j3 * (j6 - j4)) / (j6 * (j5 - j4)),
        1.0,
        1.0,
    ]
    ui = [x / dv for x, dv in zip(d, DIVISOR)]
    uici = [a * b for a, b in zip(ui, ci)]
    j = [x ** 2 for x in uici]
    k44 = sum((x ** 2) / v for x, v in zip(j, VI))
    uc = math.sqrt(sum(j))
    veff = (uc ** 4) / k44
    from scipy import stats
    k = float(stats.t.ppf(0.975, int(veff)))
    u = uc * k
    cmc = n(U, 'J49')
    hasil.update({
        'c20': (c20, n(U, 'C20')), 'h25': (h25, n(U, 'H25')), 'b28': (b28, n(U, 'B28')),
        **{f'uici_{36 + i}': (uici[i], n(U, f'I{36 + i}')) for i in range(8)},
        'uc': (uc, n(U, 'I45')), 'veff': (veff, n(U, 'I46')),
        'u': (u, n(U, 'I48')), 'u_cetak': (max(u, cmc), n(U, 'J50')),
        '_k': (k, n(U, 'I47')),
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

    # Sel sertifikat harus sama dengan sel yang dirujuk (Q26 = U95% J50, V27 = k I47, N21:N23 = V20 PERHITUNGAN).
    sambungan = max(
        rel(s.n(S, 'Q26'), s.n(U, 'J50')), rel(s.n(S, 'V27'), s.n(U, 'I47')),
        *[rel(s.n(S, f"N{t['baris_sert']}"), s.n(P, f"{t['kol']}89")) for t in TITIK],
        *[rel(s.n(S, f"S{t['baris_sert']}"), s.n(S, f"N{t['baris_sert']}") - s.n(S, f"E{t['baris_sert']}")) for t in TITIK],
    )
    if sambungan > TOL:
        raise SystemExit(f'BERHENTI {kode}: sel SERTIFIKAT tidak sama dengan sel yang dirujuknya ({sambungan:.3e}).')

    titik = []
    for t in TITIK:
        c, cs, b0, bs = t['kol'], t['kol_suhu'], t['baris_suhu_z'], t['baris_sert']
        titik.append({
            'titik_ke': t['ke'],
            'masukan_diketik': {
                'nominal_ml': s.sel(I, f'{c}32'),
                'kosong_g': s.deret(I, [f'{c}33', f'{c}34', f'{c}35']),
                # Sel berat isi diketik lab sebagai rumus `=massa+berat kosong`; yang dibaca nilai hasilnya.
                'isi_g': s.deret(I, [f'{c}38', f'{c}39', f'{c}40']),
                'jenis_sel_isi': [s.jenis(I, f'{c}{b}') for b in (38, 39, 40)],
                'suhu_air_c': s.deret(I, [f'{cs}38', f'{cs}39', f'{cs}40']),
            },
            'hitung': {
                'nominal': s.sel(P, f'{c}26'),
                'massa_ulangan_g': s.deret(P, [f'{c}35', f'{c}36', f'{c}37']),
                'massa_rata_rata_g': s.sel(P, f'{c}38'),
                'stdev_massa_g': s.sel(P, f'{c}39'),
                'suhu_air_terkoreksi_c': s.deret(P, [f'Z{b0 + i}' for i in range(3)]),
                'suhu_rata_rata_c': s.sel(P, f'{c}43'),
                'rho_air_ulangan': s.deret(P, [f'{c}45', f'{c}46', f'{c}47']),
                'rho_air_rata_rata': s.sel(P, f'{c}48'),
                'v20_ulangan': s.deret(P, [f'{c}50', f'{c}51', f'{c}52']),
                'v20': s.sel(P, f'{c}53'),
                'stdev_v20': s.sel(P, f'{c}54'),
                'deviasi': s.sel(P, f'{c}90'),
            },
            'sertifikat': {
                'nominal': cetak(s, S, f'E{bs}'),
                'v20': cetak(s, S, f'N{bs}'),
                'koreksi': cetak(s, S, f'S{bs}'),
            },
        })

    out = {
        'berkas_sha256_12': sha[:12],
        'alat': {
            'tipe_alat': s.sel(I, 'E6'),
            'jenis': s.teks(I, 'Y15'),
            'kapasitas_ml': s.sel(I, 'E15'),
            'resolusi_ml': s.sel(I, 'E16'),
            'suhu_dasar_c': s.sel(I, 'E17'),
            'kelas': s.teks(I, 'I17'),
            'toleransi_ml': s.sel(I, 'I18'),
            'pilihan_neraca': s.sel(I, 'Q24'),
            'neraca': s.teks(I, 'Y19'),
        },
        'masukan_diketik': {
            'suhu_ruang_awal_akhir_c': s.deret(I, ['E22', 'F22']),
            'kelembaban_awal_akhir_pct': s.deret(I, ['E23', 'F23']),
            'tekanan_awal_akhir_hpa': s.deret(I, ['E25', 'F25']),
        },
        'titik': titik,
        'lingkungan': {
            p: {
                'average': s.sel(P, f'G{b}'), 'indexed_value': s.sel(P, f'H{b}'), 'koreksi': s.sel(P, f'I{b}'),
                'delta': s.sel(P, f'L{b}'), 'u95_std_th': s.sel(P, f'N{b}'), 'u95_sertifikat': s.sel(P, f'P{b}'),
            }
            for p, b in (('suhu', 16), ('kelembaban', 17), ('tekanan', 19))
        },
        'hitung': {
            'rho_udara': s.sel(P, 'H86'),
            'rho_anak_timbangan': s.sel(P, 'H87'),
            'gamma': s.sel(P, 'H88'),
            'massa_maks_r38_g': s.sel(P, 'R38'),
            'rho_air_maks_r85': s.sel(P, 'R85'),
            'suhu_maks_z47_c': s.sel(P, 'Z47'),
            'suhu_min_z48_c': s.sel(P, 'Z48'),
            'suhu_rata_rata_z49_c': s.sel(P, 'Z49'),
            'rata_rata_stdev_h55': s.sel(P, 'H55'),
            'rumus_h55': s.rumus(P, 'H55'),
            'jenis_sel_h55': s.jenis(P, 'H55'),
            'rumus_r38': s.rumus(P, 'R38'),
            'rumus_r85': s.rumus(P, 'R85'),
            'rumus_z47': s.rumus(P, 'Z47'),
            'nol_hantu': NOL_HANTU,
        },
        'budget': {
            'masukan': {
                'massa_j3': s.sel(U, 'J3'), 'rho_udara_j4': s.sel(U, 'J4'), 'rho_air_j5': s.sel(U, 'J5'),
                'rho_anak_timbangan_j6': s.sel(U, 'J6'), 'suhu_air_j7': s.sel(U, 'J7'), 'gamma_j8': s.sel(U, 'J8'),
            },
            'neraca': {
                'u95_neraca_g': s.sel(U, 'C13'), 'u_timbang_g': s.sel(U, 'C15'), 'stdev_neraca_g': s.sel(U, 'C17'),
                'u_ulang_g': s.sel(U, 'C19'), 'u_massa_g': s.sel(U, 'C20'),
            },
            'suhu': {
                'u95_termometer': s.sel(U, 'H13'), 'u_termometer': s.sel(U, 'H15'), 'u95_sensor': s.sel(U, 'H17'),
                'u_sensor': s.sel(U, 'H19'), 'rentang_c': s.sel(U, 'H21'), 'u_rentang': s.sel(U, 'H23'),
                'u_suhu_c': s.sel(U, 'H25'),
            },
            'meniskus': {'resolusi_ml': s.sel(U, 'B27'), 'u_ml': s.sel(U, 'B28')},
            'baris': [
                {
                    'nama': s.teks(U, f'A{b}'), 'u_diperluas': s.sel(U, f'D{b}'), 'pembagi': s.sel(U, f'E{b}'),
                    'vi': s.sel(U, f'F{b}'), 'ui': s.sel(U, f'G{b}'), 'ci': s.sel(U, f'H{b}'),
                    'uici': s.sel(U, f'I{b}'), 'uici_kuadrat': s.sel(U, f'J{b}'), 'uici_pangkat4_per_vi': s.sel(U, f'K{b}'),
                    'jenis_d': s.jenis(U, f'D{b}'), 'jenis_e': s.jenis(U, f'E{b}'), 'jenis_h': s.jenis(U, f'H{b}'),
                }
                for b in range(36, 44)
            ],
            'jumlah_uici': s.sel(U, 'I44'),
            'jumlah_uici_kuadrat': s.sel(U, 'J44'),
            'jumlah_k': s.sel(U, 'K44'),
            'uc': s.sel(U, 'I45'),
            'veff': s.sel(U, 'I46'),
            'k': s.sel(U, 'I47'),
            'u': s.sel(U, 'I48'),
            'nominal_terindeks': s.sel(U, 'B49'),
            'cmc': s.sel(U, 'J49'),
            'u_cetak': s.sel(U, 'J50'),
            'label_koreksi_rumus': s.teks(U, 'D6'),
        },
        'sertifikat': {
            'u95': cetak(s, S, 'Q26'),
            'k': cetak(s, S, 'V27'),
            'suhu_ruang': cetak(s, S, 'U11'),
            'kelembaban': cetak(s, S, 'U12'),
            'tekanan': cetak(s, S, 'U13'),
            'u95_suhu_ruang': cetak(s, S, 'X11'),
            'u95_kelembaban': cetak(s, S, 'X12'),
            'u95_tekanan': cetak(s, S, 'X13'),
            # Sel satuan/± kolom Tekanan Udara: rujukan putus di master (pertanyaan lab no. 4).
            'sel_rujukan_putus': {
                sel: s.opsional(S, sel) for sel in ('V13', 'W13', 'Y13')
            },
        },
        # Titik 4 dan 5 workbook tidak diisi: V20-nya galat `#VALUE!`, bukan angka.
        'titik_kosong': {
            f'v20_titik_{ke}': s.opsional(P, f'{kol}53') for ke, kol in ((4, 'N'), (5, 'P'))
        },
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': selisih,
            'selisih_relatif_k_u_terhadap_cache': selisih_k,
            'selisih_relatif_sel_sertifikat': sambungan,
            'catatan': 'rantai dihitung ulang dari sel dasar (ρ udara, suhu terkoreksi, ρ air, V20 per ulangan, keterulangan '
                       'dengan lima nol hantu, MAX/rata-rata agregat, delapan komponen, uc, v_eff, k = TINV, U, '
                       'MAX(U; CMC)); k pakai scipy.stats.t.ppf(0.975, floor(v_eff))',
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
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-volumetrik-graduated.py',
        '_catatan': 'Disalin dari nilai-cache workbook master Graduated 2026 (alamat sel di tiap nilai). Tanpa nama/alamat '
                    'pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi. '
                    'Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, 'volumetrik-graduated.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, 'sampel': sampel}, f, ensure_ascii=False, indent=2)
        f.write('\n')
    print('selesai:', KELUAR)
    for kode, v in sampel.items():
        print(kode, 'rekonstruksi', f"{v['rekonstruksi']['selisih_relatif_maks_terhadap_cache']:.2e}",
              'k', f"{v['rekonstruksi']['selisih_relatif_k_u_terhadap_cache']:.2e}",
              'sertifikat', f"{v['rekonstruksi']['selisih_relatif_sel_sertifikat']:.2e}")


if __name__ == '__main__':
    main()
