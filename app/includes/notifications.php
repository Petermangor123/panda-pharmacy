<?php

declare(strict_types=1);

function unread_admin_notification_count(int $userId): int
{
    $statement = db()->prepare(
        'SELECT COUNT(*)
         FROM ' . panda_table('admin_notifications') . ' n
         LEFT JOIN ' . panda_table('admin_notification_reads') . ' r
            ON r.notification_id = n.notification_id AND r.user_id = :user_id
         WHERE r.notification_id IS NULL'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return (int) $statement->fetchColumn();
}

function admin_notification_rows(int $userId): array
{
    $statement = db()->prepare(
        'SELECT n.notification_id, n.created_at, n.order_id, o.order_ref, o.payment_method,
                ' . (guest_checkout_ready() ? 'COALESCE(customer.full_name, o.guest_name)' : 'customer.full_name') . ' AS customer_name, p.amount, p.currency, p.provider, p.provider_reference,
                staff.full_name AS staff_name, r.read_at
         FROM ' . panda_table('admin_notifications') . ' n
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = n.order_id
         ' . (guest_checkout_ready() ? 'LEFT' : 'INNER') . ' JOIN ' . panda_table('users') . ' customer ON customer.user_id = o.user_id
         INNER JOIN ' . panda_table('payments') . ' p ON p.payment_id = n.payment_id
         INNER JOIN ' . panda_table('users') . ' staff ON staff.user_id = p.confirmed_by
         LEFT JOIN ' . panda_table('admin_notification_reads') . ' r
            ON r.notification_id = n.notification_id AND r.user_id = :user_id
         ORDER BY n.created_at DESC, n.notification_id DESC'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function mark_admin_notifications_read(int $userId, ?int $notificationId = null): void
{
    $sql = 'INSERT INTO ' . panda_table('admin_notification_reads') . ' (notification_id, user_id, read_at)
            SELECT n.notification_id, :user_id, NOW()
            FROM ' . panda_table('admin_notifications') . ' n
            WHERE NOT EXISTS (
                SELECT 1 FROM ' . panda_table('admin_notification_reads') . ' r
                WHERE r.notification_id = n.notification_id AND r.user_id = :reader_id
            )';
    if ($notificationId !== null) {
        $sql .= ' AND n.notification_id = :notification_id';
    }
    $statement = db()->prepare($sql);
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->bindValue(':reader_id', $userId, PDO::PARAM_INT);
    if ($notificationId !== null) {
        $statement->bindValue(':notification_id', $notificationId, PDO::PARAM_INT);
    }
    $statement->execute();
}

function clinic_account_notify(PDO $pdo, int $userId, string $eventKey, string $title, string $body): void
{
    $eventKey = clean_text($eventKey, 120);
    $title = clean_text($title, 160);
    $body = clean_text($body, 500);
    if ($userId < 1 || $eventKey === '' || $title === '' || $body === '') {
        return;
    }

    $statement = $pdo->prepare(
        'INSERT INTO ' . panda_table('customer_notifications') . ' (user_id, order_id, event_key, title, body)
         SELECT :user_id, NULL, :event_key, :title, :body
         FROM DUAL
         WHERE NOT EXISTS (
            SELECT 1 FROM ' . panda_table('customer_notifications') . '
            WHERE user_id = :existing_user AND event_key = :existing_key
         )'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->bindValue(':event_key', $eventKey);
    $statement->bindValue(':title', $title);
    $statement->bindValue(':body', $body);
    $statement->bindValue(':existing_user', $userId, PDO::PARAM_INT);
    $statement->bindValue(':existing_key', $eventKey);
    $statement->execute();
}

function customer_notify(PDO $pdo, int $userId, int $orderId, string $eventKey, string $title, string $body): void
{
    $eventKey = clean_text($eventKey, 120);
    $title = clean_text($title, 160);
    $body = clean_text($body, 500);
    if ($userId < 1 || $orderId < 1 || $eventKey === '' || $title === '' || $body === '') {
        return;
    }

    $statement = $pdo->prepare(
        'INSERT INTO ' . panda_table('customer_notifications') . ' (user_id, order_id, event_key, title, body)
         SELECT :user_id, :order_id, :event_key, :title, :body
         FROM DUAL
         WHERE NOT EXISTS (
            SELECT 1 FROM ' . panda_table('customer_notifications') . '
            WHERE user_id = :existing_user AND event_key = :existing_key
         )'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':event_key', $eventKey);
    $statement->bindValue(':title', $title);
    $statement->bindValue(':body', $body);
    $statement->bindValue(':existing_user', $userId, PDO::PARAM_INT);
    $statement->bindValue(':existing_key', $eventKey);
    $statement->execute();
}

function customer_status_message(string $status, string $orderRef, string $fulfilment): array
{
    $number = format_order_number($orderRef);
    return match ($status) {
        'ready' => [
            'Ready for collection',
            'Order ' . $number . ' is ready to collect from Panda Pharmacy, ' . pharmacy_contact()['address'] . '.',
        ],
        'out_for_delivery' => [
            'Out for delivery',
            'Order ' . $number . ' is on its way to the delivery address.',
        ],
        'confirmed' => [
            'Order confirmed',
            'Order ' . $number . ' is confirmed. The reserved stock stays with this order.',
        ],
        'processing' => [
            'Order being prepared',
            'Order ' . $number . ' is being prepared at the pharmacy.',
        ],
        'completed' => [
            'Order completed',
            'Order ' . $number . ' is complete.',
        ],
        'cancelled' => [
            'Order cancelled',
            'Order ' . $number . ' was cancelled. Reserved stock was returned when it had been held.',
        ],
        'rejected' => [
            'Order rejected',
            'Order ' . $number . ' was rejected. Reserved stock was returned when it had been held.',
        ],
        'awaiting_payment' => [
            'Awaiting payment',
            'Order ' . $number . ' is waiting for payment. Nothing has been sent to a bank or mobile-money network.',
        ],
        'pending_prescription' => [
            'Prescription needed',
            'Order ' . $number . ' is waiting for a prescription review.',
        ],
        default => [
            'Order update',
            'Order ' . $number . ' is now ' . order_status_label($status) . '.',
        ],
    };
}

function customer_notify_status(PDO $pdo, int $userId, int $orderId, int $historyId, string $status, string $orderRef, string $fulfilment): void
{
    if ($historyId < 1) {
        return;
    }
    [$title, $body] = customer_status_message($status, $orderRef, $fulfilment);
    customer_notify($pdo, $userId, $orderId, 'status:' . $orderId . ':' . $historyId, $title, $body);
}

function customer_notify_payment(PDO $pdo, int $userId, int $orderId, int $paymentId, string $status, string $orderRef, string $reference, string $source = ''): void
{
    if ($paymentId < 1) {
        return;
    }
    $number = format_order_number($orderRef);
    if ($source === 'paystack' && $status === 'paid') {
        customer_notify(
            $pdo,
            $userId,
            $orderId,
            'payment:' . $paymentId . ':' . $status,
            'Payment verified',
            'Paystack verified the online GH₵ payment for order ' . $number . '. Reference ' . $reference . '. This was not recorded as a cash receipt by pharmacy staff.'
        );

        return;
    }
    [$title, $body] = match ($status) {
        'paid' => [
            'Payment recorded',
            'Payment for order ' . $number . ' was recorded by pharmacy staff. Reference ' . $reference . '. No bank or mobile-money network was contacted.',
        ],
        'pending' => [
            'Payment pending',
            'A payment attempt for order ' . $number . ' was recorded. Reference ' . $reference . '. It is not paid until a payment gateway verifies the funds.',
        ],
        'failed' => [
            'Payment failed',
            'The simulated payment for order ' . $number . ' failed. Reference ' . $reference . '. Reserved stock stays on the order until it is cancelled.',
        ],
        'cancelled' => [
            'Payment cancelled',
            'The simulated payment for order ' . $number . ' was cancelled. Reference ' . $reference . '. Reserved stock stays on the order until it is cancelled.',
        ],
        default => [
            'Payment update',
            'The payment for order ' . $number . ' is ' . payment_status_label($status) . '. Reference ' . $reference . '.',
        ],
    };
    customer_notify($pdo, $userId, $orderId, 'payment:' . $paymentId . ':' . $status, $title, $body);
}

function unread_customer_notification_count(int $userId): int
{
    $statement = db()->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('customer_notifications') . ' WHERE user_id = :user_id AND read_at IS NULL'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return (int) $statement->fetchColumn();
}

function customer_notification_rows(int $userId): array
{
    $statement = db()->prepare(
        'SELECT n.notification_id, n.order_id, n.title, n.body, n.read_at, n.created_at, o.order_ref
         FROM ' . panda_table('customer_notifications') . ' n
         LEFT JOIN ' . panda_table('orders') . ' o ON o.order_id = n.order_id AND o.user_id = n.user_id
         WHERE n.user_id = :user_id
         ORDER BY n.created_at DESC, n.notification_id DESC'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function mark_customer_notification_read(int $userId, int $notificationId): bool
{
    $check = db()->prepare(
        'SELECT notification_id FROM ' . panda_table('customer_notifications') . '
         WHERE notification_id = :notification_id AND user_id = :user_id'
    );
    $check->bindValue(':notification_id', $notificationId, PDO::PARAM_INT);
    $check->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $check->execute();
    if ($check->fetch() === false) {
        return false;
    }

    $statement = db()->prepare(
        'UPDATE ' . panda_table('customer_notifications') . '
         SET read_at = NOW()
         WHERE notification_id = :notification_id AND user_id = :user_id AND read_at IS NULL'
    );
    $statement->bindValue(':notification_id', $notificationId, PDO::PARAM_INT);
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return true;
}

function mark_all_customer_notifications_read(int $userId): void
{
    $statement = db()->prepare(
        'UPDATE ' . panda_table('customer_notifications') . '
         SET read_at = NOW()
         WHERE user_id = :user_id AND read_at IS NULL'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();
}

function format_notification_time(string $value): string
{
    $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
    if ($parsed === false) {
        return $value;
    }

    return $parsed->format('j M Y, H:i');
}
