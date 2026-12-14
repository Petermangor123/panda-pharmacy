<?php

declare(strict_types=1);

/**
 * Names accepted from the project .env file and from the process environment.
 * Empty values do not replace config.php. PANDA_DB_NAME, when set in the
 * process environment, selects the database for isolated tests.
 *
 * @return list<string>
 */
function panda_env_keys(): array
{
    return [
        'APP_ENV',
        'APP_BASE_URL',
        'APP_BASE_PATH',
        'APP_DEBUG',
        'APP_FORCE_HTTPS',
        'APP_TRUST_PROXY',
        'APP_TIMEZONE',
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'DB_TABLE_PREFIX',
        'GUEST_ACCESS_PEPPER',
        'PAYSTACK_MODE',
        'PAYSTACK_PUBLIC_KEY',
        'PAYSTACK_SECRET_KEY',
        'PAYSTACK_CURRENCY',
        'PAYSTACK_BASE_URL',
        'PAYSTACK_CALLBACK_URL',
        'PAYSTACK_WEBHOOK_URL',
        'PRESCRIPTIONS_DIR',
        'PRODUCT_UPLOADS_DIR',
        'LOG_DIR',
        'STORAGE_DIR',
    ];
}

/**
 * Read the project .env file into an array.
 * Values are not exported with putenv and are not written to the log.
 *
 * @return array<string, string>
 */
function panda_load_env(string $path): array
{
    $allowed = panda_env_keys();
    $values = array_fill_keys($allowed, '');
    if (!is_file($path) || !is_readable($path)) {
        if (is_file($path)) {
            error_log('Panda Pharmacy could not read its environment file. Database settings in that file were not applied.');
        }
        return $values;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return $values;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $separator = strpos($line, '=');
        if ($separator === false) {
            continue;
        }
        $name = trim(substr($line, 0, $separator));
        if (!in_array($name, $allowed, true)) {
            continue;
        }
        $raw = trim(substr($line, $separator + 1));
        if (
            strlen($raw) >= 2
            && (($raw[0] === '"' && str_ends_with($raw, '"')) || ($raw[0] === "'" && str_ends_with($raw, "'")))
        ) {
            $raw = substr($raw, 1, -1);
        }
        if (preg_match('/[\r\n\0]/', $raw) === 1) {
            continue;
        }
        $values[$name] = $raw;
    }

    return $values;
}

function panda_base_url_ok(string $url): bool
{
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    $host = (string) parse_url($url, PHP_URL_HOST);

    return in_array($scheme, ['http', 'https'], true)
        && $host !== ''
        && preg_match('/\A[A-Za-z0-9.-]+(?::\d{1,5})?\z/', $host) === 1;
}

function panda_env_flag(string $value): ?bool
{
    $value = strtolower(trim($value));
    if (in_array($value, ['1', 'true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($value, ['0', 'false', 'no', 'off'], true)) {
        return false;
    }

    return null;
}

/**
 * A non-empty process variable wins over the .env file so the school server
 * can inject secrets without editing the file. Isolated tests set PANDA_DB_NAME.
 *
 * @param array<string, string> $file
 * @return array<string, string>
 */
function panda_environment_values(array $file): array
{
    $values = [];
    foreach (panda_env_keys() as $key) {
        $fromProcess = getenv($key);
        if (is_string($fromProcess) && trim($fromProcess) !== '') {
            $values[$key] = trim($fromProcess);
            continue;
        }
        if (($file[$key] ?? '') !== '') {
            $values[$key] = $file[$key];
        }
    }
    $testDatabase = getenv('PANDA_DB_NAME');
    if (is_string($testDatabase) && trim($testDatabase) !== '') {
        $values['DB_NAME'] = trim($testDatabase);
    }

    return $values;
}

require_once __DIR__ . '/paths.php';

function panda_path_is_inside_public(string $path): bool
{
    $path = str_replace('\\', '/', rtrim($path, '/\\'));
    $public = str_replace('\\', '/', panda_public_directory());
    $pathLower = strtolower($path);
    $publicLower = strtolower($public);

    return $pathLower === $publicLower || str_starts_with($pathLower, $publicLower . '/');
}

function panda_resolve_directory(string $path): string
{
    $path = trim($path);
    if ($path === '' || preg_match('/[\0]/', $path) === 1) {
        return '';
    }
    $absolute = preg_match('/\A(?:[A-Za-z]:[\/\\\\]|\/)/', $path) === 1;
    if (!$absolute) {
        $path = panda_project_root() . DIRECTORY_SEPARATOR . $path;
    }

    return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
}

/**
 * Private files must not be placed inside public/. An unsafe path is ignored.
 */
function panda_private_directory(string $configured, string $fallback): string
{
    $resolved = panda_resolve_directory($configured);
    if ($resolved === '' || panda_path_is_inside_public($resolved)) {
        if ($resolved !== '') {
            error_log('Ignoring a private directory that is inside public/.');
        }

        return $fallback;
    }

    return $resolved;
}

/**
 * @param array<string, mixed> $config
 * @param array<string, string> $fileEnv
 * @return array<string, mixed>
 */
function panda_apply_environment(array $config, array $fileEnv): array
{
    $env = panda_environment_values($fileEnv);
    $db = is_array($config['db'] ?? null) ? $config['db'] : [];
    $app = is_array($config['app'] ?? null) ? $config['app'] : [];

    $text = static function (string $key) use ($env): ?string {
        return array_key_exists($key, $env) ? $env[$key] : null;
    };

    if (($host = $text('DB_HOST')) !== null) {
        $db['host'] = $host;
    }
    if (($port = $text('DB_PORT')) !== null && preg_match('/\A[1-9]\d{0,4}\z/', $port) === 1) {
        $db['port'] = $port;
    }
    if (($name = $text('DB_NAME')) !== null && preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $name) === 1) {
        $db['name'] = $name;
    }
    if (($user = $text('DB_USER')) !== null) {
        $db['user'] = $user;
    }
    if (($password = $text('DB_PASSWORD')) !== null) {
        $db['pass'] = $password;
    }
    if (($prefix = $text('DB_TABLE_PREFIX')) !== null) {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9]{0,10}_\z/', $prefix) !== 1) {
            throw new RuntimeException('DB_TABLE_PREFIX is not a safe prefix.');
        }
        $db['table_prefix'] = $prefix;
    }

    $environment = strtolower((string) ($text('APP_ENV') ?? ''));
    if (!in_array($environment, ['local', 'staging', 'production'], true)) {
        $environment = 'local';
    }
    $app['env'] = $environment;

    if (($timezone = $text('APP_TIMEZONE')) !== null && in_array($timezone, timezone_identifiers_list(), true)) {
        $app['timezone'] = $timezone;
    }
    if (($basePath = $text('APP_BASE_PATH')) !== null && preg_match('/\A\/?[A-Za-z0-9._~\/-]*\z/', $basePath) === 1) {
        $app['base_path'] = trim($basePath, '/');
    } elseif (
        trim((string) ($app['base_path'] ?? '')) === ''
        && ($baseUrl = $text('APP_BASE_URL')) !== null
    ) {
        $path = parse_url($baseUrl, PHP_URL_PATH);
        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true) && is_string($path) && preg_match('/\A\/[A-Za-z0-9._~\/-]*\z/', $path) === 1) {
            $app['base_path'] = trim($path, '/');
            $app['base_url'] = $baseUrl;
        }
    }
    if (($baseUrl = $text('APP_BASE_URL')) !== null && panda_base_url_ok($baseUrl)) {
        $app['base_url'] = $baseUrl;
    }
    if (($pepper = $text('GUEST_ACCESS_PEPPER')) !== null && preg_match('/\A[a-fA-F0-9]{64}\z/', $pepper) === 1) {
        $app['guest_access_pepper'] = strtolower($pepper);
    }

    $debug = panda_env_flag((string) ($text('APP_DEBUG') ?? ''));
    if ($debug !== null) {
        $app['debug'] = $debug;
    }
    $https = panda_env_flag((string) ($text('APP_FORCE_HTTPS') ?? ''));
    if ($https !== null) {
        $app['force_https'] = $https;
    }
    $proxy = panda_env_flag((string) ($text('APP_TRUST_PROXY') ?? ''));
    if ($proxy !== null) {
        $app['trust_proxy'] = $proxy;
    }
    if ($environment === 'production') {
        $app['debug'] = false;
    }

    $uploads = is_array($config['uploads'] ?? null) ? $config['uploads'] : [];
    $products = panda_resolve_directory((string) ($text('PRODUCT_UPLOADS_DIR') ?? ''));
    if ($products !== '') {
        $uploads['products_dir'] = $products;
    }
    $prescriptions = panda_private_directory(
        (string) ($text('PRESCRIPTIONS_DIR') ?? ''),
        ''
    );
    if ($prescriptions !== '') {
        $uploads['prescriptions_dir'] = $prescriptions;
    }

    $logs = is_array($config['logs'] ?? null) ? $config['logs'] : [];
    $logDir = panda_private_directory((string) ($text('LOG_DIR') ?? ''), '');
    if ($logDir !== '') {
        $logs['dir'] = $logDir;
    }
    $storage = is_array($config['storage'] ?? null) ? $config['storage'] : [];
    $storageDir = panda_private_directory((string) ($text('STORAGE_DIR') ?? ''), '');
    if ($storageDir !== '') {
        $storage['dir'] = $storageDir;
    }

    $paystack = is_array($config['paystack'] ?? null) ? $config['paystack'] : [];
    $mode = strtolower(trim((string) ($text('PAYSTACK_MODE') ?? '')));
    $paystack['mode'] = $mode === '' ? 'test' : $mode;
    $paystack['public_key'] = (string) ($text('PAYSTACK_PUBLIC_KEY') ?? '');
    $paystack['secret_key'] = (string) ($text('PAYSTACK_SECRET_KEY') ?? '');
    $currency = strtoupper(trim((string) ($text('PAYSTACK_CURRENCY') ?? '')));
    $paystack['currency'] = $currency !== '' ? $currency : 'GHS';
    $baseUrl = rtrim(trim((string) ($text('PAYSTACK_BASE_URL') ?? '')), '/');
    $paystack['base_url'] = $baseUrl === 'https://api.paystack.co' ? $baseUrl : 'https://api.paystack.co';
    $paystack['callback_url'] = (string) ($text('PAYSTACK_CALLBACK_URL') ?? '');
    $paystack['webhook_url'] = (string) ($text('PAYSTACK_WEBHOOK_URL') ?? '');

    $config['db'] = $db;
    $config['app'] = $app;
    $config['uploads'] = $uploads;
    $config['logs'] = $logs;
    $config['storage'] = $storage;
    $config['paystack'] = $paystack;

    return $config;
}
