# Van Damik Karyawan

Aplikasi kerja harian karyawan Van Damik OS: **absen**, **laporan buka/tutup toko** (checklist + foto), dan **gaji** dengan bukti bayar serta slip PDF. Admin memantau semuanya dari satu dashboard. Login dan hak akses berasal dari **Portal Login** (modul `absence`). Data shift kasir dibaca dari **POS**. Hitung stok ada di aplikasi **Stock Input**; Karyawan hanya membaca apakah hitungan hari ini sudah dikirim.

| Dokumen | Isi |
|---|---|
| [docs/PANDUAN-KARYAWAN.md](docs/PANDUAN-KARYAWAN.md) | Panduan pemakaian untuk karyawan, Admin, dan Owner |
| [docs/DEPLOY-CPANEL.md](docs/DEPLOY-CPANEL.md) | Memasang dan memperbarui di cPanel |
| [docs/HASIL-PENGUJIAN.md](docs/HASIL-PENGUJIAN.md) | Hasil pengujian |

## Alur kerja harian

```
Absen masuk → Buka kasir (POS) → Laporan buka toko → Penjualan → Hitung stok (Stock Input)
→ Tutup kasir (POS) → Laporan tutup toko → Absen pulang → (akhir periode) Gaji
```

- Langkah yang wajib, dan syaratnya, diatur Admin di **Pengaturan** (bukan ditanam di kode).
- Bawaan:
  - kasir baru bisa dibuka setelah absen; laporan buka toko setelah kasir dibuka;
  - laporan tutup toko dan tutup kasir baru tersedia mulai jam yang diatur di **Portal → Cabang**;
  - absen pulang baru bisa setelah kasir ditutup dan laporan penutupan dikirim.
- Kalau ada keadaan khusus, Admin bisa memberi **izin khusus (override)**. Setiap override menyimpan siapa, kapan, alasan, dan keadaan sebelum/sesudah.

- Satu kali kerja (sesi) bisa lewat tengah malam: absen pulang pukul 00.30 tetap milik tanggal absen masuknya. Lihat [../shared/CABANG.md](../shared/CABANG.md).
- Tugas laporan bisa harian, mingguan (pilih harinya), atau bulanan (pilih tanggalnya).

## Prinsip

- **Waktu dari server.**
  - Jam absen dicatat dari jam server (UTC di database, ditampilkan dalam `APP_TIMEZONE`). Jam HP tidak dipakai.
  - Terlambat dihitung dari jadwal karyawan ditambah toleransi di Pengaturan.
- **Absen hanya di toko dan di jam kerja.**
  - Owner menentukan titik toko dan jarak paling jauh (meter). Server yang menghitung jaraknya, bukan HP.
  - Absen masuk dibuka paling cepat 60 menit sebelum jam kerja (bisa diatur).
  - Foto wajah diambil langsung dari kamera. GPS palsu di HP tidak bisa dicegah sepenuhnya; foto adalah bukti kedua.
- **Owner/Admin adalah pengelola**, bukan karyawan. Akun mereka tidak bisa absen.
- **Gaji mengikuti pengaturan Admin.**
  - Jenis gaji: bulanan / harian / per jam.
  - Lembur, tunjangan, potongan, dan potongan terlambat/tidak hadir.
  - Status gaji dibedakan: **perkiraan** (berjalan) → **final** (dikunci) → **pembayaran** (bisa sebagian, bisa dibatalkan dengan alasan).
  - Karyawan hanya bisa melihat gajinya sendiri; ini diperiksa di server.
- **Menghapus karyawan** mengetik namanya dulu, mencabut aksesnya, dan tidak menghapus riwayat absen, kasir, atau gaji.
- **Tidak ada hapus diam-diam.** Perubahan penting tercatat di Log aktivitas (`hr_audit_logs`).
- **Foto disimpan di luar folder web.**
  - Lokasinya `storage/uploads`. Foto hanya bisa dibuka lewat API oleh orang yang berhak.
  - Foto diperkecil di HP sebelum diunggah (±1600 px, JPEG).
- **Foto dikirim begitu diambil** (`shared/js/upload.js`).
  - Beberapa foto sekaligus; jumlahnya menyesuaikan kecepatan internet. Gagal karena sinyal dicoba lagi sendiri.
  - Setiap foto punya kunci (`upload_key`), jadi foto yang dikirim ulang tidak tersimpan dua kali.
  - Foto yang dikirim sebelum datanya ada (absen, bukti bayar, contoh tugas) menunggu sebagai `staged`: hanya pengirimnya yang bisa memakai, dan dihapus setelah 24 jam kalau tidak dipakai. Foto yang sudah terpakai tidak ikut terhapus.
  - Saat menekan Kirim hanya data dan nomor foto yang dikirim.
- **Absen hanya dari HP atau tablet.** Server memeriksa jenis perangkat dari browser (`src/Core/Device.php`). Ini penyaring, bukan pengaman mutlak: orang yang paham teknis bisa menyamarkan komputernya. Lokasi dan foto wajah tetap diperiksa.
- **Daftar tugas:** urutan tersimpan per cabang (`hr_checklist_order`); satu tugas bisa untuk Buka Toko, Tutup Toko, atau Keduanya (`kind = 'both'`, tetap satu data). Laporan yang sudah ada tidak berubah. **Preview** memakai tampilan yang sama dengan karyawan dan tidak mengirim apa pun.

## Peran (dari Portal, modul `absence`)

| Role | Izin |
|---|---|
| owner, admin | semua: dashboard, karyawan & jadwal, checklist, gaji, override, pengaturan, log |
| staff | absen sendiri, laporan buka/tutup toko, melihat gaji sendiri, mengunduh slip PDF |

Seseorang baru bisa absen setelah Admin menambahkannya sebagai **karyawan** (dari daftar pengguna Portal) dan mengisi jadwalnya.

## Struktur

```
public/          document root — index.php (shell + CSP), api.php, assets/ (Preact/htm tanpa build)
src/App.php      route API
src/Domain/      Attendance, Schedule, Flow (status & syarat langkah), StoreReports, Checklists, StockLink (baca Stock Input),
                 Payroll, PayslipPdf, Employees, Overrides, Dashboard, Settings, Photos, PosLink, Activity
src/Core/Pdf     penulis PDF kecil untuk slip gaji A4
src/Core/Schema  memasang/memutakhirkan tabel hr_* otomatis (juga: php cli/migrate.php)
database/install.sql   tabel hr_*
tests/           integration.php (API + DB sementara)
```

## Pengujian

```bash
DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_USER=root DB_ROOT_PASSWORD=... php tests/integration.php
# browser, satu hari kerja penuh: lihat shared/dev/e2e-hari-kerja.mjs
```
