-- Staff expiry alerts. Safe to run once on an existing database.
-- Opening this file does not change orders, payments, or batch quantities.

CREATE TABLE IF NOT EXISTS staff_alerts (
    alert_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_key VARCHAR(120) NOT NULL,
    title VARCHAR(160) NOT NULL,
    body VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (alert_id),
    UNIQUE KEY uq_staff_alerts_event (event_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
