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

function snapshot(string $sql): array
{
    $rows = [];
    foreach (db()->query($sql) as $row) {
        $rows[(string) $row['id']] = $row;
    }

    return $rows;
}

$ordersBefore = snapshot('SELECT order_id AS id, subtotal, delivery_fee, total, currency, payment_status, order_status FROM ' . panda_table('orders') . '');
$paymentsBefore = snapshot('SELECT payment_id AS id, order_id, amount, currency, provider, status, provider_reference, verified_by FROM ' . panda_table('payments') . '');
$productsBefore = snapshot('SELECT product_id AS id, price, price_currency, archived_ssp_price, stock_qty, category_id FROM ' . panda_table('products') . '');

check('active currency is GHS', app_currency_code() === 'GHS');
check('display symbol is GH₵', format_money('12.5') === 'GH₵ 12.50');
check('historical formatter stays SSP', format_money('25000.00', 'SSP') === 'SSP 25,000.00');
check('pesewas conversion', paystack_amount_minor('19.99') === 1999);

$sspProducts = 0;
$priceChanged = false;
foreach ($productsBefore as $product) {
    if ((string) $product['price_currency'] !== 'GHS') {
        $sspProducts++;
        if ((string) $product['archived_ssp_price'] !== (string) $product['price']) {
            $priceChanged = true;
        }
    }
}
check('existing catalogue prices remain SSP until a GH₵ price is entered', $sspProducts > 0 && $priceChanged === false);

$sspOrders = 0;
foreach ($ordersBefore as $order) {
    if ((string) $order['currency'] === 'SSP') {
        $sspOrders++;
    }
}
check('existing orders are labelled SSP', $ordersBefore === [] || $sspOrders === count($ordersBefore));

$relabelled = false;
foreach ($paymentsBefore as $payment) {
    if ((string) $payment['currency'] !== 'SSP' || (string) $payment['provider'] === 'paystack') {
        $relabelled = true;
    }
}
check('existing payments stay SSP and are not marked Paystack', $relabelled === false);

$categoryId = (int) db()->query('SELECT category_id FROM ' . panda_table('categories') . ' WHERE is_active = 1 ORDER BY category_id LIMIT 1')->fetchColumn();
$insertProduct = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, price_currency, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, :price, :price_currency, 5, 0, 1)'
);
$insertProduct->execute([
    'category_id' => $categoryId,
    'name' => 'GHS currency test item',
    'description' => 'Temporary product for the cedi migration test.',
    'price' => '12.50',
    'price_currency' => 'GHS',
]);
$productId = (int) db()->lastInsertId();
$loaded = db()->prepare('SELECT price, price_currency, stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
$loaded->execute(['product_id' => $productId]);
$loadedRow = $loaded->fetch();
check('new product price displays in GHS', is_array($loadedRow) && format_product_price($loadedRow) === 'GH₵ 12.50');

$_SESSION['cart'] = [$productId => 2];
$quote = cart_quote(false);
check(
    'cart subtotal uses pesewa arithmetic',
    $quote['blocked'] === false && $quote['subtotal'] === '25.00' && format_money($quote['subtotal']) === 'GH₵ 25.00'
);
$totals = checkout_totals('collection', (int) $quote['subtotal_cents']);
check('collection total stays 25.00 GHS', ($totals['ok'] ?? false) === true && ($totals['total'] ?? '') === '25.00');

$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE role = 'customer' ORDER BY user_id LIMIT 1")->fetchColumn();
$staffId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE role = 'pharmacist' AND status = 'active' ORDER BY user_id LIMIT 1")->fetchColumn();
$orderInsert = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, \'customer\', \'collection\', \'0910000000\',
        :subtotal, \'0.00\', :order_total, \'GHS\', :payment_method, \'unpaid\', :order_status
     )'
);
$itemInsert = db()->prepare(
    'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
     VALUES (:order_id, :product_id, 1, :unit_price, :line_total)'
);

$orderInsert->execute([
    'user_id' => $customerId,
    'order_ref' => 'GHS-CASH',
    'subtotal' => '25.00',
    'order_total' => '25.00',
    'payment_method' => 'cash_on_collection',
    'order_status' => 'awaiting_payment',
]);
$cashOrder = (int) db()->lastInsertId();
$itemInsert->execute(['order_id' => $cashOrder, 'product_id' => $productId, 'unit_price' => '25.00', 'line_total' => '25.00']);
$shortCash = confirm_cash_receipt($cashOrder, $staffId, ['amount' => '24.00', 'reference' => 'RCPT-GHS-SHORT', 'note' => 'short']);
$cash = confirm_cash_receipt($cashOrder, $staffId, ['amount' => '25.00', 'reference' => 'RCPT-GHS-OK', 'note' => 'counted']);
$cashAgain = confirm_cash_receipt($cashOrder, $staffId, ['amount' => '25.00', 'reference' => 'RCPT-GHS-AGAIN', 'note' => 'again']);
$cashRow = db()->prepare('SELECT amount, currency, status, provider FROM ' . panda_table('payments') . ' WHERE order_id = :order_id');
$cashRow->execute(['order_id' => $cashOrder]);
$cashPayment = $cashRow->fetch();
check(
    'cash receipt records the GHS amount and rejects a mismatch or a second receipt',
    ($shortCash['ok'] ?? true) === false
        && ($cash['ok'] ?? false) === true
        && ($cashAgain['ok'] ?? true) === false
        && is_array($cashPayment)
        && (string) $cashPayment['amount'] === '25.00'
        && (string) $cashPayment['currency'] === 'GHS'
        && (string) $cashPayment['status'] === 'paid'
        && (string) $cashPayment['provider'] === 'cash'
);

$orderInsert->execute([
    'user_id' => $customerId,
    'order_ref' => 'GHS-RX',
    'subtotal' => '25.00',
    'order_total' => '25.00',
    'payment_method' => 'paystack',
    'order_status' => 'pending_prescription',
]);
$rxOrder = (int) db()->lastInsertId();
$blocked = payment_order_eligible(db(), [
    'order_id' => $rxOrder,
    'order_status' => 'pending_prescription',
]);
check('prescription approval still blocks payment', $blocked !== null);

$orderInsert->execute([
    'user_id' => $customerId,
    'order_ref' => 'GHS-PAY',
    'subtotal' => '25.00',
    'order_total' => '25.00',
    'payment_method' => 'paystack',
    'order_status' => 'awaiting_payment',
]);
$payOrder = (int) db()->lastInsertId();
$itemInsert->execute(['order_id' => $payOrder, 'product_id' => $productId, 'unit_price' => '25.00', 'line_total' => '25.00']);
$customerEmail = (string) db()->query('SELECT email FROM ' . panda_table('users') . ' WHERE user_id = ' . $customerId)->fetchColumn();
$reference = 'PSKGHS' . strtoupper(bin2hex(random_bytes(4)));
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status)
     VALUES (:order_id, \'paystack\', :reference, \'25.00\', \'GHS\', \'pending\')'
)->execute(['order_id' => $payOrder, 'reference' => $reference]);
$stockBefore = (int) db()->query('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId)->fetchColumn();
$wrongAmount = paystack_apply_event(['status' => 'success', 'currency' => 'GHS', 'amount' => 100, 'reference' => $reference, 'id' => 900001]);
$wrongCurrency = paystack_apply_event(['status' => 'success', 'currency' => 'USD', 'amount' => 2500, 'reference' => $reference, 'id' => 900002]);
$paidStatus = (string) db()->query('SELECT payment_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $payOrder)->fetchColumn();
check(
    'wrong Paystack amount or currency is rejected',
    ($wrongAmount['action'] ?? '') === 'reject_amount'
        && ($wrongCurrency['action'] ?? '') === 'reject_currency'
        && $paidStatus === 'unpaid'
);
$confirmed = paystack_apply_event(['status' => 'success', 'currency' => 'GHS', 'amount' => 2500, 'reference' => $reference, 'id' => 900003, 'channel' => 'card', 'customer' => ['email' => $customerEmail]]);
$duplicate = paystack_apply_event(['status' => 'success', 'currency' => 'GHS', 'amount' => 2500, 'reference' => $reference, 'id' => 900003, 'channel' => 'card']);
$paidCount = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . ' WHERE order_id = ' . $payOrder . " AND status = 'paid'")->fetchColumn();
$stored = db()->query('SELECT currency, amount, provider, verified_by, gateway_transaction_id FROM ' . panda_table('payments') . ' WHERE order_id = ' . $payOrder)->fetch();
$stockAfter = (int) db()->query('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId)->fetchColumn();
$orderStatus = (string) db()->query('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $payOrder)->fetchColumn();
check(
    'verified Paystack success is recorded once and does not fulfil stock',
    ($confirmed['applied'] ?? false) === true
        && ($confirmed['action'] ?? '') === 'confirm'
        && ($duplicate['action'] ?? '') === 'already_processed'
        && ($duplicate['applied'] ?? true) === false
        && $paidCount === 1
        && is_array($stored)
        && (string) $stored['currency'] === 'GHS'
        && (string) $stored['amount'] === '25.00'
        && (string) $stored['provider'] === 'paystack'
        && (string) $stored['verified_by'] === 'gateway'
        && $stockAfter === $stockBefore
        && $orderStatus === 'awaiting_payment'
        && order_status_label($orderStatus, ['order_status' => $orderStatus, 'payment_status' => 'paid']) === 'Paid, awaiting fulfilment'
        && order_status_label($orderStatus, ['order_status' => $orderStatus, 'payment_status' => 'unpaid']) === 'Awaiting payment'
);

$reversed = paystack_apply_event([
    'status' => 'reversed',
    'currency' => 'GHS',
    'amount' => 2500,
    'reference' => $reference,
    'id' => 900004,
]);
$stillPaid = (string) db()->query(
    'SELECT status FROM ' . panda_table('payments') . ' WHERE order_id = ' . $payOrder . " AND provider_reference = " . db()->quote($reference)
)->fetchColumn();
$orderStillPaid = (string) db()->query('SELECT payment_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $payOrder)->fetchColumn();
$commissionCount = 0;
if (platform_commissions_ready(db())) {
    $commissionCount = (int) db()->query(
        'SELECT COUNT(*) FROM ' . panda_table('platform_commissions') . ' WHERE order_id = ' . $payOrder
    )->fetchColumn();
}
check(
    'a reversed Paystack event leaves the verified payment paid',
    ($reversed['action'] ?? '') === 'already_processed'
        && $stillPaid === 'paid'
        && $orderStillPaid === 'paid'
);
check('verified payment does not write the commission ledger', $commissionCount === 0);
check('five percent of the medicine subtotal is unchanged', commission_amount_minor(2500, 500) === 125);

$orderInsert->execute([
    'user_id' => $customerId,
    'order_ref' => 'GHS-DEL',
    'subtotal' => '25.00',
    'order_total' => '30.00',
    'payment_method' => 'paystack',
    'order_status' => 'awaiting_payment',
]);
$deliveryOrder = (int) db()->lastInsertId();
db()->prepare(
    'UPDATE ' . panda_table('orders') . ' SET delivery_fee = :delivery_fee, fulfilment = :fulfilment WHERE order_id = :order_id'
)->execute(['delivery_fee' => '5.00', 'fulfilment' => 'delivery', 'order_id' => $deliveryOrder]);
$itemInsert->execute(['order_id' => $deliveryOrder, 'product_id' => $productId, 'unit_price' => '25.00', 'line_total' => '25.00']);
$deliveryReference = 'PSKDEL' . strtoupper(bin2hex(random_bytes(4)));
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status)
     VALUES (:order_id, \'paystack\', :reference, \'30.00\', \'GHS\', \'pending\')'
)->execute(['order_id' => $deliveryOrder, 'reference' => $deliveryReference]);
$deliveryShort = paystack_apply_event(['status' => 'success', 'currency' => 'GHS', 'amount' => 2500, 'reference' => $deliveryReference, 'id' => 900011]);
$deliveryPaid = paystack_apply_event(['status' => 'success', 'currency' => 'GHS', 'amount' => 3000, 'reference' => $deliveryReference, 'id' => 900012, 'channel' => 'mobile_money', 'customer' => ['email' => $customerEmail]]);
$deliveryStatus = (string) db()->query('SELECT payment_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $deliveryOrder)->fetchColumn();
$deliveryAmount = (string) db()->query(
    'SELECT amount FROM ' . panda_table('payments') . ' WHERE order_id = ' . $deliveryOrder
)->fetchColumn();
check(
    'a delivery order is paid only for the total that includes the delivery charge',
    ($deliveryShort['action'] ?? '') === 'reject_amount'
        && ($deliveryPaid['applied'] ?? false) === true
        && $deliveryStatus === 'paid'
        && $deliveryAmount === '30.00'
);

$guestInsert = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, guest_name, guest_email, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        NULL, :guest_name, :guest_email, :order_ref, \'customer\', \'collection\', \'0910000000\',
        \'25.00\', \'0.00\', \'25.00\', \'GHS\', \'paystack\', \'unpaid\', \'awaiting_payment\'
     )'
);
$guestInsert->execute([
    'guest_name' => 'Guest Buyer',
    'guest_email' => 'guest.pay@example.com',
    'order_ref' => 'GHS-GUEST',
]);
$guestOrder = (int) db()->lastInsertId();
$itemInsert->execute(['order_id' => $guestOrder, 'product_id' => $productId, 'unit_price' => '25.00', 'line_total' => '25.00']);
$guestReference = 'PSKGUEST' . strtoupper(bin2hex(random_bytes(3)));
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status)
     VALUES (:order_id, \'paystack\', :reference, \'25.00\', \'GHS\', \'pending\')'
)->execute(['order_id' => $guestOrder, 'reference' => $guestReference]);
$guestPaid = paystack_apply_event([
    'status' => 'success',
    'currency' => 'GHS',
    'amount' => 2500,
    'reference' => $guestReference,
    'id' => 900021,
    'metadata' => ['order_id' => (string) $guestOrder],
    'customer' => ['email' => 'guest.pay@example.com'],
]);
$guestRow = db()->query(
    'SELECT o.user_id, o.payment_status, o.order_status, p.status AS payment_row
     FROM ' . panda_table('orders') . ' o
     INNER JOIN ' . panda_table('payments') . ' p ON p.order_id = o.order_id
     WHERE o.order_id = ' . $guestOrder
)->fetch();
check(
    'a guest Paystack verification is recorded without an account',
    ($guestPaid['applied'] ?? false) === true
        && is_array($guestRow)
        && $guestRow['user_id'] === null
        && (string) $guestRow['payment_status'] === 'paid'
        && (string) $guestRow['payment_row'] === 'paid'
        && (string) $guestRow['order_status'] === 'awaiting_payment'
);

$returnOnly = verify_gateway_payment($payOrder, ['amount' => '25.00', 'currency' => 'GHS']);
check('bare verifier still does not write another payment', ($returnOnly['ok'] ?? true) === false && $paidCount === 1);

$ghsSales = report_paid_sales(null, null, 'GHS');
$sspSales = report_paid_sales(null, null, 'SSP');
$ghsMinor = paystack_amount_minor($ghsSales);
$sspMinor = paystack_amount_minor($sspSales);
check('reports keep GHS and SSP totals apart', $ghsMinor !== null && $sspMinor !== null && $ghsSales !== $sspSales);

$fixtureOrders = $cashOrder . ',' . $rxOrder . ',' . $payOrder . ',' . $deliveryOrder . ',' . $guestOrder;
db()->exec('DELETE FROM ' . panda_table('customer_notifications') . ' WHERE order_id IN (' . $fixtureOrders . ')');
db()->exec('DELETE FROM ' . panda_table('admin_notifications') . ' WHERE order_id IN (' . $fixtureOrders . ')');
db()->exec('DELETE FROM ' . panda_table('payment_events') . ' WHERE order_id IN (' . $fixtureOrders . ')');
db()->exec('DELETE FROM ' . panda_table('payments') . ' WHERE order_id IN (' . $fixtureOrders . ')');
db()->exec('DELETE FROM ' . panda_table('order_items') . ' WHERE order_id IN (' . $fixtureOrders . ')');
db()->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_id IN (' . $fixtureOrders . ')');
db()->exec('DELETE FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId);
unset($_SESSION['cart']);

$ordersAfter = snapshot('SELECT order_id AS id, subtotal, delivery_fee, total, currency, payment_status, order_status FROM ' . panda_table('orders') . '');
$paymentsAfter = snapshot('SELECT payment_id AS id, order_id, amount, currency, provider, status, provider_reference, verified_by FROM ' . panda_table('payments') . '');
$productsAfter = snapshot('SELECT product_id AS id, price, price_currency, archived_ssp_price, stock_qty, category_id FROM ' . panda_table('products') . '');
check('historical orders are unchanged', $ordersBefore === $ordersAfter);
check('historical payments are unchanged', $paymentsBefore === $paymentsAfter);
check('catalogue prices, currency labels, and stock are unchanged', $productsBefore === $productsAfter);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
