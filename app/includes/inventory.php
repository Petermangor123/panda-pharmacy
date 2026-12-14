<?php

declare(strict_types=1);

function order_status_transitions(string $status, string $fulfilment, string $paymentStatus): array
{
    $paymentBlocked = in_array($paymentStatus, ['failed', 'cancelled'], true);

    return match ($status) {
        'pending_prescription' => ['cancelled', 'rejected'],
        'awaiting_payment' => $paymentBlocked ? ['cancelled', 'rejected'] : ['confirmed', 'cancelled', 'rejected'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => [$fulfilment === 'delivery' ? 'out_for_delivery' : 'ready', 'cancelled'],
        'ready', 'out_for_delivery' => ['completed', 'cancelled'],
        'completed' => [],
        default => [],
    };
}

function pharmacist_status_choices(string $status, string $fulfilment, string $paymentStatus, bool $paymentAuthorizesFulfilment = false): array
{
    $choices = order_status_transitions($status, $fulfilment, $paymentStatus);
    if ($paymentAuthorizesFulfilment !== true) {
        $blocked = ['confirmed', 'processing', 'ready', 'out_for_delivery', 'completed'];
        $choices = array_values(array_filter(
            $choices,
            static function (string $choice) use ($blocked): bool {
                return !in_array($choice, $blocked, true);
            }
        ));
    }

    return $choices;
}

function order_stock_state(int $orderId): array
{
    $statement = db()->prepare(
        'SELECT reason, COUNT(*) AS movement_count
         FROM ' . panda_table('stock_movements') . '
         WHERE order_id = :order_id AND reason IN (\'order\', \'return\')
         GROUP BY reason'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $state = ['deducted' => false, 'restored' => false];
    foreach ($statement as $row) {
        if ($row['reason'] === 'order' && (int) $row['movement_count'] > 0) {
            $state['deducted'] = true;
        }
        if ($row['reason'] === 'return' && (int) $row['movement_count'] > 0) {
            $state['restored'] = true;
        }
    }

    return $state;
}

function order_history_rows(int $orderId): array
{
    $statement = db()->prepare(
        'SELECT h.old_status, h.new_status, h.note, h.changed_at, u.full_name
         FROM ' . panda_table('order_status_history') . ' h
         LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = h.changed_by
         WHERE h.order_id = :order_id
         ORDER BY h.changed_at ASC, h.history_id ASC'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function pharmacist_order_counts(array $orders): array
{
    $counts = [
        'pending_prescription' => 0,
        'awaiting_payment' => 0,
        'confirmed' => 0,
        'processing' => 0,
        'ready' => 0,
        'out_for_delivery' => 0,
        'completed' => 0,
        'cancelled' => 0,
        'rejected' => 0,
    ];
    foreach ($orders as $order) {
        $status = (string) $order['order_status'];
        if (array_key_exists($status, $counts)) {
            $counts[$status]++;
        }
    }

    return $counts;
}

function stock_movement_reason_label(string $reason): string
{
    return match ($reason) {
        'order' => 'Reserved when the order was placed',
        'return' => 'Restored when the order was closed',
        'restock' => 'Delivery recorded by an administrator',
        default => ucfirst(str_replace('_', ' ', $reason)),
    };
}

function stock_level_label(int $active, int $quantity, int $reorderLevel): string
{
    if ($active !== 1) {
        return 'Hidden';
    }
    if ($quantity < $reorderLevel) {
        return 'Below reorder level';
    }
    if ($quantity === $reorderLevel) {
        return 'At reorder level';
    }

    return 'Above reorder level';
}

function admin_orders(): array
{
    return db()->query(
        'SELECT o.order_id, o.order_ref, o.order_type, o.fulfilment, o.total, o.currency, o.payment_status,
                o.order_status, o.created_at, o.contact_phone, ' . order_customer_name_sql() . ' AS full_name, u.email
         FROM ' . panda_table('orders') . ' o
         ' . order_customer_join() . '
         ORDER BY o.created_at DESC, o.order_id DESC'
    )->fetchAll();
}

function find_admin_order(int $orderId): ?array
{
    $statement = db()->prepare(
        'SELECT o.order_id, o.user_id, o.order_ref, o.order_type, o.fulfilment, o.delivery_address,
                o.contact_phone, o.note, o.subtotal, o.delivery_fee, o.total, o.currency, o.payment_method,
                o.payment_status, o.order_status, o.created_at, ' . order_customer_name_sql() . ' AS full_name, u.email
         FROM ' . panda_table('orders') . ' o
         ' . order_customer_join() . '
         WHERE o.order_id = :order_id'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $order = $statement->fetch();

    return $order === false ? null : $order;
}

function apply_order_status(int $orderId, string $newStatus, int $actorId, string $note): array
{
    $allowed = [
        'pending_prescription', 'awaiting_payment', 'confirmed', 'processing', 'ready',
        'out_for_delivery', 'completed', 'cancelled', 'rejected',
    ];
    if (!in_array($newStatus, $allowed, true)) {
        return ['ok' => false, 'error' => 'That status is not available.'];
    }

    $note = clean_text($note, 255);
    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $actor = $pdo->prepare(
            'SELECT user_id, role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id FOR UPDATE'
        );
        $actor->bindValue(':user_id', $actorId, PDO::PARAM_INT);
        $actor->execute();
        $staff = $actor->fetch();
        if ($staff === false || (string) $staff['status'] !== 'active' || !in_array((string) $staff['role'], ['pharmacist', 'admin'], true)) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'You cannot change an order status.'];
        }

        $orderStatement = $pdo->prepare(
            'SELECT order_id, user_id, order_type, fulfilment, payment_method, payment_status, order_status, order_ref, subtotal, total, currency
             FROM ' . panda_table('orders') . '
             WHERE order_id = :order_id
             FOR UPDATE'
        );
        $orderStatement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $orderStatement->execute();
        $order = $orderStatement->fetch();
        if ($order === false) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That order was not found.'];
        }

        $current = (string) $order['order_status'];
        if ($current === 'completed') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This order is already completed. A fulfilled sale cannot be cancelled or rejected, and its stock is not restored.'];
        }
        $transitions = order_status_transitions($current, (string) $order['fulfilment'], (string) $order['payment_status']);
        if (!in_array($newStatus, $transitions, true)) {
            $pdo->rollBack();
            if ($newStatus === 'confirmed' && in_array((string) $order['payment_status'], ['failed', 'cancelled'], true)) {
                return ['ok' => false, 'error' => 'A failed or cancelled payment cannot confirm the order. Stock was not changed.'];
            }
            if ($newStatus === 'confirmed' && $current === 'pending_prescription') {
                return ['ok' => false, 'error' => 'A prescription review is still required. Stock was not changed.'];
            }

            return ['ok' => false, 'error' => 'That status change is not available.'];
        }

        if (in_array($newStatus, ['confirmed', 'processing', 'ready', 'out_for_delivery', 'completed'], true)) {
            if (in_array($current, ['cancelled', 'rejected'], true)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'A closed order cannot be reopened by a payment update.'];
            }
            if ((string) $order['payment_status'] !== 'paid' || !paid_payment_matches_order($pdo, $order)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'This order cannot move forward until a verified payment for the exact amount due, in ' . row_currency($order) . ', is recorded.'];
            }
        }

        $historyNote = $note;
        if ($newStatus === 'confirmed') {
            $blocked = prescription_blocks_confirmation($pdo, $orderId);
            if ($blocked !== null) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => $blocked];
            }
            $deducted = deduct_order_stock($pdo, $orderId, $actorId);
            if ($deducted['ok'] !== true) {
                $pdo->rollBack();
                return $deducted;
            }
            if ($historyNote === '') {
                $historyNote = ($deducted['already_reserved'] ?? false) === true
                    ? 'Order confirmed. Stock stayed reserved from checkout.'
                    : 'Order confirmed. Stock deducted.';
            }
        } elseif (in_array($newStatus, ['cancelled', 'rejected'], true)) {
            close_pending_payments_for_closed_order($pdo, $order, $actorId);
            $restored = restore_order_stock($pdo, $orderId, $actorId);
            if ($restored['ok'] !== true) {
                $pdo->rollBack();
                return $restored;
            }
            if ($historyNote === '') {
                $historyNote = $restored['restored'] === true
                    ? 'Order closed. Stock restored.'
                    : 'Order closed. No stock had been deducted.';
            }
        } elseif ($historyNote === '') {
            $historyNote = 'Status updated.';
        }

        if ($newStatus === 'completed') {
            $commission = record_order_platform_commission($pdo, $order, $actorId);
            if (($commission['ok'] ?? false) !== true) {
                $pdo->rollBack();

                return $commission;
            }
        }

        $update = $pdo->prepare('UPDATE ' . panda_table('orders') . ' SET order_status = :order_status WHERE order_id = :order_id');
        $update->bindValue(':order_status', $newStatus);
        $update->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $update->execute();

        $history = $pdo->prepare(
            'INSERT INTO ' . panda_table('order_status_history') . ' (order_id, changed_by, old_status, new_status, note)
             VALUES (:order_id, :changed_by, :old_status, :new_status, :note)'
        );
        $history->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $history->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
        $history->bindValue(':old_status', $current);
        $history->bindValue(':new_status', $newStatus);
        $history->bindValue(':note', $historyNote);
        $history->execute();
        customer_notify_status(
            $pdo,
            (int) $order['user_id'],
            $orderId,
            (int) $pdo->lastInsertId(),
            $newStatus,
            (string) $order['order_ref'],
            (string) $order['fulfilment']
        );

        if ($ownsTransaction) {
            $pdo->commit();
        }

        return ['ok' => true];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function normalize_batch_code(string $raw): ?string
{
    $raw = strtoupper(trim($raw));
    if (preg_match('/^[A-Z0-9][A-Z0-9-]{1,39}$/', $raw) !== 1) {
        return null;
    }

    return $raw;
}

function normalize_expiry_date(string $raw): ?string
{
    $raw = trim($raw);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {
        return null;
    }
    if ($parsed < new DateTimeImmutable('today')) {
        return null;
    }

    return $raw;
}

function sync_sellable_stock(PDO $pdo, int $productId): int
{
    $sum = $pdo->prepare(
        'SELECT COALESCE(SUM(quantity), 0)
         FROM ' . panda_table('product_batches') . '
         WHERE product_id = :product_id
           AND (expiry_date IS NULL OR expiry_date >= CURDATE())'
    );
    $sum->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $sum->execute();
    $quantity = (int) $sum->fetchColumn();

    $update = $pdo->prepare('UPDATE ' . panda_table('products') . ' SET stock_qty = :stock_qty WHERE product_id = :product_id');
    $update->bindValue(':stock_qty', $quantity, PDO::PARAM_INT);
    $update->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $update->execute();

    return $quantity;
}

function sellable_stock_expression(string $alias = 'p'): string
{
    static $copy = 0;
    $copy++;
    if (!preg_match('/^[a-z]$/', $alias)) {
        $alias = 'p';
    }
    $exists = 'pb_exists_' . $copy;
    $sum = 'pb_sell_' . $copy;

    return '(CASE WHEN EXISTS (SELECT 1 FROM ' . panda_table('product_batches') . ' ' . $exists . ' WHERE ' . $exists . '.product_id = ' . $alias . '.product_id)
        THEN (SELECT COALESCE(SUM(' . $sum . '.quantity), 0) FROM ' . panda_table('product_batches') . ' ' . $sum . '
              WHERE ' . $sum . '.product_id = ' . $alias . '.product_id
                AND (' . $sum . '.expiry_date IS NULL OR ' . $sum . '.expiry_date >= CURDATE()))
        ELSE ' . $alias . '.stock_qty END)';
}

function sellable_stock_for_product(int $productId): int
{
    $statement = db()->prepare(
        'SELECT ' . sellable_stock_expression('p') . ' AS stock_qty FROM ' . panda_table('products') . ' p WHERE p.product_id = :product_id'
    );
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();
    $value = $statement->fetchColumn();

    return $value === false ? 0 : (int) $value;
}

function product_has_batches(PDO $pdo, int $productId): bool
{
    $statement = $pdo->prepare('SELECT batch_id FROM ' . panda_table('product_batches') . ' WHERE product_id = :product_id LIMIT 1');
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetch() !== false;
}

function allocate_order_batches(PDO $pdo, int $orderId, int $productId, int $quantity): array
{
    if (!product_has_batches($pdo, $productId)) {
        return ['ok' => true, 'tracked' => false];
    }

    $batches = $pdo->prepare(
        'SELECT batch_id, quantity
         FROM ' . panda_table('product_batches') . '
         WHERE product_id = :product_id
           AND quantity > 0
           AND (expiry_date IS NULL OR expiry_date >= CURDATE())
         ORDER BY (expiry_date IS NULL) ASC, expiry_date ASC, batch_id ASC
         FOR UPDATE'
    );
    $batches->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $batches->execute();
    $rows = $batches->fetchAll();

    $available = 0;
    foreach ($rows as $row) {
        $available += (int) $row['quantity'];
    }
    if ($available < $quantity) {
        return ['ok' => false, 'error' => 'Not enough stock that is still in date.'];
    }

    $reduce = $pdo->prepare(
        'UPDATE ' . panda_table('product_batches') . '
         SET quantity = quantity - :taken
         WHERE batch_id = :batch_id AND quantity >= :minimum_qty'
    );
    $findAllocation = $pdo->prepare(
        'SELECT allocation_id, quantity
         FROM ' . panda_table('order_batch_allocations') . '
         WHERE order_id = :order_id AND batch_id = :batch_id
         FOR UPDATE'
    );
    $insertAllocation = $pdo->prepare(
        'INSERT INTO ' . panda_table('order_batch_allocations') . ' (order_id, batch_id, quantity)
         VALUES (:order_id, :batch_id, :quantity)'
    );
    $updateAllocation = $pdo->prepare(
        'UPDATE ' . panda_table('order_batch_allocations') . ' SET quantity = quantity + :quantity WHERE allocation_id = :allocation_id'
    );

    $remaining = $quantity;
    foreach ($rows as $row) {
        if ($remaining < 1) {
            break;
        }
        $taken = min($remaining, (int) $row['quantity']);
        $reduce->bindValue(':taken', $taken, PDO::PARAM_INT);
        $reduce->bindValue(':minimum_qty', $taken, PDO::PARAM_INT);
        $reduce->bindValue(':batch_id', (int) $row['batch_id'], PDO::PARAM_INT);
        $reduce->execute();
        if ($reduce->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'Not enough stock that is still in date.'];
        }

        $findAllocation->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $findAllocation->bindValue(':batch_id', (int) $row['batch_id'], PDO::PARAM_INT);
        $findAllocation->execute();
        $existing = $findAllocation->fetch();
        if ($existing === false) {
            $insertAllocation->bindValue(':order_id', $orderId, PDO::PARAM_INT);
            $insertAllocation->bindValue(':batch_id', (int) $row['batch_id'], PDO::PARAM_INT);
            $insertAllocation->bindValue(':quantity', $taken, PDO::PARAM_INT);
            $insertAllocation->execute();
        } else {
            $updateAllocation->bindValue(':quantity', $taken, PDO::PARAM_INT);
            $updateAllocation->bindValue(':allocation_id', (int) $existing['allocation_id'], PDO::PARAM_INT);
            $updateAllocation->execute();
        }
        $remaining -= $taken;
    }

    sync_sellable_stock($pdo, $productId);

    return ['ok' => true, 'tracked' => true];
}

function restore_order_batches(PDO $pdo, int $orderId, int $productId, int $quantity): void
{
    if (!product_has_batches($pdo, $productId)) {
        $update = $pdo->prepare('UPDATE ' . panda_table('products') . ' SET stock_qty = stock_qty + :quantity WHERE product_id = :product_id');
        $update->bindValue(':quantity', $quantity, PDO::PARAM_INT);
        $update->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $update->execute();

        return;
    }

    $allocations = $pdo->prepare(
        'SELECT a.allocation_id, a.batch_id, a.quantity
         FROM ' . panda_table('order_batch_allocations') . ' a
         INNER JOIN ' . panda_table('product_batches') . ' b ON b.batch_id = a.batch_id
         WHERE a.order_id = :order_id AND b.product_id = :product_id
         FOR UPDATE'
    );
    $allocations->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $allocations->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $allocations->execute();
    $rows = $allocations->fetchAll();

    if ($rows !== []) {
        $add = $pdo->prepare('UPDATE ' . panda_table('product_batches') . ' SET quantity = quantity + :quantity WHERE batch_id = :batch_id');
        $remove = $pdo->prepare('DELETE FROM ' . panda_table('order_batch_allocations') . ' WHERE allocation_id = :allocation_id');
        foreach ($rows as $row) {
            $add->bindValue(':quantity', (int) $row['quantity'], PDO::PARAM_INT);
            $add->bindValue(':batch_id', (int) $row['batch_id'], PDO::PARAM_INT);
            $add->execute();
            $remove->bindValue(':allocation_id', (int) $row['allocation_id'], PDO::PARAM_INT);
            $remove->execute();
        }
        // Returned packs stay on the original batch, including a batch that has since expired.
        // sync_sellable_stock leaves expired packs out of the quantity available for sale.
        sync_sellable_stock($pdo, $productId);

        return;
    }

    $opening = $pdo->prepare(
        'SELECT batch_id FROM ' . panda_table('product_batches') . ' WHERE product_id = :product_id AND batch_code = \'UNRECORDED\' FOR UPDATE'
    );
    $opening->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $opening->execute();
    $batch = $opening->fetch();
    if ($batch === false) {
        $insert = $pdo->prepare(
            'INSERT INTO ' . panda_table('product_batches') . ' (product_id, batch_code, expiry_date, quantity)
             VALUES (:product_id, \'UNRECORDED\', NULL, :quantity)'
        );
        $insert->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $insert->bindValue(':quantity', $quantity, PDO::PARAM_INT);
        $insert->execute();
    } else {
        $add = $pdo->prepare('UPDATE ' . panda_table('product_batches') . ' SET quantity = quantity + :quantity WHERE batch_id = :batch_id');
        $add->bindValue(':quantity', $quantity, PDO::PARAM_INT);
        $add->bindValue(':batch_id', (int) $batch['batch_id'], PDO::PARAM_INT);
        $add->execute();
    }
    sync_sellable_stock($pdo, $productId);
}

function normalize_received_date(string $raw): ?string
{
    $raw = trim($raw);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {
        return null;
    }
    if ($parsed < new DateTimeImmutable('2000-01-01') || $parsed > new DateTimeImmutable('today')) {
        return null;
    }

    return $raw;
}

function normalize_delivery_expiry(string $raw, string $receivedOn): ?string
{
    $raw = trim($raw);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    $received = DateTimeImmutable::createFromFormat('!Y-m-d', $receivedOn);
    if ($parsed === false || $received === false || $parsed->format('Y-m-d') !== $raw) {
        return null;
    }
    if ($parsed < $received) {
        return null;
    }

    return $raw;
}

function stock_submission_hash(string $submissionKey): ?string
{
    $submissionKey = strtolower(trim($submissionKey));
    if (preg_match('/^[a-f0-9]{32}$/', $submissionKey) !== 1) {
        return null;
    }

    return hash('sha256', 'panda-stock:' . $submissionKey);
}

function stock_movement_label(string $reason, mixed $receiptId = null): string
{
    if ($reason === 'restock' && ($receiptId === null || $receiptId === '')) {
        return 'Opening stock';
    }

    return match ($reason) {
        'order' => 'Reserved',
        'return' => 'Stock restored',
        'restock' => 'Stock received',
        'adjustment' => 'Stock adjusted',
        default => ucfirst(str_replace('_', ' ', $reason)),
    };
}

function stock_adjustment_reasons(): array
{
    return [
        'damaged' => 'Damaged stock',
        'expired' => 'Expired stock',
        'count_correction' => 'Physical stock-count correction',
        'supplier_discrepancy' => 'Supplier discrepancy',
        'other' => 'Other',
    ];
}

function active_inventory_actor(PDO $pdo, int $actorId): ?array
{
    return management_event_actor($pdo, $actorId, ['admin', 'pharmacist']);
}

function receive_product_batch(PDO $pdo, int $productId, string $batchCode, string $expiryDate, int $quantity, int $actorId, array $options = []): array
{
    $receivedOn = isset($options['received_on']) ? (string) $options['received_on'] : '';
    $batchCode = normalize_batch_code($batchCode) ?? '';
    $expiryDate = $receivedOn !== ''
        ? (normalize_delivery_expiry($expiryDate, $receivedOn) ?? '')
        : (normalize_expiry_date($expiryDate) ?? '');
    if ($batchCode === '') {
        return ['ok' => false, 'error' => 'Enter a batch code using letters, numbers, and hyphens.'];
    }
    if ($expiryDate === '') {
        return ['ok' => false, 'error' => $receivedOn !== ''
            ? 'Enter an expiry date that is not earlier than the date received.'
            : 'Enter an expiry date that is today or later.'];
    }
    if ($quantity < 1 || $quantity > 1000000) {
        return ['ok' => false, 'error' => 'Enter a whole number of packs to add.'];
    }

    $product = $pdo->prepare('SELECT product_id, name FROM ' . panda_table('products') . ' WHERE product_id = :product_id FOR UPDATE');
    $product->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $product->execute();
    $productRow = $product->fetch();
    if ($productRow === false) {
        return ['ok' => false, 'error' => 'That product was not found.'];
    }

    $existing = $pdo->prepare(
        'SELECT batch_id, expiry_date, quantity
         FROM ' . panda_table('product_batches') . '
         WHERE product_id = :product_id AND batch_code = :batch_code
         FOR UPDATE'
    );
    $existing->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $existing->bindValue(':batch_code', $batchCode);
    $existing->execute();
    $batch = $existing->fetch();

    $batchId = 0;
    if ($batch === false) {
        $insert = $pdo->prepare(
            'INSERT INTO ' . panda_table('product_batches') . ' (product_id, batch_code, expiry_date, received_on, quantity)
             VALUES (:product_id, :batch_code, :expiry_date, :received_on, :quantity)'
        );
        $insert->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $insert->bindValue(':batch_code', $batchCode);
        $insert->bindValue(':expiry_date', $expiryDate);
        if ($receivedOn === '') {
            $insert->bindValue(':received_on', null, PDO::PARAM_NULL);
        } else {
            $insert->bindValue(':received_on', $receivedOn);
        }
        $insert->bindValue(':quantity', $quantity, PDO::PARAM_INT);
        $insert->execute();
        $batchId = (int) $pdo->lastInsertId();
    } else {
        $recorded = $batch['expiry_date'] === null ? '' : substr((string) $batch['expiry_date'], 0, 10);
        if ($recorded !== $expiryDate) {
            return ['ok' => false, 'error' => 'That batch code is already recorded with a different expiry date.'];
        }
        $next = (int) $batch['quantity'] + $quantity;
        if ($next > 1000000) {
            return ['ok' => false, 'error' => 'That batch would go above 1,000,000 packs.'];
        }
        $update = $pdo->prepare(
            'UPDATE ' . panda_table('product_batches') . ' SET quantity = :quantity WHERE batch_id = :batch_id'
        );
        $update->bindValue(':quantity', $next, PDO::PARAM_INT);
        $update->bindValue(':batch_id', (int) $batch['batch_id'], PDO::PARAM_INT);
        $update->execute();
        $batchId = (int) $batch['batch_id'];
        if ($receivedOn !== '') {
            $stamp = $pdo->prepare(
                'UPDATE ' . panda_table('product_batches') . ' SET received_on = :received_on WHERE batch_id = :batch_id AND received_on IS NULL'
            );
            $stamp->bindValue(':received_on', $receivedOn);
            $stamp->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
            $stamp->execute();
        }
    }

    $supplierId = (int) ($options['supplier_id'] ?? 0);
    $submissionHash = (string) ($options['submission_hash'] ?? '');
    $receiptId = null;
    if ($supplierId > 0) {
        if ($receivedOn === '' || $submissionHash === '') {
            return ['ok' => false, 'error' => 'Choose a supplier and submit the delivery form again.'];
        }
        $receipt = $pdo->prepare(
            'INSERT INTO ' . panda_table('stock_receipts') . ' (
                product_id, batch_id, supplier_id, received_by, quantity, received_on, submission_key
             ) VALUES (
                :product_id, :batch_id, :supplier_id, :received_by, :quantity, :received_on, :submission_key
             )'
        );
        $receipt->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $receipt->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
        $receipt->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        $receipt->bindValue(':received_by', $actorId, PDO::PARAM_INT);
        $receipt->bindValue(':quantity', $quantity, PDO::PARAM_INT);
        $receipt->bindValue(':received_on', $receivedOn);
        $receipt->bindValue(':submission_key', $submissionHash);
        $receipt->execute();
        $receiptId = (int) $pdo->lastInsertId();
    }

    $stock = sync_sellable_stock($pdo, $productId);
    if ($stock > 1000000) {
        return ['ok' => false, 'error' => 'That restock would put the quantity above 1,000,000.'];
    }

    $movement = $pdo->prepare(
        'INSERT INTO ' . panda_table('stock_movements') . ' (
            product_id, order_id, batch_id, receipt_id, changed_by, change_qty, reason
         ) VALUES (
            :product_id, NULL, :batch_id, :receipt_id, :changed_by, :change_qty, \'restock\'
         )'
    );
    $movement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $movement->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
    if ($receiptId === null) {
        $movement->bindValue(':receipt_id', null, PDO::PARAM_NULL);
    } else {
        $movement->bindValue(':receipt_id', $receiptId, PDO::PARAM_INT);
    }
    $movement->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
    $movement->bindValue(':change_qty', $quantity, PDO::PARAM_INT);
    $movement->execute();

    return [
        'ok' => true,
        'name' => (string) $productRow['name'],
        'stock_qty' => $stock,
        'batch_id' => $batchId,
        'receipt_id' => $receiptId,
        'movement_id' => (int) $pdo->lastInsertId(),
    ];
}

function deduct_order_stock(PDO $pdo, int $orderId, int $actorId): array
{
    $existing = $pdo->prepare(
        'SELECT movement_id FROM ' . panda_table('stock_movements') . ' WHERE order_id = :order_id AND reason = \'order\' LIMIT 1'
    );
    $existing->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $existing->execute();
    if ($existing->fetch() !== false) {
        return ['ok' => true, 'already_reserved' => true];
    }

    $lines = locked_order_lines($pdo, $orderId);
    foreach ($lines as $line) {
        if ((int) $line['quantity'] > (int) $line['stock_qty']) {
            return ['ok' => false, 'error' => 'Not enough stock of ' . $line['name'] . '. Nothing was deducted.'];
        }
    }

    $update = $pdo->prepare(
        'UPDATE ' . panda_table('products') . '
         SET stock_qty = stock_qty - :quantity
         WHERE product_id = :product_id AND stock_qty >= :minimum_qty'
    );
    $movement = $pdo->prepare(
        'INSERT INTO ' . panda_table('stock_movements') . ' (product_id, order_id, changed_by, change_qty, reason)
         VALUES (:product_id, :order_id, :changed_by, :change_qty, \'order\')'
    );
    foreach ($lines as $line) {
        $allocated = allocate_order_batches($pdo, $orderId, (int) $line['product_id'], (int) $line['quantity']);
        if ($allocated['ok'] !== true) {
            $message = (string) ($allocated['error'] ?? 'Not enough stock.');
            return ['ok' => false, 'error' => $message . ' Nothing was deducted.'];
        }
        if ($allocated['tracked'] !== true) {
            $update->bindValue(':quantity', (int) $line['quantity'], PDO::PARAM_INT);
            $update->bindValue(':minimum_qty', (int) $line['quantity'], PDO::PARAM_INT);
            $update->bindValue(':product_id', (int) $line['product_id'], PDO::PARAM_INT);
            $update->execute();
            if ($update->rowCount() !== 1) {
                return ['ok' => false, 'error' => 'Not enough stock of ' . $line['name'] . '. Nothing was deducted.'];
            }
        }
        $movement->bindValue(':product_id', (int) $line['product_id'], PDO::PARAM_INT);
        $movement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        if ($actorId < 1) {
            $movement->bindValue(':changed_by', null, PDO::PARAM_NULL);
        } else {
            $movement->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
        }
        $movement->bindValue(':change_qty', -1 * (int) $line['quantity'], PDO::PARAM_INT);
        $movement->execute();
    }

    return ['ok' => true, 'already_reserved' => false];
}

function restore_order_stock(PDO $pdo, int $orderId, int $actorId): array
{
    $orderStatus = $pdo->prepare(
        'SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = :order_id FOR UPDATE'
    );
    $orderStatus->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $orderStatus->execute();
    $statusRow = $orderStatus->fetch();
    if ($statusRow === false) {
        return ['ok' => false, 'error' => 'That order was not found.'];
    }
    if ((string) $statusRow['order_status'] === 'completed') {
        return ['ok' => false, 'error' => 'Stock for a completed order is not restored through cancellation or rejection.'];
    }

    $deducted = $pdo->prepare(
        'SELECT movement_id FROM ' . panda_table('stock_movements') . ' WHERE order_id = :order_id AND reason = \'order\' LIMIT 1'
    );
    $deducted->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $deducted->execute();
    if ($deducted->fetch() === false) {
        return ['ok' => true, 'restored' => false];
    }

    $restored = $pdo->prepare(
        'SELECT movement_id FROM ' . panda_table('stock_movements') . ' WHERE order_id = :order_id AND reason = \'return\' LIMIT 1'
    );
    $restored->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $restored->execute();
    if ($restored->fetch() !== false) {
        return ['ok' => true, 'restored' => false];
    }

    $lines = locked_order_lines($pdo, $orderId);
    $movement = $pdo->prepare(
        'INSERT INTO ' . panda_table('stock_movements') . ' (product_id, order_id, changed_by, change_qty, reason)
         VALUES (:product_id, :order_id, :changed_by, :change_qty, \'return\')'
    );
    foreach ($lines as $line) {
        restore_order_batches($pdo, $orderId, (int) $line['product_id'], (int) $line['quantity']);
        $movement->bindValue(':product_id', (int) $line['product_id'], PDO::PARAM_INT);
        $movement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        if ($actorId < 1) {
            $movement->bindValue(':changed_by', null, PDO::PARAM_NULL);
        } else {
            $movement->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
        }
        $movement->bindValue(':change_qty', (int) $line['quantity'], PDO::PARAM_INT);
        $movement->execute();
    }

    return ['ok' => true, 'restored' => true];
}

function customer_order_cancellable(array $order): bool
{
    if ((string) ($order['payment_status'] ?? '') === 'paid') {
        return false;
    }

    return in_array((string) ($order['order_status'] ?? ''), ['pending_prescription', 'awaiting_payment'], true);
}

/**
 * Customer or guest cancellation before fulfilment. Uses the same payment
 * close and stock restoration as a pharmacy cancellation. Paid and completed
 * orders are refused, and no refund is recorded.
 *
 * @return array{ok: bool, error?: string, message?: string, restored?: bool}
 */
function cancel_customer_order(int $orderId, ?int $actorId, bool $asGuest): array
{
    if (($_POST['confirm_cancel'] ?? '') !== 'yes') {
        return ['ok' => false, 'error' => 'Confirm the cancellation before this order is closed.'];
    }
    if ($asGuest) {
        if (guest_granted_order_id() !== $orderId) {
            return ['ok' => false, 'error' => 'Open the order with its access code before cancelling it.'];
        }
    } elseif ($actorId === null || $actorId < 1) {
        return ['ok' => false, 'error' => 'That order is not on this account.'];
    }

    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        if (!$asGuest) {
            $actor = $pdo->prepare(
                'SELECT user_id, role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id FOR UPDATE'
            );
            $actor->bindValue(':user_id', (int) $actorId, PDO::PARAM_INT);
            $actor->execute();
            $account = $actor->fetch();
            if ($account === false || (string) $account['status'] !== 'active' || (string) $account['role'] !== 'customer') {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                return ['ok' => false, 'error' => 'This account cannot cancel an order from this page.'];
            }
        }

        $orderStatement = $pdo->prepare(
            'SELECT order_id, user_id, payment_status, order_status, order_ref, fulfilment
             FROM ' . panda_table('orders') . '
             WHERE order_id = :order_id
             FOR UPDATE'
        );
        $orderStatement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $orderStatement->execute();
        $order = $orderStatement->fetch();
        if ($order === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That order is not on this account.'];
        }
        if ($asGuest) {
            if ($order['user_id'] !== null) {
                $pdo->rollBack();

                return ['ok' => false, 'error' => 'Open the order with its access code before cancelling it.'];
            }
        } elseif ((int) $order['user_id'] !== (int) $actorId) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That order is not on this account.'];
        }

        $current = (string) $order['order_status'];
        if ($current === 'cancelled') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This order is already cancelled.'];
        }
        if (!customer_order_cancellable($order)) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This order can no longer be cancelled here. The pharmacy has to close an order that is paid, completed, or already being prepared.'];
        }

        $historyActor = $asGuest ? 0 : (int) $actorId;
        close_pending_payments_for_closed_order($pdo, $order, $historyActor);
        $restored = restore_order_stock($pdo, $orderId, $historyActor);
        if ($restored['ok'] !== true) {
            $pdo->rollBack();

            return $restored;
        }

        $update = $pdo->prepare(
            'UPDATE ' . panda_table('orders') . ' SET order_status = :order_status
             WHERE order_id = :order_id AND order_status = :current_status'
        );
        $update->bindValue(':order_status', 'cancelled');
        $update->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $update->bindValue(':current_status', $current);
        $update->execute();
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This order is already cancelled.'];
        }

        $history = $pdo->prepare(
            'INSERT INTO ' . panda_table('order_status_history') . ' (order_id, changed_by, old_status, new_status, note)
             VALUES (:order_id, :changed_by, :old_status, :new_status, :note)'
        );
        $history->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        if ($historyActor < 1) {
            $history->bindValue(':changed_by', null, PDO::PARAM_NULL);
        } else {
            $history->bindValue(':changed_by', $historyActor, PDO::PARAM_INT);
        }
        $history->bindValue(':old_status', $current);
        $history->bindValue(':new_status', 'cancelled');
        $history->bindValue(':note', 'Cancelled by the customer.');
        $history->execute();
        customer_notify_status(
            $pdo,
            (int) $order['user_id'],
            $orderId,
            (int) $pdo->lastInsertId(),
            'cancelled',
            (string) $order['order_ref'],
            (string) $order['fulfilment']
        );

        if ($ownsTransaction) {
            $pdo->commit();
        }

        return [
            'ok' => true,
            'restored' => ($restored['restored'] ?? false) === true,
            'message' => 'This order is cancelled. Reserved stock has been returned. Completed payments are not refunded here.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function render_customer_cancel_control(int $orderId, string $actionUrl): void
{
    $GLOBALS['includeCancelConfirm'] = true;
    echo '<form class="mt-3" method="post" action="' . e($actionUrl) . '" data-confirm-cancel="Cancel this order? Reserved stock is returned when it was held. A completed payment is not refunded.">';
    echo csrf_field();
    echo '<input type="hidden" name="action" value="cancel">';
    echo '<input type="hidden" name="order_id" value="' . e((string) $orderId) . '">';
    echo '<input type="hidden" name="confirm_cancel" value="yes">';
    echo '<button class="btn btn-outline-danger" type="submit">Cancel order</button>';
    echo '</form>';
}

function locked_order_lines(PDO $pdo, int $orderId): array
{
    $statement = $pdo->prepare(
        'SELECT oi.product_id, oi.quantity, p.name
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         WHERE oi.order_id = :order_id
         ORDER BY oi.product_id ASC'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $lines = $statement->fetchAll();

    $lock = $pdo->prepare('SELECT stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id FOR UPDATE');
    foreach ($lines as $index => $line) {
        $lock->bindValue(':product_id', (int) $line['product_id'], PDO::PARAM_INT);
        $lock->execute();
        $row = $lock->fetch();
        if ($row === false) {
            throw new RuntimeException('A product on this order is missing.');
        }
        $productId = (int) $line['product_id'];
        $lines[$index]['stock_qty'] = product_has_batches($pdo, $productId)
            ? sync_sellable_stock($pdo, $productId)
            : (int) $row['stock_qty'];
    }

    return $lines;
}

function record_catalog_batch_change(PDO $pdo, int $productId, int $batchId, int $actorId, int $previous, int $next): array
{
    $signed = $next - $previous;
    if ($signed === 0) {
        return ['ok' => true];
    }
    if ($next < 0 || $next > 1000000) {
        return ['ok' => false, 'error' => 'Enter a stock quantity of 0 or more.'];
    }

    $update = $pdo->prepare(
        'UPDATE ' . panda_table('product_batches') . ' SET quantity = :quantity WHERE batch_id = :batch_id AND quantity = :previous_qty'
    );
    $update->bindValue(':quantity', $next, PDO::PARAM_INT);
    $update->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
    $update->bindValue(':previous_qty', $previous, PDO::PARAM_INT);
    $update->execute();
    if ($update->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'The stock quantity could not be updated.'];
    }

    $submissionKey = hash('sha256', 'panda-catalog-stock:' . $productId . ':' . $batchId . ':' . $signed . ':' . bin2hex(random_bytes(16)));
    $adjustment = $pdo->prepare(
        'INSERT INTO ' . panda_table('stock_adjustments') . ' (
            product_id, batch_id, adjusted_by, change_qty, reason, explanation, submission_key
         ) VALUES (
            :product_id, :batch_id, :adjusted_by, :change_qty, \'count_correction\', :explanation, :submission_key
         )'
    );
    $adjustment->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $adjustment->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
    $adjustment->bindValue(':adjusted_by', $actorId, PDO::PARAM_INT);
    $adjustment->bindValue(':change_qty', $signed, PDO::PARAM_INT);
    $adjustment->bindValue(':explanation', 'Stock quantity updated on the medicine record.');
    $adjustment->bindValue(':submission_key', $submissionKey);
    $adjustment->execute();
    $adjustmentId = (int) $pdo->lastInsertId();

    $movement = $pdo->prepare(
        'INSERT INTO ' . panda_table('stock_movements') . ' (
            product_id, order_id, batch_id, adjustment_id, changed_by, change_qty, reason
         ) VALUES (
            :product_id, NULL, :batch_id, :adjustment_id, :changed_by, :change_qty, \'adjustment\'
         )'
    );
    $movement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $movement->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
    $movement->bindValue(':adjustment_id', $adjustmentId, PDO::PARAM_INT);
    $movement->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
    $movement->bindValue(':change_qty', $signed, PDO::PARAM_INT);
    $movement->execute();

    return ['ok' => true];
}

function apply_catalog_stock_target(PDO $pdo, int $productId, int $actorId, int $target, string $batchCode, string $expiryDate, string $receivedOn = ''): array
{
    if (!$pdo->inTransaction()) {
        return ['ok' => false, 'error' => 'The stock quantity could not be updated.'];
    }
    if ($target < 0 || $target > 1000000) {
        return ['ok' => false, 'error' => 'Enter a stock quantity of 0 or more.'];
    }

    $product = $pdo->prepare('SELECT product_id, name, stock_qty FROM ' . panda_table('products') . ' WHERE product_id = :product_id FOR UPDATE');
    $product->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $product->execute();
    $productRow = $product->fetch();
    if ($productRow === false) {
        return ['ok' => false, 'error' => 'That product was not found.'];
    }

    $batches = $pdo->prepare(
        'SELECT batch_id, batch_code, expiry_date, quantity
         FROM ' . panda_table('product_batches') . '
         WHERE product_id = :product_id
         ORDER BY (expiry_date IS NULL) ASC, expiry_date ASC, batch_id ASC
         FOR UPDATE'
    );
    $batches->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $batches->execute();
    $batchRows = $batches->fetchAll();
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $inDate = [];
    foreach ($batchRows as $row) {
        $expiry = $row['expiry_date'] === null ? '' : substr((string) $row['expiry_date'], 0, 10);
        if ($expiry === '' || $expiry >= $today) {
            $inDate[] = $row;
        }
    }

    $current = 0;
    if ($batchRows === []) {
        $current = (int) $productRow['stock_qty'];
    } else {
        foreach ($inDate as $row) {
            $current += (int) $row['quantity'];
        }
    }
    if ($current === $target) {
        return ['ok' => true, 'stock_qty' => $current, 'changed' => false];
    }
    if (active_operations_actor($pdo, $actorId) === null) {
        return ['ok' => false, 'error' => 'You cannot change medicines from this account.'];
    }

    $delta = $target - $current;
    $requestedCode = normalize_batch_code($batchCode);
    $requestedExpiry = normalize_expiry_date($expiryDate);
    $batchAttempt = trim($batchCode) !== '' || trim($expiryDate) !== '';
    if ($delta > 0 && $batchAttempt) {
        if ($requestedCode === null) {
            return ['ok' => false, 'error' => 'Enter a batch code using letters, numbers, and hyphens.'];
        }
        if ($requestedExpiry === null) {
            return ['ok' => false, 'error' => 'Enter an expiry date that is today or later.'];
        }
        $receiveOptions = [];
        $receivedOn = trim($receivedOn);
        if ($receivedOn !== '') {
            $receivedOn = normalize_received_date($receivedOn) ?? '';
            if ($receivedOn === '') {
                return ['ok' => false, 'error' => 'Enter a received date that is not in the future.'];
            }
            $receiveOptions['received_on'] = $receivedOn;
        }
        $received = receive_product_batch($pdo, $productId, $requestedCode, $requestedExpiry, $delta, $actorId, $receiveOptions);
        if ($received['ok'] !== true) {
            return $received;
        }
    } elseif ($delta > 0 && $batchRows !== [] && count($inDate) === 1) {
        $only = $inDate[0];
        $changed = record_catalog_batch_change(
            $pdo,
            $productId,
            (int) $only['batch_id'],
            $actorId,
            (int) $only['quantity'],
            (int) $only['quantity'] + $delta
        );
        if ($changed['ok'] !== true) {
            return $changed;
        }
    } elseif ($delta > 0 && $batchRows === [] && $current > 0) {
        $update = $pdo->prepare(
            'UPDATE ' . panda_table('products') . ' SET stock_qty = :stock_qty WHERE product_id = :product_id AND stock_qty = :previous_qty'
        );
        $update->bindValue(':stock_qty', $target, PDO::PARAM_INT);
        $update->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $update->bindValue(':previous_qty', $current, PDO::PARAM_INT);
        $update->execute();
        if ($update->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'The stock quantity could not be updated.'];
        }
        $movement = $pdo->prepare(
            'INSERT INTO ' . panda_table('stock_movements') . ' (product_id, order_id, changed_by, change_qty, reason)
             VALUES (:product_id, NULL, :changed_by, :change_qty, \'adjustment\')'
        );
        $movement->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $movement->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
        $movement->bindValue(':change_qty', $delta, PDO::PARAM_INT);
        $movement->execute();
    } elseif ($delta > 0) {
        return ['ok' => false, 'error' => 'Enter a batch code and an expiry date for the packs you are adding.'];
    } elseif ($batchRows === []) {
        $update = $pdo->prepare(
            'UPDATE ' . panda_table('products') . ' SET stock_qty = :stock_qty WHERE product_id = :product_id AND stock_qty = :previous_qty'
        );
        $update->bindValue(':stock_qty', $target, PDO::PARAM_INT);
        $update->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $update->bindValue(':previous_qty', $current, PDO::PARAM_INT);
        $update->execute();
        if ($update->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'The stock quantity could not be updated.'];
        }
        $movement = $pdo->prepare(
            'INSERT INTO ' . panda_table('stock_movements') . ' (product_id, order_id, changed_by, change_qty, reason)
             VALUES (:product_id, NULL, :changed_by, :change_qty, \'adjustment\')'
        );
        $movement->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $movement->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
        $movement->bindValue(':change_qty', $delta, PDO::PARAM_INT);
        $movement->execute();
    } else {
        $remaining = -$delta;
        foreach ($inDate as $row) {
            if ($remaining < 1) {
                break;
            }
            $available = (int) $row['quantity'];
            if ($available < 1) {
                continue;
            }
            $taken = min($remaining, $available);
            $changed = record_catalog_batch_change(
                $pdo,
                $productId,
                (int) $row['batch_id'],
                $actorId,
                $available,
                $available - $taken
            );
            if ($changed['ok'] !== true) {
                return $changed;
            }
            $remaining -= $taken;
        }
        if ($remaining > 0) {
            return ['ok' => false, 'error' => 'The stock quantity could not be updated.'];
        }
    }

    $final = product_has_batches($pdo, $productId)
        ? sync_sellable_stock($pdo, $productId)
        : $target;
    if ($final !== $target) {
        return ['ok' => false, 'error' => 'The stock quantity could not be updated.'];
    }

    record_management_event($pdo, [
        'action' => 'stock_adjusted',
        'actor_user_id' => $actorId,
        'product_id' => $productId,
        'product_name' => (string) $productRow['name'],
        'previous' => ['stock_qty' => (string) $current],
        'new' => ['stock_qty' => (string) $final],
    ]);

    return ['ok' => true, 'stock_qty' => $final, 'changed' => true];
}

function restock_product(int $productId, int $quantity, int $actorId, string $batchCode, string $expiryDate): array
{
    if ($productId < 1 || $quantity < 1 || $quantity > 1000000) {
        return ['ok' => false, 'error' => 'Enter a whole number of packs to add.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot record stock from this account.'];
        }
        $result = receive_product_batch($pdo, $productId, $batchCode, $expiryDate, $quantity, $actorId);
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

function product_batches_by_product(): array
{
    $rows = db()->query(
        'SELECT product_id, batch_code, expiry_date, quantity
         FROM ' . panda_table('product_batches') . '
         ORDER BY (expiry_date IS NULL) ASC, expiry_date ASC, batch_code ASC'
    )->fetchAll();
    $grouped = [];
    foreach ($rows as $row) {
        $grouped[(int) $row['product_id']][] = $row;
    }

    return $grouped;
}

function stock_catalogue(): array
{
    return db()->query(
        'SELECT p.product_id, p.name, ' . sellable_stock_expression('p') . ' AS stock_qty, p.reorder_level, p.is_active, p.price_currency, c.name AS category_name
         FROM ' . panda_table('products') . ' p
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         WHERE p.catalogue_state = \'current\'
         ORDER BY p.name ASC'
    )->fetchAll();
}

function recent_stock_movements(int $limit = 30): array
{
    $limit = max(1, min(100, $limit));
    $statement = db()->query(
        'SELECT m.change_qty, m.reason, m.receipt_id, m.created_at, p.name, o.order_ref, u.full_name
         FROM ' . panda_table('stock_movements') . ' m
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = m.product_id
         LEFT JOIN ' . panda_table('orders') . ' o ON o.order_id = m.order_id
         LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = m.changed_by
         ORDER BY m.created_at DESC, m.movement_id DESC
         LIMIT ' . $limit
    );

    return $statement->fetchAll();
}

function stock_receipt_replay(string $submissionHash): ?array
{
    $statement = db()->prepare(
        'SELECT r.receipt_id, r.quantity, r.received_on, p.name, ' . sellable_stock_expression('p') . ' AS stock_qty
         FROM ' . panda_table('stock_receipts') . ' r
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = r.product_id
         WHERE r.submission_key = :submission_key'
    );
    $statement->bindValue(':submission_key', $submissionHash);
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function record_stock_receipt(int $actorId, array $input, string $submissionKey): array
{
    $submissionHash = stock_submission_hash($submissionKey);
    if ($submissionHash === null) {
        return ['ok' => false, 'error' => 'Submit the delivery form again.'];
    }

    $productId = (int) ($input['product_id'] ?? 0);
    $supplierId = (int) ($input['supplier_id'] ?? 0);
    $quantity = parse_quantity(trim((string) ($input['quantity'] ?? '')));
    $batchCode = strtoupper(trim((string) ($input['batch_code'] ?? '')));
    $receivedOn = normalize_received_date((string) ($input['received_on'] ?? ''));
    $expiryInput = trim((string) ($input['expiry_date'] ?? ''));
    if ($productId < 1) {
        return ['ok' => false, 'error' => 'Choose a product.'];
    }
    if ($supplierId < 1) {
        return ['ok' => false, 'error' => 'Choose an active supplier.'];
    }
    if ($quantity === null || $quantity < 1) {
        return ['ok' => false, 'error' => 'Enter a whole number of packs to add.'];
    }
    if ($receivedOn === null) {
        return ['ok' => false, 'error' => 'Enter a received date that is not in the future.'];
    }
    if (normalize_delivery_expiry($expiryInput, $receivedOn) === null) {
        return ['ok' => false, 'error' => 'Enter an expiry date that is not earlier than the date received.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (management_event_actor($pdo, $actorId, ['admin']) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot record a delivery from this account.'];
        }

        $existingKey = $pdo->prepare('SELECT receipt_id FROM ' . panda_table('stock_receipts') . ' WHERE submission_key = :submission_key FOR UPDATE');
        $existingKey->bindValue(':submission_key', $submissionHash);
        $existingKey->execute();
        if ($existingKey->fetch() !== false) {
            $pdo->commit();
            $existing = stock_receipt_replay($submissionHash);

            return [
                'ok' => true,
                'replay' => true,
                'message' => 'This delivery was already recorded.',
                'name' => (string) ($existing['name'] ?? ''),
                'stock_qty' => (int) ($existing['stock_qty'] ?? 0),
            ];
        }

        $supplier = $pdo->prepare('SELECT supplier_id, supplier_name, is_active FROM ' . panda_table('suppliers') . ' WHERE supplier_id = :supplier_id FOR UPDATE');
        $supplier->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        $supplier->execute();
        $supplierRow = $supplier->fetch();
        if ($supplierRow === false || (int) $supplierRow['is_active'] !== 1) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'Choose an active supplier. Inactive suppliers stay on earlier deliveries but cannot be used for a new one.'];
        }

        $received = receive_product_batch($pdo, $productId, $batchCode, $expiryInput, $quantity, $actorId, [
            'received_on' => $receivedOn,
            'supplier_id' => $supplierId,
            'submission_hash' => $submissionHash,
        ]);
        if ($received['ok'] !== true) {
            $pdo->rollBack();

            return $received;
        }

        record_management_event($pdo, [
            'action' => 'stock_received',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => (string) $received['name'],
            'new' => [
                'supplier' => (string) $supplierRow['supplier_name'],
                'batch' => normalize_batch_code($batchCode) ?? $batchCode,
                'quantity' => (string) $quantity,
                'received_on' => $receivedOn,
                'expiry_date' => normalize_delivery_expiry($expiryInput, $receivedOn) ?? $expiryInput,
            ],
        ]);
        $pdo->commit();
        $received['replay'] = false;
        $received['message'] = $received['name'] . ' now has ' . $received['stock_qty'] . ' packs available for sale.';

        return $received;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
            $existing = stock_receipt_replay($submissionHash);
            if ($existing !== null) {
                return [
                    'ok' => true,
                    'replay' => true,
                    'message' => 'This delivery was already recorded.',
                    'name' => (string) $existing['name'],
                    'stock_qty' => (int) $existing['stock_qty'],
                ];
            }
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The delivery could not be recorded. Nothing was added to stock.'];
    }
}

function record_stock_adjustment(int $actorId, array $input, string $submissionKey): array
{
    $submissionHash = stock_submission_hash($submissionKey);
    if ($submissionHash === null) {
        return ['ok' => false, 'error' => 'Submit the adjustment form again.'];
    }
    $productId = (int) ($input['product_id'] ?? 0);
    $batchId = (int) ($input['batch_id'] ?? 0);
    $quantity = parse_quantity(trim((string) ($input['quantity'] ?? '')));
    $direction = (string) ($input['direction'] ?? '');
    $reason = (string) ($input['reason'] ?? '');
    $explanation = clean_text($input['explanation'] ?? '', 255);
    $reasons = stock_adjustment_reasons();
    if ($batchId < 1) {
        return ['ok' => false, 'error' => 'Choose a batch.'];
    }
    if ($quantity === null || $quantity < 1) {
        return ['ok' => false, 'error' => 'Enter a whole number of packs to adjust.'];
    }
    if (!in_array($direction, ['increase', 'decrease'], true)) {
        return ['ok' => false, 'error' => 'Choose whether the count goes up or down.'];
    }
    if (!array_key_exists($reason, $reasons)) {
        return ['ok' => false, 'error' => 'Choose a reason for the adjustment.'];
    }
    if (mb_strlen($explanation) < 5) {
        return ['ok' => false, 'error' => 'Enter an explanation of at least 5 characters.'];
    }
    $signed = $direction === 'decrease' ? -1 * $quantity : $quantity;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_inventory_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot adjust stock from this account.'];
        }
        $existingKey = $pdo->prepare('SELECT adjustment_id FROM ' . panda_table('stock_adjustments') . ' WHERE submission_key = :submission_key FOR UPDATE');
        $existingKey->bindValue(':submission_key', $submissionHash);
        $existingKey->execute();
        if ($existingKey->fetch() !== false) {
            $pdo->commit();

            return ['ok' => true, 'replay' => true, 'message' => 'This adjustment was already recorded.'];
        }

        $batchSql = 'SELECT b.batch_id, b.batch_code, b.expiry_date, b.quantity, p.product_id, p.name
             FROM ' . panda_table('product_batches') . ' b
             INNER JOIN ' . panda_table('products') . ' p ON p.product_id = b.product_id
             WHERE b.batch_id = :batch_id';
        if ($productId > 0) {
            $batchSql .= ' AND b.product_id = :product_id';
        }
        $batchSql .= ' FOR UPDATE';
        $batch = $pdo->prepare($batchSql);
        $batch->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
        if ($productId > 0) {
            $batch->bindValue(':product_id', $productId, PDO::PARAM_INT);
        }
        $batch->execute();
        $row = $batch->fetch();
        if ($row === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That batch was not found for this product.'];
        }
        $productId = (int) $row['product_id'];
        $expiry = $row['expiry_date'] === null ? '' : substr((string) $row['expiry_date'], 0, 10);
        $expired = $expiry !== '' && $expiry < (new DateTimeImmutable('today'))->format('Y-m-d');
        if ($expired && $direction === 'increase') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'An expired batch cannot be increased. Write it off, or receive a new batch.'];
        }
        $next = (int) $row['quantity'] + $signed;
        if ($next < 0) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That would take the batch below zero. Nothing was changed.'];
        }
        if ($next > 1000000) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That adjustment would put the batch above 1,000,000 packs.'];
        }

        $update = $pdo->prepare('UPDATE ' . panda_table('product_batches') . ' SET quantity = :quantity WHERE batch_id = :batch_id AND quantity = :previous_qty');
        $update->bindValue(':quantity', $next, PDO::PARAM_INT);
        $update->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
        $update->bindValue(':previous_qty', (int) $row['quantity'], PDO::PARAM_INT);
        $update->execute();
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That would take the batch below zero. Nothing was changed.'];
        }

        $adjustment = $pdo->prepare(
            'INSERT INTO ' . panda_table('stock_adjustments') . ' (
                product_id, batch_id, adjusted_by, change_qty, reason, explanation, submission_key
             ) VALUES (
                :product_id, :batch_id, :adjusted_by, :change_qty, :reason, :explanation, :submission_key
             )'
        );
        $adjustment->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $adjustment->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
        $adjustment->bindValue(':adjusted_by', $actorId, PDO::PARAM_INT);
        $adjustment->bindValue(':change_qty', $signed, PDO::PARAM_INT);
        $adjustment->bindValue(':reason', $reason);
        $adjustment->bindValue(':explanation', $explanation);
        $adjustment->bindValue(':submission_key', $submissionHash);
        $adjustment->execute();
        $adjustmentId = (int) $pdo->lastInsertId();

        $stock = sync_sellable_stock($pdo, $productId);
        $movement = $pdo->prepare(
            'INSERT INTO ' . panda_table('stock_movements') . ' (
                product_id, order_id, batch_id, adjustment_id, changed_by, change_qty, reason
             ) VALUES (
                :product_id, NULL, :batch_id, :adjustment_id, :changed_by, :change_qty, \'adjustment\'
             )'
        );
        $movement->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $movement->bindValue(':batch_id', $batchId, PDO::PARAM_INT);
        $movement->bindValue(':adjustment_id', $adjustmentId, PDO::PARAM_INT);
        $movement->bindValue(':changed_by', $actorId, PDO::PARAM_INT);
        $movement->bindValue(':change_qty', $signed, PDO::PARAM_INT);
        $movement->execute();

        record_management_event($pdo, [
            'action' => 'stock_adjusted',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => (string) $row['name'],
            'previous' => ['batch_quantity' => (string) $row['quantity']],
            'new' => [
                'batch' => (string) $row['batch_code'],
                'batch_quantity' => (string) $next,
                'change_qty' => (string) $signed,
                'reason' => $reasons[$reason],
                'explanation' => $explanation,
            ],
        ]);
        $pdo->commit();

        return [
            'ok' => true,
            'replay' => false,
            'message' => (string) $row['name'] . ' batch ' . (string) $row['batch_code'] . ' now has ' . $next . ' packs. ' . $stock . ' are available for sale.',
            'stock_qty' => $stock,
            'batch_quantity' => $next,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
            $existing = db()->prepare('SELECT adjustment_id FROM ' . panda_table('stock_adjustments') . ' WHERE submission_key = :submission_key');
            $existing->bindValue(':submission_key', $submissionHash);
            $existing->execute();
            if ($existing->fetch() !== false) {
                return ['ok' => true, 'replay' => true, 'message' => 'This adjustment was already recorded.'];
            }
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The adjustment could not be recorded. Nothing was changed.'];
    }
}

function batch_requires_reconciliation(string $batchCode, ?string $expiryDate): bool
{
    $code = strtoupper(trim($batchCode));
    $expiry = $expiryDate === null ? '' : substr(trim($expiryDate), 0, 10);

    return $code === '' || $code === 'UNRECORDED' || $expiry === '';
}

function batch_reconciliation_label(string $batchCode, ?string $expiryDate): string
{
    if (batch_requires_reconciliation($batchCode, $expiryDate)) {
        return 'Legacy record — needs reconciliation';
    }

    return $batchCode;
}

function stock_receipt_rows(int $limit = 50): array
{
    $limit = max(1, min(500, $limit));
    $statement = db()->query(
        'SELECT r.receipt_id, r.quantity, r.received_on, r.created_at, p.name AS product_name,
                b.batch_code, b.expiry_date, s.supplier_name, u.full_name
         FROM ' . panda_table('stock_receipts') . ' r
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = r.product_id
         INNER JOIN ' . panda_table('product_batches') . ' b ON b.batch_id = r.batch_id
         INNER JOIN ' . panda_table('suppliers') . ' s ON s.supplier_id = r.supplier_id
         LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = r.received_by
         ORDER BY r.received_on DESC, r.receipt_id DESC
         LIMIT ' . $limit
    );

    return $statement->fetchAll();
}

function stock_adjustment_rows(int $limit = 50): array
{
    $limit = max(1, min(100, $limit));
    $statement = db()->query(
        'SELECT a.adjustment_id, a.change_qty, a.reason, a.explanation, a.created_at,
                p.name AS product_name, b.batch_code, u.full_name
         FROM ' . panda_table('stock_adjustments') . ' a
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = a.product_id
         INNER JOIN ' . panda_table('product_batches') . ' b ON b.batch_id = a.batch_id
         LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = a.adjusted_by
         ORDER BY a.created_at DESC, a.adjustment_id DESC
         LIMIT ' . $limit
    );

    return $statement->fetchAll();
}

function inventory_batch_rows(): array
{
    return db()->query(
        'SELECT b.batch_id, b.product_id, b.batch_code, b.expiry_date, b.quantity, p.name
         FROM ' . panda_table('product_batches') . ' b
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = b.product_id
         WHERE p.catalogue_state = \'current\'
         ORDER BY p.name ASC, (b.expiry_date IS NULL) ASC, b.expiry_date ASC, b.batch_code ASC'
    )->fetchAll();
}
