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
supaya tidak tersimpan di riwayat shell). Token yang sama dikirim di SETIAP
permintaan (`X-Simulasi-Token`): server melewatkan limiter per-IP hanya untuk
akun SIMULASI yang membawa token sah (`ThrottleSimulasi`). Limiter masuk/OTP tetap
aktif; 429-nya dilaporkan terpisah. Sandi akun simulasi diminta baru di setiap
`uji` (atur_ulang_sandi) dan hanya disimpan di memori proses ini.

Pindai lembar (Gemini/Vision) TIDAK pernah dipanggil.

Perintah:
  python uji_beban.py --url URL siapkan      # tanam data (bertahap, idempoten)
  python uji_beban.py --url URL uji          # siapkan(akun, sandi baru) + uji beban + laporan
  python uji_beban.py --url URL bersihkan    # hitung dulu (kosongan); hapus hanya dengan --ya
  python uji_beban.py --url URL status

Bawaan `uji`: tahap 10,25,50,100,200 VU x 120 s, lalu ledakan 50 teknisi serentak.
Batasi dengan --maks-vu (tahap di atasnya dipotong ke batas itu).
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

PERAN_PORSI = {"teknisi": 0.45, "pelanggan": 0.30, "admin": 0.15, "super_admin": 0.05, "publik": 0.05}
BATAS_ERROR = 0.10
BATAS_P95 = 15.0
JENDELA_ABORT = 60.0
SAMPEL_HEALTH_DETIK = 15
# Minimum akun yang diminta pemilik (6 Des 2026).
JUMLAH_MINIMUM = {"super_admin": 2, "admin": 5, "teknisi": 50, "pelanggan": 40, "alat": 300}
TIDAK_DIUKUR = "persiapan"


# ---------------------------------------------------------------- pencatat


@dataclass
class Catatan:
    waktu: float
    tahap: str
    titik: str
    kode: int  # 0 = galat jaringan/timeout
    durasi: float


@dataclass
class SampelHealth:
    waktu: float
    tahap: str
    kode: int
    durasi: float
    antrean_menunggu: int | None
    antrean_tertua: int | None
    sertifikat_tertunda: object


@dataclass
class Pencatat:
    baris: list[Catatan] = field(default_factory=list)
    health: list[SampelHealth] = field(default_factory=list)
    tahap: str = TIDAK_DIUKUR
    urutan_tahap: list[str] = field(default_factory=list)
    alasan_berhenti: str | None = None
    asal_429: dict[str, int] = field(default_factory=dict)

    def catat_429(self, titik: str, r: httpx.Response) -> None:
        """Bedakan 429 dari pintu depan (Cloudflare) dan dari Laravel. Hanya bentuk, tanpa isi rahasia."""
        teks = (r.text or "")[:400]
        if "Just a moment" in teks or "cf-mitigated" in r.headers:
            asal = "cloudflare-tantangan"
        elif "cf-ray" in r.headers and "message" not in teks:
            asal = "cloudflare-lain"
        elif "Too Many Attempts" in teks or "Terlalu banyak" in teks or "retry-after" in r.headers:
            asal = "laravel" + (" (x-ratelimit)" if "x-ratelimit-limit" in r.headers else "")
        else:
            asal = "tak-dikenal"
        kunci = f"{asal} :: {titik.split(' ')[0]}"
        self.asal_429[kunci] = self.asal_429.get(kunci, 0) + 1

    def catat(self, titik: str, kode: int, durasi: float) -> None:
        self.baris.append(Catatan(time.monotonic(), self.tahap, titik, kode, durasi))

    def mulai_tahap(self, nama: str) -> None:
        self.tahap = nama
        self.urutan_tahap.append(nama)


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


def token_simulasi() -> str:
    t = os.environ.get("SIMULASI_TOKEN", "")
    if not t:
        sys.exit("SIMULASI_TOKEN kosong. Setel env-nya (nilai sama dengan di Render) lalu ulangi.")
    return t


class Klien:
    def __init__(self, url: str, pencatat: Pencatat, timeout: float):
        self.url = url.rstrip("/")
        self.p = pencatat
        self.http = httpx.AsyncClient(
            base_url=self.url,
            timeout=timeout,
            limits=httpx.Limits(max_connections=400, max_keepalive_connections=200),
            headers={"Accept": "application/json", "User-Agent": "sidik-uji-beban/2.0",
                     "X-Simulasi-Token": token_simulasi()},
        )

    async def panggil(self, titik: str, metode: str, jalur: str, token: str | None = None, **kw) -> httpx.Response | None:
        kepala = kw.pop("headers", {})
        if token:
            kepala["Authorization"] = f"Bearer {token}"
        mulai = time.monotonic()
        try:
            r = await self.http.request(metode, jalur, headers=kepala, **kw)
            self.p.catat(titik, r.status_code, time.monotonic() - mulai)
            if r.status_code == 429:
                self.p.catat_429(titik, r)
            return r
        except (httpx.TimeoutException, httpx.TransportError):
            self.p.catat(titik, 0, time.monotonic() - mulai)
            return None

    async def tutup(self) -> None:
        await self.http.aclose()


def data(r: httpx.Response | None) -> list | dict:
    if r is None or r.status_code != 200:
        return []
    try:
        isi = r.json()
    except ValueError:
        return []
    return isi.get("data", []) if isinstance(isi, dict) else isi


def pintu(url: str, metode: str, jalur: str, **kw) -> dict:
    r = httpx.request(metode, url.rstrip("/") + jalur, headers={"X-Simulasi-Token": token_simulasi(), "Accept": "application/json"}, timeout=120, **kw)
    if r.status_code == 404:
        sys.exit("404: pintu simulasi mati (SIMULASI_TOKEN di server kosong/pendek/beda) atau URL salah.")
    if r.status_code >= 400:
        sys.exit(f"{r.status_code}: {r.text[:500]}")
    return r.json()["data"]


# ---------------------------------------------------------------- siapkan / bersihkan


def siapkan(url: str, jumlah: dict, atur_ulang_sandi: bool) -> str | None:
    # Tahap akun bertahap: server berhenti di anggaran waktunya dan mengembalikan selesai=false.
    # Sandi hanya dikirim pada panggilan yang menyetelnya; simpan yang terakhir non-null.
    sandi = None
    pertama = True
    while True:
        data_ = pintu(url, "POST", "/api/simulasi/siapkan", json={"tahap": "akun", "atur_ulang_sandi": atur_ulang_sandi and pertama, **jumlah})
        sandi = data_.get("sandi") or sandi  # sandi terbaru yang disetel; panggilan lanjutan mengirim null
        pertama = False
        print(f"[akun] baru={data_['akun_baru']} aktif={data_['akun']}")
        if data_.get("selesai", True):
            break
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
    print(f"[kosongan] organisasi={d['organisasi']} total baris={d['total']} akun dimatikan={d.get('akun_dimatikan')}"
          f" job sertifikat berjalan={d.get('job_sertifikat_berjalan')}")
    for t, n in d["baris"].items():
        if n:
            print(f"  {t}: {n}")
    if not ya:
        print("Belum ada yang dihapus. Ulangi dengan --ya untuk menghapus.")
        return
    h = pintu(url, "POST", "/api/simulasi/bersihkan")
    print(f"[bersihkan] dihapus={h['total']} berkas={h.get('berkas_dihapus')} akun dimatikan={h.get('akun_dimatikan')}")


# ---------------------------------------------------------------- bersama: akun, token, referensi


@dataclass
class Bersama:
    sandi: str
    jumlah: dict
    alat_generik: list[int] = field(default_factory=list)
    alat_semua: list[int] = field(default_factory=list)
    serial: list[str] = field(default_factory=list)
    standar: int | None = None
    qr_token: list[str] = field(default_factory=list)
    sedang_disetujui: set[int] = field(default_factory=set)
    nomor: int = 0
    run_id: str = field(default_factory=lambda: datetime.now().strftime("%m%d%H%M"))
    token: dict[str, str] = field(default_factory=dict)
    kunci: dict[str, asyncio.Lock] = field(default_factory=lambda: defaultdict(asyncio.Lock))


def pikir(lo: float, hi: float, skala: float) -> float:
    return random.uniform(lo, hi) * skala


async def masuk(k: Klien, b: Bersama, email: str, pelanggan: bool = False) -> str | None:
    """Satu token per akun, dipakai bersama semua VU akun itu (aplikasi juga login sekali).

    Limiter masuk tetap aktif di server; 429 dicatat lalu dicoba lagi dengan jeda.
    """
    async with b.kunci[email]:
        if email in b.token:
            return b.token[email]
        for coba in range(6):
            if pelanggan:
                r = await k.panggil("POST /pelanggan/auth/masuk", "POST", "/api/pelanggan/v1/auth/masuk", json={"email": email, "sandi": b.sandi})
            else:
                r = await k.panggil("POST /login", "POST", "/api/login", json={"identifier": email, "password": b.sandi})
            if r is not None and r.status_code == 200:
                isi = r.json()
                t = (isi.get("data") or {}).get("token") or isi.get("token")
                if t:
                    b.token[email] = t
                    return t
            if r is not None and r.status_code == 429:
                tunggu = float(r.headers.get("Retry-After", 10) or 10)
                await asyncio.sleep(min(tunggu, 60) + random.uniform(0, 3))
                continue
            await asyncio.sleep(2 * (coba + 1))
        return None


def email_lab(peran: str, nomor: int) -> str:
    awalan = {"teknisi": "teknisi", "admin": "admin", "super_admin": "sa"}[peran]
    return f"{awalan}{nomor:03d}@simulasi.invalid"


def muatan_sesi(b: Bersama, status: str) -> dict:
    titik = []
    for nominal in (10.0, 100.0, 250.0):
        n = random.randint(3, 5)
        titik.append({"titik_ukur": nominal, "satuan": "mm", "pembacaan": [round(nominal + random.randint(-3, 4) * 0.01, 2) for _ in range(n)]})
    return {
        "equipment_id": random.choice(b.alat_generik),
        "standard_id": b.standar,
        "input_method": "manual",
        "client_request_id": str(uuid.uuid4()),
        "status": status,
        # Kemarin: server menolak tanggal kalibrasi di masa depan, dan jam klien bisa lebih cepat.
        "tanggal_kalibrasi": (datetime.now(timezone.utc) - timedelta(days=1)).strftime("%Y-%m-%d"),
        "suhu_ruang": round(random.uniform(22.5, 24.5), 1),
        "kelembaban": round(random.uniform(45, 65), 1),
        "measurements": titik,
    }


async def kenali_referensi(k: Klien, token: str, b: Bersama) -> None:
    r = await k.panggil("GET /equipments?search", "GET", "/api/equipments", token, params={"search": "SIM-", "per_page": 100})
    for a in data(r):
        b.alat_semua.append(a["id"])
        if a.get("serial_number"):
            b.serial.append(a["serial_number"])
        if str(a.get("nama_alat", "")).startswith("SIM-Mistar"):
            b.alat_generik.append(a["id"])
    r = await k.panggil("GET /equipments?search", "GET", "/api/equipments", token, params={"search": "SIM-Mistar", "per_page": 100})
    b.alat_generik = sorted(set(b.alat_generik) | {a["id"] for a in data(r) if str(a.get("nama_alat", "")).startswith("SIM-Mistar")})
    r = await k.panggil("GET /standards", "GET", "/api/standards", token, params={"per_page": 100})
    for s in data(r):
        if s.get("serial_number") == "SIM-STD-001":
            b.standar = s["id"]
    r = await k.panggil("GET /certificates", "GET", "/api/certificates", token, params={"per_page": 100})
    b.qr_token = [c["qr_token"] for c in data(r) if c.get("qr_token")]


# ---------------------------------------------------------------- skenario per peran


async def vu_teknisi(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    token = await masuk(k, b, email_lab("teknisi", nomor))
    if not token:
        return
    while not berhenti.is_set():
        await k.panggil("GET /equipments", "GET", "/api/equipments", token, params={"page": random.randint(1, 15)})
        await asyncio.sleep(pikir(2, 5, skala))
        if b.alat_semua:
            await k.panggil("GET /equipments/{id}", "GET", f"/api/equipments/{random.choice(b.alat_semua)}", token)
        # Membuka lembar kerja (bentuk baku form) untuk alat berprofil; alat generik
        # SIM-Mistar memang tidak punya lembar khusus (server menjawab 422).
        berprofil = [e for e in b.alat_semua if e not in b.alat_generik]
        await k.panggil("GET /calibrations/lembar-kerja", "GET", "/api/calibrations/lembar-kerja", token,
                        params={"equipment_id": random.choice(berprofil)} if berprofil else None)
        await asyncio.sleep(pikir(10, 30, skala))  # mengisi lembar kerja
        if b.alat_generik and b.standar:
            muatan = muatan_sesi(b, "draft")
            r = await k.panggil("POST /calibrations (draf)", "POST", "/api/calibrations", token, json=muatan)
            sid = (r.json().get("data") or {}).get("id") if r is not None and r.status_code in (200, 201) else None
            await asyncio.sleep(pikir(5, 15, skala))
            if sid:
                # Kirim pembacaan: lembar yang sama, status naik ke menunggu persetujuan.
                await k.panggil("PUT /calibrations/{id} (kirim)", "PUT", f"/api/calibrations/{sid}", token,
                                json={**muatan, "status": "menunggu_approval"})
        await k.panggil("GET /calibrations", "GET", "/api/calibrations", token)
        await k.panggil("GET /notifications/unread-count", "GET", "/api/notifications/unread-count", token)
        await asyncio.sleep(pikir(5, 15, skala))


async def vu_admin(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    token = await masuk(k, b, email_lab("admin", nomor))
    if not token:
        return
    while not berhenti.is_set():
        await k.panggil("GET /dashboard", "GET", "/api/dashboard", token)
        r = await k.panggil("GET /calibrations?status=menunggu", "GET", "/api/calibrations", token, params={"status": "menunggu_approval"})
        calon = [s["id"] for s in data(r) if s["id"] not in b.sedang_disetujui]
        await asyncio.sleep(pikir(5, 15, skala))  # membaca lembar
        if calon:
            sid = random.choice(calon)
            b.sedang_disetujui.add(sid)
            b.nomor += 1
            await k.panggil("GET /calibrations/{id}", "GET", f"/api/calibrations/{sid}", token)
            await k.panggil("GET /calibrations/{id}/validasi", "GET", f"/api/calibrations/{sid}/validasi", token)
            await k.panggil("PATCH /calibrations/{id}/admin", "PATCH", f"/api/calibrations/{sid}/admin", token, json={"nomor_order": f"SIM-BEBAN-{b.run_id}-{b.nomor}"})
            # Persetujuan: validasi + nomor + antre job. Job sertifikat simulasi diparkir
            # di antrean `simulasi` (tidak pernah dirender) supaya PDF asli tidak tertunda.
            await k.panggil("POST /calibrations/{id}/approve", "POST", f"/api/calibrations/{sid}/approve", token,
                            json={"nomor_sertifikat": f"SIM/BEBAN/{b.run_id}/{b.nomor:05d}"})
        await k.panggil("GET /akun-menunggu", "GET", "/api/akun-menunggu", token)
        await k.panggil("GET /users", "GET", "/api/users", token)
        await k.panggil("GET /notifications", "GET", "/api/notifications", token)
        await asyncio.sleep(pikir(10, 30, skala))


async def vu_super_admin(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    token = await masuk(k, b, email_lab("super_admin", nomor))
    if not token:
        return
    while not berhenti.is_set():
        for titik, jalur in (("GET /dashboard", "/api/dashboard"), ("GET /dashboard/tren", "/api/dashboard/tren"),
                             ("GET /audit-logs", "/api/audit-logs"), ("GET /calibrations", "/api/calibrations"),
                             ("GET /certificates", "/api/certificates")):
            await k.panggil(titik, "GET", jalur, token)
            await asyncio.sleep(pikir(3, 10, skala))
            if berhenti.is_set():
                return


async def vu_pelanggan(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    token = await masuk(k, b, f"pelanggan{nomor:03d}-1@simulasi.invalid", pelanggan=True)
    if not token:
        return
    v = "/api/pelanggan/v1"
    while not berhenti.is_set():
        await k.panggil("GET /pelanggan/beranda", "GET", f"{v}/beranda", token)
        await asyncio.sleep(pikir(3, 8, skala))
        r = await k.panggil("GET /pelanggan/alat", "GET", f"{v}/alat", token)
        alat = data(r)
        if alat:
            pilih = random.choice(alat)
            await k.panggil("GET /pelanggan/alat/{id}", "GET", f"{v}/alat/{pilih['id']}", token)
            kata = pilih.get("serial") or pilih.get("no_identifikasi") or "SIM-EQ"
        else:
            kata = "SIM-EQ"
        await k.panggil("GET /pelanggan/lacak?q=", "GET", f"{v}/lacak", token, params={"q": kata})
        await asyncio.sleep(pikir(3, 8, skala))
        r = await k.panggil("GET /pelanggan/sertifikat", "GET", f"{v}/sertifikat", token)
        sertifikat = data(r)
        if sertifikat:
            s = random.choice(sertifikat)
            await k.panggil("GET /pelanggan/sertifikat/{id}", "GET", f"{v}/sertifikat/{s['id']}", token)
            # Unduh hanya bila berkasnya memang ada (sertifikat SIM tidak pernah dirender).
            if s.get("pdf_tersedia") or s.get("bisa_diunduh") or s.get("status") == "terbit":
                await k.panggil("GET /pelanggan/sertifikat/{id}/unduh", "GET", f"{v}/sertifikat/{s['id']}/unduh", token)
        await k.panggil("GET /pelanggan/notifikasi", "GET", f"{v}/notifikasi", token)
        await asyncio.sleep(pikir(15, 40, skala))


async def vu_publik(k: Klien, b: Bersama, nomor: int, skala: float, berhenti: asyncio.Event) -> None:
    """Tanpa login: limiter per-IP tetap berlaku (tidak ada akun simulasi untuk dilewatkan)."""
    while not berhenti.is_set():
        await k.panggil("GET /health", "GET", "/api/health")
        await asyncio.sleep(pikir(5, 15, skala))
        if b.qr_token:
            await k.panggil("GET /verify/{qr}", "GET", f"/api/verify/{random.choice(b.qr_token)}")
        await asyncio.sleep(pikir(10, 30, skala))


PELAKU = {"teknisi": vu_teknisi, "admin": vu_admin, "super_admin": vu_super_admin, "pelanggan": vu_pelanggan, "publik": vu_publik}


# ---------------------------------------------------------------- penjaga, health, ledakan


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
                print(f"!! BERHENTI OTOMATIS: {p.alasan_berhenti}")
                berhenti.set()
        else:
            sejak = None


async def pantau_health(url: str, p: Pencatat, timeout: float, berhenti: asyncio.Event) -> None:
    """Sampel `/api/health` tiap 15 s, klien terpisah supaya tidak tercampur statistik titik."""
    async with httpx.AsyncClient(base_url=url.rstrip("/"), timeout=timeout, headers={"Accept": "application/json"}) as http:
        while not berhenti.is_set():
            mulai = time.monotonic()
            kode, antre, tertua, tertunda = 0, None, None, None
            try:
                r = await http.get("/api/health")
                kode = r.status_code
                isi = r.json()
                kes = isi.get("kesehatan") or {}
                antrean = kes.get("antrean") or {}
                antre, tertua = antrean.get("menunggu"), antrean.get("tertua_detik")
                tertunda = kes.get("sertifikat_tertunda")
            except (httpx.HTTPError, ValueError):
                pass
            p.health.append(SampelHealth(time.monotonic(), p.tahap, kode, time.monotonic() - mulai, antre, tertua, tertunda))
            try:
                await asyncio.wait_for(berhenti.wait(), timeout=SAMPEL_HEALTH_DETIK)
            except asyncio.TimeoutError:
                pass


async def ledakan(k: Klien, b: Bersama, jumlah: int) -> None:
    """Banyak teknisi menekan Kirim di detik yang sama."""
    token = []
    for i in range(jumlah):
        t = await masuk(k, b, email_lab("teknisi", i % b.jumlah["teknisi"] + 1))
        if t:
            token.append(t)
    gerbang = asyncio.Event()

    async def kirim(t: str) -> None:
        await gerbang.wait()
        await k.panggil("POST /calibrations (ledakan)", "POST", "/api/calibrations", t, json=muatan_sesi(b, "menunggu_approval"))

    tugas = [asyncio.create_task(kirim(t)) for t in token]
    await asyncio.sleep(0.5)
    gerbang.set()
    await asyncio.gather(*tugas)


# ---------------------------------------------------------------- jalannya uji


def daftar_tahap(teks: str, maks_vu: int) -> list[int]:
    hasil: list[int] = []
    for x in teks.split(","):
        vu = min(int(x), maks_vu)
        if vu > 0 and (not hasil or vu > hasil[-1]):
            hasil.append(vu)
    return hasil


async def uji(args, sandi: str, jumlah: dict) -> Pencatat:
    p = Pencatat()
    k = Klien(args.url, p, args.timeout)
    b = Bersama(sandi=sandi, jumlah={**JUMLAH_MINIMUM, **jumlah})
    berhenti = asyncio.Event()

    tok = await masuk(k, b, "admin001@simulasi.invalid")
    if not tok:
        sys.exit("Gagal masuk sebagai admin001@simulasi.invalid: data simulasi belum disiapkan atau sandi salah.")
    await kenali_referensi(k, tok, b)
    if not b.alat_generik or not b.standar:
        sys.exit("Alat generik SIM-Mistar / standar SIM-STD-001 tidak ditemukan. Jalankan `siapkan` dulu.")

    jaga = asyncio.create_task(penjaga(p, berhenti))
    sehat = asyncio.create_task(pantau_health(args.url, p, args.timeout, berhenti))
    tugas: list[asyncio.Task] = []
    hitung: dict[str, int] = defaultdict(int)

    for vu in daftar_tahap(args.tahap, args.maks_vu):
        if berhenti.is_set():
            break
        p.mulai_tahap(f"{vu} VU")
        print(f"== tahap {p.tahap} ({args.durasi:.0f}s)")
        while sum(hitung.values()) < vu:
            kurang = {peran: PERAN_PORSI[peran] * vu - hitung[peran] for peran in PERAN_PORSI}
            peran = max(kurang, key=kurang.get)
            hitung[peran] += 1
            nomor = (hitung[peran] - 1) % b.jumlah.get(peran, 1) + 1
            tugas.append(asyncio.create_task(PELAKU[peran](k, b, nomor, args.skala_pikir, berhenti)))
            await asyncio.sleep(random.uniform(0.02, 0.2))  # naik bertahap, bukan serentak
        try:
            await asyncio.wait_for(berhenti.wait(), timeout=args.durasi)
        except asyncio.TimeoutError:
            pass

    if not berhenti.is_set() and args.ledakan > 0:
        p.mulai_tahap(f"ledakan {args.ledakan}")
        print(f"== ledakan: {args.ledakan} teknisi mengirim di detik yang sama")
        await ledakan(k, b, args.ledakan)

    berhenti.set()
    jaga.cancel()
    await asyncio.gather(*tugas, sehat, return_exceptions=True)
    await k.tutup()
    return p


# ---------------------------------------------------------------- laporan


def ringkas(cs: list[Catatan]) -> dict:
    d = [c.durasi for c in cs]
    n = len(cs) or 1
    return {"n": len(cs), "p50": persentil(d, .5), "p95": persentil(d, .95), "p99": persentil(d, .99),
            "err": sum(galat(c.kode) for c in cs) / n, "r429": sum(c.kode == 429 for c in cs),
            "r4xx": sum(400 <= c.kode < 500 and c.kode != 429 for c in cs)}


def turun(acuan: dict, kini: dict) -> bool:
    """Degradasi: error >1%, ATAU p95 >2x tahap pertama dan >1 s."""
    return kini["err"] > 0.01 or (kini["p95"] > 2 * max(acuan["p95"], 0.001) and kini["p95"] > 1.0)


def dugaan_sebab(titik: str, s: dict) -> str:
    if s["r429"] and s["r429"] >= 0.2 * s["n"]:
        return "limiter (429 dominan; limiter masuk/OTP sengaja tetap aktif)"
    if "approve" in titik:
        return "tulis berat: validasi ulang dari mentah + penomoran + antre job sertifikat (PDF tidak dirender untuk SIM)"
    if "unduh" in titik:
        return "baca berkas PDF dari arsip"
    if "POST /calibrations" in titik or "PUT /calibrations" in titik:
        return "tulis berat: hitung GUM + transaksi + notifikasi admin; kunci baris nomor sesi saat serentak"
    if "audit-logs" in titik:
        return "tabel audit besar: cek indeks (organization_id, created_at) dan paginasi"
    if "dashboard" in titik:
        return "agregasi COUNT/GROUP BY per permintaan: kandidat cache singkat atau indeks status"
    if titik.startswith("GET") and "{" not in titik:
        return "daftar: kandidat N+1 (eager load) atau indeks hilang; cek query log endpoint ini"
    if titik.startswith("GET"):
        return "detail: relasi yang dimuat; cek jumlah query per permintaan"
    return "CPU/antrean permintaan (FrankenPHP 2 thread)"


def laporan(p: Pencatat, args) -> str:
    baris = [c for c in p.baris if c.tahap != TIDAK_DIUKUR]
    tahap = [t for t in p.urutan_tahap if any(c.tahap == t for c in baris)]
    keluar = [f"# Laporan uji beban SIDIK: {datetime.now():%Y-%m-%d %H:%M}", "",
              f"- Sasaran: `{args.url}`",
              f"- Tahap VU: {', '.join(tahap) or '-'} ({args.durasi:.0f} s per tahap, batas {args.maks_vu} VU, skala jeda {args.skala_pikir})",
              f"- Porsi peran: " + ", ".join(f"{k} {v:.0%}" for k, v in PERAN_PORSI.items()),
              f"- Total permintaan terukur: {len(baris)} (persiapan/login referensi tidak dihitung)",
              f"- Berhenti otomatis: {p.alasan_berhenti or 'tidak'}",
              "- Error = 5xx + timeout/jaringan. 429 dan 4xx lain dihitung terpisah, bukan error.", "",
              "## Per tahap", "",
              "| Tahap | Permintaan | Throughput (req/s) | Error | 429 | 4xx lain | p50 (s) | p95 (s) | p99 (s) |",
              "|---|---:|---:|---:|---:|---:|---:|---:|---:|"]
    per_tahap: dict[str, list[Catatan]] = defaultdict(list)
    for c in baris:
        per_tahap[c.tahap].append(c)
    acuan = None
    mulai_turun = None
    for nama in tahap:
        cs = per_tahap[nama]
        s = ringkas(cs)
        lama = (max(c.waktu for c in cs) - min(c.waktu for c in cs)) or 1
        keluar.append(f"| {nama} | {s['n']} | {s['n'] / lama:.2f} | {s['err']:.1%} | {s['r429']} | {s['r4xx']} | "
                      f"{s['p50']:.2f} | {s['p95']:.2f} | {s['p99']:.2f} |")
        if not nama.startswith("ledakan"):
            acuan = acuan or s
            if mulai_turun is None and turun(acuan, s):
                mulai_turun = nama
    keluar += ["", f"**Degradasi keseluruhan mulai:** {mulai_turun or 'tidak terlihat pada tahap yang diuji'} "
               "(kriteria: error >1%, atau p95 >2x tahap pertama dan >1 s).", ""]

    # Per titik, keseluruhan + tahap pertama yang menurun.
    per_titik: dict[str, list[Catatan]] = defaultdict(list)
    for c in baris:
        per_titik[c.titik].append(c)
    ringkasan: dict[str, dict] = {}
    keluar += ["## Per titik", "",
               "| Titik | n | p50 (s) | p95 (s) | p99 (s) | Error | 429 | 4xx lain | Mulai turun |",
               "|---|---:|---:|---:|---:|---:|---:|---:|---|"]
    for nama in sorted(per_titik):
        cs = per_titik[nama]
        s = ringkas(cs)
        acuan_t, awal_turun = None, None
        for t in tahap:
            if t.startswith("ledakan"):
                continue
            ct = [c for c in cs if c.tahap == t]
            if len(ct) < 3:
                continue
            st = ringkas(ct)
            acuan_t = acuan_t or st
            if awal_turun is None and turun(acuan_t, st):
                awal_turun = t
        s["turun"] = awal_turun
        ringkasan[nama] = s
        keluar.append(f"| `{nama}` | {s['n']} | {s['p50']:.2f} | {s['p95']:.2f} | {s['p99']:.2f} | {s['err']:.1%} | "
                      f"{s['r429']} | {s['r4xx']} | {awal_turun or '-'} |")

    # Per titik per tahap (p95 / error / 429).
    keluar += ["", "## Per titik per tahap (p95 s / error / 429)", "",
               "| Titik | " + " | ".join(tahap) + " |", "|---|" + "---|" * len(tahap)]
    for nama in sorted(per_titik):
        sel = []
        for t in tahap:
            ct = [c for c in per_titik[nama] if c.tahap == t]
            if not ct:
                sel.append("-")
                continue
            st = ringkas(ct)
            sel.append(f"{st['p95']:.2f} / {st['err']:.0%} / {st['r429']}")
        keluar.append(f"| `{nama}` | " + " | ".join(sel) + " |")

    # Health.
    keluar += ["", f"## Sampel `/api/health` (tiap {SAMPEL_HEALTH_DETIK} s)", ""]
    if p.health:
        keluar += ["| Tahap | Sampel | Latensi p50 (s) | Latensi maks (s) | Non-200 | Antrean menunggu (maks) | Job tertua maks (s) |",
                   "|---|---:|---:|---:|---:|---:|---:|"]
        for t in ["persiapan", *tahap]:
            hs = [h for h in p.health if h.tahap == t]
            if not hs:
                continue
            antre = [h.antrean_menunggu for h in hs if h.antrean_menunggu is not None]
            tertua = [h.antrean_tertua for h in hs if h.antrean_tertua is not None]
            keluar.append(f"| {t} | {len(hs)} | {persentil([h.durasi for h in hs], .5):.2f} | {max(h.durasi for h in hs):.2f} | "
                          f"{sum(h.kode != 200 for h in hs)} | {max(antre) if antre else 'tidak tersedia'} | "
                          f"{max(tertua) if tertua else 'tidak tersedia'} |")
        keluar += ["", "Latensi DB dan memori TIDAK diekspos `/api/health`; latensi di atas adalah waktu "
                   "pulang-pergi health (termasuk satu query DB), bukan latensi DB murni."]
    else:
        keluar.append("Tidak ada sampel.")

    # Celah / bottleneck.
    keluar += ["", "## Celah/bottleneck", "",
               "Urutan: titik dengan p95 tertinggi; 429 dan error ikut menaikkan peringkat. "
               "Kolom sebab adalah DUGAAN dari pola endpoint, bukan hasil profiling; buktikan dengan query log / APM.", "",
               "| # | Titik | p95 (s) | Error | 429 | Mulai turun | Dugaan sebab |", "|---:|---|---:|---:|---:|---|---|"]
    skor = sorted(ringkasan.items(), key=lambda kv: kv[1]["p95"] * (1 + kv[1]["err"] * 10) + kv[1]["r429"] * 0.01, reverse=True)
    for i, (nama, s) in enumerate(skor[:10], 1):
        keluar.append(f"| {i} | `{nama}` | {s['p95']:.2f} | {s['err']:.1%} | {s['r429']} | {s['turun'] or '-'} | {dugaan_sebab(nama, s)} |")
    if p.asal_429:
        keluar += ["", "## Asal 429", "", "| Asal :: rute | Jumlah |", "|---|---:|"]
        keluar += [f"| {k} | {v} |" for k, v in sorted(p.asal_429.items(), key=lambda kv: -kv[1])]
    if baris:
        keluar += ["", f"Rata-rata latensi keseluruhan: {statistics.mean(c.durasi for c in baris):.2f} s."]
    return "\n".join(keluar) + "\n"


# ---------------------------------------------------------------- main


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--url", required=True)
    ap.add_argument("perintah", choices=["status", "siapkan", "uji", "bersihkan", "sandi-baru"])
    ap.add_argument("--tahap", default="10,25,50,100,200", help="jumlah VU per tahap")
    ap.add_argument("--maks-vu", type=int, default=200, help="batas VU; tahap di atasnya dipotong ke batas ini")
    ap.add_argument("--durasi", type=float, default=120, help="detik per tahap")
    ap.add_argument("--skala-pikir", type=float, default=1.0, help="pengali jeda berpikir (uji lokal: 0.1)")
    ap.add_argument("--ledakan", type=int, default=50, help="teknisi yang mengirim serentak di akhir (0 = tidak)")
    ap.add_argument("--timeout", type=float, default=60)
    ap.add_argument("--laporan", default=None, help="berkas markdown keluaran")
    ap.add_argument("--ya", action="store_true", help="bersihkan sungguhan (tanpa ini hanya kosongan)")
    ap.add_argument("--sandi-ke", default=None, help="sandi-baru: tulis sandi baru ke berkas ini (tidak dicetak)")
    ap.add_argument("--sandi-berkas", default=None, help="uji: baca sandi dari berkas ini dan JANGAN atur ulang (uji tersebar dari banyak runner)")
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
    elif args.perintah == "sandi-baru":
        if not args.sandi_ke:
            sys.exit("sandi-baru butuh --sandi-ke BERKAS.")
        sandi = siapkan(args.url, jumlah, atur_ulang_sandi=True)
        if not sandi:
            sys.exit("Server tidak mengembalikan sandi baru.")
        with open(args.sandi_ke, "w", encoding="utf-8") as f:
            f.write(sandi)
        print("Sandi baru ditulis ke berkas (tidak ditampilkan).")
    else:
        if args.sandi_berkas:
            # Uji tersebar: banyak runner memakai SATU sandi yang diatur sekali oleh job `siap`.
            with open(args.sandi_berkas, encoding="utf-8") as f:
                sandi = f.read().strip()
            if not sandi:
                sys.exit("Berkas sandi kosong.")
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
