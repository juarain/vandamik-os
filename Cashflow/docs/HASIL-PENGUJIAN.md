> Hasil terbaru (revisi 20 Desember 2026): [LAPORAN-REVISI-2026-12-20.md](../../LAPORAN-REVISI-2026-12-20.md). Di bawah ini catatan revisi sebelumnya.

# Hasil Pengujian Van Damik Cashflow

Tanggal: 16 November 2026. Status: **PASS** = diuji dan lulus, **BELUM DIUJI** = belum bisa diuji.

## Ringkasan

| Pengujian | Hasil |
|---|---|
| Integrasi API (`tests/integration.php`): Cashflow + POS + Inventory + skema Portal sungguhan, MariaDB 12.2 | **97 PASS, 0 FAIL** |
| Browser (`tests/e2e.mjs`): Microsoft Edge, 360 px & 1366 px, Owner/Admin/Staff | **30 PASS, 0 FAIL** |
| Regresi POS + Inventory (`POS/tests/integration.php`) | **233 PASS, 0 FAIL** (kode POS & Inventory tidak diubah) |
| Produksi: health, keamanan API, file terverifikasi, browser tanpa login | **PASS** (rinci di bawah) |
| Produksi dengan login Owner sungguhan dan transaksi POS sungguhan | **BELUM DIUJI** (tidak ada akun uji; data produksi tidak boleh diubah) |

## Skenario wajib

| # | Skenario | Hasil |
|---|---|---|
| 1 | Penjualan tunai POS Rp100.000 → uang masuk Rp100.000, Kas Toko +100.000; refresh berkali-kali & sinkron bersamaan tidak dobel; unique constraint menolak catatan ganda | PASS |
| 2 | QRIS: menunggu = belum dihitung; setelah dikonfirmasi masuk akun QRIS, Kas Toko tidak bertambah; QRIS dibatalkan tidak tercatat | PASS |
| 3 | Split Rp60.000 tunai + Rp40.000 QRIS → Kas +60.000, QRIS +40.000, total masuk +100.000 | PASS — **catatan:** POS saat ini belum punya split payment; diuji dengan menambah baris `pos_payments` langsung di database. Cashflow sudah memproses per baris pembayaran |
| 4 | Pembelian Rp500.000 belum dibayar → tampil "Belum dibayar", saldo & uang keluar tidak berubah | PASS |
| 5 | Pembelian Rp1.000.000: bayar 400.000 → sebagian (sisa 600.000); kirim ulang tidak dobel; lebih dari sisa ditolak; bayar 600.000 → Lunas; total keluar 1.000.000 | PASS |
| 6 | Pengeluaran manual Rp50.000 dari Kas Toko → saldo −50.000, muncul di riwayat dengan saldo setelah transaksi | PASS |
| 7 | Setoran tunai → Kas Toko berkurang, Rekening Bank bertambah, uang masuk/keluar/net tidak berubah | PASS (diuji Rp300.000 karena POS menolak setoran melebihi isi laci) |
| 8 | Void POS → koreksi uang masuk sebesar refund, terhubung ke catatan asal yang tetap ada | PASS |
| 9 | Saldo awal + masuk − keluar = saldo tampil = saldo baris terakhir riwayat, untuk setiap akun | PASS |
| 10 | Isolasi: tanpa sesi 401; tanpa akses modul 403; Staff ditolak di 11 endpoint; izin lihat-saja tidak bisa mencatat; cookie dari situs lain ditolak | PASS |

## Lainnya yang diuji

- Validasi backend (nominal > 0 dan utuh, kategori wajib & sesuai jenis, akun wajib & aktif, tanggal valid/tidak di masa depan/tidak sebelum saldo awal), peringatan saldo tidak cukup sebelum disimpan.
- Koreksi wajib alasan, tidak bisa dua kali, pindah saldo dibatalkan kedua sisinya, pembayaran pembelian yang dibatalkan mengembalikan sisa tagihan.
- Pembelian ditolak setelah dibayar → "Perlu pengembalian dana"; pengembalian tidak melebihi yang dibayar; pembelian dibatalkan sebelum dibayar tidak membuat transaksi.
- Batas hari 23:59 / 00:00 WITA, net kemarin + hari ini = net dua hari, grafik harian/mingguan/bulanan, total grafik = net periode.
- Akun & kategori: tambah, ubah, nonaktifkan, hapus hanya bila belum dipakai; akun yang dipakai integrasi POS tidak bisa dinonaktifkan.
- Log aktivitas, Reset Data (khusus Owner, ketik RESET, data POS tercatat ulang tanpa dobel).
- Membaca, membayar, sinkron, dan reset Cashflow tidak mengubah satu baris pun di tabel POS/Inventory (checksum).
- Browser: tidak ada scroll samping di 360 px pada semua halaman, 0 error JavaScript, tooltip & tabel grafik.

## Produksi (16 November 2026)

| Pemeriksaan | Hasil |
|---|---|
| `/api/health` | ok — skema `cf_2026_11_16_001`, tabel POS & Purchase terbaca |
| Smoke test sisi server di MariaDB 11.4 produksi (sinkron POS, dashboard, riwayat, pembelian, pengaturan) | PASS, 22 ms, tidak menulis data apa pun (produksi belum punya transaksi POS/pembelian) |
| 15 aset web dan 34 file PHP/SQL dibandingkan dengan salinan lokal | identik |
| Tanpa sesi: `/api/me` 401, `POST` tanpa sesi 401, cookie + Origin situs lain 403, `app-root.php`/`.htaccess`/`php.ini` 403, http → https 301 | PASS |
| Browser 360 & 1366 px tanpa login → diarahkan ke login Portal, semua aset 200, 0 error JavaScript; Portal `/buka/cashflow` meminta login | PASS |
| POS, Inventory, API Portal tetap `ok` | PASS |
| Dump database sebelum/sesudah: yang berubah hanya tabel `cashflow_*`, baris modul `cashflow`, dan 1 log audit Portal | PASS |
| Hak user database `…_vdoscf` setelah pemasangan | SELECT, INSERT, UPDATE, DELETE saja |
