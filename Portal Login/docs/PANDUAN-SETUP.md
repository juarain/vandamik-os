# Panduan Setup Van Damik OS — untuk Pemula

> **Dokumen lama — tidak berlaku lagi sejak 5 November 2026.** Login kini dikelola Portal sendiri (tanpa Clerk), dan frontend berjalan di cPanel (`portal-web/`). Lihat `MIGRASI-CPANEL.md` dan `LOGIN-DAN-SESI.md`.

Panduan ini membawa Anda dari nol sampai portal bisa dipakai karyawan. Ikuti **berurutan**. Setiap langkah menjelaskan: website yang dibuka, menu yang diklik, isian yang diisi, apa yang disalin, ke mana ditempel, dan **cara memastikan langkahnya berhasil**.

> **Aturan emas keamanan**
> - Jangan pernah mengirim *Secret Key*, password database, atau token ke chat, WhatsApp, email, atau AI mana pun.
> - Simpan sementara di tempat aman (misalnya password manager seperti Bitwarden, atau catatan di komputer Anda sendiri), lalu tempel langsung ke tempat yang diminta panduan.
> - Kunci yang diawali `pk_` (*publishable*) boleh terlihat publik. Kunci yang diawali `sk_` (*secret*) **rahasia**.

## Istilah singkat

| Istilah | Artinya |
|---|---|
| Domain | Alamat website Anda, mis. `vandamik.com` |
| Subdomain | Alamat turunan, mis. `portal.vandamik.com`, `api.vandamik.com` |
| DNS | "Buku alamat" internet yang menghubungkan nama domain ke server |
| Environment variable | Pengaturan rahasia/konfigurasi yang disimpan di server, bukan di kode |
| Deploy | Memasang/mengunggah versi terbaru aplikasi ke internet |

Di panduan ini dipakai contoh `vandamik.com`. **Ganti dengan domain Anda sendiri.**

| Bagian | Alamat contoh | Dipasang di |
|---|---|---|
| Portal (yang dibuka karyawan) | `https://portal.vandamik.com` | Vercel |
| API (penghubung ke database) | `https://api.vandamik.com` | cPanel |
| Login & keamanan | `clerk.vandamik.com` dll. | Clerk |

---

## Daftar periksa (centang satu per satu)

- [x] A. Siapkan akun yang dibutuhkan (Vercel dan Clerk sudah Anda miliki)
- [x] B. Clerk: instance Production sudah dibuat dan kuncinya sudah terpasang di Vercel
- [ ] B4. Matikan login Google di Clerk (tidak dipakai portal)
- [ ] C. Siapkan database dan API di cPanel (pakai kunci Clerk yang **sama** dengan di Vercel)
- [x] D. Vercel: project `van-damik-os` sudah live di https://van-damik-os.vercel.app dengan kunci Clerk terpasang
- [ ] D1. Tambahkan `API_BASE_URL` di Vercel setelah API cPanel hidup, lalu Redeploy
- [ ] E. (Opsional) Siapkan Redis
- [ ] F. Atur Cloudflare untuk subdomain API (DNS, SSL, keamanan)
- [ ] G. (Opsional) Pakai domain sendiri untuk portal — membutuhkan instance Clerk Production **baru**
- [ ] H. (Opsional, hanya jika G) Buat instance Clerk Production untuk domain sendiri
- [ ] I. Buat akun Owner pertama
- [ ] J. Undang pengguna pertama
- [ ] K. Isi link aplikasi (POS, dst.) saat aplikasinya sudah siap
- [ ] L. (Opsional) Pasang webhook Clerk

---

## A. Siapkan akun

1. **GitHub** — https://github.com → *Sign up* (gratis). Tempat menyimpan kode.
2. **Vercel** — https://vercel.com → *Sign Up* → pilih **Continue with GitHub** (gratis untuk mulai).
3. **Clerk** — https://dashboard.clerk.com → *Sign up* (gratis sampai 10.000 pengguna aktif/bulan).
4. **Cloudflare** — https://dash.cloudflare.com → *Sign up* (paket Free cukup).
5. **cPanel** — login hosting Anda (biasanya `https://domainanda.com:2083` atau lewat member area penyedia hosting).
6. Akses ke **tempat Anda membeli domain** (registrar), untuk mengganti nameserver ke Cloudflare.

**Berhasil jika:** Anda bisa login ke kelima dashboard di atas.

---

## B. Clerk: buat aplikasi dan ambil kunci

> **Status saat ini (sudah diperiksa otomatis dari instance Clerk Anda):** instance **Production** "Van Damik OS" untuk domain `van-damik-os.vercel.app` sudah ada dan kuncinya sudah terpasang di Vercel. Pengaturannya sesuai panduan: pendaftaran **Restricted** (hanya lewat undangan), **bot protection/CAPTCHA mati**, login **email + password**, username dan nomor HP mati, nama depan/belakang tidak wajib, penguncian akun aktif (10 kali salah → terkunci 60 menit), dan pengecekan password bocor aktif. Kebijakan password: **minimal 15 karakter**.
>
> Yang tersisa untuk Anda di Clerk: **B4** (matikan Google) dan **Bagian I** (buat akun Owner). B1–B3 di bawah hanya sebagai referensi atau jika Anda perlu membuat ulang.
>
> **Penting — domain `vercel.app`:** Clerk memperlakukan `*.vercel.app` sebagai *provider domain*, sehingga Clerk berjalan lewat "proxy" di alamat portal sendiri (`/__clerk`). Ini sudah ditangani otomatis oleh portal dan sudah teruji di situs live. Konsekuensinya: instance Clerk ini hanya berlaku untuk `van-damik-os.vercel.app`. Jika suatu saat Anda ingin domain sendiri (mis. `portal.vandamik.com`), dibutuhkan instance Clerk Production **baru** dengan kunci baru — lihat Bagian G dan H.

### B1. Membuat aplikasi
1. Buka https://dashboard.clerk.com dan login.
2. Klik **Create application**.
3. *Application name*: `Van Damik OS`.
4. Pada pilihan cara masuk, **centang hanya "Email"**. Matikan Google/Apple/dll.
5. Klik **Create application**.

**Berhasil jika:** muncul halaman aplikasi "Van Damik OS" dengan label **Development** di bagian atas.

### B2. Pengaturan login (penting)
Masih di dashboard Clerk aplikasi Van Damik OS (menu bisa sedikit berbeda antar versi; cari nama yang mirip):

1. Buka **Configure → User & authentication** (atau *Email, phone, username*):
   - **Email address**: ON, dan *Verify at sign-up*: ON.
   - **Password**: ON.
   - **Username** dan **Phone number**: OFF.
   - **First and last name**: OFF atau *optional* (nama diisi admin di portal).
2. Buka **Configure → Restrictions**:
   - **Sign-up mode**: pilih **Restricted** (artinya: hanya orang yang diundang yang bisa punya akun).
3. Buka **Configure → Attack protection**:
   - **Bot sign-up protection**: **OFF** (tidak perlu CAPTCHA, karena pendaftaran hanya lewat undangan).
   - **User lockout**: biarkan **ON** (akun dikunci sementara jika salah password berkali-kali).
   - **Password breach / compromised password protection**: biarkan **ON**.
4. Klik **Save** di setiap halaman yang Anda ubah.

**Berhasil jika:** setiap halaman menampilkan pengaturan baru setelah di-refresh.

### B3. Mengambil Publishable Key dan Secret Key
1. Menu **Configure → API keys**.
2. Pilih tab/opsi **Next.js** bila ditanya.
3. **Publishable key** (diawali `pk_test_`) → klik ikon salin → simpan di catatan aman dengan label "Clerk Publishable Key (dev)".
4. **Secret key** (diawali `sk_test_`) → klik ikon mata/salin → simpan di catatan aman dengan label "Clerk Secret Key (dev) — RAHASIA".
5. (Opsional) Di halaman yang sama ada **JWT public key** → tampilkan format **PEM** → salin seluruh teks dari `-----BEGIN PUBLIC KEY-----` sampai `-----END PUBLIC KEY-----`. Ini untuk `CLERK_JWT_KEY` (mempercepat verifikasi; tidak wajib).

**Berhasil jika:** Anda menyimpan dua kunci yang diawali `pk_test_` dan `sk_test_`.

> Anda sudah memiliki kunci **Production** (`pk_live_…` dan `sk_live_…`) dan keduanya sudah terpasang di Vercel. Kunci yang **sama persis** harus dipasang juga di cPanel (C8). Jangan mencampur kunci Production (`live`) dengan Development (`test`): keduanya adalah dua instance Clerk yang berbeda dan penggunanya terpisah.

### B4. Matikan login Google (tidak dipakai)
Instance Anda saat ini mengaktifkan **Google** sebagai cara masuk, padahal portal hanya memakai email + password. Cara masuk yang tidak dipakai sebaiknya dimatikan agar celah serangan lebih kecil.

1. Dashboard Clerk → pilih instance **Production** → **Configure** → **SSO connections** (atau *Social connections*).
2. Klik **Google** → matikan (**Enable for sign-up and sign-in**: OFF) → **Save**.

**Berhasil jika:** tidak ada lagi penyedia login sosial yang aktif.

---

## C. cPanel: database dan API

### C1. Pastikan versi PHP minimal 8.1
1. Login cPanel → cari **MultiPHP Manager**.
2. Pastikan domain Anda memakai **PHP 8.1 atau lebih baru** (disarankan **8.3**). Jika belum: centang domain → pilih versi → **Apply**.

**Berhasil jika:** kolom *PHP Version* domain menunjukkan 8.1/8.2/8.3.

### C2. Membuat database
1. cPanel → **MySQL® Databases**.
2. Bagian **Create New Database** → isi `vdos` → **Create Database** → **Go Back**.
3. Catat nama lengkapnya yang tampil di **Current Databases**, misalnya `namacpanel_vdos`.

**Berhasil jika:** `namacpanel_vdos` muncul di daftar *Current Databases*.

### C3. Membuat user database
1. Halaman yang sama, bagian **MySQL Users → Add New User**.
2. *Username*: `vdosapi`.
3. Klik **Password Generator** → **Generate Password** → centang *I have copied this password…* → **Use Password**. Simpan password ini di catatan aman ("Password database — RAHASIA").
4. Klik **Create User** → **Go Back**.
5. Catat nama lengkap user, misalnya `namacpanel_vdosapi`.

**Berhasil jika:** user muncul di daftar *Current Users*.

### C4. Memberi hak akses database
1. Bagian **Add User To Database**: *User* = `namacpanel_vdosapi`, *Database* = `namacpanel_vdos` → **Add**.
2. Di halaman *Manage User Privileges*: centang **ALL PRIVILEGES** → **Make Changes**.

**Berhasil jika:** di *Current Databases*, kolom *Privileged Users* untuk `namacpanel_vdos` berisi `namacpanel_vdosapi`.

> Tidak perlu membuka **Remote MySQL**. Database hanya diakses API dari server yang sama — ini lebih aman.

### C5. Mengisi struktur database (impor)
1. cPanel → **phpMyAdmin**.
2. Di kolom kiri, klik database `namacpanel_vdos`.
3. Tab **Import** → **Choose File** → pilih file `cpanel-api/database/install.sql` dari folder proyek di komputer Anda.
4. Klik **Import** (di bagian bawah).

**Berhasil jika:** muncul pesan hijau *Import has been successfully finished* dan di kiri terlihat 7 tabel: `app_users`, `audit_logs`, `module_settings`, `modules`, `roles`, `schema_migrations`, `user_module_permissions`. Jika tidak sengaja mengimpor dua kali, tidak apa-apa.

### C6. Membuat subdomain API
1. cPanel → **Domains** → **Create A New Domain**.
2. *Domain*: `api.vandamik.com` (sesuaikan).
3. **Hapus centang** *Share document root*.
4. *Document Root*: ketik `vandamik-api/public`.
5. Klik **Submit**.

**Berhasil jika:** `api.vandamik.com` muncul di daftar Domains dengan document root `/home/namacpanel/vandamik-api/public`.

### C7. Mengunggah API
> **Cara lebih mudah:** file siap pakai `dist/vandamik-api.zip` (dibuat dengan perintah `npm run package:api`). Isinya sudah berupa folder `vandamik-api`, tanpa file tes dan tanpa file rahasia. Jika Anda memakainya, **lewati langkah 1 dan langkah 6** di bawah (tidak perlu mengganti nama).

1. Di komputer Anda, buka folder proyek → klik kanan folder **cpanel-api** → **Send to → Compressed (zipped) folder** → terbentuk `cpanel-api.zip`.
2. cPanel → **File Manager** → pastikan berada di folder utama (`/home/namacpanel`).
3. Klik **Settings** (kanan atas) → centang **Show Hidden Files (dotfiles)** → **Save**.
4. Klik **Upload** → pilih `cpanel-api.zip` → tunggu 100% → **Go Back to "/home/namacpanel"**.
5. Klik kanan `cpanel-api.zip` → **Extract** → **Extract Files** → **Close**.
6. Klik kanan folder `cpanel-api` hasil ekstrak → **Rename** → ganti menjadi `vandamik-api` → **Rename File**.
7. (Opsional) Hapus `cpanel-api.zip`.

**Berhasil jika:** ada folder `/home/namacpanel/vandamik-api` berisi folder `public`, `src`, `storage`, `database`, serta file `.htaccess` dan `.env.example`.

### C8. Membuat file pengaturan `.env`
1. Di File Manager, masuk ke folder `vandamik-api`.
2. Klik kanan `.env.example` → **Copy** → isi tujuan `/vandamik-api/.env` → **Copy File(s)**.
3. Klik kanan `.env` → **Edit** → **Edit**.
4. Isi baris-baris berikut (biarkan baris lain apa adanya):

| Baris | Isi dengan |
|---|---|
| `APP_ENV` | `production` |
| `DB_HOST` | `localhost` |
| `DB_DATABASE` | nama database dari C2, mis. `namacpanel_vdos` |
| `DB_USERNAME` | nama user dari C3, mis. `namacpanel_vdosapi` |
| `DB_PASSWORD` | password database dari C3 |
| `CLERK_PUBLISHABLE_KEY` | kunci `pk_live_…` — **sama persis** dengan `NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY` di Vercel |
| `CLERK_SECRET_KEY` | kunci `sk_live_…` — **sama persis** dengan `CLERK_SECRET_KEY` di Vercel |
| `ALLOWED_ORIGINS` | `https://van-damik-os.vercel.app` |
| `PORTAL_URL` | `https://van-damik-os.vercel.app` |
| `BOOTSTRAP_OWNER_EMAIL` | email Anda sendiri (calon Owner) |

5. Klik **Save Changes** → **Close**.

> Tulis tanpa tanda kutip dan tanpa spasi di sekitar `=`. Contoh: `DB_DATABASE=namacpanel_vdos`

**Berhasil jika:** file `.env` tersimpan. File ini **tidak bisa** dibuka dari browser (sudah dilindungi).

### C9. Cek API
> Jika domain Anda nanti memakai Cloudflare (Bagian F), subdomain `api` baru bisa dibuka setelah record DNS-nya dibuat di Cloudflare. Kalau langkah ini gagal karena "situs tidak ditemukan", lanjutkan dulu ke Bagian F lalu kembali ke sini.

1. Buka browser → `https://api.vandamik.com/v1/health`.
2. Harus tampil teks berisi kira-kira:
   `"status":"ok","database":"ok","schema":"ok","clerk":"configured","clerk_connection":"ok"`

| Jika tampil… | Artinya & solusinya |
|---|---|
| `"database":"error"` | Nama database/user/password di `.env` salah, atau user belum diberi hak (C4). |
| `"schema":"missing"` | Impor C5 belum dilakukan pada database yang benar. |
| `"clerk":"missing"` | `CLERK_PUBLISHABLE_KEY`/`CLERK_SECRET_KEY` kosong atau salah ketik. |
| `"clerk_connection":"secret_key_rejected"` | Secret key salah/terpotong. Salin ulang dari Clerk. |
| `"clerk_connection":"ssl_certificate_error"` | PHP hosting tidak punya daftar sertifikat. Isi `CA_BUNDLE_PATH=/etc/pki/tls/certs/ca-bundle.crt` (atau tanyakan lokasinya ke support hosting). |
| `"clerk_connection":"network_error"` / `"timeout"` | Hosting memblokir koneksi keluar HTTPS. Minta support hosting membuka akses keluar ke `api.clerk.com`. |
| Halaman error 500 | Cek versi PHP (C1). Lihat juga file `vandamik-api/storage/logs/` bila ada. |
| Muncul daftar file / kode PHP | Document root salah. Ulangi C6 dan pastikan `vandamik-api/public`. |

**Berhasil jika:** `"status":"ok"`.

---

## D. Vercel (sudah terpasang) dan GitHub (opsional)

> **Status saat ini:** project **van-damik-os** sudah live di akun Vercel Anda (`rotibakarngeunahid-9484`) di alamat **https://van-damik-os.vercel.app**. Kunci Clerk Production sudah terpasang, halaman login sudah tampil, dan sudah diuji di browser. Dashboard baru bisa dipakai setelah API di cPanel (Bagian C) hidup dan **D1** di bawah dilakukan. **D2** (GitHub) bersifat opsional.

Variabel yang **sudah terpasang** di Vercel (target Production) — jangan ditambahkan lagi:

| Key | Isi | Rahasia? |
|---|---|---|
| `NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY` | `pk_live_…` | tidak |
| `CLERK_SECRET_KEY` | `sk_live_…` (ditandai *sensitive*: nilainya tidak bisa dibaca lagi dari dashboard) | **ya** |
| `NEXT_PUBLIC_APP_URL` | `https://van-damik-os.vercel.app` | tidak |
| `NEXT_PUBLIC_CLERK_SIGN_IN_URL` | `/masuk` | tidak |
| `NEXT_PUBLIC_CLERK_SIGN_UP_URL` | `/aktivasi-akun` | tidak |
| `NEXT_PUBLIC_CLERK_SIGN_IN_FALLBACK_REDIRECT_URL` | `/dashboard` | tidak |
| `NEXT_PUBLIC_CLERK_SIGN_UP_FALLBACK_REDIRECT_URL` | `/dashboard` | tidak |

Tidak perlu diisi: `CLERK_JWT_KEY` (opsional), `NEXT_PUBLIC_CLERK_PROXY_URL` (proxy Clerk aktif otomatis untuk domain `vercel.app`), `NEXT_PUBLIC_TIMEZONE` (bawaan sudah WITA; isi `Asia/Jakarta` hanya jika Anda ingin WIB).

### D1. Menambahkan `API_BASE_URL` (setelah API cPanel hidup)
1. Pastikan `https://api.domainanda.com/v1/health` sudah menampilkan `"status":"ok"` (Bagian C9).
2. Buka https://vercel.com dan login → klik project **van-damik-os** → tab **Settings** → **Environment Variables**.
3. Klik **Add Environment Variable** → *Key*: `API_BASE_URL` → *Value*: `https://api.domainanda.com` (tanpa `/` di akhir) → *Environments*: **Production** → **Save**.
4. Menu **Deployments** → titik tiga pada deployment teratas → **Redeploy** → **Redeploy**. **Wajib** setiap kali variabel ditambah/diubah, karena nilainya baru terbaca saat build ulang.

**Berhasil jika:** `https://van-damik-os.vercel.app/api/health` menampilkan `"clerk":"configured"`, `"app_url":"configured"`, dan `"api":"ok"`.

> Sebelum D1, `/api/health` menampilkan `"api":"not_configured"` dan setelah login muncul pesan *"Layanan belum dapat dihubungi"* — itu normal karena API belum disambungkan.

### D2. (Opsional) Update otomatis lewat GitHub
Saat ini kode dikirim ke Vercel dari komputer (perintah `vercel deploy --prod` di folder proyek). Agar setiap perubahan otomatis terpasang:
1. Buka folder proyek di VS Code → ikon **Source Control** → **Publish to GitHub** → pilih repositori **privat**.
2. Vercel → project **van-damik-os** → **Settings → Git → Connect Git Repository** → pilih repositori tadi.

**Berhasil jika:** setiap kali Anda mengirim perubahan ke GitHub, muncul deployment baru di tab **Deployments**. File `.env` rahasia tidak ikut terunggah (sudah diatur otomatis).

---

## E. (Opsional) Redis untuk rate limit dan cache

Portal **tetap berjalan tanpa Redis**. Redis membuat dashboard sedikit lebih cepat dan menambah pembatas percobaan di sisi Vercel.

1. Vercel → project Anda → tab **Storage** (atau **Marketplace**) → pilih **Upstash for Redis** → **Create**.
2. *Region*: pilih **Singapore** (terdekat ke Indonesia). Paket **Free**.
3. Pada langkah *Connect Project*, pilih project Van Damik OS → **Connect**. Vercel otomatis menambahkan `KV_REST_API_URL` dan `KV_REST_API_TOKEN`.
4. **Redeploy** (seperti D2 langkah 8).

**Berhasil jika:** `/api/health` portal menampilkan `"redis":"ok"`. (Tanpa Redis tertulis `"redis":"disabled"` — itu normal.)

---

## F. Cloudflare: DNS, SSL, dan keamanan

### F1. Memindahkan DNS domain ke Cloudflare
1. https://dash.cloudflare.com → **Add a domain** → ketik `vandamik.com` → pilih paket **Free** → lanjut.
2. Cloudflare menampilkan daftar record DNS yang ditemukan. **Jangan hapus** record yang sudah ada, terutama **MX** (untuk email).
3. Cloudflare memberi **2 nameserver** (mis. `xxx.ns.cloudflare.com`). Login ke tempat Anda membeli domain → menu **Nameserver/DNS** → ganti dengan 2 nameserver dari Cloudflare → simpan.
4. Kembali ke Cloudflare → **Check nameservers**.

**Berhasil jika:** status domain di Cloudflare menjadi **Active** (bisa beberapa menit sampai 24 jam; Cloudflare mengirim email).

### F2. Record DNS yang dibutuhkan
Cloudflare → domain Anda → **DNS → Records** → **Add record**:

| Type | Name | Content | Proxy status |
|---|---|---|---|
| A | `api` | IP server cPanel (lihat cPanel, kolom kanan: *Shared IP Address*) | **Proxied** (awan oranye) |
| CNAME | `portal` | nilai dari Vercel di Bagian G | **DNS only** (awan abu-abu) — *hanya jika Anda memakai domain sendiri untuk portal (Bagian G)* |
| CNAME (5 record) | dari Clerk di Bagian H | nilai dari Clerk | **DNS only** (awan abu-abu) — *hanya jika Bagian H dijalankan* |

> Untuk memakai portal di `van-damik-os.vercel.app`, Anda **cukup** membuat record `api` (baris pertama). Kenapa portal dan Clerk **DNS only**? Vercel dan Clerk sudah punya SSL dan perlindungan sendiri; jika dilewatkan proxy Cloudflare lagi, sertifikat dan login bisa bermasalah. API di cPanel justru dilindungi proxy Cloudflare.

### F3. SSL
1. **SSL/TLS → Overview** → pilih **Full (strict)**.
2. **SSL/TLS → Edge Certificates** → **Always Use HTTPS**: ON; **Minimum TLS Version**: TLS 1.2.
3. Di cPanel → **SSL/TLS Status** → centang `api.vandamik.com` → **Run AutoSSL**.

**Berhasil jika:** `https://api.vandamik.com/v1/health` terbuka dengan ikon gembok.
Jika muncul error 526 (sertifikat server tidak valid): di Cloudflare ubah record `api` sementara ke **DNS only**, jalankan AutoSSL lagi, tunggu sampai sukses, lalu kembalikan ke **Proxied**.

### F4. Jangan cache API
1. **Caching → Cache Rules** → **Create rule**.
2. *Rule name*: `API tanpa cache`.
3. *When incoming requests match*: **Hostname** *equals* `api.vandamik.com`.
4. *Cache eligibility*: **Bypass cache** → **Deploy**.

(API juga sudah mengirim tanda "no-store", jadi ini lapisan pengaman tambahan. Halaman portal di Vercel tidak lewat cache Cloudflare.)

### F5. Pengaturan keamanan (tanpa CAPTCHA)
Keamanan login sudah ditangani Clerk, jadi **tidak perlu** CAPTCHA/Turnstile Cloudflare.

1. **Security → Bots** → **Bot Fight Mode**: **OFF** (fitur ini bisa memblokir panggilan dari server Vercel ke API dan webhook Clerk).
2. **Jangan** mengaktifkan *Under Attack Mode*.
3. (Opsional, disarankan) **Security → WAF → Rate limiting rules** → **Create rule**:
   - *Rule name*: `Batasi API`
   - *If incoming requests match*: **Hostname** *equals* `api.vandamik.com`
   - *Same characteristics*: **IP**
   - *When rate exceeds*: `100` requests per `10 seconds`
   - *Then take action*: **Block**, durasi `10 seconds` (bukan *Challenge*, agar tidak ada CAPTCHA)
   - **Deploy**

**Berhasil jika:** API tetap bisa dibuka normal dan `/api/health` portal tetap `"api":"ok"`.

---

## G. (Opsional) Memakai domain sendiri untuk portal

> **Baca dulu sebelum memulai.** Instance Clerk Anda saat ini terikat ke `van-damik-os.vercel.app`. Memasang `portal.vandamik.com` **tidak cukup** hanya dengan menambah domain di Vercel: Anda juga harus membuat instance Clerk Production **baru** untuk domain itu (Bagian H), memasang kunci barunya di Vercel dan cPanel, membuat ulang akun Owner, dan mengundang ulang semua pengguna (pengguna tidak ikut pindah otomatis). Jika Anda nyaman memakai `van-damik-os.vercel.app`, **lewati Bagian G dan H**. Sebaiknya putuskan ini **sebelum** banyak karyawan terdaftar.

1. Vercel → project → **Settings → Domains** → ketik `portal.vandamik.com` → **Add**.
2. Vercel menampilkan record yang harus dibuat (biasanya **CNAME** dengan nilai seperti `xxxx.vercel-dns-xxx.com`). Salin nilainya.
3. Cloudflare → **DNS → Records → Add record**: Type **CNAME**, Name `portal`, Target = nilai dari Vercel, Proxy status **DNS only** → **Save**.
4. Tunggu sampai di Vercel tertulis **Valid Configuration**.
5. Vercel → **Settings → Environment Variables** → ubah `NEXT_PUBLIC_APP_URL` menjadi `https://portal.vandamik.com` → **Redeploy**.
6. cPanel → File Manager → `vandamik-api/.env` → ubah `ALLOWED_ORIGINS` dan `PORTAL_URL` menjadi `https://portal.vandamik.com` → **Save Changes**.

**Berhasil jika:** `https://portal.vandamik.com` menampilkan halaman login dengan gembok, dan `https://portal.vandamik.com/api/health` menampilkan `"api":"ok"`.

---

## H. (Opsional, hanya jika Bagian G) Instance Clerk Production untuk domain sendiri

Anda **sudah** memiliki instance Production untuk `van-damik-os.vercel.app`, jadi bagian ini tidak perlu jika Anda tetap memakai alamat itu. Lakukan hanya bila ingin memakai domain sendiri, karena satu instance Clerk Production hanya melayani satu domain.

1. Dashboard Clerk → klik nama instance di bagian atas → **Create production instance** (atau buat aplikasi/instance baru).
2. Pilih untuk **menyalin pengaturan dari Development**.
3. Masukkan domain utama: `vandamik.com`.
4. Clerk menampilkan sekitar **5 record CNAME** (mis. `clerk`, `accounts`, `clkmail`, `clk._domainkey`, `clk2._domainkey`). Buat semuanya di **Cloudflare → DNS → Records** dengan **Proxy status: DNS only**. Salin *Name* dan *Target* persis seperti yang ditampilkan Clerk.
5. Kembali ke Clerk → **Verify configuration**. Tunggu sampai semua centang hijau dan sertifikat selesai (bisa beberapa menit hingga beberapa jam).
6. Di instance **Production**, periksa ulang pengaturan B2 (Restricted, Bot sign-up protection OFF, Password ON).
7. Menu **API keys** (instance Production) → salin **`pk_live_…`** dan **`sk_live_…`**.
8. Ganti kunci di **dua tempat**:
   - Vercel → Environment Variables → `NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY` = `pk_live_…`, `CLERK_SECRET_KEY` = `sk_live_…` (dan `CLERK_JWT_KEY` milik Production jika dipakai) → **Redeploy**.
   - cPanel → `vandamik-api/.env` → `CLERK_PUBLISHABLE_KEY` dan `CLERK_SECRET_KEY` (dan `CLERK_JWT_KEY` bila diisi) → **Save Changes**.

**Berhasil jika:** halaman login portal tidak lagi menampilkan tulisan *Development mode*, dan `https://api.vandamik.com/v1/health` tetap `"status":"ok"`.

> Akun pengguna di Development dan Production **terpisah**. Buat akun Owner di Production (Bagian I).

---

## I. Membuat akun Owner pertama

1. Pastikan `BOOTSTRAP_OWNER_EMAIL` di `.env` cPanel berisi email Anda (C8).
2. Dashboard Clerk (instance **Production**) → **Users** → **Create user**.
3. Isi **Email** Anda dan **Password** yang kuat (**minimal 15 karakter** sesuai aturan Clerk Anda; campuran huruf, angka, simbol) → **Create**.
4. Buka `https://van-damik-os.vercel.app` (atau domain portal Anda bila Bagian G dijalankan) → login dengan email & password tadi.
5. Jika diminta **kode verifikasi**, buka email Anda dan masukkan 6 digit kodenya (Clerk melakukan ini untuk perangkat baru).

**Berhasil jika:** muncul **"Selamat datang, [nama Anda]"**, ada 5 kartu aplikasi, dan di menu kiri terlihat **Manajemen Pengguna, Pengaturan Modul, Log Aktivitas**. Di **Log Aktivitas** tercatat "… menjadi Owner pertama".

> Fitur Owner otomatis ini hanya bekerja **sekali**, selama belum ada Owner sama sekali. Setelah itu nilai `BOOTSTRAP_OWNER_EMAIL` tidak berpengaruh lagi.

---

## J. Mengundang pengguna pertama

1. Portal → **Manajemen Pengguna** → **Undang Pengguna**.
2. Isi **Email**, **Nama lengkap**, **Jabatan** (opsional).
3. Pilih **Role** (Staff untuk karyawan biasa).
4. Centang **aplikasi** yang boleh dibuka.
5. Klik **Kirim Undangan**.
6. Karyawan menerima email undangan dari Clerk → klik tombol di email → halaman **Aktivasi akun** → membuat password sendiri → langsung masuk ke dashboard.

**Berhasil jika:** status pengguna berubah dari **Menunggu aktivasi** menjadi **Aktif** setelah karyawan masuk pertama kali.

Tips:
- Undangan kedaluwarsa? Buka pengguna → **Kirim Ulang Undangan**.
- Karyawan keluar? Buka pengguna → **Nonaktifkan Pengguna** (ia langsung keluar dari semua perangkat). Riwayatnya tetap tersimpan.
- Ubah akses kapan saja: buka pengguna → **Hak Akses Aplikasi** → geser saklar → **Simpan Hak Akses**. Berlaku pada klik berikutnya.
- Email undangan Clerk berbahasa Inggris secara bawaan; teksnya bisa diubah di Clerk → **Customization → Emails**.

---

## K. Mengisi link aplikasi

Semua aplikasi tampil **Segera Hadir** sampai link-nya diisi. Lakukan ini setelah aplikasi (mis. POS) benar-benar sudah online:

1. Portal → **Pengaturan Modul** → klik aplikasi (mis. Van Damik POS).
2. **URL aplikasi**: alamat lengkap, wajib diawali `https://` (mis. `https://pos.vandamik.com`).
3. **Status**: **Aktif** → **Simpan Pengaturan**.
4. Tambahkan alamat aplikasi itu ke `ALLOWED_ORIGINS` di `.env` cPanel (pisahkan dengan koma), agar aplikasi tersebut boleh mengecek akses. Detail untuk developer aplikasi: [INTEGRASI-MODUL.md](INTEGRASI-MODUL.md).

**Berhasil jika:** kartu aplikasi menampilkan **Aktif** dan tombol **Buka Aplikasi**.

---

## L. (Opsional) Webhook Clerk

Portal sudah mencatat login & logout sendiri. Webhook menambah catatan: logout dari perangkat lain, sesi yang dicabut, akun terkunci karena salah password, dan akun yang dihapus di Clerk.

1. Dashboard Clerk (Production) → **Webhooks** → **Add Endpoint**.
2. *Endpoint URL*: `https://api.vandamik.com/v1/webhooks/clerk`.
3. Pilih event: `session.created`, `session.ended`, `session.removed`, `session.revoked`, `user.updated`, `user.deleted` → **Create**.
4. Salin **Signing Secret** (diawali `whsec_`).
5. cPanel → `vandamik-api/.env` → `CLERK_WEBHOOK_SIGNING_SECRET=whsec_…` → **Save Changes**.

**Berhasil jika:** `/v1/health` API menampilkan `"webhook":"configured"`, dan di Clerk tab **Testing** → kirim contoh `session.created` → status **200**.

---

## Pemecahan masalah

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Portal menampilkan "Portal belum dikonfigurasi" | Kunci Clerk belum ada di Vercel, atau belum Redeploy | Bagian D: cek tabel variabel yang sudah terpasang, lalu Redeploy |
| Halaman login tampil tapi tidak bisa login / kolom tidak berfungsi | Clerk gagal dimuat (proxy `/__clerk`) | Buka `https://van-damik-os.vercel.app/__clerk/v1/environment`: harus tampil data JSON. Jika tidak, periksa kunci `pk_live_`/`sk_live_` di Vercel dan pastikan variabel `CLERK_DISABLE_AUTO_PROXY` tidak ada |
| Password baru ditolak "terlalu pendek" | Aturan Clerk Anda: minimal 15 karakter | Gunakan password lebih panjang. Aturan ini diatur di Clerk → Configure → Password |
| Setelah login muncul "Akun belum terdaftar" | Email Anda bukan `BOOTSTRAP_OWNER_EMAIL`, atau sudah ada Owner lain | Periksa `.env` cPanel; minta Owner mengundang Anda |
| "Layanan belum dapat dihubungi — Kode: api_unreachable" | `API_BASE_URL` salah atau API mati | Buka `https://api…/v1/health`; periksa Bagian C |
| "Kode: session_invalid" | `ALLOWED_ORIGINS` di cPanel tidak sama persis dengan alamat portal, atau kunci Clerk di Vercel dan cPanel berasal dari instance berbeda | Samakan alamat (tanpa `/` di akhir) dan pastikan kedua tempat memakai kunci yang sama persis (`pk_live_`/`sk_live_` di keduanya). Respons API berisi `reason` yang menunjukkan penyebab pastinya (mis. `token_authorized_party_invalid` = `ALLOWED_ORIGINS` salah) |
| "Kode: auth_unavailable" | API tidak bisa menghubungi Clerk | Lihat tabel C9 (`clerk_connection`), atau isi `CLERK_JWT_KEY` |
| Email undangan tidak datang | Masuk folder Spam/Promosi; atau email salah | Cek Spam; buka pengguna → Kirim Ulang Undangan |
| "Link aktivasi tidak valid" | Undangan kedaluwarsa atau sudah dipakai | Owner/Admin → Kirim Ulang Undangan |
| Error 526 di `api…` | Sertifikat SSL server belum ada | Lihat F3 |
| Tombol "Buka Aplikasi" tidak muncul | Status modul belum Aktif atau URL kosong | Bagian K |

## Jika kunci rahasia bocor

- **Clerk Secret Key**: Clerk → API keys → buat/rotasi kunci baru → ganti di Vercel (Redeploy) dan `.env` cPanel.
- **Password database**: cPanel → MySQL® Databases → *Current Users* → **Change Password** → ganti `DB_PASSWORD` di `.env`.
