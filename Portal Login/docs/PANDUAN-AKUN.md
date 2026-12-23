# Panduan Akun Van Damik OS

Untuk Owner dan Admin. Semua login lewat **https://vandamik.lnyk.my.id**. Satu kali masuk sudah cukup untuk POS dan Inventory.

## 1. Membuat akun Owner (sekali saja)

1. Buka link penyiapan Owner yang Anda terima. Link berlaku 48 jam dan hanya bisa dipakai sekali.
2. Isi email, nama lengkap, dan password, lalu tekan **Buat akun Owner**.
3. Anda langsung masuk ke dashboard.

Siapa pun yang membuka link itu lebih dulu akan menjadi Owner. Jadi pakai segera, dan jangan dibagikan.

## 2. Menambah karyawan

1. Menu **Manajemen Pengguna** → **Undang Pengguna**.
2. Isi email, nama, jabatan, dan role:
   - **Staff:** hanya membuka aplikasi yang dicentang.
   - **Admin:** juga bisa mengelola Staff.
3. Centang aplikasinya, misalnya POS untuk kasir, atau Inventory untuk staf pembelian.
4. Tekan **Buat Undangan**. Kotak hijau berisi link aktivasi akan muncul.
   - Tekan **Kirim via WhatsApp** atau **Salin Link**.
   - Link juga dikirim ke email karyawan. Minta mereka memeriksa folder Spam.
5. Karyawan membuka link itu, membuat password sendiri, lalu langsung masuk. Link berlaku 7 hari.

Link hanya tampil sekali. Jika hilang, buka detail pengguna lalu tekan **Buat Link Aktivasi Baru**. Link lama otomatis tidak berlaku.

## 3. Karyawan lupa password

- **Cara 1:** karyawan menekan **Lupa password?** di halaman masuk, lalu membuka link dari email (berlaku 1 jam).
- **Cara 2:** Owner atau Admin membuka detail pengguna, menekan **Buat Link Reset Password**, lalu mengirimkannya lewat WhatsApp (berlaku 24 jam).

Setelah password diganti, semua perangkat lama karyawan itu otomatis keluar.

## 4. Karyawan berhenti atau HP hilang

| Situasi | Langkah di detail pengguna |
|---|---|
| Berhenti bekerja | **Nonaktifkan Pengguna**: langsung keluar dari Portal, POS, dan Inventory di semua perangkat. Riwayat transaksinya tetap tersimpan |
| Berhenti seterusnya | **Hapus Pengguna**. Akun hilang dari daftar, riwayat kerjanya tetap ada |
| HP hilang atau dipinjam orang | **Keluarkan dari Semua Perangkat**: harus masuk lagi, password tetap sama |

## 5. Cabang

- **Cabang → Ubah**: nama, telepon, lokasi, dan jam toko. Lokasi boleh berupa alamat biasa atau link Google Maps.
- **Tutup toko boleh dimulai pukul** menentukan kapan laporan tutup toko dan tutup kasir bisa dibuka. Kalau dikosongkan, boleh kapan saja.
- **Tambah Cabang** membuat cabang baru dengan stok kosong dan saldo Cashflow sendiri. Menu, bahan, dan supplier langsung sama.
- Tempatkan karyawan di **Pengguna → pilih orangnya → Cabang**. Karyawan hanya melihat data cabangnya.

## 6. Keamanan

- **Password:** minimal 8 karakter. Paling mudah dan aman: gabungan beberapa kata, misalnya "roti bakar pagi 25". Password yang terlalu umum ditolak.
- **Salah password:** setelah 10 kali salah, akun dikunci 15 menit.
- **Lama sesi:** sesi berakhir bila tidak dipakai 7 hari, dan paling lama 30 hari. Setelah itu masuk lagi.
- **Penyimpanan password:** tidak ada yang bisa melihat password karyawan, termasuk Owner. Yang bisa dilakukan hanya membuat link reset.
- **Log Aktivitas:** mencatat siapa masuk, siapa mengundang, perubahan hak akses, dan percobaan password salah.
