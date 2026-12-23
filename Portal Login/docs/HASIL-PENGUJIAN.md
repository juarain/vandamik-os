# Hasil Pengujian — 31 Oktober 2026

> **Dokumen lama — tidak berlaku lagi sejak 5 November 2026.** Login kini dikelola Portal sendiri (tanpa Clerk), dan frontend berjalan di cPanel (`portal-web/`). Lihat `MIGRASI-CPANEL.md` dan `LOGIN-DAN-SESI.md`.

Total **276 pemeriksaan otomatis** di lingkungan uji, ditambah **8 pemeriksaan pada situs live** di Vercel. Semuanya lulus pada run terakhir (kode final, setelah semua perbaikan):

| Rangkaian | Jumlah | Hasil | Apa yang diuji | Perintah |
|---|---|---|---|---|
| Unit API (PHP) | 98 | ✅ 98 PASS | Verifikasi token (termasuk penerbit mode proxy Clerk), webhook, rate limit, validasi, aturan role, router | `npm run test:api` |
| Integrasi API | 113 | ✅ 113 PASS | API sungguhan + MariaDB 10.11 sungguhan + Clerk tiruan, seluruh endpoint | `npm run test:api:integration` |
| End-to-end browser | 65 | ✅ 65 PASS | Portal (build produksi) + API + MariaDB + **Clerk sungguhan** (instance development sementara) lewat Microsoft Edge | `npm run test:e2e` |
| Situs live di Vercel | 8 | ✅ 8 PASS | Halaman login pada `van-damik-os.vercel.app` dengan Clerk **Production** sungguhan (hanya baca, tanpa akun) | lihat bagian "Verifikasi situs live" |
| TypeScript & ESLint | — | ✅ bersih | Seluruh kode portal | `npm run typecheck`, `npm run lint` |
| Build produksi | — | ✅ sukses | Next.js 16.4.3 (lokal dan di Vercel) | `npm run build` |

Lingkungan uji: Windows 10, Node.js 24, PHP 8.3, MariaDB 10.11, Microsoft Edge (headless), Clerk instance development sementara (bukan akun Anda), tanpa Redis.

## Verifikasi situs live (Vercel, 31 Oktober 2026)

Alamat: https://van-damik-os.vercel.app (Singapura, region `sin1`). Pemeriksaan hanya-baca; satu-satunya "aksi" adalah satu percobaan login dengan email palsu.

| Uji | Hasil |
|---|---|
| Clerk JS 6.41 termuat lewat proxy `/__clerk`, instance bertipe `production` | ✅ PASS |
| Semua permintaan `/__clerk/*` (script, environment, client) bernilai 200 | ✅ PASS |
| Login dengan email palsu → pesan "Email ini belum terdaftar…" (bukti panggilan Clerk lewat proxy bekerja) | ✅ PASS |
| `/masuk`, `/lupa-password`, `/aktivasi-akun` tampil; logo resmi tampil | ✅ PASS |
| Aktivasi tanpa link undangan → "Link aktivasi tidak valid" | ✅ PASS |
| `/dashboard`, `/pengguna`, `/modul`, `/log-aktivitas`, `/profil` tanpa login → dialihkan ke `/masuk` (307) | ✅ PASS |
| Header keamanan (HSTS, X-Frame-Options, CSP frame-ancestors, nosniff, Referrer-Policy, Permissions-Policy, no-store) | ✅ PASS |
| Kunci rahasia tidak muncul di file JavaScript browser (build dengan kunci test; kunci live dipasang sebagai *sensitive*) | ✅ PASS |

**Audit pengaturan instance Clerk Production Anda** (dibaca dari data publik Clerk): pendaftaran *Restricted* ✅, bot protection/CAPTCHA mati ✅, email + password ✅, username/HP mati ✅, nama tidak wajib ✅, penguncian akun 10 percobaan/60 menit ✅, cek password bocor aktif ✅, tanpa MFA. Dua catatan: kebijakan password **minimal 15 karakter** (formulir portal sudah menyesuaikan otomatis) dan **login Google masih aktif** (disarankan dimatikan, lihat PANDUAN-SETUP B4).

**Belum bisa diuji di situs live:** login sampai dashboard dengan akun sungguhan (belum ada akun Owner di instance Production dan API cPanel belum terpasang). Alur yang sama sudah diuji penuh di E2E (65 PASS) dengan instance Clerk development.

## Daftar pengujian wajib

### Authentication
| Uji | Hasil | Bukti |
|---|---|---|
| Login berhasil | ✅ PASS | E2E: Owner login lewat form portal, termasuk kode verifikasi perangkat baru dari Clerk |
| Login gagal | ✅ PASS | E2E: password salah → "Password salah…"; email tak terdaftar → pesan jelas |
| Logout berhasil | ✅ PASS | E2E: tombol Keluar → halaman login; log aktivitas mencatat logout |
| Session masih valid setelah refresh | ✅ PASS | E2E: reload dashboard tetap masuk |
| Session kedaluwarsa ditolak | ✅ PASS | Integrasi + unit: token kedaluwarsa → 401 `session_expired` |
| Dashboard tidak bisa dibuka tanpa login | ✅ PASS | E2E: `/dashboard` → dialihkan ke `/masuk`, juga setelah logout |

### Authorization
| Uji | Hasil | Bukti |
|---|---|---|
| Owner dapat membuka semua aplikasi | ✅ PASS | E2E: 5 kartu; integrasi: cek akses Owner = boleh |
| Admin mendapat akses sesuai permission | ✅ PASS (level API) | Integrasi: Admin hanya melihat aplikasi yang diberikan, tidak bisa membuat Owner/Admin, tidak bisa memberi aplikasi yang tidak ia miliki, tidak bisa mengubah Owner atau dirinya sendiri. *Tampilan menu Admin di browser belum diuji terpisah.* |
| Staff hanya melihat aplikasi yang diberikan | ✅ PASS | E2E: Staff melihat 2 kartu (POS & Stock Input) dan menu tanpa menu admin |
| Pengguna tanpa izin ditolak di backend | ✅ PASS | E2E: buka Cashflow lewat URL langsung → ditolak server; buka `/pengguna` → ditolak |
| Perubahan izin segera berlaku | ✅ PASS | E2E: Owner mencabut POS → klik POS berikutnya langsung ditolak, kartu hilang |
| Pengguna nonaktif tidak bisa mengakses sistem | ✅ PASS | E2E: dinonaktifkan → portal terblokir, login ulang ditolak; sesi Clerk dicabut (ban) |

### Security
| Uji | Hasil | Bukti |
|---|---|---|
| Tidak ada secret di frontend | ✅ PASS | Pemindaian 29 file JavaScript browser: tidak ada `sk_…`, token Redis, password DB, alamat API internal |
| Tidak ada akses database langsung dari browser | ✅ PASS | Arsitektur: database hanya diakses API lewat `localhost`; portal tidak punya kredensial database |
| API dilindungi autentikasi | ✅ PASS | Integrasi: tanpa token, token palsu, token aplikasi Clerk lain, token untuk situs lain → semua 401 |
| CORS dibatasi | ✅ PASS | Integrasi: origin tak dikenal → 403; preflight hanya untuk origin terdaftar |
| Rate limit berjalan | ✅ PASS (API) · ⏳ BELUM DIUJI (Redis) | Integrasi: token salah berulang → 429. Rate limit Redis di portal belum diuji karena belum ada layanan Redis; jalur tanpa Redis terbukti aman (portal tetap berjalan) |
| Input divalidasi | ✅ PASS | Integrasi: 422 dengan pesan per kolom; E2E: URL `http://` ditolak |
| Endpoint dilindungi dari manipulasi permission | ✅ PASS | Integrasi: role/modul/status yang disisipkan di request diabaikan; tidak bisa mengubah akun sendiri; Owner tidak bisa kehilangan akses penuh |
| Serangan token (alg none, HMAC confusion, payload diubah) | ✅ PASS | Unit test |
| Webhook palsu / diputar ulang | ✅ PASS | Unit + integrasi (tanda tangan Svix) |
| Log tidak menyimpan password/token/secret | ✅ PASS | Integrasi: pemindaian tabel `audit_logs` |
| Dependensi produksi | ✅ PASS | `npm audit --omit=dev`: 0 kerentanan (16 temuan *moderate* hanya di alat developer ESLint, tidak ikut ke server/browser) |

### UI/UX
| Uji | Hasil | Bukti |
|---|---|---|
| Tampilan desktop (1366×860) | ✅ PASS | Tangkapan layar `test-results/e2e-shots/` |
| Tampilan tablet (820×1180) | ✅ PASS | 6 halaman diperiksa |
| Tampilan smartphone (390×844) | ✅ PASS | 6 halaman + login + aktivasi + menu |
| Logo tampil dengan benar | ✅ PASS | E2E memastikan gambar logo termuat di login dan dashboard |
| Tidak ada horizontal scrolling | ✅ PASS | 15 kombinasi halaman × ukuran layar |
| Tidak ada tombol yang tidak berfungsi | ✅ PASS (yang diuji) | Login, tampil/sembunyi password, lupa password, undang, simpan modul, hak akses, nonaktif/aktifkan, menu HP, keluar. *Ganti foto dan ganti password di halaman Profil belum diuji di browser* |
| Tidak ada link aplikasi palsu | ✅ PASS | Aplikasi tanpa URL tidak punya tombol/link sama sekali |

## Belum diuji (butuh akun/lingkungan Anda)

| Item | Alasan |
|---|---|
| Login sampai dashboard di situs live (Vercel + Clerk Production) | Menunggu API cPanel dan akun Owner di Clerk Production |
| Hosting cPanel sungguhan (Apache/LiteSpeed `.htaccess`, AutoSSL) | Diuji dengan server PHP bawaan; aturan `.htaccess` mengikuti pola Laravel yang sudah berjalan di hosting Anda |
| Pengaturan Cloudflare | Konfigurasi manual di akun Anda |
| Bentuk klaim `iss` pada token Clerk Production (mode proxy) | Hanya bisa dilihat setelah login sungguhan. API menangani dua kemungkinan bentuknya (lihat bug 7), diuji dengan Clerk tiruan |
| Email undangan sungguhan | Instance uji memakai alamat `+clerk_test` yang tidak mengirim email |
| Pengiriman webhook asli dari Clerk | Logika & tanda tangan sudah diuji dengan payload bertanda tangan |
| Redis (Upstash) | Belum ada layanan Redis |
| MySQL 8 | Diuji di MariaDB 10.11 (paling umum di cPanel) |
| Ganti foto & ganti password (Profil), tampilan peran Admin di browser | Logika API-nya sudah diuji; alur Clerk-nya bawaan Clerk |

## Bug yang ditemukan pengujian dan sudah diperbaiki

1. **Semua alamat API ber-parameter (mis. `/v1/admin/users/5`) menghasilkan 404.** Pola parameter berisi `{1,31}` memotong parser router. Diperbaiki + tes regresi.
2. **Gangguan koneksi API→Clerk tampil sebagai "Sesi tidak valid".** Terjadi bila PHP hosting tidak punya daftar sertifikat CA. Sekarang dilaporkan sebagai `auth_unavailable` (503), ada opsi `CA_BUNDLE_PATH`, dan `/v1/health` menampilkan `clerk_connection`.
3. **Form kehilangan isian setelah error, lalu "Simpan" berikutnya diam-diam tidak menyimpan apa pun.** Penyebab: React 19 mereset form otomatis setelah server action. Semua form kini memakai pengiriman manual (`useFormAction`).
4. **Notifikasi "Pengaturan modul disimpan" tidak muncul.** Form dipasang ulang sebelum notifikasi tampil. Diperbaiki.
5. **Dua ikon "lihat password" di Microsoft Edge.** Ikon bawaan Edge disembunyikan.
6. **Avatar kosong saat foto belum termuat.** Inisial nama kini selalu tampil sebagai cadangan.
7. **Instance Clerk Production di domain `vercel.app` berjalan lewat proxy, dan penerbit token (`iss`) bisa berbeda dari yang ditebak.** API kini menerima daftar penerbit dan, bila perlu, menanyakan Clerk (`/v1/domains`, di-cache 6 jam) sebelum menolak. Token dengan tanda tangan salah tidak pernah memicu pertanyaan itu. Ada 13 tes baru.
8. **`proxy.ts` (penjaga login) tidak memproses path `/__clerk/*.js`.** Matcher kini menyertakan `/__clerk/(.*)`.
9. **`/api/health` portal error 500 saat kunci Clerk belum diisi.** Kini tetap menjawab, dan halaman lain menampilkan petunjuk "Portal belum dikonfigurasi".
10. **Formulir menulis "minimal 8 karakter" padahal Clerk Anda mewajibkan 15.** Batas minimal kini dibaca langsung dari Clerk.
11. **Deploy pertama gagal ("Output Directory public is empty").** Project yang dibuat lewat CLI belum bertipe Next.js; sekarang ditetapkan di `vercel.json`.

## Cara mengulang pengujian

- Unit API: `npm run test:api` (cukup PHP 8.1+).
- Integrasi API: siapkan MySQL/MariaDB lokal, lalu `DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=… npm run test:api:integration` (membuat & menghapus database sementara sendiri).
- End-to-end: lihat [tests/e2e/README.md](../tests/e2e/README.md).
