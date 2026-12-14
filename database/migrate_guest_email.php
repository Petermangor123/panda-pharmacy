<?php

declare(strict_types=1);

/**
 * Add orders.guest_email when it is missing.
 * Does not change prices, stock, existing phone numbers, or payment rows.
 */

$pdo = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$databases = $pdo->query("SHOW DATABASES LIKE 'panda_pharmacy%'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($databases as $database) {
    if (!is_string($database) || preg_match('/\Apanda_pharmacy(?:_[a-z0-9]+)*\z/', $database) !== 1) {
        continue;
    }
    $pdo->exec('USE `' . str_replace('`', '', $database) . '`');
    $exists = $pdo->query("SHOW COLUMNS FROM orders LIKE 'guest_email'")->fetch();
    if ($exists === false) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN guest_email VARCHAR(190) NULL AFTER guest_name');
        echo $database . " added guest_email\n";
    } else {
        echo $database . " already has guest_email\n";
    }
}
