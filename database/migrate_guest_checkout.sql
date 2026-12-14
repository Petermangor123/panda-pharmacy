-- Guest checkout.
-- Additive only. Run once on a backup, then on the application database.
-- Do not run this against the live Panda Pharmacy database until that backup
-- has been taken and the migration has been approved.
--
-- A guest order has no user account. orders.user_id becomes nullable.
-- The guest's name is stored once, on the order. The phone stays in contact_phone.
-- The access code is not stored. Only its SHA-256 hash is stored.
-- prescriptions.uploaded_by becomes nullable so a guest can submit a file
-- without being attached to another person's account.

ALTER TABLE orders
    MODIFY user_id INT UNSIGNED NULL,
    ADD COLUMN guest_name VARCHAR(150) NULL AFTER user_id;

ALTER TABLE orders
    ADD CONSTRAINT chk_orders_owner CHECK (
        (user_id IS NOT NULL AND guest_name IS NULL)
        OR (user_id IS NULL AND guest_name IS NOT NULL)
    );

ALTER TABLE prescriptions
    MODIFY uploaded_by INT UNSIGNED NULL;

CREATE TABLE guest_order_access (
    order_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (order_id),
    UNIQUE KEY uq_guest_access_hash (token_hash),
    CONSTRAINT fk_guest_access_order FOREIGN KEY (order_id) REFERENCES orders (order_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guest_lookup_attempts (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash CHAR(64) NOT NULL,
    subject_hash CHAR(64) NULL,
    attempted_at DATETIME NOT NULL,
    PRIMARY KEY (attempt_id),
    KEY idx_guest_lookup_ip (ip_hash, attempted_at),
    KEY idx_guest_lookup_subject (subject_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
