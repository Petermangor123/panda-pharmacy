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

$ordersBefore = table_fingerprint('SELECT order_id, contact_phone, payment_status, order_status FROM ' . panda_table('orders') . ' ORDER BY order_id');
$usersBefore = table_fingerprint('SELECT user_id, phone FROM ' . panda_table('users') . ' ORDER BY user_id');
$addressesBefore = table_fingerprint('SELECT address_id, phone FROM ' . panda_table('customer_addresses') . ' ORDER BY address_id');
$paymentsBefore = table_fingerprint('SELECT payment_id, order_id, status, amount FROM ' . panda_table('payments') . ' ORDER BY payment_id');
$stockBefore = table_fingerprint('SELECT product_id, stock_qty FROM ' . panda_table('products') . ' ORDER BY product_id');

check('a blank phone is stored as an empty string', contact_phone_for_order('') === '' && contact_phone_for_order('   ') === '');
check('a supplied international number is still accepted', contact_phone_for_order('+233 24 123 4567') === '+233241234567');
check('a supplied national number is kept without a country code', contact_phone_for_order('024 123 4567') === '0241234567');
check('letters are still rejected', contact_phone_for_order('not-a-phone') === null);

$quote = ['lines' => [['name' => 'Sample']], 'blocked' => false];
$guest = ['role' => 'guest', 'full_name' => 'Ama Mensah', 'email' => 'ama@example.com'];
$guestNoEmail = ['role' => 'guest', 'full_name' => 'Ama Mensah', 'email' => ''];
$customer = ['role' => 'customer', 'user_id' => 1, 'full_name' => 'Kojo', 'email' => 'kojo@example.com'];
$clinic = ['role' => 'clinic', 'user_id' => 2, 'full_name' => 'Ward', 'email' => 'ward@example.com'];

$collection = [
    'fulfilment' => 'collection',
    'delivery_address' => '',
    'contact_phone' => '',
    'note' => '',
    'payment_method' => 'paystack',
];
check('guest Mobile Money checkout accepts no phone', !isset(validate_checkout($collection, $quote, $guest)['contact_phone']));
check('guest Mobile Money still requires an email', isset(validate_checkout($collection, $quote, $guestNoEmail)['guest_email']));
check('registered collection checkout accepts no phone', !isset(validate_checkout($collection, $quote, $customer)['contact_phone']));
check('clinic collection checkout accepts no phone', !isset(validate_checkout($collection, $quote, $clinic)['contact_phone']));

$withPhone = $collection;
$withPhone['contact_phone'] = '+44 20 7946 0958';
check('guest checkout still accepts a phone', !isset(validate_checkout($withPhone, $quote, $guest)['contact_phone']));
check('registered checkout still accepts a phone', !isset(validate_checkout($withPhone, $quote, $customer)['contact_phone']));

$cashCollection = $collection;
$cashCollection['payment_method'] = 'cash_on_delivery';
check(
    'collection cash is refused for the payment rule, not the phone',
    isset(validate_checkout($cashCollection, $quote, $customer)['payment_method'])
        && !isset(validate_checkout($cashCollection, $quote, $customer)['contact_phone'])
);

$previousFee = (string) setting('delivery_fee', '');
$previousCurrency = (string) setting('delivery_fee_currency', '');
save_setting('delivery_fee', '15');
save_setting('delivery_fee_currency', 'GHS');
$delivery = [
    'fulfilment' => 'delivery',
    'delivery_address' => '12 Independence Avenue, Accra',
    'contact_phone' => '',
    'note' => '',
    'payment_method' => 'cash_on_delivery',
];
$deliveryErrors = validate_checkout($delivery, $quote, $guest);
$deliveryPaystack = $delivery;
$deliveryPaystack['payment_method'] = 'paystack';
$deliveryPaystackErrors = validate_checkout($deliveryPaystack, $quote, $customer);
save_setting('delivery_fee', $previousFee);
save_setting('delivery_fee_currency', $previousCurrency);
check('delivery checkout accepts no phone', !isset($deliveryErrors['contact_phone']) && !isset($deliveryErrors['form']));
check('cash on delivery accepts no phone', !isset($deliveryErrors['contact_phone']) && !isset($deliveryErrors['payment_method']));
check('registered delivery Mobile Money accepts no phone', !isset($deliveryPaystackErrors['contact_phone']));

$address = validate_address([
    'label' => 'Home',
    'recipient_name' => 'Ama Mensah',
    'phone' => '',
    'address_line' => '12 Independence Avenue, Accra',
]);
check('a saved delivery address accepts no phone', $address === []);
$addressWithPhone = validate_address([
    'label' => 'Home',
    'recipient_name' => 'Ama Mensah',
    'phone' => '+233241234567',
    'address_line' => '12 Independence Avenue, Accra',
]);
check('a saved delivery address still accepts a phone', $addressWithPhone === []);

$payload = paystack_checkout_payload([
    'order_id' => 1,
    'order_ref' => '0001',
    'email' => 'ama@example.com',
    'contact_phone' => '',
], 'optional-phone-ref', 1500);
check(
    'Mobile Money does not send the contact phone as the wallet number',
    !array_key_exists('phone', $payload)
        && $payload['email'] === 'ama@example.com'
        && $payload['currency'] === 'GHS'
        && $payload['channels'] === ['card', 'mobile_money']
);

$checkoutPage = (string) file_get_contents(dirname(__DIR__) . '/public/checkout.php');
check('checkout calls the optional phone label', str_contains($checkoutPage, 'phone_field_label()'));
check('checkout phone input is not required', !preg_match('/id="contact-phone"[^>]*\brequired\b/', $checkoutPage));
check('checkout does not repeat a phone hint', !str_contains($checkoutPage, 'phone_field_hint()'));

$pdo = db();
$pdo->beginTransaction();
try {
    $user = $pdo->prepare(
        'INSERT INTO ' . panda_table('users') . ' (full_name, email, phone, password_hash, role, status)
         VALUES (:full_name, :email, :phone, :password_hash, :role, :status)'
    );
    $user->execute([
        'full_name' => 'Optional Phone Probe',
        'email' => 'optional-phone-probe@example.com',
        'phone' => '',
        'password_hash' => password_hash('correct-horse', PASSWORD_DEFAULT),
        'role' => 'customer',
        'status' => 'active',
    ]);
    $userId = (int) $pdo->lastInsertId();
    $addressInsert = $pdo->prepare(
        'INSERT INTO ' . panda_table('customer_addresses') . ' (user_id, label, recipient_name, phone, address_line, is_default)
         VALUES (:user_id, :label, :recipient_name, :phone, :address_line, 1)'
    );
    $addressInsert->execute([
        'user_id' => $userId,
        'label' => 'Home',
        'recipient_name' => 'Optional Phone Probe',
        'phone' => '',
        'address_line' => '12 Independence Avenue, Accra',
    ]);
    $order = $pdo->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, guest_name, order_ref, order_type, fulfilment, delivery_address, contact_phone,
            subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, NULL, :order_ref, :order_type, :fulfilment, :delivery_address, :contact_phone,
            10.00, 0.00, 10.00, \'GHS\', :payment_method, \'unpaid\', \'awaiting_payment\'
         )'
    );
    $order->execute([
        'user_id' => $userId,
        'order_ref' => 'OPTPHONE1',
        'order_type' => 'customer',
        'fulfilment' => 'collection',
        'delivery_address' => null,
        'contact_phone' => '',
        'payment_method' => 'paystack',
    ]);
    $savedPhone = $pdo->query("SELECT contact_phone FROM " . panda_table('orders') . " WHERE order_ref = 'OPTPHONE1'")->fetchColumn();
    $savedAddressPhone = $pdo->query(
        'SELECT phone FROM ' . panda_table('customer_addresses') . ' WHERE user_id = ' . $userId
    )->fetchColumn();
    check('an order row accepts an empty phone', $savedPhone === '');
    check('an address row accepts an empty phone', $savedAddressPhone === '');
    $guestOrder = $pdo->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, guest_name, guest_email, order_ref, order_type, fulfilment, delivery_address, contact_phone,
            subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
         ) VALUES (
            NULL, :guest_name, :guest_email, :order_ref, \'customer\', \'delivery\', :delivery_address, :contact_phone,
            10.00, 15.00, 25.00, \'GHS\', \'cash_on_delivery\', \'unpaid\', \'awaiting_payment\'
         )'
    );
    $guestOrder->execute([
        'guest_name' => 'Guest Probe',
        'guest_email' => 'guest-probe@example.com',
        'order_ref' => 'OPTPHONE2',
        'delivery_address' => '12 Independence Avenue, Accra',
        'contact_phone' => '0241234567',
    ]);
    $guestPhone = $pdo->query("SELECT contact_phone FROM " . panda_table('orders') . " WHERE order_ref = 'OPTPHONE2'")->fetchColumn();
    check('a provided phone is still saved', $guestPhone === '0241234567');
} catch (Throwable $exception) {
    check('isolated phone rows can be saved', false);
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

check('orders were not changed', table_fingerprint('SELECT order_id, contact_phone, payment_status, order_status FROM ' . panda_table('orders') . ' ORDER BY order_id') === $ordersBefore);
check('customer phones were not changed', table_fingerprint('SELECT user_id, phone FROM ' . panda_table('users') . ' ORDER BY user_id') === $usersBefore);
check('saved addresses were not changed', table_fingerprint('SELECT address_id, phone FROM ' . panda_table('customer_addresses') . ' ORDER BY address_id') === $addressesBefore);
check('payments were not changed', table_fingerprint('SELECT payment_id, order_id, status, amount FROM ' . panda_table('payments') . ' ORDER BY payment_id') === $paymentsBefore);
check('stock was not changed', table_fingerprint('SELECT product_id, stock_qty FROM ' . panda_table('products') . ' ORDER BY product_id') === $stockBefore);

echo $failed === 0 ? "ALL PASS\n" : ($failed . " FAILED\n");
exit($failed === 0 ? 0 : 1);
