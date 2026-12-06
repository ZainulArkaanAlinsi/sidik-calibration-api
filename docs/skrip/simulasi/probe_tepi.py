"""Probe pintu depan: apakah IP ini ditantang Cloudflare saat permintaan paralel?

Dipakai workflow `uji-beban-probe.yml` dari runner GitHub (IP berbeda per job). Hanya data
SIMULASI. Sandi akun simulasi diatur ulang oleh probe ini dan TIDAK dicetak.

Env: SIMULASI_TOKEN (wajib). Argumen: URL [paralel] [putaran].
"""

import asyncio
import collections
import os
import sys

import httpx


async def main(url: str, paralel: int, putaran: int) -> int:
    token = os.environ.get("SIMULASI_TOKEN", "")
    if len(token) < 32:
        print("SIMULASI_TOKEN kosong atau pendek.")
        return 2
    h = {"X-Simulasi-Token": token, "Accept": "application/json"}
    jumlah = {"super_admin": 2, "admin": 5, "teknisi": 50, "pelanggan": 40}
    async with httpx.AsyncClient(timeout=120) as c:
        r = await c.post(url + "/api/simulasi/siapkan", headers=h, json={"tahap": "akun", "atur_ulang_sandi": True, **jumlah})
        d = r.json().get("data", {})
        sandi = d.get("sandi")
        while r.status_code == 200 and not d.get("selesai", True):
            r = await c.post(url + "/api/simulasi/siapkan", headers=h, json={"tahap": "akun", **jumlah})
            d = r.json().get("data", {})
        if not sandi:
            print("Tidak ada sandi (siapkan gagal):", r.status_code)
            return 2
        tokens = []
        for n in (1, 2, 3):
            await asyncio.sleep(1)
            m = await c.post(url + "/api/login", headers=h, json={"identifier": f"teknisi00{n}@simulasi.invalid", "password": sandi})
            if m.status_code != 200:
                print("Masuk gagal:", m.status_code, m.headers.get("server"))
                return 2
            tokens.append(m.json()["data"]["token"])

        hitung: collections.Counter = collections.Counter()
        contoh = []

        async def tembak(t: str) -> None:
            x = await c.get(url + "/api/calibrations?per_page=1", headers=h | {"Authorization": "Bearer " + t})
            hitung[x.status_code] += 1
            if x.status_code in (429, 503) and not contoh:
                contoh.append(x)

        for _ in range(putaran):
            await asyncio.gather(*[tembak(tokens[i % 3]) for i in range(paralel)])
        total = sum(hitung.values())
        print(f"paralel={paralel} putaran={putaran} hasil={dict(hitung)}")
        print(f"sukses={hitung[200] / total:.0%}")
        if contoh:
            x = contoh[0]
            print("contoh", x.status_code, "server=", x.headers.get("server"), "tantangan_cloudflare=", "Just a moment" in x.text)
        return 0 if hitung[200] / total >= 0.9 else 1


if __name__ == "__main__":
    alamat = sys.argv[1].rstrip("/")
    sys.exit(asyncio.run(main(alamat, int(sys.argv[2]) if len(sys.argv) > 2 else 24, int(sys.argv[3]) if len(sys.argv) > 3 else 3)))
