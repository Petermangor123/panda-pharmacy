-- Panda Pharmacy schema
-- MySQL 8.0+ or MariaDB 10.4+, InnoDB, utf8mb4.
--
-- This file DROPS every application table and recreates it.
-- Import it only into an empty database that has no orders, payments, or accounts.
-- Do not import it over the local panda_pharmacy database.
-- Do not import database/seed.sql or database/panda_pharmacy_xampp.sql onto a school server.
--
-- Create the empty database first, select it, then import this file.
-- The school database name may differ. Set DB_NAME in the server environment.
-- Do not put CREATE DATABASE in this file: shared hosting often forbids it.
-- The incremental database/migrate_*.sql files are for older databases.
-- A database created from this file already includes those changes. Do not run them again.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS product_reviews;
DROP TABLE IF EXISTS staff_alerts;
DROP TABLE IF EXISTS order_batch_allocations;
DROP TABLE IF EXISTS stock_adjustments;
DROP TABLE IF EXISTS stock_receipts;
DROP TABLE IF EXISTS product_batches;
DROP TABLE IF EXISTS suppliers;
DROP TABLE IF EXISTS customer_notifications;
DROP TABLE IF EXISTS admin_notification_reads;
DROP TABLE IF EXISTS admin_notifications;
DROP TABLE IF EXISTS stock_movements;
DROP TABLE IF EXISTS order_status_history;
DROP TABLE IF EXISTS management_audit_events;
DROP TABLE IF EXISTS payment_events;
DROP TABLE IF EXISTS platform_commissions;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS prescriptions;
DROP TABLE IF EXISTS order_items;
DROP TABLE IF EXISTS guest_lookup_attempts;
DROP TABLE IF EXISTS guest_order_access;
DROP TABLE IF EXISTS checkout_requests;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS order_counters;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS customer_addresses;
DROP TABLE IF EXISTS clinic_profiles;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS settings;

SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
    user_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    phone VARCHAR(30) NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('customer', 'clinic', 'pharmacist', 'admin') NOT NULL,
    status ENUM('active', 'pending', 'suspended', 'rejected') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customer_addresses (
    address_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    label VARCHAR(80) NOT NULL,
    recipient_name VARCHAR(150) NOT NULL,
    phone VARCHAR(30) NOT NULL,
    address_line VARCHAR(255) NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (address_id),
    KEY idx_customer_addresses_user (user_id, is_default),
    CONSTRAINT fk_customer_addresses_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE clinic_profiles (
    clinic_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    approved_by INT UNSIGNED NULL,
    facility_name VARCHAR(180) NOT NULL,
    facility_type VARCHAR(80) NOT NULL,
    registration_no VARCHAR(80) NOT NULL,
    contact_person VARCHAR(150) NOT NULL,
    address VARCHAR(255) NOT NULL,
    approved_at DATETIME NULL,
    declined_reason VARCHAR(500) NULL,
    declined_at DATETIME NULL,
    status_token_hash CHAR(64) NULL,
    status_token_expires DATETIME NULL,
    PRIMARY KEY (clinic_id),
    UNIQUE KEY uq_clinic_user (user_id),
    UNIQUE KEY uq_clinic_registration (registration_no),
    UNIQUE KEY uq_clinic_status_token (status_token_hash),
    KEY idx_clinic_approved_by (approved_by),
    CONSTRAINT fk_clinic_user FOREIGN KEY (user_id) REFERENCES users (user_id),
    CONSTRAINT fk_clinic_approved_by FOREIGN KEY (approved_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
    category_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (category_id),
    UNIQUE KEY uq_categories_name (name),
    KEY idx_categories_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
    product_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id INT UNSIGNED NOT NULL,
    name VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    price DECIMAL(12,2) NOT NULL,
    price_currency CHAR(3) NOT NULL DEFAULT 'SSP',
    archived_ssp_price DECIMAL(12,2) NULL,
    stock_qty INT UNSIGNED NOT NULL DEFAULT 0,
    reorder_level INT UNSIGNED NOT NULL DEFAULT 10,
    requires_prescription TINYINT(1) NOT NULL DEFAULT 0,
    image_path VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    catalogue_state ENUM('current', 'archived') NOT NULL DEFAULT 'current',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (product_id),
    KEY idx_products_category (category_id),
    KEY idx_products_active (is_active),
    KEY idx_products_catalogue (catalogue_state, is_active),
    KEY idx_products_name (name),
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    order_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NULL,
    guest_name VARCHAR(150) NULL,
    guest_email VARCHAR(190) NULL,
    order_ref VARCHAR(20) NOT NULL,
    order_type ENUM('customer', 'clinic_bulk') NOT NULL DEFAULT 'customer',
    fulfilment ENUM('collection', 'delivery') NOT NULL,
    delivery_address VARCHAR(255) NULL,
    contact_phone VARCHAR(30) NOT NULL,
    note TEXT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    delivery_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'SSP',
    payment_method ENUM('mobile_money', 'card', 'cash_on_collection', 'cash_on_delivery', 'paystack') NOT NULL,
    payment_status ENUM('unpaid', 'pending', 'paid', 'failed', 'cancelled') NOT NULL DEFAULT 'unpaid',
    order_status ENUM(
        'pending_prescription',
        'awaiting_payment',
        'confirmed',
        'processing',
        'ready',
        'out_for_delivery',
        'completed',
        'cancelled',
        'rejected'
    ) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (order_id),
    UNIQUE KEY uq_orders_ref (order_ref),
    KEY idx_orders_user (user_id, created_at),
    KEY idx_orders_status (order_status),
    KEY idx_orders_payment_created (payment_status, created_at),
    CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users (user_id),
    CONSTRAINT chk_orders_owner CHECK (
        (user_id IS NOT NULL AND guest_name IS NULL)
        OR (user_id IS NULL AND guest_name IS NOT NULL)
    ),
    CONSTRAINT chk_orders_currency CHECK (currency IN ('SSP', 'GHS'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One access code per guest order. The code itself is never stored.
CREATE TABLE guest_order_access (
    order_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (order_id),
    UNIQUE KEY uq_guest_access_hash (token_hash),
    CONSTRAINT fk_guest_access_order FOREIGN KEY (order_id) REFERENCES orders (order_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guest_lookup_attempts (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash CHAR(64) NOT NULL,
    subject_hash CHAR(64) NULL,
    attempted_at DATETIME NOT NULL,
    PRIMARY KEY (attempt_id),
    KEY idx_guest_lookup_ip (ip_hash, attempted_at),
    KEY idx_guest_lookup_subject (subject_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One checkout submission. The raw key is never stored, only its SHA-256 hash.
-- A repeated key returns the order already saved for it. A new key is a new purchase.
CREATE TABLE checkout_requests (
    request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    key_hash CHAR(64) NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    UNIQUE KEY uq_checkout_key_hash (key_hash),
    UNIQUE KEY uq_checkout_order (order_id),
    CONSTRAINT fk_checkout_order FOREIGN KEY (order_id) REFERENCES orders (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Next customer-facing order number. 10 is displayed as 0010.
-- After 9999 the number grows: 10000, 10001.
-- The row lives in the database, so an application restart does not start again at 0010.
CREATE TABLE order_counters (
    counter_name VARCHAR(50) NOT NULL,
    next_number INT UNSIGNED NOT NULL,
    PRIMARY KEY (counter_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO order_counters (counter_name, next_number) VALUES ('order', 10);

CREATE TABLE order_items (
    item_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    unit_price DECIMAL(12,2) NOT NULL,
    line_total DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (item_id),
    KEY idx_order_items_order (order_id),
    KEY idx_order_items_product (product_id),
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders (order_id) ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE prescriptions (
    prescription_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    uploaded_by INT UNSIGNED NULL,
    reviewed_by INT UNSIGNED NULL,
    file_path VARCHAR(255) NULL,
    original_name VARCHAR(255) NULL,
    submission_kind ENUM('document', 'written') NOT NULL DEFAULT 'document',
    doctor_name VARCHAR(150) NULL,
    facility_name VARCHAR(180) NULL,
    prescribed_on DATE NULL,
    medicine_text VARCHAR(255) NULL,
    strength_dosage VARCHAR(180) NULL,
    frequency_duration VARCHAR(180) NULL,
    instructions TEXT NULL,
    status ENUM('pending', 'approved', 'rejected', 'info_requested') NOT NULL DEFAULT 'pending',
    review_note TEXT NULL,
    uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    PRIMARY KEY (prescription_id),
    KEY idx_prescriptions_order (order_id),
    KEY idx_prescriptions_status (status),
    KEY idx_prescriptions_uploaded_by (uploaded_by),
    KEY idx_prescriptions_reviewed_by (reviewed_by),
    CONSTRAINT fk_prescriptions_order FOREIGN KEY (order_id) REFERENCES orders (order_id),
    CONSTRAINT fk_prescriptions_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (user_id),
    CONSTRAINT fk_prescriptions_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payments (
    payment_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    provider ENUM('simulated', 'mtn_momo', 'card_gateway', 'cash', 'paystack') NOT NULL,
    provider_reference VARCHAR(100) NULL,
    gateway_transaction_id VARCHAR(100) NULL,
    amount DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'SSP',
    phone_or_card_last4 VARCHAR(8) NULL,
    status ENUM('unpaid', 'pending', 'paid', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
    confirmed_by INT UNSIGNED NULL,
    verified_by ENUM('gateway', 'staff_receipt') NULL,
    raw_response TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    paid_order_key INT UNSIGNED AS (IF(status = 'paid', order_id, NULL)) STORED,
    PRIMARY KEY (payment_id),
    UNIQUE KEY uq_payments_provider_ref (provider, provider_reference),
    UNIQUE KEY uq_payments_gateway_txn (gateway_transaction_id),
    UNIQUE KEY uq_payments_one_paid (paid_order_key),
    KEY idx_payments_order (order_id),
    KEY idx_payments_status (status),
    CONSTRAINT fk_payments_order FOREIGN KEY (order_id) REFERENCES orders (order_id),
    CONSTRAINT fk_payments_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES users (user_id),
    CONSTRAINT chk_payments_currency CHECK (currency IN ('SSP', 'GHS'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_events (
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

-- Seller-paid platform commission. One row per eligible completed order.
-- The customer payment is not changed. Clinic bulk orders are not recorded here.
CREATE TABLE platform_commissions (
    commission_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    commission_base DECIMAL(12,2) NOT NULL,
    commission_rate_bps SMALLINT UNSIGNED NOT NULL,
    commission_amount DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL,
    earning_status ENUM('earned') NOT NULL DEFAULT 'earned',
    recorded_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (commission_id),
    UNIQUE KEY uq_platform_commissions_order (order_id),
    KEY idx_platform_commissions_created (created_at),
    CONSTRAINT fk_platform_commissions_order FOREIGN KEY (order_id) REFERENCES orders (order_id),
    CONSTRAINT fk_platform_commissions_recorded_by FOREIGN KEY (recorded_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_platform_commissions_currency CHECK (currency = 'GHS'),
    CONSTRAINT chk_platform_commissions_rate CHECK (commission_rate_bps <= 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_notifications (
    notification_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notification_id),
    UNIQUE KEY uq_admin_notifications_payment (payment_id),
    KEY idx_admin_notifications_order (order_id),
    CONSTRAINT fk_admin_notifications_payment FOREIGN KEY (payment_id) REFERENCES payments (payment_id),
    CONSTRAINT fk_admin_notifications_order FOREIGN KEY (order_id) REFERENCES orders (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE admin_notification_reads (
    notification_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    read_at DATETIME NOT NULL,
    PRIMARY KEY (notification_id, user_id),
    KEY idx_admin_notification_reads_user (user_id),
    CONSTRAINT fk_admin_notification_reads_notification FOREIGN KEY (notification_id) REFERENCES admin_notifications (notification_id) ON DELETE CASCADE,
    CONSTRAINT fk_admin_notification_reads_user FOREIGN KEY (user_id) REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customer_notifications (
    notification_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NULL,
    event_key VARCHAR(120) NOT NULL,
    title VARCHAR(160) NOT NULL,
    body VARCHAR(500) NOT NULL,
    read_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notification_id),
    UNIQUE KEY uq_customer_notification_event (user_id, event_key),
    KEY idx_customer_notifications_user (user_id, read_at, created_at),
    CONSTRAINT fk_customer_notifications_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_customer_notifications_order FOREIGN KEY (order_id) REFERENCES orders (order_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_batches (
    batch_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    batch_code VARCHAR(40) NOT NULL,
    expiry_date DATE NULL,
    received_on DATE NULL,
    quantity INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (batch_id),
    UNIQUE KEY uq_product_batch_code (product_id, batch_code),
    KEY idx_product_batches_expiry (product_id, expiry_date),
    CONSTRAINT fk_product_batches_product FOREIGN KEY (product_id) REFERENCES products (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE suppliers (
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

CREATE TABLE stock_receipts (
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

CREATE TABLE stock_adjustments (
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

CREATE TABLE product_reviews (
    review_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    body VARCHAR(1000) NOT NULL,
    is_hidden TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (review_id),
    UNIQUE KEY uq_review_purchase (order_id, product_id, user_id),
    KEY idx_reviews_product (product_id, is_hidden),
    CONSTRAINT fk_reviews_product FOREIGN KEY (product_id) REFERENCES products (product_id),
    CONSTRAINT fk_reviews_user FOREIGN KEY (user_id) REFERENCES users (user_id),
    CONSTRAINT fk_reviews_order FOREIGN KEY (order_id) REFERENCES orders (order_id),
    CONSTRAINT chk_review_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_batch_allocations (
    allocation_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    batch_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    PRIMARY KEY (allocation_id),
    UNIQUE KEY uq_order_batch_allocation (order_id, batch_id),
    KEY idx_order_batch_allocations_batch (batch_id),
    CONSTRAINT fk_order_batch_allocations_order FOREIGN KEY (order_id) REFERENCES orders (order_id) ON DELETE CASCADE,
    CONSTRAINT fk_order_batch_allocations_batch FOREIGN KEY (batch_id) REFERENCES product_batches (batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE staff_alerts (
    alert_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_key VARCHAR(120) NOT NULL,
    title VARCHAR(160) NOT NULL,
    body VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (alert_id),
    UNIQUE KEY uq_staff_alerts_event (event_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_status_history (
    history_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    changed_by INT UNSIGNED NULL,
    old_status ENUM(
        'pending_prescription',
        'awaiting_payment',
        'confirmed',
        'processing',
        'ready',
        'out_for_delivery',
        'completed',
        'cancelled',
        'rejected'
    ) NULL,
    new_status ENUM(
        'pending_prescription',
        'awaiting_payment',
        'confirmed',
        'processing',
        'ready',
        'out_for_delivery',
        'completed',
        'cancelled',
        'rejected'
    ) NOT NULL,
    note VARCHAR(255) NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (history_id),
    KEY idx_status_history_order (order_id, changed_at),
    KEY idx_status_history_user (changed_by),
    CONSTRAINT fk_status_history_order FOREIGN KEY (order_id) REFERENCES orders (order_id),
    CONSTRAINT fk_status_history_user FOREIGN KEY (changed_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
    movement_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    order_id INT UNSIGNED NULL,
    batch_id INT UNSIGNED NULL,
    receipt_id INT UNSIGNED NULL,
    adjustment_id INT UNSIGNED NULL,
    changed_by INT UNSIGNED NULL,
    change_qty INT NOT NULL,
    reason ENUM('restock', 'order', 'adjustment', 'return') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (movement_id),
    KEY idx_stock_product (product_id, created_at),
    KEY idx_stock_order (order_id),
    KEY idx_stock_batch (batch_id),
    KEY idx_stock_receipt (receipt_id),
    KEY idx_stock_adjustment (adjustment_id),
    KEY idx_stock_user (changed_by),
    CONSTRAINT fk_stock_product FOREIGN KEY (product_id) REFERENCES products (product_id),
    CONSTRAINT fk_stock_order FOREIGN KEY (order_id) REFERENCES orders (order_id) ON DELETE SET NULL,
    CONSTRAINT fk_stock_batch FOREIGN KEY (batch_id) REFERENCES product_batches (batch_id),
    CONSTRAINT fk_stock_receipt FOREIGN KEY (receipt_id) REFERENCES stock_receipts (receipt_id),
    CONSTRAINT fk_stock_adjustment FOREIGN KEY (adjustment_id) REFERENCES stock_adjustments (adjustment_id),
    CONSTRAINT fk_stock_user FOREIGN KEY (changed_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_threads (
    thread_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NULL,
    sender_name VARCHAR(150) NOT NULL,
    sender_email VARCHAR(190) NOT NULL,
    subject VARCHAR(160) NOT NULL,
    status ENUM('pending', 'in_progress', 'resolved') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (thread_id),
    KEY idx_support_threads_status (status, created_at),
    KEY idx_support_threads_email (sender_email, created_at),
    KEY idx_support_threads_user (user_id, created_at),
    CONSTRAINT fk_support_threads_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_posts (
    post_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    thread_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    author_name VARCHAR(150) NOT NULL,
    author_role ENUM('guest', 'customer', 'clinic', 'pharmacist', 'admin') NOT NULL,
    body VARCHAR(2000) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id),
    KEY idx_support_posts_thread (thread_id, created_at),
    CONSTRAINT fk_support_posts_thread FOREIGN KEY (thread_id) REFERENCES support_threads (thread_id),
    CONSTRAINT fk_support_posts_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE management_audit_events (
    event_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    area ENUM('product', 'account', 'supplier', 'stock') NOT NULL,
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

CREATE TABLE settings (
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT NOT NULL,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
