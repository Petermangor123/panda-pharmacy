<?php

declare(strict_types=1);

function report_bounds(string $from, string $to): array
{
    $errors = [];
    $start = null;
    $end = null;

    if ($from !== '') {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        if ($parsed === false || $parsed->format('Y-m-d') !== $from) {
            $errors['from'] = 'Enter the start date as YYYY-MM-DD.';
        } else {
            $start = $from . ' 00:00:00';
        }
    }

    if ($to !== '') {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($parsed === false || $parsed->format('Y-m-d') !== $to) {
            $errors['to'] = 'Enter the end date as YYYY-MM-DD.';
        } else {
            $end = $parsed->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        }
    }

    if ($errors === [] && $start !== null && $end !== null && $start >= $end) {
        $errors['to'] = 'The end date is before the start date.';
    }

    return [
        'from' => $from,
        'to' => $to,
        'start' => $errors === [] ? $start : null,
        'end' => $errors === [] ? $end : null,
        'errors' => $errors,
    ];
}

function report_currency_sql(string $currency, string $column = 'currency'): string
{
    if (!in_array($currency, ['GHS', 'SSP'], true)) {
        $currency = 'GHS';
    }

    return ' AND ' . $column . " = '" . $currency . "'";
}

function report_paid_sales(?string $start, ?string $end, string $currency = 'GHS'): string
{
    return report_sum(
        "payment_status = 'paid' AND order_status NOT IN ('cancelled', 'rejected')" . report_currency_sql($currency),
        $start,
        $end
    );
}

function report_confirmed_sales(?string $start, ?string $end, string $currency = 'GHS'): string
{
    return report_sum(
        "order_status IN ('confirmed', 'processing', 'ready', 'out_for_delivery', 'completed')" . report_currency_sql($currency),
        $start,
        $end
    );
}

function report_order_count(?string $start, ?string $end): int
{
    $sql = 'SELECT COUNT(*) FROM ' . panda_table('orders') . ' WHERE 1 = 1';
    $statement = report_statement($sql, $start, $end);
    $statement->execute();

    return (int) $statement->fetchColumn();
}

function report_rows(?string $start, ?string $end): array
{
    $sql = 'SELECT o.order_id, o.order_ref, o.total, o.currency, o.payment_status, o.order_status, o.created_at, ' . order_customer_name_sql() . ' AS full_name
            FROM ' . panda_table('orders') . ' o
            ' . order_customer_join() . '
            WHERE 1 = 1';
    $sql .= report_date_sql($start, $end, 'o.created_at');
    $sql .= ' ORDER BY o.created_at DESC, o.order_id DESC';
    $statement = report_statement($sql, $start, $end, false);
    $statement->execute();

    return $statement->fetchAll();
}

function confirmed_unpaid_orders(): array
{
    return db()->query(
        'SELECT o.order_id, o.order_ref, o.total, o.currency, ' . order_customer_name_sql() . ' AS full_name
         FROM ' . panda_table('orders') . ' o
         ' . order_customer_join() . '
         WHERE o.order_status = \'confirmed\' AND o.payment_status <> \'paid\'
         ORDER BY o.created_at DESC, o.order_id DESC'
    )->fetchAll();
}

function recent_orders(int $limit = 5): array
{
    $limit = max(1, min(20, $limit));

    return db()->query(
        'SELECT o.order_id, o.order_ref, o.order_type, o.user_id, o.fulfilment, o.total, o.currency, o.payment_status,
                o.order_status, o.created_at, ' . order_customer_name_sql() . ' AS full_name,
                cp.facility_name
         FROM ' . panda_table('orders') . ' o
         ' . order_customer_join() . '
         LEFT JOIN ' . panda_table('clinic_profiles') . ' cp ON cp.user_id = o.user_id
         ORDER BY o.created_at DESC, o.order_id DESC
         LIMIT ' . $limit
    )->fetchAll();
}

function report_paid_series(string $startDate, string $endDate): array
{
    $start = $startDate . ' 00:00:00';
    $end = (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    $sql = "SELECT DATE(created_at) AS sale_day, COALESCE(SUM(total), 0) AS amount
            FROM " . panda_table('orders') . "
            WHERE payment_status = 'paid' AND order_status NOT IN ('cancelled', 'rejected')" . report_currency_sql('GHS');
    $sql .= report_date_sql($start, $end);
    $sql .= ' GROUP BY DATE(created_at) ORDER BY sale_day ASC';
    $statement = report_statement($sql, $start, $end, false);
    $statement->execute();
    $found = [];
    foreach ($statement->fetchAll() as $row) {
        $found[(string) $row['sale_day']] = (string) $row['amount'];
    }

    $points = [];
    $cursor = new DateTimeImmutable($startDate);
    $last = new DateTimeImmutable($endDate);
    while ($cursor <= $last) {
        $day = $cursor->format('Y-m-d');
        $points[] = ['day' => $day, 'amount' => $found[$day] ?? '0.00'];
        $cursor = $cursor->modify('+1 day');
    }

    return $points;
}

function admin_dashboard_range(string $preset, string $from, string $to): array
{
    $allowed = ['today', '7', '30', 'month', 'custom'];
    if (!in_array($preset, $allowed, true)) {
        $preset = '7';
    }
    $today = new DateTimeImmutable('today');
    $errors = [];
    $start = $today;
    $end = $today;

    if ($preset === 'today') {
        $start = $today;
        $end = $today;
    } elseif ($preset === '7') {
        $start = $today->modify('-6 days');
        $end = $today;
    } elseif ($preset === '30') {
        $start = $today->modify('-29 days');
        $end = $today;
    } elseif ($preset === 'month') {
        $start = $today->modify('first day of this month');
        $end = $today;
    } else {
        if ($from === '' || $to === '') {
            $errors['from'] = 'Enter both dates for a custom range.';
        }
        $bounds = report_bounds($from, $to);
        $errors = array_merge($errors, $bounds['errors']);
        if ($errors === []) {
            $start = new DateTimeImmutable($bounds['from']);
            $end = new DateTimeImmutable($bounds['to']);
            if ($start->diff($end)->days > 92) {
                $errors['to'] = 'Choose a range of 92 days or fewer.';
            }
        }
    }

    if ($errors !== []) {
        return [
            'preset' => $preset,
            'from' => $from,
            'to' => $to,
            'errors' => $errors,
            'points' => [],
            'total' => '0.00',
            'label' => 'Paid sales',
        ];
    }

    $points = report_paid_series($start->format('Y-m-d'), $end->format('Y-m-d'));
    $total = report_paid_sales(
        $start->format('Y-m-d') . ' 00:00:00',
        $end->modify('+1 day')->format('Y-m-d') . ' 00:00:00'
    );

    return [
        'preset' => $preset,
        'from' => $from,
        'to' => $to,
        'errors' => [],
        'points' => $points,
        'total' => $total,
        'label' => $start->format('j M Y') . ' – ' . $end->format('j M Y'),
    ];
}

function admin_register_counts(): array
{
    $products = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('products') . ' WHERE is_active = 1')->fetchColumn();
    $customers = (int) db()->query("SELECT COUNT(*) FROM " . panda_table('users') . " WHERE role = 'customer'")->fetchColumn();
    $clinics = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('clinic_profiles') . '')->fetchColumn();
    $approved = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('clinic_profiles') . ' WHERE approved_at IS NOT NULL')->fetchColumn();

    return [
        'products' => $products,
        'customers' => $customers,
        'clinics' => $clinics,
        'clinics_approved' => $approved,
    ];
}

function recent_order_activity(int $limit = 6): array
{
    $limit = max(1, min(20, $limit));

    return db()->query(
        'SELECT h.new_status, h.note, h.changed_at, u.full_name, o.order_id, o.order_ref
         FROM ' . panda_table('order_status_history') . ' h
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = h.order_id
         LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = h.changed_by
         ORDER BY h.changed_at DESC, h.history_id DESC
         LIMIT ' . $limit
    )->fetchAll();
}

function pending_prescription_rows(): array
{
    return db()->query(
        'SELECT p.prescription_id, p.order_id, o.order_ref, ' . order_customer_name_sql() . ' AS full_name, p.uploaded_at
         FROM ' . panda_table('prescriptions') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         ' . order_customer_join() . '
         WHERE p.status = \'pending\'
         ORDER BY p.uploaded_at ASC, p.prescription_id ASC'
    )->fetchAll();
}

function pending_clinic_rows(): array
{
    return db()->query(
        'SELECT u.user_id, u.email, c.facility_name, u.created_at
         FROM ' . panda_table('clinic_profiles') . ' c
         INNER JOIN ' . panda_table('users') . ' u ON u.user_id = c.user_id
         WHERE c.approved_at IS NULL AND u.status = \'pending\'
         ORDER BY u.created_at ASC, u.user_id ASC'
    )->fetchAll();
}

function low_stock_rows(): array
{
    return db()->query(
        'SELECT p.product_id, p.name, ' . sellable_stock_expression('p') . ' AS stock_qty, p.reorder_level
         FROM ' . panda_table('products') . ' p
         WHERE p.catalogue_state = \'current\' AND p.is_active = 1 AND ' . sellable_stock_expression('p') . ' <= p.reorder_level
         ORDER BY stock_qty ASC, p.name ASC'
    )->fetchAll();
}

function managed_accounts(): array
{
    return db()->query(
        'SELECT u.user_id, u.full_name, u.email, u.role, u.status, u.created_at,
                c.facility_name, c.approved_at
         FROM ' . panda_table('users') . ' u
         LEFT JOIN ' . panda_table('clinic_profiles') . ' c ON c.user_id = u.user_id
         ORDER BY u.role ASC, u.full_name ASC, u.user_id ASC'
    )->fetchAll();
}

function set_account_status(int $userId, string $status, int $actorId): array
{
    if (!in_array($status, ['active', 'suspended'], true)) {
        return ['ok' => false, 'error' => 'That account status is not available.'];
    }
    if ($userId === $actorId) {
        return ['ok' => false, 'error' => 'You cannot change your own account from this page.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_admin_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change an account from this role.'];
        }

        $statement = $pdo->prepare(
            'SELECT u.user_id, u.full_name, u.role, u.status, c.approved_at
             FROM ' . panda_table('users') . ' u
             LEFT JOIN ' . panda_table('clinic_profiles') . ' c ON c.user_id = u.user_id
             WHERE u.user_id = :user_id
             FOR UPDATE'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->execute();
        $account = $statement->fetch();
        if ($account === false) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That account was not found.'];
        }
        if ($account['role'] === 'admin') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'An administrator account is not changed here.'];
        }
        if ($account['role'] === 'clinic' && $account['approved_at'] === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Review this facility registration on the Clinics page. Account suspension does not approve or decline it.'];
        }
        if ((string) $account['status'] === $status) {
            $pdo->commit();
            return ['ok' => true, 'message' => 'The account already has that status.'];
        }

        $update = $pdo->prepare('UPDATE ' . panda_table('users') . ' SET status = :status WHERE user_id = :user_id');
        $update->bindValue(':status', $status);
        $update->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $update->execute();
        record_management_event($pdo, [
            'action' => $status === 'suspended' ? 'account_suspended' : 'account_reactivated',
            'actor_user_id' => $actorId,
            'target_user_id' => $userId,
            'target_name' => (string) $account['full_name'],
            'previous' => ['status' => (string) $account['status']],
            'new' => ['status' => $status],
        ]);
        $pdo->commit();

        return ['ok' => true, 'message' => 'The account status was updated.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function managed_customer_accounts(): array
{
    return db()->query(
        "SELECT user_id, full_name, email, status, created_at
         FROM " . panda_table('users') . "
         WHERE role = 'customer'
         ORDER BY full_name ASC, user_id ASC"
    )->fetchAll();
}

function set_customer_account_status(int $userId, string $status, int $actorId): array
{
    if (!in_array($status, ['active', 'suspended'], true)) {
        return ['ok' => false, 'error' => 'That account status is not available.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change a customer account from this role.'];
        }

        $statement = $pdo->prepare(
            'SELECT user_id, full_name, role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id FOR UPDATE'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->execute();
        $account = $statement->fetch();
        if ($account === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That account was not found.'];
        }
        if ((string) $account['role'] !== 'customer') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You can only suspend or reactivate a customer account.'];
        }
        if ($userId === $actorId) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change your own account from this page.'];
        }
        if ((string) $account['status'] === $status) {
            $pdo->commit();

            return ['ok' => true, 'message' => 'The account already has that status.'];
        }

        $update = $pdo->prepare('UPDATE ' . panda_table('users') . ' SET status = :status WHERE user_id = :user_id AND role = \'customer\'');
        $update->bindValue(':status', $status);
        $update->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $update->execute();
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You can only suspend or reactivate a customer account.'];
        }
        record_management_event($pdo, [
            'action' => $status === 'suspended' ? 'account_suspended' : 'account_reactivated',
            'actor_user_id' => $actorId,
            'target_user_id' => $userId,
            'target_name' => (string) $account['full_name'],
            'previous' => ['status' => (string) $account['status']],
            'new' => ['status' => $status],
        ]);
        $pdo->commit();

        return ['ok' => true, 'message' => 'The customer account status was updated.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function report_sum(string $where, ?string $start, ?string $end): string
{
    $sql = 'SELECT COALESCE(SUM(total), 0) FROM ' . panda_table('orders') . ' WHERE ' . $where;
    $statement = report_statement($sql, $start, $end);
    $statement->execute();
    $value = $statement->fetchColumn();

    return $value === false ? '0.00' : (string) $value;
}

function report_statement(string $sql, ?string $start, ?string $end, bool $appendDates = true): PDOStatement
{
    if ($appendDates) {
        $sql .= report_date_sql($start, $end);
    }
    $statement = db()->prepare($sql);
    if ($start !== null) {
        $statement->bindValue(':range_start', $start);
    }
    if ($end !== null) {
        $statement->bindValue(':range_end', $end);
    }

    return $statement;
}

function report_date_sql(?string $start, ?string $end, string $column = 'created_at'): string
{
    $sql = '';
    if ($start !== null) {
        $sql .= ' AND ' . $column . ' >= :range_start';
    }
    if ($end !== null) {
        $sql .= ' AND ' . $column . ' < :range_end';
    }

    return $sql;
}

function report_paid_line_sql(bool $cancelledOnly = false): string
{
    $sql = "o.payment_status = 'paid'
            AND EXISTS (
                SELECT 1 FROM " . panda_table('payments') . " py
                WHERE py.order_id = o.order_id AND py.status = 'paid'
            )";
    if ($cancelledOnly) {
        $sql .= " AND o.order_status IN ('cancelled', 'rejected')";
    }

    return $sql;
}

function report_product_sales(?string $start, ?string $end, ?string $startDate = null, ?string $endDate = null, string $currency = 'GHS'): array
{
    $where = report_paid_line_sql() . report_currency_sql($currency, 'o.currency');
    $dates = report_date_sql($start, $end, 'o.created_at');
    $products = report_product_grouped(
        'SELECT p.product_id, p.name, c.name AS category_name,
                COALESCE(SUM(oi.quantity), 0) AS units,
                COALESCE(SUM(oi.line_total), 0) AS revenue
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = oi.order_id
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         WHERE ' . $where . $dates . '
         GROUP BY p.product_id, p.name, c.name
         ORDER BY revenue DESC, units DESC, p.name ASC',
        $start,
        $end
    );
    $categories = report_product_grouped(
        'SELECT c.category_id, c.name,
                COALESCE(SUM(oi.quantity), 0) AS units,
                COALESCE(SUM(oi.line_total), 0) AS revenue
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = oi.order_id
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         WHERE ' . $where . $dates . '
         GROUP BY c.category_id, c.name
         ORDER BY revenue DESC, c.name ASC',
        $start,
        $end
    );
    $totals = report_product_totals($where, $start, $end);
    $cancelled = report_product_totals(report_paid_line_sql(true) . report_currency_sql($currency, 'o.currency'), $start, $end);
    $byQuantity = $products;
    usort($byQuantity, static function (array $left, array $right): int {
        $units = (int) $right['units'] <=> (int) $left['units'];
        if ($units !== 0) {
            return $units;
        }

        return strcmp((string) $left['name'], (string) $right['name']);
    });

    return [
        'products' => $products,
        'by_quantity' => $byQuantity,
        'categories' => $categories,
        'trend' => report_product_trend($where, $start, $end, $startDate, $endDate),
        'units' => $totals['units'],
        'revenue' => $totals['revenue'],
        'orders' => $totals['orders'],
        'cancelled_units' => $cancelled['units'],
        'cancelled_revenue' => $cancelled['revenue'],
        'cancelled_orders' => $cancelled['orders'],
        'currency' => in_array($currency, ['GHS', 'SSP'], true) ? $currency : 'GHS',
    ];
}

function report_product_grouped(string $sql, ?string $start, ?string $end): array
{
    $statement = report_statement($sql, $start, $end, false);
    $statement->execute();

    return $statement->fetchAll();
}

function report_product_totals(string $where, ?string $start, ?string $end): array
{
    $sql = 'SELECT COALESCE(SUM(oi.line_total), 0) AS revenue,
                   COALESCE(SUM(oi.quantity), 0) AS units,
                   COUNT(DISTINCT o.order_id) AS orders
            FROM ' . panda_table('order_items') . ' oi
            INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = oi.order_id
            WHERE ' . $where . report_date_sql($start, $end, 'o.created_at');
    $statement = report_statement($sql, $start, $end, false);
    $statement->execute();
    $row = $statement->fetch();

    return [
        'revenue' => $row === false ? '0.00' : (string) $row['revenue'],
        'units' => $row === false ? 0 : (int) $row['units'],
        'orders' => $row === false ? 0 : (int) $row['orders'],
    ];
}

function report_product_trend(string $where, ?string $start, ?string $end, ?string $startDate, ?string $endDate): array
{
    $sql = 'SELECT DATE(o.created_at) AS sale_day,
                   COALESCE(SUM(oi.line_total), 0) AS revenue,
                   COALESCE(SUM(oi.quantity), 0) AS units
            FROM ' . panda_table('order_items') . ' oi
            INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = oi.order_id
            WHERE ' . $where . report_date_sql($start, $end, 'o.created_at') . '
            GROUP BY DATE(o.created_at)
            ORDER BY sale_day ASC';
    $statement = report_statement($sql, $start, $end, false);
    $statement->execute();
    $found = [];
    foreach ($statement->fetchAll() as $row) {
        $found[(string) $row['sale_day']] = [
            'revenue' => (string) $row['revenue'],
            'units' => (int) $row['units'],
        ];
    }

    if ($startDate === null || $endDate === null) {
        $points = [];
        foreach ($found as $day => $values) {
            $points[] = ['day' => $day, 'revenue' => $values['revenue'], 'units' => $values['units']];
        }

        return $points;
    }

    $cursor = new DateTimeImmutable($startDate);
    $last = new DateTimeImmutable($endDate);
    if ($cursor->diff($last)->days > 92) {
        $points = [];
        foreach ($found as $day => $values) {
            $points[] = ['day' => $day, 'revenue' => $values['revenue'], 'units' => $values['units']];
        }

        return $points;
    }

    $points = [];
    while ($cursor <= $last) {
        $day = $cursor->format('Y-m-d');
        $points[] = [
            'day' => $day,
            'revenue' => $found[$day]['revenue'] ?? '0.00',
            'units' => $found[$day]['units'] ?? 0,
        ];
        $cursor = $cursor->modify('+1 day');
    }

    return $points;
}

function report_csv_field(string $value): string
{
    if (strpbrk($value, ",\"\r\n") !== false) {
        return '"' . str_replace('"', '""', $value) . '"';
    }

    return $value;
}

function report_product_csv(array $bundle): string
{
    $currency = (string) ($bundle['currency'] ?? 'GHS');
    if (!in_array($currency, ['GHS', 'SSP'], true)) {
        $currency = 'GHS';
    }
    $lines = ['Product,Category,Units sold,Revenue ' . $currency];
    foreach ($bundle['products'] as $row) {
        $lines[] = implode(',', [
            report_csv_field((string) $row['name']),
            report_csv_field((string) $row['category_name']),
            (string) (int) $row['units'],
            number_format((float) $row['revenue'], 2, '.', ''),
        ]);
    }
    $lines[] = implode(',', [
        'Total',
        '',
        (string) (int) $bundle['units'],
        number_format((float) $bundle['revenue'], 2, '.', ''),
    ]);

    return implode("\r\n", $lines) . "\r\n";
}
