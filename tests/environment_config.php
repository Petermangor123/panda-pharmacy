<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/env.php';

foreach (panda_env_keys() as $envKey) {
    putenv($envKey);
}
putenv('PANDA_DB_NAME');

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    if ($ok) {
        echo "PASS\t$name\n";
        return;
    }
    $failed++;
    echo "FAIL\t$name\n";
}

$base = [
    'db' => [
        'host' => '127.0.0.1',
        'port' => '3306',
        'name' => 'panda_pharmacy',
        'user' => 'root',
        'pass' => '',
    ],
    'app' => [
        'timezone' => 'Africa/Juba',
        'base_path' => '',
        'debug' => true,
        'force_https' => false,
        'trust_proxy' => false,
        'guest_access_pepper' => str_repeat('a', 64),
    ],
];

$unchanged = panda_apply_environment($base, array_fill_keys(panda_env_keys(), ''));
check('empty environment keeps the local database', $unchanged['db']['name'] === 'panda_pharmacy' && $unchanged['db']['user'] === 'root');
check('empty environment defaults to local', $unchanged['app']['env'] === 'local');
check('empty Paystack mode stays test and GHS', $unchanged['paystack']['mode'] === 'test' && $unchanged['paystack']['currency'] === 'GHS');
check('empty Paystack base URL stays on the official API', ($unchanged['paystack']['base_url'] ?? '') === 'https://api.paystack.co');

$school = panda_apply_environment($base, [
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'true',
    'APP_FORCE_HTTPS' => 'true',
    'APP_BASE_URL' => 'https://school.example.edu/pharmacy/public',
    'DB_HOST' => 'db.internal',
    'DB_PORT' => '3307',
    'DB_NAME' => 'school_panda',
    'DB_USER' => 'panda_app',
    'DB_PASSWORD' => 'not-a-real-password',
    'PAYSTACK_MODE' => 'test',
    'PAYSTACK_PUBLIC_KEY' => 'pk_test_example',
    'PAYSTACK_SECRET_KEY' => 'sk_test_example',
    'PAYSTACK_CURRENCY' => 'GHS',
    'PAYSTACK_BASE_URL' => 'https://api.paystack.co',
    'PAYSTACK_CALLBACK_URL' => 'https://school.example.edu/pharmacy/public/paystack/callback.php',
    'PAYSTACK_WEBHOOK_URL' => 'https://school.example.edu/pharmacy/public/paystack/webhook.php',
    'PRESCRIPTIONS_DIR' => 'C:/private/panda-prescriptions',
    'PRODUCT_UPLOADS_DIR' => 'C:/sites/panda/public/assets/uploads/products',
    'LOG_DIR' => 'C:/private/panda-logs',
]);
check('school database settings replace the sample', $school['db']['host'] === 'db.internal' && $school['db']['name'] === 'school_panda' && $school['db']['user'] === 'panda_app');
check('production forces debug off', $school['app']['env'] === 'production' && $school['app']['debug'] === false);
check('https is enabled only when requested', $school['app']['force_https'] === true);
check('base path comes from the public URL', $school['app']['base_path'] === 'pharmacy/public');
check('Paystack stays on the configured test callback', $school['paystack']['mode'] === 'test' && str_starts_with($school['paystack']['callback_url'], 'https://school.example.edu/'));
check('Paystack API URL is the official host', ($school['paystack']['base_url'] ?? '') === 'https://api.paystack.co');
$foreign = panda_apply_environment($base, ['PAYSTACK_BASE_URL' => 'https://evil.example/collect']);
check('a non-Paystack API host is ignored', ($foreign['paystack']['base_url'] ?? '') === 'https://api.paystack.co');
check('webhook address is stored and not used as a payment flag', $school['paystack']['webhook_url'] === 'https://school.example.edu/pharmacy/public/paystack/webhook.php');
check('private directories are accepted outside public', $school['uploads']['prescriptions_dir'] !== '' && $school['logs']['dir'] !== '');

$unsafe = panda_apply_environment($base, [
    'PRESCRIPTIONS_DIR' => panda_public_directory() . '/uploads',
    'LOG_DIR' => panda_public_directory() . '/logs',
    'STORAGE_DIR' => panda_public_directory(),
]);
check('prescriptions inside public are ignored', !isset($unsafe['uploads']['prescriptions_dir']));
check('logs inside public are ignored', !isset($unsafe['logs']['dir']));
check('storage inside public is ignored', !isset($unsafe['storage']['dir']));

$invalid = panda_apply_environment($base, [
    'APP_ENV' => 'live',
    'DB_NAME' => 'panda-pharmacy',
    'DB_PORT' => 'abc',
    'GUEST_ACCESS_PEPPER' => 'short',
]);
check('an unknown environment stays local', $invalid['app']['env'] === 'local');
check('an unsafe database name is ignored', $invalid['db']['name'] === 'panda_pharmacy');
check('an unsafe port is ignored', $invalid['db']['port'] === '3306');
check('a short guest pepper is ignored', $invalid['app']['guest_access_pepper'] === str_repeat('a', 64));

$localPublic = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public';
check('default public directory is the local public folder', panda_public_directory() === $localPublic);
check('default app directory is the local app folder', panda_app_directory() === dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app');

require_once dirname(__DIR__) . '/app/includes/functions.php';
$savedScript = $_SERVER['SCRIPT_NAME'] ?? null;
$baseCases = [
    '/index.php' => '',
    '/admin/index.php' => '',
    '/paystack/callback.php' => '',
    '/panda_pharmacy/index.php' => '/panda_pharmacy',
    '/panda_pharmacy/admin/index.php' => '/panda_pharmacy',
    '/panda_pharmacy/paystack/callback.php' => '/panda_pharmacy',
    '/panda-pharmacy/public/index.php' => '/panda-pharmacy/public',
    '/panda-pharmacy/public/paystack/callback.php' => '/panda-pharmacy/public',
    '/panda-pharmacy/public/admin/products.php' => '/panda-pharmacy/public',
];
$basePathOk = true;
foreach ($baseCases as $scriptName => $expected) {
    $_SERVER['SCRIPT_NAME'] = $scriptName;
    if (base_path() !== $expected) {
        $basePathOk = false;
        echo "BASE\t{$scriptName}\t" . base_path() . "\texpected\t{$expected}\n";
    }
}
if ($savedScript === null) {
    unset($_SERVER['SCRIPT_NAME']);
} else {
    $_SERVER['SCRIPT_NAME'] = $savedScript;
}
check('base path keeps XAMPP /public and the nested panda_pharmacy mount', $basePathOk);

$hardcodedLayout = false;
$layoutIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($localPublic, FilesystemIterator::SKIP_DOTS)
);
foreach ($layoutIterator as $layoutFile) {
    if (!$layoutFile->isFile() || strtolower($layoutFile->getExtension()) !== 'php') {
        continue;
    }
    $layoutBody = (string) file_get_contents($layoutFile->getPathname());
    if (str_contains($layoutBody, '/app/includes/header.php') || str_contains($layoutBody, '/app/includes/footer.php')) {
        $hardcodedLayout = true;
    }
}
check('public pages load the header and footer through the application root', !$hardcodedLayout);

require_once dirname(__DIR__) . '/app/includes/db.php';
$GLOBALS['app_config'] = ['db' => ['table_prefix' => '']];
check('an empty prefix keeps the original table name', panda_table('users') === '`users`' && panda_table_name('settings') === 'settings');
$GLOBALS['app_config'] = ['db' => ['table_prefix' => 'pp_']];
check('the pp_ prefix is quoted in SQL', panda_table('orders') === '`pp_orders`' && panda_table_name('orders') === 'pp_orders');
$unknownTable = false;
try {
    panda_table('mysql');
} catch (InvalidArgumentException) {
    $unknownTable = true;
}
check('table names outside the 31-table list are rejected', $unknownTable && count(panda_table_names()) === 31);
$unsafePrefix = false;
try {
    panda_apply_environment($base, ['DB_TABLE_PREFIX' => 'users']);
} catch (RuntimeException) {
    $unsafePrefix = true;
}
check('a table prefix must be a short identifier ending in an underscore', $unsafePrefix);
$prefixed = panda_apply_environment($base, ['DB_TABLE_PREFIX' => 'pp_']);
check('pp_ is accepted as the Ashesi table prefix', ($prefixed['db']['table_prefix'] ?? '') === 'pp_');

if ($failed > 0) {
    echo "DONE\t$failed failed checks\n";
    exit(1);
}

echo "ALL PASS\n";
