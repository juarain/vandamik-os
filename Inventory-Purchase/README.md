# Van Damik Inventory & Purchase

**Request Order** (rencana pesan + estimasi biaya) → **Input Pembelian** (yang benar-benar dibeli) → penerimaan & stok; **stok opname** (isi stok aktual, selisih otomatis); master bahan/supplier/satuan; laporan; **Reset Data** pilihan Owner.
Bagian dari **Van Damik OS**: login & hak akses dari **Portal Login**, satu sumber stok yang juga dipakai **Van Damik POS**.

**Simple. Fast. Reliable.** Mobile-first, berjalan di cPanel shared hosting tanpa Node.js, Composer, Redis, atau layanan berbayar tambahan.

| Dokumen | Isi |
|---|---|
| [docs/DEPLOY-CPANEL.md](docs/DEPLOY-CPANEL.md) | Memasang di cPanel langkah demi langkah |
| [docs/KONTRAK-STOK.md](docs/KONTRAK-STOK.md) | Aturan sumber stok tunggal (wajib bagi developer) |
| [../shared/CABANG.md](../shared/CABANG.md) | Cabang dan tanggal operasional |
| [docs/PANDUAN-PENGGUNA.md](docs/PANDUAN-PENGGUNA.md) | Panduan Staff, Admin, Owner |
| [../POS/docs/HASIL-PENGUJIAN.md](../POS/docs/HASIL-PENGUJIAN.md) | Hasil pengujian (Inventory + POS bersama) |

## Teknologi

PHP 8.1+ (tanpa library) · MySQL/MariaDB (database yang sama dengan Portal, tabel `inventory_*`) · frontend HTML + ES modules + Preact/htm 16 KB yang di-*vendor* (tanpa build, tanpa CDN) · login dari Portal (cookie sesi bersama).

## Struktur

```
public/            ← satu-satunya folder publik (document root)
  index.php        shell aplikasi + Content-Security-Policy
  api.php          front controller API (/api/*)
  assets/          CSS, JS (pages/), vendor/ (Preact, htm)
src/
  App.php          route API
  Auth/            Actor, Capabilities (peran → izin), PortalAccess (cek akses ke API Portal)
  Core/            HTTP, DB (transaksi + retry deadlock), Decimal (tanpa float), Input, Upload, Xlsx
  Domain/          MasterService, RequestOrderService, PurchaseService, StockService, ReportService, ResetService, Settings, Units
  Core/Schema      pemutakhiran skema otomatis untuk instalasi lama (juga: php cli/migrate.php)
  Stock/           StockLedger — satu-satunya jalur ubah stok (lihat KONTRAK-STOK.md)
database/install.sql   skema (impor lewat phpMyAdmin; aman diulang)
storage/           cache, log, rate limit, foto nota (tidak bisa diakses web)
cli/package.php    membuat zip siap unggah · cli/migrate.php memutakhirkan skema
tests/dev-router.php   router untuk php -S (pengembangan lokal)
```

## Autentikasi

Pengguna masuk di Portal. Portal menyimpan sesi di cookie HttpOnly `vdos_session` untuk seluruh domain Van Damik, sehingga browser ikut mengirimnya ke `/api/*` aplikasi ini → server meneruskan token itu ke `GET {PORTAL_API_URL}/v1/access/check?module=purchase` → API Portal mencari sesi di databasenya (belum keluar, belum kedaluwarsa, akun aktif) dan menjawab pengguna/role/izin. Aplikasi ini **tidak** punya tabel pengguna, password, atau sesi sendiri. Perubahan data dengan cookie hanya diterima dari halaman aplikasi ini sendiri (pemeriksaan `Origin`).

Sesi habis → diarahkan ke `PORTAL/masuk?redirect_url=/buka/purchase` → setelah login, Portal memeriksa izin lagi dan kembali ke aplikasi ini (halaman terakhir dipulihkan).

| Role Portal | Arti di sini | Izin bawaan |
|---|---|---|
| owner | Owner | semua |
| admin (dengan akses Purchase) | Admin Purchase | master, verifikasi, penerimaan, penyesuaian, laporan, audit |
| staff (dengan akses Purchase) | Staff Purchase | **input pembelian + lihat stok** saja |

Semua izin diperiksa di server (`Actor::require`). Jika Portal kelak mengirim `capabilities` per modul, nilainya dipakai (dibatasi plafon role).

## Menjalankan di komputer (developer)

```bash
# database lokal: impor Portal Login/cpanel-api/database/install.sql lalu database/install.sql
# buat file .env lokal di luar folder project, isi APP_ENV=local, DEV_AUTH=true, DB_*, PORTAL_*
INV_ENV_FILE=/path/ke/inventory-dev.env php -S 127.0.0.1:8091 -t public tests/dev-router.php
```

`DEV_AUTH` (pilih pengguna uji tanpa Portal) hanya aktif jika **semua** benar: `APP_ENV=local`, `DEV_AUTH=true`, server bawaan PHP (`php -S`), dan permintaan dari komputer itu sendiri — tidak mungkin aktif di cPanel.

Uji: lihat `POS/tests/` (integrasi API + konkurensi + E2E browser mencakup kedua aplikasi).
