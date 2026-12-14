-- Payment security constraints and audit events.
-- Additive only. Does not delete payments, does not update order rows,
-- and does not mark any order paid.
-- Apply to a database copy first. Do not run against panda_pharmacy
-- until that deployment is approved.

ALTER TABLE payments
    ADD COLUMN gateway_transaction_id VARCHAR(100) NULL AFTER provider_reference,
    ADD COLUMN verified_by ENUM('gateway', 'staff_receipt') NULL AFTER confirmed_by,
    ADD COLUMN paid_order_key INT UNSIGNED AS (IF(status = 'paid', order_id, NULL)) STORED,
    ADD UNIQUE KEY uq_payments_gateway_txn (gateway_transaction_id),
    ADD UNIQUE KEY uq_payments_one_paid (paid_order_key);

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
