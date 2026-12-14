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

$ordersBefore = table_fingerprint('SELECT order_id, contact_phone FROM ' . panda_table('orders') . ' ORDER BY order_id');
$usersBefore = table_fingerprint('SELECT user_id, phone FROM ' . panda_table('users') . ' ORDER BY user_id');
$addressesBefore = table_fingerprint('SELECT address_id, phone FROM ' . panda_table('customer_addresses') . ' ORDER BY address_id');

$countries = [
    '+211912345678' => '+211912345678',
    '+211 912 345 678' => '+211912345678',
    '+233241234567' => '+233241234567',
    '+233 24 123 4567' => '+233241234567',
    '+254712345678' => '+254712345678',
    '+256 712 345 678' => '+256712345678',
    '+251911234567' => '+251911234567',
    '+1 (202) 555-0147' => '+12025550147',
    '+44 20 7946 0958' => '+442079460958',
    '+234 803 123 4567' => '+2348031234567',
    '+91 98765 43210' => '+919876543210',
    '+33 1 42 68 53 00' => '+33142685300',
    '+86 10 1234 5678' => '+861012345678',
    '+55 11 91234-5678' => '+5511912345678',
    '+971 50 123 4567' => '+971501234567',
    '+61 2 9374 4000' => '+61293744000',
    '+49 30 123456' => '+4930123456',
    '00254712345678' => '+254712345678',
];
foreach ($countries as $entered => $stored) {
    check('any country code is kept for ' . $entered, international_phone_normalize($entered) === $stored);
}
check('a local number is not converted to Ghana', international_phone_normalize('0241234567') === null);
check('a local number is not given a country code', international_phone_normalize('0912345678') === null);
check('letters are rejected', international_phone_normalize('+211912abc678') === null);
check('a short number is rejected', international_phone_normalize('+211912') === null);
check('an empty number is rejected', international_phone_normalize('') === null && international_phone_normalize('   ') === null);
check('normalization does not return an integer', is_string(international_phone_normalize('+211912345678')));
check(
    'the same number keeps its existing stored text',
    international_phone_for_storage('+211 912 345 678', '+211 912 345 678') === '+211 912 345 678'
);
check(
    'a different country is stored as the new number',
    international_phone_for_storage('+233241234567', '+211 912 345 678') === '+233241234567'
);

$quote = ['lines' => [['name' => 'Sample']], 'blocked' => false];
$guest = ['role' => 'guest', 'full_name' => 'Ama Mensah', 'email' => 'ama@example.com'];
$customer = ['role' => 'customer', 'user_id' => 1, 'full_name' => 'Kojo', 'email' => 'kojo@example.com'];
$clinic = ['role' => 'clinic', 'user_id' => 2, 'full_name' => 'Ward', 'email' => 'ward@example.com'];
$checkout = [
    'fulfilment' => 'collection',
    'delivery_address' => '',
    'contact_phone' => '+211 912 345 678',
    'note' => '',
    'payment_method' => 'paystack',
];

foreach (['+211912345678', '+233 24 123 4567', '+254712345678', '+1 (202) 555-0147', '+44 20 7946 0958', '+2348031234567'] as $number) {
    $input = $checkout;
    $input['contact_phone'] = $number;
    $guestErrors = validate_checkout($input, $quote, $guest);
    $customerErrors = validate_checkout($input, $quote, $customer);
    $clinicErrors = validate_checkout($input, $quote, $clinic);
    check(
        'checkout accepts ' . $number,
        !isset($guestErrors['contact_phone'], $customerErrors['contact_phone'], $clinicErrors['contact_phone'])
            && checkout_input($input)['contact_phone'] === international_phone_normalize($number)
    );
}

$empty = $checkout;
$empty['contact_phone'] = '';
$invalid = $checkout;
$invalid['contact_phone'] = 'not-a-phone';
check('guest checkout accepts an empty phone', !isset(validate_checkout($empty, $quote, $guest)['contact_phone']));
check('registered checkout accepts an empty phone', !isset(validate_checkout($empty, $quote, $customer)['contact_phone']));
check('clinic checkout rejects an invalid phone', isset(validate_checkout($invalid, $quote, $clinic)['contact_phone']));
check('checkout does not rewrite a local number', checkout_input(['contact_phone' => '0241234567', 'fulfilment' => 'collection', 'payment_method' => 'paystack'])['contact_phone'] === '0241234567');

$account = [
    'full_name' => 'Ama Mensah',
    'email' => 'ama@example.com',
    'phone' => '+254 712 345 678',
    'password' => 'correct-horse',
    'password_confirm' => 'correct-horse',
];
[$accountErrors, $accountClean] = validate_account_input($account, false);
check('registration accepts a Kenya number', $accountErrors === [] && $accountClean['phone'] === '+254712345678');
$account['phone'] = '';
[$emptyAccount] = validate_account_input($account, true);
check('clinic registration accepts an empty phone', !isset($emptyAccount['phone']));
$account['phone'] = '+256712345678';
$account['contact_person'] = 'Ama Mensah';
$account['facility_name'] = 'Juba Clinic';
$account['facility_type'] = 'Clinic';
$account['registration_no'] = 'REG-100';
$account['address'] = 'Munuki road, Juba';
[$clinicAccountErrors, $clinicClean] = validate_account_input($account, true);
check('clinic registration accepts a Uganda number', !isset($clinicAccountErrors['phone']) && $clinicClean['phone'] === '+256712345678');

$address = validate_address([
    'label' => 'Home',
    'recipient_name' => 'Ama Mensah',
    'phone' => '+251 911 234 567',
    'address_line' => 'Munuki, Juba',
]);
check('delivery address accepts an Ethiopia number', $address === []);
$addressInvalid = validate_address([
    'label' => 'Home',
    'recipient_name' => 'Ama Mensah',
    'phone' => '0912345678',
    'address_line' => 'Munuki, Juba',
]);
check('delivery address accepts a number without a country code', !isset($addressInvalid['phone']));

$checkoutPage = (string) file_get_contents(dirname(__DIR__) . '/public/checkout.php');
$registerPage = (string) file_get_contents(dirname(__DIR__) . '/public/register.php');
$phoneScript = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/phone.js');
$phoneMessage = 'Enter a phone number, or leave this blank.';
check('checkout label is Phone number (optional)', str_contains($checkoutPage, 'phone_field_label()') && phone_field_label() === 'Phone number (optional)');
check('checkout does not require a phone', !preg_match('/id="contact-phone"[^>]*\\brequired\\b/', $checkoutPage));
check('an invalid phone uses one short message', phone_field_message() === $phoneMessage);
check('the phone message does not name a country', !str_contains($phoneMessage, '+211') && !str_contains($phoneMessage, '+233') && !str_contains($phoneMessage, '+254') && phone_field_placeholder() === '');
check('registration label is Phone number (optional)', str_contains($registerPage, 'phone_field_label()'));
check('browser validation allows a blank phone and a national number', str_contains($phoneScript, "trimmed === ''") && str_contains($phoneScript, '/^[0-9]{6,15}$/') && str_contains($phoneScript, $phoneMessage));
check('country prefix rules are gone', !function_exists('ghana_phone_normalize') && !function_exists('south_sudan_phone'));
$validator = (string) file_get_contents(dirname(__DIR__) . '/app/includes/functions.php');
$validatorStart = strpos($validator, 'function international_phone_normalize');
$validatorBody = substr($validator, (int) $validatorStart, 700);
check('the phone check has no country whitelist', !str_contains($validatorBody, '233') && !str_contains($validatorBody, '211') && !str_contains($validatorBody, '254'));

check('order phone numbers were not changed', table_fingerprint('SELECT order_id, contact_phone FROM ' . panda_table('orders') . ' ORDER BY order_id') === $ordersBefore);
check('customer phone records were not changed', table_fingerprint('SELECT user_id, phone FROM ' . panda_table('users') . ' ORDER BY user_id') === $usersBefore);
check('saved address phones were not changed', table_fingerprint('SELECT address_id, phone FROM ' . panda_table('customer_addresses') . ' ORDER BY address_id') === $addressesBefore);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
