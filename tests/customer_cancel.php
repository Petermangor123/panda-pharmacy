<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_cancel_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_cancel_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_cancel_test')) {
    fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
    exit(1);
}

if (($argv[1] ?? '') === 'worker') {
    $_POST['confirm_cancel'] = 'yes';
    $result = cancel_customer_order((int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0), false);
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit(($result['ok'] ?? false) === true ? 0 : 2);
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

function stock_of(int $productId): int
{
    $statement = db()->prepare('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
    $statement->execute(['product_id' => $productId]);

    return (int) $statement->fetchColumn();
}

function returns_for(int $orderId): int
{
    $statement = db()->prepare(
        "SELECT COUNT(*) FROM " . panda_table('stock_movements') . " WHERE order_id = :order_id AND reason = 'return'"
    );
    $statement->execute(['order_id' => $orderId]);

    return (int) $statement->fetchColumn();
}

function order_of(int $orderId): array
{
    $statement = db()->prepare('SELECT order_status, payment_status, user_id FROM ' . panda_table('orders') . ' WHERE order_id = :order_id');
    $statement->execute(['order_id' => $orderId]);
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('Missing order ' . $orderId);
    }

    return $row;
}

$_POST['confirm_cancel'] = 'yes';

db()->exec('SET FOREIGN_KEY_CHECKS=0');
db()->exec("DELETE FROM " . panda_table('stock_movements') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%')");
db()->exec("DELETE FROM " . panda_table('order_status_history') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%')");
db()->exec("DELETE FROM " . panda_table('payment_events') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%')");
db()->exec("DELETE FROM " . panda_table('payments') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%')");
db()->exec("DELETE FROM " . panda_table('prescriptions') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%')");
db()->exec("DELETE FROM " . panda_table('customer_notifications') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%')");
db()->exec("DELETE FROM " . panda_table('order_items') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%')");
db()->exec("DELETE FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CX%'");
db()->exec("DELETE FROM " . panda_table('products') . " WHERE name = 'Cancel Test Medicine'");
db()->exec("DELETE FROM " . panda_table('categories') . " WHERE name = 'Cancel Test'");
db()->exec("DELETE FROM " . panda_table('users') . " WHERE email LIKE 'cx-%@example.test'");
db()->exec('SET FOREIGN_KEY_CHECKS=1');

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status) VALUES
     ('Cancel Customer', 'cx-customer@example.test', 'hash', 'customer', 'active'),
     ('Cancel Other', 'cx-other@example.test', 'hash', 'customer', 'active'),
     ('Cancel Clinic', 'cx-clinic@example.test', 'hash', 'clinic', 'active')"
);
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'cx-customer@example.test'")->fetchColumn();
$otherId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'cx-other@example.test'")->fetchColumn();
$clinicId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'cx-clinic@example.test'")->fetchColumn();

db()->exec("INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Cancel Test', 'Test category', 1)");
$categoryId = (int) db()->lastInsertId();
$product = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, price_currency, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, 10.00, \'GHS\', 40, 1, 1)'
);
$product->execute([
    'category_id' => $categoryId,
    'name' => 'Cancel Test Medicine',
    'description' => 'Temporary test product',
]);
$productId = (int) db()->lastInsertId();

$insertOrder = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, guest_name, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :guest_name, :order_ref, \'customer\', \'collection\', \'0240000000\',
        \'10.00\', \'0.00\', \'10.00\', \'GHS\', \'paystack\', :payment_status, :order_status
     )'
);
$insertItem = db()->prepare(
    'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
     VALUES (:order_id, :product_id, 2, \'10.00\', \'20.00\')'
);

$make = static function (string $ref, ?int $userId, ?string $guestName, string $paymentStatus, string $orderStatus) use ($insertOrder, $insertItem, $productId): int {
    $insertOrder->execute([
        'user_id' => $userId,
        'guest_name' => $guestName,
        'order_ref' => $ref,
        'payment_status' => $paymentStatus,
        'order_status' => $orderStatus,
    ]);
    $orderId = (int) db()->lastInsertId();
    $insertItem->execute(['order_id' => $orderId, 'product_id' => $productId]);
    $reserved = deduct_order_stock(db(), $orderId, $userId ?? 0);
    if (($reserved['ok'] ?? false) !== true) {
        throw new RuntimeException('Could not reserve stock for ' . $ref);
    }

    return $orderId;
};

$before = stock_of($productId);
$prescriptionId = $make('CX-RX', $customerId, null, 'unpaid', 'pending_prescription');
db()->prepare(
    'INSERT INTO ' . panda_table('prescriptions') . ' (order_id, uploaded_by, submission_kind, status, medicine_text)
     VALUES (:order_id, :uploaded_by, \'written\', \'pending\', \'Test medicine\')'
)->execute(['order_id' => $prescriptionId, 'uploaded_by' => $customerId]);
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status)
     VALUES (:order_id, \'paystack\', :reference, \'10.00\', \'GHS\', \'pending\')'
)->execute(['order_id' => $prescriptionId, 'reference' => 'CX-PENDING']);
$afterReserve = stock_of($productId);
unset($_POST['confirm_cancel']);
$unconfirmed = cancel_customer_order($prescriptionId, $customerId, false);
$_POST['confirm_cancel'] = 'yes';
check(
    'cancellation without confirmation does not change the order',
    ($unconfirmed['ok'] ?? true) === false
        && order_of($prescriptionId)['order_status'] === 'pending_prescription'
        && stock_of($productId) === $afterReserve
);
$cancelledRx = cancel_customer_order($prescriptionId, $customerId, false);
$history = db()->prepare(
    'SELECT old_status, new_status, note, changed_by FROM ' . panda_table('order_status_history') . ' WHERE order_id = :order_id'
);
$history->execute(['order_id' => $prescriptionId]);
$historyRow = $history->fetch() ?: [];
$payment = db()->prepare('SELECT status FROM ' . panda_table('payments') . ' WHERE order_id = :order_id');
$payment->execute(['order_id' => $prescriptionId]);
$paymentRow = $payment->fetch() ?: [];
$events = db()->prepare("SELECT COUNT(*) FROM " . panda_table('payment_events') . " WHERE order_id = :order_id AND new_status = 'cancelled'");
$events->execute(['order_id' => $prescriptionId]);
$rxStill = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('prescriptions') . ' WHERE order_id = :order_id');
$rxStill->execute(['order_id' => $prescriptionId]);
check(
    'a prescription review order can be cancelled once and keeps its records',
    ($cancelledRx['ok'] ?? false) === true
        && order_of($prescriptionId)['order_status'] === 'cancelled'
        && order_of($prescriptionId)['payment_status'] === 'cancelled'
        && stock_of($productId) === $before
        && returns_for($prescriptionId) === 1
        && (string) ($historyRow['old_status'] ?? '') === 'pending_prescription'
        && (string) ($historyRow['new_status'] ?? '') === 'cancelled'
        && (string) ($historyRow['note'] ?? '') === 'Cancelled by the customer.'
        && (int) ($historyRow['changed_by'] ?? 0) === $customerId
        && (string) ($paymentRow['status'] ?? '') === 'cancelled'
        && (int) $events->fetchColumn() === 1
        && (int) $rxStill->fetchColumn() === 1
);
$again = cancel_customer_order($prescriptionId, $customerId, false);
check(
    'a second cancellation does not restore stock again',
    ($again['ok'] ?? true) === false
        && stock_of($productId) === $before
        && returns_for($prescriptionId) === 1
);

$unpaidId = $make('CX-UNPAID', $customerId, null, 'unpaid', 'awaiting_payment');
$held = stock_of($productId);
$unpaidCancel = cancel_customer_order($unpaidId, $customerId, false);
check(
    'an unpaid order that has not entered fulfilment can be cancelled',
    ($unpaidCancel['ok'] ?? false) === true
        && order_of($unpaidId)['order_status'] === 'cancelled'
        && stock_of($productId) === $held + 2
        && returns_for($unpaidId) === 1
);

$otherAttempt = cancel_customer_order($unpaidId, $otherId, false);
$foreignId = $make('CX-FOREIGN', $customerId, null, 'unpaid', 'awaiting_payment');
$foreignStock = stock_of($productId);
$stolen = cancel_customer_order($foreignId, $otherId, false);
check(
    'another customer cannot cancel the order by using its id',
    ($stolen['ok'] ?? true) === false
        && order_of($foreignId)['order_status'] === 'awaiting_payment'
        && stock_of($productId) === $foreignStock
        && ($otherAttempt['ok'] ?? true) === false
);

$paidId = $make('CX-PAID', $customerId, null, 'paid', 'awaiting_payment');
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, gateway_transaction_id, amount, currency, status, verified_by)
     VALUES (:order_id, \'paystack\', :reference, :gateway, \'10.00\', \'GHS\', \'paid\', \'gateway\')'
)->execute(['order_id' => $paidId, 'reference' => 'CX-PAID-REF', 'gateway' => '91001']);
$paidStock = stock_of($productId);
$paidCancel = cancel_customer_order($paidId, $customerId, false);
$paidPayment = db()->prepare('SELECT status FROM ' . panda_table('payments') . ' WHERE order_id = :order_id');
$paidPayment->execute(['order_id' => $paidId]);
check(
    'a paid order is not cancelled and its payment is not reversed',
    ($paidCancel['ok'] ?? true) === false
        && order_of($paidId)['order_status'] === 'awaiting_payment'
        && order_of($paidId)['payment_status'] === 'paid'
        && (string) $paidPayment->fetchColumn() === 'paid'
        && stock_of($productId) === $paidStock
        && returns_for($paidId) === 0
);

foreach (['confirmed' => 'CX-CONF', 'processing' => 'CX-PROC', 'ready' => 'CX-READY', 'out_for_delivery' => 'CX-SHIP', 'completed' => 'CX-DONE'] as $status => $ref) {
    $blockedId = $make($ref, $customerId, null, 'unpaid', $status);
    $blockedStock = stock_of($productId);
    $blocked = cancel_customer_order($blockedId, $customerId, false);
    check(
        'a customer cannot cancel a ' . $status . ' order',
        ($blocked['ok'] ?? true) === false
            && order_of($blockedId)['order_status'] === $status
            && stock_of($productId) === $blockedStock
            && returns_for($blockedId) === 0
    );
}

$clinicOrder = $make('CX-CLINIC', $clinicId, null, 'unpaid', 'awaiting_payment');
$clinicCancel = cancel_customer_order($clinicOrder, $clinicId, false);
check(
    'a clinic account cannot use the customer cancellation',
    ($clinicCancel['ok'] ?? true) === false
        && order_of($clinicOrder)['order_status'] === 'awaiting_payment'
);

$guestId = $make('CX-GUEST', null, 'Ama Mensah', 'unpaid', 'awaiting_payment');
$guestDenied = cancel_customer_order($guestId, null, true);
$guestDeniedStatus = order_of($guestId)['order_status'];
guest_grant($guestId);
$guestWrong = cancel_customer_order($foreignId, null, true);
$foreignAfterWrong = order_of($foreignId)['order_status'];
$guestStock = stock_of($productId);
$guestCancel = cancel_customer_order($guestId, null, true);
$guestHistory = db()->prepare('SELECT changed_by FROM ' . panda_table('order_status_history') . ' WHERE order_id = :order_id');
$guestHistory->execute(['order_id' => $guestId]);
check(
    'a guest cancellation requires the access grant and restores stock once',
    ($guestDenied['ok'] ?? true) === false
        && $guestDeniedStatus === 'awaiting_payment'
        && ($guestWrong['ok'] ?? true) === false
        && $foreignAfterWrong === 'awaiting_payment'
        && ($guestCancel['ok'] ?? false) === true
        && order_of($guestId)['order_status'] === 'cancelled'
        && stock_of($productId) === $guestStock + 2
        && returns_for($guestId) === 1
        && $guestHistory->fetchColumn() === null
);

$customerPage = (string) file_get_contents(dirname(__DIR__) . '/public/order.php');
$guestPage = (string) file_get_contents(dirname(__DIR__) . '/public/track.php');
$script = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/order-cancel.js');
$control = (string) file_get_contents(dirname(__DIR__) . '/app/includes/inventory.php');
check(
    'order pages show a cancel control that asks for confirmation',
    str_contains($customerPage, 'You can cancel this order')
        && str_contains($customerPage, 'render_customer_cancel_control')
        && str_contains($customerPage, '!== \'customer\'')
        && str_contains($guestPage, 'You can cancel this order')
        && str_contains($guestPage, 'render_customer_cancel_control')
        && str_contains($control, 'Cancel order')
        && str_contains($control, 'data-confirm-cancel')
        && str_contains($script, 'window.confirm')
);
check(
    'eligible orders are only prescription review and unpaid pre-fulfilment orders',
    customer_order_cancellable(['order_status' => 'pending_prescription', 'payment_status' => 'unpaid'])
        && customer_order_cancellable(['order_status' => 'awaiting_payment', 'payment_status' => 'pending'])
        && !customer_order_cancellable(['order_status' => 'awaiting_payment', 'payment_status' => 'paid'])
        && !customer_order_cancellable(['order_status' => 'completed', 'payment_status' => 'paid'])
        && !customer_order_cancellable(['order_status' => 'out_for_delivery', 'payment_status' => 'unpaid'])
);

$raceId = $make('CX-RACE', $customerId, null, 'unpaid', 'awaiting_payment');
$startWorker = static function (int $orderId, int $actorId) {
    $command = [PHP_BINARY, __FILE__, 'worker', (string) $orderId, (string) $actorId];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    return ['process' => $process, 'pipes' => $pipes];
};
$firstWorker = $startWorker($raceId, $customerId);
$secondWorker = $startWorker($raceId, $customerId);
$workerOutput = static function (array $worker): string {
    $stdout = is_resource($worker['pipes'][1] ?? null) ? (string) stream_get_contents($worker['pipes'][1]) : '';
    $stderr = is_resource($worker['pipes'][2] ?? null) ? (string) stream_get_contents($worker['pipes'][2]) : '';
    foreach ([1, 2] as $index) {
        if (is_resource($worker['pipes'][$index] ?? null)) {
            fclose($worker['pipes'][$index]);
        }
    }
    if (is_resource($worker['process'])) {
        proc_close($worker['process']);
    }

    return $stdout . $stderr;
};
$firstOutput = $workerOutput($firstWorker);
$secondOutput = $workerOutput($secondWorker);
$successes = (str_contains($firstOutput, '"ok":true') ? 1 : 0) + (str_contains($secondOutput, '"ok":true') ? 1 : 0);
check(
    'concurrent cancellation restores stock once',
    $successes === 1
        && order_of($raceId)['order_status'] === 'cancelled'
        && returns_for($raceId) === 1
);

echo $failed === 0 ? "ALL PASS\n" : ($failed . " FAILED\n");
exit($failed === 0 ? 0 : 1);
