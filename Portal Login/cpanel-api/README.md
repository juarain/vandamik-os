# Van Damik OS — API (cPanel)

API kecil tanpa library tambahan yang menghubungkan portal (Vercel) dengan database MySQL/MariaDB di cPanel. Cukup PHP 8.1+ dengan ekstensi bawaan `pdo_mysql`, `openssl`, `curl`, `mbstring`, `json`.

- **Pemasangan:** ikuti [../docs/PANDUAN-SETUP.md](../docs/PANDUAN-SETUP.md) bagian C.
- **Satu-satunya folder publik:** `public/` (jadikan *document root* subdomain API). Folder lain dan `.env` diblokir dari browser.
- **Database:** impor `database/install.sql` lewat phpMyAdmin (aman diulang).
- **Pengaturan:** salin `.env.example` → `.env` di folder ini.
- **Cek kesehatan:** `https://api.domainanda.com/v1/health`.
- **Tes:** `php tests/unit.php` dan `bash tests/run-integration.sh` (lihat komentar di skrip).

Struktur kode:

```
public/index.php      titik masuk (front controller)
src/App.php           rute & perakitan layanan
src/Auth/             login, sesi (cookie), link sekali pakai, password (hash)
src/Mail/             kirim email lewat SMTP akun email cPanel
src/Security/         rate limit
src/Auth/             pengenalan pengguna & penautan undangan
src/Domain/           aturan hak akses (Policy), validasi, query
src/Controllers/      endpoint
storage/              cache & rate limit (bisa ditulis PHP, tertutup dari web)
```
