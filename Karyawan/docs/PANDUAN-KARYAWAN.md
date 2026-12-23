# Panduan Van Damik Karyawan

Buka aplikasi dari **Portal → Van Damik Karyawan**. Login cukup sekali di Portal. Aplikasi ini dibuat untuk HP. Versi bergambar untuk karyawan ada di aplikasi **Panduan**.

---

## A. Untuk karyawan

### Halaman "Hari Ini"

Bagian atas menampilkan:

- jam server (jam inilah yang dipakai untuk absen, bukan jam HP);
- jadwal Anda hari ini;
- daftar langkah kerja hari ini.

Setiap langkah punya tanda:

- **Selesai**: langkah sudah beres.
- **Sedang dikerjakan**: mis. laporan masih draf.
- **Menunggu**: menunggu pemeriksaan Admin.
- **Belum**: belum dikerjakan.
- **Tidak wajib**: Anda tidak bertugas untuk langkah itu hari ini.

Kalau sebuah tombol tidak bisa ditekan, alasannya tertulis di bawahnya. Contoh: *"Buka kasir dulu."*

### 1. Absen masuk

1. Datang ke toko. Tekan **Absen Masuk**.
2. Tunggu tulisan **Lokasi sesuai**. Di luar lokasi, absen ditolak.
3. Ambil foto wajah. Kamera terbuka satu layar penuh, ada tombol flash.
4. Tekan **Absen Masuk sekarang**. Jam masuk tercatat dari server.

- Absen bisa dilakukan paling cepat 1 jam sebelum jam kerja.
- Lewat dari jadwal ditambah toleransi: tercatat dengan tanda **Terlambat … menit**.
- Absen dua kali di hari yang sama ditolak.

### 2. Buka kasir (di aplikasi POS)

- Petugas kasir membuka shift di **POS** setelah absen masuk.
- Kalau POS menolak karena Anda belum absen, POS menampilkan tombol **Buka aplikasi Karyawan**.

### 3. Laporan buka toko

1. Setelah kasir dibuka, buka **Laporan Toko → Laporan Buka Toko**.
2. Kerjakan setiap tugas. Kalau ada **contoh foto**, ikuti contoh itu.
3. Tugas bertanda **Wajib foto** baru bisa dicentang setelah fotonya diunggah.
4. Foto diambil langsung dari kamera, tidak bisa dari galeri.
5. Tekan **Kirim laporan**. Kalau masih ada yang kurang, tugas itu ditandai merah dan laporan tidak terkirim.

### 4. Hitung stok (di aplikasi Stock Input)

1. Tekan **Hitung** di daftar tugas. Aplikasi Stock Input terbuka.
2. Hitung barang yang benar-benar ada, lalu tulis jumlahnya. Angka tersimpan sendiri.
3. Tekan **Kirim hitungan**. Stok baru berubah setelah Admin menyetujui.

### 5. Tutup kasir, lalu laporan tutup toko

- Keduanya baru tersedia mulai jam yang diatur Admin di **Portal → Cabang**. Sebelum itu hanya tampil pemberitahuan jamnya.
- Tutup kasir dulu di **POS**. Sesudah itu baru isi laporan tutup toko. Caranya sama dengan laporan buka toko.

### 6. Absen pulang

- Bawaan aturannya: absen pulang baru bisa setelah kasir ditutup dan, bila Anda bertugas tutup toko, hitungan stok dan laporan tutup toko sudah dikirim.
- Kalau ada keadaan khusus, minta Admin memberi izin.

- Pulang lewat tengah malam tidak masalah. Absen pulang tetap tercatat untuk hari Anda masuk.
- Lupa menyelesaikan kemarin? Selesaikan dulu pekerjaan kemarin, baru bisa absen hari ini.

### Gaji Saya

- **Perkiraan**: hitungan berjalan periode ini, dari absensi sejauh ini. Angkanya masih bisa berubah.
- **Slip gaji**: muncul setelah Admin mengesahkan. Tampil rincian pendapatan, potongan, yang sudah dibayar beserta **bukti bayarnya**, dan sisa.
- Tekan **Unduh slip (PDF)** untuk menyimpan atau mencetak slip ukuran A4.
- Anda hanya bisa melihat gaji Anda sendiri.

### Kalau internet putus

- Muncul pita **"Tidak ada koneksi internet"** di atas layar.
- Data yang belum terkirim **tidak dianggap tersimpan**. Kirim ulang setelah internet kembali.
- Foto yang gagal diunggah punya tombol **Coba lagi**.
- Jam absen selalu jam saat server menerima absen, jadi absen baru tercatat setelah terkirim.

---

## B. Untuk Admin dan Owner

### Menyiapkan karyawan (sekali di awal)

1. Pastikan orangnya sudah punya akun di **Portal → Pengguna**, dengan akses aplikasi **Karyawan**.
2. Di **Karyawan → Tambah karyawan**, pilih pengguna Portal itu. Isi juga:
   - jabatan;
   - apakah ia memegang kasir;
   - apakah ia bertugas buka toko dan/atau tutup toko.
3. Di tab **Jadwal**:
   - isi jam kerja per hari;
   - tambahkan jadwal khusus atau izin/cuti/sakit bila perlu.
4. Di tab **Gaji**, isi:
   - jenis gaji (bulanan / harian / per jam) dan nominalnya;
   - lembur (upah per jam, dihitung setelah berapa menit lewat jadwal);
   - potongan terlambat (per menit / per kejadian);
   - potongan tidak hadir;
   - tunjangan dan potongan tetap (per periode atau per hari hadir).

   Semua angka ini diisi Admin. Aplikasi tidak memakai rumus karangan sendiri.

### Karyawan berhenti

- **Nonaktifkan**: untuk sementara. Bisa diaktifkan lagi.
- **Hapus**: ketik namanya untuk memastikan. Aksesnya hilang, riwayat absen, kasir, dan gajinya tetap ada. Akun Owner, akun Anda sendiri, dan karyawan yang pekerjaannya belum selesai tidak bisa dihapus.

### Daftar tugas

- Buka **Daftar Tugas**, lalu pilih Buka toko atau Tutup toko.
- **Tugas baru**: isi nama tugas, cara mengerjakan, dan **contoh foto** (kotak 1:1, bisa digeser dan diperbesar). Semuanya sekaligus dalam satu layar.
- Nyalakan **Wajib pakai foto** kalau karyawan harus mengirim foto.
- Pilih **jadwalnya**: setiap hari, mingguan (centang harinya), bulanan (pilih tanggalnya), **setiap beberapa hari** (isi 1–365 hari dan tanggal mulai, misalnya "Setiap 3 hari" mulai hari ini), atau tanggal tertentu saja.
- Daftar Tugas menunjukkan status hari ini dan **tanggal berikutnya**. Karyawan juga melihat "Setiap 3 hari · berikutnya …" di laporannya. Tugas yang terlewat tetap muncul sekali sebagai *Terlambat* sampai dikerjakan, tidak menumpuk.
- Barang yang harus dihitung dipilih di **Stock Input → Daftar Hitung**.

### Dashboard

- Pilih tanggal untuk melihat:
  - siapa yang hadir, terlambat, belum datang, atau izin;
  - status laporan buka toko, stok, dan tutup toko;
  - status kasir.
- Ketuk nama karyawan untuk melihat harinya secara rinci dan memberi izin khusus.
- Semua angka berasal dari data nyata. Tidak ada angka contoh.

### Pemeriksaan stok

Pindah ke aplikasi **Stock Input**, menu **Periksa**.

### Absensi

- Admin bisa:
  - mencatat absen masuk/pulang atas nama karyawan (mis. HP karyawan rusak);
  - mengubah jam absen.
- Setiap koreksi **wajib** diberi alasan. Jam lama dan jam baru tercatat di log.

### Izin & Koreksi (override)

Dipakai untuk melewati syarat langkah dalam keadaan khusus. Jenis izinnya:

- **Boleh absen di luar lokasi atau di luar jam kerja.**
- **Boleh absen masuk walau sesi sebelumnya belum ditutup.**
- **Boleh isi laporan buka toko tanpa buka kasir.** Contoh: kasir sedang rusak.
- **Boleh kirim laporan yang belum lengkap.** Contoh: kamera HP rusak.
- **Boleh mulai tutup toko sebelum jamnya.** Contoh: toko tutup lebih awal karena hujan.
- **Boleh absen pulang walau tugas belum selesai.**

Ketentuan:

- Izin berlaku untuk satu karyawan, satu tanggal, dan satu jenis izin.
- Isinya: alasan, nama Admin, waktu, serta keadaan sebelum dan sesudah.
- Karyawan yang lupa absen masuk tidak memakai izin: Admin langsung mencatat absen masuknya, dengan alasan.

### Penggajian

1. **Gaji → Hitung gaji**. Pilih tanggal awal dan akhir.
2. Periksa setiap orang. Tambahkan bonus atau potongan bila perlu. Tekan **Hitung ulang** kalau absensi baru saja dikoreksi.
3. Gaji belum bisa disahkan kalau masih ada pekerjaan yang belum selesai pada periode itu.
4. **Sahkan gaji**: slip dikunci dan muncul di HP karyawan.
5. **Catat bayar**: isi jumlah, cara bayar, dan foto **bukti pembayaran**. Boleh dibayar sebagian. Pembayaran yang salah dibatalkan dengan alasan, bukan dihapus.
6. **Unduh slip (PDF)** untuk dicetak di kertas A4.

### Aturan & Lokasi

| Aturan | Bawaan |
|---|---|
| Absen hanya bisa di lokasi toko (GPS) | **Mati** sampai titik toko diatur |
| Jarak paling jauh dari toko | 100 meter |
| Absen masuk hanya di jam kerja | Ya |
| Boleh absen lebih awal | 60 menit |
| Wajib foto wajah saat absen | Ya |
| Toleransi terlambat (menit) | 0 |
| Kasir hanya bisa dibuka setelah absen masuk | Ya |
| Absen pulang hanya setelah shift kasir ditutup | Ya |
| Petugas tutup toko wajib kirim hitungan stok & laporan tutup toko sebelum absen pulang | Ya |
| Ukuran foto maksimal (MB) | 8 |

Setiap perubahan aturan tercatat di **Riwayat Aktivitas**: siapa yang mengubah, kapan, dan nilai lama → nilai baru.
