-- Customer order notifications. Safe to run on an existing database.
-- Staff cash-receipt notices stay in admin_notifications.

CREATE TABLE IF NOT EXISTS customer_notifications (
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
