<?php

declare(strict_types=1);

/**
 * Removes rows created by one test file.
 * Refuses to run unless the connected database is the dedicated test database.
 */
function panda_assert_isolated_database(string $expected): void
{
    if ($expected === 'panda_pharmacy' || !str_starts_with($expected, 'panda_pharmacy_') || !str_ends_with($expected, '_test')) {
        throw new RuntimeException('Refusing fixture cleanup for an unprotected database.');
    }
    $configured = (string) config('db.name');
    $selected = (string) db()->query('SELECT DATABASE()')->fetchColumn();
    if ($configured !== $expected || $selected !== $expected) {
        throw new RuntimeException('Refusing fixture cleanup against ' . $selected . '.');
    }
}

function panda_remove_test_fixtures(string $expectedDatabase, array $fixtures): void
{
    panda_assert_isolated_database($expectedDatabase);

    $emails = [];
    foreach ($fixtures['emails'] ?? [] as $email) {
        $email = strtolower(trim((string) $email));
        if ($email === '' || !str_ends_with($email, '@example.test')) {
            throw new RuntimeException('A fixture cleanup address is not a test email.');
        }
        $emails[] = $email;
    }
    $emails = array_values(array_unique($emails));

    $userIds = $emails === [] ? [] : panda_fixture_ids(
        'SELECT user_id FROM ' . panda_table('users') . ' WHERE email IN (' . panda_fixture_marks($emails) . ')',
        $emails
    );

    $orderIds = $userIds === [] ? [] : panda_fixture_ids(
        'SELECT order_id FROM ' . panda_table('orders') . ' WHERE user_id IN (' . panda_fixture_marks($userIds) . ')',
        $userIds
    );
    foreach ($fixtures['order_ref_prefixes'] ?? [] as $prefix) {
        $prefix = panda_fixture_prefix((string) $prefix);
        $orderIds = array_merge($orderIds, panda_fixture_ids(
            'SELECT order_id FROM ' . panda_table('orders') . ' WHERE order_ref LIKE ?',
            [$prefix . '%']
        ));
    }
    $orderIds = array_values(array_unique($orderIds));

    $categoryIds = panda_fixture_match_ids('categories', 'category_id', 'name', $fixtures['category_names'] ?? [], $fixtures['category_prefixes'] ?? []);
    $productIds = panda_fixture_match_ids('products', 'product_id', 'name', $fixtures['product_names'] ?? [], $fixtures['product_prefixes'] ?? []);
    if ($categoryIds !== [] && panda_fixture_table('products')) {
        $productIds = array_merge($productIds, panda_fixture_ids(
            'SELECT product_id FROM ' . panda_table('products') . ' WHERE category_id IN (' . panda_fixture_marks($categoryIds) . ')',
            $categoryIds
        ));
    }
    $productIds = array_values(array_unique($productIds));
    $supplierIds = panda_fixture_match_ids('suppliers', 'supplier_id', 'supplier_name', $fixtures['supplier_names'] ?? [], []);

    $batchIds = $productIds === [] || !panda_fixture_table('product_batches') ? [] : panda_fixture_ids(
        'SELECT batch_id FROM ' . panda_table('product_batches') . ' WHERE product_id IN (' . panda_fixture_marks($productIds) . ')',
        $productIds
    );
    $paymentIds = $orderIds === [] || !panda_fixture_table('payments') ? [] : panda_fixture_ids(
        'SELECT payment_id FROM ' . panda_table('payments') . ' WHERE order_id IN (' . panda_fixture_marks($orderIds) . ')',
        $orderIds
    );
    $receiptIds = panda_fixture_related_ids('stock_receipts', 'receipt_id', [
        'product_id' => $productIds,
        'batch_id' => $batchIds,
        'supplier_id' => $supplierIds,
        'received_by' => $userIds,
    ]);
    $adjustmentIds = panda_fixture_related_ids('stock_adjustments', 'adjustment_id', [
        'product_id' => $productIds,
        'batch_id' => $batchIds,
        'adjusted_by' => $userIds,
    ]);

    panda_fixture_delete_notifications($orderIds, $paymentIds, $userIds);
    panda_fixture_delete('payment_events', 'payment_id', $paymentIds);
    panda_fixture_delete('payment_events', 'order_id', $orderIds);
    panda_fixture_delete('payment_events', 'actor_id', $userIds);
    panda_fixture_delete('checkout_requests', 'order_id', $orderIds);
    panda_fixture_delete('customer_notifications', 'order_id', $orderIds);
    panda_fixture_delete('customer_notifications', 'user_id', $userIds);
    panda_fixture_delete('guest_order_access', 'order_id', $orderIds);
    panda_fixture_delete('order_batch_allocations', 'order_id', $orderIds);
    panda_fixture_delete('order_batch_allocations', 'batch_id', $batchIds);
    panda_fixture_delete('stock_movements', 'order_id', $orderIds);
    panda_fixture_delete('stock_movements', 'product_id', $productIds);
    panda_fixture_delete('stock_movements', 'batch_id', $batchIds);
    panda_fixture_delete('stock_movements', 'receipt_id', $receiptIds);
    panda_fixture_delete('stock_movements', 'adjustment_id', $adjustmentIds);
    panda_fixture_delete('stock_movements', 'changed_by', $userIds);
    panda_fixture_delete('stock_adjustments', 'adjustment_id', $adjustmentIds);
    panda_fixture_delete('stock_receipts', 'receipt_id', $receiptIds);
    panda_fixture_delete('product_batches', 'batch_id', $batchIds);
    panda_fixture_delete('order_items', 'order_id', $orderIds);
    panda_fixture_delete('order_items', 'product_id', $productIds);
    panda_fixture_delete('order_status_history', 'order_id', $orderIds);
    panda_fixture_delete('order_status_history', 'changed_by', $userIds);
    panda_fixture_delete('prescriptions', 'order_id', $orderIds);
    panda_fixture_delete('prescriptions', 'uploaded_by', $userIds);
    panda_fixture_delete('prescriptions', 'reviewed_by', $userIds);
    panda_fixture_delete('product_reviews', 'order_id', $orderIds);
    panda_fixture_delete('product_reviews', 'product_id', $productIds);
    panda_fixture_delete('product_reviews', 'user_id', $userIds);
    panda_fixture_delete('payments', 'payment_id', $paymentIds);
    panda_fixture_delete('support_posts', 'user_id', $userIds);
    if ($userIds !== [] && panda_fixture_table('support_threads') && panda_fixture_table('support_posts')) {
        $threadIds = panda_fixture_ids(
            'SELECT thread_id FROM ' . panda_table('support_threads') . ' WHERE user_id IN (' . panda_fixture_marks($userIds) . ')',
            $userIds
        );
        panda_fixture_delete('support_posts', 'thread_id', $threadIds);
        panda_fixture_delete('support_threads', 'thread_id', $threadIds);
    }
    panda_fixture_delete('management_audit_events', 'actor_user_id', $userIds);
    panda_fixture_delete('management_audit_events', 'target_user_id', $userIds);
    panda_fixture_delete('management_audit_events', 'product_id', $productIds);
    panda_fixture_delete('clinic_profiles', 'user_id', $userIds);
    panda_fixture_delete('clinic_profiles', 'approved_by', $userIds);
    panda_fixture_delete('customer_addresses', 'user_id', $userIds);
    panda_fixture_delete('orders', 'order_id', $orderIds);
    if (panda_fixture_table('staff_alerts') && panda_fixture_column('staff_alerts', 'product_id')) {
        panda_fixture_delete('staff_alerts', 'product_id', $productIds);
    }
    panda_fixture_delete('products', 'product_id', $productIds);
    panda_fixture_delete('categories', 'category_id', $categoryIds);
    panda_fixture_delete('suppliers', 'supplier_id', $supplierIds);
    panda_fixture_delete('users', 'user_id', $userIds);

    foreach ($fixtures['setting_keys'] ?? [] as $key) {
        if (!in_array($key, ['expiry_warning_days'], true) || !panda_fixture_table('settings')) {
            continue;
        }
        $delete = db()->prepare('DELETE FROM ' . panda_table('settings') . ' WHERE setting_key = :setting_key');
        $delete->execute(['setting_key' => $key]);
    }
}

function panda_install_fixture_cleanup(string $expectedDatabase, array $fixtures): void
{
    panda_remove_test_fixtures($expectedDatabase, $fixtures);
    register_shutdown_function(static function () use ($expectedDatabase, $fixtures): void {
        panda_remove_test_fixtures($expectedDatabase, $fixtures);
    });
}

function panda_fixture_match_ids(string $table, string $idColumn, string $nameColumn, array $names, array $prefixes): array
{
    if (!panda_fixture_table($table)) {
        return [];
    }
    $ids = [];
    $cleanNames = [];
    foreach ($names as $name) {
        $name = trim((string) $name);
        if ($name !== '') {
            $cleanNames[] = $name;
        }
    }
    if ($cleanNames !== []) {
        $ids = panda_fixture_ids(
            'SELECT ' . $idColumn . ' FROM ' . panda_table($table) . ' WHERE ' . $nameColumn . ' IN (' . panda_fixture_marks($cleanNames) . ')',
            $cleanNames
        );
    }
    foreach ($prefixes as $prefix) {
        $prefix = panda_fixture_prefix((string) $prefix);
        $ids = array_merge($ids, panda_fixture_ids(
            'SELECT ' . $idColumn . ' FROM ' . panda_table($table) . ' WHERE ' . $nameColumn . ' LIKE ?',
            [$prefix . '%']
        ));
    }

    return array_values(array_unique($ids));
}

function panda_fixture_related_ids(string $table, string $idColumn, array $columns): array
{
    if (!panda_fixture_table($table)) {
        return [];
    }
    $ids = [];
    foreach ($columns as $column => $values) {
        if ($values === [] || !panda_fixture_column($table, (string) $column)) {
            continue;
        }
        $ids = array_merge($ids, panda_fixture_ids(
            'SELECT ' . $idColumn . ' FROM ' . panda_table($table) . ' WHERE ' . $column . ' IN (' . panda_fixture_marks($values) . ')',
            $values
        ));
    }

    return array_values(array_unique($ids));
}

function panda_fixture_delete_notifications(array $orderIds, array $paymentIds, array $userIds): void
{
    if (!panda_fixture_table('admin_notifications')) {
        return;
    }
    $notificationIds = [];
    if ($orderIds !== [] && panda_fixture_column('admin_notifications', 'order_id')) {
        $notificationIds = array_merge($notificationIds, panda_fixture_ids(
            'SELECT notification_id FROM ' . panda_table('admin_notifications') . ' WHERE order_id IN (' . panda_fixture_marks($orderIds) . ')',
            $orderIds
        ));
    }
    if ($paymentIds !== [] && panda_fixture_column('admin_notifications', 'payment_id')) {
        $notificationIds = array_merge($notificationIds, panda_fixture_ids(
            'SELECT notification_id FROM ' . panda_table('admin_notifications') . ' WHERE payment_id IN (' . panda_fixture_marks($paymentIds) . ')',
            $paymentIds
        ));
    }
    $notificationIds = array_values(array_unique($notificationIds));
    panda_fixture_delete('admin_notification_reads', 'notification_id', $notificationIds);
    panda_fixture_delete('admin_notification_reads', 'user_id', $userIds);
    panda_fixture_delete('admin_notifications', 'notification_id', $notificationIds);
}

function panda_fixture_delete(string $table, string $column, array $ids): void
{
    if ($ids === [] || !panda_fixture_table($table) || !panda_fixture_column($table, $column)) {
        return;
    }
    $statement = db()->prepare(
        'DELETE FROM ' . panda_table($table) . ' WHERE ' . $column . ' IN (' . panda_fixture_marks($ids) . ')'
    );
    $statement->execute(array_values($ids));
}

function panda_fixture_ids(string $sql, array $params): array
{
    $statement = db()->prepare($sql);
    $statement->execute(array_values($params));

    return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

function panda_fixture_marks(array $values): string
{
    return implode(',', array_fill(0, count($values), '?'));
}

function panda_fixture_prefix(string $prefix): string
{
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 -]{7,80}$/', $prefix) !== 1) {
        throw new RuntimeException('A fixture prefix is not specific enough to clean up.');
    }

    return $prefix;
}

function panda_fixture_table(string $table): bool
{
    static $tables = null;
    if ($tables === null) {
        $tables = [];
        foreach (db()->query('SHOW TABLES') as $row) {
            $tables[strtolower((string) array_values($row)[0])] = true;
        }
    }

    return isset($tables[strtolower(panda_table_name($table))]);
}

function panda_fixture_column(string $table, string $column): bool
{
    static $columns = [];
    $key = strtolower($table);
    if (!isset($columns[$key])) {
        $columns[$key] = [];
        if (panda_fixture_table($table)) {
            foreach (db()->query('SHOW COLUMNS FROM ' . panda_table($table)) as $row) {
                $columns[$key][strtolower((string) $row['Field'])] = true;
            }
        }
    }

    return isset($columns[$key][strtolower($column)]);
}
