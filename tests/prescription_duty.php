<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((string) getenv('PANDA_DB_NAME') !== panda_isolated_database('panda_pharmacy_prescription_duty_test')) {
    fwrite(STDERR, "Refusing to run: set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_prescription_duty_test') . "\n");
    exit(1);
}

require_once dirname(__DIR__) . '/app/includes/bootstrap.php';
require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_prescription_duty_test'), [
    'emails' => [
        'duty-admin@example.test',
        'duty-pharmacist@example.test',
        'duty-customer@example.test',
        'duty-clinic@example.test',
    ],
    'category_names' => ['Duty'],
    'product_names' => ['Duty Amoxicillin', 'Duty Paracetamol'],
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

function stock_qty(int $productId): int
{
    $statement = db()->prepare('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
    $statement->execute(['product_id' => $productId]);

    return (int) $statement->fetchColumn();
}

function order_status_of(int $orderId): string
{
    $statement = db()->prepare('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = :order_id');
    $statement->execute(['order_id' => $orderId]);

    return (string) $statement->fetchColumn();
}

function prescription_row(int $prescriptionId): array
{
    $statement = db()->prepare(
        'SELECT status, reviewed_by, review_note FROM ' . panda_table('prescriptions') . ' WHERE prescription_id = :prescription_id'
    );
    $statement->execute(['prescription_id' => $prescriptionId]);
    $row = $statement->fetch();

    return is_array($row) ? $row : [];
}

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status) VALUES
     ('Duty Admin', 'duty-admin@example.test', 'hash', 'admin', 'active'),
     ('Duty Pharmacist', 'duty-pharmacist@example.test', 'hash', 'pharmacist', 'active'),
     ('Duty Customer', 'duty-customer@example.test', 'hash', 'customer', 'active'),
     ('Duty Clinic', 'duty-clinic@example.test', 'hash', 'clinic', 'pending')"
);
$adminId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'duty-admin@example.test'")->fetchColumn();
$pharmacistId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'duty-pharmacist@example.test'")->fetchColumn();
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'duty-customer@example.test'")->fetchColumn();
$clinicUserId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'duty-clinic@example.test'")->fetchColumn();
$clinic = db()->prepare(
    'INSERT INTO ' . panda_table('clinic_profiles') . ' (user_id, facility_name, facility_type, registration_no, contact_person, address)
     VALUES (:user_id, :facility_name, :facility_type, :registration_no, :contact_person, :address)'
);
$clinic->execute([
    'user_id' => $clinicUserId,
    'facility_name' => 'Duty Clinic',
    'facility_type' => 'Clinic',
    'registration_no' => 'DUTY-001',
    'contact_person' => 'Duty Contact',
    'address' => 'Juba',
]);

db()->exec("INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Duty', 'Test category', 1)");
$categoryId = (int) db()->lastInsertId();
$product = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, 25.00, 20, 1, 1)'
);
$product->execute([
    'category_id' => $categoryId,
    'name' => 'Duty Amoxicillin',
    'description' => 'Temporary test product',
]);
$productId = (int) db()->lastInsertId();

$insertOrder = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, \'customer\', \'collection\', \'0910000000\',
        :subtotal, \'0.00\', :total, :payment_method, :payment_status, :order_status
     )'
);
$insertItem = db()->prepare(
    'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
     VALUES (:order_id, :product_id, 1, :unit_price, :line_total)'
);
$insertPrescription = db()->prepare(
    'INSERT INTO ' . panda_table('prescriptions') . ' (order_id, uploaded_by, file_path, original_name, status)
     VALUES (:order_id, :uploaded_by, :file_path, :original_name, \'pending\')'
);

$makePending = static function (string $ref) use ($insertOrder, $insertItem, $insertPrescription, $customerId, $productId): array {
    $insertOrder->execute([
        'user_id' => $customerId,
        'order_ref' => $ref,
        'subtotal' => '25.00',
        'total' => '25.00',
        'payment_method' => 'cash_on_collection',
        'payment_status' => 'unpaid',
        'order_status' => 'pending_prescription',
    ]);
    $orderId = (int) db()->lastInsertId();
    $insertItem->execute([
        'order_id' => $orderId,
        'product_id' => $productId,
        'unit_price' => '25.00',
        'line_total' => '25.00',
    ]);
    $insertPrescription->execute([
        'order_id' => $orderId,
        'uploaded_by' => $customerId,
        'file_path' => 'duty-' . $ref . '.pdf',
        'original_name' => 'duty-' . $ref . '.pdf',
    ]);

    return ['order_id' => $orderId, 'prescription_id' => (int) db()->lastInsertId()];
};

$approveCase = $makePending('D-APPROVE');
$adminApprove = review_prescription($approveCase['prescription_id'], 'approve', '', $adminId);
$approveRow = prescription_row($approveCase['prescription_id']);
check(
    'administrator cannot approve a prescription',
    ($adminApprove['ok'] ?? true) === false
        && str_contains((string) ($adminApprove['error'] ?? ''), 'Only a pharmacist')
        && order_status_of($approveCase['order_id']) === 'pending_prescription'
        && (string) ($approveRow['status'] ?? '') === 'pending'
        && $approveRow['reviewed_by'] === null
);

$pharmacistApprove = review_prescription($approveCase['prescription_id'], 'approve', 'Suitable to supply', $pharmacistId);
$approveRow = prescription_row($approveCase['prescription_id']);
check(
    'pharmacist can approve a pending prescription and the order moves to awaiting payment',
    ($pharmacistApprove['ok'] ?? false) === true
        && order_status_of($approveCase['order_id']) === 'awaiting_payment'
        && (string) ($approveRow['status'] ?? '') === 'approved'
        && (int) ($approveRow['reviewed_by'] ?? 0) === $pharmacistId
);

$rejectCase = $makePending('D-REJECT');
$reserved = deduct_order_stock(db(), $rejectCase['order_id'], $pharmacistId);
$stockReserved = stock_qty($productId);
$adminReject = review_prescription($rejectCase['prescription_id'], 'reject', 'Not the prescribed medicine', $adminId);
$rejectRow = prescription_row($rejectCase['prescription_id']);
check(
    'administrator cannot reject a prescription and stock stays reserved',
    ($reserved['ok'] ?? false) === true
        && ($adminReject['ok'] ?? true) === false
        && order_status_of($rejectCase['order_id']) === 'pending_prescription'
        && (string) ($rejectRow['status'] ?? '') === 'pending'
        && $rejectRow['reviewed_by'] === null
        && stock_qty($productId) === $stockReserved
);

$shortReject = review_prescription($rejectCase['prescription_id'], 'reject', 'No', $pharmacistId);
$pharmacistReject = review_prescription($rejectCase['prescription_id'], 'reject', 'Not the prescribed medicine', $pharmacistId);
$rejectRow = prescription_row($rejectCase['prescription_id']);
check(
    'pharmacist can reject a pending prescription with a reason',
    ($shortReject['ok'] ?? true) === false
        && ($pharmacistReject['ok'] ?? false) === true
        && order_status_of($rejectCase['order_id']) === 'rejected'
        && (string) ($rejectRow['status'] ?? '') === 'rejected'
        && (int) ($rejectRow['reviewed_by'] ?? 0) === $pharmacistId
        && stock_qty($productId) === $stockReserved + 1
);

$customerAttempt = review_prescription($approveCase['prescription_id'], 'reject', 'Customer cannot review', $customerId);
check('a customer cannot review a prescription', ($customerAttempt['ok'] ?? true) === false);

$batch = receive_product_batch(db(), $productId, 'DUTY-BATCH', '2027-12-31', 2, $pharmacistId);
$fulfilOrder = $makePending('D-FULFIL');
db()->prepare('UPDATE ' . panda_table('orders') . ' SET order_status = :order_status, payment_status = :payment_status WHERE order_id = :order_id')
    ->execute(['order_status' => 'confirmed', 'payment_status' => 'paid', 'order_id' => $fulfilOrder['order_id']]);
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, verified_by, confirmed_by)
     VALUES (:order_id, \'cash\', :reference, \'25.00\', \'SSP\', \'paid\', \'staff_receipt\', :actor)'
)->execute(['order_id' => $fulfilOrder['order_id'], 'reference' => 'RCPT-D-FULFIL', 'actor' => $pharmacistId]);
$prepare = apply_order_status($fulfilOrder['order_id'], 'processing', $pharmacistId, 'duty prepare');
check(
    'pharmacist retains batch recording and fulfilment',
    ($batch['ok'] ?? false) === true
        && ($prepare['ok'] ?? false) === true
        && order_status_of($fulfilOrder['order_id']) === 'processing'
        && source_has('public/pharmacist/inventory.php', "require_role('pharmacist')")
        && source_has('public/pharmacist/expiry.php', "require_role('pharmacist')")
        && source_has('public/pharmacist/orders.php', "require_role('pharmacist')")
);

$plain = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (category_id, name, description, price, stock_qty, requires_prescription, is_active)
     VALUES (:category_id, :name, :description, 25.00, 20, 0, 1)'
);
$plain->execute([
    'category_id' => $categoryId,
    'name' => 'Duty Paracetamol',
    'description' => 'Temporary non-prescription product',
]);
$plainId = (int) db()->lastInsertId();
$insertOrder->execute([
    'user_id' => $customerId,
    'order_ref' => 'D-ADMIN',
    'subtotal' => '25.00',
    'total' => '25.00',
    'payment_method' => 'cash_on_collection',
    'payment_status' => 'paid',
    'order_status' => 'awaiting_payment',
]);
$oversightId = (int) db()->lastInsertId();
$insertItem->execute([
    'order_id' => $oversightId,
    'product_id' => $plainId,
    'unit_price' => '25.00',
    'line_total' => '25.00',
]);
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, verified_by, confirmed_by)
     VALUES (:order_id, \'cash\', :reference, \'25.00\', \'SSP\', \'paid\', \'staff_receipt\', :actor)'
)->execute(['order_id' => $oversightId, 'reference' => 'RCPT-D-ADMIN', 'actor' => $adminId]);
$adminConfirm = apply_order_status($oversightId, 'confirmed', $adminId, 'duty oversight');
$clinicApproval = approve_clinic($clinicUserId, $adminId);
$clinicStatus = (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $clinicUserId)->fetchColumn();
check(
    'administrator retains order oversight and clinic approval',
    ($adminConfirm['ok'] ?? false) === true
        && order_status_of($oversightId) === 'confirmed'
        && ($clinicApproval['ok'] ?? false) === true
        && $clinicStatus === 'active'
        && source_has('public/admin/users.php', "require_role('admin')")
        && !source_has('public/admin/users.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/clinics.php', "require_role('admin')")
        && !source_has('public/admin/clinics.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/activity.php', "require_role('admin')")
        && !source_has('public/admin/activity.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/notifications.php', "require_role('admin')")
        && !source_has('public/admin/notifications.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/products.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/categories.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/reports.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/orders.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/customers.php', "require_role('admin', 'pharmacist')")
        && source_has('app/includes/reports.php', 'You can only suspend or reactivate a customer account.')
);

$cashForAdmin = $makePending('D-CASH-A');
db()->prepare('UPDATE ' . panda_table('orders') . ' SET order_status = :order_status WHERE order_id = :order_id')
    ->execute(['order_status' => 'awaiting_payment', 'order_id' => $cashForAdmin['order_id']]);
$adminCash = confirm_cash_receipt($cashForAdmin['order_id'], $adminId, ['amount' => '25.00', 'reference' => 'CASH-D-A']);
$cashForPharmacist = $makePending('D-CASH-P');
db()->prepare('UPDATE ' . panda_table('orders') . ' SET order_status = :order_status WHERE order_id = :order_id')
    ->execute(['order_status' => 'awaiting_payment', 'order_id' => $cashForPharmacist['order_id']]);
$pharmacistCash = confirm_cash_receipt($cashForPharmacist['order_id'], $pharmacistId, ['amount' => '25.00', 'reference' => 'CASH-D-P']);
$paidCount = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('payments') . " WHERE status = 'paid' AND provider_reference IN ('CASH-D-A', 'CASH-D-P')")->fetchColumn();
check(
    'cash receipts still work for an administrator and a pharmacist',
    ($adminCash['ok'] ?? false) === true
        && ($pharmacistCash['ok'] ?? false) === true
        && $paidCount === 2
);

$completed = $makePending('D-DONE');
db()->prepare(
    'UPDATE ' . panda_table('orders') . ' SET order_status = :order_status, payment_status = :payment_status WHERE order_id = :order_id'
)->execute(['order_status' => 'completed', 'payment_status' => 'paid', 'order_id' => $completed['order_id']]);
db()->prepare(
    'INSERT INTO ' . panda_table('stock_movements') . ' (product_id, order_id, changed_by, change_qty, reason)
     VALUES (:product_id, :order_id, :changed_by, -1, \'order\')'
)->execute(['product_id' => $productId, 'order_id' => $completed['order_id'], 'changed_by' => $pharmacistId]);
$stockBeforeClose = stock_qty($productId);
$cancelCompleted = apply_order_status($completed['order_id'], 'cancelled', $adminId, 'must not');
$rejectCompleted = apply_order_status($completed['order_id'], 'rejected', $pharmacistId, 'must not');
check(
    'completed-order protection still refuses cancellation and rejection',
    order_status_transitions('completed', 'collection', 'paid') === []
        && ($cancelCompleted['ok'] ?? true) === false
        && ($rejectCompleted['ok'] ?? true) === false
        && order_status_of($completed['order_id']) === 'completed'
        && stock_qty($productId) === $stockBeforeClose
);

check(
    'prescription review pages keep administrator viewing and pharmacist decisions',
    source_has('public/pharmacist/index.php', "require_role('pharmacist', 'admin')")
        && source_has('public/pharmacist/review.php', 'Only a pharmacist can approve or reject a prescription.')
        && source_has('app/includes/prescriptions.php', 'Only a pharmacist can approve or reject a prescription.')
);

$staffSuspend = set_account_status($pharmacistId, 'suspended', $pharmacistId);
$customerSuspend = set_customer_account_status($customerId, 'suspended', $pharmacistId);
$clinicSuspend = set_customer_account_status($clinicUserId, 'suspended', $pharmacistId);
$pharmacistTarget = set_customer_account_status($pharmacistId, 'suspended', $pharmacistId);
$adminTarget = set_customer_account_status($adminId, 'suspended', $pharmacistId);
$customerStatus = (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $customerId)->fetchColumn();
$pharmacistStatus = (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $pharmacistId)->fetchColumn();
$clinicAccountStatus = (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $clinicUserId)->fetchColumn();
$adminStatus = (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $adminId)->fetchColumn();
$customerRestore = set_customer_account_status($customerId, 'active', $pharmacistId);
check(
    'a pharmacist can suspend only a customer account',
    ($staffSuspend['ok'] ?? true) === false
        && ($customerSuspend['ok'] ?? false) === true
        && $customerStatus === 'suspended'
        && ($customerRestore['ok'] ?? false) === true
        && ($clinicSuspend['ok'] ?? true) === false
        && ($pharmacistTarget['ok'] ?? true) === false
        && ($adminTarget['ok'] ?? true) === false
        && $pharmacistStatus === 'active'
        && $clinicAccountStatus === 'active'
        && $adminStatus === 'active'
        && (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $customerId)->fetchColumn() === 'active'
);

if ($failed > 0) {
    fwrite(STDERR, $failed . " check(s) failed\n");
    exit(1);
}

echo "ALL PASS\n";
