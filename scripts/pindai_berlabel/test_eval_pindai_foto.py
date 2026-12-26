"""Uji PLUMBING pada respons SINTETIS (dibentuk dari kunci). Bukan akurasi: belum terukur pada foto asli."""
import json
import os
import unittest

import eval_pindai_foto as m

DIR = os.path.dirname(os.path.abspath(__file__))
try:
    EV = m.muat_evaluator()
except SystemExit:
    EV = None


def kunci():
    with open(os.path.join(DIR, "kunci_foto1_uvvis.json"), encoding="utf-8") as f:
        return json.load(f)


def respons_dari(k, ubah=None):
    tabel = []
    for ti, t in enumerate(k["tabel"]):
        baris = []
        for ri, b in enumerate(t["baris"]):
            sel = [{"teks": "x", "kosong": False, "dicoret": False, "ragu": False},
                   {"teks": b["label"], "kosong": False, "dicoret": False, "ragu": False}]
            for ci, s in enumerate(b["sel"]):
                teks = ubah(ti, ri, ci, s) if ubah else s
                sel.append({"teks": teks, "kosong": teks is None, "dicoret": False, "ragu": False})
            baris.append(sel)
        tabel.append({"judul": t["judul"], "kolom": ["No", "Std"] + t["kolom"], "baris": baris})
    return {"tabel": tabel}


@unittest.skipIf(EV is None, 'eval_extraction.py skill tidak ada di mesin ini')
class EvalPindaiFotoTest(unittest.TestCase):
    def test_kunci_berlabel_belum_diverifikasi(self):
        k = kunci()
        self.assertIn("belum diverifikasi manusia", k["_status"])
        self.assertEqual(68, sum(1 for t in k["tabel"] for b in t["baris"] for s in b["sel"] if s is not None))

    def test_respons_sempurna(self):
        r = m.laporan(kunci(), respons_dari(kunci()), EV)
        self.assertEqual(68, r["fields"])
        self.assertEqual(1.0, r["raw_exact"])
        self.assertEqual(1.0, r["digit_accuracy"])
        self.assertIn("belum diverifikasi manusia", r["terukur_pada"])

    def test_satu_digit_salah_dan_satu_hilang(self):
        def ubah(ti, ri, ci, s):
            if (ti, ri, ci) == (0, 0, 0):
                return "287.6"  # 1 digit salah dari 287.5
            if (ti, ri, ci) == (1, 0, 0):
                return None  # tak terbaca
            return s
        r = m.laporan(kunci(), respons_dari(kunci(), ubah), EV)
        self.assertEqual(round(66 / 68, 4), r["raw_exact"])
        self.assertEqual(2, len(r["errors"]))
        # 1 salah + 4 digit hilang (478.2 -> "")
        self.assertEqual(round(1 - 5 / sum(len(''.join(c for c in s if c.isdigit()))
                                            for t in kunci()["tabel"] for b in t["baris"]
                                            for s in b["sel"] if s), 4), r["digit_accuracy"])

    def test_sel_tak_dikunci_dilewati(self):
        k = kunci()
        self.assertIsNone(k["tabel"][1]["baris"][6]["sel"][2])  # c060
        r = m.laporan(k, respons_dari(k), EV)
        self.assertEqual([], r["errors"])


if __name__ == "__main__":
    unittest.main()
