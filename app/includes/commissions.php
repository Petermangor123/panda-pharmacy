<?php

declare(strict_types=1);

/**
 * Internal seller-paid commission.
 * 500 basis points is 5% of the medicine subtotal. Delivery is excluded.
 * Pesewas use half-up rounding: intdiv(base * bps + 5000, 10000).
 * A completed order cannot be refunded by this application, so earned rows are not reversed here.
 */

function user_can_view_platform_commissions(?array $user): bool
{
    return is_array($user)
        && (string) ($user['role'] ?? '') === 'admin'
        && (string) ($user['status'] ?? '') === 'active';
}

function platform_commissions_ready(PDO $pdo): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $statement->execute(['table_name' => panda_table_name('platform_commissions')]);

    return (int) $statement->fetchColumn() === 1;
}

function platform_commission_rate_bps(): ?int
{
    $raw = trim((string) setting('commission_rate_bps', '500'));
    if (preg_match('/\A(?:0|[1-9]\d{0,4})\z/', $raw) !== 1) {
        return null;
    }
    $bps = (int) $raw;
    if ($bps > 10000) {
        return null;
    }

    return $bps;
}

function commission_amount_minor(int $baseMinor, int $rateBps): ?int
{
    if ($baseMinor < 0 || $rateBps < 0 || $rateBps > 10000) {
        return null;
    }
    if ($rateBps === 0 || $baseMinor === 0) {
        return 0;
    }
    if ($baseMinor > intdiv(PHP_INT_MAX - 5000, $rateBps)) {
        return null;
    }

    return intdiv(($baseMinor * $rateBps) + 5000, 10000);
}

function commission_rate_label(int $bps): string
{
    $whole = intdiv($bps, 100);
    $fraction = $bps % 100;
    if ($fraction === 0) {
        return (string) $whole . '%';
    }

    return $whole . '.' . str_pad((string) $fraction, 2, '0', STR_PAD_LEFT) . '%';
}

/**
 * Write the commission row for an eligible completion. Clinic bulk orders and
 * non-GHS orders are skipped. The caller must already hold the order lock
 * and must roll back when this returns ok=false.
 *
 * @param array<string, mixed> $order
 * @return array{ok: bool, recorded?: bool, error?: string}
 */
function record_order_platform_commission(PDO $pdo, array $order, int $actorId): array
{
    $type = (string) ($order['order_type'] ?? '');
    $currency = strtoupper(trim((string) ($order['currency'] ?? '')));
    if ($type === 'clinic_bulk' || $currency !== 'GHS') {
        return ['ok' => true, 'recorded' => false];
    }
    if ($type !== 'customer') {
        return ['ok' => false, 'error' => 'This order is not eligible for platform commission, so it was not completed.'];
    }
    if ((string) ($order['payment_status'] ?? '') !== 'paid') {
        return ['ok' => false, 'error' => 'Commission is recorded only after payment is confirmed. The order was not completed.'];
    }
    if (in_array((string) ($order['order_status'] ?? ''), ['cancelled', 'rejected', 'completed'], true)) {
        return ['ok' => false, 'error' => 'A closed order does not generate commission. The order was not completed.'];
    }
    if (!platform_commissions_ready($pdo)) {
        return ['ok' => false, 'error' => 'The commission ledger is not installed, so this order was not completed.'];
    }

    $rate = platform_commission_rate_bps();
    if ($rate === null) {
        return ['ok' => false, 'error' => 'The platform commission rate is not valid, so this order was not completed.'];
    }

    $base = ssp_cents((string) ($order['subtotal'] ?? ''));
    if ($base === null) {
        return ['ok' => false, 'error' => 'The medicine subtotal cannot be read, so this order was not completed.'];
    }

    $lines = $pdo->prepare(
        'SELECT line_total FROM ' . panda_table('order_items') . ' WHERE order_id = :order_id FOR UPDATE'
    );
    $lines->bindValue(':order_id', (int) $order['order_id'], PDO::PARAM_INT);
    $lines->execute();
    $sum = 0;
    $count = 0;
    foreach ($lines->fetchAll() as $line) {
        $lineMinor = ssp_cents((string) ($line['line_total'] ?? ''));
        if ($lineMinor === null || $lineMinor > PHP_INT_MAX - $sum) {
            return ['ok' => false, 'error' => 'The medicine lines cannot be totalled, so this order was not completed.'];
        }
        $sum += $lineMinor;
        $count++;
    }
    if ($count < 1 || $sum !== $base) {
        return ['ok' => false, 'error' => 'The medicine subtotal does not match the order lines, so commission was not recorded and the order was not completed.'];
    }

    $amount = commission_amount_minor($base, $rate);
    if ($amount === null || $amount > $base) {
        return ['ok' => false, 'error' => 'The commission could not be calculated, so this order was not completed.'];
    }

    $existing = $pdo->prepare(
        'SELECT commission_id FROM ' . panda_table('platform_commissions') . ' WHERE order_id = :order_id FOR UPDATE'
    );
    $existing->bindValue(':order_id', (int) $order['order_id'], PDO::PARAM_INT);
    $existing->execute();
    if ($existing->fetch() !== false) {
        return ['ok' => false, 'error' => 'This order already has a commission record, so it was not completed again.'];
    }

    $insert = $pdo->prepare(
        'INSERT INTO ' . panda_table('platform_commissions') . '
            (order_id, commission_base, commission_rate_bps, commission_amount, currency, earning_status, recorded_by)
         VALUES
            (:order_id, :commission_base, :commission_rate_bps, :commission_amount, :currency, :earning_status, :recorded_by)'
    );
    $insert->bindValue(':order_id', (int) $order['order_id'], PDO::PARAM_INT);
    $insert->bindValue(':commission_base', minor_to_money($base));
    $insert->bindValue(':commission_rate_bps', $rate, PDO::PARAM_INT);
    $insert->bindValue(':commission_amount', minor_to_money($amount));
    $insert->bindValue(':currency', 'GHS');
    $insert->bindValue(':earning_status', 'earned');
    $insert->bindValue(':recorded_by', $actorId, PDO::PARAM_INT);
    try {
        $insert->execute();
    } catch (PDOException $exception) {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if ($sqlState === '23000' || $driverCode === 1062) {
            return ['ok' => false, 'error' => 'This order already has a commission record, so it was not completed again.'];
        }
        throw $exception;
    }

    return ['ok' => true, 'recorded' => true];
}

/**
 * @return array{ready: bool, orders: int, medicine_sales: string, commission: string, rates: list<int>, rows: list<array<string, mixed>>}
 */
function platform_commission_report(?string $start, ?string $end): array
{
    $empty = [
        'ready' => false,
        'orders' => 0,
        'medicine_sales' => '0.00',
        'commission' => '0.00',
        'rates' => [],
        'rows' => [],
    ];
    $pdo = db();
    if (!platform_commissions_ready($pdo)) {
        return $empty;
    }

    $sql = 'SELECT c.commission_id, c.order_id, c.commission_base, c.commission_rate_bps, c.commission_amount,
                   c.currency, c.earning_status, c.created_at, o.order_ref, o.delivery_fee
            FROM ' . panda_table('platform_commissions') . ' c
            INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = c.order_id
            WHERE 1 = 1';
    if ($start !== null) {
        $sql .= ' AND c.created_at >= :range_start';
    }
    if ($end !== null) {
        $sql .= ' AND c.created_at < :range_end';
    }
    $sql .= ' ORDER BY c.created_at DESC, c.commission_id DESC';
    $statement = $pdo->prepare($sql);
    if ($start !== null) {
        $statement->bindValue(':range_start', $start);
    }
    if ($end !== null) {
        $statement->bindValue(':range_end', $end);
    }
    $statement->execute();
    $rows = $statement->fetchAll();

    $salesMinor = 0;
    $commissionMinor = 0;
    $rates = [];
    foreach ($rows as $row) {
        $base = ssp_cents((string) $row['commission_base']);
        $fee = ssp_cents((string) $row['commission_amount']);
        if ($base === null || $fee === null || $base > PHP_INT_MAX - $salesMinor || $fee > PHP_INT_MAX - $commissionMinor) {
            continue;
        }
        $salesMinor += $base;
        $commissionMinor += $fee;
        $rate = (int) $row['commission_rate_bps'];
        if (!in_array($rate, $rates, true)) {
            $rates[] = $rate;
        }
    }

    return [
        'ready' => true,
        'orders' => count($rows),
        'medicine_sales' => minor_to_money($salesMinor),
        'commission' => minor_to_money($commissionMinor),
        'rates' => $rates,
        'rows' => $rows,
    ];
}
