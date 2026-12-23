# Van Damik Stock Input

Aplikasi stok untuk karyawan, dibuat untuk HP. Login dan hak akses dari **Portal Login** (modul `stock_input`). Stok resmi tetap satu, yaitu di **Inventory & Purchase**.

| Menu | Gunanya |
|---|---|
| **Barang Datang** | Mencocokkan barang yang datang dengan pesanan: sesuai, kurang, lebih, rusak, atau tidak datang. Yang rusak wajib difoto |
| **Hitung Stok** | Menulis jumlah barang yang ada sekarang. Angka tersimpan sendiri |
| **Lapor Stok** | Melaporkan barang habis, hampir habis, atau rusak, dengan foto |
| **Periksa** (Owner/Admin) | Menyetujui atau meminta cek ulang |

## Prinsip

- **Stok tidak berubah sendiri.** Barang datang dan hasil hitung baru mengubah stok setelah Owner/Admin menyetujui.
  - Barang datang dicatat sebagai penerimaan resmi lewat kode Inventory sendiri.
  - Hasil hitung dicatat sebagai penyesuaian (`inventory_adjustments`), hanya untuk baris yang dipilih.
- **Barang rusak = Food Waste.** Jumlah rusak wajib diisi. Nilainya (dari harga beli) masuk Cashflow satu kali. Koreksi dan pembatalan mengubah catatan yang sama. Stok tidak berubah sampai hitungan berikutnya.
- **Per cabang.** Karyawan hanya melihat barang cabangnya: [../shared/CABANG.md](../shared/CABANG.md).
- **Hitung buta.** Karyawan tidak melihat stok sistem, selisih, atau harga.
- **Foto dikirim begitu diambil**, sambil karyawan melanjutkan isian. Yang gagal bisa dicoba lagi; foto yang sama tidak tersimpan dua kali. Tombol Kirim menunggu sampai semua foto selesai.
- **Foto langsung dari kamera**, layar penuh, dengan nama, jam, dan tempat tercetak di foto.
- **Tidak hilang.** Isian disimpan di HP dan di server, jadi aman kalau halaman tertutup mendadak.
- Kalau orangnya terdaftar sebagai karyawan, hitung stok baru bisa dilakukan setelah absen masuk.

## Peran

| Role | Izin |
|---|---|
| owner, admin | semua: memeriksa, memilih barang yang dihitung, aturan, riwayat |
| staff | cek barang datang, hitung stok, lapor |

## Struktur

```
public/          document root: index.php (halaman + CSP), api.php, assets/ (tanpa build)
src/App.php      route API
src/Domain/      Deliveries, Counts, Reports, CheckItems, Photos, Settings, Activity
src/Core/Schema  memasang tabel stockin_* otomatis
tests/           integration.php (bersama kode Inventory yang asli)
```

Pemasangan: [docs/DEPLOY-CPANEL.md](docs/DEPLOY-CPANEL.md). Cara pakai untuk karyawan ada di aplikasi **Panduan**, topik "Stok barang".

## Pengujian

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
```
