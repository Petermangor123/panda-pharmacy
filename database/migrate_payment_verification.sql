-- Non-destructive addition for staff cash receipts and administrator notifications.
-- Safe to inspect. The application applies it only when the columns and tables are missing.
-- Do not import this over a database you need to rebuild. It does not delete rows or reset order numbers.

ALTER TABLE payments
    ADD COLUMN confirmed_by INT UNSIGNED NULL AFTER status;

ALTER TABLE payments
    ADD CONSTRAINT fk_payments_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES users (user_id);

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
