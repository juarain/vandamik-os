# Beberapa cabang (outlet) di Van Damik OS

Berlaku sejak 21 Desember 2026. **Wajib dibaca** sebelum mengubah kode yang membaca atau menulis data operasional.

## Yang per cabang dan yang bersama

| Per cabang (`outlet_id`) | Bersama untuk semua cabang |
|---|---|
| Stok dan batas minimum, pembelian, penerimaan, Request Order | Bahan, kategori, satuan, supplier, harga standar supplier |
| Transaksi, shift, kas laci, pengaturan struk | Produk, harga jual, resep, metode pembayaran, aturan kasir |
| Absen, jadwal, laporan buka/tutup toko, aturan & lokasi GPS | Akun dan hak akses (Portal) |
| Hitung stok, barang datang, laporan barang rusak | Panduan |
| Semua catatan Cashflow, saldo awal | Kategori uang masuk/keluar |

Nomor dokumen berurutan untuk seluruh usaha, tidak per cabang.

## Data cabang

Disimpan di Portal: `outlets` (nama, telepon, lokasi, zona waktu, jam buka, jam tutup, jam mulai bersih-bersih, batas hari kerja, status) dan `user_outlets` (siapa boleh bekerja di cabang mana). Diatur di **Portal → Cabang** dan **Portal → Pengguna**. Aplikasi lain hanya membaca, lewat `Core\Outlet` (sumber: `shared/php/Outlet.php`).

Nama usaha (**Warung Van Damik**) disimpan terpisah di `organizations`; `outlets.organization_id` menunjuk ke sana. `outlets.name` hanya berisi nama cabang, misalnya `Outlet - Buduk`. Jangan menulis nama usaha di nama cabang: kalau keduanya perlu tampil, gabungkan saat menampilkan.

## Cara kerja di kode

1. Browser mengirim header `X-Outlet: <id>` atau `all`.
2. Server memeriksa hak pengguna atas cabang itu. Pilihan dari browser tidak pernah dipercaya begitu saja.
3. Semua query memakai `Outlet::id()` (menulis) atau syarat cabang (membaca). Membuka data cabang lain lewat nomor ID menghasilkan 404.

| Keadaan | Jawaban server |
|---|---|
| Cabang bukan haknya | 403 `outlet_forbidden` |
| Belum ditempatkan di cabang mana pun | 403 `no_outlet` |
| Menulis saat memilih "Semua cabang" | 409 `outlet_required` |
| Menulis di cabang nonaktif | 409 `outlet_inactive` |

- "Semua cabang" hanya untuk Owner/Admin dengan lebih dari satu cabang, dan hanya untuk melihat.
- Karyawan yang pekerjaannya belum selesai (absen belum pulang, shift masih terbuka) tetap berada di cabang itu sampai selesai.
- Kalau hanya ada satu cabang aktif, pilihan cabang tidak tampil dan semua orang otomatis berada di sana.

## Tanggal operasional

- Batas hari kerja: **02.00** waktu cabang (`outlets.day_cutoff`). Pukul 00.00–01.59 masih milik hari sebelumnya.
- Disimpan di kolom `business_date` pada shift, transaksi, kas, absen, laporan toko, hitung stok, dan Cashflow. Jam asli tetap disimpan dalam UTC.
- Transaksi dalam satu shift mengikuti tanggal shift itu. Absen pulang mengikuti tanggal absen masuknya.
- Laporan harian memakai `business_date`, jangan memakai tanggal dari `created_at`.

## Urutan buka dan tutup

- Buka: absen masuk → buka shift kasir → laporan buka toko.
- Tutup: tutup shift kasir → laporan tutup toko → absen pulang.
- Tombol dan isi laporan tutup baru tersedia mulai `closing_start_time`. Diperiksa di server, bukan hanya di layar.

## Membuat aplikasi baru

Salin `Core/Outlet.php` lewat `node shared/sync.mjs`, beri `outlet_id` dan `business_date` pada setiap tabel operasional, lalu tambahkan uji akses silang cabang seperti di `shared/dev/e2e-cabang.mjs`.
