-- Clinic rejection reason, rejected status, and private registration-status link.
-- Additive. Does not update existing clinic rows, orders, payments, stock, or prescriptions.
-- Does not invent rejection reasons for clinics that were already declined.
-- Safe to run once, and safe to run again.
-- Do not run against panda_pharmacy until that is approved.
-- The Phase 3 activity table is separate. This file does not create or change it.

SET @status_type := (
    SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'status'
);
SET @status_sql := IF(
    @status_type IS NOT NULL AND LOCATE('rejected', @status_type) = 0,
    'ALTER TABLE users MODIFY status ENUM(''active'', ''pending'', ''suspended'', ''rejected'') NOT NULL DEFAULT ''active''',
    'SELECT 1'
);
PREPARE clinic_rejection_status FROM @status_sql;
EXECUTE clinic_rejection_status;
DEALLOCATE PREPARE clinic_rejection_status;

SET @reason_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinic_profiles' AND COLUMN_NAME = 'declined_reason'
);
SET @reason_sql := IF(
    @reason_exists = 0,
    'ALTER TABLE clinic_profiles ADD COLUMN declined_reason VARCHAR(500) NULL AFTER approved_at',
    'SELECT 1'
);
PREPARE clinic_rejection_reason FROM @reason_sql;
EXECUTE clinic_rejection_reason;
DEALLOCATE PREPARE clinic_rejection_reason;

SET @declined_at_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinic_profiles' AND COLUMN_NAME = 'declined_at'
);
SET @declined_at_sql := IF(
    @declined_at_exists = 0,
    'ALTER TABLE clinic_profiles ADD COLUMN declined_at DATETIME NULL AFTER declined_reason',
    'SELECT 1'
);
PREPARE clinic_rejection_at FROM @declined_at_sql;
EXECUTE clinic_rejection_at;
DEALLOCATE PREPARE clinic_rejection_at;

SET @token_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clinic_profiles' AND COLUMN_NAME = 'status_token_hash'
);
SET @token_sql := IF(
    @token_exists = 0,
    'ALTER TABLE clinic_profiles ADD COLUMN status_token_hash CHAR(64) NULL AFTER declined_at, ADD COLUMN status_token_expires DATETIME NULL AFTER status_token_hash, ADD UNIQUE KEY uq_clinic_status_token (status_token_hash)',
    'SELECT 1'
);
PREPARE clinic_rejection_token FROM @token_sql;
EXECUTE clinic_rejection_token;
DEALLOCATE PREPARE clinic_rejection_token;
