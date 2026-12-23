# Arsitektur Van Damik OS Portal

> **Dokumen lama — tidak berlaku lagi sejak 5 November 2026.** Login kini dikelola Portal sendiri (tanpa Clerk), dan frontend berjalan di cPanel (`portal-web/`). Lihat `MIGRASI-CPANEL.md` dan `LOGIN-DAN-SESI.md`.

Dokumen ini menjelaskan bagaimana bagian-bagian portal saling terhubung, dengan bahasa sesederhana mungkin.

## Gambaran besar

```
  Browser karyawan (HP / laptop)
        │  https://portal.domainanda.com
        ▼
┌──────────────────────────────┐        ┌─────────────────────────┐
│  PORTAL (Next.js di Vercel)  │◄──────►│  CLERK                  │
│  • halaman login & dashboard │  login │  • email & password     │
│  • tidak menyimpan password  │  sesi  │  • sesi & keamanan login│
└──────────────┬───────────────┘        └─────────────────────────┘
               │ panggilan server-ke-server (HTTPS) + token sesi Clerk
               ▼
┌──────────────────────────────┐  sama-sama di server cPanel
│  API (PHP, folder cpanel-api)│───────────────┐
│  https://api.domainanda.com  │               ▼
│  • cek token sesi            │     ┌───────────────────┐
│  • cek role & hak akses      │     │  MySQL / MariaDB  │
│  • catat log aktivitas       │     │  (localhost)      │
└──────────────────────────────┘     └───────────────────┘

  Opsional:  Redis (Upstash) → cache singkat & rate limit di sisi Vercel
             Cloudflare      → DNS, SSL, perlindungan domain API
```

## Kenapa ada "API" di cPanel? (keputusan paling penting)

Portal berjalan di **Vercel**, database berada di **cPanel**. Ada dua cara menghubungkannya:

| Cara | Masalah di shared hosting |
|---|---|
| Vercel langsung konek ke MySQL cPanel (Remote MySQL) | Vercel tidak punya alamat IP tetap, sehingga Remote MySQL harus dibuka untuk **semua IP** (`%`) — database terekspos ke internet. Shared hosting juga membatasi jumlah koneksi; Vercel bisa membuka banyak koneksi sekaligus dan memicu error "Too many connections". SSL MySQL di shared hosting sering tidak tersedia. |
| **Vercel → API PHP kecil di cPanel → MySQL lokal** ✅ | Database **tidak pernah dibuka ke internet** (API terhubung lewat `localhost`). PHP pasti tersedia di semua cPanel. Satu panggilan HTTPS per halaman, cepat. |

Karena itu dipilih cara kedua. Folder `cpanel-api/` berisi API tersebut: PHP murni, **tanpa library tambahan**, cukup diunggah lewat File Manager.

## Alur login

1. Pengguna membuka portal → `proxy.ts` (penjaga pintu Next.js) memeriksa sesi Clerk. Belum login → diarahkan ke `/masuk`.
2. Form login portal mengirim email & password **langsung ke Clerk** (bukan ke server kita). Password tidak pernah melewati atau disimpan oleh portal/API/database.
3. Jika Clerk meminta verifikasi tambahan (perangkat baru), portal menampilkan kolom kode 6 digit dari email.
4. Setelah berhasil, Clerk memberi **token sesi** yang berlaku 60 detik dan diperbarui otomatis.

### Catatan: Clerk di domain `vercel.app` (mode proxy)

Clerk menganggap `*.vercel.app` sebagai *provider domain*: Anda tidak bisa membuat record DNS untuk `clerk.van-damik-os.vercel.app`. Karena itu instance Production-nya berjalan dalam mode **proxy**: browser berbicara ke Clerk lewat alamat portal sendiri (`https://van-damik-os.vercel.app/__clerk/...`), dan `proxy.ts` meneruskannya ke Clerk. SDK Clerk mengaktifkannya otomatis (butuh kunci `pk_live_` dan build di Vercel Production), dan `proxy.ts` memastikan path `/__clerk/*` selalu diproses. Tidak ada pengaturan manual.

Akibat bagi API PHP: penerbit token (`iss`) pada mode ini bisa berupa alamat proxy, bukan alamat yang terkandung di publishable key. API menerima daftar penerbit dan, bila token yang **tanda tangannya sah** membawa penerbit yang belum dikenal, menanyakan Clerk (`GET /v1/domains`, hasil di-cache 6 jam) sebelum menolak. Pengaturan manual tidak diperlukan; `CLERK_ISSUER` (opsional) hanya untuk mengunci penerbit secara ketat.

Konsekuensi: satu instance Clerk Production hanya melayani satu domain. Pindah ke domain sendiri berarti membuat instance Clerk baru (lihat PANDUAN-SETUP bagian G dan H).

## Alur setiap halaman portal

1. Server portal mengambil token sesi pengguna, lalu memanggil API `GET /v1/me`.
2. API memverifikasi token: tanda tangan digital (RS256), masa berlaku, penerbit (*issuer*), dan situs asal (*authorized party*).
3. API membaca **role dan hak akses langsung dari database** — tidak pernah dari data yang dikirim browser.
4. Pengguna nonaktif / tidak terdaftar langsung ditolak dengan pesan yang jelas.

## Alur "Buka Aplikasi"

Tombol kartu aplikasi mengarah ke `/buka/<kode-aplikasi>` (bukan langsung ke URL aplikasi). Rute ini **bertanya ulang ke API** apakah pengguna masih berhak — tanpa cache. Jadi izin yang dicabut admin berlaku pada **klik berikutnya**, bukan hanya menyembunyikan kartu.

> Penting: aplikasi tujuan (POS, Cashflow, dst.) tetap wajib memeriksa akses sendiri, karena orang bisa saja menyimpan link langsungnya. Lihat [INTEGRASI-MODUL.md](INTEGRASI-MODUL.md).

## Lapisan keamanan

| Lapisan | Perlindungan |
|---|---|
| Clerk | Password, sesi, penguncian akun setelah salah password berulang, deteksi password bocor, verifikasi perangkat baru. Pendaftaran publik ditutup (hanya undangan). |
| Proxy portal (`src/proxy.ts`) | Halaman portal tidak bisa dibuka tanpa login. Hanya menerima token yang dibuat untuk alamat portal sendiri. |
| API PHP | Verifikasi token lengkap, aturan role (lihat di bawah), validasi input, CORS hanya untuk domain terdaftar, rate limit per IP & per pengguna, header keamanan, respons tidak pernah di-cache. |
| Database | Hanya bisa diakses dari server yang sama. Semua query memakai *prepared statement* (aman dari SQL injection). Tidak ada tabel password. |
| Log aktivitas | Mencatat login, logout, undangan, perubahan role/hak akses/modul, penonaktifan. Kata sandi, token, dan kunci rahasia otomatis dibuang dari log. |

### Aturan role

- **Owner**: akses penuh ke semua aplikasi. Tidak bisa kehilangan akses lewat saklar per aplikasi. Harus selalu ada minimal satu Owner aktif.
- **Admin**: mengelola **Staff** saja; hanya bisa memberi/mencabut aplikasi yang **ia sendiri miliki**; tidak bisa membuat Owner/Admin, mengubah Owner, atau mengubah pengaturan role. Boleh mengubah pengaturan modul hanya jika diizinkan Owner.
- **Staff**: hanya membuka aplikasi yang diberikan.
- **Siapa pun** tidak bisa mengubah role, status, atau hak akses akunnya sendiri.

Semua aturan ini ditegakkan di API (`cpanel-api/src/Domain/Policy.php`), bukan hanya disembunyikan di tampilan.

## Redis (opsional) dan cache

Redis (Upstash) dipakai **hanya** di sisi Vercel untuk:

- **Rate limit** server action portal (30 perubahan/menit/pengguna) dan tombol Buka Aplikasi (60/menit).
- **Cache singkat** (30 detik) data dashboard per sesi. Setiap perubahan pengguna, hak akses, role, atau modul menaikkan "epoch" cache sehingga **semua cache langsung kedaluwarsa**.

Pemeriksaan izin yang menentukan (membuka aplikasi, semua aksi admin) **tidak pernah memakai cache**. Tanpa Redis, portal tetap berjalan normal — setiap halaman langsung bertanya ke API, dan API tetap punya rate limit sendiri (file-based, cocok untuk satu server cPanel).

## Kecepatan

- Halaman login, lupa password, dan aktivasi **dibuat statis** sehingga tampil instan dari CDN Vercel.
- Halaman portal memakai *Partial Prerendering*: kerangka (logo, menu, skeleton) tampil instan, data pengguna menyusul.
- Logo dikirim oleh CDN Cloudinary dalam format terbaik (AVIF/WebP) sesuai ukuran tampilan.
- Satu panggilan API per halaman; API dan database berada di server yang sama.

## Daftar endpoint API

Semua endpoint (kecuali yang ditandai *publik*) wajib membawa header `Authorization: Bearer <token sesi Clerk>`.

| Metode & alamat | Fungsi | Siapa |
|---|---|---|
| `GET /v1/health` | Cek database, skema, koneksi Clerk | publik |
| `POST /v1/webhooks/clerk` | Webhook Clerk (opsional, ditandatangani Svix) | publik + tanda tangan |
| `GET /v1/me` | Profil, role, kemampuan, daftar aplikasi | semua |
| `PATCH /v1/me` | Ubah nama sendiri | semua |
| `POST /v1/me/sync` | Perbarui foto dari Clerk | semua |
| `POST /v1/me/logout` | Catat logout | semua |
| `GET /v1/me/modules/{kode}/launch` | URL aplikasi jika berhak | semua |
| `GET /v1/access/check?module={kode}` | Cek akses untuk aplikasi lain | semua |
| `GET/POST /v1/admin/users` | Daftar / undang pengguna | Owner, Admin |
| `GET/PATCH/DELETE /v1/admin/users/{id}` | Detail / ubah profil / batalkan undangan | Owner, Admin |
| `PUT /v1/admin/users/{id}/role` | Ubah role | Owner, Admin (terbatas) |
| `PUT /v1/admin/users/{id}/permissions` | Atur hak akses aplikasi | Owner, Admin (terbatas) |
| `POST /v1/admin/users/{id}/deactivate` · `/reactivate` · `/resend-invitation` | Status akun & undangan | Owner, Admin (terbatas) |
| `GET/POST /v1/admin/modules`, `PATCH/DELETE /v1/admin/modules/{kode}` | Pengaturan modul | lihat aturan role |
| `GET /v1/admin/roles`, `PUT /v1/admin/roles/{kode}` | Pengaturan role | Owner |
| `GET /v1/admin/audit-logs` | Log aktivitas | Owner, Admin |

Format respons selalu `{"ok": true, "data": …}` atau `{"ok": false, "error": {"code": "…", "message": "…"}}`.

## Struktur folder

```
Portal Login/
├── src/                     Portal Next.js (dideploy ke Vercel)
│   ├── proxy.ts             Penjaga pintu: wajib login
│   ├── app/(auth)/          /masuk, /lupa-password, /aktivasi-akun
│   ├── app/(portal)/        /dashboard, /pengguna, /modul, /log-aktivitas, /profil
│   ├── app/buka/[module]/   Peluncur aplikasi (cek izin di server)
│   ├── components/          Komponen tampilan
│   └── lib/                 Klien API, Redis, rate limit, server actions
├── cpanel-api/              API PHP (diunggah ke cPanel)
│   ├── public/              Satu-satunya folder yang boleh diakses web
│   ├── src/                 Kode API
│   ├── database/install.sql Skema + data awal (impor lewat phpMyAdmin)
│   ├── storage/             Cache & rate limit (tidak bisa diakses web)
│   └── tests/               Tes otomatis API
└── docs/                    Dokumentasi (Anda sedang membacanya)
```
