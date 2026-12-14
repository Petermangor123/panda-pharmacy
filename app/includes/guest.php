<?php

declare(strict_types=1);

const GUEST_ACCESS_DAYS = 90;
const GUEST_LOOKUP_LIMIT = 5;
const GUEST_LOOKUP_ORDER_LIMIT = 20;
const GUEST_LOOKUP_WINDOW = 900;
const GUEST_ACCESS_CODE_YEAR = '2026';
const GUEST_ACCESS_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

function guest_checkout_ready(?PDO $pdo = null): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $pdo ??= db();
        $ready = guest_column_nullable($pdo, 'orders', 'user_id')
            && guest_column_exists($pdo, 'orders', 'guest_name')
            && guest_column_nullable($pdo, 'prescriptions', 'uploaded_by')
            && guest_table_exists($pdo, 'guest_order_access')
            && guest_table_exists($pdo, 'guest_lookup_attempts');
    } catch (Throwable) {
        $ready = false;
    }

    return $ready;
}

function guest_column_exists(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    $statement->execute(['table_name' => panda_table_name($table), 'column_name' => $column]);

    return (int) $statement->fetchColumn() === 1;
}

function guest_column_nullable(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    $statement->execute(['table_name' => panda_table_name($table), 'column_name' => $column]);
    $nullable = $statement->fetchColumn();

    return $nullable === 'YES';
}

function guest_table_exists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $statement->execute(['table_name' => panda_table_name($table)]);

    return (int) $statement->fetchColumn() === 1;
}

function order_customer_join(): string
{
    if (!guest_checkout_ready()) {
        return 'INNER JOIN ' . panda_table('users') . ' u ON u.user_id = o.user_id';
    }

    return 'LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = o.user_id';
}

function order_customer_name_sql(): string
{
    if (!guest_checkout_ready()) {
        return 'u.full_name';
    }

    return 'COALESCE(u.full_name, o.guest_name)';
}

function order_account_label(array $order): string
{
    $name = trim((string) ($order['full_name'] ?? ''));
    if ($name === '') {
        $name = 'Guest';
    }
    $email = trim((string) ($order['email'] ?? ''));
    if ($email === '') {
        return $name . ' (guest checkout)';
    }

    return $name . ' (' . $email . ')';
}

function guest_person_name(mixed $value): ?string
{
    $name = clean_text($value, 150);
    if ($name === '' || mb_strlen($name) < 2 || preg_match("/^[\\p{L}\\s.'-]+$/u", $name) !== 1) {
        return null;
    }

    return $name;
}

function guest_email_value(mixed $value): ?string
{
    $email = strtolower(trim(clean_text($value, 190)));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    if (str_ends_with($email, '.test') || str_contains($email, 'panda-pharmacy.test')) {
        return null;
    }

    return $email;
}

function guest_normalize_ref(string $value): string
{
    $value = strtoupper(trim($value));
    $value = preg_replace('/^PP-?/', '', $value) ?? '';
    if (preg_match('/^\d{1,12}$/', $value) !== 1) {
        return '';
    }
    $number = (int) ltrim($value, '0');
    if ($number < 1) {
        return '';
    }
    if ($number < 10000) {
        return str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    return (string) $number;
}

function guest_access_pepper(): string
{
    $pepper = strtolower(trim((string) config('app.guest_access_pepper', '')));
    if (preg_match('/\A[a-f0-9]{64}\z/', $pepper) !== 1) {
        throw new RuntimeException('Guest access codes are not configured.');
    }

    return $pepper;
}

function guest_access_canonical(string $token): ?string
{
    $compact = preg_replace('/\s+/', '', trim($token)) ?? '';
    if (preg_match('/\A[a-f0-9]{64}\z/i', $compact) === 1) {
        return strtolower($compact);
    }

    $folded = strtoupper(str_replace('-', '', $compact));
    $pattern = '/\APANDA[' . GUEST_ACCESS_ALPHABET . ']{4}' . GUEST_ACCESS_CODE_YEAR . '\z/';
    if (preg_match($pattern, $folded) === 1) {
        return 'PANDA-' . substr($folded, 5, 4) . '-' . GUEST_ACCESS_CODE_YEAR;
    }

    return null;
}

function guest_access_token_hash(string $canonical): string
{
    if (preg_match('/\A[a-f0-9]{64}\z/', $canonical) === 1) {
        return hash('sha256', $canonical);
    }

    return hash_hmac('sha256', $canonical, guest_access_pepper());
}

function guest_access_new_code(): string
{
    $alphabet = GUEST_ACCESS_ALPHABET;
    $last = strlen($alphabet) - 1;
    $chars = '';
    for ($index = 0; $index < 4; $index++) {
        $chars .= $alphabet[random_int(0, $last)];
    }

    return 'PANDA-' . $chars . '-' . GUEST_ACCESS_CODE_YEAR;
}

function guest_access_issue(PDO $pdo, int $orderId): string
{
    $expires = (new DateTimeImmutable('+' . GUEST_ACCESS_DAYS . ' days'))->format('Y-m-d H:i:s');
    $statement = $pdo->prepare(
        'INSERT INTO ' . panda_table('guest_order_access') . ' (order_id, token_hash, expires_at)
         VALUES (:order_id, :token_hash, :expires_at)'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':expires_at', $expires);
    $taken = $pdo->prepare(
        'SELECT order_id FROM ' . panda_table('guest_order_access') . ' WHERE token_hash = :token_hash LIMIT 1'
    );

    for ($attempt = 0; $attempt < 12; $attempt++) {
        $token = guest_access_new_code();
        $hash = guest_access_token_hash($token);
        $taken->bindValue(':token_hash', $hash);
        $taken->execute();
        if ($taken->fetch() !== false) {
            continue;
        }
        $statement->bindValue(':token_hash', $hash);
        try {
            $statement->execute();

            return $token;
        } catch (PDOException $exception) {
            $message = $exception->getMessage();
            if (!str_contains($message, '1062') && !str_contains($message, 'uq_guest_access_hash')) {
                throw $exception;
            }
        }
    }

    throw new RuntimeException('An access code could not be created.');
}

function guest_lookup_key(): string
{
    return hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function guest_lookup_subject(string $orderRef): ?string
{
    $ref = guest_normalize_ref($orderRef);
    if ($ref === '') {
        return null;
    }

    return hash('sha256', 'guest-order|' . $ref);
}

function guest_lookup_subject_ready(?PDO $pdo = null): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $pdo ??= db();
        $ready = guest_column_exists($pdo, 'guest_lookup_attempts', 'subject_hash');
    } catch (Throwable) {
        $ready = false;
    }

    return $ready;
}

function guest_lookup_is_limited(string $orderRef = ''): bool
{
    if (!guest_checkout_ready()) {
        return false;
    }
    $pdo = db();
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('guest_lookup_attempts') . '
         WHERE ip_hash = :ip_hash AND attempted_at > (NOW() - INTERVAL ' . GUEST_LOOKUP_WINDOW . ' SECOND)'
    );
    $statement->bindValue(':ip_hash', guest_lookup_key());
    $statement->execute();
    if ((int) $statement->fetchColumn() >= GUEST_LOOKUP_LIMIT) {
        return true;
    }

    $subject = guest_lookup_subject($orderRef);
    if ($subject === null || !guest_lookup_subject_ready($pdo)) {
        return false;
    }
    $orderAttempts = $pdo->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('guest_lookup_attempts') . '
         WHERE subject_hash = :subject_hash AND attempted_at > (NOW() - INTERVAL ' . GUEST_LOOKUP_WINDOW . ' SECOND)'
    );
    $orderAttempts->bindValue(':subject_hash', $subject);
    $orderAttempts->execute();

    return (int) $orderAttempts->fetchColumn() >= GUEST_LOOKUP_ORDER_LIMIT;
}

function guest_lookup_fail(string $orderRef = ''): void
{
    if (!guest_checkout_ready()) {
        return;
    }
    $pdo = db();
    $pdo->prepare(
        'DELETE FROM ' . panda_table('guest_lookup_attempts') . ' WHERE attempted_at < (NOW() - INTERVAL 1 DAY)'
    )->execute();
    $subject = guest_lookup_subject_ready($pdo) ? guest_lookup_subject($orderRef) : null;
    if (guest_lookup_subject_ready($pdo)) {
        $statement = $pdo->prepare(
            'INSERT INTO ' . panda_table('guest_lookup_attempts') . ' (ip_hash, subject_hash, attempted_at)
             VALUES (:ip_hash, :subject_hash, NOW())'
        );
        if ($subject === null) {
            $statement->bindValue(':subject_hash', null, PDO::PARAM_NULL);
        } else {
            $statement->bindValue(':subject_hash', $subject);
        }
    } else {
        $statement = $pdo->prepare(
            'INSERT INTO ' . panda_table('guest_lookup_attempts') . ' (ip_hash, attempted_at) VALUES (:ip_hash, NOW())'
        );
    }
    $statement->bindValue(':ip_hash', guest_lookup_key());
    $statement->execute();
}

function guest_lookup_clear(): void
{
    if (!guest_checkout_ready()) {
        return;
    }
    $statement = db()->prepare('DELETE FROM ' . panda_table('guest_lookup_attempts') . ' WHERE ip_hash = :ip_hash');
    $statement->bindValue(':ip_hash', guest_lookup_key());
    $statement->execute();
}

/**
 * Match an order reference and access code. The code is hashed before it is compared.
 * A mismatch and an expired code return the same result.
 *
 * @return array{ok: bool, error?: string, order_id?: int}
 */
function guest_access_redeem(string $orderRef, string $token): array
{
    if (!guest_checkout_ready()) {
        return ['ok' => false, 'error' => 'Order tracking is not available yet.'];
    }
    $ref = guest_normalize_ref($orderRef);
    if (guest_lookup_is_limited($ref)) {
        return ['ok' => false, 'error' => 'Too many attempts. Wait 15 minutes and try again.'];
    }

    $canonical = guest_access_canonical($token);
    if ($ref === '' || $canonical === null) {
        guest_lookup_fail($ref);

        return ['ok' => false, 'error' => 'Those order details were not found.'];
    }

    $statement = db()->prepare(
        'SELECT o.order_id
         FROM ' . panda_table('guest_order_access') . ' a
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = a.order_id
         WHERE a.token_hash = :token_hash
           AND o.order_ref = :order_ref
           AND o.user_id IS NULL
           AND a.expires_at > NOW()'
    );
    $statement->bindValue(':token_hash', guest_access_token_hash($canonical));
    $statement->bindValue(':order_ref', $ref);
    $statement->execute();
    $orderId = $statement->fetchColumn();
    if ($orderId === false) {
        guest_lookup_fail($ref);

        return ['ok' => false, 'error' => 'Those order details were not found.'];
    }

    guest_lookup_clear();
    guest_grant((int) $orderId);

    return ['ok' => true, 'order_id' => (int) $orderId];
}

function guest_grant(int $orderId): void
{
    if ($orderId < 1) {
        return;
    }
    $_SESSION['guest_grant'] = [
        'order_id' => $orderId,
        'until' => time() + 1800,
    ];
}

function guest_granted_order_id(): int
{
    $grant = $_SESSION['guest_grant'] ?? null;
    if (!is_array($grant)) {
        return 0;
    }
    $orderId = (int) ($grant['order_id'] ?? 0);
    $until = (int) ($grant['until'] ?? 0);
    if ($orderId < 1 || $until < time()) {
        unset($_SESSION['guest_grant']);

        return 0;
    }
    $_SESSION['guest_grant']['until'] = time() + 1800;

    return $orderId;
}

function guest_remember_code(int $orderId, string $code): void
{
    $code = guest_access_canonical($code) ?? '';
    if ($orderId < 1 || $code === '') {
        return;
    }

    $saved = $_SESSION['guest_access_codes'] ?? [];
    if (!is_array($saved)) {
        $saved = [];
    }
    $saved[$orderId] = $code;
    $_SESSION['guest_access_codes'] = $saved;

    $dismissed = $_SESSION['guest_code_dismissed'] ?? [];
    if (is_array($dismissed)) {
        unset($dismissed[$orderId]);
        $_SESSION['guest_code_dismissed'] = $dismissed;
    }
}

function guest_saved_code(int $orderId): string
{
    if ($orderId < 1 || guest_granted_order_id() !== $orderId) {
        return '';
    }

    $saved = $_SESSION['guest_access_codes'] ?? [];
    $code = is_array($saved) ? ($saved[$orderId] ?? '') : '';

    return is_string($code) && guest_access_canonical($code) === $code ? $code : '';
}

function guest_code_dismissed(int $orderId): bool
{
    $dismissed = $_SESSION['guest_code_dismissed'] ?? [];

    return $orderId > 0 && is_array($dismissed) && !empty($dismissed[$orderId]);
}

function render_guest_access_card(string $accessCode): void
{
    if (guest_access_canonical($accessCode) !== $accessCode) {
        return;
    }
    ?>
    <section class="access-card" aria-labelledby="access-card-title">
        <h2 id="access-card-title" class="h5">Your order has been placed</h2>
        <p>Save your access code to view and manage your order later without creating an account.</p>
        <p class="access-card-label">Order access code</p>
        <p class="access-card-code" id="access-code-value"><?= e($accessCode) ?></p>
        <button class="btn btn-success access-card-copy" type="button" data-copy-access="access-code-value">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 7V5a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2h-2M5 7h9a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
            Copy access code
        </button>
        <p class="access-card-copied" id="access-code-copied" role="status" hidden>Access code copied.</p>
        <p class="access-card-note">Keep this code with your order number. You will need both to access your order again.</p>
        <form method="post" action="<?= e(url('track.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="hide_code">
            <button class="btn btn-outline-success" type="submit">Continue</button>
        </form>
    </section>
    <?php
}

function guest_hide_code(): void
{
    $orderId = guest_granted_order_id();
    if ($orderId < 1) {
        return;
    }

    $saved = $_SESSION['guest_access_codes'] ?? [];
    if (is_array($saved)) {
        unset($saved[$orderId]);
        $_SESSION['guest_access_codes'] = $saved;
    }

    $dismissed = $_SESSION['guest_code_dismissed'] ?? [];
    if (!is_array($dismissed)) {
        $dismissed = [];
    }
    $dismissed[$orderId] = 1;
    $_SESSION['guest_code_dismissed'] = $dismissed;
}

function guest_order_for_grant(int $orderId): ?array
{
    if ($orderId < 1 || guest_granted_order_id() !== $orderId || !guest_checkout_ready()) {
        return null;
    }
    $statement = db()->prepare(
        'SELECT order_id, user_id, guest_name, order_ref, order_type, fulfilment, delivery_address, contact_phone, note,
                subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status, created_at
         FROM ' . panda_table('orders') . '
         WHERE order_id = :order_id AND user_id IS NULL'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $order = $statement->fetch();

    return $order === false ? null : $order;
}
