-- Product and account activity history.
-- Additive only. Does not update products, users, orders, payments, prescriptions, or stock.
-- Does not invent creators for records that already exist.
-- Apply to a database copy first. Do not run against panda_pharmacy until that is approved.

CREATE TABLE IF NOT EXISTS management_audit_events (
    event_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    area ENUM('product', 'account') NOT NULL,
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
