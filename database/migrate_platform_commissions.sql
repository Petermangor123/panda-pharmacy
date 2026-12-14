-- Seller-paid platform commission ledger.
-- Additive only. Does not change orders, payments, checkout totals, or Paystack rows.
-- Apply to the application database. Do not use this file to load test orders.

CREATE TABLE IF NOT EXISTS platform_commissions (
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

INSERT INTO settings (setting_key, setting_value)
VALUES ('commission_rate_bps', '500')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
