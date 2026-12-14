<?php

declare(strict_types=1);

/**
 * Forward-only migration. Safe to run more than once.
 * It labels existing orders as SSP, archives catalogue prices as SSP,
 * and does not change amounts, stock, or payment history.
 */

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$pdo = db();
$database = (string) config('db.name');
$allowed = ['panda_pharmacy', 'panda_pharmacy_ghs_test'];
if (!in_array($database, $allowed, true)) {
    fwrite(STDERR, "Refusing to migrate database {$database}.\n");
    exit(1);
}

function panda_column_exists(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    $statement->execute(['table_name' => $table, 'column_name' => $column]);

    return (int) $statement->fetchColumn() > 0;
}

function panda_constraint_exists(PDO $pdo, string $table, string $name): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND CONSTRAINT_NAME = :constraint_name'
    );
    $statement->execute(['table_name' => $table, 'constraint_name' => $name]);

    return (int) $statement->fetchColumn() > 0;
}

echo "Migrating {$database}\n";

if (!panda_column_exists($pdo, 'orders', 'currency')) {
    $pdo->exec('ALTER TABLE orders ADD COLUMN currency CHAR(3) NULL AFTER total');
    echo "Added orders.currency\n";
}
$pdo->exec("UPDATE orders SET currency = 'SSP' WHERE currency IS NULL OR currency = ''");
$pdo->exec("ALTER TABLE orders MODIFY currency CHAR(3) NOT NULL DEFAULT 'SSP'");
if (!panda_constraint_exists($pdo, 'orders', 'chk_orders_currency')) {
    $pdo->exec("ALTER TABLE orders ADD CONSTRAINT chk_orders_currency CHECK (currency IN ('SSP', 'GHS'))");
    echo "Added orders currency check\n";
}

$ordersType = (string) $pdo->query("SHOW COLUMNS FROM orders LIKE 'payment_method'")->fetch()['Type'];
if (!str_contains($ordersType, 'paystack')) {
    $pdo->exec("ALTER TABLE orders MODIFY payment_method ENUM('mobile_money', 'card', 'cash_on_collection', 'cash_on_delivery', 'paystack') NOT NULL");
    echo "Added paystack order method\n";
}

if (!panda_column_exists($pdo, 'products', 'price_currency')) {
    $pdo->exec('ALTER TABLE products ADD COLUMN price_currency CHAR(3) NULL AFTER price');
    echo "Added products.price_currency\n";
}
if (!panda_column_exists($pdo, 'products', 'archived_ssp_price')) {
    $pdo->exec('ALTER TABLE products ADD COLUMN archived_ssp_price DECIMAL(12,2) NULL AFTER price_currency');
    echo "Added products.archived_ssp_price\n";
}
$archived = $pdo->exec("UPDATE products SET archived_ssp_price = price, price_currency = 'SSP' WHERE price_currency IS NULL OR price_currency = ''");
echo "Archived unset catalogue prices as SSP ({$archived} rows). Amounts were not converted.\n";
$pdo->exec("ALTER TABLE products MODIFY price_currency CHAR(3) NOT NULL DEFAULT 'SSP'");

$providerType = (string) $pdo->query("SHOW COLUMNS FROM payments LIKE 'provider'")->fetch()['Type'];
if (!str_contains($providerType, 'paystack')) {
    $pdo->exec("ALTER TABLE payments MODIFY provider ENUM('simulated', 'mtn_momo', 'card_gateway', 'cash', 'paystack') NOT NULL");
    echo "Added paystack payment provider\n";
}

$checkClause = '';
if (panda_constraint_exists($pdo, 'payments', 'chk_payments_currency')) {
    $clause = $pdo->prepare(
        'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = :constraint_name'
    );
    $clause->execute(['constraint_name' => 'chk_payments_currency']);
    $checkClause = (string) $clause->fetchColumn();
}
if ($checkClause === '' || !str_contains(strtoupper($checkClause), 'GHS')) {
    if (panda_constraint_exists($pdo, 'payments', 'chk_payments_currency')) {
        try {
            $pdo->exec('ALTER TABLE payments DROP CONSTRAINT chk_payments_currency');
        } catch (PDOException) {
            $pdo->exec('ALTER TABLE payments DROP CHECK chk_payments_currency');
        }
    }
    $pdo->exec("ALTER TABLE payments ADD CONSTRAINT chk_payments_currency CHECK (currency IN ('SSP', 'GHS'))");
    echo "Payments may be recorded in SSP or GHS. Existing rows were not relabelled.\n";
}

$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value)
    SELECT 'delivery_fee_archived_ssp', setting_value FROM settings WHERE setting_key = 'delivery_fee'");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('delivery_fee_currency', 'SSP')");
$pdo->exec("UPDATE settings SET setting_value = 'GHS' WHERE setting_key = 'currency_code'");
$pdo->exec("UPDATE settings SET setting_value = 'Ghanaian Cedi' WHERE setting_key = 'currency_name'");
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('currency_symbol', 'GH₵')
    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

$sspOrders = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE currency = 'SSP'")->fetchColumn();
$ghsOrders = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE currency = 'GHS'")->fetchColumn();
$sspPayments = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE currency = 'SSP'")->fetchColumn();
$ghsPayments = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE currency = 'GHS'")->fetchColumn();
$sspProducts = (int) $pdo->query("SELECT COUNT(*) FROM products WHERE price_currency = 'SSP'")->fetchColumn();
$ghsProducts = (int) $pdo->query("SELECT COUNT(*) FROM products WHERE price_currency = 'GHS'")->fetchColumn();
$paystackPayments = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE provider = 'paystack'")->fetchColumn();

echo "Orders SSP {$sspOrders}, GHS {$ghsOrders}\n";
echo "Payments SSP {$sspPayments}, GHS {$ghsPayments}, Paystack provider {$paystackPayments}\n";
echo "Products awaiting GH₵ price {$sspProducts}, priced in GHS {$ghsProducts}\n";
echo "Migration finished without deleting rows.\n";
