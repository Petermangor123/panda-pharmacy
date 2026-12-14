<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_ghs_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_ghs_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_ghs_test')) {
    fwrite(STDERR, "Unexpected database.\n");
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

function cleanup_customer_payment_fixtures(): void
{
    $pdo = db();
    $pdo->exec('DELETE FROM ' . panda_table('payment_events') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref LIKE \'CUSTPAY%\')');
    $pdo->exec('DELETE FROM ' . panda_table('payments') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref LIKE \'CUSTPAY%\')');
    $pdo->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_ref LIKE \'CUSTPAY%\'');
    $pdo->exec('DELETE FROM ' . panda_table('users') . ' WHERE email = \'custpay@example.test\'');
}

function protected_payment_fingerprint(): string
{
    $rows = db()->query(
        'SELECT o.order_ref, p.payment_id, p.status, p.provider_reference, p.amount, p.updated_at
         FROM ' . panda_table('payments') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         WHERE o.order_ref IN (\'0026\', \'26\', \'00026\')
         ORDER BY p.payment_id'
    )->fetchAll();

    return json_encode($rows) ?: '';
}

function render_summary(array $order, array $payments): string
{
    ob_start();
    render_customer_payment_block($order, $payments, '/order.php?id=' . (int) ($order['order_id'] ?? 0));
    $html = ob_get_clean();

    return is_string($html) ? $html : '';
}

$beforeFingerprint = protected_payment_fingerprint();
$ordersBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();

cleanup_customer_payment_fixtures();

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status)
     VALUES ('Payment History Customer', 'custpay@example.test', 'hash', 'customer', 'active')"
);
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'custpay@example.test'")->fetchColumn();

$insertOrder = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, \'customer\', \'collection\', \'0240000000\',
        \'20.00\', \'0.00\', \'20.00\', \'GHS\', \'paystack\', :payment_status, \'awaiting_payment\'
     )'
);
$insertPayment = db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (
        order_id, provider, provider_reference, gateway_transaction_id, amount, currency, status, verified_by, raw_response
     ) VALUES (
        :order_id, \'paystack\', :reference, :gateway_transaction_id, \'20.00\', \'GHS\', :status, :verified_by, :raw_response
     )'
);

$makeOrder = static function (string $ref, string $paymentStatus) use ($insertOrder, $customerId): array {
    $insertOrder->execute([
        'user_id' => $customerId,
        'order_ref' => $ref,
        'payment_status' => $paymentStatus,
    ]);
    $orderId = (int) db()->lastInsertId();

    return [
        'order_id' => $orderId,
        'order_ref' => $ref,
        'payment_method' => 'paystack',
        'payment_status' => $paymentStatus,
        'order_status' => 'awaiting_payment',
        'currency' => 'GHS',
        'total' => '20.00',
    ];
};

$addPayment = static function (int $orderId, string $reference, string $status, ?string $gatewayId = null) use ($insertPayment): void {
    $insertPayment->execute([
        'order_id' => $orderId,
        'reference' => $reference,
        'gateway_transaction_id' => $gatewayId,
        'status' => $status,
        'verified_by' => $status === 'paid' ? 'gateway' : null,
        'raw_response' => 'Stored for staff audit. The order is not changed by this test.',
    ]);
};

$pendingOrder = $makeOrder('CUSTPAYPEND', 'pending');
$addPayment((int) $pendingOrder['order_id'], 'CUSTPAYCANC1', 'cancelled');
$addPayment((int) $pendingOrder['order_id'], 'CUSTPAYCANC2', 'cancelled');
$addPayment((int) $pendingOrder['order_id'], 'CUSTPAYCANC3', 'cancelled');
$addPayment((int) $pendingOrder['order_id'], 'CUSTPAYPEND1', 'pending');

$paidOrder = $makeOrder('CUSTPAYPAID', 'paid');
$addPayment((int) $paidOrder['order_id'], 'CUSTPAYCANC4', 'cancelled');
$addPayment((int) $paidOrder['order_id'], 'CUSTPAYPAID1', 'paid', '910026001');

$failedOrder = $makeOrder('CUSTPAYFAIL', 'failed');
$addPayment((int) $failedOrder['order_id'], 'CUSTPAYFAIL1', 'failed');

$abandonedOrder = $makeOrder('CUSTPAYDROP', 'cancelled');
$addPayment((int) $abandonedOrder['order_id'], 'CUSTPAYDROP1', 'cancelled');
$addPayment((int) $abandonedOrder['order_id'], 'CUSTPAYDROP2', 'cancelled');

$pendingRows = order_payments((int) $pendingOrder['order_id']);
$pendingSummary = customer_payment_summary($pendingOrder, $pendingRows);
$pendingHtml = render_summary($pendingOrder, $pendingRows);
check('cancelled attempts collapse to the open payment', $pendingSummary['message'] === 'Waiting for Mobile Money approval.');
check('a pending payment can be continued', $pendingSummary['continue'] === true);
check('customer pending text hides references', !str_contains($pendingHtml, 'CUSTPAY') && !str_contains($pendingHtml, 'Reference'));
check('a waiting payment can be checked', str_contains($pendingHtml, 'Check payment status') && str_contains($pendingHtml, 'A new payment is not started while this one is waiting.'));
check('customer pending text hides the gateway name', !str_contains($pendingHtml, 'Paystack'));
check('staff still see every pending-order attempt', count($pendingRows) === 4);
check(
    'staff history keeps cancelled and pending references',
    array_column($pendingRows, 'provider_reference') === ['CUSTPAYCANC1', 'CUSTPAYCANC2', 'CUSTPAYCANC3', 'CUSTPAYPEND1']
);

db()->beginTransaction();
$open = open_pending_payment(db(), (int) $pendingOrder['order_id'], 'paystack');
db()->rollBack();
check('checkout reuses the pending reference', is_array($open) && ($open['provider_reference'] ?? '') === 'CUSTPAYPEND1');
check('an approval in progress is not replaced', paystack_stale_checkout_action('pending') === 'awaiting');
check('an ongoing approval is not replaced', paystack_stale_checkout_action('ongoing') === 'awaiting');
check('an abandoned attempt can be replaced', paystack_stale_checkout_action('abandoned') === 'replace');
check('a failed attempt can be replaced', paystack_stale_checkout_action('failed') === 'replace');
check('a successful attempt is confirmed', paystack_stale_checkout_action('success') === 'confirm');

$paidRows = order_payments((int) $paidOrder['order_id']);
$paidSummary = customer_payment_summary($paidOrder, $paidRows);
$paidHtml = render_summary($paidOrder, $paidRows);
check('a paid order shows one success message', $paidSummary['message'] === 'Payment successful.' && $paidSummary['continue'] === false);
check('a paid order does not offer another payment', !str_contains($paidHtml, 'Continue to card or Mobile Money'));
check('customer paid text hides earlier attempts', !str_contains($paidHtml, 'CUSTPAY') && substr_count($paidHtml, 'Payment successful.') === 1);
check('staff still see the paid order history', count($paidRows) === 2 && in_array('paid', array_column($paidRows, 'status'), true));

$failedRows = order_payments((int) $failedOrder['order_id']);
$failedSummary = customer_payment_summary($failedOrder, $failedRows);
$failedHtml = render_summary($failedOrder, $failedRows);
check('a failed payment invites another attempt', $failedSummary['message'] === 'Payment failed. You can try again.' && $failedSummary['continue'] === true);
check('customer failed text hides the reference', !str_contains($failedHtml, 'CUSTPAYFAIL1'));
check('staff still see the failed reference', count($failedRows) === 1 && ($failedRows[0]['provider_reference'] ?? '') === 'CUSTPAYFAIL1');

$droppedRows = order_payments((int) $abandonedOrder['order_id']);
$droppedSummary = customer_payment_summary($abandonedOrder, $droppedRows);
check('cancelled attempts read as not completed', $droppedSummary['message'] === 'Mobile Money payment not completed.' && $droppedSummary['continue'] === true);
check('staff still see both cancelled attempts', count($droppedRows) === 2);

$customerPage = (string) file_get_contents(dirname(__DIR__) . '/public/order.php');
$guestPage = (string) file_get_contents(dirname(__DIR__) . '/public/track.php');
$adminPage = (string) file_get_contents(dirname(__DIR__) . '/public/admin/order.php');
$pharmacistPage = (string) file_get_contents(dirname(__DIR__) . '/public/pharmacist/order.php');
check('customer order page no longer lists payment records', !str_contains($customerPage, 'Payment records') && !str_contains($customerPage, 'provider_reference'));
check('guest tracking no longer lists payment records', !str_contains($guestPage, 'Payment records') && !str_contains($guestPage, 'provider_reference'));
check('administrator order page still shows payment history', str_contains($adminPage, 'Payment history') && str_contains($adminPage, 'provider_reference'));
check('pharmacist order page still shows payment references', str_contains($pharmacistPage, 'provider_reference'));

$pendingStatus = (string) db()->query('SELECT payment_status FROM ' . panda_table('orders') . ' WHERE order_ref = \'CUSTPAYPEND\'')->fetchColumn();
$failedStatus = (string) db()->query('SELECT payment_status FROM ' . panda_table('orders') . ' WHERE order_ref = \'CUSTPAYFAIL\'')->fetchColumn();
$paidStatus = (string) db()->query('SELECT payment_status FROM ' . panda_table('orders') . ' WHERE order_ref = \'CUSTPAYPAID\'')->fetchColumn();
check('viewing history did not mark the pending order paid', $pendingStatus === 'pending');
check('viewing history did not mark the failed order paid', $failedStatus === 'failed');
check('the successful payment stayed paid', $paidStatus === 'paid');
check('fixture payments were not deleted', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . ' WHERE provider_reference LIKE \'CUSTPAY%\'')->fetchColumn() === 9);

cleanup_customer_payment_fixtures();

$ordersAfter = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsAfter = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();
check('test orders were removed', $ordersBefore === $ordersAfter);
check('test payments were removed', $paymentsBefore === $paymentsAfter);
check('order 0026 payment records were not changed', protected_payment_fingerprint() === $beforeFingerprint);
check('no fixture orders remain', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . ' WHERE order_ref LIKE \'CUSTPAY%\'')->fetchColumn() === 0);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
