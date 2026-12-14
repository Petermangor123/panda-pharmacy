-- Separates the current pharmacist catalogue from medicines kept for order history.
-- Batch quantities, orders, payments, and prescriptions are not changed.

ALTER TABLE products
    ADD COLUMN catalogue_state ENUM('current', 'archived') NOT NULL DEFAULT 'current' AFTER is_active,
    ADD KEY idx_products_catalogue (catalogue_state, is_active);

ALTER TABLE product_batches
    ADD COLUMN received_on DATE NULL AFTER expiry_date;
