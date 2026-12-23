# Panduan Singkat — Van Damik Inventory & Purchase

Buka aplikasi dari **Portal Van Damik OS → kartu Purchase → Buka Aplikasi**. Tidak ada login terpisah.

Menu: **Ringkasan · Request Order · Pembelian · Stok Bahan · Stok Opname** (Admin/Owner) · **Data Master · Laporan · Log Aktivitas · Pengaturan**. Di HP, menu lengkap ada di tombol **Menu** kanan bawah; tombol **+ Beli** langsung membuka Input Pembelian.

## Alur pengadaan bahan: 2 tahap

### Tahap 1 — Request Order (rencana pesan)
Untuk mencatat bahan yang **akan** dipesan ke supplier dan perkiraan biayanya.
1. **Request Order → Baru** (atau dari Ringkasan → *Segera dibeli* → **Buat Request Order**, otomatis berisi bahan yang menipis/habis).
2. Pilih **supplier** dulu. **Tambah bahan** hanya menampilkan bahan yang dijual supplier itu, dan harganya terisi sendiri dari harga standar. Isi jumlahnya. Subtotal dan **estimasi total** dihitung otomatis.
3. **Simpan Request Order**.
4. Di detail Request Order ada **Gambar untuk supplier**: gambar kotak 1:1 (1600 × 1600) berisi nomor RO, cabang, tanggal, supplier, bahan, jumlah, satuan, dan catatan — **tanpa harga**. Tekan **Unduh** atau **Bagikan** lalu kirim lewat WhatsApp. Daftar panjang dibagi jadi beberapa gambar (1/2, 2/2, …). **Buat ulang** membuat gambar dari data terbaru.

Request Order **tidak menambah stok** dan **bukan pembelian**. Statusnya **Menunggu konfirmasi** dan langsung terlihat di menu **Pembelian** (bagian atas, atau filter *Menunggu konfirmasi (Request Order)*). Selama menunggu, isinya bisa diubah atau dibatalkan (tombol ⋯).

### Tahap 2 — Input Pembelian (yang benar-benar dibeli)
1. Setelah supplier setuju, buka Request Order (dari menu Request Order atau Pembelian) → **Konfirmasi jadi pembelian**. Formulir terisi dari Request Order.
2. Sesuaikan dengan barang yang **benar-benar dibeli**: ubah jumlah, harga, atau satuan; hapus bahan yang tidak jadi dibeli; tambah bahan lain. Baris yang berbeda dari rencana ditandai "diubah", dan bahan rencana yang tidak dibeli ditampilkan.
3. (Opsional) buka **Nota, ongkir, diskon & foto**.
4. Simpan:
   - **Admin/Owner — "Simpan & masukkan ke stok"**: pembelian tersimpan dan **stok langsung bertambah sesuai jumlah yang diisi**. Jika barang belum datang semua, pilih ⋯ → **Simpan, barang belum datang**, lalu **Terima barang** saat datang.
   - **Staff — "Kirim ke Admin"**: stok bertambah setelah Admin mengonfirmasi barang diterima.

Satu Request Order hanya bisa menjadi satu pembelian: tekan dua kali, muat ulang, atau koneksi putus lalu kirim ulang tetap menghasilkan satu pembelian. Request Order lalu berstatus **Sudah diproses** dan tertaut ke pembeliannya. Di detail pembelian ada tabel **Rencana vs aktual** (lebih hemat / lebih mahal dari estimasi). Jika pembelian itu dibatalkan atau ditolak, Request Order kembali **Menunggu konfirmasi**.

Input Pembelian juga bisa langsung tanpa Request Order (tombol **+ Beli**).

## Pembelian (daftar & pemeriksaan Admin)
Saring dengan **status**: *Perlu dicek Admin, Perlu revisi, Draft, Menunggu barang datang, Selesai, Ditolak/dibatalkan*.

Admin di detail pembelian: **Terima barang** (isi jumlah yang benar-benar datang; sisanya bisa diterima nanti). Tindakan lain ada di tombol ⋯: *Setujui (barang belum datang), Kembalikan ke Staff, Tolak, Selesaikan, Batalkan*. Salah menerima? **Batalkan penerimaan ini** (alasan wajib).

Peringatan **nomor nota sudah pernah dicatat** muncul agar nota yang sama tidak diinput dua kali.

## Stok Bahan
Cari bahan, saring *Menipis/Habis/Aman* dan kategori. Detail bahan menampilkan stok sekarang, batas minimum, harga beli terakhir, dan **Riwayat stok** (setiap perubahan: jenis, tanggal, pengguna, perubahan, stok sebelum → sesudah).

## Stok Opname (Admin/Owner)
1. **Stok Opname → Hitung stok**: setiap bahan menampilkan stok sekarang.
2. Isi **Stok aktual** hasil hitung fisik — cukup untuk bahan yang dihitung.
3. **Selisih** langsung tampil (mis. stok 20, aktual 15 → **−5 pcs**).
4. **Simpan stok opname** → periksa ringkasan → **Ya, simpan**.

Setiap perubahan tercatat di **Riwayat** dan di riwayat stok bahan: tanggal, bahan, stok sebelum, stok sesudah, selisih, dan siapa yang mengubah. Satu bahan juga bisa disesuaikan dari halaman bahannya (**Sesuaikan stok**). Tidak ada lagi pilihan "tambah/kurangi": cukup isi stok aktual.

### Reset stok (Admin/Owner)
Untuk mengatur ulang stok sesuai **stok fisik sebenarnya** sekaligus (mis. awal bulan, atau saat angka stok di sistem sudah tidak sesuai):

1. **Stok Opname → Reset stok**.
2. Centang bahan yang direset (atau **Pilih semua**), isi **Stok baru** hasil hitung fisik. Kolom yang dikosongkan = **0**.
3. **Reset stok…** → periksa daftar *stok sebelum → sesudah* → isi catatan (opsional) → ketik **RESET** → **Ya, reset stok**.

Setiap bahan yang berubah tercatat sebagai **"Reset stok"** di Riwayat dan riwayat stok bahannya (stok sebelum, sesudah, waktu, pengguna), dan satu catatan di **Log Aktivitas**. Reset stok **tidak menghapus** riwayat pembelian, penjualan POS, maupun pergerakan stok sebelumnya — ia hanya menambah baris koreksi. Ketersediaan menu di kasir POS langsung mengikuti stok baru. Hak akses sama dengan stok opname (Owner; Admin bila **Admin boleh stok opname** aktif).

## Data Master (Admin/Owner)
**Bahan per supplier:** Data Master → Supplier → pilih supplier → **Tambah atau lepas bahan**, isi satuan dan harga standarnya. Request Order memakai daftar ini, jadi isi dulu untuk setiap supplier. Kalau harga standar diubah, Request Order lama tidak berubah. Karyawan tidak bisa mengubah harga standar.

Tab **Bahan Baku** (satuan dasar, batas minimum, kemasan beli, stok awal), **Supplier**, **Kategori & Satuan**. Bahan yang sudah punya riwayat hanya bisa dinonaktifkan.

## Laporan
Pembelian per supplier/bahan/hari, **Kartu Stok** (awal–masuk–keluar–akhir), **Cek Stok** (stok cocok dengan riwayatnya), unduh **Excel**.

## Pengaturan (Owner)
- Boleh beli dari toko tak terdaftar.
- Admin boleh stok opname.
- Pembelian Staff langsung masuk stok (tidak disarankan).

Pengguna dan hak akses diatur di **Portal**.

### Reset Data (Owner)
**Pengaturan → Reset data…** Pilih data yang dihapus **permanen**:

| Pilihan | Yang terhapus | Dampak |
|---|---|---|
| Request Order | Semua rencana pesan | Stok tidak berubah |
| Pembelian & penerimaan barang | Pembelian, penerimaan, riwayat status, foto nota | Stok tidak berubah; Request Order yang sudah diproses kehilangan tautannya |
| Catatan stok opname | Daftar penyesuaian | Stok tidak berubah |
| Riwayat stok | Semua pergerakan stok (Inventory & POS) | Pilih: stok **tetap** (dicatat ulang sebagai "Stok awal") atau **jadi 0**. Transaksi POS lama yang di-void setelahnya tidak mengembalikan stok |
| Log aktivitas | Catatan aktivitas | Reset itu sendiri tetap tercatat |

Ketik **HAPUS** untuk mengonfirmasi. Memilih semua menampilkan peringatan khusus. **Tidak pernah terhapus:** akun, pengaturan, bahan, supplier, kategori, satuan, menu POS. Transaksi penjualan direset di **POS → Pengaturan → Reset Data**. Unduh laporan Excel dulu bila masih dibutuhkan.
