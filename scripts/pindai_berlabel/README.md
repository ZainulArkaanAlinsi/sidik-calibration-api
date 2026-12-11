# Set berlabel pindai lembar (foto nyata)

Status: **kunci belum diverifikasi manusia** (dibaca Claude dari foto, poc 24 Nov 2026). Angka yang keluar
dari sini = "terukur pada foto asli, kunci belum diverifikasi", bukan klaim akurasi, sampai manusia mengecek kunci dari kertas.

- `kunci_foto1_uvvis.json`: 68 sel tulisan tangan UV-Vis (Holmium, Didymium, Neutral). Sel null = tak dikunci.
- Foto TIDAK di repo (memuat nama pelanggan, alamat, nomor seri). Simpan lokal; sha256 ada di kunci.
- Tidak ada respons Gemini tersimpan saat ini, jadi metrik belum bisa dihitung.

Pakai (tanpa jaringan, tanpa Gemini):

    python scripts/pindai_berlabel/eval_pindai_foto.py --kunci scripts/pindai_berlabel/kunci_foto1_uvvis.json \
        --respons <respons-lokal.json> [--foto <tt_foto1_uvvis.jpg>] [--json]

`respons-lokal.json` = badan JSON `POST /api/v1/pindai-lembar` yang disimpan di luar repo. Metrik field dari
skill `sidik-camera-ai/scripts/eval_extraction.py` (path via `--eval-script` / env `SIDIK_EVAL_EXTRACTION`),
ditambah `digit_accuracy`. Uji plumbing (respons sintetis): `cd scripts/pindai_berlabel && python -m unittest test_eval_pindai_foto`.
