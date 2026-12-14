<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dest = $root . DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR . 'ashesi-deployment';

function panda_copy_tree(string $from, string $to, callable $include): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($from) + 1);
        $relative = str_replace('\\', '/', $relative);
        if (!$include($relative, $item)) {
            continue;
        }
        $target = $to . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if ($item->isDir()) {
            if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
                throw new RuntimeException('Could not create ' . $target);
            }
            continue;
        }
        $parent = dirname($target);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException('Could not create ' . $parent);
        }
        if (!copy($item->getPathname(), $target)) {
            throw new RuntimeException('Could not copy ' . $item->getPathname());
        }
    }
}

function panda_rmdir(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

panda_rmdir($dest);
foreach ([
    $dest,
    $dest . '/public_html',
    $dest . '/private/app/cli',
    $dest . '/private/app/config',
    $dest . '/private/app/logs',
    $dest . '/private/app/storage/backups',
    $dest . '/private/app/private_uploads/prescriptions',
    $dest . '/deployment',
] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        fwrite(STDERR, "Could not create {$dir}\n");
        exit(1);
    }
}

panda_copy_tree($root . '/public', $dest . '/public_html', static function (string $relative, SplFileInfo $item): bool {
    if (str_starts_with($relative, 'assets/uploads/products/') && $item->isFile()) {
        $name = basename($relative);
        return $name === '.htaccess' || $name === '.gitkeep';
    }

    return true;
});

panda_copy_tree($root . '/app/includes', $dest . '/private/app/includes', static function (string $relative): bool {
    return !str_contains($relative, 'storage/backups');
});
copy($root . '/app/.htaccess', $dest . '/private/app/.htaccess');
copy($root . '/app/config/config.sample.php', $dest . '/private/app/config/config.sample.php');
copy($root . '/app/cli/set_staff_password.php', $dest . '/private/app/cli/set_staff_password.php');
copy($root . '/app/private_uploads/.htaccess', $dest . '/private/app/private_uploads/.htaccess');
copy($root . '/app/private_uploads/prescriptions/.gitkeep', $dest . '/private/app/private_uploads/prescriptions/.gitkeep');
file_put_contents($dest . '/private/app/logs/.gitkeep', '');
file_put_contents($dest . '/private/app/storage/.gitkeep', '');
file_put_contents($dest . '/private/app/storage/backups/.gitkeep', '');

copy($root . '/database/schema.sql', $dest . '/deployment/schema.sql');
copy($root . '/database/schema_prefixed.sql', $dest . '/deployment/schema_prefixed.sql');
copy($root . '/database/production_grants.example.sql', $dest . '/deployment/production_grants.example.sql');
copy($root . '/database/.htaccess', $dest . '/deployment/.htaccess');
copy($root . '/docs/ASHESI_FILEZILLA_UPLOAD_GUIDE.md', $dest . '/deployment/ASHESI_FILEZILLA_UPLOAD_GUIDE.md');

$ashesiLocator = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * Ashesi FileZilla layout.
 * public_html is the web root. The private application lives next to it.
 * Edit only the directory names if the hosting account uses a different sibling folder.
 */
$pandaAppRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'panda-private' . DIRECTORY_SEPARATOR . 'app';
$pandaPublicRoot = __DIR__;
$pandaEnvFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'panda-private' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . '.env';
PHP;
file_put_contents($dest . '/public_html/app-path.php', $ashesiLocator . "\n");

$configTemplate = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * Ashesi template. Copy to config.php on the server, then put real values in .env.
 * Leave passwords and Paystack keys out of this file.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => '3306',
        'name' => 'panda_pharmacy',
        'user' => '',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'name' => 'Panda Pharmacy',
        'location' => 'Juba, South Sudan',
        'timezone' => 'Africa/Juba',
        'currency_code' => 'GHS',
        'currency_name' => 'Ghanaian Cedi',
        'currency_symbol' => 'GH₵',
        'currency_minor' => 'pesewas',
        'currency_minor_units' => 100,
        'base_path' => '',
        'debug' => false,
        'force_https' => false,
        'trust_proxy' => false,
        'session_name' => 'PANDASESSID',
        'session_idle_seconds' => 1800,
        'guest_access_pepper' => '',
    ],
];
PHP;
file_put_contents($dest . '/private/app/config/config.sample.php', $configTemplate . "\n");
copy($dest . '/private/app/config/config.sample.php', $dest . '/deployment/config.sample.php');

$envExample = <<<'ENV'
# Copy this file to panda-private/app/.env on the server.
# Do not upload this file into public_html.
# Replace every placeholder. Do not copy XAMPP passwords.

APP_ENV=production
APP_BASE_URL=https://REPLACE-WITH-ASHESI-HOST/
APP_BASE_PATH=
APP_DEBUG=false
APP_FORCE_HTTPS=false
APP_TRUST_PROXY=false
APP_TIMEZONE=Africa/Juba

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=REPLACE_DB_NAME
DB_USER=REPLACE_DB_USER
DB_PASSWORD=
# Empty on local XAMPP. On the shared Ashesi database this must be pp_.
DB_TABLE_PREFIX=pp_

# Generate 64 hex characters on a trusted machine:
# php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
GUEST_ACCESS_PEPPER=

PRODUCT_UPLOADS_DIR=
PRESCRIPTIONS_DIR=
LOG_DIR=
STORAGE_DIR=

PAYSTACK_MODE=test
PAYSTACK_PUBLIC_KEY=pk_test_replace_with_your_test_public_key
PAYSTACK_SECRET_KEY=sk_test_replace_with_your_test_secret_key
PAYSTACK_CURRENCY=GHS
PAYSTACK_CALLBACK_URL=https://REPLACE-WITH-ASHESI-HOST/paystack/callback.php
PAYSTACK_WEBHOOK_URL=https://REPLACE-WITH-ASHESI-HOST/paystack/webhook.php
ENV;
file_put_contents($dest . '/deployment/env.example', $envExample . "\n");

$nested = $root . DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR . 'ashesi-deployment-nested';
panda_rmdir($nested);
foreach ([
    $nested,
    $nested . '/panda_pharmacy',
    $nested . '/private/app/cli',
    $nested . '/private/app/config',
    $nested . '/private/app/logs',
    $nested . '/private/app/storage/backups',
    $nested . '/private/app/private_uploads/prescriptions',
    $nested . '/deployment',
] as $dir) {
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        fwrite(STDERR, "Could not create {$dir}\n");
        exit(1);
    }
}

panda_copy_tree($root . '/public', $nested . '/panda_pharmacy', static function (string $relative, SplFileInfo $item): bool {
    if (str_starts_with($relative, 'assets/uploads/products/') && $item->isFile()) {
        $name = basename($relative);

        return $name === '.htaccess' || $name === '.gitkeep';
    }

    return true;
});
panda_copy_tree($root . '/app/includes', $nested . '/private/app/includes', static function (string $relative): bool {
    return !str_contains($relative, 'storage/backups');
});
copy($root . '/app/.htaccess', $nested . '/private/app/.htaccess');
copy($dest . '/private/app/config/config.sample.php', $nested . '/private/app/config/config.sample.php');
copy($root . '/app/cli/set_staff_password.php', $nested . '/private/app/cli/set_staff_password.php');
copy($root . '/app/private_uploads/.htaccess', $nested . '/private/app/private_uploads/.htaccess');
copy($root . '/app/private_uploads/prescriptions/.gitkeep', $nested . '/private/app/private_uploads/prescriptions/.gitkeep');
file_put_contents($nested . '/private/app/logs/.gitkeep', '');
file_put_contents($nested . '/private/app/storage/.gitkeep', '');
file_put_contents($nested . '/private/app/storage/backups/.gitkeep', '');
copy($root . '/database/schema.sql', $nested . '/deployment/schema.sql');
copy($root . '/database/schema_prefixed.sql', $nested . '/deployment/schema_prefixed.sql');
copy($root . '/database/production_grants.example.sql', $nested . '/deployment/production_grants.example.sql');
copy($root . '/database/.htaccess', $nested . '/deployment/.htaccess');
copy($dest . '/private/app/config/config.sample.php', $nested . '/deployment/config.sample.php');

$nestedLocator = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * Ashesi FileZilla layout — nested under /public_html/panda_pharmacy/.
 * public_html/panda_pharmacy/ is the application web root.
 * The private application lives two levels above this file, then into panda-private/app/.
 * dirname(__DIR__, 2) from inside panda_pharmacy/ resolves to the account home (~/).
 * Edit only the sibling directory name if IT uses a different name.
 */
$pandaAppRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'panda-private' . DIRECTORY_SEPARATOR . 'app';
$pandaPublicRoot = __DIR__;
$pandaEnvFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'panda-private' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . '.env';
PHP;
file_put_contents($nested . '/panda_pharmacy/app-path.php', $nestedLocator . "\n");

$nestedEnv = <<<'ENV'
# Copy this file to panda-private/app/.env on the server.
# Do not upload this file into public_html.
# Replace every placeholder. Do not copy XAMPP passwords.

APP_ENV=production
# Public URL of this application, including the /panda_pharmacy/ prefix and a trailing slash.
APP_BASE_URL=https://REPLACE-WITH-ASHESI-HOST/panda_pharmacy/
APP_BASE_PATH=
APP_DEBUG=false
APP_FORCE_HTTPS=false
APP_TRUST_PROXY=false
APP_TIMEZONE=Africa/Juba

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=REPLACE_DB_NAME
DB_USER=REPLACE_DB_USER
DB_PASSWORD=
# Empty on local XAMPP. On the shared Ashesi database this must be pp_.
DB_TABLE_PREFIX=pp_

# Generate 64 hex characters on a trusted machine:
# php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
GUEST_ACCESS_PEPPER=

PRODUCT_UPLOADS_DIR=
PRESCRIPTIONS_DIR=
LOG_DIR=
STORAGE_DIR=

PAYSTACK_MODE=test
PAYSTACK_PUBLIC_KEY=pk_test_replace_with_your_test_public_key
PAYSTACK_SECRET_KEY=sk_test_replace_with_your_test_secret_key
PAYSTACK_CURRENCY=GHS
PAYSTACK_CALLBACK_URL=https://REPLACE-WITH-ASHESI-HOST/panda_pharmacy/paystack/callback.php
PAYSTACK_WEBHOOK_URL=https://REPLACE-WITH-ASHESI-HOST/panda_pharmacy/paystack/webhook.php
ENV;
file_put_contents($nested . '/deployment/env.example', $nestedEnv . "\n");

$nestedManifest = <<<'MD'
# Ashesi deployment package manifest

This folder is a copy of Panda Pharmacy arranged for FileZilla. It is not a running site by itself.

| Package path | Server destination | Public? |
|---|---|---|
| `panda_pharmacy/` | Account `public_html/panda_pharmacy/` | Yes |
| `private/app/` | Account `panda-private/app/` | No |
| `deployment/` | Keep on a trusted computer | No |

`panda_pharmacy/app-path.php` uses `dirname(__DIR__, 2)` so the private application resolves to `~/panda-private/app` when the public files live at `~/public_html/panda_pharmacy/`.

`deployment/SHA256SUMS.txt` lists every packaged file. Compare it on the server only from a private shell. Do not place that file or this folder in `public_html`.

Included:

- Storefront, account, clinic, pharmacist, and administrator PHP pages
- CSS, JavaScript, Bootstrap vendor files, logo, homepage photographs
- Empty product upload directory with PHP execution denied
- Application includes, CLI password helper, empty private upload/log/storage folders
- `schema.sql` for an empty database that belongs only to Panda Pharmacy
- `schema_prefixed.sql` for the shared Ashesi database; it creates the 31 `pp_` tables and does not drop or alter existing tables
- a grants template

Do not import `schema.sql`, `seed.sql`, or a XAMPP dump into `ecommerce_2026A_peter_mayen`. That database already contains other projects. Use `schema_prefixed.sql` only after a read-only check that none of the `pp_` tables exist, and set `DB_TABLE_PREFIX=pp_`.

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
MD;
file_put_contents($nested . '/deployment/MANIFEST.md', $nestedManifest . "\n");
file_put_contents(
    $nested . '/deployment/README.md',
    "Panda Pharmacy nested Ashesi package.\n\nUpload `panda_pharmacy/` to `public_html/panda_pharmacy/`.\nUpload `private/app/` to `panda-private/app/`.\nKeep this `deployment/` folder on a trusted computer.\nChecksums: `SHA256SUMS.txt`.\n"
);

$sums = [];
$sumIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($nested, FilesystemIterator::SKIP_DOTS)
);
foreach ($sumIterator as $sumFile) {
    if (!$sumFile->isFile()) {
        continue;
    }
    $relative = str_replace('\\', '/', substr($sumFile->getPathname(), strlen($nested) + 1));
    if ($relative === 'deployment/SHA256SUMS.txt') {
        continue;
    }
    $sums[$relative] = hash_file('sha256', $sumFile->getPathname()) . '  ' . $relative;
}
ksort($sums);
file_put_contents($nested . '/deployment/SHA256SUMS.txt', implode("\n", $sums) . "\n");

echo "PACKAGE_READY\t{$dest}\n";
echo "NESTED_PACKAGE_READY\t{$nested}\n";
echo 'NESTED_FILES' . "\t" . count($sums) . "\n";
