# Tes End-to-End (browser sungguhan)

`portal.e2e.mjs` menguji portal seperti pengguna sungguhan: login gagal/berhasil, kode perangkat baru, dashboard per role, undang → aktivasi lewat link undangan Clerk, cabut izin, nonaktifkan pengguna, logout, lupa password, serta tampilan desktop/tablet/HP tanpa *horizontal scroll*. Hasil terakhir: **65 PASS, 0 FAIL**.

> Hanya untuk **instance Clerk Development** (`pk_test_`/`sk_test_`). Skrip menolak berjalan dengan kunci production, karena ia membuat pengguna dan mengganti password.

## Kebutuhan

1. Database kosong yang sudah diimpor `cpanel-api/database/install.sql`.
2. API berjalan dengan `.env` berisi kunci Clerk development yang sama, `ALLOWED_ORIGINS=http://localhost:3000`, dan `BOOTSTRAP_OWNER_EMAIL=owner+clerk_test@example.com`:
   ```bash
   cd cpanel-api && php -S 127.0.0.1:8081 -t public public/index.php
   ```
3. Portal berjalan dengan `API_BASE_URL=http://127.0.0.1:8081` dan `NEXT_PUBLIC_APP_URL=http://localhost:3000`:
   ```bash
   npm run build && npm start
   ```
4. Microsoft Edge (bawaan Windows) atau Google Chrome terpasang.

## Menjalankan

```bash
NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY=pk_test_… CLERK_SECRET_KEY=sk_test_… npm run test:e2e
```

Pilihan tambahan: `E2E_BASE_URL`, `E2E_BROWSER_CHANNEL` (`msedge` atau `chrome`), `E2E_OWNER_EMAIL`, `E2E_OWNER_PASSWORD`.

Tangkapan layar tersimpan di `test-results/e2e-shots/`.

## Catatan

- Alamat `+clerk_test` adalah alamat uji resmi Clerk: kode verifikasi selalu `424242` dan tidak ada email sungguhan yang dikirim.
- Skrip memakai *Clerk Testing Token* agar browser otomatis tidak terhenti oleh proteksi bot Clerk di instance development. Di production, proteksi bot pendaftaran dimatikan karena pendaftaran hanya lewat undangan (lihat docs/PANDUAN-SETUP.md bagian B2).
