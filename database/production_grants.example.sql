-- Least-privilege account for the running application.
-- Replace every placeholder before running this. Do not run it on XAMPP.
-- Do not import it into the application database. An administrator runs it once.
-- The application user does not receive DROP, ALTER, CREATE, or GRANT.
-- Import database/schema.sql with an administrator account before these grants.

CREATE USER IF NOT EXISTS 'PANDA_DB_USER'@'PANDA_DB_CLIENT_HOST' IDENTIFIED BY 'PANDA_DB_PASSWORD';

GRANT SELECT, INSERT, UPDATE, DELETE
    ON `PANDA_DB_NAME`.*
    TO 'PANDA_DB_USER'@'PANDA_DB_CLIENT_HOST';

FLUSH PRIVILEGES;
