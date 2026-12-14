<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((string) getenv('PANDA_DB_NAME') !== panda_isolated_database('panda_pharmacy_management_audit_test')) {
    fwrite(STDERR, "Refusing to run: set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_management_audit_test') . "\n");
    exit(1);
}

require_once dirname(__DIR__) . '/app/includes/bootstrap.php';
require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_management_audit_test'), [
    'emails' => [
        'audit-admin@example.test',
        'audit-pharmacist@example.test',
        'audit-customer@example.test',
        'audit-registered@example.test',
        'audit-clinic@example.test',
    ],
    'category_names' => ['Audit'],
    'product_names' => [
        'Audit Paracetamol',
        'Audit Paracetamol Extra',
        'Should Not Exist',
        'Pharmacist Catalog Item',
        'Audit Batch Product',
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

function audit_rows(string $action, ?int $productId = null, ?int $targetId = null): array
{
    $sql = 'SELECT * FROM ' . panda_table('management_audit_events') . ' WHERE action = :action';
    $params = ['action' => $action];
    if ($productId !== null) {
        $sql .= ' AND product_id = :product_id';
        $params['product_id'] = $productId;
    }
    if ($targetId !== null) {
        $sql .= ' AND target_user_id = :target_user_id';
        $params['target_user_id'] = $targetId;
    }
    $sql .= ' ORDER BY event_id ASC';
    $statement = db()->prepare($sql);
    $statement->execute($params);

    return $statement->fetchAll();
}

function audit_blob(array $rows): string
{
    $blob = '';
    foreach ($rows as $row) {
        $blob .= json_encode($row);
    }

    return $blob;
}

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status) VALUES
     ('Audit Admin', 'audit-admin@example.test', 'hash', 'admin', 'active'),
     ('Audit Pharmacist', 'audit-pharmacist@example.test', 'hash', 'pharmacist', 'active'),
     ('Audit Customer', 'audit-customer@example.test', 'hash', 'customer', 'active')"
);
$adminId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'audit-admin@example.test'")->fetchColumn();
$pharmacistId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'audit-pharmacist@example.test'")->fetchColumn();
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'audit-customer@example.test'")->fetchColumn();

db()->exec("INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Audit', 'Test category', 1)");
$categoryId = (int) db()->lastInsertId();

$created = save_catalog_product($adminId, null, [
    'category_id' => $categoryId,
    'name' => 'Audit Paracetamol',
    'description' => 'Temporary audit product for the test database.',
    'price' => '25.00',
    'reorder_level' => 5,
    'requires_prescription' => 0,
    'is_active' => 1,
    'image_path' => null,
    'stock_qty' => 0,
]);
$productId = (int) ($created['product_id'] ?? 0);
$createdRows = audit_rows('product_created', $productId);
check(
    'creating a product records the administrator',
    ($created['ok'] ?? false) === true
        && count($createdRows) === 1
        && (int) $createdRows[0]['actor_user_id'] === $adminId
        && (string) $createdRows[0]['actor_name'] === 'Audit Admin'
        && str_contains((string) $createdRows[0]['new_values'], '"price":"25.00"')
);

$edited = save_catalog_product($adminId, $productId, [
    'category_id' => $categoryId,
    'name' => 'Audit Paracetamol Extra',
    'description' => 'Temporary audit product for the test database.',
    'price' => '30.00',
    'reorder_level' => 5,
    'requires_prescription' => 0,
    'is_active' => 1,
    'image_path' => null,
]);
$priceRows = audit_rows('product_price_changed', $productId);
$editRows = audit_rows('product_edited', $productId);
check(
    'editing a product and changing its price records previous and new values once',
    ($edited['ok'] ?? false) === true
        && count($priceRows) === 1
        && str_contains((string) $priceRows[0]['previous_values'], '25.00')
        && str_contains((string) $priceRows[0]['new_values'], '30.00')
        && (int) $priceRows[0]['actor_user_id'] === $adminId
        && count($editRows) === 1
        && str_contains((string) $editRows[0]['previous_values'], 'Audit Paracetamol')
        && str_contains((string) $editRows[0]['new_values'], 'Audit Paracetamol Extra')
);

$unchanged = save_catalog_product($adminId, $productId, [
    'category_id' => $categoryId,
    'name' => 'Audit Paracetamol Extra',
    'description' => 'Temporary audit product for the test database.',
    'price' => '30.00',
    'reorder_level' => 5,
    'requires_prescription' => 0,
    'is_active' => 1,
    'image_path' => null,
]);
check(
    'saving a product without a change does not add another audit event',
    ($unchanged['ok'] ?? false) === true
        && count(audit_rows('product_price_changed', $productId)) === 1
        && count(audit_rows('product_edited', $productId)) === 1
);

$hidden = toggle_catalog_product($adminId, $productId);
$shown = toggle_catalog_product($adminId, $productId);
$active = (int) db()->query('SELECT is_active FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId)->fetchColumn();
check(
    'deactivating and activating a product are both recorded',
    ($hidden['ok'] ?? false) === true
        && ($shown['ok'] ?? false) === true
        && $active === 1
        && count(audit_rows('product_deactivated', $productId)) === 1
        && count(audit_rows('product_activated', $productId)) === 1
        && (int) audit_rows('product_deactivated', $productId)[0]['actor_user_id'] === $adminId
);

$blocked = save_catalog_product($customerId, null, [
    'category_id' => $categoryId,
    'name' => 'Should Not Exist',
    'description' => 'This product must roll back with the refused audit.',
    'price' => '10.00',
    'reorder_level' => 1,
    'requires_prescription' => 0,
    'is_active' => 1,
    'image_path' => null,
    'stock_qty' => 0,
]);
$ghost = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('products') . " WHERE name = 'Should Not Exist'")->fetchColumn();
check(
    'a customer product save does not leave a product or an audit event',
    ($blocked['ok'] ?? true) === false
        && $ghost === 0
        && count(audit_rows('product_created')) === 1
);

$pharmacistCatalog = save_catalog_product($pharmacistId, null, [
    'category_id' => $categoryId,
    'name' => 'Pharmacist Catalog Item',
    'description' => 'Temporary catalogue item recorded by a pharmacist.',
    'price' => '15.00',
    'reorder_level' => 1,
    'requires_prescription' => 0,
    'is_active' => 1,
    'image_path' => null,
    'stock_qty' => 0,
]);
$pharmacistCatalogId = (int) ($pharmacistCatalog['product_id'] ?? 0);
$pharmacistDelete = delete_catalog_product($pharmacistId, $pharmacistCatalogId);
$pharmacistGone = $pharmacistCatalogId > 0
    ? (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('products') . ' WHERE product_id = ' . $pharmacistCatalogId)->fetchColumn()
    : 1;
check(
    'a pharmacist can create and delete a catalogue product',
    ($pharmacistCatalog['ok'] ?? false) === true
        && ($pharmacistDelete['ok'] ?? false) === true
        && $pharmacistGone === 0
        && count(audit_rows('product_created', $pharmacistCatalogId)) === 1
        && (int) audit_rows('product_created', $pharmacistCatalogId)[0]['actor_user_id'] === $pharmacistId
        && count(audit_rows('product_deleted', $pharmacistCatalogId)) === 1
);

$registered = register_customer_account('Registered Person', 'audit-registered@example.test', '0911111111', 'SecretPass1');
$registeredId = (int) ($registered['user_id'] ?? 0);
$accountRows = audit_rows('account_created', null, $registeredId);
$accountBlob = audit_blob($accountRows);
check(
    'customer registration records the account without the password',
    ($registered['ok'] ?? false) === true
        && count($accountRows) === 1
        && $accountRows[0]['actor_user_id'] === null
        && !str_contains($accountBlob, 'SecretPass1')
        && !str_contains($accountBlob, 'password')
);

$suspended = set_account_status($registeredId, 'suspended', $adminId);
$suspendedAgain = set_account_status($registeredId, 'suspended', $adminId);
$reactivated = set_account_status($registeredId, 'active', $adminId);
$pharmacistSuspend = set_account_status($customerId, 'suspended', $pharmacistId);
$customerStatus = (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $customerId)->fetchColumn();
check(
    'suspending and reactivating an account records the administrator once',
    ($suspended['ok'] ?? false) === true
        && ($suspendedAgain['ok'] ?? false) === true
        && count(audit_rows('account_suspended', null, $registeredId)) === 1
        && (int) audit_rows('account_suspended', null, $registeredId)[0]['actor_user_id'] === $adminId
        && str_contains((string) audit_rows('account_suspended', null, $registeredId)[0]['previous_values'], 'active')
        && str_contains((string) audit_rows('account_suspended', null, $registeredId)[0]['new_values'], 'suspended')
        && ($reactivated['ok'] ?? false) === true
        && count(audit_rows('account_reactivated', null, $registeredId)) === 1
        && ($pharmacistSuspend['ok'] ?? true) === false
        && $customerStatus === 'active'
        && count(audit_rows('account_suspended', null, $customerId)) === 0
);

$eventsBeforeMissing = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('management_audit_events') . '')->fetchColumn();
$missing = set_account_status(999999, 'suspended', $adminId);
check(
    'a missing account does not create an audit event',
    ($missing['ok'] ?? true) === false
        && (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('management_audit_events') . '')->fetchColumn() === $eventsBeforeMissing
);

$clinic = register_clinic_account([
    'contact_person' => 'Clinic Contact',
    'email' => 'audit-clinic@example.test',
    'phone' => '0912222222',
    'facility_name' => 'Audit Clinic',
    'facility_type' => 'Clinic',
    'registration_no' => 'AUDIT-CLINIC-1',
    'address' => 'Juba test address',
], 'AnotherSecret1');
$clinicUserId = (int) ($clinic['user_id'] ?? 0);
$declined = decline_clinic($clinicUserId, $adminId, 'The registration documents do not match the facility.');
$declinedAgain = decline_clinic($clinicUserId, $adminId, 'The registration documents do not match the facility.');
$approved = approve_clinic($clinicUserId, $adminId);
$approvedAgain = approve_clinic($clinicUserId, $adminId);
$declineRows = audit_rows('clinic_declined', null, $clinicUserId);
$approveRows = audit_rows('clinic_approved', null, $clinicUserId);
check(
    'clinic decline and approval record the administrator without duplicates',
    ($declined['ok'] ?? false) === true
        && count($declineRows) === 1
        && (int) $declineRows[0]['actor_user_id'] === $adminId
        && ($declinedAgain['ok'] ?? false) === true
        && count(audit_rows('clinic_declined', null, $clinicUserId)) === 1
        && ($approved['ok'] ?? false) === true
        && count($approveRows) === 1
        && (int) $approveRows[0]['actor_user_id'] === $adminId
        && ($approvedAgain['ok'] ?? false) === true
        && count(audit_rows('clinic_approved', null, $clinicUserId)) === 1
        && !str_contains(audit_blob($declineRows), 'AnotherSecret1')
);

$notClinic = approve_clinic($customerId, $pharmacistId);
check('an unauthorised clinic approval creates no audit event', ($notClinic['ok'] ?? true) === false && count(audit_rows('clinic_approved', null, $customerId)) === 0);

$customerHeld = set_customer_account_status($customerId, 'suspended', $pharmacistId);
$staffHeld = set_customer_account_status($pharmacistId, 'suspended', $pharmacistId);
$adminHeld = set_customer_account_status($adminId, 'suspended', $pharmacistId);
$clinicHeld = set_customer_account_status($clinicUserId, 'suspended', $pharmacistId);
$legacyStaff = set_account_status($clinicUserId, 'suspended', $pharmacistId);
$customerHeldStatus = (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $customerId)->fetchColumn();
$restoredCustomer = set_customer_account_status($customerId, 'active', $pharmacistId);
check(
    'a pharmacist can suspend a customer and cannot suspend staff or a clinic',
    ($customerHeld['ok'] ?? false) === true
        && $customerHeldStatus === 'suspended'
        && count(audit_rows('account_suspended', null, $customerId)) === 1
        && (int) audit_rows('account_suspended', null, $customerId)[0]['actor_user_id'] === $pharmacistId
        && ($staffHeld['ok'] ?? true) === false
        && ($adminHeld['ok'] ?? true) === false
        && ($clinicHeld['ok'] ?? true) === false
        && ($legacyStaff['ok'] ?? true) === false
        && (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $pharmacistId)->fetchColumn() === 'active'
        && (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $adminId)->fetchColumn() === 'active'
        && (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $clinicUserId)->fetchColumn() === 'active'
        && ($restoredCustomer['ok'] ?? false) === true
        && (string) db()->query('SELECT status FROM ' . panda_table('users') . ' WHERE user_id = ' . $customerId)->fetchColumn() === 'active'
);

$removed = delete_catalog_product($adminId, $productId);
$stillThere = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('products') . ' WHERE product_id = ' . $productId)->fetchColumn();
$deletedRows = audit_rows('product_deleted', $productId);
check(
    'deleting a product keeps the audit row after the product row is gone',
    ($removed['ok'] ?? false) === true
        && $stillThere === 0
        && count($deletedRows) === 1
        && (int) $deletedRows[0]['actor_user_id'] === $adminId
);

$withStock = save_catalog_product($adminId, null, [
    'category_id' => $categoryId,
    'name' => 'Audit Batch Product',
    'description' => 'Temporary product with a batch that blocks deletion.',
    'price' => '12.00',
    'reorder_level' => 1,
    'requires_prescription' => 0,
    'is_active' => 1,
    'image_path' => null,
    'stock_qty' => 2,
    'batch_code' => 'AUDIT-B1',
    'expiry_date' => '2027-12-31',
]);
$stockProductId = (int) ($withStock['product_id'] ?? 0);
$deleteBlocked = delete_catalog_product($adminId, $stockProductId);
$stockProductRemains = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('products') . ' WHERE product_id = ' . $stockProductId)->fetchColumn();
check(
    'a blocked deletion does not record a successful delete',
    ($withStock['ok'] ?? false) === true
        && ($deleteBlocked['ok'] ?? true) === false
        && $stockProductRemains === 1
        && count(audit_rows('product_deleted', $stockProductId)) === 0
        && count(audit_rows('product_created', $stockProductId)) === 1
);

$listed = management_activity_page([
    'area' => 'product',
    'action' => 'product_price_changed',
    'q' => 'Audit Paracetamol',
    'from' => date('Y-m-d'),
    'to' => date('Y-m-d'),
]);
check(
    'activity search and filters return the price change',
    ($listed['ready'] ?? false) === true
        && (int) ($listed['total'] ?? 0) === 1
        && (string) ($listed['rows'][0]['action'] ?? '') === 'product_price_changed'
);

$historyWrites = 0;
foreach (glob(dirname(__DIR__) . '/{app,public}/**/*.php', GLOB_BRACE) ?: [] as $path) {
    $source = (string) file_get_contents($path);
    if (preg_match('/(?:UPDATE|DELETE\\s+FROM)\\s+management_audit_events/i', $source) === 1) {
        $historyWrites++;
    }
}
check(
    'normal application code does not update or delete audit history',
    $historyWrites === 0
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/admin/activity.php'), "require_role('admin')")
        && !str_contains((string) file_get_contents(dirname(__DIR__) . '/public/admin/activity.php'), "require_role('admin', 'pharmacist')")
);

$order = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, :order_ref, \'customer\', \'collection\', \'0910000000\',
        :subtotal, \'0.00\', :total, \'cash_on_collection\', \'paid\', \'completed\'
     )'
);
$order->execute([
    'user_id' => $customerId,
    'order_ref' => 'A-DONE',
    'subtotal' => '12.00',
    'total' => '12.00',
]);
$completedId = (int) db()->lastInsertId();
$cancelCompleted = apply_order_status($completedId, 'cancelled', $adminId, 'must not');
$prescription = db()->prepare(
    'INSERT INTO ' . panda_table('prescriptions') . ' (order_id, uploaded_by, file_path, original_name, status)
     VALUES (:order_id, :uploaded_by, :file_path, :original_name, \'pending\')'
);
db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, \'A-RX\', \'customer\', \'collection\', \'0910000000\',
        \'12.00\', \'0.00\', \'12.00\', \'cash_on_collection\', \'unpaid\', \'pending_prescription\'
     )'
)->execute(['user_id' => $customerId]);
$rxOrderId = (int) db()->lastInsertId();
$prescription->execute([
    'order_id' => $rxOrderId,
    'uploaded_by' => $customerId,
    'file_path' => 'audit-rx.pdf',
    'original_name' => 'audit-rx.pdf',
]);
$rxId = (int) db()->lastInsertId();
$adminReview = review_prescription($rxId, 'approve', '', $adminId);
$pharmacistReview = review_prescription($rxId, 'approve', 'Suitable', $pharmacistId);
$historyCount = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('order_status_history') . ' WHERE order_id = ' . $rxOrderId)->fetchColumn();
check(
    'completed-order protection and pharmacist-only prescription review still hold',
    ($cancelCompleted['ok'] ?? true) === false
        && order_status_transitions('completed', 'collection', 'paid') === []
        && ($adminReview['ok'] ?? true) === false
        && ($pharmacistReview['ok'] ?? false) === true
        && $historyCount === 1
);

if ($failed > 0) {
    fwrite(STDERR, $failed . " check(s) failed\n");
    exit(1);
}

echo "ALL PASS\n";
