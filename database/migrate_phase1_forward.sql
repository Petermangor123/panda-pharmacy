-- Phase 1 forward migration.
-- Idempotent. Adds only objects the application already expects.
-- Does not delete rows, does not change existing payment status,
-- and does not mark any order paid.
-- Do not import database/schema.sql over a database that already has orders.

SET NAMES utf8mb4;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'gateway_transaction_id'
);
SET @sql := IF(
    @col = 0,
    'ALTER TABLE payments ADD COLUMN gateway_transaction_id VARCHAR(100) NULL AFTER provider_reference',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'verified_by'
);
SET @sql := IF(
    @col = 0,
    'ALTER TABLE payments ADD COLUMN verified_by ENUM(''gateway'', ''staff_receipt'') NULL AFTER confirmed_by',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'paid_order_key'
);
SET @sql := IF(
    @col = 0,
    'ALTER TABLE payments ADD COLUMN paid_order_key INT UNSIGNED AS (IF(status = ''paid'', order_id, NULL)) STORED',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'uq_payments_gateway_txn'
);
SET @sql := IF(
    @idx = 0,
    'ALTER TABLE payments ADD UNIQUE KEY uq_payments_gateway_txn (gateway_transaction_id)',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'uq_payments_one_paid'
);
SET @sql := IF(
    @idx = 0,
    'ALTER TABLE payments ADD UNIQUE KEY uq_payments_one_paid (paid_order_key)',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

CREATE TABLE IF NOT EXISTS payment_events (
    event_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    actor_id INT UNSIGNED NULL,
    old_status ENUM('unpaid', 'pending', 'paid', 'failed', 'cancelled') NULL,
    new_status ENUM('unpaid', 'pending', 'paid', 'failed', 'cancelled') NOT NULL,
    note VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id),
    KEY idx_payment_events_order (order_id),
    KEY idx_payment_events_payment (payment_id),
    CONSTRAINT fk_payment_events_payment FOREIGN KEY (payment_id) REFERENCES payments (payment_id),
    CONSTRAINT fk_payment_events_order FOREIGN KEY (order_id) REFERENCES orders (order_id),
    CONSTRAINT fk_payment_events_actor FOREIGN KEY (actor_id) REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @nullable := (
    SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'user_id'
);
SET @sql := IF(
    @nullable = 'NO',
    'ALTER TABLE orders MODIFY user_id INT UNSIGNED NULL',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'guest_name'
);
SET @sql := IF(
    @col = 0,
    'ALTER TABLE orders ADD COLUMN guest_name VARCHAR(150) NULL AFTER user_id',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @chk := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND CONSTRAINT_NAME = 'chk_orders_owner'
);
SET @sql := IF(
    @chk = 0,
    'ALTER TABLE orders ADD CONSTRAINT chk_orders_owner CHECK ((user_id IS NOT NULL AND guest_name IS NULL) OR (user_id IS NULL AND guest_name IS NOT NULL))',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @nullable := (
    SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions' AND COLUMN_NAME = 'uploaded_by'
);
SET @sql := IF(
    @nullable = 'NO',
    'ALTER TABLE prescriptions MODIFY uploaded_by INT UNSIGNED NULL',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

CREATE TABLE IF NOT EXISTS guest_order_access (
    order_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (order_id),
    UNIQUE KEY uq_guest_access_hash (token_hash),
    CONSTRAINT fk_guest_access_order FOREIGN KEY (order_id) REFERENCES orders (order_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS guest_lookup_attempts (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash CHAR(64) NOT NULL,
    subject_hash CHAR(64) NULL,
    attempted_at DATETIME NOT NULL,
    PRIMARY KEY (attempt_id),
    KEY idx_guest_lookup_ip (ip_hash, attempted_at),
    KEY idx_guest_lookup_subject (subject_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS checkout_requests (
    request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    key_hash CHAR(64) NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    UNIQUE KEY uq_checkout_key_hash (key_hash),
    UNIQUE KEY uq_checkout_order (order_id),
    CONSTRAINT fk_checkout_order FOREIGN KEY (order_id) REFERENCES orders (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @status_type := (
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'status'
);
SET @sql := IF(
    @status_type IS NOT NULL AND LOCATE('rejected', @status_type) = 0,
    'ALTER TABLE users MODIFY status ENUM(''active'', ''pending'', ''suspended'', ''rejected'') NOT NULL DEFAULT ''active''',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinic_profiles' AND COLUMN_NAME = 'declined_reason'
);
SET @sql := IF(
    @col = 0,
    'ALTER TABLE clinic_profiles ADD COLUMN declined_reason VARCHAR(500) NULL AFTER approved_at',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinic_profiles' AND COLUMN_NAME = 'declined_at'
);
SET @sql := IF(
    @col = 0,
    'ALTER TABLE clinic_profiles ADD COLUMN declined_at DATETIME NULL AFTER declined_reason',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinic_profiles' AND COLUMN_NAME = 'status_token_hash'
);
SET @sql := IF(
    @col = 0,
    'ALTER TABLE clinic_profiles ADD COLUMN status_token_hash CHAR(64) NULL AFTER declined_at, ADD COLUMN status_token_expires DATETIME NULL AFTER status_token_hash, ADD UNIQUE KEY uq_clinic_status_token (status_token_hash)',
    'SELECT 1'
);
PREPARE phase1_stmt FROM @sql;
EXECUTE phase1_stmt;
DEALLOCATE PREPARE phase1_stmt;

CREATE TABLE IF NOT EXISTS management_audit_events (
    event_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    area ENUM('product', 'account') NOT NULL,
    action VARCHAR(40) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    actor_name VARCHAR(150) NOT NULL DEFAULT '',
    product_id INT UNSIGNED NULL,
    product_name VARCHAR(180) NULL,
    target_user_id INT UNSIGNED NULL,
    target_name VARCHAR(150) NULL,
    previous_values TEXT NULL,
    new_values TEXT NULL,
    note VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id),
    KEY idx_management_audit_created (created_at),
    KEY idx_management_audit_action (area, action, created_at),
    KEY idx_management_audit_product (product_id, created_at),
    KEY idx_management_audit_target (target_user_id, created_at),
    KEY idx_management_audit_actor (actor_user_id, created_at),
    CONSTRAINT fk_management_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
