# Van Damik Panduan

Perpustakaan panduan kerja untuk karyawan: cara memakai semua aplikasi Van Damik OS, **satu langkah satu gambar**, dengan kalimat pendek. Login dan hak akses dari **Portal Login** (modul `knowledge`).

| Dokumen | Isi |
|---|---|
| [docs/DEPLOY-CPANEL.md](docs/DEPLOY-CPANEL.md) | Susunan di server, memasang, memperbarui |
| [../LAPORAN-REVISI-2026-12-20.md](../LAPORAN-REVISI-2026-12-20.md) | Hasil pengujian |

## Yang bisa dilakukan

**Karyawan**
- Memilih topik (Masuk & akun, Absen & tugas, Kasir, Stok, Belanja, …) atau mencari kata, mis. "struk".
- Membaca langkah demi langkah. Tombol yang harus ditekan dilingkari biru di gambar.
- Menekan **Dengarkan** supaya HP membacakan langkahnya.
- Menekan **Saya sudah paham** di akhir.

**Owner/Admin**
- Menulis panduan sendiri (resep, aturan toko, cara pakai mesin) dengan foto.
- Mengubah panduan bawaan, atau mengembalikannya ke isi asli.
- Menyembunyikan panduan, dan melihat siapa yang sudah atau belum paham.

## Panduan bawaan

- Isinya di `database/guides.json`; gambarnya di `public/assets/guides/`. Semua gambar diambil dari tampilan aplikasi yang sebenarnya, dengan nama dan data contoh.
- Saat aplikasi diperbarui, panduan bawaan ikut diperbarui. Panduan yang sudah diubah Admin **tidak** ditimpa.
- Kalau tampilan aplikasi berubah, buat ulang semua gambar dengan satu perintah (butuh database uji lokal, lihat `shared/dev/up.sh`):

  ```bash
  bash shared/dev/make-guides.sh
  ```

  Kalimat dan langkahnya ditulis di `shared/dev/capture-guides.mjs`.

## Struktur

```
public/          document root: index.php (halaman + CSP), api.php, assets/ (tanpa build)
src/App.php      route API
src/Domain/      Guides (daftar, baca, tulis, sinkron bawaan), Photos, Activity
src/Core/Schema  memasang tabel kb_* otomatis
database/        install.sql, guides.json
tests/           integration.php
```

## Pengujian

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
```
