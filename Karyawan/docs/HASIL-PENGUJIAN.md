> Hasil terbaru (revisi 20 Desember 2026): [LAPORAN-REVISI-2026-12-20.md](../../LAPORAN-REVISI-2026-12-20.md). Di bawah ini catatan revisi sebelumnya.

# Hasil Pengujian — Van Damik Karyawan (dan revamp Desember 2026)

Status ditulis apa adanya: **PASS** (diuji dan lulus), **FAIL** (diuji dan gagal), **BELUM DIUJI**.

## 1. Pengujian otomatis di komputer (database uji, bukan production)

| Rangkaian | Hasil | Tanggal |
|---|---|---|
| Karyawan — integrasi API (`tests/integration.php`) | 121 PASS, 0 FAIL | 12 Des |
| Karyawan — browser (`tests/e2e.mjs`, 360 px & 1366 px) | 52 PASS, 0 FAIL | 18 Des (kode terakhir) |
| POS — integrasi | 233 PASS, 0 FAIL | 12 Des |
| POS/Inventory — browser (seed + flow 33 + revisi 44 + UI 121) | 198 PASS, 0 FAIL | 12 Des |
| Cashflow — integrasi | 97 PASS, 0 FAIL | 12 Des |
| Cashflow — browser | 30 PASS, 0 FAIL | 12 Des |
| Portal API — unit (termasuk 6 uji baru proxy/IP) | 92 PASS, 0 FAIL | 12 Des |
| Portal API — integrasi | 154 PASS, 0 FAIL | 12 Des |
| Portal web — tampilan baru di 360 & 1366 px (6 halaman, tanpa overflow, tanpa error JS) | PASS | 12 Des |

## 2. Skenario wajib

| Skenario | Status | Bukti |
|---|---|---|
| Karyawan terlambat | PASS | Absen lewat jadwal + toleransi diberi tanda "Terlambat … menit" (integrasi dan browser) |
| Absen masuk dua kali | PASS | Ditolak, data absen tidak berubah |
| Buka kasir dua kali / sebelum absen / sebelum laporan buka toko | PASS | POS menolak (`attendance_required`, `opening_report_required`). Shift ganda tetap ditolak seperti sebelumnya |
| Laporan stok/toko tanpa foto wajib | PASS | Laporan tidak terkirim; tugas yang kurang ditandai |
| Karyawan melihat gaji orang lain | PASS | Server menolak (403/404). `/payroll/mine` hanya berisi slip sendiri |
| Stok tidak berubah otomatis | PASS | Stok baru berubah setelah Admin menyetujui, lewat dokumen penyesuaian `PS-…`. Ditolak = stok tetap |
| Override Admin tercatat | PASS | Siapa, kapan, alasan, sebelum/sesudah tersimpan dan tampil di halaman Izin & Koreksi |
| Internet putus | PASS | Pita "Tidak ada koneksi" muncul; data tidak dianggap tersimpan; foto bisa dicoba lagi |
| Backend mati / database mati / Portal mati | PASS | Pesan jelas (503 `database_unavailable` / `portal_unavailable`); halaman tidak blank |
| Muat ulang halaman di tengah laporan | SEBAGIAN | Setiap tugas dan foto disimpan ke server saat diisi, dan laporan yang dibuka lagi menampilkan isian tersimpan (diuji). Muat ulang browser di tengah pengisian belum diuji secara langsung |
| Token/rahasia tidak muncul di log | PASS | Dicek di uji integrasi |

## 3. Production (18 Desember 2026)

| Pemeriksaan | Status |
|---|---|
| Kelima alamat (Portal, POS, Inventory, Cashflow, Karyawan) dibuka dari Vercel; `/health` semua "ok" | PASS |
| Data API tidak di-cache Vercel (`no-store`, `X-Vercel-Cache: MISS`) | PASS |
| `vercel.json` (berisi rahasia) tidak bisa dibuka dari browser | PASS |
| IP asli pengguna sampai ke backend (batas percobaan login per IP tetap per orang) | PASS |
| Login, buka POS, buka Karyawan, kirim data (POST), keluar — dengan akun uji sementara | PASS (10 dari 10 langkah) |
| Staf tanpa akses Inventory ditolak (403) | PASS |
| Situs lain tidak bisa membaca data dengan sesi pengguna (CORS + CSP) | PASS |
| Perbandingan database sebelum/sesudah: hanya tabel `modules` (aktivasi Karyawan) dan `audit_logs` yang berubah; 77 tabel lain identik | PASS |
| Alur penuh karyawan (absen → laporan → kasir → stok → tutup → pulang) **di production** | BELUM DIUJI. Belum ada karyawan terdaftar; sengaja tidak membuat transaksi uji di data asli |
| Penggajian di production | BELUM DIUJI (alasan sama) |
| Unggah foto dari HP sungguhan (kamera) | BELUM DIUJI. Diuji dengan browser desktop + file JPEG |

Akun uji sementara (`uji-vercel-…@vandamik.invalid`, role staff) dibuat dua kali untuk pemeriksaan production, lalu langsung dihapus. Pembuatan dan penghapusannya tercatat di Log Aktivitas Portal.
