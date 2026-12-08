# Deploy Ethoz Chat ke Railway

Hasilnya satu layanan Railway (plus database MySQL) yang menyajikan:

| Alamat | Isi |
|---|---|
| `https://<domain>/` | dialihkan ke chat pegawai |
| `https://<domain>/app/` | chat pegawai (Flutter web), **wajib login** |
| `https://<domain>/admin/chatbot` | konsol admin (peran `hr` / `admin`) |
| `https://<domain>/up` | health check |

Railway membangun semuanya dari `Dockerfile` di akar repo: klien Flutter web, aset konsol admin, lalu Laravel di FrankenPHP. Tidak perlu membangun apa pun di komputermu.

---

## Sebelum mulai

1. **Cabut token yang pernah ter-commit.** Repo ini publik, dan riwayat git-nya memuat dua token Sanctum lama. Di database lokal:
   ```
   php artisan tinker
   >>> \Laravel\Sanctum\PersonalAccessToken::whereIn('id', [3, 4])->delete();
   ```
   Kalau nanti kamu memindahkan database lokal ke Railway, kosongkan dulu tabel `personal_access_tokens`.
2. **Aktifkan billing Anthropic** dan pasang batas pemakaian di console. Setiap pertanyaan pegawai memakai kredit Anthropic.
3. **Pastikan perusahaan setuju** dokumen internal (pedoman, jobdesc) disimpan di server pihak ketiga.

---

## Langkah 1 — Buat proyek dari repo

1. Buka railway.com → **New Project** → **Deploy from GitHub repo** → pilih `mrR0B0T-dev/ethoz-chat`.
2. Railway menemukan `Dockerfile` di akar repo dan memakainya. Build pertama butuh sekitar 5–10 menit.
3. Deploy pertama akan **gagal** dengan pesan `APP_KEY belum diisi`. Itu wajar — variabelnya diisi di langkah 3.

## Langkah 2 — Tambah database

Di kanvas proyek: **+ New** → **Database** → **MySQL**. Biarkan namanya `MySQL`, karena variabel di langkah 3 merujuk nama itu.

## Langkah 3 — Isi variabel

Buat `APP_KEY` di komputermu, dari folder `backend`:
```
php artisan key:generate --show
```

Lalu di layanan Ethoz Chat → **Variables** → **Raw Editor**, tempel dan lengkapi:

```env
APP_NAME="Ethoz Chat"
APP_KEY=base64:...hasil-perintah-di-atas...
APP_URL=https://isi-setelah-langkah-4.up.railway.app

DB_CONNECTION=mysql
DB_HOST=${{MySQL.MYSQLHOST}}
DB_PORT=${{MySQL.MYSQLPORT}}
DB_DATABASE=${{MySQL.MYSQLDATABASE}}
DB_USERNAME=${{MySQL.MYSQLUSER}}
DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database

ANTHROPIC_API_KEY=sk-ant-...
ANTHROPIC_MODEL=...sama seperti di .env lokal...

CHATBOT_ADMIN_EMAIL=email-admin@perusahaan.co.id
CHATBOT_ADMIN_PASSWORD=kata-sandi-kuat-minimal-8-karakter
```

Catatan:
- `APP_ENV=production`, `APP_DEBUG=false`, dan `LOG_CHANNEL=stderr` sudah diatur di image. **Jangan pernah** mengisi `APP_DEBUG=true` di sini: halaman galatnya akan menampilkan variabel server, termasuk `ANTHROPIC_API_KEY`.
- Variabel `ANTHROPIC_*` dan `CHATBOT_*` lain yang kamu pakai di `.env` lokal (mis. `ANTHROPIC_REWRITE_MODEL`) ikut disalin ke sini.
- `CHATBOT_TOKEN_TTL_HOURS` (bawaan 12) mengatur berapa jam pegawai tetap login sebelum diminta masuk lagi.

## Langkah 4 — Domain dan health check

1. Layanan Ethoz Chat → **Settings** → **Networking** → **Generate Domain**. Bila ditanya port, isi `8080`.
2. Salin domainnya ke variabel `APP_URL` (dengan `https://`).
3. **Settings** → **Deploy** → **Healthcheck Path**: `/up`.
4. Railway men-deploy ulang otomatis setelah variabel berubah. Tunggu sampai statusnya **Active**.

## Langkah 5 — Akun

**Admin pertama** dibuat otomatis dari `CHATBOT_ADMIN_EMAIL` dan `CHATBOT_ADMIN_PASSWORD`. Setelah berhasil login sekali, hapus `CHATBOT_ADMIN_PASSWORD` dari Variables — tidak dipakai lagi, dan rahasia sebaiknya tidak tersimpan lebih lama dari perlu.

**Akun pegawai** dibuat dari dalam server lewat Railway CLI. Pasang CLI-nya, lalu dari folder repo:
```
railway login
railway link
railway ssh
```
Pertama kali, CLI meminta kamu mendaftarkan kunci SSH; ikuti petunjuknya. Di dalam shell server:
```
cd /var/www/html
php artisan chatbot:user dewi@perusahaan.co.id --name="Dewi Lestari" --generate
```
Kata sandi acak tampil sekali; sampaikan ke pegawainya lewat kanal yang aman. Opsi lain:

| Opsi | Kegunaan |
|---|---|
| `--role=hr` atau `--role=admin` | akses konsol admin (bawaan `staff`) |
| tanpa `--generate` | kata sandi ditanyakan, tidak ditampilkan |

Lupa kata sandi: jalankan perintah yang sama dengan `--generate`. Token lama pegawai itu ikut dicabut.

> **Jangan** menjalankan `php artisan db:seed` di server. Seeder bawaan membuat akun contoh dengan kata sandi `password`.

## Langkah 6 — Isi basis pengetahuan

Database di Railway masih kosong; isi basis pengetahuan lokal tidak ikut pindah. Login di `/admin/chatbot`, lalu unggah dokumen seperti biasa.

## Langkah 7 — Periksa

1. `https://<domain>/up` → halaman hijau "Application up".
2. `https://<domain>/` → beralih ke `/app/` dan menampilkan layar login.
3. Login dengan akun pegawai → ajukan pertanyaan → jawaban muncul kata demi kata.
4. Tombol **Keluar** di kepala layar → kembali ke layar login.
5. `https://<domain>/admin/chatbot` → login admin → konsol terbuka.

---

## Bila ada masalah

Semua log ada di layanan Ethoz Chat → **Deployments** → **View Logs**.

| Gejala | Penyebab biasa |
|---|---|
| `APP_KEY belum diisi` | Variabel `APP_KEY` kosong. |
| `Migrasi gagal setelah 10 percobaan` | Variabel `DB_*` salah, atau database belum bernama `MySQL`. |
| Build gagal di tahap Flutter | Versi Flutter tak cocok dengan kode. Tambahkan variabel `FLUTTER_VERSION` berisi versi dari `flutter --version` di komputermu (mis. `3.44.8`), lalu deploy ulang. |
| Layar login: "Tidak dapat terhubung ke server" | Deploy belum **Active**, atau domain baru saja dibuat. |
| Jawaban "asisten sedang sibuk" | Masalah di sisi Anthropic: kunci salah, kredit habis, atau batas pemakaian tercapai. |

## Yang perlu diketahui

- **Penjadwal** (sapu harian dokumen yang masa berlakunya habis) berjalan di dalam kontainer yang sama.
- **Berkas unggahan** hanya disimpan sementara selama diproses; yang disimpan permanen adalah teksnya, di MySQL. Hindari deploy ulang saat dokumen besar sedang diproses.
- **Aplikasi mobile** memakai backend yang sama. Bangun dengan alamat server ini:
  ```
  flutter build apk --dart-define=ETHOZ_BASE_URL=https://<domain>
  ```
- **Login** di sini adalah pengganti sementara. Saat Ethoz Chat disatukan dengan aplikasi Ethoz, login diambil alih autentikasi Ethoz dan akun tidak perlu dibuat manual lagi.
