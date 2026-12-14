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

$guest = ['role' => 'guest', 'full_name' => 'Ama Mensah', 'email' => ''];
$base = [
    'fulfilment' => 'collection',
    'delivery_address' => '',
    'contact_phone' => '+233241234567',
    'note' => '',
    'payment_method' => 'paystack',
];
$quote = ['lines' => [['name' => 'Sample']], 'blocked' => false];

check('Ghana number keeps its country code', international_phone_normalize('+233241234567') === '+233241234567');
check('South Sudan number is accepted', international_phone_normalize('+211 912 345 678') === '+211912345678');
check('a local number is not rewritten as Ghana', international_phone_normalize('0241234567') === null);
check('letters are rejected', international_phone_normalize('02412abcde') === null);

$guestWithEmail = $guest;
$guestWithEmail['email'] = 'ama@example.com';
$noteCustomer = ['role' => 'customer', 'user_id' => 1, 'full_name' => 'Kojo', 'email' => 'kojo@example.com'];
$emptyNote = $base;
$emptyNote['note'] = '';
$spaceNote = $base;
$spaceNote['note'] = '   ';
$shortNote = $base;
$shortNote['note'] = 'Leave at reception';
$longNote = $base;
$longNote['note'] = str_repeat('Please keep this with the other allergy tablets. ', 8);
check(
    'an empty order note is accepted',
    !isset(validate_checkout($emptyNote, $quote, $noteCustomer)['note'])
        && checkout_input($emptyNote)['note'] === ''
);
check(
    'spaces alone are not required for an order note',
    !isset(validate_checkout($spaceNote, $quote, $noteCustomer)['note'])
        && checkout_input($spaceNote)['note'] === ''
);
check(
    'a short order note is kept',
    !isset(validate_checkout($shortNote, $quote, $noteCustomer)['note'])
        && checkout_input($shortNote)['note'] === 'Leave at reception'
);
check(
    'a longer order note is kept',
    !isset(validate_checkout($longNote, $quote, $noteCustomer)['note'])
        && checkout_input($longNote)['note'] === trim($longNote['note'])
);
check(
    'a clinic order note can be empty',
    !isset(validate_checkout($emptyNote, $quote, ['role' => 'clinic', 'user_id' => 2, 'full_name' => 'Ward', 'email' => 'ward@example.com'])['note'])
);
$validGuest = validate_checkout($base, $quote, $guestWithEmail);
check(
    'guest international number is accepted for collection with Mobile Money',
    paystack_checkout_enabled()
        ? $validGuest === []
        : !isset($validGuest['contact_phone'])
);
$collectionCash = $base;
$collectionCash['payment_method'] = 'cash_on_delivery';
$collectionCashError = validate_checkout($collectionCash, $quote, $guestWithEmail);
check(
    'collection does not accept cash on delivery',
    isset($collectionCashError['payment_method'])
        && checkout_input($collectionCash)['payment_method'] === 'cash_on_delivery'
);

$badPhone = $base;
$badPhone['contact_phone'] = '0111234567';
$badGuest = validate_checkout($badPhone, $quote, $guest);
check(
    'a number without a country code is kept and not rewritten',
    !isset($badGuest['contact_phone']) && contact_phone_for_order('0111234567') === '0111234567'
);

$paystackGuest = $base;
$paystackGuest['payment_method'] = 'paystack';
$missingEmail = validate_checkout($paystackGuest, $quote, $guest);
check('Paystack guest without email is refused', isset($missingEmail['guest_email']));

$withEmail = $guest;
$withEmail['email'] = 'ama@example.com';
$readyEmail = validate_checkout($paystackGuest, $quote, $withEmail);
check('Paystack guest with an email passes the email check', !isset($readyEmail['guest_email']));
check('fake test email is not accepted', guest_email_value('guest.order@orders.panda-pharmacy.test') === null);
check('Paystack does not invent an email', paystack_customer_email(['email' => '']) === '');
check('Paystack uses the supplied email', paystack_customer_email(['email' => 'Ama@Example.com']) === 'ama@example.com');
check(
    'Paystack source no longer builds a .test address',
    !str_contains((string) file_get_contents(dirname(__DIR__) . '/app/includes/paystack.php'), 'panda-pharmacy.test')
);

$registered = ['role' => 'customer', 'user_id' => 1, 'full_name' => 'Kojo', 'email' => 'kojo@example.com'];
$registeredOk = validate_checkout($base, $quote, $registered);
check('registered customer can use an international number', !isset($registeredOk['contact_phone']));
$registeredBad = $base;
$registeredBad['contact_phone'] = 'not-a-phone';
check('registered customer still rejects an invalid phone', isset(validate_checkout($registeredBad, $quote, $registered)['contact_phone']));

$previousFee = (string) setting('delivery_fee', '');
$previousCurrency = (string) setting('delivery_fee_currency', '');
save_setting('delivery_fee_currency', 'SSP');
$delivery = $base;
$delivery['fulfilment'] = 'delivery';
$delivery['delivery_address'] = '12 Independence Avenue, Accra';
$blockedDelivery = validate_checkout($delivery, $quote, $guest);
save_setting('delivery_fee', $previousFee);
save_setting('delivery_fee_currency', $previousCurrency);
check(
    'delivery without a GHS fee is refused',
    isset($blockedDelivery['form']) && str_contains((string) $blockedDelivery['form'], 'GH₵ delivery fee')
);

$categoryId = (int) db()->query('SELECT category_id FROM ' . panda_table('categories') . ' WHERE is_active = 1 ORDER BY category_id LIMIT 1')->fetchColumn();
$productName = 'Ghana checkout stock probe';
$insert = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, price_currency, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, 12.00, \'GHS\', 0, 0, 1)'
);
$insert->execute([
    'category_id' => $categoryId,
    'name' => $productName,
    'description' => 'Temporary zero-stock probe',
]);
$productId = (int) db()->lastInsertId();
$emptyAdd = cart_add($productId, 1);
db()->prepare('DELETE FROM ' . panda_table('products') . ' WHERE product_id = :product_id AND name = :name')->execute([
    'product_id' => $productId,
    'name' => $productName,
]);
check('insufficient stock cannot be added', ($emptyAdd['ok'] ?? true) === false);

$notice = '';
$reflect = new ReflectionFunction('customer_notify_payment');
$source = (string) file_get_contents($reflect->getFileName());
check(
    'verified Paystack notice is not described as a staff cash receipt',
    str_contains($source, 'Paystack verified the online GH₵ payment')
        && str_contains($source, "source === 'paystack'")
);

echo $failed === 0 ? "ALL PASS\n" : "DONE\t$failed failed checks\n";
exit($failed === 0 ? 0 : 1);
