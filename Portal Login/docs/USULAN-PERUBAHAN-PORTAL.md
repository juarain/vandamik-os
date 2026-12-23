# Usulan Perubahan Portal Login

Hosting tidak punya Node.js, jadi frontend Portal dibuat ulang sebagai `portal-web/`. Pada 5 November 2026 Owner menghapus Clerk dan Vercel dan meminta semuanya murni di cPanel, sehingga `cpanel-api/` kini juga mengelola login sendiri (lihat `LOGIN-DAN-SESI.md`). Kode Next.js disimpan sebagai arsip.

## 1. Pengaturan — sudah diterapkan di server (5 Nov 2026)

| Di mana | Nilai | Status |
|---|---|---|
| `vandamik-api/.env` | `ALLOWED_ORIGINS` berisi domain Portal, POS, Inventory; `SESSION_COOKIE_DOMAIN=vandamik.lnyk.my.id` | Selesai |
| Modul **Van Damik POS** | URL `https://pos.vandamik.lnyk.my.id`, status Aktif | Selesai |
| Modul **Van Damik Purchase** | Nama "Van Damik Inventory & Purchase", URL `https://inventory.vandamik.lnyk.my.id`, status Aktif | Selesai |
| Modul **Van Damik Cashflow** | URL `https://cashflow.vandamik.lnyk.my.id`, status Aktif; host ditambahkan ke `ALLOWED_ORIGINS` dan `MODULE_URL_ALLOWED_HOSTS` (16 Nov 2026) | Selesai |
| Modul **Van Damik Stock Input** | Disarankan **Belum Tersedia**, karena fungsinya sudah tercakup Inventory | Keputusan Owner |
| Manajemen Pengguna | Beri akses POS kepada kasir/admin, Purchase kepada staff/admin pembelian | Setelah login aktif |

Cara modul memakai Portal: cookie sesi Portal → server modul meneruskannya ke `GET /v1/access/check?module=pos|purchase` (lihat `INTEGRASI-MODUL.md`). Sesi habis → modul mengarah ke `/masuk?redirect_url=/buka/<modul>`; `safeRedirectPath()` hanya menerima path di domain Portal, lalu `/buka/<modul>` memeriksa izin ulang.

## 2. Izin individual per modul (disarankan, fase berikut)

Saat ini izin di POS/Inventory diturunkan dari role Portal (Owner/Admin/Staff). Agar Owner bisa mengatur izin **per orang**:

- Tabel baru `user_module_capabilities (user_id, module_id, capability, granted_by, created_at)`.
- `GET /v1/access/check` menambahkan field `capabilities` **hanya jika** pengguna punya baris di tabel itu.
- Halaman pengguna Portal → Hak Akses Aplikasi → daftar centang per modul.

POS & Inventory **sudah membaca** field `capabilities` (dibatasi plafon role; Owner selalu penuh). Risiko: rendah-sedang. Belum dikerjakan, menunggu persetujuan Owner.

---
Backup source 5 Nov 2026: `D:\Bisnis\Van Damik OS Backup\2026-11-05\portal-login-source.zip`.
