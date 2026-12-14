# Panda Pharmacy school-server deployment

This guide prepares a deployment. It does not deploy the application, and it does not turn on live Paystack payments.

Placeholders in angle brackets, such as `<school-host>`, must be replaced with values from the school's IT department. Do not invent a domain, server address, database password, filesystem path, or Paystack live key.

The local XAMPP site remains `http://localhost/panda-pharmacy/public/`. Its `.env` stays in Paystack test mode. Do not replace that file with live keys.

## 1. What the school must provide

Ask IT for each item before copying files.

| Item | Why it is required | Status |
|---|---|---|
| PHP version | The code uses PHP 8.1 syntax (`match`, `never`). This XAMPP machine runs PHP 8.2.12. | Confirm on the school server |
| PHP extensions | `pdo_mysql`, `curl`, `openssl`, `mbstring`, `fileinfo`, `gd`, `json`, `session` | Confirm |
| MySQL 8.0+ or MariaDB 10.4+ | The schema uses InnoDB, `utf8mb4`, enforced `CHECK` constraints, and a stored generated column. This XAMPP machine runs MariaDB 10.4.32. | Confirm the school version |
| Database host, port, name, user, and password | The application account needs `SELECT`, `INSERT`, `UPDATE`, and `DELETE` only | IT creates these |
| Client host for that user | Often `localhost` when PHP is on the same machine | IT confirms |
| Domain or subdomain, and any URL path | Used for `APP_BASE_URL`, the Paystack callback, and the webhook | Not yet known |
| TLS certificate | Live Mobile Money needs public HTTPS | Confirm whether it is already installed |
| Document root | Must be the application's `public/` directory | Confirm whether IT can set it |
| Private directory outside the document root | Prescriptions, logs, `.env`, and backups | Confirm PHP can read and write it |
| Writable directories | `public/assets/uploads/products/`, the private prescription directory, `app/logs/`, `app/storage/` | Confirm the PHP user |
| `AllowOverride` if Apache cannot set the document root | The root `.htaccess` denies `app/`, `database/`, `docs/`, and `tests/` | Confirm |
| Outbound HTTPS from PHP to `api.paystack.com` | Payment initialization and verification | Confirm it is not blocked |
| Inbound HTTPS to the callback and webhook | Paystack must reach the school server | Confirm |
| Upload limits | At least `upload_max_filesize` and `post_max_size` of 8M | Confirm |
| `display_errors` | Must be `Off` in production. Errors go to the private log | Confirm |
| Backup schedule and where dumps are stored | Dumps must not be inside the document root | IT confirms the policy |
| Timezone | Set `APP_TIMEZONE` only after the pharmacy confirms it | Not assumed |

The school server is not assumed to be XAMPP. Apache and Nginx examples below are requirements, not a claim about which server the school runs.

SSH, Composer, Node.js, and a cron job are not required. Expiry review runs when a pharmacist or administrator opens the expiry page.

## 2. PHP, database, and web server

Minimum PHP is 8.1. Enable the extensions in the table above. Set:

```
display_errors = Off
log_errors = On
upload_max_filesize = 8M
post_max_size = 8M
```

Recommended database collation is `utf8mb4` / `utf8mb4_unicode_ci`.

### Preferred document root

Point the virtual host at the `public/` directory. Then the site URL has no `/public` segment, and `app/`, `database/`, `tests/`, `.env`, and logs are outside the web root.

Apache, with the paths IT provides:

```apache
<VirtualHost *:443>
    ServerName <school-host>
    DocumentRoot <app-root>/public
    SSLEngine on
    # SSL certificate paths come from IT.

    <Directory <app-root>/public>
        AllowOverride All
        Require all granted
        DirectoryIndex index.php
        Options -Indexes
    </Directory>

    # PHP must still be able to read <app-root>/app and write the private directories.
</VirtualHost>
```

Nginx equivalent:

```nginx
server {
    listen 443 ssl;
    server_name <school-host>;
    root <app-root>/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass <php-fpm-socket-or-port>;
    }

    location ~ /\.(env|git) {
        deny all;
    }
}
```

`try_files` falling back to `index.php` is optional. Each page is its own PHP file, so a request for `/checkout.php` is a real file. Do not route Paystack's callback through a different front controller.

Deny web access to `<app-root>/app`, `<app-root>/database`, `<app-root>/docs`, `<app-root>/tests`, and `<app-root>/.env` if those directories can be reached by another server block.

### If the document root cannot be `public/`

This is the XAMPP layout: the site is served as `/panda-pharmacy/public/`. Use it on the school server only when IT cannot change the document root.

Keep the project root's `.htaccess` in place. It denies `app/`, `database/`, `docs/`, and `tests/`. `tests/.htaccess`, `app/.htaccess`, and `database/.htaccess` also deny access. This works when Apache allows `.htaccess` overrides. Nginx ignores `.htaccess`, so IT must copy those denies into the Nginx configuration. Do not rely on `.htaccess` alone on Nginx.

Set `APP_BASE_URL` to the full public URL, including `/public` when that segment is part of the URL.

## 3. Environment variables

Copy `app/config/config.sample.php` to `app/config/config.php` on the server. Leave the sample database password empty. Put the real values in `.env` or in the process environment, not in Git.

Copy `.env.example` to `.env` and replace the placeholders. A non-empty process variable overrides `.env`. A non-empty `.env` value overrides `config.php`. Empty values do not override, so the local XAMPP `config.php` keeps working when those keys are absent.

`APP_ENV=production` forces `app.debug` off even if `APP_DEBUG=true`.

| Variable | Purpose |
|---|---|
| `APP_ENV` | `local`, `staging`, or `production` |
| `APP_BASE_URL` | Public site URL, used to derive the base path when `APP_BASE_PATH` is empty |
| `APP_BASE_PATH` | URL path only, such as `panda-pharmacy/public`. Leave empty when `public/` is the document root |
| `APP_DEBUG` | `true` shows error detail. Ignored when `APP_ENV=production` |
| `APP_FORCE_HTTPS` | Redirect HTTP to HTTPS and send HSTS. Set `true` only after TLS works |
| `APP_TRUST_PROXY` | Trust `X-Forwarded-Proto`. Set `true` only behind the school's TLS proxy |
| `APP_TIMEZONE` | A PHP timezone name. Leave empty to keep the value in `config.php` |
| `DB_HOST` | Database host |
| `DB_PORT` | Database port |
| `DB_NAME` | Database name |
| `DB_USER` | Application database user |
| `DB_PASSWORD` | Application database password |
| `GUEST_ACCESS_PEPPER` | 64 hex characters. Generate a new value. Do not copy the local pepper |
| `PAYSTACK_MODE` | `test` or `live`. Leave `test` until live use is approved |
| `PAYSTACK_PUBLIC_KEY` | `pk_test_...` or, later, `pk_live_...` |
| `PAYSTACK_SECRET_KEY` | `sk_test_...` or, later, `sk_live_...`. Server-side only |
| `PAYSTACK_CURRENCY` | `GHS` |
| `PAYSTACK_CALLBACK_URL` | Public HTTPS URL of `paystack/callback.php` |
| `PAYSTACK_WEBHOOK_URL` | The same URL registered in the Paystack dashboard. The application does not call it |
| `PRODUCT_UPLOADS_DIR` | Optional absolute path of the public product-image directory |
| `PRESCRIPTIONS_DIR` | Optional absolute path outside `public/` |
| `LOG_DIR` | Optional absolute path outside `public/` |
| `STORAGE_DIR` | Optional absolute path outside `public/` for the login throttle file |

`PANDA_DB_NAME` is for isolated test runs only. Do not set it on the school web server.

Generate a guest pepper on the server:

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

## 4. Create the database

Use an empty database. `database/schema.sql` drops and recreates every application table. Do not import it over a database that already has orders.

```sql
CREATE DATABASE <db-name> CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Import, with an administrator account:

```text
mysql -h <db-host> -u <admin-user> -p <db-name> < database/schema.sql
```

Do not import:

- `database/seed.sql` (demo accounts and sample products)
- `database/panda_pharmacy_xampp.sql` (a local dump with orders and password hashes)
- `database/migrate_*.sql` after `schema.sql` (those changes are already in the schema)
- `database/production_grants.example.sql` as application data

The `migrate_*.sql` and `database/migrate_*.php` files are only for an older database that was created before the current schema. They are not the school installation path.

Then edit `database/production_grants.example.sql`, replace the placeholders, and run it as an administrator. Put that user and password in `.env`.

Do not copy the XAMPP `root` account with an empty password.

Historical SSP rows and current GHS rows can exist together. A fresh school database has neither until real data is entered. Do not convert SSP amounts into GHS.

## 5. Files and permissions

| Path | Web access | PHP access |
|---|---|---|
| `public/` | Document root | Read |
| `public/assets/uploads/products/` | Images only. PHP files are denied | Write. Names are random. Images are re-encoded |
| `app/private_uploads/prescriptions/` | Denied | Write. PDF and re-encoded images only |
| `app/logs/` | Denied | Write |
| `app/storage/` | Denied | Write |
| `app/config/config.php` | Denied | Read |
| `.env` | Denied | Read |
| `tests/` | Denied | Not used on the server |
| `database/` | Denied | Not served |
| `app/storage/backups/` | Denied | Keep dumps here only on a private disk, or outside the project |

If IT supplies different private paths, set `PRESCRIPTIONS_DIR`, `LOG_DIR`, and `STORAGE_DIR`. A path inside `public/` is ignored. Leave `PRODUCT_UPLOADS_DIR` empty unless the public upload directory is mounted elsewhere. Product image URLs stay under `assets/uploads/products/`.

Uploaded prescriptions are stored under random 32-character hex names. The download script rejects any other name and any path outside the prescription directory.

## 6. Paystack

Leave `PAYSTACK_MODE=test` and the current test keys until a named person approves live charges.

Local callback used for the verified test order:

`http://localhost/panda-pharmacy/public/paystack/callback.php`

On the school server, both of these must be public HTTPS addresses. The path depends on the document root.

When `public/` is the document root:

- Callback: `https://<school-host>/paystack/callback.php`
- Webhook: `https://<school-host>/paystack/webhook.php`

When the site stays in a subdirectory:

- Callback: `https://<school-host>/<path-to-public>/paystack/callback.php`
- Webhook: `https://<school-host>/<path-to-public>/paystack/webhook.php`

Register the webhook in the Paystack dashboard. Put the same callback in `PAYSTACK_CALLBACK_URL`. `http://localhost` is accepted only while `PAYSTACK_MODE=test`.

Checkout sends Mobile Money only (`MTN`, `AirtelTigo`, and `Telecel` are chosen on Paystack's page). The amount is the order total in pesewas. The callback and the webhook both ask Paystack to verify the reference, amount, and `GHS` currency. A second paid row for the same order is rejected. Opening the callback URL does not mark an order paid.

### Confirm with Paystack before live mode

Do not treat the test payment for order 0032 as live approval.

- The merchant account is approved for live Ghana cedi Mobile Money, not only test mode.
- Settlement currency is GHS and the settlement account is the one the pharmacy expects.
- Whether a platform may collect a pharmacy partner's funds and settle them separately. This application does not create Paystack subaccounts, splits, or transfers.
- The live callback and webhook URLs are saved on that same merchant.
- A live key pair exists and will be placed only in the server `.env` or process environment.

Switching later means changing `PAYSTACK_MODE` to `live` and replacing both keys with the `pk_live_` and `sk_live_` pair. No PHP file needs to change. Do not do that as part of this deployment package.

## 7. Application settings after install

Sign in with accounts created on the server. Do not reuse local demo passwords.

Before customers can order:

- Create the administrator and pharmacist accounts and disable any imported demo accounts.
- Enter real medicines, prices in GHS, opening stock, batch codes, and expiry dates through the pharmacist screens.
- Save a GHS delivery fee before offering delivery. While `delivery_fee_currency` is not `GHS`, delivery checkout is refused. Collection and Mobile Money do not use that fee.
- Set the pharmacy name, address, and hours in settings. The local database still contains Juba demonstration values. A new database starts from the schema defaults.
- The platform commission rate is 500 basis points (5%) of the medicine subtotal on a completed, paid, GHS customer order. Delivery fees and clinic bulk orders are excluded. Customers do not see the commission. There is no automatic partner payout.

## 8. Backup and restore

Run this from a trusted machine. Do not put the dump in `public/`.

```text
mysqldump --single-transaction --routines --host=<db-host> --user=<admin-user> --password <db-name> > <private-backup-dir>/panda-pharmacy-<date>.sql
```

Restore only into a database you intend to replace:

```text
mysql --host=<db-host> --user=<admin-user> --password <db-name> < <private-backup-dir>/panda-pharmacy-<date>.sql
```

Practice one restore onto a spare database before the site takes real orders. The application user should not be the account that runs dumps if IT can provide a separate backup account.

There is no scheduled job in this project. The school's backup policy has to cover the database and the private prescription directory.

## 9. Deployment sequence

1. Collect the values in section 1. Stop if the document root, PHP version, or private storage path is unknown.
2. Copy the project to `<app-root>` without `.env`, `app/config/config.php`, `tests/`, local logs, and `database/panda_pharmacy_xampp.sql`.
3. Create `config.php` from the sample and `.env` from `.env.example`.
4. Create an empty database, import `database/schema.sql`, then run the edited grants.
5. Set the document root to `public/`, or confirm `.htaccess` denies on Apache.
6. Install TLS. Then set `APP_FORCE_HTTPS=true`. Set `APP_TRUST_PROXY=true` only if IT terminates TLS in front of PHP.
7. Set file permissions. Confirm the checks in section 10.
8. Leave Paystack in test mode. Register the HTTPS webhook. Complete one test Mobile Money payment and one abandoned payment.
9. Ask Paystack the questions in section 6 before any later change to live keys.
10. Create staff accounts, enter real stock, and take a backup.

## 10. Post-deployment checks

- `https://<school-host>/` shows the shop. Styles and images load.
- `https://<school-host>/../.env`, `/app/`, `/database/`, and `/tests/` are not reachable. If `public/` is the document root, those URLs should not exist on the site at all.
- A customer can browse, add a basket item, and open checkout. Phone number and order notes are optional. An international number is accepted. A guest Mobile Money order still requires an email.
- Paystack test checkout opens `https://checkout.paystack.com/` and does not complete a live charge.
- After a test success, the order has one paid payment, stock reserved once, and the order still awaiting fulfilment. The Paystack dashboard shows the same reference, GHS amount, and pesewa total.
- A pharmacist can review a prescription and fulfil an order. An administrator can open commission, payments, clinics, and users. A customer receives access denied on those URLs.
- Product images are the re-encoded files. A prescription URL guessed from `public/` returns 403 or 404.
- PHP errors are not shown in the browser. They are written to the private log.

## 11. Local checks that do not touch the school server

Isolated PHP tests are listed in the deployment report from the machine that prepared this package. They refuse to run against `panda_pharmacy` unless the test names that database on purpose. Do not point `PANDA_DB_NAME` at the school database.

## 12. Rollback

If the new copy of the files cannot serve the shop, keep the previous copy of the project on disk and point the document root or URL path back at that copy. Restore the database only from a dump taken immediately before the change, using the restore command in section 8.

Do not restore a local XAMPP dump onto the school database. Do not import `database/seed.sql` as a rollback. After a rollback, leave Paystack in the same mode it was in before the change, and confirm that the webhook URL still matches the live callback.

A paid Paystack order can still show fulfilment as awaiting collection. That is expected: payment confirmation does not complete the order. The fulfilment status is `Paid, awaiting fulfilment` until a pharmacist confirms it. Do not treat that as a failed payment.
