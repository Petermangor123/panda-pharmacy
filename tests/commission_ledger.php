<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_commission_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_commission_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_commission_test')) {
    fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
    exit(1);
}

if (($argv[1] ?? '') === 'worker') {
    $result = apply_order_status((int) ($argv[2] ?? 0), 'completed', (int) ($argv[3] ?? 0), 'race');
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

function commission_count(?int $orderId = null): int
{
    $sql = 'SELECT COUNT(*) FROM ' . panda_table('platform_commissions') . '';
    if ($orderId !== null) {
        $sql .= ' WHERE order_id = ' . $orderId;
    }

    return (int) db()->query($sql)->fetchColumn();
}

function commission_row(int $orderId): ?array
{
    $statement = db()->prepare(
        'SELECT commission_base, commission_rate_bps, commission_amount, currency, earning_status
         FROM ' . panda_table('platform_commissions') . ' WHERE order_id = :order_id'
    );
    $statement->execute(['order_id' => $orderId]);
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function order_state(int $orderId): array
{
    $statement = db()->prepare(
        'SELECT order_status, payment_status, subtotal, delivery_fee, total, currency FROM ' . panda_table('orders') . ' WHERE order_id = :order_id'
    );
    $statement->execute(['order_id' => $orderId]);
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('Missing order ' . $orderId);
    }

    return $row;
}

check('pesewas 1000.00 at 500 bps is 50.00', commission_amount_minor(100000, 500) === 5000);
check('pesewas 1 at 500 bps rounds half-up to 0', commission_amount_minor(1, 500) === 0);
check('pesewas 10 at 500 bps rounds half-up to 1', commission_amount_minor(10, 500) === 1);
check('pesewas 333 at 500 bps rounds half-up to 17', commission_amount_minor(333, 500) === 17);
check('a zero base records zero commission', commission_amount_minor(0, 500) === 0);
check('rate label for 500 basis points is 5%', commission_rate_label(500) === '5%');

save_setting('delivery_fee', '10.00');
save_setting('delivery_fee_currency', 'GHS');
$deliveryQuote = checkout_totals('delivery', 100000);
$collectionQuote = checkout_totals('collection', 100000);
check(
    'customer delivery checkout stays medicine subtotal plus delivery',
    ($deliveryQuote['ok'] ?? false) === true
        && ($deliveryQuote['total_cents'] ?? 0) === 101000
        && ($deliveryQuote['delivery_fee_cents'] ?? 0) === 1000
        && ($deliveryQuote['total'] ?? '') === '1010.00'
        && ($deliveryQuote['delivery_fee'] ?? '') === '10.00'
        && !array_key_exists('commission', $deliveryQuote)
        && !array_key_exists('commission_amount', $deliveryQuote)
);
check(
    'customer collection checkout does not add commission',
    ($collectionQuote['ok'] ?? false) === true
        && ($collectionQuote['total_cents'] ?? 0) === 100000
        && ($collectionQuote['delivery_fee_cents'] ?? 0) === 0
        && !array_key_exists('commission', $collectionQuote)
);

$customerFiles = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/public', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
        continue;
    }
    $path = str_replace('\\', '/', $file->getPathname());
    if (str_ends_with($path, '/public/admin/commissions.php')) {
        continue;
    }
    $customerFiles[] = $path;
}
$customerFiles[] = dirname(__DIR__) . '/app/includes/paystack.php';
$customerFiles[] = dirname(__DIR__) . '/app/includes/cart.php';
$customerFiles[] = dirname(__DIR__) . '/app/includes/notifications.php';
$customerFiles[] = dirname(__DIR__) . '/app/includes/pharmacist_nav.php';
$exposed = [];
foreach ($customerFiles as $path) {
    $source = (string) file_get_contents($path);
    if (preg_match('/commission/i', $source) === 1) {
        $exposed[] = $path;
    }
}
check('customer, pharmacist, clinic, and Paystack files do not mention commission', $exposed === []);
$completedNotice = customer_status_message('completed', '0010', 'delivery');
check(
    'the customer completion notice does not mention commission',
    stripos($completedNotice[0] . ' ' . $completedNotice[1], 'commission') === false
);
$paystackSource = (string) file_get_contents(dirname(__DIR__) . '/app/includes/paystack.php');
check(
    'Paystack checkout still initializes and verifies without a split',
    str_contains($paystackSource, 'function paystack_begin_checkout')
        && str_contains($paystackSource, 'function paystack_verify_reference')
        && str_contains($paystackSource, 'function paystack_apply_event')
        && str_contains($paystackSource, '/transaction/initialize')
        && str_contains($paystackSource, '/transaction/verify/')
        && !str_contains($paystackSource, 'subaccount')
        && !str_contains($paystackSource, 'split_code')
);
$pageSource = (string) file_get_contents(dirname(__DIR__) . '/public/admin/commissions.php');
$pharmacistNav = (string) file_get_contents(dirname(__DIR__) . '/app/includes/pharmacist_nav.php');
check(
    'the commission report is admin-only',
    str_contains($pageSource, "require_role('admin')")
        && !str_contains($pageSource, "require_role('admin', 'pharmacist')")
        && !str_contains($pharmacistNav, 'commissions.php')
);
check('a pharmacist cannot view commission', user_can_view_platform_commissions(['role' => 'pharmacist', 'status' => 'active']) === false);
check('a customer cannot view commission', user_can_view_platform_commissions(['role' => 'customer', 'status' => 'active']) === false);
check('a clinic user cannot view commission', user_can_view_platform_commissions(['role' => 'clinic', 'status' => 'active']) === false);
check('an anonymous user cannot view commission', user_can_view_platform_commissions(null) === false);
check('an active administrator can view commission', user_can_view_platform_commissions(['role' => 'admin', 'status' => 'active']) === true);

db()->exec('SET FOREIGN_KEY_CHECKS=0');
db()->exec("DELETE c FROM " . panda_table('platform_commissions') . " c INNER JOIN " . panda_table('orders') . " o ON o.order_id = c.order_id WHERE o.order_ref LIKE 'CM%'");
db()->exec("DELETE FROM " . panda_table('customer_notifications') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CM%')");
db()->exec("DELETE FROM " . panda_table('order_status_history') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CM%')");
db()->exec("DELETE FROM " . panda_table('payment_events') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CM%')");
db()->exec("DELETE FROM " . panda_table('payments') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CM%')");
db()->exec("DELETE FROM " . panda_table('order_items') . " WHERE order_id IN (SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CM%')");
db()->exec("DELETE FROM " . panda_table('orders') . " WHERE order_ref LIKE 'CM%'");
db()->exec("DELETE FROM " . panda_table('products') . " WHERE name = 'Commission Paracetamol'");
db()->exec("DELETE FROM " . panda_table('categories') . " WHERE name = 'Commission'");
db()->exec("DELETE FROM " . panda_table('users') . " WHERE email LIKE 'cm-%@example.test'");
save_setting('commission_rate_bps', '500');
db()->exec('SET FOREIGN_KEY_CHECKS=1');

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status) VALUES
     ('Commission Admin', 'cm-admin@example.test', 'hash', 'admin', 'active'),
     ('Commission Pharmacist', 'cm-pharmacist@example.test', 'hash', 'pharmacist', 'active'),
     ('Commission Customer', 'cm-customer@example.test', 'hash', 'customer', 'active'),
     ('Commission Clinic', 'cm-clinic@example.test', 'hash', 'clinic', 'active')"
);
$adminId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'cm-admin@example.test'")->fetchColumn();
$pharmacistId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'cm-pharmacist@example.test'")->fetchColumn();
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'cm-customer@example.test'")->fetchColumn();
$clinicId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'cm-clinic@example.test'")->fetchColumn();

db()->exec("INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Commission', 'Test category', 1)");
$categoryId = (int) db()->lastInsertId();
$product = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, price_currency, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, 10.00, :price_currency, 100, 0, 1)'
);
$product->execute([
    'category_id' => $categoryId,
    'name' => 'Commission Paracetamol',
    'description' => 'Temporary test product',
    'price_currency' => 'GHS',
]);
$productId = (int) db()->lastInsertId();

$insertOrder = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, :order_type, :fulfilment, \'0240000000\',
        :subtotal, :delivery_fee, :total, :currency, :payment_method, :payment_status, :order_status
     )'
);
$insertItem = db()->prepare(
    'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
     VALUES (:order_id, :product_id, 1, :unit_price, :line_total)'
);
$insertPayment = db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (
        order_id, provider, provider_reference, gateway_transaction_id, amount, currency, status, verified_by, confirmed_by
     ) VALUES (
        :order_id, :provider, :provider_reference, :gateway_transaction_id, :amount, :currency, :status, :verified_by, :confirmed_by
     )'
);

$make = static function (
    string $ref,
    int $userId,
    string $type,
    string $subtotal,
    string $delivery,
    string $total,
    string $currency,
    string $method,
    string $paymentStatus,
    string $orderStatus,
    string $lineTotal,
    ?array $payment
) use ($insertOrder, $insertItem, $insertPayment, $productId): int {
    $insertOrder->execute([
        'user_id' => $userId,
        'order_ref' => $ref,
        'order_type' => $type,
        'fulfilment' => $delivery === '0.00' ? 'collection' : 'delivery',
        'subtotal' => $subtotal,
        'delivery_fee' => $delivery,
        'total' => $total,
        'currency' => $currency,
        'payment_method' => $method,
        'payment_status' => $paymentStatus,
        'order_status' => $orderStatus,
    ]);
    $orderId = (int) db()->lastInsertId();
    $insertItem->execute([
        'order_id' => $orderId,
        'product_id' => $productId,
        'unit_price' => $lineTotal,
        'line_total' => $lineTotal,
    ]);
    if ($payment !== null) {
        $insertPayment->execute([
            'order_id' => $orderId,
            'provider' => $payment['provider'],
            'provider_reference' => $payment['reference'],
            'gateway_transaction_id' => $payment['gateway'],
            'amount' => $payment['amount'],
            'currency' => $payment['currency'],
            'status' => $payment['status'],
            'verified_by' => $payment['verified_by'],
            'confirmed_by' => $payment['confirmed_by'],
        ]);
    }

    return $orderId;
};

$paidPaystack = static function (string $reference, string $amount, string $gateway) use ($adminId): array {
    return [
        'provider' => 'paystack',
        'reference' => $reference,
        'gateway' => $gateway,
        'amount' => $amount,
        'currency' => 'GHS',
        'status' => 'paid',
        'verified_by' => 'gateway',
        'confirmed_by' => null,
    ];
};

$mainId = $make(
    'CM-GHS-MAIN',
    $customerId,
    'customer',
    '1000.00',
    '10.00',
    '1010.00',
    'GHS',
    'paystack',
    'paid',
    'ready',
    '1000.00',
    $paidPaystack('CM-PSK-MAIN', '1010.00', '9001001')
);
check('a paid order that is not completed has no commission', commission_count($mainId) === 0 && order_state($mainId)['order_status'] === 'ready');

$completed = apply_order_status($mainId, 'completed', $pharmacistId, '');
$mainRow = commission_row($mainId);
$mainState = order_state($mainId);
$notice = db()->prepare('SELECT title, body FROM ' . panda_table('customer_notifications') . ' WHERE order_id = :order_id');
$notice->execute(['order_id' => $mainId]);
$noticeRow = $notice->fetch() ?: ['title' => '', 'body' => ''];
check(
    'a completed GHS order records exactly 5% of the medicine subtotal',
    ($completed['ok'] ?? false) === true
        && $mainState['order_status'] === 'completed'
        && $mainState['subtotal'] === '1000.00'
        && $mainState['delivery_fee'] === '10.00'
        && $mainState['total'] === '1010.00'
        && $mainRow !== null
        && $mainRow['commission_base'] === '1000.00'
        && (int) $mainRow['commission_rate_bps'] === 500
        && $mainRow['commission_amount'] === '50.00'
        && $mainRow['currency'] === 'GHS'
        && $mainRow['earning_status'] === 'earned'
        && commission_count($mainId) === 1
);
check(
    'the stored customer notice for that completion does not mention commission',
    stripos((string) $noticeRow['title'] . ' ' . (string) $noticeRow['body'], 'commission') === false
);

$again = apply_order_status($mainId, 'completed', $adminId, 'again');
$duplicateBlocked = false;
try {
    db()->prepare(
        'INSERT INTO ' . panda_table('platform_commissions') . '
            (order_id, commission_base, commission_rate_bps, commission_amount, currency, earning_status, recorded_by)
         VALUES (:order_id, \'1000.00\', 500, \'50.00\', \'GHS\', \'earned\', :recorded_by)'
    )->execute(['order_id' => $mainId, 'recorded_by' => $adminId]);
} catch (PDOException) {
    $duplicateBlocked = true;
}
check(
    'a second completion cannot create a second commission row',
    ($again['ok'] ?? true) === false
        && order_state($mainId)['order_status'] === 'completed'
        && commission_count($mainId) === 1
        && $duplicateBlocked
        && commission_row($mainId)['commission_amount'] === '50.00'
);

$unpaidId = $make('CM-UNPAID', $customerId, 'customer', '1000.00', '0.00', '1000.00', 'GHS', 'cash_on_collection', 'unpaid', 'ready', '1000.00', null);
$unpaidResult = apply_order_status($unpaidId, 'completed', $pharmacistId, 'unpaid');
check(
    'an unpaid order generates no commission and is not completed',
    ($unpaidResult['ok'] ?? true) === false
        && order_state($unpaidId)['order_status'] === 'ready'
        && commission_count($unpaidId) === 0
);

$failedId = $make('CM-FAILED', $customerId, 'customer', '80.00', '0.00', '80.00', 'GHS', 'paystack', 'failed', 'ready', '80.00', [
    'provider' => 'paystack',
    'reference' => 'CM-PSK-FAILED',
    'gateway' => null,
    'amount' => '80.00',
    'currency' => 'GHS',
    'status' => 'failed',
    'verified_by' => null,
    'confirmed_by' => null,
]);
$failedResult = apply_order_status($failedId, 'completed', $pharmacistId, 'failed');
check(
    'a failed payment generates no commission',
    ($failedResult['ok'] ?? true) === false
        && order_state($failedId)['order_status'] === 'ready'
        && commission_count($failedId) === 0
);

$cancelId = $make('CM-CANCEL', $customerId, 'customer', '40.00', '0.00', '40.00', 'GHS', 'paystack', 'paid', 'ready', '40.00', $paidPaystack('CM-PSK-CANCEL', '40.00', '9001002'));
$cancel = apply_order_status($cancelId, 'cancelled', $pharmacistId, 'cancel before completion');
$cancelComplete = apply_order_status($cancelId, 'completed', $pharmacistId, 'too late');
check(
    'a cancelled order generates no commission',
    ($cancel['ok'] ?? false) === true
        && order_state($cancelId)['order_status'] === 'cancelled'
        && ($cancelComplete['ok'] ?? true) === false
        && commission_count($cancelId) === 0
);

$rejectId = $make('CM-REJECT', $customerId, 'customer', '15.00', '0.00', '15.00', 'GHS', 'cash_on_collection', 'unpaid', 'pending_prescription', '15.00', null);
$reject = apply_order_status($rejectId, 'rejected', $pharmacistId, 'prescription rejected');
$rejectComplete = apply_order_status($rejectId, 'completed', $pharmacistId, 'too late');
check(
    'a rejected prescription order generates no commission',
    ($reject['ok'] ?? false) === true
        && order_state($rejectId)['order_status'] === 'rejected'
        && ($rejectComplete['ok'] ?? true) === false
        && commission_count($rejectId) === 0
);

$cashId = $make('CM-CASH', $customerId, 'customer', '20.00', '0.00', '20.00', 'GHS', 'cash_on_collection', 'paid', 'ready', '20.00', [
    'provider' => 'cash',
    'reference' => 'CM-CASH-RCPT',
    'gateway' => null,
    'amount' => '20.00',
    'currency' => 'GHS',
    'status' => 'paid',
    'verified_by' => 'staff_receipt',
    'confirmed_by' => $adminId,
]);
$cashDone = apply_order_status($cashId, 'completed', $pharmacistId, '');
$cashRow = commission_row($cashId);
check(
    'an eligible cash order generates 5% commission after completion',
    ($cashDone['ok'] ?? false) === true
        && $cashRow !== null
        && $cashRow['commission_base'] === '20.00'
        && (int) $cashRow['commission_rate_bps'] === 500
        && $cashRow['commission_amount'] === '1.00'
        && order_state($cashId)['total'] === '20.00'
);

$clinicIdOrder = $make('CM-CLINIC', $clinicId, 'clinic_bulk', '1000.00', '10.00', '1010.00', 'GHS', 'paystack', 'paid', 'ready', '1000.00', $paidPaystack('CM-PSK-CLINIC', '1010.00', '9001003'));
$clinicDone = apply_order_status($clinicIdOrder, 'completed', $pharmacistId, '');
check(
    'a clinic bulk order is completed without commission',
    ($clinicDone['ok'] ?? false) === true
        && order_state($clinicIdOrder)['order_status'] === 'completed'
        && commission_count($clinicIdOrder) === 0
);

$sspId = $make('CM-SSP', $customerId, 'customer', '25.00', '0.00', '25.00', 'SSP', 'cash_on_collection', 'paid', 'ready', '25.00', [
    'provider' => 'cash',
    'reference' => 'CM-SSP-RCPT',
    'gateway' => null,
    'amount' => '25.00',
    'currency' => 'SSP',
    'status' => 'paid',
    'verified_by' => 'staff_receipt',
    'confirmed_by' => $adminId,
]);
$sspDone = apply_order_status($sspId, 'completed', $pharmacistId, '');
check(
    'an SSP order is completed without commission',
    ($sspDone['ok'] ?? false) === true
        && order_state($sspId)['order_status'] === 'completed'
        && order_state($sspId)['currency'] === 'SSP'
        && commission_count($sspId) === 0
);

$mismatchId = $make('CM-MISMATCH', $customerId, 'customer', '1000.00', '0.00', '1000.00', 'GHS', 'paystack', 'paid', 'ready', '10.00', $paidPaystack('CM-PSK-BAD', '1000.00', '9001004'));
$mismatch = apply_order_status($mismatchId, 'completed', $pharmacistId, '');
check(
    'a subtotal that does not match the lines rolls completion back',
    ($mismatch['ok'] ?? true) === false
        && order_state($mismatchId)['order_status'] === 'ready'
        && commission_count($mismatchId) === 0
);

$historical = commission_row($mainId);
save_setting('commission_rate_bps', '750');
$historicalAfter = commission_row($mainId);
$rateOrder = $make('CM-RATE2', $customerId, 'customer', '1000.00', '0.00', '1000.00', 'GHS', 'paystack', 'paid', 'ready', '1000.00', $paidPaystack('CM-PSK-RATE', '1000.00', '9001005'));
$rateDone = apply_order_status($rateOrder, 'completed', $pharmacistId, '');
$rateRow = commission_row($rateOrder);
check(
    'a later rate change leaves the saved historical commission unchanged',
    $historical !== null
        && $historicalAfter !== null
        && (int) $historicalAfter['commission_rate_bps'] === 500
        && $historicalAfter['commission_amount'] === '50.00'
        && (int) $historical['commission_rate_bps'] === 500
);
check(
    'a newly completed order saves the current rate',
    ($rateDone['ok'] ?? false) === true
        && $rateRow !== null
        && (int) $rateRow['commission_rate_bps'] === 750
        && $rateRow['commission_amount'] === '75.00'
        && $rateRow['commission_base'] === '1000.00'
);

$raceId = $make('CM-RACE', $customerId, 'customer', '40.00', '0.00', '40.00', 'GHS', 'paystack', 'paid', 'ready', '40.00', $paidPaystack('CM-PSK-RACE', '40.00', '9001006'));
$startWorker = static function (int $orderId, int $actorId) {
    $command = [PHP_BINARY, __FILE__, 'worker', (string) $orderId, (string) $actorId];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    if (is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    return ['process' => $process, 'pipes' => $pipes];
};
$firstWorker = $startWorker($raceId, $pharmacistId);
$secondWorker = $startWorker($raceId, $adminId);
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
$raceRow = commission_row($raceId);
check(
    'concurrent completion creates one commission row',
    $successes === 1
        && commission_count($raceId) === 1
        && order_state($raceId)['order_status'] === 'completed'
        && $raceRow !== null
        && (int) $raceRow['commission_rate_bps'] === 750
        && $raceRow['commission_amount'] === '3.00'
);

$report = platform_commission_report(null, null);
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$todayReport = platform_commission_report($today . ' 00:00:00', (new DateTimeImmutable('tomorrow'))->format('Y-m-d') . ' 00:00:00');
$emptyReport = platform_commission_report('2099-01-01 00:00:00', '2099-01-02 00:00:00');
check(
    'the commission report totals the saved ledger rows',
    ($report['ready'] ?? false) === true
        && ($report['orders'] ?? 0) === 4
        && ($report['medicine_sales'] ?? '') === '2060.00'
        && ($report['commission'] ?? '') === '129.00'
        && in_array(500, $report['rates'], true)
        && in_array(750, $report['rates'], true)
        && ($todayReport['orders'] ?? 0) === 4
        && ($emptyReport['orders'] ?? -1) === 0
        && ($emptyReport['commission'] ?? '') === '0.00'
);

db()->prepare('UPDATE ' . panda_table('platform_commissions') . ' SET created_at = :created_at WHERE order_id = :order_id')
    ->execute(['created_at' => '2020-01-15 09:00:00', 'order_id' => $cashId]);
$oldRange = platform_commission_report('2020-01-01 00:00:00', '2020-02-01 00:00:00');
$currentRange = platform_commission_report($today . ' 00:00:00', (new DateTimeImmutable('tomorrow'))->format('Y-m-d') . ' 00:00:00');
check(
    'the commission report can be filtered by the date the commission was recorded',
    ($oldRange['orders'] ?? 0) === 1
        && ($oldRange['medicine_sales'] ?? '') === '20.00'
        && ($oldRange['commission'] ?? '') === '1.00'
        && ($currentRange['orders'] ?? 0) === 3
);

save_setting('commission_rate_bps', '500');
echo $failed === 0 ? "ALL PASS\n" : ($failed . " FAILED\n");
exit($failed === 0 ? 0 : 1);
