# Kontrak Stok Van Damik OS (sumber stok tunggal)

Dokumen ini **wajib dibaca** oleh siapa pun yang membuat atau mengubah kode yang menyentuh stok — POS, Inventory & Purchase, atau modul baru di masa depan (Cashflow, dll.).

## Satu sumber, tiga tabel

Semua tabel stok dimiliki **Van Damik Inventory & Purchase** dan berada di database yang sama dengan Portal Login dan POS.

| Tabel | Isi | Siapa yang menulis |
|---|---|---|
| `inventory_items` | Master bahan baku. `id` dipakai BOM POS (`pos_recipe_items.inventory_item_id`). | Inventory (Admin) |
| `inventory_stock_balances` | **Satu baris saldo per bahan per cabang** (`outlet_id`, `item_id` → `on_hand`, `min_stock`). Satu-satunya angka stok di Van Damik OS. | Inventory & POS, hanya lewat *ledger writer* |
| `inventory_stock_movements` | **Ledger**: setiap perubahan saldo = satu baris. Tidak pernah diubah/dihapus. | Inventory & POS, hanya lewat *ledger writer* |

POS **tidak** punya tabel bahan, satuan, saldo, atau ledger sendiri. Uji otomatis memeriksa hal ini (`POS/tests/integration.php`).

Sejak 21 Des 2026 stok dipisah **per cabang**. Bahan, satuan, dan resep tetap bersama. Penulis stok selalu memakai cabang dari `Outlet::id()` atau cabang milik dokumennya (void mengikuti cabang transaksi asal). Lihat [shared/CABANG.md](../../shared/CABANG.md).

## Aturan penulisan (sama di setiap aplikasi)

Kode penulisnya: `Inventory-Purchase/src/Stock/StockLedger.php` (acuan) dan `POS/src/Stock/StockLedger.php` (sisi POS, dengan tambahan reservasi QRIS).

1. **Satu transaksi database** untuk dokumen bisnis + baris ledger + saldo. Gagal di tengah → semuanya dibatalkan.
2. **Kunci baris saldo dulu**: `SELECT … FROM inventory_stock_balances … WHERE outlet_id = … AND item_id IN (…) ORDER BY item_id FOR UPDATE`. Selalu urut `item_id` naik agar dua penulis tidak saling mengunci (deadlock). Jangan jalankan `INSERT`/`INSERT IGNORE` pada baris saldo *sebelum* `FOR UPDATE` (shared lock → deadlock).
3. **Satu baris ledger per bahan per dokumen**, `qty_change` bertanda (+ masuk / − keluar) dalam **satuan dasar** bahan, `balance_after` = saldo setelahnya.
4. **`ref_key` unik** mencegah dokumen yang sama diposting dua kali. Format:
   - `receiving:<id>:pi:<purchase_item_id>` — penerimaan barang
   - `receiving_reversal:<id>:pi:<purchase_item_id>` — batal penerimaan
   - `adjustment:<idempotency_key>` — penyesuaian stok / stok awal
   - `pos_sale:<transaction_id>:item:<inventory_item_id>` — penjualan POS
   - `pos_void:<transaction_id>:item:<inventory_item_id>` — void POS
5. **Saldo tidak boleh negatif** (dicek kode + `CHECK (on_hand >= 0)` di MariaDB 10.2+/MySQL 8.0.16+).
6. **Tidak ada UPDATE/DELETE pada ledger.** Koreksi = baris baru (`receipt_reversal`, `sale_reversal`, `adjustment_in/out`) yang merujuk baris asal lewat `reverses_movement_id` bila ada.
   **Satu-satunya pengecualian:** Owner menjalankan *Pengaturan → Reset Data → Riwayat stok* di Inventory (`ResetService`). Dalam satu transaksi: semua tautan dokumen ke ledger dilepas (`movement_id` → NULL di penerimaan, penyesuaian, dan `pos_transaction_stock_lines`), ledger dikosongkan, lalu saldo dicatat ulang sebagai baris `opening` (pilihan "stok tetap") atau dijadikan 0. Setelahnya saldo = Σ ledger tetap berlaku. Tidak ada modul lain yang boleh menghapus baris ledger.
7. Konflik kunci (deadlock 1213 / lock wait 1205) membuat seluruh unit kerja diulang otomatis (maks. 3×) oleh `Db::transaction()`.

## Jenis pergerakan

| `movement_type` | Tanda | Sumber |
|---|---|---|
| `opening` | + | Stok awal saat bahan dibuat (Inventory) |
| `purchase_in` | + | Penerimaan barang yang dikonfirmasi Admin (Inventory) |
| `receipt_reversal` | − | Batal penerimaan (Inventory) |
| `adjustment_in` / `adjustment_out` | + / − | Penyesuaian stok/stock opname, alasan wajib (Inventory) |
| `sale_out` | − | Transaksi POS lunas (tunai, atau QRIS setelah dikonfirmasi kasir) |
| `sale_reversal` | + | Void transaksi POS |

## Reservasi QRIS (POS)

`pos_stock_reservations` menahan stok sementara untuk QRIS yang menunggu pembayaran. Ini **bukan** saldo dan **bukan** ledger.

- Tersedia untuk dijual = `on_hand − Σ reservasi aktif yang belum lewat expires_at` (milik transaksi lain).
- Reservasi hanya ditulis saat memegang kunci baris saldo, jadi perhitungan selalu konsisten.
- Konfirmasi → `sale_out` + reservasi `consumed`. Batal/kedaluwarsa → `released`. Stok tidak pernah dipotong dua kali (`ref_key` unik + status transaksi dikunci `FOR UPDATE`).

## Invariant yang bisa diperiksa kapan saja

```
inventory_stock_balances.on_hand = SUM(inventory_stock_movements.qty_change)  -- per bahan per cabang
                                 = balance_after pada baris ledger terakhir bahan itu
```

Menu **Laporan → Cek Stok** di Inventory menjalankan pemeriksaan ini. Jika ada selisih: **jangan ubah database manual** — hubungi developer.

## Satuan

- Satu bahan = satu satuan dasar (`base_unit_id`). Semua saldo, ledger, dan BOM dalam satuan dasar.
- Konversi otomatis hanya antara satuan sejenis (`dimension`: mass ↔ gram, volume ↔ ml, count ↔ pcs) atau kemasan khusus bahan (`inventory_item_units`, mis. "Pack isi 20").
- Satuan dasar bahan tidak bisa diganti setelah bahan punya riwayat stok, pembelian, atau resep POS.
- Semua angka memakai `DECIMAL` (kuantitas `DECIMAL(18,4)`, faktor `DECIMAL(18,6)`, uang `DECIMAL(15,2)`) dan aritmetika desimal tepat di PHP (`Core/Decimal.php`, bcmath atau cadangan PHP murni). Tidak ada `FLOAT`.

**Laporan barang rusak** (Stock Input) tidak mengubah stok. Nilainya masuk Cashflow sebagai *Food Waste* (kerugian non-kas); stok dibetulkan oleh hitung stok berikutnya.

## Untuk modul baru

Modul baru yang perlu mengurangi/menambah stok **harus** mengikuti aturan di atas dengan `source_module` baru (ubah ENUM lewat migration), `ref_key` dengan awalan sendiri, dan uji konkurensi seperti di `POS/tests/integration.php`. Jangan membuat tabel stok sendiri.

## Stok opname (penyesuaian)

Antarmuka hanya memakai **hitung fisik**: pengguna mengisi stok aktual, server menghitung `qty_change = aktual − saldo` saat baris saldo terkunci, lalu memposting `adjustment_in/out` (dokumen `inventory_adjustments` menyimpan `qty_before`, `qty_change`, `qty_after`, pengguna). `POST /api/adjustments/batch` memproses banyak bahan dalam **satu** transaksi; bahan yang sama dengan saldo dilewati. Mode `in`/`out` lama tetap diterima API demi kompatibilitas.

## Reset stok

`POST /api/adjustments/batch` dengan `mode: "reset"` dan `confirm: "RESET"` (izin `stock.adjust`): jalur yang sama dengan stok opname, tetapi dokumen bertanda `reason_code = 'reset'` dan baris ledger `source_type = 'stock_reset'` (jenis tetap `adjustment_in/out`). **Tidak ada baris ledger yang dihapus atau diubah** — berbeda dengan *Reset Data → Riwayat stok* milik Owner. Satu catatan `stock.reset` di log audit merangkum semua bahan yang dipilih (termasuk yang tidak berubah).

**Stok opname karyawan (modul Stock Input, sejak 20 Des 2026; sebelumnya di Karyawan).** Karyawan menghitung stok fisik tanpa melihat stok sistem; laporan disimpan di `stockin_counts`/`stockin_count_lines` dan **tidak mengubah stok**. Baru saat Owner/Admin menyetujui (di Stock Input, menu Periksa), Stock Input membuat dokumen `inventory_adjustments` (nomor `PS-…` dari `inventory_sequences`, `reason_code = 'count'`) dan baris ledger `source_module = 'inventory'`, `source_type = 'stock_count'`, `ref_key = 'adjustment:stock_count:<laporan>:<bahan>'` (unik → tidak bisa terposting dua kali), dengan mengunci baris saldo `FOR UPDATE` sesuai urutan bahan dan tidak pernah membuat stok negatif. Selisih yang dipilih "Abaikan" tidak diposting. Catatan `stock.adjusted` juga ditulis ke `inventory_audit_logs`.

**Barang datang (modul Stock Input).** Karyawan mencocokkan barang dengan pesanan; hasilnya di `stockin_deliveries`/`stockin_delivery_lines` dan tidak mengubah stok. Saat Owner/Admin menyetujui, Stock Input memanggil kode Inventory sendiri (`INVENTORY_APP_PATH`) untuk membuat penerimaan resmi, sehingga harga rata-rata dan status pembelian dihitung oleh Inventory.

## Ketersediaan menu di POS (BOM)

Porsi yang bisa dijual = **min** atas setiap bahan resep dari `⌊tersedia ÷ kebutuhan per porsi⌋`, dengan `tersedia = on_hand − reservasi QRIS aktif`. Pembagian dihitung tepat dan **dipotong ke bawah** (`Decimal::floorDiv`, tidak pernah dibulatkan ke atas). Kebutuhan bahan yang sama dari variasi/produk dan add-on dijumlahkan. Layar kasir memeriksa **seluruh keranjang** (bahan bersama antar-item) sebelum item ditambahkan; server memeriksa lagi saat bayar dan menolak dengan daftar **setiap** bahan yang kurang (`insufficient_stock`, `shortages[]`).
