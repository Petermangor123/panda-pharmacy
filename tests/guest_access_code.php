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

function cleanup_access_fixtures(): void
{
    $pdo = db();
    $pdo->exec('DELETE FROM ' . panda_table('guest_order_access') . ' WHERE order_id IN (SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref IN (\'990901\', \'990902\', \'990903\'))');
    $pdo->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_ref IN (\'990901\', \'990902\', \'990903\')');
    $subjects = [
        guest_lookup_subject('990901'),
        guest_lookup_subject('990902'),
        guest_lookup_subject('990903'),
    ];
    $deleteAttempts = $pdo->prepare('DELETE FROM ' . panda_table('guest_lookup_attempts') . ' WHERE subject_hash = :subject_hash OR ip_hash = :ip_hash');
    foreach ($subjects as $subject) {
        $deleteAttempts->execute([
            'subject_hash' => $subject,
            'ip_hash' => hash('sha256', '203.0.113.44'),
        ]);
        $deleteAttempts->execute([
            'subject_hash' => $subject,
            'ip_hash' => hash('sha256', '203.0.113.45'),
        ]);
    }
}

$hashesBefore = db()->query('SELECT token_hash FROM ' . panda_table('guest_order_access') . ' ORDER BY order_id')->fetchAll(PDO::FETCH_COLUMN);
$ordersBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();
$stockBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_movements') . '')->fetchColumn();

cleanup_access_fixtures();

$pattern = '/\APANDA-[' . GUEST_ACCESS_ALPHABET . ']{4}-2026\z/';
$issued = [];
for ($index = 0; $index < 80; $index++) {
    $issued[] = guest_access_new_code();
}
$middles = array_map(static fn (string $code): string => substr($code, 6, 4), $issued);
$sorted = $issued;
sort($sorted);
check('new codes use PANDA-XXXX-2026', count(array_filter($issued, static fn (string $code): bool => preg_match($pattern, $code) === 1)) === 80);
check('new codes avoid O, 0, I and 1', count(array_filter($middles, static fn (string $middle): bool => preg_match('/[01OI]/', $middle) === 1)) === 0);
check('new codes are not repeated in a sample', count($issued) === count(array_unique($issued)));
check('new codes are not issued in order', $issued !== $sorted);

$insert = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, guest_name, guest_email, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
     ) VALUES (
        NULL, :guest_name, :guest_email, :order_ref, \'customer\', \'collection\', \'+211912345678\',
        \'15.00\', \'0.00\', \'15.00\', \'GHS\', \'paystack\', \'pending\', \'awaiting_payment\'
     )'
);
$insert->execute([
    'guest_name' => 'Access Code Guest',
    'guest_email' => 'access-code@example.com',
    'order_ref' => '990901',
]);
$newOrderId = (int) db()->lastInsertId();
$insert->execute([
    'guest_name' => 'Legacy Access Guest',
    'guest_email' => 'legacy-access@example.com',
    'order_ref' => '990902',
]);
$legacyOrderId = (int) db()->lastInsertId();

$code = guest_access_issue(db(), $newOrderId);
$second = guest_access_issue(db(), $legacyOrderId);
$legacyOrderIdForCode = $legacyOrderId;
$legacyPlain = bin2hex(random_bytes(32));
db()->prepare('DELETE FROM ' . panda_table('guest_order_access') . ' WHERE order_id = :order_id')->execute(['order_id' => $legacyOrderIdForCode]);
db()->prepare(
    'INSERT INTO ' . panda_table('guest_order_access') . ' (order_id, token_hash, expires_at)
     VALUES (:order_id, :token_hash, DATE_ADD(NOW(), INTERVAL 30 DAY))'
)->execute([
    'order_id' => $legacyOrderIdForCode,
    'token_hash' => hash('sha256', $legacyPlain),
]);
$legacyHash = (string) db()->query('SELECT token_hash FROM ' . panda_table('guest_order_access') . ' WHERE order_id = ' . $legacyOrderIdForCode)->fetchColumn();

$stored = (string) db()->query('SELECT token_hash FROM ' . panda_table('guest_order_access') . ' WHERE order_id = ' . $newOrderId)->fetchColumn();
check('a stored code is a hash', $stored === guest_access_token_hash($code) && $stored !== $code && strlen($stored) === 64);
check('two new codes differ', $code !== $second && preg_match($pattern, $code) === 1 && preg_match($pattern, $second) === 1);
check('a code is not the order number', !str_contains($code, '990901') && substr($code, 6, 4) !== '9909');

$_SERVER['REMOTE_ADDR'] = '203.0.113.44';
$opened = guest_access_redeem('990901', strtolower($code));
check('the order opens with its access code', ($opened['ok'] ?? false) === true && ($opened['order_id'] ?? 0) === $newOrderId);
$spaced = guest_access_redeem('PP-990901', 'panda ' . substr($code, 6, 4) . ' 2026');
check('spaces and lowercase still match', ($spaced['ok'] ?? false) === true);
$wrong = guest_access_redeem('990901', 'PANDA-ZZZZ-2026');
check('a wrong code does not open the order', ($wrong['ok'] ?? false) === false && ($wrong['error'] ?? '') === 'Those order details were not found.');
$confusing = guest_access_canonical('PANDA-O0I1-2026');
check('confusing characters are not a valid code', $confusing === null);
$legacyOpen = guest_access_redeem('990902', strtoupper($legacyPlain));
check('an older 64-character code still opens its order', ($legacyOpen['ok'] ?? false) === true && ($legacyOpen['order_id'] ?? 0) === $legacyOrderIdForCode);
$legacyHashAfter = (string) db()->query('SELECT token_hash FROM ' . panda_table('guest_order_access') . ' WHERE order_id = ' . $legacyOrderIdForCode)->fetchColumn();
check('the older code was not replaced', $legacyHashAfter === $legacyHash && $legacyHash === hash('sha256', $legacyPlain));

$decoy = 'PANDA-B5Q8-2026';
if ($decoy === $code || $decoy === $second) {
    $decoy = 'PANDA-R9X2-2026';
}
for ($attempt = 0; $attempt < GUEST_LOOKUP_LIMIT; $attempt++) {
    guest_access_redeem('990901', $decoy);
}
$limited = guest_access_redeem('990901', $code);
check('repeated attempts from one network are limited', ($limited['ok'] ?? true) === false && str_contains((string) ($limited['error'] ?? ''), 'Too many attempts'));

$_SERVER['REMOTE_ADDR'] = '203.0.113.45';
$subject = (string) guest_lookup_subject('990903');
$insertAttempt = db()->prepare(
    'INSERT INTO ' . panda_table('guest_lookup_attempts') . ' (ip_hash, subject_hash, attempted_at)
     VALUES (:ip_hash, :subject_hash, NOW())'
);
for ($attempt = 0; $attempt < GUEST_LOOKUP_ORDER_LIMIT; $attempt++) {
    $insertAttempt->execute([
        'ip_hash' => hash('sha256', 'order-limit-' . $attempt),
        'subject_hash' => $subject,
    ]);
}
$orderLimited = guest_access_redeem('990903', 'PANDA-K7M4-2026');
check('repeated attempts against one order are limited', ($orderLimited['ok'] ?? true) === false && str_contains((string) ($orderLimited['error'] ?? ''), 'Too many attempts'));

guest_grant($newOrderId);
guest_remember_code($newOrderId, strtolower($code));
check('the remembered code is the original value', guest_saved_code($newOrderId) === $code);
ob_start();
render_guest_access_card($code);
$card = (string) ob_get_clean();
check('the card shows the complete short code', str_contains($card, $code) && str_contains($card, 'Copy access code'));
check('the card does not show a 64-character field', !str_contains($card, $legacyPlain));

cleanup_access_fixtures();
guest_hide_code();

$hashesAfter = db()->query('SELECT token_hash FROM ' . panda_table('guest_order_access') . ' ORDER BY order_id')->fetchAll(PDO::FETCH_COLUMN);
check('existing access codes were not changed', $hashesBefore === $hashesAfter);
check('test orders were removed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn() === $ordersBefore);
check('payments were not changed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn() === $paymentsBefore);
check('stock was not changed', (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_movements') . '')->fetchColumn() === $stockBefore);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
