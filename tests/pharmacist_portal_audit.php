<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_pharmacist_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_pharmacist_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_pharmacist_test')) {
    fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
    exit(1);
}

require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_pharmacist_test'), [
    'order_ref_prefixes' => ['AUDIT-STOCK-', 'SIM-AUDIT-', 'AUDIT-CASH-'],
    'category_prefixes' => ['Portal audit category '],
]);

$failed = 0;
$phase = $argv[1] ?? 'base';

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

function role_id(string $role): int
{
    $statement = db()->prepare(
        'SELECT user_id FROM ' . panda_table('users') . ' WHERE role = :role AND status = :status ORDER BY user_id LIMIT 1'
    );
    $statement->bindValue(':role', $role);
    $statement->bindValue(':status', 'active');
    $statement->execute();
    $id = $statement->fetchColumn();
    if ($id === false) {
        throw new RuntimeException('Missing active user for role ' . $role);
    }

    return (int) $id;
}

function sellable(int $productId): int
{
    return sellable_stock_for_product($productId);
}

function portal_simulated_paid_order(int $customerId): int
{
    $ref = 'SIM-AUDIT-' . bin2hex(random_bytes(3));
    $insert = db()->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :order_ref, \'customer\', \'collection\', \'0910000000\',
            \'25.00\', \'0.00\', \'25.00\', \'SSP\', \'cash_on_collection\', \'paid\', \'confirmed\'
         )'
    );
    $insert->execute(['user_id' => $customerId, 'order_ref' => $ref]);
    $orderId = (int) db()->lastInsertId();
    $payment = db()->prepare(
        'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status)
         VALUES (:order_id, \'simulated\', :reference, \'25.00\', \'SSP\', \'paid\')'
    );
    $payment->execute(['order_id' => $orderId, 'reference' => $ref]);

    return $orderId;
}

if ($phase === 'base') {
    $tz = db()->query('SELECT @@session.time_zone')->fetchColumn();
    check('mysql session timezone matches Africa/Juba offset', $tz === mysql_session_timezone_offset());

    $orders = admin_orders();
    $counts = pharmacist_order_counts($orders);
    $groups = confirmed_order_groups($orders);
    $statusRows = db()->query(
        'SELECT order_status, payment_status, COUNT(*) AS total FROM ' . panda_table('orders') . ' GROUP BY order_status, payment_status'
    )->fetchAll();
    $sqlCounts = [
        'confirmed' => 0,
        'processing' => 0,
        'ready' => 0,
        'out_for_delivery' => 0,
        'completed' => 0,
        'confirmed_unpaid' => 0,
        'confirmed_paid' => 0,
    ];
    foreach ($statusRows as $row) {
        $status = (string) $row['order_status'];
        if (array_key_exists($status, $sqlCounts)) {
            $sqlCounts[$status] += (int) $row['total'];
        }
        if ($status === 'confirmed' && (string) $row['payment_status'] !== 'paid') {
            $sqlCounts['confirmed_unpaid'] += (int) $row['total'];
        }
        if ($status === 'confirmed' && (string) $row['payment_status'] === 'paid') {
            $sqlCounts['confirmed_paid'] += (int) $row['total'];
        }
    }
    check('confirmed count matches orders table', $counts['confirmed'] === $sqlCounts['confirmed']);
    check('processing count matches orders table', $counts['processing'] === $sqlCounts['processing']);
    check('completed count matches orders table', $counts['completed'] === $sqlCounts['completed']);
    check('ready count matches orders table', $counts['ready'] === $sqlCounts['ready']);
    check('out for delivery count matches orders table', $counts['out_for_delivery'] === $sqlCounts['out_for_delivery']);
    check(
        'confirmed splits into awaiting plus paid-not-verified',
        count($groups['all']) === count($groups['awaiting']) + count($groups['eligible']) + count($groups['paid_unverified'])
    );
    check('awaiting payment matches unpaid confirmed rows', count($groups['awaiting']) === $sqlCounts['confirmed_unpaid']);
    check('paid confirmed rows are not labelled awaiting payment', count($groups['paid_unverified']) === $sqlCounts['confirmed_paid']);
    if (!payment_audit_ready(db())) {
        check('eligibility is unavailable without verification columns', $groups['verification_ready'] === false && $groups['eligible'] === []);
    } else {
        check('payment verification columns make eligibility available', $groups['verification_ready'] === true);
        $customerId = role_id('customer');
        $pharmacistId = role_id('pharmacist');
        $simulatedOrderId = portal_simulated_paid_order($customerId);
        $groups = confirmed_order_groups(admin_orders());
        $simulatedEligible = false;
        $simulatedAwaiting = false;
        $simulatedUnverified = false;
        foreach ($groups['eligible'] as $order) {
            if ((int) $order['order_id'] === $simulatedOrderId) {
                $simulatedEligible = true;
            }
        }
        foreach ($groups['awaiting'] as $order) {
            if ((int) $order['order_id'] === $simulatedOrderId) {
                $simulatedAwaiting = true;
            }
        }
        foreach ($groups['paid_unverified'] as $order) {
            if ((int) $order['order_id'] === $simulatedOrderId) {
                $simulatedUnverified = true;
            }
        }
        $verifiedBy = db()->prepare('SELECT verified_by FROM ' . panda_table('payments') . ' WHERE order_id = :order_id');
        $verifiedBy->execute(['order_id' => $simulatedOrderId]);
        $simulatedAdvance = apply_order_status($simulatedOrderId, 'processing', $pharmacistId, 'must not prepare a simulated payment');
        check(
            'simulated paid references are not eligible to prepare',
            $simulatedEligible === false
                && $simulatedAwaiting === false
                && $simulatedUnverified === true
                && $verifiedBy->fetchColumn() === null
                && ($simulatedAdvance['ok'] ?? true) === false
                && (string) db()->query('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $simulatedOrderId)->fetchColumn() === 'confirmed'
        );
    }

    $pendingSql = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('prescriptions') . " WHERE status = 'pending'")->fetchColumn();
    check('pending prescriptions match the prescription table', count(pending_prescription_rows()) === $pendingSql);

    $catalogue = stock_catalogue();
    $stockAgrees = true;
    foreach ($catalogue as $product) {
        if ((int) $product['stock_qty'] !== sellable((int) $product['product_id'])) {
            $stockAgrees = false;
            break;
        }
    }
    check('inventory sellable quantities match stock records', $catalogue !== [] && $stockAgrees);

    $movements = recent_stock_movements(20);
    $movementOk = $movements !== [];
    foreach ($movements as $movement) {
        if (!in_array((string) $movement['reason'], ['order', 'return', 'restock'], true)) {
            $movementOk = false;
        }
        if (stock_movement_reason_label((string) $movement['reason']) === '') {
            $movementOk = false;
        }
        if (!isset($movement['created_at'], $movement['change_qty'])) {
            $movementOk = false;
        }
        if (array_key_exists('order_ref', $movement) && $movement['order_ref'] !== null && (string) $movement['order_ref'] === '') {
            $movementOk = false;
        }
    }
    check('stock movements expose a date, quantity, reason, and order reference when present', $movementOk);

    $product = null;
    foreach (stock_catalogue() as $row) {
        if ((int) $row['is_active'] === 1 && (int) $row['stock_qty'] >= 1) {
            $product = $row;
            break;
        }
    }
    if ($product === null) {
        throw new RuntimeException('No sellable product is available for the stock test.');
    }
    $productId = (int) $product['product_id'];
    $before = sellable($productId);
    $customerId = role_id('customer');
    $pharmacistId = role_id('pharmacist');
    $ref = 'AUDIT-STOCK-' . bin2hex(random_bytes(3));
    $pdo = db();
    $pdo->beginTransaction();
    $insert = $pdo->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :order_ref, \'customer\', \'collection\', \'0910000000\',
            \'10.00\', \'0.00\', \'10.00\', \'cash_on_collection\', \'unpaid\', \'awaiting_payment\'
         )'
    );
    $insert->execute(['user_id' => $customerId, 'order_ref' => $ref]);
    $orderId = (int) $pdo->lastInsertId();
    $item = $pdo->prepare(
        'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
         VALUES (:order_id, :product_id, 1, \'10.00\', \'10.00\')'
    );
    $item->execute(['order_id' => $orderId, 'product_id' => $productId]);
    $reserved = deduct_order_stock($pdo, $orderId, $customerId);
    if (($reserved['ok'] ?? false) !== true) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
    }
    $afterReserve = sellable($productId);
    $firstClose = apply_order_status($orderId, 'cancelled', $pharmacistId, 'audit cancel');
    $afterRestore = sellable($productId);
    $secondClose = apply_order_status($orderId, 'cancelled', $pharmacistId, 'audit cancel again');
    $afterSecond = sellable($productId);
    $returnCount = db()->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('stock_movements') . ' WHERE order_id = :order_id AND reason = \'return\''
    );
    $returnCount->execute(['order_id' => $orderId]);
    check('placement reserves one pack', ($reserved['ok'] ?? false) === true && $afterReserve === $before - 1);
    check('cancellation restores that pack once', ($firstClose['ok'] ?? false) === true && $afterRestore === $before);
    check('a second cancellation does not restore stock again', ($secondClose['ok'] ?? false) === false && $afterSecond === $before && (int) $returnCount->fetchColumn() === 1);

    $today = new DateTimeImmutable('2026-12-06');
    $bandFor = static function (string $modifier) use ($today): string {
        return expiry_band($today->modify($modifier)->format('Y-m-d'), $today);
    };
    check('expired yesterday', $bandFor('-1 day') === 'expired');
    check('expires today', $bandFor('+0 days') === 'within_30');
    check('expires in 30 days', $bandFor('+30 days') === 'within_30');
    check('expires in 31 days', $bandFor('+31 days') === 'within_60');
    check('expires in 60 days', $bandFor('+60 days') === 'within_60');
    check('expires in 61 days', $bandFor('+61 days') === 'within_90');
    check('expires in 90 days', $bandFor('+90 days') === 'within_90');
    check('expires in 91 days', $bandFor('+91 days') === 'later');
    check('missing expiry date', expiry_band(null, $today) === 'unknown' && expiry_band('', $today) === 'unknown');

    $batchRows = expiry_batch_rows();
    $summary = expiry_summary($batchRows);
    $bandsAgree = true;
    foreach (['expired', 'within_30', 'within_60', 'within_90', 'unknown', 'later'] as $band) {
        $filtered = expiry_filter_rows($batchRows, $band, '', false);
        $quantity = 0;
        foreach ($filtered as $row) {
            $quantity += (int) $row['quantity'];
        }
        if (count($filtered) !== $summary[$band]['batches'] || $quantity !== $summary[$band]['quantity']) {
            $bandsAgree = false;
        }
    }
    $unknownSql = db()->query(
        'SELECT COUNT(*) AS batches, COALESCE(SUM(quantity), 0) AS quantity
         FROM ' . panda_table('product_batches') . ' WHERE expiry_date IS NULL AND quantity > 0'
    )->fetch();
    check('expiry summary cards match the filtered batch table', $bandsAgree);
    check(
        'missing expiry dates stay in their own total',
        (int) $unknownSql['batches'] === $summary['unknown']['batches']
        && (int) $unknownSql['quantity'] === $summary['unknown']['quantity']
        && $summary['unknown']['quantity'] > 0
    );

    $alertBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('staff_alerts') . '')->fetchColumn();
    sync_staff_expiry_alerts($batchRows);
    $alertAfterFirst = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('staff_alerts') . '')->fetchColumn();
    sync_staff_expiry_alerts($batchRows);
    $alertAfterSecond = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('staff_alerts') . '')->fetchColumn();
    check('refreshing expiry alerts does not insert duplicates', $alertAfterSecond === $alertAfterFirst && $alertAfterSecond >= $alertBefore);

    $sample = db()->query(
        'SELECT product_id, reorder_level, ' . sellable_stock_expression('p') . ' AS stock_qty
         FROM ' . panda_table('products') . ' p WHERE is_active = 1 ORDER BY product_id LIMIT 1'
    )->fetch();
    $sampleId = (int) $sample['product_id'];
    $originalReorder = (int) $sample['reorder_level'];
    $sampleQty = (int) $sample['stock_qty'];
    $setReorder = db()->prepare('UPDATE ' . panda_table('products') . ' SET reorder_level = :reorder_level WHERE product_id = :product_id');
    $contains = static function (int $id): bool {
        foreach (low_stock_rows() as $row) {
            if ((int) $row['product_id'] === $id) {
                return true;
            }
        }

        return false;
    };
    $setReorder->execute(['reorder_level' => $sampleQty, 'product_id' => $sampleId]);
    $atLevel = $contains($sampleId);
    $setReorder->execute(['reorder_level' => $sampleQty - 1, 'product_id' => $sampleId]);
    $above = $contains($sampleId);
    $setReorder->execute(['reorder_level' => $sampleQty + 1, 'product_id' => $sampleId]);
    $below = $contains($sampleId);
    $setReorder->execute(['reorder_level' => $originalReorder, 'product_id' => $sampleId]);
    check('stock at the reorder level is low', $atLevel);
    check('stock one above the reorder level is not low', $above === false);
    check('stock one below the reorder level is low', $below);
    check('reorder level was restored', (int) db()->query('SELECT reorder_level FROM ' . panda_table('products') . ' WHERE product_id = ' . $sampleId)->fetchColumn() === $originalReorder);

    $lowNow = low_stock_rows();
    check('current catalogue low-stock list is calculated', is_array($lowNow));

    $categoryName = 'Portal audit category ' . bin2hex(random_bytes(3));
    $pharmacistCategory = save_catalog_category(role_id('pharmacist'), 0, [
        'name' => $categoryName,
        'description' => 'Temporary category for the portal audit.',
        'is_active' => true,
    ]);
    $categoryId = (int) ($pharmacistCategory['category_id'] ?? 0);
    $customerCategory = save_catalog_category(role_id('customer'), 0, [
        'name' => $categoryName . ' customer',
        'description' => 'Must not be saved.',
        'is_active' => true,
    ]);
    $clinicCategory = toggle_catalog_category(role_id('clinic'), $categoryId);
    $adminCategory = save_catalog_category(role_id('admin'), $categoryId, [
        'name' => $categoryName . ' updated',
        'description' => 'Updated by an administrator.',
        'is_active' => true,
    ]);
    $customerDelete = delete_catalog_category(role_id('customer'), $categoryId);
    $pharmacistDelete = delete_catalog_category(role_id('pharmacist'), $categoryId);
    $categoryGone = $categoryId > 0
        ? (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('categories') . ' WHERE category_id = ' . $categoryId)->fetchColumn()
        : 1;
    $customerGhost = (int) db()->query(
        'SELECT COUNT(*) FROM ' . panda_table('categories') . ' WHERE name = ' . db()->quote($categoryName . ' customer')
    )->fetchColumn();
    check(
        'only an administrator or pharmacist can change a category',
        ($pharmacistCategory['ok'] ?? false) === true
            && ($customerCategory['ok'] ?? true) === false
            && ($clinicCategory['ok'] ?? true) === false
            && ($adminCategory['ok'] ?? false) === true
            && ($customerDelete['ok'] ?? true) === false
            && ($pharmacistDelete['ok'] ?? false) === true
            && $categoryGone === 0
            && $customerGhost === 0
    );
}

if ($phase === 'verified') {
    if (!payment_audit_ready(db())) {
        fwrite(STDERR, "Verification columns are still missing on the disposable database.\n");
        exit(1);
    }
    if ((int) db()->query("SELECT COUNT(*) FROM " . panda_table('payments') . " WHERE provider_reference LIKE 'SIM-%'")->fetchColumn() === 0) {
        portal_simulated_paid_order(role_id('customer'));
    }
    $orders = admin_orders();
    $groups = confirmed_order_groups($orders);
    $simulatedEligible = false;
    foreach ($groups['eligible'] as $order) {
        $reference = db()->prepare('SELECT provider_reference FROM ' . panda_table('payments') . ' WHERE order_id = :order_id');
        $reference->execute(['order_id' => (int) $order['order_id']]);
        $value = (string) $reference->fetchColumn();
        if (str_starts_with($value, 'SIM-')) {
            $simulatedEligible = true;
        }
    }
    check('verification is available on the disposable copy', $groups['verification_ready'] === true);
    check('legacy simulated payments are not eligible to prepare', $simulatedEligible === false && count($groups['paid_unverified']) >= 1);

    $legacy = db()->query(
        "SELECT verified_by FROM " . panda_table('payments') . " WHERE provider_reference LIKE 'SIM-%' ORDER BY payment_id"
    )->fetchAll();
    $legacyUntouched = $legacy !== [];
    foreach ($legacy as $row) {
        if ($row['verified_by'] !== null) {
            $legacyUntouched = false;
        }
    }
    check('legacy simulated payments were not marked verified', $legacyUntouched);

    $customerId = role_id('customer');
    $pharmacistId = role_id('pharmacist');
    $ref = 'AUDIT-CASH-' . bin2hex(random_bytes(3));
    $insert = db()->prepare(
        'INSERT INTO ' . panda_table('orders') . ' (
            user_id, order_ref, order_type, fulfilment, contact_phone,
            subtotal, delivery_fee, total, payment_method, payment_status, order_status
         ) VALUES (
            :user_id, :order_ref, \'customer\', \'collection\', \'0910000000\',
            \'25.00\', \'0.00\', \'25.00\', \'cash_on_collection\', \'unpaid\', \'confirmed\'
         )'
    );
    $insert->execute(['user_id' => $customerId, 'order_ref' => $ref]);
    $orderId = (int) db()->lastInsertId();
    $receipt = confirm_cash_receipt($orderId, $pharmacistId, [
        'amount' => '25.00',
        'reference' => 'CASH-' . $ref,
        'note' => 'audit receipt',
    ]);
    $groups = confirmed_order_groups(admin_orders());
    $eligibleIds = [];
    foreach ($groups['eligible'] as $order) {
        $eligibleIds[(int) $order['order_id']] = true;
    }
    $event = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('payment_events') . ' WHERE order_id = :order_id AND new_status = \'paid\'');
    $event->execute(['order_id' => $orderId]);
    check('staff cash receipt is eligible to prepare', ($receipt['ok'] ?? false) === true && isset($eligibleIds[$orderId]));
    check('staff cash receipt writes a payment event', (int) $event->fetchColumn() === 1);
    $advance = apply_order_status($orderId, 'processing', $pharmacistId, 'audit prepare');
    check('verified cash receipt can move to processing', ($advance['ok'] ?? false) === true);
    $legacyOrderId = (int) db()->query("SELECT order_id FROM " . panda_table('orders') . " WHERE order_ref = '0014'")->fetchColumn();
    if ($legacyOrderId < 1) {
        $legacyOrderId = portal_simulated_paid_order($customerId);
    }
    $unverifiedAdvance = apply_order_status($legacyOrderId, 'processing', $pharmacistId, 'must not');
    check(
        'simulated paid order cannot move to processing',
        $legacyOrderId > 0
            && ($unverifiedAdvance['ok'] ?? true) === false
            && (string) db()->query('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $legacyOrderId)->fetchColumn() === 'confirmed'
    );
}

echo PHP_EOL . ($failed === 0 ? 'ALL PASSED' : $failed . ' FAILED') . PHP_EOL;
exit($failed === 0 ? 0 : 1);
