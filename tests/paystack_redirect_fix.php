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

function table_fingerprint(string $sql): string
{
    $rows = db()->query($sql)->fetchAll();

    return json_encode($rows) ?: '';
}

$ordersBefore = table_fingerprint('SELECT order_id, payment_status, order_status FROM ' . panda_table('orders') . ' ORDER BY order_id');
$paymentsBefore = table_fingerprint('SELECT payment_id, order_id, status, provider_reference FROM ' . panda_table('payments') . ' ORDER BY payment_id');
$stockBefore = table_fingerprint('SELECT movement_id, order_id, product_id, change_qty FROM ' . panda_table('stock_movements') . ' ORDER BY movement_id');

$bootstrap = (string) file_get_contents(dirname(__DIR__) . '/app/includes/bootstrap.php');
check(
    'CSP allows this site and the Paystack checkout hosts',
    str_contains($bootstrap, "form-action 'self' https://checkout.paystack.com https://paystack.com")
);
check('CSP does not use a wildcard', !str_contains($bootstrap, 'form-action \'self\' *') && !str_contains($bootstrap, '*.paystack.com'));
check('other CSP directives stay limited to this site', str_contains($bootstrap, "default-src 'self'") && str_contains($bootstrap, "script-src 'self'") && str_contains($bootstrap, "frame-ancestors 'self'"));

$stored = 'https://checkout.paystack.com/testhostedcheckout1';
check('a pending checkout with a stored link is reused', paystack_continue_plan(true, 'pending', true) === 'redirect_stored');
check('an unverified stored link is reused', paystack_continue_plan(false, '', true) === 'redirect_stored');
check('a pending checkout is not replaced', paystack_continue_plan(true, 'pending', true) !== 'replace');
check('a successful checkout is not replaced', paystack_continue_plan(true, 'success', true) === 'confirm');
check('an abandoned checkout can be replaced', paystack_continue_plan(true, 'abandoned', true) === 'replace');
check('a failed checkout can be replaced', paystack_continue_plan(true, 'failed', true) === 'replace');

$pdo = db();
$pdo->beginTransaction();
$reuseId = 0;
$paidId = 0;
try {
    $pdo->prepare(
        'INSERT INTO ' . panda_table('users') . ' (full_name, email, phone, password_hash, role, status)
         VALUES (:full_name, :email, \'\', :password_hash, \'customer\', \'active\')'
    )->execute([
        'full_name' => 'Redirect Reuse',
        'email' => 'redirect-reuse@example.com',
        'password_hash' => password_hash('correct-horse', PASSWORD_DEFAULT),
    ]);
    $userId = (int) $pdo->lastInsertId();
    $insertOrder = $pdo->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :order_ref, \'customer\', \'collection\', \'\',
            15.00, 0.00, 15.00, \'GHS\', \'paystack\', :payment_status, \'awaiting_payment\'
         )'
    );
    $insertOrder->execute([
        'user_id' => $userId,
        'order_ref' => 'REDIR1',
        'payment_status' => 'pending',
    ]);
    $reuseId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, raw_response)
         VALUES (:order_id, \'paystack\', :reference, 15.00, \'GHS\', \'pending\', :raw_response)'
    )->execute([
        'order_id' => $reuseId,
        'reference' => 'PSKREDIRREUSE01',
        'raw_response' => 'Paystack checkout is open. The order is not paid. ' . $stored,
    ]);
    $insertOrder->execute([
        'user_id' => $userId,
        'order_ref' => 'REDIRPAID',
        'payment_status' => 'paid',
    ]);
    $paidId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, verified_by, raw_response)
         VALUES (:order_id, \'paystack\', \'PSKREDIRPAID01\', 15.00, \'GHS\', \'paid\', \'gateway\', :raw_response)'
    )->execute([
        'order_id' => $paidId,
        'raw_response' => 'Paystack checkout is open. The order is not paid. ' . $stored,
    ]);
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    check('redirect fixtures can be saved', false);
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
}

if ($reuseId > 0) {
    $actor = ['user_id' => (int) db()->query('SELECT user_id FROM ' . panda_table('users') . ' WHERE email = \'redirect-reuse@example.com\'')->fetchColumn(), 'role' => 'customer'];
    $first = paystack_begin_checkout($reuseId, $actor);
    $second = paystack_begin_checkout($reuseId, $actor);
    $attemptCount = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . ' WHERE order_id = ' . $reuseId)->fetchColumn();
    $stillPending = (string) db()->query('SELECT status FROM ' . panda_table('payments') . ' WHERE order_id = ' . $reuseId)->fetchColumn();
    $sameReference = (string) db()->query('SELECT provider_reference FROM ' . panda_table('payments') . ' WHERE order_id = ' . $reuseId)->fetchColumn();
    check('the first repeat opens the stored Paystack checkout', ($first['ok'] ?? false) === true && ($first['authorization_url'] ?? '') === $stored);
    check('the second repeat opens the same Paystack checkout', ($second['ok'] ?? false) === true && ($second['authorization_url'] ?? '') === $stored);
    check('repeated checkout does not create another payment', $attemptCount === 1 && $stillPending === 'pending' && $sameReference === 'PSKREDIRREUSE01');
    $paid = paystack_begin_checkout($paidId, $actor);
    $paidCount = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . ' WHERE order_id = ' . $paidId)->fetchColumn();
    check('a successful payment is not replaced', ($paid['ok'] ?? true) === false && $paidCount === 1);
}

db()->exec('DELETE FROM ' . panda_table('payments') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref IN (\'REDIR1\', \'REDIRPAID\'))');
db()->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_ref IN (\'REDIR1\', \'REDIRPAID\')');
db()->exec('DELETE FROM ' . panda_table('users') . ' WHERE email = \'redirect-reuse@example.com\'');

check('orders were not changed', table_fingerprint('SELECT order_id, payment_status, order_status FROM ' . panda_table('orders') . ' ORDER BY order_id') === $ordersBefore);
check('payments were not changed', table_fingerprint('SELECT payment_id, order_id, status, provider_reference FROM ' . panda_table('payments') . ' ORDER BY payment_id') === $paymentsBefore);
check('stock was not changed', table_fingerprint('SELECT movement_id, order_id, product_id, change_qty FROM ' . panda_table('stock_movements') . ' ORDER BY movement_id') === $stockBefore);

echo $failed === 0 ? "ALL PASS\n" : ($failed . " FAILED\n");
exit($failed === 0 ? 0 : 1);
