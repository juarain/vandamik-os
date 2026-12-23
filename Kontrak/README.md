# Van Damik Kontrak

Kontrak kerja dari draft sampai tanda tangan. Owner/Admin membuat kontrak, calon karyawan mengisi data dan menandatangani lewat link pribadi di HP, lalu PDF final tersimpan. Login Owner/Admin dari **Portal Login** (modul `contract`); calon karyawan tidak perlu akun.

| Dokumen | Isi |
|---|---|
| [docs/CARA-PAKAI.md](docs/CARA-PAKAI.md) | Untuk Owner dan Admin: menyiapkan, membuat kontrak, menambah cabang, mengganti tanda tangan |
| [docs/DEPLOY-CPANEL.md](docs/DEPLOY-CPANEL.md) | Susunan di server, memasang, memperbarui, backup dan pemulihan |

## Alur status

```
draft → waiting_data → data_complete → waiting_signature → completed
          (link terbit)  (data dikirim)   (naskah dibaca)     (ditandatangani)
expired    masa link habis; link baru melanjutkan dari langkah terakhir
cancelled  dibatalkan; tidak bisa dilanjutkan
```

Perpindahan status hanya terjadi di `src/Domain/Flow.php`, dalam satu transaksi, dan selalu tercatat di riwayat.

## Struktur

```
public/            document root
  index.php        halaman Owner/Admin          assets/js/main.js, assets/js/pages/
  kandidat.php     halaman calon karyawan       assets/js/kandidat/   (alamat /kontrak/<perusahaan>/<nama>)
  api.php          API
src/App.php        daftar route
src/Domain/        Contracts, Candidate, Flow, Links, Document (naskah), PdfContract, Templates, Settings,
                   Outlets, PortalOutlets, Files, Normalizer (perapian nama/alamat), Regions, Maintenance
src/Core/          Crypto (AES-256-GCM), Upload, Pdf, Schema (memasang tabel ct_* sendiri), …
database/          install.sql, templates.json (template awal), wilayah.json, logo.png
cli/               cron.php (harian), backup.php, migrate.php, package.php
tests/             unit.php, integration.php
```

## Keputusan penting

- **Cabang** adalah cabang Portal (`outlets`). Tambah, ganti nama, dan nonaktif lewat API Portal; data khusus kontrak ada di `ct_outlet_profiles`. Cabang tidak bisa dihapus.
- **Kontrak yang terbit memakai salinan** data perusahaan, cabang, logo, dan versi tanda tangan saat itu. Perubahan sesudahnya tidak mengubah kontrak lama.
- **Kode akses** ada di belakang tanda `#`, jadi tidak pernah terkirim ke server sebagai alamat dan tidak masuk log. Di database hanya ada hash dan salinan terenkripsinya.
- **File** (foto identitas, tanda tangan, PDF) dan NIK dienkripsi dengan `APP_KEY`, disimpan di luar folder web, dan hanya keluar lewat API yang memeriksa hak akses.
- **Isi kontrak** datang dari template yang bisa diubah Owner. Aplikasi tidak menambahkan atau memeriksa ketentuan apa pun di luar itu.
- Tanda tangan ini tanda tangan elektronik biasa dengan jejak bukti (waktu, IP, perangkat, kode periksa naskah). **Bukan** tanda tangan tersertifikasi.

Data wilayah: github.com/cahyadsn/wilayah (MIT), diubah menjadi `database/wilayah.json` dan `public/assets/wilayah/`.

## Pengujian

```bash
php tests/unit.php
DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
CABANG=2 bash ../shared/dev/up.sh && node ../shared/dev/e2e-kontrak.mjs     # browser: desktop, tablet, HP
```
