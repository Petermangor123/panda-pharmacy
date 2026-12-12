<?php

declare(strict_types=1);

function config(?string $key = null, mixed $default = null): mixed
{
    $config = $GLOBALS['app_config'] ?? [];
    if ($key === null) {
        return $config;
    }

    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }

    return $value;
}

/**
 * @param array<string, mixed> $server
 * @return array{https: bool, redirect: bool}
 */
function panda_https_decision(bool $forceHttps, bool $trustProxy, array $server): array
{
    $https = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';
    if ($trustProxy && strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        $https = true;
    }

    return [
        'https' => $https,
        'redirect' => $forceHttps && !$https,
    ];
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Active shop currency. Historical SSP rows keep their own code.
 *
 * @return array{code: string, name: string, symbol: string, minor: string, minor_units: int}
 */
function currency_profile(?string $code = null): array
{
    $resolved = strtoupper(trim($code ?? (string) config('app.currency_code', 'GHS')));
    $known = [
        'GHS' => [
            'code' => 'GHS',
            'name' => 'Ghanaian Cedi',
            'symbol' => 'GH₵',
            'minor' => 'pesewas',
            'minor_units' => 100,
        ],
        'SSP' => [
            'code' => 'SSP',
            'name' => 'South Sudanese Pound',
            'symbol' => 'SSP',
            'minor' => 'piasters',
            'minor_units' => 100,
        ],
    ];

    return $known[$resolved] ?? [
        'code' => $resolved !== '' ? $resolved : 'GHS',
        'name' => $resolved !== '' ? $resolved : 'Ghanaian Cedi',
        'symbol' => $resolved !== '' ? $resolved : 'GH₵',
        'minor' => 'minor units',
        'minor_units' => 100,
    ];
}

function app_currency_code(): string
{
    return currency_profile()['code'];
}

function app_currency_symbol(): string
{
    return currency_profile()['symbol'];
}

/**
 * Format an amount in an explicit currency. Omitting the code uses the active shop currency.
 * Example: format_money('12.50') returns "GH₵ 12.50". format_money('25000.00', 'SSP') returns "SSP 25,000.00".
 */
function format_money(string|int|float|null $amount, ?string $currency = null): string
{
    if ($amount === null || $amount === '') {
        $amount = '0';
    }

    if (is_int($amount)) {
        $amount = (string) $amount;
    } elseif (is_float($amount)) {
        $amount = number_format($amount, 2, '.', '');
    }

    $amount = trim((string) $amount);
    $negative = str_starts_with($amount, '-');
    if ($negative) {
        $amount = substr($amount, 1);
    }

    if (!preg_match('/^\d+(\.\d+)?$/', $amount)) {
        $amount = '0.00';
        $negative = false;
    }

    [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
    $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);
    $whole = ltrim($whole, '0');
    if ($whole === '') {
        $whole = '0';
    }

    $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;
    $profile = currency_profile($currency);
    $prefix = $profile['code'] === 'GHS' ? $profile['symbol'] : $profile['code'];

    return ($negative ? '-' : '') . $prefix . ' ' . $whole . '.' . $fraction;
}

function format_ssp(string|int|float|null $amount): string
{
    return format_money($amount, 'SSP');
}

function row_currency(array $row): string
{
    $code = strtoupper(trim((string) ($row['currency'] ?? '')));

    return in_array($code, ['GHS', 'SSP'], true) ? $code : 'SSP';
}

function format_order_money(array $row, string $field = 'total'): string
{
    return format_money($row[$field] ?? '0', row_currency($row));
}

function product_priced_in_ghs(array $product): bool
{
    return strtoupper(trim((string) ($product['price_currency'] ?? ''))) === 'GHS';
}

function format_product_price(array $product): string
{
    if (!product_priced_in_ghs($product)) {
        return 'GH₵ price not set';
    }

    return format_money((string) ($product['price'] ?? '0'), 'GHS');
}

function format_archived_ssp_price(array $product): string
{
    $archived = $product['archived_ssp_price'] ?? null;
    if ($archived === null || $archived === '') {
        return '';
    }

    return format_money((string) $archived, 'SSP');
}

function base_path(): string
{
    $configured = trim((string) config('app.base_path', ''));
    if ($configured !== '') {
        return '/' . trim($configured, '/');
    }

    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $publicPos = strpos($script, '/public/');
    if ($publicPos !== false) {
        return rtrim(substr($script, 0, $publicPos) . '/public', '/');
    }

    $dir = str_replace('\\', '/', dirname($script));
    foreach (['/admin', '/clinic', '/pharmacist'] as $appDir) {
        if ($dir === $appDir || str_ends_with($dir, $appDir)) {
            $dir = substr($dir, 0, -strlen($appDir));
            break;
        }
    }
    if ($dir === '/' || $dir === '.' || $dir === '\\' || $dir === '') {
        return '';
    }

    return rtrim($dir, '/');
}

function url(string $path = ''): string
{
    $path = '/' . ltrim($path, '/');
    if ($path === '/') {
        return base_path() . '/';
    }

    return base_path() . $path;
}

function asset(string $path): string
{
    return url('assets/' . ltrim($path, '/'));
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function flash(string $type, string $message): void
{
    if (!isset($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) {
        $_SESSION['_flash'] = [];
    }
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function consume_flash(): array
{
    $messages = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return is_array($messages) ? $messages : [];
}

function excerpt(?string $text, int $length = 140): string
{
    $text = trim(preg_replace('/\s+/', ' ', (string) $text) ?? '');
    if ($text === '' || mb_strlen($text) <= $length) {
        return $text;
    }

    return rtrim(mb_substr($text, 0, $length - 1)) . '…';
}

function invalid_class(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' is-invalid' : '';
}

function field_message(array $errors, string $field): string
{
    if (!isset($errors[$field])) {
        return '';
    }

    return '<div class="invalid-feedback d-block">' . e((string) $errors[$field]) . '</div>';
}

function role_label(string $role): string
{
    return match ($role) {
        'customer' => 'Customer',
        'clinic' => 'Clinic',
        'pharmacist' => 'Pharmacist',
        'admin' => 'Administrator',
        default => ucfirst($role),
    };
}

function account_status_label(string $status): string
{
    return match ($status) {
        'active' => 'Active',
        'pending' => 'Pending approval',
        'suspended' => 'Suspended',
        'rejected' => 'Registration declined',
        default => ucfirst($status),
    };
}

function format_order_number(?string $orderRef): string
{
    $orderRef = trim((string) $orderRef);
    if ($orderRef === '') {
        return '';
    }
    if (preg_match('/^\d+$/', $orderRef) === 1 && strlen($orderRef) < 4) {
        return str_pad($orderRef, 4, '0', STR_PAD_LEFT);
    }

    return $orderRef;
}

function order_status_label(string $status, ?array $order = null): string
{
    $labels = [
        'pending_prescription' => 'Pending prescription review',
        'awaiting_payment' => 'Awaiting payment',
        'confirmed' => 'Confirmed',
        'processing' => 'Processing',
        'ready' => 'Ready for collection',
        'out_for_delivery' => 'Out for delivery',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'rejected' => 'Rejected',
    ];

    if ($status === 'awaiting_payment' && is_array($order) && (string) ($order['payment_status'] ?? '') === 'paid') {
        return 'Paid, awaiting fulfilment';
    }

    return $labels[$status] ?? ucfirst(str_replace('_', ' ', $status));
}

function payment_status_label(string $status): string
{
    return match ($status) {
        'unpaid' => 'Unpaid',
        'pending' => 'Payment pending',
        'paid' => 'Paid',
        'failed' => 'Payment failed',
        'cancelled' => 'Payment cancelled',
        default => ucfirst(str_replace('_', ' ', $status)),
    };
}

function payment_method_label(string $method): string
{
    return match ($method) {
        'mobile_money' => 'Mobile money',
        'card' => 'Card',
        'cash_on_collection' => 'Cash on collection',
        'cash_on_delivery' => 'Cash on delivery',
        'paystack' => 'Mobile Money',
        default => ucfirst(str_replace('_', ' ', $method)),
    };
}

function fulfilment_label(string $fulfilment): string
{
    return match ($fulfilment) {
        'collection' => 'Collection',
        'delivery' => 'Delivery',
        default => ucfirst($fulfilment),
    };
}

function money_minor(string|int|float|null $amount): ?int
{
    return ssp_cents($amount);
}

function minor_to_money(int $minor): string
{
    return cents_to_ssp($minor);
}

function ssp_cents(string|int|float|null $amount): ?int
{
    if ($amount === null || $amount === '') {
        return 0;
    }

    if (is_int($amount)) {
        $amount = (string) $amount;
    } elseif (is_float($amount)) {
        $amount = number_format($amount, 2, '.', '');
    }

    $amount = trim((string) $amount);
    if (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) !== 1) {
        return null;
    }

    [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '00');
    $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);
    $cents = ((int) $whole * 100) + (int) $fraction;
    if ($cents > 999999999999) {
        return null;
    }

    return $cents;
}

function cents_to_ssp(int $cents): string
{
    $whole = intdiv($cents, 100);
    $fraction = $cents % 100;

    return $whole . '.' . str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);
}

function ssp_multiply_cents(int $unitCents, int $quantity): ?int
{
    if ($unitCents < 0 || $quantity < 1) {
        return null;
    }
    if ($quantity > 1 && $unitCents > intdiv(PHP_INT_MAX, $quantity)) {
        return null;
    }

    $line = $unitCents * $quantity;

    return $line <= 999999999999 ? $line : null;
}

/**
 * Check the shape of an international phone number. This does not ask a
 * network whether the number is assigned or can receive calls.
 *
 * A leading + or 00 prefix is accepted. Spaces, hyphens and brackets are
 * removed. Any country calling code is accepted. The stored form is a
 * string: + and 8 to 15 digits. No country is added, removed or swapped.
 */
function international_phone_normalize(string $phone): ?string
{
    $compact = preg_replace('/[\s().-]/', '', trim($phone)) ?? '';
    if (str_starts_with($compact, '00')) {
        $compact = '+' . substr($compact, 2);
    }
    if (preg_match('/^\+[1-9]\d{7,14}$/', $compact) !== 1) {
        return null;
    }

    return $compact;
}

function phone_field_message(): string
{
    return 'Enter a phone number, or leave this blank.';
}

function phone_field_label(): string
{
    return 'Phone number (optional)';
}

/**
 * An empty phone is allowed. A supplied number keeps its country code when
 * one was entered, and a national number is stored without adding one.
 */
function contact_phone_for_order(string $submitted): ?string
{
    $trimmed = trim($submitted);
    if ($trimmed === '') {
        return '';
    }
    $normalized = international_phone_normalize($trimmed);
    if ($normalized !== null) {
        return $normalized;
    }
    $compact = preg_replace('/[\s().-]/', '', $trimmed) ?? '';
    if (preg_match('/\A[0-9]{6,15}\z/', $compact) === 1) {
        return $compact;
    }

    return null;
}

function phone_field_hint(): string
{
    return phone_field_message();
}

function phone_field_placeholder(): string
{
    return '';
}

function phone_field_error(): string
{
    return phone_field_message();
}

/**
 * Keep an existing stored number unchanged when it is the same phone.
 * Otherwise return the normalized string for a new value.
 */
function international_phone_for_storage(string $submitted, ?string $existing = null): ?string
{
    $normalized = international_phone_normalize($submitted);
    if ($normalized === null) {
        return null;
    }
    if ($existing !== null && international_phone_normalize($existing) === $normalized) {
        return $existing;
    }

    return $normalized;
}

function presented_phone(string $phone): string
{
    $raw = clean_text($phone, 40);
    $normalized = international_phone_normalize($raw);
    if ($normalized !== null) {
        return $normalized;
    }

    return clean_text($raw, 30);
}

function pharmacy_contact_defaults(): array
{
    return [
        'phone' => '+211 912 000 000',
        'address' => 'Munuki, Juba, South Sudan',
        'hours' => 'Mon-Sat 08:00-20:00, Sun 09:00-14:00',
    ];
}

function pharmacy_contact(): array
{
    $defaults = pharmacy_contact_defaults();
    try {
        return [
            'phone' => (string) setting('pharmacy_phone', $defaults['phone']),
            'address' => (string) setting('pharmacy_address', $defaults['address']),
            'hours' => (string) setting('pharmacy_hours', $defaults['hours']),
        ];
    } catch (PDOException) {
        return $defaults;
    }
}

function setting(string $key, ?string $default = null): ?string
{
    if (!isset($GLOBALS['panda_settings']) || !is_array($GLOBALS['panda_settings'])) {
        $GLOBALS['panda_settings'] = [];
        $statement = db()->query('SELECT setting_key, setting_value FROM settings');
        foreach ($statement as $row) {
            $GLOBALS['panda_settings'][(string) $row['setting_key']] = (string) $row['setting_value'];
        }
    }

    return $GLOBALS['panda_settings'][$key] ?? $default;
}

function save_setting(string $key, string $value): void
{
    $statement = db()->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (:setting_key, :setting_value)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $statement->bindValue(':setting_key', $key);
    $statement->bindValue(':setting_value', $value);
    $statement->execute();
    unset($GLOBALS['panda_settings']);
}

function save_ghs_delivery_fee(string $raw): array
{
    $amount = parse_money_amount($raw, true);
    if ($amount === null) {
        return ['ok' => false, 'error' => 'Enter a delivery fee in GH₵, such as 15.00. Use 0.00 for free delivery.'];
    }
    if (setting('delivery_fee_archived_ssp', '') === '') {
        save_setting('delivery_fee_archived_ssp', (string) setting('delivery_fee', '0.00'));
    }
    save_setting('delivery_fee', $amount);
    save_setting('delivery_fee_currency', 'GHS');

    return ['ok' => true, 'message' => 'The delivery fee is now ' . format_money($amount, 'GHS') . '.'];
}
