# Panduan Singkat — Van Damik POS

Buka dari **Portal Van Damik OS → kartu POS → Buka Aplikasi**. Kasir langsung masuk ke layar kasir.

## Kasir (layar sentuh)

1. **Absen masuk dulu** di aplikasi Karyawan, lalu **buka shift**: hitung uang di laci → ketik modal awal di keypad → **Simpan**.
2. **Pilih produk**: ketuk kartu produk. Produk tanpa pilihan langsung masuk keranjang. Produk dengan variasi/add-on membuka jendela pilihan: pilih **variasi** (wajib), **add-on** (grup bertanda merah wajib dipilih), atur **jumlah** (ketuk angkanya untuk keypad) → **Tambahkan**. Catatan khusus per item (mis. "tidak pedas") ada di tombol kecil **+ Catatan item**.
3. **Keranjang** (kanan; di HP tombol *Lihat keranjang*): ubah jumlah, ubah pilihan (ikon pensil), hapus, diskon (jika diizinkan).
4. **Jenis pesanan**: ketuk **Dine In**, **Take Away**, atau **Online Order** tepat di atas total. Pilihan terakhir tetap terpilih untuk pelanggan berikutnya.
5. **Bayar** → pilih metode (semua metode yang diaktifkan Owner tampil di sini):
   - **Tunai**: ketuk *Uang pas* atau nominal, atau ketik di keypad → kembalian tampil → **Bayar Tunai**.
   - **QRIS**: belum bisa dipakai. Akan aktif setelah usaha terhubung ke penyedia payment gateway resmi.
   - **Metode lain** (mis. Transfer Bank, Debit): petunjuk (mis. nomor rekening) tampil → pastikan uang sudah diterima → **Sudah dibayar**.
6. **Cetak struk** (jenis pesanan tercetak besar di atas) atau **Transaksi baru**.

### Stok bahan tidak mencukupi

Kasir memeriksa stok **seluruh keranjang** setiap kali item ditambah atau jumlahnya dinaikkan. Bahan yang dipakai beberapa menu (mis. Roti tawar untuk semua roti bakar) dijumlahkan.

- Jumlah porsi yang bisa dijual = bahan yang **paling membatasi**. Contoh: menu butuh Roti 1 pcs, Milo 20 g, Lunch box 1 pcs; stok Roti 20 pcs, Milo 500 g, Lunch box 15 pcs → bisa dijual **15** (Lunch box habis duluan). Pecahan dihitung tepat (Roti 1,5 pcs dengan resep 0,5 pcs = 3 porsi).
- Kartu menu yang **Habis** menulis bahan penyebabnya (mis. *Kurang: Beng Beng*). Ketuk kartunya untuk melihat setiap bahan (**Tersedia / Kurang / Habis**) dan pesannya, mis. **"Beng Beng: stok tersedia 0 pcs, kebutuhan 1 pcs."** Semua bahan yang kurang disebut, bukan hanya yang pertama.
- Kartu bertuliskan **Ditandai habis** dimatikan manual oleh Owner/Admin di **Backoffice → Produk → Tersedia dijual** (bukan karena stok).
- Jika stok berubah sesudah item masuk keranjang, saat **Bayar** muncul pesan yang sama; keranjang tetap utuh — kurangi jumlah atau hapus item, lalu bayar lagi.
- Stok hanya diubah lewat aplikasi **Inventory** (pembelian, **Stok Opname**, **Reset stok**). Perubahan langsung terbaca kasir (otomatis tiap menit dan saat layar kasir dibuka kembali).

### Kas masuk / keluar selama shift

**Menu → Kas masuk / keluar** (untuk uang tunai di luar penjualan):

1. Pilih **Pengeluaran** (mis. biaya kurir), **Pemasukan** (mis. tambahan modal), atau **Setoran** (uang laci diserahkan ke Owner/bank).
2. Pengeluaran/Pemasukan: pilih **kategori** dari daftar yang disiapkan Owner/Admin (kasir tidak bisa menambah atau mengubah kategori).
3. Ketik **nominal**, tambahkan **catatan** bila perlu → **Lanjut** → periksa → **Ya, simpan**.

Setiap catatan menyimpan jenis, kategori, nominal, catatan, waktu, dan nama kasir. Riwayatnya ada di **Menu → Riwayat kas shift ini**.

### Saldo kas & tutup shift

**Saldo kas akhir (uang di laci) = Modal awal + Penjualan tunai + Pemasukan tunai − Pengeluaran tunai − Setoran tunai** (dikurangi juga void transaksi tunai, bila ada).

Hanya pembayaran **Tunai** yang menambah saldo kas. **QRIS, Transfer Bank, Debit**, dan metode non-tunai lain tetap tercatat sebagai penjualan dan tampil terpisah (*tidak masuk laci*). **Tutup shift**: hitung uang fisik → selisih tampil otomatis → ringkasan penutupan menampilkan semua pergerakan kas per kategori.

**Kapan bisa tutup shift?** Mulai jam yang diatur di **Portal → Cabang** (kalau dikosongkan: kapan saja). Sebelum itu hanya tampil pemberitahuan. Setelah tutup shift, lanjutkan **laporan tutup toko** di aplikasi Karyawan, lalu absen pulang.

**Lewat tengah malam:** transaksi sampai pukul 01.59 masih dihitung sebagai hari sebelumnya.

**Menu kasir** juga berisi keyboard layar on/off dan tombol ke Backoffice.

## Backoffice (Owner/Admin, nyaman di HP)

- **Dashboard**: penjualan hari ini, rincian per metode bayar dan jenis pesanan, kas masuk/keluar hari ini, terlaris, stok menipis.
- **Produk** (tab **Produk · Kategori · Add-on · Resep**): harga, foto, saklar *Tersedia/Habis*, variasi & resep per variasi, grup add-on (ketuk kategori tempat grup berlaku), resep per porsi (boleh desimal 0,25 · 7,5).
- **Stok**: lihat saja (pembelian, stok opname, dan reset stok di aplikasi Inventory).
- **Transaksi**: cari, saring status/metode/jenis pesanan, detail, cetak ulang, **Void** (alasan wajib, stok dikembalikan). **Input manual** untuk pesanan yang tidak lewat layar kasir:
  - **Tanggal transaksi wajib** (otomatis hari ini, bisa diubah ke tanggal lalu, maks. 1 tahun; tidak bisa tanggal yang akan datang) dan jam opsional.
  - Transaksi tanggal lalu masuk ke laporan & rekap **pada tanggal itu**, bukan hari ini. Detail transaksi menampilkan tanggal transaksi dan waktu input sebenarnya.
  - Transaksi manual **tidak masuk kas shift** kasir mana pun (uangnya tidak lewat laci), tetapi stok tetap dipotong.
- **Shift Kasir**: tiap shift menampilkan saldo kas akhir dengan rumusnya, non-tunai terpisah, rekap per kategori, dan riwayat kas masuk/keluar (kategori, nominal, catatan, waktu, pengguna).
- **Laporan**: tab **Penjualan** (harian/mingguan/bulanan/produk/kategori/variasi/add-on/metode bayar/jenis pesanan/kasir) dan tab **Kas masuk/keluar** (total pemasukan, pengeluaran, setoran, per kategori, rincian) — keduanya bisa diunduh Excel.
- **Kategori Kas** (Owner & Admin): tambah kategori **Pengeluaran** atau **Pemasukan**, ubah nama, aktif/nonaktif dengan saklar. Kategori yang sudah dipakai tidak bisa dihapus (riwayat tetap utuh) — nonaktifkan saja; riwayat lama tetap menampilkan nama saat dicatat. Contoh bawaan: Tambahan modal, Pemasukan lainnya, Biaya kurir, Kebutuhan operasional, Pengeluaran lainnya.
- **Log Aktivitas**.
- **Pengaturan** (Owner), tiga tab:
  - **Umum** (berlaku untuk cabang yang dipilih): nama usaha, telepon, alamat, tulisan bawah struk, ukuran kertas, logo struk, cetak otomatis; aturan kasir (wajib shift, kasir boleh diskon, kasir boleh void).
  - **Metode Pembayaran**: **+ Metode** untuk menambah (nama + petunjuk opsional), pensil untuk mengubah, saklar untuk aktif/nonaktif, panah untuk urutan, **Hapus metode** di jendela ubah. **Tunai** selalu aktif dan tidak bisa diubah. **QRIS** nonaktif sampai payment gateway terhubung. Metode yang pernah dipakai disembunyikan, sehingga transaksi lama tetap menampilkan namanya.
  - **Reset Data**: pilih **Transaksi penjualan**, **Shift kasir**, dan/atau **Log aktivitas POS** → ketik **HAPUS** → **Hapus permanen**. Stok tidak dikembalikan (riwayat stok direset di Inventory). Produk, menu, resep, metode pembayaran, kategori kas, pengaturan, dan akun tidak ikut terhapus.

Pengguna dan hak akses diatur di **Portal**.
