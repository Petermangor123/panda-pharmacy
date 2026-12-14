<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((string) getenv('PANDA_DB_NAME') !== panda_isolated_database('panda_pharmacy_completed_order_test')) {
    fwrite(STDERR, "Refusing to run: set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_completed_order_test') . "\n");
    exit(1);
}

require_once dirname(__DIR__) . '/app/includes/bootstrap.php';
require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_completed_order_test'), [
    'emails' => [
        'guard-admin@example.test',
        'guard-pharmacist@example.test',
        'guard-customer@example.test',
    ],
    'category_names' => ['Guard'],
    'product_names' => ['Guard Paracetamol'],
]);

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

function stock_qty(int $productId): int
{
    $statement = db()->prepare('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
    $statement->execute(['product_id' => $productId]);

    return (int) $statement->fetchColumn();
}

function movement_count(int $orderId, string $reason): int
{
    $statement = db()->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('stock_movements') . ' WHERE order_id = :order_id AND reason = :reason'
    );
    $statement->execute(['order_id' => $orderId, 'reason' => $reason]);

    return (int) $statement->fetchColumn();
}

function order_status(int $orderId): string
{
    $statement = db()->prepare('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = :order_id');
    $statement->execute(['order_id' => $orderId]);

    return (string) $statement->fetchColumn();
}

$completedChoices = order_status_transitions('completed', 'collection', 'paid');
check('completed order has no status transitions', $completedChoices === []);
check(
    'pharmacist desk offers no completed-order actions',
    pharmacist_status_choices('completed', 'collection', 'paid', true) === []
);
check(
    'unfinished orders can still be cancelled',
    in_array('cancelled', order_status_transitions('awaiting_payment', 'collection', 'unpaid'), true)
        && in_array('cancelled', order_status_transitions('confirmed', 'collection', 'paid'), true)
        && in_array('cancelled', order_status_transitions('ready', 'collection', 'paid'), true)
);
check(
    'unfinished prescription orders can still be rejected',
    in_array('rejected', order_status_transitions('pending_prescription', 'collection', 'unpaid'), true)
);

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status) VALUES
     ('Guard Admin', 'guard-admin@example.test', 'hash', 'admin', 'active'),
     ('Guard Pharmacist', 'guard-pharmacist@example.test', 'hash', 'pharmacist', 'active'),
     ('Guard Customer', 'guard-customer@example.test', 'hash', 'customer', 'active')"
);
$adminId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'guard-admin@example.test'")->fetchColumn();
$pharmacistId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'guard-pharmacist@example.test'")->fetchColumn();
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'guard-customer@example.test'")->fetchColumn();

db()->exec(
    "INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Guard', 'Test category', 1)"
);
$categoryId = (int) db()->lastInsertId();
$product = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, 25.00, 20, 0, 1)'
);
$product->execute([
    'category_id' => $categoryId,
    'name' => 'Guard Paracetamol',
    'description' => 'Temporary test product',
]);
$productId = (int) db()->lastInsertId();

$insertOrder = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, \'customer\', \'collection\', \'0910000000\',
        :subtotal, \'0.00\', :total, :payment_method, :payment_status, :order_status
     )'
);
$insertItem = db()->prepare(
    'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
     VALUES (:order_id, :product_id, 1, :unit_price, :line_total)'
);
$insertPayment = db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, verified_by, confirmed_by)
     VALUES (:order_id, \'cash\', :reference, :amount, \'SSP\', \'paid\', \'staff_receipt\', :actor)'
);

$insertOrder->execute([
    'user_id' => $customerId,
    'order_ref' => 'G-COMPLETE',
    'subtotal' => '25.00',
    'total' => '25.00',
    'payment_method' => 'cash_on_collection',
    'payment_status' => 'paid',
    'order_status' => 'awaiting_payment',
]);
$completedId = (int) db()->lastInsertId();
$insertItem->execute(['order_id' => $completedId, 'product_id' => $productId, 'unit_price' => '25.00', 'line_total' => '25.00']);
$insertPayment->execute(['order_id' => $completedId, 'reference' => 'RCPT-G-COMPLETE', 'amount' => '25.00', 'actor' => $adminId]);

$reserve = deduct_order_stock(db(), $completedId, $adminId);
$confirm = apply_order_status($completedId, 'confirmed', $adminId, 'guard confirm');
$stockAfterConfirm = stock_qty($productId);
$confirmAgain = deduct_order_stock(db(), $completedId, $adminId);
$stockAfterSecondReserve = stock_qty($productId);
$processing = apply_order_status($completedId, 'processing', $pharmacistId, 'guard prepare');
$ready = apply_order_status($completedId, 'ready', $pharmacistId, 'guard ready');
$complete = apply_order_status($completedId, 'completed', $pharmacistId, 'guard complete');
check(
    'normal processing still completes a paid order and reserves stock once',
    ($reserve['ok'] ?? false) === true
        && ($reserve['already_reserved'] ?? true) === false
        && ($confirm['ok'] ?? false) === true
        && $stockAfterConfirm === 19
        && ($confirmAgain['already_reserved'] ?? false) === true
        && $stockAfterSecondReserve === 19
        && ($processing['ok'] ?? false) === true
        && ($ready['ok'] ?? false) === true
        && ($complete['ok'] ?? false) === true
        && order_status($completedId) === 'completed'
);

$stockBefore = stock_qty($productId);
$returnsBefore = movement_count($completedId, 'return');
$adminCancel = apply_order_status($completedId, 'cancelled', $adminId, 'must not');
$adminReject = apply_order_status($completedId, 'rejected', $adminId, 'must not');
$pharmacistCancel = apply_order_status($completedId, 'cancelled', $pharmacistId, 'must not');
$pharmacistReject = apply_order_status($completedId, 'rejected', $pharmacistId, 'must not');
$directRestore = restore_order_stock(db(), $completedId, $adminId);
check('administrator cannot cancel a completed order', ($adminCancel['ok'] ?? true) === false && order_status($completedId) === 'completed');
check('administrator cannot reject a completed order', ($adminReject['ok'] ?? true) === false && order_status($completedId) === 'completed');
check('pharmacist cannot cancel a completed order', ($pharmacistCancel['ok'] ?? true) === false && order_status($completedId) === 'completed');
check('pharmacist cannot reject a completed order', ($pharmacistReject['ok'] ?? true) === false && order_status($completedId) === 'completed');
check(
    'direct cancellation leaves completed stock unchanged',
    str_contains((string) ($adminCancel['error'] ?? ''), 'cannot be cancelled or rejected')
        && ($directRestore['ok'] ?? true) === false
        && stock_qty($productId) === $stockBefore
        && movement_count($completedId, 'return') === $returnsBefore
);

$insertOrder->execute([
    'user_id' => $customerId,
    'order_ref' => 'G-CANCEL',
    'subtotal' => '25.00',
    'total' => '25.00',
    'payment_method' => 'cash_on_collection',
    'payment_status' => 'unpaid',
    'order_status' => 'awaiting_payment',
]);
$cancelId = (int) db()->lastInsertId();
$insertItem->execute(['order_id' => $cancelId, 'product_id' => $productId, 'unit_price' => '25.00', 'line_total' => '25.00']);
$beforeCancel = stock_qty($productId);
$reservedCancel = deduct_order_stock(db(), $cancelId, $adminId);
$cancel = apply_order_status($cancelId, 'cancelled', $adminId, 'guard cancel');
$afterCancel = stock_qty($productId);
$cancelAgain = apply_order_status($cancelId, 'cancelled', $pharmacistId, 'guard cancel again');
$afterSecondCancel = stock_qty($productId);
check(
    'an unfinished order can still be cancelled and stock is restored once',
    ($reservedCancel['ok'] ?? false) === true
        && ($cancel['ok'] ?? false) === true
        && order_status($cancelId) === 'cancelled'
        && $afterCancel === $beforeCancel
        && ($cancelAgain['ok'] ?? true) === false
        && $afterSecondCancel === $beforeCancel
        && movement_count($cancelId, 'return') === 1
);

$insertOrder->execute([
    'user_id' => $customerId,
    'order_ref' => 'G-REJECT',
    'subtotal' => '25.00',
    'total' => '25.00',
    'payment_method' => 'cash_on_collection',
    'payment_status' => 'unpaid',
    'order_status' => 'pending_prescription',
]);
$rejectId = (int) db()->lastInsertId();
$insertItem->execute(['order_id' => $rejectId, 'product_id' => $productId, 'unit_price' => '25.00', 'line_total' => '25.00']);
$beforeReject = stock_qty($productId);
$reservedReject = deduct_order_stock(db(), $rejectId, $pharmacistId);
$reject = apply_order_status($rejectId, 'rejected', $pharmacistId, 'guard reject');
$afterReject = stock_qty($productId);
$rejectAgain = apply_order_status($rejectId, 'rejected', $adminId, 'guard reject again');
check(
    'an unfinished order can still be rejected and stock is restored once',
    ($reservedReject['ok'] ?? false) === true
        && ($reject['ok'] ?? false) === true
        && order_status($rejectId) === 'rejected'
        && $afterReject === $beforeReject
        && ($rejectAgain['ok'] ?? true) === false
        && stock_qty($productId) === $beforeReject
        && movement_count($rejectId, 'return') === 1
);

if ($failed > 0) {
    fwrite(STDERR, $failed . " check(s) failed\n");
    exit(1);
}

echo "ALL PASS\n";
