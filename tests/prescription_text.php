<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_ghs_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_ghs_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

$short = checkout_input([
    'fulfilment' => 'collection',
    'contact_phone' => '0244000000',
    'payment_method' => 'cash_on_delivery',
    'prescription_details' => 'Amox',
]);
$shortErrors = validate_checkout($short, ['lines' => [['name' => 'x']], 'blocked' => false], ['role' => 'customer', 'user_id' => 1]);
check('short prescription text is rejected', ($shortErrors['prescription_details'] ?? '') !== '');

$long = checkout_input([
    'fulfilment' => 'collection',
    'contact_phone' => '0244000000',
    'payment_method' => 'cash_on_delivery',
    'prescription_details' => str_repeat('A', 4001),
]);
check('text over 4,000 characters is rejected', $long['prescription_details_too_long'] === true);

$note = "Amoxicillin 500 mg\nOne capsule three times daily for 5 days <script>alert(1)</script>";
$kept = checkout_input([
    'fulfilment' => 'collection',
    'contact_phone' => '0244000000',
    'payment_method' => 'cash_on_delivery',
    'prescription_details' => $note,
]);
check('prescription text keeps line breaks and is not truncated', $kept['prescription_details'] === str_replace(["\r\n", "\r"], "\n", $note));
check('stored text is escaped on display', e($kept['prescription_details']) !== $kept['prescription_details'] && !str_contains(e($kept['prescription_details']), '<script>'));

$blank = checkout_input([
    'fulfilment' => 'collection',
    'contact_phone' => '0244000000',
    'payment_method' => 'cash_on_delivery',
    'prescription_details' => '   ',
]);
$blankErrors = validate_checkout($blank, ['lines' => [['name' => 'x']], 'blocked' => false], ['role' => 'customer', 'user_id' => 1]);
check('blank prescription text is allowed', !isset($blankErrors['prescription_details']) && $blank['prescription_details'] === '');

$checkout = (string) file_get_contents(dirname(__DIR__) . '/public/checkout.php');
check('checkout uses a prescription details text area', str_contains($checkout, 'name="prescription_details"') && str_contains($checkout, 'Prescription Details') && str_contains($checkout, 'Enter your prescription details here, including medicine names, strengths, dosage and instructions...'));
check('checkout no longer asks for a prescription file', !str_contains($checkout, 'type="file"') && !str_contains($checkout, 'enctype="multipart/form-data"'));

$pdo = db();
$createdOrders = [];
try {
    $rxProduct = (int) $pdo->query('SELECT product_id FROM ' . panda_table('products') . ' WHERE requires_prescription = 1 AND is_active = 1 LIMIT 1')->fetchColumn();
    $otcProduct = (int) $pdo->query('SELECT product_id FROM ' . panda_table('products') . ' WHERE requires_prescription = 0 AND is_active = 1 LIMIT 1')->fetchColumn();
    $pharmacistId = (int) $pdo->query("SELECT user_id FROM " . panda_table('users') . " WHERE role = 'pharmacist' AND status = 'active' LIMIT 1")->fetchColumn();
    $customerId = (int) $pdo->query("SELECT user_id FROM " . panda_table('users') . " WHERE role = 'customer' AND status = 'active' LIMIT 1")->fetchColumn();
    check('test data has a prescription medicine, an ordinary medicine, a pharmacist and a customer', $rxProduct > 0 && $otcProduct > 0 && $pharmacistId > 0 && $customerId > 0);

    $insertOrder = $pdo->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, guest_name, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :guest_name, :order_ref, \'customer\', \'collection\', \'0244000000\',
            10.00, 0.00, 10.00, \'GHS\', \'cash_on_delivery\', \'unpaid\', :order_status
         )'
    );
    $insertItem = $pdo->prepare(
        'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
         VALUES (:order_id, :product_id, 1, 10.00, 10.00)'
    );
    $insertRx = $pdo->prepare(
        'INSERT INTO ' . panda_table('prescriptions') . ' (
            order_id, uploaded_by, submission_kind, instructions, status
         ) VALUES (
            :order_id, :uploaded_by, \'written\', :instructions, \'pending\'
         )'
    );

    $insertOrder->bindValue(':user_id', null, PDO::PARAM_NULL);
    $insertOrder->bindValue(':guest_name', 'Guest Text Test');
    $insertOrder->bindValue(':order_ref', 'TXTGUEST' . bin2hex(random_bytes(3)));
    $insertOrder->bindValue(':order_status', 'pending_prescription');
    $insertOrder->execute();
    $guestOrderId = (int) $pdo->lastInsertId();
    $createdOrders[] = $guestOrderId;
    $insertItem->execute([':order_id' => $guestOrderId, ':product_id' => $rxProduct]);
    $missing = payment_order_eligible($pdo, ['order_id' => $guestOrderId, 'order_status' => 'pending_prescription']);
    check('a prescription order without details cannot be paid', is_string($missing) && str_contains($missing, 'Enter the prescription details'));
    $insertRx->bindValue(':order_id', $guestOrderId, PDO::PARAM_INT);
    $insertRx->bindValue(':uploaded_by', null, PDO::PARAM_NULL);
    $insertRx->bindValue(':instructions', $note);
    $insertRx->execute();
    $guestPrescriptionId = (int) $pdo->lastInsertId();
    $pending = payment_order_eligible($pdo, ['order_id' => $guestOrderId, 'order_status' => 'pending_prescription']);
    check('guest text stays unpaid until a pharmacist approves it', is_string($pending) && str_contains($pending, 'pharmacist must approve'));
    $saved = order_prescription_rows($guestOrderId);
    check('guest text is stored on that order', count($saved) === 1 && prescription_checkout_note($saved[0]) === str_replace(["\r\n", "\r"], "\n", $note));

    $insertOrder->bindValue(':user_id', $customerId, PDO::PARAM_INT);
    $insertOrder->bindValue(':guest_name', null, PDO::PARAM_NULL);
    $insertOrder->bindValue(':order_ref', 'TXTCUST' . bin2hex(random_bytes(3)));
    $insertOrder->bindValue(':order_status', 'pending_prescription');
    $insertOrder->execute();
    $customerOrderId = (int) $pdo->lastInsertId();
    $createdOrders[] = $customerOrderId;
    $insertItem->execute([':order_id' => $customerOrderId, ':product_id' => $rxProduct]);
    $insertRx->bindValue(':order_id', $customerOrderId, PDO::PARAM_INT);
    $insertRx->bindValue(':uploaded_by', $customerId, PDO::PARAM_INT);
    $insertRx->bindValue(':instructions', 'Paracetamol 500 mg, two tablets every eight hours for three days.');
    $insertRx->execute();
    $customerPrescriptionId = (int) $pdo->lastInsertId();
    $linked = $pdo->query('SELECT o.user_id, p.uploaded_by FROM ' . panda_table('prescriptions') . ' p INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id WHERE p.prescription_id = ' . $customerPrescriptionId)->fetch();
    $otherId = (int) $pdo->query("SELECT user_id FROM " . panda_table('users') . " WHERE role = 'customer' AND status = 'active' AND user_id <> " . $customerId . " LIMIT 1")->fetchColumn();
    $stranger = $otherId > 0 ? prescription_for_download($customerPrescriptionId, ['user_id' => $otherId, 'role' => 'customer']) : null;
    check('a registered customer is linked to the prescription and another customer cannot open it', is_array($linked) && (int) $linked['user_id'] === $customerId && (int) $linked['uploaded_by'] === $customerId && $stranger === null);

    $insertOrder->bindValue(':user_id', $customerId, PDO::PARAM_INT);
    $insertOrder->bindValue(':guest_name', null, PDO::PARAM_NULL);
    $insertOrder->bindValue(':order_ref', 'TXTOTC' . bin2hex(random_bytes(3)));
    $insertOrder->bindValue(':order_status', 'awaiting_payment');
    $insertOrder->execute();
    $otcOrderId = (int) $pdo->lastInsertId();
    $createdOrders[] = $otcOrderId;
    $insertItem->execute([':order_id' => $otcOrderId, ':product_id' => $otcProduct]);
    $otcPay = payment_order_eligible($pdo, ['order_id' => $otcOrderId, 'order_status' => 'awaiting_payment']);
    check('an ordinary order can be paid without prescription text', $otcPay === null);

    $approved = review_prescription($guestPrescriptionId, 'approve', '', $pharmacistId);
    $afterApprove = $pdo->query('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $guestOrderId)->fetchColumn();
    $approvedPay = payment_order_eligible($pdo, ['order_id' => $guestOrderId, 'order_status' => (string) $afterApprove]);
    check('pharmacist approval opens payment', ($approved['ok'] ?? false) === true && $afterApprove === 'awaiting_payment' && $approvedPay === null);

    $rejected = review_prescription($customerPrescriptionId, 'reject', 'The dose does not match the medicine.', $pharmacistId);
    $afterReject = $pdo->query('SELECT status FROM ' . panda_table('prescriptions') . ' WHERE prescription_id = ' . $customerPrescriptionId)->fetchColumn();
    $rejectedOrder = $pdo->query('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $customerOrderId)->fetchColumn();
    $rejectedPay = payment_order_eligible($pdo, ['order_id' => $customerOrderId, 'order_status' => (string) $rejectedOrder]);
    check('pharmacist rejection keeps the order unpaid', ($rejected['ok'] ?? false) === true && $afterReject === 'rejected' && $rejectedOrder === 'rejected' && is_string($rejectedPay));
} catch (Throwable $exception) {
    check('database prescription text flow', false);
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
} finally {
    if ($createdOrders !== []) {
        $ids = implode(',', array_map('intval', $createdOrders));
        $pdo->exec('DELETE FROM ' . panda_table('customer_notifications') . ' WHERE order_id IN (' . $ids . ')');
        $pdo->exec('DELETE FROM ' . panda_table('order_status_history') . ' WHERE order_id IN (' . $ids . ')');
        $pdo->exec('DELETE FROM ' . panda_table('prescriptions') . ' WHERE order_id IN (' . $ids . ')');
        $pdo->exec('DELETE FROM ' . panda_table('order_items') . ' WHERE order_id IN (' . $ids . ')');
        $pdo->exec('DELETE FROM ' . panda_table('orders') . ' WHERE order_id IN (' . $ids . ')');
    }
}

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
