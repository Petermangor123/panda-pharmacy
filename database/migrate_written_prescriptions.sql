-- Written prescription details alongside the existing private document upload.
-- Additive. Existing prescription rows stay document submissions.
-- Does not change orders, payments, stock, users, or the order counter.
-- Safe to run once, and safe to run again.

SET @status_type := (
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions' AND COLUMN_NAME = 'status'
);
SET @status_sql := IF(
    @status_type IS NOT NULL AND LOCATE('info_requested', @status_type) = 0,
    'ALTER TABLE prescriptions MODIFY status ENUM(''pending'', ''approved'', ''rejected'', ''info_requested'') NOT NULL DEFAULT ''pending''',
    'SELECT 1'
);
PREPARE written_rx_status FROM @status_sql;
EXECUTE written_rx_status;
DEALLOCATE PREPARE written_rx_status;

SET @file_nullable := (
    SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions' AND COLUMN_NAME = 'file_path'
);
SET @file_sql := IF(
    @file_nullable = 'NO',
    'ALTER TABLE prescriptions MODIFY file_path VARCHAR(255) NULL',
    'SELECT 1'
);
PREPARE written_rx_file FROM @file_sql;
EXECUTE written_rx_file;
DEALLOCATE PREPARE written_rx_file;

SET @name_nullable := (
    SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions' AND COLUMN_NAME = 'original_name'
);
SET @name_sql := IF(
    @name_nullable = 'NO',
    'ALTER TABLE prescriptions MODIFY original_name VARCHAR(255) NULL',
    'SELECT 1'
);
PREPARE written_rx_name FROM @name_sql;
EXECUTE written_rx_name;
DEALLOCATE PREPARE written_rx_name;

SET @kind_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions' AND COLUMN_NAME = 'submission_kind'
);
SET @kind_sql := IF(
    @kind_exists = 0,
    'ALTER TABLE prescriptions ADD COLUMN submission_kind ENUM(''document'', ''written'') NOT NULL DEFAULT ''document'' AFTER original_name',
    'SELECT 1'
);
PREPARE written_rx_kind FROM @kind_sql;
EXECUTE written_rx_kind;
DEALLOCATE PREPARE written_rx_kind;

SET @doctor_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prescriptions' AND COLUMN_NAME = 'doctor_name'
);
SET @doctor_sql := IF(
    @doctor_exists = 0,
    'ALTER TABLE prescriptions ADD COLUMN doctor_name VARCHAR(150) NULL AFTER submission_kind, ADD COLUMN facility_name VARCHAR(180) NULL AFTER doctor_name, ADD COLUMN prescribed_on DATE NULL AFTER facility_name, ADD COLUMN medicine_text VARCHAR(255) NULL AFTER prescribed_on, ADD COLUMN strength_dosage VARCHAR(180) NULL AFTER medicine_text, ADD COLUMN frequency_duration VARCHAR(180) NULL AFTER strength_dosage, ADD COLUMN instructions TEXT NULL AFTER frequency_duration',
    'SELECT 1'
);
PREPARE written_rx_details FROM @doctor_sql;
EXECUTE written_rx_details;
DEALLOCATE PREPARE written_rx_details;
