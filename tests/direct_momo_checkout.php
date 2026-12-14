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

function cleanup_direct_fixtures(): void
{
    $pdo = db();
    $pdo->exec('DELETE FROM ' . panda_table('payment_events') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref IN (\'990811\', \'990812\', \'990813\'))');
    $pdo->exec('DELETE FROM ' . panda_table('payments') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref IN (\'990811\', \'990812\', \'990813\'))');
    $pdo->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_ref IN (\'990811\', \'990812\', \'990813\')');
    $pdo->exec('DELETE FROM ' . panda_table('users') . ' WHERE email = \'direct-momo@example.com\'');
}

function protected_rows(): string
{
    $rows = db()->query(
        'SELECT o.order_ref, o.order_status, o.payment_status, p.payment_id, p.status, p.provider_reference, p.amount
         FROM ' . panda_table('orders') . ' o
         LEFT JOIN ' . panda_table('payments') . ' p ON p.order_id = o.order_id
         WHERE o.order_ref IN (\'0026\', \'0027\', \'0028\', \'26\', \'27\', \'28\')
         ORDER BY o.order_ref, p.payment_id'
    )->fetchAll();

    return json_encode($rows) ?: '';
}

$beforeProtected = protected_rows();
$ordersBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();
$stockBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_movements') . '')->fetchColumn();
cleanup_direct_fixtures();

$checkoutPage = (string) file_get_contents(dirname(__DIR__) . '/public/checkout.php');
$checkoutJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/checkout.js');
check('the place button names card or Mobile Money', str_contains($checkoutPage, 'Place order &amp; Pay with card or Mobile Money') && str_contains($checkoutJs, 'Place order & Pay with card or Mobile Money'));
check('cash on delivery keeps the plain place button', str_contains($checkoutJs, "'Place order'"));
check('checkout does not describe Paystack test mode to the customer', !str_contains($checkoutPage, 'test mode'));

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status)
     VALUES ('Direct Mobile Money', 'direct-momo@example.com', 'hash', 'customer', 'active')"
);
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'direct-momo@example.com'")->fetchColumn();
$insert = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, :order_type, \'collection\', \'+211912345678\',
        \'15.00\', \'0.00\', \'15.00\', \'GHS\', \'paystack\', \'pending\', :order_status
     )'
);
$insert->execute([
    'user_id' => $customerId,
    'order_ref' => '990812',
    'order_type' => 'customer',
    'order_status' => 'pending_prescription',
]);
$prescriptionId = (int) db()->lastInsertId();
$insert->execute([
    'user_id' => $customerId,
    'order_ref' => '990813',
    'order_type' => 'customer',
    'order_status' => 'cancelled',
]);
$cancelledId = (int) db()->lastInsertId();
$insert->execute([
    'user_id' => $customerId,
    'order_ref' => '990811',
    'order_type' => 'clinic_bulk',
    'order_status' => 'awaiting_payment',
]);
$payId = (int) db()->lastInsertId();

$actor = ['user_id' => $customerId, 'role' => 'customer'];
$clinicActor = ['user_id' => $customerId, 'role' => 'clinic'];
$prescription = paystack_unpaid_checkout($prescriptionId, $actor);
$cancelled = paystack_unpaid_checkout($cancelledId, $actor);
check('a prescription order is not sent to payment', ($prescription['opened'] ?? true) === false);
check('a cancelled order is not sent to payment', ($cancelled['opened'] ?? true) === false);
check('those orders created no payment', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . ' WHERE order_id IN (' . $prescriptionId . ', ' . $cancelledId . ')')->fetchColumn() === 0);

$started = paystack_unpaid_checkout($payId, $clinicActor);
$url = (string) ($started['authorization_url'] ?? '');
check(
    'an unpaid Mobile Money order opens Paystack',
    ($started['opened'] ?? false) === true && ($started['ok'] ?? false) === true && paystack_authorization_url_ok($url)
);
if (($started['ok'] ?? false) !== true) {
    fwrite(STDERR, 'checkout error: ' . (string) ($started['error'] ?? 'none') . PHP_EOL);
}
$again = paystack_unpaid_checkout($payId, $clinicActor);
$statuses = db()->query('SELECT status FROM ' . panda_table('payments') . ' WHERE order_id = ' . $payId)->fetchAll(PDO::FETCH_COLUMN);
$openPayments = count(array_filter($statuses, static fn (mixed $status): bool => $status === 'pending'));
check('another open stays on Paystack for the same order', ($again['ok'] ?? false) === true && paystack_authorization_url_ok((string) ($again['authorization_url'] ?? '')));
check('only one payment attempt stays open', $openPayments === 1 && !in_array('paid', $statuses, true));
check('the checkout amount was not taken from the browser', (string) db()->query('SELECT amount FROM ' . panda_table('payments') . ' WHERE order_id = ' . $payId . ' ORDER BY payment_id DESC LIMIT 1')->fetchColumn() === '15.00');
check('a repeated checkout did not create another order', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . ' WHERE order_ref = \'990811\'')->fetchColumn() === 1);

cleanup_direct_fixtures();
check('test orders were removed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn() === $ordersBefore);
check('test payments were removed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn() === $paymentsBefore);
check('stock was not changed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_movements') . '')->fetchColumn() === $stockBefore);
check('orders 0026, 0027 and 0028 were not changed', protected_rows() === $beforeProtected);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
