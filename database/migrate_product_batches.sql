-- Batch and expiry tracking. Safe to run once on an existing database.
-- Current shelf quantities are copied into one batch per product with no recorded expiry.
-- Orders and payments are not changed.

CREATE TABLE IF NOT EXISTS product_batches (
    batch_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    batch_code VARCHAR(40) NOT NULL,
    expiry_date DATE NULL,
    quantity INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (batch_id),
    UNIQUE KEY uq_product_batch_code (product_id, batch_code),
    KEY idx_product_batches_expiry (product_id, expiry_date),
    CONSTRAINT fk_product_batches_product FOREIGN KEY (product_id) REFERENCES products (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_batch_allocations (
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

INSERT INTO product_batches (product_id, batch_code, expiry_date, quantity)
SELECT p.product_id, 'UNRECORDED', NULL, p.stock_qty
FROM products p
WHERE NOT EXISTS (
    SELECT 1 FROM product_batches b WHERE b.product_id = p.product_id
);
