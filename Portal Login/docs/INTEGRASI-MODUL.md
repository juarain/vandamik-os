# Integrasi Aplikasi Modul (POS, Inventory, Cashflow, Absence, …)

Untuk developer yang membangun aplikasi modul baru. Portal hanya **mengarahkan** pengguna yang berhak; setiap modul **wajib memeriksa akses sendiri** di server-nya, karena orang bisa menyimpan atau membagikan link langsung modul. Contoh lengkap yang sudah berjalan: `POS/src/Auth/` dan `Inventory-Purchase/src/Auth/`.

## Prinsip

1. **Satu login:** pengguna hanya masuk di Portal. Modul tidak punya halaman login, password, atau tabel pengguna.
2. **Satu sumber izin:** modul bertanya ke API Portal setiap permintaan (boleh di-cache maksimal 15–30 detik). Jangan menyalin daftar izin ke database modul.
3. **Pemeriksaan di server modul**, bukan di browser.

## Langkah menyambungkan modul baru

1. **Domain modul** harus subdomain dari domain Portal, mis. `cashflow.vandamik.lnyk.my.id`. Cookie sesi `vdos_session` hanya terkirim ke subdomain dari `SESSION_COOKIE_DOMAIN`.
2. **API Portal `.env`:** tambahkan alamat modul ke `ALLOWED_ORIGINS` dan host-nya ke `MODULE_URL_ALLOWED_HOSTS`.
3. **Portal → Pengaturan Modul:** isi URL aplikasi, status **Aktif**.
4. **Server modul,** pada setiap permintaan `/api/*`:
   - Ambil token dari cookie `vdos_session`. Bentuknya `vds_` + 43 karakter; selain itu tolak.
   - Panggil `GET {PORTAL_API_URL}/v1/access/check?module=<kode>` dengan header `Authorization: Bearer <token>`.
   - Opsional: kirim `X-VDOS-Client-IP` dan `X-VDOS-Client-UA` agar log Portal mencatat perangkat pengguna.
   - Untuk POST/PUT/PATCH/DELETE yang memakai cookie, **wajib** pastikan header `Origin` sama dengan host modul sendiri. Tanpa ini, subdomain lain di `lnyk.my.id` bisa memalsukan permintaan.
5. **Browser modul:** panggil API sendiri dengan `fetch(url, { credentials: 'same-origin' })`.
   - Bila 401: arahkan ke `{PORTAL_URL}/masuk?redirect_url=/buka/<kode>`.
   - Tombol Keluar: arahkan ke `{PORTAL_URL}/keluar`.

## Jawaban `/v1/access/check`

```json
{"ok":true,"data":{
  "allowed":true, "reason":null, "module":"pos",
  "user":{"id":12,"email":"kasir@usaha.com","full_name":"Kasir Pagi"},
  "role":{"key":"staff","name":"Staff"}
}}
```

| HTTP | `error.code` | Arti | Tindakan modul |
|---|---|---|---|
| 200, `allowed:false` | `reason: module_forbidden` | Tidak punya izin modul ini | Tampilkan "Akses ditolak" |
| 200, `allowed:false` | `reason: module_unavailable` | Modul belum diaktifkan di Portal | Tampilkan "Belum tersedia" |
| 401 | `unauthenticated`, `session_invalid`, `session_expired` | Tidak ada sesi, sudah logout, atau kedaluwarsa | Arahkan ke login Portal |
| 403 | `account_inactive` | Akun dinonaktifkan | Tampilkan pesan |
| 429 / 5xx | — | Portal sibuk atau gangguan | Coba lagi; jangan izinkan |

Bidang `capabilities` (daftar string) bisa ditambahkan Portal di masa depan untuk izin per orang. POS dan Inventory sudah membacanya, dibatasi plafon role.
