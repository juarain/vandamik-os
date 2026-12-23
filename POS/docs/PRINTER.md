# Printer Thermal & Cetak QRIS

## Cara kerja (MVP)

POS mencetak lewat **dialog cetak browser** (`window.print()` di iframe tersembunyi) dengan tata letak khusus kertas **58 mm** atau **80 mm** (Backoffice → Pengaturan → Ukuran kertas). Ini bekerja dengan printer thermal apa pun yang **terpasang sebagai printer di sistem operasi** (driver USB/Bluetooth/jaringan dari pabrikan).

Yang **tidak** dilakukan: mengirim perintah ESC/POS langsung (WebUSB/Web Serial/aplikasi jembatan), membuka laci kas otomatis, memotong kertas otomatis lewat perintah. Banyak driver thermal tetap memotong kertas di akhir dokumen — tergantung pengaturan driver.

## Penyetelan yang disarankan

| Perangkat | Langkah |
|---|---|
| Windows (all-in-one touchscreen) | Pasang driver printer → Settings → Printers → printer thermal → **Printing preferences** → ukuran kertas 58/80 mm, margin 0 → jadikan **default printer**. |
| Chrome/Edge | Saat dialog cetak pertama: pilih printer thermal, **Margins: None**, matikan *Headers and footers*. Browser mengingat pilihan ini. |
| Mode kios (opsional) | Jalankan Edge/Chrome dengan `--kiosk-printing` agar struk langsung tercetak tanpa dialog (bersama *Cetak otomatis* di Pengaturan). |
| Android (tablet/HP) | Pasang aplikasi *print service* dari pabrikan printer (mis. RawBT/aplikasi resmi) → Chrome → Bagikan → Cetak. Kualitas tergantung aplikasi tersebut. |

## Fitur cetak

- **Struk**: logo POS (abu-abu agar tajam di thermal), nama & alamat usaha, nomor transaksi, waktu, kasir, produk + variasi + add-on, jumlah, harga, subtotal, diskon, total, metode bayar, uang diterima, kembalian, catatan kaki. Cetak ulang ditandai "CETAK ULANG" dan tercatat di audit log.
- **Cetak otomatis** setelah pembayaran (opsional, Pengaturan).
- **Cetak QRIS**: gambar **QRIS resmi** apa adanya + nominal yang harus dibayar **di bawahnya, terpisah** dari QR (QRIS statis tidak berisi nominal) + instruksi. Dari layar tagihan QRIS atau dari Backoffice → Metode Pembayaran (tanpa nominal, untuk ditempel di meja kasir).

## Jika butuh ESC/POS langsung (fase berikutnya)

Diperlukan salah satu: (1) printer + browser yang mendukung **Web Serial/WebUSB** (Chrome/Edge desktop, perlu izin pengguna, tidak tersedia di iOS), atau (2) **aplikasi pendamping** kecil di komputer kasir yang menerima struk lewat `localhost` dan meneruskannya ke printer. Keduanya belum termasuk MVP dan perlu diuji dengan model printer Anda.

## Status pengujian

Tata letak struk dan dialog cetak diuji di browser. **Pencetakan ke printer thermal fisik BELUM DIUJI** (tidak ada perangkat di lingkungan pengembangan) — uji dengan printer Anda sebelum dipakai.
