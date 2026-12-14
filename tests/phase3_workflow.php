<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_phase3_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_phase3_test') . " so the live database is not used.\n");
    exit(1);
}

$phase3Check = getenv('PANDA_PHASE3_CHECK') ?: '';
if ($phase3Check === 'default' || $phase3Check === 'bands') {
    require dirname(__DIR__) . '/app/includes/bootstrap.php';
    if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_phase3_test')) {
        fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
        exit(1);
    }
    $today = new DateTimeImmutable('today');
    $warning = expiry_warning_days();
    $expected = $phase3Check === 'bands' ? 14 : 30;
    $soon = $phase3Check === 'bands' ? 10 : 30;
    $later = $phase3Check === 'bands' ? 20 : 31;
    $ok = $warning === $expected
        && expiry_band($today->modify('+' . $soon . ' days')->format('Y-m-d'), $today) === 'within_30'
        && expiry_band($today->modify('+' . $later . ' days')->format('Y-m-d'), $today) === 'within_60'
        && expiry_band($today->modify('-1 day')->format('Y-m-d'), $today) === 'expired';
    $label = $phase3Check === 'bands'
        ? 'warning period of 14 days changes the first alert'
        : 'missing warning setting defaults to 30 days';
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $label . PHP_EOL;
    exit($ok ? 0 : 1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_phase3_test')) {
    fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
    exit(1);
}

require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_phase3_test'), [
    'emails' => [
        'phase3-admin@example.test',
        'phase3-pharmacist@example.test',
        'phase3-customer@example.test',
        'phase3-other@example.test',
    ],
    'category_names' => ['Phase 3'],
    'product_names' => ['Phase 3 test amoxicillin', 'Phase 3 test amoxicillin 250mg'],
    'setting_keys' => ['expiry_warning_days'],
]);

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

function run_check_process(string $mode): void
{
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['PANDA_DB_NAME'] = panda_isolated_database('panda_pharmacy_phase3_test');
    $env['PANDA_PHASE3_CHECK'] = $mode;
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, __FILE__],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($process)) {
        check($mode . ' expiry check started', false);

        return;
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    echo $output;
    if ($error !== '') {
        fwrite(STDERR, $error);
    }
    if (!preg_match('/^PASS\t/m', (string) $output)) {
        global $failed;
        $failed++;
    }
}

function sellable(int $productId): int
{
    return sellable_stock_for_product($productId);
}

function batch_qty(int $productId, string $code): int
{
    $statement = db()->prepare(
        'SELECT quantity FROM ' . panda_table('product_batches') . ' WHERE product_id = :product_id AND batch_code = :batch_code'
    );
    $statement->execute(['product_id' => $productId, 'batch_code' => $code]);

    return (int) $statement->fetchColumn();
}

function reserve(int $orderId, int $actorId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = deduct_order_stock($pdo, $orderId, $actorId);
        if ($result['ok'] !== true) {
            $pdo->rollBack();

            return $result;
        }
        $pdo->commit();

        return $result;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function make_order(int $userId, string $ref, string $orderStatus, string $paymentStatus, int $productId, int $quantity, string $price): int
{
    $line = number_format((float) $price * $quantity, 2, '.', '');
    $insert = db()->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :order_ref, :order_type, :fulfilment, :contact_phone,
            :subtotal, :delivery_fee, :total, :payment_method, :payment_status, :order_status
         )'
    );
    $insert->execute([
        'user_id' => $userId,
        'order_ref' => $ref,
        'order_type' => 'customer',
        'fulfilment' => 'collection',
        'contact_phone' => '0910000000',
        'subtotal' => $line,
        'delivery_fee' => '0.00',
        'total' => $line,
        'payment_method' => 'cash_on_collection',
        'payment_status' => $paymentStatus,
        'order_status' => $orderStatus,
    ]);
    $orderId = (int) db()->lastInsertId();
    $item = db()->prepare(
        'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
         VALUES (:order_id, :product_id, :quantity, :unit_price, :line_total)'
    );
    $item->execute([
        'order_id' => $orderId,
        'product_id' => $productId,
        'quantity' => $quantity,
        'unit_price' => $price,
        'line_total' => $line,
    ]);

    return $orderId;
}

function add_prescription(int $orderId, int $userId, string $storedName): int
{
    $insert = db()->prepare(
        'INSERT INTO ' . panda_table('prescriptions') . ' (order_id, uploaded_by, file_path, original_name, status)
         VALUES (:order_id, :uploaded_by, :file_path, :original_name, :status)'
    );
    $insert->execute([
        'order_id' => $orderId,
        'uploaded_by' => $userId,
        'file_path' => $storedName,
        'original_name' => 'phase3-test.pdf',
        'status' => 'pending',
    ]);

    return (int) db()->lastInsertId();
}

$historical = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('orders') . " WHERE order_ref IN ('0012', '0014', '0015')")->fetchColumn();
check('test database has no historical orders 0012, 0014, or 0015', $historical === 0);

run_check_process('default');
check('saving 14 days is accepted', save_expiry_warning_days(14));
run_check_process('bands');
check('saving 30 days is accepted', save_expiry_warning_days(30));
check('a warning of 0 days is refused', save_expiry_warning_days(0) === false);
check('a warning above 365 days is refused', save_expiry_warning_days(400) === false);

$hash = password_hash('phase3-test-only', PASSWORD_DEFAULT);
$insertUser = db()->prepare(
    'INSERT INTO ' . panda_table('users') . ' (full_name, email, password_hash, role, status)
     VALUES (:full_name, :email, :password_hash, :role, :status)'
);
$insertUser->execute([
    'full_name' => 'Phase 3 administrator',
    'email' => 'phase3-admin@example.test',
    'password_hash' => $hash,
    'role' => 'admin',
    'status' => 'active',
]);
$adminId = (int) db()->lastInsertId();
$insertUser->execute([
    'full_name' => 'Phase 3 pharmacist',
    'email' => 'phase3-pharmacist@example.test',
    'password_hash' => $hash,
    'role' => 'pharmacist',
    'status' => 'active',
]);
$pharmacistId = (int) db()->lastInsertId();
$insertUser->execute([
    'full_name' => 'Phase 3 customer',
    'email' => 'phase3-customer@example.test',
    'password_hash' => $hash,
    'role' => 'customer',
    'status' => 'active',
]);
$customerId = (int) db()->lastInsertId();
$insertUser->execute([
    'full_name' => 'Phase 3 other customer',
    'email' => 'phase3-other@example.test',
    'password_hash' => $hash,
    'role' => 'customer',
    'status' => 'active',
]);
$otherCustomerId = (int) db()->lastInsertId();

db()->exec("INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Phase 3', 'Temporary category', 1)");
$categoryId = (int) db()->lastInsertId();
$future = (new DateTimeImmutable('today'))->modify('+120 days')->format('Y-m-d');
$soon = (new DateTimeImmutable('today'))->modify('+20 days')->format('Y-m-d');
$created = save_catalog_product($adminId, null, [
    'category_id' => $categoryId,
    'name' => 'Phase 3 test amoxicillin',
    'description' => 'Temporary catalogue item for the phase 3 workflow test.',
    'price' => '1500.00',
    'reorder_level' => 50,
    'requires_prescription' => 1,
    'is_active' => 1,
    'stock_qty' => 8,
    'batch_code' => 'P3OPEN',
    'expiry_date' => $future,
]);
check('administrator can add a product with opening stock', ($created['ok'] ?? false) === true);
$productId = (int) ($created['product_id'] ?? 0);
check('opening batch holds 8 packs', $productId > 0 && batch_qty($productId, 'P3OPEN') === 8 && sellable($productId) === 8);

$edited = save_catalog_product($adminId, $productId, [
    'category_id' => $categoryId,
    'name' => 'Phase 3 test amoxicillin 250mg',
    'description' => 'Updated description for the phase 3 workflow test.',
    'price' => '1600.00',
    'reorder_level' => 50,
    'requires_prescription' => 1,
    'is_active' => 1,
]);
$saved = db()->prepare('SELECT name, price, stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
$saved->execute(['product_id' => $productId]);
$savedRow = $saved->fetch() ?: [];
check(
    'editing the product keeps the shelf quantity',
    ($edited['ok'] ?? false) === true
        && ($savedRow['name'] ?? '') === 'Phase 3 test amoxicillin 250mg'
        && (string) ($savedRow['price'] ?? '') === '1600.00'
        && (int) ($savedRow['stock_qty'] ?? -1) === 8
);

$simpleFields = [
    'category_id' => $categoryId,
    'name' => 'Phase 3 shelf medicine',
    'description' => 'Temporary medicine for a supplier-free stock update.',
    'price' => '12.50',
    'reorder_level' => 5,
    'requires_prescription' => 0,
    'is_active' => 1,
];
$simple = save_catalog_product($pharmacistId, null, $simpleFields + [
    'stock_qty' => 4,
    'batch_code' => 'SHELF-1',
    'expiry_date' => $future,
]);
$simpleId = (int) ($simple['product_id'] ?? 0);
$simpleReceipts = $simpleId > 0
    ? (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_receipts') . ' WHERE product_id = ' . $simpleId)->fetchColumn()
    : 1;
check(
    'a pharmacist can add a medicine and its stock without a supplier',
    ($simple['ok'] ?? false) === true && $simpleId > 0 && sellable($simpleId) === 4 && batch_qty($simpleId, 'SHELF-1') === 4 && $simpleReceipts === 0
);

$shelfOrderId = make_order($customerId, 'P3SHELF', 'awaiting_payment', 'unpaid', $simpleId, 1, '12.50');
$shelfOrderBefore = db()->query('SELECT order_status, payment_status, total FROM ' . panda_table('orders') . ' WHERE order_id = ' . $shelfOrderId)->fetch() ?: [];
$shelfItemBefore = db()->query('SELECT quantity, unit_price, line_total FROM ' . panda_table('order_items') . ' WHERE order_id = ' . $shelfOrderId)->fetch() ?: [];
$raised = save_catalog_product($pharmacistId, $simpleId, $simpleFields + ['stock_qty' => 9]);
$raisedReceipts = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_receipts') . ' WHERE product_id = ' . $simpleId)->fetchColumn();
$shelfOrderAfter = db()->query('SELECT order_status, payment_status, total FROM ' . panda_table('orders') . ' WHERE order_id = ' . $shelfOrderId)->fetch() ?: [];
$shelfItemAfter = db()->query('SELECT quantity, unit_price, line_total FROM ' . panda_table('order_items') . ' WHERE order_id = ' . $shelfOrderId)->fetch() ?: [];
check(
    'a pharmacist can raise the stock quantity without a supplier',
    ($raised['ok'] ?? false) === true && sellable($simpleId) === 9 && batch_qty($simpleId, 'SHELF-1') === 9 && $raisedReceipts === 0
);
check(
    'updating stock does not change an existing order',
    $shelfOrderBefore === $shelfOrderAfter && $shelfItemBefore === $shelfItemAfter
);

$customerStock = save_catalog_product($customerId, $simpleId, $simpleFields + ['stock_qty' => 1]);
check('a customer cannot change the stock quantity', ($customerStock['ok'] ?? true) === false && sellable($simpleId) === 9);

$split = save_catalog_product($pharmacistId, $simpleId, $simpleFields + [
    'stock_qty' => 11,
    'batch_code' => 'SHELF-2',
    'expiry_date' => $future,
]);
check(
    'extra packs can be placed on a new batch without a supplier',
    ($split['ok'] ?? false) === true
        && sellable($simpleId) === 11
        && batch_qty($simpleId, 'SHELF-1') === 9
        && batch_qty($simpleId, 'SHELF-2') === 2
        && (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_receipts') . ' WHERE product_id = ' . $simpleId)->fetchColumn() === 0
);
$ambiguous = save_catalog_product($pharmacistId, $simpleId, $simpleFields + ['stock_qty' => 15]);
check(
    'raising stock across more than one batch requires a batch code',
    ($ambiguous['ok'] ?? true) === false && sellable($simpleId) === 11 && batch_qty($simpleId, 'SHELF-1') === 9 && batch_qty($simpleId, 'SHELF-2') === 2
);
$lowered = save_catalog_product($pharmacistId, $simpleId, $simpleFields + ['stock_qty' => 6]);
check(
    'a lower quantity comes off the earliest batch first',
    ($lowered['ok'] ?? false) === true && sellable($simpleId) === 6 && batch_qty($simpleId, 'SHELF-1') === 4 && batch_qty($simpleId, 'SHELF-2') === 2
);

$hiddenShelf = save_catalog_product($pharmacistId, $simpleId, array_replace($simpleFields, ['stock_qty' => 6, 'is_active' => 0]));
check(
    'an inactive medicine is hidden from the shop',
    ($hiddenShelf['ok'] ?? false) === true && find_public_product($simpleId) === null
);
$shownShelf = save_catalog_product($pharmacistId, $simpleId, $simpleFields + ['stock_qty' => 6, 'is_active' => 1]);
$shopIds = array_map(
    static fn (array $row): int => (int) $row['product_id'],
    find_public_products('', 0, 48, 0, 'name', 'all', 'in_stock')['items']
);
$_SESSION['cart'] = [];
$added = cart_add($simpleId, 1);
check(
    'an active medicine with a GH₵ price and stock can be browsed and added to the cart',
    ($shownShelf['ok'] ?? false) === true
        && in_array($simpleId, $shopIds, true)
        && ($added['ok'] ?? false) === true
        && (int) ($_SESSION['cart'][$simpleId] ?? 0) === 1
);
$_SESSION['cart'] = [];

$cleared = save_catalog_product($pharmacistId, $simpleId, $simpleFields + ['stock_qty' => 0, 'is_active' => 1]);
$clearedIds = array_map(
    static fn (array $row): int => (int) $row['product_id'],
    find_public_products('', 0, 48, 0, 'name', 'all', 'in_stock')['items']
);
$refused = cart_add($simpleId, 1);
check(
    'a medicine with no sellable stock is not offered as in stock',
    ($cleared['ok'] ?? false) === true && sellable($simpleId) === 0 && !in_array($simpleId, $clearedIds, true) && ($refused['ok'] ?? true) === false
);

db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, price_currency, stock_qty, reorder_level, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, 25000.00, \'SSP\', 2, 1, 0, 1)'
)->execute([
    'category_id' => $categoryId,
    'name' => 'Phase 3 archived ssp',
    'description' => 'Historical SSP catalogue row that must stay unchanged.',
]);
$sspId = (int) db()->lastInsertId();
$sspBefore = db()->query('SELECT price, price_currency, archived_ssp_price, stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $sspId)->fetch() ?: [];
$sspShop = array_map(
    static fn (array $row): int => (int) $row['product_id'],
    find_public_products('', 0, 48, 0, 'name', 'all', 'in_stock')['items']
);
$sspCart = cart_add($sspId, 1);
$untouched = save_catalog_product($pharmacistId, $simpleId, array_replace($simpleFields, ['stock_qty' => 0, 'is_active' => 0]));
$sspAfter = db()->query('SELECT price, price_currency, archived_ssp_price, stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $sspId)->fetch() ?: [];
check(
    'an SSP catalogue price is not converted or offered as a GH₵ product',
    !in_array($sspId, $sspShop, true)
        && ($sspCart['ok'] ?? true) === false
        && ($untouched['ok'] ?? false) === true
        && $sspBefore === $sspAfter
        && (string) ($sspAfter['price_currency'] ?? '') === 'SSP'
        && (delete_catalog_product($adminId, $sspId)['ok'] ?? false) === true
);
$_SESSION['cart'] = [];

$legacy = save_catalog_product($pharmacistId, null, array_replace($simpleFields, [
    'name' => 'Phase 3 legacy shelf',
    'is_active' => 0,
    'stock_qty' => 0,
]));
$legacyId = (int) ($legacy['product_id'] ?? 0);
db()->prepare(
    'INSERT INTO ' . panda_table('product_batches') . ' (product_id, batch_code, expiry_date, quantity) VALUES (:product_id, \'UNRECORDED\', NULL, 3)'
)->execute(['product_id' => $legacyId]);
$legacyRaised = save_catalog_product($pharmacistId, $legacyId, array_replace($simpleFields, [
    'name' => 'Phase 3 legacy shelf',
    'is_active' => 0,
    'stock_qty' => 5,
]));
$legacyBatches = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('product_batches') . ' WHERE product_id = ' . $legacyId)->fetchColumn();
check(
    'a single unrecorded batch can be updated without a supplier',
    ($legacy['ok'] ?? false) === true
        && ($legacyRaised['ok'] ?? false) === true
        && sellable($legacyId) === 5
        && batch_qty($legacyId, 'UNRECORDED') === 5
        && $legacyBatches === 1
        && (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_receipts') . ' WHERE product_id = ' . $legacyId)->fetchColumn() === 0
);

$column = save_catalog_product($pharmacistId, null, array_replace($simpleFields, [
    'name' => 'Phase 3 column stock',
    'is_active' => 0,
    'stock_qty' => 0,
]));
$columnId = (int) ($column['product_id'] ?? 0);
db()->prepare('UPDATE ' . panda_table('products') . ' SET stock_qty = 3 WHERE product_id = :product_id')->execute(['product_id' => $columnId]);
$columnRaised = save_catalog_product($pharmacistId, $columnId, array_replace($simpleFields, [
    'name' => 'Phase 3 column stock',
    'is_active' => 0,
    'stock_qty' => 8,
]));
$columnBatches = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('product_batches') . ' WHERE product_id = ' . $columnId)->fetchColumn();
$columnQty = (int) db()->query('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = ' . $columnId)->fetchColumn();
check(
    'stock stored only on the medicine is updated without inventing a batch',
    ($column['ok'] ?? false) === true
        && ($columnRaised['ok'] ?? false) === true
        && $columnQty === 8
        && $columnBatches === 0
        && sellable($columnId) === 8
);

$customerRestock = restock_product($productId, 1, $customerId, 'P3NO', $future);
check('a customer cannot record stock', ($customerRestock['ok'] ?? true) === false && sellable($productId) === 8);
$pharmacistRestock = restock_product($productId, 1, $pharmacistId, 'P3PHARM', $future);
check('a pharmacist can record stock', ($pharmacistRestock['ok'] ?? false) === true && batch_qty($productId, 'P3PHARM') === 1 && sellable($productId) === 9);
check('a negative restock is refused', (restock_product($productId, -1, $adminId, 'P3NEG', $future)['ok'] ?? true) === false);

$adminRestock = restock_product($productId, 2, $adminId, 'P3ADD', $soon);
check('an administrator can add a dated batch', ($adminRestock['ok'] ?? false) === true && batch_qty($productId, 'P3ADD') === 2 && sellable($productId) === 11);

$yesterday = (new DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');
$expired = db()->prepare(
    'INSERT INTO ' . panda_table('product_batches') . ' (product_id, batch_code, expiry_date, quantity)
     VALUES (:product_id, :batch_code, :expiry_date, 7)'
);
$expired->execute([
    'product_id' => $productId,
    'batch_code' => 'P3OLD',
    'expiry_date' => $yesterday,
]);
check('expired packs stay out of the sellable quantity', batch_qty($productId, 'P3OLD') === 7 && sellable($productId) === 11);

$tooMany = make_order($customerId, 'P3OVER', 'awaiting_payment', 'unpaid', $productId, 12, '1600.00');
$over = reserve($tooMany, $customerId);
check(
    'an order cannot take more than the in-date stock',
    ($over['ok'] ?? true) === false && sellable($productId) === 11 && batch_qty($productId, 'P3OLD') === 7
);

db()->beginTransaction();
$negativeBlocked = false;
try {
    db()->prepare('UPDATE ' . panda_table('products') . ' SET stock_qty = :stock_qty WHERE product_id = :product_id')
        ->execute(['stock_qty' => -1, 'product_id' => $productId]);
    $read = db()->prepare('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
    $read->execute(['product_id' => $productId]);
    $negativeBlocked = (int) $read->fetchColumn() >= 0;
} catch (PDOException) {
    $negativeBlocked = true;
}
db()->rollBack();
check('product stock cannot be stored as a negative quantity', $negativeBlocked && sellable($productId) === 11);

$sale = make_order($customerId, 'P3SALE', 'awaiting_payment', 'unpaid', $productId, 3, '1600.00');
$first = reserve($sale, $customerId);
$second = reserve($sale, $pharmacistId);
check('checkout reserves stock once', ($first['ok'] ?? false) === true && ($first['already_reserved'] ?? false) === false && sellable($productId) === 8);
check('reserving the same order again does not deduct again', ($second['already_reserved'] ?? false) === true && sellable($productId) === 8);
$cancelled = apply_order_status($sale, 'cancelled', $pharmacistId, 'Customer cancelled the test order.');
$cancelledAgain = apply_order_status($sale, 'cancelled', $pharmacistId, 'Repeat cancel.');
check('cancelling a reserved order restores stock once', ($cancelled['ok'] ?? false) === true && sellable($productId) === 11);
check('cancelling again does not add stock', ($cancelledAgain['ok'] ?? true) === false && sellable($productId) === 11);

$failedPayment = make_order($customerId, 'P3FAIL', 'awaiting_payment', 'failed', $productId, 2, '1600.00');
check('a failed payment can still reserve only at checkout', (reserve($failedPayment, $customerId)['ok'] ?? false) === true && sellable($productId) === 9);
$confirmFailed = apply_order_status($failedPayment, 'confirmed', $pharmacistId, 'Try to confirm a failed payment.');
check(
    'a failed payment cannot confirm the order or change stock',
    ($confirmFailed['ok'] ?? true) === false && sellable($productId) === 9
);
check(
    'cancelling after a failed payment restores the reservation',
    (apply_order_status($failedPayment, 'cancelled', $pharmacistId, 'Close the failed payment.')['ok'] ?? false) === true
        && sellable($productId) === 11
);

$rejectOrder = make_order($customerId, 'P3RXNO', 'pending_prescription', 'unpaid', $productId, 2, '1600.00');
$rejectId = add_prescription($rejectOrder, $customerId, 'phase3-not-a-stored-file.pdf');
check('stock is reserved while a prescription waits', (reserve($rejectOrder, $customerId)['ok'] ?? false) === true && sellable($productId) === 9);
$shortReason = review_prescription($rejectId, 'reject', 'no', $pharmacistId);
$customerDecision = review_prescription($rejectId, 'approve', '', $customerId);
$adminDecision = review_prescription($rejectId, 'approve', '', $adminId);
check('a rejection needs a reason', ($shortReason['ok'] ?? true) === false && sellable($productId) === 9);
check('a customer cannot approve a prescription', ($customerDecision['ok'] ?? true) === false && sellable($productId) === 9);
check('an administrator cannot approve a prescription', ($adminDecision['ok'] ?? true) === false && sellable($productId) === 9);
$rejected = review_prescription($rejectId, 'reject', 'The prescription is not readable.', $pharmacistId);
$rejectStatus = db()->prepare('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = :order_id');
$rejectStatus->execute(['order_id' => $rejectOrder]);
$rejectNote = db()->prepare('SELECT status, review_note FROM ' . panda_table('prescriptions') . ' WHERE prescription_id = :prescription_id');
$rejectNote->execute(['prescription_id' => $rejectId]);
$rejectRow = $rejectNote->fetch() ?: [];
check(
    'a pharmacist rejection returns the reserved stock and records the reason',
    ($rejected['ok'] ?? false) === true
        && (string) $rejectStatus->fetchColumn() === 'rejected'
        && ($rejectRow['status'] ?? '') === 'rejected'
        && ($rejectRow['review_note'] ?? '') === 'The prescription is not readable.'
        && sellable($productId) === 11
);

$approveOrder = make_order($customerId, 'P3RXOK', 'pending_prescription', 'unpaid', $productId, 2, '1600.00');
$approveId = add_prescription($approveOrder, $customerId, 'phase3-not-a-stored-file.pdf');
check('the approved order reserves stock before review', (reserve($approveOrder, $customerId)['ok'] ?? false) === true && sellable($productId) === 9);
$approved = review_prescription($approveId, 'approve', '', $pharmacistId);
$approveStatus = db()->prepare('SELECT order_status, payment_status FROM ' . panda_table('orders') . ' WHERE order_id = :order_id');
$approveStatus->execute(['order_id' => $approveOrder]);
$approveRow = $approveStatus->fetch() ?: [];
$confirmUnpaid = apply_order_status($approveOrder, 'confirmed', $pharmacistId, 'Try to dispense before payment.');
check(
    'approval keeps the reservation and waits for payment',
    ($approved['ok'] ?? false) === true
        && ($approveRow['order_status'] ?? '') === 'awaiting_payment'
        && ($approveRow['payment_status'] ?? '') === 'unpaid'
        && ($confirmUnpaid['ok'] ?? true) === false
        && sellable($productId) === 9
);

$dispensed = make_order($customerId, 'P3DONE', 'awaiting_payment', 'unpaid', $productId, 1, '1600.00');
check('a dispensed order keeps its stock deduction', (reserve($dispensed, $customerId)['ok'] ?? false) === true && sellable($productId) === 8);
db()->prepare("UPDATE " . panda_table('orders') . " SET order_status = 'completed', payment_status = 'paid' WHERE order_id = :order_id")
    ->execute(['order_id' => $dispensed]);
$restoreCompleted = apply_order_status($dispensed, 'cancelled', $pharmacistId, 'Try to reverse a completed sale.');
check(
    'a completed sale cannot be cancelled or restocked from the order screen',
    ($restoreCompleted['ok'] ?? true) === false && sellable($productId) === 8 && batch_qty($productId, 'P3OLD') === 7
);

$movement = db()->prepare(
    "SELECT reason, COUNT(*) AS total FROM " . panda_table('stock_movements') . " WHERE product_id = :product_id GROUP BY reason"
);
$movement->execute(['product_id' => $productId]);
$movements = [];
foreach ($movement as $row) {
    $movements[(string) $row['reason']] = (int) $row['total'];
}
check(
    'stock movements record restocks, reservations, and returns',
    ($movements['restock'] ?? 0) === 3
        && ($movements['order'] ?? 0) >= 4
        && ($movements['return'] ?? 0) === 3
);

$low = array_map(static fn (array $row): int => (int) $row['product_id'], low_stock_rows());
$counts = prescription_status_counts();
$register = admin_register_counts();
$recentRefs = array_map(static fn (array $row): string => (string) $row['order_ref'], recent_orders(20));
$approaching = (new DateTimeImmutable('today'))->modify('+15 days')->format('Y-m-d');
db()->prepare(
    'INSERT INTO ' . panda_table('product_batches') . ' (product_id, batch_code, expiry_date, quantity)
     VALUES (:product_id, :batch_code, :expiry_date, 4)'
)->execute([
    'product_id' => $productId,
    'batch_code' => 'P3SOON',
    'expiry_date' => $approaching,
]);
$summary = expiry_summary(expiry_batch_rows());
check('the low-stock list includes the product', in_array($productId, $low, true));
check('prescription counts show one approval and one rejection', $counts['approved'] === 1 && $counts['rejected'] === 1 && $counts['pending'] === 0);
check('the register counts the active product', $register['products'] === 1);
check('recent orders include the test sale', in_array('P3SALE', $recentRefs, true));
check(
    'the expiry summary shows the expired batch and the approaching batch',
    (int) $summary['expired']['quantity'] === 7 && (int) $summary['within_30']['quantity'] === 4
);
check('the stored warning period is 30 days', expiry_warning_days() === 30);
$today = new DateTimeImmutable('today');
check(
    'a 30-day warning keeps the existing 30 and 60 day boundaries',
    expiry_band($today->modify('+30 days')->format('Y-m-d'), $today) === 'within_30'
        && expiry_band($today->modify('+31 days')->format('Y-m-d'), $today) === 'within_60'
);

$storedFile = bin2hex(random_bytes(16)) . '.pdf';
$filePath = prescriptions_directory() . DIRECTORY_SEPARATOR . $storedFile;
$fileReady = false;
try {
    if (!is_dir(prescriptions_directory())) {
        mkdir(prescriptions_directory(), 0775, true);
    }
    $fileReady = file_put_contents($filePath, 'phase3 private file') !== false;
    $privateOrder = make_order($customerId, 'P3FILE', 'pending_prescription', 'unpaid', $productId, 1, '1600.00');
    $privateId = add_prescription($privateOrder, $customerId, $storedFile);
    $owner = prescription_for_download($privateId, ['user_id' => $customerId, 'role' => 'customer']);
    $other = prescription_for_download($privateId, ['user_id' => $otherCustomerId, 'role' => 'customer']);
    $pharmacist = prescription_for_download($privateId, ['user_id' => $pharmacistId, 'role' => 'pharmacist']);
    $traversalId = add_prescription($privateOrder, $customerId, '../windows/win.ini');
    $traversal = prescription_for_download($traversalId, ['user_id' => $customerId, 'role' => 'customer']);
    check('the customer who uploaded the prescription can open it', $fileReady && is_array($owner));
    check('another customer cannot open the prescription', $other === null);
    check('a pharmacist can open the prescription', is_array($pharmacist));
    check('a path outside the prescription folder is refused', $traversal === null);
} finally {
    if (is_file($filePath)) {
        unlink($filePath);
    }
}

echo 'DONE' . "\t" . $failed . " failed checks" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
