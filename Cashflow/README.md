# Van Damik Cashflow

Pusat arus kas Van Damik OS: uang yang **benar-benar** masuk dan keluar, dari POS, pembayaran pembelian, dan catatan manual. Login & hak akses dari **Portal Login**; data penjualan dari **POS**; data pembelian dari **Inventory & Purchase** (database yang sama, hanya dibaca).

| Dokumen | Isi |
|---|---|
| [docs/PANDUAN-CASHFLOW.md](docs/PANDUAN-CASHFLOW.md) | Panduan pemakaian untuk Owner & Admin |
| [docs/DEPLOY-CPANEL.md](docs/DEPLOY-CPANEL.md) | Memasang di cPanel |
| [docs/HASIL-PENGUJIAN.md](docs/HASIL-PENGUJIAN.md) | Hasil pengujian |

## Prinsip

- **Arus kas ≠ omzet ≠ laba.** Penjualan baru dihitung saat dibayar; pembelian baru dihitung saat dibayar.
- **Ledger = sumber kebenaran.** Setiap pergerakan uang adalah satu baris `cashflow_entries`. Saldo = saldo awal + semua baris sejak tanggal saldo awal. **Hanya ada satu saldo** (sejak 20 Des 2026): tunai, bank, dan e-wallet digabung. Tidak ada angka saldo yang diubah langsung.
- **Tidak pernah dobel.** Setiap sumber otomatis punya `source_key` unik (`pos_payment:<id>`, `pos_void:<id>`, `pos_cash:<id>`, kunci tombol untuk pembayaran/catatan manual). Sinkron berulang atau bersamaan tidak menggandakan apa pun.
- **Tidak ada hapus diam-diam.** Kesalahan dikoreksi dengan baris pembalik (alasan + siapa + tautan ke asal).
- **POS dan Inventory tidak diubah.** Cashflow hanya membaca tabel `pos_*` dan `inventory_*`.

## Integrasi

| Dari | Menjadi |
|---|---|
| Pembayaran POS lunas (`pos_payments` confirmed) | Uang masuk. Per baris pembayaran, jadi split payment otomatis benar |
| QRIS menunggu / dibatalkan / kedaluwarsa | Tidak dicatat |
| Void transaksi lunas | Koreksi uang masuk sebesar yang dikembalikan, terhubung ke catatan penjualan |
| Kas masuk / keluar shift | Uang masuk / keluar, kategori dengan nama yang sama |
| Setoran tunai shift | Tidak dicatat (uang usaha tidak berubah) |
| Selisih tutup shift | Hanya ditampilkan untuk rekonsiliasi, tidak dicatat |
| Laporan barang rusak (Stock Input) | **Food Waste**: kerugian non-kas di baris sendiri. Saldo dan total uang keluar tidak berkurang. Dikoreksi/dibatalkan → catatannya ikut berubah |
| Pembelian (Inventory) | Tagihan. Uang keluar baru dicatat saat dibayar di Cashflow (boleh sebagian); pengembalian dana supplier = uang masuk ke kas |

Sinkronisasi POS berjalan otomatis setiap kali halaman Cashflow dibuka (tanpa cron).

Setiap catatan milik satu cabang dan satu tanggal operasional: lihat [../shared/CABANG.md](../shared/CABANG.md).

## Struktur

```
public/          document root — index.php (shell + CSP), api.php, assets/ (Preact/htm tanpa build)
src/App.php      route API
src/Domain/      Ledger (saldo & pencatatan), Sync (POS → ledger), EntryService (manual, koreksi, riwayat),
                 PurchasePayments, Dashboard, Master (kategori), Settings, ResetService
src/Core/Schema  memasang/memutakhirkan tabel cashflow_* otomatis (juga: php cli/migrate.php)
database/install.sql   tabel cashflow_*
tests/           integration.php (API + POS + Inventory sungguhan, DB sementara)
```

## Peran (dari Portal, modul `cashflow`)

| Role | Izin |
|---|---|
| owner | semua, termasuk Pengaturan integrasi & Reset Data |
| admin | lihat, catat, bayar pembelian, koreksi, kelola kategori, log aktivitas |
| staff | tidak melihat keuangan (kas shift tetap dicatat lewat POS) |

## Pengujian

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
# browser: lihat shared/dev/e2e-revisi.mjs dan shared/dev/e2e-halaman.mjs
```
