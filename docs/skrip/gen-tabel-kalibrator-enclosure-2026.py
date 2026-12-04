#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Generator data standar enclosure edisi master 12 Nov 2026.

Keluaran:

  * `database/data/tabel-kalibrator-enclosure-2026.json`: isi draf paket acuan
    `enclosure` (perintah `acuan:draf-standar-enclosure`). Bentuknya sama
    dengan `tabel-kalibrator-enclosure.json` ditambah kunci `edisi_standar`.
  * `database/data/rekaman-drift-recorder-enclosure-2026.json`: tabel
    `Drift Rec TC Type K/N` (sertifikat recorder 2025 lawan 2026) yang
    menurunkan drift `meter.recorder.drift`.

Sumber: ekspor CSV master 12 Nov 2026 (Excel COM, read-only, makro mati, nilai
`Value2`; baris/kolom CSV 0-based = alamat Excel - 1):

  * `Master_Olah_Data_Suhu_Enclosure_Yokogawa_2026-11-12/STANDAR KALIBRATOR.csv`
    (workbook `Master Olah Data_Suhu_Enclosure_Yokogawa.xlsm`, sha256 900e4b4e...).
    Kolom Constant di workbook ini sama persis dengan master lama.
  * `Master_Olah_Data_Suhu_Enclosure_Recorder_2026-11-12/Standar_Kalibrator.csv`,
    `Drift Rec TC Type K.csv`, `Drift Rec TC Type N.csv` (workbook
    `Master Olah Data_Suhu_Enclosure_Recorder.xlsm2.xlsm`, sha256 23cfb9a9...).

Pemetaan baris/kolom memakai `gen-tabel-kalibrator-enclosure.py` apa adanya.
Jalur yang sama, diekspor dari master lama dengan cara yang sama, menghasilkan
`tabel-kalibrator-enclosure.json` persis kecuali 60 nilai titik -20 °C (lihat
TAHAN_MIN20 di bawah). Jadi selisih berkas 2026 terhadap berkas lama hanya data
standar 2026.

TAHAN_MIN20: JSON repo tidak memuat titik -20 °C di `meter.recorder.u95` dan
`sensor.recorder.{koreksi,u95}` Type N, padahal master memuatnya. Keputusan
pemilik/lab soal ini masih terbuka (`database/data/peta-sel/enclosure.json`,
`tidak_dipetakan`). Edisi 2026 mengikuti konvensi yang sama supaya keputusan
itu tidak ikut terbawa diam-diam.

Jalankan:
    python docs/skrip/gen-tabel-kalibrator-enclosure-2026.py
"""
from __future__ import annotations

import datetime
import importlib.util
import json
import pathlib
import tempfile

AKAR = pathlib.Path(__file__).resolve().parents[2]
SUHU = AKAR / "Project-PT-Sidik/alat-alat-Pt-Sidik/suhu_&_kelembapan"
DIR_CY = SUHU / "Master_Olah_Data_Suhu_Enclosure_Yokogawa_2026-11-12"
DIR_REC = SUHU / "Master_Olah_Data_Suhu_Enclosure_Recorder_2026-11-12"
KELUAR_TABEL = AKAR / "database/data/tabel-kalibrator-enclosure-2026.json"
KELUAR_DRIFT = AKAR / "database/data/rekaman-drift-recorder-enclosure-2026.json"

EDISI = {
    "kode": "master-2026-11-12",
    "label": "Data standar enclosure 2026 (master 12 Nov 2026)",
    "workbook": {
        "yokogawa_constant": "Master Olah Data_Suhu_Enclosure_Yokogawa.xlsm (sha256 900e4b4e...)",
        "recorder": "Master Olah Data_Suhu_Enclosure_Recorder.xlsm2.xlsm (sha256 23cfb9a9...)",
    },
}

# Pasangan baris persis rumus kolom W master (ABS(MIN(lama,baru)-MAX(lama,baru))),
# hasil = MAX(...)/2. Type K: W41..W49 -> W50; Type N: W48..W58 -> W59 (baris
# 700 °C sertifikat 2025, baris 38, tidak dipasangkan master karena sertifikat
# 2026 tidak memuat 700 °C).
DRIFT = {
    "Type K": {
        "berkas": "Drift Rec TC Type K.csv",
        "tanggal_lama": "B25",
        "tanggal_baru": "B39",
        "pasangan": list(zip(range(27, 36), range(41, 50))),
        "sel_hasil": "W50",
        "sel_tabel_drift": "Standar_Kalibrator!AU9",
    },
    "Type N": {
        "berkas": "Drift Rec TC Type N.csv",
        "tanggal_lama": "B28",
        "tanggal_baru": "B46",
        "pasangan": [(30, 48), (31, 49), (32, 50), (33, 51), (34, 52), (35, 53), (36, 54), (37, 55), (39, 56), (40, 57), (41, 58)],
        "sel_hasil": "W59",
        "sel_tabel_drift": "Standar_Kalibrator!AU8",
    },
}


def muat_generator():
    spec = importlib.util.spec_from_file_location("gen_enclosure", AKAR / "docs/skrip/gen-tabel-kalibrator-enclosure.py")
    modul = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(modul)
    return modul


def sel(rows, alamat: str) -> str:
    kolom = 0
    huruf = "".join(c for c in alamat if c.isalpha())
    for c in huruf:
        kolom = kolom * 26 + ord(c) - 64
    baris = int(alamat[len(huruf):])
    row = rows[baris - 1]
    return row[kolom - 1].strip() if kolom - 1 < len(row) else ""


def tanggal_excel(serial: str) -> str:
    return (datetime.date(1899, 12, 30) + datetime.timedelta(days=int(float(serial)))).isoformat()


def tahan_min20(data: dict) -> int:
    dibuang = 0
    for tipe in ("Type N", "Type K"):
        for kanal in data["meter"]["recorder"]["u95"][tipe].values():
            dibuang += kanal.pop("-20", None) is not None
    for kolom in ("koreksi", "u95"):
        for kanal in data["sensor"]["recorder"][kolom]["Type N"].values():
            dibuang += kanal.pop("-20", None) is not None
    return dibuang


def rekaman_drift(gen) -> dict:
    hasil = {
        "_catatan": "Tabel 'Drift Rec TC Type K/N' master Recorder 12 Nov 2026. Drift = MAX(|MIN(lama,baru)-MAX(lama,baru)|)/2 "
        "per pasangan baris (rumus kolom W master), lalu dirujuk Tabel_Drift_Recorder. Diuji ulang oleh "
        "App\\Support\\DriftRekamanKalibrator dan tests/Unit/DataStandarEnclosure2026Test.",
        "sumber": "Project-PT-Sidik/alat-alat-Pt-Sidik/suhu_&_kelembapan/Master_Olah_Data_Suhu_Enclosure_Recorder_2026-11-12/",
        "tipe": {},
    }
    for tipe, d in DRIFT.items():
        rows = gen.baca_csv(DIR_REC / d["berkas"])
        pasangan = []
        for lama, baru in d["pasangan"]:
            titik_lama = gen.kunci_suhu(sel(rows, f"B{lama}"))
            titik_baru = gen.kunci_suhu(sel(rows, f"B{baru}"))
            assert titik_lama == titik_baru, (tipe, lama, baru)
            pasangan.append({
                "titik": titik_baru,
                "sel_lama": f"C{lama}:V{lama}",
                "sel_baru": f"C{baru}:V{baru}",
                "lama": [float(sel(rows, f"{chr(67 + i)}{lama}")) for i in range(20)],
                "baru": [float(sel(rows, f"{chr(67 + i)}{baru}")) for i in range(20)],
                "selisih_master": float(sel(rows, f"W{baru}")),
            })
        hasil["tipe"][tipe] = {
            "berkas": d["berkas"],
            "tanggal_sertifikat_lama": tanggal_excel(sel(rows, d["tanggal_lama"])),
            "tanggal_sertifikat_baru": tanggal_excel(sel(rows, d["tanggal_baru"])),
            "sel_hasil": d["sel_hasil"],
            "drift_master": float(sel(rows, d["sel_hasil"])),
            "dirujuk": d["sel_tabel_drift"],
            "pasangan": pasangan,
        }
    return hasil


def main() -> None:
    gen = muat_generator()
    with tempfile.TemporaryDirectory() as tmp:
        keluar = pathlib.Path(tmp) / "out.json"
        gen.main(keluar, DIR_CY, DIR_REC)
        data = json.loads(keluar.read_text(encoding="utf-8"))

    dibuang = tahan_min20(data)
    assert dibuang == 60, dibuang
    data = {"edisi_standar": EDISI, **data}
    KELUAR_TABEL.write_text(json.dumps(data, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
    print(f"Ditulis {KELUAR_TABEL} (titik -20 ditahan: {dibuang})")

    KELUAR_DRIFT.write_text(json.dumps(rekaman_drift(gen), indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
    print(f"Ditulis {KELUAR_DRIFT}")


if __name__ == "__main__":
    main()
