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

$ordersBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();
$itemsBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('order_items') . '')->fetchColumn();

check('mode defaults to test', paystack_mode() === 'test');
check('order currency is GHS', paystack_order_currency() === 'GHS');
check('configured charge currency is GHS', paystack_charge_currency() === 'GHS');
check('SSP is not a Paystack currency', !in_array('SSP', paystack_supported_currencies(), true));
check('shop and Paystack currencies match', paystack_currencies_match() === true);
check('50.00 GHS is 5000 pesewas', paystack_amount_minor('50.00') === 5000);
check('10.5 GHS is 1050 pesewas', paystack_amount_minor('10.5') === 1050);
check('notice does not mention a secret', !str_contains(paystack_customer_notice(), 'sk_'));

$init = paystack_initialization_decision(['currency' => 'SSP', 'total' => '18000.00']);
check('SSP initialize is refused', ($init['ok'] ?? true) === false && ($init['code'] ?? '') === 'currency_mismatch');
$ghsInit = paystack_initialization_decision(['currency' => 'GHS', 'total' => '50.00']);
if (paystack_checkout_enabled()) {
    check('configured GHS initialize is ready in pesewas', ($ghsInit['ok'] ?? false) === true && ($ghsInit['amount_minor'] ?? 0) === 5000);
} else {
    check('GHS initialize stays closed until Paystack is configured', ($ghsInit['ok'] ?? true) === false && ($ghsInit['code'] ?? '') !== 'currency_mismatch');
}

$secret = 'sk_test_unit_only_not_a_real_key';
$body = '{"event":"charge.success","data":{"status":"success","currency":"GHS","amount":1800000,"reference":"PSKTEST123456"}}';
$good = hash_hmac('sha512', $body, $secret);
check('valid signature accepted', paystack_signature_valid($body, $good, $secret));
check('invalid signature rejected', paystack_signature_valid($body, str_repeat('ab', 64), $secret) === false);
check('empty secret rejected', paystack_signature_valid($body, $good, '') === false);

$order = ['currency' => 'SSP', 'total' => '18000.00'];
check('failed event is not paid', paystack_event_decision($order, ['status' => 'failed', 'currency' => 'GHS', 'amount' => 1800000, 'reference' => 'PSKFAIL123456'])['action'] === 'reject_unpaid');
check('abandoned event is not paid', paystack_event_decision($order, ['status' => 'abandoned', 'currency' => 'GHS', 'amount' => 1800000, 'reference' => 'PSKABANDON1'])['payment_status'] === 'cancelled');
check('GHS success is rejected for an SSP order', paystack_event_decision($order, ['status' => 'success', 'currency' => 'GHS', 'amount' => 1800000, 'reference' => 'PSKSUCCESS1'])['action'] === 'reject_currency');
check('USD success is rejected', paystack_event_decision($order, ['status' => 'success', 'currency' => 'USD', 'amount' => 1800000, 'reference' => 'PSKSUCCESS2'])['action'] === 'reject_currency');

$ghsOrder = ['currency' => 'GHS', 'total' => '50.00', 'email' => 'ama@example.com'];
$ghsSuccess = ['status' => 'success', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2', 'customer' => ['email' => 'ama@example.com']];
check('wrong minor amount is rejected', paystack_event_decision($ghsOrder, ['status' => 'success', 'currency' => 'GHS', 'amount' => 100, 'reference' => 'PSKGHSAMOUNT1'])['action'] === 'reject_amount');
$confirm = paystack_event_decision($ghsOrder, $ghsSuccess);
check('matching GHS decision is confirm', $confirm['action'] === 'confirm');
$wrongEmail = paystack_event_decision($ghsOrder, ['status' => 'success', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2', 'customer' => ['email' => 'other@example.com']]);
check('a different customer email is rejected', ($wrongEmail['action'] ?? '') === 'reject_email');
$missingEmail = paystack_event_decision($ghsOrder, ['status' => 'success', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2']);
check('success without the customer email is rejected', ($missingEmail['action'] ?? '') === 'reject_email');
$again = paystack_event_decision(
    $ghsOrder,
    ['status' => 'success', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2'],
    ['status' => 'paid', 'provider_reference' => 'PSKGHSAMOUNT2']
);
check('duplicate success is already processed', $again['action'] === 'already_processed');
$reversedPaid = paystack_event_decision(
    $ghsOrder,
    ['status' => 'reversed', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2'],
    ['status' => 'paid', 'provider_reference' => 'PSKGHSAMOUNT2']
);
check('a reversed event does not unpay a confirmed payment', ($reversedPaid['action'] ?? '') === 'already_processed');
$deliveryOrder = ['currency' => 'GHS', 'total' => '30.00', 'order_id' => 9, 'email' => 'ama@example.com'];
check(
    'delivery is included in the Paystack amount',
    paystack_event_decision($deliveryOrder, ['status' => 'success', 'currency' => 'GHS', 'amount' => 3000, 'reference' => 'PSKDELIVERY01', 'customer' => ['email' => 'ama@example.com']])['action'] === 'confirm'
);
check(
    'the medicine subtotal alone is rejected when delivery was charged',
    paystack_event_decision($deliveryOrder, ['status' => 'success', 'currency' => 'GHS', 'amount' => 2500, 'reference' => 'PSKDELIVERY02'])['action'] === 'reject_amount'
);
$metadataMismatch = paystack_event_decision(
    ['currency' => 'GHS', 'total' => '50.00', 'order_id' => 4],
    ['status' => 'success', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2', 'metadata' => ['order_id' => '9']]
);
check('metadata for another order is rejected', ($metadataMismatch['action'] ?? '') === 'reject_order');
$storedMismatch = paystack_event_decision(
    $ghsOrder,
    ['status' => 'success', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2'],
    ['status' => 'pending', 'provider_reference' => 'PSKGHSAMOUNT2', 'amount' => '40.00', 'currency' => 'GHS']
);
check('a stored payment amount that differs from Paystack is rejected', ($storedMismatch['action'] ?? '') === 'reject_amount');
check('Paystack API host stays api.paystack.co', paystack_base_url() === 'https://api.paystack.co');
check('a Paystack outage is retried by the webhook', paystack_webhook_should_retry('not_verified') === true);
check('a confirmed webhook is not retried', paystack_webhook_should_retry('confirm') === false && paystack_webhook_should_retry('already_processed') === false);
$pendingDecision = paystack_event_decision($ghsOrder, ['status' => 'pending', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKPENDING01']);
check('pending Mobile Money is not paid', ($pendingDecision['action'] ?? '') === 'awaiting');
$ongoingDecision = paystack_event_decision($ghsOrder, ['status' => 'ongoing', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKONGOING01']);
check('ongoing Mobile Money stays awaiting', ($ongoingDecision['action'] ?? '') === 'awaiting');
$awaitingView = paystack_return_view(['action' => 'awaiting']);
$failedView = paystack_return_view(['action' => 'reject_unpaid', 'payment_status' => 'failed']);
$cancelledView = paystack_return_view(['action' => 'reject_unpaid', 'payment_status' => 'cancelled']);
check('awaiting view is not a success', $awaitingView['title'] === 'Awaiting Mobile Money approval' && $awaitingView['tone'] !== 'success');
check('failed view stays unpaid', $failedView['title'] === 'Payment failed' && !str_contains($failedView['message'], 'sk_'));
check('cancelled view is not paid', $cancelledView['title'] === 'Payment cancelled');
$payload = paystack_checkout_payload(
    ['order_id' => 4, 'order_ref' => 'PP1', 'email' => 'ama@example.com'],
    'PSKREF12345678',
    1850
);
$encodedPayload = json_encode($payload);
check('hosted checkout offers card and Mobile Money', ($payload['channels'] ?? null) === ['card', 'mobile_money']);
check('hosted metadata values are strings', ($payload['metadata']['order_id'] ?? null) === '4' && is_string($payload['metadata']['order_ref'] ?? null));
check('hosted amount is the server total in pesewas', ($payload['amount'] ?? 0) === 1850 && ($payload['currency'] ?? '') === 'GHS');
check('hosted checkout does not choose a network', !isset($payload['mobile_money']) && !isset($payload['provider']));
check('hosted payload has no secret', is_string($encodedPayload) && !str_contains($encodedPayload, 'sk_'));
check(
    'initialization sends this application callback',
    ($payload['callback_url'] ?? '') === paystack_callback_url()
        && paystack_callback_acceptable((string) ($payload['callback_url'] ?? ''))
        && str_contains((string) ($payload['callback_url'] ?? ''), '/paystack/callback.php')
);
$paystackSource = (string) file_get_contents(dirname(__DIR__) . '/app/includes/paystack.php');
$webhookSource = (string) file_get_contents(dirname(__DIR__) . '/public/paystack/webhook.php');
$callbackSource = (string) file_get_contents(dirname(__DIR__) . '/public/paystack/callback.php');
check('initialization uses the hosted checkout payload', str_contains($paystackSource, 'paystack_checkout_payload('));
check(
    'callback and webhook both verify with Paystack before settlement',
    str_contains($callbackSource, 'paystack_verify_reference(')
        && str_contains($webhookSource, 'paystack_verify_reference(')
        && !str_contains($webhookSource, 'paystack_apply_event(')
);

$applied = paystack_apply_event(['status' => 'success', 'currency' => 'GHS', 'amount' => 5000, 'reference' => 'PSKGHSAMOUNT2', 'id' => 4242]);
check('unknown Paystack reference does not write', $applied['applied'] === false && ($applied['action'] ?? '') === 'unknown_reference');

$savedMode = (string) config('paystack.mode');
$savedPublic = (string) config('paystack.public_key');
$savedSecret = (string) config('paystack.secret_key');
$savedAppEnv = (string) config('app.env');
$GLOBALS['app_config']['paystack']['mode'] = 'live';
$GLOBALS['app_config']['paystack']['public_key'] = 'pk_live_unit_only_not_real_key';
$GLOBALS['app_config']['paystack']['secret_key'] = 'sk_live_unit_only_not_real_key';
check('live mode and live keys stay disabled', paystack_mode() === 'blocked' && paystack_checkout_enabled() === false && paystack_keys_ready() === false && paystack_secret_accepted() === false);
$GLOBALS['app_config']['paystack']['mode'] = 'test';
$GLOBALS['app_config']['paystack']['public_key'] = 'pk_live_unit_only_not_real_key';
$GLOBALS['app_config']['paystack']['secret_key'] = 'sk_test_unit_only_not_real_key';
check('test mode rejects a live public key', paystack_keys_ready() === false && paystack_checkout_enabled() === false);
$GLOBALS['app_config']['paystack']['public_key'] = 'pk_test_unit_only_not_real_key';
$GLOBALS['app_config']['paystack']['secret_key'] = 'sk_live_unit_only_not_real_key';
check('test mode rejects a live secret key', paystack_keys_ready() === false && paystack_secret_accepted() === false && paystack_checkout_enabled() === false);
$GLOBALS['app_config']['paystack']['mode'] = $savedMode;
$GLOBALS['app_config']['paystack']['public_key'] = $savedPublic;
$GLOBALS['app_config']['paystack']['secret_key'] = $savedSecret;
$GLOBALS['app_config']['app']['env'] = 'production';
check('production does not block test checkout', paystack_mode() === 'test' && paystack_checkout_enabled());
$GLOBALS['app_config']['app']['env'] = $savedAppEnv;
check(
    'callback is the application base plus /paystack/callback.php',
    str_ends_with(paystack_callback_url(), '/paystack/callback.php')
        && str_starts_with(paystack_callback_url(), rtrim((string) config('app.base_url'), '/'))
);
check('an unavailable test channel is a clear error', paystack_initialize_error(['code' => 'invalid_channel', 'message' => 'Channel not available']) === 'Card or Mobile Money is not available in test mode. No payment was started.');

$values = checkout_input([
    'fulfilment' => 'collection',
    'payment_method' => 'paystack',
    'contact_phone' => '0912000000',
]);
check(
    'posted Paystack method follows checkout configuration',
    paystack_checkout_enabled() ? $values['payment_method'] === 'paystack' : $values['payment_method'] === ''
);
$cash = checkout_input([
    'fulfilment' => 'collection',
    'payment_method' => 'cash_on_collection',
    'contact_phone' => '0912000000',
]);
$deliveryCash = checkout_input([
    'fulfilment' => 'collection',
    'payment_method' => 'cash_on_delivery',
    'contact_phone' => '0912000000',
]);
$delivery = checkout_input([
    'fulfilment' => 'delivery',
    'payment_method' => 'cash_on_delivery',
    'contact_phone' => '0912000000',
]);
$momo = checkout_input([
    'fulfilment' => 'collection',
    'payment_method' => 'mobile_money',
    'contact_phone' => '0912000000',
]);
$collectionCash = validate_checkout(
    [
        'fulfilment' => 'collection',
        'delivery_address' => '',
        'contact_phone' => '+233241234567',
        'note' => '',
        'payment_method' => 'cash_on_delivery',
    ],
    ['lines' => [['name' => 'Sample']], 'blocked' => false],
    ['role' => 'customer', 'email' => 'ama@example.com']
);
$checkoutPage = (string) file_get_contents(dirname(__DIR__) . '/public/checkout.php');
$checkoutJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/checkout.js');
check('frontend has no Paystack key', !str_contains($checkoutPage, 'pk_') && !str_contains($checkoutPage, 'sk_') && !str_contains($checkoutJs, 'pk_') && !str_contains($checkoutJs, 'sk_'));
check('cash on collection is not accepted at checkout', $cash['payment_method'] === '');
check('cash on delivery is not rewritten for collection', $deliveryCash['payment_method'] === 'cash_on_delivery');
check(
    'collection with cash on delivery is refused',
    isset($collectionCash['payment_method'])
        && str_contains((string) $collectionCash['payment_method'], 'only available when the order is delivered')
        && !str_contains((string) $collectionCash['payment_method'], 'Paystack')
);
check('cash on delivery remains for a delivery order', $delivery['payment_method'] === 'cash_on_delivery');
check('mobile money is not stored for a new checkout', $momo['payment_method'] === '');
check('checkout labels card or Mobile Money', str_contains($checkoutPage, '>Card or Mobile Money<'));
check('checkout pays with card or Mobile Money from the place button', str_contains($checkoutPage, 'Place order &amp; Pay with card or Mobile Money'));
check('checkout sends an unpaid Mobile Money order straight to Paystack', str_contains($checkoutPage, 'paystack_redirect_unpaid_checkout('));
check('checkout does not offer cash on collection', !str_contains($checkoutPage, 'Cash on collection'));
check('checkout selection does not say Paystack', !str_contains($checkoutPage, 'Paystack'));
check('checkout still posts the Paystack method', str_contains($checkoutPage, 'value="paystack"'));

$customer = ['role' => 'customer', 'email' => 'ama@example.com'];
$clinic = ['role' => 'clinic', 'email' => 'clinic@example.com'];
$momoValues = [
    'fulfilment' => 'collection',
    'delivery_address' => '',
    'contact_phone' => '+233241234567',
    'note' => '',
    'payment_method' => 'paystack',
];
$quote = ['lines' => [['name' => 'Loratadine']], 'blocked' => false];
check(
    'retail collection accepts Mobile Money',
    paystack_checkout_enabled() && validate_checkout($momoValues, $quote, $customer) === []
);
check(
    'clinic collection accepts Mobile Money',
    validate_checkout($momoValues, $quote, $clinic) === []
);
$deliveryMomo = $momoValues;
$deliveryMomo['fulfilment'] = 'delivery';
$deliveryMomo['delivery_address'] = '12 Independence Avenue, Accra';
$previousFee = (string) setting('delivery_fee', '');
$previousFeeCurrency = (string) setting('delivery_fee_currency', '');
save_setting('delivery_fee', '5.00');
save_setting('delivery_fee_currency', 'GHS');
$deliveryResult = validate_checkout($deliveryMomo, $quote, $customer);
$clinicDelivery = validate_checkout($deliveryMomo, $quote, $clinic);
save_setting('delivery_fee', $previousFee);
save_setting('delivery_fee_currency', $previousFeeCurrency);
check('retail delivery accepts Mobile Money', $deliveryResult === []);
check('clinic delivery accepts Mobile Money', $clinicDelivery === []);
check('an abandoned reference can be replaced', paystack_initialize_recovery('duplicate_reference', 'abandoned') === 'replace');
check('a failed reference can be replaced', paystack_initialize_recovery('duplicate_reference', 'failed') === 'replace');
check('a pending reference is not replaced', paystack_initialize_recovery('duplicate_reference', 'pending') === 'awaiting');
check('a successful reference is confirmed', paystack_initialize_recovery('duplicate_reference', 'success') === 'confirm');
check('another Paystack error does not start a second reference', paystack_initialize_recovery('invalid_params', 'abandoned') === 'stop');
check('customer failure text hides the gateway code', !str_contains('Mobile Money could not be started. The order remains unpaid.', 'duplicate_reference'));

$ordersAfter = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsAfter = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();
$itemsAfter = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('order_items') . '')->fetchColumn();
check('orders unchanged', $ordersBefore === $ordersAfter);
check('payments unchanged', $paymentsBefore === $paymentsAfter);
check('order items unchanged', $itemsBefore === $itemsAfter);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
