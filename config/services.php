<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Anthropic Claude (AI Vision buat baca lembar kerja dari foto)
    |--------------------------------------------------------------------------
    | Nggantiin OCR di HP. Teknisi foto lembar kerja → dikirim ke Claude Vision →
    | balik JSON terstruktur buat dicek & dikonfirmasi teknisi sebelum disimpen.
    | Model default Opus 4.8: paling akurat buat baca tulisan tangan/tabel.
    | `temperature` SENGAJA nggak diset — model 4.8 ke atas nolak parameter itu;
    | konsistensi dijaga lewat prompt yang tegas + JSON-only.
    */
    /**
     * Penyedia AI buat baca lembar kerja dari foto.
     *
     * `anthropic` atau `gemini`. Yang beda cuma cara ngomong ke servernya —
     * prompt, few-shot, skema, dan normalisasi hasilnya dipakai bareng, jadi
     * ganti penyedia nggak ngubah apa pun yang nyampe ke lembar kerja teknisi.
     */
    'vision' => [
        /*
         * Bawaannya `gemini` — itu yang lab ini beneran pakai, dan kuncinya
         * yang ada di server.
         *
         * Dulu bawaannya `anthropic`. Selama `VISION_DRIVER=gemini` ada di
         * `.env` nggak ada bedanya, tapi begitu baris itu hilang (server baru,
         * `.env` disalin dari `.env.example`, atau kepencet kehapus) kameranya
         * diam-diam pindah ke penyedia yang kuncinya nggak ada — dan gagalnya
         * baru ketahuan waktu teknisi udah di lapangan megang alat.
         */
        'driver' => env('VISION_DRIVER', 'gemini'),

        /*
         * Penyedia CADANGAN kalau yang utama menolak karena kuota/kredit habis,
         * key salah, atau layanannya sedang sibuk. Kosong = tidak ada cadangan
         * (perilaku lama persis).
         *
         * Dicoba SEKALI, dan cuma untuk kegagalan yang penyedia lain bisa
         * menolongnya — foto yang ditolak classifier tidak diulang ke penyedia
         * kedua. Lihat `WorksheetVisionExtractor::bisaDitolongPenyediaLain()`.
         *
         * Mengisinya berarti foto lembar kerja pelanggan bisa dikirim ke layanan
         * pihak ketiga KEDUA — keputusan lab, bukan bawaan.
         */
        'driver_cadangan' => env('VISION_DRIVER_CADANGAN'),

        /*
         * Saklar jalur pindai AI. `false` = `POST /raw-measurements/extract-from-photo`
         * balik 503 tanpa pernah nyentuh layanan pihak ketiga.
         *
         * Ada karena endpoint ini sekarang CADANGAN, bukan jalur utama: aplikasi
         * mobile pindahnya ke jalur lokal (`POST /worksheet-scans`, ML Kit
         * on-device) dan nggak pernah manggilnya lagi. Endpointnya sengaja
         * nggak dihapus — dia jalur yang sudah terbukti jalan — tapi dia
         * MENGIRIM FOTO LEMBAR KERJA PELANGGAN KE LAYANAN PIHAK KETIGA, dan
         * jalur keluarnya data yang nggak dipakai siapa-siapa itu yang paling
         * gampang lolos dari perhatian waktu ditinjau.
         *
         * Bawaannya `false` (K-50-11, 15 Okt 2026): lembar kerja dibaca ML Kit di HP,
         * fotonya tidak pernah meninggalkan HP. Jalur server menjawab 410
         * `ai_server_dinonaktifkan`. Kode tidak dihapus; menyalakannya lagi
         * butuh keputusan pemilik lewat `.env`.
         */
        'aktif' => (bool) env('VISION_AKTIF', false),
    ],

    /*
     * Google Cloud Vision, DOCUMENT_TEXT_DETECTION — OCR awan untuk SELURUH
     * HALAMAN foto lembar kerja (keputusan pemilik, 23 Nov 2026; menggantikan
     * K-50-11 khusus jalur ini). Ini OCR mentah (blok, kata, kotak, keyakinan),
     * BUKAN pengekstrak berbasis LLM seperti `vision` di atas: tidak ada prompt,
     * tidak ada skema, jadi tidak menumpang `WorksheetVisionExtractor`.
     *
     * Gerbangnya sengaja TERPISAH dari `vision.aktif`. Menyalakan OCR awan tidak
     * boleh ikut menyalakan jalur LLM yang mengirim foto ke Gemini/OpenAI.
     * Bawaan MATI. Hasilnya hanya USULAN; yang menentukan tetap teknisi.
     *
     * Kredensial = service account (BUKAN API key): isi `GOOGLE_VISION_KREDENSIAL`
     * dengan JSON service account mentah ATAU base64-nya. Nilainya hanya di env
     * server; tidak pernah di kode, di log, atau di aplikasi mobile.
     *
     * Satu unit = satu fitur untuk satu gambar (asumsi dari harga Google, BELUM
     * dibuktikan dengan satu panggilan nyata; lihat `GoogleVisionOcr::UNIT_PER_GAMBAR`).
     */
    'google_vision' => [
        // `filter_var`, bukan `(bool)`: nilai env "off", "no", atau "0 " adalah string tak-kosong
        // dan `(bool)` membacanya TRUE, jadi salah ketik di dashboard menyalakan fitur berbiaya
        // yang bawaannya mati. Di sini hanya true/1/on/yes yang menyalakan.
        'aktif' => filter_var(env('GOOGLE_VISION_AKTIF', false), FILTER_VALIDATE_BOOLEAN),
        'kredensial' => env('GOOGLE_VISION_KREDENSIAL'),
        'base_url' => env('GOOGLE_VISION_BASE_URL', 'https://vision.googleapis.com'),
        'timeout' => (int) env('GOOGLE_VISION_TIMEOUT', 30),
        // Batas ukuran berkas. Google menolak permintaan JSON di atas 10 MB dan
        // base64 menambah sepertiga, jadi 6 MB aman.
        'maks_byte' => (int) env('GOOGLE_VISION_MAKS_BYTE', 6 * 1024 * 1024),
        // Batas panggilan per sesi kerja (per lembar). Dihitung dari baris
        // `worksheet_extraction_logs`, bukan dari RateLimiter per menit.
        'maks_per_sesi' => (int) env('GOOGLE_VISION_MAKS_PER_SESI', 5),
        // Batas KEGAGALAN per sesi kerja: panggilan yang sampai ke Google tetapi gagal (waktu habis,
        // 4xx/5xx, gambar ditolak; `unit_vision` = 0). Setelah sekian kali (total per lembar, bukan
        // beruntun) server berhenti memanggil Google untuk lembar itu dan teknisi kembali ke jalur
        // biasa (baca di HP / isi manual), supaya lembar yang terus gagal tidak diulang tanpa akhir.
        'maks_gagal_per_sesi' => (int) env('GOOGLE_VISION_MAKS_GAGAL_PER_SESI', 3),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
        /*
         * Nama model Gemini MATI TANPA ABA-ABA, dan gejalanya nggak kelihatan
         * kayak masalah model: `gemini-2.5-flash` balas 404 "no longer available
         * to new users", `gemini-2.0-flash` balas 429 quota walau key-nya sehat.
         * Dua-duanya gampang ketuker jadi "API key-nya rusak" waktu ditelusuri.
         * Sebelum ganti pin ini, pastikan namanya masih kejawab:
         *   GET https://generativelanguage.googleapis.com/v1beta/models
         * Jangan turun ke tier `flash-lite` — angka tulisan tangan yang dibaca
         * di sini masuk sertifikat resmi.
         */
        'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        // 4096 KEKECILAN buat model yang mikir dulu: token berpikir ikut
        // dihitung ke jatah ini, jadi JSON-nya kepotong di tengah dan balik
        // sebagai `finish_reason: MAX_TOKENS`. Gejalanya di HP: "nggak ada
        // angka yang kebaca sama sekali" — kelihatan kayak fotonya jelek,
        // padahal fotonya bagus.
        'max_tokens' => (int) env('GEMINI_MAX_TOKENS', 32768),
        'timeout' => (int) env('GEMINI_TIMEOUT', 60),

        /*
         * Khusus `POST /api/v1/pindai-lembar` (PembacaLembarGemini), hemat biaya atas
         * permintaan pemilik 4 Des 2026. Model tetap dari `GEMINI_MODEL` di atas.
         *
         * - `kuota_harian`: panggilan per hari untuk SELURUH server (cache per tanggal,
         *   zona waktu aplikasi). Lewat = 503 `pembaca_awan_tidak_aktif`, HP kembali ke
         *   ML Kit. Bawaan 0 = MATI; hidup hanya bila env diset angka > 0.
         * - `kuota_bulanan` (env GEMINI_KUOTA_BULANAN): kolam panggilan per BULAN (kunci cache per Y-m,
         *   TTL ~40 hari), dihitung per panggilan HTTP seperti harian. Bila > 0 kolam ini adalah batas
         *   utama dan `kuota_harian` hanya penjaga lonjakan OPSIONAL (0 = tanpa batas harian). Bila 0 /
         *   tidak disetel: perilaku lama, harian saja, gagal tertutup. Salah satu menolak = keduanya
         *   dikembalikan. Sisa kolam < 2 saat baca ganda hidup = baca tunggal, bukan gagal.
         * - `pindai_thinking`: `thinkingLevel`. `minimal` didukung gemini-3.6-flash dan
         *   Flash-Lite; gemini-3.8-flash / Gemini 4 menolaknya (400) -> setel `low` atau
         *   kosongkan (bawaan model) bila ganti ke sana. Token berpikir ditagih sebagai keluaran.
         * - `pindai_maks_token`: batas token keluaran (termasuk berpikir), terpisah dari
         *   `max_tokens` jalur lain. Jawaban ringkas lembar penuh jauh di bawah ini;
         *   kepotong = 502, bukan JSON separuh.
         */
        // GAGAL TERTUTUP (peninjau PR #330, 4 Des 2026): tidak disetel / kosong / bukan angka = 0 =
        // MATI. Pemilik baru menyalakan fitur berbayar ini (angka > 0) setelah billing berbayar aktif;
        // server baru atau env yang terhapus tidak boleh diam-diam mulai menagih.
        'kuota_harian' => is_numeric(env('GEMINI_KUOTA_HARIAN')) ? (int) env('GEMINI_KUOTA_HARIAN') : 0,
        'kuota_bulanan' => is_numeric(env('GEMINI_KUOTA_BULANAN')) ? (int) env('GEMINI_KUOTA_BULANAN') : 0,
        // Serendah yang diizinkan API (docs ai.google.dev/gemini-api/docs/thinking, dicek 15 Des 2026): gemini-3.5-flash-lite
        // minimal|low|medium|high (bawaan model minimal); gemini-3.8-flash low|medium|high (bawaan model medium; `minimal`
        // ditolak 400). Karena itu bawaan `minimal`, dan `PembacaLembarGemini::tingkatBerpikir()` menurunkannya ke `low`
        // otomatis untuk model yang menolaknya (jalur eskalasi ke 3.8). `GEMINI_PINDAI_THINKING` menimpa untuk KEDUA model.
        'pindai_thinking' => (string) env('GEMINI_PINDAI_THINKING', 'minimal'),
        // Batas waktu per panggilan pindai: env `GEMINI_TIMEOUT` yang SAMA, tetapi bawaan 30 s (bukan 60 s
        // jalur lain, yang tidak diubah). Dijepit 5..30 s di `PembacaLembarGemini` supaya dua percobaan +
        // jeda tetap ~65 s, di bawah batas klien mobile 75 s.
        'pindai_timeout_semantik' => is_numeric(env('GEMINI_TIMEOUT_SEMANTIK')) ? (int) env('GEMINI_TIMEOUT_SEMANTIK') : 85,
        // Batas piksel foto (lebar x tinggi) SEBELUM Gemini dipanggil: bom dekompresi / biaya token. Bawaan
        // 50.000.000 (50 MP) di atas foto HP biasa (12-48 MP). Hanya bilangan bulat positif yang dipakai.
        'pindai_maks_piksel' => is_numeric(env('GEMINI_PINDAI_MAKS_PIKSEL')) && (int) env('GEMINI_PINDAI_MAKS_PIKSEL') > 0
            ? (int) env('GEMINI_PINDAI_MAKS_PIKSEL')
            : 50_000_000,
        'pindai_timeout' => is_numeric(env('GEMINI_TIMEOUT')) ? (int) env('GEMINI_TIMEOUT') : 30,
        // BACA GANDA (pemilik 4 Des 2026): dua panggilan paralel per foto, digabung per posisi;
        // beda = ragu. Biaya sekitar 2x. Hanya `false`/`0`/`off`/`no` yang mematikan.
        'baca_ganda' => ! (env('GEMINI_BACA_GANDA') === false
            || in_array(strtolower(trim((string) env('GEMINI_BACA_GANDA'))), ['0', 'off', 'no', 'false'], true)),
        // LAPISAN SEMANTIK (kunci tambahan `semantik`): pemetaan kolom menurut makna ke skema profil + bukti per
        // nilai (teks, kotak, status). Menambah satu panggilan paralel. Hanya `false`/`0`/`off`/`no` yang mematikan.
        'pindai_semantik' => ! in_array(strtolower(trim((string) env('GEMINI_PINDAI_SEMANTIK'))), ['0', 'off', 'no', 'false'], true),
        // Baca ULANG tiap nilai dari potongan fotonya (satu panggilan murah, sesudah semantik). Beda = ragu.
        'pindai_baca_ulang' => ! in_array(strtolower(trim((string) env('GEMINI_PINDAI_BACA_ULANG'))), ['0', 'off', 'no', 'false'], true),
        'pindai_baca_ulang_semua' => in_array(strtolower(trim((string) env('GEMINI_PINDAI_BACA_ULANG_SEMUA'))), ['1', 'on', 'yes', 'true'], true),
        // Keyakinan model di bawah ambang ini = ragu.
        'pindai_ambang_yakin' => is_numeric(env('GEMINI_PINDAI_AMBANG_YAKIN')) ? (float) env('GEMINI_PINDAI_AMBANG_YAKIN') : 0.6,
        // Berkas sinonim judul kolom (bawaan database/data/pindai-sinonim.json); bisa dialihkan ke data dari Studio.
        'pindai_sinonim_path' => env('GEMINI_PINDAI_SINONIM_PATH'),
        // Panggilan Gemini BERSAMAAN untuk seluruh server (slot `Cache::lock`). Penuh = 503 langsung.
        // Bawaan 1: log Render produksi 4 Des 2026 menunjukkan FrankenPHP `total_threads:2,
        // max_threads:2`, dan satu panggilan memegang thread PHP sampai ~65 s. Dengan 1 slot, satu
        // thread SELALU tersisa untuk request biasa (login, simpan lembar, health check). Naikkan hanya
        // bersama `num_threads` FrankenPHP (sisakan minimal satu thread di luar slot). Minimal 1.
        'maks_paralel' => is_numeric(env('GEMINI_MAKS_PARALEL')) ? (int) env('GEMINI_MAKS_PARALEL') : 1,
        // Model KHUSUS jalur pindai, terpisah dari `GEMINI_MODEL` (dipakai jalur vision lain dan dipatok
        // blueprint). Bawaan gemini-3.5-flash-lite (uji nyata 4 Des 2026 foto UV-Vis 68/68 benar di dua run, ~40% lebih
        // murah dari gemini-3.6-flash). Hasil yang buruk dieskalasi OTOMATIS ke `pindai_model_standar` (hybrid, 15 Des 2026).
        'pindai_model' => trim((string) env('GEMINI_PINDAI_MODEL')) !== '' ? trim((string) env('GEMINI_PINDAI_MODEL')) : 'gemini-3.5-flash-lite',
        // Model eskalasi (standar, 1-pass dengan prompt yang sama). ID dicek di ai.google.dev/gemini-api/docs/models/gemini-3.8-flash
        // (input 1.048.576 / output 65.536 token). Sama dengan `pindai_model` = eskalasi tidak ada artinya (dimatikan).
        'pindai_model_standar' => trim((string) env('GEMINI_PINDAI_MODEL_STANDAR')) !== '' ? trim((string) env('GEMINI_PINDAI_MODEL_STANDAR')) : 'gemini-3.8-flash',
        // Eskalasi otomatis, diukur dari JAWABAN lite (bukan dari daftar jenis lembar): nilai tertulis yang menemukan field
        // < `pindai_eskalasi_min_terpetakan` (bawaan 0,8), ATAU nilai ragu > `pindai_eskalasi_maks_ragu` (bawaan 0,2), ATAU
        // jawaban lite rusak/tak valid/gagal HTTP. Hanya `false`/`0`/`off`/`no` pada GEMINI_PINDAI_ESKALASI yang mematikan.
        'pindai_eskalasi' => ! in_array(strtolower(trim((string) env('GEMINI_PINDAI_ESKALASI'))), ['0', 'off', 'no', 'false'], true),
        'pindai_eskalasi_min_terpetakan' => is_numeric(env('GEMINI_PINDAI_ESKALASI_MIN_TERPETAKAN')) ? (float) env('GEMINI_PINDAI_ESKALASI_MIN_TERPETAKAN') : 0.8,
        'pindai_eskalasi_maks_ragu' => is_numeric(env('GEMINI_PINDAI_ESKALASI_MAKS_RAGU')) ? (float) env('GEMINI_PINDAI_ESKALASI_MAKS_RAGU') : 0.2,
        // Jenis (kode_profil, atau kunci daftar_field) yang LANGSUNG ke model standar tanpa lite; pisahkan dengan koma. Kosong bawaan.
        // Server juga mengingat jenis yang tereskalasi 2x berturut-turut (cache 12 jam, tanpa kolom DB).
        'pindai_langsung_standar' => array_values(array_filter(array_map('trim', explode(',', (string) env('GEMINI_PINDAI_LANGSUNG_STANDAR'))), fn (string $k): bool => $k !== '')),
        // MODE 1-PASS (15 Des 2026): satu panggilan per foto (baca semua nilai + peta ke daftar field). Bawaan hidup dan
        // MENANG atas `GEMINI_PINDAI_SEMANTIK` / `GEMINI_PINDAI_BACA_ULANG` / `GEMINI_BACA_GANDA`: nilai lama di dashboard
        // tidak membuat panggilan tambahan. Hanya `false`/`0`/`off`/`no` yang mematikan (kembali ke mode banyak panggilan).
        'pindai_satu_pass' => ! in_array(strtolower(trim((string) env('GEMINI_PINDAI_SATU_PASS'))), ['0', 'off', 'no', 'false'], true),
        // Hanya untuk evaluasi LOKAL: direktori tujuan salinan jawaban mentah model (JSON apa adanya, satu berkas per panggilan).
        // Kosong (bawaan) = mati. Jawaban memuat tulisan lembar kerja; JANGAN disetel di produksi
        // (kodenya juga menolak menulis bila `app()->isProduction()`). Dibatasi jumlah berkas dan total byte.
        'pindai_dump_jawaban_dir' => trim((string) env('GEMINI_PINDAI_DUMP_JAWABAN_DIR')),
        'pindai_sertakan_jawaban_mentah' => filter_var(env('GEMINI_PINDAI_SERTAKAN_JAWABAN_MENTAH', false), FILTER_VALIDATE_BOOLEAN),
        'pindai_dump_jawaban_maks_berkas' => 500,
        'pindai_dump_jawaban_maks_byte' => 20 * 1024 * 1024,
        'pindai_maks_token' => is_numeric(env('GEMINI_PINDAI_MAKS_TOKEN')) ? (int) env('GEMINI_PINDAI_MAKS_TOKEN') : 8192,
    ],

    /*
     * OpenAI (ChatGPT) — dipakai kalau VISION_DRIVER=openai.
     *
     * Nama model WAJIB dicek masih dijawab key-nya sebelum dipakai (sama
     * seperti Gemini — nama model mati tanpa aba-aba):
     *   curl https://api.openai.com/v1/models -H "Authorization: Bearer $OPENAI_API_KEY"
     * `max_tokens` besar karena token penalaran ikut dihitung ke jatah
     * `max_completion_tokens`; kekecilan = JSON kepotong (`finish_reason: length`).
     */
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com'),
        'model' => env('OPENAI_MODEL', 'gpt-5'),
        'max_tokens' => (int) env('OPENAI_MAX_TOKENS', 32768),
        'timeout' => (int) env('OPENAI_TIMEOUT', 60),
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
        'version' => env('ANTHROPIC_VERSION', '2023-06-01'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-4-8'),
        'max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 2048),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 60),
        // Structured Output (output_config.format) — jamin bentuk JSON. Matiin
        // (=false) cuma kalau API nolak skema-nya; prompt tetap minta JSON murni.
        'structured_output' => (bool) env('ANTHROPIC_STRUCTURED_OUTPUT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging — push ke HP yang aplikasinya ketutup total
    |--------------------------------------------------------------------------
    | Cuma menutup satu celah. Selama aplikasinya jalan, kabar sudah sampai
    | lewat Reverb, dan itu jalur yang nggak butuh layanan pihak ketiga.
    |
    | KOSONG = push mati (`PengirimPushMati`), dan itu keadaan yang sah: mesin
    | developer, CI, dan test memang nggak punya kredensial ini. Notifikasi
    | tetap masuk database, tetap muncul di lonceng, tetap disiarkan Reverb.
    |
    | `credentials` menunjuk berkas service account JSON. Simpan DI LUAR repo —
    | itu kunci server, beda dari REVERB_APP_KEY yang memang publik.
    */
    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials' => env('FCM_CREDENTIALS'),
        'timeout' => (int) env('FCM_TIMEOUT', 10),
        // Tampilan notifikasi Android: nama drawable & warna aksen (primary tema, #1D4292).
        'ikon_kecil' => env('FCM_IKON_KECIL', 'ic_stat_sidik'),
        'warna_aksen' => env('FCM_WARNA_AKSEN', '#1D4292'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Firebase Auth — "Masuk dengan Google" di aplikasi pelanggan
    |--------------------------------------------------------------------------
    | Server cuma MEMVERIFIKASI Firebase ID token (RS256, kunci publik
    | securetoken Google). Akun dan data tetap di server ini; Firebase tidak
    | menyimpan apa pun milik lab (keputusan pemilik 4 Des 2026).
    |
    | `project_id` = `aud` yang diterima. Urutannya FIREBASE_PROJECT_ID ->
    | FCM_PROJECT_ID (project Firebase yang sama) -> `sidik-kalibrasi`. Nilai
    | terakhir itu publik (tertanam di APK), bukan rahasia; dipatok di sini
    | karena env baru belum bisa masuk `.env.example` + `render.yaml` dari sesi
    | yang menulis ini. Nilai kosong eksplisit = jalur Google menjawab 503,
    | bukan menerima token project mana pun.
    */
    'firebase_auth' => [
        'project_id' => env('FIREBASE_PROJECT_ID', env('FCM_PROJECT_ID', 'sidik-kalibrasi')),
        'url_kunci' => env(
            'FIREBASE_AUTH_URL_KUNCI',
            'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com',
        ),
        // Toleransi selisih jam server vs Google untuk exp/iat/auth_time (detik).
        'toleransi_detik' => (int) env('FIREBASE_AUTH_TOLERANSI_DETIK', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Direktori perusahaan — cari nama & alamat PT dari sumber LUAR
    |--------------------------------------------------------------------------
    | Dipakai waktu teknisi mendaftarkan pelanggan yang belum ada di master lab.
    | Sumbernya direktori TEMPAT USAHA, bukan registri badan hukum: AHU
    | (Kemenkumham) memegang data PT terdaftar tapi nggak membuka API publik,
    | dan OSS/BKPM cuma buat mitra berizin. Jadi yang ketemu di sini perusahaan
    | sebagaimana dia muncul di peta — cukup buat mencocokkan papan nama, TIDAK
    | cukup buat dianggap data akta.
    |
    | KOSONG = jalur direktori mati, dan layar HP-nya BILANG "belum disetel" —
    | bukan diam-diam mulangin daftar kosong. Bedanya penting: yang kedua kebaca
    | teknisi sebagai "PT-nya nggak ada di direktori", lalu dia mendaftarkan
    | ulang perusahaan yang sebenarnya ada di sana.
    |
    | Key-nya kunci SERVER. Jangan pernah ditaruh di aplikasi HP: key di dalam
    | APK bisa dicabut siapa pun dari berkasnya lalu dipakai atas tagihan lab
    | ini. HP nembak endpoint lab, lab yang memegang key-nya.
    |
    | Endpoint ini ditagih PER REQUEST — batasi kuotanya di konsol penyedianya,
    | jangan cuma di sini.
    */
    'direktori_perusahaan' => [
        // `osm` (bawaan) = OpenStreetMap lewat Nominatim saja. Tanpa key,
        // tanpa kuota, TANPA TAGIHAN. Harganya cakupan yang lebih tipis: cuma
        // tempat yang pernah dipetakan sukarelawan, jadi pabrik di kawasan
        // industri yang belum ada yang memetakan memang tidak akan ketemu.
        //
        // `google` = Places API saja. Cakupan pabrik Indonesia paling tebal.
        // Text Search punya kuota bebas bulanan (5.000 panggilan/bulan sejak
        // Maret 2025), tapi DI ATAS ITU DITAGIH PER REQUEST — dan tetap butuh
        // key, jadi tanpa key jalur ini mati total.
        //
        // `auto` = BERLAPIS: Google duluan kalau key-nya ada, OpenStreetMap di
        // belakangnya — lihat `DirektoriBerlapis`.
        //
        // Kenapa bawaannya `osm` dan bukan `auto`: bawaan itu yang dipakai
        // pemasangan yang belum menyetel apa-apa, dan bawaan yang menagih
        // menagihnya DIAM-DIAM. Keputusan pemilik proyek 31 Agt 2026 (lihat
        // §K16 `docs/permintaan-user-7.md`) memang nol tagihan; nilai di sini
        // sempat tertinggal di `auto`, dan itu yang bikin Places tetap
        // ditembak sampai 1 Sep 2026.
        //
        // Apa pun drivernya, tiap lapis dibungkus `DirektoriBercache` di
        // `AppServiceProvider` — pencarian yang sama tidak menembak penyedia
        // (dan tidak ditagih) dua kali. Kalau hasilnya terasa basi:
        // `php artisan cache:clear`.
        'driver' => env('DIREKTORI_PERUSAHAAN_DRIVER', 'osm'),

        // Cuma dipakai driver `google`.
        'key' => env('DIREKTORI_PERUSAHAAN_KEY'),

        // Nominatim MENOLAK klien yang nggak menyebut dirinya, dan yang
        // diblokir alamat IP server-nya — bukan satu request. Isi dengan nama
        // aplikasi + cara menghubungi yang beneran bisa dihubungi.
        'user_agent' => env(
            'DIREKTORI_PERUSAHAAN_USER_AGENT',
            'SidikCalibration/1.0 (+https://github.com/ZainulArkaanAlinsi/sidik-calibration-api)',
        ),

        'timeout' => (int) env('DIREKTORI_PERUSAHAAN_TIMEOUT', 8),
    ],

    /*
    |--------------------------------------------------------------------------
    | GitHub — versi APK terbaru untuk `GET /api/app/versi-terbaru`
    |--------------------------------------------------------------------------
    | OPSIONAL. Tanpa token pun endpoint tetap jalan: kalau jatah API tanpa
    | token (60/jam per IP, dibagi dengan layanan lain di IP Render yang sama)
    | habis, controller jatuh ke redirect `releases/latest` yang tidak memakai
    | jatah API. Token hanya menaikkan jatahnya ke 5.000/jam.
    |
    | Kalau diisi: fine-grained token, akses READ-ONLY ke repo mobile yang
    | publik saja, tanpa izin lain.
    */
    'github' => [
        'token' => env('GITHUB_TOKEN'),
    ],

];
