# Frontend Van Damik OS di Vercel

Sejak 18 Desember 2026 tampilan (frontend) semua aplikasi disajikan dari **Vercel**. Server PHP dan database tetap di **cPanel** (Rumahweb).

## Susunan

| Alamat (dibuka pengguna) | Proyek Vercel | Backend di cPanel (tujuan proxy) |
|---|---|---|
| https://vandamik.lnyk.my.id (Portal) | `vdos-portal` | `api.vandamik.lnyk.my.id` → `/v1/...` |
| https://pos.vandamik.lnyk.my.id | `vdos-pos` | `pos-api.vandamik.lnyk.my.id` → `/api/...`, `/uploads/...` |
| https://inventory.vandamik.lnyk.my.id | `vdos-inventory` | `inventory-api.vandamik.lnyk.my.id` |
| https://cashflow.vandamik.lnyk.my.id | `vdos-cashflow` | `cashflow-api.vandamik.lnyk.my.id` |
| https://karyawan.vandamik.lnyk.my.id | `vdos-karyawan` | `karyawan-api.vandamik.lnyk.my.id` |
| https://stock.vandamik.lnyk.my.id | `vdos-stock` | `stock-api.vandamik.lnyk.my.id` |
| https://panduan.vandamik.lnyk.my.id | `vdos-panduan` | `panduan-api.vandamik.lnyk.my.id` |
| https://kontrak.vandamik.lnyk.my.id | `vdos-kontrak` | `kontrak-api.vandamik.lnyk.my.id`; `/kontrak/...` = halaman calon karyawan (`kandidat.html`) |

- Tim Vercel: `van-damik-project`, paket Hobby.
- DNS: A record `76.76.21.21`, TTL 300, di Zone Editor cPanel (zona `lnyk.my.id`).
- Subdomain `*-api` memakai folder web yang sama dengan sebelumnya (`public_html/vdos-*`).

## Cara kerja

1. Browser membuka halaman dari Vercel: `index.html` dan `assets/`. Halaman ini statis, tanpa data.
2. Panggilan data `/api/...` (Portal: `/v1/...`) diteruskan Vercel ke backend cPanel lewat jalur rahasia `/_vp/<PROXY_SECRET>/api/...`.
3. Hanya permintaan lewat jalur itu yang boleh membawa IP asli pengguna. Batas percobaan login per IP tetap bekerja.
4. Cookie sesi `vdos_session` (HttpOnly, Secure, domain `vandamik.lnyk.my.id`) ikut diteruskan apa adanya.
5. Respons API membawa `Cache-Control: no-store`, jadi Vercel **tidak** menyimpan data transaksi, absensi, atau gaji di cache.
6. Backend hanya menerima penulisan data dari alamat yang terdaftar di `FRONTEND_ORIGINS` (`.env` tiap aplikasi). Untuk Portal, alamatnya terdaftar di `ALLOWED_ORIGINS`.

## Memperbarui tampilan (setelah mengubah file di `public/assets`)

1. Unggah dulu perubahan PHP/JS/CSS ke cPanel seperti biasa. Folder web lama tetap menjadi cadangan, dan file-nya harus sama.
2. Bangun ulang. `PROXY_SECRET` ada di `.env` server (`~/vandamik-api/.env`, nilainya sama di semua aplikasi). Jangan disalin ke chat atau ke repositori.
   ```bash
   PROXY_SECRET=... node vercel-frontend/build.mjs D:/tempat-di-luar-proyek/vbuild
   ```
   Hasil build berisi `vercel.json` yang memuat rahasia. Karena itu folder hasil build **harus di luar** folder proyek, dan hanya `public/` yang disajikan.
3. Terbitkan setiap folder hasil build sebagai deployment *production* ke proyek Vercel yang sesuai: lewat Vercel CLI (`vercel deploy --prod` di folder itu) atau REST API.
4. Periksa:
   - `https://pos.vandamik.lnyk.my.id/api/health` → `"status":"ok"`.
   - Halaman terbuka tanpa error di konsol browser.

Pengaturan Portal yang ikut tertanam di halaman (`mail_enabled`) diambil dari `/v1/health` saat build. Kalau SMTP diubah, bangun ulang Portal.

## Kembali ke cPanel (rollback)

Folder web di cPanel tidak dihapus dan masih melayani aplikasi lengkap. Untuk kembali:

1. Di Zone Editor `lnyk.my.id`, ubah A record `vandamik`, `pos.vandamik`, `inventory.vandamik`, `cashflow.vandamik`, dan `karyawan.vandamik` kembali ke `202.10.43.78`.
2. Tambahkan lagi AAAA `2001:df0:27b:3::3:2262` untuk kelima nama itu.
3. Jalankan **SSL/TLS Status → Run AutoSSL**.
4. Karena TTL 300 detik, perubahan terasa dalam ±5 menit.

Salinan lengkap zona sebelum perpindahan: `D:\Bisnis\vandamik-backups\2026-12-18\dns\zone-lnyk-before-cutover.json` (format cPanel `DNS/parse_zone`).

## Catatan

- `shared/app.css` dan `shared/js/` adalah sumber bersama semua aplikasi. Ubah di sana, lalu jalankan `node shared/sync.mjs` supaya tersalin ke setiap aplikasi.

- Paket **Hobby** menurut ketentuan Vercel hanya untuk pemakaian non-komersial. Untuk usaha, sebaiknya naik ke **Pro**, atau kembali ke cPanel.
- Alamat `*.vercel.app` dari proyek ini dikunci Vercel Authentication. Hanya domain Van Damik yang terbuka untuk umum.
