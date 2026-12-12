# Panda Pharmacy — Ashesi FileZilla upload guide

This guide prepares an upload. It does not connect to Ashesi, and it does not deploy the site.

The packaged copy is `dist/ashesi-deployment/`. Leave the original XAMPP project in place.

## 1. Exact files and folders to upload

From `dist/ashesi-deployment/`:

| Local folder | What it contains |
|---|---|
| `public_html/` | Shop pages, staff pages, CSS, JavaScript, logo, empty product-image folder |
| `private/` | PHP application code, empty prescription, log, and storage folders |
| `deployment/` | Schema, grants template, `.env` template, this installation material |

Do not upload `deployment/` into `public_html`.

## 2. Exact destination directories

Ashesi hosting uses `/public_html` as the web root. Typical cPanel accounts also allow a sibling folder next to `public_html`. This package requires that sibling folder.

On the server, after FileZilla is connected to the account home (the folder that contains `public_html`, not only the inside of `public_html`):

1. Confirm you can see `public_html` and that you can create a folder next to it. If FileZilla only opens inside `public_html` and cannot go up one level, stop. Prescriptions and `.env` must not go in the web root.
2. Create `panda-private` next to `public_html`.
3. Upload the contents of `dist/ashesi-deployment/private/` into `panda-private/`. The result must be `panda-private/app/includes/bootstrap.php`.
4. Upload the contents of `dist/ashesi-deployment/public_html/` into `public_html/`. Replace existing files only when IT confirms the directory is empty or reserved for this project.
5. Keep `deployment/` on your computer. Use it for MySQL import. Do not place it on the web.

Expected server layout:

```text
<account-home>/
  public_html/
    index.php
    app-path.php
    assets/
    admin/
    pharmacist/
    clinic/
    paystack/
  panda-private/
    app/
      includes/
      config/
      logs/
      storage/
      private_uploads/prescriptions/
      .env                 (created on the server, never from this package)
      config/config.php    (copied from the sample on the server)
```

`public_html/app-path.php` already points at `../panda-private/app`. Change that file only if IT requires a different sibling name.

## 3. Files that must never be uploaded publicly

Never place these in `public_html`:

- `.env`
- `app/config/config.php`
- database dumps or `.sql` files
- `app/storage/backups/`
- `tests/`
- `docs/`
- prescription PDFs or images
- `app/logs/`
- local XAMPP `app/config/config.php`
- this project's `.git` folder
- `database/seed.sql`
- `database/panda_pharmacy_xampp.sql`

Product images belong in `public_html/assets/uploads/products/`. That folder in the package is empty except for `.htaccess`. Upload new product photos through the pharmacist form after go-live, or copy only images that belong to the production catalogue.

## 4. Database setup

Do this in the Ashesi MySQL panel or with the credentials IT provides. Do not use the local XAMPP `root` account.

1. Create an empty database. Collation `utf8mb4_unicode_ci`.
2. Create an application user that may connect from the web server. Grant only `SELECT`, `INSERT`, `UPDATE`, and `DELETE` on that database.
3. Import `dist/ashesi-deployment/deployment/schema.sql` with an administrator account. That file is the complete current schema. Do not import `migrate_*.sql` after it.
4. Edit `deployment/production_grants.example.sql` locally, replace the placeholders, and run it as an administrator if the panel did not already create the restricted user.
5. Put the database name, user, and password in `panda-private/app/.env`.

Do not import:

- `database/seed.sql`
- `database/panda_pharmacy_xampp.sql`
- any file from `app/storage/backups/`

A fresh Ashesi database has no medicines, no staff passwords, and no orders until they are created on the server. Historical SSP rows from the local XAMPP site stay on XAMPP unless a separately approved production dump is imported later. This package does not include that dump.

## 5. Environment configuration

On a trusted machine, copy `dist/ashesi-deployment/deployment/env.example` to a local working file, fill the placeholders, then upload it as `panda-private/app/.env`.

Copy `panda-private/app/config/config.sample.php` to `panda-private/app/config/config.php` on the server. Leave passwords out of `config.php`.

Generate a guest pepper:

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Put that 64-character hex value in `GUEST_ACCESS_PEPPER`.

Set:

- `APP_ENV=production` (this forces debug off)
- `APP_BASE_URL` to the public HTTPS URL IT provides
- `APP_BASE_PATH` empty when the site is the document root of `public_html`
- `APP_FORCE_HTTPS=true` only after HTTPS works
- `APP_TRUST_PROXY=true` only if IT terminates TLS in front of PHP
- `PAYSTACK_MODE=test`
- test Paystack keys, not live keys
- callback and webhook URLs on HTTPS, matching the public host

Leave `PRESCRIPTIONS_DIR`, `LOG_DIR`, and `STORAGE_DIR` empty to use `panda-private/app/private_uploads/prescriptions`, `panda-private/app/logs`, and `panda-private/app/storage`. Those paths are outside `public_html`.

## 6. File permissions

Ask IT which system user PHP runs as. Typical shared hosting already lets PHP write inside the account.

PHP must write:

- `public_html/assets/uploads/products/`
- `panda-private/app/private_uploads/prescriptions/`
- `panda-private/app/logs/`
- `panda-private/app/storage/`

PHP must read `panda-private/app/` and `.env`.

Directories `755` and files `644` are the usual starting point. Do not set `777` unless IT requires it and then only on the four writable directories.

## 7. HTTPS

Live Mobile Money needs public HTTPS. Leave `APP_FORCE_HTTPS=false` until the certificate works. Then set it to `true`.

Paystack test mode can use HTTPS as soon as the host has a certificate. Do not switch `PAYSTACK_MODE` to `live` in this package.

## 8. How to verify deployment

After upload, from a browser:

1. Open the public URL. The shop should load with CSS and the logo.
2. `https://<host>/app-path.php` should not print paths if PHP runs; if the source is visible, PHP is not executing.
3. `https://<host>/../panda-private/app/.env` must not be downloadable. If it is, stop and move `.env` or ask IT to deny that path.
4. Register a test customer, add a medicine only after staff accounts exist, and place a Paystack **test** checkout. Do not complete a live charge.
5. Sign in as pharmacist (after creating that account with `app/cli/set_staff_password.php` over SSH or a local PHP CLI against the production database). Confirm prescription files are not listed under `public_html`.
6. Confirm `https://<host>/admin/users.php` redirects an anonymous visitor to sign-in.

Create the first administrator and pharmacist on the server. Do not copy local password hashes.

## 9. Rollback

Keep the previous `public_html` files and the previous `panda-private` folder if they existed. Restore from those copies. Restore the database only from a dump taken immediately before the upload, using an administrator MySQL account.

Do not roll back by importing the XAMPP dump.

## 10. Common errors

| Problem | Likely cause | What to do |
|---|---|---|
| White page or “configuration is missing” | `config.php` was not copied, or `app-path.php` points at the wrong folder | Confirm `panda-private/app/includes/bootstrap.php` exists and `public_html/app-path.php` uses that path |
| CSS missing | Files were uploaded into a subfolder of `public_html` | The site files must sit directly in `public_html`, not `public_html/public` |
| Database error | Wrong host, name, user, or password in `.env` | Use the Ashesi MySQL values, not XAMPP `root` |
| Cannot create `panda-private` | FileZilla is jailed inside `public_html` | Stop. Do not put `.env` or prescriptions in `public_html`. Ask IT for account-home access |
| Paystack will not start | Callback is not HTTPS in production, or keys are live | Keep `PAYSTACK_MODE=test` and an `https://` callback |
| 500 after login | Session cookie path or HTTPS mismatch | Set `APP_BASE_URL` to the real public URL and match HTTP/HTTPS |
| Images upload then 404 | Product upload directory is not writable | Check `public_html/assets/uploads/products/` |

## 11. Server facts still required from Ashesi IT

- PHP 8.1 or newer, with `pdo_mysql`, `curl`, `openssl`, `mbstring`, `fileinfo`, `gd`, `json`, `session`
- Exact public hostname and whether HTTPS is already installed
- Whether FileZilla can write next to `public_html`
- MySQL host, database name, user, password, and client host
- `upload_max_filesize` and `post_max_size` of at least 8M
- Whether outbound HTTPS to `api.paystack.com` is allowed
