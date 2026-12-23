-- =====================================================================
-- VAN DAMIK INVENTORY — PEMUTAKHIRAN 2026-11-06 (Request Order)
--
-- Hanya untuk database yang SUDAH berjalan dengan versi sebelumnya.
-- Biasanya tidak perlu: aplikasi memutakhirkan sendiri bila user database-nya
-- boleh CREATE/ALTER, atau jalankan `php cli/migrate.php`. Jika user aplikasi
-- hanya boleh SELECT/INSERT/UPDATE/DELETE, impor file ini lewat phpMyAdmin
-- (login cPanel) → pilih database → Import. Aman diulang; data tidak diubah.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- REQUEST ORDER — rencana pemesanan bahan ke supplier SEBELUM membeli.
-- Tidak pernah menambah stok dan bukan pembelian. Saat diproses, pengguna
-- mengisi pembelian aktual (inventory_purchases); purchase_id menautkannya.
-- Jika pembelian itu dibatalkan/ditolak, Request Order kembali berstatus "open".
CREATE TABLE IF NOT EXISTS inventory_request_orders (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ro_no            VARCHAR(24)   NOT NULL,
  order_date       DATE          NOT NULL,
  supplier_id      INT UNSIGNED  NULL,
  supplier_name    VARCHAR(120)  NULL,
  store_name       VARCHAR(120)  NULL,
  status           ENUM('open','purchased','cancelled') NOT NULL DEFAULT 'open',
  est_total        DECIMAL(15,2) NOT NULL DEFAULT 0,
  notes            VARCHAR(1000) NULL,
  purchase_id      INT UNSIGNED  NULL,
  created_by       INT UNSIGNED  NOT NULL,
  created_by_name  VARCHAR(120)  NOT NULL,
  closed_by_name   VARCHAR(120)  NULL,
  closed_at        DATETIME      NULL,
  cancel_reason    VARCHAR(255)  NULL,
  version          INT UNSIGNED  NOT NULL DEFAULT 1,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_ro_no (ro_no),
  UNIQUE KEY uq_inventory_ro_purchase (purchase_id),
  KEY idx_inventory_ro_status (status, order_date),
  KEY idx_inventory_ro_creator (created_by, status),
  CONSTRAINT fk_inventory_ro_supplier FOREIGN KEY (supplier_id) REFERENCES inventory_suppliers (id),
  CONSTRAINT fk_inventory_ro_purchase FOREIGN KEY (purchase_id) REFERENCES inventory_purchases (id) ON DELETE SET NULL,
  CONSTRAINT chk_inventory_ro_money CHECK (est_total >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Baris Request Order: bahan, jumlah, satuan, dan estimasi harga (snapshot).
CREATE TABLE IF NOT EXISTS inventory_request_order_items (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  request_order_id  INT UNSIGNED  NOT NULL,
  line_no           SMALLINT UNSIGNED NOT NULL,
  item_id           INT UNSIGNED  NOT NULL,
  item_name         VARCHAR(120)  NOT NULL,
  base_unit_code    VARCHAR(16)   NOT NULL,
  unit_label        VARCHAR(40)   NOT NULL,
  unit_ref          VARCHAR(24)   NOT NULL,
  unit_factor       DECIMAL(18,6) NOT NULL,
  qty               DECIMAL(18,4) NOT NULL,
  qty_base          DECIMAL(18,4) NOT NULL,
  est_price         DECIMAL(15,2) NOT NULL DEFAULT 0,
  subtotal          DECIMAL(15,2) NOT NULL DEFAULT 0,
  notes             VARCHAR(255)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_roi_item (request_order_id, item_id),
  KEY idx_inventory_roi_item (item_id),
  CONSTRAINT fk_inventory_roi_ro FOREIGN KEY (request_order_id) REFERENCES inventory_request_orders (id) ON DELETE CASCADE,
  CONSTRAINT fk_inventory_roi_item FOREIGN KEY (item_id) REFERENCES inventory_items (id),
  CONSTRAINT chk_inventory_roi_qty CHECK (qty > 0 AND qty_base > 0 AND est_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO inventory_migrations (version, description)
VALUES ('inv_2026_11_06_001', 'Request Order (rencana pemesanan bahan sebelum pembelian)');
