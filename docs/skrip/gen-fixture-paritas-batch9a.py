"""Bangun tests/Fixtures/paritas/{autoclave,gas-detector,dispensett}.json dari workbook master (batch paritas 9A).

Bahan uji PARITAS aplikasi-lawan-Excel (`tests/Feature/Paritas/`): MASUKAN yang
diketik di workbook dan NILAI tiap tahap hitungan Excel, masing-masing dengan
alamat sel sumbernya (`SHEET!SEL`), disalin apa adanya dari nilai-cache workbook.
Keluarannya BUKAN keluaran PHP dan tidak boleh disunting dengan tangan.
Berdampingan dengan `gen-fixture-paritas-batch8.py`; berkas itu tidak diubah,
helper-nya sengaja disalin supaya generator ini berdiri sendiri.

## Aturan keras

- Sandi workbook HANYA dari variabel lingkungan `SIDIK_MASTER_SANDI`, dibaca ke
  memori. Tidak ada salinan terbuka-kunci di disk; sandi tidak dicetak, tidak
  ditulis ke fixture, dan tidak dimasukkan ke pesan galat (hanya tipe galat).
- Fixture TIDAK memuat nama/alamat pelanggan, nomor sertifikat, nomor order,
  nama teknisi, maupun tanggal identitas: skrip hanya membaca sel angka (dan
  beberapa sel teks teknis: satuan, label dropdown, rumus sel) yang disebut di bawah.
- Angka acuan = nilai-cache sel. Satu-satunya angka yang BUKAN cache adalah hasil
  rekonstruksi rantai dari sel dasar, dipakai untuk memastikan pembacaan kami
  atas rumus benar: selisih relatif di atas 1e-11 membuat skrip berhenti
  (1e-9 untuk yang memakai `k` dari TINV iteratif; lantai penyebut 0,1).
- Sel berbasis NOW() (status kedaluwarsa standar) tidak dipakai sebagai acuan.

## Pakai

    py -3.12 -I -X utf8 docs/skrip/gen-fixture-paritas-batch9a.py <folder-Downloads> [autoclave] [gas_detector] [dispensett]

`<folder-Downloads>` berisi `EXEL CALIBRATION SIDIK\\` dengan
`Master Olah Data_Autoclave.xlsm`, `Gas Detector Uli Skin (std Rigaz).xlsm`, serta
`Master Olah Data_Fixed Piston Volume.xlsm` dan `Master Olah Data_Graduated Piston Volume.xlsm` (Dispensett).
Dependensi: msoffcrypto-tool, openpyxl, scipy.
"""
import hashlib
import io
import json
import math
import os
import statistics
import sys
import warnings

warnings.filterwarnings('ignore')

AKAR = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
KELUAR = os.path.join(AKAR, 'tests', 'Fixtures', 'paritas')

TOL_REKONSTRUKSI = 1e-11
# Sama dengan TOL_K_REL di MenegakkanParitas: TINV Excel iteratif, scipy eksak.
TOL_REKONSTRUKSI_K = 1e-9

BERKAS = {
    'autoclave': 'EXEL CALIBRATION SIDIK/Master Olah Data_Autoclave.xlsm',
    'gas_detector': 'EXEL CALIBRATION SIDIK/Gas Detector Uli Skin (std Rigaz).xlsm',
    # Dispensett tidak punya workbook sendiri: fungsinya membuka dua master Piston Volume di folder yang sama.
    'dispensett': 'EXEL CALIBRATION SIDIK/Master Olah Data_Fixed Piston Volume.xlsm',
}
KELUARAN = {'autoclave': 'autoclave.json', 'gas_detector': 'gas-detector.json', 'dispensett': 'dispensett.json'}

I, FC, U, DB, S, SK = 'INPUT DATA', 'PERHITUNGAN FC', 'PERHITUNGAN U95%', 'DATABASE', 'SERTIFIKAT', 'STANDAR KALIBRATOR'
# Gas Detector: lembar hitung kondisi/pembacaan bernama `PERHITUNGAN` (tanpa `FC`); budget di `PERHITUNGAN U95%` (sama dengan `U`).
PH = 'PERHITUNGAN'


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

    def sel_cetak(self, sheet, sel):
        """Sel yang TERCETAK di sertifikat: nilai-cache + format angka sel + teks yang Excel tampilkan."""
        v = self.n(sheet, sel)
        fmt = self.wv[sheet][sel].number_format
        return {'sel': f'{sheet}!{sel}', 'nilai': v, 'format': fmt, 'teks': teks_excel(v, fmt)}

    def teks(self, sheet, sel):
        v = self.nilai(sheet, sel)
        if not isinstance(v, str):
            raise ValueError(f'{sheet}!{sel} bukan teks: {type(v).__name__}')
        return {'sel': f'{sheet}!{sel}', 'nilai': v}

    def deret(self, sheet, sels):
        return {'sel': [f'{sheet}!{x}' for x in sels], 'nilai': [self.n(sheet, x) for x in sels]}

    def rumus(self, sheet, sel):
        """Teks rumus sel (diawali `=`), atau None bila sel berisi konstanta/kosong.

        Rumus array (CSE) dibaca openpyxl sebagai `ArrayFormula`; teksnya ada di `.text`.
        """
        from openpyxl.worksheet.formula import ArrayFormula

        v = self.wf[sheet][sel].value
        if isinstance(v, ArrayFormula):
            v = v.text
        return v if isinstance(v, str) and v.startswith('=') else None

    def rumus_sel(self, sheet, sel):
        return {'sel': f'{sheet}!{sel}', 'rumus': self.rumus(sheet, sel)}

    def opsi(self, sheet, sel):
        """Sel yang boleh berupa angka, teks, atau kosong; `rumus` True bila sel berisi rumus."""
        v = self.nilai(sheet, sel)
        return {
            'sel': f'{sheet}!{sel}',
            'nilai': angka(v),
            'teks': v if isinstance(v, str) else None,
            'rumus': self.rumus(sheet, sel) is not None,
        }


def teks_excel(nilai, fmt):
    """Teks tampilan Excel untuk format `0`, `0.0`, `0.00`, ... dan `General` (titik desimal, tanpa pemisah ribuan).

    Aturan Excel: nilai dipotong ke 15 angka signifikan lebih dulu, lalu dibulatkan setengah-menjauhi-nol
    ke jumlah desimal format. Itu yang membuat 0,0449999999999946 tampil `0.04` (bukan `0.05`).
    """
    from decimal import ROUND_HALF_UP, Decimal

    d = Decimal(format(nilai, '.15g'))
    if fmt == 'General':
        # General: angka apa adanya tanpa nol di belakang (cukup untuk sel yang dipakai; bukan tiruan penuh).
        if len(d.normalize().as_tuple().digits) > 10:
            raise ValueError(f'General dengan >10 angka tidak didukung: {nilai!r}')
        return format(d.normalize(), 'f')
    if fmt == '0':
        desimal = 0
    elif fmt.startswith('0.') and set(fmt[2:]) == {'0'}:
        desimal = len(fmt) - 2
    else:
        raise ValueError(f'format angka tak dikenal: {fmt!r}')
    q = d.quantize(Decimal(1).scaleb(-desimal), rounding=ROUND_HALF_UP)
    return format(q, f'.{desimal}f')


def tinv(p, df):
    """`TINV(p, df)` Excel: dua-sisi, derajat bebas dipotong ke bilangan bulat."""
    from scipy import stats

    return float(stats.t.ppf(1 - p / 2, math.floor(df)))


def k_polinomial(v):
    """Faktor cakupan budget suhu Autoklaf: polinomial di sel `PERHITUNGAN U95%!AC18` (bukan TINV)."""
    return (1.95996 + 2.37356 / v + 2.818745 / v ** 2 + 2.546662 / v ** 3
            + 1.761829 / v ** 4 + 0.245458 / v ** 5 + 1.000764 / v ** 6)


def ukur(a, b):
    """Selisih relatif dengan lantai penyebut 0,1: di bawah itu jadi batas mutlak 1e-12."""
    return abs(a - b) / max(abs(b), 0.1)


class Rekonstruksi:
    """Mencatat selisih terbesar antara hitung ulang skrip dan nilai-cache; berhenti bila melewati batas."""

    def __init__(self):
        self.maks = 0.0
        self.maks_k = 0.0
        self.jumlah = 0

    def cek(self, nama, hitung, sel, batas=TOL_REKONSTRUKSI, pakai_k=False):
        acuan = sel['nilai']
        galat = ukur(hitung, acuan)
        if galat > batas:
            raise SystemExit(f'BERHENTI: rekonstruksi {nama} ({sel["sel"]}) meleset {galat:.3e} > {batas:.0e}: '
                             f'hitung {hitung!r} lawan cache {acuan!r} (pembacaan skrip yang salah).')
        if pakai_k:
            self.maks_k = max(self.maks_k, galat)
        else:
            self.maks = max(self.maks, galat)
        self.jumlah += 1
        return sel

    def ringkas(self):
        return {
            'jumlah_banding': self.jumlah,
            'selisih_relatif_maks_terhadap_cache': self.maks,
            'selisih_relatif_maks_k_dan_U': self.maks_k,
            'batas': TOL_REKONSTRUKSI,
            'batas_k_dan_U': TOL_REKONSTRUKSI_K,
        }


def kolom_budget(s, r, sheet, baris, u_sel, pakai_u_sel_sendiri=True):
    """Satu baris budget `PERHITUNGAN U95%`: U, pembagi, vi, ui, ci, uici, kuadrat, pangkat empat per vi."""
    return {
        'U': s.sel(sheet, u_sel),
        'pembagi': s.sel(sheet, f'Q{baris}'),
        'vi': s.sel(sheet, f'S{baris}'),
        'ui': s.sel(sheet, f'U{baris}'),
        'ci': s.sel(sheet, f'X{baris}'),
        'uici': s.sel(sheet, f'Z{baris}'),
        'kuadrat': s.sel(sheet, f'AC{baris}'),
        'pangkat4_per_vi': s.sel(sheet, f'AG{baris}'),
    }


def cek_baris_budget(r, nama, b, pembagi_hitung=None):
    """Hitung ulang ui, uici, kuadrat, pangkat empat/vi dari U, pembagi, ci, vi (nilai cache)."""
    u, q, vi, ci = b['U']['nilai'], b['pembagi']['nilai'], b['vi']['nilai'], b['ci']['nilai']
    ui = u / (pembagi_hitung if pembagi_hitung is not None else q)
    r.cek(f'{nama} ui', ui, b['ui'])
    uici = ui * ci
    r.cek(f'{nama} uici', uici, b['uici'])
    r.cek(f'{nama} kuadrat', uici ** 2, b['kuadrat'])
    r.cek(f'{nama} pangkat4/vi', (uici ** 2) ** 2 / vi, b['pangkat4_per_vi'])
    return uici ** 2, (uici ** 2) ** 2 / vi, vi


# ---------------------------------------------------------------------------------------------
# AUTOCLAVE (`Master Olah Data_Autoclave.xlsm`)
# ---------------------------------------------------------------------------------------------

# Kolom INPUT DATA untuk lima titik waktu. `PERHITUNGAN FC!D23:I25` menariknya sebagai D, F, H, H, I:
# kolom K (titik ke-5) tidak ditarik dan H (titik ke-3) ditarik dua kali (G dan H).
KOL_WAKTU = ['D', 'F', 'H', 'I', 'K']
KOL_DISK_MASTER = ['D', 'F', 'H', 'H', 'I']
BARIS_DISK = [35, 36, 37]
KOL_SERT_DISK = ['F', 'K', 'P']
BARIS_FC_DISK = [23, 24, 25]


def autoclave(path, kunci):
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)
    r = Rekonstruksi()

    # ---- masukan yang diketik ------------------------------------------------------------
    set_point = s.sel(I, 'C32')
    masukan = {
        'set_point_c': set_point,
        'disk': [{'nomor': i + 1, 'bacaan_c': s.deret(I, [f'{k}{b}' for k in KOL_WAKTU])} for i, b in enumerate(BARIS_DISK)],
        'indikator_c': s.deret(I, [f'{k}38' for k in KOL_WAKTU]),
        'suhu_ruang_c': s.deret(I, [f'{k}39' for k in KOL_WAKTU]),
        'resolusi_alat_suhu_c': s.sel(I, 'E16'),
        'tekanan': {
            'uut_setting': s.sel(I, 'B45'),
            'satuan': s.teks(I, 'I15'),
            'pembacaan_standar': s.deret(I, [f'{k}45' for k in KOL_WAKTU]),
            'resolusi_alat': s.sel(I, 'H16'),
            'tampilan': s.teks(U, 'Y24'),
        },
        'lingkungan': {
            'suhu_awal_akhir_c': s.deret(I, ['E21', 'F21']),
            'kelembaban_awal_akhir_pct': s.deret(I, ['E22', 'F22']),
            'thermohygro': s.teks(I, 'X17'),
        },
    }

    # ---- acuan tabel kalibrator / CMC (STANDAR KALIBRATOR, DATABASE) --------------------------
    suhu_tabel = []
    for baris_awal, res in ((28, 'J25'), (42, 'J39'), (56, 'J53')):
        baris = range(baris_awal, baris_awal + 6)
        suhu_tabel.append({
            'resolusi': s.sel(SK, res),
            'set': s.deret(SK, [f'D{b}' for b in baris]),
            'koreksi': s.deret(SK, [f'E{b}' for b in baris]),
            'u95': s.deret(SK, [f'F{b}' for b in baris]),
        })
    tekanan_tabel = {
        'resolusi': s.sel(SK, 'J5'),
        'set': s.deret(SK, [f'D{b}' for b in range(9, 16)]),
        'koreksi_up': s.deret(SK, [f'E{b}' for b in range(9, 16)]),
        'u95': s.deret(SK, [f'G{b}' for b in range(9, 16)]),
    }
    acuan = {
        'cmc_suhu': s.sel(DB, 'S5'),
        'cmc_tekanan_bar': s.sel(DB, 'S6'),
        'faktor_bar_per_mpa': s.sel(DB, 'S24'),
        'faktor_bar_per_bar': s.sel(DB, 'S20'),
        'suhu_kalibrator': suhu_tabel,
        'tekanan_disk': tekanan_tabel,
    }

    # ---- tahap suhu: PERHITUNGAN FC ------------------------------------------------------
    disk = []
    for i, (b_in, b_fc, kol_s) in enumerate(zip(BARIS_DISK, BARIS_FC_DISK, KOL_SERT_DISK)):
        bacaan_master = s.deret(FC, [f'{k}{b_fc}' for k in ['D', 'F', 'G', 'H', 'I']])
        # Pembuktian pemetaan: sel FC memang menarik INPUT DATA D, F, H, H, I (K tidak).
        for kf, kin in zip(['D', 'F', 'G', 'H', 'I'], KOL_DISK_MASTER):
            rumus = s.rumus(FC, f'{kf}{b_fc}')
            if rumus is None or f"'INPUT DATA'!{kin}{b_in}" not in rumus:
                raise SystemExit(f'BERHENTI: {FC}!{kf}{b_fc} tidak menarik {I}!{kin}{b_in}: {rumus!r}')
        nilai_in = masukan['disk'][i]['bacaan_c']['nilai']
        # bacaan yang ditarik master = INPUT D, F, H, H, I
        tarik = [nilai_in[0], nilai_in[1], nilai_in[2], nilai_in[2], nilai_in[3]]
        for hitung, nilai in zip(tarik, bacaan_master['nilai']):
            if abs(hitung - nilai) > 1e-12:
                raise SystemExit(f'BERHENTI: bacaan master disk {i + 1} tidak sama dengan tarikan D,F,H,H,I.')
        rata = r.cek(f'disk {i + 1} rata-rata', statistics.fmean(tarik), s.sel(FC, f'J{b_fc}'))
        koreksi = s.sel(FC, f'M{b_fc}')
        terkoreksi = r.cek(f'disk {i + 1} terkoreksi', rata['nilai'] + koreksi['nilai'], s.sel(FC, f'N{b_fc}'))
        tmax = r.cek(f'disk {i + 1} Tmax', max(tarik), s.sel(FC, f'P{b_fc}'))
        tmin = r.cek(f'disk {i + 1} Tmin', min(tarik), s.sel(FC, f'Q{b_fc}'))
        delta_t = r.cek(f'disk {i + 1} delta T', tmax['nilai'] - tmin['nilai'], s.sel(FC, f'R{b_fc}'))
        disk.append({
            'nomor': i + 1,
            'bacaan_master_tarikan': bacaan_master,
            'rumus_tarikan': [s.rumus_sel(FC, f'{kf}{b_fc}') for kf in ['D', 'F', 'G', 'H', 'I']],
            'rumus_rata_rata': s.rumus_sel(FC, f'J{b_fc}'),
            'rata': rata,
            'indeks_kalibrator': s.sel(FC, f'L{b_fc}'),
            'koreksi_standar': koreksi,
            'terkoreksi': terkoreksi,
            't_max': tmax,
            't_min': tmin,
            'delta_t': delta_t,
            'deviasi_terhadap_indikator': None,  # diisi setelah rata indikator diketahui
            'sertifikat': {
                'terukur': s.sel_cetak(S, f'{kol_s}26'),
                'koreksi': s.sel_cetak(S, f'{kol_s}27'),
            },
        })

    indikator_master = s.deret(FC, [f'{k}26' for k in ['D', 'F', 'G', 'H', 'I']])
    ind_nilai = masukan['indikator_c']['nilai']
    if any(abs(a - b) > 1e-12 for a, b in zip(ind_nilai, indikator_master['nilai'])):
        raise SystemExit('BERHENTI: baris indikator master tidak sama dengan INPUT DATA D,F,H,I,K baris 38.')
    rata_ind = r.cek('rata indikator', statistics.fmean(ind_nilai), s.sel(FC, 'D31'))
    stdev_ind = r.cek('stdev indikator', statistics.stdev(ind_nilai), s.sel(FC, 'D30'))

    for d in disk:
        b_fc = BARIS_FC_DISK[d['nomor'] - 1]
        d['deviasi_terhadap_indikator'] = r.cek(
            f"disk {d['nomor']} N - rata indikator", d['terkoreksi']['nilai'] - rata_ind['nilai'], s.sel(FC, f'S{b_fc}'))
        r.cek(f"disk {d['nomor']} koreksi sertifikat terukur", d['terkoreksi']['nilai'], d['sertifikat']['terukur'])
        r.cek(f"disk {d['nomor']} koreksi sertifikat", d['terkoreksi']['nilai'] - rata_ind['nilai'], d['sertifikat']['koreksi'])

    kestabilan = r.cek('kestabilan 1/2 max dT', 0.5 * max(d['delta_t']['nilai'] for d in disk), s.sel(FC, 'R30'))
    keseragaman = r.cek('keseragaman', abs(max(d['deviasi_terhadap_indikator']['nilai'] for d in disk)), s.sel(FC, 'R31'))
    variasi = r.cek('variasi', max(d['t_max']['nilai'] for d in disk) - min(d['t_min']['nilai'] for d in disk), s.sel(FC, 'R32'))
    kinerja = {
        'rata_indikator': s.sel(FC, 'R29'),
        'stdev_indikator': stdev_ind,
        'rata_indikator_D31': rata_ind,
        'kestabilan': kestabilan,
        'keseragaman': keseragaman,
        'variasi': variasi,
        'suhu_ruang_nilai_tengah': s.sel(FC, 'R33'),
        'sertifikat': {
            'set_point': s.sel_cetak(S, 'C32'), 'indikator': s.sel_cetak(S, 'E32'),
            'keseragaman': s.sel_cetak(S, 'J32'), 'kestabilan': s.sel_cetak(S, 'L32'), 'variasi': s.sel_cetak(S, 'O32'),
        },
    }

    # ---- budget suhu: PERHITUNGAN U95% rows 9..14 ---------------------------------------
    u_std = s.sel(U, 'O9')
    res_std = s.sel(U, 'L7')
    res_alat = s.sel(U, 'K5')
    komp_suhu = {
        'sertifikat_kalibrator': kolom_budget(s, r, U, 9, 'O9'),
        'resolusi_standar': kolom_budget(s, r, U, 10, 'N10'),
        'resolusi_alat': kolom_budget(s, r, U, 11, 'N11'),
        'drift_standar': kolom_budget(s, r, U, 12, 'N12'),
        'pengulangan_standar': kolom_budget(s, r, U, 13, 'N13'),
        'pengulangan_alat': kolom_budget(s, r, U, 14, 'N14'),
    }
    # Hulu komponen dihitung ulang dari sel dasar.
    r.cek('U resolusi standar = res/2', res_std['nilai'] / 2, komp_suhu['resolusi_standar']['U'])
    r.cek('U resolusi alat = res/2', res_alat['nilai'] / 2, komp_suhu['resolusi_alat']['U'])
    r.cek('U drift = U95 standar/10', u_std['nilai'] / 10, komp_suhu['drift_standar']['U'])
    r.cek('U pengulangan standar = kestabilan', kestabilan['nilai'], komp_suhu['pengulangan_standar']['U'])
    r.cek('U pengulangan alat = stdev indikator', stdev_ind['nilai'], komp_suhu['pengulangan_alat']['U'])
    # Pembagi komponen ke-5 dan ke-6: akar dari akar-3 (rumus `=N13/SQRT(Q13)` dengan Q13 = SQRT(3)).
    akar_akar_3 = math.sqrt(math.sqrt(3))
    jumlah_k, jumlah_p4, bagi_vi = 0.0, 0.0, []
    for nama, b in komp_suhu.items():
        pembagi = akar_akar_3 if nama.startswith('pengulangan') else None
        kuad, p4, vi = cek_baris_budget(r, f'suhu {nama}', b, pembagi)
        jumlah_k += kuad
        jumlah_p4 += p4
    rumus_u13 = s.rumus(U, 'U13')
    if rumus_u13 is None or 'SQRT(Q13)' not in rumus_u13.replace(' ', ''):
        raise SystemExit(f'BERHENTI: U13 bukan N13/SQRT(Q13): {rumus_u13!r}')
    jumlah = r.cek('suhu jumlah kuadrat', jumlah_k, s.sel(U, 'AC15'))
    jumlah_ag = r.cek('suhu jumlah pangkat4/vi', jumlah_p4, s.sel(U, 'AG15'))
    uc = r.cek('suhu uc', math.sqrt(jumlah_k), s.sel(U, 'AC16'))
    veff = r.cek('suhu v_eff', uc['nilai'] ** 4 / jumlah_ag['nilai'], s.sel(U, 'AC17'))
    k = r.cek('suhu k polinomial', k_polinomial(veff['nilai']), s.sel(U, 'AC18'), pakai_k=True)
    u_hitung = r.cek('suhu U', uc['nilai'] * k['nilai'], s.sel(U, 'AC19'), TOL_REKONSTRUKSI_K, pakai_k=True)
    cmc_suhu = r.cek('suhu CMC', acuan['cmc_suhu']['nilai'], s.sel(U, 'AC20'))
    u_cetak = r.cek('suhu U cetak', max(u_hitung['nilai'], cmc_suhu['nilai']), s.sel(U, 'AC21'), TOL_REKONSTRUKSI_K, pakai_k=True)
    r.cek('suhu U cetak di SERTIFIKAT!U26', u_cetak['nilai'], s.sel_cetak(S, 'U26'), TOL_REKONSTRUKSI_K, pakai_k=True)
    r.cek('suhu k di SERTIFIKAT!P33', k['nilai'], s.sel_cetak(S, 'P33'), pakai_k=True)
    suhu_budget = {
        'komponen': komp_suhu,
        'jumlah_kuadrat': jumlah,
        'jumlah_pangkat4_per_vi': jumlah_ag,
        'uc': uc, 'v_eff': veff, 'k': k, 'U': u_hitung, 'cmc': cmc_suhu, 'U_cetak': u_cetak,
        'rumus_k': s.rumus_sel(U, 'AC18'),
        'rumus_U13': s.rumus_sel(U, 'U13'),
        'sertifikat': {'U': s.sel_cetak(S, 'U26'), 'k': s.sel_cetak(S, 'P33')},
    }

    # ---- tahap tekanan: PERHITUNGAN FC row 41 + PERHITUNGAN U95% rows 31..35 ----------------
    tek = masukan['tekanan']
    faktor = acuan['faktor_bar_per_mpa']['nilai']
    uut_bar = r.cek('tekanan UUT bar', tek['uut_setting']['nilai'] * faktor, s.sel(FC, 'E41'))
    std_nilai = tek['pembacaan_standar']['nilai']
    for kf, kin in zip(['G', 'H', 'I', 'J', 'K'], KOL_WAKTU):
        rumus = s.rumus(FC, f'{kf}41')
        if rumus is None or f"'INPUT DATA'!{kin}45" not in rumus:
            raise SystemExit(f'BERHENTI: {FC}!{kf}41 tidak menarik {I}!{kin}45: {rumus!r}')
    rata_std = r.cek('tekanan rata standar', statistics.fmean(std_nilai), s.sel(FC, 'M41'))
    deviasi = r.cek('tekanan deviasi UUT - standar', uut_bar['nilai'] - rata_std['nilai'], s.sel(FC, 'Q41'))
    mutlak = r.cek('tekanan |koreksi UUT|', abs(deviasi['nilai']), s.sel(FC, 'S41'))
    stdev_t = r.cek('tekanan stdev', statistics.stdev(std_nilai), s.sel(FC, 'U41'))
    indeks = s.sel(FC, 'Y41')
    koreksi_up = s.sel(FC, 'Z41')
    std_terkoreksi = r.cek('tekanan standar terkoreksi', rata_std['nilai'] + koreksi_up['nilai'], s.sel(FC, 'AC41'))

    komp_tek = {
        'sertifikat_kalibrator': kolom_budget(s, r, U, 31, 'N31'),
        'resolusi_alat': kolom_budget(s, r, U, 32, 'N32'),
        'resolusi_standar': kolom_budget(s, r, U, 33, 'N33'),
        'drift_standar': kolom_budget(s, r, U, 34, 'N34'),
        'pengulangan': kolom_budget(s, r, U, 35, 'N35'),
    }
    u95_tabel = tekanan_tabel['u95']['nilai'][tekanan_tabel['set']['nilai'].index(indeks['nilai'])]
    r.cek('tekanan U sertifikat kalibrator = U95 tabel di indeks', u95_tabel, komp_tek['sertifikat_kalibrator']['U'])
    r.cek('tekanan U resolusi standar = res/2', tekanan_tabel['resolusi']['nilai'] / 2, komp_tek['resolusi_standar']['U'])
    r.cek('tekanan U drift = 10% x U95 tabel', 0.1 * u95_tabel, komp_tek['drift_standar']['U'])
    r.cek('tekanan U pengulangan = STDEV', stdev_t['nilai'], komp_tek['pengulangan']['U'])
    jk, jp4 = 0.0, 0.0
    for nama, b in komp_tek.items():
        kuad, p4, _ = cek_baris_budget(r, f'tekanan {nama}', b)
        jk += kuad
        jp4 += p4
    jumlah_t = r.cek('tekanan jumlah kuadrat', jk, s.sel(U, 'AC36'))
    jumlah_t4 = r.cek('tekanan jumlah pangkat4/vi', jp4, s.sel(U, 'AG36'))
    uc_t = r.cek('tekanan uc', math.sqrt(jk), s.sel(U, 'AC37'))
    veff_t = r.cek('tekanan v_eff', uc_t['nilai'] ** 4 / jumlah_t4['nilai'], s.sel(U, 'AC38'))
    k_t = r.cek('tekanan k TINV', tinv(0.05, veff_t['nilai']), s.sel(U, 'AC39'), TOL_REKONSTRUKSI_K, pakai_k=True)
    u_t = r.cek('tekanan U', uc_t['nilai'] * k_t['nilai'], s.sel(U, 'AC40'), TOL_REKONSTRUKSI_K, pakai_k=True)
    cmc_t = r.cek('tekanan CMC', acuan['cmc_tekanan_bar']['nilai'] * acuan['faktor_bar_per_bar']['nilai'], s.sel(U, 'AC41'))
    u_t_cetak = r.cek('tekanan U cetak (bar)', max(u_t['nilai'], cmc_t['nilai']), s.sel(U, 'AC42'), TOL_REKONSTRUKSI_K, pakai_k=True)

    # SERTIFIKAT: MPa = bar / 10.
    sert_std = r.cek('sertifikat standar (MPa)', std_terkoreksi['nilai'] / faktor, s.sel_cetak(S, 'D39'))
    sert_uut = s.sel_cetak(S, 'B39')
    sert_koreksi = r.cek('sertifikat koreksi (MPa)', sert_std['nilai'] - sert_uut['nilai'], s.sel_cetak(S, 'K39'))
    sert_u95 = r.cek('sertifikat U95 (MPa)', u_t_cetak['nilai'] / faktor, s.sel_cetak(S, 'K42'), TOL_REKONSTRUKSI_K, pakai_k=True)
    r.cek('sertifikat U95 P39 = K42', sert_u95['nilai'], s.sel_cetak(S, 'P39'), TOL_REKONSTRUKSI_K, pakai_k=True)
    sert_k = r.cek('sertifikat k tekanan', k_t['nilai'], s.sel_cetak(S, 'P43'), pakai_k=True)
    tekanan = {
        'uut_bar': uut_bar,
        'rata_standar_bar': rata_std,
        'deviasi_uut_standar': deviasi,
        'koreksi_uut_mutlak': mutlak,
        'stdev': stdev_t,
        'indeks_bar': indeks,
        'koreksi_standar_up': koreksi_up,
        'standar_terkoreksi_bar': std_terkoreksi,
        'rumus_indeks': s.rumus_sel(FC, 'Y41'),
        'budget': {
            'komponen': komp_tek,
            'jumlah_kuadrat': jumlah_t, 'jumlah_pangkat4_per_vi': jumlah_t4,
            'uc': uc_t, 'v_eff': veff_t, 'k': k_t, 'U': u_t, 'cmc': cmc_t, 'U_cetak_bar': u_t_cetak,
            'rumus_k': s.rumus_sel(U, 'AC39'),
        },
        'sertifikat': {
            'uut': sert_uut, 'standar': sert_std, 'koreksi': sert_koreksi, 'u95': sert_u95,
            'u95_P39': s.sel_cetak(S, 'P39'), 'k': sert_k,
        },
    }

    # ---- kondisi lingkungan: PERHITUNGAN FC rows 15, 16 + SERTIFIKAT --------------------------
    def lingkungan(baris, sert_nilai, sert_u95):
        awal = s.sel(FC, f'E{baris}')
        akhir = s.sel(FC, f'F{baris}')
        rata = r.cek(f'lingkungan baris {baris} rata-rata', (awal['nilai'] + akhir['nilai']) / 2, s.sel(FC, f'G{baris}'))
        delta = r.cek(f'lingkungan baris {baris} delta', abs(akhir['nilai'] - awal['nilai']), s.sel(FC, f'L{baris}'))
        koreksi = s.sel(FC, f'I{baris}')
        u95_std = s.sel(FC, f'N{baris}')
        u95_sert = r.cek(f'lingkungan baris {baris} U95 sertifikat', math.sqrt(delta['nilai'] ** 2 + u95_std['nilai'] ** 2), s.sel(FC, f'P{baris}'))
        r.cek(f'lingkungan baris {baris} nilai tercetak', rata['nilai'] + koreksi['nilai'], s.sel_cetak(S, sert_nilai))
        return {
            'awal': awal, 'akhir': akhir, 'average': rata,
            'indexed_value': s.sel(FC, f'H{baris}'), 'koreksi': koreksi,
            'delta': delta, 'u95_std_th': u95_std, 'u95_sertifikat': u95_sert,
            'rumus_indeks': s.rumus_sel(FC, f'H{baris}'),
            'sertifikat': {'nilai': s.sel_cetak(S, sert_nilai), 'u95': s.sel_cetak(S, sert_u95)},
        }

    lingk = {
        'thermohygro': s.teks(FC, 'E17'),
        'suhu': lingkungan(15, 'P13', 'T13'),
        'kelembaban': lingkungan(16, 'P14', 'T14'),
        # Bukti blok TH-6 di DATABASE: TH-6 = baris 56..60, TH-7 mulai baris 61. Rentang indeks SUHU di
        # `PERHITUNGAN FC!H15` untuk TH-6 adalah C57:C61 (turun satu baris); rentang RH di H16 memakai G56:G60.
        'database_th6': {
            'label_th6': s.teks(DB, 'B56'),
            'label_th7': s.teks(DB, 'B61'),
            'suhu_indexed_C56_C61': s.deret(DB, [f'C{b}' for b in range(56, 62)]),
            'suhu_instrumen_D56_D60': s.deret(DB, [f'D{b}' for b in range(56, 61)]),
            'rh_indexed_G56_G60': s.deret(DB, [f'G{b}' for b in range(56, 61)]),
        },
    }

    # ---- sel yang SENGAJA tidak dipakai sebagai acuan --------------------------------------
    tidak_dipakai = {
        'status_kedaluwarsa_standar': 'INPUT DATA!S23:S26 dan DATABASE!Z13:Z16 memakai NOW(): nilainya bergantung tanggal buka berkas.',
        'baris_rusak_sertifikat': 'SERTIFIKAT!B40:U41 berisi #REF! (baris tambahan kosong); tanpa efek ke angka cetak.',
    }

    return {
        'sha256_12': sha[:12],
        'sheet': {'masukan': I, 'rantai': [FC, U], 'sertifikat': S},
        'masukan': masukan,
        'acuan': acuan,
        'suhu': {'disk': disk, 'kinerja': kinerja, 'budget': suhu_budget},
        'tekanan': tekanan,
        'lingkungan': lingk,
        'tidak_dipakai': tidak_dipakai,
        'rekonstruksi': r.ringkas(),
    }


# ---------------------------------------------------------------------------------------------
# GAS DETECTOR (`Gas Detector Uli Skin (std Rigaz).xlsm`)
# ---------------------------------------------------------------------------------------------

# (kode gas, kolom data di INPUT DATA/PERHITUNGAN, baris rentang, baris resolusi). Blok budget di
# `PERHITUNGAN U95%` berjarak 18 baris: pengulangan di baris 9 + 18*i, titik ukur di C{7 + 18*i}.
GAS = [('CO', 'G', 14, 18), ('H2S', 'I', 15, 19), ('CH4', 'K', 16, 20), ('O2', 'M', 17, 21)]
# Tabel Thermobarometer di DATABASE: (kolom indexed, instrumen, koreksi, U95, baris awal, baris akhir)
TABEL_TH = {
    'suhu': ('C', 'D', 'E', 'F', 31, 35),
    'kelembaban': ('G', 'H', 'I', 'J', 31, 35),
    'tekanan': ('K', 'L', 'M', 'N', 31, 39),
}


def terdekat(nilai, daftar):
    """Indeks elemen `daftar` terdekat ke `nilai` (seri: yang pertama, seperti MATCH(MIN(ABS(..)),ABS(..),0))."""
    jarak = [abs(x - nilai) for x in daftar]
    return jarak.index(min(jarak))


def tanggal(s, sheet, sel):
    v = s.nilai(sheet, sel)
    if not hasattr(v, 'date'):
        raise ValueError(f'{sheet}!{sel} bukan tanggal')
    return {'sel': f'{sheet}!{sel}', 'nilai': v.date().isoformat()}


def kolom_budget_gas(s, sheet, baris):
    """Satu baris budget Gas Detector (`PERHITUNGAN U95%`): kolom M, P, R, T, W, Y, AB, AF."""
    return {
        'U': s.sel(sheet, f'M{baris}'),
        'pembagi': s.sel(sheet, f'P{baris}'),
        'vi': s.sel(sheet, f'R{baris}'),
        'ui': s.sel(sheet, f'T{baris}'),
        'ci': s.sel(sheet, f'W{baris}'),
        'uici': s.sel(sheet, f'Y{baris}'),
        'kuadrat': s.sel(sheet, f'AB{baris}'),
        'pangkat4_per_vi': s.sel(sheet, f'AF{baris}'),
    }


def harapkan(nama, sel, nilai):
    """Konstanta ketikan master (vi, pembagi, ci tetap): berhenti bila bukan nilai yang diklaim dokumen."""
    if abs(sel['nilai'] - nilai) > 1e-12:
        raise SystemExit(f'BERHENTI: {nama} ({sel["sel"]}) = {sel["nilai"]!r}, diharapkan {nilai!r}.')
    return sel


def gas_detector(path, kunci):
    sha, wf, wv = buka(path)
    s = Sumber(wf, wv)
    r = Rekonstruksi()

    # ---- masukan yang diketik --------------------------------------------------------------
    masukan = {
        'gas': [
            {
                'kode': kode,
                'label': s.teks(I, f'H{rentang}'),
                'satuan': s.teks(I, f'I{rentang}'),
                'rentang': s.sel(I, f'E{rentang}'),
                'resolusi': s.sel(I, f'E{res}'),
                'standar_nominal': s.sel(PH, f'{kol}27'),
                'pembacaan_sebelum': s.deret(I, [f'{kol}{b}' for b in (38, 39, 40)]),
                'pembacaan_sesudah': s.deret(I, [f'{kol}{b}' for b in (45, 46, 47)]),
            }
            for kode, kol, rentang, res in GAS
        ],
        'lingkungan': {
            'suhu_awal_akhir_c': s.deret(I, ['E26', 'F26']),
            'kelembaban_awal_akhir_pct': s.deret(I, ['E27', 'F27']),
            'tekanan_awal_akhir_hpa': s.deret(I, ['E28', 'F28']),
            'thermohygro': s.teks(I, 'E29'),
        },
    }

    # ---- tabel thermobarometer (DATABASE) --------------------------------------------------
    tabel_th = {}
    for param, (k_idx, k_ins, k_kor, k_u, b0, b1) in TABEL_TH.items():
        baris = range(b0, b1 + 1)
        t = {
            'indexed': s.deret(DB, [f'{k_idx}{b}' for b in baris]),
            'instrumen': s.deret(DB, [f'{k_ins}{b}' for b in baris]),
            'koreksi': s.deret(DB, [f'{k_kor}{b}' for b in baris]),
            'u95': s.deret(DB, [f'{k_u}{b}' for b in baris]),
        }
        for idx, ins, kor in zip(t['indexed']['nilai'], t['instrumen']['nilai'], t['koreksi']['nilai']):
            if ukur(ins + kor, idx) > TOL_REKONSTRUKSI:
                raise SystemExit(f'BERHENTI: indexed {param} tidak sama dengan instrumen + koreksi.')
        tabel_th[param] = t

    # ---- kondisi lingkungan: PERHITUNGAN baris 19..21 --------------------------------------
    # Master memilih titik tabel dengan "indexed value terdekat": suhu & kelembaban ke pembacaan AKHIR
    # (F19, F20), tekanan ke RATA-RATA (G21) — dibuktikan dari teks rumus H19:H21 di bawah.
    pemilih = {'suhu': ('F', 19), 'kelembaban': ('F', 20), 'tekanan': ('G', 21)}
    lingk = {}
    for param, baris in (('suhu', 19), ('kelembaban', 20), ('tekanan', 21)):
        t = tabel_th[param]
        kol_pilih, _ = pemilih[param]
        rumus_h = s.rumus(PH, f'H{baris}')
        if rumus_h is None or f'-{kol_pilih}{baris})' not in rumus_h.replace(' ', ''):
            raise SystemExit(f'BERHENTI: {PH}!H{baris} tidak memilih titik dengan {kol_pilih}{baris}: {rumus_h!r}')
        awal, akhir = s.sel(PH, f'E{baris}'), s.sel(PH, f'F{baris}')
        rata = r.cek(f'lingkungan {param} rata-rata', (awal['nilai'] + akhir['nilai']) / 2, s.sel(PH, f'G{baris}'))
        acuan_pilih = {'F': akhir, 'G': rata}[kol_pilih]['nilai']
        idx = terdekat(acuan_pilih, t['indexed']['nilai'])
        indexed = r.cek(f'lingkungan {param} indexed', t['indexed']['nilai'][idx], s.sel(PH, f'H{baris}'))
        koreksi = r.cek(f'lingkungan {param} koreksi', t['koreksi']['nilai'][idx], s.sel(PH, f'I{baris}'))
        delta = r.cek(f'lingkungan {param} delta', abs(akhir['nilai'] - awal['nilai']), s.sel(PH, f'M{baris}'))
        u95_std = r.cek(f'lingkungan {param} U95 std TH', t['u95']['nilai'][idx], s.sel(PH, f'O{baris}'))
        u95_sert = r.cek(f'lingkungan {param} U95 sertifikat', math.sqrt(delta['nilai'] ** 2 + u95_std['nilai'] ** 2), s.sel(PH, f'Q{baris}'))
        lingk[param] = {
            'awal': awal, 'akhir': akhir, 'average': rata, 'titik_dipilih_dari': kol_pilih,
            'indeks_terpilih': idx, 'indexed_value': indexed, 'koreksi': koreksi, 'delta': delta,
            'u95_std_th': u95_std, 'u95_sertifikat': u95_sert,
            'rumus_indeks': s.rumus_sel(PH, f'H{baris}'),
        }
    lingk['sertifikat'] = {
        'suhu': {
            'nilai': r.cek('sertifikat suhu = rata + koreksi', lingk['suhu']['average']['nilai'] + lingk['suhu']['koreksi']['nilai'], s.sel_cetak(S, 'U14')),
            'u95': r.cek('sertifikat suhu U95', lingk['suhu']['u95_sertifikat']['nilai'], s.sel_cetak(S, 'X14')),
        },
        'kelembaban': {
            'nilai': r.cek('sertifikat RH = rata + koreksi', lingk['kelembaban']['average']['nilai'] + lingk['kelembaban']['koreksi']['nilai'], s.sel_cetak(S, 'U15')),
            'u95': r.cek('sertifikat RH U95', lingk['kelembaban']['u95_sertifikat']['nilai'], s.sel_cetak(S, 'X15')),
        },
    }
    delta_suhu, delta_tekanan = lingk['suhu']['delta'], lingk['tekanan']['delta']

    # ---- per gas: rata-rata, koreksi, budget, cetak ----------------------------------------
    botol_fraksi = s.sel(DB, 'V11')
    hasil_gas = []
    for i, (kode, kol, rentang, res) in enumerate(GAS):
        g = masukan['gas'][i]
        titik = g['standar_nominal']
        base = 9 + 18 * i
        # Rata-rata, koreksi (UUT - standar, tanda master), stdev: sebelum dan sesudah adjustment.
        blok = {}
        for tahap, baris_rata, deret in (('sebelum', 32, g['pembacaan_sebelum']), ('sesudah', 43, g['pembacaan_sesudah'])):
            rata_t = r.cek(f'{kode} rata {tahap}', statistics.fmean(deret['nilai']), s.sel(PH, f'{kol}{baris_rata}'))
            koreksi_t = r.cek(f'{kode} koreksi {tahap}', rata_t['nilai'] - titik['nilai'], s.sel(PH, f'{kol}{baris_rata + 1}'))
            stdev_t = r.cek(f'{kode} stdev {tahap}', statistics.stdev(deret['nilai']), s.sel(PH, f'{kol}{baris_rata + 2}'))
            blok[tahap] = {'rata': rata_t, 'koreksi_uut_minus_standar': koreksi_t, 'stdev': stdev_t}
        sesudah = blok['sesudah']

        # Baris budget (urutan master): pengulangan, resolusi, sertifikat botol, suhu, tekanan.
        komp = {
            'pengulangan': kolom_budget_gas(s, U, base),
            'resolusi': kolom_budget_gas(s, U, base + 1),
            'sertifikat_botol': kolom_budget_gas(s, U, base + 2),
            'suhu': kolom_budget_gas(s, U, base + 3),
            'tekanan': kolom_budget_gas(s, U, base + 4),
        }
        # Hulu tiap komponen dihitung ulang dari sel dasar.
        r.cek(f'{kode} U pengulangan = STDEV sesudah', sesudah['stdev']['nilai'], komp['pengulangan']['U'])
        # Resolusi: tiga gas pertama memakai $G$6 (resolusi CO, INPUT E18), O2 memakai G60 (resolusi O2).
        res_master = s.sel(U, 'G6' if i < 3 else 'G60')
        r.cek(f'{kode} U resolusi = res_master/2', res_master['nilai'] * 0.5, komp['resolusi']['U'])
        r.cek(f'{kode} U botol = 5% x titik', botol_fraksi['nilai'] * titik['nilai'], komp['sertifikat_botol']['U'])
        r.cek(f'{kode} U suhu = delta suhu', delta_suhu['nilai'], komp['suhu']['U'])
        r.cek(f'{kode} U tekanan = delta tekanan / 10', delta_tekanan['nilai'] / 10, komp['tekanan']['U'])
        # Konstanta ketikan master.
        for nama, vi in (('pengulangan', 2), ('resolusi', 60), ('sertifikat_botol', 200), ('suhu', 200), ('tekanan', 200)):
            harapkan(f'{kode} vi {nama}', komp[nama]['vi'], vi)
        for nama in ('pengulangan', 'resolusi', 'suhu'):
            r.cek(f'{kode} pembagi {nama} = akar 3', math.sqrt(3), komp[nama]['pembagi'])
        harapkan(f'{kode} pembagi botol', komp['sertifikat_botol']['pembagi'], 2)
        harapkan(f'{kode} pembagi tekanan', komp['tekanan']['pembagi'], 5)
        for nama in ('pengulangan', 'resolusi', 'sertifikat_botol'):
            harapkan(f'{kode} ci {nama}', komp[nama]['ci'], 1)
        r.cek(f'{kode} ci suhu = 0,34% x titik', 0.0034 * titik['nilai'], komp['suhu']['ci'])
        r.cek(f'{kode} ci tekanan = 0,98% x titik', 0.0098 * titik['nilai'], komp['tekanan']['ci'])
        rumus_t = s.rumus(U, f'T{base + 4}')
        if rumus_t is None or 'SQRT(P' not in rumus_t.replace(' ', ''):
            raise SystemExit(f'BERHENTI: {U}!T{base + 4} bukan M/SQRT(P): {rumus_t!r}')
        jk, jp4 = 0.0, 0.0
        for nama, b in komp.items():
            pembagi = math.sqrt(5) if nama == 'tekanan' else None
            kuad, p4, _ = cek_baris_budget(r, f'{kode} {nama}', b, pembagi)
            jk += kuad
            jp4 += p4
        jumlah = r.cek(f'{kode} jumlah kuadrat', jk, s.sel(U, f'AB{base + 5}'))
        jumlah4 = r.cek(f'{kode} jumlah pangkat4/vi', jp4, s.sel(U, f'AF{base + 5}'))
        uc = r.cek(f'{kode} uc', math.sqrt(jk), s.sel(U, f'AB{base + 6}'))
        veff = r.cek(f'{kode} v_eff', uc['nilai'] ** 4 / jumlah4['nilai'], s.sel(U, f'AB{base + 7}'))
        k = r.cek(f'{kode} k TINV', tinv(0.05, veff['nilai']), s.sel(U, f'AB{base + 8}'), TOL_REKONSTRUKSI_K, pakai_k=True)
        u_hitung = r.cek(f'{kode} U', uc['nilai'] * k['nilai'], s.sel(U, f'AB{base + 9}'), TOL_REKONSTRUKSI_K, pakai_k=True)
        # CMC: sel DATABASE!S5/S23/S41/S59 kosong, jadi baris CMC = 0 dan U cetak = U hitung.
        cmc_sel = s.opsi(DB, f'S{5 + 18 * i}')
        if cmc_sel['nilai'] is not None or cmc_sel['teks'] is not None:
            raise SystemExit(f'BERHENTI: {cmc_sel["sel"]} tidak kosong; fixture memakai asumsi tanpa lantai CMC.')
        cmc = r.cek(f'{kode} CMC (sel kosong = 0)', 0.0, s.sel(U, f'AB{base + 10}'))
        u_cetak = r.cek(f'{kode} U cetak = MAX(U, CMC)', max(u_hitung['nilai'], cmc['nilai']), s.sel(U, f'AB{base + 11}'), TOL_REKONSTRUKSI_K, pakai_k=True)

        # SERTIFIKAT: standar (J), UUT (N), koreksi = standar - UUT (R), U95 (U); satu baris per gas (24..27).
        b_s = 24 + i
        sert_std = r.cek(f'{kode} sertifikat standar', titik['nilai'], s.sel_cetak(S, f'J{b_s}'))
        sert_uut = r.cek(f'{kode} sertifikat UUT = rata sesudah', sesudah['rata']['nilai'], s.sel_cetak(S, f'N{b_s}'))
        sert_kor = r.cek(f'{kode} sertifikat koreksi = standar - UUT', sert_std['nilai'] - sert_uut['nilai'], s.sel_cetak(S, f'R{b_s}'))
        sert_u95 = r.cek(f'{kode} sertifikat U95', u_cetak['nilai'], s.sel_cetak(S, f'U{b_s}'), TOL_REKONSTRUKSI_K, pakai_k=True)
        hasil_gas.append({
            'kode': kode,
            'titik_ukur': titik,
            'sebelum_adjustment': blok['sebelum'],
            'sesudah_adjustment': sesudah,
            'budget': {
                'komponen': komp,
                'jumlah_kuadrat': jumlah, 'jumlah_pangkat4_per_vi': jumlah4,
                'uc': uc, 'v_eff': veff, 'k': k, 'U': u_hitung,
                'cmc_sel_kosong': cmc_sel, 'cmc': cmc, 'U_cetak': u_cetak,
                'rumus_k': s.rumus_sel(U, f'AB{base + 8}'),
                'resolusi_dipakai_master': res_master,
                'rumus_resolusi': s.rumus_sel(U, f'M{base + 1}'),
            },
            'sertifikat': {'standar': sert_std, 'uut': sert_uut, 'koreksi': sert_kor, 'u95': sert_u95},
        })

    # k di sertifikat: SATU sel U28 = AB71 (blok O2), dicetak dengan format `0`.
    rumus_k = s.rumus(S, 'U28')
    if rumus_k is None or 'AB71' not in rumus_k:
        raise SystemExit(f'BERHENTI: {S}!U28 bukan rujukan ke AB71: {rumus_k!r}')
    k_sert = r.cek('sertifikat k = AB71 (O2)', hasil_gas[3]['budget']['k']['nilai'], s.sel_cetak(S, 'U28'), pakai_k=True)

    # ---- acuan botol standar (DATABASE) ----------------------------------------------------
    botol = []
    for i, (kode, _, _, _) in enumerate(GAS):
        b = 13 + i
        botol.append({
            'kode': kode,
            'u95': s.sel(DB, f'V{b}'),
            'rumus_u95': s.rumus_sel(DB, f'V{b}'),
            'kalibrasi': tanggal(s, DB, f'W{b}'),
            'interval_tahun': s.sel(DB, f'X{b}'),
            'jatuh_tempo_diketik': tanggal(s, DB, f'Y{b}'),
        })

    tidak_dipakai = {
        'status_kedaluwarsa_standar': 'DATABASE!X11 = NOW() dan DATABASE!Z13:Z16 = Y - X11 (sisa hari): nilainya bergantung tanggal hitung terakhir berkas.',
        'jatuh_tempo_termobarometer': {
            'sel': f'{DB}!Q31', 'rumus': s.rumus(DB, 'Q31'),
            'catatan': 'Rumus merujuk $AJ$4 yang kosong; tanggal cache tidak dipakai.',
        },
        'resolusi_G6': 'M28 dan M46 memakai $G$6 (resolusi CO) bukan resolusi gasnya sendiri; sama pada sampel (semua 1).',
        'label_standar_INPUT_T24_T27': 'Label "pH 4/pH 7/pH 10/thermo&sensor" di INPUT DATA!T24:T27 adalah sisa salin-tempel.',
    }

    return {
        'sha256_12': sha[:12],
        'sheet': {'masukan': I, 'rantai': [PH, U], 'sertifikat': S, 'acuan': DB},
        'masukan': masukan,
        'tabel_thermobarometer': tabel_th,
        'botol': {'fraksi_u95': botol_fraksi, 'gas': botol},
        'lingkungan': lingk,
        'gas': hasil_gas,
        'sertifikat_k': k_sert,
        'tidak_dipakai': tidak_dipakai,
        'rekonstruksi': r.ringkas(),
    }


def dispensett(path, kunci):
    """Dispensett: tidak punya workbook sendiri. Profil `DispensettProfile` memakai dua master Piston Volume
    (Fixed dan Graduated) dengan `INPUT DATA!E5 = 2` ("Dispenset"). Tak satu pun sampel yang tersimpan berisi
    Dispensett (Fixed = Piston pipette, Graduated = Buret Digital), jadi yang disalin di sini hanya bagian
    Dispensett yang ADA di workbook: tabel MPE ISO 8655, pita CMC, teks rumus pemilih (`J48`, `AE10`), dan daftar
    sel yang membaca jenis alat. Tidak ada angka hasil hitung Dispensett yang dikarang.
    """
    import re

    from openpyxl.worksheet.formula import ArrayFormula

    folder = os.path.dirname(path)
    berkas = {
        'fixed': 'Master Olah Data_Fixed Piston Volume.xlsm',
        'graduated': 'Master Olah Data_Graduated Piston Volume.xlsm',
    }
    TM = 'Tabel MPE'
    hasil = {}

    for nama, f in berkas.items():
        sha, wf, wv = buka(os.path.join(folder, f))
        s = Sumber(wf, wv)

        # --- tabel MPE Dispenset: `Tabel MPE!B31:D47`; '-' = tidak ada MPE
        mpe = []
        for r in range(31, 48):
            mpe.append({
                'nominal_ml': s.sel(TM, f'B{r}'),
                'single_stroke_ul': s.opsi(TM, f'C{r}'),
                'multi_stroke_ul': s.opsi(TM, f'D{r}'),
            })

        # --- pita CMC Dispenset: `DATABASE!Z6:AA8` (label rentang + CMC dalam ml)
        pita = [{'rentang': s.teks(DB, f'Z{r}'), 'cmc_ml': s.sel(DB, f'AA{r}')} for r in range(6, 9)]

        # --- sel yang memilih per-jenis, teks rumus apa adanya
        rumus = {
            'cmc_J48': s.rumus_sel(U, 'J48'),
            'mpe_AE10': s.rumus_sel(S, 'AE10'),
            'jenis_Y15': s.rumus_sel(I, 'Y15'),
            'sub_jenis_Y23': s.rumus_sel(I, 'Y23'),
            'kapasitas_C33': s.rumus_sel(U, 'C33'),
            'nominal_AE8': s.rumus_sel(S, 'AE8'),
            'indeks_AI9': s.rumus_sel(S, 'AI9'),
        }
        if nama == 'graduated':
            # blok MPE per titik: titik 2 dan 3 mencari kunci di `$AE$17` / `$AE$23` (sel indeks Piston Pipette)
            # sementara indeks Dispenset ada di `AI17` / `AI23`.
            for sel in ('AE18', 'AE24', 'AI17', 'AI23', 'AE17', 'AE23'):
                rumus[f'mpe_{sel}'] = s.rumus_sel(S, sel)

        # --- sampel tersimpan: jenis dan sub-jenis yang dipilih
        sampel = {
            'kode_jenis': s.sel(I, 'E5'),
            'kode_sub_jenis': s.sel(I, 'E6'),
            'jenis': s.teks(I, 'Y15'),
            'sub_jenis': s.teks(I, 'Y23'),
            'kapasitas_E14': s.sel(I, 'E14'),
        }

        # --- daftar sub-jenis (`sub_jenis` = `Tabel MPE!G3:H6`): kode `INPUT DATA!E6` -> nama
        tabel_sub_jenis = [{'kode': s.sel(TM, f'G{r}'), 'nama': s.teks(TM, f'H{r}')} for r in range(3, 7)]

        # --- nama rentang yang dipakai tabel
        nama_rentang = {n: wf.defined_names[n].attr_text for n in ('Index_dispenset', 'MPE_dispenset', 'sub_jenis')
                        if n in wf.defined_names}

        # --- sel yang MEMBACA jenis alat (rujukan langsung; bukan graf dependensi penuh)
        pola = {
            ('PERHITUNGAN U95%', 'C4'): re.compile(r"(?<![A-Z$!])\$?C\$?4(?![0-9])"),
            ('PERHITUNGAN', 'E2'): re.compile(r"(?<![A-Z$!])\$?E\$?2(?![0-9])"),
            ('SERTIFIKAT', 'AE6'): re.compile(r"\$?AE\$?6(?![0-9])"),
            ('INPUT DATA', 'Y15'): re.compile(r"\$?Y\$?15(?![0-9])"),
            ('INPUT DATA', 'E5'): re.compile(r"(?<![A-Z$])\$?E\$?5(?![0-9])"),
        }
        pembaca = {f'{a}!{b}': [] for a, b in pola}
        for ws in wf.worksheets:
            for baris in ws.iter_rows():
                for c in baris:
                    v = c.value
                    if isinstance(v, ArrayFormula):
                        v = v.text
                    if not (isinstance(v, str) and v.startswith('=')):
                        continue
                    for (sheet_ref, sel_ref), rx in pola.items():
                        # rujukan tanpa awalan sheet hanya berarti bila sel ada di sheet yang sama
                        lokal = ws.title == sheet_ref
                        eksplisit = f"'{sheet_ref}'!" in v or f'{sheet_ref}!' in v
                        if (lokal or eksplisit) and rx.search(v):
                            pembaca[f'{sheet_ref}!{sel_ref}'].append(f'{ws.title}!{c.coordinate}')
        hasil[nama] = {
            'sha256_12': sha[:12],
            'sampel_tersimpan': sampel,
            'mpe_dispenset': mpe,
            'pita_cmc_dispenset': pita,
            'rumus': rumus,
            'tabel_sub_jenis': tabel_sub_jenis,
            'nama_rentang': nama_rentang,
            'pembaca_sel_jenis': pembaca,
        }

    return hasil


GENERATOR = {'autoclave': autoclave, 'gas_detector': gas_detector, 'dispensett': dispensett}


def tulis(nama, kunci, isi):
    kepala = {
        '_digenerate_oleh': 'docs/skrip/gen-fixture-paritas-batch9a.py',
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
            tulis(KELUARAN[kunci], 'workbook', GENERATOR[kunci](os.path.join(sumber, BERKAS[kunci]), kunci))
    except SandiTidakAda as e:
        raise SystemExit(f'BERHENTI: variabel lingkungan {e} tidak ada.')
    print('selesai:', KELUAR)


if __name__ == '__main__':
    main()
