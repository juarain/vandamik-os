# Van Damik OS — Portal

Satu pintu masuk untuk seluruh aplikasi operasional Van Damik (POS, Cashflow, Purchase, Stock Input, Absence). Karyawan login sekali, lalu hanya melihat dan membuka aplikasi yang diizinkan.

**Simple to Use. Fast to Operate.**

## Isi repositori

| Folder | Isi | Dipasang di |
|---|---|---|
| `src/` | Portal Next.js 16 (login, dashboard, manajemen pengguna, modul, log, profil) | Vercel |
| `cpanel-api/` | API PHP + skema database (`database/install.sql`) | cPanel |
| `docs/` | Dokumentasi | — |
| `tests/e2e/` | Tes browser end-to-end | — |

## Mulai dari sini

1. **[docs/PANDUAN-SETUP.md](docs/PANDUAN-SETUP.md)** — langkah demi langkah memasang semuanya (untuk pemula).
2. [docs/ARSITEKTUR.md](docs/ARSITEKTUR.md) — cara kerja & keamanan.
3. [docs/DATABASE.md](docs/DATABASE.md) — struktur database.
4. [docs/INTEGRASI-MODUL.md](docs/INTEGRASI-MODUL.md) — menyambungkan aplikasi POS/Cashflow/dll.
5. [docs/HASIL-PENGUJIAN.md](docs/HASIL-PENGUJIAN.md) — hasil pengujian.

## Teknologi

**Versi yang berjalan (sejak 5 Nov 2026):** `portal-web/` (PHP + Preact, tanpa build) dan `cpanel-api/` di cPanel, dengan login sendiri — lihat `docs/MIGRASI-CPANEL.md`. Kode Next.js + Clerk di folder ini tidak dipakai lagi dan disimpan sebagai arsip.

Arsip: Next.js 16.4 (App Router, Cache Components) · TypeScript · Tailwind CSS 4 · Clerk (login) · PHP 8.1+ API · MySQL/MariaDB · Upstash Redis (opsional) · Cloudflare.

## Menjalankan di komputer (developer)

```bash
npm install
cp .env.example .env.local        # isi kunci Clerk development + API_BASE_URL
npm run dev                        # http://localhost:3000

# API (terminal lain): salin cpanel-api/.env.example → cpanel-api/.env, lalu
cd cpanel-api && php -S 127.0.0.1:8081 -t public public/index.php
```

## Perintah

| Perintah | Fungsi |
|---|---|
| `npm run dev` / `build` / `start` | Menjalankan / membangun portal |
| `npm run lint`, `npm run typecheck` | Pemeriksaan kode |
| `npm run test:api` | Unit test API (PHP) |
| `npm run test:api:integration` | Tes integrasi API dengan database sementara |
| `npm run test:e2e` | Tes browser end-to-end (lihat `tests/e2e/README.md`) |

## Keamanan singkat

- Password & sesi dikelola Clerk; tidak ada tabel password.
- Browser tidak pernah menghubungi database atau API secara langsung.
- Role dan hak akses selalu dibaca dari database oleh API, dan diperiksa ulang setiap kali aplikasi dibuka.
- File `.env` tidak ikut ke Git. Lihat `.env.example` (Vercel) dan `cpanel-api/.env.example` (cPanel).
