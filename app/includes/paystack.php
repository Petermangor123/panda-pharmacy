<?php

declare(strict_types=1);

/**
 * Paystack for new Ghanaian Cedi orders.
 *
 * Amounts are sent in pesewas (100 pesewas = GH₵1). Historical SSP orders are
 * never converted and are never sent to Paystack. A browser return from the
 * checkout page is not treated as payment; only a verified successful
 * transaction is recorded as paid.
 */

function paystack_supported_currencies(): array
{
    return ['NGN', 'GHS', 'ZAR', 'USD'];
}

function paystack_order_currency(): string
{
    $currency = strtoupper(trim((string) config('app.currency_code', 'GHS')));

    return $currency !== '' ? $currency : 'GHS';
}

function paystack_mode(): string
{
    $mode = strtolower(trim((string) config('paystack.mode', 'test')));

    return $mode === 'test' ? 'test' : 'blocked';
}

function paystack_charge_currency(): string
{
    $currency = strtoupper(trim((string) config('paystack.currency', 'GHS')));

    return $currency !== '' ? $currency : 'GHS';
}

function paystack_keys_ready(): bool
{
    if (paystack_mode() !== 'test') {
        return false;
    }
    $publicKey = trim((string) config('paystack.public_key', ''));
    $secretKey = trim((string) config('paystack.secret_key', ''));
    if (
        $publicKey === ''
        || $secretKey === ''
        || str_contains($publicKey, 'replace_with')
        || str_contains($secretKey, 'replace_with')
        || str_starts_with($publicKey, 'pk_live_')
        || str_starts_with($secretKey, 'sk_live_')
    ) {
        return false;
    }

    return str_starts_with($publicKey, 'pk_test_')
        && strlen($publicKey) > 12
        && str_starts_with($secretKey, 'sk_test_')
        && strlen($secretKey) > 12;
}

function paystack_currencies_match(): bool
{
    $orderCurrency = paystack_order_currency();
    $chargeCurrency = paystack_charge_currency();

    return $orderCurrency === 'GHS'
        && $chargeCurrency === 'GHS'
        && in_array($chargeCurrency, paystack_supported_currencies(), true);
}

function paystack_callback_from_base(): string
{
    $base = rtrim(trim((string) config('app.base_url', '')), '/');
    if ($base === '' || !panda_base_url_ok($base) || str_contains($base, '/paystack/callback.php')) {
        return '';
    }

    return $base . '/paystack/callback.php';
}

function paystack_callback_acceptable(string $callback): bool
{
    $callback = trim($callback);
    $path = (string) parse_url($callback, PHP_URL_PATH);
    if (!str_ends_with($path, '/paystack/callback.php') || filter_var($callback, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    if (preg_match('#\Ahttps://#', $callback) === 1) {
        return true;
    }
    if (paystack_mode() !== 'test') {
        return false;
    }
    if (preg_match('#\Ahttp://(localhost|127\.0\.0\.1)(:\d+)?/#', $callback) === 1) {
        return true;
    }
    $fromBase = paystack_callback_from_base();

    return $fromBase !== '' && hash_equals($fromBase, $callback);
}

function paystack_callback_url(): string
{
    $fromBase = paystack_callback_from_base();
    if ($fromBase !== '') {
        return $fromBase;
    }

    return trim((string) config('paystack.callback_url', ''));
}

function paystack_callback_ok(): bool
{
    return paystack_callback_acceptable(paystack_callback_url());
}

/**
 * @return array{code: string, customer: string}
 */
function paystack_block(): array
{
    if (paystack_mode() !== 'test') {
        return [
            'code' => 'live_disabled',
            'customer' => 'Online payment is not available.',
        ];
    }
    if (!paystack_currencies_match()) {
        return [
            'code' => 'currency_mismatch',
            'customer' => 'Online Paystack payment is not available. New orders are priced in '
                . paystack_order_currency()
                . ', and this payment account is configured for '
                . paystack_charge_currency()
                . '. Prices are not converted, and no payment is started.',
        ];
    }
    if (!paystack_keys_ready()) {
        return [
            'code' => 'configuration_incomplete',
            'customer' => 'Online payment is not available yet.',
        ];
    }
    if (!paystack_callback_ok()) {
        return [
            'code' => 'callback_missing',
            'customer' => 'Online payment is not available yet.',
        ];
    }

    return [
        'code' => 'ready',
        'customer' => '',
    ];
}

function paystack_checkout_enabled(): bool
{
    return paystack_block()['code'] === 'ready';
}

function paystack_customer_notice(): string
{
    $block = paystack_block();
    if ($block['code'] === 'ready') {
        return 'Card and Mobile Money payments are currently in test mode.';
    }

    return $block['customer'];
}

function render_paystack_checkout_notice(): void
{
    $notice = paystack_customer_notice();
    if ($notice === '') {
        return;
    }
    if (paystack_checkout_enabled()) {
        echo '<p class="mb-2">' . e($notice) . '</p>';

        return;
    }
    echo '<div class="alert alert-warning" role="status">' . e($notice) . '</div>';
    echo '<p class="mb-2">Mobile Money is not available. You can still pay cash on delivery.</p>';
}

/**
 * Compact payment status for a customer. Does not list attempts or references.
 * Continue posts to the existing checkout, which reuses a pending transaction.
 *
 * @param array<string, mixed> $order
 * @param list<array<string, mixed>> $payments
 */
function render_customer_payment_block(array $order, array $payments, string $statusUrl = ''): void
{
    $summary = customer_payment_summary($order, $payments);
    $tone = (string) $summary['tone'];
    if (!in_array($tone, ['success', 'warning', 'danger', 'muted'], true)) {
        $tone = 'muted';
    }
    echo '<div class="order-pay order-pay-' . e($tone) . '">';
    echo '<h2 class="h6">Payment</h2>';
    echo '<p class="mb-0" role="status">' . e((string) $summary['message']) . '</p>';
    if (($summary['message'] ?? '') === 'Waiting for Mobile Money approval.') {
        echo '<p class="mb-0 mt-2">Approve it on your phone. A new payment is not started while this one is waiting.</p>';
    }
    if (($summary['check'] ?? false) === true && $statusUrl !== '') {
        echo '<form method="post" action="' . e($statusUrl) . '" class="mb-0">';
        echo csrf_field();
        echo '<input type="hidden" name="action" value="check_payment">';
        echo '<input type="hidden" name="order_id" value="' . e((string) ($order['order_id'] ?? '')) . '">';
        echo '<button class="btn btn-outline-success" type="submit">Check payment status</button>';
        echo '</form>';
    }
    if (($summary['continue'] ?? false) === true) {
        if (paystack_checkout_enabled()) {
            echo '<form method="post" action="' . e(url('paystack/initialize.php')) . '" class="mb-0">';
            echo csrf_field();
            echo '<input type="hidden" name="order_id" value="' . e((string) ($order['order_id'] ?? '')) . '">';
            echo '<button class="btn btn-success" type="submit">Continue to card or Mobile Money</button>';
            echo '</form>';
        } else {
            echo '<div class="mt-3">';
            render_paystack_checkout_notice();
            echo '</div>';
        }
    }
    echo '</div>';
}

function render_paystack_admin_note(): void
{
    $block = paystack_block();
    echo '<p class="mb-1"><strong>Paystack:</strong> '
        . e(paystack_mode())
        . ' mode. Checkout is '
        . ($block['code'] === 'ready' ? 'ready' : 'disabled')
        . '.</p>';
    $notice = paystack_customer_notice();
    if ($notice !== '') {
        echo '<p class="mb-1">' . e($notice) . '</p>';
    }
    echo '<p class="mb-0">An administrator cannot mark a Paystack payment as paid from this screen. Only a verified Paystack transaction is recorded as paid.</p>';
}

function paystack_amount_minor(string $amount): ?int
{
    return money_minor($amount);
}

/**
 * @param array<string, mixed> $order
 * @return array{ok: bool, error?: string, code?: string, currency?: string, amount_minor?: int}
 */
function paystack_initialization_decision(array $order): array
{
    $currency = strtoupper(trim((string) ($order['currency'] ?? '')));
    if ($currency !== 'GHS' || $currency !== paystack_charge_currency() || !in_array($currency, paystack_supported_currencies(), true)) {
        return [
            'ok' => false,
            'code' => 'currency_mismatch',
            'error' => 'This order is not in GH₵, so it cannot be sent to Paystack. No transaction was started.',
        ];
    }
    $block = paystack_block();
    if ($block['code'] !== 'ready') {
        return ['ok' => false, 'code' => $block['code'], 'error' => $block['customer']];
    }
    $minor = paystack_amount_minor((string) ($order['total'] ?? ''));
    if ($minor === null || $minor < 1) {
        return ['ok' => false, 'code' => 'amount', 'error' => 'The order total cannot be sent to Paystack. No transaction was started.'];
    }

    return [
        'ok' => true,
        'code' => 'ready',
        'currency' => 'GHS',
        'amount_minor' => $minor,
    ];
}

function paystack_signature_valid(string $payload, string $header, string $secret): bool
{
    if ($secret === '' || $header === '' || strlen($header) !== 128 || preg_match('/\A[a-f0-9]{128}\z/i', $header) !== 1) {
        return false;
    }
    $expected = hash_hmac('sha512', $payload, $secret);

    return hash_equals($expected, strtolower($header));
}

/**
 * Decide what a verified Paystack event may do. This does not write to the database
 * and does not change stock.
 *
 * @param array<string, mixed> $event
 * @return array{action: string, payment_status?: string}
 */
function paystack_event_decision(array $order, array $event, ?array $existingPayment = null): array
{
    $status = strtolower(trim((string) ($event['status'] ?? '')));
    $currency = strtoupper(trim((string) ($event['currency'] ?? '')));
    $reference = trim((string) ($event['reference'] ?? ''));
    $amount = $event['amount'] ?? null;
    $orderCurrency = strtoupper(trim((string) ($order['currency'] ?? '')));

    if ($existingPayment !== null && (string) ($existingPayment['status'] ?? '') === 'paid') {
        $sameReference = $reference !== '' && hash_equals((string) ($existingPayment['provider_reference'] ?? ''), $reference);

        return ['action' => $sameReference ? 'already_processed' : 'reject_duplicate'];
    }

    if (in_array($status, ['pending', 'ongoing', 'processing', 'pay_offline', 'queued'], true)) {
        return ['action' => 'awaiting'];
    }
    if (!in_array($status, ['success', 'failed', 'abandoned', 'reversed'], true)) {
        return ['action' => 'reject_status'];
    }
    if ($status !== 'success') {
        return [
            'action' => 'reject_unpaid',
            'payment_status' => $status === 'failed' ? 'failed' : 'cancelled',
        ];
    }
    if (
        $currency !== 'GHS'
        || $orderCurrency !== 'GHS'
        || $currency !== $orderCurrency
        || $currency !== paystack_charge_currency()
        || !in_array($currency, paystack_supported_currencies(), true)
    ) {
        return ['action' => 'reject_currency'];
    }
    $orderMinor = paystack_amount_minor((string) ($order['total'] ?? ''));
    $paidMinor = is_int($amount) ? $amount : (is_string($amount) && preg_match('/\A\d{1,12}\z/', $amount) === 1 ? (int) $amount : -1);
    if ($orderMinor === null || $paidMinor !== $orderMinor) {
        return ['action' => 'reject_amount'];
    }
    if ($reference === '' || preg_match('/\A[A-Za-z0-9.=-]{8,100}\z/', $reference) !== 1) {
        return ['action' => 'reject_reference'];
    }
    if ($existingPayment !== null && array_key_exists('amount', $existingPayment)) {
        $storedMinor = paystack_amount_minor((string) $existingPayment['amount']);
        if ($storedMinor === null || $storedMinor !== $paidMinor) {
            return ['action' => 'reject_amount'];
        }
    }
    if ($existingPayment !== null && array_key_exists('currency', $existingPayment)) {
        $storedCurrency = strtoupper(trim((string) $existingPayment['currency']));
        if ($storedCurrency !== 'GHS') {
            return ['action' => 'reject_currency'];
        }
    }
    $metadata = $event['metadata'] ?? null;
    if (is_string($metadata)) {
        $decodedMetadata = json_decode($metadata, true);
        $metadata = is_array($decodedMetadata) ? $decodedMetadata : null;
    }
    if (
        is_array($metadata)
        && array_key_exists('order_id', $metadata)
        && (string) $metadata['order_id'] !== ''
        && isset($order['order_id'])
        && (int) $metadata['order_id'] !== (int) $order['order_id']
    ) {
        return ['action' => 'reject_order'];
    }
    $expectedEmail = paystack_customer_email($order);
    $eventEmail = paystack_event_email($event);
    if ($expectedEmail === '' || $eventEmail === '' || !hash_equals($expectedEmail, $eventEmail)) {
        return ['action' => 'reject_email'];
    }

    return ['action' => 'confirm'];
}

function paystack_base_url(): string
{
    $base = rtrim(trim((string) config('paystack.base_url', 'https://api.paystack.co')), '/');

    return $base === 'https://api.paystack.co' ? $base : 'https://api.paystack.co';
}

/**
 * Transient verify failures should make Paystack retry the webhook.
 * A confirmed, duplicate, or rejected payment is finished.
 */
function paystack_webhook_should_retry(string $action): bool
{
    return in_array($action, ['not_verified', 'error'], true);
}

function paystack_secret_accepted(): bool
{
    if (paystack_mode() !== 'test') {
        return false;
    }
    $secret = trim((string) config('paystack.secret_key', ''));
    if (
        $secret === ''
        || str_contains($secret, 'replace_with')
        || str_starts_with($secret, 'sk_live_')
        || !str_starts_with($secret, 'sk_test_')
        || strlen($secret) <= 12
    ) {
        return false;
    }

    return true;
}

function paystack_safe_gateway_message(string $message): string
{
    $message = trim(str_replace(["\r", "\n", "\0"], ' ', $message));
    $message = preg_replace('/\b[ps]k_(?:test|live)_[A-Za-z0-9]+\b/', '', $message) ?? '';
    if (strlen($message) > 180) {
        $message = substr($message, 0, 180);
    }

    return trim($message);
}

/**
 * @param array{code?: string, message?: string} $remote
 */
function paystack_channel_unavailable(array $remote): bool
{
    $code = (string) ($remote['code'] ?? '');
    $message = strtolower((string) ($remote['message'] ?? ''));
    if (in_array($code, ['invalid_channel', 'channel_unavailable', 'no_active_channel'], true)) {
        return true;
    }

    return str_contains($message, 'channel') || str_contains($message, 'mobile money');
}

/**
 * @param array{code?: string, message?: string} $remote
 */
function paystack_initialize_error(array $remote): string
{
    if (paystack_channel_unavailable($remote)) {
        return 'Card or Mobile Money is not available in test mode. No payment was started.';
    }

    return 'Mobile Money could not be started. The order remains unpaid. You can try again.';
}

/**
 * @return array{ok: bool, error?: string, data?: array<string, mixed>, http?: int, code?: string}
 */
function paystack_remote(string $method, string $path, ?array $payload = null): array
{
    if (!paystack_secret_accepted() || !function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'Online payment is not available yet.'];
    }
    $secret = trim((string) config('paystack.secret_key', ''));
    $url = paystack_base_url() . $path;
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'Online payment is not available yet.'];
    }
    $headers = [
        'Authorization: Bearer ' . $secret,
        'Content-Type: application/json',
        'Cache-Control: no-cache',
    ];
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($raw) || $raw === '') {
        error_log('Paystack request failed for ' . $path . ' HTTP ' . $status);

        return ['ok' => false, 'error' => 'Paystack did not confirm this payment.', 'http' => $status, 'code' => ''];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || ($decoded['status'] ?? false) !== true || !is_array($decoded['data'] ?? null)) {
        $code = '';
        $message = '';
        if (is_array($decoded)) {
            $code = strtolower(trim((string) ($decoded['code'] ?? '')));
            $code = preg_replace('/[^a-z0-9_]/', '', $code) ?? '';
            $message = paystack_safe_gateway_message((string) ($decoded['message'] ?? ''));
        }
        error_log('Paystack request rejected for ' . $path . ' HTTP ' . $status . ' code ' . ($code === '' ? 'none' : $code));

        return ['ok' => false, 'error' => 'Paystack did not confirm this payment.', 'http' => $status, 'code' => $code, 'message' => $message];
    }

    return ['ok' => true, 'data' => $decoded['data']];
}

function paystack_customer_email(array $order): string
{
    $email = guest_email_value($order['email'] ?? '');

    return $email ?? '';
}

function paystack_event_email(array $event): string
{
    $customer = $event['customer'] ?? null;
    if (!is_array($customer)) {
        return '';
    }
    $email = guest_email_value($customer['email'] ?? '');

    return $email ?? '';
}

function paystack_new_reference(PDO $pdo, string $orderRef): string
{
    $check = $pdo->prepare(
        'SELECT payment_id FROM ' . panda_table('payments') . ' WHERE provider = :provider AND provider_reference = :provider_reference LIMIT 1'
    );
    $stem = preg_replace('/[^A-Za-z0-9]/', '', $orderRef) ?? '';
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $reference = 'PSK' . $stem . strtoupper(bin2hex(random_bytes(4)));
        $check->bindValue(':provider', 'paystack');
        $check->bindValue(':provider_reference', $reference);
        $check->execute();
        if ($check->fetch() === false) {
            return $reference;
        }
    }

    throw new RuntimeException('A Paystack reference could not be reserved.');
}

function paystack_authorization_url_ok(string $url): bool
{
    return preg_match('#\Ahttps://(checkout\.paystack\.com|paystack\.com)/#', $url) === 1;
}

function paystack_stored_checkout_url(string $raw): string
{
    if (preg_match('#https://checkout\.paystack\.com/[A-Za-z0-9]+#', $raw, $match) !== 1) {
        return '';
    }

    return $match[0];
}

function paystack_stale_checkout_action(string $gatewayStatus): string
{
    $status = strtolower(trim($gatewayStatus));
    if (in_array($status, ['pending', 'ongoing', 'processing', 'pay_offline', 'queued'], true)) {
        return 'awaiting';
    }
    if (in_array($status, ['abandoned', 'failed', 'reversed'], true)) {
        return 'replace';
    }
    if ($status === 'success') {
        return 'confirm';
    }

    return 'stop';
}

function paystack_initialize_recovery(string $code, string $gatewayStatus): string
{
    if ($code !== 'duplicate_reference') {
        return 'stop';
    }

    return paystack_stale_checkout_action($gatewayStatus);
}

/**
 * What Continue to Mobile Money may do with one existing reference.
 * A stored authorization URL is reused until Paystack confirms the attempt is
 * abandoned, failed, reversed, or successful. A missing verification is not
 * treated as abandonment, and a pending or successful attempt is never replaced.
 *
 * @return 'redirect_stored'|'awaiting_hold'|'replace'|'confirm'|'initialize'|'hold'
 */
function paystack_continue_plan(bool $verified, string $gatewayStatus, bool $hasStoredUrl): string
{
    if (!$verified) {
        return $hasStoredUrl ? 'redirect_stored' : 'initialize';
    }

    return match (paystack_stale_checkout_action($gatewayStatus)) {
        'awaiting' => $hasStoredUrl ? 'redirect_stored' : 'awaiting_hold',
        'replace' => 'replace',
        'confirm' => 'confirm',
        default => $hasStoredUrl ? 'redirect_stored' : 'hold',
    };
}

/**
 * @return array{ok: bool, status?: string, data?: array<string, mixed>}
 */
function paystack_fetch_transaction(string $reference): array
{
    if (preg_match('/\A[A-Za-z0-9.=-]{8,100}\z/', $reference) !== 1) {
        return ['ok' => false];
    }
    $remote = paystack_remote('GET', '/transaction/verify/' . rawurlencode($reference));
    if ($remote['ok'] !== true) {
        return ['ok' => false];
    }

    return [
        'ok' => true,
        'status' => strtolower(trim((string) ($remote['data']['status'] ?? ''))),
        'data' => $remote['data'],
    ];
}

function paystack_remember_checkout_url(string $reference, string $url): void
{
    if (!paystack_authorization_url_ok($url)) {
        return;
    }
    $statement = db()->prepare(
        'UPDATE ' . panda_table('payments') . '
         SET raw_response = :raw_response
         WHERE provider = :provider AND provider_reference = :reference AND status = :pending'
    );
    $statement->bindValue(':raw_response', 'Paystack checkout is open. The order is not paid. ' . $url);
    $statement->bindValue(':provider', 'paystack');
    $statement->bindValue(':reference', $reference);
    $statement->bindValue(':pending', 'pending');
    $statement->execute();
}

/**
 * Hosted Paystack checkout for a GH₵ order. Card and Mobile Money are offered.
 * The customer chooses the channel on Paystack's page. Cash on delivery is unchanged.
 *
 * @param array<string, mixed> $order
 * @return array<string, mixed>
 */
function paystack_checkout_payload(array $order, string $reference, int $amountMinor): array
{
    $callback = paystack_callback_url();
    $metadata = [
        'order_id' => (string) (int) ($order['order_id'] ?? 0),
        'order_ref' => (string) ($order['order_ref'] ?? ''),
    ];
    if ($callback !== '') {
        $metadata['cancel_action'] = $callback;
    }

    return [
        'email' => paystack_customer_email($order),
        'amount' => $amountMinor,
        'currency' => 'GHS',
        'reference' => $reference,
        'callback_url' => $callback,
        'channels' => ['card', 'mobile_money'],
        'metadata' => $metadata,
    ];
}

/**
 * @return array{order_id: int, user_id: int|null, order_ref: string}|null
 */
function paystack_order_for_reference(string $reference): ?array
{
    if (preg_match('/\A[A-Za-z0-9.=-]{8,100}\z/', $reference) !== 1) {
        return null;
    }
    $statement = db()->prepare(
        'SELECT o.order_id, o.user_id, o.order_ref
         FROM ' . panda_table('payments') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         WHERE p.provider = :provider AND p.provider_reference = :reference
         LIMIT 1'
    );
    $statement->bindValue(':provider', 'paystack');
    $statement->bindValue(':reference', $reference);
    $statement->execute();
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'order_id' => (int) $row['order_id'],
        'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
        'order_ref' => (string) $row['order_ref'],
    ];
}

/**
 * Customer-facing result after a server-side verification. Pending is not success.
 *
 * @param array{applied?: bool, action?: string, payment_status?: string} $result
 * @return array{tone: string, title: string, message: string}
 */
function paystack_return_view(array $result): array
{
    $action = (string) ($result['action'] ?? '');
    if ($action === 'confirm' || $action === 'already_processed') {
        return [
            'tone' => 'success',
            'title' => 'Payment successful',
            'message' => $action === 'already_processed'
                ? 'This payment was already confirmed. The pharmacy will prepare your order.'
                : 'Your payment is confirmed. The pharmacy will prepare your order.',
        ];
    }
    if ($action === 'awaiting' || $action === 'not_verified') {
        return [
            'tone' => 'warning',
            'title' => $action === 'awaiting' ? 'Awaiting Mobile Money approval' : 'Payment still pending verification',
            'message' => $action === 'awaiting'
                ? 'Approve the request on your phone. This order stays unpaid until Paystack confirms it.'
                : 'If you approved the request on your phone, wait for Paystack to confirm it. This order is not marked paid yet.',
        ];
    }
    if ($action === 'reject_unpaid' && (string) ($result['payment_status'] ?? '') === 'cancelled') {
        return [
            'tone' => 'warning',
            'title' => 'Payment cancelled',
            'message' => 'The payment was cancelled. The order is still unpaid.',
        ];
    }
    if ($action === 'reject_unpaid') {
        return [
            'tone' => 'danger',
            'title' => 'Payment failed',
            'message' => 'Paystack did not take the payment. The order is still unpaid.',
        ];
    }

    return [
        'tone' => 'warning',
        'title' => 'Payment not completed',
        'message' => 'The order is still unpaid. You can return to the order and try again.',
    ];
}

/**
 * Ask Paystack about the current pending attempt. Does not create a reference,
 * an order, or a stock reservation.
 *
 * @param array<string, mixed> $actor
 * @return array{ok: bool, message?: string, error?: string}
 */
function paystack_check_order_payment(int $orderId, array $actor): array
{
    $asGuest = ($actor['role'] ?? '') === 'guest';
    if ($asGuest && guest_granted_order_id() !== $orderId) {
        return ['ok' => false, 'error' => 'Open the order with its access code before checking payment.'];
    }

    $pdo = db();
    if ($asGuest) {
        $statement = $pdo->prepare(
            'SELECT order_id, payment_status, order_status
             FROM ' . panda_table('orders') . '
             WHERE order_id = :order_id AND user_id IS NULL'
        );
    } else {
        $statement = $pdo->prepare(
            'SELECT order_id, payment_status, order_status
             FROM ' . panda_table('orders') . '
             WHERE order_id = :order_id AND user_id = :user_id'
        );
        $statement->bindValue(':user_id', (int) ($actor['user_id'] ?? 0), PDO::PARAM_INT);
    }
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $order = $statement->fetch();
    if ($order === false) {
        return ['ok' => false, 'error' => 'That order was not found. No payment was changed.'];
    }
    if ((string) $order['payment_status'] === 'paid') {
        return ['ok' => true, 'message' => 'Payment successful.'];
    }
    if (in_array((string) $order['order_status'], ['cancelled', 'rejected'], true)) {
        return ['ok' => false, 'error' => 'This order is closed. Payment was not restarted.'];
    }

    $pending = $pdo->prepare(
        'SELECT provider_reference
         FROM ' . panda_table('payments') . '
         WHERE order_id = :order_id AND provider = :provider AND status = :status
         ORDER BY payment_id DESC
         LIMIT 1'
    );
    $pending->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $pending->bindValue(':provider', 'paystack');
    $pending->bindValue(':status', 'pending');
    $pending->execute();
    $reference = $pending->fetchColumn();
    if (!is_string($reference) || $reference === '') {
        return ['ok' => false, 'error' => 'There is no Mobile Money payment waiting to be checked.'];
    }

    $view = paystack_return_view(paystack_verify_reference($reference));
    if ($view['tone'] === 'success') {
        return ['ok' => true, 'message' => $view['message']];
    }

    return ['ok' => false, 'error' => $view['message']];
}

/**
 * Open Paystack for an order that is still waiting for Mobile Money.
 * A paid, cancelled, cash, or prescription order is left for the caller.
 * This does not create an order or reserve stock.
 *
 * @param array<string, mixed> $actor
 * @return array{opened: bool, ok?: bool, authorization_url?: string, error?: string}
 */
function paystack_unpaid_checkout(int $orderId, array $actor): array
{
    if ($orderId < 1) {
        return ['opened' => false];
    }
    $asGuest = ($actor['role'] ?? '') === 'guest';
    if ($asGuest && guest_granted_order_id() !== $orderId) {
        return ['opened' => false];
    }

    $pdo = db();
    if ($asGuest) {
        $statement = $pdo->prepare(
            'SELECT payment_method, payment_status, order_status
             FROM ' . panda_table('orders') . '
             WHERE order_id = :order_id AND user_id IS NULL'
        );
    } else {
        $statement = $pdo->prepare(
            'SELECT payment_method, payment_status, order_status
             FROM ' . panda_table('orders') . '
             WHERE order_id = :order_id AND user_id = :user_id'
        );
        $statement->bindValue(':user_id', (int) ($actor['user_id'] ?? 0), PDO::PARAM_INT);
    }
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $order = $statement->fetch();
    if ($order === false) {
        return ['opened' => false];
    }
    if ((string) $order['payment_method'] !== 'paystack'
        || (string) $order['order_status'] !== 'awaiting_payment'
        || (string) $order['payment_status'] === 'paid') {
        return ['opened' => false];
    }

    $started = paystack_begin_checkout($orderId, $actor);
    $url = (string) ($started['authorization_url'] ?? '');

    return [
        'opened' => true,
        'ok' => ($started['ok'] ?? false) === true && paystack_authorization_url_ok($url),
        'authorization_url' => $url,
        'error' => (string) ($started['error'] ?? 'Mobile Money could not be started. The order remains unpaid.'),
    ];
}

/**
 * Send the browser to Paystack when this order still needs Mobile Money.
 * Returns false when the order should stay on the pharmacy site.
 *
 * @param array<string, mixed> $actor
 */
function paystack_redirect_unpaid_checkout(int $orderId, array $actor, bool $guest): bool
{
    if ($guest) {
        guest_grant($orderId);
    }
    $opened = paystack_unpaid_checkout($orderId, $actor);
    if (($opened['opened'] ?? false) !== true) {
        return false;
    }
    if (($opened['ok'] ?? false) === true) {
        redirect((string) $opened['authorization_url']);
    }

    flash('danger', (string) ($opened['error'] ?? 'Mobile Money could not be started. The order remains unpaid.'));
    redirect($guest ? url('track.php') : url('order.php?id=' . $orderId));
}

/**
 * Start a Paystack checkout for an unpaid GH₵ order. The order stays unpaid.
 *
 * @param array<string, mixed> $actor
 * @return array{ok: bool, error?: string, authorization_url?: string, reference?: string}
 */
function paystack_begin_checkout(int $orderId, array $actor): array
{
    $decisionReady = paystack_block();
    if ($decisionReady['code'] !== 'ready') {
        return ['ok' => false, 'error' => $decisionReady['customer']];
    }
    $asGuest = ($actor['role'] ?? '') === 'guest';
    if ($asGuest && guest_granted_order_id() !== $orderId) {
        return ['ok' => false, 'error' => 'Open the order with its access code before starting payment.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    $reference = '';
    $storedRaw = '';
    try {
        if ($asGuest) {
            $statement = $pdo->prepare(
                'SELECT order_id, user_id, order_ref, payment_method, payment_status, order_status, total, currency, guest_email AS email
                 FROM ' . panda_table('orders') . '
                 WHERE order_id = :order_id AND user_id IS NULL
                 FOR UPDATE'
            );
            $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        } else {
            $statement = $pdo->prepare(
                'SELECT o.order_id, o.user_id, o.order_ref, o.payment_method, o.payment_status, o.order_status, o.total, o.currency, u.email
                 FROM ' . panda_table('orders') . ' o
                 INNER JOIN ' . panda_table('users') . ' u ON u.user_id = o.user_id
                 WHERE o.order_id = :order_id AND o.user_id = :user_id
                 FOR UPDATE'
            );
            $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
            $statement->bindValue(':user_id', (int) ($actor['user_id'] ?? 0), PDO::PARAM_INT);
        }
        $statement->execute();
        $order = $statement->fetch();
        if ($order === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That order was not found. No payment was started.'];
        }
        if ((string) $order['payment_method'] !== 'paystack') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This order is not a Mobile Money order. No payment was started.'];
        }
        if (paystack_customer_email($order) === '') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'Enter an email address before starting Mobile Money checkout. No payment was started.'];
        }
        $init = paystack_initialization_decision($order);
        if ($init['ok'] !== true) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => (string) ($init['error'] ?? 'No payment was started.')];
        }
        $eligible = payment_order_eligible($pdo, $order);
        if ($eligible !== null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => $eligible];
        }
        if (paid_payment_row($pdo, $orderId) !== null || (string) $order['payment_status'] === 'paid') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This order is already paid. Another payment was not started.'];
        }
        $existing = open_pending_payment($pdo, $orderId, 'paystack');
        $storedRaw = '';
        if ($existing !== null) {
            $reference = (string) $existing['provider_reference'];
            $storedRaw = (string) ($existing['raw_response'] ?? '');
        } else {
            $reference = paystack_new_reference($pdo, (string) $order['order_ref']);
            insert_payment(
                $pdo,
                $order,
                'paystack',
                $reference,
                'pending',
                'Paystack checkout started. The order is not paid.',
                '',
                null,
                null,
                $asGuest ? null : (int) ($actor['user_id'] ?? 0)
            );
            set_order_payment_status($pdo, $orderId, 'pending');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'Online payment could not be started. The order was not marked paid.'];
    }

    $storedUrl = paystack_stored_checkout_url($storedRaw);
    if ($existing !== null) {
        $fetched = paystack_fetch_transaction($reference);
        $plan = paystack_continue_plan(
            ($fetched['ok'] ?? false) === true,
            (string) ($fetched['status'] ?? ''),
            $storedUrl !== ''
        );
        if ($plan === 'confirm' && isset($fetched['data']) && is_array($fetched['data'])) {
            return paystack_checkout_from_verified($fetched['data']);
        }
        if ($plan === 'replace') {
            return paystack_replace_unpaid_attempt($order, $reference, (int) $init['amount_minor'], $actor, $asGuest);
        }
        if ($plan === 'redirect_stored') {
            return ['ok' => true, 'authorization_url' => $storedUrl, 'reference' => $reference];
        }
        if ($plan === 'awaiting_hold') {
            return ['ok' => false, 'error' => 'A Mobile Money payment is still waiting for approval. Approve it on your phone, then check the payment status. A new payment was not started.'];
        }
        if ($plan === 'hold') {
            return ['ok' => false, 'error' => 'Mobile Money could not be continued. The order remains unpaid.'];
        }
    }

    return paystack_initialize_reference($order, $reference, (int) $init['amount_minor'], $actor, $asGuest);
}

/**
 * @param array<string, mixed> $order
 * @param array<string, mixed> $actor
 * @return array{ok: bool, error?: string, authorization_url?: string, reference?: string}
 */
function paystack_initialize_reference(array $order, string $reference, int $amountMinor, array $actor, bool $asGuest): array
{
    $payload = paystack_checkout_payload($order, $reference, $amountMinor);
    $remote = paystack_remote('POST', '/transaction/initialize', $payload);
    if ($remote['ok'] !== true) {
        $code = (string) ($remote['code'] ?? '');
        if ($code === 'duplicate_reference') {
            $fetched = paystack_fetch_transaction($reference);
            $recovery = paystack_initialize_recovery($code, (string) ($fetched['status'] ?? ''));
            if ($recovery === 'confirm' && isset($fetched['data']) && is_array($fetched['data'])) {
                return paystack_checkout_from_verified($fetched['data']);
            }
            if ($recovery === 'awaiting') {
                return ['ok' => false, 'error' => 'A Mobile Money payment is still waiting for approval. Approve it on your phone, then check the payment status. A new payment was not started.'];
            }
            if ($recovery === 'replace') {
                return paystack_replace_unpaid_attempt($order, $reference, $amountMinor, $actor, $asGuest);
            }
        }

        return ['ok' => false, 'error' => paystack_initialize_error($remote)];
    }
    $url = trim((string) ($remote['data']['authorization_url'] ?? ''));
    if (!paystack_authorization_url_ok($url)) {
        return ['ok' => false, 'error' => 'Mobile Money could not be opened. The order remains unpaid.'];
    }
    paystack_remember_checkout_url($reference, $url);

    return ['ok' => true, 'authorization_url' => $url, 'reference' => $reference];
}

/**
 * @param array<string, mixed> $event
 * @return array{ok: bool, error?: string, authorization_url?: string, reference?: string}
 */
function paystack_checkout_from_verified(array $event): array
{
    $applied = paystack_apply_event($event);
    if (($applied['action'] ?? '') === 'confirm' || ($applied['action'] ?? '') === 'already_processed') {
        return ['ok' => false, 'error' => 'This order is already paid. Another payment was not started.'];
    }

    return ['ok' => false, 'error' => 'Mobile Money could not be started. The order remains unpaid.'];
}

/**
 * Close one unpaid Paystack attempt and start a new reference on the same order.
 * Stock is not reserved again and the order is not marked paid.
 *
 * @param array<string, mixed> $order
 * @param array<string, mixed> $actor
 * @return array{ok: bool, error?: string, authorization_url?: string, reference?: string}
 */
function paystack_replace_unpaid_attempt(array $order, string $oldReference, int $amountMinor, array $actor, bool $asGuest): array
{
    $pdo = db();
    $pdo->beginTransaction();
    $reference = '';
    try {
        $statement = $pdo->prepare(
            'SELECT payment_id, status
             FROM ' . panda_table('payments') . '
             WHERE order_id = :order_id AND provider = :provider AND provider_reference = :reference
             LIMIT 1
             FOR UPDATE'
        );
        $statement->bindValue(':order_id', (int) $order['order_id'], PDO::PARAM_INT);
        $statement->bindValue(':provider', 'paystack');
        $statement->bindValue(':reference', $oldReference);
        $statement->execute();
        $row = $statement->fetch();
        if ($row === false || (string) $row['status'] !== 'pending') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'Mobile Money could not be started. The order remains unpaid.'];
        }
        $update = $pdo->prepare(
            'UPDATE ' . panda_table('payments') . '
             SET status = :status, raw_response = :raw_response
             WHERE payment_id = :payment_id AND status = :pending'
        );
        $update->bindValue(':status', 'cancelled');
        $update->bindValue(':raw_response', 'Paystack already had this unpaid reference. A new checkout can be started. The order remains unpaid.');
        $update->bindValue(':payment_id', (int) $row['payment_id'], PDO::PARAM_INT);
        $update->bindValue(':pending', 'pending');
        $update->execute();
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'Mobile Money could not be started. The order remains unpaid.'];
        }
        record_payment_event(
            $pdo,
            (int) $row['payment_id'],
            (int) $order['order_id'],
            $asGuest ? null : (int) ($actor['user_id'] ?? 0),
            'pending',
            'cancelled',
            'Unpaid Paystack reference closed so checkout can be started again.'
        );
        $reference = paystack_new_reference($pdo, (string) $order['order_ref']);
        insert_payment(
            $pdo,
            $order,
            'paystack',
            $reference,
            'pending',
            'Paystack checkout started again. The order is not paid.',
            '',
            null,
            null,
            $asGuest ? null : (int) ($actor['user_id'] ?? 0)
        );
        set_order_payment_status($pdo, (int) $order['order_id'], 'pending');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'Mobile Money could not be started. The order remains unpaid.'];
    }

    $payload = paystack_checkout_payload($order, $reference, $amountMinor);
    $remote = paystack_remote('POST', '/transaction/initialize', $payload);
    if ($remote['ok'] !== true) {
        return ['ok' => false, 'error' => paystack_initialize_error($remote)];
    }
    $url = trim((string) ($remote['data']['authorization_url'] ?? ''));
    if (!paystack_authorization_url_ok($url)) {
        return ['ok' => false, 'error' => 'Mobile Money could not be opened. The order remains unpaid.'];
    }
    paystack_remember_checkout_url($reference, $url);

    return ['ok' => true, 'authorization_url' => $url, 'reference' => $reference];
}

/**
 * Apply a Paystack transaction returned by the verify endpoint. The webhook does
 * not pass its body here. A matching pending row is required. A paid row is left paid.
 *
 * @param array<string, mixed> $event
 * @return array{applied: bool, action: string}
 */
function paystack_apply_event(array $event): array
{
    $reference = trim((string) ($event['reference'] ?? ''));
    if ($reference === '' || preg_match('/\A[A-Za-z0-9.=-]{8,100}\z/', $reference) !== 1) {
        return ['applied' => false, 'action' => 'reject_reference'];
    }
    if (!paystack_currencies_match()) {
        return ['applied' => false, 'action' => 'reject_currency'];
    }

    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $statement = $pdo->prepare(
            'SELECT p.payment_id, p.provider_reference, p.status, p.amount, p.currency,
                    o.order_id, o.user_id, o.order_ref, o.total, o.currency AS order_currency,
                    o.payment_status, o.order_status, o.payment_method, o.guest_email,
                    u.email AS account_email
             FROM ' . panda_table('payments') . ' p
             INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
             LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = o.user_id
             WHERE p.provider = :provider AND p.provider_reference = :reference
             LIMIT 1
             FOR UPDATE'
        );
        $statement->bindValue(':provider', 'paystack');
        $statement->bindValue(':reference', $reference);
        $statement->execute();
        $row = $statement->fetch();
        if ($row === false) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return ['applied' => false, 'action' => 'unknown_reference'];
        }

        $orderEmail = $row['user_id'] !== null
            ? (string) ($row['account_email'] ?? '')
            : (string) ($row['guest_email'] ?? '');
        $order = [
            'order_id' => (int) $row['order_id'],
            'user_id' => $row['user_id'],
            'order_ref' => (string) $row['order_ref'],
            'total' => (string) $row['total'],
            'currency' => (string) $row['order_currency'],
            'email' => $orderEmail,
            'payment_status' => (string) $row['payment_status'],
            'order_status' => (string) $row['order_status'],
            'payment_method' => (string) $row['payment_method'],
        ];
        $decision = paystack_event_decision($order, $event, [
            'status' => (string) $row['status'],
            'provider_reference' => (string) $row['provider_reference'],
            'amount' => (string) $row['amount'],
            'currency' => (string) $row['currency'],
        ]);
        if ((string) $order['payment_method'] !== 'paystack' || (string) $order['currency'] !== 'GHS') {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return ['applied' => false, 'action' => 'reject_currency'];
        }
        if ($decision['action'] === 'already_processed') {
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return ['applied' => false, 'action' => 'already_processed'];
        }
        if (in_array((string) $order['order_status'], ['cancelled', 'rejected', 'pending_prescription'], true)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return ['applied' => false, 'action' => 'reject_order'];
        }
        if ($decision['action'] === 'reject_unpaid') {
            $next = (string) ($decision['payment_status'] ?? 'failed');
            if ((string) $row['status'] === 'pending') {
                $update = $pdo->prepare(
                    'UPDATE ' . panda_table('payments') . '
                     SET status = :status, raw_response = :raw_response
                     WHERE payment_id = :payment_id AND status = :pending'
                );
                $update->bindValue(':status', $next);
                $update->bindValue(':raw_response', 'Paystack reported ' . $next . '. The order was not marked paid.');
                $update->bindValue(':payment_id', (int) $row['payment_id'], PDO::PARAM_INT);
                $update->bindValue(':pending', 'pending');
                $update->execute();
                if ($update->rowCount() === 1 && (string) $order['payment_status'] !== 'paid') {
                    set_order_payment_status($pdo, (int) $order['order_id'], $next === 'failed' ? 'failed' : 'cancelled');
                    record_payment_event(
                        $pdo,
                        (int) $row['payment_id'],
                        (int) $order['order_id'],
                        null,
                        'pending',
                        $next,
                        'Paystack did not take payment.'
                    );
                }
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return [
                'applied' => false,
                'action' => 'reject_unpaid',
                'payment_status' => $next,
            ];
        }
        if ($decision['action'] === 'awaiting') {
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return ['applied' => false, 'action' => 'awaiting'];
        }
        if ($decision['action'] !== 'confirm') {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return ['applied' => false, 'action' => $decision['action']];
        }

        $transactionId = trim((string) ($event['id'] ?? ''));
        if (preg_match('/\A\d{1,20}\z/', $transactionId) !== 1) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return ['applied' => false, 'action' => 'reject_transaction'];
        }
        $channel = strtolower(trim((string) ($event['channel'] ?? '')));
        $channel = preg_match('/\A[a-z0-9_]{0,40}\z/', $channel) === 1 ? $channel : '';
        $detail = 'Paystack verified a successful GH₵ payment.';
        if ($channel !== '') {
            $detail .= ' Channel: ' . $channel . '.';
        }
        $update = $pdo->prepare(
            'UPDATE ' . panda_table('payments') . '
             SET status = :status, amount = :amount, currency = :currency,
                 gateway_transaction_id = :gateway_transaction_id, verified_by = :verified_by,
                 raw_response = :raw_response
             WHERE payment_id = :payment_id AND status <> :paid'
        );
        $update->bindValue(':status', 'paid');
        $update->bindValue(':amount', (string) $order['total']);
        $update->bindValue(':currency', 'GHS');
        $update->bindValue(':gateway_transaction_id', $transactionId);
        $update->bindValue(':verified_by', 'gateway');
        $update->bindValue(':raw_response', $detail);
        $update->bindValue(':payment_id', (int) $row['payment_id'], PDO::PARAM_INT);
        $update->bindValue(':paid', 'paid');
        $update->execute();
        if ($update->rowCount() !== 1) {
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return ['applied' => false, 'action' => 'already_processed'];
        }
        record_payment_event(
            $pdo,
            (int) $row['payment_id'],
            (int) $order['order_id'],
            null,
            (string) $row['status'],
            'paid',
            'Paystack transaction verified.'
        );
        set_order_payment_status($pdo, (int) $order['order_id'], 'paid');
        $notice = $pdo->prepare(
            'INSERT INTO ' . panda_table('admin_notifications') . ' (payment_id, order_id) VALUES (:payment_id, :order_id)'
        );
        $notice->bindValue(':payment_id', (int) $row['payment_id'], PDO::PARAM_INT);
        $notice->bindValue(':order_id', (int) $order['order_id'], PDO::PARAM_INT);
        $notice->execute();
        if ($order['user_id'] !== null) {
            customer_notify_payment(
                $pdo,
                (int) $order['user_id'],
                (int) $order['order_id'],
                (int) $row['payment_id'],
                'paid',
                (string) $order['order_ref'],
                $reference,
                'paystack'
            );
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }

        return ['applied' => true, 'action' => 'confirm'];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['applied' => false, 'action' => 'error'];
    }
}

/**
 * Confirm a reference with Paystack. The query string from the browser is not proof.
 *
 * @return array{applied: bool, action: string}
 */
function paystack_verify_reference(string $reference): array
{
    if (preg_match('/\A[A-Za-z0-9.=-]{8,100}\z/', $reference) !== 1) {
        return ['applied' => false, 'action' => 'reject_reference'];
    }
    $remote = paystack_remote('GET', '/transaction/verify/' . rawurlencode($reference));
    if ($remote['ok'] !== true) {
        return ['applied' => false, 'action' => 'not_verified'];
    }

    return paystack_apply_event($remote['data']);
}
