-- Supplier records, delivery receipts, and batch adjustments.
-- Additive. Does not change existing product, batch, order, payment, or user rows.
-- Does not fill supplier names onto stock that was received before this migration.
-- Safe to run once, and safe to run again.

CREATE TABLE IF NOT EXISTS suppliers (
    supplier_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_name VARCHAR(180) NOT NULL,
    contact_person VARCHAR(150) NULL,
    phone VARCHAR(30) NULL,
    email VARCHAR(190) NULL,
    address VARCHAR(255) NULL,
    notes VARCHAR(500) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (supplier_id),
    UNIQUE KEY uq_suppliers_name (supplier_name),
    KEY idx_suppliers_active (is_active, supplier_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_receipts (
    receipt_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    supplier_id INT UNSIGNED NOT NULL,
    received_by INT UNSIGNED NULL,
    quantity INT UNSIGNED NOT NULL,
    received_on DATE NOT NULL,
    submission_key CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (receipt_id),
    UNIQUE KEY uq_stock_receipts_key (submission_key),
    KEY idx_stock_receipts_product (product_id, received_on),
    KEY idx_stock_receipts_batch (batch_id, received_on),
    KEY idx_stock_receipts_supplier (supplier_id, received_on),
    KEY idx_stock_receipts_received_by (received_by),
    CONSTRAINT fk_stock_receipts_product FOREIGN KEY (product_id) REFERENCES products (product_id),
    CONSTRAINT fk_stock_receipts_batch FOREIGN KEY (batch_id) REFERENCES product_batches (batch_id),
    CONSTRAINT fk_stock_receipts_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers (supplier_id),
    CONSTRAINT fk_stock_receipts_user FOREIGN KEY (received_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_adjustments (
    adjustment_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    adjusted_by INT UNSIGNED NULL,
    change_qty INT NOT NULL,
    reason ENUM('damaged', 'expired', 'count_correction', 'supplier_discrepancy', 'other') NOT NULL,
    explanation VARCHAR(255) NOT NULL,
    submission_key CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (adjustment_id),
    UNIQUE KEY uq_stock_adjustments_key (submission_key),
    KEY idx_stock_adjustments_product (product_id, created_at),
    KEY idx_stock_adjustments_batch (batch_id, created_at),
    KEY idx_stock_adjustments_user (adjusted_by),
    CONSTRAINT fk_stock_adjustments_product FOREIGN KEY (product_id) REFERENCES products (product_id),
    CONSTRAINT fk_stock_adjustments_batch FOREIGN KEY (batch_id) REFERENCES product_batches (batch_id),
    CONSTRAINT fk_stock_adjustments_user FOREIGN KEY (adjusted_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @batch_col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'batch_id'
);
SET @batch_sql := IF(
    @batch_col = 0,
    'ALTER TABLE stock_movements ADD COLUMN batch_id INT UNSIGNED NULL AFTER order_id, ADD KEY idx_stock_batch (batch_id), ADD CONSTRAINT fk_stock_batch FOREIGN KEY (batch_id) REFERENCES product_batches (batch_id)',
    'SELECT 1'
);
PREPARE stock_batch_col FROM @batch_sql;
EXECUTE stock_batch_col;
DEALLOCATE PREPARE stock_batch_col;

SET @receipt_col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'receipt_id'
);
SET @receipt_sql := IF(
    @receipt_col = 0,
    'ALTER TABLE stock_movements ADD COLUMN receipt_id INT UNSIGNED NULL AFTER batch_id, ADD KEY idx_stock_receipt (receipt_id), ADD CONSTRAINT fk_stock_receipt FOREIGN KEY (receipt_id) REFERENCES stock_receipts (receipt_id)',
    'SELECT 1'
);
PREPARE stock_receipt_col FROM @receipt_sql;
EXECUTE stock_receipt_col;
DEALLOCATE PREPARE stock_receipt_col;

SET @adjustment_col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements' AND COLUMN_NAME = 'adjustment_id'
);
SET @adjustment_sql := IF(
    @adjustment_col = 0,
    'ALTER TABLE stock_movements ADD COLUMN adjustment_id INT UNSIGNED NULL AFTER receipt_id, ADD KEY idx_stock_adjustment (adjustment_id), ADD CONSTRAINT fk_stock_adjustment FOREIGN KEY (adjustment_id) REFERENCES stock_adjustments (adjustment_id)',
    'SELECT 1'
);
PREPARE stock_adjustment_col FROM @adjustment_sql;
EXECUTE stock_adjustment_col;
DEALLOCATE PREPARE stock_adjustment_col;

SET @area_type := (
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'management_audit_events' AND COLUMN_NAME = 'area'
);
SET @area_sql := IF(
    @area_type IS NOT NULL AND LOCATE('stock', @area_type) = 0,
    'ALTER TABLE management_audit_events MODIFY area ENUM(''product'', ''account'', ''supplier'', ''stock'') NOT NULL',
    'SELECT 1'
);
PREPARE stock_audit_area FROM @area_sql;
EXECUTE stock_audit_area;
DEALLOCATE PREPARE stock_audit_area;
