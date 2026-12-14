-- Speeds product sales reports that filter paid orders by the day the order was placed.
-- Safe to run once. Skip it if idx_orders_payment_created already exists.
ALTER TABLE orders
    ADD INDEX idx_orders_payment_created (payment_status, created_at);
