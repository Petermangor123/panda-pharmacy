<?php

declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string) config('db.host', '127.0.0.1');
    $port = (string) config('db.port', '3306');
    $name = (string) config('db.name', '');
    $charset = (string) config('db.charset', 'utf8mb4');
    $user = (string) config('db.user', '');
    $pass = (string) config('db.pass', '');

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $name, $charset);

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('SET time_zone = ' . $pdo->quote(mysql_session_timezone_offset()));

    return $pdo;
}

function mysql_session_timezone_offset(): string
{
    $timezone = new DateTimeZone((string) config('app.timezone', 'Africa/Juba'));
    $offset = $timezone->getOffset(new DateTimeImmutable('now', $timezone));
    $sign = $offset >= 0 ? '+' : '-';
    $absolute = abs($offset);

    return sprintf('%s%02d:%02d', $sign, intdiv($absolute, 3600), intdiv($absolute % 3600, 60));
}

/**
 * @return list<string>
 */
function panda_table_names(): array
{
    return [
        'users',
        'customer_addresses',
        'clinic_profiles',
        'categories',
        'products',
        'orders',
        'guest_order_access',
        'guest_lookup_attempts',
        'checkout_requests',
        'order_counters',
        'order_items',
        'prescriptions',
        'payments',
        'payment_events',
        'platform_commissions',
        'admin_notifications',
        'admin_notification_reads',
        'customer_notifications',
        'product_batches',
        'suppliers',
        'stock_receipts',
        'stock_adjustments',
        'product_reviews',
        'order_batch_allocations',
        'staff_alerts',
        'order_status_history',
        'stock_movements',
        'support_threads',
        'support_posts',
        'management_audit_events',
        'settings',
    ];
}

function panda_table_prefix(): string
{
    $prefix = (string) config('db.table_prefix', '');
    if ($prefix === '') {
        return '';
    }
    if (preg_match('/\A[A-Za-z][A-Za-z0-9]{0,10}_\z/', $prefix) !== 1) {
        throw new InvalidArgumentException('DB_TABLE_PREFIX is not a safe prefix.');
    }

    return $prefix;
}

function panda_table_name(string $logical): string
{
    static $allowed = null;
    if ($allowed === null) {
        $allowed = array_fill_keys(panda_table_names(), true);
    }
    if (!isset($allowed[$logical])) {
        throw new InvalidArgumentException('Unknown application table.');
    }

    return panda_table_prefix() . $logical;
}

function panda_table(string $logical): string
{
    return '`' . panda_table_name($logical) . '`';
}
