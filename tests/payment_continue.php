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

function cleanup_continue_fixtures(): void
{
    $pdo = db();
    $pdo->exec('DELETE FROM ' . panda_table('payment_events') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref LIKE \'CONT%\')');
    $pdo->exec('DELETE FROM ' . panda_table('payments') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref LIKE \'CONT%\')');
    $pdo->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_ref LIKE \'CONT%\'');
    $pdo->exec('DELETE FROM ' . panda_table('users') . ' WHERE email = \'continue@example.com\'');
}

function protected_rows(string $refs): string
{
    $statement = db()->query(
        'SELECT o.order_ref, o.order_status, o.payment_status, g.token_hash, p.payment_id, p.status, p.provider_reference, p.amount
         FROM ' . panda_table('orders') . ' o
         LEFT JOIN ' . panda_table('guest_order_access') . ' g ON g.order_id = o.order_id
         LEFT JOIN ' . panda_table('payments') . ' p ON p.order_id = o.order_id
         WHERE o.order_ref IN (' . $refs . ')
         ORDER BY o.order_ref, p.payment_id'
    );
    $rows = $statement->fetchAll();

    return json_encode($rows) ?: '';
}

$protectedSql = '\'0026\', \'26\', \'00026\', \'0027\', \'27\', \'00027\'';
$beforeProtected = protected_rows($protectedSql);
$ordersBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();
$stockBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_movements') . '')->fetchColumn();

cleanup_continue_fixtures();

$payload = paystack_checkout_payload(
    ['order_id' => 27, 'order_ref' => 'CONT', 'email' => 'continue@example.com'],
    'CONTREF12345678',
    2500
);
check('metadata order id is a string', ($payload['metadata']['order_id'] ?? null) === '27' && is_string($payload['metadata']['order_id']));
check('metadata order number is a string', ($payload['metadata']['order_ref'] ?? null) === 'CONT');
check('checkout amount is pesewas in GHS', ($payload['amount'] ?? 0) === 2500 && ($payload['currency'] ?? '') === 'GHS');
check('checkout offers card and Mobile Money', ($payload['channels'] ?? null) === ['card', 'mobile_money']);

check('unverified checkout without a link retries the same reference', paystack_continue_plan(false, '', false) === 'initialize');
check('unverified checkout keeps a stored link', paystack_continue_plan(false, '', true) === 'redirect_stored');
check('a pending approval with a link is reused', paystack_continue_plan(true, 'pending', true) === 'redirect_stored');
check('a pending approval without a link is not replaced', paystack_continue_plan(true, 'ongoing', false) === 'awaiting_hold');
check('processing is not treated as abandoned', paystack_continue_plan(true, 'processing', false) === 'awaiting_hold');
check('an abandoned transaction can be replaced', paystack_continue_plan(true, 'abandoned', true) === 'replace');
check('a failed transaction can be replaced', paystack_continue_plan(true, 'failed', false) === 'replace');
check('a successful transaction is confirmed', paystack_continue_plan(true, 'success', true) === 'confirm');
check('an unknown verified status is held', paystack_continue_plan(true, 'mystery', false) === 'hold');
check('an unknown status keeps a stored link', paystack_continue_plan(true, 'mystery', true) === 'redirect_stored');

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status)
     VALUES ('Continue Customer', 'continue@example.com', 'hash', 'customer', 'active')"
);
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'continue@example.com'")->fetchColumn();
db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, \'customer\', \'collection\', \'+211912345678\',
        \'25.00\', \'0.00\', \'25.00\', \'GHS\', \'paystack\', :payment_status, :order_status
     )'
)->execute([
    'user_id' => $customerId,
    'order_ref' => 'CONTPAID',
    'payment_status' => 'paid',
    'order_status' => 'awaiting_payment',
]);
$paidId = (int) db()->lastInsertId();
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, verified_by)
     VALUES (:order_id, \'paystack\', \'CONTPAID1\', \'25.00\', \'GHS\', \'paid\', \'gateway\')'
)->execute(['order_id' => $paidId]);
db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, \'CONTCLOSED\', \'customer\', \'collection\', \'+211912345678\',
        \'25.00\', \'0.00\', \'25.00\', \'GHS\', \'paystack\', \'pending\', \'cancelled\'
     )'
)->execute(['user_id' => $customerId]);
$closedId = (int) db()->lastInsertId();

if (!paystack_checkout_enabled()) {
    $GLOBALS['app_config']['paystack']['mode'] = 'test';
    $GLOBALS['app_config']['paystack']['public_key'] = 'pk_test_unit_only_not_real';
    $GLOBALS['app_config']['paystack']['secret_key'] = 'sk_test_unit_only_not_real';
    $GLOBALS['app_config']['paystack']['callback_url'] = 'http://localhost/panda-pharmacy/public/paystack/callback.php';
}
$actor = ['user_id' => $customerId, 'role' => 'customer'];
$paymentsBeforeAttempt = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();
$paidResult = paystack_begin_checkout($paidId, $actor);
$closedResult = paystack_begin_checkout($closedId, $actor);
check('a paid order is not sent to checkout again', ($paidResult['ok'] ?? true) === false && str_contains((string) ($paidResult['error'] ?? ''), 'already paid'));
check('a cancelled order is not sent to checkout', ($closedResult['ok'] ?? true) === false && str_contains((string) ($closedResult['error'] ?? ''), 'not waiting for payment'));
check('refused checkout added no payment', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn() === $paymentsBeforeAttempt);
check('refused checkout did not reserve stock', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_movements') . '')->fetchColumn() === $stockBefore);

$accessCode = str_repeat('ab', 32);
ob_start();
render_guest_access_card($accessCode);
$card = (string) ob_get_clean();
check('guest card shows the complete access code', str_contains($card, $accessCode) && strlen($accessCode) === 64);
check('guest card uses the confirmation wording', str_contains($card, 'Your order has been placed') && str_contains($card, 'Copy access code') && str_contains($card, 'Keep this code with your order number.'));
check('guest card has no oversized code field', !str_contains($card, 'form-control') && !str_contains($card, 'saved-code') && str_contains($card, 'access-card-code'));
check('guest card continues without a second confirmation', str_contains($card, 'name="action" value="hide_code"') && str_contains($card, '>Continue<'));
ob_start();
render_guest_access_card('short-code');
check('a shortened code is not rendered', ob_get_clean() === '');
guest_grant(1);
guest_remember_code(1, 'abc');
check('a shortened code is not saved', guest_saved_code(1) === '');
guest_remember_code(1, $accessCode);
check('the saved code is the original value', guest_saved_code(1) === $accessCode);

$callback = (string) file_get_contents(dirname(__DIR__) . '/public/paystack/callback.php');
check('the return page does not print the payment reference', !str_contains($callback, 'Reference <?=') && !str_contains($callback, '>Reference'));
$orderPage = (string) file_get_contents(dirname(__DIR__) . '/public/order.php');
$trackPage = (string) file_get_contents(dirname(__DIR__) . '/public/track.php');
check('customers can check payment from the order page', str_contains($orderPage, 'check_payment'));
check('guests can check payment from the order page', str_contains($trackPage, 'check_payment') && str_contains($trackPage, 'render_guest_access_card'));

cleanup_continue_fixtures();
guest_hide_code();

check('test orders were removed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn() === $ordersBefore);
check('test payments were removed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn() === $paymentsBefore);
check('stock rows were not added', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_movements') . '')->fetchColumn() === $stockBefore);
check('orders 0026 and 0027 were not changed', protected_rows($protectedSql) === $beforeProtected);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
