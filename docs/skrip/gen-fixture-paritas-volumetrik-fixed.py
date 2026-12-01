"""Bangun tests/Fixtures/paritas/volumetrik-fixed.json dari tujuh workbook master Volumetric Fixed (Rev.7).

Bahan uji PARITAS aplikasi-lawan-Excel untuk keluarga Fixed (`tests/Feature/Paritas/ParitasVolumetrikFixedTest.php`):
Labu Ukur LU-200-1, LU-250-1, LU-500-1 dan Pipet Volume PV 0,5 / 2 / 3 / 4 (berkas bernama "Pipet Ukur",
tetapi `INPUT DATA!E6` = 5 = Pipet Volume). MASUKAN yang diketik dan NILAI tiap tahap hitungan Excel,
masing-masing dengan alamat sel sumbernya (`SHEET!SEL`), disalin apa adanya dari nilai-cache workbook.
Keluarannya BUKAN keluaran PHP dan tidak boleh disunting dengan tangan.

Pembantu (`buka`, `Sumber`, `cetak`, `teks_excel`, `rel`) diimpor dari `gen-fixture-paritas-viscometer.py`
(berkas itu tidak diubah); `Sumber.rumus` mengenali rumus array (`ArrayFormula.text`).

## Aturan keras

- Sandi workbook HANYA dari variabel lingkungan `SIDIK_MASTER_SANDI` (dibaca lewat `os.environ` di `buka`),
  dibuka di memori. Tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak dan tidak ditulis.
- Fixture TIDAK memuat nama/alamat pelanggan, merk/seri alat pelanggan, nomor sertifikat, nomor order, tanggal,
  maupun nama teknisi: hanya sel angka dan label jenis yang disebut di bawah yang dibaca.
- Angka acuan = nilai-cache sel. Rekonstruksi rantai dari sel dasar (ρ udara, suhu, ρ air, V20, tujuh komponen,
  uc, v_eff, k, U, lantai CMC) hanya untuk memastikan pembacaan kami atas rumus benar. Selisih relatif terbesar
  dicatat di fixture; di atas 1e-11 (k: 1e-9, karena TINV vs scipy) skrip berhenti.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-volumetrik-fixed.py <folder-Downloads>

Dependensi: msoffcrypto-tool, openpyxl, scipy (hanya untuk TINV pada rekonstruksi).
"""
import hashlib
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
    'LU-200-1': 'Labu Ukur LU-200-1.xlsm',
    'LU-250-1': 'Labu Ukur LU-250-1.xlsm',
    'LU-500-1': 'Labu Ukur LU-500-1.xlsm',
    'PV-0.5': 'Pipet Ukur PV 0.5-1-26.xlsm',
    'PV-2': 'Pipet Ukur PV 2-1-26.xlsm',
    'PV-3': 'Pipet Ukur PV 3-1-26.xlsm',
    'PV-4': 'Pipet Ukur PV 4-1-26.xlsm',
}

KOLOM_SUHU = ['H', 'I', 'J', 'K', 'L', 'M']
DIVISOR = [2.0, math.sqrt(3), 2.0, math.sqrt(3), 2.0, math.sqrt(3), math.sqrt(3)]
VI = [18.0, 50.0, 60.0, 50.0, 60.0, 40.0, 50.0]


def rantai(s):
    """Hitung ulang rantai Fixed Rev.7 dari sel dasar. Kembalikan {nama: (hasil kami, cache)}."""
    n = lambda sh, sel: s.n(sh, sel)  # noqa: E731
    g16, g17, g19 = n(P, 'G16'), n(P, 'G17'), n(P, 'G19')
    rho_udara = ((0.34848 * g19) - (0.009 * g17) * math.exp(0.061 * g16)) / (g16 + 273.15) / 1000

    t39 = [n(P, f'{c}39') for c in KOLOM_SUHU]
    n35 = sum(t39) / 6
    o35 = max(t39[:5])  # `=MAX(H39:L39)`: M39 tidak ikut (pertanyaan lab volumetric no. 15)
    p35 = min(t39)
    l40 = (t39[4] + t39[5]) / 2

    rho_air = []
    for t in (n(P, 'H40'), n(P, 'J40'), l40):
        b43 = (t + (-3.983035)) ** 2
        b44 = t + 301.797
        b45 = 522528.9 * (t + 69.34881)
        rho_air.append(0.99997495 * (1 - (b43 * b44) / b45))
    n45 = sum(rho_air) / 3

    massa = [n(P, f'{c}29') for c in ('H', 'J', 'L')]
    n29 = sum(massa) / 3
    rho_at, gamma = n(P, 'H58'), n(P, 'H59')
    v20 = n29 * (1 / (n45 - rho_udara) * (1 - (rho_udara / rho_at) * (1 - (gamma * (n35 - 20)))))
    deviasi = v20 - n(P, 'H53')

    # Budget (PERHITUNGAN U95%): J3..J8 = N29, ρ udara, ρ air, ρAT, suhu, γ.
    r3, r4, r5, r6, r7, r8 = n29, rho_udara, n45, rho_at, n35, gamma
    c13 = n(U, 'C13')
    c17 = n(U, 'C17')
    c20 = math.sqrt((c13 / math.sqrt(3)) ** 2 + (c17 / math.sqrt(10)) ** 2)
    h15, h19 = n(U, 'H13') / 2, n(U, 'H17') / 2
    h23 = (o35 - p35) / (2 * math.sqrt(3))
    h25 = math.sqrt(h15 ** 2 + h19 ** 2 + h23 ** 2)
    b29 = n(U, 'B29')
    b32 = (0.05 * (3.14 * b29 ** 2 / 4)) / 1000

    faktor = 1 - (r8 * (r7 - 20))
    ci_rho = r3 * ((r6 - r5) / (r6 * ((r5 - r4) ** 2))) * faktor
    d = [c20, 0.1 * r4, 0.05 / 1000, 0.1 * r6, h25, 0.1 * r8, b32]
    ci = [
        ((r6 - r4) / (r6 * (r5 - r4))) * faktor,
        ci_rho,
        -ci_rho,
        r3 * r4 / (r6 ** 2 * (r5 - r4)) * faktor,
        (-r3 * r8 * (r6 - r4) * (r7 - 20) / (r6 * (r5 - r4))),
        (r3 * (r6 - r4)) / (r6 * (r5 - r4)),
        1.0,
    ]
    ui = [x / dv for x, dv in zip(d, DIVISOR)]
    uici = [a * b for a, b in zip(ui, ci)]
    j = [x ** 2 for x in uici]
    k43 = sum((x ** 2) / v for x, v in zip(j, VI))
    uc = math.sqrt(sum(j))
    veff = (uc ** 4) / k43
    from scipy import stats
    k = float(stats.t.ppf(0.975, int(veff)))
    u = uc * k
    cmc = n(U, 'J48')
    return {
        'rho_udara': (rho_udara, n(P, 'H57')), 'n35': (n35, n(P, 'N35')), 'o35': (o35, n(P, 'O35')),
        'p35': (p35, n(P, 'P35')), 'n45': (n45, n(P, 'N45')), 'n29': (n29, n(P, 'N29')), 'v20': (v20, n(P, 'H60')),
        'deviasi': (deviasi, n(P, 'H61')), 'c20': (c20, n(U, 'C20')), 'h25': (h25, n(U, 'H25')),
        'b32': (b32, n(U, 'B32')), 'uc': (uc, n(U, 'I44')), 'veff': (veff, n(U, 'I45')),
        **{f'uici_{36 + i}': (uici[i], n(U, f'I{36 + i}')) for i in range(7)},
        'u': (u, n(U, 'I47')), 'u_cetak': (max(u, cmc), n(U, 'J49')),
        '_k': (k, n(U, 'I46')),
    }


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

    out = {
        'berkas_sha256_12': sha[:12],
        'alat': {
            'tipe_alat': s.sel(I, 'E6'),
            'jenis': s.teks(I, 'Y15'),
            'nominal': s.sel(I, 'E15'),
            'titik_ukur': s.sel(I, 'E14'),
            'kelas': s.teks(I, 'I16'),
            'toleransi_ml': s.sel(I, 'I17'),
            'pilihan_neraca': s.sel(I, 'Q24'),
            'neraca': s.teks(I, 'Y19'),
        },
        'masukan_diketik': {
            'kosong_g': s.deret(I, ['H33', 'J33', 'L33']),
            'isi_g': s.deret(I, ['H34', 'J34', 'L34']),
            'suhu_air_awal_akhir_c': s.deret(I, [f'{c}39' for c in KOLOM_SUHU]),
            'suhu_ruang_awal_akhir_c': s.deret(I, ['E22', 'F22']),
            'kelembaban_awal_akhir_pct': s.deret(I, ['E23', 'F23']),
            'tekanan_awal_akhir_hpa': s.deret(I, ['E25', 'F25']),
            'suhu_densitas_air_ulangan_1_2_c': {
                'sel': [f'{P}!H40', f'{P}!J40'], 'nilai': [s.n(P, 'H40'), s.n(P, 'J40')],
                'jenis': [s.jenis(P, 'H40'), s.jenis(P, 'J40')],
            },
        },
        'lingkungan': {
            p: {
                'average': s.sel(P, f'G{b}'), 'indexed_value': s.sel(P, f'H{b}'), 'koreksi': s.sel(P, f'I{b}'),
                'delta': s.sel(P, f'L{b}'), 'u95_std_th': s.sel(P, f'N{b}'), 'u95_sertifikat': s.sel(P, f'P{b}'),
            }
            for p, b in (('suhu', 16), ('kelembaban', 17), ('tekanan', 19))
        },
        'hitung': {
            'massa_ulangan_g': s.deret(P, ['H29', 'J29', 'L29']),
            'massa_rata_rata_g': s.sel(P, 'N29'),
            'stdev_massa_g': s.sel(P, 'H30'),
            'suhu_air_terkoreksi_c': s.deret(P, [f'{c}39' for c in KOLOM_SUHU]),
            'suhu_rata_rata_c': s.sel(P, 'N35'),
            'suhu_maks_o35_c': s.sel(P, 'O35'),
            'suhu_min_p35_c': s.sel(P, 'P35'),
            'rho_air_ulangan': s.deret(P, ['H45', 'J45', 'L45']),
            'rho_air_rata_rata': s.sel(P, 'N45'),
            'rho_udara': s.sel(P, 'H57'),
            'rho_anak_timbangan': s.sel(P, 'H58'),
            'gamma': s.sel(P, 'H59'),
            'v20': s.sel(P, 'H60'),
            'deviasi': s.sel(P, 'H61'),
            'rumus_o35': s.rumus(P, 'O35'),
            'rumus_h40': s.rumus(P, 'H40'),
            'rumus_c17_u95': s.rumus(U, 'C17'),
        },
        'budget': {
            'neraca': {
                'resolusi_g': s.sel(U, 'C13'), 'u_timbang_g': s.sel(U, 'C15'), 'stdev_neraca_g': s.sel(U, 'C17'),
                'u_ulang_g': s.sel(U, 'C19'), 'u_massa_g': s.sel(U, 'C20'),
            },
            'suhu': {
                'u95_termometer': s.sel(U, 'H13'), 'u_termometer': s.sel(U, 'H15'), 'u95_sensor': s.sel(U, 'H17'),
                'u_sensor': s.sel(U, 'H19'), 'rentang_c': s.sel(U, 'H21'), 'u_rentang': s.sel(U, 'H23'),
                'u_suhu_c': s.sel(U, 'H25'),
            },
            'meniskus': {
                'diameter_mm': s.sel(U, 'B29'), 'luas_mm2': s.sel(U, 'B30'), 'u_mm3': s.sel(U, 'B31'),
                'u_ml': s.sel(U, 'B32'),
            },
            'baris': [
                {
                    'nama': s.teks(U, f'A{b}'), 'u_diperluas': s.sel(U, f'D{b}'), 'pembagi': s.sel(U, f'E{b}'),
                    'vi': s.sel(U, f'F{b}'), 'ui': s.sel(U, f'G{b}'), 'ci': s.sel(U, f'H{b}'),
                    'uici': s.sel(U, f'I{b}'), 'uici_kuadrat': s.sel(U, f'J{b}'), 'uici_pangkat4_per_vi': s.sel(U, f'K{b}'),
                }
                for b in range(36, 43)
            ],
            'jumlah_uici': s.sel(U, 'I43'),
            'jumlah_uici_kuadrat': s.sel(U, 'J43'),
            'jumlah_k': s.sel(U, 'K43'),
            'uc': s.sel(U, 'I44'),
            'veff': s.sel(U, 'I45'),
            'k': s.sel(U, 'I46'),
            'u': s.sel(U, 'I47'),
            'nominal_terindeks': s.sel(U, 'B48'),
            'cmc': s.sel(U, 'J48'),
            'u_cetak': s.sel(U, 'J49'),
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
        'rekonstruksi': {
            'selisih_relatif_maks_terhadap_cache': selisih,
            'selisih_relatif_k_u_terhadap_cache': selisih_k,
            'catatan': 'rantai dihitung ulang dari sel dasar (ρ udara, suhu, ρ air, V20, tujuh komponen, uc, v_eff, k = TINV, '
                       'U, MAX(U; CMC)); k pakai scipy.stats.t.ppf(0.975, floor(v_eff))',
        },
    }
    out['audit_sel'] = s.audit()
    del out['audit_sel']['sel_konstanta']  # daftar konstanta panjang dan tidak dipakai tes
    # Daftar teknis, tidak dipakai tes: cukup jumlah dan sel array.
    out['audit_sel']['jumlah_konstanta'] = len(s.audit()['sel_konstanta'])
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
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-volumetrik-fixed.py',
        '_catatan': 'Disalin dari nilai-cache workbook master Fixed Rev.7 (alamat sel di tiap nilai). Tanpa nama/alamat '
                    'pelanggan, merk/seri alat, nomor sertifikat, nomor order, tanggal, atau nama teknisi. '
                    'Jangan disunting dengan tangan.',
    }
    with open(os.path.join(KELUAR, 'volumetrik-fixed.json'), 'w', encoding='utf-8', newline='\n') as f:
        json.dump({**kepala, 'sampel': sampel}, f, ensure_ascii=False, indent=2)
        f.write('\n')
    print('selesai:', KELUAR)
    for kode, v in sampel.items():
        print(kode, 'rekonstruksi', f"{v['rekonstruksi']['selisih_relatif_maks_terhadap_cache']:.2e}",
              'k', f"{v['rekonstruksi']['selisih_relatif_k_u_terhadap_cache']:.2e}")


if __name__ == '__main__':
    main()
