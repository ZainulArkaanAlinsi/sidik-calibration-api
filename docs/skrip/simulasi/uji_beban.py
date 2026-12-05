#!/usr/bin/env python3
"""
Uji beban + konkurensi SIDIK API dengan data palsu organisasi SIMULASI.

Keputusan pemilik 5 Des 2026: uji dijalankan LANGSUNG di produksi, data palsu di
organisasi `SIMULASI` (kontrak `sidik-dokumentasi/2026-12-05/KONTRAK-AKUN-DAN-SIMULASI.md`).
Server yang sama dipakai teknisi sungguhan, jadi uji ini BERHENTI SENDIRI bila
error >10% atau p95 >15 detik selama 1 menit.

k6 tidak terpasang di mesin kerja (dicek 5 Des 2026), jadi ini Python asyncio + httpx
(`pip install httpx`).

Token pintu simulasi dibaca dari env `SIMULASI_TOKEN` (TIDAK pernah dari argumen,
supaya tidak tersimpan di riwayat shell). Sandi akun simulasi diminta baru di
setiap `siapkan` (atur_ulang_sandi) dan hanya disimpan di memori proses ini.

Perintah:
  python uji_beban.py --url URL siapkan      # tanam data (bertahap, idempoten)
  python uji_beban.py --url URL uji          # siapkan(akun, sandi baru) + uji beban + laporan
  python uji_beban.py --url URL bersihkan    # hitung dulu (kosongan); hapus hanya dengan --ya
  python uji_beban.py --url URL status
"""

from __future__ import annotations

import argparse
import asyncio
import os
import random
import statistics
import sys
import time
import uuid
from collections import defaultdict
from dataclasses import dataclass, field
from datetime import datetime, timedelta, timezone

import httpx

PERAN_PORSI = {"teknisi": 0.50, "admin": 0.15, "super_admin": 0.10, "pelanggan": 0.25}
BATAS_ERROR = 0.10
BATAS_P95 = 15.0
JENDELA_ABORT = 60.0


# ---------------------------------------------------------------- pencatat


@dataclass
class Catatan:
    waktu: float
    tahap: str
    titik: str
    kode: int  # 0 = galat jaringan/timeout
    durasi: float


@dataclass
class Pencatat:
    baris: list[Catatan] = field(default_factory=list)
    tahap: str = "persiapan"
    alasan_berhenti: str | None = None
    berhenti: asyncio.Event = field(default_factory=asyncio.Event)

    def catat(self, titik: str, kode: int, durasi: float) -> None:
        self.baris.append(Catatan(time.monotonic(), self.tahap, titik, kode, durasi))


def galat(kode: int) -> bool:
    return kode == 0 or kode >= 500


def persentil(nilai: list[float], p: float) -> float:
    if not nilai:
        return 0.0
    urut = sorted(nilai)
    k = (len(urut) - 1) * p
    bawah = int(k)
    atas = min(bawah + 1, len(urut) - 1)
    return urut[bawah] + (urut[atas] - urut[bawah]) * (k - bawah)


# ---------------------------------------------------------------- klien


class Klien:
    def __init__(self, url: str, pencatat: Pencatat, timeout: float):
        self.url = url.rstrip("/")
        self.p = pencatat
        self.http = httpx.AsyncClient(
            base_url=self.url,
            timeout=timeout,
            limits=httpx.Limits(max_connections=200, max_keepalive_connections=100),
            headers={"Accept": "application/json", "User-Agent": "sidik-uji-beban/1.0"},
        )

    async def panggil(self, titik: str, metode: str, jalur: str, token: str | None = None, **kw) -> httpx.Response | None:
        kepala = kw.pop("headers", {})
        if token:
            kepala["Authorization"] = f"Bearer {token}"
        mulai = time.monotonic()
        try:
            r = await self.http.request(metode, jalur, headers=kepala, **kw)
            self.p.catat(titik, r.status_code, time.monotonic() - mulai)
            return r
        except (httpx.TimeoutException, httpx.TransportError):
            self.p.catat(titik, 0, time.monotonic() - mulai)
            return None

    async def tutup(self) -> None:
        await self.http.aclose()


def token_simulasi() -> str:
    t = os.environ.get("SIMULASI_TOKEN", "")
    if not t:
        sys.exit("SIMULASI_TOKEN kosong. Setel env-nya (nilai sama dengan di Render) lalu ulangi.")
    return t


def pintu(url: str, metode: str, jalur: str, **kw) -> dict:
    r = httpx.request(metode, url.rstrip("/") + jalur, headers={"X-Simulasi-Token": token_simulasi(), "Accept": "application/json"}, timeout=120, **kw)
    if r.status_code == 404:
        sys.exit("404: pintu simulasi mati (SIMULASI_TOKEN di server kosong/beda) atau URL salah.")
    if r.status_code >= 400:
        sys.exit(f"{r.status_code}: {r.text[:500]}")
    return r.json()["data"]


# ---------------------------------------------------------------- siapkan / bersihkan


def siapkan(url: str, jumlah: dict, atur_ulang_sandi: bool) -> str | None:
    data = pintu(url, "POST", "/api/simulasi/siapkan", json={"tahap": "akun", "atur_ulang_sandi": atur_ulang_sandi, **jumlah})
    sandi = data.get("sandi")
    print(f"[akun] baru={data['akun_baru']} aktif={data['akun']}")
    while True:
        d = pintu(url, "POST", "/api/simulasi/siapkan", json={"tahap": "alat", **jumlah})
        print(f"[alat] {d['alat']}/{d['target']}")
        if d["selesai"]:
            break
    while True:
        d = pintu(url, "POST", "/api/simulasi/siapkan", json={"tahap": "sesi", **jumlah})
        print(f"[sesi] {d['sesi']}/{d['target']} (+{d['sesi_baru']}, disetujui +{d['disetujui_baru']})")
        if d["gagal"]:
            print(f"  gagal: {d['gagal']}")
        if d["selesai"]:
            break
    return sandi


def bersihkan(url: str, ya: bool) -> None:
    d = pintu(url, "POST", "/api/simulasi/bersihkan?kosongan=1")
    print(f"[kosongan] organisasi={d['organisasi']} total baris={d['total']} akun dimatikan={d.get('akun_dimatikan')}")
    for t, n in d["baris"].items():
        if n:
            print(f"  {t}: {n}")
    if not ya:
        print("Belum ada yang dihapus. Ulangi dengan --ya untuk menghapus.")
        return
    h = pintu(url, "POST", "/api/simulasi/bersihkan")
    print(f"[bersihkan] dihapus={h['total']} berkas={h.get('berkas_dihapus')} akun dimatikan={h.get('akun_dimatikan')}")


# ---------------------------------------------------------------- skenario


@dataclass
class Bersama:
    sandi: str
    alat_generik: list[int] = field(default_factory=list)
    standar: int | None = None
    jumlah: dict = field(default_factory=dict)
    sedang_disetujui: set[int] = field(default_factory=set)
    nomor: int = 0
    run_id: str = field(default_factory=lambda: datetime.now().strftime("%m%d%H%M"))


def pikir(lo: float, hi: float, skala: float) -> float:
    return random.uniform(lo, hi) * skala


async def masuk_lab(k: Klien, email: str, sandi: str) -> str | None:
    r = await k.panggil("POST /login", "POST", "/api/login", json={"identifier": email, "password": sandi})
    if r is None or r.status_code != 200:
        return None
    return r.json()["data"]["token"]


async def masuk_pelanggan(k: Klien, email: str, sandi: str) -> str | None:
    r = await k.panggil("POST /pelanggan/auth/masuk", "POST", "/api/pelanggan/v1/auth/masuk", json={"email": email, "sandi": sandi})
    if r is None or r.status_code != 200:
        return None
    d = r.json()
    return (d.get("data") or {}).get("token") or d.get("token")


def muatan_sesi(b: Bersama) -> dict:
    titik = []
    for nominal in (10.0, 100.0, 250.0):
        n = random.randint(3, 5)
        titik.append({"titik_ukur": nominal, "satuan": "mm", "pembacaan": [round(nominal + random.randint(-3, 4) * 0.01, 2) for _ in range(n)]})
    return {
        "equipment_id": random.choice(b.alat_generik),
        "standard_id": b.standar,
        "input_method": "manual",
        "client_request_id": str(uuid.uuid4()),
        "status": "menunggu_approval",
        # Kemarin: server menolak tanggal kalibrasi di masa depan, dan jam klien bisa lebih cepat.
        "tanggal_kalibrasi": (datetime.now(timezone.utc) - timedelta(days=1)).strftime("%Y-%m-%d"),
        "suhu_ruang": round(random.uniform(22.5, 24.5), 1),
        "kelembaban": round(random.uniform(45, 65), 1),
        "measurements": titik,
    }


async def kenali_referensi(k: Klien, token: str, b: Bersama) -> None:
    r = await k.panggil("GET /equipments?search", "GET", "/api/equipments", token, params={"search": "SIM-Mistar", "per_page": 100})
    if r is not None and r.status_code == 200:
        b.alat_generik = [a["id"] for a in r.json().get("data", []) if str(a.get("nama_alat", "")).startswith("SIM-Mistar")]
    r = await k.panggil("GET /standards", "GET", "/api/standards", token, params={"per_page": 100})
    if r is not None and r.status_code == 200:
        for s in r.json().get("data", []):
            if s.get("serial_number") == "SIM-STD-001":
                b.standar = s["id"]


async def vu_teknisi(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    token = await masuk_lab(k, f"teknisi{nomor:03d}@simulasi.invalid", b.sandi)
    if not token:
        return
    while not berhenti.is_set():
        await k.panggil("GET /equipments", "GET", "/api/equipments", token, params={"page": random.randint(1, 20)})
        await asyncio.sleep(pikir(2, 6, skala))
        await k.panggil("GET /calibrations", "GET", "/api/calibrations", token)
        await asyncio.sleep(pikir(10, 30, skala))  # mengisi lembar kerja
        if b.alat_generik and b.standar:
            await k.panggil("POST /calibrations", "POST", "/api/calibrations", token, json=muatan_sesi(b))
        await asyncio.sleep(pikir(5, 15, skala))


async def vu_admin(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    token = await masuk_lab(k, f"admin{nomor:03d}@simulasi.invalid", b.sandi)
    if not token:
        return
    while not berhenti.is_set():
        await k.panggil("GET /dashboard", "GET", "/api/dashboard", token)
        r = await k.panggil("GET /calibrations?status=menunggu", "GET", "/api/calibrations", token, params={"status": "menunggu_approval"})
        calon = [s["id"] for s in (r.json().get("data", []) if r is not None and r.status_code == 200 else []) if s["id"] not in b.sedang_disetujui]
        await asyncio.sleep(pikir(5, 15, skala))  # membaca lembar
        if calon:
            sid = random.choice(calon)
            b.sedang_disetujui.add(sid)
            b.nomor += 1
            await k.panggil("GET /calibrations/{id}/validasi", "GET", f"/api/calibrations/{sid}/validasi", token)
            await k.panggil("PATCH /calibrations/{id}/admin", "PATCH", f"/api/calibrations/{sid}/admin", token, json={"nomor_order": f"SIM-BEBAN-{b.run_id}-{b.nomor}"})
            # Persetujuan = antre job sertifikat (dompdf) — jalur berat.
            await k.panggil("POST /calibrations/{id}/approve", "POST", f"/api/calibrations/{sid}/approve", token, json={"nomor_sertifikat": f"SIM/BEBAN/{b.run_id}/{b.nomor:05d}"})
        await asyncio.sleep(pikir(10, 30, skala))


async def vu_super_admin(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    token = await masuk_lab(k, f"sa{nomor:03d}@simulasi.invalid", b.sandi)
    if not token:
        return
    while not berhenti.is_set():
        for titik, jalur in (("GET /dashboard", "/api/dashboard"), ("GET /dashboard/tren", "/api/dashboard/tren"),
                             ("GET /calibrations", "/api/calibrations"), ("GET /certificates", "/api/certificates"),
                             ("GET /equipments", "/api/equipments")):
            await k.panggil(titik, "GET", jalur, token)
            await asyncio.sleep(pikir(3, 10, skala))
            if berhenti.is_set():
                return


async def vu_pelanggan(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    pt = nomor
    token = await masuk_pelanggan(k, f"pelanggan{pt:03d}-1@simulasi.invalid", b.sandi)
    if not token:
        return
    v = "/api/pelanggan/v1"
    while not berhenti.is_set():
        await k.panggil("GET /pelanggan/beranda", "GET", f"{v}/beranda", token)
        await asyncio.sleep(pikir(3, 8, skala))
        await k.panggil("GET /pelanggan/alat", "GET", f"{v}/alat", token)
        await asyncio.sleep(pikir(3, 8, skala))
        r = await k.panggil("GET /pelanggan/sertifikat", "GET", f"{v}/sertifikat", token)
        daftar = r.json().get("data", []) if r is not None and r.status_code == 200 else []
        if daftar:
            sid = random.choice(daftar)["id"]
            await k.panggil("GET /pelanggan/sertifikat/{id}/unduh", "GET", f"{v}/sertifikat/{sid}/unduh", token)
        await asyncio.sleep(pikir(15, 40, skala))


async def vu_pindai(k: Klien, b: Bersama, per_menit: float, berhenti: asyncio.Event) -> None:
    """Opsional, sangat jarang. Server menahan panggilan Gemini untuk akun simulasi (503 buatan)."""
    token = await masuk_lab(k, "teknisi001@simulasi.invalid", b.sandi)
    if not token or per_menit <= 0:
        return
    # PNG 1x1 putih
    png = bytes.fromhex("89504e470d0a1a0a0000000d4948445200000001000000010806000000"
                        "1f15c4890000000d49444154789c63f8ffff3f0005fe02fea7d6a4f30000000049454e44ae426082")
    while not berhenti.is_set():
        await asyncio.sleep(60 / per_menit)
        await k.panggil("POST /v1/pindai-lembar", "POST", "/api/v1/pindai-lembar", token, files={"foto": ("x.png", png, "image/png")})


PELAKU = {"teknisi": vu_teknisi, "admin": vu_admin, "super_admin": vu_super_admin, "pelanggan": vu_pelanggan}
BAWAAN_JUMLAH = {"super_admin": 2, "admin": 5, "teknisi": 30, "pelanggan": 40}


# ---------------------------------------------------------------- penjaga & ledakan


async def penjaga(p: Pencatat, berhenti: asyncio.Event) -> None:
    """Berhenti otomatis: error >10% ATAU p95 >15 s, terus-menerus selama 1 menit."""
    sejak: float | None = None
    while not berhenti.is_set():
        await asyncio.sleep(5)
        kini = time.monotonic()
        jendela = [c for c in p.baris if c.waktu >= kini - 30]
        if len(jendela) < 10:
            sejak = None
            continue
        rasio = sum(galat(c.kode) for c in jendela) / len(jendela)
        p95 = persentil([c.durasi for c in jendela], 0.95)
        if rasio > BATAS_ERROR or p95 > BATAS_P95:
            sejak = sejak or kini
            if kini - sejak >= JENDELA_ABORT:
                p.alasan_berhenti = f"tahap {p.tahap}: error {rasio:.0%}, p95 {p95:.1f}s selama >=60 s"
                print(f"!! BERHENTI OTOMATIS — {p.alasan_berhenti}")
                berhenti.set()
                p.berhenti.set()
        else:
            sejak = None


async def ledakan(k: Klien, b: Bersama, jumlah: int) -> None:
    """Banyak teknisi menekan Kirim di detik yang sama."""
    token = []
    for i in range(jumlah):
        t = await masuk_lab(k, f"teknisi{i % b.jumlah['teknisi'] + 1:03d}@simulasi.invalid", b.sandi)
        if t:
            token.append(t)
    gerbang = asyncio.Event()

    async def kirim(t: str) -> None:
        await gerbang.wait()
        await k.panggil("POST /calibrations (ledakan)", "POST", "/api/calibrations", t, json=muatan_sesi(b))

    tugas = [asyncio.create_task(kirim(t)) for t in token]
    await asyncio.sleep(0.5)
    gerbang.set()
    await asyncio.gather(*tugas)


# ---------------------------------------------------------------- jalannya uji


async def uji(args, sandi: str, jumlah: dict) -> Pencatat:
    p = Pencatat()
    k = Klien(args.url, p, args.timeout)
    b = Bersama(sandi=sandi, jumlah={**BAWAAN_JUMLAH, **{kk: v for kk, v in jumlah.items() if kk in BAWAAN_JUMLAH}})
    berhenti = asyncio.Event()

    tok = await masuk_lab(k, "admin001@simulasi.invalid", sandi)
    if not tok:
        sys.exit("Gagal masuk sebagai admin001@simulasi.invalid — data simulasi belum disiapkan atau sandi salah.")
    await kenali_referensi(k, tok, b)
    if not b.alat_generik or not b.standar:
        sys.exit("Alat generik SIM-Mistar / standar SIM-STD-001 tidak ditemukan. Jalankan `siapkan` dulu.")

    jaga = asyncio.create_task(penjaga(p, berhenti))
    tugas: list[asyncio.Task] = []
    hitung = defaultdict(int)
    if args.pindai_per_menit > 0:
        tugas.append(asyncio.create_task(vu_pindai(k, b, args.pindai_per_menit, berhenti)))

    tahap = [int(x) for x in args.tahap.split(",")]
    for vu in tahap:
        if berhenti.is_set():
            break
        p.tahap = f"{vu} VU"
        print(f"== tahap {p.tahap} ({args.durasi}s)")
        while sum(hitung.values()) < vu:
            kurang = {peran: PERAN_PORSI[peran] * vu - hitung[peran] for peran in PERAN_PORSI}
            peran = max(kurang, key=kurang.get)
            hitung[peran] += 1
            fungsi = PELAKU[peran]
            nomor = (hitung[peran] - 1) % b.jumlah[peran] + 1
            tugas.append(asyncio.create_task(fungsi(k, b, nomor, args.skala_pikir, berhenti)))
            await asyncio.sleep(random.uniform(0.05, 0.4))  # naik bertahap, bukan serentak
        try:
            await asyncio.wait_for(berhenti.wait(), timeout=args.durasi)
        except asyncio.TimeoutError:
            pass

    if not berhenti.is_set() and args.ledakan > 0:
        p.tahap = f"ledakan {args.ledakan}"
        print(f"== ledakan: {args.ledakan} teknisi mengirim di detik yang sama")
        await ledakan(k, b, args.ledakan)

    berhenti.set()
    jaga.cancel()
    await asyncio.gather(*tugas, return_exceptions=True)
    await k.tutup()
    return p


# ---------------------------------------------------------------- laporan


def laporan(p: Pencatat, args) -> str:
    baris = p.baris
    keluar = [f"# Laporan uji beban SIDIK — {datetime.now():%Y-%m-%d %H:%M}", "",
              f"- Sasaran: `{args.url}`", f"- Tahap VU: {args.tahap}, {args.durasi} s per tahap, skala jeda {args.skala_pikir}",
              f"- Total permintaan: {len(baris)}",
              f"- Berhenti otomatis: {p.alasan_berhenti or 'tidak'}", "",
              "## Per tahap", "", "| Tahap | Permintaan | Throughput (req/s) | Error (5xx/timeout) | 429 | p50 (s) | p95 (s) | p99 (s) |",
              "|---|---:|---:|---:|---:|---:|---:|---:|"]
    per_tahap: dict[str, list[Catatan]] = defaultdict(list)
    for c in baris:
        per_tahap[c.tahap].append(c)
    acuan_p95 = None
    mulai_turun = None
    for nama, cs in per_tahap.items():
        lama = max(c.waktu for c in cs) - min(c.waktu for c in cs) or 1
        d = [c.durasi for c in cs]
        err = sum(galat(c.kode) for c in cs) / len(cs)
        p95 = persentil(d, 0.95)
        keluar.append(f"| {nama} | {len(cs)} | {len(cs) / lama:.2f} | {err:.1%} | {sum(c.kode == 429 for c in cs)} | "
                      f"{persentil(d, .5):.2f} | {p95:.2f} | {persentil(d, .99):.2f} |")
        if not nama.startswith("ledakan"):
            acuan_p95 = acuan_p95 or p95
            if mulai_turun is None and (err > 0.01 or (acuan_p95 and p95 > 2 * acuan_p95 and p95 > 1.0)):
                mulai_turun = nama
    keluar += ["", f"**Degradasi mulai:** {mulai_turun or 'tidak terlihat pada tahap yang diuji'} "
               "(kriteria: error >1% atau p95 >2x tahap pertama dan >1 s).", "",
               "## Per titik", "", "| Titik | n | p50 (s) | p95 (s) | p99 (s) | Kode |", "|---|---:|---:|---:|---:|---|"]
    per_titik: dict[str, list[Catatan]] = defaultdict(list)
    for c in baris:
        per_titik[c.titik].append(c)
    for nama in sorted(per_titik):
        cs = per_titik[nama]
        d = [c.durasi for c in cs]
        kode = defaultdict(int)
        for c in cs:
            kode["timeout/jaringan" if c.kode == 0 else str(c.kode)] += 1
        keluar.append(f"| `{nama}` | {len(cs)} | {persentil(d, .5):.2f} | {persentil(d, .95):.2f} | {persentil(d, .99):.2f} | "
                      + ", ".join(f"{k}x{v}" for k, v in sorted(kode.items())) + " |")
    if baris:
        keluar += ["", f"Rata-rata latensi keseluruhan: {statistics.mean(c.durasi for c in baris):.2f} s."]
    return "\n".join(keluar) + "\n"


# ---------------------------------------------------------------- main


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--url", required=True)
    ap.add_argument("perintah", choices=["status", "siapkan", "uji", "bersihkan"])
    ap.add_argument("--tahap", default="5,15,30,50", help="jumlah VU per tahap")
    ap.add_argument("--durasi", type=float, default=180, help="detik per tahap")
    ap.add_argument("--skala-pikir", type=float, default=1.0, help="pengali jeda berpikir (uji lokal: 0.1)")
    ap.add_argument("--ledakan", type=int, default=20, help="teknisi yang mengirim serentak di akhir (0 = tidak)")
    ap.add_argument("--pindai-per-menit", type=float, default=0, help="laju pindai lembar (bawaan 0 = tidak)")
    ap.add_argument("--timeout", type=float, default=60)
    ap.add_argument("--laporan", default=None, help="berkas markdown keluaran")
    ap.add_argument("--ya", action="store_true", help="bersihkan sungguhan (tanpa ini hanya kosongan)")
    for kunci in ("super_admin", "admin", "teknisi", "pelanggan", "alat", "sesi"):
        ap.add_argument(f"--{kunci.replace('_', '-')}", type=int, default=None)
    args = ap.parse_args()
    jumlah = {k: getattr(args, k) for k in ("super_admin", "admin", "teknisi", "pelanggan", "alat", "sesi") if getattr(args, k) is not None}

    if args.perintah == "status":
        print(pintu(args.url, "GET", "/api/simulasi/status"))
    elif args.perintah == "siapkan":
        sandi = siapkan(args.url, jumlah, atur_ulang_sandi=False)
        print("Sandi akun simulasi dibuat (tidak ditampilkan; `uji` meminta sandi baru sendiri)." if sandi else "Akun sudah ada.")
    elif args.perintah == "bersihkan":
        bersihkan(args.url, args.ya)
    else:
        sandi = siapkan(args.url, jumlah, atur_ulang_sandi=True)
        if not sandi:
            sys.exit("Server tidak mengembalikan sandi baru.")
        p = asyncio.run(uji(args, sandi, jumlah))
        teks = laporan(p, args)
        berkas = args.laporan or f"laporan-uji-beban-{datetime.now():%Y%m%d-%H%M}.md"
        with open(berkas, "w", encoding="utf-8") as f:
            f.write(teks)
        print(teks)
        print(f"Laporan: {os.path.abspath(berkas)}")
        if p.alasan_berhenti:
            sys.exit(2)


if __name__ == "__main__":
    main()
