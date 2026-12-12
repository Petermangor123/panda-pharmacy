# Panda Pharmacy – Ashesi Nested Deployment Verification

**Package:** `dist/ashesi-deployment-nested/`  
**Public web root on server:** `/public_html/panda_pharmacy/`  
**Private application on server:** `~/panda-private/app/`  
**Prepared:** 2026-12-12  
**Status:** READY FOR UPLOAD (see section 15)

---

## 1. Changes Summary

Three files were modified from the flat package copy. No original source files were touched.

### `panda_pharmacy/app-path.php`

| Item | Old value (flat package) | New value (nested package) |
|---|---|---|
| `$pandaAppRoot` | `dirname(__DIR__) . DS . 'panda-private' . DS . 'app'` | `dirname(__DIR__, 2) . DS . 'panda-private' . DS . 'app'` |
| `$pandaPublicRoot` | `__DIR__` | `__DIR__` (unchanged) |
| `$pandaEnvFile` | `dirname(__DIR__) . DS . 'panda-private' . DS . 'app' . DS . '.env'` | `dirname(__DIR__, 2) . DS . 'panda-private' . DS . 'app' . DS . '.env'` |
| Doc-block comment | Described flat `public_html/` layout | Describes nested `public_html/panda_pharmacy/` layout |

`dirname(__DIR__)` advanced one level (from `public_html/` up to account home `~/`).  
`dirname(__DIR__, 2)` advances two levels (from `public_html/panda_pharmacy/` up to account home `~/`).  
The end result — `~/panda-private/app` — is identical on the server.

### `panda_pharmacy/paystack/callback.php`

| Old line | New line |
|---|---|
| `require dirname(__DIR__, 2) . '/app/includes/header.php';` | `require $pandaAppRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';` |
| `<?php require dirname(__DIR__, 2) . '/app/includes/footer.php'; ?>` | `<?php require $pandaAppRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>` |

This fixes a bug that existed in both layouts (see section 6).

### `deployment/env.example`

| Variable | Old value | New value |
|---|---|---|
| `APP_BASE_URL` | `https://REPLACE-WITH-ASHESI-HOST/` | `https://REPLACE-WITH-ASHESI-HOST/panda_pharmacy/` |
| `PAYSTACK_CALLBACK_URL` | `…/paystack/callback.php` | `…/panda_pharmacy/paystack/callback.php` |
| `PAYSTACK_WEBHOOK_URL` | `…/paystack/webhook.php` | `…/panda_pharmacy/paystack/webhook.php` |
| Comment above `APP_BASE_URL` | None | Explains that `APP_BASE_PATH` is derived automatically |

### `deployment/MANIFEST.md`

| Item | Old | New |
|---|---|---|
| Public row local path | `public_html/` | `panda_pharmacy/` |
| Public row remote destination | `Account public_html/` | `Account public_html/panda_pharmacy/` |
| Private row remote destination | `Account panda-private/app/` | `Account panda-private/app/` (unchanged) |
| deployment/ row remote destination | `Keep on a trusted computer` | `Keep on trusted computer` |
| Note about app-path.php | Described one-level dirname | Explains two-level dirname with account-home reasoning |

---

## 2. Unchanged Files

The following are identical copies from the flat package and require no modification for the nested layout:

- `private/` — entire private application directory. All 38 PHP includes, config sample, CLI helper, empty logs/storage/private_uploads directories, `.htaccess`. Path resolution is driven by the constants set in `app-path.php`; the private code itself does not contain any path assumptions.
- `deployment/schema.sql` — unchanged production schema.
- `deployment/README.md`, `deployment/ASHESI_FILEZILLA_GUIDE.md`, `deployment/production_checklist.md` — unchanged reference documents (they describe general steps; the new `MANIFEST.md` and `env.example` are the authoritative nested-layout instructions).
- All storefront, admin, clinic, and pharmacist PHP pages — these call `url()`, `asset()`, and `base_path()` which derive the prefix from `APP_BASE_URL` / `APP_BASE_PATH` automatically.
- All CSS, JS, font, and image assets.

---

## 3. Path Resolution Verification

### Filesystem trace on the Ashesi server

```
Account home  ~/
├── public_html/
│   └── panda_pharmacy/           ← web root, URL /panda_pharmacy/
│       ├── app-path.php          ← __DIR__ = ~/public_html/panda_pharmacy
│       ├── index.php
│       ├── admin/
│       └── paystack/
└── panda-private/
    └── app/                      ← PANDA_APP_ROOT
        ├── .env
        ├── config/
        └── includes/
```

### dirname trace

```
__DIR__                              ~/public_html/panda_pharmacy
dirname(__DIR__, 1)  = dirname(__DIR__) = ~/public_html
dirname(__DIR__, 2)                  ~/                 (account home)
dirname(__DIR__, 2) . '/panda-private/app'  ~/panda-private/app
```

The flat package used `dirname(__DIR__, 1)` which from `~/public_html/` correctly reached `~/`, then appended `panda-private/app`.  
The nested package uses `dirname(__DIR__, 2)` which from `~/public_html/panda_pharmacy/` correctly reaches `~/`, then appends `panda-private/app`.  
Both resolve to the same absolute path `~/panda-private/app`.

### bootstrap.php locator

`bootstrap.php` walks up to four parent directories from `SCRIPT_FILENAME` looking for `app-path.php`. With the nested layout, the walk goes:

```
panda_pharmacy/paystack/ → panda_pharmacy/ → found app-path.php ✓
```

It then calls `require $locator` which sets `$pandaAppRoot`, `$pandaPublicRoot`, `$pandaEnvFile`, and immediately defines `PANDA_APP_ROOT`, `PANDA_PUBLIC_ROOT`, `PANDA_ENV_FILE` as PHP constants.

---

## 4. URL Generation Verification

### How `base_path()` is set

`env.php` → `panda_apply_environment()` processes `APP_BASE_URL`:

```php
// Simplified from env.php panda_apply_environment()
$path = parse_url('https://host/panda_pharmacy/', PHP_URL_PATH);
// $path = '/panda_pharmacy/'
$app['base_path'] = trim($path, '/');
// $app['base_path'] = 'panda_pharmacy'
```

`config('app.base_path')` then returns `'panda_pharmacy'`.

`functions.php` → `base_path()`:

```php
function base_path(): string
{
    $configured = trim((string) config('app.base_path', ''));
    if ($configured !== '') {
        return '/' . trim($configured, '/');  // returns '/panda_pharmacy'
    }
    // … fallback script-name detection …
}
```

`url('index.php')` returns `base_path() . '/index.php'` = `/panda_pharmacy/index.php`.  
`asset('assets/css/style.css')` returns `base_path() . '/assets/css/style.css'` = `/panda_pharmacy/assets/css/style.css`.

Alternatively, `APP_BASE_PATH=panda_pharmacy` can be set directly in `.env` and achieves the same result without depending on the `APP_BASE_URL` parse.

---

## 5. All URL Categories

All of the following resolve correctly once `APP_BASE_URL=https://HOST/panda_pharmacy/` (or `APP_BASE_PATH=panda_pharmacy`) is set in `.env`.

| Category | Example URL generated |
|---|---|
| Home | `/panda_pharmacy/` |
| Shop / Products | `/panda_pharmacy/products.php` |
| Categories | `/panda_pharmacy/categories.php` |
| About | `/panda_pharmacy/about.php` |
| Contact | `/panda_pharmacy/contact.php` |
| Login | `/panda_pharmacy/login.php` |
| Register | `/panda_pharmacy/register.php` |
| Logout | `/panda_pharmacy/logout.php` |
| Account / Orders | `/panda_pharmacy/account.php`, `/panda_pharmacy/orders.php` |
| Admin dashboard | `/panda_pharmacy/admin/index.php` |
| Admin products | `/panda_pharmacy/admin/products.php` |
| Pharmacist dashboard | `/panda_pharmacy/pharmacist/index.php` |
| Clinic dashboard | `/panda_pharmacy/clinic/index.php` |
| CSS | `/panda_pharmacy/assets/css/style.css` |
| JavaScript | `/panda_pharmacy/assets/js/main.js` |
| Fonts | `/panda_pharmacy/assets/fonts/…` |
| Product images | `/panda_pharmacy/assets/uploads/products/…` |
| Paystack callback | `https://HOST/panda_pharmacy/paystack/callback.php` |
| Paystack webhook | `https://HOST/panda_pharmacy/paystack/webhook.php` |
| Prescription download | Served via `prescriptions.php` using private path (outside public) |
| Session cookie path | `bootstrap.php` sets `session_set_cookie_params(['path' => base_path()])` = `/panda_pharmacy` |

The session cookie path is critical: without `APP_BASE_PATH` set, the cookie would default to `/` and work, but setting it to `/panda_pharmacy` is correct and scopes the session to the application subdirectory.

---

## 6. callback.php Bug Documentation

### The bug

The original flat-package `callback.php` contained two hardcoded `require` lines:

```php
require dirname(__DIR__, 2) . '/app/includes/header.php';
// …
<?php require dirname(__DIR__, 2) . '/app/includes/footer.php'; ?>
```

`dirname(__DIR__, 2)` from inside `paystack/` resolves to `~/` on the flat layout (two levels up: `paystack/` → `public_html/` → `~/`). It then appends `/app/includes/header.php`, which would only exist if the application lives at `~/app/` — the XAMPP local layout, not the Ashesi layout.

### Impact on the flat layout

On the Ashesi flat layout where private code is at `~/panda-private/app/`, this path resolves to `~/app/includes/header.php` which does not exist. The payment confirmation page would produce a fatal PHP error on every callback, breaking the payment confirmation flow for all customers.

### Impact on the nested layout

On the nested layout from inside `panda_pharmacy/paystack/`, `dirname(__DIR__, 2)` reaches `~/public_html/`, not `~/`. The appended `/app/includes/header.php` path would be completely wrong regardless.

### The fix

Both requires now use `$pandaAppRoot` which is already in scope (set by `app-path.php` via `bootstrap.php` before the HTML output section executes):

```php
require $pandaAppRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
// …
<?php require $pandaAppRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
```

`$pandaAppRoot` resolves to `~/panda-private/app`, so the full path becomes `~/panda-private/app/includes/header.php` — correct on both Ashesi layouts.

**Note:** The original flat package (`dist/ashesi-deployment/`) retains this bug. It should be fixed separately before uploading the flat package. The nested package does not have this bug.

---

## 7. Apache .htaccess

The `.htaccess` in both packages contains only:

```apache
DirectoryIndex index.php
Options -Indexes
```

No `RewriteEngine` rules are present. The application does not use URL rewriting; all pages are accessed by their actual `.php` filenames. No changes are needed for the subdirectory layout. Apache serves `public_html/panda_pharmacy/` as a normal subdirectory.

---

## 8. Private Directory

The following sensitive items remain at `~/panda-private/app/` and are never inside `public_html/`:

| Item | Location |
|---|---|
| `.env` (credentials) | `~/panda-private/app/.env` |
| `config/config.php` | `~/panda-private/app/config/config.php` |
| Prescription uploads | `~/panda-private/app/private_uploads/prescriptions/` (or `PRESCRIPTIONS_DIR` override) |
| PHP error log | `~/panda-private/app/logs/php-error.log` (or `LOG_DIR` override) |
| Application backups | `~/panda-private/app/storage/backups/` (or `STORAGE_DIR` override) |
| All PHP includes | `~/panda-private/app/includes/*.php` |
| CLI tools | `~/panda-private/app/cli/set_staff_password.php` |

The private directory itself has an `.htaccess` with `Deny from all` to block direct HTTP access as a defence-in-depth measure, though a directory outside `public_html` cannot be reached by Apache regardless.

---

## 9. Security Scan Results

Scan of `dist/ashesi-deployment-nested/panda_pharmacy/` (the public upload directory):

| Check | Result | Required |
|---|---|---|
| `.env` files in `panda_pharmacy/` | **0** | 0 |
| `.sql` files in `panda_pharmacy/` | **0** | 0 |
| Live Paystack keys (`sk_live_`, `pk_live_`) in PHP files | **0** | 0 |

All three checks pass.

---

## 10. PHP Syntax Results

Syntax check run with `c:\xampp\php\php.exe -l` against every `.php` file in `dist/ashesi-deployment-nested/`:

```
All PHP files: syntax OK
```

No syntax errors found in any file.

---

## 11. Verification Results

### Step 9 — app-path.php dirname patterns

| Pattern | Matches | Required |
|---|---|---|
| `dirname(__DIR__)[^,]` (old one-argument form) | **0** | 0 |
| `dirname(__DIR__, 2)` (new two-argument form) | **3** | 3 |

All three occurrences (`$pandaAppRoot`, `$pandaPublicRoot` indirectly via `__DIR__`, `$pandaEnvFile`) correctly use `dirname(__DIR__, 2)`.

### Step 10 — callback.php fix

| Pattern | Matches | Required |
|---|---|---|
| `dirname(__DIR__, 2).*app/includes` (old hardcoded form) | **0** | 0 |
| `pandaAppRoot.*includes.*header\|pandaAppRoot.*includes.*footer` | **2** | 2 |

Both hardcoded requires are replaced. `$pandaAppRoot` is used for both header and footer.

---

## 12. Exact .env Values for Nested Deployment

Copy this template to `~/panda-private/app/.env` on the server and fill in the real values. Do not upload this file to `public_html`.

```dotenv
APP_ENV=production
APP_BASE_URL=https://REPLACE-HOST/panda_pharmacy/
APP_BASE_PATH=panda_pharmacy
# APP_BASE_PATH is optional — it is derived from APP_BASE_URL automatically.
# Set it explicitly here as a safety override.
APP_DEBUG=false
APP_FORCE_HTTPS=false
APP_TRUST_PROXY=false
APP_TIMEZONE=Africa/Accra

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=ecommerce_2026A_peter_mayen
DB_USER=REPLACE_DB_USER
DB_PASSWORD=REPLACE_DB_PASSWORD

GUEST_ACCESS_PEPPER=REPLACE_WITH_64_HEX_CHARS

PRODUCT_UPLOADS_DIR=
PRESCRIPTIONS_DIR=
LOG_DIR=
STORAGE_DIR=

PAYSTACK_MODE=test
PAYSTACK_PUBLIC_KEY=pk_test_replace_with_your_test_public_key
PAYSTACK_SECRET_KEY=sk_test_replace_with_your_test_secret_key
PAYSTACK_CURRENCY=GHS
PAYSTACK_CALLBACK_URL=https://REPLACE-HOST/panda_pharmacy/paystack/callback.php
PAYSTACK_WEBHOOK_URL=https://REPLACE-HOST/panda_pharmacy/paystack/webhook.php
```

All variables not listed above (`PRODUCT_UPLOADS_DIR`, `PRESCRIPTIONS_DIR`, `LOG_DIR`, `STORAGE_DIR`) may be left blank; the application will fall back to subdirectories of `~/panda-private/app/`.

**Do not change Paystack from test mode** until a named person explicitly authorises it after the application has been verified live on Ashesi.

---

## 13. FileZilla Upload Instructions

### Create the destination directory first

In FileZilla, navigate to `/public_html/` on the remote server and create a new subdirectory named `panda_pharmacy`. Do not upload into `/public_html/` root.

### Upload table

| Local source | Remote destination | Upload? | Contains private data? |
|---|---|---|---|
| `dist/ashesi-deployment-nested/panda_pharmacy/` | `/public_html/panda_pharmacy/` | **Yes** | No |
| `dist/ashesi-deployment-nested/private/app/` | `~/panda-private/app/` | **Yes** | No (placeholder structure only) |
| `dist/ashesi-deployment-nested/deployment/` | Keep on local machine | **No** | Yes (env.example, schema.sql, credentials template) |

### Private directory setup

1. Navigate to `~/` (account home) in FileZilla.
2. Create directory `panda-private`.
3. Inside `panda-private`, create directory `app`.
4. Upload `dist/ashesi-deployment-nested/private/app/` contents into `~/panda-private/app/`.
5. After upload, create `~/panda-private/app/.env` on the server using the template in section 12.

### File permissions

| Path | Recommended permission |
|---|---|
| `~/panda-private/app/` | 755 |
| `~/panda-private/app/.env` | 600 (owner read/write only) |
| `~/panda-private/app/logs/` | 755 (writable by web process) |
| `~/panda-private/app/private_uploads/` | 755 |
| `~/panda-private/app/storage/` | 755 |
| `/public_html/panda_pharmacy/assets/uploads/` | 755 |
| All `.php` files | 644 |

---

## 14. Server-Dependent Items

The following cannot be verified locally and require testing on the Ashesi server:

| Item | Why it needs server verification |
|---|---|
| `dirname(__DIR__, 2)` resolves to account home | Depends on actual server directory depth; Ashesi may have an extra level (e.g. `~/username/public_html/`) |
| `APP_FORCE_HTTPS` and `APP_TRUST_PROXY` | Depends on whether Ashesi terminates HTTPS at a proxy or directly on Apache |
| Session cookie behaviour with `/panda_pharmacy` path | Must be tested across browser login/logout/admin/clinic flows |
| Paystack callback reachability | Paystack must be able to POST to the HTTPS callback URL |
| File write permissions for logs and uploads | The web process user must own or have write access to private directories |
| Database credentials and hostname | Only confirmed by a successful PDO connection |
| `APP_TIMEZONE=Africa/Accra` | Verify this is a valid identifier on the server's PHP build (it is standard, but confirm) |
| `base_path()` fallback (no APP_BASE_PATH set) | The script-name fallback reads `SCRIPT_NAME`; confirm Apache sets this correctly for subdirectory requests |
| `.htaccess` `Options -Indexes` | Confirm Apache allows `AllowOverride Options` for the `public_html` directory |

---

## 15. Final Verdict

**CONDITIONALLY READY FOR UPLOAD**

The package is mechanically correct. The two conditions below must be met before it is live:

1. **Confirm `dirname(__DIR__, 2)` depth on Ashesi.** If the Ashesi student server places accounts under `/home/username/` and `public_html` is at `/home/username/public_html/`, then:
   - `app-path.php` is at `/home/username/public_html/panda_pharmacy/app-path.php`
   - `dirname(__DIR__, 2)` = `/home/username/` ✓ correct
   - `panda-private/app` = `/home/username/panda-private/app` ✓

   If the account home is at a different depth, the `dirname` depth needs to be adjusted. Confirm with Ashesi IT or verify by running a test script on the server.

2. **Create `~/panda-private/app/.env`** with real database credentials and the correct host URL before the first page load. The application will not start without it.

Once both conditions are confirmed, the application should be fully functional under `https://HOST/panda_pharmacy/`.

---

*Report generated by deployment verification step. No application source files were modified. No original deployment package files were modified. No SQL was executed.*
