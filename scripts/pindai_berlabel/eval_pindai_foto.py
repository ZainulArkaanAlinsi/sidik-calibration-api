#!/usr/bin/env python3
"""Ukur akurasi bacaan lembar dari RESPONS TERSIMPAN `POST /api/v1/pindai-lembar`
terhadap kunci berlabel. TIDAK memanggil Gemini / jaringan apa pun.

    python eval_pindai_foto.py --kunci kunci_foto1_uvvis.json --respons respons.json \
        [--foto C:/lokal/tt_foto1_uvvis.jpg] [--json]

- `--respons`: badan JSON respons endpoint (kunci `tabel[].kolom/baris[][]{teks,kosong,dicoret,ragu}`),
  disimpan LOKAL di luar repo (memuat nama pelanggan).
- `--foto`: opsional; hanya untuk mencocokkan sha256 dengan kunci. Foto tidak pernah dibaca ke mana-mana.
- Metrik field memakai `evaluate()` milik skill sidik-camera-ai (scripts/eval_extraction.py);
  lokasinya dari `--eval-script` atau env `SIDIK_EVAL_EXTRACTION` atau
  `~/.claude/skills/sidik-camera-ai/scripts/eval_extraction.py`.
- Tambahan: akurasi digit = 1 - (jarak edit digit / jumlah karakter kunci), per sel lalu dijumlah.

Status kunci dibawa ke laporan: bila kunci belum diverifikasi manusia, laporan
berlabel "kunci belum diverifikasi manusia" dan bukan klaim akurasi.
"""
import argparse
import hashlib
import importlib.util
import json
import os
import sys


def muat_evaluator(path=None):
    path = path or os.environ.get("SIDIK_EVAL_EXTRACTION") or os.path.join(
        os.path.expanduser("~"), ".claude", "skills", "sidik-camera-ai", "scripts", "eval_extraction.py")
    if not os.path.isfile(path):
        raise SystemExit(f"eval_extraction.py tidak ditemukan di {path} (pakai --eval-script / SIDIK_EVAL_EXTRACTION)")
    spec = importlib.util.spec_from_file_location("eval_extraction", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def _sel_truth(kolom, label, teks):
    return {"field_name": kolom, "raw_text": teks, "normalized_value": teks, "status": "EXTRACTED"}


def kunci_ke_skema(kunci):
    """Kunci berlabel -> payload truth skema skill. Sel null (tak dikunci) dilewati."""
    tabel = []
    for t in kunci["tabel"]:
        baris = []
        for b in t["baris"]:
            sel = [_sel_truth(k, b["label"], s) for k, s in zip(t["kolom"], b["sel"]) if s is not None]
            if sel:
                baris.append({"row_label": b["label"], "cells": sel})
        tabel.append({"columns": [{"header_path": k, "role": "uut_indication"} for k in t["kolom"]],
                      "rows": baris})
    return {"tables": tabel}


def _cocok_tabel(tabel_pred, t_kunci, idx):
    kata = t_kunci.get("cocok", "").lower()
    for p in tabel_pred:
        if kata and kata in ((p.get("judul") or "") + " " + " ".join(p.get("kolom") or [])).lower():
            return p
    return tabel_pred[idx] if idx < len(tabel_pred) else None


def _indeks_kolom(kolom_pred, nama, urut, jumlah):
    for i, k in enumerate(kolom_pred):
        if (k or "").strip().upper() == nama.upper():
            return i
    # cadangan: N kolom terakhir = kolom ukur kunci
    i = len(kolom_pred) - jumlah + urut
    return i if 0 <= i < len(kolom_pred) else None


def respons_ke_skema(respons, kunci):
    """Respons endpoint -> payload pred, dibentuk sejajar dengan tabel kunci.
    teks null/kosong -> raw_text "" ; ragu atau dicoret -> LOW_CONFIDENCE ; selain itu EXTRACTED.
    Baris dicocokkan menurut urutan baris data (kunci baris ke-i = baris respons ke-i)."""
    tabel_pred = respons.get("tabel") or []
    hasil = []
    for ti, t in enumerate(kunci["tabel"]):
        p = _cocok_tabel(tabel_pred, t, ti)
        baris_out = []
        for ri, b in enumerate(t["baris"]):
            sel_out = []
            baris_p = (p or {}).get("baris") or []
            row = baris_p[ri] if ri < len(baris_p) else []
            for ki, nama in enumerate(t["kolom"]):
                ci = _indeks_kolom((p or {}).get("kolom") or [], nama, ki, len(t["kolom"]))
                c = row[ci] if ci is not None and ci < len(row) and isinstance(row[ci], dict) else None
                if c is None:
                    sel_out.append({"field_name": nama, "raw_text": "", "status": "NOT_FOUND"})
                    continue
                teks = (c.get("teks") or "") if not c.get("kosong") else ""
                status = "LOW_CONFIDENCE" if (c.get("ragu") or c.get("dicoret")) else "EXTRACTED"
                sel_out.append({"field_name": nama, "raw_text": teks, "normalized_value": teks or None,
                                "status": status})
            baris_out.append({"row_label": b["label"], "cells": sel_out})
        hasil.append({"columns": [{"header_path": k, "role": "uut_indication"} for k in t["kolom"]],
                      "rows": baris_out})
    return {"tables": hasil}


def akurasi_digit(ev, truth, pred):
    t, p = ev.flatten(truth), ev.flatten(pred)
    edit = total = 0
    for key, (tf, _) in t.items():
        tr = "".join(ch for ch in tf["raw_text"] if ch.isdigit())
        pr = "".join(ch for ch in (p.get(key, ({"raw_text": ""}, False))[0]["raw_text"]) if ch.isdigit())
        edit += ev.levenshtein(tr, pr)
        total += len(tr)
    return round(1 - edit / total, 4) if total else None


def laporan(kunci, respons, ev):
    truth, pred = kunci_ke_skema(kunci), respons_ke_skema(respons, kunci)
    r = ev.evaluate(truth, pred)
    r["digit_accuracy"] = akurasi_digit(ev, truth, pred)
    r["status_kunci"] = kunci.get("_status", "tidak dinyatakan")
    r["terukur_pada"] = "foto asli, respons tersimpan; " + r["status_kunci"]
    return r


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--kunci", required=True)
    ap.add_argument("--respons", required=True)
    ap.add_argument("--foto")
    ap.add_argument("--eval-script")
    ap.add_argument("--json", action="store_true")
    a = ap.parse_args(argv)
    with open(a.kunci, encoding="utf-8") as f:
        kunci = json.load(f)
    with open(a.respons, encoding="utf-8") as f:
        respons = json.load(f)
    if a.foto:
        with open(a.foto, "rb") as f:
            sha = hashlib.sha256(f.read()).hexdigest()
        if sha != kunci.get("foto", {}).get("sha256"):
            raise SystemExit("sha256 foto tidak cocok dengan kunci: bukan foto yang dilabeli")
    r = laporan(kunci, respons, muat_evaluator(a.eval_script))
    if a.json:
        print(json.dumps(r, indent=2, ensure_ascii=False))
    else:
        print(f"[{r['status_kunci']}]")
        for k in ("fields", "raw_exact", "digit_accuracy", "value_match", "empty_fidelity",
                  "critical_false_accept", "flag_recall"):
            print(f"{k:24} {r[k]}")
        for e in r["errors"][:20]:
            print(f"  {e['key']}: kunci={e['truth']!r} baca={e['pred']!r} status={e['status']}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
