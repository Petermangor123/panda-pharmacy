# Ashesi deployment package manifest

This folder is a copy of Panda Pharmacy arranged for FileZilla. It is not a running site by itself.

| Package path | Server destination | Public? |
|---|---|---|
| `panda_pharmacy/` | Account `public_html/panda_pharmacy/` | Yes |
| `private/app/` | Account `panda-private/app/` | No |
| `deployment/` | Keep on trusted computer | No |

`panda_pharmacy/app-path.php` uses `dirname(__DIR__, 2)` to locate the private directory.
Because the file lives two levels inside `public_html` (at `public_html/panda_pharmacy/app-path.php`),
two levels up reaches the account home (`~/`), where `panda-private/` lives.

Included:

- Storefront, account, clinic, pharmacist, and administrator PHP pages
- CSS, JavaScript, Bootstrap vendor files, logo, homepage photographs
- Empty product upload directory with PHP execution denied
- Application includes, CLI password helper, empty private upload/log/storage folders
- `schema.sql` and a grants template

Excluded on purpose:

- `.env` with secrets
- Local `app/config/config.php`
- Database dumps and backups
- `database/seed.sql`
- Tests
- Git history
- Local prescription documents
- Existing product image files from the XAMPP catalogue
- Node modules (this project has none)

Paystack stays in test mode until a named person changes `.env` on the server.
