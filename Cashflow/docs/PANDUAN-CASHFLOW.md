# Panduan Cashflow (untuk Owner & Admin)

Alamat: **https://cashflow.vandamik.lnyk.my.id** (atau dari Portal → kartu **Van Damik Cashflow**).

Cashflow menunjukkan uang yang **benar-benar** masuk dan keluar. Bukan omzet, bukan laba.

## 1. Langkah pertama (Owner, sekali saja)

1. Buka **Pengaturan → Saldo awal**.
2. Jumlahkan semua uang usaha Anda sekarang: uang laci + saldo bank + e-wallet. Tulis hasilnya.
3. Pilih tanggal mulai menghitung. Tekan **Simpan**.

Cashflow hanya punya **satu saldo**. Tidak ada pilihan rekening, jadi tidak perlu memisahkan tunai, bank, atau e-wallet.

## 2. Yang tercatat otomatis (tidak perlu diketik ulang)

| Di POS | Di Cashflow |
|---|---|
| Penjualan dibayar (tunai, metode lain) | Uang masuk |
| Barang rusak (dilaporkan di Stock Input) | **Food Waste**, lihat bagian 7 |
| Void transaksi lunas | Koreksi: uang masuk berkurang, catatan asal tetap ada |
| Kas masuk / kas keluar shift | Uang masuk / uang keluar |
| Setoran uang laci ke bank | Tidak dicatat, karena uang usaha tidak bertambah atau berkurang |
| Selisih saat tutup shift | Hanya ditampilkan untuk dicek. Bila memang uang hilang/lebih, catat sendiri |

Transaksi otomatis bertanda **POS · otomatis**. Ketuk untuk melihat transaksi POS asalnya.

## 3. Mencatat sendiri

Tekan **Catat**, lalu pilih **Uang masuk** (mis. tambahan modal) atau **Uang keluar** (mis. beli gas, listrik). Isi jumlah dan kategorinya.

Bila saldo tidak cukup, Cashflow memberi peringatan dulu. Tekan **Tetap simpan** hanya bila memang benar.

## 4. Membayar pembelian

Pembelian dari Inventory **belum** mengurangi kas sampai dibayar.
1. Buka **Pembelian**, pilih yang **Belum dibayar**.
2. Tekan **Bayar**, isi jumlahnya (boleh sebagian), lalu **Simpan**.
3. Sisa tagihan bisa dibayar nanti; statusnya menjadi **Dibayar sebagian**, lalu **Lunas**.
4. Bila supplier mengembalikan uang, tekan **Catat pengembalian dana**.

## 5. Salah catat?

Buka transaksinya → **Batalkan transaksi** → isi alasan. Catatan asli tetap tersimpan dan koreksinya tercatat atas nama Anda. Penjualan POS dibatalkan lewat **Void di POS** (Cashflow mengikutinya otomatis).

## 6. Membaca Ringkasan

| Kartu | Arti |
|---|---|
| Total Uang Masuk | Penjualan yang dibayar + pemasukan manual, dikurangi void/koreksi |
| Total Uang Keluar | Pembayaran pembelian + pengeluaran (shift & manual), dikurangi pengembalian/koreksi |
| Net Cashflow | Uang masuk − uang keluar. Minus = lebih banyak uang keluar |
| Saldo Kas Saat Ini | Semua uang usaha hari ini (tidak tergantung periode) |

Pilih periode di kotak **Hari ini** (Kemarin, 7 hari, Bulan ini, Bulan lalu, atau pilih tanggal). Grafik otomatis harian / mingguan / bulanan; tekan **Tabel** untuk melihat angkanya.

## 7. Food Waste (bahan rusak)

- Karyawan melapor barang rusak beserta jumlahnya di **Stock Input**. Nilainya dihitung otomatis dari harga beli, lalu muncul di kartu **Food Waste**.
- Food Waste **tidak mengurangi saldo**, karena uangnya sudah keluar saat bahan dibeli. Angkanya menunjukkan berapa nilai bahan yang terbuang.
- Kalau harganya belum diketahui, laporan itu tampil di Ringkasan dan menunggu Anda: Stock Input → Periksa → **Isi harga**.
- Salah lapor? Koreksi atau batalkan di Stock Input. Cashflow ikut berubah.

## 8. Beberapa cabang

Pilih cabang di bagian atas halaman. **Semua cabang** menampilkan gabungannya, tetapi untuk mencatat Anda harus memilih satu cabang dulu. Setiap cabang punya saldo awal sendiri.

## 9. Siapa boleh apa

| | Owner | Admin | Staff |
|---|---|---|---|
| Lihat ringkasan, riwayat, saldo | ✅ | ✅ | — |
| Catat, bayar pembelian, koreksi | ✅ | ✅ | — |
| Kelola kategori | ✅ | ✅ | — |
| Pengaturan & Reset Data | ✅ | — | — |

Akses aplikasi diatur di **Portal → Pengguna**.
