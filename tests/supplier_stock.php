<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((string) getenv('PANDA_DB_NAME') !== panda_isolated_database('panda_pharmacy_supplier_test')) {
    fwrite(STDERR, "Refusing to run: set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_supplier_test') . "\n");
    exit(1);
}

require_once dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_supplier_test')) {
    fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
    exit(1);
}

require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_supplier_test'), [
    'emails' => [
        'supply-admin@example.test',
        'supply-pharmacist@example.test',
        'supply-suspended@example.test',
        'supply-customer@example.test',
        'supply-clinic@example.test',
    ],
    'category_names' => ['Supply'],
    'product_names' => ['Paracetamol 500mg', 'Amoxicillin 250mg'],
    'supplier_names' => [
        'ABC Pharmaceuticals',
        'ABC Pharmaceuticals Ltd',
        'Pharmacist Wholesaler',
        'Pharmacist Wholesaler Ltd',
        'Closed Wholesaler',
        'Should Not Exist',
        'Clinic Should Not Exist',
    ],
]);

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

function source_has(string $relative, string $needle): bool
{
    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);

    return is_file($path) && str_contains((string) file_get_contents($path), $needle);
}

function sellable(int $productId): int
{
    return sellable_stock_for_product($productId);
}

function batch_qty(int $productId, string $code): int
{
    $statement = db()->prepare('SELECT quantity FROM ' . panda_table('product_batches') . ' WHERE product_id = :product_id AND batch_code = :batch_code');
    $statement->execute(['product_id' => $productId, 'batch_code' => $code]);

    return (int) $statement->fetchColumn();
}

function receipt_count(int $productId): int
{
    $statement = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('stock_receipts') . ' WHERE product_id = :product_id');
    $statement->execute(['product_id' => $productId]);

    return (int) $statement->fetchColumn();
}

function submission_key(): string
{
    return bin2hex(random_bytes(16));
}

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status) VALUES
     ('Supply Admin', 'supply-admin@example.test', 'hash', 'admin', 'active'),
     ('Supply Pharmacist', 'supply-pharmacist@example.test', 'hash', 'pharmacist', 'active'),
     ('Supply Suspended', 'supply-suspended@example.test', 'hash', 'pharmacist', 'suspended'),
     ('Supply Customer', 'supply-customer@example.test', 'hash', 'customer', 'active'),
     ('Supply Clinic', 'supply-clinic@example.test', 'hash', 'clinic', 'active')"
);
$adminId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'supply-admin@example.test'")->fetchColumn();
$pharmacistId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'supply-pharmacist@example.test'")->fetchColumn();
$suspendedId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'supply-suspended@example.test'")->fetchColumn();
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'supply-customer@example.test'")->fetchColumn();
$clinicId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'supply-clinic@example.test'")->fetchColumn();

$created = save_supplier($adminId, 0, [
    'supplier_name' => 'ABC Pharmaceuticals',
    'contact_person' => 'Amina Lado',
    'phone' => '+211 912 111 222',
    'email' => 'orders@abc.example',
    'address' => 'Juba industrial area',
    'notes' => 'Primary wholesaler',
    'is_active' => '1',
]);
$supplierId = (int) ($created['supplier_id'] ?? 0);
$edited = save_supplier($adminId, $supplierId, [
    'supplier_name' => 'ABC Pharmaceuticals Ltd',
    'contact_person' => 'Amina Lado',
    'phone' => '+211 912 111 222',
    'email' => 'orders@abc.example',
    'address' => 'Juba industrial area',
    'notes' => 'Primary wholesaler',
    'is_active' => '1',
]);
$storedName = (string) db()->query('SELECT supplier_name FROM ' . panda_table('suppliers') . ' WHERE supplier_id = ' . $supplierId)->fetchColumn();
$duplicate = save_supplier($adminId, 0, [
    'supplier_name' => 'abc pharmaceuticals ltd',
    'is_active' => '1',
]);
$pharmacistCreate = save_supplier($pharmacistId, 0, ['supplier_name' => 'Pharmacist Wholesaler', 'is_active' => '1']);
$pharmacistSupplierId = (int) ($pharmacistCreate['supplier_id'] ?? 0);
$pharmacistEdit = save_supplier($pharmacistId, $pharmacistSupplierId, [
    'supplier_name' => 'Pharmacist Wholesaler Ltd',
    'is_active' => '1',
]);
$pharmacistDeactivate = set_supplier_active($pharmacistId, $pharmacistSupplierId, false);
$customerCreate = save_supplier($customerId, 0, ['supplier_name' => 'Should Not Exist', 'is_active' => '1']);
$clinicCreate = save_supplier($clinicId, 0, ['supplier_name' => 'Clinic Should Not Exist', 'is_active' => '1']);
$ghost = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('suppliers') . " WHERE supplier_name IN ('Should Not Exist', 'Clinic Should Not Exist')")->fetchColumn();
$pharmacistStored = (string) db()->query('SELECT supplier_name FROM ' . panda_table('suppliers') . ' WHERE supplier_id = ' . $pharmacistSupplierId)->fetchColumn();
$pharmacistActive = (int) db()->query('SELECT is_active FROM ' . panda_table('suppliers') . ' WHERE supplier_id = ' . $pharmacistSupplierId)->fetchColumn();
check(
    'administrator creates and edits a supplier',
    ($created['ok'] ?? false) === true
        && ($edited['ok'] ?? false) === true
        && $storedName === 'ABC Pharmaceuticals Ltd'
        && ($duplicate['ok'] ?? true) === false
);
check(
    'pharmacist can create, edit, and deactivate a supplier',
    ($pharmacistCreate['ok'] ?? false) === true
        && ($pharmacistEdit['ok'] ?? false) === true
        && ($pharmacistDeactivate['ok'] ?? false) === true
        && $pharmacistStored === 'Pharmacist Wholesaler Ltd'
        && $pharmacistActive === 0
        && $storedName === (string) db()->query('SELECT supplier_name FROM ' . panda_table('suppliers') . ' WHERE supplier_id = ' . $supplierId)->fetchColumn()
);
check(
    'a customer or clinic cannot create a supplier',
    ($customerCreate['ok'] ?? true) === false
        && ($clinicCreate['ok'] ?? true) === false
        && $ghost === 0
);
check(
    'supplier and stock pages are limited to an administrator',
    source_has('public/admin/suppliers.php', "require_role('admin')")
        && !source_has('public/admin/suppliers.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/stock.php', "require_role('admin')")
        && !source_has('public/admin/stock.php', "require_role('admin', 'pharmacist')")
        && !source_has('app/includes/pharmacist_nav.php', '/admin/suppliers.php')
        && !source_has('app/includes/pharmacist_nav.php', '/admin/stock.php')
        && !source_has('app/includes/pharmacist_nav.php', 'pharmacist/receiving.php')
        && source_has('public/pharmacist/receiving.php', 'render_forbidden(')
        && !source_has('public/pharmacist/receiving.php', "require_role('pharmacist')")
        && !source_has('public/pharmacist/receiving.php', 'Receive stock')
        && source_has('public/pharmacist/adjustments.php', "require_role('pharmacist')")
        && source_has('public/admin/products.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/product_form.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/users.php', "require_role('admin')")
        && !source_has('public/admin/users.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/clinics.php', "require_role('admin')")
        && !source_has('public/admin/clinics.php', "require_role('admin', 'pharmacist')")
);

db()->exec("INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Supply', 'Test category', 1)");
$categoryId = (int) db()->lastInsertId();
$product = save_catalog_product($adminId, null, [
    'category_id' => $categoryId,
    'name' => 'Paracetamol 500mg',
    'description' => 'Temporary product for the supplier stock test.',
    'price' => '3500.00',
    'reorder_level' => 5,
    'requires_prescription' => 0,
    'is_active' => 1,
    'image_path' => null,
    'stock_qty' => 0,
]);
$productId = (int) ($product['product_id'] ?? 0);
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$expiry = (new DateTimeImmutable('today'))->modify('+400 days')->format('Y-m-d');
$receiptInput = [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'PARA-2026-001',
    'quantity' => '100',
    'received_on' => $today,
    'expiry_date' => $expiry,
];
$firstKey = submission_key();
$adminReceipt = record_stock_receipt($adminId, $receiptInput, $firstKey);
$secondInput = $receiptInput;
$secondInput['quantity'] = '50';
$secondInput['received_on'] = $today;
$secondKey = submission_key();
$secondReceipt = record_stock_receipt($adminId, $secondInput, $secondKey);
$pharmacistReceipt = record_stock_receipt($pharmacistId, [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'PHARM-BLOCKED',
    'quantity' => '10',
    'received_on' => $today,
    'expiry_date' => $expiry,
], submission_key());
$receipts = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('stock_receipts') . ' WHERE batch_id = (SELECT batch_id FROM ' . panda_table('product_batches') . ' WHERE batch_code = \'PARA-2026-001\')')->fetchColumn();
$receivedOn = db()->query(
    'SELECT GROUP_CONCAT(received_on ORDER BY receipt_id SEPARATOR \',\') FROM ' . panda_table('stock_receipts') . ' WHERE product_id = ' . $productId
)->fetchColumn();
check(
    'administrator receives stock',
    ($adminReceipt['ok'] ?? false) === true
        && ($secondReceipt['ok'] ?? false) === true
        && batch_qty($productId, 'PARA-2026-001') === 150
);
check(
    'a pharmacist cannot record a supplier delivery',
    ($pharmacistReceipt['ok'] ?? true) === false
        && sellable($productId) === 150
        && batch_qty($productId, 'PHARM-BLOCKED') === 0
);
check('each delivery keeps its own receipt', $receipts === 2 && batch_qty($productId, 'PARA-2026-001') === 150 && substr_count((string) $receivedOn, $today) === 2);
$conflict = record_stock_receipt($adminId, [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'PARA-2026-001',
    'quantity' => '5',
    'received_on' => $today,
    'expiry_date' => (new DateTimeImmutable('today'))->modify('+30 days')->format('Y-m-d'),
], submission_key());
check(
    'a conflicting expiry date is rejected and stock stays unchanged',
    ($conflict['ok'] ?? true) === false && batch_qty($productId, 'PARA-2026-001') === 150 && receipt_count($productId) === 2
);

$clinicReceipt = record_stock_receipt($clinicId, $receiptInput, submission_key());
$customerReceipt = record_stock_receipt($customerId, $receiptInput, submission_key());
$suspendedReceipt = record_stock_receipt($suspendedId, $receiptInput, submission_key());
check(
    'a clinic, a customer, and a suspended pharmacist cannot receive stock',
    ($clinicReceipt['ok'] ?? true) === false
        && ($customerReceipt['ok'] ?? true) === false
        && ($suspendedReceipt['ok'] ?? true) === false
        && batch_qty($productId, 'PARA-2026-001') === 150
);

$replay = record_stock_receipt($adminId, [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'PARA-2026-001',
    'quantity' => '100',
    'received_on' => $today,
    'expiry_date' => $expiry,
], $firstKey);
check(
    'repeating the same submission does not add the quantity again',
    ($replay['ok'] ?? false) === true
        && ($replay['replay'] ?? false) === true
        && batch_qty($productId, 'PARA-2026-001') === 150
        && receipt_count($productId) === 2
);

$pdo = db();
$beforeRollback = sellable($productId);
$pdo->beginTransaction();
$rolled = receive_product_batch($pdo, $productId, 'ROLL-BACK', $expiry, 9, $adminId);
$pdo->rollBack();
check(
    'a failed transaction does not keep the added quantity',
    ($rolled['ok'] ?? false) === true && sellable($productId) === $beforeRollback && batch_qty($productId, 'ROLL-BACK') === 0
);

$inactive = save_supplier($adminId, 0, ['supplier_name' => 'Closed Wholesaler', 'is_active' => '1']);
$inactiveId = (int) ($inactive['supplier_id'] ?? 0);
$turnedOff = set_supplier_active($adminId, $inactiveId, false);
$blockedInactive = record_stock_receipt($adminId, [
    'product_id' => $productId,
    'supplier_id' => $inactiveId,
    'batch_code' => 'CLOSED-1',
    'quantity' => '4',
    'received_on' => $today,
    'expiry_date' => $expiry,
], submission_key());
$stillNamed = (string) db()->query('SELECT supplier_name FROM ' . panda_table('suppliers') . ' WHERE supplier_id = ' . $supplierId)->fetchColumn();
$deleteBlocked = delete_supplier($adminId, $supplierId);
$customerDelete = delete_supplier($customerId, $inactiveId);
$pharmacistDelete = delete_supplier($pharmacistId, $inactiveId);
check(
    'an inactive supplier cannot be used for a new receipt and a referenced supplier cannot be deleted',
    ($turnedOff['ok'] ?? false) === true
        && ($blockedInactive['ok'] ?? true) === false
        && ($deleteBlocked['ok'] ?? true) === false
        && ($customerDelete['ok'] ?? true) === false
        && ($pharmacistDelete['ok'] ?? false) === true
        && $stillNamed === 'ABC Pharmaceuticals Ltd'
        && batch_qty($productId, 'CLOSED-1') === 0
);

$pastReceived = (new DateTimeImmutable('today'))->modify('-20 days')->format('Y-m-d');
$pastExpiry = (new DateTimeImmutable('today'))->modify('-2 days')->format('Y-m-d');
$expiredReceipt = record_stock_receipt($adminId, [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'PARA-OLD',
    'quantity' => '8',
    'received_on' => $pastReceived,
    'expiry_date' => $pastExpiry,
], submission_key());
check(
    'expired packs stay out of the sellable quantity',
    ($expiredReceipt['ok'] ?? false) === true
        && batch_qty($productId, 'PARA-OLD') === 8
        && sellable($productId) === 150
);

$futureReceived = record_stock_receipt($adminId, [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'FUTURE-1',
    'quantity' => '1',
    'received_on' => (new DateTimeImmutable('today'))->modify('+1 day')->format('Y-m-d'),
    'expiry_date' => $expiry,
], submission_key());
$earlyExpiry = record_stock_receipt($adminId, [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'EARLY-1',
    'quantity' => '1',
    'received_on' => $today,
    'expiry_date' => $pastExpiry,
], submission_key());
check(
    'a future received date and an expiry before receipt are refused',
    ($futureReceived['ok'] ?? true) === false && ($earlyExpiry['ok'] ?? true) === false && sellable($productId) === 150
);

$soon = (new DateTimeImmutable('today'))->modify('+15 days')->format('Y-m-d');
$later = (new DateTimeImmutable('today'))->modify('+90 days')->format('Y-m-d');
$fefoProduct = save_catalog_product($adminId, null, [
    'category_id' => $categoryId,
    'name' => 'Amoxicillin 250mg',
    'description' => 'Temporary product for shared stock and FEFO.',
    'price' => '8000.00',
    'reorder_level' => 2,
    'requires_prescription' => 1,
    'is_active' => 1,
    'image_path' => null,
    'stock_qty' => 0,
]);
$fefoId = (int) ($fefoProduct['product_id'] ?? 0);
record_stock_receipt($adminId, [
    'product_id' => $fefoId,
    'supplier_id' => $supplierId,
    'batch_code' => 'SOON-1',
    'quantity' => '2',
    'received_on' => $today,
    'expiry_date' => $soon,
], submission_key());
record_stock_receipt($adminId, [
    'product_id' => $fefoId,
    'supplier_id' => $supplierId,
    'batch_code' => 'LATER-1',
    'quantity' => '5',
    'received_on' => $today,
    'expiry_date' => $later,
], submission_key());
$soonBefore = batch_qty($fefoId, 'SOON-1');
$laterBefore = batch_qty($fefoId, 'LATER-1');

$makeOrder = static function (int $userId, string $ref, string $type) use ($fefoId): int {
    $insert = db()->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :order_ref, :order_type, \'collection\', \'0910000000\',
            \'8000.00\', \'0.00\', \'8000.00\', \'cash_on_collection\', \'unpaid\', \'confirmed\'
         )'
    );
    $insert->execute(['user_id' => $userId, 'order_ref' => $ref, 'order_type' => $type]);
    $orderId = (int) db()->lastInsertId();
    $item = db()->prepare(
        'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
         VALUES (:order_id, :product_id, 1, \'8000.00\', \'8000.00\')'
    );
    $item->execute(['order_id' => $orderId, 'product_id' => $fefoId]);

    return $orderId;
};
$reserve = static function (int $orderId, int $actorId): array {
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
};
$fefoOrder = $makeOrder($customerId, 'SUP-FEFO', 'customer');
db()->prepare('UPDATE ' . panda_table('order_items') . ' SET quantity = 3, line_total = \'24000.00\' WHERE order_id = :order_id')->execute(['order_id' => $fefoOrder]);
db()->prepare('UPDATE ' . panda_table('orders') . ' SET subtotal = \'24000.00\', total = \'24000.00\' WHERE order_id = :order_id')->execute(['order_id' => $fefoOrder]);
$fefoReserved = $reserve($fefoOrder, $pharmacistId);
$customerOrder = $makeOrder($customerId, 'SUP-C1', 'customer');
$clinicOrder = $makeOrder($clinicId, 'SUP-K1', 'clinic_bulk');
check(
    'earliest expiry is used first',
    ($fefoReserved['ok'] ?? false) === true
        && $soonBefore === 2
        && $laterBefore === 5
        && batch_qty($fefoId, 'SOON-1') === 0
        && batch_qty($fefoId, 'LATER-1') === 4
);
$cancelled = apply_order_status($fefoOrder, 'cancelled', $pharmacistId, 'Customer cancelled before supply.');
check(
    'cancellation puts the packs back on the original batches',
    ($cancelled['ok'] ?? false) === true
        && batch_qty($fefoId, 'SOON-1') === 2
        && batch_qty($fefoId, 'LATER-1') === 5
);
$customerReserved = $reserve($customerOrder, $customerId);
$clinicReserved = $reserve($clinicOrder, $clinicId);
check(
    'clinic and individual orders draw the same batches',
    ($customerReserved['ok'] ?? false) === true
        && ($clinicReserved['ok'] ?? false) === true
        && batch_qty($fefoId, 'SOON-1') === 0
        && batch_qty($fefoId, 'LATER-1') === 5
        && sellable($fefoId) === 5
);

$oldBatchId = (int) db()->query('SELECT batch_id FROM ' . panda_table('product_batches') . ' WHERE product_id = ' . $productId . ' AND batch_code = \'PARA-OLD\'')->fetchColumn();
$noReason = record_stock_adjustment($pharmacistId, [
    'batch_id' => $oldBatchId,
    'direction' => 'decrease',
    'quantity' => '1',
    'reason' => '',
    'explanation' => 'Packs were crushed in storage.',
], submission_key());
$negative = record_stock_adjustment($pharmacistId, [
    'batch_id' => $oldBatchId,
    'direction' => 'decrease',
    'quantity' => '20',
    'reason' => 'damaged',
    'explanation' => 'More packs than the batch holds.',
], submission_key());
check(
    'an adjustment requires a reason and cannot take a batch below zero',
    ($noReason['ok'] ?? true) === false && ($negative['ok'] ?? true) === false && batch_qty($productId, 'PARA-OLD') === 8
);
$increaseExpired = record_stock_adjustment($adminId, [
    'batch_id' => $oldBatchId,
    'direction' => 'increase',
    'quantity' => '2',
    'reason' => 'count_correction',
    'explanation' => 'Found two more expired packs.',
], submission_key());
$adjustKey = submission_key();
$writeOff = record_stock_adjustment($pharmacistId, [
    'batch_id' => $oldBatchId,
    'direction' => 'decrease',
    'quantity' => '3',
    'reason' => 'expired',
    'explanation' => 'Removed three expired packs from the shelf.',
], $adjustKey);
$writeOffAgain = record_stock_adjustment($pharmacistId, [
    'batch_id' => $oldBatchId,
    'direction' => 'decrease',
    'quantity' => '3',
    'reason' => 'expired',
    'explanation' => 'Removed three expired packs from the shelf.',
], $adjustKey);
$movement = db()->prepare(
    'SELECT reason, batch_id, changed_by, change_qty FROM ' . panda_table('stock_movements') . ' WHERE product_id = :product_id AND reason = \'adjustment\''
);
$movement->execute(['product_id' => $productId]);
$adjustmentMovement = $movement->fetch() ?: [];
check(
    'an expired batch can be written down but not increased into sellable stock',
    ($increaseExpired['ok'] ?? true) === false
        && ($writeOff['ok'] ?? false) === true
        && ($writeOffAgain['replay'] ?? false) === true
        && batch_qty($productId, 'PARA-OLD') === 5
        && sellable($productId) === 150
        && (string) ($adjustmentMovement['reason'] ?? '') === 'adjustment'
        && (int) ($adjustmentMovement['batch_id'] ?? 0) === $oldBatchId
        && (int) ($adjustmentMovement['changed_by'] ?? 0) === $pharmacistId
        && (int) ($adjustmentMovement['change_qty'] ?? 0) === -3
);

db()->prepare(
    'INSERT INTO ' . panda_table('product_batches') . ' (product_id, batch_code, expiry_date, quantity) VALUES (:product_id, \'UNRECORDED\', NULL, 4)'
)->execute(['product_id' => $productId]);
$unrecorded = record_stock_receipt($adminId, [
    'product_id' => $productId,
    'supplier_id' => $supplierId,
    'batch_code' => 'UNRECORDED',
    'quantity' => '1',
    'received_on' => $today,
    'expiry_date' => $expiry,
], submission_key());
$unrecordedQty = batch_qty($productId, 'UNRECORDED');
check(
    'a receipt does not overwrite an unrecorded batch that has no expiry date',
    ($unrecorded['ok'] ?? true) === false && $unrecordedQty === 4
);

echo 'DONE' . "\t" . $failed . ' failed checks' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
