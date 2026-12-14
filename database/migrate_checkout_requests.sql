-- Checkout idempotency.
-- Additive only. Run once on a backup, then on the application database.
-- Do not run this against the live Panda Pharmacy database until that backup
-- has been taken and the migration has been approved.
--
-- The raw checkout key is never stored. key_hash is its SHA-256 hex digest.
-- The unique key makes a repeated submission return the existing order.
-- A new checkout key is a different purchase, including another purchase of
-- the same medicine. This table does not unique a customer and a product.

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
