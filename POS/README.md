# Van Damik POS

Kasir touchscreen + Backoffice mobile-first untuk Van Damik OS. Login & hak akses dari **Portal Login**; stok dari sumber tunggal **Inventory & Purchase** (tabel `inventory_*` di database yang sama).

| Dokumen | Isi |
|---|---|
| [docs/DEPLOY-CPANEL.md](docs/DEPLOY-CPANEL.md) | Memasang di cPanel |
| [docs/PANDUAN-KASIR.md](docs/PANDUAN-KASIR.md) | Panduan kasir & Backoffice |
| [docs/PRINTER.md](docs/PRINTER.md) | Printer thermal 58/80 mm & cetak QRIS |
| [docs/HASIL-PENGUJIAN.md](docs/HASIL-PENGUJIAN.md) | Hasil pengujian |
| [../shared/CABANG.md](../shared/CABANG.md) | Cabang, tanggal operasional, urutan buka/tutup |
| [../Inventory-Purchase/docs/KONTRAK-STOK.md](../Inventory-Purchase/docs/KONTRAK-STOK.md) | Aturan stok bersama (wajib bagi developer) |

## Fitur

Produk tanpa/dengan **variasi** (harga & BOM per variasi) · **grup add-on** (wajib/opsional, single/multiple, min/maks, batas jumlah per item) berlaku per **kategori** dengan pengecualian/penambahan per produk · **BOM desimal** tiga tingkat (produk, variasi, add-on) dengan konversi satuan sejenis · validasi stok atomik (transaksi DB + `FOR UPDATE` + idempotensi) · keranjang tidak pernah direset saat stok kurang · **Tunai** (terkunci: tidak bisa diubah, dimatikan, atau dihapus), **QRIS** (disiapkan untuk payment gateway; **nonaktif** sampai penyedia resmi terhubung, lihat `src/Domain/PaymentGateways.php`) dan **metode buatan Owner** (Transfer Bank, Debit, …: tambah/ubah/hapus/urutkan, otomatis tampil di kasir) · **jenis pesanan** Dine In / Take Away / Online Order · void dengan pembalik stok · shift kasir (modal, kas keluar, setoran, selisih) · transaksi manual · laporan + ekspor Excel · struk 58/80 mm · keypad & keyboard layar · audit log · **Reset Data** pilihan Owner (hapus permanen transaksi, shift, log).

Belum terhubung ke payment gateway mana pun: alamat webhook ada tetapi menolak semua panggilan. Tidak memakai Node.js, Composer, atau CDN.

## Struktur

```
public/          document root — index.php (shell + CSP), api.php, assets/, uploads/products/
src/App.php      route API
src/Domain/      Catalog (menu & resolusi add-on), OrderBuilder (harga + BOM), TransactionService,
                 ShiftService, MenuAdmin, StockView (read-only), PaymentMethods, ReportService, Settings, ResetService
src/Core/Schema  pemutakhiran skema otomatis untuk instalasi lama (juga: php cli/migrate.php)
src/Stock/       StockLedger — sisi POS dari kontrak stok (sale_out, sale_reversal, reservasi)
database/install.sql   tabel pos_* (impor SETELAH Inventory)
cli/             expire-reservations.php (cron opsional), migrate.php, package.php (zip unggah)
tests/           integration.php (API + konkurensi, DB sementara), migration.php (upgrade dari rilis lama),
                 e2e-seed.mjs + e2e-flow.mjs + e2e-ui.mjs (browser + audit tata letak), fake-portal.php
```

## Peran (dari Portal)

| Role Portal | Di POS | Izin bawaan |
|---|---|---|
| owner | Owner | semua, termasuk pengaturan & metode pembayaran |
| admin | Admin | kasir, semua transaksi, void, diskon, manual, produk/kategori/variasi/add-on, BOM, stok & riwayat, shift, laporan, audit |
| staff | Kasir | kasir, transaksi sendiri, lihat stok. Diskon & void hanya jika Owner mengizinkan di Pengaturan |

Semua izin diperiksa di server.

## Pengujian

```bash
# integrasi (buat & hapus database sementara; butuh ../Inventory-Purchase dan ../Portal Login)
DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
FORCE_DECIMAL_FALLBACK=1 ...   # ulangi tanpa bcmath

# upgrade dari rilis sebelumnya (install.sql di dalam zip rilis lama)
DB_HOST=... php tests/migration.php lama/van-damik-inventory.zip lama/van-damik-pos.zip

# browser (butuh server lokal Inventory :8091 & POS :8092 dengan DEV_AUTH pada database kosong, Microsoft Edge, playwright-core)
node tests/e2e-seed.mjs && node tests/e2e-flow.mjs && node tests/e2e-ui.mjs
```
