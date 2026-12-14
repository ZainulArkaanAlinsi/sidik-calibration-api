#!/bin/sh
#
# Dijalanin tiap container nyala — termasuk tiap kali Render nge-bangunin
# service yang ketiduran, bukan cuma waktu deploy. Jadi semua yang di sini
# WAJIB aman diulang-ulang.
#
set -e

# Render nyuntik PORT lewat environment. Caddy dikasih ":PORT" tanpa hostname
# supaya dia nggak nyoba nerbitin sertifikat TLS sendiri — TLS-nya udah
# dipegang Render di depan.
: "${PORT:=10000}"
export SERVER_NAME=":${PORT}"

# URL publiknya baru ada SESUDAH service kebentuk, jadi nggak mungkin ditulis
# di render.yaml sejak awal. Render nyuntik RENDER_EXTERNAL_URL sendiri, jadi
# APP_URL ngikut itu kecuali emang diisi manual (mis. begitu pakai domain
# sendiri). APP_URL yang salah bikin tautan verifikasi QR di sertifikat
# nunjuk ke localhost.
if [ -z "${APP_URL}" ] && [ -n "${RENDER_EXTERNAL_URL}" ]; then
    export APP_URL="${RENDER_EXTERNAL_URL}"
fi

# MySQL Aiven nolak sambungan yang nggak TLS. PDO mau pakai TLS tapi tetap
# minta sertifikat CA-nya buat verifikasi, dan berkas itu nggak bisa ditaruh
# di git — jadi dititipin lewat environment dalam bentuk base64, terus
# dibongkar ke berkas sementara di sini.
if [ -n "${DB_SSL_CA_B64}" ]; then
    echo "${DB_SSL_CA_B64}" | base64 -d > /tmp/db-ca.pem
    export MYSQL_ATTR_SSL_CA=/tmp/db-ca.pem
fi

# Gagal cepat dengan pesan yang jelas. Tanpa penjagaan ini, APP_KEY kosong
# munculnya sebagai "Unsupported cipher or incorrect key length" di tengah
# request — error yang nggak nyebut-nyebut APP_KEY sama sekali.
if [ -z "${APP_KEY}" ]; then
    echo "!! APP_KEY kosong. Isi dulu di Render → Environment." >&2
    echo "   Bikin nilainya di laptop: php artisan key:generate --show" >&2
    exit 1
fi

if [ -z "${DB_HOST}" ] && [ -z "${DB_URL}" ]; then
    echo "!! DB_HOST/DB_URL kosong — database Aiven belum kesambung." >&2
    exit 1
fi

# Penanda waktu tiap tahap boot.
#
# Render ngasih JENDELA 15 MENIT dari "Deploying..." sampai health check harus
# lolos, dan semua yang di bawah ini jalan SEBELUM server nerima request
# pertama. Deploy 1 Sep 2026 timeout dengan 6 menit 39 detik habis di tahap-
# tahap ini — dan lognya SUNYI selama itu, jadi nggak ada yang bisa nunjuk
# tahap mana yang lambat.
#
# `date` doang, nggak ngubah perilaku apa pun. Yang dibeli: deploy gagal
# berikutnya nyebutin sendiri tahap yang makan jendelanya.
tahap() {
    echo "[$(date -u '+%H:%M:%S')] → $1"
}

# Seeder di boot itu jebakan yang mahal: DemoDataSeeder nulis ulang SELURUH
# sesi contoh tiap container nyala, dan di MySQL gratis itu bisa makan menit —
# menit yang diambil dari jendela health check yang sama. Dokumennya bilang
# "nyalain sekali pas deploy pertama, terus matiin"; kalau nggak pernah
# dimatiin, tiap deploy bayar ongkosnya lagi tanpa ada yang tahu.
if [ "${SEED_ON_BOOT}" = "true" ]; then
    echo "!! SEED_ON_BOOT=true — seeder jalan tiap container nyala." >&2
    echo "   Ini nambah menit ke tiap boot dan diambil dari jendela health check" >&2
    echo "   Render yang cuma 15 menit. Matiin di Render → Environment sesudah" >&2
    echo "   deploy pertama berhasil." >&2
fi

# Modul pelanggan — dicatat di log boot, bukan diteriakin dan bukan diblokir.
#
# Sejak rilis M7 `render.yaml` mematok FITUR_PELANGGAN `value: "true"`, jadi
# nyala itu keadaan NORMAL. Dulu blueprint-nya "false" dan blok ini
# memperingatkan "nilai ini datang dari dashboard, bakal ketimpa" — peringatan
# itu sekarang basi dan bilang hal yang kebalik.
#
# `value:` di blueprint cuma nyinkronin nilainya tiap deploy, jadi nilai di
# dashboard yang digeser ke "false" di antara dua deploy bikin modulnya mati
# sampai deploy berikutnya. Itu kelihatan dari `GET /api/health` ->
# `pelanggan.fitur` tanpa perlu buka log deploy.
#
# SENGAJA cuma informasi, bukan `exit 1`: matiin boot buat saklar ini malah
# nuker satu saklar yang salah sama SELURUH server yang dipakai teknisi di
# lokasi. Kalau render.yaml berubah lagi, ubah baris di bawah — tesnya
# (HealthLaporinPelangganTest) membandingkannya ke blueprint.
if [ "${FITUR_PELANGGAN}" = "true" ]; then
    echo "FITUR_PELANGGAN=true — /api/pelanggan/v1 aktif (render.yaml: true)"
fi

tahap "bersihin cache build"
# Cache lama dari tahap build (kalau ada) dibuang dulu, biar config:cache di
# bawah baca environment yang sekarang, bukan yang keburu kebekukan pas build.
php artisan config:clear >/dev/null 2>&1 || true

# Database dicek DULUAN, dan dikasih kesempatan beberapa kali.
#
# ## Kenapa perlu
#
# 23 Agt 2026: node MySQL Aiven masuk status "Rebuilding" dan catatan DNS-nya
# ikut dicabut selama proses itu. Tiga deploy berturut-turut mati, dan yang
# kelihatan di Render cuma satu kalimat: "Exited with status 1 while running
# your code". Sebab aslinya kependam di 40 baris stack trace `migrate`, dan
# butuh sejam buat sampai ke satu baris yang menentukan:
#
#     getaddrinfo for mysql-...aivencloud.com failed: Name or service not known
#
# Penjaga APP_KEY & DB_HOST di atas ada persis buat alasan yang sama, tapi
# dua-duanya cuma mastiin variabelnya TERISI — bukan databasenya bisa
# dihubungi. Celah itu yang ditambal di sini.
#
# ## Kenapa diulang, bukan sekali cek lalu mati
#
# Berkas ini jalan tiap container nyala, termasuk tiap Render ngebangunin
# service yang ketiduran — bukan cuma waktu deploy. Gangguan database sepuluh
# detik (pemeliharaan, failover, DNS yang belum nyebar) jadi cukup buat matiin
# service yang sebetulnya sehat. Nunggu sebentar jauh lebih murah daripada
# mati lalu nunggu orang nyadar.
#
# Yang SENGAJA nggak dilakukan: nunggu selamanya. Database yang beneran hilang
# harus muncul sebagai deploy gagal dengan alasan yang kebaca, bukan container
# yang menggantung diam-diam sampai Render nyerah sendiri dan bilang "timeout"
# — itu cuma nukar satu pesan membingungkan sama pesan membingungkan lain.
#
# `db:show` dipakai karena dia nyambung lewat konfigurasi Laravel sendiri,
# jadi MYSQL_ATTR_SSL_CA di atas ikut kepakai. Cek pakai PDO mentah bakal
# nempuh jalur lain dari yang dipakai aplikasi — dan cek yang jalurnya beda
# dari yang dijaga itu cek yang bisa bohong.
TUJUAN_DB="${DB_HOST:-database (lewat DB_URL)}"
[ -n "${DB_HOST}" ] && TUJUAN_DB="${DB_HOST}:${DB_PORT:-3306}"

PERCOBAAN=1
until php artisan db:show >/tmp/cek-db.log 2>&1; do
    if [ "${PERCOBAAN}" -ge 6 ]; then
        echo "!! Database ${TUJUAN_DB} nggak bisa dihubungi sesudah ${PERCOBAAN} percobaan (~1 menit)." >&2
        grep -i -m1 'SQLSTATE\|getaddrinfo\|Connection refused\|Access denied' /tmp/cek-db.log >&2 || true
        echo "   Cek service databasenya di console.aiven.io — statusnya harus Running," >&2
        echo "   bukan Rebuilding atau Powered off. Paket gratis cuma punya 1 node," >&2
        echo "   jadi selama node itu dibangun ulang nggak ada yang menggantikan." >&2
        echo "   Kalau host-nya berubah, perbarui DB_* di Render → Environment." >&2
        exit 1
    fi

    echo "   database belum nyaut (percobaan ${PERCOBAAN}/6), nunggu 10 detik..."
    PERCOBAAN=$((PERCOBAAN + 1))
    sleep 10
done

tahap "migrasi database"
php artisan migrate --force

# Trigger append-only data acuan (§54). Migrasinya tidak gagal kalau MySQL
# menolak CREATE TRIGGER (1419: binlog tanpa SUPER); perintah ini mencoba lagi
# tiap boot — idempoten, yang sudah ada tidak disentuh. Gagal = peringatan di
# log deploy + /api/health append_only_db=false, bukan boot mati: penjaga
# model tetap jalan. Nyalakan di Aiven: log_bin_trust_function_creators=1.
php artisan acuan:pasang-trigger || true

# Sengaja pakai saklar, bukan otomatis: seeder di project ini idempotent
# (firstOrCreate/updateOrCreate), tapi DemoDataSeeder nulis ulang sesi demo —
# kalau jalan tiap container bangun, data yang lagi diuji teknisi bisa
# ketimpa balik ke bawaan. Nyalain sekali pas deploy pertama, terus matiin.
if [ "${SEED_ON_BOOT}" = "true" ]; then
    tahap "seeding data awal"
    php artisan db:seed --force
fi

# Akun admin dari environment — dibikin kalau AKUN_ADMIN_EMAIL keisi dan
# emailnya belum kedaftar. Diam kalau nggak disetel.
#
# Kenapa lewat boot: menambah orang normalnya lewat /admin, dan itu tetap jalan
# yang benar buat sehari-hari. Yang nggak bisa lewat situ cuma satu keadaan —
# waktu yang megang panelnya lagi nggak bisa membukanya. Paket gratis Render
# nggak punya shell sama sekali, jadi `tinker` juga bukan jalan keluar.
#
# SENGAJA TANPA `|| true`, dan itu keputusan — bukan kelalaian.
#
# Environment akun yang salah (email salah ketik, organisasi belum di-seed, ID
# pegawai kembar) emang nggak boleh matiin API, dan itu udah diurus DI DALAM
# perintahnya: ketiganya nulis alasannya lalu pulang sukses. Jadi nggak ada
# lagi yang perlu ditelan di sini.
#
# Yang tersisa cuma kegagalan tak terduga, dan yang itu HARUS mematikan boot.
# `User` pakai trait Diaudit, dan aturannya udah tertulis di sana: "Kalau
# nyatet audit gagal, perubahannya ikut gagal … perubahan yang nggak kecatat
# lebih berbahaya daripada perubahan yang gagal." `User::create()` nulis
# barisnya DULU, baru event `created` nulis `audit_logs` — jadi kalau yang
# kedua gagal sementara galatnya ditelan, akun admin udah terlanjur ada tanpa
# jejak audit dan nggak ada satu pun yang tahu. Buat lab terakreditasi itu
# temuan, bukan ketidaknyamanan.
#
# Temuan review CodeRabbit di PR #175.
tahap "akun admin dari environment"
php artisan akun:admin

# Pemulihan sandi dari environment (hosting tanpa shell). Diam bila
# PULIHKAN_SANDI_LOGIN / PULIHKAN_SANDI_BARU kosong; idempoten; sandi tidak
# pernah dicetak. Hapus kedua variabel sesudah berhasil masuk.
tahap "pulihkan sandi dari environment"
php artisan akun:pulihkan-sandi-env

# Bangun ulang snapshot & PDF sertifikat yang SUDAH terbit.
#
# Sejak 22 Okt 2026 jalur boot ini cuma LAPORAN (dry-run): menulis ulang
# sertifikat terbit butuh --termasuk-terbit --oleh --alasan, yang sengaja tidak
# disambung lewat env. Teks di bawah menjelaskan asal jalur ini.
#
# ## Kenapa lewat boot, bukan dijalankan sekali lewat shell
#
# Alasannya sama persis dengan impor direktori di bawah: paket gratis Render
# TIDAK menyediakan shell sama sekali ("Shell is not supported for free compute
# plans" — dialog upgrade-nya muncul begitu tab Shell dibuka). Tanpa jalur ini,
# `sertifikat:bangun-ulang` sama sekali tidak bisa dijalankan di produksi, dan
# perbaikan yang menyentuh SNAPSHOT tidak akan pernah sampai ke sertifikat yang
# terlanjur terbit.
#
# Tombol "Cetak ulang PDF" di panel admin bukan penggantinya, dan itu disengaja:
# dia sengaja TIDAK menyentuh snapshot ([CetakUlangSertifikat]) — yang
# dirender ulang cuma lembarnya, dari snapshot yang sama persis. Perbaikan
# seperti U95 per titik atau urutan tabel ketertelusuran hidup DI DALAM
# snapshot, jadi tombol itu tidak memunculkannya.
#
# ## Kenapa saklar, dan kenapa harus dimatikan lagi
#
# Perintahnya aman diulang — hasilnya cuma bergantung data sesi + kode yang
# lagi jalan — tapi dia menulis ulang setiap berkas PDF tiap kali jalan. Di
# paket gratis itu menit yang diambil dari jendela health check Render yang
# cuma 15 menit, dan ongkosnya tumbuh seiring jumlah sertifikat. Nyalakan
# sesudah deploy yang mengubah bentuk snapshot, baca hasilnya di deploy log,
# lalu matikan lagi.
#
# ## `|| true` di sini BUKAN kelalaian
#
# Sama alasannya dengan impor direktori: sertifikat yang gagal dibangun ulang
# tetap punya snapshot & PDF lamanya — dokumennya masih utuh, cuma belum ikut
# betul. Menjatuhkan boot karena itu berarti menukar satu berkas yang
# ketinggalan dengan SELURUH server yang dipakai teknisi di lokasi. Gagalnya
# tetap kelihatan di log, dan perintahnya sendiri sudah memisahkan "dilewati"
# dari "gagal" di kode keluarnya.
if [ "${BANGUN_ULANG_ON_BOOT}" = "true" ]; then
    tahap "bangun ulang snapshot & PDF sertifikat"
    echo "!! BANGUN_ULANG_ON_BOOT=true — LAPORAN saja (dry-run) sejak 22 Okt 2026." >&2
    echo "   Sertifikat terbit hanya ditulis ulang dengan --termasuk-terbit" >&2
    echo "   --oleh --alasan (keputusan pemilik); boot sengaja tidak memberinya." >&2
    php artisan sertifikat:bangun-ulang --render-ulang-pdf || true
fi

# Impor awal data acuan (Studio Data Acuan, rollout tahap 2).
#
# Melahirkan versi 1 `aktif` tiap paket acuan dari berkas `database/data/*.json`
# yang dipakai hari ini — semua profil yang punya skemaAcuan(), semua
# organisasi. Rancangannya di docs/studio-data-acuan/07-Migrasi-Rollout.md §2–3.
#
# ## Kenapa lewat boot, bukan dijalankan sekali lewat shell
#
# Alasannya sama persis dengan bangun ulang sertifikat di atas: paket gratis
# Render TIDAK menyediakan shell ("Shell is not supported for free compute
# plans"). Tanpa jalur ini `acuan:impor-awal` tidak punya tempat buat jalan di
# produksi, dan rollout tahap 3 (stempel versi di hasil hitung) tidak bisa
# dimulai karena belum ada versi di database untuk dibaca.
#
# ## Kenapa aman diulang, dan kenapa tetap harus dimatikan lagi
#
# Perintahnya idempoten dan TIDAK PERNAH menimpa: paket yang sudah punya versi
# data cuma diadu sha256-nya ("sudah ada, sama" / "BEDA — tidak ditimpa"), dan
# isi yang beda dilaporkan sebagai galat, bukan dibereskan. Jadi dibiarkan
# `true` tidak merusak apa pun. Tapi dia menulis ke produksi SEKALI (baris paket
# + versi 1), dan setelah itu tiap boot cuma membayar menit yang diambil dari
# jendela health check Render yang 15 menit — tanpa memberi apa-apa. Nyalakan
# SATU deploy, baca log-nya, lalu kembalikan ke `false`.
#
# Syarat sebelum menyalakan (07-Migrasi-Rollout.md §1): cadangan produksi yang
# sudah diverifikasi + sensus baca-saja. Boot tidak bisa memeriksa itu, jadi
# yang menyalakan yang bertanggung jawab. Rollback = hapus baris paket yang
# baru dibuat (belum ada hasil hitung yang distempel), lihat 07 §2 tahap 2.
#
# ## `|| true` di sini BUKAN kelalaian
#
# Sama alasannya dengan impor direktori di bawah: paket yang gagal diimpor
# (berkas JSON hilang, versi 1 lama beda dari berkas) cuma membuat tahap 3
# belum bisa jalan — sesi tetap dihitung dari berkas JSON seperti hari ini
# (`DATA_ACUAN_SUMBER=json`). Menjatuhkan boot karena itu menukar satu paket
# yang belum terimpor dengan SELURUH server yang dipakai teknisi di lokasi.
# Gagalnya tetap kelihatan: kode keluarnya dicetak, dan perintahnya sendiri
# menulis alasan per paket.
if [ "${ACUAN_IMPOR_AWAL_ON_BOOT}" = "true" ]; then
    tahap "impor awal data acuan (semua profil ber-skemaAcuan, semua organisasi)"
    echo "!! ACUAN_IMPOR_AWAL_ON_BOOT=true — MENULIS baris paket + versi 1 acuan ke database." >&2
    echo "   Pastikan cadangan produksi & sensus (07-Migrasi-Rollout.md §1) sudah beres." >&2
    echo "   Perintahnya idempoten dan tidak pernah menimpa, tapi saklar ini HARUS" >&2
    echo "   dikembalikan ke false sesudah SATU deploy: tiap boot berikutnya cuma" >&2
    echo "   memakan jendela health check Render tanpa memberi apa-apa." >&2
    STATUS_IMPOR_ACUAN=0
    php artisan acuan:impor-awal || STATUS_IMPOR_ACUAN=$?
    if [ "${STATUS_IMPOR_ACUAN}" -ne 0 ]; then
        echo "!! acuan:impor-awal berhenti dengan kode ${STATUS_IMPOR_ACUAN} — boot TETAP lanjut." >&2
        echo "   Baca baris galat per paket di atas (berkas hilang / versi 1 beda / paket" >&2
        echo "   soft delete). Tidak ada yang ditimpa; tahap 3 rollout belum boleh jalan" >&2
        echo "   sebelum semua paket ber-versi 1." >&2
    else
        echo "   acuan:impor-awal selesai tanpa galat. Kembalikan ACUAN_IMPOR_AWAL_ON_BOOT ke false." >&2
    fi
else
    # Dry-run HANYA-BACA di latar belakang: paket gratis Render tanpa shell, jadi
    # hasilnya diekspos di /api/health (`acuan_dry_run`). Tidak menunda boot dan
    # tidak menulis ke database; `|| true` karena gagalnya tidak boleh menjatuhkan
    # server. Jalur impor sungguhan di atas tidak pernah lewat sini.
    ( php artisan acuan:impor-awal --dry-run --ringkasan-json=storage/app/acuan-dry-run.json >/tmp/acuan-dry-run.log 2>&1 || true ) &
fi

# >>> tugas-sekali
# Tugas sekali-jalan per versi deploy (samakan-dengan-json, formulir, kemampuan, direktori x2).
#
# Semuanya bergantung HANYA pada kode (SHA deploy) + isi database, jadi cukup jalan sekali per SHA.
# Penanda disimpan di database (cache store `database`, `php artisan boot:penanda`) — disk container
# Render free sementara, penanda berkas tidak bertahan melewati tidur/bangun. Kunci = SHA + tanggal UTC (paling banyak sekali sehari, supaya baris kemampuan/DB hasil pulih pulih sendiri) + saklar
# yang memengaruhi tugas ini. Tanpa SHA (mis. lokal) tidak ada penanda: selalu jalan. Penanda ditulis
# HANYA bila semua tugas keluar 0; satu gagal = boot berikutnya mengulang. Database direset = penanda
# ikut hilang. Yang TETAP tiap boot (bukan di sini): migrate, trigger, akun:*, dry-run acuan
# (berkas ringkasannya di disk sementara), storage:link, config/view:cache.
jalankan_tugas_sekali() {
    GAGAL_SEKALI=0

# Samakan DB dengan JSON sebelum sumber acuan pindah ke `db` (rollout tahap 3; keputusan pemilik 10-11 Des 2026).
#
# Paket yang v1-nya (hasil impor awal) ketinggalan dari berkas JSON diberi versi baru lewat alur Studio
# (draf -> simulasi -> simpan langsung oleh super_admin). Versi lama TIDAK dihapus/ditimpa. Idempoten dan sempit:
# hanya paket yang satu-satunya versinya v1 impor; sekali ada versi Studio, paket itu tidak disentuh lagi.
# Simulasi yang menuntut pengakuan (angka bergeser) = berhenti tanpa mengesahkan. Perlu paket sudah ada
# (impor awal di atas / deploy sebelumnya). `|| true`: gagalnya tidak boleh menjatuhkan server; paket tanpa
# versi baru tetap dihitung benar (versi lama + cadangan berkas JSON per kunci), dan galatnya tercetak di log.
# Bawaan: jalan bila DATA_ACUAN_SUMBER=db, kecuali ACUAN_SAMAKAN_JSON_ON_BOOT=false.
if [ "${DATA_ACUAN_SUMBER:-json}" = "db" ] && [ "${ACUAN_SAMAKAN_JSON_ON_BOOT:-true}" != "false" ]; then
    tahap "samakan data acuan DB dengan JSON"
    php artisan acuan:samakan-dengan-json || { GAGAL_SEKALI=1; echo "!! acuan:samakan-dengan-json gagal — boot TETAP lanjut; baca baris galat di atas." >&2; }
fi

# Semai formulir asli (peta + draf) ke paket versi Studio Formulir (11 Des 2026). Idempoten dan tidak pernah
# menimpa suntingan Studio; berkas repo tetap cadangan, jadi gagalnya tidak mengubah apa pun yang dibaca HP.
# Bawaan jalan; matikan dengan FORMULIR_SEMAI_ON_BOOT=false.
if [ "${FORMULIR_SEMAI_ON_BOOT:-true}" != "false" ]; then
    tahap "semai formulir asli ke Studio Formulir"
    php artisan formulir:impor-awal || { GAGAL_SEKALI=1; echo "!! formulir:impor-awal gagal — boot TETAP lanjut; formulir dibaca dari berkas repo." >&2; }
fi

# Direktori perusahaan rujukan (10.320 PT) dimuat di sini, bukan lewat shell.
#
# ## Kenapa di boot, bukan sekali manual
#
# Paket gratis Render TIDAK menyediakan shell sama sekali ("Shell is not
# supported for free compute plans"), jadi tidak ada tempat lain buat
# menjalankannya. Tanpa baris ini, tabelnya selamanya kosong di produksi dan
# pencarian PT jatuh ke OpenStreetMap saja — yang cakupannya tipis buat pabrik
# di kawasan industri, persis masalah yang mau ditutup.
#
# ## Kenapa ini aman ditaruh di jendela health check
#
# `--lewati-kalau-terisi` memeriksa isi tabel SEBELUM membaca berkas. Boot
# pertama sesudah deploy membayar penuh (baca 1,3 MB CSV + 22 paket upsert,
# hitungan detik); boot kedua dan seterusnya — termasuk tiap Render
# membangunkan service yang ketiduran — cuma membayar satu query COUNT.
#
# Yang diperiksa ISI tabelnya, bukan penanda "sudah pernah jalan": database
# yang direset bikin penanda berbohong, dan tanpa shell tidak ada yang bisa
# membetulkannya. Hitungan baris selalu jujur, jadi jalur ini memulihkan
# dirinya sendiri.
#
# ## `|| true` di sini BUKAN kelalaian
#
# Direktori ini fitur kenyamanan: tanpa dia, pendaftaran pelanggan tetap jalan
# lewat ketik tangan dan OSM. Membiarkan impor yang gagal menjatuhkan boot
# berarti menukar fitur kenyamanan dengan SELURUH server yang dipakai teknisi
# di lokasi — dan itu pertukaran yang salah arah. Gagalnya tetap kelihatan di
# log, dan `GET /api/health` melaporkan `direktori_perusahaan.lokal.baris`
# supaya keadaannya bisa diperiksa dari luar tanpa masuk ke mana pun.
# Baris kemampuan tiap profil — ditanam CUMA kalau ada yang kurang.
#
# Menggantikan ritual "SEED_ON_BOOT=true -> redeploy -> matiin lagi" yang selama
# ini jadi satu-satunya cara menaruh kemampuan alat baru ke produksi (paket
# gratis Render nggak punya Shell). Ritual itu menjalankan `db:seed` PENUH —
# 4,5 menit, plus DemoDataSeeder dan sesi contoh 26 alat — dan langkah
# "matiin lagi" nggak nerbitin error kalau kelupaan.
#
# Perintah ini nyeed HANYA `calibration_capabilities`, dan cuma waktu ada nama
# profil yang belum punya baris. Kalau lengkap, dia satu query lalu keluar —
# penting, karena `CalibrationCapabilitySeeder` sendiri makan 24,5 detik dan
# cold start di Render sering.
#
# `|| true` dengan alasan yang sama persis kayak direktori di bawah: baris
# kemampuan yang gagal ditanam bikin alat baru nggak muncul di HP, dan itu jauh
# lebih murah daripada SELURUH server nggak nyala. Gagalnya tetap kelihatan di
# log deploy.
tahap "pastikan baris kemampuan tiap profil (dilewati kalau sudah lengkap)"
php artisan kemampuan:pastikan || GAGAL_SEKALI=1

tahap "muat direktori perusahaan (dilewati kalau sudah terisi)"
php artisan direktori:impor-lokal database/direktori/jababeka.csv \
    --sumber=jababeka --lewati-kalau-terisi || GAGAL_SEKALI=1
php artisan direktori:impor-lokal database/direktori/indonetwork.csv \
    --sumber=indonetwork --lewati-kalau-terisi || GAGAL_SEKALI=1

    return 0
}

kunci_tugas_sekali() {
    VERSI_DEPLOY="${RENDER_GIT_COMMIT:-${APP_COMMIT:-}}"
    [ -n "${VERSI_DEPLOY}" ] || { echo ""; return 0; }
    echo "${VERSI_DEPLOY}|$(date -u +%Y-%m-%d)|${DATA_ACUAN_SUMBER:-json}|${ACUAN_SAMAKAN_JSON_ON_BOOT:-true}|${FORMULIR_SEMAI_ON_BOOT:-true}"
}

KUNCI_SEKALI="$(kunci_tugas_sekali)"
if [ -n "${KUNCI_SEKALI}" ] && php artisan boot:penanda cek --kunci="${KUNCI_SEKALI}" >/dev/null 2>&1; then
    tahap "tugas sekali-jalan sudah beres untuk versi ini — dilewati"
else
    jalankan_tugas_sekali
    if [ "${GAGAL_SEKALI}" -eq 0 ]; then
        [ -z "${KUNCI_SEKALI}" ] || php artisan boot:penanda tandai --kunci="${KUNCI_SEKALI}" >/dev/null 2>&1 || true
    else
        echo "!! ada tugas sekali-jalan yang gagal — penanda tidak ditulis, boot berikutnya mengulang." >&2
    fi
fi
# <<< tugas-sekali

php artisan storage:link >/dev/null 2>&1 || true

tahap "config:cache"
php artisan config:cache
tahap "view:cache"
php artisan view:cache

# `route:cache` SENGAJA nggak dipanggil. routes/api.php nutup /health pakai
# closure, dan closure nggak bisa diserialisasi — perintahnya bakal mati dengan
# "Unable to prepare route for serialization". Kalau nanti closure itu diganti
# jadi controller/invokable, baris ini boleh dihidupin:
#     php artisan route:cache

# Queue worker nebeng di container yang sama. Paket gratis Render cuma ngasih
# satu service, jadi nggak ada tempat buat worker terpisah — padahal
# GenerateCertificate itu ShouldQueue, dan tanpa worker sertifikatnya
# ngendon di tabel jobs selamanya tanpa pesan error apa pun.
#
# --max-time=3600 bikin worker mati sendiri tiap jam lalu dihidupin ulang
# sama loop di bawah; ini cara standar ngelawan memory leak di proses PHP yang
# hidup lama, dan penting banget di jatah 512 MB.
#
# --max-jobs=1 bikin worker mati sesudah SETIAP job, dan loop di bawah
# menghidupkannya lagi dengan memori bersih. Sejam ternyata terlalu lama:
# 8 Okt 2026 tujuh sertifikat disetujui berturut-turut, dan job KEDUA di
# proses yang sama selalu mati 3 detik setelah mulai — "Allowed memory size of
# 134217728 bytes exhausted" di TandaTanganTebal.php (imagecreatefromstring).
# Sisa memori dompdf dari job pertama tidak pernah dilepas. Enam sertifikat
# lolos lewat percobaan ulang, satu berhenti di `gagal` sesudah tiga
# percobaan. Ongkosnya cuma boot artisan ±2 detik per job, kecil dibanding
# render PDF ±45 detik di CPU paket gratis.
(
    while true; do
        php artisan queue:work --sleep=3 --tries=3 --timeout=600 --max-time=3600 --max-jobs=1 || true
        sleep 2
    done
) &

# Scheduler nebeng di container yang sama, sama alasannya kayak worker di atas:
# paket gratis Render cuma ngasih satu service, jadi nggak ada tempat buat cron
# terpisah.
#
# ## Kenapa perlu
#
# Tanpa baris ini, `routes/console.php` cuma daftar niat. Tiga perintah
# terjadwal di situ NGGAK pernah jalan di produksi:
#
#   alat:cek-jatuh-tempo      07:00  notifikasi alat mendekati jatuh tempo
#   standar:cek-kadaluarsa    07:05  notifikasi sertifikat standar acuan
#   ocr:bersihkan-citra       02:30  retensi citra lembar kerja
#
# Yang ketiga yang paling penting, dan alasannya terbalik dari dugaan: selama
# disknya masih ephemeral, citra lembar kerja pelanggan kehapus sendiri tiap
# deploy — retensinya ketegakkan tanpa sengaja. Begitu berkas pindah ke
# penyimpanan persisten (R2), nggak ada lagi yang menghapus, dan retensi 90 hari
# di config/ocr.php diam-diam berubah jadi SELAMANYA. Itu keputusan soal data
# pelanggan, bukan cuma soal tagihan penyimpanan.
#
# `schedule:work` ngecek tiap menit di proses yang hidup terus — cocok buat
# container, beda dari `schedule:run` yang mengandaikan ada cron di luar.
#
# CATATAN: di paket gratis, container yang ketiduran ikut ngehentikan scheduler,
# jadi jadwal yang jatuh pas service lagi tidur kelewat. Ping dari luar (lihat
# docs/deploy-gratis-render.md langkah 7) yang bikin dia melek — jadi ping itu
# bukan cuma soal responsif, tapi juga syarat jadwal ini kepakai.
(
    while true; do
        php artisan schedule:work || true
        sleep 2
    done
) &

# Bangun ulang cache model hitung Studio yang usang (PR #396 menambah cache tautan luar tanpa menaikkan
# ModelHitung::VERSI, jadi cache lama harus dibangun ulang — Render free tanpa shell).
#
# Latar belakang, SETELAH aplikasi nyala: nice, log di /tmp, tidak pernah menggagalkan atau menunda boot
# (`|| true`). Idempoten: hanya workbook yang cache-nya tidak ada/usang yang dikerjakan, dan tiap workbook di
# proses php terpisah dengan penghitung percobaan di disk awet (maks 2) — tidak bisa menjadi loop crash. Sandi
# workbook bersandi pemilik hanya dari env SIDIK_MASTER_SANDI (tidak pernah dicetak); tanpa itu workbook
# bersandi dilewati. Status: GET /api/health -> studio_hitung. Matikan: STUDIO_SIAPKAN_HITUNG_ON_BOOT=false.
#
# Induknya loop shell, bukan satu proses `--hanya-usang`: tiap langkah (rencana, mulai, catat, tutup) proses php
# pendek, jadi selama anak membangun tidak ada induk Laravel (~50 MB) yang ikut memakan container 512 MB. Anak
# mengukur sendiri sisa memori container (`--batas-memori=auto`, MemoriContainer); `--mulai` mencetak `BATAS 84`
# bila mode aman (ada anak yang mati di tengah). 14 Des 2026: 33 dari 62 workbook gagal
# `memori` saat induk masih satu proses Laravel.
studio_siapkan_hitung() {
    NICE=""
    command -v nice >/dev/null 2>&1 && NICE="nice -n 19"
    ${NICE} php artisan studio:siapkan-hitung --rencana --no-interaction >/tmp/studio-rencana.txt 2>&1 || return 0
    cat /tmp/studio-rencana.txt
    for id in $(sed -n 's/^BANGUN \([0-9][0-9]*\)$/\1/p' /tmp/studio-rencana.txt); do
        keluar=$(${NICE} php artisan studio:siapkan-hitung --mulai="${id}" --no-interaction 2>&1) || keluar=""
        printf '%s\n' "${keluar}"
        mb=$(printf '%s\n' "${keluar}" | sed -n -e 's/^BATAS \([0-9][0-9]*\)$/\1/p' -e 's/^BATAS \(auto\)$/\1/p')
        [ -n "${mb}" ] || mb=84
        kode=0
        ${NICE} php artisan studio:siapkan-hitung "${id}" --proses-satu --batas-memori="${mb}" --no-interaction >/tmp/studio-anak.log 2>&1 || kode=$?
        cat /tmp/studio-anak.log
        ${NICE} php artisan studio:siapkan-hitung --catat="${id}" --kode="${kode}" --keluaran=/tmp/studio-anak.log --no-interaction || true
    done
    rm -f /tmp/studio-anak.log
    ${NICE} php artisan studio:siapkan-hitung --tutup --no-interaction || true
}

if [ "${STUDIO_SIAPKAN_HITUNG_ON_BOOT:-true}" != "false" ]; then
    (
        sleep 60
        studio_siapkan_hitung >/tmp/studio-siapkan-hitung.log 2>&1 || true
    ) &
fi

tahap "server jalan di port ${PORT} — jendela health check mulai kepakai"
exec frankenphp run --config /etc/caddy/Caddyfile
