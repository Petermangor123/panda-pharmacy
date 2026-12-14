<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_payment_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_payment_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_payment_test')) {
    fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
    exit(1);
}

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

function remove_fixture_orders(): void
{
    $ids = db()->query("SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'T90%'")->fetchAll(PDO::FETCH_COLUMN);
    $ids = array_map('intval', $ids);
    if ($ids === []) {
        return;
    }
    $list = implode(',', $ids);
    $owned = [];
    foreach (panda_table_names() as $logical) {
        if ($logical !== 'orders') {
            $owned[panda_table_name($logical)] = true;
        }
    }
    $tables = db()->query(
        "SELECT TABLE_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'order_id'"
    )->fetchAll(PDO::FETCH_COLUMN);
    db()->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach ($tables as $table) {
            $table = str_replace('`', '', (string) $table);
            if (!isset($owned[$table])) {
                continue;
            }
            db()->exec('DELETE FROM `' . $table . '` WHERE order_id IN (' . $list . ')');
        }
        db()->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_id IN (' . $list . ')');
    } finally {
        db()->exec('SET FOREIGN_KEY_CHECKS=1');
    }
}

function role_id(string $role, int $skip = 0): int
{
    $statement = db()->prepare(
        'SELECT user_id FROM ' . panda_table('users') . ' WHERE role = :role AND status = :status ORDER BY user_id LIMIT 1 OFFSET ' . (int) $skip
    );
    $statement->bindValue(':role', $role);
    $statement->bindValue(':status', 'active');
    $statement->execute();
    $id = $statement->fetchColumn();
    if ($id === false) {
        throw new RuntimeException('Missing active user for role ' . $role);
    }

    return (int) $id;
}

function order_snapshot(int $orderId): array
{
    $statement = db()->prepare(
        'SELECT payment_status, order_status, total FROM ' . panda_table('orders') . ' WHERE order_id = :order_id'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('Order missing: ' . $orderId);
    }
    $payments = db()->prepare('SELECT status, amount, currency, verified_by FROM ' . panda_table('payments') . ' WHERE order_id = :order_id ORDER BY payment_id');
    $payments->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $payments->execute();
    $row['payments'] = $payments->fetchAll();

    return $row;
}

function make_order(int $userId, string $ref, string $method, string $paymentStatus, string $orderStatus, string $total, int $productId): int
{
    $insert = db()->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :order_ref, :order_type, :fulfilment, :contact_phone,
            :subtotal, :delivery_fee, :total, :payment_method, :payment_status, :order_status
         )'
    );
    $insert->execute([
        'user_id' => $userId,
        'order_ref' => $ref,
        'order_type' => 'customer',
        'fulfilment' => 'collection',
        'contact_phone' => '0910000000',
        'subtotal' => $total,
        'delivery_fee' => '0.00',
        'total' => $total,
        'payment_method' => $method,
        'payment_status' => $paymentStatus,
        'order_status' => $orderStatus,
    ]);
    $orderId = (int) db()->lastInsertId();
    $item = db()->prepare(
        'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
         VALUES (:order_id, :product_id, 1, :unit_price, :line_total)'
    );
    $item->execute([
        'order_id' => $orderId,
        'product_id' => $productId,
        'unit_price' => $total,
        'line_total' => $total,
    ]);

    return $orderId;
}

remove_fixture_orders();

$adminId = role_id('admin');
$pharmacistId = role_id('pharmacist');
$customerId = role_id('customer');
$existingCustomer = db()->prepare('SELECT user_id FROM ' . panda_table('users') . ' WHERE email = :email');
$existingCustomer->execute(['email' => 'payment-security-test@example.test']);
$otherCustomerId = (int) $existingCustomer->fetchColumn();
if ($otherCustomerId < 1) {
    $otherCustomer = db()->prepare(
        "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status)
         VALUES ('Payment Test Customer', :email, :password_hash, 'customer', 'active')"
    );
    $otherCustomer->execute([
        'email' => 'payment-security-test@example.test',
        'password_hash' => '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012',
    ]);
    $otherCustomerId = (int) db()->lastInsertId();
}

$categoryId = (int) db()->query('SELECT category_id FROM ' . panda_table('categories') . ' ORDER BY category_id LIMIT 1')->fetchColumn();
$product = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, :price, 20, 0, 1)'
);
$product->execute([
    'category_id' => $categoryId,
    'name' => 'Payment security test item',
    'description' => 'Temporary product on the payment test database.',
    'price' => '100.00',
]);
$productId = (int) db()->lastInsertId();
$rxProduct = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, :price, 20, 1, 1)'
);
$rxProduct->execute([
    'category_id' => $categoryId,
    'name' => 'Payment security test prescription item',
    'description' => 'Temporary prescription product on the payment test database.',
    'price' => '100.00',
]);
$rxProductId = (int) db()->lastInsertId();

$legacy = db()->prepare('SELECT order_id, payment_status, order_status FROM ' . panda_table('orders') . ' WHERE order_ref = :ref');
$legacy->execute(['ref' => '0012']);
$legacyBefore = $legacy->fetch();
$legacyPaymentsBefore = 0;
if ($legacyBefore !== false) {
    $count = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('payments') . ' WHERE order_id = :order_id');
    $count->execute(['order_id' => (int) $legacyBefore['order_id']]);
    $legacyPaymentsBefore = (int) $count->fetchColumn();
}

$digitalId = make_order($customerId, 'T9001', 'mobile_money', 'unpaid', 'awaiting_payment', '250.00', $productId);
$first = simulate_order_payment($digitalId, $customerId, [
    'outcome' => 'success',
    'amount' => '250.00',
    'phone' => '+211912000001',
]);
$second = simulate_order_payment($digitalId, $customerId, [
    'outcome' => 'success',
    'amount' => '250.00',
    'phone' => '+211912000001',
]);
$digital = order_snapshot($digitalId);
$paidRows = 0;
foreach ($digital['payments'] as $payment) {
    if ($payment['status'] === 'paid') {
        $paidRows++;
    }
}
check(
    '1 outcome=success does not mark the order paid or confirmed',
    ($first['ok'] ?? false) === true
        && $digital['order_status'] === 'awaiting_payment'
        && $digital['payment_status'] === 'pending'
        && $paidRows === 0
        && count($digital['payments']) === 1
        && ($second['reference'] ?? '') === ($first['reference'] ?? '')
        && count($digital['payments']) === 1
);

$paidBeforeVerifier = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('payments') . " WHERE status = 'paid'")->fetchColumn();
$verify = verify_gateway_payment($digitalId, ['amount' => '250.00', 'currency' => 'SSP']);
$verifyAgain = verify_gateway_payment($digitalId, ['amount' => '250.00', 'currency' => 'SSP']);
$paidAfterVerifier = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('payments') . " WHERE status = 'paid'")->fetchColumn();
$verifierWrotePaid = $paidAfterVerifier > $paidBeforeVerifier;
check('2 verifier call does not write a paid row', $verifierWrotePaid === false);
check(
    '2 safety verifier with a matching SSP amount writes nothing, including a repeat',
    $verifierWrotePaid === false
        && ($verify['ok'] ?? true) === false
        && ($verifyAgain['ok'] ?? true) === false
        && order_snapshot($digitalId)['payment_status'] === 'pending'
);

$short = verify_gateway_payment($digitalId, ['amount' => '1.00', 'currency' => 'SSP']);
$wrongCurrency = verify_gateway_payment($digitalId, ['amount' => '250.00', 'currency' => 'USD']);
$afterMismatch = order_snapshot($digitalId);
check(
    '3 incorrect amount or currency writes nothing',
    ($short['ok'] ?? true) === false
        && ($wrongCurrency['ok'] ?? true) === false
        && $afterMismatch['payment_status'] === 'pending'
        && count($afterMismatch['payments']) === 1
);

$constraintOrder = make_order($customerId, 'T9004', 'cash_on_collection', 'unpaid', 'awaiting_payment', '80.00', $productId);
$firstPaid = db()->prepare(
    "INSERT INTO " . panda_table('payments') . " (order_id, provider, provider_reference, gateway_transaction_id, amount, currency, status, verified_by)
     VALUES (:order_id, 'cash', :reference, :txn, '80.00', 'SSP', 'paid', 'staff_receipt')"
);
$duplicateBlocked = false;
$txnBlocked = false;
try {
    $firstPaid->execute([
        'order_id' => $constraintOrder,
        'reference' => 'RCPT-CONSTRAINT-1',
        'txn' => 'GW-ONCE',
    ]);
    $secondPaid = db()->prepare(
        "INSERT INTO " . panda_table('payments') . " (order_id, provider, provider_reference, amount, currency, status, verified_by)
         VALUES (:order_id, 'cash', 'RCPT-CONSTRAINT-2', '80.00', 'SSP', 'paid', 'staff_receipt')"
    );
    $secondPaid->execute(['order_id' => $constraintOrder]);
} catch (PDOException) {
    $duplicateBlocked = true;
}
try {
    $otherOrder = make_order($customerId, 'T9005', 'cash_on_collection', 'unpaid', 'awaiting_payment', '80.00', $productId);
    $sameTxn = db()->prepare(
        "INSERT INTO " . panda_table('payments') . " (order_id, provider, provider_reference, gateway_transaction_id, amount, currency, status)
         VALUES (:order_id, 'cash', 'RCPT-CONSTRAINT-3', 'GW-ONCE', '80.00', 'SSP', 'pending')"
    );
    $sameTxn->execute(['order_id' => $otherOrder]);
} catch (PDOException) {
    $txnBlocked = true;
}
check('4 a second paid row or a repeated gateway transaction id is rejected', $duplicateBlocked && $txnBlocked);

$unpaidConfirmed = make_order($customerId, 'T9006', 'cash_on_collection', 'unpaid', 'confirmed', '175000.00', $productId);
$processingUnpaid = apply_order_status($unpaidConfirmed, 'processing', $adminId, 'regression');
$stillUnpaid = order_snapshot($unpaidConfirmed);
check(
    '5 administrator cannot move an unpaid confirmed order to processing',
    ($processingUnpaid['ok'] ?? true) === false
        && $stillUnpaid['order_status'] === 'confirmed'
        && $stillUnpaid['payment_status'] === 'unpaid'
);

$wrongReceipt = confirm_cash_receipt($unpaidConfirmed, $pharmacistId, [
    'amount' => '1.00',
    'reference' => 'RCPT-WRONG',
    'note' => 'Counted amount',
]);
$afterWrong = order_snapshot($unpaidConfirmed);
$goodReceipt = confirm_cash_receipt($unpaidConfirmed, $adminId, [
    'amount' => '175000.00',
    'reference' => 'RCPT-MATCH',
    'note' => 'Counted amount',
]);
$afterGood = order_snapshot($unpaidConfirmed);
$advance = apply_order_status($unpaidConfirmed, 'processing', $adminId, 'regression');
$afterAdvance = order_snapshot($unpaidConfirmed);
check(
    '6 the same processing change is accepted after one matching paid receipt',
    ($wrongReceipt['ok'] ?? true) === false
        && $afterWrong['payment_status'] === 'unpaid'
        && ($goodReceipt['ok'] ?? false) === true
        && $afterGood['order_status'] === 'confirmed'
        && $afterGood['payment_status'] === 'paid'
        && count($afterGood['payments']) === 1
        && $afterGood['payments'][0]['verified_by'] === 'staff_receipt'
        && ($advance['ok'] ?? false) === true
        && $afterAdvance['order_status'] === 'processing'
);
$events = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('payment_events') . ' WHERE order_id = :order_id AND new_status = :status');
$events->execute(['order_id' => $unpaidConfirmed, 'status' => 'paid']);
check('6 audit event stored for the cash receipt', (int) $events->fetchColumn() === 1);

$ready = apply_order_status($unpaidConfirmed, 'ready', $adminId, 'regression');
$completedEarly = make_order($customerId, 'T9007', 'cash_on_collection', 'unpaid', 'processing', '40.00', $productId);
$completedAttempt = apply_order_status($completedEarly, 'completed', $adminId, 'regression');
$readyAttempt = apply_order_status($completedEarly, 'ready', $adminId, 'regression');
check(
    '7 ready and completed are rejected while the order is unpaid',
    ($completedAttempt['ok'] ?? true) === false
        && ($readyAttempt['ok'] ?? true) === false
        && order_snapshot($completedEarly)['order_status'] === 'processing'
        && order_snapshot($completedEarly)['payment_status'] === 'unpaid'
        && ($ready['ok'] ?? false) === true
);

$failedOrder = make_order($customerId, 'T9008', 'mobile_money', 'failed', 'awaiting_payment', '30.00', $productId);
$failedConfirm = apply_order_status($failedOrder, 'confirmed', $adminId, 'regression');
check(
    '8 a failed payment cannot confirm the order',
    ($failedConfirm['ok'] ?? true) === false
        && order_snapshot($failedOrder)['order_status'] === 'awaiting_payment'
        && order_snapshot($failedOrder)['payment_status'] === 'failed'
);

$cashOrder = make_order($customerId, 'T9009', 'cash_on_collection', 'unpaid', 'awaiting_payment', '55.00', $productId);
$badCash = confirm_cash_receipt($cashOrder, $pharmacistId, ['amount' => '54.99', 'reference' => 'RCPT-SHORT', 'note' => 'short']);
$badCurrency = verify_gateway_payment($cashOrder, ['amount' => '55.00', 'currency' => 'USD']);
check(
    '9 a cash receipt with the wrong amount leaves the order unpaid',
    ($badCash['ok'] ?? true) === false
        && ($badCurrency['ok'] ?? true) === false
        && order_snapshot($cashOrder)['payment_status'] === 'unpaid'
        && order_snapshot($cashOrder)['payments'] === []
);

$rxOrder = make_order($customerId, 'T9010', 'mobile_money', 'unpaid', 'pending_prescription', '100.00', $rxProductId);
$rxPay = simulate_order_payment($rxOrder, $customerId, [
    'outcome' => 'success',
    'amount' => '100.00',
    'phone' => '+211912000001',
]);
$rxConfirm = apply_order_status($rxOrder, 'confirmed', $pharmacistId, 'regression');
check(
    '10 a prescription order cannot be paid or confirmed before approval',
    ($rxPay['ok'] ?? true) === false
        && ($rxConfirm['ok'] ?? true) === false
        && order_snapshot($rxOrder)['payment_status'] === 'unpaid'
        && order_snapshot($rxOrder)['order_status'] === 'pending_prescription'
        && order_snapshot($rxOrder)['payments'] === []
);

$foreign = make_order($customerId, 'T9011', 'card', 'unpaid', 'awaiting_payment', '15.00', $productId);
$stolen = simulate_order_payment($foreign, $otherCustomerId, [
    'outcome' => 'success',
    'amount' => '15.00',
    'card_last4' => '4242',
]);
check(
    '11 another customer cannot record a payment attempt',
    ($stolen['ok'] ?? true) === false
        && order_snapshot($foreign)['payment_status'] === 'unpaid'
        && order_snapshot($foreign)['payments'] === []
);

if ($legacyBefore === false) {
    check('12 order 0012 remains unpaid and cannot move to processing', false);
} else {
    $legacyId = (int) $legacyBefore['order_id'];
    $historyBefore = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('order_status_history') . ' WHERE order_id = :order_id');
    $historyBefore->execute(['order_id' => $legacyId]);
    $historyCount = (int) $historyBefore->fetchColumn();
    $legacyMove = apply_order_status($legacyId, 'processing', $adminId, 'must not apply');
    $legacyAfter = order_snapshot($legacyId);
    $historyBefore->execute(['order_id' => $legacyId]);
    check(
        '12 order 0012 remains unpaid and cannot move to processing',
        ($legacyMove['ok'] ?? true) === false
            && $legacyAfter['payment_status'] === 'unpaid'
            && $legacyAfter['order_status'] === (string) $legacyBefore['order_status']
            && count($legacyAfter['payments']) === $legacyPaymentsBefore
            && (int) $historyBefore->fetchColumn() === $historyCount
    );
}

function legacy_row(string $ref): array
{
    $statement = db()->prepare(
        'SELECT o.order_id, o.payment_status, o.order_status, p.verified_by, p.provider_reference
         FROM ' . panda_table('orders') . ' o
         LEFT JOIN ' . panda_table('payments') . ' p ON p.order_id = o.order_id AND p.status = \'paid\'
         WHERE o.order_ref = :ref'
    );
    $statement->execute(['ref' => $ref]);
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('Missing order ' . $ref);
    }

    return $row;
}

$legacyPaid = legacy_row('0014');
$legacyMove = apply_order_status((int) $legacyPaid['order_id'], 'processing', $adminId, 'must not apply');
$legacyAfter = legacy_row('0014');
check(
    'legacy simulated payment 0014 cannot authorize fulfilment and stays unverified',
    ($legacyMove['ok'] ?? true) === false
        && $legacyAfter['verified_by'] === null
        && $legacyAfter['payment_status'] === 'paid'
        && $legacyAfter['order_status'] === 'confirmed'
        && str_starts_with((string) $legacyAfter['provider_reference'], 'SIM-')
);

$legacyCancelled = legacy_row('0015');
$legacyCancelledMove = apply_order_status((int) $legacyCancelled['order_id'], 'processing', $adminId, 'must not apply');
$legacyCancelledAfter = legacy_row('0015');
check(
    'legacy simulated payment 0015 stays unverified',
    ($legacyCancelledMove['ok'] ?? true) === false
        && $legacyCancelledAfter['verified_by'] === null
        && $legacyCancelledAfter['payment_status'] === 'paid'
        && $legacyCancelledAfter['order_status'] === 'cancelled'
);

$staffOrder = make_order($customerId, 'T9020', 'cash_on_collection', 'unpaid', 'awaiting_payment', '60.00', $productId);
$staffReceipt = confirm_cash_receipt($staffOrder, $pharmacistId, [
    'amount' => '60.00',
    'reference' => 'RCPT-STAFF-9020',
    'note' => 'Counted',
]);
$staffConfirm = apply_order_status($staffOrder, 'confirmed', $adminId, 'regression');
$duplicateReceipt = confirm_cash_receipt($staffOrder, $adminId, [
    'amount' => '60.00',
    'reference' => 'RCPT-STAFF-9020-B',
    'note' => 'Again',
]);
check(
    'valid staff cash receipt authorizes fulfilment and a second receipt is rejected',
    ($staffReceipt['ok'] ?? false) === true
        && ($staffConfirm['ok'] ?? false) === true
        && order_snapshot($staffOrder)['order_status'] === 'confirmed'
        && ($duplicateReceipt['ok'] ?? true) === false
);

$gatewayOrder = make_order($customerId, 'T9021', 'mobile_money', 'paid', 'awaiting_payment', '70.00', $productId);
$gatewayInsert = db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (
        order_id, provider, provider_reference, gateway_transaction_id, amount, currency, status, verified_by
     ) VALUES (
        :order_id, \'mtn_momo\', :reference, :txn, \'70.00\', \'SSP\', \'paid\', \'gateway\'
     )'
);
$gatewayInsert->execute([
    'order_id' => $gatewayOrder,
    'reference' => 'GW-REF-9021',
    'txn' => 'GW-TXN-9021',
]);
$gatewayConfirm = apply_order_status($gatewayOrder, 'confirmed', $adminId, 'regression');
check(
    'verified gateway payment authorizes fulfilment',
    ($gatewayConfirm['ok'] ?? false) === true
        && order_snapshot($gatewayOrder)['order_status'] === 'confirmed'
);

$unverifiedOrder = make_order($customerId, 'T9022', 'mobile_money', 'paid', 'confirmed', '45.00', $productId);
$unverifiedInsert = db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status)
     VALUES (:order_id, \'mtn_momo\', \'SIM-MOMO-T9022-TEST\', \'45.00\', \'SSP\', \'paid\')'
);
$unverifiedInsert->execute(['order_id' => $unverifiedOrder]);
$unverifiedMove = apply_order_status($unverifiedOrder, 'processing', $adminId, 'regression');
check(
    'unverified paid payment cannot authorize fulfilment',
    ($unverifiedMove['ok'] ?? true) === false
        && order_snapshot($unverifiedOrder)['order_status'] === 'confirmed'
);

$closedPayment = make_order($customerId, 'T9023', 'mobile_money', 'cancelled', 'awaiting_payment', '25.00', $productId);
$closedInsert = db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, verified_by, confirmed_by)
     VALUES (:order_id, \'cash\', \'RCPT-CLOSED-9023\', \'25.00\', \'SSP\', \'cancelled\', \'staff_receipt\', :actor)'
);
$closedInsert->execute(['order_id' => $closedPayment, 'actor' => $pharmacistId]);
$closedMove = apply_order_status($closedPayment, 'confirmed', $adminId, 'regression');
check(
    'cancelled payment cannot authorize fulfilment',
    ($closedMove['ok'] ?? true) === false
        && order_snapshot($closedPayment)['order_status'] === 'awaiting_payment'
);

$pendingOrder = make_order($customerId, 'T9024', 'mobile_money', 'unpaid', 'awaiting_payment', '33.00', $productId);
$pendingAttempt = simulate_order_payment($pendingOrder, $customerId, [
    'outcome' => 'success',
    'amount' => '33.00',
    'phone' => '+211912000001',
]);
$stockBefore = (int) db()->query('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId)->fetchColumn();
deduct_order_stock(db(), $pendingOrder, $adminId);
$close = apply_order_status($pendingOrder, 'cancelled', $adminId, 'regression');
$afterClose = order_snapshot($pendingOrder);
$stockOnce = (int) db()->query('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId)->fetchColumn();
$closeAgain = apply_order_status($pendingOrder, 'cancelled', $adminId, 'regression');
$stockTwice = (int) db()->query('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId)->fetchColumn();
$lateCallback = verify_gateway_payment($pendingOrder, ['amount' => '33.00', 'currency' => 'SSP']);
$reopen = apply_order_status($pendingOrder, 'confirmed', $adminId, 'regression');
check(
    'cancelling closes the pending payment, blocks a late callback, and restores stock once',
    ($pendingAttempt['ok'] ?? false) === true
        && ($close['ok'] ?? false) === true
        && $afterClose['order_status'] === 'cancelled'
        && $afterClose['payment_status'] === 'cancelled'
        && count($afterClose['payments']) === 1
        && $afterClose['payments'][0]['status'] === 'cancelled'
        && ($closeAgain['ok'] ?? true) === false
        && $stockOnce === $stockBefore
        && $stockTwice === $stockBefore
        && ($lateCallback['ok'] ?? true) === false
        && ($reopen['ok'] ?? true) === false
        && order_snapshot($pendingOrder)['order_status'] === 'cancelled'
);

$wrongAgain = confirm_cash_receipt(
    make_order($customerId, 'T9025', 'cash_on_collection', 'unpaid', 'awaiting_payment', '12.00', $productId),
    $pharmacistId,
    ['amount' => '11.00', 'reference' => 'RCPT-SHORT-9025', 'note' => 'short']
);
check('wrong receipt amount is rejected', ($wrongAgain['ok'] ?? true) === false);

if ($legacyBefore !== false) {
    $finalLegacy = order_snapshot((int) $legacyBefore['order_id']);
    check(
        'order 0012 remains unpaid after the new checks',
        $finalLegacy['payment_status'] === 'unpaid'
            && $finalLegacy['order_status'] === (string) $legacyBefore['order_status']
            && $finalLegacy['payments'] === []
    );
}

echo $failed === 0 ? "DONE\t0 failed checks\n" : "DONE\t" . $failed . " failed checks\n";
exit($failed === 0 ? 0 : 1);
