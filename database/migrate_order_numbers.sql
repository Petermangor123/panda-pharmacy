-- Customer-facing order numbers start at 0010 and grow after 9999 (10000, 10001).
--
-- Existing orders are kept. order_id and every foreign key stay as they are.
-- Legacy references are renamed in order_id sequence, starting at 0010.
-- The next number is stored in order_counters and is not reset on restart.
-- Safe to run again: numeric order numbers, including those longer than four digits, are left unchanged.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS order_counters (
    counter_name VARCHAR(50) NOT NULL,
    next_number INT UNSIGNED NOT NULL,
    PRIMARY KEY (counter_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

START TRANSACTION;

UPDATE orders
SET order_ref = CONCAT('TMP', order_id)
WHERE order_ref NOT REGEXP '^[0-9]+$';

SET @next_number := 9;
UPDATE orders
SET order_ref = LPAD(@next_number := @next_number + 1, 4, '0')
WHERE order_ref LIKE 'TMP%'
ORDER BY order_id;

INSERT INTO order_counters (counter_name, next_number)
VALUES ('order', 10)
ON DUPLICATE KEY UPDATE counter_name = counter_name;

UPDATE order_counters
SET next_number = (
    SELECT next_value FROM (
        SELECT IFNULL(MAX(CAST(order_ref AS UNSIGNED)), 9) + 1 AS next_value
        FROM orders
    ) AS calculated
)
WHERE counter_name = 'order';

COMMIT;

ALTER TABLE orders
    MODIFY order_ref VARCHAR(20) NOT NULL;
