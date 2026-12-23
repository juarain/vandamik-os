-- =====================================================================
-- VAN DAMIK POS — skema database
--
-- Dipasang di DATABASE YANG SAMA dengan Portal Login dan Inventory & Purchase.
-- URUTAN IMPOR: 1) Portal  2) Inventory-Purchase/database/install.sql  3) file ini.
-- (Tabel POS merujuk ke inventory_items, jadi Inventory wajib diimpor lebih dulu.)
--
-- AMAN DIJALANKAN ULANG: tabel yang sudah ada tidak ditimpa, data awal tidak
-- digandakan. Kompatibel MariaDB 10.3+ / MySQL 5.7, 8.x. Semua waktu UTC.
--
-- ATURAN SUMBER STOK TUNGGAL:
--  - POS TIDAK punya tabel bahan, saldo stok, atau ledger sendiri.
--  - Resep/BOM (pos_recipe_items) merujuk langsung ke inventory_items.id,
--    dalam satuan dasar bahan tersebut (inventory_items.base_unit_id).
--  - Penjualan menulis baris sale_out ke inventory_stock_movements dan mengubah
--    inventory_stock_balances dalam transaksi database yang sama.
--  - pos_stock_reservations hanya menahan stok sementara untuk QRIS yang
--    menunggu pembayaran (ada batas waktu). Ini BUKAN saldo dan BUKAN ledger.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS pos_migrations (
  version     VARCHAR(32)  NOT NULL,
  description VARCHAR(255) NOT NULL,
  applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ katalog

CREATE TABLE IF NOT EXISTS pos_categories (
  id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(80)  NOT NULL,
  sort_order  SMALLINT     NOT NULL DEFAULT 0,
  status      ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_categories_name (name),
  KEY idx_pos_categories_sort (status, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- price dipakai hanya bila has_variants = 0. Produk bervariasi memakai harga variasi.
-- is_available = saklar "Habis" manual dari Backoffice.
CREATE TABLE IF NOT EXISTS pos_products (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_id   SMALLINT UNSIGNED NULL,
  name          VARCHAR(120)  NOT NULL,
  description   VARCHAR(500)  NULL,
  photo         VARCHAR(80)   NULL,
  sku           VARCHAR(40)   NULL,
  has_variants  TINYINT(1)    NOT NULL DEFAULT 0,
  price         DECIMAL(15,2) NULL,
  is_available  TINYINT(1)    NOT NULL DEFAULT 1,
  is_featured   TINYINT(1)    NOT NULL DEFAULT 0,
  status        ENUM('active','archived') NOT NULL DEFAULT 'active',
  sort_order    SMALLINT      NOT NULL DEFAULT 0,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_products_sku (sku),
  KEY idx_pos_products_category (category_id, status, sort_order),
  KEY idx_pos_products_name (name),
  CONSTRAINT fk_pos_products_category FOREIGN KEY (category_id) REFERENCES pos_categories (id) ON DELETE SET NULL,
  CONSTRAINT chk_pos_products_price CHECK (price IS NULL OR price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_product_variants (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id  INT UNSIGNED  NOT NULL,
  name        VARCHAR(80)   NOT NULL,
  price       DECIMAL(15,2) NOT NULL,
  sku         VARCHAR(40)   NULL,
  status      ENUM('active','inactive','archived') NOT NULL DEFAULT 'active',
  sort_order  SMALLINT      NOT NULL DEFAULT 0,
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_variants_name (product_id, name),
  UNIQUE KEY uq_pos_variants_sku (sku),
  CONSTRAINT fk_pos_variants_product FOREIGN KEY (product_id) REFERENCES pos_products (id),
  CONSTRAINT chk_pos_variants_price CHECK (price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grup add-on: selection single/multiple, wajib/opsional, min & max pilihan.
CREATE TABLE IF NOT EXISTS pos_addon_groups (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name         VARCHAR(80)  NOT NULL,
  selection    ENUM('single','multiple') NOT NULL DEFAULT 'multiple',
  is_required  TINYINT(1)   NOT NULL DEFAULT 0,
  min_select   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_select   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  status       ENUM('active','archived') NOT NULL DEFAULT 'active',
  sort_order   SMALLINT     NOT NULL DEFAULT 0,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_addon_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- max_qty = batas jumlah item add-on ini per porsi (mis. Keju ekstra maks 2).
CREATE TABLE IF NOT EXISTS pos_addons (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  group_id    INT UNSIGNED  NOT NULL,
  name        VARCHAR(80)   NOT NULL,
  price       DECIMAL(15,2) NOT NULL DEFAULT 0,
  photo       VARCHAR(80)   NULL,
  max_qty     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  status      ENUM('active','inactive','archived') NOT NULL DEFAULT 'active',
  sort_order  SMALLINT      NOT NULL DEFAULT 0,
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_addons_name (group_id, name),
  CONSTRAINT fk_pos_addons_group FOREIGN KEY (group_id) REFERENCES pos_addon_groups (id),
  CONSTRAINT chk_pos_addons CHECK (price >= 0 AND max_qty >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grup add-on yang berlaku otomatis untuk semua produk di kategori.
CREATE TABLE IF NOT EXISTS pos_category_addon_groups (
  category_id  SMALLINT UNSIGNED NOT NULL,
  group_id     INT UNSIGNED NOT NULL,
  PRIMARY KEY (category_id, group_id),
  KEY idx_pos_cag_group (group_id),
  CONSTRAINT fk_pos_cag_category FOREIGN KEY (category_id) REFERENCES pos_categories (id) ON DELETE CASCADE,
  CONSTRAINT fk_pos_cag_group FOREIGN KEY (group_id) REFERENCES pos_addon_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengecualian per produk: include = tambah grup khusus, exclude = matikan grup kategori.
CREATE TABLE IF NOT EXISTS pos_product_addon_overrides (
  product_id  INT UNSIGNED NOT NULL,
  group_id    INT UNSIGNED NOT NULL,
  mode        ENUM('include','exclude') NOT NULL,
  PRIMARY KEY (product_id, group_id),
  KEY idx_pos_pao_group (group_id),
  CONSTRAINT fk_pos_pao_product FOREIGN KEY (product_id) REFERENCES pos_products (id) ON DELETE CASCADE,
  CONSTRAINT fk_pos_pao_group FOREIGN KEY (group_id) REFERENCES pos_addon_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- BOM / resep. Tepat satu pemilik per baris: produk tanpa variasi, variasi, atau add-on.
-- qty dalam satuan dasar bahan inventory (DECIMAL, mendukung 0.25, 0.025, 7.5 ...).
-- input_unit_id/input_qty hanya mengingat bagaimana admin mengetiknya (mis. 25 gram untuk bahan ber-satuan kg).
CREATE TABLE IF NOT EXISTS pos_recipe_items (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id         INT UNSIGNED  NULL,
  variant_id         INT UNSIGNED  NULL,
  addon_id           INT UNSIGNED  NULL,
  inventory_item_id  INT UNSIGNED  NOT NULL,
  qty                DECIMAL(18,4) NOT NULL,
  input_unit_id      SMALLINT UNSIGNED NULL,
  input_qty          DECIMAL(18,4) NULL,
  created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_recipe_product (product_id, inventory_item_id),
  UNIQUE KEY uq_pos_recipe_variant (variant_id, inventory_item_id),
  UNIQUE KEY uq_pos_recipe_addon (addon_id, inventory_item_id),
  KEY idx_pos_recipe_item (inventory_item_id),
  CONSTRAINT fk_pos_recipe_product FOREIGN KEY (product_id) REFERENCES pos_products (id) ON DELETE CASCADE,
  CONSTRAINT fk_pos_recipe_variant FOREIGN KEY (variant_id) REFERENCES pos_product_variants (id) ON DELETE CASCADE,
  CONSTRAINT fk_pos_recipe_addon FOREIGN KEY (addon_id) REFERENCES pos_addons (id) ON DELETE CASCADE,
  CONSTRAINT fk_pos_recipe_inventory FOREIGN KEY (inventory_item_id) REFERENCES inventory_items (id),
  CONSTRAINT fk_pos_recipe_unit FOREIGN KEY (input_unit_id) REFERENCES inventory_units (id),
  CONSTRAINT chk_pos_recipe_owner CHECK ((product_id IS NOT NULL) + (variant_id IS NOT NULL) + (addon_id IS NOT NULL) = 1),
  CONSTRAINT chk_pos_recipe_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ pembayaran & shift

-- Metode pembayaran. 'cash' (Tunai) dan 'qris' (QRIS statis) bawaan sistem.
-- Owner dapat menambah metode lain (Transfer Bank, Debit, ...): settings.kind = "other",
-- kasir mengonfirmasi pembayaran secara manual. Metode yang sudah dipakai transaksi tidak
-- dihapus dari tabel (riwayat tetap terbaca) — ditandai settings.deleted = true.
CREATE TABLE IF NOT EXISTS pos_payment_methods (
  code        VARCHAR(16)  NOT NULL,
  name        VARCHAR(40)  NOT NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  SMALLINT     NOT NULL DEFAULT 0,
  settings    TEXT         NULL,
  updated_by  INT UNSIGNED NULL,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (code),
  CONSTRAINT chk_pos_pm_cash CHECK (code <> 'cash' OR (name = 'Tunai' AND is_active = 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- open_cashier_id = cashier_id selama shift terbuka, NULL setelah ditutup:
-- UNIQUE memastikan satu kasir hanya punya satu shift terbuka.
CREATE TABLE IF NOT EXISTS pos_shifts (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
  business_date  DATE NOT NULL,
  shift_no         VARCHAR(24)   NOT NULL,
  cashier_id       INT UNSIGNED  NOT NULL,
  cashier_name     VARCHAR(120)  NOT NULL,
  open_cashier_id  INT UNSIGNED  NULL,
  status           ENUM('open','closed') NOT NULL DEFAULT 'open',
  opened_at        DATETIME      NOT NULL,
  opening_cash     DECIMAL(15,2) NOT NULL DEFAULT 0,
  closed_at        DATETIME      NULL,
  cash_sales       DECIMAL(15,2) NULL,
  qris_sales       DECIMAL(15,2) NULL,
  cash_refunds     DECIMAL(15,2) NULL,
  cash_in          DECIMAL(15,2) NULL,
  expenses         DECIMAL(15,2) NULL,
  deposits         DECIMAL(15,2) NULL,
  expected_cash    DECIMAL(15,2) NULL,
  counted_cash     DECIMAL(15,2) NULL,
  difference       DECIMAL(15,2) NULL,
  close_note       VARCHAR(500)  NULL,
  closed_by        INT UNSIGNED  NULL,
  closed_by_name   VARCHAR(120)  NULL,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_shifts_no (shift_no),
  UNIQUE KEY uq_pos_shifts_open (open_cashier_id),
  KEY idx_pos_shifts_outlet (outlet_id, business_date),
  KEY idx_pos_shifts_cashier (cashier_id, opened_at),
  KEY idx_pos_shifts_opened (opened_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kategori pemasukan/pengeluaran kas shift. Hanya Owner/Admin yang mengelola (Backoffice);
-- kasir hanya memilih kategori yang aktif. Kategori yang pernah dipakai tidak dapat dihapus
-- (foreign key dari pos_shift_cash_entries) — cukup dinonaktifkan.
CREATE TABLE IF NOT EXISTS pos_cash_categories (
  id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind        ENUM('income','expense') NOT NULL,
  name        VARCHAR(60)  NOT NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  SMALLINT     NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_cash_categories (kind, name),
  KEY idx_pos_cash_categories_active (kind, is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kas masuk/keluar selama shift, di luar penjualan:
--   cash_in = pemasukan tunai (kategori income), expense = pengeluaran tunai (kategori expense),
--   deposit = setoran tunai (uang laci diserahkan ke Owner/bank).
-- category_name = nama kategori saat dicatat (riwayat tetap terbaca bila kategori diganti nama).
-- Data lama (sebelum fitur kategori) tidak punya kategori.
CREATE TABLE IF NOT EXISTS pos_shift_cash_entries (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
  business_date  DATE NOT NULL,
  shift_id         INT UNSIGNED  NOT NULL,
  entry_type       ENUM('expense','deposit','cash_in') NOT NULL,
  category_id      SMALLINT UNSIGNED NULL,
  category_name    VARCHAR(60)   NULL,
  amount           DECIMAL(15,2) NOT NULL,
  note             VARCHAR(255)  NULL,
  created_by       INT UNSIGNED  NOT NULL,
  created_by_name  VARCHAR(120)  NOT NULL,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pos_sce_outlet (outlet_id, business_date),
  KEY idx_pos_sce_shift (shift_id),
  KEY idx_pos_sce_category (category_id),
  KEY idx_pos_sce_created (created_at),
  CONSTRAINT fk_pos_sce_shift FOREIGN KEY (shift_id) REFERENCES pos_shifts (id),
  CONSTRAINT fk_pos_sce_category FOREIGN KEY (category_id) REFERENCES pos_cash_categories (id),
  CONSTRAINT chk_pos_sce_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ transaksi

-- Transaksi lunas tidak pernah dihapus oleh kasir. Pembatalan = status voided + pergerakan stok pembalik.
-- (Hanya Owner lewat Pengaturan → Reset Data yang dapat menghapus transaksi secara permanen.)
-- order_type: jenis pesanan Dine In / Take Away / Online Order (NULL = transaksi sebelum fitur ini).
-- idempotency_key: satu tombol "Bayar" yang tertekan dua kali tidak membuat dua transaksi.
-- Transaksi manual (channel = 'manual'): created_at/paid_at = TANGGAL TRANSAKSI yang dipilih Admin
-- (dipakai laporan & rekap), entered_at = waktu sebenarnya data diinput. Tidak masuk shift kasir.
CREATE TABLE IF NOT EXISTS pos_transactions (
  id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id  INT UNSIGNED NOT NULL DEFAULT 1,
  business_date  DATE NOT NULL,
  txn_no                  VARCHAR(24)   NOT NULL,
  idempotency_key         VARCHAR(64)   NOT NULL,
  payload_hash            CHAR(64)      NOT NULL,
  channel                 ENUM('pos','manual') NOT NULL DEFAULT 'pos',
  order_type              ENUM('dine_in','take_away','online') NULL,
  status                  ENUM('pending_payment','paid','cancelled','expired','voided') NOT NULL,
  shift_id                INT UNSIGNED  NULL,
  cashier_id              INT UNSIGNED  NOT NULL,
  cashier_name            VARCHAR(120)  NOT NULL,
  customer_name           VARCHAR(120)  NULL,
  customer_phone          VARCHAR(30)   NULL,
  order_note              VARCHAR(500)  NULL,
  subtotal                DECIMAL(15,2) NOT NULL,
  discount_type           ENUM('none','amount','percent') NOT NULL DEFAULT 'none',
  discount_value          DECIMAL(15,2) NOT NULL DEFAULT 0,
  discount_amount         DECIMAL(15,2) NOT NULL DEFAULT 0,
  total                   DECIMAL(15,2) NOT NULL,
  payment_method          VARCHAR(16)   NOT NULL,
  amount_tendered         DECIMAL(15,2) NULL,
  change_amount           DECIMAL(15,2) NULL,
  reservation_expires_at  DATETIME      NULL,
  paid_at                 DATETIME      NULL,
  entered_at              DATETIME      NULL,
  confirmed_by            INT UNSIGNED  NULL,
  confirmed_by_name       VARCHAR(120)  NULL,
  cancelled_at            DATETIME      NULL,
  cancelled_by_name       VARCHAR(120)  NULL,
  cancel_reason           VARCHAR(255)  NULL,
  voided_at               DATETIME      NULL,
  voided_by               INT UNSIGNED  NULL,
  voided_by_name          VARCHAR(120)  NULL,
  void_reason             VARCHAR(255)  NULL,
  void_shift_id           INT UNSIGNED  NULL,
  print_count             SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at              DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at              DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_txn_no (txn_no),
  UNIQUE KEY uq_pos_txn_idem (idempotency_key),
  KEY idx_pos_txn_outlet (outlet_id, business_date, status),
  KEY idx_pos_txn_status (status, created_at),
  KEY idx_pos_txn_created (created_at),
  KEY idx_pos_txn_paid (paid_at),
  KEY idx_pos_txn_shift (shift_id),
  KEY idx_pos_txn_void_shift (void_shift_id),
  KEY idx_pos_txn_cashier (cashier_id, created_at),
  KEY idx_pos_txn_order_type (order_type, paid_at),
  CONSTRAINT fk_pos_txn_shift FOREIGN KEY (shift_id) REFERENCES pos_shifts (id),
  CONSTRAINT chk_pos_txn_money CHECK (subtotal >= 0 AND discount_amount >= 0 AND total >= 0 AND discount_amount <= subtotal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Snapshot per baris: nama & harga produk/variasi, kategori, serta BOM yang dipakai
-- saat transaksi (bom_snapshot JSON) — histori tidak berubah bila menu diedit kemudian.
CREATE TABLE IF NOT EXISTS pos_transaction_items (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id    BIGINT UNSIGNED NOT NULL,
  line_no           SMALLINT UNSIGNED NOT NULL,
  product_id        INT UNSIGNED  NOT NULL,
  variant_id        INT UNSIGNED  NULL,
  product_name      VARCHAR(120)  NOT NULL,
  variant_name      VARCHAR(80)   NULL,
  category_id       SMALLINT UNSIGNED NULL,
  category_name     VARCHAR(80)   NULL,
  qty               INT UNSIGNED  NOT NULL,
  unit_price        DECIMAL(15,2) NOT NULL,
  addons_per_unit   DECIMAL(15,2) NOT NULL DEFAULT 0,
  line_total        DECIMAL(15,2) NOT NULL,
  note              VARCHAR(255)  NULL,
  bom_snapshot      TEXT          NULL,
  PRIMARY KEY (id),
  KEY idx_pos_ti_txn (transaction_id),
  KEY idx_pos_ti_product (product_id),
  KEY idx_pos_ti_variant (variant_id),
  CONSTRAINT fk_pos_ti_txn FOREIGN KEY (transaction_id) REFERENCES pos_transactions (id),
  CONSTRAINT chk_pos_ti CHECK (qty >= 1 AND unit_price >= 0 AND line_total >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_transaction_item_addons (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_item_id  BIGINT UNSIGNED NOT NULL,
  addon_id             INT UNSIGNED  NOT NULL,
  group_id             INT UNSIGNED  NOT NULL,
  group_name           VARCHAR(80)   NOT NULL,
  addon_name           VARCHAR(80)   NOT NULL,
  qty                  TINYINT UNSIGNED NOT NULL,
  unit_price           DECIMAL(15,2) NOT NULL,
  PRIMARY KEY (id),
  KEY idx_pos_tia_item (transaction_item_id),
  KEY idx_pos_tia_addon (addon_id),
  CONSTRAINT fk_pos_tia_item FOREIGN KEY (transaction_item_id) REFERENCES pos_transaction_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Total kebutuhan bahan per transaksi (hasil BOM variasi + add-on × jumlah) dan
-- tautan ke baris ledger inventory_stock_movements yang memotong/membalik stok.
CREATE TABLE IF NOT EXISTS pos_transaction_stock_lines (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id        BIGINT UNSIGNED NOT NULL,
  inventory_item_id     INT UNSIGNED  NOT NULL,
  item_name             VARCHAR(120)  NOT NULL,
  unit_code             VARCHAR(16)   NOT NULL,
  qty                   DECIMAL(18,4) NOT NULL,
  movement_id           BIGINT UNSIGNED NULL,
  reversal_movement_id  BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_tsl (transaction_id, inventory_item_id),
  KEY idx_pos_tsl_item (inventory_item_id),
  CONSTRAINT fk_pos_tsl_txn FOREIGN KEY (transaction_id) REFERENCES pos_transactions (id),
  CONSTRAINT fk_pos_tsl_item FOREIGN KEY (inventory_item_id) REFERENCES inventory_items (id),
  CONSTRAINT fk_pos_tsl_mv FOREIGN KEY (movement_id) REFERENCES inventory_stock_movements (id),
  CONSTRAINT fk_pos_tsl_rmv FOREIGN KEY (reversal_movement_id) REFERENCES inventory_stock_movements (id),
  CONSTRAINT chk_pos_tsl_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_payments (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id     BIGINT UNSIGNED NOT NULL,
  method_code        VARCHAR(16)   NOT NULL,
  amount             DECIMAL(15,2) NOT NULL,
  amount_tendered    DECIMAL(15,2) NULL,
  change_amount      DECIMAL(15,2) NULL,
  status             ENUM('pending','confirmed','cancelled','refunded') NOT NULL,
  provider           VARCHAR(24)   NULL,
  provider_ref       VARCHAR(100)  NULL,
  provider_status    VARCHAR(24)   NULL,
  expires_at         DATETIME      NULL,
  confirmed_by       INT UNSIGNED  NULL,
  confirmed_by_name  VARCHAR(120)  NULL,
  confirmed_at       DATETIME      NULL,
  created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_payments_ref (provider, provider_ref),
  KEY idx_pos_payments_txn (transaction_id),
  CONSTRAINT fk_pos_payments_txn FOREIGN KEY (transaction_id) REFERENCES pos_transactions (id),
  CONSTRAINT fk_pos_payments_method FOREIGN KEY (method_code) REFERENCES pos_payment_methods (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reservasi stok sementara untuk QRIS yang menunggu pembayaran.
-- Dihitung sebagai "dipesan" hanya selama status active dan belum lewat expires_at.
CREATE TABLE IF NOT EXISTS pos_stock_reservations (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id          INT UNSIGNED NOT NULL DEFAULT 1,
  transaction_id     BIGINT UNSIGNED NOT NULL,
  inventory_item_id  INT UNSIGNED  NOT NULL,
  qty                DECIMAL(18,4) NOT NULL,
  status             ENUM('active','consumed','released') NOT NULL DEFAULT 'active',
  expires_at         DATETIME      NOT NULL,
  released_at        DATETIME      NULL,
  created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_res_txn_item (transaction_id, inventory_item_id),
  KEY idx_pos_res_active (inventory_item_id, status, expires_at),
  KEY idx_pos_res_expiry (status, expires_at),
  CONSTRAINT fk_pos_res_txn FOREIGN KEY (transaction_id) REFERENCES pos_transactions (id),
  CONSTRAINT fk_pos_res_item FOREIGN KEY (inventory_item_id) REFERENCES inventory_items (id),
  CONSTRAINT chk_pos_res_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ pengaturan, audit, nomor

CREATE TABLE IF NOT EXISTS pos_settings (
  setting_key    VARCHAR(64)  NOT NULL,
  setting_value  TEXT         NULL,
  updated_by     INT UNSIGNED NULL,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_audit_logs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  outlet_id     INT UNSIGNED NULL,
  action        VARCHAR(64)  NOT NULL,
  actor_id      INT UNSIGNED NULL,
  actor_name    VARCHAR(120) NULL,
  target_type   VARCHAR(32)  NULL,
  target_id     VARCHAR(64)  NULL,
  target_label  VARCHAR(191) NULL,
  context       TEXT         NULL,
  ip_address    VARCHAR(45)  NULL,
  user_agent    VARCHAR(255) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_pos_audit_outlet (outlet_id, id),
  KEY idx_pos_audit_created (created_at),
  KEY idx_pos_audit_action (action, created_at),
  KEY idx_pos_audit_target (target_type, target_id),
  KEY idx_pos_audit_actor (actor_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_sequences (
  seq_key     VARCHAR(16) NOT NULL,
  period      CHAR(6)     NOT NULL,
  last_value  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (seq_key, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Beda per cabang: isi struk, dan menu yang ditandai Habis.
CREATE TABLE IF NOT EXISTS pos_outlet_settings (
  outlet_id      INT UNSIGNED NOT NULL,
  setting_key    VARCHAR(64)  NOT NULL,
  setting_value  TEXT         NULL,
  updated_by     INT UNSIGNED NULL,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (outlet_id, setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_product_outlets (
  product_id    INT UNSIGNED NOT NULL,
  outlet_id     INT UNSIGNED NOT NULL,
  is_available  TINYINT(1)   NOT NULL DEFAULT 1,
  updated_by    INT UNSIGNED NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (product_id, outlet_id),
  CONSTRAINT fk_pos_po_product FOREIGN KEY (product_id) REFERENCES pos_products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Metode bawaan: FK mencegah baris Tunai dihapus. CHECK chk_pos_pm_cash mencegah diganti nama / dimatikan.
CREATE TABLE IF NOT EXISTS pos_system_methods (
  code  VARCHAR(16) NOT NULL,
  PRIMARY KEY (code),
  CONSTRAINT fk_pos_sm_method FOREIGN KEY (code) REFERENCES pos_payment_methods (code) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tempat payment gateway QRIS nanti. Kunci rahasia TIDAK disimpan di sini (hanya di .env server).
CREATE TABLE IF NOT EXISTS pos_payment_gateways (
  method_code  VARCHAR(16) NOT NULL,
  provider     VARCHAR(24) NULL,
  environment  ENUM('sandbox','production') NOT NULL DEFAULT 'sandbox',
  status       ENUM('inactive','active') NOT NULL DEFAULT 'inactive',
  config       TEXT        NULL,
  updated_by   INT UNSIGNED NULL,
  updated_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (method_code),
  CONSTRAINT fk_pos_pg_method FOREIGN KEY (method_code) REFERENCES pos_payment_methods (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Setiap callback gateway dicatat satu kali (provider + event_id).
CREATE TABLE IF NOT EXISTS pos_payment_events (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider      VARCHAR(24)  NOT NULL,
  event_id      VARCHAR(100) NOT NULL,
  payment_id    BIGINT UNSIGNED NULL,
  status        VARCHAR(24)  NOT NULL,
  payload       TEXT         NULL,
  received_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at  DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pos_pe_event (provider, event_id),
  KEY idx_pos_pe_payment (payment_id),
  CONSTRAINT fk_pos_pe_payment FOREIGN KEY (payment_id) REFERENCES pos_payments (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Data awal
-- ---------------------------------------------------------------------
INSERT IGNORE INTO pos_payment_methods (code, name, is_active, sort_order, settings) VALUES
  ('cash', 'Tunai', 1, 10, '{}'),
  ('qris', 'QRIS', 0, 20, '{}');
INSERT IGNORE INTO pos_system_methods (code) VALUES ('cash');
INSERT IGNORE INTO pos_payment_gateways (method_code, status) VALUES ('qris', 'inactive');

INSERT IGNORE INTO pos_settings (setting_key, setting_value) VALUES
  ('store_name',            '"Van Damik"'),
  ('store_address',         '""'),
  ('store_phone',           '""'),
  ('receipt_footer',        '"Terima kasih!"'),
  ('receipt_show_logo',     'true'),
  ('paper_width',           '58'),
  ('auto_print',            'false'),
  ('require_shift',         'true'),
  ('qris_expiry_minutes',   '15'),
  ('cashier_can_discount',  'false'),
  ('cashier_can_void',      'false'),
  ('quick_cash_amounts',    '[10000,20000,50000,100000]');

-- Contoh kategori kas (Owner/Admin dapat mengganti nama, menonaktifkan, atau menambah).
INSERT IGNORE INTO pos_cash_categories (kind, name, sort_order) VALUES
  ('income',  'Tambahan modal',        10),
  ('income',  'Pemasukan lainnya',     20),
  ('expense', 'Biaya kurir',           10),
  ('expense', 'Kebutuhan operasional', 20),
  ('expense', 'Pengeluaran lainnya',   30);

INSERT IGNORE INTO pos_migrations (version, description) VALUES
  ('pos_2026_11_05_001', 'Skema awal Van Damik POS (terhubung ke sumber stok Inventory)'),
  ('pos_2026_11_06_001', 'Jenis pesanan (Dine In / Take Away / Online Order) dan metode pembayaran buatan sendiri'),
  ('pos_2026_11_08_001', 'Kategori kas masuk/keluar shift, tanggal transaksi manual'),
  ('pos_2026_12_21_001', 'Beberapa cabang, tanggal operasional, Tunai terkunci, QRIS disiapkan untuk payment gateway (nonaktif)');
