# School server information needed before deployment

The deployment steps are in `docs/DEPLOYMENT.md`. This file is only the list of facts the school's IT department still has to supply. Do not invent them.

1. PHP version. The application needs PHP 8.1 or newer. This XAMPP project was prepared with PHP 8.2.12.
2. Extensions: `pdo_mysql`, `curl`, `openssl`, `mbstring`, `fileinfo`, `gd`, `json`, and `session`.
3. MySQL 8.0+ or MariaDB 10.4+. This XAMPP project uses MariaDB 10.4.32. Ask for the school's exact version.
4. Database host, port, database name, application username, password, and the host the user may connect from.
5. Whether IT creates the database, or the project account may create it.
6. The public hostname, any URL subdirectory, and whether TLS is already installed.
7. Whether the document root can be the application's `public/` directory.
8. If it cannot, whether Apache honours `.htaccess`. Nginx does not. IT must deny `app/`, `database/`, `docs/`, `tests/`, and `.env` in the server configuration.
9. A private directory, outside the document root, that PHP can write. Prescriptions and logs must not sit in `public/`.
10. PHP limits: `upload_max_filesize`, `post_max_size`, and `memory_limit`. Uploads need at least 8 MB.
11. Whether `display_errors` can be turned off and where the PHP log is written.
12. Whether outbound HTTPS from PHP to `api.paystack.com` is allowed.
13. Whether Paystack can call a public HTTPS callback and webhook on this host.
14. Who may approve live Paystack keys. Deployment uses test mode until that approval exists.
15. The backup directory and how long dumps are kept.

Do not import `database/seed.sql` or `database/panda_pharmacy_xampp.sql` onto the school server. Do not copy the local `root` account.
